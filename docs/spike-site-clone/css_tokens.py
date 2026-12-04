#!/usr/bin/env python3 -I
"""Throwaway: fetch the stylesheets linked from a page and list the most used colours / font families / font sizes.
usage: python3 -I css_tokens.py page.html base_url"""
import sys, re, urllib.request, urllib.parse
from collections import Counter
html = open(sys.argv[1], encoding='utf-8', errors='replace').read(); base = sys.argv[2]
links = re.findall(r'<link[^>]+rel=["\']stylesheet["\'][^>]*>', html)
urls = [urllib.parse.urljoin(base, re.search(r'href=["\']([^"\']+)', l).group(1)) for l in links if 'href=' in l]
css = ''.join(re.findall(r'<style[^>]*>(.*?)</style>', html, flags=re.S))
for u in urls:
    try: css += urllib.request.urlopen(urllib.request.Request(u, headers={'User-Agent': 'Mozilla/5.0'}), timeout=20).read().decode('utf-8', 'replace')
    except Exception as e: print('# fetch failed', u, e)
col = Counter(c.lower() for c in re.findall(r'#[0-9a-fA-F]{6}\b|#[0-9a-fA-F]{3}\b', css))
fonts = Counter(f.strip().strip('"\'') for m in re.findall(r'font-family:\s*([^;}{]+)', css) for f in m.split(',')[:1])
sizes = Counter(re.findall(r'font-size:\s*([0-9.]+(?:px|rem|em))', css))
print(f'css_bytes={len(css)} sheets={len(urls)}')
print('colors:', col.most_common(10)); print('fonts:', fonts.most_common(6)); print('sizes:', sizes.most_common(8))
print('css vars:', re.findall(r'--(?:color|bg|background|primary|accent|gold|font)[a-z-]*:\s*[^;]+', css)[:14])
