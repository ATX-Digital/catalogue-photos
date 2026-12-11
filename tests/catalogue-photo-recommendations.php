<?php
// Run with php tests/catalogue-photo-recommendations.php. Requires GD with WebP support.
use CataloguePhotos\Recommendations;

if (PHP_SAPI !== 'cli') {
    exit;
}

define('MB_IN_BYTES', 1048576);
require __DIR__ . '/../src/Media.php';
require __DIR__ . '/../src/Recommendations.php';

$postMeta = [];
function get_post_meta($id, $key, $single) { return $GLOBALS['postMeta'][$id][$key] ?? ''; }
function update_post_meta($id, $key, $value) { $GLOBALS['postMeta'][$id][$key] = $value; }
function wp_getimagesize($path) { return getimagesize($path); }
function image_get_intermediate_size($id, $size) { return false; }
function get_attached_file($id, $unfiltered) { return false; }

function check($expected, $actual, $label) {
    if ($expected !== $actual) {
        throw new RuntimeException("$label expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
    echo "PASS: $label\n";
}

function create_fixture($path, $width, $backdrop) {
    $height = intdiv($width, 2);
    $image = imagecreatetruecolor($width, $height);
    imagealphablending($image, false);
    imagesavealpha($image, true);

    if ($backdrop === 'transparent') {
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
    } elseif ($backdrop === 'colour') {
        imagefill($image, 0, 0, imagecolorallocate($image, 70, 125, 185));
        imagefilledrectangle($image, 0, intdiv($height, 2), $width - 1, $height - 1, imagecolorallocate($image, 65, 125, 75));
    } else {
        for ($y = 0; $y < $height; $y++) {
            $grey = 165 + intdiv(37 * $y, $height - 1);
            imageline($image, 0, $y, $width - 1, $y, imagecolorallocate($image, $grey, $grey, $grey));
        }
        if ($backdrop === 'grey with border') {
            imagerectangle($image, 0, 0, $width - 1, $height - 1, imagecolorallocatealpha($image, 183, 183, 183, 65));
        }
    }
    imagefilledellipse($image, intdiv($width, 2), intdiv($height, 2), intdiv($width, 3), intdiv($height, 3), imagecolorallocate($image, 161, 98, 53));
    if (!imagewebp($image, $path, 100)) {
        throw new RuntimeException('Could not write WebP fixture');
    }
}

$cases = [
    ['grey with border', 900, 'cutout'],
    ['grey', 1800, 'resize_cutout'],
    ['transparent', 1800, 'resize'],
    ['colour', 900, 'scene'],
];
$metaKey = '_sidroc_catalog_photo_recommendation';
foreach ($cases as $index => [$backdrop, $width, $expected]) {
    $id = $index + 1;
    $path = tempnam(sys_get_temp_dir(), 'gh-photo-');
    try {
        create_fixture($path, $width, $backdrop);
        $source = ['path' => $path, 'bytes' => filesize($path), 'fingerprint' => hash_file('sha256', $path)];
        if ($index === 0) {
            $postMeta[$id][$metaKey] = ['version' => 4, 'fingerprint' => $source['fingerprint'], 'recommendation' => 'keep'];
        }
        check($expected, Recommendations::inspect($id, $source), "$width px $backdrop backdrop without a medium derivative");
        if ($index === 0) {
            check(true, $postMeta[$id][$metaKey]['version'] > 4, 'Old recommendation refreshed for the same source');
        }
    } finally {
        unlink($path);
    }
}
