<?php
// Global Helper Functions
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!ob_get_level()) {
    ob_start();
}

date_default_timezone_set('Asia/Kolkata');

require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/db.php';

function sanitize(string $data): string {
    return htmlspecialchars(trim($data), ENT_QUOTES, 'UTF-8');
}

function format_rupee($amount): string {
    $amount = (float)$amount;
    // Check if there are non-zero paise
    $hasDecimals = (floor($amount) != $amount);
    if ($hasDecimals) {
        $formatted = number_format($amount, 2, '.', '');
        $parts = explode('.', $formatted);
        $intPart = $parts[0];
        $decimal = '.' . $parts[1];
    } else {
        $intPart = (string)(int)round($amount);
        $decimal = '';
    }

    $last3 = substr($intPart, -3);
    $rest = substr($intPart, 0, -3);
    if ($rest !== '') {
        $last3 = ',' . $last3;
        $rest = preg_replace("/\B(?=(\d{2})+(?!\d))/", ",", $rest);
    }
    return APP_CURRENCY . ' ' . $rest . $last3 . $decimal;
}

function set_flash(string $type, string $message): void {
    $_SESSION['flash'] = [
        'type' => $type, // 'success', 'error', 'info', 'warning'
        'message' => $message
    ];
}

function get_flash(): ?array {
    if (isset($_SESSION['flash'])) {
        $flash = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return $flash;
    }
    return null;
}

function render_flash(): string {
    $flash = get_flash();
    if (!$flash) return '';

    $colors = [
        'success' => 'bg-emerald-50 text-emerald-800 border-emerald-300',
        'error'   => 'bg-rose-50 text-rose-800 border-rose-300',
        'warning' => 'bg-amber-50 text-amber-800 border-amber-300',
        'info'    => 'bg-blue-50 text-blue-800 border-blue-300',
    ];
    $cls = $colors[$flash['type']] ?? $colors['info'];
    $icon = $flash['type'] === 'success' ? 'check_circle' : ($flash['type'] === 'error' ? 'error' : 'info');

    return '<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 my-4">
        <div class="flex items-center gap-3 p-4 rounded-xl border ' . $cls . ' shadow-sm animate-fade-in">
            <span class="material-symbols-outlined text-2xl shrink-0">' . $icon . '</span>
            <div class="font-medium text-sm sm:text-base flex-1">' . htmlspecialchars($flash['message']) . '</div>
            <button onclick="this.parentElement.parentElement.remove()" class="text-current opacity-60 hover:opacity-100 p-1">
                <span class="material-symbols-outlined text-lg">close</span>
            </button>
        </div>
    </div>';
}

function generate_reference_id(string $prefix = 'EZ'): string {
    return $prefix . '-' . date('Y') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
}

function is_admin_logged_in(): bool {
    return isset($_SESSION['admin_user_id']) && !empty($_SESSION['admin_user_id']);
}

function require_admin_auth(): void {
    if (!is_admin_logged_in()) {
        header('Location: ' . BASE_URL . '/admin/login.php');
        exit;
    }
}

function get_all_settings(): array {
    static $settingsCache = null;
    if ($settingsCache === null) {
        $settingsCache = [];
        try {
            $db = get_db();
            $stmt = $db->query("SELECT setting_key, setting_value FROM settings");
            while ($row = $stmt->fetch()) {
                $settingsCache[$row['setting_key']] = $row['setting_value'];
            }
        } catch (Throwable $e) {
            // fallback if DB not initialized
        }
    }
    return $settingsCache;
}

function get_client_ip(): string {
    $headers = ['HTTP_CLIENT_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'];
    foreach ($headers as $h) {
        if (!empty($_SERVER[$h])) {
            $ips = explode(',', $_SERVER[$h]);
            return trim($ips[0]);
        }
    }
    return '127.0.0.1';
}

function get_setting(string $key, string $default = ''): string {
    $all = get_all_settings();
    return isset($all[$key]) && $all[$key] !== '' ? $all[$key] : $default;
}

function slugify(string $text): string {
    $text = preg_replace('~[^\pL\d]+~u', '-', $text);
    $text = iconv('utf-8', 'us-ascii//TRANSLIT', $text) ?: $text;
    $text = preg_replace('~[^-\w]+~', '', $text);
    $text = trim($text, '-');
    $text = preg_replace('~-+~', '-', $text);
    $text = strtolower($text);
    return empty($text) ? 'item-' . time() : $text;
}

/**
 * Validate, resize, and efficiently compress an uploaded vehicle image.
 * Saves transparent PNGs at compression level 9 and all other images as progressive JPEG (q=80).
 */
function handle_vehicle_image_upload(array $file, string $prefix = 'car'): array {
    if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return ['success' => false, 'error' => 'No image file was uploaded.'];
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['success' => false, 'error' => 'File upload failed (error code ' . (int)$file['error'] . ').'];
    }
    if (($file['size'] ?? 0) > 10 * 1024 * 1024) {
        return ['success' => false, 'error' => 'Image file must be under 10 MB.'];
    }

    $tmpPath = $file['tmp_name'] ?? '';
    if (empty($tmpPath) || !is_uploaded_file($tmpPath)) {
        return ['success' => false, 'error' => 'Invalid upload source.'];
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo ? finfo_file($finfo, $tmpPath) : '';
    if ($finfo) {
        finfo_close($finfo);
    }

    $allowedMimes = ['image/jpeg', 'image/png', 'image/gif'];
    if (function_exists('imagecreatefromwebp')) {
        $allowedMimes[] = 'image/webp';
    }
    if (!in_array($mime, $allowedMimes, true)) {
        return ['success' => false, 'error' => 'Unsupported image format. Please upload a JPG, PNG, GIF, or WebP image.'];
    }

    $info = @getimagesize($tmpPath);
    if (!$info || empty($info[0]) || empty($info[1])) {
        return ['success' => false, 'error' => 'Uploaded file is not a valid image.'];
    }

    switch ($mime) {
        case 'image/jpeg':
            $src = @imagecreatefromjpeg($tmpPath);
            break;
        case 'image/png':
            $src = @imagecreatefrompng($tmpPath);
            break;
        case 'image/gif':
            $src = @imagecreatefromgif($tmpPath);
            break;
        case 'image/webp':
            $src = @imagecreatefromwebp($tmpPath);
            break;
        default:
            $src = false;
    }

    if (!$src) {
        return ['success' => false, 'error' => 'Could not decode the uploaded image.'];
    }

    // Fix EXIF orientation on mobile JPEG photos
    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
        $exif = @exif_read_data($tmpPath);
        $orientation = (int)($exif['Orientation'] ?? 1);
        if ($orientation === 3) {
            $src = imagerotate($src, 180, 0);
        } elseif ($orientation === 6) {
            $src = imagerotate($src, -90, 0);
        } elseif ($orientation === 8) {
            $src = imagerotate($src, 90, 0);
        }
    }

    $origW = imagesx($src);
    $origH = imagesy($src);

    // Resize proportionally to max 1280x960 for fast web delivery
    $maxW = 1280;
    $maxH = 960;
    $scale = min($maxW / $origW, $maxH / $origH, 1.0);
    $newW = max(1, (int)round($origW * $scale));
    $newH = max(1, (int)round($origH * $scale));

    // Detect whether PNG/GIF actually uses alpha transparency
    $hasAlpha = false;
    if ($mime === 'image/png' || $mime === 'image/webp') {
        $stepX = max(1, (int)floor($origW / 24));
        $stepY = max(1, (int)floor($origH / 24));
        for ($x = 0; $x < $origW; $x += $stepX) {
            for ($y = 0; $y < $origH; $y += $stepY) {
                $rgba = imagecolorat($src, $x, $y);
                $alpha = ($rgba >> 24) & 0x7F;
                if ($alpha > 5) {
                    $hasAlpha = true;
                    break 2;
                }
            }
        }
    }

    $dst = imagecreatetruecolor($newW, $newH);
    if ($hasAlpha) {
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $transparent = imagecolorallocatealpha($dst, 255, 255, 255, 127);
        imagefilledrectangle($dst, 0, 0, $newW, $newH, $transparent);
    } else {
        // Composite onto clean white background for JPEG output
        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefilledrectangle($dst, 0, 0, $newW, $newH, $white);
        imagealphablending($dst, true);
    }

    imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $origW, $origH);
    imagedestroy($src);

    $targetDir = rtrim(UPLOAD_DIR, '/') . '/vehicles/';
    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0775, true);
    }

    $safePrefix = preg_replace('/[^a-zA-Z0-9_-]/', '', $prefix) ?: 'car';
    $token = date('Ymd-His') . '-' . bin2hex(random_bytes(4));

    if ($hasAlpha) {
        $filename = "{$safePrefix}-{$token}.png";
        $destPath = $targetDir . $filename;
        $saved = imagepng($dst, $destPath, 9);
    } else {
        $filename = "{$safePrefix}-{$token}.jpg";
        $destPath = $targetDir . $filename;
        imageinterlace($dst, true); // Progressive JPEG
        $saved = imagejpeg($dst, $destPath, 80);
    }
    imagedestroy($dst);

    if (!$saved || !file_exists($destPath)) {
        return ['success' => false, 'error' => 'Failed to save compressed image to disk.'];
    }

    return [
        'success' => true,
        'url'     => rtrim(UPLOAD_URL, '/') . '/vehicles/' . $filename,
        'path'    => $destPath,
        'size'    => filesize($destPath),
    ];
}

/**
 * Safely remove a previously uploaded local vehicle image when replaced or deleted.
 */
function delete_uploaded_vehicle_image(?string $url): void {
    if (empty($url)) {
        return;
    }
    $prefix = rtrim(UPLOAD_URL, '/') . '/vehicles/';
    if (strpos($url, $prefix) === 0) {
        $filename = basename($url);
        $fullPath = rtrim(UPLOAD_DIR, '/') . '/vehicles/' . $filename;
        if (is_file($fullPath)) {
            @unlink($fullPath);
        }
    }
}


