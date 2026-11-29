<?php

declare(strict_types=1);

namespace App\API\Controllers;

use App\API\Services\HouseholdService;
use RuntimeException;

/**
 * Households (Family Groups) — /api/households/*.
 * System Administrator, Director and School Administrator.
 *
 *   GET  /api/households/list?search=&portal=on|off&shape=shared|no_learner|requests
 *   GET  /api/households/{id}/detail
 *   GET  /api/households/search?kind=parent|learner&q=
 *   GET  /api/households/phone-requests?status=pending|approved|rejected|all
 *   POST /api/households/create            {name, parent_ids[], student_ids[]}
 *   POST /api/households/{id}/rename       {name}
 *   POST /api/households/{id}/add-parent   {parent_id}
 *   POST /api/households/{id}/remove-parent {parent_id}
 *   POST /api/households/{id}/add-learner  {student_id}
 *   POST /api/households/{id}/remove-learner {student_id}
 *   POST /api/households/{id}/merge        {source_id}  (source is merged into {id})
 *   POST /api/households/{id}/portal       {enabled, holder_parent_id?, password?}
 *   POST /api/households/{requestId}/approve-phone-change {note?}
 *   POST /api/households/{requestId}/reject-phone-change  {note}
 */
final class HouseholdsController extends BaseController
{
    private function svc(): HouseholdService
    {
        return new HouseholdService(\App\Database\Database::getInstance()->getConnection());
    }

    private function userId(): int
    {
        $u = $_SERVER['auth_user'] ?? $this->user ?? [];
        return (int) ($u['user_id'] ?? $u['id'] ?? 0);
    }

    private function run(callable $fn, string $msg = 'Done')
    {
        if ($this->userId() <= 0) return $this->unauthorized('Authentication required');
        if (!empty(($_SERVER['auth_user'] ?? [])['parent_id']) || !HouseholdService::canManage((array) $this->getUserRoleIds())) {
            return $this->forbidden('Households are arranged by the School Administrator.');
        }
        try {
            return $this->success($fn($this->svc()), $msg);
        } catch (RuntimeException $e) {
            $c = (int) $e->getCode();
            if ($c === 404) return $this->notFound($e->getMessage());
            if ($c === 409) return $this->respond(null, $e->getMessage(), 409, false);
            if ($c === 403) return $this->forbidden($e->getMessage());
            return $this->badRequest($e->getMessage());
        } catch (\Throwable $e) {
            \App\API\Services\Logger::legacyError('[HouseholdsController] ' . $e->getMessage());
            return $this->serverError('The household could not be updated.');
        }
    }

    private function need($id): int
    {
        $id = (int) $id;
        if ($id <= 0) throw new RuntimeException('Household id required', 400);
        return $id;
    }

    public function getList($id = null, $data = [], $segments = [])
    {
        return $this->run(fn (HouseholdService $s) => $s->listHouseholds($_GET));
    }

    public function getDetail($id = null, $data = [], $segments = [])
    {
        return $this->run(fn (HouseholdService $s) => $s->detail($this->need($id)));
    }

    public function getSearch($id = null, $data = [], $segments = [])
    {
        return $this->run(fn (HouseholdService $s) => $s->search((string) ($_GET['kind'] ?? 'parent'), (string) ($_GET['q'] ?? '')));
    }

    public function getPhoneRequests($id = null, $data = [], $segments = [])
    {
        return $this->run(fn (HouseholdService $s) => $s->requests(['status' => (string) ($_GET['status'] ?? 'pending')]));
    }

    public function postCreate($id = null, $data = [], $segments = [])
    {
        return $this->run(fn (HouseholdService $s) => $s->create(
            (string) ($data['name'] ?? ''),
            (array) ($data['parent_ids'] ?? []),
            (array) ($data['student_ids'] ?? []),
            $this->userId()
        ), 'Household created');
    }

    public function postRename($id = null, $data = [], $segments = [])
    {
        return $this->run(fn (HouseholdService $s) => $s->rename($this->need($id), (string) ($data['name'] ?? ''), $this->userId()), 'Renamed');
    }

    public function postAddParent($id = null, $data = [], $segments = [])
    {
        return $this->run(fn (HouseholdService $s) => $s->addParent($this->need($id), (int) ($data['parent_id'] ?? 0), $this->userId()), 'Parent added');
    }

    public function postRemoveParent($id = null, $data = [], $segments = [])
    {
        return $this->run(fn (HouseholdService $s) => $s->removeParent($this->need($id), (int) ($data['parent_id'] ?? 0), $this->userId()), 'Parent moved to a household of their own');
    }

    public function postAddLearner($id = null, $data = [], $segments = [])
    {
        return $this->run(fn (HouseholdService $s) => $s->addLearner($this->need($id), (int) ($data['student_id'] ?? 0), $this->userId()), 'Learner added');
    }

    public function postRemoveLearner($id = null, $data = [], $segments = [])
    {
        return $this->run(fn (HouseholdService $s) => $s->removeLearner($this->need($id), (int) ($data['student_id'] ?? 0), $this->userId()), 'Learner removed');
    }

    public function postMerge($id = null, $data = [], $segments = [])
    {
        return $this->run(fn (HouseholdService $s) => $s->merge($this->need($id), (int) ($data['source_id'] ?? 0), $this->userId()), 'Households merged');
    }

    public function postPortal($id = null, $data = [], $segments = [])
    {
        return $this->run(fn (HouseholdService $s) => $s->setPortal(
            $this->need($id),
            !empty($data['enabled']),
            (int) ($data['holder_parent_id'] ?? 0),
            (string) ($data['password'] ?? ''),
            $this->userId()
        ), !empty($data['enabled']) ? 'Portal access on' : 'Portal access off');
    }

    public function postApprovePhoneChange($id = null, $data = [], $segments = [])
    {
        return $this->run(fn (HouseholdService $s) => $s->approvePhoneChange($this->need($id), $this->userId(), (string) ($data['note'] ?? '')), 'Phone number updated');
    }

    public function postRejectPhoneChange($id = null, $data = [], $segments = [])
    {
        return $this->run(fn (HouseholdService $s) => $s->rejectPhoneChange($this->need($id), $this->userId(), (string) ($data['note'] ?? '')), 'Request declined');
    }
}
