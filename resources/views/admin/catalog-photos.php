<?php

use CataloguePhotos\Admin;
use CataloguePhotos\BatchReview;
use CataloguePhotos\Batches;
use CataloguePhotos\Cutouts;
use CataloguePhotos\Jobs;
use CataloguePhotos\Media;
use CataloguePhotos\OpenAI;
use CataloguePhotos\ProductPreview;
use CataloguePhotos\Recommendations;
use CataloguePhotos\StudioStyle;

defined('ABSPATH') || exit;

$value = static fn (string $field) => isset($_GET[$field]) && is_string($_GET[$field]) ? wp_unslash($_GET[$field]) : '';
$operations = Jobs::operations();
$recommendations = Recommendations::labels();
$today = wp_date('Y-m-d');
?>

<div class="wrap sidroc-catalog-photos">
    <h1><?= esc_html__('Catalogue photos', 'catalogue-photos') ?></h1>
    <nav class="nav-tab-wrapper" aria-label="<?= esc_attr__('Catalogue photo sections', 'catalogue-photos') ?>">
        <?php foreach ($tabs as $key => $label) : ?>
            <a class="nav-tab<?= $key === $tab ? ' nav-tab-active' : '' ?>" href="<?= esc_url(Admin::url(['tab' => $key])) ?>"<?= $key === $tab ? ' aria-current="page"' : '' ?>><?= esc_html($label) ?></a>
        <?php endforeach; ?>
    </nav>

    <?php if ($notice) : ?>
        <div class="notice <?= $notice['error'] ? 'notice-error' : 'notice-success' ?>"><p><?= esc_html($notice['message']) ?></p></div>
    <?php endif; ?>

    <?php if (in_array($tab, ['photos', 'batches', 'jobs'], true)) : ?>
        <?php require __DIR__ . '/catalog-photo-progress.php'; ?>
    <?php endif; ?>

    <?php if ($tab === 'photos') :
        $product = absint($value('product'));
        $photos = $product && current_user_can('edit_post', $product) ? Media::originals($product) : [];
        $group = sanitize_key($value('group'));
        if (isset($recommendations[$group])) {
            $matchesGroup = array_filter($photos, static fn (int $id): bool => Recommendations::forPhoto($id) === $group, ARRAY_FILTER_USE_KEY);
            $group = $matchesGroup ? $group : '';
            $photos = $matchesGroup ?: $photos;
        } else {
            $group = '';
        }
        $attachment = absint($value('photo'));
        $attachment = isset($photos[$attachment]) ? $attachment : (int) array_key_first($photos);
        $search = sanitize_text_field($value('q'));
        $recommendation = sanitize_key($value('rec'));
        $filterCodes = Recommendations::filterCodes($recommendation);
        $recommendation = $filterCodes ? $recommendation : '';
        $excluded = Recommendations::exclusions((array) ($_GET['exclude'] ?? []), $value('exclude_live') === '1');
    ?>
        <?php if ($attachment) :
            $batchId = sanitize_text_field($value('batch'));
            $batchNavigation = BatchReview::navigation($batchId, $product, $attachment);
            $pageArgs = ['product' => $product, 'photo' => $attachment] + ($group !== '' ? ['group' => $group] : [])
                + ($batchNavigation ? ['batch' => $batchId] : []);
            $source = Media::source($attachment, 'resize');
            $scaled = !is_wp_error($source) && isset($source['scaled_fingerprint']);
            $digest = is_wp_error($source) ? '' : $source['digest'];
            $history = Jobs::history($attachment, $digest);
            $selectedJob = absint($value('job'));
            $job = $history[0] ?? null;
            foreach ($history as $previous) {
                if ((int) $previous['id'] === $selectedJob) {
                    $job = $previous;
                    break;
                }
            }
            $job = Admin::activePhotoJob($history, $attachment, $digest) ?? $job;
            $matches = $job && $digest !== '' && $job['source_hash'] === $digest;
            $processing = $matches && Jobs::inProgress($job) && current_user_can('edit_post', (int) $job['product_id']);
            $canReview = $matches && $job['status'] === 'review' && current_user_can('edit_post', (int) $job['product_id']);
            $display = Cutouts::displayId($attachment);
            $isLive = $canReview && $display !== $attachment && (int) $job['published_id'] === $display;
            $reviewing = $canReview && !$isLive;
            $generatedDraft = $canReview && $job['operation'] === 'generate';
            $checkDetails = $reviewing && (Jobs::usesOpenAI($job) || $job['operation'] === 'local_cutout');
            $resizeBackground = ($processing || $canReview) && $job['operation'] === 'resize'
                ? Recommendations::backgroundAfterResize(Recommendations::inspect($attachment)) : '';
            $preview = $reviewing ? Admin::previewUrl((int) $job['id']) : ($display !== $attachment ? wp_get_attachment_url($display) : '');
            $original = wp_get_original_image_url($attachment);
            $suggestion = Recommendations::forPhoto($attachment);
        ?>
            <p class="catalog-photo-navigation">
                <a href="<?= esc_url($batchNavigation['back'] ?? Admin::url()) ?>"><?= esc_html($batchNavigation ? __('Back to batch', 'catalogue-photos') : __('All products', 'catalogue-photos')) ?></a>
                <?php if ($storefront = ProductPreview::storefrontUrl($product)) : ?>
                    <a href="<?= esc_url($storefront) ?>" target="_blank" rel="noopener noreferrer"><?= esc_html__('View product (new tab)', 'catalogue-photos') ?></a>
                <?php endif; ?>
            </p>
            <?php if ($batchNavigation) : ?>
                <nav class="catalog-batch-photo-navigation" aria-label="<?= esc_attr__('Batch photo navigation', 'catalogue-photos') ?>">
                    <?php /* translators: %1$d: current photo position; %2$d: photos in the batch. */ ?>
                    <strong><?= esc_html(sprintf(__('Batch photo %1$d of %2$d', 'catalogue-photos'), $batchNavigation['position'], $batchNavigation['total'])) ?></strong>
                    <?php if ($batchNavigation['previous']) : ?>
                        <a class="button" href="<?= esc_url($batchNavigation['previous']) ?>"><?= esc_html__('Previous photo', 'catalogue-photos') ?></a>
                    <?php endif; ?>
                    <?php if ($batchNavigation['next']) : ?>
                        <a class="button" href="<?= esc_url($batchNavigation['next']) ?>"><?= esc_html__('Next photo', 'catalogue-photos') ?></a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
            <h2><?= esc_html(get_the_title($product)) ?></h2>
            <?php if ($group !== '') : ?>
                <p><?= esc_html($recommendations[$group]) ?> · <a href="<?= esc_url(Admin::url(['product' => $product, 'photo' => $attachment])) ?>"><?= esc_html__('Show all product photos', 'catalogue-photos') ?></a></p>
            <?php endif; ?>
            <p class="catalog-photo-recommendation" data-photo-recommendation data-recommendation="<?= esc_attr($suggestion) ?>"><strong><?= esc_html($recommendations[$suggestion]) ?></strong> <span><?= esc_html(Recommendations::explanation($suggestion)) ?></span></p>
            <ul class="catalog-photo-choices" aria-label="<?= esc_attr__('Product photos', 'catalogue-photos') ?>">
                <?php foreach ($photos as $id => $role) : ?>
                    <li><a class="button<?= $id === $attachment ? ' button-primary' : '' ?>" href="<?= esc_url(Admin::url(array_replace($pageArgs, ['photo' => $id]))) ?>"<?= $id === $attachment ? ' aria-current="page"' : '' ?>>
                        <?= wp_get_attachment_image(Cutouts::displayId($id), 'thumbnail', false, ['alt' => '', 'loading' => 'lazy']) ?>
                        <?php /* translators: %1$s: image role, %2$d: attachment ID. */ ?>
                        <?= esc_html(sprintf(__('%1$s · #%2$d', 'catalogue-photos'), $role, $id)) ?>
                    </a></li>
                <?php endforeach; ?>
            </ul>

            <div class="catalog-photo-comparison" id="catalog-photo-review">
                <figure>
                    <figcaption><?= esc_html__('Original', 'catalogue-photos') ?></figcaption>
                    <?= wp_get_attachment_image($attachment, 'large', false, ['alt' => __('Original product photo', 'catalogue-photos')]) ?>
                    <?php if ($original) : ?>
                        <a href="<?= esc_url($original) ?>" target="_blank" rel="noopener noreferrer"><?= esc_html__('Open full-size original (new tab)', 'catalogue-photos') ?></a>
                    <?php endif; ?>
                </figure>
                <figure>
                    <figcaption data-photo-draft-title><?= esc_html($reviewing ? Admin::draftTitle($job['operation']) : __('Storefront image', 'catalogue-photos')) ?></figcaption>
                    <img data-photo-draft-image data-photo-draft-control <?php if ($preview) : ?>src="<?= esc_url($preview) ?>"<?php else : ?>hidden<?php endif; ?> alt="<?= esc_attr__('Catalogue photo preview', 'catalogue-photos') ?>" decoding="async">
                    <a data-photo-draft-file data-photo-draft-control <?php if ($preview) : ?>href="<?= esc_url($preview) ?>"<?php else : ?>hidden<?php endif; ?> target="_blank" rel="noopener noreferrer"><?= esc_html__('Open full-size preview (new tab)', 'catalogue-photos') ?></a>
                    <p data-photo-draft-empty data-photo-draft-control <?= $preview ? 'hidden' : '' ?>><?= esc_html__('The storefront uses the original photo.', 'catalogue-photos') ?></p>
                </figure>
            </div>

            <?php if ($resizeBackground !== '') : ?>
                <p class="description"><?= esc_html($resizeBackground) ?></p>
            <?php endif; ?>
            <?php if (is_wp_error($source)) : ?>
                <p><?= esc_html($source->get_error_message()) ?></p>
            <?php elseif (current_user_can('upload_files')) : ?>
                <?php if ($scaled) : ?>
                    <p class="description"><?= esc_html__('Processing uses the smaller copy saved by WordPress.', 'catalogue-photos') ?></p>
                <?php endif; ?>
                <form action="<?= esc_url(Admin::actionUrl()) ?>" method="post" class="catalog-photo-form">
                    <?php wp_nonce_field('sidroc_catalog_photo'); ?>
                    <input type="hidden" name="action" value="sidroc_catalog_photo">
                    <input type="hidden" name="product" value="<?= esc_attr($product) ?>">
                    <input type="hidden" name="photo" value="<?= esc_attr($attachment) ?>">
                    <?php if ($batchNavigation) : ?><input type="hidden" name="batch" value="<?= esc_attr($batchId) ?>"><?php endif; ?>
                    <?php if ($group !== '') : ?><input type="hidden" name="group" value="<?= esc_attr($group) ?>"><?php endif; ?>
                    <input type="hidden" name="job" value="<?= esc_attr($job['id'] ?? 0) ?>">
                    <div data-photo-job-actions <?= $processing ? 'hidden' : '' ?>>
                        <?php if ($isLive) : ?>
                            <div class="catalog-photo-actions">
                                <?php if ($storefront) : ?><a class="button button-primary" href="<?= esc_url($storefront) ?>" target="_blank" rel="noopener noreferrer"><?= esc_html__('View on storefront', 'catalogue-photos') ?></a><?php endif; ?>
                                <button class="button" name="operation" value="keep"><?= esc_html__('Restore original', 'catalogue-photos') ?></button>
                            </div>
                            <details class="catalog-photo-change">
                            <summary><?= esc_html__('Change image', 'catalogue-photos') ?></summary>
                        <?php endif; ?>
                        <div class="catalog-photo-actions">
                        <?php if (!$isLive) : ?>
                            <?php $previewProduct = $reviewing ? ProductPreview::url($product, $attachment, (int) $job['id']) : ''; ?>
                            <a class="button" data-photo-draft-product data-photo-draft-control <?php if ($previewProduct) : ?>href="<?= esc_url($previewProduct) ?>"<?php else : ?>hidden<?php endif; ?> target="_blank" rel="noopener noreferrer"><?= esc_html__('Preview on product page', 'catalogue-photos') ?></a>
                            <button class="button button-primary" name="operation" value="approve" data-photo-draft-approve data-photo-draft-control <?= $reviewing ? '' : 'hidden' ?>><?= esc_html__('Approve for storefront', 'catalogue-photos') ?></button>
                        <?php endif; ?>
                        <button class="button" name="operation" value="generate" data-photo-draft-generate data-photo-draft-control <?= $generatedDraft ? 'hidden' : '' ?>><?= esc_html($operations['generate']) ?></button>
                        <button class="button" name="operation" value="regenerate" data-photo-draft-regenerate data-photo-draft-control <?= $generatedDraft ? '' : 'hidden' ?>><?= esc_html__('Generate another draft', 'catalogue-photos') ?></button>
                        <?php if (!$isLive) : ?><button class="button" name="operation" value="keep"><?= esc_html__('Use original', 'catalogue-photos') ?></button><?php endif; ?>
                        </div>
                    <?php if ($connection['ref'] !== '') : ?>
                        <details class="catalog-photo-custom-prompt">
                            <summary><?= esc_html__('Custom prompt for this photo', 'catalogue-photos') ?></summary>
                            <label for="catalog-custom-prompt" class="screen-reader-text"><?= esc_html__('Photo-specific studio instructions', 'catalogue-photos') ?></label>
                            <textarea id="catalog-custom-prompt" name="custom_prompt" rows="4" maxlength="1200" placeholder="<?= esc_attr__('e.g. Keep the close-up framing and remove the grey background.', 'catalogue-photos') ?>"></textarea>
                            <p class="description"><?= esc_html__('These instructions supplement the global studio rules for this request and use the normal generation budget.', 'catalogue-photos') ?></p>
                            <button class="button" name="operation" value="generate_custom"><?= esc_html__('Generate with this prompt', 'catalogue-photos') ?></button>
                        </details>
                    <?php endif; ?>
                    <?php if ($connection['ref'] === '') : ?>
                        <p class="description"><?= esc_html__('Connect an OpenAI project in Settings to generate studio drafts.', 'catalogue-photos') ?></p>
                    <?php endif; ?>
                    <?php if (!$isLive) : ?><p class="description" data-photo-draft-reminder data-photo-draft-control <?= $checkDetails ? '' : 'hidden' ?>><?= esc_html($settings['studio_profile'] === StudioStyle::BAKERY_PROFILE
                        ? __('Check portion count, pastry edges, pale icing and packaging text against the original before approving.', 'catalogue-photos')
                        : __('Check pale edges, labels, display readings and accessories against the original before approving.', 'catalogue-photos')) ?></p><?php endif; ?>
                        <?php if ($isLive) : ?></details><?php endif; ?>
                    </div>
                    <?php if ($processing && $job['status'] === 'queued' && (int) $job['product_id'] === $product && (int) $job['attachment_id'] === $attachment) : ?>
                        <p data-photo-job-cancel><button class="button" name="operation" value="cancel"><?= esc_html__('Cancel queued request', 'catalogue-photos') ?></button></p>
                    <?php endif; ?>
                </form>
            <?php endif; ?>

            <?php if (!$isLive && $matches && current_user_can('edit_post', (int) $job['product_id'])) :
                $requestStatus = Admin::jobView($job);
            ?>
                <section class="catalog-photo-job" data-photo-job="<?= esc_attr($job['id']) ?>" data-product="<?= esc_attr($product) ?>" data-photo="<?= esc_attr($attachment) ?>" data-active="<?= esc_attr($requestStatus['active'] ? '1' : '0') ?>" <?php if ($batchNavigation) : ?>data-batch-id="<?= esc_attr($batchId) ?>"<?php endif; ?> aria-labelledby="catalog-photo-request-title">
                    <div class="catalog-batch-heading">
                        <h2 id="catalog-photo-request-title"><?= esc_html($operations[$job['operation']]) ?></h2>
                        <strong data-photo-job-status><?= esc_html($requestStatus['label']) ?></strong>
                    </div>
                    <progress max="3" value="<?= esc_attr($requestStatus['step']) ?>" aria-label="<?= esc_attr__('Photo request stages', 'catalogue-photos') ?>" <?= $requestStatus['step'] ? '' : 'hidden' ?>></progress>
                    <p class="catalog-batch-counts" aria-live="polite" data-photo-job-message><?= esc_html($requestStatus['message']) ?></p>
                    <a data-photo-job-review href="<?= esc_url(Admin::url($pageArgs + ['job' => $job['id'], 'review' => 1]) . '#catalog-photo-review') ?>" <?= $job['status'] === 'review' ? '' : 'hidden' ?>><?= esc_html__('Review draft', 'catalogue-photos') ?></a>
                    <?php if (Jobs::usesOpenAI($job) && current_user_can('manage_options')) : ?>
                        <a class="catalog-job-diagnostics-link" href="<?= esc_url(Admin::url(['tab' => 'diagnostics', 'job_id' => $job['id']])) ?>"><?= esc_html__('View diagnostics', 'catalogue-photos') ?></a>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <?php if ($history) : ?>
                <h2><?= esc_html__('Photo history', 'catalogue-photos') ?></h2>
                <ul class="catalog-photo-history">
                    <?php foreach ($history as $previous) : ?>
                        <li>
                            <a href="<?= esc_url(Admin::url($pageArgs + ['job' => $previous['id']])) ?>"<?= $job === $previous ? ' aria-current="page"' : '' ?>><?= esc_html($operations[$previous['operation']]) ?></a>
                            <?php if (Jobs::usesOpenAI($previous)) : ?> · <?= esc_html(OpenAI::models()[$previous['model'] ?: OpenAI::MODEL] ?? $previous['model']) ?><?php endif; ?>
                            · <time datetime="<?= esc_attr(wp_date('c', (int) $previous['created'])) ?>"><?= esc_html(Admin::dateLabel((int) $previous['created'])) ?></time>
                            · <span<?= $job === $previous ? ' data-photo-history-status' : '' ?>><?= esc_html((int) $previous['published_id'] === $display && $display !== $attachment ? __('Replacement live', 'catalogue-photos') : Admin::status($previous, $digest)) ?></span>
                            <?php if ($previous['error']) : ?> · <?= esc_html($previous['error']) ?><?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($processing) : ?>
                    <p data-photo-job-refresh><a class="button" href="<?= esc_url(Admin::url($pageArgs + ['job' => $job['id']])) ?>"><?= esc_html__('Refresh status', 'catalogue-photos') ?></a></p>
                <?php endif; ?>
            <?php endif; ?>
        <?php elseif ($product && get_post_type($product) === 'product' && ($editProduct = get_edit_post_link($product, 'raw'))) : ?>
            <p class="catalog-photo-navigation"><a href="<?= esc_url(Admin::url()) ?>"><?= esc_html__('All products', 'catalogue-photos') ?></a></p>
            <h2><?= esc_html(get_the_title($product)) ?></h2>
            <p><?= esc_html__('This product needs a source photo.', 'catalogue-photos') ?></p>
            <a class="button" href="<?= esc_url($editProduct . '#postimagediv') ?>"><?= esc_html__('Add a product photo', 'catalogue-photos') ?></a>
        <?php else :
            $excludedCodes = Recommendations::excludedCodes($excluded);
            $products = Admin::products($search, $currentPage, $recommendation, excluded: $excluded);
            $canBatch = current_user_can('upload_files');
            $matchingCount = $canBatch && $products->posts ? count(Admin::matchingProducts($search, $recommendation, excluded: $excluded)) : 0;
        ?>
            <div class="catalog-photo-toolbar">
                <form action="<?= esc_url(admin_url('admin.php')) ?>" class="catalog-photo-search" method="get">
                    <input type="hidden" name="page" value="sidroc-catalog-photos">
                    <label class="catalog-photo-filter-field">
                        <?= esc_html__('Product name or SKU', 'catalogue-photos') ?>
                        <input id="catalog-photo-query" name="q" type="search" value="<?= esc_attr($search) ?>">
                    </label>
                    <label class="catalog-photo-filter-field">
                        <?= esc_html__('Recommendation', 'catalogue-photos') ?>
                        <select id="catalog-photo-filter" name="rec">
                            <option value=""><?= esc_html__('All recommendations', 'catalogue-photos') ?></option>
                            <option value="attention" <?= selected('attention', $recommendation, false) ?>><?= esc_html__('Needs attention', 'catalogue-photos') ?></option>
                            <?php foreach ($recommendations as $code => $label) : ?>
                                <option value="<?= esc_attr($code) ?>" <?= selected($code, $recommendation, false) ?>><?= esc_html($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <div class="catalog-photo-filter-field">
                        <span id="catalog-photo-exclusions-label"><?= esc_html__('Exclude recommendations', 'catalogue-photos') ?></span>
                        <details class="catalog-photo-exclusions" data-catalog-exclusions>
                            <summary aria-labelledby="catalog-photo-exclusions-label catalog-photo-exclusion-value">
                                <span id="catalog-photo-exclusion-value" class="catalog-photo-exclusion-value" data-catalog-exclusion-value>
                                    <?php if (!$excluded) : ?>
                                        <?= esc_html__('None selected', 'catalogue-photos') ?>
                                    <?php else : ?>
                                        <?php foreach (array_slice($excluded, 0, 2) as $code) : ?>
                                            <span class="catalog-photo-exclusion-token"><?= esc_html($recommendations[$code]) ?></span>
                                        <?php endforeach; ?>
                                        <?php if (count($excluded) > 2) : ?>
                                            <?php /* translators: %s: additional excluded recommendations. */ ?>
                                            <span class="catalog-photo-exclusion-token"><?= esc_html(sprintf(__('+%s more', 'catalogue-photos'), number_format_i18n(count($excluded) - 2))) ?></span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </span>
                            </summary>
                            <div class="catalog-photo-exclusion-options">
                                <?php foreach ($recommendations as $code => $label) : ?>
                                    <label>
                                        <input type="checkbox" name="exclude[]" value="<?= esc_attr($code) ?>" <?= checked(in_array($code, $excluded, true), true, false) ?>>
                                        <span><?= esc_html($label) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </details>
                    </div>
                    <button class="button" type="submit"><?= esc_html__('Apply filters', 'catalogue-photos') ?></button>
                </form>
                <?php if ($canBatch) : ?>
                    <form id="catalog-photo-bulk" action="<?= esc_url(Admin::actionUrl()) ?>" method="post" class="catalog-photo-actions">
                        <input type="hidden" name="action" value="sidroc_catalog_photo_batch">
                        <input type="hidden" name="_wpnonce" value="<?= esc_attr(wp_create_nonce('sidroc_catalog_photo_batch')) ?>">
                        <input type="hidden" name="q" value="<?= esc_attr($search) ?>">
                        <input type="hidden" name="rec" value="<?= esc_attr($recommendation) ?>">
                        <?php foreach ($excluded as $code) : ?>
                            <input type="hidden" name="exclude[]" value="<?= esc_attr($code) ?>">
                        <?php endforeach; ?>
                        <?php if ($matchingCount) : ?>
                            <div class="catalog-photo-selection">
                                <label class="catalog-photo-scope">
                                    <input type="checkbox" name="scope" value="matching" data-catalog-select-matching>
                                    <?= esc_html__('Select all matching products across all pages', 'catalogue-photos') ?>
                                </label>
                                <span class="catalog-photo-selection-count" role="status" data-catalog-selection-count="<?= esc_attr($matchingCount) ?>">
                                    <?php /* translators: %s: number of selected products. */ ?>
                                    <?= esc_html(sprintf(_n('%s product selected', '%s products selected', 0, 'catalogue-photos'), number_format_i18n(0))) ?>
                                </span>
                            </div>
                        <?php endif; ?>
                        <div class="catalog-photo-bulk-controls">
                            <label for="catalog-photo-bulk-mode" class="screen-reader-text"><?= esc_html__('Bulk action', 'catalogue-photos') ?></label>
                            <select name="mode" id="catalog-photo-bulk-mode">
                                <?php foreach (Batches::manualModes() as $code => $label) : ?>
                                    <option value="<?= esc_attr($code) ?>"><?= esc_html($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button class="button button-primary"><?= esc_html__('Run on selected', 'catalogue-photos') ?></button>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
            <table class="widefat striped catalog-photo-list">
                <thead><tr>
                    <?php if ($canBatch) : ?><td class="catalog-photo-check"><input type="checkbox" aria-label="<?= esc_attr__('Select all products on this page', 'catalogue-photos') ?>" data-catalog-select-all></td><?php endif; ?>
                    <th scope="col"><?= esc_html__('Product', 'catalogue-photos') ?></th>
                    <th scope="col"><?= esc_html__('Photo previews', 'catalogue-photos') ?></th>
                    <th scope="col"><?= esc_html__('Recommendations', 'catalogue-photos') ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($products->posts as $id) :
                    if (!current_user_can('edit_post', $id)) { continue; }
                    $sources = Media::originals($id);
                    $hasSources = (bool) $sources;
                    if (!$hasSources && in_array('missing', $excluded, true)) { continue; }
                    $title = get_the_title($id);
                    $storefront = ProductPreview::storefrontUrl($id);
                    $suggestions = [];
                    foreach (array_keys($sources) as $photoId) {
                        $suggestion = Recommendations::forPhoto($photoId);
                        if (in_array($suggestion, $excludedCodes, true)
                            || ($recommendation === 'attention' && !in_array($suggestion, $filterCodes, true))) {
                            unset($sources[$photoId]);
                            continue;
                        }
                        $suggestions[$suggestion][] = $photoId;
                    }
                ?>
                    <tr>
                        <?php if ($canBatch) : ?>
                            <?php /* translators: %s: product name. */ ?>
                            <td class="catalog-photo-check"><input type="checkbox" name="products[]" form="catalog-photo-bulk" value="<?= esc_attr($id) ?>" aria-label="<?= esc_attr(sprintf(__('Select %s', 'catalogue-photos'), $title)) ?>" data-catalog-select-item></td>
                        <?php endif; ?>
                        <th scope="row"><a href="<?= esc_url(Admin::url(['product' => $id])) ?>"><?= esc_html($title) ?></a>
                            <span class="catalog-photo-sku"><?= esc_html((string) get_post_meta($id, '_sku', true)) ?></span>
                            <?php if ($storefront) : ?>
                                <?php /* translators: %s: product name. */ ?>
                                <a class="catalog-photo-storefront" href="<?= esc_url($storefront) ?>" target="_blank" rel="noopener noreferrer" aria-label="<?= esc_attr(sprintf(__('View %s on the storefront (new tab)', 'catalogue-photos'), $title)) ?>"><?= esc_html__('View product', 'catalogue-photos') ?></a>
                            <?php endif; ?>
                        </th>
                        <td><div class="catalog-photo-thumbnails">
                            <?php foreach (array_slice($sources, 0, 3, true) as $imageId => $role) : ?>
                                <?php /* translators: %1$s: image role, %2$s: product name. */ ?>
                                <a href="<?= esc_url(Admin::url(['product' => $id, 'photo' => $imageId])) ?>" aria-label="<?= esc_attr(sprintf(__('Review %1$s photo for %2$s', 'catalogue-photos'), $role, $title)) ?>">
                                    <?= wp_get_attachment_image(Cutouts::displayId($imageId), 'thumbnail', false, ['alt' => '', 'loading' => 'lazy']) ?>
                                </a>
                            <?php endforeach; ?>
                            <?php if (count($sources) > 3) : ?><a href="<?= esc_url(Admin::url(['product' => $id])) ?>"><?= esc_html(sprintf(__('+%d more', 'catalogue-photos'), count($sources) - 3)) ?></a><?php endif; ?>
                            <?php if (!$hasSources) : ?><span class="description"><?= esc_html__('No photo', 'catalogue-photos') ?></span><?php endif; ?>
                        </div></td>
                        <td><ul class="catalog-photo-suggestions">
                            <?php foreach (['draft', 'processing', 'generate', 'missing', 'resize_cutout', 'cutout', 'resize_scene', 'scene', 'resize', 'published', 'original', 'keep'] as $code) : if (!isset($suggestions[$code])) { continue; } ?>
                                <li data-recommendation="<?= esc_attr($code) ?>"><a href="<?= esc_url(Admin::url(['product' => $id, 'photo' => $suggestions[$code][0], 'group' => $code])) ?>"><?= esc_html($recommendations[$code]) ?><?php if (count($sources) > 1) : ?> · <?= esc_html(count($suggestions[$code])) ?><?php endif; ?></a></li>
                            <?php endforeach; ?>
                            <?php if (!$hasSources) : ?><li data-recommendation="missing"><a href="<?= esc_url(get_edit_post_link($id, 'raw') . '#postimagediv') ?>"><?= esc_html($recommendations['missing']) ?></a></li><?php endif; ?>
                        </ul></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$products->posts) : ?><tr><td colspan="4"><?= esc_html($recommendation && !$excluded ? __('No scanned products match this recommendation. Run a catalogue scan to update the filter.', 'catalogue-photos') : __('No products found.', 'catalogue-photos')) ?></td></tr><?php endif; ?>
                </tbody>
            </table>
            <?php if ($products->max_num_pages > 1) : ?>
                <nav class="catalog-photo-pagination catalog-photo-pagination--numbered" aria-label="<?= esc_attr__('Catalogue photo pages', 'catalogue-photos') ?>">
                    <span class="catalog-photo-page-position">
                        <?php /* translators: %1$s: current page number, %2$s: number of pages. */ ?>
                        <?= esc_html(sprintf(__('Page %1$s of %2$s', 'catalogue-photos'), number_format_i18n($currentPage), number_format_i18n($products->max_num_pages))) ?>
                    </span>
                    <div class="catalog-photo-page-links"><?= wp_kses_post(paginate_links([
                        'base' => Admin::url(['q' => $search, 'rec' => $recommendation, 'exclude' => $excluded ?: false, 'pg' => '%#%']),
                        'format' => '', 'current' => $currentPage, 'total' => $products->max_num_pages,
                        'prev_text' => __('Previous', 'catalogue-photos'), 'next_text' => __('Next', 'catalogue-photos'),
                    ])) ?></div>
                </nav>
            <?php endif; ?>
        <?php endif; ?>

    <?php elseif ($tab === 'batches') : ?>
        <?php if (current_user_can('edit_others_products') && current_user_can('upload_files')) : ?>
            <section class="catalog-batch-progress" aria-labelledby="catalogue-batch-title">
                <h2 id="catalogue-batch-title"><?= esc_html__('Run across the catalogue', 'catalogue-photos') ?></h2>
                <p><?= esc_html__('Scan featured, gallery and variation photos for recommendations, or process recommended changes as drafts for review. Paid batches pause at the configured limits.', 'catalogue-photos') ?></p>
                <form action="<?= esc_url(Admin::actionUrl()) ?>" method="post" class="catalog-photo-actions">
                    <input type="hidden" name="action" value="sidroc_catalog_photo_batch">
                    <input type="hidden" name="scope" value="catalogue">
                    <input type="hidden" name="_wpnonce" value="<?= esc_attr(wp_create_nonce('sidroc_catalog_photo_batch')) ?>">
                    <label for="catalogue-batch-mode" class="screen-reader-text"><?= esc_html__('Catalogue batch action', 'catalogue-photos') ?></label>
                    <select name="mode" id="catalogue-batch-mode">
                        <?php foreach (Batches::manualModes(catalogue: true) as $code => $label) : ?>
                            <option value="<?= esc_attr($code) ?>"><?= esc_html($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button class="button button-primary"><?= esc_html__('Start batch', 'catalogue-photos') ?></button>
                </form>
            </section>
        <?php endif; ?>
        <p><a href="<?= esc_url(Admin::url()) ?>"><?= esc_html__('Choose specific products on the Photos tab', 'catalogue-photos') ?></a></p>

    <?php elseif ($tab === 'rules') : ?>
        <section class="catalog-batch-progress" aria-labelledby="catalog-photo-defaults">
            <h2 id="catalog-photo-defaults"><?= esc_html__('Photo scanner rules', 'catalogue-photos') ?></h2>
            <p><?= esc_html__('Recommendations use photo size and sampled edges. One photo can need both a resize and background work.', 'catalogue-photos') ?></p>
            <table class="widefat striped">
                <thead><tr><th scope="col"><?= esc_html__('What the scanner sees', 'catalogue-photos') ?></th><th scope="col"><?= esc_html__('Recommendation', 'catalogue-photos') ?></th></tr></thead>
                <tbody>
                    <tr><th scope="row"><?= esc_html__('Missing or unsupported source file', 'catalogue-photos') ?></th><td><?= esc_html($recommendations['missing']) ?></td></tr>
                    <tr><th scope="row"><?= esc_html__('Long edge below 700 px or short edge below 360 px', 'catalogue-photos') ?></th><td><?= esc_html($recommendations['generate']) ?></td></tr>
                    <tr><th scope="row"><?= esc_html__('Oversized photo with an already transparent background', 'catalogue-photos') ?></th><td><?= esc_html($recommendations['resize']) ?></td></tr>
                    <tr><th scope="row"><?= esc_html__('Oversized photo on a plain white or grey studio backdrop', 'catalogue-photos') ?></th><td><?= esc_html($recommendations['resize_cutout']) ?></td></tr>
                    <tr><th scope="row"><?= esc_html__('Oversized photo with a scene or unclear subject boundary', 'catalogue-photos') ?></th><td><?= esc_html($recommendations['resize_scene']) ?></td></tr>
                    <tr><th scope="row"><?= esc_html__('A visible product on a plain white or grey studio backdrop', 'catalogue-photos') ?></th><td><?= esc_html($recommendations['cutout']) ?></td></tr>
                    <tr><th scope="row"><?= esc_html__('Opaque scene or an unclear subject boundary', 'catalogue-photos') ?></th><td><?= esc_html($recommendations['scene']) ?></td></tr>
                    <tr><th scope="row"><?= esc_html__('Other photos', 'catalogue-photos') ?></th><td><?= esc_html($recommendations['keep']) ?></td></tr>
                </tbody>
            </table>
            <p><?= esc_html__('Catalogue resizes fit within 1,536 px without cropping or enlarging.', 'catalogue-photos') ?></p>
            <h3><?= esc_html(StudioStyle::profiles()[$settings['studio_profile']] ?? StudioStyle::profiles()['standard']) ?></h3>
            <?php /* translators: %1$s: square canvas dimension; %2$s: background colour; %3$d: percentage occupied by the subject along the longer edge. */ ?>
            <p><?= esc_html(sprintf(__('Studio drafts use a %1$s × %1$s PNG with a %2$s background. The longest edge of the product fills %3$d%% of the frame.', 'catalogue-photos'), number_format_i18n(StudioStyle::CANVAS), $settings['background_color'] === 'transparent' ? __('transparent', 'catalogue-photos') : strtoupper($settings['background_color']), StudioStyle::COVERAGE)) ?></p>
            <?php if ($settings['studio_document_name'] !== '') : ?>
                <p><?= esc_html(sprintf(__('The studio prompt includes “%s”.', 'catalogue-photos'), $settings['studio_document_name'])) ?></p>
            <?php endif; ?>
            <details>
                <summary><?= esc_html__('View the global studio prompt', 'catalogue-photos') ?></summary>
                <?= wp_kses_post(wpautop(esc_html(OpenAI::studioPrompt($settings)))) ?>
            </details>
        </section>

    <?php elseif ($tab === 'jobs') :
        $filter = sanitize_key($value('filter'));
        $jobs = Jobs::recent($currentPage, $filter);
        $canBatch = current_user_can('upload_files');
    ?>
        <div class="catalog-photo-actions" aria-label="<?= esc_attr__('Filter photo requests', 'catalogue-photos') ?>">
            <?php foreach (['' => __('All requests', 'catalogue-photos'), 'ready' => __('Ready for review', 'catalogue-photos'), 'queued' => __('Queued', 'catalogue-photos')] as $key => $label) : ?>
                <a class="button<?= $key === $filter ? ' button-primary' : '' ?>" href="<?= esc_url(Admin::url(['tab' => 'jobs', 'filter' => $key])) ?>" <?= $key === $filter ? 'aria-current="page"' : '' ?>><?= esc_html($label) ?></a>
            <?php endforeach; ?>
        </div>
        <?php if ($canBatch && $jobs) : ?>
            <form id="catalog-review-bulk" action="<?= esc_url(Admin::actionUrl()) ?>" method="post" class="catalog-photo-actions">
                <input type="hidden" name="action" value="sidroc_catalog_photo_batch">
                <input type="hidden" name="_wpnonce" value="<?= esc_attr(wp_create_nonce('sidroc_catalog_photo_batch')) ?>">
                <label for="catalog-review-mode" class="screen-reader-text"><?= esc_html__('Bulk review action', 'catalogue-photos') ?></label>
                <select id="catalog-review-mode" name="mode">
                    <?php foreach (Batches::reviewModes() as $code => $label) : ?>
                        <option value="<?= esc_attr($code) ?>"><?= esc_html($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <button class="button button-primary"><?= esc_html__('Apply to selected', 'catalogue-photos') ?></button>
            </form>
            <?php if ($filter === 'ready' && current_user_can('edit_others_products')) : ?>
                <form action="<?= esc_url(Admin::actionUrl()) ?>" method="post" class="catalog-photo-actions">
                    <input type="hidden" name="action" value="sidroc_catalog_photo_batch">
                    <input type="hidden" name="_wpnonce" value="<?= esc_attr(wp_create_nonce('sidroc_catalog_photo_batch')) ?>">
                    <input type="hidden" name="scope" value="all_ready">
                    <button class="button" name="mode" value="approve_drafts"><?= esc_html__('Approve all latest drafts', 'catalogue-photos') ?></button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
        <table class="widefat striped catalog-photo-list">
            <thead><tr>
                <?php if ($canBatch) : ?><td class="catalog-photo-check"><input type="checkbox" aria-label="<?= esc_attr__('Select all jobs on this page', 'catalogue-photos') ?>" data-catalog-select-all></td><?php endif; ?>
                <th scope="col"><?= esc_html__('Photo request', 'catalogue-photos') ?></th><th scope="col"><?= esc_html__('Original and draft', 'catalogue-photos') ?></th><th scope="col"><?= esc_html__('Status', 'catalogue-photos') ?></th><th scope="col"><?= esc_html__('OpenAI project', 'catalogue-photos') ?></th>
            </tr></thead>
            <tbody>
                <?php foreach (array_slice($jobs, 0, 25) as $entry) : if (!current_user_can('edit_post', (int) $entry['product_id'])) { continue; } ?>
                    <?php $jobLink = Admin::url(['product' => $entry['product_id'], 'photo' => $entry['attachment_id'], 'job' => $entry['id']]); ?>
                    <tr>
                        <?php if ($canBatch) : ?>
                            <?php /* translators: %d: photo request ID. */ ?>
                            <td class="catalog-photo-check"><input type="checkbox" name="jobs[]" form="catalog-review-bulk" value="<?= esc_attr($entry['id']) ?>" aria-label="<?= esc_attr(sprintf(__('Select photo request %d', 'catalogue-photos'), $entry['id'])) ?>" data-catalog-select-item></td>
                        <?php endif; ?>
                        <th scope="row"><a href="<?= esc_url($jobLink) ?>"><?= esc_html(get_the_title((int) $entry['product_id'])) ?></a>
                            <br><?= esc_html($operations[$entry['operation']]) ?></th>
                        <td><a class="catalog-photo-thumbnails" href="<?= esc_url($jobLink) ?>" aria-label="<?= esc_attr__('Compare photo versions', 'catalogue-photos') ?>">
                            <?= wp_get_attachment_image((int) $entry['attachment_id'], 'thumbnail', false, ['alt' => __('Original', 'catalogue-photos'), 'loading' => 'lazy']) ?>
                            <?php if ($entry['status'] === 'review') : ?><img src="<?= esc_url(Admin::previewUrl((int) $entry['id'], true)) ?>" alt="<?= esc_attr__('Draft', 'catalogue-photos') ?>" loading="lazy" decoding="async"><?php endif; ?>
                        </a></td>
                        <td><?= esc_html(Admin::status($entry)) ?><?php if ($entry['error']) : ?><br><?= esc_html($entry['error']) ?><?php endif; ?></td>
                        <td><?= esc_html($entry['account']) ?>
                            <?php if (Jobs::usesOpenAI($entry)) : ?>
                                <span class="catalog-photo-job-model"><?= esc_html(OpenAI::models()[$entry['model'] ?: OpenAI::MODEL] ?? $entry['model']) ?></span>
                                <?php if (current_user_can('manage_options')) : ?>
                                    <?php /* translators: %s: generation request ID. */ ?>
                                    <a class="catalog-job-diagnostics-link" href="<?= esc_url(Admin::url(['tab' => 'diagnostics', 'job_id' => $entry['id']])) ?>" aria-label="<?= esc_attr(sprintf(__('Diagnostics for request #%s', 'catalogue-photos'), $entry['id'])) ?>"><?= esc_html__('Diagnostics', 'catalogue-photos') ?></a>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$jobs) : ?><tr><td colspan="<?= $canBatch ? 5 : 4 ?>"><?= esc_html__('No photo jobs match this view.', 'catalogue-photos') ?></td></tr><?php endif; ?>
            </tbody>
        </table>
        <div class="catalog-photo-pagination">
            <?php if ($currentPage > 1) : ?><a class="button" href="<?= esc_url(Admin::url(['tab' => 'jobs', 'pg' => $currentPage - 1, 'filter' => $filter])) ?>"><?= esc_html__('Previous page', 'catalogue-photos') ?></a><?php endif; ?>
            <?php if (count($jobs) > 25) : ?><a class="button" href="<?= esc_url(Admin::url(['tab' => 'jobs', 'pg' => $currentPage + 1, 'filter' => $filter])) ?>"><?= esc_html__('Next page', 'catalogue-photos') ?></a><?php endif; ?>
        </div>

    <?php elseif ($tab === 'diagnostics') : ?>
        <?php require __DIR__ . '/catalog-photo-diagnostics.php'; ?>

    <?php elseif ($tab === 'usage') :
        $first = current_datetime()->modify('-29 days')->format('Y-m-d');
        $usage = Jobs::usage(min($first, wp_date('Y-m-01')));
        $spend = $reserved = $requests = $monthly = 0;
        foreach ($usage as $row) {
            if (str_starts_with($row['billing_day'], substr($today, 0, 7))) {
                $monthly += (int) $row['cost'] + (int) $row['reserved'];
            }
            if ($row['billing_day'] === $today) {
                $spend += (int) $row['cost'];
                $reserved += (int) $row['reserved'];
                $requests += (int) $row['requests'];
            }
        }
    ?>
        <div class="catalog-photo-metrics">
            <div><span><?= esc_html__('Today’s estimated spend', 'catalogue-photos') ?></span><strong><?= esc_html(Admin::dollars($spend)) ?></strong></div>
            <div><span><?= esc_html__('Reserved today', 'catalogue-photos') ?></span><strong><?= esc_html(Admin::dollars($reserved)) ?></strong></div>
            <div><span><?= esc_html__('Today’s remaining budget', 'catalogue-photos') ?></span><strong><?= esc_html(Admin::dollars(max(0, $settings['daily'] - $spend - $reserved))) ?></strong></div>
            <div><span><?= esc_html__('Today’s requests / limit', 'catalogue-photos') ?></span><strong><?= esc_html($requests . ' / ' . $settings['quota']) ?></strong></div>
            <div><span><?= esc_html__('This month’s available budget', 'catalogue-photos') ?></span><strong><?= esc_html(Admin::dollars(max(0, $settings['monthly'] - $monthly))) ?></strong></div>
            <div>
                <span><?= esc_html__('OpenAI credit snapshot', 'catalogue-photos') ?></span>
                <?php if ($settings['balance_date']) : ?><span><?= esc_html(Admin::dateLabel($settings['balance_date'])) ?></span><?php endif; ?>
                <?php if ($settings['balance_expires']) : ?>
                    <?php /* translators: %s: credit expiry date. */ ?>
                    <span><?= esc_html(sprintf(__('Expires %s', 'catalogue-photos'), Admin::dateLabel($settings['balance_expires']))) ?></span>
                <?php endif; ?>
                <strong><?= esc_html($settings['balance'] !== null ? Admin::dollars($settings['balance']) : __('No snapshot', 'catalogue-photos')) ?></strong>
            </div>
        </div>
        <p><?= esc_html__('Spend is estimated from OpenAI’s reported tokens. Requests with an unconfirmed charge retain their reserved amount in the estimate. OpenAI Billing shows the exact balance and billed usage.', 'catalogue-photos') ?> <a href="<?= esc_url(OpenAI::BILLING_URL) ?>"><?= esc_html__('OpenAI Billing', 'catalogue-photos') ?></a></p>
        <table class="widefat striped">
            <caption><?= esc_html__('Generation usage over the last 30 days', 'catalogue-photos') ?></caption>
            <thead><tr><th scope="col"><?= esc_html__('Date', 'catalogue-photos') ?></th><th scope="col"><?= esc_html__('Project', 'catalogue-photos') ?></th><th scope="col"><?= esc_html__('Requests', 'catalogue-photos') ?></th><th scope="col"><?= esc_html__('Estimated spend', 'catalogue-photos') ?></th><th scope="col"><?= esc_html__('Reserved', 'catalogue-photos') ?></th></tr></thead>
            <tbody>
                <?php foreach ($usage as $row) : if ($row['billing_day'] < $first) { continue; } ?>
                    <tr><th scope="row"><time datetime="<?= esc_attr($row['billing_day']) ?>"><?= esc_html(Admin::dateLabel($row['billing_day'])) ?></time></th><td><?= esc_html($row['account']) ?></td><td><?= esc_html($row['requests']) ?></td><td><?= esc_html(Admin::dollars((int) $row['cost'])) ?></td><td><?= esc_html(Admin::dollars((int) $row['reserved'])) ?></td></tr>
                <?php endforeach; ?>
                <?php if (!$usage) : ?><tr><td colspan="5"><?= esc_html__('No generation usage yet.', 'catalogue-photos') ?></td></tr><?php endif; ?>
            </tbody>
        </table>

    <?php elseif ($tab === 'settings') :
        $connected = $connection['key'] !== '';
        $paused = Jobs::paused($connection['ref']);
    ?>
        <form action="<?= esc_url(Admin::actionUrl()) ?>" method="post" enctype="multipart/form-data" class="catalog-photo-settings">
            <?php wp_nonce_field('sidroc_catalog_photo_settings'); ?>
            <input type="hidden" name="action" value="sidroc_catalog_photo_settings">
            <div class="catalog-settings-column">
                <section class="catalog-settings-card" aria-labelledby="catalog-settings-connection">
                    <div class="catalog-settings-header">
                        <div>
                            <h2 id="catalog-settings-connection"><?= esc_html__('OpenAI connection', 'catalogue-photos') ?></h2>
                            <?php if ($connected) : ?>
                                <?php /* translators: %s: last four characters of the saved API key. */ ?>
                                <p><?= esc_html(sprintf(__('API key ending in %s', 'catalogue-photos'), substr($connection['key'], -4))) ?></p>
                            <?php endif; ?>
                        </div>
                        <span class="catalog-connection-status" data-status="<?= esc_attr($paused ? 'paused' : ($connected ? 'connected' : 'disconnected')) ?>"><?= esc_html($paused ? __('Paused', 'catalogue-photos') : ($connected ? __('Connected', 'catalogue-photos') : __('Disconnected', 'catalogue-photos'))) ?></span>
                    </div>
                    <div class="catalog-settings-fields">
                        <label>
                            <span><?= esc_html__('Account or project label', 'catalogue-photos') ?></span>
                            <input name="account" value="<?= esc_attr($settings['account']) ?>" maxlength="110">
                        </label>
                        <label>
                            <span><?= esc_html__('OpenAI project ID', 'catalogue-photos') ?> <small><?= esc_html__('Optional', 'catalogue-photos') ?></small></span>
                            <input name="project" value="<?= esc_attr($settings['project']) ?>" autocomplete="off" spellcheck="false" placeholder="proj_…">
                        </label>
                        <label class="catalog-settings-wide">
                            <span><?= esc_html($connected ? __('Replacement API key', 'catalogue-photos') : __('API key', 'catalogue-photos')) ?></span>
                            <input type="password" name="key" autocomplete="new-password" spellcheck="false" aria-describedby="catalog-key-help" placeholder="<?= esc_attr($connected ? __('Enter a new key to replace the current one', 'catalogue-photos') : __('Enter an OpenAI project key', 'catalogue-photos')) ?>">
                        </label>
                        <label class="catalog-settings-wide">
                            <span><?= esc_html__('Image model', 'catalogue-photos') ?></span>
                            <select name="model" aria-describedby="catalog-model-help">
                                <?php foreach (OpenAI::models() as $model => $label) : ?>
                                    <option value="<?= esc_attr($model) ?>" <?= selected($model, $settings['model'], false) ?>><?= esc_html($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                    </div>
                    <p id="catalog-key-help" class="catalog-settings-help"><?= esc_html__('Changes are verified before saving. Switching connections requires a fresh request for queued drafts.', 'catalogue-photos') ?></p>
                    <p id="catalog-model-help" class="catalog-settings-help"><?= esc_html__('Model changes apply to new photo requests and batches.', 'catalogue-photos') ?></p>
                    <?php if ($paused) : ?>
                        <div class="catalog-settings-message">
                            <p><?= esc_html__('Check API billing and permissions before resuming generation.', 'catalogue-photos') ?></p>
                            <button type="submit" class="button" name="resume" value="1" formnovalidate><?= esc_html__('Resume generation', 'catalogue-photos') ?></button>
                        </div>
                    <?php endif; ?>
                </section>
                <section class="catalog-settings-card" aria-labelledby="catalog-settings-studio">
                    <div class="catalog-settings-header">
                        <h2 id="catalog-settings-studio"><?= esc_html__('Global studio style', 'catalogue-photos') ?></h2>
                        <a href="<?= esc_url(Admin::url(['tab' => 'rules'])) ?>"><?= esc_html__('View studio rules', 'catalogue-photos') ?></a>
                    </div>
                    <label>
                        <span><?= esc_html__('Studio profile', 'catalogue-photos') ?></span>
                        <select name="studio_profile">
                            <?php foreach (StudioStyle::profiles() as $profile => $label) : ?>
                                <option value="<?= esc_attr($profile) ?>" <?= selected($profile, $settings['studio_profile'], false) ?>><?= esc_html($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="catalog-settings-direction">
                        <span><?= esc_html__('Studio background colour', 'catalogue-photos') ?></span>
                        <input type="color" name="background_color" value="<?= esc_attr($settings['background_color'] === 'transparent' ? StudioStyle::DEFAULT_BACKGROUND : $settings['background_color']) ?>">
                    </label>
                    <label class="catalog-photo-checkbox">
                        <input type="checkbox" name="transparent_background" value="1" <?= checked($settings['background_color'], 'transparent', false) ?>>
                        <?= esc_html__('Use a transparent background', 'catalogue-photos') ?>
                    </label>
                    <label class="catalog-settings-direction">
                        <span><?= esc_html__('Site-wide style instructions', 'catalogue-photos') ?></span>
                        <textarea name="direction" rows="4" maxlength="1200" aria-describedby="catalog-studio-help" placeholder="<?= esc_attr__('e.g. Use soft, even lighting and leave space around the complete product.', 'catalogue-photos') ?>"><?= esc_textarea($settings['direction']) ?></textarea>
                    </label>
                    <p id="catalog-studio-help" class="catalog-settings-help"><?= esc_html__('The global studio rules apply to single and bulk generation. Additional style direction can refine the lighting and finish while preserving product details.', 'catalogue-photos') ?></p>
                    <label class="catalog-settings-direction">
                        <span><?= esc_html__('Studio style guide', 'catalogue-photos') ?></span>
                        <input type="file" name="studio_document" accept=".txt,.md,.docx" aria-describedby="catalog-document-help">
                    </label>
                    <p id="catalog-document-help" class="catalog-settings-help"><?= esc_html__('Upload a UTF-8 .txt or .md file (up to 64 KB), or a Word .docx file (up to 2 MB). Up to 8,000 characters of text are saved in this site’s settings and sent to OpenAI with new studio generation requests.', 'catalogue-photos') ?></p>
                    <?php if ($settings['studio_document_name'] !== '') : ?>
                        <label class="catalog-photo-checkbox">
                            <input type="checkbox" name="remove_studio_document" value="1">
                            <?= esc_html(sprintf(__('Remove saved guide “%s”', 'catalogue-photos'), $settings['studio_document_name'])) ?>
                        </label>
                    <?php endif; ?>
                </section>
            </div>
            <div class="catalog-settings-column">
                <section class="catalog-settings-card" aria-labelledby="catalog-settings-limits">
                    <h2 id="catalog-settings-limits"><?= esc_html__('Generation limits', 'catalogue-photos') ?></h2>
                    <div class="catalog-settings-fields">
                        <?php foreach (['daily' => __('Daily budget', 'catalogue-photos'), 'monthly' => __('Monthly budget', 'catalogue-photos')] as $period => $label) : ?>
                            <label>
                                <span><?= esc_html($label) ?> <small><?= esc_html__('USD', 'catalogue-photos') ?></small></span>
                                <input type="number" name="<?= esc_attr($period) ?>" min="0" max="99999.99" step="0.01" value="<?= esc_attr(Admin::moneyInput($settings[$period])) ?>" required>
                            </label>
                        <?php endforeach; ?>
                        <label>
                            <span><?= esc_html__('Requests per day', 'catalogue-photos') ?></span>
                            <input type="number" name="quota" min="0" max="9999" step="1" value="<?= esc_attr($settings['quota']) ?>" required>
                        </label>
                    </div>
                    <?php /* translators: %s: estimated reservation for one image request. */ ?>
                    <p class="catalog-settings-help"><?= esc_html(sprintf(__('Each new draft reserves %s. Limits apply across all connections. Set a limit to zero to pause paid generation.', 'catalogue-photos'), Admin::dollars(OpenAI::RESERVATION))) ?></p>
                </section>
                <section class="catalog-settings-card" aria-labelledby="catalog-settings-credits">
                    <div class="catalog-settings-header">
                        <h2 id="catalog-settings-credits"><?= esc_html__('OpenAI credit snapshot', 'catalogue-photos') ?></h2>
                        <a href="<?= esc_url(OpenAI::BILLING_URL) ?>"><?= esc_html__('OpenAI Billing', 'catalogue-photos') ?></a>
                    </div>
                    <div class="catalog-settings-fields">
                        <label>
                            <span><?= esc_html__('Balance', 'catalogue-photos') ?> <small><?= esc_html__('USD', 'catalogue-photos') ?></small></span>
                            <input type="number" name="balance" min="0" max="99999.99" step="0.01" value="<?= esc_attr(Admin::moneyInput($settings['balance'])) ?>" placeholder="0.00">
                        </label>
                        <label>
                            <span><?= esc_html__('Next credit expiry', 'catalogue-photos') ?> <small>DD/MM/YYYY</small></span>
                            <input type="text" name="balance_expires" maxlength="10" pattern="[0-9]{2}/[0-9]{2}/[0-9]{4}" value="<?= esc_attr(Admin::dateLabel($settings['balance_expires'])) ?>">
                        </label>
                    </div>
                    <label class="catalog-photo-checkbox"><input type="checkbox" name="refresh_balance" value="1"> <?= esc_html__('Record this as a new balance check', 'catalogue-photos') ?></label>
                    <p class="catalog-settings-help"><?= esc_html__('Copy the balance and expiry from OpenAI Billing to share them with the shop team.', 'catalogue-photos') ?></p>
                </section>
                <section class="catalog-settings-card" aria-labelledby="catalog-settings-automation">
                    <h2 id="catalog-settings-automation"><?= esc_html__('Automatic processing', 'catalogue-photos') ?></h2>
                    <label>
                        <span><?= esc_html__('When product photos are added or changed', 'catalogue-photos') ?></span>
                        <select name="automation" aria-describedby="catalog-automation-help">
                            <?php foreach (['off' => __('Manual batches only', 'catalogue-photos'), 'scan' => __('Scan and recommend', 'catalogue-photos'), 'resize' => __('Scan and queue recommended resizes', 'catalogue-photos')] as $mode => $label) : ?>
                                <option value="<?= esc_attr($mode) ?>" <?= selected($mode, $settings['automation'], false) ?>><?= esc_html($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <p id="catalog-automation-help" class="catalog-settings-help"><?= esc_html__('An hourly check picks up changes missed by upload and sync triggers. Automatic resizes are local and appear as drafts. Paid generation starts from a photo request or a batch you start.', 'catalogue-photos') ?></p>
                </section>
            </div>
            <div class="catalog-settings-wide catalog-settings-save">
                <?php submit_button(__('Save settings', 'catalogue-photos'), 'primary', 'submit', false); ?>
            </div>
        </form>
    <?php endif; ?>
</div>
