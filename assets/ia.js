/* IAs (GPT, Gemini…) — chaves só de leitura. Usa window.DMADS e window.DMADS_UTIL. */
(function () {
  'use strict';

  var CFG = window.DMADS || {};
  var U = window.DMADS_UTIL;
  var host = document.getElementById('dmads-ia');
  if (!host || !U) { return; }
  var esc = U.esc;
  var S = { keys: (CFG.iaKeys || []).slice(), newKey: null, msg: '' };

  var fDT = new Intl.DateTimeFormat('pt-BR', { timeZone: CFG.tz || 'America/Sao_Paulo', day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
  function dt(s) { var t = s ? Date.parse(String(s).replace(' ', 'T') + 'Z') : NaN; return isNaN(t) ? '—' : fDT.format(new Date(t)).replace(',', ''); }
  function copyBtn(txt, label) { return '<button type="button" class="dm-btn dm-btn-light dm-btn-sm ia-copy" data-copy="' + esc(txt) + '">' + esc(label) + '</button>'; }

  function keyRow(k) {
    var st = k.active ? '<span class="dm-badge dm-badge-success">Ligada</span>' : '<span class="dm-badge dm-badge-light">Desligada</span>';
    var uso = k.last_used ? 'último uso ' + esc(dt(k.last_used)) : 'nunca usada';
    return '<tr><td class="dm-strong">' + esc(k.name) + '</td><td>…' + esc(k.hint) + '</td><td>' + st + '</td><td class="small">' + esc(dt(k.created_at)) + '</td><td class="small">' + uso + '</td>' +
      '<td class="num"><button type="button" class="dm-btn dm-btn-light dm-btn-sm ia-act" data-id="' + esc(k.id) + '" data-acao="' + (k.active ? 'desligar' : 'ligar') + '">' + (k.active ? 'Desligar' : 'Ligar') + '</button> ' +
      '<button type="button" class="dm-btn dm-btn-light dm-btn-sm ia-act" data-id="' + esc(k.id) + '" data-acao="apagar">Apagar</button></td></tr>';
  }

  function render() {
    var nk = S.newKey ? '<div class="dm-alert dm-alert-warning" style="margin-top:14px"><div><strong>Chave nova "' + esc(S.newKey.name) + '":</strong> copie agora, ela não aparece de novo.' +
      '<code class="vi-keycode">' + esc(S.newKey.key) + '</code>' + copyBtn(S.newKey.key, 'Copiar chave') +
      '<p class="small" style="margin:6px 0 0">No GPT: Ações → Autenticação → Chave de API → Personalizada, nome do cabeçalho <code>X-DMADS-IA</code>. Não mande esta chave em conversas.</p></div></div>' : '';
    var table = S.keys.length
      ? '<div class="table-wrap"><table class="dm-table"><thead><tr><th>Nome</th><th>Final</th><th>Situação</th><th>Criada</th><th>Uso</th><th></th></tr></thead><tbody>' + S.keys.map(keyRow).join('') + '</tbody></table></div>'
      : '<p class="muted">Nenhuma chave ainda.</p>';
    host.innerHTML =
      '<div class="kb-head"><div><h1 class="kb-h1">IAs</h1><p class="muted">Chaves só de leitura para o GPT, o Gemini e outras IAs analisarem as contas. Elas não alteram nada e não recebem nome, telefone ou endereço de clientes.</p></div></div>' +
      '<div class="dm-card vi-block"><div class="dm-card-body"><h5 class="vi-h">Chaves</h5>' + table +
      '<form class="ia-new bl-actions" style="margin-top:14px"><input class="dm-input" name="nome" placeholder="Nome da chave (ex.: GPT)" maxlength="40" required style="max-width:260px">' +
      '<button type="submit" class="dm-btn dm-btn-primary dm-btn-sm">Gerar chave</button><span class="small ia-msg">' + esc(S.msg) + '</span></form>' + nk + '</div></div>' +
      '<div class="dm-card vi-block"><div class="dm-card-body"><h5 class="vi-h">Ligar no GPT personalizado</h5>' +
      '<p class="small">Em <b>Configurar → Ações → Criar nova ação</b>, clique em <b>Importar do URL</b> e cole o endereço abaixo. Depois configure a autenticação com a chave.</p>' +
      '<p><code class="vi-keycode">' + esc(CFG.iaOpenapi || '') + '</code> ' + copyBtn(CFG.iaOpenapi || '', 'Copiar endereço') + '</p>' +
      '<p class="small muted">Consultas disponíveis: contas, resumo, ranking (campanha, grupo, termo, canal), semanas e histórico de alterações. Limite: ' + (CFG.iaLimit || 300) + ' consultas por hora por chave.</p></div></div>';
  }

  host.addEventListener('click', function (ev) {
    var b = ev.target.closest('.ia-copy');
    if (b) {
      var txt = b.getAttribute('data-copy');
      var done = function () { b.textContent = '✓ Copiado'; b.classList.add('is-ok'); };
      if (navigator.clipboard) { navigator.clipboard.writeText(txt).then(done); } else { done(); }
      return;
    }
    b = ev.target.closest('.ia-act');
    if (b) {
      var acao = b.getAttribute('data-acao');
      if ((acao === 'apagar' || acao === 'desligar') && b.getAttribute('data-confirm') !== '1') {
        b.setAttribute('data-confirm', '1'); b.textContent = acao === 'apagar' ? 'Confirmar: apagar' : 'Confirmar: desligar'; return;
      }
      b.disabled = true;
      U.api('POST', 'ia/chaves', { id: b.getAttribute('data-id'), acao: acao }).then(function (list) {
        S.keys = list; S.msg = ''; render();
      }).catch(function (e) { b.disabled = false; b.textContent = e.message; });
    }
  });
  host.addEventListener('submit', function (ev) {
    var f = ev.target.closest('.ia-new');
    if (!f) { return; }
    ev.preventDefault();
    var nome = f.elements.nome.value.trim();
    f.querySelector('button').disabled = true;
    U.api('POST', 'ia/chaves', { nome: nome }).then(function (j) {
      S.keys = j.keys; S.newKey = { name: nome, key: j.key }; S.msg = ''; render();
    }).catch(function (e) { S.msg = e.message; render(); });
  });

  render();
})();
