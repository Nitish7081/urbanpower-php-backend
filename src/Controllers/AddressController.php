<?php

declare(strict_types=1);

namespace UrbanPower\Controllers;

use UrbanPower\Config\MongoConnection;
use UrbanPower\Core\HttpException;
use UrbanPower\Core\Request;
use UrbanPower\Core\Response;
use UrbanPower\Core\Validator;

/**
 * Customer Address CRUD controller with strict user ownership checks.
 */
final class AddressController
{
    public static function list(Request $req): Response
    {
        $cursor = MongoConnection::collection('Address')->find(
            ['userId' => $req->user['id']],
            ['sort' => ['isDefault' => -1, 'createdAt' => -1]]
        );

        $addresses = [];
        foreach ($cursor as $doc) {
            $addresses[] = MongoConnection::normalizeDocument($doc);
        }

        return Response::json(['addresses' => $addresses]);
    }

    public static function create(Request $req): Response
    {
        $v = Validator::validate($req->body(), [
            'label' => 'optional|string|min:1|max:30',
            'fullAddress' => 'required|string|min:5',
            'landmark' => 'optional|string',
            'city' => 'required|string|min:2',
            'state' => 'optional|string|min:2',
            'pincode' => 'required|pincode_in',
            'isDefault' => 'optional|boolean',
        ]);

        $col = MongoConnection::collection('Address');
        $count = $col->countDocuments(['userId' => $req->user['id']]);
        $shouldBeDefault = !empty($v['isDefault']) || $count === 0;

        if ($shouldBeDefault) {
            $col->updateMany(
                ['userId' => $req->user['id']],
                ['$set' => ['isDefault' => false]]
            );
        }

        $doc = [
            '_id' => MongoConnection::generateId(),
            'userId' => $req->user['id'],
            'label' => isset($v['label']) && trim((string) $v['label']) !== '' ? trim((string) $v['label']) : 'Home',
            'fullAddress' => trim((string) $v['fullAddress']),
            'landmark' => isset($v['landmark']) && trim((string) $v['landmark']) !== '' ? trim((string) $v['landmark']) : null,
            'city' => trim((string) $v['city']),
            'state' => isset($v['state']) && trim((string) $v['state']) !== '' ? trim((string) $v['state']) : 'Delhi',
            'pincode' => trim((string) $v['pincode']),
            'isDefault' => $shouldBeDefault,
            'createdAt' => MongoConnection::utcNow(),
        ];

        $col->insertOne($doc);

        return Response::json([
            'address' => MongoConnection::normalizeDocument($doc),
        ], 201);
    }

    public static function update(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $col = MongoConnection::collection('Address');

        $existing = $col->findOne(['_id' => $id, 'userId' => $req->user['id']]);
        if ($existing === null) {
            throw new HttpException('Address not found', 404);
        }

        $v = Validator::validate($req->body(), [
            'label' => 'optional|string|min:1|max:30',
            'fullAddress' => 'optional|string|min:5',
            'landmark' => 'optional|nullable|string',
            'city' => 'optional|string|min:2',
            'state' => 'optional|string|min:2',
            'pincode' => 'optional|pincode_in',
            'isDefault' => 'optional|boolean',
        ]);

        if (!empty($v['isDefault'])) {
            $col->updateMany(
                ['userId' => $req->user['id']],
                ['$set' => ['isDefault' => false]]
            );
        }

        $updates = [];
        foreach (['label', 'fullAddress', 'landmark', 'city', 'state', 'pincode', 'isDefault'] as $field) {
            if (array_key_exists($field, $v)) {
                $updates[$field] = is_string($v[$field]) ? trim($v[$field]) : $v[$field];
            }
        }

        if ($updates !== []) {
            $col->updateOne(['_id' => $id, 'userId' => $req->user['id']], ['$set' => $updates]);
        }

        $updated = $col->findOne(['_id' => $id]);

        return Response::json([
            'address' => MongoConnection::normalizeDocument($updated),
        ]);
    }

    public static function delete(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $col = MongoConnection::collection('Address');

        $existing = $col->findOne(['_id' => $id, 'userId' => $req->user['id']]);
        if ($existing === null) {
            throw new HttpException('Address not found', 404);
        }

        $col->deleteOne(['_id' => $id, 'userId' => $req->user['id']]);

        return Response::json(['success' => true]);
    }
}
