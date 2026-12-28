/**
 * DM Arts — Ponte do alerta de saldo (Google Apps Script, na SUA conta Google).
 *
 * Serve para contas em que não dá para instalar o script "Alerta de saldo" (por exemplo, quando só o
 * cliente pode autorizar). O script de exportação dessas contas grava o custo na aba "Saldo_Custos"
 * da planilha; esta ponte lê essa aba de hora em hora e conversa com o painel DM Arts.
 *
 * Como instalar (uma vez):
 *   1. Abra https://script.google.com com a sua conta e clique em "Novo projeto".
 *   2. Apague tudo, cole este código e coloque em PLANILHAS o ID da planilha de cada conta.
 *   3. Salve, escolha a função "instalar" no topo e clique em Executar. Autorize com a sua conta.
 *      Isso cria a execução automática de hora em hora e já roda uma vez.
 */
var ENDPOINT = '__DMADS_ENDPOINT__';
var TOKEN = '__DMADS_TOKEN__';

// IDs das planilhas (o trecho entre /d/ e /edit no endereço da planilha).
var PLANILHAS = [
  'COLE_AQUI_O_ID_DA_PLANILHA'
];

function instalar() {
  ScriptApp.getProjectTriggers().forEach(function (t) {
    if (t.getHandlerFunction() === 'executar') { ScriptApp.deleteTrigger(t); }
  });
  ScriptApp.newTrigger('executar').timeBased().everyHours(1).create();
  executar();
}

function executar() {
  PLANILHAS.forEach(function (id) {
    try { processar(id); } catch (e) { Logger.log(id + ': ' + e.message); }
  });
}

function processar(id) {
  var sh = SpreadsheetApp.openById(id).getSheetByName('Saldo_Custos');
  if (!sh) { Logger.log(id + ': a aba Saldo_Custos ainda não existe. Rode o script de exportação da conta.'); return; }
  var v = sh.getDataRange().getValues();
  var meta = {};
  for (var i = 0; i < 5; i++) { meta[String(v[i][0])] = String(v[i][1]); }
  var tz = meta.fuso || 'America/Sao_Paulo';
  var updated = new Date(meta.atualizado);
  if (isNaN(updated) || Date.now() - updated.getTime() > 3 * 3600 * 1000) {
    Logger.log(meta.conta + ': dados da planilha com mais de 3 h. Confira se o script de exportação está rodando de hora em hora.');
    return; // o painel vai mostrar "sem leitura há mais de 3 h"
  }

  var days = {}, hours = {}, google = { limite: null, gasto: null, creditos: [], tz: tz };
  for (var r = 7; r < v.length; r++) {
    var tipo = v[r][0], data = v[r][1] instanceof Date ? Utilities.formatDate(v[r][1], tz, 'yyyy-MM-dd') : String(v[r][1]);
    var custo = Number(v[r][3]) || 0;
    if (tipo === 'google_limite') { google.limite = custo; }
    if (tipo === 'google_gasto') { google.gasto = custo; }
    if (tipo === 'google_erro') { google.erro = String(v[r][1]); }
    if (tipo === 'credito') {
      google.creditos.push({ id: String(v[r][2]), valor: custo, em: v[r][1] instanceof Date ? Utilities.formatDate(v[r][1], tz, 'yyyy-MM-dd HH:mm:ss') : String(v[r][1]) });
    }
    if (tipo === 'dia') { days[data] = (days[data] || 0) + custo; }
    if (tipo === 'hora') { hours[data] = hours[data] || {}; hours[data][Number(v[r][2])] = custo; }
  }

  var cfg = call('get', 'config?customer_id=' + meta.customer_id + '&name=' + encodeURIComponent(meta.conta));
  if (!cfg.enabled && !(cfg.google && google.limite !== null)) { Logger.log(meta.conta + ': alerta desligado ou sem saldo informado no painel.'); return; }

  var ref = cfg.ref_iso ? new Date(cfg.ref_iso) : new Date();
  var refDate = Utilities.formatDate(ref, tz, 'yyyy-MM-dd');
  var refHour = Number(Utilities.formatDate(ref, tz, 'H'));
  var today = Utilities.formatDate(new Date(), tz, 'yyyy-MM-dd');

  var cost = 0;
  if (hours[refDate]) {
    Object.keys(hours[refDate]).forEach(function (h) { if (Number(h) >= refHour) { cost += hours[refDate][h]; } });
  } else {
    cost += days[refDate] || 0; // sem detalhe por hora: conta o dia inteiro (erro a favor do alerta)
  }
  Object.keys(days).forEach(function (d) { if (d > refDate) { cost += days[d]; } });

  var last7 = 0;
  for (var k = 1; k <= 7; k++) {
    last7 += days[Utilities.formatDate(new Date(Date.now() - k * 24 * 3600 * 1000), tz, 'yyyy-MM-dd')] || 0;
  }

  var rep = call('post', 'report', {
    customer_id: meta.customer_id,
    ref_at: cfg.ref_at,
    cost_since_ref: Math.round(cost * 100) / 100,
    avg_daily: Math.round(last7 / 7 * 100) / 100,
    cost_today: Math.round((days[today] || 0) * 100) / 100,
    currency: meta.moeda || 'BRL',
    google: google.limite !== null || google.erro ? google : null
  });
  Logger.log(meta.conta + ': saldo ' + (rep.source === 'google' ? 'do Google ' : 'estimado ') + rep.estimated + ' (' + rep.status.label + ')');
  if (rep.alert && rep.alert.to) {
    MailApp.sendEmail({ to: rep.alert.to, subject: rep.alert.subject, htmlBody: rep.alert.html });
  }
}

function call(method, path, body) {
  var opts = { method: method, muteHttpExceptions: true, headers: { 'X-DMADS-Token': TOKEN } };
  if (body) { opts.contentType = 'application/json'; opts.payload = JSON.stringify(body); }
  var res = UrlFetchApp.fetch(ENDPOINT + path, opts);
  if (res.getResponseCode() !== 200) {
    throw new Error('Painel respondeu ' + res.getResponseCode() + ': ' + res.getContentText().substring(0, 300));
  }
  return JSON.parse(res.getContentText());
}
