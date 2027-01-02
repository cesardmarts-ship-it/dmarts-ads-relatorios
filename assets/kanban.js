/* Kanban de otimizações — DM Arts. Usa window.DMADS (dados) e window.DMADS_UTIL (esc, api). */
(function () {
  'use strict';

  var CFG = window.DMADS || {};
  var U = window.DMADS_UTIL;
  var host = document.getElementById('dmads-kanban');
  if (!host || !U) { return; }

  var esc = U.esc;
  var COLS = CFG.columns || { todo: 'A fazer', doing: 'Em andamento', waiting: 'Aguardando cliente', done: 'Feito' };
  var COL_KEYS = Object.keys(COLS);
  var tasks = (CFG.tasks || []).slice();
  var filter = '';
  var PRIO = { 'alta': 'dm-badge-danger', 'média': 'dm-badge-warning', 'baixa': 'dm-badge-info' };
  var ORIGIN = { agente: 'Criado pelo agente', relatorio: 'Do relatório', manual: 'Manual' };

  function ddmmyy(iso) { var p = String(iso || '').split('-'); return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : ''; }

  function clientOptions(selected, withAll) {
    var names = (CFG.clients || []).slice();
    tasks.forEach(function (t) { if (t.client && names.indexOf(t.client) < 0) { names.push(t.client); } });
    names.sort();
    return (withAll ? '<option value="">Todos os clientes</option>' : '') + names.map(function (n) {
      return '<option value="' + esc(n) + '"' + (n === selected ? ' selected' : '') + '>' + esc(n) + '</option>';
    }).join('');
  }

  function card(t) {
    var moveOpts = COL_KEYS.map(function (k) {
      return '<option value="' + k + '"' + (k === t.status ? ' selected' : '') + '>' + esc(COLS[k]) + '</option>';
    }).join('');
    var meta = [];
    if (t.origin) { meta.push(esc(ORIGIN[t.origin] || t.origin) + (t.source_date ? ' de ' + ddmmyy(t.source_date) : '')); }
    if (t.status === 'done' && t.done_at) { meta.push('Concluído em ' + ddmmyy(t.done_at)); }
    return '<article class="kb-card" draggable="true" data-id="' + t.id + '">' +
      '<div class="kb-card-top"><span class="dm-badge ' + (PRIO[t.priority] || 'dm-badge-light') + '">' + esc(t.priority || '—') + '</span>' +
      (t.client ? '<span class="kb-client">' + esc(t.client) + '</span>' : '') + '</div>' +
      '<h6 class="kb-title">' + esc(t.title) + '</h6>' +
      (t.description ? '<p class="kb-desc">' + esc(t.description) + '</p>' : '') +
      '<div class="kb-meta">' + meta.join(' · ') + '</div>' +
      (t.status !== 'done' && (t.action && t.action.url || window.DMADS_CLAUDE_BTN_FOR) ? '<div class="kb-go-row">' +
        (t.action && t.action.url ? '<a class="kb-go" href="' + esc(t.action.url) + '" target="_blank" rel="noopener" draggable="false"' +
          (t.action.campaign ? ' title="Campanha: ' + esc(t.action.campaign) + '"' : '') + '>' + esc(t.action.label) + ' ↗</a>' : '') +
        (window.DMADS_CLAUDE_BTN_FOR ? window.DMADS_CLAUDE_BTN_FOR(t, t.client) : '') +
      '</div>' : '') +
      '<div class="kb-actions"><label class="screen-reader-text" for="mv' + t.id + '">Mover</label>' +
      '<select class="kb-move" id="mv' + t.id + '" data-id="' + t.id + '">' + moveOpts + '</select>' +
      '<button type="button" class="kb-del" data-id="' + t.id + '">Excluir</button></div>' +
      '</article>';
  }

  function render() {
    var visible = tasks.filter(function (t) { return !filter || t.client === filter; });
    var total = visible.length;
    var cols = COL_KEYS.map(function (k) {
      var list = visible.filter(function (t) { return t.status === k; }).sort(function (a, b) { return (b.order || 0) - (a.order || 0); });
      return '<section class="kb-col" data-col="' + k + '">' +
        '<header class="kb-col-head"><h6>' + esc(COLS[k]) + '</h6><span class="kb-count">' + list.length + '</span></header>' +
        (k === 'todo' ? '<button type="button" class="kb-new">+ Novo cartão</button>' : '') +
        '<div class="kb-list" data-col="' + k + '">' + (list.length ? list.map(card).join('') : '<p class="kb-empty">Arraste cartões para cá</p>') + '</div>' +
        '</section>';
    }).join('');
    host.innerHTML =
      '<div class="kb-head"><div><h1 class="kb-h1">Kanban de otimizações</h1><p class="muted">' + total + ' tarefa' + (total === 1 ? '' : 's') +
      (filter ? ' de ' + esc(filter) : '') + '. As sugestões de prioridade alta entram sozinhas; as outras você envia pelo botão "+ Kanban" do relatório.</p></div>' +
      '<div class="kb-filter"><label for="kb-filter" class="small muted">Cliente</label><select id="kb-filter">' + clientOptions(filter, true) + '</select></div></div>' +
      '<div class="kb-board">' + cols + '</div>' +
      '<p class="kb-status small muted" role="status" aria-live="polite"></p>';
  }

  function status(msg, isErr) {
    var el = host.querySelector('.kb-status');
    if (el) { el.textContent = msg || ''; el.className = 'kb-status small ' + (isErr ? 'neg' : 'muted'); }
  }
  function byId(id) { id = Number(id); for (var i = 0; i < tasks.length; i++) { if (tasks[i].id === id) { return tasks[i]; } } return null; }
  function replace(t) { for (var i = 0; i < tasks.length; i++) { if (tasks[i].id === t.id) { tasks[i] = t; return; } } tasks.push(t); }

  function move(id, col) {
    var t = byId(id);
    if (!t || t.status === col) { return; }
    var prev = { status: t.status, order: t.order };
    t.status = col; t.order = Math.floor(Date.now() / 1000);
    render();
    U.api('PATCH', 'tasks/' + id, { status: col, order: t.order }).then(function (fresh) {
      replace(fresh); render(); status('Movido para "' + COLS[col] + '".');
    }).catch(function (e) {
      t.status = prev.status; t.order = prev.order; render(); status('Não foi possível mover: ' + e.message, true);
    });
  }

  // ---------- novo cartão ----------
  function openForm() {
    var col = host.querySelector('.kb-col[data-col="todo"]');
    if (!col || col.querySelector('.kb-form')) { return; }
    var f = document.createElement('form');
    f.className = 'kb-form';
    f.innerHTML =
      '<label class="small">Cliente<input list="kb-clients" name="client" class="dm-input" required></label>' +
      '<datalist id="kb-clients">' + clientOptions('', false) + '</datalist>' +
      '<label class="small">Tarefa<input name="title" class="dm-input" required maxlength="200"></label>' +
      '<label class="small">Detalhes<textarea name="description" class="dm-input" rows="3"></textarea></label>' +
      '<label class="small">Prioridade<select name="priority" class="dm-input"><option>alta</option><option selected>média</option><option>baixa</option></select></label>' +
      '<div class="kb-form-actions"><button type="submit" class="dm-btn dm-btn-primary dm-btn-sm">Criar cartão</button><button type="button" class="dm-btn dm-btn-light dm-btn-sm kb-cancel">Cancelar</button></div>';
    if (filter) { f.elements.client.value = filter; }
    col.insertBefore(f, col.querySelector('.kb-list'));
    f.elements[filter ? 'title' : 'client'].focus();
  }

  host.addEventListener('submit', function (ev) {
    if (!ev.target.classList.contains('kb-form')) { return; }
    ev.preventDefault();
    var f = ev.target, btn = f.querySelector('button[type=submit]');
    btn.disabled = true;
    U.api('POST', 'tasks', {
      client: f.elements.client.value, title: f.elements.title.value,
      description: f.elements.description.value, priority: f.elements.priority.value,
      origin: 'manual', status: 'todo'
    }).then(function (res) {
      replace(res.task); render();
      status(res.created ? 'Cartão criado.' : 'Esse cartão já existia; mantive o original.');
    }).catch(function (e) { btn.disabled = false; status('Não foi possível criar: ' + e.message, true); });
  });

  host.addEventListener('click', function (ev) {
    var el = ev.target;
    if (el.classList.contains('kb-new')) { openForm(); return; }
    if (el.classList.contains('kb-cancel')) { var f = el.closest('.kb-form'); if (f) { f.remove(); } return; }
    if (el.classList.contains('kb-del')) {
      if (el.getAttribute('data-confirm') !== '1') {
        el.setAttribute('data-confirm', '1'); el.textContent = 'Confirmar exclusão';
        setTimeout(function () { if (el.isConnected) { el.removeAttribute('data-confirm'); el.textContent = 'Excluir'; } }, 4000);
        return;
      }
      var id = Number(el.getAttribute('data-id'));
      U.api('DELETE', 'tasks/' + id).then(function () {
        tasks = tasks.filter(function (t) { return t.id !== id; }); render(); status('Cartão excluído.');
      }).catch(function (e) { status('Não foi possível excluir: ' + e.message, true); });
      return;
    }
    var c = el.closest ? el.closest('.kb-card') : null;
    if (c && !el.closest('.kb-actions') && !el.closest('.kb-go') && !el.closest('.al-claude')) { c.classList.toggle('expanded'); }
  });

  host.addEventListener('change', function (ev) {
    var el = ev.target;
    if (el.id === 'kb-filter') { filter = el.value; render(); return; }
    if (el.classList.contains('kb-move')) { move(el.getAttribute('data-id'), el.value); }
  });

  // ---------- arrastar e soltar ----------
  var dragId = null;
  host.addEventListener('dragstart', function (ev) {
    var c = ev.target.closest && ev.target.closest('.kb-card');
    if (!c) { return; }
    dragId = c.getAttribute('data-id');
    c.classList.add('dragging');
    try { ev.dataTransfer.setData('text/plain', dragId); ev.dataTransfer.effectAllowed = 'move'; } catch (e) { /* navegador antigo */ }
  });
  host.addEventListener('dragend', function (ev) {
    var c = ev.target.closest && ev.target.closest('.kb-card');
    if (c) { c.classList.remove('dragging'); }
    host.querySelectorAll('.kb-col.over').forEach(function (x) { x.classList.remove('over'); });
  });
  host.addEventListener('dragover', function (ev) {
    var col = ev.target.closest && ev.target.closest('.kb-col');
    if (!col || !dragId) { return; }
    ev.preventDefault();
    host.querySelectorAll('.kb-col.over').forEach(function (x) { if (x !== col) { x.classList.remove('over'); } });
    col.classList.add('over');
  });
  host.addEventListener('drop', function (ev) {
    var col = ev.target.closest && ev.target.closest('.kb-col');
    if (!col || !dragId) { return; }
    ev.preventDefault();
    col.classList.remove('over');
    var id = dragId; dragId = null;
    move(id, col.getAttribute('data-col'));
  });

  render();
}());
