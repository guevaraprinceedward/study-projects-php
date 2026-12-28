<?php

    /**
     * admin-delivery.php — LIVE staff queue + supply-chain dashboard for DELIVERY orders.
     *   pending           -> staff APPROVES and sets the preparation minutes (or rejects)
     *   preparing         -> staff marks READY when the order is done
     *   ready             -> staff DISPATCHES with a rider (name + phone)
     *   out_for_delivery  -> staff marks DELIVERED
     *
     * LIVE MODE: the page polls  admin-delivery.php?ajax=1  every 5 seconds and patches the
     * screen in place (no reload, typing in a form is never interrupted). Actions (approve,
     * ready, dispatch, deliver, reject) are also sent with fetch() and the screen updates instantly.
     * The customer still sees every step live on order-track.php.
     * 
     */
    include 'admin-config.php';
    requireAdmin();

    include_once __DIR__ . '/../delivery-lib.php';
    dlvEnsureSchema($conn);

    /* ───────────────────────── helpers ───────────────────────── */
    function dlvQ(mysqli $conn, string $sql): array {

        try { 
            
            $r = $conn->query($sql); 
                
            return $r ? $r->fetch_all(MYSQLI_ASSOC) : []; 
            
        }

        catch (Throwable $e) { 
            
            return []; 
            
        }

    }

    /** Handles one staff action from $_POST and returns the flash message. */
    function dlvAction(mysqli $conn): string {

        $id = (int)($_POST['id'] ?? 0);
        $do = (string)($_POST['do'] ?? '');
        $flash = '';

        if ($do === 'approve') {
            
            $min = max(1, min(240, (int)($_POST['minutes'] ?? 0)));
            $st = $conn->prepare(
                
                "UPDATE orders SET status='preparing', eta_minutes=?, approved_at=NOW(),
                eta_at = DATE_ADD(NOW(), INTERVAL ? MINUTE)
                WHERE id=? AND service_type='delivery' AND status='pending'");

            $st->bind_param('iii', $min, $min, $id);
            $st->execute(); $flash = $st->affected_rows ? "Order approved. Customer was told {$min} minutes." : 'Order was already handled.';

        } elseif ($do === 'ready') {

            $st = $conn->prepare(
                
                "UPDATE orders 
                 SET status='ready', ready_at=NOW() 
                 WHERE id=? 
                 AND service_type='delivery' 
                 AND status='preparing'"
                 
            );

            $st->bind_param('i', $id); $st->execute(); 
            $flash = $st->affected_rows ? 'Marked as ready for the rider.' : 'Nothing changed.';

        } elseif ($do === 'dispatch') {

            $rn = mb_substr(trim((string)($_POST['rider_name'] ?? '')), 0, 100);
            $rp = mb_substr(trim((string)($_POST['rider_phone'] ?? '')), 0, 20);

            if ($rn === '') { 
                
                $flash = 'Please enter the rider name.'; 
                
            }

            else {

                $st = $conn->prepare(
                    
                    "UPDATE orders 
                     SET status='out_for_delivery', dispatched_at=NOW(), rider_name=?, rider_phone=?
                     WHERE id=? 
                     AND service_type='delivery' 
                     AND status='ready'"
                     
                );

                $st->bind_param('ssi', $rn, $rp, $id); $st->execute();
                $flash = $st->affected_rows ? 'Out for delivery with ' . $rn . '.' : 'Nothing changed.';

            }

        } elseif ($do === 'deliver') {

            $st = $conn->prepare(
                
                "UPDATE orders 
                 SET status='completed', delivered_at=NOW() 
                 WHERE id=? 
                 AND service_type='delivery' 
                 AND status='out_for_delivery'
                 
            ");

            $st->bind_param('i', $id); 
            $st->execute(); $flash = $st->affected_rows ? 'Order delivered.' : 'Nothing changed.';

        } elseif ($do === 'reject') {

            $why = mb_substr(trim((string)($_POST['reason'] ?? '')), 0, 255) ?: 'The branch cannot accept this order right now.';
            $conn->begin_transaction();

            try {

                $st = $conn->prepare(
                    
                    "UPDATE orders 
                     SET status='cancelled', reject_reason=? 
                     WHERE id=? 
                     AND service_type='delivery' 
                     AND status 
                     IN ('pending','preparing','ready')
                     
                ");

                $st->bind_param('si', $why, $id); 
                $st->execute();
                
                if ($st->affected_rows) {                       // put the stock back (assumes checkout deducted it)

                    $q = $conn->prepare(
                        
                        "UPDATE products p 
                         JOIN order_items oi 
                         ON oi.product_id = p.id 
                         SET p.stock = p.stock + oi.quantity 
                         WHERE oi.order_id = ?
                         
                    ");

                    $q->bind_param('i', $id); 
                    $q->execute();
                    $flash = 'Order rejected. Stock returned.';

                } else $flash = 'Nothing changed.';

                $conn->commit();

            } catch (Throwable $e) { 
                
                $conn->rollback(); 
                $flash = 'Could not reject the order.'; 
                
            }

        }

        return $flash;
    
    }

    /** Everything the live screen needs, as one array (also what ?ajax=1 returns). */
    function dlvState(mysqli $conn, bool $history): array {

        $where = $history ? "o.status IN ('completed','cancelled')" : "o.status NOT IN ('completed','cancelled')";
        $order = $history ? 'o.id DESC LIMIT 50'
                        : "FIELD(o.status,'pending','preparing','ready','out_for_delivery'), o.scheduled_for ASC, o.id ASC";

        $rows = dlvQ($conn, 
        
            "SELECT o.*, UNIX_TIMESTAMP(o.created_at) 
            AS created_ts, UNIX_TIMESTAMP(o.eta_at) 
            AS eta_ts, UNIX_TIMESTAMP(o.dispatched_at) 
            AS disp_ts, UNIX_TIMESTAMP() 
            AS now_ts
            FROM orders o 
            WHERE o.service_type='delivery' 
            AND $where 
            ORDER BY $order
            
        ");

        // items for all listed orders in one query
        $items = [];

        if ($rows) {

            $ids = implode(',', array_map(fn($r) => (int)$r['id'], $rows));
            
            foreach (dlvQ($conn, "SELECT oi.order_id, oi.quantity, oi.spec, oi.item_note, oi.addons,
                                COALESCE(p.name, CONCAT('Product #', oi.product_id)) AS name
                                FROM order_items oi LEFT JOIN products p ON p.id = oi.product_id
                                WHERE oi.order_id IN ($ids)") as $it) {

                    $ad = json_decode((string)$it['addons'], true);
                    $ad = is_array($ad) ? array_values(array_filter(array_map(fn($a) => is_array($a) ? ($a['name'] ?? '') : $a, $ad))) : [];
                    $sp = trim(trim((string)$it['spec']) . ($ad ? ' · + ' . implode(', ', $ad) : ''), ' ·');

                    $items[(int)$it['order_id']][] = [

                        'q' => (int)$it['quantity'], 
                        'name' => (string)$it['name'], 
                        'spec' => $sp, 
                        'note' => (string)($it['item_note'] ?? ''),

                    ];

            }
            
        }

        $orders = [];
        $nowTs = time();
        
        foreach ($rows as $o) {

            $st = strtolower((string)$o['status']); $id = (int)$o['id'];
            $nowTs = (int)($o['now_ts'] ?? $nowTs);

            $orders[] = [

                'id' => $id, 'status' => $st, 'label' => dlvStatusLabel($st, 'delivery'),
                'code' => $o['receipt_code'] ?: ('#' . str_pad((string)$id, 5, '0', STR_PAD_LEFT)),
                'placed' => date('M j · g:i A', strtotime($o['created_at'])),
                'address' => (string)$o['delivery_address'],
                'phone' => (string)($o['delivery_phone'] ?: ($o['guest_phone'] ?? '')),
                'sched' => $o['scheduled_for'] ? date('D, M j · g:i A', strtotime($o['scheduled_for'])) : '',
                'payment' => ucfirst((string)($o['payment_method'] ?? 'cash')),
                'total' => (float)$o['total'],
                'eta_min' => (int)($o['eta_minutes'] ?? 0),
                'eta_fmt' => $o['eta_at'] ? date('g:i A', strtotime($o['eta_at'])) : '',
                'eta_ts' => $o['eta_ts'] ? (int)$o['eta_ts'] : 0,
                'created_ts' => (int)$o['created_ts'],
                'disp_ts' => $o['disp_ts'] ? (int)$o['disp_ts'] : 0,
                'rider' => (string)($o['rider_name'] ?? ''), 'rider_phone' => (string)($o['rider_phone'] ?? ''),
                'reason' => (string)($o['reject_reason'] ?? ''), 'notes' => (string)($o['notes'] ?? ''),
                'items' => $items[$id] ?? [],

            ];

        }

        // live counters (always the real queue, whatever tab is open)
        $cnt = array_column(dlvQ($conn, "SELECT status, COUNT(*) c FROM orders WHERE service_type='delivery'
                                        AND status IN ('pending','preparing','ready','out_for_delivery') GROUP BY status"), 'c', 'status');

        $counts = [
            
            'pending' => (int)($cnt['pending'] ?? 0), 
            'preparing' => (int)($cnt['preparing'] ?? 0),
            'ready' => (int)($cnt['ready'] ?? 0), 
            'out' => (int)($cnt['out_for_delivery'] ?? 0)
            
            
        ];

        // riders currently on the road (for the animated scene)
        $road = [];

        foreach (dlvQ($conn, "SELECT id, receipt_code, rider_name, delivery_address, UNIX_TIMESTAMP(dispatched_at) AS disp_ts
                            FROM orders 
                            WHERE service_type='delivery' 
                            AND status='out_for_delivery' 
                            ORDER BY dispatched_at 
                            ASC LIMIT 12") as $r) {

            $road[] = [
                
                'id' => (int)$r['id'], 
                'code' => $r['receipt_code'] ?: ('#' . str_pad((string)$r['id'], 5, '0', STR_PAD_LEFT)),
                'rider' => (string)$r['rider_name'], 
                'addr' => (string)$r['delivery_address'], 
                'disp_ts' => (int)$r['disp_ts']
                
            ];

        }

        // today
        $t = dlvQ($conn, 
        
        
            "SELECT COUNT(*) total, COALESCE(SUM(status='completed'),0) done, COALESCE(SUM(status='cancelled'),0) cancelled,
            COALESCE(SUM(CASE WHEN status='completed' THEN total END),0) revenue
            FROM orders WHERE service_type='delivery' 
            AND DATE(created_at)=CURDATE()")[0] ?? [];

        $today = [
            
            'total' => (int)($t['total'] ?? 0), 
            'done' => (int)($t['done'] ?? 0),
            'cancelled' => (int)($t['cancelled'] ?? 0), 
            'revenue' => (float)($t['revenue'] ?? 0)
            
        ];

        // stage timings — last 7 days of completed deliveries (minutes)
        $s = dlvQ($conn, 
        
            "SELECT COUNT(*) n,

                AVG(TIMESTAMPDIFF(SECOND, created_at,   approved_at))   / 60 AS approve,
                AVG(TIMESTAMPDIFF(SECOND, approved_at,  ready_at))      / 60 AS prep,
                AVG(TIMESTAMPDIFF(SECOND, ready_at,     dispatched_at)) / 60 AS wait,
                AVG(TIMESTAMPDIFF(SECOND, dispatched_at, delivered_at)) / 60 AS transit,
                AVG(TIMESTAMPDIFF(SECOND, created_at,   delivered_at))  / 60 AS total,
                AVG(ready_at <= eta_at) * 100 AS ontime

            FROM orders WHERE service_type='delivery' 
            AND status='completed' AND delivered_at IS NOT NULL
            AND approved_at IS NOT NULL AND ready_at IS NOT NULL AND dispatched_at IS NOT NULL
            AND created_at >= (NOW() - INTERVAL 7 DAY)")[0] ?? [];

        $r1 = fn($k) => isset($s[$k]) && $s[$k] !== null ? round((float)$s[$k], 1) : null;
        
        $stages = [
            
            'n' => (int)($s['n'] ?? 0), 
            'approve' => $r1('approve'), 
            'prep' => $r1('prep'), 
            'wait' => $r1('wait'),
            'transit' => $r1('transit'), 
            'total' => $r1('total'), 
            'ontime' => $r1('ontime')
            
        ];

        // orders per hour today
        $hourly = array_fill(0, 24, 0);

        foreach (dlvQ($conn, 
        
            "SELECT HOUR(created_at) h, COUNT(*) c 
            FROM orders
            WHERE service_type='delivery' 
            AND DATE(created_at)=CURDATE() 
            GROUP BY HOUR(created_at)") as $r) {

                $hourly[(int)$r['h']] = (int)$r['c'];

        }

        // best sellers today
        $top = array_map(fn($r) => ['name' => $r['name'], 'q' => (int)$r['q']],
            dlvQ($conn, 
            
                " SELECT COALESCE(p.name, CONCAT('Product #', oi.product_id)) AS name, SUM(oi.quantity) AS q
                FROM order_items oi 
                JOIN orders o 
                ON o.id = oi.order_id 
                LEFT JOIN products p 
                ON p.id = oi.product_id
                WHERE o.service_type='delivery' 
                AND o.status <> 'cancelled' 
                AND DATE(o.created_at)=CURDATE()
                GROUP BY oi.product_id, p.name 
                ORDER BY q 
                DESC LIMIT 5"
                
        )
                
        );

        // stock watch: low stock OR used by orders still in the kitchen pipeline
        $stock = array_map(fn($r) => ['name' => $r['name'], 'stock' => (int)$r['stock'], 'committed' => (int)$r['committed']],
            dlvQ($conn, "SELECT p.name, p.stock, COALESCE(c.q,0) AS committed
                        FROM products p
                        LEFT JOIN (SELECT oi.product_id, SUM(oi.quantity) q FROM order_items oi JOIN orders o ON o.id = oi.order_id
                                    WHERE o.service_type='delivery' AND o.status IN ('pending','preparing','ready')
                                    GROUP BY oi.product_id) c ON c.product_id = p.id
                        WHERE p.stock <= 10 OR c.q IS NOT NULL
                        ORDER BY p.stock ASC, committed DESC LIMIT 8"));

        return ['now' => $nowTs, 'counts' => $counts, 'today' => $today, 'stages' => $stages, 'hourly' => $hourly,
                'top' => $top, 'stock' => $stock, 'road' => $road, 'orders' => $orders];
                
    }

    /* ───────────────────────── requests ───────────────────────── */
    $isAjax  = isset($_GET['ajax']) || isset($_POST['ajax']);
    $history = ($_GET['view'] ?? '') === 'done';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {

        $flash = dlvAction($conn);
        
        if ($isAjax) {
            
            session_write_close();
            header('Content-Type: application/json; charset=utf-8');
            
            echo json_encode( [
                
                'ok' => true, 
                'flash' => $flash, 
                'state' => dlvState($conn, $history)], JSON_INVALID_UTF8_SUBSTITUTE);
            
                exit();
        
        }

        $_SESSION['dlv_flash'] = $flash;
        header('Location: admin-delivery.php' . (isset($_GET['view']) ? '?view=' . urlencode($_GET['view']) : '')); 
        
            exit();

    }

    if ($isAjax) {

        session_write_close();                       // don't hold the session lock while polling
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(dlvState($conn, $history), JSON_INVALID_UTF8_SUBSTITUTE);

        exit();
    
    }

    /* ── Sidebar/topbar context (same pattern as admin-dashboard.php) ── */
    $currentPage  = basename($_SERVER['PHP_SELF']);
    $isOwner      = ($_SESSION['admin']['role'] ?? '') === 'owner';
    $invOpen      = in_array($currentPage, ['admin-inventory.php', 'admin-products.php']);
    $attOpen      = in_array($currentPage, ['admin-attendance.php', 'admin-leave-overtime.php']);
    $ordOpen      = in_array($currentPage, ['admin-orders.php', 'admin-delivery.php']);

    $pendingCount = 0;

    if ($isOwner) {

        try {

            $pendingCount += (int)$conn->query("SELECT COUNT(*) c FROM leave_requests WHERE status='pending'")->fetch_assoc()['c'];
            $pendingCount += (int)$conn->query("SELECT COUNT(*) c FROM overtime_requests WHERE status='pending'")->fetch_assoc()['c'];
        
        } catch (Throwable $e) { 
            
            $pendingCount = 0; 
            
        }

    }

    $toConfirm = 0;

    if (!$isOwner) {
        
        try {

            $conn->query("ALTER TABLE payroll ADD COLUMN IF NOT EXISTS received_at TIMESTAMP NULL DEFAULT NULL");
            $myEmpAdminId = (int)($_SESSION['admin']['id'] ?? 0);

            $toConfirm = (int)$conn->query("

                SELECT COUNT(*) c FROM payroll p
                JOIN employees e ON e.id = p.employee_id
                WHERE e.admin_id = $myEmpAdminId AND p.status = 'paid' AND p.received_at IS NULL

            ")->fetch_assoc()['c'];

        } catch (Throwable $e) { 
                
        
            $toConfirm = 0; 
            
        }

    }

    $flash = '';

    if (!empty($_SESSION['dlv_flash'])) { 
        
        $flash = $_SESSION['dlv_flash']; 
        
        unset($_SESSION['dlv_flash']); 
        
    }

    $state      = dlvState($conn, $history);
    $cntPending = $state['counts']['pending'];
    $jsonFlags  = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<title>Delivery Orders — SIPPERÉ Café</title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,400;0,600;0,700;1,400&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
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
        --gold-pale:rgba(201,168,76,0.08);
        --green:#4a7a3a;
        --green-lt:#6aaa52;
        --cream:#f0ead8;
        --muted:#6b6b58;
        --text:#e8e4d8;
        --red:#c0392b;
        --red-pale:rgba(192,57,43,0.1);
        --amber:#d4820a;
        --amber-pale:rgba(212,130,10,0.1);
        --blue:#5b8fd4;
        --blue-pale:rgba(91,143,212,0.1);
        --purple:#9b7be0;
        --purple-pale:rgba(155,123,224,0.1);
        --sidebar-w:240px
    
    }

    html {
        
        scroll-behavior:smooth
    
    }

    body {
        
        font-family:'Jost',sans-serif;
        background:var(--bg);
        color:var(--text);
        min-height:100vh;
        display:flex;
        overflow-x:hidden
    
    }

    /* ══ SIDEBAR (same shell as admin-dashboard.php) ══ */
    #sidebar {
        
        position:fixed;
        top:0;
        left:0;
        height:100vh;
        height:100dvh;
        width:var(--sidebar-w);
        background:var(--surface);
        border-right:1px solid var(--border);
        display:flex;
        flex-direction:column;
        z-index:100;
        overflow:hidden;
        transition:transform .3s ease,visibility 0s
    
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

    .nav-badge {
        
        margin-left:auto;
        background:var(--red);
        color:#fff;
        border-radius:10px;
        padding:1px 7px;
        font-size:10px
    
    }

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

    /* ══ MAIN SHELL ══ */
    #mainContent {
        
        margin-left:var(--sidebar-w);
        flex:1;
        min-width:0;
        position:relative;
        z-index:1;
        display:flex;
        flex-direction:column
    
    }

    .topbar {
        
        position:sticky;
        top:0;
        z-index:100;
        background:rgba(11,11,9,0.9);
        backdrop-filter:blur(20px);
        border-bottom:1px solid var(--border);
        padding:0 32px;
        height:64px;
        display:flex;
        align-items:center;
        justify-content:space-between;
        flex-shrink:0
    
    }

    .topbar-sub {
        
        font-size:10px;
        letter-spacing:0.2em;
        text-transform:uppercase;
        color:#e05a5a
    
    }

    .topbar-title {
        
        font-family:'Cormorant Garamond',serif;
        font-size:22px;
        font-weight:600;
        color:var(--cream);
        white-space:nowrap;
        overflow:hidden;
        text-overflow:ellipsis
    
    }

    .topbar-right {
        
        display:flex;
        align-items:center;
        gap:10px;
        flex-shrink:0
    
    }

    .topbar-left {
        
        display:flex;
        align-items:center;
        gap:12px;
        min-width:0
    
    }

    .topbar-left > div {
        
        min-width:0
    
    }

    .burger {
        
        display:none;
        width:44px;
        height:44px;
        flex-shrink:0;
        align-items:center;
        justify-content:center;
        background:transparent;
        border:1px solid var(--border);
        border-radius:8px;
        color:var(--cream);
        cursor:pointer;
        margin-left:-6px
    
    }

    .burger:active {
        
        background:rgba(255,255,255,.06)
    
    }

    .nav-scrim {
        
        display:none
    
    }

    button,.btn,a {
        
        touch-action:manipulation;
        -webkit-tap-highlight-color:transparent
    
    }

    .topbar-period {
        
        display:inline-flex;
        align-items:center;
        gap:7px;
        font-size:11px;
        letter-spacing:0.1em;
        text-transform:uppercase;
        color:var(--muted);
        padding:5px 12px;
        border:1px solid var(--border);
        border-radius:20px
    
    }

    .live-dot {
        
        width:7px;
        height:7px;
        border-radius:50%;
        background:var(--green-lt);
        flex-shrink:0;
        animation:pulse 1.6s ease-in-out infinite;
        box-shadow:0 0 0 0 rgba(106,170,82,.6)
    
    }

    .live-dot.off {
        
        background:var(--red);
        animation:none
    
    }

    @keyframes pulse {
        
        0% {
            
            box-shadow:0 0 0 0 rgba(106,170,82,.55)
        
        }

        70% {
            
            box-shadow:0 0 0 7px rgba(106,170,82,0)
        
        }

        100% {
            
            box-shadow:0 0 0 0 rgba(106,170,82,0)
        
        }
    
    }

    .dash-body {
        
        padding:28px 32px 60px;
        display:flex;
        flex-direction:column;
        gap:26px;
        max-width:1300px;
        width:100%;
        margin:0 auto;
        min-width:0
    
    }

    /* ══ HERO: LIVE DELIVERY SCENE ══ */
    .scene-wrap {
        
        position:relative;
        border:1px solid var(--border);
        border-radius:8px;
        overflow:hidden;
        background:#0d0f1a
    
    }

    .scene-wrap svg {
        
        display:block;
        width:100%;
        height:auto
    
    }

    .scene-hud {
        
        position:absolute;
        top:14px;
        left:16px;
        display:flex;
        gap:8px;
        flex-wrap:wrap;
        z-index:2
    
    }

    .hud-chip {
        
        display:inline-flex;
        align-items:center;
        gap:7px;
        background:rgba(11,11,9,.72);
        backdrop-filter:blur(6px);
        border:1px solid var(--border);
        border-radius:20px;
        padding:5px 12px;
        font-size:11px;
        letter-spacing:.08em;
        text-transform:uppercase;
        color:var(--cream)
    
    }

    .hud-chip b {
        
        font-weight:600;
        color:var(--gold)
    
    }

    .scene-caption {
        
        position:absolute;
        right:16px;
        bottom:10px;
        z-index:2;
        font-size:10px;
        letter-spacing:.14em;
        text-transform:uppercase;
        color:var(--muted);
        text-align:right
    
    }

    .rider-list {
        
        display:none;
        flex-direction:column;
        gap:6px;
        padding:10px 12px 12px;
        background:var(--surface);
        border-top:1px solid var(--border)
    
    }

    /* animated bits inside the SVG */
    @keyframes spin {
        
        to {
            
            transform:rotate(360deg)
        
        }
    
    }

    @keyframes bob {
        
        0%,100% {
            
            transform:translateY(0)
        
        }

        50% {
            
            transform:translateY(-2px)
        
        }
    
    }

    @keyframes scrollL {
        
        to {
            
            transform:translateX(-1000px)
        
        }
    
    }

    @keyframes dashmove {
        
        to {
            
            stroke-dashoffset:-54
        
        }
    
    }

    @keyframes twinkle {
        
        0%,100% {
            
            opacity:.9
        
        }

        50% {
            
            opacity:.2
        
        }
    
    }

    @keyframes speedl {
        
        0% {
            
            opacity:0;
            transform:translateX(8px)
        
        }

        40% {
            
            opacity:.8
        
        }

        100% {
            
            opacity:0;
            transform:translateX(-14px)
        
        }
    
    }

    @keyframes pinbounce {
        
        0%,100% {
            
            transform:translateY(0)
        
        }

        50% {
            
            transform:translateY(-6px)
        
        }
    
    }

    @keyframes steam {
        
        0% {
            
            opacity:0;
            transform:translateY(4px)
        
        }

        40% {
            
            opacity:.7
        
        }

        100% {
            
            opacity:0;
            transform:translateY(-12px)
        
        }
    
    }

    @keyframes arrive {
        
        0% {
            
            opacity:0;
            transform:scale(.6)
        
        }

        100% {
            
            opacity:1;
            transform:scale(1)
        
        }
    
    }

    @keyframes glowpulse {
        
        0%,100% {
            
            opacity:.55
        
        }

        50% {
            
            opacity:.9
        
        }
    
    }

    .far {
        
        animation:scrollL 70s linear infinite
    
    }

    .road-dash {
        
        stroke-dasharray:30 24;
        animation:dashmove .9s linear infinite
    
    }

    .star {
        
        animation:twinkle 3s ease-in-out infinite
    
    }

    .wheel {
        
        animation:spin .45s linear infinite
    
    }

    .bob {
        
        animation:bob .35s ease-in-out infinite
    
    }

    .speed line {
        
        stroke:#e8e4d8;
        stroke-width:2;
        stroke-linecap:round;
        animation:speedl .7s linear infinite
    
    }

    .speed line:nth-child(2) {
        
        animation-delay:.2s
    
    }

    .speed line:nth-child(3) {
        
        animation-delay:.4s
    
    }

    .pin {
        
        animation:pinbounce 1.1s ease-in-out infinite
    
    }

    .steam path {
        
        animation:steam 2.2s ease-in-out infinite
    
    }

    .steam path:nth-child(2) {
        
        animation-delay:.7s
    
    }

    .steam path:nth-child(3) {
        
        animation-delay:1.4s
    
    }

    .cafe-glow {
        
        animation:glowpulse 4s ease-in-out infinite
    
    }

    .fairy {
        
        animation:twinkle 2.4s ease-in-out infinite
    
    }

    .rider {
        
        transition:transform 5s linear
    
    }

    .rider.parked .wheel,.rider.parked .bob,.rider.parked .speed line {
        
        animation:none
    
    }

    .rider.parked .speed {
        
        display:none
    
    }

    .rider.parked {
        
        opacity:.9
    
    }

    .tagtxt {
        
        font:600 10px 'Jost',sans-serif;
        fill:#f0ead8;
        letter-spacing:.06em
    
    }

    .tagsub {
        
        font:400 9px 'Jost',sans-serif;
        fill:#c9a84c
    
    }

    /* ══ STAT CARDS ══ */
    .stat-row {
        
        display:grid;
        grid-template-columns:repeat(4,1fr);
        gap:16px
    
    }

    .stat-row.kpi {
        
        grid-template-columns:repeat(5,1fr)
    
    }

    .stat-card {
        
        background:var(--card);
        border:1px solid var(--border);
        border-radius:6px;
        padding:20px 22px 18px;
        display:flex;
        flex-direction:column;
        gap:6px;
        position:relative;
        overflow:hidden
    
    }

    .stat-icon {
        
        width:38px;
        height:38px;
        border-radius:8px;
        display:flex;
        align-items:center;
        justify-content:center;
        background:var(--gold-pale);
        margin-bottom:4px;
        flex-shrink:0
    
    }

    .stat-icon.amber-bg {
        
        background:var(--amber-pale)
    
    }

    .stat-icon.blue-bg {
        
        background:var(--blue-pale)
    
    }

    .stat-icon.purple-bg {
        
        background:var(--purple-pale)
    
    }

    .stat-label {
        
        font-size:11px;
        letter-spacing:0.12em;
        text-transform:uppercase;
        color:var(--muted)
    
    }

    .stat-value {
        
        font-family:'Cormorant Garamond',serif;
        font-size:32px;
        font-weight:700;
        color:var(--cream);
        line-height:1
    
    }

    .stat-value.gold {
        
        color:var(--gold)
    
    }

    .stat-value small {
        
        font-size:15px;
        color:var(--muted);
        font-weight:500;
        margin-left:3px
    
    }

    .stat-sub {
        
        font-size:11px;
        color:var(--muted);
        margin-top:2px
    
    }

    .kpi .stat-card {
        
        padding:16px 18px
    
    }

    .kpi .stat-value {
        
        font-size:27px
    
    }

    .section-hd {
        
        display:flex;
        align-items:center;
        gap:10px;
        margin-bottom:16px
    
    }

    .section-hd-line {
        
        flex:1;
        height:1px;
        background:var(--border)
    
    }

    .section-title {
        
        font-family:'Cormorant Garamond',serif;
        font-size:18px;
        font-weight:600;
        color:var(--cream)
    
    }

    .section-link {
        
        font-size:12px;
        color:var(--gold);
        text-decoration:none;
        letter-spacing:0.06em;
        white-space:nowrap;
        cursor:pointer
    
    }

    .section-link:hover {
        
        text-decoration:underline
    
    }

    .section-tag {
        
        font-size:10px;
        letter-spacing:.14em;
        text-transform:uppercase;
        color:var(--muted)
    
    }

    /* ══ SUPPLY CHAIN PIPELINE ══ */
    .pipe {
        
        background:var(--card);
        border:1px solid var(--border);
        border-radius:6px;
        padding:26px 22px 40px;
        display:flex;
        align-items:stretch;
        gap:0;
        position:relative;
        overflow:hidden
    
    }

    .pnode {
        
        flex:0 1 150px;
        min-width:0;
        display:flex;
        flex-direction:column;
        align-items:center;
        text-align:center;
        gap:6px;
        position:relative
    
    }

    .pbubble {
        
        width:62px;
        height:62px;
        border-radius:50%;
        border:1.5px solid var(--border);
        display:flex;
        align-items:center;
        justify-content:center;
        background:var(--surface);
        position:relative;
        transition:all .3s
    
    }

    .pbubble svg {
        
        opacity:.85
    
    }

    .pcount {
        
        position:absolute;
        top:-6px;
        right:-6px;
        min-width:24px;
        height:24px;
        padding:0 6px;
        border-radius:12px;
        background:var(--surface);
        border:1.5px solid currentColor;
        font-size:12px;
        font-weight:600;
        display:flex;
        align-items:center;
        justify-content:center
    
    }

    .pnode.on .pbubble {
        
        box-shadow:0 0 0 0 currentColor;
        animation:ring 2s ease-out infinite
    
    }

    @keyframes ring {
        
        0% {
            
            box-shadow:0 0 0 0 rgba(201,168,76,.35)
        
        }

        100% {
            
            box-shadow:0 0 0 14px rgba(201,168,76,0)
        
        }
    
    }

    .pnode.c-pending {
        
        color:var(--amber)
    
    }

    .pnode.c-preparing {
        
        color:var(--gold)
    
    }

    .pnode.c-ready {
        
        color:var(--blue)
    
    }

    .pnode.c-out {
        
        color:var(--purple)
    
    }

    .pnode.c-done {
        
        color:var(--green-lt)
    
    }

    .pnode.on .pbubble {
        
        border-color:currentColor;
        background:rgba(255,255,255,.02)
    
    }

    .plabel {
        
        font-size:12px;
        letter-spacing:.1em;
        text-transform:uppercase;
        color:var(--cream);
        font-weight:500;
        margin-top:4px
    
    }

    .pavg {
        
        font-family:'Cormorant Garamond',serif;
        font-size:22px;
        font-weight:700;
        color:var(--cream);
        line-height:1
    
    }

    .pavg small {
        
        font-size:12px;
        color:var(--muted);
        font-family:'Jost',sans-serif;
        font-weight:400;
        margin-left:2px
    
    }

    .psub {
        
        font-size:10.5px;
        color:var(--muted);
        letter-spacing:.04em
    
    }

    .pbottle {
        
        position:absolute;
        top:-14px;
        left:50%;
        transform:translateX(-50%);
        background:var(--red);
        color:#fff;
        font-size:9px;
        letter-spacing:.12em;
        text-transform:uppercase;
        padding:2px 8px;
        border-radius:3px;
        white-space:nowrap;
        display:none
    
    }

    .pnode.bn .pbottle {
        
        display:block
    
    }

    .pnode.bn .pavg {
        
        color:#e05a5a
    
    }

    .plink {
        
        flex:1 1 16px;
        min-width:10px;
        position:relative;
        margin-top:30px;
        height:2px;
        background:var(--border);
        border-radius:2px;
        overflow:hidden
    
    }

    .plink.flow::after {
        
        content:'';
        position:absolute;
        inset:0 0 0 -22px;
        background:repeating-linear-gradient(90deg,var(--gold) 0 8px,transparent 8px 22px);
        animation:flowx 1s linear infinite
    
    }

    @keyframes flowx {
        
        from {
            
            transform:translateX(0)
        
        }

        to {
            
            transform:translateX(22px)
        
        }
    
    }

    @keyframes flowy {
        
        from {
            
            transform:translateY(0)
        
        }

        to {
            
            transform:translateY(14px)
        
        }
    
    }

    .pipe-foot {
        
        position:absolute;
        left:22px;
        right:22px;
        bottom:8px;
        font-size:10.5px;
        color:var(--muted);
        letter-spacing:.04em;
        display:flex;
        justify-content:space-between
    
    }

    /* ══ ANALYTICS GRID ══ */
    .grid3 {
        
        display:grid;
        grid-template-columns:1.4fr 1fr 1fr;
        gap:16px
    
    }

    .panel {
        
        background:var(--card);
        border:1px solid var(--border);
        border-radius:6px;
        padding:18px 20px;
        position:relative;
        overflow:hidden;
        min-width:0
    
    }

    .panel h4 {
        
        font-size:11px;
        letter-spacing:.14em;
        text-transform:uppercase;
        color:var(--muted);
        font-weight:500;
        margin-bottom:14px
    
    }

    .bars {
        
        display:flex;
        align-items:flex-end;
        gap:3px;
        height:110px
    
    }

    .bar {
        
        flex:1;
        background:var(--gold-dim);
        border-radius:2px 2px 0 0;
        min-height:2px;
        position:relative;
        transition:height .5s ease
    
    }

    .bar.now {
        
        background:var(--gold)
    
    }

    .bar.zero {
        
        background:var(--border)
    
    }

    .bar span {
        
        position:absolute;
        top:-15px;
        left:50%;
        transform:translateX(-50%);
        font-size:9.5px;
        color:var(--cream)
    
    }

    .bar-axis {
        
        display:flex;
        justify-content:space-between;
        font-size:9.5px;
        color:var(--muted);
        margin-top:6px
    
    }

    .rowline {
        
        display:flex;
        align-items:center;
        gap:10px;
        font-size:12.5px;
        padding:7px 0;
        border-bottom:1px dashed var(--border)
    
    }

    .rowline:last-child {
        
        border:none
    
    }

    .rowline .nm {
        
        flex:1;
        min-width:0;
        white-space:nowrap;
        overflow:hidden;
        text-overflow:ellipsis;
        color:var(--text)
    
    }

    .rowline .val {
        
        color:var(--cream);
        font-weight:500
    
    }

    .rowline .tiny {
        
        font-size:10.5px;
        color:var(--muted)
    
    }

    .meter {
        
        width:60px;
        height:5px;
        background:var(--border);
        border-radius:3px;
        overflow:hidden;
        flex-shrink:0
    
    }

    .meter i {
        
        display:block;
        height:100%;
        background:var(--green-lt);
        border-radius:3px
    
    }

    .meter i.low {
        
        background:var(--amber)
    
    }

    .meter i.crit {
        
        background:var(--red)
    
    }

    .empty-mini {
        
        font-size:12px;
        color:var(--muted);
        padding:14px 0;
        text-align:center
    
    }

    /* ══ FLASH / TOAST ══ */
    .flash {
        
        display:flex;
        align-items:center;
        gap:10px;
        background:var(--gold-pale);
        border:1px solid var(--gold-dim);
        color:var(--gold);
        padding:12px 16px;
        border-radius:5px;
        font-size:13px
    
    }

    #toast {
        
        position:fixed;
        right:24px;
        bottom:24px;
        z-index:300;
        display:flex;
        flex-direction:column;
        gap:10px;
        pointer-events:none
    
    }

    .toast {
        
        background:var(--card);
        border:1px solid var(--gold-dim);
        color:var(--cream);
        padding:12px 16px;
        border-radius:6px;
        font-size:13px;
        box-shadow:0 10px 30px rgba(0,0,0,.5);
        animation:arrive .3s ease;
        max-width:320px
    
    }

    .toast.new {
        
        border-color:var(--amber);
        background:#241d0c
    
    }

    .toast b {
        
        color:var(--gold)
    
    }

    /* ══ ORDER CARDS ══ */
    .orders-list {
        
        display:flex;
        flex-direction:column;
        gap:14px
    
    }

    .ocard {
        
        background:var(--card);
        border:1px solid var(--border);
        border-radius:6px;
        padding:20px 22px;
        position:relative;
        overflow:hidden;
        animation:arrive .35s ease
    
    }

    .ocard.st-pending {
        
        border-color:rgba(212,130,10,.5)
    
    }

    .ocard-top {
        
        display:flex;
        justify-content:space-between;
        gap:10px;
        flex-wrap:wrap;
        margin-bottom:14px
    
    }

    .ocard-code {
        
        font-family:'Cormorant Garamond',serif;
        font-size:20px;
        font-weight:700;
        color:var(--cream)
    
    }

    .ocard-placed {
        
        font-size:11.5px;
        color:var(--muted);
        margin-top:2px
    
    }

    .ocard-right {
        
        display:flex;
        align-items:center;
        gap:10px;
        flex-wrap:wrap
    
    }

    .pill {
        
        display:inline-flex;
        align-items:center;
        padding:4px 11px;
        border-radius:3px;
        font-size:10.5px;
        font-weight:600;
        letter-spacing:0.08em;
        text-transform:uppercase;
        height:fit-content;
        border:1px solid currentColor
    
    }

    .pill.s-pending {
        
        color:var(--amber);
        background:var(--amber-pale)
    
    }

    .pill.s-preparing {
        
        color:var(--gold);
        background:var(--gold-pale)
    
    }

    .pill.s-ready {
        
        color:var(--blue);
        background:var(--blue-pale)
    
    }

    .pill.s-out_for_delivery {
        
        color:var(--purple);
        background:var(--purple-pale)
    
    }

    .pill.s-completed {
        
        color:var(--green-lt);
        background:rgba(74,122,58,0.12)
    
    }

    .pill.s-cancelled {
        
        color:#e05a5a;
        background:var(--red-pale)
    
    }

    .tm {
        
        font-size:12px;
        font-weight:500;
        padding:4px 10px;
        border-radius:3px;
        background:var(--surface);
        border:1px solid var(--border);
        color:var(--cream);
        font-variant-numeric:tabular-nums
    
    }

    .tm.warn {
        
        color:var(--amber);
        border-color:var(--amber)
    
    }

    .tm.late {
        
        color:#e05a5a;
        border-color:var(--red);
        animation:twinkle 1s ease-in-out infinite
    
    }

    /* tiny progress tracker in each card */
    .trk {
        
        display:grid;
        grid-template-columns:repeat(5,1fr);
        margin:0 0 18px
    
    }

    .trk .st {
        
        position:relative;
        display:flex;
        flex-direction:column;
        align-items:center;
        gap:7px;
        font-size:9.5px;
        letter-spacing:.06em;
        text-transform:uppercase;
        color:var(--muted);
        text-align:center;
        min-width:0
    
    }

    .trk .st::before {
        
        content:'';
        position:absolute;
        top:4px;
        left:-50%;
        width:100%;
        height:2px;
        background:var(--border)
    
    }

    .trk .st:first-child::before {
        
        display:none
    
    }

    .trk .st.done::before,.trk .st.cur::before {
        
        background:var(--green-lt)
    
    }

    .trk .dot {
        
        width:10px;
        height:10px;
        border-radius:50%;
        background:var(--border);
        position:relative;
        z-index:1
    
    }

    .trk .st.done .dot {
        
        background:var(--green-lt)
    
    }

    .trk .st.cur {
        
        color:var(--cream)
    
    }

    .trk .st.cur .dot {
        
        background:var(--gold);
        box-shadow:0 0 0 4px rgba(201,168,76,.22)
    
    }

    .ocard-meta {
        
        display:grid;
        grid-template-columns:repeat(auto-fit,minmax(190px,1fr));
        gap:10px 18px;
        font-size:13px;
        color:var(--muted);
        margin-bottom:14px;
        padding-bottom:14px;
        border-bottom:1px dashed var(--border)
    
    }

    .ocard-meta b {
        
        display:block;
        font-size:9.5px;
        letter-spacing:.14em;
        text-transform:uppercase;
        color:var(--muted);
        font-weight:500;
        margin-bottom:2px
    
    }

    .ocard-meta span {
        
        color:var(--cream);
        overflow-wrap:anywhere
    
    }

    .ocard-meta > div {
        
        min-width:0
    
    }

    .ocard-items {
        
        font-size:13px;
        margin-bottom:14px;
        display:flex;
        flex-direction:column;
        gap:3px
    
    }

    .ocard-items .line {
        
        color:var(--text)
    
    }

    .ocard-items .sp {
        
        font-size:11.5px;
        color:var(--gold-dim);
        padding-left:12px
    
    }

    .ocard-note {
        
        font-size:11.5px;
        color:var(--muted);
        margin-top:4px
    
    }

    .ocard-act {
        
        display:flex;
        gap:10px;
        flex-wrap:wrap;
        align-items:center
    
    }

    .ocard-act form {
        
        display:flex;
        gap:10px;
        flex-wrap:wrap;
        align-items:center
    
    }

    .ocard-act input[type=text],.ocard-act input[type=number] {
        
        background:var(--surface);
        border:1px solid var(--border);
        border-radius:3px;
        color:var(--cream);
        padding:10px 12px;
        font-family:'Jost',sans-serif;
        font-size:13px;
        outline:none;
        transition:border-color .2s
    
    }

    .ocard-act input:focus {
        
        border-color:var(--gold-dim)
    
    }

    .ocard-act input[type=number] {
        
        width:90px
    
    }

    .ocard-act .hint {
        
        font-size:11.5px;
        color:var(--muted)
    
    }

    .btn {
        
        padding:10px 18px;
        border-radius:3px;
        border:1px solid var(--border);
        background:transparent;
        color:var(--muted);
        font-family:'Jost',sans-serif;
        font-size:11.5px;
        font-weight:600;
        letter-spacing:.07em;
        text-transform:uppercase;
        cursor:pointer;
        transition:all .2s
    
    }

    .btn.go {
        
        background:var(--green);
        border-color:var(--green);
        color:#fff
    
    }

    .btn.go:hover {
        
        background:var(--green-lt)
    
    }

    .btn.no {
        
        color:var(--muted)
    
    }

    .btn.no:hover {
        
        background:var(--red);
        border-color:var(--red);
        color:#fff
    
    }

    .btn:disabled {
        
        opacity:.5;
        cursor:wait
    
    }

    /* ══ EMPTY STATE ══ */
    .empty-state {
        
        text-align:center;
        padding:70px 20px;
        color:var(--muted)
    
    }

    .empty-icon {
        
        width:68px;
        height:68px;
        margin:0 auto 20px;
        border:1px solid var(--border);
        border-radius:50%;
        display:flex;
        align-items:center;
        justify-content:center;
        opacity:.5
    
    }

    .empty-state h3 {
        
        font-family:'Cormorant Garamond',serif;
        font-size:24px;
        color:var(--text);
        margin-bottom:6px;
        font-weight:600
    
    }

    .empty-state p {
        
        font-size:13px;
        color:var(--muted)
    
    }

    /* ══════════════ RESPONSIVE ══════════════
    ≥1600  big desktop / TV      · wider content column
    1025+  laptop / PC           · fixed sidebar
    ≤1024  tablet                · sidebar becomes a slide-in drawer
    ≤700   phone                 · single column, vertical supply-chain, rider list, big touch targets */
    @media(min-width:1600px) {
        
        .dash-body {
            
            max-width:1500px
        
        }
    
    }

    @media(min-width:2100px) {
        
        .dash-body {
            
            max-width:1800px
        
        }
    
    }

    @media(max-width:1180px) {
        
        .stat-row.kpi {
            
            grid-template-columns:repeat(6,1fr)
        
        }

        .kpi .stat-card {
            
            grid-column:span 2
        
        }

        .kpi .stat-card:nth-child(n+4) {
            
            grid-column:span 3
        
        }

        .grid3 {
            
            grid-template-columns:1fr 1fr
        
        }

        .grid3 .panel:first-child {
            
            grid-column:1/-1
        
        }
    
    }

    @media(max-width:900px) {
        
        .pbubble {
            
            width:52px;
            height:52px
        
        }

        .plabel {
            
            font-size:10.5px;
            letter-spacing:.06em
        
        }

        .pavg {
            
            font-size:19px
        
        }

        .psub {
            
            font-size:10px
        
        }

        .pipe {
            
            padding-left:14px;
            padding-right:14px
        
        }
    
    }

    /* tablet: drawer navigation */
    @media(max-width:1024px) {
        
        #sidebar {
            
            transform:translateX(-102%);
            visibility:hidden;
            width:min(290px,86vw);
            z-index:200
        
        }

        body.nav-open #sidebar {
            
            transform:none;
            visibility:visible;
            box-shadow:0 0 60px rgba(0,0,0,.75);
            transition:transform .3s ease,visibility 0s
        
        }

        .nav-scrim {
            
            display:block;
            position:fixed;
            inset:0;
            background:rgba(0,0,0,.62);
            z-index:150;
            opacity:0;
            pointer-events:none;
            transition:opacity .3s
        
        }

        body.nav-open .nav-scrim {
            
            opacity:1;
            pointer-events:auto
        
        }

        body.nav-open {
            
            overflow:hidden
        
        }

        #mainContent {
            
            margin-left:0
        
        }

        .burger {
            
            display:inline-flex
        
        }

        .topbar {
            
            padding:0 20px
        
        }

        .dash-body {
            
            padding:22px 20px 56px
        
        }

        .nav-item {
            
            padding:13px 12px
        
        }
    
    }

    /* phone */
    @media(max-width:700px) {
        
        .topbar {
            
            height:58px;
            padding:0 12px 0 14px
        
        }

        .topbar-title {
            
            font-size:19px
        
        }

        .topbar-sub {
            
            font-size:9px;
            letter-spacing:.16em
        
        }

        .topbar-period {
            
            padding:5px 10px;
            font-size:10px
        
        }

        .hide-sm {
            
            display:none
        
        }

        .dash-body {
            
            padding:14px 12px 44px;
            gap:20px
        
        }

        .scene-hud {
            
            position:static;
            padding:10px 12px;
            background:var(--surface);
            border-bottom:1px solid var(--border)
        
        }

        .scene-caption {
            
            display:none
        
        }

        .hud-chip {
            
            font-size:10px;
            padding:4px 10px
        
        }

        #riders .tag {
            
            display:none
        
        }

        .stat-row,.stat-row.kpi {
            
            grid-template-columns:repeat(2,1fr);
            gap:10px
        
        }

        .stat-card,.kpi .stat-card {
            
            padding:14px 14px 12px
        
        }

        .stat-icon {
            
            width:32px;
            height:32px
        
        }

        .stat-value,.kpi .stat-value {
            
            font-size:28px
        
        }

        .stat-label {
            
            font-size:10px;
            letter-spacing:.09em
        
        }

        .stat-sub {
            
            font-size:10.5px
        
        }

        .kpi .stat-card,.kpi .stat-card:nth-child(n+4) {
            
            grid-column:auto
        
        }

        .kpi .stat-card:nth-child(5) {
            
            grid-column:1/-1
        
        }

        .pipe {
            
            flex-direction:column;
            align-items:stretch;
            gap:0;
            padding:20px 16px 18px
        
        }

        .pnode {
            
            flex:none;
            display:grid;
            grid-template-columns:56px 1fr;
            column-gap:14px;
            row-gap:1px;
            align-items:center;
            text-align:left
        
        }

        .pnode > * {
            
            grid-column:2
        
        }

        .pnode .pbubble {
            
            grid-column:1;
            grid-row:1 / span 4;
            width:52px;
            height:52px
        
        }

        .plabel {
            
            margin-top:0;
            font-size:12px
        
        }

        .pavg {
            
            font-size:22px
        
        }

        .pbottle {
            
            position:static;
            transform:none;
            justify-self:start;
            margin-bottom:3px
        
        }

        .plink {
            
            flex:0 0 22px;
            width:2px;
            height:22px;
            min-width:0;
            margin:3px 0 3px 25px
        
        }

        .plink.flow::after {
            
            inset:-14px 0 0 0;
            background:repeating-linear-gradient(180deg,var(--gold) 0 6px,transparent 6px 14px);
            animation:flowy 1s linear infinite
        
        }

        .pipe-foot {
            
            position:static;
            margin-top:16px;
            flex-direction:column;
            gap:3px
        
        }

        .grid3 {
            
            grid-template-columns:1fr
        
        }

        .panel {
            
            padding:16px 14px
        
        }

        .bar span {
            
            display:none
        
        }

        .bars {
            
            height:90px
        
        }

        .ocard {
            
            padding:16px 14px
        
        }

        .ocard-code {
            
            font-size:19px
        
        }

        .ocard-meta {
            
            grid-template-columns:repeat(auto-fit,minmax(140px,1fr));
            gap:10px 14px
        
        }

        .trk .st {
            
            font-size:8.5px;
            letter-spacing:.03em
        
        }

        .ocard-act {
            
            flex-direction:column;
            align-items:stretch;
            gap:12px
        
        }

        .ocard-act form {
            
            width:100%;
            gap:8px
        
        }

        .ocard-act form > input[type=text] {
            
            flex:1 1 100%;
            min-width:0
        
        }

        .ocard-act form > .btn {
            
            flex:1 1 100%
        
        }

        .ocard-act .hint {
            
            flex:1
        
        }

        .section-title {
            
            font-size:17px;
            white-space:nowrap
        
        }

        .section-tag {
            
            display:none
        
        }

        #toast {
            
            left:12px;
            right:12px;
            bottom:calc(12px + env(safe-area-inset-bottom))
        
        }

        .toast {
            
            max-width:none
        
        }
    
    }

    @media(max-width:380px) {
        
        .stat-value,.kpi .stat-value {
            
            font-size:25px
        
        }

        .stat-label {
            
            letter-spacing:.06em
        
        }

        .topbar-sub {
            
            display:none
        
        }
    
    }

    /* touch devices: finger-sized controls; 16px inputs stop iOS from zooming on focus */
    @media(pointer:coarse) {
        
        .btn {
            
            min-height:44px;
            padding:11px 18px
        
        }

        .ocard-act input[type=text],.ocard-act input[type=number] {
            
            min-height:44px;
            font-size:16px
        
        }

        .section-link {
            
            padding:8px 0
        
        }
    
    }

    /* short landscape phones */
    @media(max-height:480px) and (orientation:landscape) {
        
        .topbar {
            
            height:50px
        
        }

        #sidebar .sb-brand {
            
            min-height:56px;
            padding:12px 16px
        
        }
    
    }

    @media(prefers-reduced-motion:reduce) {
        
        *,*::before,*::after {
            
            animation-duration:.01ms!important;
            animation-iteration-count:1!important;
            transition-duration:.01ms!important
        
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

    /* ══════════════════════════════════════════════════════════════════════════
    PREMIUM GLASS — idikit sa pinakababa ng CSS mo, bago isara ang style tag
    ══════════════════════════════════════════════════════════════════════════ */
    :root {
        
        --glass:rgba(255,255,255,.045);
        --glass-hi:rgba(255,255,255,.07);
        --glass-line:rgba(255,255,255,.10);
        --glass-shadow:0 14px 34px rgba(0,0,0,.26),inset 0 1px 0 rgba(255,255,255,.08);
        --ease:cubic-bezier(.22,1,.36,1)
    
    }

    #mainContent {
        
        background:
            radial-gradient(560px 440px at 10% 8%,rgba(201,168,76,.08),transparent 70%),
            radial-gradient(600px 480px at 95% 60%,rgba(106,170,82,.05),transparent 70%)
    
    }

    #mainContent .topbar {
        
        background:rgba(11,11,9,.55);
        -webkit-backdrop-filter:blur(20px);
        backdrop-filter:blur(20px);
        border-bottom-color:rgba(255,255,255,.07)
    
    }

    #mainContent .topbar-period,
    #mainContent .burger {
        
        background:var(--glass);
        border-color:var(--glass-line);
        color:#a6a390
    
    }

    #mainContent .burger {
        
        border-radius:12px;
        color:var(--cream)
    
    }

    /* Glass surfaces: iisang istilo para sa lahat ng card */
    #mainContent .stat-card,
    #mainContent .panel,
    #mainContent .pipe,
    #mainContent .ocard,
    #mainContent .scene-wrap {
        
        background:var(--glass);
        border:1px solid var(--glass-line);
        border-radius:18px;
        box-shadow:var(--glass-shadow);
        -webkit-backdrop-filter:blur(18px) saturate(140%);
        backdrop-filter:blur(18px) saturate(140%)
    
    }

    /* Tanggal ang mga gradient line sa taas ng card */
    #mainContent .stat-card::before,
    #mainContent .panel::before,
    #mainContent .pipe::before,
    #mainContent .ocard::before {
        
        display:none
    
    }

    #mainContent .flash {
        
        border-radius:14px;
        border-color:rgba(201,168,76,.35);
        background:rgba(201,168,76,.08);
        color:#e0c377;
        -webkit-backdrop-filter:blur(14px);
        backdrop-filter:blur(14px)
    
    }

    /* ── Stat cards: pare-parehong laki ── */
    #mainContent .stat-card {
        
        transition:transform .3s var(--ease),border-color .3s,background .3s
    
    }

    #mainContent .stat-card:hover {
        
        transform:translateY(-3px);
        background:var(--glass-hi)
    
    }

    #mainContent .stat-row .stat-card {
        
        height:136px;
        padding:18px 20px;
        justify-content:flex-end;
        gap:4px
    
    }

    #mainContent .stat-row.kpi .stat-card {
        
        height:112px;
        padding:15px 18px
    
    }

    #mainContent .stat-icon,
    #mainContent .stat-icon.amber-bg,
    #mainContent .stat-icon.blue-bg,
    #mainContent .stat-icon.purple-bg {
        
        position:absolute;
        top:16px;
        right:16px;
        width:36px;
        height:36px;
        margin:0;
        border-radius:12px;
        border:1px solid rgba(255,255,255,.08);
        background:rgba(255,255,255,.04)
    
    }

    #mainContent .stat-label {
        
        color:#a6a390;
        letter-spacing:.12em
    
    }

    #mainContent .stat-value {
        
        font-size:34px;
        font-variant-numeric:lining-nums tabular-nums
    
    }

    #mainContent .kpi .stat-value {
        
        font-size:27px
    
    }

    #mainContent .stat-sub {
        
        color:#7f7f6b;
        white-space:nowrap;
        overflow:hidden;
        text-overflow:ellipsis
    
    }

    #mainContent .stat-card.hot {
        
        border-color:rgba(212,130,10,.55);
        box-shadow:var(--glass-shadow),0 0 0 1px rgba(212,130,10,.15)
    
    }

    #mainContent .stat-card.hot .stat-value {
        
        animation:none;
        color:var(--amber)
    
    }

    /* ── Supply chain ── */
    #mainContent .pbubble {
        
        background:rgba(255,255,255,.04);
        border:1px solid rgba(255,255,255,.12);
        -webkit-backdrop-filter:blur(10px);
        backdrop-filter:blur(10px)
    
    }

    #mainContent .pnode.on .pbubble {
        
        background:color-mix(in srgb,currentColor 10%,transparent);
        border-color:currentColor
    
    }

    #mainContent .plink {
        
        background:rgba(255,255,255,.08)
    
    }

    #mainContent .pbottle {
        
        border-radius:20px;
        padding:2px 10px
    
    }

    #mainContent .pipe-foot {
        
        color:#7f7f6b
    
    }

    /* ── Panels ── */
    #mainContent .panel h4 {
        
        color:#a6a390
    
    }

    #mainContent .bar {
        
        border-radius:4px 4px 0 0
    
    }

    #mainContent .rowline {
        
        border-bottom-color:rgba(255,255,255,.07)
    
    }

    #mainContent .meter {
        
        background:rgba(255,255,255,.08)
    
    }

    #mainContent .section-link {
        
        padding:6px 14px;
        border-radius:20px;
        border:1px solid rgba(201,168,76,.35);
        background:rgba(201,168,76,.08);
        color:#e0c377;
        transition:background .2s
    
    }

    #mainContent .section-link:hover {
        
        background:rgba(201,168,76,.18);
        text-decoration:none
    
    }

    /* ── Order cards ── */
    #mainContent .ocard {
        
        padding:22px 24px
    
    }

    #mainContent .ocard.st-pending {
        
        border-color:rgba(212,130,10,.5);
        box-shadow:var(--glass-shadow),inset 3px 0 0 var(--amber)
    
    }

    #mainContent .ocard-code {
        
        font-size:22px
    
    }

    #mainContent .ocard-meta {
        
        border-bottom:none;
        padding-bottom:0
    
    }

    #mainContent .ocard-meta > div {
        
        background:rgba(255,255,255,.03);
        border:1px solid rgba(255,255,255,.06);
        border-radius:12px;
        padding:10px 13px
    
    }

    #mainContent .ocard-items {
        
        background:rgba(255,255,255,.025);
        border:1px solid rgba(255,255,255,.06);
        border-radius:12px;
        padding:12px 14px
    
    }

    #mainContent .pill {
        
        border-radius:20px;
        padding:4px 12px
    
    }

    #mainContent .pill::before {
        
        content:'';
        width:5px;
        height:5px;
        border-radius:50%;
        background:currentColor;
        margin-right:7px
    
    }

    #mainContent .tm {
        
        border-radius:20px;
        padding:4px 12px;
        background:var(--glass);
        border-color:var(--glass-line)
    
    }

    #mainContent .tm.warn {
        
        border-color:var(--amber)
    
    }

    #mainContent .tm.late {
        
        border-color:var(--red)
    
    }

    /* ── Inputs at buttons ── */
    #mainContent .ocard-act input[type=text],
    #mainContent .ocard-act input[type=number] {
        
        background:rgba(255,255,255,.04);
        border:1px solid rgba(255,255,255,.1);
        border-radius:10px;
        color-scheme:dark
    
    }

    #mainContent .ocard-act input:focus {
        
        border-color:rgba(201,168,76,.55);
        background:rgba(201,168,76,.05)
    
    }

    #mainContent .btn {
        
        border-radius:10px;
        border-color:rgba(255,255,255,.12)
    
    }

    #mainContent .btn.go {
        
        background:rgba(74,122,58,.25);
        border-color:rgba(106,170,82,.5);
        color:var(--green-lt)
    
    }

    #mainContent .btn.go:hover {
        
        background:var(--green);
        color:#fff
    
    }

    #mainContent .empty-icon {
        
        background:var(--glass);
        border-color:var(--glass-line)
    
    }

    .toast {
        
        background:rgba(26,26,22,.92);
        -webkit-backdrop-filter:blur(14px);
        backdrop-filter:blur(14px);
        border-radius:12px;
        border-color:rgba(201,168,76,.35)
    
    }

    .toast.new {
        
        background:rgba(36,29,12,.92);
        border-color:rgba(212,130,10,.6)
    
    }

    /* ══════════════════════════════════════════════════════════════════════════
    DELIVERY RIDER — scene at listahan ng mga rider
    ══════════════════════════════════════════════════════════════════════════ */
    #mainContent .scene-wrap {
        
        overflow:hidden
    
    }

    /* ── Bayan: gumagalaw na ulap at umuugoy na palm ── */
    .cloud {
        animation:cloudDrift linear infinite
    }

    @keyframes cloudDrift {
        from {
            transform:translateX(-140px)
        }
        to {
            transform:translateX(1140px)
        }
    }

    .sway {
        animation:sway 7s ease-in-out infinite alternate
    }

    @keyframes sway {
        from {
            transform:rotate(-2.2deg)
        }
        to {
            transform:rotate(2.2deg)
        }
    }

    /* ── Digital clock at time zone dropdown ── */
    .scene-clock {
        position:absolute;
        top:12px;
        right:14px;
        z-index:5;
        display:flex;
        align-items:center;
        gap:12px;
        padding:8px 8px 8px 16px;
        border-radius:18px;
        background:rgba(14,15,22,.62);
        border:1px solid rgba(255,255,255,.16);
        -webkit-backdrop-filter:blur(14px);
        backdrop-filter:blur(14px)
    }

    .clk-face b {
        display:block;
        font:600 21px/1.1 'Jost',sans-serif;
        font-variant-numeric:tabular-nums;
        letter-spacing:.04em;
        color:#f6efd9
    }

    .clk-face small {
        display:block;
        font-size:9.5px;
        letter-spacing:.12em;
        text-transform:uppercase;
        color:#c3bfa9
    }

    .clk-pick {
        position:relative
    }

    #tzBtn {
        display:flex;
        align-items:center;
        justify-content:space-between;
        gap:8px;
        min-width:128px;
        height:36px;
        padding:0 14px;
        border-radius:12px;
        border:1px solid rgba(201,168,76,.5);
        background:rgba(201,168,76,.14);
        color:#efd896;
        font:500 12px 'Jost',sans-serif;
        cursor:pointer
    }

    #tzBtn svg {
        width:11px;
        height:11px;
        min-width:11px;
        flex:0 0 11px
    }

    #tzBtn:focus:not(:focus-visible) {
        outline:none
    }

    .clk-menu {
        position:absolute;
        top:44px;
        right:0;
        width:220px;
        max-height:250px;
        overflow-y:auto;
        padding:6px;
        border-radius:14px;
        border:1px solid rgba(255,255,255,.16);
        background:rgba(20,21,24,.96);
        box-shadow:0 20px 40px rgba(0,0,0,.5);
        scrollbar-width:thin
    }

    .clk-menu[hidden] {
        display:none
    }

    .clk-menu button {
        display:flex;
        justify-content:space-between;
        gap:10px;
        width:100%;
        padding:9px 10px;
        border:0;
        border-radius:9px;
        background:none;
        color:#e8e4d8;
        font:400 12.5px 'Jost',sans-serif;
        text-align:left;
        cursor:pointer
    }

    .clk-menu button span {
        color:#a6a390;
        font-variant-numeric:tabular-nums
    }

    .clk-menu button:hover,.clk-menu button[aria-selected=true] {
        background:rgba(201,168,76,.18)
    }

    /* ── Umaga, madaling-araw, dapithapon, gabi ── */
    #scene stop {
        transition:stop-color 1.2s
    }

    #sun,#birds {
        display:none
    }

    .phase-day #sun,.phase-dawn #sun,.phase-dusk #sun,
    .phase-day #birds,.phase-dawn #birds {
        display:inline
    }

    .phase-day .stars,.phase-day .moon,.phase-dawn .stars,.phase-dawn .moon,.phase-dusk .moon {
        display:none
    }

    .phase-dusk .stars {
        opacity:.35
    }

    .phase-day #sky stop:nth-child(1) { stop-color:#4f9bdc }
    .phase-day #sky stop:nth-child(2) { stop-color:#8fc6ee }
    .phase-day #sky stop:nth-child(3) { stop-color:#dceffa }
    .phase-dawn #sky stop:nth-child(1) { stop-color:#5a6fae }
    .phase-dawn #sky stop:nth-child(2) { stop-color:#e8a58c }
    .phase-dawn #sky stop:nth-child(3) { stop-color:#ffd9a0 }
    .phase-dusk #sky stop:nth-child(1) { stop-color:#2b2f66 }
    .phase-dusk #sky stop:nth-child(2) { stop-color:#a8547a }
    .phase-dusk #sky stop:nth-child(3) { stop-color:#f39a5c }

    .phase-day #cafeGlass stop:nth-child(1),.phase-dawn #cafeGlass stop:nth-child(1) { stop-color:#e4f4ff }
    .phase-day #cafeGlass stop:nth-child(2),.phase-dawn #cafeGlass stop:nth-child(2) { stop-color:#86b4cf }

    .phase-day [fill="url(#cafeHalo)"]:not(#sun *),.phase-dawn [fill="url(#cafeHalo)"]:not(#sun *) {
        animation:none;
        opacity:0
    }

    .phase-day :is(#houses,#palms,#walkway,#cafe,#street,#roadway,.endg:not(.moon)) {
        filter:brightness(1.38) saturate(1.08)
    }

    .phase-dawn :is(#houses,#palms,#walkway,#cafe,#street,#roadway,.endg:not(.moon)) {
        filter:brightness(1.18) sepia(.12)
    }

    .phase-dusk :is(#houses,#palms,#walkway,#cafe,#street,#roadway,.endg:not(.moon)) {
        filter:brightness(1.05) sepia(.18)
    }

    .phase-day .cloud > g,.phase-dawn .cloud > g { opacity:.82 }
    .phase-day .cloud g g { fill:#fff }
    .phase-dawn .cloud g g { fill:#ffe6da }
    .phase-dusk .cloud > g { opacity:.45 }
    .phase-dusk .cloud g g { fill:#f4b59a }

    .phase-day .far rect,.phase-day .far path:not([fill="#ffd978"]) { fill:#7f9cc0 }
    .phase-dawn .far rect,.phase-dawn .far path { fill:#8a7497 }
    .phase-dusk .far rect,.phase-dusk .far path { fill:#4a355c }
    .phase-day .far rect[fill="#ffd978"],.phase-dawn .far rect[fill="#ffd978"] { display:none }

    .bird {
        animation:birdFly linear infinite
    }

    @keyframes birdFly {
        from { transform:translate(-60px,6px) }
        50% { transform:translate(500px,-14px) }
        to { transform:translate(1060px,8px) }
    }

    .wing {
        animation:flap .55s ease-in-out infinite alternate
    }

    @keyframes flap {
        from { transform:scaleY(1) }
        to { transform:scaleY(-.35) }
    }

    .wing {
        transform-box:fill-box;
        transform-origin:center
    }

    .rider.quick {
        transition:transform 1.6s ease-in-out
    }

    @media(max-width:700px) {
        .scene-clock {
            position:relative;
            top:0;
            right:0;
            justify-content:space-between;
            margin:8px 10px
        }
    }

    @media(prefers-reduced-motion:reduce) {
        .bird {
            display:none
        }
    }

    @media(prefers-reduced-motion:reduce) {
        .cloud,.sway,.far {
            animation:none
        }
        .cloud:nth-child(odd) {
            transform:translateX(260px)
        }
        .cloud:nth-child(even) {
            transform:translateX(640px)
        }
    }

    #mainContent .hud-chip {
        
        background:rgba(255,255,255,.06);
        border:1px solid rgba(255,255,255,.12);
        -webkit-backdrop-filter:blur(12px);
        backdrop-filter:blur(12px)
    
    }

    #mainContent .rider-list {
        
        display:grid;
        grid-template-columns:repeat(auto-fill,minmax(300px,1fr));
        gap:10px;
        padding:14px;
        background:rgba(255,255,255,.02);
        border-top:1px solid rgba(255,255,255,.08)
    
    }

    .rcard {
        
        display:grid;
        grid-template-columns:auto 1fr auto;
        align-items:center;
        gap:14px;
        padding:12px 14px;
        background:var(--glass);
        border:1px solid var(--glass-line);
        border-radius:14px;
        transition:background .25s,border-color .25s,transform .3s var(--ease)
    
    }

    .rcard:hover {
        
        background:var(--glass-hi);
        border-color:rgba(155,123,224,.45);
        transform:translateY(-2px)
    
    }

    .rav {
        
        position:relative;
        width:42px;
        height:42px;
        display:grid;
        place-items:center;
        border-radius:50%;
        font:700 18px 'Cormorant Garamond',serif;
        color:var(--purple);
        border:1px solid rgba(155,123,224,.45);
        background:rgba(155,123,224,.1)
    
    }

    .rav::after {
        
        content:'';
        position:absolute;
        right:-1px;
        bottom:-1px;
        width:10px;
        height:10px;
        border-radius:50%;
        background:var(--green-lt);
        border:2px solid #14140f;
        animation:pulse 1.6s ease-in-out infinite
    
    }

    .rinfo {
        
        min-width:0
    
    }

    .rtop {
        
        display:flex;
        align-items:center;
        gap:8px;
        min-width:0
    
    }

    .rtop b {
        
        color:var(--cream);
        font-weight:500;
        font-size:13.5px;
        white-space:nowrap;
        overflow:hidden;
        text-overflow:ellipsis
    
    }

    .rcode {
        
        flex:none;
        font-size:10px;
        letter-spacing:.08em;
        padding:1px 8px;
        border-radius:20px;
        border:1px solid rgba(201,168,76,.35);
        color:#e0c377;
        background:rgba(201,168,76,.08)
    
    }

    .raddr {
        
        font-size:11.5px;
        color:var(--muted);
        margin:3px 0 8px;
        white-space:nowrap;
        overflow:hidden;
        text-overflow:ellipsis
    
    }

    .rprog {
        
        height:4px;
        border-radius:3px;
        background:rgba(255,255,255,.08);
        overflow:hidden
    
    }

    .rprog i {
        
        display:block;
        height:100%;
        border-radius:3px;
        background:var(--purple);
        transition:width 1s linear
    
    }

    .reta {
        
        text-align:right
    
    }

    .reta b {
        
        display:block;
        font:700 24px 'Cormorant Garamond',serif;
        color:var(--cream);
        line-height:1
    
    }

    .reta small {
        
        display:block;
        margin-top:3px;
        font-size:10px;
        letter-spacing:.1em;
        text-transform:uppercase;
        color:var(--muted)
    
    }

    .rcard.idle {
        
        grid-template-columns:auto 1fr;
        opacity:.85
    
    }

    .rcard.idle .rav {
        
        color:var(--muted);
        border-color:rgba(255,255,255,.12);
        background:rgba(255,255,255,.04)
    
    }

    .rcard.idle .rav::after {
        
        display:none
    
    }

    .rcard.idle .rtop b {
        
        color:#a6a390
    
    }

    @media(max-width:700px) {
        
        #mainContent .stat-row .stat-card {
            
            height:124px;
            padding:14px
        
        }

        #mainContent .stat-row .stat-icon {
            
            top:12px;
            right:12px;
            width:30px;
            height:30px
        
        }

        #mainContent .stat-row.kpi .stat-card {
            
            height:100px
        
        }

        #mainContent .ocard {
            
            padding:16px 14px
        
        }

        #mainContent .rider-list {
            
            grid-template-columns:1fr;
            padding:10px
        
        }
    
    }

</style>
</head>
<body>

<div class="nav-scrim" id="navScrim"></div>
<aside id="sidebar">
    <div class="sb-brand">
        <div class="sb-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#e05a5a" stroke-width="1.5"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg></div>
        <div><div class="sb-title">SIPPERÉ <span>Café</span></div><div class="sb-sub">Admin Panel</div></div>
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

<div id="mainContent">
    <div class="topbar">
        <div class="topbar-left">
            <button type="button" class="burger" id="burger" aria-label="Open menu" aria-expanded="false" aria-controls="sidebar">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
            </button>
            <div>
                <div class="topbar-sub">Staff Queue · Supply Chain</div>
                <div class="topbar-title">Delivery Orders</div>
            </div>
        </div>
        <div class="topbar-right">
            <div class="topbar-period"><span class="live-dot" id="liveDot"></span><span id="liveTxt">Live</span><span id="liveTime" class="hide-sm"></span></div>
        </div>
    </div>

    <div class="dash-body">

        <?php if ($flash): ?>
        <div class="flash">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="flex-shrink:0"><circle cx="12" cy="12" r="10"/><path d="M8 12l3 3 5-6"/></svg>
            <span><?= htmlspecialchars($flash, ENT_QUOTES) ?></span>
        </div>
        <?php endif; ?>

        <!-- ═════════ LIVE DELIVERY SCENE ═════════ -->
        <div class="scene-wrap">
            <div class="scene-hud">
                <span class="hud-chip"><span class="live-dot"></span>Live · <b id="hudRiders">0</b> on the road</span>
                <span class="hud-chip">Parcels waiting · <b id="hudParcels">0</b></span>
            </div>
            <div class="scene-clock">
                <div class="clk-face">
                    <b id="clkTime">--:--:--</b>
                    <small id="clkDate">&nbsp;</small>
                </div>
                <div class="clk-pick">
                    <button type="button" id="tzBtn" aria-haspopup="listbox" aria-expanded="false"><span id="tzName">My time</span><svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path d="m6 9 6 6 6-6"/></svg></button>
                    <div class="clk-menu" id="tzMenu" role="listbox" aria-label="Choose a time zone" hidden></div>
                </div>
            </div>
            <div class="scene-caption">Rider and house positions are illustrative,<br>estimated from dispatch time (~25 min trip)</div>
            <svg id="scene" viewBox="0 0 1000 330" preserveAspectRatio="xMidYMid meet" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Live delivery map: riders travelling from SIPPERÉ Café to the customer">
                <defs>
                    <linearGradient id="sky" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#090c1d"/><stop offset=".55" stop-color="#171c3a"/><stop offset="1" stop-color="#3a2f4c"/></linearGradient>
                    <linearGradient id="road" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#2a2b2a"/><stop offset="1" stop-color="#17181a"/></linearGradient>
                    <radialGradient id="moon" cx=".5" cy=".5" r=".5"><stop offset="0" stop-color="#fff4c9" stop-opacity=".75"/><stop offset=".4" stop-color="#d9cfa8" stop-opacity=".22"/><stop offset="1" stop-color="#c9a84c" stop-opacity="0"/></radialGradient>
                    <linearGradient id="cafeWall" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#5a3c28"/><stop offset="1" stop-color="#2b1b11"/></linearGradient>
                    <linearGradient id="cafeGlass" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#ffeab0"/><stop offset="1" stop-color="#dc9c46"/></linearGradient>
                    <linearGradient id="cafeGold" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#e6c872"/><stop offset="1" stop-color="#9c7a2e"/></linearGradient>
                    <radialGradient id="cafeHalo" cx=".5" cy=".5" r=".5"><stop offset="0" stop-color="#ffd978" stop-opacity=".5"/><stop offset="1" stop-color="#ffd978" stop-opacity="0"/></radialGradient>
                    <pattern id="paver" width="26" height="12" patternUnits="userSpaceOnUse"><rect width="26" height="12" fill="#5b564c"/><path d="M0 .4H26M0 6.4H26M6 0V6M19 6V12" stroke="#45413a" stroke-width=".9" fill="none"/></pattern>
                    <pattern id="grain" width="34" height="22" patternUnits="userSpaceOnUse"><g fill="#fff" opacity=".07"><circle cx="3" cy="4" r=".8"/><circle cx="17" cy="11" r=".6"/><circle cx="28" cy="3" r=".7"/><circle cx="9" cy="18" r=".5"/><circle cx="25" cy="17" r=".9"/></g><g fill="#000" opacity=".25"><circle cx="12" cy="6" r=".9"/><circle cx="31" cy="12" r=".7"/><circle cx="20" cy="20" r=".8"/></g></pattern>
                    <g id="crownA"><path d="M0 0L0.0 -0.3L-3.0 -3.9L-6.0 -3.9L-9.9 -7.9L-12.2 -5.5L-17.4 -8.6L-18.3 -4.7L-24.1 -6.0L-23.7 -1.8L-28.9 -1.0L-28.4 2.7L-31.9 5.2L-32.4 8.7L-31.9 9.1L-28.8 7.9L-26.8 4.3L-23.8 5.5L-21.9 1.1L-19.8 3.8L-17.3 -1.0L-16.2 2.0L-12.3 -2.0L-11.4 0.3L-6.7 -1.8L-4.8 -0.1L-0.3 0.2Z" fill="#245c38"/><path d="M0 0Q-17.6 -10.6 -32.1 8.8" fill="none" stroke="#6aa56a" stroke-width=".9"/><path d="M0 0L0.2 -0.3L-1.1 -5.0L-3.7 -6.8L-4.8 -12.1L-7.8 -11.7L-9.5 -17.0L-12.2 -14.7L-15.0 -19.1L-16.6 -15.7L-20.1 -17.9L-20.5 -14.6L-23.3 -14.5L-23.6 -12.2L-23.3 -11.8L-21.6 -10.9L-20.0 -12.6L-19.7 -10.0L-17.1 -12.5L-18.2 -9.5L-13.9 -11.5L-15.2 -8.8L-10.0 -9.2L-10.5 -6.7L-5.4 -5.4L-4.3 -2.6L-0.3 0.0Z" fill="#2f7346"/><path d="M0 0Q-12.8 -19.3 -23.3 -12.1" fill="none" stroke="#6aa56a" stroke-width=".9"/><path d="M0 0L0.3 -0.2L1.0 -6.2L-0.9 -9.6L0.9 -15.8L-2.4 -17.1L-0.3 -23.2L-4.2 -22.6L-2.8 -28.1L-6.5 -26.2L-6.7 -30.3L-9.2 -27.6L-11.1 -28.9L-11.3 -26.6L-11.0 -26.0L-11.5 -24.2L-10.5 -25.4L-13.4 -24.0L-9.7 -24.1L-13.2 -22.8L-8.1 -21.0L-11.4 -19.2L-6.0 -16.0L-8.0 -13.3L-3.3 -9.0L-3.5 -5.2L-0.4 -0.1Z" fill="#1d4b30"/><path d="M0 0Q-6.0 -28.5 -11.0 -26.3" fill="none" stroke="#6aa56a" stroke-width=".9"/><path d="M0 0L0.3 -0.1L2.9 -4.3L2.8 -7.4L6.7 -11.0L5.0 -13.2L9.5 -15.8L6.8 -17.2L11.0 -18.4L8.0 -19.5L11.0 -18.9L8.6 -20.2L9.0 -19.0L9.1 -20.4L9.4 -20.8L9.8 -22.7L7.9 -22.1L6.1 -24.7L5.5 -21.4L2.5 -23.1L3.6 -18.6L0.3 -19.2L2.0 -14.1L-0.7 -13.1L0.8 -7.9L-0.8 -5.2L-0.2 -0.2Z" fill="#245c38"/><path d="M0 0Q5.0 -23.8 9.2 -20.7" fill="none" stroke="#6aa56a" stroke-width=".9"/><path d="M0 0L0.4 0.1L4.9 -2.9L6.2 -5.9L12.0 -7.2L11.5 -10.2L17.5 -9.6L16.1 -12.7L20.9 -10.5L19.8 -13.9L22.9 -11.2L23.3 -14.1L25.2 -12.2L27.0 -13.3L27.4 -13.9L26.9 -16.4L23.8 -16.4L23.2 -20.0L19.3 -17.5L17.4 -21.3L14.2 -16.3L11.1 -19.0L9.2 -13.0L5.7 -13.5L4.4 -7.5L1.4 -5.6L-0.2 -0.3Z" fill="#2f7346"/><path d="M0 0Q14.9 -21.3 27.1 -13.7" fill="none" stroke="#6aa56a" stroke-width=".9"/><path d="M0 0L0.3 0.2L4.8 -0.0L6.8 -1.7L11.5 0.5L12.5 -1.9L16.3 2.3L17.5 -0.7L20.0 4.1L22.3 1.4L24.1 5.9L27.2 4.8L29.2 8.4L32.4 9.6L32.9 9.2L32.4 5.6L28.8 3.1L29.3 -0.7L24.1 -1.5L24.4 -5.7L18.6 -4.5L17.7 -8.4L12.4 -5.3L10.1 -7.8L6.1 -3.9L3.1 -3.9L-0.0 -0.3Z" fill="#1d4b30"/><path d="M0 0Q17.9 -10.4 32.6 9.3" fill="none" stroke="#6aa56a" stroke-width=".9"/><path d="M0 0L0.1 0.3L3.1 2.1L4.9 1.7L7.2 5.6L9.1 4.3L10.4 9.4L13.1 7.9L13.7 13.4L17.1 12.6L17.8 17.7L21.4 18.4L22.8 23.0L25.8 25.6L26.3 25.4L26.2 21.2L23.2 17.4L24.3 13.6L19.7 10.7L21.1 7.0L15.5 5.4L16.4 1.8L10.7 1.6L10.3 -1.4L5.5 -0.3L3.5 -1.7L0.1 -0.3Z" fill="#245c38"/><path d="M0 0Q14.3 -0.6 26.0 25.4" fill="none" stroke="#6aa56a" stroke-width=".9"/><circle cx="-3" cy="3" r="3.2" fill="#7a5230"/><circle cx="3" cy="4" r="3" fill="#8a5f36"/><circle cx="0" cy="0" r="3.5" fill="#2f7346"/></g>
                    <g id="crownB"><path d="M0 0L0.1 -0.3L-2.2 -3.8L-4.9 -4.3L-7.7 -8.3L-10.0 -6.6L-13.9 -10.2L-15.2 -7.0L-19.8 -8.9L-19.9 -5.4L-24.2 -5.4L-24.0 -2.2L-27.0 -0.6L-27.4 2.2L-27.0 2.5L-24.4 2.0L-22.8 -0.6L-20.6 0.9L-18.8 -2.6L-17.6 0.1L-14.9 -3.6L-14.6 -0.9L-10.7 -3.7L-10.3 -1.5L-5.8 -2.6L-4.2 -0.8L-0.3 0.1Z" fill="#2f7346"/><path d="M0 0Q-14.9 -11.9 -27.1 2.3" fill="none" stroke="#6aa56a" stroke-width=".9"/><path d="M0 0L0.2 -0.2L0.2 -4.2L-1.4 -6.3L-0.9 -10.6L-3.2 -11.0L-2.6 -15.4L-5.2 -14.4L-5.4 -18.3L-7.6 -16.3L-9.0 -18.9L-10.0 -16.5L-11.7 -16.8L-11.5 -15.3L-11.3 -14.9L-10.8 -13.8L-10.1 -14.8L-11.3 -13.1L-9.1 -14.3L-11.1 -12.8L-7.5 -12.7L-9.4 -11.2L-5.5 -9.9L-6.5 -8.0L-3.0 -5.6L-2.8 -3.1L-0.2 -0.0Z" fill="#1d4b30"/><path d="M0 0Q-6.2 -18.5 -11.3 -15.1" fill="none" stroke="#6aa56a" stroke-width=".9"/><path d="M0 0L0.3 -0.1L2.2 -4.3L1.7 -7.2L4.8 -11.1L2.9 -12.9L6.5 -16.2L3.8 -17.1L7.2 -19.4L4.2 -19.7L6.9 -20.6L4.3 -20.7L4.8 -19.6L3.7 -20.7L4.1 -21.1L4.0 -23.1L2.7 -21.8L0.3 -23.3L1.4 -20.5L-1.6 -21.3L0.5 -17.7L-2.5 -17.6L0.0 -13.3L-2.3 -12.0L-0.2 -7.5L-1.3 -4.7L-0.2 -0.2Z" fill="#245c38"/><path d="M0 0Q2.1 -22.6 3.8 -21.0" fill="none" stroke="#6aa56a" stroke-width=".9"/><path d="M0 0L0.3 0.0L3.3 -2.4L4.1 -4.7L8.1 -6.0L7.5 -8.0L11.7 -8.1L10.4 -10.1L14.0 -8.8L12.8 -11.1L14.9 -9.2L14.9 -11.3L16.0 -10.0L17.2 -10.8L17.5 -11.2L17.3 -12.9L15.2 -13.0L14.8 -15.5L12.2 -13.6L10.7 -16.2L8.9 -12.5L6.6 -14.2L5.7 -9.8L3.2 -10.0L2.7 -5.7L0.7 -4.1L-0.1 -0.2Z" fill="#2f7346"/><path d="M0 0Q9.5 -16.3 17.2 -11.1" fill="none" stroke="#6aa56a" stroke-width=".9"/><path d="M0 0L0.2 0.2L3.4 0.7L4.9 -0.2L7.9 2.2L9.0 0.6L11.2 4.3L12.7 2.4L14.1 6.5L16.4 4.9L17.5 8.7L20.2 8.5L21.6 11.7L24.2 13.2L24.6 12.9L24.2 9.9L21.5 7.4L22.1 4.4L18.1 3.0L18.8 -0.2L14.1 -0.2L14.0 -3.3L9.6 -1.9L8.3 -4.1L4.7 -1.9L2.6 -2.4L0.0 -0.3Z" fill="#1d4b30"/><path d="M0 0Q13.4 -5.0 24.3 12.9" fill="none" stroke="#6aa56a" stroke-width=".9"/><path d="M0 0L-0.1 -0.3L-3.2 -2.1L-5.2 -1.1L-9.5 -2.8L-10.4 -0.1L-15.5 -0.8L-15.1 2.6L-20.3 3.4L-19.3 6.8L-23.6 8.9L-22.8 12.3L-25.8 15.3L-26.0 18.9L-25.6 19.1L-22.7 17.2L-21.3 13.3L-18.1 13.3L-17.1 8.8L-14.3 10.1L-13.2 5.3L-11.1 7.1L-9.3 2.6L-7.7 4.1L-5.0 0.8L-3.3 1.5L-0.2 0.2Z" fill="#245c38"/><path d="M0 0Q-14.1 -2.5 -25.7 18.9" fill="none" stroke="#6aa56a" stroke-width=".9"/><circle cx="-3" cy="3" r="3.2" fill="#7a5230"/><circle cx="3" cy="4" r="3" fill="#8a5f36"/><circle cx="0" cy="0" r="3.5" fill="#2f7346"/></g>
                    <g id="crownC"><path d="M0 0L0.0 -0.5L-4.3 -5.0L-8.3 -4.7L-14.0 -9.7L-16.8 -6.3L-24.1 -10.2L-25.1 -4.9L-33.0 -6.4L-32.5 -0.8L-39.5 0.3L-38.8 5.4L-43.7 8.7L-44.4 13.5L-43.7 14.0L-39.4 12.5L-36.7 7.7L-32.5 9.3L-30.0 3.2L-26.9 6.8L-23.5 0.1L-21.8 4.1L-16.7 -1.6L-15.3 1.5L-9.1 -1.7L-6.4 0.4L-0.4 0.3Z" fill="#1d4b30"/><path d="M0 0Q-24.2 -12.3 -43.9 13.6" fill="none" stroke="#6aa56a" stroke-width=".9"/><path d="M0 0L0.2 -0.3L-1.6 -5.7L-4.8 -7.5L-6.5 -13.6L-10.0 -12.8L-12.5 -18.8L-15.5 -15.8L-19.2 -20.6L-20.9 -16.4L-25.2 -18.7L-25.6 -14.9L-29.0 -14.4L-29.4 -11.7L-29.0 -11.2L-26.8 -10.4L-24.8 -12.5L-24.0 -9.6L-21.1 -12.7L-21.8 -9.1L-17.0 -11.9L-18.3 -8.6L-12.2 -9.7L-12.6 -6.7L-6.6 -5.8L-5.2 -2.7L-0.4 0.1Z" fill="#245c38"/><path d="M0 0Q-16.0 -21.1 -29.1 -11.6" fill="none" stroke="#6aa56a" stroke-width=".9"/><path d="M0 0L0.3 -0.3L0.7 -6.4L-1.4 -9.7L0.0 -16.2L-3.4 -17.3L-1.8 -23.7L-5.8 -22.8L-5.1 -28.6L-8.7 -26.1L-9.9 -30.3L-11.9 -27.0L-14.3 -27.8L-14.1 -25.4L-13.7 -24.8L-13.5 -23.1L-12.6 -24.5L-15.2 -22.4L-11.6 -23.5L-15.1 -21.7L-9.7 -20.7L-12.8 -18.7L-7.1 -15.9L-8.9 -13.1L-3.9 -9.0L-3.9 -5.1L-0.4 -0.1Z" fill="#2f7346"/><path d="M0 0Q-7.6 -29.0 -13.7 -25.2" fill="none" stroke="#6aa56a" stroke-width=".9"/><path d="M0 0L0.4 -0.2L2.7 -6.8L1.5 -11.2L5.4 -17.7L2.2 -20.1L6.9 -25.9L2.5 -26.7L6.9 -31.3L2.2 -31.0L5.4 -34.0L1.5 -33.0L2.7 -34.1L-0.4 -32.5L0.4 -32.5L-2.7 -34.1L-1.5 -33.0L-5.4 -34.0L-2.2 -31.0L-6.9 -31.3L-2.5 -26.7L-6.9 -25.9L-2.2 -20.1L-5.4 -17.7L-1.5 -11.2L-2.7 -6.8L-0.4 -0.2Z" fill="#1d4b30"/><path d="M0 0Q0.0 -34.5 0.0 -32.7" fill="none" stroke="#6aa56a" stroke-width=".9"/><path d="M0 0L0.5 -0.1L5.4 -5.7L5.9 -10.5L12.7 -14.9L10.8 -18.5L18.4 -21.2L14.9 -24.3L21.8 -24.7L18.1 -27.7L22.8 -26.2L20.4 -29.3L22.3 -27.8L22.7 -30.0L23.0 -30.8L22.6 -33.7L19.6 -32.4L17.3 -36.6L15.0 -31.4L10.8 -34.9L10.6 -27.5L5.6 -29.1L6.5 -20.8L2.1 -20.0L3.0 -11.7L-0.1 -7.9L-0.3 -0.3Z" fill="#245c38"/><path d="M0 0Q12.5 -34.3 22.7 -30.5" fill="none" stroke="#6aa56a" stroke-width=".9"/><path d="M0 0L0.4 0.1L6.1 -2.6L7.9 -5.9L14.7 -6.1L14.6 -9.5L21.1 -7.1L20.3 -10.9L25.0 -6.7L25.1 -10.8L27.9 -6.5L29.9 -9.5L32.2 -6.3L35.3 -6.5L35.8 -7.0L35.4 -10.5L31.4 -12.0L31.6 -16.4L25.9 -15.1L24.8 -20.2L19.3 -15.7L16.5 -19.8L12.5 -13.3L8.6 -14.8L6.0 -8.1L2.3 -6.3L-0.2 -0.4Z" fill="#2f7346"/><path d="M0 0Q19.5 -22.7 35.4 -6.9" fill="none" stroke="#6aa56a" stroke-width=".9"/><path d="M0 0L0.3 0.3L5.4 0.8L7.8 -0.8L12.9 2.7L14.5 0.1L18.4 5.6L20.4 2.3L22.9 8.5L26.2 5.8L28.1 11.5L32.2 10.7L34.5 15.4L38.4 17.3L39.0 16.9L38.5 12.4L34.2 8.9L34.9 4.2L28.7 2.5L29.5 -2.4L22.3 -1.9L21.9 -6.7L15.0 -4.0L12.8 -7.4L7.4 -3.5L4.0 -4.0L0.0 -0.4Z" fill="#1d4b30"/><path d="M0 0Q21.2 -9.0 38.6 17.0" fill="none" stroke="#6aa56a" stroke-width=".9"/><path d="M0 0L0.2 0.4L4.2 3.8L6.9 3.3L9.8 9.7L12.9 7.8L14.3 15.9L18.6 13.6L19.2 22.0L24.5 20.8L25.3 28.6L30.7 29.6L32.6 36.3L37.1 40.2L37.9 39.8L37.9 33.7L33.5 28.0L35.4 22.4L28.5 18.0L31.0 12.6L22.6 9.9L24.4 4.6L15.7 3.9L15.5 -0.7L8.1 0.4L5.5 -2.0L0.2 -0.4Z" fill="#245c38"/><path d="M0 0Q20.6 1.6 37.4 39.8" fill="none" stroke="#6aa56a" stroke-width=".9"/><circle cx="-3" cy="3" r="3.2" fill="#7a5230"/><circle cx="3" cy="4" r="3" fill="#8a5f36"/><circle cx="0" cy="0" r="3.5" fill="#2f7346"/></g>
                </defs>
                <rect width="1000" height="330" fill="url(#sky)"/>
                <g class="stars"><circle cx="52" cy="77" r="0.9" fill="#fff" class="star" style="animation-delay:0.9s"/><circle cx="152" cy="75" r="0.7" fill="#fff" class="star" style="animation-delay:1.7s"/><circle cx="578" cy="93" r="0.9" fill="#fff" class="star" style="animation-delay:0.3s"/><circle cx="589" cy="87" r="0.9" fill="#fff" class="star" style="animation-delay:1.1s"/><circle cx="565" cy="97" r="0.7" fill="#fff" class="star" style="animation-delay:1.7s"/><circle cx="638" cy="32" r="1.4" fill="#fff" class="star" style="animation-delay:2.0s"/><circle cx="442" cy="105" r="1.1" fill="#fff" class="star" style="animation-delay:1.4s"/><circle cx="950" cy="64" r="1.1" fill="#fff" class="star" style="animation-delay:0.9s"/><circle cx="818" cy="29" r="0.9" fill="#fff" class="star" style="animation-delay:0.2s"/><circle cx="312" cy="73" r="1.4" fill="#fff" class="star" style="animation-delay:2.6s"/><circle cx="751" cy="63" r="1.1" fill="#fff" class="star" style="animation-delay:1.8s"/><circle cx="79" cy="21" r="1.4" fill="#fff" class="star" style="animation-delay:0.5s"/><circle cx="355" cy="25" r="1.4" fill="#fff" class="star" style="animation-delay:1.3s"/><circle cx="990" cy="91" r="0.7" fill="#fff" class="star" style="animation-delay:2.3s"/><circle cx="591" cy="107" r="1.1" fill="#fff" class="star" style="animation-delay:1.0s"/><circle cx="363" cy="82" r="1.4" fill="#fff" class="star" style="animation-delay:1.7s"/><circle cx="472" cy="14" r="0.7" fill="#fff" class="star" style="animation-delay:2.8s"/><circle cx="490" cy="95" r="0.7" fill="#fff" class="star" style="animation-delay:0.2s"/><circle cx="723" cy="45" r="1.4" fill="#fff" class="star" style="animation-delay:0.9s"/><circle cx="400" cy="91" r="1.1" fill="#fff" class="star" style="animation-delay:0.1s"/><circle cx="477" cy="51" r="0.9" fill="#fff" class="star" style="animation-delay:1.8s"/><circle cx="510" cy="13" r="0.9" fill="#fff" class="star" style="animation-delay:2.3s"/><circle cx="137" cy="100" r="0.9" fill="#fff" class="star" style="animation-delay:1.2s"/><circle cx="943" cy="69" r="0.7" fill="#fff" class="star" style="animation-delay:0.5s"/><circle cx="416" cy="76" r="1.1" fill="#fff" class="star" style="animation-delay:2.7s"/><circle cx="843" cy="61" r="1.1" fill="#fff" class="star" style="animation-delay:2.1s"/><circle cx="372" cy="93" r="1.4" fill="#fff" class="star" style="animation-delay:2.9s"/><circle cx="159" cy="16" r="0.9" fill="#fff" class="star" style="animation-delay:0.5s"/><circle cx="679" cy="35" r="0.7" fill="#fff" class="star" style="animation-delay:1.5s"/><circle cx="608" cy="29" r="1.1" fill="#fff" class="star" style="animation-delay:0.8s"/><circle cx="154" cy="59" r="1.1" fill="#fff" class="star" style="animation-delay:1.8s"/><circle cx="331" cy="22" r="0.7" fill="#fff" class="star" style="animation-delay:1.4s"/><circle cx="896" cy="105" r="1.4" fill="#fff" class="star" style="animation-delay:1.2s"/><circle cx="408" cy="19" r="1.4" fill="#fff" class="star" style="animation-delay:1.9s"/><circle cx="68" cy="30" r="0.7" fill="#fff" class="star" style="animation-delay:3.0s"/><circle cx="456" cy="26" r="0.7" fill="#fff" class="star" style="animation-delay:1.0s"/><circle cx="58" cy="19" r="0.7" fill="#fff" class="star" style="animation-delay:1.7s"/><circle cx="554" cy="18" r="1.1" fill="#fff" class="star" style="animation-delay:1.8s"/><circle cx="77" cy="32" r="1.4" fill="#fff" class="star" style="animation-delay:0.4s"/><circle cx="263" cy="50" r="1.1" fill="#fff" class="star" style="animation-delay:1.4s"/><circle cx="123" cy="68" r="1.4" fill="#fff" class="star" style="animation-delay:1.4s"/><circle cx="324" cy="16" r="0.9" fill="#fff" class="star" style="animation-delay:0.3s"/><circle cx="355" cy="100" r="1.1" fill="#fff" class="star" style="animation-delay:1.4s"/><circle cx="713" cy="26" r="0.7" fill="#fff" class="star" style="animation-delay:0.6s"/><circle cx="979" cy="73" r="1.1" fill="#fff" class="star" style="animation-delay:0.4s"/><circle cx="561" cy="9" r="1.1" fill="#fff" class="star" style="animation-delay:2.9s"/></g>
                <g class="endg moon"><circle class="cafe-glow" cx="828" cy="50" r="52" fill="url(#moon)"/><circle cx="828" cy="50" r="15" fill="#fbf0c6"/><g fill="#d9cb98" opacity=".55"><circle cx="823" cy="46" r="3.2"/><circle cx="833" cy="55" r="2.2"/><circle cx="832" cy="44" r="1.4"/></g></g>
                <g id="sun" aria-hidden="true"><circle r="46" fill="url(#cafeHalo)"/><circle r="17" fill="#ffd45e"/></g>
                <g aria-hidden="true"><g class="cloud" style="animation-duration:150s;animation-delay:-20s"><g transform="translate(0 46) scale(1)" opacity="0.16"><g fill="#c9d2f2"><ellipse cx="0" cy="0" rx="46" ry="11"/><ellipse cx="-18" cy="-7" rx="20" ry="13"/><ellipse cx="10" cy="-11" rx="24" ry="16"/><ellipse cx="32" cy="-3" rx="20" ry="9"/></g></g></g><g class="cloud" style="animation-duration:110s;animation-delay:-70s"><g transform="translate(0 78) scale(0.9)" opacity="0.13"><g fill="#c9d2f2"><ellipse cx="0" cy="0" rx="30" ry="9"/><ellipse cx="-8" cy="-8" rx="14" ry="11"/><ellipse cx="10" cy="-6" rx="16" ry="9"/></g></g></g><g class="cloud" style="animation-duration:190s;animation-delay:-120s"><g transform="translate(0 32) scale(1.1)" opacity="0.11"><g fill="#c9d2f2"><ellipse cx="0" cy="0" rx="62" ry="8"/><ellipse cx="-26" cy="-4" rx="26" ry="9"/><ellipse cx="14" cy="-7" rx="30" ry="11"/><ellipse cx="44" cy="-1" rx="26" ry="7"/></g></g></g><g class="cloud" style="animation-duration:130s;animation-delay:-100s"><g transform="translate(0 96) scale(0.7)" opacity="0.1"><g fill="#c9d2f2"><ellipse cx="0" cy="0" rx="46" ry="11"/><ellipse cx="-18" cy="-7" rx="20" ry="13"/><ellipse cx="10" cy="-11" rx="24" ry="16"/><ellipse cx="32" cy="-3" rx="20" ry="9"/></g></g></g><g class="cloud" style="animation-duration:95s;animation-delay:-10s"><g transform="translate(0 40) scale(0.7)" opacity="0.14"><g fill="#c9d2f2"><ellipse cx="0" cy="0" rx="30" ry="9"/><ellipse cx="-8" cy="-8" rx="14" ry="11"/><ellipse cx="10" cy="-6" rx="16" ry="9"/></g></g></g><g class="cloud" style="animation-duration:170s;animation-delay:-45s"><g transform="translate(0 84) scale(0.8)" opacity="0.1"><g fill="#c9d2f2"><ellipse cx="0" cy="0" rx="62" ry="8"/><ellipse cx="-26" cy="-4" rx="26" ry="9"/><ellipse cx="14" cy="-7" rx="30" ry="11"/><ellipse cx="44" cy="-1" rx="26" ry="7"/></g></g></g></g>
                <g id="birds" aria-hidden="true"><g class="bird" style="animation-duration:26s;animation-delay:-3s"><g transform="translate(0 64) scale(1)"><path class="wing" style="animation-delay:-0.00s" d="M-11 -2Q-5 -8 0 0Q5 -8 11 -2" fill="none" stroke="#26303f" stroke-width="2.2" stroke-linecap="round"/></g></g><g class="bird" style="animation-duration:26s;animation-delay:-4.2s"><g transform="translate(0 78) scale(0.8)"><path class="wing" style="animation-delay:-0.20s" d="M-11 -2Q-5 -8 0 0Q5 -8 11 -2" fill="none" stroke="#26303f" stroke-width="2.2" stroke-linecap="round"/></g></g><g class="bird" style="animation-duration:26s;animation-delay:-4.9s"><g transform="translate(0 56) scale(0.7)"><path class="wing" style="animation-delay:-0.90s" d="M-11 -2Q-5 -8 0 0Q5 -8 11 -2" fill="none" stroke="#26303f" stroke-width="2.2" stroke-linecap="round"/></g></g><g class="bird" style="animation-duration:37s;animation-delay:-21s"><g transform="translate(0 104) scale(0.75)"><path class="wing" style="animation-delay:-0.00s" d="M-11 -2Q-5 -8 0 0Q5 -8 11 -2" fill="none" stroke="#26303f" stroke-width="2.2" stroke-linecap="round"/></g></g><g class="bird" style="animation-duration:37s;animation-delay:-22.1s"><g transform="translate(0 94) scale(0.6)"><path class="wing" style="animation-delay:-0.10s" d="M-11 -2Q-5 -8 0 0Q5 -8 11 -2" fill="none" stroke="#26303f" stroke-width="2.2" stroke-linecap="round"/></g></g><g class="bird" style="animation-duration:31s;animation-delay:-14s"><g transform="translate(0 40) scale(0.85)"><path class="wing" style="animation-delay:-0.00s" d="M-11 -2Q-5 -8 0 0Q5 -8 11 -2" fill="none" stroke="#26303f" stroke-width="2.2" stroke-linecap="round"/></g></g><g class="bird" style="animation-duration:31s;animation-delay:-15.3s"><g transform="translate(0 50) scale(0.65)"><path class="wing" style="animation-delay:-0.30s" d="M-11 -2Q-5 -8 0 0Q5 -8 11 -2" fill="none" stroke="#26303f" stroke-width="2.2" stroke-linecap="round"/></g></g></g>
                <!-- malayong skyline (mabagal na umuusad) -->
                <g class="far" opacity=".75"><g id="skyA"><rect x="0" y="140" width="39" height="100" fill="#1a1c36"/><rect x="20" y="157" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="9" y="157" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="44" y="150" width="68" height="90" fill="#1a1c36"/><rect x="69" y="163" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="87" y="162" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="117" y="170" width="59" height="70" fill="#1a1c36"/><path d="M117 170L146.5 156L176 170Z" fill="#1a1c36"/><rect x="152" y="187" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="167" y="176" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="178" y="154" width="51" height="86" fill="#1a1c36"/><path d="M178 154L203.5 140L229 154Z" fill="#1a1c36"/><rect x="220" y="171" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="210" y="171" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="236" y="170" width="39" height="70" fill="#1a1c36"/><path d="M236 170L255.5 156L275 170Z" fill="#1a1c36"/><rect x="255" y="182" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="250" y="182" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="284" y="154" width="34" height="86" fill="#1a1c36"/><rect x="299" y="162" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="309" y="163" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="326" y="154" width="46" height="86" fill="#1a1c36"/><rect x="357" y="170" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="335" y="172" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="381" y="179" width="59" height="61" fill="#1a1c36"/><rect x="395" y="189" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="386" y="189" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="451" y="143" width="63" height="97" fill="#1a1c36"/><path d="M451 143L482.5 129L514 143Z" fill="#1a1c36"/><rect x="493" y="164" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="497" y="160" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="518" y="183" width="42" height="57" fill="#1a1c36"/><path d="M518 183L539.0 169L560 183Z" fill="#1a1c36"/><rect x="545" y="192" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="538" y="193" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="568" y="171" width="46" height="69" fill="#1a1c36"/><path d="M568 171L591.0 157L614 171Z" fill="#1a1c36"/><rect x="585" y="186" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="604" y="184" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="625" y="168" width="54" height="72" fill="#1a1c36"/><rect x="637" y="175" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="651" y="188" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="691" y="158" width="67" height="82" fill="#1a1c36"/><rect x="727" y="168" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="729" y="168" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="768" y="183" width="66" height="57" fill="#1a1c36"/><rect x="821" y="194" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="810" y="189" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="838" y="175" width="45" height="65" fill="#1a1c36"/><path d="M838 175L860.5 161L883 175Z" fill="#1a1c36"/><rect x="849" y="198" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="845" y="191" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="895" y="151" width="67" height="89" fill="#1a1c36"/><rect x="949" y="160" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="934" y="158" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="967" y="167" width="33" height="73" fill="#1a1c36"/><path d="M967 167L983.5 153L1000 167Z" fill="#1a1c36"/><rect x="974" y="189" width="3" height="4" fill="#ffd978" opacity=".35"/><rect x="985" y="190" width="3" height="4" fill="#ffd978" opacity=".35"/></g><use href="#skyA" x="1000"/></g>
                <!-- mga bahay -->
                <g id="houses"><rect x="294" y="112" width="9" height="24" fill="#6b3b30"/><rect x="292" y="109" width="13" height="4" fill="#8a5040"/><rect x="224" y="142" width="90" height="98" fill="#4a3b3a"/><rect x="224" y="142" width="90" height="5" fill="#000" opacity=".25"/><path d="M216 144L269 108L322 144Z" fill="#8c3f32"/><line x1="253.1" y1="118.8" x2="284.9" y2="118.8" stroke="#5f2a22" stroke-width="1"/><line x1="241.44" y1="126.72" x2="296.56" y2="126.72" stroke="#5f2a22" stroke-width="1"/><line x1="229.78" y1="134.64" x2="308.22" y2="134.64" stroke="#5f2a22" stroke-width="1"/><line x1="220.24" y1="141.12" x2="317.76" y2="141.12" stroke="#5f2a22" stroke-width="1"/><path d="M216 144L269 108L322 144" fill="none" stroke="#5f2a22" stroke-width="2.4"/><circle cx="269" cy="129" r="5.5" fill="url(#cafeGlass)" stroke="#d9c9a0"/><ellipse cx="246" cy="166" rx="18" ry="19.2" fill="url(#cafeHalo)" opacity=".35"/><rect x="232.5" y="154" width="3.6" height="24" fill="#2f5a50"/><rect x="255.9" y="154" width="3.6" height="24" fill="#2f5a50"/><path d="M237 178V163.0A9.0 9.0 0 0 1 255 163.0V178Z" fill="url(#cafeGlass)" stroke="#d9c9a0" stroke-width="1.1"/><line x1="246" y1="155" x2="246" y2="178" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".7"/><line x1="237" y1="167.2" x2="255" y2="167.2" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".55"/><rect x="235.5" y="178" width="21" height="2" fill="#d9c9a0"/><rect x="276.5" y="154" width="3.6" height="24" fill="#2f5a50"/><rect x="299.9" y="154" width="3.6" height="24" fill="#2f5a50"/><path d="M281 178V163.0A9.0 9.0 0 0 1 299 163.0V178Z" fill="#1b2436" stroke="#d9c9a0" stroke-width="1.1"/><line x1="290" y1="155" x2="290" y2="178" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".7"/><line x1="281" y1="167.2" x2="299" y2="167.2" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".55"/><rect x="279.5" y="178" width="21" height="2" fill="#d9c9a0"/><rect x="228" y="187" width="82" height="4" fill="#d9c9a0"/><line x1="230" y1="175" x2="308" y2="175" stroke="#c9a84c" stroke-width="1.6"/><line x1="230" y1="187" x2="308" y2="187" stroke="#c9a84c" stroke-width="1"/><path d="M230.0 175C228.0 179.2 232.0 182.8 230.0 187" fill="none" stroke="#c9a84c" stroke-width=".8"/><path d="M235.2 175C233.2 179.2 237.2 182.8 235.2 187" fill="none" stroke="#c9a84c" stroke-width=".8"/><path d="M240.4 175C238.4 179.2 242.4 182.8 240.4 187" fill="none" stroke="#c9a84c" stroke-width=".8"/><path d="M245.6 175C243.6 179.2 247.6 182.8 245.6 187" fill="none" stroke="#c9a84c" stroke-width=".8"/><path d="M250.8 175C248.8 179.2 252.8 182.8 250.8 187" fill="none" stroke="#c9a84c" stroke-width=".8"/><path d="M256.0 175C254.0 179.2 258.0 182.8 256.0 187" fill="none" stroke="#c9a84c" stroke-width=".8"/><path d="M261.2 175C259.2 179.2 263.2 182.8 261.2 187" fill="none" stroke="#c9a84c" stroke-width=".8"/><path d="M266.4 175C264.4 179.2 268.4 182.8 266.4 187" fill="none" stroke="#c9a84c" stroke-width=".8"/><path d="M271.6 175C269.6 179.2 273.6 182.8 271.6 187" fill="none" stroke="#c9a84c" stroke-width=".8"/><path d="M276.8 175C274.8 179.2 278.8 182.8 276.8 187" fill="none" stroke="#c9a84c" stroke-width=".8"/><path d="M282.0 175C280.0 179.2 284.0 182.8 282.0 187" fill="none" stroke="#c9a84c" stroke-width=".8"/><path d="M287.2 175C285.2 179.2 289.2 182.8 287.2 187" fill="none" stroke="#c9a84c" stroke-width=".8"/><path d="M292.4 175C290.4 179.2 294.4 182.8 292.4 187" fill="none" stroke="#c9a84c" stroke-width=".8"/><path d="M297.6 175C295.6 179.2 299.6 182.8 297.6 187" fill="none" stroke="#c9a84c" stroke-width=".8"/><path d="M302.8 175C300.8 179.2 304.8 182.8 302.8 187" fill="none" stroke="#c9a84c" stroke-width=".8"/><path d="M308.0 175C306.0 179.2 310.0 182.8 308.0 187" fill="none" stroke="#c9a84c" stroke-width=".8"/><ellipse cx="246" cy="213" rx="24" ry="17.6" fill="url(#cafeHalo)" opacity=".35"/><path d="M234 202H258V224H234Z" fill="url(#cafeGlass)" stroke="#d9c9a0" stroke-width="1.1"/><line x1="246" y1="203" x2="246" y2="224" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".7"/><line x1="234" y1="214.1" x2="258" y2="214.1" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".55"/><rect x="232.5" y="224" width="27" height="2" fill="#d9c9a0"/><path d="M279 240V210A11 11 0 0 1 301 210V240Z" fill="#2a1a14" stroke="#c9a84c" stroke-width="1.2"/><circle cx="297" cy="224" r="1.4" fill="#e6c872"/><circle cx="273" cy="209" r="9" fill="url(#cafeHalo)" class="cafe-glow"/><rect x="271" y="206" width="4" height="6" fill="#ffe9a6" stroke="#2a2a20" stroke-width="1"/><path d="M269.5 206L273 203L276.5 206Z" fill="#2a2a20"/><line x1="220" y1="231" x2="276" y2="231" stroke="#cfc4a4" stroke-width="1.2"/><line x1="220" y1="236" x2="276" y2="236" stroke="#cfc4a4" stroke-width="1.2"/><path d="M219 240V229L220 227L221 229V240Z" fill="#cfc4a4"/><path d="M224.5 240V229L225.5 227L226.5 229V240Z" fill="#cfc4a4"/><path d="M230.0 240V229L231.0 227L232.0 229V240Z" fill="#cfc4a4"/><path d="M235.5 240V229L236.5 227L237.5 229V240Z" fill="#cfc4a4"/><path d="M241.0 240V229L242.0 227L243.0 229V240Z" fill="#cfc4a4"/><path d="M246.5 240V229L247.5 227L248.5 229V240Z" fill="#cfc4a4"/><path d="M252.0 240V229L253.0 227L254.0 229V240Z" fill="#cfc4a4"/><path d="M257.5 240V229L258.5 227L259.5 229V240Z" fill="#cfc4a4"/><path d="M263.0 240V229L264.0 227L265.0 229V240Z" fill="#cfc4a4"/><path d="M268.5 240V229L269.5 227L270.5 229V240Z" fill="#cfc4a4"/><path d="M274.0 240V229L275.0 227L276.0 229V240Z" fill="#cfc4a4"/><circle cx="226" cy="237" r="5" fill="#1f4a2c"/><circle cx="238" cy="237" r="5" fill="#1d4429"/><circle cx="232" cy="234" r="6.5" fill="#2a5c36"/><circle cx="226" cy="236" r="1.3" fill="#e8b4c0"/><circle cx="232" cy="231" r="1.3" fill="#e8b4c0"/><circle cx="238" cy="235" r="1.3" fill="#e8b4c0"/><circle cx="234" cy="237" r="1.3" fill="#e8b4c0"/><circle cx="230" cy="234" r="1.3" fill="#e8b4c0"/><circle cx="304.6" cy="237.3" r="4.5" fill="#1f4a2c"/><circle cx="315.4" cy="237.3" r="4.5" fill="#1d4429"/><circle cx="310" cy="234.6" r="5.85" fill="#2a5c36"/><rect x="336" y="150" width="94" height="90" fill="#59606a"/><rect x="336" y="150" width="30" height="90" fill="#444b55"/><rect x="332" y="146" width="102" height="6" fill="#cfc4a4"/><line x1="338" y1="133" x2="428" y2="133" stroke="#b9b39b" stroke-width="1.6"/><line x1="338" y1="146" x2="428" y2="146" stroke="#b9b39b" stroke-width="1"/><path d="M338.0 133C336.0 137.6 340.0 141.4 338.0 146" fill="none" stroke="#b9b39b" stroke-width=".8"/><path d="M346.2 133C344.2 137.6 348.2 141.4 346.2 146" fill="none" stroke="#b9b39b" stroke-width=".8"/><path d="M354.4 133C352.4 137.6 356.4 141.4 354.4 146" fill="none" stroke="#b9b39b" stroke-width=".8"/><path d="M362.5 133C360.5 137.6 364.5 141.4 362.5 146" fill="none" stroke="#b9b39b" stroke-width=".8"/><path d="M370.7 133C368.7 137.6 372.7 141.4 370.7 146" fill="none" stroke="#b9b39b" stroke-width=".8"/><path d="M378.9 133C376.9 137.6 380.9 141.4 378.9 146" fill="none" stroke="#b9b39b" stroke-width=".8"/><path d="M387.1 133C385.1 137.6 389.1 141.4 387.1 146" fill="none" stroke="#b9b39b" stroke-width=".8"/><path d="M395.3 133C393.3 137.6 397.3 141.4 395.3 146" fill="none" stroke="#b9b39b" stroke-width=".8"/><path d="M403.5 133C401.5 137.6 405.5 141.4 403.5 146" fill="none" stroke="#b9b39b" stroke-width=".8"/><path d="M411.6 133C409.6 137.6 413.6 141.4 411.6 146" fill="none" stroke="#b9b39b" stroke-width=".8"/><path d="M419.8 133C417.8 137.6 421.8 141.4 419.8 146" fill="none" stroke="#b9b39b" stroke-width=".8"/><path d="M428.0 133C426.0 137.6 430.0 141.4 428.0 146" fill="none" stroke="#b9b39b" stroke-width=".8"/><rect x="380" y="112" width="3" height="36" fill="#8a6a46"/><rect x="422" y="112" width="3" height="36" fill="#8a6a46"/><rect x="374" y="110" width="58" height="4" fill="#8a6a46"/><rect x="376" y="106" width="3" height="5" fill="#8a6a46"/><rect x="384.4" y="106" width="3" height="5" fill="#8a6a46"/><rect x="392.8" y="106" width="3" height="5" fill="#8a6a46"/><rect x="401.2" y="106" width="3" height="5" fill="#8a6a46"/><rect x="409.6" y="106" width="3" height="5" fill="#8a6a46"/><rect x="418" y="106" width="3" height="5" fill="#8a6a46"/><rect x="426.4" y="106" width="3" height="5" fill="#8a6a46"/><circle cx="352.7" cy="137.35" r="2.75" fill="#1f4a2c"/><circle cx="359.3" cy="137.35" r="2.75" fill="#1d4429"/><circle cx="356" cy="135.7" r="3.575" fill="#2a5c36"/><circle cx="352.7" cy="136.8" r="0.715" fill="#f0c96a"/><circle cx="356" cy="134.05" r="0.715" fill="#f0c96a"/><circle cx="359.3" cy="136.25" r="0.715" fill="#f0c96a"/><circle cx="357.1" cy="137.35" r="0.715" fill="#f0c96a"/><circle cx="354.9" cy="135.7" r="0.715" fill="#f0c96a"/><path d="M351 138H361L359.5 146H352.5Z" fill="#a5583a"/><rect x="350" y="136.5" width="12" height="2.2" fill="#c06c48"/><circle cx="394.7" cy="137.35" r="2.75" fill="#1f4a2c"/><circle cx="401.3" cy="137.35" r="2.75" fill="#1d4429"/><circle cx="398" cy="135.7" r="3.575" fill="#2a5c36"/><circle cx="394.7" cy="136.8" r="0.715" fill="#e27a6a"/><circle cx="398" cy="134.05" r="0.715" fill="#e27a6a"/><circle cx="401.3" cy="136.25" r="0.715" fill="#e27a6a"/><circle cx="399.1" cy="137.35" r="0.715" fill="#e27a6a"/><circle cx="396.9" cy="135.7" r="0.715" fill="#e27a6a"/><path d="M393 138H403L401.5 146H394.5Z" fill="#a5583a"/><rect x="392" y="136.5" width="12" height="2.2" fill="#c06c48"/><ellipse cx="351" cy="177" rx="16" ry="24" fill="url(#cafeHalo)" opacity=".35"/><path d="M343 162H359V192H343Z" fill="url(#cafeGlass)" stroke="#aab0b8" stroke-width="1.1"/><line x1="351" y1="163" x2="351" y2="192" stroke="#aab0b8" stroke-width="0.7" stroke-opacity=".7"/><line x1="343" y1="178.5" x2="359" y2="178.5" stroke="#aab0b8" stroke-width="0.7" stroke-opacity=".55"/><rect x="341.5" y="192" width="19" height="2" fill="#aab0b8"/><ellipse cx="398" cy="175" rx="44" ry="20.8" fill="url(#cafeHalo)" opacity=".35"/><path d="M376 162H420V188H376Z" fill="url(#cafeGlass)" stroke="#aab0b8" stroke-width="1.1"/><line x1="398" y1="163" x2="398" y2="188" stroke="#aab0b8" stroke-width="0.7" stroke-opacity=".7"/><line x1="376" y1="176.3" x2="420" y2="176.3" stroke="#aab0b8" stroke-width="0.7" stroke-opacity=".55"/><rect x="374.5" y="188" width="47" height="2" fill="#aab0b8"/><rect x="370" y="196" width="56" height="4" fill="#cfc4a4"/><rect x="380" y="204" width="36" height="20" fill="url(#cafeGlass)" stroke="#aab0b8"/><line x1="398" y1="204" x2="398" y2="224" stroke="#aab0b8" stroke-width="1"/><rect x="342" y="204" width="18" height="36" fill="#23262c" stroke="#cfc4a4"/><rect x="346" y="209" width="10" height="14" fill="url(#cafeGlass)"/><circle cx="366" cy="211" r="9" fill="url(#cafeHalo)" class="cafe-glow"/><rect x="364" y="208" width="4" height="6" fill="#ffe9a6" stroke="#2a2a20" stroke-width="1"/><path d="M362.5 208L366 205L369.5 208Z" fill="#2a2a20"/><circle cx="367.4" cy="236.7" r="5.5" fill="#1f4a2c"/><circle cx="380.6" cy="236.7" r="5.5" fill="#1d4429"/><circle cx="374" cy="233.4" r="7.15" fill="#2a5c36"/><circle cx="367.4" cy="235.6" r="1.43" fill="#d98ad0"/><circle cx="374" cy="230.1" r="1.43" fill="#d98ad0"/><circle cx="380.6" cy="234.5" r="1.43" fill="#d98ad0"/><circle cx="376.2" cy="236.7" r="1.43" fill="#d98ad0"/><circle cx="371.8" cy="233.4" r="1.43" fill="#d98ad0"/><circle cx="387.2" cy="237.6" r="4" fill="#1f4a2c"/><circle cx="396.8" cy="237.6" r="4" fill="#1d4429"/><circle cx="392" cy="235.2" r="5.2" fill="#2a5c36"/><circle cx="406" cy="237" r="5" fill="#1f4a2c"/><circle cx="418" cy="237" r="5" fill="#1d4429"/><circle cx="412" cy="234" r="6.5" fill="#2a5c36"/><circle cx="406" cy="236" r="1.3" fill="#d98ad0"/><circle cx="412" cy="231" r="1.3" fill="#d98ad0"/><circle cx="418" cy="235" r="1.3" fill="#d98ad0"/><circle cx="414" cy="237" r="1.3" fill="#d98ad0"/><circle cx="410" cy="234" r="1.3" fill="#d98ad0"/><rect x="458" y="82" width="8" height="26" fill="#4a3440"/><rect x="456" y="79" width="12" height="4" fill="#5e4452"/><rect x="448" y="128" width="80" height="112" fill="#66505c"/><path d="M442 130L456 100H520L534 130Z" fill="#2d2f45"/><rect x="454" y="97" width="68" height="4" fill="#44476a"/><rect x="441" y="128" width="94" height="5" fill="#cfc4a4"/><path d="M465 116L474 105L483 116Z" fill="#44476a"/><ellipse cx="474" cy="119.5" rx="12" ry="10.4" fill="url(#cafeHalo)" opacity=".35"/><path d="M468 113H480V126H468Z" fill="url(#cafeGlass)" stroke="#d9c9a0" stroke-width="1.1"/><line x1="474" y1="114" x2="474" y2="126" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".7"/><line x1="468" y1="120.15" x2="480" y2="120.15" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".55"/><rect x="466.5" y="126" width="15" height="2" fill="#d9c9a0"/><path d="M493 116L502 105L511 116Z" fill="#44476a"/><path d="M496 113H508V126H496Z" fill="#1b2436" stroke="#d9c9a0" stroke-width="1.1"/><line x1="502" y1="114" x2="502" y2="126" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".7"/><line x1="496" y1="120.15" x2="508" y2="120.15" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".55"/><rect x="494.5" y="126" width="15" height="2" fill="#d9c9a0"/><ellipse cx="464" cy="152.5" rx="12" ry="16.8" fill="url(#cafeHalo)" opacity=".35"/><path d="M458 142H470V163H458Z" fill="url(#cafeGlass)" stroke="#d9c9a0" stroke-width="1.1"/><line x1="464" y1="143" x2="464" y2="163" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".7"/><line x1="458" y1="153.55" x2="470" y2="153.55" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".55"/><rect x="456.5" y="163" width="15" height="2" fill="#d9c9a0"/><ellipse cx="488" cy="152.5" rx="12" ry="16.8" fill="url(#cafeHalo)" opacity=".35"/><path d="M482 142H494V163H482Z" fill="url(#cafeGlass)" stroke="#d9c9a0" stroke-width="1.1"/><line x1="488" y1="143" x2="488" y2="163" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".7"/><line x1="482" y1="153.55" x2="494" y2="153.55" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".55"/><rect x="480.5" y="163" width="15" height="2" fill="#d9c9a0"/><ellipse cx="512" cy="152.5" rx="12" ry="16.8" fill="url(#cafeHalo)" opacity=".35"/><path d="M506 142H518V163H506Z" fill="url(#cafeGlass)" stroke="#d9c9a0" stroke-width="1.1"/><line x1="512" y1="143" x2="512" y2="163" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".7"/><line x1="506" y1="153.55" x2="518" y2="153.55" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".55"/><rect x="504.5" y="163" width="15" height="2" fill="#d9c9a0"/><path d="M458 174H470V195H458Z" fill="#1b2436" stroke="#d9c9a0" stroke-width="1.1"/><line x1="464" y1="175" x2="464" y2="195" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".7"/><line x1="458" y1="185.55" x2="470" y2="185.55" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".55"/><rect x="456.5" y="195" width="15" height="2" fill="#d9c9a0"/><ellipse cx="488" cy="184.5" rx="12" ry="16.8" fill="url(#cafeHalo)" opacity=".35"/><path d="M482 174H494V195H482Z" fill="url(#cafeGlass)" stroke="#d9c9a0" stroke-width="1.1"/><line x1="488" y1="175" x2="488" y2="195" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".7"/><line x1="482" y1="185.55" x2="494" y2="185.55" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".55"/><rect x="480.5" y="195" width="15" height="2" fill="#d9c9a0"/><path d="M506 174H518V195H506Z" fill="#1b2436" stroke="#d9c9a0" stroke-width="1.1"/><line x1="512" y1="175" x2="512" y2="195" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".7"/><line x1="506" y1="185.55" x2="518" y2="185.55" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".55"/><rect x="504.5" y="195" width="15" height="2" fill="#d9c9a0"/><rect x="452" y="197" width="72" height="3.5" fill="#cfc4a4"/><line x1="476" y1="186" x2="500" y2="186" stroke="#c9a84c" stroke-width="1.6"/><line x1="476" y1="197" x2="500" y2="197" stroke="#c9a84c" stroke-width="1"/><path d="M476.0 186C474.0 189.8 478.0 193.2 476.0 197" fill="none" stroke="#c9a84c" stroke-width=".8"/><path d="M482.0 186C480.0 189.8 484.0 193.2 482.0 197" fill="none" stroke="#c9a84c" stroke-width=".8"/><path d="M488.0 186C486.0 189.8 490.0 193.2 488.0 197" fill="none" stroke="#c9a84c" stroke-width=".8"/><path d="M494.0 186C492.0 189.8 496.0 193.2 494.0 197" fill="none" stroke="#c9a84c" stroke-width=".8"/><path d="M500.0 186C498.0 189.8 502.0 193.2 500.0 197" fill="none" stroke="#c9a84c" stroke-width=".8"/><path d="M477 240V212A11 11 0 0 1 499 212V240Z" fill="#20323a" stroke="#c9a84c"/><rect x="473" y="238" width="30" height="2" fill="#8d8a7c"/><ellipse cx="462.5" cy="217" rx="13" ry="14.4" fill="url(#cafeHalo)" opacity=".35"/><path d="M456 208H469V226H456Z" fill="url(#cafeGlass)" stroke="#d9c9a0" stroke-width="1.1"/><line x1="462.5" y1="209" x2="462.5" y2="226" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".7"/><line x1="456" y1="217.9" x2="469" y2="217.9" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".55"/><rect x="454.5" y="226" width="16" height="2" fill="#d9c9a0"/><ellipse cx="513.5" cy="217" rx="13" ry="14.4" fill="url(#cafeHalo)" opacity=".35"/><path d="M507 208H520V226H507Z" fill="url(#cafeGlass)" stroke="#d9c9a0" stroke-width="1.1"/><line x1="513.5" y1="209" x2="513.5" y2="226" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".7"/><line x1="507" y1="217.9" x2="520" y2="217.9" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".55"/><rect x="505.5" y="226" width="16" height="2" fill="#d9c9a0"/><circle cx="507" cy="201" r="9" fill="url(#cafeHalo)" class="cafe-glow"/><rect x="505" y="198" width="4" height="6" fill="#ffe9a6" stroke="#2a2a20" stroke-width="1"/><path d="M503.5 198L507 195L510.5 198Z" fill="#2a2a20"/><circle cx="461.7" cy="231.35" r="2.75" fill="#1f4a2c"/><circle cx="468.3" cy="231.35" r="2.75" fill="#1d4429"/><circle cx="465" cy="229.7" r="3.575" fill="#2a5c36"/><circle cx="461.7" cy="230.8" r="0.715" fill="#e27a6a"/><circle cx="465" cy="228.05" r="0.715" fill="#e27a6a"/><circle cx="468.3" cy="230.25" r="0.715" fill="#e27a6a"/><circle cx="466.1" cy="231.35" r="0.715" fill="#e27a6a"/><circle cx="463.9" cy="229.7" r="0.715" fill="#e27a6a"/><path d="M460 232H470L468.5 240H461.5Z" fill="#a5583a"/><rect x="459" y="230.5" width="12" height="2.2" fill="#c06c48"/><circle cx="507.7" cy="231.35" r="2.75" fill="#1f4a2c"/><circle cx="514.3" cy="231.35" r="2.75" fill="#1d4429"/><circle cx="511" cy="229.7" r="3.575" fill="#2a5c36"/><circle cx="507.7" cy="230.8" r="0.715" fill="#e27a6a"/><circle cx="511" cy="228.05" r="0.715" fill="#e27a6a"/><circle cx="514.3" cy="230.25" r="0.715" fill="#e27a6a"/><circle cx="512.1" cy="231.35" r="0.715" fill="#e27a6a"/><circle cx="509.9" cy="229.7" r="0.715" fill="#e27a6a"/><path d="M506 232H516L514.5 240H507.5Z" fill="#a5583a"/><rect x="505" y="230.5" width="12" height="2.2" fill="#c06c48"/><rect x="562" y="118" width="9" height="26" fill="#5a4232"/><rect x="560" y="115" width="13" height="4" fill="#76583f"/><rect x="546" y="158" width="96" height="82" fill="#8a7557"/><rect x="546" y="158" width="96" height="6" fill="#000" opacity=".2"/><path d="M536 160L594 112L652 160Z" fill="#3e4a42"/><line x1="576.6" y1="126.4" x2="611.4" y2="126.4" stroke="#2a332d" stroke-width="1"/><line x1="563.84" y1="136.96" x2="624.16" y2="136.96" stroke="#2a332d" stroke-width="1"/><line x1="551.08" y1="147.52" x2="636.92" y2="147.52" stroke="#2a332d" stroke-width="1"/><line x1="540.64" y1="156.16" x2="647.36" y2="156.16" stroke="#2a332d" stroke-width="1"/><path d="M536 160L594 112L652 160" fill="none" stroke="#2a332d" stroke-width="2.4"/><ellipse cx="594" cy="145" rx="18" ry="16" fill="url(#cafeHalo)" opacity=".35"/><path d="M585 155V144.0A9.0 9.0 0 0 1 603 144.0V155Z" fill="url(#cafeGlass)" stroke="#d9c9a0" stroke-width="1.1"/><line x1="594" y1="136" x2="594" y2="155" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".7"/><line x1="585" y1="146" x2="603" y2="146" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".55"/><rect x="583.5" y="155" width="21" height="2" fill="#d9c9a0"/><rect x="553.5" y="170" width="3.6" height="19" fill="#6b3b30"/><rect x="575.9" y="170" width="3.6" height="19" fill="#6b3b30"/><path d="M558 170H575V189H558Z" fill="#1b2436" stroke="#d9c9a0" stroke-width="1.1"/><line x1="566.5" y1="171" x2="566.5" y2="189" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".7"/><line x1="558" y1="180.45" x2="575" y2="180.45" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".55"/><rect x="556.5" y="189" width="20" height="2" fill="#d9c9a0"/><ellipse cx="620.5" cy="179.5" rx="17" ry="15.2" fill="url(#cafeHalo)" opacity=".35"/><rect x="607.5" y="170" width="3.6" height="19" fill="#6b3b30"/><rect x="629.9" y="170" width="3.6" height="19" fill="#6b3b30"/><path d="M612 170H629V189H612Z" fill="url(#cafeGlass)" stroke="#d9c9a0" stroke-width="1.1"/><line x1="620.5" y1="171" x2="620.5" y2="189" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".7"/><line x1="612" y1="180.45" x2="629" y2="180.45" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".55"/><rect x="610.5" y="189" width="20" height="2" fill="#d9c9a0"/><rect x="542" y="193" width="104" height="7" fill="#6b3b30"/><rect x="546" y="200" width="3" height="40" fill="#e5dcc2"/><rect x="576" y="200" width="3" height="40" fill="#e5dcc2"/><rect x="609" y="200" width="3" height="40" fill="#e5dcc2"/><rect x="639" y="200" width="3" height="40" fill="#e5dcc2"/><rect x="584" y="206" width="20" height="34" fill="#3a2318" stroke="#e5dcc2"/><rect x="588" y="210" width="12" height="10" fill="url(#cafeGlass)"/><ellipse cx="563" cy="214" rx="16" ry="12.8" fill="url(#cafeHalo)" opacity=".35"/><path d="M555 206H571V222H555Z" fill="url(#cafeGlass)" stroke="#d9c9a0" stroke-width="1.1"/><line x1="563" y1="207" x2="563" y2="222" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".7"/><line x1="555" y1="214.8" x2="571" y2="214.8" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".55"/><rect x="553.5" y="222" width="19" height="2" fill="#d9c9a0"/><ellipse cx="625" cy="214" rx="16" ry="12.8" fill="url(#cafeHalo)" opacity=".35"/><path d="M617 206H633V222H617Z" fill="url(#cafeGlass)" stroke="#d9c9a0" stroke-width="1.1"/><line x1="625" y1="207" x2="625" y2="222" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".7"/><line x1="617" y1="214.8" x2="633" y2="214.8" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".55"/><rect x="615.5" y="222" width="19" height="2" fill="#d9c9a0"/><circle cx="594" cy="203" r="9" fill="url(#cafeHalo)" class="cafe-glow"/><rect x="592" y="200" width="4" height="6" fill="#ffe9a6" stroke="#2a2a20" stroke-width="1"/><path d="M590.5 200L594 197L597.5 200Z" fill="#2a2a20"/><line x1="549" y1="226" x2="576" y2="226" stroke="#e5dcc2" stroke-width="1.6"/><line x1="549" y1="238" x2="576" y2="238" stroke="#e5dcc2" stroke-width="1"/><path d="M549.0 226C547.0 230.2 551.0 233.8 549.0 238" fill="none" stroke="#e5dcc2" stroke-width=".8"/><path d="M554.4 226C552.4 230.2 556.4 233.8 554.4 238" fill="none" stroke="#e5dcc2" stroke-width=".8"/><path d="M559.8 226C557.8 230.2 561.8 233.8 559.8 238" fill="none" stroke="#e5dcc2" stroke-width=".8"/><path d="M565.2 226C563.2 230.2 567.2 233.8 565.2 238" fill="none" stroke="#e5dcc2" stroke-width=".8"/><path d="M570.6 226C568.6 230.2 572.6 233.8 570.6 238" fill="none" stroke="#e5dcc2" stroke-width=".8"/><path d="M576.0 226C574.0 230.2 578.0 233.8 576.0 238" fill="none" stroke="#e5dcc2" stroke-width=".8"/><line x1="612" y1="226" x2="639" y2="226" stroke="#e5dcc2" stroke-width="1.6"/><line x1="612" y1="238" x2="639" y2="238" stroke="#e5dcc2" stroke-width="1"/><path d="M612.0 226C610.0 230.2 614.0 233.8 612.0 238" fill="none" stroke="#e5dcc2" stroke-width=".8"/><path d="M617.4 226C615.4 230.2 619.4 233.8 617.4 238" fill="none" stroke="#e5dcc2" stroke-width=".8"/><path d="M622.8 226C620.8 230.2 624.8 233.8 622.8 238" fill="none" stroke="#e5dcc2" stroke-width=".8"/><path d="M628.2 226C626.2 230.2 630.2 233.8 628.2 238" fill="none" stroke="#e5dcc2" stroke-width=".8"/><path d="M633.6 226C631.6 230.2 635.6 233.8 633.6 238" fill="none" stroke="#e5dcc2" stroke-width=".8"/><path d="M639.0 226C637.0 230.2 641.0 233.8 639.0 238" fill="none" stroke="#e5dcc2" stroke-width=".8"/><circle cx="549.2" cy="237.6" r="4" fill="#1f4a2c"/><circle cx="558.8" cy="237.6" r="4" fill="#1d4429"/><circle cx="554" cy="235.2" r="5.2" fill="#2a5c36"/><circle cx="549.2" cy="236.8" r="1.04" fill="#f2e08a"/><circle cx="554" cy="232.8" r="1.04" fill="#f2e08a"/><circle cx="558.8" cy="236" r="1.04" fill="#f2e08a"/><circle cx="555.6" cy="237.6" r="1.04" fill="#f2e08a"/><circle cx="552.4" cy="235.2" r="1.04" fill="#f2e08a"/><circle cx="631.2" cy="237.6" r="4" fill="#1f4a2c"/><circle cx="640.8" cy="237.6" r="4" fill="#1d4429"/><circle cx="636" cy="235.2" r="5.2" fill="#2a5c36"/><circle cx="631.2" cy="236.8" r="1.04" fill="#f2e08a"/><circle cx="636" cy="232.8" r="1.04" fill="#f2e08a"/><circle cx="640.8" cy="236" r="1.04" fill="#f2e08a"/><circle cx="637.6" cy="237.6" r="1.04" fill="#f2e08a"/><circle cx="634.4" cy="235.2" r="1.04" fill="#f2e08a"/><rect x="724" y="108" width="38" height="132" fill="#b08a68"/><path d="M718 110L743 84L768 110Z" fill="#9c4a34"/><line x1="735.5" y1="91.8" x2="750.5" y2="91.8" stroke="#6c2f22" stroke-width="1"/><line x1="730" y1="97.52" x2="756" y2="97.52" stroke="#6c2f22" stroke-width="1"/><line x1="724.5" y1="103.24" x2="761.5" y2="103.24" stroke="#6c2f22" stroke-width="1"/><line x1="720" y1="107.92" x2="766" y2="107.92" stroke="#6c2f22" stroke-width="1"/><path d="M718 110L743 84L768 110" fill="none" stroke="#6c2f22" stroke-width="2.4"/><ellipse cx="743" cy="134" rx="14" ry="19.2" fill="url(#cafeHalo)" opacity=".35"/><path d="M736 146V129.0A7.0 7.0 0 0 1 750 129.0V146Z" fill="url(#cafeGlass)" stroke="#d9c9a0" stroke-width="1.1"/><line x1="743" y1="123" x2="743" y2="146" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".7"/><line x1="736" y1="135.2" x2="750" y2="135.2" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".55"/><rect x="734.5" y="146" width="17" height="2" fill="#d9c9a0"/><path d="M736 186V169.0A7.0 7.0 0 0 1 750 169.0V186Z" fill="#1b2436" stroke="#d9c9a0" stroke-width="1.1"/><line x1="743" y1="163" x2="743" y2="186" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".7"/><line x1="736" y1="175.2" x2="750" y2="175.2" stroke="#d9c9a0" stroke-width="0.7" stroke-opacity=".55"/><rect x="734.5" y="186" width="17" height="2" fill="#d9c9a0"/><rect x="662" y="148" width="66" height="92" fill="#c3a07c"/><rect x="657" y="142" width="76" height="8" fill="#9c4a34"/><circle cx="660" cy="150" r="3" fill="#9c4a34"/><circle cx="666.3" cy="150" r="3" fill="#9c4a34"/><circle cx="672.6" cy="150" r="3" fill="#9c4a34"/><circle cx="678.9" cy="150" r="3" fill="#9c4a34"/><circle cx="685.2" cy="150" r="3" fill="#9c4a34"/><circle cx="691.5" cy="150" r="3" fill="#9c4a34"/><circle cx="697.8" cy="150" r="3" fill="#9c4a34"/><circle cx="704.1" cy="150" r="3" fill="#9c4a34"/><circle cx="710.4" cy="150" r="3" fill="#9c4a34"/><circle cx="716.7" cy="150" r="3" fill="#9c4a34"/><circle cx="723" cy="150" r="3" fill="#9c4a34"/><circle cx="729.3" cy="150" r="3" fill="#9c4a34"/><ellipse cx="678" cy="175" rx="14" ry="20.8" fill="url(#cafeHalo)" opacity=".35"/><path d="M671 188V169.0A7.0 7.0 0 0 1 685 169.0V188Z" fill="url(#cafeGlass)" stroke="#f0e6cc" stroke-width="1.1"/><line x1="678" y1="163" x2="678" y2="188" stroke="#f0e6cc" stroke-width="0.7" stroke-opacity=".7"/><line x1="671" y1="176.3" x2="685" y2="176.3" stroke="#f0e6cc" stroke-width="0.7" stroke-opacity=".55"/><rect x="669.5" y="188" width="17" height="2" fill="#f0e6cc"/><ellipse cx="708" cy="175" rx="14" ry="20.8" fill="url(#cafeHalo)" opacity=".35"/><path d="M701 188V169.0A7.0 7.0 0 0 1 715 169.0V188Z" fill="url(#cafeGlass)" stroke="#f0e6cc" stroke-width="1.1"/><line x1="708" y1="163" x2="708" y2="188" stroke="#f0e6cc" stroke-width="0.7" stroke-opacity=".7"/><line x1="701" y1="176.3" x2="715" y2="176.3" stroke="#f0e6cc" stroke-width="0.7" stroke-opacity=".55"/><rect x="699.5" y="188" width="17" height="2" fill="#f0e6cc"/><rect x="665" y="190" width="56" height="4" fill="#f0e6cc"/><line x1="667" y1="178" x2="719" y2="178" stroke="#2c2a26" stroke-width="1.6"/><line x1="667" y1="190" x2="719" y2="190" stroke="#2c2a26" stroke-width="1"/><path d="M667.0 178C665.0 182.2 669.0 185.8 667.0 190" fill="none" stroke="#2c2a26" stroke-width=".8"/><path d="M672.2 178C670.2 182.2 674.2 185.8 672.2 190" fill="none" stroke="#2c2a26" stroke-width=".8"/><path d="M677.4 178C675.4 182.2 679.4 185.8 677.4 190" fill="none" stroke="#2c2a26" stroke-width=".8"/><path d="M682.6 178C680.6 182.2 684.6 185.8 682.6 190" fill="none" stroke="#2c2a26" stroke-width=".8"/><path d="M687.8 178C685.8 182.2 689.8 185.8 687.8 190" fill="none" stroke="#2c2a26" stroke-width=".8"/><path d="M693.0 178C691.0 182.2 695.0 185.8 693.0 190" fill="none" stroke="#2c2a26" stroke-width=".8"/><path d="M698.2 178C696.2 182.2 700.2 185.8 698.2 190" fill="none" stroke="#2c2a26" stroke-width=".8"/><path d="M703.4 178C701.4 182.2 705.4 185.8 703.4 190" fill="none" stroke="#2c2a26" stroke-width=".8"/><path d="M708.6 178C706.6 182.2 710.6 185.8 708.6 190" fill="none" stroke="#2c2a26" stroke-width=".8"/><path d="M713.8 178C711.8 182.2 715.8 185.8 713.8 190" fill="none" stroke="#2c2a26" stroke-width=".8"/><path d="M719.0 178C717.0 182.2 721.0 185.8 719.0 190" fill="none" stroke="#2c2a26" stroke-width=".8"/><path d="M670 240V214A12 12 0 0 1 694 214V240Z" fill="#4a2a1c" stroke="#f0e6cc" stroke-width="1.4"/><ellipse cx="710.5" cy="217" rx="15" ry="14.4" fill="url(#cafeHalo)" opacity=".35"/><path d="M703 226V215.5A7.5 7.5 0 0 1 718 215.5V226Z" fill="url(#cafeGlass)" stroke="#f0e6cc" stroke-width="1.1"/><line x1="710.5" y1="209" x2="710.5" y2="226" stroke="#f0e6cc" stroke-width="0.7" stroke-opacity=".7"/><line x1="703" y1="217.9" x2="718" y2="217.9" stroke="#f0e6cc" stroke-width="0.7" stroke-opacity=".55"/><rect x="701.5" y="226" width="18" height="2" fill="#f0e6cc"/><ellipse cx="743" cy="216" rx="16" ry="16" fill="url(#cafeHalo)" opacity=".35"/><path d="M735 226V214.0A8.0 8.0 0 0 1 751 214.0V226Z" fill="url(#cafeGlass)" stroke="#f0e6cc" stroke-width="1.1"/><line x1="743" y1="207" x2="743" y2="226" stroke="#f0e6cc" stroke-width="0.7" stroke-opacity=".7"/><line x1="735" y1="217" x2="751" y2="217" stroke="#f0e6cc" stroke-width="0.7" stroke-opacity=".55"/><rect x="733.5" y="226" width="19" height="2" fill="#f0e6cc"/><circle cx="728" cy="203" r="9" fill="url(#cafeHalo)" class="cafe-glow"/><rect x="726" y="200" width="4" height="6" fill="#ffe9a6" stroke="#2a2a20" stroke-width="1"/><path d="M724.5 200L728 197L731.5 200Z" fill="#2a2a20"/><circle cx="666" cy="202.08" r="2.6" fill="#c94f86" opacity=".9"/><circle cx="676" cy="203.3" r="2.6" fill="#c94f86" opacity=".9"/><circle cx="686" cy="199.546" r="2.6" fill="#c94f86" opacity=".9"/><circle cx="718" cy="200.9" r="2.6" fill="#c94f86" opacity=".9"/><circle cx="728" cy="200.044" r="2.6" fill="#c94f86" opacity=".9"/><circle cx="752" cy="200.097" r="2.6" fill="#c94f86" opacity=".9"/><circle cx="662.7" cy="231.35" r="2.75" fill="#1f4a2c"/><circle cx="669.3" cy="231.35" r="2.75" fill="#1d4429"/><circle cx="666" cy="229.7" r="3.575" fill="#2a5c36"/><circle cx="662.7" cy="230.8" r="0.715" fill="#e27a6a"/><circle cx="666" cy="228.05" r="0.715" fill="#e27a6a"/><circle cx="669.3" cy="230.25" r="0.715" fill="#e27a6a"/><circle cx="667.1" cy="231.35" r="0.715" fill="#e27a6a"/><circle cx="664.9" cy="229.7" r="0.715" fill="#e27a6a"/><path d="M661 232H671L669.5 240H662.5Z" fill="#a5583a"/><rect x="660" y="230.5" width="12" height="2.2" fill="#c06c48"/><circle cx="696.7" cy="231.35" r="2.75" fill="#1f4a2c"/><circle cx="703.3" cy="231.35" r="2.75" fill="#1d4429"/><circle cx="700" cy="229.7" r="3.575" fill="#2a5c36"/><circle cx="696.7" cy="230.8" r="0.715" fill="#f0c96a"/><circle cx="700" cy="228.05" r="0.715" fill="#f0c96a"/><circle cx="703.3" cy="230.25" r="0.715" fill="#f0c96a"/><circle cx="701.1" cy="231.35" r="0.715" fill="#f0c96a"/><circle cx="698.9" cy="229.7" r="0.715" fill="#f0c96a"/><path d="M695 232H705L703.5 240H696.5Z" fill="#a5583a"/><rect x="694" y="230.5" width="12" height="2.2" fill="#c06c48"/><circle cx="748.6" cy="237.3" r="4.5" fill="#1f4a2c"/><circle cx="759.4" cy="237.3" r="4.5" fill="#1d4429"/><circle cx="754" cy="234.6" r="5.85" fill="#2a5c36"/><circle cx="748.6" cy="236.4" r="1.17" fill="#c94f86"/><circle cx="754" cy="231.9" r="1.17" fill="#c94f86"/><circle cx="759.4" cy="235.5" r="1.17" fill="#c94f86"/><circle cx="755.8" cy="237.3" r="1.17" fill="#c94f86"/><circle cx="752.2" cy="234.6" r="1.17" fill="#c94f86"/><rect x="784" y="136" width="58" height="104" fill="#2f5458"/><rect x="842" y="176" width="34" height="64" fill="#3b686b"/><path d="M777 138L813 106L849 138Z" fill="#2b2d3e"/><line x1="802.2" y1="115.6" x2="823.8" y2="115.6" stroke="#1b1c29" stroke-width="1"/><line x1="794.28" y1="122.64" x2="831.72" y2="122.64" stroke="#1b1c29" stroke-width="1"/><line x1="786.36" y1="129.68" x2="839.64" y2="129.68" stroke="#1b1c29" stroke-width="1"/><line x1="779.88" y1="135.44" x2="846.12" y2="135.44" stroke="#1b1c29" stroke-width="1"/><path d="M777 138L813 106L849 138" fill="none" stroke="#1b1c29" stroke-width="2.4"/><circle cx="813" cy="126" r="5" fill="url(#cafeGlass)" stroke="#d9e2da"/><ellipse cx="802" cy="159" rx="16" ry="17.6" fill="url(#cafeHalo)" opacity=".35"/><path d="M794 148H810V170H794Z" fill="url(#cafeGlass)" stroke="#d9e2da" stroke-width="1.1"/><line x1="802" y1="149" x2="802" y2="170" stroke="#d9e2da" stroke-width="0.7" stroke-opacity=".7"/><line x1="794" y1="160.1" x2="810" y2="160.1" stroke="#d9e2da" stroke-width="0.7" stroke-opacity=".55"/><rect x="792.5" y="170" width="19" height="2" fill="#d9e2da"/><path d="M818 148H834V170H818Z" fill="#1b2436" stroke="#d9e2da" stroke-width="1.1"/><line x1="826" y1="149" x2="826" y2="170" stroke="#d9e2da" stroke-width="0.7" stroke-opacity=".7"/><line x1="818" y1="160.1" x2="834" y2="160.1" stroke="#d9e2da" stroke-width="0.7" stroke-opacity=".55"/><rect x="816.5" y="170" width="19" height="2" fill="#d9e2da"/><rect x="839" y="172" width="40" height="5" fill="#d9e2da"/><line x1="842" y1="160" x2="876" y2="160" stroke="#d9e2da" stroke-width="1.6"/><line x1="842" y1="172" x2="876" y2="172" stroke="#d9e2da" stroke-width="1"/><path d="M842.0 160C840.0 164.2 844.0 167.8 842.0 172" fill="none" stroke="#d9e2da" stroke-width=".8"/><path d="M847.7 160C845.7 164.2 849.7 167.8 847.7 172" fill="none" stroke="#d9e2da" stroke-width=".8"/><path d="M853.3 160C851.3 164.2 855.3 167.8 853.3 172" fill="none" stroke="#d9e2da" stroke-width=".8"/><path d="M859.0 160C857.0 164.2 861.0 167.8 859.0 172" fill="none" stroke="#d9e2da" stroke-width=".8"/><path d="M864.7 160C862.7 164.2 866.7 167.8 864.7 172" fill="none" stroke="#d9e2da" stroke-width=".8"/><path d="M870.3 160C868.3 164.2 872.3 167.8 870.3 172" fill="none" stroke="#d9e2da" stroke-width=".8"/><path d="M876.0 160C874.0 164.2 878.0 167.8 876.0 172" fill="none" stroke="#d9e2da" stroke-width=".8"/><circle cx="864.7" cy="163.35" r="2.75" fill="#1f4a2c"/><circle cx="871.3" cy="163.35" r="2.75" fill="#1d4429"/><circle cx="868" cy="161.7" r="3.575" fill="#2a5c36"/><circle cx="864.7" cy="162.8" r="0.715" fill="#e27a6a"/><circle cx="868" cy="160.05" r="0.715" fill="#e27a6a"/><circle cx="871.3" cy="162.25" r="0.715" fill="#e27a6a"/><circle cx="869.1" cy="163.35" r="0.715" fill="#e27a6a"/><circle cx="866.9" cy="161.7" r="0.715" fill="#e27a6a"/><path d="M863 164H873L871.5 172H864.5Z" fill="#a5583a"/><rect x="862" y="162.5" width="12" height="2.2" fill="#c06c48"/><rect x="788" y="184" width="50" height="4" fill="#d9e2da"/><ellipse cx="805" cy="212" rx="22" ry="19.2" fill="url(#cafeHalo)" opacity=".35"/><path d="M794 200H816V224H794Z" fill="url(#cafeGlass)" stroke="#d9e2da" stroke-width="1.1"/><line x1="805" y1="201" x2="805" y2="224" stroke="#d9e2da" stroke-width="0.7" stroke-opacity=".7"/><line x1="794" y1="213.2" x2="816" y2="213.2" stroke="#d9e2da" stroke-width="0.7" stroke-opacity=".55"/><rect x="792.5" y="224" width="25" height="2" fill="#d9e2da"/><rect x="846" y="198" width="22" height="42" fill="#1d2f36" stroke="#d9e2da"/><circle cx="864" cy="220" r="1.3" fill="#e6c872"/><circle cx="838" cy="207" r="9" fill="url(#cafeHalo)" class="cafe-glow"/><rect x="836" y="204" width="4" height="6" fill="#ffe9a6" stroke="#2a2a20" stroke-width="1"/><path d="M834.5 204L838 201L841.5 204Z" fill="#2a2a20"/><line x1="782" y1="231" x2="834" y2="231" stroke="#d9e2da" stroke-width="1.2"/><line x1="782" y1="236" x2="834" y2="236" stroke="#d9e2da" stroke-width="1.2"/><path d="M781 240V229L782 227L783 229V240Z" fill="#d9e2da"/><path d="M786.5 240V229L787.5 227L788.5 229V240Z" fill="#d9e2da"/><path d="M792.0 240V229L793.0 227L794.0 229V240Z" fill="#d9e2da"/><path d="M797.5 240V229L798.5 227L799.5 229V240Z" fill="#d9e2da"/><path d="M803.0 240V229L804.0 227L805.0 229V240Z" fill="#d9e2da"/><path d="M808.5 240V229L809.5 227L810.5 229V240Z" fill="#d9e2da"/><path d="M814.0 240V229L815.0 227L816.0 229V240Z" fill="#d9e2da"/><path d="M819.5 240V229L820.5 227L821.5 229V240Z" fill="#d9e2da"/><path d="M825.0 240V229L826.0 227L827.0 229V240Z" fill="#d9e2da"/><path d="M830.5 240V229L831.5 227L832.5 229V240Z" fill="#d9e2da"/><circle cx="792.6" cy="237.3" r="4.5" fill="#1f4a2c"/><circle cx="803.4" cy="237.3" r="4.5" fill="#1d4429"/><circle cx="798" cy="234.6" r="5.85" fill="#2a5c36"/><circle cx="792.6" cy="236.4" r="1.17" fill="#f08a6a"/><circle cx="798" cy="231.9" r="1.17" fill="#f08a6a"/><circle cx="803.4" cy="235.5" r="1.17" fill="#f08a6a"/><circle cx="799.8" cy="237.3" r="1.17" fill="#f08a6a"/><circle cx="796.2" cy="234.6" r="1.17" fill="#f08a6a"/><circle cx="819.2" cy="237.6" r="4" fill="#1f4a2c"/><circle cx="828.8" cy="237.6" r="4" fill="#1d4429"/><circle cx="824" cy="235.2" r="5.2" fill="#2a5c36"/></g>
                <g id="palms"><path d="M210.94 244Q211.64 174.4 219.317 128L222.683 128Q217.76 174.4 217.06 244Z" fill="#6e5238"/><line x1="211.2" y1="234.5" x2="217.1" y2="233.1" stroke="#4a3524" stroke-width="1.2"/><line x1="211.4" y1="225.2" x2="217.2" y2="223.8" stroke="#4a3524" stroke-width="1.2"/><line x1="211.8" y1="216.2" x2="217.3" y2="214.8" stroke="#4a3524" stroke-width="1.2"/><line x1="212.1" y1="207.4" x2="217.5" y2="206" stroke="#4a3524" stroke-width="1.2"/><line x1="212.6" y1="198.8" x2="217.7" y2="197.4" stroke="#4a3524" stroke-width="1.2"/><line x1="213" y1="190.4" x2="218" y2="189" stroke="#4a3524" stroke-width="1.2"/><line x1="213.6" y1="182.2" x2="218.4" y2="180.8" stroke="#4a3524" stroke-width="1.2"/><line x1="214.2" y1="174.3" x2="218.8" y2="172.9" stroke="#4a3524" stroke-width="1.2"/><line x1="214.8" y1="166.5" x2="219.2" y2="165.1" stroke="#4a3524" stroke-width="1.2"/><line x1="215.5" y1="159" x2="219.7" y2="157.6" stroke="#4a3524" stroke-width="1.2"/><line x1="216.3" y1="151.8" x2="220.3" y2="150.4" stroke="#4a3524" stroke-width="1.2"/><line x1="217.1" y1="144.7" x2="220.9" y2="143.3" stroke="#4a3524" stroke-width="1.2"/><line x1="217.9" y1="137.8" x2="221.6" y2="136.4" stroke="#4a3524" stroke-width="1.2"/><g transform="translate(221 128) scale(0.85)"><g class="sway" style="animation-delay:-1s"><use href="#crownB"/></g></g><circle cx="211.195" cy="243.597" r="2.3375" fill="#1f4a2c"/><circle cx="216.805" cy="243.597" r="2.3375" fill="#1d4429"/><circle cx="214" cy="242.195" r="3.03875" fill="#2a5c36"/><path d="M322.58 244Q321.68 152.8 315.119 92L318.881 92Q328.52000000000004 152.8 329.42 244Z" fill="#6e5238"/><line x1="322.5" y1="234.5" x2="329.2" y2="233.1" stroke="#4a3524" stroke-width="1.2"/><line x1="322.5" y1="225.1" x2="329" y2="223.7" stroke="#4a3524" stroke-width="1.2"/><line x1="322.4" y1="216" x2="328.7" y2="214.6" stroke="#4a3524" stroke-width="1.2"/><line x1="322.2" y1="206.9" x2="328.4" y2="205.5" stroke="#4a3524" stroke-width="1.2"/><line x1="322" y1="198.1" x2="328" y2="196.7" stroke="#4a3524" stroke-width="1.2"/><line x1="321.8" y1="189.4" x2="327.6" y2="188" stroke="#4a3524" stroke-width="1.2"/><line x1="321.5" y1="180.9" x2="327.2" y2="179.5" stroke="#4a3524" stroke-width="1.2"/><line x1="321.2" y1="172.6" x2="326.7" y2="171.2" stroke="#4a3524" stroke-width="1.2"/><line x1="320.8" y1="164.4" x2="326.2" y2="163" stroke="#4a3524" stroke-width="1.2"/><line x1="320.4" y1="156.4" x2="325.7" y2="155" stroke="#4a3524" stroke-width="1.2"/><line x1="320" y1="148.6" x2="325.1" y2="147.2" stroke="#4a3524" stroke-width="1.2"/><line x1="319.5" y1="140.9" x2="324.4" y2="139.5" stroke="#4a3524" stroke-width="1.2"/><line x1="319" y1="133.4" x2="323.8" y2="132" stroke="#4a3524" stroke-width="1.2"/><line x1="318.5" y1="126.1" x2="323.1" y2="124.7" stroke="#4a3524" stroke-width="1.2"/><line x1="317.9" y1="118.9" x2="322.3" y2="117.5" stroke="#4a3524" stroke-width="1.2"/><line x1="317.3" y1="112" x2="321.5" y2="110.6" stroke="#4a3524" stroke-width="1.2"/><line x1="316.6" y1="105.1" x2="320.7" y2="103.7" stroke="#4a3524" stroke-width="1.2"/><line x1="315.9" y1="98.5" x2="319.8" y2="97.1" stroke="#4a3524" stroke-width="1.2"/><g transform="translate(317 92) scale(0.95)"><g class="sway" style="animation-delay:-3s"><use href="#crownA"/></g></g><circle cx="322.865" cy="243.433" r="2.6125" fill="#1f4a2c"/><circle cx="329.135" cy="243.433" r="2.6125" fill="#1d4429"/><circle cx="326" cy="241.865" r="3.39625" fill="#2a5c36"/><path d="M437.12 244Q437.72 181.6 444.416 140L447.584 140Q443.48 181.6 442.88 244Z" fill="#6e5238"/><line x1="437.3" y1="234.5" x2="442.9" y2="233.1" stroke="#4a3524" stroke-width="1.2"/><line x1="437.6" y1="225.3" x2="443" y2="223.9" stroke="#4a3524" stroke-width="1.2"/><line x1="438" y1="216.3" x2="443.1" y2="214.9" stroke="#4a3524" stroke-width="1.2"/><line x1="438.3" y1="207.6" x2="443.3" y2="206.2" stroke="#4a3524" stroke-width="1.2"/><line x1="438.8" y1="199.1" x2="443.6" y2="197.7" stroke="#4a3524" stroke-width="1.2"/><line x1="439.3" y1="190.8" x2="443.9" y2="189.4" stroke="#4a3524" stroke-width="1.2"/><line x1="439.9" y1="182.8" x2="444.2" y2="181.4" stroke="#4a3524" stroke-width="1.2"/><line x1="440.5" y1="175.1" x2="444.6" y2="173.7" stroke="#4a3524" stroke-width="1.2"/><line x1="441.1" y1="167.6" x2="445.1" y2="166.2" stroke="#4a3524" stroke-width="1.2"/><line x1="441.9" y1="160.3" x2="445.6" y2="158.9" stroke="#4a3524" stroke-width="1.2"/><line x1="442.7" y1="153.3" x2="446.2" y2="151.9" stroke="#4a3524" stroke-width="1.2"/><line x1="443.5" y1="146.5" x2="446.9" y2="145.1" stroke="#4a3524" stroke-width="1.2"/><g transform="translate(446 140) scale(0.8)"><g class="sway" style="animation-delay:-5s"><use href="#crownB"/></g></g><circle cx="437.36" cy="243.68" r="2.2" fill="#1f4a2c"/><circle cx="442.64" cy="243.68" r="2.2" fill="#1d4429"/><circle cx="440" cy="242.36" r="2.86" fill="#2a5c36"/><path d="M534.76 244Q535.76 145.60000000000002 546.218 80L549.782 80Q542.24 145.60000000000002 541.24 244Z" fill="#6e5238"/><line x1="534.9" y1="234.5" x2="541.3" y2="233.1" stroke="#4a3524" stroke-width="1.2"/><line x1="535.2" y1="225.1" x2="541.4" y2="223.7" stroke="#4a3524" stroke-width="1.2"/><line x1="535.4" y1="215.9" x2="541.5" y2="214.5" stroke="#4a3524" stroke-width="1.2"/><line x1="535.7" y1="206.8" x2="541.7" y2="205.4" stroke="#4a3524" stroke-width="1.2"/><line x1="536.1" y1="198" x2="541.8" y2="196.6" stroke="#4a3524" stroke-width="1.2"/><line x1="536.5" y1="189.2" x2="542.1" y2="187.8" stroke="#4a3524" stroke-width="1.2"/><line x1="536.9" y1="180.6" x2="542.4" y2="179.2" stroke="#4a3524" stroke-width="1.2"/><line x1="537.3" y1="172.2" x2="542.7" y2="170.8" stroke="#4a3524" stroke-width="1.2"/><line x1="537.8" y1="163.9" x2="543" y2="162.5" stroke="#4a3524" stroke-width="1.2"/><line x1="538.4" y1="155.8" x2="543.4" y2="154.4" stroke="#4a3524" stroke-width="1.2"/><line x1="538.9" y1="147.8" x2="543.8" y2="146.4" stroke="#4a3524" stroke-width="1.2"/><line x1="539.5" y1="140" x2="544.3" y2="138.6" stroke="#4a3524" stroke-width="1.2"/><line x1="540.2" y1="132.4" x2="544.8" y2="131" stroke="#4a3524" stroke-width="1.2"/><line x1="540.9" y1="124.9" x2="545.3" y2="123.5" stroke="#4a3524" stroke-width="1.2"/><line x1="541.6" y1="117.6" x2="545.9" y2="116.2" stroke="#4a3524" stroke-width="1.2"/><line x1="542.3" y1="110.4" x2="546.5" y2="109" stroke="#4a3524" stroke-width="1.2"/><line x1="543.1" y1="103.4" x2="547.2" y2="102" stroke="#4a3524" stroke-width="1.2"/><line x1="544" y1="96.5" x2="547.9" y2="95.1" stroke="#4a3524" stroke-width="1.2"/><line x1="544.8" y1="89.8" x2="548.6" y2="88.4" stroke="#4a3524" stroke-width="1.2"/><g transform="translate(548 80) scale(0.9)"><g class="sway" style="animation-delay:-2s"><use href="#crownC"/></g></g><circle cx="535.03" cy="243.515" r="2.475" fill="#1f4a2c"/><circle cx="540.97" cy="243.515" r="2.475" fill="#1d4429"/><circle cx="538" cy="242.03" r="3.2175" fill="#2a5c36"/><path d="M648.76 244Q647.96 167.2 642.218 116L645.782 116Q654.44 167.2 655.24 244Z" fill="#6e5238"/><line x1="648.7" y1="234.5" x2="655" y2="233.1" stroke="#4a3524" stroke-width="1.2"/><line x1="648.6" y1="225.2" x2="654.8" y2="223.8" stroke="#4a3524" stroke-width="1.2"/><line x1="648.5" y1="216.1" x2="654.4" y2="214.7" stroke="#4a3524" stroke-width="1.2"/><line x1="648.3" y1="207.2" x2="654.1" y2="205.8" stroke="#4a3524" stroke-width="1.2"/><line x1="648.1" y1="198.5" x2="653.7" y2="197.1" stroke="#4a3524" stroke-width="1.2"/><line x1="647.8" y1="190" x2="653.2" y2="188.6" stroke="#4a3524" stroke-width="1.2"/><line x1="647.5" y1="181.7" x2="652.7" y2="180.3" stroke="#4a3524" stroke-width="1.2"/><line x1="647.1" y1="173.6" x2="652.1" y2="172.2" stroke="#4a3524" stroke-width="1.2"/><line x1="646.7" y1="165.7" x2="651.5" y2="164.3" stroke="#4a3524" stroke-width="1.2"/><line x1="646.2" y1="158" x2="650.8" y2="156.6" stroke="#4a3524" stroke-width="1.2"/><line x1="645.6" y1="150.5" x2="650.1" y2="149.1" stroke="#4a3524" stroke-width="1.2"/><line x1="645.1" y1="143.2" x2="649.3" y2="141.8" stroke="#4a3524" stroke-width="1.2"/><line x1="644.4" y1="136.1" x2="648.5" y2="134.7" stroke="#4a3524" stroke-width="1.2"/><line x1="643.7" y1="129.2" x2="647.7" y2="127.8" stroke="#4a3524" stroke-width="1.2"/><line x1="643" y1="122.5" x2="646.7" y2="121.1" stroke="#4a3524" stroke-width="1.2"/><g transform="translate(644 116) scale(0.9)"><g class="sway" style="animation-delay:-4s"><use href="#crownA"/></g></g><circle cx="649.03" cy="243.515" r="2.475" fill="#1f4a2c"/><circle cx="654.97" cy="243.515" r="2.475" fill="#1d4429"/><circle cx="652" cy="242.03" r="3.2175" fill="#2a5c36"/><path d="M772.4 244Q773.1999999999999 154.0 782.02 94L785.98 94Q780.4 154.0 779.6 244Z" fill="#6e5238"/><line x1="772.6" y1="234.5" x2="779.6" y2="233.1" stroke="#4a3524" stroke-width="1.2"/><line x1="772.8" y1="225.1" x2="779.7" y2="223.7" stroke="#4a3524" stroke-width="1.2"/><line x1="773.1" y1="216" x2="779.8" y2="214.6" stroke="#4a3524" stroke-width="1.2"/><line x1="773.4" y1="207" x2="779.9" y2="205.6" stroke="#4a3524" stroke-width="1.2"/><line x1="773.7" y1="198.1" x2="780" y2="196.7" stroke="#4a3524" stroke-width="1.2"/><line x1="774.1" y1="189.5" x2="780.2" y2="188.1" stroke="#4a3524" stroke-width="1.2"/><line x1="774.5" y1="181" x2="780.5" y2="179.6" stroke="#4a3524" stroke-width="1.2"/><line x1="774.9" y1="172.7" x2="780.8" y2="171.3" stroke="#4a3524" stroke-width="1.2"/><line x1="775.4" y1="164.5" x2="781.1" y2="163.1" stroke="#4a3524" stroke-width="1.2"/><line x1="775.9" y1="156.5" x2="781.4" y2="155.1" stroke="#4a3524" stroke-width="1.2"/><line x1="776.5" y1="148.7" x2="781.8" y2="147.3" stroke="#4a3524" stroke-width="1.2"/><line x1="777.1" y1="141.1" x2="782.2" y2="139.7" stroke="#4a3524" stroke-width="1.2"/><line x1="777.7" y1="133.6" x2="782.7" y2="132.2" stroke="#4a3524" stroke-width="1.2"/><line x1="778.4" y1="126.3" x2="783.2" y2="124.9" stroke="#4a3524" stroke-width="1.2"/><line x1="779.1" y1="119.2" x2="783.7" y2="117.8" stroke="#4a3524" stroke-width="1.2"/><line x1="779.8" y1="112.2" x2="784.2" y2="110.8" stroke="#4a3524" stroke-width="1.2"/><line x1="780.6" y1="105.5" x2="784.8" y2="104.1" stroke="#4a3524" stroke-width="1.2"/><g transform="translate(784 94) scale(1)"><g class="sway" style="animation-delay:-6s"><use href="#crownB"/></g></g><circle cx="772.7" cy="243.35" r="2.75" fill="#1f4a2c"/><circle cx="779.3" cy="243.35" r="2.75" fill="#1d4429"/><circle cx="776" cy="241.7" r="3.575" fill="#2a5c36"/><path d="M880.94 244Q880.24 172.0 875.317 124L878.683 124Q886.3599999999999 172.0 887.06 244Z" fill="#6e5238"/><line x1="880.9" y1="234.5" x2="886.8" y2="233.1" stroke="#4a3524" stroke-width="1.2"/><line x1="880.8" y1="225.2" x2="886.6" y2="223.8" stroke="#4a3524" stroke-width="1.2"/><line x1="880.7" y1="216.2" x2="886.3" y2="214.8" stroke="#4a3524" stroke-width="1.2"/><line x1="880.5" y1="207.3" x2="885.9" y2="205.9" stroke="#4a3524" stroke-width="1.2"/><line x1="880.3" y1="198.7" x2="885.5" y2="197.3" stroke="#4a3524" stroke-width="1.2"/><line x1="880" y1="190.2" x2="885.1" y2="188.8" stroke="#4a3524" stroke-width="1.2"/><line x1="879.7" y1="182" x2="884.5" y2="180.6" stroke="#4a3524" stroke-width="1.2"/><line x1="879.3" y1="174" x2="884" y2="172.6" stroke="#4a3524" stroke-width="1.2"/><line x1="878.9" y1="166.2" x2="883.4" y2="164.8" stroke="#4a3524" stroke-width="1.2"/><line x1="878.4" y1="158.7" x2="882.7" y2="157.3" stroke="#4a3524" stroke-width="1.2"/><line x1="877.9" y1="151.3" x2="882" y2="149.9" stroke="#4a3524" stroke-width="1.2"/><line x1="877.3" y1="144.2" x2="881.3" y2="142.8" stroke="#4a3524" stroke-width="1.2"/><line x1="876.7" y1="137.2" x2="880.4" y2="135.8" stroke="#4a3524" stroke-width="1.2"/><line x1="876" y1="130.5" x2="879.6" y2="129.1" stroke="#4a3524" stroke-width="1.2"/><g transform="translate(877 124) scale(0.85)"><g class="sway" style="animation-delay:-2.5s"><use href="#crownA"/></g></g><circle cx="881.195" cy="243.597" r="2.3375" fill="#1f4a2c"/><circle cx="886.805" cy="243.597" r="2.3375" fill="#1d4429"/><circle cx="884" cy="242.195" r="3.03875" fill="#2a5c36"/><circle cx="295.2" cy="240.6" r="4" fill="#1f4a2c"/><circle cx="304.8" cy="240.6" r="4" fill="#1d4429"/><circle cx="300" cy="238.2" r="5.2" fill="#2a5c36"/><circle cx="295.2" cy="239.8" r="1.04" fill="#e8b4c0"/><circle cx="300" cy="235.8" r="1.04" fill="#e8b4c0"/><circle cx="304.8" cy="239" r="1.04" fill="#e8b4c0"/><circle cx="301.6" cy="240.6" r="1.04" fill="#e8b4c0"/><circle cx="298.4" cy="238.2" r="1.04" fill="#e8b4c0"/><circle cx="312.4" cy="241.2" r="3" fill="#1f4a2c"/><circle cx="319.6" cy="241.2" r="3" fill="#1d4429"/><circle cx="316" cy="239.4" r="3.9" fill="#2a5c36"/><circle cx="427.8" cy="240.9" r="3.5" fill="#1f4a2c"/><circle cx="436.2" cy="240.9" r="3.5" fill="#1d4429"/><circle cx="432" cy="238.8" r="4.55" fill="#2a5c36"/><circle cx="527.2" cy="240.6" r="4" fill="#1f4a2c"/><circle cx="536.8" cy="240.6" r="4" fill="#1d4429"/><circle cx="532" cy="238.2" r="5.2" fill="#2a5c36"/><circle cx="527.2" cy="239.8" r="1.04" fill="#f2e08a"/><circle cx="532" cy="235.8" r="1.04" fill="#f2e08a"/><circle cx="536.8" cy="239" r="1.04" fill="#f2e08a"/><circle cx="533.6" cy="240.6" r="1.04" fill="#f2e08a"/><circle cx="530.4" cy="238.2" r="1.04" fill="#f2e08a"/><circle cx="638.4" cy="241.2" r="3" fill="#1f4a2c"/><circle cx="645.6" cy="241.2" r="3" fill="#1d4429"/><circle cx="642" cy="239.4" r="3.9" fill="#2a5c36"/><circle cx="760.6" cy="240.3" r="4.5" fill="#1f4a2c"/><circle cx="771.4" cy="240.3" r="4.5" fill="#1d4429"/><circle cx="766" cy="237.6" r="5.85" fill="#2a5c36"/><circle cx="760.6" cy="239.4" r="1.17" fill="#e8b4c0"/><circle cx="766" cy="234.9" r="1.17" fill="#e8b4c0"/><circle cx="771.4" cy="238.5" r="1.17" fill="#e8b4c0"/><circle cx="767.8" cy="240.3" r="1.17" fill="#e8b4c0"/><circle cx="764.2" cy="237.6" r="1.17" fill="#e8b4c0"/><circle cx="869.8" cy="240.9" r="3.5" fill="#1f4a2c"/><circle cx="878.2" cy="240.9" r="3.5" fill="#1d4429"/><circle cx="874" cy="238.8" r="4.55" fill="#2a5c36"/></g>
                <!-- bangketa -->
                <g id="walkway"><rect x="0" y="240" width="1000" height="22" fill="url(#paver)"/><rect x="0" y="240" width="1000" height="2" fill="#8a8372"/><rect x="0" y="252" width="1000" height="10" fill="#000" opacity=".12"/></g>
                <g id="cafe"><ellipse class="cafe-glow" cx="107" cy="247" rx="120" ry="13" fill="url(#cafeHalo)"/><rect x="14" y="96" width="186" height="144" fill="url(#cafeWall)"/><line x1="14" y1="106" x2="200" y2="106" stroke="#000" stroke-width="0.6" stroke-opacity=".14"/><line x1="14" y1="115" x2="200" y2="115" stroke="#000" stroke-width="0.6" stroke-opacity=".14"/><line x1="14" y1="124" x2="200" y2="124" stroke="#000" stroke-width="0.6" stroke-opacity=".14"/><line x1="14" y1="133" x2="200" y2="133" stroke="#000" stroke-width="0.6" stroke-opacity=".14"/><line x1="14" y1="142" x2="200" y2="142" stroke="#000" stroke-width="0.6" stroke-opacity=".14"/><line x1="14" y1="151" x2="200" y2="151" stroke="#000" stroke-width="0.6" stroke-opacity=".14"/><line x1="14" y1="160" x2="200" y2="160" stroke="#000" stroke-width="0.6" stroke-opacity=".14"/><line x1="14" y1="169" x2="200" y2="169" stroke="#000" stroke-width="0.6" stroke-opacity=".14"/><line x1="14" y1="178" x2="200" y2="178" stroke="#000" stroke-width="0.6" stroke-opacity=".14"/><line x1="14" y1="187" x2="200" y2="187" stroke="#000" stroke-width="0.6" stroke-opacity=".14"/><line x1="14" y1="196" x2="200" y2="196" stroke="#000" stroke-width="0.6" stroke-opacity=".14"/><line x1="14" y1="205" x2="200" y2="205" stroke="#000" stroke-width="0.6" stroke-opacity=".14"/><line x1="14" y1="214" x2="200" y2="214" stroke="#000" stroke-width="0.6" stroke-opacity=".14"/><line x1="14" y1="223" x2="200" y2="223" stroke="#000" stroke-width="0.6" stroke-opacity=".14"/><line x1="14" y1="232" x2="200" y2="232" stroke="#000" stroke-width="0.6" stroke-opacity=".14"/><path d="M36 92L107 58L178 92Z" fill="#2a1a11" stroke="url(#cafeGold)" stroke-width="2.4"/><path d="M50 89L107 64L164 89Z" fill="none" stroke="#c9a84c" stroke-width=".7" stroke-opacity=".55"/><circle cx="22.7" cy="82.35" r="2.75" fill="#1f4a2c"/><circle cx="29.3" cy="82.35" r="2.75" fill="#1d4429"/><circle cx="26" cy="80.7" r="3.575" fill="#2a5c36"/><circle cx="22.7" cy="81.8" r="0.715" fill="#f2e08a"/><circle cx="26" cy="79.05" r="0.715" fill="#f2e08a"/><circle cx="29.3" cy="81.25" r="0.715" fill="#f2e08a"/><circle cx="27.1" cy="82.35" r="0.715" fill="#f2e08a"/><circle cx="24.9" cy="80.7" r="0.715" fill="#f2e08a"/><path d="M21 83H31L29.5 91H22.5Z" fill="#a5583a"/><rect x="20" y="81.5" width="12" height="2.2" fill="#c06c48"/><circle cx="184.7" cy="82.35" r="2.75" fill="#1f4a2c"/><circle cx="191.3" cy="82.35" r="2.75" fill="#1d4429"/><circle cx="188" cy="80.7" r="3.575" fill="#2a5c36"/><circle cx="184.7" cy="81.8" r="0.715" fill="#f2e08a"/><circle cx="188" cy="79.05" r="0.715" fill="#f2e08a"/><circle cx="191.3" cy="81.25" r="0.715" fill="#f2e08a"/><circle cx="189.1" cy="82.35" r="0.715" fill="#f2e08a"/><circle cx="186.9" cy="80.7" r="0.715" fill="#f2e08a"/><path d="M183 83H193L191.5 91H184.5Z" fill="#a5583a"/><rect x="182" y="81.5" width="12" height="2.2" fill="#c06c48"/><g transform="translate(107 78)"><circle r="11.5" fill="#120c08" stroke="url(#cafeGold)" stroke-width="1.5"/><g class="steam" fill="none" stroke="#f0ead8" stroke-width="1" stroke-linecap="round"><path d="M-3 -3q-1.5 -2 0 -4"/><path d="M0 -3.4q-1.5 -2 0 -4.2"/><path d="M3 -3q-1.5 -2 0 -4"/></g><path d="M-5.6 -1.4H4.4V2Q4.4 7 -.6 7Q-5.6 7 -5.6 2Z" fill="url(#cafeGold)"/><path d="M4.4 0h1.4a2.2 2.2 0 0 1 0 4.4h-1.8" fill="none" stroke="#c9a84c" stroke-width="1.2"/></g><rect x="8" y="91" width="198" height="6" fill="url(#cafeGold)"/><rect x="14" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="21" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="28" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="35" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="42" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="49" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="56" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="63" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="70" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="77" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="84" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="91" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="98" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="105" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="112" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="119" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="126" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="133" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="140" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="147" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="154" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="161" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="168" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="175" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="182" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="189" y="97" width="4" height="3" fill="#e8dcbc"/><rect x="196" y="97" width="4" height="3" fill="#e8dcbc"/><ellipse cx="40" cy="129.5" rx="16" ry="29.6" fill="url(#cafeHalo)" opacity=".35"/><path d="M32 148V119.0A8.0 8.0 0 0 1 48 119.0V148Z" fill="url(#cafeGlass)" stroke="#e6c872" stroke-width="1.1"/><line x1="40" y1="112" x2="40" y2="148" stroke="#e6c872" stroke-width="0.7" stroke-opacity=".7"/><line x1="32" y1="131.35" x2="48" y2="131.35" stroke="#e6c872" stroke-width="0.7" stroke-opacity=".55"/><rect x="30.5" y="148" width="19" height="2" fill="#e6c872"/><ellipse cx="74" cy="129.5" rx="16" ry="29.6" fill="url(#cafeHalo)" opacity=".35"/><path d="M66 148V119.0A8.0 8.0 0 0 1 82 119.0V148Z" fill="url(#cafeGlass)" stroke="#e6c872" stroke-width="1.1"/><line x1="74" y1="112" x2="74" y2="148" stroke="#e6c872" stroke-width="0.7" stroke-opacity=".7"/><line x1="66" y1="131.35" x2="82" y2="131.35" stroke="#e6c872" stroke-width="0.7" stroke-opacity=".55"/><rect x="64.5" y="148" width="19" height="2" fill="#e6c872"/><ellipse cx="107" cy="129.5" rx="14" ry="29.6" fill="url(#cafeHalo)" opacity=".35"/><path d="M100.0 148V118.0A7.0 7.0 0 0 1 114.0 118.0V148Z" fill="url(#cafeGlass)" stroke="#e6c872" stroke-width="1.1"/><line x1="107" y1="112" x2="107" y2="148" stroke="#e6c872" stroke-width="0.7" stroke-opacity=".7"/><line x1="100" y1="131.35" x2="114" y2="131.35" stroke="#e6c872" stroke-width="0.7" stroke-opacity=".55"/><rect x="98.5" y="148" width="17" height="2" fill="#e6c872"/><ellipse cx="142" cy="129.5" rx="16" ry="29.6" fill="url(#cafeHalo)" opacity=".35"/><path d="M134 148V119.0A8.0 8.0 0 0 1 150 119.0V148Z" fill="url(#cafeGlass)" stroke="#e6c872" stroke-width="1.1"/><line x1="142" y1="112" x2="142" y2="148" stroke="#e6c872" stroke-width="0.7" stroke-opacity=".7"/><line x1="134" y1="131.35" x2="150" y2="131.35" stroke="#e6c872" stroke-width="0.7" stroke-opacity=".55"/><rect x="132.5" y="148" width="19" height="2" fill="#e6c872"/><ellipse cx="174" cy="129.5" rx="16" ry="29.6" fill="url(#cafeHalo)" opacity=".35"/><path d="M166 148V119.0A8.0 8.0 0 0 1 182 119.0V148Z" fill="url(#cafeGlass)" stroke="#e6c872" stroke-width="1.1"/><line x1="174" y1="112" x2="174" y2="148" stroke="#e6c872" stroke-width="0.7" stroke-opacity=".7"/><line x1="166" y1="131.35" x2="182" y2="131.35" stroke="#e6c872" stroke-width="0.7" stroke-opacity=".55"/><rect x="164.5" y="148" width="19" height="2" fill="#e6c872"/><rect x="18" y="101" width="7" height="62" fill="#e8dcbc"/><line x1="20.3" y1="104" x2="20.3" y2="160" stroke="#b9a97f" stroke-width="0.8"/><line x1="22.8" y1="104" x2="22.8" y2="160" stroke="#b9a97f" stroke-width="0.8"/><rect x="16" y="101" width="11" height="3.5" fill="#f4ecd4"/><rect x="16" y="159.5" width="11" height="3.5" fill="#f4ecd4"/><rect x="54" y="101" width="7" height="62" fill="#e8dcbc"/><line x1="56.3" y1="104" x2="56.3" y2="160" stroke="#b9a97f" stroke-width="0.8"/><line x1="58.8" y1="104" x2="58.8" y2="160" stroke="#b9a97f" stroke-width="0.8"/><rect x="52" y="101" width="11" height="3.5" fill="#f4ecd4"/><rect x="52" y="159.5" width="11" height="3.5" fill="#f4ecd4"/><rect x="153" y="101" width="7" height="62" fill="#e8dcbc"/><line x1="155.3" y1="104" x2="155.3" y2="160" stroke="#b9a97f" stroke-width="0.8"/><line x1="157.8" y1="104" x2="157.8" y2="160" stroke="#b9a97f" stroke-width="0.8"/><rect x="151" y="101" width="11" height="3.5" fill="#f4ecd4"/><rect x="151" y="159.5" width="11" height="3.5" fill="#f4ecd4"/><rect x="189" y="101" width="7" height="62" fill="#e8dcbc"/><line x1="191.3" y1="104" x2="191.3" y2="160" stroke="#b9a97f" stroke-width="0.8"/><line x1="193.8" y1="104" x2="193.8" y2="160" stroke="#b9a97f" stroke-width="0.8"/><rect x="187" y="101" width="11" height="3.5" fill="#f4ecd4"/><rect x="187" y="159.5" width="11" height="3.5" fill="#f4ecd4"/><rect x="8" y="163" width="198" height="6" fill="#efe5c8"/><rect x="8" y="169" width="198" height="2.5" fill="#000" opacity=".35"/><path d="M24 171h7v2q-1 6 -7 8z" fill="#cdbd92"/><path d="M70 171h7v2q-1 6 -7 8z" fill="#cdbd92"/><path d="M140 171h7v2q-1 6 -7 8z" fill="#cdbd92"/><path d="M184 171h7v2q-1 6 -7 8z" fill="#cdbd92"/><line x1="10" y1="148" x2="204" y2="148" stroke="#e6c872" stroke-width="1.6"/><line x1="10" y1="163" x2="204" y2="163" stroke="#e6c872" stroke-width="1"/><path d="M10.0 148C8.0 153.2 12.0 157.8 10.0 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M17.2 148C15.2 153.2 19.2 157.8 17.2 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M24.4 148C22.4 153.2 26.4 157.8 24.4 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M31.6 148C29.6 153.2 33.6 157.8 31.6 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M38.7 148C36.7 153.2 40.7 157.8 38.7 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M45.9 148C43.9 153.2 47.9 157.8 45.9 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M53.1 148C51.1 153.2 55.1 157.8 53.1 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M60.3 148C58.3 153.2 62.3 157.8 60.3 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M67.5 148C65.5 153.2 69.5 157.8 67.5 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M74.7 148C72.7 153.2 76.7 157.8 74.7 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M81.9 148C79.9 153.2 83.9 157.8 81.9 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M89.0 148C87.0 153.2 91.0 157.8 89.0 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M96.2 148C94.2 153.2 98.2 157.8 96.2 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M103.4 148C101.4 153.2 105.4 157.8 103.4 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M110.6 148C108.6 153.2 112.6 157.8 110.6 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M117.8 148C115.8 153.2 119.8 157.8 117.8 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M125.0 148C123.0 153.2 127.0 157.8 125.0 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M132.1 148C130.1 153.2 134.1 157.8 132.1 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M139.3 148C137.3 153.2 141.3 157.8 139.3 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M146.5 148C144.5 153.2 148.5 157.8 146.5 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M153.7 148C151.7 153.2 155.7 157.8 153.7 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M160.9 148C158.9 153.2 162.9 157.8 160.9 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M168.1 148C166.1 153.2 170.1 157.8 168.1 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M175.3 148C173.3 153.2 177.3 157.8 175.3 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M182.4 148C180.4 153.2 184.4 157.8 182.4 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M189.6 148C187.6 153.2 191.6 157.8 189.6 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M196.8 148C194.8 153.2 198.8 157.8 196.8 163" fill="none" stroke="#e6c872" stroke-width=".8"/><path d="M204.0 148C202.0 153.2 206.0 157.8 204.0 163" fill="none" stroke="#e6c872" stroke-width=".8"/><rect x="8" y="145" width="4" height="18" fill="#efe5c8"/><circle cx="10" cy="144" r="2.6" fill="#e6c872"/><rect x="68" y="145" width="4" height="18" fill="#efe5c8"/><circle cx="70" cy="144" r="2.6" fill="#e6c872"/><rect x="140" y="145" width="4" height="18" fill="#efe5c8"/><circle cx="142" cy="144" r="2.6" fill="#e6c872"/><rect x="202" y="145" width="4" height="18" fill="#efe5c8"/><circle cx="204" cy="144" r="2.6" fill="#e6c872"/><circle cx="38.7" cy="154.35" r="2.75" fill="#1f4a2c"/><circle cx="45.3" cy="154.35" r="2.75" fill="#1d4429"/><circle cx="42" cy="152.7" r="3.575" fill="#2a5c36"/><circle cx="38.7" cy="153.8" r="0.715" fill="#e27a6a"/><circle cx="42" cy="151.05" r="0.715" fill="#e27a6a"/><circle cx="45.3" cy="153.25" r="0.715" fill="#e27a6a"/><circle cx="43.1" cy="154.35" r="0.715" fill="#e27a6a"/><circle cx="40.9" cy="152.7" r="0.715" fill="#e27a6a"/><path d="M37 155H47L45.5 163H38.5Z" fill="#a5583a"/><rect x="36" y="153.5" width="12" height="2.2" fill="#c06c48"/><circle cx="118.7" cy="154.35" r="2.75" fill="#1f4a2c"/><circle cx="125.3" cy="154.35" r="2.75" fill="#1d4429"/><circle cx="122" cy="152.7" r="3.575" fill="#2a5c36"/><circle cx="118.7" cy="153.8" r="0.715" fill="#f0c96a"/><circle cx="122" cy="151.05" r="0.715" fill="#f0c96a"/><circle cx="125.3" cy="153.25" r="0.715" fill="#f0c96a"/><circle cx="123.1" cy="154.35" r="0.715" fill="#f0c96a"/><circle cx="120.9" cy="152.7" r="0.715" fill="#f0c96a"/><path d="M117 155H127L125.5 163H118.5Z" fill="#a5583a"/><rect x="116" y="153.5" width="12" height="2.2" fill="#c06c48"/><circle cx="166.7" cy="154.35" r="2.75" fill="#1f4a2c"/><circle cx="173.3" cy="154.35" r="2.75" fill="#1d4429"/><circle cx="170" cy="152.7" r="3.575" fill="#2a5c36"/><circle cx="166.7" cy="153.8" r="0.715" fill="#e27a6a"/><circle cx="170" cy="151.05" r="0.715" fill="#e27a6a"/><circle cx="173.3" cy="153.25" r="0.715" fill="#e27a6a"/><circle cx="171.1" cy="154.35" r="0.715" fill="#e27a6a"/><circle cx="168.9" cy="152.7" r="0.715" fill="#e27a6a"/><path d="M165 155H175L173.5 163H166.5Z" fill="#a5583a"/><rect x="164" y="153.5" width="12" height="2.2" fill="#c06c48"/><rect x="32" y="174" width="150" height="19" fill="#120c08" stroke="url(#cafeGold)" stroke-width="1.4"/><rect x="35" y="177" width="144" height="13" fill="none" stroke="#c9a84c" stroke-width=".5" stroke-opacity=".6"/><text x="107" y="188" text-anchor="middle" font-family="Cormorant Garamond,serif" font-size="13" font-weight="700" letter-spacing="3.2" fill="#e6c872">SIPPERÉ CAFÉ</text><path d="M22.0 196H30.3L27.7 206H18.0Z" fill="#f0ead8"/><path d="M18.0 206a4.8 4.5 0 0 0 9.7 0Z" fill="#f0ead8"/><path d="M30.3 196H38.7L37.3 206H27.7Z" fill="#8c2f28"/><path d="M27.7 206a4.8 4.5 0 0 0 9.7 0Z" fill="#8c2f28"/><path d="M38.7 196H47.0L47.0 206H37.3Z" fill="#f0ead8"/><path d="M37.3 206a4.8 4.5 0 0 0 9.7 0Z" fill="#f0ead8"/><path d="M47.0 196H55.3L56.7 206H47.0Z" fill="#8c2f28"/><path d="M47.0 206a4.8 4.5 0 0 0 9.7 0Z" fill="#8c2f28"/><path d="M55.3 196H63.7L66.3 206H56.7Z" fill="#f0ead8"/><path d="M56.7 206a4.8 4.5 0 0 0 9.7 0Z" fill="#f0ead8"/><path d="M63.7 196H72.0L76.0 206H66.3Z" fill="#8c2f28"/><path d="M66.3 206a4.8 4.5 0 0 0 9.7 0Z" fill="#8c2f28"/><path d="M142.0 196H150.3L147.7 206H138.0Z" fill="#f0ead8"/><path d="M138.0 206a4.8 4.5 0 0 0 9.7 0Z" fill="#f0ead8"/><path d="M150.3 196H158.7L157.3 206H147.7Z" fill="#8c2f28"/><path d="M147.7 206a4.8 4.5 0 0 0 9.7 0Z" fill="#8c2f28"/><path d="M158.7 196H167.0L167.0 206H157.3Z" fill="#f0ead8"/><path d="M157.3 206a4.8 4.5 0 0 0 9.7 0Z" fill="#f0ead8"/><path d="M167.0 196H175.3L176.7 206H167.0Z" fill="#8c2f28"/><path d="M167.0 206a4.8 4.5 0 0 0 9.7 0Z" fill="#8c2f28"/><path d="M175.3 196H183.7L186.3 206H176.7Z" fill="#f0ead8"/><path d="M176.7 206a4.8 4.5 0 0 0 9.7 0Z" fill="#f0ead8"/><path d="M183.7 196H192.0L196.0 206H186.3Z" fill="#8c2f28"/><path d="M186.3 206a4.8 4.5 0 0 0 9.7 0Z" fill="#8c2f28"/><rect x="21" y="210" width="50" height="26" fill="url(#cafeGlass)"/><line x1="27" y1="221" x2="65" y2="221" stroke="#7a4a24" stroke-width="1.4"/><rect x="29" y="216" width="4" height="5" fill="#5a3b1c"/><rect x="36.4" y="216" width="4" height="5" fill="#5a3b1c"/><rect x="43.8" y="216" width="4" height="5" fill="#5a3b1c"/><rect x="51.2" y="216" width="4" height="5" fill="#5a3b1c"/><rect x="58.6" y="216" width="4" height="5" fill="#5a3b1c"/><rect x="21" y="229" width="50" height="7" fill="#4a2f1c"/><rect x="21" y="210" width="50" height="26" fill="none" stroke="url(#cafeGold)" stroke-width="1.6"/><line x1="46" y1="210" x2="46" y2="236" stroke="#c9a84c" stroke-width="0.9"/><rect x="19" y="236" width="54" height="4" fill="#efe5c8"/><rect x="143" y="210" width="50" height="26" fill="url(#cafeGlass)"/><line x1="149" y1="221" x2="187" y2="221" stroke="#7a4a24" stroke-width="1.4"/><rect x="151" y="216" width="4" height="5" fill="#5a3b1c"/><rect x="158.4" y="216" width="4" height="5" fill="#5a3b1c"/><rect x="165.8" y="216" width="4" height="5" fill="#5a3b1c"/><rect x="173.2" y="216" width="4" height="5" fill="#5a3b1c"/><rect x="180.6" y="216" width="4" height="5" fill="#5a3b1c"/><rect x="143" y="229" width="50" height="7" fill="#4a2f1c"/><rect x="143" y="210" width="50" height="26" fill="none" stroke="url(#cafeGold)" stroke-width="1.6"/><line x1="168" y1="210" x2="168" y2="236" stroke="#c9a84c" stroke-width="0.9"/><rect x="141" y="236" width="54" height="4" fill="#efe5c8"/><path d="M84 240V207A23 14 0 0 1 130 207V240Z" fill="url(#cafeGlass)" stroke="url(#cafeGold)" stroke-width="2.2"/><line x1="107" y1="194" x2="107" y2="240" stroke="#8a6f2e" stroke-width="1.6"/><line x1="85" y1="208" x2="129" y2="208" stroke="#8a6f2e" stroke-width="1.2"/><line x1="95.5" y1="208" x2="95.5" y2="240" stroke="#8a6f2e" stroke-width="0.7"/><line x1="118.5" y1="208" x2="118.5" y2="240" stroke="#8a6f2e" stroke-width="0.7"/><rect x="103" y="220" width="2" height="10" fill="#3b271a"/><rect x="109" y="220" width="2" height="10" fill="#3b271a"/><rect x="113" y="212" width="14" height="6" fill="#8c2f28"/><text x="120" y="216.6" text-anchor="middle" font-family="Jost,sans-serif" font-size="4.2" font-weight="700" fill="#fff4c9">OPEN</text><rect x="75" y="196" width="7" height="44" fill="#e8dcbc"/><line x1="77.3" y1="199" x2="77.3" y2="237" stroke="#b9a97f" stroke-width="0.8"/><line x1="79.8" y1="199" x2="79.8" y2="237" stroke="#b9a97f" stroke-width="0.8"/><rect x="73" y="196" width="11" height="3.5" fill="#f4ecd4"/><rect x="73" y="236.5" width="11" height="3.5" fill="#f4ecd4"/><rect x="132" y="196" width="7" height="44" fill="#e8dcbc"/><line x1="134.3" y1="199" x2="134.3" y2="237" stroke="#b9a97f" stroke-width="0.8"/><line x1="136.8" y1="199" x2="136.8" y2="237" stroke="#b9a97f" stroke-width="0.8"/><rect x="130" y="196" width="11" height="3.5" fill="#f4ecd4"/><rect x="130" y="236.5" width="11" height="3.5" fill="#f4ecd4"/><circle cx="79" cy="204" r="9" fill="url(#cafeHalo)" class="cafe-glow"/><rect x="77" y="201" width="4" height="6" fill="#ffe9a6" stroke="#2a2a20" stroke-width="1"/><path d="M75.5 201L79 198L82.5 201Z" fill="#2a2a20"/><circle cx="136" cy="204" r="9" fill="url(#cafeHalo)" class="cafe-glow"/><rect x="134" y="201" width="4" height="6" fill="#ffe9a6" stroke="#2a2a20" stroke-width="1"/><path d="M132.5 201L136 198L139.5 201Z" fill="#2a2a20"/><rect x="78" y="240" width="58" height="3" fill="#efe5c8"/><rect x="72" y="243" width="70" height="3" fill="#bfb291"/><path d="M14 194Q45 206 76 194M138 194Q169 206 200 194" fill="none" stroke="#6a5a40" stroke-width=".7"/><circle cx="22" cy="198.197" r="1.7" fill="#ffe58a" class="fairy" style="animation-delay:0.00s"/><circle cx="33" cy="200.601" r="1.7" fill="#ffe58a" class="fairy" style="animation-delay:0.23s"/><circle cx="45" cy="201.5" r="1.7" fill="#ffe58a" class="fairy" style="animation-delay:0.46s"/><circle cx="57" cy="200.601" r="1.7" fill="#ffe58a" class="fairy" style="animation-delay:0.69s"/><circle cx="68" cy="198.197" r="1.7" fill="#ffe58a" class="fairy" style="animation-delay:0.92s"/><circle cx="146" cy="198.197" r="1.7" fill="#ffe58a" class="fairy" style="animation-delay:1.15s"/><circle cx="157" cy="200.601" r="1.7" fill="#ffe58a" class="fairy" style="animation-delay:1.38s"/><circle cx="169" cy="201.5" r="1.7" fill="#ffe58a" class="fairy" style="animation-delay:1.61s"/><circle cx="181" cy="200.601" r="1.7" fill="#ffe58a" class="fairy" style="animation-delay:1.84s"/><circle cx="192" cy="198.197" r="1.7" fill="#ffe58a" class="fairy" style="animation-delay:2.07s"/><circle cx="5.7" cy="235.35" r="2.75" fill="#1f4a2c"/><circle cx="12.3" cy="235.35" r="2.75" fill="#1d4429"/><circle cx="9" cy="233.7" r="3.575" fill="#2a5c36"/><circle cx="5.7" cy="234.8" r="0.715" fill="#e27a6a"/><circle cx="9" cy="232.05" r="0.715" fill="#e27a6a"/><circle cx="12.3" cy="234.25" r="0.715" fill="#e27a6a"/><circle cx="10.1" cy="235.35" r="0.715" fill="#e27a6a"/><circle cx="7.9" cy="233.7" r="0.715" fill="#e27a6a"/><path d="M4 236H14L12.5 244H5.5Z" fill="#a5583a"/><rect x="3" y="234.5" width="12" height="2.2" fill="#c06c48"/><circle cx="200.7" cy="235.35" r="2.75" fill="#1f4a2c"/><circle cx="207.3" cy="235.35" r="2.75" fill="#1d4429"/><circle cx="204" cy="233.7" r="3.575" fill="#2a5c36"/><circle cx="200.7" cy="234.8" r="0.715" fill="#e27a6a"/><circle cx="204" cy="232.05" r="0.715" fill="#e27a6a"/><circle cx="207.3" cy="234.25" r="0.715" fill="#e27a6a"/><circle cx="205.1" cy="235.35" r="0.715" fill="#e27a6a"/><circle cx="202.9" cy="233.7" r="0.715" fill="#e27a6a"/><path d="M199 236H209L207.5 244H200.5Z" fill="#a5583a"/><rect x="198" y="234.5" width="12" height="2.2" fill="#c06c48"/><circle cx="64.7" cy="235.35" r="2.75" fill="#1f4a2c"/><circle cx="71.3" cy="235.35" r="2.75" fill="#1d4429"/><circle cx="68" cy="233.7" r="3.575" fill="#2a5c36"/><circle cx="64.7" cy="234.8" r="0.715" fill="#f0c96a"/><circle cx="68" cy="232.05" r="0.715" fill="#f0c96a"/><circle cx="71.3" cy="234.25" r="0.715" fill="#f0c96a"/><circle cx="69.1" cy="235.35" r="0.715" fill="#f0c96a"/><circle cx="66.9" cy="233.7" r="0.715" fill="#f0c96a"/><path d="M63 236H73L71.5 244H64.5Z" fill="#a5583a"/><rect x="62" y="234.5" width="12" height="2.2" fill="#c06c48"/><circle cx="143.7" cy="235.35" r="2.75" fill="#1f4a2c"/><circle cx="150.3" cy="235.35" r="2.75" fill="#1d4429"/><circle cx="147" cy="233.7" r="3.575" fill="#2a5c36"/><circle cx="143.7" cy="234.8" r="0.715" fill="#f0c96a"/><circle cx="147" cy="232.05" r="0.715" fill="#f0c96a"/><circle cx="150.3" cy="234.25" r="0.715" fill="#f0c96a"/><circle cx="148.1" cy="235.35" r="0.715" fill="#f0c96a"/><circle cx="145.9" cy="233.7" r="0.715" fill="#f0c96a"/><path d="M142 236H152L150.5 244H143.5Z" fill="#a5583a"/><rect x="141" y="234.5" width="12" height="2.2" fill="#c06c48"/><g id="parcels"></g></g>
                <g id="street"><rect x="196" y="247" width="112" height="13" rx="3" fill="#c9a84c" opacity=".13" stroke="#e6c872" stroke-width="1" stroke-dasharray="5 3"/><rect x="311" y="226" width="2" height="34" fill="#8d8a7c"/><rect x="303" y="214" width="18" height="16" fill="#1f4a8a" rx="2" stroke="#e8e4d8" stroke-width="1"/><text x="312" y="226.5" text-anchor="middle" font-family="Jost,sans-serif" font-size="11" font-weight="700" fill="#fff">P</text><ellipse cx="466" cy="259" rx="20" ry="2.4" fill="#000" opacity=".3"/><path d="M451 258V248H458V258M451 248V238" fill="none" stroke="#c9a84c" stroke-width="1.4" stroke-linecap="round"/><path d="M481 258V248H474V258M481 248V238" fill="none" stroke="#c9a84c" stroke-width="1.4" stroke-linecap="round"/><line x1="466" y1="257" x2="466" y2="213" stroke="#8d8a7c" stroke-width="1.6"/><rect x="457" y="243" width="18" height="2.2" fill="#e5dcc2"/><rect x="463" y="238" width="4" height="5" fill="#f0ead8"/><path d="M444 223Q466 201 488 223Z" fill="#8c3f32"/><path d="M458 223Q466 199 474 223Z" fill="#f0e6cc"/><path d="M444.0 223a4.4 3.4 0 0 0 8.8 0Z" fill="#8c3f32"/><path d="M452.8 223a4.4 3.4 0 0 0 8.8 0Z" fill="#8c3f32"/><path d="M461.6 223a4.4 3.4 0 0 0 8.8 0Z" fill="#f0e6cc"/><path d="M470.4 223a4.4 3.4 0 0 0 8.8 0Z" fill="#8c3f32"/><path d="M479.2 223a4.4 3.4 0 0 0 8.8 0Z" fill="#8c3f32"/><ellipse cx="520" cy="259" rx="20" ry="2.4" fill="#000" opacity=".3"/><path d="M505 258V248H512V258M505 248V238" fill="none" stroke="#c9a84c" stroke-width="1.4" stroke-linecap="round"/><path d="M535 258V248H528V258M535 248V238" fill="none" stroke="#c9a84c" stroke-width="1.4" stroke-linecap="round"/><line x1="520" y1="257" x2="520" y2="213" stroke="#8d8a7c" stroke-width="1.6"/><rect x="511" y="243" width="18" height="2.2" fill="#e5dcc2"/><rect x="517" y="238" width="4" height="5" fill="#f0ead8"/><path d="M498 223Q520 201 542 223Z" fill="#2f5a50"/><path d="M512 223Q520 199 528 223Z" fill="#f0e6cc"/><path d="M498.0 223a4.4 3.4 0 0 0 8.8 0Z" fill="#2f5a50"/><path d="M506.8 223a4.4 3.4 0 0 0 8.8 0Z" fill="#2f5a50"/><path d="M515.6 223a4.4 3.4 0 0 0 8.8 0Z" fill="#f0e6cc"/><path d="M524.4 223a4.4 3.4 0 0 0 8.8 0Z" fill="#2f5a50"/><path d="M533.2 223a4.4 3.4 0 0 0 8.8 0Z" fill="#2f5a50"/><ellipse cx="372" cy="263" rx="25" ry="2.4" fill="#000" opacity=".3"/><rect x="355" y="254" width="3" height="8" fill="#2a2a22"/><rect x="386" y="254" width="3" height="8" fill="#2a2a22"/><rect x="352" y="243" width="40" height="3" fill="#a9764a"/><rect x="352" y="247.5" width="40" height="3" fill="#96663e"/><rect x="351" y="253" width="42" height="4" fill="#b8844f"/><path d="M353 262V242M391 262V242" fill="none" stroke="#c9a84c" stroke-width="1.6" stroke-linecap="round"/><ellipse cx="424" cy="259" rx="34" ry="5" fill="url(#cafeHalo)" opacity=".55"/><circle cx="424" cy="189" r="24" fill="url(#cafeHalo)" class="cafe-glow"/><rect x="420" y="253" width="8" height="6" fill="#23241c"/><rect x="422.4" y="193" width="3.2" height="60" fill="#34352b"/><path d="M418 183H430L428 194H420Z" fill="#ffe9a6" stroke="#23241c" stroke-width="1.4"/><path d="M416 183L424 176L432 183Z" fill="#23241c"/><circle cx="424" cy="175" r="1.6" fill="#c9a84c"/><ellipse cx="580" cy="263" rx="25" ry="2.4" fill="#000" opacity=".3"/><rect x="563" y="254" width="3" height="8" fill="#2a2a22"/><rect x="594" y="254" width="3" height="8" fill="#2a2a22"/><rect x="560" y="243" width="40" height="3" fill="#a9764a"/><rect x="560" y="247.5" width="40" height="3" fill="#96663e"/><rect x="559" y="253" width="42" height="4" fill="#b8844f"/><path d="M561 262V242M599 262V242" fill="none" stroke="#c9a84c" stroke-width="1.6" stroke-linecap="round"/><ellipse cx="624" cy="259" rx="34" ry="5" fill="url(#cafeHalo)" opacity=".55"/><circle cx="624" cy="189" r="24" fill="url(#cafeHalo)" class="cafe-glow"/><rect x="620" y="253" width="8" height="6" fill="#23241c"/><rect x="622.4" y="193" width="3.2" height="60" fill="#34352b"/><path d="M618 183H630L628 194H620Z" fill="#ffe9a6" stroke="#23241c" stroke-width="1.4"/><path d="M616 183L624 176L632 183Z" fill="#23241c"/><circle cx="624" cy="175" r="1.6" fill="#c9a84c"/><circle cx="686.7" cy="250.35" r="2.75" fill="#1f4a2c"/><circle cx="693.3" cy="250.35" r="2.75" fill="#1d4429"/><circle cx="690" cy="248.7" r="3.575" fill="#2a5c36"/><circle cx="686.7" cy="249.8" r="0.715" fill="#e27a6a"/><circle cx="690" cy="247.05" r="0.715" fill="#e27a6a"/><circle cx="693.3" cy="249.25" r="0.715" fill="#e27a6a"/><circle cx="691.1" cy="250.35" r="0.715" fill="#e27a6a"/><circle cx="688.9" cy="248.7" r="0.715" fill="#e27a6a"/><path d="M685 251H695L693.5 259H686.5Z" fill="#a5583a"/><rect x="684" y="249.5" width="12" height="2.2" fill="#c06c48"/><ellipse cx="732" cy="263" rx="25" ry="2.4" fill="#000" opacity=".3"/><rect x="715" y="254" width="3" height="8" fill="#2a2a22"/><rect x="746" y="254" width="3" height="8" fill="#2a2a22"/><rect x="712" y="243" width="40" height="3" fill="#a9764a"/><rect x="712" y="247.5" width="40" height="3" fill="#96663e"/><rect x="711" y="253" width="42" height="4" fill="#b8844f"/><path d="M713 262V242M751 262V242" fill="none" stroke="#c9a84c" stroke-width="1.6" stroke-linecap="round"/><ellipse cx="836" cy="259" rx="34" ry="5" fill="url(#cafeHalo)" opacity=".55"/><circle cx="836" cy="189" r="24" fill="url(#cafeHalo)" class="cafe-glow"/><rect x="832" y="253" width="8" height="6" fill="#23241c"/><rect x="834.4" y="193" width="3.2" height="60" fill="#34352b"/><path d="M830 183H842L840 194H832Z" fill="#ffe9a6" stroke="#23241c" stroke-width="1.4"/><path d="M828 183L836 176L844 183Z" fill="#23241c"/><circle cx="836" cy="175" r="1.6" fill="#c9a84c"/><circle cx="861.8" cy="258.9" r="3.5" fill="#1f4a2c"/><circle cx="870.2" cy="258.9" r="3.5" fill="#1d4429"/><circle cx="866" cy="256.8" r="4.55" fill="#2a5c36"/><circle cx="861.8" cy="258.2" r="0.91" fill="#f2e08a"/><circle cx="866" cy="254.7" r="0.91" fill="#f2e08a"/><circle cx="870.2" cy="257.5" r="0.91" fill="#f2e08a"/><circle cx="867.4" cy="258.9" r="0.91" fill="#f2e08a"/><circle cx="864.6" cy="256.8" r="0.91" fill="#f2e08a"/></g>
                <!-- bahay ng customer (finish) — inuurong pakaliwa sa phone -->
                <g class="endg"><ellipse cx="944" cy="244" rx="70" ry="8" fill="url(#cafeHalo)" opacity=".5"/><rect x="970" y="110" width="9" height="26" fill="#53302a"/><rect x="898" y="140" width="92" height="100" fill="#33465e"/><path d="M890 142L944 102L998 142Z" fill="#7a3328"/><line x1="927.8" y1="114" x2="960.2" y2="114" stroke="#52211a" stroke-width="1"/><line x1="915.92" y1="122.8" x2="972.08" y2="122.8" stroke="#52211a" stroke-width="1"/><line x1="904.04" y1="131.6" x2="983.96" y2="131.6" stroke="#52211a" stroke-width="1"/><line x1="894.32" y1="138.8" x2="993.68" y2="138.8" stroke="#52211a" stroke-width="1"/><path d="M890 142L944 102L998 142" fill="none" stroke="#52211a" stroke-width="2.4"/><circle cx="944" cy="124" r="6" fill="url(#cafeGlass)" stroke="#e8dcbc"/><ellipse cx="919" cy="163.5" rx="18" ry="18.4" fill="url(#cafeHalo)" opacity=".35"/><path d="M910 175V161.0A9.0 9.0 0 0 1 928 161.0V175Z" fill="url(#cafeGlass)" stroke="#e8dcbc" stroke-width="1.1"/><line x1="919" y1="153" x2="919" y2="175" stroke="#e8dcbc" stroke-width="0.7" stroke-opacity=".7"/><line x1="910" y1="164.65" x2="928" y2="164.65" stroke="#e8dcbc" stroke-width="0.7" stroke-opacity=".55"/><rect x="908.5" y="175" width="21" height="2" fill="#e8dcbc"/><ellipse cx="969" cy="163.5" rx="18" ry="18.4" fill="url(#cafeHalo)" opacity=".35"/><path d="M960 175V161.0A9.0 9.0 0 0 1 978 161.0V175Z" fill="url(#cafeGlass)" stroke="#e8dcbc" stroke-width="1.1"/><line x1="969" y1="153" x2="969" y2="175" stroke="#e8dcbc" stroke-width="0.7" stroke-opacity=".7"/><line x1="960" y1="164.65" x2="978" y2="164.65" stroke="#e8dcbc" stroke-width="0.7" stroke-opacity=".55"/><rect x="958.5" y="175" width="21" height="2" fill="#e8dcbc"/><rect x="894" y="187" width="100" height="4" fill="#e8dcbc"/><line x1="898" y1="174" x2="990" y2="174" stroke="#e8dcbc" stroke-width="1.6"/><line x1="898" y1="187" x2="990" y2="187" stroke="#e8dcbc" stroke-width="1"/><path d="M898.0 174C896.0 178.6 900.0 182.4 898.0 187" fill="none" stroke="#e8dcbc" stroke-width=".8"/><path d="M905.1 174C903.1 178.6 907.1 182.4 905.1 187" fill="none" stroke="#e8dcbc" stroke-width=".8"/><path d="M912.2 174C910.2 178.6 914.2 182.4 912.2 187" fill="none" stroke="#e8dcbc" stroke-width=".8"/><path d="M919.2 174C917.2 178.6 921.2 182.4 919.2 187" fill="none" stroke="#e8dcbc" stroke-width=".8"/><path d="M926.3 174C924.3 178.6 928.3 182.4 926.3 187" fill="none" stroke="#e8dcbc" stroke-width=".8"/><path d="M933.4 174C931.4 178.6 935.4 182.4 933.4 187" fill="none" stroke="#e8dcbc" stroke-width=".8"/><path d="M940.5 174C938.5 178.6 942.5 182.4 940.5 187" fill="none" stroke="#e8dcbc" stroke-width=".8"/><path d="M947.5 174C945.5 178.6 949.5 182.4 947.5 187" fill="none" stroke="#e8dcbc" stroke-width=".8"/><path d="M954.6 174C952.6 178.6 956.6 182.4 954.6 187" fill="none" stroke="#e8dcbc" stroke-width=".8"/><path d="M961.7 174C959.7 178.6 963.7 182.4 961.7 187" fill="none" stroke="#e8dcbc" stroke-width=".8"/><path d="M968.8 174C966.8 178.6 970.8 182.4 968.8 187" fill="none" stroke="#e8dcbc" stroke-width=".8"/><path d="M975.8 174C973.8 178.6 977.8 182.4 975.8 187" fill="none" stroke="#e8dcbc" stroke-width=".8"/><path d="M982.9 174C980.9 178.6 984.9 182.4 982.9 187" fill="none" stroke="#e8dcbc" stroke-width=".8"/><path d="M990.0 174C988.0 178.6 992.0 182.4 990.0 187" fill="none" stroke="#e8dcbc" stroke-width=".8"/><ellipse cx="917" cy="213" rx="22" ry="17.6" fill="url(#cafeHalo)" opacity=".35"/><path d="M906 202H928V224H906Z" fill="url(#cafeGlass)" stroke="#e8dcbc" stroke-width="1.1"/><line x1="917" y1="203" x2="917" y2="224" stroke="#e8dcbc" stroke-width="0.7" stroke-opacity=".7"/><line x1="906" y1="214.1" x2="928" y2="214.1" stroke="#e8dcbc" stroke-width="0.7" stroke-opacity=".55"/><rect x="904.5" y="224" width="25" height="2" fill="#e8dcbc"/><rect x="952" y="198" width="26" height="42" fill="#4a2a1c" stroke="#e8dcbc" stroke-width="1.4"/><circle cx="973" cy="220" r="1.5" fill="#e6c872"/><circle cx="943" cy="208" r="9" fill="url(#cafeHalo)" class="cafe-glow"/><rect x="941" y="205" width="4" height="6" fill="#ffe9a6" stroke="#2a2a20" stroke-width="1"/><path d="M939.5 205L943 202L946.5 205Z" fill="#2a2a20"/><line x1="892" y1="231" x2="946" y2="231" stroke="#e8dcbc" stroke-width="1.2"/><line x1="892" y1="236" x2="946" y2="236" stroke="#e8dcbc" stroke-width="1.2"/><path d="M891 240V229L892 227L893 229V240Z" fill="#e8dcbc"/><path d="M896.5 240V229L897.5 227L898.5 229V240Z" fill="#e8dcbc"/><path d="M902.0 240V229L903.0 227L904.0 229V240Z" fill="#e8dcbc"/><path d="M907.5 240V229L908.5 227L909.5 229V240Z" fill="#e8dcbc"/><path d="M913.0 240V229L914.0 227L915.0 229V240Z" fill="#e8dcbc"/><path d="M918.5 240V229L919.5 227L920.5 229V240Z" fill="#e8dcbc"/><path d="M924.0 240V229L925.0 227L926.0 229V240Z" fill="#e8dcbc"/><path d="M929.5 240V229L930.5 227L931.5 229V240Z" fill="#e8dcbc"/><path d="M935.0 240V229L936.0 227L937.0 229V240Z" fill="#e8dcbc"/><path d="M940.5 240V229L941.5 227L942.5 229V240Z" fill="#e8dcbc"/><circle cx="898" cy="237" r="5" fill="#1f4a2c"/><circle cx="910" cy="237" r="5" fill="#1d4429"/><circle cx="904" cy="234" r="6.5" fill="#2a5c36"/><circle cx="898" cy="236" r="1.3" fill="#e8b4c0"/><circle cx="904" cy="231" r="1.3" fill="#e8b4c0"/><circle cx="910" cy="235" r="1.3" fill="#e8b4c0"/><circle cx="906" cy="237" r="1.3" fill="#e8b4c0"/><circle cx="902" cy="234" r="1.3" fill="#e8b4c0"/><circle cx="982.6" cy="237.3" r="4.5" fill="#1f4a2c"/><circle cx="993.4" cy="237.3" r="4.5" fill="#1d4429"/><circle cx="988" cy="234.6" r="5.85" fill="#2a5c36"/><circle cx="982.6" cy="236.4" r="1.17" fill="#f2e08a"/><circle cx="988" cy="231.9" r="1.17" fill="#f2e08a"/><circle cx="993.4" cy="235.5" r="1.17" fill="#f2e08a"/><circle cx="989.8" cy="237.3" r="1.17" fill="#f2e08a"/><circle cx="986.2" cy="234.6" r="1.17" fill="#f2e08a"/><circle cx="943.7" cy="233.35" r="2.75" fill="#1f4a2c"/><circle cx="950.3" cy="233.35" r="2.75" fill="#1d4429"/><circle cx="947" cy="231.7" r="3.575" fill="#2a5c36"/><circle cx="943.7" cy="232.8" r="0.715" fill="#e27a6a"/><circle cx="947" cy="230.05" r="0.715" fill="#e27a6a"/><circle cx="950.3" cy="232.25" r="0.715" fill="#e27a6a"/><circle cx="948.1" cy="233.35" r="0.715" fill="#e27a6a"/><circle cx="945.9" cy="231.7" r="0.715" fill="#e27a6a"/><path d="M942 234H952L950.5 242H943.5Z" fill="#a5583a"/><rect x="941" y="232.5" width="12" height="2.2" fill="#c06c48"/><path d="M991.48 244Q990.88 160.0 986.614 104L989.386 104Q995.92 160.0 996.52 244Z" fill="#6e5238"/><line x1="991.5" y1="234.5" x2="996.4" y2="233.1" stroke="#4a3524" stroke-width="1.2"/><line x1="991.4" y1="225.2" x2="996.2" y2="223.8" stroke="#4a3524" stroke-width="1.2"/><line x1="991.3" y1="216" x2="996" y2="214.6" stroke="#4a3524" stroke-width="1.2"/><line x1="991.2" y1="207.1" x2="995.7" y2="205.7" stroke="#4a3524" stroke-width="1.2"/><line x1="991.1" y1="198.3" x2="995.5" y2="196.9" stroke="#4a3524" stroke-width="1.2"/><line x1="990.9" y1="189.7" x2="995.2" y2="188.3" stroke="#4a3524" stroke-width="1.2"/><line x1="990.7" y1="181.3" x2="994.8" y2="179.9" stroke="#4a3524" stroke-width="1.2"/><line x1="990.4" y1="173.1" x2="994.4" y2="171.7" stroke="#4a3524" stroke-width="1.2"/><line x1="990.2" y1="165" x2="994.1" y2="163.6" stroke="#4a3524" stroke-width="1.2"/><line x1="989.9" y1="157.1" x2="993.6" y2="155.7" stroke="#4a3524" stroke-width="1.2"/><line x1="989.5" y1="149.5" x2="993.2" y2="148.1" stroke="#4a3524" stroke-width="1.2"/><line x1="989.2" y1="142" x2="992.7" y2="140.6" stroke="#4a3524" stroke-width="1.2"/><line x1="988.8" y1="134.7" x2="992.1" y2="133.3" stroke="#4a3524" stroke-width="1.2"/><line x1="988.4" y1="127.5" x2="991.6" y2="126.1" stroke="#4a3524" stroke-width="1.2"/><line x1="987.9" y1="120.6" x2="991" y2="119.2" stroke="#4a3524" stroke-width="1.2"/><line x1="987.4" y1="113.8" x2="990.4" y2="112.4" stroke="#4a3524" stroke-width="1.2"/><g transform="translate(988 104) scale(0.7)"><g class="sway" style="animation-delay:-1.5s"><use href="#crownC"/></g></g><circle cx="991.69" cy="243.845" r="1.925" fill="#1f4a2c"/><circle cx="996.31" cy="243.845" r="1.925" fill="#1d4429"/><circle cx="994" cy="242.69" r="2.5025" fill="#2a5c36"/></g>
                <!-- kalsada -->
                <g id="roadway"><rect x="0" y="262" width="1000" height="6" fill="#9a9484"/><line x1="20" y1="262" x2="20" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="60" y1="262" x2="60" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="100" y1="262" x2="100" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="140" y1="262" x2="140" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="180" y1="262" x2="180" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="220" y1="262" x2="220" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="260" y1="262" x2="260" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="300" y1="262" x2="300" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="340" y1="262" x2="340" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="380" y1="262" x2="380" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="420" y1="262" x2="420" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="460" y1="262" x2="460" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="500" y1="262" x2="500" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="540" y1="262" x2="540" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="580" y1="262" x2="580" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="620" y1="262" x2="620" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="660" y1="262" x2="660" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="700" y1="262" x2="700" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="740" y1="262" x2="740" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="780" y1="262" x2="780" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="820" y1="262" x2="820" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="860" y1="262" x2="860" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="900" y1="262" x2="900" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="940" y1="262" x2="940" y2="268" stroke="#6c675b" stroke-width="1"/><line x1="980" y1="262" x2="980" y2="268" stroke="#6c675b" stroke-width="1"/><rect x="0" y="268" width="1000" height="62" fill="url(#road)"/><rect x="0" y="268" width="1000" height="62" fill="url(#grain)"/><rect x="0" y="268" width="1000" height="2.5" fill="#000" opacity=".4"/><line x1="0" y1="273" x2="1000" y2="273" stroke="#d9d2bd" stroke-width="1.4" stroke-opacity=".4"/><line x1="0" y1="326" x2="1000" y2="326" stroke="#d9d2bd" stroke-width="1.4" stroke-opacity=".4"/><line class="road-dash" x1="0" y1="299" x2="1000" y2="299" stroke="#e6c872" stroke-opacity=".75" stroke-width="3"/><ellipse cx="424" cy="280" rx="52" ry="9" fill="url(#cafeHalo)" opacity=".22"/><ellipse cx="624" cy="280" rx="52" ry="9" fill="url(#cafeHalo)" opacity=".22"/><ellipse cx="836" cy="280" rx="52" ry="9" fill="url(#cafeHalo)" opacity=".22"/></g>
                <g id="pins"></g>
                <g id="riders"></g>
            </svg>
            <div class="rider-list" id="riderList"></div>
        </div>

        <!-- ═════════ LIVE STAT CARDS ═════════ -->
        <div class="stat-row">
            <div class="stat-card" id="cardPending">
                <div class="stat-icon amber-bg"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#d4820a" stroke-width="1.8"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg></div>
                <div class="stat-label">Waiting for Approval</div>
                <div class="stat-value" id="nPending">0</div>
                <div class="stat-sub">New delivery requests</div>
            </div>
            <div class="stat-card">
                <div class="stat-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#c9a84c" stroke-width="1.8"><path d="M18 8h1a4 4 0 0 1 0 8h-1"/><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/><line x1="6" y1="1" x2="6" y2="4"/><line x1="10" y1="1" x2="10" y2="4"/><line x1="14" y1="1" x2="14" y2="4"/></svg></div>
                <div class="stat-label">Preparing</div>
                <div class="stat-value gold" id="nPrep">0</div>
                <div class="stat-sub">Approved, in the kitchen</div>
            </div>
            <div class="stat-card">
                <div class="stat-icon blue-bg"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#5b8fd4" stroke-width="1.8"><path d="M20 6 9 17l-5-5"/></svg></div>
                <div class="stat-label">Ready</div>
                <div class="stat-value" id="nReady">0</div>
                <div class="stat-sub">Waiting for a rider</div>
            </div>
            <div class="stat-card">
                <div class="stat-icon purple-bg"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#9b7be0" stroke-width="1.8"><rect x="1" y="3" width="15" height="13"/><polygon points="16 8 20 8 23 11 23 16 16 16 16 8"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg></div>
                <div class="stat-label">Out for Delivery</div>
                <div class="stat-value" id="nOut">0</div>
                <div class="stat-sub">On the road</div>
            </div>
        </div>

        <!-- ═════════ SUPPLY CHAIN ═════════ -->
        <div>
            <div class="section-hd">
                <div class="section-title">Supply Chain Flow</div>
                <div class="section-hd-line"></div>
                <div class="section-tag">Counts are live · times are 7-day averages</div>
            </div>
            <div class="pipe" id="pipe"></div>
        </div>

        <div class="stat-row kpi" id="kpis"></div>

        <div class="grid3">
            <div class="panel"><h4>Orders per hour · today</h4><div class="bars" id="hourly"></div><div class="bar-axis"><span>12 AM</span><span>6 AM</span><span>12 PM</span><span>6 PM</span><span>11 PM</span></div></div>
            <div class="panel"><h4>Best sellers · today</h4><div id="top"></div></div>
            <div class="panel"><h4>Stock watch</h4><div id="stock"></div></div>
        </div>

        <!-- ═════════ ORDER QUEUE ═════════ -->
        <div>
            <div class="section-hd">
                <div class="section-title" id="listTitle">Active Deliveries</div>
                <div class="section-hd-line"></div>
                <a class="section-link" id="viewToggle">View history →</a>
            </div>
            <div class="orders-list" id="list"></div>
            <div class="empty-state" id="empty" style="display:none">
                <div class="empty-icon"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="1" y="3" width="15" height="13"/><polygon points="16 8 20 8 23 11 23 16 16 16 16 8"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg></div>
                <h3 id="emptyH">No delivery orders yet</h3>
                <p id="emptyP">New delivery orders will appear here as customers place them.</p>
            </div>
        </div>

    </div>
</div>
<div id="toast"></div>

<script>

    /* ───────── sidebar dropdowns ───────── */
    document.querySelectorAll('.nav-toggle').forEach(btn => {

        btn.addEventListener('click', () => {

            const group = btn.closest('.nav-group');
            const isOpen = group.classList.toggle('open');

            btn.setAttribute('aria-expanded', isOpen);

        });

    });

    /* ───────── helpers ───────── */
    const $  = s => document.querySelector(s);
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;' }[c]));

    const peso = n => '₱' + Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    const mins = v => v == null ? '—' : v;
    const TRIP_MIN = 25;                       // assumed trip length used only to animate the rider

    let VIEW = <?= $history ? "'done'" : "'active'" ?>;
    let state = <?= json_encode($state, $jsonFlags) ?>;
    let skew = state.now * 1000 - Date.now();  // server clock vs this browser

    const nowSec = () => (Date.now() + skew) / 1000;

    const fmt = sec => {

        sec = Math.max(0, Math.floor(sec));

        const h = Math.floor(sec / 3600), m = Math.floor(sec % 3600 / 60), s = sec % 60;

        return (h ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(s).padStart(2, '0');

    };

    /* ───────── toast + beep ───────── */
    function toast(html, cls = '') {

        const t = document.createElement('div');

        t.className = 'toast ' + cls;
        t.innerHTML = html;

        $('#toast').appendChild(t);

        setTimeout(() => t.remove(), 5000);

    }

    function beep() {

        try {

            const a = new (window.AudioContext || window.webkitAudioContext)(), o = a.createOscillator(), g = a.createGain();

            o.type = 'sine';
            o.frequency.value = 880;

            g.gain.setValueAtTime(.12, a.currentTime);
            g.gain.exponentialRampToValueAtTime(.001, a.currentTime + .5);

            o.connect(g);
            g.connect(a.destination);
            o.start();
            o.stop(a.currentTime + .5);

        } catch (e) {}

    }

    /* ───────── THE SCOOTER DRAWING (premium: charcoal body, gold trim, SIPPERÉ delivery box) ───────── */
    function scooterSVG() {

        const wheel = x => `<g transform="translate(${x} 44)"><g class="wheel"><circle r="8.5" fill="#0d0d0a" stroke="#3a3a30" stroke-width="2.6"/><circle r="4.6" fill="none" stroke="#c9a84c" stroke-width="1.4"/><line x1="-4.6" y1="0" x2="4.6" y2="0" stroke="#c9a84c" stroke-width="1.2"/><line x1="0" y1="-4.6" x2="0" y2="4.6" stroke="#c9a84c" stroke-width="1.2"/></g><circle r="1.6" fill="#c9a84c"/></g>`;

        return `

        <ellipse cx="38" cy="53.5" rx="36" ry="3" fill="#000" opacity=".35"/>

        <g class="speed">

            <line x1="-34" y1="18" x2="-14" y2="18"/>
            <line x1="-44" y1="30" x2="-18" y2="30"/>
            <line x1="-30" y1="42" x2="-12" y2="42"/>

        </g>

        <g class="bob">

            <rect x="-9" y="4" width="28" height="24" rx="4" fill="#15150f" stroke="#c9a84c" stroke-width="1.2"/>
            <rect x="-9" y="10" width="28" height="2.4" fill="#c9a84c" opacity=".55"/>
            <text x="5" y="23" text-anchor="middle" font-size="5.6" font-weight="700" fill="#e0c377" font-family="Jost,sans-serif" letter-spacing=".6">SIPPERÉ</text>
            <circle cx="-11" cy="27" r="1.7" fill="#e05a5a"/>

            <path d="M12 41 C12 32 20 28 30 28 L47 28 C51 28 53 31 55 35 L58 41 Z" fill="#26261f" stroke="#c9a84c" stroke-opacity=".7" stroke-width="1"/>
            <rect x="15" y="23.5" width="23" height="5.5" rx="2.7" fill="#3a3a30"/>
            <path d="M51 16 Q57 14 59 21 L63 40 L54 40 Z" fill="#26261f" stroke="#c9a84c" stroke-opacity=".7" stroke-width="1"/>
            <rect x="26" y="38" width="30" height="4.5" rx="2.2" fill="#8a6f2e"/>

            <path d="M52 13 L62 11" stroke="#cfcfc0" stroke-width="3" stroke-linecap="round"/>
            <circle cx="63" cy="19" r="3.2" fill="#ffe58a"/>
            <polygon points="65,16 90,8 90,32 65,22" fill="#ffe58a" opacity=".1"/>

            <path d="M30 27 L28 12" stroke="#3c6e36" stroke-width="8.5" stroke-linecap="round"/>
            <path d="M30 15 L53 12.5" stroke="#3c6e36" stroke-width="4" stroke-linecap="round"/>
            <path d="M28 27 L40 33 L44 41" stroke="#1f1f1a" stroke-width="5" stroke-linecap="round" stroke-linejoin="round" fill="none"/>
            <rect x="42" y="40" width="7" height="3.4" rx="1.7" fill="#0d0d0a"/>
            <circle cx="29" cy="3.5" r="6.2" fill="#f0c9a0"/>
            <path d="M22.4 4 a6.6 6.6 0 0 1 13.2 0 v1 h-13.2 z" fill="#15150f" stroke="#c9a84c" stroke-width=".9"/>
            <path d="M32 3 h4 v3 a1 1 0 0 1 -1 1 h-3 z" fill="#8fb4e0" opacity=".85"/>

        </g>

        ${wheel(14)}${wheel(62)}`;

    }

    const LANES = [236, 250, 264];            // y positions → wheels land on the road
    let SCENE_W = 1000;                       // scene width in SVG units — 480 on phones so the scooter stays big
    const mqPhone = window.matchMedia('(max-width:700px)');

    function sizeScene() {

        SCENE_W = mqPhone.matches ? 480 : 1000;
        $('#scene').setAttribute('viewBox', '0 0 ' + SCENE_W + ' 330');

        document.querySelectorAll('#scene .endg').forEach(g => g.setAttribute('transform', 'translate(' + (SCENE_W - 1000) + ' 0)'));

        renderRoad();

    }

    /* ───────── ROAD SCENE ─────────
       nasa gilid ang rider  → walang order na out for delivery
       nasa kalsada          → out for delivery
       nasa tapat ng bahay   → lampas na sa tantiyang biyahe, o minarkahang delivered   */
    const riderNodes = new Map();
    const PARK = { x: 206, y: 204 };
    const HOUSES = [                              // x ng pinto, x at taas ng pin
        { door: 290, pin: 269, top: 100 }, { door: 351, pin: 383, top: 100 }, { door: 488, pin: 488, top: 88 },
        { door: 594, pin: 594, top: 106 }, { door: 682, pin: 714, top: 80 },  { door: 857, pin: 813, top: 100 },
        { door: 965, pin: 944, top: 96 }
    ];
    const PHONE_HOUSES = [HOUSES[0], { door: 445, pin: 424, top: 96 }];
    let roadReady = false;                        // unang guhit: ilagay agad sa puwesto

    const houseOf = id => { const list = SCENE_W < 1000 ? PHONE_HOUSES : HOUSES; return list[id % list.length]; };

    function place(g, x, y, instant) {

        if (instant) {

            g.style.transition = 'none';
            g.style.transform = `translate(${x}px, ${y}px)`;
            g.getBoundingClientRect();
            g.style.transition = '';

        } else g.style.transform = `translate(${x}px, ${y}px)`;

    }

    function setTag(g, t1, t2) {

        const [a, b] = g.querySelectorAll('.tagtxt, .tagsub');

        a.textContent = t1;
        b.textContent = t2;

        g.querySelector('.tag rect').setAttribute('width', Math.max(t1.length * 6.2, t2.length * 5.2) + 30);

    }

    function makeRider(key) {

        const g = document.createElementNS('http://www.w3.org/2000/svg', 'g');

        g.setAttribute('class', 'rider');
        g.innerHTML = `
            <g class="tag">
                <rect rx="9" height="30" y="-44" fill="#0b0b09" fill-opacity=".78" stroke="#ffffff" stroke-opacity=".16"/>
                <circle cx="11" cy="-29" r="3" fill="#6aaa52"/>
                <text class="tagtxt" x="20" y="-31"></text>
                <text class="tagsub" x="20" y="-18"></text>
            </g><g class="scoot">` + scooterSVG() + '</g>';

        $('#riders').appendChild(g);
        riderNodes.set(key, g);
        place(g, PARK.x, PARK.y, true);

        return g;

    }

    const face = (g, left) => g.querySelector('.scoot').setAttribute('transform', left ? 'translate(54 0) scale(-1 1)' : '');

    /* delivered: tumigil sa bahay, tapos bumalik sa parking */
    function finishDelivery(key, g) {

        const h = houseOf(+g.dataset.order);

        g.dataset.leaving = '1';
        g.classList.add('parked');
        place(g, h.door - 36, PARK.y);
        setTag(g, g.dataset.code + ' · Delivered ✓', 'handed over at the house');

        setTimeout(() => {

            if (!g.isConnected) return;

            g.classList.remove('parked');
            face(g, true);
            setTag(g, 'Heading back', 'to SIPPERÉ Café');
            place(g, PARK.x, LANES[1]);

            setTimeout(() => {

                g.classList.add('quick');
                face(g, false);
                place(g, PARK.x, PARK.y);

                setTimeout(() => { g.remove(); riderNodes.delete(key); renderRoad(); }, 1700);

            }, 5100);

        }, 7000);

    }

    function renderRoad() {

        const road = state.road || [], seen = new Set();
        let pins = '';

        $('#hudRiders').textContent = road.length;

        road.forEach((r, i) => {

            const key = 'o' + r.id;
            let g = riderNodes.get(key), fresh = false;

            seen.add(key);

            if (!g && riderNodes.has('idle')) {          // ang naka-park mismo ang aalis

                g = riderNodes.get('idle');
                riderNodes.delete('idle');
                riderNodes.set(key, g);

            } else if (!g) { g = makeRider(key); fresh = true; }

            g.dataset.order = r.id;
            g.querySelector('.tag').setAttribute('transform', `translate(0 ${-34 * (i % 3)})`);   // para hindi magpatong ang mga tag
            g.dataset.code = r.code;
            g.classList.remove('parked');

            const elapsed = Math.max(0, nowSec() - r.disp_ts), prog = Math.min(1, elapsed / (TRIP_MIN * 60));
            const h = houseOf(r.id), endX = h.door - 36, arrived = prog >= 1;
            const x = arrived ? endX : PARK.x + Math.max(.04, prog) * (endX - PARK.x);
            const y = arrived ? PARK.y : LANES[i % LANES.length];

            if (!roadReady) place(g, x, y, true);
            else if (fresh) setTimeout(() => place(g, x, y), 60);
            else place(g, x, y);

            face(g, !arrived && endX < PARK.x);
            if (arrived) g.classList.add('parked');

            const left = Math.max(0, Math.ceil(TRIP_MIN - elapsed / 60));

            setTag(g, (r.rider ? r.rider.split(' ')[0] + ' · ' : '') + r.code,
                arrived ? 'outside the house' : 'on the way · ' + left + ' min');

            pins += `<g transform="translate(${h.pin} ${h.top})"><g class="pin"><path d="M0 0c0 0-13-13-13-22a13 13 0 0 1 26 0c0 9-13 22-13 22z" fill="#e05a5a"/><circle cy="-22" r="4.5" fill="#fff"/></g></g>`;

        });

        $('#pins').innerHTML = pins;

        // wala na sa kalsada = delivered na
        for (const [key, g] of riderNodes)

            if (key !== 'idle' && !seen.has(key) && !g.dataset.leaving)

                finishDelivery(key, g);

        // nakaabang sa gilid kapag walang bumibiyahe
        const returning = [...riderNodes.values()].some(g => g.dataset.leaving);

        if (!road.length && !returning) {

            const g = riderNodes.get('idle') || makeRider('idle');
            g.querySelector('.tag').removeAttribute('transform');
            const c = state.counts;

            g.classList.add('parked');
            face(g, false);
            place(g, PARK.x, PARK.y);
            setTag(g, 'Rider on standby',
                c.ready ? c.ready + ' order(s) ready for pickup'
                : c.preparing ? c.preparing + ' order(s) in the kitchen'
                : c.pending ? c.pending + ' order(s) need approval'
                : 'waiting for the next order');

        } else if (riderNodes.has('idle')) {

            riderNodes.get('idle').remove();
            riderNodes.delete('idle');

        }

        roadReady = true;

        // parcels waiting beside the café
        const n = state.counts.ready;

        $('#hudParcels').textContent = n;

        let p = '';

        for (let i = 0; i < Math.min(n, 5); i++) {

            const px = 16 + i * 12;

            p += `<g><rect x="${px}" y="249" width="11" height="11" rx="1.5" fill="#2a2a23" stroke="#c9a84c" stroke-width=".8"/><rect x="${px + 4.5}" y="249" width="2" height="11" fill="#c9a84c" opacity=".8"/></g>`;

        }

        $('#parcels').innerHTML = p;

        // rider cards (name, order, address, live progress, minutes left)
        $('#riderList').innerHTML = road.length ? road.map(r => {

            const el = Math.max(0, nowSec() - r.disp_ts);
            const pct = Math.round(Math.min(97, Math.max(3, el / (TRIP_MIN * 60) * 100)));
            const left = Math.max(0, Math.ceil(TRIP_MIN - el / 60));
            const name = r.rider || 'Rider';

            return `

                <div class="rcard">

                    <div class="rav">${esc(name.trim().charAt(0).toUpperCase())}</div>

                    <div class="rinfo">

                        <div class="rtop"><b>${esc(name)}</b><span class="rcode">${esc(r.code)}</span></div>
                        <div class="raddr">${esc(r.addr || 'Delivery address')}</div>
                        <div class="rprog"><i style="width:${pct}%"></i></div>

                    </div>

                    <div class="reta"><b>${left > 0 ? left : '0'}</b><small>${left > 0 ? 'min left' : 'arriving'}</small></div>

                </div>`;

        }).join('') : `

            <div class="rcard idle">

                <div class="rav">–</div>

                <div class="rinfo">

                    <div class="rtop"><b>No rider on the road</b></div>
                    <div class="raddr" style="margin:3px 0 0">Waiting for the next order to be dispatched</div>

                </div>

            </div>`;

    }

    /* ───────── ORASAN: umaga o gabi ayon sa piniling lugar ───────── */
    const ZONES = [
        ['', 'My time'], ['Asia/Manila', 'Manila'], ['Asia/Tokyo', 'Tokyo'], ['Australia/Sydney', 'Sydney'],
        ['Pacific/Auckland', 'Auckland'], ['Asia/Dubai', 'Dubai'], ['Asia/Kolkata', 'New Delhi'], ['Europe/Athens', 'Athens'],
        ['Europe/Paris', 'Paris'], ['Europe/London', 'London'], ['America/Sao_Paulo', 'São Paulo'],
        ['America/New_York', 'New York'], ['America/Los_Angeles', 'Los Angeles'], ['Pacific/Honolulu', 'Honolulu']
    ];
    let zone = '';

    try { zone = localStorage.getItem('dlvZone') || ''; } catch (e) {}

    if (!ZONES.some(z => z[0] === zone)) zone = '';

    const inZone = (tz, opts) => new Intl.DateTimeFormat('en-US', tz ? { ...opts, timeZone: tz } : opts).format(new Date());

    function clock() {

        const [h, m] = inZone(zone, { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).split(':').map(Number);
        const t = h + m / 60;
        const phase = t >= 5 && t < 7 ? 'dawn' : t >= 7 && t < 17 ? 'day' : t >= 17 && t < 18.75 ? 'dusk' : 'night';
        const label = { dawn: 'Early morning', day: t < 12 ? 'Morning' : 'Afternoon', dusk: 'Sunset', night: 'Night' }[phase];
        const box = $('.scene-wrap');

        $('#clkTime').textContent = inZone(zone, { hour: '2-digit', minute: '2-digit', second: '2-digit' });
        $('#clkDate').textContent = inZone(zone, { weekday: 'short', month: 'short', day: 'numeric' }) + ' · ' + label;

        if (!box.classList.contains('phase-' + phase)) {

            box.classList.remove('phase-dawn', 'phase-day', 'phase-dusk', 'phase-night');
            box.classList.add('phase-' + phase);

        }

        // ang araw ay umaakyat at bumababa mula 5 AM hanggang 6:45 PM
        const p = Math.min(1, Math.max(0, (t - 5) / 13.75));

        $('#sun').setAttribute('transform', `translate(${SCENE_W * (.42 + p * .48)} ${128 - Math.sin(p * Math.PI) * 88})`);

    }

    const tzBtn = $('#tzBtn'), tzMenu = $('#tzMenu');

    function openZones(open) {

        if (open)

            tzMenu.innerHTML = ZONES.map(([tz, name]) => `<button type="button" role="option" data-tz="${tz}" aria-selected="${tz === zone}">${name}<span>${inZone(tz, { hour: 'numeric', minute: '2-digit' })}</span></button>`).join('');

        tzMenu.hidden = !open;
        tzBtn.setAttribute('aria-expanded', open);

    }

    function pickZone(tz) {

        zone = tz;

        try { localStorage.setItem('dlvZone', tz); } catch (e) {}

        $('#tzName').textContent = ZONES.find(z => z[0] === tz)[1];
        clock();

    }

    tzBtn.addEventListener('click', () => openZones(tzMenu.hidden));

    tzMenu.addEventListener('click', e => {

        const b = e.target.closest('[data-tz]');

        if (b) { pickZone(b.dataset.tz); openZones(false); tzBtn.focus(); }

    });

    document.addEventListener('click', e => { if (!e.target.closest('.clk-pick')) openZones(false); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') openZones(false); });

    pickZone(zone);
    setInterval(clock, 1000);

    /* ───────── SUPPLY CHAIN PIPELINE ───────── */
    const IC = {

        pending:  '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
        preparing:'<path d="M18 8h1a4 4 0 0 1 0 8h-1"/><path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/><line x1="6" y1="1" x2="6" y2="4"/><line x1="10" y1="1" x2="10" y2="4"/><line x1="14" y1="1" x2="14" y2="4"/>',
        ready:    '<path d="M20.5 7.3 12 2.4 3.5 7.3v9.4l8.5 4.9 8.5-4.9z"/><polyline points="3.5 7.5 12 12.5 20.5 7.5"/><line x1="12" y1="22" x2="12" y2="12.5"/>',
        out:      '<rect x="1" y="3" width="15" height="13"/><polygon points="16 8 20 8 23 11 23 16 16 16 16 8"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/>',
        done:     '<path d="M4 22V4"/><path d="M4 4h13l-2 4 2 4H4"/>'

    };

    function renderPipe() {

        const c = state.counts, s = state.stages, t = state.today;

        const nodes = [

            {k:'pending',  label:'Order received',  n:c.pending,   avg:s.approve, sub:'avg wait for approval'},
            {k:'preparing',label:'Kitchen',         n:c.preparing, avg:s.prep,    sub:'avg prep time'},
            {k:'ready',    label:'Ready for pickup',n:c.ready,     avg:s.wait,    sub:'avg wait for a rider'},
            {k:'out',      label:'On the road',     n:c.out,       avg:s.transit, sub:'avg delivery time'},
            {k:'done',     label:'Delivered today', n:t.done,      avg:s.total,   sub:'avg order → door'}

        ];

        let worst = -1, wv = 0;

        nodes.slice(0, 4).forEach((n, i) => {

            if (n.avg != null && n.avg > wv) {

                wv = n.avg;
                worst = i;

            }

        });

        let html = '';

        nodes.forEach((n, i) => {

            const on = i < 4 ? n.n > 0 : t.done > 0;

            html += `<div class="pnode c-${n.k} ${on ? 'on' : ''} ${i === worst && s.n >= 3 ? 'bn' : ''}">
                <div class="pbottle">Slowest stage</div>
                <div class="pbubble"><svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">${IC[n.k]}</svg><span class="pcount">${n.n}</span></div>
                <div class="plabel">${n.label}</div>
                <div class="pavg">${mins(n.avg)}<small>${n.avg == null ? '' : 'min'}</small></div>
                <div class="psub">${n.sub}</div></div>`;

            if (i < nodes.length - 1) html += `<div class="plink ${nodes[i].n > 0 && i < 4 ? 'flow' : ''}"></div>`;

        });

        html += `<div class="pipe-foot"><span>${s.n ? 'Based on ' + s.n + ' completed deliveries in the last 7 days' : 'Not enough completed deliveries yet to show average times'}</span><span>Updated <span id="stamp">just now</span></span></div>`;

        $('#pipe').innerHTML = html;

    }

    /* ───────── KPI / CHARTS ───────── */
    function kpi(label, val, sub) {

        return `

            <div class="stat-card">

            <div class="stat-label">${label}</div>
            <div class="stat-value">${val}</div>
            <div class="stat-sub">${sub}</div>

            </div>`;

    }

    function renderKpis() {

        const t = state.today, s = state.stages;
        const cancelRate = t.total ? Math.round(t.cancelled / t.total * 100) : 0;

        $('#kpis').innerHTML =
            kpi('Orders today', t.total, t.done + ' delivered') +
            kpi('Revenue today', '<span style="color:var(--gold)">' + peso(t.revenue).replace(/\.00$/, '') + '</span>', 'from delivered orders') +
            kpi('Order → door', s.total == null ? '—' : Math.round(s.total) + '<small>min</small>', '7-day average') +
            kpi('Kitchen on time', s.ontime == null ? '—' : Math.round(s.ontime) + '<small>%</small>', 'ready before promised time') +
            kpi('Cancelled today', t.cancelled, cancelRate + '% of today’s orders');

    }

    function renderCharts() {

        const h = state.hourly,
              max = Math.max(1, ...h),
              hr = new Date(Date.now() + skew).getHours();

        $('#hourly').innerHTML = h.map((v, i) => `<div class="bar ${v ? '' : 'zero'} ${i === hr ? 'now' : ''}" style="height:${v ? Math.max(6, v / max * 100) : 2}%" title="${i}:00 — ${v} order(s)">${v ? '<span>' + v + '</span>' : ''}</div>`).join('');

        $('#top').innerHTML = state.top.length
            ? state.top.map(r => `<div class="rowline"><span class="nm">${esc(r.name)}</span><span class="val">×${r.q}</span></div>`).join('')
            : '<div class="empty-mini">No delivery sales yet today.</div>';

        $('#stock').innerHTML = state.stock.length
            ? state.stock.map(r => {

                const cls = r.stock <= 3 ? 'crit' : r.stock <= 10 ? 'low' : '';

                return `<div class="rowline"><span class="nm">${esc(r.name)}${r.committed ? ' <span class="tiny">· ' + r.committed + ' in open orders</span>' : ''}</span>
                    <span class="meter"><i class="${cls}" style="width:${Math.min(100, r.stock * 10)}%"></i></span><span class="val">${r.stock}</span></div>`;

            }).join('')
            : '<div class="empty-mini">Stock levels look healthy.</div>';

    }

    function renderStats() {

        const c = state.counts;

        $('#nPending').textContent = c.pending;
        $('#nPrep').textContent = c.preparing;
        $('#nReady').textContent = c.ready;
        $('#nOut').textContent = c.out;
        $('#cardPending').classList.toggle('hot', c.pending > 0);

        document.querySelectorAll('.js-pend').forEach(b => {

            b.textContent = c.pending;
            b.style.display = c.pending > 0 ? '' : 'none';

        });

        document.title = (c.pending ? '(' + c.pending + ') ' : '') + 'Delivery Orders — SIPPERÉ Café';

    }

    /* ───────── ORDER CARDS (patched in place) ───────── */
    const STEPS = ['pending', 'preparing', 'ready', 'out_for_delivery', 'completed'];
    const STEP_LBL = ['Placed', 'Kitchen', 'Ready', 'On the way', 'Delivered'];

    function cardHTML(o) {

        const idx = STEPS.indexOf(o.status), cancelled = o.status === 'cancelled';

        let trk = '';

        if (!cancelled) {

            trk = '<div class="trk">' + STEPS.map((s, i) => {

                const c = i < idx || (i === idx && o.status === 'completed') ? 'done' : i === idx ? 'cur' : '';

                return `<div class="st ${c}"><span class="dot"></span>${STEP_LBL[i]}</div>`;

            }).join('') + '</div>';

        }

        let timer = '';

        if (o.status === 'pending') timer = `<span class="tm" data-k="wait" data-ts="${o.created_ts}"></span>`;

        else if (o.status === 'preparing' && o.eta_ts) timer = `<span class="tm" data-k="eta" data-ts="${o.eta_ts}"></span>`;
        else if (o.status === 'ready') timer = `<span class="tm" data-k="wait" data-ts="${o.created_ts}" data-pre="Order age "></span>`;
        else if (o.status === 'out_for_delivery' && o.disp_ts) timer = `<span class="tm" data-k="trip" data-ts="${o.disp_ts}"></span>`;

        const meta = [

            ['Deliver to', o.address],
            ['Contact', o.phone],
            ['Scheduled for', o.sched || '—'],
            ['Payment', o.payment],
            ['Total', peso(o.total)],

            ...(o.status === 'preparing' && o.eta_fmt ? [['Ready by', o.eta_fmt + ' (' + o.eta_min + ' min)']] : []),
            ...(o.rider ? [['Rider', o.rider + ' ' + o.rider_phone]] : []),
            ...(o.reason ? [['Reason', o.reason]] : [])

        ].map(([b, v]) => `<div><b>${b}</b><span>${esc(v)}</span></div>`).join('');

        const items = o.items.map(it => `<div class="line">×${it.q} ${esc(it.name)}</div>` + (it.spec ? `<div class="sp">${esc(it.spec)}</div>` : '') + (it.note ? `<div class="sp">"${esc(it.note)}"</div>` : '')).join('')
            + (o.notes ? `<div class="ocard-note">Order note: ${esc(o.notes)}</div>` : '');

        const hid = d => `<input type="hidden" name="id" value="${o.id}"><input type="hidden" name="do" value="${d}">`;

        let act = '';

        if (o.status === 'pending')

            act = `<form class="act">${hid('approve')}<input type="number" name="minutes" min="1" max="240" value="20" required> <span class="hint">minutes to prepare</span><button class="btn go">Approve</button></form>
            <form class="act" data-confirm="Reject this order?">${hid('reject')}<input type="text" name="reason" placeholder="Reason (optional)"><button class="btn no">Reject</button></form>`;

        else if (o.status === 'preparing')

            act = `<form class="act">${hid('ready')}<button class="btn go">Mark ready</button></form>
            <form class="act" data-confirm="Reject this order?">${hid('reject')}<input type="text" name="reason" placeholder="Reason (optional)"><button class="btn no">Reject</button></form>`;

        else if (o.status === 'ready')

            act = `<form class="act">${hid('dispatch')}<input type="text" name="rider_name" placeholder="Rider name" required><input type="text" name="rider_phone" placeholder="Rider phone"><button class="btn go">Out for delivery</button></form>`;

        else if (o.status === 'out_for_delivery')

            act = `<form class="act">${hid('deliver')}<button class="btn go">Mark delivered</button></form>`;

        return `<div class="ocard-top"><div><div class="ocard-code">${esc(o.code)}</div><div class="ocard-placed">Placed ${esc(o.placed)}</div></div>
            <div class="ocard-right">${timer}<span class="pill s-${o.status}">${esc(o.label)}</span></div></div>
            ${trk}<div class="ocard-meta">${meta}</div><div class="ocard-items">${items}</div><div class="ocard-act">${act}</div>`;

    }

    const sig = o => [o.status, o.rider, o.rider_phone, o.eta_ts, o.reason, o.address, o.total].join('|');

    function renderOrders() {

        const list = $('#list'), orders = state.orders, have = new Map([...list.children].map(el => [+el.dataset.id, el]));
        const keep = new Set(orders.map(o => o.id));

        for (const [id, el] of have)

            if (!keep.has(id))

                el.remove();

        orders.forEach(o => {

            let el = have.get(o.id);

            if (!el) {

                el = document.createElement('div');
                el.dataset.id = o.id;
                el.dataset.sig = '';

                list.appendChild(el);

            }

            if (el.dataset.sig !== sig(o)) {

                // don't wipe a form the staff is typing in — wait for the next poll unless the status itself changed
                const typing = el.contains(document.activeElement) && el.dataset.status === o.status;

                if (!typing) {

                    el.className = 'ocard st-' + o.status;
                    el.innerHTML = cardHTML(o);
                    el.dataset.sig = sig(o);
                    el.dataset.status = o.status;

                }

            }

        });

        // keep DOM order = queue order (only touch the DOM if it differs)
        const want = orders.map(o => o.id).join(), cur = [...list.children].map(e => e.dataset.id).join();

        if (want !== cur)

            orders.forEach(o => list.appendChild(list.querySelector(`[data-id="${o.id}"]`)));

        const hist = VIEW === 'done';

        $('#empty').style.display = orders.length ? 'none' : '';
        $('#emptyH').textContent = 'No ' + (hist ? 'delivery history' : 'delivery orders') + ' yet';
        $('#emptyP').textContent = hist ? 'Completed and cancelled deliveries will show up here.' : 'New delivery orders will appear here as customers place them.';
        $('#listTitle').textContent = hist ? 'Delivery History' : 'Active Deliveries';
        $('#viewToggle').textContent = hist ? '← Back to active' : 'View history →';

        tick();

    }

    /* ───────── per-second clocks ───────── */
    function tick() {

        const now = nowSec();

        document.querySelectorAll('.tm').forEach(el => {

            const ts = +el.dataset.ts, k = el.dataset.k;

            let txt = '', cls = 'tm';

            if (k === 'wait') {

                const d = now - ts;

                txt = (el.dataset.pre || 'Waiting ') + fmt(d);

                if (el.dataset.pre === undefined) {

                    if (d > 600) cls += ' late';

                    else if (d > 300) cls += ' warn';

                }

            }

            else if (k === 'eta') {

                const d = ts - now;

                if (d >= 0) {

                    txt = 'Ready in ' + fmt(d);

                    if (d < 120) cls += ' warn';

                } else {

                    txt = 'Late ' + fmt(-d);
                    cls += ' late';

                }

            }

            else if (k === 'trip') {

                const d = now - ts;

                txt = 'On the road ' + fmt(d);

                if (d > TRIP_MIN * 60 * 1.5) cls += ' late';

                else if (d > TRIP_MIN * 60) cls += ' warn';

            }

            el.textContent = txt;
            el.className = cls;

        });

    }

    setInterval(tick, 1000);
    setInterval(() => {

        if (state.road && state.road.length)

            renderRoad();

    }, 10000);   // keep riders creeping between polls

    /* ───────── live polling ───────── */
    let firstPaint = true,
        prevPending = state.counts.pending,
        busy = false,
        fails = 0;

    function paint(isPoll) {

        skew = state.now * 1000 - Date.now();

        renderStats();
        renderPipe();
        renderKpis();
        renderCharts();
        renderRoad();
        renderOrders();

        $('#stamp') && ($('#stamp').textContent = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' }));

        if (isPoll && state.counts.pending > prevPending) {

            const n = state.counts.pending - prevPending;

            toast(`<b>New delivery order${n > 1 ? 's' : ''}!</b><br>${n} order${n > 1 ? 's are' : ' is'} waiting for approval.`, 'new');
            beep();

        }

        prevPending = state.counts.pending;

    }

    async function poll() {

        if (busy)

            return;

        busy = true;

        try {

            const r = await fetch('admin-delivery.php?ajax=1&view=' + VIEW, { cache: 'no-store', credentials: 'same-origin' });

            if (r.status === 401 || r.redirected) {

                location.reload();

                return;

            }

            state = await r.json();
            fails = 0;
            paint(true);

            $('#liveDot').classList.remove('off');
            $('#liveTxt').textContent = 'Live';
            $('#liveTime').textContent = ' · ' + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });

        } catch (e) {

            if (++fails >= 2) {

                $('#liveDot').classList.add('off');
                $('#liveTxt').textContent = 'Reconnecting…';
                $('#liveTime').textContent = '';

            }

        } finally {

            busy = false;

        }

    }

    setInterval(poll, 5000);

    document.addEventListener('visibilitychange', () => {

        if (!document.hidden)

            poll();

    });

    /* ───────── actions without reloading ───────── */
    document.addEventListener('submit', async ev => {

        const f = ev.target.closest('form.act');

        if (!f) return;

        ev.preventDefault();

        if (f.dataset.confirm && !confirm(f.dataset.confirm))

            return;

        const btn = f.querySelector('button');

        btn.disabled = true;

        try {

            const fd = new FormData(f);

            fd.append('ajax', '1');

            const r = await fetch('admin-delivery.php?view=' + VIEW, { method: 'POST', body: fd, credentials: 'same-origin' });

            const j = await r.json();

            state = j.state;
            prevPending = Math.min(prevPending, state.counts.pending);

            paint(false);
            toast(esc(j.flash));

        } catch (e) {

            toast('Could not reach the server. Please try again.');

            btn.disabled = false;

        }

    });

    /* ───────── active / history toggle ───────── */
    $('#viewToggle').addEventListener('click', () => {

        VIEW = VIEW === 'done' ? 'active' : 'done';

        history.replaceState(null, '', VIEW === 'done' ? '?view=done' : 'admin-delivery.php');

        $('#list').innerHTML = '';

        poll();

    });

    /* ───────── drawer menu (tablet / phone) ───────── */
    const burger = $('#burger');

    function setNav(open) {

        document.body.classList.toggle('nav-open', open);

        burger.setAttribute('aria-expanded', open);

    }

    burger.addEventListener('click', () => setNav(!document.body.classList.contains('nav-open')));

    $('#navScrim').addEventListener('click', () => setNav(false));

    document.addEventListener('keydown', e => {

        if (e.key === 'Escape')

            setNav(false);

    });

    window.matchMedia('(min-width:1025px)').addEventListener('change', e => {

        if (e.matches)

            setNav(false);

    });

    mqPhone.addEventListener('change', sizeScene);

    paint(false);
    sizeScene();

</script>
</body>
</html>