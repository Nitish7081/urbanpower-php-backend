<?php

declare(strict_types=1);

namespace UrbanPower\Services;

use UrbanPower\Core\HttpException;

/**
 * Magic-byte validated image upload service (PNG, JPEG, WEBP <= 5MB).
 * Mirrors backend/src/utils/upload.js.
 */
final class UploadService
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    public static function uploadDir(): string
    {
        $dir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }

    public static function detectSafeImage(string $bytes): ?array
    {
        $len = strlen($bytes);
        if ($len >= 8 && substr($bytes, 0, 4) === "\x89PNG") {
            return ['mime' => 'image/png', 'ext' => '.png'];
        }
        if ($len >= 3 && substr($bytes, 0, 3) === "\xff\xd8\xff") {
            return ['mime' => 'image/jpeg', 'ext' => '.jpg'];
        }
        if ($len >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP') {
            return ['mime' => 'image/webp', 'ext' => '.webp'];
        }
        return null;
    }

    public static function saveUploadedFile(?array $file): array
    {
        if ($file === null || empty($file['tmp_name']) || ($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            throw new HttpException('No image file provided', 400);
        }

        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0 || $size > self::MAX_BYTES) {
            throw new HttpException('Unsupported or invalid image file. Only valid PNG, JPG, or WEBP up to 5MB are allowed.', 400);
        }

        $bytes = @file_get_contents((string) $file['tmp_name']);
        if (!is_string($bytes)) {
            throw new HttpException('Unable to read uploaded file', 400);
        }

        return self::saveImageBytes($bytes, (string) ($file['name'] ?? 'upload'));
    }

    public static function saveImageBytes(string $bytes, string $originalName = 'upload'): array
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new HttpException('File exceeds 5MB limit', 400);
        }

        $detected = self::detectSafeImage($bytes);
        if ($detected === null) {
            throw new HttpException('Unsupported or invalid image file. Only valid PNG, JPG, or WEBP up to 5MB are allowed.', 400);
        }

        $filename = 'up_' . (int) round(microtime(true) * 1000) . '_' . bin2hex(random_bytes(6)) . $detected['ext'];
        $fullPath = self::uploadDir() . DIRECTORY_SEPARATOR . $filename;
        file_put_contents($fullPath, $bytes);

        return [
            'filename' => $filename,
            'originalName' => substr(basename($originalName !== '' ? $originalName : $filename), 0, 120),
            'mimeType' => $detected['mime'],
            'sizeBytes' => strlen($bytes),
            'url' => '/uploads/' . $filename,
        ];
    }
}
