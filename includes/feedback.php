<?php
/*
 * Prediction feedback, shared by researchers and oncologists.
 *
 * Both roles rate how useful a prediction was (1-5) and may add a comment. Everything goes in
 * the one `feedback` table, so researchers see doctors' feedback beside their own
 * (researcher/research-prediction.php, Doctor detail, Model performance). Oncologists only ever
 * see their OWN feedback: researchers' opinions are not shown on the oncologist pages.
 *
 * One row per person per prediction: submitting again updates that row (and its created_at,
 * so pages can show when it was last saved).
 *
 *   Researcher form:  researcher/research-prediction.php  -> researcher/feedback-save.php
 *   Oncologist form:  oncologist/prediction-feedback.php  -> oncologist/feedback-save.php
 *   Form markup:      includes/partials/feedback-form.php
 */

require_once __DIR__ . '/research.php';     // e(), csrf_token(), audit(), FEEDBACK_COMMENT_MAX

/**
 * Reads and checks the posted form. Returns
 * ['prediction_id' => int, 'rating' => int, 'comment' => string, 'errors' => [field => message]].
 * The same rules as the form; the browser's checks don't count.
 */
function feedback_read_post(): array
{
    $rating = (int)($_POST['rating'] ?? 0);
    $comment = trim((string)($_POST['comment'] ?? ''));
    $errors = [];
    if ($rating < 1 || $rating > 5) {
        $errors['rating'] = 'Rate how useful the prediction was, from 1 to 5.';
    }
    if (mb_strlen($comment) > FEEDBACK_COMMENT_MAX) {
        $errors['comment'] = 'Keep the comment to ' . FEEDBACK_COMMENT_MAX . ' characters or fewer.';
    }
    return ['prediction_id' => (int)($_POST['prediction_id'] ?? 0), 'rating' => $rating, 'comment' => $comment, 'errors' => $errors];
}

/** True when the posted CSRF token matches the session's. hash_equals() compares in constant time. */
function feedback_csrf_ok(): bool
{
    return hash_equals(csrf_token(), (string)($_POST['csrf_token'] ?? ''));
}

/** Sends the messages and what was typed back to the form (post/redirect/get). */
function feedback_send_back(string $location, array $errors, int $rating, string $comment): void
{
    $_SESSION['form_errors'] = $errors;
    $_SESSION['form_old'] = ['rating' => $rating ? (string)$rating : '', 'comment' => $comment];
    header('Location: ' . $location, true, 303);
    exit();
}

/**
 * Saves feedback: updates this person's row for the prediction, or adds one.
 * Writes submit_feedback / edit_feedback to audit_logs. Returns 'saved' or 'updated'.
 */
function feedback_save(PDO $pdo, int $predictionId, int $userId, int $rating, string $comment): string
{
    $stmt = $pdo->prepare('SELECT feedback_id FROM feedback WHERE prediction_id = ? AND user_id = ?
                           ORDER BY created_at DESC, feedback_id DESC LIMIT 1');
    $stmt->execute([$predictionId, $userId]);
    $existing = $stmt->fetchColumn();
    $text = $comment === '' ? null : $comment;

    if ($existing) {
        $pdo->prepare('UPDATE feedback SET feedback_rating = ?, comments = ?, created_at = NOW() WHERE feedback_id = ?')
            ->execute([$rating, $text, $existing]);
        audit($pdo, $userId, 'edit_feedback', 'feedback', (int)$existing, 'prediction ' . $predictionId);
        return 'updated';
    }
    $pdo->prepare('INSERT INTO feedback (prediction_id, user_id, feedback_rating, comments) VALUES (?, ?, ?, ?)')
        ->execute([$predictionId, $userId, $rating, $text]);
    audit($pdo, $userId, 'submit_feedback', 'feedback', (int)$pdo->lastInsertId(), 'prediction ' . $predictionId);
    return 'saved';
}

/** This person's saved feedback on a prediction (latest), or null. */
function feedback_mine(PDO $pdo, int $predictionId, int $userId): ?array
{
    $stmt = $pdo->prepare('SELECT feedback_id, feedback_rating, comments, created_at FROM feedback
                           WHERE prediction_id = ? AND user_id = ? ORDER BY created_at DESC, feedback_id DESC LIMIT 1');
    $stmt->execute([$predictionId, $userId]);
    return $stmt->fetch() ?: null;
}

/**
 * Everything the form partial needs, read once from the session after a redirect:
 * ['flash', 'errors', 'values' => ['rating', 'comment']], with the saved row as the default values.
 */
function feedback_form_state(?array $saved): array
{
    $flash  = $_SESSION['flash'] ?? null;
    $errors = $_SESSION['form_errors'] ?? [];
    $old    = $_SESSION['form_old'] ?? [];
    unset($_SESSION['flash'], $_SESSION['form_errors'], $_SESSION['form_old']);
    $values = $old ?: ($saved ? ['rating' => (string)$saved['feedback_rating'], 'comment' => (string)$saved['comments']] : []);
    return ['flash' => $flash, 'errors' => $errors, 'values' => $values + ['rating' => '', 'comment' => '']];
}

/**
 * Whether an oncologist may see (and give feedback on) a prediction: they ran it, or the
 * patient is assigned to them (oncologist_patients, when that table exists).
 */
function oncologist_can_see_prediction(PDO $pdo, int $userId, int $predictionId): bool
{
    $assigned = table_exists($pdo, 'oncologist_patients')
        ? " OR EXISTS (SELECT 1 FROM oncologist_patients op WHERE op.patient_id = p.patient_id
                       AND op.user_id = ? AND op.assignment_status = 'active')"
        : '';
    $stmt = $pdo->prepare("SELECT 1 FROM predictions p WHERE p.prediction_id = ? AND (p.user_id = ?$assigned)");
    $stmt->execute($assigned ? [$predictionId, $userId, $userId] : [$predictionId, $userId]);
    return (bool)$stmt->fetchColumn();
}
