<?php
declare(strict_types=1);
ini_set('session.use_strict_mode', '1');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();
require_once __DIR__ . '/config.php';

$pdo = db();
ensure_schema($pdo);

function h($v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function go(string $url = 'index.php'): never { header("Location: $url"); exit; }
function flash(string $msg, string $type = 'success'): void { $_SESSION['flash'] = ['message' => $msg, 'type' => $type]; }
function current_user(): ?array { return $_SESSION['user'] ?? null; }
function has_unified_users(PDO $pdo): bool {
    static $exists = null;
    if ($exists === null) {
        $query = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
        $query->execute(['users']);
        $exists = (bool)$query->fetchColumn();
    }

    return $exists;
}
function is_staff(?array $u): bool { return $u && $u['role'] === 'Barangay Staff'; }
function is_admin(?array $u): bool { return $u && $u['role'] === 'System Administrator'; }
function csrf(): string { if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(24)); return $_SESSION['csrf']; }
function check_csrf(): void {
    $token = $_POST['csrf'] ?? '';
    if (!is_string($token) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $token)) {
        flash('Session expired or invalid form token. Please try again.', 'error');
        $page = is_string($_GET['page'] ?? null) ? $_GET['page'] : 'dashboard';
        go('?page=' . urlencode($page));
    }
}
function deny_access(): never {
    flash('You are not authorized to access that page or action.', 'error');
    go('?page=dashboard');
}
function report_scope(array $user, string $prefix = ''): array {
    if ($user['role'] === 'Barangay Resident') {
        return [$prefix . 'resident_id=?', [$user['id']]];
    }
    if ($user['role'] === 'Response Personnel') {
        return [$prefix . 'status != "Rejected"', []];
    }
    if ($user['role'] === 'Barangay Official') {
        return [$prefix . 'status != "Rejected"', []];
    }
    return ['1=1', []];
}

function role_can_access_page(array $user, string $page): bool {
    $shared = ['dashboard', 'profile', 'profile_edit', 'change_password', 'notif_settings', 'notifications', 'help', 'track', 'history', 'reports'];
    $rolePages = [
        'Barangay Resident' => ['report', 'track', 'history', 'reports'],
        'Barangay Staff' => ['track', 'reports', 'announcements', 'tasks', 'history', 'locations', 'analytics'],
        'Barangay Official' => ['track', 'reports', 'tasks', 'analytics', 'history', 'locations', 'announcements'],
        'Response Personnel' => ['track', 'reports', 'tasks', 'locations', 'history', 'analytics'],
        'System Administrator' => ['track', 'reports', 'announcements', 'tasks', 'locations', 'analytics', 'settings', 'users', 'logs', 'history', 'categories'],
    ];

    return in_array($page, $shared, true)
        || in_array($page, $rolePages[$user['role']] ?? [], true);
}

function sort_and_format_responders(array $responders, string $reportCategory = ''): array {
    $reportCategory = trim($reportCategory);
    $catLower = strtolower($reportCategory);

    // Key words mapped to categories
    $categoryKeywords = [
        'road' => ['road', 'pothole', 'asphalt', 'pavement', 'street damage', 'highway'],
        'street light' => ['light', 'lamp', 'electrical', 'electric', 'bulb', 'wire'],
        'sanitation' => ['sanitation', 'garbage', 'waste', 'trash', 'cleanup', 'cleanliness'],
        'flooding' => ['flood', 'water', 'drain', 'drainage', 'gutter', 'overflow'],
        'drainage' => ['drain', 'drainage', 'flood', 'sewer', 'gutter', 'culvert'],
        'public safety' => ['safety', 'security', 'rescue', 'emergency', 'patrol', 'hazard'],
        'water supply' => ['water', 'plumbing', 'pipe', 'leak', 'supply', 'faucet'],
    ];

    $matchedKeywords = [];
    foreach ($categoryKeywords as $key => $kws) {
        if ($key !== '' && str_contains($catLower, $key)) {
            $matchedKeywords = array_merge($matchedKeywords, $kws);
        }
    }
    if (empty($matchedKeywords) && $reportCategory !== '') {
        $words = explode(' ', str_replace(['&', '/', '-'], ' ', $catLower));
        foreach ($words as $w) {
            $w = trim($w);
            if (strlen($w) >= 3) {
                $matchedKeywords[] = $w;
            }
        }
    }

    $formatted = [];
    foreach ($responders as $resp) {
        $id = (int)($resp['personnel_id'] ?? ($resp['id'] ?? 0));
        $name = trim((string)($resp['full_name'] ?? ($resp['name'] ?? 'Personnel')));
        $position = trim((string)($resp['position'] ?? ''));
        if ($position === '' || $position === 'Response Personnel') {
            $position = 'General Response Personnel';
        }

        $isMatch = false;
        if (!empty($matchedKeywords)) {
            $posLower = strtolower($position);
            foreach ($matchedKeywords as $kw) {
                if (str_contains($posLower, $kw)) {
                    $isMatch = true;
                    break;
                }
            }
        }

        if ($isMatch) {
            $label = '⭐ ' . $name . ' — ' . $position . ' (Recommended for ' . $reportCategory . ')';
        } else {
            $label = $name . ' — Specialization: ' . $position;
        }

        $formatted[] = [
            'personnel_id' => $id,
            'full_name' => $name,
            'position' => $position,
            'label' => $label,
            'is_match' => $isMatch ? 1 : 0
        ];
    }

    // Sort: matched first, then by full_name ASC
    usort($formatted, function($a, $b) {
        if ($a['is_match'] !== $b['is_match']) {
            return $b['is_match'] <=> $a['is_match'];
        }
        return strcasecmp($a['full_name'], $b['full_name']);
    });

    return $formatted;
}

$u = current_user();

// Find accounts across all role tables without trusting a client-supplied role.
function find_users_by_credential(PDO $pdo, string $login): array {
    $login = strtolower(trim($login));
    $accounts = [
        [
            'SELECT resident_id AS id, full_name AS name, email, password, "Barangay Resident" AS role, phone_number AS phone, address, profile_photo FROM Barangay_resident WHERE LOWER(email)=?',
            [$login],
        ],
        [
            'SELECT staff_id AS id, full_name AS name, email, password, "Barangay Staff" AS role, phone_number AS phone, "" AS address, position, profile_photo FROM Barangay_staff WHERE LOWER(email)=?',
            [$login],
        ],
        [
            'SELECT official_id AS id, full_name AS name, email, password, "Barangay Official" AS role, phone_number AS phone, "" AS address, position, profile_photo FROM Barangay_official WHERE LOWER(email)=?',
            [$login],
        ],
        [
            'SELECT personnel_id AS id, full_name AS name, email, password, "Response Personnel" AS role, phone_number AS phone, "" AS address, position, profile_photo FROM Response_personnel WHERE LOWER(email)=?',
            [$login],
        ],
        [
            'SELECT admin_id AS id, full_name AS name, email, password, "System Administrator" AS role, "" AS phone, "" AS address, "Administrator" AS position, profile_photo FROM System_administrator WHERE LOWER(email)=? OR LOWER(username)=?',
            [$login, $login],
        ],
    ];
    $legacyMatches = [];

    foreach ($accounts as [$sql, $params]) {
        $query = $pdo->prepare($sql);
        $query->execute($params);
        $match = $query->fetch();
        if ($match) {
            $match['source'] = 'legacy';
            $match['is_active'] = 1;
            $legacyMatches[] = $match;
        }
    }

    if (!has_unified_users($pdo)) {
        return $legacyMatches;
    }

    $unifiedMatches = [];
    $unifiedQuery = $pdo->prepare('SELECT id AS auth_id, name, email, password_hash AS password, role, phone, address, position, avatar_path AS profile_photo, is_active FROM users WHERE LOWER(email)=?');
    $unifiedQuery->execute([$login]);
    $unified = $unifiedQuery->fetch();
    if ($unified) {
        $unifiedMatches[] = $unified;
    } elseif (count($legacyMatches) === 1 && $legacyMatches[0]['role'] === 'System Administrator') {
        $unifiedQuery->execute([strtolower($legacyMatches[0]['email'])]);
        $unified = $unifiedQuery->fetch();
        if ($unified) {
            $unifiedMatches[] = $unified;
        }
    }

    if (!$unifiedMatches) {
        return $legacyMatches;
    }

    $matches = [];
    foreach ($unifiedMatches as $account) {
        $account['source'] = 'users';
        $account['id'] = null;
        foreach ($legacyMatches as $index => $legacyAccount) {
            if (
                strtolower($legacyAccount['email']) === strtolower($account['email'])
                && $legacyAccount['role'] === $account['role']
            ) {
                $account['id'] = $legacyAccount['id'];
                unset($legacyMatches[$index]);
            }
        }
        $matches[] = $account;
    }

    return array_merge($matches, array_values($legacyMatches));
}

function ensure_role_account(PDO $pdo, array $user): int {
    if (!empty($user['id'])) {
        return (int)$user['id'];
    }

    $email = strtolower((string)$user['email']);
    $password = (string)$user['password'];
    $name = (string)$user['name'];
    $phone = (string)($user['phone'] ?? '');
    $address = (string)($user['address'] ?? '');
    $position = (string)($user['position'] ?? '');
    $photo = $user['profile_photo'] ?? null;

    $pdo->beginTransaction();
    try {
        if ($user['role'] === 'Barangay Resident') {
            $query = $pdo->prepare('SELECT resident_id FROM Barangay_resident WHERE LOWER(email)=?');
            $query->execute([$email]);
            $id = $query->fetchColumn();
            if (!$id) {
                $pdo->prepare('INSERT INTO Barangay_resident(full_name, email, password, phone_number, address, profile_photo) VALUES (?,?,?,?,?,?)')
                    ->execute([$name, $email, $password, $phone, $address, $photo]);
                $id = $pdo->lastInsertId();
            }
        } elseif ($user['role'] === 'Barangay Staff') {
            $query = $pdo->prepare('SELECT staff_id FROM Barangay_staff WHERE LOWER(email)=?');
            $query->execute([$email]);
            $id = $query->fetchColumn();
            if (!$id) {
                $pdo->prepare('INSERT INTO Barangay_staff(full_name, position, phone_number, email, password, profile_photo) VALUES (?,?,?,?,?,?)')
                    ->execute([$name, $position !== '' ? $position : 'Barangay Staff', $phone, $email, $password, $photo]);
                $id = $pdo->lastInsertId();
            }
        } elseif ($user['role'] === 'Barangay Official') {
            $query = $pdo->prepare('SELECT official_id FROM Barangay_official WHERE LOWER(email)=?');
            $query->execute([$email]);
            $id = $query->fetchColumn();
            if (!$id) {
                $pdo->prepare('INSERT INTO Barangay_official(full_name, position, phone_number, email, password, profile_photo) VALUES (?,?,?,?,?,?)')
                    ->execute([$name, $position !== '' ? $position : 'Barangay Official', $phone, $email, $password, $photo]);
                $id = $pdo->lastInsertId();
            }
        } elseif ($user['role'] === 'Response Personnel') {
            $query = $pdo->prepare('SELECT personnel_id FROM Response_personnel WHERE LOWER(email)=?');
            $query->execute([$email]);
            $id = $query->fetchColumn();
            if (!$id) {
                $pdo->prepare('INSERT INTO Response_personnel(full_name, position, phone_number, email, password, profile_photo) VALUES (?,?,?,?,?,?)')
                    ->execute([$name, $position !== '' ? $position : 'Response Personnel', $phone, $email, $password, $photo]);
                $id = $pdo->lastInsertId();
            }
        } elseif ($user['role'] === 'System Administrator') {
            $query = $pdo->prepare('SELECT admin_id FROM System_administrator WHERE LOWER(email)=?');
            $query->execute([$email]);
            $id = $query->fetchColumn();
            if (!$id) {
                $baseUsername = 'account' . (int)$user['auth_id'];
                $username = $baseUsername;
                $suffix = 1;
                $usernameQuery = $pdo->prepare('SELECT admin_id FROM System_administrator WHERE LOWER(username)=?');
                while (true) {
                    $usernameQuery->execute([strtolower($username)]);
                    if (!$usernameQuery->fetchColumn()) {
                        break;
                    }
                    $username = $baseUsername . '_' . $suffix++;
                }
                $pdo->prepare('INSERT INTO System_administrator(full_name, username, email, password, profile_photo) VALUES (?,?,?,?,?)')
                    ->execute([$name, $username, $email, $password, $photo]);
                $id = $pdo->lastInsertId();
            }
        } else {
            throw new RuntimeException('The account has an unsupported role.');
        }

        $pdo->commit();
        return (int)$id;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

// Handle All Form Submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if (!is_string($action)) {
        deny_access();
    }

    if ($action === 'logout') {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        flash('You have been logged out.');
        go('?page=login');
    }

    check_csrf();

    // Login Action
    if ($action === 'login') {
        $loginValue = $_POST['email'] ?? '';
        $passwordValue = $_POST['password'] ?? '';
        $loginInput = is_string($loginValue) ? trim($loginValue) : '';
        $password = is_string($passwordValue) ? $passwordValue : '';
        $accounts = $loginInput !== '' && strlen($loginInput) <= 190
            ? find_users_by_credential($pdo, $loginInput)
            : [];
        $validRoles = ['Barangay Resident', 'Barangay Staff', 'Barangay Official', 'Response Personnel', 'System Administrator'];
        $user = count($accounts) === 1
            && (int)$accounts[0]['is_active'] === 1
            && in_array($accounts[0]['role'], $validRoles, true)
            && password_verify($password, $accounts[0]['password'])
            ? $accounts[0]
            : null;

        if ($user) {
            unset($_SESSION['old_login']);
            $user['id'] = ensure_role_account($pdo, $user);
            if ($user['source'] === 'users') {
                $user['auth_id'] = (int)$user['auth_id'];
            } else {
                $user['auth_id'] = null;
            }
            session_regenerate_id(true);
            unset($user['password']);
            unset($user['source'], $user['is_active']);
            $_SESSION['user'] = $user;
            $pdo->prepare('INSERT INTO system_logs(action,user_email) VALUES (?,?)')->execute(['Login Successful (' . $user['role'] . ')', $user['email']]);
            flash('Welcome back, ' . $user['name'] . '.');
            go('?page=dashboard');
        } else {
            $_SESSION['old_login'] = $loginInput;
            flash('Invalid email/username or password.', 'error');
            go('?page=login');
        }
    }

    // Account Signup / Registration
    if ($action === 'signup') {
        $nameValue = $_POST['name'] ?? '';
        $emailValue = $_POST['email'] ?? '';
        $passwordValue = $_POST['password'] ?? '';
        $phoneValue = $_POST['phone'] ?? '';
        $addressValue = $_POST['address'] ?? '';
        $name = is_string($nameValue) ? trim($nameValue) : '';
        $email = is_string($emailValue) ? strtolower(trim($emailValue)) : '';
        $password = is_string($passwordValue) ? $passwordValue : '';
        $phone = is_string($phoneValue) ? trim($phoneValue) : '';
        $address = is_string($addressValue) ? trim($addressValue) : '';

        if ($name === '' || mb_strlen($name) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190 || strlen($password) < 8 || strlen($phone) > 40 || mb_strlen($address) > 255) {
            $_SESSION['old_signup'] = ['name' => $name, 'email' => $email, 'phone' => $phone, 'address' => $address];
            flash('Provide full name, valid email, and password with at least 8 characters.', 'error');
            go('?page=signup');
        }

        if (find_users_by_credential($pdo, $email)) {
            $_SESSION['old_signup'] = ['name' => $name, 'email' => $email, 'phone' => $phone, 'address' => $address];
            flash('That email is already registered.', 'error');
            go('?page=signup');
        }

        try {
            $hashed = password_hash($password, PASSWORD_DEFAULT);
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('INSERT INTO Barangay_resident(full_name, email, password, phone_number, address) VALUES (?,?,?,?,?)');
            $stmt->execute([$name, $email, $hashed, $phone, $address]);
            $newId = (int)$pdo->lastInsertId();
            $authId = null;
            if (has_unified_users($pdo)) {
                $pdo->prepare('INSERT INTO users(name, email, password_hash, role, phone, address, position) VALUES (?,?,?,?,?,?,?)')
                    ->execute([$name, $email, $hashed, 'Barangay Resident', $phone, $address, 'Resident']);
                $authId = (int)$pdo->lastInsertId();
            }
            $pdo->commit();

            session_regenerate_id(true);
            $_SESSION['user'] = [
                'id' => $newId, 'name' => $name, 'email' => $email, 'role' => 'Barangay Resident',
                'phone' => $phone, 'address' => $address, 'position' => 'Resident', 'profile_photo' => null,
                'auth_id' => $authId
            ];
            $pdo->prepare('INSERT INTO system_logs(action,user_email) VALUES (?,?)')->execute(['Account Registration (Barangay Resident)', $email]);
            flash('Account registered successfully as Barangay Resident. Welcome to ResolveHub.');
            go('?page=dashboard');
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e->getCode() !== '23000') {
                throw $e;
            }
            flash('That email is already registered.', 'error');
            go('?page=signup');
        }
    }

    // Request Password Reset Code
    if ($action === 'request_reset') {
        $loginInput = trim((string)($_POST['email'] ?? ''));
        if ($loginInput === '') {
            flash('Please enter your registered email address or username.', 'error');
            go('?page=forgot_password');
        }

        $accounts = find_users_by_credential($pdo, $loginInput);
        if (!$accounts) {
            flash('No registered account found matching "' . h($loginInput) . '".', 'error');
            go('?page=forgot_password');
        }

        $targetAccount = $accounts[0];
        $code = (string)random_int(100000, 999999);
        $_SESSION['reset_data'] = [
            'email' => $targetAccount['email'],
            'role' => $targetAccount['role'],
            'code' => $code,
            'time' => time(),
        ];

        flash('Security code generated! Enter verification code [' . $code . '] below to reset your password.', 'success');
        go('?page=forgot_password');
    }

    // Confirm Password Reset
    if ($action === 'confirm_reset') {
        $resetData = $_SESSION['reset_data'] ?? null;
        if (!$resetData) {
            flash('Password reset session expired. Please try again.', 'error');
            go('?page=forgot_password');
        }

        $enteredCode = trim((string)($_POST['reset_code'] ?? ''));
        $newPassword = (string)($_POST['new_password'] ?? '');
        $confirmPassword = (string)($_POST['confirm_password'] ?? '');

        if ($enteredCode !== $resetData['code']) {
            flash('Invalid verification code. Please check the 6-digit code provided.', 'error');
            go('?page=forgot_password');
        }

        if (strlen($newPassword) < 8) {
            flash('Your new password must be at least 8 characters long.', 'error');
            go('?page=forgot_password');
        }

        if ($newPassword !== $confirmPassword) {
            flash('New password and confirm password do not match.', 'error');
            go('?page=forgot_password');
        }

        $targetEmail = $resetData['email'];
        $targetRole = $resetData['role'];
        $hashed = password_hash($newPassword, PASSWORD_DEFAULT);

        try {
            $pdo->beginTransaction();

            // Update in role tables
            $pdo->prepare('UPDATE Barangay_resident SET password=? WHERE LOWER(email)=?')->execute([$hashed, strtolower($targetEmail)]);
            $pdo->prepare('UPDATE Barangay_staff SET password=? WHERE LOWER(email)=?')->execute([$hashed, strtolower($targetEmail)]);
            $pdo->prepare('UPDATE Barangay_official SET password=? WHERE LOWER(email)=?')->execute([$hashed, strtolower($targetEmail)]);
            $pdo->prepare('UPDATE Response_personnel SET password=? WHERE LOWER(email)=?')->execute([$hashed, strtolower($targetEmail)]);
            $pdo->prepare('UPDATE System_administrator SET password=? WHERE LOWER(email)=? OR LOWER(username)=?')->execute([$hashed, strtolower($targetEmail), strtolower($targetEmail)]);

            // Update in unified users table if available
            if (has_unified_users($pdo)) {
                $pwdCol = db_has_column($pdo, 'users', 'password_hash') ? 'password_hash' : 'password';
                $pdo->prepare("UPDATE users SET {$pwdCol}=? WHERE LOWER(email)=?")->execute([$hashed, strtolower($targetEmail)]);
            }

            $pdo->prepare('INSERT INTO system_logs(action,user_email) VALUES (?,?)')->execute(['Password Reset Successful (' . $targetRole . ')', $targetEmail]);
            $pdo->commit();

            unset($_SESSION['reset_data']);
            flash('Your password has been reset successfully! You can now log in with your new password.');
            go('?page=login');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            flash('Failed to reset password: ' . $e->getMessage(), 'error');
            go('?page=forgot_password');
        }
    }

    // Cancel Password Reset
    if ($action === 'cancel_reset') {
        unset($_SESSION['reset_data']);
        flash('Password reset cancelled.');
        go('?page=forgot_password');
    }

    if (!$u) { flash('Please sign in first.', 'error'); go('?page=login'); }

    $actionRoles = [
        'create_report' => ['Barangay Resident'],
        'verify_report' => ['Barangay Staff', 'System Administrator'],
        'unverify_report' => ['Barangay Staff', 'System Administrator'],
        'reject_report' => ['Barangay Staff', 'System Administrator'],
        'assign_report' => ['Barangay Official', 'System Administrator'],
        'resolve_report' => ['Response Personnel', 'System Administrator'],
        'delete_report' => ['Barangay Resident', 'Barangay Staff', 'System Administrator'],
        'update_report' => ['Barangay Resident', 'Barangay Staff', 'System Administrator'],
        'create_announcement' => ['Barangay Staff', 'System Administrator'],
        'delete_announcement' => ['Barangay Staff', 'System Administrator'],
        'create_task' => ['Barangay Staff', 'Barangay Official', 'System Administrator'],
        'update_task_status' => ['Barangay Staff', 'Barangay Official', 'Response Personnel', 'System Administrator'],
        'delete_task' => ['Barangay Staff', 'Barangay Official', 'System Administrator'],
        'create_location' => ['System Administrator'],
        'delete_location' => ['System Administrator'],
        'save_settings' => ['System Administrator'],
        'create_category' => ['System Administrator'],
        'update_category' => ['System Administrator'],
        'delete_category' => ['System Administrator'],
        'delete_user' => ['System Administrator'],
        'create_user' => ['System Administrator'],
        'update_personnel_specialization' => ['Barangay Staff', 'Barangay Official', 'System Administrator'],
        'change_password' => ['Barangay Resident', 'Barangay Staff', 'Barangay Official', 'Response Personnel', 'System Administrator'],
        'update_profile' => ['Barangay Resident', 'Barangay Staff', 'Barangay Official', 'Response Personnel', 'System Administrator'],
        'mark_read' => ['Barangay Resident', 'Barangay Staff', 'Barangay Official', 'Response Personnel', 'System Administrator'],
        'post_report_message' => ['Barangay Resident', 'Barangay Staff', 'Barangay Official', 'Response Personnel', 'System Administrator'],
        'edit_report_message' => ['Barangay Resident', 'Barangay Staff', 'Barangay Official', 'Response Personnel', 'System Administrator'],
        'delete_report_message' => ['Barangay Resident', 'Barangay Staff', 'Barangay Official', 'Response Personnel', 'System Administrator'],
    ];
    if (isset($actionRoles[$action]) && !in_array($u['role'], $actionRoles[$action], true)) {
        deny_access();
    }

    // Create Report
    if ($action === 'create_report') {
        if (isset($_POST['categories']) && is_array($_POST['categories']) && !empty($_POST['categories'])) {
            $category = implode(', ', array_filter(array_map('trim', $_POST['categories'])));
        } else {
            $category = trim((string)($_POST['category'] ?? 'Other'));
        }
        if ($category === '') $category = 'Other';

        $title = trim($_POST['title'] ?? '');
        if ($title === '') {
            $title = ($category !== 'Other') ? ($category . ' Report') : 'Community Issue';
        }

        $description = trim($_POST['description'] ?? '');
        $location = trim($_POST['location'] ?? '');
        $priority = $_POST['priority'] ?? 'Normal';
        $lat = !empty($_POST['latitude']) ? (float)$_POST['latitude'] : null;
        $lng = !empty($_POST['longitude']) ? (float)$_POST['longitude'] : null;

        if ($category === '' || $description === '' || $location === '') {
            flash('Please complete all required fields.', 'error');
            go('?page=report');
        }

        $resId = null; $stfId = null; $offId = null; $psnId = null;

        if ($u['role'] === 'Barangay Resident') {
            $chk = $pdo->prepare('SELECT resident_id FROM Barangay_resident WHERE resident_id=? OR LOWER(email)=?');
            $chk->execute([$u['id'], strtolower($u['email'])]);
            $resId = $chk->fetchColumn() ?: null;
            if (!$resId && !empty($u['email'])) {
                $pwd = password_hash('password123', PASSWORD_DEFAULT);
                $stmtIns = $pdo->prepare('INSERT INTO Barangay_resident(full_name, phone_number, email, password, address) VALUES (?,?,?,?,?)');
                $stmtIns->execute([$u['name'], $u['phone'] ?? '', strtolower($u['email']), $pwd, $u['address'] ?? '']);
                $resId = (int)$pdo->lastInsertId();
            }
        } elseif ($u['role'] === 'Barangay Staff') {
            $chk = $pdo->prepare('SELECT staff_id FROM Barangay_staff WHERE staff_id=? OR LOWER(email)=?');
            $chk->execute([$u['id'], strtolower($u['email'])]);
            $stfId = $chk->fetchColumn() ?: null;
        } elseif ($u['role'] === 'Barangay Official') {
            $chk = $pdo->prepare('SELECT official_id FROM Barangay_official WHERE official_id=? OR LOWER(email)=?');
            $chk->execute([$u['id'], strtolower($u['email'])]);
            $offId = $chk->fetchColumn() ?: null;
        } elseif ($u['role'] === 'Response Personnel') {
            $chk = $pdo->prepare('SELECT personnel_id FROM Response_personnel WHERE personnel_id=? OR LOWER(email)=?');
            $chk->execute([$u['id'], strtolower($u['email'])]);
            $psnId = $chk->fetchColumn() ?: null;
        }

        try {
            if (db_has_column($pdo, 'reports', 'report_code')) {
                $code = 'RH-' . strtoupper(bin2hex(random_bytes(3)));
                $stmt = $pdo->prepare('INSERT INTO reports(resident_id, staff_id, official_id, personnel_id, title, description, category, location, latitude, longitude, status, priority, report_code) VALUES (?,?,?,?,?,?,?,?,?,?,\'Pending\',?,?)');
                $stmt->execute([$resId, $stfId, $offId, $psnId, $title, $description, $category, $location, $lat, $lng, $priority, $code]);
            } else {
                $stmt = $pdo->prepare('INSERT INTO reports(resident_id, staff_id, official_id, personnel_id, title, description, category, location, latitude, longitude, status, priority) VALUES (?,?,?,?,?,?,?,?,?,?,\'Pending\',?)');
                $stmt->execute([$resId, $stfId, $offId, $psnId, $title, $description, $category, $location, $lat, $lng, $priority]);
            }
            $reportId = (int)$pdo->lastInsertId();
        } catch (Throwable $e) {
            if (!empty($u['auth_id'])) {
                try {
                    if (db_has_column($pdo, 'reports', 'report_code')) {
                        $code = 'RH-' . strtoupper(bin2hex(random_bytes(3)));
                        $stmt = $pdo->prepare('INSERT INTO reports(resident_id, staff_id, official_id, personnel_id, title, description, category, location, latitude, longitude, status, priority, report_code) VALUES (?,?,?,?,?,?,?,?,?,?,\'Pending\',?,?)');
                        $stmt->execute([$u['auth_id'], $stfId, $offId, $psnId, $title, $description, $category, $location, $lat, $lng, $priority, $code]);
                    } else {
                        $stmt = $pdo->prepare('INSERT INTO reports(resident_id, staff_id, official_id, personnel_id, title, description, category, location, latitude, longitude, status, priority) VALUES (?,?,?,?,?,?,?,?,?,?,\'Pending\',?)');
                        $stmt->execute([$u['auth_id'], $stfId, $offId, $psnId, $title, $description, $category, $location, $lat, $lng, $priority]);
                    }
                    $reportId = (int)$pdo->lastInsertId();
                } catch (Throwable $e2) {
                    flash('Failed to submit report: ' . $e2->getMessage(), 'error');
                    go('?page=report');
                }
            } else {
                flash('Failed to submit report: ' . $e->getMessage(), 'error');
                go('?page=report');
            }
        }

        // Save Multiple Attachments
        if (!empty($_POST['webcam_photos'])) {
            $webcamPhotos = json_decode($_POST['webcam_photos'], true);
            if (is_array($webcamPhotos)) {
                $dir = __DIR__ . '/uploads';
                if (!is_dir($dir)) mkdir($dir, 0777, true);
                foreach ($webcamPhotos as $idx => $dataUrl) {
                    if (str_starts_with($dataUrl, 'data:image')) {
                        list($type, $data) = explode(';', $dataUrl);
                        list(, $data)      = explode(',', $data);
                        $decoded = base64_decode($data);
                        $saveName = 'webcam_' . $reportId . '_' . time() . '_' . $idx . '.jpg';
                        file_put_contents($dir . '/' . $saveName, $decoded);

                        $pdo->prepare('INSERT INTO attachments(report_id, file_name, file_path, file_type, attachment_type) VALUES (?,?,?,?,\'Initial Evidence\')')
                            ->execute([$reportId, $saveName, 'uploads/' . $saveName, 'image/jpeg']);
                    }
                }
            }
        }

        $groupsToProcess = [];
        if (isset($_FILES['attachment'])) $groupsToProcess[] = $_FILES['attachment'];
        if (isset($_FILES['attachment_gallery'])) $groupsToProcess[] = $_FILES['attachment_gallery'];

        $dir = __DIR__ . '/uploads';
        if (!is_dir($dir)) mkdir($dir, 0777, true);

        foreach ($groupsToProcess as $fileGroup) {
            if (empty($fileGroup['name'])) continue;

            $names = is_array($fileGroup['name']) ? $fileGroup['name'] : [$fileGroup['name']];
            $tmpNames = is_array($fileGroup['tmp_name']) ? $fileGroup['tmp_name'] : [$fileGroup['tmp_name']];
            $errors = is_array($fileGroup['error']) ? $fileGroup['error'] : [$fileGroup['error']];

            foreach ($names as $idx => $origName) {
                if (($errors[$idx] ?? -1) === UPLOAD_ERR_OK && !empty($tmpNames[$idx])) {
                    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                    if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'pdf', 'doc', 'docx'], true)) {
                        $saveName = 'evidence_' . $reportId . '_' . time() . '_' . $idx . '.' . $ext;
                        $target = $dir . '/' . $saveName;

                        if (move_uploaded_file($tmpNames[$idx], $target)) {
                            $mimeType = mime_content_type($target) ?: ('image/' . $ext);
                            $pdo->prepare('INSERT INTO attachments(report_id, file_name, file_path, file_type, attachment_type) VALUES (?,?,?,?,\'Initial Evidence\')')
                                ->execute([$reportId, $origName, 'uploads/' . $saveName, $mimeType]);
                        }
                    }
                }
            }
        }

        // Notify Resident
        $pdo->prepare('INSERT INTO notification(user_id, role_target, message, type) VALUES (?, \'Barangay Resident\', ?, \'Report Created\')')
            ->execute([$u['id'], 'Your report #' . $reportId . ' ("' . $title . '") has been submitted successfully and is awaiting staff verification.']);

        // Notify Staff
        $pdo->prepare('INSERT INTO notification(user_id, role_target, message, type) VALUES (NULL, \'Barangay Staff\', ?, \'Verification Required\')')
            ->execute(['New report #' . $reportId . ' submitted by resident: "' . $title . '" at ' . $location . '. Awaiting verification.']);

        $pdo->prepare('INSERT INTO system_logs(action,user_email) VALUES (?,?)')->execute(['Created Report #' . $reportId, $u['email']]);
        flash('Report submitted successfully and logged for barangay staff verification.');
        go('?page=reports&detail=' . $reportId);
    }

    // Staff Verify Report
    if ($action === 'verify_report' && (is_staff($u) || is_admin($u))) {
        $reportId = (int)($_POST['report_id'] ?? 0);
        $stfId = ($u['role'] === 'Barangay Staff') ? $u['id'] : null;

        $pdo->prepare('UPDATE reports SET is_verified=1, verified_by=?, verified_at=NOW(), staff_id=COALESCE(?, staff_id) WHERE report_id=?')
            ->execute([$stfId, $stfId, $reportId]);

        $rep = $pdo->prepare('SELECT resident_id, title FROM reports WHERE report_id=?');
        $rep->execute([$reportId]);
        $row = $rep->fetch();
        if ($row && $row['resident_id']) {
            $pdo->prepare('INSERT INTO notification(user_id, role_target, message, type) VALUES (?, \'Barangay Resident\', ?, \'Report Verification\')')
                ->execute([$row['resident_id'], 'Your report #' . $reportId . ' ("' . $row['title'] . '") has been verified by Barangay Staff and forwarded to Officials.']);
        }
        $pdo->prepare('INSERT INTO notification(user_id, role_target, message, type) VALUES (NULL, \'Barangay Official\', ?, \'Assignment Pending\')')
            ->execute(['Report #' . $reportId . ' verified by Staff and is awaiting priority assignment.']);

        $pdo->prepare('INSERT INTO system_logs(action,user_email) VALUES (?,?)')->execute(['Verified Report #' . $reportId, $u['email']]);
        flash('Report #' . $reportId . ' verified successfully.');
        go('?page=reports&detail=' . $reportId);
    }

    // Staff Unverify / Cancel Verification
    if ($action === 'unverify_report' && (is_staff($u) || is_admin($u))) {
        $reportId = (int)($_POST['report_id'] ?? 0);

        $pdo->prepare('UPDATE reports SET is_verified=0, verified_by=NULL, verified_at=NULL WHERE report_id=?')
            ->execute([$reportId]);

        $pdo->prepare('INSERT INTO system_logs(action,user_email) VALUES (?,?)')->execute(['Cancelled Verification on Report #' . $reportId, $u['email']]);
        flash('Verification for Report #' . $reportId . ' has been cancelled. Report returned to Pending queue.');
        go('?page=reports&detail=' . $reportId);
    }

    // Staff Reject Report
    if ($action === 'reject_report' && (is_staff($u) || is_admin($u))) {
        $reportId = (int)($_POST['report_id'] ?? 0);
        $rejectionReason = trim($_POST['rejection_reason'] ?? '');
        $stfId = ($u['role'] === 'Barangay Staff') ? $u['id'] : null;

        if ($rejectionReason === '') {
            flash('Please provide a rejection reason explaining why the report is being rejected.', 'error');
            go('?page=reports&detail=' . $reportId);
        }

        $pdo->prepare('UPDATE reports SET status=\'Rejected\', is_verified=0, rejection_reason=?, staff_id=COALESCE(?, staff_id), updated_at=NOW() WHERE report_id=?')
            ->execute([$rejectionReason, $stfId, $reportId]);

        $rep = $pdo->prepare('SELECT resident_id, title FROM reports WHERE report_id=?');
        $rep->execute([$reportId]);
        $row = $rep->fetch();
        if ($row && $row['resident_id']) {
            $pdo->prepare('INSERT INTO notification(user_id, role_target, message, type) VALUES (?, \'Barangay Resident\', ?, \'Report Rejection\')')
                ->execute([$row['resident_id'], 'Your report #' . $reportId . ' ("' . $row['title'] . '") was rejected by Barangay Staff. Reason: ' . $rejectionReason]);
        }

        $pdo->prepare('INSERT INTO system_logs(action,user_email) VALUES (?,?)')->execute(['Rejected Report #' . $reportId, $u['email']]);
        flash('Report #' . $reportId . ' has been rejected.');
        go('?page=reports&detail=' . $reportId);
    }

    // Post Report Message / Follow-up Comment
    if ($action === 'post_report_message' && $u) {
        $reportId = (int)($_POST['report_id'] ?? 0);
        $messageContent = trim($_POST['message'] ?? '');

        if ($reportId < 1 || $messageContent === '') {
            flash('Please enter a message before sending.', 'error');
            go('?page=reports&detail=' . $reportId);
        }

        // Verify user has access to this report via scope
        [$chkScope, $chkParams] = report_scope($u, 'r.');
        $chkQuery = $pdo->prepare('SELECT r.report_id, r.title, r.resident_id, r.staff_id, r.official_id, r.personnel_id FROM reports r WHERE r.report_id=? AND ' . $chkScope);
        $chkQuery->execute(array_merge([$reportId], $chkParams));
        $repData = $chkQuery->fetch();

        if (!$repData) {
            deny_access();
        }

        $senderName = $u['name'] ?? 'User';
        $senderRole = $u['role'] ?? 'User';
        $senderEmail = $u['email'] ?? '';

        $pdo->prepare('INSERT INTO report_messages(report_id, sender_email, sender_name, sender_role, message) VALUES (?,?,?,?,?)')
            ->execute([$reportId, $senderEmail, $senderName, $senderRole, $messageContent]);

        // Notifications
        $shortMsg = mb_strlen($messageContent) > 60 ? mb_substr($messageContent, 0, 57) . '...' : $messageContent;
        if ($u['role'] === 'Barangay Resident') {
            // Notify staff & officials about resident's follow-up message
            $pdo->prepare('INSERT INTO notification(user_id, role_target, message, type) VALUES (NULL, \'Barangay Staff\', ?, \'Report Message\')')
                ->execute(['New follow-up on Report #' . $reportId . ' by Resident ' . $senderName . ': "' . $shortMsg . '"']);
            $pdo->prepare('INSERT INTO notification(user_id, role_target, message, type) VALUES (NULL, \'Barangay Official\', ?, \'Report Message\')')
                ->execute(['New follow-up on Report #' . $reportId . ' by Resident ' . $senderName . ': "' . $shortMsg . '"']);
        } else {
            // Notify resident about response/update from staff/official/responder
            if (!empty($repData['resident_id'])) {
                $pdo->prepare('INSERT INTO notification(user_id, role_target, message, type) VALUES (?, \'Barangay Resident\', ?, \'Report Update Message\')')
                    ->execute([$repData['resident_id'], 'New update message on Report #' . $reportId . ' from ' . $senderRole . ' (' . $senderName . '): "' . $shortMsg . '"']);
            }
        }

        $pdo->prepare('INSERT INTO system_logs(action,user_email) VALUES (?,?)')->execute(['Posted message on Report #' . $reportId, $senderEmail]);
        flash('Follow-up message posted successfully.');
        go('?page=reports&detail=' . $reportId);
    }

    // Edit Follow-up Message
    if ($action === 'edit_report_message') {
        $msgId = (int)($_POST['message_id'] ?? 0);
        $reportId = (int)($_POST['report_id'] ?? 0);
        $newContent = trim((string)($_POST['message'] ?? ''));

        if ($msgId < 1 || $reportId < 1 || $newContent === '') {
            flash('Please enter valid message content.', 'error');
            go('?page=reports&detail=' . $reportId);
        }

        $stmtMsg = $pdo->prepare('SELECT * FROM report_messages WHERE message_id=? AND report_id=?');
        $stmtMsg->execute([$msgId, $reportId]);
        $existingMsg = $stmtMsg->fetch();

        if (!$existingMsg) {
            flash('Follow-up message not found.', 'error');
            go('?page=reports&detail=' . $reportId);
        }

        if (strtolower((string)$existingMsg['sender_email']) !== strtolower((string)$u['email']) && !is_admin($u)) {
            deny_access();
        }

        $pdo->prepare('UPDATE report_messages SET message=? WHERE message_id=?')->execute([$newContent, $msgId]);
        $pdo->prepare('INSERT INTO system_logs(action,user_email) VALUES (?,?)')->execute(['Updated message #' . $msgId . ' on Report #' . $reportId, $u['email']]);
        flash('Follow-up message updated successfully.');
        go('?page=reports&detail=' . $reportId);
    }

    // Delete Follow-up Message
    if ($action === 'delete_report_message') {
        $msgId = (int)($_POST['message_id'] ?? 0);
        $reportId = (int)($_POST['report_id'] ?? 0);

        if ($msgId < 1 || $reportId < 1) {
            flash('Invalid message request.', 'error');
            go('?page=reports&detail=' . $reportId);
        }

        $stmtMsg = $pdo->prepare('SELECT * FROM report_messages WHERE message_id=? AND report_id=?');
        $stmtMsg->execute([$msgId, $reportId]);
        $existingMsg = $stmtMsg->fetch();

        if (!$existingMsg) {
            flash('Follow-up message not found.', 'error');
            go('?page=reports&detail=' . $reportId);
        }

        if (strtolower((string)$existingMsg['sender_email']) !== strtolower((string)$u['email']) && !is_admin($u)) {
            deny_access();
        }

        $pdo->prepare('DELETE FROM report_messages WHERE message_id=?')->execute([$msgId]);
        $pdo->prepare('INSERT INTO system_logs(action,user_email) VALUES (?,?)')->execute(['Deleted message #' . $msgId . ' from Report #' . $reportId, $u['email']]);
        flash('Follow-up message deleted.');
        go('?page=reports&detail=' . $reportId);
    }

    // Official Assign Report (Enforces Rule: Must be verified first)
    if ($action === 'assign_report' && ($u['role'] === 'Barangay Official' || is_admin($u))) {
        $reportId = (int)($_POST['report_id'] ?? 0);
        $personnelId = (int)($_POST['personnel_id'] ?? 0);
        $priority = $_POST['priority'] ?? 'Normal';
        $urgencyNotes = trim($_POST['urgency_notes'] ?? '');
        $offId = ($u['role'] === 'Barangay Official') ? $u['id'] : null;

        // Rule Enforcer: Report must be verified by staff before assignment
        $ver = $pdo->prepare('SELECT is_verified FROM reports WHERE report_id=?');
        $ver->execute([$reportId]);
        if (!$ver->fetchColumn()) {
            flash('Business Rule Violation: Barangay staff must verify a report before it can be assigned for action.', 'error');
            go('?page=reports&detail=' . $reportId);
        }

        if ($reportId > 0 && $personnelId > 0) {
            $pdo->prepare('UPDATE reports SET personnel_id=?, official_id=COALESCE(?, official_id), priority=?, urgency_notes=?, status=\'In Progress\', updated_at=NOW() WHERE report_id=?')
                ->execute([$personnelId, $offId, $priority, $urgencyNotes, $reportId]);

            $pdo->prepare('INSERT INTO task(personnel_id, assigned_by, task_description, status, dae_date) VALUES (?,?,?,?,?)')
                ->execute([$personnelId, $u['id'], 'Respond to report #' . $reportId . ': ' . $urgencyNotes, 'In Progress', date('Y-m-d', strtotime('+2 days'))]);

            // Notify Assigned Response Personnel
            $pdo->prepare('INSERT INTO notification(user_id, role_target, message, type) VALUES (?, \'Response Personnel\', ?, \'Task Assignment\')')
                ->execute([$personnelId, 'New task assigned: Priority ' . $priority . ' - Report #' . $reportId . '. Notes: ' . $urgencyNotes]);

            // Notify Resident
            $repRes = $pdo->prepare('SELECT resident_id, title FROM reports WHERE report_id=?');
            $repRes->execute([$reportId]);
            $resRow = $repRes->fetch();
            if ($resRow && $resRow['resident_id']) {
                $pdo->prepare('INSERT INTO notification(user_id, role_target, message, type) VALUES (?, \'Barangay Resident\', ?, \'Status Update\')')
                    ->execute([$resRow['resident_id'], 'Your report "' . $resRow['title'] . '" has been assigned to Response Personnel for resolution.']);
            }

            flash('Report prioritized and assigned to Response Personnel.');
        }
        go('?page=reports&detail=' . $reportId);
    }

    // Response Personnel Resolve Report (Enforces Rule: Mandatory Proof of Resolution)
    if ($action === 'resolve_report' && ($u['role'] === 'Response Personnel' || is_admin($u))) {
        $reportId = (int)($_POST['report_id'] ?? 0);
        $status = $_POST['status'] ?? 'In Progress';
        $psnId = ($u['role'] === 'Response Personnel') ? $u['id'] : null;

        if (!in_array($status, ['In Progress', 'Resolved'], true)) {
            flash('Choose a valid report status.', 'error');
            go('?page=reports');
        }
        if ($u['role'] === 'Response Personnel') {
            $checkReport = $pdo->prepare('SELECT personnel_id FROM reports WHERE report_id=?');
            $checkReport->execute([$reportId]);
            $currentPsn = $checkReport->fetchColumn();
            if (empty($currentPsn)) {
                $pdo->prepare('UPDATE reports SET personnel_id=? WHERE report_id=?')->execute([$u['id'], $reportId]);
            }
        }

        $proofPath = null;
        $dir = __DIR__ . '/uploads';
        if (!is_dir($dir)) mkdir($dir, 0777, true);

        // 1. Process Multiple File Uploads (proofs[])
        if (isset($_FILES['proofs']) && is_array($_FILES['proofs']['name'])) {
            foreach ($_FILES['proofs']['name'] as $i => $origName) {
                if ($_FILES['proofs']['error'][$i] === UPLOAD_ERR_OK) {
                    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                    if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                        $saveName = 'proof_' . $reportId . '_' . time() . '_' . $i . '.' . $ext;
                        $target = $dir . '/' . $saveName;
                        if (move_uploaded_file($_FILES['proofs']['tmp_name'][$i], $target)) {
                            $savedPath = 'uploads/' . $saveName;
                            if (!$proofPath) $proofPath = $savedPath;
                            $mimeType = mime_content_type($target) ?: ('image/' . $ext);
                            $pdo->prepare('INSERT INTO attachments(report_id, file_name, file_path, file_type, attachment_type) VALUES (?,?,?,?,\'Proof of Resolution\')')
                                ->execute([$reportId, $origName, $savedPath, $mimeType]);
                        }
                    }
                }
            }
        }

        // 2. Process Single File Upload (proof)
        if (!$proofPath && isset($_FILES['proof']) && $_FILES['proof']['error'] === UPLOAD_ERR_OK) {
            $origName = $_FILES['proof']['name'];
            $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                $saveName = 'proof_' . $reportId . '_' . time() . '.' . $ext;
                $target = $dir . '/' . $saveName;
                if (move_uploaded_file($_FILES['proof']['tmp_name'], $target)) {
                    $proofPath = 'uploads/' . $saveName;
                    $mimeType = mime_content_type($target) ?: ('image/' . $ext);
                    $pdo->prepare('INSERT INTO attachments(report_id, file_name, file_path, file_type, attachment_type) VALUES (?,?,?,?,\'Proof of Resolution\')')
                        ->execute([$reportId, $origName, $proofPath, $mimeType]);
                }
            }
        }

        // 3. Process Snapped Camera Photos (webcam_photos JSON)
        if (!empty($_POST['webcam_photos'])) {
            $webcamPhotos = json_decode($_POST['webcam_photos'], true);
            if (is_array($webcamPhotos)) {
                foreach ($webcamPhotos as $idx => $dataUrl) {
                    if (str_starts_with($dataUrl, 'data:image')) {
                        list($type, $data) = explode(';', $dataUrl);
                        list(, $data)      = explode(',', $data);
                        $decoded = base64_decode($data);
                        if ($decoded !== false) {
                            $saveName = 'proof_cam_' . $reportId . '_' . time() . '_' . $idx . '.jpg';
                            file_put_contents($dir . '/' . $saveName, $decoded);
                            $savedPath = 'uploads/' . $saveName;
                            if (!$proofPath) $proofPath = $savedPath;
                            $pdo->prepare('INSERT INTO attachments(report_id, file_name, file_path, file_type, attachment_type) VALUES (?,?,?,?,\'Proof of Resolution\')')
                                ->execute([$reportId, $saveName, $savedPath, 'image/jpeg']);
                        }
                    }
                }
            }
        }

        // Rule Enforcer: Mandatory proof of resolution for resolved status
        if ($status === 'Resolved' && empty($proofPath)) {
            $existingProof = $pdo->prepare('SELECT proof_of_resolution FROM reports WHERE report_id=?');
            $existingProof->execute([$reportId]);
            $proofPath = $existingProof->fetchColumn() ?: null;

            if (empty($proofPath)) {
                flash('Business Rule Violation: An after-action proof of resolution photo is required to mark an issue as Resolved.', 'error');
                go('?page=reports&detail=' . $reportId);
            }
        }

        $pdo->prepare('UPDATE reports SET status=?, personnel_id=COALESCE(?, personnel_id), proof_of_resolution=COALESCE(?, proof_of_resolution), updated_at=NOW() WHERE report_id=?')
            ->execute([$status, $psnId, $proofPath, $reportId]);

        // Notify Resident
        $repRes = $pdo->prepare('SELECT resident_id, title FROM reports WHERE report_id=?');
        $repRes->execute([$reportId]);
        $resRow = $repRes->fetch();
        if ($resRow && $resRow['resident_id']) {
            $pdo->prepare('INSERT INTO notification(user_id, role_target, message, type) VALUES (?, \'Barangay Resident\', ?, \'Issue Resolved\')')
                ->execute([$resRow['resident_id'], 'Your report "' . $resRow['title'] . '" status updated to: ' . $status . '. Proof of resolution attached.']);
        }

        // Notify Staff & Officials
        $pdo->prepare('INSERT INTO notification(user_id, role_target, message, type) VALUES (NULL, \'Barangay Staff\', ?, \'Report Resolved\')')
            ->execute(['Report #' . $reportId . ' status updated to ' . $status . ' by Response Personnel.']);
        $pdo->prepare('INSERT INTO notification(user_id, role_target, message, type) VALUES (NULL, \'Barangay Official\', ?, \'Report Resolved\')')
            ->execute(['Report #' . $reportId . ' status updated to ' . $status . ' by Response Personnel.']);

        flash('Report status updated to ' . $status . '.');
        go('?page=reports&detail=' . $reportId);
    }

    // Delete Report
    if ($action === 'delete_report') {
        $reportId = (int)($_POST['report_id'] ?? 0);
        if ($reportId > 0) {
            if ($u['role'] === 'Barangay Resident') {
                $chk = $pdo->prepare('SELECT resident_id FROM reports WHERE report_id=?');
                $chk->execute([$reportId]);
                $ownerId = $chk->fetchColumn();
                if ((int)$ownerId !== (int)$u['id']) {
                    deny_access();
                }
            }
            $pdo->prepare('DELETE FROM reports WHERE report_id=?')->execute([$reportId]);
            flash('Report #' . $reportId . ' deleted successfully.');
        }
        $ref = $_SERVER['HTTP_REFERER'] ?? '?page=track';
        go($ref);
    }

    // Update Report
    if ($action === 'update_report') {
        $reportId = (int)($_POST['report_id'] ?? 0);
        $location = trim($_POST['location'] ?? '');
        $description = trim($_POST['description'] ?? '');

        // Preserve existing report priority if updated by resident
        $existingPriority = 'Normal';
        if ($reportId > 0) {
            $existingPriority = $pdo->query("SELECT priority FROM reports WHERE report_id={$reportId}")->fetchColumn() ?: 'Normal';
        }

        if (($u['role'] ?? '') === 'Barangay Official' || is_admin($u)) {
            $priority = $_POST['priority'] ?? $existingPriority;
        } else {
            $priority = $existingPriority;
        }

        if (isset($_POST['categories']) && is_array($_POST['categories']) && !empty($_POST['categories'])) {
            $category = implode(', ', array_filter(array_map('trim', $_POST['categories'])));
        } else {
            $category = trim((string)($_POST['category'] ?? 'Other'));
        }
        if ($category === '') $category = 'Other';

        $title = ($category !== 'Other') ? ($category . ' Report') : 'Community Issue';

        if ($reportId > 0 && $location !== '' && $description !== '') {
            if ($u['role'] === 'Barangay Resident') {
                $chk = $pdo->prepare('SELECT resident_id FROM reports WHERE report_id=?');
                $chk->execute([$reportId]);
                $ownerId = $chk->fetchColumn();
                if ((int)$ownerId !== (int)$u['id']) {
                    deny_access();
                }
            }
            $stmt = $pdo->prepare('UPDATE reports SET title=?, category=?, location=?, description=?, priority=? WHERE report_id=?');
            $stmt->execute([$title, $category, $location, $description, $priority, $reportId]);
            flash('Report #' . $reportId . ' updated successfully.');
        }
        go('?page=reports&detail=' . $reportId);
    }

    // Announcements
    if ($action === 'create_announcement' && (is_staff($u) || is_admin($u))) {
        $title = trim($_POST['title'] ?? '');
        $message = trim($_POST['message'] ?? '');
        $cat = trim($_POST['category'] ?? 'General');
        $sDate = !empty($_POST['schedule_date']) ? $_POST['schedule_date'] : null;
        $sTime = !empty($_POST['schedule_time']) ? $_POST['schedule_time'] : null;

        if ($title !== '' && $message !== '') {
            $pdo->prepare('INSERT INTO Announcements(staff_id, title, message, category, schedule_date, schedule_time) VALUES (?,?,?,?,?,?)')
                ->execute([$u['id'], $title, $message, $cat, $sDate, $sTime]);

            // Broadcast to ALL roles
            $pdo->prepare('INSERT INTO notification(user_id, role_target, message, type) VALUES (NULL, \'ALL\', ?, \'Announcement\')')
                ->execute(['New Announcement: ' . $title]);

            flash('Announcement published.');
        }
        go('?page=announcements');
    }

    if ($action === 'delete_announcement' && (is_staff($u) || is_admin($u))) {
        $annId = (int)($_POST['announcement_id'] ?? 0);
        if ($annId > 0) {
            $pdo->prepare('DELETE FROM Announcements WHERE announcement_id=?')->execute([$annId]);
            flash('Announcement deleted.');
        }
        go('?page=announcements');
    }

    // Change Password Action
    if ($action === 'change_password') {
        $currentValue = $_POST['current_password'] ?? '';
        $newValue = $_POST['new_password'] ?? '';
        $currPassword = is_string($currentValue) ? $currentValue : '';
        $newPassword = is_string($newValue) ? $newValue : '';
        if (strlen($newPassword) >= 8) {
            $table = 'Barangay_resident'; $idCol = 'resident_id';
            if ($u['role'] === 'Barangay Staff') { $table = 'Barangay_staff'; $idCol = 'staff_id'; }
            elseif ($u['role'] === 'Barangay Official') { $table = 'Barangay_official'; $idCol = 'official_id'; }
            elseif ($u['role'] === 'Response Personnel') { $table = 'Response_personnel'; $idCol = 'personnel_id'; }
            elseif ($u['role'] === 'System Administrator') { $table = 'System_administrator'; $idCol = 'admin_id'; }

            $currentQuery = $pdo->prepare("SELECT password FROM {$table} WHERE {$idCol}=?");
            $currentQuery->execute([$u['id']]);
            $storedPassword = $currentQuery->fetchColumn();
            if (!is_string($storedPassword) || !password_verify($currPassword, $storedPassword)) {
                flash('Your current password is incorrect.', 'error');
            } else {
                $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
                $pdo->prepare("UPDATE {$table} SET password=? WHERE {$idCol}=?")->execute([$newHash, $u['id']]);
                if (!empty($u['auth_id']) && has_unified_users($pdo)) {
                    $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([$newHash, $u['auth_id']]);
                }
                flash('Password updated successfully.');
            }
        } else {
            flash('Password must be at least 8 characters.', 'error');
        }
        go('?page=profile');
    }

    // Tasks
    if ($action === 'create_task' && (is_staff($u) || $u['role'] === 'Barangay Official' || is_admin($u))) {
        $psnId = (int)($_POST['personnel_id'] ?? 0);
        $taskDesc = trim($_POST['task_description'] ?? '');
        $due = !empty($_POST['due_date']) ? $_POST['due_date'] : null;

        if ($psnId > 0 && $taskDesc !== '') {
            $pdo->prepare('INSERT INTO task(personnel_id, assigned_by, task_description, status, dae_date) VALUES (?,?,?,?,?)')
                ->execute([$psnId, $u['id'], $taskDesc, 'Pending', $due]);

            // Notify specific Response Personnel
            $pdo->prepare('INSERT INTO notification(user_id, role_target, message, type) VALUES (?, \'Response Personnel\', ?, \'Task Assignment\')')
                ->execute([$psnId, 'New operation task assigned: ' . $taskDesc]);

            flash('Task assigned.');
        }
        go('?page=tasks');
    }

    if ($action === 'update_task_status') {
        $taskId = (int)($_POST['task_id'] ?? 0);
        $status = $_POST['status'] ?? 'Pending';
        if (!in_array($status, ['Pending', 'In Progress', 'Completed'], true)) {
            flash('Choose a valid task status.', 'error');
            go('?page=tasks');
        }
        if ($taskId > 0) {
            if ($u['role'] === 'Response Personnel') {
                $updateTask = $pdo->prepare('UPDATE task SET status=?, updated_at=NOW() WHERE task_id=? AND personnel_id=?');
                $updateTask->execute([$status, $taskId, $u['id']]);
                if ($updateTask->rowCount() === 0) {
                    $taskExists = $pdo->prepare('SELECT task_id FROM task WHERE task_id=? AND personnel_id=?');
                    $taskExists->execute([$taskId, $u['id']]);
                    if (!$taskExists->fetchColumn()) {
                        deny_access();
                    }
                }
            } else {
                $pdo->prepare('UPDATE task SET status=?, updated_at=NOW() WHERE task_id=?')->execute([$status, $taskId]);
            }
            flash('Task status updated.');
        }
        go('?page=tasks');
    }

    if ($action === 'delete_task' && (is_staff($u) || $u['role'] === 'Barangay Official' || is_admin($u))) {
        $taskId = (int)($_POST['task_id'] ?? 0);
        if ($taskId > 0) {
            $pdo->prepare('DELETE FROM task WHERE task_id=?')->execute([$taskId]);
            flash('Task deleted.');
        }
        go('?page=tasks');
    }

    // Locations
    if ($action === 'create_location' && is_admin($u)) {
        $name = trim($_POST['name'] ?? '');
        $type = trim($_POST['type'] ?? 'General');
        $lat = (float)($_POST['latitude'] ?? 14.599512);
        $lng = (float)($_POST['longitude'] ?? 120.984220);
        $desc = trim($_POST['description'] ?? '');

        if ($name !== '') {
            $pdo->prepare('INSERT INTO location(name, type, latitude, longitude, description) VALUES (?,?,?,?,?)')
                ->execute([$name, $type, $lat, $lng, $desc]);
            flash('Barangay landmark added.');
        }
        go('?page=locations');
    }

    if ($action === 'delete_location' && is_admin($u)) {
        $locId = (int)($_POST['location_id'] ?? 0);
        if ($locId > 0) {
            $pdo->prepare('DELETE FROM location WHERE location_id=?')->execute([$locId]);
            flash('Landmark deleted.');
        }
        go('?page=locations');
    }

    // System Settings Action
    if ($action === 'save_settings' && is_admin($u)) {
        $theme = $_POST['theme'] ?? 'dark';
        $language = $_POST['language'] ?? 'English';
        $mapView = $_POST['map_view'] ?? 'Barangay Satellite Map View';

        $_SESSION['app_settings'] = [
            'theme' => $theme,
            'language' => $language,
            'map_view' => $mapView,
        ];

        $pdo->prepare('INSERT INTO system_logs(action,user_email) VALUES (?,?)')->execute(['Updated System Settings: Theme=' . $theme . ', Language=' . $language, $u['email']]);
        flash('System and App Settings saved successfully.');
        go('?page=settings');
    }

    // Issue Category Management Actions (Admin)
    if ($action === 'create_category' && is_admin($u)) {
        $redirectUrl = str_contains($_SERVER['HTTP_REFERER'] ?? '', 'categories') ? '?page=categories' : '?page=settings';
        $name = trim((string)($_POST['name'] ?? ''));
        $icon = trim((string)($_POST['icon'] ?? '📌'));

        if ($name === '') {
            flash('Category name cannot be empty.', 'error');
            go($redirectUrl);
        }

        try {
            if (db_has_column($pdo, 'categories', 'icon')) {
                $pdo->prepare('INSERT INTO categories(name, icon) VALUES (?,?)')
                    ->execute([$name, $icon !== '' ? $icon : '📌']);
            } else {
                $pdo->prepare('INSERT INTO categories(name) VALUES (?)')
                    ->execute([$name]);
            }
            $pdo->prepare('INSERT INTO system_logs(action,user_email) VALUES (?,?)')->execute(['Created Issue Category: ' . $name, $u['email']]);
            flash('New issue category "' . $name . '" created successfully.');
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                flash('An issue category with that name already exists.', 'error');
            } else {
                flash('Failed to create category: ' . $e->getMessage(), 'error');
            }
        }
        go($redirectUrl);
    }

    if ($action === 'update_category' && is_admin($u)) {
        $redirectUrl = str_contains($_SERVER['HTTP_REFERER'] ?? '', 'categories') ? '?page=categories' : '?page=settings';
        $catId = (int)($_POST['category_id'] ?? 0);
        $newName = trim((string)($_POST['name'] ?? ''));
        $icon = trim((string)($_POST['icon'] ?? '📌'));

        if ($catId < 1 || $newName === '') {
            flash('Invalid category details.', 'error');
            go($redirectUrl);
        }

        $idCol = db_has_column($pdo, 'categories', 'category_id') ? 'category_id' : 'id';
        $stmtOld = $pdo->prepare("SELECT name FROM categories WHERE {$idCol}=?");
        $stmtOld->execute([$catId]);
        $oldName = (string)($stmtOld->fetchColumn() ?: '');

        try {
            $pdo->beginTransaction();
            if (db_has_column($pdo, 'categories', 'icon')) {
                $pdo->prepare("UPDATE categories SET name=?, icon=? WHERE {$idCol}=?")
                    ->execute([$newName, $icon !== '' ? $icon : '📌', $catId]);
            } else {
                $pdo->prepare("UPDATE categories SET name=? WHERE {$idCol}=?")
                    ->execute([$newName, $catId]);
            }

            if ($oldName !== '' && strcasecmp($oldName, $newName) !== 0) {
                $pdo->prepare('UPDATE reports SET category=? WHERE LOWER(category)=?')->execute([$newName, strtolower($oldName)]);
                $pdo->prepare('UPDATE Response_personnel SET position=? WHERE LOWER(position)=?')->execute([$newName, strtolower($oldName)]);
                if (has_unified_users($pdo)) {
                    $pdo->prepare('UPDATE users SET position=? WHERE LOWER(position)=?')->execute([$newName, strtolower($oldName)]);
                }
            }

            $pdo->prepare('INSERT INTO system_logs(action,user_email) VALUES (?,?)')->execute(['Updated Issue Category #' . $catId . ': ' . $newName, $u['email']]);
            $pdo->commit();
            flash('Issue category updated successfully.');
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            flash('Failed to update category: ' . $e->getMessage(), 'error');
        }
        go($redirectUrl);
    }

    if ($action === 'delete_category' && is_admin($u)) {
        $redirectUrl = str_contains($_SERVER['HTTP_REFERER'] ?? '', 'categories') ? '?page=categories' : '?page=settings';
        $catId = (int)($_POST['category_id'] ?? 0);
        if ($catId < 1) {
            flash('Invalid category ID.', 'error');
            go($redirectUrl);
        }

        $idCol = db_has_column($pdo, 'categories', 'category_id') ? 'category_id' : 'id';
        $stmtOld = $pdo->prepare("SELECT name FROM categories WHERE {$idCol}=?");
        $stmtOld->execute([$catId]);
        $catName = (string)($stmtOld->fetchColumn() ?: '');

        try {
            $pdo->beginTransaction();
            $pdo->prepare("DELETE FROM categories WHERE {$idCol}=?")->execute([$catId]);

            if ($catName !== '') {
                $pdo->prepare('UPDATE reports SET category="Other" WHERE LOWER(category)=?')->execute([strtolower($catName)]);
            }

            $pdo->prepare('INSERT INTO system_logs(action,user_email) VALUES (?,?)')->execute(['Deleted Issue Category #' . $catId . ' (' . $catName . ')', $u['email']]);
            $pdo->commit();
            flash('Issue category deleted. Associated reports updated to "Other".');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            flash('Failed to delete category: ' . $e->getMessage(), 'error');
        }
        go($redirectUrl);
    }

    // Delete User (Admin)
    if ($action === 'delete_user' && is_admin($u)) {
        $targetIdValue = $_POST['target_id'] ?? 0;
        $targetAuthIdValue = $_POST['target_auth_id'] ?? 0;
        $targetRoleValue = $_POST['target_role'] ?? '';
        $targetEmailValue = trim((string)($_POST['target_email'] ?? ''));
        $targetId = is_scalar($targetIdValue) ? (int)$targetIdValue : 0;
        $targetAuthId = is_scalar($targetAuthIdValue) ? (int)$targetAuthIdValue : 0;
        $targetRole = is_string($targetRoleValue) ? $targetRoleValue : '';
        $roleTables = [
            'Barangay Resident' => ['Barangay_resident', 'resident_id'],
            'Barangay Staff' => ['Barangay_staff', 'staff_id'],
            'Barangay Official' => ['Barangay_official', 'official_id'],
            'Response Personnel' => ['Response_personnel', 'personnel_id'],
            'System Administrator' => ['System_administrator', 'admin_id'],
        ];
        if (!isset($roleTables[$targetRole]) || ($targetId < 1 && $targetAuthId < 1 && $targetEmailValue === '')) {
            deny_access();
        }

        [$table, $idColumn] = $roleTables[$targetRole];

        // Fetch user email if not supplied
        $targetEmail = $targetEmailValue;
        if ($targetEmail === '' && $targetAuthId > 0 && has_unified_users($pdo)) {
            $stmt = $pdo->prepare('SELECT email FROM users WHERE id=?');
            $stmt->execute([$targetAuthId]);
            $targetEmail = (string)($stmt->fetchColumn() ?: '');
        }
        if ($targetEmail === '' && $targetId > 0) {
            $stmt = $pdo->prepare("SELECT email FROM {$table} WHERE {$idColumn}=?");
            $stmt->execute([$targetId]);
            $targetEmail = (string)($stmt->fetchColumn() ?: '');
        }

        // Prevent self-deletion of the currently logged-in admin
        $currentEmail = strtolower((string)($u['email'] ?? ''));
        if (($targetAuthId > 0 && $targetAuthId === (int)($u['id'] ?? 0)) ||
            ($targetEmail !== '' && strtolower($targetEmail) === $currentEmail)) {
            flash('You cannot delete your own active administrator account.', 'error');
            go('?page=users');
        }

        $pdo->beginTransaction();
        try {
            // Unlink foreign key references in reports table
            if ($targetId > 0) {
                if ($targetRole === 'Barangay Resident') {
                    $pdo->prepare('UPDATE reports SET resident_id=NULL WHERE resident_id=?')->execute([$targetId]);
                } elseif ($targetRole === 'Barangay Staff') {
                    $pdo->prepare('UPDATE reports SET staff_id=NULL WHERE staff_id=?')->execute([$targetId]);
                    $pdo->prepare('UPDATE reports SET verified_by=NULL WHERE verified_by=?')->execute([$targetId]);
                } elseif ($targetRole === 'Barangay Official') {
                    $pdo->prepare('UPDATE reports SET official_id=NULL WHERE official_id=?')->execute([$targetId]);
                } elseif ($targetRole === 'Response Personnel') {
                    $pdo->prepare('UPDATE reports SET personnel_id=NULL WHERE personnel_id=?')->execute([$targetId]);
                }
            }

            if ($targetAuthId > 0 && has_unified_users($pdo)) {
                $pdo->prepare('UPDATE reports SET resident_id=NULL WHERE resident_id=?')->execute([$targetAuthId]);
                $pdo->prepare('UPDATE reports SET staff_id=NULL WHERE staff_id=?')->execute([$targetAuthId]);
                $pdo->prepare('UPDATE reports SET official_id=NULL WHERE official_id=?')->execute([$targetAuthId]);
                $pdo->prepare('UPDATE reports SET personnel_id=NULL WHERE personnel_id=?')->execute([$targetAuthId]);
                $pdo->prepare('UPDATE reports SET verified_by=NULL WHERE verified_by=?')->execute([$targetAuthId]);
            }

            // Unlink references in Announcements table
            if ($targetId > 0 && $targetRole === 'Barangay Staff') {
                $pdo->prepare('UPDATE Announcements SET staff_id=NULL WHERE staff_id=?')->execute([$targetId]);
            }

            // Unlink references in task table
            if ($targetId > 0) {
                $pdo->prepare('UPDATE task SET personnel_id=NULL WHERE personnel_id=?')->execute([$targetId]);
                $pdo->prepare('UPDATE task SET assigned_by=NULL WHERE assigned_by=?')->execute([$targetId]);
            }
            if ($targetAuthId > 0 && has_unified_users($pdo)) {
                $pdo->prepare('UPDATE task SET personnel_id=NULL WHERE personnel_id=?')->execute([$targetAuthId]);
                $pdo->prepare('UPDATE task SET assigned_by=NULL WHERE assigned_by=?')->execute([$targetAuthId]);
            }

            // Clean notifications
            if ($targetAuthId > 0) {
                $pdo->prepare('DELETE FROM notification WHERE user_id=?')->execute([$targetAuthId]);
            }
            if ($targetId > 0) {
                $pdo->prepare('DELETE FROM notification WHERE user_id=?')->execute([$targetId]);
            }

            // Delete from role-specific table & unified users table
            if ($targetId > 0) {
                $pdo->prepare("DELETE FROM {$table} WHERE {$idColumn}=?")->execute([$targetId]);
            }
            if ($targetAuthId > 0 && has_unified_users($pdo)) {
                $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$targetAuthId]);
            }

            // Cleanup by email if target records still match in either table
            if ($targetEmail !== '') {
                $pdo->prepare("DELETE FROM {$table} WHERE LOWER(email)=?")->execute([strtolower($targetEmail)]);
                if (has_unified_users($pdo)) {
                    $pdo->prepare('DELETE FROM users WHERE LOWER(email)=?')->execute([strtolower($targetEmail)]);
                }
            }

            $logMsg = 'Deleted User ' . ($targetEmail !== '' ? $targetEmail : '#' . ($targetId > 0 ? $targetId : $targetAuthId)) . ' (' . $targetRole . ')';
            $pdo->prepare('INSERT INTO system_logs(action,user_email) VALUES (?,?)')->execute([$logMsg, $u['email']]);
            $pdo->commit();
            flash('User account deleted successfully.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            flash('Failed to delete user account: ' . $e->getMessage(), 'error');
        }
        go('?page=users');
    }

    if ($action === 'update_personnel_specialization' && (is_admin($u) || is_staff($u) || ($u['role'] ?? '') === 'Barangay Official')) {
        $personnelId = (int)($_POST['personnel_id'] ?? 0);
        $position = trim((string)($_POST['position'] ?? ''));
        if ($personnelId > 0 && $position !== '') {
            $pdo->prepare('UPDATE Response_personnel SET position=? WHERE personnel_id=?')->execute([$position, $personnelId]);
            if (has_unified_users($pdo)) {
                $pEmail = $pdo->query("SELECT email FROM Response_personnel WHERE personnel_id={$personnelId}")->fetchColumn();
                if ($pEmail) {
                    $pdo->prepare('UPDATE users SET position=? WHERE role="Response Personnel" AND LOWER(email)=?')->execute([$position, strtolower((string)$pEmail)]);
                }
            }
            $pdo->prepare('INSERT INTO system_logs(action,user_email) VALUES (?,?)')->execute(['Updated Response Personnel #' . $personnelId . ' Specialization: ' . $position, $u['email']]);
            flash('Updated specialization for response personnel: ' . $position);
        } else {
            flash('Please specify a valid specialization.', 'error');
        }
        go('?page=users');
    }

    if ($action === 'create_user' && is_admin($u)) {
        $roleValue = $_POST['role'] ?? '';
        $nameValue = $_POST['name'] ?? '';
        $emailValue = $_POST['email'] ?? '';
        $usernameValue = $_POST['username'] ?? '';
        $phoneValue = $_POST['phone'] ?? '';
        $positionValue = $_POST['position'] ?? '';
        $passwordValue = $_POST['password'] ?? '';
        $role = is_string($roleValue) ? trim($roleValue) : '';
        $name = is_string($nameValue) ? trim($nameValue) : '';
        $email = is_string($emailValue) ? strtolower(trim($emailValue)) : '';
        $username = is_string($usernameValue) ? trim($usernameValue) : '';
        $phone = is_string($phoneValue) ? trim($phoneValue) : '';
        $position = is_string($positionValue) ? trim($positionValue) : '';
        $password = is_string($passwordValue) ? $passwordValue : '';
        $privilegedRoles = ['Barangay Staff', 'Barangay Official', 'Response Personnel', 'System Administrator'];

        // Auto-generate optional fields if omitted
        if ($role === 'System Administrator' && $username === '' && $email !== '') {
            $username = strtolower(explode('@', $email)[0]);
        }
        if ($role === 'Response Personnel' && $position === '') {
            $position = 'General Response / Other';
        }

        if (
            !in_array($role, $privilegedRoles, true)
            || $name === ''
            || mb_strlen($name) > 120
            || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || strlen($email) > 190
            || strlen($phone) > 40
            || mb_strlen($position) > 120
            || strlen($password) < 6
        ) {
            flash('Please enter valid account details (Full Name, valid Email, and Password with at least 6 characters).', 'error');
            go('?page=users');
        }

        if (find_users_by_credential($pdo, $email) || ($username !== '' && find_users_by_credential($pdo, $username))) {
            flash('That email address or username is already registered.', 'error');
            go('?page=users');
        }

        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
        try {
            $pdo->beginTransaction();
            if ($role === 'Barangay Staff') {
                $pos = $position !== '' ? $position : 'Barangay Staff';
                $pdo->prepare('INSERT INTO Barangay_staff(full_name, position, phone_number, email, password) VALUES (?,?,?,?,?)')
                    ->execute([$name, $pos, $phone, $email, $hashedPassword]);
            } elseif ($role === 'Barangay Official') {
                $pos = $position !== '' ? $position : 'Barangay Official';
                $pdo->prepare('INSERT INTO Barangay_official(full_name, position, phone_number, email, password) VALUES (?,?,?,?,?)')
                    ->execute([$name, $pos, $phone, $email, $hashedPassword]);
            } elseif ($role === 'Response Personnel') {
                $pos = $position !== '' ? $position : 'General Response / Other';
                $pdo->prepare('INSERT INTO Response_personnel(full_name, position, phone_number, email, password) VALUES (?,?,?,?,?)')
                    ->execute([$name, $pos, $phone, $email, $hashedPassword]);
            } else {
                $pdo->prepare('INSERT INTO System_administrator(full_name, username, email, password) VALUES (?,?,?,?)')
                    ->execute([$name, $username, $email, $hashedPassword]);
                $pos = 'System Administrator';
            }

            if (has_unified_users($pdo)) {
                $pwdCol = db_has_column($pdo, 'users', 'password_hash') ? 'password_hash' : 'password';
                $cols = ['name', 'email', $pwdCol];
                $vals = [$name, $email, $hashedPassword];
                $placeholders = ['?', '?', '?'];

                if (db_has_column($pdo, 'users', 'role')) { $cols[] = 'role'; $vals[] = $role; $placeholders[] = '?'; }
                if (db_has_column($pdo, 'users', 'phone')) { $cols[] = 'phone'; $vals[] = $phone; $placeholders[] = '?'; }
                if (db_has_column($pdo, 'users', 'address')) { $cols[] = 'address'; $vals[] = ''; $placeholders[] = '?'; }
                if (db_has_column($pdo, 'users', 'position')) { $cols[] = 'position'; $vals[] = $pos; $placeholders[] = '?'; }

                $colSql = implode(', ', $cols);
                $phSql = implode(', ', $placeholders);
                $pdo->prepare("INSERT INTO users({$colSql}) VALUES ({$phSql})")->execute($vals);
            }
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e->getCode() === '23000') {
                flash('That email or username is already registered in the system.', 'error');
            } else {
                flash('Failed to create account: ' . $e->getMessage(), 'error');
            }
            go('?page=users');
        }

        $pdo->prepare('INSERT INTO system_logs(action,user_email) VALUES (?,?)')->execute(['Created User (' . $role . '): ' . $email, $u['email']]);
        flash($role . ' account created successfully for ' . $name . '. Deliver the initial password securely.');
        go('?page=users');
    }

    // Update Profile
    if ($action === 'update_profile') {
        $name = trim($_POST['name'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $position = trim($_POST['position'] ?? '');

        if ($name !== '') {
            $photoPath = $u['profile_photo'] ?? null;
            if (isset($_FILES['profile_photo']) && $_FILES['profile_photo']['error'] === UPLOAD_ERR_OK) {
                $ext = strtolower(pathinfo($_FILES['profile_photo']['name'], PATHINFO_EXTENSION));
                if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                    $dir = __DIR__ . '/uploads';
                    if (!is_dir($dir)) mkdir($dir, 0777, true);
                    $fname = 'profile_' . $u['id'] . '_' . time() . '.' . $ext;
                    if (move_uploaded_file($_FILES['profile_photo']['tmp_name'], $dir . '/' . $fname)) {
                        $photoPath = 'uploads/' . $fname;
                    }
                }
            } elseif (!empty($_POST['profile_photo_base64'])) {
                $base64Data = $_POST['profile_photo_base64'];
                if (preg_match('/^data:image\/(png|jpeg|jpg|webp);base64,/', $base64Data, $type)) {
                    $data = substr($base64Data, strpos($base64Data, ',') + 1);
                    $data = base64_decode($data);
                    if ($data !== false) {
                        $dir = __DIR__ . '/uploads';
                        if (!is_dir($dir)) mkdir($dir, 0777, true);
                        $ext = strtolower($type[1]) === 'png' ? 'png' : 'jpg';
                        $fname = 'profile_cam_' . $u['id'] . '_' . time() . '.' . $ext;
                        file_put_contents($dir . '/' . $fname, $data);
                        $photoPath = 'uploads/' . $fname;
                    }
                }
            }

            if ($u['role'] === 'Barangay Resident') {
                $pdo->prepare('UPDATE Barangay_resident SET full_name=?, phone_number=?, address=?, profile_photo=? WHERE resident_id=?')->execute([$name, $phone, $address, $photoPath, $u['id']]);
            } elseif ($u['role'] === 'Barangay Staff') {
                $pdo->prepare('UPDATE Barangay_staff SET full_name=?, phone_number=?, profile_photo=? WHERE staff_id=?')->execute([$name, $phone, $photoPath, $u['id']]);
            } elseif ($u['role'] === 'Barangay Official') {
                $pdo->prepare('UPDATE Barangay_official SET full_name=?, phone_number=?, profile_photo=? WHERE official_id=?')->execute([$name, $phone, $photoPath, $u['id']]);
            } elseif ($u['role'] === 'Response Personnel') {
                if ($position === '') {
                    $position = !empty($u['position']) ? $u['position'] : 'General Response Personnel';
                }
                $pdo->prepare('UPDATE Response_personnel SET full_name=?, position=?, phone_number=?, profile_photo=? WHERE personnel_id=?')->execute([$name, $position, $phone, $photoPath, $u['id']]);
                $_SESSION['user']['position'] = $position;
            } elseif ($u['role'] === 'System Administrator') {
                $pdo->prepare('UPDATE System_administrator SET full_name=?, profile_photo=? WHERE admin_id=?')->execute([$name, $photoPath, $u['id']]);
            }
            if (!empty($u['auth_id']) && has_unified_users($pdo)) {
                $posToSave = ($u['role'] === 'Response Personnel' && $position !== '') ? $position : ($u['position'] ?? '');
                $pdo->prepare('UPDATE users SET name=?, phone=?, address=?, position=?, avatar_path=? WHERE id=?')
                    ->execute([$name, $phone, $address, $posToSave, $photoPath, $u['auth_id']]);
            }

            $_SESSION['user']['name'] = $name;
            $_SESSION['user']['phone'] = $phone;
            $_SESSION['user']['address'] = $address;
            $_SESSION['user']['profile_photo'] = $photoPath;

            flash('Profile updated successfully.');
        }
        go('?page=profile');
    }

    if ($action === 'mark_read') {
        if ($u['role'] === 'Barangay Resident') {
            $pdo->prepare("UPDATE notification SET is_read=1 WHERE (user_id=? OR (user_id IS NULL AND (role_target='Barangay Resident' OR role_target='ALL'))) AND type NOT IN ('Task Assignment', 'Task', 'Verification Required', 'Assignment Pending')")->execute([$u['id']]);
        } else {
            $pdo->prepare("UPDATE notification SET is_read=1 WHERE (user_id=? OR (user_id IS NULL AND (role_target=? OR role_target='ALL')))")->execute([$u['id'], $u['role']]);
        }
        flash('Notifications marked as read.');
        go('?page=notifications');
    }
}

$u = current_user();
$page = $_GET['page'] ?? ($u ? 'dashboard' : 'welcome');
$page = is_string($page) ? $page : 'dashboard';
if ($page === 'logout') {
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    flash('You have been logged out.');
    go('?page=login');
}
$publicPages = ['welcome', 'login', 'signup', 'forgot_password', 'community'];
$authPages = ['login', 'signup', 'welcome'];
$allowedPages = ['dashboard', 'report', 'track', 'history', 'reports', 'announcements', 'tasks', 'locations', 'analytics', 'settings', 'notifications', 'profile', 'profile_edit', 'change_password', 'notif_settings', 'help', 'users', 'logs', 'categories', ...$publicPages];
if (!in_array($page, $allowedPages, true)) $page = 'dashboard';
if (!$u && !in_array($page, $publicPages, true)) go('?page=login');
if ($u && in_array($page, $authPages, true)) go('?page=dashboard');
if ($u && $page !== 'community' && !role_can_access_page($u, $page)) {
    deny_access();
}

function rows(PDO $pdo, string $sql, array $params = []): array {
    $s = $pdo->prepare($sql);
    $s->execute($params);
    return $s->fetchAll();
}

function get_user_notifications(PDO $pdo, array $user, int $limit = 50, bool $unreadOnly = false): array {
    $role = $user['role'];
    $uid = (int)$user['id'];

    $unreadFilter = $unreadOnly ? "AND is_read = 0" : "";

    if ($role === 'Barangay Resident') {
        $sql = "SELECT * FROM notification
                WHERE (user_id = ? OR (user_id IS NULL AND (role_target = 'Barangay Resident' OR role_target = 'ALL')))
                  AND type NOT IN ('Task Assignment', 'Task', 'Verification Required', 'Assignment Pending')
                $unreadFilter
                ORDER BY created_at DESC LIMIT $limit";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$uid]);
        return $stmt->fetchAll();
    }

    if ($role === 'Response Personnel') {
        $sql = "SELECT * FROM notification
                WHERE (user_id = ? OR (user_id IS NULL AND role_target IN ('Response Personnel', 'ALL')))
                  AND type NOT IN ('Report Verification', 'Verification Required')
                $unreadFilter
                ORDER BY created_at DESC LIMIT $limit";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$uid]);
        return $stmt->fetchAll();
    }

    if ($role === 'Barangay Staff') {
        $sql = "SELECT * FROM notification
                WHERE (user_id = ? OR (user_id IS NULL AND role_target IN ('Barangay Staff', 'ALL')))
                  AND type NOT IN ('Task Assignment')
                $unreadFilter
                ORDER BY created_at DESC LIMIT $limit";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$uid]);
        return $stmt->fetchAll();
    }

    if ($role === 'Barangay Official') {
        $sql = "SELECT * FROM notification
                WHERE (user_id = ? OR (user_id IS NULL AND role_target IN ('Barangay Official', 'ALL')))
                  AND type NOT IN ('Task Assignment')
                $unreadFilter
                ORDER BY created_at DESC LIMIT $limit";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$uid]);
        return $stmt->fetchAll();
    }

    // Admin
    $sql = "SELECT * FROM notification WHERE 1=1 $unreadFilter ORDER BY created_at DESC LIMIT $limit";
    return $pdo->query($sql)->fetchAll();
}

function get_notification_link(array $notif): string {
    $msg = $notif['message'] ?? '';
    $type = $notif['type'] ?? '';

    if (preg_match('/Report\s*#?(\d+)/i', $msg, $m)) {
        return '?page=reports&detail=' . $m[1];
    }
    if (str_contains($type, 'Task') || str_contains($msg, 'task')) {
        return '?page=tasks';
    }
    if (str_contains($type, 'Announcement') || str_contains($msg, 'announcement')) {
        return '?page=announcements';
    }
    if (str_contains($type, 'Verification') || str_contains($type, 'Report') || str_contains($msg, 'report')) {
        return '?page=reports';
    }

    return '?page=dashboard';
}

function get_notification_icon_data(string $type, string $msg): array {
    if (str_contains($type, 'Message') || str_contains($msg, 'follow-up') || str_contains($msg, 'update message')) {
        return ['icon' => '💬', 'bg' => '#eff6ff', 'color' => '#2563eb', 'border' => '#bfdbfe'];
    }
    if (str_contains($type, 'Verification') || str_contains($msg, 'verification')) {
        return ['icon' => '📝', 'bg' => '#f3e8ff', 'color' => '#6b21a8', 'border' => '#e9d5ff'];
    }
    if (str_contains($type, 'Rejection') || str_contains($msg, 'rejected')) {
        return ['icon' => '❌', 'bg' => '#fee2e2', 'color' => '#b91c1c', 'border' => '#fca5a5'];
    }
    if (str_contains($type, 'Resolved') || str_contains($msg, 'Resolved') || str_contains($msg, 'resolved')) {
        return ['icon' => '✅', 'bg' => '#dcfce7', 'color' => '#15803d', 'border' => '#86efac'];
    }
    if (str_contains($type, 'Task') || str_contains($msg, 'task')) {
        return ['icon' => '📋', 'bg' => '#fef3c7', 'color' => '#b45309', 'border' => '#fde68a'];
    }
    if (str_contains($type, 'Announcement') || str_contains($msg, 'announcement')) {
        return ['icon' => '📢', 'bg' => '#e0f2fe', 'color' => '#0369a1', 'border' => '#7dd3fc'];
    }
    return ['icon' => '🔔', 'bg' => '#eff6ff', 'color' => '#2563eb', 'border' => '#bfdbfe'];
}

function get_relative_time(string $datetime): string {
    $time = strtotime($datetime);
    if (!$time) return '';
    $diff = time() - $time;
    if ($diff < 60) return 'Just now';
    if ($diff < 3600) return floor($diff / 60) . 'm ago';
    if ($diff < 86400) return floor($diff / 3600) . 'h ago';
    if ($diff < 604800) return floor($diff / 86400) . 'd ago';
    return date('M j, Y', $time);
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$oldLogin = $_SESSION['old_login'] ?? '';
unset($_SESSION['old_login']);

$oldSignup = $_SESSION['old_signup'] ?? [];
unset($_SESSION['old_signup']);

$allAttachments = rows($pdo, 'SELECT * FROM attachments ORDER BY uploaded_at ASC');
$attachmentsByReport = [];
foreach ($allAttachments as $att) {
    $attachmentsByReport[$att['report_id']][] = $att;
}

function get_report_photos(int $reportId, array $reportsRow, array $attachmentsByReport): array {
    $photos = $attachmentsByReport[$reportId] ?? [];
    $result = [];
    foreach ($photos as $p) {
        $result[] = ['path' => $p['file_path'], 'type' => $p['attachment_type'] ?? 'Evidence'];
    }
    if (!empty($reportsRow['proof_of_resolution'])) {
        $result[] = ['path' => $reportsRow['proof_of_resolution'], 'type' => 'Proof of Resolution'];
    }
    return $result;
}

$stats = ['total' => 0, 'pending' => 0, 'progress' => 0, 'resolved' => 0];
$unreadNotifs = 0;
if ($u) {
    [$scope, $params] = report_scope($u);
    $s = $pdo->prepare("SELECT COUNT(*) total, SUM(status='Pending') pending, SUM(status='In Progress') progress, SUM(status='Resolved') resolved FROM reports WHERE $scope");
    $s->execute($params);
    $stats = array_map(fn($x) => (int)$x, $s->fetch() ?: $stats);

    $unreadNotifs = count(get_user_notifications($pdo, $u, 100, true));

    if (isset($_GET['action']) && $_GET['action'] === 'read_and_go') {
        $notifId = (int)($_GET['id'] ?? 0);
        $target = $_GET['target'] ?? '?page=notifications';
        if ($notifId > 0) {
            $pdo->prepare('UPDATE notification SET is_read=1 WHERE notification_id=?')->execute([$notifId]);
        }
        if (!str_starts_with($target, '?page=')) {
            $target = '?page=notifications';
        }
        go($target);
    }
}

function status_class(string $s): string {
    return match($s) {
        'Resolved', 'Completed' => 'green',
        'In Progress' => 'blue',
        'Rejected' => 'red',
        default => 'amber'
    };
}

$communityReports = [];
$requestedCommunityPage = filter_var($_GET['feed_page'] ?? 1, FILTER_VALIDATE_INT);
$communityPage = max(1, min(1000, $requestedCommunityPage === false ? 1 : $requestedCommunityPage));
$communityStatus = $_GET['status'] ?? 'All';
$communityStatuses = ['All', 'Pending', 'In Progress', 'Resolved'];
if (!in_array($communityStatus, $communityStatuses, true)) {
    $communityStatus = 'All';
}

if ($page === 'community') {
    $communityWhere = "is_verified = 1 AND status <> 'Rejected'";
    $communityParams = [];
    if ($communityStatus !== 'All') {
        $communityWhere .= ' AND status = ?';
        $communityParams[] = $communityStatus;
    }

    $countQuery = $pdo->prepare("SELECT COUNT(*) FROM reports WHERE $communityWhere");
    $countQuery->execute($communityParams);
    $communityTotal = (int)$countQuery->fetchColumn();
    $communityPerPage = 8;
    $communityLastPage = max(1, (int)ceil($communityTotal / $communityPerPage));
    $communityPage = min($communityPage, $communityLastPage);
    $communityOffset = ($communityPage - 1) * $communityPerPage;

    $communityReports = rows(
        $pdo,
        "SELECT r.report_id, r.title, r.description, r.category, r.status, r.created_at, a.file_path AS image_path
         FROM reports r
         LEFT JOIN attachments a ON a.attachment_id = (
             SELECT MIN(a2.attachment_id)
             FROM attachments a2
             WHERE a2.report_id = r.report_id
               AND a2.attachment_type = 'Initial Evidence'
               AND a2.file_type LIKE 'image/%'
         )
         WHERE $communityWhere
         ORDER BY r.created_at DESC
         LIMIT $communityPerPage OFFSET $communityOffset",
        $communityParams
    );

    foreach ($communityReports as &$communityReport) {
        $imagePath = str_replace('\\', '/', (string)($communityReport['image_path'] ?? ''));
        $imageName = basename($imagePath);
        $communityReport['image_path'] = str_starts_with($imagePath, 'uploads/')
            && preg_match('/^[A-Za-z0-9._-]+$/', $imageName)
            && is_file(__DIR__ . '/uploads/' . $imageName)
                ? 'uploads/' . $imageName
                : null;
    }
    unset($communityReport);
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>ResolveHub — <?= $page === 'community' ? 'Community Updates' : h(ucwords(str_replace('_', ' ', $page))) ?></title>
  <?php if ($page === 'community'): ?><meta name="description" content="Browse verified community issue updates on ResolveHub without signing in."><?php endif; ?>
  <link rel="stylesheet" href="style.css?v=<?= time() ?>">
  <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="" />
  <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
  <script src="script.js?v=<?= time() ?>"></script>
</head>
<body>

<?php if (!$u && in_array($page, ['welcome', 'login'], true)): ?>
  <!-- High-End Splash Loading Screen before Login Page (Screen 1) -->
  <div id="appSplashScreen" onclick="this.style.display='none'" style="position:fixed;inset:0;z-index:99999;background:linear-gradient(145deg, #020617, #0f2451 60%, #1e3a8a);color:#fff;display:flex;flex-direction:column;align-items:center;justify-content:center;padding:24px;overflow:hidden;cursor:pointer">
    <div class="splash-brand-glow">
      <div class="splash-logo-box">R</div>
    </div>
    <h1 class="splash-title">Resolve<span>Hub</span></h1>
    <p class="splash-tagline">Report · Track · Resolve</p>

    <div class="splash-progress-track">
      <div id="splashProgressBar" class="splash-progress-bar"></div>
    </div>
    <div id="splashStatusText" class="splash-status-text">Connecting to community...</div>
  </div>
  <script>
    if (sessionStorage.getItem('rh_splash_shown')) {
      var s = document.getElementById('appSplashScreen');
      if (s) s.style.display = 'none';
    } else {
      setTimeout(function() {
        var s = document.getElementById('appSplashScreen');
        if (s) {
          s.classList.add('hide');
          setTimeout(function(){ s.style.display='none'; }, 400);
          sessionStorage.setItem('rh_splash_shown', 'true');
        }
      }, 1200);
    }
  </script>
<?php endif; ?>

<?php if ($page === 'community'): ?>
  <div class="public-community">
    <header class="public-topbar">
      <a class="public-brand" href="?page=welcome"><span class="brand-icon">R</span> ResolveHub</a>
      <nav aria-label="Public navigation">
        <a href="?page=welcome">Home</a>
        <?php if ($u): ?>
          <a href="?page=dashboard">My workspace</a>
        <?php else: ?>
          <a class="public-signin" href="?page=login">Sign in</a>
        <?php endif; ?>
      </nav>
    </header>

    <main class="public-feed-page">
      <div class="public-feed-intro">
        <div>
          <p class="eyebrow">PUBLIC COMMUNITY FEED</p>
          <h1>See what's happening nearby.</h1>
          <p class="muted">Browse verified community updates. You can explore without an account; sign in when you're ready to submit or manage a report.</p>
        </div>
        <a class="btn primary" href="?page=login">Sign in to report an issue <span>→</span></a>
      </div>

      <nav class="public-feed-filters" aria-label="Filter community updates">
        <?php foreach ($communityStatuses as $feedStatus): ?>
          <a class="<?= $communityStatus === $feedStatus ? 'active' : '' ?>"
             href="?page=community&amp;status=<?= rawurlencode($feedStatus) ?>"
             <?= $communityStatus === $feedStatus ? 'aria-current="page"' : '' ?>>
            <?= h($feedStatus === 'All' ? 'All updates' : $feedStatus) ?>
          </a>
        <?php endforeach; ?>
      </nav>

      <?php if ($communityReports): ?>
        <section class="public-report-feed" aria-label="Verified community reports">
          <?php foreach ($communityReports as $report): ?>
            <?php
              $feedStatusClass = match ($report['status']) {
                  'Resolved' => 'green',
                  'In Progress' => 'blue',
                  default => 'amber',
              };
              $description = trim((string)$report['description']);
            ?>
            <article id="report-<?= (int)$report['report_id'] ?>" class="public-report-card">
              <div class="public-report-visual">
                <?php if ($report['image_path']): ?>
                  <img src="<?= h($report['image_path']) ?>" alt="Community-submitted photo for <?= h($report['title']) ?>" loading="lazy">
                <?php else: ?>
                  <div class="public-report-placeholder" aria-hidden="true"><span>RH</span></div>
                <?php endif; ?>
                <span class="public-verified">✓ Staff verified</span>
                <button class="public-share" type="button" data-share-title="<?= h($report['title']) ?>" data-share-url="<?= h('index.php?' . http_build_query(['page' => 'community', 'status' => $communityStatus, 'feed_page' => $communityPage]) . '#report-' . (int)$report['report_id']) ?>" aria-label="Share report: <?= h($report['title']) ?>">↗<span>Share</span></button>
              </div>
              <div class="public-report-copy">
                <div class="public-report-meta">
                  <span class="status <?= $feedStatusClass ?>"><?= h($report['status']) ?></span>
                  <span><?= h($report['category']) ?></span>
                  <time datetime="<?= h(date(DATE_ATOM, strtotime($report['created_at']))) ?>"><?= h(date('M j, Y', strtotime($report['created_at']))) ?></time>
                </div>
                <h2><?= h($report['title']) ?></h2>
                <p><?= h($description !== '' ? $description : 'No additional description was provided.') ?></p>
                <small class="public-privacy-note">Reporter identity and precise map coordinates are not displayed.</small>
              </div>
            </article>
          <?php endforeach; ?>
        </section>

        <?php if ($communityLastPage > 1): ?>
          <nav class="public-pagination" aria-label="Community feed pages">
            <?php if ($communityPage > 1): ?>
              <a href="?page=community&amp;status=<?= rawurlencode($communityStatus) ?>&amp;feed_page=<?= $communityPage - 1 ?>">← Newer updates</a>
            <?php endif; ?>
            <span>Page <?= $communityPage ?> of <?= $communityLastPage ?></span>
            <?php if ($communityPage < $communityLastPage): ?>
              <a href="?page=community&amp;status=<?= rawurlencode($communityStatus) ?>&amp;feed_page=<?= $communityPage + 1 ?>">Older updates ↓</a>
            <?php endif; ?>
          </nav>
        <?php endif; ?>
      <?php else: ?>
        <section class="public-feed-empty" aria-live="polite">
          <span aria-hidden="true">◎</span>
          <h2>No public updates yet</h2>
          <p>Verified community reports will appear here. Please check back soon.</p>
          <a class="btn secondary" href="?page=welcome">Back to ResolveHub</a>
        </section>
      <?php endif; ?>
      <p class="public-share-feedback" id="publicShareFeedback" role="status" aria-live="polite"></p>
    </main>
  </div>

<?php elseif (!$u && in_array($page, ['welcome', 'login', 'signup', 'forgot_password'], true)): ?>
  <div class="auth-layout">
    <section class="auth-visual">
      <div class="brand"><span class="brand-icon">R</span><span>Resolve<span>Hub</span></span></div>
      <div class="visual-copy">
        <p class="eyebrow">BARANGAY ISSUE RESOLUTION PLATFORM</p>
        <h1>Report. Track. Resolve.</h1>
        <p>A safer, stronger, and more connected community.</p>
        <div class="visual-pills">
          <span>✓ Role-Based Login</span>
          <span>✓ Map Pin Location</span>
          <span>✓ Staff Verification</span>
          <span>✓ Proof of Resolution</span>
        </div>
      </div>
      <div class="visual-footer">ResolveHub · A safer, stronger, and more connected community.</div>
    </section>

    <section class="auth-main">
      <div class="auth-card">
        <?php if ($page === 'welcome'): ?>
          <div class="mini-logo">R</div>
          <p class="eyebrow">WELCOME TO RESOLVEHUB</p>
          <h2>Your barangay, connected.</h2>
          <p class="muted">Report community concerns, verify submissions, assign response teams, and view proof of resolution.</p>
          <a class="btn primary full" href="?page=login">Get Started <span>→</span></a>
          <a class="btn secondary full" href="?page=community">Browse community updates <span>↓</span></a>
          <p class="auth-switch">New Resident? <a href="?page=signup">Register an account</a></p>
        <?php elseif ($page === 'forgot_password'): ?>
          <a class="back-link" href="?page=login">← Back to sign in</a>
          <p class="eyebrow">ACCOUNT RECOVERY</p>
          <h2>Reset Your Password</h2>
          <p class="muted">Enter your registered email address or username to receive a 6-digit security code and reset your password.</p>

          <?php if ($flash): ?>
            <div class="auth-alert <?= $flash['type'] === 'error' ? 'error' : 'success' ?>" role="alert"><?= h($flash['message']) ?></div>
          <?php endif; ?>

          <?php $resetData = $_SESSION['reset_data'] ?? null; ?>

          <?php if (!$resetData): ?>
            <!-- STEP 1: Enter Email or Username -->
            <form method="post" class="form-stack">
              <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
              <input type="hidden" name="action" value="request_reset">

              <label>Email Address or Username *
                <input name="email" type="text" required maxlength="190" autocomplete="username" placeholder="e.g. juan.delacruz@barangay.gov.ph or admin">
              </label>

              <button class="btn primary full" type="submit">Verify Account & Get Reset Code →</button>
            </form>
          <?php else: ?>
            <!-- STEP 2: Enter Verification Code & New Password -->
            <div style="background:var(--blue-light);border:1px solid var(--blue);color:var(--blue);padding:14px 16px;border-radius:10px;margin-bottom:16px;font-size:13px;line-height:1.5">
              🔑 Verification code for <b><?= h($resetData['email']) ?></b>:
              <div style="font-size:22px;font-weight:800;letter-spacing:4px;margin-top:6px;color:#1e3a8a"><?= h($resetData['code']) ?></div>
            </div>

            <form method="post" class="form-stack">
              <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
              <input type="hidden" name="action" value="confirm_reset">

              <label>6-Digit Verification Code *
                <input name="reset_code" type="text" maxlength="6" required autocomplete="off" placeholder="Enter code (e.g. <?= h($resetData['code']) ?>)" style="letter-spacing:2px;font-weight:bold">
              </label>

              <label>New Password *
                <input name="new_password" type="password" required minlength="8" autocomplete="new-password" placeholder="Minimum 8 characters">
              </label>

              <label>Confirm New Password *
                <input name="confirm_password" type="password" required minlength="8" autocomplete="new-password" placeholder="Re-enter new password">
              </label>

              <button class="btn primary full" type="submit">Reset Password Now →</button>
            </form>

            <form method="post" style="margin-top:10px">
              <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
              <input type="hidden" name="action" value="cancel_reset">
              <button class="btn secondary full" type="submit" style="font-size:13px;padding:8px">← Use a different email or username</button>
            </form>
          <?php endif; ?>
        <?php else: ?>
          <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px">
            <a class="back-link" href="?page=welcome" style="margin-bottom:0">← Back</a>
            <span class="eyebrow" style="margin:0;font-size:11px"><?= $page === 'login' ? 'SIGN IN' : 'ACCOUNT REGISTRATION' ?></span>
          </div>

          <h2><?= $page === 'login' ? 'Sign in to ResolveHub' : 'Create an Account' ?></h2>
          <p class="muted"><?= $page === 'login' ? 'Sign in with your email or username and password.' : 'Fill in your details to create a resident account.' ?></p>

          <?php if ($flash): ?>
            <div class="auth-alert <?= $flash['type'] === 'error' ? 'error' : 'success' ?>" role="alert">
              <span><?= $flash['type'] === 'error' ? '⚠️' : '✅' ?></span>
              <span><?= h($flash['message']) ?></span>
            </div>
          <?php endif; ?>

          <form method="post" class="form-stack">
            <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
            <input type="hidden" name="action" value="<?= $page === 'login' ? 'login' : 'signup' ?>">

            <?php if ($page === 'signup'): ?>
              <label>Full Name *<input name="name" required value="<?= h($oldSignup['name'] ?? '') ?>" placeholder="Juan Dela Cruz"></label>
              <label>Phone Number<input name="phone" value="<?= h($oldSignup['phone'] ?? '') ?>" placeholder="09XX XXX XXXX"></label>
              <label>Barangay Address<input name="address" value="<?= h($oldSignup['address'] ?? '') ?>" placeholder="Purok / Street Address"></label>
            <?php endif; ?>

            <label>Email or Username *
              <input name="email" type="text" required maxlength="190" autocomplete="username" value="<?= h($page === 'login' ? $oldLogin : ($oldSignup['email'] ?? '')) ?>" placeholder="Enter your email or username">
            </label>
            <label>Password *
              <span class="password-control">
                <input id="authPassword" name="password" type="password" required minlength="<?= $page === 'signup' ? 8 : 1 ?>" autocomplete="<?= $page === 'login' ? 'current-password' : 'new-password' ?>" placeholder="Enter your password">
                <button class="password-toggle" type="button" data-target="authPassword" aria-label="Show password">Show</button>
              </span>
            </label>
            <?php if ($page === 'login'): ?>
              <div class="auth-form-actions"><a href="?page=forgot_password">Forgot Password?</a></div>
            <?php endif; ?>

            <button class="btn primary full" type="submit"><?= $page === 'login' ? 'Login' : 'Create Account' ?> <span>→</span></button>
          </form>

          <p class="auth-switch"><?= $page === 'login' ? 'Don’t have an account?' : 'Already registered?' ?> <a href="?page=<?= $page === 'login' ? 'signup' : 'login' ?>"><?= $page === 'login' ? 'Sign up' : 'Sign in' ?></a></p>
        <?php endif; ?>
      </div>
    </section>
  </div>

<?php else: ?>
  <div class="app-shell">
    <aside class="sidebar">
      <a class="brand" href="?page=dashboard"><span class="brand-icon">R</span><span>Resolve<span>Hub</span></span></a>
      <div class="side-label">WORKSPACE</div>
      <nav>
        <a class="<?= $page === 'dashboard' ? 'active' : '' ?>" href="?page=dashboard"><i>⌂</i> Dashboard</a>

        <?php if ($u['role'] === 'Barangay Resident'): ?>
          <a class="<?= $page === 'report' ? 'active' : '' ?>" href="?page=report"><i>📝</i> Report Issue</a>
          <a class="<?= $page === 'track' ? 'active' : '' ?>" href="?page=track"><i>📋</i> Track Report</a>
          <a class="<?= $page === 'history' ? 'active' : '' ?>" href="?page=history"><i>📜</i> Report History</a>
        <?php endif; ?>

        <?php if ($u['role'] === 'Barangay Staff'): ?>
          <a class="<?= $page === 'track' ? 'active' : '' ?>" href="?page=track"><i>🔄</i> Verify Reports</a>
          <a class="<?= $page === 'reports' ? 'active' : '' ?>" href="?page=reports"><i>▤</i> Manage Reports</a>
        <?php endif; ?>

        <?php if ($u['role'] === 'Barangay Official'): ?>
          <a class="<?= $page === 'reports' ? 'active' : '' ?>" href="?page=reports"><i>▤</i> Reports Management</a>
          <a class="<?= $page === 'tasks' ? 'active' : '' ?>" href="?page=tasks"><i>📑</i> Approvals & Assign</a>
          <a class="<?= $page === 'analytics' ? 'active' : '' ?>" href="?page=analytics"><i>📊</i> Analytics</a>
        <?php endif; ?>

        <?php if ($u['role'] === 'Response Personnel'): ?>
          <a class="<?= $page === 'tasks' ? 'active' : '' ?>" href="?page=tasks"><i>📥</i> Assigned Tasks</a>
          <a class="<?= $page === 'reports' ? 'active' : '' ?>" href="?page=reports"><i>🚨</i> Incidents</a>
          <a class="<?= $page === 'locations' ? 'active' : '' ?>" href="?page=locations"><i>📍</i> Map Locations</a>
        <?php endif; ?>

        <?php if (is_admin($u)): ?>
          <a class="<?= $page === 'users' ? 'active' : '' ?>" href="?page=users"><i>👤</i> User Management</a>
          <a class="<?= $page === 'categories' ? 'active' : '' ?>" href="?page=categories"><i>🏷️</i> Issue Categories</a>
          <a class="<?= $page === 'reports' ? 'active' : '' ?>" href="?page=reports"><i>▤</i> Reports Management</a>
          <a class="<?= $page === 'analytics' ? 'active' : '' ?>" href="?page=analytics"><i>📊</i> Map & Analytics</a>
          <a class="<?= $page === 'settings' ? 'active' : '' ?>" href="?page=settings"><i>⚙️</i> System Settings</a>
          <a class="<?= $page === 'logs' ? 'active' : '' ?>" href="?page=logs"><i>◷</i> System Logs</a>
        <?php endif; ?>

        <a class="<?= $page === 'notifications' ? 'active' : '' ?>" href="?page=notifications">
          <i>🔔</i> Notifications
          <?php if ($unreadNotifs > 0): ?><span class="count" style="background:#fee2e2;color:#b91c1c"><?= $unreadNotifs ?></span><?php endif; ?>
        </a>

        <div class="side-label">ACCOUNT</div>
        <a class="<?= $page === 'profile' ? 'active' : '' ?>" href="?page=profile"><i>👤</i> Profile</a>
      </nav>

      <div class="sidebar-bottom">
        <a class="logout-link" href="#" onclick="document.getElementById('logoutModal').style.display='flex'">↪ Log Out</a>
      </div>
    </aside>

    <main class="main-area">
      <header class="topbar">
        <div class="mobile-brand"><span class="brand-icon">R</span> ResolveHub</div>
        <div class="breadcrumb">Workspace <span>/</span> <?= h(ucwords($page)) ?></div>
        <div class="top-actions">
          <button type="button" id="themeToggleBtn" class="icon-button" title="Toggle Light/Dark Theme" onclick="toggleTheme()">☀️</button>
          <a class="icon-button" title="Notifications" href="?page=notifications">
            🔔
            <?php if ($unreadNotifs > 0): ?><span class="badge-count"><?= $unreadNotifs ?></span><?php endif; ?>
          </a>
          <div class="user-chip">
            <?php if (!empty($u['profile_photo'])): ?>
              <img class="avatar" src="<?= h($u['profile_photo']) ?>" alt="Avatar">
            <?php else: ?>
              <div class="avatar"><?= h(strtoupper(substr($u['name'], 0, 1))) ?></div>
            <?php endif; ?>
            <div>
              <b><?= h($u['name']) ?></b>
              <small><?= h($u['role']) ?></small>
            </div>
          </div>
        </div>
      </header>

      <div class="page-content">
        <?php if ($flash): ?>
          <div class="alert <?= $flash['type'] === 'error' ? 'error' : 'success' ?>">
            <?= h($flash['message']) ?>
            <button onclick="this.parentElement.remove()">&times;</button>
          </div>
        <?php endif; ?>

        <?php if ($page === 'dashboard'): ?>
          <!-- MATCHING EXACT PROTOTYPE GUIDE DASHBOARDS -->

          <div class="page-heading">
            <div>
              <p class="eyebrow">DASHBOARD OVERVIEW</p>
              <h1>Good day, <?= h($u['name']) ?></h1>
              <p class="muted"><?= h($u['role']) ?></p>
            </div>
          </div>

          <!-- SUBMITTED REPORTS SEARCH BAR BY DAY (System Administrator) -->
          <section class="panel" style="padding:18px 22px;margin-bottom:20px;border-left:4px solid var(--blue);background:var(--white)">
            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;flex-wrap:wrap;gap:10px">
              <div>
                <span class="eyebrow" style="margin:0;font-size:11px;color:var(--blue)">📅 SUBMITTED REPORTS SEARCH BAR</span>
                <h3 style="margin:2px 0 0">🔍 Search Submitted Reports by Day / Date</h3>
              </div>
              <span class="status blue" style="font-size:11px;padding:3px 10px">Filter Reports by Date</span>
            </div>

            <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;margin-bottom:14px">
              <div style="flex:1;min-width:180px">
                <label style="font-size:12px;font-weight:700;display:block;margin-bottom:4px">Select Date / Day:</label>
                <input type="date" id="adminReportDaySearch" value="<?= date('Y-m-d') ?>" onchange="searchReportsByDay()" style="width:100%;padding:10px 14px;border-radius:10px;border:1px solid var(--line);background:var(--white);color:var(--ink);font-size:13px">
              </div>
            </div>

            <!-- Search Results Output -->
            <div id="daySearchResultsContainer">
              <?php
              $todayStr = date('Y-m-d');
              $initialReports = rows($pdo, 'SELECT r.report_id, r.report_code, r.title, r.category, r.location, r.status, r.priority, r.created_at, COALESCE(res.full_name, "Anonymous") AS resident_name FROM reports r LEFT JOIN Barangay_resident res ON res.resident_id=r.resident_id WHERE DATE(r.created_at) = ? ORDER BY r.created_at DESC', [$todayStr]);
              $showingFallback = false;
              if (empty($initialReports)) {
                  $initialReports = rows($pdo, 'SELECT r.report_id, r.report_code, r.title, r.category, r.location, r.status, r.priority, r.created_at, COALESCE(res.full_name, "Anonymous") AS resident_name FROM reports r LEFT JOIN Barangay_resident res ON res.resident_id=r.resident_id ORDER BY r.created_at DESC LIMIT 5');
                  $showingFallback = true;
              }
              ?>
              <div style="margin-bottom:8px;font-size:12px;" class="muted">
                <?= $showingFallback ? 'No reports submitted today. Showing recent submitted reports:' : 'Submitted reports for today (<b>' . date('M j, Y') . '</b>):' ?>
              </div>
              <div class="table-wrap">
                <table>
                  <thead>
                    <tr>
                      <th>Report Code & Title</th>
                      <th>Category</th>
                      <th>Reporter</th>
                      <th>Location</th>
                      <th>Submitted Date & Time</th>
                      <th>Status</th>
                      <th>Action</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($initialReports as $ir): ?>
                      <tr>
                        <td><b>#<?= h($ir['report_code'] ?: ('RH-' . strtoupper(dechex($ir['report_id'])))) ?></b> · <?= h($ir['title']) ?></td>
                        <td><span class="status blue" style="font-size:10px;padding:2px 6px"><?= h($ir['category']) ?></span></td>
                        <td><?= h($ir['resident_name']) ?></td>
                        <td>📍 <?= h($ir['location']) ?></td>
                        <td><small><?= h(date('M j, Y - g:i A', strtotime($ir['created_at']))) ?></small></td>
                        <td><span class="status <?= status_class($ir['status']) ?>"><?= h($ir['status']) ?></span></td>
                        <td><a class="btn tiny secondary" href="?page=reports&detail=<?= $ir['report_id'] ?>">Details →</a></td>
                      </tr>
                    <?php endforeach; ?>
                    <?php if (empty($initialReports)): ?>
                      <tr><td colspan="7" class="empty">No submitted reports found.</td></tr>
                    <?php endif; ?>
                  </tbody>
                </table>
              </div>
            </div>
          </section>

          <!-- API & AJAX Integration Live Weather & Hazards Widget Card (Assignment Requirement) -->
          <section class="panel" style="padding:16px 20px;margin-bottom:20px;border-left:4px solid var(--blue);background:var(--white)">
            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px">
              <span class="eyebrow" style="margin:0;font-size:11px;color:var(--blue)">⚡ LIVE API & AJAX INTEGRATION WIDGET</span>
              <span class="status blue" style="font-size:10px;padding:2px 8px">REST API & Fetch API Ready</span>
            </div>
            <div id="ajaxWeatherWidget">
              <span class="muted small">⏳ Fetching live weather & environmental API data via AJAX...</span>
            </div>
          </section>

          <?php if ($u['role'] === 'Barangay Resident'): ?>
            <!-- 1. RESIDENT PROTOTYPE ACTION GRID CARDS -->
            <div class="action-grid">
              <a href="?page=report" class="action-grid-card">
                <div class="action-grid-icon blue">📢</div>
                <div><h3>Report Issue</h3><p>Submit a new report with photo & location</p></div>
              </a>
              <a href="?page=track" class="action-grid-card">
                <div class="action-grid-icon green">📋</div>
                <div><h3>Track Report</h3><p>Check report status in real-time</p></div>
              </a>
              <a href="?page=history" class="action-grid-card">
                <div class="action-grid-icon amber">📜</div>
                <div><h3>Report History</h3><p>View your past reports & resolutions</p></div>
              </a>
              <a href="?page=profile" class="action-grid-card">
                <div class="action-grid-icon purple">👤</div>
                <div><h3>Profile</h3><p>Manage your account settings</p></div>
              </a>
            </div>

            <!-- Recent Updates List -->
            <?php $myReports = rows($pdo, 'SELECT * FROM reports WHERE resident_id=? ORDER BY created_at DESC LIMIT 5', [$u['id']]); ?>
            <section class="panel" style="margin-bottom:20px">
              <div class="panel-heading"><h3>Recent Updates</h3><a href="?page=track">View All →</a></div>
              <div class="table-wrap">
                <table>
                  <thead><tr><th>Report Title</th><th>Location</th><th>Status</th><th>Action</th></tr></thead>
                  <tbody>
                    <?php foreach ($myReports as $r): ?>
                      <tr>
                        <td><b><?= h($r['title']) ?></b><small><?= h(date('M j, Y - g:i A', strtotime($r['created_at']))) ?></small></td>
                        <td><?= h($r['location']) ?></td>
                        <td><span class="status <?= status_class($r['status']) ?>"><?= h($r['status']) ?></span></td>
                        <td><a class="btn tiny secondary" href="?page=reports&detail=<?= $r['report_id'] ?>">Details →</a></td>
                      </tr>
                    <?php endforeach; ?>
                    <?php if (!$myReports): ?><tr><td colspan="4" class="empty">No reports submitted yet.</td></tr><?php endif; ?>
                  </tbody>
                </table>
              </div>
            </section>

          <?php elseif ($u['role'] === 'Barangay Staff'): ?>
            <!-- 2. STAFF PROTOTYPE ACTION GRID CARDS -->
            <div class="action-grid">
              <a href="?page=track" class="action-grid-card">
                <div class="action-grid-icon amber">🔄</div>
                <div><h3>Verify Reports</h3><p>Review & verify submitted reports</p></div>
              </a>
              <a href="?page=reports" class="action-grid-card">
                <div class="action-grid-icon blue">▤</div>
                <div><h3>Manage Reports</h3><p>Track all barangay issue records</p></div>
              </a>
              <a href="?page=profile" class="action-grid-card">
                <div class="action-grid-icon purple">👤</div>
                <div><h3>Profile</h3><p>Manage your account settings</p></div>
              </a>
            </div>

            <?php $pendingVerifications = rows($pdo, 'SELECT r.*, COALESCE(res.full_name, u.name, "Anonymous") resident_name FROM reports r LEFT JOIN Barangay_resident res ON res.resident_id=r.resident_id LEFT JOIN users u ON u.id=r.resident_id WHERE r.is_verified=0 ORDER BY r.created_at DESC, r.report_id DESC'); ?>
            <section class="panel" style="margin-bottom:20px;border-left:4px solid #b45309">
              <div class="panel-heading"><h3>📋 Report Verification Queue</h3></div>
              <div class="table-wrap">
                <table>
                  <thead><tr><th>Report Title</th><th>Resident Reporter</th><th>Location</th><th>Submitted</th><th>Action</th></tr></thead>
                  <tbody>
                    <?php foreach ($pendingVerifications as $p):
                      $photos = get_report_photos((int)$p['report_id'], $p, $attachmentsByReport);
                    ?>
                      <tr>
                        <td style="min-width:240px;max-width:300px;width:300px;word-break:break-word;overflow-wrap:anywhere">
                          <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:4px">
                            <b>#<?= h($p['report_code'] ?: ('RH-' . strtoupper(dechex($p['report_id'])))) ?> · <?= h($p['title']) ?></b>
                            <span class="status blue" style="font-size:10px;padding:2px 6px"><?= h($p['category']) ?></span>
                          </div>

                          <!-- Description Box -->
                          <div style="margin-top:5px;font-size:12px;color:var(--ink);background:rgba(255,255,255,0.04);border-left:3px solid var(--blue);padding:6px 10px;border-radius:6px;word-break:break-word;overflow-wrap:anywhere;word-wrap:break-word;overflow:hidden;max-width:280px;box-sizing:border-box;line-height:1.4">
                            📝 <?= h($p['description']) ?>
                          </div>

                          <!-- Attached Photos Thumbnails -->
                          <?php if ($photos): ?>
                            <div style="display:flex;gap:6px;margin-top:6px;align-items:center;flex-wrap:wrap">
                              <span style="font-size:11px;font-weight:700" class="muted">📷 Photos:</span>
                              <?php foreach (array_slice($photos, 0, 3) as $photo): ?>
                                <img src="<?= h($photo['path']) ?>" alt="Evidence" style="width:40px;height:40px;object-fit:cover;border-radius:6px;border:1px solid var(--line);cursor:pointer;background:#0f172a" onclick="openLightbox('<?= h($photo['path']) ?>')" title="Click to enlarge photo">
                              <?php endforeach; ?>
                            </div>
                          <?php endif; ?>
                        </td>
                        <td>
                          <b><?= h($p['resident_name']) ?></b>
                        </td>
                        <td>
                          📍 <?= h($p['location']) ?>
                          <?php if ($p['latitude'] && $p['longitude']): ?>
                            <small class="muted" style="display:block"> (<?= number_format((float)$p['latitude'], 4) ?>, <?= number_format((float)$p['longitude'], 4) ?>)</small>
                          <?php endif; ?>
                        </td>
                        <td>
                          <b><?= h(date('M j, Y', strtotime($p['created_at']))) ?></b>
                          <small class="muted" style="display:block;font-size:11px"><?= h(date('g:i A', strtotime($p['created_at']))) ?></small>
                        </td>
                        <td>
                          <form method="post" style="display:inline-block" onsubmit="return showActionConfirmModal(this, { title: 'Verify Report', message: 'Are you sure you want to verify and approve this report for Official prioritization and assignment?', confirmBtnText: '✅ Verify Report', icon: '✅' })">
                            <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                            <input type="hidden" name="action" value="verify_report">
                            <input type="hidden" name="report_id" value="<?= $p['report_id'] ?>">
                            <button class="btn tiny primary">✅ Verify</button>
                          </form>
                          <a class="btn tiny secondary" href="?page=reports&detail=<?= $p['report_id'] ?>">View</a>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                    <?php if (!$pendingVerifications): ?><tr><td colspan="5" class="empty">🎉 All submitted reports verified!</td></tr><?php endif; ?>
                  </tbody>
                </table>
              </div>
            </section>

          <?php elseif ($u['role'] === 'Barangay Official'): ?>
            <!-- 3. OFFICIAL PROTOTYPE ACTION GRID CARDS -->
            <div class="action-grid">
              <a href="?page=reports" class="action-grid-card">
                <div class="action-grid-icon blue">▤</div>
                <div><h3>Reports</h3><p>View & manage all reports</p></div>
              </a>
              <a href="?page=tasks" class="action-grid-card">
                <div class="action-grid-icon amber">📑</div>
                <div><h3>Approvals</h3><p>Review & assign pending reports</p></div>
              </a>
              <a href="?page=analytics" class="action-grid-card">
                <div class="action-grid-icon green">📊</div>
                <div><h3>Analytics</h3><p>View statistics & category insights</p></div>
              </a>
              <a href="?page=settings" class="action-grid-card">
                <div class="action-grid-icon purple">⚙️</div>
                <div><h3>Settings</h3><p>Manage system preferences</p></div>
              </a>
            </div>

            <?php $verifiedAwaitingAssignment = rows($pdo, 'SELECT r.*, COALESCE(res.full_name, u.name, "Anonymous") resident_name FROM reports r LEFT JOIN Barangay_resident res ON res.resident_id=r.resident_id LEFT JOIN users u ON u.id=r.resident_id WHERE r.is_verified=1 AND r.personnel_id IS NULL AND r.status != "Rejected" ORDER BY r.created_at DESC, r.report_id DESC'); ?>
            <section class="panel" style="margin-bottom:20px;border-left:4px solid #2563eb">
              <div class="panel-heading"><h3>📋 Verified Reports Needing Assignment</h3></div>
              <div class="table-wrap">
                <table>
                  <thead><tr><th>Report Title & Details</th><th>Location & Time</th><th>Action</th></tr></thead>
                  <tbody>
                    <?php foreach ($verifiedAwaitingAssignment as $va):
                      $photos = get_report_photos((int)$va['report_id'], $va, $attachmentsByReport);
                    ?>
                      <tr>
                        <td style="min-width:240px;max-width:300px;width:300px;word-break:break-word;overflow-wrap:anywhere">
                          <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:4px">
                            <b>#<?= h($va['report_code'] ?: ('RH-' . strtoupper(dechex($va['report_id'])))) ?> · <?= h($va['title']) ?></b>
                            <span class="status blue" style="font-size:10px;padding:2px 6px"><?= h($va['category']) ?></span>
                          </div>
                          <small class="muted" style="display:block;margin-bottom:4px">Reporter: <?= h($va['resident_name']) ?></small>

                          <!-- Description Box -->
                          <div style="margin-top:5px;font-size:12px;color:var(--ink);background:rgba(255,255,255,0.04);border-left:3px solid var(--blue);padding:6px 10px;border-radius:6px;word-break:break-word;overflow-wrap:anywhere;word-wrap:break-word;overflow:hidden;max-width:280px;box-sizing:border-box;line-height:1.4">
                            📝 <?= h($va['description']) ?>
                          </div>

                          <!-- Attached Photos Thumbnails -->
                          <?php if ($photos): ?>
                            <div style="display:flex;gap:6px;margin-top:6px;align-items:center;flex-wrap:wrap">
                              <span style="font-size:11px;font-weight:700" class="muted">📷 Photos:</span>
                              <?php foreach (array_slice($photos, 0, 3) as $photo): ?>
                                <img src="<?= h($photo['path']) ?>" alt="Evidence" style="width:40px;height:40px;object-fit:cover;border-radius:6px;border:1px solid var(--line);cursor:pointer;background:#0f172a" onclick="openLightbox('<?= h($photo['path']) ?>')" title="Click to enlarge photo">
                              <?php endforeach; ?>
                            </div>
                          <?php endif; ?>
                        </td>
                        <td>
                          📍 <?= h($va['location']) ?>
                          <small class="muted" style="display:block;margin-top:2px">
                            <b><?= h(date('M j, Y', strtotime($va['created_at']))) ?></b> (<?= h(date('g:i A', strtotime($va['created_at']))) ?>)
                          </small>
                        </td>
                        <td><a class="btn tiny primary" href="?page=reports&detail=<?= $va['report_id'] ?>">Assign Personnel →</a></td>
                      </tr>
                    <?php endforeach; ?>
                    <?php if (!$verifiedAwaitingAssignment): ?><tr><td colspan="3" class="empty">All verified reports have been assigned!</td></tr><?php endif; ?>
                  </tbody>
                </table>
              </div>
            </section>

          <?php elseif ($u['role'] === 'Response Personnel'): ?>
            <!-- 4. RESPONSE PERSONNEL PROTOTYPE ACTION GRID CARDS -->
            <div class="action-grid">
              <a href="?page=tasks" class="action-grid-card">
                <div class="action-grid-icon blue">📥</div>
                <div><h3>Assigned Tasks</h3><p>View your assigned operations</p></div>
              </a>
              <a href="?page=reports" class="action-grid-card">
                <div class="action-grid-icon green">🚨</div>
                <div><h3>Incidents</h3><p>Ongoing & completed issues</p></div>
              </a>
              <a href="?page=locations" class="action-grid-card">
                <div class="action-grid-icon amber">📍</div>
                <div><h3>Map</h3><p>View incident locations</p></div>
              </a>
              <a href="?page=profile" class="action-grid-card">
                <div class="action-grid-icon purple">👤</div>
                <div><h3>Profile</h3><p>Manage account settings</p></div>
              </a>
            </div>

            <?php
            $chkResp = $pdo->prepare('SELECT personnel_id FROM Response_personnel WHERE personnel_id=? OR LOWER(email)=?');
            $chkResp->execute([$u['id'], strtolower($u['email'])]);
            $myPsnId = $chkResp->fetchColumn() ?: 0;
            $myAssignedReports = rows($pdo, "SELECT * FROM reports WHERE personnel_id=? AND status != 'Rejected' ORDER BY FIELD(priority, 'High', 'Medium', 'Normal') ASC, updated_at DESC", [$myPsnId]);
            ?>
            <section class="panel" style="margin-bottom:20px;border-left:4px solid #15803d">
              <div class="panel-heading"><h3>📋 Recent Assigned Incidents</h3></div>
              <div class="table-wrap">
                <table>
                  <thead><tr><th>Title & Description</th><th>Location & Urgency</th><th>Status</th><th>Action</th></tr></thead>
                  <tbody>
                    <?php foreach ($myAssignedReports as $ma):
                      $photos = get_report_photos((int)$ma['report_id'], $ma, $attachmentsByReport);
                    ?>
                      <tr>
                        <td style="min-width:240px;max-width:300px;width:300px;word-break:break-word;overflow-wrap:anywhere">
                          <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:4px">
                            <b>#<?= h($ma['report_code'] ?: ('RH-' . strtoupper(dechex($ma['report_id'])))) ?> · <?= h($ma['title']) ?></b>
                            <span class="status blue" style="font-size:10px;padding:2px 6px"><?= h($ma['category']) ?></span>
                            <span class="priority <?= strtolower($ma['priority']) ?>" style="font-size:10px;padding:2px 8px;font-weight:700"><?= h($ma['priority']) ?></span>
                          </div>

                          <!-- Description Box -->
                          <div style="margin-top:5px;font-size:12px;color:var(--ink);background:rgba(255,255,255,0.04);border-left:3px solid var(--blue);padding:6px 10px;border-radius:6px;word-break:break-word;overflow-wrap:anywhere;word-wrap:break-word;overflow:hidden;max-width:280px;box-sizing:border-box;line-height:1.4">
                            📝 <?= h($ma['description']) ?>
                          </div>

                          <!-- Attached Photos Thumbnails -->
                          <?php if ($photos): ?>
                            <div style="display:flex;gap:6px;margin-top:6px;align-items:center;flex-wrap:wrap">
                              <span style="font-size:11px;font-weight:700" class="muted">📷 Photos:</span>
                              <?php foreach (array_slice($photos, 0, 3) as $photo): ?>
                                <img src="<?= h($photo['path']) ?>" alt="Evidence" style="width:40px;height:40px;object-fit:cover;border-radius:6px;border:1px solid var(--line);cursor:pointer;background:#0f172a" onclick="openLightbox('<?= h($photo['path']) ?>')" title="Click to enlarge photo">
                              <?php endforeach; ?>
                            </div>
                          <?php endif; ?>
                        </td>
                        <td>
                          📍 <?= h($ma['location']) ?><br>
                          <small style="display:inline-block;margin-top:2px"><b>Priority Level:</b> <span class="priority <?= strtolower($ma['priority']) ?>" style="font-size:10px;padding:2px 7px"><?= h($ma['priority']) ?></span></small>
                          <?php if (!empty($ma['urgency_notes'])): ?>
                            <small style="display:block;margin-top:4px;color:#b45309"><b>Urgency Note:</b> <?= h($ma['urgency_notes']) ?></small>
                          <?php endif; ?>
                          <small class="muted" style="display:block;margin-top:2px">
                            <b>Updated:</b> <?= h(date('M j, Y - g:i A', strtotime($ma['updated_at']))) ?>
                          </small>
                        </td>
                        <td><span class="status <?= status_class($ma['status']) ?>"><?= h($ma['status']) ?></span></td>
                        <td><a class="btn tiny primary" href="?page=reports&detail=<?= $ma['report_id'] ?>">Update Status & Proof →</a></td>
                      </tr>
                    <?php endforeach; ?>
                    <?php if (!$myAssignedReports): ?><tr><td colspan="4" class="empty">No assigned reports currently.</td></tr><?php endif; ?>
                  </tbody>
                </table>
              </div>
            </section>

          <?php else: ?>
            <!-- 5. ADMIN PROTOTYPE ACTION GRID CARDS -->
            <div class="action-grid">
              <a href="?page=users" class="action-grid-card">
                <div class="action-grid-icon blue">👤</div>
                <div><h3>User Management</h3><p>Add, edit, or deactivate users</p></div>
              </a>
              <a href="?page=categories" class="action-grid-card">
                <div class="action-grid-icon green">🏷️</div>
                <div><h3>Issue Categories</h3><p>Add, edit, or delete categories</p></div>
              </a>
              <a href="?page=reports" class="action-grid-card">
                <div class="action-grid-icon amber">▤</div>
                <div><h3>Reports</h3><p>View & manage all reports</p></div>
              </a>
              <a href="?page=analytics" class="action-grid-card">
                <div class="action-grid-icon purple">📊</div>
                <div><h3>Map & Analytics</h3><p>Analyze community data</p></div>
              </a>
              <a href="?page=settings" class="action-grid-card">
                <div class="action-grid-icon red">⚙️</div>
                <div><h3>System Settings</h3><p>Configure system preferences</p></div>
              </a>
            </div>

            <div class="stats-grid">
              <div class="stat-card"><div class="stat-top"><span>Total Users</span><span class="stat-icon navy">👤</span></div><strong><?= (int)$pdo->query('SELECT COUNT(*) FROM Barangay_resident')->fetchColumn() + (int)$pdo->query('SELECT COUNT(*) FROM Barangay_staff')->fetchColumn() + (int)$pdo->query('SELECT COUNT(*) FROM Barangay_official')->fetchColumn() + (int)$pdo->query('SELECT COUNT(*) FROM Response_personnel')->fetchColumn() ?></strong><small>Users across ERD tables</small></div>
              <div class="stat-card"><div class="stat-top"><span>Total Reports</span><span class="stat-icon blue">▤</span></div><strong><?= $stats['total'] ?></strong><small>Database reports</small></div>
              <div class="stat-card"><div class="stat-top"><span>Resolved</span><span class="stat-icon green">✓</span></div><strong><?= $stats['resolved'] ?></strong><small>Closed with proof</small></div>
              <div class="stat-card"><div class="stat-top"><span>Pending</span><span class="stat-icon amber">◷</span></div><strong><?= $stats['pending'] ?></strong><small>Pending verification</small></div>
            </div>
          <?php endif; ?>

          <!-- Barangay Ganayon 3D Map -->
          <?php [$mapScope, $mapParams] = report_scope($u); ?>
          <?php $mapReports = rows($pdo, "SELECT report_id AS id, title, category, location, latitude, longitude, status FROM reports WHERE latitude IS NOT NULL AND longitude IS NOT NULL AND $mapScope", $mapParams); ?>
          <section class="panel" style="margin-bottom:22px;padding:20px">
            <div class="panel-heading" style="padding:0 0 15px 0;border-bottom:none;display:flex;justify-content:space-between;align-items:center">
              <div>
                <p class="eyebrow" style="margin:0">BARANGAY GANAYON, LIANGA, SURIGAO DEL SUR EXCLUSIVE SCOPE</p>
                <h3 style="margin:2px 0 0">📍 Barangay Ganayon, Lianga Community Issue Map</h3>
              </div>
            </div>
            <div id="dashboardMap"></div>
            <script>
              document.addEventListener('DOMContentLoaded', function() {
                initDashboardMap(<?= json_encode($mapReports) ?>);
              });
            </script>
          </section>

        <?php elseif ($page === 'report'): ?>
          <!-- REPORT ISSUE SCREEN (SCREEN 4) -->
          <div class="page-heading">
            <div>
              <p class="eyebrow">REPORT ISSUE</p>
              <h1>Submit a Barangay Report</h1>
            </div>
          </div>

          <div class="form-panel">
            <form id="createReportForm" method="post" enctype="multipart/form-data" class="form-stack" onsubmit="return handleCreateReportSubmit(event)">
              <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
              <input type="hidden" name="action" value="create_report">
              <input type="hidden" name="latitude" id="latitudeInput" value="8.654518">
              <input type="hidden" name="longitude" id="longitudeInput" value="126.099873">

              <?php $activeCategories = get_all_categories($pdo); ?>

              <!-- Multi-Selection Quick Category Selection -->
              <label>Select Issue Categories (Multiple Selection Allowed)
                <div class="category-pills">
                  <?php foreach ($activeCategories as $catItem): ?>
                    <button type="button" class="category-pill" data-category="<?= h($catItem['name']) ?>" onclick="toggleCategoryPill(this, '<?= h(addslashes($catItem['name'])) ?>')">
                      <?= h($catItem['icon'] ?? '📌') ?> <?= h($catItem['name']) ?>
                    </button>
                  <?php endforeach; ?>
                </div>
                <div id="selectedCategorySummary" style="margin-top:4px">
                  <small class="muted">Click one or more category pills above to select multiple categories.</small>
                </div>
              </label>

              <label>Issue Categories *
                <input type="hidden" name="category" id="categoryHiddenInput" value="Other">
                <select id="categorySelect" name="categories[]" multiple style="height:100px" onchange="syncCategoriesFromSelect()">
                  <?php foreach ($activeCategories as $catItem): ?>
                    <option value="<?= h($catItem['name']) ?>"><?= h($catItem['icon'] ?? '📌') ?> <?= h($catItem['name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </label>

              <!-- Location Selection Option -->
              <label>Location Selection Method
                <div style="display:flex;gap:10px;margin-bottom:6px;flex-wrap:wrap">
                  <button type="button" id="btnModeGPS" class="btn tiny secondary" onclick="setLocationMode('gps')">📍 Get Current Location</button>
                  <button type="button" id="btnModeMap" class="btn tiny primary" onclick="setLocationMode('map')">🗺 Point Specific Location on Map</button>
                </div>
              </label>

              <label>Location / Address *
                <input name="location" id="locationAddressInput" required placeholder="Street name, Purok, or landmark">
              </label>

              <label>Barangay Issue Map Pin
                <div id="reportMap" class="map-box"></div>
                <div style="display:flex;justify-content:space-between;align-items:center;margin-top:6px">
                  <span id="mapInstruction" class="small muted">Click map or drag marker to point to the exact location.</span>
                  <button type="button" id="btnDetectLocation" class="btn tiny secondary" style="display:none">📍 Detect GPS Location</button>
                </div>
              </label>

              <label>Issue Description *
                <textarea name="description" rows="4" required placeholder="Describe the issue..."></textarea>
              </label>

              <!-- Photo Evidence Option -->
              <label>Photo Evidence Attachment (Multiple Photos Allowed)
                <div style="display:flex;gap:10px;margin-bottom:10px;flex-wrap:wrap">
                  <button type="button" class="btn secondary tiny" onclick="openCameraModal()">
                    <span style="font-size:16px">📷</span> Open Live Camera
                  </button>

                  <label for="reportGalleryInput" class="btn secondary tiny" style="cursor:pointer;margin:0">
                    <span style="font-size:16px">🖼</span> Choose Photos from Gallery
                  </label>
                  <input type="file" id="reportGalleryInput" name="attachment_gallery[]" multiple accept="image/*" style="position:absolute;opacity:0;width:1px;height:1px" onchange="handleMultipleFilePreview(this)">
                  <input type="hidden" name="webcam_photos" id="webcamPhotosInput">
                </div>

                <div id="imagePreviewContainer" class="image-preview-container" style="display:none">
                  <p class="small muted" style="margin:4px 0"><b>Selected Photos Preview:</b></p>
                  <div id="imagePreviewGrid" style="display:flex;gap:8px;flex-wrap:wrap"></div>
                </div>
              </label>

              <div class="form-actions">
                <a class="btn secondary" href="?page=dashboard">Cancel</a>
                <button class="btn primary" type="submit">Submit Report →</button>
              </div>
            </form>
          </div>

          <!-- Custom In-App Report Submit Confirmation Lightbox Modal -->
          <div id="submitConfirmModal" class="lightbox-modal">
            <div class="lightbox-content" style="max-width:520px;padding:28px">
              <span class="lightbox-close" onclick="closeSubmitConfirmModal()">&times;</span>

              <div style="display:flex;align-items:center;gap:14px;margin-bottom:12px">
                <div style="width:46px;height:46px;border-radius:14px;background:var(--blue-light);color:var(--blue);display:grid;place-items:center;font-size:24px;flex-shrink:0">
                  📋
                </div>
                <div>
                  <h3 style="margin:0;font-size:18px;color:var(--ink)">Confirm Report Submission</h3>
                  <p class="muted small" style="margin:2px 0 0">Barangay Ganayon Community Resolution Portal</p>
                </div>
              </div>

              <div style="background:var(--bg);border:1px solid var(--line);border-radius:12px;padding:16px;margin:16px 0 20px">
                <p style="margin:0 0 10px;font-size:13px;color:var(--ink);line-height:1.5">
                  Are you sure you want to submit this report to the <b>Barangay Ganayon Administration</b>?
                </p>
                <div style="font-size:12px;color:var(--muted);display:flex;flex-direction:column;gap:6px;border-top:1px solid var(--line);padding-top:10px">
                  <div><b>📍 Location:</b> <span id="confirmSummaryLocation" style="color:var(--ink)">-</span></div>
                  <div><b>📝 Description:</b> <span id="confirmSummaryDescription" style="color:var(--ink)">-</span></div>
                </div>
              </div>

              <div style="display:flex;justify-content:flex-end;gap:10px">
                <button type="button" class="btn secondary" onclick="closeSubmitConfirmModal()">Cancel</button>
                <button type="button" class="btn primary" onclick="executeSubmitReportForm()">Yes, Submit Report →</button>
              </div>
            </div>
          </div>

          <script>
            function handleCreateReportSubmit(event) {
              const form = document.getElementById('createReportForm');
              const locInput = document.getElementById('locationAddressInput');
              const descInput = form ? form.querySelector('textarea[name="description"]') : null;

              const locVal = locInput ? locInput.value.trim() : 'Barangay Ganayon';
              const descVal = descInput ? descInput.value.trim() : '';

              const summaryMsg = 'Are you sure you want to submit this community report to Barangay Ganayon Administration?\n\n📍 Location: ' + locVal + '\n📝 Description: ' + (descVal ? (descVal.length > 80 ? descVal.substring(0, 80) + '...' : descVal) : 'No description provided');

              if (event && event.preventDefault) {
                event.preventDefault();
              }

              return showActionConfirmModal(form, {
                title: 'Submit Barangay Report',
                message: summaryMsg,
                confirmBtnText: 'Yes, Submit Report →',
                icon: '📋'
              });
            }

            window.addEventListener('load', function() {
              if (typeof initCreateReportMap === 'function') {
                initCreateReportMap();
              }
            });
            document.addEventListener('DOMContentLoaded', function() {
              if (typeof initCreateReportMap === 'function') {
                initCreateReportMap();
              }
            });
          </script>

        <?php elseif ($page === 'track'): ?>
          <!-- TRACK REPORT SCREEN: Real-Time Progress & Active Tracking -->
          <div class="page-heading">
            <div>
              <p class="eyebrow">LIVE TRACKING</p>
              <h1>Active Report Tracking & Status Progress</h1>
              <p class="muted" style="margin-top:4px;font-size:13px">Monitor real-time updates, timeline progress, and assigned personnel for ongoing community reports.</p>
            </div>
            <?php if ($u['role'] === 'Barangay Resident'): ?>
              <a class="btn primary" href="?page=report">＋ New Report</a>
            <?php endif; ?>
          </div>

          <?php
          [$myReportScope, $myReportParams] = report_scope($u, 'r.');
          $myReports = rows($pdo, "SELECT r.*,
            COALESCE(stf.full_name, psn.full_name, off.full_name, 'Awaiting Staff') AS handler_name,
            COALESCE(stf.position, psn.position, off.position, 'Barangay Staff') AS handler_position
            FROM reports r
            LEFT JOIN Barangay_staff stf ON stf.staff_id = r.staff_id
            LEFT JOIN Response_personnel psn ON psn.personnel_id = r.personnel_id
            LEFT JOIN Barangay_official off ON off.official_id = r.official_id
            WHERE $myReportScope
            ORDER BY r.created_at DESC", $myReportParams);

          $pendingCount = 0;
          $inProgressCount = 0;
          $resolvedCount = 0;
          $rejectedCount = 0;

          foreach ($myReports as $mr) {
            if ($mr['status'] === 'Pending') $pendingCount++;
            elseif ($mr['status'] === 'In Progress') $inProgressCount++;
            elseif ($mr['status'] === 'Resolved') $resolvedCount++;
            elseif ($mr['status'] === 'Rejected') $rejectedCount++;
          }
          $activeCount = $pendingCount + $inProgressCount;
          ?>

          <!-- Summary Stats Grid -->
          <div class="stats-grid">
            <div class="stat-card">
              <div class="stat-top"><span>ACTIVE REPORTS</span><span style="font-size:18px">📋</span></div>
              <strong style="color:var(--blue)"><?= $activeCount ?></strong>
              <small>Reports currently open & being processed</small>
            </div>
            <div class="stat-card">
              <div class="stat-top"><span>PENDING REVIEW</span><span style="font-size:18px">⏳</span></div>
              <strong style="color:var(--amber)"><?= $pendingCount ?></strong>
              <small>Submitted & awaiting staff verification</small>
            </div>
            <div class="stat-card">
              <div class="stat-top"><span>IN PROGRESS</span><span style="font-size:18px">🛠️</span></div>
              <strong style="color:#8b5cf6"><?= $inProgressCount ?></strong>
              <small>Assigned & field response ongoing</small>
            </div>
            <div class="stat-card">
              <div class="stat-top"><span>TOTAL SUBMITTED</span><span style="font-size:18px">📑</span></div>
              <strong><?= count($myReports) ?></strong>
              <small>Overall reports filed by account</small>
            </div>
          </div>

          <!-- Search & Filter Controls -->
          <div style="display:flex;gap:12px;margin-bottom:16px;flex-wrap:wrap;align-items:center;justify-content:space-between">
            <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;flex:1">
              <input type="text" id="tableSearch" placeholder="🔍 Search by code, title, location..." style="max-width:320px;padding:9px 14px;border-radius:10px;border:1px solid var(--line);background:var(--white);color:var(--ink);font-size:13px">
              <select id="categoryFilter" style="padding:9px 14px;border-radius:10px;border:1px solid var(--line);background:var(--white);color:var(--ink);font-size:13px;font-family:inherit">
                <option value="ALL">All Categories</option>
                <option value="Road Issue">Road Issue</option>
                <option value="Street Light">Street Light</option>
                <option value="Drainage">Drainage</option>
                <option value="Sanitation">Sanitation</option>
                <option value="Public Safety">Public Safety</option>
                <option value="Water Supply">Water Supply</option>
                <option value="Flooding">Flooding</option>
                <option value="Other">Other Issues</option>
              </select>
            </div>
          </div>

          <div class="status-tabs">
            <a href="#" class="status-tab active" data-status="ACTIVE">Active Reports (<?= $activeCount ?>)</a>
            <a href="#" class="status-tab" data-status="Pending">Pending Review (<?= $pendingCount ?>)</a>
            <a href="#" class="status-tab" data-status="In Progress">In Progress (<?= $inProgressCount ?>)</a>
            <a href="#" class="status-tab" data-status="Resolved">Resolved (<?= $resolvedCount ?>)</a>
            <a href="#" class="status-tab" data-status="Rejected">Rejected (<?= $rejectedCount ?>)</a>
            <a href="#" class="status-tab" data-status="ALL">Show All (<?= count($myReports) ?>)</a>
          </div>

          <section class="panel">
            <div class="table-wrap">
              <table id="reportsTable">
                <thead>
                  <tr>
                    <th>Report Code & Title</th>
                    <th>Category & Priority</th>
                    <th>Verification Status</th>
                    <th>Live Tracking Progress</th>
                    <th>Assigned Responder</th>
                    <th>Last Updated</th>
                    <th>Action</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($myReports as $mr):
                    // Timeline step calculation
                    if ($mr['status'] === 'Pending') {
                        if (!empty($mr['is_verified'])) {
                            $stepLabel = 'Step 2/4: Verified by Staff';
                            $percent = 50;
                            $barColor = '#3b82f6';
                            $badgeClass = 'blue';
                        } else {
                            $stepLabel = 'Step 1/4: Submitted & Pending Review';
                            $percent = 25;
                            $barColor = '#f59e0b';
                            $badgeClass = 'amber';
                        }
                    } elseif ($mr['status'] === 'In Progress') {
                        $stepLabel = 'Step 3/4: Field Action / In Progress';
                        $percent = 75;
                        $barColor = '#8b5cf6';
                        $badgeClass = 'purple';
                    } elseif ($mr['status'] === 'Resolved') {
                        $stepLabel = 'Step 4/4: Resolved & Closed';
                        $percent = 100;
                        $barColor = '#10b981';
                        $badgeClass = 'green';
                    } else {
                        $stepLabel = 'Closed: Report Rejected';
                        $percent = 100;
                        $barColor = '#ef4444';
                        $badgeClass = 'red';
                    }
                  ?>
                    <tr data-status="<?= h($mr['status']) ?>" data-category="<?= h($mr['category']) ?>" data-priority="<?= h($mr['priority']) ?>">
                      <td style="min-width:240px;max-width:300px;width:300px;word-break:break-word;overflow-wrap:anywhere">
                        <b>#<?= h($mr['report_code'] ?? ('RH-00' . $mr['report_id'])) ?></b> · <b><?= h($mr['title']) ?></b><br>
                        <small class="muted">📍 <?= h($mr['location']) ?></small>

                        <!-- Description Box -->
                        <div style="margin-top:6px;font-size:12px;color:var(--ink);background:rgba(255,255,255,0.04);border-left:3px solid var(--blue);padding:6px 10px;border-radius:6px;word-break:break-word;overflow-wrap:anywhere;word-wrap:break-word;overflow:hidden;max-width:280px;box-sizing:border-box;line-height:1.4">
                          📝 <?= h($mr['description']) ?>
                        </div>

                        <!-- Attached Photos Thumbnails -->
                        <?php
                          $photos = get_report_photos((int)$mr['report_id'], $mr, $attachmentsByReport);
                        ?>
                        <?php if ($photos): ?>
                          <div style="display:flex;gap:6px;margin-top:6px;align-items:center;flex-wrap:wrap">
                            <span style="font-size:11px;font-weight:700" class="muted">📷 Photos:</span>
                            <?php foreach (array_slice($photos, 0, 3) as $photo): ?>
                              <img src="<?= h($photo['path']) ?>" alt="Evidence" style="width:38px;height:38px;object-fit:cover;border-radius:6px;border:1px solid var(--line);cursor:pointer;background:#0f172a" onclick="openLightbox('<?= h($photo['path']) ?>')" title="Click to enlarge photo">
                            <?php endforeach; ?>
                          </div>
                        <?php endif; ?>
                      </td>
                      <td>
                        <span class="status blue" style="font-size:10px;padding:2px 7px"><?= h($mr['category']) ?></span><br>
                        <span class="priority <?= strtolower($mr['priority']) ?>" style="font-size:10px;padding:2px 7px;margin-top:4px"><?= h($mr['priority']) ?></span>
                      </td>
                      <td>
                        <?php if ($mr['status'] === 'Rejected'): ?>
                          <span class="status red" style="font-size:11px;padding:3px 8px">❌ Rejected</span>
                          <?php if (!empty($mr['rejection_reason'])): ?>
                            <small style="display:block;margin-top:4px;color:#ef4444;max-width:180px;line-height:1.3"><b>Reason:</b> <?= h($mr['rejection_reason']) ?></small>
                          <?php endif; ?>
                        <?php elseif (!empty($mr['is_verified'])): ?>
                          <span class="status green" style="font-size:11px;padding:3px 8px">✅ Verified</span>
                        <?php else: ?>
                          <span class="status amber" style="font-size:11px;padding:3px 8px">⏳ Pending Staff Review</span>
                        <?php endif; ?>
                      </td>
                      <td style="min-width:200px">
                        <div style="display:flex;justify-content:space-between;align-items:center;font-size:11px;font-weight:700;margin-bottom:4px">
                          <span class="status <?= $badgeClass ?>" style="font-size:10px;padding:2px 7px"><?= $stepLabel ?></span>
                          <span class="muted"><?= $percent ?>%</span>
                        </div>
                        <div style="height:6px;background:var(--line);border-radius:10px;overflow:hidden">
                          <div style="height:100%;width:<?= $percent ?>%;background:<?= $barColor ?>;border-radius:10px"></div>
                        </div>
                      </td>
                      <td>
                        <?php if ($mr['handler_name'] !== 'Awaiting Staff'): ?>
                          <b>👤 <?= h($mr['handler_name']) ?></b><br>
                          <small><?= h($mr['handler_position']) ?></small>
                        <?php else: ?>
                          <span class="status amber" style="font-size:10px">⏳ Awaiting Staff</span>
                        <?php endif; ?>
                      </td>
                      <td><?= h(date('M j, Y - g:i A', strtotime($mr['updated_at']))) ?></td>
                      <td>
                        <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
                          <a class="btn tiny primary" href="?page=reports&detail=<?= $mr['report_id'] ?>">Track Progress →</a>
                          <?php if (($u['role'] === 'Barangay Resident' && (int)($mr['resident_id'] ?? 0) === (int)$u['id']) || is_staff($u) || is_admin($u)): ?>
                            <a class="btn tiny secondary" href="?page=reports&detail=<?= $mr['report_id'] ?>&edit=1">✏️ Edit</a>
                            <form method="post" onsubmit="return showActionConfirmModal(this, { title: 'Delete Report', message: 'Are you sure you want to permanently delete this report? This action cannot be undone.', confirmBtnText: '🗑 Permanently Delete', confirmBtnClass: 'btn danger full', icon: '🗑' })" style="display:inline">
                              <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                              <input type="hidden" name="action" value="delete_report">
                              <input type="hidden" name="report_id" value="<?= $mr['report_id'] ?>">
                              <button class="btn tiny danger" type="submit">🗑</button>
                            </form>
                          <?php endif; ?>
                        </div>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                  <?php if (!$myReports): ?><tr><td colspan="6" class="empty">No reports found.</td></tr><?php endif; ?>
                </tbody>
              </table>
            </div>
          </section>

        <?php elseif ($page === 'history'): ?>
          <!-- REPORT HISTORY SCREEN: Historical Log, Past Resolutions & Proof Audit -->
          <div class="page-heading">
            <div>
              <p class="eyebrow">REPORT HISTORY & ARCHIVES</p>
              <h1>Past Reports & Resolutions Log</h1>
              <p class="muted" style="margin-top:4px;font-size:13px">Review completed resolutions, inspect proof of work photos, rejection records, and historical logs.</p>
            </div>
            <?php if ($u['role'] === 'Barangay Resident'): ?>
              <a class="btn primary" href="?page=report">＋ New Report</a>
            <?php endif; ?>
          </div>

          <?php
          [$myReportScope, $myReportParams] = report_scope($u, 'r.');
          $myReports = rows($pdo, "SELECT r.*,
            COALESCE(stf.full_name, psn.full_name, off.full_name, 'N/A') AS handler_name
            FROM reports r
            LEFT JOIN Barangay_staff stf ON stf.staff_id = r.staff_id
            LEFT JOIN Response_personnel psn ON psn.personnel_id = r.personnel_id
            LEFT JOIN Barangay_official off ON off.official_id = r.official_id
            WHERE $myReportScope
            ORDER BY r.created_at DESC", $myReportParams);

          $totalHistory = count($myReports);
          $pendingCount = 0;
          $inProgressCount = 0;
          $resolvedCount = 0;
          $rejectedCount = 0;

          foreach ($myReports as $mr) {
            if ($mr['status'] === 'Pending') $pendingCount++;
            elseif ($mr['status'] === 'In Progress') $inProgressCount++;
            elseif ($mr['status'] === 'Resolved') $resolvedCount++;
            elseif ($mr['status'] === 'Rejected') $rejectedCount++;
          }
          $closedCount = $resolvedCount + $rejectedCount;
          $successRate = $closedCount > 0 ? round(($resolvedCount / $closedCount) * 100) : 100;
          ?>

          <!-- Summary Stats Grid -->
          <div class="stats-grid">
            <div class="stat-card">
              <div class="stat-top"><span>TOTAL HISTORY</span><span style="font-size:18px">📜</span></div>
              <strong><?= $totalHistory ?></strong>
              <small>Total historical records archived</small>
            </div>
            <div class="stat-card">
              <div class="stat-top"><span>RESOLVED ISSUES</span><span style="font-size:18px">✅</span></div>
              <strong style="color:var(--green)"><?= $resolvedCount ?></strong>
              <small>Successfully resolved & verified</small>
            </div>
            <div class="stat-card">
              <div class="stat-top"><span>REJECTED / CLOSED</span><span style="font-size:18px">❌</span></div>
              <strong style="color:var(--red)"><?= $rejectedCount ?></strong>
              <small>Dismissed or rejected reports</small>
            </div>
            <div class="stat-card">
              <div class="stat-top"><span>RESOLUTION RATE</span><span style="font-size:18px">📈</span></div>
              <strong style="color:var(--blue)"><?= $successRate ?>%</strong>
              <small>Overall resolution success rate</small>
            </div>
          </div>

          <!-- Search & Filter Controls -->
          <div style="display:flex;gap:12px;margin-bottom:16px;flex-wrap:wrap;align-items:center;justify-content:space-between">
            <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;flex:1">
              <input type="text" id="tableSearch" placeholder="🔍 Search past reports, resolutions, or keywords..." style="max-width:320px;padding:9px 14px;border-radius:10px;border:1px solid var(--line);background:var(--white);color:var(--ink);font-size:13px">
              <select id="categoryFilter" style="padding:9px 14px;border-radius:10px;border:1px solid var(--line);background:var(--white);color:var(--ink);font-size:13px;font-family:inherit">
                <option value="ALL">All Categories</option>
                <option value="Road Issue">Road Issue</option>
                <option value="Street Light">Street Light</option>
                <option value="Drainage">Drainage</option>
                <option value="Sanitation">Sanitation</option>
                <option value="Public Safety">Public Safety</option>
                <option value="Water Supply">Water Supply</option>
                <option value="Flooding">Flooding</option>
                <option value="Other">Other Issues</option>
              </select>
            </div>
          </div>

          <div class="status-tabs">
            <a href="#" class="status-tab active" data-status="ALL">All Historical Logs (<?= $totalHistory ?>)</a>
            <a href="#" class="status-tab" data-status="Resolved">Resolved Records (<?= $resolvedCount ?>)</a>
            <a href="#" class="status-tab" data-status="Rejected">Rejected Records (<?= $rejectedCount ?>)</a>
            <a href="#" class="status-tab" data-status="Pending">Pending Audit (<?= $pendingCount ?>)</a>
            <a href="#" class="status-tab" data-status="In Progress">In Progress Audit (<?= $inProgressCount ?>)</a>
          </div>

          <section class="panel">
            <div class="table-wrap">
              <table id="reportsTable">
                <thead>
                  <tr>
                    <th>Report Code & Title</th>
                    <th>Location & Category</th>
                    <th>Submitted & Resolved Date</th>
                    <th>Final Status & Outcome</th>
                    <th>Action</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($myReports as $mr): ?>
                    <tr data-status="<?= h($mr['status']) ?>" data-category="<?= h($mr['category']) ?>" data-priority="<?= h($mr['priority']) ?>">
                      <td>
                        <b>#<?= h($mr['report_code'] ?? ('RH-00' . $mr['report_id'])) ?></b><br>
                        <?= h($mr['title']) ?>
                      </td>
                      <td>
                        <?= h($mr['location']) ?><br>
                        <span class="status blue" style="font-size:10px;padding:2px 7px;margin-top:3px"><?= h($mr['category']) ?></span>
                      </td>
                      <td>
                        <b>Submitted:</b> <?= h(date('M j, Y - g:i A', strtotime($mr['created_at']))) ?><br>
                        <?php if ($mr['status'] === 'Resolved' || $mr['status'] === 'Rejected'): ?>
                          <small class="muted"><b>Closed:</b> <?= h(date('M j, Y - g:i A', strtotime($mr['updated_at']))) ?></small>
                        <?php else: ?>
                          <small class="muted">Ongoing active log</small>
                        <?php endif; ?>
                      </td>
                      <td>
                        <span class="status <?= status_class($mr['status']) ?>"><?= h($mr['status']) ?></span>
                        <?php if ($mr['status'] === 'Resolved'): ?>
                          <?php if (!empty($mr['proof_of_resolution'])): ?>
                            <br><small style="color:var(--green);font-weight:700">📷 Proof Attached</small>
                          <?php else: ?>
                            <br><small class="muted">Resolved by Barangay</small>
                          <?php endif; ?>
                        <?php elseif ($mr['status'] === 'Rejected'): ?>
                          <?php if (!empty($mr['rejection_reason'])): ?>
                            <br><small style="color:var(--red);display:block;max-width:220px;white-space:normal;line-height:1.3"><b>Reason:</b> <?= h(mb_strimwidth($mr['rejection_reason'], 0, 50, '...')) ?></small>
                          <?php endif; ?>
                        <?php endif; ?>
                      </td>
                      <td>
                        <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
                          <a class="btn tiny secondary" href="?page=reports&detail=<?= $mr['report_id'] ?>">View Record →</a>
                          <?php if (($u['role'] === 'Barangay Resident' && (int)($mr['resident_id'] ?? 0) === (int)$u['id']) || is_staff($u) || is_admin($u)): ?>
                            <a class="btn tiny secondary" href="?page=reports&detail=<?= $mr['report_id'] ?>&edit=1">✏️ Edit</a>
                            <form method="post" onsubmit="return showActionConfirmModal(this, { title: 'Delete Report', message: 'Are you sure you want to permanently delete this report? This action cannot be undone.', confirmBtnText: '🗑 Permanently Delete', confirmBtnClass: 'btn danger full', icon: '🗑' })" style="display:inline">
                              <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                              <input type="hidden" name="action" value="delete_report">
                              <input type="hidden" name="report_id" value="<?= $mr['report_id'] ?>">
                              <button class="btn tiny danger" type="submit">🗑</button>
                            </form>
                          <?php endif; ?>
                        </div>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                  <?php if (!$myReports): ?><tr><td colspan="5" class="empty">No historical records found.</td></tr><?php endif; ?>
                </tbody>
              </table>
            </div>
          </section>

        <?php elseif ($page === 'reports'): ?>
          <!-- REPORT DETAILS & DIRECTORY SCREEN (SCREEN 6) -->
          <?php
          $detailId = (int)($_GET['detail'] ?? 0);
          if ($detailId > 0):
            [$detailScope, $detailParams] = report_scope($u, 'r.');
            $rep = rows($pdo, 'SELECT r.*, COALESCE(res.full_name, "N/A") resident_name, res.email resident_email, res.phone_number resident_phone, COALESCE(stf.full_name, "N/A") staff_name, COALESCE(vstf.full_name, "N/A") verifier_name, COALESCE(off.full_name, "N/A") official_name, COALESCE(psn.full_name, "N/A") personnel_name FROM reports r LEFT JOIN Barangay_resident res ON res.resident_id=r.resident_id LEFT JOIN Barangay_staff stf ON stf.staff_id=r.staff_id LEFT JOIN Barangay_staff vstf ON vstf.staff_id=r.verified_by LEFT JOIN Barangay_official off ON off.official_id=r.official_id LEFT JOIN Response_personnel psn ON psn.personnel_id=r.personnel_id WHERE r.report_id=? AND ' . $detailScope, array_merge([$detailId], $detailParams));
            $r = $rep[0] ?? null;
            if (!$r):
          ?>
              <div class="panel" style="padding:30px">
                <h2>Report Not Found</h2>
                <a class="btn primary" href="?page=reports">Back to Reports</a>
              </div>
            <?php else:
              $atts = rows($pdo, 'SELECT * FROM attachments WHERE report_id=? ORDER BY uploaded_at ASC', [$detailId]);
              $rawResponders = rows($pdo, 'SELECT personnel_id, full_name, position FROM Response_personnel ORDER BY full_name ASC');
              $responders = sort_and_format_responders($rawResponders, $r['category'] ?? '');
              $reportMessages = rows($pdo, 'SELECT * FROM report_messages WHERE report_id=? ORDER BY created_at ASC', [$detailId]);
            ?>
              <div class="page-heading">
                <div>
                  <p class="eyebrow"><a href="?page=reports">← Back to Reports</a></p>
                  <h1>#<?= h($r['report_code'] ?? ('RH-00' . $r['report_id'])) ?> — <?= h($r['title']) ?></h1>
                  <p class="muted">Submitted on <?= h(date('F j, Y g:i A', strtotime($r['created_at']))) ?></p>
                </div>
                <div style="display:flex;gap:8px;align-items:center">
                  <span class="status <?= status_class($r['status']) ?>" style="font-size:13px;padding:6px 14px"><?= h($r['status']) ?></span>
                  <?php if (($u['role'] === 'Barangay Resident' && (int)($r['resident_id'] ?? 0) === (int)$u['id']) || is_staff($u) || is_admin($u)): ?>
                    <button class="btn tiny secondary" type="button" onclick="openEditReportModal()">✏️ Edit Report</button>
                    <form method="post" onsubmit="return showActionConfirmModal(this, { title: 'Delete Report', message: 'Are you sure you want to permanently delete this report? This action cannot be undone.', confirmBtnText: '🗑 Permanently Delete', confirmBtnClass: 'btn danger full', icon: '🗑' })" style="display:inline-block">
                      <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                      <input type="hidden" name="action" value="delete_report">
                      <input type="hidden" name="report_id" value="<?= $r['report_id'] ?>">
                      <button class="btn tiny danger" type="submit">🗑 Delete</button>
                    </form>
                  <?php endif; ?>
                </div>
              </div>

              <!-- Edit Report Lightbox Modal -->
              <div id="editReportModal" class="lightbox-modal">
                <div class="lightbox-content" style="max-width:540px">
                  <span class="lightbox-close" onclick="closeEditReportModal()">&times;</span>
                  <h3 style="margin-top:0;display:flex;align-items:center;gap:8px">✏️ Edit Report Information</h3>
                  <p class="muted small" style="margin-bottom:18px">Update your submitted report information for #<?= h($r['report_code'] ?? ('RH-00' . $r['report_id'])) ?></p>

                  <form method="post" class="form-stack" onsubmit="return showActionConfirmModal(this, { title: 'Save Report Updates', message: 'Are you sure you want to save updates to this report information?', confirmBtnText: 'Save Updates →', icon: '✏️' })">
                    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                    <input type="hidden" name="action" value="update_report">
                    <input type="hidden" name="report_id" value="<?= $r['report_id'] ?>">

                    <label style="font-size:12px;font-weight:700">Issue Category *
                      <select name="category" required style="width:100%;padding:10px;border-radius:10px;border:1px solid var(--line);background:var(--white);color:var(--ink);font-family:inherit;margin-top:4px">
                        <?php foreach (['Road Issue', 'Street Light', 'Sanitation', 'Flooding', 'Drainage', 'Public Safety', 'Water Supply', 'Other'] as $catOpt): ?>
                          <option value="<?= h($catOpt) ?>" <?= str_contains($r['category'], $catOpt) ? 'selected' : '' ?>><?= h($catOpt) ?></option>
                        <?php endforeach; ?>
                      </select>
                    </label>

                    <label style="font-size:12px;font-weight:700">Location / Address *
                      <input name="location" required value="<?= h($r['location']) ?>" style="width:100%;padding:10px;border-radius:10px;border:1px solid var(--line);background:var(--white);color:var(--ink);font-family:inherit;margin-top:4px">
                    </label>

                    <label style="font-size:12px;font-weight:700">Issue Description *
                      <textarea name="description" rows="4" required style="width:100%;padding:10px;border-radius:10px;border:1px solid var(--line);background:var(--white);color:var(--ink);font-family:inherit;margin-top:4px"><?= h($r['description']) ?></textarea>
                    </label>

                    <?php if (($u['role'] ?? '') === 'Barangay Official' || is_admin($u)): ?>
                      <label style="font-size:12px;font-weight:700">Priority Level
                        <select name="priority" style="width:100%;padding:10px;border-radius:10px;border:1px solid var(--line);background:var(--white);color:var(--ink);font-family:inherit;margin-top:4px">
                          <option value="Normal" <?= $r['priority'] === 'Normal' ? 'selected' : '' ?>>Normal</option>
                          <option value="Medium" <?= $r['priority'] === 'Medium' ? 'selected' : '' ?>>Medium</option>
                          <option value="High" <?= $r['priority'] === 'High' ? 'selected' : '' ?>>High</option>
                        </select>
                      </label>
                    <?php endif; ?>

                    <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:20px">
                      <button type="button" class="btn secondary" onclick="closeEditReportModal()">Cancel</button>
                      <button type="submit" class="btn primary">Save Updates →</button>
                    </div>
                  </form>
                </div>
              </div>

              <script>
                function openEditReportModal() {
                  const m = document.getElementById('editReportModal');
                  if (m) m.style.display = 'flex';
                }
                function closeEditReportModal() {
                  const m = document.getElementById('editReportModal');
                  if (m) m.style.display = 'none';
                }
                document.addEventListener('DOMContentLoaded', function() {
                  const params = new URLSearchParams(window.location.search);
                  if (params.get('edit') === '1') {
                    openEditReportModal();
                  }
                });
              </script>

              <div class="detail-grid">
                <div class="panel" style="padding:24px">
                  <?php
                    $initialEvidence = array_filter($atts, fn($a) => ($a['attachment_type'] ?? '') !== 'Proof of Resolution');
                    $proofOfResolution = array_filter($atts, fn($a) => ($a['attachment_type'] ?? '') === 'Proof of Resolution');

                    if (!empty($r['proof_of_resolution'])) {
                        $alreadyInProof = false;
                        foreach ($proofOfResolution as $pr) {
                            if ($pr['file_path'] === $r['proof_of_resolution']) {
                                $alreadyInProof = true;
                                break;
                            }
                        }
                        if (!$alreadyInProof) {
                            $proofOfResolution[] = [
                                'attachment_id' => 0,
                                'file_name' => 'Proof of Resolution',
                                'file_path' => $r['proof_of_resolution'],
                                'attachment_type' => 'Proof of Resolution'
                            ];
                        }
                    }
                  ?>

                  <!-- SECTION 1: RESIDENT INITIAL EVIDENCE PHOTOS -->
                  <div style="margin-bottom:22px;background:rgba(37, 99, 235, 0.04);border:1px solid var(--blue-light);border-radius:12px;padding:16px">
                    <h4 style="margin:0 0 10px;color:var(--blue);font-size:15px;display:flex;align-items:center;gap:6px">
                      <span>📸</span> <span>Resident Initial Evidence Photos</span>
                      <span class="status blue" style="font-size:11px;padding:2px 8px"><?= count($initialEvidence) ?></span>
                    </h4>

                    <div style="display:flex;gap:12px;flex-wrap:wrap">
                      <?php foreach ($initialEvidence as $att): ?>
                        <div style="border:1px solid var(--line);border-radius:10px;padding:8px;max-width:220px;background:var(--white)">
                          <small class="muted" style="display:block;margin-bottom:4px;font-weight:700">📷 Initial Evidence</small>
                          <img src="<?= h($att['file_path']) ?>" alt="Initial Evidence" style="width:100%;height:140px;object-fit:cover;border-radius:8px;cursor:pointer;background:#0f172a" onclick="openLightbox('<?= h($att['file_path']) ?>')" title="Click to view full photo">
                        </div>
                      <?php endforeach; ?>
                      <?php if (!$initialEvidence): ?>
                        <p class="muted small" style="margin:0">No initial evidence photos attached by resident.</p>
                      <?php endif; ?>
                    </div>
                  </div>

                  <!-- SECTION 2: RESPONSE PERSONNEL PROOF OF RESOLUTION PHOTOS -->
                  <div style="margin-bottom:22px;background:rgba(22, 163, 74, 0.04);border:1px solid rgba(22, 163, 74, 0.2);border-radius:12px;padding:16px">
                    <h4 style="margin:0 0 10px;color:#16a34a;font-size:15px;display:flex;align-items:center;gap:6px">
                      <span>✅</span> <span>Response Personnel Proof of Resolution Photos</span>
                      <span class="status green" style="font-size:11px;padding:2px 8px"><?= count($proofOfResolution) ?></span>
                    </h4>

                    <div style="display:flex;gap:12px;flex-wrap:wrap">
                      <?php foreach ($proofOfResolution as $proof): ?>
                        <div style="border:2px solid #16a34a;border-radius:10px;padding:8px;max-width:220px;background:var(--white)">
                          <small style="display:block;margin-bottom:4px;font-weight:700;color:#16a34a">✅ Proof of Resolution</small>
                          <img src="<?= h($proof['file_path']) ?>" alt="Proof of Resolution" style="width:100%;height:140px;object-fit:cover;border-radius:8px;cursor:pointer;background:#0f172a" onclick="openLightbox('<?= h($proof['file_path']) ?>')" title="Click to view full proof photo">
                        </div>
                      <?php endforeach; ?>
                      <?php if (!$proofOfResolution): ?>
                        <p class="muted small" style="margin:0">⏳ No after-action proof of resolution photos uploaded yet by Response Personnel.</p>
                      <?php endif; ?>
                    </div>
                  </div>

                  <?php if (!empty($r['rejection_reason'])): ?>
                    <div style="background:#fee2e2;border-left:4px solid #b91c1c;padding:16px;border-radius:10px;margin-bottom:20px;color:#7f1d1d">
                      <h4 style="margin:0 0 6px;color:#b91c1c;display:flex;align-items:center;gap:6px">
                        <span>❌ Report Rejected by Staff</span>
                      </h4>
                      <p style="margin:0;font-size:14px;white-space:normal;line-height:1.5">
                        <b>Reason:</b> <?= nl2br(h($r['rejection_reason'])) ?>
                      </p>
                    </div>
                  <?php endif; ?>

                  <h3>Issue Information</h3>
                  <table style="margin-bottom:20px">
                    <tr><td style="width:150px"><b>Category</b></td><td><?= h($r['category']) ?></td></tr>
                    <tr><td><b>Location</b></td><td><?= h($r['location']) ?></td></tr>
                    <tr><td><b>Description</b></td><td style="white-space:normal"><?= nl2br(h($r['description'])) ?></td></tr>
                    <?php if ($r['urgency_notes']): ?>
                      <tr><td><b>Official Urgency Note</b></td><td style="white-space:normal;color:#b45309"><b><?= h($r['urgency_notes']) ?></b></td></tr>
                    <?php endif; ?>
                    <?php if (!empty($r['rejection_reason'])): ?>
                      <tr><td><b>Rejection Reason</b></td><td style="white-space:normal;color:#b91c1c"><b><?= nl2br(h($r['rejection_reason'])) ?></b></td></tr>
                    <?php endif; ?>
                  </table>

                  <?php if ($r['latitude'] && $r['longitude']): ?>
                    <h3>Map Location</h3>
                    <div id="detailMap"></div>
                    <script>
                      document.addEventListener('DOMContentLoaded', function() {
                        initDetailMap(<?= $r['latitude'] ?>, <?= $r['longitude'] ?>, "<?= h($r['title']) ?>");
                      });
                    </script>
                  <?php endif; ?>

                  <!-- Report Follow-up Messages & Stakeholder Thread -->
                  <div style="margin-top:24px;border-top:1px solid var(--line);padding-top:20px">
                    <h3 style="display:flex;align-items:center;gap:8px;margin-bottom:6px">
                      <span>💬 Follow-up Messages & Conversation Thread</span>
                      <span class="status blue" style="font-size:12px;padding:2px 8px"><?= count($reportMessages) ?></span>
                    </h3>
                    <p class="muted small" style="margin-bottom:16px">Post follow-up inquiries, updates, or comments regarding this report. All messages are visible to the resident reporter and assigned barangay stakeholders.</p>

                    <!-- Messages Feed -->
                    <div style="display:flex;flex-direction:column;gap:12px;margin-bottom:20px;max-height:420px;overflow-y:auto;padding-right:4px">
                      <?php foreach ($reportMessages as $msg):
                        $isMe = (strtolower($msg['sender_email']) === strtolower($u['email']));
                        $canEditDelete = $isMe || is_admin($u);
                        $roleClass = match($msg['sender_role']) {
                          'Barangay Resident' => 'blue',
                          'Barangay Staff' => 'purple',
                          'Barangay Official' => 'amber',
                          'Response Personnel' => 'red',
                          default => 'navy'
                        };
                      ?>
                        <div style="background:<?= $isMe ? 'var(--blue-light)' : 'var(--white)' ?>;border:1px solid <?= $isMe ? 'var(--blue)' : 'var(--line)' ?>;border-radius:12px;padding:14px">
                          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px">
                            <div style="display:flex;align-items:center;gap:8px">
                              <div style="width:28px;height:28px;border-radius:50%;background:<?= $isMe ? 'var(--blue)' : '#64748b' ?>;color:#fff;font-size:11px;font-weight:bold;display:grid;place-items:center">
                                <?= h(strtoupper(substr($msg['sender_name'], 0, 2))) ?>
                              </div>
                              <b style="color:var(--ink)"><?= h($msg['sender_name']) ?></b>
                              <span class="status <?= $roleClass ?>" style="font-size:10px;padding:2px 7px"><?= h($msg['sender_role']) ?></span>
                            </div>
                            <div style="display:flex;align-items:center;gap:10px">
                              <small class="muted"><?= h(date('M j, Y g:i A', strtotime($msg['created_at']))) ?></small>
                              <?php if ($canEditDelete): ?>
                                <div style="display:flex;gap:4px">
                                  <button type="button" class="btn tiny secondary" style="padding:2px 8px;font-size:11px"
                                    onclick="openEditMessageModal(<?= (int)$msg['message_id'] ?>, <?= (int)$r['report_id'] ?>, '<?= h(addslashes($msg['message'])) ?>')">
                                    ✏️ Edit
                                  </button>
                                  <form method="post" style="display:inline-block" onsubmit="return showActionConfirmModal(this, { title: 'Delete Message', message: 'Are you sure you want to delete this follow-up message?', confirmBtnText: '🗑 Delete Message', confirmBtnClass: 'btn danger full', icon: '🗑' })">
                                    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                                    <input type="hidden" name="action" value="delete_report_message">
                                    <input type="hidden" name="message_id" value="<?= (int)$msg['message_id'] ?>">
                                    <input type="hidden" name="report_id" value="<?= (int)$r['report_id'] ?>">
                                    <button class="btn tiny danger" style="padding:2px 8px;font-size:11px">🗑 Delete</button>
                                  </form>
                                </div>
                              <?php endif; ?>
                            </div>
                          </div>
                          <div style="font-size:13px;line-height:1.6;white-space:pre-wrap;color:var(--ink);padding-left:36px"><?= h($msg['message']) ?></div>
                        </div>
                      <?php endforeach; ?>
                      <?php if (!$reportMessages): ?>
                        <div style="text-align:center;padding:20px;background:var(--bg);border-radius:10px;border:1px dashed var(--line)">
                          <span style="font-size:24px;display:block;margin-bottom:4px">💬</span>
                          <span class="muted small">No follow-up messages posted yet. Use the form below to post an update or question.</span>
                        </div>
                      <?php endif; ?>
                    </div>

                    <!-- Post Message Form -->
                    <form method="post" class="form-stack" onsubmit="return showActionConfirmModal(this, { title: 'Post Message', message: 'Post this follow-up message to the report thread? All assigned stakeholders will be notified.', confirmBtnText: '💬 Send Message', icon: '💬' })">
                      <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                      <input type="hidden" name="action" value="post_report_message">
                      <input type="hidden" name="report_id" value="<?= $r['report_id'] ?>">

                      <label style="margin:0">
                        <textarea name="message" rows="3" required placeholder="Write a follow-up message, question, or status update..." style="width:100%;padding:10px 14px;border-radius:10px;border:1px solid var(--line);font-size:13px;background:var(--white);color:var(--ink)"></textarea>
                      </label>

                      <div style="display:flex;justify-content:flex-end;margin-top:10px">
                        <button type="submit" class="btn primary" style="display:inline-flex;align-items:center;gap:6px">
                          <span>💬</span> Send Follow-up Message
                        </button>
                      </div>
                    </form>
                  </div>
                </div>

                <div>
                  <div class="panel" style="padding:22px;margin-bottom:20px">
                    <h3>Stakeholders & Workflow</h3>
                    <p><b>Resident Reporter:</b> <?= h($r['resident_name']) ?></p>
                    <p><b>Status:</b> <span class="status <?= status_class($r['status']) ?>"><?= h($r['status']) ?></span></p>
                    <?php if ($r['status'] === 'Rejected'): ?>
                      <p><b>Staff Review:</b> <span style="color:#b91c1c;font-weight:bold">Rejected</span> <?= !empty($r['staff_name']) && $r['staff_name'] !== 'N/A' ? 'by ' . h($r['staff_name']) : '' ?></p>
                    <?php else: ?>
                      <p><b>Verified By:</b> <?= $r['is_verified'] ? h($r['verifier_name']) . ' on ' . h($r['verified_at']) : '⏳ Pending Review' ?></p>
                    <?php endif; ?>
                    <p><b>Barangay Official:</b> <?= h($r['official_name']) ?></p>
                    <p><b>Assigned Personnel:</b> <?= h($r['personnel_name']) ?></p>
                  </div>

                  <!-- Role Specific Actions -->
                  <?php if (($u['role'] === 'Barangay Staff' || is_admin($u)) && !$r['is_verified'] && $r['status'] !== 'Rejected'): ?>
                    <div class="panel" style="padding:22px;margin-bottom:20px;border-left:4px solid #2563eb">
                      <h3 style="margin-top:0">Staff Action: Verify or Reject Report</h3>
                      <p class="muted small" style="margin-bottom:14px">Review the submitted report details. You can verify it to forward to Barangay Officials, or reject it with a reason sent to the resident.</p>

                      <div style="display:flex;gap:10px;flex-wrap:wrap">
                        <form method="post" style="flex:1;margin:0" onsubmit="return showActionConfirmModal(this, { title: 'Verify Report', message: 'Are you sure you want to verify and approve this report for Official prioritization and assignment?', confirmBtnText: '✅ Verify Report', icon: '✅' })">
                          <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                          <input type="hidden" name="action" value="verify_report">
                          <input type="hidden" name="report_id" value="<?= $r['report_id'] ?>">
                          <button class="btn primary full" type="submit">✅ Verify Report</button>
                        </form>
                        <button class="btn danger full" type="button" style="flex:1" onclick="document.getElementById('rejectModal').style.display='flex'">❌ Reject Report</button>
                      </div>
                    </div>
                  <?php elseif (($u['role'] === 'Barangay Staff' || is_admin($u)) && $r['is_verified'] && $r['status'] !== 'Rejected'): ?>
                    <div class="panel" style="padding:22px;margin-bottom:20px;border-left:4px solid #16a34a">
                      <h3 style="margin-top:0">Staff Action: Verification Status</h3>
                      <p class="muted small" style="margin-bottom:14px">This report is currently <b>Verified</b>. If verified by mistake, you can cancel/revert verification or reject the report.</p>

                      <div style="display:flex;gap:10px;flex-wrap:wrap">
                        <form method="post" style="flex:1;margin:0" onsubmit="return showActionConfirmModal(this, { title: 'Cancel Verification', message: 'Are you sure you want to cancel verification for this report? It will return to the Pending verification queue.', confirmBtnText: '↩️ Cancel Verification', confirmBtnClass: 'btn secondary full', icon: '↩️' })">
                          <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                          <input type="hidden" name="action" value="unverify_report">
                          <input type="hidden" name="report_id" value="<?= $r['report_id'] ?>">
                          <button class="btn secondary full" type="submit">↩️ Cancel / Undo Verification</button>
                        </form>
                        <button class="btn danger full" type="button" style="flex:1" onclick="document.getElementById('rejectModal').style.display='flex'">❌ Reject Report</button>
                      </div>
                    </div>
                  <?php endif; ?>

                  <?php if (($u['role'] === 'Barangay Official' || is_admin($u)) && $r['is_verified']): ?>
                    <div class="panel" style="padding:22px;margin-bottom:20px;border-left:4px solid #b45309">
                      <h3>Official Action: Prioritize & Assign</h3>
                      <form method="post" class="form-stack" onsubmit="return showActionConfirmModal(this, { title: 'Assign Report Task', message: 'Are you sure you want to prioritize and assign this report task to the selected Response Personnel?', confirmBtnText: 'Assign Task →', icon: '📌' })">
                        <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                        <input type="hidden" name="action" value="assign_report">
                        <input type="hidden" name="report_id" value="<?= $r['report_id'] ?>">

                        <label>Response Personnel *
                          <select name="personnel_id" required style="width:100%;padding:10px 14px;border-radius:10px;border:1px solid var(--line);background:var(--white);color:var(--ink);font-weight:600">
                            <option value="">Select Personnel (Assigned Specialization)</option>
                            <?php foreach ($responders as $resp): ?>
                              <option value="<?= $resp['personnel_id'] ?>" <?= (int)($r['personnel_id'] ?? 0) === (int)$resp['personnel_id'] ? 'selected' : '' ?>>
                                <?= h($resp['label']) ?>
                              </option>
                            <?php endforeach; ?>
                          </select>
                        </label>

                        <label>Priority Level *
                          <select name="priority">
                            <option value="Normal" <?= $r['priority'] === 'Normal' ? 'selected' : '' ?>>Normal</option>
                            <option value="Medium" <?= $r['priority'] === 'Medium' ? 'selected' : '' ?>>Medium</option>
                            <option value="High" <?= $r['priority'] === 'High' ? 'selected' : '' ?>>High Urgency</option>
                          </select>
                        </label>

                        <button class="btn primary full" type="submit">Assign Task →</button>
                      </form>
                    </div>
                  <?php endif; ?>

                  <?php if (($u['role'] === 'Response Personnel' || is_admin($u))): ?>
                    <div class="panel" style="padding:22px;border-left:4px solid #15803d">
                      <h3>Response Personnel Action: Update Status</h3>
                      <form method="post" enctype="multipart/form-data" class="form-stack" onsubmit="return showActionConfirmModal(this, { title: 'Update Report Status', message: 'Are you sure you want to update the status of this report with the attached evidence?', confirmBtnText: 'Submit Update →', icon: '📷' })">
                        <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                        <input type="hidden" name="action" value="resolve_report">
                        <input type="hidden" name="report_id" value="<?= $r['report_id'] ?>">
                        <input type="hidden" name="webcam_photos" id="webcamPhotosInput" value="">

                        <label>Report Status
                          <select name="status" style="width:100%;padding:10px 14px;border-radius:10px;border:1px solid var(--line);background:var(--white);color:var(--ink);font-weight:600">
                            <option value="In Progress" <?= $r['status'] === 'In Progress' ? 'selected' : '' ?>>In Progress</option>
                            <option value="Resolved" <?= $r['status'] === 'Resolved' ? 'selected' : '' ?>>Resolved</option>
                          </select>
                        </label>

                        <label>Upload Proof of Resolution Photos (Multiple Selection & Live Camera Allowed)
                          <div style="display:flex;gap:10px;margin-top:4px;flex-wrap:wrap">
                            <label class="btn secondary tiny" style="cursor:pointer;margin:0;display:inline-flex;align-items:center;gap:6px">
                              <span>📁</span> Choose Files
                              <input type="file" name="proofs[]" multiple accept="image/*" style="position:absolute;opacity:0;width:1px;height:1px" onchange="handleMultipleFilePreview(this)">
                            </label>
                            <button type="button" class="btn secondary tiny" onclick="openCameraModal()" style="display:inline-flex;align-items:center;gap:6px">
                              <span>📷</span> Snap Live Camera Photo
                            </button>
                          </div>
                        </label>

                        <!-- Live Photo Previews Grid Container -->
                        <div id="imagePreviewContainer" style="display:none;margin-top:10px">
                          <p class="small text-success" style="font-weight:700;margin-bottom:6px;color:#15803d">📷 Proof Photos Selected:</p>
                          <div id="imagePreviewGrid" style="display:flex;gap:8px;flex-wrap:wrap"></div>
                        </div>

                        <button class="btn primary full" type="submit" style="margin-top:10px">Submit Update</button>
                      </form>
                    </div>
                  <?php endif; ?>
                </div>
              </div>
            <?php endif; ?>

          <?php else: ?>
            <div class="page-heading">
              <div>
                <p class="eyebrow">REPORTS MANAGEMENT</p>
                <h1>All Submitted Reports</h1>
              </div>
              <?php if ($u['role'] === 'Barangay Resident'): ?>
                <a class="btn primary" href="?page=report">＋ New Report</a>
              <?php endif; ?>
            </div>

            <?php [$reportListScope, $reportListParams] = report_scope($u, 'r.'); ?>
            <?php $list = rows($pdo, "SELECT r.*, COALESCE(res.full_name, \"Anonymous\") reporter FROM reports r LEFT JOIN Barangay_resident res ON res.resident_id=r.resident_id WHERE $reportListScope ORDER BY FIELD(r.priority, 'High', 'Medium', 'Normal') ASC, r.created_at DESC, r.report_id DESC", $reportListParams); ?>

            <!-- Live Search Bar & Priority/Category Filter Control Box -->
            <div style="display:flex;gap:12px;margin-bottom:16px;flex-wrap:wrap;align-items:center;justify-content:space-between">
              <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;flex:1;min-width:280px">
                <!-- Search Input Box -->
                <div style="position:relative;flex:1;min-width:220px">
                  <input type="text" id="incidentsSearchInput" onkeyup="filterIncidentsTable()" oninput="ajaxSearchReports(this.value)" placeholder="🔍 Search by report title, code, location, or description..." style="width:100%;padding:10px 14px;border-radius:10px;border:1px solid var(--line);background:var(--white);color:var(--ink);font-size:13px">
                  <!-- AJAX Search Dropdown -->
                  <div id="ajaxSearchResults" style="display:none;position:absolute;top:100%;left:0;right:0;z-index:99;background:var(--white);border:1px solid var(--line);border-radius:10px;box-shadow:var(--shadow);margin-top:4px;max-height:260px;overflow-y:auto"></div>
                </div>

                <!-- Priority Filter Dropdown -->
                <select id="priorityFilterSelect" onchange="filterIncidentsTable()" style="padding:10px 14px;border-radius:10px;border:1px solid var(--line);background:var(--white);color:var(--ink);font-size:13px;font-weight:600">
                  <option value="ALL">All Priority Levels</option>
                  <option value="High">🚨 High Urgency First</option>
                  <option value="Medium">⚡ Medium Priority</option>
                  <option value="Normal">🔹 Normal Priority</option>
                </select>

                <!-- Category Filter Dropdown -->
                <?php $filterCategories = get_all_categories($pdo); ?>
                <select id="categoryFilterSelect" onchange="filterIncidentsTable()" style="padding:10px 14px;border-radius:10px;border:1px solid var(--line);background:var(--white);color:var(--ink);font-size:13px;font-weight:600">
                  <option value="ALL">All Categories</option>
                  <?php foreach ($filterCategories as $fCat): ?>
                    <option value="<?= h($fCat['name']) ?>"><?= h($fCat['icon'] ?? '📌') ?> <?= h($fCat['name']) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>

            <section class="panel">
              <div class="table-wrap">
                <table id="reportsTable">
                  <thead>
                    <tr>
                      <th>Title & Location</th>
                      <th>Category</th>
                      <th>Submitted Date & Time</th>
                      <th>Verification</th>
                      <th>Priority</th>
                      <th>Status</th>
                      <th>Action</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($list as $r): ?>
                      <tr data-priority="<?= h($r['priority']) ?>" data-category="<?= h($r['category']) ?>">
                        <td style="min-width:240px;max-width:300px;width:300px;word-break:break-word;overflow-wrap:anywhere">
                          <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:4px">
                            <b>#<?= h($r['report_code'] ?: ('RH-' . strtoupper(dechex($r['report_id'])))) ?> · <?= h($r['title']) ?></b>
                            <span class="status blue" style="font-size:10px;padding:2px 6px"><?= h($r['category']) ?></span>
                            <span class="priority <?= strtolower($r['priority']) ?>" style="font-size:10px;padding:2px 7px;font-weight:700"><?= h($r['priority']) ?></span>
                          </div>
                          <small style="display:block;margin-bottom:4px">📍 <?= h($r['location']) ?></small>

                          <!-- Description Box -->
                          <div style="margin-top:5px;font-size:12px;color:var(--ink);background:rgba(255,255,255,0.04);border-left:3px solid var(--blue);padding:6px 10px;border-radius:6px;word-break:break-word;overflow-wrap:anywhere;word-wrap:break-word;overflow:hidden;max-width:280px;box-sizing:border-box;line-height:1.4">
                            📝 <?= h($r['description']) ?>
                          </div>

                          <!-- Attached Photos Thumbnails -->
                          <?php
                            $photos = get_report_photos((int)$r['report_id'], $r, $attachmentsByReport);
                          ?>
                          <?php if ($photos): ?>
                            <div style="display:flex;gap:6px;margin-top:6px;align-items:center;flex-wrap:wrap">
                              <span style="font-size:11px;font-weight:700" class="muted">📷 Photos:</span>
                              <?php foreach (array_slice($photos, 0, 3) as $photo): ?>
                                <img src="<?= h($photo['path']) ?>" alt="Evidence" style="width:40px;height:40px;object-fit:cover;border-radius:6px;border:1px solid var(--line);cursor:pointer;background:#0f172a" onclick="openLightbox('<?= h($photo['path']) ?>')" title="Click to enlarge photo">
                              <?php endforeach; ?>
                            </div>
                          <?php endif; ?>
                        </td>
                        <td><?= h($r['category']) ?></td>
                        <td>
                          <b style="color:var(--ink)"><?= h(date('M j, Y', strtotime($r['created_at']))) ?></b>
                          <small class="muted" style="display:block;font-size:11px;margin-top:2px"><?= h(date('g:i A', strtotime($r['created_at']))) ?></small>
                        </td>
                        <td><?= $r['is_verified'] ? '<span class="status green">✅ Verified</span>' : '<span class="status amber">⏳ Pending</span>' ?></td>
                        <td><span class="priority <?= strtolower($r['priority']) ?>"><?= h($r['priority']) ?></span></td>
                        <td><span class="status <?= status_class($r['status']) ?>"><?= h($r['status']) ?></span></td>
                        <td>
                          <a class="btn tiny primary" href="?page=reports&detail=<?= $r['report_id'] ?>">View</a>
                          <?php if (is_staff($u) || is_admin($u)): ?>
                            <form method="post" onsubmit="return showActionConfirmModal(this, { title: 'Delete Report', message: 'Are you sure you want to permanently delete this report? This action cannot be undone.', confirmBtnText: '🗑 Delete Report', confirmBtnClass: 'btn danger full', icon: '🗑' })" style="display:inline-block">
                              <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                              <input type="hidden" name="action" value="delete_report">
                              <input type="hidden" name="report_id" value="<?= $r['report_id'] ?>">
                              <button class="btn tiny danger">Delete</button>
                            </form>
                          <?php endif; ?>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            </section>
          <?php endif; ?>

        <?php elseif ($page === 'analytics'): ?>
          <!-- REPORT ANALYTICS & MAP SCREEN -->
          <div class="page-heading">
            <div>
              <p class="eyebrow">COMMUNITY ANALYTICS & GEOGRAPHIC MAP</p>
              <h1>Map & Community Analytics</h1>
            </div>
          </div>

          <div class="stats-grid">
            <div class="stat-card"><div class="stat-top"><span>Total Reports</span><span class="stat-icon blue">▤</span></div><strong><?= $stats['total'] ?></strong></div>
            <div class="stat-card"><div class="stat-top"><span>Pending Verification</span><span class="stat-icon amber">◷</span></div><strong><?= $stats['pending'] ?></strong></div>
            <div class="stat-card"><div class="stat-top"><span>In Progress Operations</span><span class="stat-icon navy">⚡</span></div><strong><?= $stats['progress'] ?></strong></div>
            <div class="stat-card"><div class="stat-top"><span>Resolved Issues</span><span class="stat-icon green">✓</span></div><strong><?= $stats['resolved'] ?></strong></div>
          </div>

          <!-- Barangay Ganayon Interactive Map Panel -->
          <?php [$mapScope, $mapParams] = report_scope($u); ?>
          <?php $mapReports = rows($pdo, "SELECT report_id AS id, title, category, location, latitude, longitude, status FROM reports WHERE latitude IS NOT NULL AND longitude IS NOT NULL AND $mapScope", $mapParams); ?>
          <section class="panel" style="margin-bottom:24px;padding:22px">
            <div class="panel-heading" style="padding:0 0 15px 0;border-bottom:none;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
              <div>
                <p class="eyebrow" style="margin:0">BARANGAY GANAYON, LIANGA INTERACTIVE GEOGRAPHIC MAP</p>
                <h3 style="margin:2px 0 0">📍 Barangay Ganayon Incident & Hazard Map</h3>
              </div>
              <span class="status blue" style="font-size:11px;padding:4px 12px"><?= count($mapReports) ?> Pinned Incidents</span>
            </div>
            <div id="analyticsMap" style="width:100%;height:420px;border-radius:12px;border:1px solid var(--line);overflow:hidden"></div>
            <script>
              document.addEventListener('DOMContentLoaded', function() {
                if (typeof initDashboardMap === 'function') {
                  initDashboardMap(<?= json_encode($mapReports) ?>, 'analyticsMap');
                }
              });
            </script>
          </section>

          <!-- Reports by Category Breakdown & Status Insights -->
          <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(340px, 1fr));gap:20px;margin-bottom:24px">
            <?php $catStats = rows($pdo, 'SELECT category, COUNT(*) count FROM reports WHERE status != "Rejected" GROUP BY category ORDER BY count DESC'); ?>
            <section class="panel" style="padding:22px">
              <h3 style="margin-top:0">📊 Reports by Category Breakdown</h3>
              <?php foreach ($catStats as $cs): $pct = $stats['total'] > 0 ? round(($cs['count'] / $stats['total']) * 100) : 0; ?>
                <div style="margin-top:16px">
                  <div style="display:flex;justify-content:space-between;font-size:13px">
                    <b><?= h($cs['category']) ?></b>
                    <span style="font-weight:700;color:var(--blue)"><?= $cs['count'] ?> (<?= $pct ?>%)</span>
                  </div>
                  <div class="analytics-bar" style="height:10px;border-radius:6px;background:rgba(255,255,255,0.06);margin-top:6px;overflow:hidden">
                    <div class="analytics-fill" style="width:<?= $pct ?>%;height:100%;background:var(--blue);border-radius:6px"></div>
                  </div>
                </div>
              <?php endforeach; ?>
            </section>

            <!-- Status Distribution Summary -->
            <section class="panel" style="padding:22px">
              <h3 style="margin-top:0">📈 Status Resolution Overview</h3>
              <div style="display:flex;flex-direction:column;gap:14px;margin-top:16px">
                <?php
                  $resolvedPct = $stats['total'] > 0 ? round(($stats['resolved'] / $stats['total']) * 100) : 0;
                  $progressPct = $stats['total'] > 0 ? round(($stats['progress'] / $stats['total']) * 100) : 0;
                  $pendingPct = $stats['total'] > 0 ? round(($stats['pending'] / $stats['total']) * 100) : 0;
                ?>
                <div>
                  <div style="display:flex;justify-content:space-between;font-size:13px">
                    <b style="color:#16a34a">✅ Resolved Issues</b>
                    <b><?= $stats['resolved'] ?> (<?= $resolvedPct ?>%)</b>
                  </div>
                  <div style="height:10px;border-radius:6px;background:rgba(255,255,255,0.06);margin-top:6px;overflow:hidden">
                    <div style="width:<?= $resolvedPct ?>%;height:100%;background:#16a34a;border-radius:6px"></div>
                  </div>
                </div>

                <div>
                  <div style="display:flex;justify-content:space-between;font-size:13px">
                    <b style="color:var(--blue)">⚡ In Progress</b>
                    <b><?= $stats['progress'] ?> (<?= $progressPct ?>%)</b>
                  </div>
                  <div style="height:10px;border-radius:6px;background:rgba(255,255,255,0.06);margin-top:6px;overflow:hidden">
                    <div style="width:<?= $progressPct ?>%;height:100%;background:var(--blue);border-radius:6px"></div>
                  </div>
                </div>

                <div>
                  <div style="display:flex;justify-content:space-between;font-size:13px">
                    <b style="color:#b45309">⏳ Pending Verification</b>
                    <b><?= $stats['pending'] ?> (<?= $pendingPct ?>%)</b>
                  </div>
                  <div style="height:10px;border-radius:6px;background:rgba(255,255,255,0.06);margin-top:6px;overflow:hidden">
                    <div style="width:<?= $pendingPct ?>%;height:100%;background:#b45309;border-radius:6px"></div>
                  </div>
                </div>
              </div>
            </section>
          </div>

        <?php elseif ($page === 'settings'): ?>
          <!-- SYSTEM & APP SETTINGS SCREEN -->
          <div class="page-heading">
            <div>
              <p class="eyebrow">PREFERENCES</p>
              <h1>System & App Settings</h1>
            </div>
          </div>

          <?php
            $appSettings = $_SESSION['app_settings'] ?? [
              'theme' => 'dark',
              'language' => 'English',
              'map_view' => 'Barangay Satellite Map View'
            ];
          ?>

          <div class="form-panel">
            <form method="post" class="form-stack" onsubmit="return showActionConfirmModal(this, { title: 'Save System Settings', message: 'Save system preferences and theme configuration?', confirmBtnText: '⚙️ Save Settings →', icon: '⚙️' })">
              <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
              <input type="hidden" name="action" value="save_settings">

              <label>System Name
                <input value="ResolveHub Community Portal" disabled>
              </label>

              <label>Theme Preference
                <select name="theme" id="themeSelector" onchange="applyTheme(this.value)" style="width:100%;padding:10px 14px;border-radius:10px;border:1px solid var(--line);background:var(--white);color:var(--ink);font-weight:600">
                  <option value="dark" <?= ($appSettings['theme'] ?? '') === 'dark' ? 'selected' : '' ?>>🌙 Dark Theme (Default)</option>
                  <option value="light" <?= ($appSettings['theme'] ?? '') === 'light' ? 'selected' : '' ?>>☀️ Light Theme</option>
                  <option value="system" <?= ($appSettings['theme'] ?? '') === 'system' ? 'selected' : '' ?>>💻 System Default</option>
                </select>
              </label>

              <label>App Language
                <select name="language" style="width:100%;padding:10px 14px;border-radius:10px;border:1px solid var(--line);background:var(--white);color:var(--ink);font-weight:600">
                  <option value="English" <?= ($appSettings['language'] ?? '') === 'English' ? 'selected' : '' ?>>English</option>
                  <option value="Filipino / Tagalog" <?= ($appSettings['language'] ?? '') === 'Filipino / Tagalog' ? 'selected' : '' ?>>Filipino / Tagalog</option>
                  <option value="Cebuano / Bisaya" <?= ($appSettings['language'] ?? '') === 'Cebuano / Bisaya' ? 'selected' : '' ?>>Cebuano / Bisaya</option>
                </select>
              </label>

              <label>Map Default View
                <select name="map_view" style="width:100%;padding:10px 14px;border-radius:10px;border:1px solid var(--line);background:var(--white);color:var(--ink);font-weight:600">
                  <option value="Barangay Satellite Map View" <?= ($appSettings['map_view'] ?? '') === 'Barangay Satellite Map View' ? 'selected' : '' ?>>🛰 Barangay 3D Satellite Map View</option>
                  <option value="2D Street Map View" <?= ($appSettings['map_view'] ?? '') === '2D Street Map View' ? 'selected' : '' ?>>🗺 2D Street Map View</option>
                </select>
              </label>

              <button class="btn primary" type="submit">⚙️ Save System Settings</button>
            </form>
          </div>

        <?php elseif ($page === 'categories' && is_admin($u)): ?>
          <div class="page-heading">
            <div>
              <p class="eyebrow">ADMINISTRATION</p>
              <h1>Issue Category Management</h1>
            </div>
            <button class="btn primary" onclick="document.getElementById('addCategoryFormContainer').scrollIntoView({behavior:'smooth'})">＋ Add New Category</button>
          </div>

          <!-- ISSUE CATEGORY MANAGEMENT PANEL (ADMIN) -->
          <?php $managedCategories = get_all_categories($pdo); ?>
          <section class="panel" style="padding:22px;margin-bottom:24px;border-left:4px solid var(--blue)">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;flex-wrap:wrap;gap:10px">
              <div>
                <h2 style="margin:0 0 4px">🏷️ Community Issue Categories</h2>
                <p class="muted small" style="margin:0">Manage issue categories for Barangay Ganayon. Adding, updating, or deleting categories dynamically updates all report forms, filter dropdowns, and personnel specializations.</p>
              </div>
            </div>

            <!-- Form to Add New Category -->
            <form id="addCategoryFormContainer" method="post" class="form-stack" style="margin-bottom:20px;background:var(--bg);padding:18px;border-radius:12px;border:1px solid var(--line)" onsubmit="return showActionConfirmModal(this, { title: 'Add Issue Category', message: 'Are you sure you want to add this new issue category?', confirmBtnText: '＋ Add Category', icon: '🏷️' })">
              <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
              <input type="hidden" name="action" value="create_category">

              <h4 style="margin:0 0 8px;color:var(--ink)">＋ Add New Issue Category</h4>
              <div style="display:grid;grid-template-columns:90px 1fr;gap:12px;align-items:end">
                <label>Emoji Icon
                  <input name="icon" maxlength="10" placeholder="📌" value="📌" style="text-align:center;font-size:18px">
                </label>
                <label>Category Name *
                  <input name="name" required maxlength="120" placeholder="e.g. Noise Pollution">
                </label>
              </div>
              <div style="display:flex;justify-content:flex-end;margin-top:10px">
                <button class="btn primary tiny" type="submit" style="padding:8px 18px">＋ Add Category Button</button>
              </div>
            </form>

            <!-- Active Categories Table with Edit & Delete Buttons -->
            <div class="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th>Icon & Category Name</th>
                    <th>Total Reports Count</th>
                    <th>Actions (Edit & Delete)</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($managedCategories as $mCat):
                    $cName = $mCat['name'];
                    $cIcon = $mCat['icon'] ?? '📌';
                    $usageCount = (int)$pdo->query("SELECT COUNT(*) FROM reports WHERE LOWER(category)=LOWER(" . $pdo->quote($cName) . ")")->fetchColumn();
                  ?>
                    <tr>
                      <td>
                        <div style="display:flex;align-items:center;gap:10px">
                          <span style="font-size:22px"><?= h($cIcon) ?></span>
                          <b style="font-size:14px;color:var(--ink)"><?= h($cName) ?></b>
                        </div>
                      </td>
                      <td>
                        <span class="status blue" style="font-size:11px;padding:3px 10px"><?= $usageCount ?> report(s)</span>
                      </td>
                      <td>
                        <div style="display:flex;gap:6px;align-items:center">
                          <button type="button" class="btn tiny secondary" style="padding:4px 10px"
                            onclick="openEditCategoryModal(<?= (int)$mCat['category_id'] ?>, '<?= h(addslashes($cName)) ?>', '<?= h(addslashes($cIcon)) ?>')">
                            ✏️ Edit Category
                          </button>
                          <?php if (strcasecmp($cName, 'Other') !== 0): ?>
                            <form method="post" style="display:inline-block" onsubmit="return showActionConfirmModal(this, { title: 'Delete Category', message: 'Are you sure you want to delete category \'<?= h(addslashes($cName)) ?>\'? Existing reports using this category will be set to \'Other\'.', confirmBtnText: '🗑 Delete Category', confirmBtnClass: 'btn danger full', icon: '🗑' })">
                              <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                              <input type="hidden" name="action" value="delete_category">
                              <input type="hidden" name="category_id" value="<?= (int)$mCat['category_id'] ?>">
                              <button class="btn tiny danger" style="padding:4px 10px">🗑 Delete</button>
                            </form>
                          <?php endif; ?>
                        </div>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </section>

        <?php elseif ($page === 'announcements'): ?>
          <div class="page-heading">
            <div>
              <p class="eyebrow">NOTICE BOARD</p>
              <h1>Barangay Announcements</h1>
            </div>
            <?php if (is_staff($u) || is_admin($u)): ?>
              <button class="btn primary" onclick="document.getElementById('annModal').style.display='flex'">＋ Create Announcement</button>
            <?php endif; ?>
          </div>

          <?php $anns = rows($pdo, 'SELECT a.*, s.full_name staff_name FROM Announcements a LEFT JOIN Barangay_staff s ON s.staff_id=a.staff_id ORDER BY a.created_at DESC'); ?>
          <div style="display:grid;gap:18px;max-width:900px">
            <?php foreach ($anns as $a): ?>
              <div class="panel" style="padding:22px">
                <div style="display:flex;justify-content:space-between;align-items:flex-start">
                  <div>
                    <span class="priority normal"><?= h($a['category']) ?></span>
                    <h3 style="margin:8px 0 4px"><?= h($a['title']) ?></h3>
                    <p class="muted small">Posted by <?= h($a['staff_name'] ?: 'Barangay Staff') ?> on <?= h(date('F j, Y g:i A', strtotime($a['created_at']))) ?></p>
                  </div>
                  <?php if (is_staff($u) || is_admin($u)): ?>
                    <form method="post" onsubmit="return showActionConfirmModal(this, { title: 'Delete Announcement', message: 'Are you sure you want to delete this community announcement permanently?', confirmBtnText: '🗑 Delete Announcement', confirmBtnClass: 'btn danger full', icon: '🗑' })">
                      <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                      <input type="hidden" name="action" value="delete_announcement">
                      <input type="hidden" name="announcement_id" value="<?= $a['announcement_id'] ?>">
                      <button class="btn tiny danger">🗑</button>
                    </form>
                  <?php endif; ?>
                </div>
                <p style="margin-top:14px;line-height:1.7"><?= nl2br(h($a['message'])) ?></p>
              </div>
            <?php endforeach; ?>
          </div>

          <!-- Announcement Modal -->
          <div id="annModal" class="lightbox-modal">
            <div class="lightbox-content">
              <span class="lightbox-close" onclick="document.getElementById('annModal').style.display='none'">&times;</span>
              <h3>Create Announcement</h3>
              <form method="post" class="form-stack" onsubmit="return showActionConfirmModal(this, { title: 'Publish Announcement', message: 'Are you sure you want to publish this announcement to the community notice board?', confirmBtnText: 'Publish Announcement →', icon: '📢' })">
                <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                <input type="hidden" name="action" value="create_announcement">
                <label>Title *<input name="title" required></label>
                <label>Category<select name="category"><option>General</option><option>Community Event</option><option>Health Mission</option><option>Emergency Advisory</option></select></label>
                <label>Message *<textarea name="message" rows="4" required></textarea></label>
                <button class="btn primary full" type="submit">Publish Announcement</button>
              </form>
            </div>
          </div>

        <?php elseif ($page === 'tasks'): ?>
          <div class="page-heading">
            <div>
              <p class="eyebrow">RESPONSE OPERATIONS</p>
              <h1>Assigned Tasks</h1>
            </div>
            <?php if (is_staff($u) || $u['role'] === 'Barangay Official' || is_admin($u)): ?>
              <button class="btn primary" onclick="document.getElementById('taskModal').style.display='flex'">＋ Assign Task</button>
            <?php endif; ?>
          </div>

          <?php
          $taskScope = $u['role'] === 'Response Personnel' ? 'WHERE t.personnel_id=?' : '';
          $taskParams = $u['role'] === 'Response Personnel' ? [$u['id']] : [];
          $tasks = rows($pdo, 'SELECT t.*, p.full_name personnel_name FROM task t LEFT JOIN Response_personnel p ON p.personnel_id=t.personnel_id ' . $taskScope . ' ORDER BY t.created_at DESC', $taskParams);
          $rawResponders = in_array($u['role'], ['Barangay Staff', 'Barangay Official', 'System Administrator'], true)
              ? rows($pdo, 'SELECT personnel_id, full_name, position FROM Response_personnel ORDER BY full_name ASC')
              : [];
          $responders = sort_and_format_responders($rawResponders);
          ?>

          <section class="panel">
            <div class="table-wrap">
              <table>
                <thead><tr><th>Task Description</th><th>Assigned Personnel</th><th>Due Date</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody>
                  <?php foreach ($tasks as $t): ?>
                    <tr>
                      <td style="white-space:normal"><b><?= h($t['task_description']) ?></b></td>
                      <td><?= h($t['personnel_name'] ?: 'Unassigned') ?></td>
                      <td><?= h($t['dae_date'] ?: 'N/A') ?></td>
                      <td><span class="status <?= status_class($t['status']) ?>"><?= h($t['status']) ?></span></td>
                      <td>
                        <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
                          <?php if ($u['role'] === 'Response Personnel'): ?>
                            <form method="post" class="inline-update" style="display:inline-block" onsubmit="return showActionConfirmModal(this, { title: 'Update Task Status', message: 'Are you sure you want to update this task status?', confirmBtnText: 'Update Status', icon: '📥' })">
                              <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                              <input type="hidden" name="action" value="update_task_status">
                              <input type="hidden" name="task_id" value="<?= $t['task_id'] ?>">
                              <select name="status" style="padding:6px 10px;border-radius:8px;border:1px solid var(--line);background:var(--white);color:var(--ink);font-size:12px;font-weight:600">
                                <option value="Pending" <?= $t['status'] === 'Pending' ? 'selected' : '' ?>>Pending</option>
                                <option value="In Progress" <?= $t['status'] === 'In Progress' ? 'selected' : '' ?>>In Progress</option>
                                <option value="Completed" <?= $t['status'] === 'Completed' ? 'selected' : '' ?>>Completed</option>
                              </select>
                              <button class="btn tiny primary">Save</button>
                            </form>
                          <?php endif; ?>

                          <?php if (preg_match('/report\s*#?(\d+)/i', $t['task_description'], $m)): ?>
                            <a class="btn tiny primary" href="?page=reports&detail=<?= $m[1] ?>">View Report →</a>
                          <?php endif; ?>

                          <?php if (is_admin($u)): ?>
                            <form method="post" style="display:inline-block" onsubmit="return showActionConfirmModal(this, { title: 'Delete Task', message: 'Are you sure you want to delete this task?', confirmBtnText: '🗑 Delete Task', confirmBtnClass: 'btn danger full', icon: '🗑' })">
                              <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                              <input type="hidden" name="action" value="delete_task">
                              <input type="hidden" name="task_id" value="<?= $t['task_id'] ?>">
                              <button class="btn tiny danger">🗑 Delete</button>
                            </form>
                          <?php endif; ?>
                        </div>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </section>

        <?php elseif ($page === 'locations'): ?>
          <div class="page-heading">
            <div>
              <p class="eyebrow">BARANGAY LANDMARKS</p>
              <h1>Key Locations</h1>
            </div>
          </div>

          <?php $locs = rows($pdo, 'SELECT * FROM location ORDER BY name ASC'); ?>
          <section class="panel locations-map-panel">
            <div class="panel-heading">
              <div>
                <p class="eyebrow">INTERACTIVE MAP</p>
                <h3>Barangay Landmarks</h3>
              </div>
              <span class="status blue"><?= count($locs) ?> Locations</span>
            </div>
            <div id="locationsMap"></div>
            <script>
              document.addEventListener('DOMContentLoaded', function() {
                if (typeof initLocationsMap === 'function') {
                  initLocationsMap(<?= json_encode($locs) ?>, 'locationsMap');
                }
              });
            </script>
          </section>

          <?php if (is_admin($u)): ?>
            <section class="panel">
              <div class="table-wrap">
                <table>
                  <thead><tr><th>Location Name</th><th>Type</th><th>Latitude</th><th>Longitude</th><th>Description</th><th>Actions</th></tr></thead>
                  <tbody>
                    <?php foreach ($locs as $l): ?>
                      <tr>
                        <td><b><?= h($l['name']) ?></b></td>
                        <td><span class="priority normal"><?= h($l['type']) ?></span></td>
                        <td><?= h($l['latitude']) ?></td>
                        <td><?= h($l['longitude']) ?></td>
                        <td><?= h($l['description']) ?></td>
                        <td>
                          <form method="post" style="display:inline-block" onsubmit="return showActionConfirmModal(this, { title: 'Delete Landmark', message: 'Are you sure you want to delete this landmark location from the map?', confirmBtnText: '🗑 Delete Location', confirmBtnClass: 'btn danger full', icon: '📍' })">
                            <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                            <input type="hidden" name="action" value="delete_location">
                            <input type="hidden" name="location_id" value="<?= $l['location_id'] ?>">
                            <button class="btn tiny danger">🗑 Delete</button>
                          </form>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            </section>
          <?php endif; ?>

        <?php elseif ($page === 'notifications'): ?>
          <?php $allUserNotifs = get_user_notifications($pdo, $u, 100); ?>
          <?php
            $unreadCount = 0;
            foreach ($allUserNotifs as $n) {
                if (!$n['is_read']) $unreadCount++;
            }
          ?>

          <div class="page-heading">
            <div>
              <p class="eyebrow">ACTIVITY NOTIFICATION CENTER</p>
              <h1>Notifications</h1>
            </div>
            <?php if ($unreadCount > 0): ?>
              <form method="post">
                <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                <input type="hidden" name="action" value="mark_read">
                <button class="btn secondary">✓ Mark All as Read (<?= $unreadCount ?>)</button>
              </form>
            <?php endif; ?>
          </div>

          <!-- Notification Filter Tabs -->
          <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-bottom:20px">
            <div class="status-tabs" style="margin-bottom:0;flex-wrap:wrap">
              <a href="javascript:void(0)" class="status-tab notif-tab active" data-filter="all" onclick="filterNotifications('all')">All Notifications (<?= count($allUserNotifs) ?>)</a>
              <a href="javascript:void(0)" class="status-tab notif-tab" data-filter="unread" onclick="filterNotifications('unread')">Unread (<?= $unreadCount ?>)</a>
              <a href="javascript:void(0)" class="status-tab notif-tab" data-filter="reports" onclick="filterNotifications('reports')">Reports</a>
            </div>
          </div>

          <!-- Modern Interactive Notification Feed -->
          <div class="notification-feed" style="display:flex;flex-direction:column;gap:10px;max-width:850px">
            <?php foreach ($allUserNotifs as $n):
              $isUnread = !$n['is_read'];
              $targetLink = get_notification_link($n);
              $iconMeta = get_notification_icon_data($n['type'], $n['message']);
              $clickUrl = '?action=read_and_go&id=' . $n['notification_id'] . '&target=' . urlencode($targetLink);
              $relTime = get_relative_time($n['created_at']);
              $formattedDate = date('M j, Y • g:i A', strtotime($n['created_at']));

              // Filter Category slug
              $filterCat = 'reports';
              if (str_contains($n['type'], 'Task')) $filterCat = 'tasks';
              elseif (str_contains($n['type'], 'Announcement')) $filterCat = 'announcements';
            ?>
              <a href="<?= $clickUrl ?>" class="modern-notif-card <?= $isUnread ? 'unread-card' : '' ?>" data-unread="<?= $isUnread ? '1' : '0' ?>" data-cat="<?= $filterCat ?>" style="text-decoration:none;display:flex;align-items:flex-start;gap:14px;padding:16px 18px;border-radius:14px;background:<?= $isUnread ? 'var(--blue-light)' : 'var(--white)' ?>;border:1px solid <?= $isUnread ? '#bfdbfe' : 'var(--line)' ?>;<?= $isUnread ? 'border-left:5px solid var(--blue);' : '' ?>box-shadow:var(--shadow);transition:0.18s ease;position:relative;color:var(--ink)">

                <!-- Left Icon Badge -->
                <div style="width:42px;height:42px;border-radius:50%;background:<?= $iconMeta['bg'] ?>;color:<?= $iconMeta['color'] ?>;border:1px solid <?= $iconMeta['border'] ?>;display:grid;place-items:center;font-size:18px;flex-shrink:0;box-shadow:0 2px 6px rgba(0,0,0,0.04)">
                  <?= $iconMeta['icon'] ?>
                </div>

                <!-- Notification Body -->
                <div style="flex:1;min-width:0">
                  <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:4px">
                    <span style="font-weight:700;font-size:14px;color:var(--ink)"><?= h($n['type']) ?></span>
                    <div style="display:flex;align-items:center;gap:8px">
                      <small class="muted" style="font-size:11px;font-weight:600"><?= h($relTime) ?></small>
                      <?php if ($isUnread): ?>
                        <span title="Unread notification" style="width:9px;height:9px;border-radius:50%;background:var(--blue);display:inline-block"></span>
                      <?php endif; ?>
                    </div>
                  </div>

                  <p style="margin:0 0 6px;font-size:13px;color:#334155;line-height:1.5;word-break:break-word">
                    <?= h($n['message']) ?>
                  </p>

                  <div style="display:flex;justify-content:space-between;align-items:center;margin-top:6px">
                    <small class="muted" style="font-size:11px"><?= h($formattedDate) ?></small>
                    <span class="text-link" style="font-size:12px;font-weight:700;color:var(--blue)">
                      View Activity &rarr;
                    </span>
                  </div>
                </div>
              </a>
            <?php endforeach; ?>

            <?php if (!$allUserNotifs): ?>
              <div class="panel" style="padding:40px;text-align:center">
                <span style="font-size:36px;display:block;margin-bottom:8px">🔔</span>
                <h3 style="margin:0 0 4px">No Notifications Yet</h3>
                <p class="muted">You're all caught up! Activity updates and alerts will appear here.</p>
              </div>
            <?php endif; ?>
          </div>

        <?php elseif ($page === 'profile'): ?>
          <!-- PROFILE SCREEN WITH CHANGE PROFILE PICTURE FOR ALL STAKEHOLDERS -->
          <div class="page-heading">
            <div>
              <p class="eyebrow">ACCOUNT SETTINGS</p>
              <h1>Profile</h1>
            </div>
          </div>

          <div style="max-width:600px">
            <div class="panel" style="padding:24px;margin-bottom:20px;text-align:center">
              <?php if (!empty($u['profile_photo'])): ?>
                <img class="avatar big" src="<?= h($u['profile_photo']) ?>" alt="Avatar" style="margin:0 auto 12px;border:3px solid var(--blue)">
              <?php else: ?>
                <div class="avatar big" style="margin:0 auto 12px;border:3px solid var(--blue)"><?= h(strtoupper(substr($u['name'], 0, 1))) ?></div>
              <?php endif; ?>
              <h2 style="margin:0 0 4px"><?= h($u['name']) ?></h2>
              <p class="muted" style="margin:0 0 16px">
                <?= h($u['role']) ?>
                <?php if ($u['role'] === 'Response Personnel' && !empty($u['position'])): ?>
                  · <span class="status red" style="font-size:11px;padding:3px 10px;font-weight:700">🎯 <?= h($u['position']) ?></span>
                <?php endif; ?>
                · <?= h($u['email']) ?>
              </p>

              <!-- Profile Picture Choice Options: Upload File OR Take Photo -->
              <div style="display:flex;gap:10px;justify-content:center;margin-top:12px;flex-wrap:wrap">
                <!-- Option 1: Upload File / Gallery -->
                <form method="post" enctype="multipart/form-data" style="margin:0">
                  <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                  <input type="hidden" name="action" value="update_profile">
                  <input type="hidden" name="name" value="<?= h($u['name']) ?>">
                  <label for="changeAvatarInput" class="btn primary tiny" style="cursor:pointer;display:inline-flex;align-items:center;gap:6px;padding:8px 16px">
                    <span>📁</span> Upload Photo
                  </label>
                  <input type="file" id="changeAvatarInput" name="profile_photo" accept="image/*" style="position:absolute;opacity:0;width:1px;height:1px" onchange="this.form.submit()">
                </form>

                <!-- Option 2: Take Photo with Live Camera -->
                <button type="button" class="btn secondary tiny" onclick="openProfileCameraModal()" style="display:inline-flex;align-items:center;gap:6px;padding:8px 16px">
                  <span>📷</span> Take Photo
                </button>
              </div>
            </div>

            <!-- Profile Settings Menu List matching Prototype -->
            <div class="settings-list">
              <a href="?page=profile_edit" class="settings-item">
                <div class="settings-left"><span class="settings-icon">👤</span><span>Personal Information</span></div>
                <span>&rsaquo;</span>
              </a>
              <a href="?page=change_password" class="settings-item">
                <div class="settings-left"><span class="settings-icon">🔒</span><span>Change Password</span></div>
                <span>&rsaquo;</span>
              </a>
              <a href="?page=notif_settings" class="settings-item">
                <div class="settings-left"><span class="settings-icon">🔔</span><span>Notification Settings</span></div>
                <span>&rsaquo;</span>
              </a>
              <?php if (is_admin($u)): ?>
                <a href="?page=settings" class="settings-item">
                  <div class="settings-left"><span class="settings-icon">⚙️</span><span>App Settings</span></div>
                  <span>&rsaquo;</span>
                </a>
              <?php endif; ?>
              <a href="?page=help" class="settings-item">
                <div class="settings-left"><span class="settings-icon">❓</span><span>Help & Support</span></div>
                <span>&rsaquo;</span>
              </a>
              <a href="#" class="settings-item" onclick="document.getElementById('logoutModal').style.display='flex'">
                <div class="settings-left"><span class="settings-icon" style="color:var(--red)">↪</span><span style="color:var(--red)">Log Out</span></div>
                <span>&rsaquo;</span>
              </a>
            </div>
          </div>

        <?php elseif ($page === 'profile_edit'): ?>
          <div class="page-heading"><div><p class="eyebrow"><a href="?page=profile">← Back to Profile</a></p><h1>Personal Information</h1></div></div>
          <div class="form-panel">
            <form method="post" enctype="multipart/form-data" class="form-stack" onsubmit="return showActionConfirmModal(this, { title: 'Save Personal Information', message: 'Are you sure you want to save changes to your personal information?', confirmBtnText: 'Save Changes →', icon: '👤' })">
              <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
              <input type="hidden" name="action" value="update_profile">
              <label>Full Name *<input name="name" required value="<?= h($u['name']) ?>"></label>
              <label>Email Address<input value="<?= h($u['email']) ?>" disabled></label>
              <label>Phone Number<input name="phone" value="<?= h($u['phone'] ?? '') ?>"></label>

              <?php if ($u['role'] === 'Response Personnel'): ?>
                <label style="font-weight:700;color:var(--ink)">Assigned Issue Category Specialization *
                  <p class="muted small" style="margin:2px 0 6px">Select the primary issue category you handle so Barangay Officials can assign reports to you:</p>
                  <select name="position" required style="width:100%;padding:10px 14px;border-radius:10px;border:1px solid var(--line);background:var(--white);color:var(--ink);font-weight:600;font-family:inherit;margin-top:4px">
                    <?php
                      $currentPos = $u['position'] ?? 'Road Issue';
                      $issueCategories = [
                        'Road Issue',
                        'Street Light',
                        'Sanitation',
                        'Flooding',
                        'Drainage',
                        'Public Safety',
                        'Water Supply',
                        'Road Issue & Drainage',
                        'Flooding & Drainage',
                        'General Response / Other'
                      ];
                      foreach ($issueCategories as $catItem):
                    ?>
                      <option value="<?= h($catItem) ?>" <?= (strcasecmp($currentPos, $catItem) === 0 || str_contains(strtolower($currentPos), strtolower($catItem))) ? 'selected' : '' ?>>
                        <?= h($catItem) ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                </label>
              <?php else: ?>
                <label>Barangay Address<input name="address" value="<?= h($u['address'] ?? '') ?>"></label>
              <?php endif; ?>

              <label>Profile Photo<input type="file" name="profile_photo" accept="image/*"></label>
              <button class="btn primary" type="submit">Save Changes</button>
            </form>
          </div>

        <?php elseif ($page === 'change_password'): ?>
          <div class="page-heading"><div><p class="eyebrow"><a href="?page=profile">← Back to Profile</a></p><h1>Change Password</h1></div></div>
          <div class="form-panel">
            <form method="post" class="form-stack" onsubmit="return showActionConfirmModal(this, { title: 'Change Password', message: 'Are you sure you want to change your account password? You will need to log in with your new password next time.', confirmBtnText: 'Update Password →', icon: '🔒' })">
              <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
              <input type="hidden" name="action" value="change_password">
              <label>Current Password *<input type="password" name="current_password" required></label>
              <label>New Password *<input type="password" name="new_password" required minlength="8"></label>
              <button class="btn primary" type="submit">Update Password</button>
            </form>
          </div>

        <?php elseif ($page === 'notif_settings'): ?>
          <div class="page-heading"><div><p class="eyebrow"><a href="?page=profile">← Back to Profile</a></p><h1>Notification Settings</h1></div></div>
          <div class="form-panel">
            <form method="post" class="form-stack" onsubmit="event.preventDefault(); alert('Notification settings saved.');">
              <label style="display:flex;flex-direction:row;justify-content:space-between;align-items:center;padding:12px 0;border-bottom:1px solid var(--line)">
                <div><b>🔔 New Report Alerts</b><br><small class="muted">Receive notifications when new community reports are submitted.</small></div>
                <input type="checkbox" checked style="width:20px;height:20px">
              </label>
              <label style="display:flex;flex-direction:row;justify-content:space-between;align-items:center;padding:12px 0;border-bottom:1px solid var(--line)">
                <div><b>📋 Status Update Alerts</b><br><small class="muted">Get alerts when reported issues transition status (Verified, In Progress, Resolved).</small></div>
                <input type="checkbox" checked style="width:20px;height:20px">
              </label>
              <label style="display:flex;flex-direction:row;justify-content:space-between;align-items:center;padding:12px 0;border-bottom:1px solid var(--line)">
                <div><b>📢 System Announcements</b><br><small class="muted">Receive broadcasts and community notices from Barangay Officials.</small></div>
                <input type="checkbox" checked style="width:20px;height:20px">
              </label>
              <label style="display:flex;flex-direction:row;justify-content:space-between;align-items:center;padding:12px 0;border-bottom:1px solid var(--line)">
                <div><b>✉️ Email Notifications</b><br><small class="muted">Send email copy for critical updates and password changes.</small></div>
                <input type="checkbox" style="width:20px;height:20px">
              </label>
              <button class="btn primary" type="submit">Save Preferences</button>
            </form>
          </div>

        <?php elseif ($page === 'help'): ?>
          <div class="page-heading"><div><p class="eyebrow"><a href="?page=profile">← Back to Profile</a></p><h1>Help & Support</h1></div></div>
          <div class="content-grid">
            <div>
              <section class="panel" style="padding:22px;margin-bottom:20px">
                <h3>❓ Frequently Asked Questions (FAQs)</h3>
                <div style="margin-top:16px">
                  <p><b>Q: How do I submit a community report?</b><br><span class="muted">Go to "Report Issue", enter the title, multi-select issue categories, attach photo evidence via live camera or gallery, and drag the map pin to the issue location.</span></p>
                  <hr style="border:0;border-top:1px solid var(--line);margin:14px 0">
                  <p><b>Q: Who verifies and assigns my submitted reports?</b><br><span class="muted">Barangay Staff review and verify submitted reports first. Barangay Officials then prioritize the report and assign Response Personnel to resolve it.</span></p>
                  <hr style="border:0;border-top:1px solid var(--line);margin:14px 0">
                  <p><b>Q: How do I know when my report is resolved?</b><br><span class="muted">When Response Personnel complete the task and upload an after-action proof of resolution photo, the status changes to "Resolved" and you receive an alert.</span></p>
                </div>
              </section>

              <section class="panel" style="padding:22px">
                <h3>💬 Report a Problem or Send Feedback</h3>
                <form method="post" class="form-stack" onsubmit="event.preventDefault(); alert('Feedback submitted to Barangay Ganayon support team.'); this.reset();">
                  <label>Subject *<input required placeholder="Feedback or issue topic..."></label>
                  <label>Your Message *<textarea rows="4" required placeholder="Describe your inquiry or technical feedback..."></textarea></label>
                  <button class="btn primary" type="submit">Send Feedback →</button>
                </form>
              </section>
            </div>

            <div>
              <section class="panel" style="padding:22px">
                <h3>📞 Barangay Ganayon Support Hotline</h3>
                <p class="muted">Contact the official barangay office for urgent inquiries or emergency assistance.</p>
                <div style="margin-top:16px;line-height:2">
                  <p><b>🏢 Office Address:</b><br>Barangay Ganayon Hall, Bayugan-Cantilan-Tandag Rd, Surigao del Sur</p>
                  <p><b>📞 Phone Hotline:</b><br><a href="tel:0862115832" style="font-size:16px;font-weight:bold">(086) 211-5832</a></p>
                  <p><b>📱 Mobile Hotline:</b><br><a href="tel:+639123456789" style="font-size:16px;font-weight:bold">+63 912 345 6789</a></p>
                  <p><b>✉️ Support Email:</b><br>support@barangayganayon.gov.ph</p>
                  <p><b>⏰ Office Hours:</b><br>Monday – Friday: 8:00 AM – 5:00 PM</p>
                </div>
              </section>
            </div>
          </div>

        <?php elseif ($page === 'users' && is_admin($u)): ?>
          <div class="page-heading">
            <div>
              <p class="eyebrow">USER MANAGEMENT</p>
              <h1>User Management</h1>
            </div>
          </div>

          <section class="panel" style="padding:22px;margin-bottom:20px">
            <h2 style="margin-top:0">Create a privileged account</h2>
            <p class="muted small">Only administrators can create staff, official, response personnel, or administrator accounts. Response Personnel require an assigned position/specialization (e.g., Street Light Repair, Road Damage) so officials can easily match them to reported problems.</p>
            <form method="post" class="form-stack" onsubmit="return showActionConfirmModal(this, { title: 'Create Privileged Account', message: 'Are you sure you want to create this new privileged user account?', confirmBtnText: 'Create Account →', icon: '👤' })">
              <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
              <input type="hidden" name="action" value="create_user">
              <label>Account Role *
                <select name="role" id="createAccountRole" required onchange="toggleAccountRoleFields()">
                  <option value="">Select a privileged role</option>
                  <option value="Barangay Staff">Barangay Staff</option>
                  <option value="Barangay Official">Barangay Official</option>
                  <option value="Response Personnel">Response Personnel</option>
                  <option value="System Administrator">System Administrator</option>
                </select>
              </label>
              <label>Full Name *<input name="name" maxlength="120" required placeholder="e.g. Kyle Martin"></label>
              <label>Email Address *<input name="email" type="email" maxlength="190" required placeholder="e.g. kyle@gmail.com"></label>

              <!-- Shown ONLY for System Administrator -->
              <div id="createUsernameGroup" style="display:none">
                <label>Administrator Username *<input name="username" id="createUsernameInput" maxlength="80" autocomplete="off" placeholder="e.g. admin_kyle"></label>
              </div>

              <!-- Shown ONLY for Response Personnel -->
              <div id="createPositionGroup" style="display:none">
                <label>Assigned Issue Category *
                  <p class="muted small" style="margin:2px 0 6px">Select the issue category assigned to this personnel so officials can match them to reports:</p>
                  <select name="position" id="createPositionInput" style="width:100%;padding:10px 14px;border-radius:10px;border:1px solid var(--line);background:var(--white);color:var(--ink);font-weight:600;font-family:inherit;margin-top:4px">
                    <option value="">-- Select Assigned Issue Category --</option>
                    <option value="Road Issue">Road Issue</option>
                    <option value="Street Light">Street Light</option>
                    <option value="Sanitation">Sanitation</option>
                    <option value="Flooding">Flooding</option>
                    <option value="Drainage">Drainage</option>
                    <option value="Public Safety">Public Safety</option>
                    <option value="Water Supply">Water Supply</option>
                    <option value="Road Issue & Drainage">Road Issue & Drainage</option>
                    <option value="Flooding & Drainage">Flooding & Drainage</option>
                    <option value="General Response / Other">General Response / Other</option>
                  </select>
                </label>
              </div>

              <label>Phone Number<input name="phone" maxlength="40" placeholder="0912 345 6789"></label>
              <label>Initial Password *<input name="password" type="password" minlength="6" autocomplete="new-password" required placeholder="Minimum 6 characters"></label>
              <button class="btn primary" type="submit">Create Privileged Account</button>
            </form>
          </section>

          <?php
          $residents = rows($pdo, 'SELECT resident_id AS id, full_name, email, phone_number, password, address, "" AS position, "" AS username, "Barangay Resident" AS role, created_at FROM Barangay_resident');
          $staffMembers = rows($pdo, 'SELECT staff_id AS id, full_name, email, phone_number, password, "" AS address, position, "" AS username, "Barangay Staff" AS role, created_at FROM Barangay_staff');
          $officials = rows($pdo, 'SELECT official_id AS id, full_name, email, phone_number, password, "" AS address, position, "" AS username, "Barangay Official" AS role, created_at FROM Barangay_official');
          $responders = rows($pdo, 'SELECT personnel_id AS id, full_name, email, phone_number, password, "" AS address, position, "" AS username, "Response Personnel" AS role, created_at FROM Response_personnel');
          $admins = rows($pdo, 'SELECT admin_id AS id, full_name, email, "" AS phone_number, password, "" AS address, "System Administrator" AS position, username, "System Administrator" AS role, created_at FROM System_administrator');
          $allUsers = array_merge($residents, $staffMembers, $officials, $responders, $admins);
          foreach ($allUsers as &$account) {
              $account['auth_id'] = null;
          }
          unset($account);
          if (has_unified_users($pdo)) {
              $unifiedUsers = rows($pdo, 'SELECT id AS auth_id, name AS full_name, email, phone AS phone_number, password_hash AS password, role, address, position, created_at FROM users');
              foreach ($unifiedUsers as $unifiedUser) {
                  $matched = false;
                  foreach ($allUsers as &$account) {
                      if ($account['role'] === $unifiedUser['role'] && strtolower($account['email']) === strtolower($unifiedUser['email'])) {
                          $account['auth_id'] = $unifiedUser['auth_id'];
                          if (empty($account['password']) && !empty($unifiedUser['password'])) {
                              $account['password'] = $unifiedUser['password'];
                          }
                          if (empty($account['phone_number']) && !empty($unifiedUser['phone_number'])) {
                              $account['phone_number'] = $unifiedUser['phone_number'];
                          }
                          $matched = true;
                          break;
                      }
                  }
                  unset($account);
                  if (!$matched) {
                      $unifiedUser['id'] = 0;
                      $unifiedUser['username'] = '';
                      $allUsers[] = $unifiedUser;
                  }
              }
          }

          $roleMap = [
              'Barangay Resident' => ['cat' => 'residents', 'name' => 'Resident', 'badge' => 'blue', 'icon' => '🏡'],
              'Barangay Staff' => ['cat' => 'staff', 'name' => 'Staff', 'badge' => 'purple', 'icon' => '💼'],
              'Barangay Official' => ['cat' => 'official', 'name' => 'Official', 'badge' => 'amber', 'icon' => '🏛️'],
              'Response Personnel' => ['cat' => 'response', 'name' => 'Response Personnel', 'badge' => 'red', 'icon' => '🚑'],
              'System Administrator' => ['cat' => 'admin', 'name' => 'Administrator', 'badge' => 'navy', 'icon' => '🛡️'],
          ];

          $catCounts = [
              'all' => count($allUsers),
              'residents' => 0,
              'staff' => 0,
              'official' => 0,
              'response' => 0,
              'admin' => 0,
          ];

          foreach ($allUsers as $account) {
              $r = $account['role'] ?? '';
              if ($r === 'Barangay Resident') $catCounts['residents']++;
              elseif ($r === 'Barangay Staff') $catCounts['staff']++;
              elseif ($r === 'Barangay Official') $catCounts['official']++;
              elseif ($r === 'Response Personnel') $catCounts['response']++;
              elseif ($r === 'System Administrator') $catCounts['admin']++;
          }
          ?>

          <!-- Stakeholder Categories Summary Cards -->
          <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(170px, 1fr));gap:14px;margin-bottom:20px">
            <div class="stat-card" onclick="filterUserCategory('all')" style="cursor:pointer;padding:16px;border-radius:12px;background:var(--white);border:1px solid var(--line);box-shadow:var(--shadow)">
              <div style="display:flex;justify-content:space-between;align-items:center">
                <span class="muted small" style="font-weight:600">All Stakeholders</span>
                <span style="font-size:20px">👥</span>
              </div>
              <div style="font-size:24px;font-weight:800;color:var(--ink);margin-top:6px"><?= $catCounts['all'] ?></div>
              <small class="muted">Total Users</small>
            </div>
            <div class="stat-card" onclick="filterUserCategory('residents')" style="cursor:pointer;padding:16px;border-radius:12px;background:var(--white);border:1px solid var(--line);box-shadow:var(--shadow)">
              <div style="display:flex;justify-content:space-between;align-items:center">
                <span class="muted small" style="font-weight:600;color:#1d4ed8">Residents</span>
                <span style="font-size:20px">🏡</span>
              </div>
              <div style="font-size:24px;font-weight:800;color:var(--ink);margin-top:6px"><?= $catCounts['residents'] ?></div>
              <small class="muted">Barangay Residents</small>
            </div>
            <div class="stat-card" onclick="filterUserCategory('staff')" style="cursor:pointer;padding:16px;border-radius:12px;background:var(--white);border:1px solid var(--line);box-shadow:var(--shadow)">
              <div style="display:flex;justify-content:space-between;align-items:center">
                <span class="muted small" style="font-weight:600;color:#6b21a8">Staff</span>
                <span style="font-size:20px">💼</span>
              </div>
              <div style="font-size:24px;font-weight:800;color:var(--ink);margin-top:6px"><?= $catCounts['staff'] ?></div>
              <small class="muted">Barangay Staff</small>
            </div>
            <div class="stat-card" onclick="filterUserCategory('official')" style="cursor:pointer;padding:16px;border-radius:12px;background:var(--white);border:1px solid var(--line);box-shadow:var(--shadow)">
              <div style="display:flex;justify-content:space-between;align-items:center">
                <span class="muted small" style="font-weight:600;color:#b45309">Officials</span>
                <span style="font-size:20px">🏛️</span>
              </div>
              <div style="font-size:24px;font-weight:800;color:var(--ink);margin-top:6px"><?= $catCounts['official'] ?></div>
              <small class="muted">Barangay Officials</small>
            </div>
            <div class="stat-card" onclick="filterUserCategory('response')" style="cursor:pointer;padding:16px;border-radius:12px;background:var(--white);border:1px solid var(--line);box-shadow:var(--shadow)">
              <div style="display:flex;justify-content:space-between;align-items:center">
                <span class="muted small" style="font-weight:600;color:#b91c1c">Response</span>
                <span style="font-size:20px">🚑</span>
              </div>
              <div style="font-size:24px;font-weight:800;color:var(--ink);margin-top:6px"><?= $catCounts['response'] ?></div>
              <small class="muted">Response Personnel</small>
            </div>
            <div class="stat-card" onclick="filterUserCategory('admin')" style="cursor:pointer;padding:16px;border-radius:12px;background:var(--white);border:1px solid var(--line);box-shadow:var(--shadow)">
              <div style="display:flex;justify-content:space-between;align-items:center">
                <span class="muted small" style="font-weight:600;color:#0f2451">Admins</span>
                <span style="font-size:20px">🛡️</span>
              </div>
              <div style="font-size:24px;font-weight:800;color:var(--ink);margin-top:6px"><?= $catCounts['admin'] ?></div>
              <small class="muted">System Administrators</small>
            </div>
          </div>

          <!-- Stakeholder Tabs & Live Search -->
          <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-bottom:16px">
            <div class="status-tabs" style="margin-bottom:0;flex-wrap:wrap">
              <a href="javascript:void(0)" class="status-tab user-cat-tab active" data-cat="all" onclick="filterUserCategory('all')">All (<?= $catCounts['all'] ?>)</a>
              <a href="javascript:void(0)" class="status-tab user-cat-tab" data-cat="residents" onclick="filterUserCategory('residents')">Residents (<?= $catCounts['residents'] ?>)</a>
              <a href="javascript:void(0)" class="status-tab user-cat-tab" data-cat="staff" onclick="filterUserCategory('staff')">Staff (<?= $catCounts['staff'] ?>)</a>
              <a href="javascript:void(0)" class="status-tab user-cat-tab" data-cat="official" onclick="filterUserCategory('official')">Official (<?= $catCounts['official'] ?>)</a>
              <a href="javascript:void(0)" class="status-tab user-cat-tab" data-cat="response" onclick="filterUserCategory('response')">Response Personnel (<?= $catCounts['response'] ?>)</a>
              <a href="javascript:void(0)" class="status-tab user-cat-tab" data-cat="admin" onclick="filterUserCategory('admin')">Admins (<?= $catCounts['admin'] ?>)</a>
            </div>
            <div style="min-width:240px;flex:1;max-width:320px">
              <input type="text" id="userSearchInput" onkeyup="searchUsers()" placeholder="🔍 Search user, email, or role..." style="padding:8px 14px;border-radius:20px;border:1px solid var(--line);font-size:13px;width:100%;background:var(--white)">
            </div>
          </div>

          <section class="panel">
            <div class="table-wrap">
              <table id="userTable">
                <thead>
                  <tr>
                    <th>Full Name</th>
                    <th>Email Address</th>
                    <th>Stakeholder Role</th>
                    <th>Phone</th>
                    <th>Password / Key</th>
                    <th>Actions</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($allUsers as $index => $usr):
                    $r = $usr['role'] ?? 'Barangay Resident';
                    $meta = $roleMap[$r] ?? ['cat' => 'residents', 'name' => 'Resident', 'badge' => 'blue', 'icon' => '👤'];
                    $catSlug = $meta['cat'];
                    $badgeClass = $meta['badge'];
                    $catName = $meta['name'];
                    $icon = $meta['icon'];
                    $phone = $usr['phone_number'] ?: 'N/A';
                    $pwd = $usr['password'] ?? '';
                    $detail = $usr['position'] ?: ($usr['address'] ?: ($usr['username'] ? '@' . $usr['username'] : 'N/A'));
                    $created = !empty($usr['created_at']) ? date('M j, Y g:i A', strtotime($usr['created_at'])) : 'N/A';
                  ?>
                    <tr data-category="<?= h($catSlug) ?>">
                      <td>
                        <div style="display:flex;align-items:center;gap:10px">
                          <div style="width:32px;height:32px;border-radius:50%;background:var(--blue-light);color:var(--blue);font-weight:bold;font-size:12px;display:grid;place-items:center;flex-shrink:0">
                            <?= h(strtoupper(substr($usr['full_name'], 0, 2))) ?>
                          </div>
                          <div>
                            <b><?= h($usr['full_name']) ?></b>
                            <?php if ($r === 'Response Personnel'): ?>
                              <small style="display:block;color:#b91c1c;font-size:11px;font-weight:600;margin-top:2px">
                                🎯 Specialization: <?= h($usr['position'] ?: 'General Response') ?>
                              </small>
                            <?php endif; ?>
                          </div>
                        </div>
                      </td>
                      <td><?= h($usr['email']) ?></td>
                      <td>
                        <span class="status <?= $badgeClass ?>" style="display:inline-flex;align-items:center;gap:4px;padding:4px 10px">
                          <span><?= $icon ?></span>
                          <b><?= h($r) ?></b>
                        </span>
                      </td>
                      <td><?= h($phone) ?></td>
                      <td>
                        <div style="display:flex;align-items:center;gap:6px">
                          <span id="pwd-text-<?= $index ?>" class="password-masked" data-raw="<?= h($pwd) ?>" style="font-family:monospace;font-size:12px;max-width:130px;overflow:hidden;text-overflow:ellipsis;display:inline-block">••••••••</span>
                          <button type="button" id="pwd-btn-<?= $index ?>" class="btn tiny secondary" style="padding:2px 6px;font-size:11px" onclick="toggleUserPassword(<?= $index ?>)" title="Show/Hide Password">👁️</button>
                        </div>
                      </td>
                      <td>
                        <div style="display:flex;gap:6px;align-items:center">
                          <button type="button" class="btn tiny secondary"
                            data-id="<?= h($usr['id']) ?>"
                            data-auth-id="<?= h($usr['auth_id'] ?? '') ?>"
                            data-name="<?= h($usr['full_name']) ?>"
                            data-email="<?= h($usr['email']) ?>"
                            data-phone="<?= h($phone) ?>"
                            data-role="<?= h($r) ?>"
                            data-category="<?= h($catName) ?>"
                            data-badge="<?= h($badgeClass) ?>"
                            data-detail="<?= h($detail) ?>"
                            data-password="<?= h($pwd) ?>"
                            data-created="<?= h($created) ?>"
                            onclick="openUserInfoModalFromBtn(this)">👁️ View Info</button>

                          <?php if ($r === 'Response Personnel' && (is_admin($u) || is_staff($u) || $u['role'] === 'Barangay Official')): ?>
                            <button type="button" class="btn tiny primary"
                              onclick="openEditSpecializationModal(<?= (int)$usr['id'] ?>, '<?= h(addslashes($usr['full_name'])) ?>', '<?= h(addslashes($usr['position'] ?: '')) ?>')">
                              ✏️ Specialization
                            </button>
                          <?php endif; ?>

                          <?php if (is_admin($u)): ?>
                            <form method="post" onsubmit="return showActionConfirmModal(this, { title: 'Delete User Account', message: 'Are you sure you want to permanently delete this user account? This action cannot be undone.', confirmBtnText: '🗑 Delete Account', confirmBtnClass: 'btn danger full', icon: '🗑' })" style="display:inline-block">
                              <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                              <input type="hidden" name="action" value="delete_user">
                              <input type="hidden" name="target_id" value="<?= $usr['id'] ?>">
                              <input type="hidden" name="target_auth_id" value="<?= $usr['auth_id'] ?? '' ?>">
                              <input type="hidden" name="target_email" value="<?= h($usr['email']) ?>">
                              <input type="hidden" name="target_role" value="<?= $usr['role'] ?>">
                              <button class="btn tiny danger">Delete</button>
                            </form>
                          <?php endif; ?>
                        </div>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </section>

        <?php elseif ($page === 'logs' && is_admin($u)): ?>
          <div class="page-heading">
            <div>
              <p class="eyebrow">AUDIT LOGS</p>
              <h1>System Logs</h1>
            </div>
          </div>

          <?php $logs = rows($pdo, 'SELECT * FROM system_logs ORDER BY created_at DESC LIMIT 100'); ?>
          <section class="panel">
            <div class="table-wrap">
              <table>
                <thead><tr><th>Action</th><th>User Email</th><th>Timestamp</th></tr></thead>
                <tbody>
                  <?php foreach ($logs as $l): ?>
                    <tr>
                      <td><b><?= h($l['action']) ?></b></td>
                      <td><?= h($l['user_email']) ?></td>
                      <td><?= h(date('M j, Y g:i A', strtotime($l['created_at']))) ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </section>

        <?php else: ?>
          <div class="panel" style="padding:30px">
            <h2>Page Not Found</h2>
            <a class="btn primary" href="?page=dashboard">Back to Dashboard</a>
          </div>
        <?php endif; ?>

        <footer class="page-footer">
          <div>ResolveHub · A safer, stronger, and more connected community.</div>
        </footer>
      </div>
    </main>
  </div>

  <!-- Bottom Navigation Bar for Mobile (Matching Prototype Mobile UI) -->
  <div class="bottom-nav">
    <div class="bottom-nav-inner">
      <a href="?page=dashboard" class="bottom-nav-item <?= $page === 'dashboard' ? 'active' : '' ?>"><i>⌂</i><span>Home</span></a>
      <?php if ($u['role'] === 'Barangay Resident'): ?>
        <a href="?page=report" class="bottom-nav-item <?= $page === 'report' ? 'active' : '' ?>"><i>📝</i><span>Report</span></a>
        <a href="?page=track" class="bottom-nav-item <?= $page === 'track' ? 'active' : '' ?>"><i>📋</i><span>Track</span></a>
        <a href="?page=history" class="bottom-nav-item <?= $page === 'history' ? 'active' : '' ?>"><i>📜</i><span>History</span></a>
      <?php elseif ($u['role'] === 'Barangay Staff'): ?>
        <a href="?page=track" class="bottom-nav-item <?= $page === 'track' ? 'active' : '' ?>"><i>🔄</i><span>Verify</span></a>
        <a href="?page=reports" class="bottom-nav-item <?= $page === 'reports' ? 'active' : '' ?>"><i>▤</i><span>Reports</span></a>
      <?php elseif ($u['role'] === 'Barangay Official'): ?>
        <a href="?page=reports" class="bottom-nav-item <?= $page === 'reports' ? 'active' : '' ?>"><i>▤</i><span>Reports</span></a>
        <a href="?page=analytics" class="bottom-nav-item <?= $page === 'analytics' ? 'active' : '' ?>"><i>📊</i><span>Analytics</span></a>
      <?php elseif ($u['role'] === 'Response Personnel'): ?>
        <a href="?page=tasks" class="bottom-nav-item <?= $page === 'tasks' ? 'active' : '' ?>"><i>📥</i><span>Tasks</span></a>
        <a href="?page=locations" class="bottom-nav-item <?= $page === 'locations' ? 'active' : '' ?>"><i>📍</i><span>Map</span></a>
      <?php endif; ?>
      <a href="?page=notifications" class="bottom-nav-item <?= $page === 'notifications' ? 'active' : '' ?>"><i>🔔</i><span>Alerts</span></a>
      <a href="?page=profile" class="bottom-nav-item <?= $page === 'profile' ? 'active' : '' ?>"><i>👤</i><span>Profile</span></a>
    </div>
  </div>

  <!-- Logout Confirmation Modal (Matching Prototype Screen) -->
  <div id="logoutModal" class="lightbox-modal">
    <div class="lightbox-content" style="text-align:center;max-width:400px">
      <div style="font-size:36px;color:var(--red);margin-bottom:10px">↪</div>
      <h3 style="margin-top:0">Log Out</h3>
      <p class="muted">Are you sure you want to log out from your account?</p>
      <div style="margin-top:20px;display:flex;gap:12px">
        <button type="button" class="btn secondary full" onclick="document.getElementById('logoutModal').style.display='none'">Cancel</button>
        <form method="post" class="full">
          <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
          <input type="hidden" name="action" value="logout">
          <button type="submit" class="btn danger full">Log Out</button>
        </form>
      </div>
    </div>
  </div>

  <!-- Live WebCam Camera Stream Modal -->
  <div id="cameraModal" class="lightbox-modal">
    <div class="lightbox-content" style="text-align:center;max-width:520px">
      <span class="lightbox-close" onclick="closeCameraModal()">&times;</span>
      <h3 style="margin-top:0">📷 Live Camera Stream</h3>
      <p class="small muted">Point camera at issue and click <b>Snap Photo</b>. You can snap multiple photos!</p>
      <video id="webcamVideo" autoplay playsinline style="width:100%;max-height:280px;border-radius:10px;background:#0f172a;object-fit:cover"></video>
      <canvas id="webcamCanvas" style="display:none"></canvas>
      <div id="webcamSnapMsg" class="small muted" style="margin-top:8px;color:#15803d;font-weight:bold"></div>
      <div style="margin-top:14px;display:flex;gap:10px;justify-content:center">
        <button type="button" class="btn primary" onclick="snapCameraPhoto()">📸 Snap Photo</button>
        <button type="button" class="btn secondary" onclick="closeCameraModal()">Done / Close Camera</button>
      </div>
    </div>
  </div>

  <!-- Live WebCam Camera Stream Modal for Profile Photo -->
  <div id="profileCameraModal" class="lightbox-modal">
    <div class="lightbox-content" style="text-align:center;max-width:480px;padding:24px">
      <span class="lightbox-close" onclick="closeProfileCameraModal()">&times;</span>
      <h3 style="margin:0 0 8px;font-size:20px;display:flex;align-items:center;justify-content:center;gap:8px">
        <span>📷</span> <span>Take Profile Photo</span>
      </h3>
      <p class="small muted" style="margin-bottom:16px">Center your face in the frame and click <b>Snap Photo</b>.</p>

      <div style="position:relative;width:180px;height:180px;margin:0 auto 16px;border-radius:50%;overflow:hidden;border:4px solid var(--blue);box-shadow:0 6px 18px rgba(0,0,0,0.15);background:#0f172a">
        <video id="profileWebcamVideo" autoplay playsinline style="width:100%;height:100%;object-fit:cover;transform:scaleX(-1)"></video>
      </div>
      <canvas id="profileWebcamCanvas" style="display:none"></canvas>

      <div id="profileCamPreviewContainer" style="display:none;margin-bottom:16px">
        <p class="small text-success" style="font-weight:700;margin-bottom:8px;color:#15803d">✓ Photo captured! Click "Save Profile Photo" to set as your avatar.</p>
        <img id="profileCamPreviewImg" style="width:120px;height:120px;border-radius:50%;object-fit:cover;border:3px solid var(--blue);margin:0 auto;display:block">
      </div>

      <form id="profileCameraForm" method="post" style="margin-top:12px">
        <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
        <input type="hidden" name="action" value="update_profile">
        <input type="hidden" name="name" value="<?= h($u['name'] ?? '') ?>">
        <input type="hidden" name="profile_photo_base64" id="profilePhotoBase64Input" value="">

        <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap">
          <button type="button" id="btnSnapProfilePhoto" class="btn primary" onclick="snapProfilePhoto()">📸 Snap Photo</button>
          <button type="submit" id="btnSaveProfilePhoto" class="btn success" style="display:none;background:#16a34a;color:#fff">💾 Save Profile Photo</button>
          <button type="button" class="btn secondary" onclick="closeProfileCameraModal()">Cancel</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Edit Follow-up Message Modal -->
  <div id="editMessageModal" class="lightbox-modal">
    <div class="lightbox-content" style="max-width:480px;padding:24px">
      <span class="lightbox-close" onclick="closeEditMessageModal()">&times;</span>
      <h3 style="margin:0 0 10px;font-size:18px;display:flex;align-items:center;gap:8px">
        <span>✏️</span> <span>Edit Follow-up Message</span>
      </h3>
      <form method="post" class="form-stack" onsubmit="return showActionConfirmModal(this, { title: 'Save Edited Message', message: 'Save changes to this follow-up message?', confirmBtnText: '✏️ Update Message', icon: '✏️' })">
        <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
        <input type="hidden" name="action" value="edit_report_message">
        <input type="hidden" name="message_id" id="editMessageIdInput" value="">
        <input type="hidden" name="report_id" id="editMessageReportIdInput" value="">

        <label style="margin:0">
          <textarea name="message" id="editMessageContentTextarea" rows="4" required style="width:100%;padding:10px 14px;border-radius:10px;border:1px solid var(--line);font-size:13px;background:var(--white);color:var(--ink)"></textarea>
        </label>

        <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:12px">
          <button type="button" class="btn secondary" onclick="closeEditMessageModal()">Cancel</button>
          <button type="submit" class="btn primary">Update Message →</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Edit Issue Category Modal (System Administrator) -->
  <div id="editCategoryModal" class="lightbox-modal">
    <div class="lightbox-content" style="max-width:440px;padding:24px">
      <span class="lightbox-close" onclick="closeEditCategoryModal()">&times;</span>
      <h3 style="margin:0 0 10px;font-size:18px;display:flex;align-items:center;gap:8px">
        <span>✏️</span> <span>Edit Issue Category</span>
      </h3>
      <form method="post" class="form-stack" onsubmit="return showActionConfirmModal(this, { title: 'Update Issue Category', message: 'Save changes to this issue category?', confirmBtnText: '✏️ Update Category', icon: '🏷️' })">
        <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
        <input type="hidden" name="action" value="update_category">
        <input type="hidden" name="category_id" id="editCategoryIdInput" value="">

        <div style="display:grid;grid-template-columns:90px 1fr;gap:12px;align-items:end">
          <label>Emoji Icon
            <input name="icon" id="editCategoryIconInput" maxlength="10" required placeholder="📌" style="text-align:center;font-size:18px">
          </label>
          <label>Category Name *
            <input name="name" id="editCategoryNameInput" required maxlength="120" placeholder="e.g. Noise Pollution">
          </label>
        </div>

        <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:14px">
          <button type="button" class="btn secondary" onclick="closeEditCategoryModal()">Cancel</button>
          <button type="submit" class="btn primary">Update Category →</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Assign Task Modal -->
  <div id="taskModal" class="lightbox-modal">
    <div class="lightbox-content">
      <span class="lightbox-close" onclick="document.getElementById('taskModal').style.display='none'">&times;</span>
      <h3>Assign Response Operation Task</h3>
      <form method="post" class="form-stack" onsubmit="return showActionConfirmModal(this, { title: 'Assign Operation Task', message: 'Are you sure you want to assign this response operation task to the selected personnel?', confirmBtnText: 'Assign Task →', icon: '📋' })">
        <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
        <input type="hidden" name="action" value="create_task">
        <label>Response Personnel *
          <select name="personnel_id" required style="width:100%;padding:10px 14px;border-radius:10px;border:1px solid var(--line);background:var(--white);color:var(--ink);font-weight:600">
            <option value="">Select Response Personnel (Assigned Specialization)</option>
            <?php foreach ($responders as $resp): ?>
              <option value="<?= $resp['personnel_id'] ?>"><?= h($resp['label']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Task Description *
          <textarea name="task_description" rows="3" required placeholder="Describe operational assignment..."></textarea>
        </label>
        <label>Due Date
          <input type="date" name="due_date" value="<?= date('Y-m-d', strtotime('+2 days')) ?>">
        </label>
        <button class="btn primary full" type="submit">Assign Task →</button>
      </form>
    </div>
  </div>

  <!-- Add Landmark Modal -->
  <div id="locationModal" class="lightbox-modal">
    <div class="lightbox-content">
      <span class="lightbox-close" onclick="document.getElementById('locationModal').style.display='none'">&times;</span>
      <h3>Add Barangay Landmark</h3>
      <form method="post" class="form-stack" onsubmit="return showActionConfirmModal(this, { title: 'Add Landmark Location', message: 'Are you sure you want to add this landmark location to the community map?', confirmBtnText: 'Add Landmark →', icon: '📍' })">
        <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
        <input type="hidden" name="action" value="create_location">
        <label>Landmark Name *<input name="name" required placeholder="Ganayon Covered Court, Barangay Hall..."></label>
        <label>Category<select name="type"><option>Government</option><option>Sports & Evacuation</option><option>Health Center</option><option>School</option><option>Landmark</option></select></label>
        <label>Latitude<input name="latitude" value="8.654518"></label>
        <label>Longitude<input name="longitude" value="126.099873"></label>
        <label>Description<textarea name="description" rows="2" placeholder="Describe landmark location..."></textarea></label>
        <button class="btn primary full" type="submit">Add Landmark →</button>
      </form>
    </div>
  </div>

  <!-- Reject Report Modal (Barangay Staff) -->
  <div id="rejectModal" class="lightbox-modal">
    <div class="lightbox-content" style="max-width:500px">
      <span class="lightbox-close" onclick="document.getElementById('rejectModal').style.display='none'">&times;</span>
      <h3 style="margin-top:0;color:var(--red)">❌ Reject Report</h3>
      <p class="muted small">Please state the reason for rejecting this report. The resident reporter will be notified with your explanation message.</p>
      <form method="post" class="form-stack" onsubmit="return showActionConfirmModal(this, { title: 'Reject Report', message: 'Are you sure you want to reject this report? The resident reporter will be notified with your explanation.', confirmBtnText: 'Confirm Rejection', confirmBtnClass: 'btn danger full', icon: '❌' })">
        <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
        <input type="hidden" name="action" value="reject_report">
        <input type="hidden" name="report_id" value="<?= h($r['report_id'] ?? 0) ?>">
        <label>Reason for Rejection *
          <textarea name="rejection_reason" rows="4" required placeholder="Provide clear reason (e.g. Incomplete details, duplicate submission, outside barangay jurisdiction, invalid image evidence)..."></textarea>
        </label>
        <div style="display:flex;gap:10px;margin-top:14px">
          <button type="button" class="btn secondary full" onclick="document.getElementById('rejectModal').style.display='none'">Cancel</button>
          <button type="submit" class="btn danger full">Confirm Rejection</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Detailed User Information & Password Modal (Admin Security) -->
  <div id="userInfoModal" class="lightbox-modal">
    <div class="lightbox-content" style="max-width:540px">
      <span class="lightbox-close" onclick="closeUserInfoModal()">&times;</span>
      <div style="display:flex;align-items:center;gap:16px;margin-bottom:20px;padding-bottom:16px;border-bottom:1px solid var(--line)">
        <div id="infoUserAvatar" class="avatar big" style="background:var(--blue-light);color:var(--blue);border:2px solid var(--blue);font-weight:bold;font-size:18px;display:grid;place-items:center;width:52px;height:52px;border-radius:50%;flex-shrink:0">RH</div>
        <div>
          <h3 id="infoUserName" style="margin:0 0 4px;font-size:18px">User Name</h3>
          <span id="infoUserRoleBadge" class="status blue">Role</span>
        </div>
      </div>

      <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:18px">
        <div style="background:var(--bg);padding:10px 14px;border-radius:10px;border:1px solid var(--line)">
          <small class="muted" style="display:block;font-size:11px"><b>Stakeholder Category</b></small>
          <span id="infoUserCategory" style="font-weight:600;color:var(--ink);font-size:13px">-</span>
        </div>
        <div style="background:var(--bg);padding:10px 14px;border-radius:10px;border:1px solid var(--line)">
          <small class="muted" style="display:block;font-size:11px"><b>Email Address</b></small>
          <span id="infoUserEmail" style="font-weight:600;color:var(--ink);font-size:13px;word-break:break-all">-</span>
        </div>
        <div style="background:var(--bg);padding:10px 14px;border-radius:10px;border:1px solid var(--line)">
          <small class="muted" style="display:block;font-size:11px"><b>Phone Number</b></small>
          <span id="infoUserPhone" style="font-weight:600;color:var(--ink);font-size:13px">-</span>
        </div>
        <div style="background:var(--bg);padding:10px 14px;border-radius:10px;border:1px solid var(--line)">
          <small class="muted" style="display:block;font-size:11px"><b>Position / Address</b></small>
          <span id="infoUserDetail" style="font-weight:600;color:var(--ink);font-size:13px">-</span>
        </div>
        <div style="background:var(--bg);padding:10px 14px;border-radius:10px;border:1px solid var(--line)">
          <small class="muted" style="display:block;font-size:11px"><b>Account Created</b></small>
          <span id="infoUserCreated" style="font-weight:600;color:var(--ink);font-size:13px">-</span>
        </div>
        <div style="background:var(--bg);padding:10px 14px;border-radius:10px;border:1px solid var(--line)">
          <small class="muted" style="display:block;font-size:11px"><b>User ID</b></small>
          <span id="infoUserId" style="font-weight:600;color:var(--ink);font-size:13px">-</span>
        </div>
      </div>

      <!-- Password Field & Control -->
      <div style="background:#0f172a;color:#f8fafc;padding:16px;border-radius:12px;margin-bottom:16px">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px">
          <label style="font-size:11px;color:#94a3b8;font-weight:bold;margin:0">🔑 USER PASSWORD / HASH</label>
          <button type="button" class="btn tiny secondary" id="btnToggleModalPassword" onclick="toggleModalPassword()" style="padding:2px 8px;font-size:11px">👁️ Reveal Password</button>
        </div>
        <div style="display:flex;gap:8px;align-items:center">
          <input type="password" id="infoUserPassword" readonly value="" style="background:#1e293b;color:#38bdf8;border:1px solid #334155;font-family:monospace;font-size:12px;padding:8px 12px;border-radius:8px;flex:1">
          <button type="button" class="btn tiny primary" onclick="copyUserPassword()" style="padding:8px 12px">📋 Copy</button>
        </div>
        <small style="color:#94a3b8;display:block;margin-top:8px;font-size:11px">
          🔒 As a System Administrator, you have authorization to inspect user information and credentials for management & support.
        </small>
      </div>

      <div style="display:flex;justify-content:flex-end">
        <button type="button" class="btn secondary" onclick="closeUserInfoModal()">Close</button>
      </div>
    </div>
  </div>

  <!-- Edit Specialization Modal for Response Personnel -->
  <div id="editSpecializationModal" class="lightbox-modal">
    <div class="lightbox-content" style="max-width:500px">
      <span class="lightbox-close" onclick="closeEditSpecializationModal()">&times;</span>
      <h3 style="margin-top:0">🎯 Update Personnel Specialization</h3>
      <p class="muted small" style="margin-bottom:16px">Assign or update the issue category specialization for this Response Personnel so Barangay Officials can accurately match them with reports.</p>
      <form method="post" class="form-stack" onsubmit="return showActionConfirmModal(this, { title: 'Update Specialization', message: 'Are you sure you want to update the assigned category specialization for this personnel?', confirmBtnText: 'Save Specialization →', icon: '🎯' })">
        <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
        <input type="hidden" name="action" value="update_personnel_specialization">
        <input type="hidden" name="personnel_id" id="editSpecPersonnelId" value="">

        <label style="font-weight:700">Personnel Name
          <input type="text" id="editSpecPersonnelName" readonly style="background:var(--bg);color:var(--ink);border:1px solid var(--line);margin-top:4px">
        </label>

        <label style="font-weight:700;margin-top:12px">Assigned Issue Category *
          <p class="muted small" style="margin:2px 0 6px">Select the issue category assigned to this personnel:</p>
          <select name="position" id="editSpecPositionInput" required style="width:100%;padding:10px 14px;border-radius:10px;border:1px solid var(--line);background:var(--white);color:var(--ink);font-weight:600;font-family:inherit;margin-top:4px">
            <option value="Road Issue">Road Issue</option>
            <option value="Street Light">Street Light</option>
            <option value="Sanitation">Sanitation</option>
            <option value="Flooding">Flooding</option>
            <option value="Drainage">Drainage</option>
            <option value="Public Safety">Public Safety</option>
            <option value="Water Supply">Water Supply</option>
            <option value="Road Issue & Drainage">Road Issue & Drainage</option>
            <option value="Flooding & Drainage">Flooding & Drainage</option>
            <option value="General Response / Other">General Response / Other</option>
          </select>
        </label>

        <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:20px">
          <button type="button" class="btn secondary" onclick="closeEditSpecializationModal()">Cancel</button>
          <button type="submit" class="btn primary">Save Specialization →</button>
        </div>
      </form>
    </div>
  </div>

<?php endif; ?>


  <script>
    function openEditSpecializationModal(personnelId, name, currentSpec) {
      const m = document.getElementById('editSpecializationModal');
      if (!m) return;
      document.getElementById('editSpecPersonnelId').value = personnelId;
      document.getElementById('editSpecPersonnelName').value = name;
      const sel = document.getElementById('editSpecPositionInput');
      if (sel) {
        let matched = false;
        const target = (currentSpec || '').toLowerCase();
        for (let opt of sel.options) {
          const val = opt.value.toLowerCase();
          if (val === target || target.includes(val) || val.includes(target)) {
            opt.selected = true;
            matched = true;
            break;
          }
        }
        if (!matched && sel.options.length > 0) {
          sel.options[0].selected = true;
        }
      }
      m.style.display = 'flex';
    }
    function closeEditSpecializationModal() {
      const m = document.getElementById('editSpecializationModal');
      if (m) m.style.display = 'none';
    }
    function filterUserCategory(cat) {
      const tabs = document.querySelectorAll('.user-cat-tab');
      tabs.forEach(t => {
        if (t.dataset.cat === cat) {
          t.classList.add('active');
        } else {
          t.classList.remove('active');
        }
      });

      const searchInput = document.getElementById('userSearchInput');
      const q = searchInput ? searchInput.value.toLowerCase().trim() : '';

      const rows = document.querySelectorAll('#userTable tbody tr');
      rows.forEach(r => {
        const rowCat = r.dataset.category || '';
        const text = r.textContent.toLowerCase();
        const matchCat = (cat === 'all' || rowCat === cat);
        const matchSearch = (!q || text.includes(q));
        r.style.display = (matchCat && matchSearch) ? '' : 'none';
      });
    }

    function searchUsers() {
      const activeTab = document.querySelector('.user-cat-tab.active');
      const cat = activeTab ? activeTab.dataset.cat : 'all';
      filterUserCategory(cat);
    }

    function toggleUserPassword(idx) {
      const el = document.getElementById('pwd-text-' + idx);
      const btn = document.getElementById('pwd-btn-' + idx);
      if (!el) return;
      if (el.classList.contains('password-masked')) {
        el.textContent = el.getAttribute('data-raw') || 'N/A';
        el.classList.remove('password-masked');
        if (btn) btn.textContent = '🙈';
      } else {
        el.textContent = '••••••••';
        el.classList.add('password-masked');
        if (btn) btn.textContent = '👁️';
      }
    }

    function openUserInfoModalFromBtn(btn) {
      const d = btn.dataset;
      openUserInfoModal({
        id: d.id,
        authId: d.authId,
        name: d.name,
        email: d.email,
        phone: d.phone,
        role: d.role,
        categoryName: d.category,
        badgeClass: d.badge,
        detail: d.detail,
        password: d.password,
        created: d.created
      });
    }

    function openUserInfoModal(userData) {
      document.getElementById('infoUserName').textContent = userData.name || '';
      document.getElementById('infoUserRoleBadge').textContent = userData.role || '';
      document.getElementById('infoUserRoleBadge').className = 'status ' + (userData.badgeClass || 'blue');
      document.getElementById('infoUserRoleBadge').style.cssText = userData.style || '';
      document.getElementById('infoUserCategory').textContent = userData.categoryName || '';
      document.getElementById('infoUserEmail').textContent = userData.email || '';
      document.getElementById('infoUserPhone').textContent = userData.phone || 'N/A';
      document.getElementById('infoUserDetail').textContent = userData.detail || 'N/A';
      document.getElementById('infoUserCreated').textContent = userData.created || 'N/A';
      document.getElementById('infoUserId').textContent = '#' + userData.id + (userData.authId ? ' (Auth #' + userData.authId + ')' : '');

      const pwdInput = document.getElementById('infoUserPassword');
      pwdInput.value = userData.password || 'N/A';
      pwdInput.type = 'password';
      document.getElementById('btnToggleModalPassword').textContent = '👁️ Reveal Password';

      const initials = (userData.name || '').split(' ').map(n => n[0]).join('').substring(0, 2).toUpperCase() || 'RH';
      document.getElementById('infoUserAvatar').textContent = initials;

      document.getElementById('userInfoModal').style.display = 'flex';
    }

    function closeUserInfoModal() {
      document.getElementById('userInfoModal').style.display = 'none';
    }

    function toggleModalPassword() {
      const pwdInput = document.getElementById('infoUserPassword');
      const btn = document.getElementById('btnToggleModalPassword');
      if (pwdInput.type === 'password') {
        pwdInput.type = 'text';
        btn.textContent = '🙈 Hide Password';
      } else {
        pwdInput.type = 'password';
        btn.textContent = '👁️ Reveal Password';
      }
    }

    function copyUserPassword() {
      const pwdInput = document.getElementById('infoUserPassword');
      if (!pwdInput.value || pwdInput.value === 'N/A') return;
      if (navigator.clipboard) {
        navigator.clipboard.writeText(pwdInput.value).then(() => {
          alert('Password / Credential copied to clipboard!');
        }).catch(() => {
          pwdInput.select();
          document.execCommand('copy');
          alert('Password copied!');
        });
      } else {
        pwdInput.select();
        document.execCommand('copy');
        alert('Password copied!');
      }
    }

    function toggleAccountRoleFields() {
      const roleSelect = document.getElementById('createAccountRole');
      const role = roleSelect ? roleSelect.value : '';
      const usernameGroup = document.getElementById('createUsernameGroup');
      const positionGroup = document.getElementById('createPositionGroup');
      const usernameInput = document.getElementById('createUsernameInput');
      const positionInput = document.getElementById('createPositionInput');

      if (usernameGroup) {
        if (role === 'System Administrator') {
          usernameGroup.style.display = 'block';
          if (usernameInput) usernameInput.required = true;
        } else {
          usernameGroup.style.display = 'none';
          if (usernameInput) {
            usernameInput.required = false;
            usernameInput.value = '';
          }
        }
      }

      if (positionGroup) {
        if (role === 'Response Personnel') {
          positionGroup.style.display = 'block';
          if (positionInput) positionInput.required = true;
        } else {
          positionGroup.style.display = 'none';
          if (positionInput) {
            positionInput.required = false;
            positionInput.value = '';
          }
        }
      }
    }

    function filterNotifications(filter) {
      const tabs = document.querySelectorAll('.notif-tab');
      tabs.forEach(t => {
        if (t.dataset.filter === filter) {
          t.classList.add('active');
        } else {
          t.classList.remove('active');
        }
      });

      const cards = document.querySelectorAll('.modern-notif-card');
      cards.forEach(c => {
        const isUnread = c.dataset.unread === '1';
        const cat = c.dataset.cat;

        if (filter === 'all') {
          c.style.display = 'flex';
        } else if (filter === 'unread') {
          c.style.display = isUnread ? 'flex' : 'none';
        } else if (filter === cat) {
          c.style.display = 'flex';
        } else {
          c.style.display = 'none';
        }
      });
    }

    let pendingFormToSubmit = null;

    function showActionConfirmModal(form, options = {}) {
      if (form && !form.checkValidity()) {
        form.reportValidity();
        return false;
      }
      if (form && form.getAttribute('data-confirmed') === 'true') {
        return true;
      }

      pendingFormToSubmit = form;

      const title = options.title || 'Confirm Action';
      const message = options.message || 'Are you sure you want to proceed with this action?';
      const confirmBtnText = options.confirmBtnText || 'Confirm & Proceed →';
      const confirmBtnClass = options.confirmBtnClass || 'btn primary full';
      const icon = options.icon || '⚠️';

      const titleEl = document.getElementById('globalConfirmTitle');
      const msgEl = document.getElementById('globalConfirmMessage');
      const btnEl = document.getElementById('globalConfirmSubmitBtn');

      if (titleEl) titleEl.innerHTML = '<span>' + icon + '</span> <span>' + title + '</span>';
      if (msgEl) msgEl.innerText = message;
      if (btnEl) {
        btnEl.innerText = confirmBtnText;
        btnEl.className = confirmBtnClass;
      }

      const modal = document.getElementById('globalConfirmModal');
      if (modal) modal.style.display = 'flex';

      return false;
    }

    function openEditMessageModal(msgId, reportId, content) {
      const msgInput = document.getElementById('editMessageIdInput');
      const repInput = document.getElementById('editMessageReportIdInput');
      const txtArea = document.getElementById('editMessageContentTextarea');
      const modal = document.getElementById('editMessageModal');

      if (msgInput) msgInput.value = msgId;
      if (repInput) repInput.value = reportId;
      if (txtArea) txtArea.value = content;
      if (modal) modal.style.display = 'flex';
    }

    function closeEditMessageModal() {
      const modal = document.getElementById('editMessageModal');
      if (modal) modal.style.display = 'none';
    }

    function openEditCategoryModal(catId, name, icon) {
      const idIn = document.getElementById('editCategoryIdInput');
      const nameIn = document.getElementById('editCategoryNameInput');
      const iconIn = document.getElementById('editCategoryIconInput');
      const modal = document.getElementById('editCategoryModal');

      if (idIn) idIn.value = catId;
      if (nameIn) nameIn.value = name;
      if (iconIn) iconIn.value = icon || '📌';
      if (modal) modal.style.display = 'flex';
    }

    function closeEditCategoryModal() {
      const modal = document.getElementById('editCategoryModal');
      if (modal) modal.style.display = 'none';
    }

    function closeGlobalConfirmModal() {
      pendingFormToSubmit = null;
      const modal = document.getElementById('globalConfirmModal');
      if (modal) modal.style.display = 'none';
    }

    function executeGlobalConfirmSubmit() {
      if (pendingFormToSubmit) {
        const form = pendingFormToSubmit;
        pendingFormToSubmit = null;
        form.setAttribute('data-confirmed', 'true');
        closeGlobalConfirmModal();
        form.submit();
      }
    }

    document.addEventListener('DOMContentLoaded', function() {
      toggleAccountRoleFields();
    });
  </script>

  <!-- Global Reusable Custom Confirmation Lightbox Modal (Dashboard UI Modal) -->
  <div id="globalConfirmModal" class="lightbox-modal">
    <div class="lightbox-content" style="max-width:440px;text-align:center;padding:28px">
      <span class="lightbox-close" onclick="closeGlobalConfirmModal()">&times;</span>
      <h3 id="globalConfirmTitle" style="margin:0 0 10px;font-size:20px;display:flex;align-items:center;justify-content:center;gap:8px;color:var(--ink)">
        <span>⚠️</span> <span>Confirm Action</span>
      </h3>
      <p id="globalConfirmMessage" class="muted small" style="margin:0 0 24px;line-height:1.6;font-size:14px;white-space:pre-wrap">
        Are you sure you want to proceed with this action?
      </p>

      <div style="display:flex;gap:12px;justify-content:center">
        <button type="button" class="btn secondary full" onclick="closeGlobalConfirmModal()">Cancel</button>
        <button type="button" id="globalConfirmSubmitBtn" class="btn primary full" onclick="executeGlobalConfirmSubmit()">
          Confirm & Proceed →
        </button>
      </div>
    </div>
  </div>
</body>
</html>
