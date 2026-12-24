<?php

declare(strict_types=1);

namespace UrbanPower\Controllers;

use UrbanPower\Config\MongoConnection;
use UrbanPower\Core\HttpException;
use UrbanPower\Core\Request;
use UrbanPower\Core\Response;
use UrbanPower\Core\Validator;
use UrbanPower\Services\MongoHelpers;
use UrbanPower\Services\PricingService;

/**
 * Public Catalog, Scrap Rates, Beauty Academy, CMS, Contact, Partner Applications & SEO controller.
 * Mirrors backend/src/routes/catalog.js + /robots.txt + /sitemap.xml.
 */
final class CatalogController
{
    public static function robotsTxt(Request $req): Response
    {
        $content = implode("\n", [
            'User-agent: *',
            'Allow: /',
            'Disallow: /admin',
            'Disallow: /dashboard',
            'Disallow: /provider',
            'Sitemap: https://rjurbanpower.in/sitemap.xml',
        ]);
        return Response::text($content, 200, 'text/plain; charset=utf-8');
    }

    public static function sitemapXml(Request $req): Response
    {
        $baseUrl = 'https://rjurbanpower.in';
        $staticPages = [
            '/', '/about', '/services', '/salon-beauty', '/beauty-academy',
            '/scrap-pickup', '/live-scrap-rates', '/scrap-rates', '/grocery',
            '/ac-electrical', '/ac-services', '/electrical-services', '/home-maintenance',
            '/gallery', '/become-a-partner', '/contact', '/faq', '/privacy-policy', '/terms',
        ];

        $services = MongoHelpers::findAll(
            'Service',
            ['isActive' => true],
            ['projection' => ['slug' => 1, 'updatedAt' => 1]]
        );

        $urls = [];
        foreach ($staticPages as $p) {
            $prio = $p === '/' ? '1.0' : '0.8';
            $urls[] = "<url><loc>{$baseUrl}{$p}</loc><changefreq>weekly</changefreq><priority>{$prio}</priority></url>";
        }
        foreach ($services as $s) {
            $slug = htmlspecialchars((string) ($s['slug'] ?? ''), ENT_XML1);
            $lastmod = htmlspecialchars((string) ($s['updatedAt'] ?? gmdate('Y-m-d\TH:i:s\Z')), ENT_XML1);
            $urls[] = "<url><loc>{$baseUrl}/services/{$slug}</loc><lastmod>{$lastmod}</lastmod><changefreq>weekly</changefreq><priority>0.7</priority></url>";
        }

        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n"
            . implode("\n", $urls)
            . "\n</urlset>";

        return Response::text($xml, 200, 'application/xml; charset=utf-8');
    }

    public static function home(Request $req): Response
    {
        $banners = MongoHelpers::findAll('Banner', ['isActive' => true], ['sort' => ['sortOrder' => 1]]);
        $categories = self::loadActiveCategoriesWithMeta();

        $featuredRaw = MongoHelpers::findAll(
            'Service',
            ['isActive' => true, 'isFeatured' => true],
            ['sort' => ['reviewCount' => -1], 'limit' => 10]
        );
        $featuredServices = self::attachServiceRelations($featuredRaw);

        $coupons = MongoHelpers::findAll(
            'Coupon',
            ['isActive' => true, 'expiresAt' => ['$gt' => MongoConnection::utcNow()]],
            ['sort' => ['createdAt' => -1]]
        );

        $reviewsRaw = MongoHelpers::findAll(
            'Review',
            ['isApproved' => true],
            ['sort' => ['createdAt' => -1], 'limit' => 8]
        );
        $custMap = MongoHelpers::mapByIds('User', array_column($reviewsRaw, 'customerId'), ['name' => 1, 'city' => 1]);
        $svcMap = MongoHelpers::mapByIds('Service', array_column($reviewsRaw, 'serviceId'), ['title' => 1, 'slug' => 1]);
        $reviews = array_map(static function (array $r) use ($custMap, $svcMap): array {
            $r['customer'] = isset($custMap[$r['customerId']]) ? [
                'name' => $custMap[$r['customerId']]['name'] ?? '',
                'city' => $custMap[$r['customerId']]['city'] ?? '',
            ] : null;
            $r['service'] = isset($svcMap[$r['serviceId']]) ? [
                'title' => $svcMap[$r['serviceId']]['title'] ?? '',
                'slug' => $svcMap[$r['serviceId']]['slug'] ?? '',
            ] : null;
            return $r;
        }, $reviewsRaw);

        $settings = PricingService::getSettingsMap();

        $scrapCats = MongoHelpers::findAll('ScrapCategory', [], ['sort' => ['sortOrder' => 1]]);
        $scrapCatMap = [];
        foreach ($scrapCats as $sc) {
            $scrapCatMap[$sc['id']] = $sc;
        }
        $scrapMaterials = MongoHelpers::findAll(
            'ScrapMaterial',
            ['isActive' => true, 'isPublished' => true],
            ['sort' => ['name' => 1], 'limit' => 16]
        );
        foreach ($scrapMaterials as &$m) {
            $m['category'] = $scrapCatMap[$m['categoryId'] ?? ''] ?? null;
        }
        unset($m);

        $coursesRaw = MongoHelpers::findAll('AcademyCourse', ['isActive' => true], ['sort' => ['createdAt' => 1], 'limit' => 6]);
        $courses = array_map([MongoHelpers::class, 'parseCourse'], $coursesRaw);

        $faqs = MongoHelpers::findAll('FaqItem', ['isActive' => true], ['sort' => ['sortOrder' => 1], 'limit' => 8]);
        $gallery = MongoHelpers::findAll('GalleryItem', ['isActive' => true], ['sort' => ['isFeatured' => -1, 'sortOrder' => 1], 'limit' => 6]);
        $cmsBlocks = MongoHelpers::findAll('CmsBlock', ['isActive' => true]);

        return Response::json([
            'banners' => $banners,
            'categories' => $categories,
            'featuredServices' => array_map([MongoHelpers::class, 'parseService'], $featuredServices),
            'coupons' => $coupons,
            'reviews' => $reviews,
            'settings' => $settings,
            'scrapMaterials' => $scrapMaterials,
            'courses' => $courses,
            'faqs' => $faqs,
            'gallery' => $gallery,
            'cmsBlocks' => $cmsBlocks,
        ]);
    }

    public static function categories(Request $req): Response
    {
        return Response::json(['categories' => self::loadActiveCategoriesWithMeta()]);
    }

    public static function services(Request $req): Response
    {
        $q = trim((string) $req->query('q', ''));
        $category = trim((string) $req->query('category', ''));
        $subcategory = trim((string) $req->query('subcategory', ''));
        $serviceType = trim((string) $req->query('serviceType', ''));
        $sort = trim((string) $req->query('sort', ''));
        $featured = trim((string) $req->query('featured', ''));

        $filter = ['isActive' => true];
        if ($featured === 'true') {
            $filter['isFeatured'] = true;
        }
        if ($serviceType !== '') {
            $filter['serviceType'] = $serviceType;
        }

        if ($category !== '') {
            $slugs = array_values(array_filter(array_map('trim', explode(',', $category))));
            $cats = MongoHelpers::findAll('Category', [
                '$or' => [['slug' => ['$in' => $slugs]], ['_id' => ['$in' => $slugs]]],
            ]);
            $catIds = array_column($cats, 'id');
            $filter['categoryId'] = ['$in' => $catIds !== [] ? $catIds : ['__none__']];
        }

        if ($subcategory !== '') {
            $subs = MongoHelpers::findAll('Subcategory', [
                '$or' => [['slug' => $subcategory], ['_id' => $subcategory]],
            ]);
            $subIds = array_column($subs, 'id');
            $filter['subcategoryId'] = ['$in' => $subIds !== [] ? $subIds : ['__none__']];
        }

        if ($q !== '') {
            $regex = MongoHelpers::regexContains($q);
            $matchingCats = MongoHelpers::findAll('Category', ['name' => $regex]);
            $matchingCatIds = array_column($matchingCats, 'id');
            $or = [
                ['title' => $regex],
                ['shortDesc' => $regex],
                ['description' => $regex],
            ];
            if ($matchingCatIds !== []) {
                $or[] = ['categoryId' => ['$in' => $matchingCatIds]];
            }
            $filter['$or'] = $or;
        }

        $sortSpec = match ($sort) {
            'price_asc' => ['price' => 1],
            'price_desc' => ['price' => -1],
            'rating' => ['rating' => -1],
            default => ['isFeatured' => -1, 'reviewCount' => -1],
        };

        $services = self::attachServiceRelations(MongoHelpers::findAll('Service', $filter, ['sort' => $sortSpec]));

        return Response::json([
            'services' => array_map([MongoHelpers::class, 'parseService'], $services),
        ]);
    }

    public static function serviceBySlug(Request $req): Response
    {
        $slug = (string) $req->param('slug', '');
        $service = MongoHelpers::findOne('Service', ['slug' => $slug]);
        if ($service === null || empty($service['isActive'])) {
            throw new HttpException('Service not found', 404);
        }

        $service['category'] = MongoHelpers::findOne('Category', ['_id' => $service['categoryId']]);
        $service['subcategory'] = !empty($service['subcategoryId'])
            ? MongoHelpers::findOne('Subcategory', ['_id' => $service['subcategoryId']])
            : null;

        $reviewsRaw = MongoHelpers::findAll(
            'Review',
            ['serviceId' => $service['id'], 'isApproved' => true],
            ['sort' => ['createdAt' => -1]]
        );
        $custMap = MongoHelpers::mapByIds('User', array_column($reviewsRaw, 'customerId'), ['name' => 1, 'city' => 1]);
        $service['reviews'] = array_map(static function (array $r) use ($custMap): array {
            $r['customer'] = isset($custMap[$r['customerId']]) ? [
                'name' => $custMap[$r['customerId']]['name'] ?? '',
                'city' => $custMap[$r['customerId']]['city'] ?? '',
            ] : null;
            return $r;
        }, $reviewsRaw);

        $relatedRaw = MongoHelpers::findAll(
            'Service',
            ['categoryId' => $service['categoryId'], 'isActive' => true, '_id' => ['$ne' => $service['id']]],
            ['limit' => 3]
        );
        $related = self::attachServiceRelations($relatedRaw);

        return Response::json([
            'service' => MongoHelpers::parseService($service),
            'related' => array_map([MongoHelpers::class, 'parseService'], $related),
        ]);
    }

    public static function validateCoupon(Request $req): Response
    {
        $body = $req->body();
        $items = is_array($body['items'] ?? null) ? $body['items'] : [];
        $couponCode = isset($body['couponCode']) ? (string) $body['couponCode'] : null;

        $pricing = PricingService::calculateBookingPricing($items, $couponCode);

        return Response::json([
            'valid' => true,
            'coupon' => $pricing['appliedCoupon'],
            'pricing' => [
                'subtotal' => $pricing['subtotal'],
                'discountAmount' => $pricing['discountAmount'],
                'taxAmount' => $pricing['taxAmount'],
                'convenienceFee' => $pricing['convenienceFee'],
                'totalAmount' => $pricing['totalAmount'],
                'taxRate' => $pricing['taxRate'],
            ],
        ]);
    }

    public static function scrapRates(Request $req): Response
    {
        $category = trim((string) $req->query('category', ''));
        $unit = strtoupper(trim((string) $req->query('unit', '')));
        $q = trim((string) $req->query('q', ''));

        $categories = MongoHelpers::findAll('ScrapCategory', ['isActive' => true], ['sort' => ['sortOrder' => 1]]);
        $catMap = [];
        foreach ($categories as &$cat) {
            $cat['_count'] = [
                'materials' => MongoConnection::collection('ScrapMaterial')->countDocuments([
                    'categoryId' => $cat['id'],
                    'isActive' => true,
                    'isPublished' => true,
                ]),
            ];
            $catMap[$cat['id']] = $cat;
        }
        unset($cat);

        $filter = ['isActive' => true, 'isPublished' => true];
        if ($category !== '' && $category !== 'ALL') {
            $matchedCats = MongoHelpers::findAll('ScrapCategory', [
                '$or' => [['slug' => $category], ['_id' => $category]],
            ]);
            $filter['categoryId'] = ['$in' => $matchedCats !== [] ? array_column($matchedCats, 'id') : ['__none__']];
        }
        if (in_array($unit, ['KG', 'PIECE'], true)) {
            $filter['unit'] = $unit;
        }
        if ($q !== '') {
            $regex = MongoHelpers::regexContains($q);
            $matchedCats = MongoHelpers::findAll('ScrapCategory', ['name' => $regex]);
            $or = [['name' => $regex], ['description' => $regex]];
            if ($matchedCats !== []) {
                $or[] = ['categoryId' => ['$in' => array_column($matchedCats, 'id')]];
            }
            $filter['$or'] = $or;
        }

        $materials = MongoHelpers::findAll('ScrapMaterial', $filter, ['sort' => ['name' => 1]]);
        $latestUpdated = null;
        foreach ($materials as &$m) {
            $m['category'] = $catMap[$m['categoryId'] ?? ''] ?? null;
            if (!empty($m['updatedAt']) && ($latestUpdated === null || $m['updatedAt'] > $latestUpdated)) {
                $latestUpdated = $m['updatedAt'];
            }
        }
        unset($m);

        usort($materials, static function (array $a, array $b): int {
            $sa = (int) ($a['category']['sortOrder'] ?? 0);
            $sb = (int) ($b['category']['sortOrder'] ?? 0);
            if ($sa !== $sb) {
                return $sa <=> $sb;
            }
            return strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
        });

        if ($latestUpdated === null) {
            $latestHist = MongoHelpers::findOne('ScrapRateHistory', [], ['sort' => ['createdAt' => -1]]);
            $latestUpdated = $latestHist['createdAt'] ?? gmdate('Y-m-d\TH:i:s.v\Z');
        }

        return Response::json([
            'categories' => $categories,
            'materials' => $materials,
            'lastUpdatedAt' => $latestUpdated,
            'source' => 'Urban Power Live Rate Engine (Admin Verified)',
        ], 200, ['Cache-Control' => 'no-store, no-cache, must-revalidate']);
    }

    public static function calculateScrapRates(Request $req): Response
    {
        $body = $req->body();
        $mode = strtoupper((string) ($body['mode'] ?? 'CUSTOMER'));
        if (!in_array($mode, ['CUSTOMER', 'DEALER'], true)) {
            throw new HttpException('Invalid mode. Expected CUSTOMER or DEALER', 400);
        }
        $items = $body['items'] ?? null;
        if (!is_array($items) || $items === []) {
            throw new HttpException('Select at least one scrap material', 400);
        }

        $ids = array_values(array_unique(array_map(static fn ($i) => (string) ($i['materialId'] ?? ''), $items)));
        $materials = MongoHelpers::findAll('ScrapMaterial', [
            '_id' => ['$in' => $ids],
            'isActive' => true,
            'isPublished' => true,
        ]);
        $catMap = MongoHelpers::mapByIds('ScrapCategory', array_column($materials, 'categoryId'));
        $matMap = [];
        foreach ($materials as $m) {
            $matMap[$m['id']] = $m;
        }

        $totalPayout = 0.0;
        $totalWeightKg = 0.0;
        $totalPieces = 0.0;
        $breakdown = [];

        foreach ($items as $item) {
            $matId = (string) ($item['materialId'] ?? '');
            $qty = (float) ($item['quantity'] ?? 0);
            if ($matId === '' || $qty <= 0 || $qty > 100000) {
                throw new HttpException('Invalid scrap item or quantity', 400);
            }
            $mat = $matMap[$matId] ?? null;
            if ($mat === null) {
                throw new HttpException("Scrap material unavailable or unpublished: {$matId}", 400);
            }
            $rate = $mode === 'DEALER' ? (float) $mat['dealerRate'] : (float) $mat['customerRate'];
            $payout = round($rate * $qty, 2);
            $totalPayout += $payout;
            if (($mat['unit'] ?? 'KG') === 'KG') {
                $totalWeightKg += $qty;
            } else {
                $totalPieces += $qty;
            }

            $breakdown[] = [
                'materialId' => $mat['id'],
                'name' => $mat['name'],
                'categoryName' => $catMap[$mat['categoryId'] ?? '']['name'] ?? 'Scrap',
                'unit' => $mat['unit'],
                'rate' => $rate,
                'quantity' => $qty,
                'payout' => $payout,
            ];
        }

        return Response::json([
            'mode' => $mode,
            'totalPayout' => round($totalPayout, 2),
            'totalWeightKg' => round($totalWeightKg, 2),
            'totalPieces' => $totalPieces,
            'breakdown' => $breakdown,
        ], 200, ['Cache-Control' => 'no-store, no-cache, must-revalidate']);
    }

    public static function courses(Request $req): Response
    {
        $courses = MongoHelpers::findAll('AcademyCourse', ['isActive' => true], ['sort' => ['createdAt' => 1]]);
        return Response::json(['courses' => array_map([MongoHelpers::class, 'parseCourse'], $courses)]);
    }

    public static function enrollCourse(Request $req): Response
    {
        $courseId = (string) $req->param('id', '');
        $v = Validator::validate($req->body(), [
            'studentName' => 'required|string|min:2',
            'email' => 'optional|email',
            'phone' => 'required|phone_in',
            'city' => 'optional|string|min:2',
            'preferredBatch' => 'optional|string|min:2',
            'notes' => 'optional|string|max:500',
        ]);

        $course = MongoHelpers::findOne('AcademyCourse', ['_id' => $courseId]);
        if ($course === null || empty($course['isActive'])) {
            throw new HttpException('Academy course not found', 404);
        }
        if ((int) ($course['seatsAvailable'] ?? 0) <= 0) {
            throw new HttpException('All seats for this batch are currently full', 400);
        }

        $now = MongoConnection::utcNow();
        $doc = [
            '_id' => MongoConnection::generateId(),
            'courseId' => $course['id'],
            'studentName' => trim((string) $v['studentName']),
            'email' => !empty($v['email']) ? trim((string) $v['email']) : null,
            'phone' => trim((string) $v['phone']),
            'city' => !empty($v['city']) ? trim((string) $v['city']) : 'Delhi NCR',
            'preferredBatch' => !empty($v['preferredBatch']) ? trim((string) $v['preferredBatch']) : 'Weekday Morning',
            'status' => 'PENDING',
            'feePaid' => 0,
            'paymentStatus' => 'PENDING',
            'certificateNumber' => null,
            'notes' => !empty($v['notes']) ? trim((string) $v['notes']) : null,
            'createdAt' => $now,
            'updatedAt' => $now,
        ];

        MongoConnection::collection('CourseEnrollment')->insertOne($doc);
        MongoConnection::collection('AcademyCourse')->updateOne(
            ['_id' => $course['id']],
            ['$set' => ['seatsAvailable' => max(0, ((int) $course['seatsAvailable']) - 1), 'updatedAt' => $now]]
        );

        $enrollment = MongoConnection::normalizeDocument($doc);
        $enrollment['course'] = [
            'title' => $course['title'],
            'fee' => $course['fee'],
            'duration' => $course['duration'],
        ];

        return Response::json(['enrollment' => $enrollment], 201);
    }

    public static function gallery(Request $req): Response
    {
        $category = trim((string) $req->query('category', ''));
        $filter = ['isActive' => true];
        if ($category !== '' && $category !== 'ALL') {
            $filter['category'] = $category;
        }
        $items = MongoHelpers::findAll(
            'GalleryItem',
            $filter,
            ['sort' => ['isFeatured' => -1, 'sortOrder' => 1, 'createdAt' => -1]]
        );
        return Response::json(['items' => $items]);
    }

    public static function faqs(Request $req): Response
    {
        $category = trim((string) $req->query('category', ''));
        $q = trim((string) $req->query('q', ''));
        $filter = ['isActive' => true];
        if ($category !== '' && $category !== 'ALL') {
            $filter['category'] = $category;
        }
        if ($q !== '') {
            $regex = MongoHelpers::regexContains($q);
            $filter['$or'] = [['question' => $regex], ['answer' => $regex]];
        }
        $faqs = MongoHelpers::findAll('FaqItem', $filter, ['sort' => ['sortOrder' => 1]]);
        return Response::json(['faqs' => $faqs]);
    }

    public static function cms(Request $req): Response
    {
        $pageSlug = trim((string) $req->query('pageSlug', ''));
        $filter = ['isActive' => true];
        if ($pageSlug !== '') {
            $filter['pageSlug'] = $pageSlug;
        }
        $blocks = MongoHelpers::findAll('CmsBlock', $filter);
        $settings = PricingService::getSettingsMap();
        return Response::json(['blocks' => $blocks, 'settings' => $settings]);
    }

    public static function contact(Request $req): Response
    {
        $v = Validator::validate($req->body(), [
            'name' => 'required|string|min:2',
            'email' => 'optional|email',
            'phone' => 'required|phone_in',
            'subject' => 'required|string|min:3',
            'message' => 'required|string|min:10',
            'sourcePage' => 'optional|string',
        ]);

        $now = MongoConnection::utcNow();
        $doc = [
            '_id' => MongoConnection::generateId(),
            'name' => trim((string) $v['name']),
            'email' => !empty($v['email']) ? trim((string) $v['email']) : null,
            'phone' => trim((string) $v['phone']),
            'subject' => trim((string) $v['subject']),
            'message' => trim((string) $v['message']),
            'sourcePage' => !empty($v['sourcePage']) ? trim((string) $v['sourcePage']) : 'contact',
            'status' => 'NEW',
            'adminNotes' => null,
            'createdAt' => $now,
            'updatedAt' => $now,
        ];

        MongoConnection::collection('ContactInquiry')->insertOne($doc);

        return Response::json([
            'inquiry' => MongoConnection::normalizeDocument($doc),
            'message' => 'Thank you! Our Urban Power desk will reach out shortly.',
        ], 201);
    }

    public static function partnerApplication(Request $req): Response
    {
        $v = Validator::validate($req->body(), [
            'applicantType' => 'required|in:DEALER,TECHNICIAN,SCRAP_PARTNER,BEAUTICIAN',
            'fullName' => 'required|string|min:2',
            'businessName' => 'required|string|min:2',
            'phone' => 'required|phone_in',
            'email' => 'optional|email',
            'city' => 'optional|string|min:2',
            'serviceArea' => 'required|string|min:2',
            'experienceYears' => 'optional|int|min:0|max:50',
            'idDocumentType' => 'optional|string',
            'idDocumentNumber' => 'optional|string|min:4',
            'upiOrBank' => 'optional|string',
            'gstNumber' => 'optional|string',
            'notes' => 'optional|string|max:600',
        ]);

        $now = MongoConnection::utcNow();
        $doc = [
            '_id' => MongoConnection::generateId(),
            'applicantType' => (string) $v['applicantType'],
            'fullName' => trim((string) $v['fullName']),
            'businessName' => trim((string) $v['businessName']),
            'phone' => trim((string) $v['phone']),
            'email' => !empty($v['email']) ? trim((string) $v['email']) : null,
            'city' => !empty($v['city']) ? trim((string) $v['city']) : 'Delhi NCR',
            'serviceArea' => trim((string) $v['serviceArea']),
            'experienceYears' => isset($v['experienceYears']) ? (int) $v['experienceYears'] : 2,
            'idDocumentType' => !empty($v['idDocumentType']) ? trim((string) $v['idDocumentType']) : 'Aadhaar',
            'idDocumentNumber' => !empty($v['idDocumentNumber']) ? trim((string) $v['idDocumentNumber']) : null,
            'upiOrBank' => !empty($v['upiOrBank']) ? trim((string) $v['upiOrBank']) : null,
            'gstNumber' => !empty($v['gstNumber']) ? trim((string) $v['gstNumber']) : null,
            'notes' => !empty($v['notes']) ? trim((string) $v['notes']) : null,
            'status' => 'PENDING',
            'reviewedById' => null,
            'reviewNotes' => null,
            'linkedProviderProfileId' => null,
            'createdAt' => $now,
            'updatedAt' => $now,
        ];

        MongoConnection::collection('PartnerApplication')->insertOne($doc);

        return Response::json([
            'application' => MongoConnection::normalizeDocument($doc),
            'message' => 'Partner application submitted! Our onboarding team will review your KYC within 24 hours.',
        ], 201);
    }

    private static function loadActiveCategoriesWithMeta(): array
    {
        $categories = MongoHelpers::findAll('Category', ['isActive' => true], ['sort' => ['sortOrder' => 1]]);
        $subs = MongoHelpers::findAll('Subcategory', ['isActive' => true], ['sort' => ['sortOrder' => 1]]);
        $subsByCat = [];
        foreach ($subs as $sub) {
            $subsByCat[$sub['categoryId']][] = $sub;
        }

        foreach ($categories as &$cat) {
            $cat['subcategories'] = $subsByCat[$cat['id']] ?? [];
            $cat['_count'] = [
                'services' => MongoConnection::collection('Service')->countDocuments([
                    'categoryId' => $cat['id'],
                    'isActive' => true,
                ]),
            ];
        }
        unset($cat);

        return $categories;
    }

    private static function attachServiceRelations(array $services): array
    {
        $catMap = MongoHelpers::mapByIds('Category', array_column($services, 'categoryId'));
        $subMap = MongoHelpers::mapByIds('Subcategory', array_column($services, 'subcategoryId'));
        foreach ($services as &$s) {
            $s['category'] = $catMap[$s['categoryId'] ?? ''] ?? null;
            $s['subcategory'] = $subMap[$s['subcategoryId'] ?? ''] ?? null;
        }
        unset($s);
        return $services;
    }
}
