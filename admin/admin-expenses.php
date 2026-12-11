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

    tabs( [
        
        'expenses' => 'Expenses & reports', 
        'orders' => 'Purchase orders', 
        'suppliers' => 'Suppliers', 
        'history' => 'Purchase history'
        
    ], $tab);

    [$w, $p] = ['1=1', []]; // lahat ay nakakakita

    if ($tab === 'expenses') {

        panel('+ Record an expense', form('expense', select('Branch', 'branch', my_branches()) . field('Date', 'date', 'date', 'required', date('Y-m-d')) . select('Category', 'category', $CATS)
            . field('Amount (₱)', 'amount', 'number', 'required min="0.01" step="0.01" inputmode="decimal"') . select('Supplier (optional)', 'supplier', supplier_options(), '', '') . field('Description', 'description', 'text', 'required maxlength="255"'), 'Record expense'));
        
        $period = get_choice('period', [
            
            'daily' => 1, 
            'weekly' => 1, 
            'monthly' => 1
            
        ], 'monthly');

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
        
        echo '<form class="row" method="get"><input type="hidden" name="tab" value="expenses">' . select('Report', 'period', ['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly'], $period, '') . field('Date', 'date', 'date', '', $anchor->format('Y-m-d')) . '<button class="btn">Generate</button><button type="button" class="btn" onclick="window.print()">Print</button></form>';
        
        heading('Expense report: ' . $from->format('M j') . ' – ' . $to->format('M j, Y'));

        $list = all(
            
            " SELECT x.*, s.name 
              AS supplier 
              FROM ft_expenses x 
              LEFT JOIN ft_suppliers s 
              ON s.id = x.supplier_id 
              WHERE x.expense_date 
              BETWEEN ? AND ? AND $w 
              ORDER BY x.expense_date 
              DESC, x.id DESC", array_merge([$from->format('Y-m-d'), $to->format('Y-m-d')], $p)
              
        );

        $cat = []; 
        $br = []; 
        $total = 0;

        foreach ($list as $x) { 
            
            $total += $x['amount']; $cat[$x['category']] = ($cat[$x['category']] ?? 0) + $x['amount']; 
            $br[$x['branch']] = ($br[$x['branch']] ?? 0) + $x['amount']; 
            
        }

        $cards = ['Total expenses' => peso($total)];

        foreach ($br as $k => $v) 
            
            $cards[BRANCHES[$k] ?? $k] = peso($v);

        stats($cards);
        arsort($cat);
        $rows = [];
        
        foreach ($cat as $k => $v) $rows[] = [e($CATS[$k] ?? $k), e(peso($v)), e(round($v / $total * 100, 1) . '%')];
        
        if ($rows) table(['Category', 'Amount', 'Share'], $rows);

        $rows = [];

        foreach ($list as $x) $rows[] = [
            
            e(dt($x['expense_date'], 'M j, Y')), 
            e(BRANCHES[$x['branch']] ?? $x['branch']), 
            pill($CATS[$x['category']] ?? $x['category']), 
            e($x['description']) . '<small>' . e($x['supplier'] ?? '') . '</small>', 
            e(peso($x['amount'])), 
            e($x['recorded_by']),
            $ME['global'] ? btn('delete_expense', ['id' => $x['id']], 'Delete', 'danger', 'Delete this expense?') : '—'
            
        ];

        table( [
            
            'Date', 
            'Branch', 
            'Category', 
            'Description', 
            'Amount', 
            'Recorded by', 
            'Action'
            
        ], $rows, 'No expenses in this period.');

    } elseif ($tab === 'orders') {

        $lines = '';

        for ($i = 0; $i < 6; $i++) 
            
            $lines .= '<div class="wide grid">' . field('Item ' . ($i + 1), 'item[]', 'text', $i ? 'maxlength="150"' : 'required maxlength="150"') . field('Quantity', 'qty[]', 'number', 'min="0.01" step="0.01"') . field('Unit (kg, pack…)', 'unit[]', 'text', 'maxlength="20"') . field('Unit cost (₱)', 'cost[]', 'number', 'min="0" step="0.01"') . '</div>';
        
            panel('+ Create purchase order', form('create_po', select('Branch', 'branch', my_branches()) . select('Supplier', 'supplier', supplier_options()) . field('Expected delivery', 'expected_delivery', 'date', '') . field('Notes', 'notes', 'text', 'maxlength="255"') . $lines, 'Submit request'));

        $list = all(
            
            " SELECT x.*, s.name 
              AS supplier 
              FROM ft_po x 
              LEFT JOIN ft_suppliers s 
              ON s.id = x.supplier_id 
              WHERE $w 
              ORDER BY CASE x.status 
              WHEN 'submitted' 
              THEN 1 
              WHEN 'approved' 
              THEN 2 
              WHEN 'partial' 
              THEN 2 
              ELSE 3 END, x.id 
              DESC LIMIT 60", $p
              
        );

        if (!$list) 
            
            echo '<div class="empty">No purchase orders yet. Add a supplier first, then create an order.</div>';

        foreach ($list as $po) {

            $items = all('SELECT * FROM ft_po_items WHERE po_id = ? ORDER BY id', [(int)$po['id']]);
            $total = array_sum(array_map(fn($i) => $i['qty'] * $i['unit_cost'], $items));

            echo '<article class="item"><h3>PO-' . str_pad($po['id'], 4, '0', STR_PAD_LEFT) . ' · ' . e($po['supplier']) . ' ' . pill($po['status'] === 'partial' ? 'Partly received' : ucfirst($po['status']), $POSTATUS[$po['status']]) . '</h3>';
            echo '<small>' . e(BRANCHES[$po['branch']]) . ' · by ' . e($po['created_by']) . ' on ' . e(dt($po['created_at'], 'M j, Y')) . ($po['expected_date'] ? ' · expected ' . e(dt($po['expected_date'], 'M j')) : '') . ($po['decided_by'] ? ' · decided by ' . e($po['decided_by']) : '') . ' · Total ' . e(peso($total)) . '</small>';

            if ($po['notes']) 
                
                echo '<p>' . e($po['notes']) . '</p>';

            $canRecv = !readonly_page() && isset(my_branches()[$po['branch']]) && in_array($po['status'], ['approved', 'partial'], true);
            $rows = []; 
            $fid = 'recv' . (int)$po['id'];

            foreach ($items as $it) {

                $left = round($it['qty'] - $it['received_qty'], 2);
                $row = [e($it['item_name']), e((float)$it['qty'] . ' ' . $it['unit']), e(peso($it['unit_cost'])), e((float)$it['received_qty'] . ' ' . $it['unit'])];
                $row[] = $canRecv && $left > 0 ? '<input type="number" form="' . $fid . '" name="recv[' . (int)$it['id'] . ']" min="0" max="' . $left . '" step="0.01" placeholder="up to ' . $left . '" aria-label="Quantity received now">' : '—';
                $rows[] = $row;

            }

            table( [
                
                'Item', 
                'Ordered', 
                'Unit cost', 
                'Received', 
                'Receive now'
                
            ], $rows);

            if ($canRecv) 
                
                echo '<form method="post" id="' . $fid . '">' . hidden('receive', ['id' => $po['id']]) . '<button class="btn primary">Verify and record delivery</button></form>';

            if ($po['status'] === 'submitted') 
                
                echo $ME['global'] ? '<div>' . btn('decide_po', ['id' => $po['id'], 'decision' => 'approved'], 'Approve', 'primary') . btn('decide_po', ['id' => $po['id'], 'decision' => 'rejected'], 'Reject', 'danger', 'Reject this order?') . '</div>' : '<small>Waiting for administrator approval.</small>';

            echo '</article>';

        }

    } elseif ($tab === 'suppliers') {

        $fields = fn($s) => field('Supplier name', 'name', 'text', 'required maxlength="150"', $s['name'] ?? '') . field('Contact person', 'contact_person', 'text', '', $s['contact'] ?? '') . field('Phone', 'phone', 'tel', '', $s['phone'] ?? '') . field('Email', 'email', 'email', '', $s['email'] ?? '') . field('Address', 'address', 'text', '', $s['address'] ?? '');
        
        panel('+ Add supplier', form('supplier', $fields(null), 'Add supplier'));
        
        $rows = [];

        foreach (all('SELECT * FROM ft_suppliers ORDER BY active DESC, name') as $s)

            $rows[] = [
                
                '<b>' . e($s['name']) . '</b> ' . ($s['active'] ? '' : pill('Inactive')), 
                
                e($s['contact'] ?: '—'), 
                e($s['phone'] ?: '—') . '<small>' . e($s['email']) . '</small>', 
                e($s['address'] ?: '—'),

                (drop('Edit', form('supplier', $fields($s), 'Save', ['id' => $s['id']])) . btn('toggle_supplier', ['id' => $s['id']], $s['active'] ? 'Deactivate' : 'Activate')) ?: '—'
                
            ];
        
        table( [
            
            'Supplier', 
            'Contact', 
            'Phone / Email', 
            'Address', 
            'Action'
            
        ], $rows, 'No suppliers yet.');

    } else {

        $opts = ['0' => 'All suppliers'] + array_slice(supplier_options(), 1, null, true);
        $sid = (int)($_GET['supplier'] ?? 0);

        echo '<form class="row" method="get"><input type="hidden" name="tab" value="history">' . select('Supplier', 'supplier', $opts, $sid, '') . '<button class="btn">View</button></form>';
        
        $extra = $sid ? ' AND x.supplier_id = ?' : ''; 
        $args = $sid ? array_merge($p, [$sid]) : $p;

        $list = all(
            
            " SELECT x.id, x.branch, x.status, x.created_at, s.name 
              AS supplier, SUM(i.qty * i.unit_cost) 
              AS ordered, SUM(i.received_qty * i.unit_cost) 
              AS received
              FROM ft_po x 
              JOIN ft_po_items i 
              ON i.po_id = x.id 
              LEFT JOIN ft_suppliers s 
              ON s.id = x.supplier_id 
              WHERE x.status <> 'rejected' 
              AND $w $extra 
              GROUP BY x.id, x.branch, x.status, x.created_at, s.name 
              ORDER BY x.id DESC", $args
              
        );

        $paid = all(
            
            " SELECT x.*, s.name 
              AS supplier 
              FROM ft_expenses x 
              JOIN ft_suppliers s 
              ON s.id = x.supplier_id 
              WHERE $w $extra 
              ORDER BY x.expense_date DESC", $args
              
        );

        stats( [
            
            'Purchase orders' => count($list), 
            'Value ordered' => peso(array_sum(array_column($list, 'ordered'))), 
            'Value received' => peso(array_sum(array_column($list, 'received'))), 
            'Expenses paid to supplier' => peso(array_sum(array_column($paid, 'amount')))
            
        ]
        
        );

        $rows = [];
        
        foreach ($list as $o) 
            
            $rows[] = ['PO-' . str_pad($o['id'], 4, '0', STR_PAD_LEFT), e(dt($o['created_at'], 'M j, Y')), e($o['supplier']), e(BRANCHES[$o['branch']]), e(peso($o['ordered'])), e(peso($o['received'])), pill(ucfirst($o['status']), $POSTATUS[$o['status']])];
        
        heading('Purchase records');

        table( [
            
            'Order', 
            'Date', 
            'Supplier', 
            'Branch', 
            'Ordered', 
            'Received', 
            'Status'
            
        ], $rows, 'No purchases yet.');

        $rows = [];
        
        foreach ($paid as $x) 
            
            $rows[] = [e(dt($x['expense_date'], 'M j, Y')), e($x['supplier']), e($x['description']), e(peso($x['amount']))];

        heading('Supplier transactions (recorded expenses)');

        table( [
            
            'Date', 
            'Supplier', 
            'Description', 
            'Amount'
            
        ], $rows, 'No supplier expenses yet.');

    }
    
    layout_end();