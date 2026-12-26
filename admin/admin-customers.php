<?php

    include 'admin-config.php';
    requireAdmin();

    $currentPage = basename($_SERVER['PHP_SELF']);
    $isOwner = ($_SESSION['admin']['role'] ?? '') === 'owner';
    
    /* Used by admin-nav.php */
    $ordOpen = in_array($currentPage, ['admin-orders.php', 'admin-delivery.php']);
    $invOpen = in_array($currentPage, ['admin-inventory.php', 'admin-products.php']);
    $attOpen = in_array($currentPage, ['admin-attendance.php', 'admin-leave-overtime.php']);

    function countOf($sql) {
        
        global $conn;
        
        try { 
            
            return (int)$conn->query($sql)->fetch_assoc()['c']; 
            
        } catch (Throwable $e) { 
            
            return 0; 
            
        }

    }

    $pendingCount = $isOwner
        ? countOf("SELECT COUNT(*) c FROM leave_requests WHERE status='pending'") + countOf("SELECT COUNT(*) c FROM overtime_requests WHERE status='pending'")
        : 0;

    $dlvPendingCount = countOf("SELECT COUNT(*) c FROM orders WHERE service_type='delivery' AND status='pending'");

    $toConfirm = 0;
    
    if (!$isOwner) {
        
        try { 
            
            $conn->query("ALTER TABLE payroll ADD COLUMN IF NOT EXISTS received_at TIMESTAMP NULL DEFAULT NULL"); 
            
        } catch (Throwable $e) {}
        
        $myId = (int)($_SESSION['admin']['id'] ?? 0);
        $toConfirm = countOf("SELECT COUNT(*) c FROM payroll p JOIN employees e ON e.id = p.employee_id
            WHERE e.admin_id = $myId AND p.status = 'paid' AND p.received_at IS NULL");
    
    }

    $conn->query("ALTER TABLE orders ADD COLUMN IF NOT EXISTS status VARCHAR(50) DEFAULT 'pending'");
    $conn->query("ALTER TABLE orders ADD COLUMN IF NOT EXISTS branch VARCHAR(20) DEFAULT 'laguna'");

    $customers = $conn->query("
        
        SELECT u.id, u.username,
            COUNT(DISTINCT o.id) AS total_orders,
            COALESCE(SUM(oi.quantity * oi.price), 0) AS total_spent,
            MAX(o.created_at) AS last_order,
            MIN(o.created_at) AS first_order
        FROM users u
        LEFT JOIN orders o ON o.user_id = u.id AND o.status != 'cancelled'
        LEFT JOIN order_items oi ON oi.order_id = o.id
        GROUP BY u.id
        ORDER BY total_spent DESC
    
    ")->fetch_all(MYSQLI_ASSOC);

    $prodAgg = $conn->query("
        
        SELECT o.user_id, p.name, SUM(oi.quantity) AS qty
        FROM order_items oi
        JOIN orders o ON o.id = oi.order_id
        JOIN products p ON p.id = oi.product_id
        WHERE o.status != 'cancelled' AND o.user_id IS NOT NULL
        GROUP BY o.user_id, p.id, p.name
        ORDER BY qty DESC
    
    ")->fetch_all(MYSQLI_ASSOC);

    $favoriteByUser = [];

    foreach ($prodAgg as $row) 
        
        $favoriteByUser[$row['user_id']] ??= $row['name'];

    $totalCustomers  = count($customers);
    $activeCustomers = count(array_filter($customers, fn($c) => $c['total_orders'] > 0));
    $totalRevenue    = array_sum(array_column($customers, 'total_spent'));
    $avgSpend        = $activeCustomers > 0 ? $totalRevenue / $activeCustomers : 0;
    $monthStart      = date('Y-m-01');

    $newThisMonth = countOf("

        SELECT COUNT(*) AS c FROM users u
        WHERE EXISTS (SELECT 1 FROM orders o WHERE o.user_id = u.id AND o.created_at >= '$monthStart')
        AND NOT EXISTS (SELECT 1 FROM orders o2 WHERE o2.user_id = u.id AND o2.created_at < '$monthStart')
    
    ");

    $topSpender = $customers[0]['username'] ?? '—';

    function e($v) { 
        
        return htmlspecialchars((string)$v, ENT_QUOTES); 
        
    }

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Customer Management — SIPPERÉ Café</title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@600;700&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
<style>
    
    *,*::before,*::after {
        
        box-sizing:border-box;
        margin:0;
        padding:0
    
    }

    :root {
        
        --bg:#0c0d0c;
        --glass:rgba(255,255,255,.045);
        --border:rgba(255,255,255,.09);
        --gold:#c9a84c;
        --green-lt:#7fc466;
        --cream:#f6f1e3;
        --text:#ebe8de;
        --muted:#9a988a;
        --blur:blur(22px) saturate(140%);
        --edge:inset 0 1px 0 rgba(255,255,255,.07),0 18px 40px -24px rgba(0,0,0,.8);
        --sidebar-w:240px;
        color-scheme:dark
    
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
        position:fixed;inset:0;
        pointer-events:none;
        background:radial-gradient(circle at 30% 12%,rgba(201,168,76,.13),transparent 34%),radial-gradient(circle at 88% 78%,rgba(106,170,82,.08),transparent 32%)
    
    }

    #sidebar {
        
        position:fixed;
        top:0;
        left:0;
        height:100vh;
        height:100dvh;
        width:var(--sidebar-w);
        display:flex;
        flex-direction:column;
        z-index:200;
        overflow:hidden;
        background:rgba(18,19,17,.82);
        backdrop-filter:var(--blur);
        border-right:1px solid var(--border);
        transition:.3s
    
    }

    .sb-brand {
        
        display:flex;
        align-items:center;
        gap:12px;
        padding:20px 16px;
        border-bottom:1px solid var(--border)
    
    }

    .sb-icon {
        
        width:36px;
        height:36px;
        border:1px solid rgba(192,57,43,.4);
        border-radius:50%;
        display:grid;
        place-items:center
    
    }

    .sb-title,.topbar-title,.section-title,.stat-value,.profile-name {
        
        font-family:'Cormorant Garamond',serif;
        font-weight:700;
        color:var(--cream)
    
    }

    .sb-title span {
        
        color:#e05a5a
    
    }

    .sb-sub,.sb-nav-label {
        
        font-size:10px;
        letter-spacing:.14em;
        text-transform:uppercase;
        color:var(--muted)
    
    }

    .sb-nav {
            
        flex:1;
        padding:14px 10px;
        display:flex;
        flex-direction:column;
        gap:2px;
        overflow-y:auto;
        scrollbar-width:thin;
        scrollbar-color:transparent transparent
    
    }

    .sb-nav:hover {
        
        scrollbar-color:rgba(255,255,255,.12) transparent
    
    }

    .sb-nav>* {
        
        flex-shrink:0
    
    }

    .sb-nav-label {
        
        padding:10px 10px 4px
    
    }

    .sb-footer {
        
        padding:10px;
        border-top:1px solid var(--border)
    
    }

    .nav-item {
        
        display:flex;
        align-items:center;
        gap:12px;
        padding:11px 12px;
        border-radius:10px;
        text-decoration:none;
        color:var(--muted);
        font-size:13.5px;
        white-space:nowrap;
        transition:.2s
    
    }

    .nav-item:hover {
        
        background:rgba(255,255,255,.05);
        color:var(--text)
    
    }

    .nav-item.active {
        
        background:rgba(192,57,43,.12);
        color:#e05a5a
    
    }

    .nav-item.logout,.nav-group.has-active>.nav-toggle {
        
        color:#e05a5a
    
    }

    .nav-icon {
        
        width:20px;
        height:20px;
        display:grid;
        place-items:center;
        flex-shrink:0
    
    }

    .nav-badge {
        
        margin-left:auto;
        background:#c0392b;
        color:#fff;
        border-radius:10px;
        padding:1px 7px;
        font-size:10px
    
    }

    .nav-toggle {
        
        width:100%;
        background:none;
        border:none;
        font-family:inherit;
        cursor:pointer;
        text-align:left
    
    }

    .nav-chevron {
        
        margin-left:auto;
        display:flex;
        transition:transform .3s
    
    }

    .nav-group.open>.nav-toggle .nav-chevron {
        
        transform:rotate(180deg)
    
    }

    .nav-group.open>.nav-toggle .nav-badge {
        
        display:none
    
    }

    .nav-sub {
        
        display:grid;
        grid-template-rows:0fr;
        transition:grid-template-rows .35s
    
    }

    .nav-group.open>.nav-sub {
        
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
        transition:.35s
    
    }

    .nav-group.open>.nav-sub>.nav-sub-inner {
        
        visibility:visible;
        opacity:1
    
    }

    .nav-sub .nav-item {
        
        padding:9px 12px 9px 18px;
        font-size:13px
    
    }

    .nav-sub .nav-icon svg {
        
        width:15px;
        height:15px
    
    }

    #mainContent {
        
        margin-left:var(--sidebar-w);
        flex:1;
        min-width:0;
        position:relative;
        z-index:1
    
    }

    .topbar {
        
        position:sticky;
        top:0;
        z-index:100;
        height:72px;
        padding:0 32px;
        display:flex;
        align-items:center;
        gap:12px;
        background:rgba(12,13,12,.6);
        backdrop-filter:var(--blur);
        border-bottom:1px solid var(--border)
    
    }

    .topbar-title {
        
        font-size:26px
    
    }
    
    .topbar-user {
        
        margin-left:auto;
        font-size:12.5px;
        color:var(--muted)
    
    }

    .topbar-user b {
        
        color:var(--gold);
        font-weight:500
    
    }

    .menu-btn {
        
        display:none;
        width:42px;
        height:42px;
        flex:none;
        border:1px solid var(--border);
        border-radius:10px;
        background:transparent;
        color:var(--cream);
        font-size:20px;
        cursor:pointer
    
    }

    .page-body {
        
        max-width:1300px;
        margin:0 auto;
        padding:28px 32px 60px;
        display:flex;
        flex-direction:column;
        gap:26px
    
    }

    .stat-row {
        
        display:grid;
        grid-template-columns:repeat(5,minmax(0,1fr));
        gap:14px
    
    }

    .stat-card,.table-card,.detail-block,.history-list {
        
        background:var(--glass);
        border:1px solid var(--border);
        border-radius:16px
    
    }

    .stat-card,.table-card {
        
        box-shadow:var(--edge);
        backdrop-filter:var(--blur)
    
    }

    .stat-card {
        
        padding:20px;
        min-height:108px;
        display:flex;
        flex-direction:column;
        justify-content:space-between;
        gap:10px;
        transition:.25s
    
    }

    .stat-card:hover {
        
        transform:translateY(-3px);
        border-color:rgba(201,168,76,.4)
    
    }

    .stat-label,.detail-label {
        
        font-size:12.5px;color:var(--muted)
    
    }
    
    .stat-value {

        font-size: 30px;
        line-height: 1.1;
        font-variant-numeric: lining-nums;
        overflow-wrap: anywhere;
    
    }

    .gold {
        
        color: var(--gold);
    
    }

    .stat-label {
        
        display: flex;
        align-items: center;
        gap: 10px;
    
    }

    .stat-icon {
        
        width: 36px;
        height: 36px;
        flex: none;
        display: grid;
        place-items: center;
        border-radius: 11px;
        color: var(--gold);
        background: rgba(201, 168, 76, .1);
        border: 1px solid rgba(201, 168, 76, .22);
    
    }


    .toolbar {
        
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        flex-wrap: wrap;
        margin-bottom: 14px;
    
    }

    .section-title {
        
        font-size: 22px;
    
    }

    #searchInput {

        width: min(320px, 100%);
        min-height: 44px;
        padding: 10px 16px;
        font: 13px 'Jost', sans-serif;
        color: var(--text);
        background: rgba(0, 0, 0, .24);
        border: 1px solid var(--border);
        border-radius: 12px;
        outline: none;
        transition: .2s;

    }

    #searchInput:focus {

        border-color: var(--gold);
        box-shadow: 0 0 0 3px rgba(201, 168, 76, .18);

    }


    .table-card {

        overflow-x: auto;

    }

    table {

        width: 100%;
        border-collapse: collapse;

    }

    th, td {

        padding: 14px 18px;
        text-align: left;
        border-bottom: 1px solid rgba(255, 255, 255, .055);

    }

    th {

        font-size: 12px;
        font-weight: 500;
        color: var(--muted);
        background: rgba(255, 255, 255, .025);
        white-space: nowrap;

    }

    td {

        font-size: 13px;

    }

    tbody tr:last-child td {

        border-bottom: none;

    }

    tbody tr {
        
        transition: background .2s;

    }

    tbody tr:hover {

        background: rgba(255, 255, 255, .035);

    }

    .empty {

        text-align: center;
        color: var(--muted);
        padding: 44px;

    }

    .sub {

        color: var(--muted);
        font-size: 12px;

    }

    .name {

        color: var(--cream);
        font-weight: 500;

    }

    .money {

        font: 700 17px 'Cormorant Garamond', serif;
        color: var(--gold);
        white-space: nowrap;

    }

    .cust-info {

        display: flex;
        align-items: center;
        gap: 12px;
        text-align: left;

    }

    .avatar {

        width: 42px;
        height: 42px;
        flex: none;
        border-radius: 50%;
        display: grid;
        place-items: center;
        font-weight: 600;
        color: var(--gold);
        background: rgba(201, 168, 76, .13);
        border: 1px solid rgba(201, 168, 76, .32);

    }

    .fav-pill, .order-status {

        display: inline-block;
        padding: 4px 11px;
        border-radius: 99px;
        font-size: 11.5px;
        border: 1px solid var(--border);

    }

    .fav-pill {

        background: rgba(201, 168, 76, .1);
        color: var(--gold);

    }

    .view-btn {

        padding: 8px 16px;
        border-radius: 10px;
        border: 1px solid var(--border);
        background: var(--glass);
        color: var(--text);
        font: 500 12.5px 'Jost', sans-serif;
        cursor: pointer;
        white-space: nowrap;
        transition: .2s;

    }

    .view-btn:hover {

        border-color: var(--gold);
        color: var(--gold);

    }

    .view-btn:active {

        transform: scale(.96);

    }

    button:focus-visible, a:focus-visible {

        outline: 2px solid var(--gold);
        outline-offset: 2px;

    }


    .modal-overlay {

        position: fixed;
        inset: 0;
        z-index: 400;
        display: flex;
        padding: 20px;
        background: rgba(0, 0, 0, .65);
        backdrop-filter: blur(8px);
        overflow-y: auto;
        opacity: 0;
        visibility: hidden;
        transition: .25s;

    }

    .modal-overlay.show {

        opacity: 1;
        visibility: visible;

    }

    .modal {

        width: 100%;
        max-width: 560px;
        margin: auto;
        padding: 28px;
        background: rgba(24, 26, 22, .94);
        border: 1px solid var(--border);
        border-radius: 22px;
        box-shadow: var(--edge);

    }

    .modal-close {

        float: right;
        width: 34px;
        height: 34px;
        border-radius: 50%;
        border: 1px solid var(--border);
        background: transparent;
        color: var(--muted);
        cursor: pointer;

    }

    .profile-hd {

        display: flex;
        align-items: center;
        gap: 14px;
        margin-bottom: 20px;

    }

    .profile-hd .avatar {

        width: 58px;
        height: 58px;
        font-size: 18px;

    }

    .profile-name {

        font-size: 24px;

    }

    .detail-row {

        display: grid;
        grid-template-columns: repeat(3, 1fr);
        gap: 10px;
        margin-bottom: 20px;

    }

    .detail-block {

        padding: 12px 14px;

    }

    .detail-val {

        margin-top: 4px;
        font-weight: 500;
        color: var(--cream);

    }

    .history-list {

        max-height: 280px;
        overflow-y: auto;
        margin-top: 10px;

    }

    .hist-row {

        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        padding: 12px 16px;
        font-size: 12.5px;
        border-bottom: 1px solid rgba(255, 255, 255, .055);

    }

    .order-status {

        margin-right: 10px;
        text-transform: capitalize;

    }

    .pending {

        color: #f0a63a;

    }

    .preparing {

        color: #7bb4fb;

    }

    .ready {

        color: var(--gold);

    }

    .completed {

        color: var(--green-lt);

    }

    .cancelled {

        color: #ee7b7b;

    }

    #sbShade {

        display: none;
        position: fixed;
        inset: 0;
        z-index: 199;
        background: rgba(0, 0, 0, .6);

    }


    @media (max-width: 1200px) {

        .stat-row {

            grid-template-columns: repeat(3, minmax(0, 1fr));

        }

    }

    @media (max-width: 1024px) {

        #sidebar {

            transform: translateX(-105%);
            visibility: hidden;

        }

        body.sb-open {

            overflow: hidden;

        }

        body.sb-open #sidebar {

            transform: none;
            visibility: visible;

        }

        body.sb-open #sbShade {

            display: block;

        }

        #mainContent {

            margin-left: 0;

        }

        .menu-btn {

            display: block;

        }

        .topbar {

            padding: 0 16px;

        }

    }

    @media (max-width: 768px) {

        .page-body {

            padding: 20px 14px 44px;
            width: 100%;

        }

        .stat-row {

            grid-template-columns: repeat(2, minmax(0, 1fr));

        }

        .topbar-user {

            display: none;

        }

        #searchInput {

            width: 100%;
            font-size: 16px;

        }

        .table-card {

            background: none;
            border: 0;
            box-shadow: none;
            backdrop-filter: none;

        }

        table, tbody, tr, td {

            display: block;

        }

        thead {

            display: none;

        }

        tbody tr {

            margin-bottom: 12px;
            padding: 8px 16px;
            background: var(--glass);
            border: 1px solid var(--border);
            border-radius: 16px;

        }

        td {

            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            padding: 10px 0;
            text-align: right;

        }

        td[data-label]::before {

            content: attr(data-label);
            color: var(--muted);
            font-size: 12px;

        }

        .detail-row {

            grid-template-columns: 1fr;

        }

    }

    @media (prefers-reduced-motion: reduce) {

        * {

            transition: none !important;

        }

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
<div id="sbShade"></div>

<div id="mainContent">
    <div class="topbar">
        <button type="button" class="menu-btn" id="menuBtn" aria-label="Menu">☰</button>
        <div class="topbar-title">Customer Management</div>
        <div class="topbar-user">Logged in as <b><?= e($_SESSION['admin']['username']) ?></b></div>
    </div>

    <div class="page-body">
        <div class="stat-row">
            <div class="stat-card"><div class="stat-label"><span class="stat-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/></svg></span>Total Customers</div><div class="stat-value"><?= $totalCustomers ?></div></div>
            <div class="stat-card"><div class="stat-label"><span class="stat-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4zM3 6h18M16 10a4 4 0 0 1-8 0"/></svg></span>Active Buyers</div><div class="stat-value"><?= $activeCustomers ?></div></div>
            <div class="stat-card"><div class="stat-label"><span class="stat-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M19 8v6M22 11h-6"/></svg></span>New This Month</div><div class="stat-value"><?= $newThisMonth ?></div></div>
            <div class="stat-card"><div class="stat-label"><span class="stat-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/></svg></span>Avg Spend / Customer</div><div class="stat-value gold">₱<?= number_format($avgSpend, 0) ?></div></div>
            <div class="stat-card"><div class="stat-label"><span class="stat-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 21h8M12 17v4M7 4h10v5a5 5 0 0 1-10 0zM17 5h3v2a3 3 0 0 1-3 3M7 5H4v2a3 3 0 0 0 3 3"/></svg></span>Top Spender</div><div class="stat-value gold"><?= e($topSpender) ?></div></div>
        </div>

        <div>
            <div class="toolbar">
                <div class="section-title">Customer Profiles</div>
                <input type="search" id="searchInput" placeholder="Search customers…" aria-label="Search customers" oninput="filterTable()">
            </div>
            <div class="table-card">
                <table id="custTable">
                    <thead><tr><th>Customer</th><th>Total Orders</th><th>Total Spent</th><th>Last Order</th><th>Favorite Product</th><th></th></tr></thead>
                    <tbody>
                    <?php if (!$customers): ?><tr><td colspan="6" class="empty">No customers yet.</td></tr><?php endif; ?>
                    <?php foreach ($customers as $c): $fav = $favoriteByUser[$c['id']] ?? null; ?>
                        <tr data-name="<?= e(mb_strtolower($c['username'])) ?>">
                            <td>
                                <div class="cust-info">
                                    <span class="avatar"><?= e(mb_strtoupper(mb_substr($c['username'], 0, 2))) ?></span>
                                    <div><div class="name"><?= e($c['username']) ?></div><div class="sub">ID #<?= $c['id'] ?></div></div>
                                </div>
                            </td>
                            <td data-label="Total Orders"><?= number_format($c['total_orders']) ?> orders</td>
                            <td data-label="Total Spent"><span class="money">₱<?= number_format($c['total_spent'], 2) ?></span></td>
                            <td data-label="Last Order" class="sub"><?= $c['last_order'] ? date('M d, Y', strtotime($c['last_order'])) : 'No orders yet' ?></td>
                            <td data-label="Favorite"><?= $fav ? '<span class="fav-pill">' . e($fav) . '</span>' : '<span class="sub">—</span>' ?></td>
                            <td><button class="view-btn" data-id="<?= $c['id'] ?>" data-name="<?= e($c['username']) ?>" data-orders="<?= (int)$c['total_orders'] ?>" data-spent="<?= (float)$c['total_spent'] ?>" data-fav="<?= e($fav ?? '—') ?>" onclick="openCustomer(this)">View Profile</button></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<div class="modal-overlay" id="custModal" onclick="if(event.target===this)closeCustomer()">
    <div class="modal">
        <button class="modal-close" onclick="closeCustomer()" aria-label="Close">✕</button>
        <div class="profile-hd">
            <span class="avatar" id="pAvatar"></span>
            <div><div class="profile-name" id="pName"></div><div class="sub" id="pSub"></div></div>
        </div>
        <div class="detail-row">
            <div class="detail-block"><div class="detail-label">Total Orders</div><div class="detail-val" id="pOrders"></div></div>
            <div class="detail-block"><div class="detail-label">Total Spent</div><div class="detail-val" id="pSpent"></div></div>
            <div class="detail-block"><div class="detail-label">Favorite Product</div><div class="detail-val" id="pFav"></div></div>
        </div>
        <div class="section-title">Order History</div>
        <div class="history-list" id="histList"></div>
    </div>
</div>

<script>

    const $ = id => document.getElementById(id);
    const esc = v => String(v).replace(/[&<>"']/g, c => '&#' + c.charCodeAt(0) + ';');
    const note = text => `<div class="empty">${text}</div>`;

    document.querySelectorAll('.nav-toggle').forEach(btn => btn.addEventListener('click', () => {

        btn.setAttribute('aria-expanded', btn.closest('.nav-group').classList.toggle('open'));
    
    }

    )

    );
    
    $('menuBtn').onclick = () => document.body.classList.add('sb-open');
    $('sbShade').onclick = () => document.body.classList.remove('sb-open');

    function filterTable() {

        const q = $('searchInput').value.toLowerCase();
        
        document.querySelectorAll('#custTable tbody tr[data-name]').forEach(r => {
            
            r.style.display = r.dataset.name.includes(q) ? '' : 'none';
        
        }
    
        );

    }

    let currentId = null;

    function openCustomer(btn) {

        const { id, name, orders, spent, fav } = btn.dataset;
        currentId = id;
        
        $('pAvatar').textContent = name.substring(0, 2).toUpperCase();
        $('pName').textContent = name;
        $('pSub').textContent = 'Customer ID #' + id;
        $('pOrders').textContent = orders + ' orders';
        $('pSpent').textContent = '₱' + Number(spent).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        $('pFav').textContent = fav;
        $('histList').innerHTML = note('Loading…');
        $('custModal').classList.add('show');

        fetch('customer_handler.php?action=get_orders&user_id=' + id)
            
            .then(r => r.json())
            
            .then(data => {
                
                if (currentId !== id) 
                    
                    return;
                
                if (!data.success || !data.orders || !data.orders.length) {
                    
                    $('histList').innerHTML = note('No order history yet.');
                    
                    return;
                
                }

                $('histList').innerHTML = data.orders.map(o => {
                    
                    const date = new Date(o.created_at).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
                    const branch = o.branch || 'laguna';
                    
                    return `<div class="hist-row">
                        <div><span class="sub">#ORD-${esc(String(o.id).padStart(4, '0'))}</span> · <b>${date}</b> · ${esc(branch.charAt(0).toUpperCase() + branch.slice(1))}</div>
                        <div><span class="order-status ${esc(o.status)}">${esc(o.status)}</span><span class="money">₱${parseFloat(o.total).toFixed(2)}</span></div>
                    </div>`;
                
                }
            
                ).join('');
            
            }
        
            )

            .catch(() => { 
                
                if (currentId === id) 
                    
                    $('histList').innerHTML = note('Failed to load history.'); 
                
            }
        
            );

    }

    function closeCustomer() { 
        
        $('custModal').classList.remove('show'); 
    
    }

    document.addEventListener('keydown', e => {
        
        if (e.key !== 'Escape') 
            
            return;
        
        closeCustomer();
        
        document.body.classList.remove('sb-open');
    
    }
    
    );

</script>
</body>
</html>