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

    /* ── Staff tasks: spotlight layout ── */

    .tk {

        display:grid;
        grid-template-columns:minmax(0,1.1fr) minmax(0,1fr);
        gap:20px;
        align-items:start

    }

    .tk-l,.tk-r {

        display:flex;
        flex-direction:column;
        gap:20px;
        min-width:0

    }

    .tk-l {

        position:sticky;
        top:90px

    }

    .tk-sp {

        display:flex;
        flex-direction:column;
        gap:16px

    }

    .tk-sp[hidden] {

        display:none!important

    }

    .tk-sp:not([hidden]) {

        animation:tkIn .5s cubic-bezier(.22,1,.36,1)

    }

    @keyframes tkIn {

        from {

            opacity:0;
            transform:translateY(12px)

        }

    }

    .st .tk-glass {

        background:linear-gradient(145deg,rgba(255,255,255,.075),rgba(255,255,255,.022));
        border:1px solid rgba(255,255,255,.10);
        border-radius:18px;
        box-shadow:0 18px 40px rgba(0,0,0,.28),inset 0 1px 0 rgba(255,255,255,.07)

    }

    .tk-profile {

        display:flex;
        align-items:center;
        gap:22px;
        padding:28px

    }

    .tk-face {

        position:relative;
        overflow:hidden;
        width:88px;
        height:88px;
        flex:none;
        border-radius:50%;
        display:grid;
        place-items:center;
        color:var(--gold);
        background:rgba(201,168,76,.12);
        border:2px solid rgba(201,168,76,.45);
        box-shadow:0 0 0 6px rgba(201,168,76,.08)

    }

    .tk-face b {

        font:700 32px 'Cormorant Garamond',serif

    }

    .tk-face img {

        position:absolute;
        inset:0;
        width:100%;
        height:100%;
        object-fit:cover

    }

    .tk-face.sm {

        width:40px;
        height:40px;
        border-width:1px;
        box-shadow:none

    }

    .tk-face.sm b {

        font-size:16px

    }

    .tk-profile small,.tk-fact small,.tk-kpi span {

        font-size:10.5px;
        letter-spacing:.14em;
        text-transform:uppercase;
        color:#a6a390

    }

    .tk-profile h2 {

        margin:4px 0 12px;
        font:700 30px/1.1 'Cormorant Garamond',serif;
        color:#f6f1e3;
        overflow-wrap:anywhere

    }

    .tk-facts {

        display:grid;
        grid-template-columns:repeat(2,minmax(0,1fr));
        gap:14px

    }

    .tk-fact {

        padding:18px 20px;
        min-height:116px;
        display:flex;
        flex-direction:column;
        gap:8px;
        transition:transform .3s,border-color .3s

    }

    .tk-fact:hover {

        transform:translateY(-3px);
        border-color:rgba(201,168,76,.4)

    }

    .tk-fact b {

        font:700 21px/1.2 'Cormorant Garamond',serif;
        color:#f6f1e3;
        overflow-wrap:anywhere

    }

    .tk-fact span {

        font-size:12px;
        color:var(--dim)

    }

    .tk-fact .st-row {

        flex-wrap:nowrap

    }

    .tk-detail {

        padding:24px;
        display:flex;
        flex-direction:column;
        gap:14px

    }

    .tk-detail h3 {

        font-size:20px

    }

    .tk-detail p {

        margin:0;
        font-size:13.5px;
        line-height:1.7;
        color:#c9c9b5;
        overflow-wrap:anywhere

    }

    .tk-when {

        font-size:12.5px;
        color:var(--dim)

    }

    .tk-act {

        padding-top:14px;
        border-top:1px solid rgba(255,255,255,.08)

    }

    .tk-kpis {

        display:flex;
        flex-direction:column;
        gap:12px

    }

    .tk-kpi {

        display:grid;
        grid-template-columns:1fr auto;
        align-items:center;
        gap:4px 16px;
        padding:20px 24px;
        transition:transform .3s,border-color .3s

    }

    .tk-kpi:hover {

        transform:translateY(-3px);
        border-color:var(--c)

    }

    .tk-kpi small {

        font-size:12px;
        color:var(--dim);
        grid-column:1

    }

    .tk-kpi b {

        grid-column:2;
        grid-row:1/3;
        font:700 clamp(34px,3vw,46px)/1 'Cormorant Garamond',serif;
        color:var(--c);
        font-variant-numeric:lining-nums

    }

    .tk-kpi u {

        grid-column:1/-1;
        margin-top:10px;
        height:4px;
        border-radius:9px;
        background:rgba(255,255,255,.08);
        position:relative;
        overflow:hidden

    }

    .tk-kpi u::after {

        content:'';
        position:absolute;
        inset:0 auto 0 0;
        width:var(--p);
        background:var(--c);
        border-radius:9px;
        transition:width .8s cubic-bezier(.22,1,.36,1)

    }

    .tk-open {

        padding:24px

    }

    .tk-open header {

        display:flex;
        justify-content:space-between;
        align-items:center;
        margin-bottom:16px

    }

    .tk-list {

        display:flex;
        flex-direction:column;
        gap:8px;
        max-height:540px;
        overflow-y:auto;
        padding-right:4px

    }

    .st .tk-row {

        display:grid;
        grid-template-columns:4px minmax(0,1fr) auto;
        align-items:center;
        gap:14px;
        width:100%;
        padding:14px 16px;
        text-align:left;
        color:inherit;
        font:inherit;
        border:1px solid rgba(255,255,255,.08);
        border-radius:14px;
        background:rgba(255,255,255,.03);
        transition:transform .25s,background .25s,border-color .25s

    }

    .st .tk-row:hover {

        transform:translateX(4px);
        border-color:rgba(201,168,76,.45);
        filter:none

    }

    .st .tk-row.on {

        background:rgba(201,168,76,.13);
        border-color:var(--gold)

    }

    .tk-row .pr {

        align-self:stretch;
        border-radius:4px;
        background:#86bdfa

    }

    .tk-row .pr.urgent {

        background:#f08a8a

    }

    .tk-row .pr.high {

        background:#efb05c

    }

    .tk-row .pr.low {

        background:#77775f

    }

    .tk-row b {

        display:block;
        font-weight:500;
        overflow-wrap:anywhere

    }

    .tk-row small {

        display:block;
        margin-top:2px;
        color:var(--dim)

    }

    .st-chip.gold {

        color:var(--gold);
        background:rgba(201,168,76,.12)

    }

    .st-chip.rider {

        color:#6fe0cf;
        background:rgba(45,190,170,.14);
        border-color:rgba(45,190,170,.4)

    }

    @container (max-width:980px) {

        .tk {

            grid-template-columns:minmax(0,1fr)

        }

        .tk-l {

            position:static

        }

    }

    @container (max-width:560px) {

        .tk-profile {

            flex-direction:column;
            align-items:flex-start;
            padding:22px

        }

        .tk-facts {

            grid-template-columns:minmax(0,1fr)

        }

        .st .tk-row {

            grid-template-columns:4px minmax(0,1fr)

        }

        .tk-row .st-row {

            grid-column:2

        }

        .tk-kpi {

            padding:16px 18px

        }

    }

    /* ── Fixed, centered info boxes + assign modal ── */

    .tk-fact {

        align-items:center;
        justify-content:center;
        text-align:center;
        height:132px;
        min-height:0;
        padding:16px;
        gap:6px

    }

    .tk-fact b {

        display:-webkit-box;
        -webkit-line-clamp:2;
        -webkit-box-orient:vertical;
        overflow:hidden

    }

    .tk-fact .st-row {

        justify-content:center

    }

    .tk-fact .st-row b {

        -webkit-line-clamp:1

    }

    .st .tk-assign {

        cursor:pointer;
        color:inherit;
        font:inherit;
        width:100%;
        border:1px solid rgba(201,168,76,.45);
        background:rgba(201,168,76,.10);
        border-radius:18px

    }

    .st .tk-assign svg {

        color:var(--gold);
        transition:transform .35s cubic-bezier(.22,1,.36,1)

    }

    .st .tk-assign:hover {

        filter:none;
        transform:translateY(-3px);
        border-color:var(--gold);
        background:rgba(201,168,76,.18)

    }

    .st .tk-assign:hover svg {

        transform:rotate(90deg) scale(1.1)

    }

    .st .tk-assign b {

        color:var(--gold)

    }

    .st .tk-mini {

        min-height:34px;
        padding:0 14px;
        border:1px solid rgba(201,168,76,.5);
        background:rgba(201,168,76,.12);
        color:var(--gold);
        font:600 12px 'Jost',sans-serif;
        border-radius:99px

    }

    .st.tk-modal {

        position:fixed;
        inset:0;
        z-index:500;
        width:auto;
        max-width:none;
        container-type:normal;
        display:grid;
        place-items:center;
        padding:20px;
        gap:0;
        background:rgba(6,7,6,.62);
        -webkit-backdrop-filter:blur(10px);
        backdrop-filter:blur(10px);
        opacity:0;
        visibility:hidden;
        transition:opacity .3s,visibility 0s linear .3s

    }

    .st.tk-modal.show {

        opacity:1;
        visibility:visible;
        transition:opacity .3s

    }

    .tk-sheet {

        width:min(880px,100%);
        max-height:calc(100vh - 40px);
        max-height:calc(100dvh - 40px);
        overflow-y:auto;
        padding:30px;
        border-radius:26px;
        background:rgba(24,26,22,.94);
        border:1px solid rgba(255,255,255,.12);
        box-shadow:0 40px 90px rgba(0,0,0,.6),inset 0 1px 0 rgba(255,255,255,.08);
        transform:translateY(26px) scale(.97);
        transition:transform .5s cubic-bezier(.22,1,.36,1)

    }

    .tk-modal.show .tk-sheet {

        transform:none

    }

    .tk-sheet header {

        display:flex;
        justify-content:space-between;
        align-items:flex-start;
        gap:16px;
        margin-bottom:24px;
        padding-bottom:20px;
        border-bottom:1px solid rgba(255,255,255,.09)

    }

    .tk-sheet header small {

        font-size:10.5px;
        letter-spacing:.16em;
        text-transform:uppercase;
        color:var(--gold)

    }

    .tk-sheet h2 {

        margin:6px 0 4px;
        font:700 30px/1.1 'Cormorant Garamond',serif;
        color:#f6f1e3

    }

    .tk-sheet header p {

        margin:0;
        font-size:13px;
        color:var(--dim)

    }

    .st .tk-x {

        flex:none;
        width:40px;
        height:40px;
        display:grid;
        place-items:center;
        border:1px solid rgba(255,255,255,.12);
        border-radius:50%;
        background:transparent;
        color:var(--dim)

    }

    .st .tk-x:hover {

        color:#f6f1e3;
        border-color:var(--gold);
        filter:none

    }

    body.tk-lock {

        overflow:hidden

    }

    @media(max-width:700px) {

        .tk-sheet {

            padding:20px

        }

        .tk-sheet h2 {

            font-size:25px

        }

        .st-panel form {

            grid-template-columns:1fr

        }

    }

    @media(prefers-reduced-motion:reduce) {

        .tk-sheet,.st.tk-modal {

            transition:none

        }

    }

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

        $ROLE = ['owner' => 'Owner', 'super_admin' => 'Super Admin', 'admin' => 'Admin', 'manager' => 'Manager', 'staff' => 'Staff', 'rider' => 'Delivery Rider', 'delivery_rider' => 'Delivery Rider'];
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
                    foreach ([$r['full_name'], $r['username']] as $k) if ($k) $who['name'][mb_strtolower($k)] ??= $r;
                }
                break;
            } catch (Throwable $x) {}
        }
        try {
            foreach (all('SELECT username, role, profile_photo FROM admins') as $r)
                $who['name'][mb_strtolower($r['username'])] ??= ['full_name' => $r['username'], 'role' => $r['role'], 'profile_photo' => $r['profile_photo']];
        } catch (Throwable $x) {}

        $person = function ($name, $id = null) use ($who) {
            $r = $id !== null ? ($who['id'][$id] ?? null) : null;
            $r = $r ?: ($who['name'][mb_strtolower((string)$name)] ?? null);
            return ['name' => $name ?: ($r['full_name'] ?? '—'), 'role' => $r['role'] ?? '', 'photo' => $r['profile_photo'] ?? ''];
        };
        $face = fn(array $pp, string $size = '') => '<span class="tk-face ' . $size . '"><b>' . e(mb_strtoupper(mb_substr((string)$pp['name'], 0, 1))) . '</b>'
            . ($pp['photo'] ? '<img src="' . e($pp['photo']) . '" alt="" loading="lazy" onerror="this.remove()">' : '') . '</span>';

        $open = all("$base AND t.status <> 'completed' ORDER BY CASE t.priority WHEN 'urgent' THEN 1 WHEN 'high' THEN 2 WHEN 'normal' THEN 3 ELSE 4 END, t.due_at IS NULL, t.due_at LIMIT 200", $p);
        $cols = ['pending' => 0, 'ongoing' => 0];
        $overdue = 0;

        foreach ($open as $t) {
            $cols[$t['status']]++;
            if ($t['due_at'] && strtotime($t['due_at']) < time()) $overdue++;
        }

        $total = max(1, count($open));
        $me = $person($ME['name'] ?? '');
        $myRole = $me['role'] ?: ($ME['global'] ? 'owner' : ($ME['manager'] ? 'manager' : 'staff'));
        $mine = count(array_filter($open, fn($t) => is_me($t['employee_id'])));
        $doneToday = 0;
        try { $doneToday = (int)(one("SELECT COUNT(*) AS c FROM ft_tasks WHERE status = 'completed' AND DATE(completed_at) = CURDATE()")['c'] ?? 0); } catch (Throwable $x) {}

        $modalHtml = '';

        if ($ME['manager']) {
            $checks = '<fieldset class="wide"><legend>Assign to (pick one or a whole team)</legend><div class="checks">';
            foreach (staff_list() as $s)
                $checks .= '<label class="check"><input type="checkbox" name="employees[]" value="' . (int)$s['id'] . '"' . ($s['admin_id'] ? '' : ' disabled') . '>' . e(person_label($s)) . '</label>';
            $checks .= '</div></fieldset>';

            $formHtml = form('create', field('Task title', 'title', 'text', 'required maxlength="150"') . select('Priority', 'priority', $PRIORITY, 'normal')
                . field('Deadline', 'deadline', 'datetime-local', '') . $checks . field('Details', 'details', 'textarea', ''), 'Assign task');

            $modalHtml = '<div class="st tk-modal" id="tkModal" aria-hidden="true"><div class="tk-sheet st-panel" role="dialog" aria-modal="true" aria-labelledby="tkModalTitle">'
                . '<header><div><small>New assignment</small><h2 id="tkModalTitle">Assign a task</h2><p>Pick who it is for, set a priority and a deadline.</p></div>'
                . '<button type="button" class="tk-x" data-close aria-label="Close"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 6l12 12M18 6 6 18"/></svg></button></header>'
                . $formHtml . '</div></div>';
        }

        echo '<div class="tk"><div class="tk-l">';

        /* ── Kaliwa: profile ng nag-assign + detalye ng napiling task ── */
        foreach ($open as $n => $t) {
            $by = $person($t['created_by'] ?? '');
            $to = $person($t['full_name'] ?? '', $t['employee_id']);
            $late = $t['due_at'] && strtotime($t['due_at']) < time();
            $act = '';

            if (is_me($t['employee_id']) || $handles($t['branch'])) {
                $act = $t['status'] === 'pending' ? btn('start', ['id' => $t['id']], 'Start') : '';
                $act .= drop('Finish', form('complete', field('Completion remarks', 'remarks', 'textarea'), 'Submit report', ['id' => $t['id']]), 'primary');
            }
            if ($handles($t['branch'])) $act .= btn('delete', ['id' => $t['id']], 'Delete', 'danger', 'Delete this task?');

            echo '<section class="tk-sp" data-sp="' . (int)$t['id'] . '"' . ($n ? ' hidden' : '') . '>'
                . '<article class="tk-glass tk-profile">' . $face($by) . '<div><small>Assigned by</small><h2>' . e($by['name']) . '</h2><div class="st-row">' . $roleChip($by['role'] ?: 'manager') . ($t['branch'] ? $chip(ucfirst($t['branch'])) : '') . '</div></div></article>'
                . '<div class="tk-facts">'
                . '<div class="tk-glass tk-fact"><small>Role as</small><b>' . e($roleName($by['role'] ?: 'manager')) . '</b><span>Task assigner</span></div>'
                . '<div class="tk-glass tk-fact"><small>Assigned to</small><div class="st-row">' . $face($to, 'sm') . '<b>' . e($to['name']) . '</b></div></div>'
                . '<div class="tk-glass tk-fact"><small>Assignee role</small><b>' . e($roleName($to['role'])) . '</b><span>' . $roleChip($to['role']) . '</span></div>'
                . '<div class="tk-glass tk-fact"><small>Task assigned</small><b>' . e($t['title']) . '</b><span>' . $chip($PRIORITY[$t['priority']], $prioTone[$t['priority']]) . '</span></div>'
                . '</div>'
                . '<article class="tk-glass tk-detail"><h3>Task details' . $chip($STATUS[$t['status']], $t['status'] === 'ongoing' ? 'info' : 'warn') . '</h3>'
                . '<p>' . ($t['details'] ? nl2br(e($t['details'])) : 'No additional details.') . '</p>'
                . '<div class="st-row"><span class="tk-when">Deadline: ' . e(dt($t['due_at'])) . '</span>' . ($late ? $chip('Overdue', 'bad') : '') . '</div>'
                . ($act ? '<div class="st-row tk-act">' . $act . '</div>' : '') . '</article></section>';
        }

        if (!$open)
            echo '<section class="tk-sp"><article class="tk-glass tk-profile">' . $face($me) . '<div><small>Signed in as</small><h2>' . e($me['name'] ?: 'You') . '</h2><div class="st-row">' . $roleChip($myRole) . '</div></div></article>'
                . '<div class="tk-facts"><div class="tk-glass tk-fact"><small>Role as</small><b>' . e($roleName($myRole)) . '</b><span>Signed-in account</span></div>'
                . '<div class="tk-glass tk-fact"><small>Completed today</small><b>' . $doneToday . '</b><span>Across all branches</span></div>'
                . '<div class="tk-glass tk-fact"><small>Assigned to me</small><b>' . $mine . '</b><span>Open tasks</span></div>'
                . ($modalHtml
                    ? '<button type="button" class="tk-glass tk-fact tk-assign" data-open="tkModal"><svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg><b>Assign a task</b><span>Give work to your team</span></button>'
                    : '<div class="tk-glass tk-fact"><small>Branch</small><b>' . e(ucfirst($ME['emp']['branch'] ?? '') ?: 'All') . '</b><span>Your assignment</span></div>') . '</div>'
                . '<article class="tk-glass tk-detail"><h3>All clear</h3><p>No open tasks right now. Assigned tasks will show up here with the assigner and assignee profiles.</p></article></section>';

        echo '</div><div class="tk-r"><div class="tk-kpis">';

        foreach ([['Pending', $cols['pending'], '#efb05c'], ['Ongoing', $cols['ongoing'], '#c9a84c'], ['Overdue', $overdue, '#f08a8a']] as [$label, $n, $color])
            echo '<div class="tk-glass tk-kpi" style="--c:' . $color . ';--p:' . round($n / $total * 100) . '%"><span>' . $label . '</span><small>' . round($n / $total * 100) . '% of open tasks</small><b>' . (int)$n . '</b><u></u></div>';

        echo '</div>';

        echo '<section class="tk-glass tk-open"><header><h3>Open tasks</h3><span class="st-row">' . $chip((string)count($open), 'warn') . ($modalHtml ? '<button type="button" class="tk-mini" data-open="tkModal">+ Assign</button>' : '') . '</span>' . '</header><div class="tk-list">';
        if (!$open) echo '<div class="empty">No open tasks.</div>';

        foreach ($open as $n => $t) {
            $late = $t['due_at'] && strtotime($t['due_at']) < time();
            echo '<button type="button" class="tk-row' . ($n ? '' : ' on') . '" data-pick="' . (int)$t['id'] . '"><i class="pr ' . e($t['priority']) . '"></i>'
                . '<span><b>' . e($t['title']) . '</b><small>' . e($t['full_name'] ?? 'Removed employee') . ' · ' . e(dt($t['due_at'])) . '</small></span>'
                . '<span class="st-row">' . ($late ? $chip('Overdue', 'bad') : '') . $chip($STATUS[$t['status']], $t['status'] === 'ongoing' ? 'info' : 'warn') . '</span></button>';
        }

        echo '</div></section></div></div>';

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
    echo $modalHtml ?? '';
?>
<script>
document.querySelectorAll('.st details').forEach(box => {
    if (box.closest('.st-card, .tk-detail')) return;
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

document.querySelectorAll('.tk-row').forEach(row => row.addEventListener('click', () => {
    let target = null;
    document.querySelectorAll('.tk-row').forEach(r => r.classList.toggle('on', r === row));
    document.querySelectorAll('.tk-sp').forEach(sp => {
        const on = sp.dataset.sp === row.dataset.pick;
        sp.hidden = !on;
        if (on) target = sp;
    });
    if (target && innerWidth < 1000) target.scrollIntoView({ behavior: 'smooth', block: 'start' });
}));

(() => {
    const modal = document.getElementById('tkModal');
    if (!modal) return;
    let opener = null;
    const close = () => {
        modal.classList.remove('show');
        modal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('tk-lock');
        if (opener) opener.focus();
    };
    document.querySelectorAll('[data-open="tkModal"]').forEach(b => b.addEventListener('click', () => {
        opener = b;
        modal.classList.add('show');
        modal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('tk-lock');
        setTimeout(() => modal.querySelector('input[name="title"]')?.focus(), 150);
    }));
    modal.addEventListener('click', e => { if (e.target === modal || e.target.closest('[data-close]')) close(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && modal.classList.contains('show')) close(); });
})();
</script>
<?php
    layout_end();