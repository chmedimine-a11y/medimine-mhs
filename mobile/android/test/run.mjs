// Drives the app on a running emulator: the test build against a small local site, then the real build on the live one.
// Usage: node run.mjs <debug.apk built with -PsiteUrl=http://10.0.2.2:8000> <release.apk> <folder for screenshots>
import { execFileSync } from 'node:child_process';
import { mkdirSync, writeFileSync } from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import assert from 'node:assert/strict';

const [debugApk, releaseApk, shots] = process.argv.slice(2).map(p => path.resolve(p));
mkdirSync(shots, { recursive: true });
const TEST = 'bd.com.medimine.mhs.debug', REAL = 'bd.com.medimine.mhs';
const adb = (...args) => execFileSync('adb', args, { encoding: 'utf8', timeout: 60000, stdio: ['ignore', 'pipe', 'pipe'] });
const sh = command => adb('shell', command);
const sleep = ms => new Promise(r => setTimeout(r, ms));
const step = text => console.log('ok  ' + text);
const shot = name => writeFileSync(path.join(shots, name + '.png'),
  execFileSync('adb', ['exec-out', 'screencap', '-p'], { maxBuffer: 1 << 26 }));

// The emulator's own home screen can stall at start-up, and its "isn't responding" box would cover the app.
function closeOtherErrors() {
  const stalled = sh('dumpsys window').match(/mCurrentFocus=.*Application Not Responding: ([\w.]+)/)?.[1];
  if (!stalled || stalled.startsWith(REAL)) return;
  const at = screen().match(/text="Wait"[^>]*?bounds="\[(\d+),(\d+)\]/);
  if (at) sh(`input tap ${+at[1] + 20} ${+at[2] + 20}`);
}

async function until(what, check, ms = 30000) {
  const end = Date.now() + ms; let last;
  for (;;) {
    let value; try { value = await check(); } catch (e) { last = e; }
    if (value) return value;
    if (Date.now() > end) {
      shot('failed');
      console.log(front(), sh('dumpsys window').match(/mCurrentFocus=.*/)?.[0], '\n', screen());
      throw new Error('Timed out: ' + what, { cause: last });
    }
    closeOtherErrors();
    await sleep(400);
  }
}

const front = () => sh('dumpsys activity activities').match(/(?:topResumedActivity|mResumedActivity).*/)?.[0] ?? '';
const screen = () => { sh('uiautomator dump /sdcard/ui.xml'); return sh('cat /sdcard/ui.xml'); };
async function tap(label) {
  const [, a, b, c, d] = await until('see ' + label, () => screen()
    .match(new RegExp(`(?:text|content-desc)="${label}"[^>]*?bounds="\\[(\\d+),(\\d+)\\]\\[(\\d+),(\\d+)\\]"`, 'i')));
  sh(`input tap ${(+a + +c) >> 1} ${(+b + +d) >> 1}`);
}
// Which other app opened. It is then stopped, because Chrome's first start can push itself in front again later.
const opened = async what => {
  const id = await until(what, () => {
    const now = sh('dumpsys window').match(/mCurrentFocus=Window\{\S+ \S+ ([\w.]+)\//)?.[1];
    return now && now !== TEST && !/launcher/i.test(now) && now;
  });
  sh(`am force-stop ${id}`);
  return id;
};
const back = () => sh('input keyevent BACK');
// Keys go to the focused window, which for a moment can still be the app that was open before.
const start = async id => {
  sh(`am start -W -n ${id}/bd.com.medimine.mhs.MainActivity`);
  await until('focus on the app', () => sh('dumpsys window').match(/mCurrentFocus=.*/)?.[0].includes(id + '/'));
};
const inFront = (what, id) => until(what, () => front().includes(id + '/'));

// Looks inside the page of the test build.
async function js(expression, gesture = false) {
  const pid = sh(`pidof ${TEST}`).trim();
  // A new port each time, because fetch would reuse a connection that the previous forward has closed.
  const port = adb('forward', 'tcp:0', `localabstract:webview_devtools_remote_${pid}`).trim();
  const page = (await (await fetch(`http://127.0.0.1:${port}/json/list`)).json()).find(t => t.type === 'page');
  const socket = new WebSocket(page.webSocketDebuggerUrl);
  await new Promise((ok, bad) => { socket.onopen = ok; socket.onerror = bad; });
  try {
    return await new Promise((ok, bad) => {
      setTimeout(() => bad(new Error('page did not answer')), 5000);
      socket.onmessage = m => ok(JSON.parse(m.data).result?.result?.value);
      socket.send(JSON.stringify({ id: 1, method: 'Runtime.evaluate', params: { expression, userGesture: gesture, awaitPromise: true } }));
    });
  } finally { socket.close(); }
}
const pageShows = text => until('page shows ' + text, async () => (await js('document.body.innerText')).includes(text));

// A small stand-in for MHS: the sign-in cookie, a workspace with no history, downloads and uploads.
const pdf = Buffer.from('%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj '
  + '3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 300 300]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF');
const html = body => `<!doctype html><meta name=viewport content="width=device-width"><title>MHS test</title><body style="font:20px sans-serif">${body}`;
let uploaded = null, expired = false;
const handler = (req, res) => {
  const signedIn = (req.headers.cookie ?? '').includes('mhs=1');
  const page = (body, code = 200, headers = {}) => { res.writeHead(code, { 'Content-Type': 'text/html', ...headers }); res.end(html(body)); };
  if (req.url === '/') return page(`<h1>Home page</h1><p><a href="/portal">Workspace</a><p><a href="tel:+8801984600800">Call us</a>
    <p><a href="https://example.com/">Elsewhere</a>`, 200, { 'Set-Cookie': 'mhs=1; HttpOnly; Path=/' });
  if (req.url === '/portal') return page(`<nav id=mhs-nav><button data-nav=overview class=active>Overview</button>
    <button data-nav=patient>Patients</button></nav><h1 id=where>overview</h1><dialog id=d>A form</dialog>
    <p><a href="/receipt?n=1">Receipt</a><p><a href="/expired">Expired</a>
    <p><input id=file type=file accept="application/pdf,image/png,image/jpeg" aria-label="Add report"><p id=sent></p><script>
    document.querySelectorAll('[data-nav]').forEach(b => b.onclick = () => {
      document.querySelector('.active').classList.remove('active'); b.classList.add('active'); where.textContent = b.dataset.nav; });
    file.onchange = async () => { await fetch('/upload', { method: 'POST', body: file.files[0] }); sent.textContent = 'sent ' + file.files[0].name; };
    </script>`);
  if (req.url.startsWith('/receipt')) {
    if (!signedIn) return page('no', 403);
    res.writeHead(200, { 'Content-Type': 'application/pdf', 'Content-Disposition': 'attachment; filename="MHS-receipt-1.pdf"' });
    return res.end(pdf);
  }
  if (req.url === '/upload') {
    const parts = []; req.on('data', c => parts.push(c)).on('end', () => { uploaded = Buffer.concat(parts); res.end('ok'); });
    return;
  }
  if (req.url === '/expired') { res.writeHead(signedIn && !expired ? 200 : 403, { 'Content-Type': 'application/pdf' }); expired = true; return res.end(pdf); }
  page('nothing', 404);
};
let server;
const serve = () => new Promise(ok => { server = http.createServer(handler).listen(8000, '0.0.0.0', ok); });
const unplug = () => { server.closeAllConnections(); return new Promise(ok => server.close(ok)); };

// As on a real phone, a working home screen has to be there for Back to return to.
const home = () => until('home screen', () => {
  const ready = /mCurrentFocus=.*launcher.*\//i.test(sh('dumpsys window'));
  if (!ready) sh('input keyevent HOME');
  return ready;
}, 60000);
await serve();
await home();
adb('install', '-r', debugApk);
await start(TEST);
await pageShows('Home page');
step('opens the site');

await js(`document.querySelector('a[href^=tel]').click()`, true);
assert.match(await opened('dialler'), /dialer/);
await start(TEST);
await js(`document.querySelector('a[href^=https]').click()`, true);
assert.match(await opened('browser'), /chrome|browser/);
await start(TEST);
assert.match(await js('document.body.innerText'), /Home page/);
step('phone numbers and other websites open outside');

await home(); // It may have been restarted behind the other apps.
await start(TEST);
await js(`document.querySelector('a[href="/portal"]').click()`, true);
await pageShows('overview');
await js(`document.querySelector('[data-nav=patient]').click(); d.showModal()`);
back();
await until('Back closes the form', async () => (await js('String(d.open)')) === 'false');
assert.equal(await js('where.textContent'), 'patient');
back();
await until('Back returns to the first section', async () => (await js('where.textContent')) === 'overview');
back();
await until('Back leaves the app', () => !front().includes(TEST));
await start(TEST);
assert.equal(await js('where.textContent'), 'overview');
step('Back closes a form, then the section, then the app');

await js(`document.querySelector('a[href^="/receipt"]').click()`, true);
await until('saved message', () => screen().includes('MHS-receipt-1.pdf is in your Downloads folder'));
shot('download');
assert.match(sh('ls /sdcard/Download'), /MHS-receipt-1\.pdf/);
assert.equal(Number(sh('stat -c %s /sdcard/Download/MHS-receipt-1.pdf')), pdf.length);
await tap('Close');
await js(`document.querySelector('a[href="/expired"]').click()`, true);
await until('expired request', () => expired);
await sleep(1500); shot('signed-out-download');
assert.ok(!screen().includes('File saved'));
step('saves a receipt with the signed-in session, and nothing once it has ended');

await tap('Add report[^"]*'); // Newer phones read out the chosen file too.
await until('choice', () => screen().includes('Take a photo'));
shot('choose-file');
await tap('Take a photo');
await until('camera', () => !sh('dumpsys window').match(/mCurrentFocus=.*/)?.[0].includes(TEST));
let broken = false;
await until('shutter', async () => {
  // The Android 10 emulator's own camera app crashes while listing its cameras, whoever opens it.
  broken = /mCurrentFocus=.*Application Error: \S*camera/i.test(sh('dumpsys window'));
  if (broken) return true;
  const ui = screen();
  // The camera app's own first-start questions.
  for (const word of ['Deny', 'Don’t allow', 'NEXT', 'Next']) if (ui.includes(`text="${word}"`)) { await tap(word); return false; }
  return /content-desc="Shutter[^"]*"/i.test(ui);
});
if (broken) {
  await tap('Close app');
  await inFront('app after the camera', TEST);
  console.log('--  no photo test: the emulator\'s camera app crashed');
} else {
  await sleep(1500); shot('camera');
  await tap('Shutter[^"]*');
  await tap('(?:Done|OK)[^"]*');
  await pageShows('sent photo-');
  assert.equal(uploaded.subarray(0, 2).toString('hex'), 'ffd8');
  step('uploads a photo taken with the camera');
}

await tap('Add report[^"]*');
await tap('Choose a file');
await until('file in the picker', async () => {
  const ui = screen();
  if (ui.includes('MHS-receipt-1.pdf')) return true;
  if (ui.includes('Show roots')) { await tap('Show roots'); await sleep(800); await tap('Downloads'); await sleep(800); }
  return screen().includes('MHS-receipt-1.pdf');
});
shot('files');
await tap('MHS-receipt-1.pdf');
await pageShows('sent MHS-receipt-1.pdf');
assert.ok(uploaded.equals(pdf));
step('uploads a file picked on the phone');

await tap('Print');
await inFront('print screen', 'com.android.printspooler');
await sleep(1500); shot('print');
back();
await inFront('app after printing', TEST);
step('prints');

await js(`document.querySelector('[data-nav=patient]').click()`);
sh('settings put system accelerometer_rotation 0'); sh('settings put system user_rotation 1');
await sleep(2000); shot('sideways');
assert.equal(await js('where.textContent'), 'patient');
sh('settings put system user_rotation 0');
step('turning the phone keeps the page');

await unplug();
await tap('Refresh');
await until('no-connection screen', () => screen().includes('MHS can&apos;t be reached') || screen().includes("MHS can't be reached"));
shot('no-connection');
await serve();
await tap('Try again');
await pageShows('overview');
await until('page visible again', () => !screen().includes('Try again'));
step('a lost connection shows Try again, which works');

sh('svc wifi disable; svc data disable');
await sleep(2000);
await tap('Refresh');
await until('offline screen', () => screen().includes('Try again'));
await sleep(4000);
sh('svc wifi enable; svc data enable');
await pageShows('overview');
step('reopens the page by itself when the phone is back online');

adb('uninstall', TEST);
adb('install', '-r', releaseApk);
await start(REAL);
await until('live sign-in page', () => /sign in|log in/i.test(screen()), 60000);
await sleep(2000); shot('live');
assert.ok(front().includes(REAL + '/'));
assert.doesNotMatch(sh(`run-as ${REAL} id 2>&1 || true`), /^uid=/);
step('the real build opens the live MHS site');
server.close(); server.closeAllConnections();
process.exit(0);
