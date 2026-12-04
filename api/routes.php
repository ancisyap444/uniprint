<?php
/**
 * UniPrint REST API — route table.
 * Format: $router->METHOD(path, [Controller::class, 'method'], allowed roles)
 *   []  = public     ['*'] = any signed-in user     ['student'] / ['staff','admin'] = role-restricted
 */
declare(strict_types=1);

use UniPrint\Controllers\AdminController;
use UniPrint\Controllers\AuthController;
use UniPrint\Controllers\CatalogController;
use UniPrint\Controllers\FeedbackController;
use UniPrint\Controllers\FileController;
use UniPrint\Controllers\JobController;
use UniPrint\Controllers\NotificationController;
use UniPrint\Controllers\StaffController;
use UniPrint\Controllers\WebhookController;
use UniPrint\Core\Router;

$router = new Router();
$student = ['student'];
$staff = ['staff', 'admin'];
$admin = ['admin'];
$any = ['*'];

// ---- Public -------------------------------------------------------------
$router->get('/api/health',          [CatalogController::class, 'health']);
$router->get('/api/config',          [CatalogController::class, 'config']);
$router->get('/api/stations',        [CatalogController::class, 'stations']);
$router->get('/api/pricing',         [CatalogController::class, 'pricing']);
$router->post('/api/quotes',         [CatalogController::class, 'quote']);
$router->get('/api/stats/eco',       [CatalogController::class, 'eco']);

// ---- Authentication -----------------------------------------------------
$router->post('/api/auth/register',  [AuthController::class, 'register']);
$router->post('/api/auth/login',     [AuthController::class, 'login']);
$router->post('/api/auth/google',    [AuthController::class, 'google']);
$router->get('/api/auth/me',         [AuthController::class, 'me'], $any);
$router->patch('/api/auth/me',       [AuthController::class, 'updateMe'], $any);

// ---- Student: files, jobs, payments ------------------------------------
$router->post('/api/files',                        [FileController::class, 'upload'], $student);
$router->post('/api/jobs',                         [JobController::class, 'create'], $student);
$router->get('/api/jobs',                          [JobController::class, 'index'], $student);
$router->get('/api/jobs/{ref}',                    [JobController::class, 'show'], $any);
$router->post('/api/jobs/{ref}/cancel',            [JobController::class, 'cancel'], $student);
$router->post('/api/jobs/{ref}/checkout',          [JobController::class, 'checkout'], $student);
$router->post('/api/jobs/{ref}/verify-payment',    [JobController::class, 'verifyPayment'], $student);
$router->post('/api/jobs/{ref}/simulate-payment',  [JobController::class, 'simulatePayment'], $student);
$router->post('/api/jobs/{ref}/reprint',           [JobController::class, 'reprint'], $student);
$router->get('/api/jobs/{ref}/qr',                 [JobController::class, 'qr'], $student);
$router->get('/api/me/stats',                      [JobController::class, 'myStats'], $student);

// ---- Notifications & feedback ------------------------------------------
$router->get('/api/notifications',                 [NotificationController::class, 'index'], $any);
$router->patch('/api/notifications/{id}/read',     [NotificationController::class, 'markRead'], $any);
$router->post('/api/notifications/read-all',       [NotificationController::class, 'markAllRead'], $any);
$router->post('/api/feedback',                     [FeedbackController::class, 'create'], $student);
$router->get('/api/feedback',                      [FeedbackController::class, 'index'], $student);

// ---- Staff console -------------------------------------------------------
$router->get('/api/staff/queue',                   [StaffController::class, 'queue'], $staff);
$router->patch('/api/staff/jobs/{ref}/status',     [StaffController::class, 'updateStatus'], $staff);
$router->get('/api/staff/jobs/{ref}/file',         [StaffController::class, 'file'], $staff);
$router->post('/api/staff/scan',                   [StaffController::class, 'scan'], $staff);
$router->post('/api/staff/claim',                  [StaffController::class, 'claim'], $staff);
$router->patch('/api/staff/station',               [StaffController::class, 'updateStation'], $staff);

// ---- Admin: analytics, ERP, CRM ----------------------------------------
$router->get('/api/admin/analytics',               [AdminController::class, 'analytics'], $admin);
$router->get('/api/admin/inventory',               [AdminController::class, 'inventory'], $admin);
$router->post('/api/admin/inventory/{id}/restock', [AdminController::class, 'restock'], $admin);
$router->patch('/api/admin/inventory/{id}',        [AdminController::class, 'updateItem'], $admin);
$router->get('/api/admin/sales',                   [AdminController::class, 'sales'], $admin);
$router->put('/api/admin/pricing',                 [AdminController::class, 'updatePricing'], $admin);
$router->get('/api/admin/customers',               [AdminController::class, 'customers'], $admin);
$router->get('/api/admin/customers/{id}',          [AdminController::class, 'customer'], $admin);
$router->get('/api/admin/tickets',                 [AdminController::class, 'tickets'], $admin);
$router->post('/api/admin/tickets/{id}/reply',     [AdminController::class, 'replyTicket'], $admin);
$router->get('/api/admin/stations',                [AdminController::class, 'stations'], $admin);
$router->patch('/api/admin/stations/{id}',         [AdminController::class, 'updateStation'], $admin);
$router->get('/api/admin/logs',                    [AdminController::class, 'logs'], $admin);

// ---- Incoming webhooks (verified by signature, not JWT) -----------------
$router->post('/api/webhooks/paymongo',            [WebhookController::class, 'paymongo']);

return $router;
