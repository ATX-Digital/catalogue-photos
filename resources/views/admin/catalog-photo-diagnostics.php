<?php

use CataloguePhotos\Admin;
use CataloguePhotos\Diagnostics;
use CataloguePhotos\GenerationWorker;
use CataloguePhotos\Jobs;
use CataloguePhotos\OpenAI;

defined('ABSPATH') || exit;

$diagnosticJob = absint($value('job_id'));
$statuses = Diagnostics::statuses();
$stages = Diagnostics::stages() + ['unrecorded' => __('No worker steps recorded', 'catalogue-photos')];
$filterStatus = sanitize_key($value('job_status'));
$filterStatus = isset($statuses[$filterStatus]) ? $filterStatus : '';
$filterStage = sanitize_key($value('stage'));
$filterStage = isset($stages[$filterStage]) ? $filterStage : '';
$results = Diagnostics::find($diagnosticJob, $filterStatus, $filterStage, $currentPage);
$query = ['tab' => 'diagnostics'] + array_filter(['job_id' => $diagnosticJob, 'job_status' => $filterStatus, 'stage' => $filterStage]);
$models = OpenAI::models();
?>
<section class="catalog-diagnostics" aria-labelledby="catalog-diagnostics-title">
    <div class="catalog-settings-card">
        <header class="catalog-settings-header">
            <div>
                <h2 id="catalog-diagnostics-title"><?= esc_html__('Generation diagnostics', 'catalogue-photos') ?></h2>
                <p><?= esc_html__('Follow OpenAI photo requests from the API call through to the saved draft.', 'catalogue-photos') ?></p>
            </div>
            <a class="button" href="<?= esc_url(Admin::url($query + ['pg' => $results['page']])) ?>"><?= esc_html__('Refresh diagnostics', 'catalogue-photos') ?></a>
        </header>
        <?php if (GenerationWorker::enabled()) : ?>
            <p class="catalog-diagnostics-worker">
                <?php $available = GenerationWorker::available(); ?>
                <span class="catalog-connection-status" data-status="<?= $available ? 'connected' : 'paused' ?>">
                    <?= esc_html($available ? __('Server worker active', 'catalogue-photos') : __('Server worker overdue', 'catalogue-photos')) ?>
                </span>
                <?php if ($checkedIn = GenerationWorker::lastCheckIn()) : ?>
                    <?php /* translators: %s: date and time of the latest scheduled generation worker check. */ ?>
                    <?= esc_html(sprintf(__('Last check-in %s', 'catalogue-photos'), wp_date('d/m/Y H:i:s', $checkedIn))) ?>
                <?php endif; ?>
            </p>
        <?php endif; ?>
        <form class="catalog-diagnostics-filters" method="get" action="<?= esc_url(admin_url('admin.php')) ?>">
            <input type="hidden" name="page" value="sidroc-catalog-photos">
            <input type="hidden" name="tab" value="diagnostics">
            <label>
                <span><?= esc_html__('Request ID', 'catalogue-photos') ?></span>
                <input type="text" inputmode="numeric" pattern="[0-9]+" maxlength="19" name="job_id" value="<?= esc_attr($diagnosticJob ?: '') ?>">
            </label>
            <label>
                <span><?= esc_html__('Status', 'catalogue-photos') ?></span>
                <select name="job_status">
                    <option value=""><?= esc_html__('All statuses', 'catalogue-photos') ?></option>
                    <?php foreach ($statuses as $key => $label) : ?>
                        <option value="<?= esc_attr($key) ?>" <?= selected($filterStatus, $key, false) ?>><?= esc_html($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>
                <span><?= esc_html__('Last recorded step', 'catalogue-photos') ?></span>
                <select name="stage">
                    <option value=""><?= esc_html__('All steps', 'catalogue-photos') ?></option>
                    <?php foreach ($stages as $key => $label) : ?>
                        <option value="<?= esc_attr($key) ?>" <?= selected($filterStage, $key, false) ?>><?= esc_html($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <div class="catalog-diagnostics-filter-actions">
                <button class="button button-primary"><?= esc_html__('Apply filters', 'catalogue-photos') ?></button>
                <?php if (count($query) > 1) : ?>
                    <a href="<?= esc_url(Admin::url(['tab' => 'diagnostics'])) ?>"><?= esc_html__('Clear filters', 'catalogue-photos') ?></a>
                <?php endif; ?>
            </div>
        </form>
    </div>
    <p class="catalog-diagnostics-count" role="status">
        <?php /* translators: %s: number of generation requests matching the filters. */ ?>
        <?= esc_html(sprintf(_n('%s matching request', '%s matching requests', $results['total'], 'catalogue-photos'), number_format_i18n($results['total']))) ?>
    </p>
    <?php foreach ($results['rows'] as $entry) :
        $id = (int) $entry['id'];
        $product = (int) $entry['product_id'];
        $events = Diagnostics::events($entry['generation_events']);
        $model = $entry['model'] ?: OpenAI::MODEL;
        $status = $entry['status'];
        $last = $stages[$entry['generation_stage']] ?? $stages['unrecorded'];
        $created = (int) $entry['created'];
        $started = (int) $entry['started'];
        $finished = (int) $entry['finished'];
        $canOpen = current_user_can('edit_post', $product);
    ?>
        <article class="catalog-settings-card catalog-diagnostics-job" aria-labelledby="catalog-diagnostics-job-<?= esc_attr($id) ?>">
            <header class="catalog-settings-header">
                <div>
                    <h3 id="catalog-diagnostics-job-<?= esc_attr($id) ?>">
                        <?php /* translators: %s: generation request ID. */ ?>
                        <?= esc_html(sprintf(__('Request #%s', 'catalogue-photos'), $id)) ?>
                        <span aria-hidden="true">·</span>
                        <?php if ($canOpen) : ?>
                            <a href="<?= esc_url(Admin::url(['product' => $product, 'photo' => $entry['attachment_id'], 'job' => $id])) ?>"><?= esc_html(get_the_title($product) ?: __('Product photo', 'catalogue-photos')) ?></a>
                        <?php else : ?>
                            <?= esc_html__('Product photo', 'catalogue-photos') ?>
                        <?php endif; ?>
                    </h3>
                    <p><?= esc_html(Jobs::operations()[$entry['operation']]) ?> · <?= esc_html($models[$model] ?? $model) ?> · <time datetime="<?= esc_attr(wp_date('c', $created)) ?>"><?= esc_html(wp_date('d/m/Y H:i:s', $created)) ?></time>
                        <?php if ($entry['worker'] === 'cli') : ?> · <?= esc_html__('Server worker', 'catalogue-photos') ?><?php endif; ?>
                    </p>
                </div>
                <span class="catalog-connection-status catalog-diagnostics-status" data-status="<?= esc_attr($status) ?>"><?= esc_html($statuses[$status] ?? $status) ?></span>
            </header>
            <p class="catalog-diagnostics-last"><span><?= esc_html__('Last recorded step', 'catalogue-photos') ?></span><strong><?= esc_html($last) ?></strong></p>
            <?php if ($entry['error']) : ?>
                <p class="catalog-diagnostics-error"><?= esc_html($entry['error']) ?></p>
            <?php endif; ?>
            <?php if ($events) : ?>
                <details class="catalog-diagnostics-timeline" <?= $diagnosticJob === $id ? 'open' : '' ?>>
                    <summary><?= esc_html__('Request timeline', 'catalogue-photos') ?></summary>
                    <ol>
                        <?php foreach ($events as $event) : ?>
                            <li>
                                <time datetime="<?= esc_attr(wp_date('c', (int) $event['time'])) ?>"><?= esc_html(wp_date('H:i:s', (int) $event['time'])) ?></time>
                                <div>
                                    <strong><?= esc_html($stages[$event['stage']] ?? $event['stage']) ?></strong>
                                    <?php if ($event['data']) : ?>
                                        <dl>
                                            <?php foreach (Diagnostics::details($event['data']) as $key => $label) : ?>
                                                <div><dt><?= esc_html($label) ?></dt><dd><code><?= esc_html((string) $event['data'][$key]) ?></code></dd></div>
                                            <?php endforeach; ?>
                                        </dl>
                                    <?php endif; ?>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                    <?php if ($started > 0 && $finished >= $started) : ?>
                        <p class="catalog-diagnostics-duration">
                            <?php /* translators: %s: seconds between the worker starting and the job being recorded as finished. */ ?>
                            <?= esc_html(sprintf(__('Recorded job duration: %s seconds', 'catalogue-photos'), number_format_i18n($finished - $started))) ?>
                        </p>
                    <?php endif; ?>
                </details>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    <?php if (!$results['rows']) : ?>
        <div class="catalog-settings-card">
            <p><?= esc_html(count($query) > 1 ? __('No generation requests match these filters.', 'catalogue-photos') : __('Studio draft requests will appear here when you generate an image.', 'catalogue-photos')) ?></p>
        </div>
    <?php endif; ?>
    <?php if ($results['pages'] > 1) : ?>
        <nav class="catalog-photo-pagination catalog-photo-pagination--numbered" aria-label="<?= esc_attr__('Diagnostics pages', 'catalogue-photos') ?>">
            <span class="catalog-photo-page-position">
                <?php /* translators: %1$s: current page; %2$s: total pages. */ ?>
                <?= esc_html(sprintf(__('Page %1$s of %2$s', 'catalogue-photos'), number_format_i18n($results['page']), number_format_i18n($results['pages']))) ?>
            </span>
            <div class="catalog-photo-page-links"><?= wp_kses_post(paginate_links([
                'base' => Admin::url($query + ['pg' => '%#%']), 'format' => '',
                'current' => $results['page'], 'total' => $results['pages'],
                'prev_text' => __('Previous', 'catalogue-photos'), 'next_text' => __('Next', 'catalogue-photos'),
            ])) ?></div>
        </nav>
    <?php endif; ?>
</section>
