<?php

declare(strict_types=1);

namespace UrbanPower\Services;

use UrbanPower\Config\MongoConnection;
use UrbanPower\Core\HttpException;

/**
 * Server-side booking pricing engine mirroring backend/src/utils/pricing.js.
 */
final class PricingService
{
    /**
     * @return array<string, string>
     */
    public static function getSettingsMap(): array
    {
        $rows = MongoHelpers::findAll('SiteSetting');
        $map = [];
        foreach ($rows as $row) {
            $key = $row['id'] ?? $row['key'] ?? null;
            if (is_string($key) && $key !== '') {
                $map[$key] = (string) ($row['value'] ?? '');
            }
        }
        return $map;
    }

    public static function calculateBookingPricing(array $items, ?string $couponCode = null): array
    {
        if ($items === []) {
            throw new HttpException('Cart cannot be empty', 400);
        }

        $serviceIds = array_values(array_unique(array_map(
            static fn ($i) => (string) ($i['serviceId'] ?? ''),
            $items
        )));

        $services = MongoHelpers::findAll('Service', [
            '_id' => ['$in' => $serviceIds],
            'isActive' => true,
        ]);

        $serviceMap = [];
        foreach ($services as $s) {
            $serviceMap[$s['id']] = $s;
        }

        $subtotal = 0.0;
        $allScrap = true;
        $resolvedItems = [];

        foreach ($items as $item) {
            $sid = (string) ($item['serviceId'] ?? '');
            $service = $serviceMap[$sid] ?? null;
            if ($service === null) {
                throw new HttpException("Service not available: {$sid}", 400);
            }

            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $unitPrice = (float) ($service['price'] ?? 0);
            $lineTotal = round($unitPrice * $qty, 2);
            $subtotal += $lineTotal;

            if (($service['serviceType'] ?? 'STANDARD') !== 'SCRAP') {
                $allScrap = false;
            }

            $resolvedItems[] = [
                'serviceId' => $service['id'],
                'title' => $service['title'],
                'unitPrice' => $unitPrice,
                'quantity' => $qty,
                'totalPrice' => $lineTotal,
                'unitLabel' => $service['unitLabel'] ?? 'per service',
                'serviceType' => $service['serviceType'] ?? 'STANDARD',
            ];
        }

        $subtotal = round($subtotal, 2);
        $discountAmount = 0.0;
        $appliedCoupon = null;

        if ($couponCode !== null && trim($couponCode) !== '') {
            $normalizedCode = strtoupper(trim($couponCode));
            $coupon = MongoHelpers::findOne('Coupon', ['code' => $normalizedCode]);

            if ($coupon === null || empty($coupon['isActive'])) {
                throw new HttpException('Invalid or inactive coupon code', 400);
            }

            $expiresTs = strtotime((string) ($coupon['expiresAt'] ?? ''));
            if ($expiresTs === false || $expiresTs < time()) {
                throw new HttpException('This coupon has expired', 400);
            }

            if ((int) ($coupon['usedCount'] ?? 0) >= (int) ($coupon['usageLimit'] ?? 0)) {
                throw new HttpException('Coupon usage limit reached', 400);
            }

            $minOrder = (float) ($coupon['minOrderAmount'] ?? 0);
            if ($subtotal < $minOrder) {
                throw new HttpException("Minimum order of ₹{$minOrder} required for {$coupon['code']}", 400);
            }

            if (($coupon['discountType'] ?? 'PERCENT') === 'PERCENT') {
                $discountAmount = ($subtotal * (float) $coupon['discountValue']) / 100.0;
                $maxDiscount = isset($coupon['maxDiscount']) ? (float) $coupon['maxDiscount'] : null;
                if ($maxDiscount !== null && $maxDiscount > 0 && $discountAmount > $maxDiscount) {
                    $discountAmount = $maxDiscount;
                }
            } else {
                $discountAmount = (float) ($coupon['discountValue'] ?? 0);
            }

            $discountAmount = round(min($discountAmount, $subtotal), 2);
            $appliedCoupon = $coupon;
        }

        $settings = self::getSettingsMap();
        $taxRate = $allScrap ? 0.0 : (float) ($settings['taxPercent'] ?? 5);
        $convenienceFee = $allScrap ? 0.0 : (float) ($settings['convenienceFee'] ?? 29);

        $taxableAmount = max(0.0, $subtotal - $discountAmount);
        $taxAmount = round(($taxableAmount * $taxRate) / 100.0, 2);
        $totalAmount = round($taxableAmount + $taxAmount + $convenienceFee, 2);

        return [
            'resolvedItems' => $resolvedItems,
            'subtotal' => $subtotal,
            'discountAmount' => $discountAmount,
            'taxAmount' => $taxAmount,
            'convenienceFee' => $convenienceFee,
            'totalAmount' => $totalAmount,
            'appliedCoupon' => $appliedCoupon,
            'isScrapOrder' => $allScrap,
            'taxRate' => $taxRate,
        ];
    }
}
