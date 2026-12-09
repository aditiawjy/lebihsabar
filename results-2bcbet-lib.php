<?php

const RESULTS_2BCBET_ENDPOINT = 'https://www.2bcbet.com/Handle/Result.ashx';
const RESULTS_2BCBET_REFERER = 'https://www.2bcbet.com/2bc/Purpose/Result.aspx';

function results2bcbetLeagueMap(): array {
    return [
        50626 => ['events' => '10026214', 'event_name' => 'SABA CLUB FRIENDLY Virtual PES 21 - 15 Mins Play', 'efootball' => false],
        111605 => ['events' => '10031403', 'event_name' => 'SABA INTERNATIONAL FRIENDLY Virtual FC 24 - 16 Mins Play', 'efootball' => false],
        50627 => ['events' => '10026211', 'event_name' => 'SABA INTERNATIONAL FRIENDLY Virtual PES 21 - 20 Mins Play', 'efootball' => false],
        116012 => ['events' => '10031619', 'event_name' => 'SABA VIETNAM V LEAGUE 1 Virtual PES 24 - 15 Mins Play', 'efootball' => false],
        118080 => ['events' => '10031501', 'event_name' => 'E-FOOTBALL F24 ELITE CLUB FRIENDLY - 16 Mins Play', 'efootball' => true],
        118077 => ['events' => '10031502', 'event_name' => 'E-FOOTBALL F24 INTERNATIONAL FRIENDLY - 16 Mins Play', 'efootball' => true],
        138202 => ['events' => '10034432', 'event_name' => 'E-FOOTBALL F26 ELITE CLUB FRIENDLY - 16 Mins Play', 'efootball' => true],
        138646 => ['events' => '10034496', 'event_name' => 'E-FOOTBALL F26 INTERNATIONAL FRIENDLY - 16 Mins Play', 'efootball' => true],
    ];
}

function results2bcbetDir(): string {
    $envDir = trim((string)(getenv('SABARAJA_RESULTS_DIR') ?: ''));
    if ($envDir !== '' && (is_dir($envDir) || is_dir(dirname($envDir)) || is_dir(dirname(dirname($envDir))))) {
        return rtrim($envDir, '\\/');
    }
    $localAppData = trim((string)(getenv('LOCALAPPDATA') ?: ''));
    if ($localAppData === '') {
        $userProfile = trim((string)(getenv('USERPROFILE') ?: ''));
        if ($userProfile !== '') {
            $localAppData = rtrim($userProfile, '\\/') . '/AppData/Local';
        }
    }
    if ($localAppData !== '') {
        return rtrim($localAppData, '\\/') . '/Sabaraja/results';
    }
    return rtrim(sys_get_temp_dir(), '\\/') . '/sabaraja-results';
}

function results2bcbetNormalizeTeam(string $name, bool $efootball): string {
    $clean = trim((string)preg_replace('/\s+/', ' ', $name));
    if ($clean === '') {
        return '';
    }
    if ($efootball) {
        $clean = trim((string)preg_replace('/\s*\(V\)\s*$/i', '', $clean));
        if ($clean !== '' && stripos($clean, 'e-') !== 0) {
            $clean = 'e-' . $clean;
        }
    }
    return $clean;
}

function results2bcbetNormalizeDate(string $rawDate, DateTimeZone $zone): ?string {
    $rawDate = trim($rawDate);
    if ($rawDate === '') {
        return null;
    }
    try {
        $dt = (new DateTimeImmutable($rawDate, $zone))->setTimezone($zone);
    } catch (Throwable $e) {
        return null;
    }
    $minute = (int)$dt->format('i');
    if ($minute >= 1 && $minute <= 3) {
        $dt = $dt->setTime((int)$dt->format('H'), 0, 0);
    } elseif ($dt->format('H:i:s') === '23:59:00') {
        $dt = $dt->modify('+1 minute');
    }
    return $dt->format('Y-m-d\TH:i:sP');
}

function results2bcbetNormalizeRow(array $row, array $meta, DateTimeZone $zone): ?array {
    $matchDate = results2bcbetNormalizeDate((string)($row['MatchDate'] ?? ''), $zone);
    $home = results2bcbetNormalizeTeam((string)($row['HomeName'] ?? ''), $meta['efootball']);
    $away = results2bcbetNormalizeTeam((string)($row['AwayName'] ?? ''), $meta['efootball']);
    if ($matchDate === null || $home === '' || $away === '') {
        return null;
    }

    $halfState = (int)($row['HalfState'] ?? 0);
    $fullState = (int)($row['FullState'] ?? 0);
    $halfScore = trim((string)($row['HalfScore'] ?? ''));
    $fullScore = trim((string)($row['FullScore'] ?? ''));
    $stateStr = trim((string)($row['StateStr'] ?? ''));

    $postponed = in_array($fullState, [2, 3, 4], true)
        || in_array($halfState, [2, 3, 4], true)
        || (bool)preg_match('/refund|abandon|postpon|cancel/i', $fullScore . ' ' . $halfScore . ' ' . $stateStr);

    $htOk = !$postponed && $halfState === 1 && (bool)preg_match('/^(\d+):(\d+)$/D', $halfScore, $ht);
    $ftOk = !$postponed && $fullState === 1 && (bool)preg_match('/^(\d+):(\d+)$/D', $fullScore, $ft);

    $htPart = $htOk ? ($ht[1] . ':' . $ht[2]) : '0:0';
    $ftPart = $ftOk ? ($ft[1] . ':' . $ft[2]) : '0:0';

    return [
        'events' => $meta['events'],
        'event_name' => $meta['event_name'],
        'match_date' => $matchDate,
        'home_name' => $home,
        'away_name' => $away,
        'fs_home' => $htPart . '_' . $ftPart,
        'fs_away' => '',
        'ht_home' => '',
        'ht_away' => '',
        'st_fs' => $ftOk ? 'Y' : 'N',
        'st_hs' => $htOk ? 'Y' : 'N',
        'st_postponed' => $postponed ? 'Y' : 'N',
        'st_neutral' => !empty($row['IsNeutral']) ? 'Y' : 'N',
        'no_partai' => (string)($row['MatchID'] ?? ''),
    ];
}

function results2bcbetCreateHandle(string $reportDate, int $leagueId) {
    $ch = curl_init(RESULTS_2BCBET_ENDPOINT);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'Method' => 'GetSportResult',
            'ReportDate' => $reportDate,
            'ReportDateTo' => '',
            'SportID' => '1',
            'LeagueID' => (string)$leagueId,
            'OrMode' => '0',
        ]),
        CURLOPT_HTTPHEADER => [
            'Referer: ' . RESULTS_2BCBET_REFERER,
            'X-Requested-With: XMLHttpRequest',
            'Content-Type: application/x-www-form-urlencoded; charset=UTF-8',
            'Accept: application/json, text/javascript, */*; q=0.01',
        ],
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    return $ch;
}

function results2bcbetFetchBatch(string $reportDate, array $leagueIds): array {
    $mh = curl_multi_init();
    $handles = [];
    foreach ($leagueIds as $leagueId) {
        $ch = results2bcbetCreateHandle($reportDate, $leagueId);
        $handles[$leagueId] = $ch;
        curl_multi_add_handle($mh, $ch);
    }

    do {
        $status = curl_multi_exec($mh, $running);
        if ($running > 0) {
            curl_multi_select($mh, 1.0);
        }
    } while ($running > 0 && $status === CURLM_OK);

    $results = [];
    $failed = [];
    foreach ($handles as $leagueId => $ch) {
        $body = curl_multi_getcontent($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);

        if ($curlErr !== '' || $httpCode !== 200 || $body === false) {
            $failed[$leagueId] = $httpCode > 0 ? "HTTP $httpCode" : ($curlErr ?: 'koneksi gagal');
            continue;
        }

        $decoded = json_decode(ltrim((string)$body, "\xEF\xBB\xBF"), true);
        if (!is_array($decoded)) {
            $failed[$leagueId] = 'respons bukan JSON valid';
            continue;
        }

        $results[$leagueId] = $decoded;
    }

    curl_multi_close($mh);
    return [$results, $failed];
}

function results2bcbetFetchDate(string $isoDate, ?string $outputFile = null): array {
    if (!function_exists('curl_init')) {
        throw new RuntimeException('Ekstensi PHP cURL tidak tersedia.');
    }
    $zone = new DateTimeZone('Asia/Singapore');
    $day = DateTimeImmutable::createFromFormat('!Y-m-d', $isoDate, $zone);
    if (!$day || $day->format('Y-m-d') !== $isoDate) {
        throw new RuntimeException('Tanggal tidak valid.');
    }
    $reportDate = $day->format('d/m/Y');
    $leagueMap = results2bcbetLeagueMap();
    $leagueIds = array_keys($leagueMap);

    [$fetched, $failed] = results2bcbetFetchBatch($reportDate, $leagueIds);
    if ($failed) {
        usleep(400000);
        [$retried, $stillFailed] = results2bcbetFetchBatch($reportDate, array_keys($failed));
        $fetched = $fetched + $retried;
        $failed = $stillFailed;
    }

    if ($failed) {
        $reason = reset($failed);
        throw new RuntimeException('Koneksi ke API Results 2bcbet gagal (' . $reason . ').');
    }

    $rows = [];
    foreach ($leagueMap as $leagueId => $meta) {
        foreach ($fetched[$leagueId] ?? [] as $rawRow) {
            if (!is_array($rawRow)) {
                continue;
            }
            $normalized = results2bcbetNormalizeRow($rawRow, $meta, $zone);
            if ($normalized !== null) {
                $rows[] = $normalized;
            }
        }
    }

    $payload = [
        'status' => 1,
        'source' => '2bcbet',
        'report_date' => $reportDate,
        'data' => $rows,
    ];

    if ($outputFile !== null) {
        $dir = dirname($outputFile);
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException('Folder data Results tidak dapat dibuat.');
        }
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($encoded === false) {
            throw new RuntimeException('Data Results tidak dapat diserialisasi.');
        }
        $tmp = $outputFile . '.tmp';
        if (file_put_contents($tmp, $encoded, LOCK_EX) === false || !@rename($tmp, $outputFile)) {
            @unlink($tmp);
            throw new RuntimeException('Berkas cache Results tidak dapat disimpan.');
        }
    }

    return $payload;
}
