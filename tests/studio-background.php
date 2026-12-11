<?php
// Run with php tests/studio-background.php. The image provider is replaced with a local PNG fixture.
use CataloguePhotos\Jobs;
use CataloguePhotos\OpenAI;
use CataloguePhotos\StudioStyle;

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    exit(1);
}
define('KB_IN_BYTES', 1024);
define('MB_IN_BYTES', 1024 * KB_IN_BYTES);
foreach (['Media', 'Cutouts', 'Diagnostics', 'StudioStyle', 'Jobs', 'OpenAI'] as $class) {
    require_once __DIR__ . "/../src/{$class}.php";
}

class WP_Error {
    public function __construct(public string $code, public string $message, public array $data = []) {}
}
function is_wp_error($result) { return $result instanceof WP_Error; }
function __($message, $domain) { return $message; }
function get_option($name, $fallback) { return $GLOBALS['stored_settings'] ?? $fallback; }
function apply_filters($name, $defaults) { return ($GLOBALS['site_defaults'] ?? []) + $defaults; }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function wp_generate_password($length, $special) { return str_repeat('a', $length); }
function wp_generate_uuid4() { return 'fixture-request'; }
function wp_remote_retrieve_response_code($response) { return 200; }
function wp_remote_retrieve_header($response, $header) { return ''; }
function wp_remote_retrieve_body($response) { return $response['body']; }
function sanitize_text_field($value) { return $value; }
function wp_remote_post($url, $args) {
    check(str_contains($args['body'], "name=\"prompt\"\r\n\r\n" . $GLOBALS['expected_prompt'] . "\r\n"), 'Provider receives the queued instructions');
    check(str_contains($args['body'], "name=\"background\"\r\n\r\ntransparent\r\n"), 'Provider is asked for a transparent foreground');
    return ['body' => json_encode(['data' => [['b64_json' => base64_encode($GLOBALS['fixture_png'])]]])];
}
function check(bool $ok, string $test) {
    if (!$ok) { throw new RuntimeException($test); }
}

$fresh = Jobs::settings();
check($fresh['studio_profile'] === 'standard' && $fresh['background_color'] === '#ffffff', 'Default to a neutral profile and white');
$GLOBALS['site_defaults'] = ['studio_profile' => 'golden-harvest', 'background_color' => '#f6e5c9'];
$bakery = Jobs::settings();
check($bakery['studio_profile'] === 'golden-harvest' && $bakery['background_color'] === '#f6e5c9', 'Site defaults should apply before preferences have been saved');
$GLOBALS['stored_settings'] = ['background_color' => '#1234AB', 'studio_profile' => 'sidroc', 'studio_document' => 'Retain the white label.'];
$custom = Jobs::settings();
check($custom['background_color'] === '#1234ab' && $custom['studio_profile'] === 'sidroc', 'Saved preferences override site defaults');

$foreground = imagecreatetruecolor(20, 20);
imagealphablending($foreground, false);
imagesavealpha($foreground, true);
imagefill($foreground, 0, 0, imagecolorallocatealpha($foreground, 0, 0, 0, 127));
imagefilledrectangle($foreground, 5, 5, 14, 14, imagecolorallocate($foreground, 255, 0, 0));
imagefilledrectangle($foreground, 7, 7, 12, 12, imagecolorallocatealpha($foreground, 255, 0, 0, 63));
ob_start();
imagepng($foreground);
$GLOBALS['fixture_png'] = ob_get_clean();
$file = tempnam(sys_get_temp_dir(), 'studio-foreground-');
try {
    file_put_contents($file, $GLOBALS['fixture_png']);
    $source = ['path' => $file, 'digest' => hash_file('sha256', $file), 'mime' => 'image/png'];
    $transparent = ['background_color' => 'transparent'] + $custom;
    foreach ([$fresh, $bakery, $custom, $transparent] as $settings) {
        $GLOBALS['expected_prompt'] = OpenAI::studioPrompt($settings);
        check(str_contains($GLOBALS['expected_prompt'], $settings['studio_document']), 'Reference guide included in queued instructions');
        $queued = StudioStyle::queuedPrompt($GLOBALS['expected_prompt'], $settings['background_color']);
        check(is_string($queued), 'Queue the request');
        if ($settings['background_color'] === 'transparent') {
            check($queued === $GLOBALS['expected_prompt'], 'Older plain-text jobs still request transparency');
        }
        // A different current setting must never change a queued job or its intended export.
        $GLOBALS['stored_settings'] = ['background_color' => '#888888', 'studio_document' => 'Different instructions'];
        $result = OpenAI::generate($source, $queued, ['key' => 'fixture', 'project' => ''], OpenAI::MODEL);
        check(is_array($result), 'Generate the framed export');
        $rendered = imagecreatefromstring($result['bytes']);
        check(imagesx($rendered) === 2000 && imagesy($rendered) === 2000, 'Studio framing is preserved');
        $corner = imagecolorat($rendered, 0, 0);
        $centre = imagecolorsforindex($rendered, imagecolorat($rendered, 1000, 1000));
        if ($settings['background_color'] === 'transparent') {
            check(($corner >> 24) === 127 && $centre['alpha'] === 63, 'Historical transparency survives export');
        } else {
            check($corner === hexdec(substr($settings['background_color'], 1)), 'The output PNG has the requested background pixels');
            check($centre['alpha'] === 0 && $centre['red'] >= 127 && $centre['green'] !== 0, 'Semitransparent subject blends onto the solid background');
        }
        check(imagecolorat($rendered, 151, 151) === 0xff0000, 'The scaled product remains opaque with balanced margins');
    }
} finally {
    unlink($file);
}
echo "Studio settings, queued requests, profile guidance, colours, transparency and framing passed.\n";
