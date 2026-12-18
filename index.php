<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';

header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: geolocation=(), microphone=(), camera=()');

crm_start_session();

$dbError = null;
try {
    crm_seed_defaults();
} catch (Throwable $e) {
    $dbError = $e->getMessage();
}

$scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
$baseUrl = $scriptDir === '/' ? '' : $scriptDir;

function crm_url(string $query = ''): string
{
    global $baseUrl;
    return $baseUrl . '/' . ($query !== '' ? '?' . $query : '');
}

function crm_redirect(string $query = ''): never
{
    header('Location: ' . crm_url($query));
    exit;
}

function crm_current_admin(): ?array
{
    if (empty($_SESSION['crm_admin_id'])) {
        return null;
    }
    static $admin = false;
    if ($admin === false) {
        $admin = crm_fetch('SELECT id, full_name, email, role FROM crm_admins WHERE id = :id AND is_active = 1 LIMIT 1', ['id' => (int) $_SESSION['crm_admin_id']]);
    }
    return $admin;
}

function crm_money(float|string $amount, string $currency = 'TRY'): string
{
    $sym = $currency === 'USD' ? '$' : ($currency === 'EUR' ? '€' : '₺');
    return number_format((float) $amount, 2, ',', '.') . ' ' . $sym;
}

$admin = $dbError === null ? crm_current_admin() : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $dbError === null) {
    if (!crm_csrf_verify($_POST['_csrf'] ?? null)) {
        crm_flash('error', 'Güvenlik doğrulaması (CSRF) başarısız. Lütfen tekrar deneyin.');
        crm_redirect($_SERVER['QUERY_STRING'] ?? '');
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'logout') {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
        crm_redirect();
    }

    if ($action === 'login') {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $pass = (string) ($_POST['password'] ?? '');

        // Brute-force protection (max 5 failed attempts per 10 minutes per IP+email)
        $rlDir = __DIR__ . '/storage/cache/ratelimit';
        if (!is_dir($rlDir)) {
            @mkdir($rlDir, 0755, true);
        }
        $rlFile = $rlDir . '/login_' . hash('sha256', ((string) ($_SERVER['REMOTE_ADDR'] ?? '')) . '|' . $email) . '.json';
        $nowTs = time();
        $fails = is_file($rlFile) ? (json_decode((string) @file_get_contents($rlFile), true) ?: []) : [];
        $fails = array_values(array_filter($fails, static fn($t) => is_int($t) && ($nowTs - $t) < 600));
        if (count($fails) >= 5) {
            crm_flash('error', 'Çok fazla başarısız giriş denemesi. Lütfen 10 dakika sonra tekrar deneyin.');
            crm_redirect();
        }

        $row = crm_fetch('SELECT * FROM crm_admins WHERE email = :e AND is_active = 1 LIMIT 1', ['e' => $email]);
        if ($row && password_verify($pass, (string) $row['password_hash'])) {
            @unlink($rlFile);
            if (password_needs_rehash((string) $row['password_hash'], PASSWORD_DEFAULT)) {
                crm_exec('UPDATE crm_admins SET password_hash = :h WHERE id = :id', ['h' => password_hash($pass, PASSWORD_DEFAULT), 'id' => (int) $row['id']]);
            }
            session_regenerate_id(true);
            $_SESSION['crm_admin_id'] = (int) $row['id'];
            crm_exec('UPDATE crm_admins SET last_login_at = :n WHERE id = :id', ['n' => date('Y-m-d H:i:s'), 'id' => (int) $row['id']]);
            crm_flash('success', 'Hoş geldiniz, ' . $row['full_name'] . '.');
            crm_redirect('page=dashboard');
        }
        $fails[] = $nowTs;
        @file_put_contents($rlFile, json_encode($fails), LOCK_EX);
        crm_flash('error', 'E-posta veya şifre hatalı.');
        crm_redirect();
    }

    if ($admin === null) {
        crm_flash('error', 'Oturum süresi doldu.');
        crm_redirect();
    }

    $now = date('Y-m-d H:i:s');

    try {
        if ($action === 'save_tenant') {
            $id = (int) ($_POST['id'] ?? 0);
            $company = trim((string) ($_POST['company_name'] ?? ''));
            $contact = trim((string) ($_POST['contact_name'] ?? ''));
            $email = trim((string) ($_POST['email'] ?? ''));
            $phone = trim((string) ($_POST['phone'] ?? ''));
            $domain = strtolower(trim((string) ($_POST['domain'] ?? '')));
            $domain = preg_replace('#^https?://#', '', $domain);
            $domain = rtrim(explode('/', $domain)[0], '/');
            $serverIp = trim((string) ($_POST['server_ip'] ?? ''));
            $plan = in_array($_POST['plan_code'] ?? '', ['starter', 'pro', 'enterprise'], true) ? (string) $_POST['plan_code'] : 'pro';
            $version = trim((string) ($_POST['installed_version'] ?? '2.0.0')) ?: '2.0.0';
            $annualFee = (float) ($_POST['annual_fee'] ?? 0);
            $renewalDate = trim((string) ($_POST['renewal_date'] ?? '')) ?: null;
            $notes = trim((string) ($_POST['notes'] ?? ''));

            if ($company === '' || $domain === '') {
                crm_flash('error', 'Firma adı ve domain zorunludur.');
                crm_redirect('page=tenants');
            }

            if ($id > 0) {
                crm_exec(
                    'UPDATE crm_tenants SET company_name=:cn, contact_name=:ct, email=:em, phone=:ph, domain=:dm, server_ip=:ip, plan_code=:pl, installed_version=:vr, annual_fee=:af, renewal_date=:rd, notes=:nt, updated_at=:up WHERE id=:id',
                    ['cn' => $company, 'ct' => $contact, 'em' => $email, 'ph' => $phone ?: null, 'dm' => $domain, 'ip' => $serverIp ?: null, 'pl' => $plan, 'vr' => $version, 'af' => $annualFee, 'rd' => $renewalDate, 'nt' => $notes ?: null, 'up' => $now, 'id' => $id]
                );
                crm_flash('success', 'Müşteri kurulumu güncellendi.');
            } else {
                crm_exec(
                    'INSERT INTO crm_tenants (company_name, contact_name, email, phone, domain, server_ip, plan_code, installed_version, status, annual_fee, renewal_date, notes, created_at, updated_at) VALUES (:cn, :ct, :em, :ph, :dm, :ip, :pl, :vr, "active", :af, :rd, :nt, :cr, :up)',
                    ['cn' => $company, 'ct' => $contact, 'em' => $email, 'ph' => $phone ?: null, 'dm' => $domain, 'ip' => $serverIp ?: null, 'pl' => $plan, 'vr' => $version, 'af' => $annualFee, 'rd' => $renewalDate, 'nt' => $notes ?: null, 'cr' => $now, 'up' => $now]
                );
                crm_flash('success', 'Yeni müşteri kurulumu eklendi.');
            }
            crm_redirect('page=tenants');
        }

        if ($action === 'toggle_tenant_status') {
            $id = (int) ($_POST['id'] ?? 0);
            $newStatus = in_array($_POST['status'] ?? '', ['active', 'suspended', 'expired'], true) ? (string) $_POST['status'] : 'active';
            crm_exec('UPDATE crm_tenants SET status = :s, updated_at = :u WHERE id = :id', ['s' => $newStatus, 'u' => $now, 'id' => $id]);
            crm_flash('success', 'Müşteri durumu güncellendi.');
            crm_redirect('page=tenants');
        }

        if ($action === 'issue_license') {
            $tenantId = (int) ($_POST['tenant_id'] ?? 0);
            $moduleSlug = trim((string) ($_POST['module_slug'] ?? ''));
            $duration = (string) ($_POST['duration'] ?? '1y');
            $tenant = crm_fetch('SELECT * FROM crm_tenants WHERE id = :id LIMIT 1', ['id' => $tenantId]);
            if (!$tenant || $moduleSlug === '') {
                crm_flash('error', 'Geçerli müşteri ve modül seçin.');
                crm_redirect('page=licenses');
            }

            $expiresAt = null;
            if ($duration === '1m') {
                $expiresAt = date('Y-m-d H:i:s', strtotime('+1 month'));
            } elseif ($duration === '1y') {
                $expiresAt = date('Y-m-d H:i:s', strtotime('+1 year'));
            } elseif ($duration === '2y') {
                $expiresAt = date('Y-m-d H:i:s', strtotime('+2 years'));
            }

            $slugs = $moduleSlug === 'ALL'
                ? array_column(crm_fetch_all('SELECT slug FROM crm_apps WHERE is_active = 1'), 'slug')
                : [$moduleSlug];

            $created = 0;
            foreach ($slugs as $sl) {
                $existing = crm_fetch('SELECT id FROM crm_licenses WHERE tenant_id = :t AND module_slug = :m AND status = "active" LIMIT 1', ['t' => $tenantId, 'm' => $sl]);
                if ($existing) {
                    crm_exec('UPDATE crm_licenses SET expires_at = :ex, domain = :dm, updated_at = :up WHERE id = :id', ['ex' => $expiresAt, 'dm' => $tenant['domain'], 'up' => $now, 'id' => (int) $existing['id']]);
                } else {
                    crm_exec(
                        'INSERT INTO crm_licenses (tenant_id, module_slug, license_key, domain, status, starts_at, expires_at, created_at, updated_at) VALUES (:t, :m, :k, :d, "active", :st, :ex, :cr, :up)',
                        ['t' => $tenantId, 'm' => $sl, 'k' => crm_generate_key(), 'd' => $tenant['domain'], 'st' => $now, 'ex' => $expiresAt, 'cr' => $now, 'up' => $now]
                    );
                }
                $created++;
            }
            crm_flash('success', $created . ' lisans kaydı oluşturuldu / güncellendi.');
            crm_redirect('page=licenses&tenant_id=' . $tenantId);
        }

        if ($action === 'update_license_status') {
            $id = (int) ($_POST['id'] ?? 0);
            $op = (string) ($_POST['op'] ?? '');
            if ($op === 'extend_1y') {
                $lic = crm_fetch('SELECT expires_at FROM crm_licenses WHERE id = :id LIMIT 1', ['id' => $id]);
                $base = ($lic && !empty($lic['expires_at']) && strtotime((string) $lic['expires_at']) > time()) ? strtotime((string) $lic['expires_at']) : time();
                $newExp = date('Y-m-d H:i:s', strtotime('+1 year', $base));
                crm_exec('UPDATE crm_licenses SET status = "active", expires_at = :ex, updated_at = :up WHERE id = :id', ['ex' => $newExp, 'up' => $now, 'id' => $id]);
                crm_flash('success', 'Lisans süresi 1 yıl uzatıldı.');
            } elseif (in_array($op, ['active', 'suspended', 'revoked'], true)) {
                crm_exec('UPDATE crm_licenses SET status = :s, updated_at = :up WHERE id = :id', ['s' => $op, 'up' => $now, 'id' => $id]);
                crm_flash('success', 'Lisans durumu güncellendi.');
            }
            crm_redirect('page=licenses');
        }

        if ($action === 'update_app_price') {
            $id = (int) ($_POST['id'] ?? 0);
            $monthly = (float) ($_POST['price_monthly'] ?? 0);
            $yearly = (float) ($_POST['price_yearly'] ?? 0);
            $isActive = isset($_POST['is_active']) ? 1 : 0;
            crm_exec(
                'UPDATE crm_apps SET price_monthly = :m, price_yearly = :y, is_active = :a, updated_at = :u WHERE id = :id',
                ['m' => $monthly, 'y' => $yearly, 'a' => $isActive, 'u' => $now, 'id' => $id]
            );
            crm_flash('success', 'Uygulama fiyat/durum bilgisi güncellendi.');
            crm_redirect('page=apps');
        }

        if ($action === 'create_invoice') {
            $tenantId = (int) ($_POST['tenant_id'] ?? 0);
            $desc = trim((string) ($_POST['description'] ?? ''));
            $amount = (float) ($_POST['amount'] ?? 0);
            $currency = in_array($_POST['currency'] ?? '', ['TRY', 'USD', 'EUR'], true) ? (string) $_POST['currency'] : 'TRY';
            $dueDate = trim((string) ($_POST['due_date'] ?? date('Y-m-d', strtotime('+14 days'))));
            if ($tenantId <= 0 || $desc === '' || $amount <= 0) {
                crm_flash('error', 'Müşteri, açıklama ve tutar alanları zorunludur.');
                crm_redirect('page=billing');
            }
            $invNo = 'WT-' . date('Ym') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
            crm_exec(
                'INSERT INTO crm_invoices (tenant_id, invoice_no, description, amount, currency, due_date, status, created_at) VALUES (:t, :no, :d, :a, :c, :du, "unpaid", :cr)',
                ['t' => $tenantId, 'no' => $invNo, 'd' => $desc, 'a' => $amount, 'c' => $currency, 'du' => $dueDate, 'cr' => $now]
            );
            crm_flash('success', $invNo . ' numaralı fatura oluşturuldu.');
            crm_redirect('page=billing');
        }

        if ($action === 'mark_invoice_paid') {
            $id = (int) ($_POST['id'] ?? 0);
            $status = in_array($_POST['status'] ?? '', ['paid', 'unpaid', 'cancelled'], true) ? (string) $_POST['status'] : 'paid';
            $paidAt = $status === 'paid' ? $now : null;
            crm_exec('UPDATE crm_invoices SET status = :s, paid_at = :p WHERE id = :id', ['s' => $status, 'p' => $paidAt, 'id' => $id]);
            crm_flash('success', 'Fatura durumu güncellendi.');
            crm_redirect('page=billing');
        }

        if ($action === 'create_release') {
            $version = trim((string) ($_POST['version'] ?? ''));
            $channel = in_array($_POST['channel'] ?? '', ['stable', 'beta'], true) ? (string) $_POST['channel'] : 'stable';
            $downloadUrl = trim((string) ($_POST['download_url'] ?? ''));
            $changelog = trim((string) ($_POST['changelog'] ?? ''));
            if ($version === '' || $downloadUrl === '') {
                crm_flash('error', 'Sürüm numarası ve indirme URL zorunludur.');
                crm_redirect('page=releases');
            }
            crm_exec(
                'INSERT INTO crm_releases (version, channel, download_url, changelog, is_active, released_at) VALUES (:v, :ch, :du, :cl, 1, :ra)',
                ['v' => $version, 'ch' => $channel, 'du' => $downloadUrl, 'cl' => $changelog ?: null, 'ra' => $now]
            );
            crm_flash('success', 'v' . $version . ' sürümü yayınlandı.');
            crm_redirect('page=releases');
        }

        if ($action === 'reply_ticket') {
            $id = (int) ($_POST['id'] ?? 0);
            $reply = trim((string) ($_POST['admin_reply'] ?? ''));
            $status = in_array($_POST['status'] ?? '', ['open', 'answered', 'closed'], true) ? (string) $_POST['status'] : 'answered';
            crm_exec(
                'UPDATE crm_support_tickets SET admin_reply = :r, status = :s, updated_at = :u WHERE id = :id',
                ['r' => $reply ?: null, 's' => $status, 'u' => $now, 'id' => $id]
            );
            crm_flash('success', 'Destek talebi güncellendi.');
            crm_redirect('page=tickets');
        }

        if ($action === 'change_password') {
            $current = (string) ($_POST['current_password'] ?? '');
            $newPass = (string) ($_POST['new_password'] ?? '');
            $confirm = (string) ($_POST['confirm_password'] ?? '');
            $me = crm_fetch('SELECT id, password_hash FROM crm_admins WHERE id = :id LIMIT 1', ['id' => (int) $admin['id']]);
            if (!$me || !password_verify($current, (string) $me['password_hash'])) {
                crm_flash('error', 'Mevcut şifre hatalı.');
                crm_redirect('page=admins');
            }
            if (strlen($newPass) < 8) {
                crm_flash('error', 'Yeni şifre en az 8 karakter olmalıdır.');
                crm_redirect('page=admins');
            }
            if ($newPass !== $confirm) {
                crm_flash('error', 'Yeni şifre ve tekrar şifresi eşleşmiyor.');
                crm_redirect('page=admins');
            }
            crm_exec('UPDATE crm_admins SET password_hash = :p WHERE id = :id', ['p' => password_hash($newPass, PASSWORD_DEFAULT), 'id' => (int) $admin['id']]);
            crm_flash('success', 'Şifreniz başarıyla güncellendi.');
            crm_redirect('page=admins');
        }

        if ($action === 'create_admin') {
            $fullName = trim((string) ($_POST['full_name'] ?? ''));
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $pass = (string) ($_POST['password'] ?? '');
            $role = in_array($_POST['role'] ?? '', ['super_admin', 'support', 'billing'], true) ? (string) $_POST['role'] : 'support';
            if ($fullName === '' || $email === '' || strlen($pass) < 8) {
                crm_flash('error', 'Ad soyad, e-posta ve en az 8 karakterli şifre zorunludur.');
                crm_redirect('page=admins');
            }
            crm_exec(
                'INSERT INTO crm_admins (full_name, email, password_hash, role, is_active, created_at) VALUES (:n, :e, :p, :r, 1, :c)',
                ['n' => $fullName, 'e' => $email, 'p' => password_hash($pass, PASSWORD_DEFAULT), 'r' => $role, 'c' => $now]
            );
            crm_flash('success', 'Yeni CRM yöneticisi eklendi.');
            crm_redirect('page=admins');
        }

        if ($action === 'toggle_admin_status') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id === (int) $admin['id']) {
                crm_flash('error', 'Kendi hesabınızı pasife alamazsınız.');
                crm_redirect('page=admins');
            }
            $isActive = (int) ($_POST['is_active'] ?? 0) === 1 ? 1 : 0;
            crm_exec('UPDATE crm_admins SET is_active = :a WHERE id = :id', ['a' => $isActive, 'id' => $id]);
            crm_flash('success', 'Yönetici durumu güncellendi.');
            crm_redirect('page=admins');
        }

        if ($action === 'catalog_approve_request') {
            require_once __DIR__ . '/catalog/CatalogHubService.php';
            $id = (int) ($_POST['id'] ?? 0);
            CatalogHubService::approveRequest($id, 'CRM üzerinden onaylandı');
            crm_flash('success', 'Müşteri marka/model talebi onaylandı ve erişim yetkisi tanımlandı.');
            crm_redirect('page=catalog_hub');
        }

        if ($action === 'catalog_reject_request') {
            require_once __DIR__ . '/catalog/CatalogHubService.php';
            $id = (int) ($_POST['id'] ?? 0);
            CatalogHubService::rejectRequest($id, 'Talep reddedildi');
            crm_flash('success', 'Talep reddedildi.');
            crm_redirect('page=catalog_hub');
        }

        if ($action === 'catalog_grant') {
            require_once __DIR__ . '/catalog/CatalogHubService.php';
            CatalogHubService::grantAccess(
                (int) ($_POST['tenant_id'] ?? 0),
                trim((string) ($_POST['brand'] ?? '')),
                trim((string) ($_POST['series'] ?? '*'))
            );
            crm_flash('success', 'Müşteri katalog erişim yetkisi tanımlandı.');
            crm_redirect('page=catalog_hub');
        }

        if ($action === 'catalog_revoke') {
            require_once __DIR__ . '/catalog/CatalogHubService.php';
            CatalogHubService::revokeGrant((int) ($_POST['id'] ?? 0));
            crm_flash('success', 'Katalog erişim yetkisi kaldırıldı.');
            crm_redirect('page=catalog_hub');
        }

        if ($action === 'catalog_sync_local_vehicles') {
            require_once __DIR__ . '/catalog/CatalogHubService.php';
            $synced = CatalogHubService::syncVehiclesFromStoreDb('yeni');
            crm_flash('success', "Yerel araç ağacı merkezi kataloğa eşitlendi (+{$synced} yeni araç).");
            crm_redirect('page=catalog_hub');
        }

        if ($action === 'catalog_enqueue_sample') {
            @set_time_limit(60);
            require_once __DIR__ . '/catalog/CatalogProducerService.php';
            require_once __DIR__ . '/catalog/CatalogConsumerService.php';
            $brand = trim((string) ($_POST['brand'] ?? ''));
            $series = trim((string) ($_POST['series'] ?? ''));
            $maxNew = max(5, min(200, (int) ($_POST['max_urls'] ?? 40)));
            if ($brand === '') {
                crm_flash('error', 'Kuyruk taraması için marka seçimi zorunludur.');
                crm_redirect('page=catalog_hub');
            }
            $producer = new CatalogProducerService();
            $res = $producer->scanBatchByBrandSeries($brand, $series, 0, $maxNew, 0, !empty($_POST['rescan']), 25);
            if (empty($res['ok'])) {
                crm_flash('error', (string) ($res['error'] ?? 'Kuyruk taraması başarısız.'));
            } else {
                $nq = (int) ($res['new_queued'] ?? 0);
                $sc = (int) ($res['scanned_this_call'] ?? 0);
                CatalogConsumerService::recordRun('enqueue', !empty($res['blocked']) ? 'blocked' : 'completed', $sc, $nq, !empty($res['blocked']) ? 1 : 0, "Panel tarama ({$brand}/{$series}): +{$nq} ürün kuyruğa eklendi.");
                crm_flash('success', "{$brand}" . ($series !== '' ? " / {$series}" : '') . " tarandı ({$sc} kategori): +{$nq} yeni ürün kuyruğa eklendi.");
            }
            crm_redirect('page=catalog_hub');
        }

        if ($action === 'catalog_consume_sample') {
            @set_time_limit(90);
            require_once __DIR__ . '/catalog/CatalogConsumerService.php';
            $batch = max(1, min(15, (int) ($_POST['batch'] ?? 5)));
            $consumer = new CatalogConsumerService('crm_panel');
            $res = $consumer->processBatch($batch);
            $ok = (int) ($res['succeeded'] ?? 0);
            $err = (int) ($res['errors'] ?? 0);
            CatalogConsumerService::recordRun('consume', !empty($res['blocked']) ? 'blocked' : 'completed', (int) ($res['processed'] ?? 0), $ok, $err, "Panel işleme: {$ok} ürün havuza eklendi, {$err} hata.");
            if (!empty($res['blocked'])) {
                crm_flash('error', "Erişim kısıtlaması (403/429) algılandı. İşlenen: {$ok} başarılı, {$err} hata.");
            } else {
                crm_flash('success', "Kuyruk işlendi: {$ok} ürün merkezi havuza eklendi ({$err} hata).");
            }
            crm_redirect('page=catalog_hub');
        }

        if ($action === 'catalog_retry_errors') {
            require_once __DIR__ . '/catalog/CatalogConsumerService.php';
            $cnt = CatalogConsumerService::retryErrors();
            crm_flash('success', "{$cnt} hatalı kuyruk kaydı yeniden beklemeye alındı.");
            crm_redirect('page=catalog_hub');
        }

        if ($action === 'catalog_release_locks') {
            require_once __DIR__ . '/catalog/CatalogConsumerService.php';
            $cnt = CatalogConsumerService::releaseStaleLocks(0);
            crm_flash('success', "{$cnt} takılı kilit serbest bırakıldı.");
            crm_redirect('page=catalog_hub');
        }

        if ($action === 'catalog_save_settings') {
            require_once __DIR__ . '/catalog/CatalogSettings.php';
            CatalogSettings::save($_POST);
            crm_flash('success', 'Merkezi katalog motor ayarları kaydedildi.');
            crm_redirect('page=catalog_hub');
        }

        if ($action === 'catalog_save_product') {
            require_once __DIR__ . '/catalog/CatalogDb.php';
            require_once __DIR__ . '/catalog/CatalogSeoService.php';
            $pid = (int) ($_POST['id'] ?? 0);
            if ($pid <= 0) {
                crm_flash('error', 'Geçersiz ürün ID.');
                crm_redirect('page=catalog_hub');
            }
            $title = trim((string) ($_POST['normalized_title'] ?? ''));
            $slug = trim((string) ($_POST['slug'] ?? ''));
            if ($slug === '' && $title !== '') {
                $slug = CatalogSeoService::slugify($title, 175);
            }
            $weightRaw = trim((string) ($_POST['weight_kg'] ?? ''));
            CatalogDb::update('catalog_products', [
                'normalized_title' => mb_substr($title, 0, 255, 'UTF-8'),
                'brand_name' => mb_substr(trim((string) ($_POST['brand_name'] ?? '')), 0, 120, 'UTF-8'),
                'source_sku' => mb_substr(trim((string) ($_POST['source_sku'] ?? '')), 0, 120, 'UTF-8'),
                'main_category' => mb_substr(trim((string) ($_POST['main_category'] ?? '')), 0, 160, 'UTF-8'),
                'sub_category' => mb_substr(trim((string) ($_POST['sub_category'] ?? '')), 0, 160, 'UTF-8'),
                'slug' => mb_substr($slug, 0, 191, 'UTF-8'),
                'equivalence_group' => mb_substr(trim((string) ($_POST['equivalence_group'] ?? '')), 0, 120, 'UTF-8'),
                'source_price_net' => (float) ($_POST['source_price_net'] ?? 0),
                'source_price_gross' => (float) ($_POST['source_price_gross'] ?? 0),
                'vat_rate' => (float) ($_POST['vat_rate'] ?? 20),
                'source_in_stock' => (int) ($_POST['source_in_stock'] ?? 0) === 1 ? 1 : 0,
                'desi' => max(0.1, (float) ($_POST['desi'] ?? 2.0)),
                'weight_kg' => $weightRaw !== '' ? (float) $weightRaw : null,
                'meta_title' => mb_substr(trim((string) ($_POST['meta_title'] ?? '')), 0, 190, 'UTF-8'),
                'meta_description' => mb_substr(trim((string) ($_POST['meta_description'] ?? '')), 0, 320, 'UTF-8'),
                'short_description' => trim((string) ($_POST['short_description'] ?? '')),
                'tags' => trim((string) ($_POST['tags'] ?? '')),
                'description_html' => (string) ($_POST['description_html'] ?? ''),
                'updated_at' => $now,
            ], 'id = :id', ['id' => $pid]);
            crm_flash('success', "Merkezi ürün #{$pid} güncellendi.");
            crm_redirect('page=catalog_product&id=' . $pid);
        }

        if ($action === 'catalog_add_oem') {
            require_once __DIR__ . '/catalog/CatalogDb.php';
            require_once __DIR__ . '/catalog/CatalogSeoService.php';
            $pid = (int) ($_POST['product_id'] ?? 0);
            $code = trim((string) ($_POST['oem_code'] ?? ''));
            $norm = CatalogSeoService::cleanCode($code);
            $type = in_array($_POST['code_type'] ?? '', ['oem', 'manufacturer', 'cross'], true) ? (string) $_POST['code_type'] : 'oem';
            $brand = trim((string) ($_POST['oem_brand'] ?? ''));
            if ($pid > 0 && $norm !== '') {
                CatalogDb::insertIgnore(
                    'catalog_product_oems',
                    [
                        'catalog_product_id' => $pid,
                        'oem_code' => mb_substr($code, 0, 120),
                        'normalized_oem' => mb_substr($norm, 0, 120),
                        'code_type' => $type,
                        'oem_brand' => mb_substr($brand, 0, 100),
                    ],
                    ['catalog_product_id', 'normalized_oem', 'code_type']
                );
                crm_flash('success', "OEM kodu ({$code}) eklendi.");
            }
            crm_redirect('page=catalog_product&id=' . $pid);
        }

        if ($action === 'catalog_delete_oem') {
            require_once __DIR__ . '/catalog/CatalogDb.php';
            $pid = (int) ($_POST['product_id'] ?? 0);
            $oemId = (int) ($_POST['oem_id'] ?? 0);
            if ($oemId > 0) {
                CatalogDb::delete('catalog_product_oems', 'id = :id AND catalog_product_id = :p', ['id' => $oemId, 'p' => $pid]);
                crm_flash('success', 'OEM kodu silindi.');
            }
            crm_redirect('page=catalog_product&id=' . $pid);
        }

        if ($action === 'catalog_delete_fitment') {
            require_once __DIR__ . '/catalog/CatalogDb.php';
            $pid = (int) ($_POST['product_id'] ?? 0);
            $fitId = (int) ($_POST['fit_id'] ?? 0);
            if ($fitId > 0) {
                if (CatalogDb::isPgSql()) {
                    CatalogDb::exec(
                        'UPDATE catalog_product_fitment_vectors SET vehicle_ids = array_remove(vehicle_ids, :vid::int), updated_at = NOW() WHERE catalog_product_id = :p',
                        ['vid' => $fitId, 'p' => $pid]
                    );
                } else {
                    CatalogDb::delete('catalog_product_fitments', 'id = :id AND catalog_product_id = :p', ['id' => $fitId, 'p' => $pid]);
                }
                crm_flash('success', 'Araç uyumluluk bağlantısı kaldırıldı.');
            }
            crm_redirect('page=catalog_product&id=' . $pid);
        }
    } catch (Throwable $e) {
        crm_flash('error', 'İşlem hatası: ' . $e->getMessage());
        crm_redirect($_SERVER['QUERY_STRING'] ?? 'page=dashboard');
    }
}

$page = (string) ($_GET['page'] ?? 'dashboard');
$allowedPages = ['dashboard', 'tenants', 'licenses', 'apps', 'catalog_hub', 'catalog_vehicles', 'catalog_product', 'billing', 'releases', 'tickets', 'admins'];
if (!in_array($page, $allowedPages, true)) {
    $page = 'dashboard';
}

$flashSuccess = crm_flash('success');
$flashError = crm_flash('error');
$csrf = crm_csrf_token();

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$apiLicenseUrl = $scheme . '://' . $host . $baseUrl . '/api/license/verify';
$apiUpdatesUrl = $scheme . '://' . $host . $baseUrl . '/api/updates/latest';
$apiTicketUrl = $scheme . '://' . $host . $baseUrl . '/api/support/ticket';
?>
<!DOCTYPE html>
<html lang="tr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>WeTicaret CRM — Merkezi Kontrol Paneli</title>
    <style>
        :root {
            --bg: #f1f5f9;
            --card: #ffffff;
            --sidebar: #0f172a;
            --sidebar-hover: #1e293b;
            --primary: #2563eb;
            --primary-dark: #1d4ed8;
            --text: #0f172a;
            --muted: #64748b;
            --border: #e2e8f0;
            --success: #059669;
            --warning: #d97706;
            --danger: #dc2626;
        }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: var(--bg); color: var(--text); font-size: 14px; }
        a { color: var(--primary); text-decoration: none; }
        .layout { display: flex; min-height: 100vh; }
        .sidebar { width: 250px; background: var(--sidebar); color: #e2e8f0; display: flex; flex-direction: column; flex-shrink: 0; }
        .brand { padding: 20px 18px; border-bottom: 1px solid rgba(255,255,255,.08); }
        .brand h1 { margin: 0; font-size: 18px; color: #fff; letter-spacing: -.3px; }
        .brand small { color: #94a3b8; font-size: 11px; display: block; margin-top: 3px; }
        .nav { padding: 12px 10px; flex: 1; }
        .nav a { display: flex; align-items: center; gap: 10px; padding: 10px 12px; color: #cbd5e1; border-radius: 8px; margin-bottom: 4px; font-weight: 500; transition: .15s; }
        .nav a:hover { background: var(--sidebar-hover); color: #fff; }
        .nav a.active { background: var(--primary); color: #fff; }
        .nav svg { width: 18px; height: 18px; flex-shrink: 0; }
        .sidebar-foot { padding: 14px 16px; border-top: 1px solid rgba(255,255,255,.08); font-size: 12px; color: #94a3b8; }
        .sidebar-foot a { color: #fca5a5; font-weight: 600; }
        .main { flex: 1; padding: 24px 28px; min-width: 0; }
        .topbar { display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; flex-wrap: wrap; gap: 12px; }
        .topbar h2 { margin: 0; font-size: 22px; }
        .card { background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 18px 20px; margin-bottom: 18px; box-shadow: 0 1px 2px rgba(15,23,42,.04); }
        .card h3 { margin: 0 0 14px; font-size: 16px; }
        .grid-4 { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 14px; margin-bottom: 18px; }
        .grid-2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(360px, 1fr)); gap: 18px; }
        .kpi { background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 16px 18px; }
        .kpi .label { color: var(--muted); font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: .4px; }
        .kpi .val { font-size: 24px; font-weight: 700; margin-top: 6px; }
        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        th, td { padding: 10px 12px; text-align: left; border-bottom: 1px solid var(--border); vertical-align: middle; }
        th { background: #f8fafc; color: var(--muted); font-weight: 600; font-size: 12px; text-transform: uppercase; }
        .badge { display: inline-block; padding: 3px 8px; border-radius: 999px; font-size: 11px; font-weight: 600; }
        .b-green { background: #dcfce7; color: #166534; }
        .b-red { background: #fee2e2; color: #991b1b; }
        .b-yellow { background: #fef3c7; color: #92400e; }
        .b-blue { background: #dbeafe; color: #1e40af; }
        .b-gray { background: #e2e8f0; color: #334155; }
        .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 12px; }
        label { display: block; font-size: 12px; font-weight: 600; color: #334155; margin-bottom: 4px; }
        input[type=text], input[type=email], input[type=password], input[type=number], input[type=date], input[type=url], select, textarea {
            width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 13px; font-family: inherit; background: #fff;
        }
        textarea { min-height: 70px; resize: vertical; }
        .btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border-radius: 8px; border: none; background: var(--primary); color: #fff; font-weight: 600; font-size: 13px; cursor: pointer; }
        .btn:hover { background: var(--primary-dark); }
        .btn-sm { padding: 5px 9px; font-size: 12px; }
        .btn-outline { background: #fff; color: #334155; border: 1px solid #cbd5e1; }
        .btn-outline:hover { background: #f8fafc; }
        .btn-success { background: var(--success); }
        .btn-danger { background: var(--danger); }
        .alert { padding: 12px 16px; border-radius: 10px; margin-bottom: 16px; font-weight: 500; }
        .alert-success { background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; }
        .alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
        .code { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; background: #0f172a; color: #e2e8f0; padding: 10px 12px; border-radius: 8px; overflow-x: auto; white-space: pre; }
        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; }
        .login-wrap { min-height: 100vh; display: flex; align-items: center; justify-content: center; background: linear-gradient(135deg, #0f172a 0%, #1e3a8a 100%); padding: 20px; }
        .login-box { width: 100%; max-width: 390px; background: #fff; border-radius: 14px; padding: 28px; box-shadow: 0 20px 50px rgba(0,0,0,.25); }
        .login-box h1 { margin: 0 0 6px; font-size: 22px; }
        .login-box p { margin: 0 0 18px; color: var(--muted); font-size: 13px; }
        .inline-form { display: inline-flex; gap: 6px; align-items: center; }
    </style>
</head>
<body>
<?php if ($dbError !== null): ?>
    <div class="login-wrap">
        <div class="login-box">
            <h1>Veritabanı Hazır Değil</h1>
            <p>CRM tabloları henüz oluşturulmamış veya veritabanı bağlantısı kurulamadı.</p>
            <div class="alert alert-error"><?= crm_e($dbError) ?></div>
            <p class="mono">schema.sql dosyasını <strong>crm</strong> veritabanına aktarın.</p>
        </div>
    </div>
<?php elseif ($admin === null): ?>
    <div class="login-wrap">
        <div class="login-box">
            <h1>WeTicaret CRM</h1>
            <p>Merkezi Lisans, Müşteri & Sürüm Yönetim Paneli</p>
            <?php if ($flashError): ?><div class="alert alert-error"><?= crm_e($flashError) ?></div><?php endif; ?>
            <?php if ($flashSuccess): ?><div class="alert alert-success"><?= crm_e($flashSuccess) ?></div><?php endif; ?>
            <form method="post">
                <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
                <input type="hidden" name="action" value="login">
                <div style="margin-bottom:12px;">
                    <label>E-posta</label>
                    <input type="email" name="email" required value="admin@weticaret.com.tr">
                </div>
                <div style="margin-bottom:16px;">
                    <label>Şifre</label>
                    <input type="password" name="password" required placeholder="••••••••">
                </div>
                <button type="submit" class="btn" style="width:100%; justify-content:center; padding:10px;">Giriş Yap</button>
            </form>
        </div>
    </div>
<?php else: ?>
    <div class="layout">
        <aside class="sidebar">
            <div class="brand">
                <h1>WeTicaret CRM</h1>
                <small>crm.weticaret.com.tr</small>
            </div>
            <nav class="nav">
                <a href="<?= crm_e(crm_url('page=dashboard')) ?>" class="<?= $page === 'dashboard' ? 'active' : '' ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
                    Özet Paneli
                </a>
                <a href="<?= crm_e(crm_url('page=tenants')) ?>" class="<?= $page === 'tenants' ? 'active' : '' ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 21h18"/><path d="M5 21V7l8-4v18"/><path d="M19 21V11l-6-4"/></svg>
                    Müşteriler & Kurulumlar
                </a>
                <a href="<?= crm_e(crm_url('page=licenses')) ?>" class="<?= $page === 'licenses' ? 'active' : '' ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="7.5" cy="15.5" r="5.5"/><path d="m21 2-9.6 9.6"/><path d="m15.5 7.5 3 3L22 7l-3-3"/></svg>
                    Lisans Yönetimi
                </a>
                <a href="<?= crm_e(crm_url('page=apps')) ?>" class="<?= $page === 'apps' ? 'active' : '' ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg>
                    Uygulama Kataloğu
                </a>
                <a href="<?= crm_e(crm_url('page=catalog_hub')) ?>" class="<?= $page === 'catalog_hub' ? 'active' : '' ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/></svg>
                    Merkezi Katalog &amp; Talepler
                </a>
                <a href="<?= crm_e(crm_url('page=catalog_vehicles')) ?>" class="<?= $page === 'catalog_vehicles' ? 'active' : '' ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 17h14v-5l-2-5H7l-2 5v5z"/><circle cx="7.5" cy="17.5" r="1.5"/><circle cx="16.5" cy="17.5" r="1.5"/></svg>
                    Merkezi Araç Ağacı
                </a>
                <a href="<?= crm_e(crm_url('page=billing')) ?>" class="<?= $page === 'billing' ? 'active' : '' ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg>
                    Faturalar & Tahsilat
                </a>
                <a href="<?= crm_e(crm_url('page=releases')) ?>" class="<?= $page === 'releases' ? 'active' : '' ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4.5 16.5c-1.5 1.26-2 5-2 5s3.74-.5 5-2c.71-.84.7-2.13-.09-2.91a2.18 2.18 0 0 0-2.91-.09z"/><path d="m12 15-3-3a22 22 0 0 1 2-3.95A12.88 12.88 0 0 1 22 2c0 2.72-.78 7.5-6 11a22.35 22.35 0 0 1-4 2z"/></svg>
                    Sürüm & Güncellemeler
                </a>
                <a href="<?= crm_e(crm_url('page=tickets')) ?>" class="<?= $page === 'tickets' ? 'active' : '' ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                    Destek Talepleri
                </a>
                <a href="<?= crm_e(crm_url('page=admins')) ?>" class="<?= $page === 'admins' ? 'active' : '' ?>">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                    Yöneticiler & Güvenlik
                </a>
            </nav>
            <div class="sidebar-foot">
                <div><strong><?= crm_e($admin['full_name']) ?></strong></div>
                <div style="margin:2px 0 8px;"><?= crm_e($admin['email']) ?></div>
                <form method="post" action="<?= crm_e(crm_url()) ?>" style="margin:0;">
                    <input type="hidden" name="_csrf" value="<?= crm_e(crm_csrf_token()) ?>">
                    <input type="hidden" name="action" value="logout">
                    <button type="submit" style="background:none;border:none;padding:0;color:inherit;font:inherit;cursor:pointer;text-decoration:underline;">Güvenli Çıkış</button>
                </form>
            </div>
        </aside>

        <main class="main">
            <?php if ($flashSuccess): ?><div class="alert alert-success"><?= crm_e($flashSuccess) ?></div><?php endif; ?>
            <?php if ($flashError): ?><div class="alert alert-error"><?= crm_e($flashError) ?></div><?php endif; ?>

            <?php if ($page === 'dashboard'):
                $stats = [
                    'active_tenants' => (int) (crm_fetch('SELECT COUNT(*) c FROM crm_tenants WHERE status = "active"')['c'] ?? 0),
                    'active_licenses' => (int) (crm_fetch('SELECT COUNT(*) c FROM crm_licenses WHERE status = "active"')['c'] ?? 0),
                    'paid_total' => (float) (crm_fetch('SELECT COALESCE(SUM(amount),0) s FROM crm_invoices WHERE status = "paid" AND currency = "TRY"')['s'] ?? 0),
                    'unpaid_total' => (float) (crm_fetch('SELECT COALESCE(SUM(amount),0) s FROM crm_invoices WHERE status = "unpaid" AND currency = "TRY"')['s'] ?? 0),
                    'open_tickets' => (int) (crm_fetch('SELECT COUNT(*) c FROM crm_support_tickets WHERE status = "open"')['c'] ?? 0),
                ];
                $recentLogs = crm_fetch_all('SELECT * FROM crm_license_logs ORDER BY id DESC LIMIT 10');
                $upcoming = crm_fetch_all('SELECT * FROM crm_tenants WHERE renewal_date IS NOT NULL ORDER BY renewal_date ASC LIMIT 6');
            ?>
                <div class="topbar"><h2>Merkezi Özet Paneli</h2></div>
                <div class="grid-4">
                    <div class="kpi"><div class="label">Aktif Müşteri</div><div class="val"><?= $stats['active_tenants'] ?></div></div>
                    <div class="kpi"><div class="label">Aktif Lisans</div><div class="val"><?= $stats['active_licenses'] ?></div></div>
                    <div class="kpi"><div class="label">Toplam Tahsilat (TRY)</div><div class="val" style="color:var(--success);"><?= crm_money($stats['paid_total']) ?></div></div>
                    <div class="kpi"><div class="label">Bekleyen Tahsilat</div><div class="val" style="color:var(--warning);"><?= crm_money($stats['unpaid_total']) ?></div></div>
                    <div class="kpi"><div class="label">Açık Destek Talebi</div><div class="val" style="color:var(--danger);"><?= $stats['open_tickets'] ?></div></div>
                </div>

                <div class="card">
                    <h3>Merkezi API Uç Noktaları</h3>
                    <div class="code">Lisans Doğrulama (POST) : <?= crm_e($apiLicenseUrl) ?>

Güncelleme Kontrol (GET): <?= crm_e($apiUpdatesUrl) ?>

Destek Talebi (POST)    : <?= crm_e($apiTicketUrl) ?></div>
                </div>

                <div class="grid-2">
                    <div class="card">
                        <h3>Son Lisans Doğrulama İstekleri</h3>
                        <div class="table-wrap">
                            <table>
                                <thead><tr><th>Domain</th><th>Modül</th><th>Durum</th><th>Tarih</th></tr></thead>
                                <tbody>
                                <?php if (!$recentLogs): ?>
                                    <tr><td colspan="4" style="color:var(--muted);">Henüz doğrulama isteği yok.</td></tr>
                                <?php else: foreach ($recentLogs as $lg): ?>
                                    <tr>
                                        <td class="mono"><?= crm_e($lg['domain']) ?></td>
                                        <td class="mono"><?= crm_e($lg['module_slug']) ?></td>
                                        <td><span class="badge <?= (int)$lg['valid'] === 1 ? 'b-green' : 'b-red' ?>"><?= (int)$lg['valid'] === 1 ? 'Geçerli' : 'Red' ?></span></td>
                                        <td><?= crm_e($lg['created_at']) ?></td>
                                    </tr>
                                <?php endforeach; endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <div class="card">
                        <h3>Yaklaşan Yenilemeler</h3>
                        <div class="table-wrap">
                            <table>
                                <thead><tr><th>Firma</th><th>Domain</th><th>Yenileme</th><th>Ücret</th></tr></thead>
                                <tbody>
                                <?php if (!$upcoming): ?>
                                    <tr><td colspan="4" style="color:var(--muted);">Kayıtlı yenileme tarihi yok.</td></tr>
                                <?php else: foreach ($upcoming as $t): ?>
                                    <tr>
                                        <td><?= crm_e($t['company_name']) ?></td>
                                        <td class="mono"><?= crm_e($t['domain']) ?></td>
                                        <td><?= crm_e((string) $t['renewal_date']) ?></td>
                                        <td><?= crm_money($t['annual_fee']) ?></td>
                                    </tr>
                                <?php endforeach; endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

            <?php elseif ($page === 'tenants'):
                $tenants = crm_fetch_all('SELECT t.*, (SELECT COUNT(*) FROM crm_licenses l WHERE l.tenant_id = t.id AND l.status = "active") active_lics FROM crm_tenants t ORDER BY t.id DESC');
                $editId = (int) ($_GET['edit'] ?? 0);
                $editTenant = $editId > 0 ? crm_fetch('SELECT * FROM crm_tenants WHERE id = :id LIMIT 1', ['id' => $editId]) : null;
            ?>
                <div class="topbar"><h2>Müşteriler & Kurulumlar</h2></div>
                <div class="card">
                    <h3><?= $editTenant ? 'Müşteri Düzenle #' . (int) $editTenant['id'] : 'Yeni Müşteri Kurulumu Ekle' ?></h3>
                    <form method="post">
                        <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
                        <input type="hidden" name="action" value="save_tenant">
                        <input type="hidden" name="id" value="<?= (int) ($editTenant['id'] ?? 0) ?>">
                        <div class="form-grid">
                            <div><label>Firma Adı *</label><input type="text" name="company_name" required value="<?= crm_e((string) ($editTenant['company_name'] ?? '')) ?>"></div>
                            <div><label>Yetkili Adı</label><input type="text" name="contact_name" value="<?= crm_e((string) ($editTenant['contact_name'] ?? '')) ?>"></div>
                            <div><label>E-posta</label><input type="email" name="email" value="<?= crm_e((string) ($editTenant['email'] ?? '')) ?>"></div>
                            <div><label>Telefon</label><input type="text" name="phone" value="<?= crm_e((string) ($editTenant['phone'] ?? '')) ?>"></div>
                            <div><label>Domain * (örn: ornekoto.com)</label><input type="text" name="domain" required value="<?= crm_e((string) ($editTenant['domain'] ?? '')) ?>"></div>
                            <div><label>Sunucu IP</label><input type="text" name="server_ip" value="<?= crm_e((string) ($editTenant['server_ip'] ?? '')) ?>"></div>
                            <div>
                                <label>Paket</label>
                                <select name="plan_code">
                                    <?php foreach (['starter' => 'Starter', 'pro' => 'Pro', 'enterprise' => 'Enterprise'] as $k => $lbl): ?>
                                        <option value="<?= $k ?>" <?= ($editTenant['plan_code'] ?? 'pro') === $k ? 'selected' : '' ?>><?= $lbl ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div><label>Kurulu Sürüm</label><input type="text" name="installed_version" value="<?= crm_e((string) ($editTenant['installed_version'] ?? '2.0.0')) ?>"></div>
                            <div><label>Yıllık Ücret (TRY)</label><input type="number" step="0.01" name="annual_fee" value="<?= crm_e((string) ($editTenant['annual_fee'] ?? '0')) ?>"></div>
                            <div><label>Yenileme Tarihi</label><input type="date" name="renewal_date" value="<?= crm_e((string) ($editTenant['renewal_date'] ?? date('Y-m-d', strtotime('+1 year')))) ?>"></div>
                        </div>
                        <div style="margin-top:12px;"><label>Notlar</label><textarea name="notes"><?= crm_e((string) ($editTenant['notes'] ?? '')) ?></textarea></div>
                        <div style="margin-top:12px; display:flex; gap:8px;">
                            <button type="submit" class="btn"><?= $editTenant ? 'Güncelle' : 'Müşteri Ekle' ?></button>
                            <?php if ($editTenant): ?><a href="<?= crm_e(crm_url('page=tenants')) ?>" class="btn btn-outline">İptal</a><?php endif; ?>
                        </div>
                    </form>
                </div>

                <div class="card">
                    <h3>Kayıtlı Müşteri Kurulumları (<?= count($tenants) ?>)</h3>
                    <div class="table-wrap">
                        <table>
                            <thead><tr><th>Firma / Yetkili</th><th>Domain / IP</th><th>Paket / Sürüm</th><th>Aktif Lisans</th><th>Yenileme</th><th>Durum</th><th>İşlemler</th></tr></thead>
                            <tbody>
                            <?php if (!$tenants): ?>
                                <tr><td colspan="7" style="color:var(--muted);">Henüz müşteri kurulumu yok.</td></tr>
                            <?php else: foreach ($tenants as $t): ?>
                                <tr>
                                    <td><strong><?= crm_e($t['company_name']) ?></strong><br><small style="color:var(--muted);"><?= crm_e($t['contact_name']) ?> <?= crm_e($t['email']) ?></small></td>
                                    <td class="mono"><?= crm_e($t['domain']) ?><br><small style="color:var(--muted);"><?= crm_e((string) $t['server_ip']) ?></small></td>
                                    <td><span class="badge b-blue"><?= crm_e(strtoupper($t['plan_code'])) ?></span> <span class="mono">v<?= crm_e($t['installed_version']) ?></span></td>
                                    <td><a href="<?= crm_e(crm_url('page=licenses&tenant_id=' . (int)$t['id'])) ?>"><strong><?= (int) $t['active_lics'] ?> lisans</strong></a></td>
                                    <td><?= crm_e((string) ($t['renewal_date'] ?? '-')) ?><br><small><?= crm_money($t['annual_fee']) ?></small></td>
                                    <td>
                                        <span class="badge <?= $t['status'] === 'active' ? 'b-green' : ($t['status'] === 'suspended' ? 'b-yellow' : 'b-red') ?>">
                                            <?= crm_e($t['status']) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div class="inline-form">
                                            <a class="btn btn-sm btn-outline" href="<?= crm_e(crm_url('page=tenants&edit=' . (int)$t['id'])) ?>">Düzenle</a>
                                            <form method="post" style="display:inline;">
                                                <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
                                                <input type="hidden" name="action" value="toggle_tenant_status">
                                                <input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
                                                <input type="hidden" name="status" value="<?= $t['status'] === 'active' ? 'suspended' : 'active' ?>">
                                                <button type="submit" class="btn btn-sm <?= $t['status'] === 'active' ? 'btn-danger' : 'btn-success' ?>">
                                                    <?= $t['status'] === 'active' ? 'Askıya Al' : 'Aktifleştir' ?>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="card">
                    <h3>Müşteri Mağazası `config/config.php` Bağlantı Kodu</h3>
                    <div class="code">'license_server' => '<?= crm_e($apiLicenseUrl) ?>',
'update_server'  => '<?= crm_e($apiUpdatesUrl) ?>',
'support_server' => '<?= crm_e($apiTicketUrl) ?>',

// Canlı ortamda (demo1.weticaret.com.tr vb.):
// 'license_server' => 'https://crm.weticaret.com.tr/api/license/verify',
// 'update_server'  => 'https://crm.weticaret.com.tr/api/updates/latest',
// 'support_server' => 'https://crm.weticaret.com.tr/api/support/ticket',</div>
                </div>

            <?php elseif ($page === 'licenses'):
                $tenants = crm_fetch_all('SELECT id, company_name, domain FROM crm_tenants ORDER BY company_name ASC');
                $apps = crm_fetch_all('SELECT slug, name, category FROM crm_apps WHERE is_active = 1 ORDER BY category, name');
                $filterTenant = (int) ($_GET['tenant_id'] ?? 0);
                $where = $filterTenant > 0 ? 'WHERE l.tenant_id = :tid' : '';
                $params = $filterTenant > 0 ? ['tid' => $filterTenant] : [];
                $licenses = crm_fetch_all(
                    "SELECT l.*, t.company_name, a.name app_name
                     FROM crm_licenses l
                     JOIN crm_tenants t ON t.id = l.tenant_id
                     LEFT JOIN crm_apps a ON a.slug = l.module_slug
                     $where
                     ORDER BY l.id DESC LIMIT 200",
                    $params
                );
                $logs = crm_fetch_all('SELECT * FROM crm_license_logs ORDER BY id DESC LIMIT 25');
            ?>
                <div class="topbar"><h2>Merkezi Lisans Yönetimi</h2></div>
                <div class="card">
                    <h3>Yeni Lisans Anahtarı Üret</h3>
                    <form method="post">
                        <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
                        <input type="hidden" name="action" value="issue_license">
                        <div class="form-grid">
                            <div>
                                <label>Müşteri *</label>
                                <select name="tenant_id" required>
                                    <option value="">-- Müşteri Seçin --</option>
                                    <?php foreach ($tenants as $t): ?>
                                        <option value="<?= (int) $t['id'] ?>" <?= $filterTenant === (int) $t['id'] ? 'selected' : '' ?>>
                                            <?= crm_e($t['company_name']) ?> (<?= crm_e($t['domain']) ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div>
                                <label>Modül / Uygulama *</label>
                                <select name="module_slug" required>
                                    <option value="">-- Modül Seçin --</option>
                                    <option value="ALL">★ TÜM UYGULAMALAR (<?= count($apps) ?> Modül Toplu Paket)</option>
                                    <?php foreach ($apps as $a): ?>
                                        <option value="<?= crm_e($a['slug']) ?>">[<?= crm_e($a['category']) ?>] <?= crm_e($a['name']) ?> (<?= crm_e($a['slug']) ?>)</option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div>
                                <label>Süre</label>
                                <select name="duration">
                                    <option value="1y">1 Yıl</option>
                                    <option value="2y">2 Yıl</option>
                                    <option value="1m">1 Ay (Deneme)</option>
                                    <option value="lifetime">Süresiz</option>
                                </select>
                            </div>
                            <div style="display:flex; align-items:flex-end;">
                                <button type="submit" class="btn">Lisans Üret</button>
                            </div>
                        </div>
                    </form>
                </div>

                <div class="card">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px;">
                        <h3 style="margin:0;">Lisans Listesi (<?= count($licenses) ?>)</h3>
                        <?php if ($filterTenant > 0): ?><a href="<?= crm_e(crm_url('page=licenses')) ?>" class="btn btn-sm btn-outline">Tümünü Göster</a><?php endif; ?>
                    </div>
                    <div class="table-wrap">
                        <table>
                            <thead><tr><th>Müşteri / Domain</th><th>Modül</th><th>Lisans Anahtarı</th><th>Bitiş</th><th>Doğrulama</th><th>Durum</th><th>İşlem</th></tr></thead>
                            <tbody>
                            <?php if (!$licenses): ?>
                                <tr><td colspan="7" style="color:var(--muted);">Kayıtlı lisans yok.</td></tr>
                            <?php else: foreach ($licenses as $l): ?>
                                <tr>
                                    <td><strong><?= crm_e($l['company_name']) ?></strong><br><span class="mono" style="color:var(--muted);"><?= crm_e($l['domain']) ?></span></td>
                                    <td><?= crm_e((string) ($l['app_name'] ?: $l['module_slug'])) ?><br><span class="mono" style="color:var(--muted);"><?= crm_e($l['module_slug']) ?></span></td>
                                    <td class="mono"><strong><?= crm_e($l['license_key']) ?></strong></td>
                                    <td><?= $l['expires_at'] ? crm_e(substr((string) $l['expires_at'], 0, 10)) : '<span class="badge b-blue">Süresiz</span>' ?></td>
                                    <td><?= (int) $l['verify_count'] ?>x<br><small style="color:var(--muted);"><?= crm_e((string) ($l['last_verified_at'] ?? '-')) ?></small></td>
                                    <td><span class="badge <?= $l['status'] === 'active' ? 'b-green' : ($l['status'] === 'suspended' ? 'b-yellow' : 'b-red') ?>"><?= crm_e($l['status']) ?></span></td>
                                    <td>
                                        <div class="inline-form">
                                            <form method="post" style="display:inline;">
                                                <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
                                                <input type="hidden" name="action" value="update_license_status">
                                                <input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
                                                <input type="hidden" name="op" value="extend_1y">
                                                <button type="submit" class="btn btn-sm btn-outline">+1 Yıl</button>
                                            </form>
                                            <form method="post" style="display:inline;">
                                                <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
                                                <input type="hidden" name="action" value="update_license_status">
                                                <input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
                                                <input type="hidden" name="op" value="<?= $l['status'] === 'active' ? 'revoked' : 'active' ?>">
                                                <button type="submit" class="btn btn-sm <?= $l['status'] === 'active' ? 'btn-danger' : 'btn-success' ?>">
                                                    <?= $l['status'] === 'active' ? 'İptal' : 'Aktif' ?>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="card">
                    <h3>Son API Doğrulama Logları</h3>
                    <div class="table-wrap">
                        <table>
                            <thead><tr><th>Tarih</th><th>Domain</th><th>IP</th><th>Modül</th><th>Anahtar</th><th>Sonuç</th><th>Mesaj</th></tr></thead>
                            <tbody>
                            <?php if (!$logs): ?>
                                <tr><td colspan="7" style="color:var(--muted);">Henüz API doğrulama logu yok.</td></tr>
                            <?php else: foreach ($logs as $lg): ?>
                                <tr>
                                    <td><?= crm_e($lg['created_at']) ?></td>
                                    <td class="mono"><?= crm_e($lg['domain']) ?></td>
                                    <td class="mono"><?= crm_e((string) $lg['ip_address']) ?></td>
                                    <td class="mono"><?= crm_e($lg['module_slug']) ?></td>
                                    <td class="mono"><?= crm_e($lg['license_key']) ?></td>
                                    <td><span class="badge <?= (int) $lg['valid'] === 1 ? 'b-green' : 'b-red' ?>"><?= (int) $lg['valid'] === 1 ? 'OK' : 'RED' ?></span></td>
                                    <td><?= crm_e((string) $lg['message']) ?></td>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            <?php elseif ($page === 'apps'):
                $apps = crm_fetch_all('SELECT * FROM crm_apps ORDER BY category, name');
            ?>
                <div class="topbar"><h2>Uygulama & Modül Kataloğu (<?= count($apps) ?>)</h2></div>
                <div class="card">
                    <div class="table-wrap">
                        <table>
                            <thead><tr><th>Kategori</th><th>Uygulama / Slug</th><th>Aylık (TRY)</th><th>Yıllık (TRY)</th><th>Aktif</th><th>Kaydet</th></tr></thead>
                            <tbody>
                            <?php foreach ($apps as $a): ?>
                                <tr>
                                    <td><span class="badge b-gray"><?= crm_e($a['category']) ?></span></td>
                                    <td><strong><?= crm_e($a['name']) ?></strong><br><span class="mono" style="color:var(--muted);"><?= crm_e($a['slug']) ?></span></td>
                                    <td colspan="4">
                                        <form method="post" class="inline-form" style="width:100%; justify-content:space-between;">
                                            <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
                                            <input type="hidden" name="action" value="update_app_price">
                                            <input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
                                            <input type="number" step="0.01" name="price_monthly" value="<?= crm_e((string) $a['price_monthly']) ?>" style="width:110px;">
                                            <input type="number" step="0.01" name="price_yearly" value="<?= crm_e((string) $a['price_yearly']) ?>" style="width:110px;">
                                            <label style="margin:0; display:flex; align-items:center; gap:5px;">
                                                <input type="checkbox" name="is_active" value="1" <?= (int) $a['is_active'] === 1 ? 'checked' : '' ?>> Aktif
                                            </label>
                                            <button type="submit" class="btn btn-sm">Güncelle</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            <?php elseif ($page === 'billing'):
                $tenants = crm_fetch_all('SELECT id, company_name, domain FROM crm_tenants ORDER BY company_name ASC');
                $invoices = crm_fetch_all('SELECT i.*, t.company_name, t.domain FROM crm_invoices i JOIN crm_tenants t ON t.id = i.tenant_id ORDER BY i.id DESC LIMIT 150');
            ?>
                <div class="topbar"><h2>Faturalar & Abonelik Tahsilatları</h2></div>
                <div class="card">
                    <h3>Yeni Fatura Oluştur</h3>
                    <form method="post">
                        <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
                        <input type="hidden" name="action" value="create_invoice">
                        <div class="form-grid">
                            <div>
                                <label>Müşteri *</label>
                                <select name="tenant_id" required>
                                    <option value="">-- Seçin --</option>
                                    <?php foreach ($tenants as $t): ?>
                                        <option value="<?= (int) $t['id'] ?>"><?= crm_e($t['company_name']) ?> (<?= crm_e($t['domain']) ?>)</option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div><label>Açıklama *</label><input type="text" name="description" required placeholder="Yıllık Pro Paket + Trendyol Lisansı"></div>
                            <div><label>Tutar *</label><input type="number" step="0.01" name="amount" required></div>
                            <div>
                                <label>Para Birimi</label>
                                <select name="currency"><option value="TRY">TRY</option><option value="USD">USD</option><option value="EUR">EUR</option></select>
                            </div>
                            <div><label>Son Ödeme Tarihi</label><input type="date" name="due_date" value="<?= date('Y-m-d', strtotime('+14 days')) ?>"></div>
                            <div style="display:flex; align-items:flex-end;"><button type="submit" class="btn">Fatura Kes</button></div>
                        </div>
                    </form>
                </div>

                <div class="card">
                    <h3>Fatura Listesi</h3>
                    <div class="table-wrap">
                        <table>
                            <thead><tr><th>Fatura No</th><th>Müşteri</th><th>Açıklama</th><th>Tutar</th><th>Vade</th><th>Durum</th><th>İşlem</th></tr></thead>
                            <tbody>
                            <?php if (!$invoices): ?>
                                <tr><td colspan="7" style="color:var(--muted);">Henüz fatura kaydı yok.</td></tr>
                            <?php else: foreach ($invoices as $inv): ?>
                                <tr>
                                    <td class="mono"><strong><?= crm_e($inv['invoice_no']) ?></strong></td>
                                    <td><?= crm_e($inv['company_name']) ?><br><small class="mono" style="color:var(--muted);"><?= crm_e($inv['domain']) ?></small></td>
                                    <td><?= crm_e($inv['description']) ?></td>
                                    <td><strong><?= crm_money($inv['amount'], $inv['currency']) ?></strong></td>
                                    <td><?= crm_e($inv['due_date']) ?></td>
                                    <td><span class="badge <?= $inv['status'] === 'paid' ? 'b-green' : ($inv['status'] === 'unpaid' ? 'b-yellow' : 'b-red') ?>"><?= crm_e($inv['status']) ?></span></td>
                                    <td>
                                        <?php if ($inv['status'] !== 'paid'): ?>
                                        <form method="post" style="display:inline;">
                                            <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
                                            <input type="hidden" name="action" value="mark_invoice_paid">
                                            <input type="hidden" name="id" value="<?= (int) $inv['id'] ?>">
                                            <input type="hidden" name="status" value="paid">
                                            <button type="submit" class="btn btn-sm btn-success">Ödendi İşaretle</button>
                                        </form>
                                        <?php else: ?>
                                            <small style="color:var(--muted);"><?= crm_e((string) $inv['paid_at']) ?></small>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            <?php elseif ($page === 'releases'):
                $releases = crm_fetch_all('SELECT * FROM crm_releases ORDER BY id DESC');
            ?>
                <div class="topbar"><h2>Sürüm & Güncelleme Yönetimi</h2></div>
                <div class="card">
                    <h3>Yeni Sürüm Yayınla</h3>
                    <form method="post">
                        <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
                        <input type="hidden" name="action" value="create_release">
                        <div class="form-grid">
                            <div><label>Sürüm No * (örn: 2.1.0)</label><input type="text" name="version" required placeholder="2.1.0"></div>
                            <div><label>Kanal</label><select name="channel"><option value="stable">Stable</option><option value="beta">Beta</option></select></div>
                            <div><label>Paket İndirme URL *</label><input type="url" name="download_url" required placeholder="https://releases.weticaret.com.tr/v2.1.0.zip"></div>
                        </div>
                        <div style="margin-top:12px;"><label>Değişiklik Notları (Changelog)</label><textarea name="changelog" placeholder="- Yeni pazaryeri iyileştirmeleri..."></textarea></div>
                        <div style="margin-top:12px;"><button type="submit" class="btn">Sürümü Yayınla</button></div>
                    </form>
                </div>

                <div class="card">
                    <h3>Yayınlanan Sürümler</h3>
                    <div class="table-wrap">
                        <table>
                            <thead><tr><th>Sürüm</th><th>Kanal</th><th>İndirme URL</th><th>Notlar</th><th>Tarih</th></tr></thead>
                            <tbody>
                            <?php if (!$releases): ?>
                                <tr><td colspan="5" style="color:var(--muted);">Henüz yayınlanmış sürüm yok.</td></tr>
                            <?php else: foreach ($releases as $r): ?>
                                <tr>
                                    <td class="mono"><strong>v<?= crm_e($r['version']) ?></strong></td>
                                    <td><span class="badge <?= $r['channel'] === 'stable' ? 'b-green' : 'b-yellow' ?>"><?= crm_e($r['channel']) ?></span></td>
                                    <td class="mono"><?= crm_e($r['download_url']) ?></td>
                                    <td><?= nl2br(crm_e((string) $r['changelog'])) ?></td>
                                    <td><?= crm_e($r['released_at']) ?></td>
                                </tr>
                            <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

            <?php elseif ($page === 'tickets'):
                $tickets = crm_fetch_all('SELECT s.*, t.company_name FROM crm_support_tickets s LEFT JOIN crm_tenants t ON t.id = s.tenant_id ORDER BY s.id DESC LIMIT 100');
            ?>
                <div class="topbar"><h2>Merkezi Destek Talepleri</h2></div>
                <?php if (!$tickets): ?>
                    <div class="card" style="color:var(--muted);">Henüz destek talebi gelmedi. Müşteri kurulumları <span class="mono"><?= crm_e($apiTicketUrl) ?></span> adresine POST göndererek talep açabilir.</div>
                <?php else: foreach ($tickets as $tk): ?>
                    <div class="card">
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                            <div>
                                <strong>#<?= (int) $tk['id'] ?> — <?= crm_e($tk['subject']) ?></strong>
                                <span class="badge b-gray" style="margin-left:6px;"><?= crm_e($tk['priority']) ?></span>
                                <span class="badge <?= $tk['status'] === 'open' ? 'b-red' : ($tk['status'] === 'answered' ? 'b-blue' : 'b-green') ?>"><?= crm_e($tk['status']) ?></span>
                            </div>
                            <small style="color:var(--muted);"><?= crm_e((string) ($tk['company_name'] ?: $tk['domain'])) ?> · <?= crm_e($tk['created_at']) ?></small>
                        </div>
                        <p style="margin:0 0 12px; white-space:pre-wrap;"><?= crm_e($tk['message']) ?></p>
                        <form method="post">
                            <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
                            <input type="hidden" name="action" value="reply_ticket">
                            <input type="hidden" name="id" value="<?= (int) $tk['id'] ?>">
                            <textarea name="admin_reply" placeholder="Müşteriye yanıt yazın..."><?= crm_e((string) ($tk['admin_reply'] ?? '')) ?></textarea>
                            <div style="margin-top:8px; display:flex; gap:8px; align-items:center;">
                                <select name="status" style="width:160px;">
                                    <option value="open" <?= $tk['status'] === 'open' ? 'selected' : '' ?>>Açık</option>
                                    <option value="answered" <?= $tk['status'] === 'answered' ? 'selected' : '' ?>>Yanıtlandı</option>
                                    <option value="closed" <?= $tk['status'] === 'closed' ? 'selected' : '' ?>>Kapatıldı</option>
                                </select>
                                <button type="submit" class="btn btn-sm">Yanıtı Kaydet</button>
                            </div>
                        </form>
                    </div>
                <?php endforeach; endif; ?>

            <?php elseif ($page === 'admins'):
                $admins = crm_fetch_all('SELECT id, full_name, email, role, is_active, last_login_at, created_at FROM crm_admins ORDER BY id ASC');
            ?>
                <div class="topbar"><h2>Yöneticiler & Güvenlik</h2></div>
                <div class="grid-2">
                    <div class="card">
                        <h3>Şifremi Değiştir</h3>
                        <form method="post">
                            <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
                            <input type="hidden" name="action" value="change_password">
                            <div style="margin-bottom:10px;"><label>Mevcut Şifre</label><input type="password" name="current_password" required></div>
                            <div style="margin-bottom:10px;"><label>Yeni Şifre (en az 8 karakter)</label><input type="password" name="new_password" required minlength="8"></div>
                            <div style="margin-bottom:14px;"><label>Yeni Şifre (Tekrar)</label><input type="password" name="confirm_password" required minlength="8"></div>
                            <button type="submit" class="btn">Şifreyi Güncelle</button>
                        </form>
                    </div>
                    <div class="card">
                        <h3>Yeni CRM Yöneticisi Ekle</h3>
                        <form method="post">
                            <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
                            <input type="hidden" name="action" value="create_admin">
                            <div style="margin-bottom:10px;"><label>Ad Soyad *</label><input type="text" name="full_name" required></div>
                            <div style="margin-bottom:10px;"><label>E-posta *</label><input type="email" name="email" required></div>
                            <div style="margin-bottom:10px;"><label>Şifre * (en az 8 karakter)</label><input type="password" name="password" required minlength="8"></div>
                            <div style="margin-bottom:14px;">
                                <label>Rol</label>
                                <select name="role">
                                    <option value="super_admin">Super Admin</option>
                                    <option value="support">Destek Ekibi</option>
                                    <option value="billing">Muhasebe / Faturalama</option>
                                </select>
                            </div>
                            <button type="submit" class="btn">Yönetici Ekle</button>
                        </form>
                    </div>
                </div>

                <div class="card">
                    <h3>Kayıtlı Yöneticiler (<?= count($admins) ?>)</h3>
                    <div class="table-wrap">
                        <table>
                            <thead><tr><th>Ad Soyad</th><th>E-posta</th><th>Rol</th><th>Son Giriş</th><th>Durum</th><th>İşlem</th></tr></thead>
                            <tbody>
                            <?php foreach ($admins as $ad): ?>
                                <tr>
                                    <td><strong><?= crm_e($ad['full_name']) ?></strong><?= (int) $ad['id'] === (int) $admin['id'] ? ' <span class="badge b-blue">Siz</span>' : '' ?></td>
                                    <td class="mono"><?= crm_e($ad['email']) ?></td>
                                    <td><span class="badge b-gray"><?= crm_e($ad['role']) ?></span></td>
                                    <td><?= crm_e((string) ($ad['last_login_at'] ?? '-')) ?></td>
                                    <td><span class="badge <?= (int) $ad['is_active'] === 1 ? 'b-green' : 'b-red' ?>"><?= (int) $ad['is_active'] === 1 ? 'Aktif' : 'Pasif' ?></span></td>
                                    <td>
                                        <?php if ((int) $ad['id'] !== (int) $admin['id']): ?>
                                        <form method="post" style="display:inline;">
                                            <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
                                            <input type="hidden" name="action" value="toggle_admin_status">
                                            <input type="hidden" name="id" value="<?= (int) $ad['id'] ?>">
                                            <input type="hidden" name="is_active" value="<?= (int) $ad['is_active'] === 1 ? 0 : 1 ?>">
                                            <button type="submit" class="btn btn-sm <?= (int) $ad['is_active'] === 1 ? 'btn-danger' : 'btn-success' ?>">
                                                <?= (int) $ad['is_active'] === 1 ? 'Pasif Et' : 'Aktif Et' ?>
                                            </button>
                                        </form>
                                        <?php else: ?>
                                            <small style="color:var(--muted);">-</small>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php elseif ($page === 'catalog_hub'): ?>
                <?php require __DIR__ . '/catalog/view_catalog_hub.php'; ?>
            <?php elseif ($page === 'catalog_vehicles'): ?>
                <?php require __DIR__ . '/catalog/view_catalog_vehicles.php'; ?>
            <?php elseif ($page === 'catalog_product'): ?>
                <?php require __DIR__ . '/catalog/view_catalog_product.php'; ?>
            <?php endif; ?>
        </main>
    </div>
<?php endif; ?>
</body>
</html>
