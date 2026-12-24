<?php

declare(strict_types=1);

namespace UrbanPower\Controllers\Admin;

use UrbanPower\Config\MongoConnection;
use UrbanPower\Config\Rbac;
use UrbanPower\Core\HttpException;
use UrbanPower\Core\Request;
use UrbanPower\Core\Response;
use UrbanPower\Core\Validator;
use UrbanPower\Services\AuditService;
use UrbanPower\Services\BackupService;
use UrbanPower\Services\MongoHelpers;
use UrbanPower\Services\PricingService;
use UrbanPower\Services\UploadService;

/**
 * Admin CMS (Banners, CmsBlock, FAQs, Gallery, Inquiries, Notifications, Uploads)
 * & Security (Settings, Admin Users, Sessions, Audit Logs, Backups).
 * Mirrors backend/src/routes/admin/contentSecurity.js.
 */
final class ContentSecurityController
{
    // Banners
    public static function banners(Request $req): Response
    {
        return Response::json(['banners' => MongoHelpers::findAll('Banner', [], ['sort' => ['sortOrder' => 1]])]);
    }

    public static function createBanner(Request $req): Response
    {
        $v = Validator::validate($req->body(), [
            'title' => 'required|string|min:2',
            'subtitle' => 'required|string|min:2',
            'badge' => 'optional|nullable|string',
            'ctaText' => 'optional|string',
            'ctaLink' => 'optional|string',
            'imageUrl' => 'optional|nullable|string',
            'placement' => 'optional|in:HERO,PROMO',
            'isActive' => 'optional|boolean',
            'sortOrder' => 'optional|int',
        ]);

        $doc = [
            '_id' => MongoConnection::generateId(),
            'title' => trim((string) $v['title']),
            'subtitle' => trim((string) $v['subtitle']),
            'badge' => !empty($v['badge']) ? trim((string) $v['badge']) : null,
            'ctaText' => !empty($v['ctaText']) ? trim((string) $v['ctaText']) : 'Explore Now',
            'ctaLink' => !empty($v['ctaLink']) ? trim((string) $v['ctaLink']) : '/services',
            'imageUrl' => !empty($v['imageUrl']) ? trim((string) $v['imageUrl']) : null,
            'bgGradient' => 'from-[#19152B] via-[#111020] to-[#080711]',
            'placement' => $v['placement'] ?? 'PROMO',
            'isActive' => $v['isActive'] ?? true,
            'sortOrder' => isset($v['sortOrder']) ? (int) $v['sortOrder'] : 0,
            'createdAt' => MongoConnection::utcNow(),
        ];
        MongoConnection::collection('Banner')->insertOne($doc);
        $banner = MongoConnection::normalizeDocument($doc);

        AuditService::record('BANNER_CREATED', 'Banner', $banner['id'], ['title' => $banner['title']], $req);

        return Response::json(['banner' => $banner], 201);
    }

    public static function updateBanner(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        if (MongoHelpers::findOne('Banner', ['_id' => $id]) === null) {
            throw new HttpException('Banner not found', 404);
        }
        $body = $req->body();
        $updates = [];
        foreach (['title', 'subtitle', 'badge', 'ctaText', 'ctaLink', 'imageUrl', 'placement', 'isActive', 'sortOrder'] as $f) {
            if (array_key_exists($f, $body)) {
                $updates[$f] = $f === 'sortOrder' ? (int) $body[$f] : $body[$f];
            }
        }
        if ($updates !== []) {
            MongoConnection::collection('Banner')->updateOne(['_id' => $id], ['$set' => $updates]);
        }

        return Response::json(['banner' => MongoHelpers::findOne('Banner', ['_id' => $id])]);
    }

    public static function deleteBanner(Request $req): Response
    {
        MongoConnection::collection('Banner')->deleteOne(['_id' => (string) $req->param('id', '')]);
        return Response::json(['success' => true]);
    }

    // CMS Blocks
    public static function cms(Request $req): Response
    {
        return Response::json([
            'blocks' => MongoHelpers::findAll('CmsBlock', [], ['sort' => ['pageSlug' => 1, 'sectionKey' => 1]]),
        ]);
    }

    public static function upsertCms(Request $req): Response
    {
        $v = Validator::validate($req->body(), [
            'pageSlug' => 'required|string|min:1',
            'sectionKey' => 'required|string|min:1',
            'title' => 'required|string|min:1',
            'subtitle' => 'optional|nullable|string',
            'body' => 'optional|string',
            'imageUrl' => 'optional|nullable|string',
            'ctaText' => 'optional|nullable|string',
            'ctaLink' => 'optional|nullable|string',
            'seoTitle' => 'optional|nullable|string',
            'seoDescription' => 'optional|nullable|string',
            'isActive' => 'optional|boolean',
        ]);

        $pageSlug = trim((string) $v['pageSlug']);
        $sectionKey = trim((string) $v['sectionKey']);
        $now = MongoConnection::utcNow();

        $existing = MongoHelpers::findOne('CmsBlock', ['pageSlug' => $pageSlug, 'sectionKey' => $sectionKey]);
        $fields = [
            'pageSlug' => $pageSlug,
            'sectionKey' => $sectionKey,
            'title' => trim((string) $v['title']),
            'subtitle' => $v['subtitle'] ?? null,
            'body' => (string) ($v['body'] ?? ''),
            'imageUrl' => $v['imageUrl'] ?? null,
            'ctaText' => $v['ctaText'] ?? null,
            'ctaLink' => $v['ctaLink'] ?? null,
            'seoTitle' => $v['seoTitle'] ?? null,
            'seoDescription' => $v['seoDescription'] ?? null,
            'isActive' => $v['isActive'] ?? true,
            'updatedAt' => $now,
        ];

        if ($existing !== null) {
            MongoConnection::collection('CmsBlock')->updateOne(['_id' => $existing['id']], ['$set' => $fields]);
            $blockId = $existing['id'];
        } else {
            $blockId = MongoConnection::generateId();
            $fields['_id'] = $blockId;
            MongoConnection::collection('CmsBlock')->insertOne($fields);
        }

        $block = MongoHelpers::findOne('CmsBlock', ['_id' => $blockId]);
        AuditService::record('CMS_BLOCK_SAVED', 'CmsBlock', $blockId, ['pageSlug' => $pageSlug, 'sectionKey' => $sectionKey], $req);

        return Response::json(['block' => $block]);
    }

    // FAQs
    public static function faqs(Request $req): Response
    {
        return Response::json(['faqs' => MongoHelpers::findAll('FaqItem', [], ['sort' => ['sortOrder' => 1, 'createdAt' => -1]])]);
    }

    public static function createFaq(Request $req): Response
    {
        $v = Validator::validate($req->body(), [
            'category' => 'optional|string',
            'question' => 'required|string|min:3',
            'answer' => 'required|string|min:3',
            'sortOrder' => 'optional|int',
            'isActive' => 'optional|boolean',
        ]);
        $now = MongoConnection::utcNow();
        $doc = [
            '_id' => MongoConnection::generateId(),
            'category' => !empty($v['category']) ? trim((string) $v['category']) : 'General',
            'question' => trim((string) $v['question']),
            'answer' => trim((string) $v['answer']),
            'sortOrder' => isset($v['sortOrder']) ? (int) $v['sortOrder'] : 0,
            'isActive' => $v['isActive'] ?? true,
            'createdAt' => $now,
            'updatedAt' => $now,
        ];
        MongoConnection::collection('FaqItem')->insertOne($doc);
        $faq = MongoConnection::normalizeDocument($doc);
        AuditService::record('FAQ_CREATED', 'FaqItem', $faq['id'], [], $req);
        return Response::json(['faq' => $faq], 201);
    }

    public static function updateFaq(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $body = $req->body();
        $updates = ['updatedAt' => MongoConnection::utcNow()];
        foreach (['category', 'question', 'answer', 'sortOrder', 'isActive'] as $f) {
            if (array_key_exists($f, $body)) {
                $updates[$f] = $f === 'sortOrder' ? (int) $body[$f] : $body[$f];
            }
        }
        MongoConnection::collection('FaqItem')->updateOne(['_id' => $id], ['$set' => $updates]);
        return Response::json(['faq' => MongoHelpers::findOne('FaqItem', ['_id' => $id])]);
    }

    public static function deleteFaq(Request $req): Response
    {
        MongoConnection::collection('FaqItem')->deleteOne(['_id' => (string) $req->param('id', '')]);
        return Response::json(['success' => true]);
    }

    // Gallery
    public static function gallery(Request $req): Response
    {
        return Response::json(['items' => MongoHelpers::findAll('GalleryItem', [], ['sort' => ['sortOrder' => 1, 'createdAt' => -1]])]);
    }

    public static function createGallery(Request $req): Response
    {
        $v = Validator::validate($req->body(), [
            'title' => 'required|string|min:2',
            'category' => 'optional|string',
            'location' => 'optional|string',
            'imageUrl' => 'required|string|min:1',
            'caption' => 'optional|string',
            'isFeatured' => 'optional|boolean',
            'isActive' => 'optional|boolean',
            'sortOrder' => 'optional|int',
        ]);
        $doc = [
            '_id' => MongoConnection::generateId(),
            'title' => trim((string) $v['title']),
            'category' => !empty($v['category']) ? trim((string) $v['category']) : 'Operations',
            'location' => !empty($v['location']) ? trim((string) $v['location']) : 'Delhi NCR',
            'imageUrl' => trim((string) $v['imageUrl']),
            'caption' => (string) ($v['caption'] ?? ''),
            'isFeatured' => $v['isFeatured'] ?? false,
            'isActive' => $v['isActive'] ?? true,
            'sortOrder' => isset($v['sortOrder']) ? (int) $v['sortOrder'] : 0,
            'createdAt' => MongoConnection::utcNow(),
        ];
        MongoConnection::collection('GalleryItem')->insertOne($doc);
        $item = MongoConnection::normalizeDocument($doc);
        AuditService::record('GALLERY_ITEM_ADDED', 'GalleryItem', $item['id'], ['title' => $item['title']], $req);
        return Response::json(['item' => $item], 201);
    }

    public static function updateGallery(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $body = $req->body();
        $updates = [];
        foreach (['title', 'category', 'location', 'imageUrl', 'caption', 'isFeatured', 'isActive', 'sortOrder'] as $f) {
            if (array_key_exists($f, $body)) {
                $updates[$f] = $f === 'sortOrder' ? (int) $body[$f] : $body[$f];
            }
        }
        if ($updates !== []) {
            MongoConnection::collection('GalleryItem')->updateOne(['_id' => $id], ['$set' => $updates]);
        }
        return Response::json(['item' => MongoHelpers::findOne('GalleryItem', ['_id' => $id])]);
    }

    public static function deleteGallery(Request $req): Response
    {
        MongoConnection::collection('GalleryItem')->deleteOne(['_id' => (string) $req->param('id', '')]);
        return Response::json(['success' => true]);
    }

    // Contact Inquiries
    public static function inquiries(Request $req): Response
    {
        return Response::json(['inquiries' => MongoHelpers::findAll('ContactInquiry', [], ['sort' => ['createdAt' => -1]])]);
    }

    public static function updateInquiry(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $body = $req->body();
        $updates = ['updatedAt' => MongoConnection::utcNow()];
        if (isset($body['status'])) {
            $updates['status'] = (string) $body['status'];
        }
        if (array_key_exists('adminNotes', $body)) {
            $updates['adminNotes'] = $body['adminNotes'];
        }
        MongoConnection::collection('ContactInquiry')->updateOne(['_id' => $id], ['$set' => $updates]);
        return Response::json(['inquiry' => MongoHelpers::findOne('ContactInquiry', ['_id' => $id])]);
    }

    // Notifications Broadcast
    public static function notifications(Request $req): Response
    {
        return Response::json(['notifications' => MongoHelpers::findAll('Notification', [], ['sort' => ['createdAt' => -1], 'limit' => 50])]);
    }

    public static function createNotification(Request $req): Response
    {
        $body = $req->body();
        $title = trim((string) ($body['title'] ?? ''));
        $message = trim((string) ($body['message'] ?? ''));
        $audience = (string) ($body['audience'] ?? 'ALL');
        $type = (string) ($body['type'] ?? 'PROMO');

        $doc = [
            '_id' => MongoConnection::generateId(),
            'userId' => null,
            'audience' => $audience,
            'title' => $title,
            'message' => $message,
            'type' => $type,
            'isRead' => false,
            'createdAt' => MongoConnection::utcNow(),
        ];
        MongoConnection::collection('Notification')->insertOne($doc);
        $notif = MongoConnection::normalizeDocument($doc);
        AuditService::record('NOTIFICATION_BROADCAST', 'Notification', $notif['id'], ['title' => $title, 'audience' => $audience], $req);
        return Response::json(['notification' => $notif], 201);
    }

    // Media Upload
    public static function upload(Request $req): Response
    {
        $files = $req->files();
        $saved = UploadService::saveUploadedFile($files['file'] ?? null);

        $doc = array_merge([
            '_id' => MongoConnection::generateId(),
            'uploadedById' => $req->user['id'],
            'createdAt' => MongoConnection::utcNow(),
        ], $saved);

        MongoConnection::collection('MediaUpload')->insertOne($doc);
        $record = MongoConnection::normalizeDocument($doc);

        AuditService::record('MEDIA_UPLOADED', 'MediaUpload', $record['id'], [
            'filename' => $saved['filename'],
            'sizeBytes' => $saved['sizeBytes'],
        ], $req);

        return Response::json(['upload' => $record], 201);
    }

    // Site Settings
    public static function settings(Request $req): Response
    {
        return Response::json(['settings' => PricingService::getSettingsMap()]);
    }

    public static function updateSettings(Request $req): Response
    {
        $entries = $req->body();
        $now = MongoConnection::utcNow();
        foreach ($entries as $key => $value) {
            MongoConnection::collection('SiteSetting')->updateOne(
                ['_id' => (string) $key],
                ['$set' => ['value' => (string) $value, 'updatedAt' => $now]],
                ['upsert' => true]
            );
        }
        AuditService::record('SITE_SETTINGS_UPDATED', 'SiteSetting', null, ['keys' => array_keys($entries)], $req);
        return Response::json(['success' => true]);
    }

    // Admin Users & RBAC
    public static function adminUsers(Request $req): Response
    {
        $admins = MongoHelpers::findAll('User', ['role' => 'ADMIN'], [
            'sort' => ['createdAt' => -1],
            'projection' => [
                '_id' => 1, 'name' => 1, 'email' => 1, 'phone' => 1, 'role' => 1,
                'adminRole' => 1, 'permissions' => 1, 'isBlocked' => 1, 'lastLoginAt' => 1, 'createdAt' => 1,
            ],
        ]);
        return Response::json(['admins' => $admins, 'roles' => Rbac::ADMIN_ROLES]);
    }

    public static function createAdminUser(Request $req): Response
    {
        $roleList = implode(',', array_keys(Rbac::ADMIN_ROLES));
        $v = Validator::validate($req->body(), [
            'name' => 'required|string|min:2',
            'email' => 'required|email',
            'phone' => 'optional|phone_in',
            'password' => 'required|string|min:8',
            'adminRole' => "required|in:{$roleList}",
            'permissions' => 'optional|array',
        ]);

        $email = strtolower(trim((string) $v['email']));
        if (MongoHelpers::findOne('User', ['email' => $email]) !== null) {
            throw new HttpException('User with this email already exists', 409);
        }

        $now = MongoConnection::utcNow();
        $doc = [
            '_id' => MongoConnection::generateId(),
            'name' => trim((string) $v['name']),
            'email' => $email,
            'phone' => !empty($v['phone']) ? trim((string) $v['phone']) : null,
            'passwordHash' => password_hash((string) $v['password'], PASSWORD_BCRYPT, ['cost' => 10]),
            'role' => 'ADMIN',
            'adminRole' => (string) $v['adminRole'],
            'permissions' => json_encode($v['permissions'] ?? []),
            'avatar' => null,
            'city' => 'Delhi NCR',
            'isPhoneVerified' => true,
            'isBlocked' => false,
            'lastLoginAt' => null,
            'failedLoginAttempts' => 0,
            'lockedUntil' => null,
            'createdAt' => $now,
            'updatedAt' => $now,
        ];
        MongoConnection::collection('User')->insertOne($doc);
        $admin = MongoConnection::normalizeDocument($doc);
        unset($admin['passwordHash'], $admin['failedLoginAttempts'], $admin['lockedUntil']);

        AuditService::record('ADMIN_USER_CREATED', 'User', $admin['id'], ['email' => $admin['email'], 'adminRole' => $admin['adminRole']], $req);

        return Response::json(['admin' => $admin], 201);
    }

    public static function updateAdminUser(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $body = $req->body();
        $updates = ['updatedAt' => MongoConnection::utcNow()];
        if (!empty($body['adminRole']) && isset(Rbac::ADMIN_ROLES[$body['adminRole']])) {
            $updates['adminRole'] = (string) $body['adminRole'];
        }
        if (isset($body['isBlocked']) && is_bool($body['isBlocked'])) {
            $updates['isBlocked'] = $body['isBlocked'];
        }
        if (isset($body['permissions']) && is_array($body['permissions'])) {
            $updates['permissions'] = json_encode($body['permissions']);
        }
        MongoConnection::collection('User')->updateOne(['_id' => $id], ['$set' => $updates]);
        $admin = MongoHelpers::findOne('User', ['_id' => $id], [
            'projection' => ['_id' => 1, 'name' => 1, 'email' => 1, 'adminRole' => 1, 'permissions' => 1, 'isBlocked' => 1],
        ]);
        AuditService::record('ADMIN_USER_UPDATED', 'User', $id, $updates, $req);
        return Response::json(['admin' => $admin]);
    }

    // Sessions
    public static function sessions(Request $req): Response
    {
        $sessions = MongoHelpers::findAll('AdminSession', [], ['sort' => ['createdAt' => -1], 'limit' => 40]);
        $userMap = MongoHelpers::mapByIds('User', array_column($sessions, 'userId'), ['name' => 1, 'email' => 1, 'adminRole' => 1]);
        foreach ($sessions as &$s) {
            $s['user'] = $userMap[$s['userId'] ?? ''] ?? null;
        }
        unset($s);
        return Response::json(['sessions' => $sessions]);
    }

    public static function revokeSession(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        MongoConnection::collection('AdminSession')->updateOne(
            ['_id' => $id],
            ['$set' => ['revokedAt' => MongoConnection::utcNow()]]
        );
        AuditService::record('ADMIN_SESSION_REVOKED', 'AdminSession', $id, [], $req);
        return Response::json(['session' => MongoHelpers::findOne('AdminSession', ['_id' => $id])]);
    }

    // Audit Logs
    public static function auditLogs(Request $req): Response
    {
        $entityType = trim((string) $req->query('entityType', ''));
        $q = trim((string) $req->query('q', ''));
        $filter = [];
        if ($entityType !== '' && $entityType !== 'ALL') {
            $filter['entityType'] = $entityType;
        }
        if ($q !== '') {
            $regex = MongoHelpers::regexContains($q);
            $filter['$or'] = [['action' => $regex], ['actorName' => $regex], ['details' => $regex]];
        }
        return Response::json(['logs' => MongoHelpers::findAll('AuditLog', $filter, ['sort' => ['createdAt' => -1], 'limit' => 150])]);
    }

    // Backups
    public static function listBackups(Request $req): Response
    {
        return Response::json(['backups' => BackupService::listDatabaseBackups()]);
    }

    public static function createBackup(Request $req): Response
    {
        $label = (string) ($req->body('label') ?? 'admin');
        $backup = BackupService::createDatabaseBackup($label);
        AuditService::record('DATABASE_BACKUP_CREATED', 'DatabaseBackup', null, [
            'filename' => $backup['filename'],
            'sizeBytes' => $backup['sizeBytes'],
        ], $req);
        return Response::json(['backup' => $backup], 201);
    }

    public static function downloadBackup(Request $req): Response
    {
        $safeName = basename((string) $req->param('filename', ''));
        $fullPath = BackupService::backupDir() . DIRECTORY_SEPARATOR . $safeName;
        if ($safeName === '' || !is_file($fullPath)) {
            throw new HttpException('Backup file not found', 404);
        }
        $bytes = file_get_contents($fullPath);
        if (!is_string($bytes)) {
            throw new HttpException('Unable to read backup file', 500);
        }
        return Response::text($bytes, 200, 'application/json; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $safeName . '"');
    }
}
