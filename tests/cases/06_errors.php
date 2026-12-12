<?php

namespace AllsWeb\InRegistry\Tests;

use AllsWeb\InRegistry\EppException;

function eppResponse($results, $prefix = '')
{
    $p = $prefix === '' ? '' : $prefix . ':';
    $root = $prefix === '' ? '<epp xmlns="urn:ietf:params:xml:ns:epp-1.0">' : "<{$p}epp xmlns:{$prefix}=\"urn:ietf:params:xml:ns:epp-1.0\">";
    $xml = '<?xml version="1.0" encoding="UTF-8"?>' . $root . "<{$p}response>" . str_replace('{P}', $p, $results)
        . "<{$p}trID><{$p}svTRID>SV-1</{$p}svTRID></{$p}trID></{$p}response></{$p}epp>";
    Schema::check($xml, 'canned error response');
    return $xml;
}

function cannedError($response)
{
    $r = new FakeRegistry();
    $c = client($r);
    $r->canned[] = $response;
    try {
        $c->domainDelete('example.in');
    } catch (EppException $e) {
        $c->logout();
        return $e;
    }
    $c->logout();
    throw new AssertionFailed('no exception');
}

test('errors: single result >= 2000 with reason', function () {
    $e = cannedError(eppResponse('<{P}result code="2306"><{P}msg>Parameter value policy error</{P}msg>'
        . '<{P}extValue><{P}value><d:name xmlns:d="urn:ietf:params:xml:ns:domain-1.0">example.in</d:name></{P}value><{P}reason>Domain is locked</{P}reason></{P}extValue></{P}result>', 'e'));
    eq(2306, $e->getCode());
    eq('Parameter value policy error: Domain is locked; example.in (EPP 2306)', $e->getMessage());
});

test('errors: 2001 with no extValue has no trailing ": "', function () {
    $e = cannedError(eppResponse('<result code="2001"><msg>Command syntax error</msg></result>'));
    eq(2001, $e->getCode());
    eq('Command syntax error (EPP 2001)', $e->getMessage());

    $e = cannedError(eppResponse('<result code="2004"><msg lang="en">Parameter value range error</msg><value><c:voice xmlns:c="urn:ietf:params:xml:ns:contact-1.0">+91.1</c:voice></value></result>'));
    eq('Parameter value range error: +91.1 (EPP 2004)', $e->getMessage());
});

test('errors: several results are all reported, the first error code wins', function () {
    $e = cannedError(eppResponse('<result code="2004"><msg>Parameter value range error</msg><value><x:a xmlns:x="urn:x">bad</x:a></value></result>'
        . '<result code="2005"><msg>Parameter value syntax error</msg><extValue><value><x:b xmlns:x="urn:x">bad2</x:b></value><reason>Invalid e-mail</reason></extValue></result>'));
    eq(2004, $e->getCode());
    contains('Parameter value range error: bad (EPP 2004)', $e->getMessage());
    contains('Parameter value syntax error: Invalid e-mail; bad2 (EPP 2005)', $e->getMessage());
});

test('errors: secret values are never echoed into messages', function () {
    $e = cannedError(eppResponse('<result code="2201"><msg>Authorization error</msg><extValue><value><d:pw xmlns:d="urn:ietf:params:xml:ns:domain-1.0">TopSecret1</d:pw></value><reason>bad auth</reason></extValue></result>'));
    notContains('TopSecret1', $e->getMessage());
    contains('bad auth', $e->getMessage());
});

test('errors: unparsable, empty, non-EPP and result-less responses throw', function () {
    foreach (['<epp><response', '', '   ', '<html><body>502</body></html>', '<?xml version="1.0"?><!DOCTYPE epp [<!ENTITY x "y">]><epp xmlns="urn:ietf:params:xml:ns:epp-1.0"/>', '<epp xmlns="urn:ietf:params:xml:ns:epp-1.0"><response/></epp>'] as $bad) {
        $e = cannedError($bad);
        eq(0, $e->getCode());
        notContains('<', $e->getMessage());
    }
});

test('errors: EppException is an \\Exception and success codes pass', function () {
    ok(is_subclass_of(EppException::class, \Exception::class));
    $r = new FakeRegistry();
    $c = client($r);
    $r->canned[] = eppResponse('<result code="1001"><msg>Command completed successfully; action pending</msg></result>');
    $res = $c->domainDelete('example.in');
    eq(1001, $res['code']);
    eq('Command completed successfully; action pending', $res['msg']);
    eq('en', $res['lang']);
    $c->logout();
});

test('errors: module log masks passwords and auth codes, keeps domain:clID', function () {
    $r = new FakeRegistry();
    $r->addDomain('example.in', ['authInfo' => 'Dom-Auth-777']);
    $c = client($r);
    $c->domainInfo('example.in', 'Dom-Auth-777');
    $c->domainUpdateAuthinfo('example.in', 'New-Auth-888');
    $c->logout();
    $log = $GLOBALS['__modulelog'];
    ok(count($log) >= 4);
    $all = json_encode(array_map(function ($entry) {
        unset($entry['replace']);
        return $entry;
    }, $log));
    notContains('secret12', $all);
    notContains('Dom-Auth-777', $all);
    notContains('New-Auth-888', $all);
    eq('inregistry', $log[0]['module']);
    contains('<clID>***</clID>', $log[0]['request']);
    contains('<pw>***</pw>', $log[0]['request']);
    contains('<domain:clID>REGISTRAR1</domain:clID>', $log[1]['response']);
    contains('<domain:pw>***</domain:pw>', $log[1]['request']);
    contains('<domain:pw>***</domain:pw>', $log[1]['response']);
    ok(in_array('secret12', $log[0]['replace'], true), 'secrets passed as replaceVars');
    $masked = \AllsWeb\InRegistry\ok_epp_maskXml('<login><clID>R</clID><pw>a</pw><newPW>b</newPW></login><x:pw a="1">c</x:pw><loginSec:pw>long-password-xx</loginSec:pw><loginSec:newPW>n</loginSec:newPW><pw>[LOGIN-SECURITY]</pw>');
    eq('<login><clID>***</clID><pw>***</pw><newPW>***</newPW></login><x:pw a="1">***</x:pw><loginSec:pw>***</loginSec:pw><loginSec:newPW>***</loginSec:newPW><pw>[LOGIN-SECURITY]</pw>', $masked[0]);
});

test('errors: auth codes never reach an error message, however the registry echoes them', function () {
    $code = 'Tr$1\\2&<x>';
    $domainNs = 'urn:ietf:params:xml:ns:domain-1.0';
    $cases = [
        'value: nested authInfo/pw' => ['value' => '<domain:authInfo xmlns:domain="' . $domainNs . '"><domain:pw>' . htmlspecialchars($code, ENT_XML1) . '</domain:pw></domain:authInfo>', 'reason' => 'bad auth'],
        'reason quotes the code' => ['reason' => 'authInfo ' . $code . ' is not valid'],
        'reason quotes it XML-escaped' => ['reason' => 'authInfo ' . htmlspecialchars($code, ENT_XML1 | ENT_QUOTES) . ' is not valid'],
    ];
    foreach ($cases as $name => $failure) {
        $r = fake();
        $r->failures['transfer:domain'] = ['code' => 2202, 'msg' => 'Invalid authorization information'] + $failure;
        $res = inregistry_TransferDomain(params(['sld' => 'other', 'domainname' => 'other.in', 'transfersecret' => $code]));
        contains('Invalid authorization information', $res['error'], $name);
        contains('(EPP 2202)', $res['error'], $name);
        foreach ([$code, htmlspecialchars($code, ENT_XML1 | ENT_QUOTES), 'Tr$1'] as $form) {
            notContains($form, $res['error'], "{$name}: " . $form);
        }
    }

    // The same for domain:info with an auth code, at the client level.
    $r = new FakeRegistry();
    $r->failures['info:domain'] = ['code' => 2202, 'msg' => 'Invalid authorization information', 'reason' => 'wrong code Secret-Code-77'];
    $c = client($r);
    $e = throws(function () use ($c) {
        $c->domainInfo('example.in', 'Secret-Code-77');
    }, \AllsWeb\InRegistry\EppException::class, 'Invalid authorization information');
    notContains('Secret-Code-77', $e->getMessage());
});

test('errors: in the client area a failed connection shows a generic line; details go to the Module Log', function () {
    // A real connection failure (127.0.0.1:9 is closed) with a certificate problem in the details.
    \AllsWeb\InRegistry\ClientFactory::$factory = function () {
        return new \AllsWeb\InRegistry\EppClient([
            'host' => '127.0.0.1', 'port' => 9, 'identityprefix' => 'T', 'connect_timeout' => 5, 'timeout' => 5,
            'local_cert' => Certs::path('cert'), 'local_pk' => Certs::path('key2'), 'passphrase' => '',
            'cafile' => Certs::path('ca'), 'cafile_default' => '',
        ]);
    };
    \AllsWeb\InRegistry\Area::$admin = false;
    foreach (['GetNameservers', 'GetRegistrarLock', 'GetContactDetails', 'GetEPPCode', 'SaveNameservers'] as $fn) {
        $GLOBALS['__modulelog'] = [];
        $res = call_user_func('inregistry_' . $fn, params());
        eq('The domain registry cannot be reached right now. Please try again later.', $res['error'] ?? null, $fn);
        $logged = implode("\n", array_column($GLOBALS['__modulelog'], 'response'));
        contains('Could not connect to tls://127.0.0.1:9', $logged, $fn . ': details in the Module Log');
        contains('Private Key does not belong', $logged, $fn);
    }
    $e = throws(function () {
        inregistry_GetDomainInformation(params());
    }, \Exception::class);
    eq('The domain registry cannot be reached right now. Please try again later.', $e->getMessage());

    // PHP errors as well.
    \AllsWeb\InRegistry\ClientFactory::$factory = function () {
        throw new \TypeError('boom in /var/www/whmcs/modules/x.php');
    };
    $res = inregistry_GetNameservers(params());
    notContains('/var/www', $res['error']);
    contains('try again later', $res['error']);

    // Registry answers (an EPP result) stay as they are: they tell the client what to change.
    $r = fake();
    $r->failures['info:domain'] = ['code' => 2303, 'msg' => 'Object does not exist'];
    eq(['error' => 'Object does not exist (EPP 2303)'], inregistry_GetNameservers(params()));

    // Admin area and cron: the full text.
    \AllsWeb\InRegistry\Area::$admin = true;
    \AllsWeb\InRegistry\ClientFactory::$factory = function () {
        return new \AllsWeb\InRegistry\EppClient([
            'host' => '127.0.0.1', 'port' => 9, 'identityprefix' => 'T', 'connect_timeout' => 5, 'timeout' => 5,
            'local_cert' => '', 'local_pk' => '', 'passphrase' => '', 'cafile' => Certs::path('ca'), 'cafile_default' => '',
        ]);
    };
    contains('Could not connect to tls://127.0.0.1:9', inregistry_GetNameservers(params())['error']);
});

/** Everything an error log or activity log could print of $e: text, traces with full arguments, previous ones. */
function exceptionDump(\Throwable $e)
{
    $out = '';
    for ($x = $e; $x !== null; $x = $x->getPrevious()) {
        $out .= (string) $x . "\n";
        foreach ($x->getTrace() as $frame) {
            $out .= print_r($frame['args'] ?? [], true) . var_export(array_map(function ($a) {
                return is_object($a) ? get_class($a) : $a;
            }, $frame['args'] ?? []), true);
        }
    }
    return $out;
}

test('errors: no secret in the trace of an exception that leaves the module (zend.exception_ignore_args=0)', function () {
    $previous = ini_set('zend.exception_ignore_args', '0');
    try {
        $secrets = ['pw' => 'Trace-Pw-77-zz', 'passphrase' => 'Trace-Pass-Phrase-88', 'transfersecret' => 'Trace-Auth-Code-99'];
        $p = params($secrets);
        $cases = [];
        $moduleRegistry = function () {
            $r = new FakeRegistry();
            $r->addContact('CON1');
            $r->addDomain('example.in', ['exDate' => strtotime('2099-06-30 10:00:00 UTC')]);
            return fake($r);
        };

        // The domain page (GetDomainInformation throws by the WHMCS contract): a registry error ...
        $cases['domain page, registry error'] = function () use ($p, $moduleRegistry) {
            $r = $moduleRegistry();
            $r->failures['info:domain'] = ['code' => 2303, 'msg' => 'Object does not exist'];
            inregistry_GetDomainInformation($p);
        };
        // ... the module table failing inside the session ...
        $cases['domain page, table cannot be created'] = function () use ($p, $moduleRegistry) {
            $moduleRegistry();
            \WHMCS\Database\Capsule::$failCreate = new \RuntimeException('CREATE command denied');
            inregistry_GetDomainInformation($p);
        };
        // ... and a PHP error after the session (the previous exception carries the deep frames).
        $cases['domain page, PHP error'] = function () use ($p, $moduleRegistry) {
            $moduleRegistry();
            \AllsWeb\InRegistry\ModuleTable::ensure();
            \AllsWeb\InRegistry\WhmcsExpiry::$resolver = function () {
                return '2098-06-30'; // the registry is a year further: the renewal records are read
            };
            \WHMCS\Database\Capsule::$failTable['mod_inregistry'] = new \Error('database gone');
            inregistry_GetDomainInformation($p);
        };
        // Save Changes: a refused login, a certificate problem, a PHP error.
        $valid = ['clid' => 'REGISTRAR1', 'local_cert' => Certs::path('cert'), 'local_pk' => Certs::path('encKey'), 'cafile' => '', 'identityprefix' => 'AB12', 'pw' => $secrets['pw']];
        $cases['Save Changes, login refused'] = function () use ($valid) {
            $r = fake();
            $r->failures['login'] = ['code' => 2200, 'msg' => 'Authentication error'];
            inregistry_config_validate($valid + ['passphrase' => 'secret-pass']);
        };
        $cases['Save Changes, wrong pass phrase'] = function () use ($valid, $secrets) {
            fake();
            inregistry_config_validate($valid + ['passphrase' => $secrets['passphrase']]);
        };
        $cases['Save Changes, PHP error'] = function () use ($valid) {
            \AllsWeb\InRegistry\ClientFactory::$factory = function () {
                throw new \TypeError('boom');
            };
            \WHMCS\Database\Capsule::$failTable['mod_inregistry'] = new \Error('database gone');
            inregistry_config_validate($valid + ['passphrase' => 'secret-pass']);
        };
        foreach ($cases as $name => $fn) {
            \WHMCS\Database\Capsule::$tables = [];
            \WHMCS\Database\Capsule::$schemas = [];
            \WHMCS\Database\Capsule::$failTable = [];
            $e = null;
            try {
                $fn();
            } catch (\Throwable $caught) {
                $e = $caught;
            }
            ok($e !== null, "{$name}: an exception reaches WHMCS");
            ok(!$e instanceof \Error || strpos($e->getMessage(), 'undefined function') === false, "{$name}: the case ran: " . $e->getMessage());
            $dump = exceptionDump($e);
            foreach ($secrets + ['pass phrase of the test key' => 'secret-pass'] as $what => $secret) {
                notContains($secret, $dump, "{$name}: {$what}");
                notContains(substr($secret, 0, 15), $dump, "{$name}: {$what} (15-character trace form)");
            }
        }
    } finally {
        ini_set('zend.exception_ignore_args', $previous === false ? '1' : $previous);
    }
});
