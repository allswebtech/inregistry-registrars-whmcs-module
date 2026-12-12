<?php

namespace AllsWeb\InRegistry\Tests;

use AllsWeb\InRegistry as IR;
use AllsWeb\InRegistry\Ote;

// The OT&E live suite (tests/ote) run offline against a two-account fake registry.

require_once dirname(__DIR__) . '/ote/harness.php';

/** The fake registry with two accounts: the session's login names the sponsor; transfers, grace periods. */
class TwoAccountRegistry extends FakeRegistry
{
    protected function onLogin($xp, $cmd)
    {
        $this->clID = $this->t($xp, 'epp:clID', $cmd);
        return parent::onLogin($xp, $cmd);
    }

    protected function onCreateDomain($xp, $cmd, $obj)
    {
        $res = parent::onCreateDomain($xp, $cmd, $obj);
        $name = strtolower($this->t($xp, 'domain:name', $obj));
        if (isset($this->domains[$name])) {
            $this->domains[$name]['rgp'] = ['addPeriod'];
        }
        return $res;
    }

    protected function onRenewDomain($xp, $cmd, $obj)
    {
        $res = parent::onRenewDomain($xp, $cmd, $obj);
        $name = strtolower($this->t($xp, 'domain:name', $obj));
        if (strpos($res, 'code="1000"') !== false) {
            $this->domains[$name]['rgp'] = ['renewPeriod'];
        }
        return $res;
    }

    protected function onDeleteDomain($xp, $cmd, $obj)
    {
        $name = strtolower($this->t($xp, 'domain:name', $obj));
        if (isset($this->domains[$name]) && $this->domains[$name]['rgp'] !== ['addPeriod']) {
            $this->domains[$name]['status'] = ['pendingDelete'];
            return $this->respond(1001, 'Command completed successfully; action pending');
        }
        return parent::onDeleteDomain($xp, $cmd, $obj);
    }

    protected function onDeleteContact($xp, $cmd, $obj)
    {
        $id = $this->t($xp, 'contact:id', $obj);
        foreach ($this->domains as $d) {
            if ($d['registrant'] === $id || in_array($id, array_column($d['contacts'], 1), true)) {
                return $this->error(2305, 'Object association prohibits operation');
            }
        }
        return parent::onDeleteContact($xp, $cmd, $obj);
    }

    protected function onTransferDomain($xp, $cmd, $obj)
    {
        $name = strtolower($this->t($xp, 'domain:name', $obj));
        $op = $cmd->getAttribute('op');
        if (!isset($this->domains[$name])) {
            return $this->error(2303, 'Object does not exist');
        }
        $d = &$this->domains[$name];
        $t = $this->transfers[$name] ?? null;
        if ($op === 'request') {
            if ($this->t($xp, 'domain:authInfo/domain:pw', $obj) !== $d['authInfo']) {
                return $this->error(2202, 'Invalid authorization information');
            }
            $this->transfers[$name] = ['trStatus' => 'pending', 'reID' => $this->clID, 'acID' => $d['clID'], 'exDate' => 0];
            $d['status'][] = 'pendingTransfer';
            return $this->respond(1001, 'Command completed successfully; action pending', $this->trnData($name));
        }
        if ($t === null || ($op === 'query' && $t['trStatus'] !== 'pending')) {
            return $this->error(2301, 'Object not pending transfer'); // OT&E, December 2026
        }
        if (in_array($op, ['reject', 'approve', 'cancel'], true)) {
            $this->transfers[$name]['trStatus'] = ['reject' => 'clientRejected', 'approve' => 'clientApproved', 'cancel' => 'clientCancelled'][$op];
            $d['status'] = array_values(array_diff($d['status'], ['pendingTransfer'])) ?: ['ok'];
            if ($op === 'approve') {
                $d['clID'] = $t['reID'];
                $d['exDate'] = strtotime('+1 year', $d['exDate']);
                $this->transfers[$name]['exDate'] = $d['exDate'];
            }
        }
        return $this->respond(1000, 'Command completed successfully', $this->trnData($name));
    }

    protected function trnData($name)
    {
        $t = $this->transfers[$name];
        $ex = !empty($t['exDate']) ? '<domain:exDate>' . self::date($t['exDate']) . '</domain:exDate>' : '';
        return '<domain:trnData xmlns:domain="' . self::NS['domain'] . '"><domain:name>' . self::esc($name) . '</domain:name>'
            . '<domain:trStatus>' . $t['trStatus'] . '</domain:trStatus><domain:reID>' . self::esc($t['reID']) . '</domain:reID>'
            . '<domain:reDate>2026-12-12T10:00:00.0Z</domain:reDate><domain:acID>' . self::esc($t['acID']) . '</domain:acID>'
            . '<domain:acDate>2026-12-17T10:00:00.0Z</domain:acDate>' . $ex . '</domain:trnData>';
    }
}

class OfflineOteClient extends ScriptedEppClient
{
    use Ote\LosesAnswers;
}

function oteEnv(array $extra = [])
{
    return array_merge([
        'NIXI_OTE_A_CLIENT_ID' => 'example_in_a', 'NIXI_OTE_A_PASSWORD' => 'Ote-Pass-A1', 'NIXI_OTE_A_CERT' => Certs::path('cert'), 'NIXI_OTE_A_KEY' => Certs::path('key'),
        'NIXI_OTE_B_CLIENT_ID' => 'example_in_b', 'NIXI_OTE_B_PASSWORD' => 'Ote-Pass-B2', 'NIXI_OTE_B_CERT' => Certs::path('cert'), 'NIXI_OTE_B_KEY' => Certs::path('key'),
        'NIXI_OTE_PREFIX' => 'OTE', 'NIXI_OTE_OUT' => Certs::dir() . '/ote-out',
    ], $extra);
}

test('ote suite: refuses production hosts and CAs before sending anything', function () {
    $cases = [
        'production host' => ['NIXI_OTE_HOST' => 'epp.nixiregistry.in'],
        'a host that is not OT&E' => ['NIXI_OTE_HOST' => 'epp.example.net'],
        'production CA' => ['NIXI_OTE_CA' => IR\BUNDLED_CA_PRODUCTION],
        'missing password' => ['NIXI_OTE_B_PASSWORD' => ''],
        'one account twice' => ['NIXI_OTE_B_CLIENT_ID' => 'EXAMPLE_IN_A'],
    ];
    foreach ($cases as $name => $extra) {
        throws(function () use ($extra) {
            Ote\config(oteEnv($extra));
        }, Ote\Refused::class);
        ob_start();
        $code = Ote\main(oteEnv($extra), function () {
            throw new \LogicException('no connection may be opened');
        }, true);
        ob_end_clean();
        eq(2, $code, $name);
    }
    eq('epp.ote.nixiregistry.in', Ote\config(oteEnv())['host']);
});

test('ote suite: one full pass over every module function on the offline two-account registry', function () {
    $r = new TwoAccountRegistry();
    FakeRegistry::$millis = '.269';
    $GLOBALS['__clients'] = [];
    $factory = function (array $p) use ($r) {
        $client = new OfflineOteClient(IR\ok_epp_buildConfig($p), $r);
        $client->login($p['clid'], $p['pw']);
        return $client;
    };
    \AllsWeb\InRegistry\WebRoots::$roots = ['/nonexistent-web-root'];
    $code = Ote\main(oteEnv(), $factory, true);
    $report = json_decode((string) file_get_contents(Certs::dir() . '/ote-out/report.json'), true);
    $failed = array_values(array_filter($report['steps'], function ($s) {
        return $s['result'] !== 'pass';
    }));
    eq([], array_map(function ($s) {
        return $s['id'] . ': ' . $s['result'] . ' ' . $s['error'];
    }, $failed));
    eq(0, $code);
    $ids = array_column($report['steps'], 'id');
    foreach (['C1-config', 'R1-register-D1', 'N1-nameservers', 'L1-lock', 'K1-contacts', 'E1-eppcode', 'G1-glue', 'W1-renew', 'W2-lost-answer',
        'S1-sync-our-renew', 'S2-sync-unpaid', 'T2-wrong-code', 'T4-reject', 'T5-approve', 'T6-transferred-away', 'X1-delete-D1', 'Z1-cleanup'] as $id) {
        ok(in_array($id, $ids, true), "step {$id}");
    }
    foreach ($report['facts'] as $fact) {
        ok($fact['matches'], 'fact ' . $fact['fact'] . ': ' . json_encode($fact['observed']));
    }
    // Masked: no password or auth code in the report or the transcript.
    $files = file_get_contents(Certs::dir() . '/ote-out/report.json') . file_get_contents(Certs::dir() . '/ote-out/transcript.txt');
    foreach (['Ote-Pass-A1', 'Ote-Pass-B2'] as $secret) {
        notContains($secret, $files);
    }
    notContains('<domain:pw>' . 'Wrong-', $files);
    ok(preg_match('#<domain:authInfo><domain:pw>(?!\*\*\*)#', $files) === 0, 'every auth code masked');
});
