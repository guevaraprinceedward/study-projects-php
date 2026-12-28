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

    /* ══════════════════════════════════════════════════════════════════════
       LOW STOCK — "stock shelf": health ring, shelf ng produkto, restock queue.
       Glass at solid na kulay lang, walang gradient.
       ══════════════════════════════════════════════════════════════════════ */
    .ls,.ls-veil {
        --ink:#f0ead8;
        --mut:#a6a390;
        --au:#c9a84c;
        --au2:#e0c377;
        --ok:#6aaa52;
        --lo:#d98a2b;
        --cr:#e86a6a;
        --ou:#b9382c;
        --ln:rgba(255,255,255,.13);
        --ln2:rgba(255,255,255,.08);
        --ease:cubic-bezier(.22,1,.36,1);
        font-family:'Jost',sans-serif;
        color:var(--ink)
    }

    .ls {
        position:relative;
        isolation:isolate;
        display:flex;
        flex-direction:column;
        gap:16px;
        width:100%;
        max-width:1180px;
        margin:0 auto
    }

    .ls *,.ls *::before,.ls *::after,.ls-veil * { box-sizing:border-box }
    .ls [hidden],.ls-veil[hidden] { display:none !important }

    .ls::before,.ls::after {
        content:'';
        position:absolute;
        z-index:-1;
        width:340px;
        height:340px;
        border-radius:50%;
        filter:blur(100px);
        pointer-events:none
    }

    .ls::before { top:0; left:0; background:rgba(201,168,76,.18) }
    .ls::after { top:420px; right:0; background:rgba(185,56,44,.13) }

    .ls-glass {
        background:rgba(255,255,255,.052);
        border:1px solid var(--ln);
        border-radius:24px;
        box-shadow:0 24px 60px rgba(0,0,0,.34),inset 0 1px 0 rgba(255,255,255,.14);
        -webkit-backdrop-filter:blur(28px) saturate(170%);
        backdrop-filter:blur(28px) saturate(170%)
    }

    .ls .b,.ls-veil .b {
        display:inline-flex;
        align-items:center;
        justify-content:center;
        gap:8px;
        min-height:38px;
        margin:0;
        padding:0 16px;
        border-radius:12px;
        border:1px solid var(--ln);
        background:rgba(255,255,255,.05);
        color:var(--ink);
        font:500 12.5px 'Jost',sans-serif;
        text-decoration:none;
        white-space:nowrap;
        cursor:pointer;
        transition:background .2s,border-color .2s,transform .3s var(--ease)
    }

    .ls .b:hover,.ls-veil .b:hover { background:rgba(201,168,76,.15); border-color:rgba(201,168,76,.55); transform:translateY(-1px) }
    .ls .b.au,.ls-veil .b.au { background:var(--au); border-color:var(--au); color:#17130a; font-weight:600 }
    .ls .b:disabled,.ls-veil .b:disabled { opacity:.4; cursor:default; transform:none }

    .ls :focus-visible,.ls-veil :focus-visible { outline:2px solid var(--au); outline-offset:2px }

    /* ── Overview: ring + apat na status ── */
    .ls-over {
        display:grid;
        grid-template-columns:auto minmax(0,1fr);
        align-items:center;
        gap:26px;
        padding:20px 24px
    }

    .ls-ring { position:relative; width:150px; height:150px }
    .ls-ring svg { width:150px !important; height:150px !important; transform:rotate(-90deg) }
    .ls-ring circle { fill:none; stroke-width:11; transition:stroke-dasharray .7s var(--ease),stroke-dashoffset .7s var(--ease) }
    .ls-ring div { position:absolute; inset:0; display:flex; flex-direction:column; align-items:center; justify-content:center }
    .ls-ring b { font:700 36px/1 'Cormorant Garamond',serif; font-variant-numeric:lining-nums }
    .ls-ring small { font-size:9.5px; letter-spacing:.16em; text-transform:uppercase; color:var(--mut) }

    .ls-over-r { min-width:0 }
    .ls-over-hd { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px; margin-bottom:14px }
    .ls-over-hd h2 { margin:0; font:700 27px/1.15 'Cormorant Garamond',serif; color:var(--ink) }
    .ls-over-hd p { margin:2px 0 0; font-size:12.5px; color:var(--mut) }
    .ls-acts { display:flex; gap:8px; flex-wrap:wrap }

    .ls-stats { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:10px }

    .ls .ls-stat {
        --c:var(--au);
        display:block;
        min-width:0;
        margin:0;
        padding:12px 14px;
        border-radius:16px;
        border:1px solid var(--ln2);
        background:rgba(0,0,0,.2);
        color:var(--ink);
        font-family:'Jost',sans-serif;
        text-align:left;
        cursor:pointer;
        transition:border-color .2s,background .2s,transform .3s var(--ease)
    }

    .ls .ls-stat:hover { transform:translateY(-2px) }
    .ls .ls-stat[aria-pressed=true] { border-color:var(--c); background:rgba(255,255,255,.08) }
    .ls-stat b { display:block; font:700 30px/1.1 'Cormorant Garamond',serif; font-variant-numeric:lining-nums tabular-nums }
    .ls-stat span { display:flex; align-items:center; gap:7px; font-size:11.5px; color:var(--mut) }
    .ls-stat span::before { content:''; flex:none; width:8px; height:8px; border-radius:50%; background:var(--c) }
    .ls .s-out { --c:var(--ou) }
    .ls .s-critical { --c:var(--cr) }
    .ls .s-low { --c:var(--lo) }

    /* ── Shelf + queue ── */
    .ls-main { display:grid; grid-template-columns:minmax(0,1fr) 300px; gap:16px; align-items:stretch }

    .ls-shelf { display:flex; flex-direction:column; min-width:0 }

    .ls-bar { display:flex; flex-wrap:wrap; gap:8px; padding:14px; border-bottom:1px solid var(--ln2) }

    .ls .ls-bar input,.ls .ls-bar select {
        height:38px;
        margin:0;
        padding:0 12px;
        border-radius:12px;
        border:1px solid var(--ln);
        background:rgba(0,0,0,.24);
        color:var(--ink);
        font:400 12.5px 'Jost',sans-serif;
        color-scheme:dark
    }

    .ls .ls-bar input { flex:1 1 170px; width:auto }
    .ls .ls-bar select { flex:0 0 auto; width:auto }
    .ls select option { background:#1a1a16 }

    .ls-seg { display:inline-flex; gap:3px; padding:3px; border-radius:13px; border:1px solid var(--ln2); background:rgba(0,0,0,.24) }
    .ls .ls-seg button { margin:0; padding:0 13px; height:30px; border:0; border-radius:10px; background:none; color:var(--mut); font:500 12px 'Jost',sans-serif; cursor:pointer }
    .ls .ls-seg button[aria-pressed=true] { background:rgba(201,168,76,.22); color:var(--au2) }

    .ls-body { flex:1; padding:14px; min-height:600px }

    .ls-grid { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:12px; grid-auto-rows:186px }

    .ls-item {
        --c:var(--lo);
        position:relative;
        display:grid;
        grid-template-columns:44px minmax(0,1fr);
        gap:14px;
        padding:14px;
        border-radius:18px;
        border:1px solid var(--ln2);
        background:rgba(0,0,0,.2);
        transition:border-color .2s,transform .3s var(--ease)
    }

    .ls-item:hover { transform:translateY(-3px); border-color:var(--ln) }
    .ls-item.sel { border-color:var(--au); background:rgba(201,168,76,.09) }
    .ls-item.critical { --c:var(--cr) }
    .ls-item.out { --c:var(--ou) }

    /* tangke: taas ng laman = stock ÷ reorder level */
    .ls-tank {
        position:relative;
        overflow:hidden;
        border-radius:14px;
        border:1px solid var(--ln);
        background:rgba(255,255,255,.04)
    }

    .ls-tank i { position:absolute; left:0; right:0; bottom:0; background:var(--c); opacity:.78; transition:height .6s var(--ease) }
    .ls-item.out .ls-tank { border-color:var(--ou); border-style:dashed }

    .ls-info { display:flex; flex-direction:column; min-width:0 }
    .ls-name { display:block; padding-right:24px; font-size:14px; font-weight:500; white-space:nowrap; overflow:hidden; text-overflow:ellipsis }
    .ls-cat { font-size:11px; color:var(--mut); white-space:nowrap; overflow:hidden; text-overflow:ellipsis }
    .ls-qty { display:flex; align-items:baseline; gap:6px; margin-top:6px }
    .ls-qty b { font:700 36px/1 'Cormorant Garamond',serif; font-variant-numeric:lining-nums tabular-nums }
    .ls-qty span { font-size:11.5px; color:var(--mut) }
    .ls-item.out .ls-qty b,.ls-item.critical .ls-qty b { color:var(--cr) }
    .ls-meta { margin-top:2px; font-size:11.5px; color:var(--mut) }
    .ls-meta strong { font-weight:600; color:var(--ink) }
    .ls-meta strong.crit { color:var(--cr) }
    .ls-meta strong.warn { color:var(--lo) }
    .ls .ls-info .b { margin-top:auto; min-height:32px; width:100% }

    .ls .ls-check { position:absolute; top:12px; right:12px; width:17px; height:17px; margin:0; accent-color:var(--au); cursor:pointer }

    .ls-tag { display:inline-block; padding:2px 9px; border-radius:20px; border:1px solid var(--ln); font-size:10.5px; color:var(--mut); white-space:nowrap }

    /* list view */
    .ls-tablewrap { overflow-x:auto }
    .ls table { width:100%; min-width:640px; border-collapse:collapse; font-size:12.5px }
    .ls th { padding:9px 8px; text-align:left; font-size:10px; font-weight:500; letter-spacing:.14em; text-transform:uppercase; color:var(--mut); border-bottom:1px solid var(--ln) }
    .ls td { padding:10px 8px; border-bottom:1px solid var(--ln2); vertical-align:middle }
    .ls td small { display:block; color:var(--mut); font-size:11px }
    .ls td .ls-check { position:static }

    .ls-nil { padding:90px 20px; text-align:center; color:var(--mut); font-size:13px }
    .ls-nil b { display:block; margin-bottom:6px; font:700 26px 'Cormorant Garamond',serif; color:var(--ink) }

    .ls-foot { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px; padding:10px 16px 14px; border-top:1px solid var(--ln2); font-size:11.5px; color:var(--mut) }
    .ls-foot .pager { margin:0; padding:0 }

    /* ── Restock queue ── */
    .ls-queue { display:flex; flex-direction:column; padding:18px }
    .ls-queue h3 { margin:0; font:700 22px 'Cormorant Garamond',serif; color:var(--ink) }
    .ls-queue > p { margin:2px 0 12px; font-size:11.5px; color:var(--mut) }
    .ls-q { flex:1; margin:0; padding:0; list-style:none; counter-reset:q }
    .ls-q li { counter-increment:q; display:grid; grid-template-columns:26px minmax(0,1fr) auto; align-items:center; gap:10px; padding:11px 0; border-bottom:1px solid var(--ln2) }
    .ls-q li::before { content:counter(q); display:grid; place-items:center; width:26px; height:26px; border-radius:9px; border:1px solid rgba(201,168,76,.45); color:var(--au2); font-size:11.5px }
    .ls-q b { display:block; font-size:12.5px; font-weight:500; white-space:nowrap; overflow:hidden; text-overflow:ellipsis }
    .ls-q small { display:block; font-size:10.5px; color:var(--mut) }
    .ls .ls-q .b { min-height:30px; padding:0 11px; font-size:11.5px }

    .ls-basket { margin-top:14px; padding:14px; border-radius:16px; border:1px dashed rgba(201,168,76,.5); background:rgba(201,168,76,.07) }
    .ls-basket p { margin:0 0 10px; font-size:12px; color:var(--mut) }
    .ls-basket p b { color:var(--au2) }
    .ls-basket div { display:flex; gap:8px }
    .ls-basket .au { flex:1 }

    /* ── Confirm modal ── */
    .ls-veil { position:fixed; inset:0; z-index:3000; display:flex; align-items:center; justify-content:center; padding:18px; background:rgba(0,0,0,.6); -webkit-backdrop-filter:blur(8px); backdrop-filter:blur(8px) }
    .ls-dlg { width:min(420px,100%); max-height:100%; overflow-y:auto; padding:22px; border-radius:24px; border:1px solid var(--ln); background:rgba(26,26,21,.92); box-shadow:0 30px 80px rgba(0,0,0,.6) }
    .ls-dlg h3 { margin:0 0 6px; font:700 24px 'Cormorant Garamond',serif }
    .ls-dlg p { margin:0 0 12px; font-size:12.5px; line-height:1.6; color:var(--mut) }
    .ls-dlg ul { margin:0 0 16px; padding:0; list-style:none; max-height:220px; overflow-y:auto }
    .ls-dlg li { display:flex; justify-content:space-between; gap:10px; padding:8px 0; border-bottom:1px solid var(--ln2); font-size:13px }
    .ls-dlg footer { display:flex; justify-content:flex-end; gap:8px }

    /* ── Fixed size: sakto sa espasyo sa ilalim ng topbar, sa loob nag-i-scroll ── */
    .ls.fit { gap:14px; overflow:visible }
    .ls.fit::after { top:auto; bottom:0 }
    .ls.fit .ls-over { flex:none; gap:22px; padding:14px 20px }
    .ls.fit .ls-ring,.ls.fit .ls-ring svg { width:116px !important; height:116px !important }
    .ls.fit .ls-ring b { font-size:29px }
    .ls.fit .ls-ring small { font-size:8px; letter-spacing:.05em }
    .ls.fit .ls-over-hd { margin-bottom:10px }
    .ls.fit .ls-over-hd h2 { font-size:24px }
    .ls.fit .ls-stat { padding:8px 14px }
    .ls.fit .ls-stat b { font-size:25px }
    .ls.fit .ls-main { flex:1; min-height:0; grid-template-rows:minmax(0,1fr) }
    .ls.fit .ls-shelf,.ls.fit .ls-queue { min-height:0; overflow:hidden }
    .ls.fit .ls-bar { padding:12px 14px }
    .ls.fit .ls-body { min-height:0; overflow-y:auto; padding:12px; scrollbar-width:thin; scrollbar-color:rgba(201,168,76,.35) transparent }
    .ls.fit .ls-grid { height:100%; grid-template-rows:repeat(3,minmax(170px,1fr)); grid-auto-rows:minmax(170px,1fr); gap:10px }
    .ls.fit .ls-item { padding:11px 12px }
    .ls.fit .ls-check { top:10px; right:10px }
    .ls.fit .ls-qty { margin-top:2px }
    .ls.fit .ls-qty b { font-size:30px }
    .ls.fit .ls-info .b { min-height:30px }
    .ls.fit .ls-nil { display:flex; flex-direction:column; align-items:center; justify-content:center; height:100%; padding:20px }
    .ls.fit .ls-q { min-height:0; overflow-y:auto; scrollbar-width:thin }
    .ls.fit .ls-q .ls-nil { height:100% }
    .ls.fit .ls-foot { flex:none; min-height:54px; padding:8px 16px }

    .ls-print { display:none }

    @media(max-width:1180px) {
        .ls-grid { grid-template-columns:repeat(2,minmax(0,1fr)) }
        .ls-main { grid-template-columns:minmax(0,1fr) }
    }

    @media(max-width:760px) {
        .ls-over { grid-template-columns:minmax(0,1fr); justify-items:center; padding:18px 14px }
        .ls-over-r { width:100% }
        .ls-stats { grid-template-columns:repeat(2,minmax(0,1fr)) }
        .ls-body { min-height:0 }
    }

    @media(max-width:560px) {
        .ls-grid { grid-template-columns:minmax(0,1fr) }
    }

    @media(prefers-reduced-motion:reduce) {
        .ls * { transition:none !important }
    }

    @media print {
        .ls,.ls.fit { height:auto !important }
        #sidebar,.sidebar,.topbar,.ls-screen,.ls-veil { display:none !important }
        html,body,.main,.content { background:#fff !important; margin:0 !important; padding:0 !important }
        .ls { display:block; width:100% !important; max-width:none !important; margin:0 !important; color:#000 }
        .ls::before,.ls::after { display:none }
        .ls-print { display:block }
        .ls-print h1 { margin:0 0 8px; font:700 20px 'Cormorant Garamond',serif; color:#000 }
        .ls-print table { min-width:0; font-size:11px }
        .ls-print th,.ls-print td { border:1px solid #999; color:#000; padding:4px 6px }
        .ls-print tr { break-inside:avoid }
    }

</style>

CSS;

adminPageStart('Low Stock Alerts', 'Reports · Inventory', $css, $topRight);
?>
<div class="ls" id="ls">

    <section class="ls-screen ls-glass ls-over">
        <div class="ls-ring" id="ring" role="img">
            <svg viewBox="0 0 120 120" aria-hidden="true">
                <circle cx="60" cy="60" r="50" stroke="rgba(255,255,255,.08)"/>
                <circle cx="60" cy="60" r="50" stroke="#6aaa52" data-arc="ok"/>
                <circle cx="60" cy="60" r="50" stroke="#d98a2b" data-arc="low"/>
                <circle cx="60" cy="60" r="50" stroke="#e86a6a" data-arc="critical"/>
                <circle cx="60" cy="60" r="50" stroke="#b9382c" data-arc="out"/>
            </svg>
            <div><b id="healthPct">0%</b><small>well stocked</small></div>
        </div>
        <div class="ls-over-r">
            <div class="ls-over-hd">
                <div><h2>Stock health</h2><p id="healthTxt"></p></div>
                <div class="ls-acts">
                    <a class="b" id="exportBtn" href="admin-lowstock-alerts.php?export=csv">Export CSV</a>
                    <button type="button" class="b" onclick="window.print()">Print</button>
                </div>
            </div>
            <div class="ls-stats" id="stats"></div>
        </div>
    </section>

    <div class="ls-screen ls-main">

        <section class="ls-glass ls-shelf">
            <div class="ls-bar">
                <input type="search" id="fSearch" placeholder="Search products…" aria-label="Search products" autocomplete="off">
                <select id="fBranch" aria-label="Branch"></select>
                <select id="fSort" aria-label="Sort by">
                    <option value="stock">Lowest stock</option>
                    <option value="days">Running out first</option>
                    <option value="name">Name A–Z</option>
                </select>
                <div class="ls-seg" role="group" aria-label="View">
                    <button type="button" data-view="shelf" aria-pressed="true">Shelf</button>
                    <button type="button" data-view="list" aria-pressed="false">List</button>
                </div>
            </div>
            <div class="ls-body" id="body"></div>
            <div class="ls-foot" title="Critical = 5 units or fewer. Avg / day and Days left come from the last 14 days of orders (cancelled orders excluded)."><span><b id="countMeta"></b> · Critical = 5 or fewer · Avg/day from last 14 days</span><div class="pager" id="pager"></div></div>
        </section>

        <aside class="ls-glass ls-queue">
            <h3>Restock next</h3>
            <p>Most urgent first, by days of stock left</p>
            <ol class="ls-q" id="queue"></ol>
            <div class="ls-basket">
                <p id="selTxt"></p>
                <div>
                    <button type="button" class="b au" id="bulkBtn">Restock selected</button>
                    <button type="button" class="b" id="clearBtn">Clear</button>
                </div>
            </div>
        </aside>

    </div>

    <div class="ls-print" id="printArea"></div>

</div>

<div class="ls-veil" id="veil" hidden>
    <div class="ls-dlg" role="dialog" aria-modal="true" aria-labelledby="dlgT">
        <h3 id="dlgT">Restock selected</h3>
        <p>Each product is restocked the same way as its Restock button.</p>
        <ul id="dlgList"></ul>
        <footer>
            <button type="button" class="b" id="dlgNo">Cancel</button>
            <button type="button" class="b au" id="dlgYes">Restock all</button>
        </footer>
    </div>
</div>
<?php adminPageEnd(); ?>
<script>
(function () {

    const {$, esc, num, cap, toast, buildPager} = AD;
    const PER_PAGE = 9, REFRESH_MS = 15000;

    let S = <?= json_encode($initial, $jsonFlags) ?>;

    const F = { q: '', branch: 'all', status: 'all', sort: 'stock', view: 'shelf' };
    const selected = new Set(), working = new Set();

    let page = 1, busy = false, fails = 0;

    const status = p => p.stock <= 0 ? 'out' : (p.stock <= 5 ? 'critical' : 'low');
    const LBL = { out: 'Out of stock', critical: 'Critical', low: 'Low' };
    const daysTxt = p => p.days == null ? '—' : p.days <= 0 ? 'Sold out' : '~' + (p.days < 10 ? p.days.toFixed(1) : Math.round(p.days)) + ' d';
    const daysCls = p => p.days == null ? '' : p.days <= 3 ? 'crit' : p.days <= 7 ? 'warn' : '';
    const urgency = (a, b) => (a.days ?? 1e9) - (b.days ?? 1e9) || a.stock - b.stock || a.name.localeCompare(b.name);
    const counts = () => { const c = { out: 0, critical: 0, low: 0 }; S.items.forEach(p => c[status(p)]++); return c; };
    const set = (el, html) => { if (el.innerHTML !== html) el.innerHTML = html; };

    /* sakto ang laki sa espasyo sa tabi ng sidebar at ilalim ng topbar */
    const root = $('#ls');
    const holder = root.parentElement, holderPad = holder.style.paddingBottom;

    function fit() {

        const side = (document.getElementById('sidebar') || document.querySelector('.sidebar'))?.getBoundingClientRect();
        const left = side && side.right > 0 && side.right < innerWidth / 2 ? side.right : 0;
        const right = document.documentElement.clientWidth;
        const put = (k, v) => root.style.setProperty(k, v, 'important');

        if (side) {                              // walang sidebar na mahanap: bahala na ang margin:auto

            put('width', Math.min(1800, right - left - (right - left > 700 ? 56 : 24)) + 'px');
            put('max-width', 'none');
            put('margin-left', '0px');
            put('margin-right', '0px');

            const r = root.getBoundingClientRect();

            put('margin-left', (left + right - r.left - r.right) / 2 + 'px');

        }

        const space = innerHeight - (root.getBoundingClientRect().top + scrollY) - 20;
        const fixed = right - left > 1000 && space >= 600;        // maliit na screen: normal na scroll

        root.classList.toggle('fit', fixed);
        holder.style.paddingBottom = fixed ? '0px' : holderPad;

        if (fixed) put('height', space + 'px');
        else root.style.removeProperty('height');

    }

    function renderOverview() {

        const c = counts(), total = Math.max(S.total, S.items.length), okN = total - S.items.length;
        const pct = total ? Math.floor(okN / total * 100) : 100, len = 2 * Math.PI * 50;

        let start = 0;

        [['ok', okN], ['low', c.low], ['critical', c.critical], ['out', c.out]].forEach(([k, n]) => {

            const arc = root.querySelector(`[data-arc="${k}"]`), part = total ? n / total * len : 0;

            arc.style.strokeDasharray = `${part} ${len - part}`;
            arc.style.strokeDashoffset = -start;
            start += part;

        });

        $('#healthPct').textContent = pct + '%';
        $('#ring').setAttribute('aria-label', pct + '% of products are well stocked');
        $('#healthTxt').textContent = S.items.length ? `${num(S.items.length)} of ${num(total)} products need restocking` : `All ${num(total)} products are well stocked`;

        const tiles = [['all', 'To restock', S.items.length], ['out', 'Out of stock', c.out], ['critical', 'Critical (5 or fewer)', c.critical], ['low', 'Low stock', c.low]];

        if (!$('#stats').children.length)

            $('#stats').innerHTML = tiles.map(([k, l]) => `<button type="button" class="ls-stat s-${k}" data-status="${k}"><b></b><span>${l}</span></button>`).join('');

        tiles.forEach(([k, , n]) => {

            const el = root.querySelector(`[data-status="${k}"]`);

            el.querySelector('b').textContent = num(n);
            el.setAttribute('aria-pressed', F.status === k);

        });

    }

    function renderBranches() {

        const list = [...new Set(S.items.map(p => p.branch))].sort(), el = $('#fBranch');

        if (F.branch !== 'all' && !list.includes(F.branch)) F.branch = 'all';

        const html = '<option value="all">All branches</option>' + list.map(b => `<option value="${esc(b)}">${esc(cap(b))}</option>`).join('');

        if (el.dataset.sig !== html) { el.innerHTML = html; el.dataset.sig = html; }

        el.value = F.branch;

    }

    function filtered() {

        const q = F.q.trim().toLowerCase();
        const rows = S.items.filter(p => (F.branch === 'all' || p.branch === F.branch) && (F.status === 'all' || status(p) === F.status)
            && (!q || (p.name + ' ' + p.category).toLowerCase().includes(q)));

        if (F.sort === 'days') rows.sort(urgency);
        if (F.sort === 'name') rows.sort((a, b) => a.name.localeCompare(b.name));

        return rows;

    }

    const check = p => `<input type="checkbox" class="ls-check" data-pick="${p.id}" aria-label="Select ${esc(p.name)}" ${selected.has(p.id) ? 'checked' : ''}>`;
    const restockBtn = p => `<button type="button" class="b" data-restock="${p.id}" ${working.has(p.id) ? 'disabled' : ''}>${working.has(p.id) ? 'Working…' : 'Restock'}</button>`;

    const card = p => {

        const s = status(p), pct = Math.min(100, Math.max(0, p.stock / Math.max(1, p.reorder) * 100));

        return `
            <article class="ls-item ${s} ${selected.has(p.id) ? 'sel' : ''}">
                <div class="ls-tank" title="${Math.round(pct)}% of reorder level"><i style="height:${pct}%"></i></div>
                <div class="ls-info">
                    <span class="ls-name" title="${esc(p.name)}">${esc(p.name)}</span>
                    <span class="ls-cat">${esc(cap(p.branch))} · ${esc(p.category || 'No category')}</span>
                    <div class="ls-qty"><b>${num(p.stock)}</b><span>of ${num(p.reorder)} · ${LBL[s]}</span></div>
                    <div class="ls-meta">Days left <strong class="${daysCls(p)}">${daysTxt(p)}</strong> · ${p.vel > 0 ? p.vel.toFixed(1) : '—'}/day</div>
                    <div class="ls-meta">Suggested <strong>+${num(p.suggest)}</strong></div>
                    ${restockBtn(p)}
                </div>
                ${check(p)}
            </article>`;

    };

    const tableHtml = (rows, actions) => `
        <table>
            <thead><tr>${actions ? '<th></th>' : ''}<th>Product</th><th>Branch</th><th>Stock / Reorder</th><th>Status</th><th>Avg / day</th><th>Days left</th><th>Suggested</th>${actions ? '<th></th>' : ''}</tr></thead>
            <tbody>${rows.map(p => `
                <tr>
                    ${actions ? `<td>${check(p)}</td>` : ''}
                    <td>${esc(p.name)}<small>${esc(p.category || '—')}</small></td>
                    <td>${esc(cap(p.branch))}</td>
                    <td>${num(p.stock)} / ${num(p.reorder)}</td>
                    <td>${LBL[status(p)]}</td>
                    <td>${p.vel > 0 ? p.vel.toFixed(1) : '—'}</td>
                    <td>${daysTxt(p)}</td>
                    <td>+${num(p.suggest)}</td>
                    ${actions ? `<td>${restockBtn(p)}</td>` : ''}
                </tr>`).join('')}
            </tbody>
        </table>`;

    function renderShelf() {

        const rows = filtered(), pages = Math.max(1, Math.ceil(rows.length / PER_PAGE));

        if (page > pages) page = pages;

        const shown = rows.slice((page - 1) * PER_PAGE, page * PER_PAGE);

        $('#countMeta').textContent = rows.length === S.items.length ? S.items.length + ' item(s)' : rows.length + ' of ' + S.items.length + ' item(s)';

        set($('#body'), !shown.length
            ? `<div class="ls-nil">${S.items.length ? '<b>No match</b>No products match your filters.' : '<b>✓ All stocked</b>All products are well-stocked.'}</div>`
            : F.view === 'shelf'
                ? `<div class="ls-grid">${shown.map(card).join('')}</div>`
                : `<div class="ls-tablewrap">${tableHtml(shown, true)}</div>`);

        buildPager($('#pager'), rows.length, page, PER_PAGE, 'data-pg');

        $('#printArea').innerHTML = `<h1>SIPPERÉ Café — Low Stock Alerts · ${new Date().toLocaleString()}</h1>${tableHtml(rows, false)}`;

    }

    function renderQueue() {

        const top = [...S.items].sort(urgency).slice(0, 5);

        set($('#queue'), top.map(p => `
            <li>
                <span><b title="${esc(p.name)}">${esc(p.name)}</b><small>${esc(cap(p.branch))} · ${num(p.stock)} left · ${daysTxt(p)}</small></span>
                ${restockBtn(p)}
            </li>`).join('') || '<div class="ls-nil">Nothing to restock.</div>');

        $('#selTxt').innerHTML = selected.size ? `<b>${selected.size}</b> product(s) selected` : 'Tick products on the shelf to restock them together.';
        $('#bulkBtn').disabled = !selected.size || working.size > 0;
        $('#clearBtn').disabled = !selected.size;

    }

    function renderAll() {

        const ids = new Set(S.items.map(p => p.id));

        selected.forEach(id => { if (!ids.has(id)) selected.delete(id); });

        renderBranches();
        renderOverview();
        renderShelf();
        renderQueue();

        document.title = (S.items.length ? '(' + S.items.length + ') ' : '') + 'Low Stock Alerts — SIPPERÉ Café';

    }

    async function refresh(force) {

        if (busy) { if (force) setTimeout(() => refresh(true), 600); return; }
        if (document.hidden) return;

        busy = true;

        try {

            const r = await fetch('admin-lowstock-alerts.php?data=1', { cache: 'no-store', credentials: 'same-origin' });

            if (!r.ok || r.redirected) throw new Error(r.status);

            S = await r.json();
            fails = 0;
            renderAll();

            $('#liveDot').classList.remove('off');
            $('#liveTxt').textContent = 'Live';
            $('#liveTime').textContent = ' · ' + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });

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

    /* parehong restock_handler.php gaya ng dati, isa-isa bawat produkto */
    async function restock(ids) {

        ids = ids.filter(id => !working.has(id));

        if (!ids.length) return;

        ids.forEach(id => working.add(id));
        renderAll();

        let ok = 0, last = null;

        for (const id of ids) {

            try {

                const d = await (await fetch('restock_handler.php?id=' + encodeURIComponent(id), { credentials: 'same-origin' })).json();

                if (!d.success) throw new Error(d.message || 'Could not restock.');

                ok++;
                last = d;
                selected.delete(id);

            } catch (err) {

                toast('Error: ' + esc(err.message), 'err');

            }

            working.delete(id);

        }

        if (ok === 1) toast('<b>' + esc(last.name || 'Product') + '</b> restocked to ' + esc(last.stock) + ' units.', 'ok');
        else if (ok > 1) toast('<b>' + ok + ' products</b> restocked.', 'ok');

        renderAll();
        refresh(true);

    }

    const veil = $('#veil');

    function closeDialog() {

        veil.hidden = true;
        $('#bulkBtn').focus();

    }

    document.addEventListener('click', e => {

        const pg = e.target.closest('[data-pg]');

        if (pg && !pg.disabled) { page = +pg.dataset.pg; renderShelf(); return; }

        const st = e.target.closest('[data-status]');

        if (st) { F.status = st.dataset.status; page = 1; renderOverview(); renderShelf(); return; }

        const view = e.target.closest('[data-view]');

        if (view) {

            F.view = view.dataset.view;
            document.querySelectorAll('[data-view]').forEach(b => b.setAttribute('aria-pressed', b === view));
            renderShelf();
            return;

        }

        const btn = e.target.closest('[data-restock]');

        if (btn) restock([+btn.dataset.restock]);

    });

    document.addEventListener('change', e => {

        const pick = e.target.closest('[data-pick]');

        if (!pick) return;

        const id = +pick.dataset.pick;

        pick.checked ? selected.add(id) : selected.delete(id);
        renderShelf();
        renderQueue();
        root.querySelector(`#body [data-pick="${id}"]`)?.focus();

    });

    $('#fSearch').addEventListener('input', e => { F.q = e.target.value; page = 1; renderShelf(); });
    $('#fBranch').addEventListener('change', e => { F.branch = e.target.value; page = 1; renderShelf(); });
    $('#fSort').addEventListener('change', e => { F.sort = e.target.value; page = 1; renderShelf(); });

    $('#clearBtn').addEventListener('click', () => { selected.clear(); renderShelf(); renderQueue(); });

    let pending = [];

    $('#bulkBtn').addEventListener('click', () => {

        const list = S.items.filter(p => selected.has(p.id));

        pending = list.map(p => p.id);
        $('#dlgList').innerHTML = list.map(p => `<li><span>${esc(p.name)} <small>(${esc(cap(p.branch))})</small></span><span>${num(p.stock)} left</span></li>`).join('');
        document.body.appendChild(veil);          // para laging nasa ibabaw ng layout
        veil.hidden = false;
        $('#dlgNo').focus();

    });

    $('#dlgNo').addEventListener('click', closeDialog);
    $('#dlgYes').addEventListener('click', () => { closeDialog(); restock(pending); });
    veil.addEventListener('click', e => { if (e.target === veil) closeDialog(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && !veil.hidden) closeDialog(); });

    renderAll();
    fit();
    addEventListener('resize', fit);
    addEventListener('load', fit);
    document.fonts?.ready.then(fit);

    setInterval(refresh, REFRESH_MS);

    document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });

})();
</script>
</body>
</html>