<?php
/**
 * End-to-end API tests. Run: php tests/run.php   (unit tests: vendor/bin/phpunit)
 * Uses a separate uniprint_test database and a test server on port 8099.
 */
declare(strict_types=1);

const TEST_DB = 'uniprint_test';
const PORT = 8099;
const BASE = 'http://localhost:' . PORT;

putenv('UNIPRINT_DB_NAME=' . TEST_DB);
putenv('UNIPRINT_APP_URL=' . BASE);
putenv('UNIPRINT_AUTH_REUSE_GRACE=0');   // so the refresh-token reuse test does not have to wait 30 s
require dirname(__DIR__) . '/src/bootstrap.php';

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

/**
 * Calls the API. Returns [status, json, raw body, response headers (lowercase name => list of values)].
 * $extra = more request headers, e.g. ['Idempotency-Key' => 'abc', 'Cookie' => 'up_access=...'].
 */
function api(string $method, string $path, ?array $json = null, ?string $token = null, ?array $multipart = null, array $extra = []): array
{
    $ch = curl_init(BASE . $path);
    $headers = ['Accept: application/json'];
    if ($token) {
        $headers[] = "Authorization: Bearer $token";
    }
    foreach ($extra as $k => $v) {
        $headers[] = "$k: $v";
    }
    if ($json !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json));
    }
    if ($multipart !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart);
    }
    $respHeaders = [];
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 30,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$respHeaders) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $respHeaders[strtolower(trim($k))][] = trim($v);
            }
            return strlen($line);
        },
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$status, json_decode((string) $body, true), (string) $body, $respHeaders];
}

/** Reads one cookie value out of Set-Cookie response headers. */
function cookieFrom(array $headers, string $name): ?string
{
    foreach ($headers['set-cookie'] ?? [] as $line) {
        if (str_starts_with($line, "$name=")) {
            return rawurldecode(explode(';', substr($line, strlen($name) + 1), 2)[0]);
        }
    }
    return null;
}

function setCookieLine(array $headers, string $name): string
{
    foreach ($headers['set-cookie'] ?? [] as $line) {
        if (str_starts_with($line, "$name=")) {
            return $line;
        }
    }
    return '';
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
$env = ['UNIPRINT_DB_NAME' => TEST_DB, 'UNIPRINT_APP_URL' => BASE, 'UNIPRINT_AUTH_REUSE_GRACE' => '0'] + getenv();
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
if ((string) \UniPrint\Core\Config::get('google.client_id') === '') {
    check('Google sign-in without client id -> 503 not configured', $s === 503);
} else {
    check('Google sign-in with a fake token -> rejected (401, or 502 if offline)', in_array($s, [401, 502], true));
}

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

section('API: GCash (simulated) + refund');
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

// ===========================================================================
section('Security: httpOnly cookie sessions, refresh rotation, sign-out');
[$s, $r, , $h] = api('POST', '/api/auth/login', ['email' => $email, 'password' => 'secret123']);
$accessCookie = cookieFrom($h, 'up_access');
$refresh1 = cookieFrom($h, 'up_refresh');
$accessLine = setCookieLine($h, 'up_access');
$refreshLine = setCookieLine($h, 'up_refresh');
check('login sets an httpOnly access cookie (Path=/api, SameSite=Lax)', $s === 200 && $accessCookie !== null && str_contains($accessLine, 'HttpOnly') && str_contains($accessLine, 'Path=/api;') && str_contains($accessLine, 'SameSite=Lax'));
check('refresh cookie is httpOnly and only sent to /api/auth', $refresh1 !== null && str_contains($refreshLine, 'HttpOnly') && str_contains($refreshLine, 'Path=/api/auth'));
check('access token lives 15 minutes', ($r['expires_in'] ?? 0) === 900);
[$s, $r] = api('GET', '/api/auth/me', null, null, null, ['Cookie' => "up_access=$accessCookie"]);
check('GET /api/auth/me with only the cookie -> 200', $s === 200 && $r['user']['email'] === $email);
[$s] = api('PATCH', '/api/auth/me', ['name' => 'Evil Rename'], null, null, ['Cookie' => "up_access=$accessCookie", 'Origin' => 'http://evil.example']);
check('cookie write from another site (CSRF) -> 403', $s === 403);
[$s] = api('PATCH', '/api/auth/me', ['name' => 'Test Student'], null, null, ['Cookie' => "up_access=$accessCookie", 'Origin' => BASE]);
check('cookie write from our own origin -> 200', $s === 200);
[$s, $r, , $h] = api('POST', '/api/auth/refresh', null, null, null, ['Cookie' => "up_refresh=$refresh1", 'Origin' => BASE]);
$refresh2 = cookieFrom($h, 'up_refresh');
$access2 = cookieFrom($h, 'up_access');
check('POST /api/auth/refresh -> new access token + rotated refresh token', $s === 200 && $access2 && $refresh2 && $refresh2 !== $refresh1);
[$s] = api('POST', '/api/auth/refresh', null, null, null, ['Cookie' => "up_refresh=$refresh1", 'Origin' => BASE]);
check('reusing the OLD refresh token (stolen copy) -> 401', $s === 401);
[$s] = api('POST', '/api/auth/refresh', null, null, null, ['Cookie' => "up_refresh=$refresh2", 'Origin' => BASE]);
check('...and the whole session is revoked: the new refresh token fails too', $s === 401);
[$s] = api('GET', '/api/auth/me', null, null, null, ['Cookie' => "up_access=$access2"]);
check('...and its access token stops working at once', $s === 401);
[$s] = api('POST', '/api/auth/refresh');
check('refresh without a cookie -> 401', $s === 401);
$t1 = login($email, 'secret123');
$t2 = login($email, 'secret123');
[$s, $r] = api('GET', '/api/auth/sessions', null, $t2);
$current = array_values(array_filter($r['sessions'] ?? [], fn ($x) => $x['current']));
check('GET /api/auth/sessions lists devices and marks the current one', $s === 200 && count($r['sessions']) >= 2 && count($current) === 1);
[$s] = api('POST', '/api/auth/logout', null, $t1);
check('POST /api/auth/logout -> 204', $s === 204);
[$s] = api('GET', '/api/auth/me', null, $t1);
check('token of a signed-out session is rejected -> 401', $s === 401);
[$s, $r] = api('DELETE', '/api/auth/sessions', null, $t2);
[$s2] = api('GET', '/api/auth/me', null, $t2);
check('DELETE /api/auth/sessions signs out the other devices but not this one', $s === 200 && $s2 === 200);
$student = $t2;

section('Reliability: Idempotency-Key');
[, $r] = pdfUpload($student, 3);
$idemFile = $r['file']['id'];
$jobBody = ['file_id' => $idemFile, 'station_id' => $lib, 'payment_method' => 'cash', 'color_mode' => 'bw'];
$key = 'test-' . bin2hex(random_bytes(6));
$jobsBefore = (int) \UniPrint\Core\Database::value('SELECT COUNT(*) FROM print_jobs WHERE file_id = ?', [$idemFile]);
[$s1, $r1] = api('POST', '/api/jobs', $jobBody, $student, null, ['Idempotency-Key' => $key]);
[$s2, $r2, , $h2] = api('POST', '/api/jobs', $jobBody, $student, null, ['Idempotency-Key' => $key]);
$jobsAfter = (int) \UniPrint\Core\Database::value('SELECT COUNT(*) FROM print_jobs WHERE file_id = ?', [$idemFile]);
check('same request + same key twice -> one job, same response', $s1 === 201 && $s2 === 201 && $r1['job']['ref'] === $r2['job']['ref'] && $jobsAfter - $jobsBefore === 1, "$jobsBefore -> $jobsAfter");
check('the retry is marked Idempotent-Replayed: true', ($h2['idempotent-replayed'][0] ?? '') === 'true');
[$s, $r] = api('POST', '/api/jobs', ['copies' => 2] + $jobBody, $student, null, ['Idempotency-Key' => $key]);
check('same key with a different body -> 422 idempotency_key_reused', $s === 422 && $r['error']['code'] === 'idempotency_key_reused');
[$s] = api('POST', '/api/jobs', $jobBody, $student, null, ['Idempotency-Key' => 'bad key!']);
check('malformed key -> 400', $s === 400);
$key2 = 'test-' . bin2hex(random_bytes(6));
[$s1] = api('POST', '/api/jobs', ['station_id' => 999999] + $jobBody, $student, null, ['Idempotency-Key' => $key2]);
[$s2] = api('POST', '/api/jobs', $jobBody, $student, null, ['Idempotency-Key' => $key2]);
check('a failed request frees its key, so the fixed retry works', $s1 === 422 && $s2 === 201);
$restockKey = 'restock-' . bin2hex(random_bytes(6));
[, $inv] = api('GET', '/api/admin/inventory', null, $admin);
$item = $inv['items'][0];
api('POST', "/api/admin/inventory/{$item['id']}/restock", ['quantity' => 100], $admin, null, ['Idempotency-Key' => $restockKey]);
api('POST', "/api/admin/inventory/{$item['id']}/restock", ['quantity' => 100], $admin, null, ['Idempotency-Key' => $restockKey]);
$qty = (int) \UniPrint\Core\Database::value('SELECT quantity FROM inventory_items WHERE id = ?', [$item['id']]);
check('double-clicked restock adds stock only once', $qty === (int) $item['quantity'] + 100, "{$item['quantity']} -> $qty");

section('Smart station picker');
[$s, $r] = api('POST', '/api/stations/recommend', ['page_count' => 4, 'color_mode' => 'color']);
$byId = array_column($r['stations'] ?? [], null, 'id');
check('POST /api/stations/recommend ranks every station', $s === 200 && count($r['stations']) === 3 && $r['recommended_id'] !== null);
check('color job is never sent to the B&W-only station', $r['recommended_id'] !== $sas && !$byId[$sas]['eligible'] && in_array('Prints black & white only', $byId[$sas]['blockers'], true));
check('the pick is badged and explained', in_array('recommended', $r['stations'][0]['badges'], true) && $r['stations'][0]['reasons'] !== []);
[$s, $r] = api('POST', '/api/stations/recommend', ['page_count' => 300, 'paper_size' => 'Legal', 'color_mode' => 'bw']);
$byId = array_column($r['stations'], null, 'id');
check('station without enough Legal paper is ruled out', !$byId[$eng]['eligible'] && in_array('Not enough Legal paper', $byId[$eng]['blockers'], true));
[$s] = api('POST', '/api/stations/recommend', ['page_count' => 0]);
check('invalid options -> 422', $s === 422);

section('Live updates (Server-Sent Events)');
[, $me] = api('GET', '/api/auth/me', null, $student);
$uid = $me['user']['id'];
[$s, , $raw, $h] = api('GET', "/api/stream?channels=user:$uid", null, $student);
preg_match('/id: (\d+)\nevent: hello/', $raw, $m);
$liveFrom = (int) ($m[1] ?? 0);
check('GET /api/stream -> text/event-stream with a hello event', $s === 200 && str_contains($h['content-type'][0] ?? '', 'text/event-stream') && $liveFrom > 0);
[$s] = api('GET', '/api/stream?channels=user:' . ($uid + 1), null, $student);
check("listening to someone else's channel -> 403", $s === 403);
[, $r] = pdfUpload($student, 2);
[, $r] = api('POST', '/api/jobs', ['file_id' => $r['file']['id'], 'station_id' => $lib, 'payment_method' => 'cash'], $student);
$liveRef = $r['job']['ref'];
api('PATCH', "/api/staff/jobs/$liveRef/status", ['status' => 'printing'], $staffLib);
[$s, , $raw] = api('GET', "/api/stream?channels=job:$liveRef,user:$uid", null, $student, null, ['Last-Event-ID' => (string) $liveFrom]);
check('stream replays what happened since Last-Event-ID (job.updated)', str_contains($raw, 'event: job.updated') && str_contains($raw, '"status":"printing"'));
check('...including the notification for the student', str_contains($raw, 'event: notification'));
[$s, , $raw] = api('GET', "/api/stream?channels=station:$lib", null, $staffLib, null, ['Last-Event-ID' => (string) $liveFrom]);
check("staff board gets queue.updated for its station", $s === 200 && str_contains($raw, 'event: queue.updated'));
[$s] = api('GET', "/api/stream?channels=station:$lib", null, $staffEng);
check("staff cannot watch another station's board -> 403", $s === 403);

section('Email outbox (transactional queue + retries)');
$q = \UniPrint\Services\EmailQueue::stats();
check('job emails go through the outbox (none stuck pending)', $q['pending'] === 0 && ($q['skipped'] + $q['sent']) > 0, json_encode($q));
[$s, $r] = api('GET', '/api/admin/logs', null, $admin);
check('admin API activity shows the outbox', $s === 200 && isset($r['email_queue']['stats']) && count($r['email_queue']['items']) > 0);
$failedId = \UniPrint\Core\Database::insert('email_queue', ['to_email' => 'x@uniprint.local', 'to_name' => 'X', 'subject' => 'Retry me', 'html' => '<p>x</p>', 'template' => 'test', 'status' => 'failed', 'attempts' => 5]);
[$s, $r] = api('POST', "/api/admin/emails/$failedId/retry", null, $admin);
check('admin can retry a failed email', $s === 200 && in_array($r['email']['status'], ['sent', 'skipped'], true));
[$s] = api('POST', "/api/admin/emails/$failedId/retry", null, $admin);
check('retrying an email that already went out -> 409', $s === 409);

section('Audit trail (append-only, hash-chained)');
[$s, $r] = api('GET', '/api/admin/audit?limit=500', null, $admin);
$actions = array_column($r['entries'] ?? [], 'action');
check('GET /api/admin/audit -> chain verified', $s === 200 && $r['chain']['ok'] === true && $r['chain']['checked'] > 5, json_encode($r['chain'] ?? null));
foreach (['auth.login', 'pricing.updated', 'inventory.restocked', 'job.printing', 'job.claimed', 'job.refunded', 'ticket.replied', 'station.updated'] as $a) {
    check("audited: $a", in_array($a, $actions, true));
}
$pricing = array_values(array_filter($r['entries'], fn ($e) => $e['action'] === 'pricing.updated'))[0] ?? null;
check('audit entries keep before/after values', $pricing && isset($pricing['before']['rates'], $pricing['after']['rates']));
[$s] = api('GET', '/api/admin/audit', null, $staffLib);
check('staff cannot read the audit log -> 403', $s === 403);
$blocked = false;
try {
    \UniPrint\Core\Database::query("UPDATE audit_log SET summary = 'nothing to see here' WHERE id = 2");
} catch (\PDOException $e) {
    $blocked = str_contains($e->getMessage(), 'append-only');
}
check('database refuses to edit audit rows (trigger)', $blocked);
// Simulate an attacker with full database rights: drop the trigger and edit a row.
\UniPrint\Core\Database::pdo()->exec('DROP TRIGGER audit_log_no_update');
\UniPrint\Core\Database::query("UPDATE audit_log SET summary = 'nothing to see here' WHERE id = 2");
[, $r] = api('GET', '/api/admin/audit', null, $admin);
check('...and if someone edits a row anyway, the hash chain catches it', $r['chain']['ok'] === false && $r['chain']['broken_at'] === 2, json_encode($r['chain']));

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
