// osascript -l JavaScript button.js <process> <name>: presses a button in the process's front window. Fails if there is none.
function run([process, name]) {
  const window = Application('System Events').processes[process].windows[0];
  const button = window.entireContents().find(part => {
    try { return part.role() === 'AXButton' && (part.name() === name || part.title() === name); } catch { return false; }
  });
  if (!button) throw new Error('No button ' + name);
  button.actions['AXPress'].perform();
}
