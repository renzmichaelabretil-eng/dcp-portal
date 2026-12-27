// Runs inside the map file, right after its data (X) and before it draws.
// Replaces the schools saved in the file with the current records (LIVE) from the system.
// X.S row: [school id, name, district no., secondary, recorded barangay, barangay at the point, x, y, status, lat, lon, ground]
{
  const terms = (la, lo) => { const u = (lo - 124.7) / .6, v = (la - 10.9) / .8; return [1, u, v, u*u, u*v, v*v, u*u*u, u*u*v, u*v*v, v*v*v]; };
  const solve = (T, y) => { // least squares by normal equations
    const n = T[0].length, A = [...Array(n)].map((_, i) => [...Array(n + 1)].map((_, j) => T.reduce((s, t, r) => s + t[i] * (j < n ? t[j] : y[r]), 0)));
    for (let i = 0; i < n; i++) {
      let p = i; for (let r = i; r < n; r++) if (Math.abs(A[r][i]) > Math.abs(A[p][i])) p = r;
      [A[i], A[p]] = [A[p], A[i]];
      for (let r = 0; r < n; r++) if (r !== i) { const f = A[r][i] / A[i][i]; A[r] = A[r].map((a, k) => a - f * A[i][k]); }
    }
    return A.map((r, i) => r[n] / r[i]);
  };
  // GPS to map position, worked out from the points already in the file (within about 3 m).
  const known = X.S.filter(s => s[6] != null && s[9] !== ''), T = known.map(s => terms(s[9], s[10]));
  const cx = solve(T, known.map(s => s[6])), cy = solve(T, known.map(s => s[7])), dot = (a, b) => a.reduce((s, v, i) => s + v * b[i], 0);
  const place = (la, lo) => { const t = terms(la, lo); return [Math.round(dot(cx, t)), Math.round(dot(cy, t))]; };

  const shapes = X.B.map(b => { let a = 1e9, c = 1e9, d = -1e9, e = -1e9;
    const rings = b[3].map(r => { let x = 0, y = 0; const o = []; for (let i = 0; i < r.length; i += 2) { x += r[i]; y += r[i+1]; o.push([x, y]); a = Math.min(a, x); c = Math.min(c, y); d = Math.max(d, x); e = Math.max(e, y); } return o; });
    return {rings, box: [a, c, d, e]}; });
  const inside = (x, y) => shapes.findIndex(s => { if (x < s.box[0] || x > s.box[2] || y < s.box[1] || y > s.box[3]) return false;
    let hit = false; for (const r of s.rings) for (let i = 0, j = r.length - 1; i < r.length; j = i++) if ((r[i][1] > y) !== (r[j][1] > y) && x < (r[j][0] - r[i][0]) * (y - r[i][1]) / (r[j][1] - r[i][1]) + r[i][0]) hit = !hit;
    return hit; });

  const plain = s => String(s || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/\(.*?\)/g, ' ').replace(/\b(barangay|brgy|bgy|brg)\b\.?/g, ' ').replace(/[^a-z0-9]+/g, ' ').replace(/\bsta\b/g, 'santa').replace(/\bsto\b/g, 'santo').trim();
  const byName = new Map(); X.B.forEach((b, i) => { const k = X.D[b[1]][1] + '|' + plain(b[0]); byName.set(k, byName.has(k) ? -1 : i); });
  const barangay = (text, district, saved) => { const t = plain(text), i = t ? byName.get(X.D[district][1] + '|' + t) : undefined;
    return i === undefined || i < 0 || (saved >= 0 && plain(X.B[saved][0]).includes(t)) ? saved : i; };

  const old = new Map(X.S.map(s => [String(s[0]), s])), districts = new Map(X.D.map((d, i) => [d[0].toLowerCase(), i])), areas = new Set(X.D.map(d => d[2]));
  X.S = LIVE.flatMap(r => {
    const was = old.get(r.code);
    let d = districts.get(r.district.toLowerCase());
    if (d === undefined && areas.has('Area ' + r.area)) { d = X.D.push([r.district || 'No district', was ? X.D[was[2]][1] : '', 'Area ' + r.area, 0]) - 1; districts.set(r.district.toLowerCase(), d); }
    if (d === undefined) { if (!was) return []; d = was[2]; }
    const rec = barangay(r.barangay, d, was ? was[4] : -1);
    if (r.lat === null) { // no usable GPS in the system: show the area only
      const p = was && was[6] != null ? [was[6], was[7]] : rec >= 0 ? [X.B[rec][4], X.B[rec][5]] : [null, null];
      return [[r.code, r.name, d, r.secondary, rec, p[0] == null ? -1 : rec, p[0], p[1], p[0] == null ? 'none' : 'approx', '', '', [], r]];
    }
    const [x, y] = place(r.lat, r.lon), moved = was && was[6] != null && was[9] !== '' ? Math.hypot(x - was[6], y - was[7]) * 4 : Infinity; // 1 unit = 4 m
    return [[r.code, r.name, d, r.secondary, rec, inside(x, y), x, y, moved < 100 ? was[8] : 'sys', r.lat, r.lon, moved < 500 ? was[11] : [], r]];
  });

  const base = info;
  info = function () {
    base();
    if (!sel || !sel.s) return;
    const r = X.S[sel.s.i][12], dl = $('info').querySelector('dl');
    dl.insertAdjacentHTML('beforeend', `<dt>Offering</dt><dd>${esc(r.offering)}</dd><dt>Teachers</dt><dd>${r.teachers === null ? 'Not recorded' : r.teachers.toLocaleString()}</dd><dt>DCP packages</dt><dd>${r.packages.toLocaleString()} since 2015</dd>`);
    dl.insertAdjacentHTML('afterend', `<p><a target="_blank" rel="noopener" href="index.php?page=school-profile&amp;id=${r.id}">Open school profile</a> &nbsp; <a target="_blank" rel="noopener" href="index.php?page=school-form&amp;id=${r.id}">Edit details or GPS</a></p>`
      + (r.bad ? '<p class="note">The GPS saved in the system is not valid. Please correct it.</p>' : '')
      + (sel.s.st === 'sys' ? '<p>Location from the GPS saved in this system.</p>' : ''));
  };
}
