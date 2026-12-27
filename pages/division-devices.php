<?php

declare(strict_types=1);

$selectedDevice = trim((string)($_GET['device'] ?? ''));
$deviceSummaryRows = cachedDeviceRows($pdo, divisionDeviceTotalsSql());
$validDeviceTypes = array_column($deviceSummaryRows, 'device_type');
if ($selectedDevice !== '' && !in_array($selectedDevice, $validDeviceTypes, true)) {
    $selectedDevice = '';
}

$schoolDeviceRows = cachedDeviceRows($pdo, divisionDeviceSchoolTotalsSql());
if ($selectedDevice !== '') {
    $schoolDeviceRows = array_values(array_filter(
        $schoolDeviceRows,
        static fn(array $row): bool => $row['device_type'] === $selectedDevice
    ));
}

$shownDevices = array_sum(array_map(static fn(array $row): int => (int)$row['total_devices'], $schoolDeviceRows));
$shownSchools = count(array_unique(array_column($schoolDeviceRows, 'school_db_id')));
$shownValue = array_sum(array_map(static fn(array $row): float => (float)$row['total_value'], $schoolDeviceRows));
?>
<section class="panel">
  <div class="panel-head">
    <div>
      <h2><?= $selectedDevice !== '' ? e($selectedDevice).' by school' : 'Division devices' ?></h2>
      <p class="subtitle">Serialized devices recorded across the division. The complete report lists every school and device type.</p>
    </div>
    <div class="actions">
      <a class="btn secondary" href="index.php?page=dashboard"><span class="button-icon-symbol" aria-hidden="true">arrow_back</span>Dashboard</a>
      <a class="btn" href="index.php?action=export_division_device_totals"><span class="button-icon-symbol" aria-hidden="true">download</span>Generate Complete Report</a>
    </div>
  </div>

  <form class="filters" method="get">
    <input type="hidden" name="page" value="division-devices">
    <label>Device type
      <select name="device">
        <option value="">All device types</option>
        <?php foreach ($validDeviceTypes as $deviceType): ?>
          <option value="<?= e($deviceType) ?>" <?= $selectedDevice === $deviceType ? 'selected' : '' ?>><?= e($deviceType) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <button class="btn" type="submit">Apply Filter</button>
    <a class="btn secondary" href="index.php?page=division-devices">Reset</a>
  </form>

  <div class="summary-strip">
    <span class="summary-chip"><strong><?= number_format($shownDevices) ?></strong> devices</span>
    <span class="summary-chip"><strong><?= number_format($shownSchools) ?></strong> schools</span>
    <span class="summary-chip"><strong>₱<?= number_format($shownValue, 2) ?></strong> recorded value</span>
  </div>
</section>

<?php if ($selectedDevice === ''): ?>
  <section class="panel">
    <div class="panel-head"><div><h2>Device types</h2><p class="subtitle">Choose a device type to see the schools that hold it.</p></div></div>
    <div class="table-wrap"><table data-no-pagination>
      <thead><tr><th>Device Type</th><th>Total Devices</th><th>Schools</th><th>Serviceable</th><th>Needs Attention</th><th>Recorded Value</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($deviceSummaryRows as $row): $typeUrl = 'index.php?' . http_build_query(['page' => 'division-devices', 'device' => $row['device_type']]); ?>
        <tr>
          <td><a class="school-name" href="<?= e($typeUrl) ?>"><?= e($row['device_type']) ?></a></td>
          <td><strong><?= number_format((int)$row['total_devices']) ?></strong></td>
          <td><?= number_format((int)$row['school_count']) ?></td>
          <td><?= number_format((int)$row['serviceable_devices']) ?></td>
          <td><?= number_format((int)$row['attention_devices']) ?></td>
          <td>₱<?= number_format((float)$row['total_value'], 2) ?></td>
          <td><a class="btn secondary small" href="<?= e($typeUrl) ?>">View schools</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>
<?php elseif (!$schoolDeviceRows): ?>
  <section class="panel"><div class="empty">No school device records match the selected device type.</div></section>
<?php else: ?>
  <?php $currentDevice = null; foreach ($schoolDeviceRows as $row): ?>
    <?php if ($currentDevice !== $row['device_type']): ?>
      <?php if ($currentDevice !== null): ?></tbody></table></div></section><?php endif; ?>
      <?php $currentDevice = $row['device_type']; ?>
      <section class="panel">
        <div class="panel-head"><h2><?= e($currentDevice) ?></h2></div>
        <div class="table-wrap"><table>
          <thead><tr><th>Area</th><th>District</th><th>School ID</th><th>School Name</th><th>Total Devices</th><th>Serviceable</th><th>Needs Attention</th><th>Recorded Value</th></tr></thead>
          <tbody>
    <?php endif; ?>
            <tr>
              <td><?= e($row['area']) ?></td>
              <td><?= e($row['district']) ?></td>
              <td><?= e($row['school_code']) ?></td>
              <td><a class="school-name" href="index.php?page=school-profile&amp;id=<?= (int)$row['school_db_id'] ?>"><?= e($row['school_name']) ?></a></td>
              <td><strong><?= number_format((int)$row['total_devices']) ?></strong></td>
              <td><?= number_format((int)$row['serviceable_devices']) ?></td>
              <td><?= number_format((int)$row['attention_devices']) ?></td>
              <td>₱<?= number_format((float)$row['total_value'], 2) ?></td>
            </tr>
  <?php endforeach; ?>
          </tbody>
        </table></div>
      </section>
<?php endif; ?>
