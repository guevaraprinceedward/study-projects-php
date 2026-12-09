<?php
/**
 * admin-config.php — Admin panel (owner / super_admin / admin / manager)
 * Session + database connection + access helpers (same layout as config.php).
 * Every admin page starts with: require_once __DIR__ . '/admin-config.php';
 */

// ── Session ───────────────────────────────────────────────────────────────

    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {

        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

        ini_set('session.use_strict_mode', '1');

        session_set_cookie_params( [
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => $https
        ]
        
        );

        session_start();
    }

    date_default_timezone_set('Asia/Manila');

    mysqli_report(

        MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT
        
    );

// ── Database (InfinityFree MySQL) — same account as config.php ────────────

// Local XAMPP (localhost) uses the local MySQL; the live InfinityFree site uses its own database.
// InfinityFree's MySQL server only accepts connections from InfinityFree hosting, so on your PC
// (C:\xampp\htdocs) the host "sql208.infinityfree.com" can never be reached.
$host    = $_SERVER['HTTP_HOST'] ?? 'localhost';

$isLocal = PHP_SAPI === 'cli'
        || in_array(strtok($host, ':'), [
            
        'localhost', 
        '127.0.0.1', 
        '[::1]', '::1'
        
        ], true);

    try {

        // Not named $username / $password on purpose, so they can never clash with (or leak into) a login form.
        if ($isLocal) {

            $dbHost = '127.0.0.1';
            $dbUser = 'root';
            $dbPass = '';
            $dbName = 'restaurant_db';   // <- name of your database in local phpMyAdmin

        } else {

            $dbHost = 'sql208.infinityfree.com';
            $dbUser = 'if0_43494695';
            $dbPass = 'JannelTorres';
            $dbName = 'if0_43494695_restaurant_db';

        }

        $conn = new mysqli(

            $dbHost,
            $dbUser,
            $dbPass,
            $dbName,
            3306

        );

        unset($dbHost, $dbUser, $dbPass, $dbName, $host);

        $conn->set_charset('utf8mb4');

        $conn->query("SET time_zone = '+08:00'");

    } catch (mysqli_sql_exception $e) {

        error_log(

            'Admin database connection failed: ' . $e->getMessage()

        );

        http_response_code(503);

        die(

            'The admin panel is temporarily unavailable. Please try again shortly.'

        );

    }

// ── Access helpers ────────────────────────────────────────────────────────

    /**
     * requireAdmin() — any logged-in admin-panel user (owner / super_admin / admin / manager)
     */
    function requireAdmin() {

        if (!isset($_SESSION['admin'])) {

            header("Location: admin-index.php");
            exit();

        }

    }

    /**
     * requireRole(['owner']) — restrict a page to specific roles.
     * Call requireAdmin() first, then this, e.g. on admin-payroll.php:
     *     requireAdmin();
     *     requireRole(['owner']);
     */
    function requireRole(array $allowedRoles) {

        requireAdmin();

        $role = $_SESSION['admin']['role'] ?? 'admin';

        if (!in_array($role, $allowedRoles, true)) {

            http_response_code(403);

            die('<div style="font-family:sans-serif;padding:40px;text-align:center;color:#888">
                    <h2 style="color:#c0392b">Access denied</h2>
                    <p>This page is restricted to: ' . htmlspecialchars(implode(', ', $allowedRoles)) . '.</p>
                    <p><a href="admin-dashboard.php">&larr; Back to Dashboard</a></p>
                </div>');

        }
        
    }

    // ── Make sure the admins table exists (checked once per session) ──────────

    function ensureAdminsTable(mysqli $db): void {

        if (!empty($_SESSION['admins_table_ok'])) {

            return;

        }

        try {

            $db->query("

                CREATE TABLE IF NOT EXISTS admins (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    username VARCHAR(100) NOT NULL UNIQUE,
                    password VARCHAR(255) NOT NULL,
                    role VARCHAR(20) NOT NULL DEFAULT 'admin',
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP

                )

            ");

            // In case an older install already had this table without `role`
            $col = $db->query("SHOW COLUMNS FROM admins LIKE 'role'");

            if ($col && $col->num_rows === 0) {

                $db->query("ALTER TABLE admins ADD COLUMN role VARCHAR(20) NOT NULL DEFAULT 'admin'");

            }

            // Default owner account — only created when it does not exist yet.
            // (password_hash() is slow, so it only runs when the account is actually being created.)
            $has = $db->query("SELECT id FROM admins WHERE username = 'Webmaster' LIMIT 1");

            if ($has && $has->num_rows === 0) {

                $hash = password_hash('ayoscoffeenegosyo_admin', PASSWORD_DEFAULT);

                $stmt = $db->prepare("INSERT IGNORE INTO admins (username, password, role) VALUES ('Webmaster', ?, 'owner')");
                $stmt->bind_param('s', $hash);
                $stmt->execute();
                $stmt->close();

            }

            $_SESSION['admins_table_ok'] = true;

        } catch (Throwable $e) {

            error_log('Admin setup could not prepare the admins table: ' . $e->getMessage());

        }

    }


    ensureAdminsTable($conn);