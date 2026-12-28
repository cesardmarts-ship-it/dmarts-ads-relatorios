/* Pausas por conta: pausar/reativar agora, agendar pausa e retorno, e (opcional) aplicar no Google Ads. */
(function () {
  'use strict';

  var CFG = window.DMADS || {};
  var U = window.DMADS_UTIL;
  var host = document.getElementById('dmads-pausas');
  if (!host || !U) { return; }
  var esc = U.esc;
  var S = { list: (CFG.pauseAccounts || []).slice(), open: {}, edit: {}, msg: {} };

  function br(dt) { return dt ? dt.slice(8, 10) + '/' + dt.slice(5, 7) + '/' + dt.slice(0, 4) + ' ' + dt.slice(11, 16) : ''; }
  function badge(a) {
    if (a.status === 'pausada') { return '<span class="dm-badge dm-badge-warning big">⏸ ' + esc(a.label) + '</span>'; }
    if (a.status === 'agendada') { return '<span class="dm-badge dm-badge-info big">🕒 ' + esc(a.label) + '</span>'; }
    return '<span class="dm-badge dm-badge-success big">Ativa</span>';
  }
  function adsLine(a) {
    if (!a.ads_sync) { return '<p class="small muted">Desligado: a pausa vale só no painel (sem alertas). As campanhas no Google Ads continuam como você deixou.</p>'; }
    var s = a.script || {}, out = [];
    if (!s.pausa) {
      out.push('<span class="dm-badge dm-badge-danger">Script desatualizado</span> O script "Alerta de saldo" desta conta ainda não é a versão 2. ' +
        '<a href="' + esc(CFG.saldosUrl || '#') + '">Copie o script novo na tela Saldos</a> e cole no Google Ads desta conta.' + (s.visto ? ' Último contato: ' + esc(br(s.visto)) + '.' : ' Nunca falou com o painel.'));
    } else {
      out.push('<span class="dm-badge dm-badge-success">Script v' + s.versao + ' ok</span> último contato ' + esc(br(s.visto)) + '. Ele roda de hora em hora: a pausa e o retorno acontecem até 1 hora depois do horário marcado.');
    }
    var ad = a.ads || {};
    if (ad.estado) { out.push('Google Ads: ' + (ad.estado === 'pausadas' ? ad.n + ' campanha(s) pausada(s)' : ad.n + ' campanha(s) reativada(s)') + ' em ' + esc(br(ad.at)) + '.'); }
    if (ad.erro) { out.push('<span class="dm-badge dm-badge-danger">Erro</span> ' + esc(ad.erro) + (ad.erro_at ? ' (' + esc(br(ad.erro_at)) + ')' : '')); }
    return '<p class="small">' + out.join('<br>') + '</p>';
  }

  function findP(a, id) { return (a.agenda || []).filter(function (p) { return p.id === id; })[0] || null; }
  function agendaList(a) {
    var list = a.agenda || [];
    if (!list.length) { return ''; }
    return '<ul class="pz-agenda" style="list-style:none;margin:12px 0 0;padding:0;display:flex;flex-direction:column;gap:6px">' + list.map(function (p) {
      var now = p.id === a.atual && a.status === 'pausada';
      return '<li style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;padding:8px 10px;border:1px solid var(--line);border-radius:10px' + (now ? ';background:var(--warning-subtle)' : '') + '">' +
        '<span class="small">' + (now ? '<b>⏸ Agora</b>' : '🕒') + ' <b>' + esc(br(p.inicio)) + '</b> → ' + (p.fim ? '<b>' + esc(br(p.fim)) + '</b>' : '<i>sem data de retorno</i>') + (p.motivo ? ' · ' + esc(p.motivo) : '') + '</span>' +
        '<span style="margin-left:auto;display:flex;gap:6px">' +
        (now ? '<button type="button" class="dm-btn dm-btn-primary dm-btn-sm pz-act" data-acao="reativar">▶ Reativar agora</button>' : '') +
        '<button type="button" class="dm-btn dm-btn-light dm-btn-sm pz-open" data-f="agendar" data-id="' + esc(p.id) + '">' + (now ? 'Mudar retorno' : 'Alterar') + '</button>' +
        (now ? '' : '<button type="button" class="dm-btn dm-btn-light dm-btn-sm pz-act" data-acao="cancelar" data-id="' + esc(p.id) + '">Cancelar</button>') +
        '</span></li>';
    }).join('') + '</ul>';
  }

  function card(a) {
    var cid = a.cid, open = S.open[cid] || '', editId = S.edit[cid] || '';
    var btns = (a.status === 'pausada' ? '' : '<button type="button" class="dm-btn dm-btn-light dm-btn-sm pz-open" data-f="pausar">⏸ Pausar agora</button> ') +
      '<button type="button" class="dm-btn dm-btn-light dm-btn-sm pz-open" data-f="agendar">🕒 ' + ((a.agenda || []).length ? 'Agendar outra pausa' : 'Agendar pausa') + '</button>';
    var form = '';
    if (open) {
      var e = editId ? findP(a, editId) : null;
      var ini = e && e.inicio ? e.inicio.replace(' ', 'T') : '', fim = e && e.fim ? e.fim.replace(' ', 'T') : '';
      form = '<form class="pz-form bl-actions" data-acao="' + (open === 'pausar' ? 'pausar' : 'agendar') + '" data-id="' + esc(editId) + '" style="margin-top:10px;flex-wrap:wrap;gap:8px">' +
        '<p class="small" style="flex-basis:100%;margin:0"><b>' + (open === 'pausar' ? 'Pausar agora' : (e ? 'Alterar pausa' : 'Nova pausa')) + '</b></p>' +
        (open === 'agendar' ? '<label class="small">Pausa começa<br><input class="dm-input" type="datetime-local" name="inicio" value="' + esc(ini) + '" required></label>' : '') +
        '<label class="small">Retorno (opcional)<br><input class="dm-input" type="datetime-local" name="fim" value="' + esc(fim) + '"></label>' +
        '<label class="small" style="flex:1;min-width:200px">Motivo (opcional)<br><input class="dm-input" name="motivo" maxlength="120" value="' + esc(e ? e.motivo : '') + '" placeholder="ex.: Natal, Ano Novo"></label>' +
        '<div style="align-self:flex-end"><button type="submit" class="dm-btn dm-btn-primary dm-btn-sm">' + (open === 'pausar' ? 'Pausar agora' : 'Salvar') + '</button> ' +
        '<button type="button" class="dm-btn dm-btn-light dm-btn-sm pz-close">Cancelar</button></div>' +
        (open === 'agendar' ? '<p class="small muted" style="flex-basis:100%;margin:0">O script roda de hora em hora: para estar parado à meia-noite, comece às 23:00 do dia anterior.</p>' : '') + '</form>';
    }
    var log = (a.log || []).slice(0, 4).map(function (l) { return '<li>' + esc(br(l.at)) + ' · ' + esc(l.what) + (l.user ? ' <span class="muted">(' + esc(l.user) + ')</span>' : '') + '</li>'; }).join('');
    return '<div class="dm-card vi-block pz-card" data-cid="' + esc(cid) + '"><div class="dm-card-body">' +
      '<div class="client-head"><div><h5 class="vi-h" style="margin:0">' + esc(a.client) + '</h5><p class="muted small" style="margin:2px 0 0">Conta ' + esc(a.account) + (a.motivo && a.status !== 'ativa' ? ' · ' + esc(a.motivo) : '') + '</p></div>' + badge(a) + '</div>' +
      agendaList(a) +
      '<div class="bl-actions" style="margin-top:10px">' + btns + ' <span class="small pz-msg">' + esc(S.msg[cid] || '') + '</span></div>' + form +
      '<label class="small" style="display:flex;gap:8px;align-items:center;margin-top:14px"><input type="checkbox" class="pz-sync"' + (a.ads_sync ? ' checked' : '') + '> <b>Pausar e reativar também no Google Ads</b></label>' + adsLine(a) +
      (log ? '<details class="small"><summary>Últimas mudanças</summary><ul>' + log + '</ul></details>' : '') +
      '</div></div>';
  }

  function render() {
    var paused = S.list.filter(function (a) { return a.status !== 'ativa'; }).length;
    host.innerHTML =
      '<div class="kb-head"><div><h1 class="kb-h1">Pausas</h1><p class="muted">Conta pausada não gera alerta (relatório, saldo e pendências) e aparece como "Pausada até …". ' +
      'Com "Pausar e reativar também no Google Ads" ligado, o script de hora em hora pausa as campanhas ativas e, no retorno, reativa só as que ele mesmo pausou (rótulo "' + esc(CFG.pauseLabel || 'DMADS pausa') + '").</p></div>' +
      '<span class="dm-badge dm-badge-light">' + paused + ' de ' + S.list.length + ' com pausa</span></div>' +
      (S.list.length ? S.list.map(card).join('') : '<p class="muted">Nenhuma conta conhecida ainda.</p>');
  }

  function replace(a) {
    S.list = S.list.map(function (x) { return x.cid === a.cid ? a : x; });
  }
  function send(cid, body, btn) {
    body.account = cid;
    if (btn) { btn.disabled = true; }
    return U.api('POST', 'pausas', body).then(function (a) {
      replace(a); S.open[cid] = ''; S.edit[cid] = ''; S.msg[cid] = '✓ Salvo'; render();
      setTimeout(function () { S.msg[cid] = ''; render(); }, 2500);
    }).catch(function (e) { S.msg[cid] = '✗ ' + e.message; if (btn) { btn.disabled = false; } render(); });
  }

  host.addEventListener('click', function (ev) {
    var cardEl = ev.target.closest('.pz-card');
    if (!cardEl) { return; }
    var cid = cardEl.getAttribute('data-cid'), b;
    if ((b = ev.target.closest('.pz-open'))) { S.open[cid] = b.getAttribute('data-f'); S.edit[cid] = b.getAttribute('data-id') || ''; render(); return; }
    if (ev.target.closest('.pz-close')) { S.open[cid] = ''; S.edit[cid] = ''; render(); return; }
    if ((b = ev.target.closest('.pz-act'))) {
      var acao = b.getAttribute('data-acao');
      if (b.getAttribute('data-confirm') !== '1') { b.setAttribute('data-confirm', '1'); b.textContent = 'Confirmar: ' + (acao === 'reativar' ? 'reativar' : 'cancelar'); return; }
      send(cid, { acao: acao, id: b.getAttribute('data-id') || '' }, b);
    }
  });
  host.addEventListener('change', function (ev) {
    var cb = ev.target.closest('.pz-sync');
    if (!cb) { return; }
    var cid = ev.target.closest('.pz-card').getAttribute('data-cid');
    send(cid, { acao: 'sync', ads_sync: cb.checked });
  });
  host.addEventListener('submit', function (ev) {
    var f = ev.target.closest('.pz-form');
    if (!f) { return; }
    ev.preventDefault();
    var cid = f.closest('.pz-card').getAttribute('data-cid');
    send(cid, {
      acao: f.getAttribute('data-acao'),
      id: f.getAttribute('data-id') || '',
      inicio: f.elements.inicio ? f.elements.inicio.value : '',
      fim: f.elements.fim.value,
      motivo: f.elements.motivo.value
    }, f.querySelector('button[type=submit]'));
  });

  render();
})();
