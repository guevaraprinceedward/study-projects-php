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
        
        $sql = "SELECT m.id, m.product_id, m.type, m.quantity, m.previous_stock, m.new_stock, m.reason, UNIX_TIMESTAMP(m.created_at) AS ts,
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

            'id' => (int)$r['id'], 'pid' => (int)$r['product_id'], 'ts' => (int)$r['ts'], 'type' => (string)$r['type'],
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

    /* ── Itaas: (title + bilang) | (chart + mga button) ── */
    .sm-top,.sm-main { display:grid; grid-template-columns:minmax(330px,32%) minmax(0,1fr); gap:16px }

    .sm-intro { display:flex; flex-direction:column; min-width:0; overflow:hidden }
    .sm-title { padding:16px 20px 12px }
    .sm-title h2 { margin:0; font:700 32px/1.05 'Cormorant Garamond',serif; color:var(--ink) }
    .sm-title p { margin:3px 0 0; font-size:12.5px; color:var(--mut) }

    .sm-chead { display:flex; align-items:center; justify-content:space-between; gap:10px }
    .sm-chead > div:first-child { min-width:0 }
    .sm-nav { display:flex; align-items:center; gap:7px }
    .sm .sm-arrow { width:30px; height:30px; margin:0; padding:0; border-radius:10px; border:1px solid var(--ln); background:rgba(255,255,255,.05); color:var(--ink); font:400 16px/1 'Jost',sans-serif; cursor:pointer }
    .sm .sm-arrow:hover { border-color:var(--au); background:rgba(201,168,76,.15) }
    .sm-dots { display:flex; gap:5px }
    .sm .sm-dots button { width:7px; height:7px; margin:0; padding:0; border:0; border-radius:7px; background:rgba(255,255,255,.24); cursor:pointer; transition:width .35s var(--ease),background .2s }
    .sm .sm-dots button[aria-current=true] { width:20px; background:var(--au) }

    /* ── Carousel ── */
    .sm-car { flex:1; min-height:178px; overflow:hidden; border-top:1px solid var(--ln2); touch-action:pan-y }
    .sm-track { display:flex; height:100%; transition:transform .65s var(--ease) }
    .sm-slide { flex:0 0 100%; min-width:0; height:100%; display:flex; flex-direction:column }
    .sm-cap { display:flex; justify-content:space-between; gap:10px; padding:8px 20px 0; font-size:10px; letter-spacing:.16em; text-transform:uppercase; color:var(--au2) }
    .sm-nums { flex:1; min-height:0; display:grid; grid-template-columns:1fr 1fr; grid-template-rows:1fr 1fr }
    .sm-num { display:flex; flex-direction:column; justify-content:center; min-width:0; min-height:0; padding:2px 20px }
    .sm-num:nth-child(odd) { border-right:1px solid var(--ln2) }
    .sm-num:nth-child(n+3) { border-top:1px solid var(--ln2) }
    .sm-num small { display:block; font-size:10px; letter-spacing:.16em; text-transform:uppercase; color:var(--mut) }
    .sm-num b { display:block; font:700 clamp(22px,2vw,30px)/1.1 'Cormorant Garamond',serif; font-variant-numeric:lining-nums tabular-nums; overflow-wrap:anywhere }
    .sm-num.in b { color:var(--in) }
    .sm-num.out b { color:var(--out) }
    .sm-num.bad b { color:var(--bad) }

    .sm .sm-big { flex:1; min-height:0; display:flex; align-items:center; justify-content:space-between; gap:14px; margin:8px 14px 12px; padding:8px 16px; border-radius:16px; border:1px solid var(--ln2); background:rgba(0,0,0,.2); color:var(--ink); font:400 12px 'Jost',sans-serif; text-align:left; cursor:pointer }
    .sm .sm-big:hover { border-color:var(--au) }
    .sm-big span { min-width:0 }
    .sm-big strong { display:block; font-size:15px; font-weight:500; overflow:hidden; text-overflow:ellipsis; white-space:nowrap }
    .sm-big small { display:block; color:var(--mut); font-size:11.5px }
    .sm-big em { font:700 44px/1 'Cormorant Garamond',serif; font-style:normal; font-variant-numeric:lining-nums }
    .sm-bars { flex:1; min-height:0; display:flex; flex-direction:column; justify-content:space-evenly; padding:4px 20px 8px }
    .sm-bar { display:grid; grid-template-columns:78px minmax(0,1fr) 30px; align-items:center; gap:10px; font-size:11.5px }
    .sm-bar span:nth-child(2) { height:6px; border-radius:6px; background:rgba(255,255,255,.08); overflow:hidden }
    .sm-bar i { display:block; height:100%; border-radius:6px; background:var(--c) }
    .sm-bar em { font-style:normal; text-align:right; color:var(--mut) }

    /* ── Graph ── */
    .sm-chart { display:flex; flex-direction:column; min-width:0; padding:14px 18px 10px }
    .sm-chart header { display:flex; align-items:center; flex-wrap:wrap; gap:8px 14px; font-size:11px; color:var(--mut) }
    .sm-chart header > b { font:700 22px 'Cormorant Garamond',serif; color:var(--ink) }
    .sm-acts { display:flex; flex-wrap:wrap; gap:8px; margin-left:auto }
    .sm-seg { display:flex; gap:3px; padding:3px; border-radius:12px; border:1px solid var(--ln2); background:rgba(0,0,0,.26) }
    .sm .sm-seg button { height:28px; margin:0; padding:0 11px; border:0; border-radius:9px; background:none; color:var(--mut); font:500 11.5px 'Jost',sans-serif; white-space:nowrap; cursor:pointer }
    .sm .sm-seg button[aria-pressed=true] { background:rgba(201,168,76,.22); color:var(--au2) }
    .sm-sum { display:flex; flex-wrap:wrap; gap:4px 18px; margin:9px 0 2px; font-size:12px; color:var(--mut) }
    .sm-sum i { display:inline-block; width:8px; height:8px; margin-right:6px; border-radius:2px }
    .sm-sum strong { color:var(--ink); font-weight:600 }

    .sm-plot { flex:1; min-height:170px; display:grid; grid-template-columns:34px minmax(0,1fr); gap:8px }
    .sm-axis,.sm-area { position:relative; min-height:0 }
    .sm-axis span,.sm-gl { position:absolute; top:calc(20px + (100% - 46px) * var(--p)) }
    .sm-axis span { right:0; transform:translateY(-50%); font-size:10px; color:var(--mut); font-variant-numeric:tabular-nums }
    .sm-gl { left:0; right:0; border-top:1px dashed var(--ln2) }
    .sm-gl.base { border-top:1px solid var(--ln) }
    .sm-days { position:absolute; inset:0; display:flex; gap:4px }

    .sm .sm-day { flex:1; display:flex; flex-direction:column; min-width:0; min-height:0; margin:0; padding:0; border:0; border-radius:10px; background:none; color:var(--mut); font:400 10px 'Jost',sans-serif; cursor:pointer }
    .sm .sm-day:hover { background:rgba(255,255,255,.055) }
    .sm .sm-day[aria-pressed=true] { background:rgba(201,168,76,.16); color:var(--au2) }
    .sm-day .col { flex:1; min-height:0; display:flex; align-items:flex-end; justify-content:center; gap:3px; margin-top:20px }
    .sm-day i { position:relative; display:block; width:min(20px,38%); border-radius:5px 5px 0 0; transition:height .5s var(--ease) }
    .sm-day i.in { background:var(--in) }
    .sm-day i.out { background:var(--out) }
    .sm-day i em { position:absolute; left:50%; bottom:calc(100% + 2px); transform:translateX(-50%); font:600 10px 'Jost',sans-serif; font-style:normal; white-space:nowrap; color:var(--ink) }
    .sm-day small { display:block; height:26px; line-height:26px; white-space:nowrap }
    .sm-days.dense i em { display:none }
    .sm-days.dense { gap:1px }
    .sm-none { position:absolute; inset:0 0 26px; display:flex; align-items:center; justify-content:center; font-size:12px; color:var(--mut); pointer-events:none }

    /* ── Console + journal ── */
    .sm-main { height:680px }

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

    .sm-movers { flex:1; display:flex; flex-direction:column; min-height:0 }
    .sm-movers h3 { display:flex; justify-content:space-between; margin:0 0 6px; font:400 10px 'Jost',sans-serif; letter-spacing:.16em; text-transform:uppercase; color:var(--mut) }
    .sm-mlist { flex:1; min-height:0; overflow-y:auto; display:flex; flex-direction:column; gap:5px; scrollbar-width:thin }
    .sm .sm-mover { flex:none; display:grid; grid-template-columns:20px minmax(0,1fr) auto; align-items:center; gap:2px 10px; margin:0; padding:7px 12px; border-radius:12px; border:1px solid var(--ln2); background:rgba(0,0,0,.18); color:var(--ink); font:400 12.5px 'Jost',sans-serif; text-align:left; cursor:pointer }
    .sm .sm-mover:hover { border-color:var(--ln); background:rgba(255,255,255,.06) }
    .sm .sm-mover[aria-pressed=true] { border-color:var(--au); background:rgba(201,168,76,.14) }
    .sm-mover > b { grid-row:1 / span 2; font:700 18px 'Cormorant Garamond',serif; color:var(--au2) }
    .sm-mover > span { overflow:hidden; text-overflow:ellipsis; white-space:nowrap }
    .sm-mover > em { font-style:normal; font-size:11.5px; color:var(--mut); white-space:nowrap }
    .sm-mover > u { grid-column:2 / span 2; height:3px; border-radius:3px; background:rgba(255,255,255,.08); text-decoration:none; overflow:hidden }
    .sm-mover > u i { display:block; height:100%; background:var(--au) }
    .sm-mlist p { margin:0; padding:14px; text-align:center; font-size:12px; color:var(--mut) }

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
    .sm .sm-jhd select { width:150px; flex:none }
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
    .sm-card { cursor:pointer }
    .sm-card:hover { border-color:var(--au); transform:translateX(4px) }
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

    /* ── Fixed size: sakto sa espasyo sa ilalim ng topbar, sa loob nag-i-scroll ── */
    .sm.fit { gap:16px }
    .sm.fit::after { top:auto; bottom:0 }
    .sm.fit .sm-top { flex:none; height:clamp(262px,34%,310px); grid-template-rows:minmax(0,1fr) }
    .sm.fit .sm-title { padding:10px 18px 8px }
    .sm.fit .sm-title h2 { font-size:clamp(23px,1.6vw,28px); white-space:nowrap }
    .sm.fit .sm-car { min-height:0 }
    .sm.fit .sm-chart { padding:12px 18px 6px }
    .sm.fit .sm-plot { min-height:0 }
    .sm.fit .sm-intro,.sm.fit .sm-chart { min-height:0 }
    .sm.fit .sm-main { flex:1; height:auto; min-height:0; grid-template-rows:minmax(0,1fr) }
    .sm.fit .sm-console { gap:11px; padding:14px 18px }
    .sm.fit .sm-console > * { flex:none }
    .sm.fit .sm-console > .sm-movers { flex:1 0 118px }
    .sm.fit .sm-two { grid-template-columns:1fr 1fr }
    .sm.fit .sm-types { display:grid; grid-template-columns:1fr 1fr; gap:6px }
    .sm.fit .sm-type { padding:8px 12px }
        .sm.fit .sm-jhd { padding:12px 18px }
    .sm.fit .sm-foot { flex:none; min-height:54px; padding:8px 16px }
    .sm.fit .sm-nil { display:flex; flex-direction:column; align-items:center; justify-content:center; height:100%; padding:20px }

    .sm-print { display:none }

    @media(max-width:1020px) {
        .sm-top,.sm-main { grid-template-columns:minmax(0,1fr) }
        .sm-main { height:auto }
        .sm-console { overflow:visible }
        .sm-two { grid-template-columns:1fr 1fr }
        .sm-types { display:grid; grid-template-columns:repeat(auto-fill,minmax(150px,1fr)) }
        .sm-journal { height:640px }
    }

    @media(max-width:620px) {
        .sm-acts { margin-left:0 }
        .sm-days { gap:1px }
        .sm-day small { font-size:8.5px }
        .sm-day i em { display:none }
        .sm .sm-jhd select { width:120px }
        .sm-jhd > span { display:none }
        .sm-two { grid-template-columns:1fr }
        .sm-entry { grid-template-columns:22px minmax(0,1fr); padding:0 10px 0 6px }
        .sm-spine { grid-column:1; grid-row:1 / span 2 }
        .sm-time { grid-column:2; grid-row:1; padding:10px 0 0; text-align:left }
        .sm-time small { display:inline; margin-left:6px }
        .sm-card { grid-column:2; grid-row:2; margin-top:4px; padding:10px 12px }
    }

    /* ── Modal ng detalye (nasa body, gitna) ── */
    .smx { --ink:#f0ead8; --mut:#a6a390; --au:#c9a84c; --in:#7cbc64; --out:#e0952f; --bad:#e86a6a; --inf:#6fa8d6; position:fixed; inset:0; z-index:100000; display:flex; align-items:center; justify-content:center; padding:18px; background:rgba(5,5,4,.66); -webkit-backdrop-filter:blur(8px); backdrop-filter:blur(8px); font-family:'Jost',sans-serif; color:var(--ink) }
    .smx[hidden] { display:none }
    .smx * { box-sizing:border-box }
    .smx-box { width:min(460px,100%); max-height:100%; overflow-y:auto; padding:22px; border-radius:26px; border:1px solid rgba(255,255,255,.16); background:rgba(34,33,26,.86); box-shadow:0 40px 90px rgba(0,0,0,.6),inset 0 1px 0 rgba(255,255,255,.15); -webkit-backdrop-filter:blur(30px) saturate(170%); backdrop-filter:blur(30px) saturate(170%) }
    .smx-hd { display:flex; justify-content:space-between; align-items:flex-start; gap:12px }
    .smx h3 { margin:0 0 6px; font:700 27px/1.1 'Cormorant Garamond',serif; color:var(--ink); overflow-wrap:anywhere }
    .smx-badge { display:inline-block; padding:2px 11px; border-radius:20px; border:1px solid var(--c); color:var(--c); font-size:11px; font-weight:600 }
    .smx button { margin:0; min-height:38px; padding:0 14px; border-radius:12px; border:1px solid rgba(255,255,255,.14); background:rgba(255,255,255,.06); color:var(--ink); font:500 12.5px 'Jost',sans-serif; cursor:pointer }
    .smx button:hover { border-color:var(--au) }
    .smx button:disabled { opacity:.35; cursor:default }
    .smx button.au { background:var(--au); border-color:var(--au); color:#17130a; font-weight:600 }
    .smx :focus-visible { outline:2px solid var(--au); outline-offset:2px }
    .smx-flow { display:grid; grid-template-columns:1fr auto 1fr; align-items:center; gap:10px; margin:16px 0; text-align:center }
    .smx-flow div { padding:10px; border-radius:16px; background:rgba(0,0,0,.26); border:1px solid rgba(255,255,255,.08) }
    .smx-flow small { display:block; font-size:10px; letter-spacing:.16em; text-transform:uppercase; color:var(--mut) }
    .smx-flow b { font:700 32px/1.15 'Cormorant Garamond',serif; font-variant-numeric:lining-nums }
    .smx-flow em { font:700 24px 'Cormorant Garamond',serif; font-style:normal }
    .smx-flow em.pos { color:var(--in) }
    .smx-flow em.neg { color:var(--bad) }
    .smx dl { display:grid; grid-template-columns:100px minmax(0,1fr); gap:9px 12px; margin:0; font-size:13px }
    .smx dt { color:var(--mut); font-weight:400 }
    .smx dd { margin:0; overflow-wrap:anywhere }
    .smx-ft { display:flex; flex-wrap:wrap; gap:8px; margin-top:18px }
    .smx-ft button.au { flex:1 }

    @media(prefers-reduced-motion:reduce) {
        .sm * { transition:none !important; animation:none !important }
    }

    @media print {
        .sm,.sm.fit { height:auto !important }
        #sidebar,.sidebar,.topbar,.sm-screen,.smx { display:none !important }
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

    <div class="sm-screen sm-top">

        <section class="sm-glass sm-intro">
            <div class="sm-title sm-chead">
                <div>
                    <h2>Stock Journal</h2>
                    <p id="periodTxt"></p>
                </div>
                <div class="sm-nav">
                    <button type="button" class="sm-arrow" data-car="-1" aria-label="Previous card">‹</button>
                    <div class="sm-dots" id="dots"></div>
                    <button type="button" class="sm-arrow" data-car="1" aria-label="Next card">›</button>
                </div>
            </div>
            <div class="sm-car" id="car" aria-roledescription="carousel">
                <div class="sm-track" id="track">
                    <div class="sm-slide"></div>
                    <div class="sm-slide"></div>
                    <div class="sm-slide"></div>
                    <div class="sm-slide"></div>
                </div>
            </div>
        </section>

        <section class="sm-glass sm-chart">
            <header>
                <b>Stock flow</b>
                <div class="sm-seg" id="modes" role="group" aria-label="Graph range">
                    <button type="button" data-mode="active">Active days</button>
                    <button type="button" data-mode="14">14 days</button>
                    <button type="button" data-mode="30">30 days</button>
                </div>
                <div class="sm-acts">
                    <a class="b" id="exportBtn" href="admin-stock-movements.php?export=csv">Export CSV</a>
                    <button type="button" class="b" onclick="window.print()">Print</button>
                    <a class="b au" href="admin-inventory.php">Open Inventory →</a>
                </div>
            </header>
            <div class="sm-sum" id="sum"></div>
            <div class="sm-plot">
                <div class="sm-axis" id="axis"></div>
                <div class="sm-area" id="area">
                    <div id="grid"></div>
                    <div class="sm-days" id="days"></div>
                    <div class="sm-none" id="none" hidden>No movements in this period.</div>
                </div>
            </div>
        </section>

    </div>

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
            <div class="sm-movers">
                <h3><span>Top moving products</span><span>units</span></h3>
                <div class="sm-mlist" id="movers"></div>
            </div>
            <button type="button" class="b" id="resetBtn">Reset filters</button>
        </aside>

        <section class="sm-glass sm-journal">
            <div class="sm-jhd">
                <input type="search" id="hSearch" placeholder="Search product, reason or staff…" aria-label="Search product, reason or staff" autocomplete="off">
                <select id="hSort" aria-label="Sort">
                    <option value="new">Newest first</option>
                    <option value="old">Oldest first</option>
                    <option value="big">Biggest change</option>
                </select>
                <span id="histCount"></span>
            </div>
            <div class="sm-scroll" id="journal"></div>
            <div class="sm-foot"><span>Latest 1,000 matching movements.</span><div class="pager" id="histPager"></div></div>
        </section>

    </div>

    <div class="sm-print" id="printArea"></div>

    <div class="smx" id="modal" hidden>
        <div class="smx-box" role="dialog" aria-modal="true" aria-labelledby="mTitle" id="mBox"></div>
    </div>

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
    let typeCounts = {}, q = '', sort = 'new';
    let mode = 'active', slide = 0, carHold = false, openId = null, lastFocus = null;
    try { mode = localStorage.getItem('smMode') || 'active'; } catch (e) {}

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

    /* sakto ang laki sa espasyo sa tabi ng sidebar at ilalim ng topbar */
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

    const diff = m => m.new - m.prev;
    const tone = d => d > 0 ? 'var(--in)' : d < 0 ? 'var(--bad)' : 'var(--ink)';

    function renderNums() {

        const t = totals(S.history);
        const today = S.history.filter(m => dayKey(new Date(m.ts * 1000)) === ymd(0));
        const td = totals(today);
        const big = S.history.reduce((a, m) => !a || Math.abs(diff(m)) > Math.abs(diff(a)) ? m : a, null);
        const grid = cells => `<div class="sm-nums">${cells.map(([c, l, v]) => `<div class="sm-num ${c}"><small>${l}</small><b>${v}</b></div>`).join('')}</div>`;
        const count = {};

        S.history.forEach(m => count[m.type] = (count[m.type] || 0) + 1);

        const top = Math.max(1, ...Object.values(count));
        const slides = document.querySelectorAll('.sm-slide');

        set(slides[0], `<div class="sm-cap"><span>Overview</span></div>` + grid([
            ['', 'Movements', num(S.history.length)],
            ['in', 'Units in', '+' + num(t.inn)],
            ['out', 'Units out', '−' + num(t.out)],
            ['bad', 'Damaged', num(t.dmg)]
        ]));

        set(slides[1], `<div class="sm-cap"><span>Today</span></div>` + grid([
            ['', 'Movements', num(today.length)],
            ['in', 'Units in', (td.inn ? '+' : '') + num(td.inn)],
            ['out', 'Units out', (td.out ? '−' : '') + num(td.out)],
            ['', 'Net change', signed(td.inn - td.out)]
        ]));

        set(slides[2], `<div class="sm-cap"><span>Biggest change</span></div>` + (big ? `
            <button type="button" class="sm-big" data-open="${big.id}">
                <span><strong>${esc(big.product || '—')}</strong><small>${esc(TYPES[big.type] || big.type)} · ${esc(fmtDate(big.ts))}</small><small>Tap to view details</small></span>
                <em style="color:${tone(diff(big))}">${signed(diff(big))}</em>
            </button>` : `<div class="sm-bars"><small>No movements yet.</small></div>`));

        set(slides[3], `<div class="sm-cap"><span>By type</span><span>count</span></div><div class="sm-bars">${Object.entries(TYPES).map(([k, l]) => `
            <div class="sm-bar t-${k}"><span>${esc(l)}</span><span><i style="width:${(count[k] || 0) / top * 100}%"></i></span><em>${num(count[k] || 0)}</em></div>`).join('')}</div>`);

        showSlide(slide);

    }

    function showSlide(n) {

        const slides = document.querySelectorAll('.sm-slide');

        slide = (n + slides.length) % slides.length;
        $('#track').style.transform = `translateX(-${slide * 100}%)`;
        slides.forEach((el, i) => el.inert = i !== slide);
        set($('#dots'), [...slides].map((_, i) => `<button type="button" data-slide="${i}" aria-label="Card ${i + 1}" aria-current="${i === slide}"></button>`).join(''));

    }

    function chartDays() {

        const by = {};

        chart.forEach(m => (by[dayKey(new Date(m.ts * 1000))] ||= []).push(m));

        const keys = mode === 'active'
            ? Object.keys(by).sort().slice(-14)
            : Array.from({ length: +mode }, (_, i) => ymd(+mode - 1 - i));

        return keys.map(key => ({ key, ...totals(by[key] || []) }));

    }

    /* malinis na pinakamataas na bilang sa gilid ng graph */
    const niceMax = v => {

        const p = Math.pow(10, Math.floor(Math.log10(v)));

        return Math.max(2, [1, 2, 4, 5, 6, 8, 10].map(x => x * p).find(x => x >= v));

    };

    function renderChart() {

        const days = chartDays();
        const max = niceMax(Math.max(1, ...days.map(d => Math.max(d.inn, d.out))));
        const inn = days.reduce((a, d) => a + d.inn, 0), out = days.reduce((a, d) => a + d.out, 0);
        const bar = (v, c) => v ? `<i class="${c}" style="height:${Math.max(3, v / max * 100)}%"><em>${num(v)}</em></i>` : '';
        const every = days.length > 16 ? 5 : 1;
        const box = $('#days'), focused = box.contains(document.activeElement) ? document.activeElement.dataset.day : null;

        set($('#axis'), [[0, max], [.5, max / 2], [1, 0]].map(([p, v]) => `<span style="--p:${p}">${num(v)}</span>`).join(''));
        set($('#grid'), [0, .5, 1].map(p => `<div class="sm-gl ${p === 1 ? 'base' : ''}" style="--p:${p}"></div>`).join(''));

        box.classList.toggle('dense', days.length > 16);

        set(box, days.map((d, i) => {

            const label = (days.length - 1 - i) % every ? '' : fmtKey(d.key, mode === 'active' ? { month: 'short', day: 'numeric' } : { day: 'numeric' });
            const full = fmtKey(d.key, { month: 'long', day: 'numeric', year: 'numeric' });

            return `<button type="button" class="sm-day" data-day="${d.key}" aria-pressed="${F.from === d.key && F.to === d.key}"
                title="${full}: +${d.inn} in, −${d.out} out" aria-label="${full}: ${d.inn} in, ${d.out} out">
                <span class="col">${bar(d.inn, 'in')}${bar(d.out, 'out')}</span>
                <small>${label}</small>
            </button>`;

        }).join(''));

        $('#none').hidden = days.some(d => d.inn || d.out);

        set($('#sum'), `<span><i style="background:#7cbc64"></i>In <strong>+${num(inn)}</strong></span>
            <span><i style="background:#e0952f"></i>Out <strong>−${num(out)}</strong></span>
            <span>Net <strong>${signed(inn - out)}</strong></span>
            <span>Click a day to filter</span>`);

        document.querySelectorAll('#modes button').forEach(b => b.setAttribute('aria-pressed', b.dataset.mode === mode));

        if (focused) box.querySelector(`[data-day="${focused}"]`)?.focus();

    }

    function renderMovers() {

        const by = new Map();

        S.history.forEach(m => {

            const x = by.get(m.pid) || { pid: m.pid, name: m.product || '—', units: 0, n: 0 };

            x.units += Math.abs(diff(m));
            x.n++;
            by.set(m.pid, x);

        });

        const list = [...by.values()].sort((a, b) => b.units - a.units || b.n - a.n).slice(0, 8);
        const max = Math.max(1, list[0]?.units || 0);
        const box = $('#movers'), focused = box.contains(document.activeElement) ? document.activeElement.dataset.prod : null;

        set(box, list.map((x, i) => `
            <button type="button" class="sm-mover" data-prod="${x.pid}" aria-pressed="${F.product === x.pid}" title="${esc(x.name)} · ${x.n} movement${x.n > 1 ? 's' : ''}">
                <b>${i + 1}</b><span>${esc(x.name)}</span><em>${num(x.units)}</em><u><i style="width:${x.units / max * 100}%"></i></u>
            </button>`).join('') || '<p>No products moved yet.</p>');

        if (focused) box.querySelector(`[data-prod="${focused}"]`)?.focus();

    }

    function renderModal() {

        const list = searched(), i = list.findIndex(m => m.id === openId), m = list[i] || S.history.find(x => x.id === openId);

        if (!m) return closeModal();

        const d = diff(m);

        set($('#mBox'), `
            <div class="smx-hd">
                <div><h3 id="mTitle">${esc(m.product || '—')}</h3><span class="smx-badge t-${TYPES[m.type] ? m.type : 'all'}" style="--c:${({ stock_in: 'var(--inf)', restock: 'var(--in)', stock_out: 'var(--out)', damaged: 'var(--bad)' })[m.type] || 'var(--au)'}">${esc(TYPES[m.type] || m.type)}</span></div>
                <button type="button" data-m="close" aria-label="Close">✕</button>
            </div>
            <div class="smx-flow">
                <div><small>Before</small><b>${num(m.prev)}</b></div>
                <em class="${d > 0 ? 'pos' : d < 0 ? 'neg' : ''}">${signed(d)} →</em>
                <div><small>After</small><b>${num(m.new)}</b></div>
            </div>
            <dl>
                <dt>Date</dt><dd>${esc(fmtDate(m.ts))}</dd>
                <dt>Branch</dt><dd>${esc(cap(m.branch))}</dd>
                <dt>Reason</dt><dd>${esc(m.reason || 'No reason given')}</dd>
                <dt>Recorded by</dt><dd>${esc(m.by || '—')}</dd>
                <dt>Movement no.</dt><dd>#${m.id}</dd>
            </dl>
            <div class="smx-ft">
                <button type="button" data-m="prev" aria-label="Previous movement" ${i > 0 ? '' : 'disabled'}>‹</button>
                <button type="button" data-m="next" aria-label="Next movement" ${i >= 0 && i < list.length - 1 ? '' : 'disabled'}>›</button>
                <button type="button" data-m="copy">Copy details</button>
                <button type="button" class="au" data-m="product" data-pid="${m.pid}">All moves of this product</button>
            </div>`);

    }

    function openModal(id) {

        if ($('#modal').hidden) lastFocus = document.activeElement;

        openId = id;
        $('#modal').hidden = false;
        renderModal();
        $('#mBox [data-m=close]')?.focus();

    }

    function closeModal() {

        $('#modal').hidden = true;
        openId = null;

        if (lastFocus?.isConnected) lastFocus.focus();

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

    const searched = () => {

        const list = q ? S.history.filter(m => `${m.product} ${m.reason} ${m.by}`.toLowerCase().includes(q)) : [...S.history];

        if (sort === 'old') list.reverse();
        if (sort === 'big') list.sort((a, b) => Math.abs(b.new - b.prev) - Math.abs(a.new - a.prev));

        return list;

    };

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
            const head = sort !== 'big' && key !== last ? `<div class="sm-date"><span>${label}</span><em>net ${signed(net[key])} units</em></div>` : '';
            const type = TYPES[m.type] ? m.type : 'all';

            last = key;

            return head + `
                <div class="sm-entry t-${type} ${newIds.has(m.id) ? 'new' : ''}">
                    <div class="sm-time">${sort === 'big' ? fmtKey(key, { month: 'short', day: 'numeric' }) : fmtTime(m.ts)}<small>${rel(m.ts)}</small></div>
                    <div class="sm-spine"></div>
                    <article class="sm-card" data-open="${m.id}" tabindex="0" role="button" aria-label="View details: ${esc(m.product)}">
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
        renderMovers();
        renderJournal();

        if (openId !== null) renderModal();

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
            const flow = asked.from || asked.to ? (await getState({ ...asked, from: ymd(29), to: '' })).history : ns.history;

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

        const act = e.target.closest('[data-m]');

        if (e.target.id === 'modal' || act?.dataset.m === 'close') return closeModal();

        if (act) {

            const list = searched(), i = list.findIndex(m => m.id === openId), a = act.dataset.m;

            if (a === 'prev' || a === 'next') {

                const nx = list[i + (a === 'next' ? 1 : -1)];

                if (nx) { openId = nx.id; renderModal(); }

            } else if (a === 'product') {

                const pid = +act.dataset.pid;

                closeModal();
                apply({ product: pid });

            } else if (a === 'copy') {

                const m = S.history.find(x => x.id === openId);
                const text = `#${m.id} ${m.product} (${cap(m.branch)})\n${TYPES[m.type] || m.type}: ${m.prev} → ${m.new} (${signed(m.new - m.prev)})\n${fmtDate(m.ts)}\nReason: ${m.reason || '—'}\nBy: ${m.by || '—'}`;

                navigator.clipboard?.writeText(text).then(() => AD.toast('Details copied'), () => AD.toast('Hindi ma-copy'));

            }

            return;

        }

        const open = e.target.closest('[data-open]');

        if (open) return openModal(+open.dataset.open);

        const car = e.target.closest('[data-car],[data-slide]');

        if (car) return showSlide(car.dataset.slide !== undefined ? +car.dataset.slide : slide + +car.dataset.car);

        const md = e.target.closest('[data-mode]');

        if (md) {

            mode = md.dataset.mode;
            try { localStorage.setItem('smMode', mode); } catch (err) {}
            return renderChart();

        }

        const prod = e.target.closest('[data-prod]');

        if (prod) return apply({ product: F.product === +prod.dataset.prod ? 0 : +prod.dataset.prod });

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

    $('#hSort').addEventListener('change', e => { sort = e.target.value; page = 1; renderJournal(); });

    document.addEventListener('keydown', e => {

        if (!$('#modal').hidden) {

            if (e.key === 'Escape') closeModal();
            if (e.key === 'ArrowLeft') $('#mBox [data-m=prev]')?.click();
            if (e.key === 'ArrowRight') $('#mBox [data-m=next]')?.click();

            if (e.key === 'Tab') {                              // manatili ang focus sa loob ng modal

                const f = [...$('#mBox').querySelectorAll('button:not(:disabled)')], at = f.indexOf(document.activeElement);

                e.preventDefault();
                f[(at + (e.shiftKey ? -1 : 1) + f.length) % f.length]?.focus();

            }

            return;

        }

        const card = e.target.closest?.('.sm-card[data-open]');

        if (card && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); openModal(+card.dataset.open); }

    });

    /* carousel: kusang umiikot, tumitigil kapag naka-hover o naka-focus, puwedeng i-swipe */
    const car = $('#car'), intro = car.closest('.sm-intro');
    let downX = null;

    intro.addEventListener('mouseenter', () => carHold = true);
    intro.addEventListener('mouseleave', () => carHold = false);
    car.addEventListener('pointerdown', e => downX = e.clientX);
    car.addEventListener('pointerup', e => {

        if (downX !== null && Math.abs(e.clientX - downX) > 45) showSlide(slide + (e.clientX < downX ? 1 : -1));

        downX = null;

    });

    if (!matchMedia('(prefers-reduced-motion: reduce)').matches)
        setInterval(() => { if (!carHold && !intro.contains(document.activeElement) && !document.hidden && $('#modal').hidden) showSlide(slide + 1); }, 6000);

    document.body.appendChild($('#modal'));                  // para laging nasa gitna at nasa ibabaw ng sidebar

    renderAll();
    fit();
    addEventListener('resize', fit);
    addEventListener('load', fit);
    document.fonts?.ready.then(fit);

    if (F.from || F.to) poll();

    setInterval(poll, 10000);
    setInterval(renderJournal, 30000);                 // keep "5m ago" fresh

    document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); });

})();

</script>
</body>
</html>