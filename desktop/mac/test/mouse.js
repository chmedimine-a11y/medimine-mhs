// osascript -l JavaScript mouse.js <x> <y> [click]: moves the real mouse, so the app sees a person's action.
ObjC.import('CoreGraphics');
function run([x, y, click]) {
  const at = $.CGPointMake(Number(x), Number(y));
  for (const type of [$.kCGEventMouseMoved, ...(click ? [$.kCGEventLeftMouseDown, $.kCGEventLeftMouseUp] : [])]) {
    $.CGEventPost($.kCGHIDEventTap, $.CGEventCreateMouseEvent(null, type, at, $.kCGMouseButtonLeft));
    delay(0.1);
  }
}
