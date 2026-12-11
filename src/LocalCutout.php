<?php

namespace CataloguePhotos;

use WP_Error;

final class LocalCutout
{
    public static function available(): bool
    {
        return function_exists('imagecreatefromstring') && function_exists('imagepng');
    }

    public static function createDraft(array $source): string|WP_Error
    {
        if (!self::available()) {
            return new WP_Error('local_cutout_unavailable', __('Local background removal requires PHP GD with PNG support.', 'catalogue-photos'));
        }

        $bytes = file_get_contents($source['path']);
        if ($bytes === false || hash('sha256', $bytes) !== ($source['scaled_digest'] ?? $source['digest'])) {
            return new WP_Error('source_changed', __('The source photo changed before background removal.', 'catalogue-photos'));
        }
        $image = @imagecreatefromstring($bytes);
        unset($bytes);
        if (!$image || !imagepalettetotruecolor($image)) {
            return new WP_Error('local_cutout_decode', __('Could not open this image for local background removal.', 'catalogue-photos'));
        }
        [$width, $height] = wp_constrain_dimensions(imagesx($image), imagesy($image), Media::CATALOGUE_SIZE, Media::CATALOGUE_SIZE);
        if ($width !== imagesx($image) || $height !== imagesy($image)) {
            $image = imagescale($image, $width, $height, IMG_BILINEAR_FIXED);
            if (!$image) {
                return new WP_Error('local_cutout_resize', __('Could not resize the photo for local background removal.', 'catalogue-photos'));
            }
        }

        $mask = imagecreate($width, $height);
        if (!$mask) {
            return new WP_Error('local_cutout_mask', __('Could not create the local background mask.', 'catalogue-photos'));
        }
        imagecolorallocate($mask, 0, 0, 0);
        $white = imagecolorallocate($mask, 255, 255, 255);
        $edge = imagecolorallocate($mask, 255, 0, 0);
        $floor = self::backgroundFloor($image, $width - 1, $height - 1);
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $colour = imagecolorat($image, $x, $y);
                if (($colour >> 24) === 0 && (($colour >> 16) & 255) >= $floor && (($colour >> 8) & 255) >= $floor && ($colour & 255) >= $floor) {
                    imagesetpixel($mask, $x, $y, $white);
                }
            }
        }

        // Select only white areas connected to the outside of the photo. Enclosed highlights remain intact.
        for ($x = 0; $x < $width; $x++) {
            foreach ([0, $height - 1] as $y) {
                if (imagecolorat($mask, $x, $y) === $white) {
                    imagefill($mask, $x, $y, $edge);
                }
            }
        }
        for ($y = 0; $y < $height; $y++) {
            foreach ([0, $width - 1] as $x) {
                if (imagecolorat($mask, $x, $y) === $white) {
                    imagefill($mask, $x, $y, $edge);
                }
            }
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);
        $transparent = imagecolorallocatealpha($image, 255, 255, 255, 127);
        $removed = 0;
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                if (imagecolorat($mask, $x, $y) === $edge) {
                    imagesetpixel($image, $x, $y, $transparent);
                    $removed++;
                }
            }
        }
        $pixels = $width * $height;
        if ($removed < $pixels * 0.05 || $removed > $pixels * 0.95) {
            return new WP_Error('local_cutout_uncertain', __('Could not isolate a plain white background. Try a clearer source or keep the original.', 'catalogue-photos'));
        }

        ob_start();
        $saved = imagepng($image);
        $draft = (string) ob_get_clean();
        return $saved && Media::type($draft) === 'image/png' && Cutouts::hasTransparency($draft)
            ? $draft : new WP_Error('local_cutout_output', __('Could not save a usable local background-removal draft.', 'catalogue-photos'));
    }

    private static function backgroundFloor(\GdImage $image, int $right, int $bottom): int
    {
        $levels = [];
        for ($index = 0; $index <= 16; $index++) {
            $x = intdiv($right * $index, 16);
            $y = intdiv($bottom * $index, 16);
            foreach ([[$x, 0], [$x, $bottom], [0, $y], [$right, $y]] as [$column, $row]) {
                $colour = imagecolorat($image, $column, $row);
                $levels[] = min(($colour >> 16) & 255, ($colour >> 8) & 255, $colour & 255);
            }
        }
        sort($levels);

        // Allow slight variation on off-white backdrops while keeping the cutout limited to near-white pixels.
        return max(245, min(250, $levels[intdiv(count($levels), 2)] - 2));
    }
}
