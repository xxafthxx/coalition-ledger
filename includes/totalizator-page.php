<?php
require_permission('totalizator.view');
// Any overdue draw is completed automatically. This is safe to call repeatedly.
totalizator_process_due_draws();

$gameOrder="FIELD(code,'6x49','6x42','5x35')";
$games=q("SELECT * FROM totalizator_games WHERE code IN ('6x49','6x42','5x35') ORDER BY $gameOrder");
$activeGames=array_values(array_filter($games,static fn($g)=>(int)$g['active']===1));
$openDraws=q("SELECT d.*,g.code,g.name,g.game_type,g.pick_count,g.max_number,g.draw_count,g.ticket_price,g.payout_percent,g.jackpot,g.prize_rules_json
    FROM totalizator_draws d JOIN totalizator_games g ON g.id=d.game_id
    WHERE d.status='Open' AND g.active=1 AND g.code IN ('6x49','6x42','5x35') AND (d.sales_close_at IS NULL OR d.sales_close_at>NOW())
    ORDER BY d.draw_number DESC,FIELD(g.code,'6x49','6x42','5x35')");
$recentTickets=q("SELECT t.*,d.draw_number,d.status draw_status,d.sales_close_at,g.code,g.name game_name,g.game_type,g.pick_count,g.max_number,g.draw_count,g.prize_rules_json,u.coalition_name sold_by_name,u.discord_username sold_by_discord
    FROM totalizator_tickets t
    JOIN totalizator_draws d ON d.id=t.draw_id
    JOIN totalizator_games g ON g.id=d.game_id
    LEFT JOIN users u ON u.id=t.sold_by
    WHERE g.code IN ('6x49','6x42','5x35')
    ORDER BY t.id DESC LIMIT 80");
$unpaid=q("SELECT t.*,d.draw_number,g.name game_name,g.code,g.game_type,g.pick_count,g.max_number,g.draw_count,g.prize_rules_json
    FROM totalizator_tickets t
    JOIN totalizator_draws d ON d.id=t.draw_id
    JOIN totalizator_games g ON g.id=d.game_id
    WHERE t.status='Valid' AND t.payout_status='Unpaid' AND t.prize_amount>0 AND g.code IN ('6x49','6x42','5x35')
    ORDER BY t.prize_amount DESC,t.id");
$manageDraws=can('totalizator.manage')?q("SELECT d.*,g.code,g.name,g.game_type,g.pick_count,g.max_number,g.draw_count,g.ticket_price,g.payout_percent,g.jackpot,g.prize_rules_json,
        (SELECT COUNT(*) FROM totalizator_tickets t WHERE t.draw_id=d.id AND t.status='Valid') ticket_count,
        (SELECT COUNT(*) FROM totalizator_tickets t WHERE t.draw_id=d.id) all_ticket_count,
        (SELECT COALESCE(SUM(t.stake),0) FROM totalizator_tickets t WHERE t.draw_id=d.id AND t.status='Valid') current_sales
    FROM totalizator_draws d JOIN totalizator_games g ON g.id=d.game_id
    WHERE g.code IN ('6x49','6x42','5x35')
    ORDER BY d.draw_number DESC,FIELD(g.code,'6x49','6x42','5x35') LIMIT 35"):[];

$todayTickets=(int)scalar("SELECT COUNT(*) FROM totalizator_tickets t JOIN totalizator_draws d ON d.id=t.draw_id JOIN totalizator_games g ON g.id=d.game_id WHERE t.status='Valid' AND DATE(t.sold_at)=CURDATE() AND g.code IN ('6x49','6x42','5x35')");
$todaySales=(float)scalar("SELECT COALESCE(SUM(t.stake),0) FROM totalizator_tickets t JOIN totalizator_draws d ON d.id=t.draw_id JOIN totalizator_games g ON g.id=d.game_id WHERE t.status='Valid' AND DATE(t.sold_at)=CURDATE() AND g.code IN ('6x49','6x42','5x35')");
$openCount=(int)scalar("SELECT COUNT(*) FROM totalizator_draws d JOIN totalizator_games g ON g.id=d.game_id WHERE d.status='Open' AND g.active=1 AND g.code IN ('6x49','6x42','5x35') AND (d.sales_close_at IS NULL OR d.sales_close_at>NOW())");
$jackpots=(float)scalar("SELECT COALESCE(SUM(jackpot),0) FROM totalizator_games WHERE active=1 AND code IN ('6x49','6x42','5x35')");
$nextDraw=(int)scalar("SELECT COALESCE(MAX(d.draw_number),0)+1 FROM totalizator_draws d JOIN totalizator_games g ON g.id=d.game_id WHERE g.code IN ('6x49','6x42','5x35')");
$defaultDrawAt=date('Y-m-d\TH:i',strtotime('+3 days 20:00'));
$defaultCloseAt=date('Y-m-d\TH:i',strtotime('+3 days 19:45'));


$gameEconomics=[];
$gameLiveDraws=[];
$projectedJackpots=0.0;
foreach($games as $g){
    $live=one("SELECT d.*,g.code,g.name,g.game_type,g.pick_count,g.max_number,g.draw_count,g.ticket_price,g.payout_percent,g.jackpot,g.prize_rules_json,
        (SELECT COUNT(*) FROM totalizator_tickets t WHERE t.draw_id=d.id AND t.status='Valid') ticket_count
        FROM totalizator_draws d JOIN totalizator_games g ON g.id=d.game_id
        WHERE d.game_id=? AND d.status IN ('Open','Closed') AND d.scheduled_at>=DATE_SUB(NOW(),INTERVAL 8 HOUR)
        ORDER BY d.scheduled_at ASC LIMIT 1",[(int)$g['id']]);
    $gameLiveDraws[(int)$g['id']]=$live ?: null;
    // Use the same economics helper as settlement. That keeps the clerk preview
    // consistent with the final prize calculation instead of duplicating rules here.
    $econ=$live ? totalizator_draw_economics($live) : totalizator_draw_economics($g,0.0);
    $econ['ticket_count']=$live?(int)($live['ticket_count']??0):0;
    $econ['total_available_prizes']=round((float)$econ['prize_pool']+(float)$econ['carryover'],2);
    $gameEconomics[(int)$g['id']]=$econ;
    if((int)$g['active']===1) $projectedJackpots+=(float)$econ['projected_jackpot'];
}
$todayCoalition=(float)scalar("SELECT COALESCE(SUM(t.stake*(1-(g.payout_percent/100))),0) FROM totalizator_tickets t JOIN totalizator_draws d ON d.id=t.draw_id JOIN totalizator_games g ON g.id=d.game_id WHERE t.status='Valid' AND DATE(t.sold_at)=CURDATE() AND g.code IN ('6x49','6x42','5x35')");
$lotteryFinance=totalizator_financial_summary();

$gameMeta=[
    '6x49'=>['label'=>'Grand Draw','tone'=>'premium','description'=>'The flagship game. Pick 6 numbers from 49 for the largest jackpot.','short'=>'Pick 6 of 49','badge'=>'Grand jackpot'],
    '6x42'=>['label'=>'Classic Draw','tone'=>'classic','description'=>'Slightly easier odds with a lower entry price. Pick 6 numbers from 42.','short'=>'Pick 6 of 42','badge'=>'Balanced'],
    '5x35'=>['label'=>'Double Draw','tone'=>'value','description'=>'The accessible game. Pick 5 numbers from 35 and the ticket is checked against two drawings.','short'=>'Pick 5 of 35','badge'=>'2 drawings'],
];

$gameConfigs=[];
foreach($games as $g){
    $gameConfigs[(int)$g['id']]=[
        'id'=>(int)$g['id'],'code'=>$g['code'],'name'=>$g['name'],'type'=>'numbers','pickCount'=>(int)$g['pick_count'],
        'maxNumber'=>(int)$g['max_number'],'drawCount'=>(int)$g['draw_count'],'price'=>(float)$g['ticket_price'],'active'=>(bool)$g['active'],
    ];
}

header_html('Lottery');
?>
<section class="tz-hero">
  <div class="tz-hero-copy">
    <p class="eyebrow">Coalition Games Office</p>
    <h2>The Coalition Lottery</h2>
    <p>Three number games, public draws and Treasury-backed payouts. Clerks copy the player's marked ticket into the Ledger; draw results and payouts stay under authorised control.</p><div class="tz-hero-actions"><a class="btn" href="public-totalizator.php" target="_blank" rel="noopener">View Public Results Page</a></div>
  </div>
  <div class="tz-hero-mark" aria-hidden="true"><span>CO</span><strong>TOTO</strong></div>
</section>

<div class="tz-game-showcase">
<?php foreach($games as $g):
    $meta=$gameMeta[$g['code']]??$gameMeta['6x49'];
    $rules=totalizator_prize_rules($g);
    $econ=$gameEconomics[(int)$g['id']];
    $live=$gameLiveDraws[(int)$g['id']]??null;
?>
  <article class="tz-showcase-card <?=e($meta['tone'])?> <?=$g['active']?'':'is-disabled'?>">
    <div class="tz-showcase-top"><span class="tz-game-kicker"><?=e($meta['label'])?></span><span class="badge <?=$g['active']?'green':'red'?>"><?=$g['active']?'OPEN':'PAUSED'?></span></div>
    <div class="tz-game-logo-row">
      <div class="tz-game-logo"><span><?=e(str_replace('x',' / ',$g['code']))?></span></div>
      <?php if($live):?>
        <div class="tz-live-draw"><span>Current draw</span><strong>#<?=(int)$live['draw_number']?></strong><small><?=e(date('j M · H:i',strtotime($live['scheduled_at'])))?></small></div>
      <?php endif;?>
    </div>
    <p><?=e($meta['description'])?></p>

    <div class="tz-showcase-bottom tz-showcase-economy">
      <div><span>Entry</span><strong><?=money($g['ticket_price'])?></strong></div>
      <div><span>Tickets</span><strong><?=number_format((int)$econ['ticket_count'])?></strong></div>
      <div><span>Sales</span><strong><?=money($econ['gross'])?></strong></div>
      <div class="tz-emphasis"><span>Prize Pool</span><strong><?=money($econ['prize_pool'])?></strong><small><?=e(rtrim(rtrim(number_format((float)$g['payout_percent'],2),'0'),'.'))?>% of current sales</small></div>
      <div class="tz-emphasis"><span>Total Available Prizes</span><strong><?=money($econ['total_available_prizes'])?></strong><small>Prize pool + <?=money($econ['carryover'])?> carry-over</small></div>
      <div class="tz-jackpot-cell"><span>Projected Jackpot</span><strong><?=money($econ['projected_jackpot'])?></strong><small><?=e((string)($econ['top_tier']??''))?> matches</small></div>
    </div>

    <div class="tz-clerk-prize-breakdown">
      <div class="tz-prize-breakdown-head">
        <div><span>Current payout calculation</span><small>Amount available to each match tier at current sales.</small></div>
        <span class="tz-pool-note">Actual payout = tier pot ÷ winning entries</span>
      </div>
      <div class="tz-match-payouts">
        <?php foreach($rules as $tier=>$share): $tierData=$econ['tiers'][(string)$tier]??['share'=>(float)$share,'amount'=>0.0];?>
          <div class="tz-match-payout <?=$tier==($econ['top_tier']??'')?'jackpot-tier':''?>">
            <span><?=e((string)$tier)?> match<?=((string)$tier==='1'?'':'es')?></span>
            <strong><?=money((float)$tierData['amount'])?></strong>
            <small><?=e(rtrim(rtrim(number_format((float)$share,2),'0'),'.'))?>% of pool<?=$tier==($econ['top_tier']??'')?' + carry-over':''?></small>
          </div>
        <?php endforeach;?>
      </div>
      <?php if((int)$g['draw_count']>1):?>
        <small class="tz-double-draw-note">This game has <?=(int)$g['draw_count']?> drawings. A winning result in either drawing counts as a winning entry, and the tier pot is shared across all winning entries in both drawings.</small>
      <?php else:?>
        <small class="tz-double-draw-note">If one player is the only winner in a tier, they receive the full amount shown. Two winners split it equally, three winners split it three ways, and so on.</small>
      <?php endif;?>
    </div>
  </article>
<?php endforeach;?>
</div>

<div class="stats tz-stats">
  <div class="stat"><span>Tickets sold today</span><strong><?=$todayTickets?></strong></div>
  <div class="stat"><span>Sales today</span><strong><?=money($todaySales)?></strong></div>
  <div class="stat"><span>Coalition share today</span><strong><?=money($todayCoalition)?></strong></div>
  <div class="stat"><span>Projected jackpots</span><strong><?=money($projectedJackpots)?></strong></div>
</div>

<section class="panel tz-profit-panel">
  <div class="panel-head">
    <div><p class="eyebrow">Coalition earnings</p><h2>Lottery Profit Treasury</h2><p class="muted">The amount below belongs to the Coalition after the player prize-pool share has been reserved.</p></div>
    <span class="badge green">All time</span>
  </div>
  <div class="tz-profit-grid">
    <div><span>Total ticket sales</span><strong><?=money($lotteryFinance['gross_sales'])?></strong></div>
    <div><span>Allocated to players</span><strong><?=money($lotteryFinance['player_allocation'])?></strong><small>Prize pools and carry-over funding</small></div>
    <div><span>Coalition earned</span><strong><?=money($lotteryFinance['coalition_earned'])?></strong><small>The Coalition share from valid sales</small></div>
    <div><span>Already withdrawn</span><strong><?=money($lotteryFinance['withdrawn'])?></strong></div>
    <div class="tz-profit-available"><span>Available to Withdraw</span><strong><?=money($lotteryFinance['available_to_withdraw'])?></strong><small>This is the maximum safe Coalition withdrawal recorded by the Lottery ledger.</small></div>
  </div>
  <?php if($lotteryFinance['balance']<0):?><div class="alert danger">Lottery profit withdrawals exceed calculated Coalition earnings by <?=money(abs($lotteryFinance['balance']))?>. Review the Lottery withdrawal entries in Treasury.</div><?php endif;?>
  <?php if(can('totalizator.manage')):?>
    <form method="post" class="tz-profit-withdraw-form">
      <input type="hidden" name="csrf" value="<?=csrf_token()?>">
      <input type="hidden" name="action" value="totalizator_profit_withdraw">
      <input type="hidden" name="return_page" value="totalizator">
      <label>Withdraw Coalition profit
        <input type="number" name="amount" min="0.01" step="0.01" max="<?=e(number_format((float)$lotteryFinance['available_to_withdraw'],2,'.',''))?>" placeholder="0.00" <?=$lotteryFinance['available_to_withdraw']<=0?'disabled':''?> required>
      </label>
      <label>Note <input type="text" name="note" maxlength="500" placeholder="Optional reason or recipient"></label>
      <button class="btn primary" <?=$lotteryFinance['available_to_withdraw']<=0?'disabled':''?> data-confirm="Record this as a Coalition Lottery profit withdrawal in Treasury?">Withdraw Profit</button>
    </form>
    <p class="muted tz-profit-note">Each withdrawal is written to Treasury as <strong>Coalition Lottery Profit Withdrawal</strong>. Cancelling or editing that Treasury entry changes the available total automatically.</p>
  <?php endif;?>
</section>

<div class="tz-workspace-grid">
<?php if(can('totalizator.sell')):?>
<section class="panel tz-sale-panel tz-panel-surface">
  <div class="panel-head"><div><p class="eyebrow">Clerk terminal</p><h2>Register a Ticket</h2><p class="muted">Choose the game, copy the player's numbers, and register the ticket.</p></div><span class="badge gold">Live entry</span></div>
  <?php if(!$activeGames):?>
    <div class="alert danger">No Lottery games are currently active.</div>
  <?php else:?>
  <form method="post" id="tz-ticket-form" class="tz-ticket-layout">
    <input type="hidden" name="csrf" value="<?=csrf_token()?>">
    <input type="hidden" name="action" value="totalizator_ticket_sell">
    <input type="hidden" name="return_page" value="totalizator">

    <div class="tz-clerk-column">
      <div class="tz-game-picker" role="group" aria-label="Choose Lottery game">
        <?php foreach($activeGames as $i=>$g): $meta=$gameMeta[$g['code']]??$gameMeta['6x49'];?>
          <button type="button" class="tz-game-choice <?=$i===0?'selected':''?>" data-game-id="<?=$g['id']?>">
            <span class="tz-choice-main"><small><?=e($meta['label'])?></small><strong><?=e($g['name'])?></strong></span>
            <span class="tz-choice-price"><?=money($g['ticket_price'])?></span>
          </button>
        <?php endforeach;?>
      </div>
      <select id="tz-game-select" class="tz-game-select-fallback" aria-label="Game">
        <?php foreach($activeGames as $g):?><option value="<?=$g['id']?>"><?=e($g['name'])?></option><?php endforeach;?>
      </select>

      <div class="tz-ticket-meta">
        <label>Draw
          <select name="draw_id" id="tz-draw-select" required>
            <?php foreach($openDraws as $d):?><option value="<?=$d['id']?>" data-game-id="<?=$d['game_id']?>">Draw <?=$d['draw_number']?> · <?=e(date('j M, H:i',strtotime($d['scheduled_at'])))?></option><?php endforeach;?>
          </select>
        </label>
        <label>Customer / character name<input name="player_name" required maxlength="190" autocomplete="off" placeholder="e.g. Aldric of the North"></label>
        <label>Discord / contact <span class="muted">optional</span><input name="player_contact" maxlength="190" autocomplete="off" placeholder="Discord name or note"></label>
        <label>Clerk note <span class="muted">optional</span><input name="notes" maxlength="255" autocomplete="off" placeholder="Paper slip, counter, witness..."></label>
      </div>

      <div class="tz-price-box">
        <div><span>Ticket stake</span><strong id="tz-ticket-price">—</strong></div>
        <small>One standard combination · automatically posted to Treasury</small>
      </div>
    </div>

    <div class="tz-entry-card">
      <div class="tz-entry-head">
        <div><p class="eyebrow">Number grid</p><strong id="tz-builder-title">Selection</strong><small id="tz-builder-help">Choose the marked numbers.</small></div>
        <button type="button" class="btn small" id="tz-clear-selection">Clear</button>
      </div>
      <div class="tz-selected-strip"><span>Selected</span><div id="tz-selected-preview" class="tz-selected-preview"><em>None yet</em></div></div>
      <div id="tz-ticket-builder" class="tz-builder-host"></div>
      <input type="hidden" name="selection_json" id="tz-selection-json" value="[]">
      <input type="hidden" name="extra_json" id="tz-extra-json" value="{}">
      <div class="tz-submit-row"><span id="tz-selection-status" class="muted"></span><button class="btn primary tz-register-button" id="tz-register-button">Register Ticket</button></div>
    </div>
  </form>
  <div id="tz-no-draw" class="alert danger" hidden>There is no open draw for this game. A manager must open the next draw before a ticket can be registered.</div>
  <?php endif;?>
</section>
<?php endif;?>

<?php if(can('totalizator.payout') && $unpaid):?>
<section class="panel tz-prize-panel tz-panel-surface">
  <div class="panel-head"><div><p class="eyebrow">Payout desk</p><h2>Prize Counter</h2><p class="muted">Verified winners from settled draws waiting for payment.</p></div><span class="badge green"><?=count($unpaid)?> waiting</span></div>
  <div class="table-wrap"><table class="tz-table tz-prize-table"><tr><th>Ticket</th><th>Player</th><th>Game / draw</th><th>Selection</th><th>Prize</th><th>Action</th></tr>
  <?php foreach($unpaid as $t): $sel=totalizator_decode_json($t['selection_json']);$extra=totalizator_decode_json($t['extra_json']);?>
    <tr><td><strong><?=e($t['ticket_code'])?></strong></td><td><?=e($t['player_name'])?></td><td><?=e($t['game_name'])?> · <?=$t['draw_number']?></td><td><?=e(totalizator_format_selection($t,$sel,$extra))?></td><td class="positive"><?=money($t['prize_amount'])?></td><td><form method="post"><input type="hidden" name="csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="totalizator_ticket_pay"><input type="hidden" name="ticket_id" value="<?=$t['id']?>"><input type="hidden" name="return_page" value="totalizator"><button class="btn small primary" data-confirm="Pay <?=e(money($t['prize_amount']))?> to <?=e($t['player_name'])?>?">Pay Prize</button></form></td></tr>
  <?php endforeach;?></table></div>
</section>
<?php endif;?>
</div>

<section class="panel tz-tickets-panel tz-panel-surface">
  <div class="panel-head"><div><p class="eyebrow">Ticket register</p><h2>Recent Tickets</h2><p class="muted">Latest 80 entries. Voided tickets stay visible for audit history.</p></div><input class="table-search" data-table-search="#tz-ticket-table" placeholder="Search ticket or player"></div>
  <div class="table-wrap"><table id="tz-ticket-table" class="tz-table"><tr><th>Sold</th><th>Ticket</th><th>Player</th><th>Game / draw</th><th>Selection</th><th>Stake</th><th>Status</th><th>Prize</th><th>Clerk</th><?php if(can('totalizator.sell')):?><th>Action</th><?php endif;?></tr>
  <?php if(!$recentTickets):?><tr><td colspan="<?=can('totalizator.sell')?10:9?>" class="empty-state">No tickets have been registered yet.</td></tr><?php endif;?>
  <?php foreach($recentTickets as $t): $sel=totalizator_decode_json($t['selection_json']);$extra=totalizator_decode_json($t['extra_json']);$canVoid=$t['status']==='Valid'&&!in_array($t['draw_status'],['Settled','Cancelled'],true)&&(can('totalizator.manage')||((int)$t['sold_by']===(int)user()['id']&&$t['draw_status']==='Open'&&(empty($t['sales_close_at'])||strtotime((string)$t['sales_close_at'])>time())));?>
    <tr><td><?=e(date('Y-m-d H:i',strtotime($t['sold_at'])))?></td><td><strong><?=e($t['ticket_code'])?></strong></td><td><?=e($t['player_name'])?><?php if($t['player_contact']):?><br><small class="muted"><?=e($t['player_contact'])?></small><?php endif;?></td><td><span class="tz-inline-game"><?=e($t['game_name'])?></span><br><small class="muted">Draw <?=$t['draw_number']?></small></td><td><span class="tz-selection-text"><?=e(totalizator_format_selection($t,$sel,$extra))?></span></td><td><strong><?=money($t['stake'])?></strong></td><td><span class="badge <?=$t['status']==='Valid'?'green':'red'?>"><?=e($t['status'])?></span><?php if($t['payout_status']==='Paid'):?><br><small class="positive">Prize paid</small><?php elseif($t['payout_status']==='Unpaid'):?><br><small class="negative">Prize unpaid</small><?php endif;?></td><td><?=$t['prize_amount']>0?money($t['prize_amount']):'—'?></td><td><?=e($t['sold_by_name']?:$t['sold_by_discord']?:'System')?></td>
      <?php if(can('totalizator.sell')):?><td><?php if($canVoid):?><form method="post"><input type="hidden" name="csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="totalizator_ticket_void"><input type="hidden" name="ticket_id" value="<?=$t['id']?>"><input type="hidden" name="return_page" value="totalizator"><button class="btn small danger" data-confirm="Void ticket <?=e($t['ticket_code'])?> and cancel its Treasury sale?">Void</button></form><?php else:?>—<?php endif;?></td><?php endif;?>
    </tr>
  <?php endforeach;?></table></div>
</section>

<?php if(can('totalizator.manage')):?>
<div class="tz-manager-grid">
<section class="panel">
  <div class="panel-head"><div><p class="eyebrow">Draw office</p><h2>Open a New Draw</h2><p class="muted">The draw number is opened for all active number games.</p></div><span class="badge red">Manager</span></div>
  <form method="post" class="form-grid tz-new-draw-form">
    <input type="hidden" name="csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="totalizator_round_create"><input type="hidden" name="return_page" value="totalizator">
    <label>Draw number<input type="number" min="1" name="draw_number" value="<?=$nextDraw?>" required></label>
    <label>Draw time<input type="datetime-local" name="scheduled_at" value="<?=e($defaultDrawAt)?>" required></label>
    <label>Ticket sales close<input type="datetime-local" name="sales_close_at" value="<?=e($defaultCloseAt)?>" required></label>
    <label>Internal note<input name="notes" placeholder="Optional"></label>
    <div class="full"><button class="btn primary">Open Draw for Active Games</button></div>
  </form>
</section>

<section class="panel tz-manager-note">
  <p class="eyebrow">Current game ladder</p>
  <h2>Ticket Prices</h2>
  <div class="tz-price-ladder">
    <?php foreach($games as $g):?><div><span><?=e($g['name'])?></span><strong><?=money($g['ticket_price'])?></strong><small><?=e($gameMeta[$g['code']]['short']??'Number game')?></small></div><?php endforeach;?>
  </div>
  <p class="muted">6/49 is the premium ticket, 6/42 sits just below it, and 5/35 is the lower-cost entry game.</p>
</section>
</div>

<section class="panel">
  <div class="panel-head"><div><p class="eyebrow">Draw operations</p><h2>Draw Control</h2><p class="muted">Draws run automatically at the scheduled time: secure winning numbers are generated, prizes are calculated from real ticket sales, and the next jackpot is carried forward.</p></div><span class="badge green">Automatic</span></div>
  <div class="tz-draw-list">
  <?php if(!$manageDraws):?><div class="empty-state">No draws have been opened yet.</div><?php endif;?>
  <?php foreach($manageDraws as $d):
      $existing1=totalizator_decode_json($d['winning_numbers_json']);$existingExtra1=totalizator_decode_json($d['winning_extra_json']);
      $existing2=totalizator_decode_json($d['winning_numbers_2_json']);$existingExtra2=totalizator_decode_json($d['winning_extra_2_json']);
      $cfg=$gameConfigs[(int)$d['game_id']];
      $econ=$d['status']==='Settled' ? [
          'gross'=>(float)$d['gross_sales'],'prize_pool'=>(float)$d['prize_pool'],'coalition_share'=>round((float)$d['gross_sales']-(float)$d['prize_pool'],2),
          'carryover'=>(float)$d['jackpot_before'],'projected_jackpot'=>(float)$d['jackpot_before'],'jackpot_contribution'=>0
      ] : totalizator_draw_economics($d,(float)$d['current_sales']);
      $canAutoRunNow=!in_array($d['status'],['Settled','Cancelled'],true) && strtotime((string)$d['scheduled_at'])<=time();
  ?>
    <details class="tz-draw-card" <?=$d['status']==='Closed'?'open':''?>>
      <summary><span class="tz-draw-summary-main"><span class="tz-inline-game"><?=e($d['name'])?></span><strong>Draw <?=$d['draw_number']?></strong><small><?=e(date('j M Y, H:i',strtotime($d['scheduled_at'])))?> · <?=$d['ticket_count']?> tickets · <?=money($d['current_sales'])?></small></span><span class="badge <?=$d['status']==='Settled'?'green':($d['status']==='Cancelled'?'red':'gold')?>"><?=e($d['status'])?></span></summary>
      <div class="tz-draw-meta">
        <div><span>Ticket sales</span><strong><?=money($econ['gross'])?></strong></div>
        <div><span>Prize pool · <?=e(rtrim(rtrim(number_format($d['payout_percent'],2), '0'),'.'))?>%</span><strong><?=money($econ['prize_pool'])?></strong></div>
        <div><span>Coalition share</span><strong><?=money($econ['coalition_share'])?></strong></div>
        <div><span><?=$d['status']==='Settled'?'Starting carry-over':'Projected jackpot'?></span><strong><?=money($d['status']==='Settled'?$d['jackpot_before']:$econ['projected_jackpot'])?></strong></div>
        <div><span>Sales close</span><strong><?=e(date('j M, H:i',strtotime($d['sales_close_at']?:$d['scheduled_at'])))?></strong></div>
        <div><span>Draw time</span><strong><?=e(date('j M, H:i',strtotime($d['scheduled_at'])))?></strong></div>
        <?php if($d['status']==='Settled'):?><div><span>Jackpot carried forward</span><strong><?=money($d['jackpot_after'])?></strong></div><?php endif;?>
      </div>
      <?php if(!in_array($d['status'],['Settled','Cancelled'],true)):?>
      <details class="tz-draw-edit-box">
        <summary>Edit draw details</summary>
        <form method="post" class="form-grid tz-draw-edit-form">
          <input type="hidden" name="csrf" value="<?=csrf_token()?>"><input type="hidden" name="draw_id" value="<?=$d['id']?>"><input type="hidden" name="return_page" value="totalizator">
          <label>Draw number<input type="number" min="1" name="draw_number" value="<?=$d['draw_number']?>" <?=((int)$d['all_ticket_count']>0?'readonly':'')?>><small><?=((int)$d['all_ticket_count']>0?'Locked because tickets already exist.':'Can be corrected before tickets are sold.')?></small></label>
          <label>Draw time<input type="datetime-local" name="scheduled_at" value="<?=e(date('Y-m-d\TH:i',strtotime($d['scheduled_at'])))?>" required></label>
          <label>Sales close<input type="datetime-local" name="sales_close_at" value="<?=e(date('Y-m-d\TH:i',strtotime($d['sales_close_at']?:$d['scheduled_at'])))?>" required></label>
          <label>Internal note<input name="notes" maxlength="255" value="<?=e($d['notes']??'')?>" placeholder="Optional"></label>
          <div class="full tz-draw-edit-actions"><button class="btn small primary" type="submit" name="action" value="totalizator_draw_update">Save Draw Changes</button><?php if((int)$d['all_ticket_count']===0):?><button class="btn small danger" type="submit" name="action" value="totalizator_draw_delete" data-confirm="Permanently delete this mistakenly created draw? This is only allowed because it has no ticket history.">Delete Draw</button><?php endif;?></div>
        </form>
      </details>
      <div class="tz-auto-draw-box">
        <div><span class="badge green">AUTO DRAW</span><strong>Secure automatic result</strong><small>At <?=e(date('j M Y · H:i',strtotime($d['scheduled_at'])))?> the system generates the winning numbers with a secure random generator, closes the draw, calculates every winning ticket and rolls unclaimed prize tiers into the next jackpot.</small></div>
        <?php if($canAutoRunNow):?><form method="post"><input type="hidden" name="csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="totalizator_draw_auto_run"><input type="hidden" name="draw_id" value="<?=$d['id']?>"><input type="hidden" name="return_page" value="totalizator"><button class="btn primary" data-confirm="Run the secure automatic draw for <?=e($d['name'])?> draw <?=$d['draw_number']?> now? Winning numbers and prizes will be finalised immediately.">Run Automatic Draw Now</button></form><?php else:?><span class="muted">Runs automatically after the draw time.</span><?php endif;?>
      </div>
      <details class="tz-manual-override">
        <summary>Manual result override / recovery</summary>
      <form method="post" class="tz-result-form">
        <input type="hidden" name="csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="totalizator_draw_result_save"><input type="hidden" name="draw_id" value="<?=$d['id']?>"><input type="hidden" name="return_page" value="totalizator">
        <h3>Winning numbers<?=((int)$d['draw_count']>1?' · Drawing 1':'')?></h3>
        <div class="tz-static-builder" data-config='<?=e(json_encode($cfg,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE))?>' data-selection='<?=e(json_encode($existing1))?>' data-extra='{}'>
          <input type="hidden" class="tz-selection-input" name="result1_json" value="<?=e(json_encode($existing1))?>"><input type="hidden" class="tz-extra-input" name="extra1_json" value="{}"><div class="tz-builder-host"></div>
        </div>
        <?php if((int)$d['draw_count']>1):?><h3>Winning numbers · Drawing 2</h3><div class="tz-static-builder" data-config='<?=e(json_encode($cfg,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE))?>' data-selection='<?=e(json_encode($existing2))?>' data-extra='{}'><input type="hidden" class="tz-selection-input" name="result2_json" value="<?=e(json_encode($existing2))?>"><input type="hidden" class="tz-extra-input" name="extra2_json" value="{}"><div class="tz-builder-host"></div></div><?php endif;?>
        <div class="tz-manager-actions"><button class="btn primary">Save Winning Result & Close Sales</button></div>
      </form>
      <?php if($existing1):?><form method="post" class="inline"><input type="hidden" name="csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="totalizator_draw_settle"><input type="hidden" name="draw_id" value="<?=$d['id']?>"><input type="hidden" name="return_page" value="totalizator"><button class="btn primary" data-confirm="Settle <?=e($d['name'])?> draw <?=$d['draw_number']?>? This calculates all prizes and rolls empty prize tiers into the jackpot.">Settle Manual Result</button></form><?php endif;?>
      </details>
      <form method="post" class="inline"><input type="hidden" name="csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="totalizator_draw_cancel"><input type="hidden" name="draw_id" value="<?=$d['id']?>"><input type="hidden" name="return_page" value="totalizator"><button class="btn danger" data-confirm="Cancel this draw? Every valid ticket in it will be voided and its Treasury sale cancelled.">Cancel Draw</button></form>
      <?php else:?>
        <div class="tz-final-result"><span><?=$d['status']==='Cancelled'?'Cancelled draw':'Final result'?></span><?php if($d['status']==='Cancelled'):?><strong>This draw was cancelled and no longer participates in the Lottery.</strong><small><?=(int)$d['all_ticket_count']?> ticket record<?=((int)$d['all_ticket_count']===1?'':'s')?> will be removed if you permanently delete it.</small><?php else:?><strong><?=e(totalizator_format_selection($d,$existing1,$existingExtra1))?></strong><?php if($existing2):?><strong>Drawing 2 · <?=e(totalizator_format_selection($d,$existing2,$existingExtra2))?></strong><?php endif;?><small>Gross sales <?=money($d['gross_sales'])?> · prize pool <?=money($d['prize_pool'])?> · jackpot carried forward <?=money($d['jackpot_after'])?></small><?php endif;?></div>
        <?php if($d['status']==='Cancelled'):?>
          <form method="post" class="tz-cancelled-delete">
            <input type="hidden" name="csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="totalizator_draw_delete"><input type="hidden" name="draw_id" value="<?=$d['id']?>"><input type="hidden" name="return_page" value="totalizator">
            <button class="btn danger" data-confirm="Permanently delete this cancelled draw? Its voided ticket records and cancelled Lottery Treasury sale entries will also be removed. This cannot be undone.">Permanently Delete Cancelled Draw</button>
          </form>
        <?php endif;?>
      <?php endif;?>
    </details>
  <?php endforeach;?>
  </div>
</section>

<section class="panel">
  <div class="panel-head"><div><p class="eyebrow">Configuration</p><h2>Game Settings</h2><p class="muted">Edit the public name and economy. Untick Active to remove a game from ticket sales and the public page without deleting its history.</p></div></div>
  <div class="tz-game-settings">
  <?php foreach($games as $g): $rules=totalizator_prize_rules($g);$meta=$gameMeta[$g['code']]??$gameMeta['6x49'];?>
    <form method="post" class="tz-game-setting-card <?=e($meta['tone'])?>">
      <input type="hidden" name="csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="totalizator_game_update"><input type="hidden" name="game_id" value="<?=$g['id']?>"><input type="hidden" name="return_page" value="totalizator">
      <div class="tz-game-setting-title"><div><span class="tz-game-kicker"><?=e($meta['label'])?></span><strong><?=e($g['name'])?></strong><small><?=e($meta['short'])?> · <?=(int)$g['draw_count']?> drawing<?=((int)$g['draw_count']===1?'':'s')?></small></div><label class="check"><input type="checkbox" name="active" value="1" <?=$g['active']?'checked':''?>> Active</label></div>
      <label class="tz-setting-name">Public game name<input type="text" maxlength="100" name="name" value="<?=e($g['name'])?>"></label>
      <label>Ticket price<input type="number" min="0.01" step="0.01" name="ticket_price" value="<?=e($g['ticket_price'])?>"></label>
      <label>Prize pool %<input type="number" min="1" max="100" step="0.01" name="payout_percent" value="<?=e($g['payout_percent'])?>"><small><?=e(rtrim(rtrim(number_format(100-(float)$g['payout_percent'],2),'0'),'.'))?>% of ticket sales remains with the Coalition.</small></label>
      <div class="tz-system-jackpot"><span>Carry-over jackpot</span><strong><?=money($g['jackpot'])?></strong><small>System managed — calculated from ticket sales and unclaimed prize tiers.</small></div>
      <div class="tz-tier-list"><span>Automatic ticket allocation</span><small><?php $parts=[];$payout=(float)$g['payout_percent'];$ticketPrice=(float)$g['ticket_price'];$coalitionPerTicket=round($ticketPrice*(1-$payout/100),2);$poolPerTicket=round($ticketPrice*$payout/100,2);$parts[]='Per ticket: '.money($poolPerTicket).' prize pool · '.money($coalitionPerTicket).' Coalition';foreach($rules as $tier=>$share){$salesShare=round($payout*((float)$share/100),2);$perTicket=round($ticketPrice*($salesShare/100),2);$parts[]=$tier.' matches = '.money($perTicket).' ('.$share.'% of prize pool)';}echo e(implode(' · ',$parts));?></small></div>
      <button class="btn small primary">Save <?=e($g['name'])?></button>
    </form>
  <?php endforeach;?>
  </div>
</section>
<?php endif;?>

<script>
(() => {
  const configs = <?=json_encode($gameConfigs,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)?>;
  const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]));

  function buildGrid(host, config, selectionInput, extraInput, initialSelection=[], statusEl=null, previewEl=null, onChange=null) {
    let selected = Array.isArray(initialSelection) ? initialSelection.map(Number).filter(Number.isFinite) : [];
    const sync = () => {
      selected = [...new Set(selected.map(Number))].sort((a,b)=>a-b);
      selectionInput.value = JSON.stringify(selected);
      extraInput.value = '{}';
      if(statusEl) {
        const complete = selected.length === config.pickCount;
        statusEl.textContent = complete ? 'Selection complete.' : `${selected.length} / ${config.pickCount} numbers selected`;
        statusEl.classList.toggle('is-complete', complete);
        statusEl.classList.toggle('is-incomplete', !complete);
      }
      if(previewEl) previewEl.innerHTML = selected.length ? selected.map(n=>`<b>${n}</b>`).join('') : '<em>None yet</em>';
      host.querySelectorAll('.tz-number').forEach(button => button.setAttribute('aria-pressed', selected.includes(Number(button.dataset.value)) ? 'true' : 'false'));
      if(onChange) onChange(selected, config);
    };
    const button = value => `<button type="button" class="tz-number ${selected.includes(Number(value))?'selected':''}" data-value="${value}" aria-label="Number ${value}" aria-pressed="${selected.includes(Number(value))?'true':'false'}"><span>${esc(value)}</span></button>`;
    host.innerHTML = `<div class="tz-number-grid">${Array.from({length:config.maxNumber},(_,i)=>button(i+1)).join('')}</div>`;
    host.onclick = event => {
      const b=event.target.closest('.tz-number'); if(!b)return;
      const value=Number(b.dataset.value);
      if(selected.includes(value)) { selected=selected.filter(v=>v!==value); b.classList.remove('selected'); }
      else if(selected.length<config.pickCount) { selected.push(value); b.classList.add('selected'); }
      sync();
    };
    sync();
    return {clear(){selected=[];host.querySelectorAll('.tz-number').forEach(b=>b.classList.remove('selected'));sync();}};
  }

  document.querySelectorAll('.tz-static-builder').forEach(wrapper => {
    const config=JSON.parse(wrapper.dataset.config||'{}');
    const initialSelection=JSON.parse(wrapper.dataset.selection||'[]');
    buildGrid(wrapper.querySelector('.tz-builder-host'),config,wrapper.querySelector('.tz-selection-input'),wrapper.querySelector('.tz-extra-input'),initialSelection);
  });

  const gameSelect=document.getElementById('tz-game-select');
  if(gameSelect){
    const drawSelect=document.getElementById('tz-draw-select'), host=document.getElementById('tz-ticket-builder');
    const selectionInput=document.getElementById('tz-selection-json'),extraInput=document.getElementById('tz-extra-json');
    const status=document.getElementById('tz-selection-status'),preview=document.getElementById('tz-selected-preview'),price=document.getElementById('tz-ticket-price');
    const register=document.getElementById('tz-register-button'), noDraw=document.getElementById('tz-no-draw');
    const help=document.getElementById('tz-builder-help'),title=document.getElementById('tz-builder-title');
    const choices=[...document.querySelectorAll('.tz-game-choice')];
    let instance=null;
    const updateSubmitState=(selected,config)=>{
      const complete = selected.length === config.pickCount;
      register.disabled = !complete || drawSelect.disabled;
      host.closest('.tz-entry-card')?.classList.toggle('is-complete', complete);
    };
    const refresh=()=>{
      const config=configs[gameSelect.value]; if(!config)return;
      choices.forEach(button=>button.classList.toggle('selected',String(button.dataset.gameId)===String(config.id)));
      [...drawSelect.options].forEach(option=>{const match=String(option.dataset.gameId)===String(config.id);option.hidden=!match;option.disabled=!match;});
      const available=[...drawSelect.options].filter(option=>!option.disabled);
      if(available.length){drawSelect.value=available[0].value;drawSelect.disabled=false;noDraw.hidden=true;}
      else{drawSelect.value='';drawSelect.disabled=true;noDraw.hidden=false;}
      price.textContent=Number(config.price).toLocaleString(undefined,{minimumFractionDigits:0,maximumFractionDigits:2})+' septims';
      title.textContent=config.name+' selection';
      help.textContent=`Choose exactly ${config.pickCount} numbers from 1 to ${config.maxNumber}.${config.drawCount>1?' This ticket is checked in both drawings.':''}`;
      instance=buildGrid(host,config,selectionInput,extraInput,[],status,preview,updateSubmitState);
    };
    choices.forEach(button=>button.addEventListener('click',()=>{gameSelect.value=button.dataset.gameId;refresh();}));
    gameSelect.addEventListener('change',refresh);
    document.getElementById('tz-clear-selection')?.addEventListener('click',()=>instance?.clear());
    refresh();
  }
})();
</script>
<?php footer_html(); ?>
