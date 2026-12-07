/* Relatórios Ads — renderizador do painel (DM Arts). Lê o JSON do relatório e monta a tela. */
(function () {
  'use strict';

  var CFG = window.DMADS || {};
  var root = document.getElementById('dmads-app');

  // ---------- utilidades ----------
  function esc(s) {
    return String(s === undefined || s === null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }
  function fmt(v, dec) {
    return Number(v || 0).toLocaleString('pt-BR', { minimumFractionDigits: dec, maximumFractionDigits: dec });
  }
  function brl(v, dec) { return 'R$ ' + fmt(v, dec === undefined ? 2 : dec); }
  function short(v) { // 1,5 / 2 / 0,33
    var n = Number(v || 0);
    return n.toLocaleString('pt-BR', { maximumFractionDigits: 1 });
  }
  function pct(a, b) { return b ? (a - b) / b * 100 : null; }
  function cpa(t) { return t && t.conversions ? t.cost / t.conversions : null; }
  function ddmm(iso) { var p = String(iso).split('-'); return p.length === 3 ? p[2] + '/' + p[1] : esc(iso); }

  var ICON = {
    money: '<path d="M12 2v20M17 6H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>',
    target: '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1.2"/>',
    tag: '<path d="M3 12V4h8l10 10-8 8z"/><circle cx="7.5" cy="8.5" r="1.3"/>',
    click: '<path d="M9 3v4M3 9h4M5 5l2.5 2.5M12 12l9 3-4 2-2 4z"/>',
    alert: '<path d="M12 3l10 18H2z"/><path d="M12 10v5M12 18v.01"/>',
    up: '<path d="M7 17L17 7M9 7h8v8"/>',
    down: '<path d="M7 7l10 10M17 9v8H9"/>'
  };
  function icon(n) { return '<svg class="dm-i" viewBox="0 0 24 24" aria-hidden="true">' + ICON[n] + '</svg>'; }

  var S_YEL = 'background:var(--primary-subtle);color:var(--primary-text)';
  var S_NAV = 'background:var(--brand-navy);color:var(--brand-yellow)';
  var S_INF = 'background:var(--info-subtle);color:var(--info-text)';
  var S_DAN = 'background:var(--danger-subtle);color:var(--danger-text)';
  var LEVEL_BADGE = { success: 'dm-badge-success', warning: 'dm-badge-warning', danger: 'dm-badge-danger', info: 'dm-badge-info' };
  var PRIO_BADGE = { 'alta': 'dm-badge-danger', 'média': 'dm-badge-warning', 'media': 'dm-badge-warning', 'baixa': 'dm-badge-info' };

  function delta(a, b, goodUp) {
    var label = ' vs. semana anterior';
    if (a === null || b === null || a === undefined || b === undefined) {
      return '<div class="dm-stat-delta">sem base de comparação</div>';
    }
    var p = pct(a, b);
    if (p === null) { return '<div class="dm-stat-delta"><span class="dm-badge dm-badge-light">sem base</span>' + label + '</div>'; }
    var up = p >= 0, good = (up === (goodUp !== false)); // goodUp null = neutro (ex.: custo)
    var cls = (goodUp === null || Math.abs(p) < 5) ? 'dm-badge-light' : (good ? 'dm-badge-success' : 'dm-badge-danger');
    return '<div class="dm-stat-delta"><span class="dm-badge ' + cls + '">' + icon(up ? 'up' : 'down') + ' ' + fmt(Math.abs(p), 1) + '%</span>' + label + '</div>';
  }
  function stat(label, value, ic, style, deltaHtml) {
    return '<div class="dm-card dm-card-body"><div class="dm-stat"><div class="dm-stat-icon" style="' + style + '">' + icon(ic) +
      '</div><div><p class="dm-stat-label">' + esc(label) + '</p><p class="dm-stat-value">' + value + '</p>' + deltaHtml + '</div></div></div>';
  }

  // ---------- gráficos (SVG) ----------
  function costChart(daily, splitDate) {
    if (!daily || !daily.length) { return ''; }
    var W = 640, H = 190, pl = 8, pb = 34, pt = 22, n = daily.length, bw = (W - pl * 2) / n;
    var mx = Math.max.apply(null, daily.map(function (d) { return Number(d.cost) || 0; })) || 1;
    var out = [];
    daily.forEach(function (d, i) {
      var h = (H - pb - pt) * (Number(d.cost) || 0) / mx, x = pl + i * bw + bw * 0.18, y = H - pb - h;
      var cls = (splitDate && d.date >= splitDate) ? 'bar-now' : 'bar-prev';
      out.push('<rect class="' + cls + '" x="' + x.toFixed(1) + '" y="' + y.toFixed(1) + '" width="' + (bw * 0.64).toFixed(1) + '" height="' + Math.max(h, 1.5).toFixed(1) + '" rx="3"><title>' +
        ddmm(d.date) + ': ' + brl(d.cost) + ' · ' + short(d.conversions) + ' conv.</title></rect>');
      if (Number(d.conversions)) {
        out.push('<text class="cv-lbl" x="' + (x + bw * 0.32).toFixed(1) + '" y="' + (y - 6).toFixed(1) + '" text-anchor="middle">' + short(d.conversions) + '</text>');
      }
      out.push('<text class="ax-lbl" x="' + (x + bw * 0.32).toFixed(1) + '" y="' + (H - pb + 16) + '" text-anchor="middle">' + ddmm(d.date) + '</text>');
    });
    out.push('<line class="ax" x1="' + pl + '" x2="' + (W - pl) + '" y1="' + (H - pb) + '" y2="' + (H - pb) + '"/>');
    return '<figure class="chart"><figcaption><span>Custo diário e conversões, últimos ' + n + ' dias</span><span class="legend"><i class="sw sw-prev"></i>Semana anterior <i class="sw sw-now"></i>Últimos 7 dias <b class="cv-key">n</b> conversões</span></figcaption>' +
      '<svg viewBox="0 0 ' + W + ' ' + H + '" role="img" aria-label="Custo diário">' + out.join('') + '</svg></figure>';
  }
  function extraChart(ch) {
    if (!ch || !ch.points || !ch.points.length) { return ''; }
    var W = 640, H = 170, pb = 34, pt = 22, n = ch.points.length, bw = (W - 16) / n;
    var mx = Math.max.apply(null, ch.points.map(function (p) { return Number(p.value) || 0; })) || 1;
    var out = [];
    ch.points.forEach(function (p, i) {
      var h = (H - pb - pt) * (Number(p.value) || 0) / mx, x = 8 + i * bw + bw * 0.18, y = H - pb - h;
      out.push('<rect class="bar-conv" x="' + x.toFixed(1) + '" y="' + y.toFixed(1) + '" width="' + (bw * 0.64).toFixed(1) + '" height="' + Math.max(h, 1.5).toFixed(1) + '" rx="3"><title>' + esc(p.label) + ': ' + short(p.value) + '</title></rect>');
      out.push('<text class="cv-lbl" x="' + (x + bw * 0.32).toFixed(1) + '" y="' + (y - 6).toFixed(1) + '" text-anchor="middle">' + fmt(p.value, 0) + '</text>');
      if (i % 2 === 0) { out.push('<text class="ax-lbl" x="' + (x + bw * 0.32).toFixed(1) + '" y="' + (H - pb + 16) + '" text-anchor="middle">' + esc(p.label) + '</text>'); }
    });
    out.push('<line class="ax" x1="8" x2="' + (W - 8) + '" y1="' + (H - pb) + '" y2="' + (H - pb) + '"/>');
    return '<figure class="chart"><figcaption><span>' + esc(ch.title) + '</span></figcaption><svg viewBox="0 0 ' + W + ' ' + H + '" role="img" aria-label="' + esc(ch.title) + '">' + out.join('') + '</svg></figure>';
  }

  // ---------- blocos ----------
  function campTable(camps) {
    var rows = (camps || []).map(function (c) {
      var a = c.current || {}, b = c.previous || {}, ca = cpa(a);
      var ctr = a.impressions ? a.clicks / a.impressions * 100 : 0;
      var cpaCell = ca !== null ? '<span class="dm-strong">' + brl(ca) + '</span>'
        : (a.cost > 100 ? '<span class="dm-badge dm-badge-danger">× sem conversão</span>' : '<span class="dm-badge dm-badge-light">—</span>');
      return '<tr><td class="dm-strong">' + esc(c.name) + '</td><td class="num">' + brl(a.cost) + '</td><td class="num">' + fmt(a.clicks, 0) +
        '</td><td class="num">' + fmt(ctr, 1) + '%</td><td class="num">' + short(a.conversions) + '</td><td class="num">' + cpaCell +
        '</td><td class="num muted">' + brl(b.cost) + ' · ' + short(b.conversions) + ' conv.</td></tr>';
    }).join('');
    return '<div class="table-wrap"><table class="dm-table"><thead><tr><th>Campanha</th><th class="num">Custo 7d</th><th class="num">Cliques</th><th class="num">CTR</th><th class="num">Conv.</th><th class="num">CPA</th><th class="num">Semana anterior</th></tr></thead><tbody>' + rows + '</tbody></table></div>';
  }
  // Chave igual à dmads_task_key() do PHP: cliente|título, minúsculo e sem espaços repetidos.
  function taskKey(client, title) {
    function n(x) { return String(x || '').toLowerCase().replace(/\s+/g, ' ').trim(); }
    return n(client) + '|' + n(title);
  }
  var KEYS = {};
  (CFG.taskKeys || []).forEach(function (k) { KEYS[k] = true; });
  var REPORT_DATE = (CFG.report && CFG.report.date) || '';

  // ---------- saldos (dados ao vivo da tela Saldos) ----------
  var BAL = {};
  (CFG.balances || []).forEach(function (b) { BAL[String(b.cid)] = b; });
  function balOf(c) { return BAL[String(c.account || '').replace(/\D/g, '')] || null; }
  var BAL_TXT = { success: 'pos', warning: 'warn', danger: 'neg' };
  function days(b) { return b.days_left === null || b.days_left === undefined ? '' : 'dura ~' + fmt(b.days_left, 1) + ' dia' + (b.days_left >= 2 ? 's' : ''); }
  function balanceCell(c) {
    var b = balOf(c);
    if (!b || !b.enabled) { return '<span class="muted">—</span>'; }
    if (b.estimated === null) { return '<span class="dm-badge dm-badge-info">Informe o saldo</span>'; }
    return '<span class="' + (BAL_TXT[b.status.level] || '') + '">' + brl(b.estimated) + '</span>' +
      '<div class="small"><span class="dm-badge ' + (LEVEL_BADGE[b.status.level] || 'dm-badge-light') + '">' + esc(b.status.label) + '</span></div>';
  }
  function rhythmCell(c) {
    var b = balOf(c);
    if (!b || !b.enabled || !b.avg_daily) { return '<span class="muted">—</span>'; }
    return brl(b.avg_daily) + '/dia<div class="small muted">' + esc(days(b)) + '</div>';
  }
  function balanceStat(c) {
    var b = balOf(c);
    if (!b || !b.enabled) { return ''; }
    var when = CFG.today && REPORT_DATE && CFG.today !== REPORT_DATE ? ' (agora)' : '';
    var style = b.status.level === 'danger' ? 'background:var(--danger-subtle);color:var(--danger-text)'
      : (b.status.level === 'warning' ? 'background:var(--warning-subtle);color:var(--warning-text)' : 'background:var(--success-subtle);color:var(--success-text)');
    var line = b.estimated === null ? '<a href="' + esc(CFG.saldosUrl || '#') + '">Informe o saldo na tela Saldos</a>'
      : '<span class="dm-badge ' + (LEVEL_BADGE[b.status.level] || 'dm-badge-light') + '">' + esc(b.status.label) + '</span> ' +
        (b.avg_daily ? brl(b.avg_daily) + '/dia · ' + esc(days(b)) : 'mínimo ' + brl(b.min));
    return '<div class="dm-card dm-card-body"><div class="dm-stat"><div class="dm-stat-icon" style="' + style + '"><svg class="dm-i" viewBox="0 0 24 24" aria-hidden="true"><rect x="2.5" y="5" width="19" height="14" rx="2.5"/><path d="M2.5 10h19M7 15h3"/></svg></div><div>' +
      '<p class="dm-stat-label">Saldo estimado' + when + '</p><p class="dm-stat-value">' + (b.estimated === null ? '—' : brl(b.estimated, 0)) + '</p>' +
      '<div class="dm-stat-delta">' + line + '</div></div></div></div>';
  }

  function suggestions(items, client) {
    return '<ol class="sugg">' + (items || []).map(function (s) {
      var key = String(s.priority || '').toLowerCase();
      var btn = '';
      if (CFG.restUrl) {
        btn = KEYS[taskKey(client, s.title)]
          ? '<span class="kb-added">✓ No Kanban</span>'
          : '<button type="button" class="kb-add" data-client="' + esc(client) + '" data-title="' + esc(s.title) + '" data-body="' + esc(s.body) + '" data-priority="' + esc(s.priority) + '">+ Kanban</button>';
      }
      return '<li><span class="dm-badge ' + (PRIO_BADGE[key] || 'dm-badge-light') + ' prio">Prioridade ' + esc(s.priority) + '</span><div><p class="s-title">' + esc(s.title) + '</p><p class="s-body">' + esc(s.body) + '</p>' + btn + '</div></li>';
    }).join('') + '</ol>';
  }
  function splitDateOf(daily) { // início dos últimos 7 dias
    if (!daily || daily.length < 7) { return null; }
    return daily[daily.length - 7].date;
  }
  function clientSection(c) {
    var a = (c.totals || {}).current || {}, b = (c.totals || {}).previous || {};
    var ca = cpa(a), cb = cpa(b), st = c.status || {};
    var id = 'c' + String(c.account || c.name).replace(/[^a-zA-Z0-9-]/g, '');
    return '<section class="client" id="' + esc(id) + '">' +
      '<div class="client-head"><div><h4>' + esc(c.name) + '</h4><p class="muted">Conta ' + esc(c.account) + '</p></div><span class="dm-badge ' + (LEVEL_BADGE[st.level] || 'dm-badge-light') + ' big">' + esc(st.label) + '</span></div>' +
      '<p class="lead">' + esc(c.lead) + '</p>' +
      '<div class="dm-grid stats">' +
      stat('Custo (7 dias)', brl(a.cost, 0), 'money', S_YEL, delta(a.cost, b.cost, null)) +
      stat('Conversões', fmt(a.conversions, 0), 'target', S_NAV, delta(a.conversions, b.conversions, true)) +
      stat('CPA', ca !== null ? brl(ca) : '—', 'tag', S_INF, delta(ca, cb, false)) +
      stat('Cliques', fmt(a.clicks, 0), 'click', S_INF, delta(a.clicks, b.clicks, true)) +
      balanceStat(c) +
      '</div><div class="two">' +
      '<div class="dm-card"><div class="dm-card-header"><h6 class="dm-card-title">Tendência</h6></div><div class="dm-card-body">' + costChart(c.daily, splitDateOf(c.daily)) + extraChart(c.extra_chart) + '</div></div>' +
      '<div class="dm-card"><div class="dm-card-header"><h6 class="dm-card-title">Sugestões</h6></div><div class="dm-card-body">' + suggestions(c.suggestions, c.name) + '</div></div>' +
      '</div><div class="dm-card"><div class="dm-card-header"><h6 class="dm-card-title">Campanhas nos últimos 7 dias</h6></div><div class="dm-card-body tight">' + campTable(c.campaigns) + '</div></div>' +
      '</section>';
  }

  function render(r) {
    var clients = r.clients || [];
    var A = { cost: 0, clicks: 0, conversions: 0, impressions: 0 }, B = { cost: 0, clicks: 0, conversions: 0, impressions: 0 };
    clients.forEach(function (c) {
      ['cost', 'clicks', 'conversions', 'impressions'].forEach(function (k) {
        A[k] += Number(((c.totals || {}).current || {})[k]) || 0;
        B[k] += Number(((c.totals || {}).previous || {})[k]) || 0;
      });
    });
    var alertCount = clients.filter(function (c) { return c.status && c.status.level && c.status.level !== 'success'; });
    var alerts = (r.alerts || []).map(function (al) {
      return '<div class="dm-alert dm-alert-' + (LEVEL_BADGE[al.level] ? al.level : 'info') + '">' + icon('alert') + '<div><strong>' + esc(al.title) + '</strong> ' + esc(al.body) + '</div></div>';
    }).join('');
    var prios = (r.priorities || []).map(function (p) { return '<li><div><b>' + esc(p.title) + '</b> ' + esc(p.body) + '</div></li>'; }).join('');
    var overview = clients.map(function (c) {
      var a = c.totals.current, b = c.totals.previous, ca = cpa(a), cb = cpa(b), st = c.status || {};
      function arrow(p) {
        if (p === null) { return '—'; }
        var cls = Math.abs(p) < 5 ? 'neu' : (p >= 0 ? 'pos' : 'neg');
        return '<span class="' + cls + '">' + (p >= 0 ? '▲' : '▼') + ' ' + fmt(Math.abs(p), 0) + '%</span>';
      }
      var id = 'c' + String(c.account || c.name).replace(/[^a-zA-Z0-9-]/g, '');
      return '<tr><td class="dm-strong"><a href="#' + esc(id) + '">' + esc(c.name) + '</a><div class="muted small">' + esc(c.account) + '</div></td>' +
        '<td class="num">' + brl(a.cost) + '<div class="small">' + arrow(pct(a.cost, b.cost)) + '</div></td>' +
        '<td class="num">' + fmt(a.conversions, 0) + '<div class="small">' + arrow(pct(a.conversions, b.conversions)) + '</div></td>' +
        '<td class="num">' + (ca !== null ? brl(ca) : '—') + '<div class="small muted">antes ' + (cb !== null ? brl(cb) : '—') + '</div></td>' +
        '<td class="num">' + balanceCell(c) + '</td>' +
        '<td class="num">' + rhythmCell(c) + '</td>' +
        '<td><span class="dm-badge ' + (LEVEL_BADGE[st.level] || 'dm-badge-light') + '">' + esc(st.label) + '</span></td></tr>';
    }).join('');

    var html = '' +
      '<div class="hero"><span class="eyebrow">Carteira · ' + clients.length + ' contas</span><h1>Resumo da semana</h1><p>' + esc(r.summary) + '</p></div>' +
      '<div class="dm-grid stats">' +
      stat('Investimento total (7 dias)', brl(A.cost, 0), 'money', S_YEL, delta(A.cost, B.cost, null)) +
      stat('Conversões', fmt(A.conversions, 0), 'target', S_NAV, delta(A.conversions, B.conversions, true)) +
      stat('CPA médio', cpa(A) !== null ? brl(cpa(A)) : '—', 'tag', S_INF, delta(cpa(A), cpa(B), false)) +
      stat('Contas com alerta', alertCount.length + ' de ' + clients.length, 'alert', S_DAN, '<div class="dm-stat-delta">' + esc(alertCount.map(function (c) { return c.name.replace(/^(Aquecedores|Assistência) /, ''); }).join(', ')) + '</div>') +
      '</div>' +
      (alerts ? '<div class="alerts">' + alerts + '</div>' : '') +
      (prios ? '<div class="dm-card"><div class="dm-card-header"><h6 class="dm-card-title">Prioridades da semana</h6></div><div class="dm-card-body"><ol class="priorities">' + prios + '</ol></div></div>' : '') +
      '<div class="section-title"><h5>Visão por cliente</h5><span class="muted small">Clique no nome para ver os detalhes</span></div>' +
      '<div class="dm-card"><div class="dm-card-body tight"><div class="table-wrap"><table class="dm-table"><thead><tr><th>Cliente</th><th class="num">Custo 7d</th><th class="num">Conversões</th><th class="num">CPA</th><th class="num">Saldo</th><th class="num">Ritmo</th><th>Situação</th></tr></thead><tbody>' + overview + '</tbody></table></div></div></div>' +
      clients.map(clientSection).join('') +
      '<footer><span>' + esc(r.source || '') + '</span><span>DM Arts · relatório de ' + esc(ddmm(r.date)) + '/' + esc(String(r.date).slice(0, 4)) + '</span></footer>';
    if (root) { root.innerHTML = html; }
  }

  // ---------- tema claro/escuro ----------
  var shell = document.querySelector('.dmads-root');
  var tt = document.getElementById('dmads-theme');
  function setTheme(t) {
    if (!shell) { return; }
    shell.setAttribute('data-theme', t);
    if (tt) { tt.textContent = t === 'dark' ? 'Tema claro' : 'Tema escuro'; }
    try { window.localStorage.setItem('dmads-theme', t); } catch (e) { /* sem armazenamento */ }
  }
  var saved = null;
  try { saved = window.localStorage.getItem('dmads-theme'); } catch (e) { saved = null; }
  setTheme(saved || 'light');
  if (tt) { tt.addEventListener('click', function () { setTheme(shell.getAttribute('data-theme') === 'dark' ? 'light' : 'dark'); }); }

  // ---------- API do painel ----------
  function api(method, path, body) {
    return fetch(CFG.restUrl + path, {
      method: method,
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': CFG.nonce },
      body: body ? JSON.stringify(body) : undefined
    }).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (j) {
        if (!r.ok) { throw new Error((j && j.message) || ('Erro ' + r.status)); }
        return j;
      });
    });
  }
  window.DMADS_UTIL = { esc: esc, api: api, taskKey: taskKey, fmt: fmt, ddmm: ddmm };

  // Botão "+ Kanban" nas sugestões
  document.addEventListener('click', function (ev) {
    var b = ev.target.closest ? ev.target.closest('.kb-add') : null;
    if (!b) { return; }
    b.disabled = true; b.textContent = 'Enviando…';
    var prio = String(b.getAttribute('data-priority') || '').toLowerCase();
    if (prio === 'media') { prio = 'média'; }
    api('POST', 'tasks', {
      client: b.getAttribute('data-client'), title: b.getAttribute('data-title'),
      description: b.getAttribute('data-body'), priority: prio,
      source_date: REPORT_DATE, origin: 'relatorio', status: 'todo'
    }).then(function () {
      var s = document.createElement('span'); s.className = 'kb-added'; s.textContent = '✓ No Kanban';
      b.parentNode.replaceChild(s, b);
    }).catch(function (e) {
      b.disabled = false; b.textContent = '+ Kanban'; b.title = e.message;
      b.classList.add('kb-err');
    });
  });

  // Menu do celular
  var toggle = document.querySelector('.nav-toggle');
  var nav = document.getElementById('dmads-nav');
  if (toggle && nav) {
    toggle.addEventListener('click', function () {
      var open = nav.classList.toggle('open');
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
  }

  if (CFG.report) { render(CFG.report); }
}());
