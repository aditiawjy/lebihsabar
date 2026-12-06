<?php
function patternH2hKey($home, $away) {
    $teams = array_map(static fn($name) => strtolower(trim(preg_replace('/\s+/', ' ', preg_replace('/\s*\(V\)/i', '', $name)))), [$home, $away]);
    sort($teams, SORT_STRING);
    return implode('|', $teams);
}

function patternH2hDecodeMeeting(string $encoded): array {
    $parts = explode('|', $encoded);
    $ftHome = (int)($parts[3] ?? 0);
    $ftAway = (int)($parts[4] ?? 0);
    $htHome = ($parts[5] ?? '') === '' ? null : (int)$parts[5];
    $htAway = ($parts[6] ?? '') === '' ? null : (int)$parts[6];
    return [
        'time' => $parts[0] ?? '',
        'home' => $parts[1] ?? '',
        'away' => $parts[2] ?? '',
        'ft' => $ftHome . '–' . $ftAway,
        'totalGoals' => $ftHome + $ftAway,
        'htHome' => $htHome,
        'htAway' => $htAway,
    ];
}

function patternH2hRecentBefore(array $stats, string $before, int $limit = 2): array {
    $byTime = [];
    foreach ($stats['m'] ?? [] as $encoded) {
        $sep = strpos($encoded, '|');
        if ($sep === false) continue;
        $time = substr($encoded, 0, $sep);
        if ($time === '' || $time >= $before) continue;
        $meeting = patternH2hDecodeMeeting($encoded);
        if (isset($byTime[$time]) && $byTime[$time]['totalGoals'] !== $meeting['totalGoals']) {
            // Conflicting duplicates cannot establish a reliable result.
            $byTime[$time]['totalGoals'] = null;
            $byTime[$time]['ft'] = 'hasil berbeda';
        } elseif (!isset($byTime[$time])) {
            $byTime[$time] = $meeting;
        }
    }
    krsort($byTime, SORT_STRING);
    return array_slice(array_values($byTime), 0, $limit);
}

function patternH2hStats() {
    $file = __DIR__ . '/matches.csv';
    $cache = sys_get_temp_dir() . '/sabaraja-h2h-' . md5(__DIR__) . '.json';
    clearstatcache(true, $file);
    $version = '9:' . filemtime($file) . ':' . filesize($file);
    $stored = is_file($cache) ? json_decode(file_get_contents($cache), true) : null;
    if (($stored['version'] ?? null) === $version) {
        return $stored['stats'];
    }
    unset($stored);

    $handle = @fopen($file, 'r');
    if (!$handle) return [];
    if (!flock($handle, LOCK_SH)) {
        fclose($handle);
        return [];
    }

    $header = fgetcsv($handle);
    if (!$header) {
        flock($handle, LOCK_UN);
        fclose($handle);
        return [];
    }
    $header[0] = ltrim($header[0], "\xEF\xBB\xBF");
    $col = array_flip($header);
    $iTime = $col['match_time'] ?? null;
    $iHome = $col['home_team'] ?? null;
    $iAway = $col['away_team'] ?? null;
    $iLeague = $col['league'] ?? null;
    $iFhHome = $col['fh_home'] ?? null;
    $iFhAway = $col['fh_away'] ?? null;
    $iFtHome = $col['ft_home'] ?? null;
    $iFtAway = $col['ft_away'] ?? null;
    $iOffset = $col['source_utc_offset'] ?? null;
    if ($iTime === null || $iHome === null || $iAway === null || $iLeague === null || $iFtHome === null || $iFtAway === null) {
        flock($handle, LOCK_UN);
        fclose($handle);
        return [];
    }

    $colCount = count($header);
    $zone = new DateTimeZone('Asia/Singapore');
    $stats = [];
    $seen = [];

    while (($values = fgetcsv($handle)) !== false) {
        if (count($values) !== $colCount) continue;
        $ftHomeStr = $values[$iFtHome];
        $ftAwayStr = $values[$iFtAway];
        if (!ctype_digit($ftHomeStr) || !ctype_digit($ftAwayStr)) continue;

        $rawTime = $values[$iTime];
        if ($rawTime === '' || !preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(?::\d{2})?(?:Z|[+-]\d{2}:\d{2})?$/D', $rawTime)) continue;

        $league = $values[$iLeague];
        $homeRaw = $values[$iHome];
        $awayRaw = $values[$iAway];
        $identity = $league . '|' . $rawTime . '|' . $homeRaw . '|' . $awayRaw;
        if (isset($seen[$identity])) continue;
        $seen[$identity] = true;

        $offset = $iOffset !== null ? ($values[$iOffset] ?? '') : '';
        $parseTime = $rawTime;
        if ($offset !== '' && preg_match('/^[+-]\d{2}:\d{2}$/D', $offset) && strlen($parseTime) === 19) {
            $parseTime .= $offset;
        }
        try {
            $meetingTime = (new DateTimeImmutable($parseTime, $zone))->setTimezone($zone)->format('c');
        } catch (Exception $e) {
            continue;
        }

        $ftH = (int)$ftHomeStr;
        $ftA = (int)$ftAwayStr;
        $fhHomeStr = $iFhHome !== null ? $values[$iFhHome] : '';
        $fhAwayStr = $iFhAway !== null ? $values[$iFhAway] : '';
        $validHt = ctype_digit($fhHomeStr) && ctype_digit($fhAwayStr) && (int)$fhHomeStr <= $ftH && (int)$fhAwayStr <= $ftA;

        $homeClean = str_replace('|', ' ', trim((string)preg_replace('/\s*\(V\)/i', '', $homeRaw)));
        $awayClean = str_replace('|', ' ', trim((string)preg_replace('/\s*\(V\)/i', '', $awayRaw)));
        $key = $league . '|' . patternH2hKey($homeRaw, $awayRaw);

        $stats[$key]['m'][] = $meetingTime . '|' . $homeClean . '|' . $awayClean . '|' . $ftH . '|' . $ftA . '|' . ($validHt ? (int)$fhHomeStr : '') . '|' . ($validHt ? (int)$fhAwayStr : '');
    }

    $complete = feof($handle);
    flock($handle, LOCK_UN);
    fclose($handle);
    unset($seen);

    clearstatcache(true, $file);
    if (!$complete || $version !== '9:' . filemtime($file) . ':' . filesize($file)) {
        return [];
    }

    $temporary = tempnam(sys_get_temp_dir(), 'sabaraja-h2h-');
    if ($temporary !== false) {
        $json = json_encode(['version' => $version, 'stats' => $stats], JSON_UNESCAPED_UNICODE);
        if ($json === false || file_put_contents($temporary, $json, LOCK_EX) === false || !@rename($temporary, $cache)) {
            @unlink($temporary);
        }
        unset($json);
    }

    return $stats;
}

function patternH2hProfile(array $stats, string $before): ?array {
    $byTime = [];
    foreach ($stats['m'] ?? [] as $encoded) {
        $sep = strpos($encoded, '|');
        if ($sep === false) continue;
        $time = substr($encoded, 0, $sep);
        if ($time === '' || $time >= $before) continue;
        $parts = explode('|', $encoded);
        $totalGoals = (int)($parts[3] ?? 0) + (int)($parts[4] ?? 0);
        if (isset($byTime[$time]) && $byTime[$time] !== $totalGoals) {
            $byTime[$time] = null;
        } elseif (!array_key_exists($time, $byTime)) {
            $byTime[$time] = $totalGoals;
        }
    }
    $goals = [];
    foreach ($byTime as $g) {
        if ($g !== null) $goals[] = $g;
    }
    $n = count($goals);
    if ($n < 5) return null;
    $under15 = 0;
    $zero = 0;
    $sum = 0;
    foreach ($goals as $g) {
        $sum += $g;
        if ($g < 2) $under15++;
        if ($g === 0) $zero++;
    }
    return [
        'n' => $n,
        'avg' => round($sum / $n, 2),
        'under15' => round(100 * $under15 / $n, 1),
        'zero' => round(100 * $zero / $n, 1),
    ];
}
