<?php
// Run once from browser: http://localhost/ResolveHub_Web/seed.php
require_once __DIR__ . '/config.php';
$pdo = db();
ensure_schema($pdo);

// 1. Seed Barangay_resident
$pwd = password_hash('password123', PASSWORD_DEFAULT);
$stmtRes = $pdo->prepare('INSERT INTO Barangay_resident(full_name, phone_number, email, password, address) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE full_name=VALUES(full_name)');
$stmtRes->execute(['Juan Dela Cruz', '0912 345 6789', 'juan.delacruz@barangay.gov.ph', $pwd, 'Purok 3, Main Road, Poblacion']);
$residentId = (int)$pdo->lastInsertId() ?: (int)$pdo->query("SELECT resident_id FROM Barangay_resident WHERE email='juan.delacruz@barangay.gov.ph'")->fetchColumn();

// 2. Seed Barangay_staff
$stmtStaff = $pdo->prepare('INSERT INTO Barangay_staff(full_name, position, phone_number, email, password) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE full_name=VALUES(full_name)');
$stmtStaff->execute(['Maria Santos', 'Barangay Verification Officer', '0912 345 6788', 'maria.santos@barangay.gov.ph', $pwd]);
$staffId = (int)$pdo->lastInsertId() ?: (int)$pdo->query("SELECT staff_id FROM Barangay_staff WHERE email='maria.santos@barangay.gov.ph'")->fetchColumn();

// 3. Seed Barangay_official
$stmtOff = $pdo->prepare('INSERT INTO Barangay_official(full_name, position, phone_number, email, password) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE full_name=VALUES(full_name)');
$stmtOff->execute(['Pedro Reyes', 'Barangay Captain', '0912 345 6787', 'pedro.reyes@barangay.gov.ph', $pwd]);
$officialId = (int)$pdo->lastInsertId() ?: (int)$pdo->query("SELECT official_id FROM Barangay_official WHERE email='pedro.reyes@barangay.gov.ph'")->fetchColumn();

// 4. Seed Response_personnel across Category Specializations
$stmtResp = $pdo->prepare('INSERT INTO Response_personnel(full_name, position, phone_number, email, password) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE full_name=VALUES(full_name), position=VALUES(position)');
$seedResponders = [
    ['Kyle Martin', 'Road Issue & Drainage Specialist', '0912 345 6785', 'kyle.martin@brgy.gov.ph'],
    ['Mark Anthony Santos', 'Street Light & Electrical Specialist', '0912 345 6786', 'mark.santos@brgy.gov.ph'],
    ['Joseph Fernandez', 'Sanitation & Garbage Management', '0912 345 6787', 'joseph.fernandez@brgy.gov.ph'],
    ['Ramon Reyes', 'Flooding & Drainage Control', '0912 345 6788', 'ramon.reyes@brgy.gov.ph'],
    ['Pedro Rescue', 'Public Safety & Emergency Unit', '0912 345 6789', 'pedro.rescue@brgy.gov.ph'],
    ['Danilo Perez', 'Water Supply & Plumbing Specialist', '0912 345 6790', 'danilo.perez@brgy.gov.ph'],
];
foreach ($seedResponders as $sResp) {
    $stmtResp->execute([$sResp[0], $sResp[1], $sResp[2], $sResp[3], $pwd]);
}
$personnelId = (int)$pdo->query("SELECT personnel_id FROM Response_personnel WHERE email='kyle.martin@brgy.gov.ph' OR email='mark.santos@brgy.gov.ph' LIMIT 1")->fetchColumn();

// 5. Seed System_administrator
$pwdAdmin = password_hash('admin123', PASSWORD_DEFAULT);
$stmtAdmin = $pdo->prepare('INSERT INTO System_administrator(full_name, username, email, password) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE full_name=VALUES(full_name)');
$stmtAdmin->execute(['System Admin', 'admin', 'admin@resolvehub.com', $pwdAdmin]);
$adminId = (int)$pdo->lastInsertId() ?: (int)$pdo->query("SELECT admin_id FROM System_administrator WHERE email='admin@resolvehub.com'")->fetchColumn();

// 6. Seed Locations
if ((int)$pdo->query('SELECT COUNT(*) FROM location')->fetchColumn() === 0) {
    $stmtLoc = $pdo->prepare('INSERT INTO location(name, type, latitude, longitude, description) VALUES (?, ?, ?, ?, ?)');
    $stmtLoc->execute(['Barangay Ganayon Hall', 'Government', 8.654210, 126.099200, 'Central Administrative Hall of Barangay Ganayon, Lianga, Surigao del Sur']);
    $stmtLoc->execute(['Ganayon Elementary School', 'Education', 8.654800, 126.098800, 'Public Primary School in Barangay Ganayon, Lianga']);
    $stmtLoc->execute(['Ganayon Covered Court', 'Recreation', 8.654518, 126.099873, 'Community Sports & Evacuation Center, Barangay Ganayon']);
    $stmtLoc->execute(['Ganayon Health Station', 'Health', 8.653800, 126.100500, 'Community Medical & Health Station, Barangay Ganayon']);
}

// 7. Seed Reports
if ((int)$pdo->query('SELECT COUNT(*) FROM reports')->fetchColumn() === 0) {
    $stmtRep = $pdo->prepare('INSERT INTO reports(resident_id, staff_id, official_id, personnel_id, title, description, category, location, latitude, longitude, is_verified, verified_by, verified_at, status, priority, urgency_notes, proof_of_resolution) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');

    // Report 1: Verified, High Priority, Assigned, In Progress
    $stmtRep->execute([$residentId, $staffId, $officialId, $personnelId, 'Hazardous Pothole on Main Highway', 'Large pothole near Ganayon elementary school gate causing traffic risk.', 'Road Issue', 'Purok 3, Barangay Ganayon, Lianga', 8.654518, 126.099873, 1, $staffId, date('Y-m-d H:i:s'), 'In Progress', 'High', 'High urgency: location is directly in front of primary school gate.', null]);
    $r1 = (int)$pdo->lastInsertId();

    // Report 2: Pending Staff Verification
    $stmtRep->execute([$residentId, null, null, null, 'Broken Streetlight at Dark Corner', 'Broken streetlight causing dark, unsafe road conditions at night.', 'Street Light', 'Purok 2, Barangay Ganayon, Lianga', 8.654800, 126.098800, 0, null, null, 'Pending', 'Medium', null, null]);
    $r2 = (int)$pdo->lastInsertId();

    // Report 3: Verified, Resolved with Proof of Resolution
    $stmtRep->execute([$residentId, $staffId, $officialId, $personnelId, 'Garbage Accumulation near Alley', 'Uncollected waste piling up along corner alley after recent market day.', 'Sanitation', 'Purok 1 Market Alley, Barangay Ganayon, Lianga', 8.653800, 126.100500, 1, $staffId, date('Y-m-d H:i:s'), 'Resolved', 'Normal', 'Routine clearing requested.', 'assets/logo.png']);
    $r3 = (int)$pdo->lastInsertId();

    // 8. Seed Attachments
    $stmtAtt = $pdo->prepare('INSERT INTO attachments(report_id, file_name, file_path, file_type, attachment_type) VALUES (?, ?, ?, ?, ?)');
    $stmtAtt->execute([$r1, 'pothole_initial_photo.jpg', 'assets/brand-mark.png', 'image/jpeg', 'Initial Evidence']);
    $stmtAtt->execute([$r3, 'garbage_initial_photo.jpg', 'assets/brand-mark.png', 'image/jpeg', 'Initial Evidence']);
    $stmtAtt->execute([$r3, 'garbage_resolution_proof.jpg', 'assets/logo.png', 'image/png', 'Proof of Resolution']);
}

// 9. Seed Announcements
if ((int)$pdo->query('SELECT COUNT(*) FROM Announcements')->fetchColumn() === 0) {
    $stmtAnn = $pdo->prepare('INSERT INTO Announcements(staff_id, title, message, category, schedule_date, schedule_time) VALUES (?, ?, ?, ?, ?, ?)');
    $stmtAnn->execute([$staffId, 'Barangay Clean-Up Drive', 'Join us this Saturday for our monthly barangay-wide sanitation & clean-up drive.', 'Community Event', date('Y-m-d', strtotime('+3 days')), '08:00:00']);
    $stmtAnn->execute([$staffId, 'Free Medical & Dental Mission', 'Free medical checkup and consultation at the Barangay Health Center.', 'Health Mission', date('Y-m-d', strtotime('+7 days')), '09:00:00']);
}

// 10. Seed Tasks
if ((int)$pdo->query('SELECT COUNT(*) FROM task')->fetchColumn() === 0) {
    $stmtTask = $pdo->prepare('INSERT INTO task(personnel_id, assigned_by, task_description, status, dae_date) VALUES (?, ?, ?, ?, ?)');
    $stmtTask->execute([$personnelId, $officialId, 'Inspect and repair asphalt on Main Road pothole.', 'In Progress', date('Y-m-d', strtotime('+2 days'))]);
    $stmtTask->execute([$personnelId, $officialId, 'Clear drainage blockage at Purok 5 Creek.', 'Pending', date('Y-m-d', strtotime('+4 days'))]);
}

// 11. Seed Notifications
if ((int)$pdo->query('SELECT COUNT(*) FROM notification')->fetchColumn() === 0) {
    $stmtNotif = $pdo->prepare('INSERT INTO notification(user_id, message, type, is_read) VALUES (?, ?, ?, ?)');
    $stmtNotif->execute([$residentId, 'Your report regarding Hazardous Pothole has been verified by Barangay Staff and assigned for resolution.', 'Report Status', 0]);
    $stmtNotif->execute([$residentId, 'Barangay Clean-Up Drive announcement posted.', 'Announcement', 0]);
}

$pdo->prepare('INSERT INTO system_logs(action,user_email) VALUES (?,?)')->execute(['Seed ERD Database Completed', 'system@resolvehub.com']);

echo '<!doctype html><html><head><meta charset="utf-8"><title>ResolveHub ERD Seed</title><style>body{font-family:sans-serif;max-width:650px;margin:40px auto;padding:24px;line-height:1.6;color:#1e293b;background:#f8fafc}.card{background:#fff;border:1px solid #e2e8f0;padding:28px;border-radius:12px;box-shadow:0 4px 12px rgba(0,0,0,0.05)}.btn{display:inline-block;background:#2563eb;color:#fff;padding:12px 20px;border-radius:8px;text-decoration:none;font-weight:bold;margin-top:15px}code{background:#f1f5f9;padding:3px 7px;border-radius:4px;font-size:13px}</style></head><body>';
echo '<div class="card"><h2 style="color:#2563eb;margin-top:0">✓ ERD Database Schema & Seed Complete</h2><p>Verification, Prioritization, Assignment, and Proof of Resolution workflows have been initialized.</p><ul>';
echo '<li><b>Barangay_resident:</b> <code>juan.delacruz@barangay.gov.ph</code> / <code>password123</code></li>';
echo '<li><b>Barangay_staff:</b> <code>maria.santos@barangay.gov.ph</code> / <code>password123</code></li>';
echo '<li><b>Barangay_official:</b> <code>pedro.reyes@barangay.gov.ph</code> / <code>password123</code></li>';
echo '<li><b>Response_personnel:</b> <code>mark.santos@brgy.gov.ph</code> / <code>password123</code></li>';
echo '<li><b>System_administrator:</b> <code>admin@resolvehub.com</code> / <code>admin123</code></li>';
echo '</ul><a class="btn" href="index.php?page=login">Launch ResolveHub Web &rarr;</a></div></body></html>';
