<?php

    include 'admin-config.php';
    requireAdmin();

    $currentPage = basename($_SERVER['PHP_SELF']);
    $isOwner  = ($_SESSION['admin']['role'] ?? '') === 'owner';
    $invOpen  = in_array($currentPage, ['admin-inventory.php', 'admin-products.php']);
    $attOpen  = in_array($currentPage, ['admin-attendance.php', 'admin-leave-overtime.php']);
    $ordOpen  = in_array($currentPage, ['admin-orders.php', 'admin-delivery.php']);

    $pendingCount = 0;

    if ($isOwner) {
        
        try {
            
            $pendingCount += (int)$conn->query("SELECT COUNT(*) c FROM leave_requests WHERE status='pending'")->fetch_assoc()['c'];
            $pendingCount += (int)$conn->query("SELECT COUNT(*) c FROM overtime_requests WHERE status='pending'")->fetch_assoc()['c'];
        
        } catch (Throwable $e) { $pendingCount = 0; }
    
    }

    // Bilang ng sweldong Paid na hindi pa na-confirm (para sa badge, hindi para sa Owner)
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

    // Pending delivery orders (badge for the Orders & Sales dropdown) — wrapped in
    // try/catch since the delivery columns only exist once admin-delivery.php has run once
    $dlvPendingCount = 0;

    try {
        
        $dlvPendingCount = (int)$conn->query("SELECT COUNT(*) c FROM orders WHERE service_type='delivery' AND status='pending'")->fetch_assoc()['c'];
    
    } catch (Throwable $e) { 
        
        $dlvPendingCount = 0; 
        
    }

    $conn->query("ALTER TABLE orders ADD COLUMN IF NOT EXISTS status VARCHAR(50) DEFAULT 'pending'");
    $conn->query("ALTER TABLE orders ADD COLUMN IF NOT EXISTS branch VARCHAR(20) DEFAULT 'laguna'");
    $conn->query("ALTER TABLE orders ADD COLUMN IF NOT EXISTS payment_method VARCHAR(20) DEFAULT 'cash'");
    $conn->query("ALTER TABLE orders ADD COLUMN IF NOT EXISTS guest_name VARCHAR(150) DEFAULT NULL");
    $conn->query("ALTER TABLE orders ADD COLUMN IF NOT EXISTS inventory_deducted TINYINT(1) DEFAULT 0");
    $conn->query("ALTER TABLE order_items ADD COLUMN IF NOT EXISTS price DECIMAL(10,2) DEFAULT NULL");

    $statusFlow = [
        
        'pending' => 'Pending', 
        'preparing' => 'Preparing', 
        'ready' => 'Ready', 
        'completed' => 'Completed'
        
    ];

    $allStatuses = $statusFlow + ['cancelled' => 'Cancelled'];

    // ── HELPERS ────────────────────────────────────────────────────────────────
    if (!function_exists('fmtPeso')) {

        function fmtPeso($n) {

            $n = (float)$n;

            return '₱' . number_format($n, floor($n) == $n ? 0 : 2);

        }

    }

    if (!function_exists('colExists')) {

        function colExists($conn, $table, $col) {

            try {

                $t = $conn->real_escape_string($table);
                $c = $conn->real_escape_string($col);
                $r = $conn->query("SHOW COLUMNS FROM `$t` LIKE '$c'");

                return $r && $r->num_rows > 0;

            } catch (Throwable $e) { return false; }

        }

    }

    if (!function_exists('ordUrl')) {

        function ordUrl($base, $over = []) {

            $p = array_filter(array_merge($base, $over), function ($v) { return $v !== '' && $v !== null; });

            return 'admin-orders.php' . ($p ? '?' . http_build_query($p) : '');

        }

    }

    // Total ng bawat order: quantity × price ng bawat item. Kung walang price na na-save sa order_items
    // (lumang orders), kukunin ang presyo ng product, at kung wala pa rin, ang total ng mismong order.
    $lineExpr = colExists($conn, 'products', 'price') ? "COALESCE(oi.price, p.price, 0)" : "COALESCE(oi.price, 0)";
    $fallback = colExists($conn, 'orders', 'total') ? "COALESCE(o.total, 0)" : "0";

    $ordTotalSql = "COALESCE(NULLIF((SELECT SUM(oi.quantity * $lineExpr) FROM order_items oi LEFT JOIN products p ON p.id = oi.product_id WHERE oi.order_id = o.id), 0), $fallback)";

    // Stats galing mismo sa orders table (lahat ng branch)
    // Pending / Preparing / Ready = kasalukuyang nasa pila, kahit anong petsa pa umorder
    // Completed / Cancelled / Sales = ngayong araw lang
    if (!function_exists('getOrderStats')) {

        function getOrderStats($conn, $ordTotalSql) {

            $s = [

                'pending' => 0,
                'preparing' => 0,
                'ready' => 0,
                'completed' => 0,
                'cancelled' => 0,
                'sales' => 0,
                'sales_orders' => 0,
                'latest_id' => 0

            ];

            try {

                $r = $conn->query("

                    SELECT
                        SUM(COALESCE(status,'pending') = 'pending') AS pending,
                        SUM(COALESCE(status,'pending') = 'preparing') AS preparing,
                        SUM(COALESCE(status,'pending') = 'ready') AS ready,
                        SUM(status = 'completed' AND DATE(created_at) = CURDATE()) AS completed,
                        SUM(status = 'cancelled' AND DATE(created_at) = CURDATE()) AS cancelled,
                        MAX(id) AS latest_id
                    FROM orders

                ")->fetch_assoc();

                foreach (['pending', 'preparing', 'ready', 'completed', 'cancelled', 'latest_id'] as $k) {

                    $s[$k] = (int)($r[$k] ?? 0);

                }

                $r2 = $conn->query("

                    SELECT COALESCE(SUM(x.t), 0) AS total, COUNT(*) AS n
                    FROM (
                        SELECT $ordTotalSql AS t
                        FROM orders o
                        WHERE DATE(o.created_at) = CURDATE() AND COALESCE(o.status,'pending') != 'cancelled'
                    ) x

                ")->fetch_assoc();

                $s['sales'] = (float)($r2['total'] ?? 0);
                $s['sales_orders'] = (int)($r2['n'] ?? 0);

            } catch (Throwable $e) { }

            return $s;

        }

    }

    // Live refresh: JSON lang ang sagot, para ma-update ang mga numero nang hindi nire-reload ang page
    if (isset($_GET['live'])) {

        header('Content-Type: application/json');
        header('Cache-Control: no-store');

        echo json_encode(['ok' => true] + getOrderStats($conn, $ordTotalSql));

        exit;

    }

    $stats = getOrderStats($conn, $ordTotalSql);
    $avgOrder = $stats['sales_orders'] > 0 ? $stats['sales'] / $stats['sales_orders'] : 0;

    // ── FILTERS ────────────────────────────────────────────────────────────────
    $fBranch = $_GET['branch'] ?? '';
    $fStatus = $_GET['status'] ?? '';
    $fDate   = $_GET['date'] ?? '';
    $fQ      = trim($_GET['q'] ?? '');

    if (!in_array($fBranch, ['laguna', 'manila'], true)) $fBranch = '';
    if (!isset($allStatuses[$fStatus])) $fStatus = '';
    if ($fDate && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fDate)) $fDate = '';

    $todayDb = $conn->query("SELECT CURDATE() AS d")->fetch_assoc()['d'] ?? date('Y-m-d');
    $base = ['branch' => $fBranch, 'status' => $fStatus, 'date' => $fDate, 'q' => $fQ];

    $whereBase = ["1=1"];

    if ($fBranch) 
        
        $whereBase[] = "o.branch = '" . $conn->real_escape_string($fBranch) . "'";

    if ($fDate) 
        
        $whereBase[] = "DATE(o.created_at) = '" . $conn->real_escape_string($fDate) . "'";

    if ($fQ !== '') {

        $qEsc = $conn->real_escape_string($fQ);
        $qNum = (int)preg_replace('/\D/', '', $fQ);
        $cond = "u.username LIKE '%$qEsc%' OR o.guest_name LIKE '%$qEsc%'";

        if ($qNum > 0) $cond .= " OR o.id = $qNum";

        $whereBase[] = "($cond)";

    }

    $whereBaseSql = implode(' AND ', $whereBase);
    $whereSql = $whereBaseSql;

    if ($fStatus) 
        
        $whereSql .= " AND COALESCE(o.status,'pending') = '" . $conn->real_escape_string($fStatus) . "'";

    // ── BILANG PARA SA STATUS TABS (sumusunod sa branch / date / search filter) ──
    $tabCounts = array_fill_keys(array_keys($allStatuses), 0);

    $tabRes = $conn->query("

        SELECT COALESCE(o.status,'pending') AS s, COUNT(*) AS c
        FROM orders o
        LEFT JOIN users u ON o.user_id = u.id
        WHERE $whereBaseSql
        GROUP BY s

    ");

    while ($tr = $tabRes->fetch_assoc()) {

        if (isset($tabCounts[$tr['s']])) $tabCounts[$tr['s']] = (int)$tr['c'];

    }

    $tabAll = array_sum($tabCounts);

    // ── ORDERS LIST ───────────────────────────────────────────────────────────
    $orders = $conn->query("

        SELECT o.*,
            CASE WHEN u.username IS NOT NULL THEN u.username
                    WHEN o.guest_name IS NOT NULL AND o.guest_name != '' THEN CONCAT(o.guest_name, ' (Guest)')
                    ELSE 'Guest' END AS customer,
            (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) AS item_count,
            $ordTotalSql AS computed_total
        FROM orders o
        LEFT JOIN users u ON o.user_id = u.id
        WHERE $whereSql
        ORDER BY o.created_at DESC
        LIMIT 150

    ")->fetch_all(MYSQLI_ASSOC);

    // Pre-fetch items for all listed orders in one go (for the detail modal, embedded as JSON)
    $orderIds = array_column($orders, 'id');
    $itemsByOrder = [];

    if (!empty($orderIds)) {
        
        $idsCsv = implode(',', array_map('intval', $orderIds));
        $itemRows = $conn->query("
            
            SELECT oi.order_id, p.name, oi.quantity, COALESCE(oi.price, " . (colExists($conn, 'products', 'price') ? "p.price" : "0") . ", 0) AS price
            FROM order_items oi
            LEFT JOIN products p ON p.id = oi.product_id
            WHERE oi.order_id IN ($idsCsv)
        
        ")->fetch_all(MYSQLI_ASSOC);
        
        foreach ($itemRows as $ir) {

            $itemsByOrder[$ir['order_id']][] = [
                
                'name' => $ir['name'] ?? 'Unknown item', 
                'quantity' => (int)$ir['quantity'], 
                'price' => (float)$ir['price']
                
            ];

        }

    }

    // Ihanda ang bawat row para sa table at sa modal
    $flowKeys = array_keys($statusFlow);
    $payLabels = ['gcash' => 'GCash', 'maya' => 'Maya', 'card' => 'Card', 'cash' => 'Cash'];
    $ordersJs = [];

    foreach ($orders as &$o) {

        $o['_st'] = isset($allStatuses[$o['status'] ?? '']) ? $o['status'] : 'pending';
        $o['_br'] = in_array($o['branch'] ?? '', ['laguna', 'manila'], true) ? $o['branch'] : 'laguna';

        $payKey = strtolower($o['payment_method'] ?? 'cash');

        $o['_pay'] = $payLabels[$payKey] ?? ucfirst($payKey);
        $o['_svc'] = !empty($o['service_type']) ? ucwords(str_replace('_', ' ', $o['service_type'])) : '';
        $o['_total'] = (float)$o['computed_total'];

        $ts = strtotime($o['created_at']);

        $o['_day'] = date('Y-m-d', $ts) === $todayDb ? 'Today, ' . date('h:i A', $ts) : date('M j, h:i A', $ts);

        $pos = array_search($o['_st'], $flowKeys, true);

        $o['_next'] = ($pos !== false && isset($flowKeys[$pos + 1])) ? $flowKeys[$pos + 1] : null;

        $ordersJs[(int)$o['id']] = [

            'id' => (int)$o['id'],
            'customer' => $o['customer'] ?? 'Guest',
            'branch' => ucfirst($o['_br']),
            'payment' => $o['_pay'],
            'service' => $o['_svc'],
            'status' => $o['_st'],
            'placed' => date('M j, Y · h:i A', $ts),
            'total' => $o['_total'],
            'items' => $itemsByOrder[$o['id']] ?? []

        ];

    }

    unset($o);

    $limitHit = count($orders) >= 150;

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Orders & Sales — SIPPERÉ Café</title>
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
        --blue:#60a5fa;
        --blue-pale:rgba(59,130,246,0.1);
        --sidebar-w:240px;
        --ease:cubic-bezier(.22,1,.36,1)
    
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

    body::before {
        
        content:'';
        position:fixed;
        inset:0;
        background:radial-gradient(ellipse 60% 40% at 15% 0%,rgba(192,57,43,0.04) 0%,transparent 60%),radial-gradient(ellipse 50% 60% at 85% 100%,rgba(201,168,76,0.05) 0%,transparent 60%);
        pointer-events:none;
        z-index:0
    
    }

    #sidebar {
        
        position:fixed;
        top:0;
        left:0;
        height:100vh;
        width:var(--sidebar-w);
        background:var(--surface);
        border-right:1px solid var(--border);
        display:flex;
        flex-direction:column;
        z-index:100;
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

    /* ══════════════════════════════════════════════════════════════════════════
    MAIN CONTENT
    ══════════════════════════════════════════════════════════════════════════ */

    #mainContent {
        
        margin-left:var(--sidebar-w);
        flex:1;
        min-width:0;
        position:relative;
        z-index:1;
        display:flex;
        flex-direction:column;
        background:
            radial-gradient(560px 440px at 10% 12%,rgba(201,168,76,.13),transparent 70%),
            radial-gradient(600px 480px at 94% 38%,rgba(106,170,82,.07),transparent 70%),
            radial-gradient(640px 500px at 40% 96%,rgba(192,57,43,.09),transparent 70%)
    
    }

    .topbar {
        
        position:sticky;
        top:0;
        z-index:100;
        background:rgba(11,11,9,.55);
        -webkit-backdrop-filter:blur(20px);
        backdrop-filter:blur(20px);
        border-bottom:1px solid rgba(255,255,255,.07);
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
        color:var(--cream)
    
    }

    .topbar-right {
        
        display:flex;
        align-items:center;
        gap:18px
    
    }

    .topbar-user {
        
        font-size:12.5px;
        color:var(--muted)
    
    }

    .topbar-user span {
        
        color:var(--gold);
        font-weight:500
    
    }

    .live-pill {
        
        display:inline-flex;
        align-items:center;
        gap:8px;
        padding:5px 12px;
        border-radius:20px;
        font-size:10px;
        font-weight:500;
        letter-spacing:.14em;
        text-transform:uppercase;
        color:var(--green-lt);
        border:1px solid rgba(106,170,82,.3);
        background:rgba(106,170,82,.08)
    
    }

    .live-pill::before {
        
        content:'';
        width:6px;
        height:6px;
        border-radius:50%;
        background:var(--green-lt);
        animation:livePulse 2s ease-in-out infinite
    
    }

    .live-pill.off {
        
        color:var(--muted);
        border-color:rgba(255,255,255,.1);
        background:rgba(255,255,255,.03)
    
    }

    .live-pill.off::before {
        
        background:var(--muted);
        animation:none
    
    }

    @keyframes livePulse {
        
        50% {
            
            opacity:.3;
            transform:scale(.7)
        
        }
    
    }

    .page-body {
        
        padding:28px 32px 60px;
        display:flex;
        flex-direction:column;
        gap:22px;
        max-width:1400px
    
    }

    /* Banner kapag may bagong umorder */
    .new-banner {
        
        display:none;
        align-items:center;
        justify-content:space-between;
        gap:14px;
        padding:12px 18px;
        border-radius:12px;
        border:1px solid rgba(201,168,76,.4);
        background:linear-gradient(100deg,rgba(201,168,76,.2),rgba(255,255,255,.03) 70%);
        font-size:13.5px;
        color:var(--cream);
        animation:bxRise .6s var(--ease)
    
    }

    .new-banner.show {
        
        display:flex
    
    }

    .new-banner button {
        
        padding:7px 16px;
        border-radius:20px;
        border:1px solid rgba(201,168,76,.5);
        background:rgba(201,168,76,.18);
        color:#e0c377;
        font:500 11.5px 'Jost',sans-serif;
        letter-spacing:.08em;
        text-transform:uppercase;
        cursor:pointer;
        transition:background .2s
    
    }

    .new-banner button:hover {
        
        background:rgba(201,168,76,.32)
    
    }

    @keyframes bxRise {
        
        from {
            
            opacity:0;
            transform:translateY(10px)
        
        }
    
    }

    /* ── Stat cards ── */
    .stat-row {
        
        display:grid;
        grid-template-columns:repeat(6,minmax(0,1fr));
        gap:14px
    
    }

    .stat-card {
        
        --sc:var(--gold);
        height:124px;
        display:flex;
        flex-direction:column;
        justify-content:space-between;
        padding:16px 18px;
        position:relative;
        overflow:hidden;
        background:rgba(255,255,255,.045);
        border:1px solid rgba(255,255,255,.10);
        border-radius:16px;
        box-shadow:0 14px 34px rgba(0,0,0,.26),inset 0 1px 0 rgba(255,255,255,.08);
        -webkit-backdrop-filter:blur(18px) saturate(140%);
        backdrop-filter:blur(18px) saturate(140%);
        transition:transform .3s var(--ease),border-color .3s,background .3s
    
    }

    .stat-card:hover {
        
        transform:translateY(-3px);
        background:rgba(255,255,255,.065);
        border-color:color-mix(in srgb,var(--sc) 45%,transparent)
    
    }

    .stat-card.pending {
        
        --sc:var(--amber)
    
    }

    .stat-card.preparing {
        
        --sc:var(--blue)
    
    }

    .stat-card.ready {
        
        --sc:var(--gold)
    
    }

    .stat-card.completed {
        
        --sc:var(--green-lt)
    
    }

    .stat-card.cancelled {
        
        --sc:#e05a5a
    
    }

    .stat-card.sales {
        
        --sc:var(--gold)
    
    }

    .stat-card.flash {
        
        animation:statFlash 1.2s var(--ease)
    
    }

    @keyframes statFlash {
        
        30% {
            
            box-shadow:0 0 0 1px var(--sc),0 0 32px color-mix(in srgb,var(--sc) 40%,transparent)
        
        }
    
    }

    .stat-label {
        
        display:flex;
        align-items:center;
        gap:8px;
        font-size:10px;
        letter-spacing:0.14em;
        text-transform:uppercase;
        color:#a6a390;
        white-space:nowrap
    
    }

    .stat-label::before {
        
        content:'';
        flex:none;
        width:6px;
        height:6px;
        border-radius:50%;
        background:var(--sc)
    
    }

    .stat-value {
        
        font-family:'Cormorant Garamond',serif;
        font-size:34px;
        font-weight:700;
        line-height:1;
        color:var(--sc);
        white-space:nowrap;
        overflow:hidden;
        text-overflow:ellipsis;
        font-variant-numeric:lining-nums tabular-nums
    
    }

    .stat-sub {
        
        font-size:11px;
        color:#7f7f6b;
        white-space:nowrap;
        overflow:hidden;
        text-overflow:ellipsis
    
    }

    /* ── Toolbar / filters ── */
    .toolbar {
        
        background:linear-gradient(145deg,rgba(255,255,255,.07),rgba(255,255,255,.02));
        border:1px solid rgba(255,255,255,.10);
        border-radius:16px;
        padding:14px 18px;
        display:flex;
        align-items:center;
        gap:12px;
        flex-wrap:wrap;
        -webkit-backdrop-filter:blur(18px);
        backdrop-filter:blur(18px)
    
    }

    .search-box {
        
        position:relative;
        flex:1 1 240px;
        min-width:200px
    
    }

    .search-box svg {
        
        position:absolute;
        left:13px;
        top:50%;
        transform:translateY(-50%);
        color:var(--muted);
        pointer-events:none
    
    }

    .search-box .filter-input {
        
        width:100%;
        padding-left:38px
    
    }

    .filter-input {
        
        background:rgba(255,255,255,.04);
        border:1px solid rgba(255,255,255,.1);
        border-radius:10px;
        color:var(--cream);
        font-family:'Jost',sans-serif;
        font-size:13px;
        padding:9px 13px;
        outline:none;
        transition:border-color .2s,background .2s;
        color-scheme:dark
    
    }

    .filter-input:focus {
        
        border-color:rgba(201,168,76,.55);
        background:rgba(201,168,76,.05)
    
    }

    .filter-input option {
        
        background:#1a1a16;
        color:var(--cream)
    
    }

    .filter-btn {
        
        display:inline-flex;
        align-items:center;
        gap:6px;
        padding:9px 20px;
        background:rgba(201,168,76,.18);
        border:1px solid rgba(201,168,76,.5);
        border-radius:10px;
        font-family:'Jost',sans-serif;
        font-size:12px;
        font-weight:500;
        letter-spacing:0.08em;
        text-transform:uppercase;
        color:#e0c377;
        cursor:pointer;
        transition:background .2s
    
    }

    .filter-btn:hover {
        
        background:rgba(201,168,76,.3)
    
    }

    .filter-clear {
        
        font-size:11.5px;
        color:var(--muted);
        text-decoration:underline;
        transition:color .2s
    
    }

    .filter-clear:hover {
        
        color:var(--gold)
    
    }

    .quick-chip {
        
        padding:8px 14px;
        border-radius:20px;
        font-size:11.5px;
        text-decoration:none;
        color:#a6a390;
        border:1px solid rgba(255,255,255,.1);
        background:rgba(255,255,255,.03);
        transition:all .2s
    
    }

    .quick-chip:hover,
    .quick-chip.on {
        
        color:#e0c377;
        border-color:rgba(201,168,76,.5);
        background:rgba(201,168,76,.12)
    
    }

    /* ── Status tabs ── */
    .tabs {
        
        display:flex;
        gap:2px;
        padding:4px;
        width:max-content;
        max-width:100%;
        overflow-x:auto;
        background:rgba(255,255,255,.04);
        border:1px solid rgba(255,255,255,.08);
        border-radius:26px;
        -webkit-backdrop-filter:blur(12px);
        backdrop-filter:blur(12px)
    
    }

    .tab {
        
        display:inline-flex;
        align-items:center;
        gap:8px;
        padding:8px 16px;
        border-radius:22px;
        border:1px solid transparent;
        font-size:12.5px;
        text-decoration:none;
        color:#a6a390;
        white-space:nowrap;
        transition:background .2s,color .2s
    
    }

    .tab:hover:not(.on) {
        
        color:var(--text)
    
    }

    .tab.on {
        
        background:rgba(201,168,76,.2);
        border-color:rgba(201,168,76,.5);
        color:#e0c377;
        box-shadow:0 4px 14px rgba(201,168,76,.15)
    
    }

    .tab b {
        
        font-weight:500;
        font-size:10.5px;
        padding:1px 7px;
        border-radius:10px;
        background:rgba(255,255,255,.07);
        font-variant-numeric:tabular-nums
    
    }

    .tab.on b {
        
        background:rgba(201,168,76,.25)
    
    }

    /* ── Table ── */
    .section-hd {
        
        display:flex;
        align-items:center;
        gap:12px;
        margin-bottom:14px
    
    }

    .section-hd-line {
        
        flex:1;
        height:1px;
        background:linear-gradient(90deg,var(--border),transparent)
    
    }

    .section-title {
        
        font-family:'Cormorant Garamond',serif;
        font-size:20px;
        font-weight:600;
        color:var(--cream)
    
    }

    .section-count {
        
        font-size:11px;
        letter-spacing:.1em;
        text-transform:uppercase;
        color:var(--muted)
    
    }

    .table-card {
        
        background:linear-gradient(145deg,rgba(255,255,255,.07),rgba(255,255,255,.02));
        border:1px solid rgba(255,255,255,.10);
        border-radius:18px;
        overflow:hidden;
        box-shadow:0 18px 40px rgba(0,0,0,.28),inset 0 1px 0 rgba(255,255,255,.07);
        -webkit-backdrop-filter:blur(18px);
        backdrop-filter:blur(18px)
    
    }

    .table-scroll {
        
        overflow-x:auto
    
    }

    table {
        
        width:100%;
        border-collapse:collapse
    
    }

    thead th {
        
        font-size:10px;
        letter-spacing:0.14em;
        text-transform:uppercase;
        color:#a6a390;
        padding:13px 16px;
        text-align:left;
        border-bottom:1px solid rgba(255,255,255,.08);
        font-weight:500;
        white-space:nowrap;
        background:rgba(255,255,255,.02)
    
    }

    tbody td {
        
        padding:13px 16px;
        font-size:13px;
        border-bottom:1px solid rgba(255,255,255,.06);
        vertical-align:middle
    
    }

    tbody tr {
        
        transition:background .15s
    
    }

    tbody tr:last-child td {
        
        border-bottom:none
    
    }

    tbody tr:hover {
        
        background:rgba(255,255,255,.04)
    
    }

    .empty-row td {
        
        text-align:center;
        color:var(--muted);
        padding:48px 16px;
        font-size:13px
    
    }

    .oid {
        
        font-weight:500;
        letter-spacing:.04em;
        color:#e0c377;
        white-space:nowrap
    
    }

    .cust {
        
        display:flex;
        align-items:center;
        gap:11px
    
    }

    .avatar {
        
        width:32px;
        height:32px;
        flex:none;
        display:grid;
        place-items:center;
        border-radius:50%;
        font:700 15px 'Cormorant Garamond',serif;
        color:var(--gold);
        border:1px solid rgba(201,168,76,.35);
        background:rgba(201,168,76,.09)
    
    }

    .cust-name {
        
        font-weight:500;
        color:var(--cream)
    
    }

    .cust-sub {
        
        margin-top:1px;
        font-size:10.5px;
        letter-spacing:.06em;
        color:var(--muted)
    
    }

    .muted {
        
        color:var(--muted)
    
    }

    .money {
        
        color:var(--gold);
        font-family:'Cormorant Garamond',serif;
        font-size:17px;
        font-weight:700;
        white-space:nowrap;
        font-variant-numeric:lining-nums tabular-nums
    
    }

    .placed {
        
        color:var(--muted);
        font-size:12px;
        white-space:nowrap
    
    }

    .branch-pill {
        
        display:inline-flex;
        padding:3px 9px;
        border-radius:20px;
        font-size:9.5px;
        font-weight:600;
        letter-spacing:0.08em;
        text-transform:uppercase
    
    }

    .branch-pill.laguna {
        
        background:rgba(74,122,58,0.12);
        color:var(--green-lt)
    
    }

    .branch-pill.manila {
        
        background:rgba(201,168,76,0.1);
        color:var(--gold)
    
    }

    .pay-pill {
        
        display:inline-flex;
        padding:3px 10px;
        border-radius:20px;
        font-size:11px;
        color:#a6a390;
        border:1px solid rgba(255,255,255,.09);
        background:rgba(255,255,255,.03)
    
    }

    .order-status {
        
        display:inline-flex;
        align-items:center;
        gap:7px;
        padding:4px 11px;
        border-radius:20px;
        font-size:10px;
        font-weight:600;
        letter-spacing:0.08em;
        text-transform:uppercase
    
    }

    .order-status::before {
        
        content:'';
        width:5px;
        height:5px;
        border-radius:50%;
        background:currentColor
    
    }

    .order-status.pending {
        
        background:var(--amber-pale);
        color:var(--amber)
    
    }

    .order-status.preparing {
        
        background:var(--blue-pale);
        color:var(--blue)
    
    }

    .order-status.ready {
        
        background:rgba(201,168,76,0.1);
        color:var(--gold)
    
    }

    .order-status.completed {
        
        background:rgba(74,122,58,0.12);
        color:var(--green-lt)
    
    }

    .order-status.cancelled {
        
        background:var(--red-pale);
        color:#e05a5a
    
    }

    .row-actions {
        
        display:flex;
        align-items:center;
        justify-content:flex-end;
        gap:6px
    
    }

    .view-btn {
        
        padding:7px 14px;
        border-radius:10px;
        border:1px solid rgba(255,255,255,.1);
        background:transparent;
        color:#a6a390;
        font-family:'Jost',sans-serif;
        font-size:11.5px;
        cursor:pointer;
        transition:all 0.18s;
        white-space:nowrap
    
    }

    .view-btn:hover {
        
        border-color:rgba(201,168,76,.5);
        color:var(--gold)
    
    }

    .quick-btn {
        
        padding:7px 14px;
        border-radius:10px;
        border:1px solid rgba(106,170,82,.4);
        background:rgba(74,122,58,.15);
        color:var(--green-lt);
        font-family:'Jost',sans-serif;
        font-size:11.5px;
        font-weight:500;
        cursor:pointer;
        transition:background .2s;
        white-space:nowrap
    
    }

    .quick-btn:hover {
        
        background:rgba(74,122,58,.32)
    
    }

    .table-note {
        
        padding:12px 18px;
        font-size:11.5px;
        color:var(--muted);
        border-top:1px solid rgba(255,255,255,.06)
    
    }

    /* MODAL */

    .modal-overlay {
        
        position:fixed;
        inset:0;
        background:rgba(0,0,0,0.75);
        -webkit-backdrop-filter:blur(6px);
        backdrop-filter:blur(6px);
        z-index:400;
        display:flex;
        align-items:flex-start;
        justify-content:center;
        padding:40px 20px;
        opacity:0;
        pointer-events:none;
        transition:opacity 0.25s;
        overflow-y:auto
    
    }

    .modal-overlay.show {
        
        opacity:1;
        pointer-events:all
    
    }

    .modal {
        
        background:linear-gradient(155deg,#1b1b16,#12120f);
        border:1px solid rgba(255,255,255,.1);
        border-radius:20px;
        width:100%;
        max-width:580px;
        padding:28px;
        margin:auto;
        box-shadow:0 40px 90px rgba(0,0,0,.6),inset 0 1px 0 rgba(255,255,255,.07);
        transform:translateY(14px) scale(.98);
        transition:transform .4s var(--ease)
    
    }

    .modal-overlay.show .modal {
        
        transform:none
    
    }

    .modal-head {
        
        display:flex;
        align-items:flex-start;
        justify-content:space-between;
        gap:14px;
        margin-bottom:20px
    
    }

    .modal h3 {
        
        font-family:'Cormorant Garamond',serif;
        font-size:26px;
        color:var(--cream);
        margin-bottom:2px
    
    }

    .modal-sub {
        
        font-size:12px;
        color:var(--muted)
    
    }

    .modal-x {
        
        flex:none;
        width:32px;
        height:32px;
        display:grid;
        place-items:center;
        border-radius:50%;
        border:1px solid rgba(255,255,255,.1);
        background:transparent;
        color:var(--muted);
        font-size:18px;
        line-height:1;
        cursor:pointer;
        transition:all .2s
    
    }

    .modal-x:hover {
        
        color:var(--gold);
        border-color:rgba(201,168,76,.5)
    
    }

    .stepper {
        
        display:flex;
        align-items:center;
        gap:6px;
        margin-bottom:22px
    
    }

    .step {
        
        flex:1;
        text-align:center;
        padding:9px 4px;
        border-radius:10px;
        font-size:10.5px;
        font-weight:600;
        letter-spacing:0.06em;
        text-transform:uppercase;
        background:rgba(255,255,255,.03);
        color:var(--muted);
        border:1px solid rgba(255,255,255,.08)
    
    }

    .step.done {
        
        background:rgba(74,122,58,0.15);
        color:var(--green-lt);
        border-color:rgba(74,122,58,0.4)
    
    }

    .step.current {
        
        background:rgba(201,168,76,0.15);
        color:var(--gold);
        border-color:var(--gold);
        box-shadow:0 4px 16px rgba(201,168,76,.15)
    
    }

    .step.cancelled {
        
        background:rgba(192,57,43,0.15);
        color:#e05a5a;
        border-color:rgba(192,57,43,0.4)
    
    }

    .detail-row {
        
        display:grid;
        grid-template-columns:1fr 1fr;
        gap:10px;
        margin-bottom:16px
    
    }

    .detail-block {
        
        background:rgba(255,255,255,.03);
        border:1px solid rgba(255,255,255,.07);
        border-radius:12px;
        padding:12px 14px
    
    }

    .detail-label {
        
        font-size:10px;
        letter-spacing:0.12em;
        text-transform:uppercase;
        color:var(--muted);
        margin-bottom:4px
    
    }

    .detail-val {
        
        font-size:13.5px;
        color:var(--cream);
        font-weight:500
    
    }

    .item-list {
        
        border:1px solid rgba(255,255,255,.08);
        border-radius:12px;
        overflow:hidden;
        margin-bottom:16px
    
    }

    .item-row {
        
        display:flex;
        justify-content:space-between;
        gap:12px;
        padding:11px 14px;
        font-size:13px;
        border-bottom:1px solid rgba(255,255,255,.06)
    
    }

    .item-row:last-child {
        
        border-bottom:none
    
    }

    .item-row.total {
        
        background:rgba(201,168,76,.06);
        font-weight:600
    
    }

    .item-row .name {
        
        color:var(--text)
    
    }

    .item-row .qty {
        
        color:var(--muted);
        margin-left:6px
    
    }

    .item-row .price {
        
        color:var(--gold);
        font-family:'Cormorant Garamond',serif;
        font-size:16px;
        font-weight:700;
        white-space:nowrap
    
    }

    .modal-actions {
        
        display:flex;
        gap:8px;
        flex-wrap:wrap;
        margin-top:6px
    
    }

    .btn {
        
        display:inline-flex;
        align-items:center;
        gap:6px;
        padding:10px 20px;
        border-radius:10px;
        font-family:'Jost',sans-serif;
        font-size:12.5px;
        font-weight:500;
        letter-spacing:0.06em;
        text-transform:uppercase;
        cursor:pointer;
        border:none;
        transition:all .2s
    
    }

    .btn-green {
        
        background:var(--green);
        color:#fff
    
    }

    .btn-green:hover {
        
        background:var(--green-lt)
    
    }

    .btn-muted {
        
        background:transparent;
        border:1px solid rgba(255,255,255,.12);
        color:#a6a390
    
    }

    .btn-muted:hover {
        
        border-color:rgba(201,168,76,.5);
        color:var(--gold)
    
    }

    .btn-red {
        
        background:var(--red-pale);
        border:1px solid rgba(192,57,43,0.4);
        color:#e05a5a
    
    }

    .btn-red:hover {
        
        background:rgba(192,57,43,0.2)
    
    }

    .btn:disabled {
        
        opacity:.5;
        cursor:wait
    
    }

    .modal-footer {
        
        display:flex;
        justify-content:space-between;
        align-items:center;
        gap:10px;
        flex-wrap:wrap;
        margin-top:20px
    
    }

    #toast {
        
        position:fixed;
        bottom:28px;
        right:28px;
        z-index:999;
        background:rgba(26,26,22,.95);
        -webkit-backdrop-filter:blur(14px);
        backdrop-filter:blur(14px);
        border:1px solid var(--green);
        border-radius:12px;
        padding:13px 20px;
        font-size:13.5px;
        color:var(--cream);
        transform:translateY(16px);
        opacity:0;
        transition:all 0.3s;
        pointer-events:none;
        max-width:340px;
        box-shadow:0 18px 40px rgba(0,0,0,.4)
    
    }

    #toast.show {
        
        transform:translateY(0);
        opacity:1
    
    }

    #toast.error {
        
        border-color:var(--red)
    
    }

    #toast.info {
        
        border-color:var(--gold)
    
    }

    @media(max-width:1280px) {
        
        .stat-row {
            
            grid-template-columns:repeat(3,1fr)
        
        }
    
    }

    @media(max-width:768px) {
        
        .topbar {
            
            padding:0 16px
        
        }

        .topbar-user {
            
            display:none
        
        }

        .page-body {
            
            padding:20px 16px 48px
        
        }

        .stat-row {
            
            grid-template-columns:1fr 1fr
        
        }

        .stat-value {
            
            font-size:30px
        
        }

        .detail-row {
            
            grid-template-columns:1fr
        
        }
    
    }

    /* Sa phone: card style ang bawat order, hindi table */
    @media(max-width:700px) {
        
        .table-card thead {
            
            display:none
        
        }

        .table-card table,
        .table-card tbody,
        .table-card tr,
        .table-card td {
            
            display:block;
            width:100%
        
        }

        .table-card tbody tr {
            
            padding:14px 16px;
            border-bottom:1px solid rgba(255,255,255,.07)
        
        }

        .table-card tbody tr:last-child {
            
            border-bottom:none
        
        }

        .table-card tbody td {
            
            display:flex;
            justify-content:space-between;
            align-items:center;
            gap:14px;
            padding:6px 0;
            border:none;
            text-align:right
        
        }

        .table-card tbody td::before {
            
            content:attr(data-label);
            flex:none;
            font-size:10px;
            letter-spacing:.12em;
            text-transform:uppercase;
            color:var(--muted)
        
        }

        .table-card tbody td.act::before {
            
            display:none
        
        }

        .table-card .row-actions {
            
            width:100%;
            justify-content:stretch
        
        }

        .table-card .row-actions button {
            
            flex:1
        
        }

        .table-card .empty-row td {
            
            display:block;
            text-align:center
        
        }

        .table-card .empty-row td::before {
            
            display:none
        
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
</head>
<body>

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
        <div><div class="topbar-sub">Admin Panel</div><div class="topbar-title">Orders & Sales</div></div>
        <div class="topbar-right">
            <span class="live-pill" id="livePill">Live</span>
            <div class="topbar-user">Logged in as <span><?= htmlspecialchars($_SESSION['admin']['username']) ?></span></div>
        </div>
    </div>

    <div class="page-body">

        <!-- BAGONG ORDER BANNER -->
        <div class="new-banner" id="newBanner">
            <span id="newBannerText">May bagong order.</span>
            <button type="button" onclick="location.reload()">Refresh</button>
        </div>

        <!-- STATS -->
        <div class="stat-row">
            <div class="stat-card pending"><div class="stat-label">Pending</div><div class="stat-value" data-stat="pending"><?= $stats['pending'] ?></div><div class="stat-sub">Waiting to be accepted</div></div>
            <div class="stat-card preparing"><div class="stat-label">Preparing</div><div class="stat-value" data-stat="preparing"><?= $stats['preparing'] ?></div><div class="stat-sub">Being made right now</div></div>
            <div class="stat-card ready"><div class="stat-label">Ready</div><div class="stat-value" data-stat="ready"><?= $stats['ready'] ?></div><div class="stat-sub">For pickup / delivery</div></div>
            <div class="stat-card completed"><div class="stat-label">Completed</div><div class="stat-value" data-stat="completed"><?= $stats['completed'] ?></div><div class="stat-sub">Today</div></div>
            <div class="stat-card cancelled"><div class="stat-label">Cancelled</div><div class="stat-value" data-stat="cancelled"><?= $stats['cancelled'] ?></div><div class="stat-sub">Today</div></div>
            <div class="stat-card sales"><div class="stat-label">Sales Today</div><div class="stat-value" data-stat="sales"><?= fmtPeso($stats['sales']) ?></div><div class="stat-sub" id="salesSub"><?= $stats['sales_orders'] ?> order(s) · avg <?= fmtPeso($avgOrder) ?></div></div>
        </div>

        <!-- FILTERS -->
        <form method="GET" action="admin-orders.php" class="toolbar">
            <input type="hidden" name="status" value="<?= htmlspecialchars($fStatus) ?>">
            <div class="search-box">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
                <input type="text" name="q" class="filter-input" placeholder="Search order # or customer" value="<?= htmlspecialchars($fQ) ?>">
            </div>
            <select name="branch" class="filter-input" onchange="this.form.submit()">
                <option value="">All branches</option>
                <option value="laguna" <?= $fBranch==='laguna'?'selected':'' ?>>Laguna</option>
                <option value="manila" <?= $fBranch==='manila'?'selected':'' ?>>Manila</option>
            </select>
            <input type="date" name="date" class="filter-input" value="<?= htmlspecialchars($fDate) ?>" onchange="this.form.submit()">
            <a href="<?= htmlspecialchars(ordUrl($base, ['date' => $todayDb])) ?>" class="quick-chip <?= $fDate === $todayDb ? 'on' : '' ?>">Today</a>
            <button type="submit" class="filter-btn">Search</button>
            <?php if ($fBranch || $fStatus || $fDate || $fQ !== ''): ?><a href="admin-orders.php" class="filter-clear">Clear filters</a><?php endif; ?>
        </form>

        <!-- STATUS TABS -->
        <div class="tabs">
            <a href="<?= htmlspecialchars(ordUrl($base, ['status' => ''])) ?>" class="tab <?= $fStatus === '' ? 'on' : '' ?>">All <b><?= $tabAll ?></b></a>
            <?php foreach ($allStatuses as $sv => $sl): ?>
            <a href="<?= htmlspecialchars(ordUrl($base, ['status' => $sv])) ?>" class="tab <?= $fStatus === $sv ? 'on' : '' ?>"><?= $sl ?> <b><?= $tabCounts[$sv] ?></b></a>
            <?php endforeach; ?>
        </div>

        <!-- ORDERS TABLE -->
        <div>
            <div class="section-hd"><div class="section-title">Orders</div><div class="section-count"><?= count($orders) ?> shown</div><div class="section-hd-line"></div></div>
            <div class="table-card">
                <div class="table-scroll">
                    <table>
                        <thead><tr><th>Order #</th><th>Customer</th><th>Branch</th><th>Items</th><th>Total</th><th>Payment</th><th>Status</th><th>Placed</th><th></th></tr></thead>
                        <tbody>
                        <?php if (empty($orders)): ?>
                            <tr class="empty-row"><td colspan="9">No orders found for these filters.</td></tr>
                        <?php else: foreach ($orders as $o):
                            $custName = $o['customer'] ?? 'Guest';
                        ?>
                            <tr>
                                <td data-label="Order"><span class="oid">#ORD-<?= str_pad($o['id'], 4, '0', STR_PAD_LEFT) ?></span></td>
                                <td data-label="Customer">
                                    <div class="cust">
                                        <span class="avatar"><?= htmlspecialchars(mb_strtoupper(mb_substr($custName, 0, 1))) ?></span>
                                        <div>
                                            <div class="cust-name"><?= htmlspecialchars($custName) ?></div>
                                            <?php if ($o['_svc']): ?><div class="cust-sub"><?= htmlspecialchars($o['_svc']) ?></div><?php endif; ?>
                                        </div>
                                    </div>
                                </td>
                                <td data-label="Branch"><span class="branch-pill <?= $o['_br'] ?>"><?= ucfirst($o['_br']) ?></span></td>
                                <td data-label="Items" class="muted"><?= (int)$o['item_count'] ?> item(s)</td>
                                <td data-label="Total"><span class="money"><?= fmtPeso($o['_total']) ?></span></td>
                                <td data-label="Payment"><span class="pay-pill"><?= htmlspecialchars($o['_pay']) ?></span></td>
                                <td data-label="Status"><span class="order-status <?= $o['_st'] ?>"><?= $allStatuses[$o['_st']] ?></span></td>
                                <td data-label="Placed" class="placed"><?= $o['_day'] ?></td>
                                <td data-label="" class="act">
                                    <div class="row-actions">
                                        <?php if ($o['_next']): ?><button type="button" class="quick-btn" title="Mark as <?= $statusFlow[$o['_next']] ?>" onclick="quickAdvance(<?= (int)$o['id'] ?>)"><?= $statusFlow[$o['_next']] ?> →</button><?php endif; ?>
                                        <button type="button" class="view-btn" onclick="openOrder(<?= (int)$o['id'] ?>)">View</button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($limitHit): ?><div class="table-note">Ipinapakita ang pinakabagong 150 orders. Gamitin ang filters para mas paliitin ang resulta.</div><?php endif; ?>
            </div>
        </div>

    </div>
</div>

<!-- ORDER DETAIL MODAL -->
<div class="modal-overlay" id="orderModal" onclick="if(event.target===this)closeOrder()">
    <div class="modal">
        <div class="modal-head">
            <div>
                <h3 id="modalOrderTitle">Order #—</h3>
                <div class="modal-sub" id="modalOrderSub">—</div>
            </div>
            <button type="button" class="modal-x" onclick="closeOrder()" aria-label="Close">&times;</button>
        </div>

        <div class="stepper" id="stepper"></div>

        <div class="detail-row">
            <div class="detail-block"><div class="detail-label">Customer</div><div class="detail-val" id="detCustomer">—</div></div>
            <div class="detail-block"><div class="detail-label">Branch</div><div class="detail-val" id="detBranch">—</div></div>
            <div class="detail-block"><div class="detail-label">Payment Method</div><div class="detail-val" id="detPayment">—</div></div>
            <div class="detail-block"><div class="detail-label">Service Type</div><div class="detail-val" id="detService">—</div></div>
        </div>

        <div class="item-list" id="itemList"></div>

        <div class="modal-footer">
            <div class="modal-actions">
                <button class="btn btn-red" id="cancelBtn" onclick="advanceStatus('cancelled')">Cancel Order</button>
            </div>
            <div class="modal-actions">
                <button class="btn btn-muted" onclick="closeOrder()">Close</button>
                <button class="btn btn-green" id="advanceBtn" onclick="advanceNext()">Advance Status</button>
            </div>
        </div>
    </div>
</div>

<div id="toast"></div>

<script>

    document.querySelectorAll('.nav-toggle').forEach(btn => {

        btn.addEventListener('click', () => {

            const group = btn.closest('.nav-group');
            const isOpen = group.classList.toggle('open');
            
            btn.setAttribute('aria-expanded', isOpen);

        });

    });

    const ORDERS = <?= json_encode($ordersJs, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?>;
    const FLOW = ['pending', 'preparing', 'ready', 'completed'];
    const FLOW_LABELS = { pending: 'Pending', preparing: 'Preparing', ready: 'Ready', completed: 'Completed' };

    let currentOrder = { id: null, status: null };
    let latestId = <?= (int)$stats['latest_id'] ?>;
    let lastPending = <?= (int)$stats['pending'] ?>;

    function esc(s) {

        return String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    }

    function peso(n) {

        n = Number(n) || 0;

        return '₱' + n.toLocaleString('en-US', { minimumFractionDigits: Number.isInteger(n) ? 0 : 2, maximumFractionDigits: 2 });

    }

    function openOrder(id) {

        const order = ORDERS[id];

        if (!order) 
            
            return;
        
        currentOrder = { id: id, status: order.status };
        
        document.getElementById('modalOrderTitle').textContent = 'Order #ORD-' + String(id).padStart(4, '0');
        document.getElementById('modalOrderSub').textContent = 'Placed ' + order.placed;
        document.getElementById('detCustomer').textContent = order.customer || 'Guest';
        document.getElementById('detBranch').textContent = order.branch;
        document.getElementById('detPayment').textContent = order.payment;
        document.getElementById('detService').textContent = order.service || '—';

        const list = document.getElementById('itemList');

        let html = '';
        let total = 0;
        
        (order.items || []).forEach(it => {
            
            const lineTotal = it.quantity * it.price;

            total += lineTotal;
            html += `<div class="item-row"><span class="name">${esc(it.name)}<span class="qty">× ${it.quantity}</span></span><span class="price">${peso(lineTotal)}</span></div>`;

        });

        // Kung walang price na na-save sa items, gamitin ang total ng mismong order
        if (total <= 0) 
            
            total = order.total;

        if (html) 
            
            html += `<div class="item-row total"><span class="name">Total</span><span class="price">${peso(total)}</span></div>`;

        list.innerHTML = html || '<div class="item-row"><span class="name">No items recorded.</span></div>';

        renderStepper(order.status);

        document.getElementById('orderModal').classList.add('show');

    }

    function closeOrder() { 
        
        document.getElementById('orderModal').classList.remove('show'); 
    
    }

    function renderStepper(status) {

        const stepper = document.getElementById('stepper');
        const advanceBtn = document.getElementById('advanceBtn');
        const cancelBtn = document.getElementById('cancelBtn');
        
        stepper.innerHTML = '';
        
        const idx = FLOW.indexOf(status);
        
        if (status === 'cancelled') {
            
            stepper.innerHTML = '<div class="step cancelled">Cancelled</div>';
            
            advanceBtn.style.display = 'none';
            cancelBtn.style.display = 'none';
            
            return;
        
        }

        FLOW.forEach((s, i) => {
            
            const cls = i < idx ? 'done' : (i === idx ? 'current' : '');

            stepper.innerHTML += `<div class="step ${cls}">${FLOW_LABELS[s]}</div>`;

        });

        if (status === 'completed') {
            
            advanceBtn.style.display = 'none';
            cancelBtn.style.display = 'none';
        
        } else {

            advanceBtn.style.display = '';
            cancelBtn.style.display = '';
            
            advanceBtn.textContent = 'Mark as ' + FLOW_LABELS[FLOW[idx + 1]];

        }

    }

    function advanceNext() {

        const idx = FLOW.indexOf(currentOrder.status);
        const next = FLOW[idx + 1];
        
        if (!next) 
            
            return;
        
        updateStatus(next);
    
    }

    // Isang click lang sa table: ilipat agad sa susunod na status
    function quickAdvance(id) {

        const order = ORDERS[id];

        if (!order) 
            
            return;

        const next = FLOW[FLOW.indexOf(order.status) + 1];

        if (!next) 
            
            return;

        currentOrder = { id: id, status: order.status };
        
        updateStatus(next);

    }

    function advanceStatus(status) {

        if (status === 'cancelled' && !confirm('Cancel this order? This cannot be undone.')) 
            
            return;
        
        updateStatus(status);
    
    }

    function updateStatus(status) {

        const fd = new FormData();

        document.querySelectorAll('.btn, .quick-btn').forEach(b => b.disabled = true);
        
        fd.append('action', 'update_status');
        fd.append('order_id', currentOrder.id);
        fd.append('status', status);
        
        fetch('order_handler.php', { method: 'POST', body: fd })
            
            .then(r => r.json())
            .then(data => {

                if (data.success) {
                    
                    showToast(data.message);
                    
                    currentOrder.status = status;
                    
                    if (document.getElementById('orderModal').classList.contains('show')) 
                        
                        renderStepper(status);

                    setTimeout(() => location.reload(), 900);
                
                } else {
                    
                    document.querySelectorAll('.btn, .quick-btn').forEach(b => b.disabled = false);
                    showToast(data.message || 'Failed to update order.', 'error');
                
                }

            })

            .catch(() => {

                document.querySelectorAll('.btn, .quick-btn').forEach(b => b.disabled = false);
                showToast('Network error.', 'error');

            });
    
    }

    let toastTimer;

    function showToast(msg, type) {
        
        const t = document.getElementById('toast');
        
        t.textContent = msg;
        t.className = (type === true ? 'error' : (type || '')) + ' show';
        
        clearTimeout(toastTimer); 
        
        toastTimer = setTimeout(() => t.className = '', 3000);

    }

    // ── LIVE STATS: kinukuha ang bilang mula sa orders table tuwing 15 segundo ──
    function flash(el) {

        const card = el.closest('.stat-card');

        card.classList.remove('flash');

        void card.offsetWidth;

        card.classList.add('flash');

    }

    function applyStats(d) {

        ['pending', 'preparing', 'ready', 'completed', 'cancelled'].forEach(k => {

            const el = document.querySelector('[data-stat="' + k + '"]');

            if (el && el.textContent !== String(d[k])) {

                el.textContent = d[k];
                flash(el);

            }

        });

        const sales = document.querySelector('[data-stat="sales"]');
        const salesText = peso(d.sales);

        if (sales && sales.textContent !== salesText) {

            sales.textContent = salesText;
            flash(sales);

        }

        const avg = d.sales_orders > 0 ? d.sales / d.sales_orders : 0;

        document.getElementById('salesSub').textContent = d.sales_orders + ' order(s) · avg ' + peso(avg);

    }

    function pollLive() {

        if (document.hidden) 
            
            return;

        fetch('admin-orders.php?live=1', { cache: 'no-store', credentials: 'same-origin' })

            .then(r => r.json())
            .then(d => {

                if (!d || !d.ok) 
                    
                    return;

                document.getElementById('livePill').classList.remove('off');

                applyStats(d);

                if (d.latest_id > latestId || d.pending > lastPending) {

                    const n = Math.max(1, d.pending - lastPending);

                    document.getElementById('newBannerText').textContent = 'May bagong order na pumasok. I-refresh para makita sa listahan.';
                    document.getElementById('newBanner').classList.add('show');

                    showToast('New order received', 'info');

                }

                latestId = Math.max(latestId, d.latest_id);
                lastPending = d.pending;

            })

            .catch(() => document.getElementById('livePill').classList.add('off'));

    }

    setInterval(pollLive, 15000);

    document.addEventListener('visibilitychange', () => { 
        
        if (!document.hidden) 
            
            pollLive(); 
            
    });

    document.addEventListener('keydown', e => { 
        
        if (e.key === 'Escape') 
        
            closeOrder(); 
            
    });
    
</script>
</body>
</html>