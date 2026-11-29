<?php

session_start();
require_once __DIR__ . '/../../includes/helpers.php';

$placeholderFile = __DIR__ . '/../../includes/placeholder/patient-dashboard-data.php';
$usingPlaceholder = file_exists($placeholderFile);

if ($usingPlaceholder) {
    $data         = require $placeholderFile;
    $currentUser  = $data['user'];
    $patient      = $data['patient'];
    $appointments = $data['appointments'];
} else {
    if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'patient') {
        header('Location: login.php');
        exit();
    }

    require_once __DIR__ . '/../../includes/db.php';

    $stmt = $pdo->prepare('SELECT patient_id, first_name, last_name FROM patients WHERE user_id = ?');
    $stmt->execute([$_SESSION['user_id']]);
    $patient = $stmt->fetch();

    if (!$patient) {
        http_response_code(404);
        exit('No patient record is linked to this account. Please contact your care team.');
    }

    $stmt = $pdo->prepare(
        'SELECT a.appointment_id, a.appointment_date, a.appointment_time, a.appointment_type,
                a.location, a.status, pr.first_name AS prof_first, pr.last_name AS prof_last
         FROM appointments a
         LEFT JOIN professionals pr ON pr.professional_id = a.professional_id
         WHERE a.patient_id = ?
         ORDER BY a.appointment_date, a.appointment_time'
    );
    $stmt->execute([$patient['patient_id']]);
    $appointments = $stmt->fetchAll();
}

$today = date('Y-m-d');

// Booking request. Saved only when the database is in use.
$formError = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$usingPlaceholder) {
    if (!hash_equals(csrf_token(), $_POST['csrf_token'] ?? '')) {
        http_response_code(400);
        exit('Your session has expired. Please go back and try again.');
    }

    $type          = $_POST['appointment_type'] ?? '';
    $preferredDate = $_POST['preferred_date'] ?? '';
    $note          = trim($_POST['note'] ?? '');

    $dateObj     = DateTimeImmutable::createFromFormat('Y-m-d', $preferredDate);
    $dateIsValid = $dateObj !== false && $dateObj->format('Y-m-d') === $preferredDate && $preferredDate >= $today;

    if (!in_array($type, APPOINTMENT_TYPES, true)) {
        $formError = 'Please choose the type of appointment.';
    } elseif (!$dateIsValid) {
        $formError = 'Please choose a date from today onwards.';
    } elseif (mb_strlen($note) > 500) {
        $formError = 'Your note must be 500 characters or fewer.';
    } else {
        $pdo->prepare(
            'INSERT INTO appointments (patient_id, appointment_date, appointment_type, status, requested_note)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([$patient['patient_id'], $preferredDate, $type, 'requested', $note !== '' ? $note : null]);

        $pdo->prepare(
            'INSERT INTO audit_logs (user_id, action, entity_type, entity_id, ip_address)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([$_SESSION['user_id'], 'request_appointment', 'appointments', $pdo->lastInsertId(), $_SERVER['REMOTE_ADDR'] ?? null]);

        // Post-redirect-get so a refresh does not send the request twice
        header('Location: appointments.php?requested=1#book');
        exit();
    }
}

// Upcoming: still to happen and not cancelled or completed. Everything else is past.
$upcoming    = array_values(array_filter($appointments, fn($a) =>
    $a['appointment_date'] >= $today && !in_array($a['status'], ['cancelled', 'completed'], true)));
$upcomingIds = array_column($upcoming, 'appointment_id');
$past        = array_reverse(array_values(array_filter($appointments, fn($a) =>
    !in_array($a['appointment_id'], $upcomingIds, false))));

$pageTitle   = 'Appointments';
$activePage  = 'appointments';
$pageStyles  = ['patient-dashboard.css'];
$pageScripts = [];
require __DIR__ . '/../../includes/header.php';
?>

<div class="page-header">
    <div>
        <h1>Appointments</h1>
        <p>Your upcoming visits with your care team, and requests for new ones</p>
    </div>
</div>

<?php if ($usingPlaceholder): ?>
<div class="placeholder-banner"><p>Demo data: booking requests are not saved in this view.</p></div>
<?php endif; ?>

<?php if (isset($_GET['requested'])): ?>
<p class="notice notice-success" role="status">Your request has been sent. Your care team will confirm the date and time.</p>
<?php endif; ?>

<section class="card" aria-labelledby="upcoming-heading">
    <div class="card-header">
        <h2 id="upcoming-heading">Upcoming</h2>
    </div>

    <?php if (!$upcoming): ?>
    <p class="muted">No upcoming appointments.</p>
    <?php else: ?>
    <ul class="appt-list">
        <?php foreach ($upcoming as $a): ?>
        <li class="appt-item">
            <div class="appt-date">
                <span class="num"><?= e(format_date($a['appointment_date'])) ?></span>
                <span class="muted small-text"><?= e(appointment_time_label($a['appointment_time'])) ?></span>
            </div>
            <div class="appt-body">
                <strong><?= e($a['appointment_type']) ?></strong>
                <span class="muted">with <?= e(appointment_care_team($a)) ?></span>
                <span class="muted small-text"><?= e($a['location'] ?? 'Location to be confirmed') ?></span>
            </div>
            <span class="<?= e(appointment_chip_class($a['status'])) ?>"><?= e(appointment_status_label($a['status'])) ?></span>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
</section>

<section class="card" aria-labelledby="past-heading">
    <div class="card-header">
        <h2 id="past-heading">Past appointments</h2>
    </div>

    <?php if (!$past): ?>
    <p class="muted">No past appointments yet.</p>
    <?php else: ?>
    <ul class="appt-list">
        <?php foreach ($past as $a): ?>
        <li class="appt-item">
            <div class="appt-date">
                <span class="num"><?= e(format_date($a['appointment_date'])) ?></span>
                <span class="muted small-text"><?= e(appointment_time_label($a['appointment_time'])) ?></span>
            </div>
            <div class="appt-body">
                <strong><?= e($a['appointment_type']) ?></strong>
                <span class="muted">with <?= e(appointment_care_team($a)) ?></span>
                <span class="muted small-text"><?= e($a['location'] ?? '') ?></span>
            </div>
            <span class="<?= e(appointment_chip_class($a['status'])) ?>"><?= e(appointment_status_label($a['status'])) ?></span>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
</section>

<section class="card" id="book" aria-labelledby="book-heading">
    <div class="card-header">
        <h2 id="book-heading">Request an appointment</h2>
    </div>
    <p class="muted">Choose a preferred date. Your care team will confirm the time with you.</p>

    <?php if ($formError): ?>
    <p class="notice notice-error" role="alert"><?= e($formError) ?></p>
    <?php endif; ?>

    <form method="post" action="appointments.php#book" class="booking-form">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

        <div class="field">
            <label for="appointment_type">Type of appointment</label>
            <select id="appointment_type" name="appointment_type" required>
                <option value="">Choose…</option>
                <?php foreach (APPOINTMENT_TYPES as $t): ?>
                <option value="<?= e($t) ?>"<?= ($_POST['appointment_type'] ?? '') === $t ? ' selected' : '' ?>><?= e($t) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="field">
            <label for="preferred_date">Preferred date</label>
            <input type="date" id="preferred_date" name="preferred_date" min="<?= e($today) ?>"
                   value="<?= e($_POST['preferred_date'] ?? '') ?>" required>
        </div>

        <div class="field">
            <label for="note">Anything we should know? <span class="muted">(optional)</span></label>
            <textarea id="note" name="note" rows="3" maxlength="500"><?= e($_POST['note'] ?? '') ?></textarea>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary"<?= $usingPlaceholder ? ' disabled' : '' ?>>Send request</button>
        </div>
    </form>
</section>

<?php require __DIR__ . '/../../includes/footer.php'; ?>
