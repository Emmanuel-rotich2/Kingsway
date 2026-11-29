<?php

declare(strict_types=1);

namespace App\API\Controllers;

use App\API\Services\MinistryMessageService;
use RuntimeException;

/**
 * Chaplaincy ministry messages — /api/ministry/*.
 *   GET  /api/ministry/today            everyone signed in (staff or parent)
 *   GET  /api/ministry/messages         Chaplain (and School Administrator, Director)
 *   POST /api/ministry/save             {id?, kind, body, ..., action: draft|schedule|share}
 *   POST /api/ministry/{id}/share       share now
 *   POST /api/ministry/{id}/archive     withdraw
 *   POST /api/ministry/process-scheduled  ticker (worker secret)
 */
final class MinistryController extends BaseController
{
    private function svc(): MinistryMessageService
    {
        return new MinistryMessageService(\App\Database\Database::getInstance()->getConnection());
    }

    private function userId(): int
    {
        $u = $_SERVER['auth_user'] ?? $this->user ?? [];
        return (int) ($u['user_id'] ?? $u['id'] ?? 0);
    }

    private function manage(callable $fn, string $msg = 'Done')
    {
        if ($this->userId() <= 0) return $this->unauthorized('Authentication required');
        if (!empty(($_SERVER['auth_user'] ?? [])['parent_id']) || !MinistryMessageService::canManage((array) $this->getUserRoleIds())) {
            return $this->forbidden('Ministry messages are written by the Chaplain.');
        }
        try {
            return $this->success($fn(), $msg);
        } catch (RuntimeException $e) {
            $c = (int) $e->getCode();
            if ($c === 404) return $this->notFound($e->getMessage());
            if ($c === 409) return $this->respond(null, $e->getMessage(), 409, false);
            return $this->badRequest($e->getMessage());
        } catch (\Throwable $e) {
            \App\API\Services\Logger::legacyError('[MinistryController] ' . $e->getMessage());
            return $this->serverError('The message could not be saved.');
        }
    }

    public function getToday($id = null, $data = [], $segments = [])
    {
        if ($this->userId() <= 0) return $this->unauthorized('Authentication required');
        $parent = !empty(($_SERVER['auth_user'] ?? [])['parent_id']);
        try {
            return $this->success($this->svc()->today($parent ? 'parents' : 'staff'));
        } catch (\Throwable $e) {
            \App\API\Services\Logger::legacyError('[MinistryController] today: ' . $e->getMessage());
            return $this->serverError('Today\'s message could not be loaded.');
        }
    }

    public function getMessages($id = null, $data = [], $segments = [])
    {
        return $this->manage(fn () => $this->svc()->list($_GET));
    }

    public function postSave($id = null, $data = [], $segments = [])
    {
        return $this->manage(fn () => $this->svc()->save((array) $data, $this->userId()), 'Saved');
    }

    public function postShare($id = null, $data = [], $segments = [])
    {
        return $this->manage(fn () => $this->svc()->share((int) $id), 'Shared');
    }

    public function postArchive($id = null, $data = [], $segments = [])
    {
        return $this->manage(fn () => $this->svc()->archive((int) $id), 'Withdrawn');
    }

    public function postProcessScheduled($id = null, $data = [], $segments = [])
    {
        $expected = defined('MINISTRY_WORKER_SECRET') ? (string) MINISTRY_WORKER_SECRET : '';
        $provided = $_SERVER['HTTP_X_KINGSWAY_WORKER_SECRET'] ?? '';
        if ($expected === '' || !is_string($provided) || !hash_equals($expected, $provided)) {
            return $this->forbidden('Invalid worker credential');
        }
        try {
            return $this->success($this->svc()->processScheduled(), 'Scheduled messages checked');
        } catch (\Throwable $e) {
            \App\API\Services\Logger::legacyError('[MinistryController] scheduled: ' . $e->getMessage());
            return $this->serverError('Scheduled messages failed');
        }
    }
}
