<?php
/** @var string $csrf */
require_once __DIR__ . '/CatalogDb.php';

$pid = (int) ($_GET['id'] ?? 0);
$product = $pid > 0 ? CatalogDb::fetch('SELECT * FROM catalog_products WHERE id = :id LIMIT 1', ['id' => $pid]) : null;

if ($product === null) {
    echo '<div class="card"><h3>Ürün Bulunamadı</h3><p style="color:var(--muted)">İstenen merkezi katalog ürünü bulunamadı.</p><a class="btn btn-sm" href="' . crm_e(crm_url('page=catalog_hub')) . '">&larr; Merkezi Kataloğa Dön</a></div>';
    return;
}

$oems = CatalogDb::fetchAll(
    "SELECT * FROM catalog_product_oems WHERE catalog_product_id = :id ORDER BY CASE code_type WHEN 'oem' THEN 1 WHEN 'manufacturer' THEN 2 WHEN 'cross' THEN 3 ELSE 4 END, id ASC",
    ['id' => $pid]
);

if (CatalogDb::isPgSql()) {
    $linkedFitmentTotal = (int) (CatalogDb::fetch(
        'SELECT COALESCE(cardinality(vehicle_ids), 0) AS c FROM catalog_product_fitment_vectors WHERE catalog_product_id = :id',
        ['id' => $pid]
    )['c'] ?? 0);

    $linkedFitments = CatalogDb::fetchAll(
        "SELECT v.id AS fit_id, (fv.fitment_notes ->> v.id::text) AS notes, v.id AS vehicle_id, v.brand, v.series, v.year, v.model_body, v.transmission, v.engine, v.trim_package, v.signature_hash
         FROM catalog_product_fitment_vectors fv
         INNER JOIN catalog_vehicles v ON v.id = ANY(fv.vehicle_ids)
         WHERE fv.catalog_product_id = :id
         ORDER BY v.brand ASC, v.series ASC, v.year DESC, v.model_body ASC
         LIMIT 100",
        ['id' => $pid]
    );
} else {
    $linkedFitmentTotal = (int) (CatalogDb::fetch(
        'SELECT COUNT(*) AS c FROM catalog_product_fitments WHERE catalog_product_id = :id AND catalog_vehicle_id IS NOT NULL',
        ['id' => $pid]
    )['c'] ?? 0);

    $linkedFitments = CatalogDb::fetchAll(
        'SELECT f.id AS fit_id, f.notes, v.id AS vehicle_id, v.brand, v.series, v.year, v.model_body, v.transmission, v.engine, v.trim_package, v.signature_hash
         FROM catalog_product_fitments f
         INNER JOIN catalog_vehicles v ON v.id = f.catalog_vehicle_id
         WHERE f.catalog_product_id = :id
         ORDER BY v.brand ASC, v.series ASC, v.year DESC, v.model_body ASC
         LIMIT 100',
        ['id' => $pid]
    );
}

$parsedFitments = CatalogDb::fetchAll(
    'SELECT * FROM catalog_product_fitments WHERE catalog_product_id = :id AND catalog_vehicle_id IS NULL ORDER BY vehicle_brand ASC, vehicle_model ASC LIMIT 200',
    ['id' => $pid]
);

$specs = json_decode((string) ($product['specs_json'] ?? '[]'), true) ?: [];
$localImages = json_decode((string) ($product['local_images_json'] ?? '[]'), true) ?: [];
$sourceImages = json_decode((string) ($product['images_json'] ?? '[]'), true) ?: [];
?>

<div class="topbar">
    <div>
        <div style="font-size:12px;color:var(--muted);margin-bottom:4px">
            <a href="<?= crm_e(crm_url('page=catalog_hub')) ?>" style="color:var(--primary);text-decoration:none">&larr; Merkezi Katalog &amp; Ürün Havuzu</a>
            &nbsp;/&nbsp; Ürün #<?= $pid ?>
        </div>
        <h2 style="margin:0"><?= crm_e((string) $product['normalized_title']) ?></h2>
        <div style="font-size:12px;color:var(--muted);margin-top:4px">
            <strong><?= crm_e((string) $product['brand_name']) ?></strong>
            &middot; SKU: <code class="mono"><?= crm_e((string) $product['source_sku']) ?></code>
            &middot; Kategori: <strong><?= crm_e((string) $product['main_category']) ?></strong> &rsaquo; <strong><?= crm_e((string) $product['sub_category']) ?></strong>
            &middot; Muadil Grubu: <code class="mono"><?= crm_e((string) ($product['equivalence_group'] ?: '-')) ?></code>
        </div>
    </div>
    <div style="display:flex;gap:8px;align-items:center">
        <a href="<?= crm_e(crm_url('page=catalog_hub')) ?>" class="btn btn-sm btn-outline">&larr; Listeye Dön</a>
    </div>
</div>

<!-- KPI Özet -->
<div class="grid-4" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr))">
    <div class="kpi"><div class="label">Net / Brüt Fiyat</div><div class="val" style="font-size:18px"><?= number_format((float) $product['source_price_net'], 2, ',', '.') ?> / <?= number_format((float) $product['source_price_gross'], 2, ',', '.') ?> ₺</div></div>
    <div class="kpi"><div class="label">OEM / Referans Kodu</div><div class="val" style="color:var(--primary)"><?= count($oems) ?></div></div>
    <div class="kpi"><div class="label">Bağlı Araç Ağacı</div><div class="val" style="color:var(--success)"><?= number_format($linkedFitmentTotal) ?></div></div>
    <div class="kpi"><div class="label">Ek Uyumlu Araç Kaydı</div><div class="val"><?= count($parsedFitments) ?></div></div>
    <div class="kpi"><div class="label">Görsel / Desi</div><div class="val" style="font-size:18px"><?= count($localImages) ?> görsel &middot; <?= number_format((float) $product['desi'], 1) ?> desi</div></div>
</div>

<!-- 1. Ürün Bilgileri, Kategoriler & SEO Düzenleme Formu -->
<div class="card">
    <h3>1. Ürün Bilgileri, Kategoriler &amp; SEO / Açıklamalar</h3>
    <form method="post">
        <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
        <input type="hidden" name="action" value="catalog_save_product">
        <input type="hidden" name="id" value="<?= $pid ?>">

        <div class="form-grid">
            <div style="grid-column:span 2">
                <label>Normalize Ürün Başlığı (Mağazaya Gidecek Başlık) *</label>
                <input type="text" name="normalized_title" value="<?= crm_e((string) $product['normalized_title']) ?>" required>
            </div>
            <div>
                <label>Parça Markası</label>
                <input type="text" name="brand_name" value="<?= crm_e((string) $product['brand_name']) ?>">
            </div>
            <div>
                <label>Üretici Kodu / SKU</label>
                <input type="text" name="source_sku" value="<?= crm_e((string) $product['source_sku']) ?>">
            </div>
            <div>
                <label>Ana Kategori</label>
                <input type="text" name="main_category" value="<?= crm_e((string) $product['main_category']) ?>">
            </div>
            <div>
                <label>Alt Kategori</label>
                <input type="text" name="sub_category" value="<?= crm_e((string) $product['sub_category']) ?>">
            </div>
            <div>
                <label>URL Slug</label>
                <input type="text" name="slug" value="<?= crm_e((string) $product['slug']) ?>">
            </div>
            <div>
                <label>Muadil Grup Kodu</label>
                <input type="text" name="equivalence_group" value="<?= crm_e((string) $product['equivalence_group']) ?>">
            </div>
            <div>
                <label>Net Fiyat (KDV Hariç ₺)</label>
                <input type="number" step="0.01" name="source_price_net" value="<?= number_format((float) $product['source_price_net'], 2, '.', '') ?>">
            </div>
            <div>
                <label>Brüt Fiyat (KDV Dahil ₺)</label>
                <input type="number" step="0.01" name="source_price_gross" value="<?= number_format((float) $product['source_price_gross'], 2, '.', '') ?>">
            </div>
            <div>
                <label>KDV Oranı (%)</label>
                <input type="number" step="0.5" name="vat_rate" value="<?= (float) $product['vat_rate'] ?>">
            </div>
            <div>
                <label>Merkez Stok Durumu</label>
                <select name="source_in_stock">
                    <option value="1" <?= !empty($product['source_in_stock']) ? 'selected' : '' ?>>Stokta Var</option>
                    <option value="0" <?= empty($product['source_in_stock']) ? 'selected' : '' ?>>Stokta Yok</option>
                </select>
            </div>
            <div>
                <label>Desi</label>
                <input type="number" step="0.1" name="desi" value="<?= (float) $product['desi'] ?>">
            </div>
            <div>
                <label>Ağırlık (kg)</label>
                <input type="number" step="0.001" name="weight_kg" value="<?= $product['weight_kg'] !== null ? (string) $product['weight_kg'] : '' ?>">
            </div>
        </div>

        <div style="margin-top:12px;padding:10px 12px;background:#f8fafc;border:1px solid var(--border);border-radius:8px;font-size:12px;color:var(--muted)">
            <div><strong>Kaynaktan Gelen Ham Başlık:</strong> <?= crm_e((string) $product['raw_title']) ?></div>
            <?php if (!empty($product['supplier_desc'])): ?>
                <div style="margin-top:4px"><strong>Tedarikçi Ham Açıklaması:</strong> <?= crm_e((string) $product['supplier_desc']) ?></div>
            <?php endif; ?>
        </div>

        <div class="form-grid" style="margin-top:14px">
            <div style="grid-column:span 2">
                <label>SEO Meta Title</label>
                <input type="text" name="meta_title" value="<?= crm_e((string) ($product['meta_title'] ?? '')) ?>">
            </div>
            <div style="grid-column:span 2">
                <label>SEO Meta Description</label>
                <textarea name="meta_description" rows="2"><?= crm_e((string) ($product['meta_description'] ?? '')) ?></textarea>
            </div>
            <div style="grid-column:span 2">
                <label>Kısa Açıklama</label>
                <textarea name="short_description" rows="2"><?= crm_e((string) ($product['short_description'] ?? '')) ?></textarea>
            </div>
            <div style="grid-column:span 2">
                <label>Etiketler (Tags — Arama &amp; OEM İndeksi)</label>
                <textarea name="tags" rows="2"><?= crm_e((string) ($product['tags'] ?? '')) ?></textarea>
            </div>
            <div style="grid-column:span 2">
                <label>GEO / SEO Zengin HTML Açıklama (`description_html`)</label>
                <textarea name="description_html" rows="8" style="font-family:monospace;font-size:12px"><?= crm_e((string) ($product['description_html'] ?? '')) ?></textarea>
            </div>
        </div>

        <div style="margin-top:14px;display:flex;justify-content:flex-end">
            <button type="submit" class="btn">Değişiklikleri Merkezi Kataloğa Kaydet</button>
        </div>
    </form>
</div>

<!-- 2. Canlı Açıklama Önizleme + Görseller + Teknik Özellikler -->
<div class="grid-2" style="margin-top:16px">
    <div class="card">
        <h3>2. Zengin HTML Açıklama Önizlemesi</h3>
        <div style="border:1px solid var(--border);border-radius:8px;padding:14px;background:#fff;max-height:520px;overflow-y:auto">
            <?= (string) ($product['description_html'] ?? '<span style="color:var(--muted)">Açıklama boş.</span>') ?>
        </div>
    </div>

    <div class="card">
        <h3>3. Ürün Görselleri &amp; Teknik Özellikler</h3>
        <div style="display:flex;flex-wrap:wrap;gap:10px;margin-bottom:14px">
            <?php if (empty($localImages)): ?>
                <span style="color:var(--muted);font-size:13px">Yerel görsel bulunamadı.</span>
            <?php endif; ?>
            <?php foreach ($localImages as $idx => $img): ?>
                <div style="border:1px solid var(--border);border-radius:8px;padding:8px;background:#fff;width:140px;text-align:center">
                    <img src="<?= crm_e((string) $img) ?>" alt="" style="width:120px;height:100px;object-fit:contain">
                    <div style="font-size:10px;color:var(--muted);word-break:break-all;margin-top:4px"><?= crm_e((string) $img) ?></div>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if (!empty($specs)): ?>
            <h4 style="margin:14px 0 8px;font-size:14px">Teknik Özellikler (<?= count($specs) ?>)</h4>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Özellik</th><th>Değer</th></tr></thead>
                    <tbody>
                    <?php foreach ($specs as $sp): ?>
                        <tr>
                            <td><strong><?= crm_e((string) ($sp['name'] ?? '')) ?></strong></td>
                            <td><?= crm_e((string) ($sp['value'] ?? '')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <div style="font-size:12px;color:var(--muted)">Teknik özellik kaydı bulunmuyor.</div>
        <?php endif; ?>
    </div>
</div>

<!-- 3. OEM & Referans Kodları -->
<div class="card" style="margin-top:16px">
    <h3>4. OEM &amp; Üretici Referans Kodları (<?= count($oems) ?>)</h3>
    <form method="post" style="margin-bottom:12px;display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end">
        <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
        <input type="hidden" name="action" value="catalog_add_oem">
        <input type="hidden" name="product_id" value="<?= $pid ?>">
        <div>
            <label style="font-size:11px">OEM / Referans Kodu *</label>
            <input type="text" name="oem_code" required placeholder="Örn: 51986776" style="width:180px">
        </div>
        <div>
            <label style="font-size:11px">Kod Türü</label>
            <select name="code_type" style="width:140px">
                <option value="oem">OEM (Orijinal)</option>
                <option value="manufacturer">Üretici Kodu</option>
                <option value="cross">Muadil (Cross)</option>
            </select>
        </div>
        <div>
            <label style="font-size:11px">Marka</label>
            <input type="text" name="oem_brand" value="<?= crm_e((string) $product['brand_name']) ?>" style="width:150px">
        </div>
        <button type="submit" class="btn btn-sm">+ OEM Ekle</button>
    </form>

    <div class="table-wrap">
        <table>
            <thead><tr><th>OEM Kodu</th><th>Normalize Kod (Arama)</th><th>Tür</th><th>Marka</th><th>İşlem</th></tr></thead>
            <tbody>
            <?php if (empty($oems)): ?>
                <tr><td colspan="5" style="text-align:center;color:var(--muted)">OEM kodu tanımlı değil.</td></tr>
            <?php endif; ?>
            <?php foreach ($oems as $o): ?>
                <tr>
                    <td><strong class="mono"><?= crm_e((string) $o['oem_code']) ?></strong></td>
                    <td><code class="mono"><?= crm_e((string) $o['normalized_oem']) ?></code></td>
                    <td><span class="badge <?= $o['code_type'] === 'oem' ? 'b-green' : 'b-blue' ?>"><?= crm_e((string) $o['code_type']) ?></span></td>
                    <td><?= crm_e((string) $o['oem_brand']) ?></td>
                    <td>
                        <form method="post" style="margin:0" onsubmit="return confirm('Bu OEM kodu silinsin mi?')">
                            <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
                            <input type="hidden" name="action" value="catalog_delete_oem">
                            <input type="hidden" name="product_id" value="<?= $pid ?>">
                            <input type="hidden" name="oem_id" value="<?= (int) $o['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-danger">Sil</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- 4. Araç Ağacı Bağlantıları (catalog_vehicles) -->
<div class="card" style="margin-top:16px">
    <h3>5. Merkezi Araç Ağacına Doğrudan Bağlı Araçlar (<?= number_format($linkedFitmentTotal) ?><?= $linkedFitmentTotal > 100 ? ' — ilk 100 gösteriliyor' : '' ?>)</h3>
    <p style="font-size:12px;color:var(--muted);margin-top:0">Müşteri mağazasına aktarım yapıldığında bu araçlar <code class="mono">signature_hash</code> ile mağazadaki <code class="mono">vehicle_trees</code> ve <code class="mono">product_vehicle_fitments</code> tablolarına birebir bağlanır.</p>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Araç ID</th><th>Marka / Seri</th><th>Yıl</th><th>Kasa / Model</th><th>Şanzıman</th><th>Motor</th><th>Paket / Donanım</th><th>İşlem</th></tr></thead>
            <tbody>
            <?php if (empty($linkedFitments)): ?>
                <tr><td colspan="8" style="text-align:center;color:var(--muted)">Doğrudan araç ağacı bağlantısı yok.</td></tr>
            <?php endif; ?>
            <?php foreach ($linkedFitments as $lf): ?>
                <tr>
                    <td>#<?= (int) $lf['vehicle_id'] ?></td>
                    <td><strong><?= crm_e((string) $lf['brand']) ?></strong> &middot; <?= crm_e((string) $lf['series']) ?></td>
                    <td><span class="badge b-blue"><?= (int) $lf['year'] ?></span></td>
                    <td><?= crm_e((string) $lf['model_body']) ?></td>
                    <td><?= crm_e((string) $lf['transmission']) ?></td>
                    <td><?= crm_e((string) $lf['engine']) ?></td>
                    <td style="font-size:12px;color:var(--muted)"><?= crm_e((string) $lf['trim_package']) ?></td>
                    <td>
                        <form method="post" style="margin:0" onsubmit="return confirm('Bu araç bağlantısı kaldırılsın mı?')">
                            <input type="hidden" name="_csrf" value="<?= crm_e($csrf) ?>">
                            <input type="hidden" name="action" value="catalog_delete_fitment">
                            <input type="hidden" name="product_id" value="<?= $pid ?>">
                            <input type="hidden" name="fit_id" value="<?= (int) $lf['fit_id'] ?>">
                            <button type="submit" class="btn btn-sm btn-danger">Kaldır</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- 5. Kaynaktan Ayrıştırılan Ek Uyumlu Araçlar -->
<?php if (!empty($parsedFitments)): ?>
<div class="card" style="margin-top:16px">
    <h3>6. Kaynak Sayfasından Ayrıştırılan Ek Uyumlu Araçlar (<?= count($parsedFitments) ?>)</h3>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Marka</th><th>Model</th><th>Yıl Aralığı</th><th>Motor</th><th>Kasa</th><th>Not</th></tr></thead>
            <tbody>
            <?php foreach ($parsedFitments as $pf): ?>
                <tr>
                    <td><strong><?= crm_e((string) $pf['vehicle_brand']) ?></strong></td>
                    <td><?= crm_e((string) $pf['vehicle_model']) ?></td>
                    <td><?= $pf['year_from'] ? (int) $pf['year_from'] : '?' ?> - <?= $pf['year_to'] ? (int) $pf['year_to'] : 'Devam' ?></td>
                    <td style="font-size:12px"><?= crm_e((string) $pf['engine_info']) ?></td>
                    <td style="font-size:12px"><?= crm_e((string) $pf['body_type']) ?></td>
                    <td style="font-size:12px;color:var(--muted)"><?= crm_e((string) $pf['notes']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>
