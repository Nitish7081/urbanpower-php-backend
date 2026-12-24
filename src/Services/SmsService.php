<?php

declare(strict_types=1);

namespace UrbanPower\Services;

use UrbanPower\Config\Env;
use UrbanPower\Config\MongoConnection;
use UrbanPower\Core\HttpException;

/**
 * OTP SMS dispatch & persistent MongoDB rate-limiting service.
 * Supports MSG91, Fast2SMS, Twilio, and Sandbox mode.
 * Never sends real SMS when SANDBOX_OTP=true or NODE_ENV=test.
 */
final class SmsService
{
    private const PHONE_RATE_WINDOW_SECONDS = 600;
    private const PHONE_MAX_SENDS_PER_WINDOW = 5;

    public static function maskPhone(?string $phone): string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';
        if (strlen($digits) < 4) {
            return '****';
        }
        return str_repeat('*', max(4, strlen($digits) - 4)) . substr($digits, -4);
    }

    public static function checkPhoneOtpRateLimit(string $phone): void
    {
        $now = time();
        $windowStart = $now - self::PHONE_RATE_WINDOW_SECONDS;
        $cooldown = max(0, (int) Env::get('OTP_COOLDOWN_SECONDS', '0'));

        $col = MongoConnection::collection('OtpRateLimit');
        $record = $col->findOne(['_id' => $phone]);
        $timestamps = [];

        if ($record !== null && isset($record['timestamps'])) {
            $raw = $record['timestamps'] instanceof \MongoDB\Model\BSONArray
                ? $record['timestamps']->getArrayCopy()
                : (array) $record['timestamps'];
            foreach ($raw as $ts) {
                $tsInt = (int) $ts;
                if ($tsInt >= $windowStart) {
                    $timestamps[] = $tsInt;
                }
            }
        }

        if ($cooldown > 0 && $timestamps !== []) {
            $last = $timestamps[count($timestamps) - 1];
            $elapsed = $now - $last;
            if ($elapsed < $cooldown) {
                $waitSec = $cooldown - $elapsed;
                throw new HttpException("Please wait {$waitSec}s before requesting another OTP.", 429);
            }
        }

        if (count($timestamps) >= self::PHONE_MAX_SENDS_PER_WINDOW) {
            throw new HttpException('Too many OTP requests for this mobile number. Please try again in 10 minutes.', 429);
        }

        $timestamps[] = $now;
        $col->updateOne(
            ['_id' => $phone],
            [
                '$set' => [
                    'timestamps' => $timestamps,
                    'updatedAt' => MongoConnection::utcNow(),
                ],
            ],
            ['upsert' => true]
        );
    }

    public static function resetPhoneOtpRateLimit(?string $phone = null): void
    {
        $col = MongoConnection::collection('OtpRateLimit');
        if ($phone !== null && $phone !== '') {
            $col->deleteOne(['_id' => $phone]);
        } else {
            $col->deleteMany([]);
        }
    }

    public static function sendOtpSms(string $phone, string $code, string $purpose = 'LOGIN'): array
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        $cleanPhone = strlen($digits) > 10 ? substr($digits, -10) : $digits;

        if (!preg_match('/^[6-9]\d{9}$/', $cleanPhone)) {
            throw new HttpException('Enter a valid 10-digit Indian mobile number', 400);
        }

        self::checkPhoneOtpRateLimit($cleanPhone);

        if (Env::sandboxOtp() || Env::nodeEnv() === 'test') {
            self::safeLog('info', 'Sandbox OTP generated (external SMS skipped)', [
                'phone' => $cleanPhone,
                'purpose' => $purpose,
                'mode' => 'SANDBOX',
            ]);
            return ['delivered' => true, 'mode' => 'SANDBOX', 'provider' => 'sandbox'];
        }

        $provider = strtolower(trim((string) Env::get('SMS_PROVIDER', 'msg91')));
        $apiKey = (string) Env::get('SMS_PROVIDER_API_KEY', '');
        $timeoutMs = max(1000, (int) Env::get('SMS_TIMEOUT_MS', '8000'));

        if ($apiKey === '') {
            self::safeLog('error', 'Live SMS dispatch blocked: missing SMS_PROVIDER_API_KEY', [
                'phone' => $cleanPhone,
                'provider' => $provider,
            ]);
            throw new HttpException('SMS OTP service is temporarily unavailable.', 503);
        }

        $result = match ($provider) {
            'msg91' => self::dispatchMsg91($cleanPhone, $code, $apiKey, $timeoutMs),
            'fast2sms' => self::dispatchFast2Sms($cleanPhone, $code, $apiKey, $timeoutMs),
            'twilio' => self::dispatchTwilio($cleanPhone, $code, $apiKey, $timeoutMs),
            default => throw new HttpException('Configured SMS provider is not supported.', 503),
        };

        self::safeLog('info', 'Live OTP dispatched', [
            'phone' => $cleanPhone,
            'purpose' => $purpose,
            'provider' => $result['provider'],
        ]);

        return [
            'delivered' => true,
            'mode' => 'LIVE',
            'provider' => $result['provider'],
            'requestId' => $result['requestId'],
        ];
    }

    private static function dispatchMsg91(string $phone, string $code, string $apiKey, int $timeoutMs): array
    {
        $payload = [
            'mobile' => '91' . $phone,
            'otp' => $code,
        ];
        $templateId = (string) Env::get('MSG91_TEMPLATE_ID', '');
        $senderId = (string) Env::get('MSG91_SENDER_ID', 'URBPWR');
        if ($templateId !== '') {
            $payload['template_id'] = $templateId;
        }
        if ($senderId !== '') {
            $payload['sender'] = $senderId;
        }

        $res = self::httpPostJson(
            'https://control.msg91.com/api/v5/otp',
            $payload,
            ['authkey: ' . $apiKey],
            $timeoutMs
        );
        $data = json_decode($res['body'], true) ?: [];
        if ($res['status'] >= 400 || ($data['type'] ?? '') === 'error') {
            throw new HttpException('Failed to deliver OTP via SMS gateway. Please try again.', 502);
        }

        return ['provider' => 'msg91', 'requestId' => $data['request_id'] ?? $data['message'] ?? 'sent'];
    }

    private static function dispatchFast2Sms(string $phone, string $code, string $apiKey, int $timeoutMs): array
    {
        $res = self::httpPostJson(
            'https://www.fast2sms.com/dev/bulkV2',
            [
                'route' => 'otp',
                'variables_values' => $code,
                'numbers' => $phone,
            ],
            ['authorization: ' . $apiKey],
            $timeoutMs
        );
        $data = json_decode($res['body'], true) ?: [];
        if ($res['status'] >= 400 || ($data['return'] ?? true) === false) {
            throw new HttpException('Failed to deliver OTP via SMS gateway. Please try again.', 502);
        }

        return ['provider' => 'fast2sms', 'requestId' => $data['request_id'] ?? 'sent'];
    }

    private static function dispatchTwilio(string $phone, string $code, string $apiKey, int $timeoutMs): array
    {
        $parts = explode(':', $apiKey, 3);
        if (count($parts) < 3 || $parts[0] === '' || $parts[1] === '' || $parts[2] === '') {
            throw new HttpException('SMS gateway configuration is invalid.', 503);
        }
        [$accountSid, $authToken, $fromNumber] = $parts;
        $authHeader = base64_encode("{$accountSid}:{$authToken}");

        $res = self::httpPostForm(
            'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($accountSid) . '/Messages.json',
            [
                'To' => '+91' . $phone,
                'From' => $fromNumber,
                'Body' => "Your URBAN POWER verification OTP is {$code}. Valid for 5 minutes.",
            ],
            ['Authorization: Basic ' . $authHeader],
            $timeoutMs
        );
        $data = json_decode($res['body'], true) ?: [];
        if ($res['status'] >= 400) {
            throw new HttpException('Failed to deliver OTP via SMS gateway. Please try again.', 502);
        }

        return ['provider' => 'twilio', 'requestId' => $data['sid'] ?? 'sent'];
    }

    private static function httpPostJson(string $url, array $payload, array $headers, int $timeoutMs): array
    {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES) ?: '{}';
        $allHeaders = array_merge(['Content-Type: application/json'], $headers);
        return self::httpPostRaw($url, $body, $allHeaders, $timeoutMs);
    }

    private static function httpPostForm(string $url, array $fields, array $headers, int $timeoutMs): array
    {
        $body = http_build_query($fields);
        $allHeaders = array_merge(['Content-Type: application/x-www-form-urlencoded'], $headers);
        return self::httpPostRaw($url, $body, $allHeaders, $timeoutMs);
    }

    private static function httpPostRaw(string $url, string $body, array $headers, int $timeoutMs): array
    {
        $timeoutSec = max(1, (int) ceil($timeoutMs / 1000));
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headers) . "\r\n",
                'content' => $body,
                'timeout' => $timeoutSec,
                'ignore_errors' => true,
            ],
        ]);

        $responseBody = @file_get_contents($url, false, $context);
        if ($responseBody === false) {
            throw new HttpException('Unable to reach SMS gateway. Please try again shortly.', 502);
        }

        $status = 200;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $status = (int) $m[1];
        }

        return ['status' => $status, 'body' => $responseBody];
    }

    private static function safeLog(string $level, string $message, array $meta = []): void
    {
        if (Env::nodeEnv() === 'test') {
            return;
        }
        $safe = [];
        foreach ($meta as $k => $v) {
            $lower = strtolower((string) $k);
            if (str_contains($lower, 'otp') || str_contains($lower, 'code') || str_contains($lower, 'secret') || str_contains($lower, 'key') || str_contains($lower, 'token')) {
                $safe[$k] = '[REDACTED]';
            } elseif (str_contains($lower, 'phone') || str_contains($lower, 'mobile')) {
                $safe[$k] = self::maskPhone((string) $v);
            } else {
                $safe[$k] = $v;
            }
        }
        error_log("[SMS:{$level}] {$message} " . json_encode($safe));
    }
}
