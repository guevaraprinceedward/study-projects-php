<?php

    /**
     * admin-stock-movements.php — Stock Movement History (dating nasa admin-inventory.php).
     *  • Live: nagre-refresh kada 10 segundo.
     *  • May filter (product, type, petsa), quick range, pagination, CSV export at Print.
     *  • Ang pagre-record ng movement ay nasa admin-inventory.php pa rin (inventory_handler.php).
     */
    include 'admin-config.php';
    requireAdmin();
    require_once __DIR__ . '/admin-layout.php';

    const INV_TYPES = [

        'stock_in'   => 'Stock In',
        'stock_out'  => 'Stock Out',
        'damaged'    => 'Damaged',
        'restock'    => 'Restocked',
        'adjustment' => 'Adjustment',

    ];

    function invQ(mysqli $conn, string $sql): array {

        try { 
            
            $r = $conn->query($sql); 
            
            return ($r instanceof mysqli_result) ? $r->fetch_all(MYSQLI_ASSOC) : []; 
            
        } catch (Throwable $e) { 
            
            return []; 
            
        }

    }

    function invFilters(array $src): array {

        $d = fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) ? (string)$v : '';
        $type = (string)($src['type'] ?? '');
        
        return [
            
            'product' => max(0, (int)($src['product_id'] ?? 0)),
            'type'    => isset(INV_TYPES[$type]) ? $type : '',
            'from'    => $d($src['date_from'] ?? ''),
            'to'      => $d($src['date_to'] ?? ''),

        ];

    }

    /** Movement history (newest first) with optional filters — prepared statement. */
    function invHistory(mysqli $conn, array $f, int $limit): array {

        $w = ['1=1']; 
        $types = ''; 
        $vals = [];

        if ($f['product'] > 0) { $w[] = 'm.product_id = ?';        $types .= 'i'; $vals[] = $f['product']; }
        if ($f['type'] !== '') { $w[] = 'm.type = ?';              $types .= 's'; $vals[] = $f['type']; }
        if ($f['from'] !== '') { $w[] = 'DATE(m.created_at) >= ?'; $types .= 's'; $vals[] = $f['from']; }
        if ($f['to']   !== '') { $w[] = 'DATE(m.created_at) <= ?'; $types .= 's'; $vals[] = $f['to']; }

        $limit = max(1, min(5000, $limit));
        
        $sql = "SELECT m.id, m.type, m.quantity, m.previous_stock, m.new_stock, m.reason, UNIX_TIMESTAMP(m.created_at) AS ts,
                    p.name AS product_name, p.branch AS product_branch, a.username AS admin_username
                FROM inventory_movements m
                LEFT JOIN products p ON p.id = m.product_id
                LEFT JOIN admins a   ON a.id = m.admin_id
                WHERE " . implode(' AND ', $w) . " ORDER BY m.id DESC LIMIT $limit";

        try {

            $st = $conn->prepare($sql);

            if ($vals) 
                
                $st->bind_param($types, ...$vals);
                
            $st->execute();
            $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
            $st->close();

        } catch (Throwable $e) { 
            
            return []; 
            
        }

        return array_map(fn($r) => [

            'id' => (int)$r['id'], 'ts' => (int)$r['ts'], 'type' => (string)$r['type'],
            'prev' => (int)$r['previous_stock'], 'new' => (int)$r['new_stock'],
            'reason' => (string)($r['reason'] ?? ''), 'by' => (string)($r['admin_username'] ?? ''),
            'product' => (string)($r['product_name'] ?? ''), 'branch' => strtolower((string)($r['product_branch'] ?: 'laguna')),
        
        ], $rows);

    }

    function movementsState(mysqli $conn, array $f): array {

        $products = array_map(fn($p) => ['id' => (int)$p['id'], 'name' => (string)$p['name']], invQ($conn, "SELECT id, name FROM products ORDER BY name ASC"));
        
        return [
            
            'now' => time(), 
            'products' => $products, 
            'history' => invHistory($conn, $f, 1000)
            
        ];

    }

    $jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE;
    $filters = invFilters($_GET);

    // CSV export (kasunod ng kasalukuyang filters)
    if (($_GET['export'] ?? '') === 'csv') {

        session_write_close();
        
        $rows = invHistory($conn, $filters, 5000);
        
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="stock-movements-' . date('Ymd-His') . '.csv"');
        
        $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
        $safe = fn($s) => (is_string($s) && $s !== '' && strpos("=+-@\t\r", $s[0]) !== false) ? "'" . $s : $s;
        
        fputcsv($o, ['Date', 'Product', 'Branch', 'Type', 'Change', 'Previous', 'New', 'Reason', 'Recorded by'], ',', '"', '\\');
        
        foreach ($rows as $r) 
            
            fputcsv($o, [date('Y-m-d H:i:s', $r['ts']), $safe($r['product']), ucfirst($r['branch']), INV_TYPES[$r['type']] ?? $r['type'],
            $r['new'] - $r['prev'], $r['prev'], $r['new'], $safe($r['reason']), $safe($r['by'])], ',', '"', '\\');
        
        fclose($o); 
        
        exit();
    
    }

    // Live polling
    if (isset($_GET['ajax'])) {

        session_write_close();

        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');

        echo json_encode(movementsState($conn, $filters), $jsonFlags);

        exit();

    }

    $conn->query("

        CREATE TABLE IF NOT EXISTS inventory_movements (
            id INT AUTO_INCREMENT PRIMARY KEY,
            product_id INT NOT NULL,
            type ENUM('stock_in','stock_out','damaged','restock','adjustment') NOT NULL,
            quantity INT NOT NULL,
            previous_stock INT NOT NULL,
            new_stock INT NOT NULL,
            reason VARCHAR(255) DEFAULT NULL,
            admin_id INT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )

    ");

    $initial = movementsState($conn, $filters);

    $topRight = '<div class="topbar-period"><span class="live-dot" id="liveDot"></span><span id="liveTxt">Live</span><span id="liveTime" class="hide-sm"></span></div>';

$css = <<<'CSS'
<style>

    .move-badge {
        
        display:inline-flex;
        align-items:center;
        padding:3px 10px;
        border-radius:3px;
        font-size:10px;
        font-weight:700;
        letter-spacing:0.06em;
        text-transform:uppercase;
        white-space:nowrap
    
    }

    .move-badge.stock_in {
        
        background:var(--blue-pale);
        color:var(--blue)
    
    }

    .move-badge.restock {
            
        background:rgba(74,122,58,0.14);
        color:var(--green-lt)
    
    }

    .move-badge.stock_out {
        
        background:var(--amber-pale);
        color:var(--amber)
    
    }

    .move-badge.damaged {
        
        background:var(--red-pale);
        color:var(--red-lt)
    
    }

    .move-badge.adjustment {
        
        background:rgba(201,168,76,0.12);
        color:var(--gold)
    
    }

    .delta-val {
        
        font-family:'Cormorant Garamond',serif;
        font-size:17px;
        font-weight:700;
        font-variant-numeric:tabular-nums
    
    }

    .delta-val.pos {
        
        color:var(--green-lt)
    
    }
    
    .delta-val.neg {
        
        color:var(--red-lt)
    
    }
    
    .delta-val.zero {
        
        color:var(--muted)
    
    }

    .reason {
        
        color:var(--muted);
        font-size:12px;
        max-width:240px;
        display:inline-block
    
    }

    tr.flash-new {
        
        animation:fup 2.4s ease
    
    }

    @keyframes fup {
        
        0%,20% {
            
            background:rgba(106,170,82,.28)
        
        }
        
        100% {
            
            background:transparent
        
        }
    
    }

    @media(max-width:760px) {
        
        .reason {
            
            max-width:none
        
        }
    
    }

</style>
CSS;

adminPageStart('Stock Movements', 'Reports · Inventory', $css, $topRight);
?>
        <div class="kpi-row k4" id="kpis"></div>

        <section>
            <div class="section-hd"><div class="section-title">Movement History</div><div class="section-hd-line"></div><div class="section-meta" id="histCount"></div></div>
            <div class="filter-bar">
                <div class="fgrp"><label for="hProduct">Product</label><select class="fi" id="hProduct"></select></div>
                <div class="fgrp"><label for="hType">Type</label>
                    <select class="fi" id="hType"><option value="">All types</option>
                        <?php foreach (INV_TYPES as $tv => $tl): ?><option value="<?= $tv ?>"><?= $tl ?></option><?php endforeach; ?>
                    </select></div>
                <div class="fgrp"><label for="hFrom">From</label><input type="date" class="fi" id="hFrom"></div>
                <div class="fgrp"><label for="hTo">To</label><input type="date" class="fi" id="hTo"></div>
                <div class="chips" id="rangeChips">
                    <button type="button" class="chip" data-range="0">Today</button>
                    <button type="button" class="chip" data-range="7">7 days</button>
                    <button type="button" class="chip" data-range="30">30 days</button>
                    <button type="button" class="chip" data-range="all">All</button>
                </div>
                <div class="fspacer"></div>
                <a class="btn-ghost" id="exportBtn" href="admin-stock-movements.php?export=csv">Export CSV</a>
                <button type="button" class="btn-ghost" onclick="window.print()">Print</button>
            </div>
            <div class="table-card">
                <table>
                    <thead><tr><th>Date</th><th>Product</th><th>Branch</th><th>Type</th><th>Change</th><th>Previous → New</th><th>Reason</th><th>Recorded by</th></tr></thead>
                    <tbody id="histBody"></tbody>
                </table>
            </div>
            <div class="pager" id="histPager"></div>
            <div class="table-foot"><span>Shows the latest 1,000 matching movements. To record a new movement, go to Inventory.</span><a class="btn-ghost no-print" href="admin-inventory.php">Open Inventory →</a></div>
        </section>
<?php adminPageEnd(); ?>
<script>

(function () {

    const {$, esc, num, cap, toast, buildPager} = AD;
    const TYPES = <?= json_encode(INV_TYPES, $jsonFlags) ?>;
    const PER_PAGE = 10;

    let S = <?= json_encode($initial, $jsonFlags) ?>;
    let F = <?= json_encode($filters, $jsonFlags) ?>;
    let skew = S.now * 1000 - Date.now(), page = 1, busy = false, again = false, fails = 0, seenIds = new Set(S.history.map(m => m.id)), newIds = new Set();

    const pad = n => String(n).padStart(2, '0');
    const nowS = () => (Date.now() + skew) / 1000;

    const ymd = back => { 
    
        const d = new Date(Date.now() + skew - back * 86400000); 
        
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); 
    
    };

    const rel = ts => { 
        
        const d = Math.max(0, nowS() - ts);
        
        if (d < 60) 
            
            return 'Just now'; 
            
        if (d < 3600) 
            
            return Math.floor(d / 60) + 'm ago'; 
            
        if (d < 86400) 
            
            return Math.floor(d / 3600) + 'h ago';

        const x = Math.floor(d / 86400); 
        
            return x < 30 ? x + 'd ago' : '30d+ ago'; 
        
    };

    const fmtDate = ts => new Date(ts * 1000).toLocaleString('en-US', {
        
        month: 'short', 
        day: 'numeric', 
        year: 'numeric', 
        hour: 'numeric', 
        minute: '2-digit'
    
    }

    );

    function renderKpis() {

        let inn = 0, out = 0, dmg = 0;
        
        S.history.forEach(m => { 
            
            const d = m.new - m.prev; 
            
            if (d > 0) 
                
                inn += d; 
                
            else out += -d; 
            
            if (m.type === 'damaged') 
                
                dmg += Math.abs(d); 
            
        }
    
        );

        const k = [

            {l: 'Movements', v: num(S.history.length), s: 'matching the filters', c: ''},
            {l: 'Units in', v: '+' + num(inn), s: 'stock added', c: 'gold'},
            {l: 'Units out', v: '−' + num(out), s: 'stock removed', c: ''},
            {l: 'Damaged units', v: num(dmg), s: 'written off', c: dmg ? 'amber' : ''}

        ];

        $('#kpis').innerHTML = k.map(x => `<div class="kpi ${x.c}"><div class="kpi-l">${x.l}</div><div class="kpi-v">${x.v}</div><div class="kpi-s">${x.s}</div></div>`).join('');

    }

    function renderFilters() {

        const html = [['0', 'All products'], ...S.products.map(p => [String(p.id), p.name])].map(([v, l]) => `<option value="${esc(v)}">${esc(l)}</option>`).join('');
        const sel = $('#hProduct');
        
        if (sel.dataset.sig !== html) { 
            
            sel.innerHTML = html; 
            sel.dataset.sig = html; 
        
        }

        if (document.activeElement !== sel) 
            
            sel.value = String(F.product);

        [['#hType', F.type], ['#hFrom', F.from], ['#hTo', F.to]].forEach(([s, v]) => { 
            
            const el = $(s); 
            
            if (document.activeElement !== el && el.value !== v) 
                
                el.value = v; 
            
        }
    
        );

        document.querySelectorAll('#rangeChips .chip').forEach(c => {
            
            const r = c.dataset.range;
            
            c.classList.toggle('on', r === 'all' ? !F.from && !F.to : F.to === ymd(0) && F.from === ymd(r === '0' ? 0 : +r - 1));

        }
    
        );

        const q = new URLSearchParams( {
            
            export: 'csv', 
            product_id: F.product, 
            type: F.type, 
            date_from: F.from, 
            date_to: F.to
        
        }
    
        );

        $('#exportBtn').href = 'admin-stock-movements.php?' + q;
    
    }

    function renderTable() {

        const h = S.history, pages = Math.max(1, Math.ceil(h.length / PER_PAGE));

        if (page > pages) 
            
            page = pages;

        const shown = h.slice((page - 1) * PER_PAGE, page * PER_PAGE);

        $('#histCount').textContent = h.length ? (h.length >= 1000 ? 'Latest 1,000' : h.length + ' movement' + (h.length > 1 ? 's' : '')) : '';
        $('#histBody').innerHTML = shown.length ? shown.map(m => { const d = m.new - m.prev, cls = d > 0 ? 'pos' : d < 0 ? 'neg' : 'zero';

            return `<tr ${newIds.has(m.id) ? 'class="flash-new"' : ''}>
              <td data-l="Date" style="white-space:nowrap"><div>${esc(fmtDate(m.ts))}</div><div class="sub">${rel(m.ts)}</div></td>
              <td class="pcell"><div class="pname">${esc(m.product || '—')}</div></td>
              <td data-l="Branch"><span class="branch-pill ${esc(m.branch)}">${esc(cap(m.branch))}</span></td>
              <td data-l="Type"><span class="move-badge ${esc(m.type)}">${esc(TYPES[m.type] || m.type)}</span></td>
              <td data-l="Change"><span class="delta-val ${cls}">${d > 0 ? '+' : ''}${d}</span></td>
              <td data-l="Previous → New" style="color:var(--muted)">${m.prev} → <span style="color:var(--cream)">${m.new}</span></td>
              <td data-l="Reason"><span class="reason">${m.reason ? esc(m.reason) : '—'}</span></td>
              <td data-l="Recorded by" style="color:var(--muted);font-size:12px">${esc(m.by || '—')}</td></tr>`; }).join('')
            : '<tr class="empty-row"><td colspan="8">No movements match these filters.</td></tr>';

        newIds = new Set();

        buildPager($('#histPager'), h.length, page, PER_PAGE, 'data-pg');

    }

    function renderAll() { 
        
        renderKpis(); 
        renderFilters(); 
        renderTable(); 
    
    }

    async function poll() {
        
        if (busy) { 
            
            again = true; 
            
            return; 
        
        }
        
        busy = true;
        
        try {

            const q = new URLSearchParams({ajax: 1, product_id: F.product, type: F.type, date_from: F.from, date_to: F.to});
            const r = await fetch('admin-stock-movements.php?' + q, {cache: 'no-store', credentials: 'same-origin'});

            if (r.redirected || !r.ok) 
                
                throw new Error('auth');

            const ns = await r.json(); 
            
                fails = 0;
            
            skew = ns.now * 1000 - Date.now();

            ns.history.forEach(m => { 
                
                if (!seenIds.has(m.id)) { 
                    
                    seenIds.add(m.id); 
                    newIds.add(m.id); 
                
                } 
            
            }
        
            );

            S = ns; 
            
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
            
            if (again) { 
                
                again = false; 
                
                poll(); 
            
            } 
        
        }

    }

    function histChanged() {

        F = {
            
            product: +$('#hProduct').value || 0, type: $('#hType').value, 
            from: $('#hFrom').value, 
            to: $('#hTo').value
        
        };

        page = 1; 
        
        renderFilters(); 
        poll();

    }

    ['#hProduct', '#hType', '#hFrom', '#hTo'].forEach(s => $(s).addEventListener('change', histChanged));
    
    document.addEventListener('click', e => {

        const pg = e.target.closest('[data-pg]'); 
        
            if (pg && !pg.disabled) { 
                
                page = +pg.dataset.pg; 
                
                    renderTable(); 
                    
                $('#histBody').scrollIntoView({behavior: 'smooth', block: 'nearest'}); 
                
                return; 
            
            }

        const r = e.target.closest('#rangeChips .chip'); 
        
            if (!r) 
                
                return;

        const v = r.dataset.range;
        
        if (v === 'all') { 
            
            F.from = ''; 
            F.to = ''; 
        
        } else { 
            
            F.to = ymd(0); 
            F.from = ymd(v === '0' ? 0 : +v - 1); 
        
        }

        page = 1; 
        
        renderFilters(); 
        poll();

    }

    );

    renderAll();
    setInterval(poll, 10000);
    setInterval(renderTable, 30000);                 // keep "5m ago" fresh

    document.addEventListener('visibilitychange', () => { 
        
        if (!document.hidden) 
            
            poll(); 
        
    }

    );

}

)

();

</script>
</body>
</html>