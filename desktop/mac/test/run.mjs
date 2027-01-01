// Runs on a Mac: installs from the disk image, drives the app against a small local site, then opens the live one.
// Clicks the real mouse and quits browsers, so run it only on a throwaway computer such as a CI runner.
// Usage: node run.mjs <file.dmg> <folder for screenshots>
import { execFileSync, spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, readdirSync, rmSync } from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import assert from 'node:assert/strict';

const [dmg, shots] = process.argv.slice(2).map(p => path.resolve(p));
mkdirSync(shots, { recursive: true });
const app = '/Applications/Medimine MHS.app';
const downloads = path.join(os.homedir(), 'Downloads');
const sleep = ms => new Promise(r => setTimeout(r, ms));
const run = (command, ...args) => execFileSync(command, args, { encoding: 'utf8' });
const shot = name => spawnSync('screencapture', ['-x', path.join(shots, name + '.png')]);
const step = text => console.log('ok  ' + text);
const events = script => run('osascript', '-e', `tell application "System Events" to tell process "Medimine MHS"\n${script}\nend tell`).trim();
const js = (script, ...args) => run('osascript', '-l', 'JavaScript', path.join(import.meta.dirname, script), ...args);
const press = (menu, item) => events(`set frontmost to true\nclick menu item "${item}" of menu "${menu}" of menu bar 1`);
const enabled = (menu, item) => events(`enabled of menu item "${item}" of menu "${menu}" of menu bar 1`) === 'true';
const onScreen = text => js('texts.js').includes(text);
const running = () => spawnSync('pgrep', ['-x', 'MedimineMHS'], { encoding: 'utf8' }).stdout.trim().split('\n').filter(Boolean).length;

async function until(what, check, ms = 30000) {
  const end = Date.now() + ms; let last;
  for (;;) {
    let value; try { value = await check(); } catch (e) { last = e; /* maybe not ready yet */ }
    if (value) return value;
    if (Date.now() > end) { shot('failed'); throw new Error('Timed out: ' + what, { cause: last }); }
    await sleep(300);
  }
}

// Local stand-ins: "site" is MHS, "other" is any outside website. Each page of "site" asks for an expression to run.
const PORT = 8931, OTHER = 8932;
let outsideVisits = 0, waiting = null, agent = '';
const other = http.createServer((q, r) => { if (q.url === '/outside') outsideVisits++; r.end('outside'); }).listen(OTHER, '127.0.0.1');
const site = () => http.createServer(async (q, r) => {
  if (q.url === '/file') return r.writeHead(200, { 'Content-Type': 'application/pdf',
    'Content-Disposition': 'attachment; filename="mhs-test-receipt.pdf"' }).end('%PDF-1.4 test');
  if (q.url === '/ask') return r.end(waiting?.expression ?? '');
  if (q.url === '/answer') {
    let body = ''; for await (const part of q) body += part;
    waiting?.done(JSON.parse(body)); waiting = null;
    return r.end();
  }
  agent = q.headers['user-agent'];
  r.writeHead(200, { 'Content-Type': 'text/html' });
  r.end(`<title>Local</title><h1>${q.url}</h1><p><a id=next href=/next>next</a><p><a id=pop target=_blank href=/popup>popup</a>
    <p><a id=out href=http://127.0.0.1:${OTHER}/outside>out</a><p><a id=file href=/file>file</a>
    <p><button id=sure onclick="window.answer=confirm('Delete this?')">sure</button><p><input id=pick type=file>
    <script>addEventListener('mousemove',e=>window.seen={x:e.clientX,y:e.clientY});setInterval(async()=>{const e=await(await fetch('/ask')).text();
      if(e&&e!==window.last){window.last=e;const v=eval(e);await fetch('/answer',{method:'POST',body:JSON.stringify(v??null)});window.last=''}},150)</script>`);
}).listen(PORT, '127.0.0.1');
const evaluate = expression => new Promise((done, bad) => {
  waiting = { expression, done };
  setTimeout(() => bad(new Error('the page did not answer')), 3000);
});
const at = where => until('page ' + where, async () => await evaluate('location.pathname') === where);
const click = async id => {
  await sleep(500);
  const p = await until('place of ' + id, () => evaluate(`(()=>{const r=document.getElementById('${id}').getBoundingClientRect();
    return{x:r.x+r.width/2,y:r.y+r.height/2}})()`));
  // Where the page sits on the screen: move the mouse and ask the page where it saw it.
  events('set frontmost to true');
  const [x, y] = [400, 400];
  const seen = await until('mouse over the page', () => { js('mouse.js', x, y); js('mouse.js', x + 1, y); return evaluate('window.seen'); });
  js('mouse.js', x + 1 - seen.x + p.x, y - seen.y + p.y, 'click');
};
const open = (...args) => run('open', '-a', app, ...args);
const close = async () => { press('Medimine MHS', 'Quit Medimine MHS'); await until('app closes', () => running() === 0); };

const disk = '/tmp/mhs-disk';
run('hdiutil', 'attach', dmg, '-mountpoint', disk, '-nobrowse', '-readonly');
assert(existsSync(disk + '/Applications'));
rmSync(app, { recursive: true, force: true });
run('ditto', disk + '/Medimine MHS.app', app);
run('hdiutil', 'detach', disk);
run('codesign', '--verify', '--strict', app);
assert.match(run('lipo', '-archs', app + '/Contents/MacOS/MedimineMHS'), /(?=.*arm64)(?=.*x86_64)/);
step(`installs by copying to Applications, for both kinds of Mac (this one: ${os.arch()}, macOS ${run('sw_vers', '-productVersion').trim()})`);

let server = site();
open('--args', '-SiteUrl', `http://127.0.0.1:${PORT}/`);
await at('/'); step('opens the site'); console.log('    ' + agent);
assert(!enabled('View', 'Back'));
await click('next'); await at('/next'); step('links inside the site work');
press('View', 'Back'); await at('/'); step('Back works');
await click('pop'); await at('/popup'); step('new-window links stay in the app');
press('View', 'Home'); await at('/'); step('Home works');

await click('file');
await until('download', () => readdirSync(downloads).includes('mhs-test-receipt.pdf'));
await until('saved message', () => onScreen('Saved to Downloads: mhs-test-receipt.pdf'));
await at('/'); step('PDF downloads to Downloads and the page stays'); shot('download');

await click('sure');
await until('question', () => events('exists sheet 1 of window 1') === 'true'); shot('question');
events('click button "OK" of sheet 1 of window 1');
await until('answer', () => evaluate('window.answer')); step('confirm questions from the page work');
await click('pick');
await until('file chooser', () => events('exists sheet 1 of window 1') === 'true'); shot('file-chooser');
events('key code 53'); await until('file chooser closes', () => events('exists sheet 1 of window 1') === 'false');
step('choosing a file to upload opens the file chooser');
press('File', 'Print…');
await until('print window', () => events('exists sheet 1 of window 1') === 'true'); await sleep(2500); shot('print');
// Newer macOS also asks, over the print window, whether the app may look for network printers.
console.log('    network printer question:', spawnSync('osascript', ['-l', 'JavaScript', path.join(import.meta.dirname, 'button.js'),
  'UserNotificationCenter', 'Allow'], { encoding: 'utf8' }).status === 0 ? 'answered' : 'not asked');
js('button.js', 'Medimine MHS', 'Cancel'); await until('print window closes', () => events('exists sheet 1 of window 1') === 'false');
step('Print opens the print window');

await click('out');
await until('outside link', () => outsideVisits > 0);
await at('/'); step('outside links open in the normal browser');
spawnSync('pkill', ['-x', 'Safari']);

open(); await sleep(2000);
assert.equal(running(), 1); step('opening it twice keeps one window');

server.closeAllConnections(); await new Promise(r => server.close(r));
press('View', 'Refresh');
await until('no-connection screen', () => onScreen('Try again'));
await sleep(500); shot('no-connection');
server = site(); await sleep(300);
events('key code 36');   // Return presses Try again
await at('/'); assert(!onScreen('Try again')); step('no-connection screen appears, and Try again recovers');
await close();

const direct = spawnSync('curl', ['-sS', '-m', '15', '-o', '/dev/null', '-w', '%{http_code}', 'https://mhs.medimine.com.bd/'], { encoding: 'utf8' });
console.log('    live site, asked directly from this computer:', direct.stdout, direct.stderr);
open();
await until('live MHS', () => onScreen('Forgot password?'), 60000);
await sleep(1500); shot('live-mhs'); step('live MHS opens with its sign-in form');
events('click button 1 of window 1');
await until('app closes', () => running() === 0); step('closing the window quits the app');
open();
await until('quick reopen', () => onScreen('Forgot password?'), 60000); step('opens again right after closing');
await close();

// What a downloaded copy meets: macOS must ask about the developer, not call the app damaged.
run('xattr', '-w', 'com.apple.quarantine', '0083;00000000;Safari;', app);
console.log('    first-open check by macOS:', spawnSync('spctl', ['-a', '-vv', app], { encoding: 'utf8' }).stderr.trim());
rmSync(app, { recursive: true });
server.close(); other.close();
process.exit(0);
