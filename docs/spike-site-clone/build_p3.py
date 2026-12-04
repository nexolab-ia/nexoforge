#!/usr/bin/env python3 -I
"""Throwaway: page 3 (mckalf.cl, REFERENCE mode: structure/style only, neutral placeholder copy, no third-party images) -> /tmp/spk/p3.json."""
import sys, json
sys.path.insert(0, '/Users/nayrb/Software/apps/nexoforge/docs/spike-site-clone')
from lib import *
BG, BG2, CARD, RED, TXT, MUT = '#0f1115', '#161920', '#1e222b', '#e30613', '#f8f9fa', '#e2e8f0'
HF, BF = 'Montserrat', 'Inter'
H = lambda t, lvl='h2', **k: heading(t, lvl, family=HF, weight='800', color=k.pop('color', TXT), **k)
P = lambda html, **k: text(html, family=BF, color=k.pop('color', MUT), **k)
KICK = lambda t, a='center': text(f'<p>{t.upper()}</p>', color=RED, family=HF, size='12px', align=a)
BTN = lambda l, u, **k: button(l, u, bg=k.pop('bg', RED), color='#ffffff', family=BF, radius='8px', size='15px', **k)
grad = lambda d, a, b: {'enabled': 'on', 'type': 'linear', 'direction': d, 'stops': [{'position': '0', 'color': a}, {'position': '100', 'color': b}]}
C = lambda n, bg=CARD: card(n, bg=bg, pad='24px', radius='12px')
S = []
# hero (gradient instead of the original truck photo)
S.append(section([row([[KICK('Empresa de ejemplo • Servicios', 'left'), H('SOMOS TU ALIADO EN SERVICIOS DE EJEMPLO PARA TU EMPRESA.', 'h1', size='64px', size_phone='34px'),
    P('<p>Texto de ejemplo que presenta la propuesta de la empresa en dos o tres líneas, con la misma extensión que el texto original.</p>', size='20px'),
    BTN('Contáctanos ahora', '#contacto'), BTN('Nuestras líneas de servicio', '#servicios', bg='#1e222b')]])], bg=BG, pt=200, pb=140, label='Hero', gradient=grad('90deg', 'rgba(10,12,16,0.95)', 'rgba(227,6,19,0.55)')))
# stats
S.append(section([row([[heading('00', 'h2', size='34px', color=RED, family=HF, weight='800'), P('<p>Dato clave de ejemplo</p>')] for _ in range(4)])], bg=BG2, pt=50, pb=50, label='Cifras'))
# nosotros
S.append(section([row([[KICK('Sobre nosotros'), H('Título de ejemplo para la presentación', size='44px', size_phone='30px', align='center'), P('<p>Párrafo de ejemplo que resume a la empresa en pocas líneas.</p>', align='center')]]),
    row([[card(text('<p>Espacio para imagen</p>', color='#6b7280', align='center'), bg=CARD, pad='140px', radius='12px')],
         [C(blurb('Misión', '<p>Texto de ejemplo de la misión, de longitud similar al original.</p>', color=TXT, body_color=MUT)), C(blurb('Visión', '<p>Texto de ejemplo de la visión, de longitud similar al original.</p>', color=TXT, body_color=MUT)),
          C(blurb('Valores', '<p>Valor uno · Valor dos · Valor tres · Valor cuatro · Valor cinco · Valor seis</p>', color=TXT, body_color=MUT))]])], bg=BG, label='Nosotros'))
# servicios (3 cards)
S.append(section([row([[KICK('Operaciones'), H('Nuestras 3 líneas de servicio', size='44px', size_phone='30px', align='center'), P('<p>Texto de ejemplo que introduce las líneas de servicio.</p>', align='center')]]),
    row([[C(blurb(f'Línea de servicio {n}', '<p>Descripción de ejemplo de unas cuatro líneas que explica de forma neutral en qué consiste esta línea de servicio.</p>', color=TXT, body_color=MUT)), BTN('Cotizar esta línea', '#contacto', bg='transparent')] for n in ('uno', 'dos', 'tres')])], bg=BG2, label='Servicios'))
# proceso (5 steps)
S.append(section([row([[KICK('Metodología'), H('Nuestro proceso paso a paso', size='44px', size_phone='30px', align='center'), P('<p>Texto de ejemplo sobre cómo se trabaja en cada etapa.</p>', align='center')]]),
    row([[C(blurb(f'{i}. Paso de ejemplo', '<p>Descripción breve de ejemplo del paso, en una o dos líneas.</p>', level='h3', color=TXT, body_color=MUT))] for i in (1, 2, 3, 4)]), row([[C(blurb('5. Paso de ejemplo', '<p>Descripción breve de ejemplo del paso, en una o dos líneas.</p>', level='h3', color=TXT, body_color=MUT))]])], bg=BG, label='Proceso'))
# flota (4 cards, image slots empty)
S.append(section([row([[KICK('Equipamiento'), H('Nuestros equipos', size='44px', size_phone='30px', align='center'), P('<p>Texto de ejemplo que introduce los equipos.</p>', align='center')]]),
    row([[C(text('<p>Espacio para imagen</p>', color='#6b7280', align='center')), C(blurb(f'Equipo de ejemplo {n}', '<p>Descripción de ejemplo del equipo en dos o tres líneas.</p>', color=TXT, body_color=MUT))] for n in ('A', 'B', 'C', 'D')])], bg=BG, label='Flota'))
# CTA band
S.append(section([row([[H('¿Tienes un requerimiento hoy mismo?', size='34px', align='center'), P('<p>Mensaje de ejemplo que invita a contactar al equipo.</p>', align='center'), button('Contactar por WhatsApp', 'https://wa.me/', bg='#ffffff', color=BG, family=BF, radius='8px', size='15px', align='center')]])], pt=80, pb=80, label='CTA', gradient=grad('90deg', 'rgba(15,17,21,0.95)', 'rgba(227,6,19,0.82)')))
# contacto
S.append(section([row([[KICK('Contacto'), H('Contáctanos y cotiza tu proyecto', size='44px', size_phone='30px', align='center')]]),
    row([[H('Información corporativa', 'h3', size='22px'), P('<p>Teléfono: +00 0 0000 0000</p><p>Correo: contacto@ejemplo.test</p><p>Dirección de ejemplo 123, Ciudad</p>')],
         [contact_form('Solicitar cotización', 'Solicitar cotización', [('Nombre y apellido', 'name', 'input', True, True), ('Empresa', 'company', 'input', True, True), ('Correo', 'email', 'email', True, False), ('Detalles del requerimiento', 'message', 'text', True, False)])]])], bg=BG2, label='Contacto'))
json.dump(create('Referencia: sitio corporativo oscuro (clone spike)', S, 'Spike: modo referencia de mckalf.cl — estructura y estilo, texto neutro, sin imágenes de terceros.'), open('/tmp/spk/p3.json', 'w'), ensure_ascii=False)
print('sections', len(S), 'bytes', len(json.dumps(S, ensure_ascii=False)))
