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
        
        if ($dFrom > $dTo) 
            
            [$dFrom, $dTo] = [$dTo, $dFrom];
        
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
                "SELECT COUNT(DISTINCT o.id) AS orders, COALESCE(SUM(oi.quantity * oi.price), 0) AS sales,
                        COALESCE(SUM(oi.quantity), 0) AS items, COUNT(DISTINCT o.user_id) AS customers
                 FROM orders o LEFT JOIN order_items oi ON oi.order_id = o.id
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
        
        foreach (ssRows($conn,
            "SELECT DATE(o.created_at) AS d, COUNT(DISTINCT o.id) AS orders, COALESCE(SUM(oi.quantity * oi.price), 0) AS sales, COALESCE(SUM(oi.quantity), 0) AS items
             FROM orders o LEFT JOIN order_items oi ON oi.order_id = o.id
             WHERE $w GROUP BY DATE(o.created_at)", $t, $p) as $r)
            $byDay[$r['d']] = $r;

        $daily = [];

        for ($d = clone $dFrom; $d <= $dTo; $d->modify('+1 day')) {

            $k = $d->format('Y-m-d');
            $r = $byDay[$k] ?? null;
            $orders = (int)($r['orders'] ?? 0);
            $sales = (float)($r['sales'] ?? 0);
            $daily[] = ['d' => $k, 'orders' => $orders, 'items' => (int)($r['items'] ?? 0), 'sales' => round($sales, 2), 'avg' => $orders ? round($sales / $orders, 2) : 0];

        }

        $group = function (string $expr) use ($conn, $w, $t, $p): array {
            
            $rows = ssRows($conn,
                "SELECT $expr AS k, COUNT(DISTINCT o.id) AS orders, COALESCE(SUM(oi.quantity * oi.price), 0) AS sales
                 FROM orders o LEFT JOIN order_items oi ON oi.order_id = o.id
                 WHERE $w GROUP BY k ORDER BY sales DESC", $t, $p);

            return array_map(fn($r) => ['k' => (string)$r['k'], 'orders' => (int)$r['orders'], 'sales' => round((float)$r['sales'], 2)], $rows);
        
        };

        $byBranch  = $group("COALESCE(NULLIF(o.branch, ''), 'laguna')");
        $byPayment = $group("LOWER(COALESCE(NULLIF(o.payment_method, ''), 'cash'))");
        $byType    = $group("LOWER(COALESCE(NULLIF(o.service_type, ''), 'dine-in'))");   // [] kung wala pang service_type column

        $byCategory = array_map(fn($r) => ['k' => (string)$r['k'], 'units' => (int)$r['units'], 'sales' => round((float)$r['sales'], 2)],
            ssRows($conn,
                "SELECT COALESCE(NULLIF(p.category, ''), 'Uncategorized') AS k, SUM(oi.quantity) AS units, SUM(oi.quantity * oi.price) AS sales
                 FROM orders o JOIN order_items oi ON oi.order_id = o.id JOIN products p ON p.id = oi.product_id
                 WHERE $w GROUP BY k ORDER BY sales DESC", $t, $p));

        $top = array_map(fn($r) => ['name' => (string)$r['name'], 'units' => (int)$r['units'], 'sales' => round((float)$r['sales'], 2)],
            ssRows($conn,
                "SELECT p.id, p.name, SUM(oi.quantity) AS units, SUM(oi.quantity * oi.price) AS sales
                 FROM orders o JOIN order_items oi ON oi.order_id = o.id JOIN products p ON p.id = oi.product_id
                 WHERE $w GROUP BY p.id, p.name ORDER BY sales DESC LIMIT 10", $t, $p));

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

        $o = fopen('php://output', 'w');

        fwrite($o, "\xEF\xBB\xBF");
        fputcsv($o, ['Date', 'Orders', 'Items sold', 'Sales', 'Average order'], ',', '"', '\\');

        foreach ($d['daily'] as $r) 
            
            fputcsv($o, [$r['d'], $r['orders'], $r['items'], $r['sales'], $r['avg']], ',', '"', '\\');

        fputcsv($o, ['TOTAL', $d['cur']['orders'], $d['cur']['items'], $d['cur']['sales'], $d['cur']['avg']], ',', '"', '\\');
        fclose($o);

        exit();
    
    }

    $conn->query("ALTER TABLE orders ADD COLUMN IF NOT EXISTS status VARCHAR(50) DEFAULT 'pending'");
    $conn->query("ALTER TABLE orders ADD COLUMN IF NOT EXISTS branch VARCHAR(20) DEFAULT 'laguna'");
    $conn->query("ALTER TABLE orders ADD COLUMN IF NOT EXISTS payment_method VARCHAR(20) DEFAULT 'cash'");
    $conn->query("ALTER TABLE order_items ADD COLUMN IF NOT EXISTS price decimal(10,2) DEFAULT NULL");
    $initial = salesData($conn, $from, $to, $branch);

$topRight = '<div class="topbar-period"><span class="live-dot" id="liveDot"></span><span id="liveTxt">Live</span><span id="liveTime" class="hide-sm"></span></div>';
$css = <<<'CSS'
<style>

    /* ══ SALES SUMMARY — flat glass, fixed-size board ══ */
    .sx {
        
        --gold:#c9a84c;
        --cream:#f6f1e3;
        --dim:#a6a390;
        --line:rgba(255,255,255,.11);
        --green:#7fc466;
        --red:#f08a8a;
        --ease:cubic-bezier(.22,1,.36,1);
        position:relative;
        display:flex;
        flex-direction:column;
        gap:20px;
        width:100%;
        container-type:inline-size;
        color:#ebe8de
    
    }

    .sx *,.sx *::before,.sx *::after {
        
        box-sizing:border-box;
        min-width:0
    
    }

    .sx-orbs {
        
        position:absolute;
        inset:0;
        z-index:-1;
        overflow:hidden;
        pointer-events:none
    
    }

    .sx-orbs i {
        
        position:absolute;
        border-radius:50%;
        filter:blur(90px)
    
    }

    .sx-orbs i:nth-child(1) {
        
        width:340px;
        height:340px;
        left:4%;
        top:60px;
        background:rgba(201,168,76,.16)
    
    }

    .sx-orbs i:nth-child(2) {
        
        width:300px;
        height:300px;
        right:0;
        top:40%;
        background:rgba(106,170,82,.10)
    
    }

    .sx-orbs i:nth-child(3) {
        
        width:320px;
        height:320px;
        left:36%;
        bottom:0;
        background:rgba(192,57,43,.10)
    
    }

    .sx-glass {
        
        background:rgba(255,255,255,.05);
        border:1px solid var(--line);
        border-radius:24px;
        box-shadow:inset 0 1px 0 rgba(255,255,255,.1),0 24px 50px -28px #000;
        -webkit-backdrop-filter:blur(24px) saturate(150%);backdrop-filter:blur(24px) saturate(150%)
    
    }

    .sx-pad {
        
        padding:24px
    
    }

    .sx button:focus-visible,.sx a:focus-visible,.sx .fi:focus-visible {
        
        outline:2px solid var(--gold);
        outline-offset:2px
    
    }

    /* dock */
    .sx-dock {
        
        display:flex;
        flex-wrap:wrap;
        align-items:flex-end;
        gap:14px 18px;
        padding:14px 18px
    
    }

    .sx .chips,.sx-seg {
        
        display:flex;
        flex-wrap:wrap;
        gap:2px;
        padding:4px;
        border:1px solid var(--line);
        border-radius:26px;
        background:rgba(0,0,0,.22);
        max-width:100%
    
    }
    
    .sx .chip,.sx-seg button {
        
        min-height:36px;
        padding:0 14px;
        border:1px solid transparent;
        border-radius:22px;
        background:transparent;
        color:var(--dim);
        font:500 12.5px 'Jost',sans-serif;
        cursor:pointer;
        transition:.25s;
        white-space:nowrap
    
    }

    .sx .chip:hover:not(.on),.sx-seg button:hover:not(.on) {
        
        color:#ebe8de
    
    }

    .sx .chip.on,.sx-seg button.on {
        
        background:rgba(201,168,76,.2);
        border-color:rgba(201,168,76,.5);
        color:var(--gold)
    
    }

    .sx .fgrp {
        
        display:flex;
        flex-direction:column;
        gap:5px
    
    }

    .sx .fgrp label {
        
        font-size:10px;
        letter-spacing:.12em;
        text-transform:uppercase;
        color:var(--dim)
    
    }

    .sx .fi {
        
        min-height:40px;
        padding:0 12px;
        border-radius:12px;
        border:1px solid var(--line);
        background:rgba(0,0,0,.25);
        color:#ebe8de;
        font:13px 'Jost',sans-serif;
        color-scheme:dark;
        outline:0;
        transition:border-color .2s,box-shadow .2s
    
    }

    .sx .fi:focus {
        
        border-color:var(--gold);
        box-shadow:0 0 0 3px rgba(201,168,76,.18)
    
    }

    .sx .fi option {
        
        background:#1a1b18
    
    }

    .sx .fspacer {
        
        flex:1
    
    }

    .sx .btn-ghost {
        
        display:inline-flex;
        align-items:center;
        justify-content:center;
        min-height:40px;
        padding:0 18px;
        border-radius:99px;
        border:1px solid rgba(201,168,76,.45);
        background:rgba(201,168,76,.1);
        color:var(--gold);
        font:500 12.5px 'Jost',sans-serif;
        text-decoration:none;
        cursor:pointer;
        transition:.25s
    
    }

    .sx .btn-ghost:hover {
        
        background:rgba(201,168,76,.2)
    
    }

    /* title row + KPI strip (fixed 128px tiles) */
    .sx-top {
        
        display:flex;
        flex-wrap:wrap;
        align-items:flex-end;
        justify-content:space-between;
        gap:10px 20px
    
    }

    .sx-eyebrow {
        
        font-size:10.5px;
        letter-spacing:.16em;
        text-transform:uppercase;
        color:var(--gold)
    
    }

    .sx-top h3 {
        
        margin:4px 0 0;
        font:700 30px/1.1 'Cormorant Garamond',serif;
        color:var(--cream)
    
    }

    .sx-top-r {
        
        display:flex;
        flex-wrap:wrap;
        gap:6px 16px;
        font-size:12px;
        color:var(--dim)
    
    }

    .sx-kpis {
        
        display:grid;
        grid-template-columns:repeat(5,minmax(0,1fr));
        gap:14px
    
    }

    .sx-kpi {
        
        display:flex;
        flex-direction:column;
        align-items:center;
        justify-content:center;
        gap:8px;
        height:128px;
        padding:14px;
        text-align:center;
        transition:transform .3s var(--ease),border-color .3s
    
    }

    .sx-kpi:hover {
        
        transform:translateY(-3px);
        border-color:rgba(201,168,76,.4)
    
    }

    .sx-kpi small {
        
        font-size:10.5px;
        letter-spacing:.14em;
        text-transform:uppercase;
        color:var(--dim)
    
    }

    .sx-kpi b {
        
        max-width:100%;
        font:700 clamp(22px,2.2vw,30px)/1 'Cormorant Garamond',serif;
        color:var(--cream);
        font-variant-numeric:lining-nums;
        white-space:nowrap;
        overflow:hidden;
        text-overflow:ellipsis
    
    }

    .sx-kpi.gold b {
        
        color:var(--gold)
    
    }

    .sx .delta {
        
        display:inline-flex;
        align-items:center;
        gap:4px;
        padding:3px 10px;
        border-radius:99px;
        font-size:11.5px;
        font-weight:600;
        white-space:nowrap
    
    }

    .sx .delta.up {
        
        color:var(--green);
        background:rgba(127,196,102,.14)
    
    }

    .sx .delta.down {
        
        color:var(--red);
        background:rgba(240,138,138,.14)
    
    }

    .sx .delta.flat {
        
        color:var(--dim);
        background:rgba(255,255,255,.07)
    
    }

    /* graph (fixed 430px) */
    .sx-graph {
        
        display:flex;
        flex-direction:column;
        height:430px;
        padding:22px 24px 18px
    
    }

    .sx-hd {
        
        display:flex;
        flex-wrap:wrap;
        align-items:center;
        justify-content:space-between;
        gap:10px 14px;
        margin-bottom:14px
    
    }

    .sx-hd h4 {
        
        margin:0;
        font:700 22px 'Cormorant Garamond',serif;
        color:var(--cream)
    
    }

    .sx-hd span.meta {
        
        font-size:12px;
        color:var(--dim)
    
    }

    .sx-chart {
        
        position:relative;
        flex:1;
        min-height:0
    
    }

    #chartSvg {
        
        position:absolute;
        inset:0
    
    }

    #chartSvg svg {
        
        display:block;
        animation:sxFade .6s var(--ease)
    
    }

    @keyframes sxFade {
        
        from {
            
            opacity:0
        
        }
    
    }

    #chartSvg text {
        
        fill:#a6a390;
        font:10.5px 'Jost',sans-serif
    
    }

    #chartSvg .gl {
        
        stroke:rgba(255,255,255,.09);
        stroke-dasharray:4 6
    
    }

    #chartSvg .ar {
        
        fill:rgba(201,168,76,.14)
    
    }

    #chartSvg .ln {
        
        fill:none;
        stroke:#c9a84c;
        stroke-width:2.5;
        stroke-linejoin:round;
        stroke-linecap:round
    
    }

    #chartSvg .dt {
        
        fill:#1a1b18;
        stroke:#c9a84c;
        stroke-width:2
    
    }

    #chartSvg .bs {
        
        fill:#c9a84c;
        stroke:rgba(201,168,76,.3);
        stroke-width:7
    
    }

    #chartSvg .hl {
        
        stroke:rgba(201,168,76,.55);
        stroke-width:1.5
    
    }

    #chartSvg .hd {
        
        fill:#f6f1e3;
        stroke:#c9a84c;
        stroke-width:3
    
    }

    #chartSvg .ov {
        
        fill:transparent;
        touch-action:pan-y;
        cursor:crosshair
    
    }

    .sx-tip {
        
        position:absolute;
        z-index:3;
        display:none;
        min-width:150px;
        padding:10px 14px;
        border-radius:14px;
        border:1px solid rgba(255,255,255,.16);
        background:rgba(24,26,22,.92);
        -webkit-backdrop-filter:blur(14px);
        backdrop-filter:blur(14px);
        box-shadow:0 14px 34px rgba(0,0,0,.5);
        pointer-events:none;
        font-size:12px;
        color:var(--dim);
        white-space:nowrap
    
    }

    .sx-tip b {
        
        display:block;
        margin:2px 0;
        font:700 20px 'Cormorant Garamond',serif;
        color:var(--gold)
    
    }

    .sx-tip em {
        
        font-style:normal;
        color:var(--cream)
    
    }

    /* panels (fixed 470px) */
    .sx-split {
        
        display:grid;
        grid-template-columns:repeat(2,minmax(0,1fr));
        gap:20px
    
    }

    .sx-fixed {
        
        display:flex;
        flex-direction:column;
        height:470px
    
    }

    .sx-body {
        
        flex:1;
        min-height:0;
        overflow-y:auto;
        scrollbar-width:thin;
        scrollbar-color:rgba(255,255,255,.18) transparent
    
    }

    .brow {
        
        display:grid;
        grid-template-columns:minmax(80px,130px) 1fr auto;
        align-items:center;
        gap:14px;
        min-height:56px;
        border-bottom:1px solid rgba(255,255,255,.06);
        font-size:13px;
        animation:sxIn .5s var(--ease) backwards
    
    }

    .brow:last-child {
        
        border:0
    
    }

    @keyframes sxIn {
        
        from {
            
            opacity:0;
            transform:translateY(8px)
        
        }
    
    }

    .brow .nm {
        
        color:var(--cream);
        overflow:hidden;
        text-overflow:ellipsis;
        white-space:nowrap
    
    }

    .brow .bar {
        
        height:8px;
        border-radius:8px;
        background:rgba(255,255,255,.07);
        overflow:hidden
    
    }

    .brow .bar i {
        
        display:block;
        height:100%;
        border-radius:8px;
        background:var(--gold);
        transition:width .7s var(--ease)
    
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
        color:var(--dim);
        font-weight:400
    
    }

    .sx-prod {
        
        display:grid;
        grid-template-columns:36px minmax(0,1fr) auto;
        align-items:center;
        gap:14px;
        height:64px;
        border-bottom:1px solid rgba(255,255,255,.06);
        animation:sxIn .5s var(--ease) backwards
    
    }

    .sx-prod:last-child {
        
        border:0
    
    }

    .sx-rank {
        
        width:34px;
        height:34px;
        display:grid;
        place-items:center;
        border-radius:50%;
        border:1px solid rgba(201,168,76,.35);
        background:rgba(201,168,76,.09);
        color:var(--gold);
        font:700 15px 'Cormorant Garamond',serif
    
    }

    .sx-prod .nm {
        
        color:var(--cream);
        font-size:13.5px;
        overflow:hidden;
        text-overflow:ellipsis;
        white-space:nowrap
    
    }

    .sx-prod .nm small {
        
        display:block;
        margin-top:2px;
        font-size:11px;
        color:var(--dim)
    
    }

    .sx-prod .val {
        
        text-align:right;
        font-size:11px;
        color:var(--dim)
    
    }

    .sx .money {
        
        display:block;
        font:700 17px 'Cormorant Garamond',serif;
        color:var(--gold);
        font-variant-numeric:lining-nums
    
    }

    .sx .empty-mini {
        
        padding:40px 10px;
        text-align:center;
        font-size:13px;
        color:var(--dim)
    
    }

    .sx-tabs {
        
        display:flex;
        gap:2px;
        max-width:100%;
        padding:4px;
        border:1px solid var(--line);
        border-radius:26px;
        background:rgba(0,0,0,.22);
        overflow-x:auto
    
    }

    .sx-tabs button {
        
        flex:none;
        min-height:34px;
        padding:0 14px;
        border:1px solid transparent;
        border-radius:22px;
        background:transparent;
        color:var(--dim);
        font:500 12px 'Jost',sans-serif;
        cursor:pointer;
        transition:.25s
    
    }

    .sx-tabs button.on {
        
        background:rgba(201,168,76,.2);
        border-color:rgba(201,168,76,.5);
        color:var(--gold)
    
    }

    /* pager */
    .sx-pager {
        
        display:flex;
        align-items:center;
        justify-content:center;
        gap:6px;
        height:48px;
        padding-top:12px;
        margin-top:auto;
        border-top:1px solid var(--line)
    
    }

    .sx-pager button {
        
        min-width:34px;
        height:34px;
        padding:0 10px;
        border-radius:10px;
        border:1px solid var(--line);
        background:rgba(255,255,255,.04);
        color:var(--dim);
        font:500 12.5px 'Jost',sans-serif;
        cursor:pointer;
        transition:.2s
    
    }

    .sx-pager button:hover:not(:disabled):not(.on) {
        
        border-color:var(--gold);
        color:var(--gold)
    
    }

    .sx-pager button.on {
        
        background:rgba(201,168,76,.2);
        border-color:rgba(201,168,76,.5);
        color:var(--gold)
    
    }

    .sx-pager button:disabled {
        
        opacity:.35;
        cursor:default
    
    }

    .sx-pager span {
        
        margin-left:8px;
        font-size:11.5px;
        color:var(--dim)
    
    }

    .sx-pager em {
        
        font-style:normal;
        color:var(--dim);
        padding:0 2px
    
    }

    /* daily (fixed, 5 rows) */
    .sx-daily {
        
        display:flex;
        flex-direction:column;
        height:560px
    
    }

    .sx-daily .table-card {
        
        flex:1;
        min-height:0;
        overflow:auto;
        background:transparent;
        border:0;
        border-radius:0;
        box-shadow:none;
        -webkit-backdrop-filter:none;
        backdrop-filter:none
    
    }

    .sx table {
        
        width:100%;
        border-collapse:collapse
    
    }

    .sx th {
        
        height:44px;
        padding:0 16px;
        text-align:left;
        font-size:10.5px;
        font-weight:500;
        letter-spacing:.14em;
        text-transform:uppercase;
        color:var(--dim);
        border-bottom:1px solid var(--line)
    
    }

    .sx td {
        
        height:62px;
        padding:0 16px;
        font-size:13px;
        border-bottom:1px solid rgba(255,255,255,.06)
    
    }

    .sx tbody tr {
        
        transition:background .2s
    
    }

    .sx tbody tr:hover {
        
        background:rgba(255,255,255,.04)
    
    }

    .sx tbody tr:last-child td {
        
        border-bottom:0
    
    }

    .sx .pname {
        
        color:var(--cream);
        font-weight:500
    
    }

    .sx-mini {
        
        display:block;
        height:3px;
        margin-top:6px;
        border-radius:3px;
        background:var(--gold);
        opacity:.7
    
    }

    .sx .table-foot {
        
        display:flex;
        flex-wrap:wrap;
        justify-content:space-between;
        gap:8px;
        margin-top:12px;
        font-size:12px;
        color:var(--dim)
    
    }

    @container (max-width:1100px) {
        
        .sx-kpis {
            
            grid-template-columns:repeat(3,minmax(0,1fr))
        
        }

        .sx-split {
            
            grid-template-columns:minmax(0,1fr)
        
        }
    
    }

    @container (max-width:640px) {
        
        .sx-kpis {
            
            grid-template-columns:repeat(2,minmax(0,1fr));
            gap:10px
        
        }

        .sx-kpi {
            
            height:112px
        
        }

        .sx .fgrp,.sx .fgrp .fi {
            
            width:100%
        
        }

        .sx .fspacer {
            
            display:none
        
        }

        .sx-graph {
            
            height:390px;
            padding:18px 14px 14px
        
        }

        .sx-fixed {
            
            height:auto;
            min-height:420px
        
        }

        .sx-body {
            
            overflow:visible
        
        }

        .sx-daily {
            
            height:auto
        
        }

        .sx-pad {
            
            padding:20px 16px
        
        }

        .sx-top h3 {
            
            font-size:25px
        
        }
    
    }

    @media print {
        
        .sx-orbs,.sx-dock,.sx-pager {
            
            display:none
        
        }

        .sx * {
            
            -webkit-backdrop-filter:none!important;
            backdrop-filter:none!important
        
        }

        .sx-fixed,.sx-daily,.sx-graph {
            
            height:auto
        
        }
    
    }

    @media (prefers-reduced-motion:reduce) {
        
        .sx *,.sx *::before,.sx *::after {
            
            animation:none!important;
            transition:none!important
        
        }
    
    }
</style>
CSS;

adminPageStart('Sales Summary', 'Reports · Sales', $css, $topRight);
?>
<div class="sx">
    <div class="sx-orbs" aria-hidden="true"><i></i><i></i><i></i></div>

    <div class="sx-dock sx-glass no-print">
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

    <header class="sx-top">
        <div><div class="sx-eyebrow">Sales summary</div><h3 id="periodTitle"></h3></div>
        <div class="sx-top-r"><span id="vsTxt"></span><span id="cancelMeta"></span></div>
    </header>

    <div class="sx-kpis" id="kpis"></div>

    <section class="sx-glass sx-graph">
        <div class="sx-hd">
            <div><h4>Sales per day</h4><span class="meta" id="bestDay"></span></div>
            <div class="sx-seg" id="metricTabs"><button type="button" class="on" data-m="sales">Sales</button><button type="button" data-m="orders">Orders</button></div>
        </div>
        <div class="sx-chart" id="chart"><div id="chartSvg"></div><div class="sx-tip" id="chartTip"></div></div>
    </section>

    <div class="sx-split">
        <section class="sx-glass sx-pad sx-fixed">
            <div class="sx-hd"><h4>Breakdown</h4>
                <div class="sx-tabs" id="bdTabs">
                    <button type="button" class="on" data-t="byBranch">Branch</button>
                    <button type="button" data-t="byPayment">Payment</button>
                    <button type="button" data-t="byType">Order type</button>
                    <button type="button" data-t="byCategory">Category</button>
                </div>
            </div>
            <div class="sx-body" id="bdList"></div>
        </section>
        <section class="sx-glass sx-pad sx-fixed">
            <div class="sx-hd"><h4>Top 10 products</h4><span class="meta" id="topMeta"></span></div>
            <div class="sx-body" id="top"></div>
            <div class="sx-pager" id="topPager"></div>
        </section>
    </div>

    <section class="sx-glass sx-pad sx-daily">
        <div class="sx-hd"><h4>Daily breakdown</h4><span class="meta" id="dailyMeta"></span></div>
        <div class="table-card">
            <table>
                <thead><tr><th>Date</th><th>Orders</th><th>Items sold</th><th>Sales</th><th>Average order</th></tr></thead>
                <tbody id="dailyBody"></tbody>
            </table>
        </div>
        <div class="sx-pager" id="dailyPager"></div>
        <div class="table-foot"><span id="totalsLine"></span><span>Cancelled orders are not counted.</span></div>
    </section>
</div>
<?php adminPageEnd(); ?>
<script>
(function () {

    const {$, esc, num, peso, cap} = AD;
    const PER = 5, REFRESH_MS = 30000;

    let S = <?= json_encode($initial, $jsonFlags) ?>;
    
    let F = {
        
        from: S.from, 
        to: S.to, 
        branch: S.branch
    
    };
    
    let page = 1, 
        topPage = 1, 
        busy = false, 
        again = false, 
        fails = 0, 
        ticket = 0, 
        bd = 'byBranch', 
        metric = 'sales';

    const pad = n => String(n).padStart(2, '0');
    const parse = s => new Date(s + 'T00:00:00');
    const fmt = d => d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
    const add = (s, n) => { const d = parse(s); d.setDate(d.getDate() + n); return fmt(d); };
    const nice = (s, o) => parse(s).toLocaleDateString('en-US', o || {month: 'short', day: 'numeric', year: 'numeric'});
    const label = s => cap(String(s).replace(/[-_]/g, ' '));
    const short = n => n >= 1e6 ? +(n / 1e6).toFixed(1) + 'M' : n >= 1e3 ? +(n / 1e3).toFixed(1) + 'k' : +Number(n).toFixed(0);

    const niceMax = v => { 
        
        const p = 10 ** Math.floor(Math.log10(v)), n = v / p; 
        
            return (n <= 1 ? 1 : n <= 2 ? 2 : n <= 2.5 ? 2.5 : n <= 5 ? 5 : 10) * p; 
        
    };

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

    /* pager: ‹ 1 2 3 … 9 ›  (5 lang kada pahina) */
    function pager(el, total, current, key) {

        const pages = Math.max(1, Math.ceil(total / PER));
        
        if (pages < 2) { 
            
            el.innerHTML = ''; 
            
            return; 
        
        }

        const set = new Set([1, pages, current - 1, current, current + 1]);
        const list = [...set].filter(n => n >= 1 && n <= pages).sort((a, b) => a - b);

        let html = `<button type="button" data-pg="${key}:${current - 1}" aria-label="Previous page" ${current < 2 ? 'disabled' : ''}>‹</button>`;

        list.forEach((n, i) => {
            
            if (i && n - list[i - 1] > 1) 
                
                html += '<em>…</em>';
            
            html += `<button type="button" class="${n === current ? 'on' : ''}" data-pg="${key}:${n}">${n}</button>`;
        
        }
    
        );

        el.innerHTML = html + `<button type="button" data-pg="${key}:${current + 1}" aria-label="Next page" ${current >= pages ? 'disabled' : ''}>›</button><span>${current} / ${pages}</span>`;
    
    }

    function renderHeader() {

        const same = S.from === S.to;
        
        $('#periodTitle').textContent = same ? nice(S.from, {weekday: 'long', month: 'long', day: 'numeric', year: 'numeric'}) : nice(S.from) + ' – ' + nice(S.to);
        $('#vsTxt').textContent = 'Compared with ' + nice(S.prevFrom, {month: 'short', day: 'numeric'}) + (S.days > 1 ? ' – ' + nice(S.prevTo, {month: 'short', day: 'numeric'}) : '');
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

        $('#exportBtn').href = 'admin-sales-summary.php?' + new URLSearchParams({export: 'csv', from: S.from, to: S.to, branch: S.branch});
    
    }

    function renderKpis() {

        const c = S.cur, p = S.prev;
        
        $('#kpis').innerHTML = [
            
            ['Total sales', peso(c.sales, 2), delta(c.sales, p.sales), 'gold'],
            ['Orders', num(c.orders), delta(c.orders, p.orders), ''],
            ['Average order', peso(c.avg, 2), delta(c.avg, p.avg), ''],
            ['Items sold', num(c.items), delta(c.items, p.items), ''],
            ['Customers', num(c.customers), delta(c.customers, p.customers), '']
        
        ].map(([l, v, d, g]) => `<div class="sx-glass sx-kpi ${g}"><small>${l}</small><b title="${esc(v)}">${v}</b>${d}</div>`).join('');
    
    }

    /* ── graph: SVG area/line chart na may tooltip ── */
    function drawChart() {
        
        const wrap = $('#chartSvg'), tip = $('#chartTip');
        const d = S.daily, n = d.length, m = metric;
        const W = Math.max(280, wrap.clientWidth), H = Math.max(180, wrap.clientHeight);
        const L = 54, R = 16, T = 14, B = 30;
        const vals = d.map(x => x[m]);
        const max = niceMax(Math.max(1, ...vals));
        const px = i => n === 1 ? (L + W - R) / 2 : L + i * (W - L - R) / (n - 1);
        const py = v => T + (H - T - B) * (1 - v / max);
        const f = v => (m === 'sales' ? '₱' : '') + short(v);
        const best = vals.indexOf(Math.max(...vals));

        let s = `<svg viewBox="0 0 ${W} ${H}" width="${W}" height="${H}" role="img" aria-label="${m === 'sales' ? 'Sales' : 'Orders'} per day">`;

        for (let k = 0; k <= 4; k++) {

            const v = max * k / 4;
            
            s += `<line class="gl" x1="${L}" x2="${W - R}" y1="${py(v)}" y2="${py(v)}"/><text x="${L - 10}" y="${py(v) + 4}" text-anchor="end">${f(v)}</text>`;
        
        }

        const pts = vals.map((v, i) => px(i).toFixed(1) + ' ' + py(v).toFixed(1));

        if (n > 1) 
            
            s += `<path class="ar" d="M${px(0)} ${py(0)}L${pts.join('L')}L${px(n - 1)} ${py(0)}Z"/>`;
        
        s += `<path class="ln" d="M${pts.join('L')}"/>`;
        
        if (n <= 45) 
            
            vals.forEach((v, i) => s += `<circle class="dt" cx="${px(i)}" cy="${py(v)}" r="3.5"/>`);
        
        if (vals[best] > 0) 
            
            s += `<circle class="bs" cx="${px(best)}" cy="${py(vals[best])}" r="5"/>`;

        const every = Math.ceil(n / Math.max(2, Math.floor((W - L) / 64)));
        
        d.forEach((x, i) => {
            
            if (i % every === 0) 
                
                s += `<text x="${px(i)}" y="${H - 8}" text-anchor="middle">${n > 31 ? nice(x.d, {month: 'short', day: 'numeric'}) : parse(x.d).getDate()}</text>`;
        
        }
    
        );

        s += `<g id="hv" style="display:none"><line class="hl" y1="${T}" y2="${py(0)}"/><circle class="hd" r="5"/></g><rect class="ov" x="0" y="0" width="${W}" height="${H}"/></svg>`;
        wrap.innerHTML = s;

        const svg = wrap.firstElementChild, hv = svg.querySelector('#hv'), ov = svg.querySelector('.ov');
        
        const hide = () => { 
            
            hv.style.display = 'none'; 
            tip.style.display = 'none'; 
        
        };

        const show = ev => {

            const r = svg.getBoundingClientRect();
            let i = n === 1 ? 0 : Math.round((ev.clientX - r.left - L) / ((W - L - R) / (n - 1)));
            
            i = Math.max(0, Math.min(n - 1, i));

            const x = px(i), y = py(vals[i]), row = d[i];
            
            hv.style.display = '';
            hv.firstElementChild.setAttribute('x1', x);
            hv.firstElementChild.setAttribute('x2', x);
            hv.lastElementChild.setAttribute('cx', x);
            hv.lastElementChild.setAttribute('cy', y);

            tip.innerHTML = `${esc(nice(row.d, {weekday: 'short', month: 'short', day: 'numeric'}))}<b>${m === 'sales' ? peso(row.sales, 2) : num(row.orders) + ' order(s)'}</b><em>${num(row.orders)} orders · ${num(row.items)} items</em>`;
            tip.style.display = 'block';
            tip.style.left = Math.max(4, Math.min(W - tip.offsetWidth - 4, x - tip.offsetWidth / 2)) + 'px';
            tip.style.top = Math.max(4, y - tip.offsetHeight - 16) + 'px';
        
        };

        ov.addEventListener('pointermove', show);
        ov.addEventListener('pointerdown', show);
        ov.addEventListener('pointerleave', hide);
    
    }

    function renderChartMeta() {
        
        const d = S.daily, best = d.reduce((b, x) => x[metric] > (b ? b[metric] : 0) ? x : b, null);
        
        $('#bestDay').textContent = (best ? 'Best day: ' + nice(best.d, {month: 'short', day: 'numeric'}) + ' · ' + (metric === 'sales' ? peso(best.sales) : num(best.orders) + ' orders') + '   |   ' : '')
            + 'Avg per day: ' + (metric === 'sales' ? peso(S.cur.sales / S.days) : (S.cur.orders / S.days).toFixed(1) + ' orders');
        
        drawChart();
    
    }

    function brows(el, list, labelFn, subFn) {
        
        const total = list.reduce((a, x) => a + x.sales, 0);
        
        if (!list.length || !total) { 
            
            el.innerHTML = '<div class="empty-mini">No data for this period.</div>'; 
            
            return; 
        
        }

        const max = Math.max(...list.map(x => x.sales));

        el.innerHTML = list.map((x, i) => `<div class="brow" style="animation-delay:${i * 40}ms"><span class="nm" title="${esc(labelFn(x))}">${esc(labelFn(x))}</span>
            <div class="bar"><i style="width:${Math.max(3, x.sales / max * 100)}%"></i></div>
            <span class="val">${peso(x.sales, 2)}<small>${(x.sales / total * 100).toFixed(1)}% · ${esc(subFn(x))}</small></span></div>`).join('');
    
    }

    const BD = {
        
        byBranch: [x => cap(x.k) + ' Branch', x => x.orders + ' order(s)'],
        byPayment: [x => label(x.k), x => x.orders + ' order(s)'],
        byType: [x => label(x.k), x => x.orders + ' order(s)'],
        byCategory: [x => label(x.k), x => x.units + ' sold']
    
    };

    function renderBreakdown() {
        
        document.querySelectorAll('#bdTabs button').forEach(b => b.classList.toggle('on', b.dataset.t === bd));
        
        brows($('#bdList'), S[bd], ...BD[bd]);
    
    }

    function renderTop() {
        
        const all = S.top, pages = Math.max(1, Math.ceil(all.length / PER));
        
        if (topPage > pages) 
            
            topPage = pages;

        const from = (topPage - 1) * PER, tsum = S.cur.sales;
        
        $('#topMeta').textContent = all.length ? 'Showing ' + (from + 1) + '–' + Math.min(from + PER, all.length) + ' of ' + all.length : '';

        $('#top').innerHTML = all.length ? all.slice(from, from + PER).map((x, i) => `<div class="sx-prod" style="animation-delay:${i * 45}ms"><span class="sx-rank">${from + i + 1}</span>
            <span class="nm" title="${esc(x.name)}">${esc(x.name)}<small>${num(x.units)} sold</small></span>
            <span class="val"><span class="money">${peso(x.sales, 2)}</span>${tsum ? (x.sales / tsum * 100).toFixed(1) + '%' : ''}</span></div>`).join('')
            : '<div class="empty-mini">No products sold in this period.</div>';

        pager($('#topPager'), all.length, topPage, 'top');
    
    }

    function renderDaily() {
        
        const rows = S.daily.slice().reverse();              // pinakabago sa taas
        const pages = Math.max(1, Math.ceil(rows.length / PER));
        
        if (page > pages) 
            
            page = pages;

        const shown = rows.slice((page - 1) * PER, page * PER);
        const max = Math.max(1, ...S.daily.map(x => x.sales));

        $('#dailyMeta').textContent = rows.length + ' day' + (rows.length > 1 ? 's' : '');
        $('#dailyBody').innerHTML = shown.map(r => `<tr>
            <td class="pcell"><div class="pname">${esc(nice(r.d, {weekday: 'short', month: 'short', day: 'numeric', year: 'numeric'}))}</div></td>
            <td data-l="Orders">${num(r.orders)}</td><td data-l="Items sold">${num(r.items)}</td>
            <td data-l="Sales"><span class="money" style="display:inline">${peso(r.sales, 2)}</span><i class="sx-mini" style="width:${r.sales / max * 100}%"></i></td>
            <td data-l="Average order">${r.orders ? peso(r.avg, 2) : '—'}</td></tr>`).join('')
            || '<tr class="empty-row"><td colspan="5">No data for this period.</td></tr>';

        pager($('#dailyPager'), rows.length, page, 'daily');

        const c = S.cur;
        
        $('#totalsLine').textContent = 'Total: ' + peso(c.sales, 2) + ' · ' + num(c.orders) + ' order(s) · ' + num(c.items) + ' item(s)';
    
    }

    function renderAll() {

        renderHeader(); 
        renderKpis(); 
        renderChartMeta(); 
        renderBreakdown(); 
        renderTop(); 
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
            
            const r = await fetch('admin-sales-summary.php?' + new URLSearchParams({data: 1, from: F.from, to: F.to, branch: F.branch}), {cache: 'no-store', credentials: 'same-origin'});
            
            if (!r.ok || r.redirected) 
                
                throw new Error('fail');

            const ns = await r.json();

            if (mine === ticket) {

                S = ns;
                
                F = {
                    
                    from: S.from, 
                    to: S.to, 
                    branch: S.branch
                
                };

                fails = 0;
                
                history.replaceState(null, '', '?' + new URLSearchParams({from: S.from, to: S.to, branch: S.branch}));
                
                renderAll();
                
                $('#liveDot').classList.remove('off');
                $('#liveTxt').textContent = 'Live';
                $('#liveTime').textContent = ' · ' + new Date().toLocaleTimeString([], {hour: '2-digit', minute: '2-digit', second: '2-digit'});
            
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
            
            const [key, n] = pg.dataset.pg.split(':');
            
            if (key === 'top') { 
                
                topPage = +n; 
                
                renderTop(); 
            
            } else { 
                
                page = +n; 
                
                renderDaily(); 
            
            }

            return;
        
        }

        const tab = e.target.closest('#bdTabs button');
        
        if (tab) { 
            
            bd = tab.dataset.t; 
            
            renderBreakdown(); 
            
            return; 
        
        }

        const mt = e.target.closest('#metricTabs button');
        
        if (mt) {
            
            metric = mt.dataset.m;
            
            document.querySelectorAll('#metricTabs button').forEach(b => b.classList.toggle('on', b === mt));
            
            renderChartMeta();
            
            return;
        
        }

        const c = e.target.closest('#rangeChips .chip');
        
        if (c) {
            
            const [a, b] = rangeOf(c.dataset.range);
            
            F.from = a; 
            F.to = b; 
            
            page = 1; 
            topPage = 1;
            
            load();
        
        }
    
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
        topPage = 1;
        
        load();
    
    };

    ['#fFrom', '#fTo', '#fBranch'].forEach(s => $(s).addEventListener('change', changed));

    let lastW = 0;
    
    new ResizeObserver(() => {
        
        const w = $('#chartSvg').clientWidth;
        
        if (w && w !== lastW) { 
            
            lastW = w; 
            
            requestAnimationFrame(drawChart); 
        
        }

    }).observe($('#chart'));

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