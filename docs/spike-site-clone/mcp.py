#!/usr/bin/env python3 -I
"""Throwaway MCP client for the local stack. Key from file /tmp/spk/key.txt (never in the repo).
usage: mcp.py <tool> [json-args | @file.json]   -> prints the tool result text; logs size/time to /tmp/spk/calls.jsonl"""
import sys, json, time, urllib.request, urllib.error
URL = 'http://localhost:8088/wp-json/nexoforge/mcp'
KEY = open('/tmp/spk/key.txt').read().strip()
def rpc(method, params=None, sid=None, i=1):
    body = {'jsonrpc': '2.0', 'id': i, 'method': method}
    if params is not None: body['params'] = params
    h = {'Content-Type': 'application/json', 'Authorization': 'Bearer ' + KEY}
    if sid: h['Mcp-Session-Id'] = sid
    data = json.dumps(body).encode()
    r = urllib.request.Request(URL, data=data, headers=h)
    t = time.time()
    try:
        resp = urllib.request.urlopen(r, timeout=120); raw = resp.read(); hd = resp.headers
    except urllib.error.HTTPError as e:
        raw = e.read(); hd = e.headers
    return json.loads(raw), hd, len(data), len(raw), time.time() - t
def session():
    p, hd, *_ = rpc('initialize', {'protocolVersion': '2025-11-25', 'capabilities': {}, 'clientInfo': {'name': 'spike', 'version': '1'}})
    return hd.get('Mcp-Session-Id')
def call(tool, args=None):
    sid = session()
    p, hd, qb, rb, dt = rpc('tools/call', {'name': tool, 'arguments': args or {}}, sid, 3)
    open('/tmp/spk/calls.jsonl', 'a').write(json.dumps({'tool': tool, 'req_bytes': qb, 'resp_bytes': rb, 'secs': round(dt, 2), 'isError': (p.get('result') or {}).get('isError', False) or 'error' in p}) + '\n')
    return p
if __name__ == '__main__':
    tool = sys.argv[1]; a = sys.argv[2] if len(sys.argv) > 2 else '{}'
    args = json.load(open(a[1:])) if a.startswith('@') else json.loads(a)
    p = call(tool, args)
    if 'error' in p: print('RPC ERROR', json.dumps(p['error'])); sys.exit(1)
    res = p['result']; txt = res['content'][0]['text'] if res.get('content') else json.dumps(res)
    print(txt); sys.exit(1 if res.get('isError') else 0)
