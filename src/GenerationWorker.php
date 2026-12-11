<?php

namespace CataloguePhotos;

final class GenerationWorker
{
    public const OPTION = 'sidroc_catalog_photo_cli_worker';
    public const TIME_LIMIT = 5 * MINUTE_IN_SECONDS;
    private const LAST_CHECK_IN = 'sidroc_catalog_photo_worker_check_in';

    public static function isCli(): bool
    {
        return defined('WP_CLI') && WP_CLI && PHP_SAPI === 'cli';
    }

    public static function register(): void
    {
        if (self::isCli()) {
            \WP_CLI::add_command('catalogue-photos work', self::run(...));
        }
    }

    public static function enabled(): bool
    {
        return (bool) get_option(self::OPTION, false);
    }

    public static function lastCheckIn(): int
    {
        return (int) get_option(self::LAST_CHECK_IN, 0);
    }

    public static function available(): bool
    {
        return self::lastCheckIn() > time() - 6 * MINUTE_IN_SECONDS;
    }

    /**
     * Advance a catalogue scan and process one queued photo job.
     */
    public static function run(): void
    {
        if (!self::isCli() || !Jobs::install()) {
            \WP_CLI::error('The catalogue photo worker could not start.');
        }

        global $wpdb;
        $lock = 'sidroc-photo-worker-' . md5(DB_NAME . '/' . $wpdb->prefix);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) {
            return;
        }

        try {
            update_option(self::LAST_CHECK_IN, time(), false);
            Jobs::expire();
            if (self::enabled() && did_action('action_scheduler_init')) {
                Batches::advanceOnServer();
            }
            $table = Jobs::table();
            $id = (int) $wpdb->get_var("SELECT id FROM {$table}
                WHERE worker = 'cli' AND status = 'queued' ORDER BY id LIMIT 1");
            if ($id) {
                Jobs::run($id);
                $job = Jobs::get($id);
                \WP_CLI::log(sprintf('Catalogue photo request #%d: %s', $id, $job['status'] ?? 'unknown'));
            }
        } finally {
            update_option(self::LAST_CHECK_IN, time(), false);
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }
}
