<?php

namespace CataloguePhotos;

use WP_Error;

final class Jobs
{
    public const ACTION = 'sidroc_run_catalog_photo';
    public const GROUP = 'sidroc-catalog-photos';
    public const OPTIONS = 'sidroc_catalog_photo_settings';
    public const OPENAI_JOBS = "(operation = 'generate' OR (operation = 'cutout' AND connection_ref <> ''))";
    private const SCHEMA = 'sidroc_catalog_photo_schema';
    private const SCHEMA_VERSION = '4';
    private const REUSED_JOB = '_sidroc_catalog_photo_reused_job';
    private const SUMMARY = 'id, product_id, attachment_id, source_hash, recipe_hash, operation, model, status, worker, published_id,
        account, connection_ref, billing_day, requested_by, created, started, finished, reserved, cost, error, request_id';

    public static function install(): bool
    {
        if (get_option(self::SCHEMA) === self::SCHEMA_VERSION) {
            return true;
        }

        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $collation = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$table} (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            product_id bigint unsigned NOT NULL,
            attachment_id bigint unsigned NOT NULL,
            source_hash char(64) NOT NULL,
            recipe_hash char(64) NOT NULL,
            operation varchar(12) NOT NULL,
            model varchar(64) NOT NULL DEFAULT '',
            status varchar(12) NOT NULL,
            worker varchar(12) NOT NULL DEFAULT 'woocommerce',
            prompt text NOT NULL,
            draft mediumblob NULL,
            published_id bigint unsigned NOT NULL DEFAULT 0,
            account varchar(120) NOT NULL DEFAULT '',
            connection_ref char(64) NOT NULL DEFAULT '',
            billing_day date NOT NULL,
            requested_by bigint unsigned NOT NULL,
            created bigint unsigned NOT NULL,
            started bigint unsigned NOT NULL DEFAULT 0,
            finished bigint unsigned NOT NULL DEFAULT 0,
            reserved bigint unsigned NOT NULL DEFAULT 0,
            cost bigint unsigned NOT NULL DEFAULT 0,
            error text NULL,
            request_id varchar(120) NOT NULL DEFAULT '',
            generation_stage varchar(24) NOT NULL DEFAULT '',
            generation_events text NULL,
            PRIMARY KEY  (id),
            KEY content_recipe (source_hash,recipe_hash,status),
            KEY source_attachment (attachment_id,id),
            KEY budget_day (billing_day,operation),
            KEY operation_id (operation,id),
            KEY worker_status (worker,status,id)
        ) {$collation};");

        $columns = $wpdb->get_col("SHOW COLUMNS FROM {$table}");
        $exists = !array_diff(['model', 'generation_stage', 'generation_events', 'worker'], $columns);
        if ($exists) {
            update_option(self::SCHEMA, self::SCHEMA_VERSION, false);
        }

        return $exists;
    }

    public static function table(): string
    {
        return $GLOBALS['wpdb']->prefix . 'sidroc_catalog_photo_jobs';
    }

    public static function settings(): array
    {
        $defaults = apply_filters('catalogue_photos_studio_defaults', [
            'studio_profile' => 'standard',
            'background_color' => StudioStyle::DEFAULT_BACKGROUND,
        ]);
        $settings = (array) get_option(self::OPTIONS, []) + [
            'daily' => 500_000, 'monthly' => 5_000_000, 'quota' => 3, 'direction' => '',
            'account' => '', 'project' => '', 'key' => '', 'balance' => null, 'balance_date' => '', 'balance_expires' => '',
            'automation' => 'scan',
            'model' => OpenAI::MODEL,
            'studio_profile' => $defaults['studio_profile'] ?? 'standard',
            'background_color' => $defaults['background_color'] ?? StudioStyle::DEFAULT_BACKGROUND,
            'studio_document' => '',
            'studio_document_name' => '',
        ];
        if (!is_string($settings['studio_profile']) || !isset(StudioStyle::profiles()[$settings['studio_profile']])) {
            $settings['studio_profile'] = 'standard';
        }
        $settings['background_color'] = StudioStyle::validBackground($settings['background_color'])
            ? strtolower($settings['background_color']) : StudioStyle::DEFAULT_BACKGROUND;

        return $settings;
    }

    public static function locked(callable $work): mixed
    {
        global $wpdb;
        $lock = 'sidroc-photos-' . md5(DB_NAME . '/' . $wpdb->prefix);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) {
            return new WP_Error('queue_busy', __('The catalogue photo queue is busy. Try again shortly.', 'catalogue-photos'));
        }

        try {
            wp_cache_delete(self::OPTIONS, 'options');

            return $work();
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    public static function operations(): array
    {
        return [
            'generate' => __('Generate studio draft', 'catalogue-photos'),
            'cutout' => __('Remove background', 'catalogue-photos'),
            'local_cutout' => __('Remove white background locally', 'catalogue-photos'),
            'resize' => __('Resize for catalogue', 'catalogue-photos'),
        ];
    }

    public static function usesOpenAI(array $job): bool
    {
        return $job['operation'] === 'generate' || ($job['operation'] === 'cutout' && $job['connection_ref'] !== '');
    }

    public static function get(int $id): ?array
    {
        if (!self::install()) {
            return null;
        }

        global $wpdb;

        return $wpdb->get_row($wpdb->prepare('SELECT ' . self::SUMMARY . ' FROM ' . self::table() . ' WHERE id = %d', $id), ARRAY_A);
    }

    public static function history(int $attachment, string $digest): array
    {
        global $wpdb;
        $table = self::table();

        $history = $wpdb->get_results($wpdb->prepare(
            'SELECT ' . self::SUMMARY . " FROM {$table} WHERE attachment_id = %d OR source_hash = %s ORDER BY id DESC LIMIT 20",
            $attachment, $digest
        ), ARRAY_A);

        return array_map(self::reconcile(...), $history);
    }

    public static function recent(int $page, string $filter = ''): array
    {
        global $wpdb;
        $where = match ($filter) {
            'ready' => " WHERE status = 'review' AND published_id = 0",
            'queued' => " WHERE status = 'queued'",
            default => '',
        };

        return $wpdb->get_results($wpdb->prepare(
            'SELECT ' . self::SUMMARY . ' FROM ' . self::table() . $where . ' ORDER BY id DESC LIMIT 26 OFFSET %d',
            max(0, $page - 1) * 25
        ), ARRAY_A);
    }

    public static function latestReadyJobs(): array
    {
        global $wpdb;
        $table = self::table();

        return $wpdb->get_col("SELECT job.id FROM {$table} AS job
            INNER JOIN (SELECT MAX(id) AS id FROM {$table} WHERE status = 'review' GROUP BY attachment_id) AS latest ON latest.id = job.id
            WHERE job.published_id = 0");
    }

    public static function statuses(array $ids): array
    {
        global $wpdb;
        $ids = array_unique(array_filter(array_map('absint', $ids)));
        if (!$ids) {
            return [];
        }

        return $wpdb->get_results('SELECT id, product_id, status, error, published_id FROM ' . self::table() . ' WHERE id IN (' . implode(',', $ids) . ')', OBJECT_K);
    }

    public static function draft(int $id): string
    {
        global $wpdb;

        $image = $wpdb->get_row($wpdb->prepare(
            'SELECT draft, published_id FROM ' . self::table() . " WHERE id = %d AND status = 'review'", $id
        ), ARRAY_A);

        return (string) ($image['draft'] ?? '') ?: Media::publishedDraft((int) ($image['published_id'] ?? 0));
    }

    public static function photoStatus(int $attachment, string $path, bool $ignoreReadyResize = false): string
    {
        global $wpdb;
        if ($path === '' || !get_option(self::SCHEMA)) {
            return '';
        }

        $shared = (int) get_post_meta($attachment, self::REUSED_JOB, true);
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT source_hash, status FROM ' . self::table() . " WHERE (attachment_id = %d OR id = %d)
            AND status IN ('queued','running','review')"
            . ($ignoreReadyResize ? " AND (operation <> 'resize' OR status <> 'review')" : '')
            . ' ORDER BY id DESC LIMIT 20',
            $attachment, $shared
        ), ARRAY_A);
        if (!$rows) {
            return '';
        }

        $source = Media::source($attachment, 'resize');
        if (is_wp_error($source)) {
            return '';
        }
        foreach ($rows as $row) {
            if ($row['source_hash'] === $source['digest']) {
                return $row['status'] === 'review' ? 'draft' : 'processing';
            }
        }

        return '';
    }

    public static function expire(): void
    {
        if (!self::install()) {
            return;
        }

        global $wpdb;
        $table = self::table();
        $now = time();
        $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET status = 'failed', finished = %d, error = %s, cost = reserved, reserved = 0
            WHERE worker = 'woocommerce' AND status = 'running' AND started < %d",
            $now, __('The worker ended without confirming a response. Check usage before retrying.', 'catalogue-photos'), $now - 15 * MINUTE_IN_SECONDS
        ));
        $staleCli = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$table} WHERE worker = 'cli' AND status = 'running' AND started <= %d",
            $now - GenerationWorker::TIME_LIMIT
        ));
        foreach ($staleCli as $id) {
            if ($job = self::get((int) $id)) {
                self::reconcile($job);
            }
        }
    }

    public static function inProgress(array $job): bool
    {
        return in_array($job['status'], ['queued', 'running'], true);
    }

    public static function schedulerFailed(int $actionId): void
    {
        $action = \ActionScheduler::store()->fetch_action($actionId);
        if ($action->get_hook() !== self::ACTION || $action->get_group() !== self::GROUP) {
            return;
        }

        $id = (int) ($action->get_args()[0] ?? 0);
        if ($id > 0 && ($job = self::get($id))) {
            self::reconcile($job);
        }
    }

    public static function reconcile(array $job): array
    {
        if ($job['worker'] === 'cli') {
            if ($job['status'] === 'running' && (int) $job['started'] <= time() - GenerationWorker::TIME_LIMIT) {
                $id = (int) $job['id'];
                $message = self::usesOpenAI($job)
                    ? __('The server worker stopped before confirming a result. Check OpenAI usage before retrying.', 'catalogue-photos')
                    : __('The server worker stopped before it could save this draft.', 'catalogue-photos');
                self::finish($id, 'running', 'failed', $message, (int) $job['reserved']);
                return self::get($id) ?? $job;
            }
            return $job;
        }

        if (!self::inProgress($job) || !did_action('action_scheduler_init')) {
            return $job;
        }

        $id = (int) $job['id'];
        $actions = as_get_scheduled_actions([
            'hook' => self::ACTION, 'group' => self::GROUP, 'args' => [$id], 'per_page' => 1,
            'status' => \ActionScheduler_Store::STATUS_FAILED,
        ], 'ids');
        if (!$actions) {
            return $job;
        }

        $started = $job['status'] === 'running';
        $error = $started && self::usesOpenAI($job)
            ? __('WooCommerce marked this request failed before the worker reported a result. Check OpenAI usage before retrying.', 'catalogue-photos')
            : __('The WooCommerce background worker failed before completing this request.', 'catalogue-photos');
        self::finish($id, $job['status'], 'failed', $error, $started ? (int) $job['reserved'] : 0);

        return self::get($id) ?? $job;
    }

    public static function usage(string $first, int $except = 0): array
    {
        global $wpdb;
        $table = self::table();

        return $wpdb->get_results($wpdb->prepare(
            "SELECT billing_day, account, COUNT(*) AS requests, SUM(cost) AS cost, SUM(reserved) AS reserved
            FROM {$table} WHERE " . self::OPENAI_JOBS . " AND billing_day >= %s AND id != %d
            AND (status = 'queued' OR started > 0) GROUP BY billing_day, account ORDER BY billing_day DESC, account",
            $first, $except
        ), ARRAY_A);
    }

    private static function checkBudget(array $settings, string $day, int $except = 0): true|WP_Error
    {
        $today = $month = $requests = 0;
        foreach (self::usage(substr($day, 0, 7) . '-01', $except) as $row) {
            $held = (int) $row['cost'] + (int) $row['reserved'];
            $month += $held;
            if ($row['billing_day'] === $day) {
                $today += $held;
                $requests += (int) $row['requests'];
            }
        }

        if ($requests >= $settings['quota']) {
            return new WP_Error('quota', __('The daily generation request limit has been reached.', 'catalogue-photos'));
        }
        if ($today + OpenAI::RESERVATION > $settings['daily'] || $month + OpenAI::RESERVATION > $settings['monthly']) {
            return new WP_Error('budget', __('The spend limit leaves too little room for another generation request.', 'catalogue-photos'));
        }

        return true;
    }

    public static function paused(string $ref): bool
    {
        return $ref !== '' && (bool) get_option('sidroc_photo_pause_' . $ref, false);
    }

    public static function resume(string $ref): void
    {
        if ($ref !== '') {
            delete_option('sidroc_photo_pause_' . $ref);
        }
    }

    public static function queue(
        int $product, int $attachment, string $operation, bool $another, ?string $connectionRef = null,
        string $custom = '', ?string $model = null, ?bool $openAiCutout = null
    ): int|WP_Error
    {
        if (!isset(self::operations()[$operation]) || !isset(Media::originals($product)[$attachment])) {
            return new WP_Error('unavailable_photo', __('This photo is no longer part of the product.', 'catalogue-photos'));
        }
        $source = Media::source($attachment, $operation);
        if (is_wp_error($source)) {
            return $source;
        }
        $dedicatedCutout = $operation === 'cutout' && Cutouts::hasProcessor();
        $openAiCutout = $operation === 'cutout' && ($openAiCutout ?? !$dedicatedCutout);
        if ($operation === 'cutout' && !$openAiCutout && !$dedicatedCutout) {
            return new WP_Error('cutout_unconfigured', __('The background removal service for this batch is no longer available. Start a new batch to use OpenAI.', 'catalogue-photos'));
        }
        $paid = $operation === 'generate' || $openAiCutout;
        $worker = GenerationWorker::enabled() && ($paid || GenerationWorker::available()) ? 'cli' : 'woocommerce';
        if (!self::install() || ($worker === 'woocommerce' && (!function_exists('as_enqueue_async_action') || !did_action('action_scheduler_init')))) {
            return new WP_Error('worker_unavailable', __('WooCommerce’s background queue is unavailable.', 'catalogue-photos'));
        }

        return self::locked(static function () use ($product, $attachment, $operation, $another, $source, $connectionRef, $custom, $model, $worker, $paid, $openAiCutout) {
            global $wpdb;
            self::expire();
            $settings = self::settings();
            $model = $paid ? ($model ?? $settings['model']) : '';
            $prompt = match ($operation) {
                'generate' => OpenAI::studioPrompt($settings),
                'cutout' => $openAiCutout ? OpenAI::cutoutPrompt($settings['studio_profile']) : '',
                default => '',
            };
            if ($operation === 'generate' && $custom !== '') {
                $prompt .= "\nPhoto-specific direction, subject to the studio rules above:\n{$custom}";
            }
            if ($operation === 'generate') {
                $prompt = StudioStyle::queuedPrompt($prompt, $settings['background_color']);
                if (is_wp_error($prompt)) {
                    return $prompt;
                }
            }
            $recipe = hash('sha256', $operation . '|1|' . ($paid ? $model . '|' . $prompt : ''));
            $table = self::table();
            $existing = $wpdb->get_results($wpdb->prepare(
                "SELECT id, status, attachment_id, published_id, OCTET_LENGTH(draft) AS draft_bytes
                FROM {$table} WHERE source_hash = %s AND recipe_hash = %s
                AND status IN ('queued','running','review') ORDER BY id DESC LIMIT 20",
                $source['digest'], $recipe
            ), ARRAY_A);
            foreach ($existing as $job) {
                if ($job['status'] === 'review' && ($another || (!$job['draft_bytes'] && Media::publishedDraft((int) $job['published_id']) === ''))) {
                    continue;
                }
                if ((int) $job['attachment_id'] !== $attachment) {
                    update_post_meta($attachment, self::REUSED_JOB, (int) $job['id']);
                    Recommendations::refreshProduct($product);
                }

                return (int) $job['id'];
            }

            if ($worker === 'cli' && !GenerationWorker::available()) {
                return new WP_Error('worker_unavailable', __('The server photo worker has not checked in recently. Check its scheduled task before requesting another draft.', 'catalogue-photos'));
            }

            $day = wp_date('Y-m-d');
            $connection = OpenAI::connection($settings);
            if ($paid) {
                if ($connectionRef !== null && $connection['ref'] !== $connectionRef) {
                    return new WP_Error('connection_changed', __('The OpenAI connection changed. Resume to use the new connection.', 'catalogue-photos'));
                }
                if ($connection['ref'] === '' || self::paused($connection['ref'])) {
                    return new WP_Error('connection_paused', __('Connect OpenAI or resume its paused queue in Settings.', 'catalogue-photos'));
                }
                $allowed = self::checkBudget($settings, $day);
                if (is_wp_error($allowed)) {
                    return $allowed;
                }
            }

            $inserted = $wpdb->insert($table, [
                'product_id' => $product, 'attachment_id' => $attachment, 'source_hash' => $source['digest'],
                'recipe_hash' => $recipe, 'operation' => $operation, 'model' => $model, 'status' => 'queued', 'worker' => $worker, 'prompt' => $prompt,
                'account' => $paid ? $connection['label'] : '', 'connection_ref' => $paid ? $connection['ref'] : '',
                'billing_day' => $day, 'created' => time(), 'requested_by' => get_current_user_id(),
                'reserved' => $paid ? OpenAI::RESERVATION : 0,
            ]);
            if (!$inserted) {
                return new WP_Error('queue_write', __('Could not save the photo request.', 'catalogue-photos'));
            }

            $id = (int) $wpdb->insert_id;
            if ($worker === 'woocommerce' && !as_enqueue_async_action(self::ACTION, [$id], self::GROUP, true)) {
                self::finish($id, 'queued', 'failed', __('Could not schedule the photo request.', 'catalogue-photos'));

                return new WP_Error('queue_schedule', __('Could not schedule the photo request.', 'catalogue-photos'));
            }

            Recommendations::refreshProduct($product);

            return $id;
        });
    }

    public static function run(int $id): void
    {
        $work = self::locked(static function () use ($id) {
            global $wpdb;
            $job = self::get($id);
            if (!$job || $job['status'] !== 'queued' || ($job['worker'] === 'cli' && !GenerationWorker::isCli())) {
                return null;
            }
            $source = Media::source((int) $job['attachment_id'], $job['operation']);
            if (is_wp_error($source) || $source['digest'] !== $job['source_hash']
                || !isset(Media::originals((int) $job['product_id'])[(int) $job['attachment_id']])) {
                self::finish($id, 'queued', 'failed', __('The source photo changed or was removed before processing.', 'catalogue-photos'));

                return null;
            }

            $day = wp_date('Y-m-d');
            $settings = self::settings();
            $connection = OpenAI::connection($settings);
            if (self::usesOpenAI($job)) {
                if ($job['connection_ref'] !== $connection['ref'] || self::paused($connection['ref'])) {
                    self::finish($id, 'queued', 'failed', __('The original OpenAI connection changed or was paused. Request a new draft when ready.', 'catalogue-photos'));

                    return null;
                }

                $allowed = self::checkBudget($settings, $day, $id);
                if (is_wp_error($allowed)) {
                    self::finish($id, 'queued', 'failed', $allowed->get_error_message());

                    return null;
                }
            }

            $job['prompt'] = $wpdb->get_var($wpdb->prepare('SELECT prompt FROM ' . self::table() . ' WHERE id = %d', $id));
            $updated = $wpdb->update(self::table(), ['status' => 'running', 'billing_day' => $day, 'started' => time()], ['id' => $id, 'status' => 'queued']);

            return $updated === 1 ? [$job, $source, $connection] : null;
        });
        if (is_wp_error($work)) {
            self::finish($id, 'queued', 'failed', $work->get_error_message());
        }
        if (!is_array($work)) {
            return;
        }

        [$job, $source, $connection] = $work;
        $generation = self::usesOpenAI($job);
        try {
            if ($generation) {
                Diagnostics::record($id, 'starting', ['php_runtime' => PHP_SAPI]);
            }
            $result = match (true) {
                $generation => OpenAI::generate($source, $job['prompt'], $connection, $job['model'] ?: OpenAI::MODEL, $id),
                $job['operation'] === 'cutout' => Cutouts::createDraft($source['path'], $source['mime']),
                $job['operation'] === 'local_cutout' => LocalCutout::createDraft($source),
                default => Media::resize($source),
            };
            if (is_wp_error($result)) {
                $data = (array) $result->get_error_data();
                if ($generation && $result->get_error_code() !== 'openai_unconfirmed') {
                    Diagnostics::record($id, 'generation_failed', ['error_code' => $result->get_error_code()]);
                }
                $cost = $data['cost'] ?? (($data['charged'] ?? true) ? (int) $job['reserved'] : 0);
                if (!empty($data['pause']) && $job['connection_ref'] !== '') {
                    update_option('sidroc_photo_pause_' . $job['connection_ref'], 1, false);
                }
                self::finish($id, 'running', 'failed', $result->get_error_message(), $cost, $data['request_id'] ?? '');

                return;
            }

            $bytes = is_array($result) ? $result['bytes'] : $result;
            $cost = (int) ($result['cost'] ?? $job['reserved']);
            $requestId = $result['request_id'] ?? '';
            if (Media::type($bytes) === '' || !Media::sourceIsCurrent((int) $job['attachment_id'], $source)) {
                if ($generation) {
                    Diagnostics::record($id, 'generation_failed', ['error_code' => 'draft_or_source_invalid']);
                }
                self::finish($id, 'running', 'failed', __('The draft was invalid, too large, or its source photo changed.', 'catalogue-photos'), $cost, $requestId);

                return;
            }

            if ($generation) {
                Diagnostics::record($id, 'saving', ['image_bytes' => strlen($bytes)]);
            }
            $saved = self::finish($id, 'running', 'review', '', $cost, $requestId, $bytes);
            if ($generation) {
                Diagnostics::record($id, $saved ? 'saved' : 'save_failed');
            }
            if (!$saved) {
                self::finish($id, 'running', 'failed', __('The draft could not be stored. Check database capacity.', 'catalogue-photos'), $cost, $requestId);
            }
        } catch (\Throwable) {
            if ($generation) {
                Diagnostics::record($id, 'worker_failed');
            }
            self::finish($id, 'running', 'failed', __('The photo worker ended unexpectedly. Check usage before retrying.', 'catalogue-photos'), (int) $job['reserved']);
        }
    }

    private static function finish(int $id, string $from, string $status, string $error, int $cost = 0, string $requestId = '', ?string $draft = null): bool
    {
        global $wpdb;

        $updated = $wpdb->update(self::table(), [
            'status' => $status, 'finished' => time(), 'reserved' => 0, 'cost' => $cost,
            'error' => $error, 'request_id' => substr($requestId, 0, 120), 'draft' => $draft,
        ], ['id' => $id, 'status' => $from]) === 1;
        if ($updated && ($job = self::get($id))) {
            Recommendations::refreshProduct((int) $job['product_id']);
        }

        return $updated;
    }

    public static function cancel(int $id): bool
    {
        $job = self::get($id);
        if (!$job || !self::finish($id, 'queued', 'canceled', '')) {
            return false;
        }

        if ($job['worker'] === 'woocommerce') {
            as_unschedule_action(self::ACTION, [$id], self::GROUP);
        }

        return true;
    }

    public static function approve(int $attachment, int $id): true|WP_Error
    {
        return self::locked(static function () use ($attachment, $id) {
            global $wpdb;
            $job = self::get($id);
            $source = Media::source($attachment, $job['operation'] ?? '');
            if (!$job || $job['status'] !== 'review' || is_wp_error($source) || $job['source_hash'] !== $source['digest']) {
                return new WP_Error('outdated_draft', __('This draft no longer matches the current source photo.', 'catalogue-photos'));
            }

            $published = (int) $job['published_id'];
            $storedDraft = (string) $wpdb->get_var($wpdb->prepare(
                'SELECT draft FROM ' . self::table() . " WHERE id = %d AND status = 'review'", $id
            ));
            $draft = $storedDraft !== '' ? $storedDraft : Media::publishedDraft($published);
            if ($draft === '') {
                return new WP_Error('missing_draft', __('The draft image is unavailable. Restore its approved media file or request a new draft.', 'catalogue-photos'));
            }

            $path = $published ? get_attached_file($published, true) : false;
            if (!$path || !is_file($path) || !is_readable($path)) {
                $published = Media::publish($attachment, $draft);
                if (is_wp_error($published)) {
                    return $published;
                }
                if ($wpdb->update(self::table(), ['published_id' => $published], ['id' => $id]) === false) {
                    wp_delete_attachment($published, true);

                    return new WP_Error('publish_record', __('Could not save the approved photo.', 'catalogue-photos'));
                }
            }

            if (!Media::select($attachment, $published, $source['fingerprint'])) {
                return new WP_Error('publish_selection', __('Could not apply the draft to the current source photo.', 'catalogue-photos'));
            }

            if ($storedDraft !== '' && Media::publishedDraft($published) === $storedDraft) {
                $wpdb->update(self::table(), ['draft' => null], ['id' => $id, 'status' => 'review', 'published_id' => $published]);
            }

            return true;
        });
    }
}
