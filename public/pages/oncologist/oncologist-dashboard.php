
<?php
session_start();
require_once __DIR__ . '/../../../includes/db.php';

if (
    !isset($_SESSION['user_id'], $_SESSION['role']) ||
    $_SESSION['role'] !== 'oncologist'
) {
    header('Location: ../login.php');
    exit;
}

$user_id = (int) $_SESSION['user_id'];

$stmt = $pdo->prepare("
    SELECT first_name, last_name, institution, speciality
    FROM professionals
    WHERE user_id = ? AND professional_type = 'oncologist'
");
$stmt->execute([$user_id]);

$doctor = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$doctor) {
    session_destroy();
    header('Location: ../login.php');
    exit;
}

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$csrf = $_SESSION['csrf'];

function h($v) {
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

function all(PDO $pdo, string $sql, array $args = []): array {
    try {
        $s = $pdo->prepare($sql);
        $s->execute($args);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

function countRows(PDO $pdo, string $sql, array $args = []): int {
    try {
        $s = $pdo->prepare($sql);
        $s->execute($args);
        return (int) $s->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

// Only patients assigned to this oncologist.
$patients = all($pdo, "
    SELECT p.patient_id, p.first_name, p.last_name, p.birthdate, p.sex, p.country
    FROM patients p
    JOIN oncologist_patients op ON op.patient_id = p.patient_id
    WHERE op.user_id = ?
    ORDER BY p.last_name, p.first_name
", [$user_id]);

$patientCount = count($patients);

$tasks = all($pdo, "
    SELECT t.*, p.first_name AS pf, p.last_name AS pl
    FROM oncologist_tasks t
    LEFT JOIN patients p ON p.patient_id = t.patient_id
    WHERE t.user_id = ?
    AND (
        t.patient_id IS NULL
        OR EXISTS (
            SELECT 1
            FROM oncologist_patients op
            WHERE op.user_id = ?
            AND op.patient_id = t.patient_id
        )
    )
    ORDER BY (t.task_status = 'pending') DESC,
             t.due_date IS NULL,
             t.due_date,
             t.created_at DESC
", [$user_id, $user_id]);

$appointments = all($pdo, "
    SELECT a.*, p.first_name AS pf, p.last_name AS pl
    FROM oncologist_appointments a
    LEFT JOIN patients p ON p.patient_id = a.patient_id
    WHERE a.user_id = ?
    AND a.appointment_status = 'scheduled'
    AND a.appointment_datetime >= NOW()
    AND (
        a.patient_id IS NULL
        OR EXISTS (
            SELECT 1
            FROM oncologist_patients op
            WHERE op.user_id = ?
            AND op.patient_id = a.patient_id
        )
    )
    ORDER BY a.appointment_datetime
    LIMIT 8
", [$user_id, $user_id]);

$reports = all($pdo, "
    SELECT r.*, p.first_name AS pf, p.last_name AS pl
    FROM oncologist_reports r
    JOIN patients p ON p.patient_id = r.patient_id
    JOIN oncologist_patients op
        ON op.patient_id = r.patient_id
        AND op.user_id = r.user_id
    WHERE r.user_id = ?
    ORDER BY r.created_at DESC
    LIMIT 8
", [$user_id]);

$activity = all($pdo, "
    SELECT action, entity_type, details, created_at
    FROM audit_logs
    WHERE user_id = ?
    ORDER BY created_at DESC
    LIMIT 8
", [$user_id]);

$pendingTasks = count(array_filter(
    $tasks,
    fn($t) => $t['task_status'] === 'pending'
));

$draftReports = countRows($pdo, "
    SELECT COUNT(*)
    FROM oncologist_reports r
    JOIN oncologist_patients op
        ON op.patient_id = r.patient_id
        AND op.user_id = r.user_id
    WHERE r.user_id = ?
    AND r.report_status = 'draft'
", [$user_id]);

$releasedReports = countRows($pdo, "
    SELECT COUNT(*)
    FROM oncologist_reports r
    JOIN oncologist_patients op
        ON op.patient_id = r.patient_id
        AND op.user_id = r.user_id
    WHERE r.user_id = ?
    AND r.report_status = 'released'
", [$user_id]);

$scheduledCount = countRows($pdo, "
    SELECT COUNT(*)
    FROM oncologist_appointments a
    WHERE a.user_id = ?
    AND a.appointment_status = 'scheduled'
    AND a.appointment_datetime >= NOW()
    AND (
        a.patient_id IS NULL
        OR EXISTS (
            SELECT 1
            FROM oncologist_patients op
            WHERE op.user_id = ?
            AND op.patient_id = a.patient_id
        )
    )
", [$user_id, $user_id]);

$flash = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);

$fullName = $doctor['first_name'] . ' ' . $doctor['last_name'];
?>

<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>CancerInsight | Clinical Workspace</title>

    <link rel="stylesheet" href="../styles/dashboard.css">
</head>

<body>

<header class="header">
    <div class="brand">
        CancerInsight
        <small>CLINICAL INTELLIGENCE</small>
    </div>

    <div class="header-right">
        <span>Dr. <?= h($fullName) ?></span>
        <a href="../logout.php">Log out</a>
    </div>
</header>

<main class="wrap">

    <section class="welcome">
        <div>
            <div class="eyebrow">CLINICAL WORKSPACE</div>

            <h1>
                Welcome back, Dr. <?= h($doctor['first_name']) ?>
            </h1>

            <p>
                Review your caseload, prioritise outstanding work
                and access patient records.
            </p>
        </div>

        <div class="profile-pill">
            <strong><?= h($doctor['speciality'] ?: 'Oncologist') ?></strong>
            <br>
            <?= h($doctor['institution'] ?: 'Institution not specified') ?>
        </div>
    </section>

    <?php if ($flash): ?>
        <div class="flash">
            <?= h($flash) ?>
        </div>
    <?php endif; ?>

    <section class="cards">

        <div class="metric">
            <label>Assigned patients</label>
            <strong><?= number_format($patientCount) ?></strong>
            <small>Your current caseload</small>
        </div>

        <div class="metric">
            <label>Outstanding tasks</label>
            <strong><?= number_format($pendingTasks) ?></strong>
            <small>Tasks marked pending</small>
        </div>

        <div class="metric">
            <label>Upcoming appointments</label>
            <strong><?= number_format($scheduledCount) ?></strong>
            <small>Scheduled appointments</small>
        </div>

        <div class="metric">
            <label>Draft reports</label>
            <strong><?= number_format($draftReports) ?></strong>
            <small><?= number_format($releasedReports) ?> released</small>
        </div>

    </section>

    <nav class="nav">
        <a href="#patients">Patients</a>
        <a href="#tasks">Tasks</a>
        <a href="#appointments">Appointments</a>
        <a href="#reports">Reports</a>
        <a href="#activity">Activity</a>
    </nav>

    <div class="layout">

        <div>

            <!-- Patients -->

            <section class="panel" id="patients">

                <div class="panel-head">
                    <div>
                        <h2>My Patients</h2>
                        <p>Patient records assigned to your care</p>
                    </div>

                    <span class="tag">
                        <?= number_format($patientCount) ?> assigned
                    </span>
                </div>

                <input
                    class="search"
                    id="patientSearch"
                    type="search"
                    placeholder="Search patients by name or ID"
                >

                <div class="patient-list" id="patientList">

                    <?php if (!$patients): ?>
                        <div class="empty">
                            No patients have been assigned to your caseload yet.
                        </div>
                    <?php endif; ?>

                    <?php foreach ($patients as $p): ?>
                        <div
                            class="patient-row"
                            data-search="<?= h(strtolower(
                                $p['first_name'] . ' ' .
                                $p['last_name'] . ' ' .
                                $p['patient_id']
                            )) ?>"
                        >
                            <div>
                                <div class="patient-name">
                                    <?= h($p['first_name'] . ' ' . $p['last_name']) ?>
                                </div>

                                <div class="meta">
                                    Patient ID: <?= h($p['patient_id']) ?>
                                    <?= $p['birthdate']
                                        ? ' · DOB: ' . h($p['birthdate'])
                                        : '' ?>
                                </div>
                            </div>

                            <a href="patient-details.php?patient_id=<?= urlencode(
                                (string) $p['patient_id']
                            ) ?>">
                                Open record →
                            </a>
                        </div>
                    <?php endforeach; ?>

                </div>

            </section>

            <!-- Tasks -->

            <section class="panel" id="tasks">

                <div class="panel-head">
                    <div>
                        <h2>My Tasks</h2>
                        <p>Keep track of clinical and administrative follow-ups</p>
                    </div>

                    <span class="tag warn">
                        <?= $pendingTasks ?> pending
                    </span>
                </div>

                <form method="post" action="dashboard-actions.php">

                    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                    <input type="hidden" name="action" value="task_add">

                    <label>
                        Task title
                        <input
                            name="title"
                            maxlength="255"
                            required
                            placeholder="e.g. Follow up with patient"
                        >
                    </label>

                    <label>
                        Description
                        <textarea name="description" rows="2"></textarea>
                    </label>

                    <div class="form-row">

                        <label>
                            Due date
                            <input type="datetime-local" name="due_date">
                        </label>

                        <label>
                            Patient (optional)
                            <select name="patient_id">
                                <option value="">Unlinked</option>

                                <?php foreach ($patients as $p): ?>
                                    <option value="<?= h($p['patient_id']) ?>">
                                        <?= h($p['last_name'] . ', ' . $p['first_name']) ?>
                                    </option>
                                <?php endforeach; ?>

                            </select>
                        </label>

                    </div>

                    <button class="btn" type="submit">
                        Add task
                    </button>

                </form>

                <div class="item-list item-list-spaced">

                    <?php if (!$tasks): ?>
                        <div class="empty">
                            No tasks recorded.
                        </div>
                    <?php endif; ?>

                    <?php foreach ($tasks as $t): ?>

                        <div class="item">

                            <div>
                                <div class="item-title">
                                    <?= h($t['task_title']) ?>
                                </div>

                                <?php if ($t['task_description']): ?>
                                    <p>
                                        <?= h($t['task_description']) ?>
                                    </p>
                                <?php endif; ?>

                                <div class="meta">
                                    <?= $t['pf']
                                        ? 'Patient: ' . h($t['pf'] . ' ' . $t['pl']) . ' · '
                                        : '' ?>

                                    <?= $t['due_date']
                                        ? 'Due ' . h(date(
                                            'd M Y H:i',
                                            strtotime($t['due_date'])
                                        ))
                                        : 'No due date' ?>

                                    · <?= h($t['task_status']) ?>
                                </div>
                            </div>

                            <div class="task-actions">

                                <form method="post" action="dashboard-actions.php">
                                    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                                    <input type="hidden" name="action" value="task_toggle">
                                    <input type="hidden" name="id" value="<?= h($t['task_id']) ?>">
                                    <input
                                        type="hidden"
                                        name="status"
                                        value="<?= $t['task_status'] === 'completed'
                                            ? 'pending'
                                            : 'completed' ?>"
                                    >

                                    <button class="btn secondary" type="submit">
                                        <?= $t['task_status'] === 'completed'
                                            ? 'Undo'
                                            : 'Complete' ?>
                                    </button>
                                </form>

                                <form
                                    method="post"
                                    action="dashboard-actions.php"
                                    onsubmit="return confirm('Delete this task?')"
                                >
                                    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                                    <input type="hidden" name="action" value="task_delete">
                                    <input type="hidden" name="id" value="<?= h($t['task_id']) ?>">

                                    <button class="btn danger" type="submit">
                                        Delete
                                    </button>
                                </form>

                            </div>

                        </div>

                    <?php endforeach; ?>

                </div>

            </section>

        </div>

        <div>

            <!-- Appointments -->

            <section class="panel" id="appointments">

                <div class="panel-head">
                    <div>
                        <h2>Upcoming appointments</h2>
                        <p>Your next scheduled appointments</p>
                    </div>
                </div>

                <form method="post" action="dashboard-actions.php">

                    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                    <input type="hidden" name="action" value="appointment_add">

                    <label>
                        Appointment title
                        <input name="title" maxlength="255" required>
                    </label>

                    <div class="form-row">

                        <label>
                            Date and time
                            <input type="datetime-local" name="when" required>
                        </label>

                        <label>
                            Patient
                            <select name="patient_id">
                                <option value="">Unlinked</option>

                                <?php foreach ($patients as $p): ?>
                                    <option value="<?= h($p['patient_id']) ?>">
                                        <?= h($p['last_name'] . ', ' . $p['first_name']) ?>
                                    </option>
                                <?php endforeach; ?>

                            </select>
                        </label>

                    </div>

                    <label>
                        Location
                        <input name="location">
                    </label>

                    <label>
                        Notes
                        <textarea name="notes" rows="2"></textarea>
                    </label>

                    <button class="btn" type="submit">
                        Schedule appointment
                    </button>

                </form>

                <div class="item-list item-list-spaced">

                    <?php if (!$appointments): ?>
                        <div class="empty">
                            No upcoming appointments.
                        </div>
                    <?php endif; ?>

                    <?php foreach ($appointments as $a): ?>

                        <div class="item">

                            <div>
                                <div class="item-title">
                                    <?= h($a['appointment_title']) ?>
                                </div>

                                <p>
                                    <?= h(date(
                                        'd M Y · H:i',
                                        strtotime($a['appointment_datetime'])
                                    )) ?>

                                    <?= $a['location']
                                        ? ' · ' . h($a['location'])
                                        : '' ?>
                                </p>

                                <div class="meta">
                                    <?= $a['pf']
                                        ? h($a['pf'] . ' ' . $a['pl'])
                                        : 'No patient linked' ?>
                                </div>
                            </div>

                            <form method="post" action="dashboard-actions.php">
                                <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                                <input type="hidden" name="action" value="appointment_cancel">
                                <input
                                    type="hidden"
                                    name="id"
                                    value="<?= h($a['appointment_id']) ?>"
                                >

                                <button class="btn danger" type="submit">
                                    Cancel
                                </button>
                            </form>

                        </div>

                    <?php endforeach; ?>

                </div>

            </section>

            <!-- Reports -->

            <section class="panel" id="reports">

                <div class="panel-head">
                    <div>
                        <h2>Reports</h2>
                        <p>Recent draft and released reports</p>
                    </div>
                </div>

                <div class="item-list">

                    <?php if (!$reports): ?>
                        <div class="empty">
                            No reports recorded.
                        </div>
                    <?php endif; ?>

                    <?php foreach ($reports as $r): ?>

                        <div class="item">

                            <div>
                                <div class="item-title">
                                    <?= h($r['report_title']) ?>
                                </div>

                                <div class="meta">
                                    <?= $r['pf']
                                        ? h($r['pf'] . ' ' . $r['pl']) . ' · '
                                        : '' ?>

                                    <?= h($r['report_status']) ?>
                                    ·
                                    <?= h(date(
                                        'd M Y',
                                        strtotime($r['created_at'])
                                    )) ?>
                                </div>

                                <?php if ($r['report_summary']): ?>
                                    <p>
                                        <?= h($r['report_summary']) ?>
                                    </p>
                                <?php endif; ?>

                            </div>

                            <span class="tag <?= $r['report_status'] === 'draft'
                                ? 'warn'
                                : '' ?>">
                                <?= h($r['report_status']) ?>
                            </span>

                        </div>

                    <?php endforeach; ?>

                </div>

                <p class="note">
                    Reports should be created and edited from the patient's
                    clinical workflow. This section is an overview only.
                </p>

            </section>

            <!-- Activity -->

            <section class="panel" id="activity">

                <div class="panel-head">
                    <div>
                        <h2>Recent activity</h2>
                        <p>Latest recorded workspace actions</p>
                    </div>
                </div>

                <?php if (!$activity): ?>
                    <div class="empty">
                        No activity recorded yet.
                    </div>
                <?php endif; ?>

                <?php foreach ($activity as $a): ?>

                    <div class="activity">

                        <strong>
                            <?= h(str_replace('_', ' ', $a['action'])) ?>
                        </strong>

                        <div class="meta">
                            <?= h($a['details'] ?? '') ?>
                            ·
                            <?= h($a['entity_type'] ?? '') ?>
                            ·
                            <?= h(date(
                                'd M Y H:i',
                                strtotime($a['created_at'])
                            )) ?>
                        </div>

                    </div>

                <?php endforeach; ?>

            </section>

            <!-- Professional profile -->

            <section class="panel">

                <div class="panel-head">
                    <div>
                        <h2>Professional profile</h2>
                        <p>Account information</p>
                    </div>
                </div>

                <div class="footer-profile">

                    <div>
                        <span>Name</span>
                        <strong>Dr. <?= h($fullName) ?></strong>
                    </div>

                    <div>
                        <span>Speciality</span>
                        <strong>
                            <?= h($doctor['speciality'] ?: 'Not specified') ?>
                        </strong>
                    </div>

                    <div>
                        <span>Institution</span>
                        <strong>
                            <?= h($doctor['institution'] ?: 'Not specified') ?>
                        </strong>
                    </div>

                </div>

            </section>

        </div>

    </div>

    <p class="note">
        CancerInsight is a research and workflow prototype.
        Information shown is not a substitute for clinical judgement.
    </p>

</main>

<script>
    const search = document.getElementById('patientSearch');

    search.addEventListener('input', () => {
        const q = search.value.trim().toLowerCase();

        document.querySelectorAll('#patientList .patient-row').forEach(row => {
            row.hidden = !row.dataset.search.includes(q);
        });
    });
</script>

</body>
</html>
