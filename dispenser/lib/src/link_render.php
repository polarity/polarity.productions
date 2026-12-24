<?php

function h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function catalog_path(): string {
    return is_file(dirname(__DIR__, 2) . '/home.enabled') ? '/' : './index.php';
}

function current_origin(): string {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return $scheme . '://' . $host;
}

function absolute_public_url(string $path): string {
    $base = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\');
    if ($base === '/' || $base === '\\') $base = '';
    $path = preg_replace('#^\./#', '', $path) ?? $path;
    return current_origin() . $base . '/' . ltrim($path, '/');
}

function tier_label(string $name): string {
    return trim($name) . ' Tier';
}

function action_icon(string $type): string {
    $shape = $type === 'lock'
        ? '<rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/>'
        : '<path d="M12 3v12m-5-5 5 5 5-5M4 20h16"/>';
    return '<svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $shape . '</svg>';
}

function download_button_label(string $label): string {
    return (stripos($label, 'download') !== false ? action_icon('download') : '') . h($label);
}

function tier_hierarchy(): array {
    return [
        'free' => 0,
        'basic support' => 1,
        'polarity squad' => 3,
        'premium' => 4,
        'gold' => 5,
        'gold club' => 5,
    ];
}

function render_link_description_inline(string $text): string {
    $html = '';
    $offset = 0;

    preg_match_all('/\[([^\]\r\n]+)\]\(([^)\s]+)\)/', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    foreach ($matches as $match) {
        $matchText = $match[0][0];
        $matchPos = $match[0][1];
        $label = $match[1][0];
        $url = $match[2][0];

        $html .= render_link_description_bold(substr($text, $offset, $matchPos - $offset));

        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        if (in_array($scheme, ['http', 'https'], true) && filter_var($url, FILTER_VALIDATE_URL)) {
            $html .= '<a href="' . h($url) . '" target="_blank" rel="noopener noreferrer">'
                . render_link_description_bold($label)
                . '</a>';
        } else {
            $html .= render_link_description_bold($matchText);
        }

        $offset = $matchPos + strlen($matchText);
    }

    return $html . render_link_description_bold(substr($text, $offset));
}

function render_link_description_bold(string $text): string {
    $escaped = h($text);
    return preg_replace('/\*\*([^*\r\n]+)\*\*/', '<strong>$1</strong>', $escaped) ?? $escaped;
}

function render_link_description_markdown(string $markdown): string {
    $markdown = trim(str_replace(["\r\n", "\r"], "\n", $markdown));
    if ($markdown === '') return '';

    $lines = explode("\n", $markdown);
    $blocks = [];
    $paragraph = [];
    $list = [];

    $flushParagraph = function () use (&$blocks, &$paragraph): void {
        if (!$paragraph) return;
        $parts = array_map('render_link_description_inline', $paragraph);
        $blocks[] = '<p>' . implode('<br>', $parts) . '</p>';
        $paragraph = [];
    };

    $flushList = function () use (&$blocks, &$list): void {
        if (!$list) return;
        $items = array_map(function (string $item): string {
            return '<li>' . render_link_description_inline($item) . '</li>';
        }, $list);
        $blocks[] = '<ul>' . implode('', $items) . '</ul>';
        $list = [];
    };

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '') {
            $flushParagraph();
            $flushList();
            continue;
        }

        if (preg_match('/^(#{1,3})\s+(.+)$/', $trimmed, $heading)) {
            $flushParagraph();
            $flushList();
            $level = strlen($heading[1]);
            $blocks[] = '<h' . $level . '>' . render_link_description_inline($heading[2]) . '</h' . $level . '>';
            continue;
        }

        if (preg_match('/^-\s+(.+)$/', $trimmed, $item)) {
            $flushParagraph();
            $list[] = $item[1];
            continue;
        }

        $flushList();
        $paragraph[] = $trimmed;
    }

    $flushParagraph();
    $flushList();

    return implode('', $blocks);
}

function user_can_access_link(?array $user, array $link): bool {
    $user_tier = strtolower(!empty($user['tier']) ? $user['tier'] : 'free');
    $required_tier = strtolower((string)$link['required_tier']);
    $hierarchy = tier_hierarchy();

    return isset($hierarchy[$user_tier], $hierarchy[$required_tier])
        && $hierarchy[$user_tier] >= $hierarchy[$required_tier];
}

function user_can_watch_video(?array $user, array $link): bool {
    $video_tier = $link['video_required_tier'] ?? null;
    return $video_tier === null || ($user !== null && user_can_access_link($user, ['required_tier' => $video_tier]));
}

function locked_upgrade_url(array $cfg, ?array $user): string {
    $locked_url = 'https://www.patreon.com/cw/polarity_music/membership';
    if (isset($user['auth_provider']) && $user['auth_provider'] === 'youtube') {
        $yt_channel_id = $cfg['google']['channel_id'] ?? '';
        if ($yt_channel_id) {
            $locked_url = 'https://www.youtube.com/channel/' . rawurlencode($yt_channel_id) . '/join';
        }
    }
    return $locked_url;
}

function link_action_label(array $link): string {
    $category = strtolower((string)$link['category']);
    if ($category === 'course') return 'Access';
    if ($category === 'link') return 'Visit';
    return 'Download';
}

function extract_youtube_video_id(?string $url): ?string {
    $url = trim((string)$url);
    if ($url === '') return null;

    $parts = parse_url($url);
    if (!$parts || empty($parts['host']) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) return null;

    $host = strtolower($parts['host']);
    $path = $parts['path'] ?? '';
    $video_id = null;

    if ($host === 'youtu.be' || $host === 'www.youtu.be') {
        $video_id = trim($path, '/');
    } elseif (preg_match('/(?:^|\.)youtube(?:-nocookie)?\.com\z/', $host)) {
        if ($path === '/watch' && !empty($parts['query'])) {
            parse_str($parts['query'], $query);
            $video_id = $query['v'] ?? null;
        } elseif (preg_match('~^/(?:embed|shorts|live)/([^/]+)/?\z~', $path, $matches)) {
            $video_id = $matches[1];
        }
    }

    if (!is_string($video_id) || !preg_match('/^[A-Za-z0-9_-]{11}\z/', $video_id)) {
        return null;
    }

    return $video_id;
}

function link_thumbnail_url(array $link, bool $can_watch_gated_video = false, bool $detail = false): ?string {
    $thumb = $link['image_thumb_path'] ?? null;
    $full = $link['image_path'] ?? null;
    $local = $detail ? ($full ?: $thumb) : ($thumb ?: $full);
    if ($local) {
        return './' . ltrim($local, '/');
    }

    if (isset($link['video_required_tier']) && !$can_watch_gated_video) return null;

    $youtube_id = extract_youtube_video_id($link['youtube_url'] ?? null);
    if ($youtube_id) {
        return 'https://img.youtube.com/vi/' . rawurlencode($youtube_id)
            . ($detail ? '/maxresdefault.jpg' : '/hqdefault.jpg');
    }

    return null;
}

function render_link_media(array $link, bool $can_watch_video, ?array $user, array $cfg, bool $detail = false): string {
    $src = link_thumbnail_url($link, $can_watch_video, $detail);
    $fallback = $detail ? link_thumbnail_url($link, $can_watch_video) : null;
    $image = $src ? '<img loading="lazy" src="' . h($src) . '" alt=""'
        . ($fallback && $fallback !== $src ? ' data-preview-fallback="' . h($fallback) . '"' : '')
        . '>' : '';

    if (!$can_watch_video) {
        $cta = $user === null ? 'Log in to watch' : 'Upgrade to watch';
        $url = $user === null ? './login.php?link_id=' . (int)$link['id'] : locked_upgrade_url($cfg, $user);
        $tier_label = 'Video tier: ' . $link['video_required_tier'];
        return '<a class="link-media video-locked" href="' . h($url) . '"'
            . ' aria-label="' . h($cta . '. ' . $tier_label) . '">'
            . $image
            . '<span class="media-lock" aria-hidden="true">'
            . '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>'
            . '</span><span class="video-lock-tooltip" aria-hidden="true">'
            . h($tier_label) . '<br>' . h($cta) . '</span></a>';
    }

    if (!$image) return '';

    $youtube_id = extract_youtube_video_id($link['youtube_url'] ?? null);
    $attrs = $youtube_id
        ? ' href="' . h($link['youtube_url']) . '" data-youtube-id="' . h($youtube_id) . '" data-youtube-url="' . h($link['youtube_url']) . '" data-video-title="' . h($link['title'] ?? 'YouTube video') . '" aria-label="Play ' . h($link['title'] ?? 'YouTube video') . '"'
        : ' aria-hidden="true"';
    $tag = $youtube_id ? 'a' : 'div';
    $closeTag = $youtube_id ? 'a' : 'div';
    $play = $youtube_id ? '<span class="media-play" aria-hidden="true"></span>' : '';

    return '<' . $tag . ' class="link-media" ' . $attrs . '>'
        . $image
        . $play
        . '</' . $closeTag . '>';
}

function link_external_meta_links(array $link, bool $can_watch_video): array {
    $links = [];

    if ($can_watch_video && !empty($link['youtube_url'])) {
        $links[] = ['label' => 'Youtube', 'url' => (string)$link['youtube_url']];
    }
    if (!empty($link['patreon_post_url'])) {
        $links[] = ['label' => 'Patreon', 'url' => (string)$link['patreon_post_url']];
    }
    if (!empty($link['blog_post_url'])) {
        $links[] = ['label' => 'Blog', 'url' => (string)$link['blog_post_url']];
    }

    return $links;
}

function link_download_actions(array $link): array {
    $downloads = link_additional_downloads($link);
    if (!empty($link['url'])) {
        array_unshift($downloads, [
            'label' => $link['download_label'] ?? link_action_label($link),
            'url' => !empty($link['short_url']) ? $link['short_url'] : $link['url'],
        ]);
    }
    return $downloads;
}

function render_link_article(array $link, ?array $user, array $cfg, string $mode = 'list'): string {
    $downloads = link_download_actions($link);
    $is_unlocked = !$downloads || user_can_access_link($user, $link);
    $can_watch_video = user_can_watch_video($user, $link);
    $desc = (string)($link['description'] ?? '');
    $media_html = render_link_media($link, $can_watch_video, $user, $cfg);
    $detail_url = public_link_path($link);
    $direct = !empty($link['direct_link']) && !empty($link['url']) && strtolower($link['required_tier']) === 'free';
    $target = $direct ? $downloads[0]['url'] : $detail_url;
    $label = $direct ? ($link['download_label'] ?: 'Visit') : 'Details';
    $featured = !empty($link['featured_order']);
    if ($media_html && !str_contains($media_html, '<a ')) {
        $media_html = '<a class="cover" href="' . h($target) . '" ' . ($direct ? '' : 'data-detail-link') . ' aria-label="' . h($link['title']) . '">' . $media_html . '</a>';
    }
    $external_links = link_external_meta_links($link, $can_watch_video);

    ob_start();
    ?>
    <article class="link-item<?= $featured ? ' featured' : '' ?><?= $is_unlocked ? '' : ' locked' ?><?= $media_html === '' ? ' no-media' : '' ?>" data-link-id="<?= (int)$link['id'] ?>">
        <?= $media_html ?>
        <div class="link-body">
            <div class="link-title">
                <div class="card-info">
                    <span><?= h($link['category']) ?></span>
                    <?php if (!empty($link['version_label'])): ?><span><?= h($link['version_label']) ?></span><?php endif; ?>
                    <?php if ($featured): ?><span class="pin">★ Featured</span><?php endif; ?>
                    <?php if (!empty($link['bumped_at'])): ?><time>Updated <?= h(substr($link['bumped_at'], 0, 10)) ?></time>
                    <?php elseif (!empty($link['content_date'])): ?><time><?= h($link['content_date']) ?></time><?php endif; ?>
                </div>
                <a href="<?= h($target) ?>" class="title-detail-link" <?= $direct ? '' : 'data-detail-link' ?>><strong><?= h($link['title']) ?></strong></a>
            </div>

            <?php if ($desc !== ''): ?>
                <div class="muted link-description markdown-content"><?= render_link_description_markdown($desc) ?></div>
            <?php endif; ?>

            <div class="link-meta">
                <a href="<?= h($target) ?>" class="link detail-link read-more-link" <?= $direct ? '' : 'data-detail-link' ?>><?= h($label) ?> <span aria-hidden="true">&rarr;</span></a>
                <?php if (!empty($external_links)): ?>
                    <span class="meta-separator muted" aria-hidden="true">|</span>
                <?php endif; ?>
                <?php foreach ($external_links as $index => $external_link): ?>
                    <?php if ($index > 0): ?>
                        <span class="meta-separator muted" aria-hidden="true">|</span>
                    <?php endif; ?>
                    <a href="<?= h($external_link['url']) ?>" class="link" target="_blank" rel="noopener noreferrer"><?= h($external_link['label']) ?></a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php if ($downloads && (!$direct || count($downloads) > 1)): ?>
        <div class="link-side">
            <span class="tier-label muted"><?= h(tier_label($link['required_tier'])) ?></span>
            <?php if (!$is_unlocked): ?>
                <a href="<?= h(locked_upgrade_url($cfg, $user)) ?>" class="btn" title="Subscribe to unlock this item"><?= action_icon('lock') ?>Subscribe</a>
            <?php elseif (count($downloads) > 1): ?>
                <a href="<?= h($detail_url) ?>" class="btn" data-detail-link><?= action_icon('download') ?>View downloads</a>
            <?php else: ?>
                <a href="<?= h($downloads[0]['url']) ?>" class="btn" target="_blank" rel="noopener noreferrer"><?= download_button_label($downloads[0]['label']) ?></a>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </article>
    <?php
    return ob_get_clean();
}

function render_link_detail_article(array $link, ?array $user, array $cfg): string {
    $downloads = link_download_actions($link);
    $is_unlocked = !$downloads || user_can_access_link($user, $link);
    $can_watch_video = user_can_watch_video($user, $link);
    $is_free = strtolower(trim((string)$link['required_tier'])) === 'free';
    $desc = (string)($link['description'] ?? '');
    $media_html = render_link_media($link, $can_watch_video, $user, $cfg, detail: true);
    $external_links = link_external_meta_links($link, $can_watch_video);

    ob_start();
    ?>
    <article class="link-detail-item<?= $is_unlocked ? '' : ' locked' ?><?= $media_html === '' ? ' no-media' : '' ?>" data-link-id="<?= (int)$link['id'] ?>">
        <?php if ($media_html !== ''): ?>
            <div class="link-detail-media">
                <?= $media_html ?>
            </div>
        <?php endif; ?>

        <div class="link-detail-heading">
            <div class="link-title">
                <span><?= h($link['category']) ?>:</span>
                <strong><?= h($link['title']) ?></strong>
                <?php if (!empty($link['content_date'])): ?>
                    <span class="muted link-date">(<?= h($link['content_date']) ?>)</span>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($desc !== ''): ?>
            <div class="muted link-detail-description markdown-content"><?= render_link_description_markdown($desc) ?></div>
        <?php endif; ?>

        <div class="link-meta link-detail-meta">
            <?php foreach ($external_links as $external_link): ?>
                <a href="<?= h($external_link['url']) ?>" class="link" target="_blank" rel="noopener noreferrer"><?= h($external_link['label']) ?></a>
            <?php endforeach; ?>
        </div>

        <?php if ($downloads): ?>
        <div class="link-detail-actions">
            <span class="tier-label muted"><?= h(tier_label($link['required_tier'])) ?></span>
            <div class="link-detail-action-buttons">
            <?php if ($is_unlocked): ?>
                <?php if ($is_free): ?>
                    <a href="https://www.paypal.me/polaritymusic" class="btn support" target="_blank" rel="noopener noreferrer">Donate</a>
                    <a href="https://www.patreon.com/cw/polarity_music" class="btn support" target="_blank" rel="noopener noreferrer">Subscribe</a>
                <?php endif; ?>
                <?php foreach ($downloads as $download): ?>
                    <a href="<?= h($download['url']) ?>" class="btn" target="_blank" rel="noopener noreferrer"><?= download_button_label($download['label']) ?></a>
                <?php endforeach; ?>
            <?php else: ?>
                <?php foreach ($downloads as $download): ?>
                    <button type="button" class="btn" disabled><?= download_button_label($download['label']) ?></button>
                <?php endforeach; ?>
                <a href="<?= h(locked_upgrade_url($cfg, $user)) ?>" class="btn" title="Subscribe to unlock this item"><?= action_icon('lock') ?>Subscribe</a>
            <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </article>
    <?php
    return ob_get_clean();
}

function render_pagination(array $page_data): string {
    $page = (int)$page_data['page'];
    $total_pages = (int)$page_data['total_pages'];
    $total = (int)$page_data['total'];
    $search = (string)$page_data['search'];

    if ($total === 0) return '';

    $build_url = function (int $target_page) use ($search, $page_data): string {
        $params = ['page' => $target_page];
        if ($search !== '') {
            $params['q'] = $search;
        }
        if ($page_data['category'] !== '') $params['category'] = $page_data['category'];
        return catalog_path() . '?' . http_build_query($params);
    };

    $start = (($page - 1) * (int)$page_data['per_page']) + 1;
    $end = min($total, $page * (int)$page_data['per_page']);

    ob_start();
    ?>
    <nav class="pagination" aria-label="Downloads pagination">
        <?php if ($page > 1): ?>
            <a class="btn pagination-link" href="<?= h($build_url($page - 1)) ?>" data-page="<?= $page - 1 ?>">Previous</a>
        <?php else: ?>
            <span class="btn pagination-link disabled">Previous</span>
        <?php endif; ?>
        <span class="pagination-status muted">
            Showing <?= $start ?>-<?= $end ?> of <?= $total ?><?= $total_pages > 1 ? ' | Page ' . $page . ' of ' . $total_pages : '' ?>
        </span>
        <?php if ($page < $total_pages): ?>
            <a class="btn pagination-link" href="<?= h($build_url($page + 1)) ?>" data-page="<?= $page + 1 ?>">Next</a>
        <?php else: ?>
            <span class="btn pagination-link disabled">Next</span>
        <?php endif; ?>
    </nav>
    <?php
    return ob_get_clean();
}

function render_links_fragment(array $page_data, ?array $user, array $cfg): string {
    $links = $page_data['links'];
    ob_start();
    ?>
    <section data-view="list">
      <form class="search-container" action="<?= catalog_path() ?>" method="get" id="linksSearchForm">
        <input type="hidden" name="category" value="<?= h($page_data['category']) ?>">
        <input type="search" aria-label="Search catalog" id="searchInput" name="q" placeholder="Search plugins, presets, tutorials and more…" class="search-input" value="<?= h($page_data['search']) ?>" autocomplete="off">
        <button type="button" id="clearSearch" class="btn-clear"<?= $page_data['search'] === '' ? ' style="display: none;"' : '' ?>>Clear</button>
        <button type="submit" class="visually-hidden">Search</button>
      </form>

      <div class="categories" aria-label="Filter by category">
        <?php foreach (array_merge([''], $page_data['categories']) as $cat):
            $query = http_build_query(array_filter(['category' => $cat, 'q' => $page_data['search']], fn($v) => $v !== ''));
        ?>
            <a data-filter href="<?= h(catalog_path() . ($query ? '?' . $query : '')) ?>" <?= $cat === $page_data['category'] ? 'aria-current="true"' : '' ?>><?= h(['Plugin' => 'Plugins', 'Tool' => 'Tools', 'Course' => 'Courses', 'Video' => 'Videos', 'Preset' => 'Presets', 'Project' => 'Projects', 'Link' => 'Links', '' => 'All'][$cat] ?? $cat) ?></a>
        <?php endforeach; ?>
      </div>
      <div id="linksResults" aria-live="polite">
        <div class="links-result-summary muted" id="linksResultSummary">
            <?php if ((int)$page_data['total'] === 0): ?>
                No results found<?= $page_data['search'] !== '' ? ' for your search.' : '.' ?>
            <?php elseif ($page_data['search'] !== ''): ?>
                <?= (int)$page_data['total'] ?> result<?= (int)$page_data['total'] === 1 ? '' : 's' ?> for "<?= h($page_data['search']) ?>"
            <?php else: ?>
                <?= (int)$page_data['total'] ?> <?= (int)$page_data['total'] === 1 ? 'entry' : 'entries' ?>
            <?php endif; ?>
        </div>

        <?php if (empty($links)): ?>
            <div class="empty-state muted">No links found.</div>
        <?php else: ?>
            <div id="linksList">
                <?php $group = null; foreach ($links as $link):
                    $next = empty($link['featured_order']) ? 'Latest' : 'Featured';
                    if ($group !== $next):
                        if ($group !== null) echo '</div>';
                        $group = $next;
                ?>
                    <h2><?= $group ?></h2>
                    <div class="link-list">
                <?php endif; ?>
                    <?= render_link_article($link, $user, $cfg, 'list') ?>
                <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <?= render_pagination($page_data) ?>
      </div>
    </section>
    <?php
    return ob_get_clean();
}

function render_link_detail_fragment(array $link, ?array $user, array $cfg): string {
    ob_start();
    ?>
    <section class="link-detail" data-view="detail">
      <a href="<?= catalog_path() ?>" class="link back-to-list" data-list-link><span aria-hidden="true">&larr;</span> Back to all links</a>
      <?= render_link_detail_article($link, $user, $cfg) ?>
    </section>
    <?php
    return ob_get_clean();
}

function render_video_modal(): string {
    ob_start();
    ?>
    <div class="video-modal" id="videoModal" hidden>
      <div class="video-modal-backdrop" data-video-close></div>
      <div class="video-modal-dialog" role="dialog" aria-modal="true" aria-label="Video player">
        <div class="video-now-playing">
          <span>Currently playing</span>
          <strong id="videoNowPlayingTitle">YouTube video</strong>
        </div>
        <div class="video-modal-actions">
          <button type="button" class="video-modal-button" id="videoModalMinimize" aria-label="Minimize video">Minimize</button>
          <button type="button" class="video-modal-button danger" data-video-close aria-label="Close video">Close</button>
        </div>
        <div class="video-modal-frame" id="videoModalFrame"></div>
        <a class="video-modal-link" id="videoModalLink" href="#" target="_blank" rel="noopener noreferrer">Open YouTube video</a>
      </div>
    </div>
    <?php
    return ob_get_clean();
}
