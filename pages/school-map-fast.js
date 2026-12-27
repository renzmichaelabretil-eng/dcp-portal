// Runs inside the map file, before it draws. Keeps dragging and zooming smooth.
// The map file redraws every border, road and label on each movement. Here a background worker draws them onto
// a picture larger than the window. The page only slides or scales the latest picture, so it never waits for a
// redraw. The worker runs this same script (with a stand-in page), so both always draw the same map.
if (typeof window !== 'undefined') {
  const text = document.currentScript.textContent;
  const names = ['c0', 'c1', 'cn', 'cd', 'cg', 'cr1'];
  const look = () => [fm, fd, names.map(i => +$(i).checked).join('')].join('|');
  const chosen = () => sel ? (sel.s ? 's' + sel.s.i : 'b' + sel.b.i) : '';
  let pic = null, at0 = null, wide = null, wideKey = '', frame = 0, timer = 0, worker = null, busy = false, asked = 0;

  const same = () => at0 && at0.look === look() && at0.sel === chosen() && at0.W === W && at0.H === H && at0.dpr === dpr;
  const covered = () => { const f = k / at0.k, x = tx - f * (at0.tx + at0.m), y = ty - f * (at0.ty + at0.m); return x <= .5 && y <= .5 && x + f * (W + 2 * at0.m) >= W - .5 && y + f * (H + 2 * at0.m) >= H - .5; };
  const isSharp = () => same() && k === at0.k && Math.max(Math.abs(tx - at0.tx), Math.abs(ty - at0.ty)) <= at0.m * .6;
  // Margin around the window, in whole screen pixels, limited so large screens do not use too much memory.
  const margin = () => { let e = Math.round(Math.max(W, H) * dpr * .3); while (e > 0 && (W * dpr + 2 * e) * (H * dpr + 2 * e) > 12e6) e = Math.floor(e * .8) - 1; return Math.max(0, e) / dpr; };
  const view = m => ({k, tx, ty, m, W, H, dpr, look: look(), sel: chosen()});

  const show = () => {
    const f = k / at0.k, x = tx - f * (at0.tx + at0.m), y = ty - f * (at0.ty + at0.m);
    cx.setTransform(1, 0, 0, 1, 0, 0);
    if (!covered()) {
      cx.fillStyle = '#dcedf3'; cx.fillRect(0, 0, cv.width, cv.height);
      if (wide) cx.drawImage(wide, tx * dpr, ty * dpr, X.w * k * dpr, X.h * k * dpr);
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
  // Draw on the page itself: the first picture, and every picture if the browser does not allow the worker.
  const drawHere = m => {
    const c = document.createElement('canvas'), old = [k, tx, ty, W, H], v = view(m);
    c.width = Math.round((W + 2 * m) * dpr); c.height = Math.round((H + 2 * m) * dpr);
    [tx, ty, W, H] = [tx + m, ty + m, W + 2 * m, H + 2 * m];
    try { draw(c.getContext('2d', {willReadFrequently: true}), W, H + 60, dpr); } finally { [k, tx, ty, W, H] = old; }
    pic = c; at0 = v; show();
  };
  const refresh = () => {
    clearTimeout(timer); timer = 0;
    if (isSharp() && wideKey === look()) return;
    if (!worker) { if (!isSharp()) drawHere(margin()); return; }
    if (busy) return; // asked again when the current picture arrives
    busy = true; asked = performance.now();
    worker.postMessage({view: isSharp() ? null : view(margin()), look: look(), fm, fd, boxes: names.map(i => $(i).checked), wide: wideKey !== look()});
  };
  const later = () => {
    clearTimeout(timer);
    // While moving, ask early only when the picture no longer fills the window or is stretched too much.
    const f = at0 ? k / at0.k : 1, urgent = !same() || !covered() || f > 1.7 || f < .6;
    timer = setTimeout(refresh, !worker ? 160 : urgent ? Math.max(0, 120 - (performance.now() - asked)) : 80);
  };
  req = function () {
    frame ||= requestAnimationFrame(() => { frame = 0; if (!at0) drawHere(0); else show(); if (!isSharp() || wideKey !== look()) later(); });
  };

  // The wheel and the + and - buttons glide to the new zoom instead of jumping. Two-finger zoom follows the fingers.
  const zoom0 = zoom; let goal = 0, mine = 0, ax = 0, ay = 0, last = 0, gliding = 0;
  const glide = now => {
    gliding = 0;
    if (k !== mine) return; // something else moved the map
    const part = 1 - Math.exp(-Math.min(50, now - last) / 45), left = goal / k; last = now;
    zoom0(Math.abs(Math.log(left)) < .004 ? left : Math.pow(left, part), ax, ay); mine = k;
    if (Math.abs(Math.log(goal / k)) > 1e-6) gliding = requestAnimationFrame(glide);
  };
  zoom = function (f, x = W / 2, y = H / 2) {
    if (P.size > 1) return zoom0(f, x, y);
    goal = Math.max(.012, Math.min(12, (gliding && k === mine ? goal : k) * f)); mine = k; ax = x; ay = y;
    if (!gliding) { last = performance.now() - 16; gliding = requestAnimationFrame(glide); }
  };

  setTimeout(() => {
    try {
      const url = URL.createObjectURL(new Blob([`
        const stand = {}, element = () => ({style: {}, dataset: {}, checked: true, value: '', addEventListener() {}, getContext: () => ({}), querySelector: element});
        self.document = {getElementById: i => stand[i] ||= element(), querySelector: element, createElement: element};
        self.ResizeObserver = class { observe() {} };
      `, text, `
        ;{
          const paper = new OffscreenCanvas(1, 1), pen = paper.getContext('2d', {willReadFrequently: true});
          const paint = (w, h, r, k1, x, y) => { paper.width = Math.round(w * r); paper.height = Math.round(h * r); [W, H, k, tx, ty] = [w, h, k1, x, y]; draw(pen, w, h + 60, r); return paper.transferToImageBitmap(); };
          onmessage = ({data: d}) => {
            if (d === 'hello') return postMessage('ready');
            fm = d.fm; fd = d.fd; ${JSON.stringify(names)}.forEach((i, n) => $(i).checked = d.boxes[n]);
            const v = d.view, out = {view: v, look: d.look}, give = [];
            if (v) { const i = +v.sel.slice(1); sel = v.sel ? v.sel[0] === 's' ? {s: S[i]} : {b: B[i]} : null; give.push(out.pic = paint(v.W + 2 * v.m, v.H + 2 * v.m, v.dpr, v.k, v.tx + v.m, v.ty + v.m)); }
            else if (d.wide) { sel = null; const z = 1100 / X.h; give.push(out.wide = paint(X.w * z, 1100, 1, z, 0, 0)); }
            postMessage(out, give);
          };
        }`], {type: 'text/javascript'}));
      const w = new Worker(url);
      w.onmessage = ({data: d}) => {
        if (d === 'ready') { worker = w; URL.revokeObjectURL(url); if (at0) refresh(); return; }
        busy = false;
        if (d.wide) { wide?.close(); wide = d.wide; wideKey = d.look; }
        if (d.pic) { pic.close?.(); pic = d.pic; at0 = d.view; }
        req();
      };
      w.onerror = e => { e.preventDefault(); w.terminate(); worker = null; busy = false; if (at0) req(); };
      w.postMessage('hello');
    } catch (e) { worker = null; }
  }, 0);
}
