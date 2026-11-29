<?php
/*
 * researcher/feedback-save.php (POST only, no page of its own)
 * Receives the feedback form from research-prediction.php, checks it, saves it,
 * and redirects back to the form with a message.
 *
 * Post/redirect/get: it always ends with a 303 redirect, so refreshing the
 * comparison page afterwards never re-submits the form.
 *
 * Checking and saving are shared with the oncologists' form: includes/feedback.php.
 */

require_once __DIR__ . '/../../../includes/feedback.php';

// ---------------------------------------------------------------------------
// 1. POST only
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('This address only accepts the feedback form.');
}

// ---------------------------------------------------------------------------
// 2. Signed in as a researcher (anyone else is sent to login.php)
// ---------------------------------------------------------------------------
$currentUser = research_require_login();       // also connects: $pdo
$me = $currentUser['user_id'];

$post = feedback_read_post();
$predictionId = $post['prediction_id'];
$back = 'research-prediction.php?id=' . $predictionId . '#feedback-form';

// ---------------------------------------------------------------------------
// 3. CSRF token matches the one in the session. A mismatch usually means the session expired.
// ---------------------------------------------------------------------------
if (!feedback_csrf_ok()) {
    feedback_send_back($back, ['rating' => 'Your session expired. Please try again.'], $post['rating'], $post['comment']);
}

// ---------------------------------------------------------------------------
// 4. The prediction exists and the researcher may see it
//    (not a patient who said no to research or withdrew AI use)
// ---------------------------------------------------------------------------
$stmt = $pdo->prepare('SELECT prediction_id FROM (' . prediction_sql() . ' WHERE p.prediction_id = ?) pv');
$stmt->execute([$predictionId]);
if (!$stmt->fetch()) {
    http_response_code(400);
    exit("That prediction isn't available.");
}

// ---------------------------------------------------------------------------
// 5. Check the fields, then save (update my row for this prediction, or add one)
// ---------------------------------------------------------------------------
if ($post['errors']) {
    feedback_send_back($back, $post['errors'], $post['rating'], $post['comment']);
}
$result = feedback_save($pdo, $predictionId, $me, $post['rating'], $post['comment']);
$_SESSION['flash'] = $result === 'updated' ? 'Feedback updated.' : 'Feedback saved.';
header('Location: ' . $back, true, 303);
exit();
