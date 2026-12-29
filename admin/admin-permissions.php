<?php

    require_once __DIR__ . '/feat-core.php';

    if ($ME['role'] !== 'owner') { 
        
        header('Location: admin-dashboard.php'); 
        
        exit; 
        
    }

    handle( [

        'decide' => function () use ($ME) {

            $r = one('SELECT * FROM ft_access WHERE id = ?', [in_int('id')]);
            
            if (!$r || !isset(GATED[$r['feature']])) 
                
                throw new UserError('Request not found.');
            
            $d = in_choice('decision', ['approved' => 1, 'rejected' => 1]);
            
            run(
                
                ' UPDATE ft_access 
                  SET status = ?, decided_by = ? 
                  WHERE id = ?', [$d, $ME['name'], (int)$r['id']]
                  
            )
            ;
            [$label, $page] = GATED[$r['feature']];
            
            $who = all(
                
                ' SELECT id FROM ft_people 
                  WHERE admin_id = ? 
                  LIMIT 1', [(int)$r['admin_id']]
                  
            );

            notify(array_column($who, 'id'), $d === 'approved' ? "The Owner approved your access to $label" : "Your access to $label is not approved", $page);
            
            return $d === 'approved' ? 'Access approved.' : 'Access not allowed.';

        },

        'grant' => function () use ($ME) {

            $aid = in_int('staff');
            
            if (!one("SELECT id FROM ft_people WHERE admin_id = ? AND role = 'staff'", [$aid])) 
                
                throw new UserError('Choose a staff account.');

            $f = in_choice('feature', GATED);
            $old = one('SELECT id FROM ft_access WHERE admin_id = ? AND feature = ?', [$aid, $f]);
            
            if ($old) 
                
                run("UPDATE ft_access SET status = 'approved', decided_by = ? WHERE id = ?", [$ME['name'], (int)$old['id']]);

            else insert('ft_access', [
                
                'admin_id' => $aid, 
                'feature' => $f, 
                'status' => 'approved', 
                'reason' => 'Granted by Owner', 
                'decided_by' => $ME['name']
                
            ]
            
            );

            [$label, $page] = GATED[$f];
            
            $who = all('SELECT id FROM ft_people WHERE admin_id = ? LIMIT 1', [$aid]);
            
            notify(array_column($who, 'id'), "The Owner approved your access to $label", $page);
            
            return 'Access granted.';

        },

    ]
    
    );

    /* ── Datos para sa itsura (walang binabago sa database) ── */

    $accounts = ['' => '— Select —'];
    $people = [];                               // admin_id => [name, branch, staff?]

    foreach (all("SELECT * FROM ft_people WHERE role = 'staff' AND admin_id IS NOT NULL ORDER BY full_name") as $s) {

        $accounts[$s['admin_id']] = person_label($s);
        $aid = (int)$s['admin_id'];

        if (!isset($people[$aid]) || $people[$aid]['branch'] === '')

            $people[$aid] = ['name' => (string)$s['full_name'], 'branch' => (string)($s['branch'] ?? ''), 'staff' => true];

    }

    $features = array_map(fn($g) => $g[0], GATED);

    $list = all("SELECT * FROM ft_access ORDER BY CASE status WHEN 'pending' THEN 0 ELSE 1 END, created_at DESC");

    $text = ['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Not allowed', 'none' => 'No access'];

    $cur = [];                                  // [admin_id][feature] => kasalukuyang record
    $count = ['pending' => 0, 'approved' => 0, 'rejected' => 0];

    foreach ($list as $r) {

        $aid = (int)$r['admin_id'];

        if (!isset($people[$aid])) {

            $who = one("SELECT * FROM ft_people WHERE admin_id = ? ORDER BY CASE WHEN branch = '' THEN 1 ELSE 0 END LIMIT 1", [$aid]);
            $people[$aid] = ['name' => (string)($who['full_name'] ?? 'Deleted account'), 'branch' => (string)($who['branch'] ?? ''), 'staff' => false];

        }

        $cur[$aid][$r['feature']] ??= $r;

        if (isset($count[$r['status']])) $count[$r['status']]++;

    }

    $pending = array_values(array_filter($list, fn($r) => $r['status'] === 'pending'));

    $initials = function (string $n): string {

        $w = preg_split('/[\s_.]+/', $n, -1, PREG_SPLIT_NO_EMPTY);
        $cut = fn($s) => function_exists('mb_substr') ? mb_strtoupper(mb_substr($s, 0, 1)) : strtoupper(substr($s, 0, 1));

        return implode('', array_map($cut, array_slice($w, 0, 2))) ?: '?';

    };

    $avatar = fn(int $aid) => '<span class="ax-av c' . ($aid % 6) . '">' . e($initials($people[$aid]['name'])) . '</span>';

    /* mga button: kapareho ng dating patakaran (Approve / Reject / Remove access) */
    $actions = function (array $r): string {

        if (!isset(GATED[$r['feature']])) return '';

        $act = '';

        if ($r['status'] !== 'approved') 
            
            $act .= btn('decide', ['id' => $r['id'], 'decision' => 'approved'], 'Approve', 'primary');

        if ($r['status'] !== 'rejected') 
            
            $act .= btn('decide', ['id' => $r['id'], 'decision' => 'rejected'], $r['status'] === 'approved' ? 'Remove access' : 'Reject', 'danger', $r['status'] === 'approved' ? 'Remove this access?' : '');

        return $act;

    };

    $mark = ['approved' => '✓', 'pending' => '…', 'rejected' => '✕', 'none' => '+'];
    $modals = '';

    layout_start('Access Requests');
?>
<style>

    /* ══════════════════════════════════════════════════════════════════
       ACCESS REQUESTS — request tickets + permission matrix.
       Glass at solid na kulay lang, walang gradient.
       ══════════════════════════════════════════════════════════════════ */
    .ax, .axm {
        --ink:#f0ead8; --mut:#a6a390; --au:#c9a84c; --au2:#e0c377;
        --ok:#7cbc64; --wait:#e0952f; --no:#e86a6a;
        --ln:rgba(255,255,255,.13); --ln2:rgba(255,255,255,.08);
        --ease:cubic-bezier(.22,1,.36,1);
        font-family:'Jost',sans-serif; color:var(--ink)
    }
    .ax { position:relative; display:flex; flex-direction:column; gap:16px; width:100%; max-width:1240px; margin:0 auto }
    .ax *,.ax *::before,.ax *::after,.axm *,.axm *::before,.axm *::after { box-sizing:border-box }
    .ax [hidden],.axm[hidden] { display:none !important }
    .ax::before,.ax::after { content:''; position:absolute; z-index:-1; width:340px; height:340px; border-radius:50%; filter:blur(100px); pointer-events:none }
    .ax::before { top:0; right:0; background:rgba(201,168,76,.17) }
    .ax::after { bottom:0; left:0; background:rgba(124,188,100,.11) }

    .ax-glass {
        min-width:0;
        background:rgba(255,255,255,.052);
        border:1px solid var(--ln);
        border-radius:24px;
        box-shadow:0 24px 60px rgba(0,0,0,.34),inset 0 1px 0 rgba(255,255,255,.14);
        -webkit-backdrop-filter:blur(28px) saturate(170%);
        backdrop-filter:blur(28px) saturate(170%)
    }

    .ax h2,.ax h3,.axm h3 { margin:0; font-family:'Cormorant Garamond',serif; font-weight:700; color:var(--ink); text-transform:none; letter-spacing:0 }

    .ax .b,.axm .b { display:inline-flex; align-items:center; justify-content:center; gap:6px; width:auto; min-height:36px; margin:0; padding:0 15px; border-radius:11px; border:1px solid var(--ln); background:rgba(255,255,255,.05); color:var(--ink); font:500 12.5px 'Jost',sans-serif; text-transform:none; letter-spacing:0; white-space:nowrap; cursor:pointer }
    .ax .b:hover,.axm .b:hover { border-color:var(--au); background:rgba(201,168,76,.15) }
    .ax .b.au,.axm .b.au { background:var(--au); border-color:var(--au); color:#17130a; font-weight:600 }
    .ax :focus-visible,.axm :focus-visible { outline:2px solid var(--au); outline-offset:2px }

    /* mga button na galing sa btn() at form() */
    .ax form,.axm form { display:flex !important; flex-direction:row; align-items:center; margin:0 !important; padding:0; gap:0; background:none; border:0 }
    .ax .btn,.axm .btn { display:inline-flex !important; align-items:center; justify-content:center; width:100% !important; min-height:36px; margin:0 !important; padding:0 14px !important; border-radius:11px !important; border:1px solid var(--ln) !important; background:rgba(255,255,255,.06) !important; color:var(--ink) !important; font:500 12.5px 'Jost',sans-serif !important; text-transform:none !important; letter-spacing:0 !important; white-space:nowrap; cursor:pointer }
    .ax .btn.primary,.axm .btn.primary { background:var(--au) !important; border-color:var(--au) !important; color:#17130a !important; font-weight:600 !important }
    .ax .btn.danger,.axm .btn.danger { border-color:rgba(232,106,106,.55) !important; background:rgba(232,106,106,.12) !important; color:#ffb4b4 !important }
    .ax .btn:hover,.axm .btn:hover { filter:brightness(1.14) }
    .ax-acts { display:flex; gap:8px }
    .ax-acts > * { flex:1 }
    .ax-acts:empty { display:none }

    .ax-av { flex:none; display:inline-flex; align-items:center; justify-content:center; width:34px; height:34px; border-radius:12px; border:1px solid var(--c); color:var(--c); background:rgba(0,0,0,.26); font-size:11.5px; font-weight:600 }
    .c0 { --c:#c9a84c } .c1 { --c:#7cbc64 } .c2 { --c:#6fa8d6 } .c3 { --c:#e0952f } .c4 { --c:#b79ae0 } .c5 { --c:#5fc2b0 }
    .s-approved { --s:var(--ok) } .s-pending { --s:var(--wait) } .s-rejected { --s:var(--no) } .s-none { --s:var(--mut) }
    .ax-pill { display:inline-block; padding:2px 11px; border-radius:20px; border:1px solid var(--s); color:var(--s); font-size:10.5px; font-weight:600; white-space:nowrap }

    /* ── Header ── */
    .ax-head { display:flex; flex-wrap:wrap; align-items:center; gap:12px 26px; padding:14px 20px }
    .ax-head h2 { font-size:30px; line-height:1.05 }
    .ax-head p { margin:2px 0 0; font-size:12px; color:var(--mut) }
    .ax-nums { display:flex; flex-wrap:wrap; gap:8px }
    .ax-num { display:flex; align-items:center; gap:10px; padding:6px 16px; border-radius:14px; border:1px solid var(--ln2); background:rgba(0,0,0,.22) }
    .ax-num b { font:700 26px 'Cormorant Garamond',serif; color:var(--s,var(--ink)); font-variant-numeric:lining-nums }
    .ax-num span { font-size:10px; letter-spacing:.14em; text-transform:uppercase; color:var(--mut) }
    .ax-head > .b { margin-left:auto }

    /* ── Pending tickets ── */
    .ax-queue { display:flex; gap:12px; overflow-x:auto; padding:2px 0 4px; scroll-snap-type:x mandatory; scrollbar-width:thin }
    .ax-ticket { flex:0 0 min(330px,86%); display:flex; flex-direction:column; gap:9px; padding:13px 15px; scroll-snap-align:start; border-radius:20px; border:1px solid rgba(224,149,47,.4); background:rgba(224,149,47,.075); box-shadow:inset 0 1px 0 rgba(255,255,255,.12); -webkit-backdrop-filter:blur(24px); backdrop-filter:blur(24px) }
    .ax-who { display:flex; align-items:center; gap:10px; min-width:0 }
    .ax-who > div { flex:1; min-width:0 }
    .ax-who strong { display:block; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; font-size:13.5px; font-weight:500 }
    .ax-who small { display:block; font-size:10.5px; color:var(--mut) }
    .ax-want { font:700 19px/1.15 'Cormorant Garamond',serif }
    .ax-why { flex:1; margin:0; font-size:12px; line-height:1.45; color:var(--mut); display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; overflow-wrap:anywhere }
    .ax-clear { display:flex; align-items:center; gap:12px; padding:13px 20px; font-size:12.5px; color:var(--mut) }
    .ax-clear i { display:inline-flex; align-items:center; justify-content:center; width:30px; height:30px; border-radius:50%; border:1px solid var(--ok); color:var(--ok); font-style:normal }
    .ax-clear b { color:var(--ink); font:700 19px 'Cormorant Garamond',serif }

    /* ── Matrix / history ── */
    .ax-board { display:flex; flex-direction:column; min-height:0; height:560px; overflow:hidden }
    .ax-tools { display:flex; flex-wrap:wrap; align-items:center; gap:10px; padding:12px 16px; border-bottom:1px solid var(--ln2) }
    .ax-seg { display:flex; gap:3px; padding:3px; border-radius:13px; border:1px solid var(--ln2); background:rgba(0,0,0,.26) }
    .ax .ax-seg button { width:auto; min-height:30px; margin:0; padding:0 13px; border:0; border-radius:10px; background:none; color:var(--mut); font:500 12px 'Jost',sans-serif; text-transform:none; letter-spacing:0; cursor:pointer }
    .ax .ax-seg button[aria-pressed=true] { background:rgba(201,168,76,.22); color:var(--au2) }
    .ax input[type=search] { flex:1; width:auto; min-width:150px; height:36px; margin:0; padding:0 12px; border-radius:11px; border:1px solid var(--ln); background:rgba(0,0,0,.28); color:var(--ink); font:400 12.5px 'Jost',sans-serif }
    .ax-scroll { flex:1; min-height:0; overflow:auto; scrollbar-width:thin; scrollbar-color:rgba(201,168,76,.35) transparent }

    .ax table.ax-mx { width:100%; margin:0; border-collapse:separate; border-spacing:0; background:none; border:0 }
    .ax .ax-mx th,.ax .ax-mx td { padding:7px 6px; border:0; border-bottom:1px solid var(--ln2); background:none; text-align:center; vertical-align:middle; color:var(--ink); text-transform:none; letter-spacing:0 }
    .ax .ax-mx thead th { position:sticky; top:0; z-index:2; min-width:96px; padding:10px 8px; background:#1b1a14; font-size:11px; font-weight:500; line-height:1.3; color:var(--au2) }
    .ax .ax-mx thead th small { display:block; margin-top:2px; font-size:10px; font-weight:400; color:var(--mut) }
    .ax .ax-mx tr > :first-child { position:sticky; left:0; z-index:1; width:240px; min-width:200px; padding-left:18px; text-align:left; background:#191812; border-right:1px solid var(--ln2) }
    .ax .ax-mx thead tr > :first-child { z-index:3; background:#1b1a14 }
    .ax .ax-mx tbody tr:hover td { background:rgba(255,255,255,.035) }

    .ax .ax-cell { display:inline-flex; align-items:center; justify-content:center; width:44px; height:34px; margin:0; padding:0; border-radius:11px; border:1px solid var(--s); background:rgba(0,0,0,.22); color:var(--s); font:700 14px 'Jost',sans-serif; cursor:pointer; transition:transform .25s var(--ease),box-shadow .25s }
    .ax .ax-cell:hover { transform:translateY(-2px); box-shadow:0 8px 18px rgba(0,0,0,.4) }
    .ax .ax-cell.s-approved { background:var(--ok); border-color:var(--ok); color:#0f1a0b }
    .ax .ax-cell.s-pending { background:rgba(224,149,47,.24) }
    .ax .ax-cell.s-rejected { background:rgba(232,106,106,.14) }
    .ax .ax-cell.s-none { border-style:dashed; border-color:var(--ln); color:rgba(255,255,255,.28) }
    .ax .ax-cell.s-none:hover { border-color:var(--au); color:var(--au2) }
    .ax-dash { color:rgba(255,255,255,.2) }
    .ax-ptxt { display:none }

    .ax-hist { display:grid; grid-template-columns:minmax(0,1.2fr) minmax(0,1.5fr) 110px 100px 220px; align-items:center; gap:14px; padding:11px 18px; border-bottom:1px solid var(--ln2); font-size:12.5px }
    .ax-hist:hover { background:rgba(255,255,255,.035) }
    .ax-hist > div { min-width:0; overflow-wrap:anywhere }
    .ax-hist small { display:block; font-size:11px; color:var(--mut) }

    .ax-foot { display:flex; flex-wrap:wrap; justify-content:space-between; gap:8px; padding:10px 18px; border-top:1px solid var(--ln2); font-size:11.5px; color:var(--mut) }
    .ax-key { display:flex; flex-wrap:wrap; gap:14px }
    .ax-key i { display:inline-block; width:9px; height:9px; margin-right:6px; border-radius:3px; background:var(--s) }
    .ax-nil { padding:56px 20px; text-align:center; font-size:12.5px; color:var(--mut) }
    .ax-nil b { display:block; margin-bottom:4px; font:700 25px 'Cormorant Garamond',serif; color:var(--ink) }

    /* ── Modal ── */
    .axm { position:fixed; inset:0; z-index:100000; display:flex; align-items:center; justify-content:center; padding:18px; background:rgba(5,5,4,.66); -webkit-backdrop-filter:blur(8px); backdrop-filter:blur(8px) }
    .axm-box { width:min(430px,100%); max-height:100%; overflow-y:auto; padding:22px; border-radius:26px; border:1px solid rgba(255,255,255,.16); background:rgba(34,33,26,.9); box-shadow:0 40px 90px rgba(0,0,0,.6),inset 0 1px 0 rgba(255,255,255,.15) }
    .axm-hd { display:flex; align-items:center; gap:12px; margin-bottom:14px }
    .axm-hd > div { flex:1; min-width:0 }
    .axm h3 { font-size:25px; line-height:1.15; overflow-wrap:anywhere }
    .axm small { display:block; font-size:12px; color:var(--mut) }
    .axm .b.x { padding:0 12px }
    .axm dl { display:grid; grid-template-columns:96px minmax(0,1fr); gap:9px 12px; margin:0 0 18px; padding:14px 16px; border-radius:16px; border:1px solid var(--ln2); background:rgba(0,0,0,.26); font-size:12.5px }
    .axm dt { color:var(--mut); font-weight:400 }
    .axm dd { margin:0; overflow-wrap:anywhere }
    .axm .ax-acts { display:flex; gap:8px }

    .axm .grid { display:flex !important; flex-direction:column !important; align-items:stretch !important; gap:12px !important }
    .axm .field { display:block; width:100%; margin:0 }
    .axm .field > span { display:block; margin-bottom:5px; font-size:10px; letter-spacing:.16em; text-transform:uppercase; color:var(--mut) }
    .axm select { width:100%; height:40px; margin:0; padding:0 12px; border-radius:12px; border:1px solid var(--ln); background:#14140f; color:var(--ink); font:400 13px 'Jost',sans-serif; text-transform:none; color-scheme:dark }

    /* ── Sakto sa espasyo sa ilalim ng topbar ── */
    .ax.fit > .ax-head,.ax.fit > .ax-queue,.ax.fit > .ax-clear { flex:none }
    .ax.fit > .ax-board { flex:1; height:auto }

    .ax .ax-mx th small,.ax .ax-mx th .ax-who { font-weight:400 }

    /* mababang screen: siksik ang taas para mas maraming row ang kita */
    @media(max-height:820px) and (min-width:901px) {
        .ax.fit { gap:11px }
        .ax.fit .ax-head { padding:9px 18px }
        .ax.fit .ax-head h2 { font-size:25px }
        .ax.fit .ax-ticket { flex-basis:300px; gap:6px; padding:9px 12px }
        .ax.fit .ax-why { display:none }
        .ax.fit .ax-want { font-size:16px }
        .ax.fit .ax-ticket .btn { min-height:30px }
        .ax.fit .ax-tools { padding:8px 14px }
        .ax.fit .ax-mx th,.ax.fit .ax-mx td { padding-top:4px; padding-bottom:4px }
        .ax.fit .ax-mx .ax-cell { height:30px }
        .ax.fit .ax-foot { padding:6px 16px }
    }

    @media(max-width:1100px) {
        .ax-hist { grid-template-columns:minmax(0,1fr) auto }
        .ax-hist > :nth-child(2),.ax-hist > :nth-child(5) { grid-column:1 / -1 }
    }
    @media(max-width:700px) {
        .ax-head > .b { margin-left:0; width:100% }
        .ax .ax-mx tr > :first-child { width:140px; min-width:140px; padding-left:10px }
        .ax .ax-mx tr > :first-child .ax-av { display:none }
    }
    @media(prefers-reduced-motion:reduce) { .ax * { transition:none !important } }

    @media print {
        #sidebar,.sidebar,.topbar,.ax-head,.ax-queue,.ax-clear,.ax-tools,.ax-foot,.axm,#axHist { display:none !important }
        html,body,.main,.content { background:#fff !important; margin:0 !important; padding:0 !important }
        .ax,.ax.fit { display:block; width:100% !important; max-width:none !important; height:auto !important; margin:0 !important }
        .ax::before,.ax::after { display:none }
        .ax .ax-board { display:block; height:auto; border:0; background:none; box-shadow:none; overflow:visible }
        .ax #axMatrix { display:block !important; overflow:visible }
        .ax .ax-mx th,.ax .ax-mx td,.ax .ax-mx thead th,.ax .ax-mx tr > :first-child { position:static; min-width:0; width:auto; border:1px solid #999; background:#fff !important; color:#000 !important; font-size:10px }
        .ax .ax-mx thead th small,.ax .ax-mx small { color:#000 }
        .ax-av,.ax-cell,.ax-dash { display:none !important }
        .ax-ptxt { display:inline }
    }

</style>

<div class="ax" id="ax">

    <header class="ax-glass ax-head">
        <div>
            <h2>Access Desk</h2>
            <p>Sino ang may pinto sa aling feature</p>
        </div>
        <div class="ax-nums">
            <div class="ax-num s-pending"><b><?= $count['pending'] ?></b><span>Pending</span></div>
            <div class="ax-num s-approved"><b><?= $count['approved'] ?></b><span>Approved</span></div>
            <div class="ax-num s-rejected"><b><?= $count['rejected'] ?></b><span>Not allowed</span></div>
            <div class="ax-num"><b><?= count($accounts) - 1 ?></b><span>Staff</span></div>
        </div>
        <button type="button" class="b au" data-open="mGrant">+ Give a staff member access</button>
    </header>

    <?php if ($pending): ?>
        <div class="ax-queue" aria-label="Pending requests">
            <?php foreach ($pending as $r): $aid = (int)$r['admin_id']; ?>
                <article class="ax-ticket">
                    <div class="ax-who"><?= $avatar($aid) ?><div><strong><?= e($people[$aid]['name']) ?></strong><small><?= e(branch_name($people[$aid]['branch'])) ?> · <?= e(dt($r['created_at'])) ?></small></div></div>
                    <div class="ax-want"><?= e($features[$r['feature']] ?? $r['feature']) ?></div>
                    <p class="ax-why" title="<?= e($r['reason']) ?>"><?= e($r['reason'] ?: 'No reason given') ?></p>
                    <div class="ax-acts"><?= $actions($r) ?></div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <div class="ax-glass ax-clear"><i>✓</i><b>All caught up</b> Walang naghihintay na request.</div>
    <?php endif; ?>

    <section class="ax-glass ax-board">
        <div class="ax-tools">
            <div class="ax-seg" role="group" aria-label="View">
                <button type="button" data-view="matrix" aria-pressed="true">Matrix</button>
                <button type="button" data-view="hist" aria-pressed="false">Requests</button>
            </div>
            <input type="search" id="axQ" placeholder="Search staff, branch or feature…" aria-label="Search" autocomplete="off">
            <div class="ax-seg" role="group" aria-label="Status filter">
                <button type="button" data-st="" aria-pressed="true">All</button>
                <button type="button" data-st="approved" aria-pressed="false">Approved</button>
                <button type="button" data-st="pending" aria-pressed="false">Pending</button>
                <button type="button" data-st="rejected" aria-pressed="false">Not allowed</button>
            </div>
            <button type="button" class="b" id="axCsv">CSV</button>
            <button type="button" class="b" id="axPrint">Print</button>
        </div>

        <div class="ax-scroll" id="axMatrix">
            <?php if ($people): ?>
            <table class="ax-mx">
                <thead>
                    <tr>
                        <th scope="col">Staff</th>
                        <?php foreach ($features as $f => $label): ?>
                            <th scope="col"><?= e($label) ?><small><?= count(array_filter($cur, fn($c) => ($c[$f]['status'] ?? '') === 'approved')) ?> with access</small></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                <?php $n = 0; foreach ($people as $aid => $p):
                    $has = count(array_filter($cur[$aid] ?? [], fn($r) => $r['status'] === 'approved' && isset(GATED[$r['feature']])));
                    $states = implode(' ', array_unique(array_column($cur[$aid] ?? [], 'status'))); ?>
                    <tr data-name="<?= e($p['name']) ?>" data-branch="<?= e(branch_name($p['branch'])) ?>" data-states="<?= e($states) ?>" data-q="<?= e(strtolower($p['name'] . ' ' . branch_name($p['branch']) . ' ' . implode(' ', array_map(fn($f) => $features[$f] ?? '', array_keys($cur[$aid] ?? []))))) ?>">
                        <th scope="row"><div class="ax-who"><?= $avatar($aid) ?><div><strong><?= e($p['name']) ?></strong><small><?= e(branch_name($p['branch'])) ?> · <?= $has ?>/<?= count($features) ?> access</small></div></div></th>
                        <?php foreach ($features as $f => $label):
                            $r = $cur[$aid][$f] ?? null;
                            $st = $r && isset($text[$r['status']]) ? $r['status'] : 'none';
                            $can = $r || $p['staff']; ?>
                            <td data-s="<?= e($text[$st]) ?>">
                                <?php if ($can): $id = 'm' . (++$n);
                                    ob_start(); ?>
                                    <div class="axm" id="<?= $id ?>" hidden>
                                        <div class="axm-box" role="dialog" aria-modal="true" aria-labelledby="<?= $id ?>t">
                                            <div class="axm-hd"><?= $avatar($aid) ?><div><h3 id="<?= $id ?>t"><?= e($label) ?></h3><small><?= e($p['name']) ?> · <?= e(branch_name($p['branch'])) ?></small></div><button type="button" class="b x" data-close aria-label="Close">✕</button></div>
                                            <dl>
                                                <dt>Status</dt><dd><span class="ax-pill s-<?= $st ?>"><?= $text[$st] ?></span></dd>
                                                <?php if ($r): ?>
                                                    <dt>Reason</dt><dd><?= e($r['reason'] ?: 'No reason given') ?></dd>
                                                    <dt>Requested</dt><dd><?= e(dt($r['created_at'])) ?></dd>
                                                    <dt>Decided by</dt><dd><?= e(($r['decided_by'] ?? '') ?: '—') ?></dd>
                                                <?php endif; ?>
                                            </dl>
                                            <div class="ax-acts"><?= $r ? $actions($r) : btn('grant', ['staff' => $aid, 'feature' => $f], 'Grant access', 'primary') ?></div>
                                        </div>
                                    </div>
                                    <?php $modals .= ob_get_clean(); ?>
                                    <button type="button" class="ax-cell s-<?= $st ?>" data-open="<?= $id ?>" title="<?= e($p['name'] . ' · ' . $label . ': ' . $text[$st]) ?>" aria-label="<?= e($p['name'] . ', ' . $label . ': ' . $text[$st]) ?>"><?= $mark[$st] ?></button>
                                <?php else: ?>
                                    <span class="ax-dash">—</span>
                                <?php endif; ?>
                                <span class="ax-ptxt"><?= $text[$st] ?></span>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php else: ?>
                <div class="ax-nil"><b>No staff accounts yet</b>Magdagdag muna ng staff account.</div>
            <?php endif; ?>
            <div class="ax-nil" id="nilM" hidden><b>No match</b>Subukan ang ibang search o filter.</div>
        </div>

        <div class="ax-scroll" id="axHist" hidden>
            <?php foreach ($list as $r): $aid = (int)$r['admin_id']; $st = isset($text[$r['status']]) ? $r['status'] : 'none'; $label = $features[$r['feature']] ?? $r['feature']; ?>
                <div class="ax-hist" data-states="<?= e($st) ?>" data-q="<?= e(strtolower($people[$aid]['name'] . ' ' . branch_name($people[$aid]['branch']) . ' ' . $label . ' ' . $r['reason'])) ?>">
                    <div class="ax-who"><?= $avatar($aid) ?><div><strong><?= e($people[$aid]['name']) ?></strong><small><?= e(branch_name($people[$aid]['branch'])) ?></small></div></div>
                    <div><?= e($label) ?><small><?= e($r['reason']) ?></small></div>
                    <div><small>Requested</small><?= e(dt($r['created_at'])) ?></div>
                    <div><span class="ax-pill s-<?= $st ?>"><?= $text[$st] ?></span></div>
                    <div class="ax-acts"><?= $actions($r) ?></div>
                </div>
            <?php endforeach; ?>
            <?php if (!$list): ?><div class="ax-nil"><b>No access requests yet</b>Lalabas dito ang mga request ng staff.</div><?php endif; ?>
            <div class="ax-nil" id="nilH" hidden><b>No match</b>Subukan ang ibang search o filter.</div>
        </div>

        <div class="ax-foot">
            <span class="ax-key"><span class="s-approved"><i></i>Approved</span><span class="s-pending"><i></i>Pending</span><span class="s-rejected"><i></i>Not allowed</span><span class="s-none"><i></i>No access</span></span>
            <span>I-click ang kahit anong kahon para magbigay o mag-alis ng access.</span>
        </div>
    </section>

    <div id="axModals">
        <?= $modals ?>
        <div class="axm" id="mGrant" hidden>
            <div class="axm-box" role="dialog" aria-modal="true" aria-labelledby="gTitle">
                <div class="axm-hd"><div><h3 id="gTitle">Give access</h3><small>Piliin ang staff at feature.</small></div><button type="button" class="b x" data-close aria-label="Close">✕</button></div>
                <?= form('grant', select('Staff', 'staff', $accounts) . select('Feature', 'feature', $features), 'Grant access') ?>
            </div>
        </div>
    </div>

</div>

<script>
(function () {

    const $ = s => document.querySelector(s);
    const all = s => [...document.querySelectorAll(s)];
    const root = $('#ax'), modals = $('#axModals');
    let view = 'matrix', state = '', open = null, lastFocus = null;

    try { view = sessionStorage.getItem('axView') === 'hist' ? 'hist' : 'matrix'; } catch (e) {}

    /* ilipat sa body lang kung may magulang na pumipigil sa position:fixed */
    for (let el = root; el && el !== document.body; el = el.parentElement) {

        const s = getComputedStyle(el);

        if (s.transform !== 'none' || s.filter !== 'none' || s.perspective !== 'none' || (s.backdropFilter && s.backdropFilter !== 'none') || (s.zIndex !== 'auto' && s.position !== 'static')) {

            document.body.appendChild(modals);
            break;

        }

    }

    function apply() {

        const q = $('#axQ').value.trim().toLowerCase();

        [['#axMatrix tbody tr', '#nilM'], ['.ax-hist', '#nilH']].forEach(([sel, nil]) => {

            const rows = all(sel);

            rows.forEach(r => r.hidden = !((!q || r.dataset.q.includes(q)) && (!state || r.dataset.states.split(' ').includes(state))));
            $(nil).hidden = !rows.length || rows.some(r => !r.hidden);

        });

        $('#axMatrix').hidden = view !== 'matrix';
        $('#axHist').hidden = view !== 'hist';
        all('[data-view]').forEach(b => b.setAttribute('aria-pressed', b.dataset.view === view));
        all('[data-st]').forEach(b => b.setAttribute('aria-pressed', b.dataset.st === state));

    }

    function close() {

        if (!open) return;

        open.hidden = true;
        open = null;
        lastFocus?.focus();

    }

    document.addEventListener('click', e => {

        const t = e.target;

        if (open && (t === open || t.closest('[data-close]'))) return close();

        const o = t.closest('[data-open]');

        if (o) {

            lastFocus = o;
            open = document.getElementById(o.dataset.open);
            open.hidden = false;
            return open.querySelector('[data-close]').focus();

        }

        const v = t.closest('[data-view]');

        if (v) {

            view = v.dataset.view;
            try { sessionStorage.setItem('axView', view); } catch (err) {}
            return apply();

        }

        const s = t.closest('[data-st]');

        if (s) { state = s.dataset.st; apply(); }

    });

    document.addEventListener('keydown', e => {

        if (!open) return;

        if (e.key === 'Escape') close();

        if (e.key === 'Tab') {

            const f = [...open.querySelectorAll('button,select')], at = f.indexOf(document.activeElement);

            e.preventDefault();
            f[(at + (e.shiftKey ? -1 : 1) + f.length) % f.length]?.focus();

        }

    });

    $('#axQ').addEventListener('input', apply);

    $('#axPrint').addEventListener('click', () => window.print());

    $('#axCsv').addEventListener('click', () => {

        const cell = v => `"${String(v).replace(/^[=+\-@\t\r]/, "'$&").replace(/"/g, '""')}"`;
        const head = all('.ax-mx thead th').map((th, i) => i ? th.firstChild.textContent.trim() : 'Staff');
        const rows = all('.ax-mx tbody tr').filter(r => !r.hidden).map(r => [r.dataset.name, r.dataset.branch, ...[...r.querySelectorAll('td')].map(td => td.dataset.s)]);
        const lines = [[head[0], 'Branch', ...head.slice(1)], ...rows];
        const url = URL.createObjectURL(new Blob(['\uFEFF' + lines.map(l => l.map(cell).join(',')).join('\r\n')], { type: 'text/csv;charset=utf-8' }));
        const link = Object.assign(document.createElement('a'), { href: url, download: 'access-matrix.csv' });

        link.click();
        setTimeout(() => URL.revokeObjectURL(url), 1000);

    });

    /* sakto ang laki sa espasyo sa tabi ng sidebar at ilalim ng topbar */
    const holder = root.parentElement, holderPad = holder.style.paddingBottom;

    function fit() {

        const side = (document.getElementById('sidebar') || document.querySelector('.sidebar'))?.getBoundingClientRect();
        const left = side && side.right > 0 && side.right < innerWidth / 2 ? side.right : 0;
        const right = document.documentElement.clientWidth;
        const put = (k, v) => root.style.setProperty(k, v, 'important');

        if (side) {

            put('width', Math.min(1800, right - left - (right - left > 700 ? 56 : 24)) + 'px');
            put('max-width', 'none');
            put('margin-left', '0px');
            put('margin-right', '0px');

            const r = root.getBoundingClientRect();

            put('margin-left', (left + right - r.left - r.right) / 2 + 'px');

        }

        const space = innerHeight - (root.getBoundingClientRect().top + scrollY) - 20;
        const fixed = right - left > 900 && space >= 580;

        root.classList.toggle('fit', fixed);
        holder.style.paddingBottom = fixed ? '0px' : holderPad;

        if (fixed) put('height', space + 'px');
        else root.style.removeProperty('height');

    }

    apply();
    fit();
    addEventListener('resize', fit);
    addEventListener('load', fit);
    document.fonts?.ready.then(fit);

})();
</script>
<?php

    layout_end();   