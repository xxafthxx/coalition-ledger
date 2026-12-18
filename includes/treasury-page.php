<?php
/**
 * Treasury (read-only view for this standalone build). Every Lottery sale, payout and
 * profit withdrawal is written here, so this is the settlement layer the module reports into.
 */
require_permission('treasury.view');

$rows = q('SELECT t.*,u.coalition_name,u.name approver FROM treasury_transactions t LEFT JOIN users u ON u.id=t.approved_by ORDER BY t.id DESC LIMIT 200');
$totals = one("SELECT
    COALESCE(SUM(CASE WHEN type='Income' AND payment_status='Completed' THEN amount END),0) income,
    COALESCE(SUM(CASE WHEN type='Expense' AND payment_status='Completed' THEN amount END),0) expense,
    COALESCE(SUM(CASE WHEN payment_status='Cancelled' THEN 1 END),0) cancelled
    FROM treasury_transactions");
$balance = (float)$totals['income'] - (float)$totals['expense'];

header_html('Treasury');
?>
<div class="stats">
  <div class="stat"><span>Completed income</span><strong><?= money($totals['income']) ?></strong></div>
  <div class="stat"><span>Completed expenses</span><strong><?= money($totals['expense']) ?></strong></div>
  <div class="stat"><span>Balance</span><strong class="<?= $balance >= 0 ? 'positive' : 'negative' ?>"><?= money($balance) ?></strong></div>
  <div class="stat"><span>Cancelled entries</span><strong><?= (int)$totals['cancelled'] ?></strong></div>
</div>
<section class="panel">
  <div class="panel-head"><div><h2>Transactions</h2><p class="muted">Latest 200 entries. Cancelled entries stay visible for the audit trail.</p></div><input class="table-search" data-table-search="#treasury-table" placeholder="Search"></div>
  <div class="table-wrap"><table id="treasury-table"><tr><th>#</th><th>Date</th><th>Type</th><th>Category</th><th>Description</th><th>Amount</th><th>Status</th><th>Approved by</th></tr>
  <?php if (!$rows): ?><tr><td colspan="8" class="empty-state">No transactions yet.</td></tr><?php endif; ?>
  <?php foreach ($rows as $r): ?>
    <tr><td><?= (int)$r['id'] ?></td><td><?= e($r['transaction_date']) ?></td><td><?= e($r['type']) ?></td><td><?= e($r['category']) ?></td><td><?= e($r['description']) ?></td>
      <td class="<?= $r['type'] === 'Income' ? 'positive' : 'negative' ?>"><?= ($r['type'] === 'Income' ? '+' : '−') . money($r['amount']) ?></td>
      <td><span class="badge <?= $r['payment_status'] === 'Completed' ? 'green' : ($r['payment_status'] === 'Cancelled' ? 'red' : 'gold') ?>"><?= e($r['payment_status']) ?></span></td>
      <td><?= e($r['coalition_name'] ?: $r['approver'] ?: '—') ?></td></tr>
  <?php endforeach; ?></table></div>
</section>
<?php footer_html();
