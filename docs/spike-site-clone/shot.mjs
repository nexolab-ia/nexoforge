// Throwaway: full-page screenshot + rendered DOM via Chrome DevTools Protocol (no deps; Node >= 22).
// usage: node shot.mjs <url> <out.png> [rendered.html] [width=1440] [height=900] [maxHeight=9000]
import { spawn } from 'node:child_process';
import { writeFileSync } from 'node:fs';
const [url, out, domOut, W = '1440', H = '900', MAXH = '9000'] = process.argv.slice(2);
const chrome = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
const port = 9300 + Math.floor(Math.random() * 500);
const p = spawn(chrome, ['--headless=new', '--disable-gpu', '--no-sandbox', '--hide-scrollbars', `--remote-debugging-port=${port}`, `--user-data-dir=/tmp/spk/prof-${port}`, 'about:blank'], { stdio: 'ignore' });
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let ws;
for (let i = 0; i < 50; i++) { try { const t = await (await fetch(`http://127.0.0.1:${port}/json`)).json(); ws = new WebSocket(t.find((x) => x.type === 'page').webSocketDebuggerUrl); break; } catch { await sleep(200); } }
await new Promise((r) => (ws.onopen = r));
let id = 0; const pend = new Map();
ws.onmessage = (m) => { const d = JSON.parse(m.data); if (d.id && pend.has(d.id)) pend.get(d.id)(d.result ?? d.error); };
const send = (method, params = {}) => new Promise((r) => { const i = ++id; pend.set(i, r); ws.send(JSON.stringify({ id: i, method, params })); });
const ev = async (expression) => (await send('Runtime.evaluate', { expression, returnByValue: true })).result?.value;
await send('Page.enable');
await send('Emulation.setDeviceMetricsOverride', { width: +W, height: +H, deviceScaleFactor: 1, mobile: false });
if (process.env.WP_LOGIN) { // local stack only: admin/admin, to open a draft
  await send('Page.navigate', { url: process.env.WP_LOGIN + '/wp-login.php' }); await sleep(1500);
  await ev("document.getElementById('user_login').value='admin';document.getElementById('user_pass').value='admin';document.getElementById('wp-submit').click()"); await sleep(2500);
}
await send('Page.navigate', { url });
await sleep(4000);
let h = await ev('document.documentElement.scrollHeight');
for (let y = 0; y < Math.min(h, +MAXH); y += 600) { await ev(`window.scrollTo(0,${y})`); await sleep(150); }
await ev('window.scrollTo(0,0)'); await sleep(500);
h = Math.min(await ev('document.documentElement.scrollHeight'), +MAXH);
if (domOut) writeFileSync(domOut, await ev('document.documentElement.outerHTML'));
const r = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true, clip: { x: 0, y: 0, width: +W, height: h, scale: 1 } });
writeFileSync(out, Buffer.from(r.data, 'base64'));
console.log(JSON.stringify({ url, pageHeight: h }));
ws.close(); p.kill();
