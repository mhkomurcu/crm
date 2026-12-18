<?php

declare(strict_types=1);

require_once __DIR__ . '/CatalogDb.php';

/**
 * Database-backed SEO / GEO Dictionary & Automotive Text Normalizer for weticaret_catalog.
 */
class CatalogSeoService
{
    private static ?array $wordDict = null;
    private static ?array $regexRules = null;

    private const FOLD_MAP = [
        'ç' => 'c', 'Ç' => 'c', 'ğ' => 'g', 'Ğ' => 'g',
        'ı' => 'i', 'I' => 'i', 'İ' => 'i', 'ö' => 'o', 'Ö' => 'o',
        'ş' => 's', 'Ş' => 's', 'ü' => 'u', 'Ü' => 'u',
    ];

    public static function ensureSeeded(bool $forceRestore = false): int
    {
        CatalogDb::pdo();
        if (!$forceRestore) {
            $cnt = (int) (CatalogDb::fetch('SELECT COUNT(*) AS c FROM catalog_seo_dictionary')['c'] ?? 0);
            if ($cnt > 0) {
                return 0;
            }
        }

        $now = date('Y-m-d H:i:s');
        $inserted = 0;

        $rows = [];
        foreach (self::defaultRegexRules() as $pattern => $replacement) {
            $rows[] = ['rule_type' => 'regex', 'source_key' => $pattern, 'replacement' => $replacement, 'priority' => 50, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now];
        }
        foreach (self::defaultWordDictionary() as $k => $v) {
            $rows[] = ['rule_type' => 'word', 'source_key' => $k, 'replacement' => $v, 'priority' => 100, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now];
        }
        $inserted = CatalogDb::bulkInsert(
            'catalog_seo_dictionary',
            ['rule_type', 'source_key', 'replacement', 'priority', 'is_active', 'created_at', 'updated_at'],
            $rows,
            true,
            250
        );

        self::clearCache();
        return $inserted;
    }

    public static function clearCache(): void
    {
        self::$wordDict = null;
        self::$regexRules = null;
    }

    private static function loadRules(): void
    {
        if (self::$wordDict !== null && self::$regexRules !== null) {
            return;
        }
        self::ensureSeeded();
        $rows = CatalogDb::fetchAll(
            'SELECT rule_type, source_key, replacement FROM catalog_seo_dictionary WHERE is_active = 1 ORDER BY priority ASC, id ASC'
        );
        self::$wordDict = [];
        self::$regexRules = [];
        foreach ($rows as $row) {
            if ((string) $row['rule_type'] === 'regex') {
                self::$regexRules[(string) $row['source_key']] = (string) $row['replacement'];
            } else {
                self::$wordDict[self::foldWord((string) $row['source_key'])] = (string) $row['replacement'];
            }
        }
    }

    public static function foldWord(string $word): string
    {
        return mb_strtolower(strtr(trim($word), self::FOLD_MAP), 'UTF-8');
    }

    public static function slugify(string $text, int $maxLen = 175): string
    {
        $text = strtr($text, self::FOLD_MAP);
        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace('/[^a-z0-9]+/u', '-', $text) ?? '';
        $slug = trim($text, '-');
        if ($maxLen > 0 && strlen($slug) > $maxLen) {
            $slug = rtrim(substr($slug, 0, $maxLen), '-');
        }
        return $slug;
    }

    public static function cleanCode(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    }

    public static function cleanModelName(string $model): string
    {
        $model = preg_replace('/[_\s]+(?=[,)\s]|$)/u', '', $model) ?? $model;
        $model = preg_replace('/\s*,\s*/u', ', ', $model) ?? $model;
        $model = preg_replace('/\(\s+/u', '(', $model) ?? $model;
        $model = preg_replace('/\s+\)/u', ')', $model) ?? $model;
        return trim(preg_replace('/\s+/u', ' ', $model) ?? $model);
    }

    public static function normalizeText(string $text): string
    {
        self::loadRules();
        $text = str_replace("\u{0307}", '', $text);
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($text === '') {
            return '';
        }

        $text = preg_replace('/\s*:\s*/u', ' ', $text) ?? $text;
        $text = preg_replace('/\s*=\s*>\s*/u', ' ', $text) ?? $text;
        $text = preg_replace('/\s*>\s*/u', ' ', $text) ?? $text;
        $text = preg_replace('/,(?=\p{L})/u', ', ', $text) ?? $text;
        $text = preg_replace('/(?<=\p{L})\.(?=\p{L})/u', '. ', $text) ?? $text;
        $text = preg_replace('/\s*\/\s*/u', ' / ', $text) ?? $text;
        $text = preg_replace('/(?<!\d)-(?!\d)(?<=[\s\)\p{Ll}]-)/u', ' - ', $text) ?? $text;
        $text = preg_replace('/(\s*-\s*){2,}/u', ' - ', $text) ?? $text;
        $text = preg_replace('/\s*-\s*$/u', '', $text) ?? $text;

        foreach (self::$regexRules ?? [] as $pattern => $replacement) {
            $res = @preg_replace($pattern, $replacement, $text);
            if (is_string($res)) {
                $text = $res;
            }
        }

        while (preg_match('/(\d)\.(\d)\.(\d)\s+\.(\d)/u', $text)) {
            $text = preg_replace('/(\d)\.(\d)\.(\d)\s+\.(\d)/u', '$1.$2 $3.$4', $text) ?? $text;
        }
        $text = preg_replace('/\b([1-5]\.[0-9])(Jtdm|Jtd|Mjt|Mtj|Cdti|Cdtı|Hdi|Hd[ıi]|Tdci)\b/ui', '$1 $2', $text) ?? $text;
        $text = preg_replace('/(?<!\.)\b([1-5])\s+([0-9])([A-Za-z]{1,4})?(?!\.)\b/u', '$1.$2 $3', $text) ?? $text;
        $text = preg_replace('/\b([1-5]\.[0-9])\s+(?=[,\/\s]|$)/u', '$1 ', $text) ?? $text;

        $dict = self::$wordDict ?? [];
        $text = preg_replace_callback('/\b[\p{L}]+\b/u', static function (array $m) use ($dict): string {
            $word = $m[0];
            $folded = self::foldWord($word);
            return $dict[$folded] ?? $word;
        }, $text) ?? $text;

        $text = preg_replace('/\b([\p{L}]{2,})\s+\1\b/ui', '$1', $text) ?? $text;
        $text = preg_replace('/\b([0-9]{1,2})v\b/ui', '$1V', $text) ?? $text;

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    public static function buildSmartTitle(string $rawTitle, string $supplierDesc, string $brand, string $stockCode): string
    {
        $rawTitleNorm = self::normalizeText($rawTitle);
        $supplierNorm = self::normalizeText($supplierDesc);

        if ($supplierNorm !== '') {
            if (str_contains($supplierNorm, '|')) {
                $parts = array_values(array_filter(array_map('trim', explode('|', $supplierNorm))));
                $candidate = (string) (end($parts) ?: '');
            } else {
                $candidate = $supplierNorm;
            }

            if (mb_strlen($candidate, 'UTF-8') >= 12) {
                $candidate = rtrim($candidate, " \t\n\r\0\x0B-");
                $hasBrand = $brand !== '' && stripos($candidate, $brand) !== false;
                $cleanStock = self::cleanCode($stockCode);
                $hasCode = $cleanStock !== '' && stripos(self::cleanCode($candidate), $cleanStock) !== false;

                $suffix = [];
                if (!$hasBrand && $brand !== '') {
                    $suffix[] = $brand;
                }
                if (!$hasCode && $stockCode !== '') {
                    $suffix[] = $stockCode;
                }
                return $suffix ? ($candidate . ' - ' . implode(' ', $suffix)) : $candidate;
            }
        }

        return $rawTitleNorm !== '' ? $rawTitleNorm : trim($rawTitle);
    }

    public static function estimateDesiAndWeight(array $techSpecs, string $categoryName): array
    {
        $kg = null;
        foreach ($techSpecs as $spec) {
            $name = mb_strtolower((string) ($spec['name'] ?? ''), 'UTF-8');
            $val = (string) ($spec['value'] ?? '');
            if (str_contains($name, 'ağırlık') || str_contains($name, 'agirlik') || str_contains($name, 'weight')) {
                if (preg_match('/([0-9]+(?:[.,][0-9]+)?)/', $val, $m)) {
                    $num = (float) str_replace(',', '.', $m[1]);
                    $kg = (str_contains($name, '[g]') || str_contains($val, ' g')) ? ($num / 1000.0) : $num;
                    break;
                }
            }
        }

        if ($kg !== null && $kg > 0) {
            return ['desi' => (float) max(1, (int) ceil($kg)), 'weight_kg' => round($kg, 3)];
        }

        $cat = mb_strtolower($categoryName, 'UTF-8');
        $map = [
            'tampon' => 25, 'kaput' => 30, 'çamurluk' => 18, 'akü' => 15, 'radyatör' => 10,
            'fren disk balata' => 2, 'fren disk ayna' => 8, 'fren disk' => 8, 'debriyaj seti' => 7,
            'aks' => 7, 'amortisör' => 5, 'salıncak' => 4, 'far' => 5, 'stop' => 4,
            'filtre' => 1, 'buji' => 1, 'sensör' => 1,
        ];
        foreach ($map as $kw => $d) {
            if (str_contains($cat, $kw)) {
                return ['desi' => (float) $d, 'weight_kg' => null];
            }
        }

        return ['desi' => 2.0, 'weight_kg' => null];
    }

    public static function buildTags(array $data): string
    {
        $tags = [];
        $push = static function (string $val) use (&$tags): void {
            $val = trim(preg_replace('/\s+/u', ' ', $val) ?? '');
            if ($val !== '') {
                $tags[mb_strtolower($val, 'UTF-8')] = $val;
            }
        };

        $stockCode = (string) ($data['stock_code'] ?? '');
        $brand = (string) ($data['brand'] ?? '');
        $push($stockCode);
        $cleanStock = self::cleanCode($stockCode);
        if ($cleanStock !== '' && $cleanStock !== $stockCode) {
            $push($cleanStock);
        }
        $push($brand);
        if ($brand !== '' && $stockCode !== '') {
            $push($brand . ' ' . $stockCode);
        }

        foreach (($data['oems'] ?? []) as $oem) {
            $push((string) $oem);
            $cleanOem = self::cleanCode((string) $oem);
            if ($cleanOem !== '' && $cleanOem !== $oem) {
                $push($cleanOem);
            }
        }

        $push((string) ($data['raw_title'] ?? ''));
        $push((string) ($data['smart_title'] ?? ''));
        $push((string) ($data['category'] ?? ''));

        $vehicleCount = 0;
        foreach (($data['vehicles'] ?? []) as $v) {
            $label = trim(($v['vehicle_brand'] ?? '') . ' ' . ($v['vehicle_model'] ?? ''));
            if ($label !== '') {
                $push($label);
                if (++$vehicleCount >= 12) {
                    break;
                }
            }
        }

        return implode(', ', array_values($tags));
    }

    public static function buildShortDescription(array $data): string
    {
        $brand = trim((string) ($data['brand'] ?? ''));
        $stock = trim((string) ($data['stock_code'] ?? ''));
        $cat = trim((string) ($data['category'] ?? ''));
        $title = trim((string) ($data['smart_title'] ?? ''));

        $lines = [trim("{$brand} marka {$stock} stok kodlu {$cat} parçası: {$title}.")];

        if (!empty($data['oems'])) {
            $slice = array_slice($data['oems'], 0, 5);
            $lines[] = 'OEM Referansları: ' . implode(', ', $slice) . (count($data['oems']) > 5 ? ' ve daha fazlası' : '') . '.';
        }

        if (!empty($data['vehicles'])) {
            $labels = [];
            foreach ($data['vehicles'] as $v) {
                $lbl = trim(($v['vehicle_brand'] ?? '') . ' ' . ($v['vehicle_model'] ?? ''));
                if ($lbl !== '') {
                    $labels[$lbl] = $lbl;
                }
                if (count($labels) >= 3) {
                    break;
                }
            }
            if (!empty($labels)) {
                $lines[] = 'Başlıca uyumlu araçlar: ' . implode(', ', $labels) . '.';
            }
        }

        return implode(' ', $lines);
    }

    public static function buildMetaTitle(string $smartTitle, string $brand, string $stockCode): string
    {
        $base = $smartTitle;
        if ($brand !== '' && stripos($base, $brand) === false) {
            $base .= ' | ' . $brand;
        }
        if ($stockCode !== '' && stripos(self::cleanCode($base), self::cleanCode($stockCode)) === false) {
            $base .= ' ' . $stockCode;
        }
        return mb_substr($base, 0, 160, 'UTF-8');
    }

    public static function buildMetaDescription(array $data): string
    {
        $parts = [trim(($data['brand'] ?? '') . ' ' . ($data['stock_code'] ?? '') . ' ' . ($data['smart_title'] ?? ''))];
        if (!empty($data['oems'])) {
            $parts[] = 'OEM: ' . implode(', ', array_slice($data['oems'], 0, 4));
        }
        if (!empty($data['vehicles'])) {
            $labels = [];
            foreach (array_slice($data['vehicles'], 0, 3) as $v) {
                $labels[] = trim(($v['vehicle_brand'] ?? '') . ' ' . ($v['vehicle_model'] ?? ''));
            }
            $parts[] = 'Uyumlu Araçlar: ' . implode(', ', array_unique(array_filter($labels)));
        }
        return mb_substr(trim(implode('. ', array_filter($parts))), 0, 290, 'UTF-8');
    }

    public static function buildGeoHtmlDescription(array $data): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $html = '<div class="wt-geo-description" style="font-family:inherit;line-height:1.6;color:#2d3748;">';
        $html .= '<div style="background:#f8fafc;border:1px solid #e2e8f0;border-left:4px solid #0284c7;border-radius:8px;padding:16px 20px;margin-bottom:20px;">';
        $html .= '<h2 style="font-size:1.15rem;font-weight:700;margin:0 0 8px 0;color:#1a202c;">' . $e((string) ($data['smart_title'] ?? '')) . '</h2>';
        $html .= '<p style="margin:0 0 10px 0;font-size:0.95rem;color:#4a5568;"><strong>' . $e((string) ($data['brand'] ?? '')) . '</strong> marka, <strong>' . $e((string) ($data['stock_code'] ?? '')) . '</strong> üretici kodlu <strong>' . $e((string) ($data['category'] ?? '')) . '</strong> ürünüdür.</p>';
        $html .= '<div style="display:flex;flex-wrap:wrap;gap:8px;font-size:0.82rem;">';
        $html .= '<span style="background:#edf2f7;color:#2d3748;padding:4px 10px;border-radius:999px;"><strong>Marka:</strong> ' . $e((string) ($data['brand'] ?? '')) . '</span>';
        $html .= '<span style="background:#edf2f7;color:#2d3748;padding:4px 10px;border-radius:999px;"><strong>Üretici Kodu:</strong> ' . $e((string) ($data['stock_code'] ?? '')) . '</span>';
        $html .= '<span style="background:#edf2f7;color:#2d3748;padding:4px 10px;border-radius:999px;"><strong>Kategori:</strong> ' . $e((string) ($data['category'] ?? '')) . '</span>';
        $html .= '</div></div>';

        if (!empty($data['tech_specs'])) {
            $html .= '<div style="margin-bottom:20px;"><h3 style="font-size:1rem;font-weight:700;margin:0 0 10px 0;color:#1a202c;border-bottom:2px solid #edf2f7;padding-bottom:6px;">Teknik Özellikler</h3>';
            $html .= '<table style="width:100%;border-collapse:collapse;font-size:0.92rem;border:1px solid #e2e8f0;"><tbody>';
            foreach ($data['tech_specs'] as $i => $spec) {
                $bg = ($i % 2 === 0) ? '#ffffff' : '#f8fafc';
                $html .= '<tr style="background:' . $bg . ';border-bottom:1px solid #e2e8f0;">';
                $html .= '<th style="width:38%;text-align:left;padding:9px 14px;font-weight:600;color:#4a5568;background:#f1f5f9;">' . $e((string) ($spec['name'] ?? '')) . '</th>';
                $html .= '<td style="padding:9px 14px;color:#1a202c;">' . $e((string) ($spec['value'] ?? '')) . '</td>';
                $html .= '</tr>';
            }
            $html .= '</tbody></table></div>';
        }

        if (!empty($data['oems'])) {
            $html .= '<div style="margin-bottom:20px;"><h3 style="font-size:1rem;font-weight:700;margin:0 0 10px 0;color:#1a202c;border-bottom:2px solid #edf2f7;padding-bottom:6px;">OEM Referans Kodları</h3>';
            $html .= '<ul style="list-style:none;padding:0;margin:0;display:flex;flex-wrap:wrap;gap:6px;">';
            foreach ($data['oems'] as $oem) {
                $html .= '<li style="background:#f1f5f9;border:1px solid #cbd5e1;color:#1e293b;padding:4px 10px;border-radius:6px;font-family:monospace;font-size:0.86rem;font-weight:600;">' . $e((string) $oem) . '</li>';
            }
            $html .= '</ul></div>';
        }

        if (!empty($data['vehicles'])) {
            $html .= '<div style="margin-bottom:20px;"><h3 style="font-size:1rem;font-weight:700;margin:0 0 10px 0;color:#1a202c;border-bottom:2px solid #edf2f7;padding-bottom:6px;">Uyumlu Araç Özeti</h3>';
            $html .= '<ul style="list-style:none;padding:0;margin:0;display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:6px;font-size:0.88rem;">';
            $shown = [];
            foreach ($data['vehicles'] as $v) {
                $line = trim(($v['vehicle_brand'] ?? '') . ' ' . ($v['vehicle_model'] ?? '') . (!empty($v['engine_info']) ? ' - ' . $v['engine_info'] : ''));
                if ($line !== '' && !isset($shown[$line])) {
                    $shown[$line] = true;
                    $html .= '<li style="background:#f8fafc;border:1px solid #e2e8f0;padding:6px 10px;border-radius:6px;color:#334155;">' . $e($line) . '</li>';
                    if (count($shown) >= 12) {
                        break;
                    }
                }
            }
            $html .= '</ul></div>';
        }

        $html .= '</div>';
        return $html;
    }

    public static function defaultRegexRules(): array
    {
        return [
            '/\bF\.?\s*(Egea|Linea|Lınea|Fiorino|Fıorıno|Doblo|Punto|Albea|Palio)\b/ui' => 'Fiat $1',
            '/\bTm\.?\s*Tk\.?\s*/ui' => 'Tamir Takımı ',
            '/\bIıı\b/u' => 'III',
            '/\bIı\b/u' => 'II',
            '/\bIi\b/u' => 'II',
            '/\bIv\b/u' => 'IV',
            '/\bVı\b/u' => 'VI',
            '/\bGtı\b/ui' => 'GTI',
            '/\bCdı\b/ui' => 'CDI',
            '/\bCdtı\b/ui' => 'CDTI',
            '/\bTdcı\b/ui' => 'TDCI',
            '/\bHd[ıi]\b/ui' => 'HDI',
            '/\bDc[ıi]\b/ui' => 'DCI',
            '/\bDt[ıi]\b/ui' => 'DTI',
            '/\bTd[ıi]\b/ui' => 'TDI',
            '/\bCrd\b/ui' => 'CRD',
            '/\bLpg\b/ui' => 'LPG',
            '/\bMtj\b/ui' => 'Multijet',
            '/\bMjet\b/ui' => 'Multijet',
            '/\bIvecoda[ıi]ly\b/ui' => 'Iveco Daily',
        ];
    }

    public static function defaultWordDictionary(): array
    {
        return [
            'yag' => 'Yağ', 'yakit' => 'Yakıt', 'hava' => 'Hava', 'polen' => 'Polen', 'kabin' => 'Kabin',
            'filtre' => 'Filtre', 'filtresi' => 'Filtresi', 'filtreli' => 'Filtreli', 'filitresi' => 'Filtresi', 'fltres' => 'Filtresi',
            'sensor' => 'Sensör', 'sensoru' => 'Sensörü', 'sensorsuz' => 'Sensörsüz', 'sen' => 'Sensör',
            'hiz' => 'Hız', 'abs' => 'ABS', 'absli' => "ABS'li",
            'disk' => 'Disk', 'diski' => 'Diski', 'balata' => 'Balata', 'balatasi' => 'Balatası',
            'fren' => 'Fren', 'on' => 'Ön', 'arka' => 'Arka', 'sag' => 'Sağ', 'sol' => 'Sol',
            'ic' => 'İç', 'ici' => 'İçi', 'dis' => 'Dış', 'cap' => 'Çap', 'capi' => 'Çapı',
            'kalinlik' => 'Kalınlık', 'genislik' => 'Genişlik', 'yukseklik' => 'Yükseklik',
            'havali' => 'Havalı', 'ikaz' => 'İkaz', 'ikazli' => 'İkazlı',
            'kablolu' => 'Kablolu', 'kablosuz' => 'Kablosuz', 'fissiz' => 'Fişsiz', 'fisli' => 'Fişli',
            'tamir' => 'Tamir', 'takim' => 'Takım', 'takimi' => 'Takımı', 'seti' => 'Seti',
            'sekman' => 'Sekman', 'sekmani' => 'Sekmanı', 'simli' => 'Şimli', 'shimli' => 'Şimli',
            'rulman' => 'Rulman', 'rulmani' => 'Rulmanı', 'porya' => 'Porya', 'aks' => 'Aks',
            'salincak' => 'Salıncak', 'amortisor' => 'Amortisör', 'rot' => 'Rot', 'basi' => 'Başı',
            'kutu' => 'Kutu', 'adet' => 'Adet', 'fiyat' => 'Fiyat', 'fiyati' => 'Fiyatı',
            'orjinal' => 'Orijinal', 'orijinal' => 'Orijinal', 'muadil' => 'Muadil',
            'yeni' => 'Yeni', 'eski' => 'Eski', 'kucuk' => 'Küçük', 'buyuk' => 'Büyük', 'tip' => 'Tip',
            'sanziman' => 'Şanzıman', 'duz' => 'Düz', 'otomatik' => 'Otomatik', 'manuel' => 'Manuel',
            'benzin' => 'Benzin', 'benzinli' => 'Benzinli', 'dizel' => 'Dizel', 'hibrit' => 'Hibrit', 'elektrik' => 'Elektrik',
            'kasa' => 'Kasa', 'kapak' => 'Kapak', 'kapagi' => 'Kapağı', 'contali' => 'Contalı',
            'ust' => 'Üst', 'alt' => 'Alt', 'merkez' => 'Merkez', 'merkezi' => 'Merkezi',
            'antifriz' => 'Antifriz', 'antifiriz' => 'Antifriz', 'spreyi' => 'Spreyi',
            'kompresor' => 'Kompresör', 'kompresoru' => 'Kompresörü', 'kompressor' => 'Kompresör',
            'radyator' => 'Radyatör', 'radyatoru' => 'Radyatörü', 'devirdaim' => 'Devirdaim', 'suportu' => 'Suportu',
            'pompa' => 'Pompa', 'pompasi' => 'Pompası', 'pompasai' => 'Pompası',
            'depo' => 'Depo', 'deposu' => 'Deposu', 'samandira' => 'Şamandıra', 'samandirasi' => 'Şamandırası',
            'termostat' => 'Termostat', 'termostati' => 'Termostatı', 'fan' => 'Fan', 'fani' => 'Fanı',
            'hortum' => 'Hortum', 'hortumu' => 'Hortumu', 'karter' => 'Karter', 'karteri' => 'Karteri',
            'gergi' => 'Gergi', 'zncr' => 'Zincir', 'zincir' => 'Zincir', 'zinciri' => 'Zinciri',
            'eksantrik' => 'Eksantrik', 'debriyaj' => 'Debriyaj', 'disli' => 'Dişli', 'dislisi' => 'Dişlisi',
            'mili' => 'Mili', 'mil' => 'Mil', 'egsoz' => 'Egzoz', 'egzoz' => 'Egzoz', 'egzost' => 'Egzoz', 'egzos' => 'Egzoz', 'eksoz' => 'Egzoz',
            'manifolt' => 'Manifold', 'manifold' => 'Manifold', 'manifoldu' => 'Manifoldu',
            'kecesi' => 'Keçesi', 'kece' => 'Keçe', 'cubugu' => 'Çubuğu', 'cubuk' => 'Çubuk',
            'sogutucu' => 'Soğutucu', 'soutucu' => 'Soğutucu', 'sogutucusu' => 'Soğutucusu', 'soutucusu' => 'Soğutucusu',
            'kaptoru' => 'Kaptörü', 'deliksiz' => 'Deliksiz', 'delikli' => 'Delikli', 'dkli' => 'Delikli',
            'kilavuz' => 'Kılavuz', 'isi' => 'Isı', 'degistirici' => 'Değiştirici',
            'saplama' => 'Saplama', 'saplamasi' => 'Saplaması', 'poseti' => 'Poşeti', 'posetli' => 'Poşetli', 'yuvali' => 'Yuvalı',
            'diferansiyel' => 'Diferansiyel', 'difransiyel' => 'Diferansiyel',
            'silindir' => 'Silindir', 'silindiri' => 'Silindiri', 'silnd' => 'Silindir',
            'kampana' => 'Kampana', 'kampanasi' => 'Kampanası', 'kaliper' => 'Kaliper',
            'burc' => 'Burç', 'burcu' => 'Burcu', 'gresli' => 'Gresli',
            'tapa' => 'Tapa', 'tapasi' => 'Tapası', 'tapali' => 'Tapalı',
            'civata' => 'Cıvata', 'civatali' => 'Cıvatalı', 'basinc' => 'Basınç',
            'conta' => 'Conta', 'contasi' => 'Contası',
            'musir' => 'Müşir', 'musiri' => 'Müşiri', 'musirli' => 'Müşirli', 'musirsiz' => 'Müşirsiz',
            'musur' => 'Müşür', 'musuru' => 'Müşürü', 'musurlu' => 'Müşürlü', 'musursuz' => 'Müşürsüz',
            'korugu' => 'Körüğü', 'koruk' => 'Körük', 'enjektoru' => 'Enjektörü', 'enjektor' => 'Enjektör',
            'tasiyici' => 'Taşıyıcı', 'valfi' => 'Valfi', 'valf' => 'Valf', 'egr' => 'EGR',
            'kelepceli' => 'Kelepçeli', 'kelepce' => 'Kelepçe', 'kelebek' => 'Kelebek', 'kelebegi' => 'Kelebeği',
            'ast' => 'Astarlı', 'astarli' => 'Astarlı', 'kit' => 'Kit', 'mtr' => 'Motor', 'eoro' => 'Euro', 'adblue' => 'AdBlue',
            'isitmali' => 'Isıtmalı', 'istimali' => 'Isıtmalı', 'hb' => 'HB',
            'sivi' => 'Sıvı', 'temizleyici' => 'Temizleyici', 'parlatici' => 'Parlatıcı', 'kislik' => 'Kışlık',
            'kagit' => 'Kağıt', 'yagi' => 'Yağı', 'cozucu' => 'Çözücü', 'kopuk' => 'Köpük', 'supurgesi' => 'Süpürgesi',
            'dikiz' => 'Dikiz', 'sinyal' => 'Sinyal', 'sinyali' => 'Sinyali', 'torpido' => 'Torpido',
            'cift' => 'Çift', 'ciftli' => 'Çiftli', 'kapi' => 'Kapı', 'teli' => 'Teli', 'tel' => 'Tel',
            'ileri' => 'İleri', 'halati' => 'Halatı', 'kayis' => 'Kayış', 'kayisi' => 'Kayışı',
            'minibus' => 'Minibüs', 'mekanik' => 'Mekanik', 'elemani' => 'Elemanı', 'citali' => 'Çıtalı', 'celik' => 'Çelik',
            'giris' => 'Giriş', 'katalizor' => 'Katalizör', 'partikul' => 'Partikül', 'klima' => 'Klima', 'hidrolik' => 'Hidrolik',
            'viites' => 'Vites', 'vites' => 'Vites', 'bilyali' => 'Bilyalı', 'pozisyon' => 'Pozisyon', 'elektronik' => 'Elektronik',
            'dugmesi' => 'Düğmesi', 'sungerli' => 'Süngerli', 'kalorifer' => 'Kalorifer', 'kalorufer' => 'Kalorifer',
            'tahliye' => 'Tahliye', 'fiskiyesi' => 'Fıskiyesi', 'iticisi' => 'İticisi', 'itecegi' => 'İteceği', 'siboplu' => 'Subaplı',
            'siyah' => 'Siyah', 'gri' => 'Gri', 'bijon' => 'Bijon', 'sis' => 'Sis', 'ledli' => 'Ledli', 'geri' => 'Geri',
            'yatak' => 'Yatak', 'borusu' => 'Borusu', 'boru' => 'Boru', 'devir' => 'Devir', 'emme' => 'Emme', 'krank' => 'Krank', 've' => 've',
            'mjt' => 'Multijet', 'dmtj' => 'Multijet', 'mjtd' => 'Multijet', 'multijet' => 'Multijet',
            'jtd' => 'JTD', 'jtdm' => 'JTDM', 'cdti' => 'CDTI', 'tdci' => 'TDCI', 'hdi' => 'HDI',
            'fiat' => 'Fiat', 'egea' => 'Egea', 'ege' => 'Egea', 'linea' => 'Linea', 'fiorino' => 'Fiorino', 'fiorini' => 'Fiorino', 'fiorno' => 'Fiorino',
            'doblo' => 'Doblo', 'punto' => 'Punto', 'albea' => 'Albea', 'palio' => 'Palio', 'tipo' => 'Tipo', 'qubo' => 'Qubo',
            'ducato' => 'Ducato', 'bravo' => 'Bravo', 'hybrid' => 'Hybrid', 'cross' => 'Cross', 'cros' => 'Cross',
            'citroen' => 'Citroen', 'peugeot' => 'Peugeot', 'opel' => 'Opel', 'renault' => 'Renault', 'dacia' => 'Dacia',
            'ford' => 'Ford', 'hyundai' => 'Hyundai', 'toyota' => 'Toyota', 'nissan' => 'Nissan', 'suzuki' => 'Suzuki',
            'audi' => 'Audi', 'kia' => 'Kia', 'mini' => 'Mini', 'mitsubishi' => 'Mitsubishi', 'volkswagen' => 'Volkswagen',
            'mercedes' => 'Mercedes', 'skoda' => 'Skoda', 'seat' => 'Seat', 'volvo' => 'Volvo', 'mazda' => 'Mazda',
            'honda' => 'Honda', 'chevrolet' => 'Chevrolet', 'cehevrolet' => 'Chevrolet', 'iveco' => 'Iveco', 'daily' => 'Daily',
            'insignia' => 'Insignia', 'insginia' => 'Insignia', 'clio' => 'Clio', 'sprinter' => 'Sprinter', 'transit' => 'Transit',
            'bipper' => 'Bipper', 'bippper' => 'Bipper', 'nemo' => 'Nemo', 'combo' => 'Combo', 'corsa' => 'Corsa', 'astra' => 'Astra',
            'giulietta' => 'Giulietta', 'lancia' => 'Lancia', 'fca' => 'FCA', 'alfa' => 'Alfa', 'romeo' => 'Romeo',
            'jeep' => 'Jeep', 'berlingo' => 'Berlingo', 'fiesta' => 'Fiesta', 'focus' => 'Focus', 'mondeo' => 'Mondeo',
            'grandland' => 'Grandland', 'crandland' => 'Grandland', 'granland' => 'Grandland', 'rifter' => 'Rifter', 'golfiii' => 'Golf III',
        ];
    }
}
