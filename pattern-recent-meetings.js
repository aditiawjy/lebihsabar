(() => {
  'use strict';
  const formatter = new Intl.DateTimeFormat('id-ID', {timeZone:'Asia/Singapore',day:'2-digit',month:'2-digit',hour:'2-digit',minute:'2-digit',hourCycle:'h23'});
  const stripVirtual = value => String(value || '').replace(/\s*(?:\(V\)|\[V\])/gi, '').replace(/\s+/g, ' ').trim();
  const cleanTeam = value => stripVirtual(value).toLowerCase();
  const number = value => Number(value).toLocaleString('id-ID', {maximumFractionDigits:2});
  const meetingText = (meeting, home) => {
    const parsed = new Date(meeting.time);
    const when = Number.isNaN(parsed.getTime()) ? 'Tanggal tidak tersedia' : formatter.format(parsed);
    const reverse = home && cleanTeam(home) !== cleanTeam(meeting.home);
    const ft = reverse && /^\d+–\d+$/.test(meeting.ft || '') ? meeting.ft.split('–').reverse().join('–') : meeting.ft || '—';
    return `${when} FT ${ft}`;
  };
  const parseHtScore = value => {
    const m = String(value || '').match(/^\s*(\d+)\s*[-–—:]\s*(\d+)\s*$/);
    return m ? [m[1], m[2]] : null;
  };
  const h2hUrl = (home, away, league = '', ht = '') => {
    const params = new URLSearchParams({page: 'h2h', home: stripVirtual(home), away: stripVirtual(away)});
    const cleanLeague = String(league || '').trim();
    if (cleanLeague) params.set('league', cleanLeague);
    const htScore = parseHtScore(ht);
    if (htScore) {
      params.set('ht_home', htScore[0]);
      params.set('ht_away', htScore[1]);
    }
    return 'index.php?' + params.toString();
  };
  window.SabarajaRecentMeetings = {
    h2hUrl,
    createMatchLink(home, away, league = '', ht = '') {
      const link = document.createElement('a');
      link.className = 'result-match-link';
      link.href = h2hUrl(home, away, league, ht);
      link.target = '_blank';
      link.rel = 'noopener noreferrer';
      link.textContent = stripVirtual(home) + ' vs ' + stripVirtual(away);
      link.title = 'Lihat riwayat Head to Head di tab baru';
      return link;
    },
    append(target, profile, meetings = [], home = null, linkUrl = null) {
      if (!profile?.n) return;
      const box = document.createElement(linkUrl ? 'a' : 'div');
      box.className = 'result-recent-meetings result-h2h-profile' + (linkUrl ? ' result-h2h-link' : '');
      if (linkUrl) {
        box.href = linkUrl;
        box.target = '_blank';
        box.rel = 'noopener noreferrer';
      }
      box.textContent = `H2H ${profile.n} laga · rata-rata ${number(profile.avg)} gol · U1.5 ${number(profile.under15)}% · 0–0 ${number(profile.zero)}%`;
      const recent = meetings.slice(0, 2).map(meeting => meetingText(meeting, home));
      box.title = 'Profil pertemuan sebelumnya di liga yang sama (UTC+8). Klik untuk membuka halaman Head to Head di tab baru.' +
        (recent.length ? ' Terakhir: ' + recent.join('; ') + '.' : '');
      target.append(box);
    }
  };
})();
