<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['error'=>'Metode tidak didukung.']); exit; }
set_time_limit(180);
require_once __DIR__ . '/results-2bcbet-lib.php';
$zone = new DateTimeZone('Asia/Singapore');
$today = new DateTimeImmutable((new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d').' 00:00:00', $zone);
$start = $today->modify('-1 day');
$dir = results2bcbetDir();
$matches = []; $missingHt = 0;
foreach ([$start->modify('-1 day'), $start, $today] as $sessionDay) {
    $day = $sessionDay->format('Y-m-d');
    $output = $dir.'/msports-'.$day.'.json';
    try {
        $payload = results2bcbetFetchDate($day, $output);
    } catch (Throwable $e) {
        http_response_code(502);
        echo json_encode(['error'=>'Pengambilan API 2bcbet gagal untuk '.$day.': '.$e->getMessage()], JSON_UNESCAPED_UNICODE); exit;
    }
    if (!isset($payload['data']) || !is_array($payload['data'])) { http_response_code(502); echo json_encode(['error'=>'Data API tidak valid untuk '.$day.'.']); exit; }
    foreach ($payload['data'] as $row) {
        $league = trim((string)($row['event_name'] ?? ''));
        if (!preg_match('/^SABA INTERNATIONAL FRIENDLY Virtual FC 24 - 16 Mins Play$/i', $league) || ($row['st_fs'] ?? '') !== 'Y' || ($row['st_postponed'] ?? '') !== 'N') continue;
        if (($row['st_hs'] ?? '') !== 'Y') { $missingHt++; continue; }
        if (!preg_match('/^(\d+):(\d+)_(\d+):(\d+)$/D', $row['fs_home'] ?? '', $score) || (int)$score[3] < (int)$score[1] || (int)$score[4] < (int)$score[2]) continue;
        try { $time = new DateTimeImmutable($row['match_date']); $time = $time->setTimezone($zone); } catch (Throwable $e) { continue; }
        if ($time < $start || $time >= $today->modify('+1 day')) continue;
        $home = trim(preg_replace('/\s+/', ' ', $row['home_name'] ?? '')); $away = trim(preg_replace('/\s+/', ' ', $row['away_name'] ?? ''));
        if (!$home || !$away) continue;
        $match = ['match_time'=>$time->format('Y-m-d H:i:s'),'home_team'=>$home,'away_team'=>$away,'league'=>$league,'fh_home'=>(int)$score[1],'fh_away'=>(int)$score[2],'ft_home'=>(int)$score[3],'ft_away'=>(int)$score[4],'source_utc_offset'=>'+08:00'];
        $key = strtolower(json_encode([$match['match_time'],preg_replace('/\s*\(V\)/i','',$home),preg_replace('/\s*\(V\)/i','',$away),$league]));
        $matches[$key] = $match;
    }
}
echo json_encode(['start'=>$start->format('Y-m-d'),'end'=>$today->format('Y-m-d'),'timezone'=>'UTC+8','matches'=>array_values($matches),'missingHt'=>$missingHt], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
