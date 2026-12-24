<?php

declare(strict_types=1);

namespace UrbanPower\Services;

use MongoDB\BSON\Regex;
use UrbanPower\Config\MongoConnection;

/**
 * Shared MongoDB query, join, and JSON-field serialization helpers.
 */
final class MongoHelpers
{
    public static function safeJsonParse(mixed $val, mixed $fallback = []): mixed
    {
        if (is_array($val)) {
            return $val;
        }
        if (!is_string($val) || $val === '') {
            return $fallback;
        }
        $decoded = json_decode($val, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : $fallback;
    }

    public static function parseService(array $service): array
    {
        $service['inclusions'] = self::safeJsonParse($service['inclusions'] ?? '[]', []);
        $service['exclusions'] = self::safeJsonParse($service['exclusions'] ?? '[]', []);
        return $service;
    }

    public static function parseCourse(array $course): array
    {
        $course['syllabus'] = self::safeJsonParse($course['syllabus'] ?? '[]', []);
        $course['highlights'] = self::safeJsonParse($course['highlights'] ?? '[]', []);
        return $course;
    }

    public static function regexContains(string $term): Regex
    {
        return new Regex(preg_quote(trim($term), '/'), 'i');
    }

    public static function unsetOrNull(string $field): array
    {
        return ['$or' => [[$field => null], [$field => ['$exists' => false]]]];
    }

    public static function slugify(string $text): string
    {
        $slug = strtolower(trim($text));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        return trim($slug, '-');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function findAll(string $collection, array $filter = [], array $options = []): array
    {
        $cursor = MongoConnection::collection($collection)->find($filter, $options);
        $out = [];
        foreach ($cursor as $doc) {
            $out[] = MongoConnection::normalizeDocument($doc);
        }
        return $out;
    }

    public static function findOne(string $collection, array $filter = [], array $options = []): ?array
    {
        $doc = MongoConnection::collection($collection)->findOne($filter, $options);
        return $doc !== null ? MongoConnection::normalizeDocument($doc) : null;
    }

    /**
     * @param array<int, string> $ids
     * @return array<string, array<string, mixed>>
     */
    public static function mapByIds(string $collection, array $ids, ?array $projection = null): array
    {
        $cleanIds = array_values(array_unique(array_filter($ids, static fn ($v) => is_string($v) && $v !== '')));
        if ($cleanIds === []) {
            return [];
        }
        $opts = $projection !== null ? ['projection' => $projection] : [];
        $rows = self::findAll($collection, ['_id' => ['$in' => $cleanIds]], $opts);
        $map = [];
        foreach ($rows as $row) {
            $map[$row['id']] = $row;
        }
        return $map;
    }
}
