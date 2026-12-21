<?php
declare(strict_types=1);

$remember = $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['remember']);
session_set_cookie_params([
    'lifetime' => $remember ? 60 * 60 * 24 * 30 : 0,
    'path' => '/',
    'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

function escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirectTo(string $location): void
{
    header('Location: ' . $location);
    exit;
}

function signIn(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['user_name'] = $user['name'];
    $_SESSION['user_email'] = $user['email'];
    $_SESSION['employee_code'] = $user['employee_code'];
    $_SESSION['role'] = $user['role'];
}

$error = '';
$notice = (string) ($_SESSION['flash'] ?? '');
unset($_SESSION['flash']);
$databaseReady = false;
$accountCount = 0;
$employees = [];
$departments = [];
$attendance = [];
$employeeCount = 0;
$departmentCount = 0;
$presentToday = 0;
$leaveToday = 0;
$view = $_GET['view'] ?? 'overview';

if (!in_array($view, ['overview', 'employees', 'departments', 'attendance'], true)) {
    $view = 'overview';
}

try {
    require __DIR__ . '/database.php';
    $databaseReady = true;
    $accountCount = (int) $conn->query('SELECT COUNT(*) AS total FROM users')->fetch_assoc()['total'];

    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = $_POST['action'] ?? '';
        $postedToken = $_POST['csrf_token'] ?? '';

        if (!is_string($postedToken) || !hash_equals($_SESSION['csrf_token'], $postedToken)) {
            $error = 'Your session expired. Please try again.';
        } elseif ($action === 'logout') {
            $_SESSION = [];
            session_regenerate_id(true);
            redirectTo('index.php');
        } elseif ($action === 'setup' && $accountCount === 0) {
            $name = trim((string) ($_POST['name'] ?? ''));
            $email = trim((string) ($_POST['email'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');

            if ($name === '' || strlen($name) > 100) {
                $error = 'Enter your name (up to 100 characters).';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
                $error = 'Enter a valid email address.';
            } elseif (strlen($password) < 8) {
                $error = 'Choose a password with at least 8 characters.';
            } else {
                $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                $statement = $conn->prepare(
                    "INSERT INTO users (name, email, role, department, job_title, password_hash)
                     VALUES (?, ?, 'admin', 'Leadership', 'Administrator', ?)"
                );
                $statement->bind_param('sss', $name, $email, $passwordHash);
                $statement->execute();
                $userId = (int) $conn->insert_id;
                $employeeCode = 'ADM' . str_pad((string) $userId, 5, '0', STR_PAD_LEFT);
                $update = $conn->prepare('UPDATE users SET employee_code = ? WHERE id = ?');
                $update->bind_param('si', $employeeCode, $userId);
                $update->execute();

                signIn([
                    'id' => $userId,
                    'name' => $name,
                    'email' => $email,
                    'employee_code' => $employeeCode,
                    'role' => 'admin',
                ]);
                $_SESSION['flash'] = 'Workspace created. Your administrator ID is ' . $employeeCode . '.';
                redirectTo('index.php');
            }
        } elseif ($action === 'login') {
            $identity = trim((string) ($_POST['identity'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');

            if ($accountCount === 0) {
                $error = 'Create the workspace administrator account first.';
            } elseif ($identity === '' || $password === '') {
                $error = 'Enter your employee ID or email and password.';
            } else {
                $statement = $conn->prepare(
                    'SELECT id, name, email, employee_code, role, password_hash
                     FROM users WHERE employee_code = ? OR email = ? LIMIT 1'
                );
                $statement->bind_param('ss', $identity, $identity);
                $statement->execute();
                $user = $statement->get_result()->fetch_assoc();

                if ($user && password_verify($password, $user['password_hash'])) {
                    signIn($user);
                    redirectTo('index.php');
                }

                $error = 'The employee ID/email or password is incorrect.';
            }
        } elseif ($action === 'add_department' && ($_SESSION['role'] ?? '') === 'admin') {
            $name = trim((string) ($_POST['name'] ?? ''));
            $location = trim((string) ($_POST['location'] ?? ''));
            $headName = trim((string) ($_POST['head_name'] ?? ''));

            if ($name === '' || strlen($name) > 80) {
                $error = 'Enter a department name.';
            } else {
                $statement = $conn->prepare(
                    'INSERT INTO departments (name, location, head_name) VALUES (?, ?, ?)'
                );
                $statement->bind_param('sss', $name, $location, $headName);
                try {
                    $statement->execute();
                    $_SESSION['flash'] = 'Department added: ' . $name . '.';
                    redirectTo('index.php?view=departments');
                } catch (mysqli_sql_exception $exception) {
                    $error = $exception->getCode() === 1062
                        ? 'A department with that name already exists.'
                        : 'The department could not be saved.';
                }
            }
            $view = 'departments';
        } elseif ($action === 'delete_department' && ($_SESSION['role'] ?? '') === 'admin') {
            $departmentId = filter_var($_POST['department_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$departmentId || $departmentId < 1) {
                $error = 'Select a valid department.';
            } else {
                $statement = $conn->prepare('DELETE FROM departments WHERE id = ?');
                $statement->bind_param('i', $departmentId);
                $statement->execute();
                $_SESSION['flash'] = $statement->affected_rows ? 'Department deleted.' : 'Department not found.';
                redirectTo('index.php?view=departments');
            }
        } elseif ($action === 'add_employee' && isset($_SESSION['user_id'])) {
            $fullName = trim((string) ($_POST['full_name'] ?? ''));
            $email = trim((string) ($_POST['email'] ?? ''));
            $department = trim((string) ($_POST['department'] ?? ''));
            $jobTitle = trim((string) ($_POST['job_title'] ?? ''));
            $employmentType = (string) ($_POST['employment_type'] ?? 'Full-time');
            $status = (string) ($_POST['status'] ?? 'Active');
            $startDate = trim((string) ($_POST['start_date'] ?? ''));
            $phone = trim((string) ($_POST['phone'] ?? ''));

            if ($fullName === '' || $email === '' || $department === '' || $jobTitle === '') {
                $error = 'Complete the employee name, email, department, and job title.';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error = 'Enter a valid employee email address.';
            } elseif (!in_array($employmentType, ['Full-time', 'Part-time', 'Contract'], true)) {
                $error = 'Select a valid employment type.';
            } elseif (!in_array($status, ['Active', 'On leave', 'Inactive'], true)) {
                $error = 'Select a valid employee status.';
            } else {
                $creatorId = (int) $_SESSION['user_id'];
                $startDateValue = $startDate === '' ? null : $startDate;
                $statement = $conn->prepare(
                    'INSERT INTO employees
                     (full_name, email, department, job_title, employment_type, status, start_date, phone, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $statement->bind_param(
                    'ssssssssi',
                    $fullName,
                    $email,
                    $department,
                    $jobTitle,
                    $employmentType,
                    $status,
                    $startDateValue,
                    $phone,
                    $creatorId
                );
                try {
                    $statement->execute();
                    $employeeId = (int) $conn->insert_id;
                    $employeeCode = 'EMP' . str_pad((string) $employeeId, 5, '0', STR_PAD_LEFT);
                    $update = $conn->prepare('UPDATE employees SET employee_code = ? WHERE id = ?');
                    $update->bind_param('si', $employeeCode, $employeeId);
                    $update->execute();
                    $_SESSION['flash'] = 'Employee added. Employee ID: ' . $employeeCode . '.';
                    redirectTo('index.php?view=employees');
                } catch (mysqli_sql_exception $exception) {
                    $error = $exception->getCode() === 1062
                        ? 'An employee with that email already exists.'
                        : 'The employee could not be saved.';
                }
            }
            $view = 'employees';
        } elseif ($action === 'delete_employee' && ($_SESSION['role'] ?? '') === 'admin') {
            $employeeId = filter_var($_POST['employee_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$employeeId || $employeeId < 1) {
                $error = 'Select a valid employee.';
            } else {
                $statement = $conn->prepare('DELETE FROM employees WHERE id = ?');
                $statement->bind_param('i', $employeeId);
                $statement->execute();
                $_SESSION['flash'] = $statement->affected_rows ? 'Employee deleted.' : 'Employee not found.';
                redirectTo('index.php?view=employees');
            }
        } elseif ($action === 'record_attendance' && isset($_SESSION['user_id'])) {
            $employeeId = filter_var($_POST['employee_id'] ?? null, FILTER_VALIDATE_INT);
            $workDate = trim((string) ($_POST['work_date'] ?? ''));
            $status = (string) ($_POST['status'] ?? 'Present');
            $checkIn = trim((string) ($_POST['check_in'] ?? ''));
            $checkOut = trim((string) ($_POST['check_out'] ?? ''));
            $notes = trim((string) ($_POST['notes'] ?? ''));

            if (!$employeeId || $workDate === '') {
                $error = 'Select an employee and date.';
            } elseif (!in_array($status, ['Present', 'Absent', 'Remote', 'Leave'], true)) {
                $error = 'Select a valid attendance status.';
            } else {
                $checkInValue = $checkIn === '' ? null : $checkIn;
                $checkOutValue = $checkOut === '' ? null : $checkOut;
                $recorderId = (int) $_SESSION['user_id'];
                $statement = $conn->prepare(
                    'INSERT INTO attendance
                     (employee_id, work_date, status, check_in, check_out, notes, recorded_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE status = VALUES(status), check_in = VALUES(check_in),
                     check_out = VALUES(check_out), notes = VALUES(notes), recorded_by = VALUES(recorded_by)'
                );
                $statement->bind_param(
                    'isssssi',
                    $employeeId,
                    $workDate,
                    $status,
                    $checkInValue,
                    $checkOutValue,
                    $notes,
                    $recorderId
                );
                $statement->execute();
                $_SESSION['flash'] = 'Attendance saved.';
                redirectTo('index.php?view=attendance');
            }
            $view = 'attendance';
        } else {
            $error = 'That request could not be completed.';
        }
    }

    if (isset($_SESSION['user_id'])) {
        $currentUserId = (int) $_SESSION['user_id'];
        $statement = $conn->prepare(
            'SELECT id, name, email, employee_code, role, department, job_title
             FROM users WHERE id = ? LIMIT 1'
        );
        $statement->bind_param('i', $currentUserId);
        $statement->execute();
        $currentUser = $statement->get_result()->fetch_assoc();

        if (!$currentUser) {
            $_SESSION = [];
            session_regenerate_id(true);
            redirectTo('index.php');
        }

        $employeeCount = (int) $conn->query('SELECT COUNT(*) AS total FROM employees')->fetch_assoc()['total'];
        $departmentCount = (int) $conn->query('SELECT COUNT(*) AS total FROM departments')->fetch_assoc()['total'];
        $today = date('Y-m-d');
        $presentToday = (int) $conn->query(
            "SELECT COUNT(*) AS total FROM attendance
             WHERE work_date = '$today' AND status IN ('Present', 'Remote')"
        )->fetch_assoc()['total'];
        $leaveToday = (int) $conn->query(
            "SELECT COUNT(*) AS total FROM attendance
             WHERE work_date = '$today' AND status = 'Leave'"
        )->fetch_assoc()['total'];

        $employeeResult = $conn->query(
            'SELECT id, employee_code, full_name, email, department, job_title,
                    employment_type, status, start_date, phone
             FROM employees ORDER BY created_at DESC'
        );
        while ($row = $employeeResult->fetch_assoc()) {
            $employees[] = $row;
        }

        $departmentResult = $conn->query(
            'SELECT id, name, location, head_name, created_at
             FROM departments ORDER BY name'
        );
        while ($row = $departmentResult->fetch_assoc()) {
            $departments[] = $row;
        }

        $attendanceResult = $conn->query(
            'SELECT a.id, a.work_date, a.status, a.check_in, a.check_out, a.notes,
                    e.full_name, e.employee_code
             FROM attendance a
             JOIN employees e ON e.id = a.employee_id
             ORDER BY a.work_date DESC, a.id DESC LIMIT 100'
        );
        while ($row = $attendanceResult->fetch_assoc()) {
            $attendance[] = $row;
        }
    }
} catch (Throwable $exception) {
    $databaseReady = false;
    $error = 'Database connection failed: ' . $exception->getMessage();
}

$loggedIn = isset($_SESSION['user_id']);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>EduNova | People Operations</title>
    <meta name="theme-color" content="#102a43">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&family=Newsreader:opsz,wght@6..72,600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="styles.css">
</head>
<body>
<?php if (!$loggedIn): ?>
    <main class="auth-shell">
        <section class="auth-story">
            <div class="story-grid" aria-hidden="true"></div>
            <div class="brand brand-light">
                <span class="brand-symbol"><i></i><i></i><i></i></span>
                <span>EduNova</span>
            </div>
            <div class="story-copy">
                <p class="story-kicker">PEOPLE, CLARITY, GROWTH</p>
                <h1>Build a better<br><em>workplace.</em></h1>
                <p>One calm workspace for people, teams, departments, and attendance.</p>
            </div>
            <div class="story-footer">
                <span>People Operations</span>
                <span>New workspace</span>
            </div>
        </section>

        <section class="auth-form-panel">
            <div class="auth-form-wrap">
                <div class="mobile-brand brand">
                    <span class="brand-symbol"><i></i><i></i><i></i></span>
                    <span>EduNova</span>
                </div>
                <?php if ($notice !== ''): ?>
                    <div class="notice"><?= escape($notice) ?></div>
                <?php endif; ?>
                <?php if ($error !== ''): ?>
                    <div class="alert"><?= escape($error) ?></div>
                <?php endif; ?>

                <?php if ($databaseReady && $accountCount === 0): ?>
                    <p class="form-kicker">INITIAL SETUP</p>
                    <h2>Create your workspace</h2>
                    <p class="form-subtitle">Set the first administrator account for EduNova.</p>
                    <form method="post" class="form-stack">
                        <input type="hidden" name="action" value="setup">
                        <input type="hidden" name="csrf_token" value="<?= escape($_SESSION['csrf_token']) ?>">
                        <label>Full name
                            <input type="text" name="name" placeholder="Alex Morgan" maxlength="100" required>
                        </label>
                        <label>Work email
                            <input type="email" name="email" placeholder="alex@company.com" maxlength="254" required>
                        </label>
                        <label>Password
                            <input type="password" name="password" placeholder="At least 8 characters" minlength="8" required>
                        </label>
                        <button class="primary-button" type="submit">Create workspace <span>→</span></button>
                    </form>
                <?php elseif ($databaseReady): ?>
                    <p class="form-kicker">WELCOME BACK</p>
                    <h2>Sign in to EduNova</h2>
                    <p class="form-subtitle">Use your employee ID or work email.</p>
                    <form method="post" class="form-stack">
                        <input type="hidden" name="action" value="login">
                        <input type="hidden" name="csrf_token" value="<?= escape($_SESSION['csrf_token']) ?>">
                        <label>Employee ID or email
                            <input type="text" name="identity" placeholder="EMP00001 or name@company.com" maxlength="254" required>
                        </label>
                        <label>Password
                            <input type="password" name="password" placeholder="Enter your password" required>
                        </label>
                        <label class="remember-row">
                            <input type="checkbox" name="remember">
                            <span>Keep me signed in</span>
                        </label>
                        <button class="primary-button" type="submit">Sign in <span>→</span></button>
                    </form>
                <?php endif; ?>
            </div>
        </section>
    </main>
<?php else: ?>
    <main class="portal">
        <aside class="sidebar">
            <div class="brand brand-dark">
                <span class="brand-symbol"><i></i><i></i><i></i></span>
                <span>EduNova</span>
            </div>
            <nav class="main-nav" aria-label="Main navigation">
                <a class="<?= $view === 'overview' ? 'active' : '' ?>" href="index.php?view=overview">
                    <span class="nav-icon">⌂</span><span>Overview</span>
                </a>
                <a class="<?= $view === 'employees' ? 'active' : '' ?>" href="index.php?view=employees">
                    <span class="nav-icon">♙</span><span>Employees</span>
                </a>
                <a class="<?= $view === 'departments' ? 'active' : '' ?>" href="index.php?view=departments">
                    <span class="nav-icon">◇</span><span>Departments</span>
                </a>
                <a class="<?= $view === 'attendance' ? 'active' : '' ?>" href="index.php?view=attendance">
                    <span class="nav-icon">◷</span><span>Attendance</span>
                </a>
            </nav>
            <div class="sidebar-footer">
                <div class="profile-avatar"><?= escape(strtoupper(substr($currentUser['name'], 0, 1))) ?></div>
                <div class="profile-copy">
                    <strong><?= escape($currentUser['name']) ?></strong>
                    <span><?= escape($currentUser['role']) ?></span>
                </div>
                <form method="post">
                    <input type="hidden" name="action" value="logout">
                    <input type="hidden" name="csrf_token" value="<?= escape($_SESSION['csrf_token']) ?>">
                    <button class="icon-button" type="submit" title="Sign out">↗</button>
                </form>
            </div>
        </aside>

        <section class="workspace">
            <header class="topbar">
                <button class="menu-button" type="button" aria-label="Open menu">☰</button>
                <div>
                    <p class="date-line"><?= escape(date('l, F j')) ?></p>
                    <h1><?= $view === 'overview' ? 'Good morning, ' . escape(explode(' ', $currentUser['name'])[0]) : ucfirst($view) ?></h1>
                </div>
                <div class="top-actions">
                    <button class="icon-button" type="button" title="Notifications">◌</button>
                    <button class="add-button" type="button" data-open-modal="<?= $view === 'departments' ? 'department' : ($view === 'attendance' ? 'attendance' : 'employee') ?>">
                        <span>＋</span> <?= $view === 'departments' ? 'Department' : ($view === 'attendance' ? 'Record' : 'Employee') ?>
                    </button>
                </div>
            </header>

            <?php if ($notice !== ''): ?>
                <div class="notice portal-notice"><?= escape($notice) ?></div>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <div class="alert portal-alert"><?= escape($error) ?></div>
            <?php endif; ?>

            <div class="workspace-content">
                <?php if ($view === 'overview'): ?>
                    <section class="metric-grid">
                        <article class="metric-card">
                            <div class="metric-icon blue">♙</div>
                            <div><span>Total employees</span><strong><?= $employeeCount ?></strong></div>
                            <small>Active directory</small>
                        </article>
                        <article class="metric-card">
                            <div class="metric-icon green">◇</div>
                            <div><span>Departments</span><strong><?= $departmentCount ?></strong></div>
                            <small>Across the company</small>
                        </article>
                        <article class="metric-card">
                            <div class="metric-icon amber">◷</div>
                            <div><span>Present today</span><strong><?= $presentToday ?></strong></div>
                            <small><?= escape(date('M j')) ?></small>
                        </article>
                        <article class="metric-card">
                            <div class="metric-icon coral">⌁</div>
                            <div><span>On leave</span><strong><?= $leaveToday ?></strong></div>
                            <small>Recorded today</small>
                        </article>
                    </section>

                    <section class="content-grid">
                        <article class="panel recent-panel">
                            <div class="panel-heading">
                                <div><p>Directory</p><h2>Recent employees</h2></div>
                                <a href="index.php?view=employees">View all</a>
                            </div>
                            <div class="table-wrap">
                                <table>
                                    <thead><tr><th>Employee</th><th>Department</th><th>Status</th></tr></thead>
                                    <tbody>
                                    <?php foreach (array_slice($employees, 0, 6) as $employee): ?>
                                        <tr>
                                            <td><div class="person-cell"><span><?= escape(strtoupper(substr($employee['full_name'], 0, 1))) ?></span><div><strong><?= escape($employee['full_name']) ?></strong><small><?= escape($employee['job_title']) ?></small></div></div></td>
                                            <td><?= escape($employee['department']) ?></td>
                                            <td><span class="status <?= strtolower(str_replace(' ', '-', $employee['status'])) ?>"><?= escape($employee['status']) ?></span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <?php if (!$employees): ?>
                                        <tr><td colspan="3" class="empty-state">No employees yet.</td></tr>
                                    <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </article>

                        <article class="panel attendance-panel">
                            <div class="panel-heading">
                                <div><p>Today</p><h2>Attendance</h2></div>
                                <a href="index.php?view=attendance">Details</a>
                            </div>
                            <div class="attendance-ring">
                                <div class="ring" style="--progress: <?= $employeeCount ? min(100, round($presentToday / $employeeCount * 100)) : 0 ?>%">
                                    <div><strong><?= $employeeCount ? min(100, round($presentToday / $employeeCount * 100)) : 0 ?>%</strong><span>present</span></div>
                                </div>
                            </div>
                            <div class="legend">
                                <span><i class="present"></i>Present <strong><?= $presentToday ?></strong></span>
                                <span><i class="leave"></i>Leave <strong><?= $leaveToday ?></strong></span>
                            </div>
                        </article>
                    </section>
                <?php elseif ($view === 'employees'): ?>
                    <section class="panel full-panel">
                        <div class="panel-heading">
                            <div><p>Directory</p><h2>All employees</h2></div>
                            <span class="count-badge"><?= count($employees) ?> people</span>
                        </div>
                        <div class="table-wrap">
                            <table>
                                <thead><tr><th>Employee</th><th>Department</th><th>Type</th><th>Status</th><th></th></tr></thead>
                                <tbody>
                                <?php foreach ($employees as $employee): ?>
                                    <tr>
                                        <td><div class="person-cell"><span><?= escape(strtoupper(substr($employee['full_name'], 0, 1))) ?></span><div><strong><?= escape($employee['full_name']) ?></strong><small><?= escape($employee['employee_code'] ?: 'Pending ID') ?> · <?= escape($employee['email']) ?></small></div></div></td>
                                        <td><strong class="table-title"><?= escape($departmentName = $employee['department']) ?></strong><small class="table-subtitle"><?= escape($employee['job_title']) ?></small></td>
                                        <td><?= escape($employee['employment_type']) ?></td>
                                        <td><span class="status <?= strtolower(str_replace(' ', '-', $employee['status'])) ?>"><?= escape($employee['status']) ?></span></td>
                                        <td>
                                            <?php if ($_SESSION['role'] === 'admin'): ?>
                                                <form method="post" class="inline-form" onsubmit="return confirm('Delete this employee?')">
                                                    <input type="hidden" name="action" value="delete_employee">
                                                    <input type="hidden" name="employee_id" value="<?= (int) $employee['id'] ?>">
                                                    <input type="hidden" name="csrf_token" value="<?= escape($_SESSION['csrf_token']) ?>">
                                                    <button type="submit" class="row-action">Delete</button>
                                                </form>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php if (!$employees): ?>
                                    <tr><td colspan="5" class="empty-state">No employees yet. Add your first employee.</td></tr>
                                <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </section>
                <?php elseif ($view === 'departments'): ?>
                    <section class="department-grid">
                        <?php foreach ($departments as $department): ?>
                            <article class="department-card">
                                <div class="department-symbol">◇</div>
                                <div>
                                    <p>Department</p>
                                    <h2><?= escape($department['name']) ?></h2>
                                    <span><?= escape($department['head_name'] ?: 'No department head') ?></span>
                                </div>
                                <?php if ($_SESSION['role'] === 'admin'): ?>
                                    <form method="post" onsubmit="return confirm('Delete this department?')">
                                        <input type="hidden" name="action" value="delete_department">
                                        <input type="hidden" name="department_id" value="<?= (int) $department['id'] ?>">
                                        <input type="hidden" name="csrf_token" value="<?= escape($_SESSION['csrf_token']) ?>">
                                        <button type="submit" class="row-action">Delete</button>
                                    </form>
                                <?php endif; ?>
                            </article>
                        <?php endforeach; ?>
                        <?php if (!$departments): ?>
                            <div class="panel empty-panel"><h2>No departments yet</h2><p>Add the first department to organize your employees.</p></div>
                        <?php endif; ?>
                    </section>
                <?php elseif ($view === 'attendance'): ?>
                    <section class="panel full-panel">
                        <div class="panel-heading">
                            <div><p>Time tracking</p><h2>Attendance log</h2></div>
                            <span class="count-badge"><?= count($attendance) ?> records</span>
                        </div>
                        <div class="table-wrap">
                            <table>
                                <thead><tr><th>Employee</th><th>Date</th><th>Status</th><th>Check in</th><th>Check out</th><th>Notes</th></tr></thead>
                                <tbody>
                                <?php foreach ($attendance as $record): ?>
                                    <tr>
                                        <td><strong class="table-title"><?= escape($record['full_name']) ?></strong><small class="table-subtitle"><?= escape($record['employee_code'] ?: 'Pending ID') ?></small></td>
                                        <td><?= escape(date('M j, Y', strtotime($record['work_date']))) ?></td>
                                        <td><span class="status <?= strtolower($record['status']) ?>"><?= escape($record['status']) ?></span></td>
                                        <td><?= escape($record['check_in'] ?: '—') ?></td>
                                        <td><?= escape($record['check_out'] ?: '—') ?></td>
                                        <td><?= escape($record['notes'] ?: '—') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php if (!$attendance): ?>
                                    <tr><td colspan="6" class="empty-state">No attendance records yet.</td></tr>
                                <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </section>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <div class="modal-backdrop" id="employeeModal">
        <section class="modal" role="dialog" aria-modal="true" aria-labelledby="employeeModalTitle">
            <button class="modal-close" type="button" data-close-modal aria-label="Close">×</button>
            <p class="form-kicker">NEW PERSON</p>
            <h2 id="employeeModalTitle">Add employee</h2>
            <form method="post" class="form-grid">
                <input type="hidden" name="action" value="add_employee">
                <input type="hidden" name="csrf_token" value="<?= escape($_SESSION['csrf_token']) ?>">
                <label class="wide">Full name<input type="text" name="full_name" maxlength="100" required></label>
                <label class="wide">Work email<input type="email" name="email" maxlength="254" required></label>
                <label>Department<select name="department" required><option value="">Select</option><?php foreach ($departments as $department): ?><option value="<?= escape($department['name']) ?>"><?= escape($department['name']) ?></option><?php endforeach; ?></select></label>
                <label>Job title<input type="text" name="job_title" maxlength="100" required></label>
                <label>Employment type<select name="employment_type"><option>Full-time</option><option>Part-time</option><option>Contract</option></select></label>
                <label>Status<select name="status"><option>Active</option><option>On leave</option><option>Inactive</option></select></label>
                <label>Start date<input type="date" name="start_date"></label>
                <label>Phone<input type="tel" name="phone" maxlength="30"></label>
                <button class="primary-button wide" type="submit">Add employee <span>→</span></button>
            </form>
        </section>
    </div>

    <div class="modal-backdrop" id="departmentModal">
        <section class="modal" role="dialog" aria-modal="true" aria-labelledby="departmentModalTitle">
            <button class="modal-close" type="button" data-close-modal aria-label="Close">×</button>
            <p class="form-kicker">NEW TEAM</p>
            <h2 id="departmentModalTitle">Add department</h2>
            <form method="post" class="form-grid">
                <input type="hidden" name="action" value="add_department">
                <input type="hidden" name="csrf_token" value="<?= escape($_SESSION['csrf_token']) ?>">
                <label class="wide">Department name<input type="text" name="name" maxlength="80" required></label>
                <label class="wide">Department head<input type="text" name="head_name" maxlength="100"></label>
                <label class="wide">Location<input type="text" name="location" maxlength="120"></label>
                <button class="primary-button wide" type="submit">Add department <span>→</span></button>
            </form>
        </section>
    </div>

    <div class="modal-backdrop" id="attendanceModal">
        <section class="modal" role="dialog" aria-modal="true" aria-labelledby="attendanceModalTitle">
            <button class="modal-close" type="button" data-close-modal aria-label="Close">×</button>
            <p class="form-kicker">DAILY RECORD</p>
            <h2 id="attendanceModalTitle">Record attendance</h2>
            <form method="post" class="form-grid">
                <input type="hidden" name="action" value="record_attendance">
                <input type="hidden" name="csrf_token" value="<?= escape($_SESSION['csrf_token']) ?>">
                <label class="wide">Employee<select name="employee_id" required><option value="">Select employee</option><?php foreach ($employees as $employee): ?><option value="<?= (int) $employee['id'] ?>"><?= escape($employee['full_name']) ?></option><?php endforeach; ?></select></label>
                <label>Date<input type="date" name="work_date" value="<?= escape(date('Y-m-d')) ?>" required></label>
                <label>Status<select name="status"><option>Present</option><option>Remote</option><option>Leave</option><option>Absent</option></select></label>
                <label>Check in<input type="time" name="check_in"></label>
                <label>Check out<input type="time" name="check_out"></label>
                <label class="wide">Notes<input type="text" name="notes" maxlength="255"></label>
                <button class="primary-button wide" type="submit">Save record <span>→</span></button>
            </form>
        </section>
    </div>
<?php endif; ?>
<script src="script.js"></script>
</body>
</html>
