<?php
$areas = schedulerAreas($pdo);
$month = is_string($_GET['month'] ?? null) ? $_GET['month'] : (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m');
try { $weeks = schedulerWeeks($month); } catch (InvalidArgumentException $e) { $month=(new DateTimeImmutable('now',new DateTimeZone('Asia/Manila')))->format('Y-m'); $weeks=schedulerWeeks($month); }
$week = max(1, min(count($weeks), (int)($_GET['week'] ?? 1)));
$area = is_string($_GET['area'] ?? null) && array_key_exists($_GET['area'], $areas) ? $_GET['area'] : '';
$district = $area!=='' && is_string($_GET['district'] ?? null) && in_array($_GET['district'],$areas[$area],true) ? $_GET['district'] : '';
$mode=in_array($_GET['mode']??'', ['week','day','range'],true)?$_GET['mode']:'week';
$from=is_string($_GET['from']??null)?$_GET['from']:$weeks[$week-1]['start'];
$to=is_string($_GET['to']??null)?$_GET['to']:$from;
$range=$weeks[$week-1]; $dateError='';
try { if($mode!=='week') { $range=schedulerDateRange($from,$mode==='day'?$from:$to); } }
catch(InvalidArgumentException $error) { $dateError=$error->getMessage(); }
$schedules=$dateError===''?schedulerList($pdo,$range['start'],$range['end'],$area,$district):[];
$edit=['id'=>0,'title'=>'','schedule_date'=>$range['start'],'area'=>$area,'district'=>$district,'location'=>'','notes'=>'','status'=>'Scheduled'];
if (!empty($_GET['edit'])) { $stmt=$pdo->prepare('SELECT * FROM schedules WHERE id=?'); $stmt->execute([(int)$_GET['edit']]); $edit=$stmt->fetch(PDO::FETCH_ASSOC) ?: $edit; }
if (!empty($_SESSION['schedule_draft'])) { $edit=array_merge($edit,$_SESSION['schedule_draft']); unset($_SESSION['schedule_draft']); }
$schoolCatalog=$pdo->query("SELECT id,school_id,school_name,TRIM(area) AS area,TRIM(district) AS district FROM schools ORDER BY district,school_name,school_id")->fetchAll(PDO::FETCH_ASSOC);
$removed=array_map('intval',array_column(array_filter(schedulerSchools($pdo,$edit,true),static fn($s)=>(bool)$s['removed']),'id'));
if(isset($edit['excluded_schools'])) { $draftRemoved=json_decode((string)$edit['excluded_schools'],true);if(is_array($draftRemoved)){$removed=array_values(array_filter($draftRemoved,'is_int'));} }
?>
<section class="panel">
 <div class="panel-head"><div><h2>Schedule directory</h2><p class="subtitle">Browse a week, a specific day, or an inclusive date range. Narrow the list by area and district.</p></div><a class="btn" href="#schedule-editor">Add schedule</a></div>
 <?php if($dateError!==''): ?><div class="flash error"><?= e($dateError) ?></div><?php endif; ?>
 <?php if($dateError===''): ?><p><a class="btn secondary" href="index.php?<?= e(http_build_query(['action'=>'export_schedules','from'=>$range['start'],'to'=>$range['end'],'area'=>$area,'district'=>$district])) ?>">Download displayed schedules — Excel</a></p><?php endif; ?>
 <form method="get" class="filters" id="schedule-filters">
  <input type="hidden" name="page" value="scheduler">
  <label>Browse by<select name="mode"><option value="week" <?= $mode==='week'?'selected':'' ?>>Month and week</option><option value="day" <?= $mode==='day'?'selected':'' ?>>Specific day</option><option value="range" <?= $mode==='range'?'selected':'' ?>>Date range</option></select></label>
  <label>Month<input type="month" name="month" value="<?= e($month) ?>" required></label>
  <label>Week<select name="week"><?php foreach($weeks as $i=>$w): ?><option value="<?= $i+1 ?>" <?= $week===$i+1?'selected':'' ?>>Week <?= $i+1 ?>: <?= e($w['start'].' to '.$w['end']) ?></option><?php endforeach; ?></select></label>
  <label>Day / From<input type="date" name="from" value="<?= e($from) ?>"></label>
  <label>Through<input type="date" name="to" value="<?= e($to) ?>"></label>
  <label>Area<select name="area" data-schedule-area><option value="">All areas</option><?php foreach($areas as $key=>$items): ?><option value="<?= e((string)$key) ?>" <?= (string)$key===$area?'selected':'' ?>>Area <?= e((string)$key) ?></option><?php endforeach; ?></select></label>
  <label>District<select name="district" data-schedule-district <?= $area===''?'disabled':'' ?>><option value="">All districts</option><?php foreach($areas[$area]??[] as $item): ?><option <?= $item===$district?'selected':'' ?>><?= e($item) ?></option><?php endforeach; ?></select></label>
  <button class="btn" type="submit">Show schedules</button>
 </form>
 <p class="subtitle">Weeks run Monday–Sunday within the month. Date ranges include both endpoints and may cross months. <?= $dateError===''?count($schedules).' schedule(s) for '.e($range['start'].' to '.$range['end']):'Correct the dates to see results.' ?></p>
 <div class="table-wrap"><table><thead><tr><th>Date</th><th>Schedule</th><th>Area / District</th><th>Location</th><th>Status</th><th>Action</th></tr></thead><tbody>
 <?php foreach($schedules as $schedule): ?><tr>
 <td><?= e($schedule['schedule_date']) ?></td>
 <td><strong><?= e($schedule['title']) ?></strong><div style="white-space:pre-wrap;overflow-wrap:anywhere"><?= e($schedule['notes']) ?></div>
 <?php $included=schedulerSchools($pdo,$schedule); ?><details><summary><?= count($included) ?> included schools</summary><ul style="max-height:260px;overflow:auto"><?php foreach($included as $school): ?><li><?= e($school['school_id'].' — '.$school['school_name']) ?></li><?php endforeach; ?></ul><?php if(!$included): ?><p>No schools included.</p><?php endif; ?></details></td>
 <td>Area <?= e($schedule['area']) ?><div class="muted"><?= e($schedule['district'] ?: 'Area-wide') ?></div></td><td><?= e($schedule['location']) ?></td><td><?= e($schedule['status']) ?></td>
 <td><a class="btn secondary small" href="index.php?<?= e(http_build_query(['page'=>'scheduler','mode'=>$mode,'from'=>$from,'to'=>$to,'month'=>$month,'week'=>$week,'area'=>$area,'district'=>$district,'edit'=>$schedule['id']])) ?>#schedule-editor">Edit</a></td></tr><?php endforeach; ?>
 <?php if(!$schedules): ?><tr><td colspan="6" class="empty">No schedules match this week and location. Choose another week or add a schedule below.</td></tr><?php endif; ?>
 </tbody></table></div>
</section>
<section class="panel" id="schedule-editor"><div class="panel-head"><h2><?= (int)$edit['id']?'Edit schedule':'Add schedule' ?></h2><?php if($edit['id']): ?><a class="btn secondary" href="index.php?page=scheduler&amp;month=<?= e($month) ?>">Cancel editing</a><?php endif; ?></div>
 <form method="post" action="index.php?page=scheduler" id="schedule-edit-form">
  <input type="hidden" name="excluded_schools" value="<?= e(json_encode($removed)) ?>">
  <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="save_schedule"><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>">
  <div class="form-grid">
  <label>Title *<input name="title" maxlength="200" value="<?= e($edit['title']) ?>" required></label>
  <label>Date *<input type="date" name="schedule_date" value="<?= e($edit['schedule_date']) ?>" required></label>
  <label>Area *<select name="area" data-schedule-area required><option value="">Choose an area</option><?php foreach($areas as $key=>$items): ?><option value="<?= e((string)$key) ?>" <?= (string)$key===$edit['area']?'selected':'' ?>>Area <?= e((string)$key) ?></option><?php endforeach; ?></select></label>
  <label>District<select name="district" data-schedule-district><option value="">Area-wide</option><?php foreach($areas[$edit['area']]??[] as $item): ?><option <?= $item===$edit['district']?'selected':'' ?>><?= e($item) ?></option><?php endforeach; ?></select></label>
  <label>Location<input name="location" maxlength="255" value="<?= e($edit['location']) ?>"></label>
  <label>Status<select name="status"><?php foreach(['Scheduled','Completed','Cancelled'] as $status): ?><option <?= $edit['status']===$status?'selected':'' ?>><?= e($status) ?></option><?php endforeach; ?></select></label>
  <label>Notes<textarea name="notes" maxlength="5000" rows="3"><?= e($edit['notes']) ?></textarea></label>
  </div><p class="subtitle">A blank district means area-wide; district filters show only that district's entries.</p>
  <fieldset><legend>Included schools</legend><p>All current schools in the chosen area/district are included by default. Uncheck a school to remove it from this schedule only. New schools added to this area/district are automatically included. Changing the area or district resets the selection to all schools.</p>
  <button type="button" class="btn secondary small" id="include-all-schools">Include all schools</button><p id="school-selection-count" aria-live="polite"></p>
  <div id="schedule-school-picker" style="max-height:320px;overflow:auto;display:grid;gap:8px"></div>
  <noscript>JavaScript is required to change the included schools. Existing selections are preserved.</noscript></fieldset>
  <button class="btn" type="submit">Save schedule</button>
 </form>
</section>
<script>
(() => {
 const areas = <?= json_encode($areas,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
 const catalog = <?= json_encode($schoolCatalog,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
 const editor=document.getElementById('schedule-edit-form');
 let removed=new Set(JSON.parse(editor.elements.excluded_schools.value));
 const matchingSchools=()=>catalog.filter(s=>String(s.area)===editor.elements.area.value && (!editor.elements.district.value || s.district===editor.elements.district.value));
 const syncSchools=()=>{editor.elements.excluded_schools.value=JSON.stringify([...removed]);const list=matchingSchools();document.getElementById('school-selection-count').textContent=list.filter(s=>!removed.has(Number(s.id))).length+' of '+list.length+' schools included';};
 const renderSchools=(reset=false)=>{
  if(reset) removed=new Set();
  const picker=document.getElementById('schedule-school-picker');picker.replaceChildren();
  matchingSchools().forEach(s=>{const label=document.createElement('label');label.style.cssText='display:flex;gap:10px;align-items:center';const checkbox=document.createElement('input');checkbox.type='checkbox';checkbox.style.width='auto';checkbox.checked=!removed.has(Number(s.id));checkbox.addEventListener('change',()=>{if(checkbox.checked)removed.delete(Number(s.id));else removed.add(Number(s.id));syncSchools();});label.append(checkbox,document.createTextNode(s.school_id+' — '+s.school_name+' ('+(s.district||'No district')+')'));picker.append(label);});syncSchools();
 };
 document.querySelectorAll('[data-schedule-area]').forEach(select => {
  select.addEventListener('change', () => {
   const district=select.form.querySelector('[data-schedule-district]');
   const isFilter=select.form.id==='schedule-filters';
   district.replaceChildren(new Option(isFilter?'All districts':'Area-wide',''));
   (areas[select.value]||[]).forEach(name=>district.add(new Option(name,name)));
   district.disabled=!select.value;
   if(!isFilter) renderSchools(true);
  });
 });
 editor.elements.district.addEventListener('change',()=>renderSchools(true));
 document.getElementById('include-all-schools').addEventListener('click',()=>renderSchools(true));
 renderSchools();
 const filters=document.getElementById('schedule-filters');
 const modeFields=()=>{const mode=filters.elements.mode.value;['month','week','from','to'].forEach(name=>{const show=(name==='month'||name==='week')?mode==='week':name==='from'?mode!=='week':mode==='range';filters.elements[name].closest('label').hidden=!show;});};
 filters.elements.mode.addEventListener('change',modeFields);modeFields();
 filters.elements.month.addEventListener('change',()=>{filters.elements.week.value='1';filters.requestSubmit();});
})();
</script>
