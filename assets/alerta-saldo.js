/**
 * DM Arts — Alerta de saldo (Google Ads Script). O MESMO código serve para todas as contas.
 *
 * Como usar: Google Ads > Ferramentas > Ações em massa > Scripts > + > apague tudo e cole este código.
 * Clique em Autorizar e depois em Executar. Defina a frequência como "A cada hora".
 *
 * O que faz: pergunta ao painel DM Arts qual é o saldo de referência desta conta, mede no Google Ads
 * o custo gasto desde então e envia ao painel. O painel calcula o saldo estimado e, se estiver abaixo
 * do mínimo configurado, este script manda o e-mail de alerta. Só lê dados: não altera a conta.
 */
var ENDPOINT = '__DMADS_ENDPOINT__';
var TOKEN = '__DMADS_TOKEN__';

function main() {
  var acc = AdsApp.currentAccount();
  var cid = acc.getCustomerId().replace(/-/g, '');
  var tz = acc.getTimeZone();

  var cfg = call('get', 'config?customer_id=' + cid + '&name=' + encodeURIComponent(acc.getName()));
  if (!cfg.enabled) {
    Logger.log('Alerta de saldo desligado ou sem saldo informado para ' + acc.getName() + '. Configure no painel (tela Saldos).');
    return;
  }

  var ref = new Date(cfg.ref_iso);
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
    currency: acc.getCurrencyCode()
  });

  Logger.log(acc.getName() + ': saldo estimado ' + report.estimated + ' (' + report.status.label + ')');
  if (report.alert && report.alert.to) {
    MailApp.sendEmail({ to: report.alert.to, subject: report.alert.subject, htmlBody: report.alert.html });
    Logger.log('Alerta enviado para ' + report.alert.to);
  }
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
