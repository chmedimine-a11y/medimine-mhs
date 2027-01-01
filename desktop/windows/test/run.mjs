// Runs on Windows: installs the setup file, drives the app against a small local site, then opens the live one.
// Changes a machine policy, so run it only on a throwaway computer such as a CI runner.
// Usage: node run.mjs <setup.exe> <folder for screenshots>
import { execFileSync, spawn, spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, writeFileSync, readdirSync } from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import assert from 'node:assert/strict';

const [setup, shots] = process.argv.slice(2).map(p => path.resolve(p));
mkdirSync(shots, { recursive: true });
const home = process.env.LOCALAPPDATA;
const dir = path.join(home, 'Programs', 'Medimine MHS');
const exe = path.join(dir, 'MedimineMHS.exe');
const config = exe + '.config';
const downloads = path.join(process.env.USERPROFILE, 'Downloads');
const here = import.meta.dirname;
const sleep = ms => new Promise(r => setTimeout(r, ms));
const ps = (script, ...args) => spawnSync('powershell',
  ['-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', path.join(here, script), ...args], { encoding: 'utf8' });
const press = name => until('button ' + name, () => {
  const r = ps('press.ps1', name);
  if (r.status !== 0) throw new Error(r.stdout + r.stderr);
  return true;
}, 15000);
const shot = name => ps('shot.ps1', path.join(shots, name + '.png'));
const step = text => console.log('ok  ' + text);

async function until(what, check, ms = 30000) {
  const end = Date.now() + ms; let last;
  for (;;) {
    let value; try { value = await check(); } catch (e) { last = e; /* maybe not ready yet */ }
    if (value) return value;
    if (Date.now() > end) { shot('failed'); throw new Error('Timed out: ' + what, { cause: last }); }
    await sleep(300);
  }
}

// Lets this script see inside the page. A machine policy, because an elevated app ignores the environment variable.
execFileSync('reg', ['add', 'HKLM\\SOFTWARE\\Policies\\Microsoft\\Edge\\WebView2\\AdditionalBrowserArguments', '/v', 'MedimineMHS.exe',
  '/d', '--remote-debugging-port=9333 --remote-allow-origins=*', '/f']);
const open = () => spawn(exe, { detached: true, stdio: 'ignore' }).unref();
const running = () => (execFileSync('tasklist', ['/FI', 'IMAGENAME eq MedimineMHS.exe', '/NH'], { encoding: 'utf8' })
  .match(/MedimineMHS/g) ?? []).length;
const close = async () => {
  spawnSync('taskkill', ['/IM', 'MedimineMHS.exe']);
  await until('app closes', () => running() === 0);
  await until('its browser part closes', () => !execFileSync('tasklist',
    ['/FI', 'IMAGENAME eq msedgewebview2.exe', '/NH'], { encoding: 'utf8' }).includes('msedgewebview2'));
};
const page = async () => (await (await fetch('http://127.0.0.1:9333/json/list')).json()).find(t => t.type === 'page');

async function cdp(calls) {
  const socket = new WebSocket((await page()).webSocketDebuggerUrl);
  await new Promise((ok, bad) => { socket.onopen = ok; socket.onerror = bad; });
  let id = 0; const waiting = new Map();
  socket.onmessage = m => { const d = JSON.parse(m.data); waiting.get(d.id)?.(d.result); };
  const send = (method, params = {}) => new Promise(ok => { waiting.set(++id, ok); socket.send(JSON.stringify({ id, method, params })); });
  try { return await calls(send); } finally { socket.close(); }
}
const evaluate = expression => cdp(async send => (await send('Runtime.evaluate', { expression, returnByValue: true })).result.value);
const click = selector => cdp(async send => {   // a real mouse click, so the app sees a person's action
  await until('page ready', async () => (await send('Runtime.evaluate',
    { expression: 'document.readyState', returnByValue: true })).result.value === 'complete');
  await sleep(700);   // the browser ignores clicks until a new page has been painted
  const at = (await send('Runtime.evaluate', { returnByValue: true,
    expression: `(()=>{const r=document.querySelector('${selector}').getBoundingClientRect();return{x:r.x+r.width/2,y:r.y+r.height/2}})()` })).result.value;
  for (const type of ['mousePressed', 'mouseReleased'])
    await send('Input.dispatchMouseEvent', { type, ...at, button: 'left', clickCount: 1 });
});

// Local stand-ins: "site" is MHS, "other" is any outside website.
const PORT = 8931, OTHER = 8932;
let outsideVisits = 0;
const other = http.createServer((q, r) => { if (q.url === '/outside') outsideVisits++; r.end('outside'); }).listen(OTHER);
const site = () => http.createServer((q, r) => {
  if (q.url === '/file') return r.writeHead(200, { 'Content-Type': 'application/pdf',
    'Content-Disposition': 'attachment; filename="mhs-test-receipt.pdf"' }).end('%PDF-1.4 test');
  r.writeHead(200, { 'Content-Type': 'text/html' });
  r.end(`<title>Local</title><h1>${q.url}</h1><p><a id=next href=/next>next</a><p><a id=pop target=_blank href=/popup>popup</a>
    <p><a id=out href=http://127.0.0.1:${OTHER}/outside>out</a><p><a id=file href=/file>file</a>`);
}).listen(PORT);
const at = where => until('page ' + where, async () => await evaluate('location.pathname') === where);

execFileSync(setup, ['/S']);
assert(existsSync(exe) && existsSync(path.join(process.env.APPDATA, 'Microsoft/Windows/Start Menu/Programs/Medimine MHS.lnk')));
step('installs without administrator rights, with a Start menu entry');

const original = readFileSync(config, 'utf8');
assert(original.includes('https://mhs.medimine.com.bd/'));
writeFileSync(config, original.replace('https://mhs.medimine.com.bd/', `http://127.0.0.1:${PORT}/`));
let server = site();
open();
await at('/'); step('opens the site');
await click('#next'); await at('/next'); step('links inside the site work');
await press('Back'); await at('/'); step('Back button works');
await click('#pop'); await at('/popup'); step('new-window links stay in the app');
await press('Home'); await at('/'); step('Home button works');

await click('#file');
await until('download', () => readdirSync(downloads).includes('mhs-test-receipt.pdf'));
assert.equal(await evaluate('location.pathname'), '/');
assert.notEqual(ps('press.ps1', 'Try again', '-Find').status, 0);
step('PDF downloads to Downloads and the page stays'); shot('download');

await click('#out');
await until('outside link', () => outsideVisits > 0);
assert.equal(await evaluate('location.host'), `127.0.0.1:${PORT}`); step('outside links open in the normal browser');
spawnSync('taskkill', ['/F', '/IM', 'msedge.exe']);   // its welcome screen covers the app

open(); await sleep(3000);
assert.equal(running(), 1); step('opening it twice keeps one window');

server.closeAllConnections(); await new Promise(r => server.close(r));
await press('Refresh');
await until('no-connection screen', () => ps('press.ps1', 'Try again', '-Find').status === 0);
await sleep(500); shot('no-connection');
server = site(); await sleep(300);
await press('Try again');
await until('recovers', () => ps('press.ps1', 'Try again', '-Find').status !== 0);
await at('/'); step('no-connection screen appears, and Try again recovers');

const locked = spawnSync(setup, ['/S']);
assert.notEqual(locked.status, 0); step('setup refuses to overwrite the app while it is open');
await close();

writeFileSync(config, original);
const direct = spawnSync('curl', ['-sS', '-m', '15', '-o', 'NUL', '-w', '%{http_code}', 'https://mhs.medimine.com.bd/'], { encoding: 'utf8' });
console.log('    live site, asked directly from this computer:', direct.stdout, direct.stderr);
open();
await until('live MHS', async () => (await page()).url.startsWith('https://mhs.medimine.com.bd/')
  && await evaluate('document.readyState==="complete" && !!document.querySelector("input[type=password]")'));
await sleep(1500); shot('live-mhs'); step('live MHS opens with its sign-in form');
spawnSync('taskkill', ['/IM', 'MedimineMHS.exe']);
await until('app closes', () => running() === 0);
open();
await until('quick reopen', () => ps('press.ps1', 'Forgot password?', '-Find').status === 0);
step('opens again right after closing');
await close();

execFileSync(path.join(dir, 'Uninstall.exe'), ['/S']);
await until('uninstall', () => !existsSync(exe) && !existsSync(path.join(home, 'Medimine MHS')));
step('uninstalls and clears its data');
server.close(); other.close();
process.exit(0);
