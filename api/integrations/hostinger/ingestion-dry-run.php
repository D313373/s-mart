<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/ingestion.php';
// Input is a normalized fixture/export, not a provider credential or live trigger.
try {
    if ($argc !== 2 || !is_file($argv[1])) throw new InvalidArgumentException('usage: php ingestion-dry-run.php /path/to/snapshot.json');
    $raw = file_get_contents($argv[1], false, null, 0, 1048577);
    if ($raw === false || strlen($raw) > 1048576) throw new InvalidArgumentException('fixture_too_large');
    $input = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    $n = hsSnapshot($input['snapshot']);
    $mappings = $input['verified_mappings'] ?? [];
    // Fixture mappings are assertions for simulation only, never persisted/trusted live.
    $match = hsMatch($n, $mappings);
    $plan = hsCandidatePlan($n, $match, $input['previous_candidate'] ?? null);
    if (isset($input['outcome']) && isset($plan['candidate'])) $plan['approval'] = hsApprovalPlan($plan['candidate'], $input['outcome'], $input['reviewed_hash'] ?? $n['snapshot_hash'], $input['unit'] ?? null, $input['link_verification'] ?? null);
    echo json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) { fwrite(STDERR, 'Dry run failed: '.$e->getMessage().PHP_EOL); exit(1); }
