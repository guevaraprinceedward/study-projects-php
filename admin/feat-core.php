<?php

    /**
     * Shared base ng mga bagong feature: database tables, permissions, security at responsive layout.
     * Ilagay sa parehong folder ng admin-config.php.
     */
    require_once __DIR__ . '/admin-config.php';
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    if (!defined('FEAT_PUBLIC')) requireAdmin();
    if (empty($_SESSION['ft_csrf'])) $_SESSION['ft_csrf'] = bin2hex(random_bytes(32));

    const BRANCHES = ['laguna' => 'Laguna', 'manila' => 'Manila'];

    class UserError extends Exception {}

    // ── Database helpers (prepared statements lahat) ────────────────────────
    function db_run(string $sql, array $p = []) {

        global $conn;
        $st = $conn->prepare($sql);
        
        if (!$st) 
            
            throw new RuntimeException('Database error: ' . $conn->error);
        
        if ($p) {
            
            $types = '';
            
            foreach ($p as $v) 
                
                $types .= is_int($v) ? 'i' : (is_float($v) ? 'd' : 's');
            
            $st->bind_param($types, ...$p);
        
        }

        if (!$st->execute()) 
            
            throw new RuntimeException('Database error: ' . $st->error);
        
        return $st;
    
    }
    
    function all(string $sql, array $p = []): array {
        
        $r = db_run($sql, $p)->get_result();
        
        return $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
    
    }
    
    function one(string $sql, array $p = []): ?array { 
        
        return all($sql, $p)[0] ?? null; 
        
    }

    function val(string $sql, array $p = []) { 
        
        $r = one($sql, $p); 
        
        return $r ? reset($r) : null; 
        
    }

    function run(string $sql, array $p = []): int { 
        
        return (int)db_run($sql, $p)->affected_rows; 
        
    }

    function insert(string $table, array $data): int {

        global $conn;
        
        $cols = implode(',', array_keys($data));
        $marks = implode(',', array_fill(0, count($data), '?'));
        
        db_run("INSERT INTO $table ($cols) VALUES ($marks)", array_values($data));
        
        return (int)$conn->insert_id;
    
    }

    function tx(callable $fn) {
        
        global $conn;
        
        $conn->begin_transaction();
        
        try { 
            
            $out = $fn(); 
            $conn->commit(); 
            
            return $out; 
            
        }

        catch (Throwable $e) { 
            
            $conn->rollback(); 
            
            throw $e; 
            
        }

    }

    function ft_schema(): void {

        global $conn;
        $id = 'id INT AUTO_INCREMENT PRIMARY KEY';
        $now = 'created_at DATETIME DEFAULT CURRENT_TIMESTAMP';
        
        $tables = [
            
            'ft_notifications' => "$id, employee_id INT NOT NULL, message VARCHAR(255) NOT NULL, link VARCHAR(120), read_at DATETIME NULL, $now",
            'ft_tasks' => "$id, branch VARCHAR(20) NOT NULL, employee_id INT NOT NULL, title VARCHAR(150) NOT NULL, details TEXT, priority VARCHAR(10) NOT NULL, due_at DATETIME NULL, status VARCHAR(12) NOT NULL DEFAULT 'pending', remarks TEXT, completed_at DATETIME NULL, created_by VARCHAR(100), $now",
            'ft_checklist_items' => "$id, branch VARCHAR(20) NOT NULL, kind VARCHAR(10) NOT NULL, label VARCHAR(150) NOT NULL, active TINYINT NOT NULL DEFAULT 1",
            'ft_checklist_logs' => "$id, item_id INT NOT NULL, log_date DATE NOT NULL, done_by VARCHAR(100) NOT NULL, done_at DATETIME NOT NULL, UNIQUE (item_id, log_date)",
            'ft_shifts' => "$id, employee_id INT NOT NULL, shift_date DATE NOT NULL, shift_type VARCHAR(10) NOT NULL, start_time VARCHAR(5), end_time VARCHAR(5), note VARCHAR(150), UNIQUE (employee_id, shift_date)",
            'ft_availability' => "$id, employee_id INT NOT NULL, weekday INT NOT NULL, available TINYINT NOT NULL, note VARCHAR(150), UNIQUE (employee_id, weekday)",
            'ft_swaps' => "$id, shift_id INT NOT NULL, from_employee_id INT NOT NULL, to_employee_id INT NOT NULL, shift_date DATE NOT NULL, reason VARCHAR(255), status VARCHAR(10) NOT NULL DEFAULT 'pending', decided_by VARCHAR(100), $now",
            'ft_cash_sessions' => "$id, branch VARCHAR(20) NOT NULL, cashier_admin_id INT NOT NULL, cashier_name VARCHAR(100) NOT NULL, opening DECIMAL(12,2) NOT NULL, opened_at DATETIME NOT NULL, closed_at DATETIME NULL, cash_sales DECIMAL(12,2) NULL, expected DECIMAL(12,2) NULL, counted DECIMAL(12,2) NULL, difference DECIMAL(12,2) NULL, remarks TEXT, closed_by VARCHAR(100), open_key VARCHAR(20) NULL UNIQUE",
            'ft_cash_moves' => "$id, session_id INT NOT NULL, kind VARCHAR(5) NOT NULL, amount DECIMAL(12,2) NOT NULL, reason VARCHAR(255) NOT NULL, recorded_by VARCHAR(100), $now",
            'ft_suppliers' => "$id, name VARCHAR(150) NOT NULL, contact VARCHAR(100), phone VARCHAR(50), email VARCHAR(120), address VARCHAR(255), active TINYINT NOT NULL DEFAULT 1",
            'ft_expenses' => "$id, branch VARCHAR(20) NOT NULL, expense_date DATE NOT NULL, category VARCHAR(30) NOT NULL, description VARCHAR(255) NOT NULL, amount DECIMAL(12,2) NOT NULL, supplier_id INT NULL, recorded_by VARCHAR(100), $now",
            'ft_po' => "$id, branch VARCHAR(20) NOT NULL, supplier_id INT NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'submitted', notes VARCHAR(255), expected_date DATE NULL, created_by VARCHAR(100), decided_by VARCHAR(100), $now",
            'ft_po_items' => "$id, po_id INT NOT NULL, item_name VARCHAR(150) NOT NULL, unit VARCHAR(20), qty DECIMAL(10,2) NOT NULL, unit_cost DECIMAL(12,2) NOT NULL, received_qty DECIMAL(10,2) NOT NULL DEFAULT 0",
            'ft_feedback' => "$id, ref_code VARCHAR(20) NOT NULL UNIQUE, branch VARCHAR(20) NOT NULL, customer_name VARCHAR(100), contact VARCHAR(120), rating INT NOT NULL, service_rating INT NULL, product_name VARCHAR(150), product_rating INT NULL, is_complaint TINYINT NOT NULL DEFAULT 0, message TEXT, status VARCHAR(10) NOT NULL DEFAULT 'new', response TEXT, responded_by VARCHAR(100), $now",
            'ft_announcements' => "$id, branch VARCHAR(20) NOT NULL, kind VARCHAR(15) NOT NULL, title VARCHAR(150) NOT NULL, body TEXT NOT NULL, posted_by VARCHAR(100), $now",
            'ft_acks' => "$id, announcement_id INT NOT NULL, employee_id INT NOT NULL, viewed_at DATETIME NOT NULL, ack_at DATETIME NULL, UNIQUE (announcement_id, employee_id)",
            'ft_incidents' => "$id, branch VARCHAR(20) NOT NULL, kind VARCHAR(10) NOT NULL, equipment VARCHAR(120), title VARCHAR(150) NOT NULL, description TEXT NOT NULL, severity VARCHAR(10) NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'pending', assigned_to INT NULL, reporter_admin_id INT NOT NULL, reporter_name VARCHAR(100), resolved_at DATETIME NULL, $now",
            'ft_incident_photos' => "$id, incident_id INT NOT NULL, filename VARCHAR(80) NOT NULL",
            'ft_incident_logs' => "$id, incident_id INT NOT NULL, status VARCHAR(12) NOT NULL, note TEXT, cost DECIMAL(12,2) NOT NULL DEFAULT 0, by_name VARCHAR(100), $now",
            'ft_activity' => "$id, actor VARCHAR(100) NOT NULL, role VARCHAR(20) NOT NULL, page VARCHAR(60) NOT NULL, detail VARCHAR(400) NOT NULL, $now",
            'ft_people' => "id INT NOT NULL PRIMARY KEY, admin_id INT NULL, full_name VARCHAR(150) NOT NULL, branch VARCHAR(20) NOT NULL, role VARCHAR(20) NOT NULL, position VARCHAR(100), login VARCHAR(100)",
            'ft_access' => "$id, admin_id INT NOT NULL, feature VARCHAR(20) NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'pending', reason VARCHAR(255), decided_by VARCHAR(100), $now, UNIQUE (admin_id, feature)",
        
        ];

        foreach ($tables as $name => $cols) 
            
            $conn->query("CREATE TABLE IF NOT EXISTS $name ($cols)");
            
    }

    if (($_SESSION['ft_schema'] ?? '') !== 'v5' || !defined('FEAT_POLL')) { 
        
        ft_schema(); 
        
        $_SESSION['ft_schema'] = 'v5'; 
        
    }

    /**
     * Listahan ng mga tao: bawat employee, at bawat login account na walang employee record.
     * id = employees.id, o negative admin id kapag account lang. Dito nakabase ang tasks, shifts at notifications.
     */
    function ft_sync_people(): void {

        try {
            
            $accounts = [];
            
            foreach (all('SELECT id, username, role FROM admins') as $a) $accounts[(int)$a['id']] = $a;
            
            $emps = all('SELECT * FROM employees');
        
        } catch (Throwable $e) { 
            
            error_log('[features] people sync: ' . $e->getMessage()); 
            
            return; 
            
        }

        $claimed = [];
        
        foreach ($emps as $e) 
            
            if (isset($accounts[(int)($e['admin_id'] ?? 0)])) 
                
                $claimed[(int)$e['admin_id']] = true;

        $norm = fn($v) => mb_strtolower(preg_replace('/[\s._-]+/', '', (string)$v));
        $want = [];

        foreach ($emps as $e) {

            $aid = (int)($e['admin_id'] ?? 0);
            
            if (!isset($accounts[$aid])) { // hindi naka-link: subukang itugma ang pangalan sa username
                
                $match = array_filter($accounts, fn($a) => !isset($claimed[(int)$a['id']]) && $norm($a['username']) === $norm($e['full_name'] ?? ''));
                $aid = count($match) === 1 ? (int)array_key_first($match) : 0;
                
                if ($aid) 
                    
                    $claimed[$aid] = true;
            
            }

            $acc = $accounts[$aid] ?? null;
            
            $want[(int)$e['id']] = [
                
                $aid ?: null, 
                
                (string)($e['full_name'] ?? 'Employee'), strtolower((string)($e['branch'] ?? '')), 
                (string)($acc['role'] ?? $e['role'] ?? 'staff'), 
                (string)($e['position'] ?? ''), 
                (string)($acc['username'] ?? '')
                
            ];

        }

        foreach ($accounts as $aid => $a)

            if (!isset($claimed[$aid])) 
                
                $want[-$aid] = [$aid, (string)$a['username'], '', (string)$a['role'], '', (string)$a['username']];

        $have = [];
        
        foreach (all('SELECT * FROM ft_people') as $r) 
            
            $have[(int)$r['id']] = [
                
                $r['admin_id'] === null ? null : (int)$r['admin_id'], 
                $r['full_name'], 
                $r['branch'], 
                $r['role'], 
                $r['position'], 
                $r['login']
                
            ];

        foreach ($want as $id => $v) {
            
            if (!isset($have[$id])) 
                
                run('INSERT IGNORE INTO ft_people (id, admin_id, full_name, branch, role, position, login) VALUES (?, ?, ?, ?, ?, ?, ?)', array_merge([$id], $v));
            
            elseif ($have[$id] !== $v) 
                
                run('UPDATE ft_people SET admin_id = ?, full_name = ?, branch = ?, role = ?, position = ?, login = ? WHERE id = ?', array_merge($v, [$id]));

        }

        foreach (array_diff_key($have, $want) as $id => $v) {

            // Nagkaroon na ng employee record ang account: ilipat ang dati niyang records
            if ($id < 0) 
                
                foreach ($want as $new => $w) if ($w[0] === -$id) {

                foreach ( [
                    
                    'ft_tasks', 
                    'ft_notifications', 
                    'ft_shifts', 
                    'ft_availability', 
                    'ft_acks'
                    
                ] as $t) 
                
                run("UPDATE IGNORE $t SET employee_id = ? WHERE employee_id = ?", [$new, $id]);
                run('UPDATE ft_incidents SET assigned_to = ? WHERE assigned_to = ?', [$new, $id]);
                
                break;
            
            }

            run('DELETE FROM ft_people WHERE id = ?', [$id]);

        }

    }

    ft_sync_people();

    // ── Sino ang naka-login ─────────────────────────────────────────────────
    $ME = ['id' => 0, 'name' => '', 'role' => '', 'emp' => null, 'manager' => false, 'global' => false];

    if (!defined('FEAT_PUBLIC')) {
        
        $ME['id']   = (int)($_SESSION['admin']['id'] ?? 0);
        $ME['name'] = (string)($_SESSION['admin']['username'] ?? '');
        $ME['role'] = (string)($_SESSION['admin']['role'] ?? 'staff');
        $ME['manager'] = in_array($ME['role'], ['owner', 'super_admin', 'admin', 'manager'], true);
        $ME['global']  = in_array($ME['role'], ['owner', 'super_admin', 'admin'], true);
        $ME['ids'] = [];

        foreach (all("SELECT * FROM ft_people WHERE admin_id = ? ORDER BY CASE WHEN branch = '' THEN 1 ELSE 0 END, id DESC", [$ME['id']]) as $row) {
            
            $ME['emp'] = $ME['emp'] ?? $row;
            $ME['ids'][] = (int)$row['id'];
        
        }

    }

    function my_emp_id(): int { 
        
        global $ME; 
        
        return $ME['ids'][0] ?? 0; 
        
    }

    function is_me($personId): bool { 
        
        global $ME; 
        
        return in_array((int)$personId, $ME['ids'] ?? [], true); 
        
    }

    /** SQL condition para sa records na akin */
    function mine(string $col): array {

        global $ME;
        $ids = $ME['ids'] ?? [];
        
        return $ids ? ["$col IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', $ids] : ['1=0', []];
    
    }

    /** Para sa incidents: kapag walang branch ang account, lahat ng branch ang puwede */
    function open_branches(): array { 
        
        return my_branches() ?: BRANCHES; 
        
    }

    function branch_name(string $b): string { 
        
        return BRANCHES[$b] ?? 'No branch'; 
        
    }

    /** Mga branch na puwedeng makita ng naka-login */
    function my_branches(): array {

        global $ME;
        
        if ($ME['global']) 
            
            return BRANCHES;
        
        $b = strtolower($ME['emp']['branch'] ?? '');
        
        return isset(BRANCHES[$b]) ? [$b => BRANCHES[$b]] : [];
    
    }
    
    /** SQL "IN (...)" para sa branch scope */
    function scope(string $col): array {
        
        $b = array_keys(my_branches());
        
        if (!$b) 
            
            return ['1=0', []];
        
        return ["$col IN (" . implode(',', array_fill(0, count($b), '?')) . ')', $b];
    
    }

    function staff_list(): array {

        global $ME;
        
        [$w, $p] = scope('branch');
        
        if ($ME['global']) 
            
            $w = "($w OR branch = '')";
        
        return all("SELECT * FROM ft_people WHERE $w ORDER BY full_name", $p);
    
    }

    /** Employee na nasa branch scope ko, kung hindi ay error */
    function staff_or_fail(int $id): array {
        
        foreach (staff_list() as $s) 
            
            if ((int)$s['id'] === $id) 
                
                return $s;
        
        throw new UserError('Employee not found in your branch.');
    
    }
    
    function require_manager(): void { 
        
        global $ME; 
        
        if (!$ME['manager']) 
            
            throw new UserError('Only managers and administrators can do this.'); 
            
    }

    function require_global(): void { 
        
        global $ME; 
        
        if (!$ME['global']) 
            
            throw new UserError('Only the Owner or an administrator can do this.'); 
            
    }

    function check_branch(string $b): string { 
        
        if (!isset(my_branches()[$b])) 
            
            throw new UserError('You do not have access to that branch.'); 
            
        return $b; 
        
    }

    function notify(array $employeeIds, string $msg, string $link): void {

        foreach (array_unique($employeeIds) as $id)
            
            if ($id) 
                
                insert('ft_notifications', [
                    
                    'employee_id' => (int)$id, 
                    'message' => mb_substr($msg, 0, 250), 
                    'link' => $link
                    
                ]
                
                );

    }

    // ── Input validation ────────────────────────────────────────────────────
    function in_str(string $k, int $max = 150, bool $required = true): string {

        $v = $_POST[$k] ?? '';
        $v = is_string($v) ? trim($v) : '';
        
        $label = ucfirst(str_replace('_', ' ', $k));
        
        if ($required && $v === '') 
            
            throw new UserError("$label is required.");
        
        if (mb_strlen($v) > $max) 
            
            throw new UserError("$label is too long (max $max characters).");
        
        return $v;

    }

    function in_int(string $k): int { 
        
        return (int)(is_scalar($_POST[$k] ?? null) ? $_POST[$k] : 0); 
        
    }

    function in_num(string $k, float $min = 0): float {
        
        $v = $_POST[$k] ?? '';
        
        $label = ucfirst(str_replace('_', ' ', $k));
        
        if (!is_numeric($v) || (float)$v < $min || (float)$v > 99999999) 
            
            throw new UserError("$label must be a number, at least $min.");
        
        return round((float)$v, 2);
    
    }

    function in_choice(string $k, array $allowed): string {
        
        $v = $_POST[$k] ?? '';
        
        if (!is_string($v) || !array_key_exists($v, $allowed)) 
            
            throw new UserError('Please choose a valid ' . str_replace('_', ' ', $k) . '.');
        
        return $v;
    
    }

    function valid_date(string $v): bool { 
        
        $d = DateTime::createFromFormat('!Y-m-d', $v); 
        
        return $d && $d->format('Y-m-d') === $v; 
        
    }

    function in_date(string $k, bool $required = true): ?string {
        
        $v = in_str($k, 10, $required);
        
        if ($v === '') 
            
            return null;
        
        if (!valid_date($v)) throw new UserError('Invalid date.');
        return $v;
    }

    function get_date(string $k, string $default): string { 
        
        $v = $_GET[$k] ?? ''; 
        
        return is_string($v) && valid_date($v) ? $v : $default; 
        
    }

    function get_choice(string $k, array $allowed, string $default): string { 
        
        $v = $_GET[$k] ?? ''; 
        
        return is_string($v) && isset($allowed[$v]) ? $v : $default; 
        
    }

    /** Maikling paglalarawan ng record na ginalaw (kinukuha bago ang action para gumana rin sa delete) */

    function activity_subject(string $action): string {
        
        $post = fn(string $k) => is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '';
        
        if (basename($_SERVER['SCRIPT_NAME']) === 'customer-feedback.php') 
            
            return ''; // huwag ilagay ang sinulat ng customer
        
        foreach ( [
            
            'title', 
            'label', 
            'description', 
            'name', 
            'reason'
            
        ] as $k) 
        
        if ($post($k) !== '') 
            
            return $post($k);

        if ((int)$post('employee')) 
            
            return (string)val('SELECT full_name FROM ft_people WHERE id = ?', [(int)$post('employee')]);

        
            $id = (int)$post('id');
        
        if (!$id) 
            
            return '';
        
            $page = basename($_SERVER['SCRIPT_NAME']);

            $map = [
                
                'admin-staff-tasks.php' => str_ends_with($action, '_item') ? 'SELECT label FROM ft_checklist_items WHERE id = ?' : 'SELECT title FROM ft_tasks WHERE id = ?',
                'admin-incidents.php' => 'SELECT title FROM ft_incidents WHERE id = ?',
                'admin-announcements.php' => 'SELECT title FROM ft_announcements WHERE id = ?',
                'admin-feedback.php' => 'SELECT ref_code FROM ft_feedback WHERE id = ?',
                'admin-permissions.php' => 'SELECT p.full_name FROM ft_access a JOIN ft_people p ON p.admin_id = a.admin_id WHERE a.id = ?',
                'admin-cash.php' => 'SELECT cashier_name FROM ft_cash_sessions WHERE id = ?',
                'admin-shifts.php' => $action === 'remove' ? 'SELECT p.full_name FROM ft_shifts s JOIN ft_people p ON p.id = s.employee_id WHERE s.id = ?' : 'SELECT p.full_name FROM ft_swaps s JOIN ft_people p ON p.id = s.from_employee_id WHERE s.id = ?',
            
            ];
        
        if ($page === 'admin-expenses.php' && in_array($action, ['decide_po', 'receive'], true)) 
            
            return 'PO-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);

        if ($page === 'admin-expenses.php' && $action === 'delete_expense') 
            
            return (string)val('SELECT description FROM ft_expenses WHERE id = ?', [$id]);

        return isset($map[$page]) ? (string)val($map[$page], [$id]) : '';

    }

    function log_activity(string $action, string $msg, string $subject): void {

        global $ME;
        
        if (in_array($action, ['view', 'read_all'], true)) 
            
            return;
        
        $public = basename($_SERVER['SCRIPT_NAME']) === 'customer-feedback.php';

        if ($public) 
            
            $msg = 'Sent new feedback.';
        
        $extra = [];
        
        if ($subject !== '') 
            
            $extra[] = $subject;
        
        foreach ( [
            
            'amount' => 'Amount', 
            'opening_balance' => 'Opening', 
            'counted_cash' => 'Counted'
            
        ] as $k => $l)
            
        
        if (is_numeric($_POST[$k] ?? null)) 
            
            $extra[] = "$l " . peso($_POST[$k]);

        try {

            insert('ft_activity', [
                
                'actor' => $public ? 'Customer' : $ME['name'], 
                'role' => $public ? 'customer' : $ME['role'],
                'page' => basename($_SERVER['SCRIPT_NAME']), 
                'detail' => mb_substr($msg . ($extra ? ' — ' . implode(' · ', $extra) : ''), 0, 390)
                
            ]
            
            );

        } catch (Throwable $e) { 
            
            error_log('[features] activity: ' . $e->getMessage()); 
            
        }

    }

    /** POST handler: CSRF check, run action, tapos redirect (para walang double submit) */
    function handle(array $actions): void {

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') 
            
            return;

        try {
            
            if (!$_POST) 
                
                throw new UserError('Upload is too large. Try smaller photos.');

            if (!hash_equals($_SESSION['ft_csrf'], (string)($_POST['csrf'] ?? ''))) 
                
                throw new UserError('Your session expired. Please try again.');

            $a = (string)($_POST['action'] ?? '');
            
            if (!isset($actions[$a])) 
                
                throw new UserError('Unknown action.');
            
            $subject = activity_subject($a);
            $msg = $actions[$a]();
            
            log_activity($a, $msg ?: 'Saved.', $subject);
            
            $_SESSION['ft_flash'] = ['ok', $msg ?: 'Saved.'];
        
        } catch (UserError $e) {

            $_SESSION['ft_flash'] = ['err', $e->getMessage()];
        
        } catch (Throwable $e) {
            
            error_log('[features] ' . $e->getMessage());
            
            $_SESSION['ft_flash'] = ['err', 'Something went wrong. Nothing was saved. Check the PHP error log.'];
        
        }
        
        $qs = $_SERVER['QUERY_STRING'] ?? '';
        
        header('Location: ' . basename($_SERVER['SCRIPT_NAME']) . ($qs ? "?$qs" : ''));
        
        exit;
    
    }

    // ── Access na kailangan ng approval ng Owner (para sa staff) ────────────
    const GATED = [
        
        'shifts' => ['Shift Schedule', 'admin-shifts.php'], 
        'cash' => ['Cash Drawer', 'admin-cash.php'], 
        'expenses' => ['Expenses & Purchases', 'admin-expenses.php']
        
    ];

    function gate(string $feature): void {

        global $ME, $READONLY, $GATE;
        
        if ($ME['role'] !== 'staff') 
            
            return;
        
        $row = one('SELECT * FROM ft_access WHERE admin_id = ? AND feature = ?', [$ME['id'], $feature]);
        
        if ($row && $row['status'] === 'approved') 
            
            return;
        
        [$label, $page] = GATED[$feature];
        
        // Makikita ang records, pero walang puwedeng baguhin hangga't walang approval
        $READONLY = true;
        
        $GATE = [
            
            'label' => $label, 
            'page' => $page, 
            'row' => $row
            
        ];

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') !== 'request_access') {

            $_SESSION['ft_flash'] = ['err', "You need the Owner's approval before making changes here."];
            
            header('Location: ' . $page); exit;
        
        }
        
        handle(['request_access' => function () use ($feature, $label, $row, $ME) {

            $reason = in_str('reason', 255);

            if ($row && $row['status'] === 'pending') 
                
                throw new UserError('Your request is already waiting for the Owner.');

            if ($row) 
                
                run("UPDATE ft_access SET status = 'pending', reason = ?, decided_by = NULL, created_at = NOW() WHERE id = ?", [$reason, (int)$row['id']]);

            else insert('ft_access', [
                
                'admin_id' => $ME['id'], 
                'feature' => $feature, 
                'reason' => $reason
                
            ]
            
            );

            $owners = all("SELECT id FROM ft_people WHERE role = 'owner'");
            
            notify(array_column($owners, 'id'), "{$ME['name']} is asking for access to $label", 'admin-permissions.php');
            
            return 'Request sent. You can use this page once the Owner approves it.';
        
        }
        
        ]
        
        );

    }

    function access_notice(): void {

        global $GATE;
        
        if (!$GATE) 
            
            return;
        
        ['label' => $label, 'page' => $page, 'row' => $row] = $GATE;
        
        $status = $row['status'] ?? '';
        
        echo '<article class="item"><h3>View only ' . ($status === 'pending' ? pill('Waiting for approval', 'warn') : ($status === 'rejected' ? pill('Not approved', 'bad') : '')) . '</h3>';
        echo '<p>You can see the records. To make changes in ' . e($label) . ', you need the Owner\'s permission.</p>';
        
        if ($status === 'pending') 
            
            echo '<p><small>Your request was sent on ' . e(dt($row['created_at'])) . '.</small></p><div><a class="btn" href="' . e($page) . '">Check again</a></div>';
        
        else 
            
            echo '<form method="post" class="grid">' . hidden('request_access') . field('Why do you need access?', 'reason', 'text', 'required maxlength="255"') . '<div class="wide"><button class="btn primary">Request access</button></div></form>';
            echo '</article>';

    }

    // ── HTML helpers ────────────────────────────────────────────────────────
    function e($v): string { 
        
        return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); 
        
    }

    function peso($n): string { 
        
        return '₱' . number_format((float)$n, 2); 
        
    }

    function dt(?string $v, string $f = 'M j, Y g:i A'): string { 
        
        return $v ? date($f, strtotime($v)) : '—'; 
        
    }

    function pill(string $text, string $tone = ''): string { 
        
        return '<span class="pill ' . e($tone) . '">' . e($text) . '</span>'; 
        
    }

    function hidden(string $action, array $more = []): string {
        
        $h = '<input type="hidden" name="csrf" value="' . e($_SESSION['ft_csrf']) . '"><input type="hidden" name="action" value="' . e($action) . '">';
        
        foreach ($more as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
        
        return $h;
    
    }
    /** Maliit na form na isang button lang */
    function btn(string $action, array $data, string $label, string $class = '', string $confirm = ''): string {

        if (readonly_page()) 
            
            return '';
        
        $c = $confirm ? ' data-confirm="' . e($confirm) . '"' : '';
        
        return '<form method="post" class="inline"' . $c . '>' . hidden($action, $data) . '<button class="btn ' . e($class) . '">' . e($label) . '</button></form>';

    }

    function readonly_page(): bool { 
        
        global $READONLY; 
        
        return !empty($READONLY); 
        
    }

    /** Button na nagbubukas ng form; walang lalabas kung walang form */
    function drop(string $label, string $form, string $class = ''): string {

        return $form === '' ? '' : '<details><summary class="btn ' . e($class) . '">' . e($label) . '</summary>' . $form . '</details>';
    
    }
    
    function field(string $label, string $name, string $type = 'text', string $attr = 'required', $value = ''): string {
        
        $input = $type === 'textarea'
            ? "<textarea name=\"$name\" rows=\"3\" $attr>" . e($value) . '</textarea>'
            : "<input type=\"$type\" name=\"$name\" value=\"" . e($value) . "\" $attr>";
        
        return '<label class="field' . ($type === 'textarea' ? ' wide' : '') . '"><span>' . e($label) . '</span>' . $input . '</label>';
    
    }
    
    function select(string $label, string $name, array $options, $selected = '', string $attr = 'required'): string {
        
        $h = '<label class="field"><span>' . e($label) . "</span><select name=\"$name\" $attr>";
        
        foreach ($options as $v => $t) 
            
            $h .= '<option value="' . e($v) . '"' . ((string)$v === (string)$selected ? ' selected' : '') . '>' . e($t) . '</option>';
        
        return $h . '</select></label>';

    }

    
    function person_label(array $s): string {
        
        return $s['full_name'] . ' · ' . branch_name($s['branch']) . ($s['login'] !== '' ? ' (login: ' . $s['login'] . ')' : ' (no login account)');
    
    }

    function staff_options(array $staff, bool $blank = false): array {

        $o = $blank ? ['' => '— Select —'] : [];
        
        foreach ($staff as $s) 
            
            $o[$s['id']] = person_label($s);
        
        return $o;

    }
    function panel(string $title, string $body, bool $open = false): void {
        
        if ($body === '') 
            
            return;
        
        echo '<details class="panel"' . ($open ? ' open' : '') . '><summary>' . e($title) . '</summary><div class="panel-body">' . $body . '</div></details>';
    
    }
    
    function form(string $action, string $fields, string $submit = 'Save', array $data = [], string $extra = ''): string {
        
        if (readonly_page()) 
            
            return '';
        
        return "<form method=\"post\" class=\"grid\" $extra>" . hidden($action, $data) . $fields . '<div class="wide"><button class="btn primary">' . e($submit) . '</button></div></form>';
    
    }

    /** Table na nagiging cards sa phone. Ang cells ay HTML na (naka-escape na dapat). */
    function table(array $heads, array $rows, string $empty = 'Nothing here yet.'): void {
        
        if (!$rows) { 
            
            echo '<div class="empty">' . e($empty) . '</div>'; 
            
            return; 
            
        }
        
        echo '<div class="table-card"><table><thead><tr>';
        
        foreach ($heads as $h) 
            
            echo '<th>' . e($h) . '</th>';
            echo '</tr></thead><tbody>';
        
        foreach ($rows as $r) {
            
            echo '<tr>';
            
            foreach (array_values($r) as $i => $c) 
                
                echo '<td data-label="' . e($heads[$i]) . '"><div>' . $c . '</div></td>';
            
            echo '</tr>';

        }

        echo '</tbody></table></div>';
        
    }

    function stats(array $items): void {
        
        echo '<div class="stats">';
        
        foreach ($items as $label => $v) 
            
            echo '<div class="stat"><span>' . e($label) . '</span><b>' . e($v) . '</b></div>';
        
        echo '</div>';
    
    }

    function heading(string $t): void { 
        
        echo '<h2>' . e($t) . '</h2>'; 
        
    }

    function tabs(array $tabs, string $current): void {
        
        echo '<div class="tabs">';
        
        foreach ($tabs as $k => $t) 
            
            echo '<a class="' . ($k === $current ? 'on' : '') . '" href="?tab=' . e($k) . '">' . e($t) . '</a>';
        
        echo '</div>';
    
     }

function ft_styles(): void { ?>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@600;700&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
<style>

    *,*::before,*::after {

        box-sizing:border-box;
        margin:0;
        padding:0

    }

    :root {

        --bg:#0b0b09;
        --surface:#131310;
        --card:#1a1a16;
        --border:#2c2c24;
        --gold:#c9a84c;
        --gold-dim:#8a6f2e;
        --green:#4a7a3a;
        --green-lt:#6aaa52;
        --cream:#f0ead8;
        --muted:#8c8c76;
        --text:#e8e4d8;
        --red:#c0392b;
        --amber:#d4820a;
        --blue:#60a5fa

    }

    html,body {

        max-width:100%;
        overflow-x:clip

    }

    body {

        font-family:'Jost',sans-serif;
        background:var(--bg);
        color:var(--text);
        min-height:100vh;
        font-size:14px;
        color-scheme:dark

    }

    a {

        color:var(--gold)

    }

    :root {

        --sidebar-w:240px

    }

    #sidebar {

        position:fixed;
        inset:0 auto 0 0;
        width:var(--sidebar-w);
        background:var(--surface);
        border-right:1px solid var(--border);
        display:flex;
        flex-direction:column;
        z-index:200;
        overflow:hidden

    }

    .sb-brand {

        display:flex;
        align-items:center;
        gap:12px;
        padding:20px 16px 18px;
        border-bottom:1px solid var(--border);
        min-height:72px

    }

    .sb-icon {

        width:36px;
        height:36px;
        border:1px solid rgba(192,57,43,0.4);
        border-radius:50%;
        display:flex;
        align-items:center;
        justify-content:center;
        flex-shrink:0

    }

    .sb-title {

        font-family:'Cormorant Garamond',serif;
        font-size:16px;
        font-weight:600;
        color:var(--cream)

    }

    .sb-title span {

        color:#e05a5a

    }

    .sb-sub {

        font-size:10px;
        letter-spacing:0.14em;
        text-transform:uppercase;
        color:var(--muted);
        margin-top:2px

    }

    .sb-nav {

        flex:1;
        padding:14px 10px;
        display:flex;
        flex-direction:column;
        gap:2px;
        overflow-y:auto

    }

    .sb-nav-label {

        font-size:9px;
        letter-spacing:0.2em;
        text-transform:uppercase;
        color:var(--muted);
        padding:10px 10px 4px

    }

    .nav-item {

        display:flex;
        align-items:center;
        gap:12px;
        padding:11px 12px;
        border-radius:6px;
        text-decoration:none;
        color:var(--muted);
        font-size:13.5px;
        font-weight:400;
        transition:background 0.18s,color 0.18s;
        white-space:nowrap

    }

    .nav-item:hover {

        background:rgba(255,255,255,0.04);
        color:var(--text)

    }

    .nav-item.active {

        background:rgba(192,57,43,0.1);
        color:#e05a5a

    }

    .nav-icon {

        width:20px;
        height:20px;
        display:flex;
        align-items:center;
        justify-content:center;
        flex-shrink:0

    }

    .sb-footer {

        padding:10px;
        border-top:1px solid var(--border)

    }

    .nav-item.logout {

        color:#e05a5a

    }

    .nav-item.logout:hover {

        background:rgba(224,90,90,0.08)

    }

    .sb-nav {

        overflow-y:auto

    }

    .nav-badge {

        margin-left:auto;
        background:var(--red);
        color:#fff;
        border-radius:10px;
        padding:1px 7px;
        font-size:10px

    }

    /* ── Dropdown groups ── */

    .nav-toggle {

        width:100%;
        background:none;
        border:none;
        font-family:'Jost',sans-serif;
        cursor:pointer;
        text-align:left

    }

    .nav-chevron {

        margin-left:auto;
        display:flex;
        transition:transform 0.3s ease

    }

    .nav-group.open > .nav-toggle .nav-chevron {

        transform:rotate(180deg)

    }

    .nav-group.open > .nav-toggle {

        color:var(--text)

    }

    .nav-group.has-active > .nav-toggle {

        color:#e05a5a

    }

    .nav-sub {

        display:grid;
        grid-template-rows:0fr;
        transition:grid-template-rows 0.35s ease

    }

    .nav-group.open > .nav-sub {

        grid-template-rows:1fr

    }

    .nav-sub-inner {

        overflow:hidden;
        min-height:0;
        display:flex;
        flex-direction:column;
        gap:2px;
        margin-left:22px;
        border-left:1px solid var(--border);
        visibility:hidden;
        opacity:0;
        transition:opacity 0.3s ease, visibility 0.35s

    }

    .nav-group.open > .nav-sub > .nav-sub-inner {

        visibility:visible;
        opacity:1

    }

    .nav-sub .nav-item {

        padding:9px 12px 9px 18px;
        font-size:13px

    }

    .nav-sub .nav-icon {

        width:18px;
        height:18px

    }

    .nav-sub .nav-icon svg {

        width:15px;
        height:15px

    }

    .nav-group.open > .nav-toggle .nav-badge {

        display:none

    }

    .sb-nav {

        min-height:0

    }

    .sb-nav>* {

        flex-shrink:0

    }

    .sb-close {

        margin-left:auto

    }

    .sb-nav>a[href="receipt-payment-salary.php"] {

        gap:8px;
        padding-right:8px;
        font-size:12.5px

    }

    #main {

        margin-left:240px;
        min-width:0

    }

    .topbar {

        position:sticky;
        top:0;
        z-index:100;
        background:rgba(11,11,9,.94);
        border-bottom:1px solid var(--border);
        padding:0 32px;
        min-height:64px;
        display:flex;
        align-items:center;
        gap:14px

    }

    .topbar>div {

        flex:1;
        min-width:0

    }

    .topbar-sub {

        font-size:10px;
        letter-spacing:.2em;
        text-transform:uppercase;
        color:#e05a5a

    }

    h1 {

        font-family:'Cormorant Garamond',serif;
        font-size:23px;
        color:var(--cream);
        line-height:1.2

    }

    .who {

        font-size:12.5px;
        color:var(--muted)

    }

    .who b {

        color:var(--gold);
        font-weight:500

    }

    .page {

        padding:26px 32px 60px;
        max-width:1300px;
        display:flex;
        flex-direction:column;
        gap:20px

    }

    .page>* {

        min-width:0

    }

    h2 {

        font-family:'Cormorant Garamond',serif;
        font-size:20px;
        color:var(--cream);
        margin-top:6px

    }

    .sb-close {

        display:none

    }

    .menu-btn {

        display:none;
        background:none;
        border:1px solid var(--border);
        color:var(--cream);
        border-radius:8px;
        cursor:pointer;
        width:42px;
        height:42px;
        font-size:18px;
        flex:none

    }

    #overlay {

        position:fixed;
        inset:0;
        background:rgba(0,0,0,.65);
        z-index:199;
        display:none

    }

    .flash {

        padding:12px 16px;
        border-radius:6px;
        border:1px solid

    }

    .flash.ok {

        color:var(--green-lt);
        border-color:var(--green);
        background:rgba(74,122,58,.12)

    }

    .flash.err {

        color:#ff8a80;
        border-color:var(--red);
        background:rgba(192,57,43,.12)

    }

    .stats {

        display:grid;
        grid-template-columns:repeat(auto-fit,minmax(min(170px,45%),1fr));
        gap:12px

    }

    .stat,.panel,.table-card,.item,.empty {

        background:var(--card);
        border:1px solid var(--border);
        border-radius:8px

    }

    .stat {

        padding:15px 17px;
        border-top:2px solid var(--gold-dim);
        min-width:0

    }

    .stat span {

        font-size:10px;
        letter-spacing:.1em;
        text-transform:uppercase;
        color:var(--muted)

    }

    .stat b {

        display:block;
        font-family:'Cormorant Garamond',serif;
        font-size:26px;
        color:var(--cream);
        overflow-wrap:anywhere;
        font-variant-numeric:lining-nums

    }

    .panel summary {

        padding:15px 18px;
        cursor:pointer;
        color:var(--gold);
        font-weight:500

    }

    .panel-body {

        padding:18px;
        border-top:1px solid var(--border)

    }

    .grid {

        display:grid;
        grid-template-columns:repeat(auto-fit,minmax(min(210px,100%),1fr));
        gap:14px;
        align-items:end

    }

    .wide {

        grid-column:1/-1

    }

    .field {

        display:flex;
        flex-direction:column;
        gap:5px;
        min-width:0

    }

    .field>span,legend {

        font-size:11px;
        letter-spacing:.08em;
        text-transform:uppercase;
        color:var(--muted)

    }

    input,select,textarea {

        width:100%;
        min-width:0;
        background:var(--surface);
        border:1px solid var(--border);
        border-radius:5px;
        color:var(--cream);
        font:inherit;
        padding:10px 12px;
        min-height:42px

    }

    input:focus,select:focus,textarea:focus,.btn:focus-visible {

        outline:2px solid var(--gold);
        outline-offset:1px

    }

    input[type=checkbox] {

        width:18px;
        height:18px;
        min-height:0;
        accent-color:var(--green)

    }

    fieldset {

        border:none;
        min-width:0

    }

    .checks {

        display:flex;
        flex-wrap:wrap;
        gap:8px;
        margin-top:6px;
        max-height:190px;
        overflow-y:auto

    }

    .check {

        display:flex;
        align-items:center;
        gap:8px;
        border:1px solid var(--border);
        border-radius:5px;
        padding:9px 12px

    }

    .btn {

        display:inline-flex;
        align-items:center;
        justify-content:center;
        gap:6px;
        min-height:38px;
        padding:8px 15px;
        border-radius:5px;
        border:1px solid var(--border);
        background:transparent;
        color:var(--text);
        font:500 12.5px 'Jost',sans-serif;
        cursor:pointer;
        text-decoration:none

    }

    .btn:hover {

        border-color:var(--gold-dim);
        color:var(--gold)

    }

    .btn.primary {

        background:var(--green);
        border-color:var(--green);
        color:#fff

    }

    .btn.danger {

        color:#ff8a80;
        border-color:rgba(192,57,43,.5)

    }

    .inline {

        display:inline-block;
        margin:2px

    }

    .row {

        display:flex;
        flex-wrap:wrap;
        gap:8px;
        align-items:end

    }

    .row .field {

        flex:1 1 150px;
        max-width:240px

    }

    .table-card {

        overflow-x:auto

    }

    table {

        width:100%;
        border-collapse:collapse

    }

    th {

        font-size:10px;
        letter-spacing:.12em;
        text-transform:uppercase;
        color:var(--muted);
        text-align:left;
        font-weight:500

    }

    th,td {

        padding:11px 14px;
        border-bottom:1px solid var(--border);
        vertical-align:top;
        overflow-wrap:break-word

    }

    tr:last-child td {

        border-bottom:none

    }

    td small,.item small {

        display:block;
        color:var(--muted);
        font-size:12px

    }

    .pill {

        display:inline-block;
        padding:2px 9px;
        border-radius:3px;
        font-size:10px;
        font-weight:600;
        letter-spacing:.06em;
        text-transform:uppercase;
        background:rgba(255,255,255,.07);
        color:var(--muted)

    }

    .pill.good {

        background:rgba(74,122,58,.18);
        color:var(--green-lt)

    }

    .pill.warn {

        background:rgba(212,130,10,.15);
        color:var(--amber)

    }

    .pill.bad {

        background:rgba(192,57,43,.18);
        color:#ff8a80

    }

    .pill.info {

        background:rgba(59,130,246,.15);
        color:var(--blue)

    }

    .item {

        padding:18px;
        display:flex;
        flex-direction:column;
        gap:10px;
        min-width:0;
        overflow-wrap:anywhere

    }

    .item h3 {

        font-size:16px;
        font-weight:500;
        color:var(--cream)

    }

    .body-text {

        white-space:pre-wrap;
        line-height:1.6

    }

    .empty {

        border-style:dashed;
        padding:32px 18px;
        text-align:center;
        color:var(--muted)

    }

    .tabs {

        display:flex;
        gap:6px;
        overflow-x:auto;
        padding-bottom:4px

    }

    .tabs a {

        flex:none;
        padding:9px 16px;
        border:1px solid var(--border);
        border-radius:20px;
        text-decoration:none;
        color:var(--muted);
        font-size:13px

    }

    .tabs a.on {

        background:rgba(201,168,76,.14);
        border-color:var(--gold);
        color:var(--gold)

    }

    .photos {

        display:flex;
        flex-wrap:wrap;
        gap:8px

    }

    .photos img {

        width:96px;
        height:96px;
        object-fit:cover;
        border-radius:6px;
        border:1px solid var(--border)

    }

    @media(max-width:1024px) {

        #sidebar {

            width:min(270px,86vw);
            transform:translateX(-105%);
            visibility:hidden;
            transition:transform .3s,visibility 0s .3s;
            height:100dvh

        }

        body.sb-open {

            overflow:hidden

        }

        body.sb-open #sidebar {

            transform:none;
            visibility:visible;
            transition:transform .3s

        }

        body.sb-open #overlay {

            display:block

        }

        #main {

            margin-left:0

        }

        .menu-btn {

            display:inline-block

        }

        .sb-close {

            display:flex;
            margin-left:auto;
            flex:none;
            width:32px;
            height:32px;
            align-items:center;
            justify-content:center;
            border:1px solid var(--border);
            border-radius:50%;
            background:transparent;
            color:var(--muted);
            cursor:pointer

        }

        .topbar {

            padding:0 18px

        }

        .page {

            padding:20px 20px 50px

        }

    }

    @media(max-width:700px) {

        input,select,textarea {

            font-size:16px

        }

        .who {

            display:none

        }

        .topbar {

            padding:0 12px

        }

        .page {

            padding:16px 12px 44px

        }

        h1 {

            font-size:19px

        }

    }

    @media(max-width:900px) {

        .table-card {

            background:none;
            border:none;
            overflow:visible

        }

        table,tbody,tr,td {

            display:block

        }

        thead {

            display:none

        }

        tbody tr {

            background:var(--card);
            border:1px solid var(--border);
            border-radius:8px;
            padding:4px 14px;
            margin-bottom:10px

        }

        td {

            display:flex;
            justify-content:space-between;
            gap:14px;
            padding:10px 0

        }

        td::before {

            content:attr(data-label);
            flex:0 0 34%;
            font-size:10px;
            letter-spacing:.1em;
            text-transform:uppercase;
            color:var(--muted);
            padding-top:3px

        }

        td>div {

            flex:1;
            min-width:0;
            text-align:right;
            overflow-wrap:anywhere

        }

    }

    @media(max-width:700px) {

        .row .field {

            max-width:none

        }

        .btn {

            min-height:42px

        }

        .grid .btn.primary {

            width:100%

        }

    }

    /* Manipis at halos hindi nakikitang scrollbar sa sidebar */

    .sb-nav {

        scrollbar-width:thin;
        scrollbar-color:transparent transparent;
        transition:scrollbar-color .3s

    }

    .sb-nav:hover {

        scrollbar-color:rgba(255,255,255,0.12) transparent

    }

    .sb-nav::-webkit-scrollbar {

        width:4px

    }

    .sb-nav::-webkit-scrollbar-track {

        background:transparent

    }

    .sb-nav::-webkit-scrollbar-thumb {

        background:transparent;
        border-radius:4px

    }

    .sb-nav:hover::-webkit-scrollbar-thumb {

        background:rgba(255,255,255,0.12)

    }

    .sb-nav::-webkit-scrollbar-thumb:hover {

        background:rgba(224,90,90,0.5)

    }

</style>
<?php }

    /** Mga value na kailangan ng sidebar (kapareho ng admin-dashboard.php) */
    function sidebar_state(): array {

        global $ME;
        
        $count = function (string $sql, array $p = []): int { 
            
            try { 
                
                return (int)val($sql, $p); 
                
            } catch (Throwable $e) { 
                
                return 0; 
                
            } 
            
        };
        
        $page = basename($_SERVER['SCRIPT_NAME']);
        $owner = $ME['role'] === 'owner';

        return [
            
            'currentPage' => $page, 
            'isOwner' => $owner,
            'ordOpen' => in_array($page, ['admin-orders.php', 'admin-delivery.php'], true),
            'invOpen' => in_array($page, ['admin-inventory.php', 'admin-products.php'], true),
            'attOpen' => in_array($page, ['admin-attendance.php', 'admin-leave-overtime.php'], true),
            'dlvPendingCount' => $count("SELECT COUNT(*) FROM orders WHERE service_type = 'delivery' AND status = 'pending'"),
            'pendingCount' => $owner ? $count("SELECT COUNT(*) FROM leave_requests WHERE status = 'pending'") + $count("SELECT COUNT(*) FROM overtime_requests WHERE status = 'pending'") : 0,
            'toConfirm' => $owner ? 0 : $count("SELECT COUNT(*) FROM payroll p JOIN employees e ON e.id = p.employee_id WHERE e.admin_id = ? AND p.status = 'paid' AND p.received_at IS NULL", [$ME['id']]),
        
        ];

    }

function layout_start(string $title): void {

    global $ME, $conn;
    
    extract(sidebar_state());
    
    $flash = $_SESSION['ft_flash'] ?? null; 
    
        unset($_SESSION['ft_flash']);
    
    [$nw, $np] = mine('employee_id');
    
    run("UPDATE ft_notifications SET read_at = NOW() WHERE read_at IS NULL AND link = ? AND $nw", array_merge([basename($_SERVER['SCRIPT_NAME'])], $np));
    
    ?><!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> — SIPPERÉ Café</title><?php ft_styles(); ?></head><body>
<div id="overlay"></div>
<aside id="sidebar" aria-label="Admin navigation">
    <div class="sb-brand">
        <div class="sb-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#e05a5a" stroke-width="1.5"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg></div>
        <div><div class="sb-title">SIPPERÉ <span>Café</span></div><div class="sb-sub">Admin Panel</div></div>
        <button type="button" class="sb-close" id="sbClose" aria-label="Close menu">&#10005;</button>
    </div>
<nav class="sb-nav">
    
    <?php include __DIR__ . '/admin-nav.php'; ?>

    <?php include __DIR__ . '/features-menu.php'; ?>

    <div class="sb-nav-label">Site</div>
    <a href="../order-type.php" class="nav-item" target="_blank">
        <span class="nav-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/></svg></span>
        View Menu
    </a>
    </nav>
    <div class="sb-footer">
        <a href="admin-logout.php" class="nav-item logout">
            <span class="nav-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/></svg></span>
            Logout
        </a>
    </div>
</aside>
<div id="main">
  <header class="topbar">
    <button type="button" class="menu-btn" id="menuBtn" aria-label="Open menu" aria-expanded="false" aria-controls="sidebar">&#9776;</button>
    <div><div class="topbar-sub">Admin Panel</div><h1><?= e($title) ?></h1></div>
    <span class="who">Logged in as <b><?= e($ME['name']) ?></b></span>
  </header>
  <main class="page">
    <?php if ($flash): ?><div class="flash <?= e($flash[0]) ?>" role="status"><?= e($flash[1]) ?></div><?php endif; ?>
    <?php access_notice(); ?>
    <?php if (!my_branches() && in_array(basename($_SERVER['SCRIPT_NAME']), ['admin-shifts.php', 'admin-cash.php', 'admin-expenses.php'], true)): ?><div class="flash err">Your account has no branch yet. Ask the Owner to add you in Payroll &amp; Employees with your login account and branch.</div><?php endif;
}

function layout_end(): void { ?>
  </main>
</div>
<script>

    (function(){

        document.querySelectorAll('.nav-toggle').forEach(function(t) {
            
            t.addEventListener('click',function() {
                
                t.setAttribute('aria-expanded',t.closest('.nav-group').classList.toggle('open'))
            
            }
        
            )
        
        }
    
        );

        var b=document.body,m=document.getElementById('menuBtn');

        function set(o) {
            
            b.classList.toggle('sb-open',o);
            m.setAttribute('aria-expanded',o)
        
        }

        m.addEventListener('click',function(){
            
            set(true)
        
        }
    
        );

    ['overlay','sbClose'].forEach(function(i) {
        
        document.getElementById(i).addEventListener('click',function() {
            
            set(false)
        
        }
    
        )
    
    }

    );

    document.addEventListener('keydown',function(e) {
        
        if(e.key==='Escape')set(false)
        
    }

    );

    window.addEventListener('resize',function() {
        
        if(innerWidth>1024)
            
            set(false)
    }

    );

    document.addEventListener('submit',function(e) {

        var f=e.target;
        
        if(f.dataset.confirm&&!confirm(f.dataset.confirm)) {
            
            e.preventDefault();
            
            return
        
        }

        setTimeout(function() {
            
            f.querySelectorAll('button').forEach(function(x) {
                
                x.disabled=true
            
            }
        
            )
        
        },0);

    }

    );

    window.addEventListener('pageshow',function() {
        
        document.querySelectorAll('button:disabled').forEach(function(x) {
            
            x.disabled=false
        
        }
    
        )
    
    }

    );

}

)

();
</script>
</body></html>
<?php }