<?php
declare(strict_types=1);

require_once __DIR__ . '/ApId.php';
require_once __DIR__ . '/ApDb.php';
require_once __DIR__ . '/ApUploads.php';
require_once __DIR__ . '/ApTreatments.php';
require_once __DIR__ . '/ApCertificates.php';
require_once __DIR__ . '/ApSigning.php';

final class ApOfficerLinkInvalid extends RuntimeException {}

/**
 * A private, expiring link the technician sends to the supervising officer. It opens a public page where the officer signs the ROF
 * and, for each certificate, downloads the PDF, stamps it in Acrobat on their own device and uploads it back. The stamp is never stored here.
 * Only a hash of the token is kept, so a database leak does not leak working links.
 */
final class ApOfficerLinks
{
    public const DEFAULT_HOURS = 48;

    /** @return array{token:string,expires_at:string} the raw token is shown once; it is not recoverable */
    public static function create(string $treatmentId, string $userId, string $officerEmail = '', int $ttlHours = self::DEFAULT_HOURS, ?DateTimeImmutable $now = null): array
    {
        $db = ApDb::get();
        $now = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        $t = $db->fetchOne('SELECT status, version FROM ap_treatments WHERE id = ?', [$treatmentId]);
        if (!$t || $t['status'] !== 'closed') { throw new InvalidArgumentException('The treatment must be closed before it goes to the officer.'); }
        if (!$db->fetchOne("SELECT id FROM ap_signatures WHERE treatment_id = ? AND role = 'fumigator' AND version = ?", [$treatmentId, (int)$t['version']])) { throw new InvalidArgumentException('Sign the ROF as the fumigator first.'); }
        if (!$db->fetchOne('SELECT id FROM ap_certificates WHERE treatment_id = ? AND revoked_at IS NULL', [$treatmentId])) { throw new InvalidArgumentException('Issue the certificates first.'); }
        if ($officerEmail !== '' && !filter_var($officerEmail, FILTER_VALIDATE_EMAIL)) { throw new InvalidArgumentException('That email address does not look right.'); }
        $ttlHours = max(1, min(168, $ttlHours));
        $token = bin2hex(random_bytes(24));
        $exp = $now->modify('+' . $ttlHours . ' hours')->format('Y-m-d H:i:s');
        $db->insert('ap_officer_links', ['id' => ApId::uuid(), 'treatment_id' => $treatmentId, 'token_sha256' => hash('sha256', $token), 'officer_email' => $officerEmail !== '' ? $officerEmail : null,
            'expires_at' => $exp, 'created_by' => $userId, 'created_at' => $now->format('Y-m-d H:i:s')]);
        ApTreatments::audit('certificate.officer_link_created', $treatmentId, ['expires_at' => $exp, 'to' => $officerEmail]);
        return ['token' => $token, 'expires_at' => $exp];
    }

    /** @return array<string,mixed> the link row */
    public static function resolve(string $token, ?DateTimeImmutable $now = null, string $ip = ''): array
    {
        $db = ApDb::get();
        $now = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        $row = preg_match('/^[a-f0-9]{48}$/', $token) ? $db->fetchOne('SELECT * FROM ap_officer_links WHERE token_sha256 = ?', [hash('sha256', $token)]) : null;
        if (!$row || (string)$row['expires_at'] < $now->format('Y-m-d H:i:s')) { throw new ApOfficerLinkInvalid('This link is not valid or has expired. Ask the fumigator for a new one.'); }
        $db->update('ap_officer_links', ['last_used_at' => $now->format('Y-m-d H:i:s'), 'last_ip' => mb_substr($ip, 0, 64)], 'id = ?', [$row['id']]);
        return $row;
    }

    /** What the officer's page shows. @return array<string,mixed> */
    public static function page(string $token, string $ip = '', ?DateTimeImmutable $now = null): array
    {
        $link = self::resolve($token, $now, $ip);
        $db = ApDb::get();
        $t = $db->fetchOne('SELECT t.version, r.reference FROM ap_treatments t JOIN ap_requests r ON r.id = t.request_id WHERE t.id = ?', [$link['treatment_id']]);
        $certs = $db->fetchAll('SELECT ce.id, ce.number, ce.officer_file_id, ce.officer_name, ce.officer_signed_at, c.container_no FROM ap_certificates ce JOIN ap_treatment_containers tc ON tc.id = ce.container_id
            JOIN ap_consignments c ON c.id = tc.consignment_id WHERE ce.treatment_id = ? AND ce.revoked_at IS NULL ORDER BY ce.number', [$link['treatment_id']]);
        $signed = (bool)$db->fetchOne("SELECT id FROM ap_signatures WHERE treatment_id = ? AND role = 'officer' AND version = ?", [$link['treatment_id'], (int)$t['version']]);
        return ['reference' => (string)$t['reference'], 'expires_at' => (string)$link['expires_at'], 'rof_signed' => $signed,
            'certificates' => array_map(fn ($c) => ['id' => (string)$c['id'], 'number' => (string)$c['number'], 'container_no' => (string)$c['container_no'], 'done' => !empty($c['officer_file_id']), 'officer' => (string)($c['officer_name'] ?? '')], $certs)];
    }

    /** The certificate PDF to stamp (or, once stamped, the stamped copy). */
    public static function certificatePdf(string $token, string $certificateId, string $ip = ''): array
    {
        $link = self::resolve($token, null, $ip);
        $c = ApDb::get()->fetchOne('SELECT * FROM ap_certificates WHERE id = ? AND treatment_id = ? AND revoked_at IS NULL', [$certificateId, $link['treatment_id']]);
        if (!$c) { throw new ApOfficerLinkInvalid('Certificate not found on this link.'); }
        if (!empty($c['officer_file_id'])) {
            $p = ApUploads::path((string)$c['officer_file_id']);
            if ($p && is_file($p)) { return ['number' => (string)$c['number'], 'data' => (string)file_get_contents($p)]; }
        }
        if (ApCertificates::recomputeHash((string)$c['container_id']) !== (string)$c['content_sha256']) { throw new ApOfficerLinkInvalid('This certificate no longer matches what was issued. Ask the fumigator.'); }
        return ['number' => (string)$c['number'], 'data' => ApCertificateRenderer::render(ApCertificates::data((string)$c['container_id']))];
    }

    public static function upload(string $token, string $certificateId, array $phpFile, string $officerName, string $designation, string $ip = ''): void
    {
        $link = self::resolve($token, null, $ip);
        $c = ApDb::get()->fetchOne('SELECT id FROM ap_certificates WHERE id = ? AND treatment_id = ?', [$certificateId, $link['treatment_id']]);
        if (!$c) { throw new ApOfficerLinkInvalid('Certificate not found on this link.'); }
        ApCertificates::attachOfficerCopy($certificateId, $phpFile, $officerName, $designation, 'officer-link', mb_substr($ip, 0, 200));
    }

    public static function signRof(string $token, string $officerName, string $designation, string $pngDataUrl, string $ip = '', ?DateTimeImmutable $now = null): bool
    {
        $link = self::resolve($token, $now, $ip);
        return (new ApSigning(fn (): bool => false))->officerSignRemote((string)$link['treatment_id'], $officerName, $designation, $pngDataUrl, 'officer-link', $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));
    }
}
