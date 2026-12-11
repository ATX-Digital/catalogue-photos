<?php

use CataloguePhotos\Admin;
use CataloguePhotos\BatchReview;
use CataloguePhotos\Batches;

defined('ABSPATH') || exit;

$failedOnly = $tab === 'batches' && $value('batch_status') === 'failed';
$slots = match ($tab) {
    'batches' => ['manual', 'auto', 'review'],
    'jobs' => ['review'],
    default => ['manual'],
};
foreach ($slots as $slot) :
    $batch = Batches::get($slot);
    if (!$batch) {
        continue;
    }
    $progress = Admin::batchView($batch);
    if ($tab !== 'batches' && !$progress['active'] && $progress['phase'] !== 'paused') {
        continue;
    }
?>
    <?php if ($slot === 'auto') : ?>
        <details class="catalog-background-scan">
            <summary><?= esc_html__('Background scan', 'catalogue-photos') ?></summary>
    <?php endif; ?>
    <section class="catalog-batch-progress" data-photo-batch="<?= esc_attr($slot) ?>" data-active="<?= esc_attr($progress['active'] ? '1' : '0') ?>" aria-labelledby="catalog-progress-<?= esc_attr($slot) ?>">
        <div class="catalog-batch-heading">
            <h2 id="catalog-progress-<?= esc_attr($slot) ?>">
                <?php if ($slot === 'manual' && $tab === 'batches') : ?>
                    <?= esc_html__('Your batch', 'catalogue-photos') ?>
                <?php else : ?>
                <span data-batch-mode><?= esc_html($progress['mode']) ?></span>
                <?php endif; ?>
            </h2>
            <strong data-batch-phase><?= esc_html($progress['phase_label']) ?></strong>
        </div>
        <?php if ($slot === 'manual' && $tab === 'batches') : ?>
            <p class="catalog-batch-description" data-batch-mode><?= esc_html($progress['mode']) ?></p>
        <?php endif; ?>
        <progress aria-label="<?= esc_attr__('Catalogue photo batch progress', 'catalogue-photos') ?>" max="<?= esc_attr($progress['max']) ?>" value="<?= esc_attr($progress['value']) ?>"></progress>
        <p class="catalog-batch-counts" data-batch-scope <?= $progress['scope_label'] === '' ? 'hidden' : '' ?>><?= esc_html($progress['scope_label']) ?></p>
        <p class="catalog-batch-counts" aria-live="polite" data-batch-label><?= esc_html($progress['progress_label']) ?></p>
        <?php if ($slot === 'manual' && !$failedOnly) : ?>
            <p data-batch-failures <?= $progress['failed'] ? '' : 'hidden' ?>>
                <a href="<?= esc_url(Admin::url(['tab' => 'batches', 'batch_status' => 'failed']) . '#catalog-batch-photos') ?>"><?= esc_html__('View failed photos', 'catalogue-photos') ?></a>
            </p>
        <?php endif; ?>
        <p data-batch-reason <?= $progress['reason'] === '' ? 'hidden' : '' ?>><?= esc_html($progress['reason']) ?></p>
        <p data-batch-processor <?= $progress['processor_label'] === '' ? 'hidden' : '' ?>><?= esc_html($progress['processor_label']) ?></p>
        <?php if (in_array($slot, ['manual', 'review'], true) && $tab === 'batches' && current_user_can('upload_files')) : ?>
            <form action="<?= esc_url(Admin::actionUrl()) ?>" method="post" class="catalog-photo-actions">
                <input type="hidden" name="action" value="sidroc_catalog_photo_batch">
                <input type="hidden" name="slot" value="<?= esc_attr($slot) ?>">
                <input type="hidden" name="_wpnonce" value="<?= esc_attr(wp_create_nonce('sidroc_catalog_photo_batch')) ?>">
                <?php if ($slot === 'manual') : ?>
                    <input type="hidden" name="source_batch" value="<?= esc_attr($batch['id']) ?>">
                    <button class="button button-primary" name="mode" value="approve_drafts" data-batch-approve <?= $progress['review'] ? '' : 'hidden' ?>><?= esc_html__('Approve ready drafts in this batch', 'catalogue-photos') ?></button>
                <?php endif; ?>
                <button class="button button-primary" name="mode" value="resume" data-batch-resume <?= $progress['phase'] === 'paused' ? '' : 'hidden' ?>><?= esc_html__('Resume batch', 'catalogue-photos') ?></button>
                <button class="button" name="mode" value="stop" data-batch-stop <?= in_array($progress['phase'], ['scanning', 'working', 'paused'], true) ? '' : 'hidden' ?>><?= esc_html($slot === 'review' ? __('Stop bulk action', 'catalogue-photos') : __('Stop queuing', 'catalogue-photos')) ?></button>
            </form>
        <?php elseif ($slot === 'manual' && $tab !== 'batches') : ?>
            <a href="<?= esc_url(Admin::url(['tab' => 'batches'])) ?>"><?= esc_html__('View batch', 'catalogue-photos') ?></a>
        <?php endif; ?>
    </section>
    <?php if ($slot === 'manual' && $tab === 'batches') : ?>
        <section class="catalog-batch-progress catalog-batch-review" data-batch-review="<?= esc_attr($currentPage) ?>" <?= $failedOnly ? 'data-batch-status="failed"' : '' ?> aria-labelledby="catalog-batch-photos">
            <?= BatchReview::render($batch, $currentPage, $failedOnly) ?>
        </section>
    <?php elseif ($slot === 'auto') : ?>
        </details>
    <?php endif; ?>
<?php endforeach; ?>
