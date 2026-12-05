#!/usr/bin/env python3 -I
"""Throwaway: reduce HTML to a compact outline (what an `inspect-url` tool could return).
usage: python3 -I outline.py page.html [css_dir_or_none] > outline.txt
Skips script/style/svg/noscript; collapses wrapper elements; keeps sections, headings, text,
links/buttons, images (src+alt), inline background colours/images. Stdlib only."""
import sys, re
from html.parser import HTMLParser
from collections import Counter

SKIP = {'script', 'style', 'svg', 'noscript', 'template', 'path'}
VOID = {'img', 'br', 'hr', 'meta', 'link', 'input', 'source', 'wbr', 'area', 'col'}
BLOCK = {'section', 'header', 'footer', 'main', 'nav', 'article', 'aside', 'form'}
TEXT = {'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'li', 'blockquote', 'figcaption', 'label', 'button', 'span', 'a', 'strong', 'em', 'small', 'td', 'th'}

class P(HTMLParser):
    def __init__(s):
        super().__init__(convert_charrefs=True)
        s.out = []; s.stack = []; s.skip = 0; s.buf = None; s.buftag = None; s.bufattrs = None
    def ind(s): return '  ' * sum(1 for t in s.stack if t[1])
    def flush(s):
        if s.buf is not None:
            t = re.sub(r'\s+', ' ', ''.join(s.buf)).strip()
            if t:
                extra = ''
                if s.buftag == 'a':
                    extra = ' -> ' + (s.bufattrs.get('href') or '')
                s.out.append(f"{s.ind()}{s.buftag}: {t[:1000]}{extra}")
            s.buf = None; s.buftag = None
    def handle_starttag(s, tag, attrs):
        a = dict(attrs)
        if tag in SKIP: s.skip += 1; return
        if s.skip: return
        if tag == 'br':
            if s.buf is not None: s.buf.append(' ')
            return
        if tag == 'img':
            s.flush()
            src = a.get('src') or a.get('data-src') or ''
            s.out.append(f"{s.ind()}img: {src[:160]} alt={a.get('alt')!r}")
            return
        st = a.get('style') or ''
        bg = re.findall(r'background(?:-color|-image)?\s*:\s*([^;]+)', st)
        keep = tag in BLOCK or tag in ('h1','h2','h3','h4','h5','h6','ul','ol','table') or bool(bg)
        if tag in TEXT and (s.buf is None):
            s.flush(); s.buf = []; s.buftag = tag; s.bufattrs = a
            if tag not in VOID: s.stack.append((tag, False))
            return
        if tag not in VOID:
            s.stack.append((tag, keep))
        if keep:
            s.flush()
            lab = tag + (('#' + a['id']) if a.get('id') else '') + (' bg=' + ';'.join(bg)[:200] if bg else '')
            s.out.append(f"{s.ind()[:-2] if s.ind() else ''}{lab}")
    def handle_endtag(s, tag):
        if tag in SKIP: s.skip = max(0, s.skip - 1); return
        if s.skip: return
        if s.buf is not None and tag == s.buftag: s.flush()
        for i in range(len(s.stack) - 1, -1, -1):
            if s.stack[i][0] == tag: del s.stack[i:]; break
    def handle_data(s, d):
        if s.skip: return
        if s.buf is not None: s.buf.append(d)
        else:
            t = d.strip()
            if t: s.out.append(f"{s.ind()}text: {t[:1000]}")

src = open(sys.argv[1], encoding='utf-8', errors='replace').read()
p = P(); p.feed(src); p.flush()
# dedupe consecutive identical lines
res = []
for l in p.out:
    if not res or res[-1] != l: res.append(l)
print('\n'.join(res))
