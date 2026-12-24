<?php

function blog_posts_config(): array {
    $cfg = app_config();
    $blog = $cfg['blog'] ?? [];
    $defaultSources = [
        [
            'path' => '/Users/polarity/Documents/GitHub/polarity-blog/src/posts/polarity-music',
            'url_path' => '/posts/polarity-music',
        ],
        [
            'path' => '/Users/polarity/Documents/GitHub/polarity-blog/src/posts/music-videos',
            'url_path' => '/posts/music-videos',
        ],
    ];

    $sources = $blog['post_sources'] ?? null;
    if (!is_array($sources)) {
        $sources = $blog['posts_paths'] ?? null;
    }
    if (!is_array($sources) && !empty($blog['posts_path'])) {
        $sources = [[
            'path' => (string)$blog['posts_path'],
            'url_path' => (string)($blog['posts_url_path'] ?? blog_infer_source_url_path((string)$blog['posts_path'])),
        ]];
    }
    if (!is_array($sources)) {
        $sources = $defaultSources;
    }

    $normalizedSources = [];
    foreach ($sources as $key => $source) {
        if (is_string($source)) {
            $source = [
                'path' => $source,
                'url_path' => is_string($key) ? $key : blog_infer_source_url_path($source),
            ];
        }
        if (!is_array($source) || empty($source['path'])) continue;

        $path = (string)$source['path'];
        $urlPath = (string)($source['url_path'] ?? blog_infer_source_url_path($path));
        $normalizedSources[] = [
            'path' => $path,
            'url_path' => '/' . trim($urlPath, '/'),
        ];
    }

    return [
        'base_url' => rtrim((string)($blog['base_url'] ?? 'https://polarity.me'), '/'),
        'post_sources' => $normalizedSources ?: $defaultSources,
    ];
}

function blog_infer_source_url_path(string $path): string {
    $path = str_replace('\\', '/', $path);
    if (preg_match('#/posts/([^/]+)/?$#', $path, $matches)) {
        return '/posts/' . $matches[1];
    }

    return '/posts/polarity-music';
}

function blog_extract_youtube_video_id(?string $url): ?string {
    $url = trim((string)$url);
    if ($url === '') return null;

    $parts = parse_url($url);
    if (!$parts || empty($parts['host'])) return null;

    $host = strtolower($parts['host']);
    $path = $parts['path'] ?? '';
    $video_id = null;

    if (strpos($host, 'youtu.be') !== false) {
        $video_id = trim($path, '/');
    } elseif (strpos($host, 'youtube.com') !== false || strpos($host, 'youtube-nocookie.com') !== false) {
        if ($path === '/watch' && !empty($parts['query'])) {
            parse_str($parts['query'], $query);
            $video_id = $query['v'] ?? null;
        } elseif (preg_match('#^/(embed|shorts|live)/([^/?#]+)#', $path, $matches)) {
            $video_id = $matches[2];
        }
    }

    if (!$video_id || !preg_match('/^[A-Za-z0-9_-]{6,20}$/', $video_id)) {
        return null;
    }

    return $video_id;
}

function blog_extract_patreon_post_id(?string $url): ?string {
    $url = trim((string)$url);
    if ($url === '') return null;

    $parts = parse_url($url);
    if (!$parts || empty($parts['host'])) return null;

    $host = strtolower($parts['host']);
    if ($host !== 'patreon.com' && $host !== 'www.patreon.com') {
        return null;
    }

    $path = trim((string)($parts['path'] ?? ''), '/');
    $segments = explode('/', $path);
    $postsIndex = array_search('posts', $segments, true);
    if ($postsIndex === false || empty($segments[$postsIndex + 1])) {
        return null;
    }

    $postSlug = $segments[$postsIndex + 1];
    if (!preg_match('/(\d+)$/', $postSlug, $matches)) {
        return null;
    }

    return $matches[1];
}

function blog_parse_frontmatter(string $content): array {
    if (!preg_match('/\A---\s*\R(.*?)\R---\s*\R/s', $content, $matches)) {
        return [];
    }

    $data = [];
    foreach (preg_split('/\R/', $matches[1]) as $line) {
        if (preg_match('/^([A-Za-z0-9_-]+):\s*(.*)$/', $line, $field)) {
            $data[$field[1]] = trim($field[2], " \t\"'");
        }
    }

    return $data;
}

function blog_public_post_url(string $filePath, array $cfg, array $source): string {
    $stem = pathinfo($filePath, PATHINFO_FILENAME);
    $urlPath = '/' . trim((string)($source['url_path'] ?? '/posts/polarity-music'), '/');
    return $cfg['base_url'] . $urlPath . '/' . rawurlencode($stem) . '/';
}

function blog_add_index_match(array &$map, array &$ambiguous, string $key, array $post): void {
    if ($key === '') return;

    if (!array_key_exists($key, $map)) {
        $map[$key] = $post;
        return;
    }

    if (is_array($map[$key] ?? null) && ($map[$key]['url'] ?? null) === ($post['url'] ?? null)) {
        return;
    }

    $ambiguous[$key] = true;
    $map[$key] = null;
}

function blog_build_post_index(?array $cfg = null): array {
    $cfg = $cfg ?? blog_posts_config();
    $index = [
        'posts' => [],
        'youtube' => [],
        'patreon' => [],
        'ambiguous_youtube' => [],
        'ambiguous_patreon' => [],
        'errors' => [],
    ];

    if (empty($cfg['post_sources']) || !is_array($cfg['post_sources'])) {
        $index['errors'][] = 'No blog post sources are configured.';
        return $index;
    }

    foreach ($cfg['post_sources'] as $source) {
        if (!is_array($source)) continue;

        $postsPath = rtrim((string)($source['path'] ?? ''), '/\\');
        if ($postsPath === '' || !is_dir($postsPath) || !is_readable($postsPath)) {
            $index['errors'][] = 'Blog posts path is not readable: ' . ($postsPath !== '' ? $postsPath : '(empty)');
            continue;
        }

        $files = glob($postsPath . '/*.md');
        if (!is_array($files)) {
            $index['errors'][] = 'Could not scan blog posts path: ' . $postsPath;
            continue;
        }

        sort($files, SORT_STRING);
        foreach ($files as $filePath) {
            if (!is_file($filePath) || !is_readable($filePath)) continue;

            $content = file_get_contents($filePath);
            if ($content === false) continue;

            $frontmatter = blog_parse_frontmatter($content);
            $post = [
                'file' => $filePath,
                'title' => $frontmatter['title'] ?? pathinfo($filePath, PATHINFO_FILENAME),
                'date' => $frontmatter['date'] ?? null,
                'url' => blog_public_post_url($filePath, $cfg, $source),
            ];
            $index['posts'][] = $post;

            $youtubeId = blog_extract_youtube_video_id($frontmatter['yt'] ?? null);
            if ($youtubeId !== null) {
                blog_add_index_match($index['youtube'], $index['ambiguous_youtube'], $youtubeId, $post);
            }

            preg_match_all('#https?://(?:www\.)?patreon\.com/posts/[^\s)\]"\']+#i', $content, $matches);
            foreach ($matches[0] as $patreonUrl) {
                $patreonId = blog_extract_patreon_post_id(rtrim($patreonUrl, '.,;:'));
                if ($patreonId !== null) {
                    blog_add_index_match($index['patreon'], $index['ambiguous_patreon'], $patreonId, $post);
                }
            }
        }
    }

    return $index;
}

function blog_match_post_for_link(array $index, ?string $youtubeUrl, ?string $patreonPostUrl): array {
    $youtubeId = blog_extract_youtube_video_id($youtubeUrl);
    if ($youtubeId !== null && array_key_exists($youtubeId, $index['youtube'])) {
        if (!empty($index['ambiguous_youtube'][$youtubeId])) {
            return ['status' => 'ambiguous', 'method' => 'youtube', 'key' => $youtubeId, 'post' => null];
        }
        return ['status' => 'matched', 'method' => 'youtube', 'key' => $youtubeId, 'post' => $index['youtube'][$youtubeId]];
    }

    $patreonId = blog_extract_patreon_post_id($patreonPostUrl);
    if ($patreonId !== null && array_key_exists($patreonId, $index['patreon'])) {
        if (!empty($index['ambiguous_patreon'][$patreonId])) {
            return ['status' => 'ambiguous', 'method' => 'patreon', 'key' => $patreonId, 'post' => null];
        }
        return ['status' => 'matched', 'method' => 'patreon', 'key' => $patreonId, 'post' => $index['patreon'][$patreonId]];
    }

    return ['status' => 'missing', 'method' => null, 'key' => null, 'post' => null];
}

function blog_find_url_for_link(?string $youtubeUrl, ?string $patreonPostUrl, ?array $index = null): ?string {
    $index = $index ?? blog_build_post_index();
    $match = blog_match_post_for_link($index, $youtubeUrl, $patreonPostUrl);
    if ($match['status'] !== 'matched' || empty($match['post']['url'])) {
        return null;
    }

    return $match['post']['url'];
}
