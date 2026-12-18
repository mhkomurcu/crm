<?php

declare(strict_types=1);

require_once __DIR__ . '/CatalogSettings.php';
require_once __DIR__ . '/CatalogSeoService.php';
require_once __DIR__ . '/CatalogSourceClient.php';

/**
 * Pure HTML + JSON-LD parser for automotive part detail pages (CRM Central Catalog).
 */
class CatalogParserService
{
    public function parse(string $html, array $queueMeta, CatalogSourceClient $client, bool $fetchRelations = true): ?array
    {
        $jsonLd = [];
        $breadcrumb = [];
        if (preg_match_all('/<script type="application\/ld\+json"[^>]*>(.*?)<\/script>/is', $html, $ldMatches)) {
            foreach ($ldMatches[1] as $rawLd) {
                $decoded = json_decode(trim($rawLd), true);
                if (!is_array($decoded)) {
                    continue;
                }
                if (($decoded['@type'] ?? '') === 'Product') {
                    $jsonLd = $decoded;
                } elseif (($decoded['@type'] ?? '') === 'BreadcrumbList') {
                    $breadcrumb = $decoded['itemListElement'] ?? [];
                }
            }
        }

        if (empty($jsonLd) && !str_contains($html, 'stockCodeVal')) {
            return null;
        }

        $rawTitle = trim((string) ($jsonLd['name'] ?? ''));
        if ($rawTitle === '' && preg_match('/<h1[^>]*>(.*?)<\/h1>/is', $html, $hm)) {
            $rawTitle = trim(html_entity_decode(strip_tags($hm[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        if ($rawTitle === '') {
            return null;
        }

        $brand = trim((string) ($jsonLd['brand']['name'] ?? ''));
        if ($brand === '' && preg_match('/Marka:\s*<\/span>\s*<(?:span|div)[^>]*>\s*([^<]+)/is', $html, $bm2)) {
            $brand = trim(html_entity_decode($bm2[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        if (mb_strlen($brand, 'UTF-8') > 45) {
            $brand = '';
        }

        $stockCode = trim((string) ($jsonLd['sku'] ?? $jsonLd['mpn'] ?? ''));
        if ($stockCode === '' && preg_match('/Stok Kodu:\s*<\/span>\s*<(?:span|div)[^>]*>(.*?)<\/(?:span|div)>/is', $html, $skm)) {
            $stockCode = trim(html_entity_decode(strip_tags($skm[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        if ($stockCode === '' && preg_match('/class="stockCodeVal"[^>]*value="([^"]+)"/i', $html, $svm2)) {
            $stockCode = trim($svm2[1]);
        }

        $mainCategory = trim((string) ($queueMeta['main_category'] ?? ''));
        $subCategory = trim((string) ($queueMeta['sub_category'] ?? ''));

        $ldCat = trim((string) ($jsonLd['category'] ?? ''));
        if ($ldCat !== '' && str_contains($ldCat, '/')) {
            $catParts = array_values(array_filter(array_map('trim', explode('/', $ldCat))));
            if (count($catParts) >= 3) {
                $mainCategory = $catParts[1];
                $subCategory = $catParts[2];
            } elseif (count($catParts) === 2) {
                $mainCategory = $catParts[0];
                $subCategory = $catParts[1];
            }
        } elseif (!empty($breadcrumb)) {
            if (!empty($breadcrumb[2]['name'])) {
                $mainCategory = trim((string) $breadcrumb[2]['name']);
            }
            if (!empty($breadcrumb[3]['name'])) {
                $subCategory = trim((string) $breadcrumb[3]['name']);
            }
        }
        if ($mainCategory === '' || mb_strtolower($mainCategory, 'UTF-8') === 'tüm') {
            $mainCategory = 'Yedek Parça';
        }
        if ($subCategory === '') {
            $subCategory = $mainCategory;
        }

        $cfg = CatalogSettings::getAll();
        $vatRate = (float) ($cfg['vat_rate'] ?? 20.0);
        $priceGross = (float) ($jsonLd['offers']['price'] ?? 0);
        $priceNet = ($priceGross > 0 && $vatRate > 0) ? round($priceGross / (1 + ($vatRate / 100)), 2) : round($priceGross, 2);
        $availability = (string) ($jsonLd['offers']['availability'] ?? '');
        $inStock = ($priceGross > 0) && !str_contains(strtolower($availability), 'outofstock');

        $images = [];
        if (is_array($jsonLd['image'] ?? null)) {
            foreach ($jsonLd['image'] as $img) {
                if (is_string($img) && trim($img) !== '') {
                    $images[] = trim($img);
                }
            }
        } elseif (is_string($jsonLd['image'] ?? null) && trim((string) $jsonLd['image']) !== '') {
            $images[] = trim((string) $jsonLd['image']);
        }
        if (empty($images) && preg_match('/<meta property="og:image" content="([^"]+)"/i', $html, $ogm)) {
            $images[] = trim($ogm[1]);
        }

        $supplierDesc = '';
        if (preg_match('/Tedarikçi Açıklaması.*?<div class="info-box-body">(.*?)<\/div>/is', $html, $sm)) {
            $supplierDesc = trim(html_entity_decode(strip_tags($sm[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        $techSpecs = [];
        if (preg_match('/Teknik Bilgiler.*?<ul class="kriter-list">(.*?)<\/ul>/is', $html, $tm)) {
            if (preg_match_all('/<li>\s*<span[^>]*>(.*?)<\/span>\s*<span[^>]*>(.*?)<\/span>\s*<\/li>/is', $tm[1], $rows, PREG_SET_ORDER)) {
                foreach ($rows as $r) {
                    $k = trim(html_entity_decode(strip_tags($r[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                    $v = trim(html_entity_decode(strip_tags($r[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                    if ($k !== '' && $v !== '') {
                        $techSpecs[] = ['name' => $k, 'value' => $v];
                    }
                }
            }
        }

        $oemsRaw = '';
        if (preg_match('/var\s+oems\s*=\s*"([^"]*)"/', $html, $om)) {
            $oemsRaw = $om[1];
        }
        $oems = array_values(array_filter(array_unique(array_map('trim', preg_split('/[|,]+/', $oemsRaw) ?: []))));

        $kod3 = '';
        if (preg_match('/var\s+kod3\s*=\s*"([^"]*)"/', $html, $km)) {
            $kod3 = $km[1];
        }
        $montajYonu = '';
        if (preg_match('/var\s+montajYonu\s*=\s*"([^"]*)"/', $html, $mm)) {
            $montajYonu = $mm[1];
        }
        $subCatSlug = CatalogSeoService::slugify($subCategory);
        if (preg_match('/var\s+subCategorySlug\s*=\s*"([^"]*)"/', $html, $scm)) {
            $subCatSlug = $scm[1];
        }
        $subCatName = $subCategory;
        if (preg_match('/var\s+subCategoryName\s*=\s*"([^"]*)"/', $html, $scnm)) {
            $subCatName = $scnm[1];
        }
        $stockCodeFull = $stockCode;
        if (preg_match('/class="stockCodeVal"[^>]*value="([^"]+)"/i', $html, $svm)) {
            $stockCodeFull = $svm[1];
        }

        $equivalenceGroup = '';
        $vehicles = [];

        if ($fetchRelations) {
            $altRes = $client->getAlternativeBrands([
                'stok_kodu' => $stockCodeFull,
                'subCategoryName' => $subCatName,
                'subCategorySlug' => $subCatSlug,
                'oems' => $oemsRaw,
                'SelectedcarData' => [],
                'kod3' => $kod3,
                'montajYonu' => $montajYonu,
            ]);
            if (!empty($altRes['status']) && is_array($altRes['data'] ?? null)) {
                $firstAlt = reset($altRes['data']);
                if (is_array($firstAlt) && !empty($firstAlt['GRUP_KODU'])) {
                    $equivalenceGroup = (string) $firstAlt['GRUP_KODU'];
                }
            }

            if (preg_match_all('/class="[^"]*\buyumluSelectButtons\b[^"]*"([^>]*)>/is', $html, $bm, PREG_SET_ORDER)) {
                $seenBtn = [];
                foreach ($bm as $btn) {
                    $attrs = $btn[1];
                    $bStok = preg_match('/data-stok="([^"]+)"/i', $attrs, $smStok)
                        ? html_entity_decode($smStok[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
                    $manuId = preg_match('/data-manuid="([^"]+)"/i', $attrs, $smManu) ? trim($smManu[1]) : '';
                    $bMarka = preg_match('/data-manuname="([^"]+)"/i', $attrs, $smName)
                        ? html_entity_decode($smName[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
                    if ($bStok === '' || $manuId === '' || isset($seenBtn[$bStok . '|' . $manuId])) {
                        continue;
                    }
                    $seenBtn[$bStok . '|' . $manuId] = true;
                    $compRes = $client->getCompatibleCars($bStok, $manuId);
                    $carsList = $compRes['data']['cars'] ?? $compRes['data'] ?? [];
                    if (!empty($compRes['status']) && is_array($carsList)) {
                        foreach ($carsList as $carRow) {
                            if (!is_array($carRow)) {
                                continue;
                            }
                            $model = CatalogSeoService::cleanModelName((string) ($carRow['modelName'] ?? $carRow['MODEL_ADI'] ?? $carRow['model'] ?? ''));
                            if ($model === '') {
                                continue;
                            }
                            $vBrand = (string) ($carRow['manuName'] ?? $bMarka);
                            if (stripos($vBrand, 'FIAT') !== false && stripos($model, 'TIPO') !== false && (str_contains($model, '356') || str_contains($model, '357'))) {
                                $model = str_ireplace('TIPO', 'TIPO / EGEA', $model);
                            }
                            if (stripos($vBrand, 'FIAT') !== false && stripos($model, 'QUBO') !== false && stripos($model, 'FIORINO') === false) {
                                $model = str_ireplace('QUBO', 'QUBO / FIORINO', $model);
                            }
                            $yStart = !empty($carRow['yearFromNum']) ? (int) $carRow['yearFromNum'] : null;
                            $yEnd = !empty($carRow['yearToNum']) ? (int) $carRow['yearToNum'] : null;
                            if ($yStart === null) {
                                $yFromRaw = (string) ($carRow['yearOfConstrFrom'] ?? '');
                                $yStart = (strlen($yFromRaw) >= 4 && (int) substr($yFromRaw, 0, 4) > 1900) ? (int) substr($yFromRaw, 0, 4) : null;
                            }
                            if ($yEnd === null) {
                                $yToRaw = (string) ($carRow['yearOfConstrTo'] ?? '');
                                $yEnd = (strlen($yToRaw) >= 4 && (int) substr($yToRaw, 0, 4) > 1900) ? (int) substr($yToRaw, 0, 4) : null;
                            }
                            $motorParts = array_filter([
                                (string) ($carRow['typeName'] ?? ''),
                                (string) ($carRow['engine'] ?? ''),
                                !empty($carRow['powerHp']) ? $carRow['powerHp'] . ' Hp' : '',
                                !empty($carRow['powerKw']) ? $carRow['powerKw'] . ' Kw' : '',
                                (string) ($carRow['fuelType'] ?? ''),
                                (string) ($carRow['gearbox'] ?? ''),
                            ]);
                            $vehicles[] = [
                                'ext_car_id' => trim((string) ($carRow['opsCarId'] ?? $carRow['id'] ?? '')),
                                'vehicle_brand' => $vBrand,
                                'vehicle_model' => $model,
                                'year_from' => $yStart,
                                'year_to' => $yEnd,
                                'engine_info' => implode(' - ', $motorParts),
                                'body_type' => (string) ($carRow['constructionType'] ?? ''),
                                'notes' => trim(((string) ($carRow['motorType'] ?? '')) . (!empty($carRow['cylinderCapacityCcm']) ? ' ' . $carRow['cylinderCapacityCcm'] . 'cc' : '')),
                            ];
                        }
                    }
                }
            }
        }

        if ($equivalenceGroup === '' && !empty($oems)) {
            $equivalenceGroup = 'OEM-' . CatalogSeoService::cleanCode($oems[0]);
        }

        return [
            'raw_title' => $rawTitle,
            'supplier_desc' => $supplierDesc,
            'brand_name' => $brand,
            'source_sku' => $stockCode,
            'main_category' => $mainCategory,
            'sub_category' => $subCategory,
            'equivalence_group' => $equivalenceGroup,
            'price_gross' => $priceGross,
            'price_net' => $priceNet,
            'vat_rate' => $vatRate,
            'in_stock' => $inStock ? 1 : 0,
            'images' => $images,
            'tech_specs' => $techSpecs,
            'oems' => $oems,
            'vehicles' => $vehicles,
        ];
    }

    public function parsePriceOnly(string $html): ?array
    {
        if (!preg_match_all('/<script type="application\/ld\+json"[^>]*>(.*?)<\/script>/is', $html, $ldMatches)) {
            return null;
        }
        foreach ($ldMatches[1] as $rawLd) {
            $decoded = json_decode(trim($rawLd), true);
            if (is_array($decoded) && ($decoded['@type'] ?? '') === 'Product') {
                $cfg = CatalogSettings::getAll();
                $vatRate = (float) ($cfg['vat_rate'] ?? 20.0);
                $priceGross = (float) ($decoded['offers']['price'] ?? 0);
                $priceNet = ($priceGross > 0 && $vatRate > 0) ? round($priceGross / (1 + ($vatRate / 100)), 2) : round($priceGross, 2);
                $avail = strtolower((string) ($decoded['offers']['availability'] ?? ''));
                return [
                    'price_gross' => $priceGross,
                    'price_net' => $priceNet,
                    'vat_rate' => $vatRate,
                    'in_stock' => ($priceGross > 0 && !str_contains($avail, 'outofstock')) ? 1 : 0,
                ];
            }
        }
        return null;
    }
}
