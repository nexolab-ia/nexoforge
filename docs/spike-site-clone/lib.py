"""Throwaway helpers that stand in for the tree JSON an AI client would write by hand (shapes copied from plugin/skill/*.md)."""
import json
def bp(v, d='desktop'): return {d: {'value': v}}
def cols_spec(n):
    return {1: ('4_4', 'equal-columns_1', '4_4', '24_24'), 2: ('1_2,1_2', 'equal-columns_2', '1_2', '12_24'), 3: ('1_3,1_3,1_3', 'equal-columns_3', '1_3', '8_24'), 4: ('1_4,1_4,1_4,1_4', 'equal-columns_4', '1_4', '6_24')}[n]
def section(children, bg=None, pt=80, pb=80, label=None, image=None, gradient=None, extra=None):
    dec = {'spacing': {'desktop': {'value': {'padding': {'top': f'{pt}px', 'bottom': f'{pb}px'}}}, 'phone': {'value': {'padding': {'top': f'{pt//2}px', 'bottom': f'{pb//2}px'}}}}}
    b = {}
    if bg: b['color'] = bg
    if image: b['image'] = image
    if gradient: b['gradient'] = gradient
    if b: dec['background'] = bp(b)
    m = {'decoration': dec}
    if label: m['meta'] = {'adminLabel': bp(label)}
    if extra: m.update(extra)
    return {'name': 'divi/section', 'attrs': {'module': m}, 'children': children}
def row(cols, widths=None):
    n = len(cols); cs, fs, ct, ft = cols_spec(n) if not widths else (None,)*4
    attrs = {'module': {'advanced': {'columnStructure': bp(cs), 'flexColumnStructure': bp(fs)}, 'decoration': {'layout': {'desktop': {'value': {'flexWrap': 'nowrap'}}, 'phone': {'value': {'flexWrap': 'wrap'}}}}}}
    out = []
    for c in cols:
        out.append({'name': 'divi/column', 'attrs': {'module': {'advanced': {'type': bp(ct)}, 'decoration': {'sizing': {'desktop': {'value': {'flexType': ft}}, 'phone': {'value': {'flexType': '24_24'}}}}}}, 'children': c})
    return {'name': 'divi/row', 'attrs': attrs, 'children': out}
def font(**kw): return {k: v for k, v in kw.items() if v is not None}
def heading(text, level='h2', size=None, color=None, align=None, weight=None, family=None, ls=None, lh=None, size_phone=None):
    d = {'desktop': {'value': font(headingLevel=level, size=size, color=color, textAlign=align, weight=weight, family=family, letterSpacing=ls, lineHeight=lh)}}
    if size_phone: d['phone'] = {'value': {'size': size_phone}}
    return {'name': 'divi/heading', 'attrs': {'title': {'innerContent': bp(text), 'decoration': {'font': {'font': d}}}}, 'children': []}
def text(html, color=None, align=None, size=None, family=None):
    f = {}
    if color or size or family: f = {'decoration': {'font': {'font': bp(font(color=color, size=size, family=family))}}}
    attrs = {'content': {'innerContent': bp(html), **f}}
    if align: attrs['module'] = {'advanced': {'text': {'text': bp({'orientation': align})}}}
    return {'name': 'divi/text', 'attrs': attrs, 'children': []}
def button(label, url, bg=None, color=None, align=None, size=None, radius=None, family=None, icon=False):
    dec = {}
    if bg: dec['background'] = bp({'color': bg})
    dec['font'] = {'font': bp(font(color=color, size=size, family=family, weight='600'))}
    dec['button'] = bp({'icon': {'enable': 'on' if icon else 'off'}})
    if align: dec['sizing'] = bp({'alignment': align})
    a = {'button': {'innerContent': bp({'text': label, 'linkUrl': url}), 'decoration': dec}}
    if radius: a['module'] = {'decoration': {'border': bp({'radius': {k: radius for k in ('topLeft', 'topRight', 'bottomLeft', 'bottomRight')}})}}
    return {'name': 'divi/button', 'attrs': a, 'children': []}
def image(src, alt, url=None):
    v = {'src': src, 'alt': alt}
    if url: v['linkUrl'] = url
    return {'name': 'divi/image', 'attrs': {'image': {'innerContent': bp(v)}}, 'children': []}
def blurb(title, html, level='h3', src=None, alt=None, color=None, bg=None, body_color=None):
    a = {'title': {'innerContent': bp({'text': title}), 'decoration': {'font': {'font': bp(font(headingLevel=level, color=color))}}},
         'content': {'innerContent': bp(html)}}
    a['imageIcon'] = {'innerContent': bp({'useIcon': 'off', 'src': src, 'alt': alt or ''} if src else {'useIcon': 'on', 'icon': {'unicode': '&#x21;', 'type': 'divi', 'weight': '400'}} if False else {'useIcon': 'off'})}
    if body_color: a['content']['decoration'] = {'bodyFont': {'body': {'font': bp({'color': body_color})}}}
    if bg: a['module'] = {'decoration': {'background': bp({'color': bg})}}
    return {'name': 'divi/blurb', 'attrs': a, 'children': []}
def create(title, tree, reason, status='draft'):
    return {'type': 'page', 'title': title, 'status': status, 'tree': tree, 'reason': reason}
def card(node, bg=None, pad='24px', radius=None):
    d = node['attrs'].setdefault('module', {}).setdefault('decoration', {})
    if bg: d['background'] = bp({'color': bg})
    d['spacing'] = bp({'padding': {k: pad for k in ('top', 'right', 'bottom', 'left')}})
    if radius: d['border'] = bp({'radius': {k: radius for k in ('topLeft', 'topRight', 'bottomLeft', 'bottomRight')}})
    return node
def contact_form(title, button_text, fields):
    ch = []
    for i, (label, fid, ftype, req, half) in enumerate(fields):
        a = {'fieldItem': {'innerContent': bp(label), 'advanced': {'id': bp(fid), 'type': bp(ftype), 'required': bp('on' if req else 'off')}}}
        if half: a['module'] = {'decoration': {'sizing': bp({'flexType': '12_24'})}}
        ch.append({'name': 'divi/contact-field', 'attrs': a, 'children': []})
    return {'name': 'divi/contact-form', 'attrs': {'title': {'innerContent': bp(title)}, 'button': {'innerContent': bp({'text': button_text})}}, 'children': ch}
