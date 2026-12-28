<?php
/** School Profile > Assets: upload form and preview for the ICT items report. Needs $pdo, $school, $schoolDbId. */
$ictPreview = $_SESSION['ict_items_preview'] ?? null;
if ($ictPreview && (int)$ictPreview['school_id'] !== (int)$schoolDbId) { $ictPreview = null; }
$ictFields = '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '"><input type="hidden" name="school_id" value="' . (int)$schoolDbId . '">';
if (!$ictPreview): ?>
<details class="more-fields" id="ict-items-import" style="margin:14px 0">
  <summary>Import ICT items report (CSV)</summary>
  <form method="post" enctype="multipart/form-data" style="padding:4px 14px 14px"><?= $ictFields ?><input type="hidden" name="action" value="preview_ict_items">
    <p class="subtitle">Use the file named like ict_items_report_….csv. You will see a preview before anything is saved to this school.</p>
    <div class="actions" style="margin-top:12px"><input required type="file" name="csv_file" accept=".csv,text/csv" aria-label="ICT items report CSV file"><button class="btn" type="submit">Preview items</button></div>
  </form>
</details>
<?php return; endif;
$ictItems = matchIctItems($pdo, (int)$schoolDbId, $ictPreview['items']);
$ictPackageStmt = $pdo->prepare('SELECT id,program_year,package_type FROM receipts WHERE school_id=? ORDER BY program_year DESC,package_type');
$ictPackageStmt->execute([$schoolDbId]);
$ictPackages = $ictPackageStmt->fetchAll();
$ictGroups = [];
foreach ($ictItems as $ictItem) {
    $ictKey = ictItemsGroupKey($ictItem);
    $ictGroups[$ictKey] ??= ['item' => $ictItem, 'new' => 0, 'saved' => 0];
    if ($ictItem['conflict'] === null) { $ictGroups[$ictKey][$ictItem['asset_id'] ? 'saved' : 'new']++; }
}
$ictNew = array_sum(array_column($ictGroups, 'new'));
$ictSaved = array_sum(array_column($ictGroups, 'saved'));
$ictProblems = $ictPreview['problems'];
foreach ($ictItems as $ictItem) { if ($ictItem['conflict'] !== null) { $ictProblems[] = "Row {$ictItem['row']}: {$ictItem['conflict']}"; } }
// The report names no school, so its locations are the only clue that it may belong to another one.
$ictSchoolName = static fn(string $name): string => trim((string)preg_replace('/[^a-z0-9]+/', ' ', strtolower($name)));
$ictOtherSchools = [];
foreach (array_unique(array_filter(array_column($ictItems, 'current_location'), 'strlen')) as $ictLocation) {
    if (preg_match('/school/i', $ictLocation) && $ictSchoolName($ictLocation) !== $ictSchoolName((string)$school['school_name'])) { $ictOtherSchools[] = $ictLocation; }
}
?>
<div class="more-fields" id="ict-items-import" style="margin:14px 0;padding:14px">
  <div class="panel-head"><div><h3>Check before saving</h3><p class="subtitle"><?= e($ictPreview['file']) ?> into <strong><?= e($school['school_name']) ?></strong></p></div></div>
  <?php if ($ictOtherSchools): ?><div class="flash error" role="alert">This file mentions another school: <?= e(implode(', ', array_slice($ictOtherSchools, 0, 3))) ?>. Make sure it belongs to <?= e($school['school_name']) ?>.</div><?php endif; ?>
  <div class="summary-strip"><span class="summary-chip"><strong><?= number_format($ictNew) ?></strong> new</span><span class="summary-chip"><strong><?= number_format($ictSaved) ?></strong> already saved, will be updated</span><span class="summary-chip"><strong><?= number_format(count($ictProblems)) ?></strong> will be skipped</span></div>
  <?php if ($ictProblems): ?><details class="more-fields" style="margin-top:12px"><summary>Rows that will be skipped</summary><ul style="margin:0;padding:0 14px 14px 32px"><?php foreach (array_slice($ictProblems, 0, 100) as $ictProblem): ?><li><?= e($ictProblem) ?></li><?php endforeach; ?><?php if (count($ictProblems) > 100): ?><li>and <?= number_format(count($ictProblems) - 100) ?> more</li><?php endif; ?></ul></details><?php endif; ?>
  <form method="post"><?= $ictFields ?><input type="hidden" name="action" value="confirm_ict_items"><input type="hidden" name="token" value="<?= e($ictPreview['token']) ?>">
    <div class="table-wrap" style="margin-top:12px"><table data-no-pagination><thead><tr><th>Item</th><th>Year acquired</th><th>New</th><th>Already saved</th><th>Package for new items</th></tr></thead><tbody>
    <?php foreach ($ictGroups as $ictKey => $ictGroup): $ictItem = $ictGroup['item']; ?>
      <tr><td><strong><?= e(trim($ictItem['brand'] . ' ' . $ictItem['model'])) ?></strong><div class="muted"><?= e($ictItem['item_type']) ?></div></td><td><?= e(packageYear($ictItem['year'])) ?></td><td><?= number_format($ictGroup['new']) ?></td><td><?= number_format($ictGroup['saved']) ?></td>
      <td><?php if ($ictGroup['new']): ?><select name="packages[<?= e($ictKey) ?>]" aria-label="Package for <?= e(trim($ictItem['brand'] . ' ' . $ictItem['model'])) ?>"><option value="0"><?= e(ICT_ITEMS_DEFAULT_PACKAGE . ' · ' . packageYear($ictItem['year'])) ?></option><?php foreach ($ictPackages as $ictPackage): if ((int)$ictPackage['program_year'] === $ictItem['year'] && strcasecmp(trim((string)$ictPackage['package_type']), ICT_ITEMS_DEFAULT_PACKAGE) === 0) { continue; } ?><option value="<?= (int)$ictPackage['id'] ?>"><?= e($ictPackage['package_type'] . ' · ' . packageYear($ictPackage['program_year'])) ?></option><?php endforeach; ?></select><?php else: ?><span class="muted"><?= $ictGroup['saved'] ? 'Keeps its package' : 'Nothing to save' ?></span><?php endif; ?></td></tr>
    <?php endforeach; ?></tbody></table></div>
    <div class="actions" style="margin-top:14px"><?php if ($ictNew + $ictSaved): ?><button class="btn" type="submit">Save <?= number_format($ictNew + $ictSaved) ?> item<?= $ictNew + $ictSaved === 1 ? '' : 's' ?></button><?php endif; ?><button class="btn secondary" type="submit" name="action" value="cancel_ict_items">Cancel</button></div>
  </form>
</div>
