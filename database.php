<?php
declare(strict_types=1);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$host = '127.0.0.1';
$username = 'root';
$password = '';
$database = 'edunova_db';
$port = filter_var(getenv('EDUNOVA_DB_PORT') ?: '3306', FILTER_VALIDATE_INT);

if ($port === false) {
    throw new mysqli_sql_exception('EDUNOVA_DB_PORT must be a valid TCP port.');
}

$setupConnection = new mysqli($host, $username, $password, '', $port);
$setupConnection->set_charset('utf8mb4');
$setupConnection->query(
    "CREATE DATABASE IF NOT EXISTS `$database`
     CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
);
$setupConnection->close();

$conn = new mysqli($host, $username, $password, $database, $port);
$conn->set_charset('utf8mb4');

$conn->query(
    "CREATE TABLE IF NOT EXISTS users (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        name VARCHAR(100) NOT NULL,
        email VARCHAR(254) NOT NULL UNIQUE,
        employee_code VARCHAR(24) NULL UNIQUE,
        role ENUM('admin', 'manager', 'employee') NOT NULL DEFAULT 'employee',
        department VARCHAR(80) NOT NULL DEFAULT '',
        job_title VARCHAR(100) NOT NULL DEFAULT '',
        password_hash VARCHAR(255) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

$conn->query(
    "CREATE TABLE IF NOT EXISTS departments (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(80) NOT NULL UNIQUE,
        location VARCHAR(120) NOT NULL DEFAULT '',
        head_name VARCHAR(100) NOT NULL DEFAULT '',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

$departmentCount = (int) $conn->query(
    'SELECT COUNT(*) AS total FROM departments'
)->fetch_assoc()['total'];

if ($departmentCount === 0) {
    $defaultDepartments = [
        ['Administration', '', ''],
        ['Human Resources', '', ''],
        ['Finance', '', ''],
        ['Sales', '', ''],
        ['Operations', '', ''],
    ];
    $departmentStatement = $conn->prepare(
        'INSERT INTO departments (name, location, head_name) VALUES (?, ?, ?)'
    );

    foreach ($defaultDepartments as [$name, $location, $headName]) {
        $departmentStatement->bind_param('sss', $name, $location, $headName);
        $departmentStatement->execute();
    }
}

$conn->query(
    "CREATE TABLE IF NOT EXISTS employees (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        employee_code VARCHAR(24) NULL UNIQUE,
        full_name VARCHAR(100) NOT NULL,
        email VARCHAR(254) NOT NULL UNIQUE,
        department VARCHAR(80) NOT NULL,
        job_title VARCHAR(100) NOT NULL,
        employment_type ENUM('Full-time', 'Part-time', 'Contract') NOT NULL DEFAULT 'Full-time',
        status ENUM('Active', 'On leave', 'Inactive') NOT NULL DEFAULT 'Active',
        start_date DATE NULL,
        phone VARCHAR(30) NOT NULL DEFAULT '',
        created_by BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_employees_department (department),
        CONSTRAINT fk_employees_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

$conn->query(
    "CREATE TABLE IF NOT EXISTS attendance (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        employee_id BIGINT UNSIGNED NOT NULL,
        work_date DATE NOT NULL,
        status ENUM('Present', 'Absent', 'Remote', 'Leave') NOT NULL DEFAULT 'Present',
        check_in TIME NULL,
        check_out TIME NULL,
        notes VARCHAR(255) NOT NULL DEFAULT '',
        recorded_by BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_attendance_day (employee_id, work_date),
        CONSTRAINT fk_attendance_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
        CONSTRAINT fk_attendance_recorder FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
