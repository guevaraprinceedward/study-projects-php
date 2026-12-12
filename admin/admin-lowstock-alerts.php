<?php

    /**
     * admin-lowstock-alerts.php — Low Stock Alerts (dating nasa Analytics page).
     *  • Live: nagre-refresh kada 15 segundo.
     *  • Restock button ay gumagamit pa rin ng restock_handler.php (kapareho ng dati).
     *  • May search, branch filter, status filter, pagination, CSV export at Print.
     */
    include 'admin-config.php';
    requireAdmin();
    require_once __DIR__ . '/admin-layout.php';

    function lsQ(mysqli $conn, string $sql): array {

        try { 
            
            $r = $conn->query($sql); 
            
            return ($r instanceof mysqli_result) ? $r->fetch_all(MYSQLI_ASSOC) : []; 
            
        } catch (Throwable $e) { 
            
            return []; 
            
        }

    }

    /** Lahat ng produktong nasa o mas mababa sa reorder level */
    function lowStockData(mysqli $conn): array {
        
        $rows = lsQ($conn, 
        
            " SELECT id, name, branch, category, stock, reorder_level 
              FROM products 
              WHERE stock <= reorder_level 
              ORDER BY stock ASC, name ASC
              
            ");

        $vel = [];   // average units sold per day, last 14 days (cancelled orders excluded)
        
        foreach (lsQ($conn, 
        
            " SELECT oi.product_id 
              AS pid, SUM(oi.quantity) 
              AS q 
              FROM order_items oi 
              JOIN orders o 
              ON o.id = oi.order_id
              WHERE o.status <> 'cancelled' 
              AND o.created_at >= (NOW() - INTERVAL 14 DAY) 
              GROUP BY oi.product_id") as $r)

            $vel[(int)$r['pid']] = (float)$r['q'] / 14;

        $total = (int)(lsQ($conn, "SELECT COUNT(*) c FROM products")[0]['c'] ?? 0);
        $items = [];

        foreach ($rows as $r) {

            $id = (int)$r['id']; 
            $stock = (int)$r['stock']; 
            $re = (int)$r['reorder_level']; $v = $vel[$id] ?? 0.0;
            
            $items[] = [

                'id' => $id, 'name' => (string)$r['name'],
                'branch' => strtolower((string)($r['branch'] ?: 'laguna')),
                'category' => trim((string)($r['category'] ?? '')),
                'stock' => $stock, 'reorder' => $re,
                'vel' => round($v, 2), 'days' => $stock <= 0 ? 0 : ($v > 0 ? round($stock / $v, 1) : null),
                'suggest' => max(1, max($re * 3, $re + 1) - max(0, $stock)),
            
            ];

        }

        return [
            
            'now' => time(), 
            'total' => $total, 
            'items' => $items
            
        ];

    }

    $jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE;

    // Live data
    if (isset($_GET['data'])) {

        session_write_close();

        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        
        echo json_encode(lowStockData($conn), $jsonFlags);

        exit();

    }

    // CSV export
    if (($_GET['export'] ?? '') === 'csv') {

        session_write_close();
        
        $d = lowStockData($conn);
        
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="low-stock-alerts-' . date('Ymd-His') . '.csv"');
        
        $o = fopen('php://output', 'w'); 
             fwrite($o, "\xEF\xBB\xBF");

        $safe = fn($s) => (is_string($s) && $s !== '' && strpos("=+-@\t\r", $s[0]) !== false) ? "'" . $s : $s;
        
        fputcsv($o, [
            
            'Product', 
            'Branch', 
            'Category', 
            'Stock', 
            'Reorder level', 
            'Status', 
            'Avg per day', 
            'Days left', 
            'Suggested restock'
            
        ], ',', '"', '\\');
        
        foreach ($d['items'] as $i) {
            
            $status = $i['stock'] <= 0 ? 'Out of stock' : ($i['stock'] <= 5 ? 'Critical' : 'Low');

            fputcsv($o, [
                
            $safe($i['name']), 
            
                ucfirst($i['branch']), 
                
            $safe($i['category']), 
            $i['stock'], 
            $i['reorder'], 
            $status, 
            $i['vel'], 
            $i['days'] ?? '', 
            $i['suggest']
            
            ], ',', '"', '\\');
        
        }

        fclose($o); 
        
        exit();

    }

    $conn->query("ALTER TABLE products ADD COLUMN IF NOT EXISTS stock INT NOT NULL DEFAULT 100");
    $conn->query("ALTER TABLE products ADD COLUMN IF NOT EXISTS reorder_level INT NOT NULL DEFAULT 10");
    $conn->query("ALTER TABLE products ADD COLUMN IF NOT EXISTS branch VARCHAR(20) DEFAULT 'laguna'");
    $initial = lowStockData($conn);

$topRight = '<div class="topbar-period"><span class="live-dot" id="liveDot"></span><span id="liveTxt">Live</span><span id="liveTime" class="hide-sm"></span></div>';
$css = <<<'CSS'

<style>

    .sv {
        
        min-width:30px;
        font-size:15px;
        font-weight:600;
        font-variant-numeric:tabular-nums
    
    }

    .sv.low {
        
        color:var(--amber)
    
    }
    
    .sv.out {
        
        color:var(--red-lt)
    
    }
    
    .sv.critical {
        
        color:var(--red-lt)
    
    }

    .stock-cell {
        
        display:flex;
        align-items:center;
        gap:10px;
        min-width:150px
    
    }

    .sbar {
        
        flex:1;
        height:5px;
        background:var(--border);
        border-radius:3px;
        min-width:50px;
        overflow:hidden
    
    }

    .sbar i {
        
        display:block;
        height:100%;
        border-radius:3px
    
    }

    .sbar i.low {
        
        background:var(--amber)
    
    }
    
    .sbar i.out,.sbar i.critical {
        
        background:var(--red)
    
    }

    .dl-cell {
        
        font-weight:600;
        white-space:nowrap
    
    }

    .dl-cell.ok {
        
        color:var(--green-lt)
    
    }.dl-cell.warn {
        
        color:var(--amber)
    
    }
    
    .dl-cell.crit {
        
        color:var(--red-lt)
    
    }
    
    .dl-cell.na {
        
        color:var(--muted);
        font-weight:400
    
    }

    .sug {
        
        font-weight:600;
        color:var(--gold)
    
    }

</style>

CSS;

adminPageStart('Low Stock Alerts', 'Reports · Inventory', $css, $topRight);
?>
        <div class="kpi-row k4" id="kpis"></div>

        <section>
            <div class="section-hd"><div class="section-title">Products to restock</div><div class="section-hd-line"></div><div class="section-meta" id="countMeta"></div></div>
            <div class="toolbar">
                <div class="search">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="7"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="search" class="fi" id="fSearch" placeholder="Search products…" autocomplete="off">
                </div>
                <select class="fi" id="fBranch" aria-label="Branch"></select>
                <div class="chips" id="statusChips"></div>
                <a class="btn-ghost" id="exportBtn" href="admin-lowstock-alerts.php?export=csv">Export CSV</a>
                <button type="button" class="btn-ghost" onclick="window.print()">Print</button>
            </div>
            <div class="table-card">
                <table>
                    <thead><tr><th>Product</th><th>Branch</th><th>Stock / Reorder</th><th>Status</th><th>Avg / day</th><th>Days left</th><th>Suggested</th><th>Action</th></tr></thead>
                    <tbody id="body"></tbody>
                </table>
            </div>
            <div class="pager" id="pager"></div>
            <div class="table-foot"><span>Critical = 5 units or fewer. Avg / day and Days left come from the last 14 days of orders (cancelled orders excluded).</span></div>
        </section>
<?php adminPageEnd(); ?>
<script>
(function () {

    const {$, esc, num, cap, toast, buildPager} = AD;
    const PER_PAGE = 10, REFRESH_MS = 15000;

    let S = <?= json_encode($initial, $jsonFlags) ?>;
    
    const F = {
        
        q: '', 
        branch: 'all', 
        status: 'all'
    
    };

    let page = 1, 
        busy = false, 
        fails = 0;

    const status = p => p.stock <= 0 ? 'out' : (p.stock <= 5 ? 'critical' : 'low');

    const LBL = {
        
        out: 'Out of stock', 
        critical: 'Critical', 
        low: 'Low'
    
    };

    const TONE = {
        
        out: 'bad', 
        critical: 'bad', 
        low: 'warn'
    
    };

    function renderKpis() {

        const c = {
            
            out: 0, 
            critical: 0, 
            low: 0
        
        }; 
        
        S.items.forEach(p => c[status(p)]++);

        const k = [
            
            {l: 'Products to restock', v: S.items.length, s: 'of ' + num(S.total) + ' products', c: S.items.length ? 'amber' : ''},
            {l: 'Out of stock', v: c.out, s: c.out ? 'restock as soon as possible' : 'nothing is out', c: c.out ? 'red' : ''},
            {l: 'Critical (5 or fewer)', v: c.critical, s: 'almost out', c: c.critical ? 'red' : ''},
            {l: 'Low stock', v: c.low, s: 'at or below reorder level', c: c.low ? 'amber' : ''}

        ];

        $('#kpis').innerHTML = k.map(x => `<div class="kpi ${x.c}"><div class="kpi-l">${x.l}</div><div class="kpi-v">${x.v}</div><div class="kpi-s">${x.s}</div></div>`).join('');

    }

    function fillSelect(el, opts, cur) {

        const html = opts.map(([v, l]) => `<option value="${esc(v)}">${esc(l)}</option>`).join('');
        
        if (el.dataset.sig !== html) { 
            
            el.innerHTML = html; 
            el.dataset.sig = html; 
        
        }

        el.value = opts.some(o => o[0] === cur) ? cur : opts[0][0];
        
    }

    function renderControls() {

        const branches = [...new Set(S.items.map(p => p.branch))].sort();
        
        fillSelect($('#fBranch'), [['all', 'All branches'], ...branches.map(b => [b, cap(b)])], F.branch); 
        
            F.branch = $('#fBranch').value;

        const c = {
            
            all: S.items.length, 
            out: 0, 
            critical: 0, 
            low: 0
        
        }; 
            
            S.items.forEach(p => c[status(p)]++);

        $('#statusChips').innerHTML = [
            
            ['all', 'All'], 
            ['out', 'Out'], 
            ['critical', 'Critical'], 
            ['low', 'Low']
        
        ]

            .map(([k, l]) => `<button type="button" class="chip s-${k} ${F.status === k ? 'on' : ''}" data-status="${k}">${l}<em>${c[k]}</em></button>`).join('');
    
    }

    function filtered() {

        const q = F.q.trim().toLowerCase();
        
        return S.items.filter(p => (F.branch === 'all' || p.branch === F.branch) && (F.status === 'all' || status(p) === F.status)
            && (!q || (p.name + ' ' + p.category).toLowerCase().includes(q)));

    }

    function renderTable() {

        const rows = filtered(), pages = Math.max(1, Math.ceil(rows.length / PER_PAGE));
        
        if (page > pages) page = pages;
        
        const shown = rows.slice((page - 1) * PER_PAGE, page * PER_PAGE);
        
        $('#countMeta').textContent = rows.length === S.items.length ? S.items.length + ' item(s)' : rows.length + ' of ' + S.items.length + ' item(s)';
        
        $('#body').innerHTML = shown.length ? shown.map(p => {

            const s = status(p), pct = Math.min(100, Math.max(0, p.stock / Math.max(1, p.reorder) * 100));
            const dcls = p.days == null ? 'na' : p.days <= 3 ? 'crit' : p.days <= 7 ? 'warn' : 'ok';
            const dtxt = p.days == null ? '—' : p.days <= 0 ? 'Sold out' : '~' + (p.days < 10 ? p.days.toFixed(1) : Math.round(p.days)) + ' d';

            return `
            
            <tr>
              
              <td class="pcell"><div class="pname">${esc(p.name)}</div><div class="pcat">${esc(p.category || '—')}</div></td>
              <td data-l="Branch"><span class="branch-pill ${esc(p.branch)}">${esc(cap(p.branch))}</span></td>
              <td data-l="Stock / Reorder"><div class="stock-cell"><b class="sv ${s}">${num(p.stock)}</b><div class="sbar"><i class="${s}" style="width:${pct}%"></i></div><span class="sub">/ ${num(p.reorder)}</span></div></td>
              <td data-l="Status"><span class="pill ${TONE[s]}">${LBL[s]}</span></td>
              <td data-l="Avg / day">${p.vel > 0 ? p.vel.toFixed(1) : '—'}</td>
              <td data-l="Days left"><span class="dl-cell ${dcls}">${dtxt}</span></td>
              <td data-l="Suggested"><span class="sug">+${num(p.suggest)}</span></td>
              <td class="act"><button type="button" class="mini-btn" data-restock="${p.id}">Restock</button></td>
              
            </tr>`;
            
        }
    
        ).join('') : `<tr class="empty-row"><td colspan="8">${S.items.length ? 'No products match your filters.' : '✓ All products are well-stocked.'}</td></tr>`;

        buildPager($('#pager'), rows.length, page, PER_PAGE, 'data-pg');
    
    }

    function renderAll() {

        renderKpis(); 
        renderControls(); 
        renderTable();
        
        document.title = (S.items.length ? '(' + S.items.length + ') ' : '') + 'Low Stock Alerts — SIPPERÉ Café';

    }

    async function refresh() {

        if (busy || document.hidden) 
            
            return; 
            
            busy = true;

        try {
            
            const r = await fetch('admin-lowstock-alerts.php?data=1', {
                
                cache: 'no-store', 
                credentials: 'same-origin'
            
            }
        
            );

            if (!r.ok || r.redirected) 
                
                throw new Error(r.status);

            S = await r.json(); 
            fails = 0; 
            renderAll();

            $('#liveDot').classList.remove('off'); 
            $('#liveTxt').textContent = 'Live';

            $('#liveTime').textContent = ' · ' + new Date().toLocaleTimeString([], {
                
                hour: '2-digit', 
                minute: '2-digit', 
                second: '2-digit'
            
            }
        
            );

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

    document.addEventListener('click', e => {

        const pg = e.target.closest('[data-pg]'); 
        
            if (pg && !pg.disabled) { 
                
                page = +pg.dataset.pg; 
                
                    renderTable(); 
                    
                    return; 
                
            }

        const st = e.target.closest('[data-status]'); 
        
            if (st) { 
                
                F.status = st.dataset.status; 
                
                page = 1; 
                renderControls(); 
                renderTable(); 
                
                return; 
            
            }

        const btn = e.target.closest('[data-restock]'); 
        
            if (!btn) 
                
                return;
        
        btn.disabled = true; 
        btn.textContent = 'Working…';
        
        fetch('restock_handler.php?id=' + encodeURIComponent(btn.dataset.restock), {credentials: 'same-origin'})

            .then(r => r.json())

            .then(d => {
                
                if (!d.success) 
                    
                    throw new Error(d.message || 'Could not restock.');
                
                    toast('<b>' + esc(d.name || 'Product') + '</b> restocked to ' + esc(d.stock) + ' units.', 'ok'); 
                    
                    refresh();

            }
        
            )

            .catch(err => { 
                
                toast('Error: ' + esc(err.message), 'err'); 
                
                btn.disabled = false; 
                btn.textContent = 'Restock'; 
            
            }
        
            );

    }

    );

    $('#fSearch').addEventListener('input', e => { 
        
        F.q = e.target.value; 
        
        page = 1; 
        renderTable(); 
    
    }

    );

    $('#fBranch').addEventListener('change', e => { 
        
        F.branch = e.target.value; 
        
        page = 1; 
        renderTable(); 
    
    }

    );

    renderAll();
    setInterval(refresh, REFRESH_MS);

    document.addEventListener('visibilitychange', () => { 
        
        if (!document.hidden) 
            
            refresh(); 
        
    }

    );

}

)

();

</script>
</body>
</html>