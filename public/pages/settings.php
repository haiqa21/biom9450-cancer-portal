<?php

session_start();
require_once __DIR__ . '/../../includes/helpers.php';

$placeholderFile = __DIR__ . '/../../includes/placeholder/patient-dashboard-data.php';
$usingPlaceholder = file_exists($placeholderFile);

if ($usingPlaceholder) {
    $data        = require $placeholderFile;
    $currentUser = $data['user'];
    $patient     = $data['patient'];
    $aiProcessing = (bool)$data['ai_settings']['ai_processing'];
    $aiReport     = (bool)$data['ai_settings']['ai_report'];
} else {
    if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'patient') {
        header('Location: login.php');
        exit();
    }

    require_once __DIR__ . '/../../includes/db.php';
    require_once __DIR__ . '/../../includes/consent.php';

    $stmt = $pdo->prepare('SELECT patient_id, first_name, last_name FROM patients WHERE user_id = ?');
    $stmt->execute([$_SESSION['user_id']]);
    $patient = $stmt->fetch();

    if (!$patient) {
        http_response_code(404);
        exit('No patient record is linked to this account. Please contact your care team.');
    }

    $pid = (int)$patient['patient_id'];

    // Save: each choice is recorded only if it differs from the current one
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals(csrf_token(), $_POST['csrf_token'] ?? '')) {
            http_response_code(400);
            exit('Your session has expired. Please go back and try again.');
        }

        $choices = [
            'ai_processing' => isset($_POST['ai_processing']) ? 'granted' : 'denied',
            'ai_report'     => isset($_POST['ai_report'])     ? 'granted' : 'denied',
        ];
        foreach ($choices as $type => $newStatus) {
            if ((latest_consent_status($pdo, $pid, $type) ?? 'denied') !== $newStatus) {
                record_consent($pdo, $pid, $type, $newStatus, (int)$_SESSION['user_id']);
            }
        }

        $pdo->prepare(
            'INSERT INTO audit_logs (user_id, action, entity_type, entity_id, ip_address)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([$_SESSION['user_id'], 'update_ai_settings', 'patients', $pid, $_SERVER['REMOTE_ADDR'] ?? null]);

        // Post-redirect-get so a refresh does not resubmit the form
        header('Location: settings.php?saved=1');
        exit();
    }

    $aiProcessing = consent_granted($pdo, $pid, 'ai_processing');
    $aiReport     = consent_granted($pdo, $pid, 'ai_report');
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
                <input type="checkbox" name="ai_processing" value="1"<?= $aiProcessing ? ' checked' : '' ?>>
                <span class="setting-text">
                    <strong>Let AI analyse my data</strong>
                    <span class="muted">Allow CancerInsight's AI models to analyse your mutation results. This is the same consent your care team records with you. You can change it at any time.</span>
                </span>
            </label>
        </div>

        <div class="setting">
            <label class="setting-control">
                <input type="checkbox" name="ai_report" value="1"<?= $aiReport ? ' checked' : '' ?>>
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
