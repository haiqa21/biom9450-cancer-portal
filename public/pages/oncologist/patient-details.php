<?php
session_start();
require_once __DIR__ . '/../../../includes/db.php';

// Authentication
if (!isset($_SESSION['user_id'], $_SESSION['role']) || $_SESSION['role'] !== 'oncologist') {
    header('Location: ../login.php');
    exit;
}
$user_id = (int) $_SESSION['user_id'];

// Accept both parameter names: dashboard uses patient_id; older links may use id.
$rawPatientId = $_GET['patient_id'] ?? $_GET['id'] ?? $_POST['patient_id'] ?? $_POST['id'] ?? null;
$patient_id = filter_var($rawPatientId, FILTER_VALIDATE_INT);
if (!$patient_id || $patient_id < 1) {
    http_response_code(400);
    exit('Invalid patient ID.');
}

function h($value): string {
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}
function formatDate($date): string {
    if (!$date) return 'Not recorded';
    $timestamp = strtotime((string)$date);
    return $timestamp ? date('d M Y', $timestamp) : 'Not recorded';
}
function consentLabel($consent): string {
    return $consent ? ucfirst((string)$consent['consent_status']) : 'Not recorded';
}

// CSRF token
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$csrf = $_SESSION['csrf'];
$assessmentError = '';
$assessmentMessage = '';

try {
    // Verify patient assignment BEFORE any patient-specific operation or POST handling.
    $stmt = $pdo->prepare("SELECT p.* FROM patients p
        INNER JOIN oncologist_patients op ON op.patient_id = p.patient_id
        WHERE p.patient_id = ? AND op.user_id = ? AND op.assignment_status = 'active'
        LIMIT 1");
    $stmt->execute([$patient_id, $user_id]);
    $patient = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$patient) {
        http_response_code(404);
        exit('Patient not found or you do not have permission to access this patient.');
    }

    // Retrieve latest consent record per consent type.
    $stmt = $pdo->prepare("SELECT pc.* FROM patient_consents pc
        INNER JOIN (SELECT consent_type, MAX(consent_id) AS latest_id
            FROM patient_consents WHERE patient_id = ? GROUP BY consent_type) latest
        ON pc.consent_id = latest.latest_id ORDER BY pc.consent_type");
    $stmt->execute([$patient_id]);
    $consentRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $consents = ['ai_processing' => null, 'research' => null];
    foreach ($consentRows as $consent) {
        if (array_key_exists($consent['consent_type'], $consents)) {
            $consents[$consent['consent_type']] = $consent;
        }
    }

    // Current oncologist's latest independent assessment, if any.
    $stmt = $pdo->prepare("SELECT ca.*, ct.cancer_name, ct.cancer_code,
            prof.first_name, prof.last_name
        FROM clinician_assessments ca
        INNER JOIN cancer_types ct ON ct.cancer_type_id = ca.cancer_type_id
        INNER JOIN professionals prof ON prof.user_id = ca.user_id
        WHERE ca.patient_id = ? AND ca.user_id = ?
        ORDER BY ca.created_at DESC LIMIT 1");
    $stmt->execute([$patient_id, $user_id]);
    $myLatestAssessment = $stmt->fetch(PDO::FETCH_ASSOC);
    $hasAssessment = (bool)$myLatestAssessment;

    // Handle independent clinical assessment submission.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_assessment'])) {
        $postedCsrf = $_POST['csrf'] ?? '';
        if (!is_string($postedCsrf) || !hash_equals($_SESSION['csrf'], $postedCsrf)) {
            $assessmentError = 'Invalid form session. Please refresh and try again.';
        } elseif ($hasAssessment) {
            $assessmentError = 'You have already recorded an initial assessment for this patient. Review it below.';
        } else {
            $cancer_type_id = filter_var($_POST['cancer_type_id'] ?? null, FILTER_VALIDATE_INT);
            $assessment_reasoning = trim((string)($_POST['assessment_reasoning'] ?? ''));
            $supporting_findings = trim((string)($_POST['supporting_findings'] ?? ''));

            if (!$cancer_type_id || $cancer_type_id < 1) {
                $assessmentError = 'Please select a cancer type.';
            } elseif ($assessment_reasoning === '') {
                $assessmentError = 'Please enter your clinical reasoning.';
            } else {
                $check = $pdo->prepare('SELECT cancer_type_id FROM cancer_types WHERE cancer_type_id = ?');
                $check->execute([$cancer_type_id]);
                if (!$check->fetchColumn()) {
                    $assessmentError = 'The selected cancer type is invalid.';
                } else {
                    // Re-check assignment and prevent duplicate initial assessment at write time.
                    $assignmentCheck = $pdo->prepare("SELECT 1 FROM oncologist_patients
                        WHERE user_id = ? AND patient_id = ? AND assignment_status = 'active' LIMIT 1");
                    $assignmentCheck->execute([$user_id, $patient_id]);
                    if (!$assignmentCheck->fetchColumn()) {
                        http_response_code(403);
                        exit('You are not assigned to this patient.');
                    }
                    $duplicateCheck = $pdo->prepare('SELECT 1 FROM clinician_assessments WHERE patient_id = ? AND user_id = ? LIMIT 1');
                    $duplicateCheck->execute([$patient_id, $user_id]);
                    if ($duplicateCheck->fetchColumn()) {
                        $assessmentError = 'An initial assessment already exists. Refresh this page to view it.';
                    } else {
                        $insert = $pdo->prepare("INSERT INTO clinician_assessments
                            (patient_id, user_id, cancer_type_id, assessment_reasoning, supporting_findings)
                            VALUES (?, ?, ?, ?, ?)");
                        $insert->execute([$patient_id, $user_id, $cancer_type_id, $assessment_reasoning,
                            $supporting_findings !== '' ? $supporting_findings : null]);
                        header('Location: patient-details.php?patient_id=' . $patient_id . '&assessment=saved');
                        exit;
                    }
                }
            }
        }
    }
    if (($_GET['assessment'] ?? '') === 'saved') {
        $assessmentMessage = 'Clinical assessment saved successfully.';
    }

    // Age (birthdate may be null).
    $age = null;
    if (!empty($patient['birthdate'])) {
        try { $age = (new DateTime($patient['birthdate']))->diff(new DateTime())->y; }
        catch (Throwable $e) { $age = null; }
    }

    // Cancer types available for assessment.
    $cancerTypes = $pdo->query('SELECT cancer_type_id, cancer_name, cancer_code FROM cancer_types ORDER BY cancer_name')->fetchAll(PDO::FETCH_ASSOC);

    // Diagnoses
    $stmt = $pdo->prepare("SELECT d.*, ct.cancer_name, ct.cancer_code FROM patient_diagnoses d
        INNER JOIN cancer_types ct ON ct.cancer_type_id = d.cancer_type_id
        WHERE d.patient_id = ? ORDER BY d.date_of_diagnosis DESC");
    $stmt->execute([$patient_id]);
    $diagnoses = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Treatments
    $stmt = $pdo->prepare("SELECT t.*, d.cancer_type_id FROM patient_treatments t
        INNER JOIN patient_diagnoses d ON d.diagnosis_id = t.diagnosis_id
        WHERE d.patient_id = ? ORDER BY t.start_date DESC");
    $stmt->execute([$patient_id]);
    $treatments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Samples
    $stmt = $pdo->prepare('SELECT * FROM samples WHERE patient_id = ? ORDER BY date_detected DESC');
    $stmt->execute([$patient_id]);
    $samples = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Mutation details for patient's samples.
    $stmt = $pdo->prepare("SELECT pm.sample_id, pm.allele_frequency, m.mutation_id,
            m.genomic_position, m.original_allele, m.altered_allele, m.mutation_type,
            m.clinical_significance, m.genome_assembly, g.gene_symbol, g.chromosome
        FROM patient_mutations pm
        INNER JOIN mutations m ON m.mutation_id = pm.mutation_id
        INNER JOIN genes g ON g.gene_id = m.gene_id
        INNER JOIN samples s ON s.sample_id = pm.sample_id
        WHERE s.patient_id = ? ORDER BY s.sample_id, g.gene_symbol");
    $stmt->execute([$patient_id]);
    $mutationRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $mutationsBySample = [];
    foreach ($mutationRows as $mutation) $mutationsBySample[$mutation['sample_id']][] = $mutation;

    // Assessment history for this patient (across assigned clinicians).
    $stmt = $pdo->prepare("SELECT ca.assessment_id, ca.assessment_reasoning, ca.supporting_findings,
            ca.created_at, ct.cancer_name, ct.cancer_code, prof.first_name, prof.last_name
        FROM clinician_assessments ca INNER JOIN cancer_types ct ON ct.cancer_type_id = ca.cancer_type_id
        INNER JOIN professionals prof ON prof.user_id = ca.user_id
        WHERE ca.patient_id = ? ORDER BY ca.created_at DESC");
    $stmt->execute([$patient_id]);
    $clinicalAssessments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // AI results are only queried/displayed if the latest AI consent is granted AND
    // this oncologist has recorded an independent assessment.
    $aiConsentGranted = $consents['ai_processing'] && $consents['ai_processing']['consent_status'] === 'granted';
    $aiPredictions = [];
    if ($aiConsentGranted && $hasAssessment) {
        $stmt = $pdo->prepare("SELECT p.prediction_id, p.model_used, p.created_at,
                ct.cancer_name, ct.cancer_code, pr.prediction_probability
            FROM predictions p INNER JOIN prediction_results pr ON pr.prediction_id = p.prediction_id
            INNER JOIN cancer_types ct ON ct.cancer_type_id = pr.cancer_type_id
            WHERE p.patient_id = ? ORDER BY p.created_at DESC, pr.prediction_probability DESC");
        $stmt->execute([$patient_id]);
        $aiPredictions = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // One row per prediction for the feedback list, with my rating if I've given one
        // (oncologist/prediction-feedback.php; the research team sees this feedback)
        $stmt = $pdo->prepare("SELECT p.prediction_id, p.model_used, p.created_at, f.feedback_rating
            FROM predictions p
            LEFT JOIN feedback f ON f.feedback_id = (SELECT MAX(f2.feedback_id) FROM feedback f2
                                                    WHERE f2.prediction_id = p.prediction_id AND f2.user_id = ?)
            WHERE p.patient_id = ? ORDER BY p.created_at DESC, p.prediction_id DESC");
        $stmt->execute([$user_id, $patient_id]);
        $myPredictionFeedback = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

} catch (PDOException $e) {
    error_log('Patient details error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load patient details. Please try again later.');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Patient Details | CancerInsight</title>
    <link rel="stylesheet" href="../styles/palette.css">
    <link rel="stylesheet" href="../styles/app.css">
    <link rel="stylesheet" href="../styles/dashboard.css">
    <link rel="stylesheet" href="../styles/patient-details.css">
</head>
<body>
<main class="patient-details-page">
    <a href="patients.php" class="back-link">&larr; Back to Patient Directory</a>
    <header class="patient-header">
        <div><p class="eyebrow">PATIENT RECORD</p><h1><?= h($patient['first_name'] . ' ' . $patient['last_name']) ?></h1><p>Patient ID: <?= h($patient['patient_id']) ?></p></div>
    </header>

    <section class="details-section">
        <h2>Personal Information</h2>
        <div class="details-grid">
            <div><span>Full Name</span><strong><?= h($patient['first_name'] . ' ' . $patient['last_name']) ?></strong></div>
            <div><span>Age</span><strong><?= $age !== null ? h($age) . ' years' : 'Not recorded' ?></strong></div>
            <div><span>Date of Birth</span><strong><?= h(formatDate($patient['birthdate'])) ?></strong></div>
            <div><span>Sex</span><strong><?= h(ucfirst($patient['sex'] ?? 'Not recorded')) ?></strong></div>
            <div><span>Country</span><strong><?= h($patient['country'] ?? 'Not recorded') ?></strong></div>
            <div><span>Patient ID</span><strong><?= h($patient['patient_id']) ?></strong></div>
        </div>
    </section>

    <section class="details-section">
        <h2>Diagnoses</h2>
        <?php if (!$diagnoses): ?><p>No diagnoses recorded.</p><?php else: ?>
            <?php foreach ($diagnoses as $diagnosis): ?>
                <article class="record-card"><h3><?= h($diagnosis['cancer_name']) ?></h3>
                    <p>TCGA code: <strong><?= h($diagnosis['cancer_code']) ?></strong></p>
                    <div class="details-grid">
                        <div><span>Date of Diagnosis</span><strong><?= h(formatDate($diagnosis['date_of_diagnosis'])) ?></strong></div>
                        <div><span>Stage</span><strong><?= h($diagnosis['stage'] ?? 'Not recorded') ?></strong></div>
                        <div><span>Status</span><strong><?= h(ucfirst($diagnosis['status'] ?? 'Not recorded')) ?></strong></div>
                    </div>
                    <h4>Treatment History</h4>
                    <?php $diagnosisTreatments = array_filter($treatments, fn($t) => $t['diagnosis_id'] == $diagnosis['diagnosis_id']); ?>
                    <?php if (!$diagnosisTreatments): ?><p>No treatments recorded.</p><?php else: ?>
                        <?php foreach ($diagnosisTreatments as $treatment): ?>
                            <div class="record-item"><strong><?= h($treatment['treatment_type']) ?></strong>
                                <p><?= h($treatment['treatment_description'] ?: 'No description recorded.') ?></p>
                                <p><?= h(formatDate($treatment['start_date'])) ?> – <?= h(formatDate($treatment['end_date'])) ?></p>
                                <span><?= h(ucfirst($treatment['status'] ?? 'Not recorded')) ?></span></div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>

    <section class="details-section"><h2>Genetic Samples and Mutations</h2>
        <?php if (!$samples): ?><p>No genetic samples recorded.</p><?php else: ?>
            <?php foreach ($samples as $sample): ?><article class="record-card"><h3>Sample: <?= h($sample['sample_code']) ?></h3><p>Date detected: <?= h(formatDate($sample['date_detected'])) ?></p>
                <?php $sampleMutations = $mutationsBySample[$sample['sample_id']] ?? []; ?>
                <?php if (!$sampleMutations): ?><p>No mutations recorded for this sample.</p><?php else: ?>
                    <div class="table-wrapper"><table><thead><tr><th>Gene</th><th>Chromosome</th><th>Position</th><th>Mutation</th><th>Type</th><th>Clinical Significance</th><th>Allele Frequency</th></tr></thead><tbody>
                        <?php foreach ($sampleMutations as $mutation): ?><tr>
                            <td><?= h($mutation['gene_symbol']) ?></td><td><?= h($mutation['chromosome']) ?></td><td><?= h($mutation['genomic_position']) ?></td>
                            <td><?= h($mutation['original_allele'] ?? '-') ?> &rarr; <?= h($mutation['altered_allele'] ?? '-') ?></td><td><?= h($mutation['mutation_type']) ?></td>
                            <td><?= h(ucwords(str_replace('_', ' ', $mutation['clinical_significance'] ?? 'Not recorded'))) ?></td>
                            <td><?= $mutation['allele_frequency'] !== null ? h(number_format((float)$mutation['allele_frequency'] * 100, 2)) . '%' : 'Not recorded' ?></td>
                        </tr><?php endforeach; ?></tbody></table></div>
                <?php endif; ?></article>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>

    <section class="details-section"><h2>Patient Consent</h2><div class="details-grid">
        <div><span>AI Processing Consent</span><strong><?= h(consentLabel($consents['ai_processing'])) ?></strong><?php if ($consents['ai_processing']): ?><p>Recorded: <?= h(formatDate($consents['ai_processing']['recorded_at'] ?? null)) ?></p><?php endif; ?></div>
        <div><span>Research Consent</span><strong><?= h(consentLabel($consents['research'])) ?></strong><?php if ($consents['research']): ?><p>Recorded: <?= h(formatDate($consents['research']['recorded_at'] ?? null)) ?></p><?php endif; ?></div>
    </div></section>

    <section class="details-section"><h2>Clinical Assessment</h2>
        <p>Record your independent clinical assessment before reviewing any AI-generated predictions.</p>
        <?php if ($assessmentMessage): ?><p class="success-message"><?= h($assessmentMessage) ?></p><?php endif; ?>
        <?php if ($assessmentError): ?><p class="error-message"><?= h($assessmentError) ?></p><?php endif; ?>
        <?php if ($myLatestAssessment): ?>
            <article class="record-card"><h3>Your initial assessment</h3><p><strong>Suspected cancer type:</strong> <?= h($myLatestAssessment['cancer_name']) ?> (<?= h($myLatestAssessment['cancer_code']) ?>)</p>
                <p><strong>Recorded:</strong> <?= h(formatDate($myLatestAssessment['created_at'])) ?></p><p><strong>Clinical reasoning:</strong></p><p><?= nl2br(h($myLatestAssessment['assessment_reasoning'])) ?></p>
                <p><strong>Supporting findings:</strong></p><p><?= nl2br(h($myLatestAssessment['supporting_findings'] ?: 'None recorded.')) ?></p></article>
            <p>Your initial assessment has been recorded. The assessment form is locked to preserve the independent assessment step.</p>
        <?php else: ?>
            <form method="POST" action="patient-details.php?patient_id=<?= (int)$patient_id ?>">
                <input type="hidden" name="patient_id" value="<?= (int)$patient_id ?>"><input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                <div><label for="cancer_type_id">Suspected cancer type</label><select name="cancer_type_id" id="cancer_type_id" required><option value="">Select cancer type</option>
                    <?php foreach ($cancerTypes as $type): ?><option value="<?= (int)$type['cancer_type_id'] ?>"><?= h($type['cancer_name']) ?> (<?= h($type['cancer_code']) ?>)</option><?php endforeach; ?></select></div>
                <div><label for="assessment_reasoning">Clinical reasoning</label><textarea name="assessment_reasoning" id="assessment_reasoning" rows="5" required placeholder="Explain your independent clinical assessment..."></textarea></div>
                <div><label for="supporting_findings">Supporting findings</label><textarea name="supporting_findings" id="supporting_findings" rows="4" placeholder="Record relevant symptoms, test results, mutation findings or other evidence..."></textarea></div>
                <button type="submit" name="submit_assessment" value="1" class="ci-button">Save Clinical Assessment</button>
            </form>
        <?php endif; ?>
    </section>

    <section class="details-section"><h2>Clinical Assessment History</h2>
        <?php if (!$clinicalAssessments): ?><p>No clinical assessments have been recorded.</p><?php else: ?>
            <?php foreach ($clinicalAssessments as $assessment): ?><article class="record-card"><h3><?= h($assessment['cancer_name']) ?> (<?= h($assessment['cancer_code']) ?>)</h3><p><strong>Clinician:</strong> <?= h($assessment['first_name'] . ' ' . $assessment['last_name']) ?></p><p><strong>Recorded:</strong> <?= h(formatDate($assessment['created_at'])) ?></p><p><strong>Reasoning:</strong></p><p><?= nl2br(h($assessment['assessment_reasoning'])) ?></p><p><strong>Supporting findings:</strong></p><p><?= nl2br(h($assessment['supporting_findings'] ?: 'None recorded.')) ?></p></article><?php endforeach; ?>
        <?php endif; ?>
    </section>

    <section class="details-section"><h2>AI Prediction Results</h2>
        <?php if (!$aiConsentGranted): ?><p>AI predictions are unavailable because the latest AI-processing consent record is not marked as granted. AI processing consent is separate from research consent.</p>
        <?php elseif (!$hasAssessment): ?><p>Record your independent clinical assessment before AI prediction results are displayed.</p>
        <?php elseif (!$aiPredictions): ?><p>No AI predictions have been generated for this patient yet.</p>
        <?php else: ?><p>AI-generated results are shown for review and are not a substitute for clinical judgement.</p>
            <?php foreach ($aiPredictions as $prediction): ?><article class="record-card"><h3><?= h($prediction['cancer_name']) ?> (<?= h($prediction['cancer_code']) ?>)</h3><p><strong>Probability:</strong> <?= h(number_format((float)$prediction['prediction_probability'] * 100, 2)) ?>%</p><p><strong>Model:</strong> <?= h($prediction['model_used']) ?></p><p><strong>Generated:</strong> <?= h(formatDate($prediction['created_at'])) ?></p></article><?php endforeach; ?>

            <!-- Feedback on each prediction (same form as the researchers'; they see doctors' feedback) -->
            <h3>Your feedback on AI predictions</h3>
            <p>Rate how useful each prediction was. Your feedback goes to the research team to help judge and improve the model.</p>
            <div class="table-wrapper"><table><thead><tr><th>Model</th><th>Generated</th><th>Your rating</th><th></th></tr></thead><tbody>
                <?php foreach ($myPredictionFeedback ?? [] as $row): ?><tr>
                    <td><?= h($row['model_used']) ?></td>
                    <td><?= h(formatDate($row['created_at'])) ?></td>
                    <td><?= $row['feedback_rating'] !== null ? h($row['feedback_rating']) . ' / 5' : 'Not given' ?></td>
                    <td><a href="prediction-feedback.php?id=<?= (int)$row['prediction_id'] ?>#feedback-form"><?= $row['feedback_rating'] !== null ? 'Edit feedback' : 'Give feedback' ?></a></td>
                </tr><?php endforeach; ?>
            </tbody></table></div>
        <?php endif; ?>
    </section>
    <p class="note">CancerInsight is a research and workflow prototype. Information shown is not a substitute for clinical judgement.</p>
</main>
</body>
</html>

