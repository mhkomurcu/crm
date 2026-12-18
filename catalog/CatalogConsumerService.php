<?php

declare(strict_types=1);

require_once __DIR__ . '/CatalogDb.php';
require_once __DIR__ . '/CatalogSourceClient.php';
require_once __DIR__ . '/CatalogParserService.php';
require_once __DIR__ . '/CatalogMediaService.php';
require_once __DIR__ . '/CatalogSeoService.php';

/**
 * Engine 2 (Consumer) in CRM:
 * Claims pending rows from weticaret_catalog.catalog_queue, parses details,
 * optimizes WebP images into crm/uploads/catalog/, runs SEO/GEO normalizer,
 * and upserts into catalog_products, catalog_product_oems & catalog_product_fitments.
 */
class CatalogConsumerService
{
    private CatalogSourceClient $client;
    private CatalogParserService $parser;
    private CatalogMediaService $media;
    private string $workerTag;

    public function __construct(string $workerTag = 'crm_consumer', ?CatalogSourceClient $client = null)
    {
        $this->workerTag = substr(preg_replace('/[^a-z0-9_-]+/i', '_', $workerTag) ?: 'consumer', 0, 50);
        $this->client = $client ?? new CatalogSourceClient('consumer_' . $this->workerTag);
        $this->parser = new CatalogParserService();
        $this->media = new CatalogMediaService($this->client);
    }

    public static function releaseStaleLocks(int $minutes = 5): int
    {
        CatalogDb::pdo();
        $cutoff = date('Y-m-d H:i:s', time() - ($minutes * 60));
        return CatalogDb::exec(
            "UPDATE catalog_queue SET status = 'pending', locked_by = NULL, locked_at = NULL
             WHERE status = 'processing' AND (locked_at IS NULL OR locked_at < :cut)",
            ['cut' => $cutoff]
        );
    }

    public static function retryErrors(): int
    {
        CatalogDb::pdo();
        return CatalogDb::exec(
            "UPDATE catalog_queue SET status = 'pending', locked_by = NULL, locked_at = NULL, last_error = NULL
             WHERE status = 'error'"
        );
    }

    public function processBatch(int $limit = 10, int $workerId = 0, int $totalWorkers = 1): array
    {
        CatalogDb::pdo();
        $limit = max(1, min(100, $limit));
        $totalWorkers = max(1, $totalWorkers);
        $workerId = max(0, min($totalWorkers - 1, $workerId));

        self::releaseStaleLocks(5);
        $lockToken = $this->workerTag . '_' . substr(md5(uniqid('', true)), 0, 8);
        $now = date('Y-m-d H:i:s');

        $shardSql = $totalWorkers > 1 ? " AND MOD(id, {$totalWorkers}) = {$workerId}" : '';
        $candidates = CatalogDb::fetchAll(
            "SELECT id FROM catalog_queue WHERE status = 'pending'{$shardSql} ORDER BY id ASC LIMIT {$limit}"
        );

        if (empty($candidates)) {
            return [
                'ok' => true,
                'processed' => 0,
                'succeeded' => 0,
                'errors' => 0,
                'blocked' => false,
                'logs' => [],
            ];
        }

        $ids = array_map(static fn (array $r): int => (int) $r['id'], $candidates);
        $idList = implode(',', $ids);
        CatalogDb::exec(
            "UPDATE catalog_queue SET status = 'processing', locked_by = :w, locked_at = :t, attempts = attempts + 1, updated_at = :t2
             WHERE id IN ({$idList}) AND status = 'pending'",
            ['w' => $lockToken, 't' => $now, 't2' => $now]
        );

        $rows = CatalogDb::fetchAll(
            'SELECT * FROM catalog_queue WHERE locked_by = :w ORDER BY id ASC',
            ['w' => $lockToken]
        );

        $this->client->initSession();
        $okCount = 0;
        $errCount = 0;
        $blocked = false;
        $logs = [];

        foreach ($rows as $qRow) {
            $qId = (int) $qRow['id'];
            $url = (string) $qRow['url'];

            try {
                $res = $this->client->get($url);
                if ($res['code'] === 403 || $res['code'] === 429) {
                    $blocked = true;
                    CatalogDb::update('catalog_queue', [
                        'status' => 'pending',
                        'locked_by' => null,
                        'locked_at' => null,
                        'last_error' => "HTTP {$res['code']} erişim kısıtlaması",
                        'updated_at' => date('Y-m-d H:i:s'),
                    ], 'id = :id', ['id' => $qId]);
                    $logs[] = "Erişim kısıtlaması (HTTP {$res['code']}); işleyici durduruldu.";
                    break;
                }

                if ($res['code'] !== 200 || $res['body'] === '') {
                    $this->markQueue($qId, 'error', null, 'HTTP ' . $res['code']);
                    $errCount++;
                    $logs[] = "HATA HTTP {$res['code']} (Kuyruk #{$qId})";
                    continue;
                }

                $parsed = $this->parser->parse($res['body'], $qRow, $this->client, true);
                if ($parsed === null) {
                    $this->markQueue($qId, 'skipped', null, 'Ürün sayfası değil');
                    $logs[] = "ATLANDI (Kuyruk #{$qId})";
                    continue;
                }

                $prodId = $this->upsertCatalogProduct($url, $parsed, $qRow);
                $this->markQueue($qId, 'done', $prodId, null);
                $okCount++;
                $logs[] = "MERKEZ #{$prodId} | {$parsed['brand_name']} {$parsed['source_sku']} | " . mb_substr($parsed['raw_title'], 0, 52, 'UTF-8');
            } catch (Throwable $e) {
                $this->markQueue($qId, 'error', null, mb_substr($e->getMessage(), 0, 450));
                $errCount++;
                $logs[] = "HATA #{$qId}: " . mb_substr($e->getMessage(), 0, 120, 'UTF-8');
            }
        }

        if ($blocked) {
            CatalogDb::exec(
                "UPDATE catalog_queue SET status = 'pending', locked_by = NULL, locked_at = NULL
                 WHERE locked_by = :w AND status = 'processing'",
                ['w' => $lockToken]
            );
        }

        return [
            'ok' => true,
            'processed' => $okCount + $errCount,
            'succeeded' => $okCount,
            'errors' => $errCount,
            'blocked' => $blocked,
            'logs' => $logs,
        ];
    }

    public function refreshPricesBatch(int $limit = 15): array
    {
        CatalogDb::pdo();
        $limit = max(1, min(60, $limit));
        $rows = CatalogDb::fetchAll(
            "SELECT id, source_url, source_sku, brand_name FROM catalog_products
             ORDER BY COALESCE(price_updated_at, '2000-01-01') ASC, id ASC LIMIT {$limit}"
        );

        if (empty($rows)) {
            return ['ok' => true, 'processed' => 0, 'updated' => 0, 'blocked' => false, 'logs' => ['Havuzda güncellenecek ürün yok.']];
        }

        $this->client->initSession();
        $updated = 0;
        $blocked = false;
        $logs = [];
        $now = date('Y-m-d H:i:s');

        foreach ($rows as $row) {
            $res = $this->client->get((string) $row['source_url']);
            if ($res['code'] === 403 || $res['code'] === 429) {
                $blocked = true;
                $logs[] = "Erişim kısıtlaması (HTTP {$res['code']}); fiyat güncelleme durduruldu.";
                break;
            }
            if ($res['code'] !== 200 || $res['body'] === '') {
                continue;
            }
            $info = $this->parser->parsePriceOnly($res['body']);
            if ($info === null) {
                continue;
            }
            CatalogDb::update('catalog_products', [
                'source_price_gross' => $info['price_gross'],
                'source_price_net' => $info['price_net'],
                'vat_rate' => $info['vat_rate'],
                'source_in_stock' => $info['in_stock'],
                'price_updated_at' => $now,
                'updated_at' => $now,
            ], 'id = :id', ['id' => $row['id']]);
            $updated++;
            $logs[] = "FİYAT #{$row['id']} ({$row['brand_name']} {$row['source_sku']}): {$info['price_gross']} TL";
        }

        return [
            'ok' => true,
            'processed' => count($rows),
            'updated' => $updated,
            'blocked' => $blocked,
            'logs' => $logs,
        ];
    }

    private function upsertCatalogProduct(string $url, array $p, array $qRow): int
    {
        $smartTitle = CatalogSeoService::buildSmartTitle(
            $p['raw_title'],
            $p['supplier_desc'],
            $p['brand_name'],
            $p['source_sku']
        );
        $desiInfo = CatalogSeoService::estimateDesiAndWeight($p['tech_specs'], $p['sub_category']);

        $seoPayload = [
            'raw_title' => $p['raw_title'],
            'smart_title' => $smartTitle,
            'brand' => $p['brand_name'],
            'stock_code' => $p['source_sku'],
            'category' => $p['sub_category'],
            'oems' => $p['oems'],
            'tech_specs' => $p['tech_specs'],
            'vehicles' => $p['vehicles'],
        ];

        $shortDesc = CatalogSeoService::buildShortDescription($seoPayload);
        $metaTitle = CatalogSeoService::buildMetaTitle($smartTitle, $p['brand_name'], $p['source_sku']);
        $metaDesc = CatalogSeoService::buildMetaDescription($seoPayload);
        $tags = CatalogSeoService::buildTags($seoPayload);
        $geoHtml = CatalogSeoService::buildGeoHtmlDescription($seoPayload);

        $slugBase = CatalogSeoService::slugify($smartTitle, 140);
        $skuSlug = CatalogSeoService::slugify($p['source_sku'], 30);
        $slug = ($skuSlug !== '' && !str_ends_with($slugBase, $skuSlug))
            ? CatalogSeoService::slugify($slugBase . '-' . $skuSlug, 175)
            : $slugBase;
        if ($slug === '') {
            $slug = 'parca-' . substr(md5($url), 0, 10);
        }

        $localImages = $this->media->downloadImages($p['images'], $slug);
        $sourceHash = sha1(json_encode([
            $p['raw_title'], $p['brand_name'], $p['source_sku'], $p['price_gross'], $p['in_stock'], $p['oems'],
        ], JSON_UNESCAPED_UNICODE));

        $now = date('Y-m-d H:i:s');
        $existing = CatalogDb::fetch('SELECT id FROM catalog_products WHERE source_url = :u LIMIT 1', ['u' => $url]);
        if ($existing === null && $p['source_sku'] !== '' && $p['brand_name'] !== '') {
            $normSkuLookup = CatalogSeoService::cleanCode($p['source_sku']);
            if ($normSkuLookup !== '') {
                if (CatalogDb::isPgSql()) {
                    $existing = CatalogDb::fetch(
                        "SELECT id FROM catalog_products
                         WHERE LOWER(TRIM(brand_name)) = :b
                           AND UPPER(REGEXP_REPLACE(source_sku, '[^A-Za-z0-9]', '', 'g')) = :nsku
                         LIMIT 1",
                        ['b' => mb_strtolower(trim($p['brand_name']), 'UTF-8'), 'nsku' => $normSkuLookup]
                    );
                } else {
                    $existing = CatalogDb::fetch(
                        'SELECT id FROM catalog_products WHERE LOWER(TRIM(brand_name)) = :b AND source_sku = :sku LIMIT 1',
                        ['b' => mb_strtolower(trim($p['brand_name']), 'UTF-8'), 'sku' => $p['source_sku']]
                    );
                }
            }
        }

        $record = [
            'source_sku' => $p['source_sku'],
            'brand_name' => $p['brand_name'],
            'main_category' => $p['main_category'],
            'sub_category' => $p['sub_category'],
            'equivalence_group' => $p['equivalence_group'],
            'raw_title' => mb_substr($p['raw_title'], 0, 255, 'UTF-8'),
            'supplier_desc' => $p['supplier_desc'] !== '' ? $p['supplier_desc'] : null,
            'normalized_title' => mb_substr($smartTitle, 0, 255, 'UTF-8'),
            'slug' => $slug,
            'short_description' => $shortDesc,
            'description_html' => $geoHtml,
            'meta_title' => $metaTitle,
            'meta_description' => $metaDesc,
            'tags' => $tags,
            'source_price_gross' => $p['price_gross'],
            'source_price_net' => $p['price_net'],
            'vat_rate' => $p['vat_rate'],
            'source_in_stock' => $p['in_stock'],
            'weight_kg' => $desiInfo['weight_kg'],
            'desi' => $desiInfo['desi'],
            'specs_json' => json_encode($p['tech_specs'], JSON_UNESCAPED_UNICODE),
            'images_json' => json_encode($p['images'], JSON_UNESCAPED_UNICODE),
            'local_images_json' => json_encode($localImages, JSON_UNESCAPED_UNICODE),
            'source_hash' => $sourceHash,
            'price_updated_at' => $now,
            'updated_at' => $now,
        ];

        if ($existing !== null) {
            $prodId = (int) $existing['id'];
            CatalogDb::update('catalog_products', $record, 'id = :id', ['id' => $prodId]);
        } else {
            $record['source_url'] = $url;
            $record['created_at'] = $now;
            $prodId = CatalogDb::insert('catalog_products', $record);
        }

        // Merge OEM codes losslessly (never wipe existing OEMs on 2nd read)
        $oemBatch = [];
        if ($p['source_sku'] !== '') {
            $normSku = CatalogSeoService::cleanCode($p['source_sku']);
            if ($normSku !== '') {
                $oemBatch[] = [
                    'catalog_product_id' => $prodId,
                    'oem_code' => $p['source_sku'],
                    'normalized_oem' => $normSku,
                    'code_type' => 'manufacturer',
                    'oem_brand' => $p['brand_name'],
                ];
            }
        }
        foreach ($p['oems'] as $oem) {
            $norm = CatalogSeoService::cleanCode((string) $oem);
            if ($norm === '') {
                continue;
            }
            $oemBatch[] = [
                'catalog_product_id' => $prodId,
                'oem_code' => (string) $oem,
                'normalized_oem' => $norm,
                'code_type' => 'oem',
                'oem_brand' => $p['brand_name'],
            ];
        }
        if (!empty($oemBatch)) {
            CatalogDb::bulkInsert('catalog_product_oems', ['catalog_product_id', 'oem_code', 'normalized_oem', 'code_type', 'oem_brand'], $oemBatch, true, 500);
        }

        // Merge vehicle fitments losslessly (PostgreSQL vector performs UNION merge, never wipes previous vehicles)
        if (!CatalogDb::isPgSql()) {
            CatalogDb::delete('catalog_product_fitments', 'catalog_product_id = :id', ['id' => $prodId]);
        }
        $linkedVehicleIds = [];
        $linkedNotes = [];

        $carIdsToMatch = [];
        if (!empty($qRow['ext_car_id'])) {
            $carIdsToMatch[(string) $qRow['ext_car_id']] = ['y_from' => null, 'y_to' => null, 'notes' => 'Katalog eşleşmesi'];
        }
        $unmatchedVehicles = [];
        foreach ($p['vehicles'] as $v) {
            $ecid = trim((string) ($v['ext_car_id'] ?? ''));
            if ($ecid !== '') {
                $carIdsToMatch[$ecid] = [
                    'y_from' => $v['year_from'] ?? null,
                    'y_to' => $v['year_to'] ?? null,
                    'notes' => (string) ($v['notes'] ?? ''),
                    'raw' => $v,
                ];
            } else {
                $unmatchedVehicles[] = $v;
            }
        }

        if (!empty($carIdsToMatch)) {
            $allIds = array_keys($carIdsToMatch);
            $matchedExtIds = [];
            foreach (array_chunk($allIds, 100) as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '?'));
                $vRows = CatalogDb::fetchAll(
                    "SELECT id, ext_car_id, brand, series, year, model_body, engine FROM catalog_vehicles WHERE ext_car_id IN ({$ph})",
                    $chunk
                );
                foreach ($vRows as $ov) {
                    $ec = (string) $ov['ext_car_id'];
                    $vid = (int) $ov['id'];
                    $yr = (int) $ov['year'];
                    $meta = $carIdsToMatch[$ec] ?? [];
                    if (!empty($meta['y_from']) && $yr < (int) $meta['y_from']) {
                        continue;
                    }
                    if (!empty($meta['y_to']) && $yr > (int) $meta['y_to']) {
                        continue;
                    }
                    $matchedExtIds[$ec] = true;
                    if (isset($linkedVehicleIds[$vid])) {
                        continue;
                    }
                    $linkedVehicleIds[$vid] = true;
                    $noteStr = mb_substr((string) ($meta['notes'] ?: 'Katalog eşleşmesi'), 0, 190, 'UTF-8');
                    $linkedNotes[$vid] = $noteStr;
                    if (!CatalogDb::isPgSql()) {
                        CatalogDb::insert('catalog_product_fitments', [
                            'catalog_product_id' => $prodId,
                            'catalog_vehicle_id' => $vid,
                            'vehicle_brand' => (string) $ov['brand'],
                            'vehicle_model' => trim((string) $ov['series'] . ' ' . (string) $ov['model_body']),
                            'year_from' => $yr,
                            'year_to' => $yr,
                            'engine_info' => (string) $ov['engine'],
                            'body_type' => '',
                            'notes' => $noteStr,
                        ]);
                    }
                }
            }

            if (CatalogDb::isPgSql() && !empty($linkedVehicleIds)) {
                CatalogDb::syncFitmentVector($prodId, array_keys($linkedVehicleIds), $linkedNotes);
            }

            foreach ($carIdsToMatch as $ec => $meta) {
                if (empty($matchedExtIds[$ec]) && !empty($meta['raw'])) {
                    $unmatchedVehicles[] = $meta['raw'];
                }
            }
        }

        foreach ($unmatchedVehicles as $v) {
            CatalogDb::insert('catalog_product_fitments', [
                'catalog_product_id' => $prodId,
                'catalog_vehicle_id' => null,
                'vehicle_brand' => mb_substr((string) ($v['vehicle_brand'] ?? ''), 0, 100, 'UTF-8'),
                'vehicle_model' => mb_substr((string) ($v['vehicle_model'] ?? ''), 0, 180, 'UTF-8'),
                'year_from' => $v['year_from'] ?? null,
                'year_to' => $v['year_to'] ?? null,
                'engine_info' => mb_substr((string) ($v['engine_info'] ?? ''), 0, 190, 'UTF-8'),
                'body_type' => mb_substr((string) ($v['body_type'] ?? ''), 0, 100, 'UTF-8'),
                'notes' => mb_substr((string) ($v['notes'] ?? ''), 0, 190, 'UTF-8'),
            ]);
        }

        return $prodId;
    }

    private function markQueue(int $id, string $status, ?int $prodId, ?string $error): void
    {
        CatalogDb::update('catalog_queue', [
            'status' => $status,
            'catalog_product_id' => $prodId,
            'locked_by' => null,
            'locked_at' => null,
            'last_error' => $error,
            'updated_at' => date('Y-m-d H:i:s'),
        ], 'id = :id', ['id' => $id]);
    }

    public static function recordRun(string $type, string $status, int $processed, int $success, int $errors, string $summary, array $meta = []): void
    {
        CatalogDb::pdo();
        $now = date('Y-m-d H:i:s');
        CatalogDb::insert('catalog_runs', [
            'run_type' => $type,
            'status' => $status,
            'processed_count' => $processed,
            'success_count' => $success,
            'error_count' => $errors,
            'summary' => mb_substr($summary, 0, 500, 'UTF-8'),
            'meta_json' => !empty($meta) ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null,
            'started_at' => $now,
            'finished_at' => $now,
        ]);
    }
}
