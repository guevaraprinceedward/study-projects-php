<?php
/**
 * admin-cash-reports.php — Cash Reports (Daily cash report + Discrepancies).
 * Dating mga tab ito sa admin-cash.php. Ang pagbukas/pagsara ng drawer ay nasa admin-cash.php pa rin.
 */
    require_once __DIR__ . '/feat-core.php';

    /** Cash sales mula sa orders (completed + cash) habang bukas ang drawer */
    function cash_sales(array $s): float {

        if ($s['closed_at'])

            return (float)$s['cash_sales'];

        try {

            return (float)val(

                "SELECT COALESCE(SUM(oi.quantity * oi.price), 0) FROM orders o
                JOIN order_items oi
                ON oi.order_id = o.id
                WHERE o.branch = ?
                AND LOWER(o.payment_method) = 'cash'
                AND o.status = 'completed'
                AND o.created_at >= ?", [$s['branch'], $s['opened_at']]

            );

        } catch (Throwable $e) {

            error_log('[features] cash sales: ' . $e->getMessage());

            throw new UserError('Could not read cash sales from the orders table. Open Orders & Sales once, then try again.');

        }

    }

    function summary(array $s): array {

        $in = (float)val(

            "SELECT COALESCE(SUM(amount), 0) FROM ft_cash_moves
            WHERE session_id = ?
            AND kind = 'in'", [(int)$s['id']]

        );

        $out = (float)val(

            "SELECT COALESCE(SUM(amount), 0) FROM ft_cash_moves
            WHERE session_id = ?
            AND kind = 'out'", [(int)$s['id']]

        );

        $sales = cash_sales($s);

        return [

            'sales' => $sales,
            'in' => $in,
            'out' => $out,
            'expected' => round((float)$s['opening'] + $sales + $in - $out, 2)

        ];

    }

    gate('cash');

    $tab = get_choice('tab', [

        'reports' => 1,
        'discrepancy' => 1

    ], 'reports');

    [$w, $p] = ['1=1', []]; // lahat ay nakakakita

    $disc = $tab === 'discrepancy';
    $from = get_date('from', $disc ? date('Y-m-01') : date('Y-m-d'));
    $to = get_date('to', date('Y-m-d'));
    $extra = $disc ? ' AND ABS(difference) >= 0.01' : '';

    $list = all(

        "SELECT * FROM ft_cash_sessions
         WHERE closed_at IS NOT NULL
         AND DATE(closed_at) BETWEEN ? AND ? AND $w $extra
         ORDER BY closed_at DESC", array_merge([$from, $to], $p)

    );

    $sum = fn($k) => array_sum(array_map(fn($s) => (float)$s[$k], $list));
    $short = abs(array_sum(array_map(fn($s) => min(0, (float)$s['difference']), $list)));
    $over = array_sum(array_map(fn($s) => max(0, (float)$s['difference']), $list));
    $balanced = count(array_filter($list, fn($s) => abs((float)$s['difference']) < 0.01));

    /* cash in / out na may dahilan, isang query lang para sa lahat ng drawer */
    $moves = [];

    if ($list) {

        $ids = array_map(fn($s) => (int)$s['id'], $list);
        $marks = implode(',', array_fill(0, count($ids), '?'));

        foreach (all("SELECT * FROM ft_cash_moves WHERE session_id IN ($marks) ORDER BY id", $ids) as $m)

            $moves[(int)$m['session_id']][] = [

                'kind' => $m['kind'],
                'amount' => (float)$m['amount'],
                'reason' => (string)$m['reason'],
                'by' => (string)$m['recorded_by']

            ];

    }

    /* isang record bawat shift (para sa screen, CSV, at print) */
    $shifts = [];
    $by = [];

    foreach ($list as $s) {

        $m = summary($s);
        $day = date('Y-m-d', strtotime($s['closed_at']));
        $branch = BRANCHES[$s['branch']] ?? $s['branch'];
        $mins = max(0, (int)round((strtotime($s['closed_at']) - strtotime($s['opened_at'])) / 60));

        $shifts[] = [

            'id' => (int)$s['id'],
            'day' => $day,
            'dayLabel' => dt($day, 'D, M j, Y'),
            'cashier' => (string)$s['cashier_name'],
            'branch' => $branch,
            'opened' => dt($s['opened_at'], 'M j g:i A'),
            'closed' => dt($s['closed_at'], 'M j g:i A'),
            'time' => dt($s['closed_at'], 'g:i A'),
            'length' => intdiv($mins, 60) . 'h ' . ($mins % 60) . 'm',
            'opening' => (float)$s['opening'],
            'sales' => (float)$m['sales'],
            'in' => (float)$m['in'],
            'out' => (float)$m['out'],
            'expected' => (float)$s['expected'],
            'counted' => (float)$s['counted'],
            'diff' => (float)$s['difference'],
            'remarks' => (string)($s['remarks'] ?? ''),
            'closedBy' => (string)$s['closed_by'],
            'moves' => $moves[(int)$s['id']] ?? []

        ];

        $k = $day . '|' . $s['branch'];

        $by[$k] = $by[$k] ?? ['day' => $day, 'branch' => $branch, 'n' => 0, 'sales' => 0.0, 'counted' => 0.0, 'diff' => 0.0];

        $by[$k]['n']++;
        $by[$k]['sales'] += $s['cash_sales'];
        $by[$k]['counted'] += $s['counted'];
        $by[$k]['diff'] += $s['difference'];

    }

    $result = function (float $d): array {

        if (abs($d) < 0.01) return ['ok', 'Balanced'];

        return $d > 0 ? ['over', 'Over ' . peso($d)] : ['short', 'Short ' . peso(abs($d))];

    };

    /* mabilisang pagpili ng petsa */
    $presets = [

        'Today' => [date('Y-m-d'), date('Y-m-d')],
        'Yesterday' => [date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day'))],
        'Last 7 days' => [date('Y-m-d', strtotime('-6 days')), date('Y-m-d')],
        'This month' => [date('Y-m-01'), date('Y-m-d')],
        'Last month' => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('first day of last month'))]

    ];

    $period = $from === $to ? dt($from, 'F j, Y') : dt($from, 'M j') . ' – ' . dt($to, 'M j, Y');
    $gap = $short + $over;

    layout_start('Cash Reports');

?>
<style>

    /* ══════════════════════════════════════════════════════════════════════════
       CASH REPORTS — "ledger desk": listahan sa kaliwa, resibo sa kanan.
       Glass, solid na kulay lang, walang gradient.
       ══════════════════════════════════════════════════════════════════════════ */
    .rp {
        --cream:#f0ead8;
        --gold:#c9a84c;
        --gold2:#e0c377;
        --dim:#a6a390;
        --green:#7cbc64;
        --red:#e86a6a;
        --line:rgba(255,255,255,.13);
        --line2:rgba(255,255,255,.08);
        --ease:cubic-bezier(.22,1,.36,1);
        position:relative;
        isolation:isolate;
        display:flex;
        flex-direction:column;
        justify-content:center;
        gap:16px;
        width:100%;
        max-width:1160px;
        margin:0 auto;
        font-family:'Jost',sans-serif;
        color:var(--cream)
    }

    .rp *,.rp *::before,.rp *::after { box-sizing:border-box }
    .rp [hidden] { display:none !important }

    /* ilaw sa likod para lumitaw ang glass: solid na bilog na naka-blur */
    .rp::before,.rp::after {
        content:'';
        position:absolute;
        z-index:-1;
        width:340px;
        height:340px;
        border-radius:50%;
        filter:blur(100px);
        pointer-events:none
    }

    .rp::before { top:40px; left:-60px; background:rgba(201,168,76,.17) }
    .rp::after { bottom:40px; right:-40px; background:rgba(106,170,82,.11) }

    .rp-glass {
        background:rgba(255,255,255,.052);
        border:1px solid var(--line);
        border-radius:22px;
        box-shadow:0 24px 60px rgba(0,0,0,.34),inset 0 1px 0 rgba(255,255,255,.14);
        -webkit-backdrop-filter:blur(28px) saturate(170%);
        backdrop-filter:blur(28px) saturate(170%)
    }

    /* ── mga button at input ── */
    .rp .rp-b {
        display:inline-flex;
        align-items:center;
        justify-content:center;
        gap:8px;
        width:auto;
        min-height:38px;
        margin:0;
        padding:0 16px;
        border-radius:12px;
        border:1px solid var(--line);
        background:rgba(255,255,255,.05);
        color:var(--cream);
        font:500 12.5px 'Jost',sans-serif;
        letter-spacing:.02em;
        text-transform:none;
        text-decoration:none;
        white-space:nowrap;
        cursor:pointer;
        transition:background .2s,border-color .2s,transform .3s var(--ease)
    }

    .rp .rp-b:hover { background:rgba(201,168,76,.14); border-color:rgba(201,168,76,.55); transform:translateY(-1px) }
    .rp .rp-b.gold { background:var(--gold); border-color:var(--gold); color:#17130a; font-weight:600 }
    .rp .rp-b:disabled { opacity:.35; cursor:default; transform:none }

    .rp a:focus-visible,.rp button:focus-visible,.rp input:focus-visible,.rp select:focus-visible {
        outline:2px solid var(--gold) !important;
        outline-offset:2px
    }

    .rp input,.rp select {
        min-height:38px !important;
        height:38px;
        margin:0 !important;
        padding:0 12px !important;
        border-radius:12px !important;
        border:1px solid var(--line) !important;
        background:rgba(0,0,0,.24) !important;
        color:var(--cream) !important;
        font:400 12.5px 'Jost',sans-serif !important;
        color-scheme:dark
    }

    .rp select option { background:#1a1a16 }

    /* ── Header ── */
    .rp-top {
        display:flex;
        align-items:center;
        justify-content:space-between;
        flex-wrap:wrap;
        gap:14px
    }

    .rp-top h2 {
        margin:0;
        font:700 34px/1.05 'Cormorant Garamond',serif;
        color:var(--cream)
    }

    .rp-top h2::after { display:none }
    .rp-top p { margin:3px 0 0; font-size:12.5px; color:var(--dim) }
    .rp-actions { display:flex; flex-wrap:wrap; gap:8px }

    /* ── Filter dock ── */
    .rp-dock {
        display:flex;
        align-items:center;
        justify-content:space-between;
        flex-wrap:wrap;
        gap:12px;
        padding:10px
    }

    .rp-seg {
        display:inline-flex;
        gap:4px;
        padding:4px;
        border-radius:15px;
        border:1px solid var(--line2);
        background:rgba(0,0,0,.24)
    }

    .rp .rp-seg a,.rp .rp-seg button {
        display:inline-flex;
        align-items:center;
        min-height:32px;
        margin:0;
        padding:0 14px;
        border:1px solid transparent;
        border-radius:11px;
        background:none;
        color:var(--dim);
        font:500 12px 'Jost',sans-serif;
        text-transform:none;
        text-decoration:none;
        white-space:nowrap;
        cursor:pointer
    }

    .rp .rp-seg .on {
        background:rgba(201,168,76,.2);
        border-color:rgba(201,168,76,.5);
        color:var(--gold2)
    }

    .rp .rp-range {
        display:flex;
        flex-direction:row;
        align-items:center;
        flex-wrap:wrap;
        gap:8px;
        margin:0;
        padding:0;
        background:none;
        border:0
    }

    .rp .rp-range input { width:146px !important }
    .rp-range span { font-size:12px; color:var(--dim) }

    .rp-presets { display:flex; flex-wrap:wrap; gap:6px; margin-top:-6px }

    .rp .rp-presets a {
        padding:5px 14px;
        border-radius:30px;
        border:1px solid var(--line2);
        color:var(--dim);
        font-size:11.5px;
        text-decoration:none
    }

    .rp .rp-presets a:hover { color:var(--cream); border-color:var(--line) }
    .rp .rp-presets a.on { color:var(--gold2); border-color:rgba(201,168,76,.55); background:rgba(201,168,76,.12) }

    /* ── Scoreboard: isang slab na may apat na hati ── */
    .rp-score { overflow:hidden }

    .rp-cells { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)) }

    .rp-cell { min-width:0; padding:18px 22px 16px }
    .rp-cell + .rp-cell { border-left:1px solid var(--line2) }
    .rp-cell small { display:block; font-size:10px; letter-spacing:.16em; text-transform:uppercase; color:var(--dim) }

    .rp-cell b {
        display:block;
        margin:6px 0 2px;
        font:700 31px/1 'Cormorant Garamond',serif;
        font-variant-numeric:lining-nums tabular-nums;
        overflow-wrap:anywhere
    }

    .rp-cell em { font-style:normal; font-size:11px; color:var(--dim) }
    .rp-cell.short b { color:var(--red) }
    .rp-cell.over b { color:var(--green) }

    /* timbangan: kulang sa kaliwa, sobra sa kanan */
    .rp-beam {
        display:grid;
        grid-template-columns:1fr 1fr;
        height:6px;
        background:rgba(0,0,0,.3);
        position:relative
    }

    .rp-beam::after { content:''; position:absolute; left:50%; top:0; bottom:0; width:2px; background:var(--gold) }
    .rp-beam span { display:flex }
    .rp-beam span:first-child { justify-content:flex-end }
    .rp-beam i { display:block; height:100% }
    .rp-beam .s { background:var(--red) }
    .rp-beam .o { background:var(--green) }

    /* ── Desk: listahan + resibo (fixed ang taas) ── */
    .rp-desk {
        display:grid;
        grid-template-columns:360px minmax(0,1fr);
        gap:16px;
        height:620px
    }

    .rp-pane { display:flex; flex-direction:column; min-height:0; overflow:hidden }

    .rp-pane-hd {
        display:flex;
        flex-direction:column;
        gap:8px;
        padding:14px;
        border-bottom:1px solid var(--line2)
    }

    .rp-pane-hd .rp-seg { align-self:stretch }
    .rp .rp-pane-hd .rp-seg button { flex:1; justify-content:center }
    .rp-find { display:grid; grid-template-columns:minmax(0,1fr) 128px; gap:8px }
    .rp-find input,.rp-find select { width:100% !important }

    .rp-scroll { flex:1; min-height:0; overflow-y:auto; scrollbar-width:thin; scrollbar-color:rgba(201,168,76,.35) transparent }

    .rp-day {
        position:sticky;
        top:0;
        z-index:1;
        padding:8px 16px;
        font-size:10px;
        letter-spacing:.16em;
        text-transform:uppercase;
        color:var(--gold2);
        background:rgba(24,23,18,.94);
        border-bottom:1px solid var(--line2)
    }

    .rp .rp-item {
        display:grid;
        grid-template-columns:4px minmax(0,1fr) auto;
        align-items:center;
        gap:12px;
        width:100%;
        margin:0;
        padding:12px 16px 12px 10px;
        border:0;
        border-bottom:1px solid var(--line2);
        border-radius:0;
        background:none;
        color:var(--cream);
        font-family:'Jost',sans-serif;
        text-align:left;
        text-transform:none;
        cursor:pointer;
        transition:background .2s
    }

    .rp .rp-item:hover { background:rgba(255,255,255,.04) }
    .rp .rp-item[aria-selected=true] { background:rgba(201,168,76,.14) }
    .rp-item > i { align-self:stretch; border-radius:4px; background:var(--green); opacity:.55 }
    .rp-item.short > i { background:var(--red); opacity:1 }
    .rp-item.over > i { background:var(--gold); opacity:1 }
    .rp-item b { display:block; font-size:13.5px; font-weight:500; overflow:hidden; text-overflow:ellipsis; white-space:nowrap }
    .rp-item small { display:block; font-size:11px; color:var(--dim) }
    .rp-item .num { text-align:right; font:700 18px 'Cormorant Garamond',serif; font-variant-numeric:lining-nums tabular-nums }
    .rp-item .num small { font:400 10.5px 'Jost',sans-serif }
    .rp-item.short .num small { color:var(--red) }
    .rp-item.over .num small { color:var(--gold2) }

    /* ── Resibo ng shift ── */
    .rp-slip-hd {
        display:flex;
        align-items:center;
        gap:14px;
        padding:16px 22px;
        border-bottom:1px dashed rgba(201,168,76,.4)
    }

    .rp-av {
        flex:none;
        display:grid;
        place-items:center;
        width:46px;
        height:46px;
        border-radius:14px;
        border:1px solid rgba(201,168,76,.45);
        background:rgba(201,168,76,.12);
        font:700 22px 'Cormorant Garamond',serif;
        color:var(--gold2)
    }

    .rp-who { flex:1; min-width:0 }
    .rp-who b { display:block; font:700 23px/1.1 'Cormorant Garamond',serif; overflow-wrap:anywhere }
    .rp-who small { font-size:11.5px; color:var(--dim) }

    .rp-nav { display:flex; align-items:center; gap:6px }
    .rp .rp-nav .rp-b { min-height:34px; width:34px; padding:0 }
    .rp-nav span { min-width:54px; text-align:center; font-size:11.5px; color:var(--dim) }

    .rp-slip { padding:18px 22px 22px }
    .rp-slip.in { animation:rpIn .4s var(--ease) }
    @keyframes rpIn { from { opacity:0; transform:translateY(8px) } }

    .rp-verdict {
        display:grid;
        grid-template-columns:minmax(0,1fr) auto minmax(0,1fr);
        align-items:center;
        gap:12px;
        text-align:center
    }

    .rp-amt {
        padding:14px 10px;
        border-radius:16px;
        border:1px solid var(--line2);
        background:rgba(0,0,0,.2)
    }

    .rp-amt small { display:block; font-size:10px; letter-spacing:.16em; text-transform:uppercase; color:var(--dim) }
    .rp-amt b { display:block; margin-top:4px; font:700 34px/1 'Cormorant Garamond',serif; font-variant-numeric:lining-nums tabular-nums; overflow-wrap:anywhere }

    .rp-stamp {
        padding:9px 16px;
        border:2px solid currentColor;
        border-radius:10px;
        outline:1px solid currentColor;
        outline-offset:3px;
        font-size:11.5px;
        font-weight:600;
        letter-spacing:.14em;
        text-transform:uppercase;
        white-space:nowrap;
        transform:rotate(-4deg)
    }

    .rp-stamp.ok { color:var(--green) }
    .rp-stamp.short { color:var(--red) }
    .rp-stamp.over { color:var(--gold2) }

    .rp-cols { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:22px; margin-top:20px }

    .rp h4 {
        margin:0 0 6px;
        font:500 10px 'Jost',sans-serif;
        letter-spacing:.16em;
        text-transform:uppercase;
        color:var(--gold2)
    }

    .rp-line { display:flex; align-items:baseline; gap:8px; padding:8px 0; font-size:13px; color:var(--dim) }
    .rp-line i { flex:1; border-bottom:1px dotted rgba(255,255,255,.18) }
    .rp-line b { font-weight:500; color:var(--cream); font-variant-numeric:tabular-nums }
    .rp-line.total { margin-top:4px; border-top:1px solid var(--line); color:var(--cream) }
    .rp-line.total b { color:var(--gold2); font-size:15px }
    .rp-line.plus b { color:var(--green) }
    .rp-line.minus b { color:var(--red) }

    .rp-move { display:flex; justify-content:space-between; gap:12px; padding:8px 0; border-bottom:1px solid var(--line2); font-size:12.5px }
    .rp-move span { min-width:0; overflow-wrap:anywhere }
    .rp-move small { display:block; font-size:10.5px; color:var(--dim) }
    .rp-move b { white-space:nowrap; font-weight:500; color:var(--green) }
    .rp-move.out b { color:var(--red) }
    .rp-none { padding:8px 0; font-size:12px; color:var(--dim) }

    .rp-remarks {
        margin-top:18px;
        padding:13px 16px;
        border-radius:14px;
        border:1px solid var(--line2);
        border-left:3px solid var(--gold);
        background:rgba(255,255,255,.035);
        font-size:13px;
        line-height:1.6;
        overflow-wrap:anywhere;
        white-space:pre-wrap
    }

    .rp-closed { margin-top:10px; font-size:11.5px; color:var(--dim) }

    /* ── Per branch ── */
    .rp-branches {
        display:grid;
        grid-template-columns:repeat(auto-fill,minmax(250px,1fr));
        align-content:start;
        gap:14px;
        padding:18px
    }

    .rp-br { padding:18px; border-radius:18px; border:1px solid var(--line2); background:rgba(0,0,0,.2) }
    .rp-br header { display:flex; justify-content:space-between; gap:10px; margin-bottom:10px }
    .rp-br header b { display:block; font:700 21px 'Cormorant Garamond',serif }
    .rp-br header small { font-size:11px; color:var(--dim) }

    .rp-tag { align-self:flex-start; padding:3px 11px; border-radius:20px; border:1px solid currentColor; font-size:10.5px; font-weight:600; white-space:nowrap }
    .rp-tag.ok { color:var(--green) }
    .rp-tag.short { color:var(--red) }
    .rp-tag.over { color:var(--gold2) }

    /* ── Walang laman ── */
    .rp-empty { display:flex; flex-direction:column; align-items:center; justify-content:center; gap:10px; min-height:360px; padding:30px; text-align:center }
    .rp-empty b { font:700 27px 'Cormorant Garamond',serif }
    .rp-empty p { max-width:380px; margin:0 0 6px; font-size:13px; line-height:1.6; color:var(--dim) }
    .rp-nohit { padding:30px 16px; text-align:center; font-size:12.5px; color:var(--dim) }

    .rp-print { display:none }

    @media(max-width:980px) {
        .rp-desk { grid-template-columns:minmax(0,1fr); height:auto }
        .rp-desk .rp-list { height:420px }
        .rp-desk .rp-wide { grid-column:auto }
    }

    @media(max-width:760px) {
        .rp-cells { grid-template-columns:repeat(2,minmax(0,1fr)) }
        .rp-cell:nth-child(3) { border-left:0 }
        .rp-cell:nth-child(n+3) { border-top:1px solid var(--line2) }
        .rp-cols,.rp-verdict { grid-template-columns:minmax(0,1fr) }
        .rp-stamp { justify-self:center }
        .rp-slip-hd { flex-wrap:wrap }
        .rp .rp-range input { width:136px !important }
    }

    @media(prefers-reduced-motion:reduce) {
        .rp *,.rp *::before { animation:none !important; transition:none !important }
    }

    /* ── Print: buong talaan, puting papel ── */
    @media print {
        #sidebar,.topbar,.rp-screen { display:none !important }
        html,body,.main,.content { background:#fff !important; margin:0 !important; padding:0 !important }
        .rp { display:block; width:100% !important; max-width:none !important; margin:0 !important; min-height:0 !important; color:#000 }
        .rp::before,.rp::after { display:none }
        .rp-print { display:block; font-size:10px }
        .rp-print h1 { margin:0 0 2px; font:700 22px 'Cormorant Garamond',serif; color:#000 }
        .rp-print h3 { margin:14px 0 4px; font-size:12px; color:#000 }
        .rp-print table { width:100%; border-collapse:collapse }
        .rp-print th,.rp-print td { padding:4px 5px; border:1px solid #999; text-align:left; vertical-align:top; color:#000 }
        .rp-print tr { break-inside:avoid }
    }

</style>

<div class="rp">

    <div class="rp-screen rp-top">
        <div>
            <h2>Cash Reports</h2>
            <p><?= e($disc ? 'Discrepancies' : 'Daily cash report') ?> · <?= e($period) ?></p>
        </div>
        <div class="rp-actions">
            <a class="rp-b" href="admin-cash.php">← Cash Drawer</a>
            <button type="button" class="rp-b" id="rpCsv" <?= $shifts ? '' : 'disabled' ?>>Export CSV</button>
            <button type="button" class="rp-b gold" onclick="window.print()">Print report</button>
        </div>
    </div>

    <div class="rp-screen rp-glass rp-dock">
        <nav class="rp-seg" aria-label="Report type">
            <a href="?tab=reports" class="<?= $disc ? '' : 'on' ?>">Daily cash report</a>
            <a href="?tab=discrepancy" class="<?= $disc ? 'on' : '' ?>">Discrepancies</a>
        </nav>
        <form class="rp-range" method="get">
            <input type="hidden" name="tab" value="<?= e($tab) ?>">
            <input type="date" name="from" value="<?= e($from) ?>" aria-label="From date">
            <span>to</span>
            <input type="date" name="to" value="<?= e($to) ?>" aria-label="To date">
            <button class="rp-b gold">View</button>
        </form>
    </div>

    <div class="rp-screen rp-presets">
        <?php foreach ($presets as $label => [$a, $b]): ?>
            <a href="?<?= e(http_build_query(['tab' => $tab, 'from' => $a, 'to' => $b])) ?>" class="<?= $from === $a && $to === $b ? 'on' : '' ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </div>

    <div class="rp-screen rp-glass rp-score">
        <div class="rp-cells">
            <div class="rp-cell"><small>Closed drawers</small><b><?= count($list) ?></b><em><?= $balanced ?> balanced</em></div>
            <div class="rp-cell"><small>Cash sales</small><b><?= e(peso($sum('cash_sales'))) ?></b><em><?= e(peso($sum('counted'))) ?> counted</em></div>
            <div class="rp-cell short"><small>Total short</small><b><?= e(peso($short)) ?></b><em>kulang sa drawer</em></div>
            <div class="rp-cell over"><small>Total over</small><b><?= e(peso($over)) ?></b><em>sobra sa drawer</em></div>
        </div>
        <div class="rp-beam" aria-hidden="true">
            <span><i class="s" style="width:<?= $gap > 0 ? round($short / $gap * 100, 1) : 0 ?>%"></i></span>
            <span><i class="o" style="width:<?= $gap > 0 ? round($over / $gap * 100, 1) : 0 ?>%"></i></span>
        </div>
    </div>

    <?php if (!$shifts): ?>

        <div class="rp-screen rp-glass rp-empty">
            <b><?= $disc ? 'Everything balanced' : 'No closed drawers' ?></b>
            <p><?= $disc ? 'No discrepancies in this period.' : 'No drawer was closed in this period. Try a wider date range.' ?></p>
            <a class="rp-b gold" href="?<?= e(http_build_query(['tab' => $tab, 'from' => date('Y-m-01'), 'to' => date('Y-m-d')])) ?>">Show this month</a>
        </div>

    <?php else: ?>

        <div class="rp-screen rp-desk">

            <section class="rp-glass rp-pane rp-list" id="rpList">
                <div class="rp-pane-hd">
                    <?php if (!$disc): ?>
                        <div class="rp-seg" role="group" aria-label="View">
                            <button type="button" class="on" data-view="shifts">Per cashier</button>
                            <button type="button" data-view="branches">Per branch</button>
                        </div>
                    <?php endif; ?>
                    <div class="rp-find">
                        <input type="search" id="rpQ" placeholder="Search cashier or remarks" aria-label="Search cashier or remarks">
                        <select id="rpBranch" aria-label="Branch"><option value="">All branches</option></select>
                    </div>
                </div>
                <div class="rp-scroll" id="rpItems" role="listbox" aria-label="Closed shifts"></div>
            </section>

            <section class="rp-glass rp-pane" id="rpDetail" aria-live="polite">
                <div class="rp-slip-hd">
                    <span class="rp-av" id="rpAv"></span>
                    <div class="rp-who"><b id="rpName"></b><small id="rpMeta"></small></div>
                    <div class="rp-nav">
                        <button type="button" class="rp-b" id="rpPrev" aria-label="Previous shift">‹</button>
                        <span id="rpPos"></span>
                        <button type="button" class="rp-b" id="rpNext" aria-label="Next shift">›</button>
                    </div>
                </div>
                <div class="rp-scroll"><div class="rp-slip" id="rpSlip"></div></div>
            </section>

            <?php if (!$disc): ?>
                <section class="rp-glass rp-pane rp-wide" id="rpBranches" style="grid-column:1/-1" hidden>
                    <div class="rp-pane-hd">
                        <div class="rp-seg" role="group" aria-label="View">
                            <button type="button" data-view="shifts">Per cashier</button>
                            <button type="button" class="on" data-view="branches">Per branch</button>
                        </div>
                    </div>
                    <div class="rp-scroll">
                        <div class="rp-branches">
                            <?php foreach ($by as $v): [$cls, $text] = $result((float)$v['diff']); ?>
                                <article class="rp-br">
                                    <header>
                                        <div><b><?= e($v['branch']) ?></b><small><?= e(dt($v['day'], 'M j, Y')) ?></small></div>
                                        <span class="rp-tag <?= $cls ?>"><?= e($text) ?></span>
                                    </header>
                                    <div class="rp-line">Drawers<i></i><b><?= (int)$v['n'] ?></b></div>
                                    <div class="rp-line">Cash sales<i></i><b><?= e(peso($v['sales'])) ?></b></div>
                                    <div class="rp-line total">Counted<i></i><b><?= e(peso($v['counted'])) ?></b></div>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </section>
            <?php endif; ?>

        </div>

    <?php endif; ?>

    <!-- makikita lang kapag nag-print -->
    <div class="rp-print">
        <h1>SIPPERÉ Café — <?= e($disc ? 'Discrepancy report' : 'Daily cash report') ?></h1>
        <p><?= e($period) ?> · <?= count($list) ?> closed drawer(s) · Cash sales <?= e(peso($sum('cash_sales'))) ?> · Short <?= e(peso($short)) ?> · Over <?= e(peso($over)) ?></p>

        <?php if (!$disc && $by): ?>
            <h3>Per branch</h3>
            <table>
                <tr><th>Date</th><th>Branch</th><th>Drawers</th><th>Cash sales</th><th>Counted</th><th>Over / short</th></tr>
                <?php foreach ($by as $v): ?>
                    <tr><td><?= e(dt($v['day'], 'M j, Y')) ?></td><td><?= e($v['branch']) ?></td><td><?= (int)$v['n'] ?></td><td><?= e(peso($v['sales'])) ?></td><td><?= e(peso($v['counted'])) ?></td><td><?= e(peso($v['diff'])) ?></td></tr>
                <?php endforeach; ?>
            </table>
        <?php endif; ?>

        <h3><?= $disc ? 'Discrepancies' : 'Per cashier' ?></h3>
        <table>
            <tr><th>Cashier</th><th>Shift</th><th>Opening</th><th>Sales</th><th>In / Out</th><th>Expected</th><th>Counted</th><th>Result</th><th>Remarks</th></tr>
            <?php foreach ($shifts as $s): ?>
                <tr>
                    <td><?= e($s['cashier']) ?><br><?= e($s['branch']) ?></td>
                    <td><?= e($s['opened']) ?><br>to <?= e($s['closed']) ?></td>
                    <td><?= e(peso($s['opening'])) ?></td>
                    <td><?= e(peso($s['sales'])) ?></td>
                    <td><?= e('+' . peso($s['in']) . ' / −' . peso($s['out'])) ?></td>
                    <td><?= e(peso($s['expected'])) ?></td>
                    <td><?= e(peso($s['counted'])) ?></td>
                    <td><?= e($result($s['diff'])[1]) ?></td>
                    <td><?= e($s['remarks'] ?: '—') ?><br>Closed by <?= e($s['closedBy']) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$shifts): ?><tr><td colspan="9">No records in this period.</td></tr><?php endif; ?>
        </table>
    </div>

</div>

<script>
(() => {

    const SHIFTS = <?= json_encode($shifts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
    const FILE = <?= json_encode("cash-{$tab}-{$from}-to-{$to}.csv", JSON_HEX_TAG) ?>;

    const $ = s => document.querySelector(s);
    const page = $('.rp');

    /* ───────── gitna ng espasyo sa tabi ng sidebar ───────── */
    const set = (prop, value) => page.style.setProperty(prop, value, 'important');

    function center() {

        const side = $('#sidebar')?.getBoundingClientRect();
        const bar = $('.topbar')?.getBoundingClientRect();
        const left = side && side.right > 0 && side.right < innerWidth / 2 ? side.right : 0;
        const right = document.documentElement.clientWidth;

        set('width', Math.min(1160, right - left - (right - left > 700 ? 48 : 24)) + 'px');
        set('max-width', 'none');
        set('margin-left', '0px');
        set('margin-right', '0px');

        const r = page.getBoundingClientRect();

        set('margin-left', (left + right - r.left - r.right) / 2 + 'px');

        const top = page.getBoundingClientRect().top + scrollY;
        const gap = Math.max(0, top - (bar ? bar.bottom + scrollY : 0));

        set('min-height', Math.max(0, innerHeight - top - gap) + 'px');

    }

    center();
    addEventListener('resize', center);
    addEventListener('load', center);

    if ($('#sidebar')) new ResizeObserver(center).observe($('#sidebar'));

    if (!SHIFTS.length) return;

    /* ───────── listahan at resibo ───────── */
    const peso = n => '₱' + Math.abs(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const kind = d => Math.abs(d) < .01 ? 'ok' : d > 0 ? 'over' : 'short';
    const verdict = d => ({ ok: 'Balanced', over: 'Over ' + peso(d), short: 'Short ' + peso(d) })[kind(d)];
    const line = (label, value, cls = '') => `<div class="rp-line ${cls}">${label}<i></i><b>${value}</b></div>`;

    let shown = SHIFTS, current = SHIFTS[0].id;

    [...new Set(SHIFTS.map(s => s.branch))].sort().forEach(b => $('#rpBranch').add(new Option(b, b)));

    function renderList() {

        let day = '';

        $('#rpItems').innerHTML = shown.map(s => {

            const head = s.day !== day ? `<div class="rp-day">${esc(s.dayLabel)}</div>` : '';
            day = s.day;

            return head + `
                <button type="button" role="option" class="rp-item ${kind(s.diff)}" data-id="${s.id}" aria-selected="${s.id === current}">
                    <i></i>
                    <span><b>${esc(s.cashier)}</b><small>${esc(s.branch)} · closed ${esc(s.time)}</small></span>
                    <span class="num">${peso(s.counted)}<small>${verdict(s.diff)}</small></span>
                </button>`;

        }).join('') || '<div class="rp-nohit">No shift matches your search.</div>';

    }

    function renderSlip(animate) {

        const i = shown.findIndex(s => s.id === current), s = shown[i];

        $('#rpDetail').style.visibility = s ? '' : 'hidden';

        if (!s) return;

        $('#rpAv').textContent = (s.cashier.trim()[0] || '?').toUpperCase();
        $('#rpName').textContent = s.cashier;
        $('#rpMeta').textContent = `${s.branch} · ${s.opened} → ${s.closed} · ${s.length}`;
        $('#rpPos').textContent = `${i + 1} of ${shown.length}`;
        $('#rpPrev').disabled = i === 0;
        $('#rpNext').disabled = i === shown.length - 1;

        const moves = s.moves.map(m => `
            <div class="rp-move ${m.kind === 'out' ? 'out' : ''}">
                <span>${esc(m.reason || 'No reason given')}<small>${m.kind === 'out' ? 'Withdrawal' : 'Cash received'} · ${esc(m.by)}</small></span>
                <b>${m.kind === 'out' ? '−' : '+'} ${peso(m.amount)}</b>
            </div>`).join('') || '<div class="rp-none">No manual cash in or out during this shift.</div>';

        const slip = $('#rpSlip');

        slip.innerHTML = `
            <div class="rp-verdict">
                <div class="rp-amt"><small>Expected</small><b>${peso(s.expected)}</b></div>
                <span class="rp-stamp ${kind(s.diff)}">${verdict(s.diff)}</span>
                <div class="rp-amt"><small>Counted</small><b>${peso(s.counted)}</b></div>
            </div>
            <div class="rp-cols">
                <div>
                    <h4>How expected was computed</h4>
                    ${line('Opening balance', peso(s.opening))}
                    ${line('Cash sales', '+ ' + peso(s.sales), 'plus')}
                    ${line('Cash received', '+ ' + peso(s.in), 'plus')}
                    ${line('Withdrawals', '− ' + peso(s.out), 'minus')}
                    ${line('Expected cash', peso(s.expected), 'total')}
                </div>
                <div>
                    <h4>Cash movements</h4>
                    ${moves}
                </div>
            </div>
            <h4 style="margin-top:20px">Remarks</h4>
            <div class="rp-remarks" style="margin-top:0">${esc(s.remarks || '—')}</div>
            <div class="rp-closed">Closed by ${esc(s.closedBy)}</div>`;

        if (animate) {

            slip.classList.remove('in');
            void slip.offsetWidth;
            slip.classList.add('in');
            slip.parentElement.scrollTop = 0;

        }

    }

    function select(id, follow) {

        current = id;

        document.querySelectorAll('.rp-item').forEach(el => {

            const on = +el.dataset.id === id;

            el.setAttribute('aria-selected', on);

            if (on && follow) {

                const box = $('#rpItems'), a = el.getBoundingClientRect(), b = box.getBoundingClientRect();

                if (a.top < b.top + 34) box.scrollTop -= b.top + 34 - a.top;
                else if (a.bottom > b.bottom) box.scrollTop += a.bottom - b.bottom;

            }

        });

        renderSlip(true);

    }

    function step(n) {

        const next = shown[shown.findIndex(s => s.id === current) + n];

        if (next) select(next.id, true);

    }

    function filter() {

        const q = $('#rpQ').value.trim().toLowerCase(), b = $('#rpBranch').value;

        shown = SHIFTS.filter(s => (!b || s.branch === b) && (s.cashier + ' ' + s.remarks).toLowerCase().includes(q));

        if (!shown.some(s => s.id === current)) current = shown[0]?.id;

        renderList();
        renderSlip(false);

    }

    $('#rpQ').addEventListener('input', filter);
    $('#rpBranch').addEventListener('change', filter);
    $('#rpPrev').addEventListener('click', () => step(-1));
    $('#rpNext').addEventListener('click', () => step(1));

    $('#rpItems').addEventListener('click', e => {

        const item = e.target.closest('.rp-item');

        if (item) select(+item.dataset.id);

    });

    $('#rpItems').addEventListener('keydown', e => {

        if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;

        e.preventDefault();
        step(e.key === 'ArrowDown' ? 1 : -1);
        $('#rpItems [aria-selected=true]')?.focus({ preventScroll: true });

    });

    /* Per cashier / Per branch */
    document.querySelectorAll('[data-view]').forEach(btn => btn.addEventListener('click', () => {

        const branches = btn.dataset.view === 'branches';

        $('#rpList').hidden = branches;
        $('#rpDetail').hidden = branches;
        $('#rpBranches').hidden = !branches;
        document.querySelector(`#${branches ? 'rpBranches' : 'rpList'} [data-view="${btn.dataset.view}"]`).focus();

    }));

    /* CSV ng nakikitang listahan */
    $('#rpCsv').addEventListener('click', () => {

        const cell = v => {

            let t = String(v);

            if (typeof v === 'string' && /^[=+\-@\t\r]/.test(t)) t = "'" + t;   // iwas formula sa Excel

            return '"' + t.replace(/"/g, '""') + '"';

        };

        const rows = [ [
            
            'Cashier', 
            'Branch', 
            'Opened', 
            'Closed', 
            'Opening', 
            'Cash sales', 
            'Cash in', 
            'Cash out', 
            'Expected', 
            'Counted', 
            'Over/short', 
            'Remarks', 
            'Closed by'
        
        ]
    
        ]
            .concat(shown.map(s => [s.cashier, s.branch, s.opened, s.closed, s.opening, s.sales, s.in, s.out, s.expected, s.counted, s.diff, s.remarks, s.closedBy]));

        const url = URL.createObjectURL(new Blob(['\ufeff' + rows.map(r => r.map(cell).join(',')).join('\r\n')], { type: 'text/csv;charset=utf-8' }));
        const a = Object.assign(document.createElement('a'), { href: url, download: FILE });

        a.click();
        setTimeout(() => URL.revokeObjectURL(url), 1000);

    }

    );

    renderList();
    renderSlip(false);

}

)

();

</script>
<?php

    layout_end();