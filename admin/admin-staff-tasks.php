<?php

    require_once __DIR__ . '/feat-core.php';

    $PRIORITY = ['urgent' => 'Urgent', 'high' => 'High', 'normal' => 'Normal', 'low' => 'Low'];
    $STATUS   = ['pending' => 'Pending', 'ongoing' => 'Ongoing', 'completed' => 'Completed'];
    $KIND     = ['opening' => 'Opening', 'closing' => 'Closing', 'cleaning' => 'Cleaning'];

    /** Task na puwede kong galawin: manager sa branch, o ako ang naka-assign */
    function task_or_fail(int $id): array {
        global $ME;
        [$w, $p] = scope('branch');
        if ($ME['global']) $w = "($w OR branch = '')";

        $t = one('SELECT * FROM ft_tasks WHERE id = ?', [$id]);
        $inScope = $t && $ME['manager'] && one("SELECT id FROM ft_tasks WHERE id = ? AND $w", array_merge([$id], $p));

        if (!$t || (!$inScope && !is_me($t['employee_id']))) throw new UserError('Task not found.');
        return $t;
    }

    handle([

        'create' => function () use ($PRIORITY, $ME) {
            require_manager();
            $ids = array_map('intval', (array)($_POST['employees'] ?? []));
            if (!$ids) throw new UserError('Select at least one employee.');

            $title = in_str('title');
            $details = in_str('details', 2000, false);
            $priority = in_choice('priority', $PRIORITY);
            $due = in_str('deadline', 16, false);

            if ($due !== '') {
                $d = DateTime::createFromFormat('Y-m-d\TH:i', $due);
                if (!$d) throw new UserError('Invalid deadline.');
                $due = $d->format('Y-m-d H:i:00');
            }

            tx(function () use ($ids, $title, $details, $priority, $due, $ME) {
                foreach (array_unique($ids) as $id) {
                    $s = staff_or_fail($id);
                    insert('ft_tasks', ['branch' => $s['branch'], 'employee_id' => $id, 'title' => $title, 'details' => $details,
                        'priority' => $priority, 'due_at' => $due ?: null, 'created_by' => $ME['name']]);
                    notify([$id], "New task: $title", 'admin-staff-tasks.php');
                }
            });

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
            if (!$item) throw new UserError('Checklist item not found.');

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

    ]);

    $tab = get_choice('tab', ['tasks' => 1, 'checklists' => 1, 'reports' => 1], 'tasks');

    /* ── Display helpers ── */
    $chip = fn(string $text, string $tone = '') => '<span class="st-chip ' . $tone . '">' . e($text) . '</span>';
    $initial = fn($name) => '<span class="st-av">' . e(mb_strtoupper(mb_substr((string)$name, 0, 1))) . '</span>';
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
.st{--line:rgba(255,255,255,.09);--glass:rgba(255,255,255,.045);--gold:#c9a84c;--dim:#9a988a;display:flex;flex-direction:column;gap:22px;color:#ebe8de}
.st-tabs{display:flex;gap:4px;padding:5px;width:fit-content;max-width:100%;overflow-x:auto;border:1px solid var(--line);border-radius:99px;background:var(--glass)}
.st-tabs a{padding:10px 20px;border-radius:99px;color:var(--dim);text-decoration:none;font-size:13.5px;white-space:nowrap;transition:.2s}
.st-tabs a.on{background:var(--gold);color:#17130a;font-weight:600}
.st-stats{display:flex;flex-wrap:wrap;border:1px solid var(--line);border-radius:20px;background:var(--glass)}
.st-stats div{flex:1 1 130px;padding:20px 24px;border-right:1px solid var(--line)}
.st-stats div:last-child{border:0}
.st-stats b{display:block;font-size:34px;font-weight:600;line-height:1.1}
.st-stats span{font-size:12.5px;color:var(--dim)}
.st-board{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px;align-items:start}
.st-col{padding:14px;border:1px solid var(--line);border-radius:22px;background:rgba(0,0,0,.18);display:flex;flex-direction:column;gap:12px}
.st h3{margin:0;font-size:15px;font-weight:600;display:flex;justify-content:space-between;align-items:center;gap:10px}
.st-card,.st-group{padding:18px;border:1px solid var(--line);border-radius:16px;background:var(--glass);box-shadow:inset 0 1px 0 rgba(255,255,255,.07)}
.st-card{display:flex;flex-direction:column;gap:11px;transition:border-color .2s}
.st-card:hover{border-color:rgba(201,168,76,.4)}
.st-card.late{border-color:rgba(238,123,123,.5)}
.st-card p{margin:0;font-size:13px;color:var(--dim);line-height:1.6;overflow-wrap:anywhere}
.st-row{display:flex;flex-wrap:wrap;align-items:center;gap:8px}
.st-av{width:30px;height:30px;flex:none;display:grid;place-items:center;border-radius:50%;font-size:12px;font-weight:600;color:var(--gold);background:rgba(201,168,76,.13)}
.st-chip{padding:4px 11px;border-radius:99px;font-size:11.5px;border:1px solid var(--line);white-space:nowrap}
.st-chip.bad{color:#f08a8a;background:rgba(240,138,138,.12)}
.st-chip.warn{color:#efb05c;background:rgba(239,176,92,.12)}
.st-chip.info{color:#86bdfa;background:rgba(134,189,250,.12)}
.st-chip.good{color:#7fc466;background:rgba(127,196,102,.12)}
.st-bar{height:6px;margin:12px 0;border-radius:99px;background:rgba(255,255,255,.08);overflow:hidden}
.st-bar i{display:block;height:100%;background:var(--gold)}
.st-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(320px,100%),1fr));gap:16px;align-items:start}
.st-item{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px;padding:11px 0;border-top:1px solid var(--line);font-size:13.5px}
.st-item small{display:block;color:var(--dim)}
.st-time{display:flex;flex-direction:column;gap:12px;padding-left:18px;border-left:2px solid var(--line)}
.st input:not([type=checkbox]),.st select,.st textarea{min-height:42px;padding:9px 12px;border-radius:12px;border:1px solid var(--line);background:rgba(0,0,0,.25);color:inherit;font:inherit;max-width:100%;color-scheme:dark}
.st input:focus,.st select:focus,.st textarea:focus{outline:2px solid var(--gold);outline-offset:1px}
.st option{background:#1a1b18}
.st button{border-radius:11px;cursor:pointer;transition:filter .2s,transform .15s}
.st button:hover{filter:brightness(1.18)}
.st button:active{transform:scale(.96)}
.st .row{display:flex;flex-wrap:wrap;align-items:end;gap:10px}
.st .checks{display:flex;flex-wrap:wrap;gap:8px}
.st .check{padding:8px 13px;border:1px solid var(--line);border-radius:99px}
.st .empty{padding:30px;text-align:center;color:var(--dim);border:1px dashed var(--line);border-radius:16px}
/* Premium polish */
.st h3,.st-stats b{font-family:'Cormorant Garamond',serif;color:#f6f1e3;font-variant-numeric:lining-nums}
.st h3{font-size:19px;font-weight:700}
.st-stats b{font-size:38px;color:var(--gold)}
.st-stats,.st-col,.st-card,.st-group{border-radius:18px}
.st-card,.st-group{padding:22px;box-shadow:inset 0 1px 0 rgba(255,255,255,.07),0 18px 40px -28px rgba(0,0,0,.9)}
.st-col{background:rgba(255,255,255,.02)}
.st-bar{height:5px}
/* Glass layer */
body{background-image:radial-gradient(circle at 32% 18%,rgba(201,168,76,.17),transparent 34%),radial-gradient(circle at 88% 62%,rgba(106,170,82,.09),transparent 32%),radial-gradient(circle at 8% 92%,rgba(192,57,43,.09),transparent 30%);background-attachment:fixed}
#sidebar{background:rgba(20,21,18,.65);backdrop-filter:blur(24px)}
.topbar{background:rgba(12,13,11,.5);backdrop-filter:blur(24px)}
.st-tabs,.st-stats div,.st details{backdrop-filter:blur(22px) saturate(140%)}
.st-stats{gap:16px;border:0;background:none;border-radius:0}
.st-stats div,.st-stats div:last-child,.st-col,.st-group,.st details{border:1px solid rgba(255,255,255,.11);border-radius:22px;background:rgba(255,255,255,.045);box-shadow:inset 0 1px 0 rgba(255,255,255,.1),0 24px 48px -30px #000}
.st-stats div{display:flex;justify-content:space-between;align-items:center;gap:12px;transition:transform .25s,border-color .25s}
.st-stats div:hover{transform:translateY(-3px);border-color:rgba(201,168,76,.45)}
.st-stats p{margin:0}
.st-stats svg{width:46px;height:46px;flex:none;padding:11px;border-radius:14px;color:var(--gold);background:rgba(201,168,76,.11);border:1px solid rgba(201,168,76,.24)}
.st details{padding:0;overflow:visible}
.st summary{display:flex;align-items:center;min-height:62px;padding:0 24px;list-style:none;cursor:pointer;color:var(--gold);font-weight:600}
.st summary::-webkit-details-marker{display:none}
.st summary::after{content:'\203A';margin-left:auto;font-size:26px;transition:transform .25s}
.st details[open]>summary::after{transform:rotate(90deg)}
.st details>:not(summary){padding:0 24px 22px}
.st-col{padding:18px}
.st-col>.empty{display:flex;flex-direction:column;align-items:center;gap:12px;padding:40px 20px;border-color:rgba(255,255,255,.1);background:rgba(0,0,0,.16)}
.st-col>.empty::before{content:'';width:46px;height:46px;border-radius:50%;border:1px solid rgba(201,168,76,.35);background:rgba(201,168,76,.08) url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23c9a84c' stroke-width='1.8'%3E%3Cpath d='m5 12 5 5 9-10'/%3E%3C/svg%3E") center/22px no-repeat}
/* Assign panel */
.st details.st-panel{overflow:hidden}
.st details.st-panel summary::after{transition:transform .4s cubic-bezier(.22,1,.36,1)}
.st details.st-panel.closing>summary::after{transform:none}
.st details.st-panel[open]>summary{border-bottom:1px solid rgba(255,255,255,.09);margin-bottom:22px}
.st-panel form{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:18px;align-items:start}
.st-panel form label:not(.check){display:flex;flex-direction:column;gap:7px;margin:0;font-size:12.5px;color:var(--dim)}
.st-panel form label:not(.check) :is(input,select,textarea){width:100%;color:#ebe8de;transition:border-color .2s,box-shadow .2s}
.st-panel form :is(input,select,textarea):focus{outline:0;border-color:var(--gold);box-shadow:0 0 0 3px rgba(201,168,76,.18)}
.st-panel form :is(fieldset,.wide,:has(>textarea),button:not([type=button])){grid-column:1/-1}
.st-panel fieldset{border:0;padding:0;margin:0;min-width:0}
.st-panel legend{margin-bottom:10px;font-size:12.5px;color:var(--dim)}
.st-panel .check{display:inline-flex;align-items:center;gap:8px;margin:0;font-size:13px;cursor:pointer;transition:background .2s,border-color .2s}
.st-panel .check:hover{border-color:rgba(201,168,76,.5)}
.st-panel .check:has(:checked){background:rgba(201,168,76,.14);border-color:var(--gold);color:#f6f1e3}
.st-panel .check:has(:disabled){opacity:.45;cursor:not-allowed}
.st-panel .check input{accent-color:var(--gold)}
.st-panel textarea{min-height:100px;resize:vertical}
.st-panel form button:not([type=button]){justify-self:end;min-height:44px;padding:0 26px;border:0;background:var(--gold);color:#17130a;font-weight:600}
@media(max-width:820px){.st-panel form{grid-template-columns:1fr}.st-panel form button:not([type=button]){justify-self:stretch}}
@media(max-width:820px){.st-board{grid-template-columns:1fr}.st input,.st select,.st textarea{font-size:16px}}
@media(prefers-reduced-motion:reduce){.st *{transition:none!important}}
</style>
<div class="st">
<nav class="st-tabs">
<?php foreach (['tasks' => 'Tasks', 'checklists' => 'Daily checklists', 'reports' => 'Completion reports'] as $k => $label): ?>
    <a href="?tab=<?= $k ?>" class="<?= $tab === $k ? 'on' : '' ?>"><?= $label ?></a>
<?php endforeach; ?>
</nav>
<?php
    [$w, $p] = ['1=1', []]; // lahat ay nakakakita
    /** Manager na may hawak sa branch na ito */
    $handles = fn(string $branch) => $ME['manager'] && (isset(my_branches()[$branch]) || ($ME['global'] && $branch === ''));
    $base = "SELECT t.*, e.full_name FROM ft_tasks t LEFT JOIN ft_people e ON e.id = t.employee_id WHERE $w";
    $prioTone = ['urgent' => 'bad', 'high' => 'warn', 'normal' => 'info', 'low' => ''];

    if ($tab === 'tasks') {

        $open = all("$base AND t.status <> 'completed' ORDER BY CASE t.priority WHEN 'urgent' THEN 1 WHEN 'high' THEN 2 WHEN 'normal' THEN 3 ELSE 4 END, t.due_at IS NULL, t.due_at LIMIT 200", $p);
        $cols = ['pending' => [], 'ongoing' => []];
        $overdue = 0;

        foreach ($open as $t) {
            $cols[$t['status']][] = $t;
            if ($t['due_at'] && strtotime($t['due_at']) < time()) $overdue++;
        }

        $numbers(['Pending' => count($cols['pending']), 'Ongoing' => count($cols['ongoing']), 'Overdue' => $overdue]);

        if ($ME['manager']) {
            $checks = '<fieldset class="wide"><legend>Assign to (pick one or a whole team)</legend><div class="checks">';
            foreach (staff_list() as $s)
                $checks .= '<label class="check"><input type="checkbox" name="employees[]" value="' . (int)$s['id'] . '"' . ($s['admin_id'] ? '' : ' disabled') . '>' . e(person_label($s)) . '</label>';
            $checks .= '</div></fieldset>';

            panel('+ Assign a task', form('create', field('Task title', 'title', 'text', 'required maxlength="150"') . select('Priority', 'priority', $PRIORITY, 'normal')
                . field('Deadline', 'deadline', 'datetime-local', '') . $checks . field('Details', 'details', 'textarea', ''), 'Assign task'));
        }

        echo '<div class="st-board">';

        foreach ($cols as $status => $list) {
            echo '<section class="st-col"><h3>' . e($STATUS[$status]) . $chip((string)count($list), $status === 'ongoing' ? 'info' : 'warn') . '</h3>';
            if (!$list) echo '<div class="empty">No ' . strtolower($STATUS[$status]) . ' tasks.</div>';

            foreach ($list as $t) {
                $late = $t['due_at'] && strtotime($t['due_at']) < time();
                $act = '';

                if (is_me($t['employee_id']) || $handles($t['branch'])) {
                    $act = $status === 'pending' ? btn('start', ['id' => $t['id']], 'Start') : '';
                    $act .= drop('Finish', form('complete', field('Completion remarks', 'remarks', 'textarea'), 'Submit report', ['id' => $t['id']]), 'primary');
                }
                if ($handles($t['branch'])) $act .= btn('delete', ['id' => $t['id']], 'Delete', 'danger', 'Delete this task?');

                $name = $t['full_name'] ?? 'Removed employee';

                echo '<article class="st-card' . ($late ? ' late' : '') . '">'
                    . '<div class="st-row">' . $chip($PRIORITY[$t['priority']], $prioTone[$t['priority']]) . ($late ? $chip('Overdue', 'bad') : '') . '</div>'
                    . '<h3>' . e($t['title']) . '</h3>'
                    . ($t['details'] ? '<p>' . nl2br(e($t['details'])) . '</p>' : '')
                    . '<div class="st-row">' . $initial($name) . '<span>' . e($name) . '</span></div>'
                    . '<p>Deadline: ' . e(dt($t['due_at'])) . '</p>'
                    . ($act ? '<div class="st-row">' . $act . '</div>' : '')
                    . '</article>';
            }

            echo '</section>';
        }

        echo '</div>';

    } elseif ($tab === 'checklists') {

        $today = date('Y-m-d');
        $day = get_date('date', $today);

        echo '<form class="row" method="get"><input type="hidden" name="tab" value="checklists">' . field('Date', 'date', 'date', '', $day) . '<button class="btn">View</button></form>';

        if ($ME['manager'])
            panel('+ Add checklist item', form('add_item', select('Branch', 'branch', my_branches()) . select('Checklist', 'kind', $KIND) . field('Item', 'label'), 'Add item'));

        $items = all("SELECT i.*, l.done_by, l.done_at FROM ft_checklist_items i LEFT JOIN ft_checklist_logs l ON l.item_id = i.id AND l.log_date = ? WHERE i.active = 1 ORDER BY i.branch, i.id", [$day]);

        echo '<div class="st-grid">';

        foreach (BRANCHES as $bk => $bn) {
            foreach ($KIND as $kk => $kn) {
                $list = array_filter($items, fn($i) => $i['branch'] === $bk && $i['kind'] === $kk);
                if (!$list) continue;

                $done = count(array_filter($list, fn($i) => $i['done_at']));

                echo '<section class="st-group"><h3>' . e("$bn · $kn") . $chip("$done/" . count($list), $done === count($list) ? 'good' : 'warn') . '</h3>'
                    . '<div class="st-bar"><i style="width:' . round($done / count($list) * 100) . '%"></i></div>';

                foreach ($list as $i) {
                    $act = $day === $today && isset(my_branches()[$bk]) ? btn('toggle_item', ['id' => $i['id']], $i['done_at'] ? 'Undo' : 'Mark done', $i['done_at'] ? '' : 'primary') : '';
                    if ($handles($bk)) $act .= btn('remove_item', ['id' => $i['id']], 'Remove', 'danger', 'Remove this item from the checklist?');

                    echo '<div class="st-item"><div>' . e($i['label'])
                        . '<small>' . ($i['done_at'] ? 'Done by ' . e($i['done_by']) . ' · ' . e(dt($i['done_at'], 'g:i A')) : 'Not done') . '</small></div>'
                        . '<div class="st-row">' . $act . '</div></div>';
                }

                echo '</section>';
            }
        }

        echo '</div>';
        if (!$items) echo '<div class="empty">No checklist items yet.</div>';

    } else {

        $from = get_date('from', date('Y-m-01'));
        $to = get_date('to', date('Y-m-d'));

        echo '<form class="row" method="get"><input type="hidden" name="tab" value="reports">' . field('From', 'from', 'date', '', $from) . field('To', 'to', 'date', '', $to) . '<button class="btn">View</button></form>';

        $done = all("$base AND t.status = 'completed' AND DATE(t.completed_at) BETWEEN ? AND ? ORDER BY t.completed_at DESC", array_merge($p, [$from, $to]));
        $onTime = count(array_filter($done, fn($t) => !$t['due_at'] || $t['completed_at'] <= $t['due_at']));

        $numbers(['Completed' => count($done), 'On time' => $onTime, 'Late' => count($done) - $onTime]);

        if (!$done) echo '<div class="empty">No completed tasks in this period.</div>';

        echo '<div class="st-time">';

        foreach ($done as $t) {
            $late = $t['due_at'] && $t['completed_at'] > $t['due_at'];
            $name = $t['full_name'] ?? '—';

            echo '<article class="st-card"><h3>' . e($t['title']) . $chip($late ? 'Late' : 'On time', $late ? 'bad' : 'good') . '</h3>'
                . '<div class="st-row">' . $initial($name) . '<span>' . e($name) . ' · ' . e(dt($t['completed_at'])) . '</span></div>'
                . '<p>' . nl2br(e($t['remarks'])) . '</p>'
                . ($handles($t['branch']) ? '<div class="st-row">' . btn('reopen', ['id' => $t['id']], 'Reopen') . '</div>' : '')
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