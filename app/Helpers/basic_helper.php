<?php

if (!function_exists('getDateTime')) {
    function getDateTime($time)
    {
        return date('M d, y', $time);
    }
}

if (!function_exists('time_elapsed_string')) {
    function time_elapsed_string($datetime, $full = false)
    {
        $now = new DateTime();
        $ago = new DateTime($datetime);
        $diff = $now->diff($ago);

        $diff->w = floor($diff->d / 7);
        $diff->d -= $diff->w * 7;

        $string = [
            'y' => 'year',
            'm' => 'month',
            'w' => 'week',
            'd' => 'day',
            'h' => 'hour',
            'i' => 'minute',
            's' => 'second',
        ];

        foreach ($string as $k => &$v) {
            if ($diff->$k) {
                $v = $diff->$k . ' ' . $v . ($diff->$k > 1 ? 's' : '');
            } else {
                unset($string[$k]);
            }
        }

        if (!$full) $string = array_slice($string, 0, 1);
        return $string ? implode(', ', $string) . ' ago' : 'just now';
    }
}

if (!function_exists('time_elapsed_string_2')) {
    function time_elapsed_string_2($datetime, $full = false)
    {
        $data_time = date('Y-m-d H:i:s', $datetime);
        $now = new DateTime();
        $ago = new DateTime($data_time);
        $diff = $now->diff($ago);

        $diff->w = floor($diff->d / 7);
        $diff->d -= $diff->w * 7;

        $string = [
            'y' => 'year',
            'm' => 'month',
            'w' => 'week',
            'd' => 'day',
            'h' => 'hour',
            'i' => 'minute',
            's' => 'second',
        ];

        foreach ($string as $k => &$v) {
            if ($diff->$k) {
                $v = $diff->$k . ' ' . $v . ($diff->$k > 1 ? 's' : '');
            } else {
                unset($string[$k]);
            }
        }

        if (!$full) $string = array_slice($string, 0, 1);
        return $string ? implode(', ', $string) . ' ago' : 'just now';
    }
}

if (!function_exists('obfuscate_email')) {
    function obfuscate_email($email)
    {
        $em = explode('@', $email);
        $name = implode('@', array_slice($em, 0, count($em) - 1));
        $len = (int)floor(strlen($name) / 2);
        return substr($name, 0, $len) . str_repeat('*', $len) . '@' . end($em);
    }
}

if (!function_exists('convert_avif_to_jpeg')) {
    function convert_avif_to_jpeg(string $filePath): string
    {
        $mime = @mime_content_type($filePath);
        if ($mime !== 'image/avif') return $filePath;

        $jpegPath = $filePath . '.jpg';

        if (function_exists('imagecreatefromavif')) {
            $img = @imagecreatefromavif($filePath);
            if ($img) {
                imagejpeg($img, $jpegPath, 90);
                imagedestroy($img);
                @unlink($filePath);
                return $jpegPath;
            }
        }

        if (class_exists('Imagick')) {
            try {
                $im = new \Imagick($filePath . '[0]');
                $im->setImageFormat('jpeg');
                $im->setImageCompressionQuality(90);
                $im->writeImage($jpegPath);
                $im->destroy();
                @unlink($filePath);
                return $jpegPath;
            } catch (\Exception $e) {}
        }

        $magick = trim(shell_exec('which magick 2>/dev/null') ?: shell_exec('which convert 2>/dev/null') ?: '');
        if ($magick) {
            $cmd = escapeshellarg($magick) . ' ' . escapeshellarg($filePath) . '[0] -quality 90 ' . escapeshellarg($jpegPath) . ' 2>&1';
            exec($cmd, $out, $ret);
            log_message('debug', "AVIF convert magick: cmd={$cmd} ret={$ret} out=" . implode(' ', $out));
            if ($ret === 0 && file_exists($jpegPath)) {
                @unlink($filePath);
                return $jpegPath;
            }
        }

        $ffmpeg = trim(shell_exec('which ffmpeg 2>/dev/null') ?: '');
        if ($ffmpeg) {
            $cmd = escapeshellarg($ffmpeg) . ' -i ' . escapeshellarg($filePath) . ' -frames:v 1 -q:v 2 ' . escapeshellarg($jpegPath) . ' -y 2>&1';
            exec($cmd, $out, $ret);
            log_message('debug', "AVIF convert ffmpeg: cmd={$cmd} ret={$ret} out=" . implode(' ', $out));
            if ($ret === 0 && file_exists($jpegPath)) {
                @unlink($filePath);
                return $jpegPath;
            }
        }

        log_message('error', "AVIF convert failed for {$filePath}: no method worked (GD=" . (function_exists('imagecreatefromavif') ? 'yes' : 'no') . " Imagick=" . (class_exists('Imagick') ? 'yes' : 'no') . " magick={$magick} ffmpeg={$ffmpeg})");
        return $filePath;
    }
}

if (!function_exists('normalize_image_to_jpeg')) {
    /**
     * Force-convert any GD-readable image (avif/webp/png/gif/jpg) to JPEG
     * so the CI4 Image service (GDHandler) can handle it.
     *
     * Returns the JPEG path on success, empty string on failure
     * (caller should fall back to convert_avif_to_jpeg or skip).
     */
    function normalize_image_to_jpeg(string $filePath): string
    {
        $mime = @mime_content_type($filePath);
        // Already JPEG → just ensure .jpg extension so getimagesize works.
        if ($mime === 'image/jpeg') {
            if (pathinfo($filePath, PATHINFO_EXTENSION) !== 'jpg') {
                $jpg = $filePath . '.jpg';
                @rename($filePath, $jpg);
                return file_exists($jpg) ? $jpg : $filePath;
            }
            return $filePath;
        }

        $jpegPath = $filePath . '.jpg';

        // 1) Pure-GD path: imagecreatefromstring handles whatever GD was built with.
        $bin = @file_get_contents($filePath);
        if ($bin !== false) {
            $img = @imagecreatefromstring($bin);
            if ($img) {
                // Flatten alpha to white background (avoids black backgrounds when
                // converting PNG/WebP transparency to JPEG).
                $w = imagesx($img); $h = imagesy($img);
                $flat = imagecreatetruecolor($w, $h);
                $white = imagecolorallocate($flat, 255, 255, 255);
                imagefilledrectangle($flat, 0, 0, $w, $h, $white);
                imagecopy($flat, $img, 0, 0, 0, 0, $w, $h);
                imagejpeg($flat, $jpegPath, 90);
                imagedestroy($img);
                imagedestroy($flat);
                if (file_exists($jpegPath) && filesize($jpegPath) > 0) {
                    @unlink($filePath);
                    return $jpegPath;
                }
            }
        }

        // 2) Imagick fallback
        if (class_exists('Imagick')) {
            try {
                $im = new \Imagick($filePath . '[0]');
                $im->setImageBackgroundColor('white');
                $im = $im->flattenImages();
                $im->setImageFormat('jpeg');
                $im->setImageCompressionQuality(90);
                $im->writeImage($jpegPath);
                $im->destroy();
                if (file_exists($jpegPath) && filesize($jpegPath) > 0) {
                    @unlink($filePath);
                    return $jpegPath;
                }
            } catch (\Exception $e) {}
        }

        log_message('error', "normalize_image_to_jpeg failed for {$filePath} (mime={$mime})");
        return '';
    }
}

if (!function_exists('cover_debug_log')) {
    /**
     * Append a line to writable/logs/cover-upload.log.
     *
     * Deliberately not log_message(): this has to keep working when the request
     * is dying from a memory fatal, and it keeps the cover trail out of the
     * 10 MB/day crawler noise in the normal log.
     */
    function cover_debug_log(string $msg): void
    {
        @file_put_contents(
            WRITEPATH . 'logs/cover-upload.log',
            date('Y-m-d H:i:s') . ' ' . $msg . "\n",
            FILE_APPEND
        );
    }
}

if (!function_exists('cover_upload_guard')) {
    /**
     * Raise the limits image work needs and make sure a PHP fatal still leaves
     * a trace. nginx runs with fastcgi_intercept_errors on, so a fatal reaches
     * the browser as a bare "500 Internal Server Error" with no body at all,
     * and an out-of-memory fatal often cannot even allocate enough to write
     * through the framework logger - hence the pre-allocated reserve.
     */
    function cover_upload_guard(string $context): void
    {
        @ini_set('memory_limit', '1024M');
        // php-fpm kills the worker at request_terminate_timeout = 100s.
        @set_time_limit(90);

        $reserve = str_repeat(' ', 2 * 1024 * 1024);

        register_shutdown_function(static function () use (&$reserve, $context) {
            $reserve = null;

            $e = error_get_last();
            if ($e === null || !in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
                return;
            }

            $msg = $context . ' FATAL: ' . $e['message'] . ' @ ' . $e['file'] . ':' . $e['line']
                . ' peak=' . round(memory_get_peak_usage(true) / 1048576, 1) . 'M'
                . ' limit=' . ini_get('memory_limit');

            cover_debug_log($msg);
            @log_message('error', $msg);
        });
    }
}

if (!function_exists('build_cover_images')) {
    /**
     * Write cover_250x350.jpg, cover_thumb.jpg and cover_thumb_2.webp from $src.
     *
     * GD needs roughly 7 bytes per source pixel, so it is the source dimensions
     * - not the file size - that decide whether the request survives: a 3000x20000
     * full-page screenshot is 60 MP ~ 410 MB. Anything past the budget goes through
     * Imagick, which keeps its pixel cache outside PHP's memory_limit.
     *
     * convert() is required on the GD path: without it GD keeps the SOURCE format,
     * so a PNG upload gets written as PNG bytes under a .jpg / .webp filename.
     *
     * @throws \RuntimeException on anything that would otherwise surface as a 500
     */
    function build_cover_images(string $src, string $savePath): array
    {
        $info = @getimagesize($src);
        if ($info === false) {
            throw new \RuntimeException('Not a readable image (getimagesize failed)');
        }

        [$w, $h] = $info;
        if ($w < 1 || $h < 1) {
            throw new \RuntimeException('Image has no dimensions');
        }

        if (!is_dir($savePath) && !@mkdir($savePath, 0755, true) && !is_dir($savePath)) {
            throw new \RuntimeException('Cannot create ' . $savePath);
        }
        if (!is_writable($savePath)) {
            throw new \RuntimeException('Not writable: ' . $savePath);
        }

        $main    = $savePath . 'cover_250x350.jpg';
        $pixels  = $w * $h;
        $handler = ($pixels > 40000000 && class_exists('Imagick')) ? 'imagick' : 'gd';

        cover_debug_log(sprintf(
            'build_cover_images src=%s %dx%d (%.1f MP) mime=%s via %s -> %s',
            $src, $w, $h, $pixels / 1000000, $info['mime'] ?? '?', $handler, $savePath
        ));

        if ($handler === 'imagick') {
            $im = new \Imagick();
            $im->readImage($src . '[0]');
            $im->setImageBackgroundColor('white');
            $im = $im->flattenImages();
            // Same geometry as the GD path: height is the master dimension.
            $im->resizeImage((int) max(1, round($w * 350 / $h)), 350, \Imagick::FILTER_LANCZOS, 1);
            $im->setImageFormat('jpeg');
            $im->setImageCompressionQuality(90);
            $im->stripImage();
            $im->writeImage($main);
            $im->destroy();
        } else {
            $imgService = \Config\Services::image();
            $imgService->withFile($src)
                ->resize(250, 350, true, 'height')
                ->convert(IMAGETYPE_JPEG)
                ->save($main, 90);
        }

        if (!is_file($main) || filesize($main) === 0) {
            throw new \RuntimeException('Cover was not written to ' . $main);
        }

        // Thumbnails come off the 250x350 JPEG, so they are cheap whatever the source was.
        $imgService = \Config\Services::image();
        $imgService->withFile($main)
            ->resize(150, 210, true, 'height')
            ->convert(IMAGETYPE_JPEG)
            ->save($savePath . 'cover_thumb.jpg', 85);

        $imgService->withFile($main)
            ->resize(100, 140, true, 'height')
            ->convert(IMAGETYPE_WEBP)
            ->save($savePath . 'cover_thumb_2.webp', 85);

        cover_debug_log(sprintf(
            'build_cover_images ok %s (%d B) peak=%.1fM',
            $main, filesize($main), memory_get_peak_usage(true) / 1048576
        ));

        return ['width' => $w, 'height' => $h, 'handler' => $handler];
    }
}

if (!function_exists('is_public_ip')) {
    /**
     * True for a routable public address; false for loopback, private,
     * link-local (cloud metadata) and other reserved ranges.
     */
    function is_public_ip(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }
}

if (!function_exists('is_safe_remote_url')) {
    /**
     * Accept only http(s) URLs whose host resolves exclusively to public
     * addresses, so remote fetches cannot reach local files or the server's
     * internal network.
     */
    function is_safe_remote_url(string $url): bool
    {
        $parts = parse_url($url);
        if (!$parts || empty($parts['host'])) {
            return false;
        }
        if (!in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return false;
        }

        $host = trim($parts['host'], '[]');
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return is_public_ip($host);
        }

        $ips = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $rec) {
            if (!empty($rec['ipv6'])) {
                $ips[] = $rec['ipv6'];
            }
        }
        if (empty($ips)) {
            return false;
        }
        foreach ($ips as $ip) {
            if (!is_public_ip($ip)) {
                return false;
            }
        }
        return true;
    }
}

if (!function_exists('harden_curl')) {
    /**
     * Restrict a curl handle to http(s), including across redirects, and on
     * PHP 8.4+ refuse to connect to any non-public address (this also covers
     * redirect targets and DNS rebinding). When a proxy is set, the connection
     * goes to the proxy, which is the address checked.
     */
    function harden_curl($ch): void
    {
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            curl_setopt($ch, CURLOPT_PROTOCOLS_STR, 'http,https');
            curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS_STR, 'http,https');
        } else {
            curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        }
        curl_setopt($ch, CURLOPT_MAXREDIRS, 5);

        if (defined('CURLOPT_PREREQFUNCTION')) {
            curl_setopt($ch, CURLOPT_PREREQFUNCTION, static function ($handle, string $primaryIp) {
                return is_public_ip($primaryIp) ? CURL_PREREQFUNC_OK : CURL_PREREQFUNC_ABORT;
            });
        }
    }
}

if (!function_exists('is_image_data')) {
    /**
     * True when the bytes decode as a raster image, so arbitrary downloaded
     * content is never stored under an image name.
     */
    function is_image_data(string $data): bool
    {
        if ($data === '') {
            return false;
        }
        $info = @getimagesizefromstring($data);
        return $info !== false && !empty($info[0]) && !empty($info[1]);
    }
}
