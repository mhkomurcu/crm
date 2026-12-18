<?php

declare(strict_types=1);

require_once __DIR__ . '/CatalogHubService.php';

$fBrand  = trim((string) ($_GET['brand'] ?? ''));
$fSeries = trim((string) ($_GET['series'] ?? ''));
$fYear   = trim((string) ($_GET['year'] ?? ''));
$fQ      = trim((string) ($_GET['q'] ?? ''));
$pgNum   = max(1, (int) ($_GET['p'] ?? 1));
$perPage = 50;
$offset  = ($pgNum - 1) * $perPage;

$brandSummary = CatalogHubService::getCatalogBrandSummary();
$totalAllVehicles = 0;
foreach ($brandSummary as $bs) {
    $totalAllVehicles += (int) $bs['vehicle_count'];
}

$seriesList = $fBrand !== ''
    ? CatalogDb::fetchAll('SELECT series, COUNT(*) AS cnt FROM catalog_vehicles WHERE brand = :b GROUP BY series ORDER BY series ASC', ['b' => $fBrand])
    : [];

$yearList = ($fBrand !== '' && $fSeries !== '')
    ? CatalogDb::fetchAll('SELECT year, COUNT(*) AS cnt FROM catalog_vehicles WHERE brand = :b AND series = :s GROUP BY year ORDER BY year DESC', ['b' => $fBrand, 's' => $fSeries])
    : [];

$where = ['1=1'];
$params = [];
if ($fBrand !== '') {
    $where[] = 'v.brand = :brand';
    $params['brand'] = $fBrand;
}
if ($fSeries !== '') {
    $where[] = 'v.series = :series';
    $params['series'] = $fSeries;
}
if ($fYear !== '' && ctype_digit($fYear)) {
    $where[] = 'v.year = :year';
    $params['year'] = (int) $fYear;
}
if ($fQ !== '') {
    $likeOp = CatalogDb::isPgSql() ? 'ILIKE' : 'LIKE';
    $where[] = "(v.model_body {$likeOp} :q OR v.engine {$likeOp} :q OR v.transmission {$likeOp} :q OR v.trim_package {$likeOp} :q OR v.series {$likeOp} :q)";
    $params['q'] = '%' . $fQ . '%';
}

$whereSql = implode(' AND ', $where);
$totalFiltered = (int) (CatalogDb::fetch("SELECT COUNT(*) AS c FROM catalog_vehicles v WHERE {$whereSql}", $params)['c'] ?? 0);
$totalPages = max(1, (int) ceil($totalFiltered / $perPage));
if ($pgNum > $totalPages) {
    $pgNum = $totalPages;
    $offset = ($pgNum - 1) * $perPage;
}

$partCountExpr = CatalogDb::isPgSql()
    ? 'COALESCE((SELECT COUNT(*) FROM catalog_product_fitment_vectors fv WHERE fv.vehicle_ids @> ARRAY[v.id::int]), 0)'
    : 'COALESCE((SELECT COUNT(*) FROM catalog_product_fitments f WHERE f.catalog_vehicle_id = v.id), 0)';

$vehicles = CatalogDb::fetchAll(
    "SELECT v.id, v.brand, v.series, v.year, v.model_body, v.transmission, v.engine, v.trim_package, v.ext_car_id, v.updated_at,
            {$partCountExpr} AS part_count
     FROM catalog_vehicles v
     WHERE {$whereSql}
     ORDER BY v.brand ASC, v.series ASC, v.year DESC, v.id DESC
     LIMIT {$perPage} OFFSET {$offset}",
    $params
);

$baseQuery = ['page' => 'catalog_vehicles'];
if ($fBrand !== '')  $baseQuery['brand'] = $fBrand;
if ($fSeries !== '') $baseQuery['series'] = $fSeries;
if ($fYear !== '')   $baseQuery['year'] = $fYear;
if ($fQ !== '')      $baseQuery['q'] = $fQ;
?>

<div class="topbar">
    <div>
        <div style="font-size:12px;color:var(--muted);margin-bottom:4px">
            <a href="<?= crm_e(crm_url('page=catalog_hub')) ?>" style="color:var(--primary);text-decoration:none">&larr; Merkezi Katalog &amp; Talepler</a>
            &nbsp;/&nbsp; Merkezi Araç Ağacı
        </div>
        <h2 style="margin:0">Merkezi Araç Ağacı (<?= number_format($totalAllVehicles) ?> Araç · <?= count($brandSummary) ?> Marka)</h2>
    </div>
    <div style="display:flex;gap:8px;align-items:center">
        <a href="<?= crm_e(crm_url('page=catalog_hub')) ?>" class="btn btn-sm">Merkezi Kataloğa Dön</a>
    </div>
</div>

<!-- Marka Özet Kartı -->
<div class="card" style="margin-bottom:16px">
    <h3 style="margin-top:0">Merkezi Katalog Marka Özeti (<?= count($brandSummary) ?> Marka)</h3>
    <div style="display:flex;flex-wrap:wrap;gap:8px">
        <a href="<?= crm_e(crm_url('page=catalog_vehicles')) ?>"
           class="badge <?= $fBrand === '' ? 'b-blue' : '' ?>"
           style="text-decoration:none;padding:6px 12px;font-size:13px">
            Tümü (<?= number_format($totalAllVehicles) ?>)
        </a>
        <?php foreach ($brandSummary as $bs): ?>
            <?php $isActive = ($fBrand === (string) $bs['brand']); ?>
            <a href="<?= crm_e(crm_url('page=catalog_vehicles&brand=' . urlencode((string) $bs['brand']))) ?>"
               class="badge <?= $isActive ? 'b-blue' : 'b-green' ?>"
               style="text-decoration:none;padding:6px 12px;font-size:13px">
                <strong><?= crm_e((string) $bs['brand']) ?></strong>:
                <?= (int) $bs['series_count'] ?> seri ·
                <?= number_format((int) $bs['vehicle_count']) ?> araç ·
                <?= number_format((int) $bs['product_count']) ?> parça
            </a>
        <?php endforeach; ?>
    </div>
</div>

<!-- Filtre Bar -->
<div class="card" style="margin-bottom:16px">
    <form method="get" action="" style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end">
        <input type="hidden" name="page" value="catalog_vehicles">
        <div>
            <label style="display:block;font-size:12px;color:var(--muted);margin-bottom:4px">Marka</label>
            <select name="brand" onchange="this.form.series && (this.form.series.value=''); this.form.year && (this.form.year.value=''); this.form.submit()">
                <option value="">Tüm Markalar</option>
                <?php foreach ($brandSummary as $bs): ?>
                    <option value="<?= crm_e((string) $bs['brand']) ?>" <?= $fBrand === (string) $bs['brand'] ? 'selected' : '' ?>>
                        <?= crm_e((string) $bs['brand']) ?> (<?= number_format((int) $bs['vehicle_count']) ?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label style="display:block;font-size:12px;color:var(--muted);margin-bottom:4px">Seri</label>
            <select name="series" onchange="this.form.year && (this.form.year.value=''); this.form.submit()" <?= $fBrand === '' ? 'disabled' : '' ?>>
                <option value="">Tüm Seriler</option>
                <?php foreach ($seriesList as $sl): ?>
                    <option value="<?= crm_e((string) $sl['series']) ?>" <?= $fSeries === (string) $sl['series'] ? 'selected' : '' ?>>
                        <?= crm_e((string) $sl['series']) ?> (<?= (int) $sl['cnt'] ?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label style="display:block;font-size:12px;color:var(--muted);margin-bottom:4px">Yıl</label>
            <select name="year" onchange="this.form.submit()" <?= $fSeries === '' ? 'disabled' : '' ?>>
                <option value="">Tüm Yıllar</option>
                <?php foreach ($yearList as $yl): ?>
                    <option value="<?= (int) $yl['year'] ?>" <?= (string) $yl['year'] === $fYear ? 'selected' : '' ?>>
                        <?= (int) $yl['year'] ?> (<?= (int) $yl['cnt'] ?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div style="flex:1;min-width:200px">
            <label style="display:block;font-size:12px;color:var(--muted);margin-bottom:4px">Kasa / Motor / Şanzıman / Paket</label>
            <input type="text" name="q" value="<?= crm_e($fQ) ?>" placeholder="Örn: 1.6 TDI, DSG, Sedan, Multijet..." style="width:100%">
        </div>
        <div>
            <button type="submit" class="btn btn-sm">Filtrele</button>
            <a href="<?= crm_e(crm_url('page=catalog_vehicles')) ?>" class="btn btn-sm" style="background:transparent;border:1px solid var(--border);color:var(--text)">Sıfırla</a>
        </div>
    </form>
</div>

<!-- Araç Tablosu -->
<div class="card">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
        <h3 style="margin:0">
            Araç Kayıtları (<?= number_format($totalFiltered) ?> kayıt · Sayfa <?= $pgNum ?> / <?= number_format($totalPages) ?>)
        </h3>
        <span class="mono" style="font-size:12px;color:var(--muted)">PostgreSQL 16 · GIN Vektör</span>
    </div>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Marka</th>
                    <th>Seri</th>
                    <th>Yıl</th>
                    <th>Model / Kasa</th>
                    <th>Şanzıman / Motor / Paket</th>
                    <th>Hazır Parça</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($vehicles)): ?>
                <tr><td colspan="7" style="text-align:center;color:var(--muted);padding:24px">Filtreye uygun araç kaydı bulunamadı.</td></tr>
            <?php endif; ?>
            <?php foreach ($vehicles as $v): ?>
                <tr>
                    <td class="mono" style="font-size:12px;color:var(--muted)">#<?= (int) $v['id'] ?></td>
                    <td><strong><?= crm_e((string) $v['brand']) ?></strong></td>
                    <td><?= crm_e((string) $v['series']) ?></td>
                    <td><span class="badge"><?= (int) $v['year'] ?></span></td>
                    <td><?= crm_e((string) $v['model_body']) ?></td>
                    <td style="font-size:12px;color:var(--muted)">
                        <?= crm_e(implode(' · ', array_filter([(string) $v['transmission'], (string) $v['engine'], (string) $v['trim_package']]))) ?>
                    </td>
                    <td>
                        <?php $pc = (int) $v['part_count']; ?>
                        <span class="badge <?= $pc > 0 ? 'b-green' : '' ?>"><?= number_format($pc) ?></span>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?php if ($totalPages > 1): ?>
        <div style="display:flex;justify-content:space-between;align-items:center;margin-top:14px">
            <div>
                <?php if ($pgNum > 1): ?>
                    <a class="btn btn-sm" href="<?= crm_e(crm_url(http_build_query(array_merge($baseQuery, ['p' => $pgNum - 1])))) ?>">&larr; Önceki</a>
                <?php endif; ?>
            </div>
            <span style="font-size:13px;color:var(--muted)">Sayfa <?= $pgNum ?> / <?= number_format($totalPages) ?></span>
            <div>
                <?php if ($pgNum < $totalPages): ?>
                    <a class="btn btn-sm" href="<?= crm_e(crm_url(http_build_query(array_merge($baseQuery, ['p' => $pgNum + 1])))) ?>">Sonraki &rarr;</a>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>
