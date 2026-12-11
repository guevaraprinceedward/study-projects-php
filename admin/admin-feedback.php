<?php

    require_once __DIR__ . '/feat-core.php';

    $STATUS = ['new' => 'New', 'reviewed' => 'Reviewed', 'resolved' => 'Resolved'];

    handle( [

        'respond' => function () use ($STATUS, $ME) {
            
            require_manager();
            [$w, $p] = scope('branch');
            
            $f = one(
                
                " SELECT id 
                  FROM ft_feedback 
                  WHERE id = ? 
                  AND $w", array_merge([in_int('id')], $p)
                  
            );

            if (!$f) 
                
                throw new UserError('Feedback not found.');

            $status = in_choice('status', $STATUS);
            $reply = in_str('response', 2000, false);
            
            run(
                
                ' UPDATE ft_feedback 
                  SET status = ?, response = ?, responded_by = ? 
                  WHERE id = ?', [$status, $reply, $ME['name'], (int)$f['id']]
                  
            );

            return 'Feedback updated.';
        
        },

    ]
    
    );

    $tab = get_choice('tab', ['inbox' => 1, 'reports' => 1], 'inbox');

    layout_start('Customer Feedback');
    
    tabs( [
        
        'inbox' => 'Feedback inbox', 
        'reports' => 'Satisfaction report'
        
    ], $tab);

    [$w, $p] = ['1=1', []]; // lahat ng naka-login ay nakakakita
    echo '<div><a class="btn" href="customer-feedback.php" target="_blank">Open customer feedback form ↗</a></div>';

    if ($tab === 'inbox') {

        $filters = ['all' => 'All', 'complaints' => 'Complaints only'] + $STATUS;
        $f = get_choice('show', $filters, 'all');

        echo '<form class="row" method="get">' . select('Show', 'show', $filters, $f, '') . '<button class="btn">Filter</button></form>';
        
        $extra = ''; $args = $p;
        
        if ($f === 'complaints') 
            
            $extra = ' AND is_complaint = 1';

        elseif ($f !== 'all') { 
            
            $extra = ' AND status = ?'; $args[] = $f; 
            
        }

        $list = all(
            
            " SELECT * FROM ft_feedback 
              WHERE $w $extra 
              ORDER BY id 
              DESC LIMIT 100", $args
              
        );

        if (!$list) 
            
            echo '<div class="empty">No feedback yet. Share the customer form link or print it as a QR code.</div>';

        foreach ($list as $r) {

            echo '<article class="item"><h3>' . e($r['customer_name'] ?: 'Anonymous customer') . ' ' . pill($STATUS[$r['status']], $r['status'] === 'new' ? 'warn' : 'good') . ($r['is_complaint'] ? ' ' . pill('Complaint', 'bad') : '') . '</h3>';
            echo '<small>' . e($r['ref_code'] . ' · ' . BRANCHES[$r['branch']] . ' · ' . dt($r['created_at'])) . ($ME['manager'] && $r['contact'] ? ' · ' . e($r['contact']) : '') . '</small>';
            echo '<div>Overall <b>' . (int)$r['rating'] . '/5</b>' . ($r['service_rating'] ? ' · Service <b>' . (int)$r['service_rating'] . '/5</b>' : '') . ($r['product_name'] ? ' · ' . e($r['product_name']) . ($r['product_rating'] ? ' <b>' . (int)$r['product_rating'] . '/5</b>' : '') : '') . '</div>';
            
            if ($r['message']) 
                
                echo '<p class="body-text">' . e($r['message']) . '</p>';

            if ($r['response']) 
                
                echo '<small>Reply by ' . e($r['responded_by']) . ': ' . e($r['response']) . '</small>';

            if (!$ME['manager'] || !isset(my_branches()[$r['branch']])) { 
                
                echo '</article>'; 
                
                continue; 
                
            }

            echo '<details><summary class="btn">Review / respond</summary>' . form('respond', select('Status', 'status', $STATUS, $r['status'] === 'new' ? 'reviewed' : $r['status']) . field('Reply (customer sees this using the reference code)', 'response', 'textarea', 'maxlength="2000"', $r['response']), 'Save', ['id' => $r['id']]) . '</details></article>';
        }

    } else {

        $from = get_date('from', date('Y-m-01'));
        $to = get_date('to', date('Y-m-d'));
        
        echo '<form class="row" method="get"><input type="hidden" name="tab" value="reports">' . field('From', 'from', 'date', '', $from) . field('To', 'to', 'date', '', $to) . '<button class="btn">View</button><button type="button" class="btn" onclick="window.print()">Print</button></form>';
        
        $args = array_merge([$from, $to], $p);
        $where = "DATE(created_at) BETWEEN ? AND ? AND $w";

        $s = one(
            
            " SELECT COUNT(*) n, AVG(rating) overall, AVG(service_rating) service, AVG(product_rating) product, SUM(is_complaint) complaints, SUM(CASE WHEN rating >= 4 THEN 1 ELSE 0 END) happy, SUM(CASE WHEN status <> 'resolved' AND is_complaint = 1 THEN 1 ELSE 0 END) open_c 
              FROM ft_feedback 
              WHERE $where", $args
              
        );

        $n = (int)$s['n'];
        $avg = fn($v) => $v === null ? '—' : number_format((float)$v, 2) . ' / 5';

        stats( [
            
            'Responses' => $n, 
            'Satisfied (4–5★)' => $n ? round($s['happy'] / $n * 100) . '%' : '—', 
            'Overall' => $avg($s['overall']), 
            'Service' => $avg($s['service']), 
            'Products' => $avg($s['product']), 
            'Complaints (unresolved)' => (int)$s['complaints'] . ' (' . (int)$s['open_c'] . ')'
            
        ]
        
        );

        $rows = [];
        
        foreach (all( 
            
            " SELECT branch, COUNT(*) n, AVG(rating) a, AVG(service_rating) sv, SUM(is_complaint) c 
              FROM ft_feedback 
              WHERE $where 
              GROUP BY branch", $args) as $b)

            $rows[] = [
                
                e(BRANCHES[$b['branch']]), (int)$b['n'], 
                e($avg($b['a'])), 
                e($avg($b['sv'])), (int)$b['c']
                
            ];

        heading('By branch');

        table( [
            
            'Branch', 
            'Responses', 
            'Overall', 
            'Service', 
            'Complaints'
            
        ], $rows, 'No feedback in this period.');

        $rows = [];
        
        foreach (all( 
            
            " SELECT product_name, COUNT(product_rating) n, AVG(product_rating) a 
              FROM ft_feedback 
              WHERE $where 
              AND product_rating IS NOT NULL 
              GROUP BY product_name 
              ORDER BY a ASC", $args) as $x)

            $rows[] = [
                
                e($x['product_name']), (int)$x['n'], 
                e($avg($x['a'])), $x['a'] < 3.5 ? pill('Needs improvement', 'bad') : pill('Doing well', 'good')
                
            ];

        heading('Products (lowest rated first)');

        table( [
            
            'Product', 
            'Reviews', 
            'Average', 
            'Assessment'
            
        ], $rows, 'No product reviews in this period.');

    }
    
    layout_end();