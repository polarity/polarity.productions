<?php

const META_SITE_NAME = 'Polarity Dispenser';
const META_DEFAULT_DESCRIPTION = 'Patreon-gated Bandcamp Codes & Downloads for Projects, Presets and Samples. All in one place, so you dont need to search Patreon!';
const META_DEFAULT_IMAGE = 'favicons/android-chrome-512x512.png';

if (!function_exists('h')) {
    function h($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('current_origin')) {
    function current_origin(): string {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        return $scheme . '://' . $host;
    }
}

if (!function_exists('absolute_public_url')) {
    function absolute_public_url(string $path): string {
        $base = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\');
        if ($base === '/' || $base === '\\') $base = '';
        $path = preg_replace('#^\./#', '', $path) ?? $path;
        return current_origin() . $base . '/' . ltrim($path, '/');
    }
}

function meta_normalize_description(?string $description, ?string $fallback = null, int $maxLength = 180): string {
    $text = trim(strip_tags((string)$description));
    $text = preg_replace('/\s+/', ' ', $text) ?? $text;

    if ($text === '') {
        $text = $fallback ?: META_DEFAULT_DESCRIPTION;
    }

    if (strlen($text) <= $maxLength) {
        return $text;
    }

    $trimmed = substr($text, 0, $maxLength - 1);
    $lastSpace = strrpos($trimmed, ' ');
    if ($lastSpace !== false && $lastSpace > 80) {
        $trimmed = substr($trimmed, 0, $lastSpace);
    }

    return rtrim($trimmed, " \t\n\r\0\x0B.,;:") . '...';
}

function meta_absolute_url(?string $urlOrPath): string {
    $urlOrPath = trim((string)$urlOrPath);
    if ($urlOrPath !== '' && preg_match('#^https?://#i', $urlOrPath)) {
        return $urlOrPath;
    }

    return absolute_public_url($urlOrPath !== '' ? $urlOrPath : 'index.php');
}

function meta_image_url(?string $image = null): string {
    $image = trim((string)$image);
    return meta_absolute_url($image !== '' ? $image : META_DEFAULT_IMAGE);
}

function render_meta_tags(array $meta): string {
    $title = trim((string)($meta['title'] ?? META_SITE_NAME));
    $description = meta_normalize_description($meta['description'] ?? null);
    $canonical = meta_absolute_url($meta['canonical'] ?? 'index.php');
    $type = trim((string)($meta['type'] ?? 'website')) ?: 'website';
    $image = meta_image_url($meta['image'] ?? null);
    $isDefaultImage = empty($meta['image']);
    $twitterCard = trim((string)($meta['twitter_card'] ?? 'summary_large_image')) ?: 'summary_large_image';

    $tags = [
        '<title>' . h($title) . '</title>',
        '<meta name="description" content="' . h($description) . '">',
        '<link rel="canonical" href="' . h($canonical) . '">',
        '<meta property="og:title" content="' . h($title) . '">',
        '<meta property="og:description" content="' . h($description) . '">',
        '<meta property="og:url" content="' . h($canonical) . '">',
        '<meta property="og:type" content="' . h($type) . '">',
        '<meta property="og:site_name" content="' . h(META_SITE_NAME) . '">',
        '<meta property="og:image" content="' . h($image) . '">',
    ];

    if ($isDefaultImage) {
        $tags[] = '<meta property="og:image:width" content="512">';
        $tags[] = '<meta property="og:image:height" content="512">';
    }

    $tags[] = '<meta name="twitter:card" content="' . h($twitterCard) . '">';
    $tags[] = '<meta name="twitter:title" content="' . h($title) . '">';
    $tags[] = '<meta name="twitter:description" content="' . h($description) . '">';
    $tags[] = '<meta name="twitter:image" content="' . h($image) . '">';

    return '  ' . implode("\n  ", $tags) . "\n";
}
