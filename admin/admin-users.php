<?php
    include 'admin-config.php';
    requireAdmin();
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));

    $currentPage = basename($_SERVER['PHP_SELF']);
    $isOwner = ($_SESSION['admin']['role'] ?? '') === 'owner';
    $invOpen = in_array($currentPage, ['admin-inventory.php', 'admin-products.php']);
    $attOpen = in_array($currentPage, ['admin-attendance.php', 'admin-leave-overtime.php']);

    $pendingCount = 0;
    if ($isOwner) {
        try {
            $pendingCount += (int)$conn->query("SELECT COUNT(*) c FROM leave_requests WHERE status='pending'")->fetch_assoc()['c'];
            $pendingCount += (int)$conn->query("SELECT COUNT(*) c FROM overtime_requests WHERE status='pending'")->fetch_assoc()['c'];
        } catch (Throwable $e) { $pendingCount = 0; }
    }

    if (isset($_POST['delete_user'])) {
        if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
            http_response_code(403);
            exit('Invalid request. Please reload the page.');
        }
        $delId = (int)$_POST['user_id'];
        $conn->query("DELETE oi FROM order_items oi JOIN orders o ON oi.order_id = o.id WHERE o.user_id = $delId");
        $conn->query("DELETE FROM orders WHERE user_id = $delId");
        $conn->query("DELETE FROM users WHERE id = $delId");
        $conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS is_banned TINYINT(1) DEFAULT 0");
        header("Location: admin-users.php?deleted=1");
        exit();
    }

    $conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS is_banned TINYINT(1) DEFAULT 0");

    $users = $conn->query("
        SELECT u.id, u.username,
            COUNT(DISTINCT o.id) AS total_orders,
            COALESCE(SUM(oi.quantity * oi.price), 0) AS total_spent,
            MAX(o.created_at) AS last_order
        FROM users u
        LEFT JOIN orders o ON o.user_id = u.id AND o.status != 'cancelled'
        LEFT JOIN order_items oi ON oi.order_id = o.id
        GROUP BY u.id
        ORDER BY u.id ASC
    ")->fetch_all(MYSQLI_ASSOC);

    $buyers  = count(array_filter($users, fn($u) => $u['total_orders'] > 0));
    $revenue = array_sum(array_column($users, 'total_spent'));

    function e($v) { return htmlspecialchars((string)$v, ENT_QUOTES); }
    function icon($d) { return '<span class="stat-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$d.'</svg></span>'; }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>User Management — Admin</title>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@600;700&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{--bg:#0c0d0c;--glass:rgba(255,255,255,.045);--border:rgba(255,255,255,.09);--gold:#c9a84c;--green-lt:#7fc466;--cream:#f6f1e3;--text:#ebe8de;--muted:#9a988a;--blur:blur(22px) saturate(140%);--edge:inset 0 1px 0 rgba(255,255,255,.07),0 18px 40px -24px rgba(0,0,0,.8);--sidebar-w:240px;color-scheme:dark}
body{font-family:'Jost',sans-serif;background:var(--bg);color:var(--text);min-height:100vh;display:flex;overflow-x:hidden}
body::before{content:'';position:fixed;inset:0;pointer-events:none;background:radial-gradient(circle at 30% 12%,rgba(201,168,76,.13),transparent 34%),radial-gradient(circle at 88% 78%,rgba(106,170,82,.08),transparent 32%)}

#sidebar{position:fixed;top:0;left:0;height:100vh;height:100dvh;width:var(--sidebar-w);display:flex;flex-direction:column;z-index:200;overflow:hidden;background:rgba(18,19,17,.82);backdrop-filter:var(--blur);border-right:1px solid var(--border);transition:.3s}
.sb-brand{display:flex;align-items:center;gap:12px;padding:20px 16px;border-bottom:1px solid var(--border)}
.sb-icon{width:36px;height:36px;border:1px solid rgba(192,57,43,.4);border-radius:50%;display:grid;place-items:center}
.sb-title,.topbar-title,.section-title,.stat-value,.profile-name{font-family:'Cormorant Garamond',serif;font-weight:700;color:var(--cream)}
.sb-title span{color:#e05a5a}
.sb-sub,.sb-nav-label{font-size:10px;letter-spacing:.14em;text-transform:uppercase;color:var(--muted)}
.sb-nav{flex:1;padding:14px 10px;display:flex;flex-direction:column;gap:2px;overflow-y:auto;scrollbar-width:thin;scrollbar-color:transparent transparent}
.sb-nav:hover{scrollbar-color:rgba(255,255,255,.12) transparent}
.sb-nav>*{flex-shrink:0}
.sb-nav-label{padding:10px 10px 4px}
.sb-footer{padding:10px;border-top:1px solid var(--border)}
.nav-item{display:flex;align-items:center;gap:12px;padding:11px 12px;border-radius:10px;text-decoration:none;color:var(--muted);font-size:13.5px;white-space:nowrap;transition:.2s}
.nav-item:hover{background:rgba(255,255,255,.05);color:var(--text)}
.nav-item.active{background:rgba(192,57,43,.12);color:#e05a5a}
.nav-item.logout,.nav-group.has-active>.nav-toggle{color:#e05a5a}
.nav-icon{width:20px;height:20px;display:grid;place-items:center;flex-shrink:0}
.nav-badge{margin-left:auto;background:#c0392b;color:#fff;border-radius:10px;padding:1px 7px;font-size:10px}
.nav-toggle{width:100%;background:none;border:none;font-family:inherit;cursor:pointer;text-align:left}
.nav-chevron{margin-left:auto;display:flex;transition:transform .3s}
.nav-group.open>.nav-toggle .nav-chevron{transform:rotate(180deg)}
.nav-group.open>.nav-toggle .nav-badge{display:none}
.nav-sub{display:grid;grid-template-rows:0fr;transition:grid-template-rows .35s}
.nav-group.open>.nav-sub{grid-template-rows:1fr}
.nav-sub-inner{overflow:hidden;min-height:0;display:flex;flex-direction:column;gap:2px;margin-left:22px;border-left:1px solid var(--border);visibility:hidden;opacity:0;transition:.35s}
.nav-group.open>.nav-sub>.nav-sub-inner{visibility:visible;opacity:1}
.nav-sub .nav-item{padding:9px 12px 9px 18px;font-size:13px}
.nav-sub .nav-icon svg{width:15px;height:15px}

#mainContent{margin-left:var(--sidebar-w);flex:1;min-width:0;position:relative;z-index:1}
.topbar{position:sticky;top:0;z-index:100;height:72px;padding:0 32px;display:flex;align-items:center;gap:12px;background:rgba(12,13,12,.6);backdrop-filter:var(--blur);border-bottom:1px solid var(--border)}
.topbar-title{font-size:26px}
.topbar-user{margin-left:auto;font-size:12.5px;color:var(--muted)}
.topbar-user b{color:var(--gold);font-weight:500}
.menu-btn{display:none;width:42px;height:42px;flex:none;border:1px solid var(--border);border-radius:10px;background:transparent;color:var(--cream);font-size:20px;cursor:pointer}
.page-body{max-width:1300px;margin:0 auto;padding:28px 32px 60px;display:flex;flex-direction:column;gap:26px}

.stat-row{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:14px}
.stat-card,.table-card,.detail-block,.history-list{background:var(--glass);border:1px solid var(--border);border-radius:16px}
.stat-card,.table-card{box-shadow:var(--edge);backdrop-filter:var(--blur)}
.stat-card{padding:20px;min-height:108px;display:flex;flex-direction:column;justify-content:space-between;gap:10px;transition:.25s}
.stat-card:hover{transform:translateY(-3px);border-color:rgba(201,168,76,.4)}
.stat-label,.detail-label{font-size:12.5px;color:var(--muted)}
.stat-value{font-size:30px;line-height:1.1;font-variant-numeric:lining-nums;overflow-wrap:anywhere}
.gold{color:var(--gold)}
.stat-label{display:flex;align-items:center;gap:10px}
.stat-icon{width:36px;height:36px;flex:none;display:grid;place-items:center;border-radius:11px;color:var(--gold);background:rgba(201,168,76,.1);border:1px solid rgba(201,168,76,.22)}

.toolbar{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:14px}
.section-title{font-size:22px}
#searchInput{width:min(320px,100%);min-height:44px;padding:10px 16px;font:13px 'Jost',sans-serif;color:var(--text);background:rgba(0,0,0,.24);border:1px solid var(--border);border-radius:12px;outline:none;transition:.2s}
#searchInput:focus{border-color:var(--gold);box-shadow:0 0 0 3px rgba(201,168,76,.18)}

.table-card{overflow-x:auto}
table{width:100%;border-collapse:collapse}
th,td{padding:14px 18px;text-align:left;border-bottom:1px solid rgba(255,255,255,.055)}
th{font-size:12px;font-weight:500;color:var(--muted);background:rgba(255,255,255,.025);white-space:nowrap}
td{font-size:13px}
tbody tr:last-child td{border-bottom:none}
tbody tr{transition:background .2s}
tbody tr:hover{background:rgba(255,255,255,.035)}
.empty{text-align:center;color:var(--muted);padding:44px}
.sub{color:var(--muted);font-size:12px}
.name{color:var(--cream);font-weight:500}
.money{font:700 17px 'Cormorant Garamond',serif;color:var(--gold);white-space:nowrap}
.cust-info{display:flex;align-items:center;gap:12px;text-align:left}
.avatar{width:42px;height:42px;flex:none;border-radius:50%;display:grid;place-items:center;font-weight:600;color:var(--gold);background:rgba(201,168,76,.13);border:1px solid rgba(201,168,76,.32)}
.fav-pill,.order-status{display:inline-block;padding:4px 11px;border-radius:99px;font-size:11.5px;border:1px solid var(--border)}
.fav-pill{background:rgba(201,168,76,.1);color:var(--gold)}
.view-btn{padding:8px 16px;border-radius:10px;border:1px solid var(--border);background:var(--glass);color:var(--text);font:500 12.5px 'Jost',sans-serif;cursor:pointer;white-space:nowrap;transition:.2s}
.view-btn:hover{border-color:var(--gold);color:var(--gold)}
.view-btn:active{transform:scale(.96)}
button:focus-visible,a:focus-visible{outline:2px solid var(--gold);outline-offset:2px}

.modal-overlay{position:fixed;inset:0;z-index:400;display:flex;padding:20px;background:rgba(0,0,0,.65);backdrop-filter:blur(8px);overflow-y:auto;opacity:0;visibility:hidden;transition:.25s}
.modal-overlay.show{opacity:1;visibility:visible}
.modal{width:100%;max-width:560px;margin:auto;padding:28px;background:rgba(24,26,22,.94);border:1px solid var(--border);border-radius:22px;box-shadow:var(--edge)}
.modal-close{float:right;width:34px;height:34px;border-radius:50%;border:1px solid var(--border);background:transparent;color:var(--muted);cursor:pointer}
.profile-hd{display:flex;align-items:center;gap:14px;margin-bottom:20px}
.profile-hd .avatar{width:58px;height:58px;font-size:18px}
.profile-name{font-size:24px}
.detail-row{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin-bottom:20px}
.detail-block{padding:12px 14px}
.detail-val{margin-top:4px;font-weight:500;color:var(--cream)}
.history-list{max-height:280px;overflow-y:auto;margin-top:10px}
.hist-row{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;padding:12px 16px;font-size:12.5px;border-bottom:1px solid rgba(255,255,255,.055)}
.order-status{margin-right:10px;text-transform:capitalize}
.pending{color:#f0a63a}.preparing{color:#7bb4fb}.ready{color:var(--gold)}.completed{color:var(--green-lt)}.cancelled{color:#ee7b7b}
#sbShade{display:none;position:fixed;inset:0;z-index:199;background:rgba(0,0,0,.6)}

@media(max-width:1200px){.stat-row{grid-template-columns:repeat(3,minmax(0,1fr))}}
@media(max-width:1024px){
  #sidebar{transform:translateX(-105%);visibility:hidden}
  body.sb-open{overflow:hidden}
  body.sb-open #sidebar{transform:none;visibility:visible}
  body.sb-open #sbShade{display:block}
  #mainContent{margin-left:0}
  .menu-btn{display:block}
  .topbar{padding:0 16px}
}
@media(max-width:768px){
  .page-body{padding:20px 14px 44px;width:100%}
  .stat-row{grid-template-columns:repeat(2,minmax(0,1fr))}
  .topbar-user{display:none}
  #searchInput{width:100%;font-size:16px}
  .table-card{background:none;border:0;box-shadow:none;backdrop-filter:none}
  table,tbody,tr,td{display:block}
  thead{display:none}
  tbody tr{margin-bottom:12px;padding:8px 16px;background:var(--glass);border:1px solid var(--border);border-radius:16px}
  td{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:10px 0;text-align:right}
  td[data-label]::before{content:attr(data-label);color:var(--muted);font-size:12px}
  .detail-row{grid-template-columns:1fr}
}
@media(prefers-reduced-motion:reduce){*{transition:none!important}}
.stat-row{grid-template-columns:repeat(3,minmax(0,1fr))}
.alert{padding:14px 18px;border-radius:12px;color:var(--green-lt);background:rgba(106,170,82,.1);border:1px solid rgba(106,170,82,.3);font-size:13.5px}
.delete-btn,.confirm-btn{display:inline-flex;align-items:center;gap:7px;padding:8px 15px;border-radius:10px;border:1px solid rgba(238,123,123,.35);background:rgba(192,57,43,.12);color:#ee7b7b;font:500 12.5px 'Jost',sans-serif;cursor:pointer;transition:.2s}
.delete-btn:hover{background:rgba(192,57,43,.25)}
.confirm-btn{background:#c0392b;color:#fff;border-color:#c0392b}
.modal.small{max-width:400px;text-align:center}
.modal.small p{margin:12px 0 22px;color:var(--muted);line-height:1.6;font-size:13.5px}
.actions{display:flex;justify-content:center;gap:10px}
@media(max-width:768px){.stat-row{grid-template-columns:1fr}.stat-card{min-height:0}}
</style>
</head>
<body>

<aside id="sidebar">
    <div class="sb-brand">
        <div class="sb-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#e05a5a" stroke-width="1.5"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg></div>
        <div><div class="sb-title">AyosCoffee<span>Negosyo</span></div><div class="sb-sub">Admin Panel</div></div>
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
        <div class="topbar-title">User Management</div>
        <div class="topbar-user">Logged in as <b><?= e($_SESSION['admin']['username']) ?></b></div>
    </div>
    <div class="page-body">
        <?php if (isset($_GET['deleted'])): ?><div class="alert">User deleted successfully. Their session will expire on next page load.</div><?php endif; ?>

        <div class="stat-row">
            <div class="stat-card"><div class="stat-label"><?= icon('<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>') ?>Registered Users</div><div class="stat-value"><?= count($users) ?></div></div>
            <div class="stat-card"><div class="stat-label"><?= icon('<path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4zM3 6h18M16 10a4 4 0 0 1-8 0"/>') ?>With Orders</div><div class="stat-value"><?= $buyers ?></div></div>
            <div class="stat-card"><div class="stat-label"><?= icon('<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/>') ?>Total Spent</div><div class="stat-value gold">₱<?= number_format($revenue, 2) ?></div></div>
        </div>

        <div>
            <div class="toolbar">
                <div class="section-title">Registered Users</div>
                <input type="search" id="searchInput" placeholder="Search users…" aria-label="Search users">
            </div>
            <div class="table-card">
                <table>
                    <thead><tr><th>User</th><th>Total Orders</th><th>Total Spent</th><th>Last Order</th><th>Action</th></tr></thead>
                    <tbody>
                    <?php if (!$users): ?><tr><td colspan="5" class="empty">No registered users yet.</td></tr><?php endif; ?>
                    <?php foreach ($users as $u): ?>
                        <tr data-name="<?= e(mb_strtolower($u['username'])) ?>">
                            <td><div class="cust-info">
                                <span class="avatar"><?= e(mb_strtoupper(mb_substr($u['username'], 0, 2))) ?></span>
                                <div><div class="name"><?= e($u['username']) ?></div><div class="sub">ID #<?= $u['id'] ?></div></div>
                            </div></td>
                            <td data-label="Total Orders"><?= number_format($u['total_orders']) ?> orders</td>
                            <td data-label="Total Spent"><span class="money">₱<?= number_format($u['total_spent'], 2) ?></span></td>
                            <td data-label="Last Order" class="sub"><?= $u['last_order'] ? date('M d, Y', strtotime($u['last_order'])) : 'No orders yet' ?></td>
                            <td data-label="Action"><button type="button" class="delete-btn" data-id="<?= $u['id'] ?>" data-user="<?= e($u['username']) ?>">
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 6h18M19 6l-1 14H6L5 6M9 6V4h6v2"/></svg>Delete</button></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<div class="modal-overlay" id="confirmModal">
    <div class="modal small">
        <div class="section-title">Delete User</div>
        <p>Are you sure you want to delete <b id="modalUsername"></b>? This will also delete all their orders and cannot be undone.</p>
        <form method="POST">
            <input type="hidden" name="delete_user" value="1">
            <input type="hidden" name="user_id" id="modalUserId">
            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
            <div class="actions">
                <button type="button" class="view-btn" id="cancelBtn">Cancel</button>
                <button type="submit" class="confirm-btn">Delete User</button>
            </div>
        </form>
    </div>
</div>

<script>
const $ = id => document.getElementById(id);
const modal = $('confirmModal');
const closeModal = () => modal.classList.remove('show');

document.querySelectorAll('.nav-toggle').forEach(btn => btn.addEventListener('click', () => {
    btn.setAttribute('aria-expanded', btn.closest('.nav-group').classList.toggle('open'));
}));
$('menuBtn').onclick = () => document.body.classList.add('sb-open');
$('sbShade').onclick = () => document.body.classList.remove('sb-open');

$('searchInput').addEventListener('input', e => {
    const q = e.target.value.toLowerCase();
    document.querySelectorAll('tbody tr[data-name]').forEach(r => r.style.display = r.dataset.name.includes(q) ? '' : 'none');
});

document.querySelectorAll('.delete-btn').forEach(btn => btn.addEventListener('click', () => {
    $('modalUserId').value = btn.dataset.id;
    $('modalUsername').textContent = btn.dataset.user;
    modal.classList.add('show');
}));
$('cancelBtn').onclick = closeModal;
modal.addEventListener('click', e => { if (e.target === modal) closeModal(); });
document.addEventListener('keydown', e => {
    if (e.key !== 'Escape') return;
    closeModal();
    document.body.classList.remove('sb-open');
});
</script>
</body>
</html>