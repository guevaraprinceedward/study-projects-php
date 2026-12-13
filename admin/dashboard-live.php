<?php

    include 'admin-config.php';
    requireAdmin();

    session_write_close();

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    // Registered user = isa bawat account, guest = isa bawat pangalan
    $row = $conn->query("

        SELECT
            (SELECT COUNT(*) FROM users)
            +
            (SELECT COUNT(DISTINCT LOWER(TRIM(guest_name))) FROM orders
             WHERE (user_id IS NULL OR user_id = 0)
             AND status != 'cancelled'
             AND TRIM(COALESCE(guest_name, '')) != '') AS cnt

    ")->fetch_assoc();

    echo json_encode(['customers' => (int)$row['cnt']]);