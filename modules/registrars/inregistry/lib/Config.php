<?php

namespace AllsWeb\InRegistry;

const VERSION = '2.1.0';
const MODULE = 'inregistry';

/**
 * CAs that issue the EPP server certificates ("TRS Production Server Root CA
 * 2026" and "TRS OT&E Server Root CA 2026", both valid to 4 March 2031). Used
 * to verify the registry when the Registry CA Certificate setting is empty.
 */
const BUNDLED_CA_PRODUCTION = __DIR__ . '/registry-ca-production.pem';
const BUNDLED_CA_OTE = __DIR__ . '/registry-ca-ote.pem';

/**
 * An empty folder given to TLS as 'capath'. Without it PHP adds the folder of
 * openssl.capath in php.ini to the trusted CAs even when 'cafile' is set, and a
 * server any of those CAs vouches for would receive the EPP password.
 */
const TRUSTED_CAPATH = __DIR__ . '/capath';

require_once __DIR__ . '/Helper.php';
require_once __DIR__ . '/EppClient.php';

/**
 * Connection settings for EppClient, built from the WHMCS registrar settings.
 */
function ok_epp_buildConfig(array $config)
{
    $crypto = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
    if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
        $crypto |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
    }

    $ote = !empty($config['TestMode']);

    return [
        'host' => $ote ? 'epp.ote.nixiregistry.in' : 'epp.nixiregistry.in',
        'port' => 700, // IANA-assigned EPP port (RFC 5734)
        'crypto_method' => $crypto,
        'local_cert' => trim((string) ($config['local_cert'] ?? '')),
        'local_pk' => trim((string) ($config['local_pk'] ?? '')),
        'passphrase' => (string) ($config['passphrase'] ?? ''),
        'cafile' => trim((string) ($config['cafile'] ?? '')),
        // Used when 'cafile' is empty.
        'cafile_default' => $ote ? BUNDLED_CA_OTE : BUNDLED_CA_PRODUCTION,
        'identityprefix' => (string) ($config['identityprefix'] ?? ''),
        'connect_timeout' => 30,
        'timeout' => 60,
    ];
}

/**
 * Zones of the .IN registry. Informational only: the registry decides which
 * names can be registered, and WHMCS only routes TLDs assigned to this module.
 */
function ok_epp_gTld()
{
    $in_supported_tld_list = '
.in
.us.in
.up.in
.uk.in
.tv.in
.travel.in
.dr.in
.delhi.in
.cs.in
.coop.in
.com.in
.cn.in
.ca.in
.business.in
.biz.in
.bihar.in
.am.in
.pro.in
.ai.in
.post.in
.6g.in
.pg.in
.5g.in
.me.in
.ind.in
.io.in
.firm.in
.internet.in
.gen.in
.int.in
.org.in
.info.in
.net.in
.gujarat.in
.co.in
.er.in
';
    return ['ccTLD' => ok_epp_line2arr($in_supported_tld_list)];
}

function ok_epp_domainStatus($isStatus = null)
{
    $domainStatus = [
        'clientDeleteProhibited',
        'clientHold',
        'clientRenewProhibited',
        'clientTransferProhibited',
        'clientUpdateProhibited',
        'inactive',
        'ok',
        'pendingCreate',
        'pendingDelete',
        'pendingRenew',
        'pendingTransfer',
        'pendingUpdate',
        'serverDeleteProhibited',
        'serverHold',
        'serverRenewProhibited',
        'serverTransferProhibited',
        'serverUpdateProhibited',
    ];

    return $isStatus === null ? $domainStatus : in_array($isStatus, $domainStatus, true);
}

function ok_epp_contactsType($isType = null)
{
    $contactsType = ['registrant', 'tech', 'admin', 'billing'];

    return $isType === null ? $contactsType : in_array($isType, $contactsType, true);
}

function ok_epp_trstatus($isStatus = null)
{
    $trstatus = ['clientApproved', 'clientCancelled', 'clientRejected', 'pending', 'serverApproved', 'serverCancelled'];

    return $isStatus === null ? $trstatus : in_array($isStatus, $trstatus, true);
}

/**
 * Masks secrets in an EPP document before it is logged: the login <clID>,
 * every <pw>/<newPW> element whatever its namespace prefix (domain:pw,
 * contact:pw, loginSec:pw, ...). Returns [maskedXml, foundSecrets].
 */
function ok_epp_maskXml($xml)
{
    $xml = (string) $xml;
    $secrets = [];

    $xml = preg_replace_callback(
        '#<((?:[A-Za-z_][\w.\-]*:)?(?:pw|newPW))(\s[^>]*)?>(.*?)</\1\s*>#s',
        function ($m) use (&$secrets) {
            if ($m[3] !== '' && $m[3] !== '[LOGIN-SECURITY]') {
                $secrets[] = $m[3];
            }
            return '<' . $m[1] . $m[2] . '>' . ($m[3] === '[LOGIN-SECURITY]' ? $m[3] : '***') . '</' . $m[1] . '>';
        },
        $xml
    );

    // Only the <clID> of the <login> command (unprefixed or epp:) is the registrar login.
    if (preg_match('#<(?:epp:)?login[\s>/]#', $xml)) {
        $xml = preg_replace_callback(
            '#<((?:epp:)?clID)>(.*?)</\1>#s',
            function ($m) {
                // Not added to the secret list: the registrar ID also appears,
                // legitimately, as domain:clID etc. in responses.
                return '<' . $m[1] . '>***</' . $m[1] . '>';
            },
            $xml
        );
    }

    return [$xml, $secrets];
}

/**
 * Every written form of the given secrets (as is, WHMCS-decoded, XML-escaped),
 * longest first, for masking. Values under 4 characters are left alone.
 */
function ok_epp_secretForms(array $secrets)
{
    $forms = [];
    foreach ($secrets as $secret) {
        $secret = (string) $secret;
        if (strlen($secret) < 4) {
            continue;
        }
        $decoded = ok_epp_decodeWhmcs($secret);
        foreach ([$secret, $decoded, ok_epp_xmlEscape($secret), ok_epp_xmlEscape($decoded), htmlspecialchars($decoded, ENT_QUOTES, 'UTF-8')] as $form) {
            if (strlen($form) >= 4) {
                $forms[] = $form;
            }
        }
    }
    $forms = array_values(array_unique($forms));
    usort($forms, function ($a, $b) {
        return strlen($b) - strlen($a);
    });
    return $forms;
}

/** $text with every form of $secrets replaced by ***. */
function ok_epp_maskSecrets($text, array $secrets)
{
    $forms = ok_epp_secretForms($secrets);
    return $forms ? str_replace($forms, '***', (string) $text) : (string) $text;
}

/**
 * The only log of this module: WHMCS module log (Utilities > Logs > Module Log).
 */
function ok_epp_modulelog($send, $responsedata, $action, array $secrets = [])
{
    if (!function_exists('logModuleCall')) {
        return;
    }

    $send = is_scalar($send) ? (string) $send : json_encode($send);
    $responsedata = is_scalar($responsedata) ? (string) $responsedata : json_encode($responsedata);

    list($sendMasked, $s1) = ok_epp_maskXml($send);
    list($respMasked, $s2) = ok_epp_maskXml($responsedata);

    $replace = ok_epp_secretForms(array_merge($secrets, $s1, $s2));

    // Belt and braces: also strip any literal occurrence of a known secret.
    if ($replace) {
        $sendMasked = str_replace($replace, '***', $sendMasked);
        $respMasked = str_replace($replace, '***', $respMasked);
    }

    logModuleCall(MODULE, $action, $sendMasked, $respMasked, $respMasked, $replace);
}
