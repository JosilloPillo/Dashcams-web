/*
  Genera las páginas publicables a partir de web.html (la fuente que se edita).

  Uso:  node herramientas/generar.js

  Crea:
    index.html            portada
    paginas/<ruta>.html   una página por sección y por artículo (/blog, /viofo-a329…)
    404.html              página de error
    sitemap.xml           solo con las páginas que deben salir en Google
    i18n/<l>.js           diccionario + traductor de cada idioma (si existe i18n/<l>.json)
    paginas/<l>/…         las mismas páginas en catalán (ca), euskera (eu) y gallego (gl)

  Cada página lleva ya escritos su título, descripción, dirección canónica, imagen para
  redes sociales, datos estructurados y el contenido visible, para que Google, WhatsApp,
  Facebook, etc. la lean sin tener que ejecutar JavaScript. El JavaScript de la web sigue
  funcionando igual encima.
*/
const http = require('http');
const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

const RAIZ = path.resolve(__dirname, '..');
const FUENTE = path.join(RAIZ, 'web.html');
const PUERTO = 8123;
const IDIOMAS = ['ca', 'eu', 'gl'].filter(l => fs.existsSync(path.join(RAIZ, 'i18n', l + '.json')));
const crypto = require('crypto');
// Con I18N_PUBLICO=1 las versiones en otros idiomas se anuncian (selector, hreflang, sitemap). Sin él, existen pero en «noindex».
const PUBLICO = process.env.I18N_PUBLICO === '1';
const TIPOS = { '.js': 'text/javascript', '.webp': 'image/webp', '.png': 'image/png', '.jpg': 'image/jpeg', '.woff': 'font/woff', '.ico': 'image/x-icon', '.svg': 'image/svg+xml' };

const servidor = http.createServer((req, res) => {
  let ruta = decodeURIComponent(req.url.split('?')[0]);
  if (ruta === '/' || /^\/((ca|eu|gl)(\/[a-z0-9-]+)?|[a-z0-9-]+)$/.test(ruta)) {
    res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
    return res.end(fs.readFileSync(FUENTE, 'utf8').replace(/__I18N_PUBLICO__/g, PUBLICO ? 'si' : 'no'));
  }
  ruta = ruta.replace(/^\/(ca|eu|gl)\/(?!i18n)/, '/');
  const f = path.join(RAIZ, path.normalize(ruta));
  if (f.startsWith(RAIZ) && fs.existsSync(f) && fs.statSync(f).isFile()) {
    res.writeHead(200, { 'Content-Type': TIPOS[path.extname(f)] || 'application/octet-stream' });
    return res.end(fs.readFileSync(f));
  }
  res.writeHead(404); res.end('no');
});

// Diccionario de cada idioma: huella del texto en castellano -> traducción, más el traductor
const NUCLEO = fs.readFileSync(path.join(RAIZ, 'herramientas', 'i18n', 'nucleo.js'), 'utf8');
let VERSION = '';
for (const l of IDIOMAS) {
  const d = JSON.parse(fs.readFileSync(path.join(RAIZ, 'i18n', l + '.json'), 'utf8'));
  const js = `window.I18N_L=${JSON.stringify(l)};window.I18N_D=${JSON.stringify(d)};\n${NUCLEO}`;
  fs.writeFileSync(path.join(RAIZ, 'i18n', l + '.js'), js);
  VERSION += js;
}
VERSION = crypto.createHash('md5').update(VERSION).digest('hex').slice(0, 8);

(async () => {
  await new Promise(r => servidor.listen(PUERTO, '127.0.0.1', r));
  const nav = await chromium.launch({ args: ['--host-resolver-rules=MAP dashcams.es 127.0.0.1'] });
  const pag = await nav.newPage({ viewport: { width: 1280, height: 900 } });
  const errores = [];
  pag.on('pageerror', e => errores.push(e.message));
  // Nada de fuera: la tienda y YouTube se cargan luego en el navegador del visitante
  await pag.route(/^https?:\/\/(?!dashcams\.es:)/, r => r.abort());
  const BASE = `http://dashcams.es:${PUERTO}`;

  await pag.goto(BASE + '/');
  const vistas = await pag.evaluate(() => {
    const vs = [...new Set([...document.querySelectorAll('[data-view]')].map(e => e.getAttribute('data-view')))];
    return vs.map(v => ({ v, ruta: window.enlace(v) }));
  });

  fs.rmSync(path.join(RAIZ, 'paginas'), { recursive: true, force: true });
  fs.mkdirSync(path.join(RAIZ, 'paginas'));
  const mapa = [];
  for (const l of ['es', ...IDIOMAS]) {
  if (l !== 'es') fs.mkdirSync(path.join(RAIZ, 'paginas', l));
  for (const { v, ruta } of vistas) {
    if (l !== 'es' && v === 'no-encontrada') continue;
    const r = l === 'es' ? ruta : '/' + l + (ruta === '/' ? '' : ruta);
    await pag.goto(BASE + (v === 'no-encontrada' ? '/esta-pagina-no-existe' : r));
    await pag.waitForTimeout(l === 'es' ? 250 : 400);
    const datos = await pag.evaluate(() => {
      // Limpia lo que el JavaScript vuelve a crear al cargar
      document.querySelectorAll('input[name="web"], .sent').forEach(e => e.remove());
      // Cada página lleva solo su contenido: nada de copias ocultas de las demás páginas
      document.querySelectorAll('[data-view]').forEach(e => { if (e.hidden) e.remove(); });
      document.querySelector('nav.top')?.classList.remove('abierto');
      document.getElementById('i18n-js')?.remove(); // lo vuelve a poner el cargador de la página
      const av = document.getElementById('cookies-aviso'); if (av) av.hidden = true; // lo muestra el JavaScript si hace falta
      const robots = document.querySelector('meta[name="robots"]');
      return {
        html: '<!DOCTYPE html>\n' + document.documentElement.outerHTML + '\n',
        indexable: !robots || !/noindex/.test(robots.content),
        canonica: document.querySelector('link[rel="canonical"]').href,
        fecha: (() => { try { const j = JSON.parse(document.getElementById('ld-pagina').textContent); const a = (j['@graph'] || []).find(x => x.datePublished) || {}; return a.dateModified || a.datePublished; } catch (e) { return null; } })(),
        titulo: document.title
      };
    });
    // El texto de los artículos ya está en la página: no hace falta repetirlo dentro del JavaScript
    datos.html = datos.html.replace(/cuerpo:`[\s\S]*?`/g, 'cuerpo:""').replace(/__I18N_V__/g, VERSION).replace(/__I18N_PUBLICO__/g, PUBLICO ? 'si' : 'no');
    const destino = l !== 'es' ? path.join('paginas', l, (v === 'inicio' ? 'index' : ruta.slice(1)) + '.html')
      : v === 'inicio' ? 'index.html' : v === 'no-encontrada' ? '404.html' : path.join('paginas', ruta.slice(1) + '.html');
    fs.writeFileSync(path.join(RAIZ, destino), datos.html);
    if (datos.indexable && v !== 'no-encontrada') mapa.push({ loc: datos.canonica, fecha: datos.fecha });
    if (l === 'es' || v === 'inicio') console.log(destino.padEnd(42), datos.indexable ? '' : '(noindex)', datos.titulo);
  }
  }

  const hoy = new Date().toISOString().slice(0, 10);
  // Cada dirección lleva sus versiones en los demás idiomas (hreflang)
  const alt = loc => { const r = loc.replace(/^https:\/\/dashcams\.es/, '').replace(/^\/(ca|eu|gl)(?=\/|$)/, '') || '/';
    return ['es', ...IDIOMAS].map(l => `<xhtml:link rel="alternate" hreflang="${l}" href="https://dashcams.es${l === 'es' ? r : '/' + l + (r === '/' ? '' : r)}"/>`).join('') +
      `<xhtml:link rel="alternate" hreflang="x-default" href="https://dashcams.es${r}"/>`; };
  const xml = '<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">\n' +
    mapa.map(u => `  <url><loc>${u.loc}</loc><lastmod>${u.fecha || hoy}</lastmod>${IDIOMAS.length && PUBLICO ? alt(u.loc) : ''}</url>`).join('\n') + '\n</urlset>\n';
  fs.writeFileSync(path.join(RAIZ, 'sitemap.xml'), xml);
  console.log(`\nsitemap.xml: ${mapa.length} páginas`);
  if (errores.length) { console.log('ERRORES DE JAVASCRIPT:', [...new Set(errores)]); process.exitCode = 1; }
  await nav.close(); servidor.close();
})();
