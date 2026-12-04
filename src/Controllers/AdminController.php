<?php
declare(strict_types=1);

namespace UniPrint\Controllers;

use UniPrint\Core\ApiException;
use UniPrint\Core\Database;
use UniPrint\Core\Request;
use UniPrint\Core\Validator;
use UniPrint\Services\Erp;
use UniPrint\Services\Jobs;
use UniPrint\Services\Notifier;
use UniPrint\Services\Pricing;
use UniPrint\Services\Settings;

/** /api/admin/* — analytics dashboard, ERP (inventory, sales, pricing), CRM (customers, tickets), logs. */
final class AdminController
{
    // ------------------------------------------------------------ Analytics

    /** GET /api/admin/analytics?days=14 */
    public function analytics(Request $r): array
    {
        $days = max(7, min(90, (int) ($r->query['days'] ?? 14)));

        $kpi = Database::one(
            "SELECT
               COALESCE(SUM(CASE WHEN DATE(created_at) = CURDATE() THEN amount END),0) AS revenue_today,
               COALESCE(SUM(CASE WHEN created_at >= CURDATE() - INTERVAL 6 DAY THEN amount END),0) AS revenue_7d,
               COALESCE(SUM(CASE WHEN created_at >= CURDATE() - INTERVAL 6 DAY AND entry_type='sale' THEN 1 END),0) AS sales_7d
             FROM sales_ledger"
        );
        $jobsToday = (int) Database::value('SELECT COUNT(*) FROM print_jobs WHERE DATE(created_at) = CURDATE()');
        $active = (int) Database::value("SELECT COUNT(*) FROM print_jobs WHERE status IN ('queued','printing')");
        $ready = (int) Database::value("SELECT COUNT(*) FROM print_jobs WHERE status = 'ready'");
        $turnaround = Database::value(
            "SELECT ROUND(AVG(TIMESTAMPDIFF(SECOND, queued_at, ready_at)) / 60, 1) FROM print_jobs
              WHERE ready_at IS NOT NULL AND queued_at IS NOT NULL AND ready_at >= CURDATE() - INTERVAL 6 DAY"
        );
        $eco = Database::one(
            "SELECT COALESCE(SUM(total_sides - total_sheets),0) AS saved, COALESCE(SUM(total_sides),0) AS sides
               FROM print_jobs WHERE status IN ('printing','ready','claimed','unclaimed')"
        );
        $students = (int) Database::value("SELECT COUNT(*) FROM users WHERE role = 'student'");
        $rating = Database::value('SELECT ROUND(AVG(rating),2) FROM feedback_tickets WHERE rating IS NOT NULL');

        // Revenue per day (fill missing days with 0 so the chart has no gaps)
        $byDayRows = Database::all(
            "SELECT DATE(created_at) AS d, SUM(amount) AS revenue, SUM(entry_type = 'sale') AS jobs
               FROM sales_ledger WHERE created_at >= CURDATE() - INTERVAL ? DAY GROUP BY DATE(created_at)",
            [$days - 1]
        );
        $map = [];
        foreach ($byDayRows as $row) {
            $map[$row['d']] = $row;
        }
        $byDay = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-$i day"));
            $byDay[] = ['date' => $d, 'revenue' => (float) ($map[$d]['revenue'] ?? 0), 'jobs' => (int) ($map[$d]['jobs'] ?? 0)];
        }

        // Peak hours heatmap: day of week (1=Sun..7=Sat) x hour
        $heat = Database::all(
            "SELECT DAYOFWEEK(created_at) AS dow, HOUR(created_at) AS hr, COUNT(*) AS jobs
               FROM print_jobs WHERE created_at >= CURDATE() - INTERVAL 27 DAY AND status <> 'cancelled'
              GROUP BY dow, hr"
        );

        $modes = Database::all(
            "SELECT color_mode, COUNT(*) AS jobs, SUM(total_sides) AS sides FROM print_jobs
              WHERE status NOT IN ('cancelled','pending_payment') AND created_at >= CURDATE() - INTERVAL ? DAY
              GROUP BY color_mode",
            [$days - 1]
        );
        $stations = Database::all(
            "SELECT s.id, s.name, s.status,
                    COUNT(j.id) AS jobs,
                    COALESCE(SUM(CASE WHEN j.payment_status='paid' THEN j.amount END),0) AS revenue,
                    SUM(j.status IN ('queued','printing')) AS in_queue
               FROM stations s
               LEFT JOIN print_jobs j ON j.station_id = s.id AND j.created_at >= CURDATE() - INTERVAL ? DAY AND j.status <> 'cancelled'
              GROUP BY s.id ORDER BY s.id",
            [$days - 1]
        );
        $departments = Database::all(
            "SELECT COALESCE(u.department, 'Unspecified') AS department, COUNT(j.id) AS jobs, SUM(j.total_sides) AS sides
               FROM print_jobs j JOIN users u ON u.id = j.user_id
              WHERE j.status NOT IN ('cancelled','pending_payment') AND j.created_at >= CURDATE() - INTERVAL ? DAY
              GROUP BY department ORDER BY jobs DESC LIMIT 6",
            [$days - 1]
        );
        $statusCounts = Database::all('SELECT status, COUNT(*) AS jobs FROM print_jobs GROUP BY status');

        return [
            'kpis' => [
                'revenue_today' => (float) $kpi['revenue_today'],
                'revenue_7d' => (float) $kpi['revenue_7d'],
                'sales_7d' => (int) $kpi['sales_7d'],
                'jobs_today' => $jobsToday,
                'in_queue' => $active,
                'awaiting_pickup' => $ready,
                'avg_turnaround_min' => $turnaround !== null ? (float) $turnaround : null,
                'sheets_saved' => (int) $eco['saved'],
                'pages_printed' => (int) $eco['sides'],
                'students' => $students,
                'avg_rating' => $rating !== null ? (float) $rating : null,
            ],
            'revenue_by_day' => $byDay,
            'peak_hours' => array_map(fn ($h) => ['dow' => (int) $h['dow'], 'hour' => (int) $h['hr'], 'jobs' => (int) $h['jobs']], $heat),
            'color_modes' => array_map(fn ($m) => ['mode' => $m['color_mode'], 'jobs' => (int) $m['jobs'], 'sides' => (int) $m['sides']], $modes),
            'stations' => array_map(fn ($s) => ['id' => (int) $s['id'], 'name' => $s['name'], 'status' => $s['status'], 'jobs' => (int) $s['jobs'], 'revenue' => (float) $s['revenue'], 'in_queue' => (int) $s['in_queue']], $stations),
            'departments' => array_map(fn ($d) => ['department' => $d['department'], 'jobs' => (int) $d['jobs'], 'sides' => (int) $d['sides']], $departments),
            'status_counts' => array_column($statusCounts, 'jobs', 'status'),
            'low_stock' => Erp::lowStock(),
        ];
    }

    // ------------------------------------------------------------ ERP: inventory

    /** GET /api/admin/inventory */
    public function inventory(Request $r): array
    {
        $items = Database::all(
            'SELECT i.*, s.name AS station_name, (i.quantity <= i.reorder_level) AS low
               FROM inventory_items i JOIN stations s ON s.id = i.station_id
              ORDER BY s.id, i.kind, i.name'
        );
        foreach ($items as &$it) {
            $it['id'] = (int) $it['id'];
            $it['quantity'] = (int) $it['quantity'];
            $it['reorder_level'] = (int) $it['reorder_level'];
            $it['low'] = (bool) $it['low'];
        }
        $moves = Database::all(
            'SELECT m.id, m.change_qty, m.reason, m.note, m.created_at, i.name AS item_name, s.name AS station_name, j.ref AS job_ref
               FROM stock_movements m
               JOIN inventory_items i ON i.id = m.item_id
               JOIN stations s ON s.id = i.station_id
               LEFT JOIN print_jobs j ON j.id = m.job_id
              ORDER BY m.id DESC LIMIT 40'
        );
        return ['items' => $items, 'recent_movements' => $moves];
    }

    /** POST /api/admin/inventory/{id}/restock { quantity, note } */
    public function restock(Request $r): array
    {
        $d = Validator::check($r->body(), [
            'quantity' => 'required|int|min:-100000|max:100000',
            'note' => 'string|max:160',
        ]);
        if ($d['quantity'] === 0) {
            throw ApiException::validation(['quantity' => 'Quantity cannot be zero.']);
        }
        return ['item' => Erp::restock((int) $r->params['id'], $d['quantity'], $r->userId(), $d['note'] ?? null)];
    }

    /** PATCH /api/admin/inventory/{id} { reorder_level } */
    public function updateItem(Request $r): array
    {
        $d = Validator::check($r->body(), ['reorder_level' => 'required|int|min:0|max:1000000']);
        if (!Database::update('inventory_items', $d, 'id = ?', [(int) $r->params['id']]) && !Database::value('SELECT 1 FROM inventory_items WHERE id = ?', [(int) $r->params['id']])) {
            throw ApiException::notFound('Inventory item not found.');
        }
        return ['item' => Database::one('SELECT * FROM inventory_items WHERE id = ?', [(int) $r->params['id']])];
    }

    // ------------------------------------------------------------ ERP: sales ledger

    /** GET /api/admin/sales?from=YYYY-MM-DD&to=YYYY-MM-DD */
    public function sales(Request $r): array
    {
        $from = $this->date($r->query['from'] ?? date('Y-m-d', strtotime('-6 day')));
        $to = $this->date($r->query['to'] ?? date('Y-m-d'));
        $rows = Database::all(
            'SELECT l.id, l.entry_type, l.amount, l.method, l.color_mode, l.sides, l.created_at, j.ref, s.name AS station_name, u.name AS customer
               FROM sales_ledger l
               JOIN print_jobs j ON j.id = l.job_id
               JOIN stations s ON s.id = l.station_id
               JOIN users u ON u.id = j.user_id
              WHERE DATE(l.created_at) BETWEEN ? AND ?
              ORDER BY l.id DESC LIMIT 500',
            [$from, $to]
        );
        $summary = Database::one(
            "SELECT COALESCE(SUM(amount),0) AS net, COALESCE(SUM(CASE WHEN entry_type='sale' THEN amount END),0) AS gross,
                    COALESCE(SUM(CASE WHEN entry_type='refund' THEN amount END),0) AS refunds,
                    COALESCE(SUM(CASE WHEN method='cash' AND entry_type='sale' THEN amount END),0) AS cash,
                    COALESCE(SUM(CASE WHEN method='gcash' AND entry_type='sale' THEN amount END),0) AS gcash
               FROM sales_ledger WHERE DATE(created_at) BETWEEN ? AND ?",
            [$from, $to]
        );
        return ['from' => $from, 'to' => $to, 'summary' => array_map('floatval', $summary), 'entries' => $rows];
    }

    // ------------------------------------------------------------ Pricing

    /** PUT /api/admin/pricing { rates: { A4: { bw, color }, ... }, fees: { staple, spiral, rush, bulk_min_sides, bulk_discount_pct } } */
    public function updatePricing(Request $r): array
    {
        $b = $r->body();
        $errors = [];
        foreach (($b['rates'] ?? []) as $size => $pair) {
            foreach (['bw', 'color'] as $c) {
                if (!isset($pair[$c])) {
                    continue;
                }
                if (!in_array($size, Pricing::SIZES, true) || !is_numeric($pair[$c]) || $pair[$c] < 0 || $pair[$c] > 1000) {
                    $errors["rates.$size.$c"] = 'Enter a price between 0 and 1000.';
                }
            }
        }
        $feeKeys = ['staple' => 'fee_staple', 'spiral' => 'fee_spiral', 'rush' => 'fee_rush', 'bulk_min_sides' => 'bulk_min_sides', 'bulk_discount_pct' => 'bulk_discount_pct'];
        foreach (($b['fees'] ?? []) as $k => $v) {
            if (!isset($feeKeys[$k]) || !is_numeric($v) || $v < 0 || ($k === 'bulk_discount_pct' && $v > 90) || $v > 100000) {
                $errors["fees.$k"] = 'Invalid value.';
            }
        }
        if ($errors) {
            throw ApiException::validation($errors);
        }
        Database::transaction(function () use ($b, $feeKeys) {
            foreach (($b['rates'] ?? []) as $size => $pair) {
                foreach (['bw', 'color'] as $c) {
                    if (isset($pair[$c])) {
                        Database::query(
                            'INSERT INTO pricing_rules (paper_size, color, price_per_side) VALUES (?, ?, ?)
                             ON DUPLICATE KEY UPDATE price_per_side = VALUES(price_per_side)',
                            [$size, $c, round((float) $pair[$c], 2)]
                        );
                    }
                }
            }
            foreach (($b['fees'] ?? []) as $k => $v) {
                Settings::set($feeKeys[$k], (string) $v);
            }
        });
        return ['rates' => Pricing::rates(), 'fees' => Pricing::fees()];
    }

    // ------------------------------------------------------------ CRM: customers

    /** GET /api/admin/customers?search= */
    public function customers(Request $r): array
    {
        $search = trim((string) ($r->query['search'] ?? ''));
        $params = [];
        $where = "u.role = 'student'";
        if ($search !== '') {
            $where .= ' AND (u.name LIKE ? OR u.email LIKE ? OR u.student_no LIKE ?)';
            $like = '%' . $search . '%';
            $params = [$like, $like, $like];
        }
        $rows = Database::all(
            "SELECT u.id, u.name, u.email, u.student_no, u.department, u.created_at, u.last_login_at,
                    COUNT(j.id) AS jobs,
                    COALESCE(SUM(CASE WHEN j.payment_status = 'paid' THEN j.amount END),0) AS total_spent,
                    MAX(j.created_at) AS last_job_at
               FROM users u LEFT JOIN print_jobs j ON j.user_id = u.id AND j.status <> 'cancelled'
              WHERE $where
              GROUP BY u.id ORDER BY total_spent DESC, u.id DESC LIMIT 200",
            $params
        );
        return ['customers' => array_map(fn ($c) => ['id' => (int) $c['id'], 'jobs' => (int) $c['jobs'], 'total_spent' => (float) $c['total_spent']] + $c, $rows)];
    }

    /** GET /api/admin/customers/{id} — profile + interaction timeline (jobs and feedback). */
    public function customer(Request $r): array
    {
        $id = (int) $r->params['id'];
        $user = AuthController::userById($id);
        if (!$user || $user['role'] !== 'student') {
            throw ApiException::notFound('Customer not found.');
        }
        $jobs = Database::all(
            'SELECT j.ref, j.title, j.status, j.amount, j.payment_method, j.payment_status, j.total_sides, j.created_at, s.name AS station_name
               FROM print_jobs j JOIN stations s ON s.id = j.station_id WHERE j.user_id = ? ORDER BY j.id DESC LIMIT 100',
            [$id]
        );
        $tickets = Database::all('SELECT id, subject, message, rating, status, admin_reply, created_at FROM feedback_tickets WHERE user_id = ? ORDER BY id DESC', [$id]);

        $timeline = [];
        foreach ($jobs as $j) {
            $timeline[] = ['type' => 'job', 'at' => $j['created_at'], 'title' => "{$j['ref']}: {$j['title']}", 'detail' => (Jobs::LABELS[$j['status']] ?? $j['status']) . ", ₱{$j['amount']} at {$j['station_name']}"];
        }
        foreach ($tickets as $t) {
            $timeline[] = ['type' => 'feedback', 'at' => $t['created_at'], 'title' => $t['subject'], 'detail' => ($t['rating'] ? str_repeat('★', (int) $t['rating']) . ' ' : '') . ucfirst($t['status'])];
        }
        usort($timeline, fn ($a, $b) => strcmp($b['at'], $a['at']));

        $totals = Database::one(
            "SELECT COUNT(*) AS jobs, COALESCE(SUM(CASE WHEN payment_status='paid' THEN amount END),0) AS spent,
                    COALESCE(SUM(total_sides),0) AS sides FROM print_jobs WHERE user_id = ? AND status <> 'cancelled'",
            [$id]
        );
        return [
            'customer' => $user,
            'totals' => ['jobs' => (int) $totals['jobs'], 'spent' => (float) $totals['spent'], 'pages' => (int) $totals['sides']],
            'jobs' => $jobs,
            'tickets' => $tickets,
            'timeline' => $timeline,
        ];
    }

    // ------------------------------------------------------------ CRM: feedback tickets

    /** GET /api/admin/tickets?status=open */
    public function tickets(Request $r): array
    {
        $status = $r->query['status'] ?? '';
        $params = [];
        $where = '1=1';
        if (in_array($status, ['open', 'replied', 'closed'], true)) {
            $where = 't.status = ?';
            $params[] = $status;
        }
        $rows = Database::all(
            "SELECT t.*, u.name AS customer_name, u.email AS customer_email, j.ref AS job_ref
               FROM feedback_tickets t JOIN users u ON u.id = t.user_id LEFT JOIN print_jobs j ON j.id = t.job_id
              WHERE $where ORDER BY (t.status = 'open') DESC, t.id DESC LIMIT 200",
            $params
        );
        return ['tickets' => $rows];
    }

    /** POST /api/admin/tickets/{id}/reply { reply, status } — the student gets an in-app notification and an email. */
    public function replyTicket(Request $r): array
    {
        $d = Validator::check($r->body(), [
            'reply'  => 'required|string|min:2|max:2000',
            'status' => 'in:replied,closed',
        ]);
        $ticket = Database::one('SELECT * FROM feedback_tickets WHERE id = ?', [(int) $r->params['id']]);
        if (!$ticket) {
            throw ApiException::notFound('Ticket not found.');
        }
        Database::update('feedback_tickets', [
            'admin_reply' => $d['reply'],
            'status' => $d['status'] ?? 'replied',
            'replied_by' => $r->userId(),
            'replied_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$ticket['id']]);

        Notifier::notify((int) $ticket['user_id'], 'UniPrint replied to your feedback', mb_substr($d['reply'], 0, 280), '/app/profile.html#feedback', [
            'template' => 'feedback_reply',
            'subject' => 'Re: ' . $ticket['subject'],
            'html' => '<p style="color:#5D6474;margin:0 0 6px">You wrote:</p><blockquote style="margin:0 0 16px;padding:10px 14px;border-left:3px solid #E3E7EE;color:#555">'
                . nl2br(htmlspecialchars($ticket['message'])) . '</blockquote><p style="margin:0 0 6px;color:#5D6474">Our reply:</p><p style="line-height:1.55">'
                . nl2br(htmlspecialchars($d['reply'])) . '</p>',
        ]);
        return ['ticket' => Database::one('SELECT * FROM feedback_tickets WHERE id = ?', [$ticket['id']])];
    }

    // ------------------------------------------------------------ Stations & logs

    /** GET /api/admin/stations */
    public function stations(Request $r): array
    {
        $rows = Database::all('SELECT * FROM stations ORDER BY id');
        $staff = Database::all("SELECT id, name, email, station_id FROM users WHERE role = 'staff' ORDER BY name");
        return ['stations' => array_map(fn ($s) => CatalogController::presentStation($s), $rows), 'staff' => $staff];
    }

    /** PATCH /api/admin/stations/{id} */
    public function updateStation(Request $r): array
    {
        $d = Validator::check($r->body(), [
            'name' => 'string|min:2|max:80',
            'location' => 'string|max:120',
            'status' => 'in:open,closed,out_of_paper,maintenance',
            'status_note' => 'string|max:160',
            'color_capable' => 'bool',
            'pages_per_minute' => 'int|min:1|max:200',
        ]);
        $id = (int) $r->params['id'];
        if (!Database::value('SELECT 1 FROM stations WHERE id = ?', [$id])) {
            throw ApiException::notFound('Station not found.');
        }
        if (isset($d['color_capable'])) {
            $d['color_capable'] = (int) $d['color_capable'];
        }
        if ($d) {
            Database::update('stations', $d, 'id = ?', [$id]);
        }
        return ['station' => CatalogController::presentStation(Database::one('SELECT * FROM stations WHERE id = ?', [$id]))];
    }

    /** GET /api/admin/logs — recent API requests and emails (great for demonstrating the API live). */
    public function logs(Request $r): array
    {
        return [
            'requests' => Database::all('SELECT id, method, path, status_code, user_id, duration_ms, created_at FROM request_log ORDER BY id DESC LIMIT 60'),
            'emails' => Database::all('SELECT id, to_email, subject, template, status, error, created_at FROM email_log ORDER BY id DESC LIMIT 40'),
        ];
    }

    private function date(string $value): string
    {
        $d = \DateTime::createFromFormat('Y-m-d', $value);
        if (!$d) {
            throw ApiException::validation(['date' => 'Use the format YYYY-MM-DD.']);
        }
        return $d->format('Y-m-d');
    }
}
