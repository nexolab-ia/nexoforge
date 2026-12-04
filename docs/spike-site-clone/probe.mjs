// Throwaway: computed styles of key elements in the real rendered page (what a browser-based capture adds over raw HTML).
// usage: node probe.mjs <url>
import { spawn } from 'node:child_process';
const [url] = process.argv.slice(2);
const chrome = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
const port = 9300 + Math.floor(Math.random() * 500);
const p = spawn(chrome, ['--headless=new', '--disable-gpu', '--no-sandbox', `--remote-debugging-port=${port}`, `--user-data-dir=/tmp/spk/prof-${port}`, 'about:blank'], { stdio: 'ignore' });
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let ws;
for (let i = 0; i < 50; i++) { try { const t = await (await fetch(`http://127.0.0.1:${port}/json`)).json(); ws = new WebSocket(t.find((x) => x.type === 'page').webSocketDebuggerUrl); break; } catch { await sleep(200); } }
await new Promise((r) => (ws.onopen = r));
let id = 0; const pend = new Map();
ws.onmessage = (m) => { const d = JSON.parse(m.data); if (d.id && pend.has(d.id)) pend.get(d.id)(d.result ?? d.error); };
const send = (method, params = {}) => new Promise((r) => { const i = ++id; pend.set(i, r); ws.send(JSON.stringify({ id: i, method, params })); });
await send('Page.enable'); await send('Emulation.setDeviceMetricsOverride', { width: 1440, height: 900, deviceScaleFactor: 1, mobile: false });
await send('Page.navigate', { url }); await sleep(4500);
const js = `(() => { const cs=(e)=>{const s=getComputedStyle(e);return {bg:s.backgroundColor,bgImg:s.backgroundImage.slice(0,120),color:s.color,font:s.fontFamily.slice(0,60),size:s.fontSize,weight:s.fontWeight,pad:s.padding,radius:s.borderRadius}};
 const out={body:cs(document.body),pageHeight:document.documentElement.scrollHeight};
 for (const sel of ['h1','h2','h3','p','a[class*=btn],button,a.button,.elementor-button','section']) { const e=document.querySelector(sel); if(e) out[sel]=cs(e); }
 out.sections=[...document.querySelectorAll('body section, body header, body footer')].slice(0,14).map(e=>({tag:e.tagName,id:e.id,h:Math.round(e.getBoundingClientRect().height),bg:getComputedStyle(e).backgroundColor,bgImg:getComputedStyle(e).backgroundImage.slice(0,90)}));
 return JSON.stringify(out); })()`;
const r = await send('Runtime.evaluate', { expression: js, returnByValue: true });
console.log(r.result.value); ws.close(); p.kill();
