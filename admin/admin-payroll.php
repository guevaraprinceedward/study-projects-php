<?php

    include 'admin-config.php';
    requireAdmin();
    requireRole(['owner']); // Only Owner can see payroll & assign roles

    $currentPage = basename($_SERVER['PHP_SELF']);
    $isOwner  = ($_SESSION['admin']['role'] ?? '') === 'owner';
    $invOpen  = in_array($currentPage, ['admin-inventory.php', 'admin-products.php']);
    $attOpen  = in_array($currentPage, ['admin-attendance.php', 'admin-leave-overtime.php']);

    $pendingCount = 0;

    if ($isOwner) {

        try {
            
            $pendingCount += (int)$conn->query("SELECT COUNT(*) c FROM leave_requests WHERE status='pending'")->fetch_assoc()['c'];
            $pendingCount += (int)$conn->query("SELECT COUNT(*) c FROM overtime_requests WHERE status='pending'")->fetch_assoc()['c'];
        
        } catch (Throwable $e) { 
            
            $pendingCount = 0; 
            
        }

    }

    // Ensure schema pieces exist (safe no-ops if already migrated)
    $conn->query("ALTER TABLE admins ADD COLUMN IF NOT EXISTS role VARCHAR(20) NOT NULL DEFAULT 'admin'");

    $conn->query("
        CREATE TABLE IF NOT EXISTS employees (
            id INT AUTO_INCREMENT PRIMARY KEY,
            admin_id INT DEFAULT NULL,
            user_id INT DEFAULT NULL,
            full_name VARCHAR(150) NOT NULL,
            role ENUM('owner','super_admin','admin','manager','staff') NOT NULL DEFAULT 'staff',
            position VARCHAR(100) DEFAULT NULL,
            branch VARCHAR(20) DEFAULT 'laguna',
            pay_type ENUM('daily','hourly','monthly') NOT NULL DEFAULT 'daily',
            rate DECIMAL(10,2) NOT NULL DEFAULT 0,
            date_hired DATE DEFAULT NULL,
            status ENUM('active','inactive') NOT NULL DEFAULT 'active',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        )
    
    ");

    $conn->query("

        CREATE TABLE IF NOT EXISTS payroll (
            id INT AUTO_INCREMENT PRIMARY KEY,
            employee_id INT NOT NULL,
            period_start DATE NOT NULL,
            period_end DATE NOT NULL,
            days_present INT DEFAULT 0,
            days_late INT DEFAULT 0,
            total_hours DECIMAL(7,2) DEFAULT 0,
            total_customers_served INT DEFAULT 0,
            base_pay DECIMAL(10,2) DEFAULT 0,
            deductions DECIMAL(10,2) DEFAULT 0,
            bonuses DECIMAL(10,2) DEFAULT 0,
            net_pay DECIMAL(10,2) DEFAULT 0,
            status ENUM('pending','approved','paid') NOT NULL DEFAULT 'pending',
            generated_by INT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    
    ");

    $conn->query("ALTER TABLE attendance ADD COLUMN IF NOT EXISTS actor_role VARCHAR(20) DEFAULT NULL");
    $conn->query("ALTER TABLE attendance ADD COLUMN IF NOT EXISTS shift_notes TEXT DEFAULT NULL");
    $conn->query("ALTER TABLE attendance ADD COLUMN IF NOT EXISTS customers_served INT DEFAULT NULL");

    // Seed employees from existing admins if empty
    $conn->query("

        INSERT INTO employees (admin_id, full_name, role, pay_type, rate, status)
        SELECT a.id, a.username, a.role, 'daily', 0, 'active'
        FROM admins a
        WHERE NOT EXISTS (SELECT 1 FROM employees e WHERE e.admin_id = a.id)
    
    ");

    // ── Fetch employees with linked attendance username (for user-linked staff) ─
    $employees = $conn->query("

        SELECT e.*, u.username AS linked_user
        FROM employees e
        LEFT JOIN users u ON u.id = e.user_id
        ORDER BY FIELD(e.role,'owner','super_admin','admin','manager','staff'), e.full_name ASC
    
    ")->fetch_all(MYSQLI_ASSOC);

    // All `users` rows not yet linked to an employee (candidates to add as staff)
    $unlinkedUsers = $conn->query("

        SELECT id, username FROM users u
        WHERE NOT EXISTS (SELECT 1 FROM employees e WHERE e.user_id = u.id)
        ORDER BY username ASC
    
    ")->fetch_all(MYSQLI_ASSOC);

    // Recent payroll runs
    $payrollRuns = $conn->query("
        
        SELECT p.*, e.full_name, e.role AS emp_role
        FROM payroll p
        JOIN employees e ON e.id = p.employee_id
        ORDER BY p.created_at DESC
        LIMIT 50
    
    ")->fetch_all(MYSQLI_ASSOC);

    $roleLabels = [
        
        'owner'=>'Owner',
        'super_admin'=>'Super Admin',
        'admin'=>'Admin',
        'manager'=>'Manager',
        'staff'=>'Staff'
        
    ];

    // Buod para sa mga stat card sa taas ng page
    $activeCount = 0;

    foreach ($employees as $emp) {

        if (($emp['status'] ?? '') === 'active') 
            
            $activeCount++;

    }

    $awaitingCount = 0;
    $paidTotal = 0.0;

    foreach ($payrollRuns as $pr) {

        if ($pr['status'] === 'paid') 
            
            $paidTotal += (float)$pr['net_pay'];

        else 
            
            $awaitingCount++;

    }
    
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Payroll & Employees — Admin</title>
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
        --sidebar-w:240px;
        --glass:rgba(255,255,255,.045);
        --glass-hi:rgba(255,255,255,.07);
        --glass-line:rgba(255,255,255,.10);
        --glass-shadow:0 14px 34px rgba(0,0,0,.26),inset 0 1px 0 rgba(255,255,255,.08);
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
        z-index:100
    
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
        transition:background 0.18s,color 0.18s
    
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

    /* MAIN */
    #mainContent {
        
        margin-left:var(--sidebar-w);
        flex:1;
        min-width:0;
        position:relative;
        z-index:1;
        display:flex;
        flex-direction:column;
        background:
            radial-gradient(560px 440px at 10% 8%,rgba(201,168,76,.08),transparent 70%),
            radial-gradient(600px 480px at 95% 60%,rgba(106,170,82,.05),transparent 70%)
    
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
        justify-content:space-between
    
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

    .topbar-user {
        
        font-size:12.5px;
        color:var(--muted)
    
    }

    .topbar-user span {
        
        color:var(--gold);
        font-weight:500
    
    }

    .page-body {
        
        width:100%;
        margin:0 auto;
        padding:28px 32px 60px;
        display:flex;
        flex-direction:column;
        gap:24px;
        max-width:1300px
    
    }

    /* ── Stat cards: pare-parehong laki, walang gradient ── */
    .stat-row {
        
        display:grid;
        grid-template-columns:repeat(4,minmax(0,1fr));
        gap:14px
    
    }

    .stat-card {
        
        align-items:center;
        text-align:center;
        --sc:var(--gold);
        height:112px;
        padding:16px 18px;
        display:flex;
        flex-direction:column;
        justify-content:space-between;
        background:var(--glass);
        border:1px solid var(--glass-line);
        border-radius:18px;
        box-shadow:var(--glass-shadow);
        -webkit-backdrop-filter:blur(18px) saturate(140%);
        backdrop-filter:blur(18px) saturate(140%);
        transition:transform .3s var(--ease),background .3s,border-color .3s
    
    }

    .stat-card:hover {
        
        transform:translateY(-3px);
        background:var(--glass-hi);
        border-color:color-mix(in srgb,var(--sc) 45%,transparent)
    
    }

    .stat-card.green {
        
        --sc:var(--green-lt)
    
    }

    .stat-card.amber {
        
        --sc:var(--amber)
    
    }

    .stat-card.blue {
        
        --sc:var(--blue)
    
    }

    .stat-label {
        
        justify-content:center;
        display:flex;
        align-items:center;
        gap:8px;
        font-size:10px;
        letter-spacing:.14em;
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
        font-size:32px;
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

    .section-hd {
        
        display:grid;
        grid-template-columns:1fr auto 1fr;
        align-items:center;
        gap:16px;
        margin-bottom:16px
    
    }

    .hd-right {
        
        display:flex;
        align-items:center;
        gap:14px
    
    }

    .hd-right .section-hd-line {
        
        flex:1
    
    }

    .section-hd-line {
        
        flex:1;
        height:1px;
        background:rgba(255,255,255,.08)
    
    }

    .section-title {
        
        font-family:'Cormorant Garamond',serif;
        font-size:20px;
        font-weight:600;
        color:var(--cream)
    
    }

    .btn {
        
        display:inline-flex;
        align-items:center;
        gap:6px;
        padding:10px 18px;
        border-radius:12px;
        font-family:'Jost',sans-serif;
        font-size:12px;
        font-weight:500;
        letter-spacing:0.06em;
        text-transform:uppercase;
        cursor:pointer;
        transition:all 0.2s;
        border:1px solid transparent
    
    }

    .btn-green {
        
        background:rgba(74,122,58,.25);
        border-color:rgba(106,170,82,.5);
        color:var(--green-lt)
    
    }

    .btn-green:hover {
        
        background:var(--green);
        color:#fff
    
    }

    .btn-gold {
        
        background:rgba(201,168,76,0.12);
        border-color:rgba(201,168,76,.45);
        color:#e0c377
    
    }

    .btn-gold:hover {
        
        background:rgba(201,168,76,0.24)
    
    }

    .btn-muted {
        
        background:transparent;
        border-color:rgba(255,255,255,.12);
        color:#a6a390
    
    }

    .btn-muted:hover {
        
        border-color:rgba(201,168,76,.5);
        color:var(--gold)
    
    }

    /* ── Tables ── */
    .table-card {
        
        background:var(--glass);
        border:1px solid var(--glass-line);
        border-radius:18px;
        overflow:hidden;
        box-shadow:var(--glass-shadow);
        -webkit-backdrop-filter:blur(18px) saturate(140%);
        backdrop-filter:blur(18px) saturate(140%)
    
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
        text-align:center;
        border-bottom:1px solid rgba(255,255,255,.08);
        background:rgba(255,255,255,.02);
        font-weight:500;
        white-space:nowrap
    
    }

    tbody td {
        
        text-align:center;
        padding:13px 16px;
        font-size:13px;
        border-bottom:1px solid rgba(255,255,255,.06);
        vertical-align:middle
    
    }

    tbody tr {
        
        transition:background .2s;
        animation:rowIn .4s var(--ease) backwards
    
    }

    tbody tr:last-child td {
        
        border-bottom:none
    
    }

    tbody tr:hover {
        
        background:rgba(255,255,255,.04)
    
    }

    @keyframes rowIn {
        
        from {
            
            opacity:0;
            transform:translateY(6px)
        
        }
    
    }

    .empty-row td {
        
        text-align:center;
        color:var(--muted);
        padding:44px 16px;
        font-size:13px
    
    }

    .emp-cell {
        
        display:inline-flex;
        text-align:left;
        align-items:center;
        gap:12px
    
    }

    .avatar {
        
        width:36px;
        height:36px;
        flex:none;
        display:grid;
        place-items:center;
        border-radius:50%;
        font:700 16px 'Cormorant Garamond',serif;
        color:var(--gold);
        border:1px solid rgba(201,168,76,.35);
        background:rgba(201,168,76,.09)
    
    }

    .emp-name {
        
        font-weight:500;
        color:var(--cream)
    
    }

    .emp-sub {
        
        font-size:11px;
        color:var(--muted);
        margin-top:1px
    
    }

    .role-pill {
        
        display:inline-flex;
        padding:3px 10px;
        border-radius:20px;
        font-size:10px;
        font-weight:600;
        letter-spacing:0.06em;
        text-transform:uppercase
    
    }

    .role-pill.owner {
        
        background:rgba(201,168,76,0.14);
        color:var(--gold)
    
    }

    .role-pill.super_admin {
        
        background:rgba(192,57,43,0.12);
        color:#e05a5a
    
    }

    .role-pill.admin {
        
        background:rgba(59,130,246,0.1);
        color:#60a5fa
    
    }

    .role-pill.manager {
        
        background:rgba(74,122,58,0.12);
        color:var(--green-lt)
    
    }

    .role-pill.staff {
        
        background:rgba(255,255,255,0.06);
        color:#a6a390
    
    }

    .role-select,.pay-select,.rate-input {
        
        background:rgba(255,255,255,.04);
        border:1px solid rgba(255,255,255,.10);
        border-radius:10px;
        color:var(--text);
        font-family:'Jost',sans-serif;
        font-size:12px;
        padding:7px 10px;
        outline:none;
        color-scheme:dark;
        transition:border-color .2s,background .2s
    
    }

    .role-select:focus,.pay-select:focus,.rate-input:focus {
        
        border-color:rgba(201,168,76,.55);
        background:rgba(201,168,76,.05)
    
    }

    .role-select option,.pay-select option {
        
        background:#1a1a16;
        color:var(--cream)
    
    }

    .status-pill {
        
        display:inline-flex;
        align-items:center;
        gap:7px;
        padding:4px 11px;
        border-radius:20px;
        font-size:10px;
        font-weight:600;
        letter-spacing:0.06em;
        text-transform:uppercase
    
    }

    .status-pill::before {
        
        content:'';
        width:5px;
        height:5px;
        border-radius:50%;
        background:currentColor
    
    }

    .status-pill.pending {
        
        background:var(--amber-pale);
        color:var(--amber)
    
    }

    .status-pill.approved {
        
        background:rgba(59,130,246,0.1);
        color:#60a5fa
    
    }

    .status-pill.paid {
        
        background:rgba(74,122,58,0.12);
        color:var(--green-lt)
    
    }

    .money {
        
        color:var(--gold);
        font-family:'Cormorant Garamond',serif;
        font-size:17px;
        font-weight:700;
        white-space:nowrap
    
    }

    .action-btns {
        
        justify-content:center;
        display:flex;
        align-items:center;
        gap:6px;
        flex-wrap:wrap
    
    }

    .act-btn {
        
        padding:6px 12px;
        border-radius:10px;
        border:1px solid rgba(255,255,255,.12);
        background:transparent;
        color:#a6a390;
        font-family:'Jost',sans-serif;
        font-size:11.5px;
        cursor:pointer;
        transition:all 0.18s;
        white-space:nowrap
    
    }

    .act-btn:hover {
        
        border-color:rgba(201,168,76,.5);
        color:#e0c377;
        background:rgba(201,168,76,.08)
    
    }

    .act-btn.danger:hover {
        
        border-color:rgba(192,57,43,0.4);
        color:#e05a5a;
        background:var(--red-pale)
    
    }

    /* ── Modals ── */
    .modal-overlay {
        
        position:fixed;
        inset:0;
        background:rgba(0,0,0,0.72);
        -webkit-backdrop-filter:blur(8px);
        backdrop-filter:blur(8px);
        z-index:400;
        display:flex;
        align-items:center;
        justify-content:center;
        padding:20px;
        opacity:0;
        pointer-events:none;
        transition:opacity 0.3s ease
    
    }

    .modal-overlay.show {
        
        opacity:1;
        pointer-events:all
    
    }

    .modal {
        
        background:rgba(22,22,18,.94);
        -webkit-backdrop-filter:blur(24px);
        backdrop-filter:blur(24px);
        border:1px solid rgba(255,255,255,.12);
        border-radius:22px;
        box-shadow:0 40px 90px rgba(0,0,0,.6),inset 0 1px 0 rgba(255,255,255,.07);
        width:100%;
        max-width:520px;
        max-height:calc(100vh - 40px);
        overflow-y:auto;
        padding:28px;
        transform:translateY(20px) scale(.98);
        transition:transform 0.45s var(--ease)
    
    }

    .modal-overlay.show .modal {
        
        transform:none
    
    }

    .modal h3 {
        
        text-align:center;
        font-family:'Cormorant Garamond',serif;
        font-size:24px;
        color:var(--cream);
        margin-bottom:18px
    
    }

    .form-group {
        
        margin-bottom:14px;
        display:flex;
        flex-direction:column;
        gap:6px
    
    }

    .form-label {
        
        font-size:11px;
        letter-spacing:0.1em;
        text-transform:uppercase;
        color:var(--muted)
    
    }

    .form-input,.form-select {
        
        background:rgba(255,255,255,.04);
        border:1px solid rgba(255,255,255,.10);
        border-radius:12px;
        padding:10px 14px;
        font-family:'Jost',sans-serif;
        font-size:13px;
        color:var(--text);
        outline:none;
        width:100%;
        color-scheme:dark;
        transition:border-color .2s,background .2s,box-shadow .2s
    
    }

    .form-input:focus,.form-select:focus {
        
        border-color:rgba(201,168,76,.55);
        background:rgba(201,168,76,.05);
        box-shadow:0 0 0 3px rgba(201,168,76,.08)
    
    }

    .form-select option {
        
        background:#1a1a16;
        color:var(--cream)
    
    }

    .form-row {
        
        display:grid;
        grid-template-columns:1fr 1fr;
        gap:12px
    
    }

    .modal-note {
        
        text-align:center;
        font-size:12px;
        color:var(--muted);
        line-height:1.6;
        padding:12px 14px;
        border-radius:12px;
        border:1px solid rgba(255,255,255,.08);
        background:rgba(255,255,255,.03)
    
    }

    .modal-footer {
        
        display:flex;
        justify-content:center;
        gap:10px;
        margin-top:20px
    
    }

    #toast {
        
        position:fixed;
        bottom:28px;
        left:50%;
        z-index:999;
        background:rgba(26,26,22,.92);
        -webkit-backdrop-filter:blur(14px);
        backdrop-filter:blur(14px);
        border:1px solid rgba(201,168,76,.4);
        border-radius:14px;
        padding:13px 20px;
        font-size:13px;
        color:var(--cream);
        box-shadow:0 18px 40px rgba(0,0,0,.45);
        transform:translate(-50%,16px);
        opacity:0;
        transition:all 0.35s var(--ease);
        pointer-events:none;
        max-width:340px
    
    }

    #toast.show {
        
        transform:translate(-50%,0);
        opacity:1
    
    }

    @media(max-width:1100px) {
        
        .stat-row {
            
            grid-template-columns:repeat(2,minmax(0,1fr))
        
        }
    
    }

    @media(max-width:900px) {
        
        .form-row {
            
            grid-template-columns:1fr
        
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

        .stat-card {
            
            height:100px;
            padding:14px
        
        }

        .stat-value {
            
            font-size:28px
        
        }
    
    }

    @media(prefers-reduced-motion:reduce) {
        
        *,*::before,*::after {
            
            animation-duration:.01ms!important;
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
        <div><div class="topbar-sub">Owner Only</div><div class="topbar-title">Payroll & Employees</div></div>
        <div class="topbar-user">Logged in as <span><?= htmlspecialchars($_SESSION['admin']['username']) ?></span> (Owner)</div>
    </div>

    <div class="page-body">

        <!-- SUMMARY -->
        <div class="stat-row">
            <div class="stat-card">
                <div class="stat-label">Employees</div>
                <div class="stat-value"><?= count($employees) ?></div>
                <div class="stat-sub">on the roster</div>
            </div>
            <div class="stat-card green">
                <div class="stat-label">Active</div>
                <div class="stat-value"><?= $activeCount ?></div>
                <div class="stat-sub"><?= count($employees) - $activeCount ?> inactive</div>
            </div>
            <div class="stat-card amber">
                <div class="stat-label">Awaiting payment</div>
                <div class="stat-value"><?= $awaitingCount ?></div>
                <div class="stat-sub">pending or approved payroll</div>
            </div>
            <div class="stat-card blue">
                <div class="stat-label">Paid out</div>
                <div class="stat-value">₱<?= number_format($paidTotal, 0) ?></div>
                <div class="stat-sub">from the latest 50 runs</div>
            </div>
        </div>

        <!-- EMPLOYEES -->
        <div>
            <div class="section-hd">
                <div class="section-hd-line"></div>
                <div class="section-title">Employees & Roles</div>
                <div class="hd-right">
                    <div class="section-hd-line"></div>
                    <button class="btn btn-green" onclick="openAddEmployee()">+ Add Employee</button>
                </div>
            </div>
            <div class="table-card">
                <div class="table-scroll">
                <table>
                    <thead><tr><th>Name</th><th>Role</th><th>Position</th><th>Pay Type</th><th>Rate</th><th>Status</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php if (empty($employees)): ?>
                        <tr class="empty-row"><td colspan="7">No employees yet. Click "Add Employee" to start.</td></tr>
                    <?php else: foreach ($employees as $e): ?>
                        <tr>
                            <td>
                                <div class="emp-cell">
                                    <span class="avatar"><?= htmlspecialchars(mb_strtoupper(mb_substr($e['full_name'], 0, 1))) ?></span>
                                    <div>
                                        <div class="emp-name"><?= htmlspecialchars($e['full_name']) ?></div>
                                        <?php if ($e['linked_user']): ?><div class="emp-sub">kiosk login: <?= htmlspecialchars($e['linked_user']) ?></div><?php endif; ?>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <select class="role-select" onchange="updateEmployee(<?= $e['id'] ?>,'role',this.value)">
                                    <?php foreach ($roleLabels as $rv=>$rl): ?>
                                    <option value="<?= $rv ?>" <?= $e['role']===$rv?'selected':'' ?>><?= $rl ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td><?= htmlspecialchars($e['position'] ?? '—') ?></td>
                            <td>
                                <select class="pay-select" onchange="updateEmployee(<?= $e['id'] ?>,'pay_type',this.value)">
                                    <option value="daily" <?= $e['pay_type']==='daily'?'selected':'' ?>>Daily</option>
                                    <option value="hourly" <?= $e['pay_type']==='hourly'?'selected':'' ?>>Hourly</option>
                                    <option value="monthly" <?= $e['pay_type']==='monthly'?'selected':'' ?>>Monthly</option>
                                </select>
                            </td>
                            <td>
                                <input type="number" class="rate-input" style="width:90px" value="<?= $e['rate'] ?>" step="0.01" min="0"
                                       onchange="updateEmployee(<?= $e['id'] ?>,'rate',this.value)">
                            </td>
                            <td><span class="status-pill <?= $e['status']==='active'?'paid':'pending' ?>"><?= ucfirst($e['status']) ?></span></td>
                            <td>
                                <div class="action-btns">
                                    <button class="act-btn" onclick="openGenerate(<?= $e['id'] ?>, '<?= htmlspecialchars(addslashes($e['full_name'])) ?>')">Generate Payroll</button>
                                    <button class="act-btn danger" onclick="deleteEmployee(<?= $e['id'] ?>)">Remove</button>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
                </div>
            </div>
        </div>

        <!-- PAYROLL RUNS -->
        <div>
            <div class="section-hd">
                <div class="section-hd-line"></div>
                <div class="section-title">Payroll History</div>
                <div class="section-hd-line"></div>
            </div>
            <div class="table-card">
                <div class="table-scroll">
                <table>
                    <thead><tr><th>Employee</th><th>Period</th><th>Days Present</th><th>Late</th><th>Hours</th><th>Customers Served</th><th>Net Pay</th><th>Status</th><th>Action</th></tr></thead>
                    <tbody>
                    <?php if (empty($payrollRuns)): ?>
                        <tr class="empty-row"><td colspan="9">No payroll generated yet.</td></tr>
                    <?php else: foreach ($payrollRuns as $p): ?>
                        <tr>
                            <td>
                                <div class="emp-cell">
                                    <span class="avatar"><?= htmlspecialchars(mb_strtoupper(mb_substr($p['full_name'], 0, 1))) ?></span>
                                    <div>
                                        <div class="emp-name"><?= htmlspecialchars($p['full_name']) ?></div>
                                        <div style="margin-top:3px"><span class="role-pill <?= $p['emp_role'] ?>"><?= $roleLabels[$p['emp_role']] ?? $p['emp_role'] ?></span></div>
                                    </div>
                                </div>
                            </td>
                            <td style="color:var(--muted);font-size:12px;white-space:nowrap"><?= date('M j', strtotime($p['period_start'])) ?> – <?= date('M j, Y', strtotime($p['period_end'])) ?></td>
                            <td><?= $p['days_present'] ?></td>
                            <td style="color:<?= $p['days_late']>0?'#e05a5a':'var(--muted)' ?>"><?= $p['days_late'] ?></td>
                            <td><?= $p['total_hours'] ?>h</td>
                            <td><?= (int)$p['total_customers_served'] ?></td>
                            <td><span class="money">₱<?= number_format($p['net_pay'],2) ?></span></td>
                            <td><span class="status-pill <?= $p['status'] ?>"><?= ucfirst($p['status']) ?></span></td>
                            <td>
                                <?php if ($p['status'] !== 'paid'): ?>
                                <button class="act-btn" onclick="advancePayroll(<?= $p['id'] ?>)">Mark <?= $p['status']==='pending'?'Approved':'Paid' ?></button>
                                <?php else: ?>
                                <span style="font-size:11px;color:var(--muted)">✓ Done</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
                </div>
            </div>
        </div>

    </div>
</div>

<!-- ADD EMPLOYEE MODAL -->
<div class="modal-overlay" id="addModal" onclick="if(event.target===this)closeAdd()">
    <div class="modal">
        <h3>Add Employee</h3>
        <div class="form-group">
            <label class="form-label">Full Name</label>
            <input class="form-input" id="ne_name" type="text" placeholder="Juan Dela Cruz">
        </div>
        <div class="form-row">
            <div class="form-group">
                <label class="form-label">Role</label>
                <select class="form-select" id="ne_role">
                    <option value="staff">Staff</option>
                    <option value="manager">Manager</option>
                    <option value="admin">Admin</option>
                    <option value="super_admin">Super Admin</option>
                    <option value="owner">Owner</option>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label">Position</label>
                <input class="form-input" id="ne_position" type="text" placeholder="Barista">
            </div>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label class="form-label">Pay Type</label>
                <select class="form-select" id="ne_pay_type">
                    <option value="daily">Daily</option>
                    <option value="hourly">Hourly</option>
                    <option value="monthly">Monthly</option>
                </select>
            </div>
            <div class="form-group">
                <label class="form-label">Rate (₱)</label>
                <input class="form-input" id="ne_rate" type="number" step="0.01" min="0" placeholder="0.00">
            </div>
        </div>
        <div class="form-group">
            <label class="form-label">Link to existing kiosk/user account (optional)</label>
            <select class="form-select" id="ne_user_id">
                <option value="">— None —</option>
                <?php foreach ($unlinkedUsers as $u): ?>
                <option value="<?= $u['id'] ?>"><?= htmlspecialchars($u['username']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="modal-footer">
            <button class="btn btn-muted" onclick="closeAdd()">Cancel</button>
            <button class="btn btn-green" onclick="saveEmployee()">Save Employee</button>
        </div>
    </div>
</div>

<!-- GENERATE PAYROLL MODAL -->
<div class="modal-overlay" id="genModal" onclick="if(event.target===this)closeGen()">
    <div class="modal">
        <h3>Generate Payroll — <span id="gen_emp_name"></span></h3>
        <div class="form-row">
            <div class="form-group">
                <label class="form-label">Period Start</label>
                <input class="form-input" id="gen_start" type="date">
            </div>
            <div class="form-group">
                <label class="form-label">Period End</label>
                <input class="form-input" id="gen_end" type="date">
            </div>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label class="form-label">Bonuses (₱)</label>
                <input class="form-input" id="gen_bonus" type="number" step="0.01" value="0">
            </div>
            <div class="form-group">
                <label class="form-label">Deductions (₱)</label>
                <input class="form-input" id="gen_deduction" type="number" step="0.01" value="0">
            </div>
        </div>
        <p class="modal-note">
            Days present, lates, hours worked and total customers served will be pulled automatically
            from this employee's Attendance records within the period you pick.
        </p>
        <div class="modal-footer">
            <button class="btn btn-muted" onclick="closeGen()">Cancel</button>
            <button class="btn btn-gold" onclick="generatePayroll()">Compute & Save</button>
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

    let genEmployeeId = null;

    function openAddEmployee() { 
        
        document.getElementById('addModal').classList.add('show'); 
    
    }

    function closeAdd() { 
        
        document.getElementById('addModal').classList.remove('show'); 
    
    }

    function openGenerate(id, name) {

        genEmployeeId = id;
        
        document.getElementById('gen_emp_name').textContent = name;
        document.getElementById('genModal').classList.add('show');
    
    }

    function closeGen() { 
        
        document.getElementById('genModal').classList.remove('show'); 
        
        genEmployeeId = null; 
    
    }

    let toastTimer;

    function showToast(msg) {
        
        const t = document.getElementById('toast');
        
        t.textContent = msg;
        t.classList.add('show');
        
        clearTimeout(toastTimer);
        
        toastTimer = setTimeout(() => t.classList.remove('show'), 2800);

    }

    function saveEmployee() {

        const fd = new FormData();
        
        fd.append('action','add_employee');
        fd.append('full_name', document.getElementById('ne_name').value.trim());
        fd.append('role', document.getElementById('ne_role').value);
        fd.append('position', document.getElementById('ne_position').value.trim());
        fd.append('pay_type', document.getElementById('ne_pay_type').value);
        fd.append('rate', document.getElementById('ne_rate').value || 0);
        fd.append('user_id', document.getElementById('ne_user_id').value);
        
        if (!fd.get('full_name')) { 
            
            showToast('Pakilagay ang pangalan.'); 
            
            return; 
        
        }

        fetch('payroll_handler.php', { method:'POST', body: fd })
            
            .then(r => r.json()).then(d => {
                
                if (d.success) { 
                    
                    showToast('Employee added.'); 
                    setTimeout(() => location.reload(), 700); 
                
                }

                else showToast(d.message || 'Failed to add employee.');

            }).catch(() => showToast('Network error.'));
    
    }

    function updateEmployee(id, field, value) {

        const fd = new FormData();
        
        fd.append('action','update_employee');
        fd.append('id', id);
        fd.append('field', field);
        fd.append('value', value);
        
        fetch('payroll_handler.php', { method:'POST', body: fd })
            
            .then(r => r.json()).then(d => {
                
                if (d.success) 
                    
                    showToast('Saved.');
                
                else showToast(d.message || 'Update failed.');

            }).catch(() => showToast('Network error.'));
    
    }

    function deleteEmployee(id) {

        if (!confirm('Remove this employee record? Payroll history stays but the employee is delisted.')) 
            
            return;

        const fd = new FormData();
        
        fd.append('action','delete_employee');
        fd.append('id', id);
        
        fetch('payroll_handler.php', { method:'POST', body: fd })
            
            .then(r => r.json()).then(d => {
                
                if (d.success) { 
                    
                    showToast('Removed.'); 
                    setTimeout(() => location.reload(), 600); 
                
                }

                else showToast(d.message || 'Failed.');

            }).catch(() => showToast('Network error.'));
    
    }

    function generatePayroll() {

        const start = document.getElementById('gen_start').value;
        const end = document.getElementById('gen_end').value;
        
        if (!start || !end) { 
            
            showToast('Pumili ng date range.'); 
            
            return; 
        
        }
        
        const fd = new FormData();
        
        fd.append('action','generate_payroll');
        fd.append('employee_id', genEmployeeId);
        fd.append('period_start', start);
        fd.append('period_end', end);
        fd.append('bonuses', document.getElementById('gen_bonus').value || 0);
        fd.append('deductions', document.getElementById('gen_deduction').value || 0);
        
        fetch('payroll_handler.php', { method:'POST', body: fd })
            
            .then(r => r.json()).then(d => {

                if (d.success) { 
                    
                    showToast('Payroll generated: ₱' + d.net_pay); 
                    setTimeout(() => location.reload(), 900); 
                
                }

                else showToast(d.message || 'Failed to generate payroll.');

            }).catch(() => showToast('Network error.'));
    
    }

    function advancePayroll(id) {

        const fd = new FormData();
        
        fd.append('action','advance_payroll');
        fd.append('id', id);
        
        fetch('payroll_handler.php', { method:'POST', body: fd })
            
            .then(r => r.json()).then(d => {
                
                if (d.success) { 
                    
                    showToast('Status updated.'); 
                    setTimeout(() => location.reload(), 600); 
                
                }

                else showToast(d.message || 'Failed.');

            }).catch(() => showToast('Network error.'));

    }

    document.addEventListener('keydown', e => {

        if (e.key === 'Escape') { 
            
            closeAdd(); 
            closeGen(); 
        
        }

    });
    
</script>
</body>

<?php include __DIR__ . '/payroll-profile.php'; ?>
</html>