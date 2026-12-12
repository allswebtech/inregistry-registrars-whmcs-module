<?php

namespace AllsWeb\InRegistry\Tests;

use AllsWeb\InRegistry\EppException;

// TLS options of the registry connection (no network: the options are built and inspected).

function tlsClient(array $settings)
{
    $config = \AllsWeb\InRegistry\ok_epp_buildConfig(array_merge(params(), $settings));
    return new ScriptedEppClient($config, new FakeRegistry());
}

test('tls: production verifies the registry with the bundled CA when the CA field is empty', function () {
    $ssl = tlsClient(['TestMode' => '', 'cafile' => ''])->exposeSslOptions();
    eq(true, $ssl['verify_peer']);
    eq(true, $ssl['verify_peer_name']);
    eq(false, $ssl['allow_self_signed']);
    eq('epp.nixiregistry.in', $ssl['peer_name']);
    eq(\AllsWeb\InRegistry\BUNDLED_CA_PRODUCTION, $ssl['cafile']);
    ok(is_readable($ssl['cafile']), 'bundled CA file is shipped');

    $pem = file_get_contents($ssl['cafile']);
    $cert = openssl_x509_read($pem);
    ok($cert !== false, 'bundled CA parses');
    $info = openssl_x509_parse($cert);
    eq('TRS Production Server Root CA 2026', $info['subject']['CN']);
    eq('Tucows Registry Services', $info['subject']['O']);
    eq('ce21d305b968687caf20c037b0b044ee46810c0bbb0c7afedef54157cd454e1d', openssl_x509_fingerprint($cert, 'sha256'));
    ok($info['validTo_time_t'] > strtotime('2031-03-01 00:00:00 UTC'), 'valid until March 2031');
    notContains('PRIVATE KEY', $pem);
});

test('tls: OT&E verifies the registry with the bundled OT&E CA when the CA field is empty', function () {
    $ssl = tlsClient(['TestMode' => 'on', 'cafile' => ''])->exposeSslOptions();
    eq(true, $ssl['verify_peer']);
    eq(true, $ssl['verify_peer_name']);
    eq('epp.ote.nixiregistry.in', $ssl['peer_name']);
    eq(\AllsWeb\InRegistry\BUNDLED_CA_OTE, $ssl['cafile']);
    $cert = openssl_x509_read(file_get_contents($ssl['cafile']));
    $info = openssl_x509_parse($cert);
    eq('TRS OT&E Server Root CA 2026', $info['subject']['CN']);
    eq('b9458ea5ee400321dd349bb573cc5e425a0b3a68e45e039eb6530578bdac8069', openssl_x509_fingerprint($cert, 'sha256'));
    ok($info['validTo_time_t'] > strtotime('2031-03-01 00:00:00 UTC'), 'valid until March 2031');
});

test('tls: without any CA file the module refuses to connect, so the password never goes to an unverified server', function () {
    $config = \AllsWeb\InRegistry\ok_epp_buildConfig(params(['TestMode' => 'on', 'cafile' => '']));
    $config['cafile_default'] = '';
    $client = new ScriptedEppClient($config, new FakeRegistry());
    throws(function () use ($client) {
        $client->exposeSslOptions();
    }, \AllsWeb\InRegistry\EppException::class, 'not verified');
});

test('tls: a configured CA file is used in both environments', function () {
    foreach (['on', ''] as $mode) {
        $ssl = tlsClient(['TestMode' => $mode, 'cafile' => Certs::path('ca')])->exposeSslOptions();
        eq(true, $ssl['verify_peer'], "TestMode={$mode}");
        eq(Certs::path('ca'), $ssl['cafile']);
    }
});

test('tls: a configured CA file that cannot be read stops the connection instead of turning verification off', function () {
    foreach (['on', ''] as $mode) {
        $client = tlsClient(['TestMode' => $mode, 'cafile' => '/nonexistent/registry-ca.pem']);
        throws(function () use ($client) {
            $client->exposeSslOptions();
        }, EppException::class, 'Registry CA Certificate');
    }
});

test('tls: client certificate, key and pass phrase reach the TLS context unchanged', function () {
    $ssl = tlsClient(['local_cert' => ' /c/cert.pem ', 'local_pk' => '/c/key.pem', 'passphrase' => 'p&ss'])->exposeSslOptions();
    eq('/c/cert.pem', $ssl['local_cert']);
    eq('/c/key.pem', $ssl['local_pk']);
    eq('p&ss', $ssl['passphrase']);
    $ssl = tlsClient(['local_cert' => '/c/both.pem', 'local_pk' => '', 'passphrase' => ''])->exposeSslOptions();
    ok(!isset($ssl['local_pk']) && !isset($ssl['passphrase']));
});

/**
 * Real TLS handshake on 127.0.0.1 with a one-connection server in a child PHP
 * process. Returns [EppClient|EppException, server report array].
 */
function localTls(array $client)
{
    $proc = proc_open(
        [PHP_BINARY, dirname(__DIR__) . '/lib/tls-server.php', Certs::path('server'), Certs::path('ca')],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    stream_set_timeout($pipes[1], 20);
    $port = (int) trim((string) fgets($pipes[1]));
    if ($port <= 0) {
        ok(false, 'local TLS server did not start: ' . stream_get_contents($pipes[2]));
    }

    $config = array_merge([
        'host' => '127.0.0.1', 'port' => $port, 'identityprefix' => 'T',
        'local_cert' => '', 'local_pk' => '', 'passphrase' => '', 'cafile' => Certs::path('ca'), 'cafile_default' => '',
        'connect_timeout' => 10, 'timeout' => 10,
    ], $client);
    try {
        $result = new \AllsWeb\InRegistry\EppClient($config);
    } catch (EppException $e) {
        $result = $e;
    }
    $report = json_decode((string) fgets($pipes[1]), true) ?: [];
    if ($result instanceof \AllsWeb\InRegistry\EppClient) {
        $result->disconnect();
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    return [$result, $report];
}

test('tls: real handshake sends the client certificate (leaf, leaf + CA, full chain, or one file with the key)', function () {
    $cases = [
        'leaf only, separate key' => ['local_cert' => Certs::path('cert'), 'local_pk' => Certs::path('key')],
        'leaf + client CA' => ['local_cert' => Certs::path('chain'), 'local_pk' => Certs::path('key')],
        'full chain with unrelated extra CAs' => ['local_cert' => Certs::path('fullChain'), 'local_pk' => Certs::path('key')],
        'certificate and key in one file' => ['local_cert' => Certs::path('combined'), 'local_pk' => ''],
    ];
    foreach ($cases as $name => $settings) {
        list($client, $report) = localTls($settings);
        ok($client instanceof \AllsWeb\InRegistry\EppClient, $name . ': ' . ($client instanceof \Exception ? $client->getMessage() : ''));
        eq(true, $client->getGreeting()['parsed'], $name);
        eq('REGISTRAR1', $report['cn'] ?? null, $name . ': the server verified the client certificate');
    }
    // A CA file that also holds unrelated CA certificates still verifies the server.
    list($client) = localTls(['local_cert' => Certs::path('cert'), 'local_pk' => Certs::path('key'), 'cafile' => Certs::path('caBundle')]);
    ok($client instanceof \AllsWeb\InRegistry\EppClient, 'CA bundle: ' . ($client instanceof \Exception ? $client->getMessage() : ''));
});

test('tls: a server certificate the CA does not vouch for is refused, with what to do', function () {
    list($client, $report) = localTls([
        'local_cert' => Certs::path('cert'), 'local_pk' => Certs::path('key'),
        'cafile' => '', 'cafile_default' => \AllsWeb\InRegistry\BUNDLED_CA_PRODUCTION,
    ]);
    ok($client instanceof EppException, 'connection refused');
    contains('Could not connect to tls://127.0.0.1:', $client->getMessage());
    contains('could not be verified with the CA shipped with the module', $client->getMessage());
    contains('set Registry CA Certificate', $client->getMessage());
    ok(isset($report['error']), 'server saw no completed handshake');
});
