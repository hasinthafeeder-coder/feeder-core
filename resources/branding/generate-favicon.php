<?php

declare(strict_types=1);

$logoPath = dirname(__DIR__, 2).'/../feeder-admin/public/assets/img/feeder.png';
$outputDir = __DIR__;

if (! is_file($logoPath)) {
    fwrite(STDERR, "Logo not found: {$logoPath}\n");
    exit(1);
}

$logo = imagecreatefrompng($logoPath);
if ($logo === false) {
    fwrite(STDERR, "Unable to read logo.\n");
    exit(1);
}

imagesavealpha($logo, true);

$srcW = imagesx($logo);
$srcH = imagesy($logo);
$minX = $srcW;
$minY = $srcH;
$maxX = 0;
$maxY = 0;

for ($y = 0; $y < (int) ($srcH * 0.42); $y++) {
    for ($x = 0; $x < $srcW; $x++) {
        $rgb = imagecolorat($logo, $x, $y);
        $alpha = ($rgb & 0x7F000000) >> 24;
        $r = ($rgb >> 16) & 255;
        $g = ($rgb >> 8) & 255;
        $b = $rgb & 255;
        if ($alpha < 120 && $r > 140 && $g < 140 && $b < 90) {
            $minX = min($minX, $x);
            $minY = min($minY, $y);
            $maxX = max($maxX, $x);
            $maxY = max($maxY, $y);
        }
    }
}

$pad = 12;
$minX = max(0, $minX - $pad);
$minY = max(0, $minY - $pad);
$maxX = min($srcW - 1, $maxX + $pad);
$maxY = min($srcH - 1, $maxY + $pad);
$cropW = $maxX - $minX + 1;
$cropH = $maxY - $minY + 1;

$mark = imagecreatetruecolor($cropW, $cropH);
imagealphablending($mark, false);
imagesavealpha($mark, true);
$transparent = imagecolorallocatealpha($mark, 0, 0, 0, 127);
imagefilledrectangle($mark, 0, 0, $cropW, $cropH, $transparent);

for ($y = 0; $y < $cropH; $y++) {
    for ($x = 0; $x < $cropW; $x++) {
        $rgb = imagecolorat($logo, $minX + $x, $minY + $y);
        $r = ($rgb >> 16) & 255;
        $g = ($rgb >> 8) & 255;
        $b = $rgb & 255;
        if ($r > 80 && $r > $g + 20 && $r > $b + 20) {
            $color = imagecolorallocatealpha($mark, $r, $g, $b, 0);
            imagesetpixel($mark, $x, $y, $color);
        }
    }
}

function createCanvas(int $size): GdImage
{
    $canvas = imagecreatetruecolor($size, $size);
    imagealphablending($canvas, false);
    imagesavealpha($canvas, true);
    $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
    imagefilledrectangle($canvas, 0, 0, $size, $size, $transparent);
    imagealphablending($canvas, true);

    return $canvas;
}

function fillRoundedRect(GdImage $image, int $size, int $radius, int $color): void
{
    imagefilledrectangle($image, $radius, 0, $size - $radius - 1, $size - 1, $color);
    imagefilledrectangle($image, 0, $radius, $size - 1, $size - $radius - 1, $color);
    imagefilledellipse($image, $radius, $radius, $radius * 2, $radius * 2, $color);
    imagefilledellipse($image, $size - $radius - 1, $radius, $radius * 2, $radius * 2, $color);
    imagefilledellipse($image, $radius, $size - $radius - 1, $radius * 2, $radius * 2, $color);
    imagefilledellipse($image, $size - $radius - 1, $size - $radius - 1, $radius * 2, $radius * 2, $color);
}

function renderIcon(GdImage $mark, int $size): GdImage
{
    $canvas = createCanvas($size);
    $background = imagecolorallocate($canvas, 255, 255, 255);
    $radius = max(2, (int) round($size * 0.18));
    fillRoundedRect($canvas, $size, $radius, $background);

    $markW = imagesx($mark);
    $markH = imagesy($mark);
    $target = (int) round($size * 0.78);
    $scale = min($target / $markW, $target / $markH);
    $drawW = max(1, (int) round($markW * $scale));
    $drawH = max(1, (int) round($markH * $scale));
    $dstX = (int) floor(($size - $drawW) / 2);
    $dstY = (int) floor(($size - $drawH) / 2);

    imagecopyresampled($canvas, $mark, $dstX, $dstY, 0, 0, $drawW, $drawH, $markW, $markH);

    return $canvas;
}

function savePng(GdImage $image, string $path): void
{
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagepng($image, $path, 6);
}

function writeIco(array $pngPaths, string $outputPath): void
{
    $count = count($pngPaths);
    $binary = pack('vvv', 0, 1, $count);
    $offset = 6 + (16 * $count);
    $payloads = [];

    foreach ($pngPaths as $pngPath) {
        $png = file_get_contents($pngPath);
        $info = getimagesize($pngPath);
        $width = $info[0] >= 256 ? 0 : $info[0];
        $height = $info[1] >= 256 ? 0 : $info[1];
        $payloads[] = $png;
        $binary .= pack('CCCCvvVV', $width, $height, 0, 0, 1, 32, strlen($png), $offset);
        $offset += strlen($png);
    }

    foreach ($payloads as $png) {
        $binary .= $png;
    }

    file_put_contents($outputPath, $binary);
}

$icon16 = renderIcon($mark, 16);
$icon32 = renderIcon($mark, 32);
$icon180 = renderIcon($mark, 180);

savePng($icon16, $outputDir.'/favicon.png');
savePng($icon32, $outputDir.'/favicon-32x32.png');
savePng($icon180, $outputDir.'/apple-touch-icon.png');
writeIco([
    $outputDir.'/favicon.png',
    $outputDir.'/favicon-32x32.png',
], $outputDir.'/favicon.ico');

imagedestroy($logo);
imagedestroy($mark);
imagedestroy($icon16);
imagedestroy($icon32);
imagedestroy($icon180);

echo "Generated Feeder favicon assets in {$outputDir}\n";
