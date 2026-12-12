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

    layout_start('Access Requests');
    $accounts = ['' => '— Select —'];

    foreach (all("SELECT * FROM ft_people WHERE role = 'staff' AND admin_id IS NOT NULL ORDER BY full_name") as $s) $accounts[$s['admin_id']] = person_label($s);

    $features = array_map(fn($g) => $g[0], GATED);

    panel('+ Give a staff member access', form('grant', select('Staff', 'staff', $accounts) . select('Feature', 'feature', $features), 'Grant access'));

    $list = all("SELECT * FROM ft_access ORDER BY CASE status WHEN 'pending' THEN 0 ELSE 1 END, created_at DESC");

    $tone = [
        
        'pending' => 'warn', 
        'approved' => 'good', 
        'rejected' => 'bad'
        
    ];

    $text = [
        
        'pending' => 'Pending', 
        'approved' => 'Approved', 
        'rejected' => 'Not allowed'
        
    ];

    $rows = [];

    foreach ($list as $r) {

        $who = one("SELECT * FROM ft_people WHERE admin_id = ? ORDER BY CASE WHEN branch = '' THEN 1 ELSE 0 END LIMIT 1", [(int)$r['admin_id']]);
        $act = '';
        
        if ($r['status'] !== 'approved') 
            
            $act .= btn('decide', ['id' => $r['id'], 'decision' => 'approved'], 'Approve', 'primary');

        if ($r['status'] !== 'rejected') 
            
            $act .= btn('decide', ['id' => $r['id'], 'decision' => 'rejected'], $r['status'] === 'approved' ? 'Remove access' : 'Reject', 'danger', $r['status'] === 'approved' ? 'Remove this access?' : '');

        $rows[] = ['<b>' . e($who['full_name'] ?? 'Deleted account') . '</b><small>' . e(branch_name($who['branch'] ?? '')) . '</small>', e(GATED[$r['feature']][0] ?? $r['feature']), e($r['reason']), e(dt($r['created_at'])), pill($text[$r['status']], $tone[$r['status']]), $act];
    
    }

    table( [
        
        'Staff', 
        'Feature', 
        'Reason', 
        'Requested', 
        'Status', 
        'Action'
        
    ], $rows, 'No access requests yet.');
    
    layout_end();