<?php

declare(strict_types=1);

require_once __DIR__ . '/CatalogDb.php';

/**
 * Central Catalog settings repository stored in weticaret_catalog.catalog_settings.
 */
class CatalogSettings
{
    private const DEFAULT_ENDPOINT_B64 = 'aHR0cHM6Ly9vdG9wYXJjYXNhbi5jb20=';
    private static ?array $cache = null;

    public static function getAll(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        CatalogDb::pdo();
        $defaults = [
            'delay_ms' => 1100,
            'jitter_ms' => 550,
            'timeout_sec' => 25,
            'max_rpm' => 25,
            'pause_every' => 20,
            'pause_sec' => 10,
            'cooldown_sec' => 60,
            'proxy_url' => '',
            'proxy_auth' => '',
            'webp_enabled' => 1,
            'webp_quality' => 82,
            'max_image_width' => 1200,
            'vat_rate' => 20.0,
        ];

        $rows = CatalogDb::fetchAll('SELECT setting_key, setting_value FROM catalog_settings');
        $raw = [];
        foreach ($rows as $row) {
            $raw[(string) $row['setting_key']] = (string) ($row['setting_value'] ?? '');
        }

        $cfg = $defaults;
        if (isset($raw['delay_ms'])) {
            $cfg['delay_ms'] = max(100, min(5000, (int) $raw['delay_ms']));
        }
        if (isset($raw['jitter_ms'])) {
            $cfg['jitter_ms'] = max(0, min(2000, (int) $raw['jitter_ms']));
        }
        if (isset($raw['timeout_sec'])) {
            $cfg['timeout_sec'] = max(8, min(60, (int) $raw['timeout_sec']));
        }
        if (isset($raw['max_rpm'])) {
            $cfg['max_rpm'] = max(5, min(120, (int) $raw['max_rpm']));
        }
        if (isset($raw['pause_every'])) {
            $cfg['pause_every'] = max(0, min(200, (int) $raw['pause_every']));
        }
        if (isset($raw['pause_sec'])) {
            $cfg['pause_sec'] = max(0, min(120, (int) $raw['pause_sec']));
        }
        if (isset($raw['cooldown_sec'])) {
            $cfg['cooldown_sec'] = max(15, min(600, (int) $raw['cooldown_sec']));
        }
        if (isset($raw['proxy_url'])) {
            $cfg['proxy_url'] = trim($raw['proxy_url']);
        }
        if (isset($raw['proxy_auth'])) {
            $cfg['proxy_auth'] = trim($raw['proxy_auth']);
        }
        if (isset($raw['webp_enabled'])) {
            $cfg['webp_enabled'] = (int) $raw['webp_enabled'] === 1 ? 1 : 0;
        }
        if (isset($raw['webp_quality'])) {
            $cfg['webp_quality'] = max(50, min(95, (int) $raw['webp_quality']));
        }
        if (isset($raw['max_image_width'])) {
            $cfg['max_image_width'] = max(400, min(2400, (int) $raw['max_image_width']));
        }
        if (isset($raw['vat_rate'])) {
            $cfg['vat_rate'] = max(0.0, min(40.0, (float) $raw['vat_rate']));
        }

        self::$cache = $cfg;
        return $cfg;
    }

    public static function getSourceBaseUrl(): string
    {
        CatalogDb::pdo();
        $row = CatalogDb::fetch("SELECT setting_value FROM catalog_settings WHERE setting_key = 'source_endpoint' LIMIT 1");
        if ($row !== null && !empty($row['setting_value'])) {
            $val = trim((string) $row['setting_value']);
            if (preg_match('#^https?://#i', $val)) {
                return rtrim($val, '/');
            }
        }
        return rtrim((string) base64_decode(self::DEFAULT_ENDPOINT_B64), '/');
    }

    public static function save(array $input): void
    {
        CatalogDb::pdo();
        $pairs = [
            'delay_ms' => (string) max(100, min(5000, (int) ($input['delay_ms'] ?? 1100))),
            'jitter_ms' => (string) max(0, min(3000, (int) ($input['jitter_ms'] ?? 550))),
            'timeout_sec' => (string) max(8, min(60, (int) ($input['timeout_sec'] ?? 25))),
            'max_rpm' => (string) max(5, min(120, (int) ($input['max_rpm'] ?? 25))),
            'pause_every' => (string) max(0, min(200, (int) ($input['pause_every'] ?? 20))),
            'pause_sec' => (string) max(0, min(120, (int) ($input['pause_sec'] ?? 10))),
            'cooldown_sec' => (string) max(15, min(600, (int) ($input['cooldown_sec'] ?? 60))),
            'proxy_url' => trim((string) ($input['proxy_url'] ?? '')),
            'proxy_auth' => trim((string) ($input['proxy_auth'] ?? '')),
            'webp_enabled' => !empty($input['webp_enabled']) ? '1' : '0',
            'webp_quality' => (string) max(50, min(95, (int) ($input['webp_quality'] ?? 82))),
            'max_image_width' => (string) max(400, min(2400, (int) ($input['max_image_width'] ?? 1200))),
            'vat_rate' => (string) max(0.0, min(40.0, (float) ($input['vat_rate'] ?? 20))),
        ];

        $customEndpoint = trim((string) ($input['source_endpoint'] ?? ''));
        if ($customEndpoint !== '' && preg_match('#^https?://#i', $customEndpoint)) {
            $pairs['source_endpoint'] = rtrim($customEndpoint, '/');
        }

        $now = date('Y-m-d H:i:s');
        foreach ($pairs as $k => $v) {
            CatalogDb::upsert(
                'catalog_settings',
                ['setting_key' => $k, 'setting_value' => $v, 'updated_at' => $now],
                ['setting_key'],
                ['setting_value', 'updated_at']
            );
        }

        self::$cache = null;
    }

    public static function cacheDir(): string
    {
        $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'catalog';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }
}
