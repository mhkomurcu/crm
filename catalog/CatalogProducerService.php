<?php

declare(strict_types=1);

require_once __DIR__ . '/CatalogDb.php';
require_once __DIR__ . '/CatalogSettings.php';
require_once __DIR__ . '/CatalogSourceClient.php';

/**
 * Engine 1 (Producer) in CRM:
 * - Syncs 7-level vehicle trees directly into weticaret_catalog.catalog_vehicles
 * - Discovers subcategories & enqueues part URLs into weticaret_catalog.catalog_queue
 */
class CatalogProducerService
{
    private CatalogSourceClient $client;
    private string $brandsCacheFile;
    private string $subcatsCacheFile;

    public function __construct(?CatalogSourceClient $client = null)
    {
        $this->client = $client ?? new CatalogSourceClient('crm_producer');
        $dir = CatalogSettings::cacheDir();
        $this->brandsCacheFile = $dir . DIRECTORY_SEPARATOR . 'manufacturers.json';
        $this->subcatsCacheFile = $dir . DIRECTORY_SEPARATOR . 'subcategories.json';
    }

    public function getManufacturers(bool $forceRefresh = false): array
    {
        CatalogDb::pdo();
        $list = null;

        if (!$forceRefresh && is_file($this->brandsCacheFile) && (time() - (int) filemtime($this->brandsCacheFile)) < 86400) {
            $cached = json_decode((string) file_get_contents($this->brandsCacheFile), true);
            if (is_array($cached) && !empty($cached)) {
                $list = $cached;
            }
        }

        if ($list === null) {
            $this->client->initSession();
            $res = $this->client->getVehicleManufacturers();
            $code = (int) ($res['http_code'] ?? 200);
            if ($code === 403 || $code === 429) {
                return ['ok' => false, 'blocked' => true, 'error' => "Veri kaynağı erişim kısıtlaması (HTTP {$code})."];
            }
            $list = [];
            foreach ((array) ($res['data'] ?? []) as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $id = (string) ($item['key'] ?? $item['id'] ?? $item['marka_id'] ?? '');
                $name = trim((string) ($item['value'] ?? $item['name'] ?? $item['marka_adi'] ?? ''));
                if ($id !== '' && $name !== '') {
                    $list[] = ['id' => $id, 'name' => $name];
                }
            }
            if (!empty($list)) {
                @file_put_contents($this->brandsCacheFile, json_encode($list, JSON_UNESCAPED_UNICODE));
            }
        }

        return ['ok' => true, 'brands' => $list];
    }

    public function getSeries(string $brandId): array
    {
        $this->client->initSession();
        $res = $this->client->getVehicleSeries($brandId);
        $code = (int) ($res['http_code'] ?? 200);
        if ($code === 403 || $code === 429) {
            return ['ok' => false, 'blocked' => true, 'error' => "Veri kaynağı erişim kısıtlaması (HTTP {$code})."];
        }
        if (($res['status'] ?? true) === false) {
            return ['ok' => false, 'blocked' => false, 'error' => (string) ($res['error'] ?? 'Oturum doğrulanamadı.')];
        }

        $series = [];
        foreach ((array) ($res['data'] ?? []) as $item) {
            if (is_array($item)) {
                $slug = trim((string) ($item['baseBrandSlug'] ?? $item['key'] ?? $item['slug'] ?? $item['value'] ?? ''));
                $name = trim((string) ($item['baseBrand'] ?? $item['value'] ?? $item['name'] ?? $slug));
            } else {
                $slug = trim((string) $item);
                $name = ucwords(str_replace('-', ' ', $slug));
            }
            if ($slug !== '') {
                $series[] = ['slug' => $slug, 'name' => $name];
            }
        }
        return ['ok' => true, 'series' => $series];
    }

    public function getYears(string $brandId, string $seriesSlug): array
    {
        CatalogDb::pdo();
        $this->client->initSession();
        $res = $this->client->getVehicleYears($brandId, $seriesSlug);
        $code = (int) ($res['http_code'] ?? 200);
        if ($code === 403 || $code === 429) {
            return ['ok' => false, 'blocked' => true, 'error' => "Veri kaynağı erişim kısıtlaması (HTTP {$code})."];
        }
        if (($res['status'] ?? true) === false) {
            return ['ok' => false, 'blocked' => false, 'error' => (string) ($res['error'] ?? 'Yıl listesi alınamadı.')];
        }

        $years = array_values(array_filter(array_map('strval', (array) ($res['data'] ?? []))));
        $rows = CatalogDb::fetchAll(
            'SELECT DISTINCT year FROM catalog_vehicles WHERE ext_brand_id = :b AND ext_series_slug = :s',
            ['b' => $brandId, 's' => $seriesSlug]
        );
        $existing = array_map(static fn (array $r): string => (string) $r['year'], $rows);

        return ['ok' => true, 'years' => $years, 'existing_years' => $existing];
    }

    public function syncYear(string $brandId, string $brandName, string $seriesSlug, string $seriesName, string $year): array
    {
        CatalogDb::pdo();
        $this->client->initSession();
        $modelsRes = $this->client->getVehicleModels($brandId, $seriesSlug, $year);
        $code = (int) ($modelsRes['http_code'] ?? 200);
        if ($code === 403 || $code === 429) {
            return ['ok' => false, 'blocked' => true, 'error' => "Veri kaynağı erişim kısıtlaması (HTTP {$code})."];
        }
        if (($modelsRes['status'] ?? true) === false) {
            return ['ok' => false, 'blocked' => false, 'error' => (string) ($modelsRes['error'] ?? 'Model listesi alınamadı.')];
        }

        $now = date('Y-m-d H:i:s');
        $yearInt = (int) $year;
        $inserted = 0;

        // Preload already-saved (ext_model_key, transmission, engine) triples so resumed years never waste requests
        $existingTriples = [];
        $existingRows = CatalogDb::fetchAll(
            'SELECT DISTINCT ext_model_key, transmission, engine FROM catalog_vehicles WHERE ext_brand_id = :b AND ext_series_slug = :s AND year = :y',
            ['b' => $brandId, 's' => $seriesSlug, 'y' => $yearInt]
        );
        foreach ($existingRows as $er) {
            $tKey = (string) $er['ext_model_key'] . '|' . (string) $er['transmission'] . '|' . (string) $er['engine'];
            $existingTriples[$tKey] = true;
        }

        foreach ((array) ($modelsRes['data'] ?? []) as $m) {
            $mk = (string) ($m['key'] ?? '');
            $mn = trim((string) ($m['value'] ?? ''));
            $mi = trim((string) ($m['image'] ?? ''));
            if ($mk === '' || $mn === '') {
                continue;
            }

            $gearsRes = $this->client->getVehicleGears($brandId, $seriesSlug, $year, $mk);
            $gCode = (int) ($gearsRes['http_code'] ?? 200);
            if ($gCode === 403 || $gCode === 429) {
                return ['ok' => false, 'blocked' => true, 'http_code' => $gCode, 'error' => "Veri kaynağı erişim kısıtlaması (HTTP {$gCode})."];
            }
            foreach ((array) ($gearsRes['data'] ?? []) as $gi) {
                $gear = is_array($gi) ? trim((string) reset($gi)) : trim((string) $gi);
                if ($gear === '') {
                    continue;
                }

                $engRes = $this->client->getVehicleEngines($brandId, $seriesSlug, $year, $mk, $gear);
                $eCode = (int) ($engRes['http_code'] ?? 200);
                if ($eCode === 403 || $eCode === 429) {
                    return ['ok' => false, 'blocked' => true, 'http_code' => $eCode, 'error' => "Veri kaynağı erişim kısıtlaması (HTTP {$eCode})."];
                }
                foreach ((array) ($engRes['data'] ?? []) as $ei) {
                    $engine = is_array($ei) ? trim((string) reset($ei)) : trim((string) $ei);
                    if ($engine === '') {
                        continue;
                    }

                    $tripleKey = $mk . '|' . $gear . '|' . $engine;
                    if (isset($existingTriples[$tripleKey])) {
                        continue;
                    }

                    $optRes = $this->client->getVehicleOptions($brandId, $seriesSlug, $year, $mk, $gear, $engine);
                    $oCode = (int) ($optRes['http_code'] ?? 200);
                    if ($oCode === 403 || $oCode === 429) {
                        return ['ok' => false, 'blocked' => true, 'http_code' => $oCode, 'error' => "Veri kaynağı erişim kısıtlaması (HTTP {$oCode})."];
                    }
                    foreach ((array) ($optRes['data'] ?? []) as $opt) {
                        $carId = trim((string) ($opt['opsCarId'] ?? $opt['carId'] ?? ''));
                        $extra = trim((string) ($opt['sub_model_name'] ?? $opt['container_name'] ?? ''));
                        if ($carId === '') {
                            continue;
                        }

                        $sig = sha1(mb_strtolower(implode('|', [
                            $brandName, $seriesName, (string) $yearInt, $mn, $gear, $engine, $extra,
                        ])));

                        CatalogDb::upsert(
                            'catalog_vehicles',
                            [
                                'brand' => $brandName,
                                'series' => $seriesName,
                                'year' => $yearInt,
                                'model_body' => $mn,
                                'transmission' => $gear,
                                'engine' => $engine,
                                'trim_package' => $extra,
                                'signature_hash' => $sig,
                                'ext_brand_id' => $brandId,
                                'ext_series_slug' => $seriesSlug,
                                'ext_model_key' => $mk,
                                'ext_car_id' => $carId,
                                'image_url' => $mi,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ],
                            ['ext_car_id', 'year', 'ext_series_slug'],
                            ['model_body', 'transmission', 'engine', 'trim_package', 'image_url', 'updated_at']
                        );
                        $inserted++;
                    }
                }
            }
        }

        return ['ok' => true, 'year' => $year, 'count' => $inserted];
    }

    public function getSubcategories(bool $forceRefresh = false): array
    {
        if (!$forceRefresh && is_file($this->subcatsCacheFile) && (time() - (int) filemtime($this->subcatsCacheFile)) < 86400) {
            $cached = json_decode((string) file_get_contents($this->subcatsCacheFile), true);
            if (is_array($cached) && !empty($cached)) {
                return ['ok' => true, 'subcats' => $cached, 'cached' => true];
            }
        }

        $this->client->initSession();
        $baseQuoted = preg_quote($this->client->getBaseUrl(), '/');
        $mainRes = $this->client->get('/yedek-parcalar');
        if ($mainRes['code'] === 403 || $mainRes['code'] === 429) {
            return ['ok' => false, 'blocked' => true, 'error' => "Veri kaynağı erişim kısıtlaması (HTTP {$mainRes['code']})."];
        }

        $subCats = [];
        $mainCats = [];
        if (preg_match_all('/href="' . $baseQuoted . '\/yedek-parcalar\/([a-z0-9-]+)"[^>]*>([^<]+)/i', $mainRes['body'], $mm, PREG_SET_ORDER)) {
            foreach ($mm as $hit) {
                $mainCats[$hit[1]] = trim(html_entity_decode(strip_tags($hit[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
        }
        if (preg_match_all('/href="' . $baseQuoted . '\/yedek-parcalar\/([a-z0-9-]+)\/([a-z0-9-]+)"[^>]*>(.*?)<\/a>/is', $mainRes['body'], $sm, PREG_SET_ORDER)) {
            foreach ($sm as $hit) {
                $path = $hit[1] . '/' . $hit[2];
                $altName = trim(html_entity_decode(strip_tags($hit[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $anaName = $mainCats[$hit[1]] ?? ucwords(str_replace('-', ' ', $hit[1]));
                if ($altName === '') {
                    $altName = ucwords(str_replace('-', ' ', $hit[2]));
                }
                $subCats[$path] = ['ana' => $anaName, 'alt' => $altName, 'prefix' => $hit[2]];
            }
        }

        foreach (array_keys($mainCats) as $mcSlug) {
            $mcRes = $this->client->get('/yedek-parcalar/' . $mcSlug);
            if ($mcRes['code'] === 403 || $mcRes['code'] === 429) {
                return ['ok' => false, 'blocked' => true, 'error' => "Veri kaynağı erişim kısıtlaması (HTTP {$mcRes['code']})."];
            }
            if ($mcRes['code'] !== 200) {
                continue;
            }
            if (preg_match_all('/href="' . $baseQuoted . '\/yedek-parcalar\/' . preg_quote($mcSlug, '/') . '\/([a-z0-9-]+)"[^>]*>(.*?)<\/a>/is', $mcRes['body'], $esm, PREG_SET_ORDER)) {
                foreach ($esm as $hit) {
                    $path = $mcSlug . '/' . $hit[1];
                    if (!isset($subCats[$path])) {
                        $altName = trim(html_entity_decode(strip_tags($hit[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                        if ($altName === '') {
                            $altName = ucwords(str_replace('-', ' ', $hit[1]));
                        }
                        $subCats[$path] = ['ana' => $mainCats[$mcSlug], 'alt' => $altName, 'prefix' => $hit[1]];
                    }
                }
            }
        }

        if (empty($subCats)) {
            return ['ok' => false, 'blocked' => false, 'error' => 'Alt kategoriler keşfedilemedi (boş yanıt).'];
        }

        @file_put_contents($this->subcatsCacheFile, json_encode($subCats, JSON_UNESCAPED_UNICODE));
        return ['ok' => true, 'subcats' => $subCats, 'cached' => false];
    }

    /**
     * Scans subcategories for a given brand/series (by human name from catalog_vehicles)
     * and inserts unique product URLs into weticaret_catalog.catalog_queue.
     */
    public function scanBatchByBrandSeries(
        string $brandName,
        string $seriesName = '',
        int $offset = 0,
        int $maxNewUrls = 0,
        int $alreadyQueued = 0,
        bool $rescanScanned = false,
        int $timeBudgetSec = 25,
        int $maxRepsPerSeries = -1,
        int $minSubcatCount = 0
    ): array {
        CatalogDb::pdo();
        $subRes = $this->getSubcategories(false);
        if (empty($subRes['ok'])) {
            return $subRes;
        }
        $subCats = $this->filterAndSortSubcategories($subRes['subcats'], $minSubcatCount);

        $where = 'WHERE brand = :b';
        $params = ['b' => trim($brandName)];
        if (trim($seriesName) !== '' && trim($seriesName) !== '*') {
            $where .= ' AND series = :s';
            $params['s'] = trim($seriesName);
        }

        // Deduplicate by (ext_brand_id, ext_series_slug, ext_model_key) picking a REAL (ext_car_id, year)
        // pair from the latest year, excluding synthetic 'vt:*' local-tree rows that don't exist on the source.
        // Round-robin across ALL series first (rn=1 covers every series once before any 2nd body),
        // and cap body/generation reps per series (default: 3 for whole brand, unlimited for single series;
        // fast-pass uses 1) so commercial vans with 80+ identical wheelbase variants don't stall scans.
        $isWholeBrand = (trim($seriesName) === '' || trim($seriesName) === '*');
        $effectiveMaxReps = $maxRepsPerSeries >= 0 ? $maxRepsPerSeries : ($isWholeBrand ? 3 : 0);
        $rnFilter = $effectiveMaxReps > 0 ? ('WHERE series_rn <= ' . $effectiveMaxReps) : '';
        $reps = CatalogDb::fetchAll(
            "WITH base AS (
                 SELECT
                     ext_brand_id,
                     ext_series_slug,
                     series,
                     ext_model_key,
                     year,
                     ext_car_id,
                     COUNT(*) OVER (PARTITION BY ext_brand_id, ext_series_slug, series, ext_model_key) AS cfg_cnt,
                     ROW_NUMBER() OVER (PARTITION BY ext_brand_id, ext_series_slug, series, ext_model_key ORDER BY year DESC, ext_car_id ASC) AS car_rn
                 FROM catalog_vehicles
                 {$where}
                   AND ext_car_id IS NOT NULL
                   AND ext_car_id <> ''
                   AND ext_car_id NOT LIKE 'vt:%'
                   AND ext_model_key IS NOT NULL
                   AND ext_model_key <> ''
             ),
             ranked AS (
                 SELECT
                     ext_brand_id,
                     ext_series_slug,
                     series,
                     ext_model_key,
                     year,
                     ext_car_id,
                     cfg_cnt,
                     ROW_NUMBER() OVER (PARTITION BY ext_brand_id, ext_series_slug ORDER BY cfg_cnt DESC, year DESC) AS series_rn
                 FROM base
                 WHERE car_rn = 1
             )
             SELECT ext_brand_id, ext_series_slug, series, ext_model_key, year, ext_car_id, cfg_cnt
             FROM ranked
             {$rnFilter}
             ORDER BY series_rn ASC, (series = 'Egea') DESC, cfg_cnt DESC, year DESC",
            $params
        );

        if (empty($reps)) {
            return [
                'ok' => true,
                'done' => true,
                'blocked' => false,
                'new_queued' => 0,
                'scanned_this_call' => 0,
                'next_offset' => 0,
                'total_combos' => 0,
                'logs' => ['Seçili marka/seri için catalog_vehicles tablosunda araç kaydı bulunamadı. Önce araç ağacını eşitleyin.'],
            ];
        }

        $combos = [];
        foreach ($reps as $rep) {
            if (empty($rep['ext_car_id']) || !ctype_digit((string) $rep['ext_car_id'])) {
                continue;
            }
            foreach ($subCats as $subPath => $info) {
                $combos[] = [
                    'brand_id' => (string) $rep['ext_brand_id'],
                    'series_slug' => (string) $rep['ext_series_slug'],
                    'car_id' => (string) $rep['ext_car_id'],
                    'year' => (int) $rep['year'],
                    'sub_path' => (string) $subPath,
                    'info' => $info,
                ];
            }
        }

        $totalCombos = count($combos);
        $baseQuoted = preg_quote($this->client->getBaseUrl(), '/');
        $startTime = microtime(true);
        $newQueued = 0;
        $scannedThisCall = 0;
        $blocked = false;
        $limitReached = false;
        $logs = [];
        $now = date('Y-m-d H:i:s');

        $this->client->initSession();

        $i = max(0, $offset);
        for (; $i < $totalCombos; $i++) {
            if ($timeBudgetSec > 0 && (microtime(true) - $startTime) >= $timeBudgetSec) {
                break;
            }

            $c = $combos[$i];
            $subPath = $c['sub_path'];
            $carId = $c['car_id'];
            $year = $c['year'];
            $info = $c['info'];

            if (!$rescanScanned) {
                $doneRow = CatalogDb::fetch(
                    'SELECT id FROM catalog_page_cursors WHERE subcat_path = :sp AND ext_car_id = :cid AND year = :y LIMIT 1',
                    ['sp' => $subPath, 'cid' => $carId, 'y' => $year]
                );
                if ($doneRow !== null) {
                    continue;
                }
            }

            $foundInCombo = 0;
            $hitBlock = false;

            for ($pg = 1; $pg <= 15; $pg++) {
                // Never abort mid-combination after page 1; finishing it marks catalog_page_cursors
                // and prevents re-scanning pages 1..N repeatedly on large 15-page categories.
                if ($pg === 1 && $timeBudgetSec > 0 && (microtime(true) - $startTime) >= $timeBudgetSec) {
                    return [
                        'ok' => true,
                        'done' => false,
                        'blocked' => false,
                        'limit_reached' => false,
                        'new_queued' => $newQueued,
                        'scanned_this_call' => $scannedThisCall,
                        'next_offset' => $i,
                        'total_combos' => $totalCombos,
                        'logs' => $logs,
                    ];
                }

                $url = "/yedek-parcalar/{$subPath}/{$carId}/{$year}" . ($pg > 1 ? "?page={$pg}" : '');
                $res = $this->client->get($url);
                if ($res['code'] === 403 || $res['code'] === 429) {
                    $hitBlock = true;
                    $blocked = true;
                    $logs[] = "Erişim kısıtlaması (HTTP {$res['code']}); tarama durduruldu.";
                    break;
                }
                if ($res['code'] !== 200 || $res['body'] === '') {
                    break;
                }

                $pageLinks = [];
                if (preg_match_all('/class="[^"]*product[^"]*"[^>]*>.*?href="(' . $baseQuoted . '\/[^"\/?]+)"/is', $res['body'], $pcm)) {
                    $pageLinks = array_values(array_unique($pcm[1]));
                } elseif (preg_match_all('/href="(' . $baseQuoted . '\/' . preg_quote((string) $info['prefix'], '/') . '[^"\/?]+)"/i', $res['body'], $pm2)) {
                    $pageLinks = array_values(array_unique($pm2[1]));
                }

                if (empty($pageLinks)) {
                    break;
                }

                foreach ($pageLinks as $lnk) {
                    $affected = CatalogDb::insertIgnore(
                        'catalog_queue',
                        [
                            'url' => $lnk,
                            'main_category' => (string) $info['ana'],
                            'sub_category' => (string) $info['alt'],
                            'ext_brand_id' => $c['brand_id'],
                            'ext_series_slug' => $c['series_slug'],
                            'ext_car_id' => $carId,
                            'status' => 'pending',
                            'created_at' => $now,
                            'updated_at' => $now,
                        ],
                        ['url']
                    );
                    $newQueued += $affected;
                    $foundInCombo++;
                    if ($maxNewUrls > 0 && ($alreadyQueued + $newQueued) >= $maxNewUrls) {
                        $limitReached = true;
                        break 2;
                    }
                }

                if (count($pageLinks) < 12) {
                    break;
                }
            }

            if ($hitBlock) {
                break;
            }

            CatalogDb::upsert(
                'catalog_page_cursors',
                [
                    'subcat_path' => $subPath,
                    'ext_car_id' => $carId,
                    'year' => $year,
                    'found_count' => $foundInCombo,
                    'scanned_at' => $now,
                ],
                ['subcat_path', 'ext_car_id', 'year'],
                ['found_count', 'scanned_at']
            );
            $scannedThisCall++;
            if ($foundInCombo > 0) {
                $logs[] = "{$info['alt']} ({$year}) -> +{$foundInCombo} parça";
            }

            if ($limitReached) {
                $i++;
                break;
            }
        }

        $done = $blocked || $limitReached || ($i >= $totalCombos);

        return [
            'ok' => true,
            'done' => $done,
            'blocked' => $blocked,
            'limit_reached' => $limitReached,
            'new_queued' => $newQueued,
            'scanned_this_call' => $scannedThisCall,
            'next_offset' => $i,
            'total_combos' => $totalCombos,
            'logs' => $logs,
        ];
    }

    /**
     * Filters out low-yield tail subcategories when $minSubcatCount > 0 and orders
     * featured (top-menu) & highest-product-count subcategories first.
     */
    private function filterAndSortSubcategories(array $subCats, int $minSubcatCount): array
    {
        $entries = [];
        $idx = 0;
        foreach ($subCats as $path => $info) {
            $alt = (string) ($info['alt'] ?? '');
            $hasCount = (bool) preg_match('/\((\d+)\)\s*$/', $alt, $m);
            $count = $hasCount ? (int) $m[1] : PHP_INT_MAX;

            if ($minSubcatCount > 0 && $hasCount && $count < $minSubcatCount) {
                continue;
            }

            $entries[] = [
                'path' => (string) $path,
                'info' => $info,
                'weight' => $count,
                'idx' => $idx++,
            ];
        }

        usort($entries, static function (array $a, array $b): int {
            if ($a['weight'] !== $b['weight']) {
                return $b['weight'] <=> $a['weight'];
            }
            return $a['idx'] <=> $b['idx'];
        });

        $result = [];
        foreach ($entries as $e) {
            $result[$e['path']] = $e['info'];
        }
        return $result;
    }
}
