<?php
    require_once __DIR__ . '/feat-core.php';

    $KIND = ['incident' => 'Operational incident', 'equipment' => 'Equipment problem'];
    $SEV = ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High / urgent'];
    $STATUS = ['pending' => 'Pending', 'review' => 'Under review', 'progress' => 'Being addressed', 'resolved' => 'Resolved'];

    const PHOTO_DIR = 'uploads/incidents';
    const PHOTO_TYPES = [
        
        'image/jpeg' => 'jpg', 
        'image/png' => 'png', 
        'image/webp' => 'webp'
        
    ];

    /** I-check muna ang lahat ng photo bago mag-save */
    function read_photos(): array {

        $f = $_FILES['photos'] ?? null;
        $out = [];
        
        if (!$f || !is_array($f['name'])) 
            
            return $out;

        foreach ($f['name'] as $i => $name) {

            if ($f['error'][$i] === UPLOAD_ERR_NO_FILE) 
                
                continue;

            if ($f['error'][$i] !== UPLOAD_ERR_OK || $f['size'][$i] > 5 * 1024 * 1024) 
                
                throw new UserError('Each photo must upload completely and be 5 MB or smaller.');

            $tmp = $f['tmp_name'][$i];
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
            
            if (!is_uploaded_file($tmp) || !isset(PHOTO_TYPES[$mime]) || !getimagesize($tmp)) 
                
                throw new UserError('Photos must be JPG, PNG or WEBP images.');

            $out[] = [$tmp, bin2hex(random_bytes(16)) . '.' . PHOTO_TYPES[$mime]];

        }

        if (count($out) > 3) 
            
            throw new UserError('Attach up to 3 photos.');
        
            return $out;
    
    }

    function incident_or_fail(int $id): array {

        $b = array_keys(open_branches());
        $i = one('SELECT * FROM ft_incidents WHERE id = ?', [$id]);

        if ($i && !in_array($i['branch'], $b, true) && !is_me($i['assigned_to'])) $i = null;
        
        if (!$i) 
            
            throw new UserError('Report not found.');

        return $i;
    
    }

    handle( [

        'report' => function () use ($KIND, $SEV, $ME) {

            $kind = in_choice('type', $KIND);

            $data = [
                
                'branch' => in_choice('branch', open_branches()), 
                'kind' => $kind, 
                'equipment' => in_str('equipment', 120, $kind === 'equipment'),
                'title' => in_str('title'), 
                'description' => in_str('description', 3000), 
                'severity' => in_choice('severity', $SEV),
                'reporter_admin_id' => $ME['id'], 
                'reporter_name' => $ME['name']
                
            ]
            ;
            $photos = read_photos();
            
            if ($photos) {
                
                $dir = __DIR__ . '/' . PHOTO_DIR;
                
                if (!is_dir($dir) && !mkdir($dir, 0755, true)) 
                    
                    throw new UserError('Cannot create the upload folder. Check folder permissions.');

            }

            tx(function () use ($data, $photos, $ME) {

                $id = insert('ft_incidents', $data);

                insert('ft_incident_logs', [
                    
                    'incident_id' => $id, 
                    'status' => 'pending', 
                    'note' => 'Report submitted', 
                    'by_name' => $ME['name']
                    
                ]
                
                );

                foreach ($photos as [$tmp, $file]) {

                    if (!move_uploaded_file($tmp, __DIR__ . '/' . PHOTO_DIR . '/' . $file)) 
                        
                        throw new UserError('Could not save the photo.');

                    insert('ft_incident_photos', ['incident_id' => $id, 'filename' => $file]);

                }

            }
            
            );

            $mgr = all(
                
                " SELECT id FROM ft_people 
                  WHERE role IN ('owner', 'super_admin', 'admin') 
                  OR (role = 'manager' AND branch = ?)", [$data['branch']]
                  
            );

            notify(array_diff(array_column($mgr, 'id'), $ME['ids']), 'New report: ' . $data['title'], 'admin-incidents.php');

            return 'Report submitted.';

        },

        'update' => function () use ($STATUS, $ME) {

            $i = incident_or_fail(in_int('id'));
            $isAssignee = is_me($i['assigned_to']);

            if (!$ME['manager'] && !$isAssignee) 
                
                throw new UserError('Only managers or the assigned person can update this report.');

            $status = in_choice('status', $STATUS);
            $note = in_str('note', 2000);
            $cost = ($_POST['cost'] ?? '') === '' ? 0.0 : in_num('cost');
            $assignee = $i['assigned_to'] ? (int)$i['assigned_to'] : null;

            if ($ME['manager']) {

                $new = in_int('assign_to') ?: null;

                if ($new && $new !== $assignee) {

                    $s = staff_or_fail($new);
                    
                    if ($s['branch'] !== $i['branch'] && !$ME['global']) 
                        
                        throw new UserError('Assign someone from this branch.');

                    notify([$new], 'Maintenance assigned to you: ' . $i['title'], 'admin-incidents.php');

                }

                $assignee = $new;

            }

            tx(function () use ($i, $status, $note, $cost, $assignee, $ME) {

                $resolved = $status === 'resolved' ? 'COALESCE(resolved_at, NOW())' : 'NULL';

                run(
                    
                    " UPDATE ft_incidents 
                      SET status = ?, assigned_to = NULLIF(?, 0), resolved_at = $resolved 
                      WHERE id = ?", [$status, (int)$assignee, (int)$i['id']]
                      
                );

                insert('ft_incident_logs', [
                    
                    'incident_id' => (int)$i['id'], 
                    'status' => $status, 
                    'note' => $note, 
                    'cost' => $cost, 
                    'by_name' => $ME['name']
                    
                ]
                
                );

            }
            
            );
            
            $who = one(
                
                ' SELECT id FROM ft_people 
                  WHERE admin_id = ? 
                  LIMIT 1', [(int)$i['reporter_admin_id']]
                  
            );

            if ($who && !is_me($who['id'])) 
                
                notify([(int)$who['id']], "Report \"{$i['title']}\" is now: {$STATUS[$status]}", 'admin-incidents.php');

            return 'Report updated.';

        },

        'comment' => function () use ($ME) {

            $i = one('SELECT * FROM ft_incidents WHERE id = ?', [in_int('id')]);

            if (!$i) 
                
                throw new UserError('Report not found.');

            insert('ft_incident_logs', [
                
                'incident_id' => (int)$i['id'], 
                'status' => $i['status'], 
                'note' => in_str('comment', 2000), 
                'by_name' => $ME['name']
                
            ]
            
            );

            $who = all(
                
                ' SELECT id FROM ft_people 
                  WHERE admin_id = ? 
                  OR id = ?', [(int)$i['reporter_admin_id'], (int)$i['assigned_to']]
                  
            );

            notify(array_diff(array_column($who, 'id'), $ME['ids']), "New comment on report \"{$i['title']}\"", 'admin-incidents.php');

            return 'Comment added.';

        },

    ]
    
    );

    $tab = get_choice('tab', ['open' => 1, 'history' => 1], 'open');

    layout_start('Incidents & Repairs');

    tabs( [
        
        'open' => 'Active reports', 
        'history' => 'Maintenance history'
        
    ], $tab);

    [$w, $p] = ['1=1', []]; // lahat ay nakakakita
    
    $tone = [
        
        'pending' => 'warn', 
        'review' => 'info', 
        'progress' => 'info', 
        'resolved' => 'good'
        
    ];

    $staff = staff_list();

    if ($tab === 'open') {

        panel('+ Report a problem', form('report', select('Type', 'type', $KIND) . select('Branch', 'branch', open_branches()) . select('Severity', 'severity', $SEV, 'medium')
            . field('Equipment (required for equipment problems)', 'equipment', 'text', 'maxlength="120" placeholder="e.g. Espresso machine 1"') . field('Short title', 'title', 'text', 'required maxlength="150"')
            . field('Photos (up to 3, max 5 MB each)', 'photos[]', 'file', 'multiple accept="image/jpeg,image/png,image/webp"') . field('What happened?', 'description', 'textarea', 'required maxlength="3000"'), 'Submit report', [], 'enctype="multipart/form-data"'));
        
            $count = array_fill_keys(array_keys($STATUS), 0);
            
        foreach (all("SELECT status, COUNT(*) n FROM ft_incidents i WHERE $w GROUP BY status", $p) as $r) $count[$r['status']] = (int)$r['n'];

        stats(array_combine(array_values($STATUS), array_values($count)));

    }

    $extra = $tab === 'open' ? "i.status <> 'resolved'" : "i.status = 'resolved'";
    $q = '';

    if ($tab === 'history') {

        $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';

        echo '<form class="row" method="get"><input type="hidden" name="tab" value="history">' . field('Search equipment or title', 'q', 'text', '', $q) . '<button class="btn">Search</button></form>';
        
        if ($q !== '') { 
            
            $extra .= ' AND (i.equipment LIKE ? OR i.title LIKE ?)'; 
            
            array_push($p, "%$q%", "%$q%"); 
            
        }

    }

    $list = all(
        
        " SELECT i.*, e.full_name 
          AS assignee 
          FROM ft_incidents i 
          LEFT JOIN ft_people e 
          ON e.id = i.assigned_to 
          WHERE $w 
          AND $extra 
          ORDER BY CASE i.severity 
          WHEN 'high' 
          THEN 1 
          WHEN 'medium' 
          THEN 2 
          ELSE 3 END, i.id 
          DESC LIMIT 100", $p
          
    );

    if (!$list) 
        
        echo '<div class="empty">' . ($tab === 'open' ? 'No active reports.' : 'No resolved reports found.') . '</div>';

    foreach ($list as $i) {

        $id = (int)$i['id'];
        $logs = all('SELECT * FROM ft_incident_logs WHERE incident_id = ? ORDER BY id', [$id]);
        $cost = array_sum(array_column($logs, 'cost'));

        echo '<article class="item"><h3>' . e($i['title']) . ' ' . pill($STATUS[$i['status']], $tone[$i['status']]) . ' ' . pill($SEV[$i['severity']], $i['severity'] === 'high' ? 'bad' : '') . '</h3>';
        echo '<small>' . e($KIND[$i['kind']] . ($i['equipment'] ? ' · ' . $i['equipment'] : '') . ' · ' . BRANCHES[$i['branch']] . ' · by ' . $i['reporter_name'] . ' · ' . dt($i['created_at'])) . ' · Assigned: ' . e($i['assignee'] ?? 'No one yet') . ($cost > 0 ? ' · Repair cost ' . e(peso($cost)) : '') . '</small>';
        echo '<p class="body-text">' . e($i['description']) . '</p>';

        $photos = all(
            
            ' SELECT filename 
              FROM ft_incident_photos 
              WHERE incident_id = ?', [$id]
              
        );

        if ($photos) { 
            
            echo '<div class="photos">'; 
            
            foreach ($photos as $ph) { 
                
                $src = PHOTO_DIR . '/' . rawurlencode($ph['filename']); 
                
                echo '<a href="' . e($src) . '" target="_blank"><img src="' . e($src) . '" alt="Photo of the reported problem" loading="lazy"></a>'; 
                
            } 
            
            echo '</div>'; 
            
        }

        echo '<details><summary class="btn">Activity log (' . count($logs) . ')</summary>';

        table( [
            
            'When', 
            'Status', 
            'Note', 
            'Cost', 
            'By'
            
        ], 
        
            array_map(fn($l) => [
                
                e(dt($l['created_at'])), 
                pill($STATUS[$l['status']], $tone[$l['status']]), nl2br(e($l['note'])), $l['cost'] > 0 ? e(peso($l['cost'])) : '—', 
                e($l['by_name'])
                
            ], $logs)
            
        );
        
        echo '</details>';
        echo drop(
            
            ' Add comment', form('comment', field('Comment', 'comment', 'textarea', 'required maxlength="2000"'), 
            'Post comment', ['id' => $id])
            
        );

        if (($ME['manager'] && isset(open_branches()[$i['branch']])) || is_me($i['assigned_to'])) {

            $f = select('Status', 'status', $STATUS, $i['status']);
            
            if ($ME['manager']) 
            
            $f .= select('Assigned to', 'assign_to', staff_options($staff, true), $i['assigned_to'] ?? '', '');
            $f .= field('Repair cost, if any (₱)', 'cost', 'number', 'min="0" step="0.01"') . field('Update note', 'note', 'textarea', 'required maxlength="2000"');

            echo '<details><summary class="btn primary">' . ($tab === 'open' ? 'Update report' : 'Add note or reopen') . '</summary>' . form('update', $f, 'Save update', ['id' => $id]) . '</details>';

        }

        echo '</article>';

    }

    layout_end();
    