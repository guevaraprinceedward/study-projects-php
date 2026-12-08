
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
    function anouncement_or_fail(int $id): array {
        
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

    // Initialize the page layout with its title.
    layout_start('Announcements');

    // Retrieve the employee-specific notification filter.
    [$nw, $np] = mine('employee_id');
    
    // Count the number of unread notifications for the current employee.
    $unread = (int)val(
        
        "SELECT COUNT(*) FROM ft_notifications 
         WHERE read_at IS NULL AND $nw", $np);

    // Display the navigation tabs and show the current unread notification count.
    tabs( [
        
        'news' => 'Announcements', 
        'notifications' => "My notifications ($unread)"
        
    ], $tab);

    // ANNOUNCEMENTS TAB
    // Display announcements and the publishing form when applicable.
    if ($tab === 'news') {

        // Only global administrators can publish new announcements.
        if ($ME['global']) {
            
            // Prepare the available announcement audiences.
            // Include all branches and the branches accessible to the administrator.
            $aud = [
                
                'all' => 'Everyone (all branches)'
                
            ] + my_branches();

            // Display the announcement publishing form.
            // Includes audience selection, announcement type, title, and message.
            panel('+ Publish an announcement', form('post', select('Audience', 'audience', $aud) . select('Type', 'type', $KIND) . field('Title', 'title', 'text', 'required maxlength="150"') . field('Message', 'message', 'textarea', 'required maxlength="5000"'), 'Publish'));
        
        }
        
        // Set the announcement query to include all records.
        // The employee's branch visibility is handled separately for display actions.
        [$w, $p] = ['1=1', []];

        // Check whether an announcement is intended for the employee's branch.
        // Announcements marked as "all" are visible to everyone.
        $mineAudience = fn(string $b) => $b === 'all' || isset(my_branches()[$b]);

        // Retrieve the latest 50 announcements.
        // Also retrieve the current employee's viewed and acknowledgment timestamps.
        $list = all(
            
            "SELECT a.*, k.viewed_at, k.ack_at FROM ft_announcements a 
            LEFT JOIN ft_acks k 
            ON k.announcement_id = a.id 
            AND k.employee_id = ? 
            WHERE $w ORDER BY a.id 
            DESC LIMIT 50", array_merge([my_emp_id()], $p)
            
        );

        // Display an empty-state message if no announcements exist.
        if (!$list) echo '<div class="empty">No announcements yet.</div>';
        
        // Loop through each announcement and display its information.
        foreach ($list as $a) {
            
            // Convert the announcement ID into an integer.
            $id = (int)$a['id'];

            // Display the announcement title, category, branch, and unread status.
            echo '<article class="item"><h3>' . e($a['title']) . ' ' . pill($KIND[$a['kind']], $a['kind'] === 'policy' ? 'warn' : 'info') . ' ' . pill($a['branch'] === 'all' ? 'All branches' : BRANCHES[$a['branch']]) . (my_emp_id() && $mineAudience($a['branch']) && !$a['viewed_at'] ? ' ' . pill('Unread', 'bad') : '') . '</h3>';

            // Display the publisher's name and the announcement publication date.
            echo '<small>' . e($a['posted_by'] . ' · ' . dt($a['created_at'])) . '</small><p class="body-text">' . e($a['body']) . '</p><div>';
            
            // Display employee interaction buttons only when the announcement
            // is intended for the employee's branch or for everyone.
            if (my_emp_id() && $mineAudience($a['branch'])) {

                // Display the acknowledgment timestamp if the employee has already acknowledged it.
                if ($a['ack_at']) 
                    
                    echo pill('You acknowledged ' . dt($a['ack_at'], 'M j g:i A'), 'good');

                else {
                    
                    // Display the Mark as Read button if the announcement has not been viewed.
                    if (!$a['viewed_at']) 
                        
                        echo btn('view', ['id' => $id], 'Mark as read');

                    // Allow the employee to acknowledge the announcement.
                        echo btn('ack', ['id' => $id], 'I acknowledge', 'primary');
                
                }

            }

            // Display the Delete button for global administrators.
            if ($ME['global']) 
                
                echo btn('delete', ['id' => $id], 'Delete', 'danger', 'Delete this announcement?');

                // Close the announcement action container.
                echo '</div>';
            
            // ANNOUNCEMENT ACKNOWLEDGMENT TRACKING
            // Retrieve the employees included in the announcement audience.
            {

                $audience = array_values(array_filter(all(
                    
                    'SELECT * FROM ft_people 
                    ORDER BY full_name'), 
                    
                    // Exclude owners, the announcement publisher, and employees
                    // who are not included in the announcement's branch audience.
                    fn($s) => $s['admin_id'] && $s['role'] !== 'owner' && $s['full_name'] !== $a['posted_by'] && ($a['branch'] === 'all' || $s['branch'] === $a['branch'])
                    
                )
                
                );

                // Retrieve all acknowledgment records associated with this announcement.
                // Index the records by employee ID for easier lookup.
                $acks = array_column(all(
                    
                    'SELECT * FROM ft_acks 
                    WHERE announcement_id = ?', [$id]), null, 'employee_id'
                    
                );

                // Count how many employees have acknowledged the announcement.
                $done = count(array_filter($audience, fn($s) => !empty($acks[$s['id']]['ack_at'])));

                // Display the acknowledgment tracking summary.
                echo '<details><summary class="btn">Tracking: ' . $done . ' of ' . count($audience) . ' acknowledged</summary>';

                // Prepare an array containing each employee's acknowledgment status.
                $rows = [];

                // Generate a tracking row for every employee in the audience.
                foreach ($audience as $s) { 
                    
                    // Retrieve the employee's acknowledgment record, if available.
                    $k = $acks[$s['id']] ?? null; 

                    // Add the employee's name, branch, viewed status, and acknowledgment status.
                    $rows[] = [e($s['full_name']), e(ucfirst($s['branch'])), $k ? e(dt($k['viewed_at'])) : pill('Not viewed', 'warn'), !empty($k['ack_at']) ? e(dt($k['ack_at'])) : pill('Pending', 'warn')]; 
                    
                }

                // Display the acknowledgment tracking table.
                table( [
                    
                    'Employee', 
                    'Branch', 
                    'Viewed', 
                    'Acknowledged'
                    
                ], $rows, 'No employees in this audience.');
                
                // Close the expandable tracking section.
                echo '</details>';

            }

            // Close the current announcement article.
            echo '</article>';
        
        }

    } else {

        // NOTIFICATIONS TAB
        // Display the Mark All as Read button when unread notifications exist.
        if ($unread) 
            
            echo '<div>' . btn('read_all', [], 'Mark all as read', 'primary') . '</div>';
        
            // Initialize the notification table rows.
            $rows = [];
            
        // Retrieve the latest 60 notifications belonging to the current employee.
        foreach (all("SELECT * FROM ft_notifications WHERE $nw ORDER BY id DESC LIMIT 60", $np) as $n) {

            // Validate the notification link before using it.
            // Only internal admin PHP pages matching the specified pattern are allowed.
            // Redirect to the announcements page if the link does not match.
            $link = preg_match('/^admin-[a-z-]+\.php$/', (string)$n['link']) ? $n['link'] : 'admin-announcements.php';

            // Add the notification message, received date, read status, and action link.
            $rows[] = [e($n['message']), e(dt($n['created_at'])), $n['read_at'] ? pill('Read') : pill('New', 'bad'), '<a class="btn" href="' . e($link) . '">Open</a>'];

        }

        // Display the notification records in a table.
        table( [
            
            'Notification', 
            'Received', 
            'Status', 
            'Action'], 
            
            $rows, 'No notifications yet.'
            
        );

    }

    // Finalize the page layout and render the completed interface.
    layout_end();
