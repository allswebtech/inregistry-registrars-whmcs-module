<?php

namespace AllsWeb\InRegistry\Ote;

use AllsWeb\InRegistry as IR;

/** The registry answer of the next $action command is "lost": it is carried out, then the client reports a time-out. */
final class Loss
{
    public static $next = null;
}

trait LosesAnswers
{
    protected function request($command, $action)
    {
        $res = parent::request($command, $action);
        if (Loss::$next !== null && $action === Loss::$next) {
            Loss::$next = null;
            throw new IR\EppException('Timed out waiting for the registry response (answer dropped on purpose by the OT&E suite)');
        }
        return $res;
    }
}

/** The module's EPP client, pointed at the configured OT&E host. */
class OteClient extends IR\EppClient
{
    use LosesAnswers;
}

/** Calls inregistry_$fn as account $x and records the objects it created. */
function module(Harness $h, $x, $fn, array $params)
{
    $from = count($GLOBALS['__modulelog']);
    $h->noteCall($from);
    $result = call_user_func('inregistry_' . $fn, $params);
    foreach ($h->logSince($from) as $entry) {
        $req = (string) $entry['request'];
        if (preg_match('#<contact:create\b.*?<contact:id>([^<]+)</contact:id>#s', $req, $m)) {
            $h->contacts[] = [$x, $m[1]];
        }
        if (preg_match('#<host:create\b.*?<host:name>([^<]+)</host:name>#s', $req, $m)) {
            $h->hosts[] = [$x, strtolower($m[1])];
        }
    }
    $h->noteCallEnd(count($GLOBALS['__modulelog']));
    return $result;
}

function registryDate(array $info)
{
    return IR\ok_epp_datePart($info['exDate']);
}

function modRows($kind)
{
    return array_values(array_filter(\WHMCS\Database\Capsule::$tables['mod_inregistry'] ?? [], function ($row) use ($kind) {
        return $row['kind'] === $kind;
    }));
}

function logActions(Harness $h, $from)
{
    return array_column($h->logSince($from), 'action');
}

function scenarios(Harness $h)
{
    $cfg = $h->cfg;
    $ns = $cfg['ns'];
    $d1 = $h->domains['D1']['name'];
    $glue = 'ns1.' . $d1;
    list($v4, $v6) = $cfg['glue'];
    $today = gmdate('Y-m-d');

    // ---- settings ----------------------------------------------------------------
    $h->step('C1-config', 'inregistry_GetConfigArray + inregistry_config_validate (Save Changes) for A and B', 'the settings form, then file checks and login/logout pass', function (Harness $h) {
        $keys = array_keys(inregistry_GetConfigArray());
        $h->check($keys === ['Description', 'local_cert', 'local_pk', 'passphrase', 'cafile', 'clid', 'pw', 'identityprefix', 'TestMode'], 'config keys: ' . implode(',', $keys));
        foreach (['A', 'B'] as $x) {
            $p = $h->params($x);
            $problems = IR\ok_epp_certificateProblems($p);
            $h->check($problems === [], "certificate files of {$x}: " . implode(' ', $problems));
            inregistry_config_validate($p); // throws on any problem
        }
        $greeting = $h->withRaw('A', function ($con) {
            return $con->getGreeting();
        });
        $h->greeting = $greeting;
        $h->check(!empty($greeting['parsed']), 'greeting parsed');
        $h->fact('loginSec offered in the greeting', false, in_array('urn:ietf:params:xml:ns:epp:loginSec-1.0', $greeting['extURI'], true));
        $h->note('extURI', $greeting['extURI']);
    });

    // ---- registration ------------------------------------------------------------
    foreach (['D1', 'D2', 'D3'] as $key) {
        $h->step("R1-register-{$key}", "inregistry_RegisterDomain {$h->domains[$key]['name']} (A, 1 year)", 'success; the registry has it for A, locked, with the nameservers', function (Harness $h) use ($key, $ns) {
            $res = module($h, 'A', 'RegisterDomain', $h->params('A', $key, ['ns1' => $ns[0], 'ns2' => $ns[1]]));
            $h->check($res === ['success' => true], 'module answer: ' . json_encode($res));
            $info = $h->mustInfo('A', $key);
            $h->check(strcasecmp($info['clID'], $h->cfg['accounts']['A']['clid']) === 0, 'sponsor is A');
            $h->check(array_map('strtolower', $info['ns']) === array_map('strtolower', [$ns[0], $ns[1]]), 'nameservers: ' . implode(',', $info['ns']));
            $h->check(in_array('clientTransferProhibited', $info['status'], true), 'locked after registration');
            $h->check($info['registrant'] !== '', 'registrant set');
            $h->note('status', $info['status']);
            $h->note('rgp', $info['rgpStatus']);
            $h->note('exDate', $info['exDate']);
            $h->setW($key, registryDate($info));
            $h->fact('rgp status after create', ['addPeriod'], $info['rgpStatus']);
        });
    }

    // ---- nameservers -------------------------------------------------------------
    if ($h->wants('NS')) {
        $h->step('N1-nameservers', 'inregistry_GetNameservers, inregistry_SaveNameservers to a set that keeps one', 'the exact set at the registry, no duplicate add', function (Harness $h) use ($ns) {
            $res = module($h, 'A', 'GetNameservers', $h->params('A', 'D1'));
            $h->check(array_map('strtolower', array_values($res)) === array_map('strtolower', [$ns[0], $ns[1]]), 'GetNameservers: ' . json_encode($res));
            $from = count($GLOBALS['__modulelog']);
            $res = module($h, 'A', 'SaveNameservers', $h->params('A', 'D1', ['ns1' => strtoupper($ns[1]), 'ns2' => $ns[2]]));
            $h->check($res === ['success' => true], 'SaveNameservers: ' . json_encode($res));
            foreach ($h->outcomesSince($from) as $o) {
                if ($o['action'] === 'domainUpdateNS') {
                    $h->check(stripos($o['request'], '<domain:add><domain:ns><domain:hostObj>' . $ns[1]) === false, 'the kept nameserver is not added again');
                }
            }
            $info = $h->mustInfo('A', 'D1');
            $h->check(array_map('strtolower', $info['ns']) === array_map('strtolower', [$ns[1], $ns[2]]), 'registry nameservers: ' . implode(',', $info['ns']));
            $res = module($h, 'A', 'SaveNameservers', $h->params('A', 'D1', ['ns1' => $ns[1], 'ns2' => $ns[2]]));
            $h->check($res === ['success' => true], 'saving the same set again');
        }, ['R1-register-D1']);
    }

    // ---- lock --------------------------------------------------------------------
    if ($h->wants('LOCK')) {
        $h->step('L1-lock', 'inregistry_GetRegistrarLock, inregistry_SaveRegistrarLock off and on', 'clientTransferProhibited follows', function (Harness $h) {
            $h->check(module($h, 'A', 'GetRegistrarLock', $h->params('A', 'D1')) === 'locked', 'locked');
            $h->check(module($h, 'A', 'SaveRegistrarLock', $h->params('A', 'D1', ['lockenabled' => 'unlocked'])) === ['success' => true], 'unlock');
            $h->check(!in_array('clientTransferProhibited', $h->mustInfo('A', 'D1')['status'], true), 'registry: unlocked');
            $h->check(module($h, 'A', 'GetRegistrarLock', $h->params('A', 'D1')) === 'unlocked', 'GetRegistrarLock: unlocked');
            $h->check(module($h, 'A', 'SaveRegistrarLock', $h->params('A', 'D1', ['lockenabled' => 'locked'])) === ['success' => true], 'lock');
            $h->check(in_array('clientTransferProhibited', $h->mustInfo('A', 'D1')['status'], true), 'registry: locked');
        }, ['R1-register-D1']);
    }

    // ---- contacts ----------------------------------------------------------------
    if ($h->wants('CONTACT')) {
        $h->step('K1-contacts', 'inregistry_GetContactDetails, inregistry_SaveContactDetails (registrant city)', 'the registrant gets its own contact with the new city; the other roles keep theirs', function (Harness $h) {
            $contacts = module($h, 'A', 'GetContactDetails', $h->params('A', 'D1'));
            $h->check(isset($contacts['Registrant']['City'], $contacts['Admin']['City']), 'roles: ' . implode(',', array_keys((array) $contacts)));
            $before = $h->mustInfo('A', 'D1');
            $contacts['Registrant']['City'] = 'Jaipur';
            $res = module($h, 'A', 'SaveContactDetails', $h->params('A', 'D1', ['contactdetails' => $contacts]));
            $h->check($res === ['success' => true], 'SaveContactDetails: ' . json_encode($res));
            $after = $h->mustInfo('A', 'D1');
            $h->check($after['registrant'] !== $before['registrant'], 'new registrant contact ' . $after['registrant']);
            $city = $h->withRaw('A', function ($con) use ($after) {
                return $con->contactInfo($after['registrant'])['contact']['postalInfo']['addr']['city'];
            });
            $h->check($city === 'Jaipur', "registry: registrant city {$city}");
            $again = module($h, 'A', 'GetContactDetails', $h->params('A', 'D1'));
            $h->check($again['Registrant']['City'] === 'Jaipur' && $again['Admin']['City'] !== 'Jaipur', 'GetContactDetails shows it');
        }, ['R1-register-D1']);
    }

    // ---- EPP code ----------------------------------------------------------------
    if ($h->wants('EPPCODE')) {
        $h->step('E1-eppcode', 'inregistry_GetEPPCode, inregistry_changeEppCode, inregistry_GetEPPCode', 'the code the registry has; a new one after the change', function (Harness $h) {
            $first = module($h, 'A', 'GetEPPCode', $h->params('A', 'D1'));
            $h->check(!empty($first['eppcode']), 'a code');
            $h->secrets[] = $first['eppcode'];
            $h->check($h->mustInfo('A', 'D1')['authInfo'] === $first['eppcode'], 'registry has the same code');
            $changed = module($h, 'A', 'changeEppCode', $h->params('A', 'D1'));
            $h->check(!empty($changed['success']), 'changeEppCode: ' . json_encode($changed));
            $second = module($h, 'A', 'GetEPPCode', $h->params('A', 'D1'));
            $h->secrets[] = (string) ($second['eppcode'] ?? '');
            $h->check(!empty($second['eppcode']) && $second['eppcode'] !== $first['eppcode'], 'a different code');
            $h->check($h->mustInfo('A', 'D1')['authInfo'] === $second['eppcode'], 'registry has the new code');
        }, ['R1-register-D1']);
    }

    // ---- glue --------------------------------------------------------------------
    if ($h->wants('GLUE')) {
        $hostAddrs = function (Harness $h, $name) {
            return $h->withRaw('A', function ($con) use ($name) {
                try {
                    return $con->hostInfo($name)['host']['addr'];
                } catch (IR\EppException $e) {
                    return $e->getCode();
                }
            });
        };
        $canon = function ($addrs) {
            return is_array($addrs) ? array_map('AllsWeb\InRegistry\ok_epp_canonicalIp', $addrs) : $addrs;
        };
        $h->step('G1-glue', "inregistry_RegisterNameserver / ModifyNameserver / DeleteNameserver for {$glue}", 'the host with each address, used as a nameserver, then deleted', function (Harness $h) use ($glue, $v4, $v6, $ns, $hostAddrs, $canon) {
            $p = $h->params('A', 'D1');
            $h->check(module($h, 'A', 'RegisterNameserver', $p + ['nameserver' => $glue, 'ipaddress' => $v4]) === ['success' => true], 'register with IPv4');
            $h->check($canon($hostAddrs($h, $glue)) === [IR\ok_epp_canonicalIp($v4)], 'registry: IPv4 only');
            $h->check(module($h, 'A', 'RegisterNameserver', $p + ['nameserver' => $glue, 'ipaddress' => $v4]) === ['success' => true], 'register again with the same IP: nothing to do');
            $h->check(module($h, 'A', 'ModifyNameserver', $p + ['nameserver' => $glue, 'currentipaddress' => $v4, 'newipaddress' => $v6]) === ['success' => true], 'IPv4 -> IPv6');
            $raw = $hostAddrs($h, $glue);
            $h->check($canon($raw) === [IR\ok_epp_canonicalIp($v6)], 'registry: IPv6 only, ' . json_encode($raw));
            $h->fact('IPv6 as the registry returns it', 'written out in full', is_array($raw) && $raw && strpos($raw[0], '::') === false ? 'written out in full' : json_encode($raw));
            $h->check(module($h, 'A', 'ModifyNameserver', $p + ['nameserver' => $glue, 'currentipaddress' => $v6, 'newipaddress' => $v4]) === ['success' => true], 'IPv6 (as WHMCS writes it) -> IPv4');
            $h->check($canon($hostAddrs($h, $glue)) === [IR\ok_epp_canonicalIp($v4)], 'registry: IPv4 again');
            $h->check(module($h, 'A', 'SaveNameservers', $p + ['ns1' => $ns[1], 'ns2' => $glue]) === ['success' => true], 'used as nameserver');
            $h->check(in_array($glue, array_map('strtolower', $h->mustInfo('A', 'D1')['ns']), true), 'registry: domain uses it');
            $h->check(module($h, 'A', 'SaveNameservers', $p + ['ns1' => $ns[1], 'ns2' => $ns[2]]) === ['success' => true], 'nameservers back');
            $h->check(module($h, 'A', 'DeleteNameserver', $p + ['nameserver' => $glue]) === ['success' => true], 'delete');
            $h->check($hostAddrs($h, $glue) === 2303, 'registry: host gone');
        }, ['R1-register-D1']);
    }

    // ---- renewals ----------------------------------------------------------------
    if ($h->wants('RENEW')) {
        $h->step('W1-renew', 'inregistry_RenewDomain 1 year', 'success; the registry date one year later; the record done', function (Harness $h) {
            $r0 = registryDate($h->mustInfo('A', 'D1'));
            $h->setW('D1', $r0);
            $h->check(module($h, 'A', 'RenewDomain', $h->params('A', 'D1', ['regperiod' => 1])) === ['success' => true], 'renew');
            $r1 = registryDate($h->mustInfo('A', 'D1'));
            $h->check($r1 === IR\ok_epp_addYears($r0, 1), "registry {$r0} -> {$r1}");
            $rows = modRows('renew');
            $h->check(end($rows)['state'] === 'done', 'record done');
            $h->note('rgp after renew', $h->mustInfo('A', 'D1')['rgpStatus']);
        }, ['R1-register-D1']);

        $h->step('W2-lost-answer', 'inregistry_RenewDomain with its answer dropped, then the same RenewDomain again', 'the retry sends the stale curExpDate, is refused, settles as success; one year in all', function (Harness $h) {
            $r1 = registryDate($h->mustInfo('A', 'D1'));
            $h->setW('D1', $r1); // WHMCS moved its date after the first renewal
            Loss::$next = 'domainRenew';
            $res = module($h, 'A', 'RenewDomain', $h->params('A', 'D1', ['regperiod' => 1]));
            $h->check(isset($res['error']), 'first attempt reported as failed: ' . json_encode($res));
            $r2 = registryDate($h->mustInfo('A', 'D1'));
            $h->check($r2 === IR\ok_epp_addYears($r1, 1), "the renew was carried out: {$r1} -> {$r2}");
            $rows = modRows('renew');
            $h->check(end($rows)['state'] === 'pending', 'record pending');

            $from = count($GLOBALS['__modulelog']);
            $res = module($h, 'A', 'RenewDomain', $h->params('A', 'D1', ['regperiod' => 1]));
            $h->check($res === ['success' => true], 'retry answered success: ' . json_encode($res));
            $stale = null;
            foreach ($h->outcomesSince($from) as $o) {
                if ($o['action'] === 'domainRenew') {
                    $stale = $o;
                    $h->check(strpos($o['request'], "<domain:curExpDate>{$r1}</domain:curExpDate>") !== false, "retry sent the stale curExpDate {$r1}");
                }
            }
            $h->check($stale !== null && $stale['code'] >= 2000, 'retry refused by the registry');
            $h->fact('answer to a stale curExpDate', 2004, $stale !== null ? $stale['code'] : null);
            $h->note('stale answer', $stale !== null ? ['code' => $stale['code'], 'msg' => $stale['msg'], 'reason' => $stale['reason']] : null);
            $h->check(in_array('RenewDomain-alreadyDone', logActions($h, $from), true), 'settled from the registry date');
            $r3 = registryDate($h->mustInfo('A', 'D1'));
            $h->check($r3 === $r2, "no second renew: still {$r3}");
            $rows = modRows('renew');
            $h->check(end($rows)['state'] === 'done', 'record done');
            $h->setW('D1', $r2);
        }, ['W1-renew']);
    }

    // ---- sync --------------------------------------------------------------------
    if ($h->wants('SYNC')) {
        $h->step('S1-sync-our-renew', 'inregistry_Sync on D1, WHMCS one year behind its own done renewal', 'the registry date, active', function (Harness $h) {
            $r = registryDate($h->mustInfo('A', 'D1'));
            $h->setW('D1', IR\ok_epp_addYears($r, -1));
            $h->check(module($h, 'A', 'Sync', $h->params('A', 'D1')) === ['active' => true, 'expirydate' => $r], 'registry date');
            $h->setW('D1', $r);
        }, ['W1-renew']);

        $branches = [
            'unknown' => ['WHMCS date unknown', function ($r) { return ''; }, function ($r) { return $r; }, null],
            'equal' => ['WHMCS date = registry date', function ($r) { return $r; }, function ($r) { return $r; }, null],
            'behind' => ['registry behind WHMCS', function ($r) { return IR\ok_epp_addYears($r, 1); }, function ($r) { return $r; }, 'Sync-registryBehind'],
            'console' => ['registry ahead, WHMCS date ahead (console renewal)', function ($r) { return IR\ok_epp_addDays($r, -180); }, function ($r) { return $r; }, 'Sync-consoleRenewal'],
            'unpaid' => ['registry ahead, WHMCS date past (unpaid)', function ($r) use ($today) { return IR\ok_epp_addDays($today, -10); }, function ($r) use ($today) { return IR\ok_epp_addDays($today, -10); }, 'Sync-unpaidRenewal'],
        ];
        foreach ($branches as $id => $b) {
            list($label, $w, $expect, $action) = $b;
            $h->step("S2-sync-{$id}", "inregistry_Sync on D3: {$label}", 'the date of the README table', function (Harness $h) use ($w, $expect, $action, $today) {
                $r = registryDate($h->mustInfo('A', 'D3'));
                $h->setW('D3', $w($r));
                $from = count($GLOBALS['__modulelog']);
                $res = module($h, 'A', 'Sync', $h->params('A', 'D3'));
                $date = $expect($r);
                $h->check($res === [($date < $today ? 'expired' : 'active') => true, 'expirydate' => $date], 'answer: ' . json_encode($res));
                if ($action !== null) {
                    $h->check(in_array($action, logActions($h, $from), true), "Module Log {$action}");
                }
                $page = inregistry_GetDomainInformation($h->params('A', 'D3'));
                $h->check($page->values['ExpiryDate']->toDateString() === $date, 'domain page shows the same date');
            }, ['R1-register-D3']);
        }
    }

    // ---- transfer A -> B, then transferredAway -----------------------------------
    if ($h->wants('TRANSFER')) {
        $code = null;
        $h->step('T1-prepare', 'A: inregistry_SaveRegistrarLock off, inregistry_changeEppCode, inregistry_GetEPPCode on D2', 'unlocked, a known code', function (Harness $h) use (&$code) {
            $h->check(module($h, 'A', 'SaveRegistrarLock', $h->params('A', 'D2', ['lockenabled' => 'unlocked'])) === ['success' => true], 'unlock');
            $h->check(!empty(module($h, 'A', 'changeEppCode', $h->params('A', 'D2'))['success']), 'new code');
            $code = (string) (module($h, 'A', 'GetEPPCode', $h->params('A', 'D2'))['eppcode'] ?? '');
            $h->secrets[] = $code;
            $h->check($code !== '', 'code read');
            $h->check(!in_array('clientTransferProhibited', $h->mustInfo('A', 'D2')['status'], true), 'registry: unlocked');
        }, ['R1-register-D2']);

        $h->step('T2-wrong-code', 'B: inregistry_TransferDomain with a wrong code', 'refused (2202), nothing pending', function (Harness $h) use (&$code) {
            $wrong = 'Wrong-' . substr(md5((string) $code), 0, 10) . '!1';
            $h->secrets[] = $wrong;
            $res = module($h, 'B', 'TransferDomain', $h->params('B', 'D2', ['transfersecret' => $wrong]));
            $h->check(isset($res['error']), 'refused: ' . json_encode($res));
            $h->check(strpos($res['error'], $wrong) === false, 'the code is not in the message');
            $h->fact('transfer request with a wrong code', 2202, (int) (preg_match('/\(EPP (\d+)\)/', $res['error'], $m) ? $m[1] : 0));
            $h->check(!in_array('pendingTransfer', $h->mustInfo('A', 'D2')['status'], true), 'nothing pending');
        }, ['T1-prepare']);

        $h->step('T3-request', 'B: inregistry_TransferDomain with the right code, inregistry_TransferSync', 'pending; info as B names A and gives no code', function (Harness $h) use (&$code) {
            $res = module($h, 'B', 'TransferDomain', $h->params('B', 'D2', ['transfersecret' => $code]));
            $h->check($res === ['success' => true], 'requested: ' . json_encode($res));
            $h->check(module($h, 'B', 'TransferSync', $h->params('B', 'D2')) === ['completed' => false], 'TransferSync: still pending');
            $asB = $h->info('B', 'D2');
            $h->fact('domain:info by the gaining registrar, no code sent', 1000, $asB['code']);
            if ($asB['code'] === 1000) {
                $h->check(strcasecmp($asB['domain']['clID'], $h->cfg['accounts']['A']['clid']) === 0, 'B sees A as sponsor');
                $h->check($asB['domain']['authInfo'] === '', 'no code returned to B');
            }
        }, ['T2-wrong-code']);

        $h->step('T4-reject', 'A rejects (raw transfer op=reject); B: inregistry_TransferSync', 'failed (a query of an ended transfer answers 2301 on OT&E); still A', function (Harness $h) {
            $h->withRaw('A', function ($con) use ($h) {
                $con->domainTransfer($h->domains['D2']['name'], 'reject');
            });
            $res = module($h, 'B', 'TransferSync', $h->params('B', 'D2'));
            $h->check(!empty($res['failed']) && !isset($res['error']), 'TransferSync: failed, ' . json_encode($res));
            $h->check(strcasecmp($h->mustInfo('A', 'D2')['clID'], $h->cfg['accounts']['A']['clid']) === 0, 'still A');
        }, ['T3-request']);

        $h->step('T5-approve', 'B requests again; A approves (raw transfer op=approve); B: inregistry_TransferSync', 'completed; the registry names B', function (Harness $h) use (&$code) {
            $h->check(module($h, 'B', 'TransferDomain', $h->params('B', 'D2', ['transfersecret' => $code])) === ['success' => true], 'requested again');
            try {
                $h->withRaw('A', function ($con) use ($h) {
                    $con->domainTransfer($h->domains['D2']['name'], 'approve');
                });
            } catch (IR\EppException $e) {
                $h->note('approve', $e->getMessage());
                module($h, 'B', 'canceldomaintransfer', $h->params('B', 'D2'));
                throw new NotCovered('OT&E did not let A approve (' . $e->getMessage() . '); B cancelled its request');
            }
            $h->setW('D2', '', 'B');
            $res = module($h, 'B', 'TransferSync', $h->params('B', 'D2'));
            $h->check(!empty($res['completed']), 'TransferSync completed: ' . json_encode($res));
            $info = $h->mustInfo('B', 'D2');
            $h->check(strcasecmp($info['clID'], $h->cfg['accounts']['B']['clid']) === 0, 'sponsor is B');
            $h->check(in_array('clientTransferProhibited', $info['status'], true), 'B locked it after the transfer');
            $h->domains['D2']['owner'] = 'B';
        }, ['T4-reject']);

        $h->step('T6-transferred-away', 'A: inregistry_Sync on D2, now sponsored by B', 'transferredAway; info as A answers 1000 with B as sponsor and no code', function (Harness $h) {
            $asA = $h->info('A', 'D2');
            $h->fact('domain:info by the losing registrar, no code sent', 1000, $asA['code']);
            if ($asA['code'] === 1000) {
                $h->check(strcasecmp($asA['domain']['clID'], $h->cfg['accounts']['B']['clid']) === 0, 'A sees B as sponsor');
                $h->check($asA['domain']['authInfo'] === '', 'no code returned to A');
            }
            $h->check(module($h, 'A', 'Sync', $h->params('A', 'D2')) === ['transferredAway' => true], 'Sync: transferredAway');
        }, ['T5-approve']);
    }

    // ---- delete ------------------------------------------------------------------
    if ($h->wants('DELETE')) {
        foreach (['D3' => 'inside the add grace period', 'D1' => 'after a renewal'] as $key => $when) {
            $h->step("X1-delete-{$key}", "inregistry_RequestDelete {$h->domains[$key]['name']} ({$when})", 'success; purged, or pendingDelete', function (Harness $h) use ($key) {
                $from = count($GLOBALS['__modulelog']);
                $h->check(module($h, 'A', 'RequestDelete', $h->params('A', $key)) === ['success' => true], 'deleted');
                foreach ($h->outcomesSince($from) as $o) {
                    if ($o['action'] === 'domainDelete') {
                        $h->note('delete answer', $o['code']);
                    }
                }
                $after = $h->info('A', $key);
                $state = $after['code'] === 2303 ? 'purged' : ($after['code'] === 1000 && in_array('pendingDelete', $after['domain']['status'], true) ? 'pendingDelete' : 'still there: ' . json_encode($after));
                $h->check(in_array($state, ['purged', 'pendingDelete'], true), "registry: {$state}");
                $h->fact("delete {$key}", $key === 'D3' ? 'purged' : 'pendingDelete', $state);
                $h->domains[$key]['owner'] = '';
            }, ["R1-register-{$key}"]);
        }
    }

    // ---- cleanup (always) --------------------------------------------------------
    $h->step('Z1-cleanup', 'delete what the run left: domains, hosts, contacts (both accounts)', 'nothing left but objects the registry keeps until it purges a deleted domain', function (Harness $h) {
        $left = [];
        foreach ($h->domains as $key => $d) {
            if ($d['owner'] === '') {
                continue;
            }
            $x = $d['owner'];
            $res = call_user_func('inregistry_RequestDelete', $h->params($x, $key));
            if (isset($res['error']) && strpos($res['error'], '(EPP 2303)') === false) {
                $left[] = "domain {$d['name']} ({$x}): {$res['error']}";
            }
        }
        foreach (array_reverse($h->hosts) as $host) {
            list($x, $name) = $host;
            $h->withRaw($x, function ($con) use ($name, &$left) {
                try {
                    $con->hostDelete($name);
                } catch (IR\EppException $e) {
                    if ($e->getCode() !== 2303) {
                        $left[] = "host {$name}: " . $e->getMessage();
                    }
                }
            });
        }
        foreach (array_reverse($h->contacts) as $contact) {
            list($x, $id) = $contact;
            $h->withRaw($x, function ($con) use ($id, &$left) {
                try {
                    $con->contactDelete($id);
                } catch (IR\EppException $e) {
                    if ($e->getCode() !== 2303) {
                        $left[] = "contact {$id}: " . $e->getMessage();
                    }
                }
            });
        }
        $h->note('left', $left);
        // A contact or host still linked to a domain in pendingDelete (2305) goes when the registry purges the domain.
        foreach ($left as $line) {
            $h->check(strpos($line, '(EPP 2305)') !== false, 'left only while still linked: ' . $line);
        }
    });
}
