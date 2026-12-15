<?php

    // JSON para sa live notifications (tinatawag ng features-menu.php kada ilang segundo)
    define('FEAT_POLL', true);
    require_once __DIR__ . '/feat-core.php';

    header('Content-Type: application/json');
    header('Cache-Control: no-store');

    [$w, $p] = mine('employee_id');
    $counts = [];

    foreach (all("SELECT link, COUNT(*) n FROM ft_notifications WHERE read_at IS NULL AND $w GROUP BY link", $p) as $r) $counts[$r['link']] = (int)$r['n'];

    $latest = one("SELECT id, message, link FROM ft_notifications WHERE read_at IS NULL AND $w ORDER BY id DESC LIMIT 1", $p);
    
    session_write_close();
    echo json_encode(['counts' => (object)$counts, 'latest' => $latest]);