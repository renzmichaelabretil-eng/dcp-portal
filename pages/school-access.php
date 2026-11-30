<?php
$schoolAccessQ = trim((string)($_GET['q'] ?? ''));
$selectedSchoolId = filter_input(INPUT_GET, 'school_id', FILTER_VALIDATE_INT) ?: 0;
$where = [];
$params = [];
if ($schoolAccessQ !== '') {
    $where[] = '(s.school_id LIKE ? OR s.school_name LIKE ? OR s.district LIKE ? OR a.email LIKE ?)';
    array_push($params, "%$schoolAccessQ%", "%$schoolAccessQ%", "%$schoolAccessQ%", "%$schoolAccessQ%");
}
$sql = 'SELECT s.id school_db_id,s.school_id school_code,s.school_name,s.area,s.district,
               a.id account_id,a.email,a.password_hash,a.is_active,a.last_login_at,a.updated_at
        FROM schools s LEFT JOIN school_portal_accounts a ON a.school_id=s.id' .
       ($where ? ' WHERE ' . implode(' AND ', $where) : '') . '
        ORDER BY (s.area+0),s.area,s.district,s.school_name LIMIT 200';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$schoolAccessRows = $stmt->fetchAll();
$selectedSchool = null;
if ($selectedSchoolId > 0) {
    $detailStmt = $pdo->prepare(
        'SELECT s.id school_db_id,s.school_id school_code,s.school_name,s.area,s.district,
                a.id account_id,a.email,a.password_hash,a.is_active,a.last_login_at,a.created_at,a.updated_at
         FROM schools s LEFT JOIN school_portal_accounts a ON a.school_id=s.id
         WHERE s.id=?'
    );
    $detailStmt->execute([$selectedSchoolId]);
    $selectedSchool = $detailStmt->fetch() ?: null;
}
$accountStats = $pdo->query(
    'SELECT
        (SELECT COUNT(*) FROM school_portal_accounts) total_accounts,
        (SELECT COUNT(*) FROM school_portal_accounts WHERE is_active=1) active_accounts,
        (SELECT COUNT(*) FROM school_portal_accounts WHERE TRIM(COALESCE(password_hash,""))<>"") claimed_accounts'
)->fetch();
$formatAccessDate = static function ($value): string {
    $value = trim((string)$value);
    return $value === '' ? 'Never' : date('M j, Y g:i A', strtotime($value));
};
?>

<section class="cards">
  <div class="card"><span>School Accounts</span><strong><?= number_format((int)$accountStats['total_accounts']) ?></strong><small>official School ID emails</small></div>
  <div class="card"><span>Active Access</span><strong><?= number_format((int)$accountStats['active_accounts']) ?></strong><small>schools allowed to enter portal</small></div>
  <div class="card"><span>Password Created</span><strong><?= number_format((int)$accountStats['claimed_accounts']) ?></strong><small>schools that already set a password</small></div>
</section>

<?php if ($selectedSchool): ?>
<section class="panel">
  <div class="panel-head">
    <div>
      <h2><?= e($selectedSchool['school_name']) ?></h2>
      <p class="subtitle"><?= e($selectedSchool['school_code']) ?> · Area <?= e($selectedSchool['area']) ?> · <?= e($selectedSchool['district']) ?></p>
    </div>
    <span class="badge <?= (int)($selectedSchool['is_active'] ?? 1) === 1 ? '' : 'issue' ?>"><?= (int)($selectedSchool['is_active'] ?? 1) === 1 ? 'Active' : 'Disabled' ?></span>
  </div>
  <div class="detail-grid">
    <div><span>School portal email</span><strong><?= e($selectedSchool['email'] ?: schoolOfficialEmail($selectedSchool['school_code'])) ?></strong></div>
    <div><span>Password status</span><strong><?= trim((string)($selectedSchool['password_hash'] ?? '')) !== '' ? 'Created by school' : 'Not created / reset' ?></strong></div>
    <div><span>Last login</span><strong><?= e($formatAccessDate($selectedSchool['last_login_at'] ?? '')) ?></strong></div>
    <div><span>Last account update</span><strong><?= e($formatAccessDate($selectedSchool['updated_at'] ?? '')) ?></strong></div>
  </div>
  <div class="grid-2" style="margin-top:18px">
    <form method="post" class="panel" onsubmit="return confirm('Change this school portal password?');">
      <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
      <input type="hidden" name="action" value="set_school_portal_password">
      <input type="hidden" name="school_id" value="<?= (int)$selectedSchool['school_db_id'] ?>">
      <h2>Set school password</h2>
      <p class="subtitle">Admin can directly set a new login password for this school. Passwords are stored as secure hashes.</p>
      <div class="form-grid" style="margin-top:14px">
        <div><label>New password</label><input required type="password" name="school_password" minlength="8" autocomplete="new-password"></div>
        <div><label>Confirm password</label><input required type="password" name="school_password_confirm" minlength="8" autocomplete="new-password"></div>
      </div>
      <div class="actions" style="margin-top:14px"><button class="btn" type="submit">Change School Password</button></div>
    </form>
    <form method="post" class="panel" onsubmit="return confirm('Reset this school password? The school will need to create a new password using First-time access.');">
      <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
      <input type="hidden" name="action" value="reset_school_portal_password">
      <input type="hidden" name="school_id" value="<?= (int)$selectedSchool['school_db_id'] ?>">
      <h2>Reset school password</h2>
      <p class="subtitle">This clears the current password. The school can then create a new password using its official email.</p>
      <button class="btn danger" type="submit">Reset Password</button>
    </form>
  </div>
  <div class="grid-2" style="margin-top:18px">
    <form method="post" class="panel">
      <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
      <input type="hidden" name="action" value="toggle_school_portal_access">
      <input type="hidden" name="school_id" value="<?= (int)$selectedSchool['school_db_id'] ?>">
      <h2>Portal access</h2>
      <label class="check-option"><input type="checkbox" name="is_active" value="1" <?= (int)($selectedSchool['is_active'] ?? 1) === 1 ? 'checked' : '' ?>> Allow school to access portal</label>
      <div class="actions" style="margin-top:14px"><button class="btn secondary" type="submit">Save Access</button></div>
    </form>
  </div>
</section>
<?php endif; ?>

<section class="panel">
  <div class="panel-head">
    <div>
      <h2>Find school portal account</h2>
      <p class="subtitle">Official login email is generated from School ID, like 303380@deped.gov.ph.</p>
    </div>
  </div>
  <form class="filters" method="get">
    <input type="hidden" name="page" value="school-access">
    <input name="q" value="<?= e($schoolAccessQ) ?>" placeholder="Search School ID, school name, district, or email">
    <button class="btn" type="submit">Search</button>
    <a class="btn secondary" href="index.php?page=school-access">Clear</a>
  </form>
  <div class="table-wrap">
    <table>
      <thead><tr><th>School</th><th>Portal Email</th><th>Status</th><th>Password</th><th>Last Login</th><th>Action</th></tr></thead>
      <tbody>
      <?php foreach ($schoolAccessRows as $row): ?>
        <tr>
          <td><div class="school-name"><?= e($row['school_name']) ?></div><div class="muted"><?= e($row['school_code']) ?> · Area <?= e($row['area']) ?> · <?= e($row['district']) ?></div></td>
          <td><?= e($row['email'] ?: schoolOfficialEmail($row['school_code'])) ?></td>
          <td><span class="badge <?= (int)($row['is_active'] ?? 1) === 1 ? '' : 'issue' ?>"><?= (int)($row['is_active'] ?? 1) === 1 ? 'Active' : 'Disabled' ?></span></td>
          <td><?= trim((string)($row['password_hash'] ?? '')) !== '' ? 'Created' : 'Not created / reset' ?></td>
          <td><?= e($formatAccessDate($row['last_login_at'] ?? '')) ?></td>
          <td><a class="btn secondary small" href="index.php?page=school-access&amp;school_id=<?= (int)$row['school_db_id'] ?>&amp;q=<?= urlencode($schoolAccessQ) ?>">Manage</a></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$schoolAccessRows): ?><tr><td colspan="6" class="empty">No school portal accounts match your search.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</section>
