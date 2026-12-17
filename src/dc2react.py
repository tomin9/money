#!/usr/bin/env python3
"""Prevedie Design Component (.dc.html) na React modul: šablóna -> funkcia render(v), logika ostáva."""
import re, sys, json, html

src = open(sys.argv[1], encoding='utf-8').read()
out = sys.argv[2]

helmet = re.search(r'<helmet>(.*?)</helmet>', src, re.S).group(1)
css = re.search(r'<style>(.*?)</style>', helmet, re.S).group(1)
tpl = src[src.index('</helmet>') + len('</helmet>'):src.index('<script type="text/x-dc"')]
logic = re.search(r'<script type="text/x-dc"[^>]*>(.*?)</script>', src, re.S).group(1)

# celá obrazovka namiesto artboardu 390x844
tpl = tpl.replace('width: 390px; height: 844px;', 'width: 100%; height: 100%; max-width: 560px; margin: 0 auto;', 1)
# pozadie kreslí #blocky-root na celej ploche – stredný stĺpec bez vlastného pozadia (na počítači žiadny pás)
_i = tpl.index('width: 100%; height: 100%; max-width: 560px;')
_j = tpl.index('background: ', _i); _k = tpl.index('"', _j)
tpl = tpl[:_j] + 'background: transparent' + tpl[_k:]

VOID = {'input', 'img', 'meta', 'link', 'br', 'hr', 'source'}
tok_re = re.compile(r'<!--.*?-->|</([a-zA-Z][\w-]*)\s*>|<([a-zA-Z][\w-]*)((?:\s+[^\s=>/]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))?)*)\s*(/?)>|([^<]+)', re.S)
attr_re = re.compile(r'([^\s=>/]+)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+))?')

class Node:
    def __init__(s, tag, attrs):
        s.tag, s.attrs, s.kids = tag, attrs, []

root = Node('#root', [])
stack = [root]
for m in tok_re.finditer(tpl):
    if m.group(0).startswith('<!--'):
        continue
    if m.group(1):
        t = m.group(1)
        if any(x.tag == t for x in stack[1:]):
            while stack[-1].tag != t:
                stack.pop()
            stack.pop()
        continue
    if m.group(2):
        t = m.group(2)
        attrs = []
        for a in attr_re.finditer(m.group(3) or ''):
            v = a.group(2)
            if v is not None and v[:1] in '"\'':
                v = v[1:-1]
            attrs.append((a.group(1), v))
        n = Node(t, attrs)
        stack[-1].kids.append(n)
        if not m.group(4) and t.lower() not in VOID:
            stack.append(n)
        continue
    txt = m.group(5)
    if txt is not None:
        stack[-1].kids.append(txt)

HOLE = re.compile(r'\{\{\s*([^}]*?)\s*\}\}')

def ref(path, scope):
    parts = path.split('.')
    if parts[0] in scope:
        base, rest = scope[parts[0]], parts[1:]
    else:
        base, rest = 'v', parts
    return 'g(%s,%s)' % (base, json.dumps(rest)) if rest else base

def strexpr(s, scope, unescape=True):
    pieces, last = [], 0
    for m in HOLE.finditer(s):
        if m.start() > last:
            lit = s[last:m.start()]
            pieces.append(json.dumps(html.unescape(lit) if unescape else lit))
        pieces.append('str(%s)' % ref(m.group(1), scope))
        last = m.end()
    if last < len(s):
        lit = s[last:]
        pieces.append(json.dumps(html.unescape(lit) if unescape else lit))
    return ' + '.join(pieces) if pieces else '""'

def single_hole(s):
    m = HOLE.fullmatch(s.strip())
    return m.group(1) if m else None

RENAME = {'class': 'className', 'for': 'htmlFor', 'autofocus': 'autoFocus', 'inputmode': 'inputMode', 'autocapitalize': 'autoCapitalize',
          'tabindex': 'tabIndex', 'readonly': 'readOnly', 'maxlength': 'maxLength', 'autocomplete': 'autoComplete', 'viewbox': 'viewBox'}

def camel(n):
    return re.sub(r'-([a-z])', lambda m: m.group(1).upper(), n)

def gen_attrs(n, scope):
    props = []
    for name, val in n.attrs:
        if name.startswith('hint-'):
            continue
        if name == 'style':
            props.append('style: css(%s)' % strexpr(val or '', scope))
            continue
        if re.match(r'on[A-Z]', name) or name == 'ref':
            h = single_hole(val or '')
            props.append('%s: %s' % (json.dumps(name), ref(h, scope) if h else 'undefined'))
            continue
        key = RENAME.get(name, name)
        if not (key.startswith('data-') or key.startswith('aria-')) and '-' in key:
            key = camel(key)
        if val is None:
            props.append('%s: true' % json.dumps(key))
            continue
        h = single_hole(val)
        if h is not None:
            expr = ref(h, scope)
            if key == 'value':
                expr = 'val(%s)' % expr
            props.append('%s: %s' % (json.dumps(key), expr))
        else:
            props.append('%s: %s' % (json.dumps(key), strexpr(val, scope)))
    return '{' + ', '.join(props) + '}'

cnt = [0]
def gen(n, scope):
    if isinstance(n, str):
        if not n.strip():
            return None
        return strexpr(n, scope)
    if n.tag == 'sc-if':
        a = dict(n.attrs)
        cond = ref(single_hole(a['value']), scope)
        kids = gen_kids(n, scope)
        return '(truthy(%s) ? h(F, null%s) : null)' % (cond, ''.join(', ' + k for k in kids))
    if n.tag == 'sc-for':
        a = dict(n.attrs)
        lst = ref(single_hole(a['list']), scope)
        cnt[0] += 1
        var = '_%s%d' % (re.sub(r'\W', '', a.get('as', 'it')), cnt[0])
        sc = dict(scope); sc[a.get('as', 'it')] = var
        kids = gen_kids(n, sc)
        return '(%s || []).map((%s, _i%d) => h(F, { key: _i%d }%s))' % (lst, var, cnt[0], cnt[0], ''.join(', ' + k for k in kids))
    tag = n.tag
    if tag == 'linear':
        tag = 'linearGradient'
    kids = gen_kids(n, scope)
    if tag == 'textarea':
        kids = []
    return 'h(%s, %s%s)' % (json.dumps(tag), gen_attrs(n, scope), ''.join(', ' + k for k in kids))

def gen_kids(n, scope):
    return [c for c in (gen(k, scope) for k in n.kids) if c is not None]

body = [c for c in (gen(k, {}) for k in root.kids) if c is not None]
render = 'h(F, null, %s)' % ', '.join(body)

js = '''import React from 'react';
const h = React.createElement, F = React.Fragment;
const g = (o, p) => { for (let i = 0; i < p.length; i++) { if (o == null) return undefined; o = o[p[i]]; } return o; };
const str = (x) => (x == null || x === false ? '' : String(x));
const val = (x) => (x == null ? '' : x);
const truthy = (x) => !!x && x !== 'false';
const cssCache = new Map();
const css = (s) => {
  let o = cssCache.get(s); if (o) return o;
  o = {};
  let depth = 0, cur = '';
  const parts = [];
  for (const ch of s) { if (ch === '(') depth++; else if (ch === ')') depth--; if (ch === ';' && depth === 0) { parts.push(cur); cur = ''; } else cur += ch; }
  parts.push(cur);
  for (const p of parts) {
    const i = p.indexOf(':'); if (i < 0) continue;
    let k = p.slice(0, i).trim(); const val2 = p.slice(i + 1).trim(); if (!k || !val2) continue;
    if (!k.startsWith('--')) { if (k.startsWith('-webkit-')) k = 'Webkit' + k.slice(8).replace(/-([a-z])/g, (m, c) => c.toUpperCase()); else k = k.replace(/-([a-z])/g, (m, c) => c.toUpperCase()); }
    o[k] = val2.replace(/\\s*!important\\s*$/, '');
  }
  if (cssCache.size > 4000) cssCache.clear();
  cssCache.set(s, o); return o;
};
export const STYLE = %s;
class DCLogic extends React.Component {
  render() { const v = this.renderVals(); return %s; }
}
%s
export default Component;
''' % (json.dumps(css), render, logic)
open(out, 'w', encoding='utf-8').write(js)
print('ok', len(js))
