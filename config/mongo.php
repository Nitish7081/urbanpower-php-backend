<?php

declare(strict_types=1);

namespace UrbanPower\Config;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Client;
use MongoDB\Collection;
use MongoDB\Database;
use RuntimeException;
use Throwable;

/**
 * Reusable MongoDB connection & serialization helpers.
 *
 * Critical compatibility rules:
 * - Preserves existing Prisma string `_id` values (never converts IDs to ObjectId).
 * - Converts BSON UTCDateTime to/from ISO-8601 UTC strings.
 * - Never exposes connection URIs or credentials in errors or logs.
 */
final class MongoConnection
{
    private static ?Client $client = null;
    private static ?string $activeUri = null;
    private static ?string $activeDbName = null;

    public static function client(): Client
    {
        if (self::$client !== null) {
            return self::$client;
        }

        $uri = Env::databaseUrl();
        if ($uri === '') {
            throw new RuntimeException('MongoDB connection is not configured.');
        }

        if (!class_exists(Client::class)) {
            throw new RuntimeException('MongoDB PHP Library is not installed.');
        }

        self::$client = new Client($uri, [
            'connectTimeoutMS' => 5000,
            'serverSelectionTimeoutMS' => 5000,
        ]);
        self::$activeUri = $uri;
        self::$activeDbName = Env::mongoDbName();

        return self::$client;
    }

    public static function database(?string $dbName = null): Database
    {
        $client = self::client();
        $target = $dbName ?: (self::$activeDbName ?? Env::mongoDbName());
        return $client->selectDatabase($target);
    }

    public static function collection(string $name, ?string $dbName = null): Collection
    {
        return self::database($dbName)->selectCollection($name);
    }

    /**
     * Verifies MongoDB connectivity safely without leaking URI or credentials.
     *
     * @return array{connected: bool, status: string}
     */
    public static function ping(?string $dbName = null): array
    {
        try {
            $result = self::database($dbName)->command(['ping' => 1])->toArray();
            $ok = isset($result[0]['ok']) && (float) $result[0]['ok'] === 1.0;
            return [
                'connected' => $ok,
                'status' => $ok ? 'connected' : 'degraded',
            ];
        } catch (Throwable) {
            return [
                'connected' => false,
                'status' => 'unreachable',
            ];
        }
    }

    public static function reset(): void
    {
        self::$client = null;
        self::$activeUri = null;
        self::$activeDbName = null;
    }

    public static function utcNow(): UTCDateTime
    {
        return new UTCDateTime((int) floor(microtime(true) * 1000));
    }

    public static function toUtcDateTime(DateTimeInterface|int|string $value): UTCDateTime
    {
        if ($value instanceof DateTimeInterface) {
            return new UTCDateTime(((int) $value->format('U')) * 1000 + (int) $value->format('v'));
        }
        if (is_int($value)) {
            return new UTCDateTime($value);
        }
        $dt = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        return new UTCDateTime(((int) $dt->format('U')) * 1000 + (int) $dt->format('v'));
    }

    public static function formatUtcDateTime(UTCDateTime $dt): string
    {
        return $dt->toDateTime()
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * Normalizes a MongoDB document into a Prisma-compatible associative array:
     * - Maps `_id` -> `id` (as string)
     * - Converts BSON UTCDateTime -> ISO-8601 UTC string
     * - Converts nested BSONDocument / BSONArray recursively
     */
    public static function normalizeDocument(mixed $doc, bool $mapId = true): mixed
    {
        if ($doc instanceof UTCDateTime) {
            return self::formatUtcDateTime($doc);
        }

        if ($doc instanceof \MongoDB\Model\BSONDocument || $doc instanceof \MongoDB\Model\BSONArray) {
            $doc = $doc->getArrayCopy();
        }

        if (!is_array($doc)) {
            return $doc;
        }

        $isAssoc = !array_is_list($doc);
        $out = [];

        foreach ($doc as $key => $value) {
            if ($isAssoc && $mapId && $key === '_id') {
                $out['id'] = (string) $value;
                continue;
            }
            $out[$key] = self::normalizeDocument($value, false);
        }

        return $out;
    }

    /**
     * Generates a URL-safe string ID compatible with existing Prisma string `_id` fields.
     */
    public static function generateId(string $prefix = ''): string
    {
        $random = bin2hex(random_bytes(12));
        return $prefix !== '' ? "{$prefix}_{$random}" : $random;
    }
}
