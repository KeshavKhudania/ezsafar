<?php
// Secure GD Image CAPTCHA Generator
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Clear any accidental output buffers
while (ob_get_level()) {
    ob_end_clean();
}

// Generate 6-character unambiguous alphanumeric code
$chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
$code = '';
$maxIdx = strlen($chars) - 1;
for ($i = 0; $i < 6; $i++) {
    $code .= $chars[random_int(0, $maxIdx)];
}

// Store hash/code and 10-minute expiration in server session
$_SESSION['contact_captcha_code'] = $code;
$_SESSION['contact_captcha_expires'] = time() + 600;

$width = 180;
$height = 54;
$image = imagecreatetruecolor($width, $height);

// Colors
$bgColor = imagecolorallocate($image, 242, 245, 255);
$borderColor = imagecolorallocate($image, 203, 213, 225);
imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, $bgColor);

// Subtle noise dots
for ($i = 0; $i < 120; $i++) {
    $dotColor = imagecolorallocate($image, random_int(170, 215), random_int(180, 220), random_int(200, 235));
    imagesetpixel($image, random_int(1, $width - 2), random_int(1, $height - 2), $dotColor);
}

// Subtle interference lines
for ($i = 0; $i < 5; $i++) {
    $lineColor = imagecolorallocate($image, random_int(150, 200), random_int(170, 210), random_int(200, 235));
    imageline(
        $image,
        random_int(0, (int)($width / 3)),
        random_int(0, $height - 1),
        random_int((int)($width * 2 / 3), $width - 1),
        random_int(0, $height - 1),
        $lineColor
    );
}

// Palette for characters (EzSafar Blue, Slate, Deep Orange)
$palette = [
    imagecolorallocate($image, 0, 76, 182),
    imagecolorallocate($image, 15, 23, 42),
    imagecolorallocate($image, 194, 65, 12),
    imagecolorallocate($image, 11, 99, 229),
];

// Locate a system TTF font if available
$fontCandidates = [
    '/usr/share/fonts/truetype/freefont/FreeSansBoldOblique.ttf',
    '/usr/share/fonts/truetype/freefont/FreeMonoBold.ttf',
    '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
];
$fontPath = null;
foreach ($fontCandidates as $candidate) {
    if (is_readable($candidate)) {
        $fontPath = $candidate;
        break;
    }
}

if ($fontPath && function_exists('imagettftext')) {
    $x = 18;
    for ($i = 0; $i < strlen($code); $i++) {
        $angle = random_int(-15, 15);
        $y = random_int(34, 41);
        $color = $palette[$i % count($palette)];
        imagettftext($image, 20, $angle, $x, $y, $color, $fontPath, $code[$i]);
        $x += 25;
    }
} else {
    // Portable fallback without TTF
    $x = 24;
    for ($i = 0; $i < strlen($code); $i++) {
        $y = random_int(14, 22);
        $color = $palette[$i % count($palette)];
        imagechar($image, 5, $x, $y, $code[$i], $color);
        $x += 23;
    }
}

imagerectangle($image, 0, 0, $width - 1, $height - 1, $borderColor);

header('Content-Type: image/png');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: Sat, 26 Jul 1997 05:00:00 GMT');

imagepng($image);
imagedestroy($image);
exit;

