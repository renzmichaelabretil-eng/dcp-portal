<?php
$schoolDbId=filter_input(INPUT_GET,'id',FILTER_VALIDATE_INT);
$schoolStmt=$pdo->prepare('SELECT * FROM schools WHERE id=?');$schoolStmt->execute([$schoolDbId]);$editSchool=$schoolStmt->fetch();
$detailsStmt=$pdo->prepare('SELECT * FROM school_details WHERE school_id=?');$detailsStmt->execute([$schoolDbId]);$editDetails=$detailsStmt->fetch()?:[];
$profileLatitude=$editSchool['latitude']??($editDetails['latitude']??null);
$profileLongitude=$editSchool['longitude']??($editDetails['longitude']??null);
if((float)$profileLatitude===0.0&&(float)$profileLongitude===0.0){$profileLatitude=null;$profileLongitude=null;}
$areaOptions=$pdo->query('SELECT DISTINCT area FROM schools WHERE TRIM(area)<>"" ORDER BY (area+0),area')->fetchAll(PDO::FETCH_COLUMN);
$districtOptions=$pdo->query('SELECT DISTINCT district FROM schools WHERE TRIM(district)<>"" ORDER BY district')->fetchAll(PDO::FETCH_COLUMN);
$secondaryOfferings=['JHS with SHS','Purely JHS','Purely SHS','ES and JHS','All Offering'];
$schoolReturnUrl=requestReturnUrl($editSchool?'index.php?page=school-profile&id='.(int)$editSchool['id'].'&section=profile':'index.php?page=schools');
?>
<?php if(!$editSchool): ?>
<section class="panel"><div class="empty">School record not found. <a href="index.php?page=schools">Return to School Registry</a></div></section>
<?php else: ?>
<section class="panel">
  <div class="panel-head"><div><h2>Edit school profile</h2><p class="subtitle">School ID <?= e($editSchool['school_id']) ?> remains unchanged so all linked ICT records are preserved.</p></div><a class="btn secondary" href="<?= e($schoolReturnUrl) ?>"><span class="material-symbols-outlined" aria-hidden="true">arrow_back</span> School Profile</a></div>
  <form method="post" id="school-details-form">
    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="save_school"><input type="hidden" name="return_url" value="<?= e($schoolReturnUrl) ?>"><input type="hidden" name="id" value="<?= $editSchool['id'] ?>">
    <div class="form-grid">
      <div><label>School ID</label><input value="<?= e($editSchool['school_id']) ?>" readonly><small class="field-hint">The School ID cannot be changed here.</small></div>
      <div><label>School level *</label><select required name="school_level" id="edit-school-level"><option value="Elementary" <?= $editSchool['school_level']==='Elementary'?'selected':'' ?>>Elementary</option><option value="Secondary" <?= $editSchool['school_level']==='Secondary'?'selected':'' ?>>Secondary / High School</option></select></div>
      <div class="wide"><label>School name *</label><input required name="school_name" value="<?= e($editSchool['school_name']) ?>" placeholder="Official school name"></div>
      <div><label>Area</label><input name="area" list="school-area-options" value="<?= e($editSchool['area']) ?>" placeholder="Area"><datalist id="school-area-options"><?php foreach($areaOptions as $area): ?><option value="<?= e($area) ?>"><?php endforeach; ?></datalist></div>
      <div><label>District *</label><input required name="district" list="school-district-options" value="<?= e($editSchool['district']) ?>" placeholder="District"><datalist id="school-district-options"><?php foreach($districtOptions as $district): ?><option value="<?= e($district) ?>"><?php endforeach; ?></datalist></div>
      <div><label>Curricular offering *</label><select name="curricular_offering" id="edit-school-offering"><option value="Elementary" <?= $editSchool['curricular_offering']==='Elementary'?'selected':'' ?>>Elementary</option><?php foreach($secondaryOfferings as $offering): ?><option value="<?= e($offering) ?>" <?= $editSchool['curricular_offering']===$offering?'selected':'' ?>><?= e($offering) ?></option><?php endforeach; ?></select><small class="field-hint">Used for JHS and SHS filtering.</small></div>
      <div class="wide form-section-heading"><h3>School ICT profile information</h3><p class="subtitle">These fields appear in the School ICT Profile card and may also be populated by an uploaded inventory workbook.</p></div>
      <div class="wide"><label>Complete address</label><input id="school-complete-address" name="complete_address" value="<?= e($editDetails['complete_address']??'') ?>" placeholder="Automatically generated from the address fields below" readonly><small class="field-hint">Automatically built from Street/Sitio, Barangay, Municipality/City, and Province.</small></div>
      <div><label>Province</label><input id="school-province" name="province" value="<?= e($editDetails['province']??'Leyte') ?>"></div>
      <div><label>Municipality / City</label><input id="school-municipality" name="municipality" value="<?= e($editDetails['municipality']??'') ?>"></div>
      <div><label>Barangay</label><input id="school-barangay" name="barangay" value="<?= e($editDetails['barangay']??'') ?>"></div>
      <div><label>Street / Sitio</label><input id="school-street" name="street" value="<?= e($editDetails['street']??'') ?>"></div>
      <div><label>Legislative district</label><input name="legislative_district" value="<?= e($editDetails['legislative_district']??'') ?>"></div>
      <div><label>PSGC</label><input name="psgc" value="<?= e($editDetails['psgc']??'') ?>"></div>
      <div><label>School head</label><input name="school_head" value="<?= e(properCaseName($editDetails['school_head']??'')) ?>"></div>
      <div><label>Inventory clerk</label><input name="inventory_clerk" value="<?= e(properCaseName($editDetails['inventory_clerk']??'')) ?>"></div>
      <div><label>Network administrator</label><input name="network_administrator" value="<?= e(properCaseName($editDetails['network_administrator']??'')) ?>"></div>
      <div class="wide school-coordinate-editor"><div class="coordinate-heading"><div><label>School coordinates</label><small class="field-hint">Pin the school on the map or enter both coordinates manually.</small></div><button class="btn secondary" type="button" id="open-school-map"><span class="material-symbols-outlined" aria-hidden="true">location_on</span> Pin on Map</button></div><div class="coordinate-inputs"><div><label for="school-latitude">Latitude</label><input id="school-latitude" name="latitude" type="number" min="-90" max="90" step="0.000001" value="<?= e((string)($profileLatitude??'')) ?>" placeholder="e.g. 11.243500"></div><div><label for="school-longitude">Longitude</label><input id="school-longitude" name="longitude" type="number" min="-180" max="180" step="0.000001" value="<?= e((string)($profileLongitude??'')) ?>" placeholder="e.g. 124.998200"></div></div></div>
    </div>
    <div class="actions" style="margin-top:18px"><button class="btn" type="submit">Save School Profile</button><a class="btn secondary" href="<?= e($schoolReturnUrl) ?>">Cancel</a></div>
  </form>
</section>
<dialog class="school-map-dialog" id="school-map-dialog">
  <div class="school-map-dialog-head"><div><h2>Pin school location</h2><p class="subtitle">Click the map or drag the marker to the exact school location.</p></div><button class="map-dialog-close" type="button" id="close-school-map" aria-label="Close map">×</button></div>
  <div class="school-map-toolbar"><button class="btn secondary small" type="button" id="use-current-location"><span class="material-symbols-outlined" aria-hidden="true">my_location</span> Use My Current Location</button><button class="btn secondary small" type="button" id="clear-school-location">Clear Pin</button><span class="map-coordinate-readout" id="map-coordinate-readout">No location pinned</span></div>
  <div id="school-location-map" aria-label="Interactive map for pinning the school location"></div>
  <div class="map-dialog-foot"><p class="subtitle" id="map-help-text">Map data © OpenStreetMap contributors.</p><button class="btn" type="button" id="use-pinned-location">Use This Location</button></div>
</dialog>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
<script>
(()=>{
  const addressInput=document.getElementById('school-complete-address'),streetInput=document.getElementById('school-street'),barangayInput=document.getElementById('school-barangay'),municipalityInput=document.getElementById('school-municipality'),provinceInput=document.getElementById('school-province');
  const cleanAddressPart=value=>String(value||'').trim().replace(/^,+|,+$/g,'').replace(/\s+/g,' ');
  const syncAddress=()=>{
    const street=cleanAddressPart(streetInput?.value),rawBarangay=cleanAddressPart(barangayInput?.value),municipality=cleanAddressPart(municipalityInput?.value),province=cleanAddressPart(provinceInput?.value);
    const barangay=rawBarangay&&!/^(brgy\.?|barangay)\s+/i.test(rawBarangay)?`Brgy. ${rawBarangay}`:rawBarangay;
    const parts=[];[street,barangay,municipality,province].forEach(part=>{if(part&&!parts.some(saved=>saved.toLowerCase()===part.toLowerCase()))parts.push(part);});
    if(addressInput)addressInput.value=parts.join(', ');
  };
  [streetInput,barangayInput,municipalityInput,provinceInput].forEach(input=>input?.addEventListener('input',syncAddress));syncAddress();

  const level=document.getElementById('edit-school-level'),offering=document.getElementById('edit-school-offering');
  if(!level||!offering)return;
  const sync=()=>{
    const elementary=level.value==='Elementary';
    if(elementary)offering.value='Elementary';
    else if(offering.value==='Elementary')offering.value='JHS with SHS';
    offering.disabled=elementary;
  };
  level.addEventListener('change',sync);sync();

  const dialog=document.getElementById('school-map-dialog'),openButton=document.getElementById('open-school-map'),closeButton=document.getElementById('close-school-map');
  const latitudeInput=document.getElementById('school-latitude'),longitudeInput=document.getElementById('school-longitude'),readout=document.getElementById('map-coordinate-readout'),help=document.getElementById('map-help-text');
  let map=null,marker=null;
  const leyteCenter=[11.15,124.85];
  const coordinates=()=>{
    const latitude=Number.parseFloat(latitudeInput.value),longitude=Number.parseFloat(longitudeInput.value);
    return Number.isFinite(latitude)&&Number.isFinite(longitude)?[latitude,longitude]:null;
  };
  const updateReadout=()=>{const point=coordinates();readout.textContent=point?`Latitude ${point[0].toFixed(6)} · Longitude ${point[1].toFixed(6)}`:'No location pinned';};
  const setLocation=(latitude,longitude,pan=true)=>{
    latitudeInput.value=Number(latitude).toFixed(6);longitudeInput.value=Number(longitude).toFixed(6);updateReadout();
    if(!map)return;
    if(!marker){marker=L.marker([latitude,longitude],{draggable:true}).addTo(map);marker.on('dragend',event=>{const point=event.target.getLatLng();setLocation(point.lat,point.lng,false);});}
    else marker.setLatLng([latitude,longitude]);
    if(pan)map.setView([latitude,longitude],Math.max(map.getZoom(),16));
  };
  const initializeMap=()=>{
    if(map||!window.L)return;
    const point=coordinates();
    map=L.map('school-location-map',{zoomControl:true}).setView(point||leyteCenter,point?16:9);
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,attribution:'&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors'}).addTo(map);
    map.on('click',event=>setLocation(event.latlng.lat,event.latlng.lng,false));
    if(point)setLocation(point[0],point[1],false);
  };
  openButton.addEventListener('click',()=>{
    dialog.showModal();
    if(!window.L){help.textContent='The online map could not load. Check the internet connection or enter the coordinates manually.';return;}
    initializeMap();setTimeout(()=>{map.invalidateSize();const point=coordinates();if(point)map.setView(point,16);},80);
  });
  closeButton.addEventListener('click',()=>dialog.close());
  document.getElementById('use-pinned-location').addEventListener('click',()=>dialog.close());
  document.getElementById('clear-school-location').addEventListener('click',()=>{latitudeInput.value='';longitudeInput.value='';if(map&&marker){map.removeLayer(marker);marker=null;}updateReadout();});
  document.getElementById('use-current-location').addEventListener('click',()=>{
    if(!navigator.geolocation){help.textContent='This browser does not support current-location detection.';return;}
    help.textContent='Getting your current location…';
    navigator.geolocation.getCurrentPosition(position=>{setLocation(position.coords.latitude,position.coords.longitude);help.textContent='Current browser location pinned. Drag the marker if adjustment is needed.';},()=>{help.textContent='Current location was unavailable. Click the map to place the pin manually.';},{enableHighAccuracy:true,timeout:12000});
  });
  latitudeInput.addEventListener('input',updateReadout);longitudeInput.addEventListener('input',updateReadout);updateReadout();
})();
</script>
<?php endif; ?>
