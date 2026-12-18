<?php
/** Audit log: who did what, newest first (admins only). */
require_permission('audit.view');
$rows = q('SELECT a.*,u.coalition_name,u.name FROM audit_logs a LEFT JOIN users u ON u.id=a.user_id ORDER BY a.id DESC LIMIT 300');
header_html('Audit log');
?>
<section class="panel">
  <div class="panel-head"><div><h2>Recent activity</h2><p class="muted">Latest 300 entries.</p></div><input class="table-search" data-table-search="#audit-table" placeholder="Search"></div>
  <div class="table-wrap"><table id="audit-table"><tr><th>When</th><th>User</th><th>Action</th><th>Entity</th><th>Details</th></tr>
  <?php if (!$rows): ?><tr><td colspan="5" class="empty-state">Nothing recorded yet.</td></tr><?php endif; ?>
  <?php foreach ($rows as $r): ?>
    <tr><td><?= e($r['created_at']) ?></td><td><?= e($r['coalition_name'] ?: $r['name'] ?: 'System') ?></td><td><?= e($r['action']) ?></td><td><?= e($r['entity_type']) ?> <?= $r['entity_id'] ? '#' . (int)$r['entity_id'] : '' ?></td><td><?= e($r['details']) ?></td></tr>
  <?php endforeach; ?></table></div>
</section>
<?php footer_html();
