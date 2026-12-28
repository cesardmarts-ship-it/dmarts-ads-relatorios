/* Saldos das contas — DM Arts. Usa window.DMADS (dados) e window.DMADS_UTIL (esc, api, fmt). */
(function () {
  'use strict';

  var CFG = window.DMADS || {};
  var U = window.DMADS_UTIL;
  var host = document.getElementById('dmads-saldos');
  if (!host || !U) { return; }

  var esc = U.esc;
  var rows = (CFG.balances || []).slice();
  var open = { cid: null, panel: null };
  var LEVEL = { success: 'dm-badge-success', warning: 'dm-badge-warning', danger: 'dm-badge-danger', info: 'dm-badge-info', light: 'dm-badge-light' };

  function brl(v) { return v === null || v === undefined ? '—' : 'R$ ' + U.fmt(v, 2); }
  function dt(s) { var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}:\d{2})/.exec(s || ''); return m ? m[3] + '/' + m[2] + ' ' + m[4] : '—'; }
  function nowLocal() {
    var d = new Date(), p = function (n) { return (n < 10 ? '0' : '') + n; };
    return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + 'T' + p(d.getHours()) + ':' + p(d.getMinutes());
  }
  var FORMAS = ['PIX', 'Boleto', 'Cartão', 'Transferência', 'Outro'];
  function formas(sel) { return '<option value="">Não informada</option>' + FORMAS.map(function (f) { return '<option' + (f === sel ? ' selected' : '') + '>' + f + '</option>'; }).join(''); }
  function byCid(cid) { for (var i = 0; i < rows.length; i++) { if (rows[i].cid === cid) { return rows[i]; } } return null; }
  function put(v) { for (var i = 0; i < rows.length; i++) { if (rows[i].cid === v.cid) { rows[i] = v; return; } } rows.push(v); rows.sort(function (a, b) { return a.name.localeCompare(b.name); }); }

  function stat(label, value, style, note) {
    return '<div class="dm-card dm-card-body"><div class="dm-stat"><div class="dm-stat-icon" style="' + style + '"><svg class="dm-i" viewBox="0 0 24 24" aria-hidden="true"><rect x="2.5" y="5" width="19" height="14" rx="2.5"/><path d="M2.5 10h19M7 15h3"/></svg></div><div><p class="dm-stat-label">' + esc(label) + '</p><p class="dm-stat-value">' + value + '</p><div class="dm-stat-delta">' + esc(note || '') + '</div></div></div></div>';
  }

  function readingCell(r) {
    if (!r.enabled) { return '<span class="muted">—</span>'; }
    if (!r.checked_at) { return '<span class="muted">Aguardando o script</span>'; }
    return esc(dt(r.checked_at)) + (r.stale ? '<div class="small neg">sem leitura há mais de 3 h</div>' : '');
  }

  function panel(r) {
    if (open.cid !== r.cid) { return ''; }
    var html = '';
    if (open.panel === 'ref') {
      html = '<form class="bl-form" data-form="ref" data-cid="' + r.cid + '">' +
        '<p class="small muted">Copie o valor de <b>Faturamento → Resumo</b> no Google Ads desta conta. As recargas anteriores a esta data deixam de contar, porque já estão no saldo.</p>' +
        '<div class="bl-grid"><label>Saldo atual (R$)<input class="dm-input" name="amount" inputmode="decimal" placeholder="1.250,00" required></label>' +
        '<label>Data e hora<input class="dm-input" type="datetime-local" name="at" value="' + nowLocal() + '" required></label></div>' +
        '<div class="bl-actions"><button class="dm-btn dm-btn-primary dm-btn-sm" type="submit">Salvar saldo</button><button class="dm-btn dm-btn-light dm-btn-sm bl-close" type="button">Cancelar</button></div></form>';
    } else if (open.panel === 'topup') {
      var list = (r.topups || []).map(function (t, i) {
        var counts = r.source === 'google' || !r.ref_at || t.at >= r.ref_at;
        return '<li>' + esc(dt(t.at)) + ' · <b>' + brl(t.amount) + '</b> · <select class="bl-forma" aria-label="Forma de pagamento" data-cid="' + r.cid + '" data-i="' + i + '">' + formas(t.method) + '</select>' + (t.gid ? ' · <span class="small muted">confirmado pelo Google</span>' : '') + (t.note ? ' · ' + esc(t.note) : '') + (counts ? '' : ' <span class="muted small">(antes do saldo informado)</span>') +
          ' <button type="button" class="bl-link bl-del-topup" data-cid="' + r.cid + '" data-i="' + i + '">remover</button></li>';
      }).join('');
      html = '<form class="bl-form" data-form="topup" data-cid="' + r.cid + '">' +
        '<p class="small muted">' + (r.source === 'google' ? 'Os créditos desta conta entram sozinhos, com data e valor. O Google não informa a forma de pagamento: confira ou troque na lista.' : 'Registre cada boleto ou PIX quando o valor entrar na conta.') + '</p>' +
        '<div class="bl-grid"><label>Valor (R$)<input class="dm-input" name="amount" inputmode="decimal" placeholder="500,00" required></label>' +
        '<label>Data e hora<input class="dm-input" type="datetime-local" name="at" value="' + nowLocal() + '" required></label>' +
        '<label>Forma de pagamento<select class="dm-input" name="method">' + formas(r.pay_method) + '</select></label>' +
        '<label>Observação<input class="dm-input" name="note" placeholder="opcional"></label></div>' +
        '<div class="bl-actions"><button class="dm-btn dm-btn-primary dm-btn-sm" type="submit">Registrar recarga</button><button class="dm-btn dm-btn-light dm-btn-sm bl-close" type="button">Fechar</button></div>' +
        (list ? '<ul class="bl-topups">' + list + '</ul>' : '') + '</form>';
    } else if (open.panel === 'cfg') {
      html = '<form class="bl-form" data-form="cfg" data-cid="' + r.cid + '">' +
        '<div class="bl-grid"><label>Nome do cliente<input class="dm-input" name="name" value="' + esc(r.name) + '" required></label>' +
        '<label>Mínimo de operação (R$)<input class="dm-input" name="min" inputmode="decimal" value="' + U.fmt(r.min, 2) + '"></label>' +
        '<label>Alertar também se durar menos de (dias)<input class="dm-input" name="min_days" inputmode="decimal" value="' + U.fmt(r.min_days, 0) + '"><span class="small muted">0 = não usar</span></label>' +
        '<label>E-mail específico (opcional)<input class="dm-input" type="email" name="email" value="' + esc(r.email) + '" placeholder="usa o e-mail geral"></label>' +
        '<label>Forma de pagamento habitual<select class="dm-input" name="pay_method">' + formas(r.pay_method) + '</select><span class="small muted">usada nos créditos que entram sozinhos</span></label></div>' +
        '<label class="bl-check"><input type="checkbox" name="enabled"' + (r.enabled ? ' checked' : '') + '> Monitorar esta conta</label>' +
        '<div class="bl-actions"><button class="dm-btn dm-btn-primary dm-btn-sm" type="submit">Salvar</button><button class="dm-btn dm-btn-light dm-btn-sm bl-close" type="button">Cancelar</button>' +
        '<span class="nav-spacer"></span><button type="button" class="bl-link bl-del-acc" data-cid="' + r.cid + '">Remover conta do monitoramento</button></div></form>';
    }
    return '<tr class="bl-detail"><td colspan="7">' + html + '</td></tr>';
  }

  function row(r) {
    var est = r.estimated === null ? '<span class="muted">—</span>' : '<b class="' + (r.status.level === 'danger' ? 'neg' : (r.status.level === 'warning' ? 'warn' : '')) + '">' + brl(r.estimated) + '</b>';
    var detail = r.source === 'google' ? '<div class="small muted">lido no Google Ads' + (r.topups && r.topups.length ? ' · último crédito ' + brl(r.topups[r.topups.length - 1].amount) + ' em ' + esc(dt(r.topups[r.topups.length - 1].at)) : '') + '</div>' : r.ref_at ? '<div class="small muted">informado ' + brl(r.ref_balance) + ' em ' + esc(dt(r.ref_at)) + (r.topups_since ? ' · + ' + brl(r.topups_since) + ' recargas' : '') + (r.cost_since_ref ? ' · − ' + brl(r.cost_since_ref) + ' gastos' : '') + '</div>' : '';
    // Badge da origem do saldo (GIO / Google / Estimado).
    var srcTag = '';
    if (r.gio_connected) {
      srcTag = ' <span class="dm-badge dm-badge-success bl-src-badge" title="Saldo sincronizado da GIO Brain' + (r.google_at ? ' · atualizado ' + esc(dt(r.google_at)) : '') + '">🔗 GIO</span>';
    } else if (r.source === 'google') {
      srcTag = ' <span class="dm-badge dm-badge-info bl-src-badge" title="Saldo lido pelo script do Google Ads">Google</span>';
    } else if (r.ref_balance !== null) {
      srcTag = ' <span class="dm-badge dm-badge-light bl-src-badge" title="Saldo estimado: informado + recargas − gastos">Estimado</span>';
    }
    return '<tr class="bl-row" data-cid="' + r.cid + '">' +
      '<td class="dm-strong">' + esc(r.name || '(sem nome)') + srcTag + '<div class="small muted">' + esc(r.account) + '</div></td>' +
      '<td class="num">' + est + detail + '</td>' +
      '<td class="num">' + brl(r.min) + '</td>' +
      '<td class="num">' + (r.avg_daily ? brl(r.avg_daily) + '/dia' : '—') + (r.days_left === null ? '' : '<div class="small muted">dura ~' + U.fmt(r.days_left, 1) + ' dia(s)</div>') + '</td>' +
      '<td>' + readingCell(r) + '</td>' +
      '<td><span class="dm-badge ' + (LEVEL[r.status.level] || 'dm-badge-light') + '">' + esc(r.status.label) + '</span></td>' +
      '<td class="bl-btns"><button type="button" class="bl-btn bl-btn-main" data-open="ref" data-cid="' + r.cid + '">Saldo atual</button>' +
      '<button type="button" class="bl-btn" data-open="topup" data-cid="' + r.cid + '">Recarga</button>' +
      '<button type="button" class="bl-btn" data-open="cfg" data-cid="' + r.cid + '">Configurar</button></td>' +
      '</tr>' + panel(r);
  }

  function render() {
    var on = rows.filter(function (r) { return r.enabled; });
    var low = on.filter(function (r) { return r.status.level === 'warning'; }).length;
    var zero = on.filter(function (r) { return r.status.level === 'danger'; }).length;
    var noref = on.filter(function (r) { return r.estimated === null; }).length;
    host.innerHTML =
      '<div class="kb-head"><div><h1 class="kb-h1">Saldos das contas</h1><p class="muted">Nas contas marcadas como <b>lido no Google Ads</b>, o saldo e os créditos vêm direto do Google, de hora em hora. Nas demais, o valor é estimado: saldo informado + recargas registradas − custo desde então.</p></div></div>' +
      '<div class="dm-grid stats">' +
      stat('Contas monitoradas', String(on.length), 'background:var(--brand-navy);color:var(--brand-yellow)', rows.length > on.length ? (rows.length - on.length) + ' desligada(s)' : '') +
      stat('Abaixo do mínimo', String(low), 'background:var(--warning-subtle);color:var(--warning-text)', '') +
      stat('Zeradas', String(zero), 'background:var(--danger-subtle);color:var(--danger-text)', '') +
      stat('Sem saldo informado', String(noref), 'background:var(--info-subtle);color:var(--info-text)', noref ? 'clique em "Saldo atual"' : '') +
      '</div>' +
      '<div class="dm-card"><div class="dm-card-body tight"><div class="table-wrap"><table class="dm-table bl-table"><thead><tr><th>Cliente</th><th class="num">Saldo</th><th class="num">Mínimo</th><th class="num">Ritmo</th><th>Última leitura</th><th>Situação</th><th></th></tr></thead><tbody>' +
      (rows.length ? rows.map(row).join('') : '<tr><td colspan="7" class="muted">Nenhuma conta ainda. Adicione abaixo ou rode o script em uma conta: ela aparece aqui sozinha.</td></tr>') +
      '</tbody></table></div></div></div>' +
      '<p class="kb-status small muted" role="status" aria-live="polite"></p>' +
      '<div class="two bl-bottom">' +
      '<div class="dm-card"><div class="dm-card-header"><h6 class="dm-card-title">Script de alerta (o mesmo para todas as contas)</h6></div><div class="dm-card-body">' +
      '<ol class="bl-steps"><li>No Google Ads de cada conta: Ferramentas → Ações em massa → Scripts → <b>+</b>.</li><li>Apague tudo no editor e cole o código abaixo.</li><li>Clique em <b>Autorizar</b> e depois em <b>Executar</b>. A conta aparece na tabela.</li><li>Na lista de scripts, defina a frequência como <b>A cada hora</b>.</li></ol>' +
      '<textarea class="bl-code bl-code-script" readonly spellcheck="false">' + esc(CFG.scriptCode || '') + '</textarea>' +
      '<div class="bl-actions"><button type="button" class="dm-btn dm-btn-primary dm-btn-sm bl-copy" data-target=".bl-code-script">Copiar script</button><span class="nav-spacer"></span><button type="button" class="bl-link bl-token">Gerar novo token</button></div>' +
      '<p class="small muted">O script tem um token que só permite ler a configuração de saldo e enviar o custo medido. Se gerar um token novo, cole o script (e a ponte, se usar) de novo.</p></div></div>' +
      '<div class="dm-card"><div class="dm-card-header"><h6 class="dm-card-title">Configurações</h6></div><div class="dm-card-body">' +
      '<form class="bl-form bl-plain" data-form="settings"><label>E-mail que recebe os alertas<input class="dm-input" type="email" name="email" value="' + esc(CFG.alertEmail || '') + '" required></label>' +
      '<div class="bl-actions"><button class="dm-btn dm-btn-primary dm-btn-sm" type="submit">Salvar e-mail</button></div></form>' +
      '<p class="small muted">O alerta se repete no máximo uma vez por dia por conta, e sai de novo na hora se o saldo zerar.</p><hr class="bl-hr">' +
      waForm() + '<hr class="bl-hr">' +
      '<form class="bl-form bl-plain" data-form="add"><p class="s-title">Adicionar conta manualmente</p><div class="bl-grid"><label>ID da conta<input class="dm-input" name="cid" placeholder="123-456-7890" required></label><label>Nome do cliente<input class="dm-input" name="name" required></label></div>' +
      '<div class="bl-actions"><button class="dm-btn dm-btn-light dm-btn-sm" type="submit">Adicionar</button></div></form>' +
      '</div></div></div>' +
      '<div class="dm-card bl-bridge"><div class="dm-card-header"><h6 class="dm-card-title">Contas sem o script de saldo (ponte pela planilha)</h6></div><div class="dm-card-body">' +
      '<p class="small muted">Para contas em que só o cliente pode autorizar scripts novos. O script de exportação dessas contas grava o custo na aba <b>Saldo_Custos</b> da planilha, e esta ponte, instalada na <b>sua</b> conta Google, lê a aba de hora em hora e conversa com o painel.</p>' +
      '<ol class="bl-steps"><li>Abra <b>script.google.com</b> com a sua conta e clique em <b>Novo projeto</b>.</li><li>Apague tudo e cole o código abaixo. Em <b>PLANILHAS</b>, troque o texto pelo ID da planilha da conta (o trecho entre /d/ e /edit no endereço).</li><li>Salve, escolha a função <b>instalar</b> no topo e clique em <b>Executar</b>. Autorize com a sua conta.</li></ol>' +
      '<textarea class="bl-code bl-code-bridge" readonly spellcheck="false">' + esc(CFG.bridgeCode || '') + '</textarea>' +
      '<div class="bl-actions"><button type="button" class="dm-btn dm-btn-light dm-btn-sm bl-copy" data-target=".bl-code-bridge">Copiar ponte</button></div>' +
      '</div></div>';
  }

  function waForm() {
    var w = CFG.whatsapp || { mode: 'off' };
    function opt(v, l) { return '<option value="' + v + '"' + (w.mode === v ? ' selected' : '') + '>' + l + '</option>'; }
    return '<form class="bl-form bl-plain" data-form="wa"><p class="s-title">Alerta também pelo WhatsApp</p>' +
      '<label>Enviar por<select class="dm-input" name="mode">' + opt('off', 'Não enviar') + opt('evolution', 'Evolution API') + opt('webhook', 'Webhook (n8n ou outro)') + '</select></label>' +
      '<div class="bl-grid bl-wa-evolution"' + (w.mode === 'evolution' ? '' : ' hidden') + '>' +
      '<label>URL da Evolution API<input class="dm-input" name="url" value="' + esc(w.url || '') + '" placeholder="https://evo.seudominio.com.br"></label>' +
      '<label>Instância<input class="dm-input" name="instance" value="' + esc(w.instance || '') + '"></label>' +
      '<label>Chave (apikey)<input class="dm-input" type="password" name="key" autocomplete="off" placeholder="' + (w.has_key ? 'salva — deixe em branco para manter' : '') + '"></label></div>' +
      '<div class="bl-grid bl-wa-webhook"' + (w.mode === 'webhook' ? '' : ' hidden') + '>' +
      '<label>URL do webhook<input class="dm-input" name="webhook" value="' + esc(w.webhook || '') + '" placeholder="https://…/webhook/…"></label>' +
      '<p class="small muted">O webhook recebe um POST em JSON com os campos number e text.</p></div>' +
      '<div class="bl-wa-number"' + (w.mode === 'off' ? ' hidden' : '') + '><label>Seu número de WhatsApp (com DDI e DDD)<input class="dm-input" name="number" value="' + esc(w.number || '') + '" placeholder="5511999998888"></label></div>' +
      '<div class="bl-actions"><button class="dm-btn dm-btn-primary dm-btn-sm" type="submit">Salvar WhatsApp</button>' +
      '<button class="dm-btn dm-btn-light dm-btn-sm bl-wa-test" type="button"' + (w.mode === 'off' ? ' hidden' : '') + '>Enviar teste</button></div></form>';
  }

  host.addEventListener('change', function (ev) {
    if (ev.target.classList.contains('bl-forma')) {
      var s = ev.target;
      U.api('POST', 'balances/' + s.getAttribute('data-cid') + '/topups/' + s.getAttribute('data-i') + '/forma', { method: s.value }).then(function (v) { put(v); status('Forma de pagamento salva.'); }).catch(fail);
      return;
    }
    if (ev.target.name !== 'mode') { return; }
    var f = ev.target.form, m = ev.target.value;
    f.querySelector('.bl-wa-evolution').hidden = m !== 'evolution';
    f.querySelector('.bl-wa-webhook').hidden = m !== 'webhook';
    f.querySelector('.bl-wa-number').hidden = m === 'off';
    f.querySelector('.bl-wa-test').hidden = true;
  });

  // Retorno visual no próprio botão: ✓ / ✗ por alguns segundos.
  function flash(btn, ok, label) {
    if (!btn) { return; }
    if (!btn.getAttribute('data-label')) { btn.setAttribute('data-label', btn.textContent); }
    btn.classList.remove('is-ok', 'is-err', 'is-busy');
    btn.classList.add(ok ? 'is-ok' : 'is-err');
    btn.textContent = (ok ? '✓ ' : '✗ ') + label;
    btn.disabled = false;
    clearTimeout(btn._t);
    btn._t = setTimeout(function () {
      if (!btn.isConnected) { return; }
      btn.classList.remove('is-ok', 'is-err');
      btn.textContent = btn.getAttribute('data-label');
    }, 2800);
  }
  function busy(btn, label) {
    if (!btn) { return; }
    if (!btn.getAttribute('data-label')) { btn.setAttribute('data-label', btn.textContent); }
    btn.classList.add('is-busy'); btn.disabled = true; btn.textContent = label || 'Salvando…';
  }
  function flashRow(cid) {
    var tr = host.querySelector('.bl-row[data-cid="' + cid + '"]');
    if (tr) { tr.classList.add('bl-flash'); setTimeout(function () { tr.classList.remove('bl-flash'); }, 2200); }
  }

  function status(msg, err) { var el = host.querySelector('.kb-status'); if (el) { el.textContent = msg || ''; el.className = 'kb-status small ' + (err ? 'neg' : 'muted'); } }
  function fail(e) { status(e.message, true); }

  host.addEventListener('click', function (ev) {
    var el = ev.target;
    var o = el.getAttribute && el.getAttribute('data-open');
    if (o) {
      var cid = el.getAttribute('data-cid');
      if (open.cid === cid && open.panel === o) { open = { cid: null, panel: null }; } else { open = { cid: cid, panel: o }; }
      render();
      var f = host.querySelector('.bl-detail input:not([type=hidden])'); if (f) { f.focus(); }
      return;
    }
    if (el.classList.contains('bl-close')) { open = { cid: null, panel: null }; render(); return; }
    if (el.classList.contains('bl-del-topup')) {
      U.api('DELETE', 'balances/' + el.getAttribute('data-cid') + '/topups/' + el.getAttribute('data-i')).then(function (v) { put(v); render(); status('Recarga removida.'); }).catch(fail);
      return;
    }
    if (el.classList.contains('bl-del-acc')) {
      if (el.getAttribute('data-confirm') !== '1') { el.setAttribute('data-confirm', '1'); el.textContent = 'Confirmar: remover esta conta'; return; }
      var c = el.getAttribute('data-cid');
      U.api('DELETE', 'balances/' + c).then(function () { rows = rows.filter(function (r) { return r.cid !== c; }); open = { cid: null, panel: null }; render(); status('Conta removida do monitoramento.'); }).catch(fail);
      return;
    }
    if (el.classList.contains('bl-wa-test')) {
      busy(el, 'Enviando…');
      U.api('POST', 'whatsapp/test').then(function () { flash(el, true, 'Enviado'); status('Mensagem de teste enviada. Confira no WhatsApp.'); })
        .catch(function (e) { flash(el, false, 'Falhou'); fail(e); });
      return;
    }
    if (el.classList.contains('bl-copy')) {
      var ta = host.querySelector(el.getAttribute('data-target') || '.bl-code');
      var done = function () { flash(el, true, 'Copiado'); };
      if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(ta.value).then(done, function () { ta.select(); document.execCommand('copy'); done(); }); }
      else { ta.select(); document.execCommand('copy'); done(); }
      return;
    }
    if (el.classList.contains('bl-token')) {
      if (el.getAttribute('data-confirm') !== '1') { el.setAttribute('data-confirm', '1'); el.textContent = 'Confirmar: os scripts atuais param de funcionar'; return; }
      U.api('POST', 'balance-settings', { regenerate_token: true }).then(function (res) { CFG.scriptCode = res.script; CFG.bridgeCode = res.bridge; render(); status('Token novo gerado. Cole o script de novo em todas as contas.'); }).catch(fail);
    }
  });

  host.addEventListener('submit', function (ev) {
    var f = ev.target; if (!f.classList.contains('bl-form')) { return; }
    ev.preventDefault();
    var kind = f.getAttribute('data-form'), cid = f.getAttribute('data-cid'), E = f.elements, req;
    if (kind === 'ref') { req = U.api('POST', 'balances/' + cid + '/reference', { amount: E.amount.value, at: E.at.value }); }
    else if (kind === 'topup') { req = U.api('POST', 'balances/' + cid + '/topups', { amount: E.amount.value, at: E.at.value, note: E.note.value, method: E.method.value }); }
    else if (kind === 'cfg') { req = U.api('POST', 'balances', { cid: cid, name: E.name.value, min: E.min.value, min_days: E.min_days.value, email: E.email.value, pay_method: E.pay_method.value, enabled: E.enabled.checked }); }
    else if (kind === 'add') { req = U.api('POST', 'balances', { cid: E.cid.value, name: E.name.value }); }
    else if (kind === 'wa') {
      var wb = f.querySelector('button[type=submit]'); busy(wb);
      U.api('POST', 'whatsapp', { mode: E.mode.value, url: E.url.value, instance: E.instance.value, key: E.key.value, webhook: E.webhook.value, number: E.number.value })
        .then(function (w) {
          CFG.whatsapp = w; E.key.value = ''; if (w.has_key) { E.key.placeholder = 'salva — deixe em branco para manter'; }
          f.querySelector('.bl-wa-test').hidden = w.mode === 'off';
          flash(wb, true, w.mode === 'off' ? 'Desligado' : 'Salvo');
          status(w.mode === 'off' ? 'WhatsApp desligado.' : 'WhatsApp salvo. Use "Enviar teste" para conferir.');
        }).catch(function (e) { flash(wb, false, 'Não salvou'); fail(e); });
      return;
    }
    else if (kind === 'settings') {
      var sb = f.querySelector('button[type=submit]'); busy(sb);
      U.api('POST', 'balance-settings', { email: E.email.value }).then(function (res) { CFG.alertEmail = res.email; flash(sb, true, 'Salvo'); status('E-mail de alerta salvo.'); })
        .catch(function (e) { flash(sb, false, 'Não salvou'); fail(e); });
      return;
    }
    var btn = f.querySelector('button[type=submit]'); busy(btn);
    req.then(function (v) {
      put(v);
      if (kind === 'topup') { open = { cid: v.cid, panel: 'topup' }; } else { open = { cid: null, panel: null }; }
      render();
      flashRow(v.cid);
      if (kind === 'topup') { flash(host.querySelector('form[data-form=topup] button[type=submit]'), true, 'Registrada'); }
      if (kind === 'add') { flash(host.querySelector('form[data-form=add] button[type=submit]'), true, 'Adicionada'); }
      status({ ref: 'Saldo salvo.', topup: 'Recarga registrada.', cfg: 'Configuração salva.', add: 'Conta adicionada.' }[kind]);
    }).catch(function (e) { flash(btn, false, 'Não salvou'); fail(e); });
  });

  render();
}());
