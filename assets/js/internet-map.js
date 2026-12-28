(() => {
  const root = document.getElementById('internet-map');
  if (!root) return;
  const { schools, bands } = JSON.parse(document.getElementById('internet-map-data').textContent);
  const $ = id => document.getElementById(id);
  const area = $('internet-area'), district = $('internet-district'), heatBox = $('internet-heat');
  const rows = [...document.querySelectorAll('.internet-district-table tbody tr')];
  const esc = text => String(text).replace(/[&<>"']/g, c => `&#${c.charCodeAt(0)};`);
  const number = value => value.toLocaleString('en-US');

  // Slow is red, fast is blue and the usual range is gray, so both ends stay readable for color-blind users.
  const SPEED = ['#b4232a', '#f0918c', '#b3b8b5', '#84b9f3', '#1b64be'];
  const UNTESTED = '#ffffff', NONE = '#191919';
  const STATUS = { good: '#1b64be', weak: '#f2a600', none: NONE };
  const band = speed => bands.reduce((found, [from], i) => speed >= from ? i : found, 0);
  const statusOf = s => s.rank === 3 ? 'good' : s.rank === 2 ? 'weak' : 'none';
  const STATUS_TEXT = { good: 'Connected', weak: 'Underserved (slow, weak or poorly rated)', none: 'No internet recorded' };
  let view = 'speed';

  const colorOf = s => view === 'status' ? STATUS[statusOf(s)] : s.speed !== null ? SPEED[band(s.speed)] : s.rank < 2 ? NONE : UNTESTED;
  const chosen = () => schools.filter(s => (!area.value || s.area === area.value) && (!district.value || s.district === district.value));

  // ---- Shading: each spot takes the typical result of the schools near it, not the number of schools. ----
  const rgb = hex => [1, 3, 5].map(i => parseInt(hex.slice(i, i + 2), 16));
  // Stops sit at the middle of each band, on a log scale, because 5 to 10 Mbps matters more than 105 to 110.
  const SPEED_STOPS = [[Math.log2(2.5), SPEED[0]], [Math.log2(9), SPEED[1]], [Math.log2(27), SPEED[2]], [Math.log2(70), SPEED[3]], [Math.log2(140), SPEED[4]]].map(([at, c]) => [at, rgb(c)]);
  // Share of nearby schools that are underserved or have no internet recorded: one color, light to dark.
  const STATUS_STOPS = [[0, rgb('#fdeee0')], [.35, rgb('#f6b26b')], [1, rgb('#a33a05')]];
  const mix = (stops, value) => {
    if (value <= stops[0][0]) return stops[0][1];
    for (let i = 1; i < stops.length; i++) if (value <= stops[i][0]) {
      const [a, from] = stops[i - 1], [b, to] = stops[i], part = (value - a) / (b - a);
      return from.map((c, n) => c + (to[n] - c) * part);
    }
    return stops[stops.length - 1][1];
  };
  const REACH_KM = 6, SPREAD_KM = 2.2, CELL_KM = .35;
  const mercator = lat => Math.log(Math.tan(Math.PI / 4 + lat * Math.PI / 360));
  const latitude = y => (Math.atan(Math.exp(y)) - Math.PI / 4) * 360 / Math.PI;
  const heatPicture = list => {
    const points = list.filter(s => s.lat !== null && (view === 'status' || s.speed !== null));
    if (!points.length) return null;
    const midLat = 10.9, kmLon = 111.32 * Math.cos(midLat * Math.PI / 180), pad = REACH_KM / kmLon;
    const lons = points.map(s => s.lon), ys = points.map(s => mercator(s.lat)), padY = pad * Math.PI / 180;
    const west = Math.min(...lons) - pad, east = Math.max(...lons) + pad, south = Math.min(...ys) - padY, north = Math.max(...ys) + padY;
    const cell = CELL_KM / kmLon, cellY = cell * Math.PI / 180;
    const w = Math.ceil((east - west) / cell), h = Math.ceil((north - south) / cellY), reach = Math.ceil(REACH_KM / CELL_KM);
    const sum = new Float32Array(w * h), weight = new Float32Array(w * h), near = new Float32Array(w * h);
    points.forEach((s, n) => {
      const value = view === 'status' ? (s.rank < 3 ? 1 : 0) : Math.log2(Math.max(.5, s.speed));
      const px = (s.lon - west) / cell - .5, py = (north - ys[n]) / cellY - .5;
      for (let y = Math.max(0, Math.ceil(py - reach)); y <= Math.min(h - 1, py + reach); y++)
        for (let x = Math.max(0, Math.ceil(px - reach)); x <= Math.min(w - 1, px + reach); x++) {
          const km = Math.hypot(x - px, y - py) * CELL_KM;
          if (km > REACH_KM) continue;
          const g = Math.exp(-km * km / (2 * SPREAD_KM * SPREAD_KM)), i = y * w + x;
          sum[i] += g * value; weight[i] += g; near[i] = Math.max(near[i], g);
        }
    });
    const canvas = document.createElement('canvas');
    canvas.width = w; canvas.height = h;
    const pen = canvas.getContext('2d'), image = pen.createImageData(w, h);
    for (let i = 0; i < weight.length; i++) {
      if (near[i] < .1) continue;
      const c = mix(view === 'status' ? STATUS_STOPS : SPEED_STOPS, sum[i] / weight[i]);
      image.data.set([c[0], c[1], c[2], 190 * Math.min(1, (near[i] - .1) / .35)], i * 4);
    }
    pen.putImageData(image, 0, 0);
    return { url: canvas.toDataURL(), bounds: [[latitude(north - h * cellY), west], [latitude(north), west + w * cell]] };
  };

  // ---- Map ----
  let map = null, heat = null, dots = null;
  if (window.L) {
    map = L.map('internet-map-canvas', { preferCanvas: true, minZoom: 8, zoomSnap: .25, wheelPxPerZoomLevel: 90 }).setView([10.9, 124.75], 9);
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, className: 'internet-map-tiles', attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors' }).addTo(map);
    dots = L.layerGroup().addTo(map);
    map.on('zoomend', () => dots.eachLayer(dot => dot.setStyle({ radius: radius(), weight: ring() })));
  } else {
    $('internet-map-canvas').innerHTML = '<div class="empty">The map could not load. Check your connection and refresh the page. The table below still works.</div>';
  }
  // Small dots when zoomed out, so the shading stays visible between them.
  const radius = () => Math.max(2, Math.min(9, (map.getZoom() - 7.5) * (heat ? 1.25 : 1.6)));
  const ring = () => map.getZoom() < 10.5 ? .6 : 1.5;
  const details = s => `<strong>${esc(s.name)}</strong><br>${esc(s.code)} · Area ${esc(s.area)} · ${esc(s.district)}`
    + `<br><b>${s.speed === null ? 'Speed not tested' : number(s.speed) + ' Mbps download'}</b><br>${STATUS_TEXT[statusOf(s)]}`;
  const drawMap = (list, move) => {
    if (!map) return;
    if (heat) { heat.remove(); heat = null; }
    const picture = heatBox.checked && heatPicture(list);
    if (picture) heat = L.imageOverlay(picture.url, picture.bounds, { className: 'internet-map-heat', interactive: false }).addTo(map);
    dots.clearLayers();
    const placed = list.filter(s => s.lat !== null);
    // Slow and unconnected schools are drawn last so faster neighbors do not cover them.
    const order = s => view === 'status' ? s.rank === 3 ? 0 : s.rank === 2 ? 1 : 2 : s.speed === null ? s.rank < 2 ? 900 : -1 : 800 - Math.min(700, s.speed);
    placed.sort((a, b) => order(a) - order(b)).forEach(s => {
      const hollow = colorOf(s) === UNTESTED;
      L.circleMarker([s.lat, s.lon], { radius: radius(), color: hollow ? '#666666' : '#ffffff', weight: ring(), fillColor: colorOf(s), fillOpacity: 1 })
        .bindTooltip(details(s), { direction: 'top', opacity: 1 })
        .bindPopup(`${details(s)}${s.providers.length ? '<br>' + s.providers.map(esc).join('<br>') : ''}<br><a href="index.php?page=school-profile&amp;id=${s.id}">Open school profile</a>`)
        .addTo(dots);
    });
    if (move && placed.length) {
      // Leave out the outermost 1% of points so one wrong GPS does not shrink the whole view.
      const range = values => { const v = values.sort((a, b) => a - b), cut = Math.floor(v.length * .01); return [v[cut], v[v.length - 1 - cut]]; };
      const [south, north] = range(placed.map(s => s.lat)), [west, east] = range(placed.map(s => s.lon));
      map.fitBounds([[south, west], [north, east]], { padding: [18, 18], maxZoom: 14 });
    }
  };

  // ---- Totals, legend and table ----
  const chip = (value, text) => `<span class="summary-chip"><strong>${value}</strong> ${text}</span>`;
  const key = (color, text, count, hollow) => `<li><i style="background:${color}"${hollow ? ' class="hollow"' : ''}></i>${text} <b>${number(count)}</b></li>`;
  const update = move => {
    const list = chosen(), tested = list.filter(s => s.speed !== null).sort((a, b) => a.speed - b.speed), n = tested.length;
    const median = n ? (tested[(n - 1) >> 1].speed + tested[n >> 1].speed) / 2 : null;
    const count = kind => list.filter(s => statusOf(s) === kind).length;
    $('internet-summary').innerHTML = view === 'speed'
      ? chip(number(list.length), 'schools') + chip(number(n), 'speed tested') + chip(median === null ? 'Not recorded' : median.toFixed(1) + ' Mbps', 'typical download speed') + chip(number(tested.filter(s => s.speed < 5).length), 'under 5 Mbps')
      : chip(number(list.length), 'schools') + chip(number(count('good')), 'connected') + chip(number(count('weak')), 'underserved') + chip(number(count('none')), 'no internet recorded');
    $('internet-legend').innerHTML = '<ul>' + (view === 'speed'
      ? bands.map(([, text], i) => key(SPEED[i], text, tested.filter(s => band(s.speed) === i).length)).join('')
        + key(UNTESTED, 'Has internet, speed not tested', list.filter(s => s.speed === null && s.rank >= 2).length, true)
        + key(NONE, 'No internet recorded', list.filter(s => s.speed === null && s.rank < 2).length)
      : ['good', 'weak', 'none'].map(kind => key(STATUS[kind], STATUS_TEXT[kind], count(kind))).join(''))
      + '</ul>' + (view === 'status' && heatBox.checked ? '<div class="internet-map-scale"><span>All nearby schools connected</span><i></i><span>None well connected</span></div>' : '');
    $('internet-note').textContent = (heatBox.checked ? view === 'speed'
      ? 'Shading shows the typical measured speed of schools within about 6 km. It is an estimate, not signal coverage.'
      : 'Shading shows how many schools within about 6 km are underserved or have no internet recorded.' : 'Each dot is one school.')
      + ' "No internet recorded" means the system has no active connection for the school.';
    rows.forEach(row => { row.hidden = (area.value && row.dataset.area !== area.value) || (district.value && row.dataset.district !== district.value); });
    drawMap(list, move);
  };

  root.querySelectorAll('[data-view]').forEach(button => button.addEventListener('click', () => {
    view = button.dataset.view;
    root.querySelectorAll('[data-view]').forEach(b => b.setAttribute('aria-pressed', String(b === button)));
    update(false);
  }));
  area.addEventListener('change', () => {
    [...district.options].forEach(option => { option.hidden = option.disabled = !!(area.value && option.value && option.dataset.area !== area.value); });
    if (district.selectedOptions[0]?.disabled) district.value = '';
    update(true);
  });
  district.addEventListener('change', () => update(true));
  heatBox.addEventListener('change', () => update(false));
  document.querySelector('.internet-district-table').addEventListener('click', event => {
    const button = event.target.closest('.internet-district-link');
    if (!button) return;
    const row = button.closest('tr');
    area.value = row.dataset.area; area.dispatchEvent(new Event('change'));
    district.value = row.dataset.district; update(true);
    root.scrollIntoView({ behavior: 'smooth', block: 'start' });
  });
  update(true);
})();
