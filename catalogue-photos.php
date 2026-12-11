<?php
/**
 * Plugin Name: Catalogue Photos for WooCommerce
 * Description: Review, generate and publish product photos with per-site studio rules and batch controls.
 * Version: 1.1.0
 * Update URI: https://github.com/ATX-Digital/catalogue-photos
 * Requires at least: 6.5
 * Requires PHP: 8.2
 * Requires Plugins: woocommerce
 * Text Domain: catalogue-photos
 */

namespace CataloguePhotos;

defined('ABSPATH') || exit;

require_once __DIR__ . '/src/Support/GitHubPluginUpdater.php';
(new Support\GitHubPluginUpdater(__FILE__))->register();

add_action('plugins_loaded', static function (): void {
    if (!class_exists(\WooCommerce::class)) {
        return;
    }

    foreach (glob(__DIR__ . '/src/*.php') as $file) {
        require_once $file;
    }

    Cutouts::register();
    GenerationWorker::register();
    Admin::register();
    ProductEditor::register();
    ProductPreview::register();
}, 20);
