<?php
/**
 * UniPrint automated test suite (unit + end-to-end API tests).
 *
 *   C:\xampp\php\php.exe tests\run.php
 *
 * What it does:
 *   1. creates a separate database "uniprint_test" (your demo data is never touched)
 *   2. starts a temporary API server on http://localhost:8099
 *   3. runs unit tests (pricing, page ranges, PDF page counting, JWT)
 *   4. runs end-to-end tests through the real HTTP API: register, login, lockout, upload,
 *      quote, create job, queue, staff status changes, ERP stock, QR/PIN claim, GCash
 *      (simulated), refunds, role checks, admin analytics/ERP/CRM, feedback, webhooks.
 * Requires MySQL to be running.
 */
declare(strict_types=1);

const TEST_DB = 'uniprint_test';
const PORT = 8099;
const BASE = 'http://localhost:' . PORT;

putenv('UNIPRINT_DB_NAME=' . TEST_DB);
putenv('UNIPRINT_APP_URL=' . BASE);
require dirname(__DIR__) . '/src/bootstrap.php';

use UniPrint\Core\ApiException;
use UniPrint\Core\Jwt;
use UniPrint\Services\PdfInspector;
use UniPrint\Services\Pricing;
use UniPrint\Support\SamplePdf;

$php = PHP_BINARY;
$root = dirname(__DIR__);
$passed = 0;
$failed = 0;
$failures = [];

function check(string $name, bool $ok, string $detail = ''): void
{
    global $passed, $failed, $failures;
    if ($ok) {
        $passed++;
        echo "  \033[32m✔\033[0m $name\n";
    } else {
        $failed++;
        $failures[] = "$name $detail";
        echo "  \033[31m✘ $name\033[0m $detail\n";
    }
}

function section(string $title): void
{
    echo "\n\033[1m$title\033[0m\n";
}

/** Calls the API. Returns [status, json]. */
function api(string $method, string $path, ?array $json = null, ?string $token = null, ?array $multipart = null): array
{
    $ch = curl_init(BASE . $path);
    $headers = ['Accept: application/json'];
    if ($token) {
        $headers[] = "Authorization: Bearer $token";
    }
    if ($json !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json));
    }
    if ($multipart !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart);
    }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 30]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$status, json_decode((string) $body, true), (string) $body];
}

function login(string $email, string $password = 'UniPrint@2026'): string
{
    [, $res] = api('POST', '/api/auth/login', ['email' => $email, 'password' => $password]);
    return $res['token'] ?? '';
}

function pdfUpload(string $token, int $pages, array $color = []): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'upt') . '.pdf';
    file_put_contents($tmp, SamplePdf::make($pages, $color));
    $res = api('POST', '/api/files', null, $token, ['file' => new CURLFile($tmp, 'application/pdf', "test-$pages.pdf")]);
    @unlink($tmp);
    return $res;
}

// ===========================================================================
section('Setup');
$env = ['UNIPRINT_DB_NAME' => TEST_DB, 'UNIPRINT_APP_URL' => BASE] + getenv();
$install = proc_open([$php, "$root/database/install.php", '--no-demo'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
$installOut = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
$code = proc_close($install);
check('test database installed', $code === 0, trim($installOut));
if ($code !== 0) {
    exit(1);
}
$devNull = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$server = proc_open([$php, '-S', 'localhost:' . PORT, '-t', $root, "$root/router.php"], [1 => ['file', $devNull, 'w'], 2 => ['file', $devNull, 'w']], $sp, $root, $env);
register_shutdown_function(function () use ($server) {
    $status = proc_get_status($server);
    if ($status['running']) {
        if (PHP_OS_FAMILY === 'Windows') {
            exec('taskkill /F /T /PID ' . $status['pid'] . ' >NUL 2>&1');
        } else {
            proc_terminate($server);
        }
    }
});
$up = false;
for ($i = 0; $i < 40 && !$up; $i++) {
    usleep(150000);
    [$s] = api('GET', '/api/health');
    $up = $s === 200;
}
check('test API server started on ' . BASE, $up);
if (!$up) {
    exit(1);
}

// ===========================================================================
section('Unit: pricing & page ranges');
$rates = ['A4' => ['bw' => 2.0, 'color' => 8.0], 'Letter' => ['bw' => 2.0, 'color' => 8.0], 'Legal' => ['bw' => 3.0, 'color' => 10.0]];
$fees = ['staple' => 2.0, 'spiral' => 35.0, 'rush' => 15.0, 'bulk_min_sides' => 100, 'bulk_discount_pct' => 10.0];
check('"1-3, 5" parses to [1,2,3,5]', Pricing::parsePageRange('1-3, 5', 10) === [1, 2, 3, 5]);
check('empty range means all pages', Pricing::parsePageRange('', 4) === [1, 2, 3, 4]);
foreach (['0-2', '5-3', 'abc', '1-11'] as $bad) {
    $threw = false;
    try {
        Pricing::parsePageRange($bad, 10);
    } catch (ApiException $e) {
        $threw = $e->status === 422 && isset($e->fields['page_range']);
    }
    check("invalid range \"$bad\" -> 422", $threw);
}
$q = Pricing::quote(['page_count' => 10, 'color_mode' => 'bw', 'copies' => 1], $rates, $fees);
check('10 B&W pages = ₱20.00', $q['amount'] === 20.0, json_encode($q['amount']));
$q = Pricing::quote(['page_count' => 30, 'color_mode' => 'auto', 'detected_color_pages' => [2, 9, 17], 'copies' => 1], $rates, $fees);
check('ColorSense: 30 pages with 3 color = 27×2 + 3×8 = ₱78', $q['amount'] === 78.0, json_encode($q['amount']));
check('ColorSense savings vs all-color = ₱162', $q['colorsense_savings'] === 162.0, json_encode($q['colorsense_savings']));
$q = Pricing::quote(['page_count' => 9, 'color_mode' => 'bw', 'duplex' => true, 'copies' => 2], $rates, $fees);
check('duplex: 9 pages × 2 copies = 18 sides on 10 sheets', $q['total_sides'] === 18 && $q['total_sheets'] === 10);
$q = Pricing::quote(['page_count' => 100, 'color_mode' => 'bw', 'rush' => true, 'binding' => 'spiral'], $rates, $fees);
check('bulk 10% off + spiral + rush = 200-20+35+15 = ₱230', $q['amount'] === 230.0, json_encode($q['amount']));
$q = Pricing::quote(['page_count' => 5, 'color_mode' => 'color', 'paper_size' => 'Legal'], $rates, $fees);
check('Legal color 5 pages = ₱50', $q['amount'] === 50.0);

section('Unit: PDF page counting & JWT');
$tmp = tempnam(sys_get_temp_dir(), 'pdf');
file_put_contents($tmp, SamplePdf::make(7, [2]));
check('server counts 7 pages in generated PDF', PdfInspector::countPages($tmp) === 7);
check('PDF signature detected', PdfInspector::isPdf($tmp));
file_put_contents($tmp, 'not a pdf');
check('non-PDF rejected by signature check', !PdfInspector::isPdf($tmp));
@unlink($tmp);
$token = Jwt::encode(['sub' => 9, 'role' => 'student']);
check('JWT round-trip keeps claims', Jwt::decode($token)['sub'] === 9);
[$h, $p, $s] = explode('.', $token);
$forged = $h . '.' . rtrim(strtr(base64_encode(json_encode(['sub' => 9, 'role' => 'admin', 'exp' => time() + 999])), '+/', '-_'), '=') . '.' . $s;
$rejected = false;
try {
    Jwt::decode($forged);
} catch (ApiException $e) {
    $rejected = $e->status === 401;
}
check('JWT with edited payload (role=admin) is rejected', $rejected);
$expired = false;
try {
    Jwt::decode(Jwt::encode(['sub' => 1, 'role' => 'student'], -10));
} catch (ApiException $e) {
    $expired = $e->status === 401;
}
check('expired JWT is rejected', $expired);

// ===========================================================================
section('API: public endpoints');
[$s, $r] = api('GET', '/api/health');
check('GET /api/health -> 200 ok', $s === 200 && $r['status'] === 'ok');
[$s, $r] = api('GET', '/api/stations');
check('GET /api/stations -> 3 stations', $s === 200 && count($r['stations']) === 3);
$lib = $r['stations'][0]['id'];
$eng = $r['stations'][1]['id'];
$sas = $r['stations'][2]['id'];
[$s, $r] = api('GET', '/api/pricing');
check('GET /api/pricing -> rates', $s === 200 && $r['rates']['A4']['bw'] == 2);
[$s, $r] = api('POST', '/api/quotes', ['page_count' => 12, 'color_mode' => 'bw']);
check('POST /api/quotes -> ₱24', $s === 200 && $r['quote']['amount'] == 24);
[$s, $r] = api('GET', '/api/nope');
check('unknown endpoint -> 404 JSON error', $s === 404 && isset($r['error']['code']));
[$s, $r] = api('DELETE', '/api/stations');
check('wrong method -> 405', $s === 405);
[$s, , $raw] = api('POST', '/api/auth/login', null, null, null);
check('login with empty body -> 422', $s === 422);

section('API: authentication');
$email = 'tester' . mt_rand(1000, 9999) . '@uniprint.local';
[$s, $r] = api('POST', '/api/auth/register', ['name' => 'Test Student', 'email' => $email, 'password' => 'secret123', 'department' => 'Computer Science']);
check('POST /api/auth/register -> 201 + token', $s === 201 && !empty($r['token']));
$student = $r['token'] ?? '';
[$s, $r] = api('POST', '/api/auth/register', ['name' => 'Again', 'email' => $email, 'password' => 'secret123']);
check('duplicate email -> 409', $s === 409);
[$s, $r] = api('POST', '/api/auth/register', ['name' => 'X', 'email' => 'bad', 'password' => '123']);
check('invalid register -> 422 with field errors', $s === 422 && isset($r['error']['fields']['email'], $r['error']['fields']['password'], $r['error']['fields']['name']));
[$s, $r] = api('GET', '/api/auth/me', null, $student);
check('GET /api/auth/me with token -> 200', $s === 200 && $r['user']['email'] === $email);
[$s] = api('GET', '/api/auth/me');
check('GET /api/auth/me without token -> 401', $s === 401);
[$s] = api('GET', '/api/auth/me', null, 'abc.def.ghi');
check('garbage token -> 401', $s === 401);
$lockEmail = 'lock' . mt_rand(100, 999) . '@uniprint.local';
api('POST', '/api/auth/register', ['name' => 'Lock Test', 'email' => $lockEmail, 'password' => 'secret123']);
$codes = [];
for ($i = 0; $i < 6; $i++) {
    [$codes[]] = api('POST', '/api/auth/login', ['email' => $lockEmail, 'password' => 'wrong-pass']);
}
check('5 wrong passwords -> 401s, 6th -> 429 lockout', $codes[4] === 401 && $codes[5] === 429, json_encode($codes));
[$s] = api('POST', '/api/auth/login', ['email' => $lockEmail, 'password' => 'secret123']);
check('locked account stays locked even with right password', $s === 429);
[$s, $r] = api('POST', '/api/auth/google', ['credential' => 'x']);
check('Google sign-in without client id -> 503 not configured', $s === 503);

$staffLib = login('staff.lib@uniprint.local');
$staffEng = login('staff.eng@uniprint.local');
$admin = login('admin@uniprint.local');
check('staff and admin can log in', $staffLib !== '' && $staffEng !== '' && $admin !== '');

section('API: file upload');
[$s, $r] = pdfUpload($student, 6, [2, 5]);
check('POST /api/files (6-page PDF) -> 201, server counts 6', $s === 201 && $r['file']['page_count'] === 6 && $r['file']['page_count_source'] === 'server', json_encode($r));
$fileId = $r['file']['id'] ?? 0;
$tmp = tempnam(sys_get_temp_dir(), 'bad') . '.pdf';
file_put_contents($tmp, '<?php echo "hacked"; ?>');
[$s, $r] = api('POST', '/api/files', null, $student, ['file' => new CURLFile($tmp, 'application/pdf', 'evil.pdf')]);
check('fake PDF (really PHP code) rejected -> 422', $s === 422);
@unlink($tmp);
[$s] = api('POST', '/api/files', null, $student, []);
check('upload without file -> 422', $s === 422);
[$s] = pdfUpload('', 2);
check('upload without token -> 401', $s === 401);
[$s] = pdfUpload($staffLib, 2);
check('staff cannot upload as student -> 403', $s === 403);

section('API: print jobs — cash flow');
[$s, $r] = api('POST', '/api/jobs', [
    'file_id' => $fileId, 'station_id' => $lib, 'color_mode' => 'auto', 'detected_color_pages' => [2, 5],
    'copies' => 2, 'duplex' => true, 'payment_method' => 'cash', 'page_range' => '1-6',
], $student);
check('POST /api/jobs (cash) -> 201 queued', $s === 201 && $r['job']['status'] === 'queued', json_encode($r));
$job = $r['job'] ?? [];
$ref = $job['ref'] ?? '';
check('server price: (4×2 + 2×8)×2 = ₱48', ($job['amount'] ?? 0) == 48, json_encode($job['amount'] ?? null));
check('student sees pickup PIN', isset($job['pickup_pin']) && strlen($job['pickup_pin']) === 4);
[$s, $r] = api('GET', "/api/jobs/$ref", null, $student);
check('GET /api/jobs/{ref} -> queue position 1 + timeline', $s === 200 && $r['job']['queue']['position'] === 1 && count($r['job']['timeline']) >= 2);
[$s] = api('POST', '/api/jobs', ['file_id' => $fileId, 'station_id' => $sas, 'color_mode' => 'color', 'payment_method' => 'cash'], $student);
check('color job at B&W-only station -> 422', $s === 422);
[$s, $r] = api('POST', '/api/jobs', ['file_id' => 999999, 'station_id' => $lib, 'payment_method' => 'cash'], $student);
check('job with someone else\'s / missing file -> 422', $s === 422);
[$s, $r] = api('POST', '/api/jobs', ['file_id' => $fileId, 'station_id' => $lib, 'payment_method' => 'gcash', 'page_range' => '1'], $student);
check('GCash under ₱20 -> 422', $s === 422 && isset($r['error']['fields']['payment_method']));
[$s, $r] = api('GET', '/api/jobs?scope=active', null, $student);
check('GET /api/jobs?scope=active lists the job', $s === 200 && in_array($ref, array_column($r['jobs'], 'ref'), true));

section('API: staff console + ERP stock');
[$s] = api('GET', '/api/staff/queue', null, $student);
check('student on staff endpoint -> 403', $s === 403);
[$s, $r] = api('GET', '/api/staff/queue', null, $staffLib);
check('GET /api/staff/queue shows the job in "queued"', $s === 200 && in_array($ref, array_column($r['columns']['queued'], 'ref'), true));
$paperBefore = array_values(array_filter($r['inventory'], fn ($i) => $i['sku'] === 'LIB-PPR-A4'))[0]['quantity'] ?? null;
[$s] = api('PATCH', "/api/staff/jobs/$ref/status", ['status' => 'printing'], $staffEng);
check('staff of another station -> 403', $s === 403);
[$s, $r] = api('PATCH', "/api/staff/jobs/$ref/status", ['status' => 'ready'], $staffLib);
check('skipping a step (queued -> ready) -> 409', $s === 409);
[$s, $r] = api('PATCH', "/api/staff/jobs/$ref/status", ['status' => 'printing'], $staffLib);
check('queued -> printing -> 200', $s === 200 && $r['job']['status'] === 'printing');
[, $r] = api('GET', '/api/staff/queue', null, $staffLib);
$paperAfter = array_values(array_filter($r['inventory'], fn ($i) => $i['sku'] === 'LIB-PPR-A4'))[0]['quantity'] ?? null;
check('ERP: A4 paper reduced by 6 sheets (duplex 3 × 2 copies)', $paperBefore - $paperAfter === 6, "$paperBefore -> $paperAfter");
[$s] = api('POST', "/api/jobs/$ref/cancel", null, $student);
check('student cannot cancel while printing -> 409', $s === 409);
[$s] = api('GET', "/api/staff/jobs/$ref/file", null, $staffLib);
check('staff can download the file -> 200', $s === 200);
[$s, $r] = api('PATCH', "/api/staff/jobs/$ref/status", ['status' => 'ready'], $staffLib);
check('printing -> ready -> 200', $s === 200 && $r['job']['status'] === 'ready');
[$s, $r] = api('GET', '/api/notifications', null, $student);
check('student got a "Ready for pickup" notification', $s === 200 && str_contains($r['items'][0]['title'] ?? '', 'Ready for pickup'));
$notifId = $r['items'][0]['id'] ?? 0;
[$s] = api('PATCH', "/api/notifications/$notifId/read", null, $student);
check('PATCH /api/notifications/{id}/read -> 200', $s === 200);

section('API: pickup (PIN / QR) + cash payment');
[, $r] = api('GET', "/api/jobs/$ref", null, $student);
$pin = $r['job']['pickup_pin'];
[$s] = api('POST', '/api/staff/scan', ['ref' => $ref, 'pin' => $pin === '0000' ? '1111' : '0000'], $staffLib);
check('wrong PIN -> 422', $s === 422);
[$s] = api('POST', '/api/staff/scan', ['code' => "UNIPRINT:$ref:0000000000000000"], $staffLib);
check('forged QR token -> 422', $s === 422);
[$s, $r] = api('POST', '/api/staff/scan', ['ref' => $ref, 'pin' => $pin], $staffLib);
check('scan with PIN -> shows ₱48 to collect', $s === 200 && $r['job']['amount_to_collect'] == 48 && $r['job']['can_claim'] === true);
[$s, $r] = api('POST', '/api/staff/claim', ['ref' => $ref, 'pin' => $pin], $staffLib);
check('claim -> claimed + paid', $s === 200 && $r['job']['status'] === 'claimed' && $r['job']['payment']['status'] === 'paid');
[$s] = api('POST', '/api/staff/claim', ['ref' => $ref, 'pin' => $pin], $staffLib);
check('claiming twice -> 409', $s === 409);

section('API: GCash (simulated driver) + refund');
[, $r] = pdfUpload($student, 15);
$f2 = $r['file']['id'];
[$s, $r] = api('POST', '/api/jobs', ['file_id' => $f2, 'station_id' => $lib, 'payment_method' => 'gcash', 'rush' => true], $student);
check('GCash job -> 201 pending_payment + checkout URL', $s === 201 && $r['job']['status'] === 'pending_payment' && str_contains((string) ($r['next']['checkout_url'] ?? ''), '/app/pay.html'));
$gref = $r['job']['ref'] ?? '';
[$s, $r] = api('POST', "/api/jobs/$gref/simulate-payment", ['action' => 'fail'], $student);
check('declined payment keeps job pending', $s === 200 && $r['paid'] === false && $r['job']['status'] === 'pending_payment');
[$s, $r] = api('POST', "/api/jobs/$gref/simulate-payment", ['action' => 'pay'], $student);
check('successful payment -> queued + paid', $s === 200 && $r['job']['status'] === 'queued' && $r['job']['payment']['status'] === 'paid');
[, $r] = api('GET', "/api/jobs/$gref", null, $student);
check('rush job jumps to position 1', $r['job']['queue']['position'] === 1);
[$s, $r] = api('POST', "/api/jobs/$gref/cancel", null, $student);
check('cancel paid GCash job -> refunded', $s === 200 && $r['job']['status'] === 'cancelled' && $r['job']['payment']['status'] === 'refunded');
[, $other] = api('POST', '/api/auth/register', ['name' => 'Other Student', 'email' => 'other' . mt_rand(1000, 9999) . '@uniprint.local', 'password' => 'secret123']);
[$s] = api('GET', "/api/jobs/$gref", null, $other['token']);
check('another student cannot see your job -> 404', $s === 404);
[$s, $r] = api('POST', "/api/jobs/$ref/reprint", [], $student);
check('POST /api/jobs/{ref}/reprint -> 201 new job', $s === 201 && $r['job']['ref'] !== $ref);

section('API: feedback + admin (analytics, ERP, CRM)');
[$s, $r] = api('POST', '/api/feedback', ['subject' => 'Great service', 'message' => 'Fast and easy pickup!', 'rating' => 5, 'job_ref' => $ref], $student);
check('POST /api/feedback -> 201 ticket', $s === 201 && $r['ticket']['status'] === 'open');
$ticketId = $r['ticket']['id'] ?? 0;
[$s] = api('GET', '/api/admin/analytics', null, $staffLib);
check('staff on admin endpoint -> 403', $s === 403);
[$s, $r] = api('GET', '/api/admin/analytics', null, $admin);
check('GET /api/admin/analytics -> KPIs + 14-day series', $s === 200 && count($r['revenue_by_day']) === 14 && $r['kpis']['revenue_today'] >= 48);
[$s, $r] = api('GET', '/api/admin/inventory', null, $admin);
check('GET /api/admin/inventory -> items + movements', $s === 200 && count($r['items']) > 0 && count($r['recent_movements']) > 0);
$itemId = $r['items'][0]['id'];
$qtyBefore = $r['items'][0]['quantity'];
[$s, $r] = api('POST', "/api/admin/inventory/$itemId/restock", ['quantity' => 500, 'note' => 'Test restock'], $admin);
check('restock +500 -> quantity increased', $s === 200 && (int) $r['item']['quantity'] === $qtyBefore + 500);
[$s, $r] = api('GET', '/api/admin/sales', null, $admin);
check('GET /api/admin/sales -> ledger has sale + refund', $s === 200 && $r['summary']['refunds'] < 0 && $r['summary']['gross'] > 0);
[$s, $r] = api('PUT', '/api/admin/pricing', ['rates' => ['A4' => ['bw' => 2.5]], 'fees' => ['rush' => 20]], $admin);
check('PUT /api/admin/pricing updates rates', $s === 200 && $r['rates']['A4']['bw'] == 2.5 && $r['fees']['rush'] == 20);
[$s] = api('PUT', '/api/admin/pricing', ['rates' => ['A4' => ['bw' => -1]]], $admin);
check('negative price -> 422', $s === 422);
api('PUT', '/api/admin/pricing', ['rates' => ['A4' => ['bw' => 2]], 'fees' => ['rush' => 15]], $admin);
[$s, $r] = api('GET', '/api/admin/customers?search=Test', null, $admin);
check('GET /api/admin/customers?search= finds the student', $s === 200 && in_array($email, array_column($r['customers'], 'email'), true));
$custId = array_values(array_filter($r['customers'], fn ($c) => $c['email'] === $email))[0]['id'] ?? 0;
[$s, $r] = api('GET', "/api/admin/customers/$custId", null, $admin);
check('customer timeline has jobs and feedback', $s === 200 && in_array('feedback', array_column($r['timeline'], 'type'), true) && $r['totals']['jobs'] >= 2);
[$s, $r] = api('POST', "/api/admin/tickets/$ticketId/reply", ['reply' => 'Thank you!'], $admin);
check('admin replies to ticket -> replied', $s === 200 && $r['ticket']['status'] === 'replied');
[, $r] = api('GET', '/api/notifications', null, $student);
check('student notified of the reply', str_contains($r['items'][0]['title'] ?? '', 'replied'));
[$s, $r] = api('PATCH', '/api/staff/station', ['status' => 'out_of_paper', 'status_note' => 'Restocking'], $staffEng);
check('staff marks station out of paper', $s === 200 && $r['station']['status'] === 'out_of_paper');
[, $r] = pdfUpload($student, 2);
[$s] = api('POST', '/api/jobs', ['file_id' => $r['file']['id'], 'station_id' => $eng, 'payment_method' => 'cash'], $student);
check('cannot send a job to a station that is out of paper -> 409', $s === 409);
api('PATCH', '/api/staff/station', ['status' => 'open'], $staffEng);
[$s, $r] = api('GET', '/api/admin/logs', null, $admin);
check('GET /api/admin/logs shows logged requests', $s === 200 && count($r['requests']) > 10);
[$s, $r] = api('GET', '/api/me/stats', null, $student);
check('GET /api/me/stats -> eco stats', $s === 200 && $r['stats']['sheets_saved'] >= 6);

section('API: webhooks');
[$s] = api('POST', '/api/webhooks/paymongo', ['data' => ['attributes' => ['type' => 'checkout_session.payment.paid']]]);
check('webhook without valid signature -> 401', $s === 401);

section('External API: goQR.me (needs internet)');
[$s, $r] = api('GET', "/api/jobs/$ref/qr", null, $student);
if ($s === 200) {
    check('GET /api/jobs/{ref}/qr returns a PNG data URI', str_starts_with($r['qr'], 'data:image/png;base64,'));
} else {
    echo "  \033[33m! skipped: QR service unreachable (HTTP $s) — check your internet connection\033[0m\n";
}

// ===========================================================================
echo "\n" . str_repeat('─', 60) . "\n";
echo "\033[1mResult: \033[32m$passed passed\033[0m, " . ($failed ? "\033[31m$failed failed\033[0m" : '0 failed') . "\n";
if ($failures) {
    echo "Failed:\n - " . implode("\n - ", $failures) . "\n";
}
exit($failed ? 1 : 0);
