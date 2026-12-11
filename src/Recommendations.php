<?php

namespace CataloguePhotos;

final class Recommendations
{
    private const META = '_sidroc_catalog_photo_recommendation';
    public const PRODUCT_INDEX = '_sidroc_catalog_photo_index';
    private const VERSION = 5;

    public static function labels(): array
    {
        return [
            'published' => __('Replacement live', 'catalogue-photos'),
            'draft' => __('Draft ready', 'catalogue-photos'),
            'processing' => __('Photo request in progress', 'catalogue-photos'),
            'original' => __('Original selected', 'catalogue-photos'),
            'keep' => __('No change suggested', 'catalogue-photos'),
            'resize' => __('Resize', 'catalogue-photos'),
            'resize_cutout' => __('Resize and remove background', 'catalogue-photos'),
            'resize_scene' => __('Resize and review photo style', 'catalogue-photos'),
            'cutout' => __('Remove background', 'catalogue-photos'),
            'scene' => __('Review photo style', 'catalogue-photos'),
            'generate' => __('Review for generation', 'catalogue-photos'),
            'missing' => __('Needs a source photo', 'catalogue-photos'),
        ];
    }

    public static function filterCodes(string $filter): array
    {
        return match ($filter) {
            'attention' => ['generate', 'cutout', 'resize', 'resize_cutout', 'resize_scene', 'scene', 'missing', 'draft'],
            'resize' => ['resize', 'resize_cutout', 'resize_scene'],
            'cutout' => ['cutout', 'resize_cutout'],
            'scene' => ['scene', 'resize_scene'],
            default => isset(self::labels()[$filter]) ? [$filter] : [],
        };
    }

    public static function exclusions(array $codes, bool $excludeLive = false): array
    {
        if ($excludeLive) {
            $codes[] = 'published';
        }

        return array_values(array_intersect(array_keys(self::labels()), array_filter($codes, 'is_string')));
    }

    public static function excludedCodes(array $codes, bool $excludeLive = false): array
    {
        return array_values(array_unique(array_merge(...array_map(self::filterCodes(...), self::exclusions($codes, $excludeLive)))));
    }

    public static function forPhoto(int $attachment, bool $finishBackground = false): string
    {
        if (!$attachment) {
            return 'missing';
        }

        $source = Cutouts::source($attachment);
        $selection = Media::selection($attachment);
        if ($selection !== null) {
            return $selection === $attachment ? 'original' : 'published';
        }
        $ignoreReadyResize = $finishBackground && self::inspect($attachment, $source) === 'resize_cutout';
        $status = Jobs::photoStatus($attachment, $source['path'], $ignoreReadyResize);
        if ($status !== '') {
            return $status;
        }

        return self::inspect($attachment, $source);
    }

    public static function inspect(int $attachment, ?array $source = null): string
    {
        $source ??= Cutouts::source($attachment);
        $cached = get_post_meta($attachment, self::META, true);
        if (is_array($cached) && $cached['fingerprint'] === $source['fingerprint'] && $cached['version'] === self::VERSION) {
            return $cached['recommendation'];
        }

        $size = $source['path'] !== '' ? wp_getimagesize($source['path']) : false;
        $recommendation = match (true) {
            !$size, !in_array($size['mime'], ['image/jpeg', 'image/png', 'image/webp'], true) => 'missing',
            max($size[0], $size[1]) < 700 || min($size[0], $size[1]) < 360 => 'generate',
            max($size[0], $size[1]) > Media::CATALOGUE_SIZE => match (self::background($attachment, $source, $size)) {
                'cutout' => 'resize_cutout',
                'scene' => 'resize_scene',
                default => 'resize',
            },
            default => self::background($attachment, $source, $size),
        };

        update_post_meta($attachment, self::META, [
            'version' => self::VERSION, 'fingerprint' => $source['fingerprint'], 'recommendation' => $recommendation,
        ]);

        return $recommendation;
    }

    public static function explanation(string $recommendation): string
    {
        return match ($recommendation) {
            'published' => __('The approved replacement is in use on the storefront.', 'catalogue-photos'),
            'draft' => __('Open the draft to compare it with the original.', 'catalogue-photos'),
            'processing' => __('A request for this photo is queued or processing.', 'catalogue-photos'),
            'original' => __('You selected the source photo for the storefront.', 'catalogue-photos'),
            'generate' => __('Low resolution. Look for a better source or request a studio draft for review.', 'catalogue-photos'),
            'resize' => __('Larger than the 1,536 px catalogue size.', 'catalogue-photos'),
            'resize_cutout' => __('Larger than the 1,536 px catalogue size, with a white or grey studio background that could be removed.', 'catalogue-photos'),
            'resize_scene' => __('Larger than the 1,536 px catalogue size. Review the background and framing as well.', 'catalogue-photos'),
            'cutout' => __('White or grey studio background detected. Compare pale edges, fine details and labels with the original after background removal.', 'catalogue-photos'),
            'scene' => __('Review the setting and framing. Keep a useful photo of the product in use, or request a studio draft when you need a standalone product shot.', 'catalogue-photos'),
            'missing' => __('Add an accessible JPEG, PNG, or WebP photo.', 'catalogue-photos'),
            default => __('The size and background checks found no automatic action.', 'catalogue-photos'),
        };
    }

    public static function backgroundAfterResize(string $recommendation): string
    {
        return match ($recommendation) {
            'resize_cutout' => __('Background removal is still suggested.', 'catalogue-photos'),
            'resize_scene' => __('The background and framing still need review.', 'catalogue-photos'),
            default => '',
        };
    }

    public static function index(int $product, array $flags): void
    {
        $flags = array_unique($flags ?: ['missing']);
        sort($flags);
        update_post_meta($product, self::PRODUCT_INDEX, implode('|', $flags));
    }

    public static function refreshProduct(int $product): void
    {
        if (get_post_type($product) === 'product') {
            self::index($product, array_map(self::forPhoto(...), array_keys(Media::originals($product))));
        }
    }

    private static function background(int $attachment, array $source, array $size): string
    {
        if (!function_exists('imagecreatefromstring')) {
            return 'keep';
        }

        $medium = image_get_intermediate_size($attachment, 'medium');
        $attached = get_attached_file($attachment, true);
        $sample = $medium && $attached ? realpath(dirname($attached) . '/' . wp_basename($medium['file'])) : false;
        $dimensions = $sample && dirname($sample) === dirname($source['path']) ? wp_getimagesize($sample) : false;
        // A JPEG derivative can flatten a transparent original. Converted uploads may also have no medium size.
        if (!$dimensions || $dimensions[0] * $dimensions[1] > 1_000_000 || filesize($sample) > 2 * MB_IN_BYTES
            || ($dimensions['mime'] === 'image/jpeg' && $size['mime'] !== 'image/jpeg')) {
            if (!Media::fitsSourceLimits($source, $size)) {
                return 'keep';
            }
            $sample = $source['path'];
        }

        $bytes = file_get_contents($sample);
        $image = $bytes !== false ? @imagecreatefromstring($bytes) : false;
        if (!$image) {
            return 'keep';
        }

        $width = imagesx($image);
        $height = imagesy($image);
        // Sample inside the frame. Some opaque WebPs have a one-pixel translucent export border.
        $insetX = intdiv($width, 50);
        $insetY = intdiv($height, 50);
        $transparent = 0;
        $neutralEdges = [];
        for ($i = 1; $i <= 8; $i++) {
            $x = (int) floor($width * $i / 9);
            $y = (int) floor($height * $i / 9);
            foreach ([[$x, $insetY], [$x, $height - 1 - $insetY], [$insetX, $y], [$width - 1 - $insetX, $y]] as [$edgeX, $edgeY]) {
                $color = imagecolorsforindex($image, imagecolorat($image, $edgeX, $edgeY));
                $low = min($color['red'], $color['green'], $color['blue']);
                if ($color['alpha'] <= 10 && $low >= 150 && max($color['red'], $color['green'], $color['blue']) - $low <= 18) {
                    $neutralEdges[] = $low;
                }
                $transparent += $color['alpha'] > 10;
            }
        }
        if ($transparent >= 4) {
            return 'keep';
        }
        if (count($neutralEdges) < 28) {
            return 'scene';
        }

        // Ignore isolated edge details and allow a soft lighting gradient across a studio sweep.
        sort($neutralEdges);
        $darkEdge = $neutralEdges[2];
        $lightEdge = $neutralEdges[count($neutralEdges) - 3];
        if ($lightEdge - $darkEdge > 50) {
            return 'scene';
        }
        $foreground = 0;
        // Sample the full frame so narrow and pale subjects are not missed by a diagonal.
        for ($row = 1; $row <= 24; $row++) {
            for ($column = 1; $column <= 24; $column++) {
                if (self::foreground($image, (int) floor($width * $column / 25), (int) floor($height * $row / 25), $darkEdge, $lightEdge) && ++$foreground >= 4) {
                    return 'cutout';
                }
            }
        }

        // Thin products can fit entirely between grid samples. Check rows and columns at full sample resolution.
        for ($line = 1; $line <= 8; $line++) {
            $y = (int) floor($height * $line / 9);
            $x = (int) floor($width * $line / 9);
            for ($column = 1; $column < $width - 1; $column++) {
                if (self::foreground($image, $column, $y, $darkEdge, $lightEdge) && ++$foreground >= 4) {
                    return 'cutout';
                }
            }
            for ($row = 1; $row < $height - 1; $row++) {
                if (self::foreground($image, $x, $row, $darkEdge, $lightEdge) && ++$foreground >= 4) {
                    return 'cutout';
                }
            }
        }

        return 'scene';
    }

    private static function foreground(\GdImage $image, int $x, int $y, int $darkEdge, int $lightEdge): bool
    {
        $color = imagecolorsforindex($image, imagecolorat($image, $x, $y));
        $low = min($color['red'], $color['green'], $color['blue']);

        return $color['alpha'] <= 10 && ($low <= $darkEdge - 12 || $low >= $lightEdge + 12
            || max($color['red'], $color['green'], $color['blue']) - $low > 20);
    }
}
