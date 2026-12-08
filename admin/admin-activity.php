
<?php

// Load the core feature functions, database connections, and shared utilities.
require_once __DIR__ . '/feat-core.php';

// Define the available system pages and their corresponding display names.
// These labels are used to identify which feature generated each activity.
    $PAGES = [
        
        'admin-staff-tasks.php' => 'Staff Tasks', 
        'admin-shifts.php' => 'Shift Schedule', 
        'admin-cash.php' => 'Cash Drawer', 
        'admin-expenses.php' => 'Expenses & Purchases',
        'customer-feedback.php' => 'Customer Form', 
        'admin-feedback.php' => 'Customer Feedback', 
        'admin-announcements.php' => 'Announcements', 
        'admin-incidents.php' => 'Incidents & Repairs', 
        'admin-permissions.php' => 'Access Requests'
        
    ];

    // Retrieve the selected feature filter.
    // The default option is "all", which displays activities from every feature.
    $filter = get_choice('feature', ['all' => 1] + $PAGES, 'all');

    // Retrieve the starting date of the activity log.
    // By default, the selected period starts seven days before the current date.
    $from = get_date('from', date('Y-m-d', strtotime('-7 days')));

    // Retrieve the ending date of the activity log.
    // The default ending date is the current date.
    $to = get_date('to', date('Y-m-d'));

    // Prepare the initial SQL query to retrieve activities
    // created within the selected date range.
    $sql = 'SELECT * FROM ft_activity WHERE DATE(created_at) BETWEEN ? AND ?';

    // Store the date values separately for secure parameter binding.
    $args = [$from, $to];

    // Check whether the user selected a specific system feature.
    if ($filter !== 'all') { 
        
        // Add an additional SQL condition to filter activities by page.
        $sql .= ' AND page = ?'; 

        // Add the selected page to the query parameters.
        $args[] = $filter; 
        
    }

    // Execute the prepared query and retrieve the latest 300 activity records.
    // Results are arranged in descending order, showing the newest activities first.
    $list = all("$sql ORDER BY id DESC LIMIT 300", $args);

        // Initialize the page layout and set its title.
        layout_start('Activity Log');

    // Generate the activity log filter form.
    // Allows administrators to filter records by feature and date range.
    // The currently selected filter values are retained in the form.
    echo '<form class="row" method="get">' . 
    
        select('Feature', 'feature', ['all' => 'All features'] + $PAGES, $filter, '') . 
        field('From', 'from', 'date', '', $from) . 
        field('To', 'to', 'date', '', $to) . '<button class="btn">View</button></form>';

        // Display activity statistics based on the retrieved records.
        // Activities: Total number of activity records found.
        // People involved: Number of unique users who performed the recorded activities.
        stats ( [
            
            'Activities' => count($list), 
            'People involved' => count(array_unique(array_column($list, 'actor')))]
            
        );

    // Initialize an empty array that will contain the formatted activity records.
    $rows = [];

    // Loop through every retrieved activity record.
    foreach ($list as $a) 
        
        // Format each activity record into table columns.
        $rows[] = [
            
            // Display the date and time when the activity occurred.
            e(dt($a['created_at'])), '<b>' . 

            // Display the name of the user who performed the activity.
            e($a['actor']) . '</b><small>' . 

            // Format the user's role by replacing underscores with spaces
            // and capitalizing the first letter of each word.
            e(ucwords(str_replace('_', ' ', $a['role']))) . '</small>', 

            // Display the corresponding feature name.
            // If the page is not listed in $PAGES, display its original page value.
            pill($PAGES[$a['page']] ?? $a['page'], 'info'), 

            // Display the recorded description of what happened.
            e($a['detail'])
            
        ];

    // Render the activity records inside a structured table.
    // Each column represents the activity date, user, feature, and recorded action.
    // Display an empty-state message when no matching records are available.
    table( [
        
        'When', 'Who', 'Feature', 'What happened'
        
    ], $rows, 'No activity in this period.');

    // Finalize the page layout and render the completed interface.
    layout_end();
