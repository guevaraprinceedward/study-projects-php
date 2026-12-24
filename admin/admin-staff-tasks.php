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

    /** Ginagawang MySQL format ang galing sa datetime-local input */
    function parse_due(string $due): string {
        
        if ($due === '') 
            
            return '';
        
        $d = DateTime::createFromFormat('Y-m-d\TH:i', $due);

        if (!$d) 
            
            throw new UserError('Invalid deadline.');
        
        return $d->format('Y-m-d H:i:00');
    
    }

    handle ( [

        'create' => function () use ($PRIORITY, $ME) {

            require_manager();
            
            $ids = array_map('intval', (array)($_POST['employees'] ?? []));
            
            if (!$ids) 
                
                throw new UserError('Select at least one employee.');

            $title = in_str('title');
            $details = in_str('details', 2000, false);
            $priority = in_choice('priority', $PRIORITY);
            $due = in_str('deadline', 16, false);

            $due = parse_due($due);

            tx(function () use ($ids, $title, $details, $priority, $due, $ME) {

                foreach (array_unique($ids) as $id) {
                    
                    $s = staff_or_fail($id);
                    
                    insert('ft_tasks', [
                        
                        'branch' => $s['branch'], 
                        'employee_id' => $id, 
                        'title' => $title, 
                        'details' => $details,
                        'priority' => $priority, 
                        'due_at' => $due ?: null, 
                        'created_by' => $ME['name']
                        
                    ]
                    
                    );

                    notify([$id], "New task: $title", 'admin-staff-tasks.php');
                
                }
            
            }
            
            );

            return 'Task assigned.';
        
        },

        'edit' => function () {

            require_manager();
            
            $t = task_or_fail(in_int('id'));
            
            if ($t['status'] === 'completed') 
                
                throw new UserError('Reopen the task before editing it.');

            $title = in_str('title');
            $details = in_str('details', 2000, false);
            $priority = in_choice('priority', ['urgent' => 1, 'high' => 1, 'normal' => 1, 'low' => 1]);
            $due = parse_due(in_str('deadline', 16, false));
            $newId = (int)($_POST['employee_id'] ?? 0); // 0 = huwag palitan

            tx(function () use ($t, $title, $details, $priority, $due, $newId) {

                run('UPDATE ft_tasks SET title = ?, details = ?, priority = ?, due_at = ? WHERE id = ?',
                    [$title, $details, $priority, $due ?: null, (int)$t['id']]);

                if ($newId && $newId !== (int)$t['employee_id']) {
                    
                    $s = staff_or_fail($newId);
                    
                    run("UPDATE ft_tasks SET employee_id = ?, branch = ?, status = 'pending' WHERE id = ?", [$newId, $s['branch'], (int)$t['id']]);
                    
                    notify([$newId], "New task: $title", 'admin-staff-tasks.php');
                
                }
            
            }
            
            );

            return 'Task updated.';
        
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
            
            insert('ft_checklist_items', [
                
                'branch' => check_branch(in_str('branch', 20)), 
                'kind' => in_choice('kind', $KIND), 
                'label' => in_str('label')
                
            ]
            
            );
            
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

    $tab = get_choice('tab', [
        
        'tasks' => 1, 
        'checklists' => 1, 
        'reports' => 1
        
    ], 'tasks');

    /* ── Display helpers ── */
    $chip = fn(string $text, string $tone = '') => '<span class="st-chip ' . $tone . '">' . e($text) . '</span>';

    $numbers = function (array $items) {

        $icons = [

            'Pending'   => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
            'Ongoing'   => '<path d="M21 12a9 9 0 1 1-6.2-8.56"/>',
            'Overdue'   => '<path d="M12 3 2 20h20zM12 10v4M12 17h.01"/>',
            'Completed' => '<circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/>',
            'On time'   => '<path d="m5 12 5 5 9-10"/>',
            'Late'      => '<circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16h.01"/>',

        ];

        echo '<div class="st-stats">';

        foreach ($items as $label => $n)
            
            echo '<div><p><b>' . (int)$n . '</b><span>' . e($label) . '</span></p><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($icons[$label] ?? '') . '</svg></div>';
        
        echo '</div>';

    };

    layout_start('Staff Tasks');

?>
<style>

    /* =========================================================
    Staff Tasks: solid glass theme (walang gradient)
    ========================================================= */

    /* ---- 1. Tokens at page background ---- */
    .st {

        --gold:#d4b46a; 
        --gold-soft:rgba(212,180,106,.13); 
        --gold-line:rgba(212,180,106,.45);
        --text:#f4f0e3; 
        --body:#cbc8b8; 
        --dim:#9b998a;
        --line:rgba(255,255,255,.09); 
        --line-2:rgba(255,255,255,.15);
        --glass:rgba(255,255,255,.048); 
        --glass-2:rgba(255,255,255,.08); 
        --well:rgba(0,0,0,.24);
        --red:#f29393; 
        --amber:#eeb566; 
        --blue:#93c2f8; 
        --green:#93cc7a;
        --r-lg:22px; 
        --r:14px;
        --serif:'Cormorant Garamond',serif;

    }

    body,#mainContent {
        
        background-color:#0e0f0c;
        background-image:none
    
    }

    #sidebar {
        
        background:rgba(18,19,16,.72);
        background-image:none;
        -webkit-backdrop-filter:blur(24px);
        backdrop-filter:blur(24px)
    
    }

    #mainContent .topbar {
        
        background:rgba(14,15,12,.66);
        background-image:none;
        border-bottom:1px solid rgba(255,255,255,.07);
        -webkit-backdrop-filter:blur(24px);
        backdrop-filter:blur(24px)
    
    }

    /* Manipis na guhit sa likod para may masalamin ang glass */
    .st-deco {
        
        position:fixed;
        inset:0;
        z-index:0;
        pointer-events:none;
        overflow:hidden
    
    }

    .st-deco i {
        
        position:absolute;
        border-radius:50%;
        border:1px solid rgba(212,180,106,.14)
    
    }

    .st-deco i:nth-child(1) {
        
        width:620px;
        height:620px;
        top:-260px;
        right:-140px
    
    }

    .st-deco i:nth-child(2) {
        
        width:300px;
        height:300px;
        top:120px;
        right:12%;
        border:0;
        background:rgba(212,180,106,.10)

    }
    .st-deco i:nth-child(3) {
        
        width:340px;
        height:340px;
        top:46%;
        left:18%;
        border:0;
        background:rgba(147,204,122,.065)

    }

    .st-deco i:nth-child(4) {
        
        width:520px;
        height:520px;
        bottom:-300px;
        right:18%;
        border-color:rgba(147,204,122,.13)

    }

    /* ---- 2. Base ---- */
    .st{position:relative;z-index:1;container-type:inline-size;display:flex;flex-direction:column;gap:20px;width:100%;max-width:1400px;color:var(--text)}
    .st *{box-sizing:border-box;min-width:0}
    .st [hidden]{display:none!important}
    .st h2,.st h3{margin:0;font-family:var(--serif);color:var(--text);font-variant-numeric:lining-nums}
    .st h3{display:flex;justify-content:space-between;align-items:center;gap:10px;font-size:20px;font-weight:700}
    .st-label{font-size:10.5px;font-weight:600;letter-spacing:.16em;text-transform:uppercase;color:var(--dim)}

    /* ---- 3. Glass surface (iisang itsura sa lahat) ---- */
    .st :is(.st-glass,.st-group,.st-card,.st-stats>div,details){
        background:var(--glass);border:1px solid var(--line);border-top-color:var(--line-2);border-radius:var(--r-lg);
        box-shadow:inset 0 1px 0 rgba(255,255,255,.09),0 24px 50px -32px #000;
        -webkit-backdrop-filter:blur(22px) saturate(150%);backdrop-filter:blur(22px) saturate(150%);
    }

/* ---- 4. Header at tabs ---- */
.st-head{display:flex;flex-wrap:wrap;align-items:flex-end;justify-content:space-between;gap:16px}
.st-head .st-label{color:var(--gold)}
.st-head h2{margin-top:4px;font-size:38px;font-weight:700;line-height:1.05}
.st-head p{margin:6px 0 0;font-size:13px;color:var(--dim)}
.st-tabs{display:flex;gap:4px;width:fit-content;max-width:100%;overflow-x:auto;padding:5px;border:1px solid var(--line);border-radius:99px;background:var(--glass);-webkit-backdrop-filter:blur(22px);backdrop-filter:blur(22px)}
.st-tabs a{flex:none;padding:10px 20px;border:1px solid transparent;border-radius:99px;color:var(--dim);font-size:13px;font-weight:500;text-decoration:none;white-space:nowrap;transition:color .2s,background .2s}
.st-tabs a:hover{color:var(--text)}
.st-tabs a.on{color:var(--gold);background:var(--gold-soft);border-color:var(--gold-line)}

/* ---- 5. Buttons, inputs, chips ---- */
.st :is(button,.btn){background-image:none;border-radius:12px;cursor:pointer;transition:filter .2s,transform .15s,border-color .2s,background-color .2s}
.st :is(button,.btn):hover{filter:brightness(1.15)}
.st :is(button,.btn):active{transform:scale(.97)}
.st :is(button,a,summary,input,select,textarea):focus-visible{outline:2px solid var(--gold);outline-offset:2px}
.st input:not([type=checkbox]),.st select,.st textarea{min-height:44px;max-width:100%;padding:10px 14px;border:1px solid var(--line);border-radius:12px;background:var(--well);color:var(--text);font:inherit;color-scheme:dark;transition:border-color .2s,box-shadow .2s}
.st :is(input,select,textarea):focus{border-color:var(--gold);box-shadow:0 0 0 3px rgba(212,180,106,.18)}
.st option{background:#1a1b17}
.st .st-gold{min-height:44px;padding:0 22px;border:1px solid var(--gold);background:var(--gold);color:#19150a;font:600 13px 'Jost',sans-serif}
.st-row{display:flex;flex-wrap:wrap;align-items:center;gap:8px}
.st-chip{display:inline-flex;align-items:center;gap:6px;padding:4px 11px;border:1px solid var(--line);border-radius:99px;font:500 11.5px/1.5 'Jost',sans-serif;white-space:nowrap}
.st-chip.bad{color:var(--red);background:rgba(242,147,147,.12);border-color:rgba(242,147,147,.28)}
.st-chip.warn{color:var(--amber);background:rgba(238,181,102,.12);border-color:rgba(238,181,102,.28)}
.st-chip.info{color:var(--blue);background:rgba(147,194,248,.12);border-color:rgba(147,194,248,.28)}
.st-chip.good{color:var(--green);background:rgba(147,204,122,.12);border-color:rgba(147,204,122,.28)}
.st-chip.gold{color:var(--gold);background:var(--gold-soft);border-color:rgba(212,180,106,.28)}
.st-chip.rider{color:#74dfcf;background:rgba(45,190,170,.13);border-color:rgba(45,190,170,.34)}
.st-empty{padding:36px 24px;text-align:center;color:var(--dim);font-size:13.5px;border:1px dashed var(--line-2);border-radius:var(--r)}

/* ---- 6. Avatar ---- */
.st-face{position:relative;overflow:hidden;flex:none;display:grid;place-items:center;width:46px;height:46px;border-radius:50%;color:var(--gold);background:var(--gold-soft);border:1px solid var(--gold-line);font:700 19px var(--serif)}
.st-face img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}
.st-face.lg{width:64px;height:64px;font-size:26px}
.st-face.sm{width:34px;height:34px;font-size:15px}

/* ---- 7. KPI cards ---- */
.tk-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px}
.st .tk-kpi{display:flex;flex-direction:column;align-items:flex-start;gap:10px;padding:20px 22px;text-align:left;text-decoration:none;color:inherit;font:inherit;border-radius:var(--r-lg)}
.st .tk-kpi:hover{filter:none;transform:translateY(-3px);border-color:var(--c)}
.st .tk-kpi.on{border-color:var(--c);background:var(--glass-2)}
.tk-kpi .st-label{display:flex;align-items:center;gap:8px}
.tk-kpi .st-label::before{content:'';width:7px;height:7px;border-radius:50%;background:var(--c)}
.tk-kpi b{font:700 46px/1 var(--serif);color:var(--c);font-variant-numeric:lining-nums}
.tk-kpi small{font-size:12px;color:var(--dim)}
.tk-meter{width:100%;height:3px;border-radius:9px;background:rgba(255,255,255,.08);overflow:hidden}
.tk-meter i{display:block;height:100%;background:var(--c)}

/* ---- 8. Task board: listahan (kaliwa) + detalye (kanan) ---- */
.tk{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.15fr);gap:18px;align-items:start}
.tk-board{display:flex;flex-direction:column;gap:14px;padding:22px}
.tk-search{width:100%}
.tk-filters{display:flex;flex-wrap:wrap;gap:6px}
.st .tk-filter{min-height:34px;padding:0 14px;border:1px solid var(--line);border-radius:99px;background:transparent;color:var(--dim);font:500 12px 'Jost',sans-serif}
.st .tk-filter.on{color:var(--gold);background:var(--gold-soft);border-color:var(--gold-line)}
.tk-list{display:flex;flex-direction:column;gap:8px;max-height:620px;overflow-y:auto;padding:2px}
.st .tk-row{display:grid;grid-template-columns:3px minmax(0,1fr) auto;align-items:center;gap:14px;flex:none;width:100%;padding:14px 16px 14px 14px;text-align:left;color:inherit;font:inherit;border:1px solid var(--line);border-radius:var(--r);background:var(--glass)}
.st .tk-row:hover{filter:none;border-color:var(--gold-line);background:var(--glass-2)}
.st .tk-row.on{border-color:var(--gold);background:var(--gold-soft)}
.tk-row .pr{align-self:stretch;border-radius:4px;background:var(--blue)}
.tk-row .pr.urgent{background:var(--red)}
.tk-row .pr.high{background:var(--amber)}
.tk-row .pr.low{background:#7c7c68}
.tk-row b{display:block;font-size:14px;font-weight:500;overflow-wrap:anywhere}
.tk-row small{display:block;margin-top:3px;font-size:12px;color:var(--dim)}

.tk-side{position:sticky;top:90px}
.tk-sp{display:flex;flex-direction:column;gap:20px;padding:28px}
.tk-sp:not([hidden]){animation:tkIn .45s cubic-bezier(.22,1,.36,1)}
@keyframes tkIn{from{opacity:0;transform:translateY(10px)}}
.tk-title h2{margin:12px 0 0;font-size:31px;font-weight:700;line-height:1.15;overflow-wrap:anywhere}
.tk-steps{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin:0;padding:0;list-style:none}
.tk-steps li{padding-top:10px;border-top:3px solid rgba(255,255,255,.09);font-size:11.5px;color:var(--dim)}
.tk-steps li.done{border-color:var(--gold);color:var(--gold)}
.tk-people{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
.tk-person{display:flex;align-items:center;gap:13px;padding:14px;border:1px solid var(--line);border-radius:var(--r);background:var(--well)}
.tk-person b{display:block;margin:3px 0 5px;font:700 18px/1.2 var(--serif);overflow-wrap:anywhere}
.tk-meta{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));margin:0;border:1px solid var(--line);border-radius:var(--r)}
.tk-meta div{padding:13px 16px;border-left:1px solid var(--line)}
.tk-meta div:first-child{border:0}
.tk-meta dd{margin:5px 0 0;font-size:13px;overflow-wrap:anywhere}
.tk-meta dd.bad{color:var(--red)}
.tk-desc p{margin:8px 0 0;font-size:14px;line-height:1.75;color:var(--body);overflow-wrap:anywhere}
.tk-act{padding-top:18px;border-top:1px solid var(--line)}
.st .tk-act>details{flex:1 1 100%;order:3;border-radius:12px;border-color:var(--gold-line);box-shadow:none}
.st .tk-act>details>summary{min-height:44px;padding:0 16px;font-size:13px}
.st .tk-act>details[open]>summary{margin-bottom:14px}
.st .tk-act>details>:not(summary){padding:0 16px 16px}
.st .tk-act textarea{width:100%}

/* ---- 9. Checklists at reports ---- */
.st-bar{height:5px;margin:14px 0 6px;border-radius:99px;background:rgba(255,255,255,.08);overflow:hidden}
.st-bar i{display:block;height:100%;background:var(--gold)}
.st-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(340px,100%),1fr));gap:16px;align-items:start}
.st-group,.st-card{padding:22px}
.st-item{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px;padding:13px 0;border-top:1px solid var(--line);font-size:13.5px}
.st-item:last-child{padding-bottom:0}
.st-item small{display:block;margin-top:2px;color:var(--dim)}
.st-item.done .st-name{color:var(--dim);text-decoration:line-through}
.st-tick{display:flex;align-items:center;gap:12px}
.st-tick::before{content:'';flex:none;width:20px;height:20px;border-radius:7px;border:1px solid var(--line-2)}
.st-item.done .st-tick::before{content:'\2713';display:grid;place-items:center;border-color:var(--gold);background:var(--gold);color:#19150a;font-size:12px;font-weight:700}
.st-card{display:flex;flex-direction:column;gap:12px;transition:border-color .2s,transform .2s}
.st-card:hover{transform:translateY(-2px);border-color:var(--gold-line)}
.st-card h3{align-items:flex-start}
.st-card p{margin:0;font-size:13.5px;line-height:1.7;color:var(--body);overflow-wrap:anywhere}

.st-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:14px}
.st-stats>div{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:20px 22px}
.st-stats p{display:flex;flex-direction:column-reverse;gap:8px;margin:0}
.st-stats span{font-size:10.5px;font-weight:600;letter-spacing:.16em;text-transform:uppercase;color:var(--dim)}
.st-stats b{font:700 42px/1 var(--serif);color:var(--gold);font-variant-numeric:lining-nums}
.st-stats svg{flex:none;width:46px;height:46px;padding:11px;border-radius:14px;color:var(--gold);background:var(--gold-soft);border:1px solid rgba(212,180,106,.25)}

.st .row{display:flex;flex-wrap:wrap;align-items:flex-end;gap:10px;padding:0}
.st .row>:is(.btn,a){display:inline-flex;align-items:center;justify-content:center;min-height:44px;padding:0 20px}
.st .row label{display:flex;flex-direction:column;gap:6px;margin:0;font-size:12px;color:var(--dim)}
.st-tools{display:flex;flex-wrap:wrap;align-items:flex-end;justify-content:space-between;gap:12px}

/* ---- 10. Dropdown panels at forms ---- */
.st details{padding:0;overflow:hidden}
.st summary{display:flex;align-items:center;min-height:54px;padding:0 22px;list-style:none;cursor:pointer;color:var(--gold);font-weight:600}
.st summary::-webkit-details-marker{display:none}
.st summary::after{content:'\203A';margin-left:auto;font-size:24px;transition:transform .35s cubic-bezier(.22,1,.36,1)}
.st details[open]>summary::after{transform:rotate(90deg)}
.st details.closing>summary::after{transform:none}
.st details>:not(summary){padding:0 22px 22px}
.st details[open]>summary{margin-bottom:18px;border-bottom:1px solid var(--line)}
.st-panel form{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:18px;align-items:start}
.st-panel form label:not(.check){display:flex;flex-direction:column;gap:7px;margin:0;font-size:12.5px;color:var(--dim)}
.st-panel form label:not(.check) :is(input,select,textarea){width:100%}
.st-panel form :is(fieldset,.wide,:has(>textarea),button:not([type=button])){grid-column:1/-1}
.st-panel fieldset{margin:0;padding:0;border:0}
.st-panel legend{margin-bottom:10px;font-size:12.5px;color:var(--dim)}
.st-panel .checks{display:flex;flex-wrap:wrap;gap:8px}
.st-panel .check{display:inline-flex;align-items:center;gap:8px;margin:0;padding:9px 14px;border:1px solid var(--line);border-radius:99px;font-size:13px;cursor:pointer;transition:background-color .2s,border-color .2s}
.st-panel .check:hover{border-color:var(--gold-line)}
.st-panel .check:has(:checked){background:var(--gold-soft);border-color:var(--gold)}
.st-panel .check:has(:disabled){opacity:.45;cursor:not-allowed}
.st-panel .check input{accent-color:var(--gold)}
.st-panel textarea{min-height:100px;resize:vertical}
.st-panel form button:not([type=button]){justify-self:end;min-height:46px;padding:0 28px;border:0;background:var(--gold);color:#19150a;font-weight:600}

/* ---- 11. Assign modal ---- */
.st.tk-modal{position:fixed;inset:0;z-index:500;display:grid;place-items:center;max-width:none;width:auto;padding:20px;container-type:normal;background:rgba(5,6,4,.62);-webkit-backdrop-filter:blur(12px);backdrop-filter:blur(12px);opacity:0;visibility:hidden;transition:opacity .3s,visibility 0s linear .3s}
.st.tk-modal.show{opacity:1;visibility:visible;transition:opacity .3s}
.tk-sheet{width:min(860px,100%);max-height:calc(100vh - 40px);max-height:calc(100dvh - 40px);overflow-y:auto;padding:30px;border:1px solid var(--line-2);border-radius:26px;background:rgba(26,27,22,.9);box-shadow:inset 0 1px 0 rgba(255,255,255,.1),0 40px 90px rgba(0,0,0,.6);transform:translateY(24px) scale(.97);transition:transform .45s cubic-bezier(.22,1,.36,1)}
.tk-modal.show .tk-sheet{transform:none}
.tk-sheet header{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;margin-bottom:24px;padding-bottom:20px;border-bottom:1px solid var(--line)}
.tk-sheet header .st-label{color:var(--gold)}
.tk-sheet header h2{margin:6px 0 4px;font-size:30px}
.tk-sheet header p{margin:0;font-size:13px;color:var(--dim)}
.st .tk-x{flex:none;display:grid;place-items:center;width:40px;height:40px;border:1px solid var(--line-2);border-radius:50%;background:transparent;color:var(--dim)}
.tk-pickbar{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-top:12px;font-size:12px;color:var(--dim)}
.st .tk-all{min-height:32px;padding:0 14px;border:1px solid var(--gold-line);border-radius:99px;background:transparent;color:var(--gold);font:600 12px 'Jost',sans-serif}
body.tk-lock{overflow:hidden}

/* ---- 12. Nakagitna at fixed ang sukat ---- */
.st:not(.tk-modal){max-width:1180px;margin:0 auto}
.st-head{flex-direction:column;align-items:center;text-align:center}
.st-tabs,.st .row{margin:0 auto;justify-content:center}
.st-tools{justify-content:center;align-items:center}
.st .st-tools .row{margin:0}
.st .tk-kpi{height:152px}
.st .tk{grid-template-columns:repeat(2,minmax(0,1fr));align-items:stretch}
.tk-board,.tk-side{height:680px}
.tk-side{position:static}
.tk-list{flex:1;min-height:0;max-height:none}
.tk-sp{height:100%;overflow-y:auto}
.tk-sp>*{flex:none}
.tk-row{height:66px}
.tk-row b,.tk-row small{overflow:hidden;white-space:nowrap;text-overflow:ellipsis}
.tk-person{height:110px;overflow:hidden}
.tk-person>div{flex:1}
.tk-person b{overflow:hidden;white-space:nowrap;text-overflow:ellipsis}
.tk-tools{display:grid;grid-template-columns:minmax(0,1fr) 150px;gap:8px}
.st-grid{grid-template-columns:repeat(auto-fit,minmax(0,380px));justify-content:center}
.st-group.fixed{display:flex;flex-direction:column;height:380px}
.st-group.fixed .st-bar{flex:none}
.st-scroll{flex:1;min-height:0;overflow-y:auto;padding-right:4px}
.st-card{height:250px}
.st-card h3>span:first-child{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;overflow-wrap:anywhere}
.st-card p{flex:1;min-height:0;overflow-y:auto}

/* Team workload */
.tk-team{padding:22px}
.tk-people-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(0,210px));justify-content:center;gap:10px;max-height:246px;overflow-y:auto;margin-top:16px}
.st .tk-mate{display:flex;align-items:center;gap:12px;height:76px;padding:0 14px;text-align:left;color:inherit;font:inherit;border:1px solid var(--line);border-radius:var(--r);background:var(--glass)}
.st .tk-mate:hover{filter:none;border-color:var(--gold-line);background:var(--glass-2)}
.tk-mate b{display:block;font-size:13.5px;font-weight:500;overflow:hidden;white-space:nowrap;text-overflow:ellipsis}
.tk-mate small{display:block;margin-top:3px;font-size:12px;color:var(--dim)}
.tk-mate small.bad{color:var(--red)}
.tk-mate>span:last-child{flex:1}

/* Edit form at templates */
.st .tk-sp .tk-act form{display:flex;flex-direction:column;gap:12px}
.tk-sp .tk-act form label{display:flex;flex-direction:column;gap:6px;margin:0;font-size:12px;color:var(--dim)}
.tk-sp .tk-act form :is(input:not([type=hidden]),select,textarea){width:100%}
.tk-templates{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin-bottom:20px}
.st .tk-template{min-height:34px;padding:0 14px;border:1px solid var(--line-2);border-radius:99px;background:var(--glass);color:var(--text);font:500 12px 'Jost',sans-serif}

/* Performance table */
.st-table{width:100%;border-collapse:collapse;font-size:13.5px}
.st-table th{position:sticky;top:0;background:#191a16;text-align:left;font-size:10.5px;letter-spacing:.14em;text-transform:uppercase;color:var(--dim)}
.st-table th,.st-table td{padding:11px 10px;border-bottom:1px solid var(--line)}
.st-table :is(th,td):not(:first-child){width:90px;text-align:right}
.st-perf{max-height:300px;overflow:auto;margin-top:14px}

@media print{
    #sidebar,#mainContent .topbar,.st-deco,.st-tabs,.st form,.st button,.st-head p,input[type=search]{display:none!important}
    body,#mainContent{background:#fff!important;margin:0!important;padding:0!important}
    .st,.st *{color:#000!important;background:none!important;box-shadow:none!important;-webkit-backdrop-filter:none!important;backdrop-filter:none!important}
    .st-card,.st-perf{height:auto!important;max-height:none!important;break-inside:avoid}
}

/* ---- 13. Gitna talaga, kahit may sariling wrapper ang layout ---- */
#mainContent :has(.st:not(.tk-modal)){display:block!important;width:auto!important;max-width:none!important;margin-left:0!important;margin-right:0!important}
.st:not(.tk-modal){width:100%;max-width:1120px;margin-left:auto!important;margin-right:auto!important;gap:16px}
.st-head{gap:12px}
.st-head h2{font-size:32px}
.st .tk-kpi{height:136px;gap:7px;padding:16px 20px}
.tk-kpi b{font-size:40px}

/* Dalawang compact na card sa main page */
.tk-overview{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.tk-overview>:only-child{grid-column:1/-1}
.tk-box{display:flex;flex-direction:column;gap:12px;height:300px;padding:20px}
.tk-prio{flex:1;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
.tk-prio div{display:flex;align-items:center;justify-content:space-between;padding:0 16px;border:1px solid var(--line);border-radius:var(--r);background:var(--well)}
.tk-prio b{font:700 28px var(--serif);color:var(--c);font-variant-numeric:lining-nums}
.tk-prio span{font-size:12.5px;color:var(--dim)}
.st .tk-view-btn{width:100%}
.tk-box .tk-people-grid{flex:1;min-height:0;max-height:none;margin:0;grid-template-columns:minmax(0,1fr);align-content:start;gap:8px}
.st .tk-box .tk-mate{height:62px}

/* View modal (glass) */
.st.tk-modal.tk-viewer{background:rgba(5,6,4,.45);-webkit-backdrop-filter:none;backdrop-filter:none}
.tk-view{container-type:inline-size;display:flex;flex-direction:column;width:min(1040px,100%);height:min(680px,calc(100vh - 40px));height:min(680px,calc(100dvh - 40px));overflow:hidden;border:1px solid var(--line-2);border-radius:26px;background:rgba(32,34,28,.66);box-shadow:inset 0 1px 0 rgba(255,255,255,.14),0 40px 90px rgba(0,0,0,.6);-webkit-backdrop-filter:blur(34px) saturate(160%);backdrop-filter:blur(34px) saturate(160%);transform:translateY(24px) scale(.97);transition:transform .45s cubic-bezier(.22,1,.36,1)}
.tk-modal.show .tk-view{transform:none}
.tk-view>header{flex:none;display:flex;align-items:center;justify-content:space-between;gap:16px;padding:16px 20px;border-bottom:1px solid var(--line)}
.tk-view>header h2{font-size:26px}
.tk-view>header .st-label{color:var(--gold)}
.st .tk-view .tk{flex:1;min-height:0;display:grid;grid-template-columns:minmax(0,5fr) minmax(0,7fr);grid-template-rows:minmax(0,1fr);gap:14px;padding:14px}
.tk-view .tk-board,.tk-view .tk-side{height:100%;min-height:0}
.tk-view .tk-board{gap:10px;padding:16px}
.st .tk-view :is(.tk-board,.tk-sp){box-shadow:inset 0 1px 0 rgba(255,255,255,.08);-webkit-backdrop-filter:none;backdrop-filter:none}
.tk-view .tk-sp{gap:14px;padding:20px}
.tk-view .tk-title h2{margin-top:8px;font-size:25px}
.tk-view .tk-person{height:84px;padding:10px 12px;gap:10px}
.tk-view .st-face.lg{width:46px;height:46px;font-size:19px}
.tk-view .tk-person b{margin:1px 0 3px;font-size:16px}
.tk-view .tk-meta div{padding:10px 12px}
.tk-view .tk-row{height:60px;padding-top:9px;padding-bottom:9px}
.tk-view .tk-filter{min-height:30px;padding:0 11px}

/* ---- 14. Responsive ---- */
@container (max-width:900px){
    .tk{grid-template-columns:minmax(0,1fr)}
    .st .tk{grid-template-columns:minmax(0,1fr)}
    .tk-board,.tk-side{height:600px}
    .tk-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}
    .st-panel form{grid-template-columns:repeat(2,minmax(0,1fr))}
}
@container (max-width:560px){
    .st-head h2{font-size:30px}
    .st-head .st-gold{width:100%}
    .st-tabs{width:100%}
    .st-tabs a{flex:1 0 auto;padding:9px 12px;text-align:center}
    .tk-kpis,.st-stats{gap:10px}
    .st-stats{grid-template-columns:repeat(2,minmax(0,1fr))}
    .st-stats>div:last-child:nth-child(odd){grid-column:1/-1}
    .st-stats>div{padding:16px}
    .st-stats svg{display:none}
    .st .tk-kpi{padding:16px}
    .tk-kpi b{font-size:36px}
    .tk-board,.tk-sp,.st-group,.st-card{padding:16px}
    .tk-people,.tk-meta{grid-template-columns:minmax(0,1fr)}
    .tk-meta div{border-left:0;border-top:1px solid var(--line)}
    .st .tk-row{grid-template-columns:3px minmax(0,1fr)}
    .tk-row>.st-row{grid-column:2}
    .st-panel form{grid-template-columns:1fr}
    .st-grid,.tk-people-grid{grid-template-columns:minmax(0,1fr)}
    .tk-tools{grid-template-columns:minmax(0,1fr)}
    .tk-row{height:auto;min-height:100px}
    .tk-person{height:auto}
    .st .row>*{flex:1 1 130px}
}
@media(max-width:700px){
    .tk-sheet{padding:20px}
    .tk-sheet .st-panel form,.tk-sheet.st-panel form{grid-template-columns:1fr}
    .st input:not([type=checkbox]),.st select,.st textarea{font-size:16px}
}
@media(prefers-reduced-motion:reduce){
    .st,.st *{animation:none!important;transition:none!important}
}
@container (max-width:900px){
    .st .tk-view .tk{display:block;overflow-y:auto}
    .tk-view .tk-board{height:440px;margin-bottom:14px}
    .tk-view .tk-side,.tk-view .tk-sp{height:auto}
}
@container (max-width:600px){
    .tk-overview{grid-template-columns:minmax(0,1fr)}
    .tk-view .tk-row{height:auto}
    .tk-view .tk-person{height:auto}
}
@media(max-width:700px){
    .st.tk-modal.tk-viewer{padding:10px}
    .tk-view{height:calc(100dvh - 20px)}
}
</style>

<div class="st-deco" aria-hidden="true"><i></i><i></i><i></i><i></i></div>

<div class="st">
<?php

    [$w, $p] = ['1=1', []]; // lahat ay nakakakita

    /** Manager na may hawak sa branch na ito */
    $handles = fn(string $branch) => $ME['manager'] && (isset(my_branches()[$branch]) || ($ME['global'] && $branch === ''));
    $base = "SELECT t.*, e.full_name FROM ft_tasks t LEFT JOIN ft_people e ON e.id = t.employee_id WHERE $w";

    $prioTone = [
        
        'urgent' => 'bad', 
        'high' => 'warn', 
        'normal' => 'info', 
        'low' => ''
        
    ];

    $plus = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true" style="vertical-align:-3px;margin-right:6px"><path d="M12 5v14M5 12h14"/></svg>';
    $modalHtml = '';

?>
    <header class="st-head">
        <div>
            <span class="st-label">Team workspace</span>
            <h2>Staff Tasks</h2>
            <p><?= e(date('l, F j, Y')) ?></p>
        </div>
        <?php if ($tab === 'tasks' && $ME['manager']): ?>
            <button type="button" class="st-gold" data-open="tkModal"><?= $plus ?>Assign a task</button>
        <?php endif; ?>
    </header>

    <nav class="st-tabs">
    <?php foreach (['tasks' => 'Tasks', 'checklists' => 'Daily checklists', 'reports' => 'Completion reports'] as $k => $label): ?>
        <a href="?tab=<?= $k ?>" class="<?= $tab === $k ? 'on' : '' ?>"><?= $label ?></a>
    <?php endforeach; ?>
    </nav>

<?php

    if ($tab === 'tasks') {

        $ROLE = [
            
            'owner' => 'Owner', 
            'super_admin' => 'Super Admin', 
            'admin' => 'Admin', 
            'manager' => 'Manager', 
            'staff' => 'Staff', 
            'rider' => 'Delivery Rider', 
            'delivery_rider' => 'Delivery Rider'
            
        ];

        $roleName = fn($r) => $ROLE[$r] ?? ($r ? ucwords(str_replace('_', ' ', $r)) : 'Staff');
        $roleChip = fn($r) => '<span class="st-chip ' . (strpos((string)$r, 'rider') !== false ? 'rider' : 'gold') . '">' . e($roleName($r)) . '</span>';

        /* Profile lookup: ft_people at admins (role, litrato) */
        $who = ['id' => [], 'name' => []];

        $queries = [
            
            'SELECT p.id AS pid, p.full_name, a.username, a.role, a.profile_photo FROM ft_people p LEFT JOIN admins a ON a.id = p.admin_id',
            'SELECT p.id AS pid, p.full_name, a.username, a.role, NULL AS profile_photo FROM ft_people p LEFT JOIN admins a ON a.id = p.admin_id',
        
        ];
        
        foreach ($queries as $q) {
            
            try {
                
                foreach (all($q) as $r) {
                    
                    $who['id'][$r['pid']] = $r;
                    
                    foreach ([$r['full_name'], $r['username']] as $k) 
                        
                        if ($k) 
                            
                            $who['name'][mb_strtolower($k)] ??= $r;

                }

                break;

            } catch (Throwable $x) {}

        }

        try {
            
            foreach (all('SELECT username, role, profile_photo FROM admins') as $r)
                
                $who['name'][mb_strtolower($r['username'])] ??= [
                    
                    'full_name' => $r['username'], 
                    'role' => $r['role'], 
                    'profile_photo' => $r['profile_photo']
                    
                ];
        
        } catch (Throwable $x) {}

        $person = function ($name, $id = null) use ($who) {

            $r = $id !== null ? ($who['id'][$id] ?? null) : null;
            $r = $r ?: ($who['name'][mb_strtolower((string)$name)] ?? null);
            
            return [
                
                'name' => $name ?: ($r['full_name'] ?? '—'), 
                'role' => $r['role'] ?? '', 
                'photo' => $r['profile_photo'] ?? ''
                
            ];

        };

        $face = fn(array $pp, string $size = '') => '<span class="st-face ' . $size . '">' . e(mb_strtoupper(mb_substr((string)$pp['name'], 0, 1)))
            . ($pp['photo'] ? '<img src="' . e($pp['photo']) . '" alt="" loading="lazy" onerror="this.remove()">' : '') . '</span>';

        /** Gaano na lang katagal bago ang deadline, o gaano na katagal lampas */
        $timeLeft = function ($due) {
            
            if (!$due) 
                
                return 'No deadline';
            
            $diff = strtotime($due) - time();
            $abs = abs($diff);
            
            [$n, $unit] = $abs >= 86400 ? [intdiv($abs, 86400), 'day'] : ($abs >= 3600 ? [intdiv($abs, 3600), 'hour'] : [max(1, intdiv($abs, 60)), 'minute']);
            
            return "$n $unit" . ($n === 1 ? '' : 's') . ($diff < 0 ? ' overdue' : ' left');
        
        };

        $isLate = fn(array $t) => $t['due_at'] && strtotime($t['due_at']) < time();

        $open = all("$base AND t.status <> 'completed' ORDER BY CASE t.priority WHEN 'urgent' THEN 1 WHEN 'high' THEN 2 WHEN 'normal' THEN 3 ELSE 4 END, t.due_at IS NULL, t.due_at LIMIT 200", $p);
        $cols = ['pending' => 0, 'ongoing' => 0];
        
        foreach ($open as $t) 
            
            $cols[$t['status']]++;
        
        $overdue = count(array_filter($open, $isLate));
        $mine = count(array_filter($open, fn($t) => is_me($t['employee_id'])));
        $total = max(1, count($open));

        $doneToday = 0;
        
        try { 
            
            $doneToday = (int)(one("SELECT COUNT(*) AS c FROM ft_tasks WHERE status = 'completed' AND DATE(completed_at) = CURDATE()")['c'] ?? 0); 
            
        } catch (Throwable $x) {}

        /* ── Assign modal ── */
        if ($ME['manager']) {
            
            $checks = '<fieldset class="wide"><legend>Assign to (pick one or a whole team)</legend><div class="checks">';
            
            foreach (staff_list() as $s)
                
                $checks .= '<label class="check"><input type="checkbox" name="employees[]" value="' . (int)$s['id'] . '"' . ($s['admin_id'] ? '' : ' disabled') . '>' . e(person_label($s)) . '</label>';
            
            $checks .= '</div><div class="tk-pickbar"><span data-count>0 selected</span><button type="button" class="tk-all" data-all>Select all</button></div></fieldset>';

            $formHtml = form('create', field('Task title', 'title', 'text', 'required maxlength="150"') . select('Priority', 'priority', $PRIORITY, 'normal')
                . field('Deadline', 'deadline', 'datetime-local', '') . $checks . field('Details', 'details', 'textarea', ''), 'Assign task');

            $modalHtml = '<div class="st tk-modal" id="tkModal" aria-hidden="true"><div class="tk-sheet st-panel" role="dialog" aria-modal="true" aria-labelledby="tkModalTitle">'
                . '<header><div><span class="st-label">New assignment</span><h2 id="tkModalTitle">Assign a task</h2><p>Pick who it is for, set a priority and a deadline.</p></div>'
                . '<button type="button" class="tk-x" data-close aria-label="Close"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 6l12 12M18 6 6 18"/></svg></button></header>'
                . '<div class="tk-templates"><span class="st-label">Quick fill</span>';
            
            foreach ( [

                ['Restock supplies', 'Check stock levels and refill what is running low.', 'high'],
                ['Deep cleaning', 'Clean the assigned area thoroughly and report any damage.', 'normal'],
                ['Closing check', 'Turn off equipment, secure cash and lock all entrances.', 'high'],
                ['Delivery run', 'Confirm the order and address before leaving.', 'urgent'],
            
            ] as [$name, $text, $level])
                
                $modalHtml .= '<button type="button" class="tk-template" data-title="' . e($name) . '" data-details="' . e($text) . '" data-priority="' . $level . '">' . e($name) . '</button>';

            $modalHtml .= '</div>' . $formHtml . '</div></div>';
        
        }

        /* ── KPI cards (pindutin para mag-filter) ── */
        echo '<div class="tk-kpis">';

        foreach ( [
            
            ['pending', 'Pending', $cols['pending'], 'var(--amber)'], 
            ['ongoing', 'Ongoing', $cols['ongoing'], 'var(--blue)'], 
            ['overdue', 'Overdue', $overdue, 'var(--red)']
            
        ] as [$key, $label, $n, $color]) {

            $pct = round($n / $total * 100);
            
            echo '<button type="button" class="st-glass tk-kpi" data-filter="' . $key . '" style="--c:' . $color . '"><span class="st-label">' . $label . '</span><b>' . (int)$n . '</b>'
                . '<small>' . $pct . '% of open tasks</small><span class="tk-meter"><i style="display:block;width:' . $pct . '%"></i></span></button>';
        
        }
        
        echo '<a class="st-glass tk-kpi" href="?tab=reports" style="--c:var(--green)"><span class="st-label">Done today</span><b>' . $doneToday . '</b><small>Across all branches</small><span class="tk-meter"></span></a>';
        
        echo '</div>';

        /* ── Laman ng view modal: listahan + detalye ── */
        ob_start();
        
        echo '<div class="tk"><section class="st-glass tk-board"><h3>Task list' . $chip((string)count($open), 'gold') . '</h3>';

        if ($open) {
            
            echo '<div class="tk-tools"><input type="search" class="tk-search" placeholder="Search task or name…" aria-label="Search tasks">'
                . '<select class="tk-sort" aria-label="Sort tasks"><option value="rank">By priority</option><option value="due">By deadline</option><option value="name">By assignee</option></select></div>'
                . '<div class="tk-filters">';
            
            foreach ( [
                
                'all' => 'All', 
                'pending' => 'Pending', 
                'ongoing' => 'Ongoing', 
                'overdue' => 'Overdue', 
                'mine' => "My tasks ($mine)"
                
            ] as $key => $label)
                
                echo '<button type="button" class="tk-filter' . ($key === 'all' ? ' on' : '') . '" data-filter="' . $key . '">' . $label . '</button>';
            
            echo '</div>';
        
        }

        echo '<div class="tk-list">';

        foreach ($open as $n => $t) {
            
            $late = $isLate($t);
            $tags = 'all ' . $t['status'] . ($late ? ' overdue' : '') . (is_me($t['employee_id']) ? ' mine' : '');
            $name = $t['full_name'] ?? 'Removed employee';

            echo '<button type="button" class="tk-row' . ($n ? '' : ' on') . '" data-pick="' . (int)$t['id'] . '" data-tags="' . e($tags) . '" data-rank="' . $n . '" data-due="' . ($t['due_at'] ? strtotime($t['due_at']) : 9999999999) . '" data-name="' . e(mb_strtolower($name)) . '" data-text="' . e(mb_strtolower($t['title'] . ' ' . $name)) . '">'
                . '<i class="pr ' . e($t['priority']) . '"></i>'
                . '<span><b>' . e($t['title']) . '</b><small>' . e($name) . ' · ' . e($timeLeft($t['due_at'])) . '</small></span>'
                . '<span class="st-row">' . $chip($late ? 'Overdue' : $STATUS[$t['status']], $late ? 'bad' : ($t['status'] === 'ongoing' ? 'info' : 'warn')) . '</span></button>';
        
        }
        
        echo '</div><div class="st-empty tk-none"' . ($open ? ' hidden' : '') . '>' . ($open ? 'No tasks match your search.' : 'No open tasks.') . '</div></section>';

        /* ── Kanan: detalye ng napiling task ── */
        echo '<div class="tk-side">';
        
        foreach ($open as $n => $t) {
            
            $by = $person($t['created_by'] ?? '');
            $to = $person($t['full_name'] ?? '', $t['employee_id']);
            $late = $isLate($t);
            $act = '';

            if (is_me($t['employee_id']) || $handles($t['branch'])) {
                
                $act = $t['status'] === 'pending' ? btn('start', ['id' => $t['id']], 'Start') : '';
                $act .= drop('Finish', form('complete', field('Completion remarks', 'remarks', 'textarea'), 'Submit report', ['id' => $t['id']]), 'primary');
            
            }
            
            if ($handles($t['branch'])) {
                
                $people = [0 => 'Keep current assignee'];
                
                foreach (staff_list() as $s) 
                    
                    if ($s['admin_id']) 
                        
                        $people[(int)$s['id']] = person_label($s);

                $act .= drop('Edit or reassign', form('edit',
                    field('Task title', 'title', 'text', 'required maxlength="150"', $t['title'])
                    . select('Priority', 'priority', $PRIORITY, $t['priority'])
                    . field('Deadline', 'deadline', 'datetime-local', '', $t['due_at'] ? date('Y-m-d\TH:i', strtotime($t['due_at'])) : '')
                    . select('Reassign to', 'employee_id', $people, 0)
                    . '<label>Details<textarea name="details" maxlength="2000">' . e($t['details']) . '</textarea></label>',
                    'Save changes', ['id' => $t['id']]), '');
            
            }
            
            if ($handles($t['branch'])) 
                
                $act .= btn('delete', ['id' => $t['id']], 'Delete', 'danger', 'Delete this task?');

            $step = $t['status'] === 'ongoing' ? 2 : 1;
            $steps = '';
            
            foreach (['Assigned', 'In progress', 'Completed'] as $i => $label)
                
                $steps .= '<li class="' . ($i < $step ? 'done' : '') . '">' . $label . '</li>';

            echo '<article class="st-glass tk-sp" data-sp="' . (int)$t['id'] . '"' . ($n ? ' hidden' : '') . '>'
                . '<div class="tk-title"><div class="st-row">' . $chip($PRIORITY[$t['priority']] . ' priority', $prioTone[$t['priority']])
                    . $chip($STATUS[$t['status']], $t['status'] === 'ongoing' ? 'info' : 'warn') . ($late ? $chip('Overdue', 'bad') : '') . '</div>'
                    . '<h2>' . e($t['title']) . '</h2></div>'
                . '<ol class="tk-steps">' . $steps . '</ol>'
                . '<div class="tk-people">'
                    . '<div class="tk-person">' . $face($by, 'lg') . '<div><span class="st-label">Assigned by</span><b>' . e($by['name']) . '</b>' . $roleChip($by['role'] ?: 'manager') . '</div></div>'
                    . '<div class="tk-person">' . $face($to, 'lg') . '<div><span class="st-label">Assigned to</span><b>' . e($to['name']) . '</b>' . $roleChip($to['role']) . '</div></div>'
                . '</div>'
                . '<dl class="tk-meta">'
                    . '<div><dt class="st-label">Deadline</dt><dd>' . e(dt($t['due_at'])) . '</dd></div>'
                    . '<div><dt class="st-label">Time</dt><dd class="' . ($late ? 'bad' : '') . '">' . e($timeLeft($t['due_at'])) . '</dd></div>'
                    . '<div><dt class="st-label">Branch</dt><dd>' . e($t['branch'] ? ucfirst($t['branch']) : 'All') . '</dd></div>'
                . '</dl>'
                . '<div class="tk-desc"><span class="st-label">Task details</span><p>' . ($t['details'] ? nl2br(e($t['details'])) : 'No additional details.') . '</p></div>'
                . ($act ? '<div class="st-row tk-act">' . $act . '</div>' : '')
                . '</article>';

        }

        if (!$open) {

            $me = $person($ME['name'] ?? '');
            $myRole = $me['role'] ?: ($ME['global'] ? 'owner' : ($ME['manager'] ? 'manager' : 'staff'));
            
            echo '<article class="st-glass tk-sp"><div class="tk-person">' . $face($me, 'lg') . '<div><span class="st-label">Signed in as</span><b>' . e($me['name'] ?: 'You') . '</b>' . $roleChip($myRole) . '</div></div>'
                . '<div class="st-empty"><h3 style="justify-content:center;margin-bottom:8px">All clear</h3>No open tasks right now. New assignments will show up here.</div></article>';
        
        }
        
        echo '</div></div>';

        $viewHtml = '<div class="st tk-modal tk-viewer" id="tkView" aria-hidden="true"><div class="tk-view" role="dialog" aria-modal="true" aria-labelledby="tkViewTitle">'
            . '<header><div><span class="st-label">Task board</span><h2 id="tkViewTitle">Open tasks</h2></div>'
            . '<button type="button" class="tk-x" data-close aria-label="Close"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 6l12 12M18 6 6 18"/></svg></button></header>'
            . ob_get_clean() . '</div></div>';

        /* ── Main page: buod ng open tasks + View button ── */
        echo '<div class="tk-overview"><section class="st-glass tk-box"><h3>Open tasks' . $chip((string)count($open), 'gold') . '</h3><div class="tk-prio">';
        
        foreach (['urgent' => 'var(--red)', 'high' => 'var(--amber)', 'normal' => 'var(--blue)', 'low' => 'var(--body)'] as $key => $color)
            
            echo '<div style="--c:' . $color . '"><span>' . $PRIORITY[$key] . '</span><b>' . count(array_filter($open, fn($t) => $t['priority'] === $key)) . '</b></div>';
        
        echo '</div><button type="button" class="st-gold tk-view-btn" data-open="tkView">View tasks</button></section>';

        /* ── Team workload: sino ang puno, sino ang libre ── */
        $team = [];

        if ($ME['manager'])
            
            foreach (staff_list() as $s)
                
                if ($s['admin_id']) 
                    
                    $team[(int)$s['id']] = [
                        
                        'name' => preg_replace('/\s*\(login:.*\)$/i', '', person_label($s)), 
                        'find' => '', 
                        'open' => 0, 
                        'late' => 0
                        
                    ];

        foreach ($open as $t) {
            
            $id = (int)$t['employee_id'];
            $name = $t['full_name'] ?? 'Removed employee';
            $team[$id] ??= ['name' => $name, 'find' => '', 'open' => 0, 'late' => 0];
            $team[$id]['find'] = mb_strtolower($name);
            $team[$id]['open']++;
            
            if ($isLate($t)) 
                
                $team[$id]['late']++;
        
        }
        
        uasort($team, fn($a, $b) => $b['open'] <=> $a['open']);

        if ($team) {
            
            echo '<section class="st-glass tk-box"><h3>Team workload' . $chip(count($team) . ' people', 'gold') . '</h3><div class="tk-people-grid">';
            
            foreach ($team as $m)
                
                echo '<button type="button" class="tk-mate" data-find="' . e($m['find']) . '"' . ($m['open'] ? '' : ' disabled') . '>'
                    . '<span class="st-face sm">' . e(mb_strtoupper(mb_substr($m['name'], 0, 1))) . '</span><span><b>' . e($m['name']) . '</b>'
                    . '<small class="' . ($m['late'] ? 'bad' : '') . '">' . ($m['open'] ? $m['open'] . ' open' . ($m['late'] ? ' · ' . $m['late'] . ' overdue' : '') : 'Available') . '</small></span></button>';
            
            echo '</div></section>';
        
        }
        
        echo '</div>';

    } elseif ($tab === 'checklists') {

        $today = date('Y-m-d');
        $day = get_date('date', $today);
        $items = all("SELECT i.*, l.done_by, l.done_at FROM ft_checklist_items i LEFT JOIN ft_checklist_logs l ON l.item_id = i.id AND l.log_date = ? WHERE i.active = 1 ORDER BY i.branch, i.id", [$day]);
        $allDone = count(array_filter($items, fn($i) => $i['done_at']));

        echo '<div class="st-tools"><form class="row" method="get"><input type="hidden" name="tab" value="checklists">' . field('Date', 'date', 'date', '', $day) . '<button class="btn">View</button></form>'
            . ($items ? $chip("$allDone of " . count($items) . ' done', $allDone === count($items) ? 'good' : 'gold') : '') . '</div>';

        if ($ME['manager'])
            
            panel('+ Add checklist item', form('add_item', select('Branch', 'branch', my_branches()) . select('Checklist', 'kind', $KIND) . field('Item', 'label'), 'Add item'));

        echo '<div class="st-grid">';

        foreach (BRANCHES as $bk => $bn) {

            foreach ($KIND as $kk => $kn) {
                
                $list = array_filter($items, fn($i) => $i['branch'] === $bk && $i['kind'] === $kk);
                
                if (!$list) 
                    
                    continue;

                $done = count(array_filter($list, fn($i) => $i['done_at']));

                echo '<section class="st-group fixed"><h3>' . e("$bn · $kn") . $chip("$done/" . count($list), $done === count($list) ? 'good' : 'warn') . '</h3>'
                    . '<div class="st-bar"><i style="width:' . round($done / count($list) * 100) . '%"></i></div><div class="st-scroll">';

                foreach ($list as $i) {

                    $act = $day === $today && isset(my_branches()[$bk]) ? btn('toggle_item', ['id' => $i['id']], $i['done_at'] ? 'Undo' : 'Mark done', $i['done_at'] ? '' : 'primary') : '';
                    
                    if ($handles($bk)) 
                        
                        $act .= btn('remove_item', ['id' => $i['id']], 'Remove', 'danger', 'Remove this item from the checklist?');

                    echo '<div class="st-item' . ($i['done_at'] ? ' done' : '') . '"><div class="st-tick"><div><span class="st-name">' . e($i['label']) . '</span>'
                        . '<small>' . ($i['done_at'] ? 'Done by ' . e($i['done_by']) . ' · ' . e(dt($i['done_at'], 'g:i A')) : 'Not done') . '</small></div></div>'
                        . '<div class="st-row">' . $act . '</div></div>';
                
                }

                echo '</div></section>';
            
            }
        
        }

        echo '</div>';
        
        if (!$items) 
            
            echo '<div class="st-empty">No checklist items yet.</div>';

    } else {

        $from = get_date('from', date('Y-m-01'));
        $to = get_date('to', date('Y-m-d'));

        echo '<form class="row" method="get"><input type="hidden" name="tab" value="reports">' . field('From', 'from', 'date', '', $from) . field('To', 'to', 'date', '', $to) . '<button class="btn">View</button></form>';

        $done = all("$base AND t.status = 'completed' AND DATE(t.completed_at) BETWEEN ? AND ? ORDER BY t.completed_at DESC", array_merge($p, [$from, $to]));
        $onTime = count(array_filter($done, fn($t) => !$t['due_at'] || $t['completed_at'] <= $t['due_at']));

        $numbers( [
            
            'Completed' => count($done), 
            'On time' => $onTime, 
            'Late' => count($done) - $onTime
            
        ]
        
        );

        if ($done) {
            
            $rate = round($onTime / count($done) * 100);
            $perf = [];

            $csv = [['Task', 'Employee', 'Deadline', 'Completed', 'Result', 'Remarks']];
            
            foreach ($done as $t) {
                
                $name = $t['full_name'] ?? '—';
                $late = $t['due_at'] && $t['completed_at'] > $t['due_at'];
                $perf[$name] ??= ['done' => 0, 'ontime' => 0];
                $perf[$name]['done']++;
                
                if (!$late) 
                    
                    $perf[$name]['ontime']++;
                
                $csv[] = [$t['title'], $name, $t['due_at'] ?? '', $t['completed_at'], $late ? 'Late' : 'On time', $t['remarks'] ?? ''];
            
            }
            
            uasort($perf, fn($a, $b) => [$b['done'], $b['ontime']] <=> [$a['done'], $a['ontime']]);

            echo '<section class="st-group"><h3>Team performance' . $chip("$rate% on time", 'gold') . '</h3><div class="st-bar"><i style="width:' . $rate . '%"></i></div>'
                . '<div class="st-perf"><table class="st-table"><thead><tr><th>Employee</th><th>Done</th><th>On time</th><th>Rate</th></tr></thead><tbody>';
            
            foreach ($perf as $name => $r)
                
                echo '<tr><td>' . e($name) . '</td><td>' . $r['done'] . '</td><td>' . $r['ontime'] . '</td><td>' . round($r['ontime'] / $r['done'] * 100) . '%</td></tr>';
            
            echo '</tbody></table></div></section>';

            echo '<div class="st-tools"><input type="search" class="rp-search" placeholder="Search reports…" aria-label="Search reports">'
                . '<button type="button" class="st-gold" data-csv="' . e(json_encode($csv, JSON_INVALID_UTF8_SUBSTITUTE)) . '" data-file="' . e("task-report_{$from}_{$to}.csv") . '">Export CSV</button>'
                . '<button type="button" class="btn" data-print style="min-height:44px;padding:0 20px">Print</button></div>';
        
        } else {
            
            echo '<div class="st-empty">No completed tasks in this period.</div>';
        
        }

        echo '<div class="st-grid">';

        foreach ($done as $t) {

            $late = $t['due_at'] && $t['completed_at'] > $t['due_at'];
            $name = $t['full_name'] ?? '—';

            echo '<article class="st-card"><h3><span>' . e($t['title']) . '</span>' . $chip($late ? 'Late' : 'On time', $late ? 'bad' : 'good') . '</h3>'
                . '<div class="st-row"><span class="st-face sm">' . e(mb_strtoupper(mb_substr($name, 0, 1))) . '</span><span>' . e($name) . ' · ' . e(dt($t['completed_at'])) . '</span></div>'
                . '<p>' . nl2br(e($t['remarks'])) . '</p>'
                . ($handles($t['branch']) ? '<div class="st-row">' . btn('reopen', ['id' => $t['id']], 'Reopen') . '</div>' : '')
                . '</article>';
        
        }

        echo '</div>';
    
    }

    echo '</div>';
    echo $viewHtml ?? '';
    echo $modalHtml;
?>

<script>
    /* ── Gitnang-gitna sa tabi ng sidebar, anuman ang wrapper ng layout ── */
    (() => {

        const st = document.querySelector('.st:not(.tk-modal)');

        if (!st) 
        
            return;
        
        const set = (prop, value) => st.style.setProperty(prop, value, 'important');

        const center = () => {
            
            const side = document.getElementById('sidebar')?.getBoundingClientRect();
            const bar = document.querySelector('.topbar')?.getBoundingClientRect();
            const left = side && side.right > 0 && side.right < innerWidth / 2 ? side.right : 0;
            const right = document.documentElement.clientWidth;
            const space = right - left;

            // pahalang: sukatin muna, saka itulak papunta sa gitna
            set('width', Math.min(1120, space - (space > 700 ? 48 : 24)) + 'px');
            set('margin-left', '0px');
            set('margin-right', '0px');
            
            const box = st.getBoundingClientRect();
            
            set('margin-left', (left + right - box.left - box.right) / 2 + 'px');

            // patayo: punuin ang taas ng screen para pumagitna ang laman
            const top = st.getBoundingClientRect().top + scrollY;
            const gap = Math.max(0, top - (bar ? bar.bottom + scrollY : 0));
            
            set('min-height', Math.max(0, innerHeight - top - gap) + 'px');
            set('justify-content', 'center');
        
        };

        center();
        
        addEventListener('resize', center);
        addEventListener('load', center);
        
        document.fonts?.ready.then(center);
        
        // kapag lumiit o lumaki ang sidebar
        const side = document.getElementById('sidebar');
        
        if (side) {
            
            new ResizeObserver(center).observe(side);
            side.addEventListener('transitionend', center);
        
        }

    }

    )

    ();

    /* ── Smooth open/close ng mga panel ── */
    document.querySelectorAll('.st details').forEach(box => {

        if (box.closest('.st-card, .tk-sp')) 
            
            return;
        
        box.classList.add('st-panel');
        
        const head = box.querySelector(':scope > summary');
        
        let anim = null, opening = box.open;

        head.addEventListener('click', event => {
            
            if (matchMedia('(prefers-reduced-motion: reduce)').matches) 
                
                return;
            
            event.preventDefault();
            
            const from = box.offsetHeight;
            
            if (anim) 
                
                anim.cancel();
            
            opening = anim ? !opening : !box.open;
            
            box.open = true;
            box.classList.toggle('closing', !opening);
            
            const to = opening ? box.offsetHeight : head.offsetHeight + 2;
            
            anim = box.animate( { 
                
                height: [from + 'px', to + 'px'] 
            
            }, { 
                
                duration: 420, 
                easing: 'cubic-bezier(.22,1,.36,1)' 
            
            }
        
            );
            
            anim.onfinish = () => {
                
                box.open = opening;
                box.classList.remove('closing');
                anim = null;
            
            };
        
        }
    
        );

    }

    );

    /* ── Pagbukas at pagsara ng mga modal ── */
    const tkModals = (() => {

        const openers = new Map();
        const stack = [];
        const open = (modal, from) => {
            
            if (stack.includes(modal)) 
                
                return;
            
            openers.set(modal, from);
            
            stack.push(modal);
            
            modal.classList.add('show');
            modal.setAttribute('aria-hidden', 'false');
            
            document.body.classList.add('tk-lock');
            
            setTimeout(() => (modal.querySelector('input[name="title"]') || modal.querySelector('[data-close]'))?.focus(), 150);
        
        };

        const close = () => {
            
            const modal = stack.pop();
            
            if (!modal) 
                
                return;
            
            modal.classList.remove('show');
            modal.setAttribute('aria-hidden', 'true');
            
            if (!stack.length) 
                
                document.body.classList.remove('tk-lock');
            
            openers.get(modal)?.focus();
        
        };
        
        document.querySelectorAll('[data-open]').forEach(b =>
            
            b.addEventListener('click', () => open(document.getElementById(b.dataset.open), b)));
        
        document.querySelectorAll('.tk-modal').forEach(m =>
            
            m.addEventListener('click', e => { 
                
                if (e.target === m || e.target.closest('[data-close]')) 
                    
                    close(); 
                
            }
        
            )
        
        );
        
        document.addEventListener('keydown', e => { 
            
            if (e.key === 'Escape') 
                
                close(); 
            
        }
    
        );

        return { open };
    
    }

    )
    
    ();

    /* ── Pagpili, paghahanap, at pag-filter ng tasks ── */
    (() => {

        const view = document.getElementById('tkView');
        
        if (!view) 
            
            return;
        
        const rows = [...view.querySelectorAll('.tk-row')];
        const search = view.querySelector('.tk-search');
        const none = view.querySelector('.tk-none');
        
        let filter = 'all';

        const pick = row => {
            
            rows.forEach(r => r.classList.toggle('on', r === row));
            
            view.querySelectorAll('.tk-sp').forEach(sp => sp.hidden = sp.dataset.sp !== row.dataset.pick);
        
        };

        const apply = () => {
            
            if (!rows.length) 
                
                return;
            
            const q = search.value.trim().toLowerCase();
            
            rows.forEach(r => r.hidden = !(r.dataset.tags.split(' ').includes(filter) && r.dataset.text.includes(q)));
            
            document.querySelectorAll('[data-filter]').forEach(b => b.classList.toggle('on', b.dataset.filter === filter));
            
            const shown = rows.filter(r => !r.hidden);
            
            none.hidden = shown.length > 0;
            
            if (shown.length && !shown.some(r => r.classList.contains('on'))) pick(shown[0]);

        };

        rows.forEach(row => row.addEventListener('click', () => {
            
            pick(row);
            
            const side = view.querySelector('.tk-side');
            
            if (side.offsetTop > view.querySelector('.tk-board').offsetTop + 10) 
                
                side.scrollIntoView({ behavior: 'smooth', block: 'start' });
        
        }
        
        )
    
        );

        search?.addEventListener('input', apply);
        
        view.querySelector('.tk-sort')?.addEventListener('change', e => {
            
            const key = e.target.value;
            const list = view.querySelector('.tk-list');
            [...rows].sort((a, b) => key === 'name'
                ? a.dataset.name.localeCompare(b.dataset.name)
                : a.dataset[key] - b.dataset[key]).forEach(r => list.appendChild(r));
        
        }
    
        );

        // chips sa loob ng modal, at KPI cards sa labas (binubuksan din ang modal)
        document.querySelectorAll('[data-filter]').forEach(b => b.addEventListener('click', () => {

            filter = b.dataset.filter;
            
            if (search) 
                
                search.value = '';
            
            apply();
            
            if (!view.contains(b)) 
                
                tkModals.open(view, b);
        
        }
    
        )
    
        );

        document.querySelectorAll('.tk-mate').forEach(b => b.addEventListener('click', () => {
            
            filter = 'all';
            
            if (search) 
                
                search.value = b.dataset.find;
            
            apply();
            
            tkModals.open(view, b);
        
        }
    
        )
    
        );

    }

    )
    
    ();

    /* ── Assign modal ── */
    (() => {

        const modal = document.getElementById('tkModal');
        
        if (!modal) 
            
            return;

        const boxes = [...modal.querySelectorAll('input[name="employees[]"]:not(:disabled)')];
        const all = modal.querySelector('[data-all]');
        const count = modal.querySelector('[data-count]');
        
        const sync = () => {
            
            const n = boxes.filter(b => b.checked).length;
            
            count.textContent = n + ' selected';
            
            all.textContent = n && n === boxes.length ? 'Clear all' : 'Select all';
        
        };

        all.addEventListener('click', () => {
            
            const on = !boxes.every(b => b.checked);
            
            boxes.forEach(b => b.checked = on);
            
            sync();
        
        }
    
        );

        boxes.forEach(b => b.addEventListener('change', sync));

        modal.querySelectorAll('.tk-template').forEach(b => b.addEventListener('click', () => {
            
            for (const key of ['title', 'details', 'priority'])
                
                modal.querySelector(`[name="${key}"]`).value = b.dataset[key];
        
        }
    
        )
    
        );

    }

    )
    
    ();

    /* ── Reports: search, export, print ── */
    document.querySelector('.rp-search')?.addEventListener('input', e => {
        
        const q = e.target.value.trim().toLowerCase();
        
        document.querySelectorAll('.st-card').forEach(c => c.hidden = !c.textContent.toLowerCase().includes(q));
    
    }

    );

    document.querySelector('[data-print]')?.addEventListener('click', () => print());
    document.querySelector('[data-csv]')?.addEventListener('click', e => {
        
        // nilalagyan ng ' ang nagsisimula sa = + - @ para hindi tumakbo bilang formula sa Excel
        const cell = v => '"' + String(v).replace(/^[=+\-@\t\r]/, "'$&").replace(/"/g, '""') + '"';
        const text = JSON.parse(e.currentTarget.dataset.csv).map(r => r.map(cell).join(',')).join('\r\n');
        const link = document.createElement('a');
        
        link.href = URL.createObjectURL(new Blob(['\ufeff' + text], { type: 'text/csv' }));
        link.download = e.currentTarget.dataset.file;
        link.click();
        
        URL.revokeObjectURL(link.href);
    
    }
    
    );
    
</script>
<?php
    layout_end();