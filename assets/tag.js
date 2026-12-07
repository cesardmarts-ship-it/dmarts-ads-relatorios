/* DM Arts — tag de rastreamento de contatos (WhatsApp, telefone, e-mail, formulário). Não lê o que a pessoa digita. */
(function (w, d) {
  'use strict';
  if (w.__dmadsTag) { return; }
  w.__dmadsTag = 1;
  var C = __DMADS_CFG__;
  var KEY = 'dmads_src', VKEY = 'dmads_vid', DAYS90 = 90 * 864e5;
  var AD_KEYS = ['gclid', 'gbraid', 'wbraid', 'gad_source', 'gad_campaignid', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'campaign_name', 'adgroup_name', 'mt', 'net'];

  function store(k, v) {
    try { w.localStorage.setItem(k, JSON.stringify(v)); } catch (e) { /* sem armazenamento */ }
    try { d.cookie = k + '=' + encodeURIComponent(JSON.stringify(v)) + ';path=/;max-age=7776000;SameSite=Lax'; } catch (e2) { /* sem cookie */ }
  }
  function load(k) {
    var v = null;
    try { v = JSON.parse(w.localStorage.getItem(k) || 'null'); } catch (e) { v = null; }
    if (!v) {
      var m = d.cookie.match(new RegExp('(?:^|; )' + k + '=([^;]*)'));
      if (m) { try { v = JSON.parse(decodeURIComponent(m[1])); } catch (e3) { v = null; } }
    }
    return v;
  }
  function params() {
    var out = {}, q = w.location.search.replace(/^\?/, '').split('&');
    for (var i = 0; i < q.length; i++) {
      if (!q[i]) { continue; }
      var p = q[i].split('='), k = decodeURIComponent(p[0] || '').toLowerCase();
      try { out[k] = decodeURIComponent((p[1] || '').replace(/\+/g, ' ')); } catch (e) { out[k] = ''; }
    }
    return out;
  }

  // ---- origem do visitante: a última chegada por anúncio/UTM vale por 90 dias ----
  var now = new Date().getTime();
  var q = params(), cur = {}, has = false;
  for (var i = 0; i < AD_KEYS.length; i++) {
    if (q[AD_KEYS[i]]) { cur[AD_KEYS[i]] = String(q[AD_KEYS[i]]).slice(0, 250); has = true; }
  }
  var src = load(KEY);
  if (src && src.at && now - src.at > DAYS90) { src = null; }
  if (has) {
    cur.landing = w.location.pathname; cur.at = now; src = cur; store(KEY, src);
  } else if (!src) {
    var ref = '';
    try { ref = d.referrer ? new URL(d.referrer).hostname : ''; } catch (e) { ref = ''; }
    if (ref && ref !== w.location.hostname) {
      src = { ref: ref, landing: w.location.pathname, at: now }; store(KEY, src);
    }
  }
  var vid = load(VKEY);
  if (!vid) { vid = (Math.random().toString(36).slice(2) + now.toString(36)).slice(0, 24); store(VKEY, vid); }

  function device() {
    var ua = navigator.userAgent || '';
    if (/iPad|Tablet/i.test(ua)) { return 'tablet'; }
    return /Mobi|Android|iPhone/i.test(ua) ? 'mobile' : 'desktop';
  }

  var last = {};
  function send(type, target) {
    var k = type + ':' + target, t = new Date().getTime();
    if (last[k] && t - last[k] < 3000) { return; }
    last[k] = t;
    var body = JSON.stringify({ site: C.site, type: type, target: target, page: w.location.href.split('#')[0].split('?')[0], src: load(KEY) || {}, vid: vid, dev: device() });
    var ok = false;
    try { ok = navigator.sendBeacon && navigator.sendBeacon(C.endpoint, new Blob([body], { type: 'text/plain' })); } catch (e) { ok = false; }
    if (!ok) {
      try { fetch(C.endpoint, { method: 'POST', body: body, mode: 'cors', keepalive: true, headers: { 'Content-Type': 'text/plain' } }); } catch (e2) { /* sem rede */ }
    }
    // Para o GTM: um evento que pode disparar a conversão do Google Ads (nunca nos testes do número falso).
    if (target === '5511000000000') { return; }
    try {
      w.dataLayer = w.dataLayer || [];
      w.dataLayer.push({ event: 'dmads_contact', dmads_type: type, dmads_target: target });
    } catch (e3) { /* sem dataLayer */ }
  }

  function digits(s) { return String(s || '').replace(/\D+/g, ''); }

  function classify(a) {
    var h = (a.getAttribute('href') || '').trim(), m;
    if (/^tel:/i.test(h)) { return ['phone', digits(h)]; }
    if ((m = /wa\.me\/(\+?\d+)/i.exec(h))) { return ['whatsapp', digits(m[1])]; }
    if (/(api|web)\.whatsapp\.com|^whatsapp:/i.test(h)) { m = /phone=(\+?\d+)/i.exec(h); return ['whatsapp', m ? digits(m[1]) : '']; }
    if (/^mailto:/i.test(h)) { return ['email', '']; }
    return null;
  }

  // Botões que abrem o WhatsApp por JavaScript (ex.: href="javascript:void(0)" + onclick="clicarWhatsApp...()").
  function jsWhats(el) {
    var t = (el.getAttribute('onclick') || '') + ' ' + (el.id || '') + ' ' + (typeof el.className === 'string' ? el.className : '');
    if (!/whats|wpp|zap/i.test(t)) { return null; }
    var cfgNum = '';
    try { cfgNum = (w.WHATSAPP_CONFIG && (w.WHATSAPP_CONFIG.numero || w.WHATSAPP_CONFIG.number || w.WHATSAPP_CONFIG.phone)) || ''; } catch (e) { cfgNum = ''; }
    var own = el.getAttribute('data-numero') || el.getAttribute('data-phone') || '';
    return ['whatsapp', digits(own || cfgNum)];
  }

  d.addEventListener('click', function (ev) {
    if (!ev.target || !ev.target.closest) { return; }
    var a = ev.target.closest('a[href]');
    var c = a ? classify(a) : null;
    if (!c) {
      var el = ev.target.closest('[onclick], a[href^="javascript"], [id*=whats i], [class*=whats i]');
      c = el ? jsWhats(el) : null;
    }
    if (c) { send(c[0], c[1]); }
  }, true);

  d.addEventListener('submit', function (ev) {
    var f = ev.target;
    if (!f || f.nodeName !== 'FORM') { return; }
    if (f.getAttribute('role') === 'search' || f.querySelector('input[type=search]')) { return; }
    send('form', (f.getAttribute('id') || f.getAttribute('name') || '').slice(0, 40));
  }, true);

  // ---- números escritos como texto viram links (só onde o painel ligou a opção) ----
  var RX = /(\(?\b(\d{2})\)?[\s.]*)?\b(9[\s.]?\d{4}|[2-5]\d{3})[\s.-]\d{4}\b/g;
  var SKIP = { A: 1, BUTTON: 1, SCRIPT: 1, STYLE: 1, TEXTAREA: 1, INPUT: 1, SELECT: 1, OPTION: 1, NOSCRIPT: 1, CODE: 1, PRE: 1 };

  function isWa(full, node) {
    if (C.wa && C.wa.indexOf(full) >= 0) { return true; }
    if (full.length !== 13) { return false; } // fixo (8 dígitos) nunca vira WhatsApp sem estar na lista do painel
    var el = node.parentNode, n = 0;
    while (el && n < 2) {
      var tx = (el.textContent || '');
      if (tx.length < 200 && /whats|zap|wpp/i.test(tx)) { return true; }
      // título logo antes do bloco (ex.: "WHATS APP" num elemento irmão)
      var prev = el.previousElementSibling;
      if (prev && (prev.textContent || '').length < 60 && /whats|zap|wpp/i.test(prev.textContent || '')) { return true; }
      el = el.parentNode; n++;
    }
    return false;
  }

  function linkify(root) {
    var walker = d.createTreeWalker(root, 4, null, false), nodes = [], t;
    while ((t = walker.nextNode())) {
      var p = t.parentNode, skip = false;
      while (p && p !== root) {
        if (SKIP[p.nodeName] || (p.isContentEditable)) { skip = true; break; }
        p = p.parentNode;
      }
      if (!skip && RX.test(t.nodeValue)) { nodes.push(t); }
      RX.lastIndex = 0;
    }
    for (var j = 0; j < nodes.length; j++) {
      var node = nodes[j], txt = node.nodeValue, frag = d.createDocumentFragment(), pos = 0, m;
      RX.lastIndex = 0;
      while ((m = RX.exec(txt))) {
        var dd = m[2] || C.ddd || '11';
        var num = digits(m[3]) + digits(m[0].slice(m[0].length - 4));
        var full = '55' + dd + num;
        if (num.length < 8 || num.length > 9) { continue; }
        if (!m[2] && /\s/.test(m[0].charAt(m[0].length - 5))) { continue; } // sem DDD, só aceita 1234-5678 ou 1234.5678
        frag.appendChild(d.createTextNode(txt.slice(pos, m.index)));
        var a = d.createElement('a');
        var wa = isWa(full, node);
        a.href = wa ? 'https://wa.me/' + full : 'tel:+' + full;
        if (wa) { a.target = '_blank'; a.rel = 'noopener'; }
        a.className = 'dmads-link';
        // !important: alguns temas forçam "#caixa > a {display:block; width:16px}" e espremem o texto
        a.style.cssText = 'color:inherit!important;text-decoration:inherit!important;display:inline!important;' +
          'width:auto!important;height:auto!important;float:none!important;position:static!important;' +
          'margin:0!important;padding:0!important;font:inherit!important;line-height:inherit!important;' +
          'background:none!important;border:0!important;';
        a.textContent = m[0];
        frag.appendChild(a);
        pos = m.index + m[0].length;
      }
      if (pos > 0) {
        frag.appendChild(d.createTextNode(txt.slice(pos)));
        node.parentNode.replaceChild(frag, node);
      }
    }
  }

  if (C.linkify) {
    if (d.readyState === 'loading') { d.addEventListener('DOMContentLoaded', function () { linkify(d.body); }); } else { linkify(d.body); }
  }
}(window, document));
