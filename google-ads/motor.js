/**
 * DM Arts — Motor de exportação Google Ads -> Google Sheets (versão 4.1, somente leitura na conta)
 * Cliente: __CLIENTE__
 *
 * Este script não traz as consultas no código: ele lê da planilha de configuração (aba "Consultas") o que
 * buscar no Google Ads e grava cada resultado numa aba da planilha do cliente. Para mudar ou acrescentar
 * dados, edita-se a planilha de configuração; não é preciso colar o script de novo.
 *
 * Segurança: o script só usa AdsApp.search (consulta, sem alterar nada na conta) e só grava na planilha do
 * cliente. A configuração não executa código: é uma lista de consultas e de colunas.
 *
 * Como usar: Google Ads > Ferramentas > Ações em massa > Scripts. Abra o script de exportação desta conta,
 * apague tudo, cole este código, salve e clique em Executar. Frequência: A cada hora.
 * Usa os mesmos recursos das versões anteriores (Google Ads + planilhas): não pede autorização nova.
 *
 * Novidades da 4.1 (sem mudar a lógica nem os formatos):
 *   - Validação do ID da conta (ESPERADO_CID): se o script for colado por engano em outra conta, ele aborta
 *     sem gravar nada na planilha do cliente, evitando mistura de dados.
 *   - Lock contra execuções simultâneas: se o Google agendar uma execução enquanto outra já roda, a segunda
 *     espera até 30s pela liberação; se não liberar, sai sem fazer nada.
 *   - "Última exportação completa" só é marcada quando TODAS as abas foram escritas sem erro. Se alguma
 *     falhou, a data anterior é preservada, e na próxima hora o script tenta a exportação completa de novo
 *     (antes, uma aba com falha podia deixar a conta com dados antigos por até 20 horas).
 */
var CLIENTE = '__CLIENTE__';
var SPREADSHEET_URL = '__URL__';
var CONFIG_URL = '__CONFIG__';
// Se preenchido, a execução é abortada caso não esteja rodando nesta conta (proteção contra instalar no cliente errado).
// Valor esperado: o Customer ID de 10 dígitos SEM traços (ex.: '6892587014'). Deixe vazio para pular a validação.
var ESPERADO_CID = '__ESPERADO_CID__';
var VERSAO = '4.1';
var RESERVADAS = ['Info', 'Saldo_Custos', '_Motor'];

function main() {
  // Proteção contra execuções simultâneas: se outra instância estiver rodando, sai sem fazer nada.
  var lock = LockService.getScriptLock();
  if (!lock.tryLock(30000)) {
    Logger.log('Outra execução deste script ainda está em andamento. Saindo.');
    return;
  }
  try {
    mainInner();
  } finally {
    lock.releaseLock();
  }
}

function mainInner() {
  var ss = SpreadsheetApp.openByUrl(SPREADSHEET_URL);
  var acc = AdsApp.currentAccount();
  var tz = acc.getTimeZone();
  var erros = [];

  // Validação da conta: se ESPERADO_CID estiver preenchido, só roda se bater com a conta atual.
  // Evita que o script, se colado por engano em outra conta, grave dados trocados na planilha do cliente.
  if (ESPERADO_CID && ESPERADO_CID.indexOf('__') !== 0) {
    var atual = String(acc.getCustomerId() || '').replace(/-/g, '');
    if (atual !== String(ESPERADO_CID).replace(/-/g, '')) {
      var msg = 'Conta errada: este script é do cliente ' + CLIENTE + ' (' + ESPERADO_CID + '), mas está rodando na conta ' + atual + '. Execução abortada sem gravar nada.';
      Logger.log(msg);
      throw new Error(msg);
    }
  }

  function etapa(nome, fn) {
    try { return fn(); } catch (e) { erros.push(nome + ': ' + (e && e.message ? e.message : e)); Logger.log('ERRO em ' + nome + ': ' + e); }
    return null;
  }

  // 1) Saldo: sempre (o alerta de saldo e a ponte dependem desta aba).
  etapa('Saldo_Custos', function () { writeSaldoCustos(ss, tz); });

  // 2) Configuração: planilha central; se não abrir, a cópia local (aba _Motor).
  var cfg = etapa('Configuração', function () { return loadConfig(ss); });
  if (!cfg) { writeInfoErro(ss, acc, tz, erros); return; }

  // 3) Exportação completa só quando precisa.
  var info = readInfo(ss);
  var lastFull = info['Última exportação completa (ISO)'] ? new Date(String(info['Última exportação completa (ISO)'])) : null;
  var hoursSince = lastFull && !isNaN(lastFull.getTime()) ? (Date.now() - lastFull.getTime()) / 3600000 : 999;
  var pedido = cfg.ajustes.forcar_completa ? new Date(String(cfg.ajustes.forcar_completa)) : null;
  var hour = Number(Utilities.formatDate(new Date(), tz, 'H'));
  var intervalo = Number(cfg.ajustes.horas_entre_completas || 20);
  var madr = String(cfg.ajustes.janela_madrugada || '4 a 6').match(/\d+/g) || [4, 6];
  var completa = hoursSince >= intervalo ||
    (hour >= Number(madr[0]) && hour < Number(madr[1]) && hoursSince >= 2) ||
    String(info['Versão do script'] || '') !== VERSAO ||
    String(info['Versão da configuração'] || '') !== String(cfg.ajustes.versao || '') ||
    (pedido && !isNaN(pedido.getTime()) && (!lastFull || pedido.getTime() > lastFull.getTime()) && pedido.getTime() <= Date.now());
  if (!completa) {
    Logger.log('Exportação completa feita há ' + Math.round(hoursSince) + ' h. Só o saldo foi atualizado.');
    return;
  }

  // 4) Uma aba por grupo de linhas da configuração (linhas com a mesma aba são somadas, na ordem).
  var ctx = { tz: tz, cache: {} };
  var porAba = {}, ordem = [];
  cfg.consultas.forEach(function (q) {
    if (!q.ativa || q.quando === 'nunca') { return; }
    if (q.clientes.length && q.clientes.indexOf(norm(CLIENTE)) < 0) { return; }
    if (RESERVADAS.indexOf(q.aba) >= 0) { erros.push(q.aba + ': nome de aba reservado'); return; }
    if (!porAba[q.aba]) { porAba[q.aba] = []; ordem.push(q.aba); }
    porAba[q.aba].push(q);
  });
  ordem.forEach(function (aba) {
    etapa(aba, function () {
      var linhas = porAba[aba], header = null, rows = [], opts = {};
      linhas.forEach(function (q) {
        var res = runQuery(q, ctx);
        if (res.erro) {
          if (q.opcoes.opcional) { Logger.log(aba + ' (opcional): ' + res.erro); return; }
          throw new Error(res.erro);
        }
        header = header || res.header;
        rows = rows.concat(res.rows);
        for (var k in q.opcoes) { opts[k] = q.opcoes[k]; }
      });
      if (!header) { return; }
      resolveGeo(rows, ctx);
      rows = postProcess(header, rows, opts);
      var textCols = (opts.texto ? opts.texto.split(',') : []).map(function (h) { return header.indexOf(h.trim()); }).filter(function (i) { return i >= 0; });
      writeTab(ss, aba, header, rows, textCols);
    });
  });

  var now = new Date();
  // Só marca "Última exportação completa" quando TODAS as abas foram escritas sem erro. Se alguma falhou,
  // mantém a data anterior: na próxima hora, o script tenta a exportação completa de novo (em vez de esperar
  // 20 h achando que está tudo ok).
  var completaIso = erros.length
    ? String(info['Última exportação completa (ISO)'] || '')
    : Utilities.formatDate(now, tz, "yyyy-MM-dd'T'HH:mm:ssXXX");
  writeTab(ss, 'Info', ['Campo', 'Valor'], [
    ['Cliente', CLIENTE],
    ['Conta', acc.getName()],
    ['ID da conta', acc.getCustomerId()],
    ['Moeda', acc.getCurrencyCode()],
    ['Última atualização', Utilities.formatDate(now, tz, 'yyyy-MM-dd HH:mm')],
    ['Versão do script', VERSAO],
    ['Versão da configuração', String(cfg.ajustes.versao || '')],
    ['Origem da configuração', cfg.origem],
    ['Última exportação completa (ISO)', completaIso],
    ['Fuso', tz],
    ['Erros', erros.length ? erros.join(' | ') : 'nenhum']
  ]);
}

/* ---------------- configuração ---------------- */

function loadConfig(ss) {
  var src = null, origem = '';
  try {
    if (CONFIG_URL && CONFIG_URL.indexOf('http') === 0) { src = SpreadsheetApp.openByUrl(CONFIG_URL); origem = 'central'; }
  } catch (e) { Logger.log('Configuração central indisponível (' + e.message + '); usando a cópia local.'); }
  var cfg = src ? parseConfig(src.getSheetByName('Consultas'), src.getSheetByName('Ajustes')) : null;
  if (cfg) {
    // Guarda uma cópia local para quando a central não abrir.
    try { saveLocal(ss, src); } catch (e) { Logger.log('Não salvou a cópia local: ' + e.message); }
  } else {
    var loc = ss.getSheetByName('_Motor');
    if (!loc) { throw new Error('sem configuração (central indisponível e sem aba _Motor)'); }
    cfg = parseLocal(loc);
    origem = 'cópia local';
  }
  cfg.origem = origem;
  return cfg;
}

function parseConfig(shQ, shA) {
  if (!shQ) { return null; }
  var ajustes = {};
  if (shA) {
    shA.getDataRange().getValues().forEach(function (r, i) { if (i > 0 && r[0]) { ajustes[String(r[0]).trim()] = r[1] instanceof Date ? r[1].toISOString() : r[1]; } });
  }
  return { ajustes: ajustes, consultas: parseRows(shQ.getDataRange().getValues()) };
}

function parseRows(values) {
  var h = values[0].map(function (x) { return norm(x); }), out = [];
  function col(name) { return h.indexOf(norm(name)); }
  var cA = col('Aba'), cAt = col('Ativa'), cW = col('Quando'), cQ = col('Consulta'), cQ2 = col('Consulta alternativa'),
    cC = col('Colunas'), cO = col('Opções'), cCl = col('Clientes');
  for (var i = 1; i < values.length; i++) {
    var r = values[i];
    if (!r[cA] || !r[cQ]) { continue; }
    out.push({
      aba: String(r[cA]).trim(),
      ativa: !(cAt >= 0 && /^(n|nao|não|false|0)$/i.test(String(r[cAt]).trim())),
      quando: cW >= 0 ? String(r[cW] || 'completa').trim().toLowerCase() : 'completa',
      gaql: String(r[cQ]),
      gaql2: cQ2 >= 0 ? String(r[cQ2] || '') : '',
      colunas: parseColumns(String(r[cC] || '')),
      opcoes: parseOptions(cO >= 0 ? String(r[cO] || '') : ''),
      clientes: cCl >= 0 && String(r[cCl] || '').trim() ? String(r[cCl]).split(',').map(norm) : []
    });
  }
  return out;
}

function saveLocal(ss, src) {
  var q = src.getSheetByName('Consultas').getDataRange().getValues();
  var a = src.getSheetByName('Ajustes') ? src.getSheetByName('Ajustes').getDataRange().getValues() : [['Chave', 'Valor']];
  var sh = ss.getSheetByName('_Motor') || ss.insertSheet('_Motor');
  sh.clearContents();
  sh.getRange(1, 1).setValue('Cópia automática da configuração central (não edite aqui). Ajustes abaixo, depois as consultas.');
  sh.getRange(2, 1, 1, 2).setValues([['#AJUSTES', a.length - 1]]);
  sh.getRange(3, 1, a.length, a[0].length).setValues(a);
  var start = 3 + a.length;
  sh.getRange(start, 1, 1, 2).setValues([['#CONSULTAS', q.length - 1]]);
  sh.getRange(start + 1, 1, q.length, q[0].length).setValues(q);
  sh.hideSheet();
}

function parseLocal(sh) {
  var v = sh.getDataRange().getValues();
  var ia = -1, iq = -1;
  v.forEach(function (r, i) { if (r[0] === '#AJUSTES') { ia = i; } if (r[0] === '#CONSULTAS') { iq = i; } });
  if (ia < 0 || iq < 0) { throw new Error('cópia local da configuração inválida'); }
  var ajustes = {};
  for (var i = ia + 2; i < iq; i++) { if (v[i][0]) { ajustes[String(v[i][0]).trim()] = v[i][1]; } }
  return { ajustes: ajustes, consultas: parseRows(v.slice(iq + 1).map(function (r) { return r; })) };
}

function parseColumns(txt) {
  return txt.split('\n').map(function (l) { return l.trim(); }).filter(String).map(function (l) {
    var i = l.indexOf('=');
    if (i < 0) { return { h: l, e: parseExpr(l) }; }
    return { h: l.slice(0, i).trim(), e: parseExpr(l.slice(i + 1).trim()) };
  });
}

function parseOptions(txt) {
  var o = {};
  txt.split(/[;\n]/).forEach(function (p) {
    p = p.trim(); if (!p) { return; }
    var i = p.indexOf('=');
    if (i < 0) { o[p.toLowerCase()] = true; } else { o[p.slice(0, i).trim().toLowerCase()] = p.slice(i + 1).trim(); }
  });
  return o;
}

/* ---------------- expressões das colunas ----------------
 * caminho.do.campo (snake_case como no GAQL ou camelCase) | 'texto' | 123 | funcao(arg, ...)
 * Funções: dinheiro(micros[, se_vazio]), numero, simnao, hhmm, ajuste, geo, campanha, ultimo, se, junta, primeiro, mapa, maiusc.
 */
function parseExpr(src) {
  var i = 0;
  function ws() { while (i < src.length && /\s/.test(src[i])) { i++; } }
  function expr() {
    ws();
    if (src[i] === "'" || src[i] === '"') {
      var q = src[i++], s = '';
      while (i < src.length && src[i] !== q) { s += src[i++]; }
      i++; return { t: 'lit', v: s };
    }
    var m = /^-?\d+(\.\d+)?/.exec(src.slice(i));
    if (m) { i += m[0].length; return { t: 'lit', v: Number(m[0]) }; }
    var id = /^[A-Za-z_][\w.]*/.exec(src.slice(i));
    if (!id) { throw new Error('coluna inválida: ' + src); }
    i += id[0].length; ws();
    if (src[i] === '(') {
      i++; var args = [];
      ws();
      if (src[i] === ')') { i++; return { t: 'fn', n: id[0].toLowerCase(), a: args }; }
      while (true) { args.push(expr()); ws(); if (src[i] === ',') { i++; continue; } if (src[i] === ')') { i++; break; } throw new Error('falta ")" em: ' + src); }
      return { t: 'fn', n: id[0].toLowerCase(), a: args };
    }
    return { t: 'path', p: id[0].split('.').map(camel) };
  }
  var e = expr(); ws();
  if (i < src.length) { throw new Error('sobrou texto em: ' + src); }
  return e;
}

function camel(s) { return s.replace(/_([a-z0-9])/g, function (_, c) { return c.toUpperCase(); }); }

function getPath(obj, p) {
  var v = obj;
  for (var i = 0; i < p.length; i++) { if (v === undefined || v === null) { return ''; } v = v[p[i]]; }
  if (v === undefined || v === null) { return ''; }
  if (v && typeof v === 'object' && v.paths) { return v.paths.join(', '); }
  if (Array.isArray(v)) { return v.join(', '); }
  return v;
}

function evalExpr(e, row, ctx) {
  if (e.t === 'lit') { return e.v; }
  if (e.t === 'path') { return getPath(row, e.p); }
  var a = function (k) { return e.a[k] ? evalExpr(e.a[k], row, ctx) : ''; };
  switch (e.n) {
    case 'dinheiro': { var v = a(0); return v === '' ? (e.a.length > 1 ? a(1) : 0) : Math.round(Number(v) / 10000) / 100; }
    case 'numero': { var n = a(0); return n === '' ? 0 : Number(n); }
    case 'simnao': { var b = a(0); return b === true || b === 'true' || b === 'TRUE' ? 'sim' : 'não'; }
    case 'hhmm': {
      var mins = { ZERO: '00', FIFTEEN: '15', THIRTY: '30', FORTY_FIVE: '45' };
      var h = a(0), mm = a(1);
      return (h === '' ? '00' : (Number(h) < 10 ? '0' : '') + Number(h)) + ':' + (mins[mm] || '00');
    }
    case 'ajuste': { var m = a(0); return m === '' || Number(m) === 1 ? '' : Math.round((Number(m) - 1) * 100) + '%'; }
    case 'geo': { var rn = String(a(0)); return rn.indexOf('geoTargetConstants/') === 0 ? { __geo: rn } : rn; }
    case 'campanha': { var rc = String(a(0)); var id = rc.split('/').pop(); return campaignNames(ctx)[id] || id; }
    case 'ultimo': return String(a(0)).split('/').pop();
    case 'se': return String(a(0)) === String(a(1)) ? a(2) : a(3);
    case 'junta': {
      var sep = a(0), parts = [];
      for (var k = 1; k < e.a.length; k++) { var x = a(k); if (x !== '' && x !== null) { parts.push(x); } }
      return parts.join(sep);
    }
    case 'primeiro': { for (var j = 0; j < e.a.length; j++) { var y = a(j); if (y !== '' && y !== null && y !== 0) { return y; } } return ''; }
    case 'mapa': { // mapa(valor, 'A', 'texto A', 'B', 'texto B', 'padrão')
      var val = String(a(0));
      for (var z = 1; z + 1 < e.a.length; z += 2) { if (String(a(z)) === val) { return a(z + 1); } }
      return e.a.length % 2 === 0 ? a(e.a.length - 1) : val;
    }
    case 'maiusc': return String(a(0)).toUpperCase();
  }
  throw new Error('função desconhecida: ' + e.n);
}

/* ---------------- execução ---------------- */

function fillDates(gaql, tz) {
  return gaql.replace(/\{D([+-]\d+)?\}/g, function (_, off) {
    var d = new Date(Date.now() + Number(off || 0) * 24 * 3600 * 1000);
    return Utilities.formatDate(d, tz, 'yyyy-MM-dd');
  });
}

function runQuery(q, ctx) {
  var header = q.colunas.map(function (c) { return c.h; }), rows = [];
  var tries = [q.gaql].concat(q.gaql2 ? [q.gaql2] : []), lastErr = '';
  for (var t = 0; t < tries.length; t++) {
    rows = [];
    try {
      var it = AdsApp.search(fillDates(tries[t], ctx.tz));
      while (it.hasNext()) {
        var r = it.next();
        rows.push(q.colunas.map(function (c) { return evalExpr(c.e, r, ctx); }));
      }
      return { header: header, rows: rows };
    } catch (e) {
      lastErr = (e && e.message) ? e.message : String(e);
      Logger.log(q.aba + ': consulta ' + (t + 1) + ' recusada: ' + lastErr);
    }
  }
  return { header: header, rows: [], erro: lastErr };
}

function campaignNames(ctx) {
  if (!ctx.cache.camp) {
    ctx.cache.camp = {};
    var it = AdsApp.search('SELECT campaign.id, campaign.name FROM campaign');
    while (it.hasNext()) { var r = it.next(); ctx.cache.camp[String(r.campaign.id)] = r.campaign.name; }
  }
  return ctx.cache.camp;
}

function resolveGeo(rows, ctx) {
  var need = [];
  rows.forEach(function (r) { r.forEach(function (c) { if (c && c.__geo && need.indexOf(c.__geo) < 0) { need.push(c.__geo); } }); });
  if (!need.length) { return; }
  var names = ctx.cache.geo || (ctx.cache.geo = {});
  var missing = need.filter(function (rn) { return !names[rn]; });
  for (var i = 0; i < missing.length; i += 200) {
    var chunk = missing.slice(i, i + 200).map(function (x) { return "'" + x + "'"; }).join(',');
    try {
      var it = AdsApp.search('SELECT geo_target_constant.resource_name, geo_target_constant.canonical_name FROM geo_target_constant WHERE geo_target_constant.resource_name IN (' + chunk + ')');
      while (it.hasNext()) { var g = it.next().geoTargetConstant; names[g.resourceName] = g.canonicalName; }
    } catch (e) { Logger.log('Nomes de locais: ' + e.message); }
  }
  rows.forEach(function (r) { for (var j = 0; j < r.length; j++) { if (r[j] && r[j].__geo) { r[j] = names[r[j].__geo] || r[j].__geo; } } });
}

// Opções: agrupar=Col1,Col2; somar=Col3,Col4; ordenar=Col desc; max=200; texto=Data
function postProcess(header, rows, o) {
  var idx = function (h) { return header.indexOf(h.trim()); };
  if (o.agrupar) {
    var keys = o.agrupar.split(',').map(idx), sums = (o.somar || '').split(',').filter(String).map(idx), g = {}, order = [];
    rows.forEach(function (r) {
      var k = keys.map(function (i) { return r[i]; }).join('\u0001');
      if (!g[k]) { g[k] = r.slice(); order.push(k); return; }
      sums.forEach(function (i) { g[k][i] = Number(g[k][i] || 0) + Number(r[i] || 0); });
    });
    rows = order.map(function (k) { var r = g[k]; sums.forEach(function (i) { r[i] = Math.round(Number(r[i]) * 100) / 100; }); return r; });
  }
  if (o.ordenar) {
    var p = o.ordenar.split(/\s+/), oi = idx(p.slice(0, p.length > 1 && /^(asc|desc)$/i.test(p[p.length - 1]) ? -1 : undefined).join(' ')), desc = /desc$/i.test(o.ordenar);
    if (oi >= 0) { rows.sort(function (a, b) { var x = a[oi], y = b[oi]; var c = (typeof x === 'number' && typeof y === 'number') ? x - y : String(x).localeCompare(String(y)); return desc ? -c : c; }); }
  }
  if (o.max) { rows = rows.slice(0, Number(o.max)); }
  return rows;
}

/* ---------------- abas fixas ---------------- */

function readInfo(ss) {
  var out = {}, sh = ss.getSheetByName('Info');
  if (sh) { sh.getDataRange().getValues().forEach(function (r) { if (r[0]) { out[String(r[0])] = r[1] instanceof Date ? r[1].toISOString() : r[1]; } }); }
  return out;
}

function writeInfoErro(ss, acc, tz, erros) {
  var info = readInfo(ss), sh = ss.getSheetByName('Info');
  if (!sh) { return; }
  var v = sh.getDataRange().getValues();
  for (var i = 0; i < v.length; i++) {
    if (v[i][0] === 'Erros') { sh.getRange(i + 1, 2).setValue(erros.join(' | ')); }
    if (v[i][0] === 'Última atualização') { sh.getRange(i + 1, 2).setValue(Utilities.formatDate(new Date(), tz, 'yyyy-MM-dd HH:mm')); }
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
// Aba usada pelo alerta de saldo: custo por dia (45 dias) e por hora (7 dias), até agora.
function writeSaldoCustos(ss, tz) {
  var acc = AdsApp.currentAccount();
  var now = new Date();
  var day = 24 * 3600 * 1000;
  var today = Utilities.formatDate(now, tz, 'yyyy-MM-dd');
  var d45 = Utilities.formatDate(new Date(now.getTime() - 45 * day), tz, 'yyyy-MM-dd');
  var d7 = Utilities.formatDate(new Date(now.getTime() - 7 * day), tz, 'yyyy-MM-dd');
  var rows = [];
  var it = AdsApp.search("SELECT segments.date, metrics.cost_micros FROM customer WHERE segments.date BETWEEN '" + d45 + "' AND '" + today + "'");
  while (it.hasNext()) { var r = it.next(); rows.push(['dia', r.segments.date, '', money(r.metrics.costMicros)]); }
  var ih = AdsApp.search("SELECT segments.date, segments.hour, metrics.cost_micros FROM customer WHERE segments.date BETWEEN '" + d7 + "' AND '" + today + "'");
  while (ih.hasNext()) { var h = ih.next(); rows.push(['hora', h.segments.date, Number(h.segments.hour), money(h.metrics.costMicros)]); }
  // Saldo e créditos informados pelo Google (a ponte envia ao painel). Se falhar, o custo segue normalmente.
  try {
    var g = lerGoogle(tz);
    if (g.limite !== null) {
      rows.push(['google_limite', '', '', g.limite], ['google_gasto', '', '', g.gasto]);
      g.creditos.forEach(function (c) { rows.push(['credito', c.em, c.id, c.valor]); });
    }
  } catch (e) { Logger.log('Leitura do saldo no Google: ' + e); rows.push(['google_erro', String(e).substring(0, 290), '', '']); }
  var sh = ss.getSheetByName('Saldo_Custos') || ss.insertSheet('Saldo_Custos');
  sh.clearContents();
  sh.getRange('B1:B5').setNumberFormat('@');
  sh.getRange(1, 1, 5, 2).setValues([
    ['customer_id', acc.getCustomerId().replace(/-/g, '')],
    ['conta', acc.getName()],
    ['moeda', acc.getCurrencyCode()],
    ['fuso', tz],
    ['atualizado', Utilities.formatDate(now, tz, "yyyy-MM-dd'T'HH:mm:ssXXX")]
  ]);
  sh.getRange(7, 1, 1, 4).setValues([['tipo', 'data', 'hora', 'custo']]).setFontWeight('bold');
  if (rows.length) {
    sh.getRange(8, 2, rows.length, 1).setNumberFormat('@');
    sh.getRange(8, 1, rows.length, 4).setValues(rows);
  }
}

function writeTab(ss, name, header, rows, textCols) {
  var sh = ss.getSheetByName(name) || ss.insertSheet(name);
  sh.clearContents();
  sh.getRange(1, 1, 1, header.length).setValues([header]).setFontWeight('bold');
  if (rows.length) {
    (textCols || []).forEach(function (c) { sh.getRange(2, c + 1, rows.length, 1).setNumberFormat('@'); });
    sh.getRange(2, 1, rows.length, header.length).setValues(rows.map(function (r) {
      return r.map(function (c) { return c === null || c === undefined ? '' : (typeof c === 'object' ? JSON.stringify(c) : c); });
    }));
  }
  sh.setFrozenRows(1);
}

function money(v) { return v ? Math.round(Number(v) / 10000) / 100 : 0; }
function norm(s) { return String(s || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/\s+/g, ' ').trim(); }
