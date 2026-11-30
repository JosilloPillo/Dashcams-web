"""Prepara los lotes de traducción y monta los diccionarios.

  python3 herramientas/i18n/lotes.py exportar    -> i18n/lotes/NN.txt   (id, texto con etiquetas abreviadas <1>…</1>)
  python3 herramientas/i18n/lotes.py montar      -> i18n/ca.json, eu.json, gl.json a partir de i18n/trad/*.tsv
                                                    (columnas: id, ca, eu, gl; «=» significa igual que en castellano)
"""
import json, re, sys, os, glob
R = os.path.join(os.path.dirname(__file__), '..', '..')
ETQ = re.compile(r'<(/?)([a-zA-Z][a-zA-Z0-9]*)([^>]*?)(/?)>')
VACIAS = {'br', 'img', 'wbr', 'input', 'hr'}

def abrevia(k):
    """Cambia cada etiqueta por <n>, </n> o <n/> para que el traductor no tenga que copiar atributos."""
    pila, n, tags = [], 0, {}
    def f(m):
        nonlocal n
        cierre, nom = m.group(1), m.group(2).lower()
        if cierre:
            i = pila.pop() if pila else 0
            return f'</{i}>'
        n += 1; tags[n] = m.group(0)
        if nom in VACIAS or m.group(4): return f'<{n}/>'
        pila.append(n); return f'<{n}>'
    return ETQ.sub(f, k), tags

def expande(t, k):
    _, tags = abrevia(k)
    nombres = {i: re.match(r'<([a-zA-Z0-9]+)', v).group(1) for i, v in tags.items()}
    def f(m):
        c, i, v = m.group(1), int(m.group(2)), m.group(3)
        if i not in tags: raise ValueError(f'etiqueta {i} no existe')
        if c: return f'</{nombres[i]}>'
        return tags[i]
    return re.sub(r'<(/?)(\d+)(/?)>', f, t)

if __name__ == '__main__':
    es = json.load(open(os.path.join(R, 'i18n', 'es.json'), encoding='utf-8'))
    if sys.argv[1] == 'exportar':
        hechos = set()
        for f in glob.glob(os.path.join(R, 'i18n', 'trad', '*.tsv')):
            hechos |= {l.split('\t')[0] for l in open(f, encoding='utf-8') if l.strip()}
        pend = [e for e in es if e['id'] not in hechos]
        for f in glob.glob(os.path.join(R, 'i18n', 'lotes', '*.txt')): os.remove(f)
        lote, w, n = [], 0, 0
        def guarda():
            global n
        salida = []
        for e in pend:
            a, _ = abrevia(e['k']); lote.append(f"{e['id']}\t{a}")
            w += len(re.findall(r'[A-Za-zÁÉÍÓÚÜÑáéíóúüñ]+', re.sub(r'<[^>]+>', ' ', a)))
            if w > 1500: salida.append(lote); lote, w = [], 0
        if lote: salida.append(lote)
        for i, l in enumerate(salida, 1):
            open(os.path.join(R, 'i18n', 'lotes', f'{i:02d}.txt'), 'w', encoding='utf-8').write('\n'.join(l) + '\n')
        print(f'{len(pend)} textos pendientes en {len(salida)} lotes')
    elif sys.argv[1] == 'montar':
        porid = {e['id']: e for e in es}
        dic = {'ca': {}, 'eu': {}, 'gl': {}}; malos = []
        for f in sorted(glob.glob(os.path.join(R, 'i18n', 'trad', '*.tsv'))):
            for nl, l in enumerate(open(f, encoding='utf-8'), 1):
                l = l.rstrip('\n')
                if not l.strip(): continue
                c = l.split('\t')
                if len(c) != 4 or c[0] not in porid: malos.append(f'{os.path.basename(f)}:{nl} {c[0]} ({len(c)} columnas)'); continue
                k = porid[c[0]]['k']
                for lg, t in zip(('ca', 'eu', 'gl'), c[1:]):
                    t = t.strip()
                    if t == '=': t = k
                    else:
                        try: t = expande(t, k)
                        except Exception as ex: malos.append(f'{os.path.basename(f)}:{nl} {lg}: {ex}'); continue
                        # mismos huecos {0}… y mismas etiquetas que el original
                        if sorted(re.findall(r'\{\d+\}', t)) != sorted(re.findall(r'\{\d+\}', k)): malos.append(f'{os.path.basename(f)}:{nl} {lg}: huecos distintos')
                        if sorted(re.findall(r'<[a-zA-Z][^>]*>', t)) != sorted(re.findall(r'<[a-zA-Z][^>]*>', k)): malos.append(f'{os.path.basename(f)}:{nl} {lg}: etiquetas distintas')
                    dic[lg][c[0]] = t
        # Textos que no salen solos en la página pero que el traductor necesita (p. ej. trozos de listas)
        def huella(t):
            h = 0x811c9dc5
            for ch in t.encode('utf-16-le').decode('utf-16-le'):
                for u in ([ord(ch)] if ord(ch) < 0x10000 else [0xD800 + ((ord(ch) - 0x10000) >> 10), 0xDC00 + ((ord(ch) - 0x10000) & 0x3FF)]):
                    h ^= u; h = (h * 16777619) & 0xFFFFFFFF
            n, out = h, ''
            while True:
                n, r = divmod(n, 36); out = '0123456789abcdefghijklmnopqrstuvwxyz'[r] + out
                if not n: break
            return out
        ex = os.path.join(R, 'i18n', 'trad', 'extra.txt')
        if os.path.exists(ex):
            for l in open(ex, encoding='utf-8'):
                c = l.rstrip('\n').split('\t')
                if len(c) == 4 and not c[0].startswith('#'):
                    for lg, t in zip(('ca', 'eu', 'gl'), c[1:]): dic[lg][huella(c[0])] = c[0] if t == '=' else t
        for lg, d in dic.items():
            json.dump(d, open(os.path.join(R, 'i18n', f'{lg}.json'), 'w', encoding='utf-8'), ensure_ascii=False, indent=0)
        print({lg: len(d) for lg, d in dic.items()}, 'de', len(es))
        if malos: print('REVISAR:\n' + '\n'.join(malos[:60]))
