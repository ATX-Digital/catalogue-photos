<?php

namespace CataloguePhotos;

use WP_Error;

final class Media
{
    public const CATALOGUE_SIZE = 1536;
    private const SELECTION = '_sidroc_catalog_photo_selection';
    private const GALLERY_ORDER = '_sidroc_catalog_storefront_gallery_order';
    public const TRANSPARENT = '_sidroc_catalog_photo_transparent';
    // Leave room for detailed 2000 px PNG drafts while staying within a MEDIUMBLOB.
    public const MAX_DRAFT = 12 * MB_IN_BYTES;

    /** Return an explicit storefront selection, or null to use the normal image pipeline. */
    public static function selection(int $id): ?int
    {
        $selection = $id ? get_post_meta($id, self::SELECTION, true) : null;
        if (!is_array($selection) || Cutouts::source($id)['fingerprint'] !== $selection['fingerprint']) {
            return null;
        }

        $selected = (int) $selection['attachment'];
        $file = $selected !== $id ? get_attached_file($selected, true) : false;

        return $file && is_file($file) ? $selected : $id;
    }

    public static function select(int $id, int $selected, string $fingerprint): bool
    {
        if ($fingerprint === '' || Cutouts::source($id)['fingerprint'] !== $fingerprint) {
            return false;
        }

        $selection = ['attachment' => $selected, 'fingerprint' => $fingerprint];

        return get_post_meta($id, self::SELECTION, true) === $selection
            || update_post_meta($id, self::SELECTION, $selection) !== false;
    }

    public static function originals(int $product): array
    {
        $post = get_post($product);
        if (!$post || $post->post_type !== 'product' || in_array($post->post_status, ['trash', 'auto-draft'], true)) {
            return [];
        }

        $photos = [];
        $featured = (int) get_post_thumbnail_id($product);
        if ($featured) {
            $photos[$featured] = __('Featured', 'catalogue-photos');
        }
        foreach (self::gallerySources($product) as $id) {
            $photos[$id] ??= __('Gallery', 'catalogue-photos');
        }
        $item = wc_get_product($product);
        if ($item && $item->is_type('variable')) {
            $children = $item->get_children();
            update_meta_cache('post', $children);
            foreach ($children as $child) {
                $id = (int) get_post_thumbnail_id($child);
                if ($id) {
                    $photos[$id] ??= __('Variation', 'catalogue-photos');
                }
            }
        }

        return $photos;
    }

    public static function gallerySources(int $product): array
    {
        $images = explode(',', (string) get_post_meta($product, '_product_image_gallery', true));

        return array_values(array_unique(array_filter(array_map('absint', $images))));
    }

    public static function galleryOrder(int $product, array $images): array
    {
        $saved = get_post_meta($product, self::GALLERY_ORDER, true);
        if (!is_array($saved) || !$saved) {
            return $images;
        }

        $ordered = array_intersect($saved, $images);

        return [...array_values($ordered), ...array_values(array_diff($images, $ordered))];
    }

    public static function saveGalleryOrder(int $product, array $order, bool $reset): array|WP_Error
    {
        $sources = self::gallerySources($product);
        if ($reset || $order === $sources) {
            delete_post_meta($product, self::GALLERY_ORDER);
            clean_post_cache($product);

            return $sources;
        }

        if (count($order) !== count($sources) || array_diff($order, $sources) || array_diff($sources, $order)) {
            return new WP_Error('gallery_changed', __('The source gallery changed. Reload the product before saving its storefront order.', 'catalogue-photos'));
        }
        if (get_post_meta($product, self::GALLERY_ORDER, true) !== $order
            && update_post_meta($product, self::GALLERY_ORDER, $order) === false) {
            return new WP_Error('gallery_order_save', __('Could not save the storefront order.', 'catalogue-photos'));
        }

        clean_post_cache($product);

        return $order;
    }

    public static function source(int $id, string $operation = ''): array|WP_Error
    {
        $original = Cutouts::source($id);
        $source = $original;
        $size = self::imageSize($source);
        if (in_array($operation, ['resize', 'cutout', 'local_cutout', 'generate'], true) && $size && !self::fitsSourceLimits($source, $size)
            && ($scaled = Cutouts::scaledSource($id, $original))) {
            $source = $scaled;
            $size = self::imageSize($source);
            $source['scaled_fingerprint'] = $source['fingerprint'];
            $source['fingerprint'] = $original['fingerprint'];
        }
        if (!$size || !self::fitsSourceLimits($source, $size)) {
            return new WP_Error('invalid_source', __('Use a local JPEG, PNG or WebP photo up to 12 MB and 16 megapixels.', 'catalogue-photos'));
        }

        $digest = hash_file('sha256', $source['path']);
        if ($digest === false || !self::sourceIsCurrent($id, $source)) {
            return new WP_Error('changed_source', __('The source photo changed. Reload the page and try again.', 'catalogue-photos'));
        }
        if (isset($source['scaled_fingerprint'])) {
            $source['scaled_digest'] = $digest;
            // Keep the existing hash so previously queued and approved resizes stay linked to this source.
            $digest = hash('sha256', 'scaled-resize|' . $original['fingerprint'] . '|' . $digest);
        }

        return $source + ['digest' => $digest, 'mime' => $size['mime'], 'width' => $size[0], 'height' => $size[1]];
    }

    private static function imageSize(array $source): array|false
    {
        $size = $source['path'] !== '' ? wp_getimagesize($source['path']) : false;

        return $size && in_array($size['mime'], ['image/jpeg', 'image/png', 'image/webp'], true) ? $size : false;
    }

    public static function fitsSourceLimits(array $source, array $size): bool
    {
        return $source['bytes'] <= 12 * MB_IN_BYTES && $size[0] * $size[1] <= 16_000_000;
    }

    public static function sourceIsCurrent(int $id, array $source): bool
    {
        $original = Cutouts::source($id);
        if ($source['fingerprint'] !== $original['fingerprint']) {
            return false;
        }
        if (!isset($source['scaled_fingerprint'])) {
            return true;
        }

        $scaled = Cutouts::scaledSource($id, $original);
        return $scaled && $source['scaled_fingerprint'] === $scaled['fingerprint']
            && (!isset($source['scaled_digest']) || $source['scaled_digest'] === hash_file('sha256', $scaled['path']));
    }

    public static function resize(array $source): string|WP_Error
    {
        $editor = wp_get_image_editor($source['path']);
        if (is_wp_error($editor)) {
            return $editor;
        }

        if (max($source['width'], $source['height']) > self::CATALOGUE_SIZE) {
            $resized = $editor->resize(self::CATALOGUE_SIZE, self::CATALOGUE_SIZE, false);
            if (is_wp_error($resized)) {
                return $resized;
            }
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        $temp = wp_tempnam('catalog-photo');
        if (!$temp) {
            return new WP_Error('resize_temp', __('Could not create a temporary photo file.', 'catalogue-photos'));
        }

        $target = $temp . '.webp';
        try {
            $editor->set_quality(88);
            $saved = $editor->save($target, 'image/webp');
            if (is_wp_error($saved)) {
                return $saved;
            }

            $bytes = file_get_contents($target);

            return $bytes !== false ? $bytes : new WP_Error('resize_read', __('Could not read the resized photo.', 'catalogue-photos'));
        } finally {
            wp_delete_file($temp);
            if (is_file($target)) {
                wp_delete_file($target);
            }
        }
    }

    public static function type(string $bytes): string
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_DRAFT) {
            return '';
        }

        $size = @getimagesizefromstring($bytes);

        return $size && $size[0] * $size[1] <= 16_000_000 && in_array($size['mime'], ['image/png', 'image/webp'], true)
            ? $size['mime'] : '';
    }

    public static function publishedDraft(int $attachment): string
    {
        if (!$attachment) {
            return '';
        }

        // Use the original inside uploads, including when WordPress serves a scaled copy.
        $file = Cutouts::source($attachment);
        if ($file['bytes'] < 1 || $file['bytes'] > self::MAX_DRAFT || !is_readable($file['path'])) {
            return '';
        }

        $bytes = @file_get_contents($file['path'], false, null, 0, self::MAX_DRAFT + 1);

        return is_string($bytes) && self::type($bytes) !== '' ? $bytes : '';
    }

    public static function thumbnail(string $bytes): string
    {
        $source = function_exists('imagecreatefromstring') ? @imagecreatefromstring($bytes) : false;
        if (!$source) {
            return '';
        }
        [$width, $height] = wp_constrain_dimensions(imagesx($source), imagesy($source), 160, 160);
        $image = imagecreatetruecolor($width, $height);
        if (!$image) {
            return '';
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagecopyresampled($image, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    public static function publish(int $source, string $bytes): int|WP_Error
    {
        $mime = self::type($bytes);
        if ($mime === '') {
            return new WP_Error('invalid_draft', __('The draft image is invalid or exceeds the 8 MB draft limit.', 'catalogue-photos'));
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $temp = wp_tempnam('catalog-photo');
        if (!$temp) {
            return new WP_Error('draft_temp', __('Could not create a temporary draft file.', 'catalogue-photos'));
        }

        $ext = $mime === 'image/webp' ? 'webp' : 'png';
        try {
            if (file_put_contents($temp, $bytes) !== strlen($bytes)) {
                return new WP_Error('draft_write', __('Could not save the draft image.', 'catalogue-photos'));
            }

            $id = media_handle_sideload([
                'name' => 'catalog-photo-' . substr(hash('sha256', $bytes), 0, 18) . '.' . $ext,
                'tmp_name' => $temp,
            ], 0, null, ['post_title' => get_post_field('post_title', $source)]);
            if (is_wp_error($id)) {
                return $id;
            }

            update_post_meta($id, '_wp_attachment_image_alt', get_post_meta($source, '_wp_attachment_image_alt', true));
            if (Cutouts::hasTransparency($bytes)) {
                update_post_meta($id, self::TRANSPARENT, 1);
            }

            return $id;
        } finally {
            if (is_file($temp)) {
                wp_delete_file($temp);
            }
        }
    }
}
