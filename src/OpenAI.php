<?php

namespace CataloguePhotos;

use WP_Error;

final class OpenAI
{
    public const MODEL = 'gpt-image-2.5-sunburst-2026-09-08';
    public const RESERVATION = 250_000; // USD millionths, reserved before admitting one request.
    public const BILLING_URL = 'https://platform.openai.com/settings/organization/billing/overview';
    private const BASE = 'https://api.openai.com/v1';
    private const GENERATION_TIMEOUT = 220;
    // A 1536 × 1536 RGBA image can take around 9 MiB before PNG compression.
    private const MAX_PROVIDER_DRAFT = 10 * MB_IN_BYTES;

    public static function models(): array
    {
        return [
            self::MODEL => 'GPT Image 2.5 Sunburst',
            'gpt-image-2.5-flare-2026-09-08' => 'GPT Image 2.5 Flare',
            'gpt-image-2.6-sunburst' => 'GPT Image 2.6 Sunburst',
            'gpt-image-2.6-flare' => 'GPT Image 2.6 Flare',
        ];
    }

    public static function prompt(string $direction, ?string $profile = null): string
    {
        return StudioStyle::prompt($direction, $profile ?? Jobs::settings()['studio_profile']);
    }

    public static function studioPrompt(array $settings): string
    {
        return StudioStyle::prompt($settings['direction'], $settings['studio_profile'],
            $settings['studio_document'], $settings['background_color']);
    }

    public static function cutoutPrompt(?string $profile = null): string
    {
        if (($profile ?? Jobs::settings()['studio_profile']) === StudioStyle::BAKERY_PROFILE) {
            return 'Remove the surrounding background from this Golden Harvest bakery photo and return a transparent PNG. Keep the product at its original angle with every visible piece, decoration, liner and package intact. Preserve pale edges, cream, icing, powdered sugar, crumbs, seeds, wrappers and legible labels. Keep opaque food and paper opaque and retain the original transparency of clear packaging. Leave space around the whole subject. Omit added garnishes, props, shadows, text and inferred product details.';
        }

        return 'Remove the background from this reference photo and return a transparent PNG. Preserve the subject as shown, including its angle, colour, shape, labels, buttons, display readings and visible accessories. Keep the entire visible subject within the frame with space around its edges. Do not redraw, restyle, invent missing parts, add props, add shadows, or add any text. Where the photo demonstrates a product being worn or used, preserve the visible context needed to show how it is used.';
    }

    public static function connection(array $settings): array
    {
        $sealed = $settings['key'] ?? '';
        $key = $sealed !== '' ? self::unseal($sealed) : (
            defined('CATALOGUE_PHOTOS_OPENAI_API_KEY') ? CATALOGUE_PHOTOS_OPENAI_API_KEY : (
                defined('SIDROC_OPENAI_API_KEY') ? SIDROC_OPENAI_API_KEY : (getenv('CATALOGUE_PHOTOS_OPENAI_API_KEY') ?: getenv('SIDROC_OPENAI_API_KEY'))
            )
        );
        $key = trim((string) $key);
        $project = $settings['project'] ?? '';

        return [
            'key' => $key,
            'project' => $project,
            'label' => ($settings['account'] ?? '') ?: __('OpenAI project', 'catalogue-photos'),
            'ref' => $key !== '' ? hash_hmac('sha256', $project . '|' . $key, wp_salt('auth')) : '',
        ];
    }

    public static function seal(string $key): string|WP_Error
    {
        $authSecret = defined('AUTH_KEY') ? AUTH_KEY : '';
        if (!function_exists('sodium_crypto_secretbox') || strlen($authSecret) < 32 || $authSecret === 'put your unique phrase here') {
            return new WP_Error('no_encryption', __('Server encryption is unavailable. Set CATALOGUE_PHOTOS_OPENAI_API_KEY in your private server configuration.', 'catalogue-photos'));
        }

        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce . sodium_crypto_secretbox($key, $nonce, self::encryptionKey()));
    }

    private static function unseal(string $sealed): string
    {
        $bytes = base64_decode($sealed, true);
        if (!function_exists('sodium_crypto_secretbox_open') || $bytes === false
            || strlen($bytes) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return '';
        }

        $nonce = substr($bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return (string) sodium_crypto_secretbox_open(substr($bytes, strlen($nonce)), $nonce, self::encryptionKey());
    }

    private static function encryptionKey(): string
    {
        return hash_hmac('sha256', 'sidroc-catalog-photo-connection', wp_salt('auth'), true);
    }

    private static function headers(array $connection): array
    {
        $headers = ['Authorization' => 'Bearer ' . $connection['key']];
        if ($connection['project'] !== '') {
            $headers['OpenAI-Project'] = $connection['project'];
        }

        return $headers;
    }

    public static function verify(array $connection, string $model): true|WP_Error
    {
        $response = wp_remote_get(self::BASE . '/models/' . rawurlencode($model), [
            'headers' => self::headers($connection), 'redirection' => 0, 'timeout' => 12, 'limit_response_size' => 8192,
        ]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return new WP_Error('connection_failed', __('Could not verify this key. Check the project ID, model access, and Models read permission.', 'catalogue-photos'));
        }

        return true;
    }

    public static function generate(array $source, string $prompt, array $connection, string $model, int $jobId = 0): array|WP_Error
    {
        // Existing studio and cutout jobs store plain prompts and produce transparent images.
        $background = 'transparent';
        if (str_starts_with($prompt, '{')) {
            $request = json_decode($prompt, true);
            if (!is_string($request['prompt'] ?? null) || !StudioStyle::validBackground($request['background'] ?? null)) {
                return new WP_Error('studio_request', __('The saved studio request could not be read.', 'catalogue-photos'), ['charged' => false]);
            }
            $prompt = $request['prompt'];
            $background = $request['background'];
        }
        if (!function_exists('imagecreatefromstring')) {
            return new WP_Error('openai_gd_unavailable', __('PHP GD is required to process studio drafts.', 'catalogue-photos'), ['charged' => false]);
        }

        $image = file_get_contents($source['path']);
        // Scaled sources have a separate job identity that also includes the original's fingerprint.
        $fileDigest = $source['scaled_digest'] ?? $source['digest'];
        if ($image === false || hash('sha256', $image) !== $fileDigest) {
            return new WP_Error('source_changed', __('The source photo changed before generation.', 'catalogue-photos'), ['charged' => false]);
        }

        $fields = [
            'model' => $model, 'prompt' => $prompt, 'size' => '1536x1536', 'quality' => 'medium',
            'background' => 'transparent', 'output_format' => 'png', 'n' => '1',
        ];
        $boundary = 'sidroc-' . wp_generate_password(32, false);
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
        }
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$source['mime']];
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"image[]\"; filename=\"reference.{$ext}\"\r\n"
            . "Content-Type: {$source['mime']}\r\n\r\n{$image}\r\n--{$boundary}--\r\n";
        unset($image);

        $responseLimit = 4 * intdiv(self::MAX_PROVIDER_DRAFT + 2, 3) + 16 * KB_IN_BYTES;
        $clientId = wp_generate_uuid4();
        Diagnostics::record($jobId, 'request', ['client_id' => $clientId, 'timeout_seconds' => self::GENERATION_TIMEOUT]);
        $started = hrtime(true);
        $response = wp_remote_post(self::BASE . '/images/edits', [
            'headers' => self::headers($connection) + [
                'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
                'X-Client-Request-Id' => $clientId,
            ],
            'body' => $body,
            'timeout' => self::GENERATION_TIMEOUT,
            'redirection' => 0,
            'limit_response_size' => $responseLimit,
        ]);
        $elapsed = (int) round((hrtime(true) - $started) / 1_000_000);
        unset($body);
        if (is_wp_error($response)) {
            $message = $response->get_error_message();
            preg_match('/\bcURL error (\d+)\b/i', $message, $matches);
            $curlCode = isset($matches[1]) ? (int) $matches[1] : null;
            $timedOut = $curlCode === 28 || preg_match('/\btimed? ?out\b|\btimeout\b/i', $message);
            Diagnostics::record($jobId, 'transport_error', [
                'elapsed_ms' => $elapsed, 'curl_code' => $curlCode,
                'error_code' => $timedOut ? 'request_timeout' : $response->get_error_code(),
            ]);

            return new WP_Error('openai_unconfirmed', $timedOut
                ? __('The connection timed out waiting for OpenAI. Check usage before retrying.', 'catalogue-photos')
                : __('The OpenAI response could not be confirmed. Check usage before retrying.', 'catalogue-photos'));
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $requestId = sanitize_text_field((string) wp_remote_retrieve_header($response, 'x-request-id'));
        $raw = wp_remote_retrieve_body($response);
        $providerTime = (string) wp_remote_retrieve_header($response, 'openai-processing-ms');
        Diagnostics::record($jobId, 'response', [
            'elapsed_ms' => $elapsed, 'http_status' => $status, 'request_id' => $requestId,
            'response_bytes' => strlen($raw), 'provider_ms' => ctype_digit($providerTime) ? (int) $providerTime : null,
        ]);
        $data = json_decode($raw, true);
        if ($status !== 200) {
            $code = $data['error']['code'] ?? '';
            $code = is_string($code) && preg_match('/^[a-z0-9_]{1,80}$/D', $code) ? $code : 'openai_request_failed';
            $billing = in_array($code, ['credit_balance_exhausted', 'insufficient_quota', 'organization_spend_limit_exceeded', 'project_spend_limit_exceeded'], true);
            $message = match (true) {
                $billing => __('OpenAI stopped requests for this project. Check credits or its spend limit before resuming.', 'catalogue-photos'),
                $code === 'moderation_blocked' => __('OpenAI blocked this studio request during moderation. Open Diagnostics for the request ID.', 'catalogue-photos'),
                default => sprintf(__('OpenAI returned HTTP %1$d (%2$s).', 'catalogue-photos'), $status, $code),
            };

            return new WP_Error($code, $message, [
                'charged' => $status < 400 || $status >= 500,
                'pause' => $billing || in_array($status, [401, 403], true),
                'request_id' => $requestId,
            ]);
        }

        if (!is_array($data)) {
            $truncated = strlen($raw) >= $responseLimit
                || (int) wp_remote_retrieve_header($response, 'content-length') > strlen($raw);
            $message = $truncated
                ? __('The OpenAI image response was cut off before it could be read.', 'catalogue-photos')
                : __('OpenAI returned a response that could not be read.', 'catalogue-photos');

            return new WP_Error('openai_invalid_response', $message, ['request_id' => $requestId]);
        }
        Diagnostics::record($jobId, 'validating');
        unset($raw, $response);
        $cost = self::estimatedCost($data['usage'] ?? null);
        $metadata = ['cost' => $cost, 'request_id' => $requestId];
        $encoded = $data['data'][0]['b64_json'] ?? null;
        unset($data);
        $bytes = is_string($encoded) ? base64_decode($encoded, true) : false;
        unset($encoded);
        if (!$bytes) {
            return new WP_Error('openai_missing_draft', __('OpenAI returned no readable image data.', 'catalogue-photos'), $metadata);
        }
        if (strlen($bytes) > self::MAX_PROVIDER_DRAFT) {
            return new WP_Error('openai_draft_size', __('The image returned by OpenAI exceeds the download size limit.', 'catalogue-photos'), $metadata);
        }
        if (!in_array(@getimagesizefromstring($bytes)['mime'] ?? '', ['image/png', 'image/webp'], true)) {
            return new WP_Error('openai_invalid_draft', __('OpenAI returned an invalid or unsupported image file.', 'catalogue-photos'), $metadata);
        }
        if (!Cutouts::hasTransparency($bytes)) {
            return new WP_Error('openai_missing_transparency', __('The OpenAI image did not contain a usable subject on a transparent background.', 'catalogue-photos'), $metadata);
        }

        if (StudioStyle::appliesTo($prompt)) {
            $bytes = StudioStyle::export($bytes, $background);
            if (is_wp_error($bytes)) {
                $bytes->add_data(['cost' => $cost, 'request_id' => $requestId]);

                return $bytes;
            }
        }

        return ['bytes' => $bytes, 'cost' => $cost, 'request_id' => $requestId];
    }

    private static function estimatedCost(mixed $usage): ?int
    {
        $input = $usage['input_tokens_details'] ?? [];
        if (!isset($input['image_tokens'], $input['text_tokens'], $usage['output_tokens'])) {
            return null;
        }

        // All supported Sunburst and Flare models share these standard rates in USD millionths.
        return 8 * (int) $input['image_tokens'] + 5 * (int) $input['text_tokens'] + 30 * (int) $usage['output_tokens'];
    }
}
