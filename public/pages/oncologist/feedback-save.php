<?php
/*
 * oncologist/feedback-save.php (POST only, no page of its own)
 * Receives the feedback form from oncologist/prediction-feedback.php, checks it, saves it in the
 * shared feedback table, and redirects back to the form with a message (post/redirect/get).
 *
 * Checking and saving are shared with the researchers' form: includes/feedback.php.
 */

require_once __DIR__ . '/../../../includes/feedback.php';

// 1. POST only
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('This address only accepts the feedback form.');
}

// 2. Signed in as an oncologist
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'oncologist') {
    header('Location: ../login.php', true, 303);
    exit();
}
require_once __DIR__ . '/../../../includes/db.php';
$me = (int)$_SESSION['user_id'];

$post = feedback_read_post();
$predictionId = $post['prediction_id'];
$back = 'prediction-feedback.php?id=' . $predictionId . '#feedback-form';

// 3. CSRF token matches the one in the session (a mismatch usually means the session expired)
if (!feedback_csrf_ok()) {
    feedback_send_back($back, ['rating' => 'Your session expired. Please try again.'], $post['rating'], $post['comment']);
}

// 4. The doctor ran this prediction or the patient is assigned to them
if ($predictionId < 1 || !oncologist_can_see_prediction($pdo, $me, $predictionId)) {
    http_response_code(400);
    exit("That prediction isn't available.");
}

// 5. Check the fields, then save (update my row for this prediction, or add one)
if ($post['errors']) {
    feedback_send_back($back, $post['errors'], $post['rating'], $post['comment']);
}
$result = feedback_save($pdo, $predictionId, $me, $post['rating'], $post['comment']);
$_SESSION['flash'] = $result === 'updated'
    ? 'Feedback updated.'
    : 'Feedback saved. Thank you: the research team will see it.';
header('Location: ' . $back, true, 303);
exit();
