// osascript -l JavaScript texts.js: every name and text in the app's window, one per line.
function run() {
  const window = Application('System Events').processes['Medimine MHS'].windows[0];
  const read = (part, name) => { try { return part[name](); } catch { return null; } };
  return window.entireContents().flatMap(part => [read(part, 'name'), read(part, 'value')])
    .filter(text => typeof text === 'string' && text).join('\n');
}
