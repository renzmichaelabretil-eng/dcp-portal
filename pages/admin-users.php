<?php
$currentAdminId = (int)($currentAdminId ?? ($_SESSION['admin_id'] ?? 0));
$adminRows = $pdo->query('SELECT id,username,display_name,is_active,last_login_at,created_at,updated_at FROM admin_users ORDER BY is_active DESC,username')->fetchAll();
$activeAdminCount = (int)$pdo->query('SELECT COUNT(*) FROM admin_users WHERE is_active=1')->fetchColumn();
$editAdminId = filter_input(INPUT_GET, 'edit', FILTER_VALIDATE_INT) ?: 0;
$editAdmin = null;
if ($editAdminId > 0) {
    $stmt = $pdo->prepare('SELECT id,username,display_name,is_active,last_login_at,created_at,updated_at FROM admin_users WHERE id=?');
    $stmt->execute([$editAdminId]);
    $editAdmin = $stmt->fetch() ?: null;
}
$formatAdminDate = static function ($value): string {
    $value = trim((string)$value);
    return $value === '' ? 'Never' : date('M j, Y g:i A', strtotime($value));
};
?>

<div class="grid-2">
  <section class="panel">
    <div class="panel-head">
      <div>
        <h2>Add administrator</h2>
        <p class="subtitle">Create another login for authorized ICT monitoring users.</p>
      </div>
      <span class="badge">Secure</span>
    </div>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
      <input type="hidden" name="action" value="create_admin_user">
      <div class="form-grid">
        <div>
          <label>Username *</label>
          <input required name="username" pattern="[A-Za-z0-9._-]{3,40}" placeholder="e.g. ict_admin">
          <small class="field-hint">Letters, numbers, dot, dash, or underscore only.</small>
        </div>
        <div>
          <label>Display name</label>
          <input name="display_name" placeholder="e.g. ICT Staff">
        </div>
        <div>
          <label>Password *</label>
          <input required type="password" name="password" aria-label="Password" autocomplete="new-password" minlength="8">
        </div>
        <div>
          <label>Account status</label>
          <label class="check-option"><input type="checkbox" name="is_active" value="1" checked> Active admin login</label>
        </div>
      </div>
      <div class="actions" style="margin-top:18px"><button class="btn" type="submit">Create Admin</button></div>
    </form>
  </section>

  <section class="panel">
    <div class="panel-head"><h2>Admin access summary</h2></div>
    <div class="cards">
      <div class="card"><span>Total Admins</span><strong><?= number_format(count($adminRows)) ?></strong><small>administrator accounts</small></div>
      <div class="card"><span>Active Admins</span><strong><?= number_format($activeAdminCount) ?></strong><small>allowed to sign in</small></div>
    </div>
    <div class="summary-strip" style="margin-top:16px">
      <span class="summary-chip">Default username: <strong>admin</strong></span>
      <span class="summary-chip">Passwords are stored as secure hashes</span>
    </div>
  </section>
</div>

<?php if ($editAdmin): ?>
<section class="panel">
  <div class="panel-head">
    <div>
      <h2>Edit administrator</h2>
      <p class="subtitle">Updating your own username or display name will also refresh your current session.</p>
    </div>
    <a class="btn secondary small" href="index.php?page=admins">Close Edit</a>
  </div>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
    <input type="hidden" name="action" value="update_admin_user">
    <input type="hidden" name="admin_id" value="<?= (int)$editAdmin['id'] ?>">
    <div class="form-grid">
      <div>
        <label>Username *</label>
        <input required name="username" pattern="[A-Za-z0-9._-]{3,40}" value="<?= e($editAdmin['username']) ?>">
      </div>
      <div>
        <label>Display name</label>
        <input name="display_name" value="<?= e($editAdmin['display_name'] ?? '') ?>">
      </div>
      <div>
        <label>New password</label>
        <input type="password" name="password" aria-label="New password" autocomplete="new-password" minlength="8" placeholder="Leave blank to keep current password">
      </div>
      <div>
        <label>Account status</label>
        <label class="check-option"><input type="checkbox" name="is_active" value="1" <?= (int)$editAdmin['is_active'] === 1 ? 'checked' : '' ?>> Active admin login</label>
        <?php if ((int)$editAdmin['id'] === $currentAdminId): ?><small class="field-hint">You cannot deactivate your own active session.</small><?php endif; ?>
      </div>
    </div>
    <div class="actions" style="margin-top:18px">
      <button class="btn" type="submit">Save Changes</button>
      <a class="btn secondary" href="index.php?page=admins">Cancel</a>
    </div>
  </form>
</section>
<?php elseif ($editAdminId > 0): ?>
<div class="flash error">Admin account not found.</div>
<?php endif; ?>

<section class="panel">
  <div class="panel-head">
    <div>
      <h2>Administrator accounts</h2>
      <p class="subtitle">Deactivate accounts you may need later; delete only accounts that should be removed completely.</p>
    </div>
  </div>
  <div class="table-wrap">
    <table>
      <thead><tr><th>Admin</th><th>Status</th><th>Last Login</th><th>Created</th><th>Actions</th></tr></thead>
      <tbody>
      <?php foreach ($adminRows as $admin): ?>
        <tr>
          <td>
            <div class="school-name"><?= e($admin['display_name'] ?: $admin['username']) ?></div>
            <div class="muted"><?= e($admin['username']) ?><?= (int)$admin['id'] === $currentAdminId ? ' · current login' : '' ?></div>
          </td>
          <td><span class="badge <?= (int)$admin['is_active'] === 1 ? '' : 'issue' ?>"><?= (int)$admin['is_active'] === 1 ? 'Active' : 'Inactive' ?></span></td>
          <td><?= e($formatAdminDate($admin['last_login_at'] ?? '')) ?></td>
          <td><?= e($formatAdminDate($admin['created_at'] ?? '')) ?></td>
          <td>
            <div class="actions">
              <a class="btn secondary small" href="index.php?page=admins&amp;edit=<?= (int)$admin['id'] ?>">Edit</a>
              <?php if ((int)$admin['id'] !== $currentAdminId): ?>
              <form method="post" onsubmit="return confirm('Delete this administrator account? This cannot be undone.');">
                <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
                <input type="hidden" name="action" value="delete_admin_user">
                <input type="hidden" name="admin_id" value="<?= (int)$admin['id'] ?>">
                <button class="btn danger small" type="submit">Delete</button>
              </form>
              <?php else: ?>
              <span class="badge pending">Protected</span>
              <?php endif; ?>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$adminRows): ?><tr><td colspan="5" class="empty">No admin accounts found.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</section>
