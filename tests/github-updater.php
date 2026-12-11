<?php
// Run with php tests/github-updater.php. Uses fixture responses and a temporary ZIP payload.
use CataloguePhotos\Support\GitHubPluginUpdater;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/src/Support/GitHubPluginUpdater.php';

class WP_Error { public function __construct(public $code, public $message) {} }
function __(string $message, string $domain): string { return $message; }
function is_wp_error($input): bool { return $input instanceof WP_Error; }
function plugin_basename(string $file): string { return basename(dirname($file)) . '/' . basename($file); }
function wp_parse_url(string $url) { return parse_url($url); }
function wp_tempnam(string $unused): string { return tempnam(sys_get_temp_dir(), 'catalogue-updater-'); }
function wp_delete_file(string $file) { unlink($file); }
function wp_remote_retrieve_header(array $response, string $key) { return $response['headers'][$key] ?? ''; }
function wp_remote_retrieve_response_code(array $response): int { return $response['code']; }
function wp_remote_retrieve_body(array $response): string { return $response['body'] ?? ''; }
function expect(bool $result, string $description): void {
    if (!$result) {
        throw new RuntimeException($description);
    }
}
function wp_safe_remote_get(string $url, array $args): array {
    global $responses, $expectedAuthorization;
    $next = array_shift($responses);
    expect(is_array($next) && $next['url'] === $url, 'Unexpected destination');
    expect($args['redirection'] === 0, 'HTTP transport must not forward credentials on redirects');
    $auth = $args['headers']['Authorization'] ?? '';
    expect($auth === (str_starts_with($url, 'https://api.github.com/') ? $expectedAuthorization : ''), 'Incorrect token scope');
    if (!empty($args['stream'])) {
        file_put_contents($args['filename'], $next['body'] ?? '');
    }
    return $next;
}

putenv('CATALOGUE_PHOTOS_GITHUB_TOKEN');
$expectedAuthorization = '';
$repo = 'https://github.com/ATX-Digital/catalogue-photos';
$api = 'https://api.github.com/repos/ATX-Digital/catalogue-photos/releases';
$payload = "PK\x03\x04Update fixture";
$asset = ['name' => 'catalogue-photos.zip', 'state' => 'uploaded', 'id' => 72, 'size' => strlen($payload),
    'digest' => 'sha256:' . hash('sha256', $payload)];
$release = ['tag_name' => 'v1.1.1', 'draft' => false, 'prerelease' => false, 'assets' => [$asset]];
$updater = new GitHubPluginUpdater('/wordpress/plugins/catalogue-photos/catalogue-photos.php');
$file = 'catalogue-photos/catalogue-photos.php';
$plugin = ['UpdateURI' => $repo];
$extra = ['plugin' => $file, 'type' => 'plugin', 'action' => 'update'];
$meta = ['url' => $api . '/assets/72', 'body' => json_encode($asset), 'code' => 200];
$cdn = 'https://release-assets.githubusercontent.com/fixtures/object?temporary-signature=x';
$repoRoute = $api . '/latest';

// A fresh public installation uses the release check and complete download with no token configured.
$responses = [['url' => $repoRoute, 'code' => 200, 'body' => json_encode($release)]];
$publicUpdate = $updater->check(false, $plugin, $file);
expect($publicUpdate['version'] === '1.1.1' && $publicUpdate['package'] === $meta['url'], 'Unauthenticated release check failed');
foreach ([
    [$meta, ['url' => $meta['url'], 'code' => 200, 'body' => $payload]],
    [$meta, ['url' => $meta['url'], 'code' => 302, 'headers' => ['location' => $cdn]],
        ['url' => $cdn, 'code' => 200, 'body' => $payload]],
] as $responses) {
    $filePath = $updater->download(false, $publicUpdate['package'], null, $extra);
    expect(is_string($filePath) && file_get_contents($filePath) === $payload, 'Unauthenticated asset download failed');
    unlink($filePath);
}
define('CATALOGUE_PHOTOS_GITHUB_TOKEN', 'fixture_read_only');
$expectedAuthorization = 'Bearer fixture_read_only';
$updater->check(false, $plugin, 'unrelated/plugin.php'); // Would fail the stub if it performed network I/O.
$updater->check(false, ['UpdateURI' => 'https://example.test/other'], $file);
$responses = [['url' => $repoRoute, 'code' => 200, 'body' => json_encode($release)]];
$update = $updater->check(false, $plugin, $file);
expect($update['version'] === '1.1.1' && $update['package'] === $meta['url'] && !str_contains(json_encode($update), 'fixture_read_only'), 'Invalid update record');
foreach (['prerelease' => true, 'draft' => true, 'tag_name' => 'unversioned', 'assets' => []] as $key => $value) {
    $responses = [['url' => $repoRoute, 'code' => 200, 'body' => json_encode(array_replace($release, [$key => $value]))]];
    expect($updater->check(false, $plugin, $file) === false, 'Invalid release should be ignored');
}
$responses = [['url' => $repoRoute, 'code' => 404]];
expect($updater->check(false, $plugin, $file) === false, 'Missing access must not report an update');
expect($updater->download(false, 'https://example.test/update.zip', null, $extra) === false, 'Should ignore unrelated URLs');
expect($updater->download(false, $meta['url'], null, ['plugin' => 'unrelated/plugin.php']) === false, 'Should ignore unrelated plugins');

$direct = ['url' => $meta['url'], 'code' => 200, 'body' => $payload];
$redirect = ['url' => $meta['url'], 'code' => 302, 'headers' => ['location' => $cdn]];
$cdnFile = ['url' => $cdn, 'code' => 200, 'body' => $payload];
foreach ([[$meta, $direct], [$meta, $redirect, $cdnFile]] as $responses) {
    $zip = $updater->download(false, $meta['url'], null, $extra);
    expect(is_string($zip) && file_get_contents($zip) === $payload, 'Could not download verified package');
    unlink($zip);
}
foreach ([
    [$meta, array_replace($direct, ['body' => str_repeat('x', strlen($payload))])],
    [$meta, array_replace($redirect, ['headers' => ['location' => 'https://example.test/file']])],
    [$meta, array_replace($redirect, ['headers' => ['location' => 'https://github.com@release-assets.githubusercontent.com/file']])],
    [array_replace($meta, ['body' => json_encode(array_replace($asset, ['name' => 'other.zip']))])],
] as $responses) {
    expect(is_wp_error($updater->download(false, $meta['url'], null, $extra)), 'Invalid release package must fail');
}
echo "GitHub update metadata, asset verification, public/private downloads, and redirect checks passed.\n";
