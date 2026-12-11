<?php

namespace CataloguePhotos;

final class Diagnostics
{
    private const PAGE_SIZE = 20;

    public static function stages(): array
    {
        return [
            'starting' => __('Preparing image request', 'catalogue-photos'),
            'request' => __('Sending request to OpenAI', 'catalogue-photos'),
            'response' => __('Received OpenAI response', 'catalogue-photos'),
            'transport_error' => __('Connection to OpenAI failed', 'catalogue-photos'),
            'validating' => __('Checking generated image', 'catalogue-photos'),
            'generation_failed' => __('Generation failed', 'catalogue-photos'),
            'saving' => __('Saving draft', 'catalogue-photos'),
            'saved' => __('Draft saved', 'catalogue-photos'),
            'save_failed' => __('Could not save draft', 'catalogue-photos'),
            'worker_failed' => __('Worker reported an unexpected error', 'catalogue-photos'),
        ];
    }

    public static function statuses(): array
    {
        return [
            'queued' => __('Queued', 'catalogue-photos'),
            'running' => __('Processing', 'catalogue-photos'),
            'review' => __('Draft created', 'catalogue-photos'),
            'failed' => __('Failed', 'catalogue-photos'),
            'canceled' => __('Cancelled', 'catalogue-photos'),
        ];
    }

    public static function record(int $jobId, string $stage, array $data = []): void
    {
        if (!$jobId) {
            return;
        }

        // Record only identifiers, timings, and status metadata. Never store request or response bodies.
        $metadata = [];
        foreach (['timeout_seconds', 'elapsed_ms', 'http_status', 'response_bytes', 'image_bytes', 'curl_code', 'provider_ms'] as $key) {
            if (isset($data[$key]) && is_int($data[$key]) && $data[$key] >= 0) {
                $metadata[$key] = $data[$key];
            }
        }
        foreach (['php_runtime', 'error_code', 'client_id', 'request_id'] as $key) {
            if (isset($data[$key]) && is_string($data[$key]) && preg_match('/^[a-zA-Z0-9_-]{1,120}$/D', $data[$key])) {
                $metadata[$key] = $data[$key];
            }
        }
        $event = wp_json_encode(['stage' => $stage, 'time' => time(), 'data' => $metadata]);
        if ($event === false) {
            return;
        }

        global $wpdb;
        $table = Jobs::table();
        $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET generation_stage = %s, generation_events = CONCAT(COALESCE(generation_events, ''), %s)
            WHERE id = %d AND " . Jobs::OPENAI_JOBS . " AND COALESCE(LENGTH(generation_events), 0) < 8192",
            $stage, $event . "\n", $jobId
        ));
    }

    public static function find(int $id, string $status, string $stage, int $page): array
    {
        global $wpdb;
        $table = Jobs::table();
        $where = ' WHERE ' . Jobs::OPENAI_JOBS;
        $values = [];
        if ($id > 0) {
            $where .= ' AND id = %d';
            $values[] = $id;
        }
        if (isset(self::statuses()[$status])) {
            $where .= ' AND status = %s';
            $values[] = $status;
        }
        if ($stage === 'unrecorded' || isset(self::stages()[$stage])) {
            $where .= ' AND generation_stage = %s';
            $values[] = $stage === 'unrecorded' ? '' : $stage;
        }

        $count = "SELECT COUNT(*) FROM {$table}{$where}";
        $total = (int) $wpdb->get_var($values ? $wpdb->prepare($count, ...$values) : $count);
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max(1, $page), $pages);
        $rows = $total ? $wpdb->get_results($wpdb->prepare(
            "SELECT id, product_id, attachment_id, operation, model, status, worker, published_id, created, started, finished, error,
                    generation_stage, generation_events
            FROM {$table}{$where} ORDER BY id DESC LIMIT %d OFFSET %d",
            ...[...$values, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE]
        ), ARRAY_A) : [];

        return compact('rows', 'total', 'page', 'pages');
    }

    public static function events(?string $lines): array
    {
        $events = [];
        foreach (explode("\n", (string) $lines) as $line) {
            $event = json_decode($line, true);
            if (is_array($event) && isset($event['stage'], $event['time'], $event['data'])) {
                $events[] = $event;
            }
        }

        return $events;
    }

    public static function details(array $data): array
    {
        $labels = [
            'php_runtime' => __('PHP runtime', 'catalogue-photos'),
            'client_id' => __('Client request ID', 'catalogue-photos'),
            'request_id' => __('OpenAI request ID', 'catalogue-photos'),
            'timeout_seconds' => __('Request timeout (s)', 'catalogue-photos'),
            'elapsed_ms' => __('Elapsed request time (ms)', 'catalogue-photos'),
            'provider_ms' => __('OpenAI processing time (ms)', 'catalogue-photos'),
            'http_status' => __('HTTP status', 'catalogue-photos'),
            'response_bytes' => __('Response size (bytes)', 'catalogue-photos'),
            'image_bytes' => __('Image size (bytes)', 'catalogue-photos'),
            'error_code' => __('Error code', 'catalogue-photos'),
            'curl_code' => __('cURL error number', 'catalogue-photos'),
        ];

        return array_intersect_key($labels, $data);
    }
}
