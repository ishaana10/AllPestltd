<?php
declare(strict_types=1);

/**
 * All Pest tables. ensure() is idempotent and self-healing, like NuCustomerRequests::ensureSchema().
 * DDL is portable between MySQL (production) and SQLite (unit tests); MySQL-only KEY lines are added by driver.
 * Money and quantities are DECIMAL; times are UTC DATETIME; ids are CHAR(36) UUIDs (see ApId).
 */
final class ApSchema
{
    /** @param object $db NuDatabase (or a stand-in exposing getDriverName() and exec()) */
    public static function ensure(object $db): void
    {
        $mysql = $db->getDriverName() === 'mysql';
        $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
        foreach (self::tables() as $name => [$columns, $keys]) {
            $extra = ($mysql && $keys) ? ', ' . implode(', ', array_map(fn ($k) => "KEY ($k)", $keys)) : '';
            $db->exec("CREATE TABLE IF NOT EXISTS ap_{$name} ({$columns}{$extra}){$suffix}");
        }
        // Columns added after the first release (installs made before then do not have them).
        foreach ([
            'jobs' => ['photo_ids' => 'TEXT NULL', 'photos_pdf_file_id' => 'CHAR(36) NULL', 'customer_qty' => 'VARCHAR(40) NULL', 'vessel' => 'VARCHAR(200) NULL', 'container_nos' => 'TEXT NULL', 'qty_20ft' => 'INT NULL', 'qty_40ft' => 'INT NULL'],
            'job_certs' => ['container_nos' => 'TEXT NULL', 'content_sha256' => 'CHAR(64) NULL'],
            'requests' => ['photos_pdf_file_id' => 'CHAR(36) NULL', 'extra_pdf_ids' => 'TEXT NULL', 'container_list' => 'TEXT NULL', 'site_town' => 'VARCHAR(60) NULL', 'erpx_party_id' => 'INT NULL', 'erpx_tenant_id' => 'INT NULL'],
            'invoice_lines' => ['item_name' => 'VARCHAR(200) NULL'],
            'invoices' => ['adjusted_from' => 'DECIMAL(12,2) NULL', 'sent_at' => 'DATETIME NULL', 'sent_to' => 'VARCHAR(200) NULL', 'sent_by' => 'VARCHAR(64) NULL'],
            'consignments' => ['port_of_loading' => 'VARCHAR(100) NULL', 'movement' => 'VARCHAR(20) NULL', 'purpose' => 'VARCHAR(30) NULL', 'stated_volume_m3' => 'DECIMAL(10,3) NULL', 'container_size' => 'VARCHAR(10) NULL'],
            // Record of fumigation fields the methodology templates ask for (section B and C of the ROF).
            // The officer stamps the certificate PDF in Acrobat and uploads it back; the QR page reads these.
            'certificates' => ['officer_file_id' => 'CHAR(36) NULL', 'officer_sha256' => 'CHAR(64) NULL', 'officer_signed_at' => 'DATETIME NULL', 'officer_name' => 'VARCHAR(150) NULL', 'officer_designation' => 'VARCHAR(150) NULL', 'revoked_at' => 'DATETIME NULL', 'revoked_reason' => 'VARCHAR(200) NULL'],
            'treatments' => ['rof_no' => 'VARCHAR(40) NULL', 'suitable' => 'TINYINT NULL', 'remedial_action' => 'TEXT NULL', 'heaters_used' => 'TINYINT NULL', 'min_enclosure_temp_c' => 'DECIMAL(5,1) NULL',
                'target_of_fumigation' => 'VARCHAR(100) NULL', 'target_other' => 'VARCHAR(200) NULL', 'enclosure_other' => 'VARCHAR(200) NULL', 'consignment_description' => 'TEXT NULL',
                'loc_street' => 'VARCHAR(200) NULL', 'loc_suburb' => 'VARCHAR(100) NULL', 'loc_country' => 'VARCHAR(100) NULL', 'loc_postcode' => 'VARCHAR(20) NULL',
                'probe_location' => 'VARCHAR(20) NULL', 'load_factor_max' => 'DECIMAL(5,1) NULL', 'load_factor_est' => 'DECIMAL(5,1) NULL', 'retention_pct' => 'DECIMAL(5,1) NULL', 'ct_product' => 'DECIMAL(8,2) NULL'],
            'officers' => ['email' => 'VARCHAR(200) NULL'],
            'technicians' => ['phone' => 'VARCHAR(40) NULL', 'email' => 'VARCHAR(200) NULL'],
            'technician_files' => ['kind' => "VARCHAR(20) NOT NULL DEFAULT 'other'", 'doc_no' => 'VARCHAR(80) NULL', 'expires_on' => 'DATE NULL', 'created_by' => 'VARCHAR(64) NULL'],
            // stock: methyl bromide lots and pest-control chemicals share one book; quantities are in the lot's unit (g or ml), and use on a job points back at the job
            'equipment' => ['make_model' => 'VARCHAR(150) NULL', 'location' => 'VARCHAR(150) NULL', 'calibration_interval_months' => 'INT NULL', 'last_calibrated_on' => 'DATE NULL'],
            'stock_lots' => ['product_kind' => "VARCHAR(20) NOT NULL DEFAULT 'methyl_bromide'", 'product' => 'VARCHAR(150) NULL', 'unit' => "VARCHAR(4) NOT NULL DEFAULT 'g'", 'low_level' => 'DECIMAL(12,2) NULL'],
            'stock_movements' => ['job_id' => 'CHAR(36) NULL'],
        ] as $table => $cols) {
            foreach ($cols as $col => $def) {
                try { $db->exec("ALTER TABLE ap_{$table} ADD COLUMN {$col} {$def}"); } catch (Throwable $e) { /* already there */ }
            }
        }
        self::backfillRofNumbers($db);
        self::seedLookups($db);
    }

    /** Countries (full ISO list, Fiji first) and the small movement / purpose lists. Seeded once; after that the tables belong to the admin. */
    private static function seedLookups(object $db): void
    {
        try {
            if ((int)$db->fetchOne('SELECT COUNT(*) AS n FROM ap_countries')['n'] === 0) {
                if (!class_exists('ApCountryList')) { require_once __DIR__ . '/ApCountryList.php'; }
                $db->beginTransaction();
                foreach (ApCountryList::ALL as $iso => $name) { $db->insert('ap_countries', ['iso2' => $iso, 'name' => $name, 'sort' => $iso === 'FJ' ? 1 : 100, 'active' => 1]); }
                $db->commit();
            }
            if ((int)$db->fetchOne('SELECT COUNT(*) AS n FROM ap_lookups')['n'] === 0) {
                foreach ([['movement', 'import', 'Import', 1], ['movement', 'export', 'Export', 2], ['purpose', 'commercial', 'Commercial', 1], ['purpose', 'personal', 'Personal', 2]] as [$k, $c, $l, $o]) {
                    $db->insert('ap_lookups', ['kind' => $k, 'code' => $c, 'label' => $l, 'sort' => $o, 'active' => 1]);
                }
            }
        } catch (Throwable $e) { error_log('[ApSchema] seeding lookups: ' . $e->getMessage()); }
    }

    /** Records made before each one had its own number get {request reference}-{n}, in creation order within the request. */
    private static function backfillRofNumbers(object $db): void
    {
        try {
            $rows = $db->fetchAll('SELECT t.id, t.request_id, r.reference FROM ap_treatments t JOIN ap_requests r ON r.id = t.request_id WHERE t.rof_no IS NULL ORDER BY t.request_id, t.created_at, t.id');
            foreach ($rows as $row) {
                $n = (int)$db->fetchOne('SELECT COUNT(*) AS n FROM ap_treatments WHERE request_id = ? AND rof_no IS NOT NULL', [$row['request_id']])['n'] + 1;
                $db->exec('UPDATE ap_treatments SET rof_no = ' . $db->getPdo()->quote($row['reference'] . '-' . $n) . ' WHERE id = ' . $db->getPdo()->quote($row['id']));
            }
        } catch (Throwable $e) { /* nothing to backfill yet */ }
    }

    /** @return array<string,array{0:string,1:array<int,string>}> table => [column definitions, mysql index columns] */
    private static function tables(): array
    {
        $id = 'id CHAR(36) NOT NULL PRIMARY KEY';
        $created = 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP';
        $updated = 'updated_at DATETIME NULL';
        return [
            // A local copy of this ERPX company's customers and products. conn_key = hash of ERPX address + API key, so two ERPX companies never mix.
            'erpx_products' => [$id . ', conn_key CHAR(40) NOT NULL, product_code VARCHAR(80) NOT NULL, name VARCHAR(200) NULL, unit VARCHAR(40) NULL, selling_price DECIMAL(14,2) NOT NULL DEFAULT 0, synced_at DATETIME NULL', ['conn_key']],
            'erpx_parties' => [$id . ', conn_key CHAR(40) NOT NULL, erpx_id INT NOT NULL, party_code VARCHAR(60) NULL, name VARCHAR(200) NOT NULL, email VARCHAR(200) NULL, tin VARCHAR(60) NULL, phone VARCHAR(60) NULL, address TEXT NULL, synced_at DATETIME NULL', ['conn_key']],
            // One row per spraying / misting / fogging job a technician makes. It hangs off an ap_requests row (job_type = the service) so customers, invoices, emails and ERPX posting are shared with fumigation.
            'jobs' => [$id . ', request_id CHAR(36) NOT NULL, job_no VARCHAR(30) NOT NULL, service VARCHAR(20) NOT NULL, status VARCHAR(12) NOT NULL DEFAULT \'open\', technician_id CHAR(36) NULL, job_date DATE NOT NULL, '
                . 'qty DECIMAL(10,2) NOT NULL DEFAULT 1, unit VARCHAR(10) NOT NULL DEFAULT \'m2\', target_pests VARCHAR(300) NULL, chemical VARCHAR(150) NULL, chemical_qty DECIMAL(10,3) NULL, chemical_unit VARCHAR(10) NULL, '
                . 'dilution VARCHAR(60) NULL, notes TEXT NULL, customer_qty VARCHAR(40) NULL, vessel VARCHAR(200) NULL, container_nos TEXT NULL, qty_20ft INT NULL, qty_40ft INT NULL, created_by VARCHAR(64) NULL, completed_at DATETIME NULL, ' . $created . ', ' . $updated, ['request_id', 'technician_id']],
            // The certificate of treatment a fogging job produces (one per job). The technician signature is the one stored on their profile; the officer draws theirs on a pad.
            'job_certs' => [$id . ', job_id CHAR(36) NOT NULL, cert_no VARCHAR(20) NOT NULL, status VARCHAR(10) NOT NULL DEFAULT \'draft\', agent VARCHAR(200) NULL, origin VARCHAR(100) NULL, destination VARCHAR(100) NULL, vessel VARCHAR(200) NULL, container_nos TEXT NULL, '
                . 'description VARCHAR(300) NULL, areas TEXT NULL, place VARCHAR(300) NULL, duration VARCHAR(60) NULL, treated_at DATETIME NULL, cleared_at DATETIME NULL, method VARCHAR(60) NULL, chemical VARCHAR(150) NULL, dose VARCHAR(80) NULL, '
                . 'technician_names VARCHAR(300) NULL, tech_signature_file_id CHAR(36) NULL, officer_name VARCHAR(150) NULL, officer_designation VARCHAR(150) NULL, officer_signature_file_id CHAR(36) NULL, officer_signed_at DATETIME NULL, issued_at DATETIME NULL, content_sha256 CHAR(64) NULL, '
                . $created . ', ' . $updated, ['job_id']],
            'settings' => ['setting_key VARCHAR(100) NOT NULL PRIMARY KEY, setting_value TEXT NULL, ' . $updated, []],
            'files' => [$id . ', purpose VARCHAR(40) NOT NULL, original_name VARCHAR(255) NULL, stored_name VARCHAR(255) NULL, mime VARCHAR(100) NULL, '
                . 'bytes INTEGER NOT NULL DEFAULT 0, sha256 CHAR(64) NULL, uploader VARCHAR(64) NULL, device VARCHAR(255) NULL, ' . $created, ['sha256']],
            'technicians' => [$id . ', user_id CHAR(36) NULL, full_name VARCHAR(150) NOT NULL, registration_no VARCHAR(80) NULL, registration_expiry DATE NULL, '
                . 'accreditation_no VARCHAR(80) NULL, signature_file_id CHAR(36) NULL, status VARCHAR(20) NOT NULL DEFAULT \'active\', ' . $created . ', ' . $updated, ['user_id']],
            'technician_files' => [$id . ', technician_id CHAR(36) NOT NULL, file_id CHAR(36) NOT NULL, label VARCHAR(100) NULL, ' . $created, ['technician_id']],
            'officers' => [$id . ', full_name VARCHAR(150) NOT NULL, designation VARCHAR(150) NULL, email VARCHAR(200) NULL, status VARCHAR(20) NOT NULL DEFAULT \'active\', ' . $created, []],
            'equipment' => [$id . ', kind VARCHAR(40) NOT NULL, name VARCHAR(150) NOT NULL, serial_no VARCHAR(100) NULL, status VARCHAR(20) NOT NULL DEFAULT \'in_service\', '
                . 'next_audit_due DATE NULL, expiry_date DATE NULL, notes TEXT NULL, ' . $created . ', ' . $updated, ['status']],
            'stock_files' => [$id . ', lot_id CHAR(36) NOT NULL, file_id CHAR(36) NOT NULL, label VARCHAR(150) NULL, created_by VARCHAR(64) NULL, ' . $created, ['lot_id']],
            'equipment_files' => [$id . ', equipment_id CHAR(36) NOT NULL, file_id CHAR(36) NOT NULL, label VARCHAR(150) NULL, created_by VARCHAR(64) NULL, ' . $created, ['equipment_id']],
            'equipment_records' => [$id . ', equipment_id CHAR(36) NOT NULL, kind VARCHAR(20) NOT NULL DEFAULT \'calibration\', done_on DATE NOT NULL, next_due DATE NULL, provider VARCHAR(150) NULL, certificate_no VARCHAR(80) NULL, '
                . 'result VARCHAR(12) NOT NULL DEFAULT \'pass\', note TEXT NULL, file_id CHAR(36) NULL, created_by VARCHAR(64) NULL, ' . $created, ['equipment_id']],
            'equipment_log' => [$id . ', equipment_id CHAR(36) NOT NULL, kind VARCHAR(20) NOT NULL, note TEXT NULL, user_id VARCHAR(64) NULL, ' . $created, ['equipment_id']],
            'schedules' => [$id . ', name VARCHAR(150) NOT NULL, treatment_type VARCHAR(20) NOT NULL, dose_rate DECIMAL(10,2) NOT NULL, exposure_hours DECIMAL(8,2) NOT NULL, '
                . 'min_temp_c DECIMAL(5,1) NOT NULL DEFAULT 21, compensation_allowed TINYINT NOT NULL DEFAULT 0, topups_allowed TINYINT NOT NULL DEFAULT 1, '
                . 'retention_class VARCHAR(10) NOT NULL DEFAULT \'standard\', active TINYINT NOT NULL DEFAULT 1, notes TEXT NULL, ' . $created . ', ' . $updated, []],
            'stock_lots' => [$id . ', lot_ref VARCHAR(80) NOT NULL, description VARCHAR(200) NULL, mb_fraction DECIMAL(4,3) NOT NULL DEFAULT 1, ' . $created, []],
            'stock_movements' => [$id . ', lot_id CHAR(36) NOT NULL, kind VARCHAR(10) NOT NULL, grams DECIMAL(12,2) NOT NULL, treatment_id CHAR(36) NULL, reason TEXT NULL, '
                . 'discrepancy TINYINT NOT NULL DEFAULT 0, user_id VARCHAR(64) NULL, ' . $created, ['lot_id', 'treatment_id']],
            'requests' => [$id . ', reference VARCHAR(30) NOT NULL UNIQUE, job_type VARCHAR(30) NOT NULL DEFAULT \'fumigation\', status VARCHAR(20) NOT NULL DEFAULT \'new\', '
                . 'customer_name VARCHAR(200) NOT NULL, customer_email VARCHAR(200) NOT NULL, customer_phone VARCHAR(50) NULL, customer_tin VARCHAR(50) NULL, customer_address TEXT NULL, '
                . 'site_address TEXT NULL, site_lat DECIMAL(9,6) NULL, site_lng DECIMAL(9,6) NULL, requested_date DATE NULL, client_token VARCHAR(64) NULL UNIQUE, '
                . 'ip VARCHAR(45) NULL, notes TEXT NULL, container_list TEXT NULL, ' . $created . ', ' . $updated, ['status']],
            'consignments' => [$id . ', request_id CHAR(36) NOT NULL, container_no VARCHAR(30) NULL, seal_no VARCHAR(40) NULL, commodity VARCHAR(200) NULL, origin VARCHAR(100) NULL, '
                . 'destination VARCHAR(100) NULL, quantity VARCHAR(80) NULL, bol_file_id CHAR(36) NULL, ' . $created, ['request_id']],
            'treatments' => [$id . ', request_id CHAR(36) NOT NULL, rof_type VARCHAR(20) NOT NULL DEFAULT \'general\', status VARCHAR(20) NOT NULL DEFAULT \'planned\', '
                . 'schedule_id CHAR(36) NULL, technician_id CHAR(36) NULL, officer_id CHAR(36) NULL, scheduled_start DATETIME NULL, site_lat DECIMAL(9,6) NULL, site_lng DECIMAL(9,6) NULL, '
                . 'fumigation_type VARCHAR(20) NOT NULL DEFAULT \'ambient\', enclosure_type VARCHAR(30) NULL, height_m DECIMAL(8,3) NULL, depth_m DECIMAL(8,3) NULL, length_m DECIMAL(8,3) NULL, '
                . 'volume_m3 DECIMAL(10,3) NULL, mb_fraction DECIMAL(4,3) NOT NULL DEFAULT 1, dose_rate_used DECIMAL(10,2) NULL, dose_g DECIMAL(12,2) NULL, applied_g DECIMAL(12,2) NULL, '
                . 'lot_id CHAR(36) NULL, equipment_ids TEXT NULL, forecast_min_c DECIMAL(5,1) NULL, forecast_source TEXT NULL, forecast_retrieved_at DATETIME NULL, forecast_json TEXT NULL, '
                . 'injected_at DATETIME NULL, start_point_at DATETIME NULL, ventilation_at DATETIME NULL, whole_gram TINYINT NOT NULL DEFAULT 0, increment_g DECIMAL(10,2) NULL, topup_at DATETIME NULL, topup_g DECIMAL(12,2) NULL, topup_extension_h DECIMAL(6,2) NULL, result VARCHAR(10) NULL, version INTEGER NOT NULL DEFAULT 1, locked_at DATETIME NULL, '
                . 'closed_at DATETIME NULL, admin_verified_by VARCHAR(64) NULL, admin_verified_at DATETIME NULL, ' . $created . ', ' . $updated, ['request_id', 'technician_id']],
            'treatment_containers' => [$id . ', treatment_id CHAR(36) NOT NULL, consignment_id CHAR(36) NOT NULL UNIQUE, result VARCHAR(10) NULL, core_temp_c DECIMAL(5,1) NULL, tlv_ppm DECIMAL(8,2) NULL, tlv_at DATETIME NULL, verified_by VARCHAR(64) NULL, verified_at DATETIME NULL', ['treatment_id']],
            'treatment_versions' => [$id . ', treatment_id CHAR(36) NOT NULL, version INTEGER NOT NULL, snapshot TEXT NOT NULL, reason TEXT NULL, user_id VARCHAR(64) NULL, ' . $created
                . ', UNIQUE (treatment_id, version)', []],
            'reading_sets' => [$id . ', treatment_id CHAR(36) NOT NULL, client_uuid CHAR(36) NOT NULL UNIQUE, stage VARCHAR(30) NOT NULL, taken_at DATETIME NOT NULL, initials VARCHAR(10) NOT NULL, '
                . 'standard DECIMAL(10,2) NULL, equilibrium_pct DECIMAL(7,3) NULL, result_json TEXT NULL, version INTEGER NOT NULL DEFAULT 1, created_by VARCHAR(64) NULL, ' . $created, ['treatment_id']],
            'countries' => ['iso2 CHAR(2) NOT NULL PRIMARY KEY, name VARCHAR(100) NOT NULL, sort INTEGER NOT NULL DEFAULT 100, active TINYINT NOT NULL DEFAULT 1', []],
            'lookups' => ['kind VARCHAR(20) NOT NULL, code VARCHAR(30) NOT NULL, label VARCHAR(100) NOT NULL, sort INTEGER NOT NULL DEFAULT 100, active TINYINT NOT NULL DEFAULT 1, PRIMARY KEY (kind, code)', []],
            'reading_set_files' => [$id . ', reading_set_id CHAR(36) NOT NULL, file_id CHAR(36) NOT NULL', ['reading_set_id']],
            'treatment_files' => [$id . ', treatment_id CHAR(36) NOT NULL, file_id CHAR(36) NOT NULL, created_by VARCHAR(64) NULL, created_at DATETIME NULL', ['treatment_id']],
            'readings' => [$id . ', reading_set_id CHAR(36) NOT NULL, container_id CHAR(36) NOT NULL, location VARCHAR(30) NOT NULL, value DECIMAL(10,2) NOT NULL, meets TINYINT NULL', ['reading_set_id']],
            'signatures' => [$id . ', treatment_id CHAR(36) NOT NULL, role VARCHAR(12) NOT NULL, signer_name VARCHAR(150) NOT NULL, signer_designation VARCHAR(150) NULL, user_id VARCHAR(64) NULL, '
                . 'image_file_id CHAR(36) NULL, signed_at DATETIME NOT NULL, device VARCHAR(255) NULL, version INTEGER NOT NULL DEFAULT 1', ['treatment_id']],
            'certificates' => [$id . ', treatment_id CHAR(36) NOT NULL, container_id CHAR(36) NOT NULL UNIQUE, number VARCHAR(30) NOT NULL, content_sha256 CHAR(64) NOT NULL, '
                . 'issued_at DATETIME NULL, emailed_at DATETIME NULL, email_pending TINYINT NOT NULL DEFAULT 0, verified_by VARCHAR(64) NULL, verified_at DATETIME NULL, ' . $created, ['treatment_id']],
            'officer_links' => [$id . ', treatment_id CHAR(36) NOT NULL, token_sha256 CHAR(64) NOT NULL UNIQUE, officer_email VARCHAR(200) NULL, expires_at DATETIME NOT NULL, created_by VARCHAR(64) NULL, created_at DATETIME NULL, last_used_at DATETIME NULL, last_ip VARCHAR(64) NULL', ['treatment_id']],
            'certificate_numbers' => [$id . ', number VARCHAR(30) NOT NULL UNIQUE, container_id CHAR(36) NULL, allocated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP', []],
            'invoice_links' => [$id . ', request_id CHAR(36) NOT NULL UNIQUE, state VARCHAR(12) NOT NULL DEFAULT \'pending\', erpx_invoice_id INTEGER NULL, erpx_invoice_no VARCHAR(60) NULL, '
                . 'attempts INTEGER NOT NULL DEFAULT 0, last_error TEXT NULL, next_attempt_at DATETIME NULL, ' . $created . ', ' . $updated, []],
            'invoices' => [$id . ', request_id CHAR(36) NOT NULL UNIQUE, invoice_no VARCHAR(30) NOT NULL UNIQUE, status VARCHAR(12) NOT NULL DEFAULT \'draft\', invoice_date DATE NULL, due_date DATE NULL, '
                . 'customer_name VARCHAR(200) NULL, customer_email VARCHAR(200) NULL, customer_tin VARCHAR(50) NULL, customer_phone VARCHAR(50) NULL, customer_address TEXT NULL, '
                . 'tax_rate DECIMAL(5,2) NOT NULL DEFAULT 0, subtotal DECIMAL(12,2) NOT NULL DEFAULT 0, tax_amount DECIMAL(12,2) NOT NULL DEFAULT 0, discount DECIMAL(12,2) NOT NULL DEFAULT 0, total DECIMAL(12,2) NOT NULL DEFAULT 0, '
                . 'notes TEXT NULL, verified_by VARCHAR(64) NULL, verified_at DATETIME NULL, posted_by VARCHAR(64) NULL, posted_at DATETIME NULL, erpx_invoice_id INTEGER NULL, erpx_invoice_no VARCHAR(60) NULL, '
                . 'attempts INTEGER NOT NULL DEFAULT 0, last_error TEXT NULL, next_attempt_at DATETIME NULL, ' . $created . ', ' . $updated, []],
            'invoice_lines' => [$id . ', invoice_id CHAR(36) NOT NULL, sort_no INTEGER NOT NULL DEFAULT 0, treatment_id CHAR(36) NULL, container_id CHAR(36) NULL, description VARCHAR(255) NOT NULL, '
                . 'qty DECIMAL(8,2) NOT NULL DEFAULT 1, unit_price DECIMAL(12,2) NOT NULL DEFAULT 0, tax_amount DECIMAL(12,2) NOT NULL DEFAULT 0, amount DECIMAL(12,2) NOT NULL DEFAULT 0', ['invoice_id']],
            'temp_readings' => [$id . ', treatment_id CHAR(36) NOT NULL, taken_at DATETIME NOT NULL, initials VARCHAR(10) NOT NULL, values_json TEXT NOT NULL, created_by VARCHAR(64) NULL, ' . $created, ['treatment_id']],
            'intake_throttle' => [$id . ', ip VARCHAR(45) NOT NULL, ' . $created, ['ip']],
        ];
    }
}
