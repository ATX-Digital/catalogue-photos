<?php

namespace CataloguePhotos;

final class ProductEditor
{
    private const PANEL = 'sidroc_catalog_photos_product_data';
    private const SHORTCUT = 'sidroc-catalogue-photos';
    public const ACTION = 'sidroc_catalog_gallery_order';

    public static function register(): void
    {
        add_filter('woocommerce_product_data_tabs', self::tab(...));
        add_action('woocommerce_product_data_panels', self::panel(...));
        add_action('admin_bar_menu', self::toolbar(...), 85);
        add_action('edit_form_after_title', self::editShortcut(...));
        add_action('admin_enqueue_scripts', self::toolbarAssets(...));
        add_action('wp_enqueue_scripts', self::toolbarAssets(...));
        add_action('woocommerce_admin_after_product_gallery_item', self::galleryThumbnail(...), 10, 2);
        add_filter('admin_post_thumbnail_html', self::featuredThumbnail(...), 10, 3);
        add_action('admin_enqueue_scripts', self::assets(...));
        add_action('wp_ajax_' . self::ACTION, self::saveOrder(...));
    }

    public static function toolbar(\WP_Admin_Bar $bar): void
    {
        $product = self::viewedProduct();
        if (!self::canOpen($product)) {
            return;
        }

        $bar->add_node([
            'id' => self::SHORTCUT,
            'title' => '<span class="ab-icon dashicons-format-gallery" aria-hidden="true"></span><span class="ab-label">'
                . esc_html__('Catalogue photos', 'catalogue-photos') . '</span>',
            'href' => Admin::url(['product' => $product]),
        ]);
    }

    public static function editShortcut(\WP_Post $post): void
    {
        if (!self::canOpen($post->ID)) {
            return;
        }

        echo '<p><a class="button" href="' . esc_url(Admin::url(['product' => $post->ID])) . '">'
            . esc_html__('Catalogue photos', 'catalogue-photos') . '</a></p>';
    }

    public static function toolbarAssets(): void
    {
        if (!is_admin_bar_showing() || !self::canOpen(self::viewedProduct())) {
            return;
        }

        $css = 'resources/css/catalog-photo-toolbar.css';
        wp_enqueue_style(self::SHORTCUT, plugins_url($css, dirname(__DIR__) . '/catalogue-photos.php'),
            ['admin-bar'], (string) filemtime(dirname(__DIR__) . '/' . $css));
    }

    private static function viewedProduct(): int
    {
        if (!is_admin()) {
            return is_singular('product') ? get_queried_object_id() : 0;
        }

        $screen = get_current_screen();
        return $screen?->base === 'post' && $screen->post_type === 'product' && $screen->action !== 'add'
            ? (int) (get_post()->ID ?? 0) : 0;
    }

    private static function canOpen(int $product): bool
    {
        return $product > 0 && current_user_can('manage_woocommerce') && get_post_type($product) === 'product'
            && !in_array(get_post_status($product), ['auto-draft', 'trash'], true) && current_user_can('edit_post', $product);
    }

    public static function tab(array $tabs): array
    {
        if (current_user_can('manage_woocommerce')) {
            $tabs['sidroc_catalog_photos'] = [
                'label' => __('Catalogue photos', 'catalogue-photos'), 'target' => self::PANEL, 'class' => [], 'priority' => 85,
            ];
        }

        return $tabs;
    }

    public static function panel(): void
    {
        global $post;
        if (!current_user_can('manage_woocommerce') || !$post || $post->post_type !== 'product' || !current_user_can('edit_post', $post->ID)) {
            return;
        }

        $product = (int) $post->ID;
        $photos = Media::originals($product);
        $gallery = Media::galleryOrder($product, Media::gallerySources($product));
        $panel = self::PANEL;
        require dirname(__DIR__) . '/' . 'resources/views/admin/catalog-photo-product-editor.php';
    }

    public static function nonce(int $product): string
    {
        return wp_create_nonce(self::ACTION . $product);
    }

    public static function galleryThumbnail(int $product, int $attachment): void
    {
        if (!current_user_can('manage_woocommerce') || !current_user_can('edit_post', $product)) {
            return;
        }
        $current = Cutouts::displayId($attachment);
        if ($current === $attachment) {
            return;
        }

        echo '<a class="catalog-photo-gallery-live" href="' . esc_url(Admin::url(['product' => $product, 'photo' => $attachment])) . '" aria-label="'
            . esc_attr__('Review the live storefront replacement', 'catalogue-photos') . '">'
            . wp_get_attachment_image($current, 'thumbnail', false, ['alt' => ''])
            . '<span>' . esc_html__('Live', 'catalogue-photos') . '</span></a>';
    }

    public static function featuredThumbnail(string $html, int $product, mixed $attachment): string
    {
        $attachment = is_numeric($attachment) ? (int) $attachment : 0;
        if ($attachment <= 0 || get_post_type($product) !== 'product' || !current_user_can('manage_woocommerce') || !current_user_can('edit_post', $product)) {
            return $html;
        }
        $current = Cutouts::displayId($attachment);
        if ($current !== $attachment) {
            $html .= '<figure class="catalog-photo-featured-live"><figcaption>' . esc_html__('Live storefront image', 'catalogue-photos') . '</figcaption>'
                . '<a href="' . esc_url(Admin::url(['product' => $product, 'photo' => $attachment])) . '">'
                . wp_get_attachment_image($current, 'thumbnail', false, ['alt' => __('Review the live storefront replacement', 'catalogue-photos')]) . '</a></figure>';
        }

        return $html;
    }

    public static function assets(string $page): void
    {
        if (!in_array($page, ['post.php', 'post-new.php'], true) || get_current_screen()?->post_type !== 'product' || !current_user_can('manage_woocommerce')) {
            return;
        }

        $script = 'resources/js/admin-catalog-photo-editor.js';
        Admin::enqueueStylesheet();
        wp_enqueue_script('sidroc-catalog-photo-editor', plugins_url($script, dirname(__DIR__) . '/catalogue-photos.php'), [], (string) filemtime(dirname(__DIR__) . '/' . $script), true);
    }

    public static function saveOrder(): void
    {
        $product = is_string($_POST['product'] ?? null) ? absint($_POST['product']) : 0;
        if (!current_user_can('manage_woocommerce') || !current_user_can('edit_post', $product) || get_post_type($product) !== 'product') {
            wp_send_json_error(['message' => __('You cannot edit this gallery.', 'catalogue-photos')], 403);
        }
        check_ajax_referer(self::ACTION . $product);
        $raw = is_array($_POST['order'] ?? null) ? $_POST['order'] : [];
        $order = array_values(array_map('absint', array_filter($raw, 'is_string')));
        $result = Media::saveGalleryOrder($product, $order, ($_POST['reset'] ?? '') === '1');
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()], 409);
        }

        wp_send_json_success(['order' => $result, 'message' => __('Storefront order saved.', 'catalogue-photos')]);
    }
}
