<?php

require_once 'admin-guard.php';
require_once '../config/database.php';
require_once '../services/ExamEngine.php';
require_once '../utils/csrf.php';
require_once '../utils/sanitize.php';
require_once '../utils/logger.php';
require_once '../components/status-badge.php';
require_once '../services/CurriculumService.php';

date_default_timezone_set('Asia/Kolkata');

// Automatically sync exam statuses
ExamEngine::syncExamStatuses($pdo);

$message = '';
$message_type = '';

if (isset($_GET['download_offline']) && isset($_GET['exam_id'])) {
    $dl_exam_id = (int) $_GET['exam_id'];

    if (!can_admin_manage_exam($pdo, $dl_exam_id)) {
        http_response_code(403);
        die('Access Denied: You do not have permission to download offline papers for this examination.');
    }

    require_once '../services/PdfService.php';

    // 1. Fetch Exam Meta
    $stmt = $pdo->prepare('
        SELECT e.*, a.name as creator_name, s.department, s.semester 
        FROM exams e 
        LEFT JOIN admins a ON e.created_by = a.id
        LEFT JOIN subjects s ON e.subject_id = s.id 
        WHERE e.id = ?
    ');
    $stmt->execute([$dl_exam_id]);
    $examMeta = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($examMeta) {
        $limit = max(1, (int) $examMeta['total_questions_to_ask']);
        // 2. Fetch Questions based on target unit
        if ($examMeta['target_units'] === 'all') {
            $qStmt = $pdo->prepare("SELECT * FROM questions WHERE subject_id = ? ORDER BY RAND() LIMIT $limit");
            $qStmt->execute([$examMeta['subject_id']]);
        } else {
            $qStmt = $pdo->prepare("SELECT * FROM questions WHERE subject_id = ? AND unit_number = ? ORDER BY RAND() LIMIT $limit");
            $qStmt->execute([$examMeta['subject_id'], $examMeta['target_units']]);
        }
        $paperQuestions = $qStmt->fetchAll(PDO::FETCH_ASSOC);

        // 3. Generate PDF and force download ('D')
        PdfService::generateOfflineExamPaperPdf($examMeta, $paperQuestions, 'D');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $exam_id = int_param($_POST['exam_id'] ?? 0);
    $isOwnerOrSuper = can_admin_manage_exam($pdo, $exam_id);

    if (!$isOwnerOrSuper) {
        set_flash('warning', 'Access Denied: You can only control exams you have authored.');
        redirect('control-exams.php');
    } elseif (isset($_POST['start_exam'])) {
        try {
            $stmt = $pdo->prepare('SELECT status FROM exams WHERE id = ?');
            $stmt->execute([$exam_id]);
            $status = $stmt->fetchColumn();

            if (!$status) {
                $message = 'Exam not found.';
                $message_type = 'error';
            } elseif (in_array($status, ['inactive', 'scheduled'], true)) {
                $pdo->prepare("UPDATE exams SET status = 'active', start_time = NOW() WHERE id = ?")->execute([$exam_id]);
                log_admin_action($pdo, 'start_exam', 'exam', $exam_id, "Launched/Started exam #$exam_id");
                set_flash('success', 'Exam has been started successfully. Students can now access and join.');
                redirect('control-exams.php');
            } else {
                set_flash('error', "Exam cannot be started in its current status: $status.");
                redirect('control-exams.php');
            }
        } catch (PDOException $e) {
            set_flash('error', safe_db_error($e, 'Failed to start exam.'));
            redirect('control-exams.php');
        }
    } elseif (isset($_POST['delete_exam'])) {
        $exam_id = int_param($_POST['exam_id'] ?? 0);
        try {
            $pdo->prepare('DELETE FROM exams WHERE id = ?')->execute([$exam_id]);
            log_admin_action($pdo, 'delete_exam', 'exam', $exam_id, "Deleted exam #$exam_id");
            set_flash('warning', 'Exam deleted successfully.');
            redirect('control-exams.php');
        } catch (PDOException $e) {
            set_flash('error', 'Cannot delete exam: Student attempts are linked to it.');
            redirect('control-exams.php');
        }
    } elseif (isset($_POST['add_time'])) {
        $exam_id = int_param($_POST['exam_id'] ?? 0);
        $extra_minutes = int_param($_POST['extra_minutes'] ?? 5);

        if ($extra_minutes < 1 || $extra_minutes > 120) {
            set_flash('warning', 'Time extension must be between 1 and 120 minutes.');
            redirect('control-exams.php');
        } else {
            try {
                $upStmt = $pdo->prepare('UPDATE exams SET duration_minutes = duration_minutes + ? WHERE id = ?');
                $upStmt->execute([$extra_minutes, $exam_id]);
                log_admin_action($pdo, 'extend_exam_time', 'exam', $exam_id, "Added +$extra_minutes mins to exam #$exam_id duration");

                require_once __DIR__ . '/../utils/websocket-pusher.php';
                WebSocketPusher::emit("exam:{$exam_id}", 'time_extended', [
                    'extra_minutes' => $extra_minutes,
                ]);
                set_flash('info', "Added +$extra_minutes minutes to exam duration.");
                redirect('control-exams.php');
            } catch (PDOException $e) {
                set_flash('error', safe_db_error($e, 'Failed to extend exam time.'));
                redirect('control-exams.php');
            }
        }
    } elseif (isset($_POST['end_exam'])) {
        $exam_id = int_param($_POST['exam_id'] ?? 0);
        try {
            $pdo->prepare("UPDATE exams SET status = 'ended' WHERE id = ?")->execute([$exam_id]);
            log_admin_action($pdo, 'end_exam', 'exam', $exam_id, "Ended exam #$exam_id for all students");

            require_once __DIR__ . '/../utils/websocket-pusher.php';
            WebSocketPusher::emit("exam:{$exam_id}", 'exam_ended', [
                'exam_id' => $exam_id,
            ]);

            set_flash('info', 'Exam has been ended for all students.');
            redirect('control-exams.php');
        } catch (PDOException $e) {
            set_flash('error', safe_db_error($e, 'Failed to end exam.'));
            redirect('control-exams.php');
        }
    } elseif (isset($_POST['publish_results'])) {
        $exam_id = int_param($_POST['exam_id'] ?? 0);
        try {
            $chkStmt = $pdo->prepare('SELECT status, start_time, duration_minutes FROM exams WHERE id = ?');
            $chkStmt->execute([$exam_id]);
            $targetExam = $chkStmt->fetch();

            $examOngoing = false;
            if ($targetExam && $targetExam['status'] === 'active') {
                $startTs = !empty($targetExam['start_time']) ? strtotime($targetExam['start_time']) : time();
                $durationSec = ((int) $targetExam['duration_minutes']) * 60;
                if (time() < ($startTs + $durationSec)) {
                    $examOngoing = true;
                }
            }

            if ($examOngoing) {
                set_flash('warning', "Cannot publish results: Exam #$exam_id is still ongoing.");
                redirect('control-exams.php');
            } else {
                $pdo->prepare('UPDATE exams SET results_published = 1 WHERE id = ?')->execute([$exam_id]);
                log_admin_action($pdo, 'publish_results', 'exam', $exam_id, "Published results for exam #$exam_id to students");
                set_flash('info', "Results for exam #$exam_id have been published to students.");
                redirect('control-exams.php');
            }
        } catch (PDOException $e) {
            set_flash('error', safe_db_error($e, 'Failed to publish results.'));
            redirect('control-exams.php');
        }
    } elseif (isset($_POST['unpublish_results'])) {
        $exam_id = int_param($_POST['exam_id'] ?? 0);
        try {
            $pdo->prepare('UPDATE exams SET results_published = 0 WHERE id = ?')->execute([$exam_id]);
            log_admin_action($pdo, 'unpublish_results', 'exam', $exam_id, "Unpublished results for exam #$exam_id");
            set_flash('warning', "Results for exam #$exam_id are now hidden from students.");
            redirect('control-exams.php');
        } catch (PDOException $e) {
            set_flash('error', safe_db_error($e, 'Failed to unpublish results.'));
            redirect('control-exams.php');
        }
    }
    // Restart exam
    elseif (isset($_POST['reopen_exam'])) {
        verify_csrf();
        $exam_to_reopen = (int) $_POST['exam_id'];

        // Change status back to inactive, and clear the scheduled end_time
        try {
            $stmt = $pdo->prepare("UPDATE exams SET status = 'inactive', end_time = NULL WHERE id = ?");
            $stmt->execute([$exam_to_reopen]);

            if (function_exists('log_admin_action')) {
                log_admin_action($pdo, 'reopen_exam', 'exam', $exam_to_reopen, 'Reopened exam for next batch.');
            }

            set_flash('info', 'Exam reopened for the next batch! Please Edit the exam to generate a NEW Access PIN before starting it.');
            redirect('control-exams.php');
        } catch (PDOException $e) {
            set_flash('error', 'Database error while reopening exam.');
            redirect('control-exams.php');
        }
    }
}
// --- Data Fetching & Filter Query ---
$form_action = 'control-exams.php';
$logged_in_id = (int) ($_SESSION['admin_id'] ?? $_SESSION['user_id'] ?? 0);

$show_dept = true;
$show_sem = true;
$show_status = true;
$show_author = true;
$show_year = true;
$search_placeholder = 'Search by exam name';

$departments = CurriculumService::getDepartments($pdo);

$status_list = [
    'active' => 'Active',
    'inactive' => 'Not Started',
    'ended' => 'Ended',
    'scheduled' => 'Scheduled',
    // 'draft'  => 'Draft'
];

try {
    $authors_list = $pdo->query('SELECT id, name FROM admins ORDER BY name ASC')->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $authors_list = [];
}

$filterQ = clean_input($_GET['q'] ?? '');
$filterDept = clean_input($_GET['department'] ?? '');
$filterSem = isset($_GET['semester']) ? (int) $_GET['semester'] : 0;
$filterStatus = clean_input($_GET['status'] ?? '');
$filterYear = isset($_GET['year']) && $_GET['year'] === 'all'
    ? 'all'
    : (isset($_GET['year']) && is_numeric($_GET['year']) && (int) $_GET['year'] > 0
        ? (int) $_GET['year']
        : (int) date('Y'));

// Default to logged-in admin on initial load;
$default_author = $logged_in_id;
$filterAuthor = isset($_GET['author']) ? max(0, (int) $_GET['author']) : $default_author;

$queryWhere = [];
$queryParams = [];

if ($filterYear !== 'all') {
    $queryWhere[] = 'YEAR(COALESCE(e.start_time, e.created_at)) = ?';
    $queryParams[] = $filterYear;
}
if ($filterQ !== '') {
    $queryWhere[] = '(e.title LIKE ?)';
    $queryParams[] = "%$filterQ%";
}
if ($filterDept !== '') {
    $queryWhere[] = 's.department = ?';
    $queryParams[] = $filterDept;
}
if ($filterSem > 0 && $filterSem <= 8) {
    $queryWhere[] = 's.semester = ?';
    $queryParams[] = $filterSem;
}
if ($filterAuthor > 0) {
    $queryWhere[] = 'e.created_by = ?';
    $queryParams[] = $filterAuthor;
}
if ($filterStatus !== '' && array_key_exists($filterStatus, $status_list)) {
    $queryWhere[] = 'e.status = ?';
    $queryParams[] = $filterStatus;
}

$whereClause = !empty($queryWhere) ? 'WHERE ' . implode(' AND ', $queryWhere) : '';

// pagiantion parameters
$current_page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
$per_page = 10;  // Number of exams per page
$total_exam_count = 0;

try {
    // Total count for current filter
    $countSql = "SELECT COUNT(*) FROM exams e 
                 JOIN subjects s ON e.subject_id = s.id 
                 LEFT JOIN admins a ON e.created_by = a.id $whereClause";
    $countStmt = $pdo->prepare($countSql);
    $countStmt->execute($queryParams);
    $total_exam_count = (int) $countStmt->fetchColumn();

    $offset = ($current_page - 1) * $per_page;

    $sql = "
        SELECT e.*, s.name AS subject_name, s.department, s.semester,
            a.name AS creator_name, a.role AS creator_role, a.status AS creator_status,
            (SELECT COUNT(*) FROM exam_attempts WHERE exam_id = e.id) AS total_attempts
        FROM exams e
        JOIN subjects s ON e.subject_id = s.id
        LEFT JOIN admins a ON e.created_by = a.id
        $whereClause
        ORDER BY 
            CASE e.status 
                WHEN 'active' THEN 1 
                WHEN 'inactive' THEN 2 
                ELSE 3 
            END ASC,
            e.id DESC
        LIMIT $per_page
        OFFSET $offset
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute($queryParams);
    $exams = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    log_error('Failed to fetch exams in control-exams', $e);
    $exams = [];
}

$page_title = 'Exam Control Center • Examify';
include __DIR__ . '/../components/header.php';
include __DIR__ . '/../components/admin-sidebar.php';
?>

<div class="container main-content">
    <div class="page-header">
        <div>
            <h1>Exam Control & Proctoring Center</h1>
            <p>Launch surprise tests, manage classroom PINs, add emergency time, and monitor live progress</p>
        </div>
        <a href="manage-exam.php" class="btn btn-primary" style="display: inline-flex; align-items: center; gap: 6px;">
            <span class="material-symbols-outlined icon-sm">add</span> Create New Exam
        </a>
    </div>

    <?php if ($message): ?>
        <div class="alert alert-<?= $message_type === 'success' ? 'success' : 'error' ?>">
            <?= e($message) ?>
        </div>
    <?php endif; ?>

    <?php include __DIR__ . '/../components/flash-messages.php'; ?>

    <!-- filter bar -->
     
    <?php
    $selected_author = $filterAuthor;
    include __DIR__ . '/../components/filter-bar.php';
    ?>

    <div class="card" id="live-results">
        <div class="card-title">All Examinations (<?= $total_exam_count ?>)</div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th style="width: 50px;">ID</th>
                        <th>Title & Subject</th>
                        <th>Format & Timing</th>
                        <th>PIN</th>
                        <th>Status</th>
                        <th>Attempts</th>
                        <th style="text-align: right;">Classroom Controls</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($exams)): ?>
                        <tr>
                            <td colspan="7" style="text-align: center; color: var(--color-text-secondary); padding: 32px;">
                                No exams configured yet.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($exams as $exam): ?>
                            <?php
                            $display_status = 'NOT STARTED';
                            $badge_class = 'badge-notstarted';

                            if ($exam['status'] === 'scheduled') {
                                if (!empty($exam['start_time']) && time() >= strtotime($exam['start_time'])) {
                                    $exam['status'] = 'active';
                                }
                            }

                            if ($exam['status'] === 'scheduled') {
                                $display_status = 'SCHEDULED';
                                $badge_class = 'badge-pending';
                            } elseif ($exam['status'] === 'active') {
                                $start_timestamp = !empty($exam['start_time']) ? strtotime($exam['start_time']) : time();
                                $duration_seconds = $exam['duration_minutes'] * 60;
                                $end_timestamp = $start_timestamp + $duration_seconds;

                                if (time() >= $end_timestamp || (!empty($exam['end_time']) && time() >= strtotime($exam['end_time']))) {
                                    $display_status = 'ENDED';
                                    $badge_class = 'badge-ended';
                                } else {
                                    $display_status = 'RUNNING';
                                    $badge_class = 'badge-running';
                                }
                            } elseif ($exam['status'] === 'ended') {
                                $display_status = 'ENDED';
                                $badge_class = 'badge-ended';
                            }
                            $is_ongoing = ($display_status === 'RUNNING');
                            ?>
                            <tr>
                                <td>E<?= e((string) $exam['id']) ?></td>
                                <td>
                                    <strong><?= e($exam['title']) ?></strong><br>
                                    <small style="color: var(--color-text-secondary);">
                                        <?= e($exam['subject_name']) ?> (<?= e($exam['department']) ?>, Sem
                                        <?= e((string) $exam['semester']) ?>)
                                    </small> <br>
                                    <small>Created: <?= e(date('d/m/y - h:i A', strtotime((string) $exam['created_at']))) ?></small>
                                    <div style="font-size: 0.76rem; color: var(--color-text-secondary); margin-top: 2px;">
                                        By: <strong><?= e($exam['creator_name'] ?? 'System') ?></strong>
                                        <?php if (($exam['creator_status'] ?? '') === 'retired'): ?>
                                            <span class="badge badge-warning"
                                                style="font-size: 0.65rem; padding: 1px 4px;">Retired</span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <div><?= e((string) $exam['total_questions_to_ask']) ?> Qs •
                                        <?= e((string) $exam['duration_minutes']) ?> mins</div>
                                    <?php if ($exam['status'] === 'scheduled' && !empty($exam['start_time'])): ?>
                                        <small style="color: var(--color-text-secondary); display: block;">Starts:
                                            <?= date('M d, h:i A', strtotime($exam['start_time'])) ?></small>
                                    <?php elseif (!empty($exam['start_time'])): ?>
                                        <small style="color: var(--color-text-secondary); display: block;">Started:
                                            <?= date('h:i A', strtotime($exam['start_time'])) ?></small>
                                    <?php endif; ?>
                                    <?php if (!empty($exam['end_time'])): ?>
                                        <small style="color: var(--color-text-secondary); display: block;">Closes:
                                            <?= date('M d, h:i A', strtotime($exam['end_time'])) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($exam['access_pin'])): ?>
                                        <span class="badge badge-pending"
                                            style="font-family: var(--font-mono); font-size: 0.85rem; display: inline-flex; align-items: center; gap: 4px;">
                                            <span class="material-symbols-outlined icon-xs">key</span> <?= e($exam['access_pin']) ?>
                                        </span>
                                    <?php else: ?>
                                        <span style="color: var(--color-text-muted); font-size: 0.85rem;">None</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?= render_status_badge($display_status, 'exam') ?>
                                    <?php if ($display_status === 'ENDED' || $exam['status'] === 'ended'): ?>
                                        <div style="margin-top: 4px;">
                                            <?php if (!empty($exam['results_published'])): ?>
                                                <span class="badge badge-active"
                                                    style="font-size: 0.72rem; padding: 2px 6px; display: inline-flex; align-items: center; gap: 2px;"
                                                    title="Scores and answers visible to students">
                                                    <span class="material-symbols-outlined" style="font-size: 13px;">visibility</span>
                                                    Published
                                                </span>
                                            <?php else: ?>
                                                <span class="badge badge-warning"
                                                    style="font-size: 0.72rem; padding: 2px 6px; display: inline-flex; align-items: center; gap: 2px;"
                                                    title="Scores and answers hidden from students">
                                                    <span class="material-symbols-outlined"
                                                        style="font-size: 13px;">visibility_off</span> Hidden
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <strong><?= e((string) $exam['total_attempts']) ?></strong>
                                </td>
                                <td style="text-align: right;">
                                    <!-- Start Exam -->
                                    <?php if ($display_status === 'NOT STARTED' || $display_status === 'SCHEDULED'): ?>
                                        <form method="POST" style="margin: 0;"
                                            data-confirm="Are you ready to begin the examination? Once you start, students will be able to join immediately."
                                            data-confirm-title="Start Examination?" data-confirm-btn="start">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="exam_id" value="<?= $exam['id'] ?>">
                                            <button type="submit" name="start_exam" class="btn btn-primary btn-sm">
                                                <span class="material-symbols-outlined icon-sm">play_arrow</span> Start Now
                                            </button>
                                        </form>

                                        <!-- Running Exam Controls -->
                                    <?php elseif ($display_status === 'RUNNING'): ?>
                                        <div style="display: flex; gap: 10px;">
                                            <a href="proctor-exam.php?exam_id=<?= $exam['id'] ?>" class="btn btn-primary btn-sm">
                                                <span class="material-symbols-outlined icon-sm">visibility</span> Live Proctor
                                            </a>
                                            <form method="POST" style="margin: 0;">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="exam_id" value="<?= $exam['id'] ?>">
                                                <input type="hidden" name="extra_minutes" value="5">
                                                <button type="submit" name="add_time" class="btn btn-secondary btn-sm"
                                                    global-data-tooltip="Add more 5 minutes">
                                                    <span class="material-symbols-outlined icon-sm"> add</span> 5
                                                </button>
                                            </form>
                                        </div>
                                    <?php endif; ?>

                                </td>

                                <td>
                                    <!-- action dropdown -->
                                    <div class="action-dropdown"
                                        style="position: relative; display: inline-block; text-align: left;">
                                        <!-- Three-Dot Trigger Button -->
                                        <button type="button" class="btn btn-secondary btn-sm" onclick="toggleActionMenu(event)"
                                            style="padding: 4px 8px; border-radius: 6px;" global-data-tooltip="more actions">
                                            <span class="material-symbols-outlined"
                                                style="font-size: 18px; margin: 0;">more_vert</span>
                                        </button>

                                        <!-- Dropdown Box -->
                                        <div class="action-menu-content">

                                            <!-- Print Paper -->
                                            <a href="?download_offline=true&exam_id=<?= $exam['id'] ?>" target="_blank"
                                                rel="noopener" class="action-menu-item">
                                                <span class="material-symbols-outlined icon-sm">print</span> Preview / Print
                                                Paper
                                            </a>
                                            <div class="action-menu-divider"></div>
                                            <!-- EDIT / LOCKED BUTTON LOGIC -->
                                            <?php $is_locked = ($display_status === 'RUNNING' || $display_status === 'ENDED' || $exam['status'] === 'retired'); ?>
                                            <?php if (!$is_locked): ?>
                                                <a href="manage-exam.php?edit=<?= $exam['id'] ?>" class="action-menu-item">
                                                    <span class="material-symbols-outlined icon-sm">edit</span> Edit Exam
                                                </a>
                                            <?php else: ?>
                                                <button class="action-menu-item" disabled title="Locked: Exam has already started"
                                                    style="opacity: 0.5; cursor: not-allowed;">
                                                    <span class="material-symbols-outlined icon-sm">lock</span> Edit Locked
                                                </button>
                                            <?php endif; ?>

                                            <div class="action-menu-divider"></div>

                                            <!-- Ended Exam Controls -->
                                            <?php if ($display_status === 'ENDED'): ?>
                                                <form method="POST" style="margin: 0;"
                                                    data-confirm="Are you sure you want to reopen this exam for the next batch? Previous submissions will be saved safely. Remember to edit the exam and generate a NEW Access PIN before starting it again!"
                                                    data-confirm-title="Reopen Examination?" data-confirm-btn="refresh">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="exam_id" value="<?= (int) $exam['id'] ?>">
                                                    <button type="submit" name="reopen_exam" class="action-menu-item text-warning">
                                                        <span class="material-symbols-outlined icon-sm">refresh</span> Reopen (Next
                                                        Batch)
                                                    </button>
                                                </form>
                                            <?php endif; ?>

                                            <!-- Results & Publishing -->
                                            <?php if ($display_status === 'ENDED' || (int) $exam['total_attempts'] > 0): ?>
                                                <div class="action-menu-divider"></div>
                                                <a href="view-results.php?exam_id=<?= $exam['id'] ?>" class="action-menu-item">
                                                    <span class="material-symbols-outlined icon-sm">leaderboard</span> View Results
                                                </a>
                                                <div class="action-menu-divider"></div>

                                                <?php if (empty($exam['results_published'])): ?>
                                                    <?php if ($is_ongoing): ?>
                                                        <button type="button" class="action-menu-item" disabled
                                                            title="Cannot publish results while the exam is still ongoing"
                                                            style="opacity: 0.5;">
                                                            <span class="material-symbols-outlined icon-sm">publish</span> Publish Results
                                                        </button>
                                                    <?php else: ?>
                                                        <form method="POST" style="margin: 0;"
                                                            data-confirm="Publish results for exam #<?= $exam['id'] ?> to all students? Students will immediately see their scores, grade breakdown, and answer reviews on their dashboard."
                                                            data-confirm-title="Publish Results?" data-confirm-btn="publish">
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="exam_id" value="<?= $exam['id'] ?>">
                                                            <button type="submit" name="publish_results"
                                                                class="action-menu-item text-success">
                                                                <span class="material-symbols-outlined icon-sm">publish</span> Publish
                                                                Results
                                                            </button>
                                                        </form>
                                                    <?php endif; ?>
                                                <?php else: ?>
                                                    <form method="POST" style="margin: 0;"
                                                        data-confirm="Unpublish results for exam #<?= $exam['id'] ?>? Scores, official answer sheets, and leaderboards will be instantly hidden from all students."
                                                        data-confirm-title="Hide Results?" data-confirm-btn="visibility_off">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="exam_id" value="<?= $exam['id'] ?>">
                                                        <button type="submit" name="unpublish_results"
                                                            class="action-menu-item text-danger">
                                                            <span class="material-symbols-outlined icon-sm">visibility_off</span>
                                                            Unpublish Results
                                                        </button>
                                                    </form>
                                                <?php endif; ?>
                                            <?php endif; ?> 
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                <?php endif; ?>
            </table>
        </div>
        <?php
        // Include the pagination UI component
        $total_items = $total_exam_count;
        include __DIR__ . '/../components/pagination.php';
        ?>

    </div>
</div>

<script>
    (function () {
        const GAP = 6, EDGE = 8;
        const hasPopover = typeof HTMLElement.prototype.showPopover === 'function';
        let current = null; // { button, menu }

        function closeMenu() {
            if (!current) return;
            const { button, menu } = current;
            if (hasPopover) { try { menu.hidePopover(); } catch (e) { } }
            else menu.classList.remove('show');
            button.setAttribute('aria-expanded', 'false');
            current = null;
        }

        function placeMenu(button, menu) {
            const r = button.getBoundingClientRect();
            const w = menu.offsetWidth;
            const h = menu.offsetHeight;
            const vw = document.documentElement.clientWidth;
            const vh = document.documentElement.clientHeight;

            // Right-align to the 3-dot button, keep inside the viewport
            const left = Math.min(Math.max(r.right - w, EDGE), vw - w - EDGE);

            // Open downward; flip upward only if there is no room below and more room above
            const spaceBelow = vh - r.bottom - GAP - EDGE;
            const spaceAbove = r.top - GAP - EDGE;
            const openUp = h > spaceBelow && spaceAbove > spaceBelow;

            let top = openUp ? r.top - h - GAP : r.bottom + GAP;
            top = Math.min(Math.max(top, EDGE), Math.max(EDGE, vh - h - EDGE));

            menu.style.right = 'auto';
            menu.style.left = left + 'px';
            menu.style.top = top + 'px';
            menu.dataset.placement = openUp ? 'top' : 'bottom';
        }

        // Toggle the clicked menu and close any other (same name as before)
        window.toggleActionMenu = function (event) {
            event.stopPropagation();
            const button = event.currentTarget;
            const menu = button.nextElementSibling;
            if (!menu) return;

            if (current && current.menu === menu) { closeMenu(); return; }
            closeMenu();

            if (hasPopover) {
                menu.setAttribute('popover', 'manual');   // top layer: above tables, cards, navbar
                menu.showPopover();
            } else {
                menu.classList.add('show');               // fallback for older browsers
            }
            placeMenu(button, menu);                     // position in the same frame, no visible jump
            button.setAttribute('aria-expanded', 'true');
            current = { button, menu };
        };

        // Close when clicking anywhere else (item handlers still run first)
        document.addEventListener('click', closeMenu);

        // Close on page/table scroll, but not when scrolling inside the menu itself
        document.addEventListener('scroll', function (e) {
            if (current && !current.menu.contains(e.target)) closeMenu();
        }, true);

        window.addEventListener('resize', closeMenu);
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && current) {
                const btn = current.button;
                closeMenu();
                btn.focus();
            }
        });
    })();
</script>

<?php
include __DIR__ . '/../components/confirm-modal.php';
?>
<?php
include __DIR__ . '/../components/footer.php';
?>