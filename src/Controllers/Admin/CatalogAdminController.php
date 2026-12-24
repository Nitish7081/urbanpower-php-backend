<?php

declare(strict_types=1);

namespace UrbanPower\Controllers\Admin;

use UrbanPower\Config\MongoConnection;
use UrbanPower\Core\HttpException;
use UrbanPower\Core\Request;
use UrbanPower\Core\Response;
use UrbanPower\Core\Validator;
use UrbanPower\Services\AuditService;
use UrbanPower\Services\MongoHelpers;

/**
 * Admin Catalog, Services, Beauty Academy & Reviews controller.
 * Mirrors backend/src/routes/admin/catalogAdmin.js.
 */
final class CatalogAdminController
{
    public static function categories(Request $req): Response
    {
        $categories = MongoHelpers::findAll('Category', [], ['sort' => ['sortOrder' => 1]]);
        $subs = MongoHelpers::findAll('Subcategory', [], ['sort' => ['sortOrder' => 1]]);
        $subsByCat = [];
        foreach ($subs as $sub) {
            $subsByCat[$sub['categoryId']][] = $sub;
        }
        foreach ($categories as &$c) {
            $c['subcategories'] = $subsByCat[$c['id']] ?? [];
            $c['_count'] = [
                'services' => MongoConnection::collection('Service')->countDocuments(['categoryId' => $c['id']]),
            ];
        }
        unset($c);

        return Response::json(['categories' => $categories]);
    }

    public static function createCategory(Request $req): Response
    {
        $body = $req->body();
        $name = trim((string) ($body['name'] ?? ''));
        if ($name === '') {
            throw new HttpException('Category name is required', 400);
        }
        $slug = MongoHelpers::slugify($name);
        if (MongoHelpers::findOne('Category', ['slug' => $slug]) !== null) {
            throw new HttpException('A category with this slug already exists', 409);
        }

        $doc = [
            '_id' => MongoConnection::generateId(),
            'name' => $name,
            'slug' => $slug,
            'description' => (string) ($body['description'] ?? ''),
            'icon' => (string) ($body['icon'] ?? 'Sparkles'),
            'color' => (string) ($body['color'] ?? '#8B5CF6'),
            'isActive' => true,
            'sortOrder' => (int) ($body['sortOrder'] ?? 0),
            'createdAt' => MongoConnection::utcNow(),
        ];
        MongoConnection::collection('Category')->insertOne($doc);
        $cat = MongoConnection::normalizeDocument($doc);

        AuditService::record('CATEGORY_CREATED', 'Category', $cat['id'], ['name' => $name], $req);

        return Response::json(['category' => $cat], 201);
    }

    public static function updateCategory(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        if (MongoHelpers::findOne('Category', ['_id' => $id]) === null) {
            throw new HttpException('Category not found', 404);
        }
        $body = $req->body();
        $updates = [];
        foreach (['name', 'description', 'icon', 'color', 'isActive', 'sortOrder'] as $f) {
            if (array_key_exists($f, $body)) {
                $updates[$f] = $f === 'sortOrder' ? (int) $body[$f] : $body[$f];
            }
        }
        if ($updates !== []) {
            MongoConnection::collection('Category')->updateOne(['_id' => $id], ['$set' => $updates]);
        }

        return Response::json(['category' => MongoHelpers::findOne('Category', ['_id' => $id])]);
    }

    public static function deleteCategory(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        MongoConnection::collection('Subcategory')->deleteMany(['categoryId' => $id]);
        MongoConnection::collection('Service')->deleteMany(['categoryId' => $id]);
        MongoConnection::collection('Category')->deleteOne(['_id' => $id]);
        return Response::json(['success' => true]);
    }

    public static function createSubcategory(Request $req): Response
    {
        $categoryId = (string) $req->param('id', '');
        $body = $req->body();
        $name = trim((string) ($body['name'] ?? ''));
        if ($name === '') {
            throw new HttpException('Subcategory name is required', 400);
        }
        $slug = MongoHelpers::slugify($name);
        $doc = [
            '_id' => MongoConnection::generateId(),
            'categoryId' => $categoryId,
            'name' => $name,
            'slug' => $slug,
            'description' => !empty($body['description']) ? (string) $body['description'] : null,
            'isActive' => true,
            'sortOrder' => (int) ($body['sortOrder'] ?? 0),
        ];
        MongoConnection::collection('Subcategory')->insertOne($doc);

        return Response::json(['subcategory' => MongoConnection::normalizeDocument($doc)], 201);
    }

    public static function services(Request $req): Response
    {
        $categoryId = trim((string) $req->query('categoryId', ''));
        $serviceType = trim((string) $req->query('serviceType', ''));
        $q = trim((string) $req->query('q', ''));

        $filter = [];
        if ($categoryId !== '' && $categoryId !== 'ALL') {
            $filter['categoryId'] = $categoryId;
        }
        if ($serviceType !== '' && $serviceType !== 'ALL') {
            $filter['serviceType'] = $serviceType;
        }
        if ($q !== '') {
            $regex = MongoHelpers::regexContains($q);
            $filter['$or'] = [['title' => $regex], ['shortDesc' => $regex]];
        }

        $services = MongoHelpers::findAll('Service', $filter, ['sort' => ['createdAt' => -1]]);
        $catMap = MongoHelpers::mapByIds('Category', array_column($services, 'categoryId'));
        $subMap = MongoHelpers::mapByIds('Subcategory', array_column($services, 'subcategoryId'));

        foreach ($services as &$s) {
            $s['category'] = $catMap[$s['categoryId'] ?? ''] ?? null;
            $s['subcategory'] = $subMap[$s['subcategoryId'] ?? ''] ?? null;
            $s = MongoHelpers::parseService($s);
        }
        unset($s);

        return Response::json(['services' => $services]);
    }

    public static function createService(Request $req): Response
    {
        $body = $req->body();
        $title = trim((string) ($body['title'] ?? ''));
        $categoryId = trim((string) ($body['categoryId'] ?? ''));
        if ($title === '' || $categoryId === '') {
            throw new HttpException('Service title and categoryId are required', 400);
        }

        $slug = MongoHelpers::slugify($title) . '-' . substr(bin2hex(random_bytes(3)), 0, 5);
        $now = MongoConnection::utcNow();

        $inclusions = $body['inclusions'] ?? ['Verified Urban Power Specialist', '30-Day Service Warranty'];
        $exclusions = $body['exclusions'] ?? ['Spare parts charged at MRP if required'];

        $doc = [
            '_id' => MongoConnection::generateId(),
            'categoryId' => $categoryId,
            'subcategoryId' => !empty($body['subcategoryId']) ? (string) $body['subcategoryId'] : null,
            'title' => $title,
            'slug' => $slug,
            'shortDesc' => (string) ($body['shortDesc'] ?? ''),
            'description' => (string) ($body['description'] ?? $body['shortDesc'] ?? ''),
            'price' => (float) ($body['price'] ?? 0),
            'originalPrice' => !empty($body['originalPrice']) ? (float) $body['originalPrice'] : null,
            'unitLabel' => (string) ($body['unitLabel'] ?? 'per service'),
            'serviceType' => (string) ($body['serviceType'] ?? 'STANDARD'),
            'durationMinutes' => (int) ($body['durationMinutes'] ?? 60),
            'rating' => 4.8,
            'reviewCount' => 0,
            'inclusions' => is_array($inclusions) ? json_encode($inclusions) : (string) $inclusions,
            'exclusions' => is_array($exclusions) ? json_encode($exclusions) : (string) $exclusions,
            'imageUrl' => !empty($body['imageUrl']) ? (string) $body['imageUrl'] : null,
            'sku' => !empty($body['sku']) ? (string) $body['sku'] : null,
            'stockQty' => isset($body['stockQty']) && $body['stockQty'] !== '' && $body['stockQty'] !== null ? (int) $body['stockQty'] : null,
            'discountPercent' => isset($body['discountPercent']) && $body['discountPercent'] !== '' && $body['discountPercent'] !== null ? (float) $body['discountPercent'] : null,
            'badge' => !empty($body['badge']) ? (string) $body['badge'] : null,
            'isFeatured' => (bool) ($body['isFeatured'] ?? false),
            'isActive' => true,
            'createdAt' => $now,
            'updatedAt' => $now,
        ];

        MongoConnection::collection('Service')->insertOne($doc);
        $svc = MongoConnection::normalizeDocument($doc);
        $svc['category'] = MongoHelpers::findOne('Category', ['_id' => $categoryId]);

        AuditService::record('SERVICE_CREATED', 'Service', $svc['id'], ['title' => $title, 'price' => $svc['price']], $req);

        return Response::json(['service' => MongoHelpers::parseService($svc)], 201);
    }

    public static function updateService(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        if (MongoHelpers::findOne('Service', ['_id' => $id]) === null) {
            throw new HttpException('Service not found', 404);
        }

        $body = $req->body();
        $updates = ['updatedAt' => MongoConnection::utcNow()];
        foreach (['title', 'shortDesc', 'description', 'unitLabel', 'serviceType', 'imageUrl', 'sku', 'badge', 'categoryId', 'subcategoryId'] as $f) {
            if (array_key_exists($f, $body)) {
                $updates[$f] = $body[$f];
            }
        }
        foreach (['isFeatured', 'isActive'] as $bf) {
            if (array_key_exists($bf, $body)) {
                $updates[$bf] = (bool) $body[$bf];
            }
        }
        if (array_key_exists('price', $body)) {
            $updates['price'] = (float) $body['price'];
        }
        if (array_key_exists('originalPrice', $body)) {
            $updates['originalPrice'] = $body['originalPrice'] ? (float) $body['originalPrice'] : null;
        }
        if (array_key_exists('durationMinutes', $body)) {
            $updates['durationMinutes'] = (int) $body['durationMinutes'];
        }
        if (array_key_exists('stockQty', $body)) {
            $updates['stockQty'] = $body['stockQty'] !== null && $body['stockQty'] !== '' ? (int) $body['stockQty'] : null;
        }
        if (array_key_exists('discountPercent', $body)) {
            $updates['discountPercent'] = $body['discountPercent'] !== null && $body['discountPercent'] !== '' ? (float) $body['discountPercent'] : null;
        }
        if (isset($body['inclusions'])) {
            $updates['inclusions'] = is_array($body['inclusions']) ? json_encode($body['inclusions']) : (string) $body['inclusions'];
        }
        if (isset($body['exclusions'])) {
            $updates['exclusions'] = is_array($body['exclusions']) ? json_encode($body['exclusions']) : (string) $body['exclusions'];
        }

        MongoConnection::collection('Service')->updateOne(['_id' => $id], ['$set' => $updates]);
        $svc = MongoHelpers::findOne('Service', ['_id' => $id]);

        AuditService::record('SERVICE_UPDATED', 'Service', $id, ['title' => $svc['title']], $req);

        return Response::json(['service' => MongoHelpers::parseService($svc)]);
    }

    public static function deleteService(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        MongoConnection::collection('Service')->deleteOne(['_id' => $id]);
        AuditService::record('SERVICE_DELETED', 'Service', $id, [], $req);
        return Response::json(['success' => true]);
    }

    public static function courses(Request $req): Response
    {
        $courses = MongoHelpers::findAll('AcademyCourse', [], ['sort' => ['createdAt' => -1]]);
        foreach ($courses as &$c) {
            $c['_count'] = [
                'enrollments' => MongoConnection::collection('CourseEnrollment')->countDocuments(['courseId' => $c['id']]),
            ];
            $c = MongoHelpers::parseCourse($c);
        }
        unset($c);

        return Response::json(['courses' => $courses]);
    }

    public static function createCourse(Request $req): Response
    {
        $v = Validator::validate($req->body(), [
            'title' => 'required|string|min:2',
            'category' => 'optional|string',
            'duration' => 'required|string|min:2',
            'fee' => 'required|numeric|min:0',
            'originalFee' => 'optional|nullable|numeric',
            'shortDesc' => 'required|string|min:3',
            'description' => 'optional|string',
            'syllabus' => 'optional|array',
            'highlights' => 'optional|array',
            'certificateSupported' => 'optional|boolean',
            'seatsTotal' => 'optional|int|min:1',
            'seatsAvailable' => 'optional|int|min:0',
            'imageUrl' => 'optional|nullable|string',
            'isActive' => 'optional|boolean',
        ]);

        $title = trim((string) $v['title']);
        $slug = MongoHelpers::slugify($title) . '-' . substr(bin2hex(random_bytes(3)), 0, 5);
        $now = MongoConnection::utcNow();

        $doc = [
            '_id' => MongoConnection::generateId(),
            'title' => $title,
            'slug' => $slug,
            'category' => !empty($v['category']) ? trim((string) $v['category']) : 'Bridal & Makeup',
            'duration' => trim((string) $v['duration']),
            'fee' => (float) $v['fee'],
            'originalFee' => isset($v['originalFee']) && $v['originalFee'] !== null ? (float) $v['originalFee'] : null,
            'shortDesc' => trim((string) $v['shortDesc']),
            'description' => !empty($v['description']) ? trim((string) $v['description']) : trim((string) $v['shortDesc']),
            'syllabus' => json_encode($v['syllabus'] ?? []),
            'highlights' => json_encode($v['highlights'] ?? []),
            'certificateSupported' => $v['certificateSupported'] ?? true,
            'seatsTotal' => isset($v['seatsTotal']) ? (int) $v['seatsTotal'] : 20,
            'seatsAvailable' => isset($v['seatsAvailable']) ? (int) $v['seatsAvailable'] : 15,
            'imageUrl' => !empty($v['imageUrl']) ? trim((string) $v['imageUrl']) : null,
            'isActive' => $v['isActive'] ?? true,
            'createdAt' => $now,
            'updatedAt' => $now,
        ];
        MongoConnection::collection('AcademyCourse')->insertOne($doc);
        $course = MongoHelpers::parseCourse(MongoConnection::normalizeDocument($doc));

        AuditService::record('ACADEMY_COURSE_CREATED', 'AcademyCourse', $course['id'], ['title' => $course['title']], $req);

        return Response::json(['course' => $course], 201);
    }

    public static function updateCourse(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        if (MongoHelpers::findOne('AcademyCourse', ['_id' => $id]) === null) {
            throw new HttpException('Course not found', 404);
        }

        $body = $req->body();
        $updates = ['updatedAt' => MongoConnection::utcNow()];
        foreach (['title', 'category', 'duration', 'shortDesc', 'description', 'imageUrl'] as $f) {
            if (array_key_exists($f, $body)) {
                $updates[$f] = $body[$f];
            }
        }
        foreach (['certificateSupported', 'isActive'] as $bf) {
            if (array_key_exists($bf, $body)) {
                $updates[$bf] = (bool) $body[$bf];
            }
        }
        foreach (['fee', 'originalFee'] as $nf) {
            if (array_key_exists($nf, $body)) {
                $updates[$nf] = $body[$nf] !== null && $body[$nf] !== '' ? (float) $body[$nf] : null;
            }
        }
        foreach (['seatsTotal', 'seatsAvailable'] as $if) {
            if (array_key_exists($if, $body)) {
                $updates[$if] = (int) $body[$if];
            }
        }
        if (isset($body['syllabus'])) {
            $updates['syllabus'] = is_array($body['syllabus']) ? json_encode($body['syllabus']) : (string) $body['syllabus'];
        }
        if (isset($body['highlights'])) {
            $updates['highlights'] = is_array($body['highlights']) ? json_encode($body['highlights']) : (string) $body['highlights'];
        }

        MongoConnection::collection('AcademyCourse')->updateOne(['_id' => $id], ['$set' => $updates]);
        $course = MongoHelpers::parseCourse(MongoHelpers::findOne('AcademyCourse', ['_id' => $id]));

        return Response::json(['course' => $course]);
    }

    public static function deleteCourse(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        MongoConnection::collection('CourseEnrollment')->deleteMany(['courseId' => $id]);
        MongoConnection::collection('AcademyCourse')->deleteOne(['_id' => $id]);
        return Response::json(['success' => true]);
    }

    public static function enrollments(Request $req): Response
    {
        $enrollments = MongoHelpers::findAll('CourseEnrollment', [], ['sort' => ['createdAt' => -1]]);
        $courseMap = MongoHelpers::mapByIds('AcademyCourse', array_column($enrollments, 'courseId'), ['title' => 1, 'fee' => 1, 'duration' => 1]);
        foreach ($enrollments as &$e) {
            $e['course'] = $courseMap[$e['courseId'] ?? ''] ?? null;
        }
        unset($e);

        return Response::json(['enrollments' => $enrollments]);
    }

    public static function updateEnrollment(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        if (MongoHelpers::findOne('CourseEnrollment', ['_id' => $id]) === null) {
            throw new HttpException('Enrollment not found', 404);
        }

        $body = $req->body();
        $updates = ['updatedAt' => MongoConnection::utcNow()];
        foreach (['status', 'paymentStatus', 'certificateNumber', 'notes'] as $f) {
            if (array_key_exists($f, $body)) {
                $updates[$f] = $body[$f];
            }
        }
        if (array_key_exists('feePaid', $body)) {
            $updates['feePaid'] = (float) $body['feePaid'];
        }

        MongoConnection::collection('CourseEnrollment')->updateOne(['_id' => $id], ['$set' => $updates]);
        $enrollment = MongoHelpers::findOne('CourseEnrollment', ['_id' => $id]);

        AuditService::record('ACADEMY_ENROLLMENT_UPDATED', 'CourseEnrollment', $id, [
            'status' => $enrollment['status'],
            'paymentStatus' => $enrollment['paymentStatus'],
        ], $req);

        return Response::json(['enrollment' => $enrollment]);
    }

    public static function reviews(Request $req): Response
    {
        $reviews = MongoHelpers::findAll('Review', [], ['sort' => ['createdAt' => -1]]);
        $custMap = MongoHelpers::mapByIds('User', array_column($reviews, 'customerId'), ['name' => 1, 'city' => 1]);
        $svcMap = MongoHelpers::mapByIds('Service', array_column($reviews, 'serviceId'), ['title' => 1]);
        foreach ($reviews as &$r) {
            $r['customer'] = $custMap[$r['customerId'] ?? ''] ?? null;
            $r['service'] = $svcMap[$r['serviceId'] ?? ''] ?? null;
        }
        unset($r);

        return Response::json(['reviews' => $reviews]);
    }

    public static function updateReview(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $isApproved = (bool) ($req->body('isApproved') ?? true);
        MongoConnection::collection('Review')->updateOne(['_id' => $id], ['$set' => ['isApproved' => $isApproved]]);
        return Response::json(['review' => MongoHelpers::findOne('Review', ['_id' => $id])]);
    }

    public static function deleteReview(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        MongoConnection::collection('Review')->deleteOne(['_id' => $id]);
        return Response::json(['success' => true]);
    }
}
