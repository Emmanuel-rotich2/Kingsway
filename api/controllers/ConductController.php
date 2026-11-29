<?php

declare(strict_types=1);

namespace App\API\Controllers;

use App\API\Services\DisciplineReportService;
use RuntimeException;

/**
 * Report indiscipline — /api/conduct/*. Any staff member reports a case
 * about a learner or a staff member and follows its status; the case goes to
 * the Deputy Head (Discipline). Managing cases stays on discipline_cases /
 * staff_discipline (Deputy Head (Discipline) manages; Director, School
 * Administrator and Headteacher read).
 *
 *   GET  /api/conduct/meta        kinds of case, staff list, my abilities
 *   GET  /api/conduct/learners?q= learner search
 *   GET  /api/conduct/my-reports  what I reported, with its status
 *   POST /api/conduct/report      {about: learner|staff, ...}
 */
final class ConductController extends BaseController
{
    private function svc(): DisciplineReportService
    {
        return new DisciplineReportService(\App\Database\Database::getInstance()->getConnection());
    }

    private function staffUser(): ?int
    {
        $u = $_SERVER['auth_user'] ?? $this->user ?? [];
        $id = (int) ($u['user_id'] ?? $u['id'] ?? 0);
        if ($id <= 0 || !empty($u['parent_id'])) return null;
        try {
            $staff = \App\API\Services\StaffRecordsService::staffIdForUserId(\App\Database\Database::getInstance()->getConnection(), $id);
        } catch (\Throwable) {
            $staff = 0;
        }
        return $staff ? $id : null;
    }

    public function getMeta($id = null, $data = [], $segments = [])
    {
        $uid = $this->staffUser();
        if (!$uid) return $this->forbidden('Only staff members can report indiscipline.');
        $svc = $this->svc();
        return $this->success($svc->meta((array) $this->getUserRoleIds()) + ['staff' => $svc->staffOptions($uid)]);
    }

    public function getLearners($id = null, $data = [], $segments = [])
    {
        if (!$this->staffUser()) return $this->forbidden('Only staff members can report indiscipline.');
        $t = new \App\API\Services\IncidentTicketService(\App\Database\Database::getInstance()->getConnection());
        return $this->success(['learners' => $t->searchLearners((string) ($_GET['q'] ?? ''))]);
    }

    public function getMyReports($id = null, $data = [], $segments = [])
    {
        $uid = $this->staffUser();
        if (!$uid) return $this->forbidden('Only staff members can report indiscipline.');
        return $this->success(['reports' => $this->svc()->myReports($uid)]);
    }

    public function postReport($id = null, $data = [], $segments = [])
    {
        $uid = $this->staffUser();
        if (!$uid) return $this->forbidden('Only staff members can report indiscipline.');
        try {
            return $this->success($this->svc()->report((array) $data, $uid), 'Case reported');
        } catch (RuntimeException | \InvalidArgumentException $e) {
            return $this->badRequest($e->getMessage());
        } catch (\Throwable $e) {
            \App\API\Services\Logger::legacyError('[ConductController] ' . $e->getMessage());
            return $this->serverError('The case could not be reported. Try again.');
        }
    }
}
