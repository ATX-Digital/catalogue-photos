<?php

use CataloguePhotos\Admin;
use CataloguePhotos\Cutouts;
use CataloguePhotos\Media;
use CataloguePhotos\ProductEditor;
use CataloguePhotos\ProductPreview;

defined('ABSPATH') || exit;

$featured = (int) get_post_thumbnail_id($product);
$other = array_diff_key($photos, array_flip(array_filter([$featured, ...$gallery])));
$storefront = ProductPreview::storefrontUrl($product);
$row = static function (int $source, string $role, bool $orderable) use ($product): void {
    $current = Cutouts::displayId($source);
    $status = $current === $source ? __('Original', 'catalogue-photos') : (Media::selection($source) === $current
        ? __('Approved replacement', 'catalogue-photos') : __('Automatic cutout', 'catalogue-photos'));
    ?>
    <tr <?= $orderable ? 'data-gallery-row="' . esc_attr($source) . '"' : '' ?>>
        <th scope="row"><?= esc_html($role) ?></th>
        <td><?= wp_get_attachment_image($source, 'thumbnail', false, ['alt' => __('Source photo', 'catalogue-photos'), 'loading' => 'lazy']) ?></td>
        <td><?= wp_get_attachment_image($current, 'thumbnail', false, ['alt' => __('Storefront photo', 'catalogue-photos'), 'loading' => 'lazy']) ?><span class="catalog-editor-image-status"><?= esc_html($status) ?></span></td>
        <td><a href="<?= esc_url(Admin::url(['product' => $product, 'photo' => $source])) ?>"><?= esc_html__('Review photo', 'catalogue-photos') ?></a>
            <?php if ($orderable) : ?>
                <div class="catalog-editor-move">
                    <button type="button" class="button" data-gallery-move="up" aria-label="<?= esc_attr__('Move image earlier', 'catalogue-photos') ?>" disabled>↑</button>
                    <button type="button" class="button" data-gallery-move="down" aria-label="<?= esc_attr__('Move image later', 'catalogue-photos') ?>" disabled>↓</button>
                </div>
            <?php endif; ?>
        </td>
    </tr>
    <?php
};
?>

<div id="<?= esc_attr($panel) ?>" class="panel woocommerce_options_panel catalog-photo-editor" style="display: none;" data-catalog-editor data-product="<?= esc_attr($product) ?>" data-nonce="<?= esc_attr(ProductEditor::nonce($product)) ?>" data-save-error="<?= esc_attr__('Could not save the storefront order. Try again.', 'catalogue-photos') ?>">
    <div class="catalog-editor-body">
        <p><?= esc_html__('Compare the source files with the images customers see. Set the storefront gallery order here.', 'catalogue-photos') ?></p>
        <div class="catalog-editor-links">
            <a href="<?= esc_url(Admin::url(['product' => $product])) ?>"><?= esc_html__('Open photo dashboard', 'catalogue-photos') ?></a>
            <?php if ($storefront) : ?><a href="<?= esc_url($storefront) ?>" target="_blank" rel="noopener noreferrer"><?= esc_html__('View product (new tab)', 'catalogue-photos') ?></a><?php endif; ?>
        </div>
        <?php if (!$photos) : ?>
            <p><?= esc_html__('This product has no photos yet.', 'catalogue-photos') ?></p>
            <a href="#postimagediv"><?= esc_html__('Go to Product image', 'catalogue-photos') ?></a>
        <?php else : ?>
            <table class="widefat catalog-editor-photos">
                <thead><tr><th scope="col"><?= esc_html__('Position', 'catalogue-photos') ?></th><th scope="col"><?= esc_html__('Source image', 'catalogue-photos') ?></th><th scope="col"><?= esc_html__('Storefront image', 'catalogue-photos') ?></th><th scope="col"><?= esc_html__('Actions', 'catalogue-photos') ?></th></tr></thead>
                <?php if ($featured) : ?><tbody><?php $row($featured, __('Featured', 'catalogue-photos'), false); ?></tbody><?php endif; ?>
                <tbody data-catalog-gallery-order>
                    <?php foreach ($gallery as $source) : $row($source, __('Gallery', 'catalogue-photos'), count($gallery) > 1); endforeach; ?>
                </tbody>
                <?php if ($other) : ?><tbody><?php foreach ($other as $source => $role) : $row($source, $role, false); endforeach; ?></tbody><?php endif; ?>
            </table>
            <?php if (count($gallery) > 1) : ?>
                <div class="catalog-editor-links">
                    <button type="button" class="button button-primary" data-catalog-order-save disabled><?= esc_html__('Save storefront order', 'catalogue-photos') ?></button>
                    <button type="button" class="button" data-catalog-order-reset><?= esc_html__('Use source order', 'catalogue-photos') ?></button>
                    <span data-catalog-order-feedback role="status"></span>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
