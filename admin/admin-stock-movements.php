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

    /* ══════════════════════════════════════════════════════════════════════
       STOCK MOVEMENTS — "stock journal": daily flow, filter console, timeline.
       Glass at solid na kulay lang, walang gradient.
       ══════════════════════════════════════════════════════════════════════ */
    .sm {
        --ink:#f0ead8;
        --mut:#a6a390;
        --au:#c9a84c;
        --au2:#e0c377;
        --in:#7cbc64;
        --out:#e0952f;
        --bad:#e86a6a;
        --inf:#6fa8d6;
        --ln:rgba(255,255,255,.13);
        --ln2:rgba(255,255,255,.08);
        --ease:cubic-bezier(.22,1,.36,1);
        position:relative;
        isolation:isolate;
        display:flex;
        flex-direction:column;
        gap:16px;
        width:100%;
        max-width:1180px;
        margin:0 auto;
        font-family:'Jost',sans-serif;
        color:var(--ink)
    }

    .sm *,.sm *::before,.sm *::after { box-sizing:border-box }
    .sm [hidden] { display:none !important }

    .sm::before,.sm::after {
        content:'';
        position:absolute;
        z-index:-1;
        width:340px;
        height:340px;
        border-radius:50%;
        filter:blur(100px);
        pointer-events:none
    }

    .sm::before { top:30px; right:0; background:rgba(201,168,76,.17) }
    .sm::after { top:520px; left:0; background:rgba(111,168,214,.11) }

    .sm-glass {
        background:rgba(255,255,255,.052);
        border:1px solid var(--ln);
        border-radius:24px;
        box-shadow:0 24px 60px rgba(0,0,0,.34),inset 0 1px 0 rgba(255,255,255,.14);
        -webkit-backdrop-filter:blur(28px) saturate(170%);
        backdrop-filter:blur(28px) saturate(170%)
    }

    .sm .b {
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

    .sm .b:hover { background:rgba(201,168,76,.15); border-color:rgba(201,168,76,.55); transform:translateY(-1px) }
    .sm .b.au { background:var(--au); border-color:var(--au); color:#17130a; font-weight:600 }
    .sm :focus-visible { outline:2px solid var(--au); outline-offset:2px }

    .sm input,.sm select {
        width:100%;
        height:38px;
        margin:0;
        padding:0 12px;
        border-radius:12px;
        border:1px solid var(--ln);
        background:rgba(0,0,0,.26);
        color:var(--ink);
        font:400 12.5px 'Jost',sans-serif;
        color-scheme:dark
    }

    .sm select option { background:#1a1a16 }

    .sm-head { display:flex; align-items:flex-end; justify-content:space-between; flex-wrap:wrap; gap:12px }
    .sm-head h2 { margin:0; font:700 34px/1.05 'Cormorant Garamond',serif; color:var(--ink) }
    .sm-head p { margin:3px 0 0; font-size:12.5px; color:var(--mut) }
    .sm-acts { display:flex; flex-wrap:wrap; gap:8px }

    /* ── Flow board ── */
    .sm-flow { display:grid; grid-template-columns:290px minmax(0,1fr); overflow:hidden }

    .sm-nums { display:grid; grid-template-columns:1fr 1fr; border-right:1px solid var(--ln2) }
    .sm-num { min-width:0; padding:18px }
    .sm-num:nth-child(odd) { border-right:1px solid var(--ln2) }
    .sm-num:nth-child(n+3) { border-top:1px solid var(--ln2) }
    .sm-num small { display:block; font-size:10px; letter-spacing:.16em; text-transform:uppercase; color:var(--mut) }
    .sm-num b { display:block; margin-top:6px; font:700 clamp(24px,2.4vw,32px)/1.1 'Cormorant Garamond',serif; font-variant-numeric:lining-nums tabular-nums; overflow-wrap:anywhere }
    .sm-num.in b { color:var(--in) }
    .sm-num.out b { color:var(--out) }
    .sm-num.bad b { color:var(--bad) }

    .sm-chart { min-width:0; padding:16px 18px 10px }
    .sm-chart header { display:flex; justify-content:space-between; flex-wrap:wrap; gap:8px; margin-bottom:8px; font-size:11px; color:var(--mut) }
    .sm-chart header b { font:700 19px 'Cormorant Garamond',serif; color:var(--ink) }
    .sm-key { display:flex; align-items:center; gap:14px }
    .sm-key i { display:inline-block; width:8px; height:8px; margin-right:6px; border-radius:2px }

    /* pataas = pumasok, pababa = lumabas */
    .sm-days { display:grid; grid-template-columns:repeat(14,minmax(0,1fr)); gap:4px }

    .sm .sm-day {
        display:flex;
        flex-direction:column;
        align-items:center;
        min-width:0;
        margin:0;
        padding:4px 0;
        border:1px solid transparent;
        border-radius:10px;
        background:none;
        color:var(--mut);
        font:400 10px 'Jost',sans-serif;
        cursor:pointer
    }

    .sm .sm-day:hover { background:rgba(255,255,255,.05) }
    .sm .sm-day[aria-pressed=true] { border-color:var(--au); background:rgba(201,168,76,.13); color:var(--au2) }
    .sm-day .up,.sm-day .dn { display:flex; justify-content:center; width:100%; height:48px }
    .sm-day .up { align-items:flex-end; border-bottom:1px solid var(--ln) }
    .sm-day .dn { align-items:flex-start }
    .sm-day i { display:block; width:min(18px,70%); transition:height .5s var(--ease) }
    .sm-day .up i { background:var(--in); border-radius:5px 5px 0 0 }
    .sm-day .dn i { background:var(--out); border-radius:0 0 5px 5px }

    /* ── Console + journal ── */
    .sm-main { display:grid; grid-template-columns:290px minmax(0,1fr); gap:16px; height:680px }

    .sm-console { display:flex; flex-direction:column; gap:14px; min-height:0; overflow-y:auto; padding:18px; scrollbar-width:thin }
    .sm-field label { display:block; margin:0 0 5px; font-size:10px; letter-spacing:.16em; text-transform:uppercase; color:var(--mut) }
    .sm-two { display:grid; grid-template-columns:1fr; gap:8px }

    .sm-ranges { display:grid; grid-template-columns:repeat(4,1fr); gap:4px; padding:3px; border-radius:13px; border:1px solid var(--ln2); background:rgba(0,0,0,.24) }
    .sm .sm-ranges button { height:30px; margin:0; padding:0; border:0; border-radius:10px; background:none; color:var(--mut); font:500 11.5px 'Jost',sans-serif; cursor:pointer }
    .sm .sm-ranges button[aria-pressed=true] { background:rgba(201,168,76,.22); color:var(--au2) }

    .sm-types { display:flex; flex-direction:column; gap:5px }
    .sm .sm-type { display:flex; align-items:center; gap:10px; margin:0; padding:9px 12px; border-radius:12px; border:1px solid var(--ln2); background:rgba(0,0,0,.18); color:var(--ink); font:400 12.5px 'Jost',sans-serif; text-align:left; cursor:pointer }
    .sm .sm-type[aria-pressed=true] { border-color:var(--c); background:rgba(255,255,255,.09) }
    .sm-type i { width:9px; height:9px; border-radius:3px; background:var(--c) }
    .sm-type span { flex:1 }
    .sm-type em { font-style:normal; font-size:11.5px; color:var(--mut) }

    .t-all { --c:var(--au) }
    .t-stock_in { --c:var(--inf) }
    .t-restock { --c:var(--in) }
    .t-stock_out { --c:var(--out) }
    .t-damaged { --c:var(--bad) }
    .t-adjustment { --c:var(--au) }

    .sm-journal { display:flex; flex-direction:column; min-width:0; min-height:0; overflow:hidden }
    .sm-jhd { display:flex; align-items:center; gap:12px; padding:14px 18px; border-bottom:1px solid var(--ln2) }
    .sm-jhd input { flex:1; min-width:0 }
    .sm-jhd span { font-size:11.5px; color:var(--mut); white-space:nowrap }
    .sm-scroll { flex:1; min-height:0; overflow-y:auto; scrollbar-width:thin; scrollbar-color:rgba(201,168,76,.35) transparent }

    .sm-date { position:sticky; top:0; z-index:2; display:flex; justify-content:space-between; gap:10px; padding:9px 20px; background:rgba(23,22,17,.95); border-bottom:1px solid var(--ln2); font-size:10.5px; letter-spacing:.15em; text-transform:uppercase; color:var(--au2) }
    .sm-date em { font-style:normal; letter-spacing:.04em; color:var(--mut) }

    .sm-entry { display:grid; grid-template-columns:64px 22px minmax(0,1fr); gap:10px; padding:0 18px 0 12px }
    .sm-time { padding-top:20px; text-align:right; font-size:11.5px; font-variant-numeric:tabular-nums }
    .sm-time small { display:block; font-size:10px; color:var(--mut) }

    .sm-spine { position:relative }
    .sm-spine::before { content:''; position:absolute; top:0; bottom:0; left:10px; width:2px; background:var(--ln2) }
    .sm-spine::after { content:''; position:absolute; top:21px; left:5px; width:12px; height:12px; border-radius:50%; background:var(--c); box-shadow:0 0 0 4px rgba(255,255,255,.07) }

    .sm-card { display:grid; grid-template-columns:minmax(0,1fr) auto; align-items:center; gap:4px 16px; margin:8px 0; padding:12px 16px; border-radius:16px; border:1px solid var(--ln2); background:rgba(0,0,0,.2); transition:border-color .2s,transform .3s var(--ease) }
    .sm-card:hover { border-color:var(--ln); transform:translateX(4px) }
    .sm-entry.new .sm-card { animation:smNew 2.4s ease }
    @keyframes smNew { 0%,25% { background:rgba(124,188,100,.28); border-color:var(--in) } }

    .sm-name { font-size:14px; font-weight:500; overflow-wrap:anywhere }
    .sm-badge { display:inline-block; margin-left:8px; padding:1px 9px; border-radius:20px; border:1px solid var(--c); color:var(--c); font-size:10px; font-weight:600; white-space:nowrap; vertical-align:2px }
    .sm-sub { grid-column:1; font-size:11.5px; color:var(--mut); overflow-wrap:anywhere }
    .sm-delta { grid-column:2; grid-row:1 / span 2; text-align:right }
    .sm-delta b { display:block; font:700 27px/1.1 'Cormorant Garamond',serif; font-variant-numeric:lining-nums tabular-nums }
    .sm-delta b.pos { color:var(--in) }
    .sm-delta b.neg { color:var(--bad) }
    .sm-delta small { font-size:11px; color:var(--mut); white-space:nowrap }

    .sm-nil { padding:110px 20px; text-align:center; font-size:13px; color:var(--mut) }
    .sm-nil b { display:block; margin-bottom:6px; font:700 26px 'Cormorant Garamond',serif; color:var(--ink) }

    .sm-foot { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px; min-height:58px; padding:10px 18px; border-top:1px solid var(--ln2); font-size:11.5px; color:var(--mut) }
    .sm-foot .pager { margin:0; padding:0 }

    .sm-print { display:none }

    @media(max-width:1020px) {
        .sm-flow { grid-template-columns:minmax(0,1fr) }
        .sm-nums { grid-template-columns:repeat(4,minmax(0,1fr)); border-right:0; border-bottom:1px solid var(--ln2) }
        .sm-num:nth-child(n+3) { border-top:0 }
        .sm-num:nth-child(2) { border-right:1px solid var(--ln2) }
        .sm-main { grid-template-columns:minmax(0,1fr); height:auto }
        .sm-console { overflow:visible }
        .sm-two { grid-template-columns:1fr 1fr }
        .sm-types { display:grid; grid-template-columns:repeat(auto-fill,minmax(150px,1fr)) }
        .sm-journal { height:640px }
    }

    @media(max-width:620px) {
        .sm-nums { grid-template-columns:1fr 1fr }
        .sm-num:nth-child(n+3) { border-top:1px solid var(--ln2) }
        .sm-days { gap:1px }
        .sm-day small { font-size:8.5px }
        .sm-two { grid-template-columns:1fr }
        .sm-entry { grid-template-columns:22px minmax(0,1fr); padding:0 10px 0 6px }
        .sm-spine { grid-column:1; grid-row:1 / span 2 }
        .sm-time { grid-column:2; grid-row:1; padding:10px 0 0; text-align:left }
        .sm-time small { display:inline; margin-left:6px }
        .sm-card { grid-column:2; grid-row:2; margin-top:4px; padding:10px 12px }
    }

    @media(prefers-reduced-motion:reduce) {
        .sm * { transition:none !important; animation:none !important }
    }

    @media print {
        #sidebar,.sidebar,.topbar,.sm-screen { display:none !important }
        html,body,.main,.content { background:#fff !important; margin:0 !important; padding:0 !important }
        .sm { display:block; width:100% !important; max-width:none !important; margin:0 !important; color:#000 }
        .sm::before,.sm::after { display:none }
        .sm-print { display:block }
        .sm-print h1 { margin:0 0 8px; font:700 20px 'Cormorant Garamond',serif; color:#000 }
        .sm-print table { width:100%; border-collapse:collapse; font-size:10.5px }
        .sm-print th,.sm-print td { border:1px solid #999; padding:4px 6px; text-align:left; color:#000 }
        .sm-print tr { break-inside:avoid }
    }

</style>
CSS;

adminPageStart('Stock Movements', 'Reports · Inventory', $css, $topRight);
?>
<div class="sm" id="sm">

    <div class="sm-screen sm-head">
        <div>
            <h2>Stock Journal</h2>
            <p id="periodTxt"></p>
        </div>
        <div class="sm-acts">
            <a class="b" id="exportBtn" href="admin-stock-movements.php?export=csv">Export CSV</a>
            <button type="button" class="b" onclick="window.print()">Print</button>
            <a class="b au" href="admin-inventory.php">Open Inventory →</a>
        </div>
    </div>

    <section class="sm-screen sm-glass sm-flow">
        <div class="sm-nums" id="nums"></div>
        <div class="sm-chart">
            <header>
                <b>Daily flow · last 14 days</b>
                <span class="sm-key"><span><i style="background:#7cbc64"></i>Units in</span><span><i style="background:#e0952f"></i>Units out</span></span>
            </header>
            <div class="sm-days" id="days"></div>
        </div>
    </section>

    <div class="sm-screen sm-main">

        <aside class="sm-glass sm-console">
            <div class="sm-field"><label for="hProduct">Product</label><select id="hProduct"></select></div>
            <div class="sm-two">
                <div class="sm-field"><label for="hFrom">From</label><input type="date" id="hFrom"></div>
                <div class="sm-field"><label for="hTo">To</label><input type="date" id="hTo"></div>
            </div>
            <div class="sm-ranges" id="ranges" role="group" aria-label="Quick range">
                <button type="button" data-range="0">Today</button>
                <button type="button" data-range="7">7 days</button>
                <button type="button" data-range="30">30 days</button>
                <button type="button" data-range="all">All</button>
            </div>
            <div class="sm-field">
                <label>Type</label>
                <div class="sm-types" id="types"></div>
            </div>
            <button type="button" class="b" id="resetBtn">Reset filters</button>
        </aside>

        <section class="sm-glass sm-journal">
            <div class="sm-jhd">
                <input type="search" id="hSearch" placeholder="Search product, reason or staff…" aria-label="Search product, reason or staff" autocomplete="off">
                <span id="histCount"></span>
            </div>
            <div class="sm-scroll" id="journal"></div>
            <div class="sm-foot"><span>Latest 1,000 matching movements.</span><div class="pager" id="histPager"></div></div>
        </section>

    </div>

    <div class="sm-print" id="printArea"></div>

</div>
<?php adminPageEnd(); ?>
<script>

(function () {

    const {$, esc, num, cap, buildPager} = AD;
    const TYPES = <?= json_encode(INV_TYPES, $jsonFlags) ?>;
    const PER_PAGE = 12;

    let S = <?= json_encode($initial, $jsonFlags) ?>;
    let F = <?= json_encode($filters, $jsonFlags) ?>;
    let skew = S.now * 1000 - Date.now(), page = 1, busy = false, again = false, fails = 0, seenIds = new Set(S.history.map(m => m.id)), newIds = new Set();
    let chart = F.from || F.to ? [] : S.history;          // datos ng 14-day chart (walang date filter)
    let typeCounts = {}, q = '';

    const root = $('#sm');
    const pad = n => String(n).padStart(2, '0');
    const nowS = () => (Date.now() + skew) / 1000;
    const dayKey = d => d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
    const dayAt = back => { const d = new Date(Date.now() + skew); d.setDate(d.getDate() - back); return d; };
    const ymd = back => dayKey(dayAt(back));
    const set = (el, html) => { if (el.dataset.html !== html) { el.innerHTML = html; el.dataset.html = html; } };
    const signed = d => (d > 0 ? '+' : d < 0 ? '−' : '') + num(Math.abs(d));

    const rel = ts => {

        const d = Math.max(0, nowS() - ts);

        if (d < 60) return 'Just now';
        if (d < 3600) return Math.floor(d / 60) + 'm ago';
        if (d < 86400) return Math.floor(d / 3600) + 'h ago';

        const x = Math.floor(d / 86400);

        return x < 30 ? x + 'd ago' : '30d+ ago';

    };

    const fmtTime = ts => new Date(ts * 1000).toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
    const fmtDate = ts => new Date(ts * 1000).toLocaleString('en-US', { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' });
    const fmtKey = (k, opts) => new Date(k + 'T12:00:00').toLocaleDateString('en-US', opts);

    function totals(list) {

        let inn = 0, out = 0, dmg = 0;

        list.forEach(m => {

            const d = m.new - m.prev;

            if (d > 0) inn += d;
            else out += -d;

            if (m.type === 'damaged') dmg += Math.abs(d);

        });

        return { inn, out, dmg };

    }

    /* gitna ng espasyo sa tabi ng sidebar */
    function center() {

        const side = (document.getElementById('sidebar') || document.querySelector('.sidebar'))?.getBoundingClientRect();

        if (!side) return;

        const left = side.right > 0 && side.right < innerWidth / 2 ? side.right : 0;
        const right = document.documentElement.clientWidth;
        const put = (k, v) => root.style.setProperty(k, v, 'important');

        put('width', Math.min(1180, right - left - (right - left > 700 ? 48 : 24)) + 'px');
        put('max-width', 'none');
        put('margin-left', '0px');
        put('margin-right', '0px');

        const r = root.getBoundingClientRect();

        put('margin-left', (left + right - r.left - r.right) / 2 + 'px');

    }

    function renderNums() {

        const t = totals(S.history);

        set($('#nums'), [
            ['', 'Movements', num(S.history.length)],
            ['in', 'Units in', '+' + num(t.inn)],
            ['out', 'Units out', '−' + num(t.out)],
            ['bad', 'Damaged', num(t.dmg)]
        ].map(([c, l, v]) => `<div class="sm-num ${c}"><small>${l}</small><b>${v}</b></div>`).join(''));

    }

    function renderChart() {

        const days = [];

        for (let back = 13; back >= 0; back--) {

            const key = ymd(back);

            days.push({ key, date: dayAt(back), ...totals(chart.filter(m => dayKey(new Date(m.ts * 1000)) === key)) });

        }

        const max = Math.max(1, ...days.map(d => Math.max(d.inn, d.out)));
        const height = v => v ? Math.max(3, v / max * 46) : 0;
        const box = $('#days'), focused = box.contains(document.activeElement) ? document.activeElement.dataset.day : null;

        set(box, days.map(d => `
            <button type="button" class="sm-day" data-day="${d.key}" aria-pressed="${F.from === d.key && F.to === d.key}"
                title="${fmtKey(d.key, { month: 'short', day: 'numeric' })}: +${d.inn} in, −${d.out} out" aria-label="${fmtKey(d.key, { month: 'long', day: 'numeric' })}: ${d.inn} in, ${d.out} out">
                <span class="up"><i style="height:${height(d.inn)}px"></i></span>
                <span class="dn"><i style="height:${height(d.out)}px"></i></span>
                <small>${d.date.getDate()}</small>
            </button>`).join(''));

        if (focused) box.querySelector(`[data-day="${focused}"]`)?.focus();

    }

    function renderFilters() {

        const html = [['0', 'All products'], ...S.products.map(p => [String(p.id), p.name])].map(([v, l]) => `<option value="${esc(v)}">${esc(l)}</option>`).join('');
        const sel = $('#hProduct');

        if (sel.dataset.sig !== html) { sel.innerHTML = html; sel.dataset.sig = html; }

        if (document.activeElement !== sel) sel.value = String(F.product);

        [['#hFrom', F.from], ['#hTo', F.to]].forEach(([s, v]) => {

            const el = $(s);

            if (document.activeElement !== el && el.value !== v) el.value = v;

        });

        document.querySelectorAll('#ranges button').forEach(c => {

            const r = c.dataset.range;

            c.setAttribute('aria-pressed', r === 'all' ? !F.from && !F.to : F.to === ymd(0) && F.from === ymd(r === '0' ? 0 : +r - 1));

        });

        /* kapag may piniling type, nananatili ang huling bilang ng iba */
        if (!F.type) {

            typeCounts = { '': S.history.length };
            S.history.forEach(m => typeCounts[m.type] = (typeCounts[m.type] || 0) + 1);

        } else typeCounts[F.type] = S.history.length;

        const box = $('#types'), focused = box.contains(document.activeElement) ? document.activeElement.dataset.type : null;

        set(box, [['', 'All types'], ...Object.entries(TYPES)].map(([k, l]) => `
            <button type="button" class="sm-type t-${k || 'all'}" data-type="${k}" aria-pressed="${F.type === k}">
                <i></i><span>${esc(l)}</span><em>${F.type ? (k === F.type ? num(typeCounts[k]) : '') : num(typeCounts[k] || 0)}</em>
            </button>`).join(''));

        if (focused !== null) box.querySelector(`[data-type="${focused}"]`)?.focus();

        const day = k => fmtKey(k, { month: 'short', day: 'numeric', year: 'numeric' });

        $('#periodTxt').textContent = !F.from && !F.to ? 'All recorded movements'
            : F.from === F.to ? day(F.from)
            : (F.from ? day(F.from) : 'Start') + ' – ' + (F.to ? day(F.to) : 'today');

        $('#exportBtn').href = 'admin-stock-movements.php?' + new URLSearchParams({ export: 'csv', product_id: F.product, type: F.type, date_from: F.from, date_to: F.to });

    }

    const searched = () => q ? S.history.filter(m => `${m.product} ${m.reason} ${m.by}`.toLowerCase().includes(q)) : S.history;

    function renderJournal() {

        const h = searched(), pages = Math.max(1, Math.ceil(h.length / PER_PAGE));

        if (page > pages) page = pages;

        const shown = h.slice((page - 1) * PER_PAGE, page * PER_PAGE);

        /* netong galaw bawat araw */
        const net = {};

        h.forEach(m => { const k = dayKey(new Date(m.ts * 1000)); net[k] = (net[k] || 0) + m.new - m.prev; });

        let last = '';

        set($('#journal'), shown.map(m => {

            const d = m.new - m.prev, key = dayKey(new Date(m.ts * 1000));
            const label = key === ymd(0) ? 'Today' : key === ymd(1) ? 'Yesterday' : fmtKey(key, { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' });
            const head = key !== last ? `<div class="sm-date"><span>${label}</span><em>net ${signed(net[key])} units</em></div>` : '';
            const type = TYPES[m.type] ? m.type : 'all';

            last = key;

            return head + `
                <div class="sm-entry t-${type} ${newIds.has(m.id) ? 'new' : ''}">
                    <div class="sm-time">${fmtTime(m.ts)}<small>${rel(m.ts)}</small></div>
                    <div class="sm-spine"></div>
                    <article class="sm-card">
                        <div class="sm-name">${esc(m.product || '—')}<span class="sm-badge">${esc(TYPES[m.type] || m.type)}</span></div>
                        <div class="sm-delta"><b class="${d > 0 ? 'pos' : d < 0 ? 'neg' : ''}">${signed(d)}</b><small>${num(m.prev)} → ${num(m.new)}</small></div>
                        <div class="sm-sub">${esc(cap(m.branch))} · ${m.reason ? esc(m.reason) : 'No reason given'} · by ${esc(m.by || '—')}</div>
                    </article>
                </div>`;

        }).join('') || `<div class="sm-nil"><b>No movements</b>${q ? 'Nothing matches your search.' : 'No movements match these filters.'}</div>`);

        $('#histCount').textContent = h.length ? (h.length >= 1000 ? 'Latest 1,000' : h.length + ' movement' + (h.length > 1 ? 's' : '')) : '';

        buildPager($('#histPager'), h.length, page, PER_PAGE, 'data-pg');

        $('#printArea').innerHTML = `<h1>SIPPERÉ Café — Stock Movements · ${esc($('#periodTxt').textContent)}</h1>
            <table>
                <tr><th>Date</th><th>Product</th><th>Branch</th><th>Type</th><th>Change</th><th>Previous → New</th><th>Reason</th><th>Recorded by</th></tr>
                ${h.map(m => `<tr><td>${esc(fmtDate(m.ts))}</td><td>${esc(m.product || '—')}</td><td>${esc(cap(m.branch))}</td><td>${esc(TYPES[m.type] || m.type)}</td><td>${signed(m.new - m.prev)}</td><td>${m.prev} → ${m.new}</td><td>${esc(m.reason || '—')}</td><td>${esc(m.by || '—')}</td></tr>`).join('') || '<tr><td colspan="8">No movements.</td></tr>'}
            </table>`;

    }

    function renderAll() {

        renderNums();
        renderChart();
        renderFilters();
        renderJournal();

    }

    async function getState(filters) {

        const params = new URLSearchParams({ ajax: 1, product_id: filters.product, type: filters.type, date_from: filters.from, date_to: filters.to });
        const r = await fetch('admin-stock-movements.php?' + params, { cache: 'no-store', credentials: 'same-origin' });

        if (r.redirected || !r.ok) throw new Error('auth');

        return r.json();

    }

    async function poll() {

        if (busy) { again = true; return; }

        busy = true;

        try {

            const asked = { ...F };
            const ns = await getState(asked);
            const flow = asked.from || asked.to ? (await getState({ ...asked, from: ymd(13), to: '' })).history : ns.history;

            fails = 0;

            if (JSON.stringify(asked) !== JSON.stringify(F)) { again = true; return; }   // nagbago ang filter habang naglo-load

            skew = ns.now * 1000 - Date.now();

            ns.history.forEach(m => {

                if (!seenIds.has(m.id)) { seenIds.add(m.id); newIds.add(m.id); }

            });

            S = ns;
            chart = flow;
            renderAll();
            newIds = new Set();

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

            if (again) { again = false; poll(); }

        }

    }

    function apply(changes) {

        Object.assign(F, changes);
        page = 1;
        renderFilters();
        renderChart();
        $('#journal').scrollTop = 0;
        poll();

    }

    $('#hProduct').addEventListener('change', e => apply({ product: +e.target.value || 0 }));
    $('#hFrom').addEventListener('change', e => apply({ from: e.target.value }));
    $('#hTo').addEventListener('change', e => apply({ to: e.target.value }));

    $('#hSearch').addEventListener('input', e => {

        q = e.target.value.trim().toLowerCase();
        page = 1;
        renderJournal();

    });

    $('#resetBtn').addEventListener('click', () => {

        q = '';
        $('#hSearch').value = '';
        apply({ product: 0, type: '', from: '', to: '' });

    });

    document.addEventListener('click', e => {

        const pg = e.target.closest('[data-pg]');

        if (pg && !pg.disabled) {

            page = +pg.dataset.pg;
            renderJournal();
            $('#journal').scrollTop = 0;
            return;

        }

        const type = e.target.closest('[data-type]');

        if (type) return apply({ type: type.dataset.type });

        const day = e.target.closest('[data-day]');

        if (day) {

            const k = day.dataset.day, on = F.from === k && F.to === k;

            return apply({ from: on ? '' : k, to: on ? '' : k });

        }

        const range = e.target.closest('#ranges button');

        if (!range) return;

        const v = range.dataset.range;

        apply(v === 'all' ? { from: '', to: '' } : { from: ymd(v === '0' ? 0 : +v - 1), to: ymd(0) });

    });

    center();
    addEventListener('resize', center);
    addEventListener('load', center);

    renderAll();

    if (F.from || F.to) poll();

    setInterval(poll, 10000);
    setInterval(renderJournal, 30000);                 // keep "5m ago" fresh

    document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); });

})();

</script>
</body>
</html>