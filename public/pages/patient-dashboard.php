<?php

session_start();
require_once __DIR__ . '/../../includes/helpers.php';

$placeholderFile = __DIR__ . '/../../includes/placeholder/patient-dashboard-data.php';
$usingPlaceholder = file_exists($placeholderFile);

if ($usingPlaceholder) {
    $data         = require $placeholderFile;
    $currentUser  = $data['user'];
    $patient      = $data['patient'];
    $diagnoses    = $data['diagnoses'];
    $samples      = $data['samples'];
    $appointments = $data['appointments'];
} else {
    // Only patients may open this page
    if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'patient') {
        header('Location: login.php');
        exit();
    }

    require_once __DIR__ . '/../../includes/db.php';
    $userId = $_SESSION['user_id'];

    $stmt = $pdo->prepare('SELECT patient_id, first_name, last_name, birthdate, sex FROM patients WHERE user_id = ?');
    $stmt->execute([$userId]);
    $patient = $stmt->fetch();

    if (!$patient) {
        http_response_code(404);
        exit('No patient record is linked to this account. Please contact your care team.');
    }

    $stmt = $pdo->prepare(
        'SELECT ct.cancer_name, d.date_of_diagnosis, d.stage, d.status
         FROM patient_diagnoses d
         JOIN cancer_types ct ON ct.cancer_type_id = d.cancer_type_id
         WHERE d.patient_id = ?
         ORDER BY d.date_of_diagnosis DESC'
    );
    $stmt->execute([$patient['patient_id']]);
    $diagnoses = $stmt->fetchAll();

    $stmt = $pdo->prepare(
        'SELECT s.sample_code, s.date_detected, COUNT(pm.mutation_id) AS mutation_count
         FROM samples s
         LEFT JOIN patient_mutations pm ON pm.sample_id = s.sample_id
         WHERE s.patient_id = ?
         GROUP BY s.sample_id, s.sample_code, s.date_detected
         ORDER BY s.date_detected DESC'
    );
    $stmt->execute([$patient['patient_id']]);
    $samples = $stmt->fetchAll();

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

    // Audit trail: record that the patient viewed their own record
    $pdo->prepare(
        'INSERT INTO audit_logs (user_id, action, entity_type, entity_id, ip_address)
         VALUES (?, ?, ?, ?, ?)'
    )->execute([$userId, 'view_own_profile', 'patients', $patient['patient_id'], $_SERVER['REMOTE_ADDR'] ?? null]);
}

$today           = date('Y-m-d');
$latestDiagnosis = $diagnoses[0] ?? null;
$latestSample    = $samples[0] ?? null;
$stageLabel      = fn($stage) => $stage === 'unknown' ? 'Not recorded' : 'Stage ' . $stage;

// Upcoming: still to happen and not cancelled or completed
$upcoming = array_values(array_filter($appointments, fn($a) =>
    $a['appointment_date'] >= $today && !in_array($a['status'], ['cancelled', 'completed'], true)));

// Next visit is the earliest confirmed one; requests are counted separately
$nextAppointment = null;
foreach ($upcoming as $a) {
    if ($a['status'] === 'confirmed') {
        $nextAppointment = $a;
        break;
    }
}
$pendingCount = count(array_filter($upcoming, fn($a) => $a['status'] === 'requested'));

// Calendar shows the month of the next visit, or the current month if there is none
$calendarStart = $nextAppointment ? new DateTimeImmutable($nextAppointment['appointment_date']) : new DateTimeImmutable('today');
$monthStart    = $calendarStart->modify('first day of this month');
$monthPrefix   = $monthStart->format('Y-m-');
$daysInMonth   = (int)$monthStart->format('t');
$leadingBlanks = (int)$monthStart->format('N') - 1;   // weeks start on Monday

$byDay = [];
$monthAppointments = [];
foreach ($appointments as $a) {
    if ($a['status'] === 'cancelled') {
        continue;
    }
    $byDay[$a['appointment_date']][] = $a;
    if (strpos($a['appointment_date'], $monthPrefix) === 0) {
        $monthAppointments[] = $a;
    }
}

$cells = array_merge(array_fill(0, $leadingBlanks, null), range(1, $daysInMonth));
while (count($cells) % 7 !== 0) {
    $cells[] = null;
}
$weeks = array_chunk($cells, 7);

$pageTitle   = 'Overview';
$activePage  = 'patient-dashboard';
$pageStyles  = ['patient-dashboard.css'];
$pageScripts = [];
require __DIR__ . '/../../includes/header.php';
?>

<div class="page-header">
    <div>
        <h1>Hello, <?= e($patient['first_name']) ?></h1>
        <p>Your appointments, results and records in one place</p>
    </div>
</div>

<nav class="quick-links" aria-label="Quick access">
    <a class="quick-link" href="appointments.php#book">
        <span class="quick-link-title">Book an appointment</span>
        <span class="muted small-text">Request a visit with your care team</span>
    </a>
    <a class="quick-link" href="results.php">
        <span class="quick-link-title">My results</span>
        <span class="muted small-text">
            <?= $latestSample && $latestSample['date_detected']
                ? 'Latest sample tested ' . e(format_date($latestSample['date_detected']))
                : 'No results yet' ?>
        </span>
    </a>
    <a class="quick-link" href="records.php">
        <span class="quick-link-title">My records</span>
        <span class="muted small-text">Documents and history on file</span>
    </a>
</nav>

<div class="dash-grid">

    <section class="card" aria-labelledby="next-heading">
        <div class="card-header">
            <h2 id="next-heading">Next appointment</h2>
            <a class="small-text" href="appointments.php">All appointments</a>
        </div>

        <?php if ($nextAppointment): ?>
        <p class="next-when">
            <span class="num"><?= e(format_date($nextAppointment['appointment_date'])) ?></span>
            <span class="muted">· <?= e(appointment_time_label($nextAppointment['appointment_time'])) ?></span>
        </p>
        <p><strong><?= e($nextAppointment['appointment_type']) ?></strong> with <?= e(appointment_care_team($nextAppointment)) ?></p>
        <p class="muted"><?= e($nextAppointment['location'] ?? 'Location to be confirmed') ?></p>
        <?php else: ?>
        <p class="muted">You have no confirmed appointments coming up.</p>
        <?php endif; ?>

        <?php if ($pendingCount > 0): ?>
        <p class="small-text muted">
            <?= $pendingCount ?> <?= $pendingCount === 1 ? 'request is' : 'requests are' ?> waiting to be confirmed.
        </p>
        <?php endif; ?>
    </section>

    <section class="card" aria-labelledby="calendar-heading">
        <div class="card-header">
            <h2 id="calendar-heading"><?= e($monthStart->format('F Y')) ?></h2>
            <span class="cal-legend small-text muted">
                <span class="cal-dot cal-confirmed" aria-hidden="true"></span> Confirmed
                <span class="cal-dot cal-requested" aria-hidden="true"></span> Requested
            </span>
        </div>

        <table class="cal">
            <caption class="visually-hidden">Appointments in <?= e($monthStart->format('F Y')) ?></caption>
            <thead>
                <tr>
                    <?php foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $dow): ?>
                    <th scope="col"><?= $dow ?></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($weeks as $week): ?>
                <tr>
                    <?php foreach ($week as $day): ?>
                        <?php if ($day === null): ?>
                        <td class="cal-empty"></td>
                        <?php else:
                            $key = $monthPrefix . str_pad((string)$day, 2, '0', STR_PAD_LEFT);
                            $dayAppts = $byDay[$key] ?? [];
                        ?>
                        <td class="cal-cell<?= $key === $today ? ' cal-today' : '' ?>">
                            <span class="cal-day num"><?= $day ?></span>
                            <?php foreach ($dayAppts as $a): ?>
                            <span class="cal-dot cal-<?= e($a['status']) ?>" aria-hidden="true"></span>
                            <?php endforeach; ?>
                        </td>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <?php if (!$monthAppointments): ?>
        <p class="muted small-text cal-list-empty">No appointments this month.</p>
        <?php else: ?>
        <ul class="cal-list">
            <?php foreach ($monthAppointments as $a): ?>
            <li>
                <span class="num"><?= e(format_date($a['appointment_date'])) ?></span>
                <?= e($a['appointment_type']) ?>
                <span class="muted">· <?= e(appointment_status_label($a['status'])) ?></span>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </section>

</div>

<div class="dash-grid">

    <section class="card" aria-labelledby="diagnosis-heading">
        <div class="card-header">
            <h2 id="diagnosis-heading">Your diagnosis</h2>
        </div>

        <?php if ($latestDiagnosis): ?>
        <dl class="details">
            <div>
                <dt>Cancer type</dt>
                <dd><?= e($latestDiagnosis['cancer_name']) ?></dd>
            </div>
            <div>
                <dt>Stage</dt>
                <dd><?= e($stageLabel($latestDiagnosis['stage'])) ?></dd>
            </div>
            <div>
                <dt>Diagnosed</dt>
                <dd><?= e(format_date($latestDiagnosis['date_of_diagnosis'])) ?></dd>
            </div>
            <div>
                <dt>Status</dt>
                <dd><?= e(ucfirst(str_replace('_', ' ', $latestDiagnosis['status'] ?? ''))) ?></dd>
            </div>
        </dl>
        <?php else: ?>
        <p class="muted">No diagnosis is recorded yet.</p>
        <?php endif; ?>

        <p class="small-text"><a href="results.php#diagnosis-heading">See full diagnosis and results</a></p>
    </section>

    <section class="card" aria-labelledby="details-heading">
        <div class="card-header">
            <h2 id="details-heading">Your details</h2>
            <a class="small-text" href="settings.php">Settings</a>
        </div>
        <dl class="details">
            <div>
                <dt>Patient ID</dt>
                <dd class="num"><?= e($patient['patient_id']) ?></dd>
            </div>
            <div>
                <dt>Date of birth</dt>
                <dd><?= e(format_date($patient['birthdate'])) ?></dd>
            </div>
            <div>
                <dt>Age</dt>
                <dd><?= e(age_from_birthdate($patient['birthdate'])) ?></dd>
            </div>
            <div>
                <dt>Sex</dt>
                <dd><?= e(ucfirst($patient['sex'])) ?></dd>
            </div>
        </dl>
        <p class="muted small-text">Please contact your care team to update details.</p>
    </section>

</div>

<?php require __DIR__ . '/../../includes/footer.php'; ?>
