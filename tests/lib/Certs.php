<?php

namespace AllsWeb\InRegistry\Tests;

/**
 * Throwaway X.509 material for the certificate tests, generated once per run
 * in a private temporary folder: a CA, two client keys, certificates and the
 * usual mistakes (CSR instead of certificate, chain in the wrong order, ...).
 */
final class Certs
{
    private static $dir = null;
    private static $files = [];

    public static function dir()
    {
        if (self::$dir === null) {
            self::$dir = sys_get_temp_dir() . '/inreg-certs-' . bin2hex(random_bytes(6));
            mkdir(self::$dir, 0700);
            register_shutdown_function(function () {
                $items = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator(Certs::dir(), \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($items as $item) {
                    $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
                }
                rmdir(Certs::dir());
            });
            self::generate();
        }
        return self::$dir;
    }

    /** Path of a generated file: ca, key, key2, cert, combined, chain, chainWrongOrder, otherCa, fullChain, caBundle, csr, encKey, server, rogueCa, rogueServer, rogueCapath. */
    public static function path($name)
    {
        self::dir();
        return self::$files[$name];
    }

    private static function key()
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false) {
            throw new \RuntimeException('openssl_pkey_new failed: ' . openssl_error_string());
        }
        return $key;
    }

    private static function put($name, $pem)
    {
        $path = self::$dir . '/' . $name . '.pem';
        file_put_contents($path, $pem);
        chmod($path, 0600);
        self::$files[$name] = $path;
    }

    private static function generate()
    {
        $opts = ['digest_alg' => 'sha256'];

        $caKey = self::key();
        $caCsr = openssl_csr_new(['commonName' => 'Test Registry Root CA'], $caKey, $opts);
        $ca = openssl_csr_sign($caCsr, null, $caKey, 3650, $opts, 1);
        openssl_x509_export($ca, $caPem);
        self::put('ca', $caPem);

        $key = self::key();
        openssl_pkey_export($key, $keyPem);
        self::put('key', $keyPem);
        openssl_pkey_export($key, $encPem, 'secret-pass');
        self::put('encKey', $encPem);

        $csr = openssl_csr_new(['commonName' => 'REGISTRAR1'], $key, $opts);
        openssl_csr_export($csr, $csrPem);
        self::put('csr', $csrPem);
        $cert = openssl_csr_sign($csr, $ca, $caKey, 365, $opts, 2);
        openssl_x509_export($cert, $certPem);
        self::put('cert', $certPem);
        self::put('combined', $certPem . $keyPem);
        self::put('chain', $certPem . $caPem);
        self::put('chainWrongOrder', $caPem . $certPem);

        // An unrelated CA valid for one day only: stands in for the extra (and
        // expired) CA certificates of the registry console's chain downloads.
        $otherKey = self::key();
        $otherCsr = openssl_csr_new(['commonName' => 'Old Registry CA'], $otherKey, $opts);
        $other = openssl_csr_sign($otherCsr, null, $otherKey, 1, $opts, 4);
        openssl_x509_export($other, $otherPem);
        self::put('otherCa', $otherPem);
        self::put('fullChain', $certPem . $otherPem . $caPem);
        self::put('caBundle', $otherPem . $caPem);

        $key2 = self::key();
        openssl_pkey_export($key2, $key2Pem);
        self::put('key2', $key2Pem);

        // Server side of the local TLS tests (CN = the address PHP checks the name against).
        $serverKey = self::key();
        $serverCsr = openssl_csr_new(['commonName' => '127.0.0.1'], $serverKey, $opts);
        $server = openssl_csr_sign($serverCsr, $ca, $caKey, 365, $opts, 3);
        openssl_x509_export($server, $serverPem);
        openssl_pkey_export($serverKey, $serverKeyPem);
        self::put('server', $serverPem . $serverKeyPem);

        // A rogue CA and a server it signed for 127.0.0.1, and a hashed CA folder
        // (as openssl.capath in php.ini would point at) that trusts the rogue CA.
        $rogueKey = self::key();
        $rogueCa = openssl_csr_sign(openssl_csr_new(['commonName' => 'Rogue Root CA'], $rogueKey, $opts), null, $rogueKey, 3650, $opts, 5);
        openssl_x509_export($rogueCa, $rogueCaPem);
        self::put('rogueCa', $rogueCaPem);
        $rogueServerKey = self::key();
        $rogueServer = openssl_csr_sign(openssl_csr_new(['commonName' => '127.0.0.1'], $rogueServerKey, $opts), $rogueCa, $rogueKey, 365, $opts, 6);
        openssl_x509_export($rogueServer, $rogueServerPem);
        openssl_pkey_export($rogueServerKey, $rogueServerKeyPem);
        self::put('rogueServer', $rogueServerPem . $rogueServerKeyPem);
        $capath = self::$dir . '/rogue-capath';
        mkdir($capath, 0700);
        file_put_contents($capath . '/' . openssl_x509_parse($rogueCa)['hash'] . '.0', $rogueCaPem);
        self::$files['rogueCapath'] = $capath;
    }
}
