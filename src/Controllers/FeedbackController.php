<?php
declare(strict_types=1);

namespace UniPrint\Controllers;

use UniPrint\Core\ApiException;
use UniPrint\Core\Database;
use UniPrint\Core\Request;
use UniPrint\Core\Response;
use UniPrint\Core\Validator;

/** /api/feedback — students send feedback; each message becomes a CRM ticket. */
final class FeedbackController
{
    public function create(Request $r): Response
    {
        $d = Validator::check($r->body(), [
            'subject' => 'required|string|min:3|max:120',
            'message' => 'required|string|min:5|max:2000',
            'rating'  => 'int|min:1|max:5',
            'job_ref' => 'string|max:12',
        ]);
        $jobId = null;
        if (!empty($d['job_ref'])) {
            $jobId = Database::value('SELECT id FROM print_jobs WHERE ref = ? AND user_id = ?', [$d['job_ref'], $r->userId()]);
            if (!$jobId) {
                throw ApiException::validation(['job_ref' => 'That job reference is not one of yours.']);
            }
        }
        $id = Database::insert('feedback_tickets', [
            'user_id' => $r->userId(),
            'job_id' => $jobId,
            'subject' => $d['subject'],
            'message' => $d['message'],
            'rating' => $d['rating'] ?? null,
        ]);
        return Response::created(['ticket' => $this->find($id, $r->userId())]);
    }

    public function index(Request $r): array
    {
        $rows = Database::all(
            'SELECT t.id, t.subject, t.message, t.rating, t.status, t.admin_reply, t.replied_at, t.created_at, j.ref AS job_ref
               FROM feedback_tickets t LEFT JOIN print_jobs j ON j.id = t.job_id
              WHERE t.user_id = ? ORDER BY t.id DESC',
            [$r->userId()]
        );
        return ['tickets' => $rows];
    }

    private function find(int $id, int $userId): array
    {
        return Database::one(
            'SELECT t.id, t.subject, t.message, t.rating, t.status, t.admin_reply, t.replied_at, t.created_at, j.ref AS job_ref
               FROM feedback_tickets t LEFT JOIN print_jobs j ON j.id = t.job_id
              WHERE t.id = ? AND t.user_id = ?',
            [$id, $userId]
        );
    }
}
