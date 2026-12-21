<?php

    require_once __DIR__ . '/feat-core.php';

    $TYPES = ['morning' => 'Morning', 'afternoon' => 'Afternoon', 'evening' => 'Evening', 'rest' => 'Rest day'];
    $TIMES = ['morning' => ['06:00', '14:00'], 'afternoon' => ['11:00', '19:00'], 'evening' => ['14:00', '22:00']];
    $DAYS  = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    gate('shifts');

    handle( [
        
        'assign' => function () use ($TYPES, $TIMES) {
            
            require_manager();
            
            $emp = staff_or_fail(in_int('employee'));
            $type = in_choice('shift', $TYPES);
            $from = in_date('from'); $to = in_date('to', false) ?: $from;
            
            if ($to < $from) 
                
                throw new UserError('End date is before the start date.');
            
           if ((new DateTime($from))->diff(new DateTime($to))->days > 62) 
            
                throw new UserError('Schedule at most two months at a time.');
            
                $days = array_map('intval', (array)($_POST['days'] ?? []));
            
            if (!$days) 
                
                throw new UserError('Select at least one weekday.');
            
                $start = in_str('start', 5, false); $end = in_str('end', 5, false);
            
            foreach ([$start, $end] as $t) if ($t !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) 
                
                throw new UserError('Invalid time.');
            
            if ($type === 'rest') 
                
                $start = $end = '';
            
            else { 
                
                $start = $start ?: $TIMES[$type][0]; 
                $end = $end ?: $TIMES[$type][1]; 
                
            }

            $note = in_str('note', 150, false);
            $replace = !empty($_POST['replace']);
            $override = !empty($_POST['override']);
            
            $off = [];
            
            foreach (all(
                
                ' SELECT weekday 
                  FROM ft_availability 
                  WHERE employee_id = ? 
                  AND available = 0', [(int)$emp['id']]
                  
            ) 
            
            as $r
            
            ) 
                  
            $off[(int)$r['weekday']] = true;

            [$saved, $skipped, $unavail] = tx(function () use ($emp, $type, $from, $to, $days, $start, $end, $note, $replace, $override, $off) {

                $saved = $skipped = $unavail = 0;
                
                for ($d = new DateTime($from); 
                
                    $d->format('Y-m-d') <= $to; 
                    $d->modify('+1 day')) {

                        $wd = (int)$d->format('N'); 
                        $date = $d->format('Y-m-d');

                    if (!in_array($wd, $days, true)) 
                        
                        continue;

                    if ($type !== 'rest' && isset($off[$wd]) && !$override) { 
                        
                        $unavail++; 
                        
                        continue; 
                        
                    }

                    $old = one( 
                        
                        ' SELECT id FROM ft_shifts 
                          WHERE employee_id = ? 
                          AND shift_date = ?', [(int)$emp['id'], $date]
                          
                    );

                    if ($old && !$replace) { 
                        
                        $skipped++; 
                        
                        continue; 
                        
                    }
                    
                    if ($old) {
                        
                        run('UPDATE ft_shifts SET shift_type = ?, start_time = ?, end_time = ?, note = ? WHERE id = ?', [$type, $start, $end, $note, (int)$old['id']]);
                        run("UPDATE ft_swaps SET status = 'cancelled' WHERE shift_id = ? AND status = 'pending'", [(int)$old['id']]);
                    
                    } else insert('ft_shifts', [
                        
                        'employee_id' => (int)$emp['id'], 
                        'shift_date' => $date, 
                        'shift_type' => $type, 
                        'start_time' => $start, 
                        'end_time' => $end, 
                        'note' => $note
                        
                    ]
                    
                    );
                    
                    $saved++;
                
                }
                
                return [$saved, $skipped, $unavail];
            
            }
            
            );

            if ($saved) 
                
                notify([(int)$emp['id']], "Schedule updated: $saved day(s) from " . dt($from, 'M j') . ' to ' . dt($to, 'M j') . " ({$TYPES[$type]})", 'admin-shifts.php');

                $msg = "$saved day(s) scheduled.";
            
            if ($skipped) 
                
                $msg .= " $skipped skipped because a shift already exists (tick Replace to overwrite).";
            
            if ($unavail) 
                
                $msg .= " $unavail skipped because the employee marked that day unavailable.";
            
            return $msg;
        
        },

        'remove' => function () {
            
            require_manager();
            $s = one('SELECT * FROM ft_shifts WHERE id = ?', [in_int('id')]);
            
            if (!$s) 
                
                throw new UserError('Shift not found.');
            
            staff_or_fail((int)$s['employee_id']);
            
            run("UPDATE ft_swaps SET status = 'cancelled' WHERE shift_id = ? AND status = 'pending'", [(int)$s['id']]);
            run('DELETE FROM ft_shifts WHERE id = ?', [(int)$s['id']]);
            
            notify([(int)$s['employee_id']], 'Your shift on ' . dt($s['shift_date'], 'M j') . ' was removed.', 'admin-shifts.php');
            
            return 'Shift removed.';
        
        },

        'availability' => function () use ($DAYS) {
            
            if (!my_emp_id()) 
                
                throw new UserError('Your account is not linked to an employee record.');
            
            $av = array_map('intval', (array)($_POST['available'] ?? []));
            $note = in_str('note', 150, false);
            
            tx(function () use ($DAYS, $av, $note) {
                
                run('DELETE FROM ft_availability WHERE employee_id = ?', [my_emp_id()]);
                
                foreach (array_keys($DAYS) as $d) 
                    
                    insert('ft_availability', [
                        
                        'employee_id' => my_emp_id(), 
                        'weekday' => $d, 
                        'available' => in_array($d, $av, true) ? 1 : 0, 
                        'note' => $note
                        
                    ]
                    
                );

            }
            
            );

            return 'Availability saved.';
        
        },
        
        'swap' => function () {

            [$mw, $mp] = mine('employee_id');
            
            $s = one("SELECT * FROM ft_shifts WHERE id = ? AND $mw AND shift_date >= ?", array_merge([in_int('shift')], $mp, [date('Y-m-d')]));
            
            if (!$s) 
                
                throw new UserError('Choose one of your upcoming shifts.');
            
            $to = in_int('colleague');
            $mate = one("SELECT id FROM ft_people WHERE id = ? AND branch <> '' AND branch = (SELECT branch FROM ft_people WHERE id = ?)", [$to, (int)$s['employee_id']]);
            
            if (!$mate || is_me($to)) 
                
                throw new UserError('Choose a colleague from your branch.');
            
            if (one("SELECT id FROM ft_swaps WHERE shift_id = ? AND status = 'pending'", [(int)$s['id']])) 
                
                throw new UserError('That shift already has a pending request.');
            
            insert('ft_swaps', ['shift_id' => (int)$s['id'], 'from_employee_id' => (int)$s['employee_id'], 'to_employee_id' => $to, 'shift_date' => $s['shift_date'], 'reason' => in_str('reason', 255)]);
            
            return 'Swap request sent for manager approval.';
        
        },

        'decide' => function () use ($ME) {

            require_manager();
            
            $ok = in_choice('decision', ['approved' => 1, 'rejected' => 1]);
            $w = one("SELECT * FROM ft_swaps WHERE id = ? AND status = 'pending'", [in_int('id')]);
            
            if (!$w) 
                
                throw new UserError('Request not found or already decided.');
            
            $from = (int)$w['from_employee_id']; $to = (int)$w['to_employee_id'];
            
            staff_or_fail($from); staff_or_fail($to);
            
            if (is_me($from) && !$ME['global']) 
                
                throw new UserError('You cannot decide your own request.');
            
            tx(function () use ($w, $ok, $from, $to, $ME) {
                
                if ($ok === 'approved') {

                    $mine = one('SELECT * FROM ft_shifts WHERE id = ? AND employee_id = ?', [(int)$w['shift_id'], $from]);
                    
                    if (!$mine) 
                        
                        throw new UserError('The original shift has changed. Reject this request.');
                    
                    $theirs = one('SELECT * FROM ft_shifts WHERE employee_id = ? AND shift_date = ?', [$to, $mine['shift_date']]);
                    
                    if ($theirs) { // magpapalit ng oras ang dalawa
                        
                        foreach ([[$mine['id'], $theirs], [$theirs['id'], $mine]] as [$id, $src])
                            
                            run('UPDATE ft_shifts SET shift_type = ?, start_time = ?, end_time = ?, note = ? WHERE id = ?', [$src['shift_type'], $src['start_time'], $src['end_time'], $src['note'], (int)$id]);
                        
                        run("UPDATE ft_swaps SET status = 'cancelled' WHERE shift_id = ? AND status = 'pending'", [(int)$theirs['id']]);
                    
                    } else run('UPDATE ft_shifts SET employee_id = ? WHERE id = ?', [$to, (int)$mine['id']]);

                }

                run('UPDATE ft_swaps SET status = ?, decided_by = ? WHERE id = ?', [$ok, $ME['name'], (int)$w['id']]);
                
                notify([$from, $to], 'Shift swap for ' . dt($w['shift_date'], 'M j') . " was $ok.", 'admin-shifts.php');
            
            }
            
            );

            return "Request $ok.";
        
        },
    
    ]
    
    );

    $tab = get_choice('tab', ['schedule' => 1, 'availability' => 1, 'swaps' => 1], 'schedule');

    layout_start('Shift Schedule');

        include __DIR__ . '/staff-premium.php';
    tabs( [
        
        'schedule' => 'Schedule', 
        'availability' => 'Availability', 
        'swaps' => 'Swap requests'
        
    ], $tab);

    $team = staff_list(); // mga puwede kong i-schedule
    $staff = all('SELECT * FROM ft_people ORDER BY full_name'); // makikita ng lahat
    $ids = array_map(fn($s) => (int)$s['id'], $staff);
    $handles = fn($id) => $ME['manager'] && in_array((int)$id, array_map(fn($s) => (int)$s['id'], $team), true);
    $in = $ids ? implode(',', $ids) : '0'; // integers lang

    if ($tab === 'schedule') {

        $view = get_choice('view', ['week' => 1, 'month' => 1], 'week');
        $anchor = new DateTime(get_date('date', date('Y-m-d')));
        
        if ($view === 'week') { 
            
            $start = (clone $anchor)->modify('-' . ($anchor->format('N') - 1) . ' days'); 
            $end = (clone $start)->modify('+6 days'); 
            $step = '7 days'; 
            
        }

        else { 
            
            $start = (clone $anchor)->modify('first day of this month'); 
            $end = (clone $anchor)->modify('last day of this month'); 
            $step = '1 month'; 
            
        }

        $nav = fn(DateTime $d) => '?tab=schedule&view=' . $view . '&date=' . $d->format('Y-m-d');

        echo '<form class="row" method="get"><input type="hidden" name="tab" value="schedule">' . select('View', 'view', ['week' => 'Weekly', 'month' => 'Monthly'], $view, '') . field('Date', 'date', 'date', '', $anchor->format('Y-m-d')) . '<button class="btn">Show</button>'
            . '<a class="btn" href="' . e($nav((clone $start)->modify("-$step"))) . '">← Previous</a><a class="btn" href="' . e($nav((clone $start)->modify("+$step"))) . '">Next →</a></form>';

        if ($ME['manager']) {
            
            $dayChecks = '<fieldset class="wide"><legend>Weekdays included</legend><div class="checks">';
            
            foreach ($DAYS as $n => $d) 
                
                $dayChecks .= '<label class="check"><input type="checkbox" name="days[]" value="' . $n . '" checked>' . $d . '</label>';
            
            $dayChecks .= '</div></fieldset>';
            
            panel('+ Assign shifts or rest days', form('assign', select('Employee', 'employee', staff_options($team, true)) . select('Shift', 'shift', $TYPES)
                . field('From', 'from', 'date', 'required', date('Y-m-d')) . field('To (optional)', 'to', 'date', '') . field('Start time (optional)', 'start', 'time', '') . field('End time (optional)', 'end', 'time', '')
                . field('Note', 'note', 'text', 'maxlength="150"') . $dayChecks
                . '<div class="wide checks"><label class="check"><input type="checkbox" name="replace" value="1">Replace existing shifts</label><label class="check"><input type="checkbox" name="override" value="1">Schedule even if marked unavailable</label></div>', 'Save schedule'));
        
        }

        $shifts = all("SELECT s.*, e.full_name, e.branch FROM ft_shifts s JOIN ft_people e ON e.id = s.employee_id WHERE s.employee_id IN ($in) AND s.shift_date BETWEEN ? AND ? ORDER BY s.shift_date, s.start_time, e.full_name", [$start->format('Y-m-d'), $end->format('Y-m-d')]);
        $count = array_fill_keys(array_keys($TYPES), 0);

        foreach ($shifts as $s) 
            
            $count[$s['shift_type']]++;

        stats( [
            
            'Morning' => $count['morning'], 
            'Afternoon' => $count['afternoon'], 
            'Evening' => $count['evening'], 
            'Rest days' => $count['rest']
            
        ]
        
        );

        heading($start->format('M j') . ' – ' . $end->format('M j, Y'));
        
        $tone = [
            
            'morning' => 'warn', 
            'afternoon' => 'info', 
            'evening' => 'good', 
            'rest' => ''
            
        ];

        $rows = [];

        foreach ($shifts as $s) {

            $mine = is_me($s['employee_id']);
            $rows[] = [e(dt($s['shift_date'], 'D, M j')), '<b>' . e($s['full_name']) . '</b>' . ($mine ? ' ' . pill('You', 'good') : '') . '<small>' . e(ucfirst($s['branch'])) . '</small>',
                pill($TYPES[$s['shift_type']], $tone[$s['shift_type']]), $s['start_time'] ? e(date('g:i A', strtotime($s['start_time'])) . ' – ' . date('g:i A', strtotime($s['end_time']))) : '—',
                e($s['note'] ?: '—'), ($handles($s['employee_id']) ? btn('remove', ['id' => $s['id']], 'Remove', 'danger', 'Remove this shift?') : '') ?: '—'];
        
        }
        
        table( [
            
            'Date', 
            'Employee', 
            'Shift', 
            'Time', 
            'Note', 
            'Action'
            
        ], $rows, 'No shifts scheduled for this period.');
        

        // Babala kung may araw na walang naka-duty sa branch
        {
            $gaps = [];

            foreach (BRANCHES as $bk => $bn) {
                
                for ($d = max(clone $start, new DateTime('today')); 
                
                    $d <= $end; 
                    $d->modify('+1 day')) {

                    $have = [];
                    
                    foreach ($shifts as $s) 
                        
                        if ($s['shift_date'] === $d->format('Y-m-d') && strtolower($s['branch']) === $bk) 
                            
                            $have[$s['shift_type']] = true;

                    $miss = array_filter( [
                        
                        'morning', 
                        'afternoon', 
                        'evening'
                        
                    ], fn($t) => !isset($have[$t])
                    
                    );

                    if ($miss)
                        
                        $gaps[] = [
                            
                            e($d->format('D, M j')), 
                            e($bn), 
                            e(implode(', ', array_map(fn($t) => $TYPES[$t], $miss)))
                            
                        ];

                }

            }

            if ($gaps) { 
                
                echo '<details class="panel"><summary>Coverage gaps (' . count($gaps) . ')</summary><div class="panel-body">'; table(['Date', 'Branch', 'No one assigned'], $gaps); 
                echo '</div></details>'; 
                
            }

        }

    } elseif ($tab === 'availability') {

        if (my_emp_id()) {

            $mine = [];
            
            foreach (all('SELECT * FROM ft_availability WHERE employee_id = ?', [my_emp_id()]) as $r) $mine[(int)$r['weekday']] = $r;
            
            $f = '<fieldset class="wide"><legend>Days I can work</legend><div class="checks">';
            
            foreach ($DAYS as $n => $d) 
                
                $f .= '<label class="check"><input type="checkbox" name="available[]" value="' . $n . '"' . (!isset($mine[$n]) || $mine[$n]['available'] ? ' checked' : '') . '>' . $d . '</label>';
                $f .= '</div></fieldset>' . field('Note to manager', 'note', 'text', 'maxlength="150"', $mine ? reset($mine)['note'] : '');
            
            panel('My availability', form('availability', $f, 'Save availability'), true);
        
        }
        
        {

            heading('Team availability');
            $map = [];

            foreach (all("SELECT * FROM ft_availability WHERE employee_id IN ($in)") as $r) 
                
                $map[$r['employee_id']][] = $r;

            $rows = [];
            
            foreach ($staff as $s) {
                
                $list = $map[$s['id']] ?? [];

                $ok = array_map(fn($r) => substr($DAYS[(int)$r['weekday']], 0, 3), 
                      array_filter($list, fn($r) => $r['available']));

                $rows[] = [
                    
                    e($s['full_name']), 
                    e(ucfirst($s['branch'])), $list ? e(implode(', ', $ok) ?: 'None') : pill('Not submitted'), 
                    e($list[0]['note'] ?? '' ?: '—')
                    
                ];

            }

            table( [
                
                'Employee', 
                'Branch', 
                'Available days', 
                'Note'
                
            ], $rows, 'No employees found.');
        
        }

    } else {

        if (my_emp_id()) {

            $opts = ['' => '— Select —'];
            [$mw, $mp] = mine('employee_id');
            
            foreach (all("SELECT * FROM ft_shifts WHERE $mw AND shift_date >= ? ORDER BY shift_date LIMIT 60", array_merge($mp, [date('Y-m-d')])) as $s) 
                
                $opts[$s['id']] = dt($s['shift_date'], 'D, M j') . ' · ' . $TYPES[$s['shift_type']];

            $mates = ['' => '— Select —'];
            
            foreach (all("SELECT id, full_name FROM ft_people WHERE branch <> '' AND branch = ? AND id <> ? ORDER BY full_name", [$ME['emp']['branch'] ?? '', my_emp_id()]) as $m) 
                
                $mates[$m['id']] = $m['full_name'];

            panel('+ Request a shift swap', form('swap', select('My shift', 'shift', $opts) . select('Swap with', 'colleague', $mates) . field('Reason', 'reason', 'text', 'required maxlength="255"'), 'Send request'));
        
        }

        $q = "SELECT w.*, a.full_name AS from_name, b.full_name AS to_name FROM ft_swaps w LEFT JOIN ft_people a ON a.id = w.from_employee_id LEFT JOIN ft_people b ON b.id = w.to_employee_id WHERE ";
        $swaps = all($q . '1=1 ORDER BY w.id DESC LIMIT 100');
        
        $tone = ['pending' => 'warn', 'approved' => 'good', 'rejected' => 'bad', 'cancelled' => ''];
        $rows = [];

        foreach ($swaps as $w) {
            
            $act = ($handles($w['from_employee_id']) && $w['status'] === 'pending') ? btn('decide', ['id' => $w['id'], 'decision' => 'approved'], 'Approve', 'primary') . btn('decide', ['id' => $w['id'], 'decision' => 'rejected'], 'Reject', 'danger') : e($w['decided_by'] ? 'By ' . $w['decided_by'] : '—');
            $rows[] = [e(dt($w['shift_date'], 'D, M j')), e($w['from_name']), e($w['to_name']), e($w['reason']), pill(ucfirst($w['status']), $tone[$w['status']]), $act];

        }

        table( [
            
            'Shift date', 
            'From', 
            'To', 
            'Reason', 
            'Status', 
            'Decision'
            
        ], $rows, 'No swap requests.'
        
        );

    }
    
    layout_end();