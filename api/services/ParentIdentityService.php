<?php

declare(strict_types=1);

namespace App\API\Services;

use PDO;

/**
 * One person is one parent record.
 *
 * A phone number belongs to one family. When a parent is entered (admission,
 * import, edit) the phone decides the family and the name decides the person:
 *   - same phone and the same name, or a spelling of it (Otieno /
 *     Otiyeno, Lazaro / Lazarus, Ann / Anna Doe): the existing parent is
 *     reused, never duplicated;
 *   - same phone and a different name (mother and father on one phone): a
 *     separate parent, who joins the household of that phone.
 * The old system did neither, which produced 40 duplicate parents and
 * children attached to the wrong parent.
 */
final class ParentIdentityService
{
    public function __construct(private PDO $db)
    {
    }

    /**
     * The existing parent this person is, or null when it is a new person.
     *
     * @param list<string|null> $phones
     */
    public function find(array $phones, string $firstName, string $lastName, ?string $email = null): ?int
    {
        $name = trim($firstName . ' ' . $lastName);
        $canonical = [];
        foreach ($phones as $phone) {
            $c = PhoneNumberNormalizer::normalize((string) $phone);
            if ($c !== null && !preg_match('/^2547000000\d\d$/', $c)) $canonical[$c] = $c;
        }
        if ($canonical !== []) {
            foreach ($this->parentsWithPhones(array_values($canonical)) as $candidate) {
                if ($name === '' || self::samePerson($candidate['name'], $name)) {
                    return (int) $candidate['parent_id'];
                }
            }
        }
        $email = strtolower(trim((string) $email));
        if ($email !== '') {
            $stmt = $this->db->prepare(
                'SELECT pa.id FROM parents pa JOIN persons p ON p.id = pa.person_id WHERE LOWER(p.email) = ? ORDER BY pa.id LIMIT 1'
            );
            $stmt->execute([$email]);
            $id = (int) ($stmt->fetchColumn() ?: 0);
            if ($id > 0) return $id;
        }
        return null;
    }

    /**
     * Two names of one person: one contains the other, or they are spelled
     * closely, or the first names are spellings of each other (the caller has
     * already matched the phone).
     */
    public static function samePerson(string $a, string $b): bool
    {
        $ta = self::tokens($a);
        $tb = self::tokens($b);
        if ($ta === [] || $tb === []) return true;
        if (array_diff($ta, $tb) === [] || array_diff($tb, $ta) === []) return true;
        $sa = $ta; sort($sa);
        $sb = $tb; sort($sb);
        if (self::ratio(implode(' ', $sa), implode(' ', $sb)) >= 0.84) return true;
        $fa = $ta[0];
        $fb = $tb[0];
        if (self::ratio($fa, $fb) >= 0.75 || str_starts_with($fa, $fb) || str_starts_with($fb, $fa)) return true;
        // Same surname and first names that sound alike (Lazaro / Lazarus).
        // A sound key shorter than 3 is too loose (two different short names).
        if (count($ta) > 1 && count($tb) > 1 && end($ta) === end($tb)) {
            $ma = metaphone($fa);
            $mb = metaphone($fb);
            if (min(strlen($ma), strlen($mb)) >= 3 && (str_starts_with($ma, $mb) || str_starts_with($mb, $ma))) return true;
        }
        return false;
    }

    /** @return list<string> lowercase letter-only words */
    private static function tokens(string $name): array
    {
        $clean = preg_replace('/[^a-z ]+/', ' ', strtolower($name)) ?? '';
        return array_values(array_filter(explode(' ', $clean), static fn ($t) => $t !== ''));
    }

    private static function ratio(string $a, string $b): float
    {
        if ($a === '' && $b === '') return 1.0;
        similar_text($a, $b, $percent);
        return $percent / 100;
    }

    /** @return list<array{parent_id:int, name:string}> parents holding any of these numbers, oldest first */
    private function parentsWithPhones(array $canonical): array
    {
        $in = implode(',', array_fill(0, count($canonical), '?'));
        $stmt = $this->db->prepare(
            "SELECT DISTINCT pa.id AS parent_id, TRIM(CONCAT_WS(' ', p.first_name, p.last_name)) AS name
               FROM parents pa
               JOIN persons p ON p.id = pa.person_id
              WHERE p.phone IN ($in)
                 OR EXISTS (SELECT 1 FROM person_contact_points c
                             WHERE c.person_id = p.id AND c.channel = 'phone' AND c.contact_value IN ($in))
              ORDER BY pa.id"
        );
        $stmt->execute(array_merge($canonical, $canonical));
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
