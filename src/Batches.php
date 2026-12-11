<?php

namespace CataloguePhotos;

use WP_Error;

final class Batches
{
    private const STEP = 'sidroc_catalog_photo_batch_step';
    private const AUTO = 'sidroc_catalog_photo_auto_scan';
    private const TRIGGER = 'sidroc_catalog_photo_scan_changed';
    private const PRODUCT_STATES = "'publish','private','draft','pending','future'";
    private const CHUNK = 40;
    private const AUTO_RESIZED = '_sidroc_catalog_photo_auto_resize';

    public static function register(): void
    {
        add_action(self::STEP, self::step(...), 10, 2);
        add_action(self::AUTO, self::automatic(...));
        add_action(self::TRIGGER, self::automatic(...));
        add_action('action_scheduler_init', self::schedule(...));
        add_action('action_scheduler_ensure_recurring_actions', self::schedule(...));
        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
            add_action($hook, self::onImageChange(...), 10, 3);
        }
    }

    public static function schedule(): void
    {
        if (did_action('action_scheduler_init') && Jobs::settings()['automation'] !== 'off' && !as_has_scheduled_action(self::AUTO, [], Jobs::GROUP)) {
            as_schedule_recurring_action(time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS, self::AUTO, [], Jobs::GROUP, true);
        }
    }

    public static function onImageChange(int|array $meta, int $post, string $key): void
    {
        if (!in_array($key, ['_thumbnail_id', '_product_image_gallery', '_wp_attached_file', '_wp_attachment_metadata'], true)
            || !did_action('action_scheduler_init')) {
            return;
        }
        $type = get_post_type($post);
        $productPhoto = in_array($type, ['product', 'product_variation'], true) && in_array($key, ['_thumbnail_id', '_product_image_gallery'], true);
        $updatedFile = $type === 'attachment' && in_array($key, ['_wp_attached_file', '_wp_attachment_metadata'], true);
        if ($productPhoto || $updatedFile) {
            self::requestScan();
        }
    }

    public static function requestScan(): void
    {
        if (did_action('action_scheduler_init') && Jobs::settings()['automation'] !== 'off'
            && !as_has_scheduled_action(self::TRIGGER, [], Jobs::GROUP)) {
            as_schedule_single_action(time() + MINUTE_IN_SECONDS, self::TRIGGER, [], Jobs::GROUP, true);
        }
    }

    public static function automatic(): void
    {
        $mode = Jobs::settings()['automation'];
        if ($mode !== 'off') {
            self::start($mode === 'resize' ? 'suggest_resize' : 'scan', [], 'auto');
        }
    }

    public static function modes(): array
    {
        return [
            'recommended' => __('Process recommendations (may use credits)', 'catalogue-photos'),
            'scan' => __('Scan for recommendations', 'catalogue-photos'),
            'cleanup' => __('Process recommended cleanup (may use credits)', 'catalogue-photos'),
            'suggest_resize' => __('Process recommended resizes', 'catalogue-photos'),
            'suggest_generate' => __('Generate low-resolution candidates (paid)', 'catalogue-photos'),
            'generate' => __('Generate studio drafts (paid)', 'catalogue-photos'),
            'cutout' => __('Remove backgrounds (may use credits)', 'catalogue-photos'),
            'local_cutout' => __('Remove white backgrounds locally', 'catalogue-photos'),
            'resize' => __('Resize for catalogue', 'catalogue-photos'),
        ];
    }

    public static function manualModes(bool $catalogue = false): array
    {
        $allowed = $catalogue ? ['recommended', 'scan'] : ['recommended', 'scan', 'generate'];

        return array_intersect_key(self::modes(), array_flip($allowed));
    }

    public static function reviewModes(): array
    {
        return [
            'approve_drafts' => __('Approve drafts', 'catalogue-photos'),
            'restore_originals' => __('Restore originals', 'catalogue-photos'),
            'cancel_requests' => __('Cancel queued requests', 'catalogue-photos'),
        ];
    }

    private static function option(string $slot): string
    {
        return 'sidroc_photo_batch_' . $slot;
    }

    public static function get(string $slot = 'manual'): ?array
    {
        return get_option(self::option($slot)) ?: null;
    }

    private static function active(string $phase): bool
    {
        return in_array($phase, ['scanning', 'working', 'paused'], true);
    }

    private static function requiresOpenAI(string $mode, bool $openAiCutout = false): bool
    {
        return in_array($mode, ['generate', 'suggest_generate'], true) || ($mode === 'cutout' && $openAiCutout);
    }

    private static function lock(string $slot, callable $work): mixed
    {
        global $wpdb;
        $lock = 'sidroc-batch-' . md5(DB_NAME . '/' . $wpdb->prefix . '/' . $slot);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 3)', $lock)) !== 1) {
            return new WP_Error('batch_busy', __('The batch is updating. Try again in a moment.', 'catalogue-photos'));
        }
        try {
            wp_cache_delete(self::option($slot), 'options');

            return $work();
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    public static function start(string $mode, array $products, string $slot = 'manual', string $recommendation = '', bool $excludeLive = false, array $excluded = []): true|WP_Error
    {
        $modes = $slot === 'manual' ? self::manualModes(catalogue: !$products) : self::modes();
        if (!isset($modes[$mode])) {
            return new WP_Error('invalid_batch', __('Choose a catalogue batch action.', 'catalogue-photos'));
        }
        if (!function_exists('as_enqueue_async_action') || !Jobs::install()) {
            return new WP_Error('batch_unavailable', __('The photo batch queue is unavailable.', 'catalogue-photos'));
        }

        return self::lock($slot, static function () use ($mode, $products, $slot, $recommendation, $excludeLive, $excluded) {
            global $wpdb;
            $previous = self::get($slot);
            if ($previous && self::active($previous['phase'])) {
                return new WP_Error('batch_active', __('Finish or stop the current batch before starting another.', 'catalogue-photos'));
            }
            $settings = Jobs::settings();
            $connection = OpenAI::connection($settings);
            // Keep the provider chosen at batch start so an existing batch cannot switch to paid cutouts.
            $openAiCutout = $slot === 'manual' && in_array($mode, ['recommended', 'cleanup', 'cutout'], true)
                && !Cutouts::hasProcessor() && $connection['ref'] !== '';
            $requiresOpenAI = self::requiresOpenAI($mode, $openAiCutout);
            if ($requiresOpenAI && ($connection['ref'] === '' || Jobs::paused($connection['ref']))) {
                return new WP_Error('batch_connection', __('Connect or resume OpenAI before starting a paid batch.', 'catalogue-photos'));
            }
            if ($mode === 'cutout' && !$openAiCutout && !Cutouts::hasProcessor()) {
                return new WP_Error('batch_cutout', __('Connect OpenAI in Settings to remove backgrounds.', 'catalogue-photos'));
            }

            $id = wp_generate_uuid4();
            $target = $products ? count($products) : (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status IN (" . self::PRODUCT_STATES . ')');
            $batch = [
                'id' => $id, 'mode' => $mode, 'phase' => 'scanning', 'products' => $products, 'cursor' => 0,
                'total_products' => $target, 'scanned' => 0, 'items' => [], 'recommendations' => [], 'reason' => '',
                'connection' => ($requiresOpenAI || $mode === 'recommended' || $openAiCutout) ? $connection['ref'] : '',
                'openai_cutout' => $openAiCutout,
                'model' => $settings['model'],
                'missing_processor' => 0, 'filter' => $recommendation,
                'excluded' => Recommendations::exclusions($excluded, $excludeLive),
            ];
            if ($slot === 'manual') {
                $batch['review_products'] = [];
            }
            if (!update_option(self::option($slot), $batch, false)) {
                return new WP_Error('batch_write', __('Could not save the batch.', 'catalogue-photos'));
            }
            if (!as_enqueue_async_action(self::STEP, [$slot, $id], Jobs::GROUP, true)) {
                $batch['phase'] = 'stopped';
                $batch['reason'] = __('Could not schedule the batch.', 'catalogue-photos');
                update_option(self::option($slot), $batch, false);

                return new WP_Error('batch_schedule', $batch['reason']);
            }

            return true;
        });
    }

    public static function scanOnServer(): void
    {
        $batch = self::get();
        if (($batch['phase'] ?? '') !== 'scanning') {
            return;
        }

        $deadline = microtime(true) + 10;
        while (self::step('manual', $batch['id'], scanOnly: true) && microtime(true) < $deadline) {
            // Each chunk saves its progress and releases the batch lock.
        }
    }

    public static function advanceOnServer(): void
    {
        self::scanOnServer();
        $batch = self::get();
        if (($batch['phase'] ?? '') === 'working') {
            $progress = self::summary($batch);
            if ($progress['queued'] + $progress['running'] < 30) {
                self::step('manual', $batch['id'], scheduleNext: false);
            }
        }

        $review = self::get('review');
        if (($review['phase'] ?? '') === 'working') {
            self::step('review', $review['id'], scheduleNext: false);
        }
    }

    public static function step(string $slot, string $id, bool $scanOnly = false, bool $scheduleNext = true): bool
    {
        if (!in_array($slot, ['manual', 'auto', 'review'], true)) {
            return false;
        }
        $phase = self::lock($slot, static function () use ($slot, $id, $scanOnly) {
            $batch = self::get($slot);
            if (!$batch || $batch['id'] !== $id || !in_array($batch['phase'], ['scanning', 'working'], true)
                || ($scanOnly && $batch['phase'] !== 'scanning')) {
                return false;
            }
            if ($slot === 'auto' && Jobs::settings()['automation'] === 'off') {
                $batch['phase'] = 'stopped';
            } elseif ($batch['phase'] === 'scanning') {
                $batch = self::scan($batch, $slot);
            } elseif ($slot === 'review') {
                $batch = self::applyReview($batch);
            } else {
                Jobs::expire();
                $batch = self::submit($batch, $slot);
            }
            update_option(self::option($slot), $batch, false);

            return $batch['phase'];
        });
        if ($scheduleNext && ($phase === 'working' || (!$scanOnly && ($phase === 'scanning' || is_wp_error($phase))))) {
            as_schedule_single_action(time() + 15, self::STEP, [$slot, $id], Jobs::GROUP);
        }

        return $phase === 'scanning';
    }

    public static function startReview(string $mode, array $ids, string $sourceBatch = ''): true|WP_Error
    {
        if (!isset(self::reviewModes()[$mode]) || !Jobs::install()) {
            return new WP_Error('batch_review_invalid', __('Choose a valid bulk photo action.', 'catalogue-photos'));
        }

        $targets = [];
        if ($sourceBatch !== '') {
            $batch = self::get();
            if (!$batch || $batch['id'] !== $sourceBatch || $mode !== 'approve_drafts') {
                return new WP_Error('batch_source_changed', __('The source batch changed. Refresh its results and try again.', 'catalogue-photos'));
            }
            foreach ($batch['items'] as $attachment => $item) {
                if ($item['job']) {
                    $targets[] = [(int) $item['product'], (int) $attachment, (int) $item['job']];
                }
            }
        } else {
            foreach ($ids as $id) {
                if ($job = Jobs::get($id)) {
                    $targets[] = [(int) $job['product_id'], (int) $job['attachment_id'], $id];
                }
            }
        }

        $items = [];
        foreach ($targets as [$product, $attachment, $id]) {
            $job = Jobs::get($id);
            if (!$job || !current_user_can('edit_post', $product) || !current_user_can('edit_post', (int) $job['product_id'])) {
                continue;
            }
            if ($mode === 'approve_drafts' && ($job['status'] !== 'review'
                || ((int) $job['published_id'] > 0 && Media::selection($attachment) === (int) $job['published_id']))) {
                continue;
            }
            if ($mode === 'cancel_requests' && $job['status'] !== 'queued') {
                continue;
            }
            if (isset($items[$attachment]) && $mode === 'approve_drafts') {
                return new WP_Error('duplicate_draft', __('Select a single draft per photo to approve.', 'catalogue-photos'));
            }
            $targetKey = $mode === 'cancel_requests' ? $id : $attachment;
            $items[$targetKey] = ['product' => $product, 'attachment' => $attachment, 'job' => $id, 'done' => false, 'error' => ''];
        }
        if (!$items) {
            return new WP_Error('no_review_targets', __('No selected photos are eligible for this action.', 'catalogue-photos'));
        }

        return self::lock('review', static function () use ($mode, $items) {
            $previous = self::get('review');
            if ($previous && self::active($previous['phase'])) {
                return new WP_Error('batch_review_active', __('Finish the current bulk photo action before starting another.', 'catalogue-photos'));
            }
            $id = wp_generate_uuid4();
            $batch = [
                'id' => $id, 'mode' => $mode, 'phase' => 'working', 'products' => [], 'cursor' => 0, 'total_products' => 0,
                'scanned' => 0, 'recommendations' => [], 'reason' => '', 'items' => $items, 'missing_processor' => 0,
                'actor' => get_current_user_id(), 'review_action' => true,
            ];
            if (!update_option(self::option('review'), $batch, false) || !as_enqueue_async_action(self::STEP, ['review', $id], Jobs::GROUP, true)) {
                $batch['phase'] = 'stopped';
                $batch['reason'] = __('Could not schedule the bulk photo action.', 'catalogue-photos');
                update_option(self::option('review'), $batch, false);

                return new WP_Error('batch_review_schedule', $batch['reason']);
            }

            return true;
        });
    }

    private static function applyReview(array $batch): array
    {
        $actor = (int) $batch['actor'];
        if (!user_can($actor, 'manage_woocommerce') || !user_can($actor, 'upload_files')) {
            $batch['phase'] = 'stopped';
            $batch['reason'] = __('The user who started this batch can no longer manage catalogue photos.', 'catalogue-photos');

            return $batch;
        }

        $before = get_current_user_id();
        wp_set_current_user($actor);
        try {
            $remaining = 3;
            foreach ($batch['items'] as $key => $item) {
                if ($item['done']) {
                    continue;
                }
                $product = (int) $item['product'];
                $attachment = (int) $item['attachment'];
                $job = Jobs::get((int) $item['job']);
                $result = false;
                if ($job && current_user_can('edit_post', $product) && current_user_can('edit_post', (int) $job['product_id'])
                    && isset(Media::originals($product)[$attachment])) {
                    $result = match ($batch['mode']) {
                        'approve_drafts' => Jobs::approve($attachment, (int) $job['id']),
                        'restore_originals' => Jobs::locked(static fn () => Media::select($attachment, $attachment, Cutouts::source($attachment)['fingerprint'])),
                        'cancel_requests' => Jobs::cancel((int) $job['id']),
                    };
                }
                $batch['items'][$key]['done'] = true;
                if ($result !== true) {
                    $batch['items'][$key]['error'] = is_wp_error($result) ? $result->get_error_message() : __('The photo or request changed before this action was applied.', 'catalogue-photos');
                } else {
                    Recommendations::refreshProduct($product);
                }
                if (--$remaining === 0) {
                    break;
                }
            }
        } finally {
            wp_set_current_user($before);
        }
        if (!in_array(false, array_column($batch['items'], 'done'), true)) {
            $batch['phase'] = 'complete';
        }

        return $batch;
    }

    private static function scan(array $batch, string $slot): array
    {
        global $wpdb;
        $products = $batch['products'] ? array_slice($batch['products'], $batch['scanned'], self::CHUNK) : $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_type = 'product' AND post_status IN (" . self::PRODUCT_STATES . ') ORDER BY ID LIMIT %d',
            $batch['cursor'], self::CHUNK
        ));
        update_meta_cache('post', $products);
        $cutouts = !empty($batch['openai_cutout']) || Cutouts::hasProcessor();
        $finishBackground = $cutouts && in_array($batch['mode'], ['recommended', 'cleanup'], true);
        $codes = Recommendations::filterCodes($batch['filter'] ?? '');
        $excluded = Recommendations::excludedCodes($batch['excluded'] ?? [], !empty($batch['exclude_live']));
        foreach ($products as $product) {
            $product = (int) $product;
            $flags = [];
            $trackReview = $slot === 'manual' && isset($batch['review_products']);
            if ($trackReview) {
                $batch['review_products'][$product] = [];
            }
            foreach (Media::originals($product) as $attachment => $role) {
                if ($trackReview) {
                    $batch['review_products'][$product][$attachment] = Cutouts::displayId($attachment);
                }
                if (isset($batch['recommendations'][$attachment])) {
                    $flags[] = $batch['recommendations'][$attachment];
                    continue;
                }
                $suggestion = Recommendations::forPhoto($attachment);
                $flags[] = $suggestion;
                if ($finishBackground && $suggestion === 'draft') {
                    $suggestion = Recommendations::forPhoto($attachment, true);
                }
                $batch['recommendations'][$attachment] = $suggestion;
                if (in_array($suggestion, $excluded, true) || ($codes && !in_array($suggestion, $codes, true))) {
                    continue;
                }
                $recommended = self::recommendedOperation($suggestion, $cutouts);
                $operation = match ($batch['mode']) {
                    'scan' => '',
                    'recommended' => $recommended,
                    'cleanup' => in_array($recommended, ['resize', 'cutout'], true) ? $recommended : '',
                    'suggest_resize' => in_array($suggestion, Recommendations::filterCodes('resize'), true) ? 'resize' : '',
                    'suggest_generate' => $suggestion === 'generate' ? 'generate' : '',
                    default => $suggestion !== 'missing' ? $batch['mode'] : '',
                };
                if ($suggestion === 'resize_cutout' && !$cutouts && in_array($batch['mode'], ['recommended', 'cleanup'], true)) {
                    $batch['missing_processor']++;
                }
                if ($operation === 'cutout' && !$cutouts) {
                    $batch['missing_processor']++;
                } elseif ($operation !== '' && (!in_array($batch['mode'], ['cleanup', 'suggest_resize'], true) || Media::selection($attachment) === null)) {
                    $fingerprint = Cutouts::source($attachment)['fingerprint'];
                    if ($slot === 'manual' || get_post_meta($attachment, self::AUTO_RESIZED, true) !== $fingerprint) {
                        $batch['items'][$attachment] = ['product' => $product, 'operation' => $operation, 'job' => 0, 'error' => '', 'fingerprint' => $fingerprint];
                    }
                }
            }
            Recommendations::index($product, $flags);
            $batch['cursor'] = $product;
        }
        $batch['scanned'] += count($products);
        if (count($products) < self::CHUNK || ($batch['products'] && $batch['scanned'] >= $batch['total_products'])) {
            $batch['phase'] = $batch['items'] ? 'working' : 'complete';
            $batch['total_products'] = $batch['scanned'];
        }

        return $batch;
    }

    private static function recommendedOperation(string $suggestion, bool $cutouts): string
    {
        return match ($suggestion) {
            'resize_cutout' => $cutouts ? 'cutout' : 'resize',
            'resize_scene' => 'resize',
            'resize', 'cutout', 'generate' => $suggestion,
            default => '',
        };
    }

    private static function submit(array $batch, string $slot): array
    {
        $openAiCutout = !empty($batch['openai_cutout']);
        $requiresOpenAI = self::requiresOpenAI($batch['mode'], $openAiCutout);
        if ($requiresOpenAI && $batch['connection'] !== OpenAI::connection(Jobs::settings())['ref']) {
            $batch['phase'] = 'paused';
            $batch['reason'] = __('The OpenAI connection changed. Resume to use the new connection.', 'catalogue-photos');

            return $batch;
        }

        $batch['reason'] = '';
        $remaining = 15;
        $recommended = $batch['mode'] === 'recommended';
        $cutouts = $openAiCutout || ($recommended && Cutouts::hasProcessor());
        $excluded = Recommendations::excludedCodes($batch['excluded'] ?? [], !empty($batch['exclude_live']));
        $blocked = null;
        foreach ($batch['items'] as $attachment => $item) {
            if ($item['job'] || $item['error'] !== '' || isset($item['skipped'])) {
                continue;
            }
            $paid = $item['operation'] === 'generate' || ($openAiCutout && $item['operation'] === 'cutout');
            if ($paid && $blocked !== null) {
                continue;
            }
            if ($recommended || $excluded) {
                $suggestion = Recommendations::forPhoto((int) $attachment, $recommended && $cutouts);
                if (in_array($suggestion, $excluded, true) || ($recommended && self::recommendedOperation($suggestion, $cutouts) !== $item['operation'])) {
                    $batch['items'][$attachment]['skipped'] = true;
                    continue;
                }
            }
            $queued = Cutouts::source((int) $attachment)['fingerprint'] === $item['fingerprint']
                ? Jobs::queue((int) $item['product'], (int) $attachment, $item['operation'], false, $paid ? $batch['connection'] : null,
                    model: $batch['model'] ?? OpenAI::MODEL, openAiCutout: $openAiCutout)
                : new WP_Error('batch_source_changed', __('The photo changed after the scan. Scan it again before processing.', 'catalogue-photos'));
            if (is_wp_error($queued)) {
                if ($paid && in_array($queued->get_error_code(), ['quota', 'budget', 'connection_paused', 'connection_changed', 'worker_unavailable'], true)) {
                    $blocked = $queued;
                    if (!$requiresOpenAI) {
                        continue;
                    }
                    break;
                }
                $batch['items'][$attachment]['error'] = $queued->get_error_message();
            } else {
                $batch['items'][$attachment]['job'] = $queued;
                if ($slot === 'auto') {
                    update_post_meta((int) $attachment, self::AUTO_RESIZED, $item['fingerprint']);
                }
            }
            if (--$remaining === 0) {
                break;
            }
        }
        $summary = self::summary($batch);
        if ($summary['done'] === $summary['total']) {
            $batch['phase'] = 'complete';
        } elseif ($blocked !== null && $remaining > 0) {
            if ($blocked->get_error_code() === 'budget' && ($summary['queued'] || $summary['running'])) {
                $batch['reason'] = __('Waiting for active requests to settle their budget reservations.', 'catalogue-photos');
            } else {
                $batch['phase'] = 'paused';
                $batch['reason'] = $blocked->get_error_message();
            }
        }

        return $batch;
    }

    public static function change(string $operation, string $slot = 'manual'): true|WP_Error
    {
        return self::lock($slot, static function () use ($operation, $slot) {
            $batch = self::get($slot);
            if (!$batch || !self::active($batch['phase'])) {
                return new WP_Error('batch_missing', __('There is no active batch.', 'catalogue-photos'));
            }
            if ($operation === 'stop') {
                $batch['phase'] = 'stopped';
                $batch['reason'] = __('No further photos will be queued. Requests already queued can still finish.', 'catalogue-photos');
            } elseif ($operation === 'resume' && $batch['phase'] === 'paused') {
                $connection = OpenAI::connection(Jobs::settings());
                $openAiCutout = !empty($batch['openai_cutout']);
                $mayGenerate = self::requiresOpenAI($batch['mode'], $openAiCutout) || $batch['mode'] === 'recommended' || $openAiCutout;
                if ($mayGenerate && ($connection['ref'] === '' || Jobs::paused($connection['ref']))) {
                    return new WP_Error('batch_connection', __('Connect or resume OpenAI first.', 'catalogue-photos'));
                }
                if ($mayGenerate) {
                    $batch['connection'] = $connection['ref'];
                }
                $batch['phase'] = 'working';
                $batch['reason'] = '';
            } else {
                return new WP_Error('batch_action', __('This batch action is unavailable.', 'catalogue-photos'));
            }
            update_option(self::option($slot), $batch, false);
            if ($operation === 'resume') {
                as_enqueue_async_action(self::STEP, [$slot, $batch['id']], Jobs::GROUP, true);
            }

            return true;
        });
    }

    public static function summary(array $batch): array
    {
        $counts = ['queued' => 0, 'running' => 0, 'review' => 0, 'changed' => 0, 'failed' => 0, 'waiting' => 0, 'skipped' => 0];
        $reviewAction = !empty($batch['review_action']);
        $jobs = $reviewAction ? [] : Jobs::statuses(array_column($batch['items'], 'job'));
        foreach ($batch['items'] as $attachment => $item) {
            if (!empty($item['skipped'])) {
                $counts['skipped']++;
                continue;
            }
            $state = $item['error'] !== '' ? 'failed' : ($reviewAction ? ($item['done'] ? 'review' : 'waiting')
                : ($item['job'] ? ($jobs[$item['job']]->status ?? 'failed') : 'waiting'));
            $published = (int) ($jobs[$item['job']]->published_id ?? 0);
            if ($state === 'review' && $published && Media::selection((int) $attachment) === $published) {
                $state = 'changed';
            }
            $counts[$state === 'canceled' ? 'failed' : $state]++;
        }

        return $counts + [
            'id' => $batch['id'], 'phase' => $batch['phase'], 'mode' => (self::modes() + self::reviewModes())[$batch['mode']],
            'review_action' => $reviewAction,
            'total' => count($batch['items']), 'done' => $counts['review'] + $counts['changed'] + $counts['failed'] + $counts['skipped'],
            'scanned' => $batch['scanned'], 'products' => $batch['total_products'],
            'photos' => count($batch['recommendations']),
            'missing_processor' => $batch['missing_processor'], 'reason' => $batch['reason'],
        ];
    }
}
