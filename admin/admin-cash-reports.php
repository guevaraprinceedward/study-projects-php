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

    layout_start('Cash Reports');
    
    tabs( [
        
        'reports' => 'Daily cash report', 
        'discrepancy' => 'Discrepancies'
        
    ], $tab
    
    );

    [$w, $p] = ['1=1', []]; // lahat ay nakakakita

    $disc = $tab === 'discrepancy';
    $from = get_date('from', $disc ? date('Y-m-01') : date('Y-m-d'));
    $to = get_date('to', date('Y-m-d'));

    echo '<form class="row" method="get"><input type="hidden" name="tab" value="' . e($tab) . '">' . field('From', 'from', 'date', '', $from) . field('To', 'to', 'date', '', $to) . '<button class="btn">View</button><button type="button" class="btn" onclick="window.print()">Print</button> <a class="btn" href="admin-cash.php">← Cash Drawer</a></form>';
    $extra = $disc ? ' AND ABS(difference) >= 0.01' : '';

    $list = all(
        
        "SELECT * FROM ft_cash_sessions 
         WHERE closed_at IS NOT NULL 
         AND DATE(closed_at) BETWEEN ? AND ? AND $w $extra 
         ORDER BY closed_at DESC", array_merge([$from, $to], $p)
         
    );

    $sum = fn($k) => array_sum(array_map(fn($s) => (float)$s[$k], $list));
    $short = array_sum(array_map(fn($s) => min(0, (float)$s['difference']), $list));
    $over = array_sum(array_map(fn($s) => max(0, (float)$s['difference']), $list));
    
    stats( [
        
        'Closed drawers' => count($list), 
        'Cash sales' => peso($sum('cash_sales')), 
        'Total short' => peso(abs($short)), 
        'Total over' => peso($over)
        
    ]
    
    );

    if (!$disc) {

        $by = [];
        foreach ($list as $s) {

            $k = date('Y-m-d', strtotime($s['closed_at'])) . '|' . $s['branch'];

            $by[$k] = $by[$k] ?? [
                
                'n' => 0, 
                'sales' => 0, 
                'counted' => 0, 
                'diff' => 0
                
            ];

            $by[$k]['n']++; $by[$k]['sales'] += $s['cash_sales']; 
            $by[$k]['counted'] += $s['counted']; 
            $by[$k]['diff'] += $s['difference'];
        
        }

        $rows = [];

        foreach ($by as $k => $v) { 
            
            [$d, $b] = explode('|', $k); 
            
            $rows[] = [
                
                e(dt($d, 'M j, Y')), 
                e(BRANCHES[$b]), 
                $v['n'], e(peso($v['sales'])), 
                e(peso($v['counted'])), 
                e(peso($v['diff']))
                
            ]; 
            
        }

        heading('Per branch');
        table( [
            
            'Date', 
            'Branch', 
            'Drawers', 
            'Cash sales', 
            'Counted', 
            'Over / short'
            
        ], $rows, 'No closed drawers in this period.');

    }

    heading($disc ? 'Discrepancy report' : 'Per cashier');
    $rows = [];

    foreach ($list as $s) {

        $m = summary($s); 
        $d = (float)$s['difference'];

        $rows[] = ['<b>' . e($s['cashier_name']) . '</b><small>' . e(BRANCHES[$s['branch']]) . '</small>', e(dt($s['opened_at'], 'M j g:i A')) . '<small>to ' . e(dt($s['closed_at'], 'M j g:i A')) . '</small>',
            e(peso($s['opening'])), e(peso($m['sales'])), e('+' . peso($m['in']) . ' / −' . peso($m['out'])), e(peso($s['expected'])), e(peso($s['counted'])),
            abs($d) < 0.01 ? pill('Balanced', 'good') : pill(($d > 0 ? 'Over ' : 'Short ') . peso(abs($d)), $d > 0 ? 'warn' : 'bad'),
            e($s['remarks'] ?: '—') . '<small>Closed by ' . e($s['closed_by']) . '</small>'];

    }

    table( [
        
        'Cashier', 
        'Shift', 
        'Opening', 
        'Sales', 
        'In / Out', 
        'Expected', 
        'Counted', 
        'Result', 
        'Remarks'
        
    ], $rows, $disc ? 'No discrepancies. Everything balanced.' : 'No closed drawers in this period.');
    
    layout_end();