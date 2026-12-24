<?php
require __DIR__ . '/../lib/src/auth.php';
require __DIR__ . '/../lib/src/db.php';
require __DIR__ . '/../lib/src/blog_posts.php';
require __DIR__ . '/../lib/src/link_render.php';
ensure_schema();
$cfg = app_config();

// Basic auth
$u = $_SERVER['PHP_AUTH_USER'] ?? null;
$p = $_SERVER['PHP_AUTH_PW'] ?? null;
if ($u !== ($cfg['admin']['username'] ?? 'admin') || $p !== ($cfg['admin']['password'] ?? 'adminpass')) {
  header('WWW-Authenticate: Basic realm="Admin"');
  header('HTTP/1.0 401 Unauthorized');
  echo 'Auth required';
  exit;
}

$pdo = get_pdo();
start_app_session();
if (empty($_SESSION['link_status_token'])) {
    $_SESSION['link_status_token'] = bin2hex(random_bytes(32));
}
$link_status_token = $_SESSION['link_status_token'];
$msg = null; $stats = null;
$flash_short_url = !empty($_GET['short_url']) ? $_GET['short_url'] : null;
$shortener_cfg = shortener_config();
$shortener_enabled = shortener_is_enabled();
$github_files = [];
$github_repo = '';
$github_path = '';
$link_categories = ['Link', 'Course', 'Project', 'Preset', 'Samples', 'Scripts', 'Video', 'Software', 'Plugin', 'Music', 'Tool'];
$link_required_tiers = ['Free', 'Basic Support', 'Polarity Squad', 'Premium', 'Gold', 'Gold Club'];
$shortlink_delivery_types = ['redirect' => 'Redirect', 'download' => 'Download'];

function normalize_admin_url(string $value, bool $required = false): ?string {
    $value = trim($value);
    if ($value === '') {
        if ($required) {
            throw new InvalidArgumentException('A URL is required.');
        }
        return null;
    }

    if (strlen($value) > 2048 || !filter_var($value, FILTER_VALIDATE_URL)) {
        throw new InvalidArgumentException('Enter a valid URL.');
    }

    $scheme = strtolower((string)parse_url($value, PHP_URL_SCHEME));
    if (!in_array($scheme, ['http', 'https'], true)) {
        throw new InvalidArgumentException('Only http and https URLs are allowed.');
    }

    return $value;
}

function normalize_admin_date(?string $value): ?string {
    $value = trim((string)$value);
    if ($value === '') return null;

    $date = DateTime::createFromFormat('!Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value) {
        throw new InvalidArgumentException('Enter a valid content date.');
    }

    return $value;
}

function normalize_download_label(string $value): ?string {
    $value = trim($value);
    if ($value === '') return null;
    if (!preg_match('/\A[^\r\n]{1,120}\z/u', $value)) {
        throw new InvalidArgumentException('Download labels must fit on one line and contain up to 120 characters.');
    }
    return $value;
}

function parse_admin_downloads(string $value): array {
    $rows = json_decode($value);
    if (!is_array($rows)) {
        throw new InvalidArgumentException('Invalid additional downloads.');
    }

    $downloads = [];
    foreach ($rows as $row) {
        if (!is_string($row->label ?? null) || !is_string($row->url ?? null)) {
            throw new InvalidArgumentException('Enter a label and URL for each additional download.');
        }
        $label = normalize_download_label($row->label);
        if ($label === null) {
            throw new InvalidArgumentException('Enter a label for each additional download.');
        }
        $downloads[] = ['label' => $label, 'url' => normalize_admin_url($row->url, true)];
    }
    return $downloads;
}

function normalize_admin_category(string $value, array $allowed): string {
    if (!in_array($value, $allowed, true)) {
        throw new InvalidArgumentException('Choose a valid category.');
    }
    return $value;
}

function normalize_admin_tier(string $value, array $allowed): string {
    foreach ($allowed as $tier) {
        if (strcasecmp($value, $tier) === 0) {
            return $tier;
        }
    }
    throw new InvalidArgumentException('Choose a valid required tier.');
}

function validate_gated_video_fields(string $video_id, array $fields): void {
    foreach ($fields as $label => $value) {
        $text = (string)$value;
        $decoded = rawurldecode(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (str_contains($text, $video_id) || str_contains($decoded, $video_id)) {
            throw new InvalidArgumentException($label . ' contains the gated YouTube video ID. Keep the video URL in the YouTube URL field.');
        }
    }
}

function normalize_admin_delivery_type(?string $value): string {
    return normalize_shortlink_delivery_type($value);
}

function parse_admin_tags(string $value): array {
    $tags = [];
    $seen = [];
    foreach (explode(',', $value) as $tag) {
        $tag = trim(preg_replace('/\s+/', ' ', $tag) ?? $tag);
        if ($tag === '') continue;
        $key = strtolower($tag);
        if (isset($seen[$key])) continue;
        $seen[$key] = true;
        $tags[] = substr($tag, 0, 100);
    }
    return $tags;
}

function normalize_release_id($value): ?int {
    if ($value === null || $value === '') return null;

    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$id || !release_exists((int)$id)) {
        throw new InvalidArgumentException('Choose a valid release.');
    }

    return (int)$id;
}

function admin_link_return_params(array $source): array {
    $params = ['tab' => 'links'];

    $search = trim(substr((string)($source['return_link_q'] ?? ''), 0, 120));
    if ($search !== '') {
        $params['link_q'] = $search;
    }

    $tag = trim(substr((string)($source['return_link_tag'] ?? ''), 0, 120));
    if ($tag !== '') {
        $params['link_tag'] = $tag;
    }

    $category = trim(substr((string)($source['return_link_category'] ?? ''), 0, 120));
    if ($category !== '') {
        $params['link_category'] = $category;
    }

    $tier = trim(substr((string)($source['return_link_tier'] ?? ''), 0, 120));
    if ($tier !== '') {
        $params['link_tier'] = $tier;
    }

    $sort = (string)($source['return_link_sort'] ?? 'content_desc');
    if (in_array($sort, ['content_desc', 'content_asc', 'entry_desc', 'entry_asc'], true)) {
        $params['link_sort'] = $sort;
    }

    return $params;
}

function admin_link_redirect_url(string $notice, ?string $short_url = null): string {
    $params = admin_link_return_params($_POST);
    $params['link_notice'] = $notice;
    if ($short_url !== null && $short_url !== '') {
        $params['short_url'] = $short_url;
    }
    return '?' . http_build_query($params);
}

function is_admin_ajax_request(): bool {
    return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'
        || ($_POST['admin_ajax'] ?? '') === '1';
}

function admin_json_response(array $payload, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function admin_link_editor_data(array $link, ?array $tag_names = null): array {
    if ($tag_names === null) {
        if (isset($link['tag_names']) && is_string($link['tag_names']) && $link['tag_names'] !== '') {
            $tag_names = explode(', ', $link['tag_names']);
        } else {
            $tag_names = get_link_tag_names((int)$link['id']);
        }
    }

    $delivery_type = 'redirect';
    if (!empty($link['shortlink_id']) && shortener_is_enabled()) {
        try {
            $shortlink = find_shortlink_by_id((int)$link['shortlink_id']);
            if ($shortlink) {
                $delivery_type = normalize_admin_delivery_type($shortlink['delivery_type'] ?? null);
            }
        } catch (Throwable $e) {
            $delivery_type = 'redirect';
        }
    }

    return [
        'id' => (int)$link['id'],
        'title' => (string)($link['title'] ?? ''),
        'is_active' => (int)($link['is_active'] ?? 1),
        'description' => (string)($link['description'] ?? ''),
        'url' => (string)($link['url'] ?? ''),
        'download_label' => (string)($link['download_label'] ?? ''),
        'additional_downloads' => link_additional_downloads($link),
        'youtube_url' => (string)($link['youtube_url'] ?? ''),
        'video_required_tier' => (string)($link['video_required_tier'] ?? ''),
        'patreon_post_url' => (string)($link['patreon_post_url'] ?? ''),
        'blog_post_url' => (string)($link['blog_post_url'] ?? ''),
        'featured_order' => $link['featured_order'] ?? '',
        'version_label' => $link['version_label'] ?? '',
        'direct_link' => (int)($link['direct_link'] ?? 0),
        'content_date' => (string)($link['content_date'] ?? ''),
        'category' => (string)($link['category'] ?? 'Project'),
        'required_tier' => (string)($link['required_tier'] ?? 'Gold'),
        'release_id' => $link['release_id'] !== null ? (int)$link['release_id'] : '',
        'created_at' => (string)($link['created_at'] ?? ''),
        'short_url' => (string)($link['short_url'] ?? ''),
        'short_code' => (string)($link['short_code'] ?? ''),
        'delivery_type' => $delivery_type,
        'image_thumb_path' => (string)($link['image_thumb_path'] ?? ''),
        'image_original_name' => (string)($link['image_original_name'] ?? ''),
        'public_path' => public_link_path($link),
        'tags' => $tag_names,
    ];
}

function admin_link_saved_response(int $link_id, string $notice, ?string $short_url = null): void {
    if (!is_admin_ajax_request()) {
        header('Location: ' . admin_link_redirect_url($notice, $short_url));
        exit;
    }

    $saved_link = get_link_by_id($link_id);
    if (!$saved_link) {
        admin_json_response(['ok' => false, 'message' => 'Link was saved but could not be reloaded.'], 500);
    }

    admin_json_response([
        'ok' => true,
        'message' => $notice,
        'short_url' => $short_url,
        'link' => admin_link_editor_data($saved_link),
    ]);
}

function normalize_github_repo(string $value): string {
    $value = trim($value);
    if (!preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $value)) {
        throw new InvalidArgumentException('Enter a valid GitHub repository as owner/repo.');
    }
    return $value;
}

function normalize_github_path(string $value): string {
    $value = trim(str_replace('\\', '/', $value), '/');
    if ($value === '') return '';
    if (strpos($value, '..') !== false || !preg_match('/^[A-Za-z0-9_ .\/-]+$/', $value)) {
        throw new InvalidArgumentException('Enter a valid GitHub path.');
    }
    return $value;
}

function github_contents_url(string $repo, string $path): string {
    $url = 'https://api.github.com/repos/' . rawurlencode(explode('/', $repo)[0]) . '/' . rawurlencode(explode('/', $repo)[1]) . '/contents';
    if ($path !== '') {
        $segments = array_map('rawurlencode', explode('/', $path));
        $url .= '/' . implode('/', $segments);
    }
    return $url;
}

function github_commits_url(string $repo, string $path): string {
    [$owner, $name] = explode('/', $repo, 2);
    return 'https://api.github.com/repos/' . rawurlencode($owner) . '/' . rawurlencode($name) . '/commits?path=' . rawurlencode($path) . '&page=1&per_page=1';
}

function link_upload_base_dir(): string {
    return __DIR__ . '/../uploads/link-images';
}

function link_upload_public_path(string $filename): string {
    return 'uploads/link-images/' . $filename;
}

function delete_link_image_files(array $link): void {
    foreach (['image_path', 'image_thumb_path'] as $key) {
        if (empty($link[$key])) continue;

        $path = str_replace('\\', '/', (string)$link[$key]);
        if (strpos($path, 'uploads/link-images/') !== 0) continue;

        $fullPath = __DIR__ . '/../' . $path;
        if (is_file($fullPath)) {
            @unlink($fullPath);
        }
    }
}

function save_resized_image_with_gd(string $source, string $dest, string $mime, int $targetWidth, int $targetHeight): void {
    if (!function_exists('imagecreatetruecolor')) {
        throw new RuntimeException('Image resizing requires GD or Imagick on the server.');
    }

    if ($mime === 'image/jpeg') {
        $image = @imagecreatefromjpeg($source);
    } elseif ($mime === 'image/png') {
        $image = @imagecreatefrompng($source);
    } elseif ($mime === 'image/webp' && function_exists('imagecreatefromwebp')) {
        $image = @imagecreatefromwebp($source);
    } elseif ($mime === 'image/gif') {
        $image = @imagecreatefromgif($source);
    } else {
        throw new RuntimeException('Unsupported image type.');
    }

    if (!$image) {
        throw new RuntimeException('The uploaded image could not be read.');
    }

    $sourceWidth = imagesx($image);
    $sourceHeight = imagesy($image);
    $sourceRatio = $sourceWidth / $sourceHeight;
    $targetRatio = $targetWidth / $targetHeight;

    if ($sourceRatio > $targetRatio) {
        $cropHeight = $sourceHeight;
        $cropWidth = (int)round($sourceHeight * $targetRatio);
        $cropX = (int)floor(($sourceWidth - $cropWidth) / 2);
        $cropY = 0;
    } else {
        $cropWidth = $sourceWidth;
        $cropHeight = (int)round($sourceWidth / $targetRatio);
        $cropX = 0;
        $cropY = (int)floor(($sourceHeight - $cropHeight) / 2);
    }

    $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
    imagecopyresampled($canvas, $image, 0, 0, $cropX, $cropY, $targetWidth, $targetHeight, $cropWidth, $cropHeight);

    if (!imagejpeg($canvas, $dest, 86)) {
        imagedestroy($canvas);
        imagedestroy($image);
        throw new RuntimeException('The resized image could not be saved.');
    }

    imagedestroy($canvas);
    imagedestroy($image);
}

function save_resized_image(string $source, string $dest, string $mime, int $targetWidth, int $targetHeight): void {
    if (function_exists('imagecreatetruecolor')) {
        save_resized_image_with_gd($source, $dest, $mime, $targetWidth, $targetHeight);
        return;
    }

    if (class_exists('Imagick')) {
        $image = new Imagick($source);
        $image->setImageFormat('jpeg');
        $image->cropThumbnailImage($targetWidth, $targetHeight);
        $image->setImageCompressionQuality(86);
        if (!$image->writeImage($dest)) {
            throw new RuntimeException('The resized image could not be saved.');
        }
        $image->clear();
        $image->destroy();
        return;
    }

    save_resized_image_with_gd($source, $dest, $mime, $targetWidth, $targetHeight);
}

function process_link_image_upload(string $fieldName): ?array {
    if (empty($_FILES[$fieldName]) || ($_FILES[$fieldName]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    $file = $_FILES[$fieldName];
    if (is_array($file['error'] ?? null) || is_array($file['tmp_name'] ?? null)) {
        throw new RuntimeException('Upload one image at a time.');
    }

    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        throw new RuntimeException('Image upload failed.');
    }

    if (($file['size'] ?? 0) > 8 * 1024 * 1024) {
        throw new RuntimeException('Image uploads must be 8 MB or smaller.');
    }

    $info = @getimagesize($file['tmp_name']);
    if (!$info || empty($info['mime']) || empty($info[0]) || empty($info[1])) {
        throw new RuntimeException('Upload a valid image file.');
    }

    $allowed = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    if (!in_array($info['mime'], $allowed, true)) {
        throw new RuntimeException('Upload a JPG, PNG, WebP, or GIF image.');
    }

    if ((int)$info[0] < 160 || (int)$info[1] < 90) {
        throw new RuntimeException('Images must be at least 160x90 pixels.');
    }

    $baseDir = link_upload_base_dir();
    if (!is_dir($baseDir) && !mkdir($baseDir, 0755, true)) {
        throw new RuntimeException('Could not create the image upload directory.');
    }

    $basename = bin2hex(random_bytes(16));
    $imageName = $basename . '.jpg';
    $thumbName = $basename . '-thumb.jpg';

    $scale = min(100, intdiv($info[0], 16), intdiv($info[1], 9));
    save_resized_image($file['tmp_name'], $baseDir . '/' . $imageName, $info['mime'], 16 * $scale, 9 * $scale);
    save_resized_image($file['tmp_name'], $baseDir . '/' . $thumbName, $info['mime'], 480, 270);

    return [
        'image_path' => link_upload_public_path($imageName),
        'image_thumb_path' => link_upload_public_path($thumbName),
        'image_original_name' => substr(basename((string)$file['name']), 0, 255),
    ];
}

if (!empty($_GET['link_notice'])) {
  $msg = $_GET['link_notice'];
}

// Handle creating a new release
$active_tab = 'releases';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['new_release_name'])) {
    $active_tab = 'releases';
    try {
        $bandcamp_url = normalize_admin_url($_POST['new_release_bandcamp_url'] ?? '', false);
        $stmt = $pdo->prepare("INSERT INTO releases (name, description, bandcamp_url) VALUES (?, ?, ?)");
        $stmt->execute([trim($_POST['new_release_name']), trim($_POST['new_release_desc'] ?? ''), $bandcamp_url]);
        $msg = "Release created successfully.";
    } catch (InvalidArgumentException $e) {
        $msg = $e->getMessage();
    } catch (PDOException $e) {
        $msg = "Error creating release. It might already exist.";
    }
}
// Handle CSV upload
else if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['csv']) && !empty($_POST['release_id'])) {
  $active_tab = 'import';
  $tmp = $_FILES['csv']['tmp_name'];
  $release_id = (int)$_POST['release_id'];
  if (is_uploaded_file($tmp) && $release_id > 0) {
    $stats = import_codes_from_csv($tmp, $release_id);
    $msg = 'Import complete';
  } else {
    $msg = 'Upload failed. Ensure you selected a release and a file.';
  }
}
// Handle YouTube Members CSV upload
else if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['members_csv'])) {
  $active_tab = 'members';
  $tmp = $_FILES['members_csv']['tmp_name'];
  if (is_uploaded_file($tmp)) {
    $handle = fopen($tmp, 'r');
    $headers = fgetcsv($handle); // Skip headers
    
    $members = [];
    while (($row = fgetcsv($handle)) !== false) {
        // Column 1: Link to profile (e.g., https://www.youtube.com/channel/UC...)
        $profileUrl = $row[1] ?? '';
        $tier = $row[2] ?? '';
        $name = $row[0] ?? '';
        
        if (preg_match('/channel\/(UC[\w-]+)/', $profileUrl, $matches)) {
            $channelId = $matches[1];
            $members[] = [
                'channel_id' => $channelId,
                'name' => $name,
                'tier' => $tier
            ];
        }
    }
    fclose($handle);
    
    if (!empty($members)) {
        $count = import_youtube_members($members);
        $msg = "Imported/Updated $count members.";
    } else {
        $msg = "No valid members found in CSV.";
    }
  } else {
    $msg = 'Upload failed.';
  }
}

// Handle blog post auto-matching for existing links
else if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['match_blog_posts'])) {
    $active_tab = 'links';
    $blog_index = blog_build_post_index();
    $blog_stats = [
        'matched' => 0,
        'unchanged' => 0,
        'missing' => 0,
        'ambiguous' => 0,
    ];

    if (!empty($blog_index['errors']) && empty($blog_index['posts'])) {
        $msg = 'Blog matching unavailable. ' . implode(' ', $blog_index['errors']);
    } else {
        foreach (get_all_links() as $link) {
            if (!empty($link['blog_post_url']) || isset($link['video_required_tier'])) {
                $blog_stats['unchanged']++;
                continue;
            }

            $match = blog_match_post_for_link($blog_index, $link['youtube_url'] ?? null, $link['patreon_post_url'] ?? null);
            if ($match['status'] === 'matched' && !empty($match['post']['url'])) {
                if (update_empty_link_blog_post_url((int)$link['id'], (string)$match['post']['url'])) {
                    $blog_stats['matched']++;
                } else {
                    $blog_stats['unchanged']++;
                }
            } elseif ($match['status'] === 'ambiguous') {
                $blog_stats['ambiguous']++;
            } else {
                $blog_stats['missing']++;
            }
        }

        $msg = 'Blog matching complete. Matched: ' . $blog_stats['matched']
            . '. Existing: ' . $blog_stats['unchanged']
            . '. Missing: ' . $blog_stats['missing']
            . '. Ambiguous: ' . $blog_stats['ambiguous'] . '.';
        if (!empty($blog_index['errors'])) {
            $msg .= ' Warnings: ' . implode(' ', $blog_index['errors']);
        }
    }
}

// Handle creating or updating a link
else if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['new_link_title'])) {
    $active_tab = 'links';
    $uploaded_image = null;
    try {
        $link_id = null;
        $existing_link = null;
        if (!empty($_POST['link_id'])) {
            $link_id = filter_var($_POST['link_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$link_id) {
                throw new InvalidArgumentException('Invalid link ID.');
            }
            $existing_link = get_link_by_id($link_id);
        }
        $title = trim($_POST['new_link_title']);
        $description = trim($_POST['new_link_desc'] ?? '');
        $url = normalize_admin_url($_POST['new_link_url'] ?? '');
        $download_label = $url === null ? null : normalize_download_label($_POST['new_link_download_label'] ?? $existing_link['download_label'] ?? '');
        $additional_downloads = isset($_POST['new_link_downloads'])
            ? parse_admin_downloads($_POST['new_link_downloads'])
            : link_additional_downloads($existing_link ?: []);
        $release_id = normalize_release_id($_POST['link_release_id'] ?? null);
        $youtube_url = normalize_admin_url($_POST['new_link_youtube_url'] ?? '', false);
        $patreon_post_url = normalize_admin_url($_POST['new_link_patreon_url'] ?? '', false);
        $blog_post_url = normalize_admin_url($_POST['new_link_blog_url'] ?? '', false);
        $content_date = normalize_admin_date($_POST['new_link_date'] ?? null);
        $category = normalize_admin_category($_POST['new_link_category'] ?? 'Project', $link_categories);
        $required_tier = normalize_admin_tier(trim($_POST['new_link_tier'] ?? ''), $link_required_tiers);
        $order = trim($_POST['featured_order'] ?? '');
        if ($order !== '' && !filter_var($order, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999]])) {
            throw new InvalidArgumentException('Use a featured position from 1 to 999 or leave it empty.');
        }
        $version = trim($_POST['version_label'] ?? '');
        if (strlen($version) > 40) throw new InvalidArgumentException('Version is too long.');
        $home = [
            'featured_order' => $order === '' ? null : (int)$order,
            'version_label' => $version === '' ? null : $version,
            'direct_link' => isset($_POST['direct_link']),
            'bump' => isset($_POST['bump']),
        ];
        if ($home['direct_link'] && (!$url || strtolower($required_tier) !== 'free')) {
            throw new InvalidArgumentException('Direct links require a public URL and the Free tier.');
        }
        $video_tier_input = trim($_POST['new_link_video_tier'] ?? '');
        $video_required_tier = $video_tier_input === '' ? null : normalize_admin_tier($video_tier_input, $link_required_tiers);
        $video_id = extract_youtube_video_id($youtube_url);
        $delivery_type = normalize_admin_delivery_type($_POST['shortlink_delivery_type'] ?? 'redirect');
        $short_code = $url === null ? null : normalize_short_code_value($_POST['shortlink_code'] ?? null);
        $tag_input = $_POST['new_link_tags'] ?? '';
        $tag_names = parse_admin_tags(is_string($tag_input) ? $tag_input : '');
        $blog_match_notice = '';

        if ($title === '') {
            throw new InvalidArgumentException('Title is required.');
        }

        if ($video_id === null && (($url === null && !$additional_downloads) || $video_required_tier !== null)) {
            throw new InvalidArgumentException($video_required_tier !== null
                ? 'Enter a valid YouTube video URL to require a video tier.'
                : 'Enter a download URL or a valid YouTube video URL.');
        }

        if ($video_required_tier !== null) {
            validate_gated_video_fields($video_id, [
                'Title' => $title,
                'Description' => $description,
                'Download URL' => $url,
                'Download label' => $download_label,
                'Patreon Post URL' => $patreon_post_url,
                'Blog Post URL' => $blog_post_url,
                'Short Link Code' => $short_code,
            ]);
            foreach ($additional_downloads as $download) {
                validate_gated_video_fields($video_id, [
                    'Additional download URL' => $download['url'],
                    'Additional download label' => $download['label'],
                ]);
            }
        }

        $uploaded_image = process_link_image_upload('new_link_image');

        if ($blog_post_url === null && $video_required_tier === null) {
            $blog_index = blog_build_post_index();
            $blog_match = blog_match_post_for_link($blog_index, $youtube_url, $patreon_post_url);
            if ($blog_match['status'] === 'matched' && !empty($blog_match['post']['url'])) {
                $blog_post_url = $blog_match['post']['url'];
                $blog_match_notice = ' Blog post matched automatically.';
            } elseif ($blog_match['status'] === 'ambiguous') {
                $blog_match_notice = ' Blog post auto-match skipped because the ' . $blog_match['method'] . ' match is ambiguous.';
            }
        }

        if ($link_id !== null) {
            if (!$existing_link) {
                $msg = "Error updating link. Link not found.";
                if (is_admin_ajax_request()) {
                    admin_json_response(['ok' => false, 'message' => $msg], 404);
                }
            } else {
                if (isset($existing_link['video_required_tier']) && !isset($_POST['new_link_video_tier'])) {
                    throw new InvalidArgumentException('Reload the link editor before changing a gated video.');
                }
                if ($video_required_tier !== null) {
                    validate_gated_video_fields($video_id, ['Public page slug' => $existing_link['slug']]);
                    if (!isset($existing_link['video_required_tier'])) {
                        $blog_match_notice .= ' Review any previously shared links to this video.';
                    }
                }

                $old_target_is_video = $video_required_tier !== null
                    && extract_youtube_video_id($existing_link['url']) === $video_id;
                if ($old_target_is_video && !empty($existing_link['short_url'])
                    && in_array($existing_link['short_url'], [$url, ...array_column($additional_downloads, 'url')], true)) {
                    throw new InvalidArgumentException('The old short link points to the gated video. Remove it from the download URLs.');
                }
                $shortlink_source = $url === null || $old_target_is_video ? [] : $existing_link;
                $short_meta = [
                    'shortlink_id' => $shortlink_source['shortlink_id'] ?? null,
                    'short_code' => $shortlink_source['short_code'] ?? null,
                    'short_url' => $shortlink_source['short_url'] ?? null,
                    'delivery_type' => $delivery_type,
                    'created' => false,
                ];

                $image_meta = [
                    'image_path' => $existing_link['image_path'] ?? null,
                    'image_thumb_path' => $existing_link['image_thumb_path'] ?? null,
                    'image_original_name' => $existing_link['image_original_name'] ?? null,
                ];
                $delete_existing_image_after_save = false;

                if (!empty($_POST['remove_link_image'])) {
                    $delete_existing_image_after_save = true;
                    $image_meta = [
                        'image_path' => null,
                        'image_thumb_path' => null,
                        'image_original_name' => null,
                    ];
                }

                if ($uploaded_image) {
                    $delete_existing_image_after_save = true;
                    $image_meta = $uploaded_image;
                }

                if ($video_required_tier !== null && (!$shortener_enabled || $short_code === null)) {
                    validate_gated_video_fields($video_id, ['Existing short link' => $short_meta['short_url']]);
                }

                if ($shortener_enabled && $url !== null) {
                    $short_meta = ensure_link_shortlink($shortlink_source, $title, $url, $delivery_type, $short_code);
                }

                if (update_link($link_id, $title, $description, $url, $youtube_url, $patreon_post_url, $blog_post_url, $category, $required_tier, $release_id, $content_date, $short_meta['shortlink_id'], $short_meta['short_code'], $short_meta['short_url'], $image_meta['image_path'], $image_meta['image_thumb_path'], $image_meta['image_original_name'], $video_required_tier, $download_label, $additional_downloads, $home)) {
                    if (!empty($short_meta['shortlink_id']) && !empty($short_meta['short_code']) && !empty($short_meta['short_url'])) {
                        sync_links_for_shortlink((int)$short_meta['shortlink_id'], (string)$short_meta['short_code'], (string)$short_meta['short_url']);
                    }
                    sync_link_tags((int)$link_id, $tag_names);
                    if ($delete_existing_image_after_save) {
                        delete_link_image_files($existing_link);
                    }
                    admin_link_saved_response((int)$link_id, 'Link updated successfully.' . $blog_match_notice, $short_meta['short_url'] ?? null);
                }

                if ($uploaded_image) {
                    delete_link_image_files($uploaded_image);
                }
                $msg = "Error updating link.";
                if (is_admin_ajax_request()) {
                    admin_json_response(['ok' => false, 'message' => $msg], 500);
                }
            }
        } else {
            $short_meta = [
                'shortlink_id' => null,
                'short_code' => null,
                'short_url' => null,
                'delivery_type' => $delivery_type,
                'created' => false,
            ];

            $image_meta = $uploaded_image ?: [
                'image_path' => null,
                'image_thumb_path' => null,
                'image_original_name' => null,
            ];

            if ($shortener_enabled && $url !== null) {
                $existing_shortlink_source = get_link_by_url_with_shortlink($url);
                if ($video_required_tier !== null && $short_code === null) {
                    validate_gated_video_fields($video_id, ['Existing short link' => $existing_shortlink_source['short_url'] ?? null]);
                }
                if ($existing_shortlink_source) {
                    $short_meta = ensure_link_shortlink($existing_shortlink_source, $title, $url, $delivery_type, $short_code);
                } else {
                    $short_meta = create_shortlink($url, $title, $delivery_type, $short_code);
                }
            }

            $created = create_link($title, $description, $url, $youtube_url, $patreon_post_url, $blog_post_url, $category, $required_tier, $release_id, $content_date, $short_meta['shortlink_id'], $short_meta['short_code'], $short_meta['short_url'], $image_meta['image_path'], $image_meta['image_thumb_path'], $image_meta['image_original_name'], video_required_tier: $video_required_tier, download_label: $download_label, additional_downloads: $additional_downloads, home: $home);
            if ($created) {
                if (!empty($short_meta['shortlink_id']) && !empty($short_meta['short_code']) && !empty($short_meta['short_url'])) {
                    sync_links_for_shortlink((int)$short_meta['shortlink_id'], (string)$short_meta['short_code'], (string)$short_meta['short_url']);
                }
                sync_link_tags((int)$created, $tag_names);
                admin_link_saved_response((int)$created, 'Link created successfully.' . $blog_match_notice, $short_meta['short_url'] ?? null);
            } else {
                if ($shortener_enabled && !empty($short_meta['shortlink_id']) && !empty($short_meta['created'])) {
                    try { delete_shortlink((int)$short_meta['shortlink_id']); } catch (Throwable $cleanupError) {}
                }
                if ($uploaded_image) {
                    delete_link_image_files($uploaded_image);
                }
                $msg = "Error creating link.";
                if (is_admin_ajax_request()) {
                    admin_json_response(['ok' => false, 'message' => $msg], 500);
                }
            }
        }
    } catch (Throwable $e) {
        if (!empty($uploaded_image) && is_array($uploaded_image)) {
            delete_link_image_files($uploaded_image);
        }
        $msg = "Error saving link. " . $e->getMessage();
        if (is_admin_ajax_request()) {
            admin_json_response(['ok' => false, 'message' => $msg], 400);
        }
    }
}
// Handle reversible publication changes.
else if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['status_link_id'])) {
    $active_tab = 'links';
    $status_id = filter_var($_POST['status_link_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $status = $_POST['is_active'] ?? '';
    if (!is_string($_POST['link_status_token'] ?? null) || !hash_equals($link_status_token, $_POST['link_status_token'])) {
        http_response_code(403);
        $msg = 'Invalid status request. Reload the page and try again.';
    } elseif ($status_id && in_array($status, ['0', '1'], true) && get_link_by_id((int)$status_id)) {
        $stmt = $pdo->prepare('UPDATE links SET is_active = ? WHERE id = ?');
        $stmt->execute([(int)$status, (int)$status_id]);
        $msg = $status === '1' ? 'Link activated.' : 'Link deactivated.';
    } else {
        $msg = 'Invalid link status.';
    }
}
// Handle deleting a link
else if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_link_id'])) {
    $active_tab = 'links';
    $delete_link_id = filter_var($_POST['delete_link_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $link_to_delete = $delete_link_id ? get_link_by_id((int)$delete_link_id) : null;
    if ($delete_link_id && delete_link((int)$delete_link_id)) {
        if ($link_to_delete) {
            delete_link_image_files($link_to_delete);
        }
        $msg = "Link deleted.";
    } else {
        $msg = "Error deleting link.";
    }
}

// Handle GitHub Fetch
else if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['fetch_github'])) {
    $active_tab = 'github';
    try {
        $github_repo = normalize_github_repo($_POST['github_repo'] ?? '');
        $github_path = normalize_github_path($_POST['github_path'] ?? '');
        $url = github_contents_url($github_repo, $github_path);
        $opts = [
            'http' => [
                'method' => 'GET',
                'header' => [
                    'User-Agent: BandcampDispenser'
                ]
            ]
        ];
        $context = stream_context_create($opts);
        $json = @file_get_contents($url, false, $context);
        if ($json) {
            $data = json_decode($json, true);
            if (is_array($data)) {
                foreach ($data as $item) {
                    if (isset($item['type']) && $item['type'] === 'file') {
                        $github_files[] = $item;
                    }
                }
                if (empty($github_files)) {
                    $msg = "No files found in that path.";
                }
            } else {
                 $msg = "Invalid response from GitHub. Check repo name.";
            }
        } else {
            $msg = "Failed to fetch from GitHub. Check repo name and connectivity.";
        }
    } catch (Throwable $e) {
        $msg = $e->getMessage();
    }
}

// Handle GitHub Import
else if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['import_github_files'])) {
    $active_tab = 'github';
    $files_to_import = $_POST['import_files'] ?? [];
    try {
        $repo = normalize_github_repo($_POST['hidden_repo'] ?? '');
    } catch (Throwable $e) {
        $repo = '';
        $msg = $e->getMessage();
    }
    $count = 0;
    $failed = 0;
    
    foreach ($repo !== '' ? $files_to_import : [] as $file_val) {
        // Format: name|path|url
        $parts = explode('|', $file_val);
        if (count($parts) < 3) continue;
        
        $name = $parts[0];
        try {
            $path = normalize_github_path($parts[1]);
            $download_url = normalize_admin_url($parts[2], true);
        } catch (Throwable $e) {
            $failed++;
            continue;
        }
        
        // Fetch date
        $date = date('Y-m-d'); // Default
        // Try to get commit date
        $commit_url = github_commits_url($repo, $path);
        $opts = [
            'http' => [
                'method' => 'GET',
                'header' => [
                    'User-Agent: BandcampDispenser'
                ]
            ]
        ];
        $context = stream_context_create($opts);
        $c_json = @file_get_contents($commit_url, false, $context);
        if ($c_json) {
            $c_data = json_decode($c_json, true);
            if (!empty($c_data) && isset($c_data[0]['commit']['committer']['date'])) {
                $date = date('Y-m-d', strtotime($c_data[0]['commit']['committer']['date']));
            }
        }
        
        // Create Link
        $title = pathinfo($name, PATHINFO_FILENAME);

        $short_meta = [
            'shortlink_id' => null,
            'short_code' => null,
            'short_url' => null,
            'delivery_type' => 'redirect',
            'created' => false,
        ];

        try {
            if ($shortener_enabled) {
                $existing_shortlink_source = get_link_by_url_with_shortlink($download_url);
                if ($existing_shortlink_source) {
                    $short_meta = ensure_link_shortlink($existing_shortlink_source, $title, $download_url, 'redirect');
                } else {
                    $short_meta = create_shortlink($download_url, $title);
                }
            }

            if (create_link($title, 'Imported from GitHub', $download_url, null, null, null, 'Preset', 'Free', null, $date, $short_meta['shortlink_id'], $short_meta['short_code'], $short_meta['short_url'])) {
                $count++;
            } else {
                $failed++;
                if ($shortener_enabled && !empty($short_meta['shortlink_id']) && !empty($short_meta['created'])) {
                    try { delete_shortlink((int)$short_meta['shortlink_id']); } catch (Throwable $cleanupError) {}
                }
            }
        } catch (Throwable $e) {
            $failed++;
        }
    }
    if ($repo !== '') {
        $msg = "Imported $count files.";
        if ($failed > 0) {
            $msg .= " Failed: $failed.";
        }
    }
}

$releases = $pdo->query("SELECT id, name FROM releases ORDER BY name")->fetchAll();
$all_links = get_all_links();
$existing_urls = array_column($all_links, 'url');
// Create a lookup for existing presets by title to catch manual entries or URL variations
$existing_presets = [];
foreach ($all_links as $l) {
    if ($l['category'] === 'Preset') {
        $existing_presets[strtolower($l['title'])] = true;
    }
}
$counts = $pdo->query("SELECT release_id, status, COUNT(*) c FROM codes GROUP BY release_id, status")->fetchAll();

$admin_link_search_raw = $_GET['link_q'] ?? '';
$admin_link_search = is_string($admin_link_search_raw) ? trim(substr($admin_link_search_raw, 0, 120)) : '';
$admin_link_sort_options = ['content_desc', 'content_asc', 'entry_desc', 'entry_asc'];
$admin_link_sort_raw = $_GET['link_sort'] ?? 'content_desc';
$admin_link_sort = is_string($admin_link_sort_raw) && in_array($admin_link_sort_raw, $admin_link_sort_options, true)
    ? $admin_link_sort_raw
    : 'content_desc';
$admin_link_tag_raw = $_GET['link_tag'] ?? '';
$admin_link_tag = is_string($admin_link_tag_raw) ? trim(substr($admin_link_tag_raw, 0, 120)) : '';
$admin_link_category_raw = $_GET['link_category'] ?? '';
$admin_link_category = is_string($admin_link_category_raw) && in_array($admin_link_category_raw, $link_categories, true)
    ? $admin_link_category_raw
    : '';
$admin_link_tier_raw = $_GET['link_tier'] ?? '';
$admin_link_tier = is_string($admin_link_tier_raw) && in_array($admin_link_tier_raw, $link_required_tiers, true)
    ? $admin_link_tier_raw
    : '';
$all_tags = get_all_tags();
$admin_links = get_admin_links($admin_link_search, $admin_link_sort, $admin_link_tag, $admin_link_category, $admin_link_tier);

$initial_edit_link_id = null;
$admin_link_editor_links = [];
foreach ($admin_links as $link) {
    $admin_link_editor_links[(string)$link['id']] = admin_link_editor_data($link);
}
if (isset($_GET['edit_link_id'])) {
    $requested_edit_link_id = filter_var($_GET['edit_link_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($requested_edit_link_id) {
        $initial_edit_link_id = (int)$requested_edit_link_id;
        if (!isset($admin_link_editor_links[(string)$initial_edit_link_id])) {
            $edit_link = get_link_by_id($initial_edit_link_id);
            if ($edit_link) {
                $admin_link_editor_links[(string)$edit_link['id']] = admin_link_editor_data($edit_link);
            }
        }
    }
    $active_tab = 'links';
}
if (isset($_GET['tab'])) {
    $active_tab = $_GET['tab'];
}
if ($admin_link_search !== '' || $admin_link_tag !== '' || $admin_link_category !== '' || $admin_link_tier !== '' || isset($_GET['link_sort'])) {
    $active_tab = 'links';
}

$releaseStats = [];
foreach ($releases as $r) {
    $releaseStats[$r['id']] = ['name' => $r['name'], 'available' => 0, 'claimed' => 0];
}
foreach ($counts as $c) {
    if (isset($releaseStats[$c['release_id']])) {
        if ($c['status'] === 'available') $releaseStats[$c['release_id']]['available'] = (int)$c['c'];
        if ($c['status'] === 'claimed') $releaseStats[$c['release_id']]['claimed'] = (int)$c['c'];
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Admin - Bandcamp Codes</title>

  <!-- Favicons -->
  <link rel="apple-touch-icon" sizes="180x180" href="../favicons/apple-touch-icon.png">
  <link rel="icon" type="image/png" sizes="32x32" href="../favicons/favicon-32x32.png">
  <link rel="icon" type="image/png" sizes="16x16" href="../favicons/favicon-16x16.png">
  <link rel="manifest" href="../favicons/site.webmanifest">
  <link rel="mask-icon" href="../favicons/safari-pinned-tab.svg" color="#56d364">
  <meta name="msapplication-TileColor" content="#0e0f13">
  <meta name="theme-color" content="#0e0f13">

<style>
    :root { --bg:#0e0f13; --panel:#151822; --text:#e6e6e6; --muted:#a0a4b8; --accent:#56d364; --acccent-secondary: #d1d356; --danger:#ff6b6b; --warn:#f7b500; --border:#222536; --radius:10px; --spacing:16px; font-family: system-ui,-apple-system,Segoe UI,Roboto,Ubuntu,Cantarell,Noto Sans,sans-serif; }
    html,body{background:var(--bg);color:var(--text);margin:0}
    header, main { max-width: 1440px; margin: 0 auto; padding: calc(var(--spacing) * 2) var(--spacing); }
    .panel{background:var(--panel);border:1px solid var(--border);border-radius:var(--radius);padding:calc(var(--spacing)*1.5)}
    .grid{display:grid;gap:var(--spacing)}
    @media(min-width:768px){.grid{grid-template-columns:1fr 1fr}}
    input, select, textarea { background: var(--bg); color: var(--text); border: 1px solid var(--border); padding: 8px; border-radius: 6px; width: 100%; box-sizing: border-box; font: inherit; }
    textarea { min-height: 160px; resize: vertical; line-height: 1.45; }
    input[type=file]{display:block;margin-top:8px; padding: 0; border: 0;}
    .field-help{margin:8px 0 0;font-size:.9rem;color:var(--muted)}
    .admin-downloads{display:grid;gap:10px}
    .admin-download-row{display:grid;gap:8px;align-items:end}
    @media(min-width:600px){.admin-download-row{grid-template-columns:minmax(0,1fr) minmax(0,2fr) auto}}
    .admin-downloads .btn{justify-self:start}
    .checkbox-label{display:flex;align-items:center;gap:8px;margin-top:8px;color:var(--muted)}
    .checkbox-label input{width:auto}
    .link-image-preview{margin-top:10px;max-width:240px;aspect-ratio:16/9;border:1px solid var(--border);border-radius:8px;overflow:hidden;background:var(--bg)}
    .link-image-preview img{display:block;width:100%;height:100%;object-fit:cover}
    .btn{display:inline-block;background:var(--accent);color:#051b0a;padding:10px 14px;border-radius:8px;font-weight:600;border:0; cursor: pointer; text-decoration: none;}
    .btn.small{padding:5px 9px;font-size:12px}
    .btn.warn{background:var(--warn);color:#241a00}
    .btn.danger{background:var(--danger);color:#2b0000;}
    .muted{color:var(--muted)}
    table{width:100%;border-collapse:collapse}
    th,td{padding:8px;border-bottom:1px solid var(--border); text-align: left;}
    .admin-link-filters{display:grid;gap:10px;align-items:end}
    @media(min-width:768px){.admin-link-filters{grid-template-columns:2fr 1fr 1fr 1fr 1fr auto}}
    .admin-table-wrapper{max-height:650px;overflow:auto;border:1px solid var(--border);border-radius:8px}
    .admin-table{min-width:980px}
    .admin-table th{position:sticky;top:0;background:var(--panel);z-index:1;color:var(--muted);font-size:.85rem}
    .admin-table td{vertical-align:top}
    .admin-table th:last-child,.admin-table td:last-child{position:sticky;right:0;background:var(--panel);z-index:2;box-shadow:-10px 0 16px rgba(14,15,19,.72)}
    .admin-table th:last-child{z-index:3}
    .admin-table a{color:var(--accent);font-weight:600;text-decoration:none}
    .admin-table a:hover,.admin-table a:focus{text-decoration:underline}
    .admin-table a.btn:hover,.admin-table a.btn:focus{text-decoration:none}
    .admin-title-cell{min-width:180px}
    .admin-date-cell{white-space:nowrap}
    .tag-chip{display:inline-block;margin:0 4px 4px 0;padding:2px 7px;border:1px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text);font-size:.82rem}
    .admin-actions{display:flex;gap:6px;align-items:center}
    .admin-link-toolbar{display:flex;align-items:flex-start;justify-content:space-between;gap:var(--spacing);flex-wrap:wrap}
    .admin-link-toolbar h2{margin-bottom:0}
    .stack > * + * { margin-top: var(--spacing); }
    body.admin-modal-open{overflow:hidden}
    .admin-modal[hidden]{display:none}
    .admin-modal{position:fixed;inset:0;z-index:1000;display:grid;place-items:center;padding:var(--spacing)}
    .admin-modal-backdrop{position:absolute;inset:0;background:rgba(0,0,0,.76)}
    .admin-modal-dialog{position:relative;z-index:1;width:min(760px,100%);max-height:calc(100vh - 32px);display:grid;grid-template-rows:auto minmax(0,1fr);background:var(--panel);border:1px solid var(--border);border-radius:8px;box-shadow:0 18px 60px rgba(0,0,0,.48);overflow:hidden}
    .admin-modal-header{display:flex;align-items:center;justify-content:space-between;gap:var(--spacing);padding:16px 18px;border-bottom:1px solid var(--border)}
    .admin-modal-header h2{margin:0}
    .admin-modal-close{width:36px;height:36px;border:1px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text);font-size:24px;line-height:1;cursor:pointer}
    .admin-modal-close:hover,.admin-modal-close:focus{border-color:var(--accent);color:var(--accent)}
    .admin-modal-body{overflow:auto;padding:18px}
    .admin-modal-error{margin:0;padding:10px 12px;border:1px solid var(--danger);border-radius:8px;color:var(--danger);background:rgba(255,107,107,.08)}
    .admin-modal-error[hidden]{display:none}
    .admin-form-actions{display:flex;align-items:center;gap:10px;flex-wrap:wrap;position:sticky;bottom:-18px;margin:0 -18px -18px;padding:14px 18px;background:linear-gradient(180deg,rgba(21,24,34,.92),var(--panel));border-top:1px solid var(--border)}
    .admin-secondary-button{background:var(--muted);color:#101219}
    .admin-save-status{color:var(--muted)}
    
    /* Tabs */
    .tab-nav { display:flex; gap: var(--spacing); border-bottom:1px solid var(--border); padding-bottom: var(--spacing); margin-bottom: var(--spacing); }
    .tab-btn { background: var(--panel); color: var(--text); border: 1px solid var(--border); padding: 8px 16px; border-radius: 6px; cursor: pointer; font-weight: 600; font-size: 1rem; }
    .tab-btn:hover { background: var(--border); }
    .tab-btn.active { background: var(--acccent-secondary); color: #051b0a; border-color: var(--acccent-secondary); }
    .tab-content { display: none; }
    .tab-content.active { display: block; }
  </style>
</head>
<body>
<header>
  <h1>Admin: Codes</h1>
  <p class="muted">Manage releases, codes, and links.</p>
</header>

<main>
  <nav class="tab-nav">
    <button class="tab-btn <?= $active_tab === 'releases' ? 'active' : '' ?>" onclick="openTab('releases')">Releases</button>
    <button class="tab-btn <?= $active_tab === 'import' ? 'active' : '' ?>" onclick="openTab('import')">Import Codes</button>
    <button class="tab-btn <?= $active_tab === 'links' ? 'active' : '' ?>" onclick="openTab('links')">Links</button>
    <button class="tab-btn <?= $active_tab === 'members' ? 'active' : '' ?>" onclick="openTab('members')">YouTube Members</button>
    <button class="tab-btn <?= $active_tab === 'github' ? 'active' : '' ?>" onclick="openTab('github')">GitHub Import</button>
  </nav>

  <?php if ($msg): ?>
    <div class="panel" id="adminFlash" style="margin-bottom: var(--spacing); border-color: var(--accent);">
        <p style="margin:0; color: var(--accent);"><?= htmlspecialchars($msg) ?></p>
        <?php if ($flash_short_url): ?>
        <p style="margin:8px 0 0;">
          <a href="<?= htmlspecialchars($flash_short_url) ?>" target="_blank" rel="noopener noreferrer"><?= htmlspecialchars($flash_short_url) ?></a>
        </p>
        <?php endif; ?>
        <?php if ($stats): ?>
        <ul class="muted" style="margin-bottom:0;">
          <li>Inserted: <?= (int)$stats['inserted'] ?></li>
          <li>Skipped (duplicates): <?= (int)$stats['skipped'] ?></li>
        </ul>
        <?php endif; ?>
    </div>
  <?php endif; ?>

  <!-- RELEASES TAB -->
  <div id="releases" class="tab-content <?= $active_tab === 'releases' ? 'active' : '' ?>">
    <div class="grid">
        <section class="panel stack">
            <h2>Create New Release</h2>
            <form method="post" enctype="multipart/form-data" class="stack">
                <div>
                    <label for="new_release_name">Release Name</label>
                    <input id="new_release_name" name="new_release_name" type="text" required>
                </div>
                <div>
                    <label for="new_release_desc">Description (Optional)</label>
                    <input id="new_release_desc" name="new_release_desc" type="text">
                </div>
                <div>
                    <label for="new_release_bandcamp_url">Bandcamp URL (Optional)</label>
                    <input id="new_release_bandcamp_url" name="new_release_bandcamp_url" type="url" placeholder="https://artist.bandcamp.com/album/name">
                </div>
                <div><button class="btn" type="submit">Create Release</button></div>
            </form>
        </section>
        <section class="panel stack">
            <h2>Release Stats</h2>
            <table>
              <thead><tr><th>Release</th><th>Available</th><th>Claimed</th></tr></thead>
              <tbody>
                <?php if (empty($releaseStats)): ?>
                    <tr><td colspan="3" class="muted">No releases found. Create one to begin.</td></tr>
                <?php else: ?>
                    <?php foreach ($releaseStats as $stat): ?>
                    <tr>
                        <td><?= htmlspecialchars($stat['name']) ?></td>
                        <td><?= $stat['available'] ?></td>
                        <td><?= $stat['claimed'] ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
        </section>
    </div>
  </div>

  <!-- IMPORT TAB -->
  <div id="import" class="tab-content <?= $active_tab === 'import' ? 'active' : '' ?>">
    <section class="panel stack" style="max-width: 600px;">
        <h2>Upload Codes</h2>
        <p class="muted">Upload a CSV file containing Bandcamp codes. The file should have one code per line.</p>
        <form method="post" enctype="multipart/form-data" class="stack">
          <div>
            <label for="release_id">Select Release</label>
            <select id="release_id" name="release_id" required>
              <option value="">-- Please select --</option>
              <?php foreach ($releases as $release): ?>
                <option value="<?= $release['id'] ?>"><?= htmlspecialchars($release['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label for="csv">CSV file (one code per line)</label>
            <input id="csv" name="csv" type="file" accept=".csv,text/csv" required>
          </div>
          <div style="margin-top:12px"><button class="btn" type="submit">Import Codes</button></div>
        </form>
    </section>
  </div>

  <!-- MEMBERS TAB -->
  <div id="members" class="tab-content <?= $active_tab === 'members' ? 'active' : '' ?>">
    <section class="panel stack" style="max-width: 600px;">
        <h2>Import YouTube Members</h2>
        <p class="muted">Upload the <code>members.csv</code> exported from YouTube Studio to grant access manually.</p>
        <form method="post" enctype="multipart/form-data" class="stack">
          <div>
            <label for="members_csv">CSV file (YouTube Export)</label>
            <input id="members_csv" name="members_csv" type="file" accept=".csv,text/csv" required>
          </div>
          <div style="margin-top:12px"><button class="btn" type="submit">Import Members</button></div>
        </form>
    </section>
  </div>

  <!-- LINKS TAB -->
  <div id="links" class="tab-content <?= $active_tab === 'links' ? 'active' : '' ?>">
    <div class="stack admin-links-layout">
        <section class="panel stack">
            <div class="admin-link-toolbar">
                <div>
                    <h2>Existing Links</h2>
                    <p class="muted" id="adminLinkCount" style="margin: 6px 0 0;"><?= count($admin_links) ?> link<?= count($admin_links) === 1 ? '' : 's' ?> shown.</p>
                </div>
                <button class="btn" type="button" data-open-link-editor="create">New Link</button>
            </div>
            <p class="muted" style="margin: 0;">Deleting a dispenser link does not revoke its existing short URL. The shortener keeps click history for analytics.</p>
            <form method="post" style="margin: 0;">
                <button class="btn small" type="submit" name="match_blog_posts" value="1">Match Blog Posts</button>
                <span class="muted" style="margin-left: 8px;">Fills empty blog URLs from local polarity.me markdown posts.</span>
            </form>
            <form method="get" class="admin-link-filters">
                <input type="hidden" name="tab" value="links">
                <div>
                    <label for="link_q">Search Links</label>
                    <input id="link_q" name="link_q" type="search" placeholder="Title, description, URL, blog, tier, tag..." value="<?= htmlspecialchars($admin_link_search) ?>">
                </div>
                <div>
                    <label for="link_tag">Tag</label>
                    <select id="link_tag" name="link_tag">
                        <option value="">All tags</option>
                        <?php foreach ($all_tags as $tag): ?>
                            <option value="<?= htmlspecialchars($tag['slug']) ?>" <?= $admin_link_tag === $tag['slug'] ? 'selected' : '' ?>><?= htmlspecialchars($tag['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="link_category">Type</label>
                    <select id="link_category" name="link_category">
                        <option value="">All types</option>
                        <?php foreach ($link_categories as $cat): ?>
                            <option value="<?= htmlspecialchars($cat) ?>" <?= $admin_link_category === $cat ? 'selected' : '' ?>><?= htmlspecialchars($cat) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="link_tier">Tier</label>
                    <select id="link_tier" name="link_tier">
                        <option value="">All tiers</option>
                        <?php foreach ($link_required_tiers as $tier): ?>
                            <option value="<?= htmlspecialchars($tier) ?>" <?= $admin_link_tier === $tier ? 'selected' : '' ?>><?= htmlspecialchars($tier) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="link_sort">Sort</label>
                    <select id="link_sort" name="link_sort">
                        <option value="content_desc" <?= $admin_link_sort === 'content_desc' ? 'selected' : '' ?>>Content Date: newest</option>
                        <option value="content_asc" <?= $admin_link_sort === 'content_asc' ? 'selected' : '' ?>>Content Date: oldest</option>
                        <option value="entry_desc" <?= $admin_link_sort === 'entry_desc' ? 'selected' : '' ?>>Entry Date: newest</option>
                        <option value="entry_asc" <?= $admin_link_sort === 'entry_asc' ? 'selected' : '' ?>>Entry Date: oldest</option>
                    </select>
                </div>
                <div>
                    <button class="btn" type="submit">Search</button>
                    <?php if ($admin_link_search !== '' || $admin_link_tag !== '' || $admin_link_category !== '' || $admin_link_tier !== '' || $admin_link_sort !== 'content_desc'): ?>
                        <a class="btn small" style="background: var(--muted); margin-left: 6px;" href="?tab=links">Clear</a>
                    <?php endif; ?>
                </div>
            </form>
            <div class="admin-table-wrapper">
                <table class="admin-table">
                    <thead><tr><th>Title</th><th>Category</th><th>Tags</th><th>Tier</th><th>Content Date</th><th>Entry Date</th><th>Public Page</th><th>Blog</th><th>Short URL</th><th>Actions</th></tr></thead>
                    <tbody>
                        <?php if (empty($admin_links)): ?>
                            <tr><td colspan="10" class="muted">No links match this view.</td></tr>
                        <?php else: ?>
                            <?php foreach ($admin_links as $link): ?>
                            <tr data-link-row="<?= (int)$link['id'] ?>">
                                <td class="admin-title-cell" data-link-cell="title"><?= htmlspecialchars($link['title']) ?><?= empty($link['is_active']) ? ' (Inactive)' : '' ?></td>
                                <td><span class="muted" data-link-cell="category"><?= htmlspecialchars($link['category']) ?></span></td>
                                <td data-link-cell="tags">
                                    <?php if (!empty($link['tag_names'])): ?>
                                        <?php foreach (explode(', ', $link['tag_names']) as $tag_name): ?>
                                            <span class="tag-chip"><?= htmlspecialchars($tag_name) ?></span>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <span class="muted">None</span>
                                    <?php endif; ?>
                                </td>
                                <td><span class="muted" data-link-cell="tier"><?= htmlspecialchars($link['required_tier']) ?></span></td>
                                <td class="admin-date-cell"><span class="muted" data-link-cell="content_date"><?= ($link['featured_order'] ? '★ ' . (int)$link['featured_order'] . ' · ' : '') . htmlspecialchars($link['content_date'] ?: 'None') ?></span></td>
                                <td class="admin-date-cell"><span class="muted"><?= htmlspecialchars(substr((string)$link['created_at'], 0, 10)) ?></span></td>
                                <td>
                                    <a href="../<?= htmlspecialchars(public_link_path($link)) ?>" target="_blank" rel="noopener noreferrer" data-link-cell="public">Open</a>
                                </td>
                                <td data-link-cell="blog">
                                    <?php if (!empty($link['blog_post_url'])): ?>
                                        <a href="<?= htmlspecialchars($link['blog_post_url']) ?>" target="_blank" rel="noopener noreferrer">Blog</a>
                                    <?php else: ?>
                                        <span class="muted">None</span>
                                    <?php endif; ?>
                                </td>
                                <td data-link-cell="short">
                                    <?php if (!empty($link['short_url'])): ?>
                                        <a href="<?= htmlspecialchars($link['short_url']) ?>" target="_blank" rel="noopener noreferrer"><?= htmlspecialchars($link['short_code'] ?: $link['short_url']) ?></a>
                                    <?php else: ?>
                                        <span class="muted">Not created</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="admin-actions">
                                    <?php
                                        $edit_params = [
                                            'tab' => 'links',
                                            'edit_link_id' => $link['id'],
                                            'link_q' => $admin_link_search,
                                            'link_tag' => $admin_link_tag,
                                            'link_category' => $admin_link_category,
                                            'link_tier' => $admin_link_tier,
                                            'link_sort' => $admin_link_sort,
                                        ];
                                    ?>
                                    <a href="?<?= htmlspecialchars(http_build_query($edit_params)) ?>" class="btn small warn" data-open-link-editor="edit" data-link-id="<?= (int)$link['id'] ?>">Edit</a>
                                    <form method="post" style="display:inline; margin:0;" data-link-status-form>
                                        <input type="hidden" name="status_link_id" value="<?= (int)$link['id'] ?>">
                                        <input type="hidden" name="is_active" value="<?= empty($link['is_active']) ? '1' : '0' ?>">
                                        <input type="hidden" name="link_status_token" value="<?= htmlspecialchars($link_status_token) ?>">
                                        <button type="submit" class="btn small"><?= empty($link['is_active']) ? 'Activate' : 'Deactivate' ?></button>
                                    </form>
                                    <form method="post" style="display:inline; margin:0;">
                                        <input type="hidden" name="delete_link_id" value="<?= $link['id'] ?>">
                                        <input type="hidden" name="return_link_q" value="<?= htmlspecialchars($admin_link_search) ?>">
                                        <input type="hidden" name="return_link_tag" value="<?= htmlspecialchars($admin_link_tag) ?>">
                                        <input type="hidden" name="return_link_category" value="<?= htmlspecialchars($admin_link_category) ?>">
                                        <input type="hidden" name="return_link_tier" value="<?= htmlspecialchars($admin_link_tier) ?>">
                                        <input type="hidden" name="return_link_sort" value="<?= htmlspecialchars($admin_link_sort) ?>">
                                        <button type="submit" class="btn small danger">Delete</button>
                                    </form>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
    <div class="admin-modal" id="linkEditorModal" role="dialog" aria-modal="true" aria-labelledby="linkEditorTitle" hidden>
        <div class="admin-modal-backdrop" data-close-link-editor></div>
        <div class="admin-modal-dialog">
            <div class="admin-modal-header">
                <h2 id="linkEditorTitle">Create Link</h2>
                <button class="admin-modal-close" type="button" data-close-link-editor aria-label="Close link editor">&times;</button>
            </div>
            <div class="admin-modal-body">
                <form id="linkEditorForm" method="post" enctype="multipart/form-data" class="stack">
                    <input type="hidden" id="editor_link_id" name="link_id" value="">
                    <input type="hidden" name="return_link_q" value="<?= htmlspecialchars($admin_link_search) ?>">
                    <input type="hidden" name="return_link_tag" value="<?= htmlspecialchars($admin_link_tag) ?>">
                    <input type="hidden" name="return_link_category" value="<?= htmlspecialchars($admin_link_category) ?>">
                    <input type="hidden" name="return_link_tier" value="<?= htmlspecialchars($admin_link_tier) ?>">
                    <input type="hidden" name="return_link_sort" value="<?= htmlspecialchars($admin_link_sort) ?>">
                    <?php if ($shortener_enabled): ?>
                        <p class="muted" style="margin: 0;">Shortener enabled. New links will use <?= htmlspecialchars($shortener_cfg['base_url']) ?>.</p>
                    <?php else: ?>
                        <p class="muted" style="margin: 0;">Shortener disabled. Add the `shortener` config block in `dispenser/config.php` to start tracking downloads via polarity.me.</p>
                    <?php endif; ?>
                    <p class="admin-modal-error" id="linkEditorError" hidden></p>
                    <div>
                        <label for="new_link_title">Title</label>
                        <input id="new_link_title" name="new_link_title" type="text" required>
                    </div>
                    <div>
                        <label for="new_link_desc">Description</label>
                        <textarea id="new_link_desc" name="new_link_desc"></textarea>
                        <p class="field-help">Supports simple markdown: # Heading, ## Heading, **bold**, [text](https://example.com), and - bullet.</p>
                    </div>
                    <div>
                        <label for="new_link_url">Primary Download or Destination URL</label>
                        <input id="new_link_url" name="new_link_url" type="url">
                        <p class="field-help">Short links apply to this URL.</p>
                    </div>
                    <div>
                        <label for="new_link_download_label">Primary Button Label (Optional)</label>
                        <input id="new_link_download_label" name="new_link_download_label" type="text" maxlength="120" placeholder="Download">
                    </div>
                    <div class="admin-downloads" role="group" aria-label="Additional downloads">
                        <strong>Additional Downloads</strong>
                        <div class="admin-downloads" id="linkAdditionalDownloads"></div>
                        <button type="button" class="btn small admin-secondary-button" id="linkAddDownload">Add Download</button>
                        <p class="field-help">All downloads use the same tier. Additional downloads use the URLs entered here.</p>
                        <template id="linkDownloadTemplate">
                            <div class="admin-download-row">
                                <label>Button Label <input type="text" data-download-label maxlength="120" required></label>
                                <label>Download URL <input type="url" data-download-url maxlength="2048" required></label>
                                <button type="button" class="btn small admin-secondary-button" data-remove-download>Remove</button>
                            </div>
                        </template>
                    </div>
                    <div>
                        <label for="link_short_status">Short Link Code</label>
                        <input id="link_short_status" name="shortlink_code" type="text" value="" maxlength="32" pattern="[A-Za-z0-9_-]{1,32}">
                        <p class="muted" id="link_short_status_help" style="margin: 8px 0 0;"></p>
                    </div>
                    <div>
                        <label for="shortlink_delivery_type">Short Link Delivery</label>
                        <select id="shortlink_delivery_type" name="shortlink_delivery_type">
                            <?php foreach ($shortlink_delivery_types as $value => $label): ?>
                                <option value="<?= htmlspecialchars($value) ?>" <?= $value === 'redirect' ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div id="link_public_page_field" hidden>
                        <label for="link_public_page">Public Page</label>
                        <input id="link_public_page" type="text" value="" readonly>
                        <p class="muted" style="margin: 8px 0 0;">
                            <a id="link_public_page_anchor" href="#" target="_blank" rel="noopener noreferrer">Open public page</a>
                        </p>
                    </div>
                    <div>
                        <label for="new_link_youtube_url">YouTube URL (Optional)</label>
                        <input id="new_link_youtube_url" name="new_link_youtube_url" type="url">
                    </div>
                    <div>
                        <label for="new_link_video_tier">Video Access</label>
                        <select id="new_link_video_tier" name="new_link_video_tier">
                            <option value="">Public</option>
                            <?php foreach ($link_required_tiers as $tier): ?>
                                <option value="<?= htmlspecialchars($tier) ?>"><?= htmlspecialchars($tier) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="field-help">Free requires a login. Use an unlisted video and review any old short links or public posts that share its URL.</p>
                    </div>
                    <div>
                        <label for="new_link_image">Image Override (Optional)</label>
                        <input id="new_link_image" name="new_link_image" type="file" accept="image/jpeg,image/png,image/webp,image/gif">
                        <p class="muted" style="margin: 8px 0 0;">Images are cropped to 16:9. Locked videos use this image or a lock screen.</p>
                        <div class="link-image-preview" id="link_image_preview" hidden>
                            <img id="link_image_preview_img" src="" alt="">
                        </div>
                        <label class="checkbox-label" id="remove_link_image_label" hidden>
                            <input id="remove_link_image" type="checkbox" name="remove_link_image" value="1">
                            Remove current image
                        </label>
                    </div>
                    <div>
                        <label for="new_link_patreon_url">Patreon Post URL (Optional)</label>
                        <input id="new_link_patreon_url" name="new_link_patreon_url" type="url">
                    </div>
                    <div>
                        <label for="new_link_blog_url">Blog Post URL (Optional)</label>
                        <input id="new_link_blog_url" name="new_link_blog_url" type="url">
                        <p class="field-help">Public videos can auto-match from YouTube or Patreon. Only add a blog URL to a gated video if the post keeps the video URL private.</p>
                    </div>
                    <div>
                        <label for="featured_order">Featured position</label>
                        <input id="featured_order" name="featured_order" type="number" min="1" max="999" placeholder="Unpinned">
                        <p class="field-help">1 comes first. Clear to unpin.</p>
                    </div>
                    <div>
                        <label for="version_label">Version (optional)</label>
                        <input id="version_label" name="version_label" maxlength="40" placeholder="v1.0.0">
                    </div>
                    <div>
                        <label><input id="direct_link" type="checkbox" name="direct_link" value="1"> Open public destination from card (Free only)</label>
                        <label><input id="bump" type="checkbox" name="bump" value="1"> Move to top of Latest on save</label>
                    </div>
                    <div>
                        <label for="new_link_date">Content Date (Optional)</label>
                        <input id="new_link_date" name="new_link_date" type="date">
                    </div>
                    <div>
                        <label for="new_link_category">Category</label>
                        <select id="new_link_category" name="new_link_category" required>
                            <?php foreach ($link_categories as $cat): ?>
                                <option value="<?= htmlspecialchars($cat) ?>" <?= $cat === 'Project' ? 'selected' : '' ?>><?= htmlspecialchars($cat) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="new_link_tags">Tags</label>
                        <input id="new_link_tags" name="new_link_tags" type="text" list="existing_link_tags" placeholder="compressor, reverb, ableton live">
                        <datalist id="existing_link_tags">
                            <?php foreach ($all_tags as $tag): ?>
                                <option value="<?= htmlspecialchars($tag['name']) ?>"></option>
                            <?php endforeach; ?>
                        </datalist>
                        <p class="field-help">Use commas to group links by reusable admin tags. Start typing an existing tag to reuse it.</p>
                    </div>
                    <div>
                        <label for="new_link_tier">Download or Destination Tier</label>
                        <select id="new_link_tier" name="new_link_tier" required>
                            <?php foreach ($link_required_tiers as $tier): ?>
                                <option value="<?= htmlspecialchars($tier) ?>" <?= $tier === 'Gold' ? 'selected' : '' ?>><?= htmlspecialchars($tier) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="link_release_id">Optional: Link to Release</label>
                        <select id="link_release_id" name="link_release_id">
                            <option value="">-- None --</option>
                            <?php foreach ($releases as $release): ?>
                                <option value="<?= $release['id'] ?>"><?= htmlspecialchars($release['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="admin-form-actions">
                        <button class="btn" id="linkEditorSubmit" type="submit">Create Link</button>
                        <button class="btn admin-secondary-button" type="button" data-close-link-editor>Close</button>
                        <span class="admin-save-status" id="linkEditorSaveStatus" aria-live="polite"></span>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <script type="application/json" id="adminLinkEditorData"><?= json_encode($admin_link_editor_links, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?></script>
  </div>

  <!-- GITHUB IMPORT TAB -->
  <div id="github" class="tab-content <?= $active_tab === 'github' ? 'active' : '' ?>">
    <section class="panel stack">
        <h2>Import from GitHub</h2>
        <form method="post" class="stack">
            <div>
                <label for="github_repo">Repository (owner/repo)</label>
                <input id="github_repo" name="github_repo" type="text" placeholder="e.g. polarity/bitwig-presets" value="<?= htmlspecialchars($github_repo) ?>" required>
            </div>
            <div>
                <label for="github_path">Path (optional)</label>
                <input id="github_path" name="github_path" type="text" placeholder="e.g. Presets/Bass" value="<?= htmlspecialchars($github_path) ?>">
            </div>
            <div>
                <button class="btn" type="submit" name="fetch_github">Fetch Files</button>
            </div>
        </form>
    </section>

    <?php if (!empty($github_files)): ?>
    <section class="panel stack" style="margin-top: var(--spacing);">
        <h3>Files Found</h3>
        <form method="post">
            <input type="hidden" name="hidden_repo" value="<?= htmlspecialchars($github_repo) ?>">
            <input type="hidden" name="import_github_files" value="1">
            <div style="max-height: 500px; overflow-y: auto;">
                <table>
                    <thead>
                        <tr>
                            <th><input type="checkbox" onclick="toggleAll(this)"></th>
                            <th>Name</th>
                            <th>Path</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($github_files as $f): ?>
                        <?php 
                            $f_title = pathinfo($f['name'], PATHINFO_FILENAME);
                            
                            // Match based on filename and parent directory (if available)
                            $path_parts = explode('/', $f['path']);
                            $suffix = count($path_parts) > 1 
                                ? $path_parts[count($path_parts)-2] . '/' . $path_parts[count($path_parts)-1] 
                                : $f['name'];
                            
                            $is_imported = isset($existing_presets[strtolower($f_title)]);
                            
                            if (!$is_imported) {
                                foreach ($existing_urls as $u) {
                                    $u_decoded = urldecode($u);
                                    // Check exact URL or suffix match
                                    if ($u === $f['download_url'] || $u_decoded === $f['download_url'] || 
                                        (strlen($u) >= strlen($suffix) && substr($u, -strlen($suffix)) === $suffix) || 
                                        (strlen($u_decoded) >= strlen($suffix) && substr($u_decoded, -strlen($suffix)) === $suffix)) {
                                        $is_imported = true;
                                        break;
                                    }
                                }
                            }
                        ?>
                        <tr>
                            <td>
                                <?php if ($is_imported): ?>
                                    <span style="color: var(--accent); font-weight: bold;">&#10003;</span>
                                <?php else: ?>
                                    <input type="checkbox" name="import_files[]" value="<?= htmlspecialchars($f['name'] . '|' . $f['path'] . '|' . $f['download_url']) ?>">
                                <?php endif; ?>
                            </td>
                            <td class="<?= $is_imported ? 'muted' : '' ?>">
                                <?= htmlspecialchars($f['name']) ?>
                                <?php if ($is_imported): ?>
                                    <span class="muted" style="font-size: 0.8em; margin-left: 8px;">(Imported)</span>
                                <?php endif; ?>
                            </td>
                            <td class="muted"><?= htmlspecialchars($f['path']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div style="margin-top: var(--spacing);">
                <button class="btn" type="submit">Import Selected</button>
            </div>
        </form>
    </section>
    <script>
    function toggleAll(source) {
        checkboxes = document.getElementsByName('import_files[]');
        for(var i=0, n=checkboxes.length;i<n;i++) {
            checkboxes[i].checked = source.checked;
        }
    }
    </script>
    <?php endif; ?>
  </div>

</main>

<script>
function openTab(tabName) {
    // Hide all tab content
    const contents = document.querySelectorAll('.tab-content');
    contents.forEach(c => c.classList.remove('active'));
    
    // Deactivate all buttons
    const btns = document.querySelectorAll('.tab-btn');
    btns.forEach(b => b.classList.remove('active'));
    
    // Show selected tab
    document.getElementById(tabName).classList.add('active');
    
    // Activate button (find by onclick attribute or similar, but simpler to just loop)
    // We can find the button that called this, but since we are calling from onclick, 
    // let's just find the button that corresponds to the tabName.
    // Actually, let's just use the event target if we passed it, but we didn't.
    // Let's just select by text content or index? No.
    // Let's just add an ID to buttons or select by onclick attribute.
    const activeBtn = document.querySelector(`button[onclick="openTab('${tabName}')"]`);
    if(activeBtn) activeBtn.classList.add('active');

    // Update URL without reload to persist state if user refreshes (optional but nice)
    const url = new URL(window.location);
    url.searchParams.set('tab', tabName);
    window.history.pushState({}, '', url);
}

(function initLinkEditor() {
    const dataNode = document.getElementById('adminLinkEditorData');
    const modal = document.getElementById('linkEditorModal');
    const form = document.getElementById('linkEditorForm');
    if (!dataNode || !modal || !form) return;

    const links = JSON.parse(dataNode.textContent || '{}');
    const shortenerEnabled = <?= $shortener_enabled ? 'true' : 'false' ?>;
    const initialEditLinkId = <?= $initial_edit_link_id !== null ? (int)$initial_edit_link_id : 'null' ?>;
    const modalTitle = document.getElementById('linkEditorTitle');
    const submitButton = document.getElementById('linkEditorSubmit');
    const linkIdField = document.getElementById('editor_link_id');
    const shortStatus = document.getElementById('link_short_status');
    const shortStatusHelp = document.getElementById('link_short_status_help');
    const deliveryTypeField = document.getElementById('shortlink_delivery_type');
    const additionalDownloads = document.getElementById('linkAdditionalDownloads');
    const downloadTemplate = document.getElementById('linkDownloadTemplate');
    const addDownloadButton = document.getElementById('linkAddDownload');
    const publicField = document.getElementById('link_public_page_field');
    const publicInput = document.getElementById('link_public_page');
    const publicAnchor = document.getElementById('link_public_page_anchor');
    const imagePreview = document.getElementById('link_image_preview');
    const imagePreviewImg = document.getElementById('link_image_preview_img');
    const removeImageLabel = document.getElementById('remove_link_image_label');
    const removeImage = document.getElementById('remove_link_image');
    const editorError = document.getElementById('linkEditorError');
    const saveStatus = document.getElementById('linkEditorSaveStatus');
    const linkCount = document.getElementById('adminLinkCount');

    function getField(id) {
        return document.getElementById(id);
    }

    function setValue(id, value) {
        const field = getField(id);
        if (field) field.value = value || '';
    }

    function setText(node, text) {
        if (node) node.textContent = text || '';
    }

    function showEditorError(message) {
        if (!editorError) return;
        editorError.textContent = message || 'Something went wrong.';
        editorError.hidden = false;
    }

    function clearEditorStatus() {
        if (editorError) {
            editorError.textContent = '';
            editorError.hidden = true;
        }
        setText(saveStatus, '');
    }

    function showNotice(message, shortUrl) {
        let flash = document.getElementById('adminFlash');
        const main = document.querySelector('main');
        const nav = document.querySelector('.tab-nav');
        if (!flash && main && nav) {
            flash = document.createElement('div');
            flash.id = 'adminFlash';
            flash.className = 'panel';
            flash.style.marginBottom = 'var(--spacing)';
            flash.style.borderColor = 'var(--accent)';
            nav.insertAdjacentElement('afterend', flash);
        }
        if (!flash) return;

        flash.replaceChildren();
        const messageNode = document.createElement('p');
        messageNode.style.margin = '0';
        messageNode.style.color = 'var(--accent)';
        messageNode.textContent = message || 'Link saved.';
        flash.appendChild(messageNode);

        if (shortUrl) {
            const shortNode = document.createElement('p');
            shortNode.style.margin = '8px 0 0';
            const anchor = document.createElement('a');
            anchor.href = shortUrl;
            anchor.target = '_blank';
            anchor.rel = 'noopener noreferrer';
            anchor.textContent = shortUrl;
            shortNode.appendChild(anchor);
            flash.appendChild(shortNode);
        }
    }

    function setShortStatus(mode, link) {
        if (!shortStatus || !shortStatusHelp) return;

        if (!shortenerEnabled) {
            shortStatus.value = '';
            shortStatus.placeholder = 'Disabled in config';
            shortStatusHelp.textContent = 'Enable the shortener config to create tracked polarity.me URLs.';
            shortStatus.disabled = true;
            if (deliveryTypeField) deliveryTypeField.disabled = true;
        } else if (mode === 'edit' && link && link.short_url) {
            shortStatus.disabled = false;
            shortStatus.placeholder = 'Auto-generate';
            shortStatus.value = link.short_code || '';
            shortStatusHelp.textContent = 'Saving updates the short code, target URL, and delivery type. Current URL: ' + link.short_url;
            if (deliveryTypeField) deliveryTypeField.disabled = false;
        } else if (mode === 'edit') {
            shortStatus.disabled = false;
            shortStatus.placeholder = 'Auto-generate';
            shortStatus.value = '';
            shortStatusHelp.textContent = 'This is a legacy link. Leave blank to generate a code, or enter one manually.';
            if (deliveryTypeField) deliveryTypeField.disabled = false;
        } else {
            shortStatus.disabled = false;
            shortStatus.placeholder = 'Auto-generate';
            shortStatus.value = '';
            shortStatusHelp.textContent = 'Leave blank to generate or reuse a code for this target URL, or enter one manually.';
            if (deliveryTypeField) deliveryTypeField.disabled = false;
        }
    }

    function setPublicPage(link) {
        if (!publicField || !publicInput || !publicAnchor) return;

        if (link && link.public_path) {
            const path = '../' + link.public_path;
            publicInput.value = path;
            publicAnchor.href = path;
            publicField.hidden = false;
        } else {
            publicInput.value = '';
            publicAnchor.href = '#';
            publicField.hidden = true;
        }
    }

    function setImagePreview(link) {
        const thumbPath = link && link.image_thumb_path ? link.image_thumb_path : '';
        if (imagePreview && imagePreviewImg) {
            imagePreview.hidden = thumbPath === '';
            imagePreviewImg.src = thumbPath ? '../' + thumbPath : '';
        }
        if (removeImageLabel) removeImageLabel.hidden = thumbPath === '';
        if (removeImage) removeImage.checked = false;
    }

    function mutedText(text) {
        const span = document.createElement('span');
        span.className = 'muted';
        span.textContent = text;
        return span;
    }

    function renderTagsCell(cell, link) {
        cell.replaceChildren();
        if (Array.isArray(link.tags) && link.tags.length) {
            link.tags.forEach((tag) => {
                const chip = document.createElement('span');
                chip.className = 'tag-chip';
                chip.textContent = tag;
                cell.appendChild(chip);
            });
        } else {
            cell.appendChild(mutedText('None'));
        }
    }

    function renderBlogCell(cell, link) {
        cell.replaceChildren();
        if (link.blog_post_url) {
            const anchor = document.createElement('a');
            anchor.href = link.blog_post_url;
            anchor.target = '_blank';
            anchor.rel = 'noopener noreferrer';
            anchor.textContent = 'Blog';
            cell.appendChild(anchor);
        } else {
            cell.appendChild(mutedText('None'));
        }
    }

    function renderShortCell(cell, link) {
        cell.replaceChildren();
        if (link.short_url) {
            const anchor = document.createElement('a');
            anchor.href = link.short_url;
            anchor.target = '_blank';
            anchor.rel = 'noopener noreferrer';
            anchor.textContent = link.short_code || link.short_url;
            cell.appendChild(anchor);
        } else {
            cell.appendChild(mutedText('Not created'));
        }
    }

    function updateRow(row, link) {
        const active = Number(link.is_active) === 1;
        setText(row.querySelector('[data-link-cell="title"]'), link.title + (active ? '' : ' (Inactive)'));
        const statusForm = row.querySelector('[data-link-status-form]');
        if (statusForm) {
            statusForm.querySelector('[name="status_link_id"]').value = link.id;
            statusForm.querySelector('[name="is_active"]').value = active ? '0' : '1';
            statusForm.querySelector('button').textContent = active ? 'Deactivate' : 'Activate';
        }
        setText(row.querySelector('[data-link-cell="category"]'), link.category);
        setText(row.querySelector('[data-link-cell="tier"]'), link.required_tier);
        setText(row.querySelector('[data-link-cell="content_date"]'), (link.featured_order ? '★ ' + link.featured_order + ' · ' : '') + (link.content_date || 'None'));

        const publicAnchor = row.querySelector('[data-link-cell="public"]');
        if (publicAnchor) publicAnchor.href = '../' + link.public_path;

        const tagsCell = row.querySelector('[data-link-cell="tags"]');
        if (tagsCell) renderTagsCell(tagsCell, link);

        const blogCell = row.querySelector('[data-link-cell="blog"]');
        if (blogCell) renderBlogCell(blogCell, link);

        const shortCell = row.querySelector('[data-link-cell="short"]');
        if (shortCell) renderShortCell(shortCell, link);

        const editLink = row.querySelector('[data-open-link-editor="edit"]');
        if (editLink) {
            editLink.dataset.linkId = link.id;
            const url = new URL(editLink.href, window.location.href);
            url.searchParams.set('edit_link_id', link.id);
            editLink.href = url.pathname + url.search;
        }

        const deleteInput = row.querySelector('input[name="delete_link_id"]');
        if (deleteInput) deleteInput.value = link.id;
    }

    function returnFilterValue(name) {
        const input = form.querySelector(`[name="${name}"]`);
        return input ? input.value : '';
    }

    function createActionCell(link) {
        const cell = document.createElement('td');
        const actions = document.createElement('div');
        actions.className = 'admin-actions';

        const edit = document.createElement('a');
        edit.className = 'btn small warn';
        edit.href = '?' + new URLSearchParams({
            tab: 'links',
            edit_link_id: link.id,
            link_q: returnFilterValue('return_link_q'),
            link_tag: returnFilterValue('return_link_tag'),
            link_category: returnFilterValue('return_link_category'),
            link_tier: returnFilterValue('return_link_tier'),
            link_sort: returnFilterValue('return_link_sort'),
        }).toString();
        edit.dataset.openLinkEditor = 'edit';
        edit.dataset.linkId = link.id;
        edit.textContent = 'Edit';
        edit.addEventListener('click', (event) => {
            if (openEditor('edit', link.id)) {
                event.preventDefault();
            }
        });

        const deleteForm = document.createElement('form');
        deleteForm.method = 'post';
        deleteForm.style.display = 'inline';
        deleteForm.style.margin = '0';
        [
            ['delete_link_id', link.id],
            ['return_link_q', returnFilterValue('return_link_q')],
            ['return_link_tag', returnFilterValue('return_link_tag')],
            ['return_link_category', returnFilterValue('return_link_category')],
            ['return_link_tier', returnFilterValue('return_link_tier')],
            ['return_link_sort', returnFilterValue('return_link_sort')],
        ].forEach(([name, value]) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;
            deleteForm.appendChild(input);
        });
        const deleteButton = document.createElement('button');
        deleteButton.type = 'submit';
        deleteButton.className = 'btn small danger';
        deleteButton.textContent = 'Delete';
        deleteForm.appendChild(deleteButton);

        const statusForm = deleteForm.cloneNode(true);
        statusForm.dataset.linkStatusForm = '';
        statusForm.querySelector('[name="delete_link_id"]').name = 'status_link_id';
        const statusInput = document.createElement('input');
        statusInput.type = 'hidden';
        statusInput.name = 'is_active';
        statusInput.value = Number(link.is_active) === 1 ? '0' : '1';
        const tokenInput = document.createElement('input');
        tokenInput.type = 'hidden';
        tokenInput.name = 'link_status_token';
        tokenInput.value = <?= json_encode($link_status_token) ?>;
        statusForm.append(statusInput, tokenInput);
        const statusButton = statusForm.querySelector('button');
        statusButton.className = 'btn small';
        statusButton.textContent = Number(link.is_active) === 1 ? 'Deactivate' : 'Activate';
        actions.append(edit, statusForm, deleteForm);
        cell.appendChild(actions);
        return cell;
    }

    function createRow(link) {
        const row = document.createElement('tr');
        row.dataset.linkRow = link.id;

        const titleCell = document.createElement('td');
        titleCell.className = 'admin-title-cell';
        titleCell.dataset.linkCell = 'title';
        row.appendChild(titleCell);

        const categoryCell = document.createElement('td');
        const categoryText = mutedText('');
        categoryText.dataset.linkCell = 'category';
        categoryCell.appendChild(categoryText);
        row.appendChild(categoryCell);

        const tagsCell = document.createElement('td');
        tagsCell.dataset.linkCell = 'tags';
        row.appendChild(tagsCell);

        const tierCell = document.createElement('td');
        const tierText = mutedText('');
        tierText.dataset.linkCell = 'tier';
        tierCell.appendChild(tierText);
        row.appendChild(tierCell);

        const contentDateCell = document.createElement('td');
        contentDateCell.className = 'admin-date-cell';
        const contentDateText = mutedText('');
        contentDateText.dataset.linkCell = 'content_date';
        contentDateCell.appendChild(contentDateText);
        row.appendChild(contentDateCell);

        const entryDateCell = document.createElement('td');
        entryDateCell.className = 'admin-date-cell';
        entryDateCell.appendChild(mutedText((link.created_at || '').slice(0, 10)));
        row.appendChild(entryDateCell);

        const publicCell = document.createElement('td');
        const publicLink = document.createElement('a');
        publicLink.target = '_blank';
        publicLink.rel = 'noopener noreferrer';
        publicLink.dataset.linkCell = 'public';
        publicLink.textContent = 'Open';
        publicCell.appendChild(publicLink);
        row.appendChild(publicCell);

        const blogCell = document.createElement('td');
        blogCell.dataset.linkCell = 'blog';
        row.appendChild(blogCell);

        const shortCell = document.createElement('td');
        shortCell.dataset.linkCell = 'short';
        row.appendChild(shortCell);

        row.appendChild(createActionCell(link));
        updateRow(row, link);
        return row;
    }

    function upsertLinkRow(link) {
        let row = document.querySelector(`[data-link-row="${link.id}"]`);
        const categoryFilter = returnFilterValue('return_link_category');
        const tierFilter = returnFilterValue('return_link_tier');
        if ((categoryFilter && link.category !== categoryFilter) || (tierFilter && link.required_tier !== tierFilter)) {
            if (row) row.remove();
            if (linkCount) {
                const rows = document.querySelectorAll('[data-link-row]').length;
                linkCount.textContent = rows + ' link' + (rows === 1 ? '' : 's') + ' shown.';
            }
            return;
        }

        if (row) {
            updateRow(row, link);
            return;
        }

        const tbody = document.querySelector('.admin-table tbody');
        if (!tbody) return;
        const emptyRow = tbody.querySelector('td[colspan="10"]');
        if (emptyRow) {
            emptyRow.closest('tr').remove();
        }
        tbody.prepend(createRow(link));
        if (linkCount) {
            const rows = document.querySelectorAll('[data-link-row]').length;
            linkCount.textContent = rows + ' link' + (rows === 1 ? '' : 's') + ' shown.';
        }
    }

    function addDownloadRow(download) {
        const row = downloadTemplate.content.firstElementChild.cloneNode(true);
        const label = row.querySelector('[data-download-label]');
        label.value = download?.label ?? '';
        row.querySelector('[data-download-url]').value = download?.url ?? '';
        row.querySelector('[data-remove-download]').addEventListener('click', () => {
            row.remove();
            addDownloadButton.focus();
        });
        additionalDownloads.appendChild(row);
        return label;
    }

    addDownloadButton.addEventListener('click', () => addDownloadRow().focus());

    function openEditor(mode, id) {
        const link = mode === 'edit' ? links[String(id)] : null;
        if (mode === 'edit' && !link) return false;

        form.reset();
        clearEditorStatus();
        if (linkIdField) linkIdField.value = link ? link.id : '';
        if (modalTitle) modalTitle.textContent = link ? 'Edit Link' : 'Create Link';
        if (submitButton) submitButton.textContent = link ? 'Update Link' : 'Create Link';

        setValue('new_link_title', link ? link.title : '');
        setValue('new_link_desc', link ? link.description : '');
        setValue('new_link_url', link ? link.url : '');
        setValue('new_link_download_label', link ? link.download_label : '');
        additionalDownloads.replaceChildren();
        (link?.additional_downloads ?? []).forEach(addDownloadRow);
        setValue('new_link_youtube_url', link ? link.youtube_url : '');
        setValue('new_link_video_tier', link ? link.video_required_tier : '');
        setValue('new_link_patreon_url', link ? link.patreon_post_url : '');
        setValue('new_link_blog_url', link ? link.blog_post_url : '');
        setValue('featured_order', link?.featured_order ?? '');
        setValue('version_label', link?.version_label ?? '');
        getField('direct_link').checked = Boolean(Number(link?.direct_link));
        getField('bump').checked = false;
        setValue('new_link_date', link ? link.content_date : '');
        setValue('new_link_category', link ? link.category : 'Project');
        setValue('new_link_tags', link && Array.isArray(link.tags) ? link.tags.join(', ') : '');
        setValue('new_link_tier', link ? link.required_tier : 'Gold');
        setValue('link_release_id', link ? link.release_id : '');
        setValue('shortlink_delivery_type', link ? link.delivery_type : 'redirect');
        setShortStatus(mode, link);
        setPublicPage(link);
        setImagePreview(link);

        modal.hidden = false;
        document.body.classList.add('admin-modal-open');
        const titleField = getField('new_link_title');
        if (titleField) titleField.focus();
        return true;
    }

    function closeEditor() {
        modal.hidden = true;
        document.body.classList.remove('admin-modal-open');
        clearEditorStatus();

        const url = new URL(window.location);
        if (url.searchParams.has('edit_link_id')) {
            url.searchParams.delete('edit_link_id');
            window.history.replaceState({}, '', url);
        }
    }

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        clearEditorStatus();
        if (submitButton) submitButton.disabled = true;
        setText(saveStatus, 'Saving...');

        try {
            const body = new FormData(form);
            const downloads = Array.from(additionalDownloads.children, row => ({
                label: row.querySelector('[data-download-label]').value,
                url: row.querySelector('[data-download-url]').value,
            }));
            body.set('new_link_downloads', JSON.stringify(downloads));
            const response = await fetch(window.location.href, {
                method: 'POST',
                body,
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            const payload = await response.json();
            if (!response.ok || !payload.ok) {
                throw new Error(payload.message || 'Link could not be saved.');
            }

            links[String(payload.link.id)] = payload.link;
            upsertLinkRow(payload.link);
            closeEditor();
            showNotice(payload.message, payload.short_url);
        } catch (error) {
            showEditorError(error instanceof Error ? error.message : 'Link could not be saved.');
        } finally {
            if (submitButton) submitButton.disabled = false;
            setText(saveStatus, '');
        }
    });

    document.querySelectorAll('[data-open-link-editor]').forEach((trigger) => {
        trigger.addEventListener('click', (event) => {
            const mode = trigger.getAttribute('data-open-link-editor');
            const id = trigger.getAttribute('data-link-id');
            if (openEditor(mode, id)) {
                event.preventDefault();
            }
        });
    });

    document.querySelectorAll('[data-close-link-editor]').forEach((trigger) => {
        trigger.addEventListener('click', closeEditor);
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !modal.hidden) {
            closeEditor();
        }
    });

    if (initialEditLinkId) {
        openEditor('edit', initialEditLinkId);
    }
})();
</script>
</body>
</html>
