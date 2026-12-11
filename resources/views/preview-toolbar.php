<?php

use CataloguePhotos\Admin;
use CataloguePhotos\ProductPreview;

defined('ABSPATH') || exit;
?>
<section class="sidroc-catalog-preview-controls" aria-labelledby="sidroc-catalog-preview-title">
    <h2 id="sidroc-catalog-preview-title"><?= esc_html__('Private photo preview', 'catalogue-photos') ?></h2>
    <nav aria-label="<?= esc_attr__('Choose a photo version', 'catalogue-photos') ?>">
        <?php foreach ($preview['versions'] as $version => $label) : ?>
            <a class="catalog-preview-button" href="<?= esc_url(ProductPreview::url($preview['product'], $preview['attachment'], $preview['job'], $version)) ?>" <?= $version === $preview['version'] ? 'aria-current="page"' : '' ?>><?= esc_html($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <a href="<?= esc_url($preview['back']) ?>"><?= esc_html__('Back to photo review', 'catalogue-photos') ?></a>
    <?php if ($preview['version'] === 'draft' && !$preview['live'] && current_user_can('upload_files')) : ?>
        <form action="<?= esc_url(Admin::actionUrl()) ?>" method="post">
            <?php wp_nonce_field('sidroc_catalog_photo', '_wpnonce', false); ?>
            <input type="hidden" name="action" value="sidroc_catalog_photo">
            <input type="hidden" name="product" value="<?= esc_attr($preview['product']) ?>">
            <input type="hidden" name="photo" value="<?= esc_attr($preview['attachment']) ?>">
            <input type="hidden" name="job" value="<?= esc_attr($preview['job']) ?>">
            <button class="catalog-preview-button" name="operation" value="approve"><?= esc_html__('Approve for storefront', 'catalogue-photos') ?></button>
        </form>
    <?php endif; ?>
</section>
