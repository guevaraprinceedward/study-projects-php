<?php

    require_once __DIR__ . '/feat-core.php';
    gate('expenses'); // staff: kailangan ng approval ng Owner

    $CATS = [
            
        'utilities' => 'Utilities', 
        'supplies' => 'Supplies', 
        'ingredients' => 'Ingredients', 
        'maintenance' => 'Maintenance', 
        'rent' => 'Rent', 
        'other' => 'Other'
        
    ];

    $POSTATUS = [
        
        'submitted' => 'warn', 
        'approved' => 'info', 
        'partial' => 'warn', 
        'received' => 'good', 
        'rejected' => 'bad'
        
    ];

    function po_or_fail(int $id): array {

        [$w, $p] = scope('branch');

        $po = one(
            
            " SELECT * FROM ft_po 
              WHERE id = ? 
              AND $w", array_merge([$id], $p)
              
        );

        if (!$po) 
            
            throw new UserError('Purchase order not found.');

        
            return $po;
    
    }

    function supplier_options(): array {

        $o = ['' => '— Select —'];
        
        foreach (all(
            
            ' SELECT id, name 
              FROM ft_suppliers 
              WHERE active = 1 
              ORDER BY name') as $s) $o[$s['id']] = $s['name'];

        return $o;
    
    }

    handle( [

        'expense' => function () use ($CATS, $ME) {

            $sid = in_int('supplier');
            
            if ($sid && !one('SELECT id FROM ft_suppliers WHERE id = ?', [$sid])) 
                
                throw new UserError('Supplier not found.');

            insert(
                
                'ft_expenses', ['branch' => check_branch(in_str('branch', 20)), 
                'expense_date' => in_date('date'), 
                'category' => in_choice('category', $CATS),
                'description' => in_str('description', 255), 
                'amount' => in_num('amount', 0.01), 
                'supplier_id' => $sid ?: null, 
                'recorded_by' => $ME['name']]
                
            );

                return 'Expense recorded.';

        },

        'delete_expense' => function () {

            require_global();
            run('DELETE FROM ft_expenses WHERE id = ?', [in_int('id')]);
            
            return 'Expense deleted.';
        
        },

        'supplier' => function () {

            $email = in_str('email', 120, false);

            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) 
                
                throw new UserError('Invalid email address.');

            $data = [
                
                'name' => in_str('name'), 
                'contact' => in_str('contact_person', 100, false), 
                'phone' => in_str('phone', 50, false), 
                'email' => $email, 
                'address' => in_str('address', 255, false)
                
            ];

            if ($id = in_int('id')) 
                
                run('UPDATE ft_suppliers SET name = ?, contact = ?, phone = ?, email = ?, address = ? WHERE id = ?', array_merge(array_values($data), [$id]));
            
            else insert('ft_suppliers', $data);
            
            return 'Supplier saved.';
        
        },

        'toggle_supplier' => function () {

            run('UPDATE ft_suppliers SET active = 1 - active WHERE id = ?', [in_int('id')]);
            
            return 'Supplier updated.';
        
        },

        'create_po' => function () use ($ME) {

            $sid = in_int('supplier');

            if (!one('SELECT id FROM ft_suppliers WHERE id = ? AND active = 1', [$sid])) 
                
                    throw new UserError('Choose an active supplier.');

            $items = [];
            $names = (array)($_POST['item'] ?? []);

            foreach ($names as $i => $n) {

                $n = is_string($n) ? trim($n) : '';

                if ($n === '') 
                    
                    continue;

                $q = $_POST['qty'][$i] ?? ''; $c = $_POST['cost'][$i] ?? ''; $u = trim((string)($_POST['unit'][$i] ?? ''));

                if (!is_numeric($q) || $q <= 0 || $q > 999999 || !is_numeric($c) || $c < 0 || $c > 99999999) 
                    
                    throw new UserError("Enter a valid quantity and unit cost for \"$n\".");
                
                $items[] = [
                    
                    'item_name' => mb_substr($n, 0, 150), 
                    'unit' => mb_substr($u, 0, 20), 
                    'qty' => round((float)$q, 2), 
                    'unit_cost' => round((float)$c, 2)
                    
                ];

            }

            if (!$items) 
                
                throw new UserError('Add at least one item.');

            $branch = check_branch(in_str('branch', 20)); 
            $notes = in_str('notes', 255, false); 
            $exp = in_date('expected_delivery', false);

            tx(function () use ($branch, $sid, $notes, $exp, $items, $ME) {

                $po = insert('ft_po', [
                    
                    'branch' => $branch, 
                    'supplier_id' => $sid, 
                    'notes' => $notes, 
                    'expected_date' => $exp, 
                    'created_by' => $ME['name']
                    
                ]
                
                );

                foreach ($items as $it) 
                    
                    insert('ft_po_items', ['po_id' => $po] + $it);

            }
            
            );

                return 'Purchase request submitted for approval.';
        
        },

        'decide_po' => function () use ($ME) {

            require_global();
            $po = po_or_fail(in_int('id'));
            $d = in_choice('decision', ['approved' => 1, 'rejected' => 1]);
            
            if (!run(
                
                " UPDATE ft_po 
                  SET status = ?, decided_by = ? 
                  WHERE id = ? 
                  AND status = 'submitted'", [$d, $ME['name'], (int)$po['id']]
                  
            )) 
                
                throw new UserError('Already decided.');
            
                return "Purchase order $d.";
        
        },

        'receive' => function () {

            $po = po_or_fail(in_int('id'));

            if (!in_array($po['status'], ['approved', 'partial'], true)) 
                
                throw new UserError('Only approved orders can be received.');

            tx(function () use ($po) {

                $complete = true; 
                $changed = false;
                
                foreach (all('SELECT * FROM ft_po_items WHERE po_id = ?', [(int)$po['id']]) as $it) {

                    $add = $_POST['recv'][$it['id']] ?? '';
                    $add = $add === '' ? 0 : $add;
                    $left = round($it['qty'] - $it['received_qty'], 2);

                    if (!is_numeric($add) || $add < 0 || round((float)$add, 2) > $left) 
                        
                        throw new UserError("Received quantity for \"{$it['item_name']}\" must be between 0 and $left.");

                    $add = round((float)$add, 2);

                    if ($add > 0) { 
                        
                        $changed = true; 
                        
                        run('UPDATE ft_po_items SET received_qty = received_qty + ? WHERE id = ?', [$add, (int)$it['id']]); 
                        
                    }

                    if ($left - $add > 0.001) 
                        
                        $complete = false;

                }

                if (!$changed) 
                    
                    throw new UserError('Enter the quantity received.');

                run('UPDATE ft_po SET status = ? WHERE id = ?', [$complete ? 'received' : 'partial', (int)$po['id']]);
            
            }
            
            );
            
            return 'Delivery recorded.';
        
        },

    ]
    
    );

    $tab = get_choice('tab', [
        
        'expenses' => 1, 
        'orders' => 1, 
        'suppliers' => 1, 
        'history' => 1], 'expenses'
        
    );

    layout_start('Expenses & Purchases');

    [$w, $p] = ['1=1', []]; // lahat ay nakakakita

    $canWrite = !readonly_page();
    $money    = fn($n) => e(peso($n));
    $poNo     = fn($id) => 'PO-' . str_pad($id, 4, '0', STR_PAD_LEFT);
    $initial  = fn($s) => e(mb_strtoupper(mb_substr((string)$s, 0, 1)) ?: '?');
    $chip     = fn(string $text, string $tone = '') => '<span class="ex-chip ' . $tone . '">' . e($text) . '</span>';
    $poLabel  = fn(string $s) => $s === 'partial' ? 'Partly received' : ucfirst($s);
    $empty    = fn(string $text) => '<div class="ex-empty">' . e($text) . '</div>';

    $icon = fn(string $d) => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
    $xIcon = $icon('<path d="M6 6l12 12M18 6 6 18"/>');

    /** Popup o side drawer (native <dialog>, kaya laging nasa ibabaw) */
    $dialog = fn(string $id, string $kicker, string $title, string $body, string $type = '') =>
        '<dialog class="ex-dlg ' . $type . '" id="' . $id . '" aria-labelledby="' . $id . '-t">'
        . '<header><div><span class="ex-label">' . e($kicker) . '</span><h2 id="' . $id . '-t">' . e($title) . '</h2></div>'
        . '<button type="button" class="ex-x" data-close aria-label="Close">' . $xIcon . '</button></header>'
        . '<div class="ex-dlg-body">' . $body . '</div></dialog>';

    $dialogs = '';

    $waiting = 0;
    try { $waiting = (int)(one("SELECT COUNT(*) AS c FROM ft_po WHERE status = 'submitted'")['c'] ?? 0); } catch (Throwable $x) {}

    $nav = [

        'expenses'  => ['Expenses & reports', '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2zM9 8h6M9 12h6"/>'],
        'orders'    => ['Purchase orders',    '<path d="M3 7l9-4 9 4v10l-9 4-9-4zM3 7l9 4 9-4M12 11v10"/>'],
        'suppliers' => ['Suppliers',          '<path d="M3 21h18M5 21V8l7-5 7 5v13M10 21v-6h4v6"/>'],
        'history'   => ['Purchase history',   '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>'],
    
    ];
    
    $action = [
        
        'expenses'  => ['dlg-expense', 'Record expense'],
        'orders'    => ['dlg-po', 'New purchase order'],
        'suppliers' => ['dlg-supplier', 'Add supplier'],
    
    ][$tab] ?? null;

?>
<style>

    /* =========================================================
        Expenses & Purchases: solid glass, side-rail layout
    ========================================================= */
    .ex,.ex-dlgc {

        --gold:#d4b46a; 
        --gold-soft:rgba(212,180,106,.13); 
        --gold-line:rgba(212,180,106,.45);
        --text:#f4f0e3; 
        --body:#cbc8b8; 
        --dim:#9b998a;
        --line:rgba(255,255,255,.09); 
        --line-2:rgba(255,255,255,.15);
        --glass:rgba(255,255,255,.048); 
        --glass-2:rgba(255,255,255,.085); 
        --well:rgba(0,0,0,.24);
        --red:#f29393; 
        --amber:#eeb566; 
        --blue:#93c2f8; 
        --green:#93cc7a;
        --serif:'Cormorant Garamond',serif;

    }

    body,#mainContent {
            
        background-color:#0e0f0c;
        background-image:none
    
    }

    #sidebar {
        
        background:rgba(18,19,16,.72);
        background-image:none
    
    }

    .topbar {
        
        background-image:none
    
    }

    /* Mga hugis sa likod para lumabas ang frosted effect */

.ex-deco {

    position:fixed;
    inset:0;
    z-index:0;
    pointer-events:none;
    overflow:hidden

}

.ex-deco i {

    position:absolute;
    display:block

}

.ex-deco i:nth-child(1) {

    width:380px;
    height:380px;
    border-radius:50%;
    background:rgba(212,180,106,.095);
    top:8%;
    right:9%

}

.ex-deco i:nth-child(2) {

    width:300px;
    height:300px;
    border-radius:70px;
    background:rgba(147,204,122,.065);
    bottom:6%;
    left:24%;
    transform:rotate(28deg)

}

.ex-deco i:nth-child(3) {

    width:560px;
    height:560px;
    border-radius:50%;
    border:1px solid rgba(212,180,106,.14);
    bottom:-300px;
    right:-120px

}

.ex {

    position:relative;
    z-index:1;
    container-type:inline-size;
    width:100%;
    max-width:1180px;
    margin:0 auto;
    color:var(--text)

}

:is(.ex,.ex-dlg) * {

    box-sizing:border-box;
    min-width:0

}

:is(.ex,.ex-dlg) [hidden] {

    display:none!important

}

:is(.ex,.ex-dlg) :is(h2,h3) {

    margin:0;
    font-family:var(--serif);
    color:var(--text);
    font-variant-numeric:lining-nums

}

.ex-label {

    display:block;
    font-size:10.5px;
    font-weight:600;
    letter-spacing:.16em;
    text-transform:uppercase;
    color:var(--dim)

}

.ex-serif {

    font-family:var(--serif);
    font-weight:700;
    font-variant-numeric:lining-nums

}

/* ---- Layout: rail + workspace ---- */

.ex-shell {

    display:grid;
    grid-template-columns:232px minmax(0,1fr);
    gap:16px;
    align-items:start

}

.ex-glass {

    background:var(--glass);
    border:1px solid var(--line);
    border-top-color:var(--line-2);
    border-radius:20px;
    box-shadow:inset 0 1px 0 rgba(255,255,255,.08),0 24px 50px -34px #000;
    -webkit-backdrop-filter:blur(24px) saturate(150%);
    backdrop-filter:blur(24px) saturate(150%)

}

.ex-rail {

    display:flex;
    flex-direction:column;
    gap:18px;
    padding:20px 14px

}

.ex-rail h2 {

    padding:0 8px;
    font-size:28px;
    line-height:1.1

}

.ex-rail .ex-label {

    padding:0 8px 6px;
    color:var(--gold)

}

.ex-nav {

    display:flex;
    flex-direction:column;
    gap:4px

}

.ex-nav a {

    display:flex;
    align-items:center;
    gap:11px;
    height:44px;
    padding:0 12px;
    border:1px solid transparent;
    border-radius:12px;
    color:var(--dim);
    font-size:13px;
    text-decoration:none;
    transition:background-color .2s,color .2s

}

.ex-nav a:hover {

    color:var(--text);
    background:var(--glass)

}

.ex-nav a.on {

    color:var(--gold);
    background:var(--gold-soft);
    border-color:var(--gold-line)

}

.ex-nav svg {

    flex:none;
    width:18px;
    height:18px

}

.ex-nav b {

    margin-left:auto;
    min-width:20px;
    padding:1px 6px;
    border-radius:99px;
    background:var(--amber);
    color:#1b1408;
    font-size:11px;
    text-align:center

}

.ex-main {

    display:flex;
    flex-direction:column;
    gap:14px

}

/* ---- Controls ---- */

:is(.ex,.ex-dlg) :is(button,.btn) {

    background-image:none;
    border-radius:11px;
    cursor:pointer;
    transition:filter .2s,transform .15s,border-color .2s,background-color .2s

}

:is(.ex,.ex-dlg) :is(button,.btn):hover {

    filter:brightness(1.15)

}

:is(.ex,.ex-dlg) :is(button,.btn):active {

    transform:scale(.97)

}

:is(.ex,.ex-dlg) :is(button,.btn,a,input,select,summary):focus-visible {

    outline:2px solid var(--gold);
    outline-offset:2px

}

:is(.ex,.ex-dlg) input:not([type=hidden]),:is(.ex,.ex-dlg) select {

    height:42px;
    max-width:100%;
    padding:0 12px;
    border:1px solid var(--line);
    border-radius:11px;
    background:var(--well);
    color:var(--text);
    font:inherit;
    font-size:13.5px;
    color-scheme:dark

}

:is(.ex,.ex-dlg) :is(input,select):focus {

    outline:0;
    border-color:var(--gold);
    box-shadow:0 0 0 3px rgba(212,180,106,.18)

}

:is(.ex,.ex-dlg) option {

    background:#1a1b17

}

:is(.ex,.ex-dlg) .ex-gold {

    height:44px;
    padding:0 20px;
    border:1px solid var(--gold);
    background:var(--gold);
    color:#19150a;
    font:600 13px 'Jost',sans-serif

}

:is(.ex,.ex-dlg) .ex-ghost {

    display:inline-flex;
    align-items:center;
    justify-content:center;
    height:42px;
    padding:0 16px;
    border-radius:11px;
    border:1px solid var(--line-2);
    background:var(--glass);
    color:var(--text);
    font:500 12.5px 'Jost',sans-serif;
    text-decoration:none

}

.ex-chip {

    display:inline-block;
    padding:3px 10px;
    border:1px solid var(--line-2);
    border-radius:99px;
    font-size:11px;
    line-height:1.6;
    white-space:nowrap;
    color:var(--body)

}

.ex-chip.warn {

    color:var(--amber);
    border-color:rgba(238,181,102,.35);
    background:rgba(238,181,102,.11)

}

.ex-chip.info {

    color:var(--blue);
    border-color:rgba(147,194,248,.35);
    background:rgba(147,194,248,.11)

}

.ex-chip.good {

    color:var(--green);
    border-color:rgba(147,204,122,.35);
    background:rgba(147,204,122,.11)

}

.ex-chip.bad {

    color:var(--red);
    border-color:rgba(242,147,147,.35);
    background:rgba(242,147,147,.11)

}

.ex-bar {

    height:5px;
    border-radius:9px;
    background:rgba(255,255,255,.08);
    overflow:hidden

}

.ex-bar i {

    display:block;
    height:100%;
    background:var(--gold)

}

.ex-empty {

    padding:44px 20px;
    text-align:center;
    font-size:13.5px;
    color:var(--dim);
    border:1px dashed var(--line-2);
    border-radius:16px

}

.ex-face {

    flex:none;
    display:grid;
    place-items:center;
    width:44px;
    height:44px;
    border-radius:14px;
    border:1px solid var(--gold-line);
    background:var(--gold-soft);
    color:var(--gold);
    font:700 20px var(--serif)

}

/* ---- Toolbar ---- */

.ex-toolbar {

    display:flex;
    flex-wrap:wrap;
    align-items:center;
    justify-content:space-between;
    gap:10px;
    padding:12px 14px

}

.ex-group {

    display:flex;
    flex-wrap:wrap;
    align-items:center;
    gap:8px;
    margin:0

}

.ex-toolbar label {

    display:flex;
    align-items:center;
    gap:8px;
    margin:0;
    font-size:12px;
    color:var(--dim)

}

.ex-seg {

    display:flex;
    gap:2px;
    padding:3px;
    border:1px solid var(--line);
    border-radius:12px;
    background:var(--well)

}

.ex-seg a,.ex .ex-seg button {

    display:flex;
    align-items:center;
    height:34px;
    padding:0 13px;
    border:0;
    border-radius:9px;
    background:transparent;
    color:var(--dim);
    font:500 12px 'Jost',sans-serif;
    text-decoration:none

}

.ex-seg a.on,.ex .ex-seg button.on {

    background:var(--gold-soft);
    color:var(--gold)

}

.ex-step {

    width:38px;
    padding:0!important;
    font-size:18px!important

}

/* ---- Buod ng gastos ---- */

.ex-summary {

    display:grid;
    grid-template-columns:minmax(0,5fr) minmax(0,7fr);
    gap:14px

}

.ex-total,.ex-split {

    height:252px;
    padding:22px

}

.ex-total {

    display:flex;
    flex-direction:column;
    justify-content:space-between

}

.ex-total strong {

    display:block;
    margin-top:6px;
    font-size:44px;
    line-height:1.1;
    color:var(--gold);
    overflow-wrap:anywhere

}

.ex-total small {

    font-size:12px;
    color:var(--dim)

}

.ex-branches {

    display:flex;
    gap:8px;
    overflow-x:auto

}

.ex-branches div {

    flex:1 0 100px;
    padding:10px 12px;
    border:1px solid var(--line);
    border-radius:12px;
    background:var(--well)

}

.ex-branches b {

    display:block;
    margin-top:3px;
    font-size:14px;
    font-weight:600;
    white-space:nowrap

}

.ex-split {

    display:flex;
    flex-direction:column;
    gap:10px

}

.ex-split h3,.ex-head h3 {

    font-size:19px

}

.ex-cats {

    flex:1;
    min-height:0;
    overflow-y:auto;
    display:flex;
    flex-direction:column;
    gap:1px;
    padding-right:4px

}

.ex .ex-cat {

    display:grid;
    grid-template-columns:96px minmax(0,1fr) auto 44px;
    align-items:center;
    gap:12px;
    flex:none;
    padding:4px 8px;
    border:1px solid transparent;
    background:transparent;
    color:inherit;
    font:inherit;
    font-size:12.5px;
    text-align:left

}

.ex .ex-cat:hover,.ex .ex-cat.on {

    border-color:var(--gold-line);
    background:var(--gold-soft);
    filter:none

}

.ex-cat em {

    font-style:normal;
    color:var(--dim);
    text-align:right

}

/* ---- Ledger ---- */

.ex-panel {

    display:flex;
    flex-direction:column;
    gap:12px;
    padding:20px

}

.ex-head {

    display:flex;
    flex-wrap:wrap;
    align-items:center;
    justify-content:space-between;
    gap:10px

}

.ex-scroll {

    overflow-y:auto;
    padding-right:4px

}

.ex-ledger {

    height:430px

}

.ex-entry {

    display:grid;
    grid-template-columns:52px minmax(0,1fr) 130px auto;
    align-items:center;
    gap:14px;
    min-height:72px;
    padding:10px 4px;
    border-bottom:1px solid var(--line)

}

.ex-date {

    display:grid;
    place-items:center;
    height:52px;
    border:1px solid var(--line);
    border-radius:12px;
    background:var(--well);
    line-height:1

}

.ex-date b {

    font:700 22px var(--serif);
    font-variant-numeric:lining-nums

}

.ex-date span {

    font-size:9.5px;
    letter-spacing:.14em;
    text-transform:uppercase;
    color:var(--gold)

}

.ex-what p {

    margin:0 0 5px;
    font-size:14px;
    overflow-wrap:anywhere

}

.ex-what small {

    display:flex;
    flex-wrap:wrap;
    align-items:center;
    gap:8px;
    font-size:11.5px;
    color:var(--dim)

}

.ex-amt {

    font-size:21px;
    text-align:right;
    white-space:nowrap

}

.ex-tail {

    display:flex;
    justify-content:flex-end;
    min-width:70px

}

/* ---- Purchase orders at suppliers ---- */

.ex-cards {

    display:grid;
    grid-template-columns:repeat(auto-fill,minmax(270px,1fr));
    gap:14px

}

.ex-po,.ex-sup {

    display:flex;
    flex-direction:column;
    gap:10px;
    height:232px;
    padding:20px;
    transition:transform .25s,border-color .25s

}

.ex-po:hover,.ex-sup:hover {

    transform:translateY(-3px);
    border-color:var(--gold-line)

}

.ex-po h3 {

    font-size:22px;
    white-space:nowrap;
    overflow:hidden;
    text-overflow:ellipsis

}

.ex-po small,.ex-sup small {

    font-size:12px;
    color:var(--dim)

}

.ex-row {

    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:10px

}

.ex-push {

    margin-top:auto

}

.ex-po .ex-amt {

    font-size:27px;
    color:var(--gold);
    text-align:left

}

.ex-sup.off {

    opacity:.55

}

.ex-sup h3 {

    font-size:19px;
    white-space:nowrap;
    overflow:hidden;
    text-overflow:ellipsis

}

.ex-sup dl {

    margin:0;
    display:grid;
    grid-template-columns:62px minmax(0,1fr);
    gap:5px 10px;
    font-size:12.5px

}

.ex-sup dt {

    color:var(--dim)

}

.ex-sup dd {

    margin:0;
    white-space:nowrap;
    overflow:hidden;
    text-overflow:ellipsis

}

/* ---- Tables at KPI ---- */

.ex-kpis {

    display:grid;
    grid-template-columns:repeat(4,minmax(0,1fr));
    gap:12px

}

.ex-kpi {

    display:flex;
    flex-direction:column;
    justify-content:center;
    gap:8px;
    height:108px;
    padding:0 18px

}

.ex-kpi b {

    font-size:27px;
    color:var(--gold);
    white-space:nowrap;
    overflow:hidden;
    text-overflow:ellipsis

}

.ex-table {

    overflow:auto;
    max-height:320px

}

.ex-table table {

    width:100%;
    border-collapse:collapse;
    font-size:13px

}

.ex-table th {

    position:sticky;
    top:0;
    z-index:1;
    padding:10px;
    background:#191a16;
    text-align:left;
    font-size:10px;
    letter-spacing:.14em;
    text-transform:uppercase;
    color:var(--dim);
    white-space:nowrap

}

.ex-table td {

    padding:12px 10px;
    border-bottom:1px solid var(--line)

}

.ex-table .num {

    text-align:right;
    white-space:nowrap

}

/* ---- Popup at drawer ---- */

.ex-dlg {

    width:min(720px,calc(100vw - 24px));
    max-height:calc(100dvh - 32px);
    padding:0;
    overflow:hidden;
    color:var(--text);
    border:1px solid var(--line-2);
    border-radius:24px;
    background:rgba(30,32,26,.74);
    box-shadow:inset 0 1px 0 rgba(255,255,255,.14),0 40px 90px rgba(0,0,0,.6);
    -webkit-backdrop-filter:blur(34px) saturate(160%);
    backdrop-filter:blur(34px) saturate(160%)

}

.ex-dlg[open] {

    display:flex;
    flex-direction:column;
    animation:exPop .35s cubic-bezier(.22,1,.36,1)

}

.ex-dlg::backdrop {

    background:rgba(5,6,4,.55)

}

.ex-dlg.drawer {

    width:min(600px,100vw);
    height:100dvh;
    max-height:100dvh;
    margin:0 0 0 auto;
    border-radius:24px 0 0 24px

}

.ex-dlg.drawer[open] {

    animation-name:exSlide

}

@keyframes exPop {

    from {

        opacity:0;
        transform:translateY(18px) scale(.97)

    }

}

@keyframes exSlide {

    from {

        opacity:.4;
        transform:translateX(60px)

    }

}

.ex-dlg>header {

    flex:none;
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:16px;
    padding:18px 24px;
    border-bottom:1px solid var(--line)

}

.ex-dlg>header .ex-label {

    color:var(--gold)

}

.ex-dlg>header h2 {

    margin-top:3px;
    font-size:27px;
    line-height:1.15

}

.ex-dlg .ex-x {

    flex:none;
    display:grid;
    place-items:center;
    width:40px;
    height:40px;
    padding:0;
    border:1px solid var(--line-2);
    border-radius:50%;
    background:transparent;
    color:var(--dim)

}

.ex-x svg {

    width:17px;
    height:17px

}

.ex-dlg-body {

    min-height:0;
    overflow-y:auto;
    display:flex;
    flex-direction:column;
    gap:16px;
    padding:22px 24px

}

.ex-dlg form:not(.ex-inline) {

    display:grid;
    grid-template-columns:repeat(2,minmax(0,1fr));
    gap:14px;
    margin:0

}

.ex-dlg form label {

    display:flex;
    flex-direction:column;
    gap:6px;
    margin:0;
    font-size:12px;
    color:var(--dim)

}

.ex-dlg form label :is(input,select) {

    width:100%

}

.ex-dlg form>button:not([type=button]),.ex-lines {

    grid-column:1/-1

}

.ex-dlg form>button:not([type=button]) {

    justify-self:end;
    height:44px;
    padding:0 26px;
    border:0;
    background:var(--gold);
    color:#19150a;
    font-weight:600

}

.ex-lines {

    display:flex;
    flex-direction:column;
    gap:8px;
    padding-top:6px;
    border-top:1px solid var(--line)

}

.ex-line {

    display:grid;
    grid-template-columns:minmax(0,3fr) repeat(3,minmax(0,1fr)) 36px;
    gap:8px

}

.ex-line input {

    width:100%

}

.ex-dlg .ex-del {

    width:36px;
    height:42px;
    padding:0;
    border:1px solid var(--line);
    background:transparent;
    color:var(--dim);
    font-size:18px

}

.ex-facts {

    display:grid;
    grid-template-columns:repeat(2,minmax(0,1fr));
    gap:10px;
    margin:0

}

.ex-facts div {

    padding:11px 14px;
    border:1px solid var(--line);
    border-radius:12px;
    background:var(--well)

}

.ex-facts dd {

    margin:4px 0 0;
    font-size:13.5px;
    overflow-wrap:anywhere

}

.ex-note {

    margin:0;
    font-size:13.5px;
    line-height:1.7;
    color:var(--body)

}

.ex-item {

    padding:14px;
    border:1px solid var(--line);
    border-radius:14px;
    background:var(--glass)

}

.ex-item .ex-row {

    margin-bottom:9px;
    font-size:13.5px

}

.ex-item small {

    display:block;
    margin-top:8px;
    font-size:12px;
    color:var(--dim)

}

.ex-item input {

    width:100%;
    margin-top:10px

}

.ex-actions {

    display:flex;
    flex-wrap:wrap;
    justify-content:flex-end;
    gap:8px

}

.ex-actions form {

    margin:0

}

/* ---- Panangga sa global CSS ng layout ---- */

.ex-dlg:not(.drawer) {

    position:fixed;
    inset:0;
    margin:auto!important;
    height:fit-content

}

.ex-dlg.drawer {

    position:fixed;
    inset:0 0 0 auto;
    margin:0 0 0 auto!important

}

.ex label,.ex-dlg label {

    text-transform:none!important;
    letter-spacing:normal!important;
    margin:0!important

}

.ex input:not([type=hidden]),.ex select {

    display:inline-block!important;
    width:auto!important;
    margin:0!important

}

.ex input[type=search] {

    width:250px!important

}

.ex input[type=date] {

    width:175px!important

}

.ex select {

    min-width:220px

}

.ex-dlg input:not([type=hidden]),.ex-dlg select {

    display:block!important;
    width:100%!important;
    margin:0!important

}

.ex-toolbar,.ex .ex-toolbar {

    display:flex!important;
    flex-direction:row!important;
    flex-wrap:wrap;
    align-items:center!important;
    justify-content:space-between!important;
    min-height:66px;
    margin:0!important

}

.ex .ex-group {

    display:flex!important;
    flex-direction:row!important;
    flex-wrap:wrap;
    align-items:center!important;
    gap:8px;
    margin:0!important

}

.ex-toolbar label {

    display:flex!important;
    flex-direction:row!important;
    align-items:center!important;
    gap:10px

}

.ex :is(button,a).ex-ghost,.ex-dlg .ex-ghost {

    width:auto;
    margin:0;
    white-space:nowrap

}

/* Pantay na taas ng side menu at laman */

.ex-shell {

    align-items:stretch;
    min-height:460px

}

.ex-rail .ex-gold {

    margin-top:auto

}

.ex-main>.ex-empty:not([hidden]) {

    flex:1;
    display:grid;
    place-items:center

}

.ex-kpi {

    align-items:flex-start

}

/* Mga button sa loob ng popup at cards */

.ex-foot {

    grid-column:1/-1;
    display:flex;
    justify-content:flex-end;
    gap:10px;
    padding-top:16px;
    border-top:1px solid var(--line)

}

.ex-dlg .ex-foot>* {

    height:44px!important;
    width:auto!important;
    margin:0!important;
    padding:0 24px!important

}

.ex-dlg .ex-foot>button:not([type=button]),.ex-dlg .ex-actions .ex-gold,.ex-dlg .ex-actions .btn.primary {

    background:var(--gold)!important;
    border:1px solid var(--gold)!important;
    color:#19150a!important;
    font-weight:600

}

.ex-actions {

    align-items:center

}

.ex-actions :is(button,.btn) {

    height:42px!important;
    margin:0!important;
    min-width:120px

}

.ex-actions form {

    display:flex!important;
    margin:0!important

}

.ex-sup .ex-actions {

    display:grid;
    grid-template-columns:repeat(2,minmax(0,1fr))

}

.ex-sup .ex-actions>*,.ex-sup .ex-actions button {

    width:100%!important;
    min-width:0

}

.ex-tail form {

    margin:0

}

.ex a.ex-ghost.ex-step {

    width:42px;
    flex:none;
    padding:0!important;
    line-height:1

}

/* Ledger dropdown */

.ex-drop {

    overflow:hidden

}

.ex .ex-drop-head {

    display:flex;
    align-items:center;
    gap:14px;
    width:100%;
    min-height:76px;
    padding:0 20px;
    border:0;
    border-radius:0;
    background:transparent;
    color:inherit;
    font:inherit;
    text-align:left

}

.ex .ex-drop-head:hover {

    filter:none;
    background:var(--glass)

}

.ex .ex-drop-head:active {

    transform:none

}

.ex-drop-head h3 {

    font-size:21px

}

.ex-drop-head small {

    display:block;
    margin-top:2px;
    font-size:12px;
    color:var(--dim)

}

.ex-chevron {

    margin-left:auto;
    display:grid;
    place-items:center;
    width:36px;
    height:36px;
    border-radius:50%;
    border:1px solid var(--line-2);
    color:var(--gold);
    transition:transform .45s cubic-bezier(.22,1,.36,1),background-color .25s

}

.ex-chevron svg {

    width:18px;
    height:18px

}

.ex-drop.open .ex-chevron {

    transform:rotate(180deg);
    background:var(--gold-soft)

}

.ex-drop-body {

    display:grid;
    grid-template-rows:0fr;
    transition:grid-template-rows .45s cubic-bezier(.22,1,.36,1)

}

.ex-drop.open .ex-drop-body {

    grid-template-rows:1fr

}

.ex-drop-clip {

    min-height:0;
    overflow:hidden;
    visibility:hidden;
    opacity:0;
    transform:translateY(-8px);
    transition:opacity .3s,transform .45s cubic-bezier(.22,1,.36,1),visibility 0s linear .45s

}

.ex-drop.open .ex-drop-clip {

    visibility:visible;
    opacity:1;
    transform:none;
    transition:opacity .35s .08s,transform .45s cubic-bezier(.22,1,.36,1)

}

.ex-drop-tools {

    display:flex;
    flex-wrap:wrap;
    justify-content:flex-end;
    gap:8px;
    padding:14px 20px;
    border-top:1px solid var(--line)

}

.ex-ledger {

    height:auto;
    max-height:420px;
    margin:0 20px 20px

}

.ex-ledger .ex-empty {

    margin-top:4px

}

/* ---- Responsive ---- */

@container (max-width:980px) {

    .ex-shell {

        grid-template-columns:minmax(0,1fr)

    }

    .ex-rail {

        padding:14px

    }

    .ex-nav {

        flex-direction:row;
        overflow-x:auto

    }

    .ex-nav a {

        flex:none

    }

    .ex-nav b {

        margin-left:4px

    }

}

@container (max-width:720px) {

    .ex-summary {

        grid-template-columns:minmax(0,1fr)

    }

    .ex-kpis {

        grid-template-columns:repeat(2,minmax(0,1fr))

    }

}

@container (max-width:520px) {

    .ex-nav {

        display:grid;
        grid-template-columns:repeat(2,minmax(0,1fr))

    }

    .ex-nav a {

        padding:0 10px;
        font-size:12px

    }

    .ex-entry {

        grid-template-columns:52px minmax(0,1fr)

    }

    .ex-amt {

        grid-column:2;
        text-align:left

    }

    .ex-tail {

        grid-column:2;
        justify-content:flex-start

    }

    .ex-cards {

        grid-template-columns:minmax(0,1fr)

    }

    .ex input[type=search],.ex input[type=date],.ex select {

        width:100%!important;
        min-width:0

    }

    .ex-toolbar>*,.ex-drop-tools>input {

        width:100%

    }

    .ex-drop-tools .ex-ghost {

        flex:1

    }

    .ex .ex-cat {

        grid-template-columns:80px minmax(0,1fr) auto

    }

    .ex-cat em {

        display:none

    }

    }

    @media(max-width:620px) {

        .ex-dlg form:not(.ex-inline),.ex-facts {

            grid-template-columns:minmax(0,1fr)

        }

        .ex-line {

            grid-template-columns:repeat(3,minmax(0,1fr)) 36px

        }

        .ex-line input:first-child {

            grid-column:1/-1

        }

        .ex-dlg.drawer {

            border-radius:0

        }

        :is(.ex,.ex-dlg) input:not([type=hidden]),:is(.ex,.ex-dlg) select {

            font-size:16px

        }

    }

    @media(prefers-reduced-motion:reduce) {

        .ex *,.ex-dlg,.ex-dlg * {

            animation:none!important;
            transition:none!important

        }

    }

    @media print {

        #sidebar,.topbar,.ex-deco,.ex-rail,.ex-toolbar,.ex button,.ex form,.ex input {

            display:none!important

        }

        body,#mainContent {

            background:#fff!important;
            margin:0!important;
            padding:0!important

        }

        .ex,.ex * {

            color:#000!important;
            background:none!important;
            box-shadow:none!important;
            -webkit-backdrop-filter:none!important;
            backdrop-filter:none!important

        }

        .ex-shell,.ex-summary {

            display:block

        }

        .ex-drop-body {

            grid-template-rows:1fr!important

        }

        .ex-drop-clip {

            visibility:visible!important;
            opacity:1!important;
            transform:none!important;
            overflow:visible!important

        }

        .ex-chevron {

            display:none!important

        }

        .ex-drop-head {

            display:flex!important

        }

        .ex-scroll,.ex-ledger,.ex-total,.ex-split,.ex-cats,.ex-table {

            height:auto!important;
            max-height:none!important;
            overflow:visible!important

        }

    }
</style>

<div class="ex-deco" aria-hidden="true"><i></i><i></i><i></i></div>

<div class="ex">
<div class="ex-shell">
    <aside class="ex-glass ex-rail">
        <div><span class="ex-label">Finance</span><h2>Expenses &amp; Purchases</h2></div>
        <nav class="ex-nav">
        <?php foreach ($nav as $k => [$label, $path]): ?>
            <a href="?tab=<?= $k ?>" class="<?= $tab === $k ? 'on' : '' ?>"><?= $icon($path) ?><span><?= e($label) ?></span><?= $k === 'orders' && $waiting ? '<b title="Waiting for approval">' . $waiting . '</b>' : '' ?></a>
        <?php endforeach; ?>
        </nav>
        <?php if ($action && $canWrite): ?>
            <button type="button" class="ex-gold" data-dlg="<?= $action[0] ?>">+ <?= e($action[1]) ?></button>
        <?php endif; ?>
    </aside>

    <main class="ex-main">
<?php

    if ($tab === 'expenses') {

        if ($canWrite)

            $dialogs .= $dialog('dlg-expense', 'New entry', 'Record an expense', form('expense', select('Branch', 'branch', my_branches()) . field('Date', 'date', 'date', 'required', date('Y-m-d')) . select('Category', 'category', $CATS)
                . field('Amount (₱)', 'amount', 'number', 'required min="0.01" step="0.01" inputmode="decimal"') . select('Supplier (optional)', 'supplier', supplier_options(), '', '') . field('Description', 'description', 'text', 'required maxlength="255"'), 'Record expense'));

        $period = get_choice('period', ['daily' => 1, 'weekly' => 1, 'monthly' => 1], 'monthly');
        $anchor = new DateTime(get_date('date', date('Y-m-d')));

        $from = clone $anchor;
        $to = clone $anchor;

        if ($period === 'weekly') {

            $from->modify('-' . ($anchor->format('N') - 1) . ' days');
            $to = (clone $from)->modify('+6 days');
        
        }

        if ($period === 'monthly') {
            
            $from->modify('first day of this month');
            $to->modify('last day of this month');
        
        }

        $list = all(
            
            "SELECT x.*, s.name AS supplier
             FROM ft_expenses x
             LEFT JOIN ft_suppliers s ON s.id = x.supplier_id
             WHERE x.expense_date BETWEEN ? AND ? AND $w
             ORDER BY x.expense_date DESC, x.id DESC",
            array_merge([$from->format('Y-m-d'), $to->format('Y-m-d')], $p)

        );

        $cat = [];
        $br = [];
        $total = 0;

        foreach ($list as $x) {

            $total += $x['amount'];
            $cat[$x['category']] = ($cat[$x['category']] ?? 0) + $x['amount'];
            $br[$x['branch']] = ($br[$x['branch']] ?? 0) + $x['amount'];
        
        }
        
        arsort($cat);

        /* Nakaraan at susunod na period */
        $link = fn(string $per, string $date) => '?' . e(http_build_query(['tab' => 'expenses', 'period' => $per, 'date' => $date]));
        $unit = ['daily' => 'day', 'weekly' => 'week', 'monthly' => 'month'][$period];
        $base = $period === 'monthly' ? $from : $anchor; // iwas lampas sa buwan (hal. Jan 31)
        $prev = (clone $base)->modify("-1 $unit")->format('Y-m-d');
        $next = (clone $base)->modify("+1 $unit")->format('Y-m-d');
        $range = $period === 'daily' ? $from->format('F j, Y') : $from->format('M j') . ' – ' . $to->format('M j, Y');

        echo '<div class="ex-glass ex-toolbar"><div class="ex-group"><div class="ex-seg">';

        foreach ( [
            
            'daily' => 'Daily', 
            'weekly' => 'Weekly', 
            'monthly' => 'Monthly'
            
        ] as $k => $label)

            echo '<a class="' . ($period === $k ? 'on' : '') . '" href="' . $link($k, $anchor->format('Y-m-d')) . '">' . $label . '</a>';

        echo '</div><a class="ex-ghost ex-step" href="' . $link($period, $prev) . '" aria-label="Previous ' . $unit . '">‹</a>'
            . '<a class="ex-ghost ex-step" href="' . $link($period, $next) . '" aria-label="Next ' . $unit . '">›</a></div>'
            . '<form class="ex-group" method="get"><input type="hidden" name="tab" value="expenses"><input type="hidden" name="period" value="' . $period . '">'
            . '<input type="date" name="date" value="' . $anchor->format('Y-m-d') . '" aria-label="Report date"><button class="ex-ghost">Go</button></form></div>';

        /* Total at hati per category */
        echo '<div class="ex-summary"><section class="ex-glass ex-total"><div><span class="ex-label">Total expenses</span>'
            . '<strong class="ex-serif">' . $money($total) . '</strong><small>' . e($range) . ' · ' . count($list) . ' entr' . (count($list) === 1 ? 'y' : 'ies') . '</small></div>';
        
        if ($br) {

            echo '<div class="ex-branches">';

            foreach ($br as $k => $v) echo '<div><span class="ex-label">' . e(BRANCHES[$k] ?? $k) . '</span><b>' . $money($v) . '</b></div>';

            echo '</div>';
        
        }
        
        echo '</section><section class="ex-glass ex-split"><h3>Where it went</h3><div class="ex-cats">';
        
        foreach ($cat as $k => $v) {
            
            $share = round($v / $total * 100, 1);
            echo '<button type="button" class="ex-cat" data-cat="' . e($k) . '"><span>' . e($CATS[$k] ?? $k) . '</span><span class="ex-bar"><i style="width:' . $share . '%"></i></span><b>' . $money($v) . '</b><em>' . $share . '%</em></button>';
        
        }
        
        if (!$cat) 
            
            echo $empty('Nothing to break down yet.');
        
        echo '</div></section></div>';

        /* Ledger */
        $csv = [['Date', 'Branch', 'Category', 'Description', 'Supplier', 'Amount', 'Recorded by']];

        foreach ($list as $x)
            
            $csv[] = [$x['expense_date'], BRANCHES[$x['branch']] ?? $x['branch'], $CATS[$x['category']] ?? $x['category'], $x['description'], $x['supplier'] ?? '', $x['amount'], $x['recorded_by']];

        echo '<section class="ex-glass ex-drop">'
            . '<button type="button" class="ex-drop-head" aria-expanded="false" aria-controls="ledger-body"><span><h3>Ledger</h3><small>' . count($list) . ' entr' . (count($list) === 1 ? 'y' : 'ies') . ' · ' . $money($total) . '</small></span>'
            . '<span class="ex-chevron">' . $icon('<path d="m6 9 6 6 6-6"/>') . '</span></button>'
            . '<div class="ex-drop-body" id="ledger-body"><div class="ex-drop-clip"><div class="ex-drop-tools">'
            . '<input type="search" data-search placeholder="Search entries…" aria-label="Search entries">'
            . '<button type="button" class="ex-ghost" data-csv="' . e(json_encode($csv, JSON_INVALID_UTF8_SUBSTITUTE)) . '" data-file="expenses_' . $from->format('Y-m-d') . '_' . $to->format('Y-m-d') . '.csv">Export CSV</button>'
            . '<button type="button" class="ex-ghost" onclick="window.print()">Print</button></div><div class="ex-scroll ex-ledger">';

        foreach ($list as $x) {

            $label = $CATS[$x['category']] ?? $x['category'];
            $branch = BRANCHES[$x['branch']] ?? $x['branch'];
            $find = mb_strtolower(implode(' ', [$x['description'], $x['supplier'] ?? '', $label, $branch, $x['recorded_by']]));

            echo '<div class="ex-entry" data-item data-cat="' . e($x['category']) . '" data-text="' . e($find) . '">'
                . '<div class="ex-date"><b>' . e(dt($x['expense_date'], 'j')) . '</b><span>' . e(dt($x['expense_date'], 'M')) . '</span></div>'
                . '<div class="ex-what"><p>' . e($x['description']) . '</p><small>' . $chip($label) . '<span>' . e($branch) . ($x['supplier'] ? ' · ' . e($x['supplier']) : '') . ' · by ' . e($x['recorded_by']) . '</span></small></div>'
                . '<div class="ex-amt ex-serif">' . $money($x['amount']) . '</div>'
                . '<div class="ex-tail">' . ($ME['global'] && $canWrite ? btn('delete_expense', ['id' => $x['id']], 'Delete', 'danger', 'Delete this expense?') : '') . '</div></div>';
        
        }
        
        echo '<div class="ex-empty" data-none' . ($list ? ' hidden' : '') . '>' . ($list ? 'No entries match.' : 'No expenses in this period.') . '</div></div></div></div></section>';

    } elseif ($tab === 'orders') {

        $line = fn(bool $first) => '<div class="ex-line">'
            . '<input type="text" name="item[]" placeholder="Item name" aria-label="Item name" maxlength="150"' . ($first ? ' required' : '') . '>'
            . '<input type="number" name="qty[]" placeholder="Qty" aria-label="Quantity" min="0.01" step="0.01">'
            . '<input type="text" name="unit[]" placeholder="Unit" aria-label="Unit (kg, pack)" maxlength="20">'
            . '<input type="number" name="cost[]" placeholder="Cost ₱" aria-label="Unit cost in pesos" min="0" step="0.01">'
            . '<button type="button" class="ex-del" data-remove aria-label="Remove item">×</button></div>';

        if ($canWrite) {

            $lines = '<div class="ex-lines"><span class="ex-label">Items</span><div data-lines style="display:contents">' . $line(true) . '</div>'
                . '<div class="ex-row"><button type="button" class="ex-ghost" data-add>+ Add item</button><span>Estimated total: <b data-total>₱0.00</b></span></div></div>';

            $dialogs .= $dialog('dlg-po', 'Purchase request', 'New purchase order', form('create_po', select('Branch', 'branch', my_branches()) . select('Supplier', 'supplier', supplier_options()) . field('Expected delivery', 'expected_delivery', 'date', '') . field('Notes', 'notes', 'text', 'maxlength="255"') . $lines, 'Submit request'));
        
        }

        $list = all(

            "SELECT x.*, s.name AS supplier
             FROM ft_po x
             LEFT JOIN ft_suppliers s ON s.id = x.supplier_id
             WHERE $w
             ORDER BY CASE x.status WHEN 'submitted' THEN 1 WHEN 'approved' THEN 2 WHEN 'partial' THEN 2 ELSE 3 END, x.id DESC
             LIMIT 60", $p

        );

        if ($list) {

            echo '<div class="ex-glass ex-toolbar"><div class="ex-seg" style="flex-wrap:wrap">';
            
            foreach ( [
                
                '' => 'All', 
                'submitted' => 'Submitted', 
                'approved' => 'Approved', 
                'partial' => 'Partly received', 
                'received' => 'Received', 
                'rejected' => 'Rejected'
                
            ] as $k => $label)

                echo '<button type="button" class="' . ($k === '' ? 'on' : '') . '" data-status="' . $k . '">' . $label . '</button>';
            
            echo '</div><input type="search" data-search placeholder="Search PO or supplier…" aria-label="Search orders"></div>';
        
        }

        echo '<div class="ex-cards">';

        foreach ($list as $po) {

            $items = all('SELECT * FROM ft_po_items WHERE po_id = ? ORDER BY id', [(int)$po['id']]);
            $total = array_sum(array_map(fn($i) => $i['qty'] * $i['unit_cost'], $items));
            $got = array_sum(array_map(fn($i) => $i['received_qty'] * $i['unit_cost'], $items));
            $pct = $total > 0 ? min(100, round($got / $total * 100)) : ($po['status'] === 'received' ? 100 : 0);
            $no = $poNo($po['id']);
            $branch = BRANCHES[$po['branch']] ?? $po['branch'];
            $status = $chip($poLabel($po['status']), $POSTATUS[$po['status']] ?? '');
            $dlg = 'po-' . (int)$po['id'];

            echo '<article class="ex-glass ex-po" data-item data-state="' . e($po['status']) . '" data-text="' . e(mb_strtolower("$no {$po['supplier']} $branch")) . '">'
                . '<div class="ex-row"><span class="ex-label">' . $no . '</span>' . $status . '</div>'
                . '<div><h3>' . e($po['supplier']) . '</h3><small>' . e($branch) . ' · ' . count($items) . ' item' . (count($items) === 1 ? '' : 's') . ($po['expected_date'] ? ' · due ' . e(dt($po['expected_date'], 'M j')) : '') . '</small></div>'
                . '<div class="ex-amt ex-serif">' . $money($total) . '</div>'
                . '<div><div class="ex-bar"><i style="width:' . $pct . '%"></i></div><small>' . $pct . '% received</small></div>'
                . '<button type="button" class="ex-ghost ex-push" data-dlg="' . $dlg . '">View order</button></article>';

            /* Detalye sa drawer */
            $canRecv = $canWrite && isset(my_branches()[$po['branch']]) && in_array($po['status'], ['approved', 'partial'], true);
            $fid = 'recv' . (int)$po['id'];

            $body = '<div class="ex-row">' . $status . '<span class="ex-amt ex-serif">' . $money($total) . '</span></div><dl class="ex-facts">';

            foreach ( [
                
                'Branch' => $branch, 
                'Requested by' => $po['created_by'], 
                'Date' => dt($po['created_at'], 'M j, Y'),
                'Expected' => $po['expected_date'] ? dt($po['expected_date'], 'M j, Y') : '—', 
                'Decided by' => $po['decided_by'] ?: '—'] as $k => $v)

                $body .= '<div><dt class="ex-label">' . $k . '</dt><dd>' . e($v) . '</dd></div>';

            $body .= '</dl>';

            if ($po['notes']) 
                
                $body .= '<p class="ex-note">' . e($po['notes']) . '</p>';

            foreach ($items as $it) {

                $left = round($it['qty'] - $it['received_qty'], 2);
                $done = $it['qty'] > 0 ? min(100, round($it['received_qty'] / $it['qty'] * 100)) : 0;

                $body .= '<div class="ex-item"><div class="ex-row"><b>' . e($it['item_name']) . '</b><span>' . $money($it['qty'] * $it['unit_cost']) . '</span></div>'
                    . '<div class="ex-bar"><i style="width:' . $done . '%"></i></div>'
                    . '<small>Ordered ' . e((float)$it['qty'] . ' ' . $it['unit']) . ' at ' . $money($it['unit_cost']) . ' · received ' . e((float)$it['received_qty'] . ' ' . $it['unit']) . '</small>'
                    . ($canRecv && $left > 0 ? '<input type="number" form="' . $fid . '" name="recv[' . (int)$it['id'] . ']" min="0" max="' . $left . '" step="0.01" placeholder="Receive now (up to ' . $left . ')" aria-label="Quantity received now for ' . e($it['item_name']) . '">' : '')
                    . '</div>';

            }

            if ($canRecv)
                
                $body .= '<div class="ex-actions"><button type="button" class="ex-ghost" data-fill="' . $fid . '">Fill all remaining</button>'
                    . '<form class="ex-inline" method="post" id="' . $fid . '">' . hidden('receive', ['id' => $po['id']]) . '<button class="ex-gold">Verify and record delivery</button></form></div>';

            if ($po['status'] === 'submitted')

                $body .= $ME['global'] && $canWrite
                    ? '<div class="ex-actions">' . btn('decide_po', ['id' => $po['id'], 'decision' => 'approved'], 'Approve', 'primary') . btn('decide_po', ['id' => $po['id'], 'decision' => 'rejected'], 'Reject', 'danger', 'Reject this order?') . '</div>'
                    : '<p class="ex-note">Waiting for administrator approval.</p>';

            $dialogs .= $dialog($dlg, $no, (string)$po['supplier'], $body, 'drawer');

        }

        echo '</div><div class="ex-empty" data-none' . ($list ? ' hidden' : '') . '>' . ($list ? 'No orders match.' : 'No purchase orders yet. Add a supplier first, then create an order.') . '</div>';

    } elseif ($tab === 'suppliers') {

        $fields = fn($s) => field('Supplier name', 'name', 'text', 'required maxlength="150"', $s['name'] ?? '') . field('Contact person', 'contact_person', 'text', '', $s['contact'] ?? '') . field('Phone', 'phone', 'tel', '', $s['phone'] ?? '') . field('Email', 'email', 'email', '', $s['email'] ?? '') . field('Address', 'address', 'text', '', $s['address'] ?? '');

        if ($canWrite)

            $dialogs .= $dialog('dlg-supplier', 'Directory', 'Add supplier', form('supplier', $fields(null), 'Add supplier'));

        $list = all('SELECT * FROM ft_suppliers ORDER BY active DESC, name');
        $active = count(array_filter($list, fn($s) => $s['active']));

        echo '<div class="ex-glass ex-toolbar"><span>' . $chip("$active active", 'good') . ' ' . $chip((count($list) - $active) . ' inactive') . '</span>'
            . '<input type="search" data-search placeholder="Search suppliers…" aria-label="Search suppliers"></div><div class="ex-cards">';

        foreach ($list as $s) {

            $dlg = 'sup-' . (int)$s['id'];

            echo '<article class="ex-glass ex-sup' . ($s['active'] ? '' : ' off') . '" data-item data-text="' . e(mb_strtolower(implode(' ', [$s['name'], $s['contact'], $s['phone'], $s['email'], $s['address']]))) . '">'
                . '<div class="ex-row" style="justify-content:flex-start"><span class="ex-face">' . $initial($s['name']) . '</span><div><h3 title="' . e($s['name']) . '">' . e($s['name']) . '</h3><small>' . ($s['active'] ? 'Active' : 'Inactive') . '</small></div></div>'
                . '<dl>';

            foreach ( [
                
                'Contact' => $s['contact'], 
                'Phone' => $s['phone'], 
                'Email' => $s['email'], 
                'Address' => $s['address']
                
            ] as $k => $v)

                echo '<dt>' . $k . '</dt><dd title="' . e($v) . '">' . e($v ?: '—') . '</dd>';

            echo '</dl>';

            if ($canWrite) {

                echo '<div class="ex-actions ex-push"><button type="button" class="ex-ghost" data-dlg="' . $dlg . '">Edit</button>'
                    . btn('toggle_supplier', ['id' => $s['id']], $s['active'] ? 'Deactivate' : 'Activate') . '</div>';
                
                $dialogs .= $dialog($dlg, 'Edit supplier', (string)$s['name'], form('supplier', $fields($s), 'Save', ['id' => $s['id']]), 'drawer');
            
            }
            
            echo '</article>';
        
        }

        echo '</div><div class="ex-empty" data-none' . ($list ? ' hidden' : '') . '>' . ($list ? 'No suppliers match.' : 'No suppliers yet.') . '</div>';

    } else {

        $opts = ['0' => 'All suppliers'] + array_slice(supplier_options(), 1, null, true);
        $sid = (int)($_GET['supplier'] ?? 0);

        echo '<form class="ex-glass ex-toolbar" method="get"><input type="hidden" name="tab" value="history"><div class="ex-group">' . select('Supplier', 'supplier', $opts, $sid, '') . '<button class="ex-ghost">View</button></div></form>';

        $extra = $sid ? ' AND x.supplier_id = ?' : '';
        $args = $sid ? array_merge($p, [$sid]) : $p;

        $list = all(
            "SELECT x.id, x.branch, x.status, x.created_at, s.name AS supplier,
                    SUM(i.qty * i.unit_cost) AS ordered, SUM(i.received_qty * i.unit_cost) AS received
             FROM ft_po x
             JOIN ft_po_items i ON i.po_id = x.id
             LEFT JOIN ft_suppliers s ON s.id = x.supplier_id
             WHERE x.status <> 'rejected' AND $w $extra
             GROUP BY x.id, x.branch, x.status, x.created_at, s.name
             ORDER BY x.id DESC", $args
        );

        $paid = all(
            "SELECT x.*, s.name AS supplier
             FROM ft_expenses x
             JOIN ft_suppliers s ON s.id = x.supplier_id
             WHERE $w $extra
             ORDER BY x.expense_date DESC", $args
        );

        echo '<div class="ex-kpis">';

        foreach ( [
            
            'Purchase orders' => count($list),
            'Value ordered' => peso(array_sum(array_column($list, 'ordered'))),
            'Value received' => peso(array_sum(array_column($list, 'received'))),
            'Paid to supplier' => peso(array_sum(array_column($paid, 'amount')))
            
        ] as $label => $v)
            
            echo '<div class="ex-glass ex-kpi"><span class="ex-label">' . $label . '</span><b class="ex-serif">' . e($v) . '</b></div>';
        
        echo '</div>';

        echo '<section class="ex-glass ex-panel"><div class="ex-head"><h3>Purchase records</h3></div>';
        
        if ($list) {

            echo '<div class="ex-table"><table><thead><tr><th>Order</th><th>Date</th><th>Supplier</th><th>Branch</th><th class="num">Ordered</th><th class="num">Received</th><th>Status</th></tr></thead><tbody>';
            
            foreach ($list as $o)
                
                echo '<tr><td>' . $poNo($o['id']) . '</td><td>' . e(dt($o['created_at'], 'M j, Y')) . '</td><td>' . e($o['supplier']) . '</td><td>' . e(BRANCHES[$o['branch']] ?? $o['branch']) . '</td><td class="num">' . $money($o['ordered']) . '</td><td class="num">' . $money($o['received']) . '</td><td>' . $chip($poLabel($o['status']), $POSTATUS[$o['status']] ?? '') . '</td></tr>';
            
            echo '</tbody></table></div>';
        
        } else echo $empty('No purchases yet.');
        
        echo '</section>';

        echo '<section class="ex-glass ex-panel"><div class="ex-head"><h3>Supplier transactions</h3><span class="ex-label">Recorded expenses</span></div>';
        
        if ($paid) {
            
            echo '<div class="ex-table"><table><thead><tr><th>Date</th><th>Supplier</th><th>Description</th><th class="num">Amount</th></tr></thead><tbody>';
            
            foreach ($paid as $x)
                
                echo '<tr><td>' . e(dt($x['expense_date'], 'M j, Y')) . '</td><td>' . e($x['supplier']) . '</td><td>' . e($x['description']) . '</td><td class="num">' . $money($x['amount']) . '</td></tr>';
            
            echo '</tbody></table></div>';
        
        } else echo $empty('No supplier expenses yet.');
        
        echo '</section>';
    
    }

?>
    </main>
</div>
</div>
<?= $dialogs ?>
<script>

/* ── Gitnang-gitna sa tabi ng sidebar ── */
(() => {

    const box = document.querySelector('.ex');
    const set = (prop, value) => box.style.setProperty(prop, value, 'important');

    const center = () => {
        
        const side = document.getElementById('sidebar')?.getBoundingClientRect();
        const left = side && side.right > 0 && side.right < innerWidth / 2 ? side.right : 0;
        const right = document.documentElement.clientWidth;

        set('width', Math.min(1180, right - left - (right - left > 700 ? 48 : 24)) + 'px');
        set('margin-left', '0px');
        set('margin-right', '0px');
        
        const r = box.getBoundingClientRect();
        
        set('margin-left', (left + right - r.left - r.right) / 2 + 'px');

        // patayo
        const bar = document.querySelector('.topbar')?.getBoundingClientRect();
        const top = box.getBoundingClientRect().top + scrollY;
        const gap = Math.max(0, top - (bar ? bar.bottom + scrollY : 0));

        set('min-height', Math.max(0, innerHeight - top - gap) + 'px');
        set('display', 'flex');
        set('flex-direction', 'column');
        set('justify-content', 'center');
    
    };
    
    center();
    
    addEventListener('resize', center);
    addEventListener('load', center);
    
    const side = document.getElementById('sidebar');
    
    if (side) 
    
        new ResizeObserver(center).observe(side);

}

)

();

    /* ── Popup at drawer ── */
    document.querySelectorAll('[data-dlg]').forEach(b =>
        
        b.addEventListener('click', () => document.getElementById(b.dataset.dlg)?.showModal()));
    
    document.querySelectorAll('.ex-dlg').forEach(d => {

        d.querySelector('[data-close]').addEventListener('click', () => d.close());
        
        // isara lang kapag sa labas nagsimula ang pindot, para hindi mawala ang tina-type
        let outside = false;
        
        d.addEventListener('pointerdown', e => outside = e.target === d);
        d.addEventListener('click', e => { if (outside && e.target === d) d.close(); });
    
    }

    );

    /* ── Ledger dropdown (natatandaan kung bukas, kahit mag-reload) ── */
    (() => {

        const drop = document.querySelector('.ex-drop');
        
        if (!drop) return;
        
        const head = drop.querySelector('.ex-drop-head');
        
        const toggle = open => {
            
            drop.classList.toggle('open', open);
            head.setAttribute('aria-expanded', open);
            
            try { 
                
                sessionStorage.setItem('exLedger', open ? '1' : ''); 
            
            } catch (x) {}
        
        };

        head.addEventListener('click', () => toggle(!drop.classList.contains('open')));
        
        // kapag pinili ang category, buksan agad ang ledger
        document.querySelectorAll('.ex-cat').forEach(b => b.addEventListener('click', () => toggle(true)));
        
        try { 
            
            if (sessionStorage.getItem('exLedger')) 
                
                toggle(true); 
            
        } catch (x) {}
    
    }

    )
    
    ();

    /* ── Cancel + Save na magkatabi sa ibaba ng bawat form ── */
    document.querySelectorAll('.ex-dlg form:not(.ex-inline)').forEach(form => {

        const submit = form.querySelector(':scope > button:not([type="button"])');
        
        if (!submit) 
            
            return;
        
        const foot = document.createElement('div');
        const cancel = document.createElement('button');
        
        foot.className = 'ex-foot';
        
        cancel.type = 'button';
        cancel.className = 'ex-ghost';
        cancel.textContent = 'Cancel';
        cancel.addEventListener('click', () => form.closest('dialog').close());
        
        foot.append(cancel, submit);
        form.appendChild(foot);
    
    }

    );

    /* ── Search at filter ── */
    (() => {

        const search = document.querySelector('[data-search]');
        const none = document.querySelector('[data-none]');
        const items = [...document.querySelectorAll('[data-item]')];
        
        let status = '', cat = '';
        
        const apply = () => {
            
            if (!items.length) 
                
                return;
            
            const q = (search?.value || '').trim().toLowerCase();

            items.forEach(i => i.hidden = !(i.dataset.text.includes(q)
                && (!status || i.dataset.state === status) && (!cat || i.dataset.cat === cat)));
            
            if (none) 
                
                none.hidden = items.some(i => !i.hidden);

        };

        search?.addEventListener('input', apply);

        document.querySelectorAll('[data-status]').forEach(b => b.addEventListener('click', () => {
            
            status = b.dataset.status;
            
            document.querySelectorAll('[data-status]').forEach(x => x.classList.toggle('on', x === b));
            
            apply();
        
        }
    
        )
    
        );

        document.querySelectorAll('.ex-cat').forEach(b => b.addEventListener('click', () => {
            
            cat = cat === b.dataset.cat ? '' : b.dataset.cat;
            
            document.querySelectorAll('.ex-cat').forEach(x => x.classList.toggle('on', x.dataset.cat === cat));
            
            apply();
        
        }
    
        )
    
        );

    }

    )
    
    ();

    /* ── Mga item ng purchase order ── */
    (() => {

        const dlg = document.getElementById('dlg-po');
        
        if (!dlg) 
            
            return;
        
        const lines = dlg.querySelector('[data-lines]');
        const blank = lines.firstElementChild.cloneNode(true);
        
        blank.querySelector('input').required = false;
        
        const total = () => {
            
            let sum = 0;
            
            lines.querySelectorAll('.ex-line').forEach(l => {
                
                if (l.querySelector('[name="item[]"]').value.trim())
                    
                    sum += (+l.querySelector('[name="qty[]"]').value || 0) * (+l.querySelector('[name="cost[]"]').value || 0);
            
            }
        
            );

            dlg.querySelector('[data-total]').textContent = '₱' + sum.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        
        };

        dlg.querySelector('[data-add]').addEventListener('click', () => {

            const row = blank.cloneNode(true);
            
            lines.appendChild(row);
            
            row.querySelector('input').focus();
        
        }
    
        );

        lines.addEventListener('click', e => {
            
            const b = e.target.closest('[data-remove]');
            
            if (b && lines.children.length > 1) {
                
                b.parentElement.remove();
                
                lines.firstElementChild.querySelector('input').required = true;
                
                total();
            
            }
        
        }
    
        );

        lines.addEventListener('input', total);
    
    }

    )
    
    ();

    document.querySelectorAll('[data-fill]').forEach(b => b.addEventListener('click', () =>
        document.querySelectorAll(`input[form="${b.dataset.fill}"]`).forEach(i => i.value = i.max)));

    /* ── Iwas doble-pindot sa pag-record ng delivery ── */
    document.querySelectorAll('form[id^="recv"]').forEach(f => f.addEventListener('submit', e => {

        if (f.dataset.sent) 
            
            e.preventDefault();
        
        f.dataset.sent = '1';
    
    }

    )

    );

    /* ── Export CSV ── */
    document.querySelector('[data-csv]')?.addEventListener('click', e => {

        // nilalagyan ng ' ang nagsisimula sa = + - @ para hindi tumakbo bilang formula sa Excel
        const cell = v => '"' + String(v).replace(/^[=+\-@\t\r]/, "'$&").replace(/"/g, '""') + '"';
        const text = JSON.parse(e.currentTarget.dataset.csv).map(r => r.map(cell).join(',')).join('\r\n');
        const a = document.createElement('a');
        
        a.href = URL.createObjectURL(new Blob(['\ufeff' + text], { type: 'text/csv' }));
        a.download = e.currentTarget.dataset.file;
        
        a.click();
        
        URL.revokeObjectURL(a.href);
    
    }
    
    );
    
</script>
<?php
    layout_end();