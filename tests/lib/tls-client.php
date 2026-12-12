<?php

/**
 * Connects once as the module does and prints one JSON line: whether the TLS
 * handshake and greeting succeeded. Run in its own PHP process so that php.ini
 * settings such as openssl.capath can be given with -d.
 * Usage: php [-d openssl.capath=DIR] tls-client.php <config.json> [raw]
 * "raw": a plain stream with only 'cafile' set (no module code), as a control.
 */

error_reporting(E_ALL);
$config = json_decode((string) file_get_contents($argv[1]), true);
if (($argv[2] ?? '') === 'raw') {
    $ctx = stream_context_create(['ssl' => [
        'cafile' => $config['cafile'], 'verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $config['host'],
        'local_cert' => $config['local_cert'], 'local_pk' => $config['local_pk'],
    ]]);
    $s = @stream_socket_client("tls://{$config['host']}:{$config['port']}", $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
    echo json_encode(['ok' => is_resource($s), 'error' => is_resource($s) ? '' : $errstr]) . "\n";
    exit(0);
}
require dirname(__DIR__, 2) . '/modules/registrars/inregistry/lib/Config.php';
try {
    $client = new \AllsWeb\InRegistry\EppClient($config);
    echo json_encode(['ok' => $client->getGreeting()['parsed'] === true, 'error' => '']) . "\n";
    $client->disconnect();
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]) . "\n";
}
