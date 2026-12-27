// Runs inside the map file, before it draws. Makes dragging and zooming smooth.
// The map file redraws every border, road and label on each movement. Here it is drawn once onto a
// picture larger than the window; movement only slides or scales that picture, and a sharp redraw follows
// when the movement stops.
{
  const pic = document.createElement('canvas'), wide = document.createElement('canvas');
  let at0 = null, wideKey = '', frame = 0, timer = 0, cost = 0;
  const boxes = () => ['c0', 'c1', 'cn', 'cd', 'cg', 'cr1'].map(i => +$(i).checked).join('');
  const look = () => [fm, fd, boxes()].join('|');
  const same = () => at0 && at0.look === look() && at0.sel === (sel && (sel.s || sel.b)) && at0.W === W && at0.H === H && at0.dpr === dpr;

  // Draw with another view, then put the current one back. The extra 60 keeps the file's own scale bar off the picture.
  const render = (canvas, w, h, ratio, k1, x1, y1) => {
    const old = [k, tx, ty, W, H];
    canvas.width = Math.round(w * ratio); canvas.height = Math.round(h * ratio);
    [k, tx, ty, W, H] = [k1, x1, y1, w, h];
    try { draw(canvas.getContext('2d'), w, h + 60, ratio); } finally { [k, tx, ty, W, H] = old; }
  };
  const sharp = () => {
    const start = performance.now();
    // Margin around the window, in screen pixels, limited so very large screens do not use too much memory.
    let edge = Math.round(Math.max(W, H) * dpr * .3);
    while (edge > 0 && (W * dpr + 2 * edge) * (H * dpr + 2 * edge) > 16e6) edge = Math.floor(edge * .8) - 1;
    edge = Math.max(0, edge);
    const m = edge / dpr;
    render(pic, W + 2 * m, H + 2 * m, dpr, k, tx + m, ty + m);
    at0 = {k, tx, ty, m, W, H, dpr, look: look(), sel: sel && (sel.s || sel.b)};
    show();
    cost = performance.now() - start;
  };
  // Small picture of the whole map, seen at the edges while zooming out or dragging far.
  const overview = () => {
    if (wideKey === look()) return;
    const z = 1100 / X.h, keep = sel; sel = null;
    try { render(wide, X.w * z, 1100, 1, z, 0, 0); wideKey = look(); } finally { sel = keep; }
  };
  const covered = () => { const f = k / at0.k, x = tx - f * (at0.tx + at0.m), y = ty - f * (at0.ty + at0.m); return x <= .5 && y <= .5 && x + f * (W + 2 * at0.m) >= W - .5 && y + f * (H + 2 * at0.m) >= H - .5; };
  const show = () => {
    const f = k / at0.k, x = tx - f * (at0.tx + at0.m), y = ty - f * (at0.ty + at0.m);
    cx.setTransform(1, 0, 0, 1, 0, 0);
    if (!covered()) {
      cx.fillStyle = '#dcedf3'; cx.fillRect(0, 0, cv.width, cv.height);
      if (wideKey === look()) cx.drawImage(wide, tx * dpr, ty * dpr, X.w * k * dpr, X.h * k * dpr);
    }
    if (f === 1) cx.drawImage(pic, Math.round(x * dpr), Math.round(y * dpr));
    else cx.drawImage(pic, x * dpr, y * dpr, pic.width * f, pic.height * f);
    // Scale bar, same as the file draws it.
    cx.setTransform(dpr, 0, 0, dpr, 0, 0);
    const m = [100, 200, 500, 1e3, 2e3, 5e3, 1e4, 2e4].filter(v => v / X.q * k < 150).pop() || 100, w = m / X.q * k;
    cx.fillStyle = '#ffffffd0'; cx.fillRect(8, H - 58, w + 16, 30); cx.fillStyle = '#111'; cx.fillRect(16, H - 37, w, 4);
    cx.font = '12px "Segoe UI",sans-serif'; cx.textAlign = 'left'; cx.textBaseline = 'alphabetic';
    cx.fillText(m < 1e3 ? m + ' m' : m / 1e3 + ' km', 16, H - 42);
  };
  const settle = () => {
    timer = 0;
    // A drag that stays well inside the picture is already sharp.
    if (!same() || k !== at0.k || Math.max(Math.abs(tx - at0.tx), Math.abs(ty - at0.ty)) > at0.m * .6) sharp();
    (window.requestIdleCallback || setTimeout)(overview);
  };
  req = function () {
    frame ||= requestAnimationFrame(() => {
      frame = 0; clearTimeout(timer);
      if (!same() || (!covered() && cost < 12)) sharp(); else show();
      timer = setTimeout(settle, 160);
    });
  };
}
