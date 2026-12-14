<?php
declare(strict_types=1);

require_once __DIR__ . '/ApId.php';
require_once __DIR__ . '/ApDb.php';

/** Supervising officers: the biosecurity officers who sign off treatments. Active officers are offered on the Record of Fumigation. */
final class ApOfficers
{
    /** @param array<string,mixed> $in optional 'id' updates an existing officer. @return string officer id */
    public static function save(array $in): string
    {
        $name = trim((string)($in['full_name'] ?? ''));
        if ($name === '') { throw new InvalidArgumentException('Full name is required'); }
        $email = trim((string)($in['email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { throw new InvalidArgumentException('That email address does not look right.'); }
        $status = (string)($in['status'] ?? 'active');
        if (!in_array($status, ['active', 'inactive'], true)) { throw new InvalidArgumentException('Status must be active or inactive'); }
        $designation = trim((string)($in['designation'] ?? ''));
        $data = ['full_name' => $name, 'designation' => $designation !== '' ? $designation : null, 'email' => $email !== '' ? $email : null, 'status' => $status];
        $db = ApDb::get();
        if (!empty($in['id'])) {
            $db->update('ap_officers', $data, 'id = ?', [(string)$in['id']]);
            return (string)$in['id'];
        }
        $data['id'] = ApId::uuid();
        $data['created_at'] = gmdate('Y-m-d H:i:s');
        $db->insert('ap_officers', $data);
        return $data['id'];
    }

    /** @return array{items:array<int,array<string,mixed>>,counts:array<string,int>} */
    public static function view(): array
    {
        $db = ApDb::get();
        $items = $db->fetchAll('SELECT * FROM ap_officers ORDER BY full_name');
        $signed = [];
        try { foreach ($db->fetchAll('SELECT officer_id, COUNT(*) AS n FROM ap_treatments WHERE officer_id IS NOT NULL GROUP BY officer_id') as $r) { $signed[(string)$r['officer_id']] = (int)$r['n']; } } catch (Throwable $e) { /* older install */ }
        $active = 0; $noEmail = 0;
        foreach ($items as &$o) {
            $o['treatments'] = $signed[(string)$o['id']] ?? 0;
            if ($o['status'] === 'active') { $active++; if (trim((string)($o['email'] ?? '')) === '') { $noEmail++; } }
        }
        unset($o);
        return ['items' => $items, 'counts' => ['total' => count($items), 'active' => $active, 'inactive' => count($items) - $active, 'no_email' => $noEmail]];
    }
}
