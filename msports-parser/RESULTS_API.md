# API Results langsung (2bcbet)

Endpoint JSON yang dipakai oleh halaman `https://www.2bcbet.com/2bc/Purpose/Result.aspx`:

`POST https://www.2bcbet.com/Handle/Result.ashx`

Form payload (`application/x-www-form-urlencoded`):

```text
Method=GetSportResult&ReportDate=dd/MM/yyyy&ReportDateTo=&SportID=1&LeagueID={LeagueID}&OrMode=0
```

Tidak membutuhkan login, cookie sesi, atau impor cURL.

## Pemetaan Liga

| Kunci | `LeagueID` 2bcbet | ID kanonik (`events`) | Nama liga di `matches.csv` |
|---|---|---|---|
| `15` | `50626` | `10026214` | `SABA CLUB FRIENDLY Virtual PES 21 - 15 Mins Play` |
| `16` | `111605` | `10031403` | `SABA INTERNATIONAL FRIENDLY Virtual FC 24 - 16 Mins Play` |
| `20` | `50627` | `10026211` | `SABA INTERNATIONAL FRIENDLY Virtual PES 21 - 20 Mins Play` |
| `vietnam15` | `116012` | `10031619` | `SABA VIETNAM V LEAGUE 1 Virtual PES 24 - 15 Mins Play` |
| `f24-club` | `118080` | `10031501` | `E-FOOTBALL F24 ELITE CLUB FRIENDLY - 16 Mins Play` |
| `f24-international` | `118077` | `10031502` | `E-FOOTBALL F24 INTERNATIONAL FRIENDLY - 16 Mins Play` |
| `f26-club` | `138202` | `10034432` | `E-FOOTBALL F26 ELITE CLUB FRIENDLY - 16 Mins Play` |
| `f26-international` | `138646` | `10034496` | `E-FOOTBALL F26 INTERNATIONAL FRIENDLY - 16 Mins Play` |

## Pemakaian

- Dari halaman Pattern (`pattern-results-data.php` & `pattern-all-results.php`), PHP mengambil data langsung melalui `results-2bcbet-lib.php` (cURL paralel) lalu menyimpan cache ke `%LOCALAPPDATA%/Sabaraja/results/msports-YYYY-MM-DD.json` dan menyinkronkannya ke `matches.csv` melalui `save_matches_csv.php`.
- Dari CLI Python:

```powershell
python msports-parser/results_api.py --date 2026-12-06
```

## Catatan Normalisasi

- `ReportDate` memakai sesi siang-ke-siang UTC+8 (`dd/MM/yyyy`).
- Slot batas `12:01:00` dinormalisasi ke `12:00:00` dan `23:59:00` ke `00:00:00` hari berikutnya agar konsisten dengan entri historis di `matches.csv`.
- Hanya pertandingan dengan `HalfState == 1` dan `FullState == 1` serta format skor numerik `H:A` yang dianggap selesai (`st_hs: "Y"`, `st_fs: "Y"`). Status `2/3/4` (seperti `Refund` atau `Abandoned`) ditandai `st_postponed: "Y"` dan tidak disimpan ke `matches.csv`.
