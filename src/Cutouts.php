<?php

namespace CataloguePhotos;

use Automattic\WooCommerce\StoreApi\SchemaController;
use Automattic\WooCommerce\StoreApi\Schemas\V1\ImageAttachmentSchema;
use Automattic\WooCommerce\StoreApi\StoreApi;
use WP_Error;
use WP_Post;

final class Cutouts
{
    public const ACTION = 'sidroc_scan_product_cutouts';
    private const GROUP = 'sidroc-product-images';
    private const STATE = '_sidroc_cutout_state';
    private const CONTENT = '_sidroc_cutout_content';
    private const KEEP_ORIGINAL = '_sidroc_cutout_keep_original';
    private const CURSOR = 'sidroc_cutout_scan_cursor';
    private const PAUSED = 'sidroc_cutout_provider_paused';
    private const VERSION = '1';
    private const MAX_BYTES = 12 * MB_IN_BYTES;
    private const MAX_PIXELS = 16000000;

    public static function register(): void
    {
        add_action('action_scheduler_init', self::schedule(...));
        add_action('action_scheduler_ensure_recurring_actions', self::schedule(...));
        add_action(self::ACTION, self::scan(...));

        add_filter('woocommerce_product_get_image_id', self::storefrontImage(...), 20);
        add_filter('woocommerce_product_variation_get_image_id', self::storefrontImage(...), 20);
        add_filter('woocommerce_product_get_gallery_image_ids', self::storefrontGallery(...), 20, 2);
        add_filter('woocommerce_product_variation_get_gallery_image_ids', self::storefrontGallery(...), 20);
        add_filter('woocommerce_store_api_cart_item_images', self::cartImages(...), 20);
        add_filter('catalogue_photos_display_id', self::displayId(...));
        add_filter('wp_get_attachment_image_attributes', self::imageAttributes(...), 20, 2);
        add_filter('attachment_fields_to_edit', self::attachmentFields(...), 10, 2);
        add_filter('attachment_fields_to_save', self::saveAttachmentFields(...), 10, 2);
    }

    public static function schedule(): void
    {
        if (self::automationEnabled() && !as_has_scheduled_action(self::ACTION, [], self::GROUP)) {
            as_schedule_recurring_action(time() + MINUTE_IN_SECONDS, 2 * MINUTE_IN_SECONDS, self::ACTION, [], self::GROUP, true);
        }
    }

    public static function scan(): void
    {
        global $wpdb;

        if (!self::automationEnabled() || get_transient(self::PAUSED)) {
            return;
        }

        $lock = 'sidroc-cutouts-' . md5(DB_NAME . '/' . $wpdb->prefix);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) {
            return;
        }

        try {
            $cursor = (int) get_option(self::CURSOR, 0);
            $products = $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_type IN ('product', 'product_variation')
                AND post_status IN ('publish', 'private', 'draft', 'pending', 'future')
                ORDER BY ID ASC LIMIT 100",
                $cursor
            ));
            update_meta_cache('post', $products);

            // Limit calls and decoding work during the initial catalog pass.
            $remaining = self::connection()['worker'] ? 1 : 5;
            $deadline = microtime(true) + 15;
            foreach ($products as $productId) {
                $images = explode(',', (string) get_post_meta($productId, '_product_image_gallery', true));
                $images[] = get_post_meta($productId, '_thumbnail_id', true);

                foreach (array_unique(array_filter(array_map('absint', $images))) as $imageId) {
                    $remaining -= (int) self::process($imageId);
                    if ($remaining <= 0 || microtime(true) >= $deadline || get_transient(self::PAUSED)) {
                        update_option(self::CURSOR, $cursor, false);
                        return;
                    }
                }
                $cursor = (int) $productId;
            }

            update_option(self::CURSOR, count($products) < 100 ? 0 : $cursor, false);
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    public static function storefrontImage(int|string $id): int|string
    {
        return self::isStorefront() ? self::displayId((int) $id) : $id;
    }

    public static function storefrontGallery(array $ids, ?\WC_Product $product = null): array
    {
        if (!self::isStorefront()) {
            return $ids;
        }

        return array_map(self::displayId(...), $product ? Media::galleryOrder($product->get_id(), $ids) : $ids);
    }

    public static function cartImages(mixed $images): mixed
    {
        if (!wp_is_serving_rest_request() || !is_array($images)) {
            return $images;
        }

        // Embedded cart responses can also be generated outside a storefront request.
        $schema = null;
        foreach ($images as $index => $image) {
            $original = (int) ($image->id ?? 0);
            $display = self::displayId($original);
            if ($display === $original) {
                continue;
            }

            $schema ??= StoreApi::container()->get(SchemaController::class)->get(ImageAttachmentSchema::IDENTIFIER);
            $images[$index] = $schema->get_item_response($display) ?? $image;
        }

        return $images;
    }

    public static function displayId(int $id): int
    {
        $selection = Media::selection($id);
        if ($selection !== null) {
            return $selection;
        }

        $state = self::state($id);
        $cutout = (int) ($state['cutout'] ?? 0);
        if (!$cutout || !str_starts_with($state['hash'] ?? '', self::VERSION . ':') || get_post_meta($id, self::KEEP_ORIGINAL, true)) {
            return $id;
        }

        $path = get_attached_file($cutout, true);
        return $path && is_file($path) && self::source($id)['fingerprint'] === $state['fingerprint']
            ? $cutout
            : $id;
    }

    public static function imageAttributes(array $attributes, WP_Post $attachment): array
    {
        if (get_post_meta($attachment->ID, self::CONTENT, true) || !empty(self::state($attachment->ID)['transparent'])
            || get_post_meta($attachment->ID, Media::TRANSPARENT, true)) {
            $attributes['class'] = trim(($attributes['class'] ?? '') . ' sidroc-product-cutout');
        }

        return $attributes;
    }

    public static function attachmentFields(array $fields, WP_Post $attachment): array
    {
        if (!self::state($attachment->ID) || !current_user_can('edit_post', $attachment->ID)) {
            return $fields;
        }

        $keepOriginal = (bool) get_post_meta($attachment->ID, self::KEEP_ORIGINAL, true);
        $fields['sidroc_cutout_keep_original'] = [
            'label' => __('Catalog photo', 'catalogue-photos'),
            'input' => 'html',
            'html' => sprintf(
                '<select name="attachments[%1$d][sidroc_cutout_keep_original]" id="attachments-%1$d-sidroc_cutout_keep_original">'
                . '<option value="0"%2$s>%3$s</option><option value="1"%4$s>%5$s</option></select>',
                $attachment->ID,
                selected($keepOriginal, false, false),
                esc_html__('Use automatic cutout when available', 'catalogue-photos'),
                selected($keepOriginal, true, false),
                esc_html__('Keep original', 'catalogue-photos'),
            ),
        ];

        return $fields;
    }

    public static function saveAttachmentFields(array $post, array $fields): array
    {
        $id = (int) $post['ID'];
        if (isset($fields['sidroc_cutout_keep_original']) && current_user_can('edit_post', $id)) {
            if ($fields['sidroc_cutout_keep_original'] === '1') {
                update_post_meta($id, self::KEEP_ORIGINAL, 1);
            } else {
                delete_post_meta($id, self::KEEP_ORIGINAL);
            }
        }

        return $post;
    }

    private static function isStorefront(): bool
    {
        // ACF sets this only while rendering a block, including preloaded and AJAX editor previews.
        if (function_exists('acf_get_data') && acf_get_data('acf_doing_block_preview')) {
            return true;
        }

        if (wp_is_serving_rest_request()) {
            $route = $GLOBALS['wp']->query_vars['rest_route'] ?? '';
            return str_starts_with($route, '/wc/store/') || str_starts_with($route, '/wp/v2/block-renderer/');
        }

        return !is_admin() && !wp_doing_cron() && !defined('WP_CLI');
    }

    private static function state(int $id): array
    {
        return $id ? (array) get_post_meta($id, self::STATE, true) : [];
    }

    public static function source(int $id): array
    {
        return self::localFile(wp_get_original_image_path($id, true));
    }

    public static function scaledSource(int $id, array $original): ?array
    {
        $scaled = self::localFile(get_attached_file($id, true));

        return $original['path'] !== '' && $scaled['path'] !== '' && $scaled['path'] !== $original['path']
            && dirname($scaled['path']) === dirname($original['path']) ? $scaled : null;
    }

    private static function localFile(string|false $file): array
    {
        $root = realpath(wp_get_upload_dir()['basedir']);
        $path = $file ? realpath($file) : false;
        clearstatcache(true, $path ?: '');
        $stat = $root && $path && str_starts_with($path, $root . DIRECTORY_SEPARATOR) && is_file($path)
            ? stat($path)
            : false;

        return [
            'path' => $stat ? $path : '',
            'bytes' => $stat['size'] ?? 0,
            'fingerprint' => $stat ? implode(':', [$path, $stat['size'], $stat['mtime'], $stat['ctime'], $stat['ino']]) : '',
        ];
    }

    /** Return true when inspection or processing used part of the batch budget. */
    public static function process(int $id): bool
    {
        $connection = self::connection();
        $source = self::source($id);
        if (!$connection || !$source['path'] || get_transient(self::PAUSED) || get_post_meta($id, self::KEEP_ORIGINAL, true)
            || Media::selection($id) !== null) {
            return false;
        }

        $state = self::state($id);
        $path = $source['path'];
        $sameFile = ($state['fingerprint'] ?? '') === $source['fingerprint']
            && str_starts_with($state['hash'] ?? self::VERSION . ':', self::VERSION . ':');
        if ($sameFile && (($state['skip'] ?? false) || ($state['retry'] ?? 0) > time() ||
            self::displayId($id) !== $id)) {
            return false;
        }

        $image = wp_getimagesize($path);
        if ($image && ($source['bytes'] > self::MAX_BYTES || $image[0] * $image[1] > self::MAX_PIXELS)) {
            // WordPress keeps an optimized display copy for oversized originals.
            if ($scaled = self::scaledSource($id, $source)) {
                $path = $scaled['path'];
                $image = wp_getimagesize($path);
            }
        }

        if (!$image || !in_array($image['mime'], ['image/jpeg', 'image/png', 'image/webp'], true) ||
            filesize($path) > self::MAX_BYTES || $image[0] * $image[1] > self::MAX_PIXELS) {
            update_post_meta($id, self::STATE, ['fingerprint' => $source['fingerprint'], 'skip' => true]);
            return false;
        }

        $digest = hash_file('sha256', $path);
        if ($digest === false) {
            return false;
        }

        $hash = self::VERSION . ':' . $digest;
        $next = ['fingerprint' => $source['fingerprint'], 'hash' => $hash];
        $sameContent = ($state['hash'] ?? '') === $hash;
        if ($sameContent && ($state['skip'] ?? false)) {
            update_post_meta($id, self::STATE, $next + array_intersect_key($state, ['skip' => true, 'transparent' => true]));
            return false;
        }
        if ($sameContent && ($state['retry'] ?? 0) > time()) {
            update_post_meta($id, self::STATE, $next + $state);
            return false;
        }

        $matches = get_posts([
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'fields' => 'ids',
            'numberposts' => 1,
            'meta_key' => self::CONTENT,
            'meta_value' => $hash,
            'suppress_filters' => true,
        ]);
        $cutout = (int) ($matches[0] ?? 0);
        $cutoutFile = $cutout ? get_attached_file($cutout, true) : false;
        if ($cutoutFile && is_file($cutoutFile)) {
            update_post_meta($id, self::STATE, $next + ['cutout' => $cutout]);
            return false;
        }

        if ($image['mime'] !== 'image/jpeg' && self::hasTransparency(file_get_contents($path))) {
            update_post_meta($id, self::STATE, $next + ['skip' => true, 'transparent' => true]);
            return true;
        }

        $result = self::removeBackground($path, $image['mime'], $connection);
        if (is_wp_error($result)) {
            $code = $result->get_error_code();
            if (in_array($code, [401, 402, 403, 429], true)) {
                set_transient(self::PAUSED, true, 30 * MINUTE_IN_SECONDS);
            } elseif (in_array($code, [400, 413, 415, 422], true)) {
                update_post_meta($id, self::STATE, $next + ['skip' => true]);
            } else {
                $attempts = ($sameContent ? ($state['attempts'] ?? 0) : 0) + 1;
                $next += ['attempts' => $attempts, 'retry' => time() + min(DAY_IN_SECONDS, HOUR_IN_SECONDS * $attempts)];
                update_post_meta($id, self::STATE, $next);
            }
            wc_get_logger()->warning($result->get_error_message(), ['source' => self::GROUP, 'attachment_id' => $id]);
            return true;
        }

        if (!is_string($result) || !self::hasTransparency($result)) {
            update_post_meta($id, self::STATE, $next + ['skip' => true]);
            return true;
        }

        if (self::source($id)['fingerprint'] !== $source['fingerprint']) {
            return true;
        }

        $cutout = self::save($id, $result, $hash);
        if (is_wp_error($cutout)) {
            update_post_meta($id, self::STATE, $next + ['retry' => time() + HOUR_IN_SECONDS]);
            wc_get_logger()->warning($cutout->get_error_message(), ['source' => self::GROUP, 'attachment_id' => $id]);
            return true;
        }

        update_post_meta($id, self::STATE, $next + ['cutout' => $cutout]);
        return true;
    }

    private static function automationEnabled(): bool
    {
        return defined('SIDROC_PRODUCT_CUTOUTS_AUTOMATIC') && SIDROC_PRODUCT_CUTOUTS_AUTOMATIC && self::connection();
    }

    public static function hasProcessor(): bool
    {
        return self::connection() !== [];
    }

    public static function createDraft(string $path, string $mime): string|WP_Error
    {
        $connection = self::connection();
        if (!$connection) {
            return new WP_Error('cutout_connection', __('Configure the background removal processor first.', 'catalogue-photos'));
        }

        $result = self::removeBackground($path, $mime, $connection);
        if (is_wp_error($result)) {
            return $result;
        }

        if (!is_string($result) || Media::type($result) === '' || !self::hasTransparency($result)) {
            return new WP_Error('cutout_uncertain', __('The processor could not produce a reliable transparent draft.', 'catalogue-photos'));
        }

        [$width, $height] = getimagesizefromstring($result);
        if (max($width, $height) <= Media::CATALOGUE_SIZE) {
            return $result;
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        $temp = wp_tempnam('catalogue-photo-cutout');
        if (!$temp) {
            return new WP_Error('cutout_temp', __('Could not create a temporary photo file.', 'catalogue-photos'));
        }
        try {
            if (file_put_contents($temp, $result) !== strlen($result)) {
                return new WP_Error('cutout_write', __('Could not write the temporary cutout.', 'catalogue-photos'));
            }
            $resized = Media::resize(['path' => $temp, 'width' => $width, 'height' => $height]);
            if (is_wp_error($resized) || self::hasTransparency($resized)) {
                return $resized;
            }

            return new WP_Error('cutout_uncertain', __('Could not retain transparency in the resized cutout.', 'catalogue-photos'));
        } finally {
            wp_delete_file($temp);
        }
    }

    private static function connection(): array
    {
        if (!function_exists('imagecreatefromstring')) {
            return [];
        }

        $worker = defined('CATALOGUE_PHOTOS_CUTOUT_WORKER_URL') ? CATALOGUE_PHOTOS_CUTOUT_WORKER_URL :
            (defined('SIDROC_CUTOUT_WORKER_URL') ? SIDROC_CUTOUT_WORKER_URL : '');
        if ($worker !== '') {
            $url = rtrim(trim((string) $worker), '/');
            $key = defined('CATALOGUE_PHOTOS_CUTOUT_WORKER_KEY') ? CATALOGUE_PHOTOS_CUTOUT_WORKER_KEY :
                (defined('SIDROC_CUTOUT_WORKER_KEY') ? SIDROC_CUTOUT_WORKER_KEY : '');
            $key = trim((string) $key);
            return $key !== '' && wp_parse_url($url, PHP_URL_SCHEME) === 'https'
                ? ['url' => $url . '/cutout', 'key' => $key, 'worker' => true]
                : [];
        }

        $key = defined('CATALOGUE_PHOTOS_PHOTOROOM_API_KEY') ? CATALOGUE_PHOTOS_PHOTOROOM_API_KEY :
            (defined('SIDROC_PHOTOROOM_API_KEY') ? SIDROC_PHOTOROOM_API_KEY : '');
        $key = trim((string) $key);
        return $key !== '' ? ['url' => 'https://sdk.photoroom.com/v1/segment', 'key' => $key, 'worker' => false] : [];
    }

    private static function removeBackground(string $path, string $mime, array $connection): WP_Error|string|null
    {
        $file = file_get_contents($path);
        if ($file === false) {
            return new WP_Error('source_read', 'The source product photo could not be read.');
        }

        $body = $file;
        $contentType = $mime;
        if (!$connection['worker']) {
            $boundary = wp_generate_password(32, false);
            $extension = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime];
            $body = "--{$boundary}\r\nContent-Disposition: form-data; name=\"format\"\r\n\r\nwebp\r\n"
                . "--{$boundary}\r\nContent-Disposition: form-data; name=\"image_file\"; filename=\"product.{$extension}\"\r\n"
                . "Content-Type: {$mime}\r\n\r\n{$file}\r\n--{$boundary}--\r\n";
            $contentType = 'multipart/form-data; boundary=' . $boundary;
        }
        $response = wp_remote_post($connection['url'], [
            'headers' => ['x-api-key' => $connection['key'], 'Content-Type' => $contentType],
            'body' => $body,
            'timeout' => $connection['worker'] ? 55 : 8,
            'redirection' => 0,
            'limit_response_size' => self::MAX_BYTES,
        ]);
        if (is_wp_error($response)) {
            return $response;
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status !== 200) {
            return new WP_Error($status, "Background removal returned HTTP {$status}.");
        }

        $uncertainty = wp_remote_retrieve_header($response, 'x-uncertainty-score');
        return is_numeric($uncertainty) && (float) $uncertainty >= 0.6
            ? null
            : wp_remote_retrieve_body($response);
    }

    public static function hasTransparency(string|false $bytes): bool
    {
        $size = $bytes ? @getimagesizefromstring($bytes) : false;
        if (!$size || !function_exists('imagecreatefromstring') || $size[0] * $size[1] > self::MAX_PIXELS) {
            return false;
        }

        $image = @imagecreatefromstring($bytes);
        if (!$image) {
            return false;
        }

        // Check for both background and foreground to reject opaque and empty outputs.
        $transparent = $opaque = false;
        for ($y = 0; $y < $size[1]; $y += max(1, intdiv($size[1], 80))) {
            for ($x = 0; $x < $size[0]; $x += max(1, intdiv($size[0], 80))) {
                $color = imagecolorsforindex($image, imagecolorat($image, $x, $y));
                $transparent = $transparent || $color['alpha'] >= 115;
                $opaque = $opaque || $color['alpha'] <= 10;
                if ($transparent && $opaque) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function save(int $id, string $bytes, string $hash): int|WP_Error
    {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $type = getimagesizefromstring($bytes)['mime'];
        $extension = match ($type) {
            'image/webp' => 'webp',
            'image/png' => 'png',
            default => '',
        };
        if ($extension === '') {
            return new WP_Error('cutout_format', 'The cutout processor did not return a WebP or PNG image.');
        }

        $temporary = wp_tempnam('sidroc-cutout');
        if (!$temporary || file_put_contents($temporary, $bytes) !== strlen($bytes)) {
            if ($temporary) {
                wp_delete_file($temporary);
            }
            return new WP_Error('cutout_write', 'The product cutout could not be written.');
        }

        $name = 'product-cutout-' . substr(hash('sha256', $bytes), 0, 20) . '.' . $extension;
        try {
            $cutout = media_handle_sideload(['name' => $name, 'tmp_name' => $temporary], 0, null, [
                'post_title' => get_post_field('post_title', $id),
                'post_excerpt' => get_post_field('post_excerpt', $id),
            ]);
        } finally {
            if (is_file($temporary)) {
                wp_delete_file($temporary);
            }
        }

        if (!is_wp_error($cutout)) {
            update_post_meta($cutout, '_wp_attachment_image_alt', get_post_meta($id, '_wp_attachment_image_alt', true));
            update_post_meta($cutout, self::CONTENT, $hash);
        }

        return $cutout;
    }
}
