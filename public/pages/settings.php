<?php

session_start();
require_once __DIR__ . '/../../includes/helpers.php';

$placeholderFile = __DIR__ . '/../../includes/placeholder/patient-dashboard-data.php';
$usingPlaceholder = file_exists($placeholderFile);

if ($usingPlaceholder) {
    $data        = require $placeholderFile;
    $currentUser = $data['user'];
    $patient     = array_merge($data['patient'], $data['ai_settings']);
} else {
    if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'patient') {
        header('Location: login.php');
        exit();
    }

    require_once __DIR__ . '/../../includes/db.php';

    $stmt = $pdo->prepare(
        'SELECT patient_id, first_name, last_name, ai_data_consent, ai_report_consent
         FROM patients WHERE user_id = ?'
    );
    $stmt->execute([$_SESSION['user_id']]);
    $patient = $stmt->fetch();

    if (!$patient) {
        http_response_code(404);
        exit('No patient record is linked to this account. Please contact your care team.');
    }

    // Save the two AI choices. Each checkbox is off unless it was ticked.
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals(csrf_token(), $_POST['csrf_token'] ?? '')) {
            http_response_code(400);
            exit('Your session has expired. Please go back and try again.');
        }

        $dataConsent   = isset($_POST['ai_data_consent'])   ? 1 : 0;
        $reportConsent = isset($_POST['ai_report_consent']) ? 1 : 0;

        $pdo->prepare('UPDATE patients SET ai_data_consent = ?, ai_report_consent = ? WHERE patient_id = ?')
            ->execute([$dataConsent, $reportConsent, $patient['patient_id']]);

        $pdo->prepare(
            'INSERT INTO audit_logs (user_id, action, entity_type, entity_id, ip_address)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([$_SESSION['user_id'], 'update_ai_settings', 'patients', $patient['patient_id'], $_SERVER['REMOTE_ADDR'] ?? null]);

        // Post-redirect-get so a refresh does not resubmit the form
        header('Location: settings.php?saved=1');
        exit();
    }
}

$pageTitle   = 'Settings';
$activePage  = '';
$pageStyles  = ['patient-dashboard.css'];
$pageScripts = [];
require __DIR__ . '/../../includes/header.php';
?>

<div class="page-header">
    <div>
        <h1>Settings</h1>
        <p>Choose how CancerInsight's AI may use your information</p>
    </div>
</div>

<?php if ($usingPlaceholder): ?>
<div class="placeholder-banner"><p>Demo data: changes are not saved in this view.</p></div>
<?php endif; ?>

<?php if (isset($_GET['saved'])): ?>
<p class="notice notice-success" role="status">Your settings have been saved.</p>
<?php endif; ?>

<form method="post" action="settings.php" class="settings-form">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

    <section class="card" aria-labelledby="ai-heading">
        <div class="card-header">
            <h2 id="ai-heading">AI and your data</h2>
        </div>

        <div class="setting">
            <label class="setting-control">
                <input type="checkbox" name="ai_data_consent" value="1"<?= $patient['ai_data_consent'] ? ' checked' : '' ?>>
                <span class="setting-text">
                    <strong>Let AI use my data</strong>
                    <span class="muted">Allow CancerInsight's AI models to use your test results and records. You can change this at any time.</span>
                </span>
            </label>
        </div>

        <div class="setting">
            <label class="setting-control">
                <input type="checkbox" name="ai_report_consent" value="1"<?= $patient['ai_report_consent'] ? ' checked' : '' ?>>
                <span class="setting-text">
                    <strong>Use AI to help write my final report</strong>
                    <span class="muted">AI may help draft the report your care team gives you. Your care team reviews it before it is released to you.</span>
                </span>
            </label>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary"<?= $usingPlaceholder ? ' disabled' : '' ?>>Save settings</button>
        </div>
    </section>
</form>

<?php require __DIR__ . '/../../includes/footer.php'; ?>
