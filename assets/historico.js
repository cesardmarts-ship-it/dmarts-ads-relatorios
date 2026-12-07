/* Histórico de intervenções — geral e por conta. */
(function () {
  'use strict';

  var CFG = window.DMADS || {};
  var U = window.DMADS_UTIL, EV = window.DMADS_EVENTS;
  var host = document.getElementById('dmads-historico');
  if (!host || !U || !EV) { return; }
  var esc = U.esc;

  var events = (CFG.events || []).slice();
  var TYPES = CFG.eventTypes || {}, SOURCES = CFG.eventSources || {};
  var f = { tab: 'todos', client: CFG.filterClient || '', type: '', source: '', days: 90 };
  var TYPE_BADGE = { lance_orcamento: 'dm-badge-soft-primary', palavras: 'dm-badge-info', anuncios: 'dm-badge-info', programacao: 'dm-badge-warning', locais: 'dm-badge-warning', rastreamento: 'dm-badge-danger', faturamento: 'dm-badge-success', estrutura: 'dm-badge-navy', cliente: 'dm-badge-light', alerta: 'dm-badge-light', outro: 'dm-badge-light' };

  function clients() {
    var n = [];
    events.forEach(function (e) { if (e.client && e.client !== 'Geral' && n.indexOf(e.client) < 0) { n.push(e.client); } });
    (CFG.clients || []).forEach(function (c) { if (n.indexOf(c) < 0) { n.push(c); } });
    return n.sort();
  }
  function opt(v, l, cur) { return '<option value="' + esc(v) + '"' + (v === cur ? ' selected' : '') + '>' + esc(l) + '</option>'; }
  function since() { var d = new Date(Date.now() - f.days * 864e5); return d.toISOString().slice(0, 10); }

  function filtered() {
    var s = since();
    return events.filter(function (e) {
      if (f.tab === 'alertas' && e.source !== 'alerta') { return false; }
      if (f.tab === 'todos' && e.source === 'alerta') { return false; }
      if (f.tab === 'importantes' && !e.important) { return false; }
      if (f.client && e.client !== f.client) { return false; }
      if (f.type && e.type !== f.type) { return false; }
      if (f.source && e.source !== f.source) { return false; }
      return (e.at || '').slice(0, 10) >= s;
    }).sort(function (a, b) { return (b.at || '').localeCompare(a.at || '') || b.id - a.id; });
  }

  function item(e) {
    var d = e.details || {};
    var diff = '';
    if (e.source === 'retrato' && (d.added || d.removed)) {
      diff = '<div class="hi-diff">' + (d.added && d.added.length ? '<div><b>Entrou:</b> ' + esc(d.added.join('; ')) + '</div>' : '') +
        (d.removed && d.removed.length ? '<div><b>Saiu:</b> ' + esc(d.removed.join('; ')) + '</div>' : '') + '</div>';
    }
    var ack = e.ack ? '<span class="dm-badge ' + (e.ack === 'resolvido' ? 'dm-badge-success' : 'dm-badge-light') + '">' + (e.ack === 'resolvido' ? '✓ Resolvido' : 'Ciente') + '</span>' : '';
    return '<li class="hi-item' + (e.important ? ' hi-important' : '') + '" data-id="' + e.id + '">' +
      '<div class="hi-when">' + esc((e.at || '').slice(11, 16) === '00:00' ? '' : (e.at || '').slice(11, 16)) + '</div>' +
      '<div class="hi-main">' +
      '<div class="hi-tags"><span class="dm-badge ' + (TYPE_BADGE[e.type] || 'dm-badge-light') + '">' + esc(TYPES[e.type] || e.type) + '</span>' + ack +
      '<span class="hi-client">' + esc(e.client || 'Geral') + '</span><span class="hi-src">' + esc(SOURCES[e.source] || e.source) + '</span>' +
      (e.important ? '<span class="hi-star" title="Intervenção importante">★</span>' : '') + '</div>' +
      '<p class="hi-title">' + esc(e.title) + '</p>' +
      (e.description ? '<p class="hi-desc">' + esc(e.description) + '</p>' : '') + diff +
      (e.expected && e.source !== 'alerta' ? '<p class="hi-exp"><b>Esperado:</b> ' + esc(e.expected) + '</p>' : '') +
      (e.effect ? '<p class="hi-effect"><b>Efeito medido:</b> ' + esc(e.effect) + '</p>' : '') +
      '<div class="hi-actions"><button type="button" class="bl-link hi-edit" data-id="' + e.id + '">' + (e.effect ? 'Editar efeito' : 'Anotar efeito') + '</button>' +
      '<button type="button" class="bl-link hi-imp" data-id="' + e.id + '">' + (e.important ? 'Tirar destaque' : 'Marcar como importante') + '</button>' +
      '<button type="button" class="bl-link hi-del" data-id="' + e.id + '">Excluir</button></div>' +
      '</div></li>';
  }

  function render() {
    var list = filtered();
    var groups = {}, order = [];
    list.forEach(function (e) { var d = (e.at || '').slice(0, 10); if (!groups[d]) { groups[d] = []; order.push(d); } groups[d].push(e); });
    var typeOpts = opt('', 'Todos os tipos', f.type) + Object.keys(TYPES).map(function (k) { return opt(k, TYPES[k], f.type); }).join('');
    var srcOpts = opt('', 'Todas as origens', f.source) + Object.keys(SOURCES).map(function (k) { return opt(k, SOURCES[k], f.source); }).join('');
    var cliOpts = opt('', 'Todas as contas', f.client) + opt('Geral', 'Geral (sem conta)', f.client) + clients().map(function (c) { return opt(c, c, f.client); }).join('');
    var tab = function (k, l) { return '<button type="button" class="dm-tab hi-tab' + (f.tab === k ? ' active' : '') + '" data-tab="' + k + '">' + esc(l) + '</button>'; };
    host.innerHTML =
      '<div class="kb-head"><div><h1 class="kb-h1">Histórico' + (f.client ? ' · ' + esc(f.client) : '') + '</h1>' +
      '<p class="muted">Tudo o que foi feito nas contas: registros seus, cartões concluídos do Kanban, recargas, alterações feitas no Google Ads e mudanças de configuração detectadas sozinhas. O agente usa este histórico para explicar variações e medir o efeito das ações.</p></div>' +
      '<button type="button" class="dm-btn dm-btn-primary" data-register="1" data-client="' + esc(f.client && f.client !== 'Geral' ? f.client : '') + '">+ Registrar intervenção</button></div>' +
      '<div class="hi-tabs">' + tab('todos', 'Intervenções') + tab('importantes', '★ Importantes') + tab('alertas', 'Alertas tratados') + '</div>' +
      '<div class="hi-filters">' +
      '<label>Conta<select class="dm-input" data-f="client">' + cliOpts + '</select></label>' +
      '<label>Tipo<select class="dm-input" data-f="type">' + typeOpts + '</select></label>' +
      '<label>Origem<select class="dm-input" data-f="source">' + srcOpts + '</select></label>' +
      '<label>Período<select class="dm-input" data-f="days">' + [30, 90, 180, 365].map(function (d) { return opt(String(d), 'Últimos ' + d + ' dias', String(f.days)); }).join('') + '</select></label>' +
      '</div>' +
      '<p class="kb-status small muted" role="status" aria-live="polite"></p>' +
      (list.length ? order.map(function (d) {
        return '<section class="hi-day"><h6 class="hi-date">' + esc(EV.fmtAt(d)) + '</h6><ul class="hi-list">' + groups[d].map(item).join('') + '</ul></section>';
      }).join('') : '<div class="dm-card dm-card-body empty"><p>Nenhum registro com esses filtros.</p></div>');
  }

  function status(m, err) { var el = host.querySelector('.kb-status'); if (el) { el.textContent = m; el.className = 'kb-status small ' + (err ? 'neg' : 'muted'); } }
  function byId(id) { id = Number(id); for (var i = 0; i < events.length; i++) { if (events[i].id === id) { return events[i]; } } return null; }
  function put(e) { for (var i = 0; i < events.length; i++) { if (events[i].id === e.id) { events[i] = e; return; } } events.unshift(e); }

  host.addEventListener('change', function (ev) {
    var k = ev.target.getAttribute('data-f');
    if (!k) { return; }
    f[k] = k === 'days' ? Number(ev.target.value) : ev.target.value;
    render();
  });
  host.addEventListener('click', function (ev) {
    var el = ev.target, id = el.getAttribute('data-id');
    if (el.classList.contains('hi-tab')) { f.tab = el.getAttribute('data-tab'); render(); return; }
    if (el.classList.contains('hi-del')) {
      if (el.getAttribute('data-confirm') !== '1') { el.setAttribute('data-confirm', '1'); el.textContent = 'Confirmar exclusão'; return; }
      U.api('DELETE', 'events/' + id).then(function () { events = events.filter(function (e) { return e.id !== Number(id); }); render(); status('Registro excluído.'); })
        .catch(function (e) { status(e.message, true); });
      return;
    }
    if (el.classList.contains('hi-imp')) {
      var e0 = byId(id);
      U.api('PATCH', 'events/' + id, { important: !e0.important }).then(function (e) { put(e); render(); }).catch(function (e) { status(e.message, true); });
      return;
    }
    if (el.classList.contains('hi-edit')) {
      var li = el.closest('.hi-item'), e1 = byId(id);
      if (li.querySelector('.hi-effect-form')) { return; }
      var fm = document.createElement('form');
      fm.className = 'hi-effect-form';
      fm.innerHTML = '<textarea class="dm-input" rows="2" name="effect" placeholder="Ex.: CPA caiu de R$ 120 para R$ 95 na semana seguinte">' + esc(e1.effect || '') + '</textarea>' +
        '<div class="bl-actions"><button type="submit" class="dm-btn dm-btn-primary dm-btn-sm">Salvar</button><button type="button" class="dm-btn dm-btn-light dm-btn-sm hi-cancel">Cancelar</button></div>';
      li.querySelector('.hi-main').appendChild(fm);
      fm.elements.effect.focus();
      fm.addEventListener('submit', function (s) {
        s.preventDefault();
        var b = fm.querySelector('button[type=submit]'); b.disabled = true; b.textContent = 'Salvando…';
        U.api('PATCH', 'events/' + id, { effect: fm.elements.effect.value }).then(function (e) { put(e); render(); status('Efeito anotado.'); })
          .catch(function (er) { b.disabled = false; b.textContent = 'Salvar'; status(er.message, true); });
      });
      fm.querySelector('.hi-cancel').addEventListener('click', function () { fm.remove(); });
    }
  });
  document.addEventListener('dmads:event', function (ev) { put(ev.detail); render(); status('Intervenção registrada.'); });

  render();
}());
