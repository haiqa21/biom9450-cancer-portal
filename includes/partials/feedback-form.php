<?php
/*
 * The prediction feedback form, used by researchers and oncologists (see includes/feedback.php).
 *
 * Set before including:
 *   $feedbackAction  where the form posts: 'feedback-save.php' (each role has its own handler)
 *   $predictionId    the prediction being rated
 *   $feedbackSaved   this person's saved row (feedback_mine()) or null
 *   $feedbackState   feedback_form_state($feedbackSaved)
 *   $feedbackIntro   optional sentence under the heading
 *   $commentHint     optional placeholder for the comment box
 *
 * Works without JavaScript; js/research-prediction.js adds a live character count and stops
 * double submits. Posts with a CSRF token; the handler checks everything again.
 */

$feedbackValues = $feedbackState['values'];
$feedbackErrors = $feedbackState['errors'];
$fieldError = fn(string $key): string => isset($feedbackErrors[$key])
    ? '<p class="field-error" id="' . e($key) . '-error">' . e($feedbackErrors[$key]) . '</p>'
    : '';
?>
<section class="card" aria-labelledby="my-feedback-heading" id="feedback-form">
    <div class="card-header">
        <h2 id="my-feedback-heading">My feedback</h2>
        <?php if ($feedbackSaved): ?>
        <span class="muted small-text">Last saved <?= e(format_date($feedbackSaved['created_at'])) ?></span>
        <?php endif; ?>
    </div>

    <?php if (!empty($feedbackIntro)): ?>
    <p class="muted small-text"><?= e($feedbackIntro) ?></p>
    <?php endif; ?>

    <?php if ($feedbackState['flash']): ?>
    <p class="flash" role="status"><?= e($feedbackState['flash']) ?></p>
    <?php endif; ?>

    <?php if ($feedbackErrors): ?>
    <div class="error-summary" role="alert">
        <p><strong>Please fix <?= count($feedbackErrors) === 1 ? 'this' : 'these' ?>:</strong></p>
        <ul>
            <?php foreach ($feedbackErrors as $field => $message): ?>
            <li><a href="#<?= e($field) ?>"><?= e($message) ?></a></li>
            <?php endforeach; ?>
        </ul>
    </div>
    <?php endif; ?>

    <form class="feedback-form" method="post" action="<?= e($feedbackAction) ?>" novalidate>
        <!-- Which prediction, and the CSRF token that proves the form came from this site -->
        <input type="hidden" name="prediction_id" value="<?= (int)$predictionId ?>">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

        <!-- Rating 1-5 (required). The first radio carries the id so error links can focus it. -->
        <fieldset class="form-group">
            <legend>How useful was this prediction? <span class="required" aria-hidden="true">*</span></legend>
            <div class="choice-row">
                <?php for ($n = 1; $n <= 5; $n++): ?>
                <label class="choice">
                    <input type="radio" name="rating" value="<?= $n ?>" required
                           <?= $n === 1 ? 'id="rating"' : '' ?>
                           <?= (string)$feedbackValues['rating'] === (string)$n ? 'checked' : '' ?>>
                    <?= $n ?><?= $n === 1 ? ' Not useful' : ($n === 5 ? ' Very useful' : '') ?>
                </label>
                <?php endfor; ?>
            </div>
            <?= $fieldError('rating') ?>
        </fieldset>

        <!-- Comment (optional) -->
        <div class="field">
            <label for="comment">Comment <span class="muted">(optional)</span></label>
            <textarea id="comment" name="comment" rows="4" maxlength="<?= FEEDBACK_COMMENT_MAX ?>"
                      aria-describedby="comment-count"
                      placeholder="<?= e($commentHint ?? 'For example: which cancer type you think it is, or a concern about the sample') ?>"><?= e($feedbackValues['comment']) ?></textarea>
            <p class="hint counter" id="comment-count" data-max="<?= FEEDBACK_COMMENT_MAX ?>">
                <span class="num"><?= mb_strlen($feedbackValues['comment']) ?></span> / <?= FEEDBACK_COMMENT_MAX ?>
            </p>
            <?= $fieldError('comment') ?>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary"><?= $feedbackSaved ? 'Update feedback' : 'Submit feedback' ?></button>
        </div>
    </form>
</section>
