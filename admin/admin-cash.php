<?php

    require_once __DIR__ . '/feat-core.php';

    /* ───────────────────────── helpers ───────────────────────── */

    function session_or_fail(int $id): array {

        global $ME;

        [$w, $p] = scope('branch');

        $s = one("SELECT * FROM ft_cash_sessions WHERE id = ? AND $w", array_merge([$id], $p));

        if (!$s || (!$ME['manager'] && (int)$s['cashier_admin_id'] !== $ME['id']))

            throw new UserError('Cash session not found.');

        return $s;

    }

    /** Cash sales mula sa orders (completed + cash) habang bukas ang drawer */
    function cash_sales(array $s): float {

        if ($s['closed_at'])

            return (float)$s['cash_sales'];

        try {

            return (float)val(

                "SELECT COALESCE(SUM(oi.quantity * oi.price), 0) FROM orders o
                 JOIN order_items oi ON oi.order_id = o.id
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

        $in = (float)val("SELECT COALESCE(SUM(amount), 0) FROM ft_cash_moves WHERE session_id = ? AND kind = 'in'", [(int)$s['id']]);
        $out = (float)val("SELECT COALESCE(SUM(amount), 0) FROM ft_cash_moves WHERE session_id = ? AND kind = 'out'", [(int)$s['id']]);
        $sales = cash_sales($s);

        return [

            'sales' => $sales,
            'in' => $in,
            'out' => $out,
            'expected' => round((float)$s['opening'] + $sales + $in - $out, 2)

        ];

    }

    gate('cash');

    /* ───────────────────────── actions ───────────────────────── */

    handle([

        'open' => function () use ($ME) {

            $branch = check_branch(in_str('branch', 20));
            $opening = in_num('opening_balance');

            if (one('SELECT id FROM ft_cash_sessions WHERE open_key = ?', [$branch]))

                throw new UserError('This branch already has an open drawer. Close it first.');

            run(

                'INSERT INTO ft_cash_sessions (branch, cashier_admin_id, cashier_name, opening, opened_at, open_key)
                 VALUES (?, ?, ?, ?, NOW(), ?)', [$branch, $ME['id'], $ME['name'], $opening, $branch]

            );

            return 'Cash drawer opened.';

        },

        'move' => function () use ($ME) {

            $s = session_or_fail(in_int('id'));

            if ($s['closed_at'])

                throw new UserError('This drawer is already closed.');

            $kind = in_choice('type', ['in' => 1, 'out' => 1]);

            if ($kind === 'out')

                require_manager();

            $amount = in_num('amount', 0.01);
            $reason = in_str('reason', 255);

            if ($kind === 'out' && $amount > summary($s)['expected'])

                throw new UserError('Withdrawal is more than the cash expected in the drawer.');

            insert('ft_cash_moves', [

                'session_id' => (int)$s['id'],
                'kind' => $kind,
                'amount' => $amount,
                'reason' => $reason,
                'recorded_by' => $ME['name']

            ]);

            return $kind === 'out' ? 'Withdrawal recorded.' : 'Cash received recorded.';

        },

        'close' => function () use ($ME) {

            $s = session_or_fail(in_int('id'));

            if ($s['closed_at'])

                throw new UserError('This drawer is already closed.');

            $counted = in_num('counted_cash');
            $remarks = in_str('remarks', 2000, false);
            $m = summary($s);
            $diff = round($counted - $m['expected'], 2);

            if (abs($diff) >= 0.01 && $remarks === '')

                throw new UserError('Counted cash is ' . ($diff > 0 ? 'over' : 'short') . ' by ' . peso(abs($diff)) . '. Please explain in the remarks, then close again.');

            run(

                'UPDATE ft_cash_sessions
                 SET closed_at = NOW(), cash_sales = ?, expected = ?, counted = ?, difference = ?, remarks = ?, closed_by = ?, open_key = NULL
                 WHERE id = ?
                 AND closed_at IS NULL',

                [$m['sales'], $m['expected'], $counted, $diff, $remarks, $ME['name'], (int)$s['id']]

            );

            return 'Drawer closed and reconciled.';

        },

    ]);

    /* ───────────────────────── data para sa page ───────────────────────── */

    [$w, $p] = ['1=1', []]; // lahat ay nakakakita

    $open = all("SELECT * FROM ft_cash_sessions WHERE closed_at IS NULL AND $w ORDER BY opened_at", $p);

    $drawers = [];
    $errors = [];
    $totalExpected = 0.0;
    $totalSales = 0.0;
    $totalIn = 0.0;
    $totalOut = 0.0;

    foreach ($open as $s) {

        try {

            $m = summary($s);

        } catch (UserError $ex) {

            $errors[] = $ex->getMessage();

            continue;

        }

        $drawers[] = [

            's' => $s,
            'm' => $m,
            'moves' => all('SELECT * FROM ft_cash_moves WHERE session_id = ? ORDER BY id DESC', [(int)$s['id']]),
            'canAct' => !readonly_page() && (($ME['manager'] && isset(my_branches()[$s['branch']])) || (int)$s['cashier_admin_id'] === $ME['id'])

        ];

        $totalExpected += $m['expected'];
        $totalSales += $m['sales'];
        $totalIn += $m['in'];
        $totalOut += $m['out'];

    }

    $netManual = $totalIn - $totalOut;
    $openBranches = array_column($open, 'branch');

    layout_start('Cash Drawer');

    // Walang lalabas na button o panel kung view-only ang account
    $openForm = form('open', select('Branch', 'branch', my_branches()) . field('Opening cash balance (₱)', 'opening_balance', 'number', 'required min="0" step="0.01" inputmode="decimal"'), 'Open drawer');

    $plusIcon = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg>';
    $regIcon = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="2" y="6" width="20" height="13" rx="2"/><path d="M2 11h20"/><circle cx="12" cy="15" r="1.5"/></svg>';

?>
<style>

    /* ══════════════════════════════════════════════════════════════════════════
    CASH DRAWER — glass, malinis, walang gradient
    ══════════════════════════════════════════════════════════════════════════ */
    .cd,
    .cd-sheet,
    .cd-veil {
        
        --g:rgba(255,255,255,.055);
        --gin:rgba(255,255,255,.04);
        --line:rgba(255,255,255,.14);
        --line2:rgba(255,255,255,.09);
        --shade:0 24px 60px rgba(0,0,0,.35),inset 0 1px 0 rgba(255,255,255,.14);
        --ease:cubic-bezier(.22,1,.36,1);
        --cream:#f0ead8;
        --gold:#c9a84c;
        --gold2:#e0c377;
        --dim:#a6a390;
        --mute:#6b6b58;
        --green:#6aaa52;
        --red:#e05a5a
    
    }

    .cd *,
    .cd *::before,
    .cd *::after,
    .cd-sheet *,
    .cd-sheet *::before,
    .cd-sheet *::after {
        
        box-sizing:border-box
    
    }

    body.cd-lock {
        
        overflow:hidden
    
    }

    .topbar {
        
        background:rgba(11,11,9,.55);
        border-bottom-color:rgba(255,255,255,.07);
        -webkit-backdrop-filter:blur(20px);
        backdrop-filter:blur(20px)
    
    }

    .cd {
        
        position:relative;
        isolation:isolate;
        display:flex;
        flex-direction:column;
        gap:22px;
        width:100%;
        max-width:1160px;
        margin:0 auto
    
    }

    /* ilaw sa likod para lumitaw ang glass (solid na kulay na naka-blur, hindi gradient) */
    .cd::before,
    .cd::after {
        
        content:'';
        position:absolute;
        z-index:-1;
        border-radius:50%;
        filter:blur(100px);
        pointer-events:none
    
    }

    .cd::before {
        
        top:20px;
        left:-80px;
        width:360px;
        height:360px;
        background:rgba(201,168,76,.14)
    
    }

    .cd::after {
        
        top:420px;
        right:-60px;
        width:340px;
        height:340px;
        background:rgba(106,170,82,.09)
    
    }

    /* ── Header ── */
    .cd-head {
        
        display:flex;
        align-items:center;
        justify-content:space-between;
        gap:16px;
        flex-wrap:wrap
    
    }

    .cd-head h2 {
        
        display:block;
        margin:0;
        font:700 36px/1.1 'Cormorant Garamond',serif;
        color:var(--cream)
    
    }

    .cd-head h2::after {
        
        display:none
    
    }

    .cd-head p {
        
        margin-top:4px;
        font-size:12.5px;
        color:var(--dim)
    
    }

    .cd-head-r {
        
        display:flex;
        align-items:center;
        gap:12px;
        flex-wrap:wrap
    
    }

    .cd-clock {
        
        display:flex;
        flex-direction:column;
        align-items:flex-end;
        padding:7px 16px;
        border-radius:16px;
        border:1px solid var(--line2);
        background:var(--gin);
        -webkit-backdrop-filter:blur(14px);
        backdrop-filter:blur(14px)
    
    }

    .cd-clock b {
        
        font:700 19px/1.1 'Cormorant Garamond',serif;
        color:var(--cream);
        font-variant-numeric:lining-nums tabular-nums
    
    }

    .cd-clock small {
        
        font-size:10px;
        letter-spacing:.12em;
        text-transform:uppercase;
        color:var(--dim)
    
    }

    .cd-pill {
        
        position:relative;
        display:inline-flex;
        align-items:center;
        gap:8px;
        padding:11px 20px;
        border-radius:24px;
        border:1px solid rgba(201,168,76,.4);
        background:rgba(201,168,76,.10);
        color:var(--gold2);
        font:500 12.5px 'Jost',sans-serif;
        letter-spacing:.04em;
        text-decoration:none;
        cursor:pointer;
        -webkit-backdrop-filter:blur(14px);
        backdrop-filter:blur(14px);
        transition:background .2s,transform .3s var(--ease)
    
    }

    .cd-pill:hover {
        
        background:rgba(201,168,76,.22);
        transform:translateY(-1px)
    
    }

    .cd-pill:focus-visible,
    .cd-x:focus-visible,
    .cd-tab:focus-visible,
    .cd-open:focus-visible,
    .cd-qk button:focus-visible {
        
        outline:2px solid var(--gold);
        outline-offset:2px
    
    }

    /* ── Glass surfaces ── */
    .cd-chip,
    .cd-card {
        
        background:var(--g);
        border:1px solid var(--line);
        border-radius:24px;
        box-shadow:var(--shade);
        -webkit-backdrop-filter:blur(28px) saturate(170%);
        backdrop-filter:blur(28px) saturate(170%)
    
    }

    .cd-box {
        
        min-width:0;
        padding:22px;
        background:var(--gin);
        border:1px solid var(--line2);
        border-radius:20px;
        box-shadow:inset 0 1px 0 rgba(255,255,255,.08)
    
    }

    /* ── Summary ── */
    .cd-summary {
        
        display:grid;
        grid-template-columns:repeat(auto-fit,minmax(220px,1fr));
        gap:14px
    
    }

    .cd-chip {
        
        display:flex;
        align-items:center;
        gap:14px;
        padding:16px 18px;
        border-radius:20px;
        transition:transform .3s var(--ease),border-color .3s
    
    }

    .cd-chip:hover {
        
        transform:translateY(-3px);
        border-color:rgba(201,168,76,.4)
    
    }

    .cd-ic {
        
        flex:none;
        width:44px;
        height:44px;
        display:grid;
        place-items:center;
        border-radius:14px;
        border:1px solid rgba(201,168,76,.24);
        background:rgba(201,168,76,.11);
        color:var(--gold)
    
    }

    .cd-chip small {
        
        display:block;
        font-size:10px;
        letter-spacing:.14em;
        text-transform:uppercase;
        color:var(--dim)
    
    }

    .cd-chip b {
        
        display:block;
        margin-top:3px;
        font:700 26px/1 'Cormorant Garamond',serif;
        color:var(--cream);
        font-variant-numeric:lining-nums tabular-nums
    
    }

    .cd-chip:first-child b {
        
        color:var(--gold)
    
    }

    .cd-chip b.pos {
        
        color:var(--green)
    
    }

    .cd-chip b.neg {
        
        color:var(--red)
    
    }

    .cd-main {
        
        display:flex;
        flex-direction:column;
        gap:20px
    
    }

    /* ── Register ── */
    .cd-card {
        
        position:relative;
        overflow:hidden
    
    }

    .cd-reg-head {
        
        display:flex;
        align-items:center;
        gap:14px;
        padding:20px 26px;
        border-bottom:1px solid var(--line2)
    
    }

    .cd-avatar {
        
        flex:none;
        width:46px;
        height:46px;
        display:grid;
        place-items:center;
        border-radius:50%;
        border:1px solid rgba(201,168,76,.4);
        background:rgba(201,168,76,.09);
        font:700 20px 'Cormorant Garamond',serif;
        color:var(--gold)
    
    }

    .cd-reg-title {
        
        min-width:0;
        flex:1
    
    }

    .cd-reg-title b {
        
        display:block;
        font-size:15px;
        font-weight:500;
        color:var(--cream);
        overflow-wrap:anywhere
    
    }

    .cd-reg-title small {
        
        display:block;
        margin-top:2px;
        font-size:11.5px;
        color:var(--dim)
    
    }

    .cd-live {
        
        display:inline-flex;
        align-items:center;
        gap:8px;
        padding:5px 14px;
        border-radius:20px;
        font-size:10px;
        font-weight:600;
        letter-spacing:.14em;
        text-transform:uppercase;
        color:var(--green);
        border:1px solid rgba(106,170,82,.3);
        background:rgba(106,170,82,.08)
    
    }

    .cd-live::before {
        
        content:'';
        width:6px;
        height:6px;
        border-radius:50%;
        background:var(--green);
        animation:cdPulse 1.8s ease-in-out infinite
    
    }

    @keyframes cdPulse {
        
        50% {
            
            opacity:.3;
            transform:scale(.7)
        
        }
    
    }

    /* dalawang container: Expected (kaliwa) at Actions (kanan) */
    .cd-reg-body {
        
        display:grid;
        grid-template-columns:minmax(0,1fr) minmax(0,1fr);
        gap:18px;
        padding:22px 26px
    
    }

    .cd-left {
        
        display:flex;
        flex-direction:column
    
    }

    .cd-box-hd {
        
        display:flex;
        align-items:center;
        gap:10px;
        font-size:10.5px;
        letter-spacing:.16em;
        text-transform:uppercase;
        color:var(--dim)
    
    }

    .cd-box-hd::before {
        
        content:'';
        width:6px;
        height:6px;
        border-radius:50%;
        background:var(--gold)
    
    }

    .cd-hero {
        
        padding:16px 0 8px;
        text-align:center
    
    }

    .cd-hero b {
        
        display:block;
        font:700 clamp(40px,5vw,56px)/1.05 'Cormorant Garamond',serif;
        color:var(--gold);
        text-shadow:0 0 36px rgba(201,168,76,.28);
        font-variant-numeric:lining-nums tabular-nums;
        overflow-wrap:anywhere
    
    }

    .cd-hero small {
        
        display:block;
        margin-top:6px;
        font-size:11.5px;
        color:var(--dim)
    
    }

    .cd-ledger {
        
        display:flex;
        flex-direction:column;
        margin:8px 0 22px
    
    }

    .cd-row {
        
        display:flex;
        align-items:baseline;
        gap:10px;
        padding:9px 0;
        font-size:13.5px;
        color:var(--dim)
    
    }

    .cd-row i {
        
        flex:1;
        border-bottom:1px dotted rgba(255,255,255,.16);
        transform:translateY(-3px)
    
    }

    .cd-row b {
        
        font-weight:500;
        color:var(--cream);
        font-variant-numeric:lining-nums tabular-nums
    
    }

    .cd-row.plus b {
        
        color:var(--green)
    
    }

    .cd-row.minus b {
        
        color:var(--red)
    
    }

    .cd-row.total {
        
        margin-top:8px;
        padding-top:16px;
        border-top:1px solid var(--line2);
        color:var(--cream)
    
    }

    .cd-row.total b {
        
        font-size:16px;
        color:var(--gold)
    
    }

    /* button na nagbubukas ng side panel (nasa loob ng Expected container) */
    .cd-open {
        
        display:flex;
        align-items:center;
        justify-content:center;
        gap:10px;
        width:100%;
        margin-top:auto;
        padding:14px 18px;
        border-radius:16px;
        border:1px dashed rgba(201,168,76,.5);
        background:rgba(201,168,76,.07);
        font:500 12.5px 'Jost',sans-serif;
        letter-spacing:.06em;
        color:var(--gold2);
        cursor:pointer;
        transition:background .2s,border-color .2s,transform .3s var(--ease)
    
    }

    .cd-open:hover {
        
        background:rgba(201,168,76,.16);
        border-color:rgba(201,168,76,.75);
        transform:translateY(-1px)
    
    }

    /* ── Actions (kanang container) ── */
    .cd-right {
        
        display:flex;
        flex-direction:column;
        gap:16px
    
    }

    .cd-ph b {
        
        display:block;
        font:700 22px 'Cormorant Garamond',serif;
        color:var(--cream)
    
    }

    .cd-ph small {
        
        display:block;
        margin-top:3px;
        font-size:12px;
        line-height:1.5;
        color:var(--dim)
    
    }

    .cd-tabs {
        
        display:flex;
        gap:4px;
        padding:4px;
        border:1px solid var(--line2);
        border-radius:26px;
        background:var(--gin)
    
    }

    .cd-tab {
        
        flex:1;
        padding:10px 12px;
        border-radius:22px;
        border:1px solid transparent;
        background:transparent;
        font:500 12.5px 'Jost',sans-serif;
        color:var(--dim);
        cursor:pointer;
        white-space:nowrap;
        transition:background .2s,color .2s
    
    }

    .cd-tab:hover:not(.on) {
        
        color:#e8e4d8
    
    }

    .cd-tab.on {
        
        background:rgba(201,168,76,.2);
        border-color:rgba(201,168,76,.5);
        color:var(--gold2)
    
    }

    .cd-pane {
        
        display:none
    
    }

    .cd-pane.on {
        
        display:block;
        animation:cdIn .45s var(--ease)
    
    }

    @keyframes cdIn {
        
        from {
            
            opacity:0;
            transform:translateY(8px)
        
        }
    
    }

    .cd-qk {
        
        display:flex;
        gap:8px;
        flex-wrap:wrap;
        margin-bottom:14px
    
    }

    .cd-qk button {
        
        padding:7px 14px;
        border-radius:20px;
        border:1px solid var(--line2);
        background:var(--gin);
        font:500 12px 'Jost',sans-serif;
        color:var(--dim);
        cursor:pointer;
        transition:all .2s
    
    }

    .cd-qk button:hover {
        
        border-color:rgba(201,168,76,.5);
        color:var(--gold2);
        background:rgba(201,168,76,.10)
    
    }

    .cd-diff {
        
        margin-bottom:14px;
        padding:12px 14px;
        border-radius:14px;
        border:1px solid var(--line2);
        background:var(--gin);
        font-size:12.5px;
        line-height:1.5;
        color:var(--dim);
        transition:all .25s
    
    }

    .cd-diff.ok {
        
        color:var(--green);
        border-color:rgba(106,170,82,.35);
        background:rgba(106,170,82,.08)
    
    }

    .cd-diff.bad {
        
        color:var(--red);
        border-color:rgba(192,57,43,.4);
        background:rgba(192,57,43,.08)
    
    }

    .cd-note {
        
        padding:16px;
        border-radius:14px;
        border:1px dashed rgba(255,255,255,.16);
        font-size:12.5px;
        line-height:1.6;
        color:var(--dim);
        text-align:center
    
    }

    /* ── Forms (galing sa form() helper: form.grid > label.field > span + input) ── */
    .cd-fm form.grid {
        
        display:grid;
        grid-template-columns:repeat(2,minmax(0,1fr));
        gap:14px;
        align-items:start;
        width:100%;
        margin:0;
        padding:0
    
    }

    .cd-fm form.grid > * {
        
        min-width:0
    
    }

    .cd-fm.one form.grid {
        
        grid-template-columns:minmax(0,1fr)
    
    }

    .cd-fm label.field {
        
        display:flex;
        flex-direction:column;
        gap:7px;
        width:100%;
        margin:0
    
    }

    .cd-fm .field:last-of-type,
    .cd-fm .field.wide {
        
        grid-column:1/-1
    
    }

    .cd-fm .field > span {
        
        font-size:10.5px;
        font-weight:500;
        letter-spacing:.14em;
        text-transform:uppercase;
        color:var(--mute)
    
    }

    .cd-fm input:not([type=hidden]),
    .cd-fm select,
    .cd-fm textarea {
        
        display:block;
        width:100%;
        min-height:48px;
        padding:12px 14px;
        background:rgba(255,255,255,.05);
        border:1px solid rgba(255,255,255,.12);
        border-radius:14px;
        font:inherit;
        font-size:14px;
        color:#e8e4d8;
        outline:none;
        color-scheme:dark;
        transition:border-color .2s,background .2s,box-shadow .2s
    
    }

    .cd-fm input:focus,
    .cd-fm select:focus,
    .cd-fm textarea:focus {
        
        border-color:rgba(201,168,76,.6);
        background:rgba(201,168,76,.06);
        box-shadow:0 0 0 3px rgba(201,168,76,.12)
    
    }

    .cd-fm select option {
        
        background:#1a1a16;
        color:var(--cream)
    
    }

    .cd-fm textarea {
        
        min-height:96px;
        resize:vertical;
        line-height:1.5
    
    }

    .cd-fm form .btn {
        
        grid-column:1/-1;
        position:relative;
        width:100%;
        min-height:50px;
        border-radius:14px;
        border:1px solid rgba(201,168,76,.55);
        background:rgba(201,168,76,.18);
        font:600 12.5px 'Jost',sans-serif;
        letter-spacing:.1em;
        text-transform:uppercase;
        color:var(--gold2);
        cursor:pointer;
        transition:background .2s,color .2s,transform .3s var(--ease)
    
    }

    .cd-fm form .btn:hover {
        
        background:var(--gold);
        color:#17130a;
        transform:translateY(-1px)
    
    }

    .cd-fm form .btn.cd-busy {
        
        transform:scale(.97);
        background:var(--gold);
        color:#17130a
    
    }

    /* ── Timeline ── */
    .cd-tl-wrap {
        
        margin:0 26px 26px;
        padding:20px 22px
    
    }

    .cd-tl-hd {
        
        display:flex;
        align-items:center;
        gap:10px;
        font-size:10.5px;
        letter-spacing:.16em;
        text-transform:uppercase;
        color:var(--dim)
    
    }

    .cd-tl-hd span {
        
        padding:1px 10px;
        border-radius:20px;
        border:1px solid var(--line);
        letter-spacing:0
    
    }

    .cd-tl {
        
        list-style:none;
        margin:6px 0 0;
        padding:0
    
    }

    .cd-tl li {
        
        display:grid;
        grid-template-columns:36px minmax(0,1fr) auto;
        align-items:center;
        gap:14px;
        padding:13px 0;
        border-bottom:1px solid rgba(255,255,255,.06);
        animation:cdIn .5s var(--ease) backwards
    
    }

    .cd-tl li:last-child {
        
        border-bottom:0
    
    }

    .cd-dot {
        
        width:36px;
        height:36px;
        display:grid;
        place-items:center;
        border-radius:50%;
        font:700 16px 'Jost',sans-serif
    
    }

    .cd-dot.in {
        
        color:var(--green);
        background:rgba(106,170,82,.12);
        border:1px solid rgba(106,170,82,.3)
    
    }

    .cd-dot.out {
        
        color:var(--red);
        background:rgba(192,57,43,.12);
        border:1px solid rgba(192,57,43,.3)
    
    }

    .cd-tl b {
        
        display:block;
        font-size:13px;
        font-weight:500;
        color:var(--cream);
        overflow-wrap:anywhere
    
    }

    .cd-tl small {
        
        display:block;
        margin-top:2px;
        font-size:11px;
        color:var(--dim)
    
    }

    .cd-tl .amt {
        
        font:700 19px 'Cormorant Garamond',serif;
        white-space:nowrap
    
    }

    .cd-tl .amt.in {
        
        color:var(--green)
    
    }

    .cd-tl .amt.out {
        
        color:var(--red)
    
    }

    .cd-tl-empty {
        
        padding:12px 0 4px;
        font-size:12.5px;
        color:var(--dim)
    
    }

    /* ── Empty at error ── */
    .cd-empty {
        
        display:flex;
        flex-direction:column;
        align-items:center;
        gap:12px;
        padding:60px 24px;
        text-align:center
    
    }

    .cd-empty .cd-ic {
        
        width:64px;
        height:64px;
        border-radius:50%
    
    }

    .cd-empty b {
        
        font:700 26px 'Cormorant Garamond',serif;
        color:var(--cream)
    
    }

    .cd-empty p {
        
        max-width:360px;
        margin-bottom:8px;
        font-size:13px;
        line-height:1.6;
        color:var(--dim)
    
    }

    .cd-err {
        
        padding:12px 16px;
        border-radius:16px;
        border:1px solid rgba(192,57,43,.45);
        background:rgba(192,57,43,.10);
        font-size:13px;
        color:var(--red)
    
    }

    /* ── Side panel: Open a cash drawer ── */
    .cd-veil {
        
        position:fixed;
        inset:0;
        z-index:1190;
        background:rgba(0,0,0,.58);
        -webkit-backdrop-filter:blur(6px);
        backdrop-filter:blur(6px);
        opacity:0;
        visibility:hidden;
        transition:opacity .4s var(--ease),visibility 0s linear .4s
    
    }

    .cd-veil.open {
        
        opacity:1;
        visibility:visible;
        transition:opacity .4s var(--ease),visibility 0s
    
    }

    .cd-sheet {
        
        position:fixed;
        top:0;
        right:0;
        bottom:0;
        z-index:1200;
        display:flex;
        flex-direction:column;
        width:min(450px,100vw);
        background:rgba(18,18,14,.78);
        border-left:1px solid var(--line);
        box-shadow:-30px 0 80px rgba(0,0,0,.55),inset 1px 0 0 rgba(255,255,255,.10);
        -webkit-backdrop-filter:blur(34px) saturate(170%);
        backdrop-filter:blur(34px) saturate(170%);
        transform:translateX(105%);
        visibility:hidden;
        overflow-y:auto;
        transition:transform .55s var(--ease),visibility 0s linear .55s
    
    }

    .cd-sheet.open {
        
        transform:none;
        visibility:visible;
        transition:transform .55s var(--ease),visibility 0s
    
    }

    .cd-sheet-hd {
        
        display:flex;
        align-items:flex-start;
        gap:14px;
        padding:26px 26px 20px;
        border-bottom:1px solid var(--line2)
    
    }

    .cd-sheet-hd div {
        
        flex:1;
        min-width:0
    
    }

    .cd-sheet-hd b {
        
        display:block;
        font:700 28px/1.1 'Cormorant Garamond',serif;
        color:var(--cream)
    
    }

    .cd-sheet-hd small {
        
        display:block;
        margin-top:6px;
        font-size:12.5px;
        line-height:1.5;
        color:var(--dim)
    
    }

    .cd-x {
        
        flex:none;
        width:38px;
        height:38px;
        border-radius:50%;
        border:1px solid var(--line);
        background:rgba(255,255,255,.04);
        font-size:14px;
        color:var(--dim);
        cursor:pointer;
        transition:color .25s,border-color .25s,transform .35s var(--ease)
    
    }

    .cd-x:hover {
        
        color:var(--cream);
        border-color:rgba(201,168,76,.5);
        transform:rotate(90deg)
    
    }

    .cd-sheet-bd {
        
        display:flex;
        flex-direction:column;
        gap:22px;
        flex:1;
        padding:24px 26px
    
    }

    .cd-sheet.open .cd-sheet-bd > * {
        
        animation:cdIn .6s var(--ease) backwards
    
    }

    .cd-sheet.open .cd-sheet-bd > *:nth-child(2) {
        
        animation-delay:.08s
    
    }

    .cd-sheet.open .cd-sheet-bd > *:nth-child(3) {
        
        animation-delay:.16s
    
    }

    .cd-lbl {
        
        margin-bottom:10px;
        font-size:10.5px;
        letter-spacing:.16em;
        text-transform:uppercase;
        color:var(--mute)
    
    }

    .cd-bs {
        
        display:flex;
        flex-direction:column;
        gap:8px
    
    }

    .cd-b {
        
        display:flex;
        align-items:center;
        gap:10px;
        padding:11px 14px;
        border-radius:14px;
        border:1px solid var(--line2);
        background:var(--gin);
        font-size:13px;
        color:var(--cream)
    
    }

    .cd-b i {
        
        width:8px;
        height:8px;
        border-radius:50%;
        background:var(--green)
    
    }

    .cd-b em {
        
        margin-left:auto;
        font-style:normal;
        font-size:11px;
        color:var(--dim)
    
    }

    .cd-b.busy i {
        
        background:var(--gold)
    
    }

    .cd-b.busy em {
        
        color:var(--gold2)
    
    }

    .cd-sheet-ft {
        
        display:flex;
        align-items:flex-start;
        gap:10px;
        margin:0 26px 26px;
        padding:14px 16px;
        border-radius:16px;
        border:1px solid var(--line2);
        background:var(--gin);
        font-size:12px;
        line-height:1.55;
        color:var(--dim)
    
    }

    .cd-sheet-ft svg {
        
        flex:none;
        margin-top:1px;
        color:var(--gold)
    
    }

    /* ── Cash animation (barya at pera na lumilipad kapag may pinindot) ── */
    .cd-fx {
        
        position:fixed;
        inset:0;
        z-index:2000;
        pointer-events:none;
        overflow:hidden
    
    }

    .cd-rip {
        
        position:absolute;
        width:14px;
        height:14px;
        border-radius:50%;
        border:2px solid rgba(201,168,76,.75);
        transform:translate(-50%,-50%) scale(1);
        animation:cdRip .8s cubic-bezier(.22,1,.36,1) forwards
    
    }

    @keyframes cdRip {
        
        to {
            
            transform:translate(-50%,-50%) scale(10);
            opacity:0
        
        }
    
    }

    .cd-p {
        
        position:absolute;
        display:grid;
        place-items:center;
        transform:translate(-50%,-50%) scale(.3);
        opacity:0;
        animation:cdFly var(--dur) cubic-bezier(.2,.7,.3,1) var(--del) forwards;
        will-change:transform,opacity
    
    }

    .cd-p.coin {
        
        width:24px;
        height:24px;
        border-radius:50%;
        background:#c9a84c;
        border:2px solid #e0c377;
        box-shadow:0 4px 12px rgba(0,0,0,.4);
        font:700 12px 'Cormorant Garamond',serif;
        color:#4a3a0e
    
    }

    .cd-p.bill {
        
        width:34px;
        height:18px;
        border-radius:4px;
        background:#4a7a3a;
        border:1.5px solid #6aaa52;
        box-shadow:0 4px 12px rgba(0,0,0,.4)
    
    }

    .cd-p.bill::after {
        
        content:'';
        width:8px;
        height:8px;
        border-radius:50%;
        border:1.5px solid rgba(240,234,216,.8)
    
    }

    @keyframes cdFly {
        
        0% {
            
            transform:translate(-50%,-50%) scale(.3) rotate(0deg);
            opacity:0
        
        }

        12% {
            
            opacity:1
        
        }

        58% {
            
            transform:translate(calc(-50% + var(--dx)),calc(-50% + var(--dy))) scale(1) rotate(var(--rot));
            opacity:1
        
        }

        100% {
            
            transform:translate(calc(-50% + var(--dx) * 1.2),calc(-50% + var(--dy) + 70px)) scale(.9) rotate(calc(var(--rot) * 1.4));
            opacity:0
        
        }
    
    }

    /* ── Responsive ── */
    @media(max-width:900px) {
        
        .cd-reg-body {
            
            grid-template-columns:minmax(0,1fr)
        
        }
    
    }

    @media(max-width:600px) {
        
        .cd {
            
            gap:16px
        
        }

        .cd-head h2 {
            
            font-size:30px
        
        }

        .cd-clock {
            
            display:none
        
        }

        .cd-reg-head {
            
            padding:16px
        
        }

        .cd-live {
            
            display:none
        
        }

        .cd-reg-body {
            
            padding:16px;
            gap:14px
        
        }

        .cd-box {
            
            padding:18px
        
        }

        .cd-tl-wrap {
            
            margin:0 16px 18px;
            padding:16px
        
        }

        .cd-fm form.grid {
            
            grid-template-columns:minmax(0,1fr)
        
        }

        .cd-fm input:not([type=hidden]),
        .cd-fm select,
        .cd-fm textarea {
            
            font-size:16px
        
        }

        .cd-sheet-hd,
        .cd-sheet-bd {
            
            padding-left:18px;
            padding-right:18px
        
        }

        .cd-sheet-ft {
            
            margin:0 18px 20px
        
        }
    
    }

    @media(prefers-reduced-motion:reduce) {
        
        .cd *,
        .cd *::before,
        .cd *::after,
        .cd-sheet,
        .cd-veil {
            
            animation-duration:.01ms!important;
            transition-duration:.01ms!important
        
        }
    
    }

    /* ── Naka-center ang buong page at mga laman ── */
    .cd {
        justify-content:center
    }

    .cd-head {
        flex-direction:column;
        justify-content:center;
        text-align:center
    }

    .cd-head-r,
    .cd-chip,
    .cd-box-hd,
    .cd-tl-hd,
    .cd-qk {
        justify-content:center
    }

    .cd-ph,
    .cd-diff,
    .cd-tl-empty,
    .cd-fm .field > span {
        text-align:center!important
    }

    .cd-fm form.grid {
        margin:0 auto!important
    }

    .cd-fm form .btn {
        display:flex!important;
        align-items:center;
        justify-content:center!important;
        text-align:center!important
    }

    /* walang sobrang lapad sa maliit na screen */
    @media(max-width:900px) {
        .cd::before {
            left:0
        }
        .cd::after {
            right:0
        }
    }

</style>

<div class="cd">

    <!-- HEADER -->
    <div class="cd-head">
        <div>
            <h2>Cash Drawer</h2>
            <p>Open, count and reconcile the register of each branch.</p>
        </div>
        <div class="cd-head-r">
            <div class="cd-clock"><b id="cdTime">--:--</b><small id="cdDate">&nbsp;</small></div>
            <a class="cd-pill" href="admin-cash-reports.php">Cash reports &amp; discrepancies →</a>
        </div>
    </div>

    <!-- SUMMARY -->
    <div class="cd-summary">
        <div class="cd-chip"><span class="cd-ic"><?= $regIcon ?></span><div><small>Open drawers</small><b><?= count($drawers) ?></b></div></div>
        <div class="cd-chip"><span class="cd-ic"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg></span><div><small>Expected in drawers</small><b><?= e(peso($totalExpected)) ?></b></div></div>
        <div class="cd-chip"><span class="cd-ic"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 0 1-8 0"/></svg></span><div><small>Cash sales since opening</small><b><?= e(peso($totalSales)) ?></b></div></div>
        <div class="cd-chip"><span class="cd-ic"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M7 17 17 7"/><path d="M8 7h9v9"/></svg></span><div><small>Net manual cash</small><b class="<?= $netManual >= 0 ? 'pos' : 'neg' ?>"><?= $netManual >= 0 ? '+' : '−' ?><?= e(peso(abs($netManual))) ?></b></div></div>
    </div>

    <div class="cd-main">

        <?php foreach ($errors as $msg): ?>
            <div class="cd-err"><?= e($msg) ?></div>
        <?php endforeach; ?>

        <?php if (!$drawers && !$errors): ?>
            <div class="cd-card cd-empty">
                <span class="cd-ic"><?= $regIcon ?></span>
                <b>No open drawer</b>
                <p>Start the day by opening a drawer with its opening cash balance.</p>
                <?php if ($openForm !== ''): ?><button type="button" class="cd-pill" data-open-sheet><?= $plusIcon ?> Open a cash drawer</button><?php endif; ?>
            </div>
        <?php endif; ?>

        <?php foreach ($drawers as $d):

            $s = $d['s'];
            $m = $d['m'];
            $branchName = BRANCHES[$s['branch']] ?? ucfirst((string)$s['branch']);
            $types = ['in' => 'Cash received (not from orders)'] + ($ME['manager'] ? ['out' => 'Withdrawal / cash release'] : []);

        ?>
        <article class="cd-card cd-reg" data-expected="<?= e((string)$m['expected']) ?>">

            <div class="cd-reg-head">
                <span class="cd-avatar"><?= e(strtoupper(mb_substr(trim((string)$s['cashier_name']), 0, 1))) ?></span>
                <div class="cd-reg-title">
                    <b><?= e($branchName) ?> · <?= e($s['cashier_name']) ?></b>
                    <small>Opened <?= e(dt($s['opened_at'])) ?></small>
                </div>
                <span class="cd-live">Open</span>
            </div>

            <div class="cd-reg-body">

                <!-- KALIWA: Expected in drawer -->
                <div class="cd-box cd-left">
                    <div class="cd-box-hd">Expected in drawer</div>
                    <div class="cd-hero">
                        <b><?= e(peso($m['expected'])) ?></b>
                        <small>Cash that should be in the drawer right now</small>
                    </div>
                    <div class="cd-ledger">
                        <div class="cd-row"><span>Opening balance</span><i></i><b><?= e(peso($s['opening'])) ?></b></div>
                        <div class="cd-row plus"><span>+ Cash sales</span><i></i><b><?= e(peso($m['sales'])) ?></b></div>
                        <div class="cd-row plus"><span>+ Other cash in</span><i></i><b><?= e(peso($m['in'])) ?></b></div>
                        <div class="cd-row minus"><span>− Withdrawals</span><i></i><b><?= e(peso($m['out'])) ?></b></div>
                        <div class="cd-row total"><span>Expected in drawer</span><i></i><b><?= e(peso($m['expected'])) ?></b></div>
                    </div>
                    <?php if ($openForm !== ''): ?>
                        <button type="button" class="cd-open" data-open-sheet><?= $plusIcon ?> Open a cash drawer</button>
                    <?php endif; ?>
                </div>

                <!-- KANAN: Cash actions -->
                <div class="cd-box cd-right">
                    <?php if ($d['canAct']): ?>

                        <div class="cd-ph"><b>Cash actions</b><small>Record money moving in or out, or count the drawer to close it.</small></div>

                        <div class="cd-tabs" role="tablist">
                            <button type="button" class="cd-tab on" role="tab" data-pane="move">Record cash<?= $ME['manager'] ? ' in / out' : ' in' ?></button>
                            <button type="button" class="cd-tab" role="tab" data-pane="close">Count &amp; close</button>
                        </div>

                        <div class="cd-pane on" data-pane="move">
                            <div class="cd-qk" aria-label="Quick amounts">
                                <button type="button" data-amt="100">+₱100</button>
                                <button type="button" data-amt="500">+₱500</button>
                                <button type="button" data-amt="1000">+₱1,000</button>
                                <button type="button" data-amt="5000">+₱5,000</button>
                                <button type="button" data-amt="0">Clear</button>
                            </div>
                            <div class="cd-fm">
                                <?= form('move', select('Type', 'type', $types) . field('Amount (₱)', 'amount', 'number', 'required min="0.01" step="0.01" inputmode="decimal"') . field('Reason', 'reason', 'text', 'required maxlength="255"'), 'Record', ['id' => $s['id']]) ?>
                            </div>
                        </div>

                        <div class="cd-pane" data-pane="close">
                            <div class="cd-diff" data-diff>Enter the counted cash to see the difference.</div>
                            <div class="cd-fm one">
                                <?= form('close', field('Actual cash counted (₱)', 'counted_cash', 'number', 'required min="0" step="0.01" inputmode="decimal"') . field('Remarks (required if over or short)', 'remarks', 'textarea', ''), 'Close drawer', ['id' => $s['id']], 'data-confirm="Close this drawer? You cannot reopen it."') ?>
                            </div>
                        </div>

                    <?php else: ?>

                        <div class="cd-ph"><b>Cash actions</b></div>
                        <div class="cd-note">View only — this drawer belongs to another cashier.</div>

                    <?php endif; ?>
                </div>

            </div>

            <!-- TIMELINE -->
            <div class="cd-box cd-tl-wrap">
                <div class="cd-tl-hd">Cash movements <span><?= count($d['moves']) ?></span></div>

                <?php if (!$d['moves']): ?>

                    <div class="cd-tl-empty">No manual cash movements yet.</div>

                <?php else: ?>

                    <ul class="cd-tl">
                        <?php foreach ($d['moves'] as $mv): $isIn = $mv['kind'] === 'in'; ?>
                        <li>
                            <span class="cd-dot <?= $isIn ? 'in' : 'out' ?>"><?= $isIn ? '+' : '−' ?></span>
                            <div>
                                <b><?= e($mv['reason']) ?></b>
                                <small><?= $isIn ? 'Cash in' : 'Withdrawal' ?> · <?= e($mv['recorded_by']) ?> · <?= e(dt($mv['created_at'])) ?></small>
                            </div>
                            <span class="amt <?= $isIn ? 'in' : 'out' ?>"><?= $isIn ? '+' : '−' ?><?= e(peso($mv['amount'])) ?></span>
                        </li>
                        <?php endforeach; ?>
                    </ul>

                <?php endif; ?>
            </div>

        </article>
        <?php endforeach; ?>

    </div>

    <?php if ($openForm !== ''): ?>
    <!-- SIDE PANEL: Open a cash drawer -->
    <div class="cd-veil" id="cdVeil"></div>
    <aside class="cd-sheet" id="cdSheet" role="dialog" aria-modal="true" aria-labelledby="cdSheetTitle" aria-hidden="true">

        <div class="cd-sheet-hd">
            <span class="cd-ic"><?= $regIcon ?></span>
            <div>
                <b id="cdSheetTitle">Open a cash drawer</b>
                <small>One open drawer per branch. Enter the cash you are starting with.</small>
            </div>
            <button type="button" class="cd-x" id="cdClose" aria-label="Close panel">&#10005;</button>
        </div>

        <div class="cd-sheet-bd">
            <div>
                <div class="cd-lbl">Branch status</div>
                <div class="cd-bs">
                    <?php foreach (my_branches() as $code => $label): $busy = in_array((string)$code, array_map('strval', $openBranches), true); ?>
                    <div class="cd-b <?= $busy ? 'busy' : 'free' ?>"><i></i><?= e((string)$label) ?><em><?= $busy ? 'Drawer open' : 'Available' ?></em></div>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="cd-fm one"><?= $openForm ?></div>
        </div>

        <div class="cd-sheet-ft">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
            <span>The opening cash is logged under your name. You will count and reconcile this drawer when you close it.</span>
        </div>

    </aside>
    <?php endif; ?>

</div>

<script>

    (function () {

        const REDUCED = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        const peso = n => n.toLocaleString('en-PH', { style: 'currency', currency: 'PHP' });

        /* ───────── Gitnang-gitna sa tabi ng sidebar, pahalang at patayo ───────── */
        const page = document.querySelector('.cd');
        const set = (prop, value) => page.style.setProperty(prop, value, 'important');

        function center() {

            const side = document.getElementById('sidebar')?.getBoundingClientRect();
            const bar = document.querySelector('.topbar')?.getBoundingClientRect();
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

        const sidebar = document.getElementById('sidebar');

        if (sidebar) new ResizeObserver(center).observe(sidebar);

        /* ───────── Orasan sa header ───────── */
        const tEl = document.getElementById('cdTime'), dEl = document.getElementById('cdDate');

        function tick() {

            const now = new Date();

            if (tEl) tEl.textContent = now.toLocaleTimeString('en-PH', { hour: '2-digit', minute: '2-digit' });
            if (dEl) dEl.textContent = now.toLocaleDateString('en-PH', { weekday: 'short', month: 'short', day: 'numeric' });

        }

        tick();
        setInterval(tick, 20000);

        /* ───────── Cash animation: barya at pera na lumilipad ───────── */
        let fx = null;

        function layer() {

            if (!fx) {

                fx = document.createElement('div');
                fx.className = 'cd-fx';

                document.body.appendChild(fx);

            }

            return fx;

        }

        function cashBurst(x, y, big) {

            if (REDUCED)

                return;

            const box = layer();
            const rip = document.createElement('span');

            rip.className = 'cd-rip';
            rip.style.left = x + 'px';
            rip.style.top = y + 'px';
            rip.addEventListener('animationend', () => rip.remove());

            box.appendChild(rip);
            setTimeout(() => rip.remove(), 900); // siguradong mawawala

            const n = big ? 16 : 9;

            for (let i = 0; i < n; i++) {

                const el = document.createElement('span');
                const bill = Math.random() < 0.4;
                const ang = (-90 + (Math.random() * 150 - 75)) * Math.PI / 180;
                const dist = 70 + Math.random() * (big ? 170 : 110);

                el.className = 'cd-p ' + (bill ? 'bill' : 'coin');
                el.textContent = bill ? '' : '₱';
                el.style.left = x + 'px';
                el.style.top = y + 'px';
                el.style.setProperty('--dx', Math.cos(ang) * dist + 'px');
                el.style.setProperty('--dy', Math.sin(ang) * dist - 20 + 'px');
                el.style.setProperty('--rot', (Math.random() * 360 - 180) + 'deg');
                el.style.setProperty('--dur', (800 + Math.random() * 600) + 'ms');
                el.style.setProperty('--del', (Math.random() * 90) + 'ms');
                el.addEventListener('animationend', () => el.remove());

                box.appendChild(el);

            }

        }

        function centerOf(el, ev) {

            if (ev && ev.clientX && ev.clientY)

                return [ev.clientX, ev.clientY];

            const r = el.getBoundingClientRect();

            return [r.left + r.width / 2, r.top + r.height / 2];

        }

        // Kahit anong button sa page o sa side panel
        document.addEventListener('click', e => {

            const link = e.target.closest('a.cd-pill[href]');
            const btn = e.target.closest('.cd button, .cd-sheet button');

            if (btn && btn.type === 'submit')

                return; // ang submit ay hinahawakan sa ibaba

            const el = btn || link;

            if (!el)

                return;

            const [x, y] = centerOf(el, e);

            cashBurst(x, y, false);

            // Hayaang makita ang animation bago lumipat ng page
            if (link && !e.metaKey && !e.ctrlKey && !e.shiftKey && link.target !== '_blank' && !REDUCED) {

                e.preventDefault();

                setTimeout(() => { location.href = link.href; }, 450);

            }

        }, true);

        // Submit ng forms: animation muna, saka ipapadala
        document.addEventListener('submit', e => {

            const f = e.target;

            if (!f.closest || !f.closest('.cd, .cd-sheet'))

                return;

            if (f.dataset.cdGo) {

                delete f.dataset.cdGo;

                return;

            }

            const msg = f.dataset.confirm;
            const sub = e.submitter || f.querySelector('button[type=submit], .btn');

            e.preventDefault();
            e.stopImmediatePropagation();

            if (msg && !window.confirm(msg))

                return;

            const [x, y] = centerOf(sub || f, null);

            cashBurst(x, y, true);

            if (sub)

                sub.classList.add('cd-busy');

            setTimeout(() => {

                f.dataset.cdGo = '1';

                const askBefore = window.confirm;

                window.confirm = () => true; // naitanong na natin sa itaas

                try {

                    if (f.requestSubmit)

                        f.requestSubmit(sub || undefined);

                    else

                        f.submit();

                } finally {

                    window.confirm = askBefore;

                }

            }, REDUCED ? 0 : 650);

        }, true);

        /* ───────── Tabs: Record cash / Count & close ───────── */
        document.querySelectorAll('.cd-tabs').forEach(bar => {

            bar.addEventListener('click', e => {

                const tab = e.target.closest('.cd-tab');

                if (!tab)

                    return;

                const box = bar.closest('.cd-right');

                box.querySelectorAll('.cd-tab').forEach(t => t.classList.toggle('on', t === tab));
                box.querySelectorAll('.cd-pane').forEach(p => p.classList.toggle('on', p.dataset.pane === tab.dataset.pane));

            });

        });

        /* ───────── Mabilis na halaga sa Record cash ───────── */
        document.querySelectorAll('.cd-qk').forEach(row => {

            row.addEventListener('click', e => {

                const b = e.target.closest('button[data-amt]');

                if (!b)

                    return;

                const input = row.parentElement.querySelector('input[name="amount"]');

                if (!input)

                    return;

                const add = parseFloat(b.dataset.amt) || 0;

                input.value = add === 0 ? '' : ((parseFloat(input.value) || 0) + add).toFixed(2);

                input.dispatchEvent(new Event('input', { bubbles: true }));
                input.focus();

            });

        });

        /* ───────── Live na difference habang tina-type ang counted cash ───────── */
        document.querySelectorAll('.cd-reg').forEach(card => {

            const expected = parseFloat(card.dataset.expected) || 0;
            const input = card.querySelector('input[name="counted_cash"]');
            const box = card.querySelector('[data-diff]');

            if (!input || !box)

                return;

            input.addEventListener('input', () => {

                if (input.value === '') {

                    box.className = 'cd-diff';
                    box.textContent = 'Enter the counted cash to see the difference.';

                    return;

                }

                const diff = Math.round((parseFloat(input.value) - expected) * 100) / 100;

                if (Math.abs(diff) < 0.01) {

                    box.className = 'cd-diff ok';
                    box.textContent = 'Balanced — the count matches the expected cash.';

                } else {

                    box.className = 'cd-diff bad';
                    box.textContent = (diff > 0 ? 'Over by ' : 'Short by ') + peso(Math.abs(diff)) + '. Please explain in the remarks.';

                }

            });

        });

        /* ───────── Side panel: Open a cash drawer ───────── */
        const sheet = document.getElementById('cdSheet'), veil = document.getElementById('cdVeil');

        if (!sheet)

            return;

        // Ilipat sa body para laging nasa ibabaw ng layout (topbar at sidebar)
        document.body.appendChild(veil);
        document.body.appendChild(sheet);

        let trigger = null;

        function setSheet(on) {

            sheet.classList.toggle('open', on);
            veil.classList.toggle('open', on);
            sheet.setAttribute('aria-hidden', on ? 'false' : 'true');
            document.body.classList.toggle('cd-lock', on);

            if (on)

                setTimeout(() => (sheet.querySelector('select, input:not([type=hidden])') || sheet).focus({ preventScroll: true }), 350);

            else if (trigger)

                trigger.focus();

        }

        document.querySelectorAll('[data-open-sheet]').forEach(b => b.addEventListener('click', () => {

            trigger = b;

            setSheet(true);

        }));

        document.getElementById('cdClose').addEventListener('click', () => setSheet(false));

        veil.addEventListener('click', () => setSheet(false));

        document.addEventListener('keydown', e => {

            if (e.key === 'Escape' && sheet.classList.contains('open'))

                setSheet(false);

        });

    })();

</script>
<?php

    layout_end();