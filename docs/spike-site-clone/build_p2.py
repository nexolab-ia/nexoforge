#!/usr/bin/env python3 -I
"""Throwaway: page 2 (ldfservicios.cl, REFERENCE mode: structure/style only, neutral placeholder copy, no third-party images) -> /tmp/spk/p2.json."""
import sys, json
sys.path.insert(0, '/Users/nayrb/Software/apps/nexoforge/docs/spike-site-clone')
from lib import *
OR, DK, LT, T1, T2 = '#e06f25', '#282b35', '#f3f5f8', '#212121', '#383838'
HF, BF = 'Lato', 'Work Sans'
H = lambda t, lvl='h2', **k: heading(t, lvl, family=HF, weight='600', color=k.pop('color', T1), **k)
P = lambda html, **k: text(html, family=BF, color=k.pop('color', T2), **k)
KICK = lambda t, c=T2, a='left': text(f'<p>{t.upper()}</p>', color=c, family='Montserrat', size='13px', align=a)
BTN = lambda l, u='/contacto/', **k: button(l, u, bg=k.pop('bg', 'transparent'), color=k.pop('color', OR), family='Montserrat', radius='100px', size='13px', **k)
grad = lambda a, b: {'enabled': 'on', 'type': 'linear', 'direction': '135deg', 'stops': [{'position': '0', 'color': a}, {'position': '100', 'color': b}]}
S = []
# hero (no photo: dark gradient stands in for the original background photo)
S.append(section([row([[KICK('Área de servicio', '#ffffff'), H('Servicios profesionales para el hogar y la empresa', 'h1', size='54px', size_phone='34px', color='#ffffff'),
    P('<p>Atendemos a distintos tipos de clientes con un servicio claro y confiable.</p>', color='#ffffff', size='20px'), BTN('Contáctenos', bg=OR, color='#ffffff')]])], pt=170, pb=170, label='Hero', gradient=grad('#2b3a4a', '#6b7d90')))
# services
cards = lambda n: [card(blurb(f'Servicio {n}', '', level='h2', color='#ffffff', bg=OR, body_color='#ffffff'), bg=OR, pad='28px', radius='10px') for n in ('uno', 'dos', 'tres')]
S.append(section([row([[KICK('Soluciones integrales', T2, 'center'), H('Nuestros Servicios', 'h2', size='45px', align='center'), P('<p>Texto de ejemplo que presenta el área de servicios en dos o tres líneas, con un tono neutral y un llamado a ponerse en contacto con el equipo.</p>', align='center')]]),
    row([[c] for c in cards(0)]), row([[BTN('Ver todos', '/servicios/', align='center')]])], bg='#ffffff', label='Servicios'))
# why us (split, light bg; image slot left empty -> placeholder panel)
S.append(section([row([[H('¿Por qué elegirnos?', 'h3', size='34px'), P('<p>Texto de ejemplo que explica en pocas líneas los motivos para elegir a la empresa, con la misma extensión que el original.</p>'), BTN('Contáctanos ⟶', align='left')],
    [card(text('<p>Espacio para imagen</p>', color='#8a93a0', align='center'), bg='#dfe4ea', pad='120px')]])], bg=LT, label='Por qué elegirnos'))
# company
S.append(section([row([[KICK('Lema de ejemplo', '#ffffff'), H('Nuestra Empresa', 'h2', size='34px'), P('<p>Primer párrafo de ejemplo que resume la historia y el enfoque de la empresa en unas tres líneas de texto neutral.</p><p>Segundo párrafo de ejemplo con la propuesta de valor, algo más corto que el anterior.</p>'), BTN('Leer más', '/nosotros/')],
    [card(text('<p>Espacio para imagen</p>', color='#8a93a0', align='center'), bg='#dfe4ea', pad='110px', radius='16px')]])], bg='#ffffff', pt=100, pb=100, label='Empresa'))
# CTA (dark overlay instead of photo)
S.append(section([row([[H('Contáctate directamente con nosotros', 'h2', size='34px', align='center', color='#ffffff'), P('<p>Mensaje de ejemplo que invita a escribir y promete una respuesta rápida.</p>', color='#ffffff', align='center'), BTN('Contáctenos', align='center', bg='transparent', color='#ffffff')]])],
    pt=90, pb=90, label='CTA', gradient=grad('#3a3d48', '#5a5f6e')))
json.dump(create('Referencia: sitio de servicios (clone spike)', S, 'Spike: modo referencia de ldfservicios.cl — estructura y estilo, texto neutro, sin imágenes de terceros.'), open('/tmp/spk/p2.json', 'w'), ensure_ascii=False)
print('sections', len(S), 'bytes', len(json.dumps(S, ensure_ascii=False)))
