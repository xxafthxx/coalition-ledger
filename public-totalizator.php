<?php
/**
 * Public Lottery results page: no sign-in, no player names. Shows each game's
 * jackpot, the upcoming draws and the latest official results. Visiting it also
 * settles any draw whose time has passed (same safe routine as the admin page).
 */
require __DIR__ . '/includes/bootstrap.php';

if (!coalition_is_installed()) {
    http_response_code(503);
    exit('The Lottery is not set up yet.');
}

totalizator_process_due_draws();

$games = q("SELECT * FROM totalizator_games WHERE active=1 AND code IN ('6x49','6x42','5x35') ORDER BY FIELD(code,'6x49','6x42','5x35')");
$upcoming = q("SELECT d.*,g.name,g.code,g.payout_percent,g.jackpot,g.prize_rules_json,
        (SELECT COUNT(*) FROM totalizator_tickets t WHERE t.draw_id=d.id AND t.status='Valid') ticket_count
    FROM totalizator_draws d JOIN totalizator_games g ON g.id=d.game_id
    WHERE g.active=1 AND d.status IN ('Open','Closed') ORDER BY d.scheduled_at,FIELD(g.code,'6x49','6x42','5x35') LIMIT 9");
$results = q("SELECT d.*,g.name,g.code,g.game_type,
        (SELECT COUNT(*) FROM totalizator_tickets t WHERE t.draw_id=d.id AND t.status='Valid' AND t.prize_amount>0) winners
    FROM totalizator_draws d JOIN totalizator_games g ON g.id=d.game_id
    WHERE d.status='Settled' ORDER BY d.settled_at DESC,d.id DESC LIMIT 12");
$tone = ['6x49' => '', '6x42' => 'gold', '5x35' => 'green'];
$next = $upcoming[0] ?? null;
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Lottery results · <?= e(config('APP_NAME')) ?></title>
<meta http-equiv="refresh" content="60">
<link rel="stylesheet" href="assets/style.css"></head>
<body>
<div class="public-toto-shell">
  <section class="public-toto-hero">
    <div class="public-hero-copy">
      <p class="eyebrow">Official results</p>
      <h1 style="font:700 64px/1 Georgia,serif;margin:8px 0 16px">The Coalition Lottery</h1>
      <p style="color:#e6ddd3;max-width:640px;line-height:1.7">Three number games drawn with a cryptographically secure generator. Unclaimed prize tiers roll into the next jackpot.</p>
    </div>
    <div class="public-next-draw">
      <span class="public-live-dot"></span>
      <small>Next draw</small>
      <?php if ($next): ?>
        <strong><?= e($next['name']) ?> · #<?= (int)$next['draw_number'] ?></strong>
        <p><?= e(date('l j F, H:i', strtotime($next['scheduled_at']))) ?></p>
      <?php else: ?>
        <strong>To be announced</strong>
      <?php endif; ?>
    </div>
  </section>

  <div class="public-game-grid">
    <?php foreach ($games as $g): $econ = totalizator_draw_economics($g, 0.0); ?>
      <article class="public-game-card <?= $tone[$g['code']] ?? '' ?>">
        <p class="eyebrow"><?= e($g['name']) ?></p>
        <h2 style="font:700 34px/1 Georgia,serif;margin:8px 0"><?= e(str_replace('x', ' / ', $g['code'])) ?></h2>
        <p class="muted">Ticket <?= money($g['ticket_price']) ?> · <?= (int)$g['draw_count'] ?> drawing<?= (int)$g['draw_count'] === 1 ? '' : 's' ?></p>
        <p>Carry-over jackpot <strong><?= money($econ['carryover']) ?></strong></p>
      </article>
    <?php endforeach; ?>
  </div>

  <section class="public-live-section">
    <div class="public-section-heading"><div><h2>Upcoming draws</h2><p>Sales close shortly before each draw. This page refreshes every minute.</p></div></div>
    <div class="public-results-grid">
      <?php if (!$upcoming): ?><p class="muted">No draws are open right now.</p><?php endif; ?>
      <?php foreach ($upcoming as $d): $econ = totalizator_draw_economics($d); ?>
        <article class="public-result-card <?= $tone[$d['code']] ?? '' ?>">
          <div class="public-result-head"><div><small><?= e($d['name']) ?></small><strong>Draw <?= (int)$d['draw_number'] ?></strong></div><time><?= e(date('j M, H:i', strtotime($d['scheduled_at']))) ?></time></div>
          <p class="muted"><?= (int)$d['ticket_count'] ?> tickets · projected jackpot <strong><?= money($econ['projected_jackpot']) ?></strong></p>
        </article>
      <?php endforeach; ?>
    </div>
  </section>

  <section class="public-results-section">
    <div class="public-section-heading"><div><h2>Latest results</h2><p>Settled draws, newest first.</p></div></div>
    <div class="public-results-grid">
      <?php if (!$results): ?><p class="muted">No draws have been settled yet.</p><?php endif; ?>
      <?php foreach ($results as $d): ?>
        <article class="public-result-card <?= $tone[$d['code']] ?? '' ?>">
          <div class="public-result-head"><div><small><?= e($d['name']) ?></small><strong>Draw <?= (int)$d['draw_number'] ?></strong></div><time><?= e(date('j M Y', strtotime($d['scheduled_at']))) ?></time></div>
          <?php foreach (totalizator_draw_results($d) as $r): ?>
            <p><strong><?= e(totalizator_format_selection($d, $r['selection'], $r['extra'])) ?></strong></p>
          <?php endforeach; ?>
          <p class="muted"><?= (int)$d['winners'] ?> winning ticket<?= (int)$d['winners'] === 1 ? '' : 's' ?> · jackpot carried forward <?= money($d['jackpot_after']) ?></p>
        </article>
      <?php endforeach; ?>
    </div>
  </section>
</div>
<footer class="public-toto-footer"><span><?= e(config('APP_NAME')) ?></span><a href="index.php">Staff sign-in</a></footer>
</body></html>
