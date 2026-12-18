<?php
if (!isset($action) || !str_starts_with((string)$action, 'totalizator_')) return;

if ($action === 'totalizator_profit_withdraw') {
    require_permission('totalizator.manage');
    $amount=round((float)($_POST['amount']??0),2);
    $note=trim((string)($_POST['note']??''));
    if($amount<=0) throw new InvalidArgumentException('Withdrawal amount must be greater than zero.');
    if(mb_strlen($note)>500) throw new InvalidArgumentException('Withdrawal note is too long.');

    // Serialize withdrawals so two simultaneous requests cannot spend the same
    // available Coalition share.
    $lockName='coalition_lottery_profit_withdrawal';
    if((int)scalar('SELECT GET_LOCK(?,5)',[$lockName])!==1) throw new RuntimeException('The Lottery withdrawal ledger is busy. Please try again.');
    try {
        db()->beginTransaction();
        $summary=totalizator_financial_summary();
        $available=(float)$summary['available_to_withdraw'];
        if($amount>$available+0.001) {
            throw new RuntimeException('Only '.money($available).' is currently available to withdraw.');
        }

        // Keep the system category available in the Treasury editor on existing
        // installations that pre-date this feature.
        db()->prepare("INSERT IGNORE INTO lookup_options(option_group,label,sort_order,active,created_at) VALUES('treasury_category','Coalition Lottery Profit Withdrawal',999,1,NOW())")->execute();

        $description='Coalition Lottery profit withdrawal';
        if($note!=='') $description.=' - '.$note;
        db()->prepare('INSERT INTO treasury_transactions(type,category,amount,description,payment_status,approved_by,transaction_date,occurrence_date,automated,created_at) VALUES(?,?,?,?,?,?,?,?,0,NOW())')
            ->execute(['Expense','Coalition Lottery Profit Withdrawal',$amount,$description,'Completed',user()['id'],date('Y-m-d'),date('Y-m-d')]);
        $transactionId=(int)db()->lastInsertId();
        db()->commit();

        audit('withdraw','totalizator_profit',$transactionId,'Coalition Lottery profit withdrawal '.money($amount));
        $remaining=round($available-$amount,2);
        flash('success','Withdrew '.money($amount).' of Coalition Lottery profit. '.money($remaining).' remains available.');
    } catch(Throwable $e) {
        if(db()->inTransaction()) db()->rollBack();
        throw $e;
    } finally {
        try { scalar('SELECT RELEASE_LOCK(?)',[$lockName]); } catch(Throwable $ignored) {}
    }
    redirect('totalizator');
}

if ($action === 'totalizator_round_create') {
    require_permission('totalizator.manage');
    $drawNumber=(int)($_POST['draw_number']??0);
    if($drawNumber<1) throw new InvalidArgumentException('Draw number must be a positive number.');
    $scheduled=totalizator_normalize_datetime_local($_POST['scheduled_at']??'','Draw time');
    $closeRaw=trim((string)($_POST['sales_close_at']??''));
    $close=$closeRaw!==''?totalizator_normalize_datetime_local($closeRaw,'Sales closing time'):$scheduled;
    if(strtotime($close)>strtotime($scheduled)) throw new InvalidArgumentException('Sales must close no later than the draw time.');
    $notes=trim((string)($_POST['notes']??''));
    $games=q("SELECT * FROM totalizator_games WHERE active=1 AND code IN ('6x49','6x42','5x35') ORDER BY FIELD(code,'6x49','6x42','5x35')");
    if(!$games) throw new RuntimeException('There are no active Lottery games.');
    db()->beginTransaction();
    $stmt=db()->prepare("INSERT IGNORE INTO totalizator_draws(game_id,draw_number,scheduled_at,sales_close_at,status,created_by,notes,created_at) VALUES(?,?,?,?,'Open',?,?,NOW())");
    $created=0;
    foreach($games as $game){
        $stmt->execute([$game['id'],$drawNumber,$scheduled,$close,user()['id'],$notes]);
        $created+=$stmt->rowCount();
    }
    db()->commit();
    if(!$created) throw new RuntimeException('That draw number already exists for all active games.');
    audit('create','totalizator_round',$drawNumber,$created.' game draws opened');
    flash('success','Draw '.$drawNumber.' opened for '.$created.' Lottery game'.($created===1?'':'s').'.');
    redirect('totalizator');
}

if ($action === 'totalizator_ticket_sell') {
    require_permission('totalizator.sell');
    $drawId=(int)($_POST['draw_id']??0);
    $player=trim((string)($_POST['player_name']??''));
    $contact=trim((string)($_POST['player_contact']??''));
    $notes=trim((string)($_POST['notes']??''));
    if($player==='') throw new InvalidArgumentException('Enter the customer or character name.');
    if(mb_strlen($player)>190 || mb_strlen($contact)>190) throw new InvalidArgumentException('Customer name or contact is too long.');
    $draw=one('SELECT d.*,g.code,g.name,g.game_type,g.pick_count,g.max_number,g.draw_count,g.ticket_price,g.payout_percent,g.jackpot,g.prize_rules_json,g.active game_active FROM totalizator_draws d JOIN totalizator_games g ON g.id=d.game_id WHERE d.id=?',[$drawId]);
    if(!$draw) throw new RuntimeException('The selected draw does not exist.');
    if(!in_array((string)$draw['code'], ['6x49','6x42','5x35'], true)) throw new RuntimeException('This Lottery game is no longer offered.');
    if($draw['status']!=='Open') throw new RuntimeException('Ticket sales are closed for this draw.');
    if(!(int)$draw['game_active']) throw new RuntimeException('This game is currently disabled.');
    if(!empty($draw['sales_close_at']) && strtotime((string)$draw['sales_close_at'])<=time()) throw new RuntimeException('Ticket sales have already closed for this draw.');
    $selection=totalizator_parse_post_json((string)($_POST['selection_json']??''),'Number selection');
    $extra=totalizator_parse_post_json((string)($_POST['extra_json']??''),'Extra selection');
    $normalized=totalizator_validate_selection($draw,$selection,$extra);
    $stake=round((float)$draw['ticket_price'],2);
    if($stake<=0) throw new RuntimeException('The game ticket price is not configured.');

    db()->beginTransaction();
    $code=totalizator_ticket_code($draw,$draw);
    db()->prepare("INSERT INTO totalizator_tickets(ticket_code,draw_id,player_name,player_contact,selection_json,extra_json,stake,status,prize_amount,payout_status,sold_by,sold_at,notes) VALUES(?,?,?,?,?,?,?,'Valid',0,'None',?,NOW(),?)")
        ->execute([$code,$drawId,$player,$contact?:null,json_encode($normalized['selection']),json_encode($normalized['extra']),$stake,user()['id'],$notes?:null]);
    $ticketId=(int)db()->lastInsertId();
    db()->prepare('INSERT INTO treasury_transactions(type,category,amount,description,payment_status,approved_by,transaction_date,occurrence_date,automated,created_at) VALUES(?,?,?,?,?,?,?,?,0,NOW())')
        ->execute(['Income','Coalition Lottery Ticket Sale',$stake,'Lottery '.$draw['name'].' ticket '.$code.' - '.$player,'Completed',user()['id'],date('Y-m-d'),date('Y-m-d')]);
    $transactionId=(int)db()->lastInsertId();
    db()->prepare('UPDATE totalizator_tickets SET treasury_transaction_id=? WHERE id=?')->execute([$transactionId,$ticketId]);
    db()->commit();
    audit('sell','totalizator_ticket',$ticketId,$code.' · '.$draw['name'].' · draw '.$draw['draw_number']);
    flash('success','Ticket '.$code.' registered for '.$player.' - '.money($stake).'.');
    redirect('totalizator');
}

if ($action === 'totalizator_ticket_void') {
    require_permission('totalizator.sell');
    $ticketId=(int)($_POST['ticket_id']??0);
    $ticket=one('SELECT t.*,d.status draw_status,d.sales_close_at FROM totalizator_tickets t JOIN totalizator_draws d ON d.id=t.draw_id WHERE t.id=?',[$ticketId]);
    if(!$ticket) throw new RuntimeException('Ticket not found.');
    if($ticket['status']!=='Valid') throw new RuntimeException('Only valid tickets can be voided.');
    if(in_array($ticket['draw_status'],['Settled','Cancelled'],true)) throw new RuntimeException('This draw is already final and the ticket cannot be voided.');
    if(!can('totalizator.manage')) {
        if((int)$ticket['sold_by']!==(int)user()['id']) throw new RuntimeException('Clerks may only void tickets they registered themselves.');
        if($ticket['draw_status']!=='Open' || (!empty($ticket['sales_close_at']) && strtotime((string)$ticket['sales_close_at'])<=time())) throw new RuntimeException('Only a Lottery manager can correct tickets after sales close.');
    }
    db()->beginTransaction();
    db()->prepare("UPDATE totalizator_tickets SET status='Void',prize_amount=0,payout_status='None' WHERE id=?")->execute([$ticketId]);
    if(!empty($ticket['treasury_transaction_id'])) db()->prepare("UPDATE treasury_transactions SET payment_status='Cancelled' WHERE id=?")->execute([$ticket['treasury_transaction_id']]);
    db()->commit();
    audit('void','totalizator_ticket',$ticketId,$ticket['ticket_code']);
    flash('success','Ticket '.$ticket['ticket_code'].' was voided and its Treasury sale was cancelled.');
    redirect('totalizator');
}

if ($action === 'totalizator_draw_auto_run') {
    require_permission('totalizator.manage');
    $drawId=(int)($_POST['draw_id']??0);
    if($drawId<1) throw new InvalidArgumentException('Draw not found.');
    $result=totalizator_run_automatic_draw($drawId,(int)user()['id'],true);
    if(!empty($result['already_settled'])) flash('success','This draw was already settled.');
    else flash('success','Automatic draw completed securely. '.($result['winners']??0).' winning ticket'.(($result['winners']??0)===1?'':'s').' · jackpot carried forward '.money($result['jackpot_after']??0).'.');
    redirect('totalizator');
}

if ($action === 'totalizator_draw_result_save') {
    require_permission('totalizator.manage');
    $drawId=(int)($_POST['draw_id']??0);
    $draw=one('SELECT d.*,g.code,g.name,g.game_type,g.pick_count,g.max_number,g.draw_count,g.ticket_price,g.payout_percent,g.jackpot,g.prize_rules_json FROM totalizator_draws d JOIN totalizator_games g ON g.id=d.game_id WHERE d.id=?',[$drawId]);
    if(!$draw) throw new RuntimeException('Draw not found.');
    if(in_array($draw['status'],['Settled','Cancelled'],true)) throw new RuntimeException('This draw is already final.');
    if(strtotime((string)$draw['scheduled_at'])>time()) throw new RuntimeException('Winning numbers cannot be entered before the official draw time.');
    $selection1=totalizator_parse_post_json((string)($_POST['result1_json']??''),'Winning numbers');
    $extra1=totalizator_parse_post_json((string)($_POST['extra1_json']??''),'Winning extra selection');
    $norm1=totalizator_validate_selection($draw,$selection1,$extra1);
    $selection2=[];$extra2=[];
    if((int)$draw['draw_count']>1){
        $selection2=totalizator_parse_post_json((string)($_POST['result2_json']??''),'Second winning numbers');
        $extra2=totalizator_parse_post_json((string)($_POST['extra2_json']??''),'Second winning extra selection');
        $norm2=totalizator_validate_selection($draw,$selection2,$extra2);
        $selection2=$norm2['selection'];$extra2=$norm2['extra'];
    }
    db()->prepare("UPDATE totalizator_draws SET winning_numbers_json=?,winning_extra_json=?,winning_numbers_2_json=?,winning_extra_2_json=?,status='Closed' WHERE id=?")
        ->execute([json_encode($norm1['selection']),json_encode($norm1['extra']),$selection2?json_encode($selection2):null,$extra2?json_encode($extra2):null,$drawId]);
    audit('result','totalizator_draw',$drawId,$draw['name'].' draw '.$draw['draw_number']);
    flash('success','Winning result saved. Sales are now closed for '.$draw['name'].' draw '.$draw['draw_number'].'.');
    redirect('totalizator');
}

if ($action === 'totalizator_draw_settle') {
    require_permission('totalizator.manage');
    $drawId=(int)($_POST['draw_id']??0);
    $result=totalizator_settle_draw($drawId,(int)user()['id']);
    audit('settle','totalizator_draw',$drawId,'Gross '.money($result['gross']).'; winners '.$result['winners'].'; jackpot after '.money($result['jackpot_after']));
    flash('success','Draw settled. '.$result['winners'].' winning ticket'.($result['winners']===1?'':'s').' - new jackpot '.money($result['jackpot_after']).'.');
    redirect('totalizator');
}

if ($action === 'totalizator_ticket_pay') {
    require_permission('totalizator.payout');
    $ticketId=(int)($_POST['ticket_id']??0);
    db()->beginTransaction();
    $ticket=one("SELECT t.*,d.draw_number,d.status draw_status,g.name game_name FROM totalizator_tickets t JOIN totalizator_draws d ON d.id=t.draw_id JOIN totalizator_games g ON g.id=d.game_id WHERE t.id=? FOR UPDATE",[$ticketId]);
    if(!$ticket) throw new RuntimeException('Winning ticket not found.');
    if($ticket['draw_status']!=='Settled' || $ticket['status']!=='Valid') throw new RuntimeException('This ticket is not eligible for payout.');
    if($ticket['payout_status']!=='Unpaid' || (float)$ticket['prize_amount']<=0) throw new RuntimeException('This prize is not waiting for payment.');
    db()->prepare('INSERT INTO treasury_transactions(type,category,amount,description,payment_status,approved_by,transaction_date,occurrence_date,automated,created_at) VALUES(?,?,?,?,?,?,?,?,0,NOW())')
        ->execute(['Expense','Coalition Lottery Prize Payout',(float)$ticket['prize_amount'],'Coalition Lottery prize '.$ticket['ticket_code'].' - '.$ticket['player_name'],'Completed',user()['id'],date('Y-m-d'),date('Y-m-d')]);
    $transactionId=(int)db()->lastInsertId();
    db()->prepare("UPDATE totalizator_tickets SET payout_status='Paid',payout_transaction_id=? WHERE id=?")->execute([$transactionId,$ticketId]);
    db()->commit();
    audit('pay','totalizator_ticket',$ticketId,'Prize '.money($ticket['prize_amount']).' · Treasury '.$transactionId);
    flash('success','Paid '.money($ticket['prize_amount']).' to '.$ticket['player_name'].' for '.$ticket['ticket_code'].'.');
    redirect('totalizator');
}

if ($action === 'totalizator_draw_update') {
    require_permission('totalizator.manage');
    $drawId=(int)($_POST['draw_id']??0);
    $draw=one('SELECT d.*,g.name game_name,(SELECT COUNT(*) FROM totalizator_tickets t WHERE t.draw_id=d.id) ticket_count FROM totalizator_draws d JOIN totalizator_games g ON g.id=d.game_id WHERE d.id=?',[$drawId]);
    if(!$draw) throw new RuntimeException('Draw not found.');
    if(in_array($draw['status'],['Settled','Cancelled'],true)) throw new RuntimeException('A final draw can no longer be edited.');
    $drawNumber=(int)($_POST['draw_number']??$draw['draw_number']);
    if($drawNumber<1) throw new InvalidArgumentException('Draw number must be positive.');
    if((int)$draw['ticket_count']>0 && $drawNumber!==(int)$draw['draw_number']) throw new RuntimeException('The draw number cannot be changed after tickets have been sold.');
    $scheduled=totalizator_normalize_datetime_local($_POST['scheduled_at']??'','Draw time');
    $closeRaw=trim((string)($_POST['sales_close_at']??''));
    $close=$closeRaw!==''?totalizator_normalize_datetime_local($closeRaw,'Sales closing time'):$scheduled;
    if(strtotime($close)>strtotime($scheduled)) throw new InvalidArgumentException('Sales must close no later than the draw time.');
    $notes=trim((string)($_POST['notes']??''));
    $duplicate=(int)scalar('SELECT COUNT(*) FROM totalizator_draws WHERE game_id=? AND draw_number=? AND id<>?',[(int)$draw['game_id'],$drawNumber,$drawId]);
    if($duplicate) throw new RuntimeException('That draw number already exists for this game.');
    db()->prepare('UPDATE totalizator_draws SET draw_number=?,scheduled_at=?,sales_close_at=?,notes=? WHERE id=?')->execute([$drawNumber,$scheduled,$close,$notes?:null,$drawId]);
    audit('update','totalizator_draw',$drawId,$draw['game_name'].' draw '.$drawNumber.' schedule/details');
    flash('success',$draw['game_name'].' draw '.$drawNumber.' was updated.');
    redirect('totalizator');
}

if ($action === 'totalizator_draw_delete') {
    require_permission('totalizator.manage');
    $drawId=(int)($_POST['draw_id']??0);
    $draw=one('SELECT d.*,g.name game_name,(SELECT COUNT(*) FROM totalizator_tickets t WHERE t.draw_id=d.id) ticket_count FROM totalizator_draws d JOIN totalizator_games g ON g.id=d.game_id WHERE d.id=?',[$drawId]);
    if(!$draw) throw new RuntimeException('Draw not found.');
    if($draw['status']==='Settled') throw new RuntimeException('A settled draw cannot be deleted.');
    if((int)$draw['ticket_count']>0 && $draw['status']!=='Cancelled') {
        throw new RuntimeException('This draw has ticket history. Cancel it first, then it can be permanently deleted.');
    }

    $pdo=db();
    $pdo->beginTransaction();
    try {
        // A cancelled draw is considered an erroneous/abandoned draw. Remove its
        // voided tickets and the cancelled ticket-sale Treasury noise with it.
        if($draw['status']==='Cancelled') {
            $saleTx=q("SELECT DISTINCT treasury_transaction_id id FROM totalizator_tickets WHERE draw_id=? AND treasury_transaction_id IS NOT NULL",[$drawId]);
            $payoutTx=q("SELECT DISTINCT payout_transaction_id id FROM totalizator_tickets WHERE draw_id=? AND payout_transaction_id IS NOT NULL",[$drawId]);

            $pdo->prepare('DELETE FROM totalizator_tickets WHERE draw_id=?')->execute([$drawId]);

            $deleteCancelledTx=$pdo->prepare("DELETE FROM treasury_transactions WHERE id=? AND payment_status='Cancelled' AND category IN ('Coalition Lottery Ticket Sale','Coalition Lottery Prize Payout')");
            foreach(array_merge($saleTx,$payoutTx) as $row) {
                if(!empty($row['id'])) $deleteCancelledTx->execute([(int)$row['id']]);
            }
        }

        $pdo->prepare('DELETE FROM totalizator_draws WHERE id=?')->execute([$drawId]);
        $pdo->commit();
    } catch(Throwable $e) {
        if($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    audit('delete','totalizator_draw',$drawId,$draw['game_name'].' draw '.$draw['draw_number'].' permanently deleted'.($draw['status']==='Cancelled'?' after cancellation':' before ticket sales'));
    flash('success','The '.$draw['game_name'].' draw '.$draw['draw_number'].' was permanently deleted.');
    redirect('totalizator');
}

if ($action === 'totalizator_game_update') {
    require_permission('totalizator.manage');
    $gameId=(int)($_POST['game_id']??0);
    $game=one('SELECT * FROM totalizator_games WHERE id=?',[$gameId]);
    if(!$game) throw new RuntimeException('Game not found.');
    if(!in_array((string)$game['code'], ['6x49','6x42','5x35'], true)) throw new RuntimeException('This Lottery game is no longer offered.');
    $name=trim((string)($_POST['name']??$game['name']));
    if($name==='' || mb_strlen($name)>100) throw new InvalidArgumentException('Game name must be between 1 and 100 characters.');
    $price=round((float)($_POST['ticket_price']??0),2);
    $payout=round((float)($_POST['payout_percent']??0),2);
    if($price<=0) throw new InvalidArgumentException('Ticket price must be greater than zero.');
    if($payout<=0 || $payout>100) throw new InvalidArgumentException('Prize-pool percentage must be between 0 and 100.');
    $active=!empty($_POST['active'])?1:0;
    // Jackpot is system-managed from ticket sales and carry-over. Managers do
    // not manually overwrite it through ordinary game settings.
    db()->prepare('UPDATE totalizator_games SET name=?,ticket_price=?,payout_percent=?,active=?,updated_at=NOW() WHERE id=?')->execute([$name,$price,$payout,$active,$gameId]);
    audit('update','totalizator_game',$gameId,$name.' settings');
    flash('success',$name.' settings updated.');
    redirect('totalizator');
}

if ($action === 'totalizator_draw_cancel') {
    require_permission('totalizator.manage');
    $drawId=(int)($_POST['draw_id']??0);
    $draw=one('SELECT d.*,g.name game_name FROM totalizator_draws d JOIN totalizator_games g ON g.id=d.game_id WHERE d.id=?',[$drawId]);
    if(!$draw) throw new RuntimeException('Draw not found.');
    if($draw['status']==='Settled') throw new RuntimeException('A settled draw cannot be cancelled.');
    db()->beginTransaction();
    $txIds=q("SELECT treasury_transaction_id FROM totalizator_tickets WHERE draw_id=? AND treasury_transaction_id IS NOT NULL AND status='Valid'",[$drawId]);
    foreach($txIds as $row) db()->prepare("UPDATE treasury_transactions SET payment_status='Cancelled' WHERE id=?")->execute([$row['treasury_transaction_id']]);
    db()->prepare("UPDATE totalizator_tickets SET status='Void',prize_amount=0,payout_status='None' WHERE draw_id=? AND status='Valid'")->execute([$drawId]);
    db()->prepare("UPDATE totalizator_draws SET status='Cancelled' WHERE id=?")->execute([$drawId]);
    db()->commit();
    audit('cancel','totalizator_draw',$drawId,$draw['game_name'].' draw '.$draw['draw_number']);
    flash('success','The draw was cancelled and all valid ticket sales were cancelled in Treasury.');
    redirect('totalizator');
}

throw new RuntimeException('Unknown Lottery action.');
