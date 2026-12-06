"""Fetch Results JSON from 2bcbet.com without a browser or login session."""
import argparse
from concurrent.futures import ThreadPoolExecutor
from datetime import date, datetime, timedelta, timezone
import json
import os
from pathlib import Path
import re
import sys
import time as _time
from urllib.error import HTTPError, URLError
from urllib.parse import urlencode
from urllib.request import Request, urlopen

ENDPOINT = 'https://www.2bcbet.com/Handle/Result.ashx'
REFERER = 'https://www.2bcbet.com/2bc/Purpose/Result.aspx'
CONFIG = Path(os.environ.get('LOCALAPPDATA', str(Path.home()))) / 'Sabaraja' / 'msports-session.bin'
TZ_PLUS8 = timezone(timedelta(hours=8))

LEAGUE_MAP = {
    50626: {'events': '10026214', 'event_name': 'SABA CLUB FRIENDLY Virtual PES 21 - 15 Mins Play', 'efootball': False},
    111605: {'events': '10031403', 'event_name': 'SABA INTERNATIONAL FRIENDLY Virtual FC 24 - 16 Mins Play', 'efootball': False},
    50627: {'events': '10026211', 'event_name': 'SABA INTERNATIONAL FRIENDLY Virtual PES 21 - 20 Mins Play', 'efootball': False},
    116012: {'events': '10031619', 'event_name': 'SABA VIETNAM V LEAGUE 1 Virtual PES 24 - 15 Mins Play', 'efootball': False},
    118080: {'events': '10031501', 'event_name': 'E-FOOTBALL F24 ELITE CLUB FRIENDLY - 16 Mins Play', 'efootball': True},
    118077: {'events': '10031502', 'event_name': 'E-FOOTBALL F24 INTERNATIONAL FRIENDLY - 16 Mins Play', 'efootball': True},
    138202: {'events': '10034432', 'event_name': 'E-FOOTBALL F26 ELITE CLUB FRIENDLY - 16 Mins Play', 'efootball': True},
    138646: {'events': '10034496', 'event_name': 'E-FOOTBALL F26 INTERNATIONAL FRIENDLY - 16 Mins Play', 'efootball': True},
}
ENABLED_RESULT_LEAGUES = tuple(LEAGUE_MAP.keys())


def protect_local(data, decrypt=False):
    """Windows DPAPI: only the current Windows account can decrypt this file."""
    import ctypes
    from ctypes import wintypes

    class Blob(ctypes.Structure):
        _fields_ = [('size', wintypes.DWORD), ('data', ctypes.POINTER(ctypes.c_byte))]

    buffer = ctypes.create_string_buffer(data)
    source = Blob(len(data), ctypes.cast(buffer, ctypes.POINTER(ctypes.c_byte)))
    target = Blob()
    crypt = ctypes.windll.crypt32
    if decrypt:
        ok = crypt.CryptUnprotectData(ctypes.byref(source), None, None, None, None, 1, ctypes.byref(target))
    else:
        ok = crypt.CryptProtectData(ctypes.byref(source), 'Sabaraja MSports session', None, None, None, 1, ctypes.byref(target))
    if not ok:
        raise ValueError('Konfigurasi sesi Windows tidak dapat diproses.')
    try:
        return ctypes.string_at(target.data, target.size)
    finally:
        ctypes.windll.kernel32.LocalFree(target.data)


def normalize_team(name, efootball=False):
    clean = re.sub(r'\s+', ' ', str(name or '')).strip()
    if not clean:
        return ''
    if efootball:
        clean = re.sub(r'\s*\(V\)\s*$', '', clean, flags=re.I).strip()
        if clean and not clean.lower().startswith('e-'):
            clean = 'e-' + clean
    return clean


def normalize_match_date(raw_date):
    raw = str(raw_date or '').strip()
    if not raw:
        return None
    try:
        dt = datetime.fromisoformat(raw.replace('Z', '+00:00'))
    except ValueError:
        return None
    dt = dt.replace(tzinfo=TZ_PLUS8) if dt.tzinfo is None else dt.astimezone(TZ_PLUS8)
    if 1 <= dt.minute <= 3:
        dt = dt.replace(minute=0, second=0, microsecond=0)
    elif (dt.hour, dt.minute, dt.second) == (23, 59, 0):
        dt = dt + timedelta(minutes=1)
    return dt.isoformat(timespec='seconds')


def normalize_row(row, meta):
    match_date = normalize_match_date(row.get('MatchDate'))
    home = normalize_team(row.get('HomeName'), meta['efootball'])
    away = normalize_team(row.get('AwayName'), meta['efootball'])
    if not match_date or not home or not away:
        return None

    half_state = int(row.get('HalfState') or 0)
    full_state = int(row.get('FullState') or 0)
    half_score = str(row.get('HalfScore') or '').strip()
    full_score = str(row.get('FullScore') or '').strip()
    state_str = str(row.get('StateStr') or '').strip()

    postponed = (
        full_state in (2, 3, 4)
        or half_state in (2, 3, 4)
        or bool(re.search(r'refund|abandon|postpon|cancel', f'{full_score} {half_score} {state_str}', re.I))
    )

    ht_match = None if postponed or half_state != 1 else re.fullmatch(r'(\d+):(\d+)', half_score)
    ft_match = None if postponed or full_state != 1 else re.fullmatch(r'(\d+):(\d+)', full_score)

    ht_part = f'{ht_match[1]}:{ht_match[2]}' if ht_match else '0:0'
    ft_part = f'{ft_match[1]}:{ft_match[2]}' if ft_match else '0:0'

    return {
        'events': meta['events'],
        'event_name': meta['event_name'],
        'match_date': match_date,
        'home_name': home,
        'away_name': away,
        'fs_home': f'{ht_part}_{ft_part}',
        'fs_away': '',
        'ht_home': '',
        'ht_away': '',
        'st_fs': 'Y' if ft_match else 'N',
        'st_hs': 'Y' if ht_match else 'N',
        'st_postponed': 'Y' if postponed else 'N',
        'st_neutral': 'Y' if row.get('IsNeutral') else 'N',
        'no_partai': str(row.get('MatchID') or ''),
    }


def fetch_league_results(report_date, league_id, opener=urlopen):
    body = urlencode({
        'Method': 'GetSportResult',
        'ReportDate': report_date,
        'ReportDateTo': '',
        'SportID': '1',
        'LeagueID': str(league_id),
        'OrMode': '0',
    }).encode('utf-8')
    headers = {
        'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        'Referer': REFERER,
        'X-Requested-With': 'XMLHttpRequest',
        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
        'Accept': 'application/json, text/javascript, */*; q=0.01',
    }
    for attempt in range(2):
        request = Request(ENDPOINT, data=body, method='POST', headers=headers)
        try:
            with opener(request, timeout=25) as response:
                result = json.loads(response.read().decode('utf-8-sig'))
            break
        except HTTPError as error:
            raise ValueError(f'API mengembalikan HTTP {error.code}.') from None
        except (URLError, TimeoutError, OSError):
            if attempt == 0:
                _time.sleep(0.5)
                continue
            raise ValueError('Koneksi ke API Results gagal atau timeout.') from None
        except (ValueError, UnicodeError):
            raise ValueError('Respons API bukan JSON yang valid.') from None
    if not isinstance(result, list):
        raise ValueError('Struktur data Results berubah; respons tidak disimpan.')
    return result


def fetch_enabled_results(day, opener=urlopen):
    report_date = day.strftime('%d/%m/%Y')
    with ThreadPoolExecutor(max_workers=min(4, len(ENABLED_RESULT_LEAGUES))) as pool:
        fetched = list(pool.map(
            lambda league_id: (league_id, fetch_league_results(report_date, league_id, opener=opener)),
            ENABLED_RESULT_LEAGUES,
        ))
    rows = []
    for league_id, items in fetched:
        meta = LEAGUE_MAP[league_id]
        for raw_row in items:
            if not isinstance(raw_row, dict):
                continue
            normalized = normalize_row(raw_row, meta)
            if normalized is not None:
                rows.append(normalized)
    return {
        'status': 1,
        'source': '2bcbet',
        'report_date': report_date,
        'data': rows,
    }


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--date', type=date.fromisoformat,
                        default=datetime.now(TZ_PLUS8).date())
    parser.add_argument('--language', default='en-US')
    parser.add_argument('--sport', type=int, default=1)
    parser.add_argument('--utc-offset', type=int, choices=range(-12, 15), default=8)
    default_dir = Path(os.environ.get('LOCALAPPDATA', str(Path.home()))) / 'Sabaraja' / 'results'
    parser.add_argument('--output', type=Path, default=None)
    parser.add_argument('--session-file', type=Path, default=CONFIG)
    args = parser.parse_args()
    try:
        data = fetch_enabled_results(args.date)
        output = args.output or default_dir / f'msports-{args.date}.json'
        output.parent.mkdir(parents=True, exist_ok=True)
        temporary = output.with_suffix(output.suffix + '.tmp')
        temporary.write_text(json.dumps(data, ensure_ascii=False, indent=2), encoding='utf-8')
        temporary.replace(output)
        league16 = [row for row in data['data'] if str(row.get('events')) == '10031403']
        print(f'Results tersimpan: {output} ({len(data["data"])} pertandingan; {len(league16)} League 16).')
        return 0
    except (ValueError, OSError) as error:
        print(str(error), file=sys.stderr)
        return 1


if __name__ == '__main__':
    sys.exit(main())
