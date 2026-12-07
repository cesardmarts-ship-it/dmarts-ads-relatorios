/* Cliques dos sites — DM Arts. Usa window.DMADS (dados) e window.DMADS_UTIL (esc, api, fmt). */
(function () {
  'use strict';

  var CFG = window.DMADS || {};
  var U = window.DMADS_UTIL;
  var host = document.getElementById('dmads-cliques');
  if (!host || !U) { return; }
  var esc = U.esc;
  var sites = (CFG.tagSites || []).slice();
  var openCfg = null;

  var ORIGIN = { google_ads: 'Google Ads', utm: 'Outra campanha (UTM)', busca_organica: 'Busca orgânica', outro_site: 'Outro site', direto: 'Direto', '(não informado)': '(não informado)' };
  var TYPE = { whatsapp: 'WhatsApp', phone: 'Telefone', email: 'E-mail', form: 'Formulário' };

  function dt(s) { var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}:\d{2})/.exec(s || ''); return m ? m[3] + '/' + m[2] + ' ' + m[4] : '—'; }
  function ddmm(s) { return s ? s.slice(8, 10) + '/' + s.slice(5, 7) : ''; }
  function pct(a, b) { return b ? Math.round(100 * a / b) + '%' : '—'; }
  function phoneFmt(d) {
    var n = String(d || '').replace(/^55/, '');
    if (n.length === 11) { return '(' + n.slice(0, 2) + ') ' + n.slice(2, 7) + '-' + n.slice(7); }
    if (n.length === 10) { return '(' + n.slice(0, 2) + ') ' + n.slice(2, 6) + '-' + n.slice(6); }
    return d;
  }

  function stat(label, value, style, note) {
    return '<div class="dm-card dm-card-body"><div class="dm-stat"><div class="dm-stat-icon" style="' + style + '"><svg class="dm-i" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 3v3M3 9h3M5 5l2 2M12 12l8 3-3 2-2 3z"/></svg></div><div><p class="dm-stat-label">' + esc(label) + '</p><p class="dm-stat-value">' + value + '</p><div class="dm-stat-delta">' + (note || '') + '</div></div></div></div>';
  }

  // Conversões do Google (relatório mais recente) nos mesmos dias que temos de cliques.
  function googleConv(client, days) {
    var list = (CFG.googleDaily || {})[client] || [];
    var have = {}, sum = 0, n = 0;
    days.forEach(function (d) { have[d.date] = 1; });
    list.forEach(function (x) { if (have[x.date]) { sum += Number(x.conversions) || 0; n++; } });
    return n ? { sum: sum, days: n } : null;
  }

  function bars(daily) {
    var max = 1;
    daily.forEach(function (d) { if (d.total > max) { max = d.total; } });
    var w = 100 / daily.length;
    var rects = daily.map(function (d, i) {
      var h1 = 100 * d.total / max, h2 = 100 * d.ads / max;
      return '<rect x="' + (i * w + w * 0.15) + '" y="' + (100 - h1) + '" width="' + (w * 0.7) + '" height="' + h1 + '" fill="var(--surface-3, #dfe3ea)"><title>' + ddmm(d.date) + ': ' + d.total + ' contatos, ' + d.ads + ' do Google Ads</title></rect>' +
        '<rect x="' + (i * w + w * 0.15) + '" y="' + (100 - h2) + '" width="' + (w * 0.7) + '" height="' + h2 + '" fill="var(--brand-navy, #13294b)"></rect>';
    }).join('');
    return '<svg viewBox="0 0 100 100" preserveAspectRatio="none" style="width:100%;height:110px;display:block" role="img" aria-label="Contatos por dia">' + rects + '</svg>' +
      '<div class="small muted" style="display:flex;justify-content:space-between"><span>' + ddmm(daily[0].date) + '</span><span><b style="color:var(--brand-navy)">■</b> do Google Ads · <b style="color:#c9ced8">■</b> outras origens</span><span>' + ddmm(daily[daily.length - 1].date) + '</span></div>';
  }

  function table(title, rows, nameFn, adsOnly) {
    if (!rows || !rows.length) { return ''; }
    return '<div><h6 style="margin:14px 0 6px">' + esc(title) + '</h6><div class="table-wrap"><table class="dm-table"><thead><tr><th></th><th class="num">' + (adsOnly ? 'Do Google Ads' : 'Total') + '</th>' + (adsOnly ? '' : '<th class="num">Do Google Ads</th>') + '</tr></thead><tbody>' +
      rows.map(function (r) {
        return '<tr><td>' + esc(nameFn ? nameFn(r.name) : r.name) + '</td><td class="num">' + r.total + '</td>' + (adsOnly ? '' : '<td class="num">' + r.ads + '</td>') + '</tr>';
      }).join('') + '</tbody></table></div></div>';
  }

  function cfgForm(s) {
    var labels = Object.keys(s.labels || {}).map(function (k) { return phoneFmt(k) + ' = ' + s.labels[k]; }).join('\n');
    var wa = (s.wa_numbers || []).map(phoneFmt).join('\n');
    return '<form class="bl-form cl-form" data-slug="' + esc(s.slug) + '" style="margin-top:12px">' +
      '<div class="bl-grid">' +
      '<label>Cliente<input class="dm-input" name="client" value="' + esc(s.client) + '" list="dmads-clients" required></label>' +
      '<label>Domínio(s) do site<input class="dm-input" name="domains" value="' + esc((s.domains || []).join(', ')) + '" placeholder="meusite.com.br"><span class="small muted">Só cliques vindos daqui são aceitos.</span></label>' +
      '<label>Planilha (link ou ID)<input class="dm-input" name="sheet_id" value="' + esc(s.sheet_id || '') + '"></label>' +
      '<label>DDD padrão<input class="dm-input" name="ddd" value="' + esc(s.ddd || '11') + '" maxlength="2"></label>' +
      '</div>' +
      '<div class="bl-grid">' +
      '<label>Nome de cada número (um por linha)<textarea class="dm-input" name="labels" rows="4" placeholder="(11) 95729-6864 = Nora&#10;(11) 99408-5209 = Filho">' + esc(labels) + '</textarea><span class="small muted">Aparece no painel e na planilha, para saber quem recebeu o contato.</span></label>' +
      '<label>Números que são WhatsApp (um por linha)<textarea class="dm-input" name="wa_numbers" rows="4">' + esc(wa) + '</textarea><span class="small muted">Usado quando a tag transforma número escrito em link.</span></label>' +
      '</div>' +
      '<label class="bl-check"><input type="checkbox" name="linkify"' + (s.linkify ? ' checked' : '') + '> Transformar números escritos como texto em links (WhatsApp ou telefone)</label>' +
      '<label class="bl-check"><input type="checkbox" name="enabled"' + (s.enabled !== false ? ' checked' : '') + '> Receber cliques deste site</label>' +
      '<div class="bl-actions"><button class="dm-btn dm-btn-primary dm-btn-sm" type="submit">Salvar</button><button class="dm-btn dm-btn-light dm-btn-sm cl-close" type="button">Fechar</button>' +
      '<span class="nav-spacer"></span><button type="button" class="bl-link cl-del" data-slug="' + esc(s.slug) + '">Remover site</button></div></form>';
  }

  function siteCard(s) {
    var sm = s.summary || {};
    var daily = sm.daily || [];
    // Compara só os dias desde que a tag começou a enviar (e só depois de 7 dias de dados).
    var firstIdx = -1;
    daily.forEach(function (d, i) { if (firstIdx < 0 && d.total > 0) { firstIdx = i; } });
    var win = firstIdx >= 0 ? daily.slice(Math.max(firstIdx, daily.length - 14)) : [];
    var g = win.length >= 7 ? googleConv(s.client, win) : null;
    var ads14 = 0;
    win.forEach(function (d) { ads14 += d.ads; });
    var status;
    if (!s.domains || !s.domains.length) {
      status = '<span class="dm-badge dm-badge-warning">Falta o domínio</span>';
    } else if (!sm.last_at) {
      status = '<span class="dm-badge dm-badge-light">Aguardando o primeiro clique</span>';
    } else {
      var age = (Date.now() - new Date(sm.last_at.replace(' ', 'T')).getTime()) / 864e5;
      status = age > 3 ? '<span class="dm-badge dm-badge-warning">Sem cliques há ' + Math.floor(age) + ' dias</span>' : '<span class="dm-badge dm-badge-success">Recebendo</span>';
    }
    var gap = '';
    if (!g && sm.last_at) {
      gap = '<p class="small muted" style="margin:10px 0">A comparação com as conversões do Google Ads aparece depois de 7 dias de cliques (' + win.length + ' até agora).</p>';
    }
    if (g && sm.last_at) {
      gap = '<div class="dm-alert dm-alert-info" style="margin:12px 0"><div><strong>Google Ads × cliques reais (últimos ' + g.days + ' dias do relatório):</strong> o Google registrou <b>' + U.fmt(g.sum, 0) + '</b> conversões; a tag contou <b>' + ads14 + '</b> contatos vindos de anúncios' +
        (ads14 ? ' — o Google enxergou ' + pct(g.sum, ads14) + '.' : '.') + ' <span class="small muted">Conversões do Google podem incluir ligações direto do anúncio, que não passam pelo site.</span></div></div>';
    }
    var susp = (sm.suspicious || []).length ? '<div class="dm-alert dm-alert-warning" style="margin:12px 0"><div><strong>Cliques repetidos do mesmo IP:</strong> ' +
      sm.suspicious.map(function (x) { return ddmm(x.date) + ' · IP ' + esc(x.ip) + '… · ' + x.clicks + ' cliques (' + x.ads + ' do Google Ads)'; }).join('; ') +
      '. <span class="small muted">5 ou mais contatos do mesmo IP no mesmo dia podem ser concorrente ou clique inválido.</span></div></div>' : '';

    return '<div class="dm-card" style="margin-top:22px"><div class="dm-card-body">' +
      '<div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;align-items:flex-start">' +
      '<div><h4 style="margin:0">' + esc(s.client || s.slug) + ' ' + status + '</h4><p class="small muted" style="margin:4px 0 0">' + esc((s.domains || []).join(', ') || 'sem domínio') +
      (sm.last_at ? ' · último clique ' + esc(dt(sm.last_at)) : '') +
      (s.sheet_url ? ' · <a href="' + esc(s.sheet_url) + '" target="_blank" rel="noopener">abrir planilha</a>' : ' · <b class="warn">sem planilha</b>') +
      (sm.pending_sync ? ' · ' + sm.pending_sync + ' aguardando ir para a planilha' : '') + '</p></div>' +
      '<div><button class="dm-btn dm-btn-light dm-btn-sm cl-open" data-slug="' + esc(s.slug) + '" type="button">Configurar</button></div></div>' +
      (openCfg === s.slug ? cfgForm(s) : '') +
      '<div class="dm-grid stats">' +
      stat('Contatos (30 dias)', String(sm.total || 0), 'background:var(--brand-navy);color:var(--brand-yellow)', (sm.visitors || 0) + ' visitantes diferentes') +
      stat('Vindos do Google Ads', String(sm.from_ads || 0), 'background:var(--info-subtle);color:var(--info-text)', pct(sm.from_ads || 0, sm.total || 0) + ' do total') +
      stat('WhatsApp', String(((sm.by_type || []).filter(function (x) { return x.name === 'whatsapp'; })[0] || { total: 0 }).total), 'background:var(--success-subtle);color:var(--success-text)', '') +
      stat('Telefone', String(((sm.by_type || []).filter(function (x) { return x.name === 'phone'; })[0] || { total: 0 }).total), 'background:var(--warning-subtle);color:var(--warning-text)', '') +
      '</div>' + gap + susp +
      (daily.length && sm.total ? bars(daily) : '<p class="muted">Nenhum clique registrado ainda.</p>') +
      '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:12px 24px;margin-top:6px;align-items:start">' +
      table('Por número', sm.by_number) +
      table('Por origem', sm.by_origin, function (n) { return ORIGIN[n] || n; }) +
      table('Campanha (Google Ads)', sm.by_campaign, null, true) +
      table('Grupo de anúncios', sm.by_adgroup, null, true) +
      table('Palavra (Google Ads)', sm.by_term, null, true) +
      table('Página do clique', sm.by_page) +
      table('Dispositivo', sm.by_device, function (n) { return { mobile: 'Celular', desktop: 'Computador', tablet: 'Tablet' }[n] || n; }) +
      '</div>' +
      '<details style="margin-top:16px"><summary><b>Código para instalar no site</b></summary>' +
      '<p class="small muted">Cole esta linha uma vez, antes de <code>&lt;/head&gt;</code>, em todas as páginas do site (no cabeçalho comum do PHP). Não interfere no código que já envia e-mail.</p>' +
      '<textarea class="dm-input" readonly rows="2" style="width:100%;font-family:monospace;font-size:12px">' + esc(s.snippet) + '</textarea>' +
      '<button class="dm-btn dm-btn-light dm-btn-sm cl-copy" type="button" style="margin-top:6px">Copiar</button></details>' +
      '</div></div>';
  }

  function render() {
    var total = 0, ads = 0, live = 0;
    sites.forEach(function (s) { total += (s.summary || {}).total || 0; ads += (s.summary || {}).from_ads || 0; if ((s.summary || {}).last_at) { live++; } });
    var bridge = CFG.bridgeAt ? 'Última cópia para as planilhas: ' + esc(dt(CFG.bridgeAt)) + (CFG.bridgeError ? ' · <b class="neg">' + esc(CFG.bridgeError) + '</b>' : '') : '<b class="warn">A ponte das planilhas ainda não rodou</b> — instale o Apps Script abaixo.';
    host.innerHTML =
      '<div class="kb-head"><div><h1 class="kb-h1">Cliques dos sites</h1><p class="muted">Contatos reais (WhatsApp, telefone, e-mail e formulário) medidos pela tag DM Arts em cada site, com a origem do visitante. O registro oficial fica na planilha de cada cliente; aqui ficam os últimos ' + 180 + ' dias.</p><p class="small muted" style="margin-top:6px">' + bridge + '</p></div></div>' +
      '<datalist id="dmads-clients">' + (CFG.clients || []).map(function (c) { return '<option value="' + esc(c) + '">'; }).join('') + '</datalist>' +
      '<div class="dm-grid stats">' +
      stat('Sites com a tag funcionando', live + ' de ' + sites.length, 'background:var(--brand-navy);color:var(--brand-yellow)', '') +
      stat('Contatos em 30 dias', String(total), 'background:var(--info-subtle);color:var(--info-text)', '') +
      stat('Vindos do Google Ads', String(ads), 'background:var(--success-subtle);color:var(--success-text)', pct(ads, total)) +
      '</div>' +
      sites.map(siteCard).join('') +
      '<div class="dm-card" style="margin-top:22px"><div class="dm-card-body"><h5 style="margin-top:0">Adicionar site</h5>' +
      '<form class="bl-form cl-new"><div class="bl-grid"><label>Cliente<input class="dm-input" name="client" list="dmads-clients" required></label><label>Domínio<input class="dm-input" name="domains" placeholder="meusite.com.br" required></label></div>' +
      '<div class="bl-actions"><button class="dm-btn dm-btn-primary dm-btn-sm" type="submit">Adicionar</button></div></form></div></div>' +
      '<div class="dm-card" style="margin-top:22px"><div class="dm-card-body"><details><summary><b>Ponte para as planilhas (Apps Script — instalar uma vez)</b></summary>' +
      '<ol class="small"><li>Abra <a href="https://script.google.com" target="_blank" rel="noopener">script.google.com</a> com a conta cesar.dmarts@gmail.com → <b>Novo projeto</b>.</li><li>Apague tudo, cole o código abaixo e salve com o nome "DM Arts - Ponte dos cliques".</li><li>No topo, escolha a função <b>instalar</b> e clique em <b>Executar</b>. Autorize com a sua conta.</li></ol>' +
      '<p class="small muted">O código já leva o endereço do painel e a chave de acesso. Não cole essa chave em nenhum outro lugar.</p>' +
      '<textarea class="dm-input" readonly rows="10" style="width:100%;font-family:monospace;font-size:12px" id="cl-bridge">' + esc(CFG.bridgeCode || '') + '</textarea>' +
      '<div class="bl-actions"><button class="dm-btn dm-btn-light dm-btn-sm cl-copy-bridge" type="button">Copiar código</button><span class="nav-spacer"></span><button class="bl-link cl-regen" type="button">Gerar chave nova (a ponte antiga para de funcionar)</button></div>' +
      '</details></div></div>';
  }

  function refresh() {
    return U.api('GET', 'tag-sites').then(function (list) { sites = list; render(); });
  }

  host.addEventListener('click', function (ev) {
    var t = ev.target;
    if (t.closest('.cl-open')) { var sl = t.closest('.cl-open').getAttribute('data-slug'); openCfg = openCfg === sl ? null : sl; render(); return; }
    if (t.closest('.cl-close')) { openCfg = null; render(); return; }
    if (t.closest('.cl-copy')) {
      var ta = t.closest('details').querySelector('textarea'); ta.select();
      try { navigator.clipboard.writeText(ta.value); } catch (e) { document.execCommand('copy'); }
      t.textContent = 'Copiado ✓'; return;
    }
    if (t.closest('.cl-copy-bridge')) {
      var tb = document.getElementById('cl-bridge'); tb.select();
      try { navigator.clipboard.writeText(tb.value); } catch (e2) { document.execCommand('copy'); }
      t.textContent = 'Copiado ✓'; return;
    }
    if (t.closest('.cl-del')) {
      var slug = t.closest('.cl-del').getAttribute('data-slug');
      if (t.getAttribute('data-confirm') !== '1') { t.setAttribute('data-confirm', '1'); t.textContent = 'Clique de novo para remover (a planilha não é apagada)'; return; }
      U.api('POST', 'tag-sites', { slug: slug, delete: true }).then(function () { openCfg = null; return refresh(); }).catch(function (e) { t.textContent = e.message; });
      return;
    }
    if (t.closest('.cl-regen')) {
      if (t.getAttribute('data-confirm') !== '1') { t.setAttribute('data-confirm', '1'); t.textContent = 'Clique de novo para confirmar: será preciso colar o código novo no Apps Script'; return; }
      U.api('POST', 'tag-token', {}).then(function (r) { CFG.bridgeCode = r.bridgeCode; render(); }).catch(function (e) { t.textContent = e.message; });
    }
  });

  host.addEventListener('submit', function (ev) {
    var f = ev.target;
    ev.preventDefault();
    var btn = f.querySelector('button[type=submit]');
    var data = {};
    if (f.classList.contains('cl-new')) {
      data = { client: f.client.value, domains: f.domains.value, linkify: false };
    } else if (f.classList.contains('cl-form')) {
      data = {
        slug: f.getAttribute('data-slug'), client: f.client.value, domains: f.domains.value, sheet_id: f.sheet_id.value,
        ddd: f.ddd.value, labels: f.labels.value, wa_numbers: f.wa_numbers.value, linkify: f.linkify.checked, enabled: f.enabled.checked
      };
    } else { return; }
    btn.disabled = true; btn.textContent = 'Salvando…';
    U.api('POST', 'tag-sites', data).then(function (r) { if (f.classList.contains('cl-new')) { openCfg = r.slug; } return refresh(); })
      .catch(function (e) { btn.disabled = false; btn.textContent = 'Erro: ' + e.message + ' — tentar de novo'; });
  });

  render();
}());
