<?php

// Read-only reconciliation. No report statuses or registry rows are modified.
require __DIR__.'/../../vendor/autoload.php';
$root = dirname(__DIR__, 2);
Dotenv\Dotenv::createImmutable($root)->safeLoad();
$cached = is_file($root.'/bootstrap/cache/config.php') ? require $root.'/bootstrap/cache/config.php' : null;
$connection = $cached['database']['default'] ?? ($_ENV['DB_CONNECTION'] ?? 'mysql');
$c = $cached['database']['connections'][$connection] ?? ['host' => $_ENV['DB_HOST'], 'port' => $_ENV['DB_PORT'],
    'database' => $_ENV['DB_DATABASE'], 'username' => $_ENV['DB_USERNAME'], 'password' => $_ENV['DB_PASSWORD']];
$pdo = new PDO('mysql:host='.$c['host'].';port='.$c['port'].';dbname='.$c['database'].';charset=utf8mb4', $c['username'], $c['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 4]);
$pdo->exec('SET TRANSACTION READ ONLY');
$pdo->beginTransaction();
$reports = $pdo->query('SELECT m.id,m.batch_id,m.feeder_code,m.transformer_code,m.status,m.pdf_name,m.gpx_name,m.notes,m.completion_notes,
    b.feeder_id,b.project_id,f.feeder_code AS batch_feeder_code,f.feeder_name
    FROM mdb_workflow_missing_transformers m LEFT JOIN mdb_workflow_batches b ON b.id=m.batch_id
    LEFT JOIN feeders f ON f.id=b.feeder_id ORDER BY m.id')->fetchAll(PDO::FETCH_ASSOC);
$registry = $pdo->query('SELECT t.id,t.feeder_id,t.transformer_code,t.source_transformer_code,t.code_aliases,t.capacity_kva,
    t.source_feature_id,t.kmz_import_id,t.code_verification_status,t.capacity_verification_status,
    f.project_id,f.feeder_code,f.feeder_name FROM transformers t JOIN feeders f ON f.id=t.feeder_id')->fetchAll(PDO::FETCH_ASSOC);
$surveys = $pdo->query('SELECT t.id,t.batch_id,t.code AS transformer_code,t.capacity_kva,b.feeder_id,b.project_id,b.survey_status,b.status
    FROM mdb_workflow_transformers t JOIN mdb_workflow_batches b ON b.id=t.batch_id')->fetchAll(PDO::FETCH_ASSOC);
$htUpdates = $pdo->query('SELECT id,feeder_id,transformer_id,transformer_code,status FROM ht_network_updates')->fetchAll(PDO::FETCH_ASSOC);
$pdo->rollBack();

function codeKey(?string $value): string
{
    $value = mb_strtoupper(preg_replace('/\s+/u', '', str_replace(["\u{2010}", "\u{2011}", "\u{2012}", "\u{2013}", "\u{2014}", "\u{2212}"], '-', $value ?? '')));
    return preg_replace('/^T-?(?=\d)/', '', $value);
}

$index = $zeroIndex = [];
foreach ($registry as $transformer) {
    $codes = ['transformer_code' => $transformer['transformer_code'], 'source_transformer_code' => $transformer['source_transformer_code']];
    foreach (json_decode($transformer['code_aliases'] ?? '[]', true) ?? [] as $i => $alias) {
        if (is_string($alias)) {
            $codes['alias_'.$i] = $alias;
        }
    }
    unset($transformer['code_aliases']);
    foreach ($codes as $field => $code) {
        $key = codeKey($code);
        if ($key === '') {
            continue;
        }
        $index[$key][$transformer['id']] = $transformer + ['matched_field' => $field];
        if (ctype_digit($key)) {
            $zeroIndex[ltrim($key, '0')][$transformer['id']] = $transformer;
        }
    }
}
$surveyIndex = $htIndex = [];
foreach ($surveys as $survey) {
    $surveyIndex[$survey['feeder_id'].'|'.codeKey($survey['transformer_code'])][] = $survey;
}
foreach ($htUpdates as $update) {
    $htIndex[$update['feeder_id'].'|'.codeKey($update['transformer_code'])][] = $update;
}
$summary = ['checked_at' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Karachi')))->format(DATE_ATOM),
    'database' => $c['database'], 'total_registry_rows' => count($registry), 'total_reports' => count($reports),
    'counts' => [], 'by_report_status' => [], 'by_feeder' => [], 'report_duplicates' => [], 'results' => []];
$groups = [];
foreach ($reports as $report) {
    $key = codeKey($report['transformer_code']);
    $matches = array_values($index[$key] ?? []);
    $same = array_values(array_filter($matches, fn ($t) => $t['feeder_id'] == $report['feeder_id']));
    $other = array_values(array_filter($matches, fn ($t) => $t['feeder_id'] != $report['feeder_id']));
    $zero = $same ? [] : array_values(array_filter($zeroIndex[ltrim($key, '0')] ?? [], fn ($t) => $t['feeder_id'] == $report['feeder_id']));
    $result = count($same) > 1 ? 'multiple_matches_same_feeder' : ($same ? 'available_same_feeder' : ($other ? 'available_other_feeder' : ($zero ? 'leading_zero_candidate' : 'no_code_match')));
    $entry = $report + ['normalized_code' => $key, 'result' => $result, 'same_feeder_matches' => $same,
        'other_feeder_matches' => $other, 'leading_zero_candidates' => $zero,
        'survey_records_same_feeder' => $surveyIndex[$report['feeder_id'].'|'.$key] ?? [],
        'ht_updates_same_feeder' => $htIndex[$report['feeder_id'].'|'.$key] ?? []];
    $summary['results'][] = $entry;
    $summary['counts'][$result] = ($summary['counts'][$result] ?? 0) + 1;
    $summary['by_report_status'][$report['status']][$result] = ($summary['by_report_status'][$report['status']][$result] ?? 0) + 1;
    $summary['by_feeder'][$report['feeder_code']][$result] = ($summary['by_feeder'][$report['feeder_code']][$result] ?? 0) + 1;
    $groups[$report['feeder_id'].'|'.$key][] = $report['id'];
}
foreach ($groups as $key => $ids) {
    if (count($ids) > 1) {
        $summary['report_duplicates'][] = ['feeder_and_normalized_code' => $key, 'report_ids' => $ids];
    }
}
$summary['unique_feeder_code_pairs'] = count($groups);
file_put_contents(__DIR__.'/reconciliation.json', json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
$csv = fopen(__DIR__.'/reconciliation.csv', 'w');
fputcsv($csv, ['report_id','report_status','batch_id','feeder_code','feeder_name','reported_transformer_code','result','registry_ids','registry_codes','registry_feeders','capacity_kva','leading_zero_candidates','survey_ids','ht_update_ids','pdf_name','gpx_name']);
foreach ($summary['results'] as $entry) {
    $matches = [...$entry['same_feeder_matches'], ...$entry['other_feeder_matches']];
    fputcsv($csv, [$entry['id'],$entry['status'],$entry['batch_id'],$entry['feeder_code'],$entry['feeder_name'],$entry['transformer_code'],$entry['result'],
        implode(';', array_column($matches, 'id')),implode(';', array_column($matches, 'transformer_code')),implode(';', array_column($matches, 'feeder_code')),
        implode(';', array_column($matches, 'capacity_kva')),implode(';', array_column($entry['leading_zero_candidates'], 'transformer_code')),
        implode(';', array_column($entry['survey_records_same_feeder'], 'id')),implode(';', array_column($entry['ht_updates_same_feeder'], 'id')),$entry['pdf_name'],$entry['gpx_name']]);
}
fclose($csv);
echo json_encode(array_diff_key($summary, ['results' => true]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
