<?php

    require_once __DIR__ . '/feat-core.php';

    $KIND = ['announcement' => 'Company update', 'reminder' => 'Reminder', 'policy' => 'Policy update'];

/** Mga announcement na para sa akin */
    function visible_scope(): array {

        $b = array_keys(my_branches());
        $b[] = 'all';

        return ['a.branch IN (' . implode(',', array_fill(0, count($b), '?')) . ')', $b];

    }

    function anouncement_or_fail(int $id): array {
        
        [$w, $p] = visible_scope();
        $a = one(
            
        " SELECT a.* FROM ft_announcements a 
        WHERE a.id = ? 
        AND $w", array_merge([$id], $p)
        
        );

        if (!$a) 
            
            throw new UserError('Announcement not found.');
        
        return $a;
    
    }

    function mark(int $aid, bool $ack): void {

        if (!my_emp_id()) 
            
            throw new UserError('Your account is not linked to an employee record.');
        
        $row = one(
            
            'SELECT * FROM ft_acks 
            WHERE announcement_id = ? 
            AND employee_id = ?', [$aid, my_emp_id()]
            
        );

        if (!$row) run(
            
            'INSERT INTO ft_acks (announcement_id, employee_id, viewed_at) 
             VALUES (?, ?, NOW())', [$aid, my_emp_id()]
             
        );

        if ($ack) run(
            
            'UPDATE ft_acks 
            SET ack_at = NOW() 
            WHERE announcement_id = ? 
            AND employee_id = ? 
            AND ack_at IS NULL', [$aid, my_emp_id()]
            
        );

    }

    handle([

        'post' => function () use ($KIND, $ME) {
            
            require_global();
            $branch = in_str('audience', 20);
            
            if ($branch !== 'all') 
                
                check_branch($branch);
            
                $title = in_str('title'); $kind = in_choice('type', $KIND); $body = in_str('message', 5000);

                tx(function () use ($branch, $title, $kind, $body, $ME, $KIND) {

                    insert('ft_announcements', [
                        
                        'branch' => $branch, 
                        'kind' => $kind, 
                        'title' => $title, 
                        'body' => $body, 
                        'posted_by' => $ME['name']
                        
                    ]
                    
                    );

                    $people = $branch === 'all' ? all(
                        
                        'SELECT id FROM ft_people 
                        WHERE admin_id IS NOT NULL') : all(
                            
                            'SELECT id FROM ft_people 
                            WHERE admin_id IS NOT NULL AND branch = ?', [$branch]
                            
                        );
                        
                    notify(array_diff(array_column($people, 'id'), $ME['ids']), $KIND[$kind] . ": $title", 'admin-announcements.php');

                }
                
                );

                return 'Published and employees notified.';

        },

            'view' => function () { 
                
                $a = announcement_or_fail(in_int('id')); 
                mark((int)$a['id'], false); 
                
                return 'Marked as read.'; 
                
            },

            'ack' => function () { 
                
                $a = announcement_or_fail(in_int('id')); 
                mark((int)$a['id'], true); 
                
                return 'Acknowledged. Salamat!'; 
                
            },
            
            'delete' => function () {

                require_global();
                $a = announcement_or_fail(in_int('id'));

                run('DELETE FROM ft_acks WHERE announcement_id = ?', [(int)$a['id']]);
                run('DELETE FROM ft_announcements WHERE id = ?', [(int)$a['id']]);

                return 'Announcement deleted.';

            },

            'read_all' => function () {

                [$w, $p] = mine('employee_id');

                run("UPDATE ft_notifications SET read_at = NOW() 
                     WHERE read_at IS NULL AND $w", $p);

                return 'Notifications marked as read.';
            
            },
    ]
    
    );

    $tab = get_choice('tab', ['news' => 1, 'notifications' => 1], 'news');
    layout_start('Announcements');
    [$nw, $np] = mine('employee_id');
    
    $unread = (int)val(
        
        "SELECT COUNT(*) FROM ft_notifications 
         WHERE read_at IS NULL AND $nw", $np);

    tabs( [
        
        'news' => 'Announcements', 
        'notifications' => "My notifications ($unread)"
        
    ], $tab);

    if ($tab === 'news') {

        if ($ME['global']) {
            
            $aud = [
                
                'all' => 'Everyone (all branches)'
                
            ] + my_branches();

            panel('+ Publish an announcement', form('post', select('Audience', 'audience', $aud) . select('Type', 'type', $KIND) . field('Title', 'title', 'text', 'required maxlength="150"') . field('Message', 'message', 'textarea', 'required maxlength="5000"'), 'Publish'));
        
        }
        
        [$w, $p] = ['1=1', []]; // lahat ay nakakakita
        $mineAudience = fn(string $b) => $b === 'all' || isset(my_branches()[$b]);
        $list = all(
            
            "SELECT a.*, k.viewed_at, k.ack_at FROM ft_announcements a 
            LEFT JOIN ft_acks k 
            ON k.announcement_id = a.id 
            AND k.employee_id = ? 
            WHERE $w ORDER BY a.id 
            DESC LIMIT 50", array_merge([my_emp_id()], $p)
            
        );

        if (!$list) echo '<div class="empty">No announcements yet.</div>';
        
        foreach ($list as $a) {
            
            $id = (int)$a['id'];
            echo '<article class="item"><h3>' . e($a['title']) . ' ' . pill($KIND[$a['kind']], $a['kind'] === 'policy' ? 'warn' : 'info') . ' ' . pill($a['branch'] === 'all' ? 'All branches' : BRANCHES[$a['branch']]) . (my_emp_id() && $mineAudience($a['branch']) && !$a['viewed_at'] ? ' ' . pill('Unread', 'bad') : '') . '</h3>';
            echo '<small>' . e($a['posted_by'] . ' · ' . dt($a['created_at'])) . '</small><p class="body-text">' . e($a['body']) . '</p><div>';
            
            if (my_emp_id() && $mineAudience($a['branch'])) {

                if ($a['ack_at']) 
                    
                    echo pill('You acknowledged ' . dt($a['ack_at'], 'M j g:i A'), 'good');

                else {
                    
                    if (!$a['viewed_at']) 
                        
                        echo btn('view', ['id' => $id], 'Mark as read');
                        echo btn('ack', ['id' => $id], 'I acknowledge', 'primary');
                
                }

            }

            if ($ME['global']) 
                
                echo btn('delete', ['id' => $id], 'Delete', 'danger', 'Delete this announcement?');
                echo '</div>';
            
            {

                $audience = array_values(array_filter(all(
                    
                    'SELECT * FROM ft_people 
                    ORDER BY full_name'), 
                    
                    fn($s) => $s['admin_id'] && $s['role'] !== 'owner' && $s['full_name'] !== $a['posted_by'] && ($a['branch'] === 'all' || $s['branch'] === $a['branch'])
                    
                )
                
                );

                $acks = array_column(all(
                    
                    'SELECT * FROM ft_acks 
                    WHERE announcement_id = ?', [$id]), null, 'employee_id'
                    
                );

                $done = count(array_filter($audience, fn($s) => !empty($acks[$s['id']]['ack_at'])));

                echo '<details><summary class="btn">Tracking: ' . $done . ' of ' . count($audience) . ' acknowledged</summary>';
                $rows = [];

                foreach ($audience as $s) { 
                    
                    $k = $acks[$s['id']] ?? null; 
                    $rows[] = [e($s['full_name']), e(ucfirst($s['branch'])), $k ? e(dt($k['viewed_at'])) : pill('Not viewed', 'warn'), !empty($k['ack_at']) ? e(dt($k['ack_at'])) : pill('Pending', 'warn')]; 
                    
                }

                table( [
                    
                    'Employee', 
                    'Branch', 
                    'Viewed', 
                    'Acknowledged'
                    
                ], $rows, 'No employees in this audience.');
                
                echo '</details>';

            }

            echo '</article>';
        
        }

    } else {

        if ($unread) 
            
            echo '<div>' . btn('read_all', [], 'Mark all as read', 'primary') . '</div>';
        
            $rows = [];
            
        foreach (all("SELECT * FROM ft_notifications WHERE $nw ORDER BY id DESC LIMIT 60", $np) as $n) {

            $link = preg_match('/^admin-[a-z-]+\.php$/', (string)$n['link']) ? $n['link'] : 'admin-announcements.php';
            $rows[] = [e($n['message']), e(dt($n['created_at'])), $n['read_at'] ? pill('Read') : pill('New', 'bad'), '<a class="btn" href="' . e($link) . '">Open</a>'];

        }

        table( [
            
            'Notification', 
            'Received', 
            'Status', 
            'Action'], 
            
            $rows, 'No notifications yet.'
            
        );

    }

    layout_end();