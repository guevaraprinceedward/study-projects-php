<?php
require_once __DIR__ . '/feat-core.php';

    $PAGES = [
        
        'admin-staff-tasks.php' => 'Staff Tasks', 
        'admin-shifts.php' => 'Shift Schedule', 
        'admin-cash.php' => 'Cash Drawer', 
        'admin-expenses.php' => 'Expenses & Purchases',
        'customer-feedback.php' => 'Customer Form', 
        'admin-feedback.php' => 'Customer Feedback', 
        'admin-announcements.php' => 'Announcements', 
        'admin-incidents.php' => 'Incidents & Repairs', 
        'admin-permissions.php' => 'Access Requests'
        
    ];

    $filter = get_choice('feature', ['all' => 1] + $PAGES, 'all');
    $from = get_date('from', date('Y-m-d', strtotime('-7 days')));
    $to = get_date('to', date('Y-m-d'));

    $sql = 'SELECT * FROM ft_activity WHERE DATE(created_at) BETWEEN ? AND ?';
    $args = [$from, $to];

    if ($filter !== 'all') { 
        
        $sql .= ' AND page = ?'; 
        $args[] = $filter; 
        
    }

    $list = all("$sql ORDER BY id DESC LIMIT 300", $args);

        layout_start('Activity Log');

    echo '<form class="row" method="get">' . 
    
        select('Feature', 'feature', ['all' => 'All features'] + $PAGES, $filter, '') . 
        field('From', 'from', 'date', '', $from) . 
        field('To', 'to', 'date', '', $to) . '<button class="btn">View</button></form>';

        stats ( [
            
            'Activities' => count($list), 
            'People involved' => count(array_unique(array_column($list, 'actor')))]
            
        );

    $rows = [];

    foreach ($list as $a) 
        
        $rows[] = [
            
            e(dt($a['created_at'])), '<b>' . 
            e($a['actor']) . '</b><small>' . 
            e(ucwords(str_replace('_', ' ', $a['role']))) . '</small>', 
            pill($PAGES[$a['page']] ?? $a['page'], 'info'), 
            e($a['detail'])
            
        ];

    table( [
        
        'When', 'Who', 'Feature', 'What happened'
        
    ], $rows, 'No activity in this period.');

    layout_end();