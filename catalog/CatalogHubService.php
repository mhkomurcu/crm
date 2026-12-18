<?php

declare(strict_types=1);

require_once __DIR__ . '/CatalogDb.php';

/**
 * Central Catalog Hub Service inside WeTicaret CRM.
 * Manages tenant brand/series requests, approval grants, catalog statistics,
 * and grant-enforced product/vehicle distribution to licensed customer stores.
 */
class CatalogHubService
{
    public static function getStats(): array
    {
        CatalogDb::pdo();
        $qRows = CatalogDb::fetchAll('SELECT status, COUNT(*) AS c FROM catalog_queue GROUP BY status');
        $q = ['pending' => 0, 'processing' => 0, 'done' => 0, 'error' => 0, 'skipped' => 0];
        foreach ($qRows as $r) {
            if (isset($q[(string) $r['status']])) {
                $q[(string) $r['status']] = (int) $r['c'];
            }
        }
        return [
            'vehicles' => (int) (CatalogDb::fetch('SELECT COUNT(*) AS c FROM catalog_vehicles')['c'] ?? 0),
            'brands' => (int) (CatalogDb::fetch('SELECT COUNT(DISTINCT brand) AS c FROM catalog_vehicles')['c'] ?? 0),
            'products' => (int) (CatalogDb::fetch('SELECT COUNT(*) AS c FROM catalog_products')['c'] ?? 0),
            'oems' => (int) (CatalogDb::fetch('SELECT COUNT(*) AS c FROM catalog_product_oems')['c'] ?? 0),
            'queue' => $q,
            'pending_requests' => (int) (crm_fetch("SELECT COUNT(*) AS c FROM crm_catalog_requests WHERE status = 'pending'")['c'] ?? 0),
            'active_grants' => (int) (crm_fetch('SELECT COUNT(*) AS c FROM crm_catalog_grants WHERE is_active = 1')['c'] ?? 0),
        ];
    }

    public static function getCatalogBrandSummary(): array
    {
        CatalogDb::pdo();
        if (CatalogDb::isPgSql()) {
            return CatalogDb::fetchAll(
                'WITH prod_counts AS (
                    SELECT b AS brand, COUNT(*) AS product_count
                    FROM catalog_product_fitment_vectors fv, unnest(fv.vehicle_brands) AS b
                    GROUP BY b
                )
                SELECT v.brand,
                       COUNT(DISTINCT v.series) AS series_count,
                       COUNT(*) AS vehicle_count,
                       COALESCE(pc.product_count, 0) AS product_count
                FROM catalog_vehicles v
                LEFT JOIN prod_counts pc ON pc.brand = v.brand
                GROUP BY v.brand, pc.product_count
                ORDER BY v.brand ASC'
            );
        }
        return CatalogDb::fetchAll(
            'SELECT v.brand,
                    COUNT(DISTINCT v.series) AS series_count,
                    COUNT(DISTINCT v.id) AS vehicle_count,
                    (SELECT COUNT(DISTINCT f.catalog_product_id)
                     FROM catalog_product_fitments f
                     LEFT JOIN catalog_vehicles v2 ON v2.id = f.catalog_vehicle_id
                     WHERE v2.brand = v.brand OR f.vehicle_brand = v.brand) AS product_count
             FROM catalog_vehicles v
             GROUP BY v.brand
             ORDER BY v.brand ASC'
        );
    }

    public static function getSeriesForBrand(string $brand): array
    {
        CatalogDb::pdo();
        $rows = CatalogDb::fetchAll(
            'SELECT series, COUNT(*) AS vehicle_count FROM catalog_vehicles WHERE brand = :b GROUP BY series ORDER BY series ASC',
            ['b' => $brand]
        );
        return $rows;
    }

    public static function getTenantGrants(int $tenantId): array
    {
        CatalogDb::pdo();
        return crm_fetch_all(
            'SELECT * FROM crm_catalog_grants WHERE tenant_id = :tid AND is_active = 1 ORDER BY brand ASC, series ASC',
            ['tid' => $tenantId]
        );
    }

    public static function getTenantRequests(int $tenantId): array
    {
        CatalogDb::pdo();
        return crm_fetch_all(
            'SELECT * FROM crm_catalog_requests WHERE tenant_id = :tid ORDER BY id DESC LIMIT 50',
            ['tid' => $tenantId]
        );
    }

    public static function grantAccess(int $tenantId, string $brand, string $series = '*'): void
    {
        CatalogDb::pdo();
        $brand = trim($brand);
        $series = trim($series) !== '' ? trim($series) : '*';
        if ($tenantId <= 0 || $brand === '') {
            return;
        }
        crm_exec(
            'INSERT INTO crm_catalog_grants (tenant_id, brand, series, is_active, created_at)
             VALUES (:tid, :b, :s, 1, :c)
             ON DUPLICATE KEY UPDATE is_active = 1',
            ['tid' => $tenantId, 'b' => $brand, 's' => $series, 'c' => date('Y-m-d H:i:s')]
        );
    }

    public static function revokeGrant(int $grantId): void
    {
        CatalogDb::pdo();
        crm_exec('DELETE FROM crm_catalog_grants WHERE id = :id', ['id' => $grantId]);
    }

    public static function createRequest(int $tenantId, string $domain, string $brand, string $series = '*', string $note = ''): array
    {
        CatalogDb::pdo();
        $brand = trim($brand);
        $series = trim($series) !== '' ? trim($series) : '*';
        if ($brand === '') {
            return ['ok' => false, 'message' => 'Talep için marka seçimi zorunludur.'];
        }
        $exists = crm_fetch(
            "SELECT id FROM crm_catalog_requests WHERE tenant_id = :tid AND brand = :b AND series = :s AND status = 'pending' LIMIT 1",
            ['tid' => $tenantId, 'b' => $brand, 's' => $series]
        );
        if ($exists !== null) {
            return ['ok' => false, 'message' => 'Bu marka/seri için zaten bekleyen bir talebiniz bulunuyor.'];
        }
        $now = date('Y-m-d H:i:s');
        crm_exec(
            "INSERT INTO crm_catalog_requests (tenant_id, domain, brand, series, customer_note, status, created_at, updated_at)
             VALUES (:tid, :d, :b, :s, :n, 'pending', :c, :u)",
            [
                'tid' => $tenantId,
                'd' => $domain,
                'b' => mb_substr($brand, 0, 100),
                's' => mb_substr($series, 0, 120),
                'n' => mb_substr(trim($note), 0, 500),
                'c' => $now,
                'u' => $now,
            ]
        );
        return ['ok' => true, 'message' => "{$brand}" . ($series !== '*' ? " ({$series})" : ' (Tüm Seriler)') . ' için katalog erişim talebiniz merkeze iletildi.'];
    }

    public static function approveRequest(int $requestId, string $adminNote = ''): bool
    {
        CatalogDb::pdo();
        $req = crm_fetch('SELECT * FROM crm_catalog_requests WHERE id = :id LIMIT 1', ['id' => $requestId]);
        if ($req === null) {
            return false;
        }
        self::grantAccess((int) $req['tenant_id'], (string) $req['brand'], (string) $req['series']);
        crm_exec(
            "UPDATE crm_catalog_requests SET status = 'approved', admin_note = :n, updated_at = :u WHERE id = :id",
            ['n' => mb_substr($adminNote, 0, 500), 'u' => date('Y-m-d H:i:s'), 'id' => $requestId]
        );
        return true;
    }

    public static function rejectRequest(int $requestId, string $adminNote = ''): bool
    {
        CatalogDb::pdo();
        return crm_exec(
            "UPDATE crm_catalog_requests SET status = 'rejected', admin_note = :n, updated_at = :u WHERE id = :id",
            ['n' => mb_substr($adminNote, 0, 500), 'u' => date('Y-m-d H:i:s'), 'id' => $requestId]
        ) > 0;
    }

    /**
     * Returns allowed brand -> series[] map for a tenant based on crm_catalog_grants.
     */
    public static function resolveAllowedScope(int $tenantId): array
    {
        $grants = self::getTenantGrants($tenantId);
        $allowAll = false;
        $brands = [];
        foreach ($grants as $g) {
            $b = trim((string) $g['brand']);
            $s = trim((string) $g['series']);
            if ($b === '*') {
                $allowAll = true;
                break;
            }
            if (!isset($brands[$b])) {
                $brands[$b] = [];
            }
            if ($s === '' || $s === '*') {
                $brands[$b] = ['*'];
            } elseif (!in_array('*', $brands[$b], true)) {
                $brands[$b][] = $s;
            }
        }
        return ['allow_all' => $allowAll, 'brands' => $brands];
    }

    public static function getApprovedFilterOptions(int $tenantId, string $selectedBrand = '', string $selectedSeries = ''): array
    {
        CatalogDb::pdo();
        $scope = self::resolveAllowedScope($tenantId);
        if (!$scope['allow_all'] && empty($scope['brands'])) {
            return [
                'approved_brands' => [],
                'series' => [],
                'years' => [],
                'part_brands' => [],
                'categories' => [],
            ];
        }

        if ($scope['allow_all']) {
            $bRows = CatalogDb::fetchAll('SELECT DISTINCT brand FROM catalog_vehicles ORDER BY brand ASC');
            $approvedBrands = array_map(static fn (array $r): string => (string) $r['brand'], $bRows);
        } else {
            $approvedBrands = array_keys($scope['brands']);
            sort($approvedBrands);
        }

        $series = [];
        $years = [];
        if ($selectedBrand !== '' && ($scope['allow_all'] || isset($scope['brands'][$selectedBrand]))) {
            $sRows = CatalogDb::fetchAll('SELECT DISTINCT series FROM catalog_vehicles WHERE brand = :b ORDER BY series ASC', ['b' => $selectedBrand]);
            $allSeries = array_map(static fn (array $r): string => (string) $r['series'], $sRows);
            if ($scope['allow_all'] || in_array('*', $scope['brands'][$selectedBrand] ?? [], true)) {
                $series = $allSeries;
            } else {
                $allowedS = $scope['brands'][$selectedBrand] ?? [];
                $series = array_values(array_intersect($allSeries, $allowedS));
            }

            if ($selectedSeries !== '' && in_array($selectedSeries, $series, true)) {
                $yRows = CatalogDb::fetchAll(
                    'SELECT DISTINCT year FROM catalog_vehicles WHERE brand = :b AND series = :s ORDER BY year DESC',
                    ['b' => $selectedBrand, 's' => $selectedSeries]
                );
                $years = array_map(static fn (array $r): string => (string) $r['year'], $yRows);
            }
        }

        $pbRows = CatalogDb::fetchAll("SELECT DISTINCT brand_name FROM catalog_products WHERE brand_name <> '' ORDER BY brand_name ASC LIMIT 500");
        $catRows = CatalogDb::fetchAll("SELECT DISTINCT main_category FROM catalog_products WHERE main_category <> '' ORDER BY main_category ASC LIMIT 200");

        return [
            'approved_brands' => $approvedBrands,
            'series' => $series,
            'years' => $years,
            'part_brands' => array_map(static fn (array $r): string => (string) $r['brand_name'], $pbRows),
            'categories' => array_map(static fn (array $r): string => (string) $r['main_category'], $catRows),
        ];
    }

    public static function previewForTenant(int $tenantId, array $filters): array
    {
        CatalogDb::pdo();
        $scope = self::resolveAllowedScope($tenantId);
        if (!$scope['allow_all'] && empty($scope['brands'])) {
            return ['ok' => true, 'vehicles' => 0, 'products' => 0, 'samples' => []];
        }

        [$vWhere, $vParams] = self::buildVehicleWhere($scope, $filters);
        $vehicleCount = (int) (CatalogDb::fetch("SELECT COUNT(*) AS c FROM catalog_vehicles WHERE {$vWhere}", $vParams)['c'] ?? 0);

        [$pSql, $pParams] = self::buildProductFilterSql($scope, $filters);
        $productCount = (int) (CatalogDb::fetch("SELECT COUNT(DISTINCT p.id) AS c FROM catalog_products p {$pSql}", $pParams)['c'] ?? 0);

        $samples = CatalogDb::fetchAll(
            "SELECT DISTINCT p.id, p.source_sku, p.brand_name, p.normalized_title, p.main_category, p.source_price_net, p.source_price_gross, p.source_in_stock
             FROM catalog_products p {$pSql} ORDER BY p.id DESC LIMIT 5",
            $pParams
        );

        return [
            'ok' => true,
            'vehicles' => $vehicleCount,
            'products' => $productCount,
            'samples' => $samples,
        ];
    }

    /**
     * Paginated vehicle tree pull for a tenant (replaces the old offset=0 LIMIT 4000 cap).
     */
    public static function pullVehiclesBatchForTenant(int $tenantId, array $filters, int $offset, int $limit = 2000): array
    {
        CatalogDb::pdo();
        $scope = self::resolveAllowedScope($tenantId);
        if (!$scope['allow_all'] && empty($scope['brands'])) {
            return ['ok' => false, 'message' => 'Onaylı marka/model yetkiniz bulunmuyor. Önce talep oluşturun.'];
        }

        $limit = max(100, min(5000, $limit));
        $offset = max(0, $offset);

        [$vWhere, $vParams] = self::buildVehicleWhere($scope, $filters);
        $total = (int) (CatalogDb::fetch("SELECT COUNT(*) AS c FROM catalog_vehicles WHERE {$vWhere}", $vParams)['c'] ?? 0);
        $vehicles = CatalogDb::fetchAll(
            "SELECT brand, series, year, model_body, transmission, engine, trim_package, signature_hash
             FROM catalog_vehicles WHERE {$vWhere} ORDER BY id ASC LIMIT {$limit} OFFSET {$offset}",
            $vParams
        );

        $nextOffset = $offset + count($vehicles);
        return [
            'ok' => true,
            'total' => $total,
            'next_offset' => $nextOffset,
            'done' => $nextOffset >= $total || count($vehicles) === 0,
            'vehicles' => $vehicles,
        ];
    }

    public static function pullBatchForTenant(
        int $tenantId,
        array $filters,
        int $offset,
        int $limit,
        string $mediaBaseUrl,
        array $pullOpts = []
    ): array {
        CatalogDb::pdo();
        $scope = self::resolveAllowedScope($tenantId);
        if (!$scope['allow_all'] && empty($scope['brands'])) {
            return ['ok' => false, 'message' => 'Onaylı marka/model yetkiniz bulunmuyor. Önce talep oluşturun.'];
        }

        $metaOnly = !empty($pullOpts['meta_only']);
        $skipVehicles = !empty($pullOpts['skip_vehicles']);
        $includeFitments = array_key_exists('include_fitments', $pullOpts) ? (bool) $pullOpts['include_fitments'] : !$metaOnly;
        $includeOems = array_key_exists('include_oems', $pullOpts) ? (bool) $pullOpts['include_oems'] : !$metaOnly;
        $onlyIds = [];
        if (!empty($pullOpts['only_ids']) && is_array($pullOpts['only_ids'])) {
            $onlyIds = array_values(array_unique(array_filter(array_map('intval', $pullOpts['only_ids']), static fn (int $v): bool => $v > 0)));
            if (count($onlyIds) > 60) {
                $onlyIds = array_slice($onlyIds, 0, 60);
            }
        }

        $maxLimit = $metaOnly ? 250 : 60;
        $limit = max(1, min($maxLimit, $limit));
        $offset = max(0, $offset);

        $vehicles = [];
        if ($offset === 0 && !$metaOnly && !$skipVehicles && empty($onlyIds)) {
            [$vWhere, $vParams] = self::buildVehicleWhere($scope, $filters);
            $vehicles = CatalogDb::fetchAll(
                "SELECT brand, series, year, model_body, transmission, engine, trim_package, signature_hash
                 FROM catalog_vehicles WHERE {$vWhere} ORDER BY brand ASC, series ASC, year DESC LIMIT 4000",
                $vParams
            );
        }

        if (!empty($onlyIds)) {
            $total = count($onlyIds);
            if (CatalogDb::isPgSql()) {
                $idLit = '{' . implode(',', $onlyIds) . '}';
                $rows = CatalogDb::fetchAll(
                    'SELECT p.* FROM catalog_products p WHERE p.id = ANY(:only_ids::bigint[]) ORDER BY p.id ASC',
                    ['only_ids' => $idLit]
                );
            } else {
                $ph = implode(',', array_fill(0, count($onlyIds), '?'));
                $rows = CatalogDb::fetchAll("SELECT p.* FROM catalog_products p WHERE p.id IN ({$ph}) ORDER BY p.id ASC", $onlyIds);
            }
        } else {
            [$pSql, $pParams] = self::buildProductFilterSql($scope, $filters);
            $total = (int) (CatalogDb::fetch("SELECT COUNT(DISTINCT p.id) AS c FROM catalog_products p {$pSql}", $pParams)['c'] ?? 0);
            $selectCols = $metaOnly ? 'p.id, p.source_sku, p.brand_name' : 'p.*';
            $rows = CatalogDb::fetchAll(
                "SELECT DISTINCT {$selectCols} FROM catalog_products p {$pSql} ORDER BY p.id ASC LIMIT {$limit} OFFSET {$offset}",
                $pParams
            );
        }

        if ($metaOnly) {
            $metaItems = [];
            foreach ($rows as $r) {
                $rawSku = trim((string) $r['source_sku']);
                $brandStr = trim((string) $r['brand_name']);
                $canonicalSku = $rawSku;
                if ($brandStr !== '' && $rawSku !== '' && stripos($rawSku, $brandStr . ' ') !== 0 && strcasecmp($rawSku, $brandStr) !== 0) {
                    $canonicalSku = mb_substr(trim($brandStr . ' ' . $rawSku), 0, 100, 'UTF-8');
                }
                $metaItems[] = [
                    'hub_id' => (int) $r['id'],
                    'source_sku' => $rawSku,
                    'brand_name' => $brandStr,
                    'canonical_sku' => $canonicalSku,
                ];
            }
            $nextOffset = $offset + count($rows);
            return [
                'ok' => true,
                'total' => $total,
                'next_offset' => $nextOffset,
                'done' => $nextOffset >= $total || count($rows) === 0,
                'vehicles' => [],
                'products' => $metaItems,
            ];
        }

        // Bulk-load OEMs and fitment vectors for the entire batch with minimal memory footprint
        $oemsByPid = [];
        $fitHashesByPid = [];
        $fitNotesByPid = [];
        if (!empty($rows) && CatalogDb::isPgSql()) {
            $pids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
            $pidLit = '{' . implode(',', $pids) . '}';

            if ($includeOems) {
                $allOems = CatalogDb::fetchAll(
                    'SELECT catalog_product_id, oem_code, normalized_oem, code_type, oem_brand
                     FROM catalog_product_oems
                     WHERE catalog_product_id = ANY(:pids::bigint[])',
                    ['pids' => $pidLit]
                );
                foreach ($allOems as $o) {
                    $pKey = (int) $o['catalog_product_id'];
                    unset($o['catalog_product_id']);
                    $oemsByPid[$pKey][] = $o;
                }
                unset($allOems);
            }

            if ($includeFitments) {
                $vecRows = CatalogDb::fetchAll(
                    'SELECT catalog_product_id, vehicle_ids, fitment_notes
                     FROM catalog_product_fitment_vectors
                     WHERE catalog_product_id = ANY(:pids::bigint[])',
                    ['pids' => $pidLit]
                );
                $parsedVecs = [];
                $allVidsSet = [];
                foreach ($vecRows as $vr) {
                    $pKey = (int) $vr['catalog_product_id'];
                    $rawArr = trim((string) ($vr['vehicle_ids'] ?? '{}'), '{}');
                    $vids = $rawArr === '' ? [] : array_map('intval', explode(',', $rawArr));
                    $notes = [];
                    if (!empty($vr['fitment_notes']) && $vr['fitment_notes'] !== '{}') {
                        $decoded = json_decode((string) $vr['fitment_notes'], true);
                        if (is_array($decoded)) {
                            $notes = $decoded;
                        }
                    }
                    $parsedVecs[$pKey] = ['vids' => $vids, 'notes' => $notes];
                    foreach ($vids as $vid) {
                        if ($vid > 0) {
                            $allVidsSet[$vid] = true;
                        }
                    }
                }
                unset($vecRows);

                $vidToHash = [];
                if (!empty($allVidsSet)) {
                    $allVidsList = array_keys($allVidsSet);
                    unset($allVidsSet);
                    $scopeBrandsLit = null;
                    if (!$scope['allow_all'] && !empty($scope['brands'])) {
                        $bEsc = array_map(static fn (string $b): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $b) . '"', array_keys($scope['brands']));
                        $scopeBrandsLit = '{' . implode(',', $bEsc) . '}';
                    }
                    foreach (array_chunk($allVidsList, 50000) as $vidChunk) {
                        $vidLit = '{' . implode(',', $vidChunk) . '}';
                        $vSql = 'SELECT id, signature_hash FROM catalog_vehicles WHERE id = ANY(:vids::int[])';
                        $vParams = ['vids' => $vidLit];
                        if ($scopeBrandsLit !== null) {
                            $vSql .= ' AND brand = ANY(:sb::text[])';
                            $vParams['sb'] = $scopeBrandsLit;
                        }
                        foreach (CatalogDb::fetchAll($vSql, $vParams) as $vr) {
                            $vidToHash[(int) $vr['id']] = (string) $vr['signature_hash'];
                        }
                    }
                    unset($allVidsList);
                }

                // Compact representation: flat unique signature_hash[] + sparse notes map (saves ~85% PHP RAM)
                foreach ($parsedVecs as $pKey => $pv) {
                    $sigSet = [];
                    $pNotes = [];
                    $pvNotes = $pv['notes'];
                    foreach ($pv['vids'] as $vid) {
                        if (!isset($vidToHash[$vid])) {
                            continue;
                        }
                        $sig = $vidToHash[$vid];
                        $sigSet[$sig] = true;
                        if (isset($pvNotes[(string) $vid]) && $pvNotes[(string) $vid] !== '') {
                            $pNotes[$sig] = (string) $pvNotes[(string) $vid];
                        }
                    }
                    $fitHashesByPid[$pKey] = array_keys($sigSet);
                    if (!empty($pNotes)) {
                        $fitNotesByPid[$pKey] = $pNotes;
                    }
                    unset($parsedVecs[$pKey], $sigSet, $pNotes);
                }
                unset($parsedVecs, $vidToHash);
            }
        }

        $items = [];
        foreach ($rows as $r) {
            $pid = (int) $r['id'];
            if (CatalogDb::isPgSql()) {
                $oems = $oemsByPid[$pid] ?? [];
                $fitHashes = $fitHashesByPid[$pid] ?? [];
                $fitNotes = $fitNotesByPid[$pid] ?? [];
                $fits = [];
                unset($oemsByPid[$pid], $fitHashesByPid[$pid], $fitNotesByPid[$pid]);
            } else {
                $oems = $includeOems
                    ? CatalogDb::fetchAll('SELECT oem_code, normalized_oem, code_type, oem_brand FROM catalog_product_oems WHERE catalog_product_id = :id', ['id' => $pid])
                    : [];
                $fitHashes = [];
                $fitNotes = [];
                $fits = $includeFitments
                    ? CatalogDb::fetchAll(
                        'SELECT DISTINCT v.signature_hash, f.notes
                         FROM catalog_product_fitments f
                         INNER JOIN catalog_vehicles v ON v.id = f.catalog_vehicle_id
                         WHERE f.catalog_product_id = :id',
                        ['id' => $pid]
                    )
                    : [];
            }
            $localImgs = json_decode((string) ($r['local_images_json'] ?? '[]'), true) ?: [];
            $imgUrls = [];
            foreach ($localImgs as $img) {
                $img = (string) $img;
                $imgUrls[] = str_starts_with($img, 'http') ? $img : (rtrim($mediaBaseUrl, '/') . '/' . ltrim($img, '/'));
            }

            $rawSku = trim((string) $r['source_sku']);
            $brandStr = trim((string) $r['brand_name']);
            $canonicalSku = $rawSku;
            if ($brandStr !== '' && $rawSku !== '' && stripos($rawSku, $brandStr . ' ') !== 0 && strcasecmp($rawSku, $brandStr) !== 0) {
                $canonicalSku = mb_substr(trim($brandStr . ' ' . $rawSku), 0, 100, 'UTF-8');
            }

            $items[] = [
                'hub_id' => $pid,
                'source_sku' => $rawSku,
                'canonical_sku' => $canonicalSku,
                'brand_name' => $brandStr,
                'main_category' => (string) $r['main_category'],
                'sub_category' => (string) $r['sub_category'],
                'equivalence_group' => (string) $r['equivalence_group'],
                'name' => (string) $r['normalized_title'],
                'slug' => (string) $r['slug'],
                'short_description' => $r['short_description'],
                'description_html' => $r['description_html'],
                'meta_title' => $r['meta_title'],
                'meta_description' => $r['meta_description'],
                'tags' => $r['tags'],
                'price_gross' => (float) $r['source_price_gross'],
                'price_net' => (float) $r['source_price_net'],
                'vat_rate' => (float) $r['vat_rate'],
                'in_stock' => (int) $r['source_in_stock'],
                'weight_kg' => $r['weight_kg'] !== null ? (float) $r['weight_kg'] : null,
                'desi' => (float) $r['desi'],
                'images' => $imgUrls,
                'oems' => $oems,
                'fitment_hashes' => $fitHashes,
                'fitment_notes' => $fitNotes,
                'fitments' => $fits,
            ];
        }

        $nextOffset = $offset + count($rows);
        return [
            'ok' => true,
            'total' => $total,
            'next_offset' => $nextOffset,
            'done' => !empty($onlyIds) ? true : ($nextOffset >= $total || count($rows) === 0),
            'vehicles' => $vehicles,
            'products' => $items,
        ];
    }

    /**
     * Copies vehicles from local store's parts_hub_vehicles (or vehicle_trees) into weticaret_catalog.catalog_vehicles
     * without interrupting any running background sync. Supports both PostgreSQL and MySQL.
     */
    public static function syncVehiclesFromStoreDb(string $storeDbName = 'weticaret'): int
    {
        CatalogDb::pdo();
        $safeDb = preg_replace('/[^a-zA-Z0-9_]/', '', $storeDbName);
        if ($safeDb === '') {
            return 0;
        }

        if (CatalogDb::isPgSql()) {
            @set_time_limit(180);
            global $config;
            $catCfg = $config['catalog_db'] ?? [];
            $host = (string) ($catCfg['host'] ?? '127.0.0.1');
            $port = (int) ($catCfg['port'] ?? 5432);
            $user = (string) ($catCfg['username'] ?? 'postgres');
            $pass = (string) ($catCfg['password'] ?? '');

            $storeDsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $host, $port, $safeDb);
            $storePdo = new PDO($storeDsn, $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);

            $useHubTable = false;
            $hasHub = $storePdo->query("SELECT to_regclass('public.parts_hub_vehicles')")->fetchColumn();
            if ($hasHub) {
                $hubCount = (int) $storePdo->query('SELECT COUNT(*) FROM parts_hub_vehicles')->fetchColumn();
                $useHubTable = $hubCount > 0;
            }

            $cols = [
                'brand', 'series', 'year', 'model_body', 'transmission', 'engine',
                'trim_package', 'signature_hash', 'ext_brand_id', 'ext_series_slug',
                'ext_model_key', 'ext_car_id', 'image_url', 'created_at', 'updated_at',
            ];

            $totalInserted = 0;
            $lastId = 0;
            $chunkSize = 2000;

            while (true) {
                if ($useHubTable) {
                    $st = $storePdo->prepare(
                        'SELECT id, brand, series, year, model_body, transmission, engine, trim_package,
                                signature_hash, ext_brand_id, ext_series_slug, ext_model_key, ext_car_id,
                                image_url, created_at, updated_at
                         FROM parts_hub_vehicles
                         WHERE id > :lid
                         ORDER BY id ASC
                         LIMIT ' . $chunkSize
                    );
                } else {
                    $hasVt = $storePdo->query("SELECT to_regclass('public.vehicle_trees')")->fetchColumn();
                    if (!$hasVt) {
                        break;
                    }
                    $st = $storePdo->prepare(
                        'SELECT id, brand, series, year, model_body, transmission, engine, trim_package,
                                signature_hash, created_at, updated_at
                         FROM vehicle_trees
                         WHERE id > :lid
                         ORDER BY id ASC
                         LIMIT ' . $chunkSize
                    );
                }
                $st->execute(['lid' => $lastId]);
                $rows = $st->fetchAll();
                if (empty($rows)) {
                    break;
                }

                $batch = [];
                foreach ($rows as $r) {
                    $lastId = (int) $r['id'];
                    $sig = trim((string) ($r['signature_hash'] ?? ''));
                    $extCarId = trim((string) ($r['ext_car_id'] ?? ''));
                    if ($extCarId === '') {
                        $extCarId = $sig !== '' ? ('vt:' . $sig) : ('vt:' . $lastId);
                    }
                    $extSeriesSlug = trim((string) ($r['ext_series_slug'] ?? ''));
                    if ($extSeriesSlug === '') {
                        $extSeriesSlug = strtolower(trim((string) ($r['brand'] ?? '')) . '-' . trim((string) ($r['series'] ?? '')));
                        $extSeriesSlug = mb_substr($extSeriesSlug, 0, 100, 'UTF-8');
                    }
                    $batch[] = [
                        'brand' => mb_substr((string) ($r['brand'] ?? ''), 0, 80, 'UTF-8'),
                        'series' => mb_substr((string) ($r['series'] ?? ''), 0, 100, 'UTF-8'),
                        'year' => (int) ($r['year'] ?? 0),
                        'model_body' => mb_substr((string) ($r['model_body'] ?? ''), 0, 150, 'UTF-8'),
                        'transmission' => mb_substr((string) ($r['transmission'] ?? ''), 0, 100, 'UTF-8'),
                        'engine' => mb_substr((string) ($r['engine'] ?? ''), 0, 150, 'UTF-8'),
                        'trim_package' => mb_substr((string) ($r['trim_package'] ?? ''), 0, 150, 'UTF-8'),
                        'signature_hash' => $sig,
                        'ext_brand_id' => mb_substr((string) ($r['ext_brand_id'] ?? ''), 0, 32, 'UTF-8'),
                        'ext_series_slug' => $extSeriesSlug,
                        'ext_model_key' => mb_substr((string) ($r['ext_model_key'] ?? ''), 0, 120, 'UTF-8'),
                        'ext_car_id' => mb_substr($extCarId, 0, 64, 'UTF-8'),
                        'image_url' => mb_substr((string) ($r['image_url'] ?? ''), 0, 500, 'UTF-8'),
                        'created_at' => (string) ($r['created_at'] ?? date('Y-m-d H:i:s')),
                        'updated_at' => (string) ($r['updated_at'] ?? date('Y-m-d H:i:s')),
                    ];
                }

                $totalInserted += CatalogDb::bulkInsert('catalog_vehicles', $cols, $batch, true, 500);
            }

            return $totalInserted;
        }

        return CatalogDb::exec(
            "INSERT IGNORE INTO catalog_vehicles
                (brand, series, year, model_body, transmission, engine, trim_package, signature_hash, ext_brand_id, ext_series_slug, ext_model_key, ext_car_id, image_url, created_at, updated_at)
             SELECT brand, series, year, model_body, transmission, engine, trim_package, signature_hash, ext_brand_id, ext_series_slug, ext_model_key, ext_car_id, image_url, created_at, updated_at
             FROM `{$safeDb}`.`parts_hub_vehicles`"
        );
    }

    private static function buildVehicleWhere(array $scope, array $filters): array
    {
        $where = ['1=1'];
        $params = [];

        if (!$scope['allow_all']) {
            $orParts = [];
            $idx = 0;
            foreach ($scope['brands'] as $b => $sList) {
                $bk = 'gb_' . $idx;
                $params[$bk] = $b;
                if (in_array('*', $sList, true)) {
                    $orParts[] = "brand = :{$bk}";
                } else {
                    $sKeys = [];
                    foreach ($sList as $si => $sv) {
                        $sk = "gs_{$idx}_{$si}";
                        $params[$sk] = $sv;
                        $sKeys[] = ":{$sk}";
                    }
                    $orParts[] = "(brand = :{$bk} AND series IN (" . implode(',', $sKeys) . '))';
                }
                $idx++;
            }
            $where[] = '(' . implode(' OR ', $orParts) . ')';
        }

        if (!empty($filters['vehicle_brand'])) {
            $where[] = 'brand = :f_vb';
            $params['f_vb'] = trim((string) $filters['vehicle_brand']);
        }
        if (!empty($filters['vehicle_series'])) {
            $where[] = 'series = :f_vs';
            $params['f_vs'] = trim((string) $filters['vehicle_series']);
        }
        if (!empty($filters['vehicle_year'])) {
            $where[] = 'year = :f_vy';
            $params['f_vy'] = (int) $filters['vehicle_year'];
        }

        return [implode(' AND ', $where), $params];
    }

    private static function buildProductFilterSql(array $scope, array $filters): array
    {
        if (CatalogDb::isPgSql()) {
            $joins = ' INNER JOIN catalog_product_fitment_vectors fv ON fv.catalog_product_id = p.id ';
            $where = ['1=1'];
            $params = [];

            // Fast path (~2ms): brand-only scope/filter uses GIN index on fv.vehicle_brands TEXT[]
            // instead of building a 30,000+ element vehicle_ids array!
            $hasSeriesOrYearFilter = !empty($filters['vehicle_series']) || !empty($filters['vehicle_year']);
            $scopeHasSpecificSeries = false;
            if (!$scope['allow_all']) {
                foreach ($scope['brands'] as $b => $sList) {
                    if (!in_array('*', $sList, true)) {
                        $scopeHasSpecificSeries = true;
                        break;
                    }
                }
            }

            $needsVehFilter = !$scope['allow_all'] || !empty($filters['vehicle_brand']) || $hasSeriesOrYearFilter;
            if ($needsVehFilter) {
                if (!$hasSeriesOrYearFilter && !$scopeHasSpecificSeries) {
                    $brandList = [];
                    if (!empty($filters['vehicle_brand'])) {
                        $brandList = [trim((string) $filters['vehicle_brand'])];
                    } elseif (!$scope['allow_all']) {
                        $brandList = array_keys($scope['brands']);
                    }
                    if (empty($brandList)) {
                        $where[] = '1=0';
                    } else {
                        $escaped = array_map(static fn (string $b): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $b) . '"', $brandList);
                        $where[] = 'fv.vehicle_brands && :f_brands::text[]';
                        $params['f_brands'] = '{' . implode(',', $escaped) . '}';
                    }
                } else {
                    [$vWhere, $vParams] = self::buildVehicleWhere($scope, $filters);
                    $vRows = CatalogDb::fetchAll("SELECT id FROM catalog_vehicles WHERE {$vWhere}", $vParams);
                    $vids = array_map(static fn (array $r): int => (int) $r['id'], $vRows);
                    if (empty($vids)) {
                        $where[] = '1=0';
                    } else {
                        $where[] = 'fv.vehicle_ids && :f_vids::int[]';
                        $params['f_vids'] = '{' . implode(',', $vids) . '}';
                    }
                }
            }

            if (!empty($filters['part_brand'])) {
                $where[] = 'p.brand_name = :f_pb';
                $params['f_pb'] = trim((string) $filters['part_brand']);
            }
            if (!empty($filters['category'])) {
                $cat = trim((string) $filters['category']);
                $where[] = '(p.main_category = :f_cat1 OR p.sub_category = :f_cat2)';
                $params['f_cat1'] = $cat;
                $params['f_cat2'] = $cat;
            }
            return [$joins . ' WHERE ' . implode(' AND ', $where), $params];
        }

        $joins = ' INNER JOIN catalog_product_fitments pf ON pf.catalog_product_id = p.id
                   LEFT JOIN catalog_vehicles cv ON cv.id = pf.catalog_vehicle_id ';
        $where = ['1=1'];
        $params = [];

        if (!$scope['allow_all']) {
            $orParts = [];
            $idx = 0;
            foreach ($scope['brands'] as $b => $sList) {
                $bk = 'pgb_' . $idx;
                $bk2 = 'pgb2_' . $idx;
                $params[$bk] = $b;
                if (in_array('*', $sList, true)) {
                    $params[$bk2] = $b;
                    $orParts[] = "(cv.brand = :{$bk} OR pf.vehicle_brand = :{$bk2})";
                } else {
                    $sKeys = [];
                    foreach ($sList as $si => $sv) {
                        $sk = "pgs_{$idx}_{$si}";
                        $params[$sk] = $sv;
                        $sKeys[] = ":{$sk}";
                    }
                    $orParts[] = "(cv.brand = :{$bk} AND cv.series IN (" . implode(',', $sKeys) . '))';
                }
                $idx++;
            }
            $where[] = '(' . implode(' OR ', $orParts) . ')';
        }

        if (!empty($filters['vehicle_brand'])) {
            $vb = trim((string) $filters['vehicle_brand']);
            $where[] = '(cv.brand = :f_vb1 OR pf.vehicle_brand = :f_vb2)';
            $params['f_vb1'] = $vb;
            $params['f_vb2'] = $vb;
        }
        if (!empty($filters['vehicle_series'])) {
            $where[] = '(cv.series = :f_vs OR pf.vehicle_model LIKE :f_vs_like)';
            $params['f_vs'] = trim((string) $filters['vehicle_series']);
            $params['f_vs_like'] = '%' . trim((string) $filters['vehicle_series']) . '%';
        }
        if (!empty($filters['vehicle_year'])) {
            $y = (int) $filters['vehicle_year'];
            $where[] = '(cv.year = :f_vy1 OR (pf.year_from <= :f_vy2 AND (pf.year_to IS NULL OR pf.year_to >= :f_vy3)))';
            $params['f_vy1'] = $y;
            $params['f_vy2'] = $y;
            $params['f_vy3'] = $y;
        }
        if (!empty($filters['part_brand'])) {
            $where[] = 'p.brand_name = :f_pb';
            $params['f_pb'] = trim((string) $filters['part_brand']);
        }
        if (!empty($filters['category'])) {
            $cat = trim((string) $filters['category']);
            $where[] = '(p.main_category = :f_cat1 OR p.sub_category = :f_cat2)';
            $params['f_cat1'] = $cat;
            $params['f_cat2'] = $cat;
        }

        return [$joins . ' WHERE ' . implode(' AND ', $where), $params];
    }
}
