<?php

declare(strict_types=1);

/**
 * Self-healing supervisor for CRM Catalog Autopilot.
 *
 * Restart Rules:
 *   exit 0 -> Completed cleanly: STOP (no restart)
 *   exit 4 -> Chunk finished (max_cycles reached) but scan/queue still has work: CONTINUE next chunk
 *   exit 3 -> Another worker holds worker.lock: STOP (prevent overlap)
 *   exit 2 -> Circuit-breaker (403/429): Wait 15 min (900s), retry up to 3 times with slower pacing
 *   exit 1 -> Transient crash/network/DB error: Wait 30s, release stale locks, resume from cursors
 *
 * Example:
 *   C:\xampp\php\php.exe c:\xampp\htdocs\crm\cli\autopilot_supervisor.php --brand="Fiat" --fast-pass --delay=1000 --rpm=30
 *   C:\xampp\php\php.exe c:\xampp\htdocs\crm\cli\autopilot_supervisor.php --brand="Fiat" --series="Egea"
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

@set_time_limit(0);

require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/catalog/CatalogConsumerService.php';

$opts = getopt('', ['brand::', 'series::', 'batch::', 'delay::', 'cooldown::', 'max-cycles::', 'rpm::', 'fast-pass::', 'max-reps::', 'min-subcat::']);
$brand = trim((string) ($opts['brand'] ?? 'Fiat'));
$series = trim((string) ($opts['series'] ?? ''));
$batch = max(5, min(30, (int) ($opts['batch'] ?? 15)));
$delay = max(400, min(5000, (int) ($opts['delay'] ?? 1400)));
$cooldown = max(30, min(600, (int) ($opts['cooldown'] ?? 90)));
$maxCycles = max(10, min(2000, (int) ($opts['max-cycles'] ?? 400)));
$rpm = isset($opts['rpm']) && $opts['rpm'] !== false && (int) $opts['rpm'] > 0
    ? max(5, min(60, (int) $opts['rpm']))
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

$phpBin = PHP_BINARY ?: 'C:\\xampp\\php\\php.exe';
$workerPath = __DIR__ . DIRECTORY_SEPARATOR . 'catalog_worker.php';

$blockRestarts = 0;
$crashRestarts = 0;
$runIndex = 0;

$modeLabel = ($fastPass || $maxReps >= 0 || $minSubcat > 0)
    ? sprintf(' | mod=FAST-PASS (reps=%s, min_subcat=%d)', $maxReps >= 0 ? (string) $maxReps : 'auto', $minSubcat)
    : ' | mod=FULL';
echo "[SUPERVISOR START] {$brand}" . ($series !== '' ? " / {$series}" : '')
    . " | batch={$batch} | delay={$delay}ms"
    . ($rpm > 0 ? " | rpm={$rpm}" : '')
    . $modeLabel . PHP_EOL;
flush();

while (true) {
    $runIndex++;
    $extraFlags = '';
    if ($rpm > 0) {
        $extraFlags .= ' --rpm=' . $rpm;
    }
    if ($fastPass) {
        $extraFlags .= ' --fast-pass=1';
    }
    if ($maxReps >= 0) {
        $extraFlags .= ' --max-reps=' . $maxReps;
    }
    if ($minSubcat > 0) {
        $extraFlags .= ' --min-subcat=' . $minSubcat;
    }

    $cmd = sprintf(
        '"%s" "%s" --mode=autopilot --brand=%s%s --batch=%d --delay=%d --cooldown=%d --max-cycles=%d%s',
        $phpBin,
        $workerPath,
        escapeshellarg($brand),
        $series !== '' ? (' --series=' . escapeshellarg($series)) : '',
        $batch,
        $delay,
        $cooldown,
        $maxCycles,
        $extraFlags
    );

    echo "[SUPERVISOR] Çalıştırma #{$runIndex} başlıyor (" . date('H:i:s') . ")..." . PHP_EOL;
    flush();

    $exitCode = 0;
    passthru($cmd, $exitCode);
    echo "[SUPERVISOR] Çalıştırma #{$runIndex} çıkış kodu: {$exitCode} (" . date('H:i:s') . ")" . PHP_EOL;
    flush();

    if ($exitCode === 0) {
        echo "[SUPERVISOR] Görev eksiksiz tamamlandı. Çıkılıyor." . PHP_EOL;
        exit(0);
    }

    if ($exitCode === 4) {
        $blockRestarts = 0;
        $crashRestarts = 0;
        echo "[SUPERVISOR] Tur tamamlandı ancak kombinasyon/kuyruk bitmedi. 10 sn sonra kaldığı yerden yeni tura geçiliyor..." . PHP_EOL;
        flush();
        sleep(10);
        CatalogDb::resetConnection();
        continue;
    }

    if ($exitCode === 3) {
        echo "[SUPERVISOR] Başka bir işçi zaten aktif (worker.lock). Çakışma önlendi, çıkılıyor." . PHP_EOL;
        exit(0);
    }

    if ($exitCode === 2) {
        $blockRestarts++;
        if ($blockRestarts > 3) {
            echo "[SUPERVISOR] Üst üste 3 soğuma sonrası hâlâ 403/429 alındı. IP güvenliği için tamamen durduruldu." . PHP_EOL;
            exit(2);
        }
        $delay = min(4000, (int) round($delay * 1.4));
        if ($rpm > 0) {
            $rpm = max(12, (int) floor($rpm * 0.75));
        }
        $waitSec = 900 * $blockRestarts; // 15 dk -> 30 dk -> 45 dk
        echo "[SUPERVISOR] Devre kesici tetiklendi. {$waitSec} sn beklenip delay={$delay}ms" . ($rpm > 0 ? " rpm={$rpm}" : '') . " ile yeniden denenecek ({$blockRestarts}/3)..." . PHP_EOL;
        flush();
        sleep($waitSec);
        CatalogConsumerService::releaseStaleLocks(2);
        continue;
    }

    // Transient error (exit 1, etc.)
    $crashRestarts++;
    if ($crashRestarts > 10) {
        echo "[SUPERVISOR] 10 geçici hata sınırı aşıldı; manuel kontrol için durduruldu." . PHP_EOL;
        exit(1);
    }
    echo "[SUPERVISOR] Geçici kesinti (exit {$exitCode}). 30 sn beklenip kilitler temizlenerek devam edilecek ({$crashRestarts}/10)..." . PHP_EOL;
    flush();
    sleep(30);
    CatalogDb::resetConnection();
    CatalogConsumerService::releaseStaleLocks(2);
}
