<?php

declare(strict_types=1);

namespace UrbanPower\Controllers;

use UrbanPower\Config\MongoConnection;
use UrbanPower\Core\HttpException;
use UrbanPower\Core\Request;
use UrbanPower\Core\Response;
use UrbanPower\Core\Validator;
use UrbanPower\Services\MongoHelpers;

/**
 * Customer & Provider Support Tickets and Notifications controller.
 * Mirrors backend/src/routes/support.js.
 */
final class SupportController
{
    public static function listTickets(Request $req): Response
    {
        $tickets = MongoHelpers::findAll(
            'SupportTicket',
            ['userId' => $req->user['id']],
            ['sort' => ['createdAt' => -1]]
        );
        return Response::json(['tickets' => $tickets]);
    }

    public static function createTicket(Request $req): Response
    {
        $v = Validator::validate($req->body(), [
            'subject' => 'required|string|min:4',
            'category' => 'optional|string|min:2',
            'message' => 'required|string|min:10',
        ]);

        $now = MongoConnection::utcNow();
        $doc = [
            '_id' => MongoConnection::generateId(),
            'userId' => $req->user['id'],
            'subject' => trim((string) $v['subject']),
            'category' => !empty($v['category']) ? trim((string) $v['category']) : 'General Inquiry',
            'message' => trim((string) $v['message']),
            'status' => 'OPEN',
            'adminReply' => null,
            'createdAt' => $now,
            'updatedAt' => $now,
        ];
        MongoConnection::collection('SupportTicket')->insertOne($doc);

        return Response::json(['ticket' => MongoConnection::normalizeDocument($doc)], 201);
    }

    public static function listNotifications(Request $req): Response
    {
        $notifications = MongoHelpers::findAll(
            'Notification',
            [
                '$or' => [
                    ['userId' => $req->user['id']],
                    ['audience' => 'ALL'],
                    ['audience' => $req->user['role']],
                ],
            ],
            ['sort' => ['createdAt' => -1], 'limit' => 30]
        );
        return Response::json(['notifications' => $notifications]);
    }

    public static function markNotificationRead(Request $req): Response
    {
        $id = (string) $req->param('id', '');
        $notif = MongoHelpers::findOne('Notification', [
            '_id' => $id,
            '$or' => [
                ['userId' => $req->user['id']],
                ['audience' => 'ALL'],
                ['audience' => $req->user['role']],
            ],
        ]);
        if ($notif === null) {
            throw new HttpException('Notification not found', 404);
        }

        MongoConnection::collection('Notification')->updateOne(
            ['_id' => $id],
            ['$set' => ['isRead' => true]]
        );

        return Response::json(['notification' => MongoHelpers::findOne('Notification', ['_id' => $id])]);
    }
}
