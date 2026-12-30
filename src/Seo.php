<?php

declare(strict_types=1);

namespace Haznox\Seo;

/** Render helpers for your templates. */
final class Seo
{
    /** @param array<string, mixed>|null $page */
    public static function headTags(?array $page, ?string $siteUrl = null): string
    {
        if ($page === null) {
            return '';
        }
        $f = $page['fields'];
        $e = [Sanitizer::class, 'escape'];
        $out = '';
        if ($f['title'] !== '') {
            $out .= '<title>' . $e($f['title']) . "</title>\n";
            $out .= '<meta property="og:title" content="' . $e($f['title']) . "\">\n";
        }
        if ($f['description'] !== '') {
            $out .= '<meta name="description" content="' . $e($f['description']) . "\">\n";
        }
        if ($f['robots'] !== '') {
            $out .= '<meta name="robots" content="' . $e($f['robots']) . "\">\n";
        }
        $canonical = $f['canonical'] !== '' ? $f['canonical'] : rtrim($siteUrl ?? (string) getenv('HAZNOX_SITE_URL'), '/') . $page['path'];
        $out .= '<link rel="canonical" href="' . $e($canonical) . "\">\n";
        if ($f['og_image'] !== '') {
            $out .= '<meta property="og:image" content="' . $e($f['og_image']) . "\">\n";
        }
        return $out . self::jsonLd($page);
    }

    /** @param array<string, mixed>|null $page */
    public static function jsonLd(?array $page): string
    {
        $schema = $page['fields']['schema'] ?? [];
        if ($schema === []) {
            return '';
        }
        $data = count($schema) === 1 ? $schema[0] : $schema;
        $json = json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return '<script type="application/ld+json">' . $json . "</script>\n";
    }
}
