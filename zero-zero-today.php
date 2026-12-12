<?php
if (!defined('SABARAJA_APP')) {
    exit('No direct script access allowed');
}

$escape = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$cleanTeam = static fn($v) => trim((string)preg_replace('/\s+/', ' ', preg_replace('/\s*(?:\(V\)|\[V\])/i', '', (string)$v)));
$teamKey = static fn($v) => strtolower($cleanTeam($v));

$zone = new DateTimeZone('Asia/Jakarta');
$todayStr = (new DateTimeImmutable('now', $zone))->format('Y-m-d');

$selectedDate = trim((string)($_GET['date'] ?? $todayStr));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $selectedDate) || !checkdate((int)substr($selectedDate, 5, 2), (int)substr($selectedDate, 8, 2), (int)substr($selectedDate, 0, 4))) {
    $selectedDate = $todayStr;
}

$selectedLeague = trim((string)($_GET['league'] ?? ''));
$searchTerm = trim((string)($_GET['search'] ?? ''));
$modeLabels = ['ft' => 'FT 0–0', 'ht' => 'HT 0–0', 'u15' => 'Under 1.5 FT', 'u05-2h' => 'Under 0.5 Babak Kedua'];
$requestedMode = $_GET['mode'] ?? 'ft';
if ($requestedMode === 'under15') $requestedMode = 'u15';
$mode = is_string($requestedMode) && isset($modeLabels[$requestedMode]) ? $requestedMode : 'ft';
$minZero = isset($_GET['min_zero']) && ctype_digit((string)$_GET['min_zero']) ? (int)$_GET['min_zero'] : 1;
if (!in_array($minZero, [0, 1, 2, 3, 4, 5], true)) {
    $minZero = 1;
}

$error = '';
$leaguesOnDate = [];
$teamStats = [];
$totalMatches = 0;
$totalZeroMatches = 0;
$seenMatches = [];

$csvPath = getenv('MATCHES_CSV_FILE') ?: (__DIR__ . '/matches.csv');

function zeroZeroOpenCsv(string $csvPath) {
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $fh = @fopen($csvPath, 'r');
        if ($fh !== false) {
            if (flock($fh, LOCK_SH)) {
                return $fh;
            }
            fclose($fh);
        }
        usleep(200000);
    }
    return false;
}

function zeroZeroKickoffWib(string $time, string $offset, DateTimeZone $zone): ?string {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(?::\d{2})?(Z|[+-]\d{2}:\d{2})?$/D', $time, $parts)) {
        return null;
    }
    if (empty($parts[1])) {
        $time .= preg_match('/^[+-]\d{2}:\d{2}$/D', $offset) ? $offset : '+08:00';
    }
    try {
        return (new DateTimeImmutable($time))->setTimezone($zone)->format('Y-m-d H:i:s');
    } catch (Exception $e) {
        return null;
    }
}

function zeroZeroMatchesMode(string $mode, string $ftHome, string $ftAway, string $htHome, string $htAway): ?bool {
    if (!ctype_digit($ftHome) || !ctype_digit($ftAway)) return null;
    if (in_array($mode, ['ht', 'u05-2h'], true) && (!ctype_digit($htHome) || !ctype_digit($htAway))) return null;

    return match ($mode) {
        'ht' => (int)$htHome === 0 && (int)$htAway === 0,
        'u15' => (int)$ftHome + (int)$ftAway <= 1,
        'u05-2h' => (int)$ftHome < (int)$htHome || (int)$ftAway < (int)$htAway
            ? null : (int)$ftHome === (int)$htHome && (int)$ftAway === (int)$htAway,
        default => (int)$ftHome === 0 && (int)$ftAway === 0,
    };
}

function zeroZeroHistory(string $csvPath, string $mode, callable $teamKey, DateTimeZone $zone, array $streakLeagues): array {
    if (!is_file($csvPath)) return [];
    $fh = zeroZeroOpenCsv($csvPath);
    if (!$fh) return [];

    clearstatcache(true, $csvPath);
    $version = '7:' . $mode . ':' . filemtime($csvPath) . ':' . filesize($csvPath);
    $cache = sys_get_temp_dir() . '/sabaraja-zz-records-' . md5($csvPath . '|' . $mode) . '.json';
    $stored = is_file($cache) ? json_decode((string)@file_get_contents($cache), true) : null;
    if (($stored['version'] ?? null) === $version && is_array($stored['records'] ?? null)) {
        flock($fh, LOCK_UN);
        fclose($fh);
        return $stored;
    }

    $header = fgetcsv($fh);
    if (!$header) { flock($fh, LOCK_UN); fclose($fh); return []; }
    $header[0] = ltrim($header[0], "\xEF\xBB\xBF");
    $col = array_flip($header);
    $iTime = $col['match_time'] ?? null;
    $iOffset = $col['source_utc_offset'] ?? null;
    $iHome = $col['home_team'] ?? null;
    $iAway = $col['away_team'] ?? null;
    $iLeague = $col['league'] ?? null;
    $iFhHome = $col['fh_home'] ?? null;
    $iFhAway = $col['fh_away'] ?? null;
    $iFtHome = $col['ft_home'] ?? null;
    $iFtAway = $col['ft_away'] ?? null;
    $colCount = count($header);
    if ($iTime === null || $iHome === null || $iAway === null || $iLeague === null || $iFtHome === null || $iFtAway === null) {
        flock($fh, LOCK_UN);
        fclose($fh);
        return [];
    }

    $daily = [];
    $seen = [];
    $leagueMatches = [];
    while (($row = fgetcsv($fh)) !== false) {
        if (count($row) !== $colCount) continue;
        $league = trim($row[$iLeague]);
        if ($league === '') continue;
        $qualifies = zeroZeroMatchesMode($mode, $row[$iFtHome], $row[$iFtAway], $row[$iFhHome] ?? '', $row[$iFhAway] ?? '');
        $trackStreak = isset($streakLeagues[$league]) && $qualifies !== null;
        if (!$qualifies && !$trackStreak) continue;
        $matchTime = zeroZeroKickoffWib($row[$iTime], $row[$iOffset] ?? '', $zone);
        if ($matchTime === null) continue;
        $day = substr($matchTime, 0, 10);
        $hk = $teamKey($row[$iHome]);
        $ak = $teamKey($row[$iAway]);
        if ($hk === '' || $ak === '') continue;

        $mid = $league . '|' . $matchTime . '|' . $hk . '|' . $ak;
        $k1 = $league . '|' . $hk;
        $k2 = $league . '|' . $ak;
        if ($trackStreak) {
            $leagueMatches[$mid] = [$matchTime, (int)($row[$col['id'] ?? -1] ?? 0), $k1, $k2, $qualifies];
        }
        if (!$qualifies || isset($seen[$mid])) continue;
        $seen[$mid] = true;

        $daily[$k1][$day] = ($daily[$k1][$day] ?? 0) + 1;
        $daily[$k2][$day] = ($daily[$k2][$day] ?? 0) + 1;
    }
    $complete = feof($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    unset($seen);

    $records = [];
    foreach ($daily as $k => $byDay) {
        $bestCount = 0;
        $bestDate = '';
        foreach ($byDay as $day => $cnt) {
            if ($cnt > $bestCount || ($cnt === $bestCount && $day > $bestDate)) {
                $bestCount = $cnt;
                $bestDate = $day;
            }
        }
        if ($bestCount > 0) {
            $records[$k] = ['max' => $bestCount, 'date' => $bestDate];
        }
    }
    unset($daily);

    usort($leagueMatches, static fn($a, $b) => strcmp($a[0], $b[0]) ?: ($a[1] <=> $b[1]));
    $streaks = [];
    foreach ($leagueMatches as [$matchTime, $id, $home, $away, $qualifies]) {
        $day = substr($matchTime, 0, 10);
        foreach (array_unique([$home, $away]) as $team) {
            $streak = $streaks[$team] ?? ['active' => 0, 'daily' => 0, 'best' => 0, 'best_date' => '', 'day' => ''];
            if ($streak['day'] !== $day) $streak['daily'] = 0;
            $streak['day'] = $day;
            $streak['active'] = $qualifies ? $streak['active'] + 1 : 0;
            $streak['daily'] = $qualifies ? $streak['daily'] + 1 : 0;
            if ($streak['daily'] > 0 && $streak['daily'] >= $streak['best']) {
                $streak['best'] = $streak['daily'];
                $streak['best_date'] = $day;
            }
            $streaks[$team] = $streak;
        }
    }

    $history = ['version' => $version, 'records' => $records, 'streaks' => $streaks];
    if ($complete) {
        $tmp = tempnam(sys_get_temp_dir(), 'sabaraja-zz-rec-');
        if ($tmp !== false) {
            $json = json_encode($history, JSON_UNESCAPED_UNICODE);
            if ($json === false || file_put_contents($tmp, $json, LOCK_EX) === false || !@rename($tmp, $cache)) {
                @unlink($tmp);
            }
        }
    }
    return $history;
}

$streakLeagues = array_fill_keys([
    'SABA CLUB FRIENDLY Virtual PES 21 - 15 Mins Play',
    'SABA INTERNATIONAL FRIENDLY Virtual FC 24 - 16 Mins Play',
    'SABA INTERNATIONAL FRIENDLY Virtual PES 21 - 20 Mins Play',
], true);
$history = zeroZeroHistory($csvPath, $mode, $teamKey, $zone, $streakLeagues);
$dailyRecords = $history['records'] ?? [];
$resultStreaks = $history['streaks'] ?? [];
$fh = zeroZeroOpenCsv($csvPath);
if (!$fh) {
    $error = 'File matches.csv tidak dapat dibaca.';
} else {
    $header = fgetcsv($fh);
    if ($header) {
        $header[0] = ltrim($header[0], "\xEF\xBB\xBF");
        $col = array_flip($header);
        $iTime = $col['match_time'] ?? null;
        $iOffset = $col['source_utc_offset'] ?? null;
        $iHome = $col['home_team'] ?? null;
        $iAway = $col['away_team'] ?? null;
        $iLeague = $col['league'] ?? null;
        $iFhHome = $col['fh_home'] ?? null;
        $iFhAway = $col['fh_away'] ?? null;
        $iFtHome = $col['ft_home'] ?? null;
        $iFtAway = $col['ft_away'] ?? null;
        $colCount = count($header);

        if ($iTime === null || $iHome === null || $iAway === null || $iLeague === null || $iFtHome === null || $iFtAway === null) {
            $error = 'Format header matches.csv tidak valid.';
        } else {
            while (($row = fgetcsv($fh)) !== false) {
                if (count($row) !== $colCount) continue;
                $matchTime = zeroZeroKickoffWib($row[$iTime], $row[$iOffset] ?? '', $zone);
                if ($matchTime === null || strncmp($matchTime, $selectedDate, 10) !== 0) continue;

                $ftH = $row[$iFtHome];
                $ftA = $row[$iFtAway];
                $fhH = $iFhHome !== null ? $row[$iFhHome] : '';
                $fhA = $iFhAway !== null ? $row[$iFhAway] : '';
                $isZero = zeroZeroMatchesMode($mode, $ftH, $ftA, $fhH, $fhA);
                if ($isZero === null) continue;

                $league = trim($row[$iLeague]);
                if ($league === '') continue;
                $leaguesOnDate[$league] = true;

                if ($selectedLeague !== '' && $league !== $selectedLeague) continue;

                $home = $cleanTeam($row[$iHome]);
                $away = $cleanTeam($row[$iAway]);
                if ($home === '' || $away === '') continue;

                $matchId = $league . '|' . $matchTime . '|' . strtolower($home) . '|' . strtolower($away);
                if (isset($seenMatches[$matchId])) continue;
                $seenMatches[$matchId] = true;

                $totalMatches++;
                if ($isZero) $totalZeroMatches++;

                $htText = (ctype_digit($fhH) && ctype_digit($fhA)) ? ($fhH . '–' . $fhA) : '—';
                $ftText = $ftH . '–' . $ftA;
                $clock = substr($matchTime, 11, 5);

                foreach ([[$home, $away, 'Home'], [$away, $home, 'Away']] as [$team, $opp, $side]) {
                    $k = $league . '|' . $teamKey($team);
                    if (!isset($teamStats[$k])) {
                        $teamStats[$k] = [
                            'team' => $team,
                            'league' => $league,
                            'played' => 0,
                            'zero' => 0,
                            'zero_matches' => [],
                        ];
                    }
                    $teamStats[$k]['played']++;
                    if ($isZero) {
                        $teamStats[$k]['zero']++;
                        $teamStats[$k]['zero_matches'][] = [
                            'time' => $clock,
                            'side' => $side,
                            'opponent' => $opp,
                            'ht' => $htText,
                            'ft' => $ftText,
                        ];
                    }
                }
            }
        }
    }
    flock($fh, LOCK_UN);
    fclose($fh);
}

$leagueList = array_keys($leaguesOnDate);
natcasesort($leagueList);
$leagueList = array_values($leagueList);

$teamsWithZero = 0;
$topTeam = null;
foreach ($teamStats as $k => &$st) {
    $st['rate'] = $st['played'] > 0 ? round(100 * $st['zero'] / $st['played'], 1) : 0.0;
    $rec = $dailyRecords[$k] ?? null;
    $st['record_max'] = $rec ? (int)$rec['max'] : $st['zero'];
    $st['record_date'] = $rec ? (string)$rec['date'] : ($st['zero'] > 0 ? $selectedDate : '');
    if ($st['zero'] > $st['record_max']) {
        $st['record_max'] = $st['zero'];
        $st['record_date'] = $selectedDate;
    }
    $st['record_rate'] = $st['record_max'] > 0 ? round(100 * $st['zero'] / $st['record_max'], 1) : null;
    if ($st['zero'] > 0) $teamsWithZero++;
    usort($st['zero_matches'], static fn($a, $b) => strcmp($b['time'], $a['time']));
}
unset($st);

$allRows = array_values($teamStats);
usort($allRows, static function ($a, $b) {
    return ($b['zero'] <=> $a['zero'])
        ?: ($b['rate'] <=> $a['rate'])
        ?: ($b['played'] <=> $a['played'])
        ?: strcasecmp($a['team'], $b['team']);
});

if (!empty($allRows) && $allRows[0]['zero'] > 0) {
    $topTeam = $allRows[0];
}

usort($allRows, static function ($a, $b) {
    return (($b['record_rate'] ?? -1) <=> ($a['record_rate'] ?? -1))
        ?: ($b['zero'] <=> $a['zero'])
        ?: ($b['played'] <=> $a['played'])
        ?: strcasecmp($a['team'], $b['team']);
});

$searchLower = strtolower($searchTerm);
$filteredRows = array_values(array_filter($allRows, static function ($row) use ($minZero, $searchLower) {
    if ($row['zero'] < $minZero) return false;
    if ($searchLower !== '' && stripos($row['team'], $searchLower) === false && stripos($row['league'], $searchLower) === false) {
        return false;
    }
    return true;
}));

$modeLabel = $modeLabels[$mode];
$zeroRateAll = $totalMatches > 0 ? number_format(100 * $totalZeroMatches / $totalMatches, 1) . '%' : '—';
?>
<style>
.zz-page{max-width:1160px;margin:0 auto;padding:24px 20px 40px;color:#1e293b}
.zz-header{display:flex;align-items:flex-end;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:20px}
.zz-header h2{font-size:clamp(1.35rem,2.6vw,1.85rem);font-weight:700;letter-spacing:-.025em;color:#0f172a;margin:0}
.zz-header p{color:#64748b;margin:4px 0 0;font-size:.88rem}
.zz-refresh-link{display:inline-flex;align-items:center;gap:6px;padding:9px 14px;border-radius:10px;border:1px solid #cbd5e1;background:#fff;color:#1e293b;font-size:.82rem;font-weight:600;text-decoration:none;transition:all .15s}
.zz-refresh-link:hover{border-color:#2563eb;color:#2563eb;background:#eff6ff}
.zz-filter{background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:18px;display:grid;grid-template-columns:160px 1fr 1fr 130px 120px auto;gap:12px;align-items:end;margin-bottom:20px}
.zz-field label{display:block;font-size:.76rem;font-weight:600;color:#475569;margin-bottom:5px}
.zz-field input,.zz-field select{width:100%;border:1px solid #cbd5e1;border-radius:8px;padding:9px 11px;background:#fff;font-size:.86rem;color:#0f172a}
.zz-actions{display:flex;gap:8px;align-items:center}
.zz-actions button{background:#2563eb;color:#fff;border:0;border-radius:8px;padding:9px 16px;font-size:.85rem;font-weight:600;cursor:pointer}
.zz-actions button:hover{background:#1d4ed8}
.zz-actions a{color:#64748b;font-size:.83rem;padding:9px 8px;text-decoration:none}
.zz-actions a:hover{color:#0f172a}
.zz-cards{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin-bottom:20px}
.zz-card{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:16px 18px}
.zz-card-label{font-size:.74rem;font-weight:600;text-transform:uppercase;letter-spacing:.04em;color:#64748b}
.zz-card-value{font-size:1.45rem;font-weight:700;color:#0f172a;margin-top:4px;font-variant-numeric:tabular-nums}
.zz-card-sub{font-size:.78rem;color:#64748b;margin-top:2px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.zz-card.is-highlight{border-color:#fca5a5;background:#fef2f2}
.zz-card.is-highlight .zz-card-value{color:#b91c1c}
.zz-table-wrap{overflow-x:auto;background:#fff;border:1px solid #e2e8f0;border-radius:14px}
.zz-table{width:100%;border-collapse:collapse;font-size:.86rem;text-align:left;min-width:720px}
.zz-table th{background:#f8fafc;color:#64748b;font-size:.72rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em;padding:12px 14px;border-bottom:1px solid #e2e8f0}
.zz-table td{padding:12px 14px;border-bottom:1px solid #f1f5f9;vertical-align:top}
.zz-table tr:last-child td{border-bottom:0}
.zz-table tr:hover td{background:#f8fafc}
.zz-rank{color:#94a3b8;font-weight:600;width:44px;font-variant-numeric:tabular-nums}
.zz-team-name{font-weight:700;color:#0f172a}
.zz-league-name{font-size:.78rem;color:#64748b;margin-top:2px}
.zz-badge{display:inline-flex;align-items:center;gap:4px;padding:4px 10px;border-radius:999px;font-weight:700;font-size:.82rem;font-variant-numeric:tabular-nums;white-space:nowrap}
.zz-badge.is-hot{background:#fee2e2;color:#b91c1c;border:1px solid #fca5a5}
.zz-badge.is-warn{background:#fef3c7;color:#b45309;border:1px solid #fcd34d}
.zz-badge.is-cool{background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe}
.zz-badge.is-zero{background:#f1f5f9;color:#64748b;border:1px solid #e2e8f0}
.zz-record-val{font-weight:700;color:#0f172a;font-variant-numeric:tabular-nums;white-space:nowrap}
.zz-record-date{font-size:.75rem;color:#64748b;margin-top:2px;white-space:nowrap}
.zz-record-tag{display:inline-block;margin-left:6px;padding:2px 6px;border-radius:6px;background:#fef3c7;color:#92400e;font-size:.7rem;font-weight:700;vertical-align:middle}
.zz-num{font-variant-numeric:tabular-nums;white-space:nowrap}
.zz-details summary{cursor:pointer;color:#2563eb;font-size:.8rem;font-weight:600;user-select:none}
.zz-details ul{margin:8px 0 0;padding-left:16px;font-size:.78rem;color:#334155;line-height:1.6}
.zz-details li span{color:#64748b}
.zz-empty{padding:28px 20px;text-align:center;color:#64748b;font-size:.9rem}
@media(max-width:1024px){.zz-filter{grid-template-columns:1fr 1fr 1fr}.zz-cards{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:640px){.zz-page{padding:16px 14px 32px}.zz-filter{grid-template-columns:1fr}.zz-cards{grid-template-columns:1fr}}
</style>

<section class="zz-page">
  <div class="zz-header">
    <div>
      <h2>Tim <?= $escape($modeLabel) ?> Harian</h2>
      <p>Pantau berapa kali tiap tim bermain <?= $escape($modeLabel) ?> pada tanggal terpilih dari <code>matches.csv</code> (kickoff WIB).</p>
    </div>
    <a class="zz-refresh-link" href="index.php?page=pattern">Perbarui data di Pola Pertandingan →</a>
  </div>

  <form class="zz-filter" method="get">
    <input type="hidden" name="page" value="zero-zero">
    <div class="zz-field">
      <label for="zz-date">Tanggal (WIB)</label>
      <input id="zz-date" name="date" type="date" value="<?= $escape($selectedDate) ?>">
    </div>
    <div class="zz-field">
      <label for="zz-league">Liga</label>
      <select id="zz-league" name="league">
        <option value="">Semua liga (<?= count($leagueList) ?>)</option>
        <?php foreach ($leagueList as $lg): ?>
          <option value="<?= $escape($lg) ?>" <?= $selectedLeague === $lg ? 'selected' : '' ?>><?= $escape($lg) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="zz-field">
      <label for="zz-search">Cari tim</label>
      <input id="zz-search" name="search" type="search" value="<?= $escape($searchTerm) ?>" placeholder="Contoh: Real Madrid" autocomplete="off">
    </div>
    <div class="zz-field">
      <label for="zz-mode">Jenis hasil</label>
      <select id="zz-mode" name="mode">
        <?php foreach ($modeLabels as $value => $label): ?>
          <option value="<?= $escape($value) ?>" <?= $mode === $value ? 'selected' : '' ?>><?= $escape($label) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="zz-field">
      <label for="zz-min">Minimal hasil</label>
      <select id="zz-min" name="min_zero">
        <option value="0" <?= $minZero === 0 ? 'selected' : '' ?>>Semua (≥ 0×)</option>
        <option value="1" <?= $minZero === 1 ? 'selected' : '' ?>>≥ 1×</option>
        <option value="2" <?= $minZero === 2 ? 'selected' : '' ?>>≥ 2×</option>
        <option value="3" <?= $minZero === 3 ? 'selected' : '' ?>>≥ 3×</option>
        <option value="4" <?= $minZero === 4 ? 'selected' : '' ?>>≥ 4×</option>
        <option value="5" <?= $minZero === 5 ? 'selected' : '' ?>>≥ 5×</option>
      </select>
    </div>
    <div class="zz-actions">
      <button type="submit">Tampilkan</button>
      <a href="index.php?page=zero-zero">Reset</a>
    </div>
  </form>

  <?php if ($error): ?>
    <div class="zz-table-wrap"><p class="zz-empty" role="alert"><?= $escape($error) ?></p></div>
  <?php else: ?>
    <div class="zz-cards">
      <div class="zz-card">
        <div class="zz-card-label">Pertandingan Selesai</div>
        <div class="zz-card-value"><?= number_format($totalMatches) ?></div>
        <div class="zz-card-sub">Tanggal <?= $escape($selectedDate) ?> (WIB)</div>
      </div>
      <div class="zz-card">
        <div class="zz-card-label">Total Laga <?= $escape($modeLabel) ?></div>
        <div class="zz-card-value"><?= number_format($totalZeroMatches) ?></div>
        <div class="zz-card-sub"><?= $escape($zeroRateAll) ?> dari seluruh laga</div>
      </div>
      <div class="zz-card">
        <div class="zz-card-label">Tim Pernah <?= $escape($modeLabel) ?></div>
        <div class="zz-card-value"><?= number_format($teamsWithZero) ?></div>
        <div class="zz-card-sub">Ditampilkan: <?= number_format(count($filteredRows)) ?> tim</div>
      </div>
      <div class="zz-card <?= ($topTeam && $topTeam['zero'] >= 4) ? 'is-highlight' : '' ?>">
        <div class="zz-card-label">Terbanyak <?= $escape($modeLabel) ?></div>
        <?php if ($topTeam): ?>
          <div class="zz-card-value"><?= $escape($topTeam['team']) ?> · <?= $topTeam['zero'] ?>×</div>
          <div class="zz-card-sub" title="<?= $escape($topTeam['league']) ?>"><?= $topTeam['zero'] ?>/<?= $topTeam['played'] ?> laga (<?= number_format($topTeam['rate'], 1) ?>%) · <?= $escape($topTeam['league']) ?></div>
        <?php else: ?>
          <div class="zz-card-value">—</div>
          <div class="zz-card-sub">Belum ada hasil <?= $escape($modeLabel) ?></div>
        <?php endif; ?>
      </div>
    </div>

    <div class="zz-table-wrap">
      <?php if (!$filteredRows): ?>
        <p class="zz-empty">
          <?php if ($totalMatches === 0): ?>
            Belum ada data pertandingan di <code>matches.csv</code> untuk tanggal <strong><?= $escape($selectedDate) ?></strong>. Buka menu <a href="index.php?page=pattern" style="color:#2563eb;font-weight:600">Pola Pertandingan</a> lalu klik <strong>Perbarui tanggal ini</strong>.
          <?php else: ?>
            Tidak ada tim yang cocok dengan filter (minimal <?= $minZero ?>× <?= $escape($modeLabel) ?><?= $searchTerm !== '' ? ', pencarian "' . $escape($searchTerm) . '"' : '' ?>).
          <?php endif; ?>
        </p>
      <?php else: ?>
        <table class="zz-table">
          <thead>
            <tr>
              <th>#</th>
              <th>Tim &amp; Liga</th>
              <th>Jumlah <?= $escape($modeLabel) ?></th>
              <th>Rekor 1 Hari</th>
              <th>Total Main</th>
              <th>% Rekor 1 Hari</th>
              <th>Streak Aktif <?= $escape($modeLabel) ?></th>
              <th>Rekor Harian <?= $escape($modeLabel) ?> (WIB)</th>
              <th>Rincian Laga <?= $escape($modeLabel) ?></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($filteredRows as $idx => $row):
              $badgeClass = $row['zero'] >= 5 ? 'is-hot' : ($row['zero'] >= 3 ? 'is-warn' : ($row['zero'] >= 1 ? 'is-cool' : 'is-zero'));
              $isAtRecord = $row['zero'] > 0 && $row['record_max'] > 0 && $row['zero'] >= $row['record_max'];
            ?>
              <tr>
                <td class="zz-rank"><?= $idx + 1 ?></td>
                <td>
                  <div class="zz-team-name"><?= $escape($row['team']) ?></div>
                  <div class="zz-league-name"><?= $escape($row['league']) ?></div>
                </td>
                <td>
                  <span class="zz-badge <?= $badgeClass ?>"><?= $row['zero'] ?>× <?= $escape($modeLabel) ?></span>
                </td>
                <td>
                  <?php if ($row['record_max'] > 0): ?>
                    <div class="zz-record-val"><?= $row['record_max'] ?>×<?php if ($isAtRecord): ?><span class="zz-record-tag">Rekor!</span><?php endif; ?></div>
                    <div class="zz-record-date"><?= $escape($row['record_date']) ?></div>
                  <?php else: ?>
                    <span style="color:#94a3b8">—</span>
                  <?php endif; ?>
                </td>
                <td class="zz-num"><?= $row['played'] ?> laga</td>
                <td class="zz-num"><?= $row['record_rate'] === null ? '—' : number_format($row['record_rate'], 1) . '%' ?></td>
                <td>
                  <?php $resultStreak = $resultStreaks[$row['league'] . '|' . $teamKey($row['team'])] ?? null; ?>
                  <?php if ($resultStreak !== null): ?>
                    <div class="zz-record-val">Aktif <?= $resultStreak['active'] ?>×</div>
                  <?php else: ?>
                    <span style="color:#94a3b8">—</span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if (($resultStreak['best'] ?? 0) > 0): ?>
                    <div class="zz-record-val"><?= $resultStreak['best'] ?>×</div>
                    <div class="zz-record-date"><?= $escape($resultStreak['best_date']) ?></div>
                  <?php else: ?>
                    <span style="color:#94a3b8">—</span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if (!$row['zero_matches']): ?>
                    <span style="color:#94a3b8">—</span>
                  <?php else: ?>
                    <details class="zz-details" <?= ($searchTerm !== '' || $row['zero'] >= 4) ? 'open' : '' ?>>
                      <summary>Lihat <?= count($row['zero_matches']) ?> laga</summary>
                      <ul>
                        <?php foreach ($row['zero_matches'] as $m): ?>
                          <li>
                            <strong><?= $escape($m['time']) ?></strong>
                            <span>(<?= $escape($m['side']) ?>)</span>
                            vs <?= $escape($m['opponent']) ?>
                            <span>· HT <?= $escape($m['ht']) ?> · FT <?= $escape($m['ft']) ?></span>
                          </li>
                        <?php endforeach; ?>
                      </ul>
                    </details>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</section>
