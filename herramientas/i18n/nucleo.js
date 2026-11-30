/*
  Traductor de la web (lo usan las páginas /ca, /eu y /gl, y la extracción de textos).

  La web se escribe solo en castellano (web.html). En las versiones en otros idiomas este
  script busca cada bloque de texto (un párrafo, un título, una celda, un botón…), calcula
  una huella de su contenido en castellano y, si el diccionario del idioma la tiene,
  pone la traducción. Vigila la página para traducir también lo que el JavaScript pinta
  después (recomendador, comparador, mensajes de los formularios…).

  Lo que no está en el diccionario se queda en castellano: nunca se rompe nada.

  Variables que lee:
    window.I18N_D     diccionario { huella: traducción en HTML }
    window.I18N_L     idioma ("ca", "eu", "gl")
    window.I18N_MODO  "recoger" para la extracción de textos (no traduce, apunta)
*/
(function () {
  var D = window.I18N_D || {}, L = window.I18N_L || "es", RECOGER = window.I18N_MODO === "recoger";
  var REC = window.I18N_REC = window.I18N_REC || {}, REVISA = !!window.I18N_REVISA;
  var INL = { A: 1, ABBR: 1, B: 1, BR: 1, CITE: 1, CODE: 1, EM: 1, I: 1, IMG: 1, KBD: 1, MARK: 1, Q: 1, S: 1, SMALL: 1, SPAN: 1, STRONG: 1, SUB: 1, SUP: 1, TIME: 1, U: 1, WBR: 1, DEL: 1, INS: 1, BDI: 1 };
  var SALTA = { SCRIPT: 1, STYLE: 1, NOSCRIPT: 1, TEXTAREA: 1, TEMPLATE: 1, IFRAME: 1, CANVAS: 1, VIDEO: 1, AUDIO: 1, svg: 1, SVG: 1 };
  var ATR = ["alt", "title", "placeholder", "aria-label"];
  var META = { description: 1, "og:title": 1, "og:description": 1, "og:image:alt": 1, "twitter:title": 1, "twitter:description": 1 };
  var LETRAS = /[A-Za-zÁÉÍÓÚÜÑáéíóúüñ¿¡]{2,}/;

  function huella(s) { var h = 0x811c9dc5; for (var i = 0; i < s.length; i++) { h ^= s.charCodeAt(i); h = Math.imul(h, 16777619) >>> 0; } return h.toString(36); }
  function limpio(html) {
    return html.replace(/\s+/g, " ").trim()
      .replace(/ href="\/(?:ca|eu|gl)(?=[\/"#?])/g, ' href="').replace(/ href=""/g, ' href="/"')
      .replace(/ aria-current="[^"]*"/g, "");
  }
  function esc(t) { return t.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/ /g, "&nbsp;"); }
  function desc(h) { var d = document.createElement("textarea"); d.innerHTML = h; return d.value; }
  function apunta(k, tipo) { var pl = plantilla(k); if (pl) k = pl.p; if (!REC[k]) REC[k] = { t: tipo, p: {} }; REC[k].p[location.pathname] = 1; }
  /* Busca la traducción; si no está y es texto sin etiquetas, prueba con los números como huecos {0}, {1}… */
  /* Números del texto (no de las etiquetas) como huecos {0}, {1}…: así un mismo texto vale para cualquier cifra */
  function plantilla(k) {
    var n = [], i = 0;
    var p = k.replace(/(<[^>]*>)|\d+(?:[.,]\d+)*/g, function (m, etq) { if (etq) return etq; n.push(m); return "{" + (i++) + "}"; });
    return n.length ? { p: p, n: n } : null;
  }
  function busca(k) {
    var t = D[huella(k)];
    if (t != null) return t;
    var pl = plantilla(k);
    if (pl) { t = D[huella(pl.p)]; if (t != null) return t.replace(/\{(\d+)\}/g, function (m, i) { return pl.n[+i] != null ? pl.n[+i] : m; }); }
    // líneas separadas por <br> que el JavaScript junta (precio y valoración del recomendador)
    if (/<br>/.test(k) && !partido) {
      partido = true; var ls = k.split("<br>"), rr = [];
      for (var j = 0; j < ls.length; j++) { var y = ls[j] ? busca(ls[j]) : ""; if (y == null) { partido = false; return null; } rr.push(y); }
      partido = false; return rr.join("<br>");
    }
    // listas «A, B, C» que el JavaScript monta con opciones sueltas (resumen del recomendador)
    if (k.indexOf("<") < 0 && k.indexOf(", ") > 0 && !partido) {
      partido = true; var ps = k.split(", "), r = [];
      for (var i = 0; i < ps.length; i++) { var x = busca(ps[i]); if (x == null) { partido = false; return null; } r.push(x); }
      partido = false; return r.join(", ");
    }
    return null;
  }
  var partido = false;

  function salta(el) { return SALTA[el.tagName] || el.getAttribute("translate") === "no" || (el.classList && el.classList.contains("notranslate")); }
  function soloEnLinea(el) {
    var hijos = el.getElementsByTagName("*");
    for (var i = 0; i < hijos.length; i++) { var t = hijos[i].tagName; if (!INL[t] && t !== "svg" && t !== "path" && t !== "use" && t !== "g" && t !== "circle" && t !== "rect") return false; }
    return true;
  }
  function tieneTexto(el) { return LETRAS.test(el.textContent || ""); }

  function prefija(raiz) {
    if (RECOGER || L === "es") return;
    var as = raiz.tagName === "A" ? [raiz] : raiz.querySelectorAll ? raiz.querySelectorAll("a[href^='/']") : [];
    for (var i = 0; i < as.length; i++) {
      var a = as[i], h = a.getAttribute("href");
      if (!h || h.charAt(0) !== "/" || h.charAt(1) === "/" || /^\/(ca|eu|gl)(\/|$|[?#])/.test(h) || a.closest("[data-idioma-sel]")) continue;
      var ruta = h.split(/[?#]/)[0];
      if (/\.[a-z0-9]+$/i.test(ruta)) continue; // ficheros: imágenes, php…
      a.setAttribute("href", "/" + L + (ruta === "/" ? "" : ruta) + h.slice(ruta.length));
    }
  }
  function atributos(el) {
    for (var i = 0; i < ATR.length; i++) {
      var v = el.getAttribute && el.getAttribute(ATR[i]);
      if (v && LETRAS.test(v)) traduceAtr(el, ATR[i], v);
    }
    if (el.tagName === "META") {
      var n = el.getAttribute("name") || el.getAttribute("property");
      if (META[n]) { var c = el.getAttribute("content"); if (c && LETRAS.test(c)) traduceAtr(el, "content", c); }
    }
    if (el.tagName === "INPUT" && /^(submit|button)$/i.test(el.type) && el.value && LETRAS.test(el.value)) traduceAtr(el, "value", el.value);
  }
  function traduceAtr(el, a, v) {
    var k = v.replace(/\s+/g, " ").trim(); el.__at = el.__at || {};
    if (el.__at[a] === k) return;
    if (RECOGER) { apunta(k, "atributo"); return; }
    var t = busca(k); if (t != null) { el.__at[a] = t; el.setAttribute(a, t); } else if (REVISA) apunta(k, "atributo");
  }
  function texto(n) {
    var v = n.nodeValue; if (!v || !LETRAS.test(v)) return;
    var k = esc(v.replace(/\s+/g, " ").trim());
    if (n.__hecho === v) return;
    if (RECOGER) { apunta(k, "texto"); return; }
    var t = busca(k); if (t == null) { if (REVISA) apunta(k, "texto"); return; }
    var antes = v.match(/^\s*/)[0], despues = v.match(/\s*$/)[0];
    n.__hecho = n.nodeValue = antes + desc(t) + despues;
  }
  function bloque(el) {
    if (el.querySelector("[id]")) { // trozos que el JavaScript actualiza solos (relojes, contadores): solo el texto suelto
      recorreHijos(el, true); return;
    }
    var k = limpio(el.innerHTML);
    if (el.__hecho === k) return;
    if (RECOGER) { apunta(k, "bloque"); }
    else {
      var t = busca(k);
      if (t == null) { if (REVISA) apunta(k, "bloque"); }
      else el.innerHTML = t;
    }
    // después, los atributos (alt, title…) de lo que hay dentro y los enlaces con el idioma
    var ds = el.getElementsByTagName("*"); for (var i = 0; i < ds.length; i++) atributos(ds[i]);
    prefija(el);
    el.__hecho = limpio(el.innerHTML);
  }
  function recorreHijos(el, soloTexto) {
    for (var c = el.firstChild; c; c = c.nextSibling) {
      if (c.nodeType === 3) texto(c);
      else if (c.nodeType === 1) soloTexto ? (salta(c) || (atributos(c), prefija(c), recorreHijos(c, true))) : recorre(c);
    }
  }
  function recorre(el) {
    if (el.nodeType !== 1 || salta(el)) return;
    if (el.id === "i18n-js") return;
    atributos(el);
    if (el.tagName === "A") prefija(el);
    var propio = false;
    for (var c = el.firstChild; c; c = c.nextSibling) if (c.nodeType === 3 && LETRAS.test(c.nodeValue)) { propio = true; break; }
    if (!INL[el.tagName] && tieneTexto(el) && soloEnLinea(el) && (propio || el.children.length)) {
      bloque(el); return;
    }
    recorreHijos(el, false);
  }
  function datosEstructurados() {
    var ss = document.querySelectorAll('script[type="application/ld+json"]');
    for (var i = 0; i < ss.length; i++) {
      var s = ss[i], txt = s.textContent; if (!txt || s.__hecho === txt) continue;
      try {
        var j = JSON.parse(txt), cambio = false;
        (function va(o) {
          if (Array.isArray(o)) { o.forEach(va); return; }
          if (!o || typeof o !== "object") return;
          for (var k in o) {
            if (typeof o[k] === "string" && /^(name|headline|description|reviewBody|alternateName)$/.test(k) && LETRAS.test(o[k])) {
              var v = o[k].replace(/\s+/g, " ").trim();
              if (RECOGER) apunta(v, "datos"); else { var t = busca(v); if (t != null) { o[k] = t; cambio = true; } else if (REVISA) apunta(v, "datos"); }
            } else if (k === "inLanguage" && !RECOGER && L !== "es") { o[k] = L; cambio = true; }
            else if (k === "item" && typeof o[k] === "string" && !RECOGER && L !== "es" && /^https:\/\/dashcams\.es\//.test(o[k]) && !/^https:\/\/dashcams\.es\/(ca|eu|gl)(\/|$)/.test(o[k])) {
              o[k] = o[k].replace(/^https:\/\/dashcams\.es/, "https://dashcams.es/" + L).replace(/\/$/, ""); cambio = true;
            } else va(o[k]);
          }
        })(j);
        if (cambio) s.textContent = JSON.stringify(j);
        s.__hecho = s.textContent;
      } catch (e) { }
    }
  }

  var cola = [], previsto = false;
  function procesa() {
    previsto = false; var lista = cola; cola = [];
    for (var i = 0; i < lista.length; i++) if (lista[i].isConnected) recorre(lista[i]);
    datosEstructurados();
  }
  function encola(el) {
    // sube hasta el bloque que lo contiene, para traducir la frase entera y no un trozo
    while (el && el.parentElement && (INL[el.tagName] || el.nodeType !== 1)) el = el.parentElement;
    if (el && el.nodeType === 1) { cola.push(el); if (!previsto) { previsto = true; Promise.resolve().then(procesa); } }
  }
  function arranca() {
    recorre(document.documentElement); datosEstructurados();
    new MutationObserver(function (ms) {
      for (var i = 0; i < ms.length; i++) {
        var m = ms[i], t = m.target;
        if (m.type === "characterData") encola(t.parentElement);
        else if (m.type === "attributes") { if (t.__at && t.__at[m.attributeName] === t.getAttribute(m.attributeName)) continue; atributos(t); }
        else encola(t);
      }
    }).observe(document.documentElement, { subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: ATR.concat(["content", "value"]) });
  }
  window.I18N_huella = huella; window.I18N_limpio = limpio; window.I18N_plantilla = plantilla;
  window.I18N_repasa = function () { recorre(document.documentElement); datosEstructurados(); };
  if (document.readyState === "loading") {
    // traduce lo que ya está y lo que vaya llegando mientras se carga la página
    var obs = new MutationObserver(function (ms) { for (var i = 0; i < ms.length; i++) for (var j = 0; j < ms[i].addedNodes.length; j++) { var n = ms[i].addedNodes[j]; if (n.nodeType === 1) encola(n); else if (n.nodeType === 3) encola(n.parentElement); } });
    obs.observe(document, { childList: true, subtree: true });
    document.addEventListener("DOMContentLoaded", function () { obs.disconnect(); arranca(); });
  } else arranca();
})();
