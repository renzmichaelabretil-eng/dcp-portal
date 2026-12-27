<?php if (!is_file(schoolMapFile())): ?>
<section class="panel"><div class="empty">The map file has not been uploaded yet. Upload it to the server as <code>data/maps/leyte-school-map.html</code>.</div></section>
<?php else: ?>
<div class="school-map">
  <iframe id="school-map-frame" src="index.php?action=school_map&amp;embed=1" title="Leyte barangay and school map" sandbox="allow-scripts allow-downloads allow-popups allow-popups-to-escape-sandbox"></iframe>
  <p class="school-map-note"><span><?= schoolMapIsLive((string)file_get_contents(schoolMapFile())) ? 'School names, levels, districts and GPS come from this system each time the map opens. Borders, roads and school grounds are from December 27, 2026.' : 'This map file is not connected to the system. It shows saved school data only.' ?> 176 barangays have an estimated district that the PSDS has not confirmed yet.</span><a href="index.php?action=school_map" target="_blank" rel="noopener">Open full screen</a><small>Borders: NAMRIA/PSA via OCHA HDX 2018 (CC BY-IGO), adapted. School list: SDO Leyte. Locations and roads: © OpenStreetMap contributors (ODbL). Not a legal boundary.</small></p>
</div>
<script>
(() => {
  const frame = document.getElementById('school-map-frame'), note = document.querySelector('.school-map-note');
  let stacked = 0;
  // Wide: fill the window so the page itself does not scroll. Narrow: grow to the map's own height so only the page scrolls.
  const fit = () => {
    const top = frame.getBoundingClientRect().top + window.scrollY;
    const below = parseFloat(getComputedStyle(frame.closest('main') || document.body).paddingBottom) || 0;
    // +2 covers the frame's own border.
    frame.style.height = (stacked ? stacked + 2 : Math.max(460, Math.floor(window.innerHeight - top - note.offsetHeight - below - 4))) + 'px';
  };
  window.addEventListener('message', event => {
    if (event.source !== frame.contentWindow || typeof event.data?.schoolMapHeight !== 'number') return;
    stacked = Math.min(6000, Math.max(0, Math.ceil(event.data.schoolMapHeight)));
    fit();
  });
  window.addEventListener('resize', fit);
  fit();
})();
</script>
<?php endif; ?>
