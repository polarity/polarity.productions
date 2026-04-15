<?php
require __DIR__ . '/../lib/src/auth.php';
require __DIR__ . '/../lib/src/db.php';
require __DIR__ . '/../lib/src/blog_posts.php';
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
$msg = null; $stats = null;
$flash_short_url = !empty($_GET['short_url']) ? $_GET['short_url'] : null;
$shortener_cfg = shortener_config();
$shortener_enabled = shortener_is_enabled();
$github_files = [];
$github_repo = '';
$github_path = '';
$link_categories = ['Link', 'Course', 'Project', 'Preset', 'Samples', 'Video'];
$link_required_tiers = ['Free', 'Basic Support', 'Polarity Squad', 'Premium', 'Gold', 'Gold Club'];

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

    save_resized_image($file['tmp_name'], $baseDir . '/' . $imageName, $info['mime'], 960, 540);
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
            if (!empty($link['blog_post_url'])) {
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
        $title = trim($_POST['new_link_title']);
        $description = trim($_POST['new_link_desc'] ?? '');
        $url = normalize_admin_url($_POST['new_link_url'] ?? '', true);
        $release_id = normalize_release_id($_POST['link_release_id'] ?? null);
        $youtube_url = normalize_admin_url($_POST['new_link_youtube_url'] ?? '', false);
        $patreon_post_url = normalize_admin_url($_POST['new_link_patreon_url'] ?? '', false);
        $blog_post_url = normalize_admin_url($_POST['new_link_blog_url'] ?? '', false);
        $content_date = normalize_admin_date($_POST['new_link_date'] ?? null);
        $category = normalize_admin_category($_POST['new_link_category'] ?? 'Project', $link_categories);
        $required_tier = normalize_admin_tier(trim($_POST['new_link_tier'] ?? ''), $link_required_tiers);
        $tag_input = $_POST['new_link_tags'] ?? '';
        $tag_names = parse_admin_tags(is_string($tag_input) ? $tag_input : '');
        $blog_match_notice = '';

        if ($title === '') {
            throw new InvalidArgumentException('Title is required.');
        }

        $uploaded_image = process_link_image_upload('new_link_image');

        if ($blog_post_url === null) {
            $blog_index = blog_build_post_index();
            $blog_match = blog_match_post_for_link($blog_index, $youtube_url, $patreon_post_url);
            if ($blog_match['status'] === 'matched' && !empty($blog_match['post']['url'])) {
                $blog_post_url = $blog_match['post']['url'];
                $blog_match_notice = ' Blog post matched automatically.';
            } elseif ($blog_match['status'] === 'ambiguous') {
                $blog_match_notice = ' Blog post auto-match skipped because the ' . $blog_match['method'] . ' match is ambiguous.';
            }
        }

        if (!empty($_POST['link_id'])) {
            $link_id = filter_var($_POST['link_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$link_id) {
                throw new InvalidArgumentException('Invalid link ID.');
            }

            $existing_link = get_link_by_id((int)$link_id);

            if (!$existing_link) {
                $msg = "Error updating link. Link not found.";
            } else {
                $short_meta = [
                    'shortlink_id' => $existing_link['shortlink_id'] ?? null,
                    'short_code' => $existing_link['short_code'] ?? null,
                    'short_url' => $existing_link['short_url'] ?? null,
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

                if ($shortener_enabled) {
                    $short_meta = ensure_link_shortlink($existing_link, $title, $url);
                }

                if (update_link((int)$link_id, $title, $description, $url, $youtube_url, $patreon_post_url, $blog_post_url, $category, $required_tier, $release_id, $content_date, $short_meta['shortlink_id'], $short_meta['short_code'], $short_meta['short_url'], $image_meta['image_path'], $image_meta['image_thumb_path'], $image_meta['image_original_name'])) {
                    sync_link_tags((int)$link_id, $tag_names);
                    if ($delete_existing_image_after_save) {
                        delete_link_image_files($existing_link);
                    }
                    $location = "?tab=links&link_notice=" . urlencode("Link updated successfully." . $blog_match_notice);
                    if (!empty($short_meta['short_url'])) {
                        $location .= "&short_url=" . urlencode($short_meta['short_url']);
                    }
                    header("Location: $location");
                    exit;
                }

                if ($uploaded_image) {
                    delete_link_image_files($uploaded_image);
                }
                $msg = "Error updating link.";
            }
        } else {
            $short_meta = [
                'shortlink_id' => null,
                'short_code' => null,
                'short_url' => null,
            ];

            $image_meta = $uploaded_image ?: [
                'image_path' => null,
                'image_thumb_path' => null,
                'image_original_name' => null,
            ];

            if ($shortener_enabled) {
                $short_meta = create_shortlink($url, $title);
            }

            $created = create_link($title, $description, $url, $youtube_url, $patreon_post_url, $blog_post_url, $category, $required_tier, $release_id, $content_date, $short_meta['shortlink_id'], $short_meta['short_code'], $short_meta['short_url'], $image_meta['image_path'], $image_meta['image_thumb_path'], $image_meta['image_original_name']);
            if ($created) {
                sync_link_tags((int)$created, $tag_names);
                $msg = "Link created successfully." . $blog_match_notice;
                $flash_short_url = $short_meta['short_url'] ?? null;
            } else {
                if ($shortener_enabled && !empty($short_meta['shortlink_id'])) {
                    try { delete_shortlink((int)$short_meta['shortlink_id']); } catch (Throwable $cleanupError) {}
                }
                if ($uploaded_image) {
                    delete_link_image_files($uploaded_image);
                }
                $msg = "Error creating link.";
            }
        }
    } catch (Throwable $e) {
        if (!empty($uploaded_image) && is_array($uploaded_image)) {
            delete_link_image_files($uploaded_image);
        }
        $msg = "Error saving link. " . $e->getMessage();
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
        ];

        try {
            if ($shortener_enabled) {
                $short_meta = create_shortlink($download_url, $title);
            }

            if (create_link($title, 'Imported from GitHub', $download_url, null, null, null, 'Preset', 'Free', null, $date, $short_meta['shortlink_id'], $short_meta['short_code'], $short_meta['short_url'])) {
                $count++;
            } else {
                $failed++;
                if ($shortener_enabled && !empty($short_meta['shortlink_id'])) {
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
$all_tags = get_all_tags();
$admin_links = get_admin_links($admin_link_search, $admin_link_sort, $admin_link_tag);

$edit_link = null;
$edit_link_tags = [];
if (isset($_GET['edit_link_id'])) {
    $edit_link = get_link_by_id((int)$_GET['edit_link_id']);
    if ($edit_link) {
        $edit_link_tags = get_link_tag_names((int)$edit_link['id']);
    }
    $active_tab = 'links';
}
if (isset($_GET['tab'])) {
    $active_tab = $_GET['tab'];
}
if ($admin_link_search !== '' || $admin_link_tag !== '' || isset($_GET['link_sort'])) {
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
    header, main { max-width: 900px; margin: 0 auto; padding: calc(var(--spacing) * 2) var(--spacing); }
    .panel{background:var(--panel);border:1px solid var(--border);border-radius:var(--radius);padding:calc(var(--spacing)*1.5)}
    .grid{display:grid;gap:var(--spacing)}
    @media(min-width:768px){.grid{grid-template-columns:1fr 1fr}}
    input, select, textarea { background: var(--bg); color: var(--text); border: 1px solid var(--border); padding: 8px; border-radius: 6px; width: 100%; box-sizing: border-box; font: inherit; }
    textarea { min-height: 160px; resize: vertical; line-height: 1.45; }
    input[type=file]{display:block;margin-top:8px; padding: 0; border: 0;}
    .field-help{margin:8px 0 0;font-size:.9rem;color:var(--muted)}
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
    @media(min-width:768px){.admin-link-filters{grid-template-columns:2fr 1fr 1fr auto}}
    .admin-table-wrapper{max-height:650px;overflow:auto;border:1px solid var(--border);border-radius:8px}
    .admin-table{min-width:980px}
    .admin-table th{position:sticky;top:0;background:var(--panel);z-index:1;color:var(--muted);font-size:.85rem}
    .admin-table td{vertical-align:top}
    .admin-table a{color:var(--accent);font-weight:600;text-decoration:none}
    .admin-table a:hover,.admin-table a:focus{text-decoration:underline}
    .admin-table a.btn:hover,.admin-table a.btn:focus{text-decoration:none}
    .admin-title-cell{min-width:180px}
    .admin-date-cell{white-space:nowrap}
    .tag-chip{display:inline-block;margin:0 4px 4px 0;padding:2px 7px;border:1px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text);font-size:.82rem}
    .admin-actions{display:flex;gap:6px;align-items:center}
    .stack > * + * { margin-top: var(--spacing); }
    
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
    <div class="panel" style="margin-bottom: var(--spacing); border-color: var(--accent);">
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
            <h2><?= $edit_link ? 'Edit Link' : 'Create New Link' ?></h2>
            <?php if ($shortener_enabled): ?>
                <p class="muted" style="margin: 0;">Shortener enabled. New links will use <?= htmlspecialchars($shortener_cfg['base_url']) ?>.</p>
            <?php else: ?>
<p class="muted" style="margin: 0;">Shortener disabled. Add the `shortener` config block in `dispenser/lib/src/config.php` to start tracking downloads via polarity.me.</p>
            <?php endif; ?>
            <form method="post" enctype="multipart/form-data" class="stack">
                <?php if ($edit_link): ?>
                    <input type="hidden" name="link_id" value="<?= $edit_link['id'] ?>">
                <?php endif; ?>
                <div>
                    <label for="new_link_title">Title</label>
                    <input id="new_link_title" name="new_link_title" type="text" value="<?= htmlspecialchars($edit_link['title'] ?? '') ?>" required>
                </div>
                <div>
                    <label for="new_link_desc">Description</label>
                    <textarea id="new_link_desc" name="new_link_desc"><?= htmlspecialchars($edit_link['description'] ?? '') ?></textarea>
                    <p class="field-help">Supports simple markdown: # Heading, ## Heading, **bold**, [text](https://example.com), and - bullet.</p>
                </div>
                <div>
                    <label for="new_link_url">URL</label>
                    <input id="new_link_url" name="new_link_url" type="url" value="<?= htmlspecialchars($edit_link['url'] ?? '') ?>" required>
                </div>
                <div>
                    <label>Short Link Status</label>
                    <?php if (!$shortener_enabled): ?>
                        <input type="text" value="Disabled in config" readonly>
                        <p class="muted" style="margin: 8px 0 0;">Enable the shortener config to create tracked polarity.me URLs.</p>
                    <?php elseif (!empty($edit_link['short_url'])): ?>
                        <input type="text" value="<?= htmlspecialchars($edit_link['short_url']) ?>" readonly>
                        <p class="muted" style="margin: 8px 0 0;">This link is already tracked. Saving will keep the same short code and sync the target URL.</p>
                    <?php elseif ($edit_link): ?>
                        <input type="text" value="No short link yet" readonly>
                        <p class="muted" style="margin: 8px 0 0;">This is a legacy link. Saving it will create and attach a new short link.</p>
                    <?php else: ?>
                        <input type="text" value="Will be created on save" readonly>
                        <p class="muted" style="margin: 8px 0 0;">A tracked short link will be generated when you create this link.</p>
                    <?php endif; ?>
                </div>
                <?php if ($edit_link && !empty($edit_link['slug'])): ?>
                <div>
                    <label>Public Page</label>
                    <input type="text" value="<?= htmlspecialchars('../' . public_link_path($edit_link)) ?>" readonly>
                    <p class="muted" style="margin: 8px 0 0;">
                        <a href="../<?= htmlspecialchars(public_link_path($edit_link)) ?>" target="_blank" rel="noopener noreferrer">Open public page</a>
                    </p>
                </div>
                <?php endif; ?>
                <div>
                    <label for="new_link_youtube_url">YouTube URL (Optional)</label>
                    <input id="new_link_youtube_url" name="new_link_youtube_url" type="url" value="<?= htmlspecialchars($edit_link['youtube_url'] ?? '') ?>">
                </div>
                <div>
                    <label for="new_link_image">Image Override (Optional)</label>
                    <input id="new_link_image" name="new_link_image" type="file" accept="image/jpeg,image/png,image/webp,image/gif">
                    <p class="muted" style="margin: 8px 0 0;">Images are cropped to 16:9 and override the YouTube preview image.</p>
                    <?php if (!empty($edit_link['image_thumb_path'])): ?>
                        <div class="link-image-preview">
                            <img src="../<?= htmlspecialchars($edit_link['image_thumb_path']) ?>" alt="">
                        </div>
                        <label class="checkbox-label">
                            <input type="checkbox" name="remove_link_image" value="1">
                            Remove current image
                        </label>
                    <?php endif; ?>
                </div>
                <div>
                    <label for="new_link_patreon_url">Patreon Post URL (Optional)</label>
                    <input id="new_link_patreon_url" name="new_link_patreon_url" type="url" value="<?= htmlspecialchars($edit_link['patreon_post_url'] ?? '') ?>">
                </div>
                <div>
                    <label for="new_link_blog_url">Blog Post URL (Optional)</label>
                    <input id="new_link_blog_url" name="new_link_blog_url" type="url" value="<?= htmlspecialchars($edit_link['blog_post_url'] ?? '') ?>">
                    <p class="field-help">Leave empty to auto-match from YouTube or Patreon when saving.</p>
                </div>
                <div>
                    <label for="new_link_date">Content Date (Optional)</label>
                    <input id="new_link_date" name="new_link_date" type="date" value="<?= htmlspecialchars($edit_link['content_date'] ?? '') ?>">
                </div>
                <div>
                    <label for="new_link_category">Category</label>
                    <select id="new_link_category" name="new_link_category" required>
                        <?php 
                        $current_cat = $edit_link['category'] ?? 'Project';
                        foreach ($link_categories as $cat) {
                            $sel = $cat === $current_cat ? 'selected' : '';
                            echo "<option value=\"$cat\" $sel>$cat</option>";
                        }
                        ?>
                    </select>
                </div>
                <div>
                    <label for="new_link_tags">Tags</label>
                    <input id="new_link_tags" name="new_link_tags" type="text" list="existing_link_tags" placeholder="compressor, reverb, ableton live" value="<?= htmlspecialchars(implode(', ', $edit_link_tags)) ?>">
                    <datalist id="existing_link_tags">
                        <?php foreach ($all_tags as $tag): ?>
                            <option value="<?= htmlspecialchars($tag['name']) ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                    <p class="field-help">Use commas to group links by reusable admin tags. Start typing an existing tag to reuse it.</p>
                </div>
                <div>
                    <label for="new_link_tier">Required Tier</label>
                    <select id="new_link_tier" name="new_link_tier" required>
                        <?php
                        $current_tier = $edit_link['required_tier'] ?? 'Gold';
                        foreach ($link_required_tiers as $tier) {
                            $sel = strcasecmp((string)$current_tier, $tier) === 0 ? 'selected' : '';
                            echo '<option value="' . htmlspecialchars($tier) . '" ' . $sel . '>' . htmlspecialchars($tier) . '</option>';
                        }
                        ?>
                    </select>
                </div>
                <div>
                    <label for="link_release_id">Optional: Link to Release</label>
                    <select id="link_release_id" name="link_release_id">
                      <option value="">-- None --</option>
                      <?php foreach ($releases as $release): ?>
                        <option value="<?= $release['id'] ?>" <?= ($edit_link['release_id'] ?? null) == $release['id'] ? 'selected' : '' ?>><?= htmlspecialchars($release['name']) ?></option>
                      <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <button class="btn" type="submit"><?= $edit_link ? 'Update Link' : 'Create Link' ?></button>
                    <?php if ($edit_link): ?>
                        <a href="?tab=links" class="btn" style="background: var(--muted); margin-left: 10px; text-decoration: none;">Cancel</a>
                    <?php endif; ?>
                </div>
            </form>
        </section>
        <section class="panel stack">
            <h2>Existing Links</h2>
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
                    <?php if ($admin_link_search !== '' || $admin_link_tag !== '' || $admin_link_sort !== 'content_desc'): ?>
                        <a class="btn small" style="background: var(--muted); margin-left: 6px;" href="?tab=links">Clear</a>
                    <?php endif; ?>
                </div>
            </form>
            <p class="muted" style="margin: 0;"><?= count($admin_links) ?> link<?= count($admin_links) === 1 ? '' : 's' ?> shown.</p>
            <div class="admin-table-wrapper">
                <table class="admin-table">
                    <thead><tr><th>Title</th><th>Category</th><th>Tags</th><th>Tier</th><th>Content Date</th><th>Entry Date</th><th>Public Page</th><th>Blog</th><th>Short URL</th><th>Actions</th></tr></thead>
                    <tbody>
                        <?php if (empty($admin_links)): ?>
                            <tr><td colspan="10" class="muted">No links match this view.</td></tr>
                        <?php else: ?>
                            <?php foreach ($admin_links as $link): ?>
                            <tr>
                                <td class="admin-title-cell"><?= htmlspecialchars($link['title']) ?></td>
                                <td><span class="muted"><?= htmlspecialchars($link['category']) ?></span></td>
                                <td>
                                    <?php if (!empty($link['tag_names'])): ?>
                                        <?php foreach (explode(', ', $link['tag_names']) as $tag_name): ?>
                                            <span class="tag-chip"><?= htmlspecialchars($tag_name) ?></span>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <span class="muted">None</span>
                                    <?php endif; ?>
                                </td>
                                <td><span class="muted"><?= htmlspecialchars($link['required_tier']) ?></span></td>
                                <td class="admin-date-cell"><span class="muted"><?= htmlspecialchars($link['content_date'] ?: 'None') ?></span></td>
                                <td class="admin-date-cell"><span class="muted"><?= htmlspecialchars(substr((string)$link['created_at'], 0, 10)) ?></span></td>
                                <td>
                                    <a href="../<?= htmlspecialchars(public_link_path($link)) ?>" target="_blank" rel="noopener noreferrer">Open</a>
                                </td>
                                <td>
                                    <?php if (!empty($link['blog_post_url'])): ?>
                                        <a href="<?= htmlspecialchars($link['blog_post_url']) ?>" target="_blank" rel="noopener noreferrer">Blog</a>
                                    <?php else: ?>
                                        <span class="muted">None</span>
                                    <?php endif; ?>
                                </td>
                                <td>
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
                                            'link_sort' => $admin_link_sort,
                                        ];
                                    ?>
                                    <a href="?<?= htmlspecialchars(http_build_query($edit_params)) ?>" class="btn small warn">Edit</a>
                                    <form method="post" style="display:inline; margin:0;">
                                        <input type="hidden" name="delete_link_id" value="<?= $link['id'] ?>">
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
</script>
</body>
</html>
