<?php

/**
 * Opt-in live suite: runs the module's own WHMCS functions against the
 * registry's OT&E system with two registrar accounts (A and B). Never in CI,
 * never against production. Entry point: tests/ote/run.php. Every step checks
 * the module's answer and reads the registry state with a separate session.
 *
 * WHMCS itself is replaced by tests/stubs/whmcs.php: its database is in memory
 * (tbldomains for the expiry dates, mod_inregistry for the module's table).
 */

namespace AllsWeb\InRegistry\Ote;

use AllsWeb\InRegistry as IR;

if (!defined('WHMCS')) {
    define('WHMCS', true);
}
require_once dirname(__DIR__) . '/stubs/whmcs.php';
require_once dirname(__DIR__, 2) . '/modules/registrars/inregistry/inregistry.php';
require_once __DIR__ . '/scenarios.php';

const DEFAULT_HOST = 'epp.ote.nixiregistry.in';
const DEFAULT_PORT = 700;
const PRODUCTION_HOST = 'epp.nixiregistry.in';

/** Refusal to run (production, missing settings): nothing was sent. */
final class Refused extends \Exception
{
}

/** A check of a step did not hold. */
final class CheckFailed extends \Exception
{
}

/** The registry does not allow this on OT&E (recorded, not a failure). */
final class NotCovered extends \Exception
{
}

/**
 * Settings from the environment (README, "OT&E live suite"). Throws Refused
 * for a production host, a production CA, a production client certificate,
 * or missing settings.
 */
function config(array $env, $now = null)
{
    $get = function ($key, $default = '') use ($env) {
        return isset($env[$key]) && trim((string) $env[$key]) !== '' ? trim((string) $env[$key]) : $default;
    };
    $host = strtolower($get('NIXI_OTE_HOST', DEFAULT_HOST));
    $port = (int) $get('NIXI_OTE_PORT', (string) DEFAULT_PORT);
    if ($host === PRODUCTION_HOST || !preg_match('/(^|[.\-])ote([.\-]|$)/', $host)) {
        throw new Refused("NIXI_OTE_HOST {$host} does not look like an OT&E host: refused, nothing was sent.");
    }
    if ($port < 1 || $port > 65535) {
        throw new Refused("NIXI_OTE_PORT {$port} is not a port.");
    }

    $productionFingerprint = openssl_x509_fingerprint(file_get_contents(IR\BUNDLED_CA_PRODUCTION), 'sha256');
    $ca = $get('NIXI_OTE_CA');
    if ($ca !== '') {
        if (!is_readable($ca)) {
            throw new Refused('NIXI_OTE_CA is not readable.');
        }
        foreach (certificates($ca) as $cert) {
            $info = openssl_x509_parse($cert);
            $cn = (string) ($info['subject']['CN'] ?? '');
            if (openssl_x509_fingerprint($cert, 'sha256') === $productionFingerprint || stripos($cn, 'production') !== false) {
                throw new Refused("NIXI_OTE_CA holds a production CA ({$cn}): refused, nothing was sent.");
            }
        }
    }

    $accounts = [];
    foreach (['A', 'B'] as $x) {
        $account = [
            'clid' => $get("NIXI_OTE_{$x}_CLIENT_ID"),
            'pw' => isset($env["NIXI_OTE_{$x}_PASSWORD"]) ? (string) $env["NIXI_OTE_{$x}_PASSWORD"] : '',
            'local_cert' => $get("NIXI_OTE_{$x}_CERT"),
            'local_pk' => $get("NIXI_OTE_{$x}_KEY"),
            'passphrase' => isset($env["NIXI_OTE_{$x}_PASSPHRASE"]) ? (string) $env["NIXI_OTE_{$x}_PASSPHRASE"] : '',
        ];
        foreach (['clid' => 'CLIENT_ID', 'pw' => 'PASSWORD', 'local_cert' => 'CERT'] as $key => $name) {
            if ($account[$key] === '') {
                throw new Refused("NIXI_OTE_{$x}_{$name} is not set.");
            }
        }
        if (!is_readable($account['local_cert'])) {
            throw new Refused("NIXI_OTE_{$x}_CERT is not readable.");
        }
        $leaf = certificates($account['local_cert']);
        if ($leaf) {
            $issuer = (string) (openssl_x509_parse($leaf[0])['issuer']['CN'] ?? '');
            if (stripos($issuer, 'production') !== false) {
                throw new Refused("NIXI_OTE_{$x}_CERT is issued by {$issuer}, a production CA: refused, nothing was sent.");
            }
        }
        $accounts[$x] = $account;
    }
    if (strcasecmp($accounts['A']['clid'], $accounts['B']['clid']) === 0) {
        throw new Refused('NIXI_OTE_A_CLIENT_ID and NIXI_OTE_B_CLIENT_ID must be two different registrar accounts.');
    }

    $prefix = $get('NIXI_OTE_PREFIX', 'OTE');
    if (!preg_match('/^[A-Za-z0-9]{1,4}$/', $prefix)) {
        throw new Refused('NIXI_OTE_PREFIX must be 1 to 4 letters or digits.');
    }
    $ns = array_values(array_filter(array_map('trim', explode(',', $get('NIXI_OTE_NS', 'ns1.example.net,ns2.example.net,ns3.example.net')))));
    if (count($ns) < 3) {
        throw new Refused('NIXI_OTE_NS needs three nameservers outside .in, comma-separated.');
    }
    $v4 = $get('NIXI_OTE_GLUE_IPV4', '203.0.113.10');
    $v6 = $get('NIXI_OTE_GLUE_IPV6', '2001:db8::10');
    if (!filter_var($v4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || !filter_var($v6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        throw new Refused('NIXI_OTE_GLUE_IPV4 / NIXI_OTE_GLUE_IPV6 must be an IPv4 and an IPv6 address.');
    }
    $stamp = gmdate('YmdHis', $now === null ? time() : (int) $now);
    $only = array_values(array_filter(array_map('strtoupper', array_map('trim', explode(',', $get('NIXI_OTE_ONLY'))))));

    return [
        'host' => $host,
        'port' => $port,
        'ca' => $ca,
        'accounts' => $accounts,
        'prefix' => strtoupper($prefix),
        'ns' => $ns,
        'glue' => [$v4, $v6],
        'email' => $get('NIXI_OTE_EMAIL', 'hostmaster@example.in'),
        'out' => $get('NIXI_OTE_OUT', __DIR__ . '/out/' . $stamp),
        'only' => $only,
        'stamp' => $stamp,
    ];
}

/** X.509 certificates in a PEM file. */
function certificates($path)
{
    $out = [];
    foreach (IR\ok_epp_pemOfType(IR\ok_epp_pemBlocks((string) @file_get_contents($path)), 'CERTIFICATE') as $block) {
        $cert = @openssl_x509_read($block['pem']);
        if ($cert !== false) {
            $out[] = $cert;
        }
    }
    return $out;
}

/** Code, msg and reason of an EPP response text (masked XML), or null. */
function outcome($xml)
{
    if (strpos((string) $xml, '<') === false) {
        return null;
    }
    $doc = new \DOMDocument();
    if (!@$doc->loadXML((string) $xml, LIBXML_NONET)) {
        return null;
    }
    $xp = new \DOMXPath($doc);
    $xp->registerNamespace('e', 'urn:ietf:params:xml:ns:epp-1.0');
    $result = $xp->query('/e:epp/e:response/e:result')->item(0);
    if ($result === null) {
        return null;
    }
    $reasons = [];
    foreach ($xp->query('e:extValue/e:reason | e:value | e:extValue/e:value', $result) as $node) {
        $text = trim(preg_replace('/\s+/', ' ', $node->textContent));
        if ($text !== '') {
            $reasons[] = $text;
        }
    }
    return [
        'code' => (int) $result->getAttribute('code'),
        'msg' => trim((string) $xp->evaluate('string(e:msg)', $result)),
        'reason' => implode('; ', array_values(array_unique($reasons))),
    ];
}

/** Every string in $value with the secrets masked. */
function maskDeep($value, array $secrets)
{
    if (is_array($value)) {
        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = maskDeep($v, $secrets);
        }
        return $out;
    }
    return is_string($value) ? IR\ok_epp_maskSecrets($value, $secrets) : $value;
}

final class Harness
{
    public $cfg;
    public $steps = [];
    public $facts = [];
    public $greeting = [];
    public $secrets = [];
    /** domain key => ['name', 'id' (WHMCS id at A), 'bid' (at B), 'sld', 'tld', 'owner'] */
    public $domains = [];
    /** [account, contact id] the run created or used */
    public $contacts = [];
    /** host names the module created at the registry, by account */
    public $hosts = [];
    private $rec = null;
    private $bad = [];

    public function __construct(array $cfg)
    {
        $this->cfg = $cfg;
        foreach ($cfg['accounts'] as $account) {
            $this->secrets[] = $account['pw'];
            $this->secrets[] = $account['passphrase'];
        }
        $this->domains = [
            'D1' => ['name' => "ote-{$cfg['stamp']}-1.in", 'id' => 1001, 'bid' => 2001, 'sld' => "ote-{$cfg['stamp']}-1", 'tld' => 'in', 'owner' => 'A'],
            'D2' => ['name' => "ote-{$cfg['stamp']}-2.co.in", 'id' => 1002, 'bid' => 2002, 'sld' => "ote-{$cfg['stamp']}-2", 'tld' => 'co.in', 'owner' => 'A'],
            'D3' => ['name' => "ote-{$cfg['stamp']}-3.in", 'id' => 1003, 'bid' => 2003, 'sld' => "ote-{$cfg['stamp']}-3", 'tld' => 'in', 'owner' => 'A'],
        ];
    }

    public function wants($group)
    {
        return !$this->cfg['only'] || in_array($group, $this->cfg['only'], true);
    }

    /** WHMCS params of a module call as account $x, for domain $key. */
    public function params($x, $key = null, array $extra = [])
    {
        $a = $this->cfg['accounts'][$x];
        $p = [
            'clid' => $a['clid'], 'pw' => $a['pw'], 'local_cert' => $a['local_cert'], 'local_pk' => $a['local_pk'],
            'passphrase' => $a['passphrase'], 'cafile' => $this->cfg['ca'], 'identityprefix' => $this->cfg['prefix'], 'TestMode' => 'on',
            'userid' => $x === 'A' ? 7 : 8, 'regperiod' => 1,
            'firstname' => 'Ote', 'lastname' => 'Tester ' . $x, 'companyname' => 'Example Test ' . $x,
            'address1' => '1 Test Street', 'address2' => '', 'city' => 'New Delhi', 'state' => 'Delhi', 'postcode' => '110001',
            'country' => 'IN', 'email' => $this->cfg['email'], 'fullphonenumber' => '+91.1123456789', 'phonecc' => '91',
        ];
        if ($key !== null) {
            $d = $this->domains[$key];
            $p += ['domainid' => $x === 'A' ? $d['id'] : $d['bid'], 'domainname' => $d['name'], 'sld' => $d['sld'], 'tld' => $d['tld']];
        }
        return array_merge($p, $extra);
    }

    /** Sets WHMCS's stored expiry date (tbldomains.expirydate) of domain $key at account $x. */
    public function setW($key, $date, $x = 'A')
    {
        $id = $x === 'A' ? $this->domains[$key]['id'] : $this->domains[$key]['bid'];
        $rows = \WHMCS\Database\Capsule::$tables['tbldomains'] ?? [];
        foreach ($rows as $i => $row) {
            if ((int) $row['id'] === $id) {
                unset($rows[$i]);
            }
        }
        $rows[] = ['id' => $id, 'userid' => $x === 'A' ? 7 : 8, 'expirydate' => $date, 'type' => 'Register', 'status' => 'Active'];
        \WHMCS\Database\Capsule::$tables['tbldomains'] = array_values($rows);
    }

    /** A separate session as account $x: fn($client), then logout. */
    public function withRaw($x, callable $fn)
    {
        $con = IR\ClientFactory::create($this->params($x));
        try {
            return $fn($con);
        } finally {
            $con->logout();
        }
    }

    /** Raw domain:info as $x, without an auth code: ['code', 'domain' | 'msg']. */
    public function info($x, $key)
    {
        $name = $this->domains[$key]['name'];
        return $this->withRaw($x, function ($con) use ($name) {
            try {
                $info = $con->domainInfo($name)['domain'];
                if ($info['authInfo'] !== '') {
                    $this->secrets[] = $info['authInfo'];
                }
                return ['code' => 1000, 'domain' => $info];
            } catch (IR\EppException $e) {
                return ['code' => $e->getCode(), 'msg' => $e->getMessage()];
            }
        });
    }

    /** domain:info as $x that must answer; returns the domain array. */
    public function mustInfo($x, $key)
    {
        $res = $this->info($x, $key);
        $this->check($res['code'] === 1000, "domain:info of {$this->domains[$key]['name']} as {$x} answered" . ($res['code'] === 1000 ? '' : ': ' . $res['msg']));
        return $res['domain'];
    }

    public function check($condition, $what)
    {
        $this->rec['checks'][] = $what;
        if (!$condition) {
            throw new CheckFailed($what);
        }
    }

    /** A module call of the current step starts / ends at these Module Log positions. */
    public function noteCall($from)
    {
        $this->rec['calls'][] = [$from, $from];
    }

    public function noteCallEnd($to)
    {
        $last = count($this->rec['calls']) - 1;
        $this->rec['calls'][$last][1] = $to;
    }

    public function note($key, $value)
    {
        $this->rec['observed'][$key] = $value;
    }

    /** A registry behaviour measured before; recorded with whether it still holds (never fails a step). */
    public function fact($what, $expected, $observed)
    {
        $this->facts[] = ['step' => $this->rec['id'], 'fact' => $what, 'expected' => $expected, 'observed' => $observed, 'matches' => $expected === $observed];
    }

    /** Module log entries written since entry $from. */
    public function logSince($from)
    {
        return array_slice($GLOBALS['__modulelog'], $from);
    }

    /** Outcomes (code, msg, reason, action, request) of the EPP commands logged since $from. */
    public function outcomesSince($from)
    {
        $out = [];
        foreach ($this->logSince($from) as $entry) {
            $o = outcome($entry['response']);
            if ($o !== null) {
                $out[] = $o + ['action' => $entry['action'], 'request' => (string) $entry['request']];
            }
        }
        return $out;
    }

    public function step($id, $command, $expected, callable $fn, array $requires = [])
    {
        $this->rec = ['id' => $id, 'command' => $command, 'expected' => $expected, 'result' => 'pass', 'eppCode' => null, 'msg' => '',
            'reason' => '', 'ms' => 0, 'checks' => [], 'observed' => [], 'error' => '', 'calls' => []];
        $ran = array_column($this->steps, 'id');
        foreach ($requires as $required) {
            if (!in_array($required, $ran, true)) {
                $this->rec['result'] = 'not_covered';
                $this->rec['error'] = "needs {$required}, which did not run (NIXI_OTE_ONLY)";
                $this->bad[$id] = 'not_covered';
                $this->steps[] = $this->rec;
                return;
            }
            if (isset($this->bad[$required])) {
                $this->rec['result'] = $this->bad[$required] === 'not_covered' ? 'not_covered' : 'skipped';
                $this->rec['error'] = "needs {$required}, which was {$this->bad[$required]}";
                $this->bad[$id] = $this->rec['result'];
                $this->steps[] = $this->rec;
                return;
            }
        }
        $from = count($GLOBALS['__modulelog']);
        $start = microtime(true);
        try {
            $fn($this);
        } catch (NotCovered $e) {
            $this->rec['result'] = 'not_covered';
            $this->rec['error'] = $e->getMessage();
        } catch (\Throwable $e) {
            $this->rec['result'] = 'fail';
            $this->rec['error'] = ($e instanceof CheckFailed ? 'check failed: ' : get_class($e) . ': ') . $e->getMessage();
        }
        $this->rec['ms'] = (int) round((microtime(true) - $start) * 1000);
        // The step's EPP answer: the first error of its module calls, else their last answer.
        $outcomes = [];
        foreach ($this->rec['calls'] as $range) {
            foreach ($this->outcomesSince($range[0]) as $i => $o) {
                if ($i < $range[1] - $range[0]) {
                    $outcomes[] = $o;
                }
            }
        }
        if (!$outcomes) {
            $outcomes = $this->outcomesSince($from);
        }
        $pick = null;
        foreach ($outcomes as $o) {
            if ($o['action'] !== 'logout' && $o['action'] !== 'login') {
                $pick = $o;
                if ($o['code'] >= 2000) {
                    break;
                }
            }
        }
        if ($pick !== null) {
            $this->rec['eppCode'] = $pick['code'];
            $this->rec['msg'] = $pick['msg'];
            $this->rec['reason'] = $pick['reason'];
        }
        $this->rec['log'] = [$from, count($GLOBALS['__modulelog'])];
        unset($this->rec['calls']);
        if ($this->rec['result'] !== 'pass') {
            $this->bad[$id] = $this->rec['result'];
        }
        $this->steps[] = $this->rec;
    }

    public function failed()
    {
        foreach ($this->steps as $s) {
            if (in_array($s['result'], ['fail', 'skipped'], true)) {
                return true;
            }
        }
        return false;
    }
}

/**
 * Runs the suite. $factory: fn(array $params): logged-in EppClient (the offline
 * self-test passes one); null uses the module's own connection code.
 * Returns the exit code: 0 all passed, 1 a step failed, 2 refused.
 */
function main(array $env, $factory = null, $quiet = false)
{
    try {
        $cfg = config($env);
    } catch (Refused $e) {
        if (!$quiet) {
            fwrite(STDERR, 'Refused: ' . $e->getMessage() . "\n");
        }
        return 2;
    }

    \WHMCS\Database\Capsule::$tables = [];
    \WHMCS\Database\Capsule::$schemas = [];
    $GLOBALS['__modulelog'] = [];
    $GLOBALS['__clients'] = [];

    if ($factory === null) {
        // The module's own client and connection code, pointed at the configured OT&E host.
        $factory = function (array $params) use ($cfg) {
            $config = IR\ok_epp_buildConfig($params);
            $config['host'] = $cfg['host'];
            $config['port'] = $cfg['port'];
            if ($config['host'] === PRODUCTION_HOST) {
                throw new Refused('production host');
            }
            $client = new OteClient($config);
            try {
                $client->login((string) $params['clid'], (string) $params['pw']);
            } catch (\Exception $e) {
                $client->disconnect();
                throw $e;
            }
            return $client;
        };
    }
    IR\ClientFactory::$factory = $factory;
    Loss::$next = null;

    $h = new Harness($cfg);
    // The module itself must resolve to OT&E (TestMode) and the OT&E CA.
    $resolved = IR\ok_epp_buildConfig($h->params('A'));
    if ($resolved['host'] !== DEFAULT_HOST || $resolved['cafile_default'] !== IR\BUNDLED_CA_OTE) {
        fwrite(STDERR, "Refused: the module does not resolve to OT&E.\n");
        return 2;
    }

    scenarios($h);

    write($h, $cfg);
    $summary = summary($h);
    if (!$quiet) {
        foreach ($h->steps as $s) {
            echo str_pad($s['result'], 12) . str_pad($s['id'], 26) . ($s['eppCode'] !== null ? 'EPP ' . $s['eppCode'] . '  ' : '')
                . IR\ok_epp_maskSecrets($s['error'], $h->secrets) . "\n";
        }
        echo json_encode($summary) . "\nReport: {$cfg['out']}/report.json\n";
    }
    IR\ClientFactory::$factory = null;
    return $h->failed() ? 1 : 0;
}

function summary(Harness $h)
{
    $count = ['pass' => 0, 'fail' => 0, 'skipped' => 0, 'not_covered' => 0];
    foreach ($h->steps as $s) {
        $count[$s['result']]++;
    }
    return $count;
}

/** report.json and transcript.txt, both masked. */
function write(Harness $h, array $cfg)
{
    if (!is_dir($cfg['out']) && !@mkdir($cfg['out'], 0700, true)) {
        throw new \RuntimeException("Cannot create {$cfg['out']}");
    }
    $secrets = array_values(array_filter($h->secrets, 'strlen'));
    $steps = [];
    $transcript = '';
    foreach ($h->steps as $s) {
        $log = isset($s['log']) ? array_slice($GLOBALS['__modulelog'], $s['log'][0], $s['log'][1] - $s['log'][0]) : [];
        unset($s['log']);
        $steps[] = $s;
        $transcript .= "==== {$s['id']} {$s['command']}: {$s['result']}" . ($s['error'] !== '' ? " ({$s['error']})" : '') . "\n";
        foreach ($log as $entry) {
            $transcript .= "---- {$entry['action']}\n>> " . $entry['request'] . "\n<< " . $entry['response'] . "\n";
        }
    }
    $report = [
        'suite' => 'inregistry WHMCS module, OT&E live suite',
        'module' => IR\VERSION,
        'php' => PHP_VERSION,
        'host' => $cfg['host'], 'port' => $cfg['port'],
        'accounts' => ['A' => $cfg['accounts']['A']['clid'], 'B' => $cfg['accounts']['B']['clid']],
        'domains' => array_column($h->domains, 'name'),
        'started' => $cfg['stamp'],
        'finished' => gmdate('YmdHis'),
        'greeting' => $h->greeting,
        'summary' => summary($h),
        'facts' => $h->facts,
        'steps' => $steps,
    ];
    file_put_contents($cfg['out'] . '/report.json', json_encode(maskDeep($report, $secrets), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    file_put_contents($cfg['out'] . '/transcript.txt', IR\ok_epp_maskSecrets($transcript, $secrets));
    @chmod($cfg['out'] . '/report.json', 0600);
    @chmod($cfg['out'] . '/transcript.txt', 0600);
}
