<?php

declare(strict_types=1);

namespace App\API\Services;

use App\API\Includes\FileLogger;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Households: one family, one portal account.
 *
 * A household is a named family. Every parent belongs to exactly one
 * household; a learner can belong to one or more (separated parents). The
 * rule the whole system relies on: every parent of a household is linked in
 * student_parents to every learner of that household, so each parent sees
 * every child (portal, fee statements, messages), and a parent sees no
 * learner outside their household.
 *
 * The household signs in to the parent portal as ONE account
 * (households.user_id): any phone of any of its parents, the household
 * password, then a code sent to the phone that was typed.
 *
 * Automatic grouping: a parent who shares a phone number with a parent of
 * another household joins that household - unless the school has arranged
 * either household (managed = 1). What the school arranges always wins.
 *
 * Reads are simple keyed reads on the primary database: the read models can
 * be a minute behind and a change must act on what is there now.
 * Errors meant for the user are RuntimeException (code 400/404/409).
 */
final class HouseholdService
{
    public const PARENT_ROLE_ID = 73;
    /** Automatic grouping never builds a household bigger than this. */
    public const AUTO_MAX_PARENTS = 6;
    /** School roles that arrange households: System Administrator, Director, School Administrator. */
    public const MANAGE_ROLES = [2, 3, 4];

    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public static function canManage(array $roleIds): bool
    {
        return (bool) array_intersect(array_map('intval', $roleIds), self::MANAGE_ROLES);
    }

    // =====================================================================
    // Hooks - called by every code path that links parents or edits phones.
    // They never throw: the change that called them has already succeeded.
    // =====================================================================

    /** A learner was linked to a parent: the learner joins the parent's household. */
    public function afterLinkCreated(int $parentId, int $studentId): void
    {
        $this->quietly('after_link_created', ['parent_id' => $parentId, 'student_id' => $studentId], function () use ($parentId, $studentId) {
            // One household = one family: a phone belongs to one household, and
            // two parents of one learner are one household. Every parent of the
            // household sees (and can pay for) every learner of it; the parent
            // entered for the learner stays its primary contact (the record of
            // who brought the child). The school administrator rearranges
            // households in Family Groups.
            $hh = $this->ensureHousehold($parentId);
            $current = $this->householdOfLearner($studentId);
            if ($current > 0 && $current !== $hh) {
                // The learner's other parent is in another household: both are
                // this learner's parents, so it is one family, unless the
                // school arranged either household by hand.
                if (!$this->isManaged($current) && !$this->isManaged($hh)) {
                    $this->mergeRows($current, $hh, null);
                    $this->journal('household_auto_grouped', ['parent_id' => $parentId, 'household_id' => $current, 'reason' => 'second parent of a learner']);
                } else {
                    $this->journal('household_auto_group_skipped', ['parent_id' => $parentId, 'student_id' => $studentId, 'reason' => 'learner stays in its arranged household', 'household_id' => $current], 'warning');
                }
            } elseif ($current === 0) {
                $this->addLearnerRow($hh, $studentId, null);
            }
            $this->autoGroup($parentId);
            $this->linkMembers($this->householdOf($parentId));
        });
    }

    /**
     * A learner admitted from an application joins the family the
     * application belongs to: the household recorded on the application (an
     * existing family applying through the parent portal, or the family name
     * quoted), else the applying parent's household. Every parent of that
     * family then sees and can pay for the learner. Never throws.
     */
    public function placeAdmittedLearner(int $studentId, ?int $parentId, ?int $householdId): void
    {
        $this->quietly('place_admitted_learner', ['student_id' => $studentId, 'household_id' => $householdId], function () use ($studentId, $parentId, $householdId) {
            if ($householdId !== null && $householdId > 0 && $this->householdExists($householdId)) {
                $this->addLearnerRow($householdId, $studentId, null);
                $this->linkMembers($householdId);
                $this->journal('household_learner_admitted', ['household_id' => $householdId, 'student_id' => $studentId]);
                return;
            }
            if ($parentId !== null && $parentId > 0) {
                $this->afterLinkCreated($parentId, $studentId);
            }
        });
    }

    /** The household whose unique name is quoted (Doe001), or 0. */
    public function householdIdByName(string $name): int
    {
        $name = trim($name);
        if ($name === '') return 0;
        $stmt = $this->db->prepare("SELECT id FROM households WHERE name = ? AND status = 'active' LIMIT 1");
        $stmt->execute([$name]);
        return (int) ($stmt->fetchColumn() ?: 0);
    }

    private function householdExists(int $householdId): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM households WHERE id = ? AND status = 'active'");
        $stmt->execute([$householdId]);
        return $stmt->fetchColumn() !== false;
    }

    /** A parent's phone numbers changed: they may belong to a household. */
    public function afterPhoneChanged(int $parentId): void
    {
        $this->quietly('after_phone_changed', ['parent_id' => $parentId], function () use ($parentId) {
            // Same rule as afterLinkCreated: one phone = one household, and
            // every parent of it sees every learner of it.
            $this->ensureHousehold($parentId);
            $this->autoGroup($parentId);
            $this->linkMembers($this->householdOf($parentId));
        });
    }

    /**
     * A learner was unlinked from a parent outside the household screens:
     * the learner leaves that parent's household (all its parents).
     */
    public function afterLinkRemoved(int $parentId, int $studentId): void
    {
        $this->quietly('after_link_removed', ['parent_id' => $parentId, 'student_id' => $studentId], function () use ($parentId, $studentId) {
            $hh = $this->householdOf($parentId);
            if ($hh > 0) {
                $this->removeLearner($hh, $studentId, null);
            }
        });
    }

    // =====================================================================
    // School administration (Family Groups)
    // =====================================================================

    /** @return array{households: list<array>, stats: array} */
    public function listHouseholds(array $filters = []): array
    {
        $rows = $this->db->query("SELECT id, name, status, managed, portal_enabled, user_id, updated_at FROM households WHERE status = 'active' ORDER BY name, id")
            ->fetchAll(PDO::FETCH_ASSOC);
        $all = $this->assemble($rows);

        $search = mb_strtolower(trim((string) ($filters['search'] ?? '')));
        $digits = preg_replace('/\D+/', '', $search) ?? '';
        $portal = (string) ($filters['portal'] ?? '');
        $shape = (string) ($filters['shape'] ?? '');
        $out = [];
        foreach ($all as $h) {
            if ($portal === 'on' && !$h['portal_enabled']) continue;
            if ($portal === 'off' && $h['portal_enabled']) continue;
            if ($shape === 'shared' && count($h['parents']) < 2) continue;
            if ($shape === 'no_learner' && $h['learners'] !== []) continue;
            if ($shape === 'requests' && $h['pending_requests'] === 0) continue;
            if ($search !== '') {
                $hay = mb_strtolower($h['name']);
                $phones = '';
                foreach ($h['parents'] as $p) {
                    $hay .= ' ' . mb_strtolower($p['name']);
                    $phones .= ' ' . implode(' ', $p['phones']) . ' ' . implode(' ', array_map(static fn ($x) => '0' . substr($x, 3), $p['phones']));
                }
                foreach ($h['learners'] as $l) {
                    $hay .= ' ' . mb_strtolower($l['name']) . ' ' . mb_strtolower($l['admission_no']);
                }
                $hit = str_contains($hay, $search) || ($digits !== '' && strlen($digits) >= 4 && str_contains($phones, $digits));
                if (!$hit) continue;
            }
            $out[] = $h;
        }

        $stats = [
            'households' => count($all),
            'shared' => count(array_filter($all, static fn ($h) => count($h['parents']) > 1)),
            'portal_on' => count(array_filter($all, static fn ($h) => $h['portal_enabled'])),
            'no_learner' => count(array_filter($all, static fn ($h) => $h['learners'] === [])),
            'pending_requests' => array_sum(array_map(static fn ($h) => $h['pending_requests'], $all)),
            'learners_without_household' => $this->learnersWithoutHousehold(),
        ];

        return ['households' => $out, 'stats' => $stats];
    }

    public function detail(int $householdId): array
    {
        $stmt = $this->db->prepare('SELECT id, name, status, managed, portal_enabled, user_id, updated_at FROM households WHERE id = ?');
        $stmt->execute([$householdId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('Household not found', 404);
        $h = $this->assemble([$row])[0];
        $h['requests'] = $this->requests(['household_id' => $householdId, 'status' => 'all']);
        try {
            $h['sign_ins'] = $this->recentSignIns($householdId);
        } catch (Throwable $e) {
            $h['sign_ins'] = [];
        }
        return $h;
    }

    public function create(string $name, array $parentIds, array $studentIds, int $actor): array
    {
        $name = $this->cleanName($name);
        $this->assertNameFree($name);
        $parentIds = array_values(array_unique(array_filter(array_map('intval', $parentIds))));
        if ($parentIds === []) throw new RuntimeException('Add at least one parent to the household.', 400);
        return $this->tx(function () use ($name, $parentIds, $studentIds, $actor) {
            $hh = $this->insertHousehold($name, true, $actor);
            foreach ($parentIds as $pid) {
                $this->moveParentInto($hh, $pid, $actor);
            }
            foreach (array_unique(array_map('intval', $studentIds)) as $sid) {
                if ($sid > 0) $this->addLearnerRow($hh, $sid, $actor);
            }
            $this->linkMembers($hh);
            $this->cleanupEmpty();
            return $this->detail($hh);
        });
    }

    public function rename(int $householdId, string $name, int $actor): array
    {
        $this->requireHousehold($householdId);
        $name = $this->cleanName($name);
        $this->assertNameFree($name, $householdId);
        $this->db->prepare('UPDATE households SET name = ?, managed = 1 WHERE id = ?')->execute([$name, $householdId]);
        $this->journal('household_renamed', ['household_id' => $householdId, 'by' => $actor]);
        return $this->detail($householdId);
    }

    /**
     * Put a parent in this household. A parent who was the only parent of
     * their old household brings its learners along (the two families are
     * one); a parent leaving a household that keeps other parents comes alone
     * and no longer sees that household's learners.
     */
    public function addParent(int $householdId, int $parentId, int $actor): array
    {
        $this->requireHousehold($householdId);
        $this->requireParent($parentId);
        return $this->tx(function () use ($householdId, $parentId, $actor) {
            $this->moveParentInto($householdId, $parentId, $actor);
            $this->markManaged([$householdId]);
            $this->linkMembers($householdId);
            $this->cleanupEmpty();
            return $this->detail($householdId);
        });
    }

    /** Take a parent out: they get a household of their own, with no learners. */
    public function removeParent(int $householdId, int $parentId, int $actor): array
    {
        $this->requireHousehold($householdId);
        if ($this->householdOf($parentId) !== $householdId) throw new RuntimeException('That parent is not in this household.', 400);
        if (count($this->parentsOf($householdId)) < 2) {
            throw new RuntimeException('A household needs at least one parent. Add another parent first, or merge this household into another.', 409);
        }
        return $this->tx(function () use ($householdId, $parentId, $actor) {
            $own = $this->insertHousehold($this->defaultName($parentId), true, $actor);
            $this->moveParentRow($own, $parentId, $actor);
            $this->handOverAccount($householdId, $parentId);
            $this->pruneParentLinks([$parentId]);
            $this->markManaged([$householdId]);
            $this->ensurePrimaryContacts($this->learnersOf($householdId));
            return $this->detail($householdId);
        });
    }

    public function addLearner(int $householdId, int $studentId, int $actor): array
    {
        $this->requireHousehold($householdId);
        $this->requireStudent($studentId);
        return $this->tx(function () use ($householdId, $studentId, $actor) {
            $this->addLearnerRow($householdId, $studentId, $actor);
            $this->markManaged([$householdId]);
            $this->linkMembers($householdId);
            return $this->detail($householdId);
        });
    }

    public function removeLearner(int $householdId, int $studentId, ?int $actor): array
    {
        $this->requireHousehold($householdId);
        return $this->tx(function () use ($householdId, $studentId, $actor) {
            $this->db->prepare('DELETE FROM household_learners WHERE household_id = ? AND student_id = ?')->execute([$householdId, $studentId]);
            $this->pruneParentLinks($this->parentsOf($householdId));
            $this->markManaged([$householdId]);
            $this->ensurePrimaryContacts([$studentId]);
            $this->journal('household_learner_removed', ['household_id' => $householdId, 'student_id' => $studentId, 'by' => $actor]);
            return $this->detail($householdId);
        });
    }

    /** Move everything of $sourceId into $targetId and remove $sourceId. */
    public function merge(int $targetId, int $sourceId, int $actor): array
    {
        if ($targetId === $sourceId) throw new RuntimeException('Choose a different household to merge.', 400);
        $this->requireHousehold($targetId);
        $this->requireHousehold($sourceId);
        return $this->tx(function () use ($targetId, $sourceId, $actor) {
            $this->mergeRows($targetId, $sourceId, $actor);
            $this->markManaged([$targetId]);
            $this->linkMembers($targetId);
            return $this->detail($targetId);
        });
    }

    /**
     * Turn the household's portal account on or off. Turning it on needs the
     * parent who holds the account; when that parent has no account yet, a
     * temporary password is required and must be changed at first sign-in.
     */
    public function setPortal(int $householdId, bool $enabled, int $holderParentId, string $password, int $actor): array
    {
        $h = $this->requireHousehold($householdId);
        if (!$enabled) {
            $this->db->prepare('UPDATE households SET portal_enabled = 0 WHERE id = ?')->execute([$householdId]);
            $this->journal('household_portal_disabled', ['household_id' => $householdId, 'by' => $actor]);
            return $this->detail($householdId);
        }

        return $this->tx(function () use ($h, $householdId, $holderParentId, $password, $actor) {
            $userId = (int) ($h['user_id'] ?? 0);
            if ($holderParentId > 0) {
                if ($this->householdOf($holderParentId) !== $householdId) {
                    throw new RuntimeException('The account holder must be a parent of this household.', 400);
                }
                $personId = $this->personOf($holderParentId);
                $stmt = $this->db->prepare('SELECT id FROM users WHERE person_id = ? AND deleted_at IS NULL LIMIT 1');
                $stmt->execute([$personId]);
                $existing = (int) ($stmt->fetchColumn() ?: 0);
                if ($existing > 0) {
                    $userId = $existing;
                } else {
                    if (strlen($password) < 8) {
                        throw new RuntimeException('Set a temporary password of at least 8 characters; the family changes it at first sign-in.', 400);
                    }
                    $userId = $this->createAccount($householdId, $personId, $password);
                    // a password the school typed is temporary
                    $this->db->prepare('UPDATE users SET force_password_change = 1 WHERE id = ?')->execute([$userId]);
                    $password = '';
                }
            }
            if ($userId <= 0) {
                throw new RuntimeException('Choose which parent holds the household account.', 400);
            }
            $taken = $this->db->prepare('SELECT id FROM households WHERE user_id = ? AND id <> ?');
            $taken->execute([$userId, $householdId]);
            if ($taken->fetchColumn() !== false) {
                throw new RuntimeException('That account already belongs to another household.', 409);
            }
            if ($password !== '') {
                if (strlen($password) < 8) throw new RuntimeException('The new password must have at least 8 characters.', 400);
                $this->db->prepare('UPDATE users SET password_hash = ?, force_password_change = 1, password_changed_at = NOW() WHERE id = ?')
                    ->execute([password_hash($password, PASSWORD_DEFAULT), $userId]);
            }
            $this->db->prepare("UPDATE users SET status = 'active' WHERE id = ? AND status IN ('pending','inactive')")->execute([$userId]);
            $this->ensureParentRole($userId);
            $this->db->prepare('UPDATE households SET user_id = ?, portal_enabled = 1 WHERE id = ?')->execute([$userId, $householdId]);
            $this->journal('household_portal_enabled', ['household_id' => $householdId, 'user_id' => $userId, 'by' => $actor]);
            return $this->detail($householdId);
        });
    }

    // =====================================================================
    // Phone change requests
    // =====================================================================

    /** @return list<array> */
    public function requests(array $filters = []): array
    {
        $status = (string) ($filters['status'] ?? 'pending');
        $sql = 'SELECT * FROM parent_phone_change_requests';
        $where = [];
        $params = [];
        if ($status !== 'all') { $where[] = 'status = ?'; $params[] = $status; }
        if (!empty($filters['household_id'])) { $where[] = 'household_id = ?'; $params[] = (int) $filters['household_id']; }
        if (!empty($filters['parent_ids'])) {
            $ids = array_map('intval', (array) $filters['parent_ids']);
            $where[] = 'parent_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $params = array_merge($params, $ids);
        }
        if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
        $sql .= ' ORDER BY created_at DESC, id DESC LIMIT 200';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $names = $this->parentNames(array_map(static fn ($r) => (int) $r['parent_id'], $rows));
        $hhNames = $this->householdNames(array_map(static fn ($r) => (int) $r['household_id'], $rows));
        foreach ($rows as &$r) {
            $r['parent_name'] = $names[(int) $r['parent_id']] ?? '';
            $r['household_name'] = $hhNames[(int) $r['household_id']] ?? '';
        }
        return $rows;
    }

    /** A parent asks for a new phone for themselves or another parent of their household. */
    public function requestPhoneChange(int $sessionParentId, int $memberParentId, string $phone, string $reason, int $userId): array
    {
        $hh = $this->householdOf($sessionParentId);
        if ($hh <= 0) throw new RuntimeException('Your household is not set up yet. Contact the school office.', 409);
        $memberParentId = $memberParentId > 0 ? $memberParentId : $sessionParentId;
        if ($this->householdOf($memberParentId) !== $hh) throw new RuntimeException('That parent is not in your household.', 403);
        $canonical = PhoneNumberNormalizer::normalize($phone);
        if ($canonical === null || self::isPlaceholder($canonical)) {
            throw new RuntimeException('Enter a valid Kenyan mobile number (07..., 01... or 254...).', 400);
        }
        $current = PhoneNumberNormalizer::normalize($this->mainPhone($memberParentId) ?? '');
        if ($current === $canonical) throw new RuntimeException('That is already the number on record.', 400);
        $open = $this->db->prepare("SELECT id FROM parent_phone_change_requests WHERE parent_id = ? AND status = 'pending' LIMIT 1");
        $open->execute([$memberParentId]);
        if ($open->fetchColumn() !== false) {
            throw new RuntimeException('A change for this parent is already waiting for the school. You will be told when it is decided.', 409);
        }
        $this->db->prepare(
            "INSERT INTO parent_phone_change_requests (household_id, parent_id, current_phone, requested_phone, reason, status, requested_by_user_id)
             VALUES (?, ?, ?, ?, ?, 'pending', ?)"
        )->execute([$hh, $memberParentId, $current, $canonical, mb_substr(trim($reason), 0, 500) ?: null, $userId ?: null]);
        $id = (int) $this->db->lastInsertId();
        $this->journal('phone_change_requested', ['request_id' => $id, 'household_id' => $hh, 'parent_id' => $memberParentId]);
        return $this->requestRow($id);
    }

    /**
     * Approve: the parent's main phone (and so their sign-in number) becomes
     * the requested one. A number that belongs to a parent of ANOTHER household
     * is refused: the school decides first whether the two are one family.
     */
    public function approvePhoneChange(int $requestId, int $actor, string $note = ''): array
    {
        $req = $this->requestRow($requestId);
        if ($req['status'] !== 'pending') throw new RuntimeException('This request has already been decided.', 409);
        $parentId = (int) $req['parent_id'];
        $phone = (string) $req['requested_phone'];
        $hh = $this->householdOf($parentId);
        foreach ($this->parentsWithPhone($phone) as $other) {
            if ($other !== $parentId && $this->householdOf($other) !== $hh) {
                $otherHh = $this->householdOf($other);
                throw new RuntimeException(
                    'That number belongs to a parent of the "' . ($this->householdNames([$otherHh])[$otherHh] ?? 'another') .
                    '" household. If they are one family, merge the two households first; otherwise ask the parent for a different number.',
                    409
                );
            }
        }
        $this->tx(function () use ($req, $parentId, $phone, $actor, $note) {
            $personId = $this->personOf($parentId);
            $this->db->prepare('UPDATE persons SET phone = ? WHERE id = ?')->execute([$phone, $personId]);
            $this->db->prepare(
                "UPDATE parent_phone_change_requests SET status = 'approved', decided_by = ?, decided_at = NOW(), decision_note = ? WHERE id = ?"
            )->execute([$actor, mb_substr(trim($note), 0, 500) ?: null, (int) $req['id']]);
        });
        $this->journal('phone_change_approved', ['request_id' => $requestId, 'parent_id' => $parentId, 'by' => $actor]);
        $this->afterPhoneChanged($parentId);
        $this->notify([$phone, (string) ($req['current_phone'] ?? '')], 'Phone number updated',
            'Kingsway Preparatory School: your phone number change has been approved. Sign in to the parent portal with ' .
            '0' . substr($phone, 3) . ' from now on.');
        return $this->requestRow($requestId);
    }

    public function rejectPhoneChange(int $requestId, int $actor, string $note): array
    {
        $req = $this->requestRow($requestId);
        if ($req['status'] !== 'pending') throw new RuntimeException('This request has already been decided.', 409);
        $note = trim($note);
        if ($note === '') throw new RuntimeException('Give the family a short reason.', 400);
        $this->db->prepare(
            "UPDATE parent_phone_change_requests SET status = 'rejected', decided_by = ?, decided_at = NOW(), decision_note = ? WHERE id = ?"
        )->execute([$actor, mb_substr($note, 0, 500), $requestId]);
        $this->journal('phone_change_rejected', ['request_id' => $requestId, 'by' => $actor]);
        $this->notify([(string) ($req['current_phone'] ?? '')], 'Phone number change',
            'Kingsway Preparatory School: your phone number change was not approved. Reason: ' . mb_substr($note, 0, 200));
        return $this->requestRow($requestId);
    }

    public function cancelPhoneChange(int $requestId, int $sessionParentId): array
    {
        $req = $this->requestRow($requestId);
        if ($this->householdOf($sessionParentId) !== (int) $req['household_id']) throw new RuntimeException('Request not found', 404);
        if ($req['status'] !== 'pending') throw new RuntimeException('This request has already been decided.', 409);
        $this->db->prepare("UPDATE parent_phone_change_requests SET status = 'cancelled' WHERE id = ?")->execute([$requestId]);
        return $this->requestRow($requestId);
    }

    // =====================================================================
    // Parent portal view of the household
    // =====================================================================

    public function forParent(int $parentId): array
    {
        $hh = $this->householdOf($parentId);
        if ($hh <= 0) return ['household' => null, 'requests' => []];
        $h = $this->assemble([$this->requireHousehold($hh)])[0];
        foreach ($h['parents'] as &$p) {
            $p['phones'] = array_map([self::class, 'mask'], $p['phones']);
            unset($p['email']);
        }
        unset($p);
        return [
            'household' => ['id' => $h['id'], 'name' => $h['name'], 'parents' => $h['parents'], 'learners' => $h['learners']],
            'requests' => $this->requests(['household_id' => $hh, 'status' => 'all']),
        ];
    }

    // =====================================================================
    // Sign-in
    // =====================================================================

    /**
     * Which household portal account a phone signs in to.
     *
     * @return array{user_id:int, household_id:int, phone:string}|array{error:string}|null
     *         null when the number belongs to no household parent
     */
    public function portalAccountForPhone(string $input): ?array
    {
        $canonical = PhoneNumberNormalizer::normalize($input);
        if ($canonical === null || self::isPlaceholder($canonical)) return null;
        $households = [];
        foreach ($this->parentsWithPhone($canonical) as $pid) {
            $hh = $this->householdOf($pid);
            if ($hh > 0) $households[$hh] = $hh;
        }
        if ($households === []) return null;
        if (count($households) > 1) return ['error' => 'ambiguous'];
        $hh = (int) array_key_first($households);
        $stmt = $this->db->prepare("SELECT user_id, portal_enabled, status FROM households WHERE id = ?");
        $stmt->execute([$hh]);
        $h = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        if (($h['status'] ?? '') !== 'active' || (int) ($h['portal_enabled'] ?? 0) !== 1) {
            return ['error' => 'not_enabled'];
        }
        if ((int) ($h['user_id'] ?? 0) <= 0) {
            return ['error' => 'needs_setup'];
        }
        return ['user_id' => (int) $h['user_id'], 'household_id' => $hh, 'phone' => $canonical];
    }

    /**
     * A household account finished signing in. Work out who it is from what
     * they typed: the parents of the household holding that phone, or that
     * email. One match signs that parent in; several (a shared phone) wait
     * for "Who is signing in?". Every sign-in is journalled.
     */
    public function recordSignIn(int $sessionId, int $userId, int $tokenParentId, string $identifier, ?int $refreshTokenId = null): void
    {
        $this->quietly('record_sign_in', ['session_id' => $sessionId, 'user_id' => $userId], function () use ($sessionId, $userId, $tokenParentId, $identifier, $refreshTokenId) {
            $hh = $this->householdOf($tokenParentId);
            if ($hh <= 0 || $sessionId <= 0) return;
            $identifier = $this->normaliseIdentifier($identifier);
            $candidates = $this->candidatesFor($hh, $identifier);
            $auto = count($candidates) === 1 ? $candidates[0] : null;
            $this->db->prepare('DELETE FROM household_portal_sessions WHERE session_id = ?')->execute([$sessionId]);
            $this->db->prepare(
                'INSERT INTO household_portal_sessions (session_id, user_id, household_id, parent_id, login_identifier, chosen_automatically, ip_address, user_agent, chosen_at, refresh_token_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $sessionId, $userId, $hh, $auto, $identifier !== '' ? $identifier : null, $auto !== null ? 1 : 0,
                $_SERVER['REMOTE_ADDR'] ?? null, mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null,
                $auto !== null ? date('Y-m-d H:i:s') : null, $refreshTokenId ?: null,
            ]);
            $this->journal('parent_portal_sign_in', [
                'household_id' => $hh,
                'session_id' => $sessionId,
                'user_id' => $userId,
                'signed_in_with' => $this->maskIdentifier($identifier),
                'parent_id' => $auto,
                'parent_name' => $auto !== null ? ($this->parentNames([$auto])[$auto] ?? '') : null,
                'awaiting_choice_between' => $auto === null ? array_values($this->parentNames($candidates)) : null,
                'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
                'user_agent' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            ]);
        });
    }

    /**
     * A token refresh opened a new session row for the same sign-in: the
     * parent identified (or chosen) carries over, so nobody is asked twice.
     */
    public function carryOverSession(int $refreshTokenId, int $newSessionId, int $userId): void
    {
        $this->quietly('carry_over_session', ['session_id' => $newSessionId, 'user_id' => $userId], function () use ($refreshTokenId, $newSessionId, $userId) {
            if ($refreshTokenId <= 0 || $newSessionId <= 0) return;
            $stmt = $this->db->prepare('SELECT * FROM household_portal_sessions WHERE refresh_token_id = ? AND user_id = ? AND session_id <> ? ORDER BY signed_in_at DESC, session_id DESC LIMIT 1');
            $stmt->execute([$refreshTokenId, $userId, $newSessionId]);
            $prev = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$prev) return;
            $this->db->prepare('DELETE FROM household_portal_sessions WHERE session_id = ?')->execute([$newSessionId]);
            $this->db->prepare(
                'INSERT INTO household_portal_sessions (session_id, user_id, household_id, parent_id, login_identifier, chosen_automatically, ip_address, user_agent, signed_in_at, chosen_at, refresh_token_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $newSessionId, $userId, (int) $prev['household_id'], $prev['parent_id'] ?: null, $prev['login_identifier'],
                (int) $prev['chosen_automatically'], $prev['ip_address'], $prev['user_agent'], $prev['signed_in_at'], $prev['chosen_at'], $refreshTokenId,
            ]);
            // one row per sign-in: the refreshed-away row is no longer needed
            $this->db->prepare('DELETE FROM household_portal_sessions WHERE session_id = ?')->execute([(int) $prev['session_id']]);
        });
    }

    /**
     * "Who is signing in?" for a household portal session.
     *
     * @return array{household_id:int, household_name:string, parents:list<array>, chosen_parent_id:?int, needs_choice:bool}
     */
    public function signInChoice(int $sessionId, int $userId, int $tokenParentId): array
    {
        $hh = $this->householdOf($tokenParentId);
        if ($hh <= 0) {
            return ['household_id' => 0, 'household_name' => '', 'parents' => [], 'chosen_parent_id' => $tokenParentId, 'needs_choice' => false];
        }
        $row = $this->sessionRow($sessionId, $userId, $hh);
        $candidates = $this->candidatesFor($hh, (string) ($row['login_identifier'] ?? ''));
        $chosen = $this->chosenFrom($row, $hh);
        $cards = $this->parentCards($candidates);
        $parents = [];
        foreach ($candidates as $pid) {
            $card = $cards[$pid] ?? null;
            if (!$card) continue;
            $parents[] = [
                'parent_id' => $pid,
                'name' => $card['name'] !== '' ? $card['name'] : 'Parent',
                'phones' => array_map([self::class, 'mask'], $card['phones']),
            ];
        }
        return [
            'household_id' => $hh,
            'household_name' => $this->householdNames([$hh])[$hh] ?? '',
            'signed_in_with' => $this->maskIdentifier((string) ($row['login_identifier'] ?? '')),
            'parents' => $parents,
            'chosen_parent_id' => $chosen,
            'chosen_name' => $chosen !== null ? ($this->parentNames([$chosen])[$chosen] ?? '') : null,
            'needs_choice' => $chosen === null && count($candidates) > 1,
        ];
    }

    /** "This is me": only a parent who matches what was typed at sign-in. */
    public function chooseActingParent(int $sessionId, int $userId, int $tokenParentId, int $parentId): array
    {
        if ($sessionId <= 0) throw new RuntimeException('Sign in again to continue.', 400);
        $hh = $this->householdOf($tokenParentId);
        if ($hh <= 0) throw new RuntimeException('Your household is not set up yet. Contact the school office.', 409);
        $row = $this->sessionRow($sessionId, $userId, $hh);
        $candidates = $this->candidatesFor($hh, (string) ($row['login_identifier'] ?? ''));
        if (!in_array($parentId, $candidates, true)) {
            throw new RuntimeException('Choose one of the names shown.', 403);
        }
        if ($row) {
            $this->db->prepare('UPDATE household_portal_sessions SET parent_id = ?, chosen_automatically = 0, chosen_at = ? WHERE session_id = ?')
                ->execute([$parentId, date('Y-m-d H:i:s'), $sessionId]);
        } else {
            $this->db->prepare(
                'INSERT INTO household_portal_sessions (session_id, user_id, household_id, parent_id, chosen_automatically, ip_address, user_agent, chosen_at)
                 VALUES (?, ?, ?, ?, 0, ?, ?, ?)'
            )->execute([$sessionId, $userId, $hh, $parentId, $_SERVER['REMOTE_ADDR'] ?? null,
                mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null, date('Y-m-d H:i:s')]);
        }
        $this->journal('parent_portal_signed_in_as', [
            'household_id' => $hh,
            'session_id' => $sessionId,
            'user_id' => $userId,
            'parent_id' => $parentId,
            'parent_name' => $this->parentNames([$parentId])[$parentId] ?? '',
            'signed_in_with' => $this->maskIdentifier((string) ($row['login_identifier'] ?? '')),
            'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
        return $this->signInChoice($sessionId, $userId, $tokenParentId);
    }

    /**
     * The parent acting for this session, and whether "Who is signing in?"
     * is still to be answered.
     *
     * @return array{parent_id:int, household_id:int, needs_choice:bool}
     */
    public function actingParentFor(int $sessionId, int $userId, int $tokenParentId): array
    {
        $hh = $this->householdOf($tokenParentId);
        if ($hh <= 0 || $sessionId <= 0) return ['parent_id' => $tokenParentId, 'household_id' => $hh, 'needs_choice' => false];
        $row = $this->sessionRow($sessionId, $userId, $hh);
        $chosen = $this->chosenFrom($row, $hh);
        if ($chosen !== null) return ['parent_id' => $chosen, 'household_id' => $hh, 'needs_choice' => false];
        $candidates = $this->candidatesFor($hh, (string) ($row['login_identifier'] ?? ''));
        return [
            'parent_id' => count($candidates) === 1 ? $candidates[0] : $tokenParentId,
            'household_id' => $hh,
            'needs_choice' => count($candidates) > 1,
        ];
    }

    private function sessionRow(int $sessionId, int $userId, int $householdId): ?array
    {
        if ($sessionId <= 0) return null;
        $stmt = $this->db->prepare('SELECT * FROM household_portal_sessions WHERE session_id = ? AND user_id = ? AND household_id = ?');
        $stmt->execute([$sessionId, $userId, $householdId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function chosenFrom(?array $row, int $householdId): ?int
    {
        $pid = (int) ($row['parent_id'] ?? 0);
        if ($pid <= 0 || $this->householdOf($pid) !== $householdId) return null;
        return $pid;
    }

    /**
     * Active parents of the household who match what was typed: the phone's
     * holders, or the email's owner. Nothing typed (or no match, e.g. the
     * account username) means every active parent of the household.
     *
     * @return list<int>
     */
    private function candidatesFor(int $householdId, string $identifier): array
    {
        $members = [];
        foreach ($this->parentCards($this->parentsOf($householdId)) as $pid => $card) {
            if (($card['status'] ?? 'active') === 'active') $members[$pid] = $card;
        }
        $identifier = $this->normaliseIdentifier($identifier);
        $matched = [];
        if ($identifier !== '' && str_contains($identifier, '@')) {
            foreach ($members as $pid => $card) {
                if (mb_strtolower(trim((string) ($card['email'] ?? ''))) === $identifier) $matched[] = $pid;
            }
        } elseif ($identifier !== '') {
            foreach ($members as $pid => $card) {
                if (in_array($identifier, $card['phones'], true)) $matched[] = $pid;
            }
        }
        $out = $matched !== [] ? $matched : array_keys($members);
        sort($out);
        return array_values(array_map('intval', $out));
    }

    /** Canonical phone, lower-case email, or '' for anything else. */
    private function normaliseIdentifier(string $identifier): string
    {
        $identifier = trim($identifier);
        if ($identifier === '') return '';
        if (str_contains($identifier, '@')) return mb_strtolower($identifier);
        $phone = PhoneNumberNormalizer::normalize($identifier);
        return $phone !== null && !self::isPlaceholder($phone) ? $phone : '';
    }

    private function maskIdentifier(string $identifier): ?string
    {
        if ($identifier === '') return null;
        if (str_contains($identifier, '@')) {
            [$local, $domain] = explode('@', $identifier, 2) + ['', ''];
            return mb_substr($local, 0, 2) . '***@' . $domain;
        }
        return self::mask($identifier);
    }

    /** True when $userId is the portal account of a household. */
    public function isHouseholdAccount(int $userId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM households WHERE user_id = ? LIMIT 1');
        $stmt->execute([$userId]);
        return $stmt->fetchColumn() !== false;
    }

    /** Recent portal sign-ins of a household: who, with what, when, from where. */
    public function recentSignIns(int $householdId, int $limit = 15): array
    {
        $stmt = $this->db->prepare(
            'SELECT session_id, parent_id, login_identifier, chosen_automatically, ip_address, user_agent, signed_in_at, chosen_at
               FROM household_portal_sessions WHERE household_id = ? ORDER BY signed_in_at DESC, session_id DESC LIMIT ' . max(1, min(50, $limit))
        );
        $stmt->execute([$householdId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $names = $this->parentNames(array_values(array_filter(array_map(static fn ($r) => (int) $r['parent_id'], $rows))));
        foreach ($rows as &$r) {
            $pid = (int) ($r['parent_id'] ?? 0);
            $r['parent_name'] = $pid > 0 ? ($names[$pid] ?? '') : null;
            $r['how'] = $pid <= 0 ? 'did not choose' : ((int) $r['chosen_automatically'] === 1 ? 'recognised by phone/email' : 'chose their name');
            $r['signed_in_with'] = $this->maskIdentifier((string) ($r['login_identifier'] ?? ''));
            unset($r['login_identifier']);
        }
        return $rows;
    }

    // =====================================================================
    // First-time portal password (or forgotten password) by SMS code
    // =====================================================================

    public const SETUP_CODE_TTL_MINUTES = 10;
    public const SETUP_CODES_PER_HOUR = 3;
    public const SETUP_MAX_ATTEMPTS = 5;

    /**
     * Send a code to a phone on record for a family. The answer never says
     * whether the number is on record (it could be anyone's number).
     *
     * @param callable(string $phone, string $code): bool $send
     * @return array{sent:bool}
     */
    public function requestPortalSetup(string $phoneInput, callable $send): array
    {
        $phone = PhoneNumberNormalizer::normalize($phoneInput);
        if ($phone === null || self::isPlaceholder($phone)) {
            throw new RuntimeException('Enter the Kenyan mobile number the school has for you, e.g. 0712 345 678.', 400);
        }
        $households = [];
        $holder = 0;
        foreach ($this->parentsWithPhone($phone) as $pid) {
            $hh = $this->householdOf($pid);
            if ($hh > 0) {
                $households[$hh] = $hh;
                $holder = $holder ?: $pid;
            }
        }
        if (count($households) !== 1) {
            $this->journal('portal_setup_requested', ['phone' => self::mask($phone), 'result' => $households === [] ? 'not on record' : 'number in several families'], 'warning');
            return ['sent' => false];
        }
        $hh = (int) array_key_first($households);
        $h = $this->requireHousehold($hh);
        if ((int) $h['portal_enabled'] !== 1) {
            $this->journal('portal_setup_requested', ['phone' => self::mask($phone), 'household_id' => $hh, 'result' => 'portal turned off'], 'warning');
            return ['sent' => false];
        }
        $recent = $this->db->prepare('SELECT COUNT(*) FROM household_activation_codes WHERE phone = ? AND created_at > ?');
        $recent->execute([$phone, date('Y-m-d H:i:s', time() - 3600)]);
        if ((int) $recent->fetchColumn() >= self::SETUP_CODES_PER_HOUR) {
            throw new RuntimeException('Too many codes were sent to this number. Try again in an hour.', 429);
        }
        $code = (string) random_int(100000, 999999);
        $this->db->prepare('UPDATE household_activation_codes SET used_at = ? WHERE phone = ? AND used_at IS NULL')->execute([date('Y-m-d H:i:s'), $phone]);
        $this->db->prepare(
            // created_at is written from the same (PHP) clock the hourly limit
            // and the expiry are checked with; the database clock may be in
            // another time zone.
            'INSERT INTO household_activation_codes (household_id, parent_id, phone, code_hash, expires_at, ip_address, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$hh, $holder, $phone, password_hash($code, PASSWORD_DEFAULT),
            date('Y-m-d H:i:s', time() + 60 * self::SETUP_CODE_TTL_MINUTES), $_SERVER['REMOTE_ADDR'] ?? null, date('Y-m-d H:i:s')]);
        $sent = $send($phone, $code);
        $this->journal('portal_setup_requested', ['phone' => self::mask($phone), 'household_id' => $hh, 'parent_id' => $holder, 'result' => $sent ? 'code sent' : 'sms failed'], $sent ? 'info' : 'error');
        if (!$sent) throw new RuntimeException('The code could not be sent just now. Try again in a few minutes.', 503);
        return ['sent' => true];
    }

    /**
     * Check the code and set the household password. A family without an
     * account gets one now, held by the parent whose phone received the code.
     */
    public function completePortalSetup(string $phoneInput, string $code, string $password): array
    {
        $phone = PhoneNumberNormalizer::normalize($phoneInput);
        $generic = 'That code is not right or has expired. Ask for a new one.';
        if ($phone === null) throw new RuntimeException($generic, 400);
        if (strlen($password) < 8) throw new RuntimeException('Choose a password of at least 8 characters.', 400);
        $stmt = $this->db->prepare('SELECT * FROM household_activation_codes WHERE phone = ? AND used_at IS NULL AND expires_at > ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$phone, date('Y-m-d H:i:s')]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int) $row['attempts'] >= self::SETUP_MAX_ATTEMPTS) throw new RuntimeException($generic, 400);
        $this->db->prepare('UPDATE household_activation_codes SET attempts = attempts + 1 WHERE id = ?')->execute([(int) $row['id']]);
        if (!password_verify(trim($code), (string) $row['code_hash'])) {
            $this->journal('portal_setup_failed', ['phone' => self::mask($phone), 'household_id' => (int) $row['household_id']], 'warning');
            throw new RuntimeException($generic, 400);
        }
        $hh = (int) $row['household_id'];
        $parentId = (int) $row['parent_id'];
        if ($this->householdOf($parentId) !== $hh) throw new RuntimeException('Your family details changed. Ask for a new code.', 409);

        return $this->tx(function () use ($row, $hh, $parentId, $password, $phone) {
            $h = $this->requireHousehold($hh);
            if ((int) $h['portal_enabled'] !== 1) throw new RuntimeException('Parent portal access is turned off for your family. Contact the school office.', 403);
            $userId = (int) ($h['user_id'] ?? 0);
            if ($userId <= 0) {
                $personId = $this->personOf($parentId);
                $existing = $this->db->prepare('SELECT id FROM users WHERE person_id = ? AND deleted_at IS NULL LIMIT 1');
                $existing->execute([$personId]);
                $userId = (int) ($existing->fetchColumn() ?: 0);
                if ($userId > 0) {
                    $this->ensureParentRole($userId);
                } else {
                    $userId = $this->createAccount($hh, $personId, $password);
                }
                $this->db->prepare('UPDATE households SET user_id = ? WHERE id = ?')->execute([$userId, $hh]);
            }
            $this->db->prepare("UPDATE users SET password_hash = ?, force_password_change = 0, password_changed_at = ?, status = 'active', failed_login_attempts = 0 WHERE id = ?")
                ->execute([password_hash($password, PASSWORD_DEFAULT), date('Y-m-d H:i:s'), $userId]);
            $this->db->prepare('UPDATE household_activation_codes SET used_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), (int) $row['id']]);
            $this->journal('portal_setup_completed', ['household_id' => $hh, 'parent_id' => $parentId, 'user_id' => $userId, 'phone' => self::mask($phone)]);
            return ['ok' => true, 'household_name' => $this->householdNames([$hh])[$hh] ?? ''];
        });
    }

    /** True when $userId is a household account whose portal access is turned off. */
    public function portalTurnedOff(int $userId): bool
    {
        $stmt = $this->db->prepare('SELECT portal_enabled FROM households WHERE user_id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $v = $stmt->fetchColumn();
        return $v !== false && (int) $v !== 1;
    }

    // =====================================================================
    // Internals
    // =====================================================================

    private function quietly(string $action, array $context, callable $fn): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            FileLogger::write('students', ['action' => 'household_' . $action . '_failed'] + $context + ['error' => $e->getMessage()], 'error');
        }
    }

    /** Run in a transaction unless the caller already holds one. */
    private function tx(callable $fn)
    {
        if ($this->db->inTransaction()) return $fn();
        $this->db->beginTransaction();
        try {
            $result = $fn();
            $this->db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function journal(string $action, array $data, string $level = 'info'): void
    {
        FileLogger::write('students', ['action' => $action] + $data, $level);
    }

    public function householdOf(int $parentId): int
    {
        $stmt = $this->db->prepare('SELECT household_id FROM household_parents WHERE parent_id = ?');
        $stmt->execute([$parentId]);
        return (int) ($stmt->fetchColumn() ?: 0);
    }

    /** @return list<int> */
    private function parentsOf(int $householdId): array
    {
        $stmt = $this->db->prepare('SELECT parent_id FROM household_parents WHERE household_id = ? ORDER BY parent_id');
        $stmt->execute([$householdId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<int> */
    private function learnersOf(int $householdId): array
    {
        $stmt = $this->db->prepare('SELECT student_id FROM household_learners WHERE household_id = ? ORDER BY student_id');
        $stmt->execute([$householdId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    private function ensureHousehold(int $parentId): int
    {
        $hh = $this->householdOf($parentId);
        if ($hh > 0) return $hh;
        $this->requireParent($parentId);
        $hh = $this->insertHousehold($this->defaultName($parentId), false, null);
        $this->moveParentRow($hh, $parentId, null);
        // learners the parent is already linked to belong to the household
        $stmt = $this->db->prepare('SELECT student_id FROM student_parents WHERE parent_id = ?');
        $stmt->execute([$parentId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $sid) {
            $this->addLearnerRow($hh, (int) $sid, null, false);
        }
        return $hh;
    }

    /** Join the household of a parent who shares a phone, if neither was arranged by the school. */
    private function autoGroup(int $parentId): void
    {
        $mine = $this->householdOf($parentId);
        if ($mine <= 0 || $this->isManaged($mine)) return;
        $targets = [];
        foreach ($this->phonesOf($parentId) as $phone) {
            foreach ($this->parentsWithPhone($phone) as $other) {
                $hh = $this->householdOf($other);
                if ($hh > 0 && $hh !== $mine) $targets[$hh] = $hh;
            }
        }
        if (count($targets) !== 1) {
            if (count($targets) > 1) {
                $this->journal('household_auto_group_skipped', ['parent_id' => $parentId, 'reason' => 'number shared with several households', 'households' => array_values($targets)], 'warning');
            }
            return;
        }
        $target = (int) array_key_first($targets);
        if (count($this->parentsOf($target)) + count($this->parentsOf($mine)) > self::AUTO_MAX_PARENTS) {
            $this->journal('household_auto_group_skipped', ['parent_id' => $parentId, 'reason' => 'too large', 'household_id' => $target], 'warning');
            return;
        }
        $this->mergeRows($target, $mine, null);
        $this->journal('household_auto_grouped', ['parent_id' => $parentId, 'household_id' => $target]);
    }

    private function isManaged(int $householdId): bool
    {
        $stmt = $this->db->prepare('SELECT managed FROM households WHERE id = ?');
        $stmt->execute([$householdId]);
        return (int) ($stmt->fetchColumn() ?: 0) === 1;
    }

    private function insertHousehold(string $name, bool $managed, ?int $actor): int
    {
        $this->db->prepare("INSERT INTO households (name, status, managed, portal_enabled, created_by) VALUES (?, 'active', ?, 1, ?)")
            ->execute([$name, $managed ? 1 : 0, $actor]);
        return (int) $this->db->lastInsertId();
    }

    private function moveParentRow(int $householdId, int $parentId, ?int $actor): void
    {
        $this->db->prepare('DELETE FROM household_parents WHERE parent_id = ?')->execute([$parentId]);
        $this->db->prepare('INSERT INTO household_parents (parent_id, household_id, placed_by) VALUES (?, ?, ?)')
            ->execute([$parentId, $householdId, $actor]);
    }

    /** Move a parent into $householdId (see addParent for what comes along). */
    private function moveParentInto(int $householdId, int $parentId, int $actor): void
    {
        $old = $this->householdOf($parentId);
        if ($old === $householdId) return;
        if ($old > 0 && count($this->parentsOf($old)) === 1) {
            $this->mergeRows($householdId, $old, $actor);
            $this->db->prepare('UPDATE household_parents SET placed_by = ? WHERE parent_id = ?')->execute([$actor, $parentId]);
            return;
        }
        $this->moveParentRow($householdId, $parentId, $actor);
        if ($old > 0) {
            $this->handOverAccount($old, $parentId);
            $this->markManaged([$old]);
        }
        $this->pruneParentLinks([$parentId]);
        if ($old > 0) $this->ensurePrimaryContacts($this->learnersOf($old));
    }

    /** Everything of $sourceId moves into $targetId; $sourceId is removed. */
    private function mergeRows(int $targetId, int $sourceId, ?int $actor): void
    {
        $this->db->prepare('UPDATE household_parents SET household_id = ? WHERE household_id = ?')->execute([$targetId, $sourceId]);
        foreach ($this->learnersOf($sourceId) as $sid) {
            $this->addLearnerRow($targetId, $sid, $actor);
        }
        $this->db->prepare('UPDATE parent_phone_change_requests SET household_id = ? WHERE household_id = ?')->execute([$targetId, $sourceId]);
        // The target keeps its own account; it takes the source's when it has none.
        $stmt = $this->db->prepare('SELECT id, user_id, portal_enabled FROM households WHERE id IN (?, ?)');
        $stmt->execute([$targetId, $sourceId]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $rows[(int) $r['id']] = $r;
        $source = $rows[$sourceId] ?? null;
        $target = $rows[$targetId] ?? null;
        $this->db->prepare('DELETE FROM households WHERE id = ?')->execute([$sourceId]);
        if ($source && $target && (int) $target['user_id'] <= 0 && (int) $source['user_id'] > 0) {
            $this->db->prepare('UPDATE households SET user_id = ?, portal_enabled = ? WHERE id = ?')
                ->execute([(int) $source['user_id'], (int) $source['portal_enabled'], $targetId]);
        } elseif ($source && (int) $source['user_id'] > 0) {
            $this->journal('household_merge_account_dropped', ['household_id' => $targetId, 'dropped_user_id' => (int) $source['user_id']], 'warning');
        }
        $this->journal('household_merged', ['household_id' => $targetId, 'merged' => $sourceId, 'by' => $actor]);
    }

    /** The account holder left the household: the account goes with them. */
    private function handOverAccount(int $householdId, int $leavingParentId): void
    {
        $stmt = $this->db->prepare('SELECT user_id FROM households WHERE id = ?');
        $stmt->execute([$householdId]);
        $userId = (int) ($stmt->fetchColumn() ?: 0);
        if ($userId <= 0) return;
        $owner = $this->db->prepare('SELECT person_id FROM users WHERE id = ?');
        $owner->execute([$userId]);
        if ((int) ($owner->fetchColumn() ?: 0) !== $this->personOf($leavingParentId)) return;
        $this->db->prepare('UPDATE households SET user_id = NULL, portal_enabled = 0 WHERE id = ?')->execute([$householdId]);
        $newHh = $this->householdOf($leavingParentId);
        $check = $this->db->prepare('SELECT user_id FROM households WHERE id = ?');
        $check->execute([$newHh]);
        if ((int) ($check->fetchColumn() ?: 0) <= 0) {
            $this->db->prepare('UPDATE households SET user_id = ?, portal_enabled = 1 WHERE id = ?')->execute([$userId, $newHh]);
        }
        $this->journal('household_account_moved', ['from_household' => $householdId, 'to_household' => $newHh, 'user_id' => $userId], 'warning');
    }

    /**
     * A learner belongs to exactly one household (unique student_id).
     * $move = true (school administrator assigning, households merging): the
     * learner moves here from any other household. $move = false (automatic
     * placement): a learner already in a household stays there.
     */
    private function addLearnerRow(int $householdId, int $studentId, ?int $actor, bool $move = true): void
    {
        $current = $this->householdOfLearner($studentId);
        if ($current === $householdId) return;
        if ($current > 0) {
            if (!$move) return;
            $this->db->prepare('UPDATE household_learners SET household_id = ?, placed_by = ? WHERE student_id = ?')
                ->execute([$householdId, $actor, $studentId]);
            return;
        }
        $this->db->prepare('INSERT INTO household_learners (household_id, student_id, placed_by) VALUES (?, ?, ?)')
            ->execute([$householdId, $studentId, $actor]);
    }

    private function householdOfLearner(int $studentId): int
    {
        $stmt = $this->db->prepare('SELECT household_id FROM household_learners WHERE student_id = ? ORDER BY household_id LIMIT 1');
        $stmt->execute([$studentId]);
        return (int) ($stmt->fetchColumn() ?: 0);
    }

    private function markManaged(array $householdIds): void
    {
        $stmt = $this->db->prepare('UPDATE households SET managed = 1 WHERE id = ?');
        foreach ($householdIds as $id) $stmt->execute([(int) $id]);
    }

    /** Every parent of the household is linked to every learner of it. */
    private function linkMembers(int $householdId): int
    {
        if ($householdId <= 0) return 0;
        $parents = $this->parentsOf($householdId);
        $learners = $this->learnersOf($householdId);
        $exists = $this->db->prepare('SELECT 1 FROM student_parents WHERE student_id = ? AND parent_id = ?');
        $insert = $this->db->prepare(
            "INSERT INTO student_parents (student_id, parent_id, relationship, is_primary_contact, is_emergency_contact)
             VALUES (?, ?, 'guardian', 0, 1)"
        );
        $added = 0;
        foreach ($learners as $sid) {
            foreach ($parents as $pid) {
                $exists->execute([$sid, $pid]);
                if ($exists->fetchColumn() !== false) continue;
                $insert->execute([$sid, $pid]);
                $added++;
            }
        }
        $this->ensurePrimaryContacts($learners);
        if ($added > 0) $this->journal('household_linked', ['household_id' => $householdId, 'links_added' => $added]);
        return $added;
    }

    /** A parent keeps only the links to learners of their own household. */
    private function pruneParentLinks(array $parentIds): void
    {
        $touched = [];
        foreach ($parentIds as $pid) {
            $pid = (int) $pid;
            $hh = $this->householdOf($pid);
            $allowed = $hh > 0 ? array_flip($this->learnersOf($hh)) : [];
            $stmt = $this->db->prepare('SELECT student_id FROM student_parents WHERE parent_id = ?');
            $stmt->execute([$pid]);
            foreach (array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)) as $sid) {
                if (!isset($allowed[$sid])) {
                    $this->db->prepare('DELETE FROM student_parents WHERE student_id = ? AND parent_id = ?')->execute([$sid, $pid]);
                    $touched[$sid] = $sid;
                }
            }
        }
        $this->ensurePrimaryContacts(array_values($touched));
    }

    /** Each learner with parents has exactly one primary contact. */
    private function ensurePrimaryContacts(array $studentIds): void
    {
        $count = $this->db->prepare('SELECT COUNT(*) FROM student_parents WHERE student_id = ? AND is_primary_contact = 1');
        $first = $this->db->prepare('SELECT parent_id FROM student_parents WHERE student_id = ? ORDER BY parent_id LIMIT 1');
        $set = $this->db->prepare('UPDATE student_parents SET is_primary_contact = 1, is_emergency_contact = 1 WHERE student_id = ? AND parent_id = ?');
        foreach (array_unique(array_map('intval', $studentIds)) as $sid) {
            $count->execute([$sid]);
            if ((int) $count->fetchColumn() > 0) continue;
            $first->execute([$sid]);
            $pid = (int) ($first->fetchColumn() ?: 0);
            if ($pid > 0) $set->execute([$sid, $pid]);
        }
    }

    private function cleanupEmpty(): void
    {
        $this->db->exec('DELETE FROM households WHERE id NOT IN (SELECT household_id FROM household_parents) AND user_id IS NULL
                          AND id NOT IN (SELECT household_id FROM household_learners)');
    }

    private function learnersWithoutHousehold(): int
    {
        return (int) $this->db->query("SELECT COUNT(*) FROM students WHERE status = 'active' AND id NOT IN (SELECT student_id FROM household_learners)")->fetchColumn();
    }

    private function createAccount(int $householdId, int $personId, string $password): int
    {
        $username = 'household' . $householdId;
        $this->db->prepare(
            "INSERT INTO users (username, password_hash, person_id, status, force_password_change, is_test_user, account_type, data_scope,
                                two_factor_enabled, two_factor_method, created_at, updated_at)
             VALUES (?, ?, ?, 'active', 0, 0, 'real', 'live', 1, 'sms', NOW(), NOW())"
        )->execute([$username, password_hash($password, PASSWORD_DEFAULT), $personId]);
        $userId = (int) $this->db->lastInsertId();
        $this->ensureParentRole($userId);
        return $userId;
    }

    private function ensureParentRole(int $userId): void
    {
        $stmt = $this->db->prepare('SELECT 1 FROM user_roles WHERE user_id = ? AND role_id = ?');
        $stmt->execute([$userId, self::PARENT_ROLE_ID]);
        if ($stmt->fetchColumn() !== false) return;
        if (class_exists(\App\API\Modules\users\UserRoleManager::class)) {
            (new \App\API\Modules\users\UserRoleManager($this->db))->assignRole($userId, self::PARENT_ROLE_ID, false);
            return;
        }
        $this->db->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$userId, self::PARENT_ROLE_ID]);
    }

    /**
     * Households with their parents and learners, built from keyed reads.
     *
     * @param list<array> $rows households rows
     * @return list<array>
     */
    private function assemble(array $rows): array
    {
        if ($rows === []) return [];
        $ids = array_map(static fn ($r) => (int) $r['id'], $rows);
        $in = implode(',', array_fill(0, count($ids), '?'));

        $stmt = $this->db->prepare("SELECT household_id, parent_id FROM household_parents WHERE household_id IN ($in)");
        $stmt->execute($ids);
        $hp = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt = $this->db->prepare("SELECT household_id, student_id FROM household_learners WHERE household_id IN ($in)");
        $stmt->execute($ids);
        $hl = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $parentIds = array_values(array_unique(array_map(static fn ($r) => (int) $r['parent_id'], $hp)));
        $studentIds = array_values(array_unique(array_map(static fn ($r) => (int) $r['student_id'], $hl)));
        $parents = $this->parentCards($parentIds);
        $learners = $this->learnerCards($studentIds);

        $holderPerson = [];
        $userIds = array_values(array_filter(array_map(static fn ($r) => (int) ($r['user_id'] ?? 0), $rows)));
        if ($userIds) {
            $stmt = $this->db->prepare('SELECT id, person_id, username FROM users WHERE id IN (' . implode(',', array_fill(0, count($userIds), '?')) . ')');
            $stmt->execute($userIds);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $u) $holderPerson[(int) $u['id']] = $u;
        }

        $pending = [];
        $stmt = $this->db->prepare("SELECT household_id, COUNT(*) n FROM parent_phone_change_requests WHERE status = 'pending' AND household_id IN ($in) GROUP BY household_id");
        $stmt->execute($ids);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $pending[(int) $r['household_id']] = (int) $r['n'];

        $byHh = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $user = $holderPerson[(int) ($r['user_id'] ?? 0)] ?? null;
            $byHh[$id] = [
                'id' => $id,
                'name' => (string) $r['name'],
                'managed' => (int) $r['managed'] === 1,
                // Access switch as stored. A family with access on but no
                // account yet sets its password at first sign-in (SMS code),
                // so "no account" is not "off".
                'portal_enabled' => (int) $r['portal_enabled'] === 1,
                'has_account' => $user !== null,
                'account_username' => $user['username'] ?? null,
                'account_person_id' => $user ? (int) $user['person_id'] : null,
                'updated_at' => $r['updated_at'] ?? null,
                'parents' => [],
                'learners' => [],
                'pending_requests' => $pending[$id] ?? 0,
            ];
        }
        foreach ($hp as $r) {
            $card = $parents[(int) $r['parent_id']] ?? null;
            if (!$card) continue;
            $card['account_holder'] = $byHh[(int) $r['household_id']]['account_person_id'] === $card['person_id'];
            $byHh[(int) $r['household_id']]['parents'][] = $card;
        }
        foreach ($hl as $r) {
            if (isset($learners[(int) $r['student_id']])) $byHh[(int) $r['household_id']]['learners'][] = $learners[(int) $r['student_id']];
        }
        foreach ($byHh as &$h) {
            usort($h['learners'], static fn ($a, $b) => strnatcmp($a['admission_no'], $b['admission_no']));
            unset($h['account_person_id']);
        }
        return array_values($byHh);
    }

    /** @return array<int, array> parent_id => card */
    private function parentCards(array $parentIds): array
    {
        if ($parentIds === []) return [];
        $in = implode(',', array_fill(0, count($parentIds), '?'));
        $stmt = $this->db->prepare("SELECT id, person_id, status FROM parents WHERE id IN ($in)");
        $stmt->execute($parentIds);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $personIds = array_map(static fn ($r) => (int) $r['person_id'], $rows);
        $persons = [];
        $cps = [];
        if ($personIds) {
            $pin = implode(',', array_fill(0, count($personIds), '?'));
            $stmt = $this->db->prepare("SELECT id, first_name, middle_name, last_name, phone, email FROM persons WHERE id IN ($pin)");
            $stmt->execute($personIds);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) $persons[(int) $p['id']] = $p;
            $stmt = $this->db->prepare("SELECT person_id, contact_value FROM person_contact_points WHERE channel = 'phone' AND person_id IN ($pin) ORDER BY id");
            $stmt->execute($personIds);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) $cps[(int) $c['person_id']][] = $c['contact_value'];
        }
        $out = [];
        foreach ($rows as $r) {
            $p = $persons[(int) $r['person_id']] ?? [];
            $phones = [];
            foreach (array_merge([(string) ($p['phone'] ?? '')], $cps[(int) $r['person_id']] ?? []) as $raw) {
                $c = PhoneNumberNormalizer::normalize($raw);
                if ($c !== null && !self::isPlaceholder($c)) $phones[$c] = $c;
            }
            $out[(int) $r['id']] = [
                'parent_id' => (int) $r['id'],
                'person_id' => (int) $r['person_id'],
                'name' => trim(implode(' ', array_filter([$p['first_name'] ?? '', $p['middle_name'] ?? '', $p['last_name'] ?? ''], static fn ($x) => trim((string) $x) !== ''))),
                'main_phone' => ($m = PhoneNumberNormalizer::normalize((string) ($p['phone'] ?? ''))) !== null && !self::isPlaceholder($m) ? $m : null,
                'phones' => array_values($phones),
                'email' => $p['email'] ?? null,
                'status' => $r['status'],
            ];
        }
        return $out;
    }

    /** @return array<int, array> student_id => card */
    private function learnerCards(array $studentIds): array
    {
        if ($studentIds === []) return [];
        $in = implode(',', array_fill(0, count($studentIds), '?'));
        $stmt = $this->db->prepare("SELECT id, person_id, admission_no, status FROM students WHERE id IN ($in)");
        $stmt->execute($studentIds);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $persons = [];
        $personIds = array_map(static fn ($r) => (int) $r['person_id'], $rows);
        if ($personIds) {
            $stmt = $this->db->prepare('SELECT id, first_name, middle_name, last_name FROM persons WHERE id IN (' . implode(',', array_fill(0, count($personIds), '?')) . ')');
            $stmt->execute($personIds);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) $persons[(int) $p['id']] = $p;
        }
        $out = [];
        foreach ($rows as $r) {
            $p = $persons[(int) $r['person_id']] ?? [];
            $out[(int) $r['id']] = [
                'student_id' => (int) $r['id'],
                'admission_no' => (string) $r['admission_no'],
                'name' => trim(implode(' ', array_filter([$p['first_name'] ?? '', $p['middle_name'] ?? '', $p['last_name'] ?? ''], static fn ($x) => trim((string) $x) !== ''))),
                'status' => $r['status'],
            ];
        }
        return $out;
    }

    /** @return array<int,string> */
    private function parentNames(array $parentIds): array
    {
        return array_map(static fn ($c) => $c['name'], $this->parentCards(array_values(array_unique($parentIds))));
    }

    /** @return array<int,string> */
    private function householdNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) return [];
        $stmt = $this->db->prepare('SELECT id, name FROM households WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute($ids);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int) $r['id']] = (string) $r['name'];
        return $out;
    }

    /** Search parents and learners for the household screens. */
    public function search(string $kind, string $q): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) return [];
        $like = '%' . $q . '%';
        $digits = preg_replace('/\D+/', '', $q) ?? '';
        if ($kind === 'learner') {
            $stmt = $this->db->prepare("SELECT id FROM persons WHERE CONCAT_WS(' ', first_name, middle_name, last_name) LIKE ? LIMIT 200");
            $stmt->execute([$like]);
            $personIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            $ids = [];
            if ($personIds) {
                $s = $this->db->prepare('SELECT id FROM students WHERE person_id IN (' . implode(',', array_fill(0, count($personIds), '?')) . ')');
                $s->execute($personIds);
                $ids = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
            }
            $s = $this->db->prepare('SELECT id FROM students WHERE admission_no LIKE ? LIMIT 20');
            $s->execute([$like]);
            $ids = array_values(array_unique(array_merge($ids, array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN)))));
            $cards = $this->learnerCards(array_slice($ids, 0, 20));
            foreach ($cards as &$c) $c['households'] = $this->householdNames($this->householdsOfLearner($c['student_id']));
            return array_values($cards);
        }
        $stmt = $this->db->prepare("SELECT id FROM persons WHERE CONCAT_WS(' ', first_name, middle_name, last_name) LIKE ? LIMIT 200");
        $stmt->execute([$like]);
        $personIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        if (strlen($digits) >= 6) {
            $canonical = PhoneNumberNormalizer::normalize($digits);
            foreach ($canonical ? $this->parentsWithPhone($canonical) : [] as $pid) {
                $personIds[] = $this->personOf($pid);
            }
        }
        $ids = [];
        if ($personIds) {
            $s = $this->db->prepare('SELECT id FROM parents WHERE person_id IN (' . implode(',', array_fill(0, count($personIds), '?')) . ') LIMIT 20');
            $s->execute(array_values(array_unique($personIds)));
            $ids = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
        }
        $cards = $this->parentCards($ids);
        foreach ($cards as &$c) {
            $hh = $this->householdOf($c['parent_id']);
            $c['household_id'] = $hh;
            $c['household_name'] = $this->householdNames([$hh])[$hh] ?? '';
        }
        return array_values($cards);
    }

    /** @return list<int> */
    private function householdsOfLearner(int $studentId): array
    {
        $stmt = $this->db->prepare('SELECT household_id FROM household_learners WHERE student_id = ?');
        $stmt->execute([$studentId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    private function requestRow(int $id): array
    {
        $stmt = $this->db->prepare('SELECT * FROM parent_phone_change_requests WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('Request not found', 404);
        $row['parent_name'] = $this->parentNames([(int) $row['parent_id']])[(int) $row['parent_id']] ?? '';
        return $row;
    }

    private function requireHousehold(int $id): array
    {
        $stmt = $this->db->prepare("SELECT * FROM households WHERE id = ? AND status = 'active'");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('Household not found', 404);
        return $row;
    }

    private function requireParent(int $parentId): void
    {
        if ($this->personOf($parentId) <= 0) throw new RuntimeException('Parent not found', 404);
    }

    private function requireStudent(int $studentId): void
    {
        $stmt = $this->db->prepare('SELECT 1 FROM students WHERE id = ?');
        $stmt->execute([$studentId]);
        if ($stmt->fetchColumn() === false) throw new RuntimeException('Learner not found', 404);
    }

    private function personOf(int $parentId): int
    {
        $stmt = $this->db->prepare('SELECT person_id FROM parents WHERE id = ?');
        $stmt->execute([$parentId]);
        return (int) ($stmt->fetchColumn() ?: 0);
    }

    private function mainPhone(int $parentId): ?string
    {
        $stmt = $this->db->prepare('SELECT phone FROM persons WHERE id = ?');
        $stmt->execute([$this->personOf($parentId)]);
        $v = $stmt->fetchColumn();
        return $v === false ? null : (string) $v;
    }

    private function defaultName(int $parentId): string
    {
        return $this->uniqueName($this->nameForParents([$parentId]));
    }

    /**
     * The family's surname: the surname of its first parent (lowest id), or
     * the first name when there is no surname, letters only ("Doe").
     *
     * @param list<int> $parentIds
     */
    private function nameForParents(array $parentIds): string
    {
        $parentIds = array_values(array_unique(array_map('intval', $parentIds)));
        sort($parentIds);
        $base = '';
        if ($parentIds !== []) {
            $stmt = $this->db->prepare('SELECT TRIM(COALESCE(p.last_name, \'\')) AS last_name, TRIM(COALESCE(p.first_name, \'\')) AS first_name
                                          FROM parents pa JOIN persons p ON p.id = pa.person_id WHERE pa.id = ?');
            $stmt->execute([$parentIds[0]]);
            $r = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $base = preg_replace('/[^A-Za-z]+/', '', (string) ($r['last_name'] ?? '')) ?: preg_replace('/[^A-Za-z]+/', '', (string) ($r['first_name'] ?? '')) ?: '';
        }
        if ($base === '') $base = 'Family';
        return ucfirst(strtolower(mb_substr($base, 0, 60)));
    }

    /**
     * The family's name is its unique identifier: surname + a 3-digit number,
     * the next free one for that surname (Doe001, Doe002, ...). Numbers are
     * never reused and a name never changes, so it can be quoted at a new
     * admission to put the application in the family.
     */
    private function uniqueName(string $base, int $exceptId = 0): string
    {
        $stmt = $this->db->prepare('SELECT name FROM households WHERE name LIKE ? AND id <> ?');
        $stmt->execute([$base . '%', $exceptId]);
        $max = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $name) {
            if (preg_match('/^' . preg_quote($base, '/') . '(\d{3,})$/i', (string) $name, $m)) $max = max($max, (int) $m[1]);
        }
        return $base . str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);
    }

    /** A name the school types must not belong to another family. */
    private function assertNameFree(string $name, int $exceptId = 0): void
    {
        $stmt = $this->db->prepare('SELECT 1 FROM households WHERE name = ? AND id <> ? LIMIT 1');
        $stmt->execute([$name, $exceptId]);
        if ($stmt->fetchColumn() !== false) {
            throw new RuntimeException('Another family already has the name "' . $name . '". Choose a different name.', 409);
        }
    }


    private function cleanName(string $name): string
    {
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
        if ($name === '') throw new RuntimeException('Give the household a name.', 400);
        return mb_substr($name, 0, 120);
    }

    /** @return list<string> canonical real phones of a parent */
    private function phonesOf(int $parentId): array
    {
        $personId = $this->personOf($parentId);
        if ($personId <= 0) return [];
        $raw = [(string) ($this->mainPhone($parentId) ?? '')];
        $stmt = $this->db->prepare("SELECT contact_value FROM person_contact_points WHERE person_id = ? AND channel = 'phone'");
        $stmt->execute([$personId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $v) $raw[] = (string) $v;
        $out = [];
        foreach ($raw as $v) {
            $c = PhoneNumberNormalizer::normalize($v);
            if ($c !== null && !self::isPlaceholder($c)) $out[$c] = $c;
        }
        return array_values($out);
    }

    /** @return list<int> parents holding $canonical as main or other phone */
    private function parentsWithPhone(string $canonical): array
    {
        $forms = [$canonical, '0' . substr($canonical, 3), '+' . $canonical];
        $marks = implode(',', array_fill(0, count($forms), '?'));
        $personIds = [];
        $stmt = $this->db->prepare("SELECT id FROM persons WHERE phone IN ($marks)");
        $stmt->execute($forms);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) $personIds[(int) $id] = (int) $id;
        $stmt = $this->db->prepare("SELECT person_id FROM person_contact_points WHERE channel = 'phone' AND contact_value IN ($marks)");
        $stmt->execute($forms);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) $personIds[(int) $id] = (int) $id;
        $out = [];
        $stmt = $this->db->prepare('SELECT id FROM parents WHERE person_id = ?');
        foreach ($personIds as $pid) {
            $stmt->execute([$pid]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) $out[] = (int) $id;
        }
        return $out;
    }

    /** Queue an SMS to each real number (best effort). */
    private function notify(array $phones, string $subject, string $body): void
    {
        $contacts = [];
        foreach ($phones as $p) {
            $c = PhoneNumberNormalizer::normalize($p);
            if ($c !== null && !self::isPlaceholder($c)) $contacts[$c] = ['phone' => $c];
        }
        if ($contacts === []) return;
        try {
            (new CommunicationPlatformService($this->db))->queueRenderedForContacts(array_values($contacts), 'sms', $subject, $body, ['source' => 'household_phone_change']);
        } catch (Throwable $e) {
            $this->journal('household_notify_failed', ['error' => $e->getMessage()], 'warning');
        }
    }

    public static function mask(string $canonical): string
    {
        $local = '0' . substr($canonical, 3);
        return substr($local, 0, 4) . '***' . substr($local, -3);
    }

    public static function isPlaceholder(string $canonical): bool
    {
        return preg_match('/^2547000000\d{2}$/', $canonical) === 1;
    }
}
