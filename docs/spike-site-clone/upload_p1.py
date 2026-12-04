#!/usr/bin/env python3 -I
"""Throwaway: upload page-1 (own site) images through nexoforge-upload-media; writes /tmp/spk/media.json {path: {id,url}}."""
import sys, json, subprocess
M = '/Users/nayrb/Software/apps/nexoforge/docs/spike-site-clone/mcp.py'
B = 'https://www.podiumbarber.cl/landings/podiumbarber/'
items = {'portada-ancha.jpg': 'Podium Barber Studio', 'logo.png': 'Podium Barber Studio logo', 'historia.webp': 'El equipo de Podium Barber Studio',
 'galeria/local.webp': 'Podium Barber Studio · El local', 'galeria/sillon.webp': 'Podium Barber Studio · Tu sillón', 'galeria/corte-1.webp': 'Podium Barber Studio · Precisión',
 'galeria/tragos.webp': 'Podium Barber Studio · Mientras esperas', 'galeria/billar.webp': 'Podium Barber Studio · Billar', 'galeria/navaja.webp': 'Podium Barber Studio · Navaja',
 'galeria/whisky.webp': 'Podium Barber Studio · La experiencia', 'galeria/dj.webp': 'Podium Barber Studio · Música en vivo', 'galeria/corte-2.webp': 'Podium Barber Studio · Detalle',
 'galeria/fachada.webp': 'Podium Barber Studio · Te esperamos', 'kamilo.webp': 'Kamilo Fonseca', 'stiven.webp': 'Stiven Vargas', 'fernando.webp': 'Fernando Restrepo', 'cierre.jpg': 'Reserva tu hora en Podium'}
out = {}
for p, alt in items.items():
    r = subprocess.run(['python3', '-I', M, 'nexoforge-upload-media', json.dumps({'url': B + p, 'alt': alt, 'title': alt})], capture_output=True, text=True)
    print(p, r.returncode, r.stdout.strip()[:200], r.stderr[:100])
    if r.returncode == 0: out[p] = json.loads(r.stdout)
json.dump(out, open('/tmp/spk/media.json', 'w'), indent=1)
