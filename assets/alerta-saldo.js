/**
 * DM Arts — Alerta de saldo (Google Ads Script). O MESMO código serve para todas as contas.
 *
 * Como usar: Google Ads > Ferramentas > Ações em massa > Scripts > + > apague tudo e cole este código.
 * Clique em Autorizar e depois em Executar. Defina a frequência como "A cada hora".
 *
 * O que faz: pergunta ao painel DM Arts qual é o saldo de referência desta conta, mede no Google Ads
 * o custo gasto desde então e envia ao painel. O painel calcula o saldo estimado e, se estiver abaixo
 * do mínimo configurado, este script manda o e-mail de alerta.
 *
 * Créditos (versão 3): em conta pré-paga, lê o saldo e os créditos que o próprio Google informa. O painel usa esse
 * saldo e registra as recargas sozinho (data e valor). É só leitura.
 *
 * Pausa (versão 2): só quando a conta tem "Pausar e reativar também no Google Ads" ligado no painel (tela Pausas).
 * No período de pausa, pausa as campanhas ativas e marca com o rótulo "DMADS pausa". No retorno, reativa só
 * as campanhas com esse rótulo e tira o rótulo. Fora disso, não altera nada na conta.
 */
var ENDPOINT = '__DMADS_ENDPOINT__';
var TOKEN = '__DMADS_TOKEN__';
var VERSAO = 3;

function main() {
  var acc = AdsApp.currentAccount();
  var cid = acc.getCustomerId().replace(/-/g, '');
  var tz = acc.getTimeZone();

  var cfg = call('get', 'config?customer_id=' + cid + '&v=' + VERSAO + '&name=' + encodeURIComponent(acc.getName()));
  if (cfg.pausa) {
    try { pausa(cfg.pausa, cid); } catch (e) {
      Logger.log('Pausa: ' + e);
      try { call('post', 'pausa', { customer_id: cid, acao: 'erro', erro: String(e).substring(0, 290) }); } catch (e2) { /* segue */ }
    }
  }
  var google = null;
  if (cfg.google) {
    try { google = lerGoogle(tz); } catch (e) { google = { erro: String(e).substring(0, 290) }; Logger.log('Leitura do saldo no Google: ' + e); }
  }
  if (!cfg.enabled && !(google && google.limite !== null && google.limite !== undefined)) {
    Logger.log('Alerta de saldo desligado ou sem saldo informado para ' + acc.getName() + '. Configure no painel (tela Saldos).');
    return;
  }

  var ref = cfg.ref_iso ? new Date(cfg.ref_iso) : new Date(); // sem saldo informado: vale só o saldo do Google
  var refDate = Utilities.formatDate(ref, tz, 'yyyy-MM-dd');
  var refHour = parseInt(Utilities.formatDate(ref, tz, 'H'), 10);
  var today = Utilities.formatDate(new Date(), tz, 'yyyy-MM-dd');

  // Custo do dia da referência, a partir da hora informada (a hora cheia conta inteira: o erro fica a favor do alerta).
  var cost = 0;
  var it = AdsApp.search("SELECT segments.hour, metrics.cost_micros FROM customer WHERE segments.date = '" + refDate + "'");
  while (it.hasNext()) {
    var r = it.next();
    if (Number(r.segments.hour) >= refHour) { cost += micros(r.metrics.costMicros); }
  }
  // Dias inteiros depois da referência, até hoje.
  if (refDate < today) {
    var next = Utilities.formatDate(new Date(Date.parse(refDate + 'T12:00:00Z') + 24 * 3600 * 1000), 'UTC', 'yyyy-MM-dd');
    cost += sumCost("segments.date BETWEEN '" + next + "' AND '" + today + "'");
  }

  var report = call('post', 'report', {
    customer_id: cid,
    ref_at: cfg.ref_at,
    cost_since_ref: round2(cost),
    avg_daily: round2(sumCost('segments.date DURING LAST_7_DAYS') / 7),
    cost_today: round2(sumCost('segments.date DURING TODAY')),
    currency: acc.getCurrencyCode(),
    google: google
  });

  Logger.log(acc.getName() + ': saldo ' + (report.source === 'google' ? 'do Google ' : 'estimado ') + report.estimated + ' (' + report.status.label + ')');
  if (report.alert && report.alert.to) {
    MailApp.sendEmail({ to: report.alert.to, subject: report.alert.subject, htmlBody: report.alert.html });
    Logger.log('Alerta enviado para ' + report.alert.to);
  }
}

// ---------- saldo e créditos informados pelo Google ----------
// Limite da conta pré-paga = soma dos créditos. Cada crédito aumenta o limite, e o Google guarda a data e a hora.
function lerGoogle(tz) {
  var g = { limite: null, gasto: null, creditos: [], tz: tz };
  var agora = Utilities.formatDate(new Date(), tz, 'yyyy-MM-dd HH:mm:ss');
  var it = AdsApp.search('SELECT account_budget.id, account_budget.approved_start_date_time, account_budget.approved_end_date_time, account_budget.adjusted_spending_limit_micros, account_budget.amount_served_micros FROM account_budget WHERE account_budget.status = \'APPROVED\'');
  var inicio = '';
  while (it.hasNext()) {
    var b = it.next().accountBudget;
    var ini = String(b.approvedStartDateTime || ''), fim = String(b.approvedEndDateTime || '');
    if (ini > agora || (fim && fim <= agora) || ini < inicio) { continue; }
    inicio = ini;
    var temLimite = b.adjustedSpendingLimitMicros !== undefined && b.adjustedSpendingLimitMicros !== null;
    g.limite = temLimite ? Math.round(Number(b.adjustedSpendingLimitMicros) / 10000) / 100 : null; // sem limite = conta pós-paga
    g.gasto = Math.round(Number(b.amountServedMicros || 0) / 10000) / 100;
  }
  if (g.limite === null) { return g; }

  var props = [];
  var ip = AdsApp.search('SELECT account_budget_proposal.id, account_budget_proposal.account_budget, account_budget_proposal.approval_date_time, account_budget_proposal.approved_spending_limit_micros FROM account_budget_proposal WHERE account_budget_proposal.status = \'APPROVED\'');
  while (ip.hasNext()) {
    var p = ip.next().accountBudgetProposal;
    if (p.approvedSpendingLimitMicros === undefined || p.approvedSpendingLimitMicros === null || !p.approvalDateTime) { continue; }
    props.push({ id: String(p.id), conta: String(p.accountBudget || ''), em: String(p.approvalDateTime).substring(0, 19), limite: Number(p.approvedSpendingLimitMicros) });
  }
  props.sort(function (a, c) { return a.em < c.em ? -1 : (a.em > c.em ? 1 : Number(a.id) - Number(c.id)); });
  var desde = Utilities.formatDate(new Date(Date.now() - 90 * 24 * 3600 * 1000), tz, 'yyyy-MM-dd HH:mm:ss');
  var antes = {};
  props.forEach(function (p) {
    var dif = p.limite - (antes[p.conta] || 0);
    antes[p.conta] = p.limite;
    if (dif > 0 && p.em >= desde) { g.creditos.push({ id: p.id, em: p.em, valor: Math.round(dif / 10000) / 100 }); }
  });
  return g;
}
// ---------- pausa ----------
function pausa(p, cid) {
  var rot = p.rotulo || 'DMADS pausa';
  var n = 0;
  if (p.pausar) {
    if (!temRotulo(rot)) { AdsApp.createLabel(rot, 'Pausada pelo painel DM Arts', '#F4B400'); }
    cadaCampanha('Status = ENABLED', function (c) { c.applyLabel(rot); c.pause(); n++; });
    if (n) { call('post', 'pausa', { customer_id: cid, acao: 'pausou', campanhas: n }); }
    Logger.log('Pausa: ' + n + ' campanha(s) pausada(s).');
  } else if (temRotulo(rot)) {
    cadaCampanha("LabelNames CONTAINS_ANY ['" + rot + "']", function (c) { c.enable(); c.removeLabel(rot); n++; });
    if (n) { call('post', 'pausa', { customer_id: cid, acao: 'reativou', campanhas: n }); }
    if (n) { Logger.log('Pausa: ' + n + ' campanha(s) reativada(s).'); }
  }
}

function temRotulo(rot) {
  return AdsApp.labels().withCondition("Name = '" + rot + "'").get().hasNext();
}

// Campanhas de pesquisa/display, Performance Max, Shopping e vídeo (o que a conta tiver).
function cadaCampanha(cond, fn) {
  var tipos = ['campaigns', 'performanceMaxCampaigns', 'shoppingCampaigns', 'videoCampaigns'];
  tipos.forEach(function (t) {
    if (typeof AdsApp[t] !== 'function') { return; }
    var it;
    try { it = AdsApp[t]().withCondition(cond).get(); } catch (e) { Logger.log('Pausa (' + t + '): ' + e); return; }
    while (it.hasNext()) {
      var c = it.next();
      try { fn(c); } catch (e) { Logger.log('Pausa: campanha ' + c.getName() + ': ' + e); }
    }
  });
}

function sumCost(where) {
  var total = 0;
  var it = AdsApp.search('SELECT metrics.cost_micros FROM customer WHERE ' + where);
  while (it.hasNext()) { total += micros(it.next().metrics.costMicros); }
  return total;
}

function call(method, path, body) {
  var opts = { method: method, muteHttpExceptions: true, headers: { 'X-DMADS-Token': TOKEN } };
  if (body) { opts.contentType = 'application/json'; opts.payload = JSON.stringify(body); }
  var res = UrlFetchApp.fetch(ENDPOINT + path, opts);
  var code = res.getResponseCode();
  if (code !== 200) {
    throw new Error('Painel DM Arts respondeu ' + code + ': ' + res.getContentText().substring(0, 300));
  }
  return JSON.parse(res.getContentText());
}

function micros(v) { return v ? Number(v) / 1000000 : 0; }
function round2(v) { return Math.round(v * 100) / 100; }
