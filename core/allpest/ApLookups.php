<?php
declare(strict_types=1);

require_once __DIR__ . '/ApDb.php';
require_once __DIR__ . '/ApAudit.php';

/** Reference lists behind the dropdowns: countries, import/export (movement) and commercial/personal (purpose). */
final class ApLookups
{
    public const KINDS = ['movement', 'purpose'];

    /** @return array<int,array{iso2:string,name:string,active:int}> Fiji first, then A to Z. */
    public static function countries(bool $activeOnly = true): array
    {
        return ApDb::get()->fetchAll('SELECT iso2, name, active FROM ap_countries' . ($activeOnly ? ' WHERE active = 1' : '') . ' ORDER BY sort, name');
    }

    public static function isCountry(string $name): bool
    {
        $name = trim($name);
        return $name !== '' && (bool)ApDb::get()->fetchOne('SELECT iso2 FROM ap_countries WHERE name = ? AND active = 1', [$name]);
    }

    /** @return array<int,array{code:string,label:string}> */
    public static function options(string $kind, bool $activeOnly = true): array
    {
        return ApDb::get()->fetchAll('SELECT code, label, active FROM ap_lookups WHERE kind = ?' . ($activeOnly ? ' AND active = 1' : '') . ' ORDER BY sort, label', [$kind]);
    }

    public static function isOption(string $kind, string $code): bool
    {
        return $code !== '' && (bool)ApDb::get()->fetchOne('SELECT code FROM ap_lookups WHERE kind = ? AND code = ? AND active = 1', [$kind, $code]);
    }

    /** Add or change one entry. kind is 'country' (code = two-letter ISO code, label = name), 'movement' or 'purpose'. */
    public static function save(string $kind, string $code, string $label, bool $active, string $userId): void
    {
        $db = ApDb::get();
        $code = trim($code);
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > 100) { throw new InvalidArgumentException('Give a name of up to 100 characters.'); }
        if ($kind === 'country') {
            if (!preg_match('/^[A-Za-z]{2}$/', $code)) { throw new InvalidArgumentException('A country code is two letters.'); }
            $code = strtoupper($code);
            if ($db->fetchOne('SELECT iso2 FROM ap_countries WHERE iso2 = ?', [$code])) { $db->update('ap_countries', ['name' => $label, 'active' => $active ? 1 : 0], 'iso2 = ?', [$code]); }
            else { $db->insert('ap_countries', ['iso2' => $code, 'name' => $label, 'sort' => 100, 'active' => $active ? 1 : 0]); }
        } elseif (in_array($kind, self::KINDS, true)) {
            if (!preg_match('/^[a-z][a-z0-9_]{0,29}$/', $code)) { throw new InvalidArgumentException('A code is lower-case letters, digits or underscores, starting with a letter.'); }
            if ($db->fetchOne('SELECT code FROM ap_lookups WHERE kind = ? AND code = ?', [$kind, $code])) { $db->update('ap_lookups', ['label' => $label, 'active' => $active ? 1 : 0], 'kind = ? AND code = ?', [$kind, $code]); }
            else { $db->insert('ap_lookups', ['kind' => $kind, 'code' => $code, 'label' => $label, 'sort' => 100, 'active' => $active ? 1 : 0]); }
        } else {
            throw new InvalidArgumentException('Unknown list.');
        }
        ApAudit::event('lookup.saved', '', ['list' => $kind, 'code' => $code, 'active' => $active, 'by' => $userId]);
    }
}
