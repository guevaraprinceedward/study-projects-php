<?php

    require_once __DIR__ . '/feat-core.php';

    $TYPES = ['morning' => 'Morning', 'afternoon' => 'Afternoon', 'evening' => 'Evening', 'rest' => 'Rest day'];
    $TIMES = ['morning' => ['06:00', '14:00'], 'afternoon' => ['11:00', '19:00'], 'evening' => ['14:00', '22:00']];
    $DAYS  = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    gate('shifts');

    handle([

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

            $start = in_str('start', 5, false); 
            $end = in_str('end', 5, false);

            foreach ([$start, $end] as $t)

                if ($t !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) 
                    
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

            foreach (all('SELECT weekday FROM ft_availability WHERE employee_id = ? AND available = 0', [(int)$emp['id']]) as $r)
                $off[(int)$r['weekday']] = true;

            [$saved, $skipped, $unavail] = tx(function () use ($emp, $type, $from, $to, $days, $start, $end, $note, $replace, $override, $off) {
                $saved = $skipped = $unavail = 0;

                for ($d = new DateTime($from); $d->format('Y-m-d') <= $to; $d->modify('+1 day')) {

                    $wd = (int)$d->format('N');
                    $date = $d->format('Y-m-d');

                    if (!in_array($wd, $days, true)) 
                        
                        continue;

                    if ($type !== 'rest' && isset($off[$wd]) && !$override) { 
                        
                        $unavail++; 
                        
                        continue; 
                        
                    }

                    $old = one('SELECT id FROM ft_shifts WHERE employee_id = ? AND shift_date = ?', [(int)$emp['id'], $date]);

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

            insert('ft_swaps', [
                
                'shift_id' => (int)$s['id'], 
                'from_employee_id' => (int)$s['employee_id'], 
                'to_employee_id' => $to, 
                'shift_date' => $s['shift_date'], 
                'reason' => in_str('reason', 255)
                
            ]
            
            );
            
            return 'Swap request sent for manager approval.';

        },

        'decide' => function () use ($ME) {

            require_manager();

            $ok = in_choice('decision', ['approved' => 1, 'rejected' => 1]);
            $w = one("SELECT * FROM ft_swaps WHERE id = ? AND status = 'pending'", [in_int('id')]);

            if (!$w) 
                
                throw new UserError('Request not found or already decided.');

            $from = (int)$w['from_employee_id']; $to = (int)$w['to_employee_id'];

            staff_or_fail($from); 
            staff_or_fail($to);
            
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

    $chip = fn(string $text, string $tone = '') => '<span class="st-chip ' . $tone . '">' . e($text) . '</span>';
    $initial = fn($name) => '<span class="st-av">' . e(mb_strtoupper(mb_substr((string)$name, 0, 1))) . '</span>';

    layout_start('Shift Schedule');
?>
<style>

    .st {

        --line:rgba(255,255,255,.09);
        --glass:rgba(255,255,255,.045);
        --gold:#c9a84c;
        --dim:#9a988a;
        display:flex;
        flex-direction:column;
        gap:22px;
        color:#ebe8de

    }

    .st-tabs {

        display:flex;
        gap:4px;
        padding:5px;
        width:fit-content;
        max-width:100%;
        overflow-x:auto;
        border:1px solid var(--line);
        border-radius:99px;
        background:var(--glass)

    }

    .st-tabs a {

        padding:10px 20px;
        border-radius:99px;
        color:var(--dim);
        text-decoration:none;
        font-size:13.5px;
        white-space:nowrap;
        transition:.2s

    }

    .st-tabs a.on {

        background:var(--gold);
        color:#17130a;
        font-weight:600

    }

    .st-stats {

        display:flex;
        flex-wrap:wrap;
        border:1px solid var(--line);
        border-radius:20px;
        background:var(--glass)

    }

    .st-stats div {

        flex:1 1 130px;
        padding:20px 24px;
        border-right:1px solid var(--line)

    }

    .st-stats div:last-child {

        border:0

    }

    .st-stats b {

        display:block;
        font-size:34px;
        font-weight:600;
        line-height:1.1

    }

    .st-stats span {

        font-size:12.5px;
        color:var(--dim)

    }

    .st-board {

        display:grid;
        grid-template-columns:repeat(2,minmax(0,1fr));
        gap:18px;
        align-items:start

    }

    .st-col {

        padding:14px;
        border:1px solid var(--line);
        border-radius:22px;
        background:rgba(0,0,0,.18);
        display:flex;
        flex-direction:column;
        gap:12px

    }

    .st h3 {

        margin:0;
        font-size:15px;
        font-weight:600;
        display:flex;
        justify-content:space-between;
        align-items:center;
        gap:10px

    }

    .st-card,.st-group {

        padding:18px;
        border:1px solid var(--line);
        border-radius:16px;
        background:var(--glass);
        box-shadow:inset 0 1px 0 rgba(255,255,255,.07)

    }

    .st-card {

        display:flex;
        flex-direction:column;
        gap:11px;
        transition:border-color .2s

    }

    .st-card:hover {

        border-color:rgba(201,168,76,.4)

    }

    .st-card.late {

        border-color:rgba(238,123,123,.5)

    }

    .st-card p {

        margin:0;
        font-size:13px;
        color:var(--dim);
        line-height:1.6;
        overflow-wrap:anywhere

    }

    .st-row {

        display:flex;
        flex-wrap:wrap;
        align-items:center;
        gap:8px

    }

    .st-av {

        width:30px;
        height:30px;
        flex:none;
        display:grid;
        place-items:center;
        border-radius:50%;
        font-size:12px;
        font-weight:600;
        color:var(--gold);
        background:rgba(201,168,76,.13)

    }

    .st-chip {

        padding:4px 11px;
        border-radius:99px;
        font-size:11.5px;
        border:1px solid var(--line);
        white-space:nowrap

    }

    .st-chip.bad {

        color:#f08a8a;
        background:rgba(240,138,138,.12)

    }

    .st-chip.warn {

        color:#efb05c;
        background:rgba(239,176,92,.12)

    }

    .st-chip.info {

        color:#86bdfa;
        background:rgba(134,189,250,.12)

    }

    .st-chip.good {

        color:#7fc466;
        background:rgba(127,196,102,.12)

    }

    .st-bar {

        height:6px;
        margin:12px 0;
        border-radius:99px;
        background:rgba(255,255,255,.08);
        overflow:hidden

    }

    .st-bar i {

        display:block;
        height:100%;
        background:var(--gold)

    }

    .st-grid {

        display:grid;
        grid-template-columns:repeat(auto-fill,minmax(min(320px,100%),1fr));
        gap:16px;
        align-items:start

    }

    .st-item {

        display:flex;
        flex-wrap:wrap;
        align-items:center;
        justify-content:space-between;
        gap:8px;
        padding:11px 0;
        border-top:1px solid var(--line);
        font-size:13.5px

    }

    .st-item small {

        display:block;
        color:var(--dim)

    }

    .st-time {

        display:flex;
        flex-direction:column;
        gap:12px;
        padding-left:18px;
        border-left:2px solid var(--line)

    }

    .st input:not([type=checkbox]),.st select,.st textarea {

        min-height:42px;
        padding:9px 12px;
        border-radius:12px;
        border:1px solid var(--line);
        background:rgba(0,0,0,.25);
        color:inherit;
        font:inherit;
        max-width:100%;
        color-scheme:dark

    }

    .st input:focus,.st select:focus,.st textarea:focus {

        outline:2px solid var(--gold);
        outline-offset:1px

    }

    .st option {

        background:#1a1b18

    }

    .st button {

        border-radius:11px;
        cursor:pointer;
        transition:filter .2s,transform .15s

    }

    .st button:hover {

        filter:brightness(1.18)

    }

    .st button:active {

        transform:scale(.96)

    }

    .st .row {

        display:flex;
        flex-wrap:wrap;
        align-items:end;
        gap:10px

    }

    .st .checks {

        display:flex;
        flex-wrap:wrap;
        gap:8px

    }

    .st .check {

        padding:8px 13px;
        border:1px solid var(--line);
        border-radius:99px

    }

    .st .empty {

        padding:30px;
        text-align:center;
        color:var(--dim);
        border:1px dashed var(--line);
        border-radius:16px

    }

    /* Premium polish */

    .st h3,.st-stats b {

        font-family:'Cormorant Garamond',serif;
        color:#f6f1e3;
        font-variant-numeric:lining-nums

    }

    .st h3 {

        font-size:19px;
        font-weight:700

    }

    .st-stats b {

        font-size:38px;
        color:var(--gold)

    }

    .st-stats,.st-col,.st-card,.st-group {

        border-radius:18px

    }

    .st-card,.st-group {

        padding:22px;
        box-shadow:inset 0 1px 0 rgba(255,255,255,.07),0 18px 40px -28px rgba(0,0,0,.9)

    }

    .st-col {

        background:rgba(255,255,255,.02)

    }

    .st-bar {

        height:5px

    }

    /* Glass layer */

    body {

        background-image:radial-gradient(circle at 32% 18%,rgba(201,168,76,.17),transparent 34%),radial-gradient(circle at 88% 62%,rgba(106,170,82,.09),transparent 32%),radial-gradient(circle at 8% 92%,rgba(192,57,43,.09),transparent 30%);
        background-attachment:fixed

    }

    #sidebar {

        background:rgba(20,21,18,.65);
        backdrop-filter:blur(24px)

    }

    .topbar {

        background:rgba(12,13,11,.5);
        backdrop-filter:blur(24px)

    }

    .st-tabs,.st-stats div,.st details {

        backdrop-filter:blur(22px) saturate(140%)

    }

    .st-stats {

        gap:16px;
        border:0;
        background:none;
        border-radius:0

    }

    .st-stats div,.st-stats div:last-child,.st-col,.st-group,.st details {

        border:1px solid rgba(255,255,255,.11);
        border-radius:22px;
        background:rgba(255,255,255,.045);
        box-shadow:inset 0 1px 0 rgba(255,255,255,.1),0 24px 48px -30px #000

    }

    .st-stats div {

        display:flex;
        justify-content:space-between;
        align-items:center;
        gap:12px;
        transition:transform .25s,border-color .25s

    }

    .st-stats div:hover {

        transform:translateY(-3px);
        border-color:rgba(201,168,76,.45)

    }

    .st-stats p {

        margin:0

    }

    .st-stats svg {

        width:46px;
        height:46px;
        flex:none;
        padding:11px;
        border-radius:14px;
        color:var(--gold);
        background:rgba(201,168,76,.11);
        border:1px solid rgba(201,168,76,.24)

    }

    .st details {

        padding:0;
        overflow:visible

    }

    .st summary {

        display:flex;
        align-items:center;
        min-height:62px;
        padding:0 24px;
        list-style:none;
        cursor:pointer;
        color:var(--gold);
        font-weight:600

    }

    .st summary::-webkit-details-marker {

        display:none

    }

    .st summary::after {

        content:'\203A';
        margin-left:auto;
        font-size:26px;
        transition:transform .25s

    }

    .st details[open]>summary::after {

        transform:rotate(90deg)

    }

    .st details>:not(summary) {

        padding:0 24px 22px

    }

    .st-col {

        padding:18px

    }

    .st-col>.empty {

        display:flex;
        flex-direction:column;
        align-items:center;
        gap:12px;
        padding:40px 20px;
        border-color:rgba(255,255,255,.1);
        background:rgba(0,0,0,.16)

    }

    .st-col>.empty::before {

        content:'';
        width:46px;
        height:46px;
        border-radius:50%;
        border:1px solid rgba(201,168,76,.35);
        background:rgba(201,168,76,.08) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23c9a84c' stroke-width='1.8'%3E%3Cpath d='m5 12 5 5 9-10'/%3E%3C/svg%3E") center/22px no-repeat

    }

    /* Assign panel */

    .st details.st-panel {

        overflow:hidden

    }

    .st details.st-panel summary::after {

        transition:transform .4s cubic-bezier(.22,1,.36,1)

    }

    .st details.st-panel.closing>summary::after {

        transform:none

    }

    .st details.st-panel[open]>summary {

        border-bottom:1px solid rgba(255,255,255,.09);
        margin-bottom:22px

    }

    .st-panel form {

        display:grid;
        grid-template-columns:repeat(3,minmax(0,1fr));
        gap:18px;
        align-items:start

    }

    .st-panel form label:not(.check) {

        display:flex;
        flex-direction:column;
        gap:7px;
        margin:0;
        font-size:12.5px;
        color:var(--dim)

    }

    .st-panel form label:not(.check) :is(input,select,textarea) {

        width:100%;
        color:#ebe8de;
        transition:border-color .2s,box-shadow .2s

    }

    .st-panel form :is(input,select,textarea):focus {

        outline:0;
        border-color:var(--gold);
        box-shadow:0 0 0 3px rgba(201,168,76,.18)

    }

    .st-panel form :is(fieldset,.wide,:has(>textarea),button:not([type=button])) {

        grid-column:1/-1

    }

    .st-panel fieldset {

        border:0;
        padding:0;
        margin:0;
        min-width:0

    }

    .st-panel legend {

        margin-bottom:10px;
        font-size:12.5px;
        color:var(--dim)

    }

    .st-panel .check {

        display:inline-flex;
        align-items:center;
        gap:8px;
        margin:0;
        font-size:13px;
        cursor:pointer;
        transition:background .2s,border-color .2s

    }

    .st-panel .check:hover {

        border-color:rgba(201,168,76,.5)

    }

    .st-panel .check:has(:checked) {

        background:rgba(201,168,76,.14);
        border-color:var(--gold);
        color:#f6f1e3

    }

    .st-panel .check:has(:disabled) {

        opacity:.45;
        cursor:not-allowed

    }

    .st-panel .check input {

        accent-color:var(--gold)

    }

    .st-panel textarea {

        min-height:100px;
        resize:vertical

    }

    .st-panel form button:not([type=button]) {

        justify-self:end;
        min-height:44px;
        padding:0 26px;
        border:0;
        background:var(--gold);
        color:#17130a;
        font-weight:600

    }

    @media(max-width:820px) {

        .st-panel form {

            grid-template-columns:1fr

        }

        .st-panel form button:not([type=button]) {

            justify-self:stretch

        }

    }

    @media(max-width:820px) {

        .st-board {

            grid-template-columns:1fr

        }

        .st input,.st select,.st textarea {

            font-size:16px

        }

    }

    @media(prefers-reduced-motion:reduce) {

        .st * {

            transition:none!important

        }

    }

    .sh-days {

        display:grid;
        grid-template-columns:repeat(auto-fill,minmax(min(250px,100%),1fr));
        gap:14px;
        align-items:start

    }

    .sh-day.today {

        border-color:var(--gold);
        box-shadow:0 0 0 3px rgba(201,168,76,.14)

    }

    .sh-date {

        display:flex;
        align-items:center;
        gap:12px;
        margin-bottom:12px

    }

    .st .sh-date b {

        font:700 34px/1 'Cormorant Garamond',serif;
        color:var(--gold)

    }

    .sh-date span {

        font-size:12.5px;
        color:var(--dim);
        line-height:1.4

    }

    .sh-date .st-chip {

        margin-left:auto

    }

    .sh-shift {

        margin-top:8px;
        padding:12px;
        border-radius:14px;
        background:rgba(0,0,0,.22);
        border-left:3px solid var(--line);
        display:flex;
        flex-direction:column;
        gap:8px;
        font-size:13px

    }

    .sh-shift.morning {

        border-left-color:#efb05c

    }

    .sh-shift.afternoon {

        border-left-color:#86bdfa

    }

    .sh-shift.evening {

        border-left-color:var(--gold)

    }

    .sh-shift small {

        color:var(--dim)

    }

    .sh-off {

        padding:14px 0 4px;
        font-size:12.5px;
        color:var(--dim);
        text-align:center

    }

    .sh-week {

        display:flex;
        gap:6px;
        flex-wrap:wrap

    }

    .sh-week span {

        width:40px;
        padding:7px 0;
        text-align:center;
        font-size:11.5px;
        border-radius:10px;
        border:1px solid var(--line);
        color:var(--dim)

    }

    .sh-week span.on {

        background:rgba(201,168,76,.15);
        border-color:rgba(201,168,76,.5);
        color:#f6f1e3

    }

    .st a.btn {

        text-decoration:none

    }

    /* ── Analytics look ── */

    #mainContent {

        background:radial-gradient(560px 440px at 10% 12%,rgba(201,168,76,.15),transparent 70%),radial-gradient(600px 480px at 94% 38%,rgba(106,170,82,.09),transparent 70%),radial-gradient(640px 500px at 40% 96%,rgba(192,57,43,.10),transparent 70%)

    }

    #mainContent .topbar {

        background:rgba(11,11,9,.55);
        border-bottom-color:rgba(255,255,255,.07)

    }

    .st {

        container-type:inline-size;
        width:100%;
        max-width:1400px;
        min-width:0;
        gap:22px

    }

    .st * {

        box-sizing:border-box;
        min-width:0

    }

    .st-tabs {

        gap:2px;
        padding:4px;
        border-radius:26px;
        border-color:rgba(255,255,255,.08);
        background:rgba(255,255,255,.04);
        flex:none

    }

    .st-tabs a {

        flex:none;
        padding:9px 18px;
        border:1px solid transparent;
        border-radius:22px;
        font-size:12.5px;
        font-weight:500

    }

    .st-tabs a.on {

        background:rgba(201,168,76,.2);
        border-color:rgba(201,168,76,.5);
        color:var(--gold);
        box-shadow:0 4px 14px rgba(201,168,76,.15)

    }

    .st .st-stats div,.st .st-col,.st .st-group,.st .st-card,.st details {

        background:linear-gradient(145deg,rgba(255,255,255,.075),rgba(255,255,255,.022));
        border:1px solid rgba(255,255,255,.10);
        border-radius:18px;
        box-shadow:0 18px 40px rgba(0,0,0,.28),inset 0 1px 0 rgba(255,255,255,.07);
        -webkit-backdrop-filter:blur(18px);
        backdrop-filter:blur(18px)

    }

    .st .st-col,.st .st-card {

        -webkit-backdrop-filter:none;
        backdrop-filter:none

    }

    .st .st-card.late {

        border-color:rgba(238,123,123,.5)

    }

    .st .sh-day.today {

        border-color:var(--gold)

    }

    .st .st-stats {

        display:grid;
        grid-template-columns:repeat(auto-fit,minmax(180px,1fr));
        gap:14px

    }

    .st .st-stats div {

        display:block;
        padding:20px

    }

    .st .st-stats p {

        display:flex;
        flex-direction:column-reverse;
        gap:6px

    }

    .st .st-stats span {

        font-size:10.5px;
        letter-spacing:.14em;
        text-transform:uppercase;
        color:#a6a390

    }

    .st .st-stats b {

        font-size:clamp(28px,2.6vw,36px);
        color:#f0ead8

    }

    .st .st-stats div:first-child b {

        color:var(--gold)

    }

    .st .st-stats svg {

        display:none

    }

    .st>h3 {

        justify-content:flex-start;
        font-size:22px;
        white-space:nowrap

    }

    .st>h3::after {

        content:'';
        flex:1;
        height:1px;
        background:rgba(255,255,255,.09)

    }

    .st .st-col h3,.st .st-group h3 {

        font-size:20px

    }

    .st .row {

        padding:0

    }

    .st .row>:is(.btn,a) {

        min-height:42px;
        display:inline-flex;
        align-items:center;
        justify-content:center;
        padding:0 16px

    }

    @container (max-width:900px) {

        .st-panel form {

            grid-template-columns:repeat(2,minmax(0,1fr))

        }

    }

    @container (max-width:600px) {

        .st-tabs {

            width:100%

        }

        .st-tabs a {

            flex:1 0 auto;
            text-align:center;
            padding:9px 12px

        }

        .st .st-stats {

            grid-template-columns:repeat(2,minmax(0,1fr));
            gap:10px

        }

        .st .st-stats div {

            padding:14px

        }

        .st .st-stats div:last-child:nth-child(odd) {

            grid-column:1/-1

        }

        .st-panel form {

            grid-template-columns:1fr

        }

        .st .row>* {

            flex:1 1 130px

        }

        .st>h3 {

            font-size:19px;
            white-space:normal

        }

        .st .st-group,.st .st-card {

            padding:16px

        }

        .st-time {

            padding-left:12px

        }

    }

    .st .sh-days {

        grid-template-columns:minmax(0,1fr)

    }

    @container (min-width:520px) {

        .st .sh-days {

            grid-template-columns:repeat(2,minmax(0,1fr))

        }

    }

    @container (min-width:900px) {

        .st .sh-days {

            grid-template-columns:repeat(4,minmax(0,1fr))

        }

    }

    @container (min-width:1360px) {

        .st .sh-days {

            grid-template-columns:repeat(7,minmax(0,1fr))

        }

        .st .sh-day {

            padding:14px

        }

        .sh-date {

            flex-wrap:wrap;
            gap:8px

        }

    }

    .sh-shift b {

        overflow-wrap:anywhere

    }

</style>
<div class="st">
<nav class="st-tabs">
<?php foreach (['schedule' => 'Schedule', 'availability' => 'Availability', 'swaps' => 'Swap requests'] as $k => $label): ?>
    <a href="?tab=<?= $k ?>" class="<?= $tab === $k ? 'on' : '' ?>"><?= $label ?></a>
<?php endforeach; ?>
</nav>
<?php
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
        } else {
            $start = (clone $anchor)->modify('first day of this month');
            $end = (clone $anchor)->modify('last day of this month');
            $step = '1 month';
        }

        $nav = fn(DateTime $d) => '?tab=schedule&view=' . $view . '&date=' . $d->format('Y-m-d');

        echo '<form class="row" method="get"><input type="hidden" name="tab" value="schedule">' . select('View', 'view', ['week' => 'Weekly', 'month' => 'Monthly'], $view, '') . field('Date', 'date', 'date', '', $anchor->format('Y-m-d')) . '<button class="btn">Show</button>'
            . '<a class="btn" href="' . e($nav((clone $start)->modify("-$step"))) . '">← Previous</a><a class="btn" href="' . e($nav((clone $start)->modify("+$step"))) . '">Next →</a></form>';

        if ($ME['manager']) {
            $dayChecks = '<fieldset class="wide"><legend>Weekdays included</legend><div class="checks">';
            foreach ($DAYS as $n => $d) $dayChecks .= '<label class="check"><input type="checkbox" name="days[]" value="' . $n . '" checked>' . $d . '</label>';
            $dayChecks .= '</div></fieldset>';

            panel('+ Assign shifts or rest days', form('assign', select('Employee', 'employee', staff_options($team, true)) . select('Shift', 'shift', $TYPES)
                . field('From', 'from', 'date', 'required', date('Y-m-d')) . field('To (optional)', 'to', 'date', '') . field('Start time (optional)', 'start', 'time', '') . field('End time (optional)', 'end', 'time', '')
                . field('Note', 'note', 'text', 'maxlength="150"') . $dayChecks
                . '<div class="wide checks"><label class="check"><input type="checkbox" name="replace" value="1">Replace existing shifts</label><label class="check"><input type="checkbox" name="override" value="1">Schedule even if marked unavailable</label></div>', 'Save schedule'));
        }

        $shifts = all("SELECT s.*, e.full_name, e.branch FROM ft_shifts s JOIN ft_people e ON e.id = s.employee_id WHERE s.employee_id IN ($in) AND s.shift_date BETWEEN ? AND ? ORDER BY s.shift_date, s.start_time, e.full_name", [$start->format('Y-m-d'), $end->format('Y-m-d')]);
        $count = array_fill_keys(array_keys($TYPES), 0);
        $byDate = [];
        foreach ($shifts as $s) { $count[$s['shift_type']]++; $byDate[$s['shift_date']][] = $s; }

        $icons = [
            'morning' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M2 12h2M20 12h2M5 5l1.5 1.5M17.5 17.5 19 19M19 5l-1.5 1.5M6.5 17.5 5 19"/>',
            'afternoon' => '<path d="M17 18H7a4 4 0 1 1 .8-7.9A5 5 0 0 1 17.5 11a3.5 3.5 0 0 1-.5 7z"/>',
            'evening' => '<path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/>',
            'rest' => '<path d="M17 8h1a4 4 0 0 1 0 8h-1M3 8h14v6a5 5 0 0 1-5 5H8a5 5 0 0 1-5-5zM7 2v3M11 2v3"/>',
        ];
        echo '<div class="st-stats">';
        foreach ($TYPES as $k => $label)
            echo '<div><p><b>' . $count[$k] . '</b><span>' . e($label) . '</span></p><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $icons[$k] . '</svg></div>';
        echo '</div>';

        echo '<h3>' . e($start->format('M j') . ' – ' . $end->format('M j, Y')) . '</h3><div class="sh-days">';
        $tone = ['morning' => 'warn', 'afternoon' => 'info', 'evening' => 'good', 'rest' => ''];

        for ($d = clone $start; $d <= $end; $d->modify('+1 day')) {
            $key = $d->format('Y-m-d');
            $list = $byDate[$key] ?? [];

            echo '<section class="st-group sh-day' . ($key === date('Y-m-d') ? ' today' : '') . '">'
                . '<div class="sh-date"><b>' . $d->format('j') . '</b><span>' . $d->format('l') . '<br>' . $d->format('F') . '</span>' . $chip((string)count($list)) . '</div>';

            if (!$list) echo '<div class="sh-off">No shifts yet</div>';

            foreach ($list as $s) {
                $time = $s['start_time'] ? date('g:i A', strtotime($s['start_time'])) . ' – ' . date('g:i A', strtotime($s['end_time'])) : 'Day off';

                echo '<div class="sh-shift ' . e($s['shift_type']) . '">'
                    . '<div class="st-row">' . $initial($s['full_name']) . '<b>' . e($s['full_name']) . '</b>' . (is_me($s['employee_id']) ? $chip('You', 'good') : '') . '</div>'
                    . '<div class="st-row">' . $chip($TYPES[$s['shift_type']], $tone[$s['shift_type']]) . '<small>' . e($time . ' · ' . ucfirst($s['branch'])) . '</small></div>'
                    . ($s['note'] ? '<small>' . e($s['note']) . '</small>' : '')
                    . ($handles($s['employee_id']) ? '<div class="st-row">' . btn('remove', ['id' => $s['id']], 'Remove', 'danger', 'Remove this shift?') . '</div>' : '')
                    . '</div>';
            }

            echo '</section>';
        }

        echo '</div>';

        // Babala kung may araw na walang naka-duty sa branch
        $gaps = [];

        foreach (BRANCHES as $bk => $bn) {
            for ($d = max(clone $start, new DateTime('today')); $d <= $end; $d->modify('+1 day')) {
                $have = [];
                foreach ($byDate[$d->format('Y-m-d')] ?? [] as $s)
                    if (strtolower($s['branch']) === $bk) $have[$s['shift_type']] = true;

                $miss = array_filter(['morning', 'afternoon', 'evening'], fn($t) => !isset($have[$t]));
                if ($miss) $gaps[] = [$d->format('D, M j'), $bn, implode(', ', array_map(fn($t) => $TYPES[$t], $miss))];
            }
        }

        if ($gaps) {
            echo '<details><summary>Coverage gaps (' . count($gaps) . ')</summary><div>';
            foreach ($gaps as [$date, $branch, $missing])
                echo '<div class="st-item"><div>' . e($date) . '<small>' . e($branch) . '</small></div>' . $chip('No ' . $missing, 'bad') . '</div>';
            echo '</div></details>';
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

        echo '<h3>Team availability</h3>';
        $map = [];
        foreach (all("SELECT * FROM ft_availability WHERE employee_id IN ($in)") as $r) $map[$r['employee_id']][] = $r;

        if (!$staff) echo '<div class="empty">No employees found.</div>';
        echo '<div class="st-grid">';

        foreach ($staff as $s) {
            $list = $map[$s['id']] ?? [];
            $ok = array_column(array_filter($list, fn($r) => $r['available']), 'weekday');
            $ok = array_map('intval', $ok);

            echo '<section class="st-group"><div class="st-row">' . $initial($s['full_name']) . '<b>' . e($s['full_name']) . '</b>' . $chip(ucfirst($s['branch'])) . '</div>';

            if (!$list) echo '<div class="sh-off">Not submitted</div>';
            else {
                echo '<div class="sh-week" style="margin-top:14px">';
                foreach ($DAYS as $n => $d) echo '<span class="' . (in_array($n, $ok, true) ? 'on' : '') . '" title="' . $d . (in_array($n, $ok, true) ? ': available' : ': not available') . '">' . substr($d, 0, 3) . '</span>';
                echo '</div>';
                if (!empty($list[0]['note'])) echo '<div class="st-item" style="margin-top:12px">' . e($list[0]['note']) . '</div>';
            }

            echo '</section>';
        }

        echo '</div>';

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

        $swaps = all("SELECT w.*, a.full_name AS from_name, b.full_name AS to_name FROM ft_swaps w LEFT JOIN ft_people a ON a.id = w.from_employee_id LEFT JOIN ft_people b ON b.id = w.to_employee_id ORDER BY w.id DESC LIMIT 100");
        $tone = ['pending' => 'warn', 'approved' => 'good', 'rejected' => 'bad', 'cancelled' => ''];

        if (!$swaps) echo '<div class="empty">No swap requests.</div>';
        echo '<div class="st-grid">';

        foreach ($swaps as $w) {
            $act = ($handles($w['from_employee_id']) && $w['status'] === 'pending')
                ? btn('decide', ['id' => $w['id'], 'decision' => 'approved'], 'Approve', 'primary') . btn('decide', ['id' => $w['id'], 'decision' => 'rejected'], 'Reject', 'danger')
                : ($w['decided_by'] ? '<small>By ' . e($w['decided_by']) . '</small>' : '');

            echo '<article class="st-card"><h3>' . e(dt($w['shift_date'], 'D, M j')) . $chip(ucfirst($w['status']), $tone[$w['status']]) . '</h3>'
                . '<div class="st-row">' . $initial($w['from_name']) . '<span>' . e($w['from_name']) . '</span><span>→</span>' . $initial($w['to_name']) . '<span>' . e($w['to_name']) . '</span></div>'
                . '<p>' . e($w['reason']) . '</p>'
                . ($act ? '<div class="st-row">' . $act . '</div>' : '')
                . '</article>';
        }

        echo '</div>';
    }

    echo '</div>';
?>
<script>
document.querySelectorAll('.st details').forEach(box => {
    if (box.closest('.st-card')) return;
    box.classList.add('st-panel');
    const head = box.querySelector(':scope > summary');
    let anim = null, opening = box.open;

    head.addEventListener('click', event => {
        if (matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        event.preventDefault();
        const from = box.offsetHeight;
        if (anim) anim.cancel();
        opening = anim ? !opening : !box.open;
        box.open = true;
        box.classList.toggle('closing', !opening);
        const to = opening ? box.offsetHeight : head.offsetHeight + 2;
        anim = box.animate({ height: [from + 'px', to + 'px'] }, { duration: 420, easing: 'cubic-bezier(.22,1,.36,1)' });
        if (opening) {
            [...box.children].slice(1).forEach(el => el.animate(
                { opacity: [0, 1], transform: ['translateY(-10px)', 'none'] }, { duration: 420, easing: 'ease-out' }));
        }
        anim.onfinish = () => {
            box.open = opening;
            box.classList.remove('closing');
            anim = null;
        };
    });
});
</script>
<?php
    layout_end();