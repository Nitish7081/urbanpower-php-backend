<?php

declare(strict_types=1);

namespace UrbanPower\Config;

/**
 * Role-Based Access Control definitions matching backend/src/config/rbac.js.
 */
final class Rbac
{
    public const ADMIN_ROLES = [
        'SUPER_ADMIN' => [
            'label' => 'Super Admin',
            'description' => 'Full unrestricted platform, security, user, RBAC, and backup control.',
            'permissions' => ['*'],
        ],
        'OPERATIONS_MANAGER' => [
            'label' => 'Operations Manager',
            'description' => 'Manage customers, bookings, partner assignments, and support tickets.',
            'permissions' => [
                'analytics:read',
                'customers:read',
                'customers:write',
                'bookings:read',
                'bookings:write',
                'providers:read',
                'providers:write',
                'services:read',
                'tickets:read',
                'tickets:write',
                'reports:read',
            ],
        ],
        'FINANCE_MANAGER' => [
            'label' => 'Finance Manager',
            'description' => 'Manage payments, refunds, partner payouts, coupons, and financial reports.',
            'permissions' => [
                'analytics:read',
                'bookings:read',
                'payments:read',
                'payments:write',
                'payouts:read',
                'payouts:write',
                'coupons:read',
                'coupons:write',
                'reports:read',
            ],
        ],
        'SCRAP_MANAGER' => [
            'label' => 'Scrap Manager',
            'description' => 'Manage scrap categories, materials, live customer & dealer rates, and scrap pickups.',
            'permissions' => [
                'analytics:read',
                'scrap:read',
                'scrap:write',
                'bookings:read',
                'bookings:write',
                'reports:read',
            ],
        ],
        'SERVICE_MANAGER' => [
            'label' => 'Service Manager',
            'description' => 'Manage categories, salon, grocery, home services, beauty academy courses & enrollments.',
            'permissions' => [
                'analytics:read',
                'categories:read',
                'categories:write',
                'services:read',
                'services:write',
                'academy:read',
                'academy:write',
                'bookings:read',
                'bookings:write',
                'reviews:read',
                'reviews:write',
                'reports:read',
            ],
        ],
        'PARTNER_MANAGER' => [
            'label' => 'Partner Manager',
            'description' => 'Verify & manage dealer, technician, beautician, and scrap partner applications.',
            'permissions' => [
                'analytics:read',
                'providers:read',
                'providers:write',
                'partners:read',
                'partners:write',
                'bookings:read',
                'reports:read',
            ],
        ],
        'CONTENT_MANAGER' => [
            'label' => 'Content Manager',
            'description' => 'Manage CMS banners, hero, gallery, FAQs, testimonials, SEO, and contact inquiries.',
            'permissions' => [
                'analytics:read',
                'cms:read',
                'cms:write',
                'banners:read',
                'banners:write',
                'gallery:read',
                'gallery:write',
                'faqs:read',
                'faqs:write',
                'notifications:read',
                'notifications:write',
                'reviews:read',
                'reviews:write',
                'inquiries:read',
                'inquiries:write',
                'uploads:write',
            ],
        ],
    ];

    public static function getEffectiveAdminRole(?array $user): ?string
    {
        if (!$user || ($user['role'] ?? null) !== 'ADMIN') {
            return null;
        }
        $adminRole = $user['adminRole'] ?? null;
        if (is_string($adminRole) && array_key_exists($adminRole, self::ADMIN_ROLES)) {
            return $adminRole;
        }
        return 'SUPER_ADMIN';
    }

    public static function resolveAdminPermissions(?array $user): array
    {
        $roleKey = self::getEffectiveAdminRole($user);
        if ($roleKey === null) {
            return [];
        }

        $base = self::ADMIN_ROLES[$roleKey]['permissions'] ?? [];
        $rawOverrides = $user['permissions'] ?? '[]';
        $overrides = [];

        if (is_array($rawOverrides)) {
            $overrides = $rawOverrides;
        } elseif (is_string($rawOverrides) && $rawOverrides !== '') {
            $decoded = json_decode($rawOverrides, true);
            if (is_array($decoded)) {
                $overrides = $decoded;
            }
        }

        return array_values(array_unique(array_merge($base, $overrides)));
    }

    public static function hasPermission(?array $user, ?string $requiredPermission): bool
    {
        if (!$user || ($user['role'] ?? null) !== 'ADMIN') {
            return false;
        }
        $perms = self::resolveAdminPermissions($user);
        if (in_array('*', $perms, true)) {
            return true;
        }
        if ($requiredPermission === null || $requiredPermission === '') {
            return true;
        }
        return in_array($requiredPermission, $perms, true);
    }
}
