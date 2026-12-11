<?php

// Run with wp eval-file on a disposable install, like published-draft-storage.php.
use CataloguePhotos\Admin;
use CataloguePhotos\Jobs;
use CataloguePhotos\OpenAI;
use CataloguePhotos\StudioDocument;

if (PHP_SAPI !== 'cli' || !defined('WP_CLI') || !WP_CLI || !defined('CATALOGUE_PHOTOS_TEST_INSTALL') || CATALOGUE_PHOTOS_TEST_INSTALL !== true) {
    exit(1);
}
foreach (['StudioStyle', 'StudioDocument', 'OpenAI', 'Jobs', 'Admin'] as $class) {
    require_once WP_PLUGIN_DIR . "/catalogue-photos/src/{$class}.php";
}
require_once ABSPATH . 'wp-admin/includes/file.php';
$check = static function (bool $ok, string $reason): void {
    if (!$ok) {
        throw new RuntimeException($reason);
    }
};
$save = new ReflectionMethod(Admin::class, 'savePreferences');
$read = new ReflectionMethod(StudioDocument::class, 'read');
$path = wp_tempnam('studio-guide-test');
$previous = get_option(Jobs::OPTIONS, null);
try {
    file_put_contents($path, "\xEF\xBB\xBF# Bakery\r\nPreserve café labels & colours.\r\n");
    $guide = $read->invoke(null, $path, 'bakery.md');
    $check($guide === ['studio_document' => "# Bakery\nPreserve café labels & colours.", 'studio_document_name' => 'bakery.md'], 'Markdown import should preserve normalized plain text.');
    $check(is_wp_error(StudioDocument::upload(['error' => UPLOAD_ERR_OK, 'tmp_name' => $path, 'name' => 'guide.txt'])), 'Only a genuine HTTP file upload is accepted.');
    file_put_contents($path, "binary\0data");
    $check(is_wp_error($read->invoke(null, $path, 'guide.txt')), 'Binary text must be rejected.');
    file_put_contents($path, str_repeat('a', StudioDocument::MAX_CHARACTERS + 1));
    $check(is_wp_error($read->invoke(null, $path, 'guide.txt')), 'Overlong instructions must be rejected.');
    if (class_exists(ZipArchive::class) && class_exists(DOMDocument::class)) {
        $word = static function (string $xml) use ($path): void {
            $archive = new ZipArchive();
            if ($archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not write Word fixture.');
            }
            $archive->addFromString('word/document.xml', $xml);
            $archive->close();
            clearstatcache(true, $path);
        };
        $body = '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Keep</w:t><w:tab/><w:t>icing</w:t></w:r></w:p><w:p><w:r><w:t>Second line</w:t></w:r></w:p></w:body></w:document>';
        $word($body);
        $check(($read->invoke(null, $path, 'guide.docx')['studio_document'] ?? '') === "Keep\ticing\nSecond line", 'Word import should preserve paragraph and run boundaries.');
        $word('<!DOCTYPE root []>' . $body);
        $check(is_wp_error($read->invoke(null, $path, 'guide.docx')), 'Word import must reject document type declarations.');
    }

    // Seed saved guidance and a legacy setting as if this site had an existing profile.
    update_option(Jobs::OPTIONS, $guide + ['studio_profile' => 'golden-harvest', 'automation' => 'off', 'local_extension_setting' => 'retained'], false);
    $form = ['daily' => '2.00', 'monthly' => '10.00', 'quota' => '3', 'background_color' => '#A3B4C5', 'direction' => 'Soft light'];
    $check($save->invoke(null, $form) === true, 'Valid settings must save.');
    $settings = Jobs::settings();
    $check(get_option(Jobs::OPTIONS)['background_color'] === '#a3b4c5' && $settings['local_extension_setting'] === 'retained', 'Colour should be persisted without losing existing settings.');
    $check($settings['studio_profile'] === 'golden-harvest' && str_contains(OpenAI::studioPrompt($settings), $guide['studio_document']), 'A normal save should preserve the profile and guide in the effective prompt.');
    $invalid = ['background_color' => 'wrong'] + $form;
    $check(is_wp_error($save->invoke(null, $invalid)) && Jobs::settings() === $settings, 'An invalid colour must leave settings intact.');
    $check(is_wp_error($save->invoke(null, $form, ['error' => UPLOAD_ERR_PARTIAL])) && Jobs::settings() === $settings, 'An incomplete replacement must preserve the saved document.');
    $check($save->invoke(null, ['transparent_background' => '1', 'remove_studio_document' => '1'] + $form) === true, 'Explicit removal and transparency should save.');
    $settings = Jobs::settings();
    $check($settings['studio_document'] === '' && $settings['studio_document_name'] === '' && $settings['background_color'] === 'transparent', 'Removal must clear both fields and preserve transparent selection.');
} finally {
    if ($previous === null) {
        delete_option(Jobs::OPTIONS);
    } else {
        update_option(Jobs::OPTIONS, $previous, false);
    }
    if ($path && is_file($path)) {
        unlink($path);
    }
}

WP_CLI::success('Studio settings and guide import regressions passed.');
