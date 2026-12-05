#!/usr/bin/env python3 -I
"""Throwaway: page 1 (podiumbarber.cl, own site, FULL migration) -> create-content args at /tmp/spk/p1.json."""
import sys, json
sys.path.insert(0, '/Users/nayrb/Software/apps/nexoforge/docs/spike-site-clone')
from lib import *
MED = json.load(open('/tmp/spk/media.json'))
U = lambda k: MED[k]['url']
BG, GOLD, TXT, MUT, PANEL = '#0b0b0c', '#e3c21f', '#f3eee6', '#d9d3c9', '#101011'
HF, BF = 'Oswald', 'Source Sans 3'
BOOK = 'https://podiumbarberstudio.synaptechspa.cl/?utm_source=podiumbarber.cl&utm_medium=web'
H = lambda t, lvl='h2', **k: heading(t, lvl, color=k.pop('color', TXT), family=HF, weight='700', **k)
P = lambda html, **k: text(html, color=k.pop('color', MUT), family=BF, **k)
KICK = lambda t: text(f'<p>{t.upper()}</p>', color=GOLD, family=HF, size='13px')
BTN = lambda l, u='%s' % BOOK, **k: button(l, u, bg=k.pop('bg', GOLD), color=k.pop('color', '#100e02'), family=HF, radius='999px', **k)
ov = lambda a, b: {'enabled': 'on', 'type': 'linear', 'direction': '180deg', 'overlaysImage': 'on', 'stops': [{'position': '0', 'color': a}, {'position': '100', 'color': b}]}
S = []
# 1 hero (poster of the background video; the video itself cannot be uploaded)
S.append(section([row([[
    heading('PODIUM', 'h1', size='160px', size_phone='72px', color=GOLD, family=HF, weight='700', ls='2px'),
    P('<p>BARBER STUDIO · COQUIMBO · LA SERENA</p>', color=TXT),
    P('<p>No es solo un corte, es una experiencia. Elige tu sucursal, tu barbero y tu hora, y reserva online en un minuto.</p>'),
    BTN('Reserva tu hora →'), BTN('Conócenos', '#nosotros', bg='transparent', color=TXT),
    P('<p>★★★★★ 4,7 · 40 reseñas de clientes</p>', color=GOLD)]])],
    bg=BG, pt=260, pb=80, label='Hero', image={'url': U('portada-ancha.jpg'), 'size': 'cover', 'position': 'center', 'repeat': 'no-repeat'}, gradient=ov('rgba(11,11,12,0.35)', 'rgba(11,11,12,0.95)')))
# 2 marquee strip
S.append(section([row([[text('<p>FADE · BARBA CON VAPOR OZONO · TOALLA CALIENTE · DISEÑOS · COLOR · SKIN CARE · PERFILADO · NAVAJA</p>', color=GOLD, family=HF, align='center', size='22px')]])], bg=PANEL, pt=18, pb=18, label='Marquee'))
# 3 nosotros
S.append(section([row([[image(U('historia.webp'), 'El equipo de Podium Barber Studio')],
    [KICK('Quiénes somos'), H('Nuestra historia', size='64px', size_phone='40px'),
     P('<p>Podium nació en 2020 con una idea clara: crear un espacio donde cada hombre se sienta especial mientras cuida su imagen. Lo que partió como un pequeño local con dos sillones hoy es una barbería en Coquimbo y otra en La Serena, a donde la gente viene a buscar más que un corte: viene a vivir una experiencia.</p><p>Combinamos la barbería clásica con las últimas tendencias, para que salgas renovado y con la mejor versión de ti.</p>'),
     P('<p><strong>Excelencia</strong> — Cada corte y cada detalle cuentan.</p><p><strong>Pasión</strong> — Amamos lo que hacemos y se nota.</p><p><strong>Comunidad</strong> — Acá te sientes como en casa.</p><p><strong>Innovación</strong> — Siempre aprendiendo técnicas nuevas.</p>')]])], bg=BG, label='Nosotros'))
# 4 local (gallery as image grid)
g = [('galeria/local.webp', 'El local'), ('galeria/sillon.webp', 'Tu sillón'), ('galeria/corte-1.webp', 'Precisión'), ('galeria/tragos.webp', 'Mientras esperas'), ('galeria/billar.webp', 'Billar'), ('galeria/navaja.webp', 'Navaja'), ('galeria/whisky.webp', 'La experiencia'), ('galeria/dj.webp', 'Música en vivo'), ('galeria/corte-2.webp', 'Detalle'), ('galeria/fachada.webp', 'Te esperamos')]
im = lambda k, c: image(U(k), f'Podium Barber Studio · {c}')
S.append(section([row([[KICK('Así se vive Podium'), H('Mucho más que un corte', size='64px', size_phone='40px')], [P('<p>Música, billar, un buen trago mientras esperas y un equipo que cuida cada detalle.</p>')]]),
    row([[im(*g[i])] for i in range(0, 4)]), row([[im(*g[i])] for i in range(4, 8)]), row([[im(*g[8])], [im(*g[9])]])], bg=BG, label='El local'))
# 5 precios
cats = [('Cortes', [('Corte de pelo', 15000), ('Corte + diseño free o líneas', 17000), ('Corte + limpieza facial', 25000)]),
 ('Corte + barba', [('Corte y barba con toalla caliente', 25000), ('Corte y barba con vapor ozono', 28000)]),
 ('Barba', [('Barba con toalla caliente', 10000), ('Barba con vapor ozono', 13000), ('Pigmentación de barba', 15000)]),
 ('Color y química', [('Camuflaje de canas', 20000), ('Alisado permanente', 40000), ('Color (visos)', 45000), ('Semi ondulación', 55000), ('Decolorado parte superior', 55000), ('Decolorado completo', 65000), ('Ondulación permanente', 65000)]),
 ('Detalles', [('Perfilado de cejas', 4000), ('Depilación de nariz', 4000), ('Depilación de oídos', 4000), ('Skin care (limpieza facial)', 15000)])]
money = lambda n: '$' + f'{n:,}'.replace(',', '.')
pr = [row([[KICK('Servicios y precios'), H('Elige tu servicio', size='64px', size_phone='40px'), P('<p>Toca cualquier servicio y vas directo a la agenda para reservar.</p>')]])]
for c, items in cats:
    pr.append(row([[H(c, 'h3', size='16px', color=GOLD)]]))
    pr.append(row([[P(''.join(f'<p>{n.upper()}</p>' for n, _ in items), color=TXT)], [P(''.join(f'<p>{money(p)}</p>' for _, p in items), color=TXT, align='right')]]))
pr.append(row([[P('<p>Precios de Coquimbo. La Serena tiene su propia carta: la ves al reservar.</p>', size='13px')]]))
pr.append(row([[KICK('Reserva online'), H('En un minuto', 'h3', size='36px'), P('<ol><li>Eliges tu sucursal</li><li>Tu servicio</li><li>Tu barbero</li><li>El día y la hora que te acomoden</li></ol>'), BTN('Reservar ahora →')]]))
S.append(section(pr, bg=PANEL, label='Precios'))
# 6 equipo
S.append(section([row([[KICK('El equipo'), H('Nuestros barberos', size='64px', size_phone='40px'), P('<p>Atienden en Coquimbo y La Serena. Al reservar eliges con quién.</p>')]]),
    row([[blurb(n, f'<p>{r}</p>', src=U(f), alt=n, color=TXT)] for f, n, r in [('kamilo.webp', 'Kamilo Fonseca', 'Barbería clásica'), ('stiven.webp', 'Stiven Vargas', 'Cortes urbanos y color'), ('fernando.webp', 'Fernando Restrepo', 'Cortes y barba')]])], bg=BG, label='Equipo'))
# 7 reseñas
rv = [('Stiven', 'Excelente servicio de principio a fin. Me atendió Stiven y la experiencia fue excelente, quedé muy contento con el resultado. Es un barbero muy profesional, detallista y se nota que tiene mucha experiencia. Además, el ambiente fue agradable y la atención muy cordial. Sin duda volvería a atenderme con él, 100% recomendado.'),
 ('Pablo', 'Buena experiencia, a mi hijo personalmente no le gusta cortarse el pelo, pero los profesionales tienen montón de paciencia y además todos los cortes quedan perfectos! 10/10'),
 ('Karina', 'Excelente atencion como siempre, el profesional fue puntual para iniciar la sesion, ademas quede muy conforme con el corte de cabello'),
 ('Jose', 'Excelente atención y disposición de todos de ayudar y aconsejar en lo que uno necesita, 100% recomendable'),
 ('Yonathan', 'Son unos cracks. Excelente atención, servicio profesional y buen ambiente. Recomendado 1000%'),
 ('Lucas', 'Excelente atención, un grato ambiente donde puedes estar bastante tiempo sin preocupaciones.')]
def tm(a, q): 
    n = {'name': 'divi/testimonial', 'attrs': {'content': {'innerContent': bp(f'<p>★★★★★ “{q}”</p>')}, 'author': {'innerContent': bp(a)}}, 'children': []}
    return n
S.append(section([row([[text('<p>4,7 ★★★★★</p>', color=GOLD, family=HF, align='center', size='28px'), H('40 clientes ya lo dijeron', align='center', size='56px', size_phone='36px')]]),
    row([[tm(*rv[0])], [tm(*rv[1])], [tm(*rv[2])]]), row([[tm(*rv[3])], [tm(*rv[4])], [tm(*rv[5])]])], bg=PANEL, label='Reseñas'))
# 8 club
S.append(section([row([[KICK('Club Podium'), H('Cada visita suma', size='64px', size_phone='40px'), P('<ol><li>Te unes al club gratis al reservar</li><li>Cada visita suma un sello</li><li>Con 10 sellos, tu corte va de regalo</li><li>Si traes a un amigo, ganan un sello los dos</li></ol>'), BTN('Empezar a sumar →')],
    [heading('Corte gratis', 'h3', size='72px', color=GOLD, family=HF, weight='700', align='center')]])], bg=BG, label='Club'))
# 9 sucursales
def suc(n, a, wa, q):
    return [H(n, 'h3', size='32px'), P(f'<p>{a}, {n}</p><p>Lunes a sábado 10:00 – 20:00 · Domingo cerrado</p>'), BTN('Reservar'), BTN('Cómo llegar', f'https://www.google.com/maps/search/?api=1&query={q}', bg='transparent', color=TXT), BTN('WhatsApp', f'https://api.whatsapp.com/send?phone={wa}', bg='transparent', color=TXT)]
S.append(section([row([[KICK('Sucursales'), H('Te esperamos en dos lugares', size='64px', size_phone='40px')]]),
    row([suc('Coquimbo', 'Juan Arenas Martínez 1045', '56961990398', 'Juan%20Arenas%20Mart%C3%ADnez%201045%2C%20Coquimbo'), suc('La Serena', 'Alberto Arenas Carvajal 2803', '56929328333', 'Alberto%20Arenas%20Carvajal%202803%2C%20La%20Serena')])], bg=PANEL, label='Sucursales'))
# 10 cierre
S.append(section([row([[KICK('Las 24 horas, desde tu celular'), H('Tu mejor look te espera', size='72px', size_phone='40px', align='center'), BTN('Reserva tu hora →', align='center'), BTN('@podium.barberstudio', 'https://www.instagram.com/podium.barberstudio/', bg='transparent', color=TXT, align='center')]])],
    bg=BG, pt=160, pb=160, label='Cierre', image={'url': U('cierre.jpg'), 'size': 'cover', 'position': 'center', 'repeat': 'no-repeat'}, gradient=ov('rgba(11,11,12,0.6)', 'rgba(11,11,12,0.8)')))
json.dump(create('Podium Barber Studio (clone spike)', S, 'Spike: migración completa de podiumbarber.cl (sitio propio), sin header/footer.'), open('/tmp/spk/p1.json', 'w'), ensure_ascii=False)
print('sections', len(S), 'bytes', len(json.dumps(S, ensure_ascii=False)))
