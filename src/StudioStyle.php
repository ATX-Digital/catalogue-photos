<?php

namespace CataloguePhotos;

use GdImage;
use WP_Error;

final class StudioStyle
{
    public const CANVAS = 2000;
    public const COVERAGE = 85;
    public const DEFAULT_BACKGROUND = '#ffffff';
    public const BAKERY_PROFILE = 'golden-harvest';
    private const BAKERY_PREFIX = 'Create a Golden Harvest bakery catalogue photograph from this exact product photo.';
    private const SIDROC_PREFIX = 'Create a SiDROC studio packshot from this exact supplier photograph.';
    private const STANDARD_PREFIX = 'Create a studio catalogue image from this exact supplier photograph.';

    public static function profiles(): array
    {
        return [
            'standard' => __('Standard catalogue studio', 'catalogue-photos'),
            self::BAKERY_PROFILE => __('Golden Harvest bakery studio', 'catalogue-photos'),
            'sidroc' => __('SiDROC product studio', 'catalogue-photos'),
        ];
    }

    public static function prompt(string $direction, string $profile, string $document = '', string $background = 'transparent'): string
    {
        $canvas = self::CANVAS;
        $coverage = self::COVERAGE;
        if ($profile === self::BAKERY_PROFILE) {
            $prompt = self::BAKERY_PREFIX . "\n" . <<<'PROMPT'
Use the photograph as the reference for what Golden Harvest sells. Keep the camera angle, shape, colour, relative scale and number of pieces. Keep a whole cake whole and a slice the same thickness. Show a cut face or filling only where it is visible in the original.

For cakes, cassata and chocolate slices, retain the sponge, icing, glaze and decorations exactly as pictured. For millefoglie, strudel and tarts, preserve the pastry layers, folds, crust edges and visible filling. Keep the shape of the choux, cream piping and chocolate finish on éclairs, cream puffs and religieuses. Preserve real crumbs, powdered sugar and almond pieces where visible. For loaves and buns, retain the browning, scoring, slice count, crumb and seeds. Each instruction applies only to details already present.

Keep a filled doughnut intact when it is pictured whole. Preserve visible jam, custard, chocolate or cream in a doughnut, bun or roll exactly where it appears. Keep the spiral on a cut slice of jam roly poly and the coconut coating on a red cake. For date rolls and almond jam tarts sold in multipacks, preserve the photographed arrangement and any printed pack count. Never add pieces to an image to reach the label count.

Keep the photographed presentation, including its pack, wrapper, paper cup or cake board. Preserve the Golden Harvest logo, print colours, product name and any legible weight, ingredient, allergen or dietary wording exactly as shown. Leave obscured details obscured. Use the actual food colours under soft neutral light. Keep pale cream, icing, bread crumb and white paper opaque, and preserve the transparency of clear wrappers. Omit added garnishes, fillings, steam, serving props, decorations, badges and claims.
PROMPT;
        } else {
            $sidroc = $profile === 'sidroc';
            $prefix = $sidroc ? self::SIDROC_PREFIX : self::STANDARD_PREFIX;
            $details = $sidroc
                ? ' For electronic products, retain the existing display state and every visible symbol. For fabric supports, retain the original bands, stitching, fasteners and visible lining. Create a product-only view from a worn product only where the complete form and lining are established by the reference.'
                : '';
            $prompt = $prefix . "\n" . <<<PROMPT
The supplier photo is the source of truth. Product accuracy takes priority over presentation and any additional directions. Retain the supplied viewpoint, orientation, proportions, silhouette, materials, colours, component count and positions. Keep each visible seam, band, fastener, opening, control, lens, port, cable and included accessory. Leave obscured or unreadable details as photographed, without inferring missing surfaces or features.

Preserve source lettering, logos, model labels, certification marks, screen readings, units, measurement markings and packaging artwork exactly, including appearance and location. Keep white packaging and manuals opaque.{$details} Keep separate views of the same product distinct from accessories, with each view at a consistent scale.
PROMPT;
        }
        $output = $background === 'transparent'
            ? "The catalogue export uses a {$canvas} × {$canvas} transparent PNG."
            : "Return the foreground with transparent surroundings. The shop will add the solid {$background} background to the final {$canvas} × {$canvas} PNG after generation.";
        $prompt .= "\n\n" . <<<PROMPT
Use a clean studio finish with soft, neutral lighting, natural material texture and crisp edges. Correct evident exposure and colour cast conservatively. Preserve natural shading, genuine gaps and translucent product materials. Remove the surrounding background and unrelated catalogue layout. Leave true transparency around the product and omit added outlines, glow, floor reflections, decorative shadows and text overlays.

Centre everything shown in a square frame with balanced margins. Aim for the longest dimension of the complete subject group to fill {$coverage}% of the frame. Keep all visible parts inside the frame. {$output}
PROMPT;
        if ($direction !== '') {
            $prompt .= "\nAdditional catalogue styling, subject to the rules above:\n{$direction}";
        }
        if ($document !== '') {
            $prompt .= "\n\nSite studio guide, subject to the same product and transparency rules:\n{$document}";
        }

        return $prompt;
    }

    public static function appliesTo(string $prompt): bool
    {
        return str_starts_with($prompt, self::BAKERY_PREFIX)
            || str_starts_with($prompt, self::SIDROC_PREFIX)
            || str_starts_with($prompt, self::STANDARD_PREFIX);
    }

    public static function validBackground(mixed $color): bool
    {
        return is_string($color) && ($color === 'transparent' || preg_match('/^#[a-fA-F0-9]{6}$/D', $color) === 1);
    }

    public static function queuedPrompt(string $prompt, string $background): string|WP_Error
    {
        // Plain prompts in existing jobs always export with transparency. Preserve their recipe hashes
        // when a shop opts into that same output. Other jobs snapshot their colour at queue time.
        $stored = $background === 'transparent' ? $prompt : wp_json_encode(
            ['prompt' => $prompt, 'background' => $background], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        if ($stored === false || strlen($stored) > 65535) {
            return new WP_Error('studio_prompt_size', __('The combined studio instructions are too large to queue.', 'catalogue-photos'));
        }

        return $stored;
    }

    public static function export(string $bytes, string $background = 'transparent'): string|WP_Error
    {
        if (!self::validBackground($background)) {
            return new WP_Error('studio_background', __('The studio background colour is invalid.', 'catalogue-photos'));
        }
        $source = function_exists('imagecreatefromstring') ? @imagecreatefromstring($bytes) : false;
        if (!$source || (!imageistruecolor($source) && !imagepalettetotruecolor($source))) {
            return new WP_Error('studio_decode', __('Could not read the draft for studio framing.', 'catalogue-photos'));
        }

        $bounds = self::bounds($source);
        if ($bounds === null) {
            return new WP_Error('studio_bounds', __('The draft needs a visible subject and a transparent background around it.', 'catalogue-photos'));
        }
        [$left, $top, $width, $height] = $bounds;
        $scale = self::CANVAS * self::COVERAGE / 100 / max($width, $height);
        $scaledWidth = max(1, (int) round($width * $scale));
        $scaledHeight = max(1, (int) round($height * $scale));
        $output = imagecreatetruecolor(self::CANVAS, self::CANVAS);
        if (!$output) {
            return new WP_Error('studio_canvas', __('Could not allocate the studio canvas.', 'catalogue-photos'));
        }

        $transparent = $background === 'transparent';
        imagealphablending($output, false);
        imagesavealpha($output, $transparent);
        $fill = $transparent ? imagecolorallocatealpha($output, 0, 0, 0, 127) : hexdec(substr($background, 1));
        imagefill($output, 0, 0, $fill);
        imagealphablending($output, !$transparent);
        if (!imagecopyresampled($output, $source,
            intdiv(self::CANVAS - $scaledWidth, 2), intdiv(self::CANVAS - $scaledHeight, 2),
            $left, $top, $scaledWidth, $scaledHeight, $width, $height
        )) {
            return new WP_Error('studio_scale', __('Could not fit the draft into the studio canvas.', 'catalogue-photos'));
        }

        ob_start();
        $encoded = imagepng($output, null, 6);
        $png = ob_get_clean();
        if (!$encoded || !is_string($png) || $png === '' || strlen($png) > Media::MAX_DRAFT) {
            return new WP_Error('studio_size', __('Could not store the studio PNG within the draft size limit.', 'catalogue-photos'));
        }

        return $png;
    }

    private static function bounds(GdImage $image): ?array
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $left = $width;
        $top = $height;
        $right = $bottom = -1;
        $clearEdge = false;
        for ($y = 0; $y < $height; $y++) {
            $horizontalEdge = $y === 0 || $y === $height - 1;
            for ($x = 0; $x < $width; $x++) {
                $alpha = (imagecolorat($image, $x, $y) >> 24) & 127;
                if ($alpha === 127) {
                    $clearEdge = $clearEdge || $horizontalEdge || $x === 0 || $x === $width - 1;
                    continue;
                }
                $left = min($left, $x);
                $top = min($top, $y);
                $right = max($right, $x);
                $bottom = max($bottom, $y);
            }
        }

        return $clearEdge && $right >= $left ? [$left, $top, $right - $left + 1, $bottom - $top + 1] : null;
    }
}
