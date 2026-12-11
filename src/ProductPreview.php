<?php

namespace CataloguePhotos;

final class ProductPreview
{
    private const JOB = 'sidroc_photo_draft';
    private const SOURCE = 'sidroc_photo_source';
    private const VERSION = 'sidroc_photo_version';
    private const NONCE = 'sidroc_photo_nonce';

    private static ?array $preview = null;
    private static bool $rendered = false;
    private static bool $toolbarRendered = false;

    public static function register(): void
    {
        add_action('init', static function (): void {
            if (isset($_GET[self::JOB]) && !defined('DONOTCACHEPAGE')) {
                define('DONOTCACHEPAGE', true);
            }
        }, 0);
        add_action('template_redirect', self::authorizePreview(...), -30);
        add_action('wp_enqueue_scripts', self::styles(...));
        add_action('woocommerce_before_single_product', self::toolbar(...));
        add_filter('catalogue_photos_preview_gallery_html', self::galleryImage(...));
        add_filter('woocommerce_single_product_image_thumbnail_html', self::galleryImage(...), 20);
        add_filter('woocommerce_single_product_video_thumbnail_html', self::galleryImage(...), 20);
        add_filter('render_block_woocommerce/product-image-gallery', self::blockGallery(...), 20);
        add_filter('render_block_woocommerce/product-gallery', self::blockGallery(...), 20);
    }

    public static function storefrontUrl(int $product): string
    {
        $status = get_post_status($product);
        if (in_array($status, ['publish', 'private'], true)) {
            return (string) get_permalink($product);
        }

        return in_array($status, ['draft', 'pending', 'future'], true) ? (string) get_preview_post_link($product) : '';
    }

    public static function url(int $product, int $attachment, int $job, string $version = 'draft'): string
    {
        $permalink = self::storefrontUrl($product);
        if ($permalink === '') {
            return '';
        }

        return add_query_arg([
            self::JOB => $job, self::SOURCE => $attachment, self::VERSION => $version,
            self::NONCE => wp_create_nonce(self::nonceAction($product, $attachment, $job)),
        ], $permalink);
    }

    private static function nonceAction(int $product, int $attachment, int $job): string
    {
        return self::JOB . ':' . $product . ':' . $attachment . ':' . $job;
    }

    private static function parameter(string $name): string
    {
        return is_string($_GET[$name] ?? null) ? wp_unslash($_GET[$name]) : '';
    }

    public static function authorizePreview(): void
    {
        if (!isset($_GET[self::JOB])) {
            return;
        }

        nocache_headers();
        header('X-Robots-Tag: noindex, nofollow, noarchive');
        header('Referrer-Policy: no-referrer');
        $product = get_queried_object_id();
        $id = absint(self::parameter(self::JOB));
        $attachment = absint(self::parameter(self::SOURCE));
        $nonce = self::parameter(self::NONCE);

        if (!is_singular('product') || $id < 1 || $attachment < 1 || !current_user_can('manage_woocommerce')
            || !current_user_can('edit_post', $product) || !wp_verify_nonce($nonce, self::nonceAction($product, $attachment, $id))
            || !isset(Media::originals($product)[$attachment])) {
            self::unavailable();
        }

        $job = Jobs::get($id);
        $source = Media::source($attachment, $job['operation'] ?? '');
        if (!$job || $job['status'] !== 'review' || is_wp_error($source) || $job['source_hash'] !== $source['digest']
            || !current_user_can('edit_post', (int) $job['product_id'])) {
            self::unavailable();
        }

        $current = Cutouts::displayId($attachment);
        $version = self::parameter(self::VERSION);
        $versions = ['original' => __('Original', 'catalogue-photos'), 'draft' => __('Draft', 'catalogue-photos')];
        if ($current !== $attachment) {
            $versions = ['current' => __('Current storefront', 'catalogue-photos')] + $versions;
        }
        $version = isset($versions[$version]) ? $version : 'draft';
        $image = $version === 'original' ? $attachment : $current;
        self::$preview = [
            'product' => $product, 'attachment' => $attachment, 'job' => $id, 'version' => $version, 'versions' => $versions,
            'image' => $image, 'image_url' => $version === 'draft' ? Admin::previewUrl($id) : wp_get_attachment_url($image),
            'back' => Admin::url(['product' => $product, 'photo' => $attachment, 'job' => $id]),
            'transparent' => $version === 'draft' && Cutouts::hasTransparency(Jobs::draft($id)),
            'live' => $current !== $attachment && (int) $job['published_id'] === $current,
        ];

        remove_action('template_redirect', 'redirect_canonical');
        remove_action('woocommerce_product_thumbnails', 'woocommerce_show_product_thumbnails', 20);
        add_filter('woocommerce_single_product_photoswipe_enabled', '__return_false');
        add_filter('woocommerce_single_product_zoom_enabled', '__return_false');
        add_filter('wp_robots', static fn (array $robots): array => ['noindex' => true, 'nofollow' => true, 'noarchive' => true]);
    }

    private static function unavailable(): never
    {
        wp_die(esc_html__('This catalogue photo preview is unavailable.', 'catalogue-photos'), '', ['response' => 404]);
        exit;
    }

    public static function toolbar(): void
    {
        if (self::$preview !== null && !self::$toolbarRendered) {
            self::$toolbarRendered = true;
            $preview = self::$preview;
            require dirname(__DIR__) . '/resources/views/preview-toolbar.php';
        }
    }

    public static function galleryImage(string $html): string
    {
        $preview = self::$preview;
        if ($preview === null) {
            return $html;
        }
        if (self::$rendered) {
            return '';
        }
        self::$rendered = true;

        $image = $preview['version'] === 'draft'
            ? sprintf('<img src="%s" alt="%s" decoding="async"%s>', esc_url($preview['image_url']),
                esc_attr__('Draft product photo', 'catalogue-photos'), $preview['transparent'] ? ' class="sidroc-product-cutout"' : '')
            : wp_get_attachment_image($preview['image'], 'woocommerce_single');

        return '<div class="woocommerce-product-gallery__image gh-product-image-background" data-catalog-preview-gallery><a href="'
            . esc_url($preview['image_url']) . '" target="_blank" rel="noopener noreferrer" aria-label="'
            . esc_attr__('Open full-size photo (new tab)', 'catalogue-photos') . '">' . $image . '</a></div>';
    }

    public static function blockGallery(string $html): string
    {
        if (self::$preview === null) {
            return $html;
        }

        ob_start();
        self::toolbar();

        return ob_get_clean() . (self::$rendered ? $html : self::galleryImage(''));
    }

    public static function styles(): void
    {
        if (self::$preview !== null) {
            $file = 'resources/css/woocommerce/catalog-photo-preview.css';
            wp_enqueue_style('sidroc-catalog-photo-preview', plugins_url($file, dirname(__DIR__) . '/catalogue-photos.php'), [], (string) filemtime(dirname(__DIR__) . '/' . $file));
        }
    }
}
