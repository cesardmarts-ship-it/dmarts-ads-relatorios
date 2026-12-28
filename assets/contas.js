/* Contas — lista de clientes e ficha de cada conta (contexto fixo, notas, tarefas, histórico, configuração). */
(function () {
  'use strict';

  var CFG = window.DMADS || {};
  var U = window.DMADS_UTIL, UI = window.DMADS_UI;
  var host = document.getElementById('dmads-contas');
  if (!host || !U || !UI) { return; }
  var esc = U.esc, fmt = U.fmt;
  var FIELDS = CFG.profileFields || {};
  var ST = { todo: 'A fazer', doing: 'Fazendo', waiting: 'Aguardando', done: 'Feito' };

  function atBr(at) { var m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}:\d{2}))?/.exec(at || ''); return m ? m[3] + '/' + m[2] + '/' + m[1] + (m[4] && m[4] !== '00:00' ? ' ' + m[4] : '') : ''; }
  function flash(btn, ok, txt, orig) {
    btn.disabled = false; btn.classList.remove('is-ok', 'is-err'); btn.classList.add(ok ? 'is-ok' : 'is-err');
    btn.textContent = (ok ? '✓ ' : '✗ ') + txt;
    setTimeout(function () { btn.classList.remove('is-ok', 'is-err'); btn.textContent = orig; }, ok ? 1800 : 4000);
  }
  function busy(btn, txt) { btn.disabled = true; btn.textContent = txt; }

  // Pausa por conta (tela Pausas)
  function pauseFor(account) { var p = (CFG.pauses || {})[String(account || '').replace(/\D/g, '')]; return p && p.status === 'pausada' ? p : null; }

  // ---------- lista ----------
  function list() {
    var acc = CFG.accounts || [];
    var cards = acc.map(function (a) {
      var t = (a.totals || {}).current || {}, st = a.status || {}, b = a.balance, pz = pauseFor(a.account);
      if (pz) { st = { level: 'light', label: '⏸ ' + pz.label }; }
      var fill = a.profile_fill || [0, 1], pc = Math.round(fill[0] / fill[1] * 100);
      return '<a class="dm-card ac-card" href="' + esc(UI.fichaUrl(a.client)) + '">' +
        '<div class="ac-head"><div><h5>' + esc(a.client) + '</h5><p class="small muted">' + esc(a.segmento || 'Ramo não informado') + (a.account ? ' · ' + esc(a.account) : '') + '</p></div>' +
        (st.label ? '<span class="dm-badge ' + (UI.LEVEL_BADGE[st.level] || 'dm-badge-light') + '">' + esc(st.label) + '</span>' : '') + '</div>' +
        (a.totals ? '<div class="ac-nums"><div><span>Custo 7d</span><b>' + UI.brl(t.cost, 0) + '</b></div><div><span>Conversões</span><b>' + fmt(t.conversions, 0) + '</b></div><div><span>CPA</span><b>' + (UI.cpa(t) !== null ? UI.brl(UI.cpa(t), 0) : '—') + '</b></div>' +
          '<div><span>Saldo</span><b class="' + (b ? 'lv-' + b.status.level : '') + '">' + (b && b.estimated !== null && b.estimated !== undefined ? UI.brl(b.estimated, 0) : '—') + '</b></div></div>' : '<p class="small muted">Sem dados no último relatório.</p>') +
        '<div class="ac-meta"><span>' + (a.open_tasks ? a.open_tasks + ' tarefa' + (a.open_tasks > 1 ? 's' : '') + ' aberta' + (a.open_tasks > 1 ? 's' : '') : 'Nenhuma tarefa aberta') + '</span>' +
        '<span>' + (a.notes ? a.notes + ' nota' + (a.notes > 1 ? 's' : '') + ' fixa' + (a.notes > 1 ? 's' : '') : 'Sem notas fixas') + '</span></div>' +
        (a.last_event ? '<p class="ac-last small"><span class="muted">Última intervenção ' + esc(atBr(a.last_event.at).slice(0, 5)) + ':</span> ' + esc(a.last_event.title) + '</p>' : '') +
        '<div class="ac-fill" title="Ficha ' + fill[0] + ' de ' + fill[1] + ' campos"><i style="width:' + pc + '%"></i></div><p class="small muted ac-fill-lbl">Ficha ' + (pc >= 60 ? 'preenchida' : 'incompleta') + ' · ' + fill[0] + '/' + fill[1] + '</p>' +
        '</a>';
    }).join('');
    host.innerHTML = '<div class="kb-top"><div><h1 class="kb-h1">Contas</h1><p class="muted">A ficha de cada cliente guarda o contexto que não muda todo dia: área atendida, horário, metas, restrições e notas fixas. O agente lê as fichas antes de analisar as contas.</p></div></div>' +
      (CFG.fichaError ? '<div class="dm-alert dm-alert-warning">' + esc(CFG.fichaError) + '</div>' : '') +
      '<div class="ac-grid">' + (cards || '<p class="muted">Nenhum cliente ainda.</p>') + '</div>';
  }

  // ---------- ficha ----------
  function fieldInput(k, def, val) {
    var label = def[0], type = def[1], help = def[2] || '';
    var input = type === 'textarea'
      ? '<textarea class="dm-input" name="' + esc(k) + '" rows="2" placeholder="' + esc(help) + '">' + esc(val) + '</textarea>'
      : '<input class="dm-input" name="' + esc(k) + '" ' + (type === 'number' ? 'inputmode="decimal" ' : '') + 'value="' + esc(val === null || val === undefined ? '' : (type === 'number' && val !== '' ? String(val).replace('.', ',') : val)) + '" placeholder="' + esc(help) + '">';
    return '<label class="pf-f' + (type === 'textarea' ? ' pf-wide' : '') + '"><span>' + esc(label) + '</span>' + input + '</label>';
  }
  function notesHtml(notes) {
    if (!notes.length) { return '<p class="muted small">Nenhuma nota fixa. Use para o que vale sempre, ex.: "cliente não atende sábado à tarde", "não anunciar instalação".</p>'; }
    return '<ul class="pf-notes">' + notes.map(function (n) {
      return '<li><p>' + esc(n.text) + '</p><div class="pf-note-meta"><span>' + esc(atBr(n.at)) + (n.via === 'chat' ? ' · pelo chat' : '') + '</span><button type="button" class="bl-link pf-del" data-id="' + esc(n.id) + '">Excluir</button></div></li>';
    }).join('') + '</ul>';
  }
  function tasksHtml(tasks) {
    if (!tasks.length) { return '<p class="muted small">Nenhuma tarefa aberta para esta conta.</p>'; }
    return '<ul class="pf-tasks">' + tasks.map(function (t) {
      return '<li><span class="dm-badge ' + (t.priority === 'alta' ? 'dm-badge-danger' : (t.priority === 'média' ? 'dm-badge-warning' : 'dm-badge-light')) + '">' + esc(t.priority || '—') + '</span> <b>' + esc(t.title) + '</b> <span class="muted small">' + esc(ST[t.status] || t.status) + '</span></li>';
    }).join('') + '</ul>';
  }


  // ---------- campanhas: configuração detectada + intenção ----------
  var CF = CFG.campaignFields || {};
  var DOWS = ['Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb', 'Dom'];
  var DKEY = { seg: 0, ter: 1, qua: 2, qui: 3, sex: 4, 'sáb': 5, sab: 5, dom: 6, mon: 0, tue: 1, wed: 2, thu: 3, fri: 4, sat: 5, sun: 6 };
  function slug(t) { return String(t || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, ''); }
  function daysLabel(ds) {
    ds = ds.slice().sort(); if (ds.length === 7) { return 'Todos os dias'; }
    var parts = [], i = 0;
    while (i < ds.length) { var j = i; while (j + 1 < ds.length && ds[j + 1] === ds[j] + 1) { j++; } parts.push(j - i >= 2 ? DOWS[ds[i]] + '–' + DOWS[ds[j]] : (j > i ? DOWS[ds[i]] + ', ' + DOWS[ds[j]] : DOWS[ds[i]])); i = j + 1; }
    return parts.join(', ');
  }
  function schedSummary(list) {
    if (!list || !list.length) { return 'Dia todo, todos os dias'; }
    var by = {}, order = [];
    list.forEach(function (str) {
      var m = /^\s*([a-zA-ZáÁ]{3})\w*\s+(\d{1,2}:\d{2})\s*[-–]\s*(\d{1,2}:\d{2})(.*)$/.exec(str);
      if (!m) { return; }
      var d = DKEY[m[1].toLowerCase()]; if (d === undefined) { return; }
      var k = m[2] + '–' + m[3] + (m[4] ? ' ' + m[4].trim() : '');
      if (!by[k]) { by[k] = []; order.push(k); } if (by[k].indexOf(d) < 0) { by[k].push(d); }
    });
    return order.length ? order.map(function (k) { return daysLabel(by[k]) + ' ' + k; }).join(' · ') : list.join(' · ');
  }
  function locSummary(list) {
    if (!list || !list.length) { return 'Não informado'; }
    var inc = [], exc = [];
    list.forEach(function (l) { var t = String(l).replace(/\s*\((incluído|excluído)\)\s*$/i, '').replace(/,\s*(State of )?(Sao Paulo|São Paulo|SP)?,?\s*Brazil$/i, ''); (/exclu/i.test(l) ? exc : inc).push(t); });
    function few(a) { return a.slice(0, 5).join(', ') + (a.length > 5 ? ' +' + (a.length - 5) : ''); }
    return (inc.length ? 'Inclui: ' + few(inc) : 'Sem inclusões') + (exc.length ? ' · Exclui: ' + few(exc) : '');
  }
  function campaignsList(F, cc) {
    var snap = (CFG.snapshots || {})[String(cc.account || '').replace(/\D/g, '')];
    var map = {}, order = [];
    function add(name, det) { var k = slug(name); if (!map[k]) { map[k] = { name: name, det: null, intent: null }; order.push(k); } if (det) { map[k].det = det; } return map[k]; }
    (snap && snap.campaigns || []).forEach(function (c) { add(c.name, c); });
    if (!snap) { ((F.report && F.report.campaigns) || []).forEach(function (c) { add(c.name); }); }
    (F.profile.campaigns || []).forEach(function (c) { add(c.name).intent = c; });
    return { items: order.map(function (k) { return map[k]; }), snapDate: snap ? snap.date : '' };
  }
  function cField(k, def, val) {
    var label = def[0], type = def[1], help = def[2] || '';
    if (type === 'bool') { return '<label class="pf-check"><input type="checkbox" name="' + k + '"' + (val ? ' checked' : '') + '> ' + esc(label) + '</label>'; }
    if (type === 'textarea') { return '<label class="pf-f pf-wide"><span>' + esc(label) + '</span><textarea class="dm-input" rows="2" name="' + k + '" placeholder="' + esc(help) + '">' + esc(val || '') + '</textarea></label>'; }
    return '<label class="pf-f"><span>' + esc(label) + '</span><input class="dm-input" name="' + k + '" value="' + esc(val === undefined || val === null ? '' : (type === 'number' && val !== '' ? String(val).replace('.', ',') : val)) + '" placeholder="' + esc(help) + '"></label>';
  }
  function campaignRow(it) {
    var d = it.det, i = it.intent || {}, st = d ? String(d.status || '').toUpperCase() : '';
    var flags = (i.prog_fixa ? '<span class="dm-badge dm-badge-info">horário proposital</span> ' : '') + (i.geo_fixo ? '<span class="dm-badge dm-badge-info">locais propositais</span> ' : '') + (i.travas ? '<span class="dm-badge dm-badge-warning">tem travas</span>' : '');
    var form = Object.keys(CF).filter(function (k) { return k !== 'prog_fixa' && k !== 'geo_fixo'; }).map(function (k) {
      var html = cField(k, CF[k], i[k]);
      if (k === 'programacao') { html += cField('prog_fixa', CF.prog_fixa, i.prog_fixa); }
      if (k === 'geo') { html += cField('geo_fixo', CF.geo_fixo, i.geo_fixo); }
      return html;
    }).join('');
    return '<details class="cp-item' + (st === 'PAUSED' ? ' cp-paused' : '') + '"' + (!it.intent ? '' : '') + '><summary>' +
      '<div class="cp-sum"><div class="cp-name"><b>' + esc(it.name) + '</b>' + (d ? ' <span class="dm-badge ' + (st === 'ENABLED' ? 'dm-badge-success' : 'dm-badge-light') + '">' + (st === 'ENABLED' ? 'Ativa' : (st === 'PAUSED' ? 'Pausada' : esc(st || '—'))) + '</span>' : ' <span class="dm-badge dm-badge-light">sem retrato</span>') + ' ' + flags + '</div>' +
      '<p class="cp-papel">' + (i.papel ? esc(i.papel) : '<span class="muted">Sem intenção registrada — clique para descrever</span>') + '</p>' +
      (d ? '<p class="cp-det"><span>🕒 ' + esc(schedSummary(d.schedule)) + '</span><span>📍 ' + esc(locSummary(d.locations)) + (d.geo_mode ? ' (' + esc(d.geo_mode) + ')' : '') + '</span></p>' : '') +
      '</div></summary><form class="cp-form pf-form" data-name="' + esc(it.name) + '">' + form +
      '<div class="pf-actions">' + (it.intent ? '<button type="button" class="bl-link cp-clear">Apagar intenção</button>' : '') + '<button type="submit" class="dm-btn dm-btn-primary dm-btn-sm">Salvar campanha</button></div></form></details>';
  }
  function campaignsCard(F, cc) {
    var L = campaignsList(F, cc);
    var body = L.items.length ? L.items.map(campaignRow).join('') : '<p class="muted small">As campanhas aparecem aqui quando o script v3 rodar e o agente enviar o retrato da conta.</p>';
    return '<div class="dm-card cp-card" id="cp-card"><div class="dm-card-header"><h6 class="dm-card-title">Campanhas: configuração e intenção</h6><span class="small muted">' + (L.snapDate ? 'configuração detectada em ' + esc(atBr(L.snapDate)) : '') + '</span></div><div class="dm-card-body">' +
      '<p class="small muted">A configuração (horário e locais) vem sozinha do Google Ads. Descreva o <b>porquê</b> de cada campanha: o agente respeita a intenção nas sugestões e avisa quando a configuração real fugir dela.</p>' + body + '</div></div>';
  }
  function bindCampaigns(F, cc) {
    var card = document.getElementById('cp-card');
    if (!card) { return; }
    card.addEventListener('submit', function (ev) {
      var form = ev.target.closest('.cp-form'); if (!form) { return; }
      ev.preventDefault();
      var btn = form.querySelector('button[type=submit]'), it = { name: form.getAttribute('data-name') };
      Object.keys(CF).forEach(function (k) { var el = form.elements[k]; if (el) { it[k] = CF[k][1] === 'bool' ? el.checked : el.value; } });
      busy(btn, 'Salvando…');
      U.api('POST', 'profile', { client: F.client, campaigns: [it] }).then(function (res) {
        F.profile = res;
        flash(btn, true, res.changed && res.changed.length ? 'Salvo' : 'Nada mudou', 'Salvar campanha');
        setTimeout(function () { refreshCampaigns(F, cc, it.name); }, 900);
      }).catch(function (e) { flash(btn, false, e.message, 'Salvar campanha'); });
    });
    card.addEventListener('click', function (ev) {
      var b = ev.target.closest('.cp-clear'); if (!b) { return; }
      if (!b.classList.contains('confirm')) { b.classList.add('confirm'); b.textContent = 'Confirmar'; return; }
      var name = b.closest('.cp-form').getAttribute('data-name');
      busy(b, 'Apagando…');
      U.api('POST', 'profile', { client: F.client, campaigns: [{ name: name, remove: true }] }).then(function (res) { F.profile = res; refreshCampaigns(F, cc); })
        .catch(function (e) { b.disabled = false; b.textContent = '✗ ' + e.message; });
    });
  }
  function refreshCampaigns(F, cc, openName) {
    var card = document.getElementById('cp-card'), tmp = document.createElement('div');
    tmp.innerHTML = campaignsCard(F, cc);
    card.querySelector('.dm-card-body').innerHTML = tmp.querySelector('.dm-card-body').innerHTML;
    if (openName) { Array.prototype.forEach.call(card.querySelectorAll('.cp-form'), function (f) { if (f.getAttribute('data-name') === openName) { f.closest('details').open = true; } }); }
  }

  function ficha() {
    var F = CFG.ficha, p = F.profile, c = F.report;
    var cc = c || { name: F.client, account: p.account };
    var st = c && c.status ? c.status : null, pz = pauseFor(cc.account);
    if (pz) { st = { level: 'warning', label: '⏸ ' + pz.label }; }
    var a = c && c.totals ? c.totals.current || {} : null, b = c && c.totals ? c.totals.previous || {} : {};
    var fields = Object.keys(FIELDS).map(function (k) { return fieldInput(k, FIELDS[k], p.fields[k]); }).join('');
    var html = '<p class="small"><a href="' + esc(CFG.contasUrl) + '">← Todas as contas</a></p>' +
      '<div class="client-head pf-head"><div><h1 class="kb-h1">' + esc(F.client) + '</h1><p class="muted">' + (cc.account ? 'Conta ' + esc(cc.account) : 'Conta não identificada') + (p.updated_at ? ' · ficha atualizada em ' + esc(atBr(p.updated_at)) : '') + '</p></div>' +
      (st ? '<span class="dm-badge ' + (UI.LEVEL_BADGE[st.level] || 'dm-badge-light') + ' big">' + esc(st.label) + '</span>' : '') + '</div>' +
      (c && c.lead ? '<p class="lead">' + esc(c.lead) + '</p>' : '') +
      (a ? '<div class="dm-grid stats">' +
        UI.stat('Custo (7 dias)', UI.brl(a.cost, 0), 'money', UI.S.yel, UI.delta(a.cost, b.cost, null)) +
        UI.stat('Conversões', fmt(a.conversions, 0), 'target', UI.S.nav, UI.delta(a.conversions, b.conversions, true)) +
        UI.stat('CPA', UI.cpa(a) !== null ? UI.brl(UI.cpa(a)) : '—', 'tag', UI.S.inf, UI.delta(UI.cpa(a), UI.cpa(b), false)) +
        UI.stat('Cliques', fmt(a.clicks, 0), 'click', UI.S.inf, UI.delta(a.clicks, b.clicks, true)) +
        UI.balanceStat(cc) + '</div>' : '') +
      '<div class="pf-row">' +
      '<div class="dm-card"><div class="dm-card-header"><h6 class="dm-card-title">Contexto da conta</h6><span class="small muted">o agente usa estas informações</span></div><div class="dm-card-body">' +
      '<form id="pf-form" class="pf-form">' + fields + '<div class="pf-actions"><button type="submit" class="dm-btn dm-btn-primary">Salvar ficha</button></div></form></div></div>' +
      '<div class="pf-side">' +
      '<div class="dm-card"><div class="dm-card-header"><h6 class="dm-card-title">Notas fixas</h6></div><div class="dm-card-body">' +
      '<form id="pf-note" class="pf-note-form"><textarea class="dm-input" name="note" rows="2" placeholder="Algo que vale sempre para esta conta"></textarea><button type="submit" class="dm-btn dm-btn-light dm-btn-sm">+ Adicionar nota</button></form>' +
      '<div id="pf-notes">' + notesHtml(p.notes) + '</div></div></div>' +
      '<div class="dm-card"><div class="dm-card-header"><h6 class="dm-card-title">Tarefas abertas</h6><a class="small" href="' + esc(CFG.kanbanUrl || '#') + '">Kanban →</a></div><div class="dm-card-body">' + tasksHtml(F.tasks || []) + '</div></div>' +
      '<div class="dm-card pf-chat"><div class="dm-card-body"><p class="s-title">Pelo chat do Claude</p><p class="small muted">Numa conversa com o conector do painel, diga por exemplo: "registra na ' + esc(F.client.replace(/^(Aquecedores|Assistência|Assistencia) /, '')) + ' que reduzi o lance da campanha X em 15%", "anota na ficha que o cliente não atende sábado à tarde" ou "a campanha Noite é para urgências, pode ter CPA até R$ 150".</p></div></div>' +
      '</div></div>' +
      campaignsCard(F, cc) +
      (c && c.daily && c.daily.length ? '<div class="dm-card"><div class="dm-card-header"><h6 class="dm-card-title">Tendência</h6><span class="small muted">relatório de ' + esc(atBr(CFG.reportDate)) + '</span></div><div class="dm-card-body">' + UI.costChart(c.daily, UI.splitDateOf(c.daily), UI.marksFor(cc)) + '</div></div>' : '') +
      '<div class="iv-row">' + UI.interventionsCard(cc) + UI.configCard(cc) + '</div>';
    host.innerHTML = html;

    bindCampaigns(F, cc);
    var form = document.getElementById('pf-form');
    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var btn = form.querySelector('button[type=submit]'), f = {};
      Object.keys(FIELDS).forEach(function (k) { f[k] = form.elements[k].value; });
      busy(btn, 'Salvando…');
      U.api('POST', 'profile', { client: F.client, fields: f }).then(function (res) {
        F.profile = res;
        flash(btn, true, res.changed && res.changed.length ? 'Salvo' : 'Nada mudou', 'Salvar ficha');
      }).catch(function (e) { flash(btn, false, e.message, 'Salvar ficha'); });
    });
    var nf = document.getElementById('pf-note');
    nf.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var btn = nf.querySelector('button'), txt = nf.elements.note.value.trim();
      if (!txt) { nf.elements.note.focus(); return; }
      busy(btn, 'Salvando…');
      U.api('POST', 'profile', { client: F.client, add_note: txt }).then(function (res) {
        F.profile = res; nf.elements.note.value = '';
        document.getElementById('pf-notes').innerHTML = notesHtml(res.notes);
        flash(btn, true, 'Nota salva', '+ Adicionar nota');
      }).catch(function (e) { flash(btn, false, e.message, '+ Adicionar nota'); });
    });
    document.getElementById('pf-notes').addEventListener('click', function (ev) {
      var b = ev.target.closest('.pf-del');
      if (!b) { return; }
      if (!b.classList.contains('confirm')) { b.classList.add('confirm'); b.textContent = 'Confirmar exclusão'; setTimeout(function () { if (b.isConnected) { b.classList.remove('confirm'); b.textContent = 'Excluir'; } }, 3500); return; }
      busy(b, 'Excluindo…');
      U.api('POST', 'profile', { client: F.client, remove_note: b.getAttribute('data-id') }).then(function (res) {
        F.profile = res; document.getElementById('pf-notes').innerHTML = notesHtml(res.notes);
      }).catch(function (e) { b.disabled = false; b.textContent = '✗ ' + e.message; });
    });
  }

  if (CFG.ficha) { ficha(); } else { list(); }
  document.addEventListener('dmads:event', function () { if (CFG.ficha) { window.location.reload(); } });
}());
