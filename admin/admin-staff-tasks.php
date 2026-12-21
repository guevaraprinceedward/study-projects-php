<?php

    require_once __DIR__ . '/feat-core.php';
        

    $PRIORITY = ['urgent' => 'Urgent', 'high' => 'High', 'normal' => 'Normal', 'low' => 'Low'];
    $STATUS   = ['pending' => 'Pending', 'ongoing' => 'Ongoing', 'completed' => 'Completed'];
    $KIND     = ['opening' => 'Opening', 'closing' => 'Closing', 'cleaning' => 'Cleaning'];

    /** Task na puwede kong galawin: manager sa branch, o ako ang naka-assign */
    function task_or_fail(int $id): array {

        global $ME;
        [$w, $p] = scope('branch');

        if ($ME['global']) 
            
            $w = "($w OR branch = '')";

        $t = one('SELECT * FROM ft_tasks WHERE id = ?', [$id]);
        $inScope = $t && $ME['manager'] && one("SELECT id FROM ft_tasks WHERE id = ? AND $w", array_merge([$id], $p));

        if (!$t || (!$inScope && !is_me($t['employee_id']))) 
            
            throw new UserError('Task not found.');
        
        return $t;
    
    }

    handle( [

        'create' => function () use ($PRIORITY, $ME) {

            require_manager();
            
            $ids = array_map('intval', (array)($_POST['employees'] ?? []));
            
            if (!$ids) 
                
                throw new UserError('Select at least one employee.');
            
            $title = in_str('title'); 
            $details = in_str('details', 2000, false);
            $priority = in_choice('priority', $PRIORITY);
            $due = in_str('deadline', 16, false);
            
            if ($due !== '') {
                
                $d = DateTime::createFromFormat('Y-m-d\TH:i', $due);
                
                if (!$d) 
                    
                    throw new UserError('Invalid deadline.');
                
                $due = $d->format('Y-m-d H:i:00');
            
            }

            tx(function () use ($ids, $title, $details, $priority, $due, $ME) {

                foreach (array_unique($ids) as $id) {
                    
                    $s = staff_or_fail($id);
                    
                    insert('ft_tasks', ['branch' => $s['branch'], 'employee_id' => $id, 'title' => $title, 'details' => $details,
                        'priority' => $priority, 'due_at' => $due ?: null, 'created_by' => $ME['name']]);

                    notify([$id], "New task: $title", 'admin-staff-tasks.php');

                }

            }
            
            );

            return 'Task assigned.';
        
        },
        
        'start' => function () {
            
            $t = task_or_fail(in_int('id'));
            
            run("UPDATE ft_tasks SET status = 'ongoing' WHERE id = ? AND status = 'pending'", [(int)$t['id']]);
            
            return 'Task marked as ongoing.';
        
        },

        'complete' => function () {

            $t = task_or_fail(in_int('id'));
            $remarks = in_str('remarks', 2000);

            run("UPDATE ft_tasks SET status = 'completed', remarks = ?, completed_at = NOW() WHERE id = ? AND status <> 'completed'", [$remarks, (int)$t['id']]);
            
            return 'Completion report submitted.';
        },

        'reopen' => function () {

            require_manager();

            $t = task_or_fail(in_int('id'));

            run("UPDATE ft_tasks SET status = 'pending', completed_at = NULL WHERE id = ?", [(int)$t['id']]);

            notify([(int)$t['employee_id']], 'Task reopened: ' . $t['title'], 'admin-staff-tasks.php');

            return 'Task reopened.';

        },

        'delete' => function () {

            require_manager();
    
            $t = task_or_fail(in_int('id'));

            run('DELETE FROM ft_tasks WHERE id = ?', [(int)$t['id']]);

            return 'Task deleted.';

        },

        'add_item' => function () use ($KIND) {

            require_manager();

            insert('ft_checklist_items', ['branch' => check_branch(in_str('branch', 20)), 'kind' => in_choice('kind', $KIND), 'label' => in_str('label')]);
            
            return 'Checklist item added.';

        },

        'remove_item' => function () {

            require_manager();

            [$w, $p] = scope('branch');

            run("UPDATE ft_checklist_items SET active = 0 WHERE id = ? AND $w", array_merge([in_int('id')], $p));

            return 'Checklist item removed.';

        },

        'toggle_item' => function () use ($ME) {

            [$w, $p] = scope('branch');
            $item = one("SELECT id FROM ft_checklist_items WHERE id = ? AND active = 1 AND $w", array_merge([in_int('id')], $p));

            if (!$item) 
                
                throw new UserError('Checklist item not found.');
            
            $key = [(int)$item['id'], date('Y-m-d')];
            $log = one('SELECT * FROM ft_checklist_logs WHERE item_id = ? AND log_date = ?', $key);
            
            if (!$log) {
                
                run('INSERT INTO ft_checklist_logs (item_id, log_date, done_by, done_at) VALUES (?, ?, ?, NOW())', array_merge($key, [$ME['name']]));
                
                return 'Checked off.';
            
            }
            
            if (!$ME['manager'] && $log['done_by'] !== $ME['name']) 
                
                throw new UserError('Only the person who checked this, or a manager, can undo it.');
            
                run('DELETE FROM ft_checklist_logs WHERE id = ?', [(int)$log['id']]);
            
                return 'Unchecked.';
        
        },
    
    ]
    
    );

    $tab = get_choice('tab', ['tasks' => 1, 'checklists' => 1, 'reports' => 1], 'tasks');

    layout_start('Staff Tasks');

        include __DIR__ . '/staff-premium.php';
        
    tabs(['tasks' => 'Tasks', 'checklists' => 'Daily checklists', 'reports' => 'Completion reports'], $tab);

    [$w, $p] = ['1=1', []]; // lahat ay nakakakita
    /** Manager na may hawak sa branch na ito */
    $handles = fn(string $branch) => $ME['manager'] && (isset(my_branches()[$branch]) || ($ME['global'] && $branch === ''));
    $base = "SELECT t.*, e.full_name FROM ft_tasks t LEFT JOIN ft_people e ON e.id = t.employee_id WHERE $w";

    $prioTone = ['urgent' => 'bad', 'high' => 'warn', 'normal' => 'info', 'low' => ''];

    if ($tab === 'tasks') {

        $open = all("$base AND t.status <> 'completed' ORDER BY CASE t.priority WHEN 'urgent' THEN 1 WHEN 'high' THEN 2 WHEN 'normal' THEN 3 ELSE 4 END, t.due_at IS NULL, t.due_at LIMIT 200", $p);
        $count = ['pending' => 0, 'ongoing' => 0, 'overdue' => 0];
        
        foreach ($open as $t) { 
            
            $count[$t['status']]++; 
            
            if ($t['due_at'] && strtotime($t['due_at']) < time()) 
                
                $count['overdue']++; 
                
        }
        
        stats( [
            
            'Pending' => $count['pending'], 
            'Ongoing' => $count['ongoing'], 
            'Overdue' => $count['overdue']
            
        ]
        
        );

        if ($ME['manager']) {
            
            $checks = '<fieldset class="wide"><legend>Assign to (pick one or a whole team)</legend><div class="checks">';
            
            foreach (staff_list() as $s) 
                
                $checks .= '<label class="check"><input type="checkbox" name="employees[]" value="' . (int)$s['id'] . '"' . ($s['admin_id'] ? '' : ' disabled') . '>' . e(person_label($s)) . '</label>';
                $checks .= '</div></fieldset>';
            
            panel('+ Assign a task', form('create', field('Task title', 'title', 'text', 'required maxlength="150"') . select('Priority', 'priority', $PRIORITY, 'normal')
            . field('Deadline', 'deadline', 'datetime-local', '') . $checks . field('Details', 'details', 'textarea', ''), 'Assign task'));
        
        }

        heading('Open tasks');
        $rows = [];

        foreach ($open as $t) {

            $late = $t['due_at'] && strtotime($t['due_at']) < time();
            $act = '';

            if (is_me($t['employee_id']) || $handles($t['branch'])) {

                $act = $t['status'] === 'pending' ? btn('start', ['id' => $t['id']], 'Start') : '';
                $act .= drop('Finish', form('complete', field('Completion remarks', 'remarks', 'textarea'), 'Submit report', ['id' => $t['id']]), 'primary');

            }

            if ($handles($t['branch'])) 
                
                $act .= btn('delete', ['id' => $t['id']], 'Delete', 'danger', 'Delete this task?');

            $rows[] = [

                '<b>' . e($t['title']) . '</b><small>' . nl2br(e($t['details'])) . '</small>',
                e($t['full_name'] ?? 'Removed employee'),
                pill($PRIORITY[$t['priority']], $prioTone[$t['priority']]),
                e(dt($t['due_at'])) . ($late ? ' ' . pill('Overdue', 'bad') : ''),
                pill($STATUS[$t['status']], $t['status'] === 'ongoing' ? 'info' : 'warn'),
                $act ?: '—',

            ];

        }

        table( [
            
            'Task', 
            'Assigned to', 
            'Priority', 
            'Deadline', 
            'Status', 
            'Action'
            
        ], $rows, 'No open tasks.'
        
        );

    } elseif ($tab === 'checklists') {

        $today = date('Y-m-d');
        $day = get_date('date', $today);

        echo '<form class="row" method="get"><input type="hidden" name="tab" value="checklists">' . field('Date', 'date', 'date', '', $day) . '<button class="btn">View</button></form>';

        if ($ME['manager']) 
            
            panel('+ Add checklist item', form('add_item', select('Branch', 'branch', my_branches()) . select('Checklist', 'kind', $KIND) . field('Item', 'label'), 'Add item'));

        [$cw, $cp] = ['1=1', []];

        $items = all("SELECT i.*, l.done_by, l.done_at FROM ft_checklist_items i LEFT JOIN ft_checklist_logs l ON l.item_id = i.id AND l.log_date = ? WHERE i.active = 1 AND $cw ORDER BY i.branch, i.id", array_merge([$day], $cp));
        
        foreach (BRANCHES as $bk => $bn) {

            foreach ($KIND as $kk => $kn) {

                $list = array_filter($items, fn($i) => $i['branch'] === $bk && $i['kind'] === $kk);

                if (!$list) 
                    
                    continue;

                $done = count(array_filter($list, fn($i) => $i['done_at']));
                heading("$bn · $kn ($done/" . count($list) . ')');
                $rows = [];

                foreach ($list as $i) {

                    $act = $day === $today && isset(my_branches()[$bk]) ? btn('toggle_item', ['id' => $i['id']], $i['done_at'] ? 'Undo' : 'Mark done', $i['done_at'] ? '' : 'primary') : '';
                    
                    if ($handles($bk)) 
                        
                        $act .= btn('remove_item', ['id' => $i['id']], 'Remove', 'danger', 'Remove this item from the checklist?');
                        
                    $rows[] = [e($i['label']), $i['done_at'] ? pill('Done', 'good') . '<small>' . e($i['done_by']) . ' · ' . e(dt($i['done_at'], 'g:i A')) . '</small>' : pill('Not done', 'warn'), $act ?: '—'];
                
                }
        
                table( [
                    
                    'Item', 
                    'Status', 
                    'Action'
                    
                ], $rows);
            
            }
        
        }
        
        if (!$items) 
            
            echo '<div class="empty">No checklist items yet.</div>';

    } else {

        $from = get_date('from', date('Y-m-01'));
        $to = get_date('to', date('Y-m-d'));

        echo '<form class="row" method="get"><input type="hidden" name="tab" value="reports">' . field('From', 'from', 'date', '', $from) . field('To', 'to', 'date', '', $to) . '<button class="btn">View</button></form>';
        
        $done = all("$base AND t.status = 'completed' AND DATE(t.completed_at) BETWEEN ? AND ? ORDER BY t.completed_at DESC", array_merge($p, [$from, $to]));
        $onTime = count(array_filter($done, fn($t) => !$t['due_at'] || $t['completed_at'] <= $t['due_at']));

        stats( [
            
            'Completed' => count($done), 
            'On time' => $onTime, 
            'Late' => count($done) - $onTime
            
        ]
        
        );

        $rows = [];

        foreach ($done as $t) {

            $late = $t['due_at'] && $t['completed_at'] > $t['due_at'];
            $rows[] = [e($t['title']), e($t['full_name'] ?? '—'), e(dt($t['completed_at'])) . ' ' . pill($late ? 'Late' : 'On time', $late ? 'bad' : 'good'), nl2br(e($t['remarks'])),
                $handles($t['branch']) ? btn('reopen', ['id' => $t['id']], 'Reopen') : '—'];
        
        }
        
        table( [
            
            'Task', 
            'Employee', 
            'Completed', 
            'Remarks', 
            'Action'
            
        ], $rows, 'No completed tasks in this period.'
        
        );

    }
    
    layout_end();