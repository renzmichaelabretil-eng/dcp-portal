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

  // One heat scale for both views: red always means the internet is worst there, blue means best.
  // No green, because color-blind users can mistake it for orange or red.
  const HEAT = ['#c4161c', '#f57f20', '#fdd849', '#57b0e3', '#1f5fbf'];
  const SPEED = [HEAT[0], HEAT[1], HEAT[3], HEAT[4]];
  const SPEED_AT = [8, 15, 25, 40, 60], HELP_AT = [80, 60, 45, 30, 15];
  const UNTESTED = '#ffffff', NONE = '#191919';
  const STATUS = { good: HEAT[4], weak: HEAT[1], none: NONE };
  const STATUS_TEXT = { good: 'Connected', weak: 'Underserved (slow, weak or poorly rated)', none: 'No internet recorded' };
  const MIN_TESTS = 3, SCHOOL_ZOOM = 11.5;
  const level = (steps, value) => steps.reduce((found, [from], i) => value >= from ? i : found, 0);
  const statusOf = s => s.rank === 3 ? 'good' : s.rank === 2 ? 'weak' : 'none';
  const schoolColor = s => view === 'status' ? STATUS[statusOf(s)] : s.speed !== null ? SPEED[level(bands, s.speed)] : s.rank < 2 ? NONE : UNTESTED;
  let view = 'speed';

  // ---- Districts ----
  const districts = [...schools.reduce((all, s) => {
    if (!s.district) return all;
    const key = s.area + '|' + s.district;
    if (!all.has(key)) all.set(key, { name: s.district, area: s.area, schools: [] });
    all.get(key).schools.push(s);
    return all;
  }, new Map()).values()];
  districts.forEach(d => {
    d.schools.forEach(s => { s.home = d; });
    const tested = d.schools.filter(s => s.speed !== null);
    d.tested = tested.length;
    d.speed = d.tested >= MIN_TESTS ? middle(tested.map(s => s.speed)) : null;
    d.needHelp = d.schools.filter(s => s.rank < 3).length;
    d.help = Math.round(100 * d.needHelp / d.schools.length);
  });
  const districtValue = d => view === 'status' ? d.help + '%' : d.speed === null ? '' : d.speed.toFixed(d.speed < 10 ? 1 : 0) + ' Mbps';
  const matches = d => (!area.value || d.area === area.value) && (!district.value || d.name === district.value);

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
        .forEach(s => { s.placed = true; points.push({ owner, x: s.lon, y: mercator(s.lat) }); });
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

  // ---- Heat surface: each spot takes the typical result of the schools around it, blended smoothly. ----
  const HEAT_CELL_KM = .4, HEAT_SPREAD_KM = 2.8, HEAT_REACH_KM = 8, SOLID_KM = 2.5, FADE_KM = 6, DISTRICT_SHARE = .65;
  const rgb = hex => [1, 3, 5].map(i => parseInt(hex.slice(i, i + 2), 16));
  const heatColor = (() => {
    const colors = HEAT.map(rgb);
    return position => { const at = Math.max(0, Math.min(HEAT.length - 1.0001, position)), i = Math.floor(at), part = at - i; return colors[i].map((c, n) => c + (colors[i + 1][n] - c) * part); };
  })();
  // Where a value falls on the five-color scale, from 0 (red) to 4 (blue).
  const scalePosition = (stops, value) => {
    const up = stops[4] > stops[0], before = (a, b) => up ? a <= b : a >= b;
    if (before(value, stops[0])) return 0;
    for (let i = 1; i < stops.length; i++) if (before(value, stops[i])) return i - 1 + (value - stops[i - 1]) / (stops[i] - stops[i - 1]);
    return stops.length - 1;
  };
  const districtPosition = d => view === 'status' ? scalePosition(HELP_AT, d.help) : d.speed === null ? null : scalePosition(SPEED_AT.map(Math.log2), Math.log2(Math.max(1, d.speed)));
  const heatPicture = list => {
    const points = list.filter(s => s.placed && (view === 'status' || s.speed !== null));
    if (!points.length) return null;
    const cell = HEAT_CELL_KM / (111.32 * Math.cos(10.9 * Math.PI / 180)), cellY = cell * Math.PI / 180, reach = Math.ceil(HEAT_REACH_KM / HEAT_CELL_KM);
    const xs = points.map(s => s.lon), ys = points.map(s => mercator(s.lat));
    const west = Math.min(...xs) - reach * cell, north = Math.max(...ys) + reach * cellY;
    const w = Math.ceil((Math.max(...xs) - west) / cell) + reach, h = Math.ceil((north - Math.min(...ys)) / cellY) + reach;
    const sum = new Float32Array(w * h), weight = new Float32Array(w * h), nearest = new Float32Array(w * h).fill(99);
    points.forEach((s, n) => {
      // Lean on the district's result, so one unusual school does not make a loud spot and the colors agree with the labels.
      const own = view === 'status' ? s.rank < 3 ? 100 : 0 : Math.log2(Math.max(1, s.speed));
      const shared = view === 'status' ? s.home.help : s.home.speed === null ? own : Math.log2(Math.max(1, s.home.speed));
      const value = own * (1 - DISTRICT_SHARE) + shared * DISTRICT_SHARE;
      const px = (xs[n] - west) / cell - .5, py = (north - ys[n]) / cellY - .5;
      for (let y = Math.max(0, Math.ceil(py - reach)); y <= Math.min(h - 1, py + reach); y++) for (let x = Math.max(0, Math.ceil(px - reach)); x <= Math.min(w - 1, px + reach); x++) {
        const km = Math.hypot(x - px, y - py) * HEAT_CELL_KM, i = y * w + x;
        if (km > HEAT_REACH_KM) continue;
        const g = Math.exp(-km * km / (2 * HEAT_SPREAD_KM * HEAT_SPREAD_KM));
        sum[i] += g * value; weight[i] += g; nearest[i] = Math.min(nearest[i], km);
      }
    });
    const canvas = document.createElement('canvas');
    canvas.width = w; canvas.height = h;
    const pen = canvas.getContext('2d'), image = pen.createImageData(w, h);
    for (let i = 0; i < weight.length; i++) {
      if (nearest[i] >= FADE_KM) continue;
      const typical = sum[i] / weight[i], fade = Math.min(1, (FADE_KM - nearest[i]) / (FADE_KM - SOLID_KM));
      const c = heatColor(view === 'status' ? scalePosition(HELP_AT, typical) : scalePosition(SPEED_AT.map(Math.log2), typical));
      image.data.set([c[0], c[1], c[2], 255 * fade * fade * (3 - 2 * fade)], i * 4);
    }
    pen.putImageData(image, 0, 0);
    return { url: canvas.toDataURL(), bounds: [[latitude(north - h * cellY), west], [latitude(north), west + w * cell]] };
  };

  // ---- Map ----
  let map = null, heat = null, shapes = null, labels = null, dots = null, hover = null;
  const showSchools = () => !!district.value || map.getZoom() >= SCHOOL_ZOOM;
  const heatStrength = () => showSchools() ? .5 : .85;
  // The districts stay invisible under the heat, except the chosen one, but can still be pointed at and clicked.
  const shapeStyle = d => ({ fillOpacity: 0, color: '#333333', weight: 2, opacity: district.value && matches(d) ? .9 : 0 });
  const drawHeat = () => {
    heat?.remove(); heat = null;
    const picture = heatPicture(schools.filter(s => matches({ area: s.area, name: s.district })));
    if (picture) heat = L.imageOverlay(picture.url, picture.bounds, { pane: 'heat', interactive: false, opacity: heatStrength() }).addTo(map);
  };
  // Outline a district and mark where it falls on the color bar.
  const point = d => {
    hover?.setLatLngs(d?.outline || []);
    const mark = document.querySelector('.internet-map-scale em'), at = d && districtPosition(d);
    if (!mark) return;
    mark.hidden = at === null;
    if (at !== null) { mark.style.left = at / (HEAT.length - 1) * 100 + '%'; mark.textContent = districtValue(d); }
  };
  const districtDetails = d => `<strong>${esc(d.name)}</strong> · Area ${esc(d.area)}<br>` + (view === 'status'
    ? `<b>${d.needHelp} of ${d.schools.length} schools need better internet</b>`
    : d.speed === null ? 'Too few speed tests to show' : `<b>${d.speed.toFixed(1)} Mbps typical speed</b><br>${bands[level(bands, d.speed)][1]} · ${d.tested} of ${d.schools.length} schools tested`);
  const schoolDetails = s => `<strong>${esc(s.name)}</strong><br>${esc(s.code)} · Area ${esc(s.area)} · ${esc(s.district)}`
    + `<br><b>${s.speed === null ? 'Speed not tested' : number(s.speed) + ' Mbps download'}</b><br>${STATUS_TEXT[statusOf(s)]}`;

  const drawLabels = () => {
    labels.clearLayers();
    if (district.value) return;
    const taken = [], free = box => !taken.some(t => box[0] < t[2] && box[2] > t[0] && box[1] < t[3] && box[3] > t[1]);
    const place = (d, html, width, height) => {
      const p = map.latLngToContainerPoint(d.center), box = [p.x - width / 2, p.y - height / 2, p.x + width / 2, p.y + height / 2];
      if (!free(box)) return false;
      taken.push(box);
      L.marker(d.center, { interactive: false, keyboard: false, icon: L.divIcon({ className: 'internet-map-label', iconSize: [width, height], html }) }).addTo(labels);
      return true;
    };
    // The districts that most need attention get their label first when space is short.
    const need = d => view === 'status' ? -d.help : d.speed;
    const list = districts.filter(d => d.outline?.length && matches(d) && districtValue(d)).sort((a, b) => need(a) - need(b));
    // With the whole division in view, names alone keep the heat visible; the list beside the map has the numbers.
    const short = list.length > 20 && map.getZoom() < 10.5;
    list.forEach(d => {
      const width = Math.max(short ? 0 : 62, d.name.length * 6 + 12), box = d.shape.getBounds();
      const room = map.latLngToContainerPoint(box.getNorthEast()).x - map.latLngToContainerPoint(box.getSouthWest()).x;
      // A label much wider than its district would look like it belongs to the neighbor.
      if (width <= room * 1.5) place(d, esc(d.name) + (short ? '' : `<b>${districtValue(d)}</b>`), width, short ? 20 : 34);
    });
  };
  const dotOf = new Map(), TAP = 22;
  const drawSchools = () => {
    dots.clearLayers(); dotOf.clear();
    if (!showSchools()) return;
    const radius = Math.max(4, Math.min(9, map.getZoom() - 5));
    // Slow and unconnected schools are drawn last so faster neighbors do not cover them.
    const order = s => view === 'status' ? 3 - s.rank : s.speed === null ? s.rank < 2 ? 900 : -1 : 800 - Math.min(700, s.speed);
    schools.filter(s => s.lat !== null && matches({ area: s.area, name: s.district })).sort((a, b) => order(a) - order(b)).forEach(s => {
      const color = schoolColor(s);
      dotOf.set(s, L.circleMarker([s.lat, s.lon], { pane: 'schools', radius, color: color === UNTESTED ? '#666666' : '#ffffff', weight: 1.5, fillColor: color, fillOpacity: 1 })
        .bindTooltip(schoolDetails(s), { direction: 'top', opacity: 1 })
        .bindPopup(`${schoolDetails(s)}${s.providers.length ? '<br>' + s.providers.map(esc).join('<br>') : ''}<br><a href="index.php?page=school-profile&amp;id=${s.id}">Open school profile</a>`)
        .on('popupopen', event => event.target.closeTooltip())
        .on('tooltipopen', event => { if (event.target.isPopupOpen()) event.target.closeTooltip(); })
        .addTo(dots));
    });
  };
  // Dots are small for a finger, so a tap close to one counts as a tap on it.
  const nearestDot = point => [...dotOf.values()].map(dot => [map.latLngToContainerPoint(dot.getLatLng()).distanceTo(point), dot]).sort((a, b) => a[0] - b[0]).find(([distance]) => distance <= TAP)?.[1];
  const restyle = () => { heat?.setOpacity(heatStrength()); districts.forEach(d => d.shape?.setStyle(shapeStyle(d))); };
  const fit = () => {
    const shown = districts.filter(d => d.shape && matches(d));
    if (shown.length) map.fitBounds(shown.reduce((all, d) => all.extend(d.shape.getBounds()), L.latLngBounds([])), { padding: [12, 12], maxZoom: 13.5, animate: false });
  };
  if (window.L) {
    outlineDistricts();
    map = L.map('internet-map-canvas', { minZoom: 8, zoomSnap: .1, wheelPxPerZoomLevel: 90 }).setView([10.9, 124.75], 9);
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, className: 'internet-map-tiles', attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors' }).addTo(map);
    map.createPane('heat').style.zIndex = 350;
    map.createPane('schools').style.zIndex = 450;
    shapes = L.layerGroup().addTo(map); labels = L.layerGroup().addTo(map); dots = L.layerGroup().addTo(map);
    // A separate outline, because reordering the shapes under the pointer makes the browser drop the click.
    map.createPane('hover').style.zIndex = 440;
    hover = L.polygon([], { pane: 'hover', interactive: false, fill: false, color: '#333333', weight: 3, smoothFactor: .5 }).addTo(map);
    districts.filter(d => d.outline?.length).forEach(d => {
      d.shape = L.polygon(d.outline, { smoothFactor: .5 }).addTo(shapes)
        .bindTooltip(() => districtDetails(d), { sticky: true, direction: 'top', opacity: 1 })
        .on('mouseover', () => point(d))
        .on('mouseout', () => point(null))
        .on('tooltipopen', () => { if (district.value && matches(d)) d.shape.closeTooltip(); })
        .on('click', event => {
          const dot = nearestDot(event.containerPoint);
          if (dot) return dot.openPopup();
          if (district.value === d.name && area.value === d.area) return;
          d.shape.closeTooltip(); point(null); choose(d.area, d.name);
        });
    });
    map.on('zoomend', () => { restyle(); drawLabels(); drawSchools(); legend(); });
  } else {
    $('internet-map-canvas').innerHTML = '<div class="empty">The map could not load. Check your connection and refresh the page. The table below still works.</div>';
  }

  // ---- Totals, legend and table ----
  const chip = (value, text) => `<span class="summary-chip"><strong>${value}</strong> ${text}</span>`;
  const key = (color, text, kind = '') => `<li><i class="${kind}" style="background:${color}"></i>${text}</li>`;
  const scale = (worst, best, marks) => `<div class="internet-map-scale"><span>${worst}</span><div><i style="background:linear-gradient(90deg,${HEAT.join(',')})"></i><em hidden></em><small>${marks.map(m => `<b>${m}</b>`).join('')}</small></div><span>${best}</span></div>`;
  const legend = () => {
    const close = !!map && showSchools();
    $('internet-legend').innerHTML = close ? '<strong>Each dot is a school</strong>' : view === 'speed'
      ? '<strong>Download speed</strong>' + scale('Slow', 'Fast', SPEED_AT.map((v, i) => v + (i === 4 ? '+ Mbps' : '')))
      : '<strong>Schools that need better internet</strong>' + scale('Most', 'Few', HELP_AT.map(v => v + '%'));
    if (close) $('internet-legend').innerHTML += '<ul>' + (view === 'speed'
        ? bands.map(([, text], i) => key(SPEED[i], text, 'dot')).join('') + key(UNTESTED, 'Speed not tested', 'dot hollow') + key(NONE, 'No internet recorded', 'dot')
        : ['good', 'weak', 'none'].map(kind => key(STATUS[kind], STATUS_TEXT[kind], 'dot')).join('')) + '</ul>';
    $('internet-hint').textContent = close ? 'Click a dot to see the school.' : 'Click a place to see its schools.';
  };
  const rank = () => {
    const chosen = district.value && districts.find(matches), swatch = color => `<i style="background:${color}"${color === UNTESTED ? ' class="hollow"' : ''}></i>`;
    if (chosen) {
      const value = s => view === 'status' ? { good: 'Connected', weak: 'Underserved', none: 'No internet' }[statusOf(s)] : s.speed !== null ? number(Math.round(s.speed * 10) / 10) + ' Mbps' : s.rank < 2 ? 'No internet' : 'Not tested';
      const order = s => view === 'status' ? s.rank : s.speed ?? (s.rank < 2 ? -1 : Infinity);
      $('internet-rank-title').textContent = `Schools in ${chosen.name}`;
      $('internet-rank').innerHTML = [...chosen.schools].sort((a, b) => order(a) - order(b) || a.name.localeCompare(b.name)).map(s => {
        const inside = `${swatch(schoolColor(s))}<span>${esc(s.name)}${s.lat === null ? '<small>No usable GPS</small>' : ''}</span><b>${value(s)}</b>`;
        return `<li>${s.lat === null || !map ? `<a href="index.php?page=school-profile&amp;id=${s.id}">${inside}</a>` : `<button type="button" data-school="${s.id}">${inside}</button>`}</li>`;
      }).join('');
    } else {
      $('internet-rank-title').textContent = view === 'speed' ? 'Slowest districts' : 'Districts that need the most help';
      $('internet-rank').innerHTML = districts.map((d, i) => [d, i]).filter(([d]) => matches(d) && districtPosition(d) !== null)
        .sort(([a], [b]) => view === 'status' ? b.help - a.help : a.speed - b.speed).slice(0, 10)
        .map(([d, i]) => `<li><button type="button" data-district="${i}">${swatch(`rgb(${heatColor(districtPosition(d)).map(Math.round)})`)}<span>${esc(d.name)}<small>Area ${esc(d.area)}</small></span><b>${districtValue(d)}</b></button></li>`).join('');
    }
    $('internet-rank').scrollTop = 0;
  };
  const update = move => {
    const list = schools.filter(s => matches({ area: s.area, name: s.district })), tested = list.filter(s => s.speed !== null), typical = middle(tested.map(s => s.speed));
    const count = kind => list.filter(s => statusOf(s) === kind).length;
    $('internet-summary').innerHTML = view === 'speed'
      ? chip(typical === null ? 'Not recorded' : typical.toFixed(1) + ' Mbps', 'typical download speed') + chip(number(tested.filter(s => s.speed < 10).length), 'schools under 10 Mbps') + chip(`${number(tested.length)} of ${number(list.length)}`, 'schools tested')
      : chip(number(count('good')), 'connected') + chip(number(count('weak')), 'underserved') + chip(number(count('none')), 'no internet recorded');
    $('internet-note').textContent = (view === 'speed'
      ? 'Colors blend the measured speeds of nearby schools with their district\'s typical speed. They are an estimate, not signal coverage. The number on a district is the middle result of its tested schools.'
      : 'A school needs better internet if it is underserved or has no active connection recorded.')
      + ' District areas are approximate, not official boundaries.';
    reset.hidden = !area.value && !district.value;
    rows.forEach(row => { row.hidden = (area.value && row.dataset.area !== area.value) || (district.value && row.dataset.district !== district.value); });
    if (map) { drawHeat(); if (move) fit(); restyle(); drawLabels(); drawSchools(); }
    legend(); rank();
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
  const listed = event => { const button = event.target.closest('[data-district]'); return button ? districts[button.dataset.district] : null; };
  ['mouseover', 'focusin'].forEach(type => $('internet-rank').addEventListener(type, event => { const d = listed(event); if (d) point(d); }));
  ['mouseout', 'focusout'].forEach(type => $('internet-rank').addEventListener(type, () => point(null)));
  $('internet-rank').addEventListener('click', event => {
    const d = listed(event), id = event.target.closest('[data-school]')?.dataset.school;
    if (d) { point(null); choose(d.area, d.name); reset.focus({ preventScroll: true }); }
    if (id) { const dot = [...dotOf].find(([s]) => String(s.id) === id)?.[1]; if (dot) { map.panTo(dot.getLatLng()); dot.openPopup(); } }
    // On phones the list is below the map, so bring the map back into view.
    const frame = $('internet-legend');
    if ((d || id) && frame.getBoundingClientRect().top < 0) frame.scrollIntoView({ behavior: 'smooth', block: 'start' });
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
