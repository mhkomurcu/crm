<?php

declare(strict_types=1);

require_once __DIR__ . '/CatalogSettings.php';
require_once __DIR__ . '/CatalogSeoService.php';
require_once __DIR__ . '/CatalogSourceClient.php';

/**
 * Central Catalog media pipeline: downloads & optimizes product images as WebP
 * under crm/uploads/catalog/YYYY/MM/ with relative web paths.
 */
class CatalogMediaService
{
    private CatalogSourceClient $client;
    private bool $webpEnabled;
    private int $webpQuality;
    private int $maxWidth;

    public function __construct(CatalogSourceClient $client)
    {
        $this->client = $client;
        $cfg = CatalogSettings::getAll();
        $this->webpEnabled = (int) $cfg['webp_enabled'] === 1;
        $this->webpQuality = (int) $cfg['webp_quality'];
        $this->maxWidth = (int) $cfg['max_image_width'];
    }

    /**
     * Returns relative paths like "uploads/catalog/2026/11/slug.webp".
     */
    public function downloadImages(array $urls, string $baseSlug): array
    {
        $crmRoot = dirname(__DIR__);
        $subRel = 'uploads/catalog/' . date('Y/m');
        $targetDir = $crmRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $subRel);
        if (!is_dir($targetDir)) {
            @mkdir($targetDir, 0775, true);
        }

        $safeSlug = CatalogSeoService::slugify($baseSlug, 90);
        if ($safeSlug === '') {
            $safeSlug = 'parca-' . substr(md5(implode('|', $urls)), 0, 10);
        }

        $saved = [];
        $urls = array_values(array_unique(array_filter(array_map('trim', $urls))));

        foreach (array_slice($urls, 0, 6) as $idx => $url) {
            $suffix = $idx === 0 ? '' : ('-' . $idx);
            $ext = 'jpg';
            if (preg_match('/\.(jpe?g|png|webp)(\?|$)/i', $url, $m)) {
                $ext = strtolower($m[1]) === 'jpeg' ? 'jpg' : strtolower($m[1]);
            }

            $webpFile = $safeSlug . $suffix . '.webp';
            $origFile = $safeSlug . $suffix . '.' . $ext;

            if ($this->webpEnabled && is_file($targetDir . DIRECTORY_SEPARATOR . $webpFile) && filesize($targetDir . DIRECTORY_SEPARATOR . $webpFile) > 200) {
                $saved[] = $subRel . '/' . $webpFile;
                continue;
            }
            if (is_file($targetDir . DIRECTORY_SEPARATOR . $origFile) && filesize($targetDir . DIRECTORY_SEPARATOR . $origFile) > 200) {
                $saved[] = $subRel . '/' . $origFile;
                continue;
            }

            $res = $this->client->get($url);
            if ($res['code'] !== 200 || strlen($res['body']) < 250) {
                continue;
            }

            $binary = $res['body'];
            if ($this->webpEnabled && function_exists('imagecreatefromstring') && function_exists('imagewebp')) {
                $im = @imagecreatefromstring($binary);
                if ($im !== false) {
                    $im = $this->resizeIfNeeded($im);
                    imagepalettetotruecolor($im);
                    imagealphablending($im, true);
                    imagesavealpha($im, true);
                    $dest = $targetDir . DIRECTORY_SEPARATOR . $webpFile;
                    $ok = @imagewebp($im, $dest, $this->webpQuality);
                    imagedestroy($im);
                    if ($ok && is_file($dest) && filesize($dest) > 200) {
                        $saved[] = $subRel . '/' . $webpFile;
                        continue;
                    }
                }
            }

            $dest = $targetDir . DIRECTORY_SEPARATOR . $origFile;
            @file_put_contents($dest, $binary);
            if (is_file($dest) && filesize($dest) > 200) {
                $saved[] = $subRel . '/' . $origFile;
            }
        }

        return $saved;
    }

    private function resizeIfNeeded(\GdImage $im): \GdImage
    {
        $w = imagesx($im);
        $h = imagesy($im);
        if ($w <= $this->maxWidth || $w <= 0 || $h <= 0) {
            return $im;
        }
        $newW = $this->maxWidth;
        $newH = (int) round(($h / $w) * $newW);
        $resized = imagecreatetruecolor($newW, $newH);
        imagealphablending($resized, false);
        imagesavealpha($resized, true);
        imagecopyresampled($resized, $im, 0, 0, 0, 0, $newW, $newH, $w, $h);
        imagedestroy($im);
        return $resized;
    }
}
