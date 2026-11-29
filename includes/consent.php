<?php
/* Consent helpers.
 * patient_consents is append-only: every decision is a new row, and the
 * newest row for a consent type is the current decision. Oncologists record
 * the first decision at registration; patients change theirs in Settings.
 * Consent types: 'ai_processing' (AI analysis), 'research' (researcher access),
 * 'ai_report' (AI helps write the final report). */

function latest_consent_status(PDO $pdo, int $patientId, string $type): ?string
{
    $stmt = $pdo->prepare(
        'SELECT consent_status FROM patient_consents
         WHERE patient_id = ? AND consent_type = ?
         ORDER BY consent_id DESC LIMIT 1'
    );
    $stmt->execute([$patientId, $type]);
    $status = $stmt->fetchColumn();
    return $status === false ? null : (string)$status;
}

function consent_granted(PDO $pdo, int $patientId, string $type): bool
{
    return latest_consent_status($pdo, $patientId, $type) === 'granted';
}

function record_consent(PDO $pdo, int $patientId, string $type, string $status, int $recordedBy): void
{
    $pdo->prepare(
        'INSERT INTO patient_consents (patient_id, consent_type, consent_status, recorded_by)
         VALUES (?, ?, ?, ?)'
    )->execute([$patientId, $type, $status, $recordedBy]);
}
