/* Registro de intervenções (janela "+ Registrar"), usado em todas as telas do painel. */
(function () {
  'use strict';

  var CFG = window.DMADS || {};
  var U = window.DMADS_UTIL;
  if (!U) { return; }
  var esc = U.esc;
  var TYPES = CFG.eventTypes || {};
  var SOURCES = CFG.eventSources || {};

  function nowLocal() {
    var d = new Date(), p = function (n) { return (n < 10 ? '0' : '') + n; };
    return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + 'T' + p(d.getHours()) + ':' + p(d.getMinutes());
  }
  var WD = ['domingo', 'segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado'];
  function fmtAt(at) {
    var m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}:\d{2}))?/.exec(at || '');
    if (!m) { return at || ''; }
    var base = m[3] + '/' + m[2] + '/' + m[1];
    if (!m[4]) { return WD[new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3])).getDay()] + ', ' + base; }
    return base + (m[4] !== '00:00' ? ' ' + m[4] : '');
  }
  function clientList() {
    var names = (CFG.clients || []).slice();
    (CFG.balances || []).forEach(function (b) { if (b.name && names.indexOf(b.name) < 0) { names.push(b.name); } });
    names.sort();
    return names;
  }

  var root = document.querySelector('.dmads-root') || document.body;
  var modal = null;

  function close() { if (modal) { modal.remove(); modal = null; document.removeEventListener('keydown', onKey); } }
  function onKey(ev) { if (ev.key === 'Escape') { close(); } }

  function open(prefill) {
    prefill = prefill || {};
    close();
    var typeOpts = Object.keys(TYPES).filter(function (k) { return k !== 'alerta'; }).map(function (k) {
      return '<option value="' + k + '"' + (k === (prefill.type || 'outro') ? ' selected' : '') + '>' + esc(TYPES[k]) + '</option>';
    }).join('');
    var clientOpts = '<option value="Geral">Geral (todas as contas)</option>' + clientList().map(function (n) {
      return '<option value="' + esc(n) + '"' + (n === prefill.client ? ' selected' : '') + '>' + esc(n) + '</option>';
    }).join('');
    modal = document.createElement('div');
    modal.className = 'ev-modal';
    modal.setAttribute('role', 'dialog');
    modal.setAttribute('aria-modal', 'true');
    modal.setAttribute('aria-labelledby', 'ev-title');
    modal.innerHTML =
      '<div class="ev-backdrop" data-close="1"></div>' +
      '<form class="ev-box dm-card">' +
      '<div class="dm-card-header"><h6 class="dm-card-title" id="ev-title">Registrar intervenção</h6><button type="button" class="ev-x" data-close="1" aria-label="Fechar">×</button></div>' +
      '<div class="dm-card-body ev-body">' +
      '<div class="ev-grid"><label>Conta<select class="dm-input" name="client">' + clientOpts + '</select></label>' +
      '<label>Tipo<select class="dm-input" name="type">' + typeOpts + '</select></label></div>' +
      '<label>O que foi feito<input class="dm-input" name="title" required maxlength="200" placeholder="Ex.: Reduzi o lance da campanha 07-12 em 20%" value="' + esc(prefill.title || '') + '"></label>' +
      '<label>Detalhes (opcional)<textarea class="dm-input" name="description" rows="3">' + esc(prefill.description || '') + '</textarea></label>' +
      '<label>Resultado esperado (opcional)<input class="dm-input" name="expected" placeholder="Ex.: CPA abaixo de R$ 120 em 7 dias"></label>' +
      '<div class="ev-grid"><label>Quando<input class="dm-input" type="datetime-local" name="at" value="' + nowLocal() + '" required></label>' +
      '<label class="ev-check"><input type="checkbox" name="important"' + (prefill.important ? ' checked' : '') + '> Intervenção importante (o agente mede o efeito depois de 7 dias)</label></div>' +
      '<p class="ev-msg small" role="status" aria-live="polite"></p>' +
      '</div><div class="dm-card-footer"><button type="button" class="dm-btn dm-btn-light dm-btn-sm" data-close="1">Cancelar</button><button type="submit" class="dm-btn dm-btn-primary dm-btn-sm">Salvar registro</button></div>' +
      '</form>';
    root.appendChild(modal);
    document.addEventListener('keydown', onKey);
    modal.querySelector(prefill.title ? 'textarea' : 'input[name=title]').focus();

    modal.addEventListener('click', function (ev) { if (ev.target.getAttribute('data-close')) { close(); } });
    modal.querySelector('form').addEventListener('submit', function (ev) {
      ev.preventDefault();
      var f = ev.target, E = f.elements, btn = f.querySelector('button[type=submit]'), msg = f.querySelector('.ev-msg');
      btn.disabled = true; btn.textContent = 'Salvando…';
      U.api('POST', 'events', {
        client: E.client.value, type: E.type.value, title: E.title.value, description: E.description.value,
        expected: E.expected.value, at: E.at.value, important: E.important.checked
      }).then(function (res) {
        btn.classList.add('is-ok'); btn.textContent = '✓ Registrado';
        document.dispatchEvent(new CustomEvent('dmads:event', { detail: res.event }));
        setTimeout(close, 700);
      }).catch(function (e) {
        btn.disabled = false; btn.classList.add('is-err'); btn.textContent = '✗ Não salvou';
        msg.textContent = e.message; msg.className = 'ev-msg small neg';
        setTimeout(function () { btn.classList.remove('is-err'); btn.textContent = 'Salvar registro'; }, 2500);
      });
    });
  }

  document.addEventListener('click', function (ev) {
    var b = ev.target.closest ? ev.target.closest('[data-register]') : null;
    if (!b) { return; }
    ev.preventDefault();
    open({ client: b.getAttribute('data-client') || '', type: b.getAttribute('data-type') || '' });
  });

  window.DMADS_EVENTS = {
    open: open,
    fmtAt: fmtAt,
    typeLabel: function (k) { return TYPES[k] || k; },
    sourceLabel: function (k) { return SOURCES[k] || k; }
  };
}());
