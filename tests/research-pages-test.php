<?php
/*
 * Researcher pages: automated checks
 * ===================================
 * Checks that every researcher page loads, shows the right data, only lets researchers in,
 * handles bad input safely, and that the feedback form saves and updates correctly.
 *
 * RUN (from the repository folder, with MySQL running in XAMPP and the database loaded).
 * The researcher pages are in public/pages/researcher/:
 *
 *     C:\xampp\php\php.exe tests\research-pages-test.php
 *
 * It starts PHP's own web server on 127.0.0.1:8765 for the duration of the run, so Apache
 * doesn't need to be running. To test through Apache instead, pass the address of the pages:
 *
 *     C:\xampp\php\php.exe tests\research-pages-test.php --base=http://localhost/biom9450-cancer-portal/public/pages
 *     (--base is the public/pages folder; the test adds researcher/ itself)
 *
 * Other options:  --port=8765   use a different port for the built-in server
 *                 --verbose     print every check, not just failures
 *
 * Exit code 0 = everything passed, 1 = something failed (so it can be used in scripts/CI).
 *
 * WHAT IT NEEDS
 *   - config/config.php pointing at the loaded cancerinsight database (the same file the site uses)
 *   - the demo accounts from database/generated/01_tcga_data.sql (password CancerInsight1!):
 *     iris.calloway@cancerinsight.test (researcher), and any oncologist
 *
 * WHAT IT CHANGES
 *   The feedback test saves one feedback row as the researcher and then deletes it again.
 *   The workflow test adds one assessment, one report and a few consent rows, then deletes them.
 *   Opening pages writes audit_logs rows; the run deletes the ones it created at the end.
 *   Nothing else is written.
 *
 * SECTIONS
 *   1. Helper functions          (includes/research.php, no database needed)
 *   2. Database and shared query (data loaded, prediction_sql() gives one sensible row per prediction)
 *   3. Access control            (signed out / oncologist / wrong method are turned away)
 *   4. Every page loads          (200, no PHP errors, chart data is valid JSON, charts script loaded)
 *   5. Pages agree with the DB   (tiles and chart data match direct queries)
 *   6. Bad input                 (unknown ids, invalid filters, injection-like text, huge page numbers)
 *   7. Feedback form             (CSRF, validation, save, update, shows in My feedback, cleanup)
 *   8. Oncologist workflow and consent  (doctor's assessment -> report draft -> released, and
 *                                patients who say no to research or AI are hidden; uses temporary rows)
 *   9. Oncologist feedback form  (oncologist/prediction-feedback.php: access, validation, save/update,
 *                                hidden researcher feedback, and researchers seeing the doctor's feedback)
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require $root . '/includes/research.php';

// ---------------------------------------------------------------------------
// Options
// ---------------------------------------------------------------------------
$opts = getopt('', ['base::', 'port::', 'verbose']);
$verbose = isset($opts['verbose']);
$port = (int)($opts['port'] ?? 8765);
$base = rtrim((string)($opts['base'] ?? ''), '/');

const PASSWORD = 'CancerInsight1!';
const RESEARCHER_EMAIL = 'iris.calloway@cancerinsight.test';

// ---------------------------------------------------------------------------
// A very small test runner
// ---------------------------------------------------------------------------
$results = ['pass' => 0, 'fail' => 0, 'failures' => []];
$section = '';

function section(string $name): void
{
    global $section;
    $section = $name;
    echo "\n== $name ==\n";
}

/** Runs one check. The callback returns nothing (pass) or throws (fail). */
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

function near(float $expected, float $actual, float $tolerance, string $what): void
{
    if (abs($expected - $actual) > $tolerance) {
        throw new CheckFailed("$what: expected $expected (±$tolerance), got $actual");
    }
}

function contains(string $haystack, string $needle, string $what): void
{
    if (strpos($haystack, $needle) === false) {
        throw new CheckFailed("$what: expected to find " . var_export($needle, true));
    }
}

// ---------------------------------------------------------------------------
// HTTP client with a cookie jar (no curl needed). Redirects are NOT followed,
// so tests can check where a page sends you.
// ---------------------------------------------------------------------------
class Browser
{
    private array $cookies = [];

    public function __construct(private string $base) {}

    /** @return array{status:int, headers:array<string,string>, body:string, location:?string} */
    public function request(string $method, string $path, array $form = []): array
    {
        // researcher pages live in public/pages/researcher/; tests name them by file name
        if (preg_match('/^(research-|researcher-dashboard|model-performance|my-feedback|feedback-save)/', $path)) {
            $path = 'researcher/' . $path;
        }
        $headers = ['User-Agent: research-pages-test'];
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
                $parsed = [];               // keep only the last response's headers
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
        return ['status' => $status, 'headers' => $parsed, 'body' => (string)$body, 'location' => $parsed['location'] ?? null];
    }

    public function get(string $path): array { return $this->request('GET', $path); }
    public function post(string $path, array $form): array { return $this->request('POST', $path, $form); }

    public function login(string $email, string $role): array
    {
        $this->get('login.php');                       // picks up a session cookie first
        return $this->post('login.php', ['email' => $email, 'password' => PASSWORD, 'role' => $role]);
    }
}

/** Fails if the page shows a PHP error, warning, notice or deprecation message. */
function no_php_errors(string $body, string $page): void
{
    if (preg_match('/<b>(Fatal error|Warning|Notice|Deprecated|Parse error)<\/b>:.*?<br/s', $body, $m)
        || preg_match('/(Fatal error|Uncaught \w+Exception|PDOException)/', $body, $m)) {
        throw new CheckFailed("$page shows a PHP error: " . trim(strip_tags($m[0])));
    }
}

/** Every chart slot on a page: id => decoded JSON. Fails if a data block is missing or invalid. */
function chart_data(string $body, string $page): array
{
    $charts = [];
    preg_match_all('/<div id="(chart-[a-z0-9-]+)"[^>]*class="[^"]*chart-slot/', $body, $slots);
    foreach ($slots[1] as $id) {
        // Wakana's test-results charts (chart-test-*) share one data block, chart-test-data
        $dataId = str_starts_with($id, 'chart-test-') ? 'chart-test' : $id;
        if (!preg_match('/<script type="application\/json" id="' . preg_quote($dataId, '/') . '-data">(.*?)<\/script>/s', $body, $m)) {
            throw new CheckFailed("$page: chart slot #$id has no #$id-data block");
        }
        $data = json_decode($m[1], true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new CheckFailed("$page: #$id-data is not valid JSON (" . json_last_error_msg() . ')');
        }
        $charts[$id] = $data;
    }
    return $charts;
}

function h1(string $body): string
{
    return preg_match('/<h1[^>]*>(.*?)<\/h1>/s', $body, $m) ? trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES)) : '';
}

function hidden_input(string $body, string $name): ?string
{
    return preg_match('/name="' . preg_quote($name, '/') . '" value="([^"]*)"/', $body, $m) ? html_entity_decode($m[1]) : null;
}

/** Number printed in the first tile whose label contains $label ("2,000" -> 2000, "93.5%" -> 93.5). */
function tile_value(string $body, string $label): ?float
{
    if (!preg_match_all('/<span class="tile-value">(.*?)<\/span>\s*<span class="tile-label">(.*?)<\/span>/s', $body, $m, PREG_SET_ORDER)) {
        return null;
    }
    foreach ($m as $tile) {
        if (stripos(strip_tags($tile[2]), $label) !== false) {
            $v = preg_replace('/[^0-9.\-]/', '', strip_tags($tile[1]));
            return $v === '' ? null : (float)$v;
        }
    }
    return null;
}

// ===========================================================================
// 1. Helper functions
// ===========================================================================
section('1. Helper functions');

check('every cancer type code belongs to exactly one organ group', function () {
    $codes = array_merge(...array_map(fn($g) => $g[1], array_values(CANCER_GROUPS)));
    same(count($codes), count(array_unique($codes)), 'codes listed in more than one group');
    ok(count($codes) >= 33, 'the 33 TCGA codes are missing');
    foreach (['Breast', 'Colorectal', 'Melanoma', 'Glioma', 'Thyroid', 'Kidney'] as $name) {   // ml/model.json types
        ok(cancer_group($name) !== 'other', "$name (logistic-regression model type) has no organ group");
    }
    same('breast_gyn', cancer_group('BRCA'), 'group of BRCA');
    same('brain', cancer_group('GBM'), 'group of GBM');
    same('other', cancer_group('NOPE'), 'group of an unknown code');
    foreach (array_keys(CANCER_GROUPS) as $key) {
        ok(isset(GROUP_SHORT_NAMES[$key]), "short name for group $key");
    }
});

check('pct() formats fractions and handles null', function () {
    same('87%', pct(0.8734), 'pct(0.8734)');
    same('87.3%', pct(0.8734, 1), 'pct(0.8734, 1)');
    same('—', pct(null), 'pct(null)');
});

check('rating_chip() gives each score 0-5 its own colour and always prints the number', function () {
    for ($r = 0; $r <= 5; $r++) {
        $html = rating_chip($r);
        contains($html, "rating-chip-$r", "class for rating $r");
        contains($html, "$r / 5", "text for rating $r");
    }
    contains(rating_chip(3.6, 1), 'rating-chip-4', 'an average of 3.6 is coloured as 4');
    contains(rating_chip(3.6, 1), '3.6 / 5', 'an average keeps its decimal');
    contains(rating_chip(null), '—', 'no rating');
});

check('mutation_chip() gives all 16 mutation types different colour classes', function () {
    $classes = [];
    foreach (MUTATION_TYPES as $type) {
        ok(preg_match('/class="chip mt (mt-[a-z0-9_]+)"/', mutation_chip($type), $m) === 1, "chip class for $type");
        $classes[] = $m[1];
        contains(mutation_chip($type), e(mutation_label($type)), "label for $type");
    }
    same(16, count(array_unique($classes)), 'distinct chip classes');
    contains(mutation_chip('Something_New'), 'mt-other', 'unknown type falls back to mt-other');
    contains(mutation_chip('Nonsense_Mutation'), 'title="High impact"', 'impact level in the hover text');
    // every class has a colour in app.css
    $css = file_get_contents(dirname(__DIR__) . '/public/pages/styles/app.css');
    foreach (array_merge($classes, ['mt-other']) as $class) {
        contains($css, ".$class ", "app.css colour for .$class");
    }
});

check('status chips: report stages and diagnosis statuses all look different', function () {
    contains(status_chip('pending'), 'status-pending_review', 'awaiting report chip');
    contains(status_chip('draft'), 'status-report_draft', 'report draft chip');
    contains(status_chip('released'), 'status-released', 'report released chip');
    contains(status_chip('released'), 'Report released', 'chip text');
    contains(dx_status_chip('active'), 'dx-active', 'active chip');
    contains(dx_status_chip('remission'), 'dx-remission', 'remission chip');
    contains(dx_status_chip(null), '—', 'missing status');
});

check('variant_name() writes GRCh37 positions and shortens long alleles', function () {
    same('chr17:7,577,120 C>T', variant_name(['chromosome' => '17', 'genomic_position' => 7577120, 'original_allele' => 'C', 'altered_allele' => 'T']), 'SNV');
    same('chr1:100 ACGTACGT…>-', variant_name(['chromosome' => '1', 'genomic_position' => 100, 'original_allele' => 'ACGTACGTACGT', 'altered_allele' => '-']), 'long deletion');
    same('chr1:100 …>A', variant_name(['chromosome' => '1', 'genomic_position' => 100, 'original_allele' => null, 'altered_allele' => 'A']), 'allele too long for the schema');
});

check('patient_link() shows only the patient ID', function () {
    same('<a class="row-link" href="research-patient.php?id=48">Patient 48</a>', patient_link(48), 'link');
});

check('mutation_impact() puts every MAF type in one of the 4 levels', function () {
    $expect = ['Nonsense_Mutation' => 'high', 'Frame_Shift_Del' => 'high', 'Splice_Site' => 'high',
               'Missense_Mutation' => 'moderate', 'In_Frame_Ins' => 'moderate', 'Silent' => 'low',
               "3'UTR" => 'modifier', 'Intron' => 'modifier', 'RNA' => 'modifier'];
    foreach ($expect as $type => $level) {
        same($level, mutation_impact($type), "impact of $type");
    }
});

// ===========================================================================
// 2. Database and the shared prediction query
// ===========================================================================
section('2. Database and shared query');

try {
    require $root . '/includes/db.php';      // creates $pdo from config/config.php
} catch (Throwable $e) {
    echo "  FAIL  can't connect to the database: {$e->getMessage()}\n";
    echo "        Start MySQL in the XAMPP Control Panel and check config/config.php.\n";
    exit(1);
}

// Everything this run adds to audit_logs (page views, feedback) is removed again at the end
$runAuditStart = (int)$pdo->query('SELECT COALESCE(MAX(log_id), 0) FROM audit_logs')->fetchColumn();

$count = fn(string $sql, array $params = []) => (function () use ($pdo, $sql, $params) {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
})();

check('the TCGA data and demo accounts are loaded', function () use ($count) {
    ok($count('SELECT COUNT(*) FROM patients') > 0, 'no patients: load database/generated/01_tcga_data.sql');
    same(33, $count('SELECT COUNT(*) FROM cancer_types'), 'cancer types');
    ok($count('SELECT COUNT(*) FROM predictions') > 0, 'no predictions: load database/generated/02_predictions.sql');
    ok($count("SELECT COUNT(*) FROM professionals WHERE professional_type = 'researcher'") >= 1, 'no researcher accounts');
    ok($count("SELECT COUNT(*) FROM professionals WHERE professional_type = 'oncologist'") >= 1, 'no oncologist accounts');
    same(1, $count('SELECT COUNT(*) FROM users WHERE email = ?', [RESEARCHER_EMAIL]), 'researcher demo account ' . RESEARCHER_EMAIL);
});

check('every cancer_types code is in CANCER_GROUPS (so every type gets a colour)', function () use ($pdo) {
    foreach ($pdo->query('SELECT cancer_name FROM cancer_types') as $row) {
        ok(cancer_group($row['cancer_name']) !== 'other', "{$row['cancer_name']} is not in an organ group");
    }
});

check('every prediction has one probability per cancer type, adding up to 1', function () use ($count) {
    // the logistic-regression model (ml/model.json) predicts 6 cancer groups; the other models all 33 types
    same(0, $count("SELECT COUNT(*) FROM (SELECT pr.prediction_id FROM prediction_results pr
                                            JOIN predictions p ON p.prediction_id = pr.prediction_id
                                            GROUP BY pr.prediction_id, p.model_used
                                            HAVING COUNT(*) <> CASE WHEN p.model_used = 'logreg-mutations-v1' THEN 6
                                                                    ELSE (SELECT COUNT(*) FROM cancer_types) END) bad"), 'predictions with the wrong number of results');
    same(0, $count('SELECT COUNT(*) FROM (SELECT prediction_id FROM prediction_results GROUP BY prediction_id
                                            HAVING ABS(SUM(prediction_probability) - 1) > 0.01) bad'), 'predictions whose probabilities do not add up to 1');
    same(0, $count('SELECT COUNT(*) FROM prediction_results WHERE prediction_probability < 0 OR prediction_probability > 1'), 'probabilities outside 0-1');
});

check('prediction_sql() returns exactly one row per prediction', function () use ($count, $pdo) {
    // patients who said no to research or to AI processing are left out on purpose
    $hidden = array_unique(array_merge(hidden_patient_ids($pdo), denied_patient_ids($pdo, 'ai_processing')));
    $visible = 'SELECT COUNT(*) FROM predictions' . ($hidden ? ' WHERE patient_id NOT IN (' . implode(',', array_map('intval', $hidden)) . ')' : '');
    same($count($visible), $count('SELECT COUNT(*) FROM (' . prediction_sql() . ') pv'), 'rows');
    same($count($visible), $count('SELECT COUNT(DISTINCT prediction_id) FROM (' . prediction_sql() . ') pv'), 'distinct prediction ids');
});

check('prediction_sql(): the call is the highest probability, and "correct" matches the latest diagnosis', function () use ($pdo, $count) {
    same(0, $count('SELECT COUNT(*) FROM (' . prediction_sql() . ') pv
                    WHERE pv.top_probability < (SELECT MAX(prediction_probability) FROM prediction_results r WHERE r.prediction_id = pv.prediction_id)'),
         'predictions whose call is not the highest probability');
    same(0, $count('SELECT COUNT(*) FROM (' . prediction_sql() . ') pv WHERE pv.correct NOT IN (0, 1)'), 'correct values other than 0/1/NULL');
    same(0, $count('SELECT COUNT(*) FROM (' . prediction_sql() . ') pv WHERE pv.dx_type_id IS NULL AND pv.correct IS NOT NULL'), '"correct" set without a diagnosis');
    // spot-check 20 predictions by hand
    foreach ($pdo->query('SELECT * FROM (' . prediction_sql() . ') pv ORDER BY pv.prediction_id LIMIT 20') as $p) {
        $stmt = $pdo->prepare('SELECT cancer_type_id FROM patient_diagnoses WHERE patient_id = ? ORDER BY date_of_diagnosis DESC, diagnosis_id DESC LIMIT 1');
        $stmt->execute([$p['patient_id']]);
        $dx = $stmt->fetchColumn();
        same($dx === false ? null : (int)$dx, $p['dx_type_id'] === null ? null : (int)$p['dx_type_id'], "diagnosis of prediction {$p['prediction_id']}");
        if ($dx !== false) {
            same((int)$p['top_type_id'] === (int)$dx ? 1 : 0, (int)$p['correct'], "correct flag of prediction {$p['prediction_id']}");
        }
    }
});

check('prediction_sql(): the report stage and "reviewed" follow the reports linked to each prediction', function () use ($count, $pdo) {
    same(0, $count("SELECT COUNT(*) FROM (" . prediction_sql() . ") pv WHERE pv.status NOT IN ('pending', 'draft', 'released')"), 'unknown stages');
    same(0, $count("SELECT COUNT(*) FROM (" . prediction_sql() . ") pv WHERE pv.reviewed <> (pv.status = 'released')"), '"reviewed" out of step with the stage');
    if (table_exists($pdo, 'oncologist_reports')) {
        same($count("SELECT COUNT(DISTINCT prediction_id) FROM oncologist_reports WHERE report_status = 'released' AND prediction_id IS NOT NULL"
                    . visible_patients_sql($pdo, 'patient_id')),
             $count("SELECT COUNT(*) FROM (" . prediction_sql() . ") pv WHERE pv.status = 'released'"), 'predictions with a released report');
    } else {
        same(0, $count("SELECT COUNT(*) FROM (" . prediction_sql() . ") pv WHERE pv.status <> 'pending'"), 'stages without a reports table');
    }
});

check('every prediction was run by an oncologist', function () use ($count) {
    same(0, $count("SELECT COUNT(*) FROM predictions p LEFT JOIN professionals pr ON pr.user_id = p.user_id
                    WHERE pr.professional_type IS NULL OR pr.professional_type <> 'oncologist'"), 'predictions not run by an oncologist');
});

// ===========================================================================
// Start a web server (unless --base was given)
// ===========================================================================
$server = null;
if ($base === '') {
    $docroot = $root . '/public/pages';
    $log = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'research-pages-test-server.log';
    $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $docroot],
                        [0 => ['pipe', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes);
    if (!is_resource($server)) {
        echo "\nCould not start PHP's built-in server. Run with --base=<address of public/pages on Apache>.\n";
        exit(1);
    }
    register_shutdown_function(function () use ($server) {
        proc_terminate($server);
    });
    $base = "http://127.0.0.1:$port";
    $ready = false;
    for ($i = 0; $i < 50 && !$ready; $i++) {
        usleep(100000);
        $ready = @fsockopen('127.0.0.1', $port) !== false;
    }
    if (!$ready) {
        echo "\nThe built-in server didn't start on port $port (in use?). Try --port=8790. Log: $log\n";
        exit(1);
    }
    echo "\n(started PHP's built-in server at $base, log: $log)\n";
}

// IDs the page tests use: real rows from the database
$ids = [
    'oncologist'  => (int)$pdo->query("SELECT p.user_id FROM predictions p GROUP BY p.user_id ORDER BY COUNT(*) DESC LIMIT 1")->fetchColumn(),
    'researcher'  => (int)$pdo->query("SELECT user_id FROM professionals WHERE professional_type = 'researcher' ORDER BY user_id LIMIT 1")->fetchColumn(),
    'patient'     => (int)$pdo->query('SELECT patient_id FROM predictions ORDER BY patient_id LIMIT 1')->fetchColumn(),
    'prediction'  => (int)$pdo->query("SELECT prediction_id FROM predictions ORDER BY created_at DESC, prediction_id LIMIT 1")->fetchColumn(),
];
$oncologistEmail = (string)$pdo->query("SELECT u.email FROM users u JOIN professionals pr ON pr.user_id = u.user_id
                                         WHERE pr.professional_type = 'oncologist' ORDER BY u.user_id LIMIT 1")->fetchColumn();

$pages = [
    // path => [expected <h1> (start of), chart slots expected]
    'researcher/researcher-dashboard.php'                  => ['Welcome back', ['chart-pipeline', 'chart-group-accuracy', 'chart-genes']],
    'researcher/research-doctors.php'                      => ['Doctors', ['chart-doctor-accuracy']],
    "researcher/research-doctor.php?id={$ids['oncologist']}" => ['Dr ', ['chart-doctor-ratings']],
    "researcher/research-patient.php?id={$ids['patient']}" => ["Patient {$ids['patient']}", ['chart-patient-timeline', 'chart-patient-impact']],
    'researcher/research-predictions.php'                  => ['Predictions', []],
    "researcher/research-prediction.php?id={$ids['prediction']}" => ['Patient ', ['chart-probabilities']],
    'researcher/model-performance.php'                     => ['Model performance', ['chart-confusion', 'chart-version-accuracy', 'chart-type-accuracy', 'chart-calibration']],
    // (model-performance.php also has Wakana's chart-test-* slots when ml/model_metrics.json exists)
    'researcher/my-feedback.php'                           => ['My feedback', []],
];

// ===========================================================================
// 3. Access control
// ===========================================================================
section('3. Access control');

check('signed out: every researcher page sends you to the login page', function () use ($base, $pages) {
    $guest = new Browser($base);
    foreach (array_keys($pages) as $path) {
        $r = $guest->get($path);
        ok(in_array($r['status'], [302, 303], true), "$path: expected a redirect, got {$r['status']}");
        ok(str_contains((string)$r['location'], 'login.php'), "$path redirects to {$r['location']} instead of login.php");
        ok(!str_contains($r['body'], 'Patient '), "$path leaked page content before redirecting");
    }
});

check('signed in as an oncologist: researcher pages are refused', function () use ($base, $oncologistEmail) {
    $doc = new Browser($base);
    $r = $doc->login($oncologistEmail, 'oncologist');
    ok(in_array($r['status'], [302, 303], true) && str_contains((string)$r['location'], 'oncologist-dashboard.php'),
       "oncologist login failed (status {$r['status']}, location {$r['location']})");
    foreach (['researcher-dashboard.php', 'model-performance.php', 'research-predictions.php'] as $path) {
        $page = $doc->get($path);
        ok(str_contains((string)$page['location'], 'login.php'), "$path let an oncologist in (status {$page['status']})");
    }
});

check('a researcher signing in with the wrong password is refused', function () use ($base) {
    $b = new Browser($base);
    $b->get('login.php');
    $r = $b->post('login.php', ['email' => RESEARCHER_EMAIL, 'password' => 'wrong-password', 'role' => 'researcher']);
    same(200, $r['status'], 'status');
    contains($r['body'], 'Invalid email, password or account type.', 'error message');
});

check('feedback-save.php only accepts POST', function () use ($base) {
    $b = new Browser($base);
    $r = $b->get('feedback-save.php');
    same(405, $r['status'], 'status for GET');
    same('POST', $r['headers']['allow'] ?? null, 'Allow header');
});

// Signed-in researcher used by the rest of the run
$browser = new Browser($base);
$login = $browser->login(RESEARCHER_EMAIL, 'researcher');
check('the researcher demo account can sign in', function () use ($login) {
    ok(in_array($login['status'], [302, 303], true), "expected a redirect after login, got {$login['status']}");
    ok(str_contains((string)$login['location'], 'researcher-dashboard.php'), "login sent the researcher to {$login['location']}");
});
if ($results['fail'] && !in_array($login['status'], [302, 303], true)) {
    echo "\nCan't sign in as the researcher, so the page tests can't run.\n";
    goto summary;
}

// ===========================================================================
// 4. Every page loads
// ===========================================================================
section('4. Every page loads');

$bodies = [];
$charts = [];
foreach ($pages as $path => [$heading, $expectedCharts]) {
    check("$path loads with its charts", function () use ($browser, $path, $heading, $expectedCharts, &$bodies, &$charts) {
        $start = microtime(true);
        $r = $browser->get($path);
        $seconds = microtime(true) - $start;
        same(200, $r['status'], 'status');
        no_php_errors($r['body'], $path);
        ok(str_starts_with(h1($r['body']), $heading), "heading is '" . h1($r['body']) . "', expected it to start with '$heading'");
        $bodies[$path] = $r['body'];
        $charts[$path] = chart_data($r['body'], $path);
        foreach ($expectedCharts as $id) {
            ok(isset($charts[$path][$id]), "chart #$id is missing");
        }
        if ($expectedCharts) {
            contains($r['body'], 'js/research-charts.js', 'chart script');
        }
        ok($seconds < 10, sprintf('took %.1f s (over 10 s: a query is probably scanning a big table)', $seconds));
    });
}

check('the chart script and stylesheet are served', function () use ($browser) {
    $js = $browser->get('js/research-charts.js');
    same(200, $js['status'], 'research-charts.js status');
    foreach (['chart-pipeline', 'chart-group-accuracy', 'chart-genes', 'chart-doctor-accuracy', 'chart-doctor-ratings',
              'chart-patient-timeline', 'chart-patient-impact', 'chart-probabilities', 'chart-confusion',
              'chart-version-accuracy', 'chart-type-accuracy', 'chart-calibration'] as $id) {
        contains($js['body'], "'$id'", "research-charts.js draws #$id");
    }
    foreach (['chart-prediction-genes', 'chart-doctor-vs-model'] as $id) {
        contains($js['body'], "'$id'", "research-charts.js draws #$id");
    }
    $css = $browser->get('styles/app.css');
    same(200, $css['status'], 'app.css status');
    contains($css['body'], '.viz-tip', 'chart styles in app.css');
});

check('from the researcher/ folder, every stylesheet, script and nav link loads', function () use ($browser, $bodies) {
    $page = $bodies['researcher/researcher-dashboard.php'] ?? '';
    ok($page !== '', 'dashboard did not load');
    preg_match_all('/<link rel="stylesheet" href="([^"]+)"|<script src="([^"]+)"|<a href="([^"#?]+\.php)" class="nav-link/', $page, $m);
    $urls = array_filter(array_merge($m[1], $m[2], $m[3]), fn($u) => $u !== '' && !str_starts_with($u, 'http'));
    ok(count($urls) >= 8, 'expected the shared styles, the chart script and the nav links');
    foreach ($urls as $u) {
        // a URL relative to public/pages/researcher/: resolve "../" against that folder
        $path = str_starts_with($u, '../') ? substr($u, 3) : 'researcher/' . $u;
        $r = $browser->get($path);
        ok(in_array($r['status'], [200, 302, 303], true), "$u (from researcher/) gives {$r['status']}");
    }
});

check('researchers never see patient names, birthdates or sample codes', function () use ($pdo, $bodies, $ids) {
    $p = $pdo->prepare('SELECT first_name, last_name, birthdate FROM patients WHERE patient_id = ?');
    $p->execute([$ids['patient']]);
    $patient = $p->fetch();
    $s = $pdo->prepare('SELECT sample_code FROM samples WHERE patient_id = ? LIMIT 1');
    $s->execute([$ids['patient']]);
    $code = $s->fetchColumn();
    $page = $bodies["researcher/research-patient.php?id={$ids['patient']}"] ?? '';
    ok($page !== '', 'patient page did not load');
    ok(!str_contains($page, $patient['first_name'] . ' ' . $patient['last_name']), 'patient name shown');
    ok(!str_contains($page, $patient['birthdate']), 'birthdate shown');
    if ($code) {
        ok(!str_contains($page, $code), 'TCGA sample code shown');
    }
    ok(!str_contains(implode('', $bodies), 'TCGA-'), 'a TCGA sample code appears on a researcher page');
});

check('every page writes an audit_logs row when opened', function () use ($pdo, $ids) {
    $stmt = $pdo->prepare("SELECT DISTINCT action FROM audit_logs WHERE user_id = ? AND created_at >= NOW() - INTERVAL 10 MINUTE");
    $stmt->execute([$ids['researcher']]);
    $actions = $stmt->fetchAll(PDO::FETCH_COLUMN);
    foreach (['view_research_dashboard', 'view_doctors', 'view_doctor', 'view_patient_record', 'view_predictions',
              'view_prediction', 'view_model_performance', 'view_my_feedback'] as $action) {
        ok(in_array($action, $actions, true), "no '$action' audit row");
    }
});

// ===========================================================================
// 5. Pages agree with the database
// ===========================================================================
section('5. Pages agree with the database');

$latestModel = model_versions($pdo)[0] ?? null;

check('dashboard tiles: patients, samples and report counts', function () use ($bodies, $count, $pdo) {
    $page = $bodies['researcher/researcher-dashboard.php'];
    same((float)$count('SELECT COUNT(*) FROM patients p' . visible_patients_sql($pdo, 'p.patient_id', ' WHERE ')), tile_value($page, 'Patients'), 'Patients tile');
    same((float)$count('SELECT COUNT(*) FROM samples s' . visible_patients_sql($pdo, 's.patient_id', ' WHERE ')), tile_value($page, 'Samples'), 'Samples tile');
    same((float)$count('SELECT COUNT(*) FROM (' . prediction_sql() . ') pv WHERE pv.reviewed = 0'), tile_value($page, 'without a released report'), 'Awaiting report tile');
    same((float)$count('SELECT COUNT(*) FROM (' . prediction_sql() . ') pv WHERE pv.reviewed = 1'), tile_value($page, 'Report released'), 'Report released tile');
});

check('dashboard: Prediction timeline counts per model add up to all visible predictions', function () use ($charts, $count) {
    $models = $charts['researcher/researcher-dashboard.php']['chart-pipeline']['models'];
    $total = array_sum(array_map(fn($m) => $m['pending'] + $m['draft'] + $m['released'], $models));
    same($count('SELECT COUNT(*) FROM (' . prediction_sql() . ') pv'), $total, 'awaiting + draft + released');
    same($count('SELECT COUNT(DISTINCT model_used) FROM predictions'), count($models), 'model versions');
});

check('dashboard: organ-group accuracy matches the latest model', function () use ($charts, $pdo, $latestModel) {
    $data = $charts['researcher/researcher-dashboard.php']['chart-group-accuracy'];
    same($latestModel, $data['model'], 'model');
    same(8, count($data['groups']), 'groups');
    $stmt = $pdo->prepare('SELECT COUNT(*), AVG(correct) FROM (' . prediction_sql() . ') pv WHERE model_used = ? AND dx_type_id IS NOT NULL');
    $stmt->execute([$latestModel]);
    [$n, $acc] = $stmt->fetch(PDO::FETCH_NUM);
    same((int)$n, array_sum(array_column($data['groups'], 'n')), 'patients across groups');
    $weighted = array_sum(array_map(fn($g) => ($g['model_pct'] ?? 0) * $g['n'], $data['groups'])) / max(1, $n);
    near((float)$acc * 100, $weighted, 0.2, 'overall accuracy rebuilt from the groups (%)');
});

check('dashboard: gene chart counts are real patient counts', function () use ($charts, $pdo) {
    $data = $charts['researcher/researcher-dashboard.php']['chart-genes'];
    ok(isset($data['group_patients']) && count($data['group_patients']) === 8, 'group_patients missing');
    same($pdo->query('SELECT COUNT(DISTINCT patient_id) FROM patient_diagnoses' . visible_patients_sql($pdo, 'patient_id', ' WHERE '))->fetchColumn() + 0,
         array_sum($data['group_patients']), 'patients across groups (research opt-outs left out)');
    foreach ($data['genes'] as $gene => $byGroup) {
        $stmt = $pdo->prepare('SELECT COUNT(DISTINCT s.patient_id) FROM genes g JOIN mutations m ON m.gene_id = g.gene_id
                               JOIN patient_mutations pm ON pm.mutation_id = m.mutation_id JOIN samples s ON s.sample_id = pm.sample_id
                               WHERE g.gene_symbol = ?' . visible_patients_sql($pdo, 's.patient_id'));
        $stmt->execute([$gene]);
        same((int)$stmt->fetchColumn(), array_sum($byGroup), "patients with a $gene mutation");
        foreach ($byGroup as $group => $n) {
            ok($n <= $data['group_patients'][$group], "$gene in $group: $n is more than the group's patients");
        }
    }
});

check('doctors page: one entry per oncologist, with counts matching the database', function () use ($charts, $pdo, $count) {
    $docs = $charts['researcher/research-doctors.php']['chart-doctor-accuracy']['doctors'];
    same($count("SELECT COUNT(*) FROM professionals WHERE professional_type = 'oncologist'"), count($docs), 'doctors');
    foreach ($docs as $d) {
        same($count('SELECT COUNT(*) FROM (' . prediction_sql() . ') pv WHERE pv.doctor_id = ? AND pv.model_used = ?', [$d['id'], $charts['researcher/research-doctors.php']['chart-doctor-accuracy']['model']]),
             $d['n'], "predictions for {$d['name']}");
        ok($d['model_pct'] === null || ($d['model_pct'] >= 0 && $d['model_pct'] <= 100), "{$d['name']}: accuracy out of range");
    }
});

check('doctors page: name search suggests every oncologist', function () use ($bodies, $pdo) {
    $page = $bodies['researcher/research-doctors.php'];
    contains($page, 'list="doctor-names"', 'name field linked to suggestions');
    foreach ($pdo->query("SELECT first_name, last_name FROM professionals WHERE professional_type = 'oncologist'") as $d) {
        contains($page, '<option value="' . e($d['first_name'] . ' ' . $d['last_name']) . '">', "suggestion for {$d['first_name']} {$d['last_name']}");
    }
    ok(!str_contains($page, "aren't directly comparable"), 'the removed comparability note is back');
});

check('doctor detail: ratings chart matches their feedback', function () use ($charts, $ids, $count) {
    $ratings = $charts["researcher/research-doctor.php?id={$ids['oncologist']}"]['chart-doctor-ratings']['ratings'];
    same([1, 2, 3, 4, 5], array_column($ratings, 'rating'), 'ratings listed');
    same($count('SELECT COUNT(*) FROM feedback WHERE user_id = ?', [$ids['oncologist']]), array_sum(array_column($ratings, 'count')), 'reviews');
});

check('patient record: journey and impact chart match the database', function () use ($charts, $ids, $count, $pdo) {
    $page = $charts["researcher/research-patient.php?id={$ids['patient']}"];
    $events = $page['chart-patient-timeline']['events'];
    same($count('SELECT COUNT(*) FROM predictions WHERE patient_id = ?', [$ids['patient']]),
         count(array_filter($events, fn($e) => $e['type'] === 'model')), 'model runs on the journey');
    same(0, $events[0]['day'], 'journey starts at day 0');
    $days = array_column($events, 'day');
    $sorted = $days;
    sort($sorted);
    same($sorted, $days, 'journey events in time order');
    foreach ($events as $e) {
        ok(!preg_match('/\d{4}-\d{2}-\d{2}/', json_encode($e)), 'a full date appears in the journey data');
    }
    same($count('SELECT COUNT(*) FROM patient_mutations pm JOIN samples s ON s.sample_id = pm.sample_id WHERE s.patient_id = ?', [$ids['patient']]),
         array_sum(array_column($page['chart-patient-impact']['impacts'], 'count')), 'mutations by impact');
});

check('prediction page: probabilities cover every type, add to 100% and are highest first', function () use ($charts, $ids, $pdo) {
    $data = $charts["researcher/research-prediction.php?id={$ids['prediction']}"]['chart-probabilities'];
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM prediction_results WHERE prediction_id = ?');   // 33, or 6 for the logistic-regression model
    $stmt->execute([$ids['prediction']]);
    $typeCount = (int)$stmt->fetchColumn();
    same($typeCount, count($data['cancer_types']), 'types');
    near(100.0, array_sum($data['probabilities']), 1.0, 'total probability (%)');
    $values = array_map(fn($c) => $data['probabilities'][$c], $data['cancer_types']);
    $sorted = $values;
    rsort($sorted);
    same($sorted, $values, 'order');
    same((int)$pdo->query('SELECT COUNT(*) FROM cancer_types')->fetchColumn(), count($data['meta']), 'names and groups for every type');
    $stmt = $pdo->prepare('SELECT ct.cancer_name FROM (' . prediction_sql() . ' WHERE p.prediction_id = ?) pv JOIN cancer_types ct ON ct.cancer_type_id = pv.top_type_id');
    $stmt->execute([$ids['prediction']]);
    same($stmt->fetchColumn(), $data['cancer_types'][0], 'model call');
});

check('model performance: accuracy, balanced accuracy and counts match the database', function () use ($bodies, $charts, $pdo, $latestModel) {
    $page = $bodies['researcher/model-performance.php'];
    $stmt = $pdo->prepare('SELECT COUNT(*), AVG(correct) FROM (' . prediction_sql() . ') pv WHERE model_used = ? AND dx_type_id IS NOT NULL');
    $stmt->execute([$latestModel]);
    [$n, $acc] = $stmt->fetch(PDO::FETCH_NUM);
    near(round((float)$acc * 100, 1), (float)tile_value($page, 'Accuracy'), 0.05, 'Accuracy tile (%)');
    same((float)$n, tile_value($page, 'Predictions counted'), 'Predictions counted tile');

    $stmt = $pdo->prepare('SELECT AVG(acc) FROM (SELECT AVG(correct) AS acc FROM (' . prediction_sql() . ') pv
                           WHERE model_used = ? AND dx_type_id IS NOT NULL GROUP BY dx_type_id) per_type');
    $stmt->execute([$latestModel]);
    near(round((float)$stmt->fetchColumn() * 100, 1), (float)tile_value($page, 'Balanced accuracy'), 0.05, 'Balanced accuracy tile (%)');

    $c = $charts['researcher/model-performance.php'];
    $cells = $c['chart-confusion']['cells'];
    same(8, count($cells), 'confusion rows');
    same((int)$n, array_sum(array_map('array_sum', $cells)), 'confusion matrix total');
    same((int)$n, array_sum(array_map('array_sum', $c['chart-confusion']['types']['counts'])), '33-type matrix total');
    $diagonal = array_sum(array_map(fn($i) => $c['chart-confusion']['types']['counts'][$i][$i], array_keys($c['chart-confusion']['types']['counts'])));
    near((float)$acc * 100, $diagonal / $n * 100, 0.01, 'accuracy rebuilt from the 33-type diagonal (%)');
    same((int)$n, array_sum(array_column($c['chart-type-accuracy']['types'], 'n')), 'type accuracy total');
    same((int)$n, array_sum(array_column($c['chart-calibration']['bands'], 'n')), 'calibration bands total');
    foreach ($c['chart-calibration']['bands'] as $band) {
        if ($band['n']) {
            ok($band['mean_conf'] >= $band['from'] && $band['mean_conf'] <= max($band['to'], 100), "band {$band['from']}-{$band['to']}: average confidence {$band['mean_conf']} outside the band");
        }
    }
    foreach ($c['chart-version-accuracy']['versions'] as $v) {
        $stmt = $pdo->prepare('SELECT AVG(correct) FROM (' . prediction_sql() . ') pv WHERE model_used = ? AND dx_type_id IS NOT NULL');
        $stmt->execute([$v['model']]);
        near(round((float)$stmt->fetchColumn() * 100, 1), (float)$v['accuracy_pct'], 0.05, "accuracy of {$v['model']} (%)");
    }
});

check('predictions page: the "All" tab lists every prediction', function () use ($browser, $count) {
    $r = $browser->get('research-predictions.php?tab=all');
    no_php_errors($r['body'], 'research-predictions.php?tab=all');
    contains($r['body'], 'of ' . number_format($count('SELECT COUNT(*) FROM (' . prediction_sql() . ') pv')) . ' predictions', 'pager total');
});

// ===========================================================================
// 6. Bad input
// ===========================================================================
section('6. Bad input');

check('unknown or malformed ids give a 404 "isn\'t available" page', function () use ($browser, $ids) {
    $cases = ['research-doctor.php?id=999999' => "This doctor isn't available",
              "research-doctor.php?id={$ids['researcher']}" => "This doctor isn't available",     // a researcher, not an oncologist
              'research-doctor.php?id=abc' => "This doctor isn't available",
              'research-patient.php?id=0' => "This patient isn't available",
              'research-patient.php?id=99999999' => "This patient isn't available",
              'research-prediction.php?id=-5' => "This prediction isn't available",
              'research-prediction.php' => "This prediction isn't available"];
    foreach ($cases as $path => $heading) {
        $r = $browser->get($path);
        same(404, $r['status'], "$path status");
        no_php_errors($r['body'], $path);
        same($heading, h1($r['body']), "$path heading");
    }
});

check('invalid filter values are ignored and the page says so', function () use ($browser) {
    $r = $browser->get('research-predictions.php?tab=all&status=bogus&cancer=9999&version=nope&from=2026-13');
    same(200, $r['status'], 'status');
    no_php_errors($r['body'], 'predictions with bad filters');
    contains($r['body'], 'Ignored an invalid status', 'notice names the status filter');
    foreach (["model's call", 'model version', 'from month'] as $name) {
        contains(html_entity_decode($r['body'], ENT_QUOTES), $name, "notice names the $name filter");
    }
    $r = $browser->get('research-predictions.php?tab=all&from=2026-09&to=2026-01');
    contains($r['body'], 'date range (from is after to)', 'reversed date range notice');
});

check('injection-like text in every text filter is handled safely', function () use ($browser) {
    $evil = urlencode("' OR 1=1 -- <script>alert(1)</script>");
    foreach (["researcher-dashboard.php?q=$evil&gene=$evil&chromosome=$evil&type=$evil&from=$evil",
              "research-doctors.php?q=$evil&speciality=$evil&sort=$evil&dir=$evil",
              "research-predictions.php?tab=$evil&sort=$evil&dir=$evil&doctor=$evil",
              "model-performance.php?version=$evil&dx=$evil&from=$evil",
              "my-feedback.php?rating=$evil&version=$evil&match=$evil"] as $path) {
        $r = $browser->get($path);
        same(200, $r['status'], strtok($path, '?') . ' status');
        no_php_errors($r['body'], strtok($path, '?'));
        ok(!str_contains($r['body'], '<script>alert(1)</script>'), strtok($path, '?') . ' echoes the text without escaping it');
    }
});

check('the doctor name search finds a doctor by part of their name', function () use ($browser, $pdo) {
    $last = $pdo->query("SELECT last_name FROM professionals WHERE professional_type = 'oncologist' ORDER BY user_id LIMIT 1")->fetchColumn();
    $r = $browser->get('research-doctors.php?q=' . urlencode(substr($last, 0, 4)));
    contains($r['body'], e($last), 'matching doctor listed');
    $r = $browser->get('research-doctors.php?q=zzzzzz');
    contains($r['body'], 'No doctors match these filters.', 'empty result message');
});

check('page numbers past the end show the last page instead of an error', function () use ($browser) {
    foreach (['researcher-dashboard.php?ppage=999999&mpage=999999', 'research-predictions.php?tab=all&p=999999',
              'research-doctors.php?page=999999', 'my-feedback.php?p=-3'] as $path) {
        $r = $browser->get($path);
        same(200, $r['status'], strtok($path, '?') . ' status');
        no_php_errors($r['body'], $path);
    }
});

check('sorting only accepts known columns', function () use ($browser) {
    $a = $browser->get('research-doctors.php?sort=patients&dir=desc');
    contains($a['body'], 'aria-sort="descending"', 'sorted column marked');
    $b = $browser->get('research-predictions.php?tab=all&sort=confidence&dir=asc');
    same(200, $b['status'], 'confidence sort status');
    contains($b['body'], 'aria-sort="ascending"', 'sorted column marked');
});

// ===========================================================================
// 7. Feedback form
// ===========================================================================
section('7. Feedback form');

$feedbackPrediction = (int)$pdo->query('SELECT p.prediction_id FROM predictions p WHERE NOT EXISTS
                                        (SELECT 1 FROM feedback f WHERE f.prediction_id = p.prediction_id AND f.user_id = ' . $ids['researcher'] . ')
                                        ORDER BY p.prediction_id LIMIT 1')->fetchColumn();
$auditStart = (int)$pdo->query('SELECT COALESCE(MAX(log_id), 0) FROM audit_logs')->fetchColumn();
$myRows = fn() => $pdo->query("SELECT feedback_rating, comments FROM feedback WHERE prediction_id = $feedbackPrediction AND user_id = {$ids['researcher']}")->fetchAll();
$reviewedBefore = (int)$pdo->query('SELECT reviewed FROM (' . prediction_sql() . " WHERE p.prediction_id = $feedbackPrediction) pv")->fetchColumn();

try {
    check('a form without the right CSRF token is not saved', function () use ($browser, $feedbackPrediction, $myRows) {
        $r = $browser->post('feedback-save.php', ['prediction_id' => $feedbackPrediction, 'csrf_token' => 'forged', 'rating' => 4, 'comment' => 'x']);
        same(303, $r['status'], 'status');
        contains((string)$r['location'], "research-prediction.php?id=$feedbackPrediction", 'redirect');
        same([], $myRows(), 'saved rows');
        $page = $browser->get("research-prediction.php?id=$feedbackPrediction");
        contains($page['body'], 'Your session expired', 'message on the form');
    });

    $token = hidden_input($browser->get("research-prediction.php?id=$feedbackPrediction")['body'], 'csrf_token');

    check('the form has a CSRF token', function () use ($token) {
        ok($token !== null && strlen($token) >= 32, 'no csrf_token on the form');
    });

    check('a rating outside 1-5 is rejected with a message, and the comment is kept', function () use ($browser, $feedbackPrediction, $token, $myRows) {
        $r = $browser->post('feedback-save.php', ['prediction_id' => $feedbackPrediction, 'csrf_token' => $token, 'rating' => 9, 'comment' => 'kept text']);
        same(303, $r['status'], 'status');
        same([], $myRows(), 'saved rows');
        $page = $browser->get("research-prediction.php?id=$feedbackPrediction");
        contains($page['body'], 'Rate how useful the prediction was, from 1 to 5.', 'error message');
        contains($page['body'], 'kept text', 'comment kept in the form');
    });

    check('a comment over the limit is rejected', function () use ($browser, $feedbackPrediction, $token, $myRows) {
        $browser->post('feedback-save.php', ['prediction_id' => $feedbackPrediction, 'csrf_token' => $token, 'rating' => 3,
                                             'comment' => str_repeat('a', FEEDBACK_COMMENT_MAX + 1)]);
        same([], $myRows(), 'saved rows');
    });

    check('feedback on a prediction that does not exist is refused', function () use ($browser, $token) {
        $r = $browser->post('feedback-save.php', ['prediction_id' => 99999999, 'csrf_token' => $token, 'rating' => 3, 'comment' => '']);
        same(400, $r['status'], 'status');
    });

    check('valid feedback is saved and confirmed', function () use ($browser, $feedbackPrediction, $token, $myRows) {
        $r = $browser->post('feedback-save.php', ['prediction_id' => $feedbackPrediction, 'csrf_token' => $token, 'rating' => 4, 'comment' => 'Test run comment']);
        same(303, $r['status'], 'status');
        same([['feedback_rating' => 4, 'comments' => 'Test run comment']], array_map(fn($row) => ['feedback_rating' => (int)$row['feedback_rating'], 'comments' => $row['comments']], $myRows()), 'saved row');
        $page = $browser->get("research-prediction.php?id=$feedbackPrediction");
        contains($page['body'], 'Feedback saved.', 'confirmation');
        no_php_errors($page['body'], 'prediction page after saving');
    });

    check('submitting again updates the same row instead of adding one', function () use ($browser, $feedbackPrediction, $token, $myRows) {
        $browser->post('feedback-save.php', ['prediction_id' => $feedbackPrediction, 'csrf_token' => $token, 'rating' => 2, 'comment' => '']);
        $rows = $myRows();
        same(1, count($rows), 'rows for this researcher and prediction');
        same(2, (int)$rows[0]['feedback_rating'], 'rating');
        same(null, $rows[0]['comments'], 'empty comment stored as NULL');
        contains($browser->get("research-prediction.php?id=$feedbackPrediction")['body'], 'Feedback updated.', 'confirmation');
    });

    check("a researcher's feedback doesn't count as the oncologist's review", function () use ($pdo, $feedbackPrediction, $reviewedBefore) {
        same($reviewedBefore, (int)$pdo->query('SELECT reviewed FROM (' . prediction_sql() . " WHERE p.prediction_id = $feedbackPrediction) pv")->fetchColumn(), 'reviewed flag');
    });

    check('the saved feedback shows on My feedback', function () use ($browser, $feedbackPrediction) {
        $r = $browser->get('my-feedback.php?rating=2');
        no_php_errors($r['body'], 'my-feedback.php');
        contains($r['body'], "research-prediction.php?id=$feedbackPrediction#feedback-form", 'edit link for the saved entry');
        contains($r['body'], 'rating-chip-2', 'rating chip');
    });

    check('saving and editing are both audited', function () use ($pdo, $auditStart, $ids) {
        $actions = $pdo->query("SELECT action FROM audit_logs WHERE log_id > $auditStart AND user_id = {$ids['researcher']}")->fetchAll(PDO::FETCH_COLUMN);
        ok(in_array('submit_feedback', $actions, true), 'no submit_feedback audit row');
        ok(in_array('edit_feedback', $actions, true), 'no edit_feedback audit row');
    });
} finally {
    // Put the database back as it was
    $pdo->exec("DELETE FROM feedback WHERE prediction_id = $feedbackPrediction AND user_id = {$ids['researcher']}");
}

// ===========================================================================
// 8. Oncologist workflow and consent
// ===========================================================================
section('8. Oncologist workflow and consent');

if (!table_exists($pdo, 'clinician_assessments') || !table_exists($pdo, 'oncologist_reports') || !table_exists($pdo, 'patient_consents')) {
    echo "  (skipped: run database/migrations/001_appointments_and_ai_consent.sql and 002_assessments_and_reports.sql\n";
    echo "   to create clinician_assessments, oncologist_reports and patient_consents)\n";
} else {
    // A prediction of the newest model with no report yet, for a patient with a diagnosis
    $stmt = $pdo->prepare("SELECT pv.prediction_id, pv.patient_id, pv.doctor_id, pv.top_type_id, pv.model_used
                           FROM (" . prediction_sql() . ") pv
                           WHERE pv.status = 'pending' AND pv.dx_type_id IS NOT NULL AND pv.assessment_id IS NULL AND pv.model_used = ?
                           ORDER BY pv.prediction_id LIMIT 1");
    $stmt->execute([$latestModel]);
    $wf = $stmt->fetch();
    $wfId = (int)$wf['prediction_id'];
    $wfPatient = (int)$wf['patient_id'];
    // the doctor's call: deliberately a different type from the model's, so they disagree
    $doctorCall = (int)$pdo->query('SELECT cancer_type_id FROM cancer_types WHERE cancer_type_id <> ' . (int)$wf['top_type_id'] . ' ORDER BY cancer_type_id LIMIT 1')->fetchColumn();
    $consentStart = (int)$pdo->query('SELECT COALESCE(MAX(consent_id), 0) FROM patient_consents')->fetchColumn();
    $assessmentId = $reportId = 0;
    $pipelineOf = function (Browser $b) use ($latestModel): array {
        $models = chart_data($b->get('researcher-dashboard.php')['body'], 'dashboard')['chart-pipeline']['models'];
        foreach ($models as $m) {
            if ($m['model'] === $latestModel) {
                return $m;
            }
        }
        return [];
    };
    $before = $pipelineOf($browser);
    $dashBefore = $browser->get('researcher-dashboard.php')['body'];
    $allBefore = $count('SELECT COUNT(*) FROM (' . prediction_sql() . ') pv');
    $patientPredictions = $count('SELECT COUNT(*) FROM predictions WHERE patient_id = ?', [$wfPatient]);
    $comparedBefore = (float)(tile_value($browser->get('model-performance.php?version=' . urlencode($latestModel))['body'], 'Predictions compared') ?? 0);

    try {
        check("the doctor's initial assessment shows next to the model's call", function () use ($pdo, $browser, $wf, $wfId, $wfPatient, $doctorCall, &$assessmentId, $latestModel, $comparedBefore) {
            $pdo->prepare('INSERT INTO clinician_assessments (patient_id, user_id, cancer_type_id, assessment_reasoning, supporting_findings)
                           VALUES (?, ?, ?, ?, ?)')
                ->execute([$wfPatient, $wf['doctor_id'], $doctorCall, 'TEST reasoning: histology pattern', 'TEST findings']);
            $assessmentId = (int)$pdo->lastInsertId();

            $page = $browser->get("research-prediction.php?id=$wfId")['body'];
            no_php_errors($page, 'prediction page with an assessment');
            contains($page, 'TEST reasoning: histology pattern', 'reasoning on the prediction page');
            contains($page, 'TEST findings', 'supporting findings on the prediction page');
            $probs = chart_data($page, 'prediction page')['chart-probabilities'];
            same($pdo->query("SELECT cancer_name FROM cancer_types WHERE cancer_type_id = $doctorCall")->fetchColumn(), $probs['doctor'], "doctor's call in the chart data");

            contains($browser->get('research-predictions.php?tab=disagree')['body'], "research-prediction.php?id=$wfId#feedback-form", '"Doctor and model disagree" tab lists it');
            $patient = $browser->get("research-patient.php?id=$wfPatient")['body'];
            contains($patient, 'TEST reasoning: histology pattern', 'reasoning on the patient record');
            $events = chart_data($patient, 'patient page')['chart-patient-timeline']['events'];
            ok(in_array('assessment', array_column($events, 'type'), true), 'no assessment on the journey');
            $compared = tile_value($browser->get('model-performance.php?version=' . urlencode($latestModel))['body'], 'Predictions compared');
            same($comparedBefore + 1, (float)$compared, 'doctor vs model: predictions compared');
        });

        check('a report draft moves the prediction to "Report draft" but its text stays private', function () use ($pdo, $browser, $wf, $wfId, $wfPatient, &$assessmentId, &$reportId, $pipelineOf, $before) {
            $pdo->prepare("INSERT INTO oncologist_reports (user_id, patient_id, assessment_id, prediction_id, report_title, report_summary, report_status)
                           VALUES (?, ?, ?, ?, 'TEST report title', 'TEST draft text', 'draft')")
                ->execute([$wf['doctor_id'], $wfPatient, $assessmentId, $wfId]);
            $reportId = (int)$pdo->lastInsertId();

            $page = $browser->get("research-prediction.php?id=$wfId")['body'];
            no_php_errors($page, 'prediction page with a draft');
            contains($page, 'status-report_draft', 'draft chip');
            ok(!str_contains($page, 'TEST draft text'), 'the draft text is shown to researchers');
            $patient = $browser->get("research-patient.php?id=$wfPatient")['body'];
            contains($patient, '1 report draft in progress', 'draft counted on the patient record');
            ok(!str_contains($patient, 'TEST draft text'), 'the draft text is shown on the patient record');
            same(($before['draft'] ?? 0) + 1, $pipelineOf($browser)['draft'] ?? null, 'Prediction timeline: drafts');
        });

        check('releasing the report shows it to researchers and counts as released', function () use ($pdo, $browser, $wfId, $wfPatient, &$reportId, $pipelineOf, $before) {
            $pdo->exec("UPDATE oncologist_reports SET report_status = 'released', report_summary = 'TEST released text', released_at = NOW() WHERE report_id = $reportId");

            $page = $browser->get("research-prediction.php?id=$wfId")['body'];
            contains($page, 'TEST released text', 'released report on the prediction page');
            contains($page, 'status-released', 'released chip');
            contains($browser->get("research-patient.php?id=$wfPatient")['body'], 'TEST released text', 'released report on the patient record');
            contains($browser->get('research-predictions.php?tab=reviewed')['body'], "research-prediction.php?id=$wfId#feedback-form", '"Report released" tab lists it');
            $now = $pipelineOf($browser);
            same(($before['released'] ?? 0) + 1, $now['released'] ?? null, 'Prediction timeline: released');
            same($before['draft'] ?? 0, $now['draft'] ?? null, 'Prediction timeline: drafts back to before');
        });

        // Consent. A fresh browser session each time is not needed: every page reads consent per request.
        $token = hidden_input($browser->get("research-prediction.php?id=$wfId")['body'], 'csrf_token');

        check('a patient who says no to research use disappears from every researcher page', function () use ($pdo, $browser, $wfId, $wfPatient, $token, $allBefore, $patientPredictions, $dashBefore) {
            $pdo->prepare("INSERT INTO patient_consents (patient_id, consent_type, consent_status) VALUES (?, 'research', 'denied')")->execute([$wfPatient]);

            same(404, $browser->get("research-patient.php?id=$wfPatient")['status'], 'patient record');
            same(404, $browser->get("research-prediction.php?id=$wfId")['status'], 'prediction page');
            $all = $browser->get('research-predictions.php?tab=all')['body'];
            contains($all, 'of ' . number_format($allBefore - $patientPredictions) . ' predictions', 'predictions list total');
            $dash = $browser->get('researcher-dashboard.php')['body'];
            same(tile_value($dashBefore, 'Patients') - 1, tile_value($dash, 'Patients'), 'dashboard Patients tile');
            ok(!str_contains($browser->get('researcher-dashboard.php?q=' . $wfPatient)['body'], "research-patient.php?id=$wfPatient\""), 'still in the patients table');
            $r = $browser->post('feedback-save.php', ['prediction_id' => $wfId, 'csrf_token' => $token, 'rating' => 3, 'comment' => '']);
            same(400, $r['status'], 'feedback on a hidden prediction');
        });

        check('the newest consent wins: saying yes again brings the patient back', function () use ($pdo, $browser, $wfPatient) {
            $pdo->prepare("INSERT INTO patient_consents (patient_id, consent_type, consent_status) VALUES (?, 'research', 'granted')")->execute([$wfPatient]);
            same(200, $browser->get("research-patient.php?id=$wfPatient")['status'], 'patient record');
        });

        check("withdrawing AI consent hides the patient's predictions but not their record", function () use ($pdo, $browser, $wfId, $wfPatient) {
            $pdo->prepare("INSERT INTO patient_consents (patient_id, consent_type, consent_status) VALUES (?, 'ai_processing', 'denied')")->execute([$wfPatient]);
            $patient = $browser->get("research-patient.php?id=$wfPatient");
            same(200, $patient['status'], 'patient record');
            contains($patient['body'], 'No predictions yet.', 'predictions table on the patient record');
            same(404, $browser->get("research-prediction.php?id=$wfId")['status'], 'prediction page');
        });
    } finally {
        // Put the database back as it was
        $pdo->exec("DELETE FROM patient_consents WHERE consent_id > $consentStart AND patient_id = $wfPatient");
        if ($reportId) {
            $pdo->exec("DELETE FROM oncologist_reports WHERE report_id = $reportId");
        }
        if ($assessmentId) {
            $pdo->exec("DELETE FROM clinician_assessments WHERE assessment_id = $assessmentId");
        }
    }
}



// ===========================================================================
// 9. Oncologist feedback form
// ===========================================================================
section('9. Oncologist feedback form');

$doctorId = (int)$pdo->query("SELECT u.user_id FROM users u WHERE u.email = " . $pdo->quote($oncologistEmail))->fetchColumn();
// a prediction this doctor ran (visible to researchers) and one by another doctor for a patient not assigned to them
$stmt = $pdo->prepare('SELECT pv.prediction_id, pv.patient_id FROM (' . prediction_sql() . ') pv WHERE pv.doctor_id = ? ORDER BY pv.prediction_id LIMIT 1');
$stmt->execute([$doctorId]);
[$ownPrediction, $ownPatient] = array_map('intval', $stmt->fetch(PDO::FETCH_NUM));
$assignedSql = table_exists($pdo, 'oncologist_patients')
    ? ' AND NOT EXISTS (SELECT 1 FROM oncologist_patients op WHERE op.patient_id = p.patient_id AND op.user_id = ' . $doctorId . ')' : '';
$otherPrediction = (int)$pdo->query("SELECT p.prediction_id FROM predictions p WHERE p.user_id <> $doctorId$assignedSql ORDER BY p.prediction_id LIMIT 1")->fetchColumn();
$otherPatient = (int)$pdo->query("SELECT patient_id FROM predictions WHERE prediction_id = $otherPrediction")->fetchColumn();
$researcherId = $ids['researcher'];
$assignedRow = false;

$doctor = new Browser($base);
$doctor->login($oncologistEmail, 'oncologist');
$doctorRow = fn() => $pdo->query("SELECT feedback_rating, comments FROM feedback WHERE prediction_id = $ownPrediction AND user_id = $doctorId")->fetchAll();
$ratingsBefore = (int)$pdo->query("SELECT COUNT(*) FROM feedback WHERE user_id = $doctorId")->fetchColumn();

try {
    check("the oncologist's feedback page loads with the shared form, and hides researchers' feedback", function () use ($pdo, $doctor, $ownPrediction, $researcherId) {
        $pdo->prepare("INSERT INTO feedback (prediction_id, user_id, feedback_rating, comments) VALUES (?, ?, 2, 'TEST researcher-only comment')")
            ->execute([$ownPrediction, $researcherId]);
        $r = $doctor->get("oncologist/prediction-feedback.php?id=$ownPrediction");
        same(200, $r['status'], 'status');
        no_php_errors($r['body'], 'oncologist feedback page');
        same('Feedback on the AI prediction', h1($r['body']), 'heading');
        contains($r['body'], 'action="feedback-save.php"', 'form posts to the oncologist handler');
        ok(hidden_input($r['body'], 'csrf_token') !== null, 'no CSRF token');
        ok(!str_contains($r['body'], 'TEST researcher-only comment'), "a researcher's feedback is shown to the oncologist");
        contains($r['body'], '../styles/app.css', 'shared styles from the oncologist folder');
    });

    check("another doctor's patient (not assigned) is not available, page or form", function () use ($doctor, $otherPrediction) {
        same(404, $doctor->get("oncologist/prediction-feedback.php?id=$otherPrediction")['status'], 'page');
        same(404, $doctor->get('oncologist/prediction-feedback.php?id=abc')['status'], 'malformed id');
        $token = hidden_input($doctor->get('oncologist/prediction-feedback.php?id=' . $GLOBALS['ownPrediction'])['body'], 'csrf_token');
        $r = $doctor->post('oncologist/feedback-save.php', ['prediction_id' => $otherPrediction, 'csrf_token' => $token, 'rating' => 4, 'comment' => '']);
        same(400, $r['status'], 'form handler');
    });

    check('researchers and signed-out users cannot use the oncologist form', function () use ($browser, $base, $ownPrediction) {
        ok(str_contains((string)$browser->get("oncologist/prediction-feedback.php?id=$ownPrediction")['location'], 'login.php'), 'researcher reached the oncologist page');
        $r = $browser->post('oncologist/feedback-save.php', ['prediction_id' => $ownPrediction, 'rating' => 4]);
        ok(str_contains((string)$r['location'], 'login.php'), 'researcher reached the oncologist handler');
        same(405, (new Browser($base))->get('oncologist/feedback-save.php')['status'], 'GET on the handler');
    });

    check('a forged token or a bad rating is not saved', function () use ($doctor, $ownPrediction, $doctorRow) {
        $doctor->post('oncologist/feedback-save.php', ['prediction_id' => $ownPrediction, 'csrf_token' => 'forged', 'rating' => 4, 'comment' => 'x']);
        contains($doctor->get("oncologist/prediction-feedback.php?id=$ownPrediction")['body'], 'Your session expired', 'message');
        $token = hidden_input($doctor->get("oncologist/prediction-feedback.php?id=$ownPrediction")['body'], 'csrf_token');
        $doctor->post('oncologist/feedback-save.php', ['prediction_id' => $ownPrediction, 'csrf_token' => $token, 'rating' => 0, 'comment' => 'kept']);
        contains($doctor->get("oncologist/prediction-feedback.php?id=$ownPrediction")['body'], 'Rate how useful the prediction was, from 1 to 5.', 'error message');
        same([], $doctorRow(), 'saved rows');
    });

    check('the doctor saves feedback, then updates the same entry', function () use ($doctor, $ownPrediction, $doctorRow) {
        $token = hidden_input($doctor->get("oncologist/prediction-feedback.php?id=$ownPrediction")['body'], 'csrf_token');
        $r = $doctor->post('oncologist/feedback-save.php', ['prediction_id' => $ownPrediction, 'csrf_token' => $token, 'rating' => 5, 'comment' => 'TEST doctor comment: agreed with my assessment']);
        same(303, $r['status'], 'status');
        contains($doctor->get("oncologist/prediction-feedback.php?id=$ownPrediction")['body'], 'the research team will see it', 'confirmation');
        $doctor->post('oncologist/feedback-save.php', ['prediction_id' => $ownPrediction, 'csrf_token' => $token, 'rating' => 4, 'comment' => 'TEST doctor comment: agreed with my assessment']);
        $rows = $doctorRow();
        same(1, count($rows), 'rows for this doctor and prediction');
        same(4, (int)$rows[0]['feedback_rating'], 'rating after the update');
    });

    check("researchers see the doctor's feedback: comparison page, dashboard and doctor detail", function () use ($browser, $ownPrediction, $doctorId, $ratingsBefore) {
        $page = $browser->get("research-prediction.php?id=$ownPrediction")['body'];
        no_php_errors($page, 'comparison page with doctor feedback');
        $oncologists = substr($page, strpos($page, 'From oncologists'), max(0, strpos($page, 'From researchers') - strpos($page, 'From oncologists')));
        contains($oncologists, 'TEST doctor comment: agreed with my assessment', 'doctor comment under "From oncologists"');
        contains($oncologists, 'ran this prediction', 'marked as the doctor who ran it');
        contains(substr($page, strpos($page, 'From researchers')), 'TEST researcher-only comment', 'researcher comment under "From researchers"');
        contains($browser->get('researcher-dashboard.php')['body'], "research-prediction.php?id=$ownPrediction\">Compare", 'listed in recent oncologist feedback');
        $ratings = chart_data($browser->get("research-doctor.php?id=$doctorId")['body'], 'doctor detail')['chart-doctor-ratings']['ratings'];
        same($ratingsBefore + 1, array_sum(array_column($ratings, 'count')), "doctor's ratings chart");
    });

    if (table_exists($pdo, 'oncologist_patients')) {
        check('a doctor can give feedback on predictions for a patient assigned to them', function () use ($pdo, $doctor, $doctorId, $otherPrediction, $otherPatient, &$assignedRow) {
            $pdo->prepare("INSERT INTO oncologist_patients (user_id, patient_id, assignment_status) VALUES (?, ?, 'active')")->execute([$doctorId, $otherPatient]);
            $assignedRow = true;
            same(200, $doctor->get("oncologist/prediction-feedback.php?id=$otherPrediction")['status'], 'assigned patient');
        });
    }
} finally {
    $pdo->exec("DELETE FROM feedback WHERE prediction_id = $ownPrediction AND user_id IN ($doctorId, $researcherId)");
    if ($assignedRow) {
        $pdo->exec("DELETE FROM oncologist_patients WHERE user_id = $doctorId AND patient_id = $otherPatient");
    }
}

// ===========================================================================
summary:
// Remove the audit rows written by this run (by the two test accounts only)
$testUsers = $pdo->prepare('SELECT user_id FROM users WHERE email IN (?, ?)');
$testUsers->execute([RESEARCHER_EMAIL, $oncologistEmail ?? '']);
$testUserIds = implode(',', array_map('intval', $testUsers->fetchAll(PDO::FETCH_COLUMN))) ?: '0';
$pdo->exec("DELETE FROM audit_logs WHERE log_id > $runAuditStart AND user_id IN ($testUserIds)");

echo "\n" . str_repeat('-', 60) . "\n";
printf("%d passed, %d failed\n", $results['pass'], $results['fail']);
if ($results['fail']) {
    echo "\nFailures:\n  - " . implode("\n  - ", $results['failures']) . "\n";
}
exit($results['fail'] ? 1 : 0);
