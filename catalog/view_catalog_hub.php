<?php
/** @var string $csrf */
require_once __DIR__ . '/CatalogHubService.php';
require_once __DIR__ . '/CatalogSettings.php';

$cStats = CatalogHubService::getStats();
$cBrands = CatalogHubService::getCatalogBrandSummary();
$cSettings = CatalogSettings::getAll();
$qStats = (array) ($cStats['queue'] ?? ['pending' => 0, 'processing' => 0, 'done' => 0, 'error' => 0, 'skipped' => 0]);

$prodSearch = trim((string) ($_GET['q'] ?? ''));
$prodWhere = '1=1';
$prodParams = [];
$likeOp = CatalogDb::isPgSql() ? 'ILIKE' : 'LIKE';
if ($prodSearch !== '') {
    $prodWhere = "(p.source_sku {$likeOp} :q OR p.normalized_title {$likeOp} :q OR p.brand_name {$likeOp} :q OR p.main_category {$likeOp} :q)";
    $prodParams['q'] = '%' . $prodSearch . '%';
}
$fitCountSub = CatalogDb::isPgSql()
    ? 'COALESCE((SELECT cardinality(fv.vehicle_ids) FROM catalog_product_fitment_vectors fv WHERE fv.catalog_product_id = p.id), 0)'
    : '(SELECT COUNT(*) FROM catalog_product_fitments f WHERE f.catalog_product_id = p.id)';
$recentProducts = CatalogDb::fetchAll(
    "SELECT p.id, p.source_sku, p.brand_name, p.normalized_title, p.main_category, p.sub_category,
            p.source_price_net, p.source_price_gross, p.source_in_stock, p.local_images_json, p.updated_at,
            (SELECT COUNT(*) FROM catalog_product_oems o WHERE o.catalog_product_id = p.id) AS oem_count,
            {$fitCountSub} AS fit_count
     FROM catalog_products p
     WHERE {$prodWhere}
     ORDER BY p.id DESC
     LIMIT 30",
    $prodParams
);
$recentRuns = CatalogDb::fetchAll('SELECT * FROM catalog_runs ORDER BY id DESC LIMIT 10');

$tenants = crm_fetch_all('SELECT id, company_name, domain, status FROM crm_tenants ORDER BY company_name ASC');
$requests = crm_fetch_all(
    'SELECT r.*, t.company_name
     FROM crm_catalog_requests r
     LEFT JOIN crm_tenants t ON t.id = r.tenant_id
     ORDER BY FIELD(r.status, "pending", "approved", "rejected"), r.id DESC
     LIMIT 100'
);
$grants = crm_fetch_all(
    'SELECT g.*, t.company_name, t.domain
     FROM crm_catalog_grants g
     LEFT JOIN crm_tenants t ON t.id = g.tenant_id
     WHERE g.is_active = 1
     ORDER BY t.company_name ASC, g.brand ASC, g.series ASC'
);
?>
<div class="topbar">
    <div>
        <h2>Merkezi Yedek Parça Kataloğu &amp; Müşteri Yetkileri</h2>
        <div style="font-size:13px;color:var(--muted);margin-top:3px">Veritabanı: <code class="mono">weticaret_catalog</code> · Müşteri marka/model taleplerini onaylayın ve merkezi kataloğu yönetin.</div>
    </div>
    <form method="post" style="margin:0">
        <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
        <input type="hidden" name="action" value="catalog_sync_local_vehicles">
        <button type="submit" class="btn btn-outline">↻ Araç Ağacını Merkeze Eşitle</button>
    </form>
</div>

<div class="grid-4" style="grid-template-columns:repeat(auto-fit,minmax(170px,1fr))">
    <div class="kpi"><div class="label">Merkezi Araç Ağacı</div><div class="val"><?= number_format((int) $cStats['vehicles']) ?></div></div>
    <div class="kpi"><div class="label">Araç Markası</div><div class="val"><?= number_format((int) $cStats['brands']) ?></div></div>
    <div class="kpi"><div class="label">Merkezi Ürün</div><div class="val"><?= number_format((int) $cStats['products']) ?></div></div>
    <div class="kpi"><div class="label">OEM Kodu</div><div class="val"><?= number_format((int) $cStats['oems']) ?></div></div>
    <div class="kpi"><div class="label">Bekleyen Talep</div><div class="val" style="color:<?= $cStats['pending_requests'] > 0 ? '#d97706' : 'inherit' ?>"><?= (int) $cStats['pending_requests'] ?></div></div>
    <div class="kpi"><div class="label">Aktif Müşteri Yetkisi</div><div class="val" style="color:var(--success)"><?= (int) $cStats['active_grants'] ?></div></div>
</div>

<!-- 1. Müşteri Marka / Model Talepleri -->
<div class="card">
    <h3>Müşteri Marka / Model Talepleri (<?= count($requests) ?>)</h3>
    <div class="table-wrap">
        <table>
            <thead><tr><th>#</th><th>Müşteri / Domain</th><th>Talep Edilen Marka / Seri</th><th>Müşteri Notu</th><th>Durum</th><th>Tarih</th><th>İşlem</th></tr></thead>
            <tbody>
            <?php if (empty($requests)): ?>
                <tr><td colspan="7" style="color:var(--muted);text-align:center">Henüz müşteri marka/model talebi yok.</td></tr>
            <?php endif; ?>
            <?php foreach ($requests as $rq): ?>
                <tr>
                    <td>#<?= (int) $rq['id'] ?></td>
                    <td><strong><?= crm_e((string) ($rq['company_name'] ?: 'Müşteri #' . $rq['tenant_id'])) ?></strong><br><span class="mono" style="color:var(--muted)"><?= crm_e((string) $rq['domain']) ?></span></td>
                    <td><strong><?= crm_e((string) $rq['brand']) ?></strong> · <span class="badge b-blue"><?= $rq['series'] === '*' ? 'Tüm Seriler' : crm_e((string) $rq['series']) ?></span></td>
                    <td style="font-size:12px;color:var(--muted)"><?= crm_e((string) ($rq['customer_note'] ?: '-')) ?></td>
                    <td>
                        <?php $st = (string) $rq['status']; ?>
                        <span class="badge <?= $st === 'approved' ? 'b-green' : ($st === 'rejected' ? 'b-red' : 'b-yellow') ?>">
                            <?= $st === 'approved' ? 'Onaylandı' : ($st === 'rejected' ? 'Reddedildi' : 'Bekliyor') ?>
                        </span>
                    </td>
                    <td style="font-size:12px;color:var(--muted)"><?= crm_e((string) $rq['created_at']) ?></td>
                    <td>
                        <?php if ($st === 'pending'): ?>
                            <div class="inline-form">
                                <form method="post" style="margin:0">
                                    <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
                                    <input type="hidden" name="action" value="catalog_approve_request">
                                    <input type="hidden" name="id" value="<?= (int) $rq['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-success">✓ Onayla &amp; Yetki Ver</button>
                                </form>
                                <form method="post" style="margin:0">
                                    <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
                                    <input type="hidden" name="action" value="catalog_reject_request">
                                    <input type="hidden" name="id" value="<?= (int) $rq['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-danger">Reddet</button>
                                </form>
                            </div>
                        <?php else: ?>
                            <small style="color:var(--muted)"><?= crm_e((string) ($rq['admin_note'] ?: 'İşlendi')) ?></small>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="grid-2">
    <!-- 2. Doğrudan Marka/Seri Yetkisi Ver -->
    <div class="card">
        <h3>Müşteriye Marka / Seri Yetkisi Tanımla</h3>
        <form method="post">
            <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
            <input type="hidden" name="action" value="catalog_grant">
            <div class="form-grid">
                <div>
                    <label>Müşteri *</label>
                    <select name="tenant_id" required>
                        <option value="">-- Müşteri Seçin --</option>
                        <?php foreach ($tenants as $t): ?>
                            <option value="<?= (int) $t['id'] ?>"><?= crm_e((string) $t['company_name']) ?> (<?= crm_e((string) $t['domain']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>Araç Markası *</label>
                    <select name="brand" required>
                        <option value="*">★ TÜM MARKALAR (Sınırsız)</option>
                        <?php foreach ($cBrands as $cb): ?>
                            <option value="<?= crm_e((string) $cb['brand']) ?>"><?= crm_e((string) $cb['brand']) ?> (<?= (int) $cb['vehicle_count'] ?> araç)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>Seri (* = Tüm Seriler)</label>
                    <input type="text" name="series" value="*" placeholder="* veya Örn: Egea">
                </div>
            </div>
            <div style="margin-top:12px">
                <button type="submit" class="btn">Yetkiyi Tanımla</button>
            </div>
        </form>

        <h3 style="margin-top:20px">Aktif Müşteri Yetkileri (<?= count($grants) ?>)</h3>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Müşteri</th><th>Marka</th><th>Seri</th><th>İşlem</th></tr></thead>
                <tbody>
                <?php if (empty($grants)): ?>
                    <tr><td colspan="4" style="color:var(--muted);text-align:center">Henüz yetki tanımlanmamış.</td></tr>
                <?php endif; ?>
                <?php foreach ($grants as $g): ?>
                    <tr>
                        <td><strong><?= crm_e((string) ($g['company_name'] ?: '#' . $g['tenant_id'])) ?></strong><br><span class="mono" style="color:var(--muted)"><?= crm_e((string) $g['domain']) ?></span></td>
                        <td><span class="badge b-blue"><?= $g['brand'] === '*' ? '★ TÜM MARKALAR' : crm_e((string) $g['brand']) ?></span></td>
                        <td><?= $g['series'] === '*' ? 'Tüm Seriler' : crm_e((string) $g['series']) ?></td>
                        <td>
                            <form method="post" style="margin:0" onsubmit="return confirm('Bu yetki kaldırılsın mı?')">
                                <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
                                <input type="hidden" name="action" value="catalog_revoke">
                                <input type="hidden" name="id" value="<?= (int) $g['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-danger">Kaldır</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- 3. Merkezi Katalog Havuz Özeti -->
    <div class="card">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
            <h3 style="margin:0">Merkezi Katalog Marka Özeti (<?= count($cBrands) ?> Marka)</h3>
            <a href="<?= crm_e(crm_url('page=catalog_vehicles')) ?>" class="btn btn-sm">Araç Ağacını İncele &rarr;</a>
        </div>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Marka</th><th>Seri</th><th>Araç Konfigürasyonu</th><th>Hazır Parça</th></tr></thead>
                <tbody>
                <?php if (empty($cBrands)): ?>
                    <tr><td colspan="4" style="color:var(--muted);text-align:center">Merkezi katalogda henüz araç yok.</td></tr>
                <?php endif; ?>
                <?php foreach ($cBrands as $cb): ?>
                    <tr>
                        <td>
                            <a href="<?= crm_e(crm_url('page=catalog_vehicles&brand=' . urlencode((string) $cb['brand']))) ?>"
                               style="color:var(--primary);text-decoration:none;font-weight:700">
                                <?= crm_e((string) $cb['brand']) ?>
                            </a>
                        </td>
                        <td><?= (int) $cb['series_count'] ?></td>
                        <td><span class="badge b-green"><?= number_format((int) $cb['vehicle_count']) ?></span></td>
                        <td><?= number_format((int) $cb['product_count']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- 4. Merkezi Ürün Veri Toplama & Kuyruk Yönetimi -->
<div class="grid-2" style="margin-top:16px">
    <div class="card">
        <h3>Merkezi Ürün Kuyruğu &amp; Toplama Motoru</h3>
        <div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:14px">
            <span class="badge b-yellow">Bekleyen: <?= number_format((int) $qStats['pending']) ?></span>
            <span class="badge b-blue">İşleniyor: <?= number_format((int) $qStats['processing']) ?></span>
            <span class="badge b-green">Tamamlanan: <?= number_format((int) $qStats['done']) ?></span>
            <span class="badge b-red">Hatalı: <?= number_format((int) $qStats['error']) ?></span>
        </div>

        <form method="post" style="margin-bottom:14px;padding-bottom:14px;border-bottom:1px solid var(--border)">
            <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
            <input type="hidden" name="action" value="catalog_enqueue_sample">
            <div class="form-grid">
                <div>
                    <label>Araç Markası *</label>
                    <select name="brand" required>
                        <option value="">-- Marka Seçin --</option>
                        <?php foreach ($cBrands as $cb): ?>
                            <option value="<?= crm_e((string) $cb['brand']) ?>"><?= crm_e((string) $cb['brand']) ?> (<?= (int) $cb['vehicle_count'] ?> araç)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>Seri (Opsiyonel — Örn: Egea)</label>
                    <input type="text" name="series" placeholder="Boş = Tüm Seriler">
                </div>
                <div>
                    <label>Max Yeni URL (Panel Hızlı Tarama)</label>
                    <input type="number" name="max_urls" value="40" min="5" max="200">
                </div>
            </div>
            <div style="margin-top:10px;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
                <button type="submit" class="btn btn-sm">1. Ürün URL'lerini Kuyruğa Ekle</button>
                <label style="font-size:12px;color:var(--muted);display:inline-flex;align-items:center;gap:4px;margin:0">
                    <input type="checkbox" name="rescan" value="1"> Taranmışları yeniden tara
                </label>
            </div>
        </form>

        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:14px">
            <form method="post" style="margin:0;display:inline-flex;gap:6px;align-items:center">
                <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
                <input type="hidden" name="action" value="catalog_consume_sample">
                <input type="number" name="batch" value="5" min="1" max="15" style="width:68px">
                <button type="submit" class="btn btn-sm btn-success">2. Kuyruktan İşle (Test)</button>
            </form>
            <form method="post" style="margin:0">
                <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
                <input type="hidden" name="action" value="catalog_retry_errors">
                <button type="submit" class="btn btn-sm btn-outline">Hatalıları Yeniden Dene</button>
            </form>
            <form method="post" style="margin:0">
                <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
                <input type="hidden" name="action" value="catalog_release_locks">
                <button type="submit" class="btn btn-sm btn-outline">Takılı Kilitleri Aç</button>
            </form>
        </div>

        <div style="background:#0f172a;color:#cbd5e1;padding:10px 12px;border-radius:8px;font-size:12px;font-family:monospace;line-height:1.6">
            <div style="color:#94a3b8;margin-bottom:4px"># Büyük veri çekimi için CLI Worker komutları (c:\xampp\htdocs\crm):</div>
            <div>php cli/catalog_worker.php --mode=enqueue --brand="Fiat" --series="Egea" --max=100</div>
            <div>php cli/catalog_worker.php --mode=consume --batch=20 --loops=10</div>
            <div>php cli/catalog_worker.php --mode=price-sync --batch=30 --loops=5</div>
        </div>
    </div>

    <div class="card">
        <h3>Katalog Motor Ayarları</h3>
        <form method="post">
            <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
            <input type="hidden" name="action" value="catalog_save_settings">
            <div class="form-grid">
                <div>
                    <label>İstek Gecikmesi (ms)</label>
                    <input type="number" name="delay_ms" value="<?= (int) $cSettings['delay_ms'] ?>" min="100" max="5000">
                </div>
                <div>
                    <label>Rastgele Jitter (ms)</label>
                    <input type="number" name="jitter_ms" value="<?= (int) $cSettings['jitter_ms'] ?>" min="0" max="3000">
                </div>
                <div>
                    <label>Dakikalık Max İstek (RPM)</label>
                    <input type="number" name="max_rpm" value="<?= (int) ($cSettings['max_rpm'] ?? 25) ?>" min="5" max="120">
                </div>
                <div>
                    <label>Her N İstekte Mola</label>
                    <input type="number" name="pause_every" value="<?= (int) ($cSettings['pause_every'] ?? 20) ?>" min="0" max="200">
                </div>
                <div>
                    <label>Mola Süresi (sn)</label>
                    <input type="number" name="pause_sec" value="<?= (int) ($cSettings['pause_sec'] ?? 10) ?>" min="0" max="120">
                </div>
                <div>
                    <label>429 Soğuma Süresi (sn)</label>
                    <input type="number" name="cooldown_sec" value="<?= (int) ($cSettings['cooldown_sec'] ?? 60) ?>" min="15" max="600">
                </div>
                <div>
                    <label>Timeout (sn)</label>
                    <input type="number" name="timeout_sec" value="<?= (int) $cSettings['timeout_sec'] ?>" min="8" max="60">
                </div>
                <div>
                    <label>KDV Oranı (%)</label>
                    <input type="number" step="0.5" name="vat_rate" value="<?= (float) $cSettings['vat_rate'] ?>" min="0" max="40">
                </div>
                <div>
                    <label>WebP Kalitesi (50-95)</label>
                    <input type="number" name="webp_quality" value="<?= (int) $cSettings['webp_quality'] ?>" min="50" max="95">
                </div>
                <div>
                    <label>Max Görsel Genişliği (px)</label>
                    <input type="number" name="max_image_width" value="<?= (int) $cSettings['max_image_width'] ?>" min="400" max="2400">
                </div>
                <div>
                    <label>Proxy URL (Opsiyonel)</label>
                    <input type="text" name="proxy_url" value="<?= crm_e((string) $cSettings['proxy_url']) ?>" placeholder="http://ip:port">
                </div>
                <div>
                    <label>Proxy Kimlik (user:pass)</label>
                    <input type="text" name="proxy_auth" value="<?= crm_e((string) $cSettings['proxy_auth']) ?>" placeholder="user:pass">
                </div>
            </div>
            <div style="margin-top:10px;display:flex;justify-content:space-between;align-items:center">
                <label style="font-size:13px;display:inline-flex;align-items:center;gap:6px;margin:0">
                    <input type="checkbox" name="webp_enabled" value="1" <?= !empty($cSettings['webp_enabled']) ? 'checked' : '' ?>> Görselleri WebP'ye dönüştür
                </label>
                <button type="submit" class="btn btn-sm">Ayarları Kaydet</button>
            </div>
        </form>

        <?php if (!empty($recentRuns)): ?>
            <h3 style="margin-top:18px">Son Motor Çalışmaları</h3>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Tür</th><th>Durum</th><th>Özet</th><th>Tarih</th></tr></thead>
                    <tbody>
                    <?php foreach ($recentRuns as $run): ?>
                        <tr>
                            <td><span class="badge b-blue"><?= crm_e((string) $run['run_type']) ?></span></td>
                            <td><span class="badge <?= $run['status'] === 'completed' ? 'b-green' : 'b-yellow' ?>"><?= crm_e((string) $run['status']) ?></span></td>
                            <td style="font-size:12px"><?= crm_e((string) $run['summary']) ?></td>
                            <td style="font-size:11px;color:var(--muted)"><?= crm_e((string) $run['started_at']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- 5. Merkezi Ürün Havuzu Önizleme -->
<div class="card" style="margin-top:16px">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px">
        <h3 style="margin:0">Merkezi Ürün Havuzu (Toplam <?= number_format((int) $cStats['products']) ?> Ürün)</h3>
        <form method="get" style="margin:0;display:flex;gap:6px">
            <input type="hidden" name="page" value="catalog_hub">
            <input type="text" name="q" value="<?= crm_e($prodSearch) ?>" placeholder="SKU, marka veya ürün adı ara..." style="width:240px">
            <button type="submit" class="btn btn-sm btn-outline">Ara</button>
        </form>
    </div>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Görsel</th><th>Marka / SKU</th><th>Normalize Başlık &amp; Kategori</th><th>OEM / Uyumlu</th><th>Net / Brüt Fiyat</th><th>Stok</th><th>İşlem</th></tr></thead>
            <tbody>
            <?php if (empty($recentProducts)): ?>
                <tr><td colspan="7" style="color:var(--muted);text-align:center">Merkezi havuzda henüz ürün yok. Yukarıdan marka/seri seçip kuyruğa ekleyebilir veya CLI worker çalıştırabilirsiniz.</td></tr>
            <?php endif; ?>
            <?php foreach ($recentProducts as $rp): ?>
                <?php
                $imgs = json_decode((string) ($rp['local_images_json'] ?? '[]'), true) ?: [];
                $thumb = !empty($imgs[0]) ? $imgs[0] : '';
                ?>
                <tr>
                    <td>
                        <?php if ($thumb !== ''): ?>
                            <img src="<?= crm_e($thumb) ?>" alt="" style="width:44px;height:44px;object-fit:contain;border-radius:6px;border:1px solid var(--border);background:#fff">
                        <?php else: ?>
                            <span style="color:var(--muted);font-size:11px">-</span>
                        <?php endif; ?>
                    </td>
                    <td><strong><?= crm_e((string) $rp['brand_name']) ?></strong><br><code class="mono"><?= crm_e((string) $rp['source_sku']) ?></code></td>
                    <td>
                        <a href="<?= crm_e(crm_url('page=catalog_product&id=' . (int) $rp['id'])) ?>" style="font-weight:600;font-size:13px;color:var(--text);text-decoration:none"><?= crm_e((string) $rp['normalized_title']) ?></a>
                        <div style="font-size:11px;color:var(--muted)"><?= crm_e((string) $rp['main_category']) ?> &rsaquo; <?= crm_e((string) $rp['sub_category']) ?></div>
                    </td>
                    <td style="font-size:12px">
                        <span class="badge b-blue"><?= (int) $rp['oem_count'] ?> OEM</span>
                        <span class="badge b-green"><?= (int) $rp['fit_count'] ?> Araç</span>
                    </td>
                    <td style="font-size:12px">
                        <div><?= number_format((float) $rp['source_price_net'], 2, ',', '.') ?> ₺</div>
                        <div style="color:var(--muted)">Brüt: <?= number_format((float) $rp['source_price_gross'], 2, ',', '.') ?> ₺</div>
                    </td>
                    <td>
                        <span class="badge <?= !empty($rp['source_in_stock']) ? 'b-green' : 'b-red' ?>"><?= !empty($rp['source_in_stock']) ? 'Stokta' : 'Yok' ?></span>
                    </td>
                    <td>
                        <a href="<?= crm_e(crm_url('page=catalog_product&id=' . (int) $rp['id'])) ?>" class="btn btn-sm btn-outline">İncele / Düzenle &rarr;</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
