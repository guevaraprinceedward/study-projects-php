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

    }

    layout_start('Cash Drawer');

    // Walang lalabas na button o panel kung view-only ang account
    $openForm = form('open', select('Branch', 'branch', my_branches()) . field('Opening cash balance (₱)', 'opening_balance', 'number', 'required min="0" step="0.01" inputmode="decimal"'), 'Open drawer');

    $plusIcon = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg>';
    $regIcon = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="2" y="6" width="20" height="13" rx="2"/><path d="M2 11h20"/><circle cx="12" cy="15" r="1.5"/></svg>';

?>
<style>

/* ══ CASH DRAWER — glass, centered, clean ══ */
body.cd-lock{overflow:hidden}
.topbar{background:rgba(11,11,9,.55);border-bottom-color:rgba(255,255,255,.07);-webkit-backdrop-filter:blur(20px);backdrop-filter:blur(20px)}
.page{width:100%;max-width:1240px;margin-inline:auto}

.cd{--g:rgba(255,255,255,.055);--line:rgba(255,255,255,.10);--shade:0 18px 40px rgba(0,0,0,.28),inset 0 1px 0 rgba(255,255,255,.07);--ease:cubic-bezier(.22,1,.36,1);--cream:#f0ead8;--gold:#c9a84c;--dim:#a6a390;--green:#6aaa52;--red:#e05a5a;display:flex;flex-direction:column;gap:22px;width:100%;max-width:1120px;margin:0 auto}
.cd *,.cd *::before,.cd *::after{box-sizing:border-box}

/* Header */
.cd-head{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap}
.cd-head h2{margin:0;font:700 34px/1.1 'Cormorant Garamond',serif;color:var(--cream);display:block}
.cd-head h2::after{display:none}
.cd-head p{margin-top:4px;font-size:12.5px;color:var(--dim)}
.cd-pill{display:inline-flex;align-items:center;gap:8px;padding:10px 18px;border-radius:22px;border:1px solid rgba(201,168,76,.4);background:rgba(201,168,76,.10);color:#e0c377;font:500 12.5px 'Jost',sans-serif;letter-spacing:.04em;text-decoration:none;cursor:pointer;transition:background .2s,transform .3s var(--ease)}
.cd-pill:hover{background:rgba(201,168,76,.22);transform:translateY(-1px)}
.cd-pill:focus-visible,.cd-x:focus-visible,.cd-tab:focus-visible{outline:2px solid var(--gold);outline-offset:2px}

/* Glass surfaces */
.cd-chip,.cd-card{background:var(--g);border:1px solid var(--line);border-radius:22px;box-shadow:var(--shade);-webkit-backdrop-filter:blur(18px) saturate(140%);backdrop-filter:blur(18px) saturate(140%)}
.cd-summary{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:14px}
.cd-chip{display:flex;align-items:center;gap:14px;padding:16px 18px;transition:transform .25s,border-color .25s}
.cd-chip:hover{transform:translateY(-2px);border-color:rgba(201,168,76,.4)}
.cd-ic{flex:none;width:42px;height:42px;display:grid;place-items:center;border-radius:14px;border:1px solid rgba(201,168,76,.24);background:rgba(201,168,76,.11);color:var(--gold)}
.cd-chip small{display:block;font-size:10px;letter-spacing:.14em;text-transform:uppercase;color:var(--dim)}
.cd-chip b{display:block;margin-top:3px;font:700 26px/1 'Cormorant Garamond',serif;color:var(--cream);font-variant-numeric:lining-nums tabular-nums}
.cd-chip:first-child b{color:var(--gold)}
.cd-main{display:flex;flex-direction:column;gap:20px}

/* Register card */
.cd-card{position:relative;overflow:hidden}
.cd-reg::before{content:'';position:absolute;left:24px;top:0;width:64px;height:2px;border-radius:0 0 2px 2px;background:var(--gold)}
.cd-reg-head{display:flex;align-items:center;gap:14px;padding:20px 24px;border-bottom:1px solid rgba(255,255,255,.08)}
.cd-avatar{flex:none;width:46px;height:46px;display:grid;place-items:center;border-radius:50%;border:1px solid rgba(201,168,76,.4);background:rgba(201,168,76,.09);font:700 20px 'Cormorant Garamond',serif;color:var(--gold)}
.cd-reg-title{min-width:0;flex:1}
.cd-reg-title b{display:block;font-size:15px;font-weight:500;color:var(--cream);overflow-wrap:anywhere}
.cd-reg-title small{display:block;margin-top:2px;font-size:11.5px;color:var(--dim)}
.cd-live{display:inline-flex;align-items:center;gap:8px;padding:5px 13px;border-radius:20px;font-size:10px;font-weight:600;letter-spacing:.14em;text-transform:uppercase;color:var(--green);border:1px solid rgba(106,170,82,.3);background:rgba(106,170,82,.08)}
.cd-live::before{content:'';width:6px;height:6px;border-radius:50%;background:var(--green);animation:cdPulse 1.8s ease-in-out infinite}
@keyframes cdPulse{50%{opacity:.3;transform:scale(.7)}}

.cd-reg-body{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr)}
.cd-reg-left{display:flex;flex-direction:column;justify-content:center;min-width:0;padding:10px 0}
.cd-hero{padding:22px 28px 6px;text-align:center}
.cd-hero small{font-size:10.5px;letter-spacing:.18em;text-transform:uppercase;color:var(--dim)}
.cd-hero b{display:block;margin-top:6px;font:700 clamp(40px,5vw,56px)/1.05 'Cormorant Garamond',serif;color:var(--gold);text-shadow:0 0 36px rgba(201,168,76,.25);font-variant-numeric:lining-nums tabular-nums;overflow-wrap:anywhere}
.cd-ledger{display:flex;flex-direction:column;padding:10px 28px 22px}
.cd-row{display:flex;align-items:baseline;gap:10px;padding:9px 0;font-size:13.5px;color:var(--dim)}
.cd-row i{flex:1;border-bottom:1px dotted rgba(255,255,255,.16);transform:translateY(-3px)}
.cd-row b{font-weight:500;color:var(--cream);font-variant-numeric:lining-nums tabular-nums}
.cd-row.plus b{color:var(--green)}
.cd-row.minus b{color:var(--red)}
.cd-row.total{margin-top:8px;padding-top:16px;border-top:1px solid rgba(255,255,255,.10);color:var(--cream)}
.cd-row.total b{font-size:16px;color:var(--gold)}

/* Actions panel (nasa kanan ng expected container) */
.cd-reg-right{display:flex;flex-direction:column;gap:16px;min-width:0;padding:24px;border-left:1px solid rgba(255,255,255,.08);background:rgba(0,0,0,.14)}
.cd-ph b{display:block;font:700 20px 'Cormorant Garamond',serif;color:var(--cream)}
.cd-ph small{display:block;margin-top:3px;font-size:12px;line-height:1.5;color:var(--dim)}
.cd-tabs{display:flex;gap:2px;padding:4px;border:1px solid rgba(255,255,255,.08);border-radius:26px;background:rgba(255,255,255,.04)}
.cd-tab{flex:1;padding:9px 10px;border-radius:22px;border:1px solid transparent;background:transparent;font:500 12.5px 'Jost',sans-serif;color:var(--dim);cursor:pointer;transition:background .2s,color .2s}
.cd-tab:hover:not(.on){color:#e8e4d8}
.cd-tab.on{background:rgba(201,168,76,.2);border-color:rgba(201,168,76,.5);color:#e0c377}
.cd-pane{display:none}
.cd-pane.on{display:block;animation:cdIn .4s var(--ease)}
@keyframes cdIn{from{opacity:0;transform:translateY(6px)}}
.cd-diff{margin-bottom:14px;padding:12px 14px;border-radius:12px;border:1px solid rgba(255,255,255,.08);background:rgba(255,255,255,.03);font-size:12.5px;color:var(--dim);transition:all .25s}
.cd-diff.ok{color:var(--green);border-color:rgba(106,170,82,.35);background:rgba(106,170,82,.08)}
.cd-diff.bad{color:var(--red);border-color:rgba(192,57,43,.4);background:rgba(192,57,43,.08)}
.cd-note{padding:14px;border-radius:12px;border:1px dashed rgba(255,255,255,.14);font-size:12.5px;line-height:1.5;color:var(--dim);text-align:center}

/* Forms (naka-ayos at pantay ang lapad) */
.cd form.grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;align-items:start}
.cd form.grid>*{min-width:0}
.cd .grid .wide,.cd .grid .field:last-of-type{grid-column:1/-1}
.cd-pane[data-pane=close] form.grid,.cd-sheet form.grid{grid-template-columns:minmax(0,1fr)}
.cd label.field{display:flex;flex-direction:column;gap:6px;margin:0;width:100%}
.cd .field>span{font-size:10.5px;letter-spacing:.12em;text-transform:uppercase;color:var(--dim)}
.cd input:not([type=hidden]),.cd select,.cd textarea{width:100%;min-height:46px;padding:11px 14px;background:rgba(255,255,255,.04);border:1px solid rgba(255,255,255,.10);border-radius:12px;font:inherit;font-size:13.5px;color:#e8e4d8;outline:none;color-scheme:dark;transition:border-color .2s,background .2s,box-shadow .2s}
.cd input:focus,.cd select:focus,.cd textarea:focus{border-color:rgba(201,168,76,.55);background:rgba(201,168,76,.05);box-shadow:0 0 0 3px rgba(201,168,76,.12)}
.cd select option{background:#1a1a16;color:var(--cream)}
.cd textarea{min-height:92px;resize:vertical}
.cd .grid .btn{width:100%;min-height:46px;border-radius:12px;background:var(--gold);border-color:var(--gold);color:#17130a;font:600 12.5px 'Jost',sans-serif;letter-spacing:.08em;text-transform:uppercase;transition:filter .2s,transform .2s}
.cd .grid .btn:hover{filter:brightness(1.12);color:#17130a;transform:translateY(-1px)}

/* Timeline */
.cd-tl-wrap{border-top:1px solid rgba(255,255,255,.08);padding:18px 24px 10px}
.cd-tl-hd{display:flex;align-items:center;gap:10px;font-size:10.5px;letter-spacing:.16em;text-transform:uppercase;color:var(--dim)}
.cd-tl-hd span{padding:1px 9px;border-radius:20px;border:1px solid var(--line);letter-spacing:0}
.cd-tl{list-style:none;margin:6px 0 0;padding:0}
.cd-tl li{display:grid;grid-template-columns:34px minmax(0,1fr) auto;align-items:center;gap:12px;padding:12px 0;border-bottom:1px solid rgba(255,255,255,.06)}
.cd-tl li:last-child{border-bottom:0}
.cd-dot{width:34px;height:34px;display:grid;place-items:center;border-radius:50%;font:700 16px 'Jost',sans-serif}
.cd-dot.in{color:var(--green);background:rgba(106,170,82,.12);border:1px solid rgba(106,170,82,.3)}
.cd-dot.out{color:var(--red);background:rgba(192,57,43,.12);border:1px solid rgba(192,57,43,.3)}
.cd-tl b{display:block;font-size:13px;font-weight:500;color:var(--cream);overflow-wrap:anywhere}
.cd-tl small{display:block;margin-top:2px;font-size:11px;color:var(--dim)}
.cd-tl .amt{font:700 18px 'Cormorant Garamond',serif;white-space:nowrap}
.cd-tl .amt.in{color:var(--green)}.cd-tl .amt.out{color:var(--red)}
.cd-tl-empty{padding:10px 0 14px;font-size:12.5px;color:var(--dim)}

/* Empty / error */
.cd-empty{display:flex;flex-direction:column;align-items:center;gap:12px;padding:56px 24px;text-align:center}
.cd-empty .cd-ic{width:60px;height:60px;border-radius:50%}
.cd-empty b{font:700 24px 'Cormorant Garamond',serif;color:var(--cream)}
.cd-empty p{max-width:340px;font-size:13px;line-height:1.6;color:var(--dim)}
.cd-err{padding:12px 16px;border-radius:14px;border:1px solid rgba(192,57,43,.45);background:rgba(192,57,43,.10);font-size:13px;color:var(--red)}

/* Slide-in panel: Open a cash drawer */
.cd-veil{position:fixed;inset:0;z-index:290;background:rgba(0,0,0,.55);-webkit-backdrop-filter:blur(4px);backdrop-filter:blur(4px);opacity:0;visibility:hidden;transition:opacity .35s,visibility 0s linear .35s}
.cd-veil.open{opacity:1;visibility:visible;transition:opacity .35s,visibility 0s}
.cd-sheet{position:fixed;top:0;right:0;bottom:0;z-index:300;width:min(440px,100vw);display:flex;flex-direction:column;gap:22px;padding:26px 26px 30px;overflow-y:auto;background:rgba(20,20,16,.74);border-left:1px solid rgba(255,255,255,.12);box-shadow:-30px 0 70px rgba(0,0,0,.5),inset 1px 0 0 rgba(255,255,255,.06);-webkit-backdrop-filter:blur(26px) saturate(140%);backdrop-filter:blur(26px) saturate(140%);transform:translateX(105%);visibility:hidden;transition:transform .5s var(--ease),visibility 0s linear .5s}
.cd-sheet.open{transform:none;visibility:visible;transition:transform .5s var(--ease),visibility 0s}
.cd-sheet-hd{display:flex;align-items:flex-start;gap:14px}
.cd-sheet-hd div{flex:1;min-width:0}
.cd-sheet-hd b{display:block;font:700 26px/1.15 'Cormorant Garamond',serif;color:var(--cream)}
.cd-sheet-hd small{display:block;margin-top:4px;font-size:12.5px;line-height:1.5;color:var(--dim)}
.cd-x{flex:none;width:36px;height:36px;border-radius:50%;border:1px solid var(--line);background:rgba(255,255,255,.04);color:var(--dim);font-size:14px;cursor:pointer;transition:color .2s,border-color .2s}
.cd-x:hover{color:var(--cream);border-color:rgba(201,168,76,.5)}

/* Responsive */
@media(max-width:900px){
    .cd-reg-body{grid-template-columns:minmax(0,1fr)}
    .cd-reg-right{border-left:0;border-top:1px solid rgba(255,255,255,.08)}
}
@media(max-width:600px){
    .cd{gap:16px}
    .cd-head h2{font-size:28px}
    .cd-reg-head{flex-wrap:wrap;padding:16px}
    .cd-live{display:none}
    .cd-reg-head .cd-pill{width:100%;justify-content:center}
    .cd-hero,.cd-ledger{padding-left:16px;padding-right:16px}
    .cd-reg-right{padding:18px 16px}
    .cd-tl-wrap{padding:16px 16px 6px}
    .cd form.grid{grid-template-columns:minmax(0,1fr)}
    .cd input:not([type=hidden]),.cd select,.cd textarea{font-size:16px}
    .cd-sheet{padding:20px 18px 26px}
}
@media(prefers-reduced-motion:reduce){.cd *,.cd *::before,.cd *::after{animation-duration:.01ms!important;transition-duration:.01ms!important}}


/* Cash animation */
.cd-fx{position:fixed;inset:0;z-index:400;pointer-events:none;overflow:hidden}
.cd-coin,.cd-bill{position:absolute;display:grid;place-items:center;font:700 12px 'Jost',sans-serif;border:1px solid rgba(255,255,255,.35);box-shadow:0 8px 18px rgba(0,0,0,.35);will-change:transform,opacity}
.cd-coin{width:24px;height:24px;border-radius:50%;background:rgba(201,168,76,.95);color:#17130a}
.cd-bill{width:38px;height:22px;border-radius:5px;background:rgba(106,170,82,.95);color:#0d1a08}
.cd button:active,.cd .cd-pill:active{transform:scale(.97)}

/* Cash mix bar */
.cd-mix{display:flex;height:8px;margin:16px 28px 0;border-radius:8px;overflow:hidden;background:rgba(255,255,255,.07)}
.cd-mix i{display:block;height:100%;transition:width .8s var(--ease)}
.cd-mix .o,.cd-key .o::before{background:#8a6f2e}.cd-mix .s,.cd-key .s::before{background:var(--green)}.cd-mix .i,.cd-key .i::before{background:#60a5fa}
.cd-key{display:flex;flex-wrap:wrap;gap:6px 16px;margin:10px 28px 0;font-size:11px;color:var(--dim)}
.cd-key span::before{content:'';display:inline-block;width:8px;height:8px;margin-right:6px;border-radius:50%}

/* Sheet extras */
.cd-quick{display:flex;flex-wrap:wrap;gap:8px}
.cd-qa{padding:7px 14px;border-radius:20px;border:1px solid var(--line);background:rgba(255,255,255,.04);color:var(--dim);font:500 12px 'Jost',sans-serif;cursor:pointer;transition:border-color .2s,color .2s,background .2s}
.cd-qa:hover{border-color:rgba(201,168,76,.5);color:#e0c377;background:rgba(201,168,76,.08)}
.cd-sheet-ft{margin-top:auto;padding-top:16px;border-top:1px solid rgba(255,255,255,.08);font-size:11.5px;line-height:1.5;color:var(--dim);text-align:center}
@media(max-width:600px){.cd-mix,.cd-key{margin-left:16px;margin-right:16px}}

</style>

<div class="cd">

    <div class="cd-head">
        <div>
            <h2>Cash Drawer</h2>
            <p>Open, count and reconcile the register of each branch.</p>
        </div>
        <a class="cd-pill" href="admin-cash-reports.php">Cash reports &amp; discrepancies →</a>
    </div>

    <div class="cd-summary">
        <div class="cd-chip"><span class="cd-ic"><?= $regIcon ?></span><div><small>Open drawers</small><b><?= count($drawers) ?></b></div></div>
        <div class="cd-chip"><span class="cd-ic"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg></span><div><small>Expected in drawers</small><b><?= e(peso($totalExpected)) ?></b></div></div>
        <div class="cd-chip"><span class="cd-ic"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 0 1-8 0"/></svg></span><div><small>Cash sales since opening</small><b><?= e(peso($totalSales)) ?></b></div></div>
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

        <?php foreach ($drawers as $i => $d):

            $s = $d['s'];
            $m = $d['m'];
            $branchName = BRANCHES[$s['branch']] ?? ucfirst((string)$s['branch']);
            $gross = max(0.01, (float)$s['opening'] + $m['sales'] + $m['in']);
            $pct = fn($v) => round(max(0, (float)$v) / $gross * 100, 2);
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
                <?php if ($i === 0 && $openForm !== ''): ?><button type="button" class="cd-pill" data-open-sheet><?= $plusIcon ?> Open a cash drawer</button><?php endif; ?>
            </div>

            <div class="cd-reg-body">

                <div class="cd-reg-left">
                    <div class="cd-hero"><small>Expected in drawer</small><b><?= e(peso($m['expected'])) ?></b></div>
                    <div class="cd-mix" aria-hidden="true"><i class="o" style="width:<?= $pct($s['opening']) ?>%"></i><i class="s" style="width:<?= $pct($m['sales']) ?>%"></i><i class="i" style="width:<?= $pct($m['in']) ?>%"></i></div>
                    <div class="cd-key"><span class="o">Opening</span><span class="s">Cash sales</span><span class="i">Cash in</span></div>
                    <div class="cd-ledger">
                        <div class="cd-row"><span>Opening balance</span><i></i><b><?= e(peso($s['opening'])) ?></b></div>
                        <div class="cd-row plus"><span>+ Cash sales</span><i></i><b><?= e(peso($m['sales'])) ?></b></div>
                        <div class="cd-row plus"><span>+ Other cash in</span><i></i><b><?= e(peso($m['in'])) ?></b></div>
                        <div class="cd-row minus"><span>− Withdrawals</span><i></i><b><?= e(peso($m['out'])) ?></b></div>
                        <div class="cd-row total"><span>Expected in drawer</span><i></i><b><?= e(peso($m['expected'])) ?></b></div>
                    </div>
                </div>

                <div class="cd-reg-right">
                    <?php if ($d['canAct']): ?>

                        <div class="cd-ph"><b>Cash actions</b><small>Record money moving in or out, or count the drawer to close it.</small></div>

                        <div class="cd-tabs" role="tablist">
                            <button type="button" class="cd-tab on" role="tab" data-pane="move">Record cash<?= $ME['manager'] ? ' in / out' : ' in' ?></button>
                            <button type="button" class="cd-tab" role="tab" data-pane="close">Count &amp; close</button>
                        </div>

                        <div class="cd-pane on" data-pane="move">
                            <?= form('move', select('Type', 'type', $types) . field('Amount (₱)', 'amount', 'number', 'required min="0.01" step="0.01" inputmode="decimal"') . field('Reason', 'reason', 'text', 'required maxlength="255"'), 'Record', ['id' => $s['id']]) ?>
                        </div>

                        <div class="cd-pane" data-pane="close">
                            <div class="cd-diff" data-diff>Enter the counted cash to see the difference.</div>
                            <?= form('close', field('Actual cash counted (₱)', 'counted_cash', 'number', 'required min="0" step="0.01" inputmode="decimal"') . field('Remarks (required if over or short)', 'remarks', 'textarea', ''), 'Close drawer', ['id' => $s['id']], 'data-confirm="Close this drawer? You cannot reopen it."') ?>
                        </div>

                    <?php else: ?>

                        <div class="cd-ph"><b>Cash actions</b></div>
                        <div class="cd-note">View only — this drawer belongs to another cashier.</div>

                    <?php endif; ?>
                </div>

            </div>

            <div class="cd-tl-wrap">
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
    <!-- Slide-in panel -->
    <div class="cd-veil" id="cdVeil"></div>
    <aside class="cd-sheet" id="cdSheet" role="dialog" aria-modal="true" aria-labelledby="cdSheetTitle" aria-hidden="true">
        <div class="cd-sheet-hd">
            <span class="cd-ic"><?= $regIcon ?></span>
            <div><b id="cdSheetTitle">Open a cash drawer</b><small>One open drawer per branch. Enter the cash you are starting with.</small></div>
            <button type="button" class="cd-x" id="cdClose" aria-label="Close panel">&#10005;</button>
        </div>
        <?= $openForm ?>
        <p class="cd-sheet-ft">Your opening balance is recorded with your name and the time you open the drawer.</p>
    </aside>
    <?php endif; ?>

</div>

<script>

    (function () {

        const peso = n => n.toLocaleString('en-PH', { style: 'currency', currency: 'PHP' });

        // Tabs: Record cash / Count & close
        document.querySelectorAll('.cd-tabs').forEach(bar => {

            bar.addEventListener('click', e => {

                const tab = e.target.closest('.cd-tab');

                if (!tab)

                    return;

                const box = bar.closest('.cd-reg-right');

                box.querySelectorAll('.cd-tab').forEach(t => t.classList.toggle('on', t === tab));
                box.querySelectorAll('.cd-pane').forEach(p => p.classList.toggle('on', p.dataset.pane === tab.dataset.pane));

            });

        });

        // Live na difference habang tina-type ang counted cash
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

        // Cash animation sa bawat button
        const reduce = matchMedia('(prefers-reduced-motion: reduce)').matches;
        const layer = document.createElement('div');

        layer.className = 'cd-fx';
        document.body.append(layer);

        function burst(x, y) {

            if (reduce)

                return;

            for (let i = 0; i < 9; i++) {

                const el = document.createElement('span');
                const dx = (Math.random() - .5) * 170, rise = 90 + Math.random() * 90, rot = (Math.random() - .5) * 160;

                el.className = i % 3 === 0 ? 'cd-bill' : 'cd-coin';
                el.textContent = '₱';
                el.style.left = x + 'px';
                el.style.top = y + 'px';
                layer.append(el);

                el.animate([

                    { transform: 'translate(-50%,-50%) scale(.3) rotate(0deg)', opacity: 0 },
                    { transform: `translate(calc(-50% + ${dx * .4}px),calc(-50% - ${rise * .45}px)) scale(1) rotate(${rot * .5}deg)`, opacity: 1, offset: .25 },
                    { transform: `translate(calc(-50% + ${dx}px),calc(-50% - ${rise}px)) scale(.85) rotate(${rot}deg)`, opacity: 0 }

                ], { duration: 900 + Math.random() * 350, delay: i * 35, easing: 'cubic-bezier(.22,1,.36,1)', fill: 'both' }).onfinish = () => el.remove();

            }

        }

        document.addEventListener('click', e => {

            const b = e.target.closest('.cd button, .cd a.cd-pill');

            if (!b || b.disabled)

                return;

            const r = b.getBoundingClientRect();
            const x = e.clientX || r.left + r.width / 2, y = e.clientY || r.top + r.height / 2;

            burst(x, y);

            // Hintayin saglit ang animation bago i-submit ang valid na form
            const f = b.form;

            if (!reduce && b.type === 'submit' && f && !f.dataset.cdGo && !f.dataset.confirm && f.checkValidity()) {

                e.preventDefault();
                f.dataset.cdGo = '1';
                setTimeout(() => f.requestSubmit(), 520);

            }

        });

        // Slide-in panel para sa Open a cash drawer
        const sheet = document.getElementById('cdSheet'), veil = document.getElementById('cdVeil');

        if (!sheet)

            return;

        let trigger = null;

        // Mabilisang amount sa opening balance
        const opening = sheet.querySelector('input[name="opening_balance"]');

        if (opening) {

            const quick = document.createElement('div');

            quick.className = 'cd-quick';
            quick.innerHTML = [500, 1000, 2000, 5000].map(v => `<button type="button" class="cd-qa" data-amt="${v}">₱${v.toLocaleString('en-PH')}</button>`).join('');
            opening.closest('label').after(quick);
            quick.addEventListener('click', e => {

                const q = e.target.closest('.cd-qa');

                if (q) {

                    opening.value = q.dataset.amt;
                    opening.focus();

                }

            });

        }


        function setSheet(on) {

            sheet.classList.toggle('open', on);
            veil.classList.toggle('open', on);
            sheet.setAttribute('aria-hidden', on ? 'false' : 'true');
            document.body.classList.toggle('cd-lock', on);

            if (on)

                requestAnimationFrame(() => (sheet.querySelector('select, input:not([type=hidden])') || sheet).focus());

            else if (trigger)

                trigger.focus();

        }

        document.querySelectorAll('[data-open-sheet]').forEach(b => b.addEventListener('click', () => { trigger = b; setSheet(true); }));
        document.getElementById('cdClose').addEventListener('click', () => setSheet(false));
        veil.addEventListener('click', () => setSheet(false));
        document.addEventListener('keydown', e => { if (e.key === 'Escape' && sheet.classList.contains('open')) setSheet(false); });

    })();

</script>
<?php

    layout_end();