<?php

declare(strict_types=1);

namespace App\API\Services;

use App\API\Includes\FileLogger;
use PDO;
use RuntimeException;

/**
 * Chaplaincy ministry messages: verse of the day, prayer of the day, words of
 * encouragement, theme of the term and theme of the year.
 *
 *  - The Chaplain writes them (the School Administrator and Director may too).
 *  - A daily message is shared now, or scheduled for its day and shared by
 *    the ticker that morning (processScheduled), as an in-app notification
 *    to staff, parents or everyone. Each person is notified once per message.
 *  - today() is what everyone sees: today's verse and prayer, the latest
 *    encouragement, and the current themes.
 */
final class MinistryMessageService
{
    public const MANAGE_ROLES = [24, 3, 4];
    public const KINDS = [
        'verse' => 'Verse of the day', 'prayer' => 'Prayer of the day', 'encouragement' => 'Encouragement',
        'theme_term' => 'Theme of the term', 'theme_year' => 'Theme of the year',
    ];
    /** Scheduled messages go out from this hour on their day. */
    private const SHARE_HOUR = 6;

    private NotificationService $notifier;

    public function __construct(private PDO $db, ?NotificationService $notifier = null)
    {
        $this->notifier = $notifier ?? new NotificationService($db);
    }

    public static function canManage(array $roleIds): bool
    {
        return (bool) array_intersect(array_map('intval', $roleIds), self::MANAGE_ROLES);
    }

    /** What a person sees today. $audience: 'staff' or 'parents'. */
    public function today(string $audience): array
    {
        $aud = $audience === 'parents' ? ['everyone', 'parents'] : ['everyone', 'staff'];
        $in = "'" . implode("','", $aud) . "'";
        $pick = function (string $kind) use ($in): ?array {
            $st = $this->db->prepare("SELECT id, kind, title, body, scripture_ref, bible_version, share_date FROM ministry_messages
                                       WHERE kind = ? AND status = 'shared' AND audience IN ($in) AND share_date <= CURDATE()
                                       ORDER BY share_date DESC, id DESC LIMIT 1");
            $st->execute([$kind]);
            return $st->fetch(PDO::FETCH_ASSOC) ?: null;
        };
        $verse = $pick('verse');
        $prayer = $pick('prayer');
        $enc = $pick('encouragement');
        [$termId, $yearId] = $this->currentTermAndYear();
        $theme = function (string $kind, ?int $ref) use ($in): ?array {
            if (!$ref) return null;
            $col = $kind === 'theme_term' ? 'academic_year_term_id' : 'academic_year_id';
            $st = $this->db->prepare("SELECT id, kind, title, body, scripture_ref, bible_version FROM ministry_messages
                                       WHERE kind = ? AND $col = ? AND status IN ('shared','scheduled') AND audience IN ($in) ORDER BY id DESC LIMIT 1");
            $st->execute([$kind, $ref]);
            return $st->fetch(PDO::FETCH_ASSOC) ?: null;
        };
        $today = date('Y-m-d');
        return [
            'date' => $today,
            // A verse or prayer from an earlier day is shown, marked as not today's.
            'verse' => $verse ? $verse + ['is_today' => $verse['share_date'] === $today] : null,
            'prayer' => $prayer ? $prayer + ['is_today' => $prayer['share_date'] === $today] : null,
            'encouragement' => $enc,
            'theme_term' => $theme('theme_term', $termId),
            'theme_year' => $theme('theme_year', $yearId),
        ];
    }

    /** The Chaplain's list: upcoming and recent, with the terms and years for themes. */
    public function list(array $f = []): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (!empty($f['kind']) && isset(self::KINDS[$f['kind']])) { $where[] = 'kind = ?'; $params[] = $f['kind']; }
        if (!empty($f['status'])) { $where[] = 'status = ?'; $params[] = $f['status']; }
        else $where[] = "status <> 'archived'";
        $st = $this->db->prepare('SELECT * FROM ministry_messages WHERE ' . implode(' AND ', $where)
            . " ORDER BY FIELD(status,'scheduled','draft','shared','archived'), COALESCE(share_date, DATE(created_at)) DESC, id DESC LIMIT 300");
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        [$terms, $years] = $this->periods();
        foreach ($rows as &$r) {
            $r['kind_label'] = self::KINDS[$r['kind']] ?? $r['kind'];
            $r['period_label'] = $r['academic_year_term_id'] ? ($terms[(int) $r['academic_year_term_id']]['name'] ?? '') : ($r['academic_year_id'] ? ($years[(int) $r['academic_year_id']] ?? '') : '');
        }
        unset($r);
        [$curTerm, $curYear] = $this->currentTermAndYear();
        return [
            'messages' => $rows,
            'kinds' => self::KINDS,
            'terms' => array_values($terms),
            'years' => array_map(static fn ($id, $code) => ['id' => $id, 'name' => $code], array_keys($years), $years),
            'current_term_id' => $curTerm,
            'current_year_id' => $curYear,
        ];
    }

    public function save(array $d, int $userId): array
    {
        $kind = (string) ($d['kind'] ?? '');
        if (!isset(self::KINDS[$kind])) throw new RuntimeException('Choose what you are sharing.');
        $body = trim((string) ($d['body'] ?? ''));
        if (mb_strlen($body) < 3) throw new RuntimeException($kind === 'verse' ? 'Write the verse.' : 'Write the message.');
        $ref = trim((string) ($d['scripture_ref'] ?? '')) ?: null;
        if ($kind === 'verse' && !$ref) throw new RuntimeException('Give the reference, for example Philippians 4:13.');
        $audience = in_array($d['audience'] ?? '', ['everyone', 'staff', 'parents'], true) ? $d['audience'] : 'everyone';
        $date = null; $termId = null; $yearId = null;
        if ($kind === 'theme_term') {
            $termId = (int) ($d['academic_year_term_id'] ?? 0);
            if (!$termId || !isset($this->periods()[0][$termId])) throw new RuntimeException('Choose the term.');
        } elseif ($kind === 'theme_year') {
            $yearId = (int) ($d['academic_year_id'] ?? 0);
            if (!$yearId || !isset($this->periods()[1][$yearId])) throw new RuntimeException('Choose the year.');
        } else {
            $date = (string) ($d['share_date'] ?? date('Y-m-d'));
            $dt = \DateTime::createFromFormat('!Y-m-d', $date);
            if (!$dt || $dt->format('Y-m-d') !== $date) throw new RuntimeException('Choose the day it is for.');
            if ($date < date('Y-m-d')) throw new RuntimeException('Choose today or a later day.');
        }
        $id = (int) ($d['id'] ?? 0);
        $fields = [$kind, trim((string) ($d['title'] ?? '')) ?: null, mb_substr($body, 0, 5000), $ref ? mb_substr($ref, 0, 120) : null,
            trim((string) ($d['bible_version'] ?? '')) ? mb_substr(trim((string) $d['bible_version']), 0, 20) : null, $date, $yearId, $termId, $audience];
        if ($id) {
            $cur = $this->row($id);
            if (!$cur) throw new RuntimeException('Message not found.', 404);
            if ($cur['status'] === 'shared' && !str_starts_with($kind, 'theme')) throw new RuntimeException('This message has already been shared. Write a new one instead.', 409);
            $this->db->prepare('UPDATE ministry_messages SET kind = ?, title = ?, body = ?, scripture_ref = ?, bible_version = ?, share_date = ?,
                                       academic_year_id = ?, academic_year_term_id = ?, audience = ? WHERE id = ?')
                ->execute(array_merge($fields, [$id]));
        } else {
            $this->db->prepare('INSERT INTO ministry_messages (kind, title, body, scripture_ref, bible_version, share_date, academic_year_id, academic_year_term_id, audience, status, created_by)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute(array_merge($fields, ['draft', $userId]));
            $id = (int) $this->db->lastInsertId();
        }
        $action = (string) ($d['action'] ?? 'draft');
        if ($action === 'share') return $this->share($id);
        if ($action === 'schedule') {
            $this->db->prepare("UPDATE ministry_messages SET status = 'scheduled' WHERE id = ? AND status <> 'shared'")->execute([$id]);
            // Scheduling for today after the sharing hour sends it now.
            $r = $this->row($id);
            if ($r['share_date'] && $r['share_date'] <= date('Y-m-d') && (int) date('G') >= self::SHARE_HOUR) return $this->share($id);
        }
        return $this->row($id);
    }

    /** Share a message now: notify its audience (once each). */
    public function share(int $id): array
    {
        $m = $this->row($id);
        if (!$m) throw new RuntimeException('Message not found.', 404);
        if ($m['status'] === 'archived') throw new RuntimeException('This message was withdrawn.', 409);
        $recipients = $this->audienceUserIds($m['audience']);
        $title = match ($m['kind']) {
            'verse' => 'Verse of the day' . ($m['scripture_ref'] ? ': ' . $m['scripture_ref'] : ''),
            'prayer' => 'Prayer of the day',
            'encouragement' => $m['title'] ?: 'A word of encouragement',
            'theme_term' => 'Theme of the term' . ($m['title'] ? ': ' . $m['title'] : ''),
            'theme_year' => 'Theme of the year' . ($m['title'] ? ': ' . $m['title'] : ''),
        };
        $sent = 0;
        foreach (array_chunk($recipients, 500) as $chunk) {
            $sent += $this->notifier->push($chunk, 'ministry', $title, mb_substr($m['body'], 0, 400), 'low', [
                'reference_type' => 'ministry_message', 'reference_id' => $id, 'reminder_window' => 'share',
            ]);
        }
        $this->db->prepare("UPDATE ministry_messages SET status = 'shared', shared_at = COALESCE(shared_at, NOW()), recipients = recipients + ?,
                                   share_date = COALESCE(share_date, CURDATE()) WHERE id = ?")->execute([$sent, $id]);
        FileLogger::write('chaplaincy', ['type' => 'ministry_shared', 'message_id' => $id, 'kind' => $m['kind'], 'recipients' => $sent]);
        return $this->row($id);
    }

    public function archive(int $id): array
    {
        $st = $this->db->prepare("UPDATE ministry_messages SET status = 'archived' WHERE id = ?");
        $st->execute([$id]);
        if (!$st->rowCount()) throw new RuntimeException('Message not found.', 404);
        return $this->row($id);
    }

    /** Ticker: share scheduled messages whose day has come (from 06:00). */
    public function processScheduled(?int $now = null): array
    {
        $now = $now ?? time();
        if ((int) date('G', $now) < self::SHARE_HOUR) return ['shared' => 0];
        $st = $this->db->prepare("SELECT id FROM ministry_messages WHERE status = 'scheduled' AND share_date IS NOT NULL AND share_date <= ? ORDER BY share_date LIMIT 20");
        $st->execute([date('Y-m-d', $now)]);
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) { $this->share((int) $id); $n++; }
        return ['shared' => $n];
    }

    private function row(int $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM ministry_messages WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function audienceUserIds(string $audience): array
    {
        $ids = [];
        if ($audience !== 'parents') $ids = $this->notifier->allStaffUserIds();
        if ($audience !== 'staff') {
            $persons = array_map('intval', $this->db->query("SELECT person_id FROM parents WHERE status = 'active' AND person_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN));
            foreach (array_chunk($persons, 500) as $chunk) {
                $ids = array_merge($ids, array_map('intval', $this->db->query("SELECT id FROM users WHERE status = 'active' AND person_id IN (" . implode(',', $chunk) . ')')->fetchAll(PDO::FETCH_COLUMN)));
            }
        }
        return array_values(array_unique($ids));
    }

    /** [terms by id => {id, name, opening_date, closing_date}, years by id => code] */
    private function periods(): array
    {
        $years = [];
        foreach ($this->db->query('SELECT id, year_code FROM ' . ReadReplicaService::qualifiedRef('academic_years') . ' ORDER BY start_date DESC') as $y) $years[(int) $y['id']] = $y['year_code'];
        $names = [];
        foreach ($this->db->query('SELECT id, name FROM terms') as $n) $names[(int) $n['id']] = $n['name'];
        $terms = [];
        foreach ($this->db->query('SELECT id, academic_year_id, term_id, opening_date, closing_date FROM ' . ReadReplicaService::qualifiedRef('academic_year_terms') . ' ORDER BY opening_date DESC') as $t) {
            $terms[(int) $t['id']] = ['id' => (int) $t['id'], 'name' => ($names[(int) $t['term_id']] ?? 'Term') . ', ' . ($years[(int) $t['academic_year_id']] ?? ''),
                'academic_year_id' => (int) $t['academic_year_id'], 'opening_date' => $t['opening_date'], 'closing_date' => $t['closing_date']];
        }
        return [$terms, $years];
    }

    /** The term in session (else the last one opened) and its year. */
    private function currentTermAndYear(): array
    {
        [$terms] = $this->periods();
        $today = date('Y-m-d');
        $pick = null;
        foreach ($terms as $t) { // newest first
            if ($t['opening_date'] && $t['opening_date'] <= $today) { $pick = $t; break; }
        }
        return [$pick['id'] ?? null, $pick['academic_year_id'] ?? null];
    }
}
