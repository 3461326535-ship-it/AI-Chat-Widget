<?php
// wp eval-file tools/eval-conversation-routes.php live 10
// Explicit opt-in. No real ERP, lead, email or customer session involved.
if (!defined('WP_CLI') || !WP_CLI) exit;
$live = ($args[0] ?? '') === 'live';
$limit = max(1, min(96, (int) ($args[1] ?? 96)));
$fixtures = require dirname(__DIR__) . '/tests/conversation-cases.php';
$samples = [];
foreach ($fixtures as $action => $groups) {
    foreach ($groups as $group) {
        foreach ($group as $query) {
            $samples[] = [$action, $query];
        }
    }
}
if (!$live) {
    WP_CLI::log(count($samples) . ' synthetic messages available. Pass live and a limit to make paid model calls.');
    return;
}
$durations = [];
$hits = 0;
foreach (array_slice($samples, 0, $limit) as $index => [$expected, $query]) {
    $channel = in_array($expected, LISUN_Chat_Orchestrator::actions([]), true) ? 'pre_sale' : 'after_sale';
    $start = microtime(true);
    $plan = LISUN_Chat_Orchestrator::preview($channel, $query);
    $ms = (int) round(1000 * (microtime(true) - $start));
    $durations[] = $ms;
    $actual = $plan['action'] ?? 'fallback';
    if ($actual === $expected) $hits++;
    WP_CLI::log(sprintf('%03d expected=%s actual=%s ms=%d', $index + 1, $expected, $actual, $ms));
}
sort($durations);
$total = count($durations);
WP_CLI::log(sprintf('Exact action matches %d/%d. Planner p95 %d ms.', $hits, $total, $durations[(int) ceil($total * 0.95) - 1]));
