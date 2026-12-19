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

    .near {
        
        animation:scrollL 45s linear infinite
    
    }

    .mid {
        
        animation:scrollL 30s linear infinite
    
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
        
        opacity:.55
    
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

    /* flat na langit at kalsada, walang gradient */
    #scene > rect:first-of-type {
        
        fill:#0c0d14
    
    }

    #scene > rect:nth-of-type(2) {
        
        fill:#1a1a15
    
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
            <div class="scene-caption">Rider positions are estimated<br>from dispatch time (~25 min trip)</div>
            <svg id="scene" viewBox="0 0 1000 230" preserveAspectRatio="xMidYMid meet" xmlns="http://www.w3.org/2000/svg">
                <defs>
                    <linearGradient id="sky" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#0a0c1c"/><stop offset="1" stop-color="#2a2038"/></linearGradient>
                    <linearGradient id="road" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#25251f"/><stop offset="1" stop-color="#181813"/></linearGradient>
                    <radialGradient id="moon" cx=".5" cy=".5" r=".5"><stop offset="0" stop-color="#fff4c9"/><stop offset="1" stop-color="#c9a84c" stop-opacity="0"/></radialGradient>
                    <!-- café materials -->
                    <linearGradient id="cafeWall" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#3b271a"/><stop offset="1" stop-color="#1e130c"/></linearGradient>
                    <linearGradient id="cafeGlass" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#ffeab0"/><stop offset="1" stop-color="#e3a44a"/></linearGradient>
                    <linearGradient id="cafeGold" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#e6c872"/><stop offset="1" stop-color="#9c7a2e"/></linearGradient>
                    <radialGradient id="cafeHalo" cx=".5" cy=".5" r=".5"><stop offset="0" stop-color="#ffd978" stop-opacity=".55"/><stop offset="1" stop-color="#ffd978" stop-opacity="0"/></radialGradient>
                </defs>
                <rect width="1000" height="230" fill="url(#sky)"/>
                <g class="endg"><circle cx="830" cy="46" r="34" fill="url(#moon)" opacity=".5"/><circle cx="830" cy="46" r="13" fill="#fff4c9"/></g>
                <g fill="#fff"><circle class="star" cx="80" cy="30" r="1.3"/><circle class="star" cx="190" cy="58" r="1" style="animation-delay:.8s"/><circle class="star" cx="320" cy="22" r="1.4" style="animation-delay:1.4s"/><circle class="star" cx="470" cy="50" r="1" style="animation-delay:.3s"/><circle class="star" cx="610" cy="26" r="1.3" style="animation-delay:2s"/><circle class="star" cx="720" cy="64" r="1" style="animation-delay:1.1s"/><circle class="star" cx="930" cy="20" r="1.2" style="animation-delay:1.7s"/></g>

                <!-- far skyline (scrolls slowly) -->
                <g class="far" opacity=".55">
                    <g id="skyA" fill="#15162a">
                        <rect x="0" y="108" width="60" height="50"/><rect x="70" y="88" width="46" height="70"/><rect x="126" y="118" width="70" height="40"/><rect x="206" y="78" width="40" height="80"/><rect x="256" y="104" width="64" height="54"/><rect x="330" y="94" width="50" height="64"/><rect x="392" y="120" width="76" height="38"/><rect x="478" y="84" width="42" height="74"/><rect x="530" y="108" width="66" height="50"/><rect x="606" y="92" width="48" height="66"/><rect x="664" y="118" width="70" height="40"/><rect x="744" y="82" width="44" height="76"/><rect x="798" y="104" width="62" height="54"/><rect x="870" y="94" width="52" height="64"/><rect x="932" y="114" width="68" height="44"/>
                    </g>
                    <use href="#skyA" x="1000"/>
                    <use href="#skyA" x="2000"/>
                </g>
                <!-- near layer: houses + buildings behind the lamp posts and trees (medium parallax) -->
                <g class="near">
                    <g id="nearA">
                        <!-- house -->
                        <rect x="20" y="114" width="60" height="44" fill="#272031"/>
                        <polygon points="14,116 50,86 86,116" fill="#5a2f2a"/>
                        <rect x="62" y="96" width="8" height="14" fill="#3a2420"/>
                        <rect x="46" y="138" width="10" height="20" fill="#120e16"/>
                        <g fill="#ffd978" opacity=".8"><rect x="29" y="126" width="12" height="12"/><rect x="60" y="126" width="12" height="12"/></g>
                        <!-- tall building -->
                        <rect x="100" y="70" width="52" height="88" fill="#1c2236"/>
                        <rect x="97" y="66" width="58" height="6" fill="#2b3350"/>
                        <g fill="#ffd978" opacity=".75"><rect x="108" y="82" width="9" height="10"/><rect x="134" y="82" width="9" height="10"/><rect x="121" y="100" width="9" height="10"/><rect x="108" y="118" width="9" height="10"/><rect x="134" y="118" width="9" height="10"/><rect x="121" y="136" width="9" height="10"/></g>
                        <g fill="#ffd978" opacity=".18"><rect x="121" y="82" width="9" height="10"/><rect x="108" y="100" width="9" height="10"/><rect x="134" y="100" width="9" height="10"/><rect x="121" y="118" width="9" height="10"/><rect x="108" y="136" width="9" height="10"/><rect x="134" y="136" width="9" height="10"/></g>
                        <!-- small shop -->
                        <rect x="172" y="120" width="68" height="38" fill="#2a1f1c"/>
                        <rect x="168" y="114" width="76" height="8" fill="#8a3a30"/>
                        <g fill="#ffd978" opacity=".8"><rect x="180" y="130" width="22" height="16"/></g>
                        <rect x="214" y="132" width="14" height="26" fill="#120e16"/>
                        <!-- house with chimney -->
                        <rect x="262" y="110" width="62" height="48" fill="#1f2a38"/>
                        <polygon points="256,112 293,80 330,112" fill="#3c3550"/>
                        <rect x="308" y="86" width="8" height="16" fill="#2a2640"/>
                        <rect x="287" y="136" width="11" height="22" fill="#10161f"/>
                        <g fill="#ffd978" opacity=".75"><rect x="271" y="122" width="12" height="12"/><rect x="304" y="122" width="12" height="12"/></g>
                        <!-- apartment -->
                        <rect x="346" y="86" width="64" height="72" fill="#231c2a"/>
                        <rect x="343" y="82" width="70" height="6" fill="#352b42"/>
                        <g fill="#ffd978" opacity=".75"><rect x="354" y="98" width="10" height="10"/><rect x="376" y="98" width="10" height="10"/><rect x="398" y="98" width="8" height="10"/><rect x="354" y="118" width="10" height="10"/><rect x="398" y="118" width="8" height="10"/><rect x="376" y="138" width="10" height="10"/></g>
                        <g fill="#ffd978" opacity=".18"><rect x="376" y="118" width="10" height="10"/><rect x="354" y="138" width="10" height="10"/><rect x="398" y="138" width="8" height="10"/></g>
                        <!-- house -->
                        <rect x="436" y="116" width="58" height="42" fill="#2a2220"/>
                        <polygon points="430,118 465,90 500,118" fill="#6a3a2a"/>
                        <rect x="460" y="136" width="10" height="22" fill="#120e16"/>
                        <g fill="#ffd978" opacity=".8"><rect x="444" y="126" width="11" height="11"/><rect x="476" y="126" width="11" height="11"/></g>
                        <!-- mid-rise -->
                        <rect x="516" y="76" width="58" height="82" fill="#1a2030"/>
                        <rect x="513" y="72" width="64" height="6" fill="#2a3350"/>
                        <rect x="540" y="62" width="2" height="10" fill="#2a3350"/>
                        <g fill="#ffd978" opacity=".75"><rect x="524" y="88" width="9" height="10"/><rect x="556" y="88" width="9" height="10"/><rect x="540" y="106" width="9" height="10"/><rect x="524" y="124" width="9" height="10"/><rect x="556" y="124" width="9" height="10"/></g>
                        <g fill="#ffd978" opacity=".18"><rect x="540" y="88" width="9" height="10"/><rect x="524" y="106" width="9" height="10"/><rect x="556" y="106" width="9" height="10"/><rect x="540" y="124" width="9" height="10"/></g>
                        <!-- shop -->
                        <rect x="596" y="116" width="70" height="42" fill="#222836"/>
                        <rect x="592" y="110" width="78" height="8" fill="#2f5f7a"/>
                        <g fill="#ffd978" opacity=".8"><rect x="604" y="126" width="24" height="16"/></g>
                        <rect x="640" y="130" width="14" height="28" fill="#10161f"/>
                        <!-- house -->
                        <rect x="690" y="112" width="62" height="46" fill="#26202f"/>
                        <polygon points="684,114 721,84 758,114" fill="#4f3a5a"/>
                        <rect x="716" y="136" width="11" height="22" fill="#120e16"/>
                        <g fill="#ffd978" opacity=".75"><rect x="699" y="124" width="12" height="12"/><rect x="732" y="124" width="12" height="12"/></g>
                        <!-- building -->
                        <rect x="772" y="92" width="58" height="66" fill="#1f2638"/>
                        <rect x="769" y="88" width="64" height="6" fill="#2f3856"/>
                        <g fill="#ffd978" opacity=".75"><rect x="780" y="104" width="10" height="10"/><rect x="812" y="104" width="10" height="10"/><rect x="796" y="122" width="10" height="10"/><rect x="780" y="140" width="10" height="10"/></g>
                        <g fill="#ffd978" opacity=".18"><rect x="796" y="104" width="10" height="10"/><rect x="780" y="122" width="10" height="10"/><rect x="812" y="122" width="10" height="10"/><rect x="812" y="140" width="10" height="10"/></g>
                        <!-- house -->
                        <rect x="852" y="116" width="56" height="42" fill="#2a2124"/>
                        <polygon points="846,118 880,92 914,118" fill="#5a3030"/>
                        <rect x="875" y="136" width="10" height="22" fill="#120e16"/>
                        <g fill="#ffd978" opacity=".8"><rect x="860" y="126" width="11" height="11"/><rect x="890" y="126" width="11" height="11"/></g>
                        <!-- small building -->
                        <rect x="928" y="102" width="56" height="56" fill="#222034"/>
                        <rect x="925" y="98" width="62" height="6" fill="#322f4a"/>
                        <g fill="#ffd978" opacity=".75"><rect x="936" y="112" width="10" height="10"/><rect x="964" y="112" width="10" height="10"/><rect x="950" y="130" width="10" height="10"/></g>
                    </g>
                    <use href="#nearA" x="1000"/>
                    <use href="#nearA" x="2000"/>
                </g>
                <!-- mid layer: lamp posts + trees (scroll faster = parallax) -->
                <g class="mid">
                    <g id="midA">
                        <g stroke="#3a3a30" stroke-width="3"><line x1="140" y1="158" x2="140" y2="118"/><line x1="440" y1="158" x2="440" y2="118"/><line x1="740" y1="158" x2="740" y2="118"/></g>
                        <g fill="#ffe58a"><circle cx="140" cy="116" r="5"/><circle cx="440" cy="116" r="5"/><circle cx="740" cy="116" r="5"/></g>
                        <g fill="#ffe58a" opacity=".08"><circle cx="140" cy="116" r="26"/><circle cx="440" cy="116" r="26"/><circle cx="740" cy="116" r="26"/></g>
                        <g fill="#1d3a1d"><circle cx="290" cy="132" r="17"/><circle cx="600" cy="132" r="17"/><circle cx="890" cy="132" r="17"/></g>
                        <g stroke="#2a2a20" stroke-width="3"><line x1="290" y1="158" x2="290" y2="140"/><line x1="600" y1="158" x2="600" y2="140"/><line x1="890" y1="158" x2="890" y2="140"/></g>
                    </g>
                    <use href="#midA" x="1000"/>
                    <use href="#midA" x="2000"/>
                </g>

                <!-- road -->
                <rect x="0" y="156" width="1000" height="74" fill="url(#road)"/>
                <rect x="0" y="156" width="1000" height="3" fill="#3a3a30"/>
                <line class="road-dash" x1="0" y1="194" x2="1000" y2="194" stroke="#c9a84c" stroke-opacity=".5" stroke-width="3"/>
                <rect x="0" y="218" width="1000" height="12" fill="#0f0f0c"/>

                <!-- ═══ SIPPERÉ CAFÉ (start) — premium storefront ═══ -->
                <g id="cafe" transform="translate(20 0)">
                    <!-- warm light spilling onto the pavement -->
                    <ellipse class="cafe-glow" cx="49" cy="158" rx="58" ry="7" fill="url(#cafeHalo)"/>

                    <!-- rooftop emblem sign: round badge with a coffee cup -->
                    <g stroke="#4a3a28" stroke-width="2.4" stroke-linecap="round"><line x1="40" y1="44" x2="40" y2="54"/><line x1="58" y1="44" x2="58" y2="54"/></g>
                    <circle cx="49" cy="29" r="24" fill="url(#cafeHalo)" class="cafe-glow"/>
                    <g transform="translate(49 29)">
                        <circle r="17.5" fill="#120c08" stroke="url(#cafeGold)" stroke-width="1.8"/>
                        <circle r="14.2" fill="none" stroke="#c9a84c" stroke-opacity=".5" stroke-width=".7"/>
                        <!-- steam -->
                        <g class="steam" fill="none" stroke="#f0ead8" stroke-width="1.3" stroke-linecap="round" opacity=".85">
                            <path d="M-4.5 -4.2 q-2 -2.6 0 -5"/><path d="M0 -4.6 q-2 -2.8 0 -5.4"/><path d="M4.5 -4.2 q-2 -2.6 0 -5"/>
                        </g>
                        <!-- cup -->
                        <path d="M-8.5 -2.6 H6.8 V2.6 Q6.8 9.4 -0.9 9.4 Q-8.5 9.4 -8.5 2.6 Z" fill="url(#cafeGold)"/>
                        <path d="M6.8 -0.8 h2.2 a3.2 3.2 0 0 1 0 6.4 h-2.9" fill="none" stroke="url(#cafeGold)" stroke-width="1.7" stroke-linecap="round"/>
                        <ellipse cx="-0.9" cy="-2.6" rx="7.7" ry="1.3" fill="#5a3b1c"/>
                        <ellipse cx="-0.9" cy="11.4" rx="10.6" ry="1.8" fill="#8a6f2e"/>
                        <!-- coffee bean accent -->
                        <ellipse cx="-0.9" cy="3.6" rx="2" ry="2.8" fill="#120c08" opacity=".55" transform="rotate(-25 -0.9 3.6)"/>
                        <path d="M-1.7 1.4 Q-0.3 3.6 -0.2 5.8" stroke="#c9a84c" stroke-opacity=".7" stroke-width=".7" fill="none"/>
                    </g>

                    <!-- building body -->
                    <rect x="6" y="56" width="86" height="102" fill="url(#cafeWall)"/>
                    <g stroke="#000" stroke-opacity=".16" stroke-width=".7"><line x1="6" y1="104" x2="92" y2="104"/><line x1="6" y1="122" x2="92" y2="122"/><line x1="6" y1="140" x2="92" y2="140"/></g>
                    <!-- cornice -->
                    <rect x="2" y="53" width="94" height="5" fill="url(#cafeGold)"/>
                    <rect x="2" y="58" width="94" height="1.5" fill="#000" opacity=".35"/>
                    <!-- fascia with wordmark -->
                    <rect x="6" y="60" width="86" height="19" fill="#120c08"/>
                    <rect x="8" y="62" width="82" height="15" fill="none" stroke="#c9a84c" stroke-opacity=".55" stroke-width=".7"/>
                    <text x="49" y="72.8" text-anchor="middle" font-family="Cormorant Garamond,serif" font-size="11.5" font-weight="700" letter-spacing="1.8" fill="#e6c872">SIPPERÉ</text>

                    <!-- striped scalloped awning -->
                    <g>
                        <rect x="4" y="80" width="11.25" height="13" fill="#f0ead8"/><rect x="15.25" y="80" width="11.25" height="13" fill="#a8322a"/>
                        <rect x="26.5" y="80" width="11.25" height="13" fill="#f0ead8"/><rect x="37.75" y="80" width="11.25" height="13" fill="#a8322a"/>
                        <rect x="49" y="80" width="11.25" height="13" fill="#f0ead8"/><rect x="60.25" y="80" width="11.25" height="13" fill="#a8322a"/>
                        <rect x="71.5" y="80" width="11.25" height="13" fill="#f0ead8"/><rect x="82.75" y="80" width="11.25" height="13" fill="#a8322a"/>
                        <path d="M4 93a5.625 5.625 0 0 0 11.25 0z" fill="#f0ead8"/><path d="M15.25 93a5.625 5.625 0 0 0 11.25 0z" fill="#a8322a"/>
                        <path d="M26.5 93a5.625 5.625 0 0 0 11.25 0z" fill="#f0ead8"/><path d="M37.75 93a5.625 5.625 0 0 0 11.25 0z" fill="#a8322a"/>
                        <path d="M49 93a5.625 5.625 0 0 0 11.25 0z" fill="#f0ead8"/><path d="M60.25 93a5.625 5.625 0 0 0 11.25 0z" fill="#a8322a"/>
                        <path d="M71.5 93a5.625 5.625 0 0 0 11.25 0z" fill="#f0ead8"/><path d="M82.75 93a5.625 5.625 0 0 0 11.25 0z" fill="#a8322a"/>
                        <rect x="4" y="80" width="90" height="13" fill="url(#cafeWall)" opacity=".18"/>
                        <rect x="4" y="79" width="90" height="2" fill="#000" opacity=".3"/>
                    </g>
                    <!-- fairy lights under the awning -->
                    <g fill="#ffe58a"><circle class="fairy" cx="10" cy="100.5" r="1.3"/><circle class="fairy" cx="21" cy="101.2" r="1.3" style="animation-delay:.4s"/><circle class="fairy" cx="32" cy="100.5" r="1.3" style="animation-delay:.8s"/><circle class="fairy" cx="43" cy="101.2" r="1.3" style="animation-delay:1.2s"/><circle class="fairy" cx="54" cy="100.5" r="1.3" style="animation-delay:1.6s"/><circle class="fairy" cx="65" cy="101.2" r="1.3" style="animation-delay:2s"/><circle class="fairy" cx="76" cy="100.5" r="1.3" style="animation-delay:.2s"/><circle class="fairy" cx="87" cy="101.2" r="1.3" style="animation-delay:.6s"/></g>

                    <!-- shop window (warm interior) -->
                    <rect x="11" y="104" width="48" height="36" rx="2" fill="url(#cafeGlass)"/>
                    <!-- interior: pendant lamps, shelf, counter, espresso machine, cups -->
                    <g>
                        <g stroke="#5a3b1c" stroke-width=".8"><line x1="24" y1="104" x2="24" y2="111"/><line x1="46" y1="104" x2="46" y2="111"/></g>
                        <path d="M20.5 114 Q24 107 27.5 114 Z" fill="#7a3328"/><path d="M42.5 114 Q46 107 49.5 114 Z" fill="#7a3328"/>
                        <rect x="14" y="117" width="42" height="1.6" fill="#7a4a24"/>
                        <g fill="#5a3b1c"><rect x="17" y="112.5" width="3.6" height="4.5" rx=".8"/><rect x="22.5" y="113.2" width="3.6" height="3.8" rx=".8"/><rect x="30" y="112.2" width="3.6" height="4.8" rx=".8"/><rect x="35.5" y="113" width="3.6" height="4" rx=".8"/><rect x="50" y="112.5" width="3.6" height="4.5" rx=".8"/></g>
                        <rect x="11" y="128" width="48" height="12" fill="#3b271a"/>
                        <rect x="11" y="127" width="48" height="2" fill="#7a4a24"/>
                        <!-- espresso machine -->
                        <rect x="38" y="120" width="15" height="7" rx="1.2" fill="#8d8d80"/><rect x="38" y="119" width="15" height="2" rx="1" fill="#b9b9aa"/>
                        <rect x="41" y="124" width="2" height="3" fill="#17100b"/><rect x="47" y="124" width="2" height="3" fill="#17100b"/>
                        <!-- cups on the counter -->
                        <g fill="#f0ead8"><rect x="16" y="123.5" width="4.2" height="3.5" rx=".8"/><rect x="23" y="123.5" width="4.2" height="3.5" rx=".8"/><rect x="29.6" y="124.4" width="3.6" height="2.6" rx=".8"/></g>
                    </g>
                    <!-- window frame + mullions -->
                    <rect x="11" y="104" width="48" height="36" rx="2" fill="none" stroke="url(#cafeGold)" stroke-width="2"/>
                    <g stroke="#c9a84c" stroke-width="1" stroke-opacity=".9"><line x1="35" y1="104" x2="35" y2="140"/><line x1="11" y1="122" x2="59" y2="122" stroke-opacity=".45"/></g>
                    <rect x="12.5" y="105.5" width="45" height="9" rx="1.5" fill="#fff" opacity=".1"/>
                    <!-- window sill + flower box -->
                    <rect x="9" y="140" width="52" height="3" fill="url(#cafeGold)"/>
                    <rect x="12" y="144" width="46" height="9" rx="1.5" fill="#4a2f1c"/><rect x="12" y="144" width="46" height="1.8" fill="#6a4426"/>
                    <g fill="#2f6a2c"><circle cx="18" cy="143.5" r="4"/><circle cx="26" cy="142.6" r="4.4"/><circle cx="35" cy="143.4" r="4"/><circle cx="44" cy="142.6" r="4.4"/><circle cx="52" cy="143.5" r="4"/></g>
                    <g fill="#e05a5a"><circle cx="21" cy="141" r="1.3"/><circle cx="31" cy="140.6" r="1.3"/><circle cx="40" cy="141" r="1.3"/><circle cx="49" cy="140.6" r="1.3"/></g>
                    <g fill="#ffd978"><circle cx="16" cy="141.4" r="1.2"/><circle cx="27" cy="139.6" r="1.2"/><circle cx="46" cy="139.8" r="1.2"/><circle cx="55" cy="141.4" r="1.2"/></g>

                    <!-- entrance door -->
                    <rect x="65" y="104" width="23" height="54" rx="1.5" fill="#17100b" stroke="url(#cafeGold)" stroke-width="1.6"/>
                    <path d="M69 108 h15 v22 h-15 z" fill="url(#cafeGlass)" opacity=".85"/>
                    <g stroke="#c9a84c" stroke-width=".8" stroke-opacity=".8"><line x1="76.5" y1="108" x2="76.5" y2="130"/><line x1="69" y1="119" x2="84" y2="119"/></g>
                    <rect x="69" y="134" width="15" height="20" rx="1" fill="none" stroke="#c9a84c" stroke-opacity=".35" stroke-width=".8"/>
                    <rect x="69.4" y="141" width="1.8" height="7" rx=".9" fill="url(#cafeGold)"/>
                    <!-- OPEN sign -->
                    <rect x="74.5" y="111.5" width="12" height="5.6" rx="1" fill="#a8322a" stroke="#e6c872" stroke-width=".5"/>
                    <text x="80.5" y="115.8" text-anchor="middle" font-family="Jost,sans-serif" font-size="3.7" font-weight="700" letter-spacing=".5" fill="#fff4c9">OPEN</text>
                    <!-- wall lantern -->
                    <g><rect x="60.6" y="108" width="2.6" height="7" rx=".8" fill="#2a2a20"/><rect x="61" y="109" width="1.8" height="4.6" fill="#ffe58a"/><circle cx="61.9" cy="111.4" r="7" fill="#ffe58a" opacity=".1"/></g>
                    <!-- doorstep + base -->
                    <rect x="63" y="156" width="27" height="2.4" fill="#3a3a30"/>
                    <rect x="2" y="156" width="94" height="2" fill="#2a2a20"/>

                    <!-- ready parcels pile up beside the café -->
                    <g id="parcels"></g>
                </g>
                <!-- customer house (finish) — slides left on narrow screens via JS -->
                <g class="endg">
                    <rect x="914" y="104" width="70" height="54" fill="#1f2a3a"/>
                    <polygon points="906,106 949,72 992,106" fill="#7a3328"/>
                    <rect x="926" y="118" width="18" height="18" fill="#ffd978" opacity=".85"/><rect x="956" y="126" width="16" height="32" fill="#10161f"/>
                    <g class="pin"><path d="M949 40c-9 0-15 6-15 14 0 10 15 24 15 24s15-14 15-24c0-8-6-14-15-14z" fill="#e05a5a"/><circle cx="949" cy="54" r="5" fill="#fff"/></g>
                </g>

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

    const LANES = [100, 116, 132];            // y positions → wheels land on the road
    let SCENE_W = 1000;                       // scene width in SVG units — 480 on phones so the scooter stays big
    const mqPhone = window.matchMedia('(max-width:700px)');

    function sizeScene() {

        SCENE_W = mqPhone.matches ? 480 : 1000;
        $('#scene').setAttribute('viewBox', '0 0 ' + SCENE_W + ' 230');

        document.querySelectorAll('#scene .endg').forEach(g => g.setAttribute('transform', 'translate(' + (SCENE_W - 1000) + ' 0)'));

        renderRoad();

    }

    /* ───────── ROAD SCENE (persistent nodes so transitions stay smooth) ───────── */
    const riderNodes = new Map();

    function makeRider(key) {

        const g = document.createElementNS('http://www.w3.org/2000/svg', 'g');

        g.setAttribute('class', 'rider');
        g.innerHTML = `

            <g class="tag">

                <rect rx="9" height="30" y="-44" fill="#0b0b09" fill-opacity=".78" stroke="#ffffff" stroke-opacity=".16"/>
                <circle cx="11" cy="-29" r="3" fill="#6aaa52"/>
                <text class="tagtxt" x="20" y="-31"></text>
                <text class="tagsub" x="20" y="-18"></text>

            </g>` + scooterSVG();

        $('#riders').appendChild(g);

        riderNodes.set(key, g);

        return g;

    }

    function renderRoad() {

        const road = state.road || [], seen = new Set();

        $('#hudRiders').textContent = road.length;

        road.forEach((r, i) => {

            const key = 'o' + r.id;

            seen.add(key);

            const g = riderNodes.get(key) || makeRider(key);

            g.classList.remove('parked');

            const elapsed = Math.max(0, nowSec() - r.disp_ts), prog = Math.min(.97, Math.max(.03, elapsed / (TRIP_MIN * 60)));
            const x = 116 + prog * (SCENE_W - 280), y = LANES[i % LANES.length];

            g.style.transform = `translate(${x}px, ${y}px)`;

            const left = Math.max(0, Math.ceil(TRIP_MIN - elapsed / 60));
            const t1 = (r.rider ? r.rider.split(' ')[0] + ' · ' : '') + r.code, t2 = left > 0 ? 'about ' + left + ' min left' : 'almost there';
            const [a, b] = g.querySelectorAll('.tagtxt, .tagsub');

            a.textContent = t1;
            b.textContent = t2;

            g.querySelector('.tag rect').setAttribute('width', Math.max(t1.length * 6.2, t2.length * 5.2) + 30);

        });

        // riders no longer on the road → remove (they arrived / order changed)
        for (const [key, g] of riderNodes)

            if (!seen.has(key) && key !== 'idle') {

                g.remove();
                riderNodes.delete(key);

            }

        // idle scooter parked at the café when nobody is out
        if (!road.length) {

            const g = riderNodes.get('idle') || makeRider('idle');

            g.classList.add('parked');
            g.style.transform = `translate(120px, ${LANES[1]}px)`;

            const [a, b] = g.querySelectorAll('.tagtxt, .tagsub');

            a.textContent = 'No rider on the road';
            b.textContent = 'waiting for the next order';

            g.querySelector('.tag rect').setAttribute('width', 160);

        } else if (riderNodes.has('idle')) {

            riderNodes.get('idle').remove();
            riderNodes.delete('idle');

        }

        // parcels waiting beside the café
        const n = state.counts.ready;

        $('#hudParcels').textContent = n;

        let p = '';

        for (let i = 0; i < Math.min(n, 5); i++) {

            const px = 96 + i * 13;

            p += `<g><rect x="${px}" y="146" width="11" height="11" rx="1.5" fill="#2a2a23" stroke="#c9a84c" stroke-width=".8"/><rect x="${px + 4.5}" y="146" width="2" height="11" fill="#c9a84c" opacity=".8"/></g>`;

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