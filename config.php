<?php
// Local XAMPP database settings for ResolveHub
declare(strict_types=1);

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $host = '127.0.0.1';
    $name = 'resolvehub';
    $user = 'root';
    $pass = ''; // Default XAMPP MySQL password is blank.
    $pdo = new PDO("mysql:host=$host;dbname=$name;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false
    ]);
    return $pdo;
}

function db_has_column(PDO $pdo, string $table, string $column): bool {
    if (!preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $table) ||
        !preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $column)) {
        throw new InvalidArgumentException('Invalid SQL identifier.');
    }

    try {
        $pdo->query("SELECT `$column` FROM `$table` LIMIT 0");
        return true;
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S22') {
            throw $e;
        }
        return false;
    }
}

function ensure_schema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;

    try {
        // 1. Barangay_resident
        $pdo->exec("CREATE TABLE IF NOT EXISTS Barangay_resident (
          resident_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          full_name VARCHAR(120) NOT NULL,
          phone_number VARCHAR(40) NOT NULL DEFAULT '',
          email VARCHAR(190) NOT NULL UNIQUE,
          password VARCHAR(255) NOT NULL,
          address VARCHAR(255) NOT NULL DEFAULT '',
          profile_photo VARCHAR(255) NULL DEFAULT NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB");

        // 2. Barangay_staff
        $pdo->exec("CREATE TABLE IF NOT EXISTS Barangay_staff (
          staff_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          full_name VARCHAR(120) NOT NULL,
          position VARCHAR(120) NOT NULL DEFAULT 'Barangay Staff',
          phone_number VARCHAR(40) NOT NULL DEFAULT '',
          email VARCHAR(190) NOT NULL UNIQUE,
          password VARCHAR(255) NOT NULL,
          profile_photo VARCHAR(255) NULL DEFAULT NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB");

        // 3. Barangay_official
        $pdo->exec("CREATE TABLE IF NOT EXISTS Barangay_official (
          official_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          full_name VARCHAR(120) NOT NULL,
          position VARCHAR(120) NOT NULL DEFAULT 'Barangay Official',
          phone_number VARCHAR(40) NOT NULL DEFAULT '',
          email VARCHAR(190) NOT NULL UNIQUE,
          password VARCHAR(255) NOT NULL,
          profile_photo VARCHAR(255) NULL DEFAULT NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB");

        // 4. Response_personnel
        $pdo->exec("CREATE TABLE IF NOT EXISTS Response_personnel (
          personnel_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          full_name VARCHAR(120) NOT NULL,
          position VARCHAR(120) NOT NULL DEFAULT 'Response Personnel',
          phone_number VARCHAR(40) NOT NULL DEFAULT '',
          email VARCHAR(190) NOT NULL UNIQUE,
          password VARCHAR(255) NOT NULL,
          profile_photo VARCHAR(255) NULL DEFAULT NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB");

        // 5. System_administrator
        $pdo->exec("CREATE TABLE IF NOT EXISTS System_administrator (
          admin_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          full_name VARCHAR(120) NOT NULL,
          username VARCHAR(80) NOT NULL UNIQUE,
          email VARCHAR(190) NOT NULL UNIQUE,
          password VARCHAR(255) NOT NULL,
          profile_photo VARCHAR(255) NULL DEFAULT NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB");

        // 6. reports
        $pdo->exec("CREATE TABLE IF NOT EXISTS reports (
          report_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          resident_id INT UNSIGNED NULL,
          staff_id INT UNSIGNED NULL,
          official_id INT UNSIGNED NULL,
          personnel_id INT UNSIGNED NULL,
          title VARCHAR(180) NOT NULL DEFAULT 'Community Issue',
          description TEXT NOT NULL,
          category VARCHAR(255) NOT NULL DEFAULT 'Other',
          location VARCHAR(255) NOT NULL,
          latitude DECIMAL(10, 8) NULL DEFAULT NULL,
          longitude DECIMAL(11, 8) NULL DEFAULT NULL,
          is_verified TINYINT(1) NOT NULL DEFAULT 0,
          verified_by INT UNSIGNED NULL,
          verified_at TIMESTAMP NULL DEFAULT NULL,
          status ENUM('Pending','In Progress','Resolved','Rejected') NOT NULL DEFAULT 'Pending',
          priority ENUM('Normal','Medium','High') NOT NULL DEFAULT 'Normal',
          urgency_notes TEXT NULL DEFAULT NULL,
          proof_of_resolution VARCHAR(255) NULL DEFAULT NULL,
          rejection_reason TEXT NULL DEFAULT NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB");

        // 7. attachments
        $pdo->exec("CREATE TABLE IF NOT EXISTS attachments (
          attachment_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          report_id INT UNSIGNED NOT NULL,
          file_name VARCHAR(255) NOT NULL,
          file_path VARCHAR(255) NOT NULL,
          file_type VARCHAR(80) NOT NULL,
          attachment_type ENUM('Initial Evidence', 'Proof of Resolution') NOT NULL DEFAULT 'Initial Evidence',
          uploaded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB");

        // 8. Announcements
        $pdo->exec("CREATE TABLE IF NOT EXISTS Announcements (
          announcement_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          staff_id INT UNSIGNED NULL,
          title VARCHAR(180) NOT NULL,
          message TEXT NOT NULL,
          category VARCHAR(80) NOT NULL DEFAULT 'General',
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          schedule_date DATE NULL,
          schedule_time TIME NULL
        ) ENGINE=InnoDB");

        // 9. task
        $pdo->exec("CREATE TABLE IF NOT EXISTS task (
          task_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          personnel_id INT UNSIGNED NULL,
          assigned_by INT UNSIGNED NULL,
          task_description TEXT NOT NULL,
          status VARCHAR(40) NOT NULL DEFAULT 'Pending',
          dae_date DATE NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB");

        // 10. notification
        $pdo->exec("CREATE TABLE IF NOT EXISTS notification (
          notification_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          user_id INT UNSIGNED NULL,
          role_target VARCHAR(50) NOT NULL DEFAULT 'ALL',
          message TEXT NOT NULL,
          type VARCHAR(40) NOT NULL DEFAULT 'Report',
          is_read TINYINT(1) NOT NULL DEFAULT 0,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB");

        if (!db_has_column($pdo, 'notification', 'role_target')) {
            $pdo->exec("ALTER TABLE notification ADD COLUMN role_target VARCHAR(50) NOT NULL DEFAULT 'ALL' AFTER user_id");
        }

        // Auto-Retrofit Legacy Notification Rows
        $pdo->exec("UPDATE notification SET role_target='Response Personnel' WHERE type IN ('Task Assignment', 'Task') OR message LIKE 'New report assigned%' OR message LIKE 'New task assigned%'");
        $pdo->exec("UPDATE notification SET role_target='Barangay Staff' WHERE type='Verification Required' OR message LIKE '%Awaiting verification%'");
        $pdo->exec("UPDATE notification SET role_target='Barangay Official' WHERE type='Assignment Pending' OR message LIKE '%awaiting priority assignment%'");
        $pdo->exec("UPDATE notification SET role_target='Barangay Resident' WHERE type IN ('Report Created', 'Report Verification', 'Issue Resolved') OR message LIKE 'Your report%'");

        // 11. location
        $pdo->exec("CREATE TABLE IF NOT EXISTS location (
          location_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          name VARCHAR(180) NOT NULL,
          type VARCHAR(80) NOT NULL,
          latitude DECIMAL(10, 8) NOT NULL,
          longitude DECIMAL(11, 8) NOT NULL,
          description TEXT NULL
        ) ENGINE=InnoDB");

        // 12. system_logs
        $pdo->exec("CREATE TABLE IF NOT EXISTS system_logs (
          id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          action VARCHAR(255) NOT NULL,
          user_email VARCHAR(190) NOT NULL DEFAULT '',
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB");

        // 13. report_messages
        $pdo->exec("CREATE TABLE IF NOT EXISTS report_messages (
          message_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          report_id INT UNSIGNED NOT NULL,
          sender_email VARCHAR(190) NOT NULL,
          sender_name VARCHAR(120) NOT NULL,
          sender_role VARCHAR(80) NOT NULL,
          message TEXT NOT NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB");

        // 14. categories table
        $pdo->exec("CREATE TABLE IF NOT EXISTS categories (
          category_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          name VARCHAR(120) NOT NULL UNIQUE,
          icon VARCHAR(20) NOT NULL DEFAULT '📌',
          description VARCHAR(255) NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB");

        // Auto-migration check on categories table columns
        try {
            if (!db_has_column($pdo, 'categories', 'icon')) {
                $pdo->exec("ALTER TABLE categories ADD COLUMN icon VARCHAR(20) NOT NULL DEFAULT '📌'");
            }
            if (!db_has_column($pdo, 'categories', 'description')) {
                $pdo->exec("ALTER TABLE categories ADD COLUMN description VARCHAR(255) NULL");
            }
        } catch (Throwable $e) {}

        try {
            if ((int)$pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn() === 0) {
                $stmtCat = $pdo->prepare('INSERT INTO categories(name, icon, description) VALUES (?,?,?)');
                $defaultCats = [
                    ['Road Issue', '🚗', 'Damaged roads, potholes, asphalt repair, and highway hazards.'],
                    ['Street Light', '💡', 'Broken streetlights, dark alleyways, electrical pole issues.'],
                    ['Drainage', '🌊', 'Clogged drainage, creek blockage, gutter overflow.'],
                    ['Sanitation', '🗑', 'Uncollected waste, garbage accumulation, public cleanliness.'],
                    ['Public Safety', '🛡', 'Hazardous structures, public emergency concerns, safety risks.'],
                    ['Water Supply', '💧', 'Water supply interruptions, broken pipes, plumbing issues.'],
                    ['Flooding', '🌧️', 'Flooding in residential areas, heavy rain water overflow.'],
                    ['Other', '📌', 'General community concerns and uncategorized issues.']
                ];
                foreach ($defaultCats as $dc) {
                    try { $stmtCat->execute([$dc[0], $dc[1], $dc[2]]); } catch (Throwable $e) {}
                }
            }
        } catch (Throwable $e) {}

        // Auto-migration check on reports table columns
        $cols = [];
        foreach (['id', 'report_id', 'reporter_id', 'resident_id', 'staff_id', 'official_id', 'personnel_id', 'title', 'is_verified', 'verified_by', 'verified_at', 'urgency_notes', 'proof_of_resolution', 'rejection_reason', 'report_code'] as $column) {
            if (db_has_column($pdo, 'reports', $column)) {
                $cols[] = $column;
            }
        }
        if ($cols) {
            try { $pdo->exec("ALTER TABLE reports MODIFY COLUMN category VARCHAR(255) NOT NULL DEFAULT 'Other'"); } catch (Throwable $e) {}

            if (in_array('id', $cols, true) && !in_array('report_id', $cols, true)) {
                $pdo->exec("ALTER TABLE reports CHANGE COLUMN id report_id INT UNSIGNED AUTO_INCREMENT");
            }
            if (in_array('reporter_id', $cols, true) && !in_array('resident_id', $cols, true)) {
                $pdo->exec("ALTER TABLE reports CHANGE COLUMN reporter_id resident_id INT UNSIGNED NULL");
            } elseif (!in_array('resident_id', $cols, true)) {
                $pdo->exec("ALTER TABLE reports ADD COLUMN resident_id INT UNSIGNED NULL AFTER report_id");
            }
            if (!in_array('staff_id', $cols, true)) {
                $pdo->exec("ALTER TABLE reports ADD COLUMN staff_id INT UNSIGNED NULL AFTER resident_id");
            }
            if (!in_array('official_id', $cols, true)) {
                $pdo->exec("ALTER TABLE reports ADD COLUMN official_id INT UNSIGNED NULL AFTER staff_id");
            }
            if (!in_array('personnel_id', $cols, true)) {
                $pdo->exec("ALTER TABLE reports ADD COLUMN personnel_id INT UNSIGNED NULL AFTER official_id");
            }
            if (!in_array('title', $cols, true)) {
                $pdo->exec("ALTER TABLE reports ADD COLUMN title VARCHAR(180) NOT NULL DEFAULT 'Community Issue' AFTER personnel_id");
            }
            if (!in_array('is_verified', $cols, true)) {
                $pdo->exec("ALTER TABLE reports ADD COLUMN is_verified TINYINT(1) NOT NULL DEFAULT 0 AFTER longitude");
            }
            if (!in_array('verified_by', $cols, true)) {
                $pdo->exec("ALTER TABLE reports ADD COLUMN verified_by INT UNSIGNED NULL AFTER is_verified");
            }
            if (!in_array('verified_at', $cols, true)) {
                $pdo->exec("ALTER TABLE reports ADD COLUMN verified_at TIMESTAMP NULL DEFAULT NULL AFTER verified_by");
            }
            if (!in_array('urgency_notes', $cols, true)) {
                $pdo->exec("ALTER TABLE reports ADD COLUMN urgency_notes TEXT NULL DEFAULT NULL AFTER priority");
            }
            if (!in_array('proof_of_resolution', $cols, true)) {
                $pdo->exec("ALTER TABLE reports ADD COLUMN proof_of_resolution VARCHAR(255) NULL DEFAULT NULL AFTER urgency_notes");
            }
            if (!in_array('rejection_reason', $cols, true)) {
                $pdo->exec("ALTER TABLE reports ADD COLUMN rejection_reason TEXT NULL DEFAULT NULL AFTER proof_of_resolution");
            }
            if (in_array('report_code', $cols, true)) {
                try { $pdo->exec("ALTER TABLE reports DROP INDEX report_code"); } catch (Throwable $e) {}
                try { $pdo->exec("ALTER TABLE reports MODIFY COLUMN report_code VARCHAR(64) NULL DEFAULT NULL"); } catch (Throwable $e) {}
            }
        }

        // Enforce Barangay Ganayon, Lianga, Surigao del Sur map scope on legacy database records
        try {
            $pdo->exec("UPDATE location SET latitude=8.654518, longitude=126.099873 WHERE latitude > 8.67 OR latitude < 8.64 OR longitude > 126.12 OR longitude < 126.08");
            $pdo->exec("UPDATE reports SET latitude=8.654518, longitude=126.099873 WHERE latitude > 8.67 OR latitude < 8.64 OR longitude > 126.12 OR longitude < 126.08 OR latitude IS NULL");
        } catch (Throwable $e) {}

        // Auto-update generic Response Personnel positions to specific category specializations
        try {
            $pdo->exec("UPDATE Response_personnel SET position='Road Issue & Drainage Specialist' WHERE (LOWER(full_name) LIKE '%kyle%' OR personnel_id=1) AND position IN ('Response Personnel', 'Maintenance Personnel', '')");
            $pdo->exec("UPDATE Response_personnel SET position='Street Light & Electrical Specialist' WHERE (LOWER(full_name) LIKE '%mark%' OR personnel_id=2) AND position IN ('Response Personnel', 'Maintenance Personnel', '')");
            $pdo->exec("UPDATE Response_personnel SET position='General Response & Maintenance' WHERE position IN ('Response Personnel', 'Maintenance Personnel', '')");
            if (has_unified_users($pdo)) {
                $pdo->exec("UPDATE users SET position='Road Issue & Drainage Specialist' WHERE role='Response Personnel' AND (LOWER(name) LIKE '%kyle%' OR id=1) AND position IN ('Response Personnel', 'Maintenance Personnel', '')");
                $pdo->exec("UPDATE users SET position='Street Light & Electrical Specialist' WHERE role='Response Personnel' AND (LOWER(name) LIKE '%mark%' OR id=2) AND position IN ('Response Personnel', 'Maintenance Personnel', '')");
                $pdo->exec("UPDATE users SET position='General Response & Maintenance' WHERE role='Response Personnel' AND position IN ('Response Personnel', 'Maintenance Personnel', '')");
            }
        } catch (Throwable $e) {}

        // Auto-retrofit foreign key constraints on reports table
        try {
            $pdo->exec("ALTER TABLE reports DROP FOREIGN KEY fk_reports_reporter");
        } catch (Throwable $e) {}
        try {
            $pdo->exec("ALTER TABLE reports DROP FOREIGN KEY fk_rep_resident");
            $pdo->exec("ALTER TABLE reports ADD CONSTRAINT fk_rep_resident FOREIGN KEY (resident_id) REFERENCES Barangay_resident(resident_id) ON DELETE SET NULL");
        } catch (Throwable $e) {}

    } catch (Throwable $e) {
        // Catch and ignore migration exceptions if database user lacks permissions
    }
}

function get_all_categories(PDO $pdo): array {
    static $cats = null;
    if ($cats !== null) return $cats;

    try {
        $idCol = db_has_column($pdo, 'categories', 'category_id') ? 'category_id' : 'id';
        $cats = $pdo->query("SELECT *, {$idCol} AS category_id FROM categories ORDER BY {$idCol} ASC")->fetchAll(PDO::FETCH_ASSOC);
        if (!$cats) {
            $cats = [
                ['category_id' => 1, 'name' => 'Road Issue', 'icon' => '🚗', 'description' => 'Damaged roads'],
                ['category_id' => 2, 'name' => 'Street Light', 'icon' => '💡', 'description' => 'Broken streetlights'],
                ['category_id' => 3, 'name' => 'Drainage', 'icon' => '🌊', 'description' => 'Clogged drainage'],
                ['category_id' => 4, 'name' => 'Sanitation', 'icon' => '🗑', 'description' => 'Uncollected waste'],
                ['category_id' => 5, 'name' => 'Public Safety', 'icon' => '🛡', 'description' => 'Safety hazards'],
                ['category_id' => 6, 'name' => 'Water Supply', 'icon' => '💧', 'description' => 'Water issues'],
                ['category_id' => 7, 'name' => 'Flooding', 'icon' => '🌧️', 'description' => 'Flooding concerns'],
                ['category_id' => 8, 'name' => 'Other', 'icon' => '📌', 'description' => 'General issues']
            ];
        }
    } catch (Throwable $e) {
        $cats = [
            ['category_id' => 1, 'name' => 'Road Issue', 'icon' => '🚗', 'description' => 'Damaged roads'],
            ['category_id' => 2, 'name' => 'Street Light', 'icon' => '💡', 'description' => 'Broken streetlights'],
            ['category_id' => 3, 'name' => 'Drainage', 'icon' => '🌊', 'description' => 'Clogged drainage'],
            ['category_id' => 4, 'name' => 'Sanitation', 'icon' => '🗑', 'description' => 'Uncollected waste'],
            ['category_id' => 5, 'name' => 'Public Safety', 'icon' => '🛡', 'description' => 'Safety hazards'],
            ['category_id' => 6, 'name' => 'Water Supply', 'icon' => '💧', 'description' => 'Water issues'],
            ['category_id' => 7, 'name' => 'Flooding', 'icon' => '🌧️', 'description' => 'Flooding concerns'],
            ['category_id' => 8, 'name' => 'Other', 'icon' => '📌', 'description' => 'General issues']
        ];
    }
    return $cats;
}
