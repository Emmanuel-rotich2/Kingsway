<?php

declare(strict_types=1);

namespace App\API\Controllers;

use App\API\Services\IncidentTicketService;
use RuntimeException;

/**
 * Incident tickets — /api/tickets/*. Staff and parents open tickets and
 * follow them; the people a ticket is routed to (and the School
 * Administrator / Director, or the System Administrator for system tickets)
 * handle it. Every rule lives in IncidentTicketService; this controller only
 * builds the actor and maps errors.
 *
 *   GET  /api/tickets/meta                  categories, who it goes to, my abilities
 *   GET  /api/tickets/list?view=&status=&q= tickets I may see
 *   GET  /api/tickets/ticket/{id}           one ticket with its timeline
 *   GET  /api/tickets/learners?q=           learner search (staff)
 *   POST /api/tickets/create                open a ticket
 *   POST /api/tickets/{id}/reply            {body, internal}
 *   POST /api/tickets/{id}/assign           {user_id | department_id, note}
 *   POST /api/tickets/{id}/status           {status, note}
 *   POST /api/tickets/{id}/resolve          {resolution}
 *   POST /api/tickets/{id}/reopen           {reason}
 *   POST /api/tickets/{id}/close
 *   POST /api/tickets/{id}/cancel           {reason}
 *   POST /api/tickets/process-sla           ticker (worker secret)
 */
final class TicketsController extends BaseController
{
    private ?IncidentTicketService $svc = null;

    private function svc(): IncidentTicketService
    {
        return $this->svc ??= new IncidentTicketService(\App\Database\Database::getInstance()->getConnection());
    }

    private function actor(): ?array
    {
        $user = $_SERVER['auth_user'] ?? $this->user ?? [];
        $userId = (int) ($user['user_id'] ?? $user['id'] ?? 0);
        if ($userId <= 0) return null;
        $parentId = (int) ($user['parent_id'] ?? 0);
        $staffId = 0;
        if (!$parentId) {
            try {
                $staffId = (int) \App\API\Services\StaffRecordsService::staffIdForUserId(\App\Database\Database::getInstance()->getConnection(), $userId);
            } catch (\Throwable) {
                $staffId = 0;
            }
        }
        return $this->svc()->actor([
            'user_id' => $userId,
            'role_ids' => $parentId ? [] : (array) $this->getUserRoleIds(),
            'type' => $parentId ? 'parent' : 'staff',
            'staff_id' => $staffId ?: null,
            'parent_id' => $parentId ?: null,
        ]);
    }

    private function run(callable $fn, string $message = 'Done')
    {
        $a = $this->actor();
        if (!$a) return $this->unauthorized('Sign in to use tickets.');
        try {
            return $this->success($fn($a), $message);
        } catch (RuntimeException $e) {
            $code = (int) $e->getCode();
            if ($code === 404) return $this->notFound($e->getMessage());
            if ($code === 403) return $this->forbidden($e->getMessage());
            if ($code === 409) return $this->respond(null, $e->getMessage(), 409, false);
            return $this->badRequest($e->getMessage());
        } catch (\Throwable $e) {
            \App\API\Services\Logger::legacyError('[TicketsController] ' . $e->getMessage());
            return $this->serverError('The ticket could not be processed. Try again.');
        }
    }

    public function getMeta($id = null, $data = [], $segments = [])
    {
        return $this->run(fn ($a) => $this->svc()->meta($a));
    }

    public function getList($id = null, $data = [], $segments = [])
    {
        return $this->run(fn ($a) => $this->svc()->list($a, $_GET));
    }

    public function getTicket($id = null, $data = [], $segments = [])
    {
        return $this->run(fn ($a) => $this->svc()->get((int) $id, $a));
    }

    public function getLearners($id = null, $data = [], $segments = [])
    {
        return $this->run(function ($a) {
            if ($a['is_parent']) return ['learners' => $this->svc()->meta($a)['learners']];
            return ['learners' => $this->svc()->searchLearners((string) ($_GET['q'] ?? ''))];
        });
    }

    public function postCreate($id = null, $data = [], $segments = [])
    {
        return $this->run(fn ($a) => $this->svc()->create((array) $data, $a), 'Ticket opened');
    }

    public function postReply($id = null, $data = [], $segments = [])
    {
        return $this->run(fn ($a) => $this->svc()->reply((int) $id, (string) ($data['body'] ?? ''), !empty($data['internal']), $a), 'Reply added');
    }

    public function postAssign($id = null, $data = [], $segments = [])
    {
        return $this->run(fn ($a) => $this->svc()->assign((int) $id, (array) $data, $a), 'Ticket assigned');
    }

    public function postStatus($id = null, $data = [], $segments = [])
    {
        return $this->run(fn ($a) => $this->svc()->setStatus((int) $id, (string) ($data['status'] ?? ''), isset($data['note']) ? (string) $data['note'] : null, $a), 'Status updated');
    }

    public function postResolve($id = null, $data = [], $segments = [])
    {
        return $this->run(fn ($a) => $this->svc()->resolve((int) $id, (string) ($data['resolution'] ?? ''), $a), 'Ticket resolved');
    }

    public function postReopen($id = null, $data = [], $segments = [])
    {
        return $this->run(fn ($a) => $this->svc()->reopen((int) $id, (string) ($data['reason'] ?? ''), $a), 'Ticket reopened');
    }

    public function postClose($id = null, $data = [], $segments = [])
    {
        return $this->run(fn ($a) => $this->svc()->close((int) $id, $a), 'Ticket closed');
    }

    public function postCancel($id = null, $data = [], $segments = [])
    {
        return $this->run(fn ($a) => $this->svc()->cancel((int) $id, (string) ($data['reason'] ?? ''), $a), 'Ticket withdrawn');
    }

    /** Ticker: escalate tickets past their response time. */
    public function postProcessSla($id = null, $data = [], $segments = [])
    {
        $expected = defined('TICKETS_WORKER_SECRET') ? (string) TICKETS_WORKER_SECRET : '';
        $provided = $_SERVER['HTTP_X_KINGSWAY_WORKER_SECRET'] ?? '';
        if ($expected === '' || !is_string($provided) || !hash_equals($expected, $provided)) {
            return $this->forbidden('Invalid worker credential');
        }
        try {
            return $this->success($this->svc()->processSla(), 'Ticket response times checked');
        } catch (\Throwable $e) {
            \App\API\Services\Logger::legacyError('[TicketsController] SLA worker failed: ' . $e->getMessage());
            return $this->serverError('Ticket response time check failed');
        }
    }
}
