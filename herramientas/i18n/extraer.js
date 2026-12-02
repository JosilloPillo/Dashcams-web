/*
  Saca todos los textos de la web en castellano (o, con --revisar ca, los que faltan por traducir).

  Uso:
    node herramientas/i18n/extraer.js              -> i18n/es.json (todos los textos, con su huella y páginas)
    node herramientas/i18n/extraer.js --revisar ca -> lista los textos que en /ca siguen en castellano

  Recorre cada página y juega con lo que pinta el JavaScript: el recomendador (muchas rutas
  de respuestas), el comparador (todos los modelos), los filtros del blog, los formularios
  vacíos (mensajes de error) y el menú.
*/
const http = require('http');
const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

const RAIZ = path.resolve(__dirname, '..', '..');
const FUENTE = path.join(RAIZ, 'web.html');
const NUCLEO = fs.readFileSync(path.join(__dirname, 'nucleo.js'), 'utf8');
const PUERTO = 8124;
const revisar = process.argv.includes('--revisar') ? process.argv[process.argv.indexOf('--revisar') + 1] : null;
const TIPOS = { '.webp': 'image/webp', '.png': 'image/png', '.jpg': 'image/jpeg', '.woff': 'font/woff', '.ico': 'image/x-icon', '.svg': 'image/svg+xml', '.js': 'text/javascript' };

const servidor = http.createServer((req, res) => {
  let ruta = decodeURIComponent(req.url.split('?')[0]);
  if (ruta === '/' || /^\/((ca|eu|gl)(\/[a-z0-9-]+)?|[a-z0-9-]+)$/.test(ruta)) {
    res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
    return res.end(fs.readFileSync(FUENTE));
  }
  ruta = ruta.replace(/^\/(ca|eu|gl)\//, '/');
  const f = path.join(RAIZ, path.normalize(ruta));
  if (f.startsWith(RAIZ) && fs.existsSync(f) && fs.statSync(f).isFile()) {
    res.writeHead(200, { 'Content-Type': TIPOS[path.extname(f)] || 'application/octet-stream' });
    return res.end(fs.readFileSync(f));
  }
  res.writeHead(404); res.end('no');
});

async function juega(pag, v) {
  // Menú abierto (en móvil) y aviso de cookies visible
  await pag.evaluate(() => { document.querySelector('nav.top')?.classList.add('abierto'); const a = document.getElementById('cookies-aviso'); if (a) a.hidden = false; });
  if (v === 'recomendaciones') {
    // Comparador: todos los modelos en las dos columnas
    await pag.evaluate(async () => {
      const espera = () => new Promise(r => setTimeout(r, 5));
      for (const id of ['c1', 'c2']) {
        const s = document.getElementById(id); if (!s) continue;
        for (let i = 0; i < s.options.length; i++) { s.selectedIndex = i; s.dispatchEvent(new Event('change', { bubbles: true })); await espera(); }
      }
    });
    // Recomendador: muchas rutas de respuestas al azar
    for (let n = 0; n < 120; n++) {
      await pag.evaluate(async (semilla) => {
        let x = semilla * 9301 + 49297; const azar = () => { x = (x * 9301 + 49297) % 233280; return x / 233280; };
        const espera = () => new Promise(r => setTimeout(r, 5));
        const gq = document.getElementById('gq'); if (!gq) return;
        // vuelve al principio si hay botón de empezar de nuevo
        const otra = [...gq.querySelectorAll('button')].find(b => /de nuevo|otra vez|empezar/i.test(b.textContent)); if (otra) { otra.click(); await espera(); }
        for (let paso = 0; paso < 15; paso++) {
          const ops = [...gq.querySelectorAll('button.opt')];
          if (!ops.length) break;
          const sig = [...gq.querySelectorAll('button:not(.opt)')].find(b => /ver recomendaciones|siguiente|continuar/i.test(b.textContent));
          if (sig) { ops.forEach(b => { if (azar() < .4) b.click(); }); await espera(); sig.click(); }
          else ops[Math.floor(azar() * ops.length)].click();
          await espera();
        }
        // en resultados: botones de ver más / atrás
        [...gq.querySelectorAll('button')].filter(b => /más|todos/i.test(b.textContent)).forEach(b => b.click());
      }, n + 1);
    }
  }
  if (v === 'tienda') {
    // Tienda: avisos, carrito con venta cruzada, código, envío gratis, quitar y vaciar
    await pag.evaluate(async () => {
      const espera = (ms) => new Promise(r => setTimeout(r, ms || 40));
      const art = document.querySelector('.ti-prod');
      art.querySelector('.ti-anadir').click(); await espera();
      art.querySelector('.ti-tallas input').click(); art.querySelector('.ti-anadir').click(); await espera();
      document.getElementById('ti-abrir').click(); await espera();
      const cod = document.querySelector('.ti-cod summary'); if (cod) cod.click();
      const ci = document.getElementById('ti-codigo'); if (ci) { ci.value = 'PRUEBA'; ci.dispatchEvent(new Event('input', { bubbles: true })); await espera(); }
      const cruz = document.querySelector('.ti-cruz button'); if (cruz) { cruz.click(); await espera(); }
      for (const b of document.querySelectorAll('#ti-car-cuerpo [data-a="+"]')) { b.click(); await espera(); }
      for (const b of [...document.querySelectorAll('#ti-car-cuerpo [data-a="x"]')]) { b.click(); await espera(); }
      for (const b of [...document.querySelectorAll('#ti-car-cuerpo [data-a="x"]')]) { b.click(); await espera(); }
      // solo llaveros (envío 1,99)
      document.querySelectorAll('.ti-prod')[1].querySelector('.ti-anadir').click(); await espera();
      document.getElementById('ti-cerrar').click(); await espera(1500);
    });
  }
  if (v === 'blog') {
    await pag.evaluate(async () => {
      const espera = () => new Promise(r => setTimeout(r, 10));
      const mas = document.getElementById('blog-mas'); if (mas && !mas.hidden) { mas.click(); await espera(); }
      for (const b of document.querySelectorAll('#temas button')) { b.click(); await espera(); }
      const q = document.getElementById('blog-buscar'); if (q) { q.value = 'zzzz'; q.dispatchEvent(new Event('input', { bubbles: true })); await espera(); q.value = ''; q.dispatchEvent(new Event('input', { bubbles: true })); }
    });
  }
  // Formularios: enviar vacíos y con un correo mal escrito para ver los mensajes
  await pag.evaluate(async () => {
    const espera = () => new Promise(r => setTimeout(r, 30));
    for (const f of document.querySelectorAll('form')) {
      if (f.closest('[hidden]')) continue;
      f.querySelectorAll('input[type=email]').forEach(i => i.value = 'correo-mal');
      const b = f.querySelector('button[type=submit],button:not([type]),input[type=submit]');
      f.noValidate = true; if (b) b.click(); else f.requestSubmit && f.requestSubmit(); await espera();
      f.querySelectorAll('input[type=email]').forEach(i => i.value = 'prueba@ejemplo.com');
      f.querySelectorAll('input[type=checkbox]').forEach(i => i.checked = true);
      f.querySelectorAll('input[type=text],textarea').forEach(i => { if (!i.value) i.value = 'Prueba'; });
      if (b) b.click(); await espera();
    }
  });
  await pag.waitForTimeout(400);
}

(async () => {
  await new Promise(r => servidor.listen(PUERTO, '127.0.0.1', r));
  const nav = await chromium.launch({ args: ['--host-resolver-rules=MAP dashcams.es 127.0.0.1'] });
  const ctx = await nav.newContext({ viewport: { width: 1280, height: 900 } });
  const L = revisar || 'es';
  if (!revisar) await ctx.addInitScript(`window.I18N_MODO="recoger";${NUCLEO}`);
  else await ctx.addInitScript(`window.I18N_REVISA=1;`);
  const pag = await ctx.newPage();
  const errores = [];
  pag.on('pageerror', e => errores.push(e.message));
  await pag.route(/^https?:\/\/(?!dashcams\.es:)/, r => r.abort());
  const BASE = `http://dashcams.es:${PUERTO}`;
  await pag.goto(BASE + (L === 'es' ? '/' : '/' + L));
  const rec = {};
  const vistas = await pag.evaluate(() => [...new Set([...document.querySelectorAll('[data-view]')].map(e => e.getAttribute('data-view')))].map(v => ({ v, ruta: window.enlace(v) })));
  for (const { v, ruta } of vistas) {
    await pag.goto(BASE + (v === 'no-encontrada' ? (L === 'es' ? '' : '/' + L) + '/esta-pagina-no-existe' : ruta));
    await pag.waitForTimeout(300);
    await juega(pag, v);
    const r = await pag.evaluate(() => window.I18N_REC || {});
    for (const [k, o] of Object.entries(r)) { if (!rec[k]) rec[k] = { t: o.t, p: {} }; Object.assign(rec[k].p, o.p); }
    process.stdout.write('.');
  }
  console.log();
  // Para revisar, el traductor recoge lo que NO encontró (ver nucleo: I18N_REVISA)
  const lista = Object.entries(rec).map(([k, o]) => ({ k, t: o.t, p: Object.keys(o.p).map(x => x.replace(/^\/(ca|eu|gl)(?=\/|$)/, '') || '/') }));
  if (!revisar) {
    // Textos sin etiquetas con números: se guardan como plantilla ({0}, {1}…) para que valgan para cualquier número
    const vistos = new Map();
    for (const e of lista) {
      const pl = e.k;
      const prev = vistos.get(pl);
      if (prev) { prev.p = [...new Set(prev.p.concat(e.p))]; continue; }
      vistos.set(pl, { k: pl, t: e.t, p: e.p });
    }
    const huella = s => { let h = 0x811c9dc5; for (let i = 0; i < s.length; i++) { h ^= s.charCodeAt(i); h = Math.imul(h, 16777619) >>> 0; } return h.toString(36); };
    const sal = [...vistos.values()].map(e => ({ id: huella(e.k), k: e.k, t: e.t, p: e.p.sort() }));
    fs.mkdirSync(path.join(RAIZ, 'i18n'), { recursive: true });
    fs.writeFileSync(path.join(RAIZ, 'i18n', 'es.json'), JSON.stringify(sal, null, 1));
    const pal = sal.reduce((n, e) => n + (e.k.replace(/<[^>]+>/g, ' ').match(/[A-Za-zÁÉÍÓÚÜÑáéíóúüñ]+/g) || []).length, 0);
    console.log(`i18n/es.json: ${sal.length} textos, unas ${pal} palabras`);
  } else {
    fs.writeFileSync(path.join(RAIZ, 'i18n', `faltan-${revisar}.json`), JSON.stringify(lista, null, 1));
    console.log(`Faltan en ${revisar}: ${lista.length} textos (i18n/faltan-${revisar}.json)`);
  }
  if (errores.length) console.log('ERRORES DE JAVASCRIPT:', [...new Set(errores)].slice(0, 10));
  await nav.close(); servidor.close();
})();
