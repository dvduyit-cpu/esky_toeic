<?php
// Compose local document images in their original order.
$images = [];
foreach (array_slice($argv, 2) as $source) {
    $image = imagecreatefromstring(file_get_contents($source));
    if (! $image) throw new RuntimeException('Invalid image: '.$source);
    $width = imagesx($image);
    $height = imagesy($image);
    $scale = min(1, 1800 / $width, 5000 / $height);
    if ($scale < 1) {
        $resized = imagescale($image, (int) round($width * $scale), (int) round($height * $scale));
        imagedestroy($image);
        $image = $resized;
    }
    $images[] = $image;
}
$canvas = imagecreatetruecolor(max(array_map('imagesx', $images)), array_sum(array_map('imagesy', $images)));
imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
$y = 0;
foreach ($images as $image) {
    imagecopy($canvas, $image, 0, $y, 0, 0, imagesx($image), imagesy($image));
    $y += imagesy($image);
    imagedestroy($image);
}
if (! imagewebp($canvas, $argv[1], 92)) throw new RuntimeException('Cannot save composed image.');
imagedestroy($canvas);
