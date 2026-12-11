<?php

namespace CataloguePhotos;

final class BatchReview
{
    private const PER_PAGE = 20;

    private static function targets(array $batch): array
    {
        $snapshot = $batch['review_products'] ?? null;
        if ($snapshot === null) {
            // Older batches retain the selected product IDs and the recommendations at scan time.
            $products = $batch['products'] ? array_slice($batch['products'], 0, $batch['scanned'])
                : array_unique(array_column($batch['items'], 'product'));
            $snapshot = [];
            foreach ($products as $product) {
                if (current_user_can('edit_post', (int) $product)) {
                    $snapshot[$product] = array_fill_keys(array_keys(Media::originals((int) $product)), null);
                }
            }
        }

        _prime_post_caches(array_keys($snapshot), false, false);
        $targets = [];
        foreach ($snapshot as $product => $photos) {
            if (get_post_type((int) $product) !== 'product' || !current_user_can('edit_post', (int) $product)) {
                continue;
            }
            foreach ($photos ?: [0 => null] as $photo => $display) {
                $targets[] = ['product' => (int) $product, 'photo' => (int) $photo, 'initial' => $display];
            }
        }

        return $targets;
    }

    public static function render(array $batch, int $page, bool $failedOnly = false): string
    {
        $targets = self::targets($batch);
        if ($failedOnly) {
            $jobs = Jobs::statuses(array_column($batch['items'], 'job'));
            $targets = array_values(array_filter($targets, static function (array $row) use ($batch, $jobs): bool {
                $item = $batch['items'][$row['photo']] ?? null;
                if (!$item || !empty($item['skipped'])) {
                    return false;
                }
                $job = $jobs[$item['job']] ?? null;
                if ($job && !current_user_can('edit_post', (int) $job->product_id)) {
                    return false;
                }

                return $item['error'] !== '' || ($item['job'] && in_array($job->status ?? 'failed', ['failed', 'canceled'], true));
            }));
        }
        $pages = max(1, (int) ceil(count($targets) / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $rows = array_slice($targets, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        $ids = array_map(static fn (array $row): int => (int) ($batch['items'][$row['photo']]['job'] ?? 0), $rows);
        $jobs ??= Jobs::statuses($ids);
        $roles = [];
        foreach ($rows as $key => $row) {
            $product = $row['product'];
            $photo = $row['photo'];
            $item = $batch['items'][$photo] ?? [];
            $job = $jobs[$ids[$key]] ?? null;
            if ($job && !current_user_can('edit_post', (int) $job->product_id)) {
                $job = null;
            }
            $roles[$product] ??= Media::originals($product);
            $unavailable = $photo && !isset($roles[$product][$photo]);
            $display = $unavailable ? 0 : Cutouts::displayId($photo);
            $initialRecommendation = $batch['recommendations'][$photo] ?? '';
            $current = Recommendations::forPhoto($unavailable ? 0 : $photo, ($item['operation'] ?? '') === 'cutout');
            $changed = $photo && !$unavailable && ($row['initial'] !== null
                ? $row['initial'] !== $display
                : $current === 'published' && $initialRecommendation !== 'published');
            [$status, $label, $detail] = self::outcome($batch, $item, $job, $current, $initialRecommendation, $changed, $unavailable);
            if ($failedOnly) {
                [$status, $label, $detail] = ($job->status ?? '') === 'canceled'
                    ? ['neutral', __('Cancelled', 'catalogue-photos'), '']
                    : ['failed', __('Failed', 'catalogue-photos'), $item['error'] ?: (($job->error ?? '') ?: __('This request is no longer available.', 'catalogue-photos'))];
            }
            if (($item['operation'] ?? '') === 'resize' && $job && (($display && (int) $job->published_id === $display) || ($status === 'ready' && $job->status === 'review'))) {
                $detail = trim($detail . ' ' . Recommendations::backgroundAfterResize($initialRecommendation));
            }
            $url = $unavailable ? '' : ($photo ? self::photoUrl($batch['id'], $row) : get_edit_post_link($product, 'raw'));
            $followUp = $failedOnly && $photo && in_array($current, ['draft', 'published'], true) ? $url : '';
            if ($url && $failedOnly && $job) {
                $url = add_query_arg('job', (int) $job->id, $url);
            }
            $rows[$key] = $row + [
                'status' => $status, 'label' => $label, 'detail' => $detail,
                'role' => $roles[$product][$photo] ?? '', 'display' => $display,
                'recommendation' => $initialRecommendation ?: $current,
                'url' => $url,
                'follow_up' => $followUp,
            ];
        }

        ob_start();
        require dirname(__DIR__) . '/resources/views/admin/catalog-photo-batch-review.php';

        return (string) ob_get_clean();
    }

    private static function outcome(array $batch, array $item, ?object $job, string $current, string $original, bool $changed, bool $unavailable): array
    {
        $error = (string) (($item['error'] ?? '') ?: ($job->error ?? ''));
        $jobStatus = $job->status ?? '';
        $excluded = Recommendations::excludedCodes($batch['excluded'] ?? [], !empty($batch['exclude_live']));
        $codes = Recommendations::filterCodes($batch['filter'] ?? '');

        return match (true) {
            $unavailable => ['neutral', __('Photo removed', 'catalogue-photos'), ''],
            $changed => ['changed', __('Changed', 'catalogue-photos'), $current === 'published'
                ? __('Replacement live on the storefront.', 'catalogue-photos')
                : __('The original is back on the storefront.', 'catalogue-photos')],
            $current === 'published' => ['neutral', __('Replacement live', 'catalogue-photos'), ''],
            $current === 'original' => ['changed', __('Original selected', 'catalogue-photos'), ''],
            $jobStatus === 'running', $current === 'processing' && $jobStatus !== 'queued' => ['active', __('Processing', 'catalogue-photos'), ''],
            $jobStatus === 'queued' => ['active', __('Queued', 'catalogue-photos'), ''],
            $current === 'draft' => ['ready', __('Ready to review', 'catalogue-photos'), ''],
            $jobStatus === 'canceled' => ['neutral', __('Cancelled', 'catalogue-photos'), ''],
            $error !== '', $jobStatus === 'failed' => ['failed', __('Failed', 'catalogue-photos'), $error],
            !empty($item['skipped']) => ['neutral', __('Skipped', 'catalogue-photos'), __('The recommendation changed before processing.', 'catalogue-photos')],
            $current === 'missing' => ['waiting', __('Needs a source photo', 'catalogue-photos'), ''],
            empty($item) && (in_array($original, $excluded, true) || ($original !== '' && $codes && !in_array($original, $codes, true))) =>
                ['neutral', __('Skipped', 'catalogue-photos'), __('Outside the batch filters.', 'catalogue-photos')],
            !empty($item) && $jobStatus === '' && $batch['phase'] !== 'stopped' => ['active', __('Waiting to queue', 'catalogue-photos'), ''],
            empty($item) && $original === 'cutout' && $batch['missing_processor'] && in_array($batch['mode'], ['recommended', 'cleanup'], true) =>
                ['waiting', __('Skipped', 'catalogue-photos'), __('Background removal was unavailable when this batch scanned the photo.', 'catalogue-photos')],
            in_array($current, ['generate', 'scene'], true) => ['waiting', __('Needs manual review', 'catalogue-photos'), ''],
            $current === 'keep' => ['neutral', __('No change suggested', 'catalogue-photos'), ''],
            default => ['neutral', __('No job queued', 'catalogue-photos'), ''],
        };
    }

    public static function navigation(string $id, int $product, int $photo): ?array
    {
        $batch = $id !== '' ? Batches::get() : null;
        if (($batch['id'] ?? null) !== $id) {
            return null;
        }

        $targets = self::targets($batch);
        $photos = array_values(array_filter($targets, static fn (array $row): bool => $row['photo'] !== 0));
        foreach ($targets as $index => $row) {
            if ($row['product'] !== $product || $row['photo'] !== $photo) {
                continue;
            }
            $position = array_search($row, $photos, true);
            if ($position === false) {
                break;
            }
            return [
                'back' => Admin::url(['tab' => 'batches', 'pg' => intdiv($index, self::PER_PAGE) + 1]) . '#catalog-batch-photos',
                'previous' => self::adjacent($id, $photos, $position, -1),
                'next' => self::adjacent($id, $photos, $position, 1),
                'position' => $position + 1, 'total' => count($photos),
            ];
        }

        return null;
    }

    private static function adjacent(string $id, array $photos, int $position, int $direction): string
    {
        for ($offset = $position + $direction; isset($photos[$offset]); $offset += $direction) {
            $row = $photos[$offset];
            if (isset(Media::originals($row['product'])[$row['photo']])) {
                return self::photoUrl($id, $row);
            }
        }

        return '';
    }

    private static function photoUrl(string $id, array $row): string
    {
        return Admin::url(['product' => $row['product'], 'photo' => $row['photo'], 'batch' => $id]);
    }
}
