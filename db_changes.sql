ALTER TABLE student_fee_bal
ADD COLUMN last_action VARCHAR(50) NULL,
ADD COLUMN last_action_details VARCHAR(255) NULL;

Added_column - student_fee_bal.last_update
Added_column - date_registered


CREATE TABLE `hods` (
  `hod_id` int(11) NOT NULL,
  `hod_name` varchar(255) NOT NULL,
  `email` varchar(255) DEFAULT NULL,
  `phone_no` varchar(20) DEFAULT NULL,
  `status` tinyint(1) NOT NULL DEFAULT 1,
  `dept_id` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `current` tinyint(1) DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;



ALTER TABLE programme_module
ADD COLUMN dept_id INT NULL AFTER programme_id;

CREATE TABLE departments (
    dept_id INT AUTO_INCREMENT PRIMARY KEY,
    dept_name VARCHAR(255) NOT NULL UNIQUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;



CREATE TABLE IF NOT EXISTS status_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    request_id INT NOT NULL,
    actor_type VARCHAR(30) NOT NULL,
    actor_id INT NULL,
    actor_name VARCHAR(150) NOT NULL,
    old_status VARCHAR(50) NULL,
    new_status VARCHAR(50) NOT NULL,
    notes TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_request_id (request_id),
    INDEX idx_actor (actor_type, actor_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


CREATE TABLE `missing_marks_requests` (
  `id` int(11) NOT NULL,
  `admission_no` varchar(50) NOT NULL,
  `unit_code` varchar(20) NOT NULL,
  `unit_name` varchar(100) NOT NULL,
  `semester` varchar(20) NOT NULL,
  `dept_id` int(11) DEFAULT NULL,
  `academic_year` varchar(20) NOT NULL,
  `reason` text DEFAULT NULL,
  `status` enum('pending','under review','approved','rejected','escalated') DEFAULT 'pending',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `student_attended_notice_at` datetime DEFAULT NULL,
  `escalated_at` datetime DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;


CREATE TABLE `lecturer_missing_mark_remarks` (
  `id` int(11) NOT NULL,
  `request_id` int(11) NOT NULL,
  `lecturer_id` int(11) DEFAULT NULL,
  `author` varchar(150) NOT NULL,
  `remark` text NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

Updated table faculty to match the existing current schools.
