<?php
/**
 * Creates the tables and demo data. Run: php database/install.php [--no-demo]
 * WARNING: drops and recreates all UniPrint tables.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Run this from the command line.');
}

require dirname(__DIR__) . '/src/bootstrap.php';

use UniPrint\Core\Config;
use UniPrint\Core\Database;
use UniPrint\Services\Pricing;
use UniPrint\Support\SamplePdf;

$withDemo = !in_array('--no-demo', $argv, true);
$out = fn (string $msg) => fwrite(STDOUT, $msg . PHP_EOL);

// 1. Create the database if needed --------------------------------------
$db = Config::get('db');
try {
    $server = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $db['host'], $db['port']), $db['user'], $db['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    $out('Could not connect to MySQL: ' . $e->getMessage());
    $out('-> Start MySQL in the XAMPP Control Panel and check config/config.php.');
    exit(1);
}
try {
    $server->exec("CREATE DATABASE IF NOT EXISTS `{$db['name']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
} catch (PDOException $e) {
    // Shared hosting (e.g. dcism.org): the database is created in the control panel and
    // the account may not be allowed to run CREATE DATABASE. Carry on and use the existing one.
    $out('(Skipping CREATE DATABASE: ' . $e->getMessage() . ')');
}
$out("Database `{$db['name']}` ready.");

// --if-empty: used by Docker on every start. Install only when the tables do not exist yet.
if (in_array('--if-empty', $argv, true)) {
    $exists = Database::value(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?',
        [$db['name'], 'users']
    );
    if ((int) $exists > 0) {
        $out('Tables already exist; nothing to do.');
        exit(0);
    }
}

// 2. Run schema.sql ---------------------------------------------------------
$sql = file_get_contents(__DIR__ . '/schema.sql');
$sql = preg_replace('/^\s*--.*$/m', '', $sql);
foreach (preg_split('/;\s*(\r?\n|$)/', $sql) as $statement) {
    if (trim($statement) !== '') {
        Database::pdo()->exec($statement);
    }
}
$out('Tables created.');

// The audit log is append-only. Triggers make MySQL itself refuse UPDATE and DELETE.
// Some shared hosts do not allow CREATE TRIGGER; the hash chain still detects tampering there.
Database::insert('audit_chain_head', ['id' => 1, 'last_hash' => str_repeat('0', 64)]);
try {
    foreach (['UPDATE', 'DELETE'] as $op) {
        $name = 'audit_log_no_' . strtolower($op);
        Database::pdo()->exec("DROP TRIGGER IF EXISTS $name");
        Database::pdo()->exec(
            "CREATE TRIGGER $name BEFORE $op ON audit_log FOR EACH ROW
             SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_log is append-only'"
        );
    }
    $out('Audit log locked (append-only triggers).');
} catch (PDOException $e) {
    $out('(Could not create audit triggers: ' . $e->getMessage() . '. The hash chain still detects edits.)');
}

// 3. Base data ----------------------------------------------------------------
$uploads = UNIPRINT_ROOT . '/storage/uploads';
if (!is_dir($uploads)) {
    mkdir($uploads, 0775, true);
}
foreach (glob($uploads . '/*.{pdf,jpg,png}', GLOB_BRACE) ?: [] as $old) {
    @unlink($old);
}

$stations = [
    ['LIB', 'Library Print Hub', 'Learning Resource Center, Ground Floor', 1, 40, '07:30:00', '20:00:00'],
    ['ENG', 'Engineering Kiosk', 'Engineering Building, 2nd Floor Lobby', 1, 30, '07:30:00', '19:00:00'],
    ['SAS', 'Arts & Sciences Express', 'SAS Building, Room 101', 0, 45, '08:00:00', '17:30:00'],
];
$stationIds = [];
foreach ($stations as [$code, $name, $loc, $color, $ppm, $open, $close]) {
    $stationIds[$code] = Database::insert('stations', [
        'code' => $code, 'name' => $name, 'location' => $loc, 'color_capable' => $color,
        'pages_per_minute' => $ppm, 'opens_at' => $open, 'closes_at' => $close,
    ]);
}

$rates = ['A4' => ['bw' => 2.00, 'color' => 8.00], 'Letter' => ['bw' => 2.00, 'color' => 8.00], 'Legal' => ['bw' => 3.00, 'color' => 10.00]];
foreach ($rates as $size => $pair) {
    foreach ($pair as $color => $price) {
        Database::insert('pricing_rules', ['paper_size' => $size, 'color' => $color, 'price_per_side' => $price]);
    }
}
foreach (['fee_staple' => '2', 'fee_spiral' => '35', 'fee_rush' => '15', 'bulk_min_sides' => '100', 'bulk_discount_pct' => '10', 'maintenance_last_run' => '0'] as $k => $v) {
    Database::insert('settings', ['key' => $k, 'value' => $v]);
}

foreach ($stationIds as $code => $sid) {
    $items = [
        ["$code-PPR-A4", 'A4 bond paper', 'paper', 'A4', null, 'sheets', 5000, 1000],
        ["$code-PPR-LTR", 'Letter bond paper', 'paper', 'Letter', null, 'sheets', 2500, 500],
        ["$code-PPR-LGL", 'Legal bond paper', 'paper', 'Legal', null, 'sheets', $code === 'ENG' ? 220 : 1200, 300],
        ["$code-TNR-BK", 'Black toner', 'toner', null, 'bw', 'pages', 18000, 3000],
    ];
    if ($code !== 'SAS') {
        $items[] = ["$code-INK-CLR", 'Color ink set', 'toner', null, 'color', 'pages', $code === 'LIB' ? 6500 : 1300, 1500];
    }
    foreach ($items as [$sku, $name, $kind, $size, $tc, $unit, $qty, $reorder]) {
        Database::insert('inventory_items', [
            'station_id' => $sid, 'sku' => $sku, 'name' => $name, 'kind' => $kind, 'paper_size' => $size,
            'toner_color' => $tc, 'unit' => $unit, 'quantity' => $qty, 'reorder_level' => $reorder,
        ]);
    }
}

$password = password_hash('UniPrint@2026', PASSWORD_BCRYPT);
$adminId = Database::insert('users', ['role' => 'admin', 'name' => 'Campus Print Admin', 'email' => 'admin@uniprint.local', 'password_hash' => $password]);
$staffIds = [];
foreach (['LIB' => 'Liza Library', 'ENG' => 'Ernie Engineering', 'SAS' => 'Sam Sciences'] as $code => $name) {
    $staffIds[$code] = Database::insert('users', [
        'role' => 'staff', 'name' => $name, 'email' => 'staff.' . strtolower($code) . '@uniprint.local',
        'password_hash' => $password, 'station_id' => $stationIds[$code],
    ]);
}
$demoStudent = Database::insert('users', [
    'role' => 'student', 'name' => 'Juan Dela Cruz', 'email' => 'student@uniprint.local', 'password_hash' => $password,
    'student_no' => '21012345', 'department' => 'Computer Science',
]);
$out('Accounts, stations, pricing and inventory created.');

// Sample document students can download to try ColorSense (pages 2 and 5 are colored)
$sample = SamplePdf::make(6, [2, 5]);
@mkdir(UNIPRINT_ROOT . '/assets/samples', 0775, true);
file_put_contents(UNIPRINT_ROOT . '/assets/samples/sample-report.pdf', $sample);

if (!$withDemo) {
    printAccounts($out);
    exit(0);
}

// 4. Demo history (21 days) so the dashboard and analytics have data -------
mt_srand(2026);
$departments = ['Computer Science', 'Information Technology', 'Engineering', 'Architecture', 'Business', 'Nursing', 'Education', 'Psychology'];
$first = ['Andrea', 'Miguel', 'Bea', 'Carlo', 'Danica', 'Enzo', 'Faith', 'Gabriel', 'Hannah', 'Ivan', 'Janelle', 'Kyle', 'Lara', 'Marco', 'Nina', 'Paolo', 'Rina', 'Sean'];
$last = ['Santos', 'Reyes', 'Cruz', 'Bautista', 'Garcia', 'Mendoza', 'Torres', 'Flores', 'Villanueva', 'Ramos'];
$students = [$demoStudent];
foreach ($first as $i => $fn) {
    $ln = $last[$i % count($last)];
    $students[] = Database::insert('users', [
        'role' => 'student', 'name' => "$fn $ln", 'email' => strtolower($fn . '.' . $ln) . '@uniprint.local',
        'password_hash' => $password, 'student_no' => (string) (21000000 + $i * 137 + 1000),
        'department' => $departments[$i % count($departments)],
        'created_at' => date('Y-m-d H:i:s', strtotime('-' . (25 + $i) . ' days')),
    ]);
}

$fees = ['staple' => 2.0, 'spiral' => 35.0, 'rush' => 15.0, 'bulk_min_sides' => 100, 'bulk_discount_pct' => 10.0];
$titles = ['Thesis Chapter 3', 'Lab Report - Physics', 'Org Chart Final', 'Reviewer Midterms', 'Research Paper Draft', 'Case Study Analysis', 'Project Proposal', 'Reading Packet Week 9', 'Resume', 'Poster Layout', 'Data Structures Notes', 'Nursing Care Plan', 'Business Plan v2', 'Lesson Plan', 'Architecture Plates'];
$hourWeights = [7 => 3, 8 => 8, 9 => 9, 10 => 7, 11 => 6, 12 => 9, 13 => 10, 14 => 6, 15 => 7, 16 => 8, 17 => 5, 18 => 2];
$pickHour = function () use ($hourWeights): int {
    $r = mt_rand(1, array_sum($hourWeights));
    foreach ($hourWeights as $h => $w) {
        if (($r -= $w) <= 0) {
            return $h;
        }
    }
    return 12;
};
$codeIds = array_values($stationIds);
$colorById = [$stationIds['LIB'] => true, $stationIds['ENG'] => true, $stationIds['SAS'] => false];
$ppmById = [$stationIds['LIB'] => 40, $stationIds['ENG'] => 30, $stationIds['SAS'] => 45];
$refAlphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
$newRef = function () use ($refAlphabet): string {
    $r = 'UP-';
    for ($i = 0; $i < 6; $i++) {
        $r .= $refAlphabet[mt_rand(0, 31)];
    }
    return $r;
};

$historyCount = 0;
for ($day = 20; $day >= 1; $day--) {
    $date = strtotime("-$day day");
    $dow = (int) date('N', $date);
    $jobsToday = $dow >= 6 ? mt_rand(1, 3) : mt_rand(6, 11);
    for ($n = 0; $n < $jobsToday; $n++) {
        $created = strtotime(date('Y-m-d', $date) . sprintf(' %02d:%02d:%02d', $pickHour(), mt_rand(0, 59), mt_rand(0, 59)));
        $stationId = $codeIds[mt_rand(0, 9) < 5 ? 0 : (mt_rand(0, 1) ? 1 : 2)];
        $userId = $students[mt_rand(0, count($students) - 1)];
        $pageCount = mt_rand(1, 10) <= 7 ? mt_rand(1, 15) : mt_rand(16, 60);
        $modeRoll = mt_rand(1, 100);
        $mode = !$colorById[$stationId] ? 'bw' : ($modeRoll <= 60 ? 'bw' : ($modeRoll <= 85 ? 'auto' : 'color'));
        $detected = [];
        if ($mode === 'auto') {
            for ($p = 1; $p <= $pageCount; $p++) {
                if (mt_rand(1, 100) <= 25) {
                    $detected[] = $p;
                }
            }
        }
        $opts = [
            'page_count' => $pageCount, 'page_range' => null, 'detected_color_pages' => $detected,
            'copies' => mt_rand(1, 10) <= 8 ? 1 : mt_rand(2, 3),
            'paper_size' => mt_rand(1, 10) <= 8 ? 'A4' : (mt_rand(0, 1) ? 'Letter' : 'Legal'),
            'color_mode' => $mode, 'duplex' => mt_rand(1, 10) <= 4,
            'binding' => mt_rand(1, 20) === 1 ? 'spiral' : (mt_rand(1, 6) === 1 ? 'staple' : 'none'),
            'rush' => mt_rand(1, 10) === 1,
        ];
        $q = Pricing::quote($opts, $rates, $fees);
        $method = ($q['amount'] >= 20 && mt_rand(1, 100) <= 40) ? 'gcash' : 'cash';
        $roll = mt_rand(1, 100);
        $status = $roll <= 88 ? 'claimed' : ($roll <= 95 ? 'cancelled' : 'unclaimed');

        $tQueued = $created + mt_rand(10, 90);
        $tPrinting = $tQueued + mt_rand(60, 1200);
        $tReady = $tPrinting + (int) ceil($q['total_sides'] / $ppmById[$stationId] * 60) + mt_rand(30, 180);
        $tClaimed = $tReady + mt_rand(600, 14400);
        $fmt = fn ($t) => date('Y-m-d H:i:s', $t);

        $fileId = Database::insert('files', [
            'user_id' => $userId, 'original_name' => $titles[mt_rand(0, count($titles) - 1)] . '.pdf',
            'stored_name' => bin2hex(random_bytes(16)) . '.pdf', 'mime' => 'application/pdf', 'size_bytes' => mt_rand(80, 9000) * 1024,
            'page_count' => $pageCount, 'sha256' => hash('sha256', (string) mt_rand()), 'uploaded_at' => $fmt($created),
            'deleted_at' => $fmt($tClaimed + 86400),
        ]);
        $cancelledEarly = $status === 'cancelled' && mt_rand(0, 1) === 1;
        $paid = $method === 'gcash' || $status === 'claimed';
        $paidAt = $method === 'gcash' ? $tQueued : ($status === 'claimed' ? $tClaimed : null);
        $jobId = Database::insert('print_jobs', [
            'ref' => $newRef(), 'user_id' => $userId, 'station_id' => $stationId, 'file_id' => $fileId,
            'title' => preg_replace('/\.pdf$/', '', Database::value('SELECT original_name FROM files WHERE id = ?', [$fileId])),
            'pages_selected' => $q['pages_selected'], 'color_pages' => $q['color_pages'], 'bw_pages' => $q['bw_pages'],
            'detected_color_pages' => json_encode($q['color_page_numbers']), 'copies' => $q['copies'],
            'paper_size' => $opts['paper_size'], 'color_mode' => $mode, 'duplex' => (int) $opts['duplex'],
            'binding' => $opts['binding'], 'rush' => (int) $opts['rush'], 'total_sides' => $q['total_sides'],
            'total_sheets' => $q['total_sheets'], 'amount' => $q['amount'],
            'price_breakdown' => json_encode($q['lines'], JSON_UNESCAPED_UNICODE), 'payment_method' => $method,
            'payment_status' => $status === 'cancelled' ? ($method === 'gcash' ? 'refunded' : 'unpaid') : ($paid ? 'paid' : 'unpaid'),
            'payment_ref' => $method === 'gcash' ? 'SIM-' . strtoupper(bin2hex(random_bytes(4))) : null,
            'status' => $status, 'pickup_pin' => str_pad((string) mt_rand(0, 9999), 4, '0', STR_PAD_LEFT),
            'pickup_token' => bin2hex(random_bytes(8)), 'created_at' => $fmt($created), 'queued_at' => $fmt($tQueued),
            'paid_at' => $paidAt && $status !== 'unclaimed' ? $fmt($paidAt) : ($method === 'gcash' ? $fmt($tQueued) : null),
            'printing_at' => $cancelledEarly ? null : $fmt($tPrinting),
            'ready_at' => $cancelledEarly ? null : $fmt($tReady),
            'claimed_at' => $status === 'claimed' ? $fmt($tClaimed) : null,
            'cancelled_at' => $status === 'cancelled' ? $fmt($cancelledEarly ? $tQueued + 300 : $tReady + 600) : null,
            'cancel_reason' => $status === 'cancelled' ? ($cancelledEarly ? 'Cancelled by student' : 'File had missing pages; please re-upload') : null,
            'updated_at' => $fmt($status === 'claimed' ? $tClaimed : $tReady),
        ]);
        $events = [['submitted', $created], ['queued', $tQueued]];
        if (!$cancelledEarly) {
            $events[] = ['printing', $tPrinting];
            $events[] = ['ready', $tReady];
        }
        if ($status === 'claimed') {
            $events[] = ['claimed', $tClaimed];
        } elseif ($status === 'cancelled') {
            $events[] = ['cancelled', $cancelledEarly ? $tQueued + 300 : $tReady + 600];
        } else {
            $events[] = ['unclaimed', $tReady + 3 * 86400];
        }
        foreach ($events as [$st, $t]) {
            Database::insert('job_events', ['job_id' => $jobId, 'status' => $st, 'created_at' => $fmt($t)]);
        }
        if ($method === 'gcash') {
            Database::insert('sales_ledger', ['job_id' => $jobId, 'station_id' => $stationId, 'entry_type' => 'sale', 'amount' => $q['amount'], 'method' => 'gcash', 'color_mode' => $mode, 'sides' => $q['total_sides'], 'created_at' => $fmt($tQueued)]);
            if ($status === 'cancelled') {
                Database::insert('sales_ledger', ['job_id' => $jobId, 'station_id' => $stationId, 'entry_type' => 'refund', 'amount' => -$q['amount'], 'method' => 'gcash', 'color_mode' => $mode, 'sides' => 0, 'created_at' => $fmt($tQueued + 300)]);
            }
        } elseif ($status === 'claimed') {
            Database::insert('sales_ledger', ['job_id' => $jobId, 'station_id' => $stationId, 'entry_type' => 'sale', 'amount' => $q['amount'], 'method' => 'cash', 'color_mode' => $mode, 'sides' => $q['total_sides'], 'created_at' => $fmt($tClaimed)]);
        }
        if (!$cancelledEarly) {
            $paperItem = Database::value('SELECT id FROM inventory_items WHERE station_id = ? AND paper_size = ?', [$stationId, $opts['paper_size']]);
            Database::insert('stock_movements', ['item_id' => $paperItem, 'change_qty' => -$q['total_sheets'], 'reason' => 'job', 'job_id' => $jobId, 'note' => 'Printed', 'created_at' => $fmt($tPrinting)]);
        }
        $historyCount++;
    }
}
$out("Demo history: $historyCount past jobs.");

// Restock movements so the ERP log looks realistic
foreach (Database::all("SELECT id FROM inventory_items WHERE kind = 'paper' AND paper_size = 'A4'") as $item) {
    Database::insert('stock_movements', ['item_id' => $item['id'], 'change_qty' => 5000, 'reason' => 'restock', 'actor_user_id' => $adminId, 'note' => '10 reams delivered', 'created_at' => date('Y-m-d 08:00:00', strtotime('-14 day'))]);
}

// 5. Live jobs for TODAY so the queue boards are not empty during the demo --
$liveSpecs = [
    // [station code, student index, status, pages, mode, color pages, payment]
    ['LIB', 3, 'printing', 12, 'bw', [], 'cash'],
    ['LIB', 5, 'queued', 24, 'auto', [3, 7, 8], 'gcash'],
    ['LIB', 8, 'queued', 6, 'bw', [], 'cash'],
    ['LIB', 11, 'ready', 4, 'color', [], 'cash'],
    ['ENG', 0, 'ready', 6, 'auto', [2, 5], 'cash'],      // Juan's job: ready -> demo the QR pickup
    ['ENG', 2, 'queued', 30, 'bw', [], 'cash'],
    ['SAS', 6, 'queued', 15, 'bw', [], 'gcash'],
];
foreach ($liveSpecs as $i => [$code, $si, $status, $pages, $mode, $colors, $method]) {
    $sid = $stationIds[$code];
    $uid = $students[$si];
    $stored = bin2hex(random_bytes(16)) . '.pdf';
    $pdf = SamplePdf::make($pages, $mode === 'color' ? range(1, $pages) : $colors, $titles[$i]);
    file_put_contents("$uploads/$stored", $pdf);
    $created = time() - (count($liveSpecs) - $i) * 420 - 600;
    $fileId = Database::insert('files', [
        'user_id' => $uid, 'original_name' => $titles[$i] . '.pdf', 'stored_name' => $stored, 'mime' => 'application/pdf',
        'size_bytes' => strlen($pdf), 'page_count' => $pages, 'sha256' => hash('sha256', $pdf), 'uploaded_at' => date('Y-m-d H:i:s', $created),
    ]);
    $opts = ['page_count' => $pages, 'detected_color_pages' => $colors, 'copies' => 1, 'paper_size' => 'A4', 'color_mode' => $mode, 'duplex' => $pages > 10, 'binding' => $pages >= 24 ? 'staple' : 'none', 'rush' => false];
    $q = Pricing::quote($opts, $rates, $fees);
    if ($method === 'gcash' && $q['amount'] < 20) {
        $method = 'cash';
    }
    $fmt = fn ($t) => date('Y-m-d H:i:s', $t);
    $jobId = Database::insert('print_jobs', [
        'ref' => $newRef(), 'user_id' => $uid, 'station_id' => $sid, 'file_id' => $fileId, 'title' => $titles[$i],
        'pages_selected' => $q['pages_selected'], 'color_pages' => $q['color_pages'], 'bw_pages' => $q['bw_pages'],
        'detected_color_pages' => json_encode($q['color_page_numbers']), 'copies' => 1, 'paper_size' => 'A4',
        'color_mode' => $mode, 'duplex' => (int) $opts['duplex'], 'binding' => $opts['binding'], 'rush' => 0,
        'total_sides' => $q['total_sides'], 'total_sheets' => $q['total_sheets'], 'amount' => $q['amount'],
        'price_breakdown' => json_encode($q['lines'], JSON_UNESCAPED_UNICODE), 'payment_method' => $method,
        'payment_status' => $method === 'gcash' ? 'paid' : 'unpaid', 'payment_ref' => $method === 'gcash' ? 'SIM-DEMO' . $i : null,
        'status' => $status, 'pickup_pin' => $si === 0 ? '4821' : str_pad((string) mt_rand(0, 9999), 4, '0', STR_PAD_LEFT),
        'pickup_token' => bin2hex(random_bytes(8)), 'created_at' => $fmt($created), 'queued_at' => $fmt($created + 30),
        'paid_at' => $method === 'gcash' ? $fmt($created + 30) : null,
        'printing_at' => in_array($status, ['printing', 'ready'], true) ? $fmt($created + 240) : null,
        'ready_at' => $status === 'ready' ? $fmt($created + 400) : null,
    ]);
    Database::insert('job_events', ['job_id' => $jobId, 'status' => 'submitted', 'note' => $method === 'cash' ? 'Pay in cash at pickup' : 'Waiting for GCash payment', 'created_at' => $fmt($created)]);
    Database::insert('job_events', ['job_id' => $jobId, 'status' => 'queued', 'note' => $method === 'gcash' ? 'GCash payment received' : null, 'created_at' => $fmt($created + 30)]);
    if (in_array($status, ['printing', 'ready'], true)) {
        Database::insert('job_events', ['job_id' => $jobId, 'status' => 'printing', 'created_at' => $fmt($created + 240)]);
    }
    if ($status === 'ready') {
        Database::insert('job_events', ['job_id' => $jobId, 'status' => 'ready', 'created_at' => $fmt($created + 400)]);
    }
    if ($method === 'gcash') {
        Database::insert('sales_ledger', ['job_id' => $jobId, 'station_id' => $sid, 'entry_type' => 'sale', 'amount' => $q['amount'], 'method' => 'gcash', 'color_mode' => $mode, 'sides' => $q['total_sides'], 'created_at' => $fmt($created + 30)]);
    }
    if ($uid === $demoStudent) {
        Database::insert('notifications', ['user_id' => $uid, 'title' => 'Ready for pickup', 'body' => "Your document \"{$titles[$i]}\" is ready at Engineering Kiosk. PIN 4821.", 'link' => '/app/job.html?ref=' . Database::value('SELECT ref FROM print_jobs WHERE id = ?', [$jobId]), 'created_at' => $fmt($created + 400)]);
    }
}
$out('Live demo jobs for today: ' . count($liveSpecs) . '.');

// 6. CRM feedback tickets -----------------------------------------------------
$tickets = [
    [1, 'Love the ColorSense feature', 'I only paid color for my 3 chart pages. Saved me almost 100 pesos on my thesis!', 5, 'replied', 'Thank you! Glad it helped. Good luck on your defense!'],
    [4, 'Engineering kiosk was slow', 'Waited 25 minutes at 1pm even though the app said 10 minutes.', 3, 'open', null],
    [7, 'Please add A3 paper', 'Architecture students need A3 for plates. Can you add it?', 4, 'open', null],
    [9, 'Smooth pickup', 'QR scan took 2 seconds. Very convenient.', 5, 'closed', 'Thanks for the feedback!'],
    [0, 'Spiral binding option', 'Is it possible to choose the cover color for spiral binding?', 4, 'open', null],
];
foreach ($tickets as [$si, $subject, $msg, $rating, $status, $reply]) {
    Database::insert('feedback_tickets', [
        'user_id' => $students[$si], 'subject' => $subject, 'message' => $msg, 'rating' => $rating, 'status' => $status,
        'admin_reply' => $reply, 'replied_by' => $reply ? $adminId : null,
        'replied_at' => $reply ? date('Y-m-d H:i:s', strtotime('-2 day')) : null,
        'created_at' => date('Y-m-d H:i:s', strtotime('-' . mt_rand(2, 9) . ' day')),
    ]);
}
$out('Feedback tickets created.');
printAccounts($out);

function printAccounts(callable $out): void
{
    $out('');
    $out('Demo accounts (password for all: UniPrint@2026)');
    $out('  Student : student@uniprint.local');
    $out('  Staff   : staff.lib@uniprint.local | staff.eng@uniprint.local | staff.sas@uniprint.local');
    $out('  Admin   : admin@uniprint.local');
    $out('Done.');
}
