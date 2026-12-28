/* Inteligência de Visitas — DM Arts. Usa window.DMADS (dados) e window.DMADS_UTIL / DMADS_UI. */
(function () {
  'use strict';

  var CFG = window.DMADS || {};
  var U = window.DMADS_UTIL;
  var UI = window.DMADS_UI || {};
  var host = document.getElementById('dmads-visitas');
  if (!host || !U) { return; }
  var esc = U.esc;
  var TZ = CFG.tz || 'America/Sao_Paulo';
  var STAGES = CFG.visitStages || {};
  var STAGE_ORDER = ['clique', 'conversa', 'agendada', 'sem_clique', 'concluida', 'nao_realizada', 'atualizada'];
  var DEFAULT_STAGES = ['agendada', 'sem_clique', 'concluida', 'nao_realizada', 'atualizada'];
  var DONE = { concluida: 1, atualizada: 1 };
  var CHANNEL = { whatsapp: 'WhatsApp', whatsapp_click: 'WhatsApp', telefone: 'Telefone', phone_click: 'Telefone', formulario: 'Formulário', form_capture: 'Formulário', callback_request: 'Ligue para mim' };
  var GADS = { pendente: ['Pendente', 'warning'], enviada: ['Enviada', 'success'], erro: ['Com erro', 'danger'], ignorada: ['Não enviada', 'light'] };
  var PAGE = 50;

  var clients = (CFG.visitClients || []).slice();
  var feats = CFG.visitFeatures || {};
  function clientName(cid) {
    for (var i = 0; i < clients.length; i++) { if (clients[i].cid === cid) { return clients[i].client || clients[i].account; } }
    return cid;
  }
  function clientOf(cid) {
    for (var i = 0; i < clients.length; i++) { if (clients[i].cid === cid) { return clients[i]; } }
    return null;
  }

  // ---------- estado ----------
  var store = {};
  try { store = JSON.parse(window.localStorage.getItem('dmads-visitas') || '{}') || {}; } catch (e) { store = {}; }
  var S = {
    tab: store.tab || 'geral',
    period: store.period || '30',
    from: store.from || '', to: store.to || '',
    cid: store.cid || '',
    sort: store.sort || { col: 'ref_at', dir: 'desc' },
    stages: store.stages || DEFAULT_STAGES.slice(),
    early: !!store.early,
    test: !!store.test,
    rank: store.rank || 'campaign',
    q: '', page: 0, open: '', steps: {},
    rows: [], costs: {}, loading: false, error: '', newKey: null
  };
  function save() {
    try {
      window.localStorage.setItem('dmads-visitas', JSON.stringify({ tab: S.tab, period: S.period, from: S.from, to: S.to, cid: S.cid, sort: S.sort, stages: S.stages, early: S.early, test: S.test, rank: S.rank }));
    } catch (e) { /* sem armazenamento */ }
  }

  // ---------- datas (o servidor manda UTC "AAAA-MM-DD HH:MM:SS") ----------
  var fDay = new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit' });
  var fDT = new Intl.DateTimeFormat('pt-BR', { timeZone: TZ, day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
  function ts(s) { return s ? Date.parse(String(s).replace(' ', 'T') + 'Z') : NaN; }
  function localDay(s) { var t = ts(s); return isNaN(t) ? '' : fDay.format(new Date(t)); }
  function dt(s) { var t = ts(s); return isNaN(t) ? '—' : fDT.format(new Date(t)).replace(',', ''); }
  function addDays(day, n) { var d = new Date(day + 'T12:00:00Z'); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10); }
  function ddmm(day) { return day ? day.slice(8, 10) + '/' + day.slice(5, 7) + '/' + day.slice(0, 4) : ''; }
  function dur(sec) {
    if (sec === null || sec === undefined || isNaN(sec)) { return '—'; }
    sec = Math.max(0, Math.round(sec));
    if (sec < 60) { return sec + ' s'; }
    var m = Math.round(sec / 60);
    if (m < 60) { return m + ' min'; }
    var h = Math.floor(m / 60), r = m % 60;
    if (h < 48) { return h + ' h' + (r ? ' ' + r + ' min' : ''); }
    return Math.round(h / 24) + ' dias';
  }
  function brl(v) { return v === null || v === undefined || isNaN(v) ? '—' : 'R$ ' + U.fmt(v, 2); }
  function brl0(v) { return v === null || v === undefined || isNaN(v) ? '—' : 'R$ ' + U.fmt(v, 0); }
  function pct(a, b) { return b ? Math.round(100 * a / b) + '%' : '—'; }
  function median(list) {
    var a = list.filter(function (x) { return x !== null && !isNaN(x); }).sort(function (x, y) { return x - y; });
    if (!a.length) { return null; }
    var m = Math.floor(a.length / 2);
    return a.length % 2 ? a[m] : (a[m - 1] + a[m]) / 2;
  }

  var PERIODS = [
    ['hoje', 'Hoje'], ['ontem', 'Ontem'], ['7', 'Últimos 7 dias'], ['14', 'Últimos 14 dias'], ['30', 'Últimos 30 dias'],
    ['mes', 'Este mês'], ['mes_ant', 'Mês anterior'], ['tudo', 'Tudo (desde 01/05/2026)'], ['custom', 'Escolher datas']
  ];
  function range() {
    var today = CFG.today || fDay.format(new Date());
    var p = S.period;
    if (p === 'hoje') { return [today, today]; }
    if (p === 'ontem') { var y = addDays(today, -1); return [y, y]; }
    if (p === '7' || p === '14' || p === '30') { return [addDays(today, -(Number(p) - 1)), today]; }
    if (p === 'mes') { return [today.slice(0, 8) + '01', today]; }
    if (p === 'mes_ant') { var first = today.slice(0, 8) + '01'; var last = addDays(first, -1); return [last.slice(0, 8) + '01', last]; }
    if (p === 'tudo') { return ['2026-05-01', today]; }
    if (p === 'custom' && /^\d{4}-\d{2}-\d{2}$/.test(S.from) && /^\d{4}-\d{2}-\d{2}$/.test(S.to) && S.from <= S.to) { return [S.from, S.to]; }
    return [addDays(today, -29), today];
  }
  function inP(s, R) { var d = localDay(s); return d !== '' && d >= R[0] && d <= R[1]; }

  // ---------- dados ----------
  function load() {
    var R = range();
    S.loading = true; S.error = ''; render();
    var q = 'visitas?de=' + R[0] + '&ate=' + R[1] + (S.test ? '&teste=1' : '');
    U.api('GET', q).then(function (j) {
      S.rows = (j.rows || []).map(prep);
      S.costs = j.costs || {};
      S.loading = false; S.page = 0; render();
    }).catch(function (e) { S.loading = false; S.error = e.message; render(); });
  }
  function prep(r) {
    var a = ts(r.first_msg_at), b = ts(r.first_reply_at), c = ts(r.click_at), s = ts(r.scheduled_at);
    r.resp1 = !isNaN(a) && !isNaN(b) && b >= a ? (b - a) / 1000 : null;
    r.respAvg = r.reply_wait_n ? r.reply_wait_sum / r.reply_wait_n : null;
    r.toSched = !isNaN(c) && !isNaN(s) && s >= c ? (s - c) / 1000 : null;
    r.ref_at = r.scheduled_at || r.first_msg_at || r.click_at || r.updated_at;
    r.account = clientName(r.cid);
    r.parts = r.value_total !== null && r.value_service !== null ? Math.max(0, r.value_total - r.value_service) : null;
    return r;
  }
  function scoped() {
    return S.tab === 'conta' && S.cid ? S.rows.filter(function (r) { return r.cid === S.cid; }) : S.rows;
  }
  function costOf(cids, R) {
    var sum = 0, days = 0;
    cids.forEach(function (cid) {
      var m = S.costs[cid] || {};
      Object.keys(m).forEach(function (d) { if (d >= R[0] && d <= R[1]) { sum += Number(m[d]) || 0; days++; } });
    });
    return days ? sum : null;
  }

  // ---------- métricas ----------
  function metrics(rows, R) {
    var M = { contatos: 0, agendadas: 0, semRetorno: 0, concluidas: 0, nao: 0, fat: 0, serv: 0, comValor: 0, resp: [], toSched: [], pend: 0, cids: {} };
    var now = Date.now();
    rows.forEach(function (r) {
      M.cids[r.cid] = 1;
      var aberta = r.stage === 'agendada' || r.stage === 'sem_clique';
      if (inP(r.first_msg_at, R)) { M.contatos++; if (r.resp1 !== null) { M.resp.push(r.resp1); } }
      if (r.scheduled_at && inP(r.scheduled_at, R)) { M.agendadas++; if (aberta) { M.semRetorno++; } if (r.toSched !== null) { M.toSched.push(r.toSched); } }
      if (DONE[r.stage] && inP(r.done_at, R)) { M.concluidas++; }
      if (r.stage === 'nao_realizada' && inP(r.done_at, R)) { M.nao++; }
      if (DONE[r.stage] && inP(r.paid_at || r.done_at, R) && r.value_total !== null) { M.fat += r.value_total; M.serv += r.value_service || 0; M.comValor++; }
      if (aberta && r.scheduled_at) {
        // Só cobra o Pós-Visita de visitas agendadas a partir da data configurada na conta (Conexões).
        var c = clientOf(r.cid), lim = (c && c.pend_hours ? c.pend_hours : 48) * 3600e3;
        var desde = c && c.pend_desde ? c.pend_desde : '';
        if ((!desde || localDay(r.scheduled_at) >= desde) && now - ts(r.scheduled_at) > lim) { M.pend++; }
      }
    });
    M.cost = costOf(Object.keys(S.tab === 'conta' && S.cid ? (function () { var o = {}; o[S.cid] = 1; return o; })() : costCids()), R);
    return M;
  }
  function costCids() {
    var o = {};
    clients.forEach(function (c) { if (c.registered) { o[c.cid] = 1; } });
    return o;
  }

  function cards(M) {
    var st = UI.S || {};
    var stat = function (label, value, style, note) {
      return '<div class="dm-card dm-card-body"><div class="dm-stat"><div class="dm-stat-icon" style="' + style + '"><svg class="dm-i" viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/></svg></div><div><p class="dm-stat-label">' + esc(label) + '</p><p class="dm-stat-value">' + value + '</p><div class="dm-stat-delta">' + (note || '') + '</div></div></div></div>';
    };
    var ticket = M.comValor ? M.fat / M.comValor : null;
    // Custo por serviço e ROAS só com uma base mínima de visitas com valor; antes disso o número engana.
    var MIN_VALOR = 5;
    var poucos = M.comValor < MIN_VALOR;
    var cps = !poucos && M.cost !== null && M.concluidas ? M.cost / M.concluidas : null;
    var roas = !poucos && M.cost ? M.fat / M.cost : null;
    var custoNota = M.cost === null ? 'sem custo nos relatórios do período'
      : (poucos ? 'poucos dados: ' + M.comValor + ' de ' + MIN_VALOR + ' visitas com valor · custo ' + brl0(M.cost)
        : 'custo ' + brl0(M.cost) + ' · ROAS ' + (roas === null ? '—' : U.fmt(roas, 1) + 'x'));
    // Comparecimento: só visitas com retorno (concluída ou não realizada); as sem retorno ficam de fora.
    var comRetorno = M.concluidas + M.nao;
    return '<div class="dm-grid stats vi-stats">' +
      stat('Visitas agendadas', String(M.agendadas), st.yel || '', M.contatos + ' conversas no período') +
      stat('Visitas concluídas', String(M.concluidas), st.nav || '', M.nao ? M.nao + ' não realizadas' : 'nenhuma não realizada') +
      stat('Comparecimento', pct(M.concluidas, comRetorno), st.inf || '', comRetorno + ' com retorno · ' + M.semRetorno + ' agendadas sem retorno') +
      stat('Faturamento', brl0(M.fat), st.nav || '', 'serviço ' + brl0(M.serv) + ' · peças ' + brl0(M.fat - M.serv)) +
      stat('Ticket médio', brl0(ticket), st.yel || '', M.comValor + ' com valor informado') +
      stat('1ª resposta (mediana)', dur(median(M.resp)), st.inf || '', M.resp.length + ' conversas com resposta registrada') +
      stat('Clique → agendamento', dur(median(M.toSched)), st.inf || '', 'mediana') +
      stat('Custo por serviço realizado', poucos && M.cost !== null ? 'poucos dados' : brl0(cps), st.dan || '', custoNota) +
      stat('Pendências', String(M.pend), M.pend ? (st.dan || '') : (st.inf || ''), 'agendadas sem Pós-Visita além do prazo') +
      '</div>';
  }

  // Tempo da 1ª resposta × resultado: a pergunta principal (quem responde rápido fatura mais?).
  var BUCKETS = [['Até 5 min', 0, 300], ['5 a 15 min', 300, 900], ['15 a 60 min', 900, 3600], ['Mais de 1 h', 3600, Infinity]];
  function respTable(rows, R) {
    var base = rows.filter(function (r) { return inP(r.first_msg_at, R); });
    if (!base.length) { return ''; }
    var groups = BUCKETS.map(function (b) { return { label: b[0], rows: base.filter(function (r) { return r.resp1 !== null && r.resp1 >= b[1] && r.resp1 < b[2]; }) }; });
    groups.push({ label: 'Sem resposta registrada', rows: base.filter(function (r) { return r.resp1 === null; }) });
    var body = groups.map(function (g) {
      var n = g.rows.length, ag = 0, co = 0, fat = 0, cv = 0;
      g.rows.forEach(function (r) {
        if (r.scheduled_at) { ag++; }
        if (DONE[r.stage]) { co++; if (r.value_total !== null) { fat += r.value_total; cv++; } }
      });
      return '<tr><td class="dm-strong">' + esc(g.label) + '</td><td class="num">' + n + '</td><td class="num">' + ag + ' <span class="muted small">(' + pct(ag, n) + ')</span></td><td class="num">' + co + ' <span class="muted small">(' + pct(co, n) + ')</span></td><td class="num">' + brl0(fat) + '</td><td class="num">' + brl0(cv ? fat / cv : null) + '</td></tr>';
    }).join('');
    return '<div class="dm-card vi-block"><div class="dm-card-body"><h5 class="vi-h">Tempo da 1ª resposta × resultado</h5>' +
      '<p class="small muted">Conversas iniciadas no período, agrupadas pelo tempo até a primeira resposta do atendente. Mostra se quem é respondido mais rápido agenda e paga mais.</p>' +
      '<div class="table-wrap"><table class="dm-table"><thead><tr><th>1ª resposta</th><th class="num">Conversas</th><th class="num">Agendaram</th><th class="num">Concluíram</th><th class="num">Faturamento</th><th class="num">Ticket médio</th></tr></thead><tbody>' + body + '</tbody></table></div></div></div>';
  }

  var RANKS = { campaign: 'Campanha', adgroup: 'Grupo', keyword: 'Termo pesquisado' };
  function rankTable(rows, R) {
    var map = {};
    rows.forEach(function (r) {
      var k = r[S.rank] || '(sem ' + RANKS[S.rank].toLowerCase() + ')';
      var g = map[k] || (map[k] = { name: k, conv: 0, ag: 0, co: 0, fat: 0, cv: 0, resp: [] });
      if (inP(r.first_msg_at, R)) { g.conv++; if (r.resp1 !== null) { g.resp.push(r.resp1); } }
      if (r.scheduled_at && inP(r.scheduled_at, R)) { g.ag++; }
      if (DONE[r.stage] && inP(r.done_at, R)) { g.co++; }
      if (DONE[r.stage] && r.value_total !== null && inP(r.paid_at || r.done_at, R)) { g.fat += r.value_total; g.cv++; }
    });
    var list = Object.keys(map).map(function (k) { return map[k]; }).filter(function (g) { return g.conv || g.ag || g.co; });
    if (!list.length) { return ''; }
    list.sort(function (a, b) { return (b.fat - a.fat) || (b.ag - a.ag) || (b.conv - a.conv); });
    var pills = Object.keys(RANKS).map(function (k) { return '<button type="button" class="dm-pill vi-rank' + (S.rank === k ? ' active' : '') + '" data-rank="' + k + '">' + RANKS[k] + '</button>'; }).join('');
    return '<div class="dm-card vi-block"><div class="dm-card-body"><div class="vi-row"><h5 class="vi-h">Ranking por faturamento</h5><div class="dm-pills">' + pills + '</div></div>' +
      '<div class="table-wrap"><table class="dm-table"><thead><tr><th>' + RANKS[S.rank] + '</th><th class="num">Conversas</th><th class="num">Agendadas</th><th class="num">Concluídas</th><th class="num">Faturamento</th><th class="num">Ticket médio</th><th class="num">1ª resposta</th></tr></thead><tbody>' +
      list.slice(0, 25).map(function (g) {
        return '<tr><td class="dm-strong">' + esc(g.name) + '</td><td class="num">' + g.conv + '</td><td class="num">' + g.ag + '</td><td class="num">' + g.co + '</td><td class="num">' + brl0(g.fat) + '</td><td class="num">' + brl0(g.cv ? g.fat / g.cv : null) + '</td><td class="num">' + dur(median(g.resp)) + '</td></tr>';
      }).join('') + '</tbody></table></div>' +
      '<p class="small muted" style="margin:8px 0 0">O custo por campanha, grupo e termo entra quando os scripts do Google Ads exportarem esses níveis (fase 4).</p></div></div>';
  }

  // ---------- tabela de visitas ----------
  var COLS = [
    { k: 'account', l: 'Conta', t: 's' },
    { k: 'stage', l: 'Etapa', t: 'stage' },
    { k: 'click_at', l: 'Clique inicial', t: 'd' },
    { k: 'scheduled_at', l: 'Agendada em', t: 'd' },
    { k: 'done_at', l: 'Concluída em', t: 'd' },
    { k: 'campaign', l: 'Campanha', t: 's' },
    { k: 'adgroup', l: 'Grupo', t: 's' },
    { k: 'keyword', l: 'Termo', t: 's' },
    { k: 'channel', l: 'Canal', t: 's' },
    { k: 'customer', l: 'Cliente', t: 's' },
    { k: 'resp1', l: '1ª resposta', t: 'n' },
    { k: 'value_total', l: 'Valor total', t: 'n' },
    { k: 'value_service', l: 'Serviço', t: 'n' },
    { k: 'gads_status', l: 'Google Ads', t: 's' },
    { k: 'updated_at', l: 'Atualizada em', t: 'd' }
  ];
  function rank(st) { return STAGE_ORDER.indexOf(st); }
  function filtered(rows) {
    var want = {};
    S.stages.forEach(function (s) { want[s] = 1; });
    if (S.early) { want.clique = 1; want.conversa = 1; }
    var q = S.q.trim().toLowerCase();
    return rows.filter(function (r) {
      if (!want[r.stage]) { return false; }
      if (!q) { return true; }
      return [r.customer, r.campaign, r.adgroup, r.keyword, r.ref, r.district, r.attendant, r.account, r.gclid].join(' ').toLowerCase().indexOf(q) >= 0;
    });
  }
  function sorted(rows) {
    var c = null;
    COLS.forEach(function (x) { if (x.k === S.sort.col) { c = x; } });
    if (S.sort.col === 'ref_at') { c = { k: 'ref_at', t: 'd' }; }
    if (!c) { return rows; }
    var dir = S.sort.dir === 'asc' ? 1 : -1;
    return rows.slice().sort(function (a, b) {
      var x = a[c.k], y = b[c.k];
      if (c.t === 'stage') { x = rank(x); y = rank(y); }
      if (c.t === 'd') { x = ts(x); y = ts(y); }
      var ex = x === null || x === undefined || x === '' || (typeof x === 'number' && isNaN(x));
      var ey = y === null || y === undefined || y === '' || (typeof y === 'number' && isNaN(y));
      if (ex || ey) { return ex === ey ? 0 : (ex ? 1 : -1); } // vazios sempre no fim
      if (c.t === 's') { return dir * String(x).localeCompare(String(y), 'pt-BR', { sensitivity: 'base' }); }
      return dir * (x - y);
    });
  }
  function legend(rows) {
    var count = {};
    rows.forEach(function (r) { count[r.stage] = (count[r.stage] || 0) + 1; });
    return '<div class="vi-legend" role="group" aria-label="Legenda e filtro das etapas">' + STAGE_ORDER.map(function (k) {
      var on = S.stages.indexOf(k) >= 0 || (S.early && (k === 'clique' || k === 'conversa'));
      var early = k === 'clique' || k === 'conversa';
      return '<button type="button" class="vi-chip vi-st-' + k + (on ? ' on' : '') + '" data-stage="' + k + '"' + (early ? ' data-early="1"' : '') + ' aria-pressed="' + (on ? 'true' : 'false') + '"><i></i>' + esc((STAGES[k] || [k])[0]) + ' <b>' + (count[k] || 0) + '</b></button>';
    }).join('') + '</div>';
  }
  function arrows(k) {
    var a = S.sort.col === k && S.sort.dir === 'asc', d = S.sort.col === k && S.sort.dir === 'desc';
    return '<span class="vi-sort"><button type="button" class="vi-arr' + (a ? ' on' : '') + '" data-sort="' + k + '" data-dir="asc" aria-label="Ordenar crescente">▲</button><button type="button" class="vi-arr' + (d ? ' on' : '') + '" data-sort="' + k + '" data-dir="desc" aria-label="Ordenar decrescente">▼</button></span>';
  }
  function cell(r, k) {
    switch (k) {
      case 'stage': return '<span class="vi-badge vi-st-' + r.stage + '">' + esc((STAGES[r.stage] || [r.stage])[0]) + '</span>' + (r.is_test ? ' <span class="dm-badge dm-badge-light">teste</span>' : '');
      case 'click_at': case 'scheduled_at': case 'done_at': case 'updated_at': return esc(dt(r[k]));
      case 'channel': return esc(CHANNEL[r.channel] || r.channel || '—');
      case 'customer': return esc(r.customer || '—') + (r.district ? '<div class="small muted">' + esc(r.district) + '</div>' : '');
      case 'resp1': return esc(dur(r.resp1));
      case 'value_total': case 'value_service': return brl(r[k]);
      case 'gads_status': var g = GADS[r.gads_status]; return g ? '<span class="dm-badge dm-badge-' + g[1] + '">' + g[0] + '</span>' : (r.gclid ? '<span class="muted small">—</span>' : '<span class="muted small">sem GCLID</span>');
      default: return esc(r[k] || '—');
    }
  }
  function visitTable(rows) {
    var list = sorted(filtered(rows));
    var pages = Math.max(1, Math.ceil(list.length / PAGE));
    if (S.page >= pages) { S.page = pages - 1; }
    var view = list.slice(S.page * PAGE, S.page * PAGE + PAGE);
    var head = COLS.map(function (c) {
      return '<th class="' + (c.t === 'n' ? 'num' : '') + '"><span class="vi-th"><button type="button" class="vi-thb" data-sort="' + c.k + '">' + esc(c.l) + '</button>' + arrows(c.k) + '</span></th>';
    }).join('');
    var body = view.map(function (r) {
      var tr = '<tr class="vi-tr vi-st-' + r.stage + (S.open === r.vkey ? ' open' : '') + '" data-v="' + esc(r.vkey) + '" tabindex="0">' + COLS.map(function (c) {
        return '<td class="' + (c.t === 'n' ? 'num' : '') + (c.k === 'account' ? ' dm-strong' : '') + '">' + cell(r, c.k) + '</td>';
      }).join('') + '</tr>';
      if (S.open === r.vkey) { tr += '<tr class="vi-detail"><td colspan="' + COLS.length + '">' + detail(r) + '</td></tr>'; }
      return tr;
    }).join('');
    var pager = pages > 1 ? '<div class="vi-pager"><button type="button" class="dm-btn dm-btn-light dm-btn-sm vi-pg" data-pg="-1"' + (S.page ? '' : ' disabled') + '>Anterior</button><span class="small muted">Página ' + (S.page + 1) + ' de ' + pages + '</span><button type="button" class="dm-btn dm-btn-light dm-btn-sm vi-pg" data-pg="1"' + (S.page < pages - 1 ? '' : ' disabled') + '>Próxima</button></div>' : '';
    return '<div class="dm-card vi-block vi-tablecard"><div class="dm-card-body">' +
      legend(rows) +
      '<div class="vi-row vi-tablehead"><h5 class="vi-h">Visitas <span class="muted small">' + list.length + ' de ' + rows.length + '</span></h5>' +
      '<div class="vi-tools"><input type="search" class="dm-input vi-q" placeholder="Buscar cliente, campanha, termo…" value="' + esc(S.q) + '" aria-label="Buscar nas visitas">' +
      '<label class="vi-check"><input type="checkbox" class="vi-early"' + (S.early ? ' checked' : '') + '> Mostrar cliques e conversas</label>' +
      '<button type="button" class="dm-btn dm-btn-light dm-btn-sm vi-csv">Exportar CSV</button></div></div>' +
      (list.length ? '<div class="vi-scroll"><table class="dm-table vi-table"><thead><tr>' + head + '</tr></thead><tbody>' + body + '</tbody></table></div>' + pager :
        '<div class="empty" style="padding:28px 0"><h4>Nenhuma visita com esses filtros</h4><p class="muted">' + (rows.length ? 'Ligue outras etapas na legenda acima ou limpe a busca.' : 'Ainda não chegaram visitas neste período. Veja a aba Conexões para ligar o n8n de cada conta.') + '</p></div>') +
      '</div></div>';
  }
  function detail(r) {
    var steps = S.steps[r.vkey];
    var hist = steps === undefined ? '<p class="small muted">Carregando histórico…</p>' : (steps.length ? '<ol class="vi-steps">' + steps.map(function (s) {
      var label = STAGES[s.kind] ? STAGES[s.kind][0] : ({ mensagem: 'Mensagem do cliente', resposta: 'Resposta do atendente', dados: 'Dados atualizados', google: 'Status no Google Ads' })[s.kind] || s.kind;
      return '<li><b>' + esc(dt(s.at)) + '</b> · ' + esc(label) + ' <span class="muted small">(' + esc(s.source) + ')</span></li>';
    }).join('') + '</ol>' : '<p class="small muted">Sem histórico.</p>');
    var info = [
      ['Código', r.ref], ['GCLID', r.gclid ? r.gclid.slice(0, 18) + '…' : 'sem GCLID'], ['Anúncio', r.ad_id], ['Atendente', r.attendant],
      ['Respostas do atendente', r.reply_count ? r.reply_count + (r.respAvg !== null ? ' · média ' + dur(r.respAvg) : '') : ''],
      ['Peças', r.parts !== null ? brl(r.parts) : ''], ['Orçamento', r.budget], ['Pago em', r.paid_at ? dt(r.paid_at) : ''],
      ['Google Ads', r.gads_note], ['Observação', r.note]
    ].filter(function (x) { return x[1]; }).map(function (x) { return '<div><span class="muted small">' + esc(x[0]) + '</span><br>' + esc(x[1]) + '</div>'; }).join('');
    return '<div class="vi-detail-in"><div class="vi-info">' + info + '</div><div><h6 style="margin:0 0 6px">Histórico de etapas</h6>' + hist + '</div></div>';
  }
  function csv(rows) {
    var list = sorted(filtered(rows));
    var head = ['Conta', 'Etapa', 'Clique inicial', 'Agendada em', 'Concluída em', 'Pago em', 'Campanha', 'Grupo', 'Termo', 'Canal', 'Cliente', 'Bairro', '1ª resposta (min)', 'Valor total', 'Serviço', 'Peças', 'Orçamento', 'Google Ads', 'Código', 'GCLID'];
    var q = function (v) { v = v === null || v === undefined ? '' : String(v); return /[";\n]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v; };
    var num = function (v) { return v === null || v === undefined ? '' : String(v).replace('.', ','); };
    var lines = [head.join(';')].concat(list.map(function (r) {
      return [r.account, (STAGES[r.stage] || [r.stage])[0], dt(r.click_at), dt(r.scheduled_at), dt(r.done_at), dt(r.paid_at), r.campaign, r.adgroup, r.keyword, CHANNEL[r.channel] || r.channel, r.customer, r.district,
        r.resp1 === null ? '' : num(Math.round(r.resp1 / 6) / 10), num(r.value_total), num(r.value_service), num(r.parts), r.budget, r.gads_status, r.ref, r.gclid].map(q).join(';');
    }));
    var blob = new Blob(['\ufeff' + lines.join('\n')], { type: 'text/csv;charset=utf-8' });
    var a = document.createElement('a');
    var R = range();
    a.href = URL.createObjectURL(blob);
    a.download = 'visitas-' + R[0] + '-a-' + R[1] + '.csv';
    document.body.appendChild(a); a.click(); a.remove();
  }

  // ---------- aba Conexões ----------
  function connections() {
    var now = Date.now();
    var status = function (c) {
      if (!c.registered) { return '<span class="dm-badge dm-badge-light">Não cadastrada</span>'; }
      if (!c.has_key) { return '<span class="dm-badge dm-badge-warning">Falta gerar a chave</span>'; }
      if (!c.last_seen) { return '<span class="dm-badge dm-badge-light">Aguardando o primeiro evento</span>'; }
      var h = (now - ts(c.last_seen)) / 3600e3;
      if (c.last_error) { return '<span class="dm-badge dm-badge-danger">Erro no último envio</span>'; }
      return h > 24 ? '<span class="dm-badge dm-badge-warning">Sem notícias há ' + Math.floor(h) + ' h</span>' : '<span class="dm-badge dm-badge-success">Conectado</span>';
    };
    var card = function (c) {
      var keyBox = S.newKey && S.newKey.cid === c.cid ? '<div class="dm-alert dm-alert-warning vi-key"><div><strong>Chave nova de ' + esc(c.client) + ':</strong> copie agora, ela não aparece de novo.<code class="vi-keycode">' + esc(S.newKey.key) + '</code><button type="button" class="dm-btn dm-btn-light dm-btn-sm vi-copy" data-copy="' + esc(S.newKey.key) + '">Copiar chave</button><p class="small" style="margin:6px 0 0">Cole no n8n desta conta, no cabeçalho <code>X-DMADS-Chave</code>. A chave antiga para de funcionar agora.</p></div></div>' : '';
      var switches = Object.keys(feats).map(function (k) {
        var d = feats[k], phase = d[2] > 1 ? ' <span class="dm-badge dm-badge-light">começa na fase ' + d[2] + '</span>' : '';
        return '<label class="vi-switch"><input type="checkbox" class="dm-switch" name="f_' + k + '"' + (c.features[k] ? ' checked' : '') + '> ' + esc(d[0]) + phase + '</label>';
      }).join('');
      return '<form class="dm-card vi-block vi-conn" data-cid="' + esc(c.cid) + '"><div class="dm-card-body">' +
        '<div class="vi-row"><div><h5 class="vi-h" style="margin:0">' + esc(c.client || 'Sem nome') + ' ' + status(c) + '</h5>' +
        '<p class="small muted" style="margin:4px 0 0">Conta ' + esc(c.account) + (c.last_seen ? ' · último evento ' + esc(dt(c.last_seen)) : '') + (c.has_key ? ' · chave terminada em …' + esc(c.key_hint) + ' (gerada ' + esc(dt(c.key_at)) + ')' : '') + '</p>' +
        (c.last_error ? '<p class="small" style="margin:4px 0 0;color:var(--danger-text)">' + esc(c.last_error) + '</p>' : '') + '</div>' +
        '<div class="vi-actions">' + (c.registered ? '<button type="button" class="dm-btn dm-btn-light dm-btn-sm vi-newkey" data-account="' + esc(c.account) + '">' + (c.has_key ? 'Gerar chave nova' : 'Gerar chave') + '</button>' : '') + '</div></div>' +
        keyBox +
        '<div class="bl-grid vi-conn-grid"><label>Nome no painel<input class="dm-input" name="client" value="' + esc(c.client) + '" required></label>' +
        '<label>Prazo para cobrar o Pós-Visita (horas)<input class="dm-input" name="pend_hours" type="number" min="1" max="720" value="' + (c.pend_hours || 48) + '"></label>' +
        '<label>Cobrar Pós-Visita a partir de<input class="dm-input" name="pend_desde" type="date" value="' + esc(c.pend_desde || '') + '"></label></div>' +
        '<div class="vi-switches">' + switches + '</div>' +
        '<div class="bl-actions"><button type="submit" class="dm-btn dm-btn-primary dm-btn-sm">' + (c.registered ? 'Salvar' : 'Cadastrar conta') + '</button><span class="vi-msg small"></span></div>' +
        '</div></form>';
    };
    var sample = JSON.stringify({ id: '3f1c9a2e-5b7d-4e8a-9c21-7d4e5f6a8b90', tipo: 'agendada', em: '2026-12-18T14:32:00-03:00', dados: { gclid: 'Cj0KCQ…', campanha: 'Pesquisa (Leads)', grupo: 'Filtros Europa', termo: 'assistencia filtro europa', canal: 'whatsapp', cliente: 'Maria', bairro: 'Asa Sul' } }, null, 2);
    return '<div class="dm-card vi-block"><div class="dm-card-body"><h5 class="vi-h">Como cada conta envia as visitas</h5>' +
      '<p class="small">O n8n de cada conta manda uma chamada <b>POST</b> para o endereço abaixo a cada mudança de etapa, com a chave da conta no cabeçalho <code>X-DMADS-Chave</code>. Reenvios iguais são ignorados, então o n8n pode tentar de novo sem duplicar.</p>' +
      '<p><code class="vi-keycode">' + esc(CFG.visitEndpoint || '') + '</code> <button type="button" class="dm-btn dm-btn-light dm-btn-sm vi-copy" data-copy="' + esc(CFG.visitEndpoint || '') + '">Copiar endereço</button></p>' +
      '<details><summary class="small">Ver exemplo e tipos de evento</summary><pre class="vi-pre">' + esc(sample) + '</pre>' +
      '<p class="small">Tipos: <b>clique</b>, <b>mensagem</b> (do cliente), <b>resposta</b> (do atendente; mande <code>espera_seg</code> com os segundos desde a última mensagem do cliente), <b>conversa</b>, <b>agendada</b>, <b>sem_clique</b>, <b>concluida</b>, <b>nao_realizada</b>, <b>atualizada</b> (pagamento), <b>dados</b> e <b>google</b>. ' +
      'Campos em <code>dados</code>: gclid, campanha, grupo, termo, anuncio, canal, cliente, bairro, atendente, valor_total, valor_servico, orcamento (aprovado ou recusado), google (pendente, enviada, erro), google_obs, obs, teste. Para importar o histórico, mande até 1000 eventos em <code>{"eventos": [...]}</code>.</p></details>' +
      '</div></div>' +
      clients.map(card).join('') +
      '<form class="dm-card vi-block vi-add"><div class="dm-card-body"><h5 class="vi-h">Adicionar conta</h5><div class="bl-grid vi-conn-grid">' +
      '<label>Nome do cliente<input class="dm-input" name="client" required placeholder="Ferametais"></label>' +
      '<label>Conta Google Ads<input class="dm-input" name="account" required placeholder="000-000-0000"></label></div>' +
      '<div class="bl-actions"><button type="submit" class="dm-btn dm-btn-primary dm-btn-sm">Cadastrar conta</button><span class="vi-msg small"></span></div></div></form>';
  }

  // ---------- tela ----------
  function header() {
    var R = range();
    var tab = function (k, l) { return '<button type="button" class="dm-tab vi-tab' + (S.tab === k ? ' active' : '') + '" data-tab="' + k + '">' + esc(l) + '</button>'; };
    var opts = PERIODS.map(function (p) { return '<option value="' + p[0] + '"' + (S.period === p[0] ? ' selected' : '') + '>' + p[1] + '</option>'; }).join('');
    var custom = S.period === 'custom' ? '<input type="date" class="dm-input vi-from" value="' + esc(S.from || R[0]) + '" min="2026-05-01" aria-label="De"><input type="date" class="dm-input vi-to" value="' + esc(S.to || R[1]) + '" aria-label="Até">' : '';
    var acc = '';
    if (S.tab === 'conta') {
      acc = '<select class="dm-input vi-cid" aria-label="Conta"><option value="">Escolha a conta</option>' + clients.filter(function (c) { return c.registered; }).map(function (c) {
        return '<option value="' + esc(c.cid) + '"' + (S.cid === c.cid ? ' selected' : '') + '>' + esc(c.client) + '</option>';
      }).join('') + '</select>';
    }
    return '<div class="kb-head"><div><h1 class="kb-h1">Inteligência de Visitas</h1>' +
      '<p class="muted">Cada visita do clique no anúncio ao pagamento, com o tempo de resposta do atendimento e o valor do serviço. Período: ' + ddmm(R[0]) + ' a ' + ddmm(R[1]) + '.</p></div></div>' +
      '<div class="dm-tabs vi-tabs">' + tab('geral', 'Visão geral') + tab('conta', 'Por conta') + tab('conexoes', 'Conexões') + '</div>' +
      (S.tab !== 'conexoes' ? '<div class="vi-filters">' + acc + '<select class="dm-input vi-period" aria-label="Período">' + opts + '</select>' + custom +
        '<label class="vi-check"><input type="checkbox" class="vi-test"' + (S.test ? ' checked' : '') + '> Incluir testes</label></div>' : '');
  }

  function render() {
    var R = range();
    var html = header();
    if (S.tab === 'conexoes') {
      html += connections();
    } else if (S.error) {
      html += '<div class="dm-alert dm-alert-danger" style="margin-top:16px"><div><strong>Não foi possível carregar as visitas.</strong> ' + esc(S.error) + '</div></div>';
    } else if (S.loading) {
      html += '<p class="muted" style="margin-top:20px">Carregando visitas…</p>';
    } else if (S.tab === 'conta' && !S.cid) {
      html += '<div class="empty" style="margin-top:20px"><h4>Escolha uma conta</h4><p class="muted">Use o seletor acima para ver os números de uma conta só.</p></div>';
    } else {
      var rows = scoped();
      var M = metrics(rows, R);
      html += cards(M) + respTable(rows, R) + rankTable(rows, R) + visitTable(rows);
    }
    var y = window.scrollY;
    var focus = document.activeElement && document.activeElement.classList.contains('vi-q');
    host.innerHTML = html;
    window.scrollTo(0, y);
    if (focus) { var qi = host.querySelector('.vi-q'); if (qi) { qi.focus(); qi.setSelectionRange(qi.value.length, qi.value.length); } }
  }

  function openRow(v) {
    S.open = S.open === v ? '' : v;
    render();
    if (S.open && S.steps[v] === undefined) {
      U.api('GET', 'visitas/etapas?v=' + encodeURIComponent(v)).then(function (j) { S.steps[v] = j || []; render(); })
        .catch(function () { S.steps[v] = []; render(); });
    }
  }

  // ---------- eventos ----------
  host.addEventListener('click', function (ev) {
    var t = ev.target;
    var b = t.closest('.vi-tab');
    if (b) { S.tab = b.getAttribute('data-tab'); save(); if (S.tab !== 'conexoes' && !S.rows.length && !S.loading) { load(); } else { render(); } return; }
    b = t.closest('[data-sort]');
    if (b) {
      var col = b.getAttribute('data-sort'), dir = b.getAttribute('data-dir');
      if (!dir) { dir = S.sort.col === col && S.sort.dir === 'asc' ? 'desc' : 'asc'; }
      S.sort = { col: col, dir: dir }; S.page = 0; save(); render(); return;
    }
    b = t.closest('.vi-chip');
    if (b) {
      var k = b.getAttribute('data-stage');
      if (b.getAttribute('data-early')) { S.early = !S.early; } else {
        var i = S.stages.indexOf(k);
        if (i >= 0) { S.stages.splice(i, 1); } else { S.stages.push(k); }
      }
      S.page = 0; save(); render(); return;
    }
    b = t.closest('.vi-rank');
    if (b) { S.rank = b.getAttribute('data-rank'); save(); render(); return; }
    b = t.closest('.vi-pg');
    if (b) { S.page += Number(b.getAttribute('data-pg')); render(); return; }
    if (t.closest('.vi-csv')) { csv(scoped()); return; }
    b = t.closest('.vi-copy');
    if (b) {
      var txt = b.getAttribute('data-copy');
      var done = function () { b.textContent = '✓ Copiado'; b.classList.add('is-ok'); };
      if (navigator.clipboard) { navigator.clipboard.writeText(txt).then(done); } else { done(); }
      return;
    }
    b = t.closest('.vi-newkey');
    if (b) {
      if (b.getAttribute('data-confirm') !== '1' && b.textContent.indexOf('nova') >= 0) {
        b.setAttribute('data-confirm', '1'); b.textContent = 'Confirmar: a chave atual para de funcionar'; return;
      }
      b.disabled = true;
      U.api('POST', 'visitas/contas/chave', { account: b.getAttribute('data-account') }).then(function (j) {
        S.newKey = { cid: j.client.cid, key: j.key };
        replaceClient(j.client); render();
      }).catch(function (e) { b.disabled = false; b.textContent = e.message; b.classList.add('is-err'); });
      return;
    }
    var tr = t.closest('.vi-tr');
    if (tr && !t.closest('button,a,input')) { openRow(tr.getAttribute('data-v')); }
  });
  host.addEventListener('keydown', function (ev) {
    var tr = ev.target.closest && ev.target.closest('.vi-tr');
    if (tr && (ev.key === 'Enter' || ev.key === ' ')) { ev.preventDefault(); openRow(tr.getAttribute('data-v')); }
  });
  host.addEventListener('change', function (ev) {
    var t = ev.target;
    if (t.classList.contains('vi-period')) { S.period = t.value; save(); if (S.period !== 'custom') { load(); } else { render(); } return; }
    if (t.classList.contains('vi-from') || t.classList.contains('vi-to')) {
      var f = host.querySelector('.vi-from'), to = host.querySelector('.vi-to');
      S.from = f.value; S.to = to.value; save();
      if (S.from && S.to && S.from <= S.to) { load(); }
      return;
    }
    if (t.classList.contains('vi-cid')) { S.cid = t.value; S.page = 0; save(); render(); return; }
    if (t.classList.contains('vi-test')) { S.test = t.checked; save(); load(); return; }
    if (t.classList.contains('vi-early')) { S.early = t.checked; S.page = 0; save(); render(); }
  });
  var qTimer = null;
  host.addEventListener('input', function (ev) {
    if (!ev.target.classList.contains('vi-q')) { return; }
    S.q = ev.target.value; S.page = 0;
    clearTimeout(qTimer); qTimer = setTimeout(render, 200);
  });
  host.addEventListener('submit', function (ev) {
    var f = ev.target;
    if (!f.classList.contains('vi-conn') && !f.classList.contains('vi-add')) { return; }
    ev.preventDefault();
    var msg = f.querySelector('.vi-msg');
    var body = { client: f.client.value };
    if (f.classList.contains('vi-add')) {
      body.account = f.account.value;
    } else {
      body.account = f.getAttribute('data-cid');
      body.pend_hours = f.pend_hours.value;
      body.pend_desde = f.pend_desde ? f.pend_desde.value : '';
      body.features = {};
      Object.keys(feats).forEach(function (k) { body.features[k] = !!(f['f_' + k] && f['f_' + k].checked); });
    }
    var btn = f.querySelector('button[type=submit]');
    btn.disabled = true;
    U.api('POST', 'visitas/contas', body).then(function (c) {
      replaceClient(c); render();
    }).catch(function (e) { btn.disabled = false; if (msg) { msg.textContent = e.message; msg.style.color = 'var(--danger-text)'; } });
  });
  function replaceClient(c) {
    if (!c) { return; }
    var found = false;
    clients = clients.map(function (x) { if (x.cid === c.cid) { found = true; return c; } return x; });
    if (!found) { clients.unshift(c); }
  }

  if (S.tab === 'conexoes') { render(); } else { load(); }
})();
