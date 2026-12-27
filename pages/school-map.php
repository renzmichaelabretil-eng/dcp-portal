<?php $schoolMapReady = is_file(schoolMapFile()); ?>
<section class="panel school-map-panel">
  <div class="panel-head">
    <div><h2>Barangays, districts and schools</h2><p class="subtitle">Search or click a school or barangay to see its details. Map data is a snapshot from December 27, 2026, so later changes in the portal do not appear here.</p></div>
    <?php if ($schoolMapReady): ?><a class="btn secondary" href="index.php?action=school_map" target="_blank" rel="noopener">Open full screen</a><?php endif; ?>
  </div>
  <?php if ($schoolMapReady): ?>
    <iframe class="school-map-frame" src="index.php?action=school_map" title="Leyte barangay and school map" sandbox="allow-scripts allow-downloads allow-popups allow-popups-to-escape-sandbox"></iframe>
    <p class="subtitle">176 barangays have an estimated district that the PSDS has not confirmed yet. The map says so when you click one.</p>
  <?php else: ?>
    <div class="empty">The map file has not been uploaded yet. Upload it to the server as <code>data/maps/leyte-school-map.html</code>.</div>
  <?php endif; ?>
</section>
