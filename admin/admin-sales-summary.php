<?php
    /**
     * admin-sales-summary.php — Sales Summary report.
     *  • Piliin ang petsa (quick range o custom) at branch.
     *  • Total sales, orders, average order, items sold, customers — may paghahambing sa nakaraang panahon.
     *  • Sales kada araw, per branch, payment method, order type, category, at top 10 products.
     *  • CSV export at Print. Nagre-refresh kada 30 segundo.
     *  Hindi kasama ang cancelled orders (kapareho ng Analytics).
     */

    include 'admin-config.php';
    requireAdmin();
    require_once __DIR__ . '/admin-layout.php';

    function ssRows(mysqli $conn, string $sql, string $types, array $params): array {
        
        try {
            
            $st = $conn->prepare($sql);
            
            if ($params) 
                
                $st->bind_param($types, ...$params);
                $st->execute();
            
                $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
            
                $st->close();
            
                return $rows;
        
        } catch (Throwable $e) {
            
            error_log('[sales-summary] ' . $e->getMessage());
            
            return [];
        
        }
    
    }

    function ssDate($v, string $default): string {

        if (!is_string($v)) 
            
            return $default;
        
            $d = DateTime::createFromFormat('Y-m-d', $v);
        
            return ($d && $d->format('Y-m-d') === $v) ? $v : $default;

    }

    function salesData(mysqli $conn, string $from, string $to, string $branch): array {

        $dFrom = new DateTime($from); 
        $dTo = new DateTime($to);
        
        if ($dFrom > $dTo) { 
            
            [$dFrom, $dTo] = [$dTo, $dFrom]; 
            
        }

        if ($dFrom->diff($dTo)->days > 365) 
            
            $dFrom = (clone $dTo)->modify('-365 days');   // hanggang 1 taon lang
        
            $days = $dFrom->diff($dTo)->days + 1;
            $prevTo = (clone $dFrom)->modify('-1 day');
            $prevFrom = (clone $prevTo)->modify('-' . ($days - 1) . ' days');
            $branch = in_array($branch, ['laguna', 'manila'], true) ? $branch : '';

        // WHERE clause (nasa labas ang end date: < kinabukasan 00:00)
        $scope = function (DateTime $a, DateTime $b, string $status) use ($branch): array {

            $where = ($status === 'cancelled' ? "o.status = 'cancelled'" : "o.status <> 'cancelled'") . " AND o.created_at >= ? AND o.created_at < ?";
            $types = 'ss';
            $params = [$a->format('Y-m-d') . ' 00:00:00', (clone $b)->modify('+1 day')->format('Y-m-d') . ' 00:00:00'];
            
            if ($branch !== '') { 
                
                $where .= " AND COALESCE(NULLIF(o.branch, ''), 'laguna') = ?"; 
                $types .= 's'; 
                $params[] = $branch; 
                
            }

            return [$where, $types, $params];
        
        };

        $agg = function (DateTime $a, DateTime $b) use ($conn, $scope): array {

            [$w, $t, $p] = $scope($a, $b, 'active');
            
            $r = ssRows($conn, 
            
                " SELECT COUNT(DISTINCT o.id) AS orders, COALESCE(SUM(oi.quantity * oi.price), 0) AS sales,
                         COALESCE(SUM(oi.quantity), 0) AS items, COUNT(DISTINCT o.user_id) AS customers
                  FROM orders o 
                  LEFT JOIN order_items oi 
                  ON oi.order_id = o.id 
                  WHERE $w", $t, $p)[0] ?? [];

            $orders = (int)($r['orders'] ?? 0); 
            $sales = (float)($r['sales'] ?? 0);
            
            return [
                
                'orders' => $orders, 
                'sales' => round($sales, 2), 
                'items' => (int)($r['items'] ?? 0),
                'customers' => (int)($r['customers'] ?? 0), 
                'avg' => $orders ? round($sales / $orders, 2) : 0
                
            ];

        };

        $cur = $agg($dFrom, $dTo);
        $prev = $agg($prevFrom, $prevTo);

        [$w, $t, $p] = $scope($dFrom, $dTo, 'cancelled');
        
        $cancelled = (int)(ssRows($conn, "SELECT COUNT(*) AS c FROM orders o WHERE $w", $t, $p)[0]['c'] ?? 0);

        [$w, $t, $p] = $scope($dFrom, $dTo, 'active');

        // Kada araw (punuin ang mga araw na walang benta ng zero)
        $byDay = [];
        
        foreach (ssRows($conn, " SELECT DATE(o.created_at) AS d, COUNT(DISTINCT o.id) AS orders, COALESCE(SUM(oi.quantity * oi.price), 0) AS sales, COALESCE(SUM(oi.quantity), 0) AS items
                                 FROM orders o 
                                 LEFT JOIN order_items oi 
                                 ON oi.order_id = o.id 
                                 WHERE $w 
                                 GROUP BY DATE(o.created_at)", $t, $p) as $r)

        $byDay[$r['d']] = $r;
        $daily = [];
        
        for ($d = clone $dFrom; $d <= $dTo; $d->modify('+1 day')) {
            
            $k = $d->format('Y-m-d'); $r = $byDay[$k] ?? null;
            $orders = (int)($r['orders'] ?? 0); $sales = (float)($r['sales'] ?? 0);
            $daily[] = [
                
                'd' => $k, 
                'orders' => $orders, 
                'items' => (int)($r['items'] ?? 0), 
                'sales' => round($sales, 2), 
                'avg' => $orders ? round($sales / $orders, 2) : 0
                
            ];

        }

        $group = function (string $expr) use ($conn, $w, $t, $p): array {
            
            $rows = ssRows($conn, 
                
                " SELECT $expr AS k, COUNT(DISTINCT o.id) AS orders, COALESCE(SUM(oi.quantity * oi.price), 0) AS sales
                  FROM orders o 
                  LEFT JOIN order_items oi 
                  ON oi.order_id = o.id 
                  WHERE $w 
                  GROUP BY k 
                  ORDER BY sales DESC", $t, $p
                  
            );

            return array_map(fn($r) => [
                
                'k' => (string)$r['k'], 
                'orders' => (int)$r['orders'], 
                'sales' => round((float)$r['sales'], 2)
                
            ], $rows);
        
        };

        $byBranch  = $group("COALESCE(NULLIF(o.branch, ''), 'laguna')");
        $byPayment = $group("LOWER(COALESCE(NULLIF(o.payment_method, ''), 'cash'))");
        $byType    = $group("LOWER(COALESCE(NULLIF(o.service_type, ''), 'dine-in'))");   // [] kung wala pang service_type column

        $byCategory = array_map(fn($r) => [
            
            'k' => (string)$r['k'], 
            'units' => (int)$r['units'], 
            'sales' => round((float)$r['sales'], 2)
            
        ],
           
           ssRows($conn, 
           
            " SELECT COALESCE(NULLIF(p.category, ''), 'Uncategorized') AS k, SUM(oi.quantity) AS units, SUM(oi.quantity * oi.price) AS sales
              FROM orders o 
              JOIN order_items oi 
              ON oi.order_id = o.id 
              JOIN products p 
              ON p.id = oi.product_id
              WHERE $w 
              GROUP BY k 
              ORDER BY sales DESC", $t, $p)
              
        );

        $top = array_map(fn($r) => [
            
            'name' => (string)$r['name'], 
            'units' => (int)$r['units'], 
            'sales' => round((float)$r['sales'], 2)
            
        ],
            
            ssRows($conn, 
            
                " SELECT p.id, p.name, SUM(oi.quantity) AS units, SUM(oi.quantity * oi.price) AS sales
                  FROM orders o 
                  JOIN order_items oi 
                  ON oi.order_id = o.id 
                  JOIN products p 
                  ON p.id = oi.product_id
                  WHERE $w 
                  GROUP BY p.id, p.name 
                  ORDER BY sales DESC LIMIT 10", $t, $p)
                  
        );

        return [

            'now' => time(), 
            'today' => date('Y-m-d'),
            'from' => $dFrom->format('Y-m-d'), 
            'to' => $dTo->format('Y-m-d'),
            'prevFrom' => $prevFrom->format('Y-m-d'), 
            'prevTo' => $prevTo->format('Y-m-d'),
            'days' => $days, 
            'branch' => $branch, 
            'cur' => $cur, 
            'prev' => $prev, 
            'cancelled' => $cancelled,
            'daily' => $daily, 
            'byBranch' => $byBranch, 
            'byPayment' => $byPayment, 
            'byType' => $byType,
            'byCategory' => $byCategory, 
            'top' => $top,
        
        ];

    }

    $jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE;
    $today = date('Y-m-d');
    $from = ssDate($_GET['from'] ?? null, date('Y-m-01'));
    $to = ssDate($_GET['to'] ?? null, $today);
    $branch = is_string($_GET['branch'] ?? null) ? $_GET['branch'] : '';

    if (isset($_GET['data'])) {

        session_write_close();
        
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        
        echo json_encode(salesData($conn, $from, $to, $branch), $jsonFlags);
        
        exit();
    
    }

    if (($_GET['export'] ?? '') === 'csv') {
        
        session_write_close();
        
        $d = salesData($conn, $from, $to, $branch);
        
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="sales-summary-' . $d['from'] . '_to_' . $d['to'] . '.csv"');
        
        $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
        
        fputcsv($o, ['Date', 'Orders', 'Items sold', 'Sales', 'Average order'], ',', '"', '\\');
        
        foreach ($d['daily'] as $r) fputcsv($o, [$r['d'], $r['orders'], $r['items'], $r['sales'], $r['avg']], ',', '"', '\\');
        
        fputcsv($o, ['TOTAL', $d['cur']['orders'], $d['cur']['items'], $d['cur']['sales'], $d['cur']['avg']], ',', '"', '\\');
        fclose($o); exit();
    }

    $conn->query("ALTER TABLE orders ADD COLUMN IF NOT EXISTS status VARCHAR(50) DEFAULT 'pending'");
    $conn->query("ALTER TABLE orders ADD COLUMN IF NOT EXISTS branch VARCHAR(20) DEFAULT 'laguna'");
    $conn->query("ALTER TABLE orders ADD COLUMN IF NOT EXISTS payment_method VARCHAR(20) DEFAULT 'cash'");
    $conn->query("ALTER TABLE order_items ADD COLUMN IF NOT EXISTS price decimal(10,2) DEFAULT NULL");
    $initial = salesData($conn, $from, $to, $branch);

$topRight = '<div class="topbar-period"><span class="live-dot" id="liveDot"></span><span id="liveTxt">Live</span><span id="liveTime" class="hide-sm"></span></div>';
$css = <<<'CSS'
<style>

    .dchart {

        display:flex;
        gap:3px;
        height:190px;
        align-items:stretch

    }

    .dcol {

        flex:1;
        min-width:0;
        display:flex;
        flex-direction:column;
        cursor:default

    }

    .dcol .col {

        flex:1;
        display:flex;
        align-items:flex-end;
        border-bottom:1px solid var(--border)

    }

    .dcol .col b {

        display:block;
        width:100%;
        background:var(--gold-dim);
        border-radius:3px 3px 0 0;
        min-height:2px;
        transition:height .5s ease

    }

    .dcol:hover .col b,.dcol.best .col b {

        background:var(--gold)

    }

    .dcol .dl {

        font-size:10px;
        color:var(--muted);
        text-align:center;
        margin-top:6px;
        height:12px;
        white-space:nowrap;
        overflow:visible

    }

    .chart-tip {

        min-height:20px;
        font-size:12.5px;
        color:var(--cream);
        margin-top:10px;
        text-align:center

    }

    .brow {

        display:grid;
        grid-template-columns:minmax(80px,120px) 1fr auto;
        align-items:center;
        gap:12px;
        padding:9px 0;
        border-bottom:1px dashed var(--border);
        font-size:13px

    }

    .brow:last-child {

        border:none

    }

    .brow .nm {

        color:var(--cream);
        overflow:hidden;
        text-overflow:ellipsis;
        white-space:nowrap

    }

    .brow .bar {

        height:6px;
        border-radius:6px;
        background:#292921;
        overflow:hidden

    }

    .brow .bar i {

        display:block;
        height:100%;
        border-radius:6px;
        background:var(--gold);
        transition:width .5s

    }

    .brow .val {

        text-align:right;
        color:var(--cream);
        font-weight:500;
        white-space:nowrap

    }

    .brow .val small {

        display:block;
        font-size:10.5px;
        color:var(--muted);
        font-weight:400

    }

    .rank {

        font-family:'Cormorant Garamond',serif;
        font-size:20px;
        font-weight:700;
        color:var(--gold-dim)

    }

    .money {

        font-family:'Cormorant Garamond',serif;
        font-size:16px;
        color:var(--gold);
        font-variant-numeric:lining-nums

    }

    @media(max-width:760px) {

        .dchart {

            height:150px;
            gap:2px

        }

        .brow {

            grid-template-columns:minmax(70px,100px) 1fr auto;
            gap:8px

        }

    }

</style>
CSS;

adminPageStart('Sales Summary', 'Reports · Sales', $css, $topRight);
?>
        <div class="filter-bar no-print">
            <div class="chips" id="rangeChips">
                <button type="button" class="chip" data-range="today">Today</button>
                <button type="button" class="chip" data-range="yesterday">Yesterday</button>
                <button type="button" class="chip" data-range="7d">7 days</button>
                <button type="button" class="chip" data-range="30d">30 days</button>
                <button type="button" class="chip" data-range="month">This month</button>
                <button type="button" class="chip" data-range="lastmonth">Last month</button>
            </div>
            <div class="fgrp"><label for="fFrom">From</label><input type="date" class="fi" id="fFrom"></div>
            <div class="fgrp"><label for="fTo">To</label><input type="date" class="fi" id="fTo"></div>
            <div class="fgrp"><label for="fBranch">Branch</label>
                <select class="fi" id="fBranch"><option value="">All branches</option><option value="laguna">Laguna</option><option value="manila">Manila</option></select></div>
            <div class="fspacer"></div>
            <a class="btn-ghost" id="exportBtn" href="admin-sales-summary.php?export=csv">Export CSV</a>
            <button type="button" class="btn-ghost" onclick="window.print()">Print</button>
        </div>

        <div>
            <div class="section-hd"><div class="section-title" id="periodTitle">Sales summary</div><div class="section-hd-line"></div><div class="section-meta" id="cancelMeta"></div></div>
            <div class="kpi-row k5" id="kpis"></div>
        </div>

        <div class="grid-a">
            <div class="panel">
                <div class="panel-hd"><h4>Sales per day</h4><span class="section-meta" id="bestDay"></span></div>
                <div class="dchart" id="dchart"></div>
                <div class="chart-tip" id="tip">Hover a bar to see the day’s sales</div>
            </div>
            <div class="panel"><div class="panel-hd"><h4>By branch</h4></div><div id="byBranch"></div></div>
        </div>

        <div class="grid-b">
            <div class="panel"><div class="panel-hd"><h4>Payment methods</h4></div><div id="byPayment"></div></div>
            <div class="panel"><div class="panel-hd"><h4>Order type</h4></div><div id="byType"></div></div>
        </div>

        <div class="grid-b">
            <div class="panel"><div class="panel-hd"><h4>Sales by category</h4></div><div id="byCategory"></div></div>
            <div class="panel"><div class="panel-hd"><h4>Top 10 products</h4></div><div id="top"></div></div>
        </div>

        <section>
            <div class="section-hd"><div class="section-title">Daily breakdown</div><div class="section-hd-line"></div><div class="section-meta" id="dailyMeta"></div></div>
            <div class="table-card">
                <table>
                    <thead><tr><th>Date</th><th>Orders</th><th>Items sold</th><th>Sales</th><th>Average order</th></tr></thead>
                    <tbody id="dailyBody"></tbody>
                </table>
            </div>
            <div class="pager" id="dailyPager"></div>
            <div class="table-foot"><span id="totalsLine"></span><span>Cancelled orders are not counted.</span></div>
        </section>
<?php adminPageEnd(); ?>
<script>

(function () {

    const {$, esc, num, peso, cap, buildPager} = AD;
    const PER_PAGE = 10, REFRESH_MS = 30000;

    let S = <?= json_encode($initial, $jsonFlags) ?>;

    let F = {
        
        from: S.from, 
        to: S.to, 
        branch: S.branch
    
    };

    let page = 1, 
        busy = false, 
        again = false, 
        fails = 0, 
        ticket = 0;

    /* ── dates ── */
    const pad = n => String(n).padStart(2, '0');
    const parse = s => new Date(s + 'T00:00:00');
    const fmt = d => d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());

    const add = (s, n) => { 
        
        const d = parse(s); 
        
        d.setDate(d.getDate() + n); 
    
        return fmt(d); 
    
    };

    const nice = (s, o) => parse(s).toLocaleDateString('en-US', o || {
        
        month: 'short', 
        day: 'numeric', 
        year: 'numeric'
    
    }

    );
    
    function rangeOf(key) {
        
        const t = S.today, d = parse(t);
        
        switch (key) {
            
            case 'today': return [t, t];
            case 'yesterday': return [add(t, -1), add(t, -1)];
            case '7d': return [add(t, -6), t];
            case '30d': return [add(t, -29), t];
            case 'month': return [fmt(new Date(d.getFullYear(), d.getMonth(), 1)), t];
            case 'lastmonth': return [fmt(new Date(d.getFullYear(), d.getMonth() - 1, 1)), fmt(new Date(d.getFullYear(), d.getMonth(), 0))];

        }

    }

    function delta(cur, prev) {

        if (!prev) 
            
            return cur ? '<span class="delta up">▲ New</span>' : '<span class="delta flat">— No data</span>';
        
        const pct = (cur - prev) / prev * 100;
        
        if (Math.abs(pct) < 0.05) 
            
            return '<span class="delta flat">● 0%</span>';
        
        return `<span class="delta ${pct > 0 ? 'up' : 'down'}">${pct > 0 ? '▲' : '▼'} ${Math.abs(pct).toFixed(1)}%</span>`;
    
    }

    function renderHeader() {

        const same = S.from === S.to;
        
        $('#periodTitle').textContent = same ? nice(S.from, {weekday: 'long', month: 'long', day: 'numeric', year: 'numeric'}) : nice(S.from) + ' – ' + nice(S.to);
        $('#cancelMeta').textContent = S.cancelled ? S.cancelled + ' cancelled order' + (S.cancelled > 1 ? 's' : '') + ' excluded' : '';
        
        document.querySelectorAll('#rangeChips .chip').forEach(c => {

            const [a, b] = rangeOf(c.dataset.range);
            
            c.classList.toggle('on', a === S.from && b === S.to);
        
        }
    
        );

        [['#fFrom', S.from], ['#fTo', S.to], ['#fBranch', S.branch]].forEach(([s, v]) => { 
            
            const el = $(s); 
            
            if (document.activeElement !== el && el.value !== v) 
                
                el.value = v; 
            
        }
    
        );

        const q = new URLSearchParams( {
            
            export: 'csv', 
            from: S.from, 
            to: S.to, 
            branch: S.branch
        
        }
    
        );

        $('#exportBtn').href = 'admin-sales-summary.php?' + q;
    
    }

    function renderKpis() {

        const c = S.cur, p = S.prev, prevTxt = 'vs ' + nice(S.prevFrom, {month: 'short', day: 'numeric'}) + (S.days > 1 ? ' – ' + nice(S.prevTo, {month: 'short', day: 'numeric'}) : '');
        
        const k = [

            {l: 'Total sales', v: peso(c.sales, 2), c: 'gold', d: delta(c.sales, p.sales)},
            {l: 'Orders', v: num(c.orders), c: '', d: delta(c.orders, p.orders)},
            {l: 'Average order', v: peso(c.avg, 2), c: '', d: delta(c.avg, p.avg)},
            {l: 'Items sold', v: num(c.items), c: '', d: delta(c.items, p.items)},
            {l: 'Customers', v: num(c.customers), c: '', d: delta(c.customers, p.customers)}
        
        ];
        
        $('#kpis').innerHTML = k.map(x => `<div class="kpi ${x.c}"><div class="kpi-l">${x.l}</div><div class="kpi-v">${x.v}</div><div class="kpi-s">${x.d} <span style="margin-left:4px">${prevTxt}</span></div></div>`).join('');
    
    }

    function renderChart() {

        const d = S.daily, max = Math.max(1, ...d.map(x => x.sales));
        const best = d.reduce((b, x) => x.sales > (b ? b.sales : 0) ? x : b, null);
        
        $('#bestDay').textContent = best ? 'Best day: ' + nice(best.d, {month: 'short', day: 'numeric'}) + ' · ' + peso(best.sales) : '';
        
        const every = d.length <= 16 ? 1 : d.length <= 31 ? 2 : Math.ceil(d.length / 14);
        
        $('#dchart').innerHTML = d.map((x, i) => {
            
            const label = i % every === 0 ? (d.length > 31 ? nice(x.d, {month: 'short', day: 'numeric'}) : parse(x.d).getDate()) : '';
            
            return `<div class="dcol ${best && x.d === best.d && x.sales > 0 ? 'best' : ''}" data-i="${i}" title="${esc(nice(x.d, {weekday: 'short', month: 'short', day: 'numeric'}))}: ${esc(peso(x.sales, 2))} · ${x.orders} order(s)">
              <div class="col"><b style="height:${x.sales ? Math.max(3, x.sales / max * 100) : 0}%"></b></div><span class="dl">${label}</span></div>`;
        
        }
    
        ).join('');
        
        $('#tip').textContent = 'Hover a bar to see the day’s sales';
    
    }

    function brows(el, list, labelFn, valueKey, subFn) {

        const total = list.reduce((a, x) => a + x[valueKey], 0);
        
        if (!list.length || !total) { 
            
            el.innerHTML = '<div class="empty-mini">No data for this period.</div>'; 
            
            return; 
        
        }

        const max = Math.max(...list.map(x => x[valueKey]));
        
        el.innerHTML = list.map(x => `<div class="brow"><span class="nm" title="${esc(labelFn(x))}">${esc(labelFn(x))}</span>
            <div class="bar"><i style="width:${Math.max(3, x[valueKey] / max * 100)}%"></i></div>
            <span class="val">${peso(x[valueKey], 2)}<small>${(x[valueKey] / total * 100).toFixed(1)}%${subFn ? ' · ' + esc(subFn(x)) : ''}</small></span></div>`).join('');
    
    }
    
    const label = s => cap(String(s).replace(/[-_]/g, ' '));

    function renderBreakdowns() {
        
        brows($('#byBranch'), S.byBranch, x => cap(x.k) + ' Branch', 'sales', x => x.orders + ' order(s)');
        brows($('#byPayment'), S.byPayment, x => label(x.k), 'sales', x => x.orders + ' order(s)');
        brows($('#byType'), S.byType, x => label(x.k), 'sales', x => x.orders + ' order(s)');
        brows($('#byCategory'), S.byCategory, x => label(x.k), 'sales', x => x.units + ' sold');
        
        const top = S.top, tsum = S.cur.sales;
        
        $('#top').innerHTML = top.length ? top.map((x, i) => `<div class="brow" style="grid-template-columns:28px 1fr auto"><span class="rank">${i + 1}</span>
            <span class="nm" title="${esc(x.name)}" style="white-space:normal">${esc(x.name)}<small class="sub" style="display:block">${num(x.units)} sold</small></span>
            <span class="val"><span class="money">${peso(x.sales, 2)}</span><small>${tsum ? (x.sales / tsum * 100).toFixed(1) + '%' : ''}</small></span></div>`).join('')
            : '<div class="empty-mini">No products sold in this period.</div>';
    
    }

    function renderDaily() {
        
        const rows = S.daily.slice().reverse();              // pinakabago sa taas
        const pages = Math.max(1, Math.ceil(rows.length / PER_PAGE));
        
        if (page > pages) 
            
            page = pages;
        
        const shown = rows.slice((page - 1) * PER_PAGE, page * PER_PAGE);
        
        $('#dailyMeta').textContent = rows.length + ' day' + (rows.length > 1 ? 's' : '');
        
        $('#dailyBody').innerHTML = shown.map(r => `<tr>
            <td class="pcell"><div class="pname">${esc(nice(r.d, {weekday: 'short', month: 'short', day: 'numeric', year: 'numeric'}))}</div></td>
            <td data-l="Orders">${num(r.orders)}</td><td data-l="Items sold">${num(r.items)}</td>
            <td data-l="Sales"><span class="money">${peso(r.sales, 2)}</span></td><td data-l="Average order">${r.orders ? peso(r.avg, 2) : '—'}</td></tr>`).join('')
            || '<tr class="empty-row"><td colspan="5">No data for this period.</td></tr>';

        buildPager($('#dailyPager'), rows.length, page, PER_PAGE, 'data-pg');
        
        const c = S.cur;
        
        $('#totalsLine').textContent = 'Total: ' + peso(c.sales, 2) + ' · ' + num(c.orders) + ' order(s) · ' + num(c.items) + ' item(s)';
    
    }

    function renderAll() {

        renderHeader(); 
        renderKpis(); 
        renderChart(); 
        renderBreakdowns(); 
        renderDaily();
        
        document.title = 'Sales Summary — SIPPERÉ Café';
    
    }

    async function load() {
        
        if (busy) { 
            
            again = true; 
            
            return; 
        
        }

        busy = true; 
        
        const mine = ++ticket;
        
        try {

            const q = new URLSearchParams( {
                
                data: 1, 
                from: F.from, 
                to: F.to, 
                branch: F.branch
            
            }
        
            );

            const r = await fetch('admin-sales-summary.php?' + q, {cache: 'no-store', credentials: 'same-origin'});
            
            if (!r.ok || r.redirected) 
                
                throw new Error('fail');
            
            const ns = await r.json();
            
            if (mine === ticket) {
                
                S = ns; F = {from: S.from, to: S.to, branch: S.branch}; fails = 0;
                
                history.replaceState(null, '', '?' + new URLSearchParams({from: S.from, to: S.to, branch: S.branch}));
                
                renderAll();
                
                $('#liveDot').classList.remove('off'); $('#liveTxt').textContent = 'Live';
                $('#liveTime').textContent = ' · ' + new Date().toLocaleTimeString([], {
                    
                    hour: '2-digit', 
                    minute: '2-digit', 
                    second: '2-digit'
                
                }
            
                );

            }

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
                
                load(); 
            
            } 
        
        }

    }

    document.addEventListener('click', e => {

        const pg = e.target.closest('[data-pg]'); 
        
            if (pg && !pg.disabled) { 
                
                page = +pg.dataset.pg; 
                
                renderDaily(); 
                
                return; 
            
            }

        const c = e.target.closest('#rangeChips .chip'); if (c) { 
            
            const [a, b] = rangeOf(c.dataset.range); 
            
            F.from = a; 
            F.to = b; 
            
            page = 1; 
            
            load(); 
        
        }

    }

    );

    $('#dchart').addEventListener('mouseover', e => {

        const col = e.target.closest('.dcol'); 
        
            if (!col) 
                
                return;
        
        const x = S.daily[+col.dataset.i];
        
        $('#tip').textContent = nice(x.d, {weekday: 'long', month: 'long', day: 'numeric'}) + ': ' + peso(x.sales, 2) + ' · ' + x.orders + ' order(s)';
    
    }

    );

    const changed = () => {
        
        const a = $('#fFrom').value, b = $('#fTo').value;
        
        if (!a || !b) 
            
            return;
        
        F = {
            
            from: a, 
            to: b, 
            branch: $('#fBranch').value
        
        }; 
        
        page = 1; 
        
        load();

    };

    ['#fFrom', '#fTo', '#fBranch'].forEach(s => $(s).addEventListener('change', changed));

    renderAll();
    setInterval(() => { 
        
        if (!document.hidden) 
            
            load(); 
        
    }, REFRESH_MS);
    
    document.addEventListener('visibilitychange', () => { 
        
        if (!document.hidden) 
            
            load(); 
        
    }

    );

}

)

();

</script>
<?php include_once __DIR__ . '/currency-converter.php'; /* currency converter button */ ?>
</body>
</html>