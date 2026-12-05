<?php

namespace App\Traits;

/**
 * Merge a banner image into the top and/or bottom of a page image.
 * Banner is scaled to match the page width (aspect-preserving).
 *
 * Banner file lookup order:
 *   public/1.jpg → public/img/banner.png → public/img/banner.jpg
 *
 * Used by:
 *   - Admin\PageController (ZIP upload)
 *   - Crawl (after chapter crawl completes)
 */
trait BannerMerger
{
    /**
     * Merge banner into image. Reads source from $srcPath, writes to $destPath.
     * If $top is true, banner is prepended above the original.
     * If $bottom is true, banner is appended below.
     * Returns true on success.
     */
    protected function mergeBanner(string $srcPath, string $destPath, string $mime, bool $top, bool $bottom): bool
    {
        if (!$top && !$bottom) return false;

        $bannerFile = $this->findBannerFile();
        if (!$bannerFile) return false;

        // Long-strip (webtoon) pages are routinely 1500x28000 or taller. GD keeps
        // every image uncompressed at ~4 bytes/pixel, and this merge needs the
        // source, the scaled banner and the final canvas alive at the same time -
        // around 400MB for one such page. That blows past memory_limit and kills
        // the request with a PHP fatal (HTTP 500) rather than returning false, so
        // hand anything that will not fit to ImageMagick, which streams through a
        // disk-backed cache in a separate process.
        if (!$this->gdCanMerge($srcPath, $bannerFile, $top, $bottom)) {
            return $this->mergeBannerImagick($srcPath, $destPath, $mime, $top, $bottom, $bannerFile);
        }

        switch ($mime) {
            case 'image/jpeg': $src = @imagecreatefromjpeg($srcPath); break;
            case 'image/png':  $src = @imagecreatefrompng($srcPath); break;
            case 'image/webp': $src = @imagecreatefromwebp($srcPath); break;
            case 'image/gif':  $src = @imagecreatefromgif($srcPath); break;
            default: return false;
        }
        if (!$src) return false;

        $bannerInfo = @getimagesize($bannerFile);
        if (!$bannerInfo) { imagedestroy($src); return false; }
        switch ($bannerInfo[2]) {
            case IMAGETYPE_PNG:  $banner = @imagecreatefrompng($bannerFile); break;
            case IMAGETYPE_JPEG: $banner = @imagecreatefromjpeg($bannerFile); break;
            default: imagedestroy($src); return false;
        }
        if (!$banner) { imagedestroy($src); return false; }

        $srcW = imagesx($src);
        $srcH = imagesy($src);
        $bW = imagesx($banner);
        $bH = imagesy($banner);

        $scaledH = (int) round($bH * ($srcW / $bW));
        $scaledBanner = imagecreatetruecolor($srcW, $scaledH);
        $white = imagecolorallocate($scaledBanner, 255, 255, 255);
        imagefilledrectangle($scaledBanner, 0, 0, $srcW, $scaledH, $white);
        imagecopyresampled($scaledBanner, $banner, 0, 0, 0, 0, $srcW, $scaledH, $bW, $bH);
        imagedestroy($banner);

        $topH    = $top    ? $scaledH : 0;
        $bottomH = $bottom ? $scaledH : 0;
        $finalH  = $topH + $srcH + $bottomH;
        $final = imagecreatetruecolor($srcW, $finalH);
        $whiteFinal = imagecolorallocate($final, 255, 255, 255);
        imagefilledrectangle($final, 0, 0, $srcW, $finalH, $whiteFinal);

        $y = 0;
        if ($top) {
            imagecopy($final, $scaledBanner, 0, $y, 0, 0, $srcW, $scaledH);
            $y += $scaledH;
        }
        imagecopy($final, $src, 0, $y, 0, 0, $srcW, $srcH);
        $y += $srcH;
        if ($bottom) {
            imagecopy($final, $scaledBanner, 0, $y, 0, 0, $srcW, $scaledH);
        }
        imagedestroy($src);
        imagedestroy($scaledBanner);

        $ok = false;
        switch ($mime) {
            case 'image/jpeg': $ok = imagejpeg($final, $destPath, 90); break;
            case 'image/png':  $ok = imagepng($final, $destPath, 6); break;
            case 'image/webp': $ok = imagewebp($final, $destPath, 90); break;
            case 'image/gif':  $ok = imagegif($final, $destPath); break;
        }
        imagedestroy($final);
        return $ok;
    }

    /**
     * Apply banner to the explicit first/last file paths.
     * Caller passes an ordered array of saved page paths (in display order).
     * Banner is added to the top of the first and bottom of the last file.
     *
     * Use this when you control the order of pages (e.g. crawler index loop)
     * so we don't depend on directory scanning + alphabetical sort, which
     * breaks with mixed extensions / leftover files from previous crawls.
     */
    protected function applyBannerToFiles(array $orderedPaths): void
    {
        $orderedPaths = array_values(array_filter($orderedPaths, 'is_file'));
        if (empty($orderedPaths)) return;

        $first = $orderedPaths[0];
        $last  = end($orderedPaths);
        $isSame = ($first === $last);

        $firstMime = $this->detectMime($first);
        $lastMime  = $this->detectMime($last);

        if ($isSame) {
            $this->mergeBanner($first, $first, $firstMime, true, true);
        } else {
            $this->mergeBanner($first, $first, $firstMime, true, false);
            $this->mergeBanner($last,  $last,  $lastMime,  false, true);
        }
    }

    /**
     * Banner file lookup: public/1.jpg -> public/img/banner.png -> public/img/banner.jpg
     */
    private function findBannerFile(): ?string
    {
        foreach ([FCPATH . '1.jpg', FCPATH . 'img/banner.png', FCPATH . 'img/banner.jpg'] as $c) {
            if (is_file($c)) return $c;
        }
        return null;
    }

    /**
     * Can the GD path merge this page without exhausting memory_limit?
     *
     * GD allocates width * height * 4 bytes per truecolor image, and the merge
     * holds three at once (source, scaled banner, final canvas). Decoding also
     * peaks well above the final frame size, so budget 2.5x the raw total.
     */
    private function gdCanMerge(string $srcPath, string $bannerFile, bool $top, bool $bottom): bool
    {
        $info = @getimagesize($srcPath);
        $bannerInfo = @getimagesize($bannerFile);
        if (!$info || !$bannerInfo) return false;

        $srcW = (int) $info[0];
        $srcH = (int) $info[1];
        if ($srcW < 1 || $srcH < 1 || (int) $bannerInfo[0] < 1) return false;

        $scaledH = (int) round($bannerInfo[1] * ($srcW / $bannerInfo[0]));
        $finalH  = $srcH + ($top ? $scaledH : 0) + ($bottom ? $scaledH : 0);

        $needed = (int) ($srcW * ($srcH + $scaledH + $finalH) * 4 * 2.5);

        $limit = $this->memoryLimitBytes();
        if ($limit <= 0) return true;   // no limit configured

        return $needed < ($limit - memory_get_usage(true));
    }

    /**
     * Merge the banner with ImageMagick. Used for pages too tall for GD.
     */
    private function mergeBannerImagick(string $srcPath, string $destPath, string $mime, bool $top, bool $bottom, string $bannerFile): bool
    {
        $bin = $this->imagickBinary();
        if (!$bin || !function_exists('exec')) {
            log_message('error', 'mergeBanner: page too large for GD and ImageMagick unavailable: ' . $srcPath);
            return false;
        }

        $info = @getimagesize($srcPath);
        if (!$info || (int) $info[0] < 1) return false;

        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'][$mime] ?? null;
        if (!$ext) return false;

        // Banner scaled to the page width, aspect preserved - same as the GD path.
        // The parentheses keep -resize scoped to the banner instead of applying
        // to every image in the list.
        $scaled = '\( ' . escapeshellarg($bannerFile) . ' -resize ' . ((int) $info[0]) . 'x \)';

        $parts = [];
        if ($top) $parts[] = $scaled;
        $parts[] = escapeshellarg($srcPath);
        if ($bottom) $parts[] = $scaled;

        // Write to a sibling temp file first: convert would otherwise truncate the
        // source while it is still reading it, since callers pass srcPath === destPath.
        $tmp = $destPath . '.merge' . getmypid() . '.' . $ext;

        $cmd = escapeshellarg($bin)
            . ' -limit memory 256MiB -limit map 512MiB '
            . implode(' ', $parts)
            . ' -background white -append'
            . (in_array($mime, ['image/jpeg', 'image/webp'], true) ? ' -quality 90' : '')
            . ' ' . escapeshellarg($tmp) . ' 2>&1';

        $out = [];
        $code = 1;
        exec($cmd, $out, $code);

        if ($code !== 0 || !is_file($tmp) || filesize($tmp) < 1) {
            if (is_file($tmp)) @unlink($tmp);
            log_message('error', 'mergeBanner: ImageMagick failed (' . $code . ') for ' . $srcPath . ': ' . implode(' ', $out));
            return false;
        }

        if (!@rename($tmp, $destPath)) {
            @unlink($tmp);
            log_message('error', 'mergeBanner: could not move merged file into ' . $destPath);
            return false;
        }

        return true;
    }

    /**
     * Path to the ImageMagick binary, or null when it is not installed.
     */
    private function imagickBinary(): ?string
    {
        static $bin = false;
        if ($bin !== false) return $bin;

        $bin = null;
        foreach (['/usr/bin/convert', '/usr/local/bin/convert', '/usr/bin/magick', '/usr/local/bin/magick'] as $c) {
            if (is_file($c) && is_executable($c)) { $bin = $c; break; }
        }
        return $bin;
    }

    /**
     * memory_limit in bytes. Returns 0 when unlimited.
     */
    private function memoryLimitBytes(): int
    {
        $raw = trim((string) ini_get('memory_limit'));
        if ($raw === '' || $raw === '-1') return 0;

        $unit = strtolower(substr($raw, -1));
        $value = (int) $raw;

        return match ($unit) {
            'g' => $value * 1024 * 1024 * 1024,
            'm' => $value * 1024 * 1024,
            'k' => $value * 1024,
            default => $value,
        };
    }

    /**
     * Detect MIME type without requiring ext-fileinfo.
     * Order: fileinfo (if installed) → getimagesize → extension fallback.
     */
    private function detectMime(string $path): string
    {
        if (function_exists('mime_content_type')) {
            $m = @mime_content_type($path);
            if ($m) return $m;
        }
        $info = @getimagesize($path);
        if (!empty($info['mime'])) return $info['mime'];

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return [
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'webp' => 'image/webp',
            'gif'  => 'image/gif',
        ][$ext] ?? 'application/octet-stream';
    }
}
