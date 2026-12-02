<?php

require_once 'admin-guard.php';
require_once '../config/database.php';
require_once '../utils/csrf.php';
require_once '../utils/sanitize.php';
require_once '../utils/logger.php';
require_once '../services/CurriculumService.php';

// Superadmin exclusive access
require_superadmin();

$message = '';
$message_type = '';

// if (has_flash('success')) {
//     $message = get_flash('success');
//     $message_type = 'success';
// } elseif (has_flash('error')) {
//     $message = get_flash('error');
//     $message_type = 'error';
// }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    if (isset($_POST['create_teacher'])) {
        $name = clean_input($_POST['name'] ?? '');
        $email = clean_input($_POST['email'] ?? '');
        $role = clean_input($_POST['role'] ?? '');
        $department = clean_input($_POST['department'] ?? 'General');
        $gender = clean_input($_POST['gender'] ?? '');
        $password = $_POST['password'] ?? '';

        if (empty($name) || empty($email) || empty($role) || empty($gender) || empty($password)) {
            $message = "Please fill all required fields.";
            $message_type = 'error';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $message = "Please enter a valid email address.";
            $message_type = 'error';
        } elseif (strlen($password) < 8) {
            $message = "Initial password must be at least 8 characters.";
            $message_type = 'error';
        } else {
            try {
                // Check if email is already in use by another admin or student
                $chkAdmin = $pdo->prepare("SELECT id FROM admins WHERE email = ?");
                $chkAdmin->execute([$email]);
                $chkStudent = $pdo->prepare("SELECT id FROM students WHERE email = ?");
                $chkStudent->execute([$email]);

                if ($chkAdmin->fetch() || $chkStudent->fetch()) {
                    $message = "An account with this email address already exists.";
                    $message_type = 'error';
                } else {
                    $hashed = password_hash($password, PASSWORD_DEFAULT);
                    $ins = $pdo->prepare("
                        INSERT INTO admins (name, email, password, role, status, department, gender, created_by)
                        VALUES (?, ?, ?, ?, 'active', ?, ?, ?)
                    ");
                    $ins->execute([$name, $email, $hashed, $role, $department, $gender, $_SESSION['admin_id']]);
                    $newTeacherId = (int) $pdo->lastInsertId();

                    log_admin_action(
                        $pdo,
                        'create_teacher',
                        'admin',
                        $newTeacherId,
                        "Created instructor account for $name ($email, Dept: $department)"
                    );

                    set_flash('success',"Teacher account created successfully for $name. They can now log in using $email.");
                    redirect('manage-teachers.php');
                }
            } catch (PDOException $e) {
                // die("<div style='background:#fee; padding:20px; color:#c00; font-family:monospace;'>
                //     <strong>Database Error:</strong><br>" . $e->getMessage() . "
                //  </div>");
                set_flash('error', safe_db_error($e, "Failed to create teacher account."));
                redirect('manage-teachers.php');
            }
        }
    } elseif (isset($_POST['retire_teacher'])) {
        $teacher_id = int_param($_POST['teacher_id'] ?? 0);

        if ($teacher_id === (int) $_SESSION['admin_id']) {
            $message = "You cannot retire your own Superadmin account.";
            $message_type = 'error';
        } else {
            try {
                $chk = $pdo->prepare("SELECT id, name, role FROM admins WHERE id = ?");
                $chk->execute([$teacher_id]);
                $teacher = $chk->fetch();

                if (!$teacher) {
                    $message = "Teacher not found.";
                    $message_type = 'error';
                } elseif ($teacher['role'] === 'superadmin') {
                    $message = "Superadmin accounts cannot be marked as retired.";
                    $message_type = 'error';
                } else {
                    $up = $pdo->prepare("UPDATE admins SET status = 'retired' WHERE id = ?");
                    $up->execute([$teacher_id]);

                    log_admin_action(
                        $pdo,
                        'retire_teacher',
                        'admin',
                        $teacher_id,
                        "Retired instructor {$teacher['name']} (#$teacher_id). All created exams and questions remain preserved."
                    );

                    set_flash('success',"Instructor {$teacher['name']} has been marked as retired. Login access is disabled, while all their authored exams, questions, and records are permanently retained.");
                    redirect('manage-teachers.php');
                }
            } catch (PDOException $e) {
                set_flash('error', safe_db_error($e, "Failed to retire instructor."));
                redirect('manage-teachers.php');
            }
        }
    } elseif (isset($_POST['reactivate_teacher'])) {
        $teacher_id = int_param($_POST['teacher_id'] ?? 0);

        try {
            $chk = $pdo->prepare("SELECT id, name FROM admins WHERE id = ?");
            $chk->execute([$teacher_id]);
            $teacher = $chk->fetch();

            if ($teacher) {
                $up = $pdo->prepare("UPDATE admins SET status = 'active' WHERE id = ?");
                $up->execute([$teacher_id]);

                log_admin_action(
                    $pdo,
                    'reactivate_teacher',
                    'admin',
                    $teacher_id,
                    "Reactivated instructor {$teacher['name']} (#$teacher_id)."
                );

                set_flash('success',"Instructor {$teacher['name']} has been reactivated successfully.");
                redirect('manage-teachers.php');
            }
        } catch (PDOException $e) {
            set_flash('error',safe_db_error($e, "Failed to reactivate instructor."));
            redirect('manage-teachers.php');
        }
    } elseif (isset($_POST['reset_password'])) {
        $teacher_id = int_param($_POST['teacher_id'] ?? 0);
        $new_password = $_POST['new_password'] ?? '';

        if (strlen($new_password) < 8) {
            $message = "Password must be at least 8 characters.";
            $message_type = 'error';
        } else {
            try {
                $chk = $pdo->prepare("SELECT id, name, role FROM admins WHERE id = ?");
                $chk->execute([$teacher_id]);
                $teacher = $chk->fetch();

                if ($teacher) {
                    $hashed = password_hash($new_password, PASSWORD_DEFAULT);
                    $up = $pdo->prepare("UPDATE admins SET password = ? WHERE id = ?");
                    $up->execute([$hashed, $teacher_id]);

                    $isSuperadminTarget = ($teacher['role'] === 'superadmin');
                    $actionType = $isSuperadminTarget ? 'reset_admin_password' : 'reset_teacher_password';
                    $roleLabel = $isSuperadminTarget ? 'Superadmin' : 'instructor';

                    log_admin_action(
                        $pdo,
                        $actionType,
                        'admin',
                        $teacher_id,
                        "Reset password for {$roleLabel} {$teacher['name']} (#$teacher_id)."
                    );

                    set_flash('success',"Password updated successfully for {$teacher['name']}.");
                    redirect('manage-teachers.php');
                } else {
                    $message = "Account not found.";
                    $message_type = 'error';
                }
            } catch (PDOException $e) {
                set_flash('error', safe_db_error($e, "Failed to update password."));
                redirect('manage-teachers.php');
            }
        }
    }
}

// --- Data Fetching & Filter Query ---
$form_action = 'manage-teachers.php';
$show_dept = true;
$show_sem = false;
$show_status = true;
$show_author = true;
$search_placeholder = "Search by Teacher name";

$departments = CurriculumService::getDepartments($pdo);

$status_list = [
    'active'   => 'Active',
    'retired' => 'Retired',
];

$authors_list = [];
try {
    $authors_list = $pdo->query("SELECT id, name FROM admins WHERE role='superadmin' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    log_error("Failed to fetch authors list", $e);
}

$filterQ = clean_input($_GET['q'] ?? '');
$filterDept = clean_input($_GET['department'] ?? '');
$filterSem = isset($_GET['semester']) ? (int)$_GET['semester'] : 0;
$filterAuthor = isset($_GET['author']) ? (int)$_GET['author'] : 0;
$filterStatus = clean_input($_GET['status'] ?? '');

$queryWhere = [];
$queryParams = [];

if ($filterQ !== '') {
    $queryWhere[] = "(name LIKE ?)"; 
    $queryParams[] = "%$filterQ%";
}
if ($filterDept !== '') {
    $queryWhere[] = "department = ?";
    $queryParams[] = $filterDept;
}

if ($filterAuthor > 0) {
    $queryWhere[] = "created_by = ?";
    $queryParams[] = $filterAuthor;
}

if ($filterStatus !== '' && array_key_exists($filterStatus, $status_list)) {
    $queryWhere[] = "status = ?";
    $queryParams[] = $filterStatus;
}


$whereClause = !empty($queryWhere) ? "WHERE " . implode(" AND ", $queryWhere) : "";

$current_page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$per_page = 10;
$total_teacher_count = 0;

// Fetch Metrics & Instructors
try {
    $totalTeachers = (int) $pdo->query("SELECT COUNT(*) FROM admins WHERE role = 'teacher'")->fetchColumn();
    $activeTeachers = (int) $pdo->query("SELECT COUNT(*) FROM admins WHERE role = 'teacher' AND status = 'active'")->fetchColumn();
    $retiredTeachers = (int) $pdo->query("SELECT COUNT(*) FROM admins WHERE role = 'teacher' AND status = 'retired'")->fetchColumn();

    $countSql = "SELECT COUNT(*) FROM admins $whereClause";
    $countStmt = $pdo->prepare($countSql);
    $countStmt->execute($queryParams);
    $total_teacher_count = (int) $countStmt->fetchColumn();

    $offset = ($current_page - 1) * $per_page;

    $query = "
        SELECT
            a.id, a.name, a.email, a.role, a.status, a.department, a.created_at,
            (SELECT COUNT(*) FROM subjects WHERE created_by = a.id) as subjects_count,
            (SELECT COUNT(*) FROM exams WHERE created_by = a.id) as exams_count,
            (SELECT COUNT(*) FROM questions WHERE created_by = a.id) as questions_count
        FROM admins a
        $whereClause
        ORDER BY (a.role = 'superadmin') DESC, (a.status = 'active') DESC, a.id ASC
        LIMIT $per_page
        OFFSET $offset
    ";
    $stmt = $pdo->prepare($query);
    $stmt->execute($queryParams);
    $instructors = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    log_error("Failed fetching instructors", $e);
    $instructors = [];
    $totalTeachers = 0;
    $activeTeachers = 0;
    $retiredTeachers = 0;
}

$page_title = 'Manage Teachers & Instructors • Examify';
include __DIR__ . '/../components/header.php';
include __DIR__ . '/../components/admin-sidebar.php';
?>

<style>
/* Responsive, compact modal styling */
.admin-modal-overlay {
    display: none; position: fixed; top: 0; left: 0; width: 100vw; height: 100vh;
    background: rgba(0, 0, 0, 0.5); z-index: 9999;
    align-items: center; justify-content: center; padding: 16px; box-sizing: border-box;
}
.compact-modal {
    width: 100%; max-width: 500px; /* Reduced width */
    max-height: 85vh; /* Prevents overflowing off screen */
    background: var(--color-surface); border-radius: 12px;
    display: flex; flex-direction: column;
    box-shadow: 0 10px 25px rgba(0,0,0,0.2);
}
.compact-modal .admin-modal-body {
    overflow-y: auto; /* Adds scrollbar if content is too tall */
    padding: 20px;
    display: grid; grid-template-columns: 1fr 1fr; gap: 16px;
}
.compact-modal .form-group { margin-bottom: 0; }
.compact-modal .form-group.full-width { grid-column: 1 / -1; }

@media (max-width: 500px) {
    .compact-modal .admin-modal-body { grid-template-columns: 1fr; }
}
</style>

<div class="container main-content">
    <div class="page-header">
        <div>
            <h1>Instructor &amp; Teacher Management</h1>
            <p>Provision teacher accounts, assign department roles, audit authorship, and manage retirement records</p>
        </div>
        <div>
            <a href="audit-logs.php" class="btn btn-secondary" style="display: inline-flex; align-items: center; gap: 6px;">
                <span class="material-symbols-outlined icon-sm">history</span> View Audit Logs
            </a>
            <button type="button" id="openCreateStaffBtn" class="btn btn-primary" style="display: inline-flex; align-items: center; gap: 6px;">
                <span class="material-symbols-outlined icon-xs">add_circle</span> Create Teacher
            </button>
        </div>
    </div>

    <?php if ($message): ?>
        <div class="alert alert-<?= $message_type === 'success' ? 'success' : 'error' ?>">
            <?= e($message) ?>
        </div>
    <?php endif; ?>

    <?php include __DIR__ . '/../components/flash-messages.php'; ?>

    <!-- Stats Grid -->
    <div class="stats">
        <div class="stat-card">
            <div class="stat-num"><?= $totalTeachers ?></div>
            <div class="stat-label" style="display: flex; align-items: center; gap: 6px;">
                <span class="material-symbols-outlined icon-sm">group</span> Total Teachers
            </div>
        </div>
        <div class="stat-card" style="border-left: 4px solid var(--color-success);">
            <div class="stat-num" style="color: var(--color-success);"><?= $activeTeachers ?></div>
            <div class="stat-label" style="display: flex; align-items: center; gap: 6px;">
                <span class="material-symbols-outlined icon-sm" style="color: var(--color-success);">verified</span> Active Instructors
            </div>
        </div>
        <div class="stat-card" style="border-left: 4px solid var(--color-warning);">
            <div class="stat-num" style="color: var(--color-warning);"><?= $retiredTeachers ?></div>
            <div class="stat-label" style="display: flex; align-items: center; gap: 6px;">
                <span class="material-symbols-outlined icon-sm" style="color: var(--color-warning);">person_off</span> Retired (Records Kept)
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-num">
                <?php
                $totalRecords = 0;
                foreach ($instructors as $inst) {
                    if ($inst['role'] === 'teacher') {
                        $totalRecords += ($inst['exams_count'] + $inst['questions_count'] + $inst['subjects_count']);
                    }
                }
                echo $totalRecords;
                ?>
            </div>
            <div class="stat-label" style="display: flex; align-items: center; gap: 6px;">
                <span class="material-symbols-outlined icon-sm">auto_stories</span> Teacher Content Items(exams+ questions)
            </div>
        </div>
    </div>

    <!-- Create Teacher Form -->
    <div id="createStaffModal" class="admin-modal-overlay">
        <div class="admin-modal-card compact-modal">

            <div class="admin-modal-header" style="padding: 20px;">
                <h3 style="margin: 0; display: flex; align-items: center; gap: 8px;">
                    <span class="material-symbols-outlined">add_circle</span> Provision New Teacher
                </h3>
                <button type="button" class="admin-modal-close" id="closeCreateStaffModal" style="background: none; border: none; font-size: 24px; cursor: pointer;">&times;</button>
            </div>

            <form method="POST" action="" style="display: flex; flex-direction: column; overflow: hidden;">
                <?= csrf_field() ?>
                
                <div class="admin-modal-body">
                    <div class="form-group full-width float-field">
                        <input type="text" name="name" required placeholder=" " value="<?= e($_POST['name'] ?? '') ?>" style="width: 100%;">
                        <label>Teacher Full Name</label>
                    </div>
                    
                    <div class="form-group float-field full-width">
                        <input type="email" name="email" required placeholder=" " value="<?= e($_POST['email'] ?? '') ?>" style="width: 100%;">
                        <label>Teacher Email</label>
                    </div>
                    
                    <div class="form-group float-field float-field--select">
                        <select name="role" required style="width: 100%;">
                            <option value="teacher" <?= (($_POST['role'] ?? '') === 'teacher') ? 'selected' : '' ?>>Teacher</option>
                            <option value="superadmin" <?= (($_POST['role'] ?? '') === 'superadmin') ? 'selected' : '' ?>>Superadmin</option>
                        </select>
                        <label>Role</label>
                    </div>
                    
                    <div class="form-group float-field float-field--select">
                        <select name="department" required style="width: 100%;">
                            <option value="">— Select —</option>
                            <?php foreach (CurriculumService::getDepartments($pdo) as $d): ?>
                                <option value="<?= e($d) ?>" <?= (($_POST['department'] ?? '') === $d) ? 'selected' : '' ?>><?= e($d) ?></option>
                            <?php endforeach; ?>
                            <option value="General" <?= (($_POST['department'] ?? '') === 'General') ? 'selected' : '' ?>>General</option>
                        </select>
                        <label>Department</label>
                    </div>

                    <div class="form-group float-field float-field--select">
                        <select name="gender" required style="width: 100%;">
                            <option value="">— Select —</option>
                            <option value="male" <?= (($_POST['gender'] ?? '') === 'male') ? 'selected' : '' ?>>Male</option>
                            <option value="female" <?= (($_POST['gender'] ?? '') === 'female') ? 'selected' : '' ?>>Female</option>
                            <option value="others" <?= (($_POST['gender'] ?? '') === 'others') ? 'selected' : '' ?>>Others</option>
                        </select>
                        <label>Gender</label>
                    </div>
                    
                </div>
                <div class="form-group float-field" style="padding: 15px;">
                    <div class="password-wrapper">
                        <input type="password" name="password" required placeholder=" " minlength="8" style="width: 100%;">
                        <label>Initial Password(minimum 8 characters)</label>
                        <button type="button" class="password-toggle-btn" aria-label="Toggle password visibility">
                            <span class="material-symbols-outlined icon-sm">visibility</span>
                        </button>
                    </div>
                </div>
                
                <div class="admin-modal-footer" style="padding: 16px 20px; display: flex; justify-content: flex-end; gap: 12px;">
                    <button type="button" id="cancelCreateStaffBtn" class="btn btn-secondary">Cancel</button>
                    <button type="submit" name="create_teacher" class="btn btn-primary" style="display: inline-flex; align-items: center; gap: 6px;">
                        <span class="material-symbols-outlined icon-sm">person_add</span> Create Account
                    </button>
                </div>
            </form>
        </div>
    </div>
                        
    <!-- filter bar -->
    <?php include __DIR__ . '/../components/filter-bar.php'; ?>

    <!-- Instructors Directory Table -->
    <div class="card" id="live-results">
        <div class="card-title">Instructors &amp; Staff Directory (<?= $total_teacher_count ?>)</div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th style="width: 50px;">ID</th>
                        <th>Instructor &amp; Email</th>
                        <th>Role &amp; Department</th>
                        <th>Status</th>
                        <th>Records Authored</th>
                        <th>Date Joined</th>
                        <th style="text-align: right;">Administrative Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($instructors)): ?>
                        <tr>
                            <td colspan="7" style="text-align: center; color: var(--color-text-secondary); padding: 32px;">No accounts registered yet.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($instructors as $row): ?>
                            <?php
                            $isSelf = ((int)$row['id'] === (int)$_SESSION['admin_id']);
                            $isRetired = ($row['status'] === 'retired');
                            $isSuper = ($row['role'] === 'superadmin');
                            ?>
                            <tr style="<?= $isRetired ? 'opacity: 0.75; background: rgba(241, 245, 249, 0.4);' : '' ?>">
                                <td>#<?= e((string)$row['id']) ?></td>
                                <td>
                                    <strong><?= e($row['name']) ?></strong>
                                    <?php if ($isSelf): ?>
                                        <span class="badge badge-inactive" style="font-size: 0.7rem; margin-left: 4px;">You</span>
                                    <?php endif; ?>
                                    <div style="font-size: 0.82rem; color: var(--color-text-secondary);"><?= e($row['email']) ?></div>
                                </td>
                                <td>
                                    <?php if ($isSuper): ?>
                                        <span class="badge badge-active" style="background: #1e3a8a; color: #93c5fd; border: 1px solid #3b82f6;">Superadmin</span>
                                    <?php else: ?>
                                        <span class="badge badge-inactive">Teacher</span>
                                    <?php endif; ?>
                                    <span style="font-size: 0.82rem; color: var(--color-text-secondary); margin-left: 4px;"><?= e($row['department'] ?: 'General') ?></span>
                                </td>
                                <td>
                                    <?php if ($isRetired): ?>
                                        <span class="badge badge-warning" style="display: inline-flex; align-items: center; gap: 4px;">
                                            <span class="material-symbols-outlined icon-xs">person_off</span> Retired
                                        </span>
                                    <?php else: ?>
                                        <span class="badge badge-active" style="display: inline-flex; align-items: center; gap: 4px;">
                                            <span class="material-symbols-outlined icon-xs">check_circle</span> Active
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div style="font-size: 0.85rem; display: flex; gap: 8px; flex-wrap: wrap;">
                                        <span title="Exams created"><strong><?= (int)$row['exams_count'] ?></strong> Exams</span>
                                        <span title="Questions added">• <strong><?= (int)$row['questions_count'] ?></strong> Qs</span>
                                        <span title="Subjects created">• <strong><?= (int)$row['subjects_count'] ?></strong> Subs</span>
                                    </div>
                                </td>
                                <td><?= date('d M Y', strtotime($row['created_at'])) ?></td>
                                <td style="text-align: right;">
                                    <div style="display: inline-flex; gap: 6px; align-items: center; justify-content: flex-end; flex-wrap: wrap;">
                                        <!-- View Activity -->
                                        <a href="audit-logs.php?admin_id=<?= $row['id'] ?>" class="btn btn-secondary btn-sm" title="View Audit Trail" style="display: inline-flex; align-items: center; gap: 2px;" global-data-tooltip="Activity">
                                            <span class="material-symbols-outlined icon-xs">history</span>
                                        </a>

                                        <!-- Reset Password Button / Trigger -->
                                        <button type="button" class="btn btn-secondary btn-sm" onclick="openTeacherResetModal(<?= (int)$row['id'] ?>, '<?= e(addslashes($row['name'])) ?>')" global-data-tooltip="Reset Password">
                                            <span class="material-symbols-outlined icon-xs">key</span>
                                        </button>

                                        <?php if (!$isSuper): ?>
                                            <?php if ($isRetired): ?>
                                                <!-- Reactivate Teacher -->
                                                <form method="POST" style="display: inline;" onsubmit="return confirm('Reactivate login access for <?= e(addslashes($row['name'])) ?>?');">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="teacher_id" value="<?= $row['id'] ?>">
                                                    <button type="submit" name="reactivate_teacher" class="btn btn-primary btn-sm" style="display: inline-flex; align-items: center; gap: 4px;">
                                                        <span class="material-symbols-outlined icon-xs">replay</span> Reactivate
                                                    </button>
                                                </form>
                                            <?php else: ?>
                                                <!-- Retire Teacher -->
                                                <form method="POST" style="display: inline;" onsubmit="return confirm('Retire <?= e(addslashes($row['name'])) ?>? Login access will be disabled, but all their created exams, questions, and records will be PERMANENTLY KEPT in the system.');">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="teacher_id" value="<?= $row['id'] ?>">
                                                    <button type="submit" name="retire_teacher" class="btn btn-warning btn-sm" style="display: inline-flex; align-items: center; gap: 4px;">
                                                        <span class="material-symbols-outlined icon-xs">person_off</span> Retire
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php
            $total_items = $total_teacher_count; 
            include __DIR__ .  '/../components/pagination.php'; ?>
    </div>
</div>

<!-- Password Reset Modal Form -->
<form id="resetPasswordForm" method="POST" style="display: none;">
    <?= csrf_field() ?>
    <input type="hidden" name="teacher_id" id="modalTeacherId">
    <input type="hidden" name="new_password" id="modalNewPassword">
    <input type="hidden" name="reset_password" value="1">
</form>

<!-- Teacher Reset Password Modal -->
<div id="teacherResetModal" class="no-print" style="display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0, 0, 0, 0.6); z-index: 99999; justify-content: center; align-items: center; padding: 16px;">
    <div style="background: var(--color-surface); color: var(--color-text); width: 100%; max-width: 420px; border-radius: var(--radius-md); box-shadow: var(--shadow-lg); display: flex; flex-direction: column;">
        
        <form method="POST" style="margin: 0;">
            <?= csrf_field() ?>
            <!-- Name matches your $_POST['teacher_id'] -->
            <input type="hidden" name="teacher_id" id="reset_teacher_id" value="">
            
            <!-- Header -->
            <div style="padding: 16px 20px; border-bottom: 1px solid var(--color-border); display: flex; justify-content: space-between; align-items: center;">
                <h3 style="margin: 0; font-size: 1.15rem; display: flex; align-items: center; gap: 8px;">
                    <span class="material-symbols-outlined" style="color: var(--color-warning);">key</span> 
                    Reset Password
                </h3>
                <button type="button" onclick="closeTeacherResetModal()" style="background: none; border: none; font-size: 1.5rem; cursor: pointer; color: var(--color-text-secondary);">&times;</button>
            </div>
            
            <!-- Body -->
            <div style="padding: 20px;">
                <p style="margin-top: 0; margin-bottom: 16px; font-size: 0.9rem; color: var(--color-text-secondary);">
                    Set a new password for <strong id="reset_teacher_name" style="color: var(--color-text);">Teacher</strong>.
                </p>
                
                <div class="form-group" style="margin-bottom: 0;">
                    <label for="new_password" style="display: block; margin-bottom: 6px; font-weight: 600; font-size: 0.85rem; color: var(--color-text);">New Password <span style="color: var(--color-error);">*</span></label>
                    <!-- minlength="8" matches your PHP strlen check -->
                    <input type="text" name="new_password" id="new_password" required minlength="8" autocomplete="off" placeholder="At least 8 characters..." 
                           style="width: 100%; box-sizing: border-box; padding: 10px 12px; border: 1px solid var(--color-border); border-radius: var(--radius-sm); background: var(--color-bg); color: var(--color-text); outline: none;">
                </div>
            </div>
            
            <!-- Footer -->
            <div style="padding: 16px 20px; border-top: 1px solid var(--color-border); background: var(--color-bg); border-bottom-left-radius: var(--radius-md); border-bottom-right-radius: var(--radius-md); display: flex; justify-content: flex-end; gap: 12px;">
                <button type="button" class="btn btn-secondary" onclick="closeTeacherResetModal()">Cancel</button>
                <!-- Name matches your isset($_POST['reset_password']) check -->
                <button type="submit" name="reset_password" class="btn btn-warning" style="display: inline-flex; align-items: center; gap: 4px;">
                    <span class="material-symbols-outlined icon-xs">save</span> Update Password
                </button>
            </div>
        </form>
    </div>
</div>

<script>
function openTeacherResetModal(id, name) {
    document.getElementById('reset_teacher_id').value = id;
    document.getElementById('reset_teacher_name').textContent = name;
    
    const passInput = document.getElementById('new_password');
    passInput.value = ''; // Clear old input
    
    document.getElementById('teacherResetModal').style.display = 'flex';
    
    // Auto-focus input for fast typing
    setTimeout(() => { passInput.focus(); }, 50);
}

function closeTeacherResetModal() {
    document.getElementById('teacherResetModal').style.display = 'none';
}

// Close if user clicks outside the modal card
document.getElementById('teacherResetModal').addEventListener('click', function(e) {
    if (e.target === this) closeTeacherResetModal();
});
</script>

<script>
function promptResetPassword(teacherId, teacherName) {
    const newPass = prompt(`Enter new password for ${teacherName} (minimum 8 characters):`);
    if (newPass === null) return;
    if (newPass.length < 8) {
        alert("Password must be at least 8 characters long.");
        return;
    }
    document.getElementById('modalTeacherId').value = teacherId;
    document.getElementById('modalNewPassword').value = newPass;
    document.getElementById('resetPasswordForm').submit();
}

document.addEventListener('DOMContentLoaded', () => {
    const createModal = document.getElementById('createStaffModal');
    const openCreateBtn = document.getElementById('openCreateStaffBtn');
    const closeCreateBtn = document.getElementById('closeCreateStaffModal');
    const cancelCreateBtn = document.getElementById('cancelCreateStaffBtn');

    const showCreateModal = () => { if (createModal) createModal.style.display = 'flex'; };
    const hideCreateModal = () => { if (createModal) createModal.style.display = 'none'; };

    if (openCreateBtn) openCreateBtn.onclick = showCreateModal;
    if (closeCreateBtn) closeCreateBtn.onclick = hideCreateModal;
    if (cancelCreateBtn) cancelCreateBtn.onclick = hideCreateModal;
    if (createModal) {
        createModal.onclick = (e) => { if (e.target === createModal) hideCreateModal(); };
    }

    // Reopen the create modal if the server re-rendered the page after a failed create
    <?php if (!empty($_POST['create_teacher']) && (($message_type ?? '') !== 'success')): ?>
    showCreateModal();
    <?php endif; ?>
})
</script>
<?php include __DIR__ . '/../components/footer.php'; ?>
