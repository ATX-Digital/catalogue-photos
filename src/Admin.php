<?php

namespace CataloguePhotos;

use WP_Error;
use WP_Query;

final class Admin
{
    private const PAGE = 'sidroc-catalog-photos';
    private const PHOTO = 'sidroc_catalog_photo';
    private const PREFERENCES = 'sidroc_catalog_photo_settings';
    private const PREVIEW = 'sidroc_catalog_photo_preview';
    private const BATCH = 'sidroc_catalog_photo_batch';

    public static function register(): void
    {
        Batches::register();
        add_action(Jobs::ACTION, Jobs::run(...));
        foreach (['action_scheduler_failed_action', 'action_scheduler_failed_execution', 'action_scheduler_unexpected_shutdown'] as $hook) {
            add_action($hook, Jobs::schedulerFailed(...));
        }
        add_action('admin_menu', self::menu(...));
        add_action('admin_enqueue_scripts', self::styles(...));
        add_action('admin_post_' . self::PHOTO, self::photo(...));
        add_action('admin_post_' . self::PREFERENCES, self::preferences(...));
        add_action('admin_post_' . self::PREVIEW, self::preview(...));
        add_action('admin_post_' . self::BATCH, self::batch(...));
        add_action('wp_ajax_sidroc_catalog_photo_progress', self::batchProgress(...));
    }

    public static function menu(): void
    {
        add_submenu_page('woocommerce', __('Catalogue photos', 'catalogue-photos'), __('Catalogue photos', 'catalogue-photos'),
            'manage_woocommerce', self::PAGE, self::render(...));
    }

    public static function styles(string $page): void
    {
        if ($page === 'woocommerce_page_' . self::PAGE) {
            self::enqueueStylesheet();
            $script = 'resources/js/admin-catalog-photos.js';
            wp_enqueue_script(self::PAGE, plugins_url($script, dirname(__DIR__) . '/catalogue-photos.php'), ['wp-i18n'], (string) filemtime(dirname(__DIR__) . '/' . $script), true);
            wp_set_script_translations(self::PAGE, 'catalogue-photos');
            wp_localize_script(self::PAGE, 'sidrocPhotoProgress', ['url' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce(self::BATCH)]);
        }
    }

    public static function enqueueStylesheet(): void
    {
        $file = 'resources/css/admin-catalog-photos.css';
        wp_enqueue_style(self::PAGE, plugins_url($file, dirname(__DIR__) . '/catalogue-photos.php'), [], (string) filemtime(dirname(__DIR__) . '/' . $file));
        $background = Jobs::settings()['background_color'];
        wp_add_inline_style(self::PAGE, ":root { --catalogue-photos-background: {$background}; }");
    }

    public static function url(array $args = []): string
    {
        return add_query_arg(['page' => self::PAGE] + $args, admin_url('admin.php'));
    }

    public static function actionUrl(): string
    {
        return admin_url('admin-post.php');
    }

    public static function previewUrl(int $id, bool $thumbnail = false): string
    {
        $args = ['action' => self::PREVIEW, 'job' => $id] + ($thumbnail ? ['thumbnail' => 1] : []);

        return wp_nonce_url(add_query_arg($args, self::actionUrl()), self::PREVIEW . $id);
    }

    private static function value(array $request, string $field): string
    {
        return isset($request[$field]) && is_string($request[$field]) ? wp_unslash($request[$field]) : '';
    }

    private static function authorize(string $capability): void
    {
        if (!current_user_can($capability)) {
            wp_die(esc_html__('You do not have permission to access this page.', 'catalogue-photos'), '', ['response' => 403]);
        }
    }

    public static function render(): void
    {
        self::authorize('manage_woocommerce');
        if (!Jobs::install()) {
            echo '<div class="notice notice-error"><p>' . esc_html__('Could not set up the catalogue photo queue.', 'catalogue-photos') . '</p></div>';

            return;
        }

        Jobs::expire();
        $tab = sanitize_key(self::value($_GET, 'tab')) ?: 'photos';
        $tabs = [
            'photos' => __('Photos', 'catalogue-photos'), 'batches' => __('Batches', 'catalogue-photos'), 'jobs' => __('Jobs', 'catalogue-photos'),
            'usage' => __('Usage', 'catalogue-photos'), 'rules' => __('Rules', 'catalogue-photos'),
        ];
        if (current_user_can('manage_options')) {
            $tabs['diagnostics'] = __('Diagnostics', 'catalogue-photos');
            $tabs['settings'] = __('Settings', 'catalogue-photos');
        }
        if (!isset($tabs[$tab])) {
            $tab = 'photos';
        }

        $settings = Jobs::settings();
        $connection = OpenAI::connection($settings);
        $noticeKey = 'sidroc_photo_notice_' . get_current_user_id();
        $notice = get_transient($noticeKey);
        if ($notice) {
            delete_transient($noticeKey);
        }
        $currentPage = max(1, absint(self::value($_GET, 'pg')));

        require dirname(__DIR__) . '/' . 'resources/views/admin/catalog-photos.php';
    }

    public static function products(string $search, int $page, string $recommendation = '', bool $all = false, bool $excludeLive = false, array $excluded = []): WP_Query
    {
        $args = [
            'post_type' => 'product', 'post_status' => ['publish', 'draft', 'pending', 'private', 'future'],
            'posts_per_page' => $all ? -1 : 20, 'paged' => $page, 'orderby' => ['modified' => 'DESC', 'ID' => 'DESC'],
            'fields' => 'ids', 'perm' => 'editable', 'no_found_rows' => $all,
        ];
        if ($search !== '') {
            $results = \WC_Data_Store::load('product')->search_products($search, '', true, true);
            $ids = [];
            foreach ($results as $result) {
                $id = (int) $result;
                $ids[] = wp_get_post_parent_id($id) ?: $id;
            }
            $args['post__in'] = array_unique($ids ?: [0]);
        }
        $codes = Recommendations::filterCodes($recommendation);
        $excluded = Recommendations::excludedCodes($excluded, $excludeLive);
        $allowed = array_diff($codes ?: array_keys(Recommendations::labels()), $excluded);
        if (!$allowed) {
            $args['post__in'] = [0];
        } elseif ($codes || $excluded) {
            $args['meta_query'] = [[
                'key' => Recommendations::PRODUCT_INDEX,
                'value' => '(^|[|])(' . implode('|', $allowed) . ')([|]|$)',
                'compare' => 'REGEXP',
            ]];
            if (!$codes && !in_array('missing', $excluded, true)) {
                $args['meta_query']['relation'] = 'OR';
                $args['meta_query'][] = ['key' => Recommendations::PRODUCT_INDEX, 'compare' => 'NOT EXISTS'];
            }
        }

        return new WP_Query($args);
    }

    public static function matchingProducts(string $search, string $recommendation, bool $excludeLive = false, array $excluded = []): array
    {
        $ids = self::products($search, 1, $recommendation, true, $excludeLive, $excluded)->posts;
        _prime_post_caches($ids, false, false);

        return self::editableProducts($ids);
    }

    private static function editableProducts(array $ids): array
    {
        return array_values(array_filter($ids, static fn (int $id): bool => get_post_type($id) === 'product' && current_user_can('edit_post', $id)));
    }

    public static function status(array $job, string $digest = ''): string
    {
        if ($digest !== '' && $job['source_hash'] !== $digest) {
            return __('Previous source', 'catalogue-photos');
        }

        return match ($job['status']) {
            'queued' => __('Queued', 'catalogue-photos'),
            'running' => __('Processing', 'catalogue-photos'),
            'review' => $job['published_id'] ? __('Approved previously', 'catalogue-photos') : __('Needs review', 'catalogue-photos'),
            'failed' => __('Failed', 'catalogue-photos'),
            'canceled' => __('Cancelled', 'catalogue-photos'),
            default => '',
        };
    }

    public static function dollars(int $micros): string
    {
        return '$' . number_format_i18n($micros / 1_000_000, 2);
    }

    public static function moneyInput(?int $micros): string
    {
        return $micros === null ? '' : number_format($micros / 1_000_000, 2, '.', '');
    }

    public static function dateLabel(int|string $date): string
    {
        if (is_int($date)) {
            return wp_date('d/m/Y ' . get_option('time_format'), $date);
        }
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})( \d{2}:\d{2})?$/D', $date, $parts)) {
            return '';
        }

        return "{$parts[3]}/{$parts[2]}/{$parts[1]}" . ($parts[4] ?? '');
    }

    private static function parseDollars(string $value): ?int
    {
        if (!preg_match('/^([0-9]{1,5})(?:\.([0-9]{1,2}))?$/D', $value, $matches)) {
            return null;
        }

        return (int) $matches[1] * 1_000_000 + (int) str_pad($matches[2] ?? '', 2, '0') * 10_000;
    }

    private static function redirect(array $args, WP_Error|string $result): never
    {
        set_transient('sidroc_photo_notice_' . get_current_user_id(), [
            'error' => is_wp_error($result),
            'message' => is_wp_error($result) ? $result->get_error_message() : $result,
        ], MINUTE_IN_SECONDS);
        wp_safe_redirect(self::url($args), 303);
        exit;
    }

    public static function photo(): void
    {
        self::authorize('manage_woocommerce');
        self::authorize('upload_files');
        check_admin_referer(self::PHOTO);
        $product = absint(self::value($_POST, 'product'));
        $attachment = absint(self::value($_POST, 'photo'));
        $id = absint(self::value($_POST, 'job'));
        $operation = sanitize_key(self::value($_POST, 'operation'));
        $page = ['product' => $product, 'photo' => $attachment];
        $group = sanitize_key(self::value($_POST, 'group'));
        if (isset(Recommendations::labels()[$group])) {
            $page['group'] = $group;
        }
        $batch = sanitize_text_field(self::value($_POST, 'batch'));
        if ($batch !== '' && (Batches::get()['id'] ?? '') === $batch) {
            $page['batch'] = $batch;
        }
        if (!current_user_can('edit_post', $product) || !isset(Media::originals($product)[$attachment]) || !Jobs::install()) {
            self::redirect($page, new WP_Error('unavailable', __('This catalogue photo is unavailable.', 'catalogue-photos')));
        }

        if (in_array($operation, ['generate', 'regenerate', 'generate_custom'], true)) {
            $custom = $operation === 'generate_custom' ? mb_substr(sanitize_textarea_field(self::value($_POST, 'custom_prompt')), 0, 1200) : '';
            if ($operation === 'generate_custom' && $custom === '') {
                self::redirect($page, new WP_Error('empty_photo_prompt', __('Enter instructions for this photo first.', 'catalogue-photos')));
            }
            $queued = Jobs::queue($product, $attachment, 'generate', $operation === 'regenerate', custom: $custom);
            if (is_wp_error($queued)) {
                self::redirect($page, $queued);
            }

            self::redirect($page + ['job' => $queued], __('Photo request ready in the jobs list.', 'catalogue-photos'));
        }

        $result = match ($operation) {
            'approve' => Jobs::approve($attachment, $id),
            'keep' => Jobs::locked(static fn () => Media::select($attachment, $attachment, Cutouts::source($attachment)['fingerprint'])),
            'cancel' => self::cancel($id, $product, $attachment),
            default => false,
        };
        if ($result !== true) {
            self::redirect($page, is_wp_error($result) ? $result : new WP_Error('photo_action', __('Could not apply this photo action.', 'catalogue-photos')));
        }

        Recommendations::refreshProduct($product);

        self::redirect($page + ['job' => $id], match ($operation) {
            'approve' => __('Draft approved for the storefront.', 'catalogue-photos'),
            'keep' => __('The storefront now uses the original photo.', 'catalogue-photos'),
            'cancel' => __('Photo request cancelled.', 'catalogue-photos'),
        });
    }

    private static function cancel(int $id, int $product, int $attachment): bool
    {
        $job = Jobs::get($id);

        return $job && (int) $job['product_id'] === $product && (int) $job['attachment_id'] === $attachment && Jobs::cancel($id);
    }

    public static function preview(): void
    {
        self::authorize('manage_woocommerce');
        $id = absint(self::value($_GET, 'job'));
        check_admin_referer(self::PREVIEW . $id);
        $job = Jobs::get($id);
        if (!$job || !current_user_can('edit_post', (int) $job['product_id'])) {
            wp_die(esc_html__('This draft is unavailable.', 'catalogue-photos'), '', ['response' => 404]);
        }
        $bytes = Jobs::draft($id);
        $type = Media::type($bytes);
        if ($type === '') {
            wp_die(esc_html__('This draft is unavailable.', 'catalogue-photos'), '', ['response' => 404]);
        }
        if (self::value($_GET, 'thumbnail') === '1' && ($thumbnail = Media::thumbnail($bytes))) {
            $bytes = $thumbnail;
            $type = 'image/png';
        }

        nocache_headers();
        header('Content-Type: ' . $type);
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . strlen($bytes));
        echo $bytes;
        exit;
    }

    public static function batch(): void
    {
        self::authorize('manage_woocommerce');
        self::authorize('upload_files');
        check_admin_referer(self::BATCH);
        $mode = sanitize_key(self::value($_POST, 'mode'));
        if (in_array($mode, ['resume', 'stop'], true)) {
            $slot = self::value($_POST, 'slot') === 'review' ? 'review' : 'manual';
            $result = Batches::change($mode, $slot);
        } elseif (isset(Batches::reviewModes()[$mode])) {
            $input = isset($_POST['jobs']) && is_array($_POST['jobs']) ? $_POST['jobs'] : [];
            $ids = array_unique(array_filter(array_map('absint', array_filter(array_slice($input, 0, 100), 'is_string'))));
            $sourceBatch = sanitize_text_field(self::value($_POST, 'source_batch'));
            if (self::value($_POST, 'scope') === 'all_ready') {
                self::authorize('edit_others_products');
                $mode = 'approve_drafts';
                $ids = Jobs::latestReadyJobs();
                $sourceBatch = '';
            }
            $result = Batches::startReview($mode, $ids, $sourceBatch);
        } elseif (self::value($_POST, 'scope') === 'catalogue') {
            self::authorize('edit_others_products');
            $result = Batches::start($mode, []);
        } else {
            $recommendation = sanitize_key(self::value($_POST, 'rec'));
            $excluded = Recommendations::exclusions((array) ($_POST['exclude'] ?? []), self::value($_POST, 'exclude_live') === '1');
            if ($recommendation !== '' && !Recommendations::filterCodes($recommendation)) {
                self::redirect([], new WP_Error('invalid_filter', __('Choose a valid recommendation filter.', 'catalogue-photos')));
            }
            if (self::value($_POST, 'scope') === 'matching') {
                $search = sanitize_text_field(self::value($_POST, 'q'));
                $products = self::matchingProducts($search, $recommendation, excluded: $excluded);
            } else {
                $input = isset($_POST['products']) && is_array($_POST['products']) ? $_POST['products'] : [];
                $ids = array_unique(array_filter(array_map('absint', array_filter(array_slice($input, 0, 100), 'is_scalar'))));
                $products = self::editableProducts($ids);
            }
            $result = $products ? Batches::start($mode, $products, recommendation: $recommendation, excluded: $excluded)
                : new WP_Error('select_products', __('Select one or more products first.', 'catalogue-photos'));
        }

        self::redirect(['tab' => 'batches'], $result === true ? __('Batch updated.', 'catalogue-photos') : $result);
    }

    public static function batchProgress(): void
    {
        self::authorize('manage_woocommerce');
        check_ajax_referer(self::BATCH);
        $data = [];
        $id = absint(self::value($_GET, 'job'));
        if (!$id || self::value($_GET, 'batches') === '1') {
            foreach (['manual', 'auto', 'review'] as $slot) {
                $batch = Batches::get($slot);
                $data[$slot] = $batch ? self::batchView($batch) : null;
                if ($slot === 'manual' && $batch && ($page = absint(self::value($_GET, 'batch_page')))) {
                    $data['batch_rows'] = BatchReview::render($batch, $page, self::value($_GET, 'batch_status') === 'failed');
                }
            }
        }
        if ($id) {
            $job = Jobs::get($id);
            if ($job && current_user_can('edit_post', (int) $job['product_id'])) {
                $job = Jobs::reconcile($job);
                if ($job['status'] === 'running' && (int) $job['started'] < time() - 15 * MINUTE_IN_SECONDS) {
                    Jobs::expire();
                    $job = Jobs::get($id) ?? $job;
                }
                $data['job'] = self::jobView($job);
                if (!Jobs::inProgress($job)) {
                    $product = absint(self::value($_GET, 'product'));
                    $attachment = absint(self::value($_GET, 'photo'));
                    if ($product && $attachment && current_user_can('edit_post', $product) && isset(Media::originals($product)[$attachment])) {
                        $suggestion = Recommendations::forPhoto($attachment);
                        $data['job']['recommendation'] = [
                            'code' => $suggestion,
                            'label' => Recommendations::labels()[$suggestion],
                            'description' => Recommendations::explanation($suggestion),
                        ];
                        $source = Media::source($attachment, 'resize');
                        $digest = is_array($source) ? $source['digest'] : '';
                        $next = self::activePhotoJob(Jobs::history($attachment, $digest), $attachment, $digest);
                        if ($next) {
                            $args = ['product' => $product, 'photo' => $attachment, 'job' => (int) $next['id']];
                            $batch = sanitize_text_field(self::value($_GET, 'batch'));
                            if ($batch !== '' && (Batches::get()['id'] ?? '') === $batch) {
                                $args['batch'] = $batch;
                            }
                            $data['job']['follow'] = self::url($args);
                        }
                        if ($job['status'] === 'review' && $digest !== '' && $digest === $job['source_hash']) {
                            $data['job']['draft'] = [
                                'image' => html_entity_decode(self::previewUrl($id), ENT_QUOTES | ENT_HTML5),
                                'product' => ProductPreview::url($product, $attachment, $id),
                                'title' => self::draftTitle($job['operation']), 'generated' => $job['operation'] === 'generate',
                                'check_details' => Jobs::usesOpenAI($job) || $job['operation'] === 'local_cutout',
                            ];
                        } elseif ($job['status'] === 'review') {
                            $data['job']['message'] = __('The original photo changed before the draft could be reviewed.', 'catalogue-photos');
                        }
                    }
                }
            }
        }
        wp_send_json_success($data);
    }

    public static function jobView(array $job): array
    {
        $status = $job['status'];
        $step = match ($status) {
            'queued' => 1, 'running' => 2, 'review' => 3, default => 0,
        };
        $label = match ($status) {
            'queued' => $job['worker'] === 'cli' ? __('Waiting for the scheduled server worker.', 'catalogue-photos') : __('Waiting for the WooCommerce queue to pick up the request.', 'catalogue-photos'),
            'running' => Jobs::usesOpenAI($job) ? __('Waiting for the draft from OpenAI.', 'catalogue-photos') : __('Processing the source photo.', 'catalogue-photos'),
            'review' => __('The draft is ready to compare with the original.', 'catalogue-photos'),
            default => $job['error'] ?: __('This request has ended.', 'catalogue-photos'),
        };

        return [
            'status' => $status, 'active' => Jobs::inProgress($job), 'step' => $step,
            'label' => self::status($job), 'message' => $label,
        ];
    }

    public static function activePhotoJob(array $history, int $attachment, string $digest): ?array
    {
        foreach ($history as $job) {
            if (Jobs::inProgress($job) && $digest !== '' && $job['source_hash'] === $digest
                && (int) $job['attachment_id'] === $attachment && current_user_can('edit_post', (int) $job['product_id'])) {
                return $job;
            }
        }

        return null;
    }

    public static function draftTitle(string $operation): string
    {
        return match ($operation) {
            'generate' => __('Studio draft', 'catalogue-photos'),
            'cutout' => __('Background removal draft', 'catalogue-photos'),
            'local_cutout' => __('Local background removal draft', 'catalogue-photos'),
            default => __('Resized draft', 'catalogue-photos'),
        };
    }

    public static function batchView(array $batch): array
    {
        $view = Batches::summary($batch);
        $scanning = $view['phase'] === 'scanning';
        if ($scanning) {
            $view['reason'] = __('Checking the selected products. Photo jobs are queued once the scan finishes.', 'catalogue-photos');
        }
        $phase = match ($view['phase']) {
            'scanning' => __('Scanning', 'catalogue-photos'), 'working' => __('Processing', 'catalogue-photos'), 'paused' => __('Paused', 'catalogue-photos'),
            'stopped' => __('Stopped', 'catalogue-photos'), default => __('Complete', 'catalogue-photos'),
        };
        $value = $scanning || !$view['total'] ? $view['scanned'] : $view['done'];
        $total = $scanning || !$view['total'] ? $view['products'] : $view['total'];
        /* translators: %1$d: scanned products, %2$d: total products, %3$d: individual photos. */
        $scanLabel = __('%1$d of %2$d products scanned · %3$d photos checked', 'catalogue-photos');
        /* translators: %1$d: completed photo jobs, %2$d: total photo jobs, %3$d: ready, %4$d: failed. */
        $workLabel = __('%1$d of %2$d photo jobs finished · %3$d ready · %4$d failed', 'catalogue-photos');
        /* translators: %1$d: completed photos, %2$d: total photos, %3$d: successful changes, %4$d: failed changes. */
        $reviewLabel = __('%1$d of %2$d photos finished · %3$d applied · %4$d failed', 'catalogue-photos');
        $progress = $scanning || !$view['total'] ? sprintf($scanLabel, $value, $total, $view['photos'])
            : ($view['review_action'] ? sprintf($reviewLabel, $value, $total, $view['review'], $view['failed'])
                : sprintf($workLabel, $value, $total, $view['review'], $view['failed']));
        if (!$scanning && !$view['review_action']) {
            /* translators: %d: number of photos. */
            foreach (['changed' => __('%d changed', 'catalogue-photos'), 'queued' => __('%d queued', 'catalogue-photos'),
                'running' => __('%d processing', 'catalogue-photos'), 'waiting' => __('%d waiting', 'catalogue-photos')] as $status => $label) {
                if ($view[$status]) {
                    $progress .= ' · ' . sprintf($label, $view[$status]);
                }
            }
        }
        if ($view['skipped']) {
            /* translators: %d: photos whose recommendation changed before processing. */
            $progress .= ' · ' . sprintf(_n('%d skipped after a recommendation changed', '%d skipped after recommendations changed', $view['skipped'], 'catalogue-photos'), $view['skipped']);
        }

        return $view + [
            'scope_label' => !$scanning && $view['total'] && !$view['review_action']
                ? sprintf($scanLabel, $view['scanned'], $view['products'], $view['photos']) : '',
            'phase_label' => $phase, 'value' => min($value, max(1, $total)), 'max' => max(1, $total),
            'active' => $scanning || $view['phase'] === 'working' || $view['queued'] > 0 || $view['running'] > 0,
            'progress_label' => $progress,
            'processor_label' => $view['missing_processor'] ? sprintf(
                /* translators: %d: recommendation count. */
                _n('%d background removal recommendation could not be queued in this batch.', '%d background removal recommendations could not be queued in this batch.', $view['missing_processor'], 'catalogue-photos'),
                $view['missing_processor']
            ) : '',
        ];
    }

    public static function preferences(): void
    {
        self::authorize('manage_options');
        check_admin_referer(self::PREFERENCES);
        if (self::value($_POST, 'resume') !== '') {
            $connection = OpenAI::connection(Jobs::settings());
            Jobs::resume($connection['ref']);
            self::redirect(['tab' => 'settings'], __('Generation resumed for this connection.', 'catalogue-photos'));
        }

        $result = self::savePreferences($_POST, $_FILES['studio_document'] ?? []);
        self::redirect(['tab' => 'settings'], $result === true ? __('Catalogue photo settings saved.', 'catalogue-photos') : $result);
    }

    private static function savePreferences(array $request, array $file = []): true|WP_Error
    {
        $daily = self::parseDollars(self::value($request, 'daily'));
        $monthly = self::parseDollars(self::value($request, 'monthly'));
        $quota = self::value($request, 'quota');
        $project = trim(self::value($request, 'project'));
        $key = trim(self::value($request, 'key'));
        $balanceText = self::value($request, 'balance');
        $balance = self::parseDollars($balanceText);
        $expires = trim(self::value($request, 'balance_expires'));
        if (preg_match('~^(\d{2})/(\d{2})/(\d{4})$~D', $expires, $parts)) {
            $expires = "{$parts[3]}-{$parts[2]}-{$parts[1]}";
        }
        $automation = self::value($request, 'automation');
        $studioProfile = sanitize_key(self::value($request, 'studio_profile'));
        $model = self::value($request, 'model');
        if ($daily === null || $monthly === null || !preg_match('/^[0-9]{1,4}$/D', $quota) || ($balanceText !== '' && $balance === null)) {
            return new WP_Error('invalid_budget', __('Enter valid USD limits and a whole number for the request quota.', 'catalogue-photos'));
        }
        if ($expires !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $expires, $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]))) {
            return new WP_Error('invalid_expiry', __('Enter a valid credit expiry date in DD/MM/YYYY format.', 'catalogue-photos'));
        }
        if (($key !== '' && !preg_match('/^sk-[A-Za-z0-9_-]{8,500}$/D', $key))
            || ($project !== '' && !preg_match('/^proj_[A-Za-z0-9]{5,100}$/D', $project))) {
            return new WP_Error('invalid_connection', __('Enter a valid OpenAI API key and project ID.', 'catalogue-photos'));
        }

        $current = Jobs::settings();
        if ($automation !== '' && !in_array($automation, ['off', 'scan', 'resize'], true)) {
            return new WP_Error('invalid_automation', __('Choose a supported automatic photo action.', 'catalogue-photos'));
        }
        if ($studioProfile !== '' && !isset(StudioStyle::profiles()[$studioProfile])) {
            return new WP_Error('invalid_studio_profile', __('Choose an available studio profile.', 'catalogue-photos'));
        }
        if ($model !== '' && !isset(OpenAI::models()[$model])) {
            return new WP_Error('invalid_model', __('Choose a supported image model.', 'catalogue-photos'));
        }
        $background = $current['background_color'];
        if (isset($request['background_color'])) {
            $background = strtolower(self::value($request, 'background_color'));
            if (!preg_match('/^#[a-f0-9]{6}$/D', $background)) {
                return new WP_Error('invalid_background', __('Choose a valid six-digit background colour.', 'catalogue-photos'));
            }
            if (self::value($request, 'transparent_background') === '1') {
                $background = 'transparent';
            }
        }
        $guide = [];
        $remove = self::value($request, 'remove_studio_document') === '1';
        if ($file && ($file['error'] ?? null) !== UPLOAD_ERR_NO_FILE) {
            if ($remove) {
                return new WP_Error('studio_document_conflict', __('Choose either a replacement guide or removal of the saved guide.', 'catalogue-photos'));
            }
            $guide = StudioDocument::upload($file);
            if (is_wp_error($guide)) {
                return $guide;
            }
        } elseif ($remove) {
            $guide = ['studio_document' => '', 'studio_document_name' => ''];
        }
        $old = OpenAI::connection($current);
        $updated = array_replace($current, [
            'daily' => $daily, 'monthly' => $monthly, 'quota' => (int) $quota,
            'direction' => mb_substr(sanitize_textarea_field(self::value($request, 'direction')), 0, 1200),
            'account' => wp_html_excerpt(sanitize_text_field(self::value($request, 'account')), 110, ''), 'project' => $project,
            'automation' => $automation ?: $current['automation'],
            'studio_profile' => $studioProfile ?: $current['studio_profile'],
            'background_color' => $background,
            'model' => $model ?: $current['model'],
        ], $guide);

        if ($key !== '') {
            $sealed = OpenAI::seal($key);
            if (is_wp_error($sealed)) {
                return $sealed;
            }
            $updated['key'] = $sealed;
        }
        $connection = OpenAI::connection($updated);
        $switching = $old['ref'] !== $connection['ref'];
        if ($key !== '' || ($connection['ref'] !== '' && ($switching || $updated['model'] !== $current['model']))) {
            $verified = OpenAI::verify($connection, $updated['model']);
            if (is_wp_error($verified)) {
                return $verified;
            }
        }

        if ($switching && $old['ref'] !== '') {
            $updated['balance'] = null;
            $updated['balance_date'] = '';
            $updated['balance_expires'] = '';
        } elseif ($balance !== $current['balance'] || $expires !== $current['balance_expires'] || self::value($request, 'refresh_balance') !== '') {
            $updated['balance'] = $balance;
            $updated['balance_date'] = $balance !== null ? wp_date('Y-m-d H:i') : '';
            $updated['balance_expires'] = $balance !== null ? $expires : '';
        }

        return Jobs::locked(static function () use ($current, $updated) {
            if (Jobs::settings() !== $current) {
                return new WP_Error('settings_changed', __('Settings changed while this request was open. Review the current settings and try again.', 'catalogue-photos'));
            }

            if ($updated !== get_option(Jobs::OPTIONS, []) && !update_option(Jobs::OPTIONS, $updated, false)) {
                return new WP_Error('settings_write', __('Could not save catalogue photo settings.', 'catalogue-photos'));
            }

            if ($updated['automation'] !== $current['automation']) {
                Batches::schedule();
                Batches::requestScan();
            }

            return true;
        });
    }
}
