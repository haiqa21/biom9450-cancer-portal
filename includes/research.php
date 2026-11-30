<?php
/*
 * Shared by every researcher page: everything in public/pages/researcher/
 * (research-*.php, researcher-dashboard.php, model-performance.php, my-feedback.php, feedback-save.php).
 *
 *   research_require_login()   who is signed in; sends anyone but a researcher to login.php
 *   cancer_types() / cancer_chip() / CANCER_GROUPS   the 33 TCGA types and their 8 organ groups
 *   prediction_sql()           one row per prediction with its top call, diagnosis, doctor's
 *                              assessment and report stage (visible predictions only)
 *   hidden_patient_ids()       patients researchers may not see (research consent denied)
 *   audit()                    one row in audit_logs
 *
 * HOW THE SCHEMA IS USED
 *   - A prediction's DOCTOR is the oncologist who ran it: predictions.user_id.
 *   - The model's CALL is the cancer type with the highest probability in prediction_results.
 *   - The RECORDED DIAGNOSIS is the patient's most recent row in patient_diagnoses; a call is
 *     "correct" when it matches that diagnosis.
 *   - The DOCTOR'S INITIAL ASSESSMENT (clinician_assessments) is the oncologist's own call and
 *     reasoning, made before they look at the model. For a prediction it is the assessment the
 *     report links to (oncologist_reports.assessment_id), otherwise the predicting doctor's latest
 *     assessment of that patient.
 *   - The REPORT STAGE comes from oncologist_reports linked to the prediction
 *     (oncologist_reports.prediction_id): no report = awaiting report, 'draft', or 'released'.
 *     Researchers see a report's content only once it is released; a draft is the doctor's work
 *     in progress.
 *   - CONSENT (patient_consents, newest row per type wins):
 *       'research' denied      -> the patient is hidden from every researcher page
 *       'ai_processing' denied -> the patient's predictions are hidden (they withdrew AI use)
 *     No row = no objection recorded. TCGA patients have no rows: they consented to research
 *     use through TCGA. Patients registered in the portal always get a row at registration.
 *   - Feedback is feedback_rating (1-5, how useful the prediction was) plus comments, from
 *     oncologists and researchers alike.
 *   - Researchers only see patient IDs, never names, birthdates or sample codes.
 *   - Tables from the oncologist pages (clinician_assessments, oncologist_reports,
 *     patient_consents) are optional here: if a database doesn't have them yet, the pages
 *     show "not recorded" instead of failing.
 */

require_once __DIR__ . '/helpers.php';

// ---------------------------------------------------------------------------
// Sign-in
// ---------------------------------------------------------------------------

/**
 * Starts the session, connects to the database and returns the signed-in researcher:
 * ['user_id', 'name' => 'Dr First Last', 'role' => 'researcher', 'first_name', 'last_name'].
 * Anyone not signed in, or signed in as something other than a researcher, goes to login.php.
 * Also makes $pdo available to the page (it is created in includes/db.php).
 */
function research_require_login(): array
{
    global $pdo;
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    require_once __DIR__ . '/db.php';

    if (empty($_SESSION['user_id'])) {
        header('Location: ' . pages_root() . 'login.php');
        exit();
    }

    $stmt = $pdo->prepare(
        "SELECT p.user_id, p.first_name, p.last_name
         FROM professionals p
         WHERE p.user_id = ? AND p.professional_type = 'researcher'"
    );
    $stmt->execute([$_SESSION['user_id']]);
    $row = $stmt->fetch();
    if (!$row) {
        header('Location: ' . pages_root() . 'login.php');
        exit();
    }

    return [
        'user_id'    => (int)$row['user_id'],
        'name'       => 'Dr ' . $row['first_name'] . ' ' . $row['last_name'],
        'role'       => 'researcher',
        'first_name' => $row['first_name'],
        'last_name'  => $row['last_name'],
    ];
}

/** One audit_logs row. Never stops the page if logging fails. */
function audit(PDO $pdo, int $userId, string $action, ?string $entityType = null, ?int $entityId = null, ?string $details = null): void
{
    try {
        $pdo->prepare(
            'INSERT INTO audit_logs (user_id, action, entity_type, entity_id, details, ip_address)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$userId, $action, $entityType, $entityId, $details, $_SERVER['REMOTE_ADDR'] ?? null]);
    } catch (PDOException $e) {
        // auditing must not break the page
    }
}

// ---------------------------------------------------------------------------
// Cancer types and organ groups
// ---------------------------------------------------------------------------
// cancer_types.cancer_name holds the TCGA code (BRCA) and description the full
// name (Breast invasive carcinoma). 33 colours can't be told apart, so charts and
// dots colour by organ group (8 colours, .dot-group-* / --group-* in app.css) and
// always print the code next to the colour.

const CANCER_GROUPS = [
    // key => [label, TCGA codes]   (order = colour order, largest group first)
    // The 33 TCGA codes (database/generated), then the 6 names used by seed_tcga.sql and the
    // logistic-regression mutation model (ml/model.json), so either data set gets colours.
    'breast_gyn' => ['Breast and gynaecological', ['BRCA', 'OV', 'UCEC', 'UCS', 'CESC', 'Breast']],
    'urinary'    => ['Urinary and male reproductive', ['KIRC', 'KIRP', 'KICH', 'BLCA', 'PRAD', 'TGCT', 'Kidney']],
    'digestive'  => ['Digestive', ['COAD', 'READ', 'STAD', 'ESCA', 'PAAD', 'LIHC', 'CHOL', 'Colorectal']],
    'lung_hn'    => ['Lung, head and neck', ['LUAD', 'LUSC', 'MESO', 'HNSC', 'THYM']],
    'endocrine'  => ['Endocrine and soft tissue', ['THCA', 'ACC', 'PCPG', 'SARC', 'Thyroid']],
    'brain'      => ['Brain', ['GBM', 'LGG', 'Glioma']],
    'skin_eye'   => ['Skin and eye', ['SKCM', 'UVM', 'Melanoma']],
    'blood'      => ['Blood and lymph', ['LAML', 'DLBC']],
];

/** Short group names for tight spots such as table column headers. */
const GROUP_SHORT_NAMES = [
    'breast_gyn' => 'Breast/gyn', 'urinary' => 'Urinary', 'digestive' => 'Digestive', 'lung_hn' => 'Lung/H&N',
    'endocrine' => 'Endocrine', 'brain' => 'Brain', 'skin_eye' => 'Skin/eye', 'blood' => 'Blood',
];

/** Organ group key for a TCGA code ('other' if a new code appears). */
function cancer_group(string $code): string
{
    foreach (CANCER_GROUPS as $key => [, $codes]) {
        if (in_array($code, $codes, true)) {
            return $key;
        }
    }
    return 'other';
}

/**
 * All cancer types, loaded once per request:
 * cancer_type_id => ['id', 'code', 'name', 'group'], ordered by group then code.
 */
function cancer_types(PDO $pdo): array
{
    static $types = null;
    if ($types === null) {
        $types = [];
        foreach ($pdo->query('SELECT cancer_type_id, cancer_name, description FROM cancer_types') as $row) {
            $types[(int)$row['cancer_type_id']] = [
                'id'    => (int)$row['cancer_type_id'],
                'code'  => $row['cancer_name'],
                'name'  => $row['description'] ?: $row['cancer_name'],
                'group' => cancer_group($row['cancer_name']),
            ];
        }
        $groupOrder = array_flip(array_keys(CANCER_GROUPS));
        uasort($types, fn($a, $b) => [$groupOrder[$a['group']] ?? 99, $a['code']] <=> [$groupOrder[$b['group']] ?? 99, $b['code']]);
    }
    return $types;
}

/** Cancer type chip: group-coloured dot + code, full name on hover. Empty string for null. */
function cancer_chip(?array $type): string
{
    if (!$type) {
        return '<span class="muted">—</span>';
    }
    return '<span class="chip" title="' . e($type['name']) . '">'
         . '<span class="dot dot-group-' . e($type['group']) . '" aria-hidden="true"></span>'
         . e($type['code']) . '</span>';
}

/** <option>s for a cancer-type <select>, grouped by organ group in <optgroup>s. */
function cancer_type_options(PDO $pdo, $selectedId): string
{
    $html = '';
    $byGroup = [];
    foreach (cancer_types($pdo) as $type) {
        $byGroup[$type['group']][] = $type;
    }
    foreach ($byGroup as $group => $types) {
        $html .= '<optgroup label="' . e(CANCER_GROUPS[$group][0] ?? 'Other') . '">';
        foreach ($types as $t) {
            $html .= '<option value="' . $t['id'] . '"' . ((string)$t['id'] === (string)$selectedId ? ' selected' : '') . '>'
                   . e($t['code'] . ' · ' . $t['name']) . '</option>';
        }
        $html .= '</optgroup>';
    }
    return $html;
}

// ---------------------------------------------------------------------------
// Models and review status
// ---------------------------------------------------------------------------

/** predictions.model_used => readable name. Unknown values show as stored. */
const MODEL_LABELS = [
    'mutation-v1'         => 'Mutation model v1',
    'expression-v2'       => 'Expression model v2',
    'logreg-mutations-v1' => 'Mutation model (logistic regression)',   // ml/train_mutations.py, run from the oncologist pages
];

/**
 * What researchers should keep in mind about each model, shown with every prediction it made.
 * Figures come from how each model was evaluated (ml/train.py cross-validation,
 * ml/model_metrics.json for the logistic-regression model).
 */
const MODEL_NOTES = [
    'mutation-v1'         => '33 cancer types from somatic mutations only. 44% accurate in 5-fold cross-validation on TCGA (31% balanced).',
    'expression-v2'       => '33 cancer types from gene expression. 93.5% accurate in 5-fold cross-validation on TCGA (89% balanced).',
    'logreg-mutations-v1' => '6 cancer types from mutations in 200 genes. 78% accurate on held-out TCGA test patients.',
];

function model_label(string $model): string
{
    return MODEL_LABELS[$model] ?? $model;
}

/**
 * Report stage of a prediction (see the top of this file), in workflow order.
 * The chip classes match the oncologist pages (status-report_draft, status-released in app.css).
 */
const REPORT_STATUSES = [
    'pending'  => 'Awaiting report',
    'draft'    => 'Report draft',
    'released' => 'Report released',
];

function status_chip(string $status): string
{
    $class = ['pending' => 'status-pending_review', 'draft' => 'status-report_draft', 'released' => 'status-released'][$status] ?? 'status-pending_review';
    return '<span class="chip ' . $class . '">' . e(REPORT_STATUSES[$status] ?? $status) . '</span>';
}

/** Tick or cross for "did the model's call match the recorded diagnosis". */
function correct_mark(?bool $correct): string
{
    if ($correct === null) {
        return '<span class="muted">—</span>';
    }
    return $correct
        ? '<span class="mark-yes" aria-hidden="true">✓</span><span class="visually-hidden">Matches</span>'
        : '<span class="mark-no" aria-hidden="true">✗</span><span class="visually-hidden">Does not match</span>';
}

/** 0.8734 -> "87%"; null -> "—" */
function pct($fraction, int $decimals = 0): string
{
    return $fraction === null ? '—' : number_format((float)$fraction * 100, $decimals) . '%';
}

// ---------------------------------------------------------------------------
// Optional tables and consent
// ---------------------------------------------------------------------------

/** Whether a table exists in the current database (cached per request). */
function table_exists(PDO $pdo, string $table): bool
{
    static $cache = [];
    if (!array_key_exists($table, $cache)) {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $stmt->execute([$table]);
        $cache[$table] = (int)$stmt->fetchColumn() > 0;
    }
    return $cache[$table];
}

/** Patients whose newest consent of this type is 'denied' (cached per request). */
function denied_patient_ids(PDO $pdo, string $consentType): array
{
    static $cache = [];
    if (!isset($cache[$consentType])) {
        $cache[$consentType] = [];
        if (table_exists($pdo, 'patient_consents')) {
            $stmt = $pdo->prepare(
                "SELECT c.patient_id FROM patient_consents c
                 WHERE c.consent_type = ? AND c.consent_status = 'denied'
                   AND c.consent_id = (SELECT MAX(c2.consent_id) FROM patient_consents c2
                                       WHERE c2.patient_id = c.patient_id AND c2.consent_type = c.consent_type)"
            );
            $stmt->execute([$consentType]);
            $cache[$consentType] = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        }
    }
    return $cache[$consentType];
}

/** Patients researchers may not see at all: their newest research consent is 'denied'. */
function hidden_patient_ids(PDO $pdo): array
{
    return denied_patient_ids($pdo, 'research');
}

/**
 * SQL condition that leaves out hidden patients, for a patient_id column:
 *   "... WHERE x = 1" . visible_patients_sql($pdo, 's.patient_id')  ->  " AND s.patient_id NOT IN (4, 9)"
 * Empty string when nobody is hidden. The ids are integers from the database, so they are safe
 * to write into the SQL; $prefix lets a caller start the condition with WHERE instead of AND.
 */
function visible_patients_sql(PDO $pdo, string $column, string $prefix = ' AND '): string
{
    $ids = hidden_patient_ids($pdo);
    return $ids ? $prefix . $column . ' NOT IN (' . implode(',', $ids) . ')' : '';
}

// ---------------------------------------------------------------------------
// One row per prediction
// ---------------------------------------------------------------------------
// Use as a derived table:  FROM (prediction_sql()) pv  and filter on its columns:
//   prediction_id, patient_id, doctor_id, model_used, created_at,
//   top_type_id, top_probability, dx_type_id, correct (1/0/NULL),
//   status ('pending' | 'draft' | 'released'), reviewed (1 when the report is released, else 0),
//   report_id (the released report, or the latest draft), assessment_id,
//   doctor_type_id (the doctor's initial call, NULL if none), doctor_correct (1/0/NULL),
//   feedback_count
// Or add a WHERE straight after it: prediction_sql() . " WHERE p.patient_id = ?"
// The top call is the highest probability for the prediction (ties go to the lower type id);
// the diagnosis is the patient's most recent patient_diagnoses row.
// Predictions of hidden patients (research consent denied) and of patients who withdrew
// AI consent are left out, so no researcher page can show them.

function prediction_sql(): string
{
    global $pdo;
    $hidden = array_unique(array_merge(hidden_patient_ids($pdo), denied_patient_ids($pdo, 'ai_processing')));
    $from = $hidden
        ? '(SELECT * FROM predictions WHERE patient_id IS NULL OR patient_id NOT IN (' . implode(',', $hidden) . ')) p'
        : 'predictions p';

    if (table_exists($pdo, 'oncologist_reports')) {
        // per prediction: is any linked report released? which report and assessment to show?
        $reportJoin = "
    LEFT JOIN (
        SELECT r.prediction_id,
               MAX(r.report_status = 'released') AS released,
               COALESCE(MAX(CASE WHEN r.report_status = 'released' THEN r.report_id END), MAX(r.report_id)) AS report_id,
               COALESCE(MAX(CASE WHEN r.report_status = 'released' THEN r.assessment_id END), MAX(r.assessment_id)) AS assessment_id
        FROM oncologist_reports r
        WHERE r.prediction_id IS NOT NULL
        GROUP BY r.prediction_id
    ) rep ON rep.prediction_id = p.prediction_id";
        $status = "CASE WHEN rep.released = 1 THEN 'released' WHEN rep.prediction_id IS NOT NULL THEN 'draft' ELSE 'pending' END";
        $reviewed = 'COALESCE(rep.released, 0)';
        $reportId = 'rep.report_id';
        $linkedAssessment = 'rep.assessment_id';
    } else {
        $reportJoin = '';
        $status = "'pending'";
        $reviewed = '0';
        $reportId = 'NULL';
        $linkedAssessment = 'NULL';
    }

    if (table_exists($pdo, 'clinician_assessments')) {
        // the assessment the report links to, otherwise the predicting doctor's latest one
        $assessmentJoin = "
    LEFT JOIN clinician_assessments ca ON ca.assessment_id = COALESCE($linkedAssessment, (
        SELECT ca2.assessment_id FROM clinician_assessments ca2
        WHERE ca2.patient_id = p.patient_id AND ca2.user_id = p.user_id
        ORDER BY ca2.created_at DESC, ca2.assessment_id DESC LIMIT 1))";
        $assessment = 'ca.assessment_id AS assessment_id, ca.cancer_type_id AS doctor_type_id,
           CASE WHEN dx.cancer_type_id IS NULL OR ca.cancer_type_id IS NULL THEN NULL
                ELSE ca.cancer_type_id = dx.cancer_type_id END AS doctor_correct';
    } else {
        $assessmentJoin = '';
        $assessment = 'NULL AS assessment_id, NULL AS doctor_type_id, NULL AS doctor_correct';
    }

    return "
    SELECT p.prediction_id, p.patient_id, p.user_id AS doctor_id, p.model_used, p.created_at,
           top.cancer_type_id AS top_type_id, top.prediction_probability AS top_probability,
           dx.cancer_type_id AS dx_type_id,
           CASE WHEN dx.cancer_type_id IS NULL THEN NULL
                ELSE top.cancer_type_id = dx.cancer_type_id END AS correct,
           $status AS status, $reviewed AS reviewed, $reportId AS report_id,
           $assessment,
           (SELECT COUNT(*) FROM feedback f WHERE f.prediction_id = p.prediction_id) AS feedback_count
    FROM $from
    LEFT JOIN (
        SELECT prediction_id, cancer_type_id, prediction_probability
        FROM (SELECT pr.*, ROW_NUMBER() OVER (PARTITION BY pr.prediction_id
                                              ORDER BY pr.prediction_probability DESC, pr.cancer_type_id) AS rn
              FROM prediction_results pr) ranked
        WHERE rn = 1
    ) top ON top.prediction_id = p.prediction_id
    LEFT JOIN (
        SELECT patient_id, cancer_type_id
        FROM (SELECT d.*, ROW_NUMBER() OVER (PARTITION BY d.patient_id
                                             ORDER BY d.date_of_diagnosis DESC, d.diagnosis_id DESC) AS rn
              FROM patient_diagnoses d) ranked
        WHERE rn = 1
    ) dx ON dx.patient_id = p.patient_id$reportJoin$assessmentJoin
";
}

/** Model versions that have predictions, newest run first. */
function model_versions(PDO $pdo): array
{
    return $pdo->query('SELECT model_used FROM predictions GROUP BY model_used ORDER BY MAX(created_at) DESC')
               ->fetchAll(PDO::FETCH_COLUMN);
}

/** Oncologists: user_id => 'Dr First Last', by last name. */
function oncologist_names(PDO $pdo): array
{
    $names = [];
    foreach ($pdo->query("SELECT user_id, first_name, last_name FROM professionals
                          WHERE professional_type = 'oncologist' ORDER BY last_name, first_name") as $row) {
        $names[(int)$row['user_id']] = 'Dr ' . $row['first_name'] . ' ' . $row['last_name'];
    }
    return $names;
}

/** Pager: "1–20 of 2,000" text plus Previous / Next links that keep the other filters. */
function pager(string $param, int $page, int $perPage, int $total, string $anchor, string $noun): string
{
    $pages = max(1, (int)ceil($total / $perPage));
    $from = $total ? ($page - 1) * $perPage + 1 : 0;
    $to = min($total, $page * $perPage);
    $html = '<nav class="pager" aria-label="' . e(ucfirst($noun)) . ' pages"><span class="muted num">'
          . ($total ? number_format($from) . '–' . number_format($to) . ' of ' . number_format($total) . ' ' . e($noun) : 'No ' . e($noun))
          . '</span><span class="pager-links">';
    if ($page > 1) {
        $html .= '<a class="btn" href="' . e(query_with([$param => $page - 1])) . '#' . e($anchor) . '">Previous</a>';
    }
    if ($page < $pages) {
        $html .= '<a class="btn" href="' . e(query_with([$param => $page + 1])) . '#' . e($anchor) . '">Next</a>';
    }
    return $html . '</span></nav>';
}

/** Page number from the URL, at least 1 and at most the last page. */
function page_number(string $param, int $total, int $perPage): int
{
    $pages = max(1, (int)ceil($total / $perPage));
    return min($pages, max(1, (int)($_GET[$param] ?? 1)));
}

/**
 * Rating chip: "4 / 5", one colour per score from red (0) to green (5); the number is always shown.
 * Also takes an average ("3.6 / 5"), coloured by its nearest whole score.
 */
function rating_chip($rating, int $decimals = 0): string
{
    if ($rating === null || $rating === '') {
        return '<span class="muted">—</span>';
    }
    $step = max(0, min(5, (int)round((float)$rating)));
    return '<span class="chip rating-chip-' . $step . '">' . number_format((float)$rating, $decimals) . ' / 5</span>';
}

/** Mutation type chip: its own colour per type (see .mt-* in app.css), impact level on hover. */
function mutation_chip(string $type): string
{
    $slug = in_array($type, MUTATION_TYPES, true) ? strtolower(preg_replace('/[^A-Za-z0-9_]/', '', $type)) : 'other';
    return '<span class="chip mt mt-' . $slug . '" title="' . e(ucfirst(mutation_impact($type)) . ' impact') . '">'
         . e(mutation_label($type)) . '</span>';
}

/** Diagnosis status chip: Active / Remission, coloured differently from the review statuses. */
function dx_status_chip(?string $status): string
{
    if (!$status) {
        return '<span class="muted">—</span>';
    }
    $kind = $status === 'remission' ? 'dx-remission' : 'dx-active';
    return '<span class="chip ' . $kind . '">' . e(ucfirst($status)) . '</span>';
}

/** Patient label used everywhere researchers see a patient: the ID only, never a name. */
function patient_link(int $patientId, string $extraQuery = ''): string
{
    return '<a class="row-link" href="research-patient.php?id=' . $patientId . e($extraQuery) . '">Patient ' . $patientId . '</a>';
}

/** "chr17:7,577,120 C>T" (GRCh37). A reference allele too long for the schema is stored as NULL and shown as "…". */
function variant_name(array $m): string
{
    // long indel alleles are shortened so the table stays readable
    $short = fn(?string $allele) => $allele === null ? '…' : (strlen($allele) > 10 ? substr($allele, 0, 8) . '…' : $allele);
    return 'chr' . $m['chromosome'] . ':' . number_format((float)$m['genomic_position']) . ' '
         . $short($m['original_allele']) . '>' . $short($m['altered_allele']);
}

/**
 * The mutation types in the TCGA data (MAF Variant_Classification), most serious first.
 * A fixed list rather than SELECT DISTINCT, which would scan all 719,000 variants.
 */
const MUTATION_TYPES = [
    'Nonsense_Mutation', 'Frame_Shift_Del', 'Frame_Shift_Ins', 'Splice_Site', 'Translation_Start_Site',
    'Nonstop_Mutation', 'Missense_Mutation', 'In_Frame_Del', 'In_Frame_Ins', 'Silent',
    "5'UTR", "3'UTR", "5'Flank", "3'Flank", 'Intron', 'RNA',
];
