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
  function costChart(daily, splitDate, marks) {
    marks = marks || {};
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
      var mk = marks[String(d.date).slice(0, 10)];
      if (mk && mk.length) {
        var cx = (x + bw * 0.32).toFixed(1);
        out.push('<g class="mk"><line x1="' + cx + '" x2="' + cx + '" y1="12" y2="' + (H - pb) + '"/><circle cx="' + cx + '" cy="8" r="6"/>' +
          '<text x="' + cx + '" y="11" text-anchor="middle">' + (mk.length > 9 ? '+' : mk.length) + '</text><title>' + esc(ddmm(d.date) + ': ' + mk.join(' · ')) + '</title></g>');
      }
    });
    out.push('<line class="ax" x1="' + pl + '" x2="' + (W - pl) + '" y1="' + (H - pb) + '" y2="' + (H - pb) + '"/>');
    var hasMk = Object.keys(marks).length > 0;
    return '<figure class="chart"><figcaption><span>Custo diário e conversões, últimos ' + n + ' dias</span><span class="legend"><i class="sw sw-prev"></i>Semana anterior <i class="sw sw-now"></i>Últimos 7 dias <b class="cv-key">n</b> conversões' + (hasMk ? ' <b class="mk-key">1</b> intervenções' : '') + '</span></figcaption>' +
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
  var REPORT_DATE = (CFG.report && CFG.report.date) || CFG.reportDate || '';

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
      '<p class="dm-stat-label">' + (b.source === 'google' ? 'Saldo no Google' : 'Saldo estimado') + when + '</p><p class="dm-stat-value">' + (b.estimated === null ? '—' : brl(b.estimated, 0)) + '</p>' +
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
      var apst = s.apply && s.apply.code ? (CFG.applied || {})[String(s.apply.code).toUpperCase()] : null;
      var ap = s.apply && s.apply.code ? '<div class="ap-box' + (apst ? ' ap-' + esc(apst.status) : '') + '"><span class="ap-tag">' +
        (apst ? (apst.status === 'aplicada' ? '✓ Aplicada em ' + esc(String(apst.at).slice(8, 10) + '/' + String(apst.at).slice(5, 7)) : (apst.status === 'descartada' ? 'Descartada' : '✗ Falhou')) : '⚡ Pronta para aplicar') +
        '</span> <code class="ap-code">' + esc(s.apply.code) + '</code>' +
        (s.apply.summary ? '<p class="ap-sum">' + esc(s.apply.summary) + '</p>' : '') +
        (apst ? (apst.result ? '<p class="ap-how">' + esc(apst.result) + '</p>' : '') : '<p class="ap-how">Para aplicar, diga no chat do Claude: <b>"aplica a ' + esc(s.apply.code) + '"</b></p>') + '</div>' : '';
      return '<li><span class="dm-badge ' + (PRIO_BADGE[key] || 'dm-badge-light') + ' prio">Prioridade ' + esc(s.priority) + '</span><div><p class="s-title">' + esc(s.title) + '</p><p class="s-body">' + esc(s.body) + '</p>' + ap + claudeBtnFor(s, client) + btn + '</div></li>';
    }).join('') + '</ol>';
  }
  function splitDateOf(daily) { // início dos últimos 7 dias
    if (!daily || daily.length < 7) { return null; }
    return daily[daily.length - 7].date;
  }

  // ---------- histórico, retratos e alertas tratados ----------
  var EVENTS = (CFG.events || []);
  var ACKS = CFG.acks || {};
  var SNAPS = CFG.snapshots || {};
  var TYPES = CFG.eventTypes || {};
  var SOURCES = CFG.eventSources || {};
  function cidOf(c) { return String(c.account || '').replace(/\D/g, ''); }
  // Pausa por conta (tela Pausas): conta pausada não conta como alerta.
  var PAUSES = CFG.pauses || {};
  function pauseOf(c) { var p = PAUSES[cidOf(c)]; return p && p.status === 'pausada' ? p : null; }
  function pausedByName(name) {
    var n = String(name || '').replace(/^(Aquecedores|Assistência) /, '').toLowerCase();
    if (!n || !CFG.report) { return null; }
    var hit = (CFG.report.clients || []).filter(function (c) { return c.name.toLowerCase() === String(name).toLowerCase() || c.name.replace(/^(Aquecedores|Assistência) /, '').toLowerCase() === n; })[0];
    return hit ? pauseOf(hit) : null;
  }
  function pauseBadge(p) { return '<span class="dm-badge dm-badge-light" title="Conta pausada pela tela Pausas">⏸ ' + esc(p.label) + '</span>'; }
  function eventsFor(c) {
    var cid = cidOf(c);
    return EVENTS.filter(function (e) { return e.source !== 'alerta' && ((cid && e.cid === cid) || e.client === c.name); });
  }
  function marksFor(c) {
    var m = {};
    eventsFor(c).forEach(function (e) {
      var d = String(e.at || '').slice(0, 10);
      (m[d] = m[d] || []).push(e.title);
    });
    return m;
  }
  function atShort(at) { var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(at || ''); return m ? m[3] + '/' + m[2] : ''; }
  function interventionsCard(c) {
    var list = eventsFor(c).slice(0, 6);
    var url = (CFG.histUrl || '#') + (String(CFG.histUrl || '').indexOf('?') >= 0 ? '&' : '?') + 'cliente=' + encodeURIComponent(c.name);
    var body = list.length ? '<ul class="iv-list">' + list.map(function (e) {
      return '<li><span class="iv-date">' + esc(atShort(e.at)) + '</span><div><span class="iv-type">' + esc(TYPES[e.type] || e.type) + (e.important ? ' ★' : '') + '</span>' +
        '<p class="iv-title">' + esc(e.title) + '</p>' + (e.effect ? '<p class="iv-effect">' + esc(e.effect) + '</p>' : '') +
        '<p class="iv-src">' + esc(SOURCES[e.source] || e.source) + '</p></div></li>';
    }).join('') + '</ul>' : '<p class="muted small">Nenhuma intervenção registrada nos últimos 60 dias.</p>';
    return '<div class="dm-card"><div class="dm-card-header"><h6 class="dm-card-title">Últimas intervenções</h6>' +
      '<button type="button" class="dm-btn dm-btn-light dm-btn-sm" data-register="1" data-client="' + esc(c.name) + '">+ Registrar</button></div>' +
      '<div class="dm-card-body">' + body + '<p class="small"><a href="' + esc(url) + '">Ver histórico completo da conta →</a></p></div></div>';
  }

  var DOW = ['Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb', 'Dom'];
  var DOW_KEY = { seg: 0, mon: 0, ter: 1, tue: 1, qua: 2, wed: 2, qui: 3, thu: 3, sex: 4, fri: 4, sab: 5, 'sáb': 5, sat: 5, dom: 6, sun: 6 };
  function scheduleGrid(campaigns) {
    var on = [], any = false, unrestricted = false;
    for (var d = 0; d < 7; d++) { on.push([]); for (var h = 0; h < 24; h++) { on[d].push(false); } }
    (campaigns || []).forEach(function (c) {
      if (String(c.status).toUpperCase() !== 'ENABLED') { return; }
      if (!c.schedule || !c.schedule.length) { unrestricted = true; return; }
      c.schedule.forEach(function (str) {
        var m = /^\s*([a-zA-ZáÁ]{3})\w*\s+(\d{1,2}):(\d{2})\s*[-–]\s*(\d{1,2}):(\d{2})/.exec(str);
        if (!m) { return; }
        var dd = DOW_KEY[m[1].toLowerCase()];
        if (dd === undefined) { return; }
        var start = Number(m[2]) + Number(m[3]) / 60, end = Number(m[4]) + Number(m[5]) / 60;
        if (end === 0) { end = 24; }
        for (var hh = 0; hh < 24; hh++) { if (hh + 1 > start && hh < end) { on[dd][hh] = true; any = true; } }
      });
    });
    if (unrestricted) { for (var a = 0; a < 7; a++) { for (var b = 0; b < 24; b++) { on[a][b] = true; } } }
    return { on: on, restricted: any && !unrestricted, unknown: !any && !unrestricted };
  }
  function heatmap(snap) {
    var g = scheduleGrid(snap.campaigns);
    var perf = {}, mx = 0;
    (snap.dow_hour || []).forEach(function (r) { var k = r[0] + '-' + r[1]; perf[k] = r; if (r[4] > mx) { mx = r[4]; } });
    var head = '<tr><th></th>' + Array.apply(null, Array(24)).map(function (_, h) { return '<th>' + (h % 3 === 0 ? h : '') + '</th>'; }).join('') + '</tr>';
    var rows = DOW.map(function (lbl, d) {
      return '<tr><th>' + lbl + '</th>' + Array.apply(null, Array(24)).map(function (_, h) {
        var r = perf[d + '-' + h], conv = r ? r[4] : 0, a = mx ? conv / mx : 0;
        var tip = lbl + ' ' + h + 'h: ' + (r ? short(r[4]) + ' conv., ' + brl(r[3]) + ', ' + fmt(r[2], 0) + ' cliques' : 'sem dados') + (g.on[d][h] ? '' : ' · fora da programação');
        return '<td class="' + (g.on[d][h] ? 'on' : 'off') + '" style="--a:' + a.toFixed(2) + '" title="' + esc(tip) + '"></td>';
      }).join('') + '</tr>';
    }).join('');
    var note = g.unknown ? 'Programação não informada.' : (g.restricted ? 'Células com contorno = horário em que alguma campanha ativa veicula.' : 'Pelo menos uma campanha ativa veicula o dia todo.');
    return '<div class="hm-wrap"><table class="hm"><thead>' + head + '</thead><tbody>' + rows + '</tbody></table></div>' +
      '<p class="small muted">Cor = conversões dos últimos 30 dias por dia da semana e hora. ' + esc(note) + '</p>';
  }
  var ST_PT = { ELIGIBLE: 'Qualificada', LIMITED: 'Limitada', LEARNING: 'Em aprendizado', PAUSED: 'Pausada', NOT_ELIGIBLE: 'Não qualificada', ENDED: 'Encerrada', PENDING: 'Pendente', MISCONFIGURED: 'Configuração incorreta', REMOVED: 'Removida', ENABLED: 'Ativa' };
  var RS_PT = { BUDGET_CONSTRAINED: 'limitada pelo orçamento', CAMPAIGN_PAUSED: 'campanha pausada', CAMPAIGN_ENDED: 'campanha encerrada', HAS_ADS_LIMITED_BY_POLICY: 'anúncios limitados pela política', HAS_ADS_DISAPPROVED: 'anúncios reprovados', MOST_ADS_UNDER_REVIEW: 'anúncios em análise', BIDDING_STRATEGY_LEARNING: 'estratégia em aprendizado', BIDDING_STRATEGY_LIMITED: 'estratégia limitada', BIDDING_STRATEGY_MISCONFIGURED: 'estratégia mal configurada', BIDDING_STRATEGY_CONSTRAINED: 'estratégia restrita', MISSING_INVOICE_SETUP: 'faturamento não configurado', NO_ACTIVE_ADS: 'sem anúncios ativos', AD_GROUPS_PAUSED: 'grupos pausados', CAMPAIGN_PENDING: 'campanha pendente', NOT_ELIGIBLE: 'não qualificada' };
  function ptStatus(v) { return ST_PT[String(v).toUpperCase()] || v; }
  function ptReasons(v) { return String(v || '').split(/\s*,\s*/).filter(String).map(function (r) { return RS_PT[r.toUpperCase()] || r.toLowerCase().replace(/_/g, ' '); }).join(', '); }
  function configCard(c) {
    var snap = SNAPS[cidOf(c)];
    if (!snap) {
      return '<div class="dm-card"><div class="dm-card-header"><h6 class="dm-card-title">Configuração da conta</h6></div><div class="dm-card-body"><p class="muted small">Aparece depois que o script de exportação v3 rodar e o agente enviar o primeiro retrato da conta.</p></div></div>';
    }
    var camps = (snap.campaigns || []).map(function (k) {
      var st = String(k.primary_status || k.status || '');
      var cls = /ELIGIBLE|SERVING/.test(st) && !/NOT/.test(st) ? 'dm-badge-success' : (/LIMITED|LEARNING/.test(st) ? 'dm-badge-warning' : (/PAUSED|ENDED|REMOVED/.test(st) || String(k.status).toUpperCase() === 'PAUSED' ? 'dm-badge-light' : 'dm-badge-danger'));
      return '<tr><td class="dm-strong">' + esc(k.name) + (k.status_reasons ? '<div class="small muted">' + esc(ptReasons(k.status_reasons)) + '</div>' : '') + '</td>' +
        '<td><span class="dm-badge ' + cls + '">' + esc(st ? ptStatus(st) : '—') + '</span></td>' +
        '<td>' + esc(k.bidding || '—') + (k.target ? '<div class="small muted">' + esc(k.target) + '</div>' : '') + '</td>' +
        '<td class="num">' + (k.budget !== null && k.budget !== undefined ? brl(k.budget) : '—') + '</td>' +
        '<td class="small">' + esc(k.networks || '—') + '</td>' +
        '<td class="small">' + esc(k.geo_mode || '—') + '<div class="muted">' + (k.locations ? k.locations.length : 0) + ' local(is) · ' + (k.schedule && k.schedule.length ? k.schedule.length + ' faixa(s)' : 'dia todo') + '</div></td></tr>';
    }).join('');
    var locs = {};
    (snap.campaigns || []).forEach(function (k) { (k.locations || []).forEach(function (l) { locs[l] = true; }); });
    var geo = (snap.geo || []).slice(0, 8).map(function (gg) {
      return '<tr><td>' + esc(gg.name) + (gg.targeted === false ? ' <span class="dm-badge dm-badge-warning">fora da segmentação</span>' : '') + '</td><td class="num">' + fmt(gg.clicks, 0) + '</td><td class="num">' + brl(gg.cost) + '</td><td class="num">' + short(gg.conv) + '</td></tr>';
    }).join('');
    return '<div class="dm-card cfg-card"><div class="dm-card-header"><h6 class="dm-card-title">Configuração da conta</h6><span class="small muted">retrato de ' + esc(ddmm(snap.date)) + '</span></div><div class="dm-card-body">' +
      '<div class="table-wrap"><table class="dm-table cfg-table"><thead><tr><th>Campanha</th><th>Status</th><th>Lance</th><th class="num">Orçamento/dia</th><th>Redes</th><th>Locais</th></tr></thead><tbody>' + camps + '</tbody></table></div>' +
      '<div class="two cfg-two"><div><p class="s-title">Programação × conversões</p>' + heatmap(snap) + '</div>' +
      '<div><p class="s-title">Locais segmentados</p><p class="loc-chips">' + (Object.keys(locs).length ? Object.keys(locs).sort().map(function (l) { return '<span class="loc-chip' + (/exclu/i.test(l) ? ' neg' : '') + '">' + esc(l) + '</span>'; }).join('') : '<span class="muted small">Nenhum local informado.</span>') + '</p>' +
      (geo ? '<p class="s-title">De onde vêm os cliques (30 dias)</p><table class="dm-table geo-table"><thead><tr><th>Cidade</th><th class="num">Cliques</th><th class="num">Custo</th><th class="num">Conv.</th></tr></thead><tbody>' + geo + '</tbody></table>' : '') +
      '</div></div></div></div>';
  }

  // Botão de ação nos alertas (o painel monta o link: Google Ads da conta certa ou tela do painel).
  function actionBtn(act, cls) {
    if (!act || !act.url) { return ''; }
    return '<a class="' + (cls || 'al-ack al-go') + '" href="' + esc(act.url) + '" target="_blank" rel="noopener" draggable="false"' +
      (act.campaign ? ' title="Campanha: ' + esc(act.campaign) + '"' : '') + '>' + esc(act.label) + ' ↗</a>';
  }
  window.DMADS_ACTION_BTN = actionBtn;

  // Botão "Resolver com Claude" — abre claude.ai com o prompt pronto. Só aparece quando elegível
  // (tem apply.code, é credito, ou é ajuste operacional; ver dmads_claude_prompt_for em action-links.php).
  function claudeBtn(c, cls) {
    if (!c || !c.url || !c.eligible) { return ''; }
    return '<a class="' + (cls || 'al-ack al-claude') + '" href="' + esc(c.url) + '" target="_blank" rel="noopener" draggable="false"' +
      (c.prompt ? ' title="Abre o Claude com: ' + esc(c.prompt.slice(0, 180)) + '"' : '') + '>💬 ' + esc(c.label) + '</a>';
  }
  // Monta o claudeBtn a partir de uma sugestão/cartão com apply.code e/ou action.
  // Reproduz a lógica de dmads_claude_prompt_for em action-links.php.
  function claudeBtnFor(item, client) {
    if (!item) { return ''; }
    var prompt = '';
    if (item.apply && item.apply.code) {
      prompt = 'Aplica a ' + String(item.apply.code).replace(/[^A-Z0-9\-]/gi, '') + '.';
    } else if (item.action && item.action.type) {
      var t = item.action.type, cli = client || item.client || '';
      if (t === 'credito' && cli) {
        prompt = 'Registre uma recarga na conta ' + cli + '. Valor: R$ ___; data: ___; forma: ___. '
          + 'Contexto do alerta: ' + (item.title || item.body || '') + '.';
      } else if (['orcamento','lances','pausar','palavras','negativas','termos','anuncios','conversoes','locais','programacao'].indexOf(t) >= 0 && cli) {
        var camp = item.action.campaign || '';
        prompt = 'Sobre o alerta da conta ' + cli + (camp ? ' (campanha ' + camp + ')' : '') + ': '
          + (item.title ? item.title + '. ' : '')
          + (item.body ? item.body + ' ' : '')
          + 'Investigue, explique e, se houver alteração pronta aplicável ou puder ajustar com segurança, me diga o que fazer (com "sim" explícito antes de qualquer execução).';
      }
    }
    if (!prompt) { return ''; }
    return claudeBtn({ url: 'https://claude.ai/new?q=' + encodeURIComponent(prompt), eligible: true, label: 'Resolver com Claude', prompt: prompt });
  }
  window.DMADS_CLAUDE_BTN = claudeBtn;
  window.DMADS_CLAUDE_BTN_FOR = claudeBtnFor;

  // Alertas com ✓ (Resolvido / Ciente)
  function alertKey(al, i) { return (CFG.alertKeys && CFG.alertKeys[i]) || ('t-' + i); }
  function alertsHtml(r) {
    var open = [], done = [];
    (r.alerts || []).forEach(function (al, i) {
      var key = alertKey(al, i), ack = ACKS[key], pz = pausedByName(al.client);
      if (!ack && pz) { ack = { ack: 'ciente', at: '', note: 'conta pausada (' + pz.label + ')' }; }
      if (ack) { done.push({ al: al, key: key, ack: ack }); } else { open.push({ al: al, key: key, i: i }); }
    });
    var html = open.map(function (o) {
      var al = o.al;
      return '<div class="dm-alert dm-alert-' + (LEVEL_BADGE[al.level] ? al.level : 'info') + ' al-row" data-key="' + esc(o.key) + '" data-i="' + o.i + '">' + icon('alert') +
        '<div class="al-text"><strong>' + esc(al.title) + '</strong> ' + esc(al.body) + '<div class="al-form" hidden></div></div>' +
        '<div class="al-btns">' + actionBtn(CFG.alertActions && CFG.alertActions[o.i]) + claudeBtn(CFG.alertClaude && CFG.alertClaude[o.i]) + '<button type="button" class="al-ack" data-ack="resolvido">✓ Resolvido</button><button type="button" class="al-ack" data-ack="ciente">Ciente</button></div></div>';
    }).join('');
    if (done.length) {
      html += '<details class="al-done"><summary>Alertas tratados (' + done.length + ')</summary><ul>' + done.map(function (d) {
        var persists = d.ack.at && r.date && d.ack.at.slice(0, 10) < r.date;
        return '<li><span class="dm-badge ' + (d.ack.ack === 'resolvido' ? 'dm-badge-success' : 'dm-badge-light') + '">' + (d.ack.ack === 'resolvido' ? '✓ Resolvido' : 'Ciente') + '</span> ' +
          (persists ? '<span class="dm-badge dm-badge-warning">persiste</span> ' : '') + '<b>' + esc(d.al.title) + '</b> <span class="muted small">' + (d.ack.at ? 'em ' + esc(atShort(d.ack.at)) : '') + (d.ack.note ? ' · ' + esc(d.ack.note) : '') + '</span></li>';
      }).join('') + '</ul></details>';
    }
    return html;
  }
  document.addEventListener('click', function (ev) {
    var b = ev.target.closest ? ev.target.closest('.al-ack') : null;
    if (!b || !CFG.report) { return; }
    var row = b.closest('.al-row'), fbox = row.querySelector('.al-form'), ack = b.getAttribute('data-ack');
    fbox.hidden = false;
    fbox.innerHTML = '<form class="al-ack-form"><input class="dm-input" name="note" placeholder="' + (ack === 'resolvido' ? 'O que você fez? (opcional)' : 'Observação (opcional)') + '">' +
      '<button type="submit" class="dm-btn dm-btn-primary dm-btn-sm">' + (ack === 'resolvido' ? 'Marcar como resolvido' : 'Marcar como ciente') + '</button>' +
      '<button type="button" class="dm-btn dm-btn-light dm-btn-sm al-cancel">Cancelar</button></form>';
    fbox.querySelector('input').focus();
    fbox.querySelector('.al-cancel').onclick = function () { fbox.hidden = true; fbox.innerHTML = ''; };
    fbox.querySelector('form').onsubmit = function (s) {
      s.preventDefault();
      var al = CFG.report.alerts[Number(row.getAttribute('data-i'))], key = row.getAttribute('data-key'), btn = fbox.querySelector('button[type=submit]');
      btn.disabled = true; btn.textContent = 'Salvando…';
      api('POST', 'alerts/ack', { key: key, ack: ack, title: al.title, body: al.body, client: al.client || 'Geral', note: s.target.elements.note.value, report_date: CFG.report.date })
        .then(function (res) {
          ACKS[key] = { ack: ack, at: res.event.at, note: s.target.elements.note.value, id: res.event.id };
          btn.classList.add('is-ok'); btn.textContent = '✓ Feito';
          setTimeout(function () { var box = document.getElementById('dmads-alerts'); if (box) { box.innerHTML = alertsHtml(CFG.report); } }, 600);
        }).catch(function (e) { btn.disabled = false; btn.classList.add('is-err'); btn.textContent = '✗ ' + e.message; });
    };
  });

  function fichaUrl(name) { var u = CFG.contasUrl || '#'; return u + (u.indexOf('?') >= 0 ? '&' : '?') + 'cliente=' + encodeURIComponent(name); }
  function clientSection(c) {
    var a = (c.totals || {}).current || {}, b = (c.totals || {}).previous || {};
    var ca = cpa(a), cb = cpa(b), st = c.status || {};
    var id = 'c' + String(c.account || c.name).replace(/[^a-zA-Z0-9-]/g, '');
    return '<section class="client" id="' + esc(id) + '">' +
      '<div class="client-head"><div><h4>' + esc(c.name) + '</h4><p class="muted">Conta ' + esc(c.account) + (CFG.contasUrl ? ' · <a href="' + esc(fichaUrl(c.name)) + '">Ficha da conta →</a>' : '') + '</p></div>' + (pauseOf(c) ? '<span class="dm-badge dm-badge-light big">⏸ ' + esc(pauseOf(c).label) + '</span>' : '<span class="dm-badge ' + (LEVEL_BADGE[st.level] || 'dm-badge-light') + ' big">' + esc(st.label) + '</span>') + '</div>' +
      '<p class="lead">' + esc(c.lead) + '</p>' +
      '<div class="dm-grid stats">' +
      stat('Custo (7 dias)', brl(a.cost, 0), 'money', S_YEL, delta(a.cost, b.cost, null)) +
      stat('Conversões', fmt(a.conversions, 0), 'target', S_NAV, delta(a.conversions, b.conversions, true)) +
      stat('CPA', ca !== null ? brl(ca) : '—', 'tag', S_INF, delta(ca, cb, false)) +
      stat('Cliques', fmt(a.clicks, 0), 'click', S_INF, delta(a.clicks, b.clicks, true)) +
      balanceStat(c) +
      '</div><div class="two">' +
      '<div class="dm-card"><div class="dm-card-header"><h6 class="dm-card-title">Tendência</h6></div><div class="dm-card-body">' + costChart(c.daily, splitDateOf(c.daily), marksFor(c)) + extraChart(c.extra_chart) + '</div></div>' +
      '<div class="dm-card"><div class="dm-card-header"><h6 class="dm-card-title">Sugestões</h6></div><div class="dm-card-body">' + suggestions(c.suggestions, c.name) + '</div></div>' +
      '</div><div class="dm-card"><div class="dm-card-header"><h6 class="dm-card-title">Campanhas nos últimos 7 dias</h6></div><div class="dm-card-body tight">' + campTable(c.campaigns) + '</div></div>' +
      '<div class="iv-row">' + interventionsCard(c) + configCard(c) + '</div>' +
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
    var alertCount = clients.filter(function (c) { return !pauseOf(c) && c.status && c.status.level && c.status.level !== 'success'; });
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
        '<td>' + (pauseOf(c) ? pauseBadge(pauseOf(c)) : '<span class="dm-badge ' + (LEVEL_BADGE[st.level] || 'dm-badge-light') + '">' + esc(st.label) + '</span>') + '</td></tr>';
    }).join('');

    var html = '' +
      '<div class="hero"><span class="eyebrow">Carteira · ' + clients.length + ' contas</span><h1>Resumo da semana</h1><p>' + esc(r.summary) + '</p></div>' +
      '<div class="dm-grid stats">' +
      stat('Investimento total (7 dias)', brl(A.cost, 0), 'money', S_YEL, delta(A.cost, B.cost, null)) +
      stat('Conversões', fmt(A.conversions, 0), 'target', S_NAV, delta(A.conversions, B.conversions, true)) +
      stat('CPA médio', cpa(A) !== null ? brl(cpa(A)) : '—', 'tag', S_INF, delta(cpa(A), cpa(B), false)) +
      stat('Contas com alerta', alertCount.length + ' de ' + clients.length, 'alert', S_DAN, '<div class="dm-stat-delta">' + esc(alertCount.map(function (c) { return c.name.replace(/^(Aquecedores|Assistência) /, ''); }).join(', ')) + '</div>') +
      '</div>' +
      ((r.alerts || []).length ? '<div class="alerts" id="dmads-alerts">' + alertsHtml(r) + '</div>' : '') +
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
  window.DMADS_UI = {
    stat: stat, delta: delta, costChart: costChart, splitDateOf: splitDateOf, marksFor: marksFor, campTable: campTable,
    configCard: configCard, interventionsCard: interventionsCard, balanceStat: balanceStat, suggestions: suggestions,
    brl: brl, short: short, cpa: cpa, icon: icon, fichaUrl: fichaUrl, LEVEL_BADGE: LEVEL_BADGE,
    S: { yel: S_YEL, nav: S_NAV, inf: S_INF, dan: S_DAN }
  };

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
  // Menu "Mais" (canto superior direito): telas menos usadas, tema, wp-admin e sair.
  var moreBtn = document.querySelector('.nav-more-btn');
  var moreMenu = document.getElementById('dmads-more');
  function setMore(open) {
    if (!moreBtn || !moreMenu) { return; }
    moreMenu.hidden = !open;
    moreBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
  }
  if (moreBtn && moreMenu) {
    moreBtn.addEventListener('click', function (ev) { ev.stopPropagation(); setMore(moreMenu.hidden); });
    document.addEventListener('click', function (ev) { if (!moreMenu.hidden && !moreMenu.contains(ev.target)) { setMore(false); } });
    document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') { setMore(false); } });
  }
  // Rola o menu para deixar a tela atual visível em telas estreitas.
  var navActive = document.querySelector('.appnav .navlink.active');
  if (navActive && navActive.scrollIntoView && window.innerWidth < 1100) { navActive.scrollIntoView({ block: 'nearest', inline: 'center' }); }

  if (CFG.report) { render(CFG.report); }
}());
