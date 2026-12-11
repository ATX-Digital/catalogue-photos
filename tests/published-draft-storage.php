<?php

// Use wp eval-file on a disposable install with CATALOGUE_PHOTOS_TEST_INSTALL set to true.
use CataloguePhotos\Jobs;
use CataloguePhotos\Media;

if (PHP_SAPI !== 'cli' || !defined('WP_CLI') || !WP_CLI || !defined('CATALOGUE_PHOTOS_TEST_INSTALL') || CATALOGUE_PHOTOS_TEST_INSTALL !== true) {
    exit(1);
}
foreach (['Cutouts', 'Media', 'Jobs'] as $class) {
    require_once WP_PLUGIN_DIR . "/catalogue-photos/src/{$class}.php";
}

$check = static function (bool $ok, string $reason): void {
    if (!$ok) {
        throw new RuntimeException($reason);
    }
};
$check(Jobs::install(), 'Could not create the fixture jobs table.');
$original = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC');
$draft = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGNgYPgPAAEDAQAIicLsAAAAAElFTkSuQmCC');
$upload = wp_upload_bits('fixture-original.png', null, $original);
$check(!$upload['error'], 'Could not write the fixture source.');
$source = wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => 'Fixture'], $upload['file'], 0, true);
$check(is_int($source) && $source > 0, 'Could not create the fixture attachment.');

global $wpdb;
$jobs = [];
$create = static function (string $bytes, int $published = 0) use ($wpdb, $check, $source, $original, &$jobs): int {
    $result = $wpdb->insert(Jobs::table(), [
        'attachment_id' => $source, 'source_hash' => hash('sha256', $original), 'operation' => 'resize',
        'status' => 'review', 'draft' => $bytes, 'published_id' => $published, 'product_id' => 1,
        'recipe_hash' => '', 'prompt' => '', 'billing_day' => '2000-01-01', 'requested_by' => 1, 'created' => time(),
    ]);
    $check($result === 1, 'Could not create the fixture job.');
    $jobs[] = (int) $wpdb->insert_id;
    return (int) $wpdb->insert_id;
};
$stored = static fn (int $id): ?string => $wpdb->get_var($wpdb->prepare('SELECT draft FROM ' . Jobs::table() . ' WHERE id = %d', $id));

try {
    $pending = $create($draft);
    $id = $create($draft);
    $check($stored($pending) === $draft && Jobs::draft($pending) === $draft, 'Unapproved drafts must remain reviewable from their saved bytes.');

    // Fail the selection write after the attachment is saved. A retry should reuse that attachment.
    $rejectSelection = static fn ($value, $object, $key) => $object === $source && $key === '_sidroc_catalog_photo_selection' ? false : $value;
    add_filter('update_post_metadata', $rejectSelection, 10, 3);
    try {
        $check(is_wp_error(Jobs::approve($source, $id)), 'A selection write failure should fail approval.');
    } finally {
        remove_filter('update_post_metadata', $rejectSelection, 10);
    }
    $published = (int) Jobs::get($id)['published_id'];
    $check($published > 0 && $stored($id) === $draft, 'Failed approval should retain the draft and the new attachment for retry.');
    $check(Jobs::approve($source, $id) === true, 'Retry should complete approval.');
    $check((int) Jobs::get($id)['published_id'] === $published && Media::selection($source) === $published, 'Retry should select the existing published attachment.');
    $check($stored($id) === null && Jobs::draft($id) === $draft, 'Approved preview should return the original image bytes with a NULL database draft.');

    $file = get_attached_file($published);
    $scaled = dirname($file) . '/' . wp_unique_filename(dirname($file), 'fixture-scaled.png');
    $check(file_put_contents($scaled, $original) === strlen($original), 'Could not create the scaled fixture.');
    $metadata = wp_get_attachment_metadata($published);
    update_attached_file($published, $scaled);
    $metadata['file'] = get_post_meta($published, '_wp_attached_file', true);
    $metadata['original_image'] = basename($file);
    wp_update_attachment_metadata($published, $metadata);
    $check(Jobs::draft($id) === $draft, 'WordPress image scaling should not change the stored preview bytes.');

    // Model an older approved job whose stored bytes differ from the current attachment.
    $legacy = $create($original, $published);
    $check(Jobs::draft($legacy) === $original && $stored($legacy) === $original, 'Legacy previews should retain and prefer their own saved bytes.');
    $check(Jobs::approve($source, $legacy) === true && $stored($legacy) === $original, 'A different published image must not replace the only copy of a legacy draft.');

    $check(Jobs::approve($source, $id) === true && (int) Jobs::get($id)['published_id'] === $published, 'A published-only job should support repeat approval.');
    wp_delete_attachment($published, true);
    $check(Jobs::draft($id) === '' && is_wp_error(Jobs::approve($source, $id)), 'Missing published media should fail without substituting the source.');
    $check($stored($pending) === $draft && Jobs::draft($legacy) === $original, 'Other pending and legacy bytes should survive another job’s approvals and missing media.');
    $check(Jobs::approve($source, $legacy) === true && (int) Jobs::get($legacy)['published_id'] !== $published, 'Legacy bytes should recover a missing published attachment.');
    $check($stored($legacy) === null && Jobs::draft($legacy) === $original, 'A successful legacy reapproval may release the exact duplicate after recovery.');
} finally {
    foreach ($jobs as $jobId) {
        $published = (int) Jobs::get($jobId)['published_id'];
        if ($published > 0) {
            wp_delete_attachment($published, true);
        }
        $wpdb->delete(Jobs::table(), ['id' => $jobId]);
    }
    wp_delete_attachment($source, true);
}

WP_CLI::success('Catalogue photo storage and approval regressions passed.');
