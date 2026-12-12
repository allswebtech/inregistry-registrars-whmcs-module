<?php

namespace AllsWeb\InRegistry;

// ----------------------------------------------------------------------
// Small utilities
// ----------------------------------------------------------------------

function ok_epp_line2arr($str, $limit = PHP_INT_MAX)
{
    return ok_epp_arrTrim(explode("\n", trim((string) $str), $limit));
}

function ok_epp_arrTrim(array $arr)
{
    return array_map('trim', $arr);
}

function ok_epp_arr2arr(array $arr)
{
    return isset($arr[0]) ? $arr : [$arr];
}

/**
 * Undoes exactly the encoding WHMCS input sanitising produces (htmlspecialchars
 * with quotes), once, not recursively. Other entities such as &copy; are text.
 */
function ok_epp_decodeWhmcs($value)
{
    return strtr((string) $value, [
        '&amp;' => '&', '&lt;' => '<', '&gt;' => '>', '&quot;' => '"',
        '&#039;' => "'", '&#39;' => "'", '&apos;' => "'",
    ]);
}

/**
 * XML-escapes one value for element text or a quoted attribute. Idempotent:
 * the WHMCS encoding is undone first, so a value WHMCS already entity-encoded
 * is not encoded twice. Characters that XML 1.0 forbids are dropped.
 */
function ok_epp_xmlEscape($value)
{
    $value = ok_epp_decodeWhmcs($value);
    $value = htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $clean = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value);
    return $clean === null ? $value : $clean;
}

/** Kept for compatibility; same as ok_epp_xmlEscape(). */
function ok_epp_htmlspecialchars($str)
{
    return ok_epp_xmlEscape($str);
}

/** EPP boolean attribute ("1", "0", "true", "false"). */
function ok_epp_bool($value)
{
    $value = strtolower(trim((string) $value));
    return $value === '1' || $value === 'true';
}

/** Length in characters (UTF-8), without requiring mbstring. */
function ok_epp_strlen($value)
{
    $value = (string) $value;
    $count = preg_match_all('/./us', $value);
    return $count === false ? strlen($value) : $count;
}

function ok_epp_simple_ArrStrTag($data, $inTag = null, $func = false)
{
    $return = '';
    foreach ((array) $data as $v) {
        $v = trim((string) $v);
        if ($v === '') {
            continue;
        }
        $fv = ok_epp_xmlEscape($func === false ? $v : call_user_func($func, $v));
        $return .= $inTag === null ? $fv : '<' . $inTag . '>' . $fv . '</' . $inTag . '>';
    }
    return $return;
}

/** <tag ip="v4|v6">address</tag> for every valid IP address. */
function ok_epp_simple_IpsArrStrTag($data, $inTag)
{
    $ip = '';
    foreach ((array) $data as $v) {
        $v = trim((string) $v);
        if (filter_var($v, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $ip .= '<' . $inTag . ' ip="v4">' . $v . '</' . $inTag . '>';
        } elseif (filter_var($v, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $ip .= '<' . $inTag . ' ip="v6">' . $v . '</' . $inTag . '>';
        }
    }
    return $ip;
}

// ----------------------------------------------------------------------
// Random values
// ----------------------------------------------------------------------

/** 16-character auth code with at least one upper, lower, digit and one of !=+- */
function ok_epp_generateObjectPW($objType = 'none')
{
    $sets = ['ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz', '1234567890', '!=+-'];
    $all = implode('', $sets);
    $chars = [];
    foreach ($sets as $set) {
        $chars[] = $set[random_int(0, strlen($set) - 1)];
    }
    while (count($chars) < 16) {
        $chars[] = $all[random_int(0, strlen($all) - 1)];
    }
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        $tmp = $chars[$i];
        $chars[$i] = $chars[$j];
        $chars[$j] = $tmp;
    }
    return implode('', $chars);
}

function ok_epp_generateRandomString($length = 12)
{
    $characters = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    $randomString = '';
    for ($i = 0; $i < $length; $i++) {
        $randomString .= $characters[random_int(0, strlen($characters) - 1)];
    }
    return $randomString;
}

/**
 * Builds a contact ID (3-16 chars, [A-Z0-9_]) as PREFIX_ + 4 random +
 * as much of the domain id as fits (its last digits), and checks it is free.
 */
function ok_epp_buildContactId($identityprefix, $dId)
{
    $prefix = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string) $identityprefix), 0, 4));
    $base = ($prefix !== '' ? $prefix . '_' : '') . ok_epp_generateRandomString(4);
    $tail = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $dId));
    $room = 16 - strlen($base);
    if ($room > 0 && $tail !== '') {
        $base .= substr($tail, -$room);
    }
    return $base;
}

function ok_epp_generateUniqueContactId($eppCon, $identityprefix, $dId, $attempts = 5)
{
    for ($i = 0; $i < $attempts; $i++) {
        $id = ok_epp_buildContactId($identityprefix, $dId);
        $check = $eppCon->contactCheck($id);
        if (!empty($check['contact'][0]['avail'])) {
            return $id;
        }
    }
    throw new EppException("Could not find a free contact ID after {$attempts} attempts");
}

// ----------------------------------------------------------------------
// Phone numbers (EPP e164: +CC.NUMBER)
// ----------------------------------------------------------------------

/** Assigned ITU-T E.164 country calling codes (a prefix-free set). */
function ok_epp_callingCodes()
{
    static $codes = null;
    if ($codes === null) {
        $list = '1 7 20 27 30 31 32 33 34 36 39 40 41 43 44 45 46 47 48 49 51 52 53 54 55 56 57 58 '
            . '60 61 62 63 64 65 66 81 82 84 86 90 91 92 93 94 95 98 '
            . '211 212 213 216 218 220 221 222 223 224 225 226 227 228 229 230 231 232 233 234 235 236 237 238 239 '
            . '240 241 242 243 244 245 246 247 248 249 250 251 252 253 254 255 256 257 258 260 261 262 263 264 265 '
            . '266 267 268 269 290 291 297 298 299 '
            . '350 351 352 353 354 355 356 357 358 359 370 371 372 373 374 375 376 377 378 379 380 381 382 383 385 '
            . '386 387 389 420 421 423 '
            . '500 501 502 503 504 505 506 507 508 509 590 591 592 593 594 595 596 597 598 599 '
            . '670 672 673 674 675 676 677 678 679 680 681 682 683 685 686 687 688 689 690 691 692 '
            . '800 808 850 852 853 855 856 870 878 880 881 882 883 886 888 '
            . '960 961 962 963 964 965 966 967 968 970 971 972 973 974 975 976 977 979 992 993 994 995 996 998';
        $codes = array_fill_keys(explode(' ', $list), true);
    }
    return $codes;
}

/** Calling code for a 2-letter country code, or '' when unknown. */
function ok_epp_countryCallingCode($country)
{
    $map = [
        'IN' => '91', 'US' => '1', 'CA' => '1', 'GB' => '44', 'AE' => '971', 'AU' => '61', 'SG' => '65',
        'DE' => '49', 'FR' => '33', 'NL' => '31', 'IE' => '353', 'IT' => '39', 'ES' => '34', 'PT' => '351',
        'BE' => '32', 'CH' => '41', 'AT' => '43', 'SE' => '46', 'NO' => '47', 'DK' => '45', 'FI' => '358',
        'PL' => '48', 'CZ' => '420', 'GR' => '30', 'RO' => '40', 'HU' => '36', 'UA' => '380', 'RU' => '7',
        'TR' => '90', 'IL' => '972', 'NZ' => '64', 'JP' => '81', 'KR' => '82', 'CN' => '86', 'HK' => '852',
        'TW' => '886', 'MY' => '60', 'TH' => '66', 'ID' => '62', 'PH' => '63', 'VN' => '84', 'PK' => '92',
        'BD' => '880', 'LK' => '94', 'NP' => '977', 'BT' => '975', 'MV' => '960', 'SA' => '966', 'QA' => '974',
        'KW' => '965', 'OM' => '968', 'BH' => '973', 'ZA' => '27', 'NG' => '234', 'KE' => '254', 'EG' => '20',
        'BR' => '55', 'MX' => '52', 'AR' => '54',
    ];
    $country = strtoupper(trim((string) $country));
    return isset($map[$country]) ? $map[$country] : '';
}

/**
 * Normalises a phone number to EPP form "+CC.NUMBER" (pattern
 * \+[0-9]{1,3}\.[0-9]{1,14}), or returns '' when it cannot be done safely.
 * $countryCallingCode: e.g. WHMCS "phonecc"; $country: 2-letter country code.
 */
function ok_epp_normalisePhone($number, $countryCallingCode = null, $country = null)
{
    $raw = trim((string) $number);
    if ($raw === '') {
        return '';
    }
    if (preg_match('/^\+[0-9]{1,3}\.[0-9]{1,14}$/', $raw)) {
        return $raw;
    }

    $codes = ok_epp_callingCodes();
    $build = function ($code, $national) use ($codes) {
        $national = preg_replace('/\D/', '', (string) $national);
        if (!isset($codes[$code]) || strlen($national) < 4 || strlen($national) > 14) {
            return '';
        }
        return '+' . $code . '.' . $national;
    };

    $raw = preg_replace('/\(\s*0\s*\)/', ' ', $raw); // "+44 (0)20 ..." trunk marker
    if (preg_match('/^00\s*[1-9]/', $raw)) {
        $raw = '+' . ltrim(substr($raw, 2));
    }
    if (preg_match('/[^0-9+\s.\-()\/]/', $raw)) {
        return ''; // letters, extensions etc.: do not guess
    }

    $cc = preg_replace('/\D/', '', (string) $countryCallingCode);
    if (!isset($codes[$cc])) {
        $cc = '';
    }
    $digits = preg_replace('/\D/', '', $raw);
    if ($digits === '') {
        return '';
    }

    if ($raw[0] === '+') {
        // "+CC NNN", "+CC-NNN", "+CC.NNN NN": an explicit separator after the code
        if (preg_match('/^\+\s*(\d{1,3})[\s.\-\/]+(.+)$/', $raw, $m) && isset($codes[$m[1]])) {
            return $build($m[1], $m[2]);
        }
        if ($cc !== '' && strpos($digits, $cc) === 0) {
            return $build($cc, substr($digits, strlen($cc)));
        }
        for ($len = 1; $len <= 3; $len++) {
            $code = substr($digits, 0, $len);
            if (isset($codes[$code])) {
                return $build($code, substr($digits, $len));
            }
        }
        return '';
    }

    // "CC.NNN" (one dot, digits only)
    if (preg_match('/^(\d{1,3})\.(\d+)$/', $raw, $m) && isset($codes[$m[1]])) {
        return $build($m[1], $m[2]);
    }

    // A national number: needs the calling code from the caller or the country.
    $code = $cc !== '' ? $cc : ok_epp_countryCallingCode($country);
    if ($code === '') {
        return '';
    }
    if ($code !== '39' && strlen($digits) > 1 && $digits[0] === '0') {
        $digits = substr($digits, 1); // national trunk prefix
    }
    return $build($code, $digits);
}

// ----------------------------------------------------------------------
// Dates
// ----------------------------------------------------------------------

/** 'Y-m-d' when $value starts with a real calendar date, else ''. */
function ok_epp_datePart($value)
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})/', trim((string) $value), $m)) {
        return '';
    }
    if ((int) $m[1] < 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return ''; // includes 0000-00-00
    }
    return $m[1] . '-' . $m[2] . '-' . $m[3];
}

/**
 * The expiry date WHMCS has stored for the domain (tbldomains.expirydate),
 * 'Y-m-d' or '' when unknown. Tests replace the lookup through $resolver.
 */
final class WhmcsExpiry
{
    /** @var callable|null fn(array $params): string */
    public static $resolver = null;

    public static function get(array $params)
    {
        try {
            if (self::$resolver !== null) {
                return ok_epp_datePart(call_user_func(self::$resolver, $params));
            }
            if (empty($params['domainid']) || !class_exists('\WHMCS\Database\Capsule')) {
                return '';
            }
            $value = \WHMCS\Database\Capsule::table('tbldomains')->where('id', (int) $params['domainid'])->value('expirydate');
            return ok_epp_datePart($value);
        } catch (\Throwable $e) {
            return '';
        }
    }
}

/** Days from 'Y-m-d' $a to 'Y-m-d' $b (negative when $b is earlier). */
function ok_epp_dayDiff($a, $b)
{
    $utc = new \DateTimeZone('UTC');
    $diff = (new \DateTime($a . ' 00:00:00', $utc))->diff(new \DateTime($b . ' 00:00:00', $utc));
    return $diff->invert ? -$diff->days : $diff->days;
}

/**
 * True when two 'Y-m-d' dates are the same date, one day either way: the
 * registry's UTC date and a date WHMCS stored in the server's time zone (1.x
 * did) can differ by one day for the same instant.
 */
function ok_epp_sameDay($a, $b)
{
    return $a !== '' && $b !== '' && abs(ok_epp_dayDiff($a, $b)) <= 1;
}

/** 'Y-m-d' plus whole years; 29 February becomes 28 February in a common year. */
function ok_epp_addYears($date, $years)
{
    list($y, $m, $d) = array_map('intval', explode('-', $date));
    $y += (int) $years;
    if (!checkdate($m, $d, $y)) {
        $d = 28;
    }
    return sprintf('%04d-%02d-%02d', $y, $m, $d);
}

/** 'Y-m-d' plus days. */
function ok_epp_addDays($date, $days)
{
    $dt = new \DateTime($date . ' 00:00:00', new \DateTimeZone('UTC'));
    $dt->modify(((int) $days >= 0 ? '+' : '') . (int) $days . ' days');
    return $dt->format('Y-m-d');
}

/**
 * Whole years the registry date is past the WHMCS date: k >= 1 when the
 * registry date is the WHMCS date plus exactly k years (one day either way),
 * else 0. Dates of one domain differ by whole years; any other gap is no
 * renewed year.
 */
function ok_epp_registryYearsAhead($registry, $whmcs)
{
    if ($registry === '' || $whmcs === '' || $registry <= $whmcs) {
        return 0;
    }
    $years = (int) substr($registry, 0, 4) - (int) substr($whmcs, 0, 4);
    foreach ([$years, $years - 1, $years + 1] as $k) {
        if ($k >= 1 && ok_epp_sameDay($registry, ok_epp_addYears($whmcs, $k))) {
            return $k;
        }
    }
    return 0;
}

/**
 * The registry auto-renews on the expiry date (+1 year) and keeps the domain
 * in the RFC 3915 autoRenewPeriod grace for 45 days; that year is charged
 * only later. True when the domain is in autoRenewPeriod and WHMCS does not
 * have that year yet: W unknown, or W earlier than E and not the same date.
 */
function ok_epp_autoRenewUnpaid($exDate, array $rgpStatus, $whmcsExpiry)
{
    if (!in_array('autoRenewPeriod', $rgpStatus, true)) {
        return false;
    }
    $e = ok_epp_datePart($exDate);
    $w = ok_epp_datePart($whmcsExpiry);
    if ($e === '' || $w === '') {
        return true;
    }
    return $w < $e && !ok_epp_sameDay($w, $e);
}

/**
 * Paid-through date (Y-m-d) from the registry exDate; one year less while an
 * auto-renewed year is unpaid (see ok_epp_autoRenewUnpaid()).
 */
function ok_epp_expiryDate($exDate, $unpaidAutoRenew = false)
{
    $date = ok_epp_datePart($exDate);
    if ($date === '' || !$unpaidAutoRenew) {
        return $date;
    }
    list($year, $month, $day) = array_map('intval', explode('-', $date));
    if ($month === 2 && $day === 29) {
        $day = 28;
    }
    return sprintf('%04d-%02d-%02d', $year - 1, $month, $day);
}

/**
 * Expiry date to report to WHMCS, from the registry date R and WHMCS's
 * stored date W, one day either way (README, "Domain sync"). $settle: the
 * sync cron first marks pending renewals done that R shows carried out; the
 * domain page only reads.
 */
function ok_epp_syncExpiry(array $params, array $info, $domainName = '', $settle = false)
{
    $registry = ok_epp_datePart($info['exDate']);
    $whmcs = WhmcsExpiry::get($params);
    if ($registry === '') {
        return '';
    }
    if ($settle) {
        Renewals::settleCarriedOut($params, $domainName, $registry);
    }
    if ($whmcs === '') {
        return ok_epp_expiryDate($registry, ok_epp_autoRenewUnpaid($registry, $info['rgpStatus'], ''));
    }
    if (ok_epp_sameDay($registry, $whmcs)) {
        return $registry;
    }
    if ($registry < $whmcs) {
        ok_epp_modulelog($domainName, "WHMCS expiry {$whmcs} is later than the registry expiry {$registry}: WHMCS counts more than the registry has. Reporting {$registry}.", 'Sync-registryBehind');
        return $registry;
    }
    $done = Renewals::doneWithTarget($params, $domainName, $registry);
    if ($done !== null) {
        return $registry; // a renewal of this module led there
    }
    if (Renewals::doneWithTarget($params, $domainName, $whmcs) !== null) {
        ok_epp_modulelog($domainName, "WHMCS expiry {$whmcs} is what the last renewal paid; the registry expiry {$registry} is further, and nobody paid that"
            . " here. Reporting {$whmcs}.", 'Sync-unpaidRenewal');
        return $whmcs;
    }
    if ($whmcs > ok_epp_addDays(gmdate('Y-m-d'), 1)) {
        ok_epp_modulelog($domainName, "Registry expiry {$registry} is later than the WHMCS expiry {$whmcs}, which is still ahead, and this module sent no renew for it:"
            . " renewed in the registrar console. Reporting {$registry}.", 'Sync-consoleRenewal');
        return $registry;
    }
    ok_epp_modulelog($domainName, "WHMCS expiry {$whmcs} is today or past and the registry expiry {$registry} is later: the registry renewed the domain itself,"
        . " the customer has not paid for it in WHMCS. Reporting {$whmcs}.", 'Sync-unpaidRenewal');
    return $whmcs;
}

/** Paid-through date for a domainInfo result, using WHMCS's stored expiry. */
function ok_epp_paidThrough(array $params, array $info)
{
    return ok_epp_expiryDate($info['exDate'], ok_epp_autoRenewUnpaid($info['exDate'], $info['rgpStatus'], WhmcsExpiry::get($params)));
}

// ----------------------------------------------------------------------
// The module's table (mod_inregistry): renewals sent, transfers away seen
// ----------------------------------------------------------------------

final class ModuleTable
{
    const NAME = 'mod_inregistry';

    /** Creates the table when it does not exist yet. Throws when that fails. */
    public static function ensure()
    {
        try {
            if (!class_exists('\WHMCS\Database\Capsule')) {
                throw new \RuntimeException('the WHMCS database is not available');
            }
            $schema = \WHMCS\Database\Capsule::schema();
            if ($schema->hasTable(self::NAME)) {
                return;
            }
            try {
                $schema->create(self::NAME, function ($table) {
                    $table->increments('id');
                    $table->string('kind', 16); // renew | away | breaker
                    $table->unsignedInteger('domainid')->default(0);
                    $table->string('domain', 191); // 191 x 4 bytes (utf8mb4) fits the 767-byte key prefix of ROW_FORMAT=COMPACT
                    $table->date('cur_exp_date')->nullable();     // renew: curExpDate sent
                    $table->unsignedTinyInteger('years')->default(0);  // renew: years sent
                    $table->unsignedTinyInteger('period')->default(0); // renew: years WHMCS asked for
                    $table->date('whmcs_exp_date')->nullable();   // renew: WHMCS expiry when asked
                    $table->date('target_exp_date')->nullable();  // renew: WHMCS expiry + period
                    $table->string('state', 16);
                    $table->string('lock_key', 64)->nullable();   // away slots and the breaker latch
                    $table->dateTime('created_at');
                    $table->dateTime('updated_at');
                    // UNIQUE first: Capsule adds each index in its own ALTER and stops at the first that fails.
                    $table->unique('lock_key');
                    $table->index(['domain', 'kind']);
                });
            } catch (\Throwable $e) {
                // Only a table a parallel request created in between is fine; a failed index is not.
                $exists = (string) $e->getCode() === '42S01' || preg_match('/\b42S01\b|\b1050\b|already exists/i', $e->getMessage());
                if (!$exists || !$schema->hasTable(self::NAME)) {
                    throw $e;
                }
            }
        } catch (\Throwable $e) {
            throw new EppException('Could not create the module table ' . self::NAME . ' in the WHMCS database (' . $e->getMessage() . '). Nothing was sent to the registry.');
        }
    }

    /** True when the table has its UNIQUE key on lock_key alone (the breaker depends on it). */
    public static function hasLockKeyUnique()
    {
        try {
            $rows = \WHMCS\Database\Capsule::connection()->select('SHOW INDEX FROM `' . self::NAME . '`');
        } catch (\Throwable $e) {
            return false;
        }
        $keys = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $keys[(string) $row['Key_name']][] = [(string) $row['Column_name'], (int) $row['Non_unique']];
        }
        foreach ($keys as $columns) {
            if (count($columns) === 1 && $columns[0][0] === 'lock_key' && $columns[0][1] === 0) {
                return true;
            }
        }
        return false;
    }

    public static function exists()
    {
        try {
            return class_exists('\WHMCS\Database\Capsule') && \WHMCS\Database\Capsule::schema()->hasTable(self::NAME);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function table()
    {
        return \WHMCS\Database\Capsule::table(self::NAME);
    }

    public static function query(array $params, $domainName, $kind)
    {
        self::ensure();
        $q = self::table()->where('kind', $kind)->where('domain', strtolower((string) $domainName));
        $domainId = (int) ($params['domainid'] ?? 0);
        if ($domainId > 0) {
            $q->where('domainid', $domainId);
        }
        return $q;
    }

    public static function insert(array $params, $domainName, array $row)
    {
        self::ensure();
        $now = gmdate('Y-m-d H:i:s');
        return self::table()->insertGetId(array_merge([
            'domainid' => (int) ($params['domainid'] ?? 0),
            'domain' => strtolower((string) $domainName),
            'cur_exp_date' => null,
            'years' => 0,
            'period' => 0,
            'whmcs_exp_date' => null,
            'target_exp_date' => null,
            'lock_key' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $row));
    }

    /** Inserts a row whose lock_key may already exist; false when it did (UNIQUE key). */
    public static function insertOnce(array $params, $domainName, array $row)
    {
        try {
            self::insert($params, $domainName, $row);
            return true;
        } catch (EppException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $exists = self::table()->where('lock_key', $row['lock_key'])->count() > 0;
            if ($exists) {
                return false;
            }
            throw $e;
        }
    }
}

/**
 * Renewals this module sent or settled. A retry of the same renewal reuses the
 * curExpDate of its first attempt, so the registry cannot carry it out twice
 * (RFC 5731 3.2.3).
 */
final class Renewals
{
    public static function pending(array $params, $domainName)
    {
        return ModuleTable::query($params, $domainName, 'renew')->where('state', 'pending')->orderBy('id', 'desc')->first();
    }

    public static function get($id)
    {
        ModuleTable::ensure();
        return ModuleTable::table()->where('id', (int) $id)->first();
    }

    public static function add(array $params, $domainName, array $fields)
    {
        return ModuleTable::insert($params, $domainName, ['kind' => 'renew'] + $fields);
    }

    public static function setState($id, $state)
    {
        ModuleTable::table()->where('id', (int) $id)->update(['state' => $state, 'updated_at' => gmdate('Y-m-d H:i:s')]);
    }

    /** The registry expiry a row's renew leads to: curExpDate + years sent. */
    public static function registryTarget($row)
    {
        return ok_epp_addYears((string) $row->cur_exp_date, (int) $row->years);
    }

    /** True when a call for $period years with WHMCS expiry $whmcs is the renewal $row records. */
    public static function sameRenewal($row, $period, $whmcs)
    {
        return (int) $row->period === (int) $period && (string) ($row->whmcs_exp_date ?? '') === (string) $whmcs;
    }

    /**
     * Settles a pending row against the registry date $registry: done when its
     * renew was carried out, abandoned when the registry did not move, closed
     * otherwise. Returns the new state.
     */
    public static function settle($row, $registry)
    {
        if (ok_epp_sameDay($registry, self::registryTarget($row))) {
            $state = 'done';
        } elseif ($registry === (string) $row->cur_exp_date) {
            $state = 'abandoned';
        } else {
            $state = 'closed';
        }
        self::setState($row->id, $state);
        return $state;
    }

    /** Marks pending rows done whose renew the registry date $registry shows carried out. */
    public static function settleCarriedOut(array $params, $domainName, $registry)
    {
        foreach (ModuleTable::query($params, $domainName, 'renew')->where('state', 'pending')->get() as $row) {
            if (ok_epp_sameDay($registry, self::registryTarget($row))) {
                self::setState($row->id, 'done');
            }
        }
    }

    /** A done renewal whose target (WHMCS expiry + period) is $date, one day either way, or null. */
    public static function doneWithTarget(array $params, $domainName, $date)
    {
        foreach (ModuleTable::query($params, $domainName, 'renew')->where('state', 'done')->orderBy('id', 'desc')->limit(50)->get() as $row) {
            if (ok_epp_sameDay((string) $row->target_exp_date, $date)) {
                return $row;
            }
        }
        return null;
    }
}

/**
 * Circuit breaker of transferredAway: more domains than a real transfer-out
 * brings within 24 hours points at a Client ID written differently from the
 * registry's domain:clID. Up to LIMIT domains take a slot (rows with a UNIQUE
 * lock_key, each claimed by one conditional UPDATE); the next one sets the
 * latch, which stays until the registrar settings are saved again.
 */
final class TransfersAway
{
    const LIMIT = 3;
    const FREE = '1970-01-01 00:00:00';

    /** True (and recorded) when $domainName may be reported as transferred away. */
    public static function allow(array $params, $domainName)
    {
        ModuleTable::ensure();
        $domain = strtolower((string) $domainName);
        if (!ModuleTable::hasLockKeyUnique()) {
            $message = 'Not marked as transferred away: the module table ' . ModuleTable::NAME . ' has no UNIQUE key on lock_key, which the'
                . ' transferred-away check needs (the database refused to add it when the table was created). Add it in the WHMCS database:'
                . " DELETE FROM `mod_inregistry` WHERE kind IN ('breaker', 'away'); ALTER TABLE `mod_inregistry` ADD UNIQUE"
                . ' `mod_inregistry_lock_key_unique` (`lock_key`);';
            ok_epp_modulelog($domainName, 'ERROR: ' . $message, 'Sync-transferredAway-noUniqueKey');
            throw new EppException($message);
        }
        if (self::latched()) {
            return false;
        }
        for ($k = 1; $k <= self::LIMIT; $k++) {
            ModuleTable::insertOnce([], '', ['kind' => 'away', 'state' => 'free', 'lock_key' => "away-{$k}", 'created_at' => self::FREE, 'updated_at' => self::FREE]);
        }
        $since = gmdate('Y-m-d H:i:s', time() - 86400);
        if (ModuleTable::table()->where('kind', 'away')->where('domain', $domain)->where('created_at', '>=', $since)->count() > 0) {
            return true; // already counted in this window
        }
        $now = gmdate('Y-m-d H:i:s');
        for ($k = 1; $k <= self::LIMIT; $k++) {
            $claimed = ModuleTable::table()->where('lock_key', "away-{$k}")->where('created_at', '<', $since)->update([
                'domain' => $domain, 'domainid' => (int) ($params['domainid'] ?? 0), 'state' => 'flagged', 'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($claimed === 1) {
                return true;
            }
        }
        ModuleTable::insertOnce($params, $domainName, ['kind' => 'breaker', 'state' => 'tripped', 'lock_key' => 'breaker']);
        return false;
    }

    public static function latched()
    {
        return ModuleTable::table()->where('lock_key', 'breaker')->count() > 0;
    }

    /** Clears the latch and the slots (Save Changes of the registrar settings). */
    public static function reset()
    {
        if (!ModuleTable::exists()) {
            return;
        }
        ModuleTable::table()->where('kind', 'breaker')->delete();
        ModuleTable::table()->where('kind', 'away')->delete();
    }
}

// ----------------------------------------------------------------------
// Certificate, key and CA files (local checks; nothing is sent)
// ----------------------------------------------------------------------

/**
 * Folders a web server may serve: WHMCS's ROOTDIR (else the WHMCS folder this
 * module sits in) and the request's DOCUMENT_ROOT. Tests set $roots.
 */
final class WebRoots
{
    /** @var string[]|null */
    public static $roots = null;

    public static function get()
    {
        if (self::$roots !== null) {
            $candidates = self::$roots;
        } else {
            $candidates = [defined('ROOTDIR') ? (string) ROOTDIR : dirname(__DIR__, 4)];
            if (!empty($_SERVER['DOCUMENT_ROOT']) && is_string($_SERVER['DOCUMENT_ROOT'])) {
                $candidates[] = $_SERVER['DOCUMENT_ROOT'];
            }
        }
        $roots = [];
        foreach ($candidates as $root) {
            $real = @realpath((string) $root);
            if ($real !== false && $real !== '/' && !in_array($real, $roots, true)) {
                $roots[] = $real;
            }
        }
        return $roots;
    }

    /** The outermost web root that holds $path (as given, or after resolving links), or ''. */
    public static function holding($path)
    {
        // The path as given, with its folder resolved (a link in the web root
        // is served even when it points outside), and fully resolved.
        $paths = [rtrim(str_replace('\\', '/', (string) $path), '/')];
        $folder = @realpath(dirname((string) $path));
        if ($folder !== false) {
            $paths[] = rtrim($folder, '/') . '/' . basename((string) $path);
        }
        $real = @realpath((string) $path);
        if ($real !== false) {
            $paths[] = $real;
        }
        $holding = '';
        foreach (self::get() as $root) {
            foreach ($paths as $p) {
                if (strpos($p . '/', rtrim($root, '/') . '/') === 0 && ($holding === '' || strlen($root) < strlen($holding))) {
                    $holding = $root;
                }
            }
        }
        return $holding;
    }

    /** A folder next to the outermost web root $root, outside every web root, for the EPP files. */
    public static function suggestion($root)
    {
        $parent = dirname($root);
        $dir = rtrim($parent, '/') . '/epp-certs';
        if ($parent === '/' || $parent === '.' || self::holding($dir) !== '') {
            return '/home/<user>/epp-certs';
        }
        return $dir;
    }
}

/** PEM blocks of a file: list of ['type' => 'CERTIFICATE', 'pem' => '-----BEGIN ...']. */
function ok_epp_pemBlocks($contents)
{
    $blocks = [];
    if (preg_match_all('/-----BEGIN ([A-Z0-9 ]+)-----.*?-----END \1-----/s', (string) $contents, $m, PREG_SET_ORDER)) {
        foreach ($m as $block) {
            $blocks[] = ['type' => $block[1], 'pem' => $block[0]];
        }
    }
    return $blocks;
}

function ok_epp_pemOfType(array $blocks, $suffix)
{
    return array_values(array_filter($blocks, function ($b) use ($suffix) {
        return substr($b['type'], -strlen($suffix)) === $suffix && strpos($b['type'], 'REQUEST') === false;
    }));
}

function ok_epp_certLabel(array $info)
{
    $cn = isset($info['subject']['CN']) ? (is_array($info['subject']['CN']) ? implode(',', $info['subject']['CN']) : $info['subject']['CN']) : '?';
    return 'CN=' . $cn;
}

/**
 * Problems with the Signed Certificate, Private Key, Pass Phrase and Registry
 * CA Certificate files, as sentences for the admin. [] when none is found.
 * Never includes key material. $webRoot: also report files a web server may serve.
 */
function ok_epp_certificateProblems(array $settings, $now = null, $webRoot = true)
{
    $now = $now === null ? time() : (int) $now;
    $get = function ($key) use ($settings) {
        return isset($settings[$key]) && is_scalar($settings[$key]) ? trim((string) $settings[$key]) : '';
    };
    $certPath = $get('local_cert');
    $keyPath = $get('local_pk');
    $passphrase = isset($settings['passphrase']) && is_scalar($settings['passphrase']) ? (string) $settings['passphrase'] : '';
    $caPath = $get('cafile');
    $problems = [];

    if ($webRoot) {
        foreach (['Signed Certificate' => $certPath, 'Private Key' => $keyPath] as $label => $path) {
            $root = $path !== '' ? WebRoots::holding($path) : '';
            if ($root !== '') {
                $dir = WebRoots::suggestion($root);
                $base = basename($path);
                $problems[] = "{$label} is inside the web root ({$root}), so it may be downloadable over HTTP."
                    . ' Move it to a folder outside the web root: mkdir -p ' . escapeshellarg($dir) . ' && mv ' . escapeshellarg($path) . ' ' . escapeshellarg($dir . '/')
                    . ' && chmod 600 ' . escapeshellarg($dir . '/' . $base) . ','
                    . " then set {$label} to {$dir}/{$base}.";
            }
        }
    }

    if ($certPath !== '' && is_readable($certPath)) {
        $blocks = ok_epp_pemBlocks(@file_get_contents($certPath));
        $certs = [];
        foreach (ok_epp_pemOfType($blocks, 'CERTIFICATE') as $b) {
            $x509 = @openssl_x509_read($b['pem']);
            if ($x509 !== false) {
                $certs[] = ['x509' => $x509, 'info' => openssl_x509_parse($x509)];
            }
        }

        $key = null;
        $keyName = $keyPath !== '' ? 'the Private Key' : 'the private key in the Signed Certificate file';
        $keySource = $keyPath !== '' ? $keyPath : $certPath;
        if (!$certs) {
            $types = array_column($blocks, 'type');
            if (in_array('CERTIFICATE REQUEST', $types, true) || in_array('NEW CERTIFICATE REQUEST', $types, true)) {
                $problems[] = 'Signed Certificate holds a certificate signing request (CSR), not the certificate: download the signed certificate from the registrar console.';
            } else {
                $problems[] = 'Signed Certificate holds no certificate in PEM form (-----BEGIN CERTIFICATE-----). A .cer/.der file must be converted to PEM first.';
            }
        } elseif ($keyPath === '' || is_readable($keyPath)) {
            $keys = ok_epp_pemOfType(ok_epp_pemBlocks(@file_get_contents($keySource)), 'PRIVATE KEY');
            if (!$keys) {
                $problems[] = $keyPath !== ''
                    ? 'Private Key holds no private key in PEM form (-----BEGIN PRIVATE KEY-----).'
                    : 'Signed Certificate holds no private key: set Private Key to the key file.';
            } elseif (strpos($keys[0]['type'], 'ENCRYPTED') !== false || strpos($keys[0]['pem'], 'ENCRYPTED') !== false) {
                if ($passphrase === '') {
                    $problems[] = ucfirst($keyName) . ' is encrypted: enter its Pass Phrase.';
                } else {
                    $key = @openssl_pkey_get_private($keys[0]['pem'], $passphrase);
                    if ($key === false) {
                        $key = null;
                        $problems[] = "Pass Phrase does not open {$keyName}.";
                    }
                }
            } else {
                $key = @openssl_pkey_get_private($keys[0]['pem']);
                if ($key === false) {
                    $key = null;
                    $problems[] = ucfirst($keyName) . ' could not be read as a PEM private key.';
                }
            }
        }

        if ($certs) {
            $leaf = $certs[0];
            if ($key !== null && !openssl_x509_check_private_key($leaf['x509'], $key)) {
                $match = null;
                foreach ($certs as $i => $c) {
                    if ($i > 0 && openssl_x509_check_private_key($c['x509'], $key)) {
                        $match = $c;
                        break;
                    }
                }
                if ($match !== null) {
                    $problems[] = 'Signed Certificate starts with ' . ok_epp_certLabel($leaf['info']) . ': put your certificate ('
                        . ok_epp_certLabel($match['info']) . ') first in the file, then the CA certificates.';
                    $leaf = $match;
                } else {
                    $problems[] = 'Private Key does not belong to the Signed Certificate (' . ok_epp_certLabel($leaf['info'])
                        . '): use the certificate the registry issued for this key, or the key you made the CSR with.';
                }
            }
            $from = (int) ($leaf['info']['validFrom_time_t'] ?? 0);
            $to = (int) ($leaf['info']['validTo_time_t'] ?? 0);
            if ($to > 0 && $to < $now) {
                $problems[] = 'Signed Certificate expired on ' . gmdate('Y-m-d H:i', $to) . ' UTC (' . ok_epp_certLabel($leaf['info'])
                    . '): install the new certificate from the registrar console.';
            } elseif ($from > $now) {
                $problems[] = 'Signed Certificate is not valid before ' . gmdate('Y-m-d H:i', $from) . ' UTC (' . ok_epp_certLabel($leaf['info']) . ').';
            }
        }
    }

    if ($caPath !== '' && is_readable($caPath)) {
        $valid = 0;
        $count = 0;
        foreach (ok_epp_pemOfType(ok_epp_pemBlocks(@file_get_contents($caPath)), 'CERTIFICATE') as $b) {
            $x509 = @openssl_x509_read($b['pem']);
            if ($x509 === false) {
                continue;
            }
            $count++;
            $info = openssl_x509_parse($x509);
            if ((int) ($info['validTo_time_t'] ?? 0) >= $now && (int) ($info['validFrom_time_t'] ?? 0) <= $now) {
                $valid++;
            }
        }
        if ($count === 0) {
            $problems[] = 'Registry CA Certificate holds no certificate in PEM form (-----BEGIN CERTIFICATE-----).';
        } elseif ($valid === 0) {
            $problems[] = 'Every certificate in Registry CA Certificate has expired: use the current CA file from the registrar console, or empty the setting in production to use the CA shipped with the module.';
        }
    }

    if (function_exists('openssl_error_string')) {
        while (openssl_error_string() !== false) {
            // Drop the queue so a later connection error lists only its own reasons.
        }
    }
    return $problems;
}

// ----------------------------------------------------------------------
// Client lifecycle
// ----------------------------------------------------------------------

final class ClientFactory
{
    /** @var callable|null fn(array $params): EppClient (logged in). Tests set this. */
    public static $factory = null;

    public static function create(array $params)
    {
        if (self::$factory !== null) {
            return call_user_func(self::$factory, $params);
        }
        $client = new EppClient(ok_epp_buildConfig($params));
        try {
            $client->login((string) ($params['clid'] ?? ''), (string) ($params['pw'] ?? ''));
        } catch (\Exception $e) {
            $client->disconnect();
            throw $e;
        }
        return $client;
    }
}

/**
 * Who reads a module answer: admins (admin area, cron) get the full text,
 * everyone else (client area, API) a generic line for connection and PHP
 * errors. Tests set $admin.
 */
final class Area
{
    /** @var bool|null */
    public static $admin = null;

    public static function isAdmin()
    {
        if (self::$admin !== null) {
            return self::$admin;
        }
        return defined('ADMINAREA') || PHP_SAPI === 'cli';
    }
}

function ok_epp_errorMessage($e)
{
    if ($e instanceof ConnectionException) {
        return Area::isAdmin() ? $e->getMessage() : 'The domain registry cannot be reached right now. Please try again later.';
    }
    if ($e instanceof EppException) {
        return $e->getMessage();
    }
    return Area::isAdmin() ? 'Module error: ' . $e->getMessage() : 'The domain registry module failed. Please try again later.';
}

/**
 * The exception to throw to WHMCS in place of $e: class $class, the message
 * of $e (with $secrets masked), no previous exception, and a trace without
 * call arguments. With zend.exception_ignore_args=0 a trace holds every
 * function's arguments, among them WHMCS's own frames with the registrar
 * settings (password, pass phrase) and auth codes, and WHMCS writes such
 * traces to its logs.
 */
function ok_epp_safeException(\Throwable $e, $class, $prefix = '', array $secrets = [])
{
    $safe = new $class(ok_epp_maskSecrets($prefix . $e->getMessage(), $secrets));
    ok_epp_dropTraceArgs($safe);
    return $safe;
}

/** Removes the call arguments from the trace of $e (in place). */
function ok_epp_dropTraceArgs(\Throwable $e)
{
    try {
        $prop = new \ReflectionProperty($e instanceof \Error ? \Error::class : \Exception::class, 'trace');
        if (PHP_VERSION_ID < 80100) {
            $prop->setAccessible(true);
        }
        $frames = [];
        foreach ((array) $prop->getValue($e) as $frame) {
            unset($frame['args']);
            $frames[] = $frame;
        }
        $prop->setValue($e, $frames);
    } catch (\Throwable $ignored) {
        // Never worse than the original exception.
    }
}

/** The secrets in WHMCS module params: password, pass phrase, auth code. */
function ok_epp_paramSecrets($params)
{
    $out = [];
    foreach (['pw', 'passphrase', 'transfersecret', 'eppcode'] as $key) {
        if (is_array($params) && isset($params[$key]) && is_scalar($params[$key]) && (string) $params[$key] !== '') {
            $out[] = (string) $params[$key];
        }
    }
    return $out;
}

/** Connection failures have no EPP exchange to log: write their full text to the Module Log. */
function ok_epp_logConnectFailure($e)
{
    if ($e instanceof ConnectionException) {
        ok_epp_modulelog('connect', $e->getMessage(), 'connect-error');
    }
}

/** Logged-in client, or (object) ['error' => message]. */
function ok_epp_startEppClient(array $config)
{
    try {
        return ClientFactory::create($config);
    } catch (\Throwable $e) {
        ok_epp_logConnectFailure($e);
        return (object) ['error' => ok_epp_errorMessage($e)];
    }
}

/**
 * Opens a session, runs $fn($client), always logs out, and maps any
 * exception to ['error' => message].
 */
function ok_epp_withClient(array $config, callable $fn)
{
    try {
        $con = ClientFactory::create($config);
    } catch (\Throwable $e) {
        ok_epp_logConnectFailure($e);
        return ['error' => ok_epp_errorMessage($e)];
    }

    try {
        $return = $fn($con);
    } catch (\Throwable $e) {
        if (!$e instanceof EppException) {
            ok_epp_modulelog(get_class($e), $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine(), 'internal-error');
        }
        $return = ['error' => ok_epp_errorMessage($e)];
    }

    try {
        $con->logout();
    } catch (\Throwable $e) {
        // logout() never throws; a replaced client might.
    }
    return $return;
}

function ok_epp_lowerHost($name)
{
    return rtrim(strtolower(trim((string) $name)), '.');
}

/** True when $host is $domainName itself or below it (needs glue IPs). */
function ok_epp_isSubordinateHost($host, $domainName)
{
    $host = ok_epp_lowerHost($host);
    $domain = ok_epp_lowerHost($domainName);
    return $domain !== '' && ($host === $domain || substr($host, -strlen($domain) - 1) === '.' . $domain);
}

/**
 * Refuses nameservers under $domainName that the registry does not know:
 * they cannot be created without an IP address.
 */
function ok_epp_checkSubordinateHosts($con, array $nss, $domainName)
{
    $subordinate = array_values(array_filter($nss, function ($ns) use ($domainName) {
        return ok_epp_isSubordinateHost($ns, $domainName);
    }));
    if (!$subordinate) {
        return;
    }
    foreach ($con->hostCheck($subordinate)['host'] as $host) {
        if (!empty($host['avail'])) {
            $name = ok_epp_lowerHost($host['name']);
            $domain = ok_epp_lowerHost($domainName);
            throw new EppException("Nameserver {$name} is under {$domain}: register it as a private nameserver with its IP address first.");
        }
    }
}

/** Creates host objects for nameservers the registry does not know yet. */
function ok_epp_ensureHosts($con, array $nss, $domainName = '')
{
    if (!$nss) {
        return;
    }
    $check = $con->hostCheck(array_values($nss));
    foreach ($check['host'] as $host) {
        if (empty($host['avail'])) {
            continue;
        }
        if (ok_epp_isSubordinateHost($host['name'], $domainName)) {
            $name = ok_epp_lowerHost($host['name']);
            $domain = ok_epp_lowerHost($domainName);
            throw new EppException("Nameserver {$name} is under {$domain}: register it as a private nameserver with its IP address first.");
        }
        $con->hostCreate($host['name']);
    }
}

// ----------------------------------------------------------------------
// WHMCS flows
// ----------------------------------------------------------------------

function ok_epp_GetNameservers(array $config, $domainName)
{
    if (empty($domainName)) {
        return ['error' => 'Empty Domain Name'];
    }
    return ok_epp_withClient($config, function ($con) use ($domainName) {
        return $con->domainInfo($domainName)['domain']['ns'];
    });
}

function ok_epp_SaveNameservers(array $config, $domainName, array $saveNSD)
{
    if (empty($domainName)) {
        return ['error' => 'Empty Domain Name'];
    }
    $wanted = [];
    foreach ($saveNSD as $ns) {
        $ns = ok_epp_lowerHost($ns);
        if ($ns !== '') {
            $wanted[$ns] = $ns;
        }
    }
    if (!$wanted) {
        return ['error' => 'Empty Save Nameservers'];
    }

    return ok_epp_withClient($config, function ($con) use ($domainName, $wanted) {
        $current = [];
        foreach ($con->domainInfo($domainName)['domain']['ns'] as $ns) {
            $current[ok_epp_lowerHost($ns)] = $ns;
        }
        $add = array_values(array_diff_key($wanted, $current));
        $rem = array_values(array_diff_key($current, $wanted));
        if (!$add && !$rem) {
            return ['success' => true];
        }
        ok_epp_ensureHosts($con, $add, $domainName);
        $con->domainUpdateNS($domainName, $add, $rem);
        return ['success' => true];
    });
}

function ok_epp_GetRegistrarLock(array $config, $domainName)
{
    if (empty($domainName)) {
        return ['error' => 'Empty Domain Name'];
    }
    return ok_epp_withClient($config, function ($con) use ($domainName) {
        $status = $con->domainInfo($domainName)['domain']['status'];
        return in_array('clientTransferProhibited', $status, true) ? 'locked' : 'unlocked';
    });
}

function ok_epp_SaveRegistrarLock(array $config, $domainName, $lockenabled)
{
    if (empty($domainName)) {
        return ['error' => 'Empty Domain Name'];
    }
    return ok_epp_withClient($config, function ($con) use ($domainName, $lockenabled) {
        $locked = in_array('clientTransferProhibited', $con->domainInfo($domainName)['domain']['status'], true);
        $wantLocked = $lockenabled === 'locked';
        if ($locked !== $wantLocked) {
            $con->domainUpdateStatus($domainName, ['clientTransferProhibited'], $wantLocked ? 'add' : 'rem');
        }
        return ['success' => true];
    });
}

function ok_epp_RegisterDomain(array $config, $domainName, array $nss)
{
    return ok_epp_withClient($config, function ($con) use ($config, $domainName, $nss) {
        $check = $con->domainCheck($domainName);
        $first = isset($check['domain'][0]) ? $check['domain'][0] : null;
        if ($first === null || empty($first['avail'])) {
            $reason = $first !== null ? trim($first['reason']) : '';
            throw new EppException('Domain is not available' . ($reason !== '' ? ': ' . $reason : ''));
        }

        // Before anything is created: in-zone nameservers must already exist.
        ok_epp_checkSubordinateHosts($con, $nss, $domainName);

        $contactId = ok_epp_generateUniqueContactId($con, $config['identityprefix'] ?? '', $config['domainid'] ?? '');
        $con->contactCreate($contactId, $config);
        $cids = ['registrant' => $contactId, 'admin' => $contactId, 'tech' => $contactId, 'billing' => $contactId];

        try {
            ok_epp_ensureHosts($con, $nss, $domainName);
            $con->domainCreate($domainName, $config['regperiod'] ?? 1, $cids, $nss);
        } catch (\Throwable $e) {
            // Nothing references the new contact yet: remove it (best effort).
            try {
                $con->contactDelete($contactId);
            } catch (\Throwable $ignored) {
            }
            throw $e;
        }

        // The domain exists and is billed: from here on, report success.
        try {
            $con->domainUpdateStatus($domainName, ['clientTransferProhibited'], 'add');
        } catch (\Throwable $e) {
            ok_epp_modulelog($domainName, 'Registered, but setting clientTransferProhibited failed: ' . $e->getMessage(), 'RegisterDomain-lock');
        }
        return ['success' => true];
    });
}

function ok_epp_TransferDomain(array $config, $domainName, $transferSecret)
{
    return ok_epp_withClient($config, function ($con) use ($domainName, $transferSecret) {
        $con->domainTransfer($domainName, 'request', $transferSecret);
        return ['success' => true];
    });
}

function ok_epp_RenewDomain(array $config, $domainName)
{
    return ok_epp_withClient($config, function ($con) use ($config, $domainName) {
        ModuleTable::ensure(); // before anything is sent
        $period = isset($config['regperiod']) && is_numeric($config['regperiod']) ? max(1, (int) $config['regperiod']) : 1;
        $whmcs = WhmcsExpiry::get($config);

        $pending = Renewals::pending($config, $domainName);
        if ($pending !== null) {
            if (Renewals::sameRenewal($pending, $period, $whmcs)) {
                // The same renewal again (its answer was lost): resend it exactly.
                ok_epp_modulelog($domainName, "Retrying the renewal recorded on {$pending->created_at} UTC ({$period} year(s), WHMCS expiry "
                    . ($whmcs !== '' ? $whmcs : 'unknown') . ") with its curExpDate {$pending->cur_exp_date}: the registry carries it out only if"
                    . ' the first attempt did not.', 'RenewDomain-retry');
                return ok_epp_sendRenewal($con, $domainName, $pending);
            }
            // Another renewal: settle the old one against the registry first.
            $now = ok_epp_datePart($con->domainInfo($domainName)['domain']['exDate']);
            $state = Renewals::settle($pending, $now);
            ok_epp_modulelog($domainName, "An earlier renewal ({$pending->period} year(s), WHMCS expiry " . ($pending->whmcs_exp_date ?: 'unknown')
                . ", curExpDate {$pending->cur_exp_date}) was not retried; with the registry expiry at {$now} it is {$state}.", 'RenewDomain-settled');
        }

        $info = $con->domainInfo($domainName)['domain'];
        $registry = ok_epp_datePart($info['exDate']);
        if ($registry === '') {
            throw new EppException("The registry returned no expiry date for {$domainName}: nothing renewed.");
        }
        $years = $period;
        if ($whmcs !== '') {
            // Whole years the registry already has past WHMCS's date (its own auto-renewal,
            // a renewal in the registrar console) are the ones being paid now.
            $ahead = ok_epp_registryYearsAhead($registry, $whmcs);
            if ($ahead > 0) {
                $years = max(0, $period - $ahead);
                ok_epp_modulelog($domainName, "Registry expiry {$registry} is {$ahead} year(s) past the WHMCS expiry {$whmcs}: "
                    . ($years > 0 ? "renewing {$years} of {$period} year(s)." : "no renew command sent for {$period} year(s)."), 'RenewDomain-alreadyRenewed');
            }
            $target = ok_epp_addYears($whmcs, $period); // what WHMCS will show; never the registry date
        } else {
            if (ok_epp_autoRenewUnpaid($registry, $info['rgpStatus'], '')) {
                $years = $period - 1;
                ok_epp_modulelog($domainName, 'Registry auto-renewal (autoRenewPeriod) accepted as the first renewed year'
                    . ($years > 0 ? "; renewing {$years} more." : '; no renew command sent.'), 'RenewDomain-autoRenew');
            }
            $target = ok_epp_addYears($registry, $years); // WHMCS date unknown: from the registry
        }

        $row = ['cur_exp_date' => $registry, 'years' => max(0, $years), 'period' => $period,
            'whmcs_exp_date' => $whmcs !== '' ? $whmcs : null, 'target_exp_date' => $target];
        if ($years <= 0) {
            Renewals::add($config, $domainName, $row + ['state' => 'done']);
            return ['success' => true];
        }
        // Recorded before it is sent, so a retry finds it whatever happens to the answer.
        $id = Renewals::add($config, $domainName, $row + ['state' => 'pending']);
        return ok_epp_sendRenewal($con, $domainName, Renewals::get($id));
    });
}

/** Sends a recorded renewal and settles its record. */
function ok_epp_sendRenewal($con, $domainName, $renewal)
{
    $expected = Renewals::registryTarget($renewal);
    try {
        $answer = $con->domainRenew($domainName, (int) $renewal->years, (string) $renewal->cur_exp_date);
    } catch (EppException $e) {
        $code = $e->getCode();
        $pendingNote = 'No definite answer to the renew (' . $e->getMessage() . '): kept as pending; the same renewal resends it with the same curExpDate.';
        if ($code < 2000) {
            ok_epp_modulelog($domainName, $pendingNote, 'RenewDomain-pending');
            throw $e;
        }
        // Refused: with 2004 for a stale curExpDate (measured on OT&E), or with a generic 2400
        // or 2500-2502. Did an earlier attempt already get the registry there?
        $generic = in_array($code, [2400, 2500, 2501, 2502], true);
        try {
            $now = ok_epp_datePart($con->domainInfo($domainName)['domain']['exDate']);
        } catch (EppException $ignored) {
            ok_epp_modulelog($domainName, $pendingNote, 'RenewDomain-pending');
            throw $e; // unknown: the row stays pending
        }
        if (ok_epp_sameDay($now, $expected)) {
            Renewals::setState($renewal->id, 'done');
            ok_epp_modulelog($domainName, 'The registry refused the renew (' . $e->getMessage() . ") and its expiry is already {$now}, where this renewal leads:"
                . ' an earlier attempt was carried out. No second renew sent.', 'RenewDomain-alreadyDone');
            return ['success' => true];
        }
        if ($now === (string) $renewal->cur_exp_date) {
            if ($generic) {
                ok_epp_modulelog($domainName, $pendingNote, 'RenewDomain-pending');
                throw $e; // not a definite refusal: the same renewal resends it
            }
            Renewals::setState($renewal->id, 'failed');
            throw $e;
        }
        Renewals::setState($renewal->id, 'closed');
        throw new EppException($e->getMessage() . " The registry expiry is now {$now}, neither {$renewal->cur_exp_date} nor {$expected}:"
            . " this renewal attempt is closed, the next one starts from {$now}.", $code, $e);
    }
    Renewals::setState($renewal->id, 'done');

    // RFC 5731 3.2.3: the registry refuses a curExpDate that is not the current expiry. A registry
    // that ignores it renews a retried renewal twice: say so loudly.
    $new = ok_epp_datePart($answer['domain']['exDate'] ?? '');
    if ($new === '') {
        try {
            $new = ok_epp_datePart($con->domainInfo($domainName)['domain']['exDate']);
        } catch (EppException $ignored) {
            $new = '';
        }
    }
    if ($new !== '' && $new > ok_epp_addDays($expected, 1)) {
        ok_epp_modulelog($domainName, "ERROR: possible double renewal. The renew with curExpDate {$renewal->cur_exp_date} for {$renewal->years} year(s) should end at"
            . " {$expected}, but the registry expiry is now {$new}: the registry did not refuse an old curExpDate (RFC 5731 3.2.3). Check the domain"
            . ' and the registry invoice, and report it to the registry.', 'RenewDomain-DOUBLE-RENEWAL');
    }
    return ['success' => true];
}

function ok_epp_GetContactDetails(array $config, $domainName)
{
    return ok_epp_withClient($config, function ($con) use ($domainName) {
        return $con->domainContactInfo($domainName)['contents'];
    });
}

/** WHMCS contact form fields → contactCreate/contactUpdate params. */
function ok_epp_contactParamsFromForm(array $form)
{
    $get = function ($key) use ($form) {
        return isset($form[$key]) && is_scalar($form[$key]) ? trim((string) $form[$key]) : '';
    };
    return [
        'firstname' => $get('Full Name') !== '' ? $get('Full Name') : trim($get('First Name') . ' ' . $get('Last Name')),
        'email' => $get('Email') !== '' ? $get('Email') : $get('Email Address'),
        'companyname' => $get('Company Name') !== '' ? $get('Company Name') : $get('Organisation Name'),
        'address1' => $get('Address 1'),
        'address2' => $get('Address 2'),
        'address3' => $get('Address 3'),
        'city' => $get('City'),
        'state' => $get('State'),
        'postcode' => $get('Postcode') !== '' ? $get('Postcode') : $get('ZIP Code'),
        'country' => strtoupper($get('Country')),
        'fullphonenumber' => $get('Phone Number'),
        'phonecc' => $get('Phone Country Code'),
    ];
}

/** Comparable form of contact params (normalised, entity-decoded, phone in EPP form). */
function ok_epp_contactCanonical(array $p)
{
    $out = [];
    foreach (['firstname', 'email', 'companyname', 'address1', 'address2', 'address3', 'city', 'state', 'postcode', 'country'] as $key) {
        $value = ok_epp_decodeWhmcs($p[$key] ?? '');
        $out[$key] = trim(preg_replace('/\s+/u', ' ', $value));
    }
    $out['email'] = strtolower($out['email']);
    $out['country'] = strtoupper($out['country']);
    $phone = (string) ($p['fullphonenumber'] ?? '');
    $normalised = ok_epp_normalisePhone($phone, $p['phonecc'] ?? null, $out['country']);
    $out['phone'] = $normalised !== '' ? $normalised : $phone;
    return $out;
}

function ok_epp_SaveContactDetails(array $config, $domainName)
{
    if (empty($config['contactdetails']) || !is_array($config['contactdetails'])) {
        return ['error' => 'contact details Empty'];
    }

    return ok_epp_withClient($config, function ($con) use ($config, $domainName) {
        $current = $con->domainContactInfo($domainName);
        $assigned = $current['cId'];

        foreach ($current['cId'] as $role => $contactId) {
            $form = $config['contactdetails'][ucfirst($role)] ?? null;
            if (!is_array($form)) {
                continue; // role not posted by WHMCS
            }
            $params = ok_epp_contactParamsFromForm($form);
            $existing = ok_epp_contactParamsFromForm($current['contents'][ucfirst($role)] ?? []);
            if (ok_epp_contactCanonical($params) == ok_epp_contactCanonical($existing)) {
                continue;
            }

            $others = $assigned;
            unset($others[$role]);
            if (in_array($contactId, $others, true)) {
                // The contact is shared with another role: give this role its own.
                $newId = ok_epp_generateUniqueContactId($con, $config['identityprefix'] ?? '', $config['domainid'] ?? '');
                $con->contactCreate($newId, $params);
                $con->domainUpdateContact($domainName, $role, $newId, $contactId);
                $assigned[$role] = $newId;
            } else {
                $con->contactUpdate($contactId, $params);
            }
        }
        return ['success' => true];
    });
}

function ok_epp_GetEPPCode(array $config, $domainName)
{
    return ok_epp_withClient($config, function ($con) use ($domainName) {
        $authInfo = $con->domainInfo($domainName)['domain']['authInfo'];
        if ($authInfo === '') {
            // Registries that store auth codes hashed do not return them: set a new one.
            $authInfo = ok_epp_generateObjectPW();
            $con->domainUpdateAuthinfo($domainName, $authInfo);
        }
        return ['eppcode' => $authInfo];
    });
}

function ok_epp_RegisterNameserver(array $config)
{
    if (empty($config['nameserver']) || empty($config['ipaddress'])) {
        return ['error' => 'Empty required parameters values'];
    }
    return ok_epp_withClient($config, function ($con) use ($config) {
        $check = $con->hostCheck($config['nameserver']);
        if (!empty($check['host'][0]['avail'])) {
            $con->hostCreate($config['nameserver'], $config['ipaddress']);
            return ['success' => true];
        }
        // The host exists: only a success when it already has this address.
        $addrs = $con->hostInfo(ok_epp_lowerHost($config['nameserver']))['host']['addr'];
        if (ok_epp_findIp($config['ipaddress'], $addrs) !== null) {
            return ['success' => true];
        }
        throw new EppException('Nameserver ' . ok_epp_lowerHost($config['nameserver']) . ' already exists at the registry with '
            . ($addrs ? implode(', ', array_map('AllsWeb\\InRegistry\\ok_epp_canonicalIp', $addrs)) : 'no IP address') . ': use Modify Nameserver to change its IP address.');
    });
}

/**
 * An IP address in canonical form: IPv6 as RFC 5952 (lower case, "::"),
 * IPv4 dotted-quad. Anything that is no address comes back trimmed and lower case.
 * The registry returns IPv6 written out in full (2001:db8:0:0:0:0:0:10).
 */
function ok_epp_canonicalIp($ip)
{
    $ip = trim((string) $ip);
    $bin = @inet_pton($ip);
    if ($bin !== false) {
        $text = @inet_ntop($bin);
        if ($text !== false) {
            return strtolower($text);
        }
    }
    return strtolower($ip);
}

/** The entry of $addrs (as the registry wrote it) that is the address $ip, or null. */
function ok_epp_findIp($ip, array $addrs)
{
    $want = ok_epp_canonicalIp($ip);
    foreach ($addrs as $addr) {
        if (ok_epp_canonicalIp($addr) === $want) {
            return (string) $addr;
        }
    }
    return null;
}

function ok_epp_ModifyNameserver(array $config)
{
    if (empty($config['nameserver']) || empty($config['currentipaddress']) || empty($config['newipaddress'])) {
        return ['error' => 'Empty required parameters values'];
    }
    return ok_epp_withClient($config, function ($con) use ($config) {
        $name = ok_epp_lowerHost($config['nameserver']);
        $addrs = $con->hostInfo($name)['host']['addr'];
        // The registry writes addresses its own way: remove the one it stores, compare canonically.
        $current = ok_epp_findIp($config['currentipaddress'], $addrs);
        if ($current === null) {
            throw new EppException("Nameserver {$name} does not have " . ok_epp_canonicalIp($config['currentipaddress']) . ' at the registry; it has '
                . ($addrs ? implode(', ', array_map('AllsWeb\\InRegistry\\ok_epp_canonicalIp', $addrs)) : 'no IP address') . '.');
        }
        if (ok_epp_canonicalIp($config['currentipaddress']) === ok_epp_canonicalIp($config['newipaddress'])) {
            return ['success' => true];
        }
        $add = ok_epp_findIp($config['newipaddress'], $addrs) === null ? $config['newipaddress'] : null;
        $con->hostUpdate($name, $add, $current);
        return ['success' => true];
    });
}

function ok_epp_DeleteNameserver(array $config)
{
    if (empty($config['nameserver'])) {
        return ['error' => 'Empty required parameters values'];
    }
    return ok_epp_withClient($config, function ($con) use ($config) {
        $con->hostDelete($config['nameserver']);
        return ['success' => true];
    });
}

function ok_epp_RequestDelete(array $config, $domainName)
{
    return ok_epp_withClient($config, function ($con) use ($domainName) {
        $con->domainDelete($domainName);
        return ['success' => true];
    });
}

function ok_epp_SyncDomain(array $config, $domainName)
{
    return ok_epp_withClient($config, function ($con) use ($config, $domainName) {
        ModuleTable::ensure();
        // transferredAway only on definite evidence (README, "Domain sync").
        try {
            $info = $con->domainInfo($domainName)['domain'];
        } catch (EppException $e) {
            if ($e->getCode() === 2201 && preg_match('/not authori[sz]ed to access (the )?domain object/i', $e->getMessage())) {
                $check = $con->domainCheck($domainName);
                $first = isset($check['domain'][0]) ? $check['domain'][0] : null;
                if ($first !== null && empty($first['avail'])) {
                    return ok_epp_transferredAway($config, $domainName, 'domain:info refused with 2201 (not authorized to access domain object) and the name exists:'
                        . ' this registrar no longer sponsors it.');
                }
            }
            throw $e;
        }
        $ours = trim((string) ($config['clid'] ?? ''));
        $sponsor = trim($info['clID']);
        if ($sponsor !== '' && $ours !== '' && strcasecmp($sponsor, $ours) !== 0) {
            if ($info['authInfo'] === '') {
                return ok_epp_transferredAway($config, $domainName, "The registry names {$sponsor} as sponsor, not this registrar ({$ours}).");
            }
            ok_epp_modulelog($domainName, "The registry names {$sponsor} as sponsor while the Client ID is {$ours}, but it returned the auth code, which only the sponsor gets: synced as ours.", 'Sync-clID');
        }

        $expiry = ok_epp_syncExpiry($config, $info, $domainName, true);
        if ($expiry === '') {
            throw new EppException('Empty expDate date for domain: ' . $domainName);
        }
        if ($expiry < gmdate('Y-m-d')) {
            return ['expired' => true, 'expirydate' => $expiry];
        }
        return ['active' => true, 'expirydate' => $expiry];
    });
}

/** ['transferredAway' => true], unless the circuit breaker holds it back (then an error). */
function ok_epp_transferredAway(array $config, $domainName, $why)
{
    if (!TransfersAway::allow($config, $domainName)) {
        $message = 'Not marked as transferred away: more than ' . TransfersAway::LIMIT . ' domains looked transferred away within 24 hours,'
            . ' so this check has stopped all such reports. Please check the Client ID setting (it must be written as the registry writes'
            . ' domain:clID), then save the registrar settings again to reset the check.';
        ok_epp_modulelog($domainName, $why . ' ' . $message, 'Sync-transferredAway-blocked');
        throw new EppException($message);
    }
    ok_epp_modulelog($domainName, $why . ' Reporting transferredAway.', 'Sync-transferredAway');
    return ['transferredAway' => true];
}

/**
 * Contact data for the post-transfer contact: from the params when WHMCS
 * passed them, else from the client record. [] when none is found.
 */
function ok_epp_transferContactParams(array $config)
{
    if (!empty($config['firstname']) && !empty($config['email'])) {
        return $config;
    }
    if (!function_exists('getClientsDetails')) {
        return [];
    }

    $userId = (int) ($config['userid'] ?? 0);
    if ($userId <= 0 && !empty($config['domainid']) && class_exists('\WHMCS\Database\Capsule')) {
        try {
            $userId = (int) \WHMCS\Database\Capsule::table('tbldomains')->where('id', (int) $config['domainid'])->value('userid');
        } catch (\Throwable $e) {
            $userId = 0;
        }
    }
    if ($userId <= 0) {
        return [];
    }

    $client = getClientsDetails($userId);
    if (!is_array($client) || empty($client['email'])) {
        return [];
    }
    $phone = '';
    foreach (['phonenumberformatted', 'fullphonenumber', 'phonenumber'] as $key) {
        if (!empty($client[$key])) {
            $phone = $client[$key];
            break;
        }
    }
    return [
        'firstname' => $client['firstname'] ?? '',
        'lastname' => $client['lastname'] ?? '',
        'companyname' => $client['companyname'] ?? '',
        'email' => $client['email'],
        'address1' => $client['address1'] ?? '',
        'address2' => $client['address2'] ?? '',
        'city' => $client['city'] ?? '',
        'state' => $client['state'] ?? '',
        'postcode' => $client['postcode'] ?? '',
        'country' => !empty($client['countrycode']) ? $client['countrycode'] : ($client['country'] ?? ''),
        'fullphonenumber' => $phone,
        'phonecc' => $client['phonecc'] ?? '',
    ];
}

function ok_epp_TransferDomainSync(array $config, $domainName)
{
    return ok_epp_withClient($config, function ($con) use ($config, $domainName) {
        try {
            $transfer = $con->domainTransfer($domainName, 'query')['domain'];
        } catch (EppException $e) {
            // The registry forgets a transfer once it ended (OT&E answers 2301 to the
            // query). domain:info, sent without an auth code, says how it ended.
            $info = $con->domainInfo($domainName)['domain'];
            $ours = $info['clID'] !== '' && strcasecmp(trim($info['clID']), trim((string) ($config['clid'] ?? ''))) === 0;
            if ($ours && !in_array('pendingTransfer', $info['status'], true)) {
                $transfer = ['trStatus' => 'serverApproved', 'exDate' => ok_epp_paidThrough($config, $info)];
            } elseif ($e->getCode() === 2301 && !$ours) {
                ok_epp_modulelog($domainName, "Transfer query answered 2301 and the registry still names {$info['clID']} as sponsor: the transfer was rejected or cancelled.", 'TransferSync-ended');
                return ['failed' => true, 'reason' => 'The transfer is no longer pending at the registry (rejected or cancelled by the current registrar).'];
            } else {
                throw $e;
            }
        }
        $trStatus = $transfer['trStatus'];

        if ($trStatus === 'pending') {
            return ['completed' => false];
        }
        if (in_array($trStatus, ['clientRejected', 'clientCancelled', 'serverCancelled'], true)) {
            return ['completed' => false, 'failed' => true, 'reason' => $trStatus];
        }
        if (!in_array($trStatus, ['clientApproved', 'serverApproved'], true)) {
            return ['error' => sprintf('invalid transfer status: %s', $trStatus)];
        }

        $expiry = ok_epp_datePart($transfer['exDate']);
        if ($expiry === '') {
            $expiry = ok_epp_paidThrough($config, $con->domainInfo($domainName)['domain']);
        }
        $return = ['completed' => true, 'expirydate' => $expiry];

        // Post-transfer: own contact for every role, lock, new auth code. Best effort.
        try {
            $contact = ok_epp_transferContactParams($config);
            if ($contact) {
                $newContactId = ok_epp_generateUniqueContactId($con, $config['identityprefix'] ?? '', $config['domainid'] ?? '');
                $con->contactCreate($newContactId, $contact);
                $con->domainTransferUpdate($domainName, $newContactId);
            }
        } catch (\Throwable $e) {
            ok_epp_modulelog($domainName, 'Transfer completed; post-transfer update failed: ' . $e->getMessage(), 'TransferSync-postTransfer');
        }
        return $return;
    });
}

function ok_epp_cancelDomainTransfer(array $config, $domainName)
{
    return ok_epp_withClient($config, function ($con) use ($domainName) {
        $con->domainTransfer($domainName, 'cancel');
        return ['message' => 'Successfully cancelled the domain transfer'];
    });
}

function ok_epp_AuthinfoUpdate(array $config, $domainName)
{
    return ok_epp_withClient($config, function ($con) use ($domainName) {
        $con->domainUpdateAuthinfo($domainName, ok_epp_generateObjectPW());
        return ['success' => true, 'message' => 'Successfully Changed EPP code'];
    });
}

function ok_epp_GetDomainInformation(array $config, $domainName)
{
    return ok_epp_withClient($config, function ($con) use ($domainName) {
        ModuleTable::ensure();
        return $con->domainInfo($domainName)['domain'];
    });
}
