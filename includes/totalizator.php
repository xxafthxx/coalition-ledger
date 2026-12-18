<?php
/**
 * Coalition Lottery helpers.
 * Loaded by bootstrap.php after the core Ledger helpers have been defined.
 */

function totalizator_game_defaults(): array {
    // Price ladder mirrors the relative positioning of Bulgaria's Toto 2 games,
    // scaled for the Coalition economy: 6/49 premium, 6/42 mid-tier, 5/35 entry-level.
    return [
        [
            'code'=>'6x49','name'=>'6 / 49','game_type'=>'numbers','pick_count'=>6,'max_number'=>49,'draw_count'=>1,
            'ticket_price'=>100.00,'payout_percent'=>70.00,
            'prize_rules'=>['6'=>50,'5'=>22,'4'=>18,'3'=>10],
        ],
        [
            'code'=>'6x42','name'=>'6 / 42','game_type'=>'numbers','pick_count'=>6,'max_number'=>42,'draw_count'=>1,
            'ticket_price'=>90.00,'payout_percent'=>70.00,
            'prize_rules'=>['6'=>48,'5'=>24,'4'=>18,'3'=>10],
        ],
        [
            'code'=>'5x35','name'=>'5 / 35','game_type'=>'numbers','pick_count'=>5,'max_number'=>35,'draw_count'=>2,
            'ticket_price'=>70.00,'payout_percent'=>70.00,
            'prize_rules'=>['5'=>46,'4'=>34,'3'=>20],
        ],
    ];
}

function ensure_totalizator_schema(): void {
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS totalizator_games (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        code VARCHAR(30) NOT NULL,
        name VARCHAR(100) NOT NULL,
        game_type VARCHAR(30) NOT NULL DEFAULT 'numbers',
        pick_count INT UNSIGNED NOT NULL DEFAULT 0,
        max_number INT UNSIGNED NOT NULL DEFAULT 0,
        draw_count INT UNSIGNED NOT NULL DEFAULT 1,
        ticket_price DECIMAL(14,2) NOT NULL DEFAULT 100,
        payout_percent DECIMAL(5,2) NOT NULL DEFAULT 70,
        jackpot DECIMAL(14,2) NOT NULL DEFAULT 0,
        prize_rules_json LONGTEXT NOT NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_totalizator_game_code (code)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS totalizator_draws (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        game_id INT UNSIGNED NOT NULL,
        draw_number INT UNSIGNED NOT NULL,
        scheduled_at DATETIME NOT NULL,
        sales_close_at DATETIME NULL,
        status VARCHAR(30) NOT NULL DEFAULT 'Open',
        winning_numbers_json LONGTEXT NULL,
        winning_extra_json LONGTEXT NULL,
        winning_numbers_2_json LONGTEXT NULL,
        winning_extra_2_json LONGTEXT NULL,
        gross_sales DECIMAL(14,2) NOT NULL DEFAULT 0,
        prize_pool DECIMAL(14,2) NOT NULL DEFAULT 0,
        jackpot_before DECIMAL(14,2) NOT NULL DEFAULT 0,
        jackpot_after DECIMAL(14,2) NOT NULL DEFAULT 0,
        settled_at DATETIME NULL,
        settled_by INT UNSIGNED NULL,
        created_by INT UNSIGNED NULL,
        notes TEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_totalizator_game_draw (game_id, draw_number),
        KEY idx_totalizator_draw_status (status, scheduled_at),
        CONSTRAINT fk_totalizator_draw_game FOREIGN KEY (game_id) REFERENCES totalizator_games(id),
        CONSTRAINT fk_totalizator_draw_settled_by FOREIGN KEY (settled_by) REFERENCES users(id) ON DELETE SET NULL,
        CONSTRAINT fk_totalizator_draw_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS totalizator_tickets (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        ticket_code VARCHAR(80) NOT NULL,
        draw_id INT UNSIGNED NOT NULL,
        player_name VARCHAR(190) NOT NULL,
        player_contact VARCHAR(190) NULL,
        selection_json LONGTEXT NOT NULL,
        extra_json LONGTEXT NULL,
        stake DECIMAL(14,2) NOT NULL,
        status VARCHAR(30) NOT NULL DEFAULT 'Valid',
        prize_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
        payout_status VARCHAR(30) NOT NULL DEFAULT 'None',
        match_summary LONGTEXT NULL,
        treasury_transaction_id INT UNSIGNED NULL,
        payout_transaction_id INT UNSIGNED NULL,
        sold_by INT UNSIGNED NULL,
        sold_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        notes TEXT NULL,
        UNIQUE KEY uq_totalizator_ticket_code (ticket_code),
        KEY idx_totalizator_ticket_draw (draw_id, status),
        KEY idx_totalizator_ticket_payout (payout_status, prize_amount),
        CONSTRAINT fk_totalizator_ticket_draw FOREIGN KEY (draw_id) REFERENCES totalizator_draws(id),
        CONSTRAINT fk_totalizator_ticket_sold_by FOREIGN KEY (sold_by) REFERENCES users(id) ON DELETE SET NULL,
        CONSTRAINT fk_totalizator_ticket_sale_tx FOREIGN KEY (treasury_transaction_id) REFERENCES treasury_transactions(id) ON DELETE SET NULL,
        CONSTRAINT fk_totalizator_ticket_payout_tx FOREIGN KEY (payout_transaction_id) REFERENCES treasury_transactions(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $insert = $pdo->prepare('INSERT IGNORE INTO totalizator_games(code,name,game_type,pick_count,max_number,draw_count,ticket_price,payout_percent,jackpot,prize_rules_json,active,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,0,?,1,NOW(),NOW())');
    foreach (totalizator_game_defaults() as $game) {
        $insert->execute([
            $game['code'],$game['name'],$game['game_type'],$game['pick_count'],$game['max_number'],$game['draw_count'],
            $game['ticket_price'],$game['payout_percent'],json_encode($game['prize_rules'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        ]);
    }

    // v2: keep only the three number games in the live Lottery and apply the
    // requested Coalition price ladder once. Legacy Zodiac/Birthday rows are kept
    // only for referential integrity if an old ticket ever pointed at them.
    $pricingVersion = '';
    try {
        $pricingVersion = (string)(scalar("SELECT meta_value FROM app_meta WHERE meta_key='totalizator_catalog_version' LIMIT 1") ?: '');
    } catch (Throwable $ignored) {
        $pricingVersion = '';
    }
    if ($pricingVersion !== 'v2-number-games') {
        $update=$pdo->prepare('UPDATE totalizator_games SET name=?,game_type=?,pick_count=?,max_number=?,draw_count=?,ticket_price=?,payout_percent=?,prize_rules_json=?,active=1,updated_at=NOW() WHERE code=?');
        foreach (totalizator_game_defaults() as $game) {
            $update->execute([
                $game['name'],$game['game_type'],$game['pick_count'],$game['max_number'],$game['draw_count'],
                $game['ticket_price'],$game['payout_percent'],json_encode($game['prize_rules'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$game['code'],
            ]);
        }
        $pdo->exec("UPDATE totalizator_games SET active=0,updated_at=NOW() WHERE code IN ('zodiac','birthday')");
        $pdo->prepare("INSERT INTO app_meta(meta_key,meta_value) VALUES('totalizator_catalog_version','v2-number-games') ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value)")->execute();
    }
}

function totalizator_zodiac_labels(): array {
    return [
        1=>'Aries',2=>'Taurus',3=>'Gemini',4=>'Cancer',5=>'Leo',6=>'Virgo',
        7=>'Libra',8=>'Scorpio',9=>'Sagittarius',10=>'Capricorn',11=>'Aquarius',12=>'Pisces',
    ];
}

function totalizator_decode_json(?string $json): array {
    if ($json === null || trim($json) === '') return [];
    $data = json_decode($json, true);
    return is_array($data) ? $data : [];
}

function totalizator_prize_rules(array $game): array {
    $rules = totalizator_decode_json((string)($game['prize_rules_json'] ?? ''));
    $clean = [];
    foreach ($rules as $key=>$share) {
        $share = (float)$share;
        if ($share > 0) $clean[(string)$key] = $share;
    }
    return $clean;
}



/**
 * Lifetime Lottery cash that belongs to the Coalition.
 * Settled draws use their stored settlement figures so later game-setting
 * changes cannot rewrite historical profit. Open/closed draws use the live
 * payout percentage that will be applied when they settle.
 */
function totalizator_financial_summary(): array {
    $settled=one("SELECT
            COALESCE(SUM(d.gross_sales),0) gross,
            COALESCE(SUM(d.prize_pool),0) player_allocation,
            COALESCE(SUM(d.gross_sales-d.prize_pool),0) coalition_earned
        FROM totalizator_draws d
        JOIN totalizator_games g ON g.id=d.game_id
        WHERE d.status='Settled' AND g.code IN ('6x49','6x42','5x35')");

    $unsettled=one("SELECT
            COALESCE(SUM(t.stake),0) gross,
            COALESCE(SUM(t.stake*(g.payout_percent/100)),0) player_allocation,
            COALESCE(SUM(t.stake*(1-(g.payout_percent/100))),0) coalition_earned
        FROM totalizator_tickets t
        JOIN totalizator_draws d ON d.id=t.draw_id
        JOIN totalizator_games g ON g.id=d.game_id
        WHERE t.status='Valid'
          AND d.status IN ('Open','Closed')
          AND g.code IN ('6x49','6x42','5x35')");

    $withdrawn=(float)scalar("SELECT COALESCE(SUM(amount),0)
        FROM treasury_transactions
        WHERE type='Expense'
          AND category='Coalition Lottery Profit Withdrawal'
          AND payment_status='Completed'");

    $gross=round((float)($settled['gross']??0)+(float)($unsettled['gross']??0),2);
    $playerAllocation=round((float)($settled['player_allocation']??0)+(float)($unsettled['player_allocation']??0),2);
    $earned=round((float)($settled['coalition_earned']??0)+(float)($unsettled['coalition_earned']??0),2);
    $withdrawn=round(max(0.0,$withdrawn),2);
    $balance=round($earned-$withdrawn,2);

    return [
        'gross_sales'=>$gross,
        'player_allocation'=>$playerAllocation,
        'coalition_earned'=>$earned,
        'withdrawn'=>$withdrawn,
        'balance'=>$balance,
        'available_to_withdraw'=>max(0.0,$balance),
    ];
}

/**
 * Calculate the live economics for a draw from actual valid ticket sales.
 * The stored game jackpot is carry-over from earlier draws; the projected
 * jackpot adds this draw's top-tier allocation as tickets are sold.
 */
function totalizator_draw_economics(array $draw, ?float $gross=null): array {
    if ($gross === null) {
        if (empty($draw['id'])) $gross=0.0;
        else $gross=(float)scalar("SELECT COALESCE(SUM(stake),0) FROM totalizator_tickets WHERE draw_id=? AND status='Valid'",[(int)$draw['id']]);
    }
    $gross=round(max(0.0,(float)$gross),2);
    $payoutPercent=max(0.0,min(100.0,(float)($draw['payout_percent']??70)));
    $pool=round($gross*($payoutPercent/100),2);
    $coalition=round($gross-$pool,2);
    $rules=totalizator_prize_rules($draw);
    $topTier=$rules?(string)array_key_first($rules):'';
    $topShare=$topTier!==''?(float)($rules[$topTier]??0):0.0;
    $jackpotContribution=round($pool*($topShare/100),2);
    $carryover=round(max(0.0,(float)($draw['jackpot']??0)),2);
    $projectedJackpot=round($carryover+$jackpotContribution,2);
    $tiers=[];
    foreach($rules as $tier=>$share){
        $amount=round($pool*((float)$share/100),2);
        if((string)$tier===$topTier) $amount=round($amount+$carryover,2);
        $tiers[(string)$tier]=['share'=>(float)$share,'amount'=>$amount];
    }
    return [
        'gross'=>$gross,
        'payout_percent'=>$payoutPercent,
        'prize_pool'=>$pool,
        'coalition_share'=>$coalition,
        'coalition_percent'=>round(100-$payoutPercent,2),
        'carryover'=>$carryover,
        'top_tier'=>$topTier,
        'top_tier_share'=>$topShare,
        'jackpot_contribution'=>$jackpotContribution,
        'projected_jackpot'=>$projectedJackpot,
        'tiers'=>$tiers,
    ];
}

/** Generate a cryptographically secure, unique number combination. */
function totalizator_generate_winning_numbers(int $pickCount, int $maxNumber): array {
    if($pickCount<1 || $maxNumber<1 || $pickCount>$maxNumber) throw new InvalidArgumentException('Invalid Lottery number range.');
    $pool=range(1,$maxNumber);
    // Partial Fisher-Yates shuffle using PHP's CSPRNG.
    for($i=0;$i<$pickCount;$i++){
        $j=random_int($i,$maxNumber-1);
        [$pool[$i],$pool[$j]]=[$pool[$j],$pool[$i]];
    }
    $result=array_slice($pool,0,$pickCount);
    sort($result,SORT_NUMERIC);
    return $result;
}

function totalizator_generate_draw_results(array $draw): array {
    $results=[];
    $count=max(1,(int)($draw['draw_count']??1));
    for($i=1;$i<=$count;$i++){
        $results[]=[
            'draw'=>$i,
            'selection'=>totalizator_generate_winning_numbers((int)$draw['pick_count'],(int)$draw['max_number']),
            'extra'=>[],
        ];
    }
    return $results;
}

/**
 * Generate official winning numbers and settle a draw. Normally this is called
 * automatically once scheduled_at is reached. Managers may force it after the
 * sales-closing time as a recovery/manual-run option.
 */
function totalizator_run_automatic_draw(int $drawId, ?int $userId=null, bool $force=false): array {
    $pdo=db();
    $generated=false;
    $draw=null;
    $pdo->beginTransaction();
    try{
        $draw=one("SELECT d.*,g.code,g.name,g.game_type,g.pick_count,g.max_number,g.draw_count,g.ticket_price,g.payout_percent,g.jackpot,g.prize_rules_json,g.active game_active FROM totalizator_draws d JOIN totalizator_games g ON g.id=d.game_id WHERE d.id=? FOR UPDATE",[$drawId]);
        if(!$draw) throw new RuntimeException('Lottery draw not found.');
        if($draw['status']==='Settled'){
            $pdo->commit();
            return ['already_settled'=>true,'draw_id'=>$drawId];
        }
        if($draw['status']==='Cancelled') throw new RuntimeException('A cancelled draw cannot be run.');
        if(!(int)$draw['game_active']) throw new RuntimeException('This Lottery game is disabled.');

        $now=time();
        $scheduled=strtotime((string)$draw['scheduled_at']);
        $closeAt=strtotime((string)($draw['sales_close_at']?:$draw['scheduled_at']));
        if(!$force && $scheduled>$now){
            $pdo->commit();
            return ['not_due'=>true,'draw_id'=>$drawId];
        }
        if($force && $scheduled>$now) throw new RuntimeException('The official draw time has not been reached yet.');
        if($closeAt>$now) throw new RuntimeException('Ticket sales are still open.');

        $existing=totalizator_draw_results($draw);
        if(count($existing)!==(int)$draw['draw_count']){
            $results=totalizator_generate_draw_results($draw);
            $first=$results[0]??null;
            $second=$results[1]??null;
            $pdo->prepare("UPDATE totalizator_draws SET winning_numbers_json=?,winning_extra_json=?,winning_numbers_2_json=?,winning_extra_2_json=?,status='Closed' WHERE id=?")
                ->execute([
                    $first?json_encode($first['selection']):null,
                    $first?json_encode($first['extra']):null,
                    $second?json_encode($second['selection']):null,
                    $second?json_encode($second['extra']):null,
                    $drawId,
                ]);
            $generated=true;
        } elseif($draw['status']==='Open') {
            $pdo->prepare("UPDATE totalizator_draws SET status='Closed' WHERE id=?")->execute([$drawId]);
        }
        $pdo->commit();
    }catch(Throwable $e){
        if($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    try{
        $settled=totalizator_settle_draw($drawId,$userId);
    }catch(RuntimeException $e){
        // A parallel request may have settled it while this request was waiting.
        if(stripos($e->getMessage(),'already been settled')!==false) return ['already_settled'=>true,'draw_id'=>$drawId];
        throw $e;
    }
    audit($generated?'auto_draw':'auto_settle','totalizator_draw',$drawId,($draw['name']??'Lottery').' draw '.($draw['draw_number']??$drawId).' · secure automatic result');
    return ['generated'=>$generated,'draw_id'=>$drawId]+$settled;
}

/** Process all due active draws. Safe to call from public polling requests. */
function totalizator_process_due_draws(int $limit=12): array {
    $ids=q("SELECT d.id FROM totalizator_draws d JOIN totalizator_games g ON g.id=d.game_id WHERE g.active=1 AND g.code IN ('6x49','6x42','5x35') AND d.status IN ('Open','Closed') AND d.scheduled_at<=NOW() ORDER BY d.scheduled_at,d.id LIMIT ".max(1,min(50,$limit)));
    $processed=[];
    foreach($ids as $row){
        try{
            $result=totalizator_run_automatic_draw((int)$row['id'],null,false);
            if(empty($result['not_due'])) $processed[]=$result;
        }catch(Throwable $e){
            // Keep the public endpoint available; managers can see/recover any
            // exceptional draw from Draw Control.
            error_log('Automatic Lottery draw '.$row['id'].' failed: '.$e->getMessage());
        }
    }
    return $processed;
}

function totalizator_normalize_numbers(array $numbers, int $pickCount, int $maxNumber): array {
    $values=[];
    foreach ($numbers as $number) {
        if (!is_numeric($number)) continue;
        $number=(int)$number;
        if ($number < 1 || $number > $maxNumber) continue;
        $values[$number]=$number;
    }
    ksort($values, SORT_NUMERIC);
    $values=array_values($values);
    if (count($values) !== $pickCount) throw new InvalidArgumentException('Select exactly '.$pickCount.' different numbers.');
    return $values;
}

function totalizator_validate_selection(array $game, array $selection, array $extra=[]): array {
    $type=(string)$game['game_type'];
    if ($type === 'birthday') {
        $year=(int)($extra['year'] ?? -1);
        $month=(int)($extra['month'] ?? 0);
        $day=(int)($extra['day'] ?? 0);
        $weekday=(int)($extra['weekday'] ?? 0);
        if ($year < 0 || $year > 99) throw new InvalidArgumentException('Birthday year must be from 00 to 99.');
        if ($month < 1 || $month > 12) throw new InvalidArgumentException('Select a valid month.');
        if ($weekday < 1 || $weekday > 7) throw new InvalidArgumentException('Select a weekday from 1 to 7.');
        if (!checkdate($month,$day,2000+$year)) throw new InvalidArgumentException('The selected Birthday date is not valid.');
        return ['selection'=>[], 'extra'=>['year'=>$year,'month'=>$month,'day'=>$day,'weekday'=>$weekday]];
    }

    $numbers=totalizator_normalize_numbers($selection,(int)$game['pick_count'],(int)$game['max_number']);
    if ($type === 'zodiac') {
        $zodiac=(int)($extra['zodiac'] ?? 0);
        if ($zodiac < 1 || $zodiac > 12) throw new InvalidArgumentException('Select one zodiac sign.');
        return ['selection'=>$numbers,'extra'=>['zodiac'=>$zodiac]];
    }
    return ['selection'=>$numbers,'extra'=>[]];
}

function totalizator_ticket_code(array $draw, array $game): string {
    $prefix='TZ-'.strtoupper((string)$game['code']).'-'.(int)$draw['draw_number'].'-';
    for($i=0;$i<8;$i++){
        $code=$prefix.strtoupper(bin2hex(random_bytes(3)));
        if(!(int)scalar('SELECT COUNT(*) FROM totalizator_tickets WHERE ticket_code=?',[$code])) return $code;
    }
    return $prefix.strtoupper(bin2hex(random_bytes(5)));
}

function totalizator_match_tier(array $game, array $selection, array $extra, array $winningSelection, array $winningExtra): ?array {
    $type=(string)$game['game_type'];
    $rules=totalizator_prize_rules($game);
    if ($type === 'birthday') {
        $fields=['year','month','day','weekday'];
        foreach($fields as $field) if((int)($extra[$field]??-999)!==(int)($winningExtra[$field]??-998)) return null;
        return isset($rules['FULL']) ? ['tier'=>'FULL','matches'=>4,'extra_match'=>true] : null;
    }

    $matches=count(array_intersect(array_map('intval',$selection),array_map('intval',$winningSelection)));
    if ($type === 'zodiac') {
        $zodiacMatch=(int)($extra['zodiac']??0)===(int)($winningExtra['zodiac']??-1);
        $candidate=$matches.($zodiacMatch?'+Z':'');
        if(isset($rules[$candidate])) return ['tier'=>$candidate,'matches'=>$matches,'extra_match'=>$zodiacMatch];
        $plain=(string)$matches;
        if(isset($rules[$plain])) return ['tier'=>$plain,'matches'=>$matches,'extra_match'=>$zodiacMatch];
        return null;
    }
    $tier=(string)$matches;
    return isset($rules[$tier]) ? ['tier'=>$tier,'matches'=>$matches,'extra_match'=>false] : null;
}

function totalizator_draw_results(array $draw): array {
    $results=[];
    $first=totalizator_decode_json($draw['winning_numbers_json'] ?? null);
    $firstExtra=totalizator_decode_json($draw['winning_extra_json'] ?? null);
    if($first || $firstExtra) $results[]=['draw'=>1,'selection'=>$first,'extra'=>$firstExtra];
    $second=totalizator_decode_json($draw['winning_numbers_2_json'] ?? null);
    $secondExtra=totalizator_decode_json($draw['winning_extra_2_json'] ?? null);
    if($second || $secondExtra) $results[]=['draw'=>2,'selection'=>$second,'extra'=>$secondExtra];
    return $results;
}

function totalizator_settle_draw(int $drawId, ?int $userId=null): array {
    $pdo=db();
    $pdo->beginTransaction();
    try {
        $draw=one('SELECT d.*,g.code,g.name,g.game_type,g.pick_count,g.max_number,g.draw_count,g.ticket_price,g.payout_percent,g.jackpot,g.prize_rules_json FROM totalizator_draws d JOIN totalizator_games g ON g.id=d.game_id WHERE d.id=? FOR UPDATE',[$drawId]);
        if(!$draw) throw new RuntimeException('Lottery draw not found.');
        if($draw['status']==='Settled') throw new RuntimeException('This draw has already been settled.');
        if($draw['status']==='Cancelled') throw new RuntimeException('A cancelled draw cannot be settled.');
        $results=totalizator_draw_results($draw);
        if(count($results)!==(int)$draw['draw_count']) throw new RuntimeException('Enter every winning combination before settling this draw.');
        foreach($results as $result) totalizator_validate_selection($draw,$result['selection'],$result['extra']);

        $tickets=q("SELECT * FROM totalizator_tickets WHERE draw_id=? AND status='Valid' ORDER BY id FOR UPDATE",[$drawId]);
        $gross=0.0;
        foreach($tickets as $ticket) $gross+=(float)$ticket['stake'];
        $pool=round($gross*((float)$draw['payout_percent']/100),2);
        $rules=totalizator_prize_rules($draw);
        if(!$rules) throw new RuntimeException('This game does not have prize rules.');
        $topTier=(string)array_key_first($rules);
        $jackpotBefore=(float)$draw['jackpot'];

        $events=[];
        $ticketSummaries=[];
        foreach($tickets as $ticket){
            $selection=totalizator_decode_json((string)$ticket['selection_json']);
            $extra=totalizator_decode_json((string)$ticket['extra_json']);
            foreach($results as $result){
                $match=totalizator_match_tier($draw,$selection,$extra,$result['selection'],$result['extra']);
                $ticketSummaries[(int)$ticket['id']][]=[
                    'draw'=>$result['draw'],
                    'matches'=>$match['matches']??($draw['game_type']==='birthday'?0:count(array_intersect(array_map('intval',$selection),array_map('intval',$result['selection'])))),
                    'tier'=>$match['tier']??null,
                    'extra_match'=>$match['extra_match']??false,
                ];
                if($match) $events[$match['tier']][]=['ticket_id'=>(int)$ticket['id'],'draw'=>$result['draw']];
            }
        }

        $ticketPrize=[];
        $carry=0.0;
        $distributed=0.0;
        foreach($rules as $tier=>$share){
            $tierPool=round($pool*((float)$share/100),2);
            if((string)$tier===$topTier) $tierPool=round($tierPool+$jackpotBefore,2);
            $winnerEvents=$events[(string)$tier]??[];
            if(!$winnerEvents){
                $carry=round($carry+$tierPool,2);
                continue;
            }
            $perEvent=round($tierPool/count($winnerEvents),2);
            foreach($winnerEvents as $event){
                $ticketId=(int)$event['ticket_id'];
                $ticketPrize[$ticketId]=round(($ticketPrize[$ticketId]??0)+$perEvent,2);
            }
            $distributed=round($distributed+$perEvent*count($winnerEvents),2);
            $roundingRemainder=round($tierPool-$perEvent*count($winnerEvents),2);
            if($roundingRemainder>0) $carry=round($carry+$roundingRemainder,2);
        }

        $updateTicket=$pdo->prepare('UPDATE totalizator_tickets SET prize_amount=?,payout_status=?,match_summary=? WHERE id=?');
        foreach($tickets as $ticket){
            $id=(int)$ticket['id'];
            $prize=round((float)($ticketPrize[$id]??0),2);
            $updateTicket->execute([$prize,$prize>0?'Unpaid':'None',json_encode($ticketSummaries[$id]??[],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$id]);
        }

        $pdo->prepare('UPDATE totalizator_games SET jackpot=?,updated_at=NOW() WHERE id=?')->execute([$carry,$draw['game_id']]);
        $pdo->prepare("UPDATE totalizator_draws SET status='Settled',gross_sales=?,prize_pool=?,jackpot_before=?,jackpot_after=?,settled_at=NOW(),settled_by=? WHERE id=?")
            ->execute([$gross,$pool,$jackpotBefore,$carry,$userId,$drawId]);
        $pdo->commit();
        return ['gross'=>$gross,'pool'=>$pool,'distributed'=>$distributed,'jackpot_before'=>$jackpotBefore,'jackpot_after'=>$carry,'winners'=>count($ticketPrize)];
    } catch(Throwable $error) {
        if($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function totalizator_format_selection(array $game, array $selection, array $extra=[]): string {
    $type=(string)$game['game_type'];
    if($type==='birthday'){
        return sprintf('%02d / %02d / %02d · weekday %d',(int)($extra['year']??0),(int)($extra['month']??0),(int)($extra['day']??0),(int)($extra['weekday']??0));
    }
    $text=implode(', ',array_map('intval',$selection));
    if($type==='zodiac'){
        $labels=totalizator_zodiac_labels();
        $z=(int)($extra['zodiac']??0);
        $text.=' · '.($labels[$z]??('Zodiac '.$z));
    }
    return $text;
}

function totalizator_parse_post_json(string $value, string $label): array {
    $value=trim($value);
    if($value==='') return [];
    $data=json_decode($value,true);
    if(!is_array($data)) throw new InvalidArgumentException($label.' is invalid. Please select it again.');
    return $data;
}

function totalizator_normalize_datetime_local(mixed $value, string $label='Date and time'): string {
    $value=trim((string)$value);
    if($value==='') throw new InvalidArgumentException($label.' is required.');
    $formats=['Y-m-d\\TH:i','Y-m-d\\TH:i:s','Y-m-d H:i','Y-m-d H:i:s'];
    foreach($formats as $format){
        $dt=DateTime::createFromFormat($format,$value);
        $errors=DateTime::getLastErrors();
        if($dt && ($errors===false || (($errors['warning_count']??0)===0 && ($errors['error_count']??0)===0))) return $dt->format('Y-m-d H:i:s');
    }
    throw new InvalidArgumentException($label.' is invalid.');
}
