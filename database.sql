CREATE DATABASE IF NOT EXISTS resolvehub CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE resolvehub;

-- 1. Barangay_resident
CREATE TABLE IF NOT EXISTS Barangay_resident (
  resident_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  full_name VARCHAR(120) NOT NULL,
  phone_number VARCHAR(40) NOT NULL DEFAULT '',
  email VARCHAR(190) NOT NULL UNIQUE,
  password VARCHAR(255) NOT NULL,
  address VARCHAR(255) NOT NULL DEFAULT '',
  profile_photo VARCHAR(255) NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 2. Barangay_staff
CREATE TABLE IF NOT EXISTS Barangay_staff (
  staff_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  full_name VARCHAR(120) NOT NULL,
  position VARCHAR(120) NOT NULL DEFAULT 'Barangay Staff',
  phone_number VARCHAR(40) NOT NULL DEFAULT '',
  email VARCHAR(190) NOT NULL UNIQUE,
  password VARCHAR(255) NOT NULL,
  profile_photo VARCHAR(255) NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 3. Barangay_official
CREATE TABLE IF NOT EXISTS Barangay_official (
  official_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  full_name VARCHAR(120) NOT NULL,
  position VARCHAR(120) NOT NULL DEFAULT 'Barangay Official',
  phone_number VARCHAR(40) NOT NULL DEFAULT '',
  email VARCHAR(190) NOT NULL UNIQUE,
  password VARCHAR(255) NOT NULL,
  profile_photo VARCHAR(255) NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 4. Response_personnel
CREATE TABLE IF NOT EXISTS Response_personnel (
  personnel_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  full_name VARCHAR(120) NOT NULL,
  position VARCHAR(120) NOT NULL DEFAULT 'Response Personnel',
  phone_number VARCHAR(40) NOT NULL DEFAULT '',
  email VARCHAR(190) NOT NULL UNIQUE,
  password VARCHAR(255) NOT NULL,
  profile_photo VARCHAR(255) NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 5. System_administrator
CREATE TABLE IF NOT EXISTS System_administrator (
  admin_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  full_name VARCHAR(120) NOT NULL,
  username VARCHAR(80) NOT NULL UNIQUE,
  email VARCHAR(190) NOT NULL UNIQUE,
  password VARCHAR(255) NOT NULL,
  profile_photo VARCHAR(255) NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 6. reports
CREATE TABLE IF NOT EXISTS reports (
  report_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  resident_id INT UNSIGNED NULL,
  staff_id INT UNSIGNED NULL,
  official_id INT UNSIGNED NULL,
  personnel_id INT UNSIGNED NULL,
  title VARCHAR(180) NOT NULL DEFAULT 'Community Issue',
  description TEXT NOT NULL,
  category VARCHAR(80) NOT NULL,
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
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_rep_resident FOREIGN KEY (resident_id) REFERENCES Barangay_resident(resident_id) ON DELETE SET NULL,
  CONSTRAINT fk_rep_staff FOREIGN KEY (staff_id) REFERENCES Barangay_staff(staff_id) ON DELETE SET NULL,
  CONSTRAINT fk_rep_official FOREIGN KEY (official_id) REFERENCES Barangay_official(official_id) ON DELETE SET NULL,
  CONSTRAINT fk_rep_personnel FOREIGN KEY (personnel_id) REFERENCES Response_personnel(personnel_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- 7. attachments
CREATE TABLE IF NOT EXISTS attachments (
  attachment_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  report_id INT UNSIGNED NOT NULL,
  file_name VARCHAR(255) NOT NULL,
  file_path VARCHAR(255) NOT NULL,
  file_type VARCHAR(80) NOT NULL,
  attachment_type ENUM('Initial Evidence', 'Proof of Resolution') NOT NULL DEFAULT 'Initial Evidence',
  uploaded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_att_report FOREIGN KEY (report_id) REFERENCES reports(report_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 8. Announcements
CREATE TABLE IF NOT EXISTS Announcements (
  announcement_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  staff_id INT UNSIGNED NULL,
  title VARCHAR(180) NOT NULL,
  message TEXT NOT NULL,
  category VARCHAR(80) NOT NULL DEFAULT 'General',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  schedule_date DATE NULL,
  schedule_time TIME NULL,
  CONSTRAINT fk_ann_staff FOREIGN KEY (staff_id) REFERENCES Barangay_staff(staff_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- 9. task
CREATE TABLE IF NOT EXISTS task (
  task_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  personnel_id INT UNSIGNED NULL,
  assigned_by INT UNSIGNED NULL,
  task_description TEXT NOT NULL,
  status VARCHAR(40) NOT NULL DEFAULT 'Pending',
  dae_date DATE NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_task_personnel FOREIGN KEY (personnel_id) REFERENCES Response_personnel(personnel_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 10. notification
CREATE TABLE IF NOT EXISTS notification (
  notification_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NULL,
  message TEXT NOT NULL,
  type VARCHAR(40) NOT NULL DEFAULT 'Report',
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 11. location
CREATE TABLE IF NOT EXISTS location (
  location_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(180) NOT NULL,
  type VARCHAR(80) NOT NULL,
  latitude DECIMAL(10, 8) NOT NULL,
  longitude DECIMAL(11, 8) NOT NULL,
  description TEXT NULL
) ENGINE=InnoDB;

-- System Audit Logs
CREATE TABLE IF NOT EXISTS system_logs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  action VARCHAR(255) NOT NULL,
  user_email VARCHAR(190) NOT NULL DEFAULT '',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
