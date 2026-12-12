<?php

/**
 * One-connection TLS test server on 127.0.0.1 (never a registry host).
 * Usage: php tls-server.php <server-cert-and-key.pem> <client-ca.pem>
 * Prints the port, accepts one connection, sends an EPP greeting, then prints
 * one JSON line: the client certificate CN and the length of the chain the
 * client sent (or the accept error).
 */

$ctx = stream_context_create(['ssl' => [
    'local_cert' => $argv[1],
    'cafile' => $argv[2],
    'verify_peer' => true,
    'verify_peer_name' => false,
    'allow_self_signed' => false,
    'capture_peer_cert' => true,
    'capture_peer_cert_chain' => true,
]]);
$server = stream_socket_server('tls://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
if (!$server) {
    echo "0\n" . json_encode(['error' => $errstr]) . "\n";
    exit(1);
}
$name = stream_socket_get_name($server, false);
echo substr($name, strrpos($name, ':') + 1) . "\n";
flush();

$conn = @stream_socket_accept($server, 20);
if (!$conn) {
    $e = error_get_last();
    echo json_encode(['error' => $e ? $e['message'] : 'accept failed']) . "\n";
    exit(0);
}
$params = stream_context_get_params($conn);
$peer = $params['options']['ssl']['peer_certificate'] ?? null;
$chain = $params['options']['ssl']['peer_certificate_chain'] ?? [];
$greeting = '<?xml version="1.0" encoding="UTF-8"?><epp xmlns="urn:ietf:params:xml:ns:epp-1.0"><greeting>'
    . '<svID>Local TLS test</svID><svDate>2026-12-12T00:00:00.0Z</svDate><svcMenu><version>1.0</version><lang>en</lang>'
    . '<objURI>urn:ietf:params:xml:ns:domain-1.0</objURI></svcMenu></greeting></epp>';
fwrite($conn, pack('N', strlen($greeting) + 4) . $greeting);
$info = $peer ? openssl_x509_parse($peer) : null;
echo json_encode(['cn' => $info ? $info['subject']['CN'] : null, 'chain' => count($chain)]) . "\n";
usleep(200000);
fclose($conn);
