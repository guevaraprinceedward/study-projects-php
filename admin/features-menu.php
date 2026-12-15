<?php

    /* Menu ng mga bagong feature.
    Para lumabas sa mga luma mong page, ilagay ito bago ang <div class="sb-nav-label">Site</div>:
        <?php include 'features-menu.php'; ?>
    */
    global $conn;
    
    $ftRole = $_SESSION['admin']['role'] ?? 'staff';
    $ftIsManager = in_array($ftRole, ['owner', 'super_admin', 'admin', 'manager'], true);
    
    // Unread notifications kada page, at pending access requests para sa Owner
    $ftCounts = []; $ftLatest = 0;
    
    try {
        
        $ftAdmin = (int)($_SESSION['admin']['id'] ?? 0);

        $ftRes = $conn->query(
            
            " SELECT n.link, COUNT(*) c, MAX(n.id) m FROM ft_notifications n 
              JOIN ft_people p 
              ON p.id = n.employee_id 
              WHERE p.admin_id = $ftAdmin 
              AND n.read_at IS NULL 
              GROUP BY n.link
              
            ");

        foreach ($ftRes->fetch_all(MYSQLI_ASSOC) as $ftRow) { 
            
            $ftCounts[$ftRow['link']] = (int)$ftRow['c']; 
            $ftLatest = max($ftLatest, (int)$ftRow['m']); 
            
        }

        // Huwag nang ipakita ang badge ng page na kasalukuyang binubuksan
        unset($ftCounts[basename($_SERVER['SCRIPT_NAME'])]);
    
    } catch (Throwable $ex) { 
        
        $ftCounts = []; 
        
    }

    $ftPending = 0;

    if ($ftRole === 'owner') {

        try { 
            
            $ftPending = (int)$conn->query(
                
                " SELECT COUNT(*) c FROM ft_access 
                  WHERE status = 'pending'")->fetch_assoc()['c']; 
                  
        } catch (Throwable $ex) { 
            
            $ftPending = 0; 
            
        }

    }

    $ftIcons = [

        'tasks' => '<path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>',
        'shifts' => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
        'cash' => '<rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="3"/>',
        'finance' => '<path d="M4 2v20l3-2 2.5 2L12 20l2.5 2L17 20l3 2V2z"/><path d="M8 8h8M8 12h6"/>',
        'feedback' => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
        'news' => '<path d="M3 11v2l13 5V6zM16 8a4 4 0 0 1 0 8M7 15v5h3v-4"/>',
        'incidents' => '<path d="M12 3 2 21h20z"/><path d="M12 10v5M12 18h.01"/>',
        'access' => '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
        'list' => '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
        'reports' => '<path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 5-6"/>',
        'sales' => '<line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>',
        'lowstock' => '<circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/>',
        'moves' => '<path d="M7 7h13l-4-4M17 17H4l4 4"/>',

    ];

/** Isang link sa menu */
    $ftLink = function (string $file, string $label, string $icon, int $badge = 0, int $size = 17) {

        $active = basename($_SERVER['SCRIPT_NAME']) === $file ? 'active' : '';
        echo '<a href="' . $file . '" data-ft="' . $file . '" class="nav-item ' . $active . '"><span class="nav-icon"><svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">' . $icon . '</svg></span>'
            . htmlspecialchars($label) . ($badge ? '<span class="nav-badge">' . $badge . '</span>' : '') . '</a>';
            
    };

    $ftFinanceOpen = in_array(basename($_SERVER['SCRIPT_NAME']), ['admin-expenses.php', 'admin-cash.php'], true);

?>

<div class="sb-nav-label">Operations</div>

<?php

    $ftLink('admin-staff-tasks.php', 'Staff Tasks', $ftIcons['tasks'], $ftCounts['admin-staff-tasks.php'] ?? 0);
    $ftLink('admin-shifts.php', 'Shift Schedule', $ftIcons['shifts'], $ftCounts['admin-shifts.php'] ?? 0);

?>

<!-- FINANCE DROPDOWN (dating Expenses & Purchases) -->
<div id="ftFinance" class="nav-group ft-group <?= $ftFinanceOpen ? 'open has-active' : '' ?>">
    <button type="button" class="nav-item nav-toggle" aria-expanded="<?= $ftFinanceOpen ? 'true' : 'false' ?>">
        <span class="nav-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><?= $ftIcons['finance'] ?></svg></span>
        Finance
        <span class="nav-chevron"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg></span>
    </button>
    <div class="nav-sub">
        <div class="nav-sub-inner">
            <?php
            $ftLink('admin-expenses.php', 'Expenses & Purchases', $ftIcons['list'], $ftCounts['admin-expenses.php'] ?? 0, 15);
            $ftLink('admin-cash.php', 'Cash Drawer', $ftIcons['cash'], $ftCounts['admin-cash.php'] ?? 0, 15);
            ?>
        </div>
    </div>
</div>


<?php

    $ftLink('admin-feedback.php', 'Customer Feedback', $ftIcons['feedback']);
    $ftReportFiles = ['admin-sales-summary.php', 'admin-cash-reports.php', 'admin-lowstock-alerts.php', 'admin-stock-movements.php', 'admin-incidents.php', 'admin-announcements.php'];
    $ftReportsOpen = in_array(basename($_SERVER['SCRIPT_NAME']), $ftReportFiles, true);
    $ftReportsCount = ($ftCounts['admin-announcements.php'] ?? 0) + ($ftCounts['admin-incidents.php'] ?? 0);

?>

<!-- REPORTS DROPDOWN (dating News & Incidents) -->
<div id="ftReports" class="nav-group ft-group <?= $ftReportsOpen ? 'open has-active' : '' ?>">
    <button type="button" class="nav-item nav-toggle" aria-expanded="<?= $ftReportsOpen ? 'true' : 'false' ?>">
        <span class="nav-icon"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><?= $ftIcons['reports'] ?></svg></span>
        Reports
        <?php if ($ftReportsCount): ?><span class="nav-badge"><?= $ftReportsCount ?></span><?php endif; ?>
        <span class="nav-chevron"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg></span>
    </button>
    <div class="nav-sub">
        <div class="nav-sub-inner">
            <?php
            $ftLink('admin-sales-summary.php', 'Sales Summary', $ftIcons['sales'], 0, 15);
            $ftLink('admin-cash-reports.php', 'Cash Reports', $ftIcons['cash'], 0, 15);
            $ftLink('admin-lowstock-alerts.php', 'Low Stock Alerts', $ftIcons['lowstock'], 0, 15);
            $ftLink('admin-stock-movements.php', 'Stock Movements', $ftIcons['moves'], 0, 15);
            $ftLink('admin-incidents.php', 'Incidents & Repairs', $ftIcons['incidents'], $ftCounts['admin-incidents.php'] ?? 0, 15);
            $ftLink('admin-announcements.php', 'Announcements', $ftIcons['news'], $ftCounts['admin-announcements.php'] ?? 0, 15);
            ?>
        </div>
    </div>
</div>

<style>

    /* Sariling style at script ng mga dropdown, para gumana sa kahit anong admin page */

    .sb-nav .ft-group {

        flex-shrink:0

    }

    .sb-nav .ft-group.open>.nav-toggle .nav-badge {

        display:none

    }

    .sb-nav .ft-group .nav-toggle .nav-badge+.nav-chevron {

        margin-left:0

    }

    .sb-nav .ft-group>.nav-toggle {

        width:100%;
        background:none;
        border:none;
        font-family:'Jost',sans-serif;
        cursor:pointer;
        text-align:left

    }

    .sb-nav .ft-group .nav-chevron {

        margin-left:auto;
        display:flex;
        transition:transform .3s

    }

    .sb-nav .ft-group.open>.nav-toggle .nav-chevron {

        transform:rotate(180deg)

    }

    .sb-nav .ft-group.open>.nav-toggle {

        color:var(--text)

    }

    .sb-nav .ft-group.has-active>.nav-toggle {

        color:#e05a5a

    }

    .sb-nav .ft-group>.nav-sub {

        display:grid;
        grid-template-rows:0fr;
        transition:grid-template-rows .35s

    }

    .sb-nav .ft-group.open>.nav-sub {

        grid-template-rows:1fr

    }

    .sb-nav .ft-group .nav-sub-inner {

        overflow:hidden;
        min-height:0;
        display:flex;
        flex-direction:column;
        gap:2px;
        margin-left:22px;
        border-left:1px solid var(--border);
        visibility:hidden;
        opacity:0;
        transition:opacity .3s,visibility .35s

    }

    .sb-nav .ft-group.open .nav-sub-inner {

        visibility:visible;
        opacity:1

    }

    .sb-nav .ft-group .nav-sub .nav-item {

        padding:9px 12px 9px 18px;
        font-size:13px

    }

</style>
<script>
document.querySelectorAll('.ft-group').forEach(function (group) {
    var button = group.querySelector('.nav-toggle');
    // Capture + stopImmediatePropagation: isang beses lang magto-toggle kahit may sariling script ang page
    button.addEventListener('click', function (e) {
        e.stopImmediatePropagation();
        button.setAttribute('aria-expanded', group.classList.toggle('open'));
    }, true);
});
</script>

<?php

    $ftLink('admin-activity.php', 'Activity Log', $ftIcons['list']);

    if ($ftRole === 'owner') 
        
        $ftLink('admin-permissions.php', 'Access Requests', $ftIcons['access'], $ftPending ?: ($ftCounts['admin-permissions.php'] ?? 0));

?>

<style>

    #ftToast {
        
        position:fixed;
        right:20px;
        bottom:20px;
        z-index:1000;
        width:min(340px,calc(100vw - 24px));
        background:#1a1a16;
        border:1px solid #c9a84c;
        border-radius:8px;
        padding:14px 44px 14px 16px;
        box-shadow:0 12px 40px rgba(0,0,0,.6);
        font:14px 'Jost',sans-serif;
        color:#f0ead8;
        overflow-wrap:anywhere
    
    }

    #ftToast a {
        
        display:inline-block;
        margin-top:8px;
        color:#c9a84c;
        font-weight:500
    
    }

    #ftToast button {
        
        position:absolute;
        top:6px;
        right:8px;
        width:30px;
        height:30px;
        background:none;
        border:none;
        color:#8c8c76;
        font-size:18px;
        cursor:pointer
    
    }

    @media(max-width:560px) {
        
        #ftToast {
            
            right:12px;
            bottom:12px
        
        }
    
    }

</style>
<script>

    /* Live notifications: tumitingin kada 10 segundo, kaya hindi na kailangang i-refresh */
    (function () {

        var seen = <?= (int)$ftLatest ?>, here = <?= json_encode(basename($_SERVER['SCRIPT_NAME']), JSON_HEX_TAG) ?>;
        
        function badge(link, n) {

            var b = link.querySelector('.nav-badge');
            
            if (!n) { 
                
                if (b) 
                    
                    b.remove(); 
                    
                    return; 
                
            }

            if (!b) { 
                
                b = document.createElement('span'); 
                b.className = 'nav-badge'; 
                
                link.appendChild(b); 
            
            }

            b.textContent = n;

        }

        function toast(item) {
            
            var old = document.getElementById('ftToast'); 
            
                if (old) 
                    
                    old.remove();

            var box = document.createElement('div'); 
            
                box.id = 'ftToast'; 
                box.setAttribute('role', 'status');

            var text = document.createElement('div'); 
            
                text.textContent = item.message; 
                box.appendChild(text);

            var a = document.createElement('a'); 
            
                a.textContent = item.link === here ? 'Refresh to view' : 'Open';

            
            a.href = /^admin-[a-z-]+\.php$/.test(item.link) ? item.link : 'admin-announcements.php'; 
            
                box.appendChild(a);

            var x = document.createElement('button'); 
            
                x.type = 'button'; 
                x.textContent = '×'; 
                x.setAttribute('aria-label', 'Dismiss');

            x.onclick = function () { 
                
                box.remove(); 
            
            }; 
            
            box.appendChild(x);
            document.body.appendChild(box);
        
        }

        function check() {

            if (document.hidden) 
                
                return;
            
            fetch('features-notify.php', { 
                
                cache: 'no-store', 
                credentials: 'same-origin' 
            
            }
        
            )

                .then(function (r) { 
                    
                    return r.json(); 
                
                }
            
                )

                .then(function (d) {

                    document.querySelectorAll('a[data-ft]').forEach(function (l) {

                        var f = l.getAttribute('data-ft');

                        if (f !== 'admin-permissions.php') 
                            
                            badge(l, d.counts[f] || 0);

                    }
                
                    );

                    document.querySelectorAll('.ft-group').forEach(function (group) {

                        var total = 0;
                        
                        group.querySelectorAll('a[data-ft]').forEach(function (l) { 
                            
                            total += d.counts[l.getAttribute('data-ft')] || 0; 
                        
                        }
                    
                        );

                        var button = group.querySelector('.nav-toggle');
                        
                        badge(button, total);
                        
                        var b = button.querySelector('.nav-badge');
                        
                        if (b) 
                            
                            button.insertBefore(b, button.querySelector('.nav-chevron'));

                    }
                
                    );

                    if (d.latest && Number(d.latest.id) > seen) { 
                        
                        seen = Number(d.latest.id); 
                        
                        toast(d.latest); 
                    
                    }

                }
            
                )

                .catch(function () {});
        
        }
        
        setTimeout(check, 1500);
        setInterval(check, 10000);

        document.addEventListener('visibilitychange', check);

}

)
    
();

</script>