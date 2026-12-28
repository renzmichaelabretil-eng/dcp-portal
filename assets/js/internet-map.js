(() => {
  const root = document.getElementById('internet-map');
  if (!root) return;
  const { schools, bands } = JSON.parse(document.getElementById('internet-map-data').textContent);
  const $ = id => document.getElementById(id);
  const area = $('internet-area'), district = $('internet-district'), reset = $('internet-reset');
  const rows = [...document.querySelectorAll('.internet-district-table tbody tr')];
  const esc = text => String(text).replace(/[&<>"']/g, c => `&#${c.charCodeAt(0)};`);
  const number = value => value.toLocaleString('en-US');
  const middle = values => { const v = [...values].sort((a, b) => a - b), n = v.length; return n ? (v[(n - 1) >> 1] + v[n >> 1]) / 2 : null; };
  let view = 'speed';

  // One heat scale for both views: red always means the internet is worst there, blue means best.
  // No green, because color-blind users can mistake it for orange or red.
  const HEAT = ['#c4161c', '#f57f20', '#fdd849', '#57b0e3', '#1f5fbf'];
  const SPEED_AT = [8, 15, 25, 40, 60];
  const UNTESTED = '#ffffff', NONE = '#191919';
  const STATUS_AT = { good: 4, weak: 1, none: 0 };
  const STATUS_TEXT = { good: 'Connected', weak: 'Underserved (slow, weak or poorly rated)', none: 'No internet recorded' };
  const level = (steps, value) => steps.reduce((found, [from], i) => value >= from ? i : found, 0);
  const statusOf = s => s.rank === 3 ? 'good' : s.rank === 2 ? 'weak' : 'none';
  const heatColor = (() => {
    const colors = HEAT.map(hex => [1, 3, 5].map(i => parseInt(hex.slice(i, i + 2), 16)));
    return position => { const at = Math.max(0, Math.min(HEAT.length - 1.0001, position)), i = Math.floor(at), part = at - i; return colors[i].map((c, n) => c + (colors[i + 1][n] - c) * part); };
  })();
  // Where a speed falls on the five-color scale, from 0 (red) to 4 (blue). Equal ratios get equal steps.
  const speedPosition = speed => {
    if (speed <= SPEED_AT[0]) return 0;
    for (let i = 1; i < SPEED_AT.length; i++) if (speed <= SPEED_AT[i]) return i - 1 + Math.log(speed / SPEED_AT[i - 1]) / Math.log(SPEED_AT[i] / SPEED_AT[i - 1]);
    return SPEED_AT.length - 1;
  };
  // A school's own place on the scale, or null when it has no speed test to show.
  const position = s => view === 'status' ? STATUS_AT[statusOf(s)] : s.speed === null ? null : speedPosition(s.speed);
  const schoolColor = s => position(s) !== null ? `rgb(${heatColor(position(s)).map(Math.round)})` : s.rank < 2 ? NONE : UNTESTED;

  // ---- Districts ----
  const districts = [...schools.reduce((all, s) => {
    if (!s.district) return all;
    const key = s.area + '|' + s.district;
    if (!all.has(key)) all.set(key, { name: s.district, area: s.area, schools: [] });
    all.get(key).schools.push(s);
    return all;
  }, new Map()).values()];
  const matches = d => (!area.value || d.area === area.value) && (!district.value || d.name === district.value);
  const listed = () => schools.filter(s => matches({ area: s.area, name: s.district }));

  /*
   * The system has no official district boundaries, so each spot near a school goes to the district
   * whose schools are closest around it. The outlines are approximate, and the page says so.
   */
  const CELL_KM = .35, REACH_KM = 4.5, SPREAD_KM = 1.8, STRAY_KM = 15, MIN_PATCH = 30;
  const mercator = lat => Math.log(Math.tan(Math.PI / 4 + lat * Math.PI / 360));
  const latitude = y => (Math.atan(Math.exp(y)) - Math.PI / 4) * 360 / Math.PI;
  const outlineDistricts = () => {
    const kmLon = 111.32 * Math.cos(10.9 * Math.PI / 180), points = [];
    districts.forEach((d, owner) => {
      const placed = d.schools.filter(s => s.lat !== null);
      if (!placed.length) return;
      d.center = [middle(placed.map(s => s.lat)), middle(placed.map(s => s.lon))];
      // A school far from the rest of its district most likely has a wrong GPS.
      placed.filter(s => Math.hypot((s.lat - d.center[0]) * 111, (s.lon - d.center[1]) * kmLon) <= STRAY_KM)
        .forEach(s => { points.push({ owner, x: s.lon, y: mercator(s.lat) }); });
    });
    if (!points.length) return;
    const cell = CELL_KM / kmLon, cellY = cell * Math.PI / 180, reach = Math.ceil(REACH_KM / CELL_KM);
    const west = Math.min(...points.map(p => p.x)) - (reach + 2) * cell, north = Math.max(...points.map(p => p.y)) + (reach + 2) * cellY;
    const w = Math.ceil((Math.max(...points.map(p => p.x)) - west) / cell) + reach + 2, h = Math.ceil((north - Math.min(...points.map(p => p.y))) / cellY) + reach + 2;
    const owners = new Int16Array(w * h).fill(-1), best = new Float32Array(w * h);
    districts.forEach((d, owner) => {
      const sums = new Map();
      points.filter(p => p.owner === owner).forEach(p => {
        const px = (p.x - west) / cell - .5, py = (north - p.y) / cellY - .5;
        for (let y = Math.ceil(py - reach); y <= py + reach; y++) for (let x = Math.ceil(px - reach); x <= px + reach; x++) {
          const km = Math.hypot(x - px, y - py) * CELL_KM;
          if (km <= REACH_KM) sums.set(y * w + x, (sums.get(y * w + x) || 0) + Math.exp(-km * km / (2 * SPREAD_KM * SPREAD_KM)));
        }
      });
      sums.forEach((sum, i) => { if (sum > best[i]) { best[i] = sum; owners[i] = owner; } });
    });
    // Follow the edge of each district's cells into closed rings.
    const next = districts.map(() => new Map()), W = w + 1;
    const edge = (owner, from, to) => { const m = next[owner]; m.has(from) ? m.get(from).push(to) : m.set(from, [to]); };
    for (let y = 1; y < h - 1; y++) for (let x = 1; x < w - 1; x++) {
      const i = y * w + x, o = owners[i];
      if (o < 0) continue;
      const a = y * W + x, b = a + 1, c = a + W + 1, e = a + W;
      if (owners[i - w] !== o) edge(o, a, b);
      if (owners[i + 1] !== o) edge(o, b, c);
      if (owners[i + w] !== o) edge(o, c, e);
      if (owners[i - 1] !== o) edge(o, e, a);
    }
    districts.forEach((d, owner) => {
      const rings = [], m = next[owner];
      while (m.size) {
        const start = m.keys().next().value, ring = [];
        let at = start;
        do {
          ring.push([at % W, Math.floor(at / W)]);
          const ends = m.get(at), to = ends.pop();
          if (!ends.length) m.delete(at);
          at = to;
        } while (at !== start);
        const size = Math.abs(ring.reduce((sum, [x, y], i) => { const [nx, ny] = ring[(i + 1) % ring.length]; return sum + x * ny - nx * y; }, 0) / 2);
        rings.push({ ring, size });
      }
      const largest = Math.max(0, ...rings.map(r => r.size));
      d.outline = rings.filter(r => r.size >= Math.min(MIN_PATCH, largest)).map(({ ring }) => {
        // Average neighboring corners to turn the staircase into a curve, then round it once more.
        const n = ring.length, mids = ring.map((_, i) => {
          let x = 0, y = 0;
          for (let k = -3; k <= 3; k++) { const p = ring[(i + k + n) % n]; x += p[0] / 7; y += p[1] / 7; }
          return [x, y];
        });
        return mids.flatMap(([x, y], i) => { const [nx, ny] = mids[(i + 1) % mids.length]; return [[x * .75 + nx * .25, y * .75 + ny * .25], [x * .25 + nx * .75, y * .25 + ny * .75]]; })
          .map(([x, y]) => [latitude(north - y * cellY), west + x * cell]);
      });
    });
  };

  // ---- Map ----
  const DOT_ZOOM = 11.5, TAP = 22, PIXEL = 2;
  let map = null, heat = null, labels = null, dots = null, ring = null, tip = null, popup = null, opened = null, onMap = [];
  const at = s => [s.lat, s.lon];
  /*
   * Heat: every school glows in the color of its own result. Where glows meet, the closest school counts
   * most, so the spot on top of a school always keeps that school's color. The colors themselves are mixed, because
   * averaging the results would paint a yellow "medium" ring between a slow and a fast school. Only the visible part is drawn,
   * and it is redrawn after each move so the glows stay a readable size at every zoom.
   */
  const drawHeat = () => {
    const radius = Math.max(12, Math.min(52, 15 * 1.42 ** (map.getZoom() - 9))) / PIXEL, reach = Math.ceil(radius);
    const size = map.getSize(), edge = size.multiplyBy(.25).round(), from = L.point(0, 0).subtract(edge), to = size.add(edge);
    const w = Math.ceil((to.x - from.x) / PIXEL), h = Math.ceil((to.y - from.y) / PIXEL);
    const sum = new Float32Array(w * h * 3), weight = new Float32Array(w * h), glow = new Float32Array(w * h);
    onMap.forEach(s => {
      const value = position(s);
      if (value === null) return;
      const color = heatColor(value), p = map.latLngToContainerPoint(at(s)).subtract(from).divideBy(PIXEL);
      for (let y = Math.max(0, Math.ceil(p.y - reach)); y <= Math.min(h - 1, p.y + reach); y++) for (let x = Math.max(0, Math.ceil(p.x - reach)); x <= Math.min(w - 1, p.x + reach); x++) {
        const far = Math.hypot(x - p.x, y - p.y) / radius, i = y * w + x;
        if (far >= 1) continue;
        const share = (1 - far) ** 2 / (far * far + .01) ** 2;
        for (let n = 0; n < 3; n++) sum[i * 3 + n] += share * color[n];
        weight[i] += share; glow[i] = Math.max(glow[i], 1 - far);
      }
    });
    const canvas = document.createElement('canvas');
    canvas.width = w; canvas.height = h;
    const pen = canvas.getContext('2d'), image = pen.createImageData(w, h);
    for (let i = 0; i < weight.length; i++) {
      if (!weight[i]) continue;
      const fade = Math.min(1, glow[i] / .6);
      image.data.set([sum[i * 3] / weight[i], sum[i * 3 + 1] / weight[i], sum[i * 3 + 2] / weight[i], 255 * fade * fade * (3 - 2 * fade)], i * 4);
    }
    pen.putImageData(image, 0, 0);
    const bounds = L.latLngBounds(map.containerPointToLatLng(from), map.containerPointToLatLng(from.add([w * PIXEL, h * PIXEL])));
    heat?.remove();
    heat = L.imageOverlay(canvas.toDataURL(), bounds, { pane: 'heat', interactive: false, opacity: .85 }).addTo(map);
  };
  const drawSchools = () => {
    dots.clearLayers();
    const close = map.getZoom() >= DOT_ZOOM, radius = Math.min(8, map.getZoom() - 6);
    // Slow and unconnected schools are drawn last so faster neighbors do not cover them.
    const order = s => position(s) ?? (s.rank < 2 ? -1 : 9);
    [...onMap].sort((a, b) => order(b) - order(a)).forEach(s => {
      const color = schoolColor(s);
      L.circleMarker(at(s), close
        ? { pane: 'schools', interactive: false, radius, color: color === UNTESTED ? '#666666' : '#ffffff', weight: 1.5, fillColor: color, fillOpacity: 1 }
        : { pane: 'schools', interactive: false, radius: 1.3, stroke: false, fillColor: NONE, fillOpacity: .6 }).addTo(dots);
    });
  };
  const drawLabels = () => {
    labels.clearLayers();
    if (district.value) return;
    const taken = [];
    districts.filter(d => d.outline?.length && matches(d)).sort((a, b) => b.schools.length - a.schools.length).forEach(d => {
      const p = map.latLngToContainerPoint(d.center), width = d.name.length * 6.5 + 8, box = [p.x - width / 2, p.y - 9, p.x + width / 2, p.y + 9];
      if (taken.some(t => box[0] < t[2] && box[2] > t[0] && box[1] < t[3] && box[3] > t[1])) return;
      taken.push(box);
      L.marker(d.center, { interactive: false, keyboard: false, icon: L.divIcon({ className: 'internet-map-label', iconSize: [width, 18], html: esc(d.name) }) }).addTo(labels);
    });
  };
  const fit = () => {
    const shown = districts.filter(d => d.shape && matches(d));
    if (shown.length) map.fitBounds(shown.reduce((all, d) => all.extend(d.shape.getBounds()), L.latLngBounds([])), { padding: [12, 12], maxZoom: 13.5, animate: false });
  };
  const speedText = s => s.speed === null ? 'Not tested' : number(Math.round(s.speed * 10) / 10) + ' Mbps';
  const schoolDetails = s => `<strong>${esc(s.name)}</strong><br>${esc(s.code)} · Area ${esc(s.area)} · ${esc(s.district)}`
    + `<br><b>${s.speed === null ? 'Speed not tested' : `${number(s.speed)} Mbps download</b> · <b>${bands[level(bands, s.speed)][1].split(':')[0]}`}</b><br>${STATUS_TEXT[statusOf(s)]}`;
  // Circle a school on the map and mark where its speed falls on the color bar.
  const point = s => {
    const mark = document.querySelector('.internet-map-scale em'), place = s && position(s);
    if (map) s && s.lat !== null ? ring.setLatLng(at(s)).addTo(map) : ring.remove();
    if (!mark) return;
    mark.hidden = place === null;
    if (place !== null) { mark.style.left = place / (HEAT.length - 1) * 100 + '%'; mark.textContent = speedText(s); }
  };
  const open = s => {
    tip.remove();
    popup.setLatLng(at(s)).setContent(`${schoolDetails(s)}${s.providers.length ? '<br>' + s.providers.map(esc).join('<br>') : ''}<br><a href="index.php?page=school-profile&amp;id=${s.id}">Open school profile</a>`).openOn(map);
    opened = s;
  };
  // Glows are bigger than the school itself, so pointing or tapping near a school counts as choosing it.
  const nearest = spot => {
    let found = null, best = TAP;
    onMap.forEach(s => { const far = map.latLngToContainerPoint(at(s)).distanceTo(spot); if (far <= best) { best = far; found = s; } });
    return found;
  };
  if (window.L) {
    outlineDistricts();
    map = L.map('internet-map-canvas', { minZoom: 8, zoomSnap: .1, wheelPxPerZoomLevel: 90 }).setView([10.9, 124.75], 9);
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, className: 'internet-map-tiles', attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors' }).addTo(map);
    map.createPane('heat').style.zIndex = 350;
    map.createPane('schools').style.zIndex = 450;
    labels = L.layerGroup().addTo(map); dots = L.layerGroup().addTo(map);
    districts.filter(d => d.outline?.length).forEach(d => { d.shape = L.polygon(d.outline, { interactive: false, fill: false, color: '#333333', smoothFactor: .5 }).addTo(map); });
    ring = L.circleMarker([0, 0], { pane: 'schools', interactive: false, radius: 11, color: NONE, weight: 3, fill: false });
    tip = L.tooltip({ direction: 'top', offset: [0, -10], opacity: 1 });
    popup = L.popup({ offset: [0, -4] }).on('remove', () => { opened = null; });
    let over = null;
    const leave = () => { over = null; tip.remove(); point(null); map.getContainer().style.cursor = ''; };
    map.on('mousemove', event => {
      const s = nearest(event.containerPoint);
      if (s === over) return;
      if (!s) return leave();
      over = s; point(s);
      map.getContainer().style.cursor = 'pointer';
      if (s === opened) tip.remove(); else tip.setLatLng(at(s)).setContent(schoolDetails(s)).addTo(map);
    });
    map.on('mouseout', leave);
    map.on('click', event => { const s = nearest(event.containerPoint); if (s) open(s); });
    map.on('moveend', drawHeat);
    map.on('zoomend', () => { drawLabels(); drawSchools(); });
  } else {
    $('internet-map-canvas').innerHTML = '<div class="empty">The map could not load. Check your connection and refresh the page. The table below still works.</div>';
  }

  // ---- Totals, legend and list ----
  const LIST_SIZE = 100;
  const chip = (value, text) => `<span class="summary-chip"><strong>${value}</strong> ${text}</span>`;
  const key = (color, text, kind = '') => `<li><i class="dot ${kind}" style="background:${color}"></i>${text}</li>`;
  const legend = () => {
    $('internet-legend').innerHTML = view === 'speed'
      ? `<strong>Download speed of each school</strong><div class="internet-map-scale"><span>Slow</span><div><i style="background:linear-gradient(90deg,${HEAT.join(',')})"></i><em hidden></em><small>${SPEED_AT.map((v, i) => `<b>${v}${i === 4 ? '+ Mbps' : ''}</b>`).join('')}</small></div><span>Fast</span></div><ul>${key(UNTESTED, 'Speed not tested', 'hollow')}${key(NONE, 'No internet recorded')}</ul>`
      : '<strong>Internet of each school</strong><ul>' + ['good', 'weak', 'none'].map(kind => key(HEAT[STATUS_AT[kind]], STATUS_TEXT[kind])).join('') + '</ul>';
  };
  const rank = () => {
    const all = listed(), order = s => view === 'status' ? s.rank : s.speed ?? (s.rank < 2 ? -1 : Infinity);
    const value = s => view === 'status' ? { good: 'Connected', weak: 'Underserved', none: 'No internet' }[statusOf(s)] : s.speed === null && s.rank < 2 ? 'No internet' : speedText(s);
    // One district lists every school. A wider view lists only the schools that most need attention.
    const list = (district.value ? all : all.filter(s => view === 'status' ? s.rank < 3 : s.speed !== null))
      .sort((a, b) => (order(a) === order(b) ? 0 : order(a) - order(b)) || a.name.localeCompare(b.name)).slice(0, district.value ? undefined : LIST_SIZE);
    $('internet-rank-title').textContent = district.value ? `Schools in ${district.value}` : view === 'speed' ? `${list.length} slowest schools` : `${list.length} schools that need internet most`;
    $('internet-rank').innerHTML = list.map(s => {
      const color = schoolColor(s), notes = [district.value ? '' : esc(s.district), s.lat === null ? 'No usable GPS' : ''].filter(Boolean).join(' · ');
      const inside = `<i style="background:${color}"${color === UNTESTED ? ' class="hollow"' : ''}></i><span>${esc(s.name)}${notes ? `<small>${notes}</small>` : ''}</span><b>${value(s)}</b>`;
      return `<li>${s.lat === null || !map ? `<a href="index.php?page=school-profile&amp;id=${s.id}">${inside}</a>` : `<button type="button" data-school="${s.id}">${inside}</button>`}</li>`;
    }).join('');
    $('internet-rank').scrollTop = 0;
  };
  const update = move => {
    const list = listed(), tested = list.filter(s => s.speed !== null), typical = middle(tested.map(s => s.speed));
    const count = kind => list.filter(s => statusOf(s) === kind).length;
    $('internet-summary').innerHTML = view === 'speed'
      ? chip(typical === null ? 'Not recorded' : typical.toFixed(1) + ' Mbps', 'typical download speed') + chip(number(tested.filter(s => s.speed < 10).length), 'schools under 10 Mbps') + chip(`${number(tested.length)} of ${number(list.length)}`, 'schools tested')
      : chip(number(count('good')), 'connected') + chip(number(count('weak')), 'underserved') + chip(number(count('none')), 'no internet recorded');
    $('internet-hint').textContent = 'Click a spot to see the school.';
    $('internet-note').textContent = (view === 'speed' ? 'Each spot is one school, colored by its own fastest measured speed.' : 'Each spot is one school, colored by its own recorded internet status.')
      + ' The glow only makes it easier to see. It does not show signal coverage. District lines are approximate, not official boundaries.';
    reset.hidden = !area.value && !district.value;
    rows.forEach(row => { row.hidden = (area.value && row.dataset.area !== area.value) || (district.value && row.dataset.district !== district.value); });
    legend(); rank();
    if (!map) return;
    onMap = list.filter(s => s.lat !== null);
    tip.remove(); point(null);
    if (opened && !onMap.includes(opened)) popup.remove(); else if (opened) open(opened);
    districts.forEach(d => d.shape?.setStyle({ weight: district.value ? 2 : 1, opacity: matches(d) ? district.value ? .9 : .35 : 0 }));
    if (move) fit();
    drawHeat(); drawLabels(); drawSchools();
  };
  const limitDistricts = () => {
    [...district.options].forEach(option => { option.hidden = option.disabled = !!(area.value && option.value && option.dataset.area !== area.value); });
    if (district.selectedOptions[0]?.disabled) district.value = '';
  };
  const choose = (areaName, districtName) => { area.value = areaName; limitDistricts(); district.value = districtName; update(true); };

  root.querySelectorAll('[data-view]').forEach(button => button.addEventListener('click', () => {
    view = button.dataset.view;
    root.querySelectorAll('[data-view]').forEach(b => b.setAttribute('aria-pressed', String(b === button)));
    update(false);
  }));
  area.addEventListener('change', () => { limitDistricts(); update(true); });
  district.addEventListener('change', () => update(true));
  reset.addEventListener('click', () => { choose('', ''); area.focus(); });
  const inList = event => { const id = event.target.closest('[data-school]')?.dataset.school; return id ? schools.find(s => String(s.id) === id) : null; };
  ['mouseover', 'focusin'].forEach(type => $('internet-rank').addEventListener(type, event => point(inList(event))));
  ['mouseout', 'focusout'].forEach(type => $('internet-rank').addEventListener(type, () => point(null)));
  $('internet-rank').addEventListener('click', event => {
    const s = inList(event), frame = $('internet-legend');
    if (!s) return;
    map.setView(at(s), Math.max(map.getZoom(), 13), { animate: false });
    open(s);
    // On phones the list is below the map, so bring the map back into view.
    if (frame.getBoundingClientRect().top < 0) frame.scrollIntoView({ behavior: 'smooth', block: 'start' });
  });
  document.querySelector('.internet-district-table').addEventListener('click', event => {
    const button = event.target.closest('.internet-district-link');
    if (!button) return;
    const row = button.closest('tr');
    choose(row.dataset.area, row.dataset.district);
    root.scrollIntoView({ behavior: 'smooth', block: 'start' });
  });
  update(true);
})();
