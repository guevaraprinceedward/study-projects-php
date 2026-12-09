<?php

    require_once __DIR__ . '/feat-core.php';

    function session_or_fail(int $id): array {
        
        global $ME;
        
        [$w, $p] = scope('branch');
        
        $s = one(
            
            "SELECT * FROM ft_cash_sessions 
            WHERE id = ? 
            AND $w", array_merge([$id], $p)
            
        );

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

    handle( [

        'open' => function () use ($ME) {

            $branch = check_branch(in_str('branch', 20));
            $opening = in_num('opening_balance');

            if (one('SELECT id FROM ft_cash_sessions WHERE open_key = ?', [$branch])) 
                
                throw new UserError('This branch already has an open drawer. Close it first.');
                
                run('INSERT INTO ft_cash_sessions (branch, cashier_admin_id, cashier_name, opening, opened_at, open_key) 
                     VALUES (?, ?, ?, ?, NOW(), ?)', [$branch, $ME['id'], $ME['name'], $opening, $branch]);
            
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
                
            ]
                
            );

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
            
                run('UPDATE ft_cash_sessions 
                     SET closed_at = NOW(), cash_sales = ?, expected = ?, counted = ?, difference = ?, remarks = ?, closed_by = ?, open_key = NULL WHERE id = ? 
                     AND closed_at IS NULL',
                
                    [$m['sales'], $m['expected'], $counted, $diff, $remarks, $ME['name'], (int)$s['id']]
                    
                );
            
                return 'Drawer closed and reconciled.';
        },

    ]
    
    );

    layout_start('Cash Drawer');

    // Ang Daily cash report at Discrepancies ay nasa Reports → Cash Reports na
    echo '<div><a class="btn" href="admin-cash-reports.php">View cash reports &amp; discrepancies →</a></div>';

    [$w, $p] = ['1=1', []]; // lahat ay nakakakita

    panel('+ Open a cash drawer', form('open', select('Branch', 'branch', my_branches()) . field('Opening cash balance (₱)', 'opening_balance', 'number', 'required min="0" step="0.01" inputmode="decimal"'), 'Open drawer'));
    
    $open = all(
        
        "SELECT * FROM ft_cash_sessions 
         WHERE closed_at IS NULL 
         AND $w 
         ORDER BY opened_at", $p
         
    );

    if (!$open) echo '<div class="empty">No open drawer.</div>';
    
    foreach ($open as $s) {

        try { 
            
            $m = summary($s); 
            
        } catch (UserError $ex) { 
            
            echo '<div class="flash err">' . e($ex->getMessage()) . '</div>'; 
            
            continue; 
            
        }

        heading(BRANCHES[$s['branch']] . ' · ' . $s['cashier_name']);

        echo '<small>Opened ' . e(dt($s['opened_at'])) . '</small>';
        
        stats( [
            
            'Opening balance' => peso($s['opening']), 
            'Cash sales' => peso($m['sales']), 
            'Other cash in' => peso($m['in']), 
            'Withdrawals' => peso($m['out']), 
            'Expected in drawer' => peso($m['expected'])
            
        ]
        
        );

        $canAct = !readonly_page() && (($ME['manager'] && isset(my_branches()[$s['branch']])) || (int)$s['cashier_admin_id'] === $ME['id']);
        
        if ($canAct) {

            $types = ['in' => 'Cash received (not from orders)'] + ($ME['manager'] ? ['out' => 'Withdrawal / cash release'] : []);

            panel('Record cash in' . ($ME['manager'] ? ' or withdrawal' : ''), form('move', select('Type', 'type', $types) . field('Amount (₱)', 'amount', 'number', 'required min="0.01" step="0.01" inputmode="decimal"') . field('Reason', 'reason', 'text', 'required maxlength="255"'), 'Record', ['id' => $s['id']]));
            panel('Count cash and close drawer', form('close', field('Actual cash counted (₱)', 'counted_cash', 'number', 'required min="0" step="0.01" inputmode="decimal"') . field('Remarks (required if over or short)', 'remarks', 'textarea', ''), 'Close drawer', ['id' => $s['id']], 'data-confirm="Close this drawer? You cannot reopen it."'));
        
        }

        $rows = [];
        
        foreach (all(
            
            'SELECT * FROM ft_cash_moves 
             WHERE session_id = ? 
             ORDER BY id DESC', [(int)$s['id']]) as $mv)

            $rows[] = [
                
                e(dt($mv['created_at'])), 
                pill($mv['kind'] === 'in' ? 'Cash in' : 'Withdrawal', $mv['kind'] === 'in' ? 'good' : 'bad'), 
                e(peso($mv['amount'])), 
                e($mv['reason']), 
                e($mv['recorded_by'])
                
            ];

        
        table( [
            
            'Time', 
            'Type', 
            'Amount', 
            'Reason', 
            'Recorded by'
            
        ], $rows, 'No manual cash movements yet.'
        
        );
    
    }

    layout_end();