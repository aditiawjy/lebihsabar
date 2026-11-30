(() => {
  'use strict';
  const markets = globalThis.SabarajaTeamMarkets;
  function aggregate(snapshots, metric = 'zero') {
    const market = markets[metric];
    const teams = new Map();
    let finished = 0, draws = 0;
    for (const snapshot of snapshots) {
      const seen = new Set();
      for (const match of snapshot.matches || []) {
        if (match.status !== 'Selesai' || !/^\d+[–-]\d+$/.test(match.ft || '')) continue;
        const selectedScore = market.period === 'HT' ? match.ht : match.ft;
        if (!/^\d+[–-]\d+$/.test(selectedScore || '')) continue;
        if (market.period === 'HT' && selectedScore.split(/[–-]/).some((score,index)=>Number(score)>Number(match.ft.split(/[–-]/)[index]))) continue;
        const key = JSON.stringify([match.time, match.home, match.away]);
        if (seen.has(key)) continue;
        seen.add(key);
        finished++;
        const goals = selectedScore.split(/[–-]/).map(Number);
        const total = goals[0] + goals[1];
        const zero = market.comparison === 'over' ? total >= market.goals : total <= market.goals;
        if (zero) draws++;
        for (const [name, opponent, side] of [[match.home, match.away, 'Kandang'], [match.away, match.home, 'Tandang']]) {
          const teamKey = JSON.stringify([snapshot.league, name]);
          if (!teams.has(teamKey)) teams.set(teamKey, {name, league: snapshot.league, label: snapshot.displayName, played: 0, zero: 0, matches: []});
          const team = teams.get(teamKey);
          team.played++;
          if (zero) { team.zero++; team.matches.push({time: match.time, opponent, side, ft: match.ft, score: selectedScore}); }
        }
      }
    }
    const rows = [...teams.values()].filter(team => team.zero > 0).sort((a, b) => b.zero - a.zero || a.name.localeCompare(b.name) || a.league.localeCompare(b.league));
    rows.forEach((row, i) => { row.rank = i && row.zero === rows[i - 1].zero ? rows[i - 1].rank : i + 1; });
    return {rows, finished, draws};
  }
  if (typeof document === 'undefined') { globalThis.aggregateTeamZero = aggregate; return; }
  const root = document.getElementById('team-zero');
  if (!root) return;
  const el = id => document.getElementById('zero-' + id);
  const leagues = ['15', '16', '20', 'vietnam15', 'f24-club', 'f24-international', 'f26-club', 'f26-international'];
  let snapshots = [], history = new Map(), controller, loadedDate = null, loadedMetric = null, progressSort = 'desc';
  const escape = value => String(value ?? '').replace(/[&<>"']/g, ch => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[ch]));
  const formatTime = value => new Intl.DateTimeFormat('id-ID', {hour:'2-digit', minute:'2-digit', hour12:false, timeZone:'Asia/Singapore'}).format(new Date(value));
  const formatDate = value => String(value || '').split('-').reverse().join('/');
  const teamKey = (league, name) => JSON.stringify([String(league), String(name || '').replace(/\s*(?:\(V\)|\[V\])/gi, '').replace(/\s+/g, ' ').trim().toLowerCase()]);
  function formatDateList(dates) {
    const formatted = (dates || []).map(d => escape(formatDate(d)));
    if (!formatted.length) return '';
    if (formatted.length === 1) return `<span class="zero-record-dates">${formatted[0]}</span>`;
    return `<details class="zero-record-dates"><summary>${formatted[formatted.length - 1]} (+${formatted.length - 1} tgl)</summary><ul>${formatted.map(d => `<li>${d}</li>`).join('')}</ul></details>`;
  }
  function recordProgressValue(row) {
    const record = history.get(teamKey(row.league, row.name));
    if (!record && !loadedDate) return null;
    const maxCount = Math.max(row.zero, record?.max || 0);
    return maxCount > 0 ? (row.zero / maxCount) * 100 : null;
  }
  function progressCell(row) {
    const pct = recordProgressValue(row);
    if (pct === null) return '<td>—</td>';
    const text = pct.toLocaleString('id-ID', {maximumFractionDigits: 1}) + '%';
    return `<td><span class="zero-pct-badge${pct >= 80 ? ' is-high' : ''}">${text}</span></td>`;
  }
  function recordCell(row) {
    const record = history.get(teamKey(row.league, row.name));
    if (!record && !loadedDate) return '<td>—</td>';
    const maxCount = Math.max(row.zero, record?.max || 0);
    const maxDates = row.zero > (record?.max || 0) ? (loadedDate ? [loadedDate] : []) : (record?.dates || (loadedDate ? [loadedDate] : []));
    return `<td><div class="zero-record-top"><span class="zero-record-badge">${maxCount} kali</span>${formatDateList(maxDates)}</div></td>`;
  }
  function render() {
    const selected = el('league').value;
    const metric = el('metric').value, market = markets[metric], label = market.label;
    el('title').textContent = `Tim dengan ${label} terbanyak`;
    el('description').textContent = `${market.period === 'HT' ? 'Skor babak pertama' : 'Skor akhir'}: total gol ${market.comparison === 'over' ? 'minimal' : 'maksimal'} ${market.goals}. Hanya pertandingan selesai dengan skor ${market.period} valid yang dihitung.`;
    el('daily-header').textContent = `${label} tanggal dipilih`;
    el('record-header').textContent = `Tertinggi ${label} / hari`;
    el('matches-header').textContent = `Pertandingan ${label}`;
    el('explanation').textContent = `Satu hari dihitung pukul 00:00–23:59 UTC+8 untuk semua liga, termasuk League 16 dan V-Soccer. Setiap hasil ${label} menambah 1 hitungan untuk masing-masing tim. Tim yang sama di liga berbeda dihitung terpisah. Data harian V-Soccer dan rekor tertinggi per hari berasal dari matches.csv serta arsip API tersimpan; sinkronkan hasil terbaru di Pola Pertandingan.`;
    const stats = aggregate(snapshots.filter(snapshot => selected === 'all' || snapshot.league === selected || (selected === 'vsoccer' && snapshot.league.startsWith('vsoccer:'))), metric);
    const search = el('search').value.trim().toLocaleLowerCase();
    const rows = stats.rows.filter(row => row.name.toLocaleLowerCase().includes(search));
    rows.sort((a, b) => {
      const aVal = recordProgressValue(a), bVal = recordProgressValue(b);
      if (aVal === null || bVal === null) return aVal === bVal ? (a.rank - b.rank) : (aVal === null ? 1 : -1);
      if (aVal !== bVal) return progressSort === 'desc' ? bVal - aVal : aVal - bVal;
      return (b.zero - a.zero) || a.rank - b.rank || a.name.localeCompare(b.name);
    });
    el('summary').innerHTML = `<article><span>Pertandingan ${label}</span><strong>${stats.draws}</strong><p>Dari ${stats.finished} pertandingan selesai</p></article><article><span>Tim dengan ${label}</span><strong>${stats.rows.length}</strong><p>Tim dihitung terpisah per liga</p></article><article><span>Jumlah terbanyak per tim</span><strong>${stats.rows[0]?.zero || 0} kali</strong><p>${stats.rows.length ? stats.rows.filter(row => row.rank === 1).length + ' tim di peringkat pertama' : `Belum ada hasil ${label}`}</p></article>`;
    el('count').textContent = `${rows.length} tim ditampilkan`;
    el('rows').innerHTML = rows.length ? rows.map(row => `<tr><td>#${row.rank}</td><td><span class="zero-team">${escape(row.name)}</span><span class="zero-league-label">${escape(row.label)}</span></td><td><span class="zero-badge">${row.zero} kali</span></td>${recordCell(row)}${progressCell(row)}<td><details><summary>Lihat ${row.zero} pertandingan</summary><ul>${row.matches.slice().sort((a,b)=>a.time.localeCompare(b.time)).map(match=>`<li>${escape(formatTime(match.time))} · vs ${escape(match.opponent)}<br>${escape(match.side)} · ${market.period} ${escape(match.score)}</li>`).join('')}</ul></details></td></tr>`).join('') : `<tr><td colspan="6" class="zero-empty">${search ? 'Tidak ada tim yang cocok dengan pencarian.' : stats.finished ? `Belum ada hasil ${label} pada tanggal dan liga ini.` : 'Belum ada pertandingan selesai yang tersimpan untuk tanggal dan liga ini. Gunakan Perbarui dari API untuk mengambil data.'}</td></tr>`;
  }
  async function request(date, league, signal, refresh = false) {
    const response = await fetch(`pattern-results-data.php?date=${encodeURIComponent(date)}&league=${league}&period=day`, {method:refresh ? 'POST':'GET', signal, cache:'no-store'});
    const text = await response.text();
    let data;
    try { data = JSON.parse(text); } catch { throw new Error('Server tidak mengembalikan data JSON. Coba muat ulang halaman.'); }
    if (!response.ok || data.error) throw new Error(data.error || 'Data Results tidak dapat dimuat.');
    return data;
  }
  async function load(refresh = false) {
    if (!el('date').checkValidity()) { el('date').reportValidity(); return; }
    controller?.abort(); controller = new AbortController();
    const signal = controller.signal, date = el('date').value, metric = el('metric').value;
    el('refresh').disabled = true; el('status').textContent = refresh ? 'Memperbarui API…' : 'Memuat data…';
    el('error').hidden = true;
    if (loadedDate !== date || loadedMetric !== metric) { snapshots = []; history = new Map(); loadedDate = null; el('summary').innerHTML = ''; el('count').textContent = ''; el('rows').innerHTML = '<tr><td colspan="6" class="zero-empty">Memuat data…</td></tr>'; }
    let refreshError = null;
    try {
      if (refresh) { try { await request(date, '16', signal, true); } catch (error) { if (signal.aborted) throw error; refreshError = error; } }
      const [results, vsoccerResponse, historyResponse] = await Promise.all([
        Promise.all(leagues.map(league => request(date, league, signal))),
        fetch('team-vsoccer-day.php?date=' + encodeURIComponent(date), {signal, cache:'no-store'}).then(async response => {
          if (!response.ok) throw new Error('Data harian V-Soccer belum berhasil dimuat.');
          const data = await response.json();
          if (!Array.isArray(data.snapshots) || !Array.isArray(data.leagues)) throw new Error('Data V-Soccer tidak valid.');
          return data;
        }),
        fetch(`team-zero-history.php?metric=${encodeURIComponent(metric)}&date=${encodeURIComponent(date)}`, {signal, cache:'no-store'}).then(async response => {
          if (!response.ok) return null;
          const data = await response.json();
          return Array.isArray(data.records) ? data : null;
        }).catch(() => null)
      ]);
      if (signal.aborted) return;
      history = new Map((historyResponse?.records || []).map(item => [teamKey(item.league, item.name), item]));
      const chosenLeague = el('league').value;
      el('vsoccer-leagues').replaceChildren(...vsoccerResponse.leagues.map(item => new Option(item.name,item.id)));
      if ([...el('league').options].some(option => option.value === chosenLeague)) el('league').value = chosenLeague;
      results.push(...vsoccerResponse.snapshots);
      snapshots = results; loadedDate = date; loadedMetric = metric; render();
      const available = results.map(data => data.updatedAt).filter(Boolean).sort();
      el('status').textContent = refreshError ? 'Data tersimpan' : available.length ? `Data ${formatTime(available[0])} UTC+8` : 'Belum ada data';
      if (refreshError) throw refreshError;
    } catch (error) {
      if (signal.aborted) return;
      el('error').textContent = error.message; el('error').hidden = false;
      el('status').textContent = snapshots.length ? 'Data tersimpan · API gagal' : 'Gagal memuat';
      if (!snapshots.length) { el('rows').innerHTML = '<tr><td colspan="6" class="zero-empty">Data belum berhasil dimuat. Coba Perbarui dari API.</td></tr>'; }
    } finally { if (!signal.aborted) el('refresh').disabled = false; }
  }
  el('sort-progress').addEventListener('click', () => {
    progressSort = progressSort === 'desc' ? 'asc' : 'desc';
    el('progress-header').setAttribute('aria-sort', progressSort === 'desc' ? 'descending' : 'ascending');
    el('sort-arrow').textContent = progressSort === 'desc' ? '↓' : '↑';
    el('sort-progress').setAttribute('aria-label', progressSort === 'desc' ? 'Urutkan persentase dari terendah ke tertinggi' : 'Urutkan persentase dari tertinggi ke terendah');
    render();
  });
  el('filters').addEventListener('submit', event => event.preventDefault());
  el('date').addEventListener('change', () => load());
  el('metric').addEventListener('change', () => { render(); load(); });
  el('league').addEventListener('change', render);
  el('search').addEventListener('input', render);
  el('refresh').addEventListener('click', () => load(true));
  load();
})();
