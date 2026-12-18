<?php

declare(strict_types=1);

require_once __DIR__ . '/CatalogSettings.php';

/**
 * Isolated, CSRF & cookie-aware HTTP client for the CRM Central Catalog Engine.
 */
class CatalogSourceClient
{
    private string $baseUrl;
    private string $cookieFile;
    private string $csrfName = 'csrf_ops_token';
    private string $csrfHash = '';
    private int $delayMs;
    private int $jitterMs;
    private int $timeoutSec;
    private int $maxRpm;
    private int $pauseEvery;
    private int $pauseSec;
    private int $requestCount = 0;
    private array $recentTimestamps = [];
    private int $lastRetryAfter = 0;
    private string $proxyUrl;
    private string $proxyAuth;
    private bool $sessionInitialized = false;

    public function __construct(string $channel = 'default')
    {
        $cfg = CatalogSettings::getAll();
        $this->baseUrl = CatalogSettings::getSourceBaseUrl();
        $safeChannel = preg_replace('/[^a-z0-9_-]+/i', '_', $channel) ?: 'default';
        $this->cookieFile = CatalogSettings::cacheDir() . DIRECTORY_SEPARATOR . 'session_' . $safeChannel . '.txt';
        $this->delayMs = (int) $cfg['delay_ms'];
        $this->jitterMs = (int) $cfg['jitter_ms'];
        $this->timeoutSec = (int) $cfg['timeout_sec'];
        $this->maxRpm = (int) ($cfg['max_rpm'] ?? 25);
        $this->pauseEvery = (int) ($cfg['pause_every'] ?? 20);
        $this->pauseSec = (int) ($cfg['pause_sec'] ?? 10);
        $this->proxyUrl = (string) $cfg['proxy_url'];
        $this->proxyAuth = (string) $cfg['proxy_auth'];
    }

    public function getLastRetryAfter(): int
    {
        return $this->lastRetryAfter;
    }

    public function slowDownAdaptive(): void
    {
        $this->delayMs = min(12000, max(3400, (int) round($this->delayMs * 1.5)));
        $this->jitterMs = min(3000, (int) round(max(300, $this->jitterMs) * 1.3));
        $this->maxRpm = max(6, min(14, (int) floor($this->maxRpm * 0.75)));
    }

    public function getDelayMs(): int
    {
        return $this->delayMs;
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    public function setPacing(int $delayMs, int $jitterMs = 200): void
    {
        $this->delayMs = max(100, min(12000, $delayMs));
        $this->jitterMs = max(0, min(3000, $jitterMs));
    }

    public function setMaxRpm(int $maxRpm): void
    {
        $this->maxRpm = max(4, min(60, $maxRpm));
    }

    public function getMaxRpm(): int
    {
        return $this->maxRpm;
    }

    public function initSession(bool $force = false): void
    {
        if ($this->sessionInitialized && !$force && $this->csrfHash !== '') {
            return;
        }
        if ($force && is_file($this->cookieFile)) {
            @unlink($this->cookieFile);
        }
        $this->get('/arac');
        $this->refreshCsrf();
        $this->sessionInitialized = true;
    }

    public function refreshCsrf(): bool
    {
        $res = $this->request('GET', '/Ajax/getCsrf/', [], ['X-Requested-With: XMLHttpRequest']);
        $json = json_decode($res['body'], true);
        if (is_array($json) && !empty($json['token_hash'])) {
            $this->csrfName = (string) ($json['token_name'] ?? 'csrf_ops_token');
            $this->csrfHash = (string) $json['token_hash'];
            return true;
        }
        return false;
    }

    public function get(string $pathOrUrl): array
    {
        return $this->request('GET', $pathOrUrl);
    }

    public function postAjax(string $path, array $data = []): array
    {
        if ($this->csrfHash === '') {
            $this->refreshCsrf();
        }
        $payload = array_merge($data, [$this->csrfName => $this->csrfHash]);
        $res = $this->request('POST', $path, $payload, ['X-Requested-With: XMLHttpRequest']);

        if ($res['code'] === 429) {
            return ['status' => false, 'http_code' => 429, 'retry_after' => (int) ($res['retry_after'] ?? 0)];
        }

        if ($res['code'] === 403) {
            sleep(3);
            if ($this->refreshCsrf()) {
                $payload = array_merge($data, [$this->csrfName => $this->csrfHash]);
                $res = $this->request('POST', $path, $payload, ['X-Requested-With: XMLHttpRequest']);
            }
            if ($res['code'] === 403 || $res['code'] === 429) {
                return ['status' => false, 'http_code' => $res['code'], 'retry_after' => (int) ($res['retry_after'] ?? 0)];
            }
        }

        $json = json_decode($res['body'], true);
        if (is_array($json) && !empty($json['csrf']['token_hash'])) {
            $this->csrfName = (string) ($json['csrf']['token_name'] ?? $this->csrfName);
            $this->csrfHash = (string) $json['csrf']['token_hash'];
        }

        if (is_array($json) && ($json['status'] ?? true) === false && !empty($json['error'])) {
            $payload = array_merge($data, [$this->csrfName => $this->csrfHash]);
            $res = $this->request('POST', $path, $payload, ['X-Requested-With: XMLHttpRequest']);
            $json = json_decode($res['body'], true);
            if (is_array($json) && !empty($json['csrf']['token_hash'])) {
                $this->csrfName = (string) ($json['csrf']['token_name'] ?? $this->csrfName);
                $this->csrfHash = (string) $json['csrf']['token_hash'];
            }

            if (is_array($json) && ($json['status'] ?? true) === false) {
                $this->csrfHash = '';
                $this->sessionInitialized = false;
                $this->initSession(true);
                $payload = array_merge($data, [$this->csrfName => $this->csrfHash]);
                $res = $this->request('POST', $path, $payload, ['X-Requested-With: XMLHttpRequest']);
                $json = json_decode($res['body'], true);
                if (is_array($json) && !empty($json['csrf']['token_hash'])) {
                    $this->csrfName = (string) ($json['csrf']['token_name'] ?? $this->csrfName);
                    $this->csrfHash = (string) $json['csrf']['token_hash'];
                }
            }
        }

        if (is_array($json)) {
            $json['http_code'] = $res['code'];
            return $json;
        }

        return ['status' => false, 'http_code' => $res['code']];
    }

    public function getVehicleManufacturers(): array
    {
        return $this->postAjax('/Ajax/getCarManufacturers');
    }

    public function getVehicleSeries(string $brandId): array
    {
        return $this->postAjax('/Ajax/getCarBaseBrands/' . rawurlencode($brandId));
    }

    public function getVehicleYears(string $brandId, string $seriesSlug): array
    {
        return $this->postAjax('/Ajax/getCarYears/' . rawurlencode($brandId) . '/' . rawurlencode($seriesSlug));
    }

    public function getVehicleModels(string $brandId, string $seriesSlug, string $year): array
    {
        return $this->postAjax('/Ajax/getCarBaseModels/' . rawurlencode($brandId) . '/' . rawurlencode($seriesSlug) . '/' . rawurlencode($year));
    }

    public function getVehicleGears(string $brandId, string $seriesSlug, string $year, string $modelKey): array
    {
        return $this->postAjax('/Ajax/getCarGearTypes/' . rawurlencode($brandId) . '/' . rawurlencode($seriesSlug) . '/' . rawurlencode($year) . '/' . rawurlencode($modelKey));
    }

    public function getVehicleEngines(string $brandId, string $seriesSlug, string $year, string $modelKey, string $gear): array
    {
        $qs = http_build_query(['gear' => $gear]);
        return $this->postAjax('/Ajax/getCarEngineTypes/' . rawurlencode($brandId) . '/' . rawurlencode($seriesSlug) . '/' . rawurlencode($year) . '/' . rawurlencode($modelKey) . '?' . $qs);
    }

    public function getVehicleOptions(string $brandId, string $seriesSlug, string $year, string $modelKey, string $gear, string $engine): array
    {
        $qs = http_build_query(['gear' => $gear, 'engine' => $engine]);
        return $this->postAjax('/Ajax/getCarAllOptions/' . rawurlencode($brandId) . '/' . rawurlencode($seriesSlug) . '/' . rawurlencode($year) . '/' . rawurlencode($modelKey) . '?' . $qs);
    }

    public function getCompatibleCars(string $stockCode, string $manuId): array
    {
        return $this->postAjax('/Ajax/getCarsByStokAndMarkaAndModel', [
            'stok' => $stockCode,
            'manuId' => $manuId,
        ]);
    }

    public function getAlternativeBrands(array $params): array
    {
        return $this->postAjax('/Ajax/AlternativeBrands', $params);
    }

    private function request(string $method, string $pathOrUrl, array $postData = [], array $headers = []): array
    {
        // 1. Periodic breather pause (avoids sustained bursts)
        if ($this->pauseEvery > 0 && $this->pauseSec > 0 && $this->requestCount > 0 && ($this->requestCount % $this->pauseEvery) === 0) {
            sleep($this->pauseSec);
        }

        // 2. Sliding-window per-minute request budget (max_rpm)
        if ($this->maxRpm > 0) {
            $nowTs = microtime(true);
            $this->recentTimestamps = array_values(array_filter(
                $this->recentTimestamps,
                static fn (float $t): bool => ($nowTs - $t) < 60.0
            ));
            if (count($this->recentTimestamps) >= $this->maxRpm) {
                $oldest = $this->recentTimestamps[0];
                $waitSec = (int) ceil(60.5 - ($nowTs - $oldest));
                if ($waitSec > 0 && $waitSec <= 65) {
                    sleep($waitSec);
                }
            }
        }

        // 3. Base delay + random jitter
        $sleepMs = $this->delayMs + ($this->jitterMs > 0 ? random_int(0, $this->jitterMs) : 0);
        if ($sleepMs > 0) {
            usleep($sleepMs * 1000);
        }

        $this->requestCount++;
        $this->recentTimestamps[] = microtime(true);
        $this->lastRetryAfter = 0;

        $url = str_starts_with($pathOrUrl, 'http') ? $pathOrUrl : ($this->baseUrl . $pathOrUrl);

        $retryAfterSec = 0;
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => $this->timeoutSec,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_COOKIEJAR => $this->cookieFile,
            CURLOPT_COOKIEFILE => $this->cookieFile,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
            CURLOPT_ENCODING => '',
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$retryAfterSec): int {
                if (stripos($headerLine, 'Retry-After:') === 0) {
                    $val = trim(substr($headerLine, 12));
                    if (ctype_digit($val)) {
                        $retryAfterSec = max(1, min(1800, (int) $val));
                    }
                }
                return strlen($headerLine);
            },
            CURLOPT_HTTPHEADER => array_merge([
                'Accept: text/html,application/json,*/*;q=0.8',
                'Accept-Language: tr-TR,tr;q=0.9,en-US;q=0.8',
                'Referer: ' . $this->baseUrl . '/arac',
            ], $headers),
        ];

        if ($this->proxyUrl !== '') {
            $opts[CURLOPT_PROXY] = $this->proxyUrl;
            if ($this->proxyAuth !== '') {
                $opts[CURLOPT_PROXYUSERPWD] = $this->proxyAuth;
            }
        }

        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = http_build_query($postData);
        }

        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        $this->lastRetryAfter = $retryAfterSec;
        if ($code === 429 || $code === 503) {
            $this->slowDownAdaptive();
        }

        return [
            'code' => $code,
            'body' => is_string($body) ? $body : '',
            'error' => $err,
            'retry_after' => $retryAfterSec,
        ];
    }
}
