<?php
/*
 * Prediction feedback for oncologists (oncologist/prediction-feedback.php?id=<prediction_id>)
 *
 * The oncologist rates how useful an AI prediction was for their patient (1-5) and may add a
 * comment: the same form researchers use (includes/partials/feedback-form.php), posted to
 * oncologist/feedback-save.php. Feedback goes in the shared `feedback` table, so researchers
 * see it on the prediction comparison page, Doctor detail and Model performance.
 *
 *   1. Header       patient, model, run date
 *   2. Summary      the model's call and top probabilities · your initial assessment ·
 *                   the recorded diagnosis
 *   3. Notice       decision support only, with the model's evaluated accuracy
 *   4. My feedback  the form, pre-filled with this doctor's saved feedback
 *
 * Only this doctor's own feedback is shown: researchers' feedback stays on the researcher pages.
 * Access: the doctor ran the prediction, or the patient is assigned to them (oncologist_patients).
 * Anything else, including a malformed id, gets the same "not available" page.
 */

require_once __DIR__ . '/../../../includes/feedback.php';    // also loads research.php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'oncologist') {
    header('Location: ../login.php');
    exit();
}
require_once __DIR__ . '/../../../includes/db.php';
$me = (int)$_SESSION['user_id'];

$pageTitle   = 'Prediction feedback';
$activePage  = 'patients';                    // reached from a patient's page
$pageStyles  = ['research-prediction.css'];       // the stage cards and the feedback form
$pageScripts = ['research-prediction.js'];        // comment counter, no double submit

$types = cancer_types($pdo);
$typeOf = fn($id) => $id === null ? null : ($types[(int)$id] ?? null);

// ---------------------------------------------------------------------------
// Which prediction? (int) turns anything that isn't a number into 0
// ---------------------------------------------------------------------------
$predictionId = (int)($_GET['id'] ?? 0);
$prediction = null;
if ($predictionId > 0 && oncologist_can_see_prediction($pdo, $me, $predictionId)) {
    $stmt = $pdo->prepare('SELECT p.prediction_id, p.patient_id, p.user_id, p.model_used, p.created_at,
                                  pt.first_name, pt.last_name
                           FROM predictions p JOIN patients pt ON pt.patient_id = p.patient_id
                           WHERE p.prediction_id = ?');
    $stmt->execute([$predictionId]);
    $prediction = $stmt->fetch() ?: null;
}

if (!$prediction) {
    http_response_code(404);
    $pageTitle = 'Prediction not available';
    require __DIR__ . '/../../../includes/header.php';
    ?>
    <nav class="breadcrumb" aria-label="Breadcrumb"><a href="patients.php">Patients</a></nav>
    <section class="card not-available">
        <h1>This prediction isn't available</h1>
        <p class="muted">The link may be wrong, or the prediction is for a patient who isn't assigned to you.</p>
        <a class="btn" href="patients.php">Back to patients</a>
    </section>
    <?php
    require __DIR__ . '/../../../includes/footer.php';
    exit();
}
$patientId = (int)$prediction['patient_id'];

// ---------------------------------------------------------------------------
// 2. Summary: probabilities, my initial assessment, recorded diagnosis
// ---------------------------------------------------------------------------
$stmt = $pdo->prepare('SELECT cancer_type_id, prediction_probability FROM prediction_results
                       WHERE prediction_id = ? ORDER BY prediction_probability DESC, cancer_type_id LIMIT 5');
$stmt->execute([$predictionId]);
$topProbabilities = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);           // type id => probability
$callId = array_key_first($topProbabilities);

$assessment = null;
if (table_exists($pdo, 'clinician_assessments')) {
    $stmt = $pdo->prepare('SELECT cancer_type_id, assessment_reasoning, created_at FROM clinician_assessments
                           WHERE patient_id = ? AND user_id = ? ORDER BY created_at DESC, assessment_id DESC LIMIT 1');
    $stmt->execute([$patientId, $me]);
    $assessment = $stmt->fetch() ?: null;
}

$stmt = $pdo->prepare('SELECT cancer_type_id, date_of_diagnosis FROM patient_diagnoses
                       WHERE patient_id = ? ORDER BY date_of_diagnosis DESC, diagnosis_id DESC LIMIT 1');
$stmt->execute([$patientId]);
$diagnosis = $stmt->fetch() ?: null;

// ---------------------------------------------------------------------------
// 4. My feedback (saved row, or what I typed if the last submit failed)
// ---------------------------------------------------------------------------
$feedbackSaved = feedback_mine($pdo, $predictionId, $me);
$feedbackState = feedback_form_state($feedbackSaved);

audit($pdo, $me, 'view_prediction_feedback', 'predictions', $predictionId);

$pageTitle = 'Feedback · ' . $prediction['first_name'] . ' ' . $prediction['last_name'];
require __DIR__ . '/../../../includes/header.php';
?>

<!-- ===================================================================
     1. Header
     =================================================================== -->
<nav class="breadcrumb" aria-label="Breadcrumb">
    <a href="patients.php">Patients</a> ›
    <a href="patient-details.php?patient_id=<?= $patientId ?>"><?= e($prediction['first_name'] . ' ' . $prediction['last_name']) ?></a> ›
    Prediction feedback
</nav>

<div class="page-header">
    <div class="prediction-heading">
        <h1>Feedback on the AI prediction</h1>
        <div class="heading-chips">
            <span class="chip"><?= e($prediction['first_name'] . ' ' . $prediction['last_name']) ?> · Patient <?= $patientId ?></span>
            <span class="chip"><?= e(model_label($prediction['model_used'])) ?></span>
            <span class="chip">Run <?= e(format_date($prediction['created_at'])) ?></span>
        </div>
    </div>
</div>

<!-- ===================================================================
     2. Summary cards
     =================================================================== -->
<div class="stages">
    <section class="stage" aria-labelledby="stage-model">
        <h2 id="stage-model" class="stage-label">Model's call</h2>
        <?php if ($callId !== null): ?>
        <p class="stage-main"><?= cancer_chip($typeOf($callId)) ?> <span class="num"><?= pct($topProbabilities[$callId], 1) ?></span></p>
        <dl class="stage-details">
            <div><dt>Next most likely</dt>
                <dd><?php foreach (array_slice($topProbabilities, 1, null, true) as $typeId => $p): ?>
                    <span class="next-type"><?= cancer_chip($typeOf($typeId)) ?> <span class="num"><?= pct($p, 1) ?></span></span>
                <?php endforeach; ?></dd></div>
        </dl>
        <?php else: ?>
        <p class="stage-main muted">No results saved</p>
        <?php endif; ?>
    </section>

    <section class="stage<?= $assessment ? '' : ' stage-pending' ?>" aria-labelledby="stage-mine">
        <h2 id="stage-mine" class="stage-label">Your initial assessment</h2>
        <?php if ($assessment): ?>
        <p class="stage-main"><?= cancer_chip($typeOf($assessment['cancer_type_id'])) ?></p>
        <dl class="stage-details">
            <div><dt>Agrees with the model</dt><dd><?= correct_mark((int)$assessment['cancer_type_id'] === (int)$callId) ?></dd></div>
            <div><dt>Reasoning</dt><dd class="stage-text"><?= nl2br(e($assessment['assessment_reasoning'])) ?></dd></div>
        </dl>
        <?php else: ?>
        <p class="stage-main">Not recorded</p>
        <p class="muted small-text"><a href="patient-details.php?patient_id=<?= $patientId ?>">Record it on the patient page</a>.</p>
        <?php endif; ?>
    </section>

    <section class="stage<?= $diagnosis ? '' : ' stage-pending' ?>" aria-labelledby="stage-dx">
        <h2 id="stage-dx" class="stage-label">Recorded diagnosis</h2>
        <?php if ($diagnosis): ?>
        <p class="stage-main"><?= cancer_chip($typeOf($diagnosis['cancer_type_id'])) ?></p>
        <dl class="stage-details">
            <div><dt>Cancer type</dt><dd><?= e($typeOf($diagnosis['cancer_type_id'])['name'] ?? '—') ?></dd></div>
            <div><dt>Diagnosed</dt><dd><?= e(format_date($diagnosis['date_of_diagnosis'])) ?></dd></div>
        </dl>
        <?php else: ?>
        <p class="stage-main muted">None recorded</p>
        <?php endif; ?>
    </section>
</div>

<!-- ===================================================================
     3. The model's limitations, shown with every prediction
     =================================================================== -->
<aside class="notice notice-info" aria-label="Limitations of the model">
    <strong>Decision support only, not a diagnosis.</strong>
    <?= e(MODEL_NOTES[$prediction['model_used']] ?? "This model's evaluation isn't recorded.") ?>
    Not clinically validated; a diagnosis must be confirmed by pathology.
</aside>

<!-- ===================================================================
     4. My feedback: the form researchers use too (includes/partials/feedback-form.php)
     =================================================================== -->
<?php
$feedbackAction = 'feedback-save.php';
$feedbackIntro  = 'Your rating and comment go to the research team, who use doctors\' feedback to judge and improve the model. Only your own feedback is shown here.';
$commentHint    = 'For example: did it agree with your assessment, did it change your thinking, anything that looked wrong';
require __DIR__ . '/../../../includes/partials/feedback-form.php';
?>

<?php require __DIR__ . '/../../../includes/footer.php'; ?>
