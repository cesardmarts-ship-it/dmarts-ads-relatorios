/**
 * DM Arts — Ponte dos cliques dos sites (Google Apps Script, na SUA conta Google).
 *
 * A cada 5 minutos busca no painel os cliques novos e grava uma linha por clique na planilha
 * de cada cliente (aba "Cliques"). A planilha é o registro oficial e permanente; o painel guarda
 * só os últimos meses. Se a planilha falhar, os cliques ficam esperando no painel e entram na próxima rodada.
 *
 * Como instalar (uma vez):
 *   1. Abra https://script.google.com com a conta cesar.dmarts@gmail.com e clique em "Novo projeto".
 *   2. Apague tudo, cole este código e salve (dê o nome "DM Arts - Ponte dos cliques").
 *   3. No topo, escolha a função "instalar" e clique em Executar. Autorize com a sua conta.
 *      Isso cria a execução automática a cada 5 minutos e já roda uma vez.
 * As planilhas de cada site são configuradas no painel (tela Cliques); não precisa mexer aqui.
 */
var ENDPOINT = '__DMADS_ENDPOINT__';
var TOKEN = '__DMADS_TOKEN__';

function instalar() {
  ScriptApp.getProjectTriggers().forEach(function (t) {
    if (t.getHandlerFunction() === 'executar') { ScriptApp.deleteTrigger(t); }
  });
  ScriptApp.newTrigger('executar').timeBased().everyMinutes(5).create();
  executar();
}

function chamar(metodo, caminho, corpo) {
  var opts = { method: metodo, muteHttpExceptions: true, headers: { 'X-DMADS-Token': TOKEN } };
  if (corpo) { opts.contentType = 'application/json'; opts.payload = JSON.stringify(corpo); }
  var res = UrlFetchApp.fetch(ENDPOINT + caminho, opts);
  if (res.getResponseCode() >= 300) { throw new Error('Painel respondeu ' + res.getResponseCode() + ': ' + res.getContentText().slice(0, 200)); }
  return JSON.parse(res.getContentText() || '{}');
}

function executar() {
  var lock = LockService.getScriptLock();
  if (!lock.tryLock(20000)) { return; }
  try {
    for (var rodada = 0; rodada < 10; rodada++) {
      var dados = chamar('get', 'pending?limit=500');
      var lista = dados.clicks || [];
      if (!lista.length) { break; }
      var porPlanilha = {}, ok = [], erros = [];
      lista.forEach(function (c) {
        if (!c.sheet_id) { erros.push('site sem planilha (clique ' + c.id + ')'); return; }
        (porPlanilha[c.sheet_id] = porPlanilha[c.sheet_id] || []).push(c);
      });
      Object.keys(porPlanilha).forEach(function (id) {
        try {
          var ss = SpreadsheetApp.openById(id);
          var sh = ss.getSheetByName('Cliques') || ss.insertSheet('Cliques');
          if (sh.getLastRow() === 0) {
            sh.appendRow(dados.columns);
            sh.setFrozenRows(1);
            sh.getRange(1, 1, 1, dados.columns.length).setFontWeight('bold');
          }
          // Evita duplicar se a confirmação anterior não chegou ao painel.
          var ultimo = sh.getLastRow() > 1 ? Number(sh.getRange(sh.getLastRow(), 1).getValue()) || 0 : 0;
          var linhas = porPlanilha[id].filter(function (c) { return c.id > ultimo; }).map(function (c) { return c.row; });
          if (linhas.length) {
            sh.getRange(sh.getLastRow() + 1, 1, linhas.length, linhas[0].length).setValues(linhas);
          }
          porPlanilha[id].forEach(function (c) { ok.push(c.id); });
        } catch (e) {
          erros.push(id + ': ' + e.message);
        }
      });
      chamar('post', 'ack', { ids: ok, error: erros.join(' | ').slice(0, 300) });
      if (lista.length < 500 || !ok.length) { break; }
    }
  } finally {
    lock.releaseLock();
  }
}
