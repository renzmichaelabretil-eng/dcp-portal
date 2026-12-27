<?php
$onlineRows = onlinePresenceRows($pdo, 300);
$onlineAdmins = count(array_filter($onlineRows, static fn(array $row):bool=>$row['account_type']==='admin'));
$onlineSchools = count($onlineRows)-$onlineAdmins;
?>
<section class="cards">
  <div class="card"><span>Online Now</span><strong><?= number_format(count($onlineRows)) ?></strong><small>active within the last 5 minutes</small></div>
  <div class="card"><span>Administrators</span><strong><?= number_format($onlineAdmins) ?></strong><small>active admin sessions</small></div>
  <div class="card"><span>Schools</span><strong><?= number_format($onlineSchools) ?></strong><small>active school sessions</small></div>
</section>
<section class="panel">
  <div class="panel-head"><div><h2>Online accounts</h2><p class="subtitle">Activity refreshes whenever an authenticated account opens or uses a portal page. Accounts leave this list after five minutes without activity.</p></div><a class="btn secondary" href="index.php?page=online-accounts">Refresh</a></div>
  <div class="table-wrap"><table><thead><tr><th>Status</th><th>Account</th><th>Type</th><th>Current Page</th><th>IP Address</th><th>Signed In</th><th>Last Active</th></tr></thead><tbody>
  <?php foreach($onlineRows as $row): ?><tr><td><span class="badge">Online</span></td><td><strong><?= e($row['account_label']) ?></strong></td><td><?= $row['account_type']==='admin'?'Administrator':'School Account' ?></td><td><?= e(ucfirst(str_replace('-',' ',(string)($row['current_page']?:'Portal')))) ?></td><td><?= e($row['ip_address']?:'Not available') ?></td><td><?= e(date('M j, Y g:i A',strtotime($row['signed_in_at']))) ?></td><td><?= e(date('M j, Y g:i:s A',strtotime($row['last_seen_at']))) ?></td></tr><?php endforeach; ?>
  <?php if(!$onlineRows): ?><tr><td colspan="7" class="empty">No accounts have been active during the last five minutes.</td></tr><?php endif; ?>
  </tbody></table></div>
</section>
<script>setTimeout(()=>location.reload(),30000);</script>
