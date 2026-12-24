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
 * Admin Scrap Engine: Categories, Materials, Rate Updates, Bulk Updates, and Rate History.
 * Mirrors backend/src/routes/admin/scrap.js.
 */
final class ScrapController
{
    public static function categories(Request $req): Response
    {
        $cats = MongoHelpers::findAll('ScrapCategory', [], ['sort' => ['sortOrder' => 1]]);
        foreach ($cats as &$c) {
            $c['_count'] = [
                'materials' => MongoConnection::collection('ScrapMaterial')->countDocuments(['categoryId' => $c['id']]),
            ];
        }
        unset($c);

        return Response::json(['categories' => $cats]);
    }

    public static function createCategory(Request $req): Response
    {
        $v = Validator::validate($req->body(), [
            'name' => 'required|string|min:2',
            'slug' => 'optional|string',
            'description' => 'optional|string',
            'icon' => 'optional|string',
            'sortOrder' => 'optional|int',
            'isActive' => 'optional|boolean',
        ]);

        $name = trim((string) $v['name']);
        $slug = MongoHelpers::slugify(!empty($v['slug']) ? (string) $v['slug'] : $name);
        if (MongoHelpers::findOne('ScrapCategory', ['slug' => $slug]) !== null) {
            throw new HttpException('A scrap category with this slug already exists', 409);
        }

        $doc = [
            '_id' => MongoConnection::generateId(),
            'name' => $name,
            'slug' => $slug,
            'description' => !empty($v['description']) ? trim((string) $v['description']) : null,
            'icon' => !empty($v['icon']) ? trim((string) $v['icon']) : 'Recycle',
            'sortOrder' => isset($v['sortOrder']) ? (int) $v['sortOrder'] : 0,
            'isActive' => $v['isActive'] ?? true,
            'createdAt' => MongoConnection::utcNow(),
        ];
        MongoConnection::collection('ScrapCategory')->insertOne($doc);
        $cat = MongoConnection::normalizeDocument($doc);

        AuditService::record('SCRAP_CATEGORY_CREATED', 'ScrapCategory', $cat['id'], ['name' => $cat['name']], $req);

        return Response::json(['category' => $cat], 201);
    }

    public static function updateCategory(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        if (MongoHelpers::findOne('ScrapCategory', ['_id' => $id]) === null) {
            throw new HttpException('Scrap category not found', 404);
        }
        $body = $req->body();
        $updates = [];
        foreach (['name', 'slug', 'description', 'icon', 'sortOrder', 'isActive'] as $f) {
            if (array_key_exists($f, $body)) {
                $updates[$f] = $body[$f];
            }
        }
        if ($updates !== []) {
            MongoConnection::collection('ScrapCategory')->updateOne(['_id' => $id], ['$set' => $updates]);
        }

        return Response::json(['category' => MongoHelpers::findOne('ScrapCategory', ['_id' => $id])]);
    }

    public static function deleteCategory(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        MongoConnection::collection('ScrapMaterial')->deleteMany(['categoryId' => $id]);
        MongoConnection::collection('ScrapCategory')->deleteOne(['_id' => $id]);
        return Response::json(['success' => true]);
    }

    public static function materials(Request $req): Response
    {
        $categoryId = trim((string) $req->query('categoryId', ''));
        $unit = trim((string) $req->query('unit', ''));
        $published = trim((string) $req->query('published', ''));
        $q = trim((string) $req->query('q', ''));

        $filter = [];
        if ($categoryId !== '' && $categoryId !== 'ALL') {
            $filter['categoryId'] = $categoryId;
        }
        if (in_array($unit, ['KG', 'PIECE'], true)) {
            $filter['unit'] = $unit;
        }
        if ($published === 'true') {
            $filter['isPublished'] = true;
        } elseif ($published === 'false') {
            $filter['isPublished'] = false;
        }
        if ($q !== '') {
            $regex = MongoHelpers::regexContains($q);
            $filter['$or'] = [['name' => $regex], ['description' => $regex]];
        }

        $materials = MongoHelpers::findAll('ScrapMaterial', $filter, ['sort' => ['name' => 1]]);
        $catMap = MongoHelpers::mapByIds('ScrapCategory', array_column($materials, 'categoryId'));
        foreach ($materials as &$m) {
            $m['category'] = $catMap[$m['categoryId'] ?? ''] ?? null;
        }
        unset($m);

        return Response::json(['materials' => $materials]);
    }

    public static function createMaterial(Request $req): Response
    {
        $v = Validator::validate($req->body(), [
            'categoryId' => 'required|string|min:1',
            'name' => 'required|string|min:2',
            'description' => 'optional|string',
            'unit' => 'optional|in:KG,PIECE',
            'customerRate' => 'required|numeric|min:0',
            'dealerRate' => 'required|numeric|min:0',
            'minQuantity' => 'optional|numeric|min:0',
            'isActive' => 'optional|boolean',
            'isPublished' => 'optional|boolean',
            'effectiveDate' => 'optional|string',
            'reason' => 'optional|string|max:240',
        ]);

        $name = trim((string) $v['name']);
        $slug = MongoHelpers::slugify($name) . '-' . substr(bin2hex(random_bytes(3)), 0, 5);
        $now = MongoConnection::utcNow();
        $effDate = !empty($v['effectiveDate']) ? MongoConnection::toUtcDateTime((string) $v['effectiveDate']) : $now;

        $doc = [
            '_id' => MongoConnection::generateId(),
            'categoryId' => (string) $v['categoryId'],
            'name' => $name,
            'slug' => $slug,
            'description' => !empty($v['description']) ? trim((string) $v['description']) : null,
            'unit' => $v['unit'] ?? 'KG',
            'customerRate' => (float) $v['customerRate'],
            'dealerRate' => (float) $v['dealerRate'],
            'minQuantity' => isset($v['minQuantity']) && (float) $v['minQuantity'] > 0 ? (float) $v['minQuantity'] : 1.0,
            'isActive' => $v['isActive'] ?? true,
            'isPublished' => $v['isPublished'] ?? true,
            'effectiveDate' => $effDate,
            'updatedById' => $req->user['id'],
            'createdAt' => $now,
            'updatedAt' => $now,
        ];
        MongoConnection::collection('ScrapMaterial')->insertOne($doc);
        $mat = MongoConnection::normalizeDocument($doc);
        $mat['category'] = MongoHelpers::findOne('ScrapCategory', ['_id' => $mat['categoryId']]);

        MongoConnection::collection('ScrapRateHistory')->insertOne([
            '_id' => MongoConnection::generateId(),
            'materialId' => $mat['id'],
            'previousCustomerRate' => null,
            'newCustomerRate' => $mat['customerRate'],
            'previousDealerRate' => null,
            'newDealerRate' => $mat['dealerRate'],
            'unit' => $mat['unit'],
            'effectiveDate' => $effDate,
            'changedById' => $req->user['id'],
            'changedByName' => $req->user['name'],
            'reason' => !empty($v['reason']) ? trim((string) $v['reason']) : 'Initial material rate published',
            'createdAt' => $now,
        ]);

        AuditService::record('SCRAP_MATERIAL_CREATED', 'ScrapMaterial', $mat['id'], [
            'name' => $mat['name'],
            'customerRate' => $mat['customerRate'],
            'dealerRate' => $mat['dealerRate'],
        ], $req);

        return Response::json(['material' => $mat], 201);
    }

    public static function updateMaterial(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $existing = MongoHelpers::findOne('ScrapMaterial', ['_id' => $id]);
        if ($existing === null) {
            throw new HttpException('Scrap material not found', 404);
        }

        $body = $req->body();
        $updates = ['updatedAt' => MongoConnection::utcNow(), 'updatedById' => $req->user['id']];
        foreach (['categoryId', 'name', 'description', 'unit', 'isActive', 'isPublished'] as $f) {
            if (array_key_exists($f, $body)) {
                $updates[$f] = $body[$f];
            }
        }
        foreach (['customerRate', 'dealerRate', 'minQuantity'] as $nf) {
            if (array_key_exists($nf, $body)) {
                $updates[$nf] = (float) $body[$nf];
            }
        }

        MongoConnection::collection('ScrapMaterial')->updateOne(['_id' => $id], ['$set' => $updates]);
        $mat = MongoHelpers::findOne('ScrapMaterial', ['_id' => $id]);
        $mat['category'] = MongoHelpers::findOne('ScrapCategory', ['_id' => $mat['categoryId']]);

        AuditService::record('SCRAP_MATERIAL_UPDATED', 'ScrapMaterial', $id, $updates, $req);

        return Response::json(['material' => $mat]);
    }

    public static function updateMaterialRate(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $v = Validator::validate($req->body(), [
            'customerRate' => 'required|numeric|min:0',
            'dealerRate' => 'required|numeric|min:0',
            'effectiveDate' => 'optional|string',
            'reason' => 'optional|string|max:240',
        ]);

        $existing = MongoHelpers::findOne('ScrapMaterial', ['_id' => $id]);
        if ($existing === null) {
            throw new HttpException('Scrap material not found', 404);
        }

        $now = MongoConnection::utcNow();
        $effDate = !empty($v['effectiveDate']) ? MongoConnection::toUtcDateTime((string) $v['effectiveDate']) : $now;

        MongoConnection::collection('ScrapMaterial')->updateOne(
            ['_id' => $id],
            [
                '$set' => [
                    'customerRate' => (float) $v['customerRate'],
                    'dealerRate' => (float) $v['dealerRate'],
                    'effectiveDate' => $effDate,
                    'updatedById' => $req->user['id'],
                    'updatedAt' => $now,
                ],
            ]
        );

        MongoConnection::collection('ScrapRateHistory')->insertOne([
            '_id' => MongoConnection::generateId(),
            'materialId' => $id,
            'previousCustomerRate' => (float) $existing['customerRate'],
            'newCustomerRate' => (float) $v['customerRate'],
            'previousDealerRate' => (float) $existing['dealerRate'],
            'newDealerRate' => (float) $v['dealerRate'],
            'unit' => $existing['unit'],
            'effectiveDate' => $effDate,
            'changedById' => $req->user['id'],
            'changedByName' => $req->user['name'],
            'reason' => !empty($v['reason']) ? trim((string) $v['reason']) : 'Admin live rate update',
            'createdAt' => $now,
        ]);

        $updated = MongoHelpers::findOne('ScrapMaterial', ['_id' => $id]);
        $updated['category'] = MongoHelpers::findOne('ScrapCategory', ['_id' => $updated['categoryId']]);

        AuditService::record('SCRAP_RATE_UPDATED', 'ScrapMaterial', $id, [
            'name' => $existing['name'],
            'oldCustomer' => $existing['customerRate'],
            'newCustomer' => (float) $v['customerRate'],
            'oldDealer' => $existing['dealerRate'],
            'newDealer' => (float) $v['dealerRate'],
        ], $req);

        return Response::json(['material' => $updated]);
    }

    public static function bulkUpdateRates(Request $req): Response
    {
        $v = Validator::validate($req->body(), [
            'categoryId' => 'optional|string',
            'mode' => 'required|in:PERCENT,FLAT',
            'customerDelta' => 'required|numeric',
            'dealerDelta' => 'required|numeric',
            'reason' => 'required|string|min:2',
        ]);

        $filter = [];
        if (!empty($v['categoryId']) && $v['categoryId'] !== 'ALL') {
            $filter['categoryId'] = (string) $v['categoryId'];
        }

        $materials = MongoHelpers::findAll('ScrapMaterial', $filter);
        $now = MongoConnection::utcNow();
        $mode = (string) $v['mode'];
        $cDelta = (float) $v['customerDelta'];
        $dDelta = (float) $v['dealerDelta'];

        foreach ($materials as $m) {
            $oldC = (float) $m['customerRate'];
            $oldD = (float) $m['dealerRate'];
            $newC = $mode === 'PERCENT' ? round($oldC * (1 + $cDelta / 100), 2) : round($oldC + $cDelta, 2);
            $newD = $mode === 'PERCENT' ? round($oldD * (1 + $dDelta / 100), 2) : round($oldD + $dDelta, 2);
            $newC = max(0.0, $newC);
            $newD = max(0.0, $newD);

            MongoConnection::collection('ScrapMaterial')->updateOne(
                ['_id' => $m['id']],
                [
                    '$set' => [
                        'customerRate' => $newC,
                        'dealerRate' => $newD,
                        'effectiveDate' => $now,
                        'updatedById' => $req->user['id'],
                        'updatedAt' => $now,
                    ],
                ]
            );

            MongoConnection::collection('ScrapRateHistory')->insertOne([
                '_id' => MongoConnection::generateId(),
                'materialId' => $m['id'],
                'previousCustomerRate' => $oldC,
                'newCustomerRate' => $newC,
                'previousDealerRate' => $oldD,
                'newDealerRate' => $newD,
                'unit' => $m['unit'],
                'effectiveDate' => $now,
                'changedById' => $req->user['id'],
                'changedByName' => $req->user['name'],
                'reason' => trim((string) $v['reason']),
                'createdAt' => $now,
            ]);
        }

        AuditService::record('SCRAP_BULK_RATE_UPDATE', 'ScrapMaterial', null, [
            'updatedCount' => count($materials),
            'mode' => $mode,
            'customerDelta' => $cDelta,
            'dealerDelta' => $dDelta,
        ], $req);

        return Response::json(['updatedCount' => count($materials)]);
    }

    public static function deleteMaterial(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        MongoConnection::collection('ScrapRateHistory')->deleteMany(['materialId' => $id]);
        MongoConnection::collection('ScrapMaterial')->deleteOne(['_id' => $id]);
        AuditService::record('SCRAP_MATERIAL_DELETED', 'ScrapMaterial', $id, [], $req);
        return Response::json(['success' => true]);
    }

    public static function history(Request $req): Response
    {
        $materialId = trim((string) $req->query('materialId', ''));
        $filter = $materialId !== '' ? ['materialId' => $materialId] : [];
        $history = MongoHelpers::findAll('ScrapRateHistory', $filter, ['sort' => ['createdAt' => -1], 'limit' => 100]);
        $matMap = MongoHelpers::mapByIds('ScrapMaterial', array_column($history, 'materialId'), ['name' => 1, 'unit' => 1]);
        foreach ($history as &$h) {
            $h['material'] = $matMap[$h['materialId'] ?? ''] ?? null;
        }
        unset($h);

        return Response::json(['history' => $history]);
    }
}
