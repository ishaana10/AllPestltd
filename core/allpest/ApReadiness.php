<?php
declare(strict_types=1);

require_once __DIR__ . '/ApDb.php';
require_once __DIR__ . '/ApSettings.php';
require_once __DIR__ . '/ApBranding.php';

/** Go-live checklist: what is still missing before All Pest staff can test, each with where to fix it. */
final class ApReadiness
{
    /** @var array<string,callable> */
    private static array $probe = [];

    /** Test hook: replaces the server probes ('gs' = Ghostscript present, 'logo' = a logo is set). */
    public static function setProbe(array $p): void { self::$probe = $p; }

    private static function gs(): bool
    {
        if (isset(self::$probe['gs'])) { return (bool)(self::$probe['gs'])(); }
        $o = function_exists('shell_exec') ? @shell_exec('command -v gs 2>/dev/null') : null;
        return is_string($o) && trim($o) !== '';
    }

    private static function logo(): bool
    {
        if (isset(self::$probe['logo'])) { return (bool)(self::$probe['logo'])(); }
        try { return !empty(ApBranding::load()['logo_path']); } catch (Throwable $e) { return false; }
    }

    private static function one(string $id, string $label, bool $ok, string $detail, string $fix): array
    {
        return ['id' => $id, 'label' => $label, 'ok' => $ok, 'detail' => $detail, 'fix' => $fix];
    }

    /** @return array{items:array<int,array<string,mixed>>,done:int,total:int} */
    public static function run(DateTimeImmutable $now): array
    {
        $db = ApDb::get();
        $get = static fn (string $k): string => trim((string)ApSettings::get($k, ''));
        $items = [];
        $items[] = self::one('company', 'Company name and details', $get('company_name') !== '', $get('company_name') !== '' ? $get('company_name') : 'Not set. It is printed on every certificate and invoice.', 'Settings > Company and logo');
        $email = $get('company_email') !== '' ? $get('company_email') : $get('staff_email');
        $items[] = self::one('email', 'Office email for warnings', $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false, $email !== '' ? $email : 'Not set. Stock, equipment and daily reminder emails have nowhere to go.', 'Settings > Company and logo');
        $items[] = self::one('logo', 'Company logo', self::logo(), self::logo() ? 'Uploaded' : 'No logo yet. Certificates print without it.', 'Settings > Company and logo');
        $erpx = $get('erpx.base_url') !== '' && $get('erpx.api_key') !== '';
        $items[] = self::one('erpx', 'Link to NuvisERPX for invoices', $erpx, $erpx ? $get('erpx.base_url') : 'The ERPX address or key is missing, so invoices cannot be sent.', 'Settings > Invoicing');
        $items[] = self::one('cert_no', 'Next certificate number', $get('jobcert.next') !== '', $get('jobcert.next') !== '' ? 'Next is ' . $get('jobcert.next') : 'Not set. Numbering starts at 1 unless you set it.', 'Settings > Certificates');
        $t = (int)($db->fetchOne("SELECT COUNT(*) AS n FROM ap_technicians WHERE status = 'active' AND registration_no IS NOT NULL AND registration_no <> ''")['n'] ?? 0);
        $items[] = self::one('technician', 'A technician with a registration number', $t > 0, $t > 0 ? $t . ' active' : 'No active technician with a registration number. It is printed on certificates.', 'Technicians page');
        $gas = 0.0;
        try { require_once __DIR__ . '/ApStock.php'; $gas = (float)(ApStock::summary(0.0, null, 'methyl_bromide')['totals']['balance_g'] ?? 0); } catch (Throwable $e) { $gas = 0.0; }
        $items[] = self::one('stock', 'Methyl bromide in stock', $gas > 0, $gas > 0 ? number_format($gas / 1000, 1) . ' kg on the books' : 'No gas received yet. Treatments cannot draw down stock.', 'Stock > New lot, then Receive');
        $e = (int)($db->fetchOne("SELECT COUNT(*) AS n FROM ap_equipment WHERE status = 'in_service' AND next_audit_due IS NOT NULL")['n'] ?? 0);
        $items[] = self::one('equipment', 'Equipment with a calibration date', $e > 0, $e > 0 ? $e . ' tracked' : 'No in-service equipment with a calibration date. Technicians have nothing to pick.', 'Equipment > Add equipment');
        $last = $get('worker.last_run');
        $fresh = false;
        if ($last !== '') { try { $fresh = ($now->getTimestamp() - (new DateTimeImmutable($last, new DateTimeZone('UTC')))->getTimestamp()) <= 86400; } catch (Throwable $x) { $fresh = false; } }
        $items[] = self::one('worker', 'Scheduled job (cron) is running', $fresh, $last !== '' ? 'Last ran ' . $last . ' UTC' . ($fresh ? '' : '. It should run at least daily.') : 'It has never run. Without it there are no alert emails, reminders or invoice retries.', 'Server cron: php cron/allpest_worker.php');
        $items[] = self::one('ghostscript', 'Ghostscript (shrinks photo PDFs)', self::gs(), self::gs() ? 'Found' : 'Not found on the server. Photo PDFs will be large.', 'Ask the host to install ghostscript');
        require_once __DIR__ . '/ApRedis.php';
        if (ApRedis::enabled()) {   // optional: only listed once it is switched on in Developer Settings
            $rd = ApRedis::check();
            $items[] = self::one('redis', 'Redis cache is working', $rd['ok'], $rd['message'], 'Admin Tools > Developer Settings > Redis > Test Redis');
        }
        $done = count(array_filter($items, static fn ($i) => $i['ok']));
        return ['items' => $items, 'done' => $done, 'total' => count($items)];
    }
}
