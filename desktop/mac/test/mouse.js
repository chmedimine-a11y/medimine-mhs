// osascript -l JavaScript mouse.js <x> <y>: a real left click, so the app sees a person's action.
ObjC.import('CoreGraphics');
function run([x, y]) {
  const at = $.CGPointMake(Number(x), Number(y));
  for (const type of [$.kCGEventMouseMoved, $.kCGEventLeftMouseDown, $.kCGEventLeftMouseUp]) {
    $.CGEventPost($.kCGHIDEventTap, $.CGEventCreateMouseEvent(null, type, at, $.kCGMouseButtonLeft));
    delay(0.1);
  }
}
