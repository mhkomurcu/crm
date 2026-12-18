<?php

declare(strict_types=1);

/**
 * WeTicaret CRM Central Catalog CLI Worker (writes directly to `weticaret_catalog`).
 *
 * Examples:
 *   php cli/catalog_worker.php --mode=sync-tree --brands="Fiat,Renault"
 *   php cli/catalog_worker.php --mode=enqueue --brand="Fiat" --series="Egea" --max=100
 *   php cli/catalog_worker.php --mode=consume --batch=20 --loops=10
 *   php cli/catalog_worker.php --mode=consume --workers=4 --worker-id=0 --batch=25 --loops=50
 *   php cli/catalog_worker.php --mode=price-sync --batch=30 --loops=10
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

@set_time_limit(0);

require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/catalog/CatalogProducerService.php';
require_once dirname(__DIR__) . '/catalog/CatalogConsumerService.php';

$opts = getopt('', [
    'mode::', 'brand::', 'brands::', 'series::', 'max::', 'rescan::',
    'batch::', 'workers::', 'worker-id::', 'loops::', 'delay::', 'cooldown::', 'rpm::',
    'fast-pass::', 'max-reps::', 'min-subcat::', 'min-year::',
    'force::', 'force-parallel::', 'max-cycles::',
]);
$cfg = CatalogSettings::getAll();
$mode = (string) ($opts['mode'] ?? 'consume');
$delayMs = max(250, min(12000, (int) ($opts['delay'] ?? $cfg['delay_ms'] ?? 1100)));
$cooldownSec = max(15, min(900, (int) ($opts['cooldown'] ?? $cfg['cooldown_sec'] ?? 60)));
$rpmOverride = isset($opts['rpm']) && $opts['rpm'] !== false && (int) $opts['rpm'] > 0
    ? max(4, min(60, (int) $opts['rpm']))
    : 0;
$fastPass = array_key_exists('fast-pass', $opts)
    && $opts['fast-pass'] !== '0'
    && strtolower((string) $opts['fast-pass']) !== 'false';
$maxReps = isset($opts['max-reps']) && $opts['max-reps'] !== false
    ? max(0, min(20, (int) $opts['max-reps']))
    : ($fastPass ? 1 : -1);
$minSubcat = isset($opts['min-subcat']) && $opts['min-subcat'] !== false
    ? max(0, (int) $opts['min-subcat'])
    : ($fastPass ? 200 : 0);

// Single-worker concurrency guard (prevents accidental parallel bursts against source)
$lockHandle = null;
if (empty($opts['force-parallel'])) {
    $lockFile = CatalogSettings::cacheDir() . DIRECTORY_SEPARATOR . 'worker.lock';
    $lockHandle = @fopen($lockFile, 'c+');
    if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
        fwrite(STDERR, "[GUARD] Başka bir CRM katalog worker'ı zaten çalışıyor. Aynı anda tek işçi çalışması engellenmeyi önler.\n");
        exit(3);
    }
    register_shutdown_function(static function () use ($lockHandle): void {
        @flock($lockHandle, LOCK_UN);
        @fclose($lockHandle);
    });
}

if ($mode === 'autopilot') {
    $brand = trim((string) ($opts['brand'] ?? 'Fiat'));
    $series = trim((string) ($opts['series'] ?? ''));
    $maxCycles = max(1, min(2000, (int) ($opts['max-cycles'] ?? 500)));
    $consumeBatch = max(5, min(30, (int) ($opts['batch'] ?? 15)));
    $enqueueStep = 60;

    $client = new CatalogSourceClient('crm_autopilot');
    $client->setPacing($delayMs, (int) ($cfg['jitter_ms'] ?? 650));
    if ($rpmOverride > 0) {
        $client->setMaxRpm($rpmOverride);
    }
    $producer = new CatalogProducerService($client);
    $consumer = new CatalogConsumerService('crm_autopilot', $client);

    $scanOffset = 0;
    $scanExhausted = false;
    $cooldownHits = 0;
    $totalQueued = 0;
    $totalProducts = 0;
    $totalErrors = 0;
    $blocked = false;

    $modeTag = ($fastPass || $maxReps >= 0 || $minSubcat > 0)
        ? sprintf(' | mod=FAST-PASS (reps=%s, min_subcat=%d)', $maxReps >= 0 ? (string) $maxReps : 'auto', $minSubcat)
        : ' | mod=FULL';
    echo "[AUTOPILOT START] Marka: {$brand}" . ($series !== '' ? " / {$series}" : ' (Tüm Seriler)')
        . " | delay={$delayMs}ms | rpm=" . $client->getMaxRpm() . " | cooldown={$cooldownSec}s | max_cycles={$maxCycles}{$modeTag}" . PHP_EOL;
    flush();

    for ($cycle = 1; $cycle <= $maxCycles; $cycle++) {
        try {
            $pendingCount = (int) (CatalogDb::fetch("SELECT COUNT(*) AS c FROM catalog_queue WHERE status = 'pending'")['c'] ?? 0);

            if ($pendingCount < 25 && !$scanExhausted) {
                $eRes = $producer->scanBatchByBrandSeries($brand, $series, $scanOffset, $enqueueStep, 0, false, 40, $maxReps, $minSubcat);
                if (empty($eRes['ok']) || !empty($eRes['blocked'])) {
                    if ($cooldownHits < 3) {
                        $cooldownHits++;
                        $wait = max($client->getLastRetryAfter(), $cooldownSec * $cooldownHits);
                        echo "[COOLDOWN/ENQUEUE] Döngü #{$cycle}: {$wait} sn bekleniyor ({$cooldownHits}/3)..." . PHP_EOL;
                        flush();
                        sleep($wait);
                        $client->initSession(true);
                        continue;
                    }
                    $blocked = true;
                    echo "[CIRCUIT-BREAKER] Enqueue aşamasında üst üste 3 engelleme; güvenli duruş." . PHP_EOL;
                    break;
                }

                $nq = (int) ($eRes['new_queued'] ?? 0);
                $totalQueued += $nq;
                $scanOffset = (int) ($eRes['next_offset'] ?? $scanOffset);
                $totalCombos = (int) ($eRes['total_combos'] ?? 0);
                if ($scanOffset >= $totalCombos && empty($eRes['limit_reached'])) {
                    $scanExhausted = true;
                }
                echo "[ENQUEUE #{$cycle}] Kombinasyon {$scanOffset}/{$totalCombos} | +{$nq} yeni URL (Toplam kuyruk eklenen: {$totalQueued})" . PHP_EOL;
                flush();
                $cooldownHits = 0;
            }

            $cRes = $consumer->processBatch($consumeBatch);
            $ok = (int) ($cRes['succeeded'] ?? 0);
            $err = (int) ($cRes['errors'] ?? 0);
            $proc = (int) ($cRes['processed'] ?? 0);
            $totalProducts += $ok;
            $totalErrors += $err;

            echo "[CONSUME #{$cycle}] İşlenen: {$proc} | Başarılı: +{$ok} (Toplam: {$totalProducts}) | Hata: {$err} | Blocked: " . (!empty($cRes['blocked']) ? 'evet' : 'hayır') . PHP_EOL;
            flush();

            if (!empty($cRes['blocked'])) {
                if ($cooldownHits < 3) {
                    $cooldownHits++;
                    $wait = max($client->getLastRetryAfter(), $cooldownSec * $cooldownHits);
                    echo "[COOLDOWN/CONSUME] Döngü #{$cycle}: {$wait} sn bekleniyor ({$cooldownHits}/3)..." . PHP_EOL;
                    flush();
                    sleep($wait);
                    $client->initSession(true);
                    continue;
                }
                $blocked = true;
                echo "[CIRCUIT-BREAKER] Consume aşamasında üst üste 3 engelleme; güvenli duruş." . PHP_EOL;
                break;
            }

            $cooldownHits = 0;

            if ($proc === 0 && $scanExhausted) {
                echo "[AUTOPILOT DONE] {$brand} için tüm kombinasyonlar ve kuyruk tamamlandı." . PHP_EOL;
                break;
            }

            // Calm breather between cycles (shorter when no product pages were fetched)
            sleep($proc > 0 ? 15 : 2);
        } catch (Throwable $e) {
            echo "[RECOVER #{$cycle}] Geçici hata yakalandı: " . mb_substr($e->getMessage(), 0, 180) . " -> 30 sn beklenip devam edilecek..." . PHP_EOL;
            flush();
            CatalogDb::resetConnection();
            sleep(30);
            CatalogConsumerService::releaseStaleLocks(2);
            $client->initSession(true);
        }
    }

    $completedAll = !$blocked && $scanExhausted && (
        (int) (CatalogDb::fetch("SELECT COUNT(*) AS c FROM catalog_queue WHERE status = 'pending'")['c'] ?? 0) === 0
    );
    $status = $blocked ? 'blocked' : ($completedAll ? 'completed' : 'partial');
    $summary = "Otopilot ({$brand}): +{$totalQueued} kuyruğa eklendi, +{$totalProducts} ürün merkeze işlendi ({$totalErrors} hata).";
    CatalogConsumerService::recordRun('consume', $status, $totalProducts + $totalErrors, $totalProducts, $totalErrors, $summary);
    echo "[SUMMARY] {$summary}" . PHP_EOL;
    if ($blocked) {
        exit(2);
    }
    if (!$completedAll) {
        echo "[AUTOPILOT CONTINUE] max_cycles ({$maxCycles}) doldu ancak tarama/kuyruk devam ediyor; supervisor yeni tura geçecek." . PHP_EOL;
        exit(4);
    }
    exit(0);
}

if ($mode === 'enqueue') {
    $brand = trim((string) ($opts['brand'] ?? ''));
    $series = trim((string) ($opts['series'] ?? ''));
    $maxNew = max(0, (int) ($opts['max'] ?? 0));
    $rescan = !empty($opts['rescan']);

    if ($brand === '') {
        fwrite(STDERR, "Hata: --brand parametresi zorunludur (Örn: --brand=\"Fiat\" --series=\"Egea\").\n");
        exit(1);
    }

    $client = new CatalogSourceClient('cli_enqueue');
    $client->setPacing($delayMs, 180);
    if ($rpmOverride > 0) {
        $client->setMaxRpm($rpmOverride);
    }
    $producer = new CatalogProducerService($client);

    $offset = 0;
    $totalQueued = 0;
    $totalScanned = 0;
    $blocked = false;
    $cooldownRetries = 0;

    $modeTag = ($fastPass || $maxReps >= 0 || $minSubcat > 0)
        ? sprintf(' | mod=FAST-PASS (reps=%s, min_subcat=%d)', $maxReps >= 0 ? (string) $maxReps : 'auto', $minSubcat)
        : '';
    echo "[START] Kuyruk taraması: {$brand}" . ($series !== '' ? " / {$series}" : ' (Tüm Seriler)') . ($maxNew > 0 ? " | Limit: {$maxNew}" : '') . $modeTag . PHP_EOL;
    flush();

    while (true) {
        $res = $producer->scanBatchByBrandSeries($brand, $series, $offset, $maxNew, $totalQueued, $rescan, 30, $maxReps, $minSubcat);
        if (empty($res['ok'])) {
            echo '[ERR] ' . ($res['error'] ?? 'Bilinmeyen hata') . PHP_EOL;
            if (!empty($res['blocked']) && $cooldownRetries < 3) {
                $cooldownRetries++;
                echo "  [COOLDOWN] {$cooldownSec} sn bekleniyor ({$cooldownRetries}/3)..." . PHP_EOL;
                flush();
                sleep($cooldownSec);
                $client->initSession(true);
                continue;
            }
            $blocked = !empty($res['blocked']);
            break;
        }

        $totalQueued += (int) ($res['new_queued'] ?? 0);
        $totalScanned += (int) ($res['scanned_this_call'] ?? 0);
        $offset = (int) ($res['next_offset'] ?? $offset);
        $totalCombos = (int) ($res['total_combos'] ?? 0);

        foreach ((array) ($res['logs'] ?? []) as $line) {
            echo "  {$line}" . PHP_EOL;
        }
        echo "  [PROGRESS] Kombinasyon: {$offset}/{$totalCombos} | Yeni Kuyruk: +{$totalQueued}" . PHP_EOL;
        flush();

        if (!empty($res['blocked'])) {
            if ($cooldownRetries < 3) {
                $cooldownRetries++;
                echo "  [COOLDOWN] HTTP 403/429 -> {$cooldownSec} sn bekleniyor ({$cooldownRetries}/3)..." . PHP_EOL;
                flush();
                sleep($cooldownSec);
                $client->initSession(true);
                continue;
            }
            $blocked = true;
            break;
        }

        if (!empty($res['done']) || !empty($res['limit_reached'])) {
            break;
        }
    }

    $status = $blocked ? 'blocked' : 'completed';
    $summary = "Kuyruk taraması ({$brand}" . ($series !== '' ? "/{$series}" : '') . "): {$totalScanned} kombinasyon tarandı, +{$totalQueued} yeni ürün kuyruğa eklendi.";
    CatalogConsumerService::recordRun('enqueue', $status, $totalScanned, $totalQueued, $blocked ? 1 : 0, $summary);
    echo "[DONE] {$summary}" . PHP_EOL;
    exit($blocked ? 2 : 0);
}

if ($mode === 'sync-tree') {
    $force = !empty($opts['force']);
    $minYear = isset($opts['min-year']) && $opts['min-year'] !== false ? max(0, (int) $opts['min-year']) : 0;
    $brandListRaw = !empty($opts['brands']) ? (string) $opts['brands'] : (string) ($opts['brand'] ?? '');
    $brandFilter = [];
    if ($brandListRaw !== '') {
        foreach (explode(',', $brandListRaw) as $bf) {
            $bf = mb_strtolower(trim($bf), 'UTF-8');
            if ($bf !== '') {
                $brandFilter[$bf] = true;
            }
        }
    }
    $seriesFilter = mb_strtolower(trim((string) ($opts['series'] ?? '')), 'UTF-8');

    $statePath = CatalogSettings::cacheDir() . DIRECTORY_SEPARATOR . 'sync_tree_state.json';
    $partialKey = '';
    if (is_file($statePath)) {
        $st = json_decode((string) @file_get_contents($statePath), true);
        if (is_array($st) && !empty($st['partial_key'])) {
            $partialKey = (string) $st['partial_key'];
        }
    }
    $savePartial = static function (string $key) use ($statePath): void {
        @file_put_contents($statePath, json_encode(['partial_key' => $key, 'updated_at' => date('Y-m-d H:i:s')], JSON_UNESCAPED_UNICODE));
    };

    $client = new CatalogSourceClient('cli_crm_tree');
    $client->setPacing($delayMs, 250);
    if ($rpmOverride > 0) {
        $client->setMaxRpm($rpmOverride);
    }
    $producer = new CatalogProducerService($client);

    $runWithCooldown = static function (callable $fn, string $label) use ($client, $cooldownSec): array {
        $maxRetries = 12;
        for ($try = 0; $try <= $maxRetries; $try++) {
            try {
                $res = $fn();
            } catch (Throwable $e) {
                echo "  [RECOVER] {$label} geçici hata: " . mb_substr($e->getMessage(), 0, 150) . " -> 20 sn bekleniyor..." . PHP_EOL;
                flush();
                CatalogDb::resetConnection();
                sleep(20);
                $client->initSession(true);
                continue;
            }
            if (!empty($res['ok'])) {
                return $res;
            }
            $code = (int) ($res['http_code'] ?? 0);
            $err = (string) ($res['error'] ?? '');
            $isBlocked = !empty($res['blocked']) || $code === 429 || $code === 403 || str_contains($err, '429') || str_contains($err, '403');
            $isTransient = in_array($code, [0, 502, 503, 504], true);
            if (($isBlocked || $isTransient) && $try < $maxRetries) {
                $wait = $isBlocked
                    ? min(1800, max($client->getLastRetryAfter() + 20, 920, (int) ($cooldownSec * (1 + $try))))
                    : min(60, 15 * ($try + 1));
                echo "  [COOLDOWN] {$label} -> {$err} | {$wait} sn bekleniyor (deneme " . ($try + 1) . "/{$maxRetries} | yeni hız: delay=" . $client->getDelayMs() . "ms, rpm=" . $client->getMaxRpm() . ")..." . PHP_EOL;
                flush();
                sleep($wait);
                $client->initSession(true);
                continue;
            }
            return $res;
        }
        return ['ok' => false, 'blocked' => true, 'error' => 'Maksimum soğuma denemesi aşıldı.'];
    };

    $mRes = $runWithCooldown(static fn (): array => $producer->getManufacturers(false), 'Markalar');
    if (empty($mRes['ok'])) {
        echo '[ERR] ' . ($mRes['error'] ?? 'Markalar alınamadı.') . PHP_EOL;
        exit(1);
    }

    $totalInserted = 0;
    $yearsSynced = 0;
    $yearsSkipped = 0;
    $blocked = false;

    echo "[SYNC-TREE START] Markalar: " . ($brandListRaw !== '' ? $brandListRaw : 'Tümü')
        . ($minYear > 0 ? " | min_year={$minYear}" : '')
        . " | delay={$delayMs}ms | rpm=" . $client->getMaxRpm() . " | cooldown={$cooldownSec}s" . PHP_EOL;
    flush();

    foreach ($mRes['brands'] as $b) {
        $bId = (string) $b['id'];
        $bName = (string) $b['name'];
        if (!empty($brandFilter) && !isset($brandFilter[mb_strtolower($bName, 'UTF-8')])) {
            continue;
        }

        $sRes = $runWithCooldown(static fn (): array => $producer->getSeries($bId), "{$bName} serileri");
        if (empty($sRes['ok'])) {
            echo "[STOP] {$bName}: " . ($sRes['error'] ?? 'Hata') . PHP_EOL;
            if (!empty($sRes['blocked'])) {
                $blocked = true;
                break;
            }
            continue;
        }

        $totalSeries = count($sRes['series']);
        echo "[MARKA] {$bName} ({$totalSeries} seri)" . PHP_EOL;
        flush();

        foreach ($sRes['series'] as $sIdx => $s) {
            if ($seriesFilter !== '' && mb_strtolower((string) $s['name'], 'UTF-8') !== $seriesFilter && mb_strtolower((string) $s['slug'], 'UTF-8') !== $seriesFilter) {
                continue;
            }
            $sPos = $sIdx + 1;
            $sSlug = (string) $s['slug'];
            $sName = (string) $s['name'];
            $yRes = $runWithCooldown(static fn (): array => $producer->getYears($bId, $sSlug), "{$bName}/{$sName} yılları");
            if (empty($yRes['ok'])) {
                if (!empty($yRes['blocked'])) {
                    $blocked = true;
                    break 2;
                }
                continue;
            }
            $existing = array_flip($yRes['existing_years'] ?? []);
            foreach ($yRes['years'] as $y) {
                $yStr = (string) $y;
                if ($minYear > 0 && (int) $yStr > 0 && (int) $yStr < $minYear) {
                    $yearsSkipped++;
                    continue;
                }
                $yearKey = "{$bId}|{$sSlug}|{$yStr}";
                if (!$force && isset($existing[$yStr]) && $partialKey !== $yearKey) {
                    $yearsSkipped++;
                    continue;
                }
                $savePartial($yearKey);
                $r = $runWithCooldown(
                    static fn (): array => $producer->syncYear($bId, $bName, $sSlug, $sName, $yStr),
                    "{$bName}/{$sName} ({$yStr})"
                );
                if (empty($r['ok'])) {
                    if (!empty($r['blocked'])) {
                        $blocked = true;
                        break 3;
                    }
                    continue;
                }
                if ($partialKey === $yearKey) {
                    $partialKey = '';
                }
                $savePartial('');

                $cnt = (int) ($r['count'] ?? 0);
                $totalInserted += $cnt;
                $yearsSynced++;
                echo "  [OK] [{$sPos}/{$totalSeries}] {$bName} / {$sName} ({$yStr}) -> +{$cnt} araç (Toplam: +{$totalInserted})" . PHP_EOL;
                flush();
            }
        }
    }

    $status = $blocked ? 'blocked' : 'completed';
    $summary = "Merkezi araç ağacı ({$status}): {$yearsSynced} yıl çekildi, {$yearsSkipped} yıl atlandı, +{$totalInserted} araç yazıldı.";
    CatalogConsumerService::recordRun('tree_sync', $status, $yearsSynced + $yearsSkipped, $totalInserted, $blocked ? 1 : 0, $summary);
    echo "[DONE] {$summary}" . PHP_EOL;
    exit($blocked ? 2 : 0);
}

$batch = max(1, min(100, (int) ($opts['batch'] ?? 20)));
$workers = max(1, min(16, (int) ($opts['workers'] ?? 1)));
$workerId = max(0, min($workers - 1, (int) ($opts['worker-id'] ?? 0)));
$loops = max(1, min(500, (int) ($opts['loops'] ?? 1)));

$client = new CatalogSourceClient("crm_cli_{$workerId}_of_{$workers}");
$client->setPacing($delayMs, 180);
$consumer = new CatalogConsumerService("crm_cli_{$workerId}_of_{$workers}", $client);

$totalProcessed = 0;
$totalOk = 0;
$totalErr = 0;
$blocked = false;
$cooldownHits = 0;

for ($i = 1; $i <= $loops; $i++) {
    if ($mode === 'price-sync') {
        $res = $consumer->refreshPricesBatch($batch);
        $totalProcessed += (int) ($res['processed'] ?? 0);
        $totalOk += (int) ($res['updated'] ?? 0);
        echo json_encode(['loop' => $i, 'mode' => 'price-sync', 'processed' => $res['processed'] ?? 0, 'updated' => $res['updated'] ?? 0, 'blocked' => $res['blocked'] ?? false], JSON_UNESCAPED_UNICODE) . PHP_EOL;
        flush();
        if (!empty($res['blocked'])) {
            if ($cooldownHits < 3) {
                $cooldownHits++;
                $wait = max($client->getLastRetryAfter(), $cooldownSec * $cooldownHits);
                echo "[COOLDOWN] 403/429 algılandı -> {$wait} sn bekleniyor ({$cooldownHits}/3)..." . PHP_EOL;
                flush();
                sleep($wait);
                $client->initSession(true);
                continue;
            }
            $blocked = true;
            break;
        }
        $cooldownHits = 0;
        if ((int) ($res['processed'] ?? 0) === 0) {
            break;
        }
    } else {
        $res = $consumer->processBatch($batch, $workerId, $workers);
        $totalProcessed += (int) ($res['processed'] ?? 0);
        $totalOk += (int) ($res['succeeded'] ?? 0);
        $totalErr += (int) ($res['errors'] ?? 0);
        echo json_encode([
            'loop' => $i,
            'mode' => 'consume',
            'worker' => $workerId,
            'processed' => $res['processed'] ?? 0,
            'succeeded' => $res['succeeded'] ?? 0,
            'errors' => $res['errors'] ?? 0,
            'blocked' => $res['blocked'] ?? false,
        ], JSON_UNESCAPED_UNICODE) . PHP_EOL;
        flush();
        if (!empty($res['blocked'])) {
            if ($cooldownHits < 3) {
                $cooldownHits++;
                $wait = max($client->getLastRetryAfter(), $cooldownSec * $cooldownHits);
                echo "[COOLDOWN] 403/429 algılandı -> {$wait} sn bekleniyor ({$cooldownHits}/3)..." . PHP_EOL;
                flush();
                sleep($wait);
                $client->initSession(true);
                continue;
            }
            $blocked = true;
            break;
        }
        $cooldownHits = 0;
        if ((int) ($res['processed'] ?? 0) === 0) {
            break;
        }
    }
}

$runType = $mode === 'price-sync' ? 'price_sync' : 'consume';
CatalogConsumerService::recordRun(
    $runType,
    $blocked ? 'blocked' : 'completed',
    $totalProcessed,
    $totalOk,
    $totalErr,
    "CLI {$runType}: {$totalProcessed} işlendi, {$totalOk} başarılı, {$totalErr} hata."
);
