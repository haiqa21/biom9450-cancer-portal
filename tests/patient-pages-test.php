<?php
/*
 * Patient pages: automated checks
 * ================================
 * Checks that the six patient pages (public/pages/: patient-dashboard, appointments, records,
 * results, doctors, settings) only let the signed-in patient in, show that patient's own data
 * from the database and nobody else's, and that the appointment-request and AI-settings forms
 * validate, save and protect against forged submissions.
 *
 * RUN (from the repository folder, with MySQL running and the database loaded):
 *
 *     C:\xampp\php\php.exe tests\patient-pages-test.php
 *
 * It starts PHP's own web server on 127.0.0.1:8766 for the duration of the run.
 * Options:  --base=http://localhost/biom9450-cancer-portal/public/pages   test through Apache instead
 *           --port=8766      a different port for the built-in server
 *           --verbose        print every check, not just failures
 * Exit code 0 = everything passed, 1 = something failed.
 *
 * WHAT IT NEEDS
 *   - config/config.php pointing at the loaded cancerinsight database
 *   - the generated TCGA data (patients with diagnoses, samples and mutations; the oncologist accounts)
 *
 * WHAT IT CHANGES
 *   It creates two temporary patient logins (test-patient-a/b@cancerinsight.test), links them to two
 *   patients who have no login yet, and uses them for the run. At the end it deletes those logins and
 *   every appointment, consent and audit row they created, and unlinks the two patients again.
 *
 * SECTIONS
 *   1. Set-up                (database loaded; the placeholder data file is gone)
 *   2. Access control        (signed out, staff and patients without a record are turned away)
 *   3. Every page loads      (200, no PHP errors, the patient's own data, matches the database)
 *   4. Privacy between patients  (patient A never sees patient B's name, samples or requests)
 *   5. Appointment requests  (CSRF, validation, save, shown only to its patient)
 *   6. AI and data settings  (CSRF, consent saved only when it changes, newest choice applies)
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/includes/db.php';
require $root . '/includes/helpers.php';
require $root . '/includes/consent.php';

$opts = getopt('', ['base::', 'port::', 'verbose']);
$verbose = isset($opts['verbose']);
$port = (int)($opts['port'] ?? 8766);
$base = rtrim((string)($opts['base'] ?? ''), '/');

const PASSWORD = 'CancerInsight1!';
const PATIENT_A_EMAIL = 'test-patient-a@cancerinsight.test';
const PATIENT_B_EMAIL = 'test-patient-b@cancerinsight.test';
const NO_RECORD_EMAIL = 'test-patient-none@cancerinsight.test';
const PATIENT_PAGES = ['patient-dashboard.php', 'appointments.php', 'records.php', 'results.php', 'doctors.php', 'settings.php'];

// ---------------------------------------------------------------------------
// A very small test runner (same style as tests/research-pages-test.php)
// ---------------------------------------------------------------------------
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];
$section = '';

function section(string $name): void
{
    global $section;
    $section = $name;
    echo "\n== $name ==\n";
}

function check(string $name, callable $fn): void
{
    global $results, $verbose, $section;
    try {
        $fn();
        $results['pass']++;
        if ($verbose) {
            echo "  ok    $name\n";
        }
    } catch (Throwable $e) {
        $results['fail']++;
        $results['failures'][] = "[$section] $name: " . $e->getMessage();
        echo "  FAIL  $name\n        " . str_replace("\n", "\n        ", $e->getMessage()) . "\n";
    }
}

class CheckFailed extends Exception {}

function ok($condition, string $message): void
{
    if (!$condition) {
        throw new CheckFailed($message);
    }
}

function same($expected, $actual, string $what): void
{
    if ($expected !== $actual) {
        throw new CheckFailed("$what: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function contains(string $haystack, string $needle, string $what): void
{
    if (strpos($haystack, $needle) === false) {
        throw new CheckFailed("$what: expected to find " . var_export($needle, true));
    }
}

function lacks(string $haystack, string $needle, string $what): void
{
    if ($needle !== '' && strpos($haystack, $needle) !== false) {
        throw new CheckFailed("$what: should not contain " . var_export($needle, true));
    }
}

/** HTTP client with a cookie jar; redirects are not followed, so checks can see where a page sends you. */
class Browser
{
    private array $cookies = [];

    public function __construct(private string $base) {}

    public function request(string $method, string $path, array $form = []): array
    {
        $headers = ['User-Agent: patient-pages-test'];
        if ($this->cookies) {
            $headers[] = 'Cookie: ' . implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($this->cookies), $this->cookies));
        }
        $content = '';
        if ($method === 'POST') {
            $content = http_build_query($form);
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        $context = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $headers), 'content' => $content,
            'follow_location' => 0, 'ignore_errors' => true, 'timeout' => 60,
        ]]);
        $body = @file_get_contents($this->base . '/' . ltrim($path, '/'), false, $context);
        $raw = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
        if ($body === false && !$raw) {
            throw new CheckFailed("No response from {$this->base}/$path (is the server running?)");
        }
        $status = 0;
        $parsed = [];
        foreach ($raw as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int)$m[1];
                $parsed = [];
                continue;
            }
            [$k, $v] = array_pad(explode(':', $line, 2), 2, '');
            $k = strtolower(trim($k));
            $v = trim($v);
            if ($k === 'set-cookie' && preg_match('/^([^=;]+)=([^;]*)/', $v, $m)) {
                if ($m[2] === 'deleted' || $m[2] === '') {
                    unset($this->cookies[$m[1]]);
                } else {
                    $this->cookies[$m[1]] = $m[2];
                }
            }
            $parsed[$k] = $v;
        }
        return ['status' => $status, 'body' => (string)$body, 'location' => $parsed['location'] ?? null];
    }

    public function get(string $path): array { return $this->request('GET', $path); }
    public function post(string $path, array $form): array { return $this->request('POST', $path, $form); }

    public function login(string $email, string $role, string $password = PASSWORD): array
    {
        $this->get('login.php');
        return $this->post('login.php', ['email' => $email, 'password' => $password, 'role' => $role]);
    }
}

function no_php_errors(string $body, string $page): void
{
    if (preg_match('/<b>(Fatal error|Warning|Notice|Deprecated|Parse error)<\/b>:.*?<br/s', $body, $m)
        || preg_match('/(Fatal error|Uncaught \w+Exception|PDOException)/', $body, $m)) {
        throw new CheckFailed("$page shows a PHP error: " . trim(strip_tags($m[0])));
    }
}

/** The hidden CSRF token on a page's form. */
function csrf_on(string $body): string
{
    return preg_match('/name="csrf_token" value="([^"]+)"/', $body, $m) ? html_entity_decode($m[1]) : '';
}

function redirects_to_login(array $response): bool
{
    return in_array($response['status'], [301, 302, 303], true) && str_contains((string)$response['location'], 'login.php');
}

// ===========================================================================
section('1. Set-up');
// ===========================================================================

$count = function (string $sql, array $args = []) use ($pdo): int {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($args);
    return (int)$stmt->fetchColumn();
};

check('the patient data is loaded', function () use ($count) {
    ok($count('SELECT COUNT(*) FROM patients') > 0, 'no patients - load the database first (see HOW-TO-RUN.md)');
    ok($count("SELECT COUNT(*) FROM professionals WHERE professional_type = 'oncologist'") > 0, 'no oncologists');
});

check('the placeholder data file is gone, so the pages read the database and require a login', function () use ($root) {
    ok(!file_exists($root . '/includes/placeholder/patient-dashboard-data.php'),
       'includes/placeholder/patient-dashboard-data.php exists: four patient pages would show a fixed demo patient to anyone');
});

// Two patients with no login yet, a diagnosis, and a modest number of mutations (so pages stay small)
$picked = $pdo->query(
    "SELECT p.patient_id, p.first_name, p.last_name
     FROM patients p
     JOIN patient_diagnoses d ON d.patient_id = p.patient_id
     JOIN samples s ON s.patient_id = p.patient_id
     JOIN patient_mutations pm ON pm.sample_id = s.sample_id
     WHERE p.user_id IS NULL
     GROUP BY p.patient_id, p.first_name, p.last_name
     HAVING COUNT(DISTINCT pm.mutation_id) BETWEEN 5 AND 150
     ORDER BY p.patient_id
     LIMIT 2"
)->fetchAll();
if (count($picked) < 2) {
    echo "\nCould not find two unlinked patients with mutations to test with.\n";
    exit(1);
}
[$patientA, $patientB] = $picked;

// Temporary logins (removed at the end, even if a check fails)
$hash = password_hash(PASSWORD, PASSWORD_DEFAULT);
$pdo->prepare('DELETE FROM users WHERE email IN (?, ?, ?)')->execute([PATIENT_A_EMAIL, PATIENT_B_EMAIL, NO_RECORD_EMAIL]);
$newUser = $pdo->prepare("INSERT INTO users (username, email, password_hash, role) VALUES (?, ?, ?, 'patient')");
$newUser->execute(['test_patient_a', PATIENT_A_EMAIL, $hash]);
$userA = (int)$pdo->lastInsertId();
$newUser->execute(['test_patient_b', PATIENT_B_EMAIL, $hash]);
$userB = (int)$pdo->lastInsertId();
$newUser->execute(['test_patient_none', NO_RECORD_EMAIL, $hash]);
$userNone = (int)$pdo->lastInsertId();
$pdo->prepare('UPDATE patients SET user_id = ? WHERE patient_id = ?')->execute([$userA, $patientA['patient_id']]);
$pdo->prepare('UPDATE patients SET user_id = ? WHERE patient_id = ?')->execute([$userB, $patientB['patient_id']]);
$consentStart = $count('SELECT COALESCE(MAX(consent_id), 0) FROM patient_consents');
$appointmentStart = $count('SELECT COALESCE(MAX(appointment_id), 0) FROM appointments');

register_shutdown_function(function () use ($pdo, $userA, $userB, $userNone, $patientA, $patientB, $consentStart, $appointmentStart) {
    $ids = "$userA, $userB, $userNone";
    $pids = (int)$patientA['patient_id'] . ', ' . (int)$patientB['patient_id'];
    $pdo->exec("DELETE FROM appointments WHERE appointment_id > $appointmentStart AND patient_id IN ($pids)");
    $pdo->exec("DELETE FROM patient_consents WHERE consent_id > $consentStart AND patient_id IN ($pids)");
    $pdo->exec("DELETE FROM audit_logs WHERE user_id IN ($ids)");
    $pdo->exec("UPDATE patients SET user_id = NULL WHERE user_id IN ($ids)");
    $pdo->exec("DELETE FROM users WHERE user_id IN ($ids)");
});

// Start PHP's built-in server unless --base was given
if ($base === '') {
    $log = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'patient-pages-test-server.log';
    $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $root . '/public/pages'],
                        [0 => ['pipe', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes);
    if (!is_resource($server)) {
        echo "\nCould not start PHP's built-in server. Run with --base=<address of public/pages on Apache>.\n";
        exit(1);
    }
    register_shutdown_function(fn() => proc_terminate($server));
    $base = "http://127.0.0.1:$port";
    $ready = false;
    for ($i = 0; $i < 50 && !$ready; $i++) {
        usleep(100000);
        $ready = @fsockopen('127.0.0.1', $port) !== false;
    }
    if (!$ready) {
        echo "\nThe built-in server didn't start on port $port (in use?). Try --port=8791. Log: $log\n";
        exit(1);
    }
    echo "\n(started PHP's built-in server at $base, log: $log)\n";
}

$a = new Browser($base);
$b = new Browser($base);

// ===========================================================================
section('2. Access control');
// ===========================================================================

check('signed-out visitors are sent to the login page from every patient page', function () use ($base) {
    $guest = new Browser($base);
    foreach (PATIENT_PAGES as $page) {
        ok(redirects_to_login($guest->get($page)), "$page did not redirect a signed-out visitor to login.php");
    }
});

check('oncologists and researchers are sent to the login page from every patient page', function () use ($base, $pdo) {
    $staff = [
        'oncologist' => $pdo->query("SELECT u.email FROM users u JOIN professionals p ON p.user_id = u.user_id WHERE p.professional_type = 'oncologist' ORDER BY u.user_id LIMIT 1")->fetchColumn(),
        'researcher' => $pdo->query("SELECT u.email FROM users u JOIN professionals p ON p.user_id = u.user_id WHERE p.professional_type = 'researcher' ORDER BY u.user_id LIMIT 1")->fetchColumn(),
    ];
    foreach ($staff as $role => $email) {
        $browser = new Browser($base);
        $browser->login((string)$email, $role);
        foreach (PATIENT_PAGES as $page) {
            ok(redirects_to_login($browser->get($page)), "$page let a signed-in $role in");
        }
    }
});

check('a wrong password does not sign the patient in', function () use ($base) {
    $browser = new Browser($base);
    $browser->login(PATIENT_A_EMAIL, 'patient', 'not-the-password');
    ok(redirects_to_login($browser->get('patient-dashboard.php')), 'still signed in after a wrong password');
});

check('a patient account with no patient record gets a clear message, not someone else\'s data', function () use ($base) {
    $browser = new Browser($base);
    $browser->login(NO_RECORD_EMAIL, 'patient');
    foreach (['records.php', 'settings.php'] as $page) {
        $r = $browser->get($page);
        same(404, $r['status'], "$page status");
        contains($r['body'], 'No patient record is linked to this account', "$page message");
    }
});

$a->login(PATIENT_A_EMAIL, 'patient');
$b->login(PATIENT_B_EMAIL, 'patient');

// ===========================================================================
section('3. Every page loads with the patient\'s own data');
// ===========================================================================

$pagesA = [];
check('every patient page loads (200, no PHP errors)', function () use ($a, &$pagesA) {
    foreach (PATIENT_PAGES as $page) {
        $r = $a->get($page);
        same(200, $r['status'], "$page status");
        no_php_errors($r['body'], $page);
        $pagesA[$page] = $r['body'];
    }
});

check('the overview and results greet the signed-in patient by name', function () use (&$pagesA, $patientA) {
    contains($pagesA['patient-dashboard.php'] ?? '', 'Hello, ' . e($patientA['first_name']), 'overview greeting');
    contains($pagesA['results.php'] ?? '', 'Hello, ' . e($patientA['first_name']), 'results greeting');
    contains($pagesA['records.php'] ?? '', e($patientA['first_name'] . ' ' . $patientA['last_name']), 'name on My records');
});

check('the latest diagnosis matches the database', function () use (&$pagesA, $pdo, $patientA) {
    $stmt = $pdo->prepare('SELECT ct.cancer_name FROM patient_diagnoses d JOIN cancer_types ct ON ct.cancer_type_id = d.cancer_type_id
                           WHERE d.patient_id = ? ORDER BY d.date_of_diagnosis DESC, d.diagnosis_id DESC LIMIT 1');
    $stmt->execute([$patientA['patient_id']]);
    $cancer = (string)$stmt->fetchColumn();
    contains($pagesA['patient-dashboard.php'] ?? '', e($cancer), 'diagnosis on the overview');
    contains($pagesA['results.php'] ?? '', e($cancer), 'diagnosis on the results');
    contains($pagesA['records.php'] ?? '', e($cancer), 'diagnosis history on My records');
});

check('My records lists every sample, and the results list every mutation, from the database', function () use (&$pagesA, $pdo, $patientA) {
    $stmt = $pdo->prepare('SELECT sample_code FROM samples WHERE patient_id = ?');
    $stmt->execute([$patientA['patient_id']]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $code) {
        contains($pagesA['records.php'] ?? '', e($code), "sample $code on My records");
    }
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM samples s JOIN patient_mutations pm ON pm.sample_id = s.sample_id WHERE s.patient_id = ?');
    $stmt->execute([$patientA['patient_id']]);
    same((int)$stmt->fetchColumn(), substr_count($pagesA['results.php'] ?? '', '<tr data-impact='), 'mutation rows on the results page');
});

check('Find a doctor lists every oncologist', function () use (&$pagesA, $pdo) {
    foreach ($pdo->query("SELECT first_name, last_name FROM professionals WHERE professional_type = 'oncologist'") as $d) {
        contains($pagesA['doctors.php'] ?? '', e('Dr ' . $d['first_name'] . ' ' . $d['last_name']), 'oncologist listed');
    }
});

check('opening the overview writes an audit record for that patient', function () use ($pdo, $userA, $patientA) {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM audit_logs WHERE user_id = ? AND action = 'view_own_profile' AND entity_id = ?");
    $stmt->execute([$userA, $patientA['patient_id']]);
    ok((int)$stmt->fetchColumn() > 0, 'no view_own_profile audit row');
});

// ===========================================================================
section('4. Privacy between patients');
// ===========================================================================

check("patient A's pages never show patient B's name or samples", function () use (&$pagesA, $pdo, $patientB) {
    $stmt = $pdo->prepare('SELECT sample_code FROM samples WHERE patient_id = ?');
    $stmt->execute([$patientB['patient_id']]);
    $codesB = $stmt->fetchAll(PDO::FETCH_COLUMN);
    foreach ($pagesA as $page => $body) {
        lacks($body, e($patientB['first_name'] . ' ' . $patientB['last_name']), "$page (patient B's name)");
        foreach ($codesB as $code) {
            lacks($body, e($code), "$page (patient B's sample $code)");
        }
    }
});

check('a patient cannot choose whose record to see through the address bar', function () use ($a, $patientA, $patientB) {
    foreach (['records.php', 'results.php', 'patient-dashboard.php'] as $page) {
        $body = $a->get("$page?patient_id={$patientB['patient_id']}&id={$patientB['patient_id']}")['body'];
        lacks($body, e($patientB['first_name'] . ' ' . $patientB['last_name']), "$page with patient B's id in the URL");
        contains($body, e($patientA['first_name']), "$page still shows patient A");
    }
});

// ===========================================================================
section('5. Appointment requests');
// ===========================================================================

$appointmentCount = function () use ($count, $patientA): int {
    return $count('SELECT COUNT(*) FROM appointments WHERE patient_id = ?', [$patientA['patient_id']]);
};
$tomorrow = (new DateTimeImmutable('tomorrow'))->format('Y-m-d');
$valid = ['appointment_type' => APPOINTMENT_TYPES[0], 'preferred_date' => $tomorrow, 'note' => 'TEST request: please call after 3pm'];

check('a request without the form token is refused and nothing is saved', function () use ($a, $valid, $appointmentCount) {
    $before = $appointmentCount();
    same(400, $a->post('appointments.php', $valid)['status'], 'status');
    same($before, $appointmentCount(), 'appointments saved');
});

check('invalid requests show an error and save nothing', function () use ($a, $valid, $appointmentCount) {
    $before = $appointmentCount();
    $token = csrf_on($a->get('appointments.php')['body']);
    ok($token !== '', 'no form token on the appointments page');
    $cases = [
        'unknown type' => ['appointment_type' => 'Surgery tomorrow'] + $valid,
        'past date'    => ['preferred_date' => '2020-01-01'] + $valid,
        'not a date'   => ['preferred_date' => '31/02/2027'] + $valid,
        'long note'    => ['note' => str_repeat('x', 501)] + $valid,
    ];
    foreach ($cases as $case => $form) {
        $r = $a->post('appointments.php', ['csrf_token' => $token] + $form);
        same(200, $r['status'], "$case: status");
        contains($r['body'], 'notice-error', "$case: error message");
    }
    same($before, $appointmentCount(), 'appointments saved');
});

check('a valid request is saved as "requested" for that patient, with an audit record', function () use ($a, $valid, $appointmentCount, $pdo, $patientA, $userA) {
    $before = $appointmentCount();
    $token = csrf_on($a->get('appointments.php')['body']);
    $r = $a->post('appointments.php', ['csrf_token' => $token] + $valid);
    ok(in_array($r['status'], [302, 303], true) && str_contains((string)$r['location'], 'requested=1'), 'no redirect back with requested=1');
    same($before + 1, $appointmentCount(), 'appointments saved');
    $stmt = $pdo->prepare('SELECT status, appointment_type, appointment_date, requested_note FROM appointments WHERE patient_id = ? ORDER BY appointment_id DESC LIMIT 1');
    $stmt->execute([$patientA['patient_id']]);
    $row = $stmt->fetch();
    same('requested', $row['status'], 'status');
    same($valid['appointment_type'], $row['appointment_type'], 'type');
    same($valid['note'], $row['requested_note'], 'note');
    ok(str_starts_with((string)$row['appointment_date'], $valid['preferred_date']), 'date');
    same(1, (int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE user_id = $userA AND action = 'request_appointment'")->fetchColumn(), 'audit rows');
    contains($a->get('appointments.php?requested=1')['body'], 'Your request has been sent', 'confirmation message');
});

check("another patient never sees that request", function () use ($b, $valid) {
    lacks($b->get('appointments.php')['body'], e($valid['note']), "patient B's appointments page");
});

// ===========================================================================
section('6. AI and data settings');
// ===========================================================================

$consentRows = function () use ($count, $patientA, $consentStart): int {
    return $count('SELECT COUNT(*) FROM patient_consents WHERE patient_id = ? AND consent_id > ?', [$patientA['patient_id'], $consentStart]);
};

check('saving settings without the form token is refused and nothing is recorded', function () use ($a, $consentRows) {
    $before = $consentRows();
    same(400, $a->post('settings.php', ['ai_processing' => '1'])['status'], 'status');
    same($before, $consentRows(), 'consent rows');
});

check('turning AI processing on records one "granted" decision, and the page shows it ticked', function () use ($a, $consentRows, $pdo, $patientA) {
    $before = $consentRows();
    $token = csrf_on($a->get('settings.php')['body']);
    $r = $a->post('settings.php', ['csrf_token' => $token, 'ai_processing' => '1']);
    ok(in_array($r['status'], [302, 303], true) && str_contains((string)$r['location'], 'saved=1'), 'no redirect back with saved=1');
    same($before + 1, $consentRows(), 'consent rows (only the choice that changed)');
    same('granted', latest_consent_status($pdo, (int)$patientA['patient_id'], 'ai_processing'), 'latest AI-processing consent');
    ok(preg_match('/name="ai_processing" value="1"\s*checked/', $a->get('settings.php')['body']) === 1, 'AI processing box not ticked');
});

check('saving the same choices again records nothing new', function () use ($a, $consentRows) {
    $before = $consentRows();
    $token = csrf_on($a->get('settings.php')['body']);
    $a->post('settings.php', ['csrf_token' => $token, 'ai_processing' => '1']);
    same($before, $consentRows(), 'consent rows');
});

check('turning AI processing off records "denied", and the newest decision applies', function () use ($a, $consentRows, $pdo, $patientA) {
    $before = $consentRows();
    $token = csrf_on($a->get('settings.php')['body']);
    $a->post('settings.php', ['csrf_token' => $token]);
    same($before + 1, $consentRows(), 'consent rows');
    same('denied', latest_consent_status($pdo, (int)$patientA['patient_id'], 'ai_processing'), 'latest AI-processing consent');
    ok(!consent_granted($pdo, (int)$patientA['patient_id'], 'ai_processing'), 'AI processing still counted as granted');
});

check("one patient's settings never change another's", function () use ($count, $patientB, $consentStart) {
    same(0, $count('SELECT COUNT(*) FROM patient_consents WHERE patient_id = ? AND consent_id > ?', [$patientB['patient_id'], $consentStart]), "patient B's consent rows");
});

// ===========================================================================
echo "\n" . str_repeat('-', 60) . "\n";
printf("%d passed, %d failed\n", $results['pass'], $results['fail']);
if ($results['fail']) {
    echo "\nFailures:\n  - " . implode("\n  - ", $results['failures']) . "\n";
}
exit($results['fail'] ? 1 : 0);
