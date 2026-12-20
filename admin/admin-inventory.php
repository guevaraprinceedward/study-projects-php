<?php
/**
 * admin-inventory.php — LIVE inventory dashboard.
 *
 *  • Live: nagre-refresh kada 5 segundo (nagfa-flash ang row kapag nagbago ang stock).
 *  • Dashboard: KPIs, 14-day in/out chart, stock health, "Needs reorder" at "Fastest moving" (view lang).
 *  • Current Stock table (7 products per page) — dito pa rin ang Record Movement at reorder level.
 *  • LIPAT NA SA REPORTS:
 *      - Movement History  -> admin-stock-movements.php
 *      - Low stock / restock -> admin-lowstock-alerts.php
 *  • Ang pagre-record ng movement ay gumagamit pa rin ng inventory_handler.php (action=record_movement).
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

    /* ───────────────────────── helpers ───────────────────────── */
    function invQ(mysqli $conn, string $sql): array {
        
        try { 
            
            $r = $conn->query($sql); 
            
            return ($r instanceof mysqli_result) ? $r->fetch_all(MYSQLI_ASSOC) : []; 
            
        } catch (Throwable $e) { 
            
            return []; 
            
        }

    }

    /** Pinakabagong movements (para sa live toast kapag may nag-record na iba) */
    function invRecent(mysqli $conn, int $limit): array {

        $limit = max(1, min(20, $limit));
        
        $rows = invQ($conn, 
        
            "SELECT m.id, m.type, m.previous_stock, m.new_stock, a.username 
             AS admin_username, p.name 
             AS product_name
             FROM inventory_movements m
             LEFT JOIN products p 
             ON p.id = m.product_id
             LEFT JOIN admins a   
             ON a.id = m.admin_id
             ORDER BY m.id 
             DESC LIMIT $limit"
             
        );

        return array_map(fn($r) => [

            'id' => (int)$r['id'], 
            'type' => (string)$r['type'], 
            'prev' => (int)$r['previous_stock'], 
            'new' => (int)$r['new_stock'],
            'by' => (string)($r['admin_username'] ?? ''), 
            'product' => (string)($r['product_name'] ?? ''),
        
        ], $rows);

    }

    /** Lahat ng kailangan ng live screen — ito rin ang ibinabalik ng ?ajax=1 */
    function invState(mysqli $conn): array {

        $prod = invQ($conn, 
        
            "SELECT id, name, branch, category, stock, reorder_level 
             FROM products 
             ORDER BY name ASC"
             
        );

        $price = [];   // optional: gagamitin lang kung may numeric `price` column ang products
        foreach (invQ($conn, "SELECT id, price FROM products") as $r) 
            
            if (isset($r['price']) && is_numeric($r['price'])) 
                
                $price[(int)$r['id']] = (float)$r['price'];

        $vel = [];     // average units sold per day, last 14 days (cancelled orders excluded)
        foreach (invQ($conn, 
        
            "SELECT oi.product_id 
             AS pid, SUM(oi.quantity) 
             AS q FROM order_items oi 
             JOIN orders o 
             ON o.id = oi.order_id
             WHERE o.status <> 'cancelled' 
             AND o.created_at >= (NOW() - INTERVAL 14 DAY) 
             GROUP BY oi.product_id") as $r)
            
            $vel[(int)$r['pid']] = (float)$r['q'] / 14;

        $last = [];
        foreach (invQ($conn, 
        
            "SELECT product_id, UNIX_TIMESTAMP(MAX(created_at)) 
             AS ts 
             FROM inventory_movements 
             GROUP BY product_id") as $r)

            $last[(int)$r['product_id']] = (int)$r['ts'];

        $products = []; 
        $units = 0; 
        $low = 0; 
        $out = 0; 
        $value = 0.0; 
        $hasValue = false; 
        $cats = [];

        foreach ($prod as $p) {

            $id = (int)$p['id']; $stock = (int)$p['stock']; $re = (int)$p['reorder_level']; $v = $vel[$id] ?? 0.0;
            $units += max(0, $stock);
            
            if ($stock <= 0) 
                
                $out++; 
                
            elseif ($stock <= $re) 
                
            $low++;
            
            if (isset($price[$id])) { 
                
                $hasValue = true; 
                
                $value += max(0, $stock) * $price[$id]; 
                
            }

            $cat = trim((string)($p['category'] ?? '')); 
            
            if ($cat !== '') 
                
                $cats[$cat] = 1;

            $products[] = [

                'id' => $id, 
                'name' => (string)$p['name'], 
                'branch' => strtolower((string)($p['branch'] ?: 'laguna')),
                'category' => $cat, 
                'stock' => $stock, 
                'reorder' => $re,
                'vel' => round($v, 2), 
                'days' => $stock <= 0 ? 0 : ($v > 0 ? round($stock / $v, 1) : null),
                'last_ts' => $last[$id] ?? 0,

            ];

        }

        $today   = (int)(invQ($conn, 
        
            " SELECT COUNT(*) c 
              FROM inventory_movements 
              WHERE DATE(created_at) = CURDATE()")[0]['c'] ?? 0);
              
        $damaged = (int)(invQ($conn, 
        
            " SELECT COALESCE(SUM(ABS(quantity)),0) c 
              FROM inventory_movements 
              WHERE type='damaged' 
              AND created_at >= (NOW() - INTERVAL 7 DAY)")[0]['c'] ?? 0);

        // 14-day stock in / out (gamit ang totoong pagbabago ng stock)
        $byDay = [];

        foreach (invQ($conn, 
        
            " SELECT DATE(created_at) 
              AS d, SUM(GREATEST(new_stock - previous_stock, 0)) 
              AS i, SUM(GREATEST(previous_stock - new_stock, 0)) 
              AS o
              FROM inventory_movements 
              WHERE created_at >= (CURDATE() - INTERVAL 13 DAY) 
              GROUP BY DATE(created_at)") as $r)

            $byDay[$r['d']] = [(int)$r['i'], (int)$r['o']];

        $days = [];

        for ($k = 13; $k >= 0; $k--) {

            $t = strtotime("-$k day"); 
            $key = date('Y-m-d', $t);
            
            $days[] = [
                
                'd' => date('j', $t), 
                'label' => date('M j', $t), 
                'in' => $byDay[$key][0] ?? 0, 
                'out' => $byDay[$key][1] ?? 0
                
            ];

        }

        $recent = invRecent($conn, 5);

        return [

            'now' => time(),
            'kpi' => [
                
                'products' => count($products), 
                'categories' => count($cats), 
                'units' => $units, 
                'low' => $low, 
                'out' => $out,
                'today' => $today, 
                'damaged' => $damaged, 
                'value' => $hasValue ? round($value, 2) : null
                
            ],

            'products' => $products, 
            'days' => $days, 
            'recent' => $recent, 
            'maxId' => $recent[0]['id'] ?? 0,
        
        ];

    }

    $jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE;

    /* ───────────────────────── requests ───────────────────────── */
    // Save a new reorder level (inline edit sa stock table)
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'set_reorder') {

        session_write_close();
        header('Content-Type: application/json; charset=utf-8');
        
        $pid = (int)($_POST['product_id'] ?? 0);
        $lvl = max(0, min(100000, (int)($_POST['reorder_level'] ?? 0)));
        
        try {

            $st = $conn->prepare("UPDATE products SET reorder_level = ? WHERE id = ?");
            $st->bind_param('ii', $lvl, $pid); 
            $st->execute();

            echo json_encode( [
                
                'success' => true, 
                'message' => 'Reorder level updated.', 
                'reorder_level' => $lvl
                
            ]
            
            );

        } catch (Throwable $e) { 
            
            echo json_encode( [
                
                'success' => false, 
                'message' => 'Could not update the reorder level.'
                
            ]
            
            ); 
            
        }

        exit();
    
    }

    // Live polling
    if (isset($_GET['ajax'])) {

        session_write_close();                       // huwag harangan ang ibang page habang nagpo-poll
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(invState($conn), $jsonFlags);

        exit();

    }

    /* ───────────────────────── full page ───────────────────────── */
    $conn->query("ALTER TABLE products ADD COLUMN IF NOT EXISTS stock INT NOT NULL DEFAULT 100");
    $conn->query("ALTER TABLE products ADD COLUMN IF NOT EXISTS reorder_level INT NOT NULL DEFAULT 10");
    $conn->query("ALTER TABLE products ADD COLUMN IF NOT EXISTS branch VARCHAR(20) DEFAULT 'laguna'");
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

    $state = invState($conn);

    $topRight = '<div class="topbar-period"><span class="live-dot" id="liveDot"></span><span id="liveTxt">Live</span><span id="liveTime" class="hide-sm"></span></div>';
    $css = <<<'CSS'

<style>

    /* ══════════════════════════════════════════════════════════════════════════
    PREMIUM GLASS — Inventory (malinis, walang gradient sa loob ng card)
    ══════════════════════════════════════════════════════════════════════════ */
    :root {
        
        --glass:rgba(255,255,255,.045);
        --glass-hi:rgba(255,255,255,.07);
        --glass-line:rgba(255,255,255,.10);
        --glass-shadow:0 14px 34px rgba(0,0,0,.26),inset 0 1px 0 rgba(255,255,255,.08);
        --ease:cubic-bezier(.22,1,.36,1)
    
    }

    /* tahimik na ilaw sa likod para lumitaw ang glass */
    body {
        
        background-image:
            radial-gradient(560px 440px at 10% 8%,rgba(201,168,76,.08),transparent 70%),
            radial-gradient(600px 480px at 95% 60%,rgba(106,170,82,.05),transparent 70%);
        background-attachment:fixed
    
    }

    body::before {
        
        display:none
    
    }

    body .topbar {
        
        background:rgba(11,11,9,.55);
        -webkit-backdrop-filter:blur(20px);
        backdrop-filter:blur(20px);
        border-bottom-color:rgba(255,255,255,.07)
    
    }

    body .topbar-period {
        
        background:var(--glass);
        border-color:var(--glass-line);
        color:#a6a390
    
    }

    /* Glass surfaces: iisang istilo sa lahat ng card */
    body .kpi,
    body .panel,
    body .table-card,
    body .toolbar {
        
        background:var(--glass);
        border:1px solid var(--glass-line);
        border-radius:18px;
        box-shadow:var(--glass-shadow);
        -webkit-backdrop-filter:blur(18px) saturate(140%);
        backdrop-filter:blur(18px) saturate(140%)
    
    }

    body .kpi::before,
    body .kpi::after,
    body .panel::before,
    body .table-card::before {
        
        display:none
    
    }

    body .toolbar {
        
        border-radius:16px
    
    }

    body .section-hd-line {
        
        background:rgba(255,255,255,.08)
    
    }

    body .panel {
        
        padding:20px 22px
    
    }

    body .panel-hd h4 {
        
        color:#a6a390;
        letter-spacing:.14em
    
    }

    /* ── KPI cards: pare-parehong laki ── */
    body .kpi {
        
        position:relative;
        height:124px;
        padding:16px 18px;
        display:flex;
        flex-direction:column;
        justify-content:space-between;
        overflow:hidden;
        text-decoration:none;
        color:inherit;
        transition:transform .3s var(--ease),background .3s,border-color .3s
    
    }

    body .kpi.link {
        
        cursor:pointer
    
    }

    body .kpi.link:hover {
        
        transform:translateY(-3px);
        background:var(--glass-hi);
        border-color:rgba(201,168,76,.4)
    
    }

    body .kpi-l {
        
        display:flex;
        align-items:center;
        gap:8px;
        font-size:10px;
        letter-spacing:.14em;
        text-transform:uppercase;
        color:#a6a390;
        white-space:nowrap
    
    }

    body .kpi-l::before {
        
        content:'';
        flex:none;
        width:6px;
        height:6px;
        border-radius:50%;
        background:var(--muted)
    
    }

    body .kpi.gold .kpi-l::before {
        
        background:var(--gold)
    
    }

    body .kpi.amber .kpi-l::before {
        
        background:var(--amber)
    
    }

    body .kpi.red .kpi-l::before {
        
        background:#e05a5a
    
    }

    body .kpi-v {
        
        font-family:'Cormorant Garamond',serif;
        font-size:32px;
        font-weight:700;
        line-height:1;
        color:var(--cream);
        white-space:nowrap;
        overflow:hidden;
        text-overflow:ellipsis;
        font-variant-numeric:lining-nums tabular-nums
    
    }

    body .kpi.gold .kpi-v {
        
        color:var(--gold)
    
    }

    body .kpi.amber .kpi-v {
        
        color:var(--amber)
    
    }

    body .kpi.red .kpi-v {
        
        color:#e05a5a
    
    }

    body .kpi-s {
        
        font-size:11px;
        color:#7f7f6b;
        white-space:nowrap;
        overflow:hidden;
        text-overflow:ellipsis
    
    }

    /* ── Toolbar, filters, chips ── */
    body .fi {
        
        background:rgba(255,255,255,.04);
        border:1px solid rgba(255,255,255,.10);
        border-radius:12px;
        color:var(--cream);
        color-scheme:dark;
        transition:border-color .2s,background .2s
    
    }

    body .fi:focus {
        
        outline:none;
        border-color:rgba(201,168,76,.55);
        background:rgba(201,168,76,.05)
    
    }

    body .fi option {
        
        background:#1a1a16;
        color:var(--cream)
    
    }

    body .chip {
        
        border-radius:20px;
        border:1px solid rgba(255,255,255,.10);
        background:rgba(255,255,255,.03);
        color:#a6a390;
        transition:all .2s
    
    }

    body .chip:hover {
        
        color:var(--text)
    
    }

    body .chip.on {
        
        background:rgba(201,168,76,.18);
        border-color:rgba(201,168,76,.5);
        color:#e0c377
    
    }

    body .chip em {
        
        font-style:normal;
        font-size:10.5px;
        padding:1px 7px;
        margin-left:7px;
        border-radius:10px;
        background:rgba(255,255,255,.07)
    
    }

    body .chip.on em {
        
        background:rgba(201,168,76,.25)
    
    }

    /* ── Table ── */
    body thead th {
        
        background:rgba(255,255,255,.02);
        color:#a6a390;
        border-bottom:1px solid rgba(255,255,255,.08)
    
    }

    body tbody td {
        
        border-bottom:1px solid rgba(255,255,255,.06)
    
    }

    body tbody tr {
        
        transition:background .15s
    
    }

    body tbody tr:hover {
        
        background:rgba(255,255,255,.04)
    
    }

    body .pname {
        
        color:var(--cream);
        font-weight:500
    
    }

    body .pcat {
        
        color:var(--muted);
        font-size:11px
    
    }

    body .branch-pill,
    body .pill {
        
        border-radius:20px
    
    }

    body .pager button {
        
        border-radius:10px
    
    }

    /* ── Buttons ── */
    body .btn,
    body .btn-ghost {
        
        border-radius:10px
    
    }

    body .btn-green {
        
        background:rgba(74,122,58,.25);
        border:1px solid rgba(106,170,82,.5);
        color:var(--green-lt)
    
    }

    body .btn-green:hover {
        
        background:var(--green);
        color:#fff
    
    }

    body .btn-muted {
        
        border-color:rgba(255,255,255,.12)
    
    }

    body .toast {
        
        background:rgba(26,26,22,.92);
        -webkit-backdrop-filter:blur(14px);
        backdrop-filter:blur(14px);
        border-radius:12px
    
    }

    /* ══════════════ MGA BAHAGI NG PAGE ══════════════ */
    .legend {
        
        display:flex;
        gap:14px;
        font-size:11.5px;
        color:var(--text)
    
    }

    .legend i {
        
        display:inline-block;
        width:8px;
        height:8px;
        border-radius:3px;
        margin-right:6px
    
    }

    .legend .in i {
        
        background:var(--green-lt)
    
    }

    .legend .out i {
        
        background:var(--amber)
    
    }

    .dchart {
        
        display:flex;
        gap:6px;
        height:150px;
        align-items:stretch
    
    }

    .dcol {
        
        flex:1;
        min-width:0;
        display:flex;
        flex-direction:column
    
    }

    .dcol .pair {
        
        flex:1;
        display:flex;
        align-items:flex-end;
        justify-content:center;
        gap:2px;
        border-bottom:1px solid rgba(255,255,255,.08)
    
    }

    .dcol .pair b {
        
        width:38%;
        max-width:14px;
        border-radius:4px 4px 0 0;
        transition:height .5s ease,opacity .2s
    
    }

    .dcol:hover .pair b {
        
        opacity:.8
    
    }

    .b-in {
        
        background:var(--green-lt)
    
    }

    .b-out {
        
        background:var(--amber)
    
    }

    .dcol .dl {
        
        font-size:10px;
        color:var(--muted);
        text-align:center;
        margin-top:6px
    
    }

    .dcol.today .dl {
        
        color:var(--gold);
        font-weight:600
    
    }

    .health {
        
        display:flex;
        align-items:center;
        gap:20px;
        flex-wrap:wrap;
        justify-content:center
    
    }

    .donut {
        
        position:relative;
        width:140px;
        height:140px;
        flex-shrink:0
    
    }

    .donut svg {
        
        width:100%;
        height:100%;
        display:block
    
    }

    .donut-c {
        
        position:absolute;
        inset:0;
        display:flex;
        flex-direction:column;
        align-items:center;
        justify-content:center
    
    }

    .donut-c b {
        
        font-family:'Cormorant Garamond',serif;
        font-size:30px;
        color:var(--cream);
        line-height:1
    
    }

    .donut-c span {
        
        font-size:10px;
        letter-spacing:.12em;
        text-transform:uppercase;
        color:var(--muted);
        margin-top:3px
    
    }

    .hl {
        
        display:flex;
        flex-direction:column;
        gap:6px;
        font-size:13px;
        min-width:150px
    
    }

    .hl div {
        
        display:flex;
        align-items:center;
        gap:9px;
        cursor:pointer;
        padding:7px 10px;
        border-radius:10px;
        transition:background .2s
    
    }

    .hl div:hover {
        
        background:rgba(255,255,255,.05)
    
    }

    .hl i {
        
        width:10px;
        height:10px;
        border-radius:3px;
        flex-shrink:0
    
    }

    .hl b {
        
        margin-left:auto;
        color:var(--cream);
        font-weight:500;
        padding-left:14px
    
    }

    .arow {
        
        display:flex;
        align-items:center;
        gap:12px;
        padding:11px 14px;
        margin-bottom:8px;
        border-radius:12px;
        border:1px solid rgba(255,255,255,.06);
        background:rgba(255,255,255,.025);
        transition:background .2s,border-color .2s
    
    }

    .arow:hover {
        
        background:rgba(255,255,255,.05);
        border-color:rgba(255,255,255,.12)
    
    }

    .arow:last-of-type {
        
        margin-bottom:0
    
    }

    .adot {
        
        width:9px;
        height:9px;
        border-radius:50%;
        flex-shrink:0
    
    }

    .adot.out {
        
        background:var(--red);
        box-shadow:0 0 0 4px rgba(192,57,43,.18)
    
    }

    .adot.low {
        
        background:var(--amber);
        box-shadow:0 0 0 4px rgba(212,130,10,.15)
    
    }

    .ainfo {
        
        flex:1;
        min-width:0
    
    }

    .aname {
        
        font-size:13.5px;
        color:var(--cream);
        white-space:nowrap;
        overflow:hidden;
        text-overflow:ellipsis
    
    }

    .asub {
        
        font-size:11.5px;
        color:var(--muted);
        margin-top:1px
    
    }

    .asub b {
        
        color:var(--text);
        font-weight:500
    
    }

    .more-link {
        
        display:block;
        text-align:center;
        font-size:12px;
        color:#e0c377;
        margin-top:10px;
        padding:10px;
        border-radius:12px;
        border:1px dashed rgba(201,168,76,.3);
        text-decoration:none;
        transition:background .2s
    
    }

    .more-link:hover {
        
        background:rgba(201,168,76,.08)
    
    }

    .mbar {
        
        height:5px;
        background:rgba(255,255,255,.08);
        border-radius:3px;
        overflow:hidden;
        margin-top:6px
    
    }

    .mbar i {
        
        display:block;
        height:100%;
        background:var(--gold);
        border-radius:3px
    
    }

    .dleft {
        
        font-size:12px;
        font-weight:600;
        white-space:nowrap;
        color:var(--green-lt)
    
    }

    .dleft.warn {
        
        color:var(--amber)
    
    }

    .dleft.crit {
        
        color:var(--red-lt)
    
    }

    .stock-cell {
        
        display:flex;
        align-items:center;
        gap:10px;
        min-width:170px
    
    }

    .sv {
        
        min-width:30px;
        font-size:15px;
        font-weight:600;
        font-variant-numeric:tabular-nums
    
    }

    .sv.ok {
        
        color:var(--green-lt)
    
    }

    .sv.low {
        
        color:var(--amber)
    
    }

    .sv.out {
        
        color:var(--red-lt)
    
    }

    .sbar {
        
        flex:1;
        height:6px;
        background:rgba(255,255,255,.08);
        border-radius:3px;
        min-width:50px;
        overflow:hidden
    
    }

    .sbar i {
        
        display:block;
        height:100%;
        border-radius:3px;
        transition:width .5s ease
    
    }

    .sbar i.ok {
        
        background:var(--green-lt)
    
    }

    .sbar i.low {
        
        background:var(--amber)
    
    }

    .sbar i.out {
        
        background:var(--red)
    
    }

    .spill {
        
        font-size:9.5px;
        font-weight:700;
        letter-spacing:.08em;
        text-transform:uppercase;
        padding:3px 9px;
        border-radius:20px;
        white-space:nowrap
    
    }

    .spill.low {
        
        color:var(--amber);
        background:var(--amber-pale)
    
    }

    .spill.out {
        
        color:var(--red-lt);
        background:var(--red-pale)
    
    }

    .re {
        
        display:inline-flex;
        align-items:center;
        gap:6px;
        color:var(--muted)
    
    }

    .re b {
        
        font-weight:500;
        color:var(--text)
    
    }

    .re-btn,.re-ok {
        
        width:26px;
        height:26px;
        border-radius:8px;
        border:1px solid transparent;
        background:transparent;
        color:var(--muted);
        cursor:pointer;
        display:inline-flex;
        align-items:center;
        justify-content:center;
        transition:all .18s
    
    }

    .re-btn:hover,.re-ok:hover {
        
        border-color:rgba(201,168,76,.5);
        color:var(--gold)
    
    }

    .re-input {
        
        width:74px;
        padding:6px 8px!important
    
    }

    .dl-cell {
        
        font-weight:600;
        white-space:nowrap
    
    }

    .dl-cell.ok {
        
        color:var(--green-lt)
    
    }

    .dl-cell.warn {
        
        color:var(--amber)
    
    }

    .dl-cell.crit {
        
        color:var(--red-lt)
    
    }

    .dl-cell.na {
        
        color:var(--muted);
        font-weight:400
    
    }

    .record-btn {
        
        display:inline-flex;
        align-items:center;
        gap:6px;
        padding:8px 14px;
        border-radius:10px;
        border:1px solid rgba(201,168,76,.4);
        background:rgba(201,168,76,.10);
        color:#e0c377;
        font-family:'Jost',sans-serif;
        font-size:11.5px;
        font-weight:600;
        letter-spacing:0.05em;
        cursor:pointer;
        transition:all 0.18s;
        white-space:nowrap
    
    }

    .record-btn:hover {
        
        background:rgba(201,168,76,.22)
    
    }

    tr.flash-up {
        
        animation:fup 1.8s ease
    
    }

    tr.flash-down {
        
        animation:fdown 1.8s ease
    
    }

    @keyframes fup {
        
        0%,20% {
            
            background:rgba(106,170,82,.28)
        
        }

        100% {
            
            background:transparent
        
        }
    
    }

    @keyframes fdown {
        
        0%,20% {
            
            background:rgba(212,130,10,.28)
        
        }

        100% {
            
            background:transparent
        
        }
    
    }

    @media(max-width:1500px) and (min-width:761px) {
        
        .record-btn .xt {
            
            display:none
        
        }

        .record-btn {
            
            padding:8px 12px
        
        }

        tbody td {
            
            padding:12px 12px
        
        }

        thead th {
            
            padding:11px 12px
        
        }

        .stock-cell {
            
            min-width:150px
        
        }
    
    }

    /* modal (bottom sheet sa phone) */
    .modal-overlay {
        
        position:fixed;
        inset:0;
        background:rgba(0,0,0,0.75);
        -webkit-backdrop-filter:blur(6px);
        backdrop-filter:blur(6px);
        z-index:400;
        display:flex;
        align-items:center;
        justify-content:center;
        padding:20px;
        opacity:0;
        pointer-events:none;
        transition:opacity 0.25s
    
    }

    .modal-overlay.show {
        
        opacity:1;
        pointer-events:all
    
    }

    .modal {
        
        background:rgba(22,22,18,.94);
        -webkit-backdrop-filter:blur(24px);
        backdrop-filter:blur(24px);
        border:1px solid rgba(255,255,255,.12);
        border-radius:20px;
        box-shadow:0 40px 90px rgba(0,0,0,.6),inset 0 1px 0 rgba(255,255,255,.07);
        width:100%;
        max-width:500px;
        max-height:calc(100dvh - 40px);
        overflow-y:auto;
        padding:28px;
        transform:translateY(16px);
        transition:transform 0.3s
    
    }

    .modal-overlay.show .modal {
        
        transform:translateY(0)
    
    }

    .modal h3 {
        
        font-family:'Cormorant Garamond',serif;
        font-size:22px;
        color:var(--cream);
        margin-bottom:4px
    
    }

    .modal-sub {
        
        font-size:12.5px;
        color:var(--muted);
        margin-bottom:18px
    
    }

    .modal-sub b {
        
        color:var(--cream);
        font-weight:500
    
    }

    .form-group {
        
        margin-bottom:14px;
        display:flex;
        flex-direction:column;
        gap:6px
    
    }

    .form-label {
        
        font-size:11px;
        letter-spacing:0.08em;
        text-transform:uppercase;
        color:var(--muted)
    
    }

    .form-input {
        
        background:rgba(255,255,255,.04);
        border:1px solid rgba(255,255,255,.10);
        border-radius:12px;
        padding:11px 13px;
        font-family:'Jost',sans-serif;
        font-size:14px;
        color:var(--text);
        outline:none;
        width:100%;
        transition:border-color .2s,background .2s
    
    }

    .form-input:focus {
        
        border-color:rgba(201,168,76,.55);
        background:rgba(201,168,76,.05)
    
    }

    .type-grid {
        
        display:grid;
        grid-template-columns:1fr 1fr;
        gap:8px
    
    }

    .type-opt {
        
        border:1px solid rgba(255,255,255,.10);
        background:rgba(255,255,255,.03);
        border-radius:12px;
        padding:12px;
        cursor:pointer;
        font-size:12.5px;
        text-align:center;
        transition:all 0.15s;
        color:#a6a390;
        user-select:none
    
    }

    .type-opt:hover {
        
        border-color:rgba(201,168,76,.4)
    
    }

    .type-opt.selected {
        
        border-color:rgba(201,168,76,.6);
        background:rgba(201,168,76,.12);
        color:#e0c377
    
    }

    .qchips {
        
        display:flex;
        gap:6px;
        flex-wrap:wrap
    
    }

    .qchips button {
        
        padding:6px 13px;
        border-radius:20px;
        border:1px solid rgba(255,255,255,.10);
        background:rgba(255,255,255,.03);
        color:#a6a390;
        font-family:'Jost',sans-serif;
        font-size:12px;
        cursor:pointer;
        transition:all .2s
    
    }

    .qchips button:hover {
        
        border-color:rgba(201,168,76,.5);
        color:#e0c377
    
    }

    .preview-line {
        
        font-size:13px;
        color:var(--muted);
        background:rgba(255,255,255,.03);
        border:1px solid rgba(255,255,255,.08);
        border-radius:12px;
        padding:12px 14px;
        margin-top:4px
    
    }

    .preview-line strong {
        
        color:var(--cream)
    
    }

    .preview-line .warnline {
        
        display:block;
        color:var(--amber);
        font-size:12px;
        margin-top:4px
    
    }

    .modal-footer {
        
        display:flex;
        justify-content:flex-end;
        gap:10px;
        margin-top:18px
    
    }

    @media(max-width:760px) {
        
        body .kpi {
            
            height:108px;
            padding:14px
        
        }

        body .kpi-v {
            
            font-size:28px
        
        }

        .dchart {
            
            gap:3px;
            height:120px
        
        }

        .dcol:nth-child(even) .dl {
            
            visibility:hidden
        
        }

        .health {
            
            justify-content:flex-start
        
        }

        .stock-cell {
            
            min-width:0;
            flex:1;
            justify-content:flex-end;
            max-width:240px
        
        }

        .table-card tbody td.act .record-btn {
            
            width:100%;
            justify-content:center;
            padding:12px
        
        }

        .modal-overlay {
            
            align-items:flex-end;
            padding:0
        
        }

        .modal {
            
            max-width:none;
            border-radius:20px 20px 0 0;
            padding:22px 18px calc(22px + env(safe-area-inset-bottom));
            max-height:92dvh;
            transform:translateY(40px)
        
        }

        .modal-footer .btn {
            
            flex:1
        
        }
    
    }

    @media(pointer:coarse) {
        
        .record-btn {
            
            min-height:40px
        
        }

        .form-input {
            
            font-size:16px;
            min-height:44px
        
        }

        .re-btn,.re-ok {
            
            width:36px;
            height:36px
        
        }

        .type-opt {
            
            padding:14px 12px
        
        }
    
    }

</style>
CSS;

adminPageStart('Inventory Management', 'Admin Panel · Stock Control', $css, $topRight);
?>
        <!-- KPIs -->
        <div class="kpi-row" id="kpis"></div>

        <!-- Chart + health -->
        <div class="grid-a">
            <div class="panel">
                <div class="panel-hd"><h4>Stock movement · last 14 days</h4><div class="legend" id="chartLegend"></div></div>
                <div class="dchart" id="dchart"></div>
            </div>
            <div class="panel">
                <div class="panel-hd"><h4>Stock health</h4></div>
                <div class="health" id="health"></div>
            </div>
        </div>

        <!-- Needs reorder + fastest moving (view lang) -->
        <div class="grid-b">
            <div class="panel">
                <div class="panel-hd"><h4>Needs reorder</h4><span class="section-meta" id="alertCount"></span></div>
                <div id="alerts"></div>
            </div>
            <div class="panel">
                <div class="panel-hd"><h4>Fastest moving · 14-day average</h4></div>
                <div id="movers"></div>
            </div>
        </div>

        <!-- STOCK TABLE -->
        <section id="stockSec">
            <div class="section-hd"><div class="section-title">Current Stock</div><div class="section-hd-line"></div><div class="section-meta" id="stockCount"></div></div>
            <div class="toolbar">
                <div class="search">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="7"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    <input type="search" class="fi" id="fSearch" placeholder="Search products…" autocomplete="off">
                </div>
                <select class="fi" id="fBranch" aria-label="Branch"></select>
                <select class="fi" id="fCat" aria-label="Category"></select>
                <select class="fi" id="fSort" aria-label="Sort">
                    <option value="status">Sort: Most urgent</option>
                    <option value="name">Sort: Name A–Z</option>
                    <option value="stock-asc">Sort: Stock low → high</option>
                    <option value="stock-desc">Sort: Stock high → low</option>
                    <option value="days">Sort: Days left</option>
                </select>
                <div class="chips" id="statusChips"></div>
            </div>
            <div class="table-card">
                <table>
                    <thead><tr><th>Product</th><th>Branch</th><th>Stock</th><th>Reorder at</th><th>Avg / day</th><th>Days left</th><th>Last moved</th><th>Action</th></tr></thead>
                    <tbody id="stockBody"></tbody>
                </table>
            </div>
            <div class="pager" id="stockPager"></div>
            <div class="table-foot"><span>Avg / day and Days left come from the last 14 days of orders (cancelled orders excluded).</span><a class="btn-ghost" href="admin-stock-movements.php">Stock Movements report →</a></div>
        </section>

<!-- RECORD MOVEMENT MODAL -->
<div class="modal-overlay" id="moveModal">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="moveTitle">
        <h3 id="moveTitle">Record Stock Movement</h3>
        <div class="modal-sub" id="moveSub">Current stock: —</div>

        <div class="form-group">
            <label class="form-label">Movement Type</label>
            <div class="type-grid" id="typeGrid">
                <div class="type-opt" data-type="stock_in">📥 Stock In</div>
                <div class="type-opt" data-type="restock">🔄 Restocked</div>
                <div class="type-opt" data-type="stock_out">📤 Stock Out</div>
                <div class="type-opt" data-type="damaged">⚠️ Damaged</div>
                <div class="type-opt" data-type="adjustment" style="grid-column:1/3">📝 Manual Adjustment (physical count correction)</div>
            </div>
        </div>

        <div class="form-group" id="qtyGroup" style="display:none">
            <label class="form-label" for="moveQty">Quantity</label>
            <input type="number" inputmode="numeric" class="form-input" id="moveQty" min="1" placeholder="e.g. 25">
            <div class="qchips" id="qChips"><button type="button" data-q="5">+5</button><button type="button" data-q="10">+10</button><button type="button" data-q="25">+25</button><button type="button" data-q="50">+50</button><button type="button" data-q="clear">Clear</button></div>
        </div>

        <div class="form-group" id="newStockGroup" style="display:none">
            <label class="form-label" for="moveNewStock">Actual Counted Stock</label>
            <input type="number" inputmode="numeric" class="form-input" id="moveNewStock" min="0" placeholder="e.g. 123">
        </div>

        <div class="form-group">
            <label class="form-label" for="moveReason">Reason / Note <span id="reasonReq" style="display:none;color:var(--red-lt)">*</span></label>
            <input type="text" class="form-input" id="moveReason" maxlength="255" placeholder="e.g. Delivered by supplier, spoiled milk, physical count...">
        </div>

        <div class="preview-line" id="movePreview" style="display:none"></div>

        <div class="modal-footer">
            <button type="button" class="btn btn-muted" id="moveCancel">Cancel</button>
            <button type="button" class="btn btn-green" id="saveMoveBtn" disabled>Save Movement</button>
        </div>
    </div>
</div>
<?php adminPageEnd(); ?>
<script>
// IIFE wrapper: keeps every variable private so nothing leaks into the global scope
(function() {

    // Shared helpers from the global AD object ($ = selector, esc = HTML escape, num/peso = formatters, cap = capitalize, toast = notifications, buildPager = pagination)
    const {

        $,
        esc,
        num,
        peso,
        cap,
        toast,
        buildPager

    } = AD;

    // Movement type labels (key -> display name) passed in from PHP
    const TYPES = <?= json_encode(INV_TYPES, $jsonFlags) ?>;

    // Classifies a product's stock level as 'out', 'low' or 'ok'
    const status = p => p.stock <= 0 ? 'out' : (p.stock <= p.reorder ? 'low' : 'ok');

    // Inventory state (products, KPIs, chart days, recent movements) injected by PHP on first load, then replaced on every poll
    let S = <?= json_encode($state, $jsonFlags) ?>;

    // Product-table filters, applied on the client side
    const PF = {

        q: '',
        branch: 'all',
        status: 'all',
        cat: 'all',
        sort: 'status'

    }; // product-table filters (client side)

    // Offset between the server clock and the browser clock so relative times stay accurate
    let skew = S.now * 1000 - Date.now();

    // Current server-synced time in seconds
    const nowS = () => (Date.now() + skew) / 1000;

    // Formats a timestamp as relative text (Just now, 5m ago, 2h ago, 3d ago)
    const rel = ts => {

        if (!ts) return 'Never';
        const d = Math.max(0, nowS() - ts);
        if (d < 60) return 'Just now';
        if (d < 3600) return Math.floor(d / 60) + 'm ago';
        if (d < 86400) return Math.floor(d / 3600) + 'h ago';
        const x = Math.floor(d / 86400);
        return x < 30 ? x + 'd ago' : '30d+ ago';

    };

    // lastSeen = newest movement id already shown, quiet = skip toasts for one update, changed = products whose stock just changed (used to flash rows)
    let lastSeen = S.maxId,
        quiet = false,
        changed = new Map();
    /* ───────── KPIs ───────── */
    // Builds the KPI cards at the top of the page
    function renderKpis() {

        // Shortcut to the KPI numbers
        const k = S.kpi;

        // Card definitions: f = filter applied on click, href = link target, l = label, v = value, s = sub text, c = color class
        const cards = [{

                f: 'all',
                l: 'Products',
                v: num(k.products),
                s: k.categories + ' categor' + (k.categories === 1 ? 'y' : 'ies'),
                c: ''

            }, {

                f: 'all',
                l: 'Units in stock',
                v: num(k.units),
                s: 'across all branches',
                c: 'gold'

            }, {

                f: 'low',
                l: 'Low stock',
                v: k.low,
                s: 'at or below reorder level',
                c: k.low ? 'amber' : ''

            }, {

                f: 'out',
                l: 'Out of stock',
                v: k.out,
                s: k.out ? 'restock as soon as possible' : 'nothing is out',
                c: k.out ? 'red' : ''

            }, {

                href: 'admin-stock-movements.php',
                l: 'Movements today',
                v: k.today,
                s: 'view stock movements →',
                c: ''

            },
            k.value !== null ? {

                l: 'Stock value',
                v: peso(k.value),
                s: 'at menu price',
                c: 'gold'

            } : {

                l: 'Damaged · 7 days',
                v: num(k.damaged),
                s: 'units written off',
                c: k.damaged ? 'amber' : ''

            }

        ];

        // Cards with an href render as links; the others render as clickable filter shortcuts
        $('#kpis').innerHTML = cards.map(c => c.href ? `<a class="kpi link ${c.c}" href="${c.href}"><div class="kpi-l">${c.l}</div><div class="kpi-v">${c.v}</div><div class="kpi-s">${c.s}</div></a>` : `<div class="kpi ${c.c} ${c.f ? 'link' : ''}" ${c.f ? `data-filter="${c.f}"` : ''}><div class="kpi-l">${c.l}</div><div class="kpi-v">${c.v}</div><div class="kpi-s">${c.s}</div></div>`).join('');

    }

    /* ───────── chart + health ───────── */
    // Draws the daily 'stock in vs stock out' bar chart
    function renderChart() {

        // d = daily totals, max = tallest value so bar heights scale to 100%
        const d = S.days,
            max = Math.max(1, ...d.flatMap(x => [x.in, x.out]));
        const sIn = d.reduce((a, x) => a + x.in, 0),
            sOut = d.reduce((a, x) => a + x.out, 0);

        // Legend showing the total units in and out
        $('#chartLegend').innerHTML = `<span class="in"><i></i>In ${num(sIn)}</span><span class="out"><i></i>Out ${num(sOut)}</span>`;

        // One column per day with an 'in' bar and an 'out' bar (minimum 4% height so small values stay visible)
        $('#dchart').innerHTML = d.map((x, i) => `<div class="dcol ${i === d.length - 1 ? 'today' : ''}" title="${esc(x.label)}: ${x.in} in · ${x.out} out">
        <div class="pair"><b class="b-in" style="height:${x.in ? Math.max(4, x.in / max * 100) : 0}%"></b><b class="b-out" style="height:${x.out ? Math.max(4, x.out / max * 100) : 0}%"></b></div>
        <span class="dl">${x.d}</span></div>`).join('');

    }

    // Draws the donut chart showing the healthy / low / out-of-stock split
    function renderHealth() {

        // ok = healthy count, tot = total (min 1 to avoid dividing by zero), R = radius, C = circumference
        const k = S.kpi,
            ok = Math.max(0, k.products - k.low - k.out),
            tot = Math.max(1, k.products),
            R = 52,
            C = 2 * Math.PI * R;

        // off = running offset so each arc starts where the previous one ended, arcs = SVG markup
        let off = 0,
            arcs = '';
        [

            // Each segment is [count, color]: green = healthy, amber = low, red = out
            [ok, 'var(--green-lt)'],
            [k.low, 'var(--amber)'],
            [k.out, 'var(--red)']

        ].forEach(([v, col]) => {

            // Arc length proportional to this segment's share of all products
            const len = v / tot * C;

            // Skip empty segments
            if (len > 0) arcs += `<circle cx="70" cy="70" r="${R}" fill="none" stroke="${col}" stroke-width="14" stroke-dasharray="${len} ${C - len}" stroke-dashoffset="${-off}" transform="rotate(-90 70 70)"/>`;
            off += len;

        });

        // Donut SVG + percentage in the center + a clickable legend that filters the table
        $('#health').innerHTML = `
        <div class="donut"><svg viewBox="0 0 140 140"><circle cx="70" cy="70" r="${R}" fill="none" stroke="var(--border)" stroke-width="14"/>${arcs}</svg>
        <div class="donut-c"><b>${k.products ? Math.round(ok / tot * 100) + '%' : '—'}</b><span>Healthy</span></div></div>
        <div class="hl"><div data-filter="ok"><i style="background:var(--green-lt)"></i>Healthy<b>${ok}</b></div>
        <div data-filter="low"><i style="background:var(--amber)"></i>Low stock<b>${k.low}</b></div>
        <div data-filter="out"><i style="background:var(--red)"></i>Out of stock<b>${k.out}</b></div></div>`;

    }

    /* ───────── needs reorder + fastest moving (view only) ───────── */
    // Target stock level when reordering (3x the reorder level, at least reorder + 1)
    const target = p => Math.max(p.reorder * 3, p.reorder + 1);

    // Suggested order quantity to reach the target level
    const suggest = p => Math.max(1, target(p) - Math.max(0, p.stock));

    // Lists products that are low or out of stock, most urgent first
    function renderAlerts() {

        // Keep low/out items; out-of-stock first, then by how far below the reorder level
        const list = S.products.filter(p => status(p) !== 'ok').sort((a, b) => (status(a) === 'out' ? 0 : 1) - (status(b) === 'out' ? 0 : 1) || (a.stock / Math.max(1, a.reorder)) - (b.stock / Math.max(1, b.reorder)));

        // Badge with the number of items that need attention
        $('#alertCount').textContent = list.length ? list.length + ' item' + (list.length > 1 ? 's' : '') : '';

        // Empty state when everything is above its reorder level
        if (!list.length) {

            $('#alerts').innerHTML = '<div class="empty-mini">✓ Everything is above its reorder level.</div>';
            return;

        }

        // Render the top 6 alerts plus a link to the full Low Stock Alerts page
        $('#alerts').innerHTML = list.slice(0, 6).map(p => {

            const s = status(p);
            return `<div class="arow"><span class="adot ${s}"></span><div class="ainfo"><div class="aname">${esc(p.name)}</div>
            <div class="asub"><b>${p.stock <= 0 ? 'Out of stock' : p.stock + ' left'}</b> · reorder at ${p.reorder} · suggest <b>+${suggest(p)}</b></div></div>
            <span class="pill ${s === 'out' ? 'bad' : 'warn'}">${s === 'out' ? 'Out' : 'Low'}</span></div>`;

        }).join('') + `<a class="more-link" href="admin-lowstock-alerts.php">${list.length > 6 ? 'View all ' + list.length + ' in Low Stock Alerts' : 'Open Low Stock Alerts'} →</a>`;

    }

    // Shows the 5 fastest-selling products and an estimate of how many days of stock are left
    function renderMovers() {

        // Top 5 by average daily sales (vel); max is used to scale the bars
        const list = S.products.filter(p => p.vel > 0).sort((a, b) => b.vel - a.vel).slice(0, 5),
            max = list.length ? list[0].vel : 1;

        // Render the movers, or a message when there were no recent sales
        $('#movers').innerHTML = list.length ? list.map(p => {

            // Urgency color: 3 days or less = critical, 7 days or less = warning
            const cls = p.days <= 3 ? 'crit' : p.days <= 7 ? 'warn' : '';
            return `<div class="arow"><div class="ainfo"><div class="aname">${esc(p.name)}</div><div class="mbar"><i style="width:${Math.max(6, p.vel / max * 100)}%"></i></div></div>
            <div style="text-align:right"><div class="aname" style="font-size:13px">${p.vel.toFixed(1)}<span class="sub"> /day</span></div><div class="dleft ${cls}">${p.days <= 0 ? 'sold out' : '~' + (p.days < 10 ? p.days.toFixed(1) : Math.round(p.days)) + ' d left'}</div></div></div>`;

        }).join('') : '<div class="empty-mini">No sales recorded in the last 14 days yet.</div>';

    }

    /* ───────── stock table ───────── */
    const PER_PAGE = 7; // products shown per page in "Current Stock"

    // Current page of the stock table
    let stockPage = 1;

    // Fills a <select> with options, touching the DOM only when the options changed and keeping the current choice when still valid
    function fillSelect(el, opts, cur) {

        // Build the <option> markup
        const html = opts.map(([v, l]) => `<option value="${esc(v)}">${esc(l)}</option>`).join('');

        // Rewrite only when the options changed (prevents dropdown flicker during live polling)
        if (el.dataset.sig !== html) {

            el.innerHTML = html;
            el.dataset.sig = html;

        }

        // Keep the previous selection, or fall back to the first option
        el.value = opts.some(o => o[0] === cur) ? cur : opts[0][0];

    }

    // Refreshes the filter dropdowns and status chips from the current data
    function renderControls() {

        // Unique, sorted branches and categories found in the products
        const branches = [...new Set(S.products.map(p => p.branch))].sort(),
            cats = [...new Set(S.products.map(p => p.category).filter(Boolean))].sort();

        // Branch dropdown; the filter resets to 'all' if the old choice disappeared
        fillSelect($('#fBranch'), [

            ['all', 'All branches'], ...branches.map(b => [b, cap(b)])

        ], PF.branch);
        PF.branch = $('#fBranch').value;

        // Category dropdown (same logic)
        fillSelect($('#fCat'), [

            ['all', 'All categories'], ...cats.map(c => [c, c])

        ], PF.cat);
        PF.cat = $('#fCat').value;

        // Counts per status for the chips
        const c = {

            all: S.products.length,
            ok: 0,
            low: 0,
            out: 0

        };

        // Tally each product into its status bucket
        S.products.forEach(p => c[status(p)]++);

        // Render the status chips with their counts; the active one is highlighted
        $('#statusChips').innerHTML = [

            ['all', 'All'],
            ['out', 'Out'],
            ['low', 'Low'],
            ['ok', 'Healthy']

        ].map(([k, l]) => `<button type="button" class="chip s-${k} ${PF.status === k ? 'on' : ''}" data-status="${k}">${l}<em>${c[k]}</em></button>`).join('');

    }

    // Applies the search, branch, category and status filters, then sorts the result
    function filteredProducts() {

        // q = lowercase search text, rank = sort priority of statuses (out first)
        const q = PF.q.trim().toLowerCase(),
            rank = {

                out: 0,
                low: 1,
                ok: 2

            };

        // Apply every active filter (search matches name + category)
        const a = S.products.filter(p => (PF.branch === 'all' || p.branch === PF.branch) && (PF.cat === 'all' || p.category === PF.cat) && (PF.status === 'all' || status(p) === PF.status) && (!q || (p.name + ' ' + p.category).toLowerCase().includes(q)));

        // Sort comparators keyed by the value of the sort dropdown
        const by = {

            status: (x, y) => rank[status(x)] - rank[status(y)] || (x.stock / Math.max(1, x.reorder)) - (y.stock / Math.max(1, y.reorder)) || x.name.localeCompare(y.name),
            name: (x, y) => x.name.localeCompare(y.name),
            'stock-asc': (x, y) => x.stock - y.stock,
            'stock-desc': (x, y) => y.stock - x.stock,
            days: (x, y) => (x.days ?? 1e9) - (y.days ?? 1e9)

        };

        // Sort using the selected comparator
        return a.sort(by[PF.sort]);

    }

    // Pencil icon (SVG) used by the edit-reorder-level button
    const PENCIL = '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1z"/></svg>';

    // Renders the current page of the stock table
    function renderStock() {

        if ($('.re-input')) return; // do not wipe the reorder level that is being edited

        // Filter + sort, then cut out the rows for the current page
        const rows = filteredProducts();
        const pages = Math.max(1, Math.ceil(rows.length / PER_PAGE));
        if (stockPage > pages) stockPage = pages;
        if (stockPage < 1) stockPage = 1;
        const pageRows = rows.slice((stockPage - 1) * PER_PAGE, stockPage * PER_PAGE);

        // Product counter above the table
        $('#stockCount').textContent = rows.length === S.products.length ? S.products.length + ' products' : rows.length + ' of ' + S.products.length + ' products';

        // Build one table row per product, or an empty-state row
        $('#stockBody').innerHTML = pageRows.length ? pageRows.map(p => {

            const s = status(p),
                pct = Math.min(100, Math.max(0, p.stock / Math.max(1, p.reorder * 3) * 100));

            // Color class and text for the 'days left' estimate
            const dcls = p.days == null ? 'na' : p.days <= 3 ? 'crit' : p.days <= 7 ? 'warn' : 'ok';
            const dtxt = p.days == null ? '—' : p.days <= 0 ? 'Sold out' : '~' + (p.days < 10 ? p.days.toFixed(1) : Math.round(p.days)) + ' d';

            // Flash class if this product's stock just went up or down
            const fl = changed.get(p.id);
            return `<tr data-id="${p.id}" ${fl ? `class="flash-${fl}"` : ''}>
            <td class="pcell"><div class="pname">${esc(p.name)}</div><div class="pcat">${esc(p.category || '—')}</div></td>
            <td data-l="Branch"><span class="branch-pill ${esc(p.branch)}">${esc(cap(p.branch))}</span></td>
            <td data-l="Stock"><div class="stock-cell"><b class="sv ${s}">${num(p.stock)}</b><div class="sbar"><i class="${s}" style="width:${pct}%"></i></div>${s !== 'ok' ? `<span class="spill ${s}">${s === 'out' ? 'Out' : 'Low'}</span>` : ''}</div></td>
            <td data-l="Reorder at"><span class="re" data-id="${p.id}"><b>${num(p.reorder)}</b><button type="button" class="re-btn" aria-label="Edit reorder level" title="Edit reorder level">${PENCIL}</button></span></td>
            <td data-l="Avg / day">${p.vel > 0 ? p.vel.toFixed(1) : '—'}</td>
            <td data-l="Days left"><span class="dl-cell ${dcls}">${dtxt}</span></td>
            <td data-l="Last moved"><span style="color:var(--muted)">${rel(p.last_ts)}</span></td>
            <td class="act"><button type="button" class="record-btn" data-rec="${p.id}"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>Record<span class="xt">&nbsp;Movement</span></button></td></tr>`;

        }).join('') : `<tr class="empty-row"><td colspan="8">${S.products.length ? 'No products match your filters.' : 'No products yet.'}</td></tr>`;

        // Clear the flash markers after rendering
        changed = new Map();

        // Draw the pagination controls
        buildPager($('#stockPager'), rows.length, stockPage, PER_PAGE, 'data-pg');

    }

    // Pagination click: go to the chosen page and scroll back to the table
    document.addEventListener('click', e => {

        const g = e.target.closest('[data-pg]');
        if (!g || g.disabled) return;
        stockPage = +g.dataset.pg;
        renderStock();
        $('#stockSec').scrollIntoView({

            behavior: 'smooth',
            block: 'start'

        });

    });

    /* inline reorder-level edit */
    // Pencil clicked: swap the reorder value for a number input + save button
    document.addEventListener('click', e => {

        const b = e.target.closest('.re-btn');
        if (!b) return;
        const wrap = b.closest('.re'),
            p = S.products.find(x => x.id === +wrap.dataset.id);
        wrap.innerHTML = `<input type="number" class="fi re-input" min="0" value="${p.reorder}" inputmode="numeric"><button type="button" class="re-ok" aria-label="Save">✓</button>`;

        // Focus the input and select its value so the user can type right away
        const inp = wrap.querySelector('input');
        inp.focus();
        inp.select();

    });

    // Enter saves the inline edit, Escape cancels it
    document.addEventListener('keydown', e => {

        if (!e.target.classList.contains('re-input')) return;
        if (e.key === 'Enter') saveReorder(e.target.closest('.re'));
        if (e.key === 'Escape') {

            e.target.remove();
            renderStock();

        }

    });

    // Check button clicked: save the new reorder level
    document.addEventListener('click', e => {

        const ok = e.target.closest('.re-ok');
        if (ok) saveReorder(ok.closest('.re'));

    });

    // Sends the new reorder level to the server and updates the local state
    async function saveReorder(wrap) {

        // id = product id, v = the value typed in
        const id = +wrap.dataset.id,
            v = wrap.querySelector('input').value;

        // Ignore empty or negative values
        if (v === '' || +v < 0) return;

        // Form payload for the server
        const fd = new FormData();
        fd.append('action', 'set_reorder');
        fd.append('product_id', id);
        fd.append('reorder_level', v);
        try {

            // POST to the server and parse the JSON reply
            const j = await (await fetch('admin-inventory.php', {

                method: 'POST',
                body: fd,
                credentials: 'same-origin'

            })).json();

            // On success update the local product and notify; otherwise show the server message
            if (j.success) {

                S.products.find(x => x.id === id).reorder = j.reorder_level;
                toast('<b>Reorder level</b> updated to ' + j.reorder_level + '.', 'ok');

            } else toast(esc(j.message || 'Could not save.'), 'err');

        } catch (e) {

            toast('Network error.', 'err');

        }

        // Remove the input and redraw everything
        wrap.querySelector('input')?.remove();
        renderAll();

    }

    /* ───────── render all ───────── */
    // Re-renders every section of the page from the current state S
    function renderAll() {

        renderKpis();
        renderChart();
        renderHealth();
        renderAlerts();
        renderMovers();
        renderControls();
        renderStock();

        // Hide the pending badges in the sidebar when their count is 0
        document.querySelectorAll('.js-pend').forEach(b => b.style.display = b.textContent.trim() === '0' ? 'none' : '');

        // Show the out-of-stock count in the browser tab title
        document.title = (S.kpi.out ? '(' + S.kpi.out + ' out) ' : '') + 'Inventory Management — SIPPERÉ Café';

        // Keep the movement modal in sync if it is open
        refreshModal();

    }

    /* ───────── live polling ───────── */
    // busy = a poll is running, again = another poll was requested meanwhile, fails = consecutive failed polls
    let busy = false,
        again = false,
        fails = 0;

    // Applies fresh data from the server: detects stock changes, raises toasts and re-renders
    function applyState(ns) {

        // Swap in the new state and re-sync the clock offset
        const old = S;
        S = ns;
        skew = S.now * 1000 - Date.now();

        // Lookup of the previous products by id for comparison
        const prev = new Map(old.products.map(p => [p.id, p]));

        // Compare each product with its previous version
        S.products.forEach(p => {

            const o = prev.get(p.id);
            if (!o) return;

            // Mark the row to flash green (stock up) or red (stock down)
            if (o.stock !== p.stock) changed.set(p.id, p.stock > o.stock ? 'up' : 'down');

            // Warn when a product has just become low or out of stock
            if (!quiet && status(o) === 'ok' && status(p) !== 'ok') toast(`<b>${esc(p.name)}</b> is now ${p.stock <= 0 ? 'out of stock' : 'low (' + p.stock + ' left)'}.`, 'warn');

        });

        // Toast the newest stock movements (max 3) that have not been shown yet
        if (!quiet) S.recent.filter(m => m.id > lastSeen).reverse().slice(-3).forEach(m => {

            const d = m.new - m.prev;
            toast(`<b>${esc(m.product)}</b> · ${esc(TYPES[m.type] || m.type)} ${d > 0 ? '+' : ''}${d}<br><span style="color:var(--muted)">${m.prev} → ${m.new}${m.by ? ' · by ' + esc(m.by) : ''}</span>`);

        });

        // Remember the latest movement and re-enable toasts
        lastSeen = S.maxId;
        quiet = false;
        renderAll();

    }

    // Fetches the latest inventory state from the server; skips if a request is already running
    async function poll() {

        if (busy) {

            again = true;
            return;

        }

        busy = true;
        try {

            // Request fresh state (never cached)
            const r = await fetch('admin-inventory.php?ajax=1', {

                cache: 'no-store',
                credentials: 'same-origin'

            });

            // Session expired: reload so the login page shows
            if (r.redirected) {

                location.reload();
                return;

            }

            const ns = await r.json();
            fails = 0;
            applyState(ns);

            // Mark the live indicator as connected and show the time of the last update
            $('#liveDot').classList.remove('off');
            $('#liveTxt').textContent = 'Live';
            $('#liveTime').textContent = ' · ' + new Date().toLocaleTimeString([], {

                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit'

            });

        } catch (e) {

            // After 2 failed polls show 'Reconnecting…'
            if (++fails >= 2) {

                $('#liveDot').classList.add('off');
                $('#liveTxt').textContent = 'Reconnecting…';
                $('#liveTime').textContent = '';

            }

        } finally {

            // Release the lock and run one queued poll if another was requested
            busy = false;
            if (again) {

                again = false;
                poll();

            }

        }

    }

    // Poll the server every 5 seconds
    setInterval(poll, 5000);
    setInterval(renderStock, 30000); // keep "5m ago" fresh

    // Refresh right away when the tab becomes visible again
    document.addEventListener('visibilitychange', () => {

        if (!document.hidden) poll();

    });

    /* ───────── filters ───────── */
    // Applies a status filter, goes back to page 1 and scrolls to the table
    function setStatus(s) {

        PF.status = s;
        stockPage = 1;
        renderControls();
        renderStock();
        $('#stockSec').scrollIntoView({

            behavior: 'smooth',
            block: 'start'

        });

    }

    // Click on any [data-filter] (KPI card / donut legend) or [data-status] (chip) applies the status filter
    document.addEventListener('click', e => {

        const f = e.target.closest('[data-filter]');
        if (f && f.dataset.filter) {

            setStatus(f.dataset.filter);
            return;

        }

        const c = e.target.closest('[data-status]');
        if (c) {

            PF.status = c.dataset.status;
            stockPage = 1;
            renderControls();
            renderStock();

        }

    });

    // Filter controls: every change goes back to page 1 and re-renders the table
    $('#fSearch').addEventListener('input', e => {

        PF.q = e.target.value;
        stockPage = 1;
        renderStock();

    });

    $('#fBranch').addEventListener('change', e => {

        PF.branch = e.target.value;
        stockPage = 1;
        renderStock();

    });

    $('#fCat').addEventListener('change', e => {

        PF.cat = e.target.value;
        stockPage = 1;
        renderStock();

    });

    $('#fSort').addEventListener('change', e => {

        PF.sort = e.target.value;
        stockPage = 1;
        renderStock();

    });

    /* ───────── record-movement modal ───────── */
    // State of the record-movement modal: selected product, its current stock and the chosen movement type
    let moveState = {

        productId: null,
        currentStock: 0,
        type: null

    };

    // The modal overlay element
    const modal = $('#moveModal');

    // Opens the modal for a product and resets the form
    function openMovement(id) {

        // Find the product; stop if it no longer exists
        const p = S.products.find(x => x.id === id);
        if (!p) return;
        moveState = {

            productId: id,
            currentStock: p.stock,
            type: null

        };

        $('#moveTitle').textContent = 'Record Movement — ' + p.name;

        // Clear all the form inputs
        ['#moveQty', '#moveNewStock', '#moveReason'].forEach(s => $(s).value = '');
        $('#saveMoveBtn').textContent = 'Save Movement';

        // Start with no movement type selected
        selectType(null);
        modal.classList.add('show');
        refreshModal();

    }

    // Hides the modal
    function closeMovement() {

        modal.classList.remove('show');

    }

    function refreshModal() { // keep the modal in sync with live stock changes while it is open
        if (!modal.classList.contains('show') || moveState.productId == null) return;
        const p = S.products.find(x => x.id === moveState.productId);
        if (!p) return;
        moveState.currentStock = p.stock;
        $('#moveSub').innerHTML = 'Current stock: <b>' + num(p.stock) + '</b> unit(s) · reorder at ' + p.reorder;
        updatePreview();

    }

    // Highlights the chosen movement type and shows only the relevant inputs (quantity, or new stock + reason for manual adjustments)
    function selectType(type) {

        moveState.type = type;
        document.querySelectorAll('.type-opt').forEach(el => el.classList.toggle('selected', el.dataset.type === type));

        // A manual adjustment sets an exact stock value instead of a quantity
        const adj = type === 'adjustment';
        $('#qtyGroup').style.display = type && !adj ? '' : 'none';
        $('#newStockGroup').style.display = adj ? '' : 'none';
        $('#reasonReq').style.display = adj ? '' : 'none';
        updatePreview();

    }

    // Calculates the 'stock will change' preview and enables or disables the Save button
    function updatePreview() {

        const prev = moveState.currentStock,
            pv = $('#movePreview'),
            save = $('#saveMoveBtn');

        // Nothing to preview until a type is chosen
        if (!moveState.type) {

            pv.style.display = 'none';
            save.disabled = true;
            return;

        }

        // ns = projected new stock, warn = optional warning text
        let ns = null,
            warn = '';

        // Adjustment: use the exact stock typed in
        if (moveState.type === 'adjustment') {

            const v = $('#moveNewStock').value;
            if (v !== '' && !isNaN(v)) ns = Math.max(0, parseInt(v));

        } else {

            // Other types: add (stock in / restock) or subtract the quantity, never going below 0
            const q = $('#moveQty').value;
            if (q !== '' && !isNaN(q) && parseInt(q) > 0) {

                const qty = parseInt(q),
                    add = moveState.type === 'stock_in' || moveState.type === 'restock';
                ns = add ? prev + qty : Math.max(0, prev - qty);
                if (!add && qty > prev) warn = 'Quantity is more than the current stock — stock will be set to 0.';

            }

        }

        // Incomplete input: hide the preview and block saving
        if (ns === null) {

            pv.style.display = 'none';
            save.disabled = true;
            return;

        }

        // Show old -> new stock with the difference colored green (up) or red (down)
        const d = ns - prev;
        pv.style.display = '';
        save.disabled = false;
        pv.innerHTML = 'Stock will change: <strong>' + num(prev) + '</strong> → <strong>' + num(ns) + '</strong> <span style="color:' + (d >= 0 ? 'var(--green-lt)' : 'var(--red-lt)') + '">(' + (d > 0 ? '+' : '') + d + ')</span>' + (warn ? '<span class="warnline">' + warn + '</span>' : '');

    }

    // Validates the form and sends the stock movement to the server
    async function saveMovement() {

        if (!moveState.type) return;

        // A reason is mandatory only for manual adjustments
        const reason = $('#moveReason').value.trim();
        if (moveState.type === 'adjustment' && !reason) {

            toast('Reason is required for manual adjustments.', 'err');
            $('#moveReason').focus();
            return;

        }

        // Disable the button to prevent double submits
        const btn = $('#saveMoveBtn');
        btn.disabled = true;
        btn.textContent = 'Saving...';
        const fd = new FormData();

        // Build the form data: product, movement type and reason
        fd.append('action', 'record_movement');
        fd.append('product_id', moveState.productId);
        fd.append('type', moveState.type);
        fd.append('reason', reason);

        // Adjustments send the new stock; other types send a quantity
        if (moveState.type === 'adjustment') fd.append('new_stock', $('#moveNewStock').value);
        else fd.append('quantity', $('#moveQty').value);
        try {

            // Send to the server; on success close the modal and refresh quietly (no duplicate toast)
            const data = await (await fetch('inventory_handler.php', {

                method: 'POST',
                body: fd,
                credentials: 'same-origin'

            })).json();

            if (data.success) {

                toast(esc(data.message || 'Movement recorded.'), 'ok');
                closeMovement();
                quiet = true;
                poll();

            } else {

                toast(esc(data.message || 'Failed to record movement.'), 'err');
                btn.disabled = false;
                btn.textContent = 'Save Movement';

            }

        } catch (e) {

            toast('Network error.', 'err');
            btn.disabled = false;
            btn.textContent = 'Save Movement';

        }

    }

    // Record Movement button clicked: open the modal for that product
    document.addEventListener('click', e => {

        const r = e.target.closest('[data-rec]');
        if (r) openMovement(+r.dataset.rec);

    });

    // Click on a movement type card
    $('#typeGrid').addEventListener('click', e => {

        const o = e.target.closest('.type-opt');
        if (o) selectType(o.dataset.type);

    });

    // Quick quantity buttons (add a preset amount, or clear the field)
    $('#qChips').addEventListener('click', e => {

        const b = e.target.closest('button');
        if (!b) return;
        $('#moveQty').value = b.dataset.q === 'clear' ? '' : (parseInt($('#moveQty').value) || 0) + parseInt(b.dataset.q);
        updatePreview();

    });

    // Recalculate the preview while the user types
    ['#moveQty', '#moveNewStock'].forEach(s => $(s).addEventListener('input', updatePreview));

    // Cancel and Save buttons
    $('#moveCancel').addEventListener('click', closeMovement);
    $('#saveMoveBtn').addEventListener('click', saveMovement);

    // Clicking the dark backdrop closes the modal
    modal.addEventListener('click', e => {

        if (e.target === modal) closeMovement();

    });

    // Pressing Enter submits the form when it is valid
    modal.addEventListener('keydown', e => {

        if (e.key === 'Enter' && e.target.tagName === 'INPUT' && !$('#saveMoveBtn').disabled) saveMovement();

    });

    // Escape closes the modal; '/' jumps to the search box
    document.addEventListener('keydown', e => {

        if (e.key === 'Escape') closeMovement();
        if (e.key === '/' && !/INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName) && !modal.classList.contains('show')) {

            e.preventDefault();
            $('#fSearch').focus();

        }

    });

    // Initial render when the page loads
    renderAll();

})();
</script>
<?php include_once __DIR__ . '/currency-converter.php'; /* currency converter button */ ?>
</body>
</html>