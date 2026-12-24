<?php

declare(strict_types=1);

namespace UrbanPower\Services;

/**
 * Portable JSON database snapshot backup service.
 * Mirrors backend/src/utils/backup.js for MongoDB collections.
 */
final class BackupService
{
    public const COLLECTIONS = [
        'User', 'OtpCode', 'Address', 'Category', 'Subcategory', 'Service',
        'ServiceProviderProfile', 'Coupon', 'Booking', 'BookingItem', 'Payment',
        'Review', 'Banner', 'Notification', 'SupportTicket', 'SiteSetting',
        'AdminSession', 'AuditLog', 'ScrapCategory', 'ScrapMaterial',
        'ScrapRateHistory', 'AcademyCourse', 'CourseEnrollment',
        'PartnerApplication', 'PartnerPayout', 'FaqItem', 'GalleryItem',
        'CmsBlock', 'ContactInquiry', 'MediaUpload',
    ];

    public static function backupDir(): string
    {
        $dir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'backups';
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        return $dir;
    }

    public static function createDatabaseBackup(string $label = 'manual'): array
    {
        $dir = self::backupDir();
        $stamp = gmdate('Y-m-d\TH-i-s\Z');
        $safeLabel = substr(preg_replace('/[^a-zA-Z0-9_-]/', '', $label) ?: 'backup', 0, 24);

        $dump = [
            'exportedAt' => gmdate('Y-m-d\TH:i:s.v\Z'),
            'sourceProvider' => 'mongodb',
            'counts' => [],
            'tables' => [],
        ];

        foreach (self::COLLECTIONS as $col) {
            $rows = MongoHelpers::findAll($col);
            $dump['counts'][$col] = count($rows);
            $dump['tables'][$col] = $rows;
        }

        $filename = "urbanpower-{$safeLabel}-{$stamp}.json";
        $destPath = $dir . DIRECTORY_SEPARATOR . $filename;
        file_put_contents($destPath, json_encode($dump, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return [
            'filename' => $filename,
            'sizeBytes' => filesize($destPath) ?: 0,
            'createdAt' => gmdate('Y-m-d\TH:i:s\Z'),
            'path' => $destPath,
        ];
    }

    public static function listDatabaseBackups(): array
    {
        $dir = self::backupDir();
        $files = @scandir($dir) ?: [];
        $out = [];

        foreach ($files as $f) {
            if (!str_ends_with($f, '.json') && !str_ends_with($f, '.db')) {
                continue;
            }
            $full = $dir . DIRECTORY_SEPARATOR . $f;
            if (!is_file($full)) {
                continue;
            }
            $mtime = filemtime($full) ?: time();
            $out[] = [
                'filename' => $f,
                'sizeBytes' => filesize($full) ?: 0,
                'createdAt' => gmdate('Y-m-d\TH:i:s\Z', $mtime),
            ];
        }

        usort($out, static fn (array $a, array $b): int => strcmp($b['createdAt'], $a['createdAt']));
        return $out;
    }
}
