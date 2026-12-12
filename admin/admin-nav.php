<?php

    /**
     * admin-nav.php — ISANG sidebar menu para sa lahat ng admin pages.
     * Kailangan lang baguhin ito para magbago ang menu sa buong admin panel.
     *
     * Ginagamit sa loob ng <nav class="sb-nav"> ng bawat page:
     *     <?php include __DIR__ . '/admin-nav.php'; ?>
     *
     * Kailangan: nakainclude na ang admin-config.php (para sa $conn at $_SESSION).
     */

    $navPage  = basename($_SERVER['PHP_SELF']);
    $navOwner = ($_SESSION['admin']['role'] ?? '') === 'owner';
    $navAdmin = (int)($_SESSION['admin']['id'] ?? 0);

    // Aling dropdown ang bukas (ayon sa kasalukuyang page)
    $navOrdOpen  = in_array($navPage, ['admin-orders.php', 'admin-delivery.php'], true);
    $navInvOpen  = in_array($navPage, ['admin-inventory.php', 'admin-products.php'], true);
    $navCustOpen = in_array($navPage, ['admin-customers.php', 'admin-users.php'], true);
    $navHrOpen   = in_array($navPage, ['admin-attendance.php', 'admin-leave-overtime.php', 'admin-payroll.php'], true);

    // Pending delivery orders (badge ng Orders & Sales)
    $navDlvPending = 0;

    try {

        $navDlvPending = (int)$conn->query(
            
            " SELECT COUNT(*) c FROM orders 
              WHERE service_type='delivery' 
              AND status='pending'")->fetch_assoc()['c'];

    } catch (Throwable $e) { 
        
        $navDlvPending = 0; 
        
    }

    // Pending leave + overtime (badge ng HR & Payroll, Owner lang)
    $navHrPending = 0;

    if ($navOwner) {

        try {
            
            $navHrPending += (int)$conn->query("SELECT COUNT(*) c FROM leave_requests WHERE status='pending'")->fetch_assoc()['c'];
            $navHrPending += (int)$conn->query("SELECT COUNT(*) c FROM overtime_requests WHERE status='pending'")->fetch_assoc()['c'];

        } catch (Throwable $e) { 
            
            $navHrPending = 0; 
            
        }

    }

    // Sweldong Paid na hindi pa na-confirm (badge, hindi para sa Owner)
    $navToConfirm = 0;

    if (!$navOwner) {

        try {

            $conn->query("ALTER TABLE payroll ADD COLUMN IF NOT EXISTS received_at TIMESTAMP NULL DEFAULT NULL");
            $navToConfirm = (int)$conn->query("

                SELECT COUNT(*) c FROM payroll p
                JOIN employees e ON e.id = p.employee_id
                WHERE e.admin_id = $navAdmin AND p.status = 'paid' AND p.received_at IS NULL
            
            ")->fetch_assoc()['c'];

        } catch (Throwable $e) { 
            
            $navToConfirm = 0; 
            
        }

    }
    
?>
    <div class="sb-nav-label">Admin</div>

    <a href="admin-dashboard.php" class="nav-item <?= $navPage === 'admin-dashboard.php' ? 'active' : '' ?>">
        <span class="nav-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/></svg></span>
        Dashboard
    </a>
    <a href="admin-analytics.php" class="nav-item <?= $navPage === 'admin-analytics.php' ? 'active' : '' ?>">
        <span class="nav-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg></span>
        Analytics
    </a>

    <!-- ORDERS & SALES DROPDOWN -->
    <div class="nav-group <?= $navOrdOpen ? 'open has-active' : '' ?>">
        <button type="button" class="nav-item nav-toggle" aria-expanded="<?= $navOrdOpen ? 'true' : 'false' ?>">
            <span class="nav-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 0 1-8 0"/></svg></span>
            Orders &amp; Sales
            <span class="nav-badge js-pend" style="<?= $navDlvPending > 0 ? '' : 'display:none' ?>"><?= $navDlvPending ?></span>
            <span class="nav-chevron"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"/></svg></span>
        </button>
        <div class="nav-sub">
            <div class="nav-sub-inner">
                <a href="admin-orders.php" class="nav-item <?= $navPage === 'admin-orders.php' ? 'active' : '' ?>">
                    <span class="nav-icon"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg></span>
                    Overview
                </a>
                <a href="admin-delivery.php" class="nav-item <?= $navPage === 'admin-delivery.php' ? 'active' : '' ?>">
                    <span class="nav-icon"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="1" y="3" width="15" height="13"/><polygon points="16 8 20 8 23 11 23 16 16 16 16 8"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg></span>
                    Delivery Orders
                    <span class="nav-badge js-pend" style="<?= $navDlvPending > 0 ? '' : 'display:none' ?>"><?= $navDlvPending ?></span>
                </a>
            </div>
        </div>
    </div>

    <!-- INVENTORY DROPDOWN -->
    <div class="nav-group <?= $navInvOpen ? 'open has-active' : '' ?>">
        <button type="button" class="nav-item nav-toggle" aria-expanded="<?= $navInvOpen ? 'true' : 'false' ?>">
            <span class="nav-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M20.5 7.28a1 1 0 0 0-.5-.86L12.5 2.4a1 1 0 0 0-1 0L4 6.42a1 1 0 0 0-.5.86v9.44a1 1 0 0 0 .5.86l7.5 4.02a1 1 0 0 0 1 0l7.5-4.02a1 1 0 0 0 .5-.86z"/><polyline points="3.5 7.5 12 12.5 20.5 7.5"/><line x1="12" y1="22" x2="12" y2="12.5"/></svg></span>
            Inventory
            <span class="nav-chevron"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"/></svg></span>
        </button>
        <div class="nav-sub">
            <div class="nav-sub-inner">
                <a href="admin-inventory.php" class="nav-item <?= $navPage === 'admin-inventory.php' ? 'active' : '' ?>">
                    <span class="nav-icon"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg></span>
                    Overview
                </a>
                <a href="admin-products.php" class="nav-item <?= $navPage === 'admin-products.php' ? 'active' : '' ?>">
                    <span class="nav-icon"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="7" width="18" height="13" rx="2"/><path d="M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg></span>
                    Products
                </a>
            </div>
        </div>
    </div>

    <!-- CUSTOMERS & USERS DROPDOWN -->
    <div class="nav-group <?= $navCustOpen ? 'open has-active' : '' ?>">
        <button type="button" class="nav-item nav-toggle" aria-expanded="<?= $navCustOpen ? 'true' : 'false' ?>">
            <span class="nav-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg></span>
            Customers &amp; Users
            <span class="nav-chevron"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"/></svg></span>
        </button>
        <div class="nav-sub">
            <div class="nav-sub-inner">
                <a href="admin-customers.php" class="nav-item <?= $navPage === 'admin-customers.php' ? 'active' : '' ?>">
                    <span class="nav-icon"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3.5-7 8-7s8 3 8 7"/></svg></span>
                    Customers
                </a>
                <a href="admin-users.php" class="nav-item <?= $navPage === 'admin-users.php' ? 'active' : '' ?>">
                    <span class="nav-icon"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg></span>
                    User Management
                </a>
            </div>
        </div>
    </div>

    <!-- HR & PAYROLL DROPDOWN -->
    <div class="nav-group <?= $navHrOpen ? 'open has-active' : '' ?>">
        <button type="button" class="nav-item nav-toggle" aria-expanded="<?= $navHrOpen ? 'true' : 'false' ?>">
            <span class="nav-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg></span>
            HR &amp; Payroll
            <?php if ($navOwner && $navHrPending > 0): ?><span class="nav-badge"><?= $navHrPending ?></span><?php endif; ?>
            <span class="nav-chevron"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"/></svg></span>
        </button>
        <div class="nav-sub">
            <div class="nav-sub-inner">
                <a href="admin-attendance.php" class="nav-item <?= $navPage === 'admin-attendance.php' ? 'active' : '' ?>">
                    <span class="nav-icon"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><rect x="8" y="2" width="8" height="4" rx="1"/><polyline points="9 14 11 16 15 12"/></svg></span>
                    Attendance
                </a>
                <a href="admin-leave-overtime.php" class="nav-item <?= $navPage === 'admin-leave-overtime.php' ? 'active' : '' ?>">
                    <span class="nav-icon"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg></span>
                    Leave &amp; Overtime
                    <?php if ($navOwner && $navHrPending > 0): ?><span class="nav-badge"><?= $navHrPending ?></span><?php endif; ?>
                </a>
                <?php if ($navOwner): ?>
                <a href="admin-payroll.php" class="nav-item <?= $navPage === 'admin-payroll.php' ? 'active' : '' ?>">
                    <span class="nav-icon"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg></span>
                    Payroll &amp; Employees
                </a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if (!$navOwner): ?>
    <a href="receipt-payment-salary.php" class="nav-item <?= $navPage === 'receipt-payment-salary.php' ? 'active' : '' ?>">
        <span class="nav-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M4 2v20l3-2 2.5 2L12 20l2.5 2L17 20l3 2V2l-3 2-2.5-2L12 4 9.5 2 7 4z"/><line x1="8" y1="9" x2="16" y2="9"/><line x1="8" y1="13" x2="14" y2="13"/></svg></span>
        Receive Payment Salary
        <?php if ($navToConfirm > 0): ?><span class="nav-badge"><?= $navToConfirm ?></span><?php endif; ?>
    </a>
    <?php endif; ?>