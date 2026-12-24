<?php
// Offline regression check for video IDs in public HTML and share previews.
require dirname(__DIR__) . '/dispenser/lib/src/db.php';
require dirname(__DIR__) . '/dispenser/lib/src/link_render.php';
require dirname(__DIR__) . '/dispenser/lib/src/meta.php';

function expect_video_check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$video_id = 'LockedA1b2C';
$download_url = 'https://downloads.example.test/tutorial.zip';
$link = [
    'id' => 1,
    'slug' => 'tutorial',
    'title' => 'Tutorial',
    'category' => 'Video',
    'url' => $download_url,
    'youtube_url' => 'https://youtu.be/' . $video_id,
    'required_tier' => 'Basic Support',
    'video_required_tier' => 'Premium',
    'image_thumb_path' => 'uploads/link-images/0123456789abcdef0123456789abcdef-thumb.jpg',
];

foreach (['render_link_article', 'render_link_detail_fragment'] as $render) {
    $guest = $render($link, null, []);
    expect_video_check(!str_contains($guest, $video_id), "$render leaked the video ID to a guest.");
    expect_video_check(str_contains($guest, 'Log in to watch'), "$render omitted the video login link.");
    expect_video_check(str_contains($guest, $link['image_thumb_path']), "$render omitted the local thumbnail.");

    $below_tier = $render($link, ['tier' => 'Basic Support', 'auth_provider' => 'youtube'], []);
    expect_video_check(!str_contains($below_tier, $video_id), "$render leaked the ID below the video tier.");
    expect_video_check(str_contains($below_tier, 'Upgrade to watch'), "$render omitted the upgrade link.");
    expect_video_check(str_contains($below_tier, $download_url), "$render applied the video tier to the download.");

    foreach (['Premium', 'Gold'] as $tier) {
        $unlocked = $render($link, ['tier' => $tier], []);
        expect_video_check(str_contains($unlocked, 'data-youtube-id="' . $video_id . '"'), "$render did not unlock playback for $tier.");
    }

    $video_only = array_replace($link, ['url' => null, 'image_thumb_path' => null, 'video_required_tier' => 'Free']);
    $locked = $render($video_only, null, []);
    expect_video_check(str_contains($locked, 'video-locked') && !str_contains($locked, $video_id), "$render exposed a login-only video to a guest.");
    expect_video_check(str_contains($render($video_only, ['tier' => 'Free'], []), 'data-youtube-id="' . $video_id . '"'), "$render did not unlock a login-only video.");
    expect_video_check(!str_contains($locked, 'class="link-side"') && !str_contains($locked, 'class="link-detail-actions"'), "$render showed download controls for a video-only entry.");

    $legacy = array_diff_key($link, ['video_required_tier' => true]);
    expect_video_check(str_contains($render($legacy, null, []), 'data-youtube-id="' . $video_id . '"'), "$render gated a legacy public video.");
}

$share = render_meta_tags(['image' => link_thumbnail_url($link)]);
expect_video_check(str_contains($share, $link['image_thumb_path']) && !str_contains($share, $video_id), 'Share metadata exposed a YouTube thumbnail URL.');
$share_without_upload = render_meta_tags(['image' => link_thumbnail_url(array_replace($link, ['image_thumb_path' => null]))]);
expect_video_check(str_contains($share_without_upload, META_DEFAULT_IMAGE) && !str_contains($share_without_upload, $video_id), 'Share metadata failed to use the site image.');

echo "PASS: video gating, thumbnails, and independent download access.\n";
