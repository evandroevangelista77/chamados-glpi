#!/usr/bin/env python3
"""
Monta o Manual da Central de Chamados (um único HTML com as imagens embutidas), no modelo do manual da Central de Ajuda.

  python3 docs/manual/build.py

Lê docs/manual/parts/*.html (1ª linha: <!--id|Título-->), as capturas de docs/manual-img/ e os marcadores numerados de
docs/manual-pins.txt (linha "nome|x,y;x,y;..." em % da imagem). No conteúdo:  [[fig:nome|Legenda]]  insere a figura com os
números; [[flow:A>B>C]] insere uma trilha de etapas. Grava em ~/Desktop/Manual da Central de Chamados para GLPI.html.
"""
import base64
import glob
import html
import os
import re

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.dirname(os.path.dirname(HERE))
IMG = os.path.join(ROOT, 'docs', 'manual-img')
PINS = os.path.join(ROOT, 'docs', 'manual-pins.txt')
OUT = os.path.expanduser('~/Desktop/Manual da Central de Chamados para GLPI.html')
VERSION = re.search(r"PLUGIN_CHAMADOS_VERSION', '([^']+)'", open(os.path.join(ROOT, 'setup.php'), encoding='utf-8').read()).group(1)

COLORS = ['#3b82f6', '#8b5cf6', '#f59e0b', '#22c55e', '#06b6d4', '#ec4899', '#ef4444', '#64748b']


def b64(path):
    mime = 'image/png' if path.endswith('.png') else 'image/jpeg'
    with open(path, 'rb') as fh:
        return f'data:{mime};base64,' + base64.b64encode(fh.read()).decode()


def pins():
    out = {}
    for line in open(PINS, encoding='utf-8'):
        line = line.strip()
        if '|' in line:
            name, pts = line.split('|', 1)
            out[name] = [tuple(float(v) for v in p.split(',')) for p in pts.split(';') if p]
    return out


PIN = pins()


def figure(m):
    name, caption = m.group(1), m.group(2)
    narrow = name.endswith('-n')
    path = next((p for p in (os.path.join(IMG, name + e) for e in ('.jpg', '.png')) if os.path.isfile(p)), None)
    if not path:
        raise SystemExit(f'imagem não encontrada: {name}')
    dots = ''.join(f'<i class="pin" style="left:{x:.1f}%;top:{y:.1f}%">{i}</i>' for i, (x, y) in enumerate(PIN.get(name, []), 1))
    cap = html.escape(re.sub(r'<[^>]+>', '', caption))
    cls = ' class="narrow"' if narrow else ''
    return (f'<figure{cls}><div class="frame"><img loading="lazy" alt="{cap}" src="{b64(path)}">{dots}</div>'
            f'<figcaption>{caption}</figcaption></figure>')


def flow(m):
    steps = [s.strip() for s in m.group(1).split('>')]
    return '<div class="flow">' + '<i>→</i>'.join(f'<span style="--c:{COLORS[i % len(COLORS)]}">{html.escape(s)}</span>' for i, s in enumerate(steps)) + '</div>'


def build():
    toc, out = [], []
    used = set()
    for path in sorted(glob.glob(os.path.join(HERE, 'parts', '*.html'))):
        raw = open(path, encoding='utf-8').read()
        m = re.match(r'<!--([\w-]+)\|([^>]+?)-->\s*', raw)
        if not m:
            raise SystemExit(f'{path}: falta a primeira linha <!--id|Título-->')
        sid, title, body = m.group(1), m.group(2), raw[m.end():]
        toc.append(f'<a href="#{sid}">{html.escape(title)}</a>')
        for h in re.findall(r'<h3>([0-9A-Z]+\.\d+ [^<]+)</h3>', body):
            hid = sid + '-' + h.split(' ')[0].replace('.', '-').lower()
            body = body.replace(f'<h3>{h}</h3>', f'<h3 id="{hid}">{h}</h3>', 1)
            toc.append(f'<a class="sub" href="#{hid}">{html.escape(h)}</a>')
        used.update(re.findall(r'\[\[fig:([\w-]+)\|', body))
        body = re.sub(r'\[\[fig:([\w-]+)\|([^\]]+)\]\]', figure, body)
        body = re.sub(r'\[\[flow:([^\]]+)\]\]', flow, body)
        out.append(f'<section id="{sid}"><h2>{html.escape(title)}</h2>{body}</section>')
    css = open(os.path.join(HERE, 'style.css'), encoding='utf-8').read()
    logo = b64(os.path.join(HERE, 'brand', 'logo.png'))
    flogo = b64(os.path.join(HERE, 'brand', 'flogo.png'))
    spy = ("<script>(function(){var l=[].slice.call(document.querySelectorAll('nav.toc a'));var s=l.map(function(a){return document.querySelector(a.getAttribute('href'))});"
           "function spy(){var y=window.scrollY+140,c=null;s.forEach(function(e,i){if(e&&e.offsetTop<=y)c=i});l.forEach(function(a,i){a.style.fontWeight=(i===c)?'700':'';"
           "a.style.color=(i===c)?'#2563eb':''})}window.addEventListener('scroll',spy,{passive:true});spy();})();</script>")
    page = f"""<!doctype html>
<html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Manual — Central de Chamados (GLPI)</title><style>{css}</style></head>
<body>
<header class="top"><div class="in"><img class="logo" src="{logo}" alt="Oakmont Group"><div class="txt"><small>Oakmont Group · Atendimento · GLPI 11 e 12</small><h1>Manual da Central de Chamados</h1><p>A fila de atendimento no padrão OAK: painel com indicadores, filtros e período, Tabela principal com SLA e pendências, colunas escolhidas, relatórios em Excel e PDF, a ficha do chamado com tudo o que é preciso para atender (assumir, responder, pendenciar, classificar, solucionar), o Novo chamado guiado, os motivos de pendência, o diagnóstico de SLA e a configuração. Versão: Central de Chamados {VERSION} · compatível com GLPI 11 e 12 · integra Central de Ajuda, Escalations, Fields, moreticket e Tag.</p></div></div></header>
<div class="wrap"><nav class="toc"><b>Conteúdo</b>{''.join(toc)}</nav><main>{''.join(out)}</main></div>
<footer><img class="flogo" src="{flogo}" alt="Oakmont Group">Manual da Central de Chamados · plugin Central de Chamados versão {VERSION} (GLPI 11 e 12) · telas capturadas no GLPI 12 do laboratório, com a cópia das entidades e do catálogo ITIL da produção e com chamados de demonstração [Demo]. Se a sua instalação for de outra versão, algumas telas podem ter pequenas diferenças.</footer>{spy}</body></html>"""
    with open(OUT, 'w', encoding='utf-8') as fh:
        fh.write(page)
    missing = sorted(set(PIN) - used)
    print(f'ok: {OUT} ({len(page) // 1024} KB, {len(used)} figuras)' + (f' · capturas não usadas: {", ".join(missing)}' if missing else ''))


if __name__ == '__main__':
    build()
