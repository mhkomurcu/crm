<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$endpoint = trim((string) ($_GET['endpoint'] ?? ''), '/');
$raw = file_get_contents('php://input') ?: '';
$body = json_decode($raw, true);
if (!is_array($body)) {
    $body = $_POST;
}

if ($endpoint === 'license/verify') {
    $module = trim((string) ($body['module'] ?? $body['theme'] ?? ''));
    $key = strtoupper(trim((string) ($body['license_key'] ?? '')));
    $domain = strtolower(trim((string) ($body['domain'] ?? '')));
    $domainHost = strtolower((string) (parse_url(str_contains($domain, '://') ? $domain : ('http://' . $domain), PHP_URL_HOST) ?: $domain));
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $now = date('Y-m-d H:i:s');

    if ($module === '' || $key === '') {
        echo json_encode(['valid' => false, 'message' => 'Modül ve lisans anahtarı zorunludur.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $lic = crm_fetch(
        'SELECT l.*, t.status AS tenant_status, t.domain AS tenant_domain
         FROM crm_licenses l
         INNER JOIN crm_tenants t ON t.id = l.tenant_id
         WHERE l.license_key = :k AND l.module_slug = :m
         LIMIT 1',
        ['k' => $key, 'm' => $module]
    );

    $valid = false;
    $msg = 'Geçersiz lisans anahtarı veya modül eşleşmiyor.';
    $expiresAt = null;

    if ($lic !== null) {
        $licHost = strtolower((string) (parse_url(str_contains((string) $lic['domain'], '://') ? (string) $lic['domain'] : ('http://' . (string) $lic['domain']), PHP_URL_HOST) ?: (string) $lic['domain']));
        if ($lic['tenant_status'] !== 'active') {
            $msg = 'Müşteri hesabı askıya alınmış veya süresi dolmuş.';
        } elseif ($lic['status'] !== 'active') {
            $msg = 'Lisans durumu aktif değil (' . $lic['status'] . ').';
        } elseif (!empty($lic['expires_at']) && strtotime((string) $lic['expires_at']) < time()) {
            $msg = 'Lisans süresi dolmuş (' . $lic['expires_at'] . ').';
        } elseif ($licHost !== '*' && $licHost !== '' && $domainHost !== '' && $licHost !== $domainHost) {
            $msg = "Lisans başka bir alan adına tanımlı ({$licHost}).";
        } else {
            $valid = true;
            $msg = 'Lisans doğrulandı.';
            $expiresAt = $lic['expires_at'];
            crm_exec('UPDATE crm_licenses SET last_verified_at = :n, verify_count = verify_count + 1 WHERE id = :id', ['n' => $now, 'id' => $lic['id']]);
        }
    }

    crm_exec(
        'INSERT INTO crm_license_logs (license_key, module_slug, domain, ip_address, valid, message, created_at) VALUES (:k, :m, :d, :ip, :v, :msg, :c)',
        ['k' => $key, 'm' => $module, 'd' => $domainHost, 'ip' => $ip, 'v' => $valid ? 1 : 0, 'msg' => $msg, 'c' => $now]
    );

    $respPayload = [
        'valid' => $valid,
        'expires_at' => $expiresAt,
        'message' => $msg,
        'verified_at' => $now,
    ];

    $signingSecret = trim((string) (crm_config()['license_signing_secret'] ?? ''));
    if ($signingSecret !== '') {
        $ts = time();
        $canonical = ($valid ? '1' : '0') . '|' . $module . '|' . $key . '|' . $domainHost . '|' . (string) ($expiresAt ?? '') . '|' . $ts;
        $respPayload['ts'] = $ts;
        $respPayload['signature'] = hash_hmac('sha256', $canonical, $signingSecret);
    }

    echo json_encode($respPayload, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($endpoint === 'updates/latest') {
    $channel = ((string) ($_GET['channel'] ?? 'stable')) === 'beta' ? 'beta' : 'stable';
    $rel = crm_fetch('SELECT version, channel, download_url, changelog, released_at FROM crm_releases WHERE is_active = 1 AND channel = :ch ORDER BY id DESC LIMIT 1', ['ch' => $channel]);
    if ($rel === null) {
        echo json_encode(['ok' => false, 'release' => null], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode([
        'ok' => true,
        'version' => $rel['version'],
        'channel' => $rel['channel'],
        'download_url' => $rel['download_url'],
        'changelog' => $rel['changelog'],
        'released_at' => $rel['released_at'],
        'release' => $rel,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($endpoint === 'support/ticket' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (strlen($raw) > 32768) {
        http_response_code(413);
        echo json_encode(['ok' => false, 'message' => 'İstek boyutu çok büyük.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Simple IP rate limit: max 10 tickets per 10 minutes
    $rlDir = __DIR__ . '/storage/cache/ratelimit';
    if (!is_dir($rlDir)) {
        @mkdir($rlDir, 0755, true);
    }
    $ipKey = hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
    $rlFile = $rlDir . '/ticket_' . $ipKey . '.json';
    $nowTs = time();
    $hits = is_file($rlFile) ? (json_decode((string) @file_get_contents($rlFile), true) ?: []) : [];
    $hits = array_values(array_filter($hits, static fn($t) => is_int($t) && ($nowTs - $t) < 600));
    if (count($hits) >= 10) {
        http_response_code(429);
        echo json_encode(['ok' => false, 'message' => 'Çok fazla destek talebi gönderildi. Lütfen biraz sonra tekrar deneyin.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $hits[] = $nowTs;
    @file_put_contents($rlFile, json_encode($hits), LOCK_EX);

    $domain = strtolower(trim((string) ($body['domain'] ?? '')));
    $subject = trim((string) ($body['subject'] ?? ''));
    $message = trim((string) ($body['message'] ?? ''));
    if ($subject === '' || $message === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'message' => 'Konu ve mesaj zorunludur.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $tenant = $domain !== '' ? crm_fetch('SELECT id FROM crm_tenants WHERE domain = :d LIMIT 1', ['d' => $domain]) : null;
    $now = date('Y-m-d H:i:s');
    crm_exec(
        'INSERT INTO crm_support_tickets (tenant_id, domain, subject, message, priority, status, created_at, updated_at) VALUES (:tid, :d, :s, :m, :p, :st, :c, :u)',
        [
            'tid' => $tenant ? (int) $tenant['id'] : null,
            'd' => $domain,
            's' => mb_substr($subject, 0, 220),
            'm' => $message,
            'p' => in_array((string) ($body['priority'] ?? 'normal'), ['low', 'normal', 'high', 'urgent'], true) ? (string) $body['priority'] : 'normal',
            'st' => 'open',
            'c' => $now,
            'u' => $now,
        ]
    );
    echo json_encode(['ok' => true, 'message' => 'Destek talebiniz WeTicaret CRM\'e iletildi.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Licensed Central Catalog Hub API (/api/catalog/*)
if (str_starts_with($endpoint, 'catalog/')) {
    require_once __DIR__ . '/catalog/CatalogHubService.php';

    $key = strtoupper(trim((string) ($body['license_key'] ?? '')));
    $domain = strtolower(trim((string) ($body['domain'] ?? '')));
    $domainHost = strtolower((string) (parse_url(str_contains($domain, '://') ? $domain : ('http://' . $domain), PHP_URL_HOST) ?: $domain));

    $lic = crm_fetch(
        "SELECT l.*, t.status AS tenant_status, t.domain AS tenant_domain
         FROM crm_licenses l
         INNER JOIN crm_tenants t ON t.id = l.tenant_id
         WHERE l.license_key = :k AND l.module_slug = 'app-parts-transfer' AND l.status = 'active' AND t.status = 'active'
         LIMIT 1",
        ['k' => $key]
    );

    if ($lic === null) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Geçersiz veya aktif olmayan Yedek Parça Aktarım Merkezi lisansı.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $licHost = strtolower((string) (parse_url(str_contains((string) $lic['domain'], '://') ? (string) $lic['domain'] : ('http://' . (string) $lic['domain']), PHP_URL_HOST) ?: (string) $lic['domain']));
    if ($licHost !== '*' && $licHost !== '' && $domainHost !== '' && $licHost !== $domainHost) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => "Lisans başka bir alan adına tanımlı ({$licHost})."], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!empty($lic['expires_at']) && strtotime((string) $lic['expires_at']) < time()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Lisans süresi dolmuş.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $tenantId = (int) $lic['tenant_id'];
    $sub = substr($endpoint, strlen('catalog/'));

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
    $mediaBaseUrl = $scheme . '://' . $host . ($scriptDir === '/' ? '' : $scriptDir);

    if ($sub === 'status') {
        echo json_encode([
            'ok' => true,
            'grants' => CatalogHubService::getTenantGrants($tenantId),
            'requests' => CatalogHubService::getTenantRequests($tenantId),
            'catalog_brands' => CatalogHubService::getCatalogBrandSummary(),
            'filter_options' => CatalogHubService::getApprovedFilterOptions($tenantId),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($sub === 'brand-series') {
        $brand = trim((string) ($body['brand'] ?? ''));
        echo json_encode([
            'ok' => true,
            'series' => $brand !== '' ? CatalogHubService::getSeriesForBrand($brand) : [],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($sub === 'request') {
        echo json_encode(CatalogHubService::createRequest(
            $tenantId,
            $domainHost,
            (string) ($body['brand'] ?? ''),
            (string) ($body['series'] ?? '*'),
            (string) ($body['note'] ?? '')
        ), JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($sub === 'options') {
        echo json_encode([
            'ok' => true,
            'options' => CatalogHubService::getApprovedFilterOptions(
                $tenantId,
                trim((string) ($body['vehicle_brand'] ?? '')),
                trim((string) ($body['vehicle_series'] ?? ''))
            ),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($sub === 'preview') {
        echo json_encode(CatalogHubService::previewForTenant($tenantId, [
            'vehicle_brand' => $body['vehicle_brand'] ?? '',
            'vehicle_series' => $body['vehicle_series'] ?? '',
            'vehicle_year' => $body['vehicle_year'] ?? '',
            'part_brand' => $body['part_brand'] ?? '',
            'category' => $body['category'] ?? '',
        ]), JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($sub === 'pull-vehicles') {
        @set_time_limit(120);
        @ini_set('memory_limit', '512M');
        echo json_encode(CatalogHubService::pullVehiclesBatchForTenant(
            $tenantId,
            [
                'vehicle_brand' => $body['vehicle_brand'] ?? '',
                'vehicle_series' => $body['vehicle_series'] ?? '',
                'vehicle_year' => $body['vehicle_year'] ?? '',
            ],
            max(0, (int) ($body['offset'] ?? 0)),
            max(100, min(5000, (int) ($body['limit'] ?? 2000)))
        ), JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($sub === 'pull') {
        @set_time_limit(120);
        @ini_set('memory_limit', '1024M');
        $metaOnly = !empty($body['meta_only']);
        $maxLimit = $metaOnly ? 250 : 60;
        echo json_encode(CatalogHubService::pullBatchForTenant(
            $tenantId,
            [
                'vehicle_brand' => $body['vehicle_brand'] ?? '',
                'vehicle_series' => $body['vehicle_series'] ?? '',
                'vehicle_year' => $body['vehicle_year'] ?? '',
                'part_brand' => $body['part_brand'] ?? '',
                'category' => $body['category'] ?? '',
            ],
            max(0, (int) ($body['offset'] ?? 0)),
            max(1, min($maxLimit, (int) ($body['limit'] ?? 30))),
            $mediaBaseUrl,
            [
                'meta_only' => $metaOnly,
                'skip_vehicles' => !empty($body['skip_vehicles']),
                'include_fitments' => array_key_exists('include_fitments', $body) ? !empty($body['include_fitments']) : !$metaOnly,
                'include_oems' => array_key_exists('include_oems', $body) ? !empty($body['include_oems']) : !$metaOnly,
                'only_ids' => is_array($body['only_ids'] ?? null) ? $body['only_ids'] : [],
            ]
        ), JSON_UNESCAPED_UNICODE);
        exit;
    }
}

http_response_code(404);
echo json_encode(['ok' => false, 'error' => 'Endpoint not found'], JSON_UNESCAPED_UNICODE);
