<?php

    // Load the core feature functions, database connections, and shared utilities.
    require_once __DIR__ . '/feat-core.php';

    // Define the available announcement categories and their display labels.
    $KIND = ['announcement' => 'Company update', 'reminder' => 'Reminder', 'policy' => 'Policy update'];

/**
 * Determines which announcements are visible to the currently logged-in employee.
 * Includes announcements assigned to the employee's branches and those intended for everyone.
 */
    function visible_scope(): array {

        // Get all branches assigned to the current user.
        $b = array_keys(my_branches());

        // Include announcements published for all branches.
        $b[] = 'all';

        // Return the SQL condition and its corresponding parameter values.
        return ['a.branch IN (' . implode(',', array_fill(0, count($b), '?')) . ')', $b];

    }



    /**
     * Retrieves an announcement by its ID while checking whether it belongs
     * to a branch accessible to the current employee.
     *
     * Throws an error if the announcement does not exist or is not accessible.
     */
    if (!function_exists('announcement_or_fail')) {
    function announcement_or_fail(int $id): array {
        
        // Get the visibility condition and its parameters.
        [$w, $p] = visible_scope();

        // Retrieve the announcement using its ID and branch visibility restrictions.
        $a = one(
            
        " SELECT a.* FROM ft_announcements a 
        WHERE a.id = ? 
        AND $w", array_merge([$id], $p)
        
        );

        // Stop execution if the requested announcement cannot be found.
        if (!$a) 
            
            throw new UserError('Announcement not found.');
        
        // Return the retrieved announcement record.
        return $a;
    
    }
    }

    /**
     * Records an employee's announcement activity.
     * Can mark an announcement as viewed or acknowledged.
     */
    function mark(int $aid, bool $ack): void {

        // Verify that the current account is connected to an employee record.
        if (!my_emp_id()) 
            
            throw new UserError('Your account is not linked to an employee record.');
        
        // Check whether an acknowledgment record already exists for this employee.
        $row = one(
            
            'SELECT * FROM ft_acks 
            WHERE announcement_id = ? 
            AND employee_id = ?', [$aid, my_emp_id()]
            
        );

        // Create a new acknowledgment record if one does not already exist.
        if (!$row) run(
            
            'INSERT INTO ft_acks (announcement_id, employee_id, viewed_at) 
             VALUES (?, ?, NOW())', [$aid, my_emp_id()]
             
        );

        // If acknowledgment is requested, record its timestamp.
        // Existing acknowledgment timestamps are not overwritten.
        if ($ack) run(
            
            'UPDATE ft_acks 
            SET ack_at = NOW() 
            WHERE announcement_id = ? 
            AND employee_id = ? 
            AND ack_at IS NULL', [$aid, my_emp_id()]
            
        );

    }

    /**
     * Handles the available announcement and notification actions.
     * Each action performs a specific operation based on the submitted request.
     */
    handle([

        // PUBLISH ANNOUNCEMENT
        // Allows authorized global administrators to publish announcements.
        'post' => function () use ($KIND, $ME) {
            
            // Verify that the current user has global administrator permissions.
            require_global();

            // Retrieve the selected audience or branch from the submitted form.
            $branch = in_str('audience', 20);
            
            // Validate the selected branch unless the announcement is for everyone.
            if ($branch !== 'all') 
                
                check_branch($branch);
            
                // Retrieve and validate the announcement information.
                $title = in_str('title'); $kind = in_choice('type', $KIND); $body = in_str('message', 5000);

                // Execute the database operations inside a transaction.
                // This helps keep related database changes consistent.
                tx(function () use ($branch, $title, $kind, $body, $ME, $KIND) {

                    // Insert the new announcement into the database.
                    insert('ft_announcements', [
                        
                        'branch' => $branch, 
                        'kind' => $kind, 
                        'title' => $title, 
                        'body' => $body, 
                        'posted_by' => $ME['name']
                        
                    ]
                    
                    );

                    // Retrieve the employees who should receive the announcement.
                    // If the audience is "all", include employees from every branch.
                    $people = $branch === 'all' ? all(
                        
                        'SELECT id FROM ft_people 
                        WHERE admin_id IS NOT NULL') : all(
                            
                            'SELECT id FROM ft_people 
                            WHERE admin_id IS NOT NULL AND branch = ?', [$branch]
                            
                        );
                        
                    // Send notifications to the intended employees.
                    // Exclude IDs belonging to the currently logged-in administrator.
                    notify(array_diff(array_column($people, 'id'), $ME['ids']), $KIND[$kind] . ": $title", 'admin-announcements.php');

                }
                
                );

                // Return a confirmation message after publishing.
                return 'Published and employees notified.';

        },

        // MARK ANNOUNCEMENT AS VIEWED
        // Records that the employee has opened or viewed a particular announcement.
            'view' => function () { 
                
                // Retrieve the announcement using the submitted ID.
                $a = announcement_or_fail(in_int('id')); 

                // Save the employee's viewed timestamp without acknowledging it.
                mark((int)$a['id'], false); 
                
                // Return a confirmation message.
                return 'Marked as read.'; 
                
            },

        // ACKNOWLEDGE ANNOUNCEMENT
        // Records that the employee has confirmed or acknowledged the announcement.
            'ack' => function () { 
                
                // Retrieve and validate the selected announcement.
                $a = announcement_or_fail(in_int('id')); 

                // Save the viewed timestamp and acknowledgment timestamp.
                mark((int)$a['id'], true); 
                
                // Return a confirmation message.
                return 'Acknowledged. Salamat!'; 
                
            },
            
        // DELETE ANNOUNCEMENT
        // Allows global administrators to remove an announcement.
            'delete' => function () {

                // Verify global administrator permissions.
                require_global();

                // Retrieve the announcement and confirm that it is accessible.
                $a = announcement_or_fail(in_int('id'));

                // Remove all acknowledgment records associated with the announcement.
                run('DELETE FROM ft_acks WHERE announcement_id = ?', [(int)$a['id']]);

                // Delete the announcement itself from the database.
                run('DELETE FROM ft_announcements WHERE id = ?', [(int)$a['id']]);

                // Return a confirmation message.
                return 'Announcement deleted.';

            },

        // MARK ALL NOTIFICATIONS AS READ
        // Updates all unread notifications belonging to the current employee.
            'read_all' => function () {

                // Get the SQL condition and parameters for the current employee.
                [$w, $p] = mine('employee_id');

                // Update all matching unread notifications with the current timestamp.
                run("UPDATE ft_notifications SET read_at = NOW() 
                     WHERE read_at IS NULL AND $w", $p);

                // Return a confirmation message.
                return 'Notifications marked as read.';
            
            },
    ]
    
    );

    // Retrieve the selected tab.
    // Default to the announcements tab when no valid tab is specified.
    $tab = get_choice('tab', ['news' => 1, 'notifications' => 1], 'news');
    $news = $tab === 'news';

    // Retrieve the employee-specific notification filter.
    [$nw, $np] = mine('employee_id');

    // Count the number of unread notifications for the current employee.
    $unread = (int)val(

        "SELECT COUNT(*) FROM ft_notifications
         WHERE read_at IS NULL AND $nw", $np);

    $list = [];
    $notes = [];
    $toRead = 0;
    $toAck = 0;

    // Announcements marked as "all" are visible to everyone.
    $mineAudience = fn(string $b) => $b === 'all' || isset(my_branches()[$b]);

    if ($news) {

        // Retrieve the latest 50 announcements with the current employee's timestamps.
        $list = all(

            "SELECT a.*, k.viewed_at, k.ack_at FROM ft_announcements a
            LEFT JOIN ft_acks k
            ON k.announcement_id = a.id
            AND k.employee_id = ?
            ORDER BY a.id
            DESC LIMIT 50", [my_emp_id()]

        );

        $people = $list ? all('SELECT * FROM ft_people ORDER BY full_name') : [];

        foreach ($list as &$a) {

            // Exclude owners, the publisher, and employees outside the branch audience.
            $audience = array_values(array_filter($people, fn($s) => $s['admin_id'] && $s['role'] !== 'owner' && $s['full_name'] !== $a['posted_by'] && ($a['branch'] === 'all' || $s['branch'] === $a['branch'])));

            $acks = array_column(all('SELECT * FROM ft_acks WHERE announcement_id = ?', [(int)$a['id']]), null, 'employee_id');

            $a['audience'] = $audience;
            $a['acks'] = $acks;
            $a['done'] = count(array_filter($audience, fn($s) => !empty($acks[$s['id']]['ack_at'])));
            $a['mine'] = my_emp_id() && $mineAudience($a['branch']);
            $a['unread'] = $a['mine'] && !$a['viewed_at'] && !$a['ack_at'];
            $a['waiting'] = $a['mine'] && !$a['ack_at'];
            $a['where'] = $a['branch'] === 'all' ? 'All branches' : (BRANCHES[$a['branch']] ?? $a['branch']);

            $toRead += $a['unread'] ? 1 : 0;
            $toAck += $a['waiting'] ? 1 : 0;

        }

        unset($a);

    } else

        // Retrieve the latest 60 notifications belonging to the current employee.
        $notes = all("SELECT * FROM ft_notifications WHERE $nw ORDER BY id DESC LIMIT 60", $np);

    // Initialize the page layout with its title.
    layout_start('Announcements');

?>
<style>

    /* ══════════════════════════════════════════════════════════════════════
       ANNOUNCEMENTS — "bulletin": magazine na mosaic, pagbasa sa modal.
       Glass at solid na kulay lang, walang gradient.
       ══════════════════════════════════════════════════════════════════════ */
    .an,.an-veil {
        --ink:#f0ead8;
        --mut:#a6a390;
        --au:#c9a84c;
        --au2:#e0c377;
        --ok:#7cbc64;
        --wn:#e0952f;
        --bad:#e86a6a;
        --inf:#6fa8d6;
        --ln:rgba(255,255,255,.13);
        --ln2:rgba(255,255,255,.08);
        --ease:cubic-bezier(.22,1,.36,1);
        font-family:'Jost',sans-serif;
        color:var(--ink);
        text-align:left
    }

    .an {
        position:relative;
        isolation:isolate;
        display:flex;
        flex-direction:column;
        gap:16px;
        width:100%;
        max-width:1180px;
        margin:0 auto
    }

    .an *,.an *::before,.an *::after,.an-veil,.an-veil * { box-sizing:border-box }
    .an [hidden],.an-veil[hidden],.an-veil [hidden] { display:none !important }

    .an::before,.an::after {
        content:'';
        position:absolute;
        z-index:-1;
        width:340px;
        height:340px;
        border-radius:50%;
        filter:blur(100px);
        pointer-events:none
    }

    .an::before { top:90px; left:0; background:rgba(201,168,76,.2) }
    .an::after { bottom:0; right:0; background:rgba(111,168,214,.12) }

    .an-glass {
        background:rgba(255,255,255,.052);
        border:1px solid var(--ln);
        border-radius:24px;
        box-shadow:0 24px 60px rgba(0,0,0,.34),inset 0 1px 0 rgba(255,255,255,.14);
        -webkit-backdrop-filter:blur(28px) saturate(170%);
        backdrop-filter:blur(28px) saturate(170%)
    }

    .t-announcement { --c:var(--inf) }
    .t-reminder { --c:var(--au) }
    .t-policy { --c:var(--wn) }

    /* lahat ng button, pati ang galing sa btn() at form() helper */
    .an .b,.an-veil .b,.an .btn,.an-veil .btn {
        display:inline-flex !important;
        align-items:center;
        justify-content:center;
        gap:8px;
        width:auto !important;
        min-height:38px;
        margin:0 !important;
        padding:0 18px !important;
        border-radius:12px !important;
        border:1px solid var(--ln) !important;
        background:rgba(255,255,255,.05) !important;
        color:var(--ink) !important;
        font:500 12.5px 'Jost',sans-serif !important;
        letter-spacing:.02em !important;
        text-transform:none !important;
        text-decoration:none;
        white-space:nowrap;
        cursor:pointer
    }

    .an .b:hover,.an-veil .b:hover,.an .btn:hover,.an-veil .btn:hover { border-color:rgba(201,168,76,.6) !important; background:rgba(201,168,76,.15) !important }
    .an .b.au,.an .btn.primary,.an-veil .btn.primary { background:var(--au) !important; border-color:var(--au) !important; color:#17130a !important; font-weight:600 !important }
    .an-veil .btn.danger { border-color:rgba(232,106,106,.5) !important; color:var(--bad) !important; background:rgba(232,106,106,.1) !important }

    .an :focus-visible,.an-veil :focus-visible { outline:2px solid var(--au) !important; outline-offset:2px }

    /* ── Masthead ── */
    .an-top { display:flex; flex-direction:column; gap:12px; padding:16px 20px }
    .an-line { display:flex; align-items:center; flex-wrap:wrap; gap:10px }
    .an-top h2 { margin:0 auto 0 0; font:700 32px/1.1 'Cormorant Garamond',serif; color:var(--ink) }
    .an-top h2 small { display:block; margin-top:2px; font:400 12px 'Jost',sans-serif; color:var(--mut) }

    .an-seg { display:inline-flex; flex-wrap:wrap; gap:3px; padding:4px; border-radius:15px; border:1px solid var(--ln2); background:rgba(0,0,0,.24) }
    .an .an-seg a,.an .an-seg button { display:inline-flex; align-items:center; gap:7px; height:30px; margin:0; padding:0 13px; border:1px solid transparent; border-radius:11px; background:none; color:var(--mut); font:500 12px 'Jost',sans-serif; text-transform:none; text-decoration:none; white-space:nowrap; cursor:pointer }
    .an .an-seg .on { background:rgba(201,168,76,.2); border-color:rgba(201,168,76,.5); color:var(--au2) }
    .an-pill { display:inline-block; min-width:20px; padding:0 6px; border-radius:20px; background:var(--bad); color:#1a0b0b; font-size:11px; font-weight:600; line-height:18px; text-align:center }

    .an input[type=search] { flex:1 1 200px; min-width:0; width:auto; height:40px; margin:0; padding:0 14px; border-radius:13px; border:1px solid var(--ln); background:rgba(0,0,0,.26); color:var(--ink); font:400 12.5px 'Jost',sans-serif; color-scheme:dark }

    /* ── Mosaic ── */
    .an-body { min-height:440px }
    .an-mosaic { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); grid-auto-rows:minmax(212px,1fr); gap:14px }

    .an .an-card {
        display:flex;
        flex-direction:column;
        gap:8px;
        min-width:0;
        min-height:0;
        overflow:hidden;
        margin:0;
        padding:16px 18px;
        border-radius:22px;
        border:1px solid var(--ln);
        border-top:3px solid var(--c);
        text-align:left;
        text-transform:none;
        color:var(--ink);
        font-family:'Jost',sans-serif;
        cursor:pointer;
        transition:transform .3s var(--ease),background .2s
    }

    .an .an-card:hover { transform:translateY(-4px); background:rgba(255,255,255,.09) }
    .an .an-card.lead { grid-column:span 2; grid-row:span 2; padding:26px 28px; gap:12px }

    .an-row { display:flex; align-items:center; justify-content:space-between; gap:10px }
    .an-kind { font-size:10px; font-weight:600; letter-spacing:.14em; text-transform:uppercase; color:var(--c); white-space:nowrap; min-width:0; overflow:hidden; text-overflow:ellipsis }
    .an-flag { padding:2px 9px; border-radius:20px; border:1px solid currentColor; font-size:10px; font-weight:600; white-space:nowrap }
    .an-flag.new { color:var(--bad) }
    .an-flag.wait { color:var(--au2) }
    .an-flag.ok { color:var(--ok) }

    .an-title { display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; flex:none; font:700 21px/1.2 'Cormorant Garamond',serif; overflow-wrap:anywhere }
    .lead .an-title { -webkit-line-clamp:3; font-size:36px; line-height:1.12 }
    .an-text { flex:none; overflow:hidden; display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; font-size:12.5px; line-height:1.6; color:#cfcab6; overflow-wrap:anywhere }
    .lead .an-text { -webkit-line-clamp:9; font-size:14px; line-height:1.75; white-space:pre-line }
    .an-by { margin-top:auto; font-size:11px; color:var(--mut) }
    .an-track { display:flex; align-items:center; gap:10px; font-size:11px; color:var(--mut) }
    .an-bar { flex:1; height:5px; overflow:hidden; border-radius:4px; background:rgba(255,255,255,.1) }
    .an-bar i { display:block; height:100%; background:var(--ok) }

    .an-empty { display:flex; flex-direction:column; align-items:center; justify-content:center; gap:8px; min-height:340px; padding:30px; text-align:center; font-size:13px; color:var(--mut) }
    .an-empty b { font:700 28px 'Cormorant Garamond',serif; color:var(--ink) }

    /* ── Notifications ── */
    .an-inbox { display:flex; flex-direction:column; overflow:hidden }
    .an-inhd { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px; padding:14px 20px; border-bottom:1px solid var(--ln2) }
    .an-scroll { flex:1; min-height:0; overflow-y:auto; scrollbar-width:thin; scrollbar-color:rgba(201,168,76,.35) transparent }
    .an-day { position:sticky; top:0; z-index:1; padding:8px 22px; font-size:10.5px; letter-spacing:.15em; text-transform:uppercase; color:var(--au2); background:rgba(23,22,17,.95); border-bottom:1px solid var(--ln2) }
    .an-note { display:grid; grid-template-columns:10px minmax(0,1fr) auto; align-items:center; gap:14px; padding:13px 22px; border-bottom:1px solid var(--ln2) }
    .an-note i { width:10px; height:10px; border-radius:50%; border:1px solid var(--ln) }
    .an-note.new i { background:var(--au); border-color:var(--au); box-shadow:0 0 0 4px rgba(201,168,76,.18) }
    .an-note.new { background:rgba(201,168,76,.07) }
    .an-note p { margin:0; font-size:13.5px; overflow-wrap:anywhere }
    .an-note small { font-size:11px; color:var(--mut) }
    .an .an-note .b { min-height:32px }

    /* ── Fixed size: sakto sa espasyo sa ilalim ng topbar, sa loob nag-i-scroll ── */
    .an.fit .an-top { flex:none }
    .an.fit .an-body { flex:1; min-height:0 }
    .an.fit .an-mosaic { height:100%; overflow-y:auto; padding:4px 4px 2px; margin:-4px -4px -2px; width:calc(100% + 8px); scrollbar-width:thin; scrollbar-color:rgba(201,168,76,.35) transparent }
    .an.fit .an-inbox,.an.fit .an-body > .an-empty { height:100% }

    /* ── Modal ── */
    .an-veil { position:fixed; inset:0; z-index:3000; display:flex; align-items:center; justify-content:center; padding:18px; background:rgba(0,0,0,.62); -webkit-backdrop-filter:blur(9px); backdrop-filter:blur(9px) }
    .an-dlg { position:relative; width:min(980px,100%); height:min(620px,100%); display:flex; flex-direction:column; overflow:hidden; border-radius:26px; border:1px solid var(--ln); background:rgba(28,28,22,.94); box-shadow:0 30px 90px rgba(0,0,0,.65),inset 0 1px 0 rgba(255,255,255,.12) }
    .an-dlg.small { width:min(600px,100%); height:auto; max-height:100% }
    .an-veil .an-x { position:absolute; top:14px; right:14px; z-index:2; width:34px !important; min-height:34px; padding:0 !important }
    .an-dhd { padding:18px 64px 14px 26px; border-bottom:1px solid var(--ln2) }
    .an-dhd h3 { margin:4px 0 0; font:700 28px/1.15 'Cormorant Garamond',serif; color:var(--ink); overflow-wrap:anywhere }
    .an-dhd p { margin:4px 0 0; font-size:12px; color:var(--mut) }
    .an-two { flex:1; min-height:0; display:grid; grid-template-columns:minmax(0,1.25fr) minmax(0,1fr) }
    .an-read { display:flex; flex-direction:column; min-width:0; min-height:0 }
    .an-msg { flex:1; min-height:0; overflow-y:auto; margin:0; padding:22px 26px; font-size:14px; line-height:1.8; white-space:pre-wrap; overflow-wrap:anywhere; scrollbar-width:thin }
    .an-acts { display:flex; align-items:center; flex-wrap:wrap; gap:10px; padding:14px 26px; border-top:1px solid var(--ln2) }
    .an-veil .an-acts form { display:inline-flex !important; width:auto !important; margin:0 !important; padding:0 !important; background:none !important; border:0 !important }
    .an-acts > .an-del { margin-left:auto }
    .an-side { display:flex; flex-direction:column; min-width:0; min-height:0; border-left:1px solid var(--ln2); background:rgba(0,0,0,.16) }
    .an-sum { padding:18px 22px 12px; border-bottom:1px solid var(--ln2) }
    .an-sum b { font:700 34px/1 'Cormorant Garamond',serif; font-variant-numeric:lining-nums tabular-nums }
    .an-sum > span { font-size:12px; color:var(--mut) }
    .an-sum .an-bar { flex:none; height:7px; margin:10px 0 12px }
    .an-veil .an-filter { display:grid; grid-template-columns:repeat(3,1fr); gap:4px; padding:3px; border-radius:13px; border:1px solid var(--ln2); background:rgba(0,0,0,.24) }
    .an-veil .an-filter button { height:28px; margin:0; border:0; border-radius:10px; background:none; color:var(--mut); font:500 11.5px 'Jost',sans-serif; cursor:pointer }
    .an-veil .an-filter button[aria-pressed=true] { background:rgba(201,168,76,.22); color:var(--au2) }
    .an-people { flex:1; min-height:0; overflow-y:auto; margin:0; padding:4px 22px 14px; list-style:none; scrollbar-width:thin }
    .an-people li { display:grid; grid-template-columns:30px minmax(0,1fr) auto; align-items:center; gap:10px; padding:9px 0; border-bottom:1px solid var(--ln2); font-size:12.5px }
    .an-people i { display:grid; place-items:center; width:30px; height:30px; border-radius:10px; border:1px solid rgba(201,168,76,.45); color:var(--au2); font-style:normal; font-size:12px }
    .an-people small { display:block; font-size:10.5px; color:var(--mut) }
    .an-none { padding:24px 0; text-align:center; font-size:12.5px; color:var(--mut) }
    .an-pub { overflow-y:auto; min-height:0; padding:18px 26px 22px }

    /* mga form galing sa form() helper: form.grid > label.field > span + input */
    .an-veil form {
        display:grid !important;
        grid-template-columns:repeat(2,minmax(0,1fr)) !important;
        align-items:end !important;
        gap:12px !important;
        width:100% !important;
        max-width:none !important;
        margin:0 !important;
        padding:0 !important;
        background:none !important;
        border:0 !important;
        box-shadow:none !important
    }

    .an-veil form > * { min-width:0; max-width:none !important; margin:0 !important }
    .an-veil form input[type=hidden] { display:none !important }
    .an-veil form > :has(input[name=title]),.an-veil form > :has(textarea),.an-veil form > :has(input[type=file]),.an-veil form > :has(> button),.an-veil form > .btn { grid-column:1 / -1 }
    .an-veil form > .btn,.an-veil form > :has(> .btn) { justify-self:end }
    .an-veil form label,.an-veil form label > span { display:block; margin:0 0 5px; font-size:10.5px; font-weight:500; letter-spacing:.08em; text-transform:uppercase; color:var(--mut); text-align:left }
    .an-veil form label > span { margin-bottom:5px }

    .an-veil form input:not([type=hidden]),.an-veil form select,.an-veil form textarea {
        display:block;
        width:100% !important;
        height:40px;
        padding:0 12px !important;
        border-radius:12px !important;
        border:1px solid var(--ln) !important;
        background:rgba(0,0,0,.3) !important;
        color:var(--ink) !important;
        font:400 13px 'Jost',sans-serif !important;
        letter-spacing:0;
        text-transform:none;
        color-scheme:dark
    }

    .an-veil form textarea { height:92px; padding:10px 12px !important; resize:vertical }
    .an-veil form input[type=file] { height:auto; padding:8px !important; border-style:dashed !important }
    .an-veil form input[type=file]::file-selector-button { margin-right:10px; padding:6px 12px; border-radius:9px; border:1px solid var(--ln); background:rgba(201,168,76,.18); color:var(--au2); cursor:pointer }

    @media(max-width:1500px) {
        .an .an-card:not(.lead) .an-text { -webkit-line-clamp:1 }
        .an .an-card:not(.lead) { padding:14px 16px }
    }

    @media(max-width:1300px) {
        .an-mosaic { grid-template-columns:repeat(3,minmax(0,1fr)) }
    }

    @media(max-width:960px) {
        .an-mosaic { grid-template-columns:repeat(2,minmax(0,1fr)) }
    }

    @media(max-width:720px) {
        .an-mosaic { grid-template-columns:minmax(0,1fr) }
        .an .an-card.lead { grid-column:auto; grid-row:auto; padding:18px }
        .lead .an-title { font-size:28px }
        .an-dlg { height:100% }
        .an-dlg.small { height:auto }
        .an-two { display:block; overflow-y:auto }
        .an-msg,.an-people { overflow:visible; padding-left:18px; padding-right:18px }
        .an-acts { padding:14px 18px }
        .an-side { border-left:0; border-top:1px solid var(--ln2) }
        .an-veil form { grid-template-columns:minmax(0,1fr) !important }
        .an-note { grid-template-columns:10px minmax(0,1fr); padding:13px 16px }
        .an-note .b { grid-column:2; justify-self:start }
    }

    @media(prefers-reduced-motion:reduce) {
        .an * { transition:none !important }
    }

</style>

<div class="an" id="an">

    <section class="an-glass an-top">
        <div class="an-line">
            <h2>Bulletin<small><?php if ($news): ?><?= count($list) ?> announcement(s)<?= my_emp_id() ? ' · ' . $toRead . ' unread · ' . $toAck . ' awaiting your acknowledgment' : '' ?><?php else: ?><?= $unread ?> unread notification(s)<?php endif; ?></small></h2>
            <nav class="an-seg" aria-label="Sections">
                <a href="?tab=news" class="<?= $news ? 'on' : '' ?>">Announcements</a>
                <a href="?tab=notifications" class="<?= $news ? '' : 'on' ?>">My notifications<?php if ($unread): ?> <span class="an-pill"><?= $unread ?></span><?php endif; ?></a>
            </nav>
            <?php if ($news && $ME['global']): ?><button type="button" class="b au" data-open="new">+ Publish</button><?php endif; ?>
        </div>
        <?php if ($news && $list): ?>
            <div class="an-line">
                <input type="search" id="anFind" placeholder="Search announcements…" aria-label="Search announcements" autocomplete="off">
                <div class="an-seg" role="group" aria-label="Type">
                    <button type="button" class="on" data-kind="">All</button>
                    <?php foreach ($KIND as $k => $v): ?><button type="button" data-kind="<?= e($k) ?>"><?= e($v) ?></button><?php endforeach; ?>
                    <?php if (my_emp_id()): ?><button type="button" data-kind="waiting">To acknowledge</button><?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </section>

    <div class="an-body">

        <?php if ($news && !$list): ?>

            <div class="an-glass an-empty"><b>No announcements yet</b><?= $ME['global'] ? 'Publish the first one for your team.' : 'New posts will show up here.' ?></div>

        <?php elseif ($news): ?>

            <div class="an-mosaic" id="anGrid">
                <?php foreach ($list as $n => $a): $total = count($a['audience']); ?>
                    <button type="button" class="an-glass an-card t-<?= e($a['kind']) ?><?= $n === 0 ? ' lead' : '' ?>" data-open="<?= (int)$a['id'] ?>" data-type="<?= e($a['kind']) ?>" data-waiting="<?= $a['waiting'] ? 1 : 0 ?>" data-text="<?= e(mb_strtolower($a['title'] . ' ' . $a['body'] . ' ' . $a['posted_by'])) ?>">
                        <span class="an-row">
                            <span class="an-kind"><?= e($KIND[$a['kind']] ?? $a['kind']) ?> · <?= e($a['where']) ?></span>
                            <?php if ($a['unread']): ?><span class="an-flag new">Unread</span>
                            <?php elseif ($a['waiting']): ?><span class="an-flag wait">To acknowledge</span>
                            <?php elseif ($a['mine']): ?><span class="an-flag ok">✓ Done</span><?php endif; ?>
                        </span>
                        <span class="an-title"><?= e($a['title']) ?></span>
                        <span class="an-text"><?= e($a['body']) ?></span>
                        <span class="an-by"><?= e($a['posted_by'] . ' · ' . dt($a['created_at'])) ?></span>
                        <span class="an-track"><span class="an-bar"><i style="width:<?= $total ? round($a['done'] / $total * 100) : 0 ?>%"></i></span><?= $a['done'] ?>/<?= $total ?> acknowledged</span>
                    </button>
                <?php endforeach; ?>
                <div class="an-empty" id="anNone" style="grid-column:1/-1" hidden><b>No match</b>Try another search or type.</div>
            </div>

        <?php else: ?>

            <section class="an-glass an-inbox">
                <div class="an-inhd">
                    <div class="an-seg" role="group" aria-label="Show">
                        <button type="button" class="on" data-show="all">All (<?= count($notes) ?>)</button>
                        <button type="button" data-show="new">Unread</button>
                    </div>
                    <?php if ($unread) echo btn('read_all', [], 'Mark all as read', 'primary'); ?>
                </div>
                <div class="an-scroll">
                    <?php $last = ''; foreach ($notes as $nt):

                        // Only internal admin PHP pages are allowed as links.
                        $link = preg_match('/^admin-[a-z-]+\.php$/', (string)$nt['link']) ? $nt['link'] : 'admin-announcements.php';
                        $day = dt($nt['created_at'], 'D, M j, Y');

                        if ($day !== $last): $last = $day; ?><div class="an-day"><?= e($day) ?></div><?php endif; ?>

                        <div class="an-note<?= $nt['read_at'] ? '' : ' new' ?>">
                            <i></i>
                            <div><p><?= e($nt['message']) ?></p><small><?= e(dt($nt['created_at'], 'g:i A')) ?> · <?= $nt['read_at'] ? 'Read' : 'New' ?></small></div>
                            <a class="b" href="<?= e($link) ?>">Open</a>
                        </div>
                    <?php endforeach; ?>
                    <div class="an-empty" id="anQuiet" <?= $notes ? 'hidden' : '' ?>><b>All quiet</b>No notifications to show.</div>
                </div>
            </section>

        <?php endif; ?>

    </div>

</div>

<?php if ($news): ?>
<div class="an-veil" id="anVeil" hidden>

    <?php if ($ME['global']): ?>
        <div class="an-dlg small" data-dlg="new" role="dialog" aria-modal="true" aria-label="Publish an announcement" hidden>
            <button type="button" class="b an-x" data-close aria-label="Close">✕</button>
            <div class="an-dhd"><h3>Publish an announcement</h3><p>Employees in the audience get a notification.</p></div>
            <div class="an-pub">
                <?= form('post', select('Audience', 'audience', ['all' => 'Everyone (all branches)'] + my_branches()) . select('Type', 'type', $KIND) . field('Title', 'title', 'text', 'required maxlength="150"') . field('Message', 'message', 'textarea', 'required maxlength="5000"'), 'Publish') ?>
            </div>
        </div>
    <?php endif; ?>

    <?php foreach ($list as $a): $id = (int)$a['id']; $total = count($a['audience']); ?>
        <div class="an-dlg t-<?= e($a['kind']) ?>" data-dlg="<?= $id ?>" role="dialog" aria-modal="true" aria-label="<?= e($a['title']) ?>" hidden>
            <button type="button" class="b an-x" data-close aria-label="Close">✕</button>
            <div class="an-dhd">
                <span class="an-kind"><?= e($KIND[$a['kind']] ?? $a['kind']) ?> · <?= e($a['where']) ?></span>
                <h3><?= e($a['title']) ?></h3>
                <p><?= e($a['posted_by'] . ' · ' . dt($a['created_at'])) ?></p>
            </div>
            <div class="an-two">
                <div class="an-read">
                    <p class="an-msg"><?= e($a['body']) ?></p>
                    <?php if ($a['mine'] || $ME['global']): ?>
                        <div class="an-acts">
                            <?php

                                if ($a['mine']) {

                                    if ($a['ack_at'])

                                        echo '<span class="an-flag ok">✓ You acknowledged ' . e(dt($a['ack_at'], 'M j g:i A')) . '</span>';

                                    else {

                                        if (!$a['viewed_at'])

                                            echo btn('view', ['id' => $id], 'Mark as read');

                                        echo btn('ack', ['id' => $id], 'I acknowledge', 'primary');

                                    }

                                }

                                if ($ME['global'])

                                    echo '<span class="an-del">' . btn('delete', ['id' => $id], 'Delete', 'danger', 'Delete this announcement?') . '</span>';

                            ?>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="an-side">
                    <div class="an-sum">
                        <b><?= $a['done'] ?></b> <span>of <?= $total ?> acknowledged</span>
                        <div class="an-bar"><i style="width:<?= $total ? round($a['done'] / $total * 100) : 0 ?>%"></i></div>
                        <div class="an-filter" role="group" aria-label="Show employees">
                            <button type="button" data-who="all" aria-pressed="true">All</button>
                            <button type="button" data-who="pending" aria-pressed="false">Pending</button>
                            <button type="button" data-who="done" aria-pressed="false">Done</button>
                        </div>
                    </div>
                    <ul class="an-people">
                        <?php foreach ($a['audience'] as $s): $k = $a['acks'][$s['id']] ?? null; $ok = !empty($k['ack_at']); ?>
                            <li data-state="<?= $ok ? 'done' : 'pending' ?>">
                                <i><?= e(mb_strtoupper(mb_substr($s['full_name'], 0, 1))) ?></i>
                                <span><?= e($s['full_name']) ?><small><?= e(ucfirst($s['branch'])) ?> · <?= $k && $k['viewed_at'] ? 'Viewed ' . e(dt($k['viewed_at'], 'M j g:i A')) : 'Not viewed' ?></small></span>
                                <?php if ($ok): ?><span class="an-flag ok" title="<?= e(dt($k['ack_at'])) ?>">✓ <?= e(dt($k['ack_at'], 'M j')) ?></span><?php else: ?><span class="an-flag wait">Pending</span><?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                        <li class="an-none" style="display:block" <?= $total ? 'hidden' : '' ?>><?= $total ? 'No one in this list.' : 'No employees in this audience.' ?></li>
                    </ul>
                </div>
            </div>
        </div>
    <?php endforeach; ?>

</div>
<?php endif; ?>

<script>
(() => {

    /* sakto ang laki sa espasyo sa tabi ng sidebar at ilalim ng topbar */
    const root = document.querySelector('#an');
    const holder = root.parentElement, holderPad = holder.style.paddingBottom;

    function fit() {

        const side = (document.getElementById('sidebar') || document.querySelector('.sidebar'))?.getBoundingClientRect();
        const left = side && side.right > 0 && side.right < innerWidth / 2 ? side.right : 0;
        const right = document.documentElement.clientWidth;
        const put = (k, v) => root.style.setProperty(k, v, 'important');

        if (side) {                              // walang sidebar na mahanap: bahala na ang margin:auto

            put('width', Math.min(1800, right - left - (right - left > 700 ? 56 : 24)) + 'px');
            put('max-width', 'none');
            put('margin-left', '0px');
            put('margin-right', '0px');

            const r = root.getBoundingClientRect();

            put('margin-left', (left + right - r.left - r.right) / 2 + 'px');

        }

        const space = innerHeight - (root.getBoundingClientRect().top + scrollY) - 20;
        const fixed = right - left > 1000 && space >= 600;        // maliit na screen: normal na scroll

        root.classList.toggle('fit', fixed);
        holder.style.paddingBottom = fixed ? '0px' : holderPad;

        if (fixed) put('height', space + 'px');
        else root.style.removeProperty('height');

    }


    fit();
    addEventListener('resize', fit);
    addEventListener('load', fit);
    document.fonts?.ready.then(fit);

    /* ───────── search at type filter ───────── */
    let kind = '';

    function filter() {

        const q = (document.querySelector('#anFind')?.value || '').trim().toLowerCase();
        let n = 0, first = true;

        root.querySelectorAll('.an-card').forEach(c => {

            const show = (!q || c.dataset.text.includes(q)) && (!kind || (kind === 'waiting' ? c.dataset.waiting === '1' : c.dataset.type === kind));

            c.hidden = !show;
            c.classList.toggle('lead', show && first);       // ang una sa nakikita ang malaki
            if (show) { first = false; n++; }

        });

        const none = document.querySelector('#anNone');

        if (none) none.hidden = n > 0;

    }

    document.querySelector('#anFind')?.addEventListener('input', filter);

    root.querySelectorAll('[data-kind]').forEach(b => b.addEventListener('click', () => {

        kind = b.dataset.kind;
        root.querySelectorAll('[data-kind]').forEach(x => x.classList.toggle('on', x === b));
        filter();

    }));

    root.querySelectorAll('[data-show]').forEach(b => b.addEventListener('click', () => {

        const onlyNew = b.dataset.show === 'new';

        root.querySelectorAll('[data-show]').forEach(x => x.classList.toggle('on', x === b));
        root.querySelectorAll('.an-note').forEach(n => n.hidden = onlyNew && !n.classList.contains('new'));

        root.querySelectorAll('.an-day').forEach(day => {             // itago ang petsang walang laman

            let el = day.nextElementSibling, any = false;

            while (el && el.classList.contains('an-note')) { any = any || !el.hidden; el = el.nextElementSibling; }

            day.hidden = !any;

        });

        document.querySelector('#anQuiet').hidden = [...root.querySelectorAll('.an-note')].some(n => !n.hidden);

    }));

    /* ───────── modal ───────── */
    const veil = document.querySelector('#anVeil');

    if (!veil) return;

    /* ilipat lang sa body kung may magulang na kumukulong sa position:fixed */
    for (let el = veil.parentElement; el && el !== document.body; el = el.parentElement) {

        const c = getComputedStyle(el);

        if (c.transform !== 'none' || c.filter !== 'none' || (c.position !== 'static' && c.zIndex !== 'auto')) {

            document.body.appendChild(veil);
            break;

        }

    }

    let opener = null;

    function close() {

        veil.hidden = true;
        veil.querySelectorAll('[data-dlg]').forEach(d => d.hidden = true);
        opener?.focus();

    }

    document.addEventListener('click', e => {

        const open = e.target.closest('[data-open]');

        if (!open) return;

        const dlg = veil.querySelector(`[data-dlg="${open.dataset.open}"]`);

        if (!dlg) return;

        opener = open;
        veil.hidden = false;
        dlg.hidden = false;
        dlg.querySelector('[data-close]').focus();

    });

    veil.addEventListener('click', e => {

        if (e.target === veil || e.target.closest('[data-close]')) return close();

        const who = e.target.closest('[data-who]');

        if (!who) return;

        const dlg = who.closest('[data-dlg]');
        let n = 0;

        dlg.querySelectorAll('[data-who]').forEach(b => b.setAttribute('aria-pressed', b === who));
        dlg.querySelectorAll('[data-state]').forEach(li => {

            li.hidden = who.dataset.who !== 'all' && li.dataset.state !== who.dataset.who;
            n += !li.hidden;

        });

        dlg.querySelector('.an-none').hidden = n > 0;

    });

    document.addEventListener('keydown', e => {

        if (veil.hidden) return;

        if (e.key === 'Escape') return close();

        if (e.key !== 'Tab') return;

        const dlg = veil.querySelector('[data-dlg]:not([hidden])');
        const items = [...dlg.querySelectorAll('button,a[href],input:not([type=hidden]),select,textarea')].filter(el => el.offsetParent);

        if (e.shiftKey && document.activeElement === items[0]) { e.preventDefault(); items[items.length - 1].focus(); }
        else if (!e.shiftKey && document.activeElement === items[items.length - 1]) { e.preventDefault(); items[0].focus(); }

    });

})();
</script>
<?php

    // Finalize the page layout and render the completed interface.
    layout_end();