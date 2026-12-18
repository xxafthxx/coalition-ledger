<?php
/**
 * Installer and idempotent migration runner.
 *
 * First run (no users yet): creates every table, seeds lookup lists and fictional
 * demo records, and creates the first admin account from the form below.
 * Later runs (signed-in admin only): re-applies CREATE TABLE IF NOT EXISTS and the
 * Lottery migrations without deleting data.
 */
require __DIR__ . '/includes/bootstrap.php';
coalition_require_setup_access();

$firstRun = !table_exists('users') || (int)scalar('SELECT COUNT(*) FROM users') === 0;
$error = null;

/** Every table of the Ledger core. Contracts, payroll, caravans etc. are created so Treasury foreign keys resolve. */
function coalition_core_schema(): array {
    return [
        "CREATE TABLE IF NOT EXISTS users (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(150) NOT NULL,
            coalition_name VARCHAR(150) NULL,
            email VARCHAR(190) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            discord_id VARCHAR(32) NULL UNIQUE,
            discord_username VARCHAR(190) NULL,
            discord_avatar VARCHAR(255) NULL,
            auth_provider VARCHAR(30) NOT NULL DEFAULT 'local',
            role VARCHAR(50) NOT NULL DEFAULT 'worker',
            worker_id INT UNSIGNED NULL,
            active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    
        "CREATE TABLE IF NOT EXISTS partners (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(190) NOT NULL,
            type VARCHAR(100) NULL,
            representative VARCHAR(190) NULL,
            discount_rate DECIMAL(8,2) NOT NULL DEFAULT 0,
            goods_supplied TEXT NULL,
            goods_purchased TEXT NULL,
            status VARCHAR(50) NOT NULL DEFAULT 'Active',
            reliability INT NOT NULL DEFAULT 5,
            notes TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    
        "CREATE TABLE IF NOT EXISTS workers (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NULL,
            character_name VARCHAR(190) NOT NULL,
            profession VARCHAR(100) NOT NULL,
            mastery_level VARCHAR(100) DEFAULT 'Apprentice',
            weekly_salary DECIMAL(12,2) NOT NULL DEFAULT 0,
            start_date DATE NULL,
            next_payment_date DATE NULL,
            status VARCHAR(50) DEFAULT 'Active',
            discord_name VARCHAR(190) NULL,
            supervisor VARCHAR(190) NULL,
            notes TEXT NULL,
            total_paid DECIMAL(14,2) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    
        "CREATE TABLE IF NOT EXISTS caravans (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(190) NOT NULL,
            departure_point VARCHAR(190) NULL,
            destination VARCHAR(190) NULL,
            departure_at DATETIME NULL,
            expected_arrival DATETIME NULL,
            cargo TEXT NULL,
            cargo_value DECIMAL(14,2) NOT NULL DEFAULT 0,
            leader VARCHAR(190) NULL,
            guards TEXT NULL,
            partner_id INT UNSIGNED NULL,
            contract_id INT UNSIGNED NULL,
            payment_terms TEXT NULL,
            status VARCHAR(50) DEFAULT 'Proposed',
            expenses DECIMAL(14,2) NOT NULL DEFAULT 0,
            revenue DECIMAL(14,2) NOT NULL DEFAULT 0,
            final_report TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_caravans_contract (contract_id),
            CONSTRAINT fk_caravans_partner FOREIGN KEY (partner_id) REFERENCES partners(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    
        "CREATE TABLE IF NOT EXISTS contracts (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(190) NOT NULL,
            contract_type VARCHAR(100) NULL,
            worker_id INT UNSIGNED NULL,
            partner_id INT UNSIGNED NULL,
            party_name VARCHAR(190) NOT NULL,
            effective_date DATE NULL,
            expiration_date DATE NULL,
            auto_renew TINYINT(1) NOT NULL DEFAULT 0,
            renewal_notice_days INT NOT NULL DEFAULT 14,
            discount_rate DECIMAL(8,2) NOT NULL DEFAULT 0,
            coalition_discount_rate DECIMAL(5,2) NOT NULL DEFAULT 0,
            counterparty_discount_rate DECIMAL(5,2) NOT NULL DEFAULT 0,
            weekly_salary DECIMAL(12,2) NOT NULL DEFAULT 0,
            payment_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
            payment_frequency VARCHAR(100) NULL,
            arrangement_frequency VARCHAR(100) NULL,
            worker_profession VARCHAR(100) NULL,
            worker_mastery_level VARCHAR(100) NULL,
            next_payment_date DATE NULL,
            goods_services TEXT NULL,
            quantity VARCHAR(100) NULL,
            departure_point VARCHAR(190) NULL,
            destination VARCHAR(190) NULL,
            schedule_details TEXT NULL,
            fulfillment_requirements LONGTEXT NULL,
            fulfillment_cost DECIMAL(14,2) NOT NULL DEFAULT 0,
            contract_reward DECIMAL(14,2) NOT NULL DEFAULT 0,
            terms LONGTEXT NOT NULL,
            responsible_officer VARCHAR(190) NULL,
            status VARCHAR(50) DEFAULT 'Active',
            financial_model_version TINYINT NOT NULL DEFAULT 2,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_contracts_worker_id (worker_id),
            INDEX idx_contracts_partner_id (partner_id),
            INDEX idx_contracts_status_dates (status,effective_date,expiration_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    
        "CREATE TABLE IF NOT EXISTS inventory_items (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(190) NOT NULL,
            category VARCHAR(100) NULL,
            quantity DECIMAL(14,2) NOT NULL DEFAULT 0,
            unit_cost DECIMAL(14,2) NOT NULL DEFAULT 0,
            sale_price DECIMAL(14,2) NOT NULL DEFAULT 0,
            location VARCHAR(190) DEFAULT 'Coalition Headquarters',
            minimum_stock DECIMAL(14,2) NOT NULL DEFAULT 0,
            supplier_id INT UNSIGNED NULL,
            notes TEXT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_inventory_supplier FOREIGN KEY (supplier_id) REFERENCES partners(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    
        "CREATE TABLE IF NOT EXISTS inventory_movements (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            item_id INT UNSIGNED NOT NULL,
            movement_type VARCHAR(50) NOT NULL,
            quantity DECIMAL(14,2) NOT NULL,
            unit_value DECIMAL(14,2) NOT NULL DEFAULT 0,
            worker_id INT UNSIGNED NULL,
            reference VARCHAR(255) NULL,
            location VARCHAR(190) NULL,
            notes TEXT NULL,
            created_by INT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_movement_item FOREIGN KEY (item_id) REFERENCES inventory_items(id),
            CONSTRAINT fk_movement_worker FOREIGN KEY (worker_id) REFERENCES workers(id) ON DELETE SET NULL,
            CONSTRAINT fk_movement_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    
        "CREATE TABLE IF NOT EXISTS treasury_transactions (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            type VARCHAR(50) NOT NULL,
            category VARCHAR(100) NOT NULL,
            amount DECIMAL(14,2) NOT NULL,
            description TEXT NOT NULL,
            partner_id INT UNSIGNED NULL,
            worker_id INT UNSIGNED NULL,
            caravan_id INT UNSIGNED NULL,
            contract_id INT UNSIGNED NULL,
            contract_financial_item_id INT UNSIGNED NULL,
            weekly_plan_id INT UNSIGNED NULL,
            task_id INT UNSIGNED NULL,
            occurrence_date DATE NULL,
            automated TINYINT(1) NOT NULL DEFAULT 0,
            payment_status VARCHAR(50) DEFAULT 'Completed',
            approved_by INT UNSIGNED NULL,
            transaction_date DATE NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_financial_item_occurrence (contract_financial_item_id,occurrence_date,type,automated),
            UNIQUE KEY uq_weekly_plan_occurrence (weekly_plan_id,occurrence_date,type,automated),
            UNIQUE KEY uq_caravan_occurrence (caravan_id,occurrence_date,type,automated),
            UNIQUE KEY uq_task_occurrence (task_id,occurrence_date,type,automated),
            INDEX idx_treasury_occurrence (occurrence_date,contract_financial_item_id,weekly_plan_id),
            CONSTRAINT fk_treasury_partner FOREIGN KEY (partner_id) REFERENCES partners(id) ON DELETE SET NULL,
            CONSTRAINT fk_treasury_worker FOREIGN KEY (worker_id) REFERENCES workers(id) ON DELETE SET NULL,
            CONSTRAINT fk_treasury_caravan FOREIGN KEY (caravan_id) REFERENCES caravans(id) ON DELETE SET NULL,
            CONSTRAINT fk_treasury_contract FOREIGN KEY (contract_id) REFERENCES contracts(id) ON DELETE CASCADE,
            CONSTRAINT fk_treasury_user FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    
        "CREATE TABLE IF NOT EXISTS contributions (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            worker_id INT UNSIGNED NOT NULL,
            item_id INT UNSIGNED NULL,
            item_name VARCHAR(190) NOT NULL,
            quantity DECIMAL(14,2) NOT NULL,
            unit_value DECIMAL(14,2) NOT NULL DEFAULT 0,
            location VARCHAR(190) NULL,
            status VARCHAR(50) DEFAULT 'Pending',
            week_start DATE NULL,
            notes TEXT NULL,
            approved_by INT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_contribution_worker FOREIGN KEY (worker_id) REFERENCES workers(id),
            CONSTRAINT fk_contribution_item FOREIGN KEY (item_id) REFERENCES inventory_items(id) ON DELETE SET NULL,
            CONSTRAINT fk_contribution_user FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    
        "CREATE TABLE IF NOT EXISTS payroll (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            worker_id INT UNSIGNED NOT NULL,
            contract_id INT UNSIGNED NULL,
            contract_financial_item_id INT UNSIGNED NULL,
            period_start DATE NOT NULL,
            period_end DATE NOT NULL,
            base_salary DECIMAL(14,2) NOT NULL,
            contribution_value DECIMAL(14,2) NOT NULL DEFAULT 0,
            bonus DECIMAL(14,2) NOT NULL DEFAULT 0,
            deduction DECIMAL(14,2) NOT NULL DEFAULT 0,
            total_due DECIMAL(14,2) NOT NULL,
            status VARCHAR(50) DEFAULT 'Pending',
            paid_at DATETIME NULL,
            notes TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_payroll_period (worker_id, period_start, period_end),
            INDEX idx_payroll_contract (contract_id,contract_financial_item_id),
            CONSTRAINT fk_payroll_worker FOREIGN KEY (worker_id) REFERENCES workers(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    
        "CREATE TABLE IF NOT EXISTS tasks (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(190) NOT NULL,
            description TEXT NULL,
            assigned_to VARCHAR(190) NULL,
            priority VARCHAR(50) DEFAULT 'Normal',
            deadline DATE NULL,
            reward DECIMAL(14,2) NOT NULL DEFAULT 0,
            status VARCHAR(50) DEFAULT 'Open',
            contract_id INT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_task_contract FOREIGN KEY (contract_id) REFERENCES contracts(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    
        "CREATE TABLE IF NOT EXISTS lookup_options (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            option_group VARCHAR(80) NOT NULL,
            label VARCHAR(190) NOT NULL,
            sort_order INT NOT NULL DEFAULT 0,
            active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_lookup_group_label (option_group, label),
            KEY idx_lookup_group_active (option_group, active, sort_order)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    
        "CREATE TABLE IF NOT EXISTS lookup_deleted_options (
            option_group VARCHAR(80) NOT NULL,
            label VARCHAR(190) NOT NULL,
            deleted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (option_group, label)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    
        "CREATE TABLE IF NOT EXISTS audit_logs (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NULL,
            action VARCHAR(100) NOT NULL,
            entity_type VARCHAR(100) NOT NULL,
            entity_id INT UNSIGNED NULL,
            details TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_audit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    ];
}

function coalition_lookup_seeds(): array {
    return [
        'inventory_category' => ['Ore','Ingot','Wood','Charcoal','Material','Weapon','Armour','Clothing','Crafted Good','Dungeon Loot','Food & Supplies','Miscellaneous'],
        'storage_location' => ['Coalition Headquarters','Windhelm Docks','Outside Barrel','Caravan Storage','Markarth Storage','Temporary Contract Storage'],
        'profession' => ['Miner','Blacksmith','Woodworker','Caravan Worker','Guard','Craftsman','Trader','Diplomat','Dungeon Delver','Administrative Officer'],
        'mastery_level' => ['Apprentice','Journeyman','Adept','Master'],
        'worker_status' => ['Active','On Leave','Inactive','Dismissed'],
        'partner_type' => ['Guild Partner','Supplier','Individual Partner','Trade Group','Caravan','Independent Trader'],
        'partner_status' => ['Active','Paused','Prospective','Terminated'],
        'caravan_status' => ['Proposed','Recruiting','Scheduled','Preparing','Departed','In Transit','Arrived','Delayed','Attacked','Completed','Failed','Cancelled'],
        'contract_type' => ['Worker Agreement','Supplier Agreement','Guild Partnership','Caravan Contract','Guard Contract','Trade Agreement','Discount Agreement','Dungeon Delving Agreement','Purchase Contract','Recurring Supply Contract','Export Contract'],
        'contract_status' => ['Draft','Active','Pending Renewal','Completed','Expired','Terminated'],
        'task_priority' => ['Low','Normal','High','Urgent'],
        'task_status' => ['Open','Assigned','In Progress','Blocked','Completed','Cancelled'],
        'treasury_category' => ['Merchandise Sale','Resource Purchase','Worker Salary','Caravan Payment','Guard Payment','Contract Payment','Partner Discount','Donation','Operational Expense','Bonus','Treasury Transfer','Coalition Lottery Ticket Sale','Coalition Lottery Prize Payout','Coalition Lottery Profit Withdrawal'],
        'payment_status' => ['Completed','Pending','Cancelled'],
        'payment_frequency' => ['One-time','Per Delivery','Per Job','Weekly','Fortnightly','Monthly','Quarterly','Yearly','On Completion'],
        'arrangement_frequency' => ['One-time','Weekly','Fortnightly','Monthly','Quarterly','Yearly','Custom'],
        'movement_type' => ['Deposit','Withdrawal','Purchase','Sale','Return','Loss'],
    ];
}

function coalition_run_migrations(): void {
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_meta (
        meta_key VARCHAR(100) NOT NULL PRIMARY KEY,
        meta_value TEXT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    foreach (coalition_core_schema() as $sql) {
        $pdo->exec($sql);
    }
    ensure_totalizator_schema();

    $lookupInsert = $pdo->prepare('INSERT IGNORE INTO lookup_options(option_group,label,sort_order,active,created_at) SELECT ?,?,?,1,NOW() WHERE NOT EXISTS (SELECT 1 FROM lookup_deleted_options WHERE option_group=? AND label=?)');
    foreach (coalition_lookup_seeds() as $group => $labels) {
        foreach ($labels as $order => $label) $lookupInsert->execute([$group, $label, $order, $group, $label]);
    }

    // Fictional demo records so the other tables are not empty on a fresh install.
    if (!scalar('SELECT COUNT(*) FROM partners')) {
        $stmt = $pdo->prepare('INSERT INTO partners(name,type,representative,discount_rate,goods_supplied,status,reliability,notes,created_at) VALUES(?,?,?,?,?,?,?,?,NOW())');
        $stmt->execute(['Northern Miners Guild', 'Guild Partner', 'Example Representative', 20, 'Ore and gems', 'Active', 5, 'Weekly supplier arrangement (demo data)']);
        $stmt->execute(['Riverside Traders', 'Trade Group', 'Example Trader', 15, 'Food and supplies', 'Active', 4, 'Demo partner']);
    }
    if (!scalar('SELECT COUNT(*) FROM workers')) {
        $stmt = $pdo->prepare('INSERT INTO workers(character_name,profession,mastery_level,weekly_salary,start_date,next_payment_date,status,notes,created_at) VALUES(?,?,?,?,?,?,?,?,NOW())');
        $stmt->execute(['Demo Miner', 'Miner', 'Journeyman', 200, date('Y-m-d'), date('Y-m-d', strtotime('next Sunday')), 'Active', 'Demo worker']);
        $stmt->execute(['Demo Blacksmith', 'Blacksmith', 'Journeyman', 200, date('Y-m-d'), date('Y-m-d', strtotime('next Sunday')), 'Active', 'Demo worker']);
    }
    if (!scalar('SELECT COUNT(*) FROM inventory_items')) {
        $stmt = $pdo->prepare('INSERT INTO inventory_items(name,category,quantity,unit_cost,sale_price,location,minimum_stock,notes,updated_at) VALUES(?,?,?,?,?,?,?,?,NOW())');
        $stmt->execute(['Iron Ore', 'Ore', 20, 10, 15, 'Coalition Headquarters', 10, 'Starter stock']);
        $stmt->execute(['Charcoal', 'Material', 100, 1, 1.5, 'Coalition Headquarters', 25, 'General crafting supply']);
    }

    $pdo->prepare("INSERT INTO app_meta(meta_key,meta_value) VALUES('schema_version',?) ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value)")
        ->execute([coalition_schema_version()]);
    $issues = coalition_schema_issues();
    if ($issues) throw new RuntimeException('Migration validation failed: ' . implode('; ', $issues));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        verify_csrf();
        $name = trim((string)($_POST['name'] ?? ''));
        $email = mb_strtolower(trim((string)($_POST['email'] ?? '')));
        $password = (string)($_POST['password'] ?? '');
        if ($firstRun) {
            if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a name and a valid email.');
            if (strlen($password) < 10) throw new InvalidArgumentException('Use a password of at least 10 characters.');
        }
        coalition_run_migrations();
        if ($firstRun && (int)scalar('SELECT COUNT(*) FROM users') === 0) {
            db()->prepare("INSERT INTO users(name,coalition_name,email,password_hash,role,active,created_at) VALUES(?,?,?,?,'admin',1,NOW())")
                ->execute([$name, $name, $email, password_hash($password, PASSWORD_DEFAULT)]);
        }
        header('Location: index.php?page=login&installed=1');
        exit;
    } catch (Throwable $e) {
        coalition_log_exception($e, 'setup or migration');
        $error = $e->getMessage();
    }
}
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Setup · <?= e(config('APP_NAME')) ?></title><link rel="stylesheet" href="assets/style.css"></head>
<body class="login-body">
<div class="login-card">
  <div class="seal">C</div>
  <h1><?= $firstRun ? 'Install' : 'Repair database' ?></h1>
  <p><?= $firstRun ? 'Creates the tables and the first admin account.' : 'Re-runs the migrations. Existing records are kept.' ?></p>
  <?php if ($error): ?><div class="alert danger"><?= e($error) ?></div><?php endif; ?>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
    <?php if ($firstRun): ?>
      <label>Your name<input name="name" required maxlength="150"></label>
      <label>Email<input type="email" name="email" required autocomplete="username"></label>
      <label>Password<input type="password" name="password" required minlength="10" autocomplete="new-password"></label>
    <?php endif; ?>
    <button class="btn primary"><?= $firstRun ? 'Install' : 'Run migrations' ?></button>
  </form>
</div>
</body></html>
