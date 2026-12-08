<?php

    include 'admin-config.php';
    requireAdmin();

    // Identify the current page and the logged-in administrator's role.
    $currentPage = basename($_SERVER['PHP_SELF']);
    $isOwner  = ($_SESSION['admin']['role'] ?? '') === 'owner';
    $ordOpen  = in_array($currentPage, ['admin-orders.php', 'admin-delivery.php']);
    $invOpen  = in_array($currentPage, ['admin-inventory.php', 'admin-products.php']);
    $attOpen  = in_array($currentPage, ['admin-attendance.php', 'admin-leave-overtime.php']);

    // Prepare notification badge counts for pending requests.
    $pendingCount = 0;

    if ($isOwner) {

        try {

            $pendingCount += (int)$conn->query("SELECT COUNT(*) c FROM leave_requests WHERE status='pending'")->fetch_assoc()['c'];
            $pendingCount += (int)$conn->query("SELECT COUNT(*) c FROM overtime_requests WHERE status='pending'")->fetch_assoc()['c'];

        } catch (Throwable $e) { 
            
            $pendingCount = 0; 
            
        }

    }

// Count pending delivery orders for the navigation badge.
// Pending delivery orders (badge for Orders & Sales)
    $dlvPendingCount = 0;

    try {

        $dlvPendingCount = (int)$conn->query("SELECT COUNT(*) c FROM orders WHERE service_type='delivery' AND status='pending'")->fetch_assoc()['c'];
    
    } catch (Throwable $e) { 
        
        $dlvPendingCount = 0; 
        
    }

// Count paid payroll records that the employee has not confirmed receiving.
// Paid salaries not yet confirmed (badge for non-owners)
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

// Set the available analytics date ranges.
// ── PERIODS ────────────────────────────────────────────────────────────────
    $periods = [
        
        'today' => 'Today', 
        '7d' => 'Last 7 days', 
        '30d' => 'Last 30 days', 
        'month' => 'This month'
        
    ];

    $range = (isset($_GET['range']) && is_string($_GET['range']) && isset($periods[$_GET['range']])) ? $_GET['range'] : 'month';

    // Run a query and return all rows as associative arrays.
    function fetchRows($conn, $sql) {

        $res = $conn->query($sql);

        if (!$res) 
            
            throw new RuntimeException('Query failed: ' . $conn->error);

        return $res->fetch_all(MYSQLI_ASSOC);

    }

/**
 * All dashboard numbers for one period, compared with the previous period
 * up to the same point in time (e.g. month-to-date vs last month-to-date).
 */
    // Build dashboard statistics for the selected period and its comparison period.
    function analyticsData($conn, $range) {

    // Use the database time to keep analytics dates consistent with order timestamps.
    // Use the database clock so the ranges match orders.created_at
        $now = new DateTime(fetchRows($conn, 'SELECT NOW() AS n')[0]['n']);
        $today = (clone $now)->setTime(0, 0);

        if ($range === 'today')   { 
            
            $start = clone $today; 
            $prevStart = (clone $start)->modify('-1 day'); 
            $compare = 'yesterday at this time'; 
            
        }

        elseif ($range === '7d')  { 
            
            $start = (clone $today)->modify('-6 days'); 
            $prevStart = (clone $start)->modify('-7 days'); 
            $compare = 'the previous 7 days'; 
            
        }

        elseif ($range === '30d') { 
            
            $start = (clone $today)->modify('-29 days'); 
            $prevStart = (clone $start)->modify('-30 days'); 
            $compare = 'the previous 30 days'; 
            
        }

        else { 
            
            $start = (clone $today)->modify('first day of this month'); 
            $prevStart = (clone $start)->modify('-1 month'); 
            $compare = 'last month at this point'; 
            
        }

            $elapsed = $now->getTimestamp() - $start->getTimestamp();
            $prevEnd = (clone $prevStart)->modify("+$elapsed seconds");

        if ($prevEnd >= $start) 
            
            $prevEnd = (clone $start)->modify('-1 second'); // shorter previous month

            $f = 'Y-m-d H:i:s';
            $s = $start->format($f); 
            $n = $now->format($f); 
            $ps = $prevStart->format($f); 
            $pe = $prevEnd->format($f);
            $window = "((o.created_at >= '$s' AND o.created_at <= '$n') OR (o.created_at >= '$ps' AND o.created_at <= '$pe'))";

    $orders = fetchRows($conn, "

        SELECT o.id, o.branch, o.user_id, o.payment_method, o.created_at,
            COALESCE(SUM(oi.quantity * oi.price), 0) AS total
        FROM orders o LEFT JOIN order_items oi ON oi.order_id = o.id
        WHERE o.status != 'cancelled' AND $window
        GROUP BY o.id, o.branch, o.user_id, o.payment_method, o.created_at"
                
    );

    // Prepare chart labels: hourly for today, daily for longer periods.
    // Chart buckets: hours for "today", days for everything else
    $labels = [];
    
    if ($range === 'today') {

        for ($h = 0; $h <= (int)$now->format('G'); $h++) 
            
            $labels[] = date('g A', mktime($h, 0, 0, 1, 1, 2000));

    } else {

        for ($d = clone $start; $d <= $today; $d->modify('+1 day')) 
            
            $labels[] = $d->format('M j');

    }

    // Create empty chart series and summary groups for both branches and all branches.
    $zero = array_fill(0, count($labels), 0);
    $bucket = function (DateTime $t, DateTime $from) use ($range) {

        return $range === 'today' ? (int)$t->format('G') : (int)(clone $from)->diff((clone $t)->setTime(0, 0))->days;

    };

    $blank = [
        
        'sales' => 0.0, 
        'orders' => 0, 
        'customers' => []
        
    ];

    $groups = [];

    foreach (['all', 'laguna', 'manila'] as $g)

        $groups[$g] = [
            
            'cur' => $blank, 
            'prev' => $blank, 
            'series' => [
                
                'sales' => $zero, 
                'orders' => $zero, 
                'prevSales' => $zero, 
                'prevOrders' => $zero
                
            ], 'payments' => []
            
        ];

    $hours = array_fill(0, 24, 0);

    // Process each order and add its sales, order count, customers, and payment totals.
    foreach ($orders as $o) {

        $isCur = $o['created_at'] >= $s;
        $t = new DateTime($o['created_at']);
        $i = $bucket($t, $isCur ? $start : $prevStart);
        $branch = strtolower($o['branch'] ?? 'laguna');

        foreach (array_unique(['all', $branch]) as $g) {

            if (!isset($groups[$g])) 
                
                continue;

                $p = $isCur ? 'cur' : 'prev';
                $groups[$g][$p]['sales'] += (float)$o['total'];
                $groups[$g][$p]['orders']++;

            if ($o['user_id']) $groups[$g][$p]['customers'][$o['user_id']] = true;

            if ($i < count($labels)) {

                $groups[$g]['series'][$isCur ? 'sales' : 'prevSales'][$i] += (float)$o['total'];
                $groups[$g]['series'][$isCur ? 'orders' : 'prevOrders'][$i]++;

            }

            if ($isCur) {

                $m = ucfirst(strtolower($o['payment_method'] ?: 'cash'));
                $groups[$g]['payments'][$m] = ($groups[$g]['payments'][$m] ?? 0) + (float)$o['total'];

            }

        }

        if ($isCur) $hours[(int)$t->format('G')]++;

    }

    // Retrieve product sales totals for the current and previous periods.
    $items = fetchRows($conn, "

        SELECT o.branch AS sold_at, oi.product_id, p.name, p.category, p.branch,
               SUM(CASE WHEN o.created_at >= '$s' THEN oi.quantity ELSE 0 END) AS units,
               SUM(CASE WHEN o.created_at >= '$s' THEN oi.quantity * oi.price ELSE 0 END) AS revenue,
               SUM(CASE WHEN o.created_at < '$s' THEN oi.quantity * oi.price ELSE 0 END) AS prev_revenue
        FROM order_items oi
        JOIN products p ON oi.product_id = p.id
        JOIN orders o ON oi.order_id = o.id
        WHERE o.status != 'cancelled' AND $window
        GROUP BY o.branch, oi.product_id, p.name, p.category, p.branch"
        
    );

    // Prepare product rankings and best-selling products by branch.
    $products = []; 
    $best = [];

    foreach ($items as $it) {

        $id = $it['product_id'];

        if (!isset($products[$id])) 
            
            $products[$id] = [
                
                'name' => $it['name'], 
                'category' => $it['category'] ?? '', 
                'branch' => $it['branch'] ?? '', 
                'units' => 0, 
                'revenue' => 0.0, 
                'prev' => 0.0
                
            ];

        $products[$id]['units'] += (int)$it['units'];
        $products[$id]['revenue'] += (float)$it['revenue'];
        $products[$id]['prev'] += (float)$it['prev_revenue'];
        $b = strtolower($it['sold_at'] ?? 'laguna');

        if ($it['units'] > 0 && (!isset($best[$b]) || $it['revenue'] > $best[$b]['revenue']))

            $best[$b] = [
                
                'name' => $it['name'], 
                'units' => (int)$it['units'], 
                'revenue' => (float)$it['revenue']
                
            ];

    }

    $products = array_filter($products, function ($p) { 
        
        return $p['units'] > 0; 
        
    }
    
    );

    usort($products, function ($a, $b) { 
        
        return $b['revenue'] <=> $a['revenue']; 
        
    }
    
    );

    foreach ($groups as $key => &$g) {

        foreach (['cur', 'prev'] as $p) {

            $g[$p]['customers'] = count($g[$p]['customers']);
            $g[$p]['avg'] = $g[$p]['orders'] ? $g[$p]['sales'] / $g[$p]['orders'] : 0;

        }

        arsort($g['payments']);
        $g['best'] = $best[$key] ?? null;
    
    }

    unset($g);

    // Find products that have reached or fallen below their reorder level.
    $lowStock = fetchRows($conn, "SELECT id, name, stock, reorder_level, branch FROM products WHERE stock <= reorder_level ORDER BY stock ASC");

    return [

        'range' => $range,
        'compare' => $compare,
        'period' => $range === 'today' ? $now->format('M j, Y') : $start->format('M j') . ' – ' . $now->format('M j, Y'),
        'updated' => $now->format('g:i:s A'),
        'labels' => $labels,
        'groups' => $groups,
        'products' => array_slice($products, 0, 6),
        'hours' => $hours,
        'lowStock' => $lowStock,

    ];

}

// Return fresh analytics data when the page requests its live data endpoint.
// ── LIVE DATA ENDPOINT (polled by the page) ────────────────────────────────
$flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE;

// Handle background refresh requests separately from the normal page display.
if (isset($_GET['data'])) {

    session_write_close(); // do not block other pages while polling
    header('Content-Type: application/json');
    header('Cache-Control: no-store');

    try { 
        
        echo json_encode(analyticsData($conn, $range), $flags); 
        
    }

    catch (Throwable $e) { 
        
        error_log('[analytics] ' . $e->getMessage()); 
        http_response_code(500); 
        echo json_encode(['error' => true]); 
        
        
    }

    exit;

}

// Ensure the analytics-required database columns exist before loading the dashboard.
    $conn->query("ALTER TABLE orders ADD COLUMN IF NOT EXISTS status VARCHAR(50) DEFAULT 'pending'");
    $conn->query("ALTER TABLE orders ADD COLUMN IF NOT EXISTS branch VARCHAR(20) DEFAULT 'laguna'");
    $conn->query("ALTER TABLE orders ADD COLUMN IF NOT EXISTS payment_method VARCHAR(20) DEFAULT 'cash'");
    $conn->query("ALTER TABLE order_items ADD COLUMN IF NOT EXISTS price decimal(10,2) DEFAULT NULL");
    $conn->query("ALTER TABLE products ADD COLUMN IF NOT EXISTS branch VARCHAR(20) DEFAULT 'laguna'");

// Load the first set of analytics data for the initial page render.
$initial = analyticsData($conn, $range);

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Live Analytics — SIPPERÉ Café</title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,400;0,600;0,700;1,400&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
<!-- Page styling: layout, navigation, dashboard cards, charts, tables, and responsive rules. -->
<style>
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

/* Sidebar navigation dropdown styles. */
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
        transition:opacity 0.3s ease, visibility 0.35s;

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
        color:var(--cream)
    
    }

    .topbar-right {
        
        display:flex;
        align-items:center;
        gap:16px
    
    }

    .topbar-period {
        
        font-size:11px;
        letter-spacing:0.1em;
        text-transform:uppercase;
        color:var(--muted);
        padding:5px 12px;
        border:1px solid var(--border);
        border-radius:20px
    
    }

    .dash-body {
        
        padding:28px 32px 60px;
        display:flex;
        flex-direction:column;
        gap:24px;
        max-width:1300px
    
    }

/* Responsive layout for tablet and mobile screens. */
/* ══ RESPONSIVE SHELL (mobile/tablet drawer + fluid content) ══ */
    html,body {
        
        max-width:100%
    
    }

    html {
        
        overflow-x:clip
    
    }
    
    body {
        
        overflow-x:clip

    }

    .menu-btn {
        
        display:none;
        flex:0 0 auto;
        width:42px;
        height:42px;
        padding:0;
        border:1px solid var(--border);
        border-radius:8px;
        background:rgba(255,255,255,0.03);
        cursor:pointer;
        position:relative;
        -webkit-tap-highlight-color:transparent;
        transition:border-color .2s,background .2s
    
    }

    .menu-btn:hover,.menu-btn:focus-visible {
        
        border-color:#e05a5a;
        background:rgba(224,90,90,0.08);
        outline:none
    
    }

    .menu-btn span {
        
        position:absolute;
        left:11px;
        right:11px;
        height:1.5px;
        background:var(--cream);
        border-radius:2px;
        transition:transform .3s,opacity .2s,top .3s
    
    }

    .menu-btn span:nth-child(1) {
        
        top:14px
    
    }
    
    .menu-btn span:nth-child(2) {
        
        top:20px
    
    }
    
    .menu-btn span:nth-child(3) {
        
        top:26px
    
    }

    body.sb-open .menu-btn span:nth-child(1) {
            
        top:20px;
        transform:rotate(45deg)
    
    }

    body.sb-open .menu-btn span:nth-child(2) {
        
        opacity:0
    
    }

    body.sb-open .menu-btn span:nth-child(3) {
        
        top:20px;
        transform:rotate(-45deg)
    
    }
    
    .sb-close {
        
        display:none;
        margin-left:auto;
        flex:0 0 auto;
        width:32px;
        height:32px;
        border:1px solid var(--border);
        border-radius:50%;
        background:transparent;
        color:var(--muted);
        cursor:pointer;
        align-items:center;
        justify-content:center;
        font-size:13px
        
    }

    .sb-close:hover {
        
        color:var(--cream);
        border-color:#e05a5a
    
    }
    
    #sbOverlay {
        
        position:fixed;
        inset:0;
        background:rgba(0,0,0,0);
        z-index:199;
        pointer-events:none;
        transition:background .3s
    
    }

    .page-body>*,.dash-body>* {
        
        min-width:0;
        max-width:100%
    
    }
    
    .table-card {
        
        overflow-x:auto;
        -webkit-overflow-scrolling:touch
    
    }

    .section-hd {
        
        flex-wrap:wrap
    
    }

    .modal {
        
        max-height:calc(100vh - 24px);
        max-height:calc(100dvh - 24px);
        overflow-y:auto
    
    }

    .ocard-meta {
        
        grid-template-columns:repeat(auto-fit,minmax(min(190px,100%),1fr))
    
    }

    @media(max-width:1024px) {

        #sidebar {
            
            width:min(var(--sidebar-w),86vw);
            height:100vh;
            height:100dvh;
            transform:translateX(-105%);
            visibility:hidden;
            transition:transform .35s cubic-bezier(.4,0,.2,1),visibility 0s linear .35s;
            z-index:200
        
        }

        body.sb-open #sidebar {
            
            transform:none;
            visibility:visible;
            box-shadow:8px 0 40px rgba(0,0,0,.7);
            transition:transform .35s cubic-bezier(.4,0,.2,1),visibility 0s
        
        }
        
        body.sb-open {
            
            overflow:hidden
        
        }

        body.sb-open #sbOverlay {
            
            background:rgba(0,0,0,.6);
            pointer-events:all
        
        }

        #mainContent {
            
            margin-left:0
        
        }

        .menu-btn {
            
            display:block
        
        }

        .sb-close {
            
            display:flex
        
        }

        .topbar {
            
            padding:0 18px;
            gap:12px
        
        }

        .menu-btn + div {
            
            flex:1 1 auto;
            min-width:0
        
        }

        .topbar-title {
            
            white-space:nowrap;
            overflow:hidden;
            text-overflow:ellipsis
        
        }

        .topbar-user {
            
            max-width:46%;
            white-space:nowrap;
            overflow:hidden;
            text-overflow:ellipsis;
            flex:0 1 auto
        
        }

        .topbar-right {
            
            flex:0 1 auto;
            min-width:0
        
        }

        .page-body,.dash-body {
            
            padding-left:20px;
            padding-right:20px
        
        }

    }

    @media(max-width:900px) {

        .table-card>table {
            
            min-width:640px
        
        }
        
    }
    
    @media(max-width:768px) {

        .stat-row {
            
            grid-template-columns:1fr 1fr !important
        
        }

        .status-row,.admin-stat-row {
            
            grid-template-columns:1fr 1fr !important
        
        }

        .search-wrap {
            
            max-width:100%
        
        }

        .search-wrap input {
            
            width:100%
        
        }

        .toolbar-left {
            
            flex-wrap:wrap;
            width:100%
        
        }

        .toolbar-left .search-wrap {
            
            flex:1 1 100%

        }
        
        .filter-bar>* {
            
            flex:1 1 140px;
            min-width:0

        }

        .filter-bar .filter-label {
            
            flex:1 1 100%

        }

        .filter-input,.filter-bar select,.filter-bar input {
            
            width:100%

        }

        input,select,textarea {
            
            font-size:16px !important

        }

        .ocard-act input[type=text] {
            
            flex:1 1 140px;
            min-width:0

        }

        .ocard-act form {
            
            width:100%

        }

        .served-card {
            
            padding:18px

        }

        .panel-body {
            
            padding:16px

        }

    }

    @media(max-width:560px) {

        .topbar {
            
            padding:0 12px;
            height:60px
        
        }

        .topbar-title {
            
            font-size:19px
        
        }

        .topbar-user,.topbar-period {
            
            display:none
        }
        
        .page-body,.dash-body {
            
            padding:16px 12px 44px
        
        }

        .form-row,.form-row.triple,.detail-row,.type-grid {
            
            grid-template-columns:1fr !important
        
        }

        .modal-overlay {
            
            padding:12px !important
        
        }

        .modal {
            
            padding:20px 16px
        
        }

        .modal-header {
            
            padding:18px 16px !important
        
        }
        
        .modal-body {
            
            padding:18px 16px !important
        
        }
        
        .modal-footer {
            
            padding:14px 16px !important;
            flex-wrap:wrap
        
        }

        .modal-footer .btn,.modal-footer button {
            
            flex:1 1 auto
        
        }

        .stat-value {
            
            font-size:24px
        
        }

        .profile-card {
            
            padding:18px
        
        }

        .live-clock,.served-num {
            
            font-size:36px
        
        }

        .tab-bar {
            
            width:100%
        
        }
        
        .tab-btn {
            
            flex:1;
            text-align:center;
            padding:9px 10px
        
        }

        #toast,#restockToast {
            
            left:12px !important;
            right:12px !important;
            bottom:14px !important;
            max-width:none !important
        
        }

        .faceModal-card {
            
            padding:20px 16px
        
        }

    }

    @media(max-width:380px) {

        .stat-row,.status-row,.admin-stat-row {
        
            grid-template-columns:1fr !important

        }
        
    }


/* Shared section headings and table styles. */
/* ══ SECTION HEADERS & TABLE ══ */
    .section-hd {
        
        display:flex;
        align-items:center;
        gap:12px;
        margin-bottom:14px
    
    }

    .section-title {
        
        font-family:'Cormorant Garamond',serif;
        font-size:22px;
        font-weight:600;
        color:var(--cream);
        white-space:nowrap
    
    }

    .section-hd-line {
        
        flex:1;
        height:1px;
        background:var(--border)
    
    }

    .table-card {
        
        background:var(--card);
        border:1px solid var(--border);
        overflow-x:auto
    
    }

    .table-card table {
        
        width:100%;
        border-collapse:collapse
    
    }
    
    .table-card th {
        
        padding:11px 20px;
        text-align:left;
        font-size:10px;
        font-weight:500;
        letter-spacing:.16em;
        text-transform:uppercase;
        color:#8c8c76;
        border-bottom:1px solid var(--border)
    
    }

    .table-card td {
        
        padding:12px 20px;
        font-size:13px;
        color:#c9c9b5;
        border-bottom:1px solid var(--border)
    
    }

    .table-card tbody tr:last-child td {
        
        border-bottom:none
    
    }

    .branch-pill {
        
        display:inline-flex;
        padding:3px 9px;
        border-radius:3px;
        font-size:10px;
        font-weight:600;
        letter-spacing:.08em;
        text-transform:uppercase
    
    }

    .branch-pill.laguna {
        
        background:rgba(106,170,82,.14);
        color:#85c76c
    
    }

    .branch-pill.manila {
        
        background:rgba(201,168,76,.14);
        color:#c9a84c
    
    }

    .empty-row td {
        
        text-align:center;
        color:#8c8c76
    
    }

/* Dashboard-specific styles for analytics cards, charts, branches, and stock alerts. */
/* ══ ANALYTICS ══ */
    .dash-body {
        
        max-width:1400px;
        gap:22px
    
    }

    .toolbar {
        
        display:flex;
        flex-wrap:wrap;
        align-items:center;
        justify-content:space-between;
        gap:12px
    
    }

    .ranges {
        
        display:flex;
        flex-wrap:wrap;
        gap:6px;
        max-width:100%
    
    }

    .ranges button {
        
        flex:none;
        padding:9px 16px;
        border-radius:22px;
        border:1px solid var(--border);
        background:transparent;
        color:var(--muted);
        font:500 12.5px 'Jost',sans-serif;
        cursor:pointer
    
    }

    .ranges button[aria-pressed=true] {
        
        background:rgba(201,168,76,.14);
        border-color:var(--gold);
        color:var(--gold)
    
    }

    .live {
        
        display:flex;
        align-items:center;
        gap:8px;
        font-size:12px;
        color:#9a9a84
    
    }

    .dot {
        
        width:9px;
        height:9px;
        border-radius:50%;
        background:var(--green-lt);
        animation:pulse 1.8s infinite
    
    }

    .live.off .dot {
        
        background:var(--amber);
        animation:none
    
    }

    @keyframes pulse {
        
        0% {
            
            box-shadow:0 0 0 0 rgba(106,170,82,.6)
        
        }
        
        70% {
            
            box-shadow:0 0 0 8px rgba(106,170,82,0)
        
        }
        
        100% {
            
            box-shadow:0 0 0 0 rgba(106,170,82,0)
        
        }
    
    }

    .card {
        
        background:linear-gradient(160deg,#1d1d18,#161612);
        border:1px solid var(--border);
        border-radius:14px;
        padding:20px;
        min-width:0
    
    }
    
    .insight { 
        
        display:flex;
        align-items:center;
        gap:16px;
        border-left:4px solid var(--gold-dim)
    
    }

    .insight.up {
        
        border-left-color:var(--green-lt);
        background:linear-gradient(100deg,rgba(106,170,82,.13),#161612 60%)
    
    }

    .insight.down {
        
        border-left-color:#e05a5a;
        background:linear-gradient(100deg,rgba(224,90,90,.13),#161612 60%)
    
    }

    .insight-icon {
        
        flex:none;
        width:46px;
        height:46px;
        border-radius:50%;
        display:flex;
        align-items:center;
        justify-content:center;
        font-size:20px;
        background:rgba(255,255,255,.06);color:var(--gold)
    
    }

    .up .insight-icon {
        
        color:var(--green-lt)
    
    }
    
    .down .insight-icon {
        
        color:#e05a5a
    
    }

    .insight b {
        
        display:block;
        font-family:'Cormorant Garamond',serif;
        font-size:21px;
        color:var(--cream);
        font-variant-numeric:lining-nums
    
    }

    .insight span {
        
        font-size:12.5px;
        color:#9a9a84
    
    }

    .kpis {
        
        display:grid;
        grid-template-columns:repeat(4,minmax(0,1fr));
        gap:14px
    
    }

    .k-label,.label {
        
        font-size:10.5px;
        letter-spacing:.14em;
        text-transform:uppercase;
        color:#8c8c76
    
    }

    .k-value {
        
        font-family:'Cormorant Garamond',serif;
        font-size:clamp(24px,2.6vw,36px);
        font-weight:700;
        color:var(--cream);
        margin:6px 0;
        line-height:1.1;
        overflow-wrap:anywhere;
        font-variant-numeric:lining-nums
    
    }

    .kpi:first-child .k-value {
        
        color:var(--gold)
    
    }

    .k-prev {
        
        font-size:11.5px;
        color:#8c8c76;
        margin-top:6px
    
    }

    .delta {
        
        display:inline-flex;
        align-items:center;
        gap:4px;
        padding:3px 9px;
        border-radius:20px;
        font-size:11.5px;
        font-weight:600;
        white-space:nowrap
    
    }

    .delta.up {
        
        background:rgba(106,170,82,.16);
        color:#85c76c
    
    }

    .delta.down {
        
        background:rgba(224,90,90,.16);
        color:#ff7b72
    
    }

    .delta.flat {
        
        background:rgba(255,255,255,.07);
        color:#a8a892
    
    }

    .card-head {
        
        display:flex;
        flex-wrap:wrap;
        justify-content:space-between;
        align-items:center;
        gap:10px;
        margin-bottom:14px
    
    }

    .card-title {
        
        font-family:'Cormorant Garamond',serif;
        font-size:20px;
        font-weight:600;
        color:var(--cream)
    
    }

    .card-sub {
        
        font-size:11.5px;
        color:#8c8c76
    
    }

    .legend {
        
        display:flex;
        gap:14px;
        font-size:11.5px;
        color:#9a9a84
    
    }

    .legend i {
        
        display:inline-block;
        width:18px;
        height:0;
        border-top:2px solid var(--gold);
        vertical-align:middle;
        margin-right:6px
    
    }
    
    .legend i.prev {

        border-top: 2px dashed #77775f;
    }

    .chart {

        width: 100%;
        min-width: 0;

    }

    .chart svg {

        display: block;
        width: 100%;
        overflow: visible;

    }

    .chart text {

        fill: #8c8c76;
        font: 10.5px 'Jost', sans-serif;

    }

    .chart-tip {

        min-height: 20px;
        font-size: 12.5px;
        color: var(--cream);
        margin-top: 8px;
        text-align: center;

    }

    .branches {
        
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 16px;

    }

    .branch {

        --accent: #6aaa52;
        position: relative;
        overflow: hidden;
        padding: 0;

    }

    .branch.manila {

        --accent: #c9a84c;

    }

    .branch-top {

        padding: 20px 22px 14px;
        background: radial-gradient(110% 120% at 100% 0%, color-mix(in srgb, var(--accent) 20%, transparent), transparent 60%);
        border-top: 3px solid var(--accent);

    }

    .branch-name {

        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 10px;

    }

    .branch-name h3 {

        font-family: 'Cormorant Garamond', serif;
        font-size: 23px;
        color: var(--cream);

    }

    .leader {

        padding: 4px 11px;
        border-radius: 20px;
        border: 1px solid var(--accent);
        color: var(--accent);
        font-size: 10px;
        font-weight: 600;
        letter-spacing: .12em;
        text-transform: uppercase;

    }

    .branch-sales {

        display: flex;
        flex-wrap: wrap;
        align-items: flex-end;
        gap: 12px;
        margin-top: 14px;

    }

    .branch-sales strong {

        font-family: 'Cormorant Garamond', serif;
        font-size: clamp(32px, 4vw, 46px);
        line-height: 1;
        color: var(--cream);
        font-variant-numeric: lining-nums;
        overflow-wrap: anywhere;

    }

    .branch-body {

        padding: 0 22px 22px;
        display: flex;
        flex-direction: column;
        gap: 16px;

    }

    .share-line {

        display: flex;
        justify-content: space-between;
        font-size: 12px;
        color: #9a9a84;
        margin-bottom: 6px;

    }

    .bar {

        height: 8px;
        border-radius: 8px;
        background: #292921;
        overflow: hidden;

    }

    .bar i {

        display: block;
        height: 100%;
        border-radius: 8px;
        background: var(--accent, var(--gold));
        transition: width .6s;

    }

    .metrics {

        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 8px;

    }

    .metric {

        background: rgba(0, 0, 0, .24);
        border: 1px solid var(--border);
        border-radius: 10px;
        padding: 12px 10px;
        display: flex;
        flex-direction: column;
        align-items: flex-start;
        gap: 6px;
        min-width: 0;

    }

    .metric b {

        font-family: 'Cormorant Garamond', serif;
        font-size: 23px;
        color: var(--cream);
        line-height: 1;
        overflow-wrap: anywhere;
        font-variant-numeric: lining-nums;

    }

    .metric .delta {

        padding: 2px 7px;
        font-size: 10.5px;

    }

    .bestseller {

        display: flex;
        align-items: center;
        gap: 12px;
        padding: 12px 14px;
        border: 1px dashed color-mix(in srgb, var(--accent) 50%, transparent);
        border-radius: 10px;

    }

    .bestseller .star {

        font-size: 20px;
        color: var(--accent);

    }

    .bestseller div {

        flex: 1;
        min-width: 0;

    }

    .bestseller b {

        display: block;
        font-weight: 500;
        color: var(--cream);
        overflow-wrap: anywhere;

    }

    .bestseller small {

        font-size: 11.5px;
        color: #8c8c76;

    }

    .pay {

        display: flex;
        flex-direction: column;
        gap: 7px;

    }

    .pay-row {

        display: grid;
        grid-template-columns: 70px 1fr auto;
        align-items: center;
        gap: 10px;
        font-size: 12px;
        color: #9a9a84;

    }

    .pay-row .bar {

        height: 5px;

    }

    .split {

        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 16px;
        align-items: start;

    }

    .prod {

        display: grid;
        grid-template-columns: 30px minmax(0, 1fr) auto;
        gap: 12px;
        align-items: center;
        padding: 11px 0;
        border-bottom: 1px solid var(--border);

    }

    .prod:last-child {

        border-bottom: none;

    }

    .rank {

        font-family: 'Cormorant Garamond', serif;
        font-size: 24px;
        font-weight: 700;
        color: var(--gold-dim);
        text-align: center;

    }

    .prod-name {

        font-size: 13.5px;
        color: var(--cream);
        overflow-wrap: anywhere;

    }

    .prod-meta {
        
        font-size: 11px;
        color: #8c8c76;
        margin: 2px 0 6px;

    }

    .prod .bar {

        height: 4px;

    }

    .prod-money {

        text-align: right;
        display: flex;
        flex-direction: column;
        align-items: flex-end;
        gap: 4px;

    }

    .prod-money b {
        
        font-family:'Cormorant Garamond',serif;
        font-size:18px;
        color:var(--gold);
        font-variant-numeric:lining-nums
    
    }

    .none {
        
        padding:28px 10px;
        text-align:center;
        color:#8c8c76;
        font-size:13px
    
    }

    .table-card {
        
        border-radius:14px
    
    }

    .table-header {
        
        padding:16px 20px;
        border-bottom:1px solid var(--border);
        display:flex;
        align-items:center;
        justify-content:space-between;
        gap:10px
    
    }

    .status-pill {
        
        display:inline-flex;
        padding:3px 8px;
        border-radius:3px;
        font-size:10px;
        font-weight:600;
        letter-spacing:.08em;
        text-transform:uppercase;
        background:var(--amber-pale);
        color:var(--amber)
    
    }

    .status-pill.critical{
        
        background:var(--red-pale);
        color:#e05a5a
    
    }

    .restock-btn {
        
        min-height:36px;
        padding:7px 14px;
        border-radius:6px;
        border:1px solid var(--green);
        background:rgba(74,122,58,.1);
        color:var(--green-lt);
        font:500 12px 'Jost',sans-serif;
        cursor:pointer
    
    }

    .restock-btn:disabled {
        
        opacity:.5;
        cursor:wait
    
    }

    .pager {
        
    
        display:flex;
        justify-content:space-between;
        align-items:center;
        padding:12px 16px;
        border-top:1px solid var(--border);
        font-size:11.5px;
        color:#8c8c76
    
    }

    .pager button {
        
        padding:7px 14px;
        border-radius:6px;
        border:1px solid var(--border);
        background:transparent;
        color:#9a9a84;
        cursor:pointer
    
    }

    .pager button:disabled {
        
        opacity:.3;
        cursor:default
    
    }

    #restockToast {
        
        position:fixed;
        bottom:28px;
        left:50%;
        transform:translate(-50%,16px);
        z-index:999;
        background:var(--card);
        border:1px solid var(--green);
        border-radius:8px;
        padding:12px 18px;
        font-size:13.5px;
        color:var(--cream);
        opacity:0;
        pointer-events:none;
        transition:.3s;
        max-width:calc(100vw - 24px)
    
    }

    #restockToast.show {
        
        opacity:1;
        transform:translate(-50%,0)
    
    }

    @media(max-width:1200px) {
        
        .kpis {
            
            grid-template-columns:repeat(2,minmax(0,1fr))
        
        }
        
        .split {
            
            grid-template-columns:minmax(0,1fr)
        
        }
    
    }

    @media(max-width:820px) {
    
        .branches {
            
            grid-template-columns:minmax(0,1fr)
        
        }
    
    }

    @media(max-width:560px) {
        
        #ranges {
            
            display:grid;
            grid-template-columns:repeat(2,minmax(0,1fr));
            width:100%
        
        }

        .card {
            
            padding:16px
        
        }
        
        .branch {
            
            padding:0
        
        }
        
        .branch-top {
            
            padding:16px 16px 12px
        
        }
        
        .branch-body {
            
            padding:0 16px 16px
        
        }

    .kpis {
        
        gap:10px
    
    }
    
    .kpi {
        
        padding:14px 12px
    
    }
    
    .k-value {
        
        font-size:23px
    
    }

    .metrics {
        
        grid-template-columns:minmax(0,1fr)
    
    }
    
    .metric {
        
        flex-direction:row;
        align-items:center;
        justify-content:space-between
    
    }

    .insight {
        
        gap:12px
    
    }
    
    .insight b {
        
        font-size:18px
    
    }

    .table-card {
        
        background:transparent;
        border:none;
        overflow:visible
    
    }

    .table-header {
        
        background:var(--card);
        border:1px solid var(--border);
        border-radius:10px;
        margin-bottom:10px
    
    }

    .table-card>table {
        
        display:block;
        min-width:0
    
    }
    
    .table-card thead {
        
        display:none
    
    }
    
    .table-card tbody {
        
        display:block
    
    }

    .table-card tbody tr {
        
        display:block;
        background:var(--card);
        border:1px solid var(--border);
        border-radius:10px;
        padding:4px 14px;
        margin-bottom:10px
    
    }

    .table-card tbody td {
        
        display:flex;
        justify-content:space-between;
        gap:12px;
        align-items:center;
        border:none;
        padding:9px 0;
        text-align:right;
        overflow-wrap:anywhere
    
    }

    .table-card tbody td::before {
        
        content:attr(data-label);
        font-size:10px;
        letter-spacing:.12em;
        text-transform:uppercase;
        color:#8c8c76
    
    }

    .empty-row td::before {
        
        display:none
    
    }
    
    .table-card tbody .empty-row td {
        
        justify-content:center
    
    }

    .pager {
        
        border:none;
        padding:4px 0
    
    }
    
}
    @media(max-width:360px) {
            
        .kpis {
            
            grid-template-columns:minmax(0,1fr)
        
        }
    
    }

    @media(prefers-reduced-motion:reduce) {
        
    
        * {
            
            animation:none!important;
            transition:none!important
        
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

<!-- Sidebar navigation and main dashboard page structure. -->
<div id="sbOverlay"></div>
<div id="sbOverlay"></div>
<aside id="sidebar" aria-label="Admin navigation">
    <div class="sb-brand">
        <div class="sb-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#e05a5a" stroke-width="1.5"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg></div>
        <div><div class="sb-title">SIPPERÉ <span>Café</span></div><div class="sb-sub">Admin Panel</div></div>
        <button type="button" class="sb-close" id="sbClose" aria-label="Close menu">&#10005;</button>
    </div>
<nav class="sb-nav">

    <!-- Load the main admin navigation and additional feature links. -->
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
    <!-- Top bar with the mobile menu, page title, and selected reporting period. -->
    <div class="topbar">
        <button type="button" class="menu-btn" id="menuBtn" aria-label="Open menu" aria-expanded="false" aria-controls="sidebar"><span></span><span></span><span></span></button>
        <div><div class="topbar-sub">Admin Panel</div><div class="topbar-title">Live Analytics</div></div>
        <div class="topbar-right"><div class="topbar-period" id="period"></div></div>
    </div>

    <div class="dash-body">
        <!-- Date range controls and live connection status. -->
        <div class="toolbar">
            <div class="ranges" id="ranges" role="group" aria-label="Period">
                <?php foreach ($periods as $k => $label): ?>
                <button type="button" data-range="<?= $k ?>" aria-pressed="<?= $k === $range ? 'true' : 'false' ?>"><?= $label ?></button>
                <?php endforeach; ?>
            </div>
            <div class="live" id="live"><span class="dot"></span><span id="liveText">Live</span></div>
        </div>

        <!-- JavaScript fills these containers with live analytics results. -->
        <div class="card insight" id="insight"></div>
        <div class="kpis" id="kpis"></div>

        <div class="card">
            <div class="card-head">
                <div><div class="card-title">Performance Trend</div><div class="card-sub" id="trendSub"></div></div>
                <div class="ranges" id="metricTabs" role="group" aria-label="Chart value">
                    <button type="button" data-metric="sales" aria-pressed="true">Sales</button>
                    <button type="button" data-metric="orders" aria-pressed="false">Orders</button>
                </div>
            </div>
            <div class="legend"><span><i></i>This period</span><span><i class="prev"></i>Previous</span></div>
            <div class="chart" id="trend"></div>
            <div class="chart-tip" id="tip"></div>
        </div>

        <!-- Side-by-side performance summaries for Laguna and Manila. -->
        <div>
            <div class="section-hd"><div class="section-title">Branch Performance</div><div class="section-hd-line"></div></div>
            <div class="branches" id="branches"></div>
        </div>

        <!-- Product rankings and busiest ordering hours. -->
        <div class="split">
            <div class="card">
                <div class="card-head"><div><div class="card-title">Top 6 Products</div><div class="card-sub">By revenue, all branches</div></div></div>
                <div id="products"></div>
            </div>
            <div class="card">
                <div class="card-head"><div><div class="card-title">Peak Hours</div><div class="card-sub" id="peakSub"></div></div></div>
                <div class="chart" id="hours"></div>
            </div>
        </div>

        <!-- Products that need restocking, with paging controls. -->
        <div class="table-card">
            <div class="table-header"><div class="card-title">Low Stock Alert</div><span class="delta down" id="lowCount"></span></div>
            <table>
                <thead><tr><th>Product</th><th>Branch</th><th>Stock</th><th>Status</th><th>Action</th></tr></thead>
                <tbody id="lowBody"></tbody>
            </table>
            <div class="pager"><button type="button" id="lowPrev">Previous</button><span id="lowInfo"></span><button type="button" id="lowNext">Next</button></div>
        </div>
    </div>
</div>

<div id="restockToast" role="status"></div>
<script>
    // Open and close sidebar navigation dropdown groups.
    document.querySelectorAll('.nav-toggle')
<script>
    
    document.querySelectorAll('.nav-toggle').forEach(btn => {

        btn.addEventListener('click', () => {

            const group = btn.closest('.nav-group');
            btn.setAttribute('aria-expanded', group.classList.toggle('open'));

        }
    
        );

    }
    
    );

/* Main dashboard script: formatting, rendering, live updates, and user interactions. */
/* ══ LIVE ANALYTICS ══ */
(function () {

    // Refresh dashboard data every 15 seconds.
    const REFRESH_MS = 15000;
    const REFRESH_MS = 15000;
    let data = <?= json_encode($initial, $flags) ?>;
    let range = data.range, metric = 'sales', lowPage = 1, busy = false, ticket = 0;
    const $ = id => document.getElementById(id);

    // Escape dynamic text before placing it into HTML.
    const esc = s =>
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({
        
        '&':'&amp;',
        '<':'&lt;',
        '>':'&gt;',
        '"':'&quot;',
        "'":'&#39;'
    
    }
    
    [c])

    );

    // Format currency and number values for display.
    const peso = (n, d = 0) =>
    const peso = (n, d = 0) => '₱' + Number(n).toLocaleString('en-PH', {
        
        minimumFractionDigits: d, 
        maximumFractionDigits: d
    
    }

    );

    const num = n => Number(n).toLocaleString('en-PH');
    const short = n => n >= 1e6 ? +(n / 1e6).toFixed(1) + 'M' : n >= 1e3 ? +(n / 1e3).toFixed(1) + 'k' : +n.toFixed(0);

    // Up / down badge compared with the previous period
    function delta(cur, prev) {

        if (!prev) 
            
            return cur ? '<span class="delta up">▲ New</span>' : '<span class="delta flat">— No data</span>';
            
            const pct = (cur - prev) / prev * 100;
        
        if (Math.abs(pct) < 0.05) 
            
            return '<span class="delta flat">● 0%</span>';
        
            return `<span class="delta ${
            
                pct > 0 ? 'up' : 'down'
                
            }">${
            
            pct > 0 ? '▲' : '▼'
            
            } ${
            
                Math.abs(pct).toFixed(1)}%</span>`;

    }

    // Show whether total sales increased, decreased, or stayed the same.
    function renderInsight() {
        
        const c = data.groups.all.cur.sales, p = data.groups.all.prev.sales, diff = c - p;
        let cls = '', icon = '●', title = 'Sales are the same as ' + data.compare;
        if (!c && !p) 
            
            title = 'No sales recorded yet for this period';
        
        else if (diff > 0.004) { 
            
            cls = 'up'; 
            icon = '▲'; 
            title = `Sales are up ${peso(diff, 2)}` + (p ? ` (${(diff / p * 100).toFixed(1)}%)` : ''); 
        
        }

        else if (diff < -0.004) { 
            
            cls = 'down'; 
            icon = '▼'; 
            title = `Sales are down ${peso(-diff, 2)} (${(-diff / p * 100).toFixed(1)}%)`; 
        
        }

        $('insight').className = 'card insight ' + cls;
        $('insight').innerHTML = 
        
            `<div class="insight-icon">${icon}</div><div>
             <b>${title}</b>
             <span>Now ${peso(c, 2)}, compared with ${peso(p, 2)} ${data.range === 'today' || data.range === 'month' ? '' : 'in '}${esc(data.compare)}</span>
             </div>`;
    }

    // Render the main sales, order, average order, and customer statistics.
    function renderKpis() {

        const g = data.groups.all;
        
        $('kpis').innerHTML = [
            
            ['Total sales', 'sales', v => peso(v, 2)], 
            ['Orders', 'orders', num],
            ['Average order', 'avg', v => peso(v, 2)], 
            ['Customers', 'customers', num]
        ]
        
        .map(([label, key, fmt]) => `<div class="card kpi"><div class="k-label">${label}</div><div class="k-value">${fmt(g.cur[key])}</div>
            ${delta(g.cur[key], g.prev[key])}<div class="k-prev">Previous: ${fmt(g.prev[key])}</div></div>`).join('');

    }

    // Line chart drawn with SVG (no external library needed)
    function lineChart(el, cur, prev, height, color, onPick, money) {

        const W = Math.max(240, el.clientWidth), 
              H = height, 
              L = onPick ? 42 : 4, 
              R = 6, 
              T = 10, 
              B = onPick ? 24 : 6;

        const max = Math.max(1, ...cur, ...prev) * 1.08;
        const x = i => cur.length === 1 ? (L + W - R) / 2 : L + i * (W - L - R) / (cur.length - 1);
        const y = v => T + (H - T - B) * (1 - v / max);
        const path = a => a.map((v, i) => (i ? 'L' : 'M') + x(i).toFixed(1) + ' ' + y(v).toFixed(1)).join('');

        let s = `<svg viewBox="0 0 ${W} ${H}" height="${H}" role="img" aria-label="Trend chart">`;

        if (onPick) {

            const ticks = max < 5 ? [0, 1] : [0, .25, .5, .75, 1].map(f => f * max);
            
            ticks.forEach(v => s += `
            
                <line x1="${L}" 
                    
                    x2="${W - R}" 
                    y1="${y(v)}" 
                    y2="${y(v)}" 
                    
                stroke="#2c2c24"/>
                    
                <text x="${L - 7}" 
                      y="${y(v) + 4}" 
                      
                      text-anchor="end"
                      
                    ${money && v ? ' data-ccy-compact' : ''}
                   >${money && v ? '₱' : ''}
                   ${short(v)}
                    
                </text>`);

            const every = Math.ceil(cur.length / Math.max(2, Math.floor(W / 70)));
            
            data.labels.forEach((l, i) => { 
                
                if (i % every === 0) s += `
                
                    <text x="${x(i)}" y="${H - 5}" text-anchor="middle">${esc(l)}</text>`; 
                
            }
        
            );

        }

        if (cur.length > 1) s += `
        
            <path d="${path(cur)}L${x(cur.length - 1)} ${H - B}L${x(0)} ${H - B}Z" fill="${color}" opacity=".12"/>`;

            s += `<path d="${path(prev)}" fill="none" stroke="#77775f" stroke-width="1.5" stroke-dasharray="5 5"/>`;
            s += `<path d="${path(cur)}" fill="none" stroke="${color}" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round"/>`;
            s += `<circle cx="${x(cur.length - 1)}" cy="${y(cur[cur.length - 1])}" r="4" fill="${color}"/>`;

        if (cur.length === 1) s += `
        
            <circle cx="${x(0)}" cy="${y(prev[0])}" r="3" fill="#77775f"/>`;

        if (onPick) {

            s += `<line id="cursor" y1="${T}" y2="${H - B}" stroke="${color}" opacity="0"/>`;

            const step = (W - L - R) / Math.max(1, cur.length - 1);

            cur.forEach((v, i) => s += `<rect data-i="${i}" x="${x(i) - step / 2}" y="0" width="${step}" height="${H}" fill="transparent"/>`);

        }

        el.innerHTML = s + '</svg>';
        
        if (onPick) el.querySelectorAll('rect[data-i]').forEach(r => {

            const pick = () => { 
                
                const c = el.querySelector('#cursor'); 
                
                c.setAttribute('x1', x(+r.dataset.i)); 
                c.setAttribute('x2', x(+r.dataset.i)); 
                c.setAttribute('opacity', '.5'); 
                onPick(+r.dataset.i); 
            
            };

            r.addEventListener('mouseenter', pick); 
            r.addEventListener('click', pick);

        }
    
        );

    }

    // Update the performance chart based on the selected metric.
    function renderTrend() {

        const s = data.groups.all.series;
        const cur = metric === 'sales' ? s.sales : s.orders, prev = metric === 'sales' ? s.prevSales : s.prevOrders;
        const fmt = v => metric === 'sales' ? peso(v, 2) : num(v) + ' order(s)';
        
        $('trendSub').textContent = (data.range === 'today' ? 'Per hour' : 'Per day') + ' vs ' + data.compare;
        $('tip').textContent = 'Tap or hover on the chart to see values';
        lineChart($('trend'), cur, prev, 260, '#c9a84c', i => $('tip').textContent = `${data.labels[i]}: ${fmt(cur[i])}  ·  previous: ${fmt(prev[i])}`, metric === 'sales');
    
    }

    // Render branch sales, comparisons, payment methods, and best sellers.
    function renderBranches() {
        
        const total = data.groups.all.cur.sales;
        const L = data.groups.laguna.cur.sales, M = data.groups.manila.cur.sales;
        const leader = L === M ? '' : (L > M ? 'laguna' : 'manila');
        
        $('branches').innerHTML = ['laguna', 'manila'].map(key => {
            
            const g = data.groups[key], name = key[0].toUpperCase() + key.slice(1);
            const share = total ? g.cur.sales / total * 100 : 0;
            const pays = Object.entries(g.payments).map(([m, v]) => `<div class="pay-row"><span>${esc(m)}</span><div class="bar"><i style="width:${g.cur.sales ? v / g.cur.sales * 100 : 0}%"></i></div><span>${peso(v)}</span></div>`).join('');
            const metric = (label, k, fmt) => `<div class="metric"><span class="label">${label}</span><b>${fmt(g.cur[k])}</b>${delta(g.cur[k], g.prev[k])}</div>`;
            
            return `
            
              <article class="card branch ${key}">

              <div class="branch-top">

                <div class="branch-name"><h3>${name} Branch</h3>${leader === key ? '<span class="leader">★ Top branch</span>' : ''}</div>
                <div class="branch-sales"><strong>${peso(g.cur.sales, 2)}</strong>${delta(g.cur.sales, g.prev.sales)}</div>
                <div class="card-sub">Previous: ${peso(g.prev.sales, 2)}</div>
                <div class="chart" data-spark="${key}"></div>

              </div>

              <div class="branch-body">

                <div><div class="share-line"><span>Share of total sales</span><b>${share.toFixed(1)}%</b></div><div class="bar"><i style="width:${share}%"></i></div></div>
                <div class="metrics">${metric('Orders', 'orders', num)}${metric('Customers', 'customers', num)}${metric('Avg order', 'avg', v => peso(v))}</div>
                <div class="bestseller"><span class="star">★</span><div><small>Best seller</small><b>${g.best ? esc(g.best.name) : 'No sales yet'}</b>${g.best ? `<small>${num(g.best.units)} sold · ${peso(g.best.revenue)}</small>` : ''}</div></div>
                <div><div class="label" style="margin-bottom:8px">Payment methods</div><div class="pay">${pays || '<span class="card-sub">No payments yet</span>'}</div></div>
              </div>

            </article>`;

        }
    
        ).join('');

        document.querySelectorAll('[data-spark]').forEach(el => {
            
            const s = data.groups[el.dataset.spark].series;
            lineChart(el, s.sales, s.prevSales, 70, el.dataset.spark === 'manila' ? '#c9a84c' : '#6aaa52');
        
        }
    
        );

    }

    // Display the top-selling products ranked by revenue.
    function renderProducts() {

        const top = data.products.length ? data.products[0].revenue : 0;
        
        $('products').innerHTML = data.products.map((p, i) => `
        
            <div class="prod"><div class="rank">${i + 1}</div>
            <div><div class="prod-name">${esc(p.name)}</div><div class="prod-meta">${esc([p.category, p.branch && p.branch[0].toUpperCase() + p.branch.slice(1)].filter(Boolean).join(' · '))} · ${num(p.units)} sold</div>
            <div class="bar"><i style="width:${top ? p.revenue / top * 100 : 0}%"></i></div></div>
            <div class="prod-money"><b>${peso(p.revenue)}</b>${delta(p.revenue, p.prev)}</div></div>`).join('') || '<div class="none">No products sold in this period.</div>';
    }

    // Build the hourly order chart and identify the busiest hour.
    function renderHours() {

        const h = data.hours, used = h.map((v, i) => v ? i : -1).filter(i => i >= 0), el = $('hours');
        
        if (!used.length) { 
            
            el.innerHTML = '<div class="none">No orders in this period.</div>'; 
            
            $('peakSub').textContent = 'Orders by hour of the day'; 
            
            return; 
        
        }

        const hr = i => (i % 12 || 12) + (i < 12 ? 'AM' : 'PM');
        const peak = h.indexOf(Math.max(...h));
        
        $('peakSub').textContent = `Busiest: ${hr(peak)} with ${h[peak]} order(s)`;

        const from = Math.max(0, Math.min(used[0], 8)), to = Math.min(23, Math.max(used[used.length - 1], 20));
        const W = Math.max(240, el.clientWidth), H = 240, n = to - from + 1, step = W / n, max = h[peak];
        const every = Math.ceil(n / Math.max(2, Math.floor(W / 44)));
        
        let s = `<svg viewBox="0 0 ${W} ${H}" height="${H}" role="img" aria-label="Orders per hour">`;

        for (let i = from; i <= to; i++) {

            const x = (i - from) * step, bh = h[i] / max * (H - 50);

            s += `<rect x="${x + step * .18}" y="${H - 24 - bh}" width="${step * .64}" height="${Math.max(bh, 2)}" rx="3" fill="${i === peak ? '#c9a84c' : '#5c5233'}"><title>${hr(i)}: ${h[i]} order(s)</title></rect>`;

            if (h[i]) s += `<text x="${x + step / 2}" y="${H - 30 - bh}" text-anchor="middle">${h[i]}</text>`;
            if ((i - from) % every === 0) s += `<text x="${x + step / 2}" y="${H - 6}" text-anchor="middle">${hr(i)}</text>`;

        }

        el.innerHTML = s + '</svg>';
    }

    // Display low-stock products in pages of five records.
    function renderLowStock() {

        const all = data.lowStock, per = 5, pages = Math.max(1, Math.ceil(all.length / per));
        
            lowPage = Math.min(lowPage, pages);
        
        $('lowCount').textContent = all.length + ' item(s)';
        $('lowCount').className = 'delta ' + (all.length ? 'down' : 'up');
        $('lowBody').innerHTML = all.slice((lowPage - 1) * per, lowPage * per).map(s => {

            const stock = Number(s.stock), 
            critical = stock <= 5, b = s.branch || 'laguna';

            return `<tr><td data-label="Product">${esc(s.name)}</td><td data-label="Branch"><span class="branch-pill ${b === 'manila' ? 'manila' : 'laguna'}">${esc(b)}</span></td>
              <td data-label="Stock">${stock} / ${Number(s.reorder_level)}</td><td data-label="Status"><span class="status-pill ${critical ? 'critical' : ''}">${stock <= 0 ? 'Out of stock' : critical ? 'Critical' : 'Low'}</span></td>
              <td data-label="Action"><button type="button" class="restock-btn" data-id="${Number(s.id)}">Restock</button></td></tr>`;

        }
    
        ).join('') || '<tr class="empty-row"><td colspan="5">✓ All products well-stocked.</td></tr>';
        
        $('lowInfo').textContent = all.length ? `Page ${lowPage} of ${pages}` : '';
        $('lowPrev').disabled = lowPage <= 1;
        $('lowNext').disabled = lowPage >= pages;

    }

    // Refresh all dashboard sections using the latest data.
    function render() {
    function render() {

        $('period').textContent = data.period;

        renderInsight(); 
        renderKpis(); 
        renderTrend(); 
        renderBranches(); 
        renderProducts(); 
        renderHours(); 
        renderLowStock();

        $('live').classList.remove('off');
        $('liveText').textContent = 'Live · updated ' + data.updated;
    
    }

    // Fetch fresh numbers; only redraw when something actually changed
    // Request updated data from PHP and refresh the dashboard when needed.
    function refresh(force) {

        if (!force && (busy || document.hidden)) 
            
            return;
        
            busy = true;
            const mine = ++ticket;

            fetch('admin-analytics.php?data=1&range=' + encodeURIComponent(range), {
                
                cache: 'no-store', 
                credentials: 'same-origin'
            
            }
        
            )

            .then(r => { 
                
                if (!r.ok) 
                    
                    throw new Error(r.status); 
                    return r.json(); 
                
            }
        
            )

            .then(fresh => {
                
                if (mine !== ticket) 
                    
                    return; // an older request finished late
                
                    const same = JSON.stringify({...fresh, updated: 0}) === JSON.stringify({...data, updated: 0});
                    data = fresh;
                    
                    if (same && !force) { 
                        
                        $('live').classList.remove('off'); 
                        $('liveText').textContent = 'Live · updated ' + data.updated; 
                    
                    }

                else render();
            }
        
            )

            .catch(() => { 
                
                if (mine !== ticket) 
                    
                    return; 
                    
                    $('live').classList.add('off'); 
                    $('liveText').textContent = 'Connection lost. Retrying… (reload if you were logged out)'; 
                
            }
        
            )

            .finally(() => { 
                
                if (mine === ticket) 
                    
                    busy = false; 
                
            }
        
            );

    }

    const press = (group, btn) => group.querySelectorAll('button').forEach(b => b.setAttribute('aria-pressed', b === btn));

    // Switch the reporting period when a date-range button is selected.
    $('ranges').addEventListener('click', e => {
        
        const b = e.target.closest('button'); 
        
        if (!b) 
            
            return;
        
            range = b.dataset.range; 
            press($('ranges'), b); 
            history.replaceState(null, '', '?range=' + range);

        $('liveText').textContent = 'Loading…'; 
        refresh(true);

    }

    );

    // Switch the trend chart between sales and order counts.
    $('metricTabs').addEventListener('click', e => {
        
        const b = e.target.closest('button'); 
        
        if (!b) 
            
            return;
        
        metric = b.dataset.metric; 
        press($('metricTabs'), b); 
        renderTrend();

    }

    );

    $('lowPrev').addEventListener('click', () => { 
        
        lowPage--; 
        renderLowStock(); 
    
    }

    );

    $('lowNext').addEventListener('click', () => { 
        
        lowPage++; 
        renderLowStock(); 
    
    }

    );

    let toastTimer;
    
    // Show a short status message after a restock action.
    function toast(msg) {
        
    
        const t = $('restockToast'); 
        
        t.textContent = msg; 
        t.classList.add('show');
        
        clearTimeout(toastTimer); 
        toastTimer = setTimeout(() => t.classList.remove('show'), 3000);

    }

    // Handle restock button clicks and send the selected product ID to the server.
    $('lowBody').addEventListener('click', e => {

        const btn = e.target.closest('.restock-btn'); 
        
            if (!btn) 
                
                return;
        
        btn.disabled = true; 
        btn.textContent = 'Working…';
        
        fetch('restock_handler.php?id=' + encodeURIComponent(btn.dataset.id))
            
            .then(r => r.json())
            .then(d => {

                if (!d.success) 
                    
                    throw new Error(d.message || 'Could not restock.');

                toast((d.name || 'Product') + ' restocked to ' + d.stock + ' units.'); 
                refresh(true);

            }
        
            )

            .catch(err => { 
                
                toast('Error: ' + err.message); 
                btn.disabled = false; 
                btn.textContent = 'Restock'; 
            
            }
        
            );

    }

    );

    // Redraw responsive charts when the dashboard container changes width.
    let resizeTimer, lastWidth = 0;
    new ResizeObserver(entries => {

        const w = Math.round(entries[0].contentRect.width);
        if (w === lastWidth) return; lastWidth = w;

        clearTimeout(resizeTimer); 
        resizeTimer = setTimeout(() => { 
            
            renderTrend(); 
            renderBranches(); 
            renderHours(); 
        
        }, 150);

    }

    ).observe(document.querySelector('.dash-body'));

    render();
    setInterval(() => refresh(false), REFRESH_MS);

    document.addEventListener('visibilitychange', () => { 
        
    
        if (!document.hidden) 
            
            refresh(false); 
        
    }

    );

}

)

();

</script>
<script>
/* Mobile and tablet sidebar open/close controls. */
/* Mobile / tablet drawer */
(function(){

  var b=document.body,btn=document.getElementById('menuBtn'),ov=document.getElementById('sbOverlay'),cl=document.getElementById('sbClose');

  if(!btn)
    
    return;

    // Update the sidebar state and accessibility labels.
    function setOpen(o) {
        
        b.classList.toggle('sb-open',o);
        btn.setAttribute('aria-expanded',o?'true':'false');
        btn.setAttribute('aria-label',o?'Close menu':'Open menu')

    }

        btn.addEventListener('click',function() {
            
            setOpen(!b.classList.contains('sb-open'))
        
        }
    
        );

    if(ov)ov.addEventListener('click',function() {
        
        setOpen(false)
    
    }

    );

    if(cl)cl.addEventListener('click',function() {
        
        setOpen(false)
    
    }

    );

        document.addEventListener('keydown',function(e) {
            
            if(e.key==='Escape')setOpen(false)
            
        }
    
        );

        document.querySelectorAll('#sidebar a.nav-item').forEach(function(a) {
            
            a.addEventListener('click',function() {
                
                setOpen(false)
            
            }
        
            )
        
        }
    
        );

        window.addEventListener('resize',function() {
            
            if(window.innerWidth>1024)
                
                setOpen(false)
            
        }
    
        );

}

)

();
</script>
<!-- Load the shared currency converter widget. -->
<?php include_once __DIR__ . '/currency-converter.php'; /* currency converter button */ ?>
<?php include_once __DIR__ . '/currency-converter.php'; /* currency converter button */ ?>
</body>
</html>