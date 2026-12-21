<?php
declare(strict_types=1);

require_once __DIR__ . '/ApPhotoPdf.php';

require_once __DIR__ . '/ApBranding.php';

require_once __DIR__ . '/ApId.php';
require_once __DIR__ . '/ApDb.php';
require_once __DIR__ . '/ApSettings.php';
require_once __DIR__ . '/ApTreatments.php';
require_once __DIR__ . '/ApRequests.php';

/**
 * The record of fumigation as the methodology v3.0 templates lay it out (sections A to E, general and perishable variants).
 * document() assembles the whole record from the treatment, its request, readings and signatures. saveDetails() takes the section B/C
 * facts the engine does not otherwise capture; temperatures() takes the perishable temperature readings (section D, up to 7 probes).
 */
final class ApRof
{
    public const TARGETS = ['commodity', 'container', 'packaging', 'other'];
    public const ENCLOSURES = ['sheeted' => 'Sheeted enclosure', 'chamber' => 'Fumigation chamber', 'container' => 'Un-sheeted container(s)', 'container_stack' => 'Stack of containers under sheet', 'other' => 'Other'];
    public const PROBES = ['inside_packaging' => 'Inside packaging', 'pulp' => 'Inserted into pulp'];
    private const MAX_PROBES = 7;
    private const TEXT = ['remedial_action', 'target_other', 'enclosure_other', 'consignment_description', 'loc_street', 'loc_suburb', 'loc_country', 'loc_postcode'];
    private const LIMITS = ['remedial_action' => 500, 'target_other' => 200, 'enclosure_other' => 200, 'consignment_description' => 1000, 'loc_street' => 200, 'loc_suburb' => 100, 'loc_country' => 100, 'loc_postcode' => 20];

    /** @param array<string,mixed> $in only the keys present are changed */
    public static function saveDetails(string $treatmentId, array $in, string $userId = ''): array
    {
        $db = ApDb::get();
        $t = $db->fetchOne('SELECT * FROM ap_treatments WHERE id = ?', [$treatmentId]);
        if (!$t) { throw new InvalidArgumentException('Unknown treatment.'); }
        if (!empty($t['locked_at'])) { throw new ApLockedException('This ROF is signed and read-only. Corrections are made as a new version.'); }
        $set = [];
        foreach (self::TEXT as $k) {
            if (!array_key_exists($k, $in)) { continue; }
            $v = trim((string)$in[$k]);
            if (mb_strlen($v) > self::LIMITS[$k]) { throw new InvalidArgumentException(ucfirst(str_replace('_', ' ', $k)) . ' is too long (limit ' . self::LIMITS[$k] . ' characters).'); }
            $set[$k] = $v === '' ? null : $v;
        }
        foreach (['suitable', 'heaters_used'] as $k) {
            if (!array_key_exists($k, $in) || $in[$k] === '' || $in[$k] === null) { if (array_key_exists($k, $in)) { $set[$k] = null; } continue; }
            if (!in_array((string)$in[$k], ['0', '1'], true) && !is_bool($in[$k]) && !is_int($in[$k])) { throw new InvalidArgumentException(ucfirst(str_replace('_', ' ', $k)) . ' must be yes or no.'); }
            $set[$k] = $in[$k] ? 1 : 0;
        }
        if (array_key_exists('target_of_fumigation', $in)) {
            $list = is_array($in['target_of_fumigation']) ? $in['target_of_fumigation'] : array_filter(explode(',', (string)$in['target_of_fumigation']));
            $list = array_values(array_unique(array_map('strval', $list)));
            foreach ($list as $x) { if (!in_array($x, self::TARGETS, true)) { throw new InvalidArgumentException('Target of fumigation must be commodity, container, packaging or other.'); } }
            $set['target_of_fumigation'] = $list ? implode(',', $list) : null;
        }
        if (array_key_exists('probe_location', $in)) {
            $v = (string)$in['probe_location'];
            if ($v !== '' && !isset(self::PROBES[$v])) { throw new InvalidArgumentException('Temperature probe location must be inside packaging or inserted into pulp.'); }
            $set['probe_location'] = $v === '' ? null : $v;
        }
        foreach (['load_factor_max' => 'Maximum load factor', 'load_factor_est' => 'Estimated load factor', 'retention_pct' => 'Retention rate'] as $k => $label) {
            if (!array_key_exists($k, $in)) { continue; }
            $set[$k] = self::number($in[$k], $label, 0.0, 100.0);
        }
        if (array_key_exists('ct_product', $in)) { $set['ct_product'] = self::number($in['ct_product'], 'CT product', 0.0, 100000.0); }
        if (array_key_exists('min_enclosure_temp_c', $in)) { $set['min_enclosure_temp_c'] = self::number($in['min_enclosure_temp_c'], 'Minimum enclosure temperature', -40.0, 80.0); }
        $m = array_merge($t, $set);
        if ((string)($m['suitable'] ?? '') === '0' && trim((string)($m['remedial_action'] ?? '')) === '') { throw new InvalidArgumentException('Say what remedial action was taken when the consignment was not suitable.'); }
        if ($m['load_factor_est'] !== null && $m['load_factor_max'] !== null && (float)$m['load_factor_est'] > (float)$m['load_factor_max']) { throw new InvalidArgumentException('The estimated load factor is above the maximum.'); }
        if (in_array('other', explode(',', (string)($m['target_of_fumigation'] ?? '')), true) && trim((string)($m['target_other'] ?? '')) === '') { throw new InvalidArgumentException('Describe the other target of fumigation.'); }
        if ((string)($m['enclosure_type'] ?? '') === 'other' && trim((string)($m['enclosure_other'] ?? '')) === '') { throw new InvalidArgumentException('Describe the other enclosure type.'); }
        $port = null;
        if (array_key_exists('port_of_loading', $in)) {
            $port = trim((string)$in['port_of_loading']);
            if (mb_strlen($port) > 100) { throw new InvalidArgumentException('Port of loading is too long (limit 100 characters).'); }
        }
        if (!$set && $port === null) { return []; }
        if ($port !== null) {
            $db->exec("UPDATE ap_consignments SET port_of_loading = " . ($port === '' ? 'NULL' : $db->getPdo()->quote($port)) . " WHERE id IN (SELECT consignment_id FROM ap_treatment_containers WHERE treatment_id = " . $db->getPdo()->quote($treatmentId) . ")");
            $set['port_of_loading'] = 'applied';
        }
        $set['updated_at'] = gmdate('Y-m-d H:i:s');
        $fields = array_keys($set);
        unset($set['port_of_loading']);
        $db->update('ap_treatments', $set, 'id = ?', [$treatmentId]);
        ApTreatments::audit('treatment.rof_details', $treatmentId, ['fields' => $fields, 'user' => $userId]);
        return $fields;
    }

    /** One row of perishable temperature readings: values by probe number (1 to 7), taken at a time, initialled. */
    public static function temperatures(string $treatmentId, DateTimeImmutable $at, array $values, string $initials, string $userId = ''): string
    {
        $db = ApDb::get();
        $t = $db->fetchOne('SELECT rof_type, locked_at FROM ap_treatments WHERE id = ?', [$treatmentId]);
        if (!$t) { throw new InvalidArgumentException('Unknown treatment.'); }
        if (!empty($t['locked_at'])) { throw new ApLockedException('This ROF is signed and read-only. Corrections are made as a new version.'); }
        if ($t['rof_type'] !== 'perishable') { throw new ApTreatmentError('Temperature readings belong to perishable records only.'); }
        $initials = strtoupper(trim($initials));
        if (!preg_match('/^[A-Z]{1,6}$/', $initials)) { throw new InvalidArgumentException('Enter the fumigator\'s initials (letters only).'); }
        $clean = [];
        foreach ($values as $probe => $v) {
            $n = (int)$probe;
            if ($n < 1 || $n > self::MAX_PROBES) { throw new InvalidArgumentException('Probe numbers run from 1 to ' . self::MAX_PROBES . '.'); }
            if (trim((string)$v) === '') { continue; }
            $clean[$n] = self::number($v, "Probe $n temperature", -40.0, 80.0);
        }
        if (!$clean) { throw new InvalidArgumentException('Enter at least one temperature.'); }
        if ($at->getTimestamp() > time() + 300) { throw new InvalidArgumentException('A reading cannot be dated in the future.'); }
        $id = ApId::uuid();
        ksort($clean);
        $db->insert('ap_temp_readings', ['id' => $id, 'treatment_id' => $treatmentId, 'taken_at' => $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'initials' => $initials, 'values_json' => json_encode($clean), 'created_by' => $userId]);
        ApTreatments::audit('treatment.temperatures', $treatmentId, ['reading_id' => $id, 'probes' => array_keys($clean)]);
        return $id;
    }

    /** Before gassing the record must still be open: planned or pre-checked, not signed. */
    private static function openPlan(string $treatmentId): array
    {
        $db = ApDb::get();
        $t = $db->fetchOne('SELECT * FROM ap_treatments WHERE id = ?', [$treatmentId]);
        if (!$t) { throw new InvalidArgumentException('Unknown record of fumigation.'); }
        if (!empty($t['locked_at'])) { throw new ApLockedException('This ROF is signed and read-only. Corrections are made as a new version.'); }
        if (!in_array($t['status'], ['planned', 'prechecked'], true)) { throw new ApTreatmentError('The enclosure can only be changed before gassing starts.'); }
        return $t;
    }

    /** What the pre-treatment check worked out belongs to the old enclosure, so it is cleared and the check is done again. */
    private static function resetCheck(string $treatmentId): void
    {
        ApDb::get()->update('ap_treatments', ['status' => 'planned', 'height_m' => null, 'depth_m' => null, 'length_m' => null, 'volume_m3' => null, 'dose_rate_used' => null, 'dose_g' => null, 'updated_at' => gmdate('Y-m-d H:i:s')], 'id = ?', [$treatmentId]);
    }

    private static function checkEnclosure(string $type, string $other, int $containers): string
    {
        if (!isset(self::ENCLOSURES[$type])) { throw new InvalidArgumentException('Choose where the gas is applied.'); }
        if ($type === 'container' && $containers > 1) { throw new InvalidArgumentException('Un-sheeted container fumigation has one record per container. Move the container to its own record first.'); }
        $other = trim($other);
        if ($type === 'other' && $other === '') { throw new InvalidArgumentException('Describe the other enclosure type.'); }
        return $type === 'other' ? mb_substr($other, 0, 200) : '';
    }

    /** The site visit finds a different enclosure is needed (for example one container has to be sheeted). Only before gassing. */
    public static function changeEnclosure(string $treatmentId, string $type, string $other, string $userId = ''): void
    {
        $t = self::openPlan($treatmentId);
        $n = (int)ApDb::get()->fetchOne('SELECT COUNT(*) AS n FROM ap_treatment_containers WHERE treatment_id = ?', [$treatmentId])['n'];
        $other = self::checkEnclosure($type, $other, $n);
        ApDb::get()->update('ap_treatments', ['enclosure_type' => $type, 'enclosure_other' => $other === '' ? null : $other], 'id = ?', [$treatmentId]);
        self::resetCheck($treatmentId);
        ApTreatments::audit('treatment.enclosure_changed', $treatmentId, ['from' => $t['enclosure_type'], 'to' => $type, 'user' => $userId]);
    }

    /** One container leaves a record that holds several and gets a record of its own (same plan), with its own enclosure. @return string the new treatment id */
    public static function splitContainer(string $treatmentId, string $consignmentId, string $type, string $other = '', string $userId = ''): string
    {
        $db = ApDb::get();
        $t = self::openPlan($treatmentId);
        $rows = $db->fetchAll('SELECT consignment_id FROM ap_treatment_containers WHERE treatment_id = ?', [$treatmentId]);
        if (!in_array($consignmentId, array_column($rows, 'consignment_id'), true)) { throw new InvalidArgumentException('That container is not part of this record.'); }
        if (count($rows) < 2) { throw new InvalidArgumentException('This record has only one container. Change its enclosure instead.'); }
        $other = self::checkEnclosure($type, $other, 1);
        $db->beginTransaction();
        try {
            $ref = (string)($db->fetchOne('SELECT reference FROM ap_requests WHERE id = ?', [$t['request_id']])['reference'] ?? '');
            $seq = (int)$db->fetchOne('SELECT COUNT(*) AS n FROM ap_treatments WHERE request_id = ?', [$t['request_id']])['n'] + 1;
            while ($db->fetchOne('SELECT id FROM ap_treatments WHERE rof_no = ?', [$ref . '-' . $seq])) { $seq++; }
            $new = ApId::uuid();
            $db->insert('ap_treatments', ['id' => $new, 'request_id' => $t['request_id'], 'rof_no' => $ref . '-' . $seq, 'rof_type' => $t['rof_type'], 'status' => 'planned', 'schedule_id' => $t['schedule_id'],
                'technician_id' => $t['technician_id'], 'officer_id' => $t['officer_id'], 'scheduled_start' => $t['scheduled_start'], 'site_lat' => $t['site_lat'], 'site_lng' => $t['site_lng'],
                'fumigation_type' => $t['fumigation_type'], 'enclosure_type' => $type, 'enclosure_other' => $other === '' ? null : $other, 'version' => 1, 'created_at' => gmdate('Y-m-d H:i:s')]);
            $db->update('ap_treatment_containers', ['treatment_id' => $new], 'treatment_id = ? AND consignment_id = ?', [$treatmentId, $consignmentId]);
            self::resetCheck($treatmentId);   // what is left is a different load
            $db->commit();
        } catch (Throwable $e) {
            $db->rollback();
            throw $e;
        }
        ApTreatments::audit('treatment.container_split', $treatmentId, ['consignment' => $consignmentId, 'new_treatment' => $new, 'enclosure' => $type, 'user' => $userId]);
        return $new;
    }

    /** The technician corrects one container line of their own record (until it is signed). The same checks as the customer form apply. @param array<string,mixed> $in */
    public static function saveContainer(string $treatmentId, string $consignmentId, array $in, string $userId = ''): void
    {
        if (!ApDb::get()->fetchOne('SELECT id FROM ap_treatment_containers WHERE treatment_id = ? AND consignment_id = ?', [$treatmentId, $consignmentId])) {
            throw new InvalidArgumentException('That container is not part of this record.');
        }
        ApRequests::updateConsignment($consignmentId, $in, $userId);
        ApTreatments::audit('treatment.container_edited', $treatmentId, ['consignment' => $consignmentId, 'fields' => array_keys($in), 'user' => $userId]);
    }

    /**
     * One page of records for the list: newest first, searched by reference, client, site, container or commodity, optionally one status.
     * Staff without the all-records permission see only their own. @return array{rows:array<int,array<string,mixed>>,total:int}
     */
    public static function listRecords(bool $all, string $userId, string $q, string $status, int $page, int $per, string $type = '', string $sort = '', string $origin = '', string $destination = '', string $from = '', string $to = ''): array
    {
        $db = ApDb::get();
        $per = max(1, min(100, $per));
        $page = max(1, $page);
        $where = []; $args = [];
        if (!$all) { $where[] = 't.technician_id IN (SELECT id FROM ap_technicians WHERE user_id = ?)'; $args[] = $userId; }
        $q = trim($q);
        if ($q !== '') {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%';   // '!' is the escape character, which works the same on MySQL and SQLite
            $where[] = "(r.reference LIKE ? ESCAPE '!' OR r.customer_name LIKE ? ESCAPE '!' OR r.site_address LIKE ? ESCAPE '!' OR EXISTS (SELECT 1 FROM ap_treatment_containers tc JOIN ap_consignments c ON c.id = tc.consignment_id WHERE tc.treatment_id = t.id AND (c.container_no LIKE ? ESCAPE '!' OR c.commodity LIKE ? ESCAPE '!')))";
            array_push($args, $like, $like, $like, $like, $like);
        }
        if (in_array($type, ['general', 'perishable'], true)) { $where[] = 't.rof_type = ?'; $args[] = $type; }
        foreach (['origin' => $origin, 'destination' => $destination] as $col => $val) {   // a record matches when any of its containers has that country
            $val = trim($val);
            if ($val === '') { continue; }
            $where[] = 'EXISTS (SELECT 1 FROM ap_treatment_containers tc JOIN ap_consignments c ON c.id = tc.consignment_id WHERE tc.treatment_id = t.id AND c.' . $col . ' = ?)';
            $args[] = $val;
        }
        // planned start between two moments: a bare date means the whole UTC day, a full timestamp is used as given (the screen sends its local day as UTC times)
        foreach ([['from', trim($from), '>=', ' 00:00:00'], ['to', trim($to), '<', ' 00:00:00']] as [$k, $v, $op, $pad]) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) { $v .= $pad; if ($k === 'to') { $v = gmdate('Y-m-d H:i:s', (int)strtotime($v . ' UTC') + 86400); } }
            elseif (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v)) { continue; }
            $where[] = 't.scheduled_start ' . $op . ' ?'; $args[] = $v;
        }
        $base = ' FROM ap_treatments t JOIN ap_requests r ON r.id = t.request_id';
        $wBase = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $counts = [];   // per status, with the search and type applied but not the status itself, so the filter chips always show what each would give
        foreach ($db->fetchAll('SELECT t.status AS s, COUNT(*) AS n' . $base . $wBase . ' GROUP BY t.status', $args) as $c) { $counts[(string)$c['s']] = (int)$c['n']; }
        if ($status !== '') { $where[] = 't.status = ?'; $args[] = $status; }
        $w = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $from = $base . $w;
        ksort($counts);
        $order = ['start_asc' => 't.scheduled_start ASC, t.id', 'client_asc' => 'r.customer_name ASC, t.id', 'client_desc' => 'r.customer_name DESC, t.id', 'ref_asc' => 'r.reference ASC, t.id', 'ref_desc' => 'r.reference DESC, t.id'][$sort] ?? 't.scheduled_start DESC, t.id';
        $total = (int)($db->fetchOne('SELECT COUNT(*) AS n' . $from, $args)['n'] ?? 0);
        $rows = $db->fetchAll('SELECT t.id, t.status, t.rof_type, t.rof_no, t.scheduled_start, r.reference, r.customer_name, r.site_address, (SELECT k.full_name FROM ap_technicians k WHERE k.id = t.technician_id) AS technician' . $from . ' ORDER BY ' . $order . ' LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per), $args);
        foreach ($rows as &$row) {
            $cs = $db->fetchAll('SELECT c.container_no, c.commodity FROM ap_treatment_containers tc JOIN ap_consignments c ON c.id = tc.consignment_id WHERE tc.treatment_id = ? ORDER BY c.container_no', [$row['id']]);
            $row['container_nos'] = implode(', ', array_filter(array_map(static fn($c) => (string)$c['container_no'], $cs), static fn($x) => $x !== ''));
            $row['commodity'] = implode(', ', array_values(array_unique(array_filter(array_map(static fn($c) => trim((string)$c['commodity']), $cs), static fn($x) => $x !== ''))));
        }
        unset($row);
        return ['rows' => $rows, 'total' => $total, 'counts' => $counts];
    }

    /** Attach an uploaded picture to the record (one list for the whole form; viewed for audit and verification). */
    public static function attach(string $treatmentId, string $fileId, string $userId = '', bool $allowPdf = false): void
    {
        $db = ApDb::get();
        $t = $db->fetchOne('SELECT id, locked_at, status FROM ap_treatments WHERE id = ?', [$treatmentId]);
        if (!$t) { throw new InvalidArgumentException('Unknown treatment.'); }
        if (!self::isTechnician($treatmentId, $userId)) { throw new InvalidArgumentException('Only the technician on this record can upload to it.'); }
        // A closed record, even a signed one, can still take supporting photos and documents (each is audited); they do not change what was signed.
        if (!empty($t['locked_at']) && $t['status'] !== 'closed') { throw new ApLockedException('This record is signed and read-only.'); }
        $file = $db->fetchOne('SELECT id, mime FROM ap_files WHERE id = ?', [$fileId]);
        if (!$file) { throw new InvalidArgumentException('The file was not uploaded correctly. Upload it again.'); }
        // Records take pictures only. The one PDF allowed is the one we make ourselves from a technician's pictures (attachPhotosPdf).
        if (!$allowPdf && strncmp((string)$file['mime'], 'image/', 6) !== 0) { throw new InvalidArgumentException('Only pictures can be added to a record.'); }
        if ($db->fetchOne('SELECT id FROM ap_treatment_files WHERE treatment_id = ? AND file_id = ?', [$treatmentId, $fileId])) { return; }
        $db->insert('ap_treatment_files', ['id' => ApId::uuid(), 'treatment_id' => $treatmentId, 'file_id' => $fileId, 'created_by' => $userId, 'created_at' => gmdate('Y-m-d H:i:s')]);
        ApTreatments::audit('treatment.attachment_added', $treatmentId, ['file' => $fileId, 'user' => $userId]);
    }

    /** True when this signed-in user is the technician assigned to the record (the only person who may delete its uploads). */
    public static function isTechnician(string $treatmentId, string $userId): bool
    {
        if ($userId === '') { return false; }
        return (bool)ApDb::get()->fetchOne('SELECT t.id FROM ap_treatments t JOIN ap_technicians a ON a.id = t.technician_id WHERE t.id = ? AND a.user_id = ?', [$treatmentId, $userId]);
    }

    /**
     * Delete a file attached to the record (so a corrected one can be uploaded; only the record's technician may). Photos taken with a reading are evidence and cannot be removed here.
     * The same rules as attach(): a signed open record is read-only. The removal is audited; the file leaves the disk unless another record still uses it.
     */
    public static function detach(string $treatmentId, string $fileId, string $userId = ''): void
    {
        $db = ApDb::get();
        $t = $db->fetchOne('SELECT id, locked_at, status FROM ap_treatments WHERE id = ?', [$treatmentId]);
        if (!$t) { throw new InvalidArgumentException('Unknown treatment.'); }
        if (!self::isTechnician($treatmentId, $userId)) { throw new InvalidArgumentException('Only the technician on this record can delete its uploads.'); }
        if (!empty($t['locked_at']) && $t['status'] !== 'closed') { throw new ApLockedException('This record is signed and read-only.'); }
        $row = $db->fetchOne('SELECT id FROM ap_treatment_files WHERE treatment_id = ? AND file_id = ?', [$treatmentId, $fileId]);
        if (!$row) { throw new InvalidArgumentException('That file is not an attachment of this record.'); }
        $db->exec("DELETE FROM ap_treatment_files WHERE id = '" . str_replace("'", "''", (string)$row['id']) . "'");
        $other = $db->fetchOne('SELECT id FROM ap_treatment_files WHERE file_id = ?', [$fileId]) ?: $db->fetchOne('SELECT id FROM ap_reading_set_files WHERE file_id = ?', [$fileId]);
        if (!$other) { ApUploads::remove($fileId); }
        ApTreatments::audit('treatment.attachment_removed', $treatmentId, ['file' => $fileId, 'user' => $userId]);
    }

    /**
     * Combine several photos into one compressed PDF and attach that PDF to the record (the same rules as attach(): a signed open record is read-only).
     * @param string[] $fileIds ap_files ids returned by the upload endpoint
     * @return array{file_id:string,pages:int}
     */
    public static function attachPhotosPdf(string $treatmentId, array $fileIds, string $userId = '', ?int $perPage = null): array
    {
        $db = ApDb::get();
        $t = $db->fetchOne('SELECT id, rof_no, locked_at, status FROM ap_treatments WHERE id = ?', [$treatmentId]);
        if (!$t) { throw new InvalidArgumentException('Unknown treatment.'); }
        if (!self::isTechnician($treatmentId, $userId)) { throw new InvalidArgumentException('Only the technician on this record can upload to it.'); }
        if (!empty($t['locked_at']) && $t['status'] !== 'closed') { throw new ApLockedException('This record is signed and read-only.'); }
        $label = trim((string)($t['rof_no'] ?? '')) !== '' ? (string)$t['rof_no'] : substr($treatmentId, 0, 8);
        $pdf = ApPhotoPdf::storePdf($fileIds, 'Photos ' . $label . ' ' . gmdate('Ymd-His') . '.pdf', 'photo_pdf', $userId, 'rof', null, $perPage);
        self::attach($treatmentId, $pdf['file_id'], $userId, true);
        foreach ($fileIds as $fid) { ApUploads::remove((string)$fid); }   // the PDF holds the photos; keep only that on disk
        return ['file_id' => $pdf['file_id'], 'pages' => $pdf['pages'], 'photos' => $pdf['photos']];
    }

    /** Files on the record: those attached to it, then photos taken with earlier readings. @return array<int,array<string,mixed>> */
    public static function attachments(string $treatmentId): array
    {
        $db = ApDb::get();
        $out = [];
        foreach ($db->fetchAll('SELECT tf.file_id, tf.created_at, f.original_name, f.mime, f.bytes FROM ap_treatment_files tf JOIN ap_files f ON f.id = tf.file_id WHERE tf.treatment_id = ? ORDER BY tf.created_at', [$treatmentId]) as $r) {
            $out[] = ['file_id' => $r['file_id'], 'name' => (string)($r['original_name'] ?: 'file'), 'mime' => (string)$r['mime'], 'size' => (int)$r['bytes'], 'at' => $r['created_at'], 'source' => 'record'];
        }
        foreach ($db->fetchAll('SELECT rsf.file_id, rs.taken_at, f.original_name, f.mime, f.bytes FROM ap_reading_set_files rsf JOIN ap_reading_sets rs ON rs.id = rsf.reading_set_id JOIN ap_files f ON f.id = rsf.file_id WHERE rs.treatment_id = ? ORDER BY rs.taken_at', [$treatmentId]) as $r) {
            $out[] = ['file_id' => $r['file_id'], 'name' => (string)($r['original_name'] ?: 'reading photo'), 'mime' => (string)$r['mime'], 'size' => (int)$r['bytes'], 'at' => $r['taken_at'], 'source' => 'reading'];
        }
        return $out;
    }

    /** The whole record in paper order. Values are as stored (UTC times), nothing here is calculated beyond what the template shows. */
    public static function document(string $treatmentId, string $viewerUserId = ''): array
    {
        $db = ApDb::get();
        $t = $db->fetchOne('SELECT * FROM ap_treatments WHERE id = ?', [$treatmentId]);
        if (!$t) { throw new InvalidArgumentException('Unknown treatment.'); }
        $r = $db->fetchOne('SELECT * FROM ap_requests WHERE id = ?', [$t['request_id']]) ?: [];
        $s = $db->fetchOne('SELECT * FROM ap_schedules WHERE id = ?', [(string)$t['schedule_id']]) ?: [];
        $tech = $t['technician_id'] ? ($db->fetchOne('SELECT full_name, accreditation_no, registration_no, signature_file_id FROM ap_technicians WHERE id = ?', [$t['technician_id']]) ?: []) : [];
        $officer = $t['officer_id'] ? ($db->fetchOne('SELECT full_name, designation, email FROM ap_officers WHERE id = ?', [$t['officer_id']]) ?: []) : [];
        $containers = $db->fetchAll('SELECT tc.id, tc.consignment_id, tc.result, tc.core_temp_c, tc.tlv_ppm, tc.tlv_at, c.container_no, c.seal_no, c.commodity, c.origin, c.destination, c.quantity, c.port_of_loading, c.container_size, c.movement, c.purpose, c.stated_volume_m3 FROM ap_treatment_containers tc JOIN ap_consignments c ON c.id = tc.consignment_id WHERE tc.treatment_id = ? ORDER BY c.container_no', [$treatmentId]);
        $serials = [];
        foreach (json_decode((string)($t['equipment_ids'] ?? '[]'), true) ?: [] as $eid) {
            $e = $db->fetchOne('SELECT kind, name, serial_no FROM ap_equipment WHERE id = ?', [$eid]);
            if ($e && $e['kind'] === 'detector' && (string)$e['serial_no'] !== '') { $serials[] = (string)$e['serial_no']; }
        }
        $sets = $db->fetchAll('SELECT id, stage, taken_at, initials, standard, equilibrium_pct FROM ap_reading_sets WHERE treatment_id = ? ORDER BY taken_at, created_at', [$treatmentId]);
        foreach ($sets as &$set) {
            $rows = $db->fetchAll('SELECT container_id, location, value, meets FROM ap_readings WHERE reading_set_id = ? ORDER BY container_id, location', [$set['id']]);
            $set['values'] = $rows;
        }
        unset($set);
        $temps = array_map(fn ($x) => ['taken_at' => $x['taken_at'], 'initials' => $x['initials'], 'values' => json_decode((string)$x['values_json'], true) ?: []],
            $db->fetchAll('SELECT taken_at, initials, values_json FROM ap_temp_readings WHERE treatment_id = ? ORDER BY taken_at', [$treatmentId]));
        $sigs = $db->fetchAll('SELECT role, signer_name, signer_designation, signed_at, version FROM ap_signatures WHERE treatment_id = ? ORDER BY signed_at', [$treatmentId]);
        $mb = (float)($t['mb_fraction'] ?? 1);
        $perishable = $t['rof_type'] === 'perishable';
        return [
            'variant' => $perishable ? 'perishable' : 'general',
            'title' => $perishable ? 'Record of treatment – Methyl bromide fumigation (perishable commodity)' : 'Record of fumigation – Methyl bromide fumigation (non-perishable commodity)',
            'request_id' => $t['request_id'],
            'status' => $t['status'], 'locked' => !empty($t['locked_at']),
            'A' => ['full_name' => $tech['full_name'] ?? '', 'accreditation_no' => $tech['accreditation_no'] ?? ($tech['registration_no'] ?? '')],
            'B' => [
                'provider_id' => (string)ApSettings::get('treatment_provider_id', ''), 'client' => trim((string)($r['customer_name'] ?? '') . "\n" . (string)($r['customer_address'] ?? '')),
                'job_no' => ($t['rof_no'] ?? '') !== '' ? (string)$t['rof_no'] : (string)($r['reference'] ?? ''), 'order_no' => (string)($r['reference'] ?? ''), 'street' => $t['loc_street'] ?? ($r['site_address'] ?? ''), 'suburb' => ($t['loc_suburb'] ?? '') !== '' ? $t['loc_suburb'] : (string)($r['site_town'] ?? ''), 'country' => ($t['loc_country'] ?? '') !== '' ? $t['loc_country'] : 'Fiji', 'postcode' => $t['loc_postcode'] ?? '',
                'description' => $t['consignment_description'] ?? '', 'port_of_loading' => (string)($containers[0]['port_of_loading'] ?? ''), 'targets' => array_values(array_filter(explode(',', (string)($t['target_of_fumigation'] ?? '')))), 'target_other' => $t['target_other'] ?? '',
                'containers' => $containers,
            ],
            'C' => [
                'schedule' => ['name' => $s['name'] ?? '', 'dose_rate' => $s['dose_rate'] ?? null, 'exposure_hours' => $s['exposure_hours'] ?? null, 'min_temp_c' => $s['min_temp_c'] ?? null],
                'suitable' => $t['suitable'] === null ? null : (int)$t['suitable'], 'remedial_action' => $t['remedial_action'] ?? '',
                'enclosure_type' => $t['enclosure_type'], 'enclosure_label' => self::ENCLOSURES[(string)$t['enclosure_type']] ?? (string)$t['enclosure_type'], 'enclosure_other' => $t['enclosure_other'] ?? '',
                'length_m' => $t['length_m'], 'height_m' => $t['height_m'], 'width_m' => $t['depth_m'], 'volume_m3' => $t['volume_m3'],
                'fumigation_type' => $t['fumigation_type'], 'forecast_min_c' => $t['forecast_min_c'], 'min_enclosure_temp_c' => $t['min_enclosure_temp_c'], 'heaters_used' => $t['heaters_used'] === null ? null : (int)$t['heaters_used'],
                'dose_rate_used' => $t['dose_rate_used'], 'calculated_dose_g' => $t['dose_g'], 'chloropicrin' => $mb < 1, 'chloropicrin_pct' => $mb < 1 ? round((1 - $mb) * 100, 1) : null, 'applied_g' => $t['applied_g'],
                'retention_pct' => $t['retention_pct'], 'ct_product' => $t['ct_product'], 'probe_location' => $t['probe_location'], 'load_factor_max' => $t['load_factor_max'], 'load_factor_est' => $t['load_factor_est'],
            ],
            'D' => [
                'serials' => $serials, 'injected_at' => $t['injected_at'], 'start_point_at' => $t['start_point_at'], 'ventilation_at' => $t['ventilation_at'], 'topup_at' => $t['topup_at'], 'topup_g' => $t['topup_g'],
                'reading_sets' => $sets, 'temperatures' => $temps, 'tlv' => array_map(fn ($c) => ['container_no' => $c['container_no'], 'ppm' => $c['tlv_ppm'], 'at' => $c['tlv_at']], $containers),
            ],
            'F' => ['attachments' => self::attachments($treatmentId), 'can_delete' => self::isTechnician($treatmentId, $viewerUserId), 'can_upload' => self::isTechnician($treatmentId, $viewerUserId)],
            'E' => ['signatures' => $sigs, 'results' => array_map(fn ($c) => ['container_no' => $c['container_no'], 'result' => $c['result']], $containers), 'officer' => $officer, 'fumigator_has_signature' => !empty($tech['signature_file_id'])],
        ];
    }

    /** document() plus the signature image paths the PDF needs (server paths: never sent to the browser). */
    public static function pdfData(string $treatmentId): array
    {
        $d = self::document($treatmentId);
        $assets = [];
        foreach (ApDb::get()->fetchAll('SELECT role, image_file_id FROM ap_signatures WHERE treatment_id = ? AND image_file_id IS NOT NULL ORDER BY signed_at', [$treatmentId]) as $r) {
            if (class_exists('ApUploads')) { $assets[(string)$r['role']] = ApUploads::path((string)$r['image_file_id']); }
        }
        $d['_assets'] = $assets;
        $d['_branding'] = class_exists('ApBranding') ? ApBranding::load() : [];
        return $d;
    }

    private static function number(mixed $v, string $label, float $min, float $max): ?float
    {
        if ($v === null || trim((string)$v) === '') { return null; }
        if (!is_numeric($v) || !is_finite((float)$v) || (float)$v < $min || (float)$v > $max) { throw new InvalidArgumentException("$label must be a number between $min and $max."); }
        return (float)$v;
    }
}
