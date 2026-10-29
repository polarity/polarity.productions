<?php
// Offline check of actual list/detail renderers for the planned tiered variants.
require dirname(__DIR__) . '/dispenser/lib/src/db.php';
require dirname(__DIR__) . '/dispenser/lib/src/link_render.php';
$before = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$plan = json_decode(file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);
$rows = [];
foreach ($plan['updates'] as $update) {
    $row = array_values(array_filter($before['rows'], fn($row) => (int)$row['id'] === (int)$update['id']))[0];
    $row['url'] = $update['new_url'];
    $row['description'] = $update['new_description'];
    $rows[] = $row;
}
foreach ($plan['children'] as $index => $child) {
    $row = array_values(array_filter($before['rows'], fn($row) => (int)$row['id'] === (int)$child['source_id']))[0];
    $row['id'] = 900000 + $index;
    foreach (['title','slug','url','description'] as $field) $row[$field] = $child[$field];
    $row['short_url'] = $row['shortlink_id'] = $row['short_code'] = null;
    $rows[] = $row;
}
foreach ($rows as $row) {
    if ($row['required_tier'] !== 'Basic Support') throw new RuntimeException('Unexpected tier.');
    foreach (['render_link_article','render_link_detail_article'] as $render) {
        $anonymous = $render($row, null, []);
        $member = $render($row, ['tier' => 'Basic Support'], []);
        $target = !empty($row['short_url']) ? $row['short_url'] : $row['url'];
        if (str_contains($anonymous, h($row['url'])) || str_contains($anonymous, h($target))) throw new RuntimeException('Anonymous download URL exposed: ' . $row['title']);
        if (!str_contains($member, 'href="' . h($target) . '"')) throw new RuntimeException('Eligible member download missing: ' . $row['title']);
    }
}
echo "PASS: seven planned entries render gated downloads in both list and detail views; Basic Support members receive their download buttons.\n";
