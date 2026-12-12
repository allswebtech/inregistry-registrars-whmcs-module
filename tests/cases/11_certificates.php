<?php

namespace AllsWeb\InRegistry\Tests;

use AllsWeb\InRegistry\WebRoots;

// Local checks of the certificate, key and CA files (Save Changes / connection errors).

function certProblems(array $settings, $now = null)
{
    WebRoots::$roots = ['/srv/www/whmcs'];
    return \AllsWeb\InRegistry\ok_epp_certificateProblems(array_merge([
        'local_cert' => Certs::path('cert'), 'local_pk' => Certs::path('key'), 'passphrase' => '', 'cafile' => '',
    ], $settings), $now);
}

/** No message may carry key material. */
function assertNoKeyMaterial(array $problems)
{
    $text = implode("\n", $problems);
    notContains('-----END', $text, 'no PEM block');
    foreach (['key', 'encKey', 'key2'] as $name) {
        $pem = file_get_contents(Certs::path($name));
        $lines = array_values(array_filter(explode("\n", $pem), function ($l) {
            return $l !== '' && strpos($l, '-----') !== 0;
        }));
        notContains(substr($lines[1], 0, 24), $text, "key line of {$name}");
    }
}

test('certificates: valid leaf, leaf + CA, full chain with extra CAs, cert and key in one file', function () {
    eq([], certProblems([]));
    eq([], certProblems(['local_cert' => Certs::path('chain')]));
    eq([], certProblems(['local_cert' => Certs::path('fullChain')]), 'extra and expired CAs after the leaf are fine');
    eq([], certProblems(['local_cert' => Certs::path('combined'), 'local_pk' => '']));
    eq([], certProblems(['local_pk' => Certs::path('encKey'), 'passphrase' => 'secret-pass']));
    eq([], certProblems(['cafile' => Certs::path('caBundle')]));
});

test('certificates: expired and not yet valid certificates name the date', function () {
    $later = time() + 400 * 86400;
    $p = certProblems([], $later);
    eq(1, count($p));
    $validTo = openssl_x509_parse(openssl_x509_read(file_get_contents(Certs::path('cert'))))['validTo_time_t'];
    contains('Signed Certificate expired on ' . gmdate('Y-m-d', $validTo), $p[0]);
    contains('CN=REGISTRAR1', $p[0]);
    $p = certProblems([], time() - 86400 * 2);
    contains('not valid before', $p[0]);
    // Only the leaf counts: the CA after it expired long ago at $later too.
    eq(1, count(certProblems(['local_cert' => Certs::path('fullChain')], $later)));
});

test('certificates: a key that belongs to another certificate is named as such', function () {
    $p = certProblems(['local_pk' => Certs::path('key2')]);
    eq(1, count($p));
    contains('Private Key does not belong to the Signed Certificate', $p[0]);
    assertNoKeyMaterial($p);
});

test('certificates: CA before the leaf, CSR instead of certificate, key or nothing in the certificate file', function () {
    $p = certProblems(['local_cert' => Certs::path('chainWrongOrder')]);
    contains('put your certificate (CN=REGISTRAR1) first', implode(' ', $p));

    $p = certProblems(['local_cert' => Certs::path('csr')]);
    contains('certificate signing request (CSR)', implode(' ', $p));

    $p = certProblems(['local_cert' => Certs::path('key'), 'local_pk' => '']);
    contains('holds no certificate', implode(' ', $p));
    assertNoKeyMaterial($p);

    $empty = Certs::dir() . '/empty.pem';
    file_put_contents($empty, "not a pem\n");
    contains('holds no certificate', implode(' ', certProblems(['local_cert' => $empty])));
    contains('no private key', implode(' ', certProblems(['local_cert' => Certs::path('cert'), 'local_pk' => ''])));
});

test('certificates: encrypted key without, or with a wrong, pass phrase', function () {
    $p = certProblems(['local_pk' => Certs::path('encKey'), 'passphrase' => '']);
    contains('Private Key is encrypted: enter its Pass Phrase', implode(' ', $p));
    $p = certProblems(['local_pk' => Certs::path('encKey'), 'passphrase' => 'wrong']);
    contains('Pass Phrase does not open the Private Key', implode(' ', $p));
    assertNoKeyMaterial($p);
    notContains('wrong', implode(' ', $p), 'pass phrase not echoed');
    eq([], certProblems(['passphrase' => 'left over from an old key']), 'a pass phrase on an unencrypted key is harmless');
});

test('certificates: a CA file without certificates, or with only expired ones', function () {
    contains('Registry CA Certificate holds no certificate', implode(' ', certProblems(['cafile' => Certs::path('key')])));
    $p = certProblems(['cafile' => Certs::path('otherCa')], time() + 3 * 86400);
    contains('Every certificate in Registry CA Certificate has expired', implode(' ', $p));
});

test('certificates: files under the WHMCS or web server document root are refused, with where to put them', function () {
    WebRoots::$roots = null;
    $root = Certs::dir() . '/public_html';
    @mkdir($root . '/certs', 0700, true);
    copy(Certs::path('cert'), $root . '/certs/cert.pem');
    copy(Certs::path('key'), $root . '/certs/key.pem');
    $settings = ['local_cert' => $root . '/certs/cert.pem', 'local_pk' => $root . '/certs/key.pem', 'passphrase' => '', 'cafile' => ''];

    WebRoots::$roots = [$root];
    $p = \AllsWeb\InRegistry\ok_epp_certificateProblems($settings);
    eq(2, count($p));
    contains('Private Key is inside the web root', implode(' ', $p));
    contains('Signed Certificate is inside the web root', implode(' ', $p));
    contains('outside the web root', implode(' ', $p));
    eq([], \AllsWeb\InRegistry\ok_epp_certificateProblems($settings, null, false), 'not a connection problem');

    // A symbolic link in the web root to a key outside it is just as reachable.
    symlink(Certs::path('key'), $root . '/certs/link.pem');
    $p = \AllsWeb\InRegistry\ok_epp_certificateProblems(['local_pk' => $root . '/certs/link.pem'] + $settings);
    contains('Private Key is inside the web root', implode(' ', $p));

    // Defaults: WHMCS's ROOTDIR (else the folder four levels above lib/) and DOCUMENT_ROOT.
    WebRoots::$roots = null;
    $_SERVER['DOCUMENT_ROOT'] = $root;
    contains('inside the web root', implode(' ', \AllsWeb\InRegistry\ok_epp_certificateProblems($settings)));
    unset($_SERVER['DOCUMENT_ROOT']);
    ok(in_array(realpath(dirname(MODULE_DIR, 3)), WebRoots::get(), true), 'WHMCS folder is a web root');
    eq([], certProblems([]), 'files outside every web root pass');
});

test('certificates: Save Changes reports certificate problems before connecting', function () {
    $r = fake();
    WebRoots::$roots = ['/srv/www/whmcs'];
    $valid = ['clid' => 'REGISTRAR1', 'pw' => 'secret12', 'local_cert' => Certs::path('cert'), 'local_pk' => Certs::path('key'), 'cafile' => '', 'identityprefix' => 'AB12'];
    inregistry_config_validate($valid);
    eq(['login', 'logout'], $r->keys());

    $r = fake();
    throws(function () use ($valid) {
        inregistry_config_validate(array_merge($valid, ['local_pk' => Certs::path('key2')]));
    }, \WHMCS\Exception\Module\InvalidConfiguration::class, 'does not belong');
    eq([], $r->keys(), 'nothing sent to the registry');
});

test('certificates: a failed connection explains a certificate problem it finds', function () {
    WebRoots::$roots = ['/srv/www/whmcs'];
    // Port 9 of 127.0.0.1 (discard) is closed: the connection fails before TLS.
    $config = [
        'host' => '127.0.0.1', 'port' => 9, 'identityprefix' => 'T', 'connect_timeout' => 5, 'timeout' => 5,
        'local_cert' => Certs::path('cert'), 'local_pk' => Certs::path('key2'), 'passphrase' => '', 'cafile' => Certs::path('ca'), 'cafile_default' => '',
    ];
    $e = throws(function () use ($config) {
        new \AllsWeb\InRegistry\EppClient($config);
    }, \AllsWeb\InRegistry\EppException::class, 'Could not connect to tls://127.0.0.1:9');
    contains('Private Key does not belong to the Signed Certificate', $e->getMessage());
    assertNoKeyMaterial([$e->getMessage()]);
});

test('certificates: Save Changes names relative 1.x paths and says exactly how to move files out of the web root', function () {
    fake();
    WebRoots::$roots = ['/srv/www/whmcs'];
    $valid = ['clid' => 'REGISTRAR1', 'pw' => 'secret12', 'local_cert' => Certs::path('cert'), 'local_pk' => Certs::path('key'), 'cafile' => '', 'identityprefix' => 'AB12'];
    // 1.x's defaults were relative file names.
    foreach (['local_cert' => ['csr-signed.pem', 'Signed Certificate'], 'local_pk' => ['username-key.pem', 'Private Key'], 'cafile' => ['ca.pem', 'Registry CA Certificate']] as $key => $case) {
        $e = throws(function () use ($valid, $key, $case) {
            inregistry_config_validate(array_merge($valid, [$key => $case[0]]));
        }, \WHMCS\Exception\Module\InvalidConfiguration::class, $case[1] . ' path &quot;' . $case[0] . '&quot; is relative');
        contains('absolute path', $e->getMessage());
    }

    // WHMCS in public_html/billing, files in public_html/billing/certs: the way out leaves both roots.
    $home = Certs::dir() . '/home';
    $docroot = $home . '/public_html';
    $whmcs = $docroot . '/billing';
    @mkdir($whmcs . '/certs', 0700, true);
    copy(Certs::path('cert'), $whmcs . '/certs/cert.pem');
    copy(Certs::path('key'), $whmcs . '/certs/key.pem');
    WebRoots::$roots = [$whmcs, $docroot];
    $real = realpath($home);
    $e = throws(function () use ($valid, $whmcs) {
        inregistry_config_validate(array_merge($valid, ['local_cert' => $whmcs . '/certs/cert.pem', 'local_pk' => $whmcs . '/certs/key.pem']));
    }, \WHMCS\Exception\Module\InvalidConfiguration::class, 'Private Key is inside the web root');
    $m = html_entity_decode($e->getMessage(), ENT_QUOTES);
    contains("mkdir -p '{$real}/epp-certs'", $m);
    contains("mv '{$whmcs}/certs/key.pem' '{$real}/epp-certs/'", $m);
    contains("chmod 600 '{$real}/epp-certs/key.pem'", $m);
    contains("set Private Key to {$real}/epp-certs/key.pem", $m);
    contains("set Signed Certificate to {$real}/epp-certs/cert.pem", $m);

    // A path with a space or a quote stays one shell word.
    $odd = $whmcs . "/my certs/o'key.pem";
    @mkdir(dirname($odd), 0700, true);
    copy(Certs::path('key'), $odd);
    $p = implode(' ', \AllsWeb\InRegistry\ok_epp_certificateProblems(['local_cert' => Certs::path('cert'), 'local_pk' => $odd, 'passphrase' => '', 'cafile' => '']));
    contains("mv " . escapeshellarg($odd) . " ", $p);
});
