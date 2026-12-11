<?php

namespace CataloguePhotos\Support;

use WP_Error;

final class GitHubPluginUpdater
{
    private const REPO = 'https://github.com/ATX-Digital/catalogue-photos';
    private const API = 'https://api.github.com/repos/ATX-Digital/catalogue-photos/releases';
    private const SLUG = 'catalogue-photos';
    private const ASSET = 'catalogue-photos.zip';
    private const CHECK_ACTION = 'catalogue_photos_check_update';
    private const MAX_PACKAGE_BYTES = 16 * 1024 * 1024;

    private readonly string $basename;

    public function __construct(private readonly string $pluginFile)
    {
        $this->basename = plugin_basename($pluginFile);
    }

    public function register(): void
    {
        add_filter('update_plugins_github.com', [$this, 'check'], 10, 3);
        add_filter('plugins_api', [$this, 'pluginInfo'], 20, 3);
        add_filter('upgrader_pre_download', [$this, 'download'], 10, 4);
        add_filter('plugin_action_links_' . $this->basename, [$this, 'actionLinks']);
        add_filter('network_admin_plugin_action_links_' . $this->basename, [$this, 'actionLinks']);
        add_action('admin_post_' . self::CHECK_ACTION, [$this, 'manualCheck']);
        add_action('admin_notices', [$this, 'notice']);
        add_action('network_admin_notices', [$this, 'notice']);
    }

    private static function apiHeaders(string $accept): array
    {
        $token = defined('CATALOGUE_PHOTOS_GITHUB_TOKEN') ? CATALOGUE_PHOTOS_GITHUB_TOKEN : getenv('CATALOGUE_PHOTOS_GITHUB_TOKEN');
        $headers = ['Accept' => $accept, 'User-Agent' => 'catalogue-photos-updater'];
        if (is_string($token) && preg_match('/^[A-Za-z0-9_.-]+$/D', $token)) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }
        return $headers;
    }

    private static function apiJson(string $url): ?array
    {
        $response = wp_safe_remote_get($url, [
            'headers' => self::apiHeaders('application/vnd.github+json'),
            'timeout' => 12, 'redirection' => 0, 'limit_response_size' => 512 * 1024,
        ]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }
        $json = json_decode(wp_remote_retrieve_body($response), true);
        return is_array($json) ? $json : null;
    }

    private function latest(): ?array
    {
        $release = self::apiJson(self::API . '/latest');
        if (!$release || !empty($release['draft']) || !empty($release['prerelease'])
            || !preg_match('/^v(\d+\.\d+\.\d+)$/D', $release['tag_name'] ?? '', $version)) {
            return null;
        }
        foreach ($release['assets'] ?? [] as $asset) {
            if (($asset['name'] ?? '') === self::ASSET && ($asset['state'] ?? '') === 'uploaded' && is_int($asset['id'] ?? null) && $asset['id'] > 0) {
                return [
                    'slug' => self::SLUG, 'version' => $version[1], 'url' => self::REPO . '/releases/tag/' . $version[0],
                    'package' => self::API . '/assets/' . $asset['id'], 'requires_php' => '8.2',
                ];
            }
        }
        return null;
    }

    public function check(mixed $result, array $plugin, string $file): mixed
    {
        if ($file !== $this->basename || ($plugin['UpdateURI'] ?? '') !== self::REPO) {
            return $result;
        }
        return $this->latest() ?? $result;
    }

    public function pluginInfo(mixed $result, string $action, object $args): mixed
    {
        if ($action !== 'plugin_information' || ($args->slug ?? '') !== self::SLUG) {
            return $result;
        }
        $release = $this->latest();
        if (!$release) {
            return new WP_Error('catalogue_photos_release', __('Could not read the GitHub release. Check GitHub access. A private repository also needs a read-only token.', 'catalogue-photos'));
        }
        return (object) [
            'name' => 'Catalogue Photos for WooCommerce', 'slug' => self::SLUG, 'version' => $release['version'],
            'author' => 'ATX Digital', 'homepage' => self::REPO, 'requires' => '6.5', 'requires_php' => '8.2',
            'download_link' => $release['package'],
            'sections' => ['description' => __('Review, generate and publish WooCommerce catalogue photos.', 'catalogue-photos'),
                'changelog' => '<a href="' . esc_url($release['url']) . '">' . esc_html__('View release notes on GitHub', 'catalogue-photos') . '</a>'],
        ];
    }

    public function actionLinks(array $links): array
    {
        if (current_user_can('update_plugins')) {
            $url = wp_nonce_url(admin_url('admin-post.php?action=' . self::CHECK_ACTION), self::CHECK_ACTION);
            $links['catalogue_photos_check'] = '<a href="' . esc_url($url) . '">' . esc_html__('Check for updates', 'catalogue-photos') . '</a>';
        }
        return $links;
    }

    public function manualCheck(): void
    {
        if (!current_user_can('update_plugins')) {
            wp_die(esc_html__('You do not have permission to update plugins.', 'catalogue-photos'));
        }
        check_admin_referer(self::CHECK_ACTION);
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $release = $this->latest();
        $status = 'error';
        if ($release) {
            $current = get_plugin_data($this->pluginFile, false, false)['Version'];
            $updates = get_site_transient('update_plugins') ?: new \stdClass();
            $available = version_compare($release['version'], $current, '>');
            $status = $available ? 'available' : 'current';
            unset($updates->response[$this->basename], $updates->no_update[$this->basename]);
            $bucket = $available ? 'response' : 'no_update';
            $updates->checked[$this->basename] = $current;
            $updates->{$bucket}[$this->basename] = (object) ($release + [
                'plugin' => $this->basename, 'id' => self::REPO, 'new_version' => $release['version'],
            ]);
            set_site_transient('update_plugins', $updates);
        }
        wp_safe_redirect(add_query_arg('catalogue_photos_update', $status, network_admin_url('plugins.php')));
        exit;
    }

    public function notice(): void
    {
        if (!current_user_can('update_plugins') || !isset($_GET['catalogue_photos_update'])) {
            return;
        }
        $messages = [
            'error' => __('Could not check Catalogue Photos updates. Check GitHub access. A private repository also needs a read-only token.', 'catalogue-photos'),
            'current' => __('Catalogue Photos is up to date.', 'catalogue-photos'),
            'available' => __('A Catalogue Photos update is available.', 'catalogue-photos'),
        ];
        $status = sanitize_key(wp_unslash($_GET['catalogue_photos_update']));
        if (isset($messages[$status])) {
            printf('<div class="notice %s is-dismissible"><p>%s</p></div>', $status === 'error' ? 'notice-error' : 'notice-success', esc_html($messages[$status]));
        }
    }

    private static function isDownloadHost(string $url): bool
    {
        $parts = wp_parse_url($url);
        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && !isset($parts['user']) && !isset($parts['pass'])
            && !isset($parts['port']) && in_array($parts['host'] ?? '', ['release-assets.githubusercontent.com', 'objects.githubusercontent.com'], true);
    }

    public function download(mixed $reply, string $package, mixed $upgrader, array $extra): mixed
    {
        if ($reply !== false || ($extra['plugin'] ?? '') !== $this->basename
            || !preg_match('~^' . preg_quote(self::API . '/assets/', '~') . '([1-9][0-9]*)$~D', $package, $match)) {
            return $reply;
        }

        // Pin both the filename and digest to metadata from this repository's asset API.
        $asset = self::apiJson($package);
        if (($asset['name'] ?? '') !== self::ASSET || (string) ($asset['id'] ?? '') !== $match[1]
            || ($asset['state'] ?? '') !== 'uploaded' || ($asset['size'] ?? 0) < 1 || $asset['size'] > self::MAX_PACKAGE_BYTES
            || !preg_match('/^sha256:([a-f0-9]{64})$/D', $asset['digest'] ?? '', $digest)) {
            return new WP_Error('catalogue_photos_asset', __('Could not verify the GitHub release asset. Check GitHub access and try again.', 'catalogue-photos'));
        }
        $file = wp_tempnam(self::ASSET);
        if (!$file) {
            return new WP_Error('catalogue_photos_temp', __('Could not create a temporary update file.', 'catalogue-photos'));
        }
        $args = ['timeout' => 60, 'redirection' => 0, 'stream' => true, 'filename' => $file, 'limit_response_size' => $asset['size'] + 1];
        $response = wp_safe_remote_get($package, $args + ['headers' => self::apiHeaders('application/octet-stream')]);
        if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 302) {
            // The signed CDN URL works without credentials. Disable redirect-following on both hops.
            $location = wp_remote_retrieve_header($response, 'location');
            $response = is_string($location) && self::isDownloadHost($location) ? wp_safe_remote_get($location, $args) : null;
        }
        clearstatcache(true, $file);
        if (!$response || is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200
            || filesize($file) !== $asset['size'] || hash_file('sha256', $file) !== $digest[1]) {
            wp_delete_file($file);
            return new WP_Error('catalogue_photos_download', __('The GitHub update download could not be verified.', 'catalogue-photos'));
        }
        return $file;
    }
}
