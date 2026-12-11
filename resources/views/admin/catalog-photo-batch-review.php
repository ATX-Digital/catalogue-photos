<?php

use CataloguePhotos\Admin;
use CataloguePhotos\Recommendations;

defined('ABSPATH') || exit;

$recommendations = Recommendations::labels();
$pageArgs = ['tab' => 'batches'] + ($failedOnly ? ['batch_status' => 'failed'] : []);
?>
<h3 id="catalog-batch-photos"><?= esc_html($failedOnly ? __('Failed photos in this batch', 'catalogue-photos') : __('Photos in this batch', 'catalogue-photos')) ?></h3>
<?php if ($failedOnly) : ?>
    <p><a href="<?= esc_url(Admin::url(['tab' => 'batches']) . '#catalog-batch-photos') ?>"><?= esc_html__('Show all photos in this batch', 'catalogue-photos') ?></a></p>
<?php endif; ?>
<?php if (!$rows) : ?>
    <p><?= esc_html($failedOnly ? __('This batch has no failed photos to show.', 'catalogue-photos')
        : ($batch['phase'] === 'scanning' ? __('Photos appear as the batch scans your selection.', 'catalogue-photos') : __('There are no photos available to review in this batch.', 'catalogue-photos'))) ?></p>
<?php else : ?>
    <div class="catalog-batch-table-wrap" tabindex="0" role="region" aria-labelledby="catalog-batch-photos">
        <table class="widefat catalog-batch-table" aria-labelledby="catalog-batch-photos">
            <thead><tr>
                <th scope="col"><?= esc_html__('Product photo', 'catalogue-photos') ?></th>
                <th scope="col"><?= esc_html__('At the time of scan', 'catalogue-photos') ?></th>
                <th scope="col"><?= esc_html__('Current status', 'catalogue-photos') ?></th>
            </tr></thead>
            <tbody>
                <?php foreach ($rows as $row) : ?>
                    <tr>
                        <th scope="row"><div class="catalog-batch-photo">
                            <?php if ($row['display']) : ?>
                                <?= wp_get_attachment_image($row['display'], 'thumbnail', false, ['alt' => '', 'loading' => 'lazy']) ?>
                            <?php endif; ?>
                            <div>
                                <?php if ($row['url']) : ?>
                                    <a href="<?= esc_url($row['url']) ?>"><?= esc_html(get_the_title($row['product'])) ?></a>
                                <?php else : ?>
                                    <?= esc_html(get_the_title($row['product'])) ?>
                                <?php endif; ?>
                                <?php if ($row['role']) : ?>
                                    <span class="description"><?= esc_html($row['role']) ?></span>
                                <?php elseif (!$row['photo'] && $row['url']) : ?>
                                    <span class="description"><?= esc_html__('Edit product to add a photo', 'catalogue-photos') ?></span>
                                <?php endif; ?>
                            </div>
                        </div></th>
                        <td><?= esc_html($recommendations[$row['recommendation']] ?? '') ?></td>
                        <td>
                            <span class="catalog-batch-result" data-status="<?= esc_attr($row['status']) ?>"><?= esc_html($row['label']) ?></span>
                            <?php if ($row['detail']) : ?><span class="catalog-batch-detail"><?= esc_html($row['detail']) ?></span><?php endif; ?>
                            <?php if ($row['follow_up']) : ?><a class="catalog-batch-detail" href="<?= esc_url($row['follow_up']) ?>"><?= esc_html__('View follow-up photo', 'catalogue-photos') ?></a><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if ($pages > 1) : ?>
        <nav class="catalog-photo-pagination catalog-photo-pagination--numbered" aria-label="<?= esc_attr__('Batch photo pages', 'catalogue-photos') ?>">
            <span class="catalog-photo-page-position">
                <?php /* translators: %1$s: current page; %2$s: total pages. */ ?>
                <?= esc_html(sprintf(__('Page %1$s of %2$s', 'catalogue-photos'), number_format_i18n($page), number_format_i18n($pages))) ?>
            </span>
            <div class="catalog-photo-page-links">
                <?php if ($page > 1) : ?>
                    <a class="button" href="<?= esc_url(Admin::url($pageArgs + ['pg' => $page - 1]) . '#catalog-batch-photos') ?>"><?= esc_html__('Previous page', 'catalogue-photos') ?></a>
                <?php endif; ?>
                <?php if ($page < $pages) : ?>
                    <a class="button" href="<?= esc_url(Admin::url($pageArgs + ['pg' => $page + 1]) . '#catalog-batch-photos') ?>"><?= esc_html__('Next page', 'catalogue-photos') ?></a>
                <?php endif; ?>
            </div>
        </nav>
    <?php endif; ?>
<?php endif; ?>
