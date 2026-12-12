<?php

namespace AllsWeb\InRegistry\Tests;

use AllsWeb\InRegistry as IR;

// Renewals recorded in the module's table, Sync of expiry dates, transferredAway.

function day($offset)
{
    return gmdate('Y-m-d', strtotime(($offset >= 0 ? '+' : '') . $offset . ' days'));
}

function plusYears($date, $years)
{
    return gmdate('Y-m-d', strtotime("{$date} 00:00:00 UTC +{$years} years"));
}

/** example.in at the registry expiring on $registry, WHMCS expiry $whmcs. */
function renewSetup($registry, $whmcs, array $rgp = [])
{
    $r = registryWithDomain(['exDate' => strtotime("{$registry} 10:00:00 UTC"), 'rgp' => $rgp]);
    whmcsExpiry($whmcs);
    return $r;
}

function registryExpiry(FakeRegistry $r, $name = 'example.in')
{
    return gmdate('Y-m-d', $r->domains[$name]['exDate']);
}

/** Renew commands the registry carried out (refused ones not counted). */
function renewsCarriedOut(FakeRegistry $r, $before)
{
    $years = (int) gmdate('Y', strtotime(registryExpiry($r) . ' UTC')) - (int) gmdate('Y', strtotime($before . ' UTC'));
    return $years;
}

function moduleRows($kind)
{
    return array_values(array_filter(\WHMCS\Database\Capsule::$tables['mod_inregistry'] ?? [], function ($row) use ($kind) {
        return $row['kind'] === $kind;
    }));
}

function logged($action)
{
    return implode("\n", array_column(array_values(array_filter($GLOBALS['__modulelog'], function ($l) use ($action) {
        return $l['action'] === $action;
    })), 'response'));
}

function sync($extra = [])
{
    return IR\ok_epp_SyncDomain(params($extra), 'example.in');
}

function renew($years, $extra = [])
{
    return IR\ok_epp_RenewDomain(params(['regperiod' => $years] + $extra), 'example.in');
}

test('renew: lost answer, retried before the sync: one renew at the registry', function () {
    $w = day(20);
    $r = renewSetup($w, $w);
    $r->failures['renew:domain'] = ['dropAfter' => true, 'times' => 1, 'code' => 0, 'msg' => ''];
    ok(isset(renew(1)['error']), 'WHMCS sees a failure');
    eq(plusYears($w, 1), registryExpiry($r), 'the renew was carried out');
    $rows = moduleRows('renew');
    eq(1, count($rows));
    eq(['pending', $w, 1, 1, $w, plusYears($w, 1)], [$rows[0]['state'], $rows[0]['cur_exp_date'], (int) $rows[0]['years'],
        (int) $rows[0]['period'], $rows[0]['whmcs_exp_date'], $rows[0]['target_exp_date']]);

    // The domain page does not settle anything (the admin opens it to retry).
    inregistry_GetDomainInformation(params());
    eq('pending', moduleRows('renew')[0]['state']);

    // The admin retries the same renewal: same curExpDate, refused, target reached: success.
    eq(['success' => true], renew(1));
    eq(plusYears($w, 1), registryExpiry($r), 'still one year');
    $sent = $r->commandsFor('renew:domain');
    eq(2, count($sent));
    eq($w, xp($sent[1]['xml'])->query('//domain:curExpDate')->item(0)->textContent, 'retry reused curExpDate');
    eq('done', moduleRows('renew')[0]['state']);
    contains(plusYears($w, 1), logged('RenewDomain-alreadyDone'));
    whmcsExpiry(plusYears($w, 1)); // WHMCS adds the year on success
    eq(['active' => true, 'expirydate' => plusYears($w, 1)], sync());
});

test('renew: lost answer settled by the sync; next year the paid renewal reaches the registry', function () {
    $r = renewSetup('2027-01-10', '2027-01-10');
    $r->failures['renew:domain'] = ['dropAfter' => true, 'times' => 1, 'code' => 0, 'msg' => ''];
    ok(isset(renew(1)['error']));
    // The sync sees the target at the registry: the row is done, WHMCS gets the date.
    eq(['active' => true, 'expirydate' => '2028-01-10'], sync());
    eq('done', moduleRows('renew')[0]['state']);
    whmcsExpiry('2028-01-10');
    // The admin closes the queue item without a retry. A year later the customer pays again.
    eq(['success' => true], renew(1));
    eq('2029-01-10', registryExpiry($r), 'the paid year reached the registry');
    eq('2028-01-10', xp(lastCommand($r, 'renew:domain'))->query('//domain:curExpDate')->item(0)->textContent);
});

test('renew: retried twice after lost answers, the registry renews once', function () {
    $r = renewSetup('2027-01-10', '2027-01-10');
    $r->failures['renew:domain'] = ['dropAfter' => true, 'times' => 1, 'code' => 0, 'msg' => ''];
    ok(isset(renew(1)['error']));
    $r->failures['renew:domain'] = ['drop' => true, 'times' => 1, 'code' => 0, 'msg' => ''];
    ok(isset(renew(1)['error']), 'second attempt: no answer either');
    eq('pending', moduleRows('renew')[0]['state']);
    eq(['success' => true], renew(1));
    eq('2028-01-10', registryExpiry($r));
    eq(1, count(moduleRows('renew')), 'one record for the three attempts');
    eq('done', moduleRows('renew')[0]['state']);
});

test('renew: a pending row is reused only for the same renewal (same years, same WHMCS date)', function () {
    // Never reached the registry; the same renewal again resends it unchanged.
    $r = renewSetup('2027-01-10', '2027-01-10');
    $r->failures['renew:domain'] = ['drop' => true, 'times' => 1, 'code' => 0, 'msg' => ''];
    ok(isset(renew(2)['error']));
    eq(['success' => true], renew(2));
    eq('2029-01-10', registryExpiry($r));
    foreach ($r->commandsFor('renew:domain') as $c) {
        eq('2027-01-10', xp($c['xml'])->query('//domain:curExpDate')->item(0)->textContent);
        eq('2', xp($c['xml'])->query('//domain:period')->item(0)->textContent);
    }

    // Another number of years: the old row is settled (abandoned, the registry did not
    // move) and the current call's period is sent.
    $r = renewSetup('2027-01-10', '2027-01-10');
    $r->failures['renew:domain'] = ['drop' => true, 'times' => 1, 'code' => 0, 'msg' => ''];
    ok(isset(renew(2)['error']));
    eq(['success' => true], renew(1));
    eq('2028-01-10', registryExpiry($r));
    eq('1', xp(lastCommand($r, 'renew:domain'))->query('//domain:period')->item(0)->textContent);
    $rows = moduleRows('renew');
    eq(['abandoned', 'done'], [$rows[count($rows) - 2]['state'], end($rows)['state']]);

    // Another WHMCS date: settled as done when the registry reached its target.
    $r = renewSetup('2027-01-10', '2027-01-10');
    $r->failures['renew:domain'] = ['dropAfter' => true, 'times' => 1, 'code' => 0, 'msg' => ''];
    ok(isset(renew(1)['error']));
    whmcsExpiry('2028-01-10'); // moved by hand
    eq(['success' => true], renew(1));
    eq('2029-01-10', registryExpiry($r), 'a new renewal, sent from the registry date');
    $rows = moduleRows('renew');
    eq(['done', 'done'], [$rows[count($rows) - 2]['state'], end($rows)['state']]);
});

test('renew: a definite refusal fails the row; a later renewal never sends its years', function () {
    $r = renewSetup('2027-01-10', '2027-01-10');
    $r->failures['renew:domain'] = ['code' => 2105, 'msg' => 'Object is not eligible for renewal', 'times' => 1];
    eq(['error' => 'Object is not eligible for renewal (EPP 2105)'], renew(3));
    eq('failed', moduleRows('renew')[0]['state']);
    eq(['success' => true], renew(1));
    eq('1', xp(lastCommand($r, 'renew:domain'))->query('//domain:period')->item(0)->textContent, 'never the 3 years of the refused call');
    eq('2028-01-10', registryExpiry($r));

    // 2400 and 2500-2502 are not definite: the row stays pending (same renewal resends it).
    foreach ([2400, 2500, 2501, 2502] as $code) {
        $r = renewSetup('2027-01-10', '2027-01-10');
        $r->failures['renew:domain'] = ['code' => $code, 'msg' => 'Command failed', 'times' => 1];
        ok(isset(renew(1)['error']));
        $rows = moduleRows('renew');
        eq('pending', end($rows)['state'], "EPP {$code}");
        eq(['success' => true], renew(1));
        eq('2028-01-10', registryExpiry($r), "EPP {$code}");
    }

    // A pending row whose registry date moved elsewhere: closed, the next attempt starts fresh.
    $r = renewSetup('2027-01-10', '2027-01-10');
    $r->failures['renew:domain'] = ['drop' => true, 'times' => 1, 'code' => 0, 'msg' => ''];
    renew(1);
    $r->domains['example.in']['exDate'] = strtotime('2030-01-10 10:00:00 UTC');
    $res = renew(1);
    contains('Parameter value range error (EPP 2004)', $res['error']);
    contains('closed', $res['error']);
    $rows = moduleRows('renew');
    eq('closed', end($rows)['state']);
    whmcsExpiry('2030-01-10');
    eq(['success' => true], renew(1));
    eq('2031-01-10', registryExpiry($r));
});

test('renew: two legitimate consecutive renewals are both carried out', function () {
    $r = renewSetup('2027-01-10', '2027-01-10');
    eq(['success' => true], renew(1));
    whmcsExpiry('2028-01-10');
    eq(['success' => true], renew(1));
    eq('2029-01-10', registryExpiry($r));
    eq(['done', 'done'], array_column(moduleRows('renew'), 'state'));
    eq(['2027-01-10', '2028-01-10'], array_column(moduleRows('renew'), 'cur_exp_date'));
    eq(['2028-01-10', '2029-01-10'], array_column(moduleRows('renew'), 'target_exp_date'));
});

test('renew: late payment after the grace sends nothing for the year the registry already renewed', function () {
    $w = day(-50);
    $r = renewSetup(plusYears($w, 1), $w);
    eq(['expired' => true, 'expirydate' => $w], sync());
    eq(['success' => true], renew(1));
    eq([], $r->commandsFor('renew:domain'));
    contains(plusYears($w, 1), logged('RenewDomain-alreadyRenewed'));
    eq(plusYears($w, 1), moduleRows('renew')[0]['target_exp_date']);
    whmcsExpiry(plusYears($w, 1));
    eq(['active' => true, 'expirydate' => plusYears($w, 1)], sync());

    // Paying 2 years renews the one the registry does not have.
    $r = renewSetup(plusYears($w, 1), $w);
    eq(['success' => true], renew(2));
    eq(plusYears($w, 2), registryExpiry($r));
});

test('renew: two unpaid auto-renewals and one paid year: WHMCS ends one year on, the sync keeps it there', function () {
    foreach ([-400, -100] as $offset) { // W+1y past (realistic) and in the future
        $w = day($offset);
        $r = renewSetup(plusYears($w, 2), $w);
        eq(['success' => true], renew(1));
        eq([], $r->commandsFor('renew:domain'), 'the registry has the year');
        $rows = moduleRows('renew');
        eq(plusYears($w, 1), end($rows)['target_exp_date'], 'target W + period, not R');
        whmcsExpiry(plusYears($w, 1));
        $res = sync();
        eq(plusYears($w, 1), $res['expirydate'], "W{$offset}: never the unpaid second year");
        eq(plusYears($w, 1) < day(0), !empty($res['expired']));
        eq(plusYears($w, 1), inregistry_GetDomainInformation(params())->values['ExpiryDate']->toDateString());
    }
});

test('renew: a registry date half a year past WHMCS is not a paid year', function () {
    $r = renewSetup('2027-07-02', '2027-01-01');
    eq(['success' => true], renew(1));
    $xp = xp(lastCommand($r, 'renew:domain'));
    eq('2027-07-02', $xp->query('//domain:curExpDate')->item(0)->textContent);
    eq('1', $xp->query('//domain:period')->item(0)->textContent);
    eq('2028-07-02', registryExpiry($r));
});

test('renew: a registry that renews despite an old curExpDate raises a loud Module Log error', function () {
    $r = renewSetup('2027-01-10', '2027-01-10');
    $r->failures['renew:domain'] = ['dropAfter' => true, 'times' => 1, 'code' => 0, 'msg' => ''];
    ok(isset(renew(1)['error']));
    $r->ignoreCurExpDate = true; // RFC 5731 3.2.3 not applied
    renew(1);
    eq('2029-01-10', registryExpiry($r));
    $alarm = logged('RenewDomain-DOUBLE-RENEWAL');
    contains('ERROR', $alarm);
    contains('2029-01-10', $alarm);
    contains('2028-01-10', $alarm);
});

test('renew: the module table is created on first use; when it cannot be, nothing is sent', function () {
    $r = renewSetup('2027-01-10', '2027-01-10');
    \WHMCS\Database\Capsule::$failCreate = new \RuntimeException('CREATE command denied');
    $res = renew(1);
    contains('mod_inregistry', $res['error']);
    eq([], $r->commandsFor('renew:domain'));

    eq(['success' => true], renew(1));
    $columns = [];
    $unique = [];
    foreach (\WHMCS\Database\Capsule::$schemas['mod_inregistry'] as $call) {
        if ($call[0] === 'unique') {
            $unique[] = $call[1][0];
        } elseif (isset($call[1][0]) && is_string($call[1][0])) {
            $columns[] = $call[1][0];
        }
    }
    foreach (['id', 'kind', 'domainid', 'domain', 'cur_exp_date', 'years', 'period', 'whmcs_exp_date', 'target_exp_date', 'state', 'lock_key', 'created_at', 'updated_at'] as $column) {
        ok(in_array($column, $columns, true), "column {$column}");
    }
    eq(['lock_key'], $unique);
    eq(123, (int) moduleRows('renew')[0]['domainid']);
    eq('example.in', moduleRows('renew')[0]['domain']);

    // Created by Sync and by the domain page as well.
    \WHMCS\Database\Capsule::$schemas = [];
    \WHMCS\Database\Capsule::$tables = [];
    sync();
    ok(isset(\WHMCS\Database\Capsule::$schemas['mod_inregistry']), 'sync');
    \WHMCS\Database\Capsule::$schemas = [];
    inregistry_GetDomainInformation(params());
    ok(isset(\WHMCS\Database\Capsule::$schemas['mod_inregistry']), 'domain page');
});

test('renew: autoRenewPeriod with the WHMCS date unknown goes through the record too', function () {
    $r = renewSetup('2027-11-01', '', ['autoRenewPeriod']);
    eq(['success' => true], renew(1));
    eq([], $r->commandsFor('renew:domain'));
    eq([['done', 0, '2027-11-01']], array_map(function ($row) {
        return [$row['state'], (int) $row['years'], $row['target_exp_date']];
    }, moduleRows('renew')));
    eq(['success' => true], renew(3));
    eq('2029-11-01', registryExpiry($r));
});

test('sync: every branch', function () {
    $today = day(0);
    $cases = [
        'R = W' => [plusYears($today, 1), plusYears($today, 1), plusYears($today, 1), null],
        'R = W - 1 day (time zones)' => [day(99), day(100), day(99), null],
        'R = W + 1 day (time zones)' => [day(101), day(100), day(101), null],
        'R < W: registry behind' => [day(100), plusYears(day(100), 1), day(100), 'Sync-registryBehind'],
        'R > W, W in 2 days: console renewal' => [plusYears(day(2), 1), day(2), plusYears(day(2), 1), 'Sync-consoleRenewal'],
        'R > W, W tomorrow: unpaid' => [plusYears(day(1), 1), day(1), day(1), 'Sync-unpaidRenewal'],
        'R > W, W today: unpaid, no rgp:infData needed' => [plusYears($today, 1), $today, $today, 'Sync-unpaidRenewal'],
        'R > W, W past: unpaid' => [plusYears(day(-3), 1), day(-3), day(-3), 'Sync-unpaidRenewal'],
        'R > W by 3 years, W past: unpaid' => [plusYears(day(-3), 3), day(-3), day(-3), 'Sync-unpaidRenewal'],
        'W unknown' => [day(30), '', day(30), null],
        'R past' => [day(-10), day(-10), day(-10), null],
    ];
    foreach ($cases as $name => $case) {
        list($registry, $whmcs, $expected, $logAction) = $case;
        renewSetup($registry, $whmcs);
        $GLOBALS['__modulelog'] = [];
        $res = sync();
        eq(['expirydate' => $expected, $expected < $today ? 'expired' : 'active' => true], ['expirydate' => $res['expirydate'] ?? null] + array_diff_key($res, ['expirydate' => 1]), $name);
        eq($expected, inregistry_GetDomainInformation(params())->values['ExpiryDate']->toDateString(), $name . ': domain page');
        if ($logAction !== null) {
            contains($registry, logged($logAction), $name . ': Module Log names the registry date');
        }
    }

    // W unknown in autoRenewPeriod: the year before the registry date.
    renewSetup(day(300), '', ['autoRenewPeriod']);
    eq(plusYears(day(300), -1), sync()['expirydate']);

    // R > W because of our own renew (done, WHMCS not updated yet): the registry date.
    $r = renewSetup(day(-5), day(-5));
    eq(['success' => true], renew(1));
    eq(['active' => true, 'expirydate' => plusYears(day(-5), 1)], sync());
});

test('sync: transferredAway only on definite evidence', function () {
    // Another sponsor named in domain:info.
    $r = registryWithDomain(['clID' => 'OTHERREG']);
    eq(['transferredAway' => true], sync());
    eq(['example.in'], array_column(array_values(array_filter(moduleRows('away'), function ($row) {
        return $row['state'] === 'flagged';
    })), 'domain'));

    // 2201 "not authorized to access domain object" and the name exists.
    $r = registryWithDomain(['clID' => 'OTHERREG']);
    $r->foreignInfo = '2201';
    eq(['transferredAway' => true], sync());
    ok(count($r->commandsFor('check:domain')) === 1, 'domain:check asked');

    // ... but the name does not exist (deleted, free): an error.
    $r = registryWithDomain();
    $r->failures['info:domain'] = ['code' => 2201, 'msg' => 'Authorization error', 'reason' => 'not authorized to access domain object'];
    unset($r->domains['example.in']);
    ok(isset(sync()['error']));

    // A 2201 for another reason is an error.
    foreach (['Registrar not authorized to access market-1.0 extension', ''] as $reason) {
        $r = registryWithDomain(['clID' => 'OTHERREG']);
        $r->failures['info:domain'] = ['code' => 2201, 'msg' => 'Authorization error', 'reason' => $reason];
        $res = sync();
        ok(isset($res['error']) && !isset($res['transferredAway']), "2201 '{$reason}': " . json_encode($res));
    }

    // The same ID written with spaces or in another case is ours.
    registryWithDomain(['clID' => 'registrar1', 'exDate' => strtotime('2099-03-05 10:00:00 UTC')]);
    eq(['active' => true, 'expirydate' => '2099-03-05'], sync(['clid' => ' REGISTRAR1 ']));
});

test('sync: more than 3 domains transferred away within 24 hours trips a latch until the settings are saved', function () {
    $r = new FakeRegistry();
    $r->addContact('CON1');
    for ($i = 1; $i <= 6; $i++) {
        $r->addDomain("d{$i}.in", ['clID' => 'OTHERREG']);
    }
    fake($r);
    $one = function ($i) {
        return IR\ok_epp_SyncDomain(params(['domainid' => 900 + $i, 'domainname' => "d{$i}.in", 'sld' => "d{$i}"]), "d{$i}.in");
    };
    for ($i = 1; $i <= 3; $i++) {
        eq(['transferredAway' => true], $one($i), "d{$i}");
    }
    eq(['transferredAway' => true], $one(2), 'a domain already counted, latch not tripped');
    $GLOBALS['__modulelog'] = [];
    $res = $one(4);
    contains('check the Client ID setting', $res['error']);
    contains('save the registrar settings', $res['error']);
    contains('check the Client ID setting', logged('Sync-transferredAway-blocked'));

    // Tripped: it stays so, for every domain, also a day later.
    foreach (\WHMCS\Database\Capsule::$tables['mod_inregistry'] as $i => $row) {
        \WHMCS\Database\Capsule::$tables['mod_inregistry'][$i]['created_at'] = gmdate('Y-m-d H:i:s', time() - 3 * 86400);
    }
    ok(isset($one(5)['error']), 'latched after 24 hours');
    ok(isset($one(2)['error']), 'latched for a counted domain too');
    eq(1, count(moduleRows('breaker')));
    eq(3, count(moduleRows('away')), 'three slots, unique keys');

    // Saving the registrar settings (after checking the Client ID) resets it.
    inregistry_config_validate(['clid' => 'REGISTRAR1', 'pw' => 'secret12', 'local_cert' => Certs::path('cert'), 'local_pk' => Certs::path('key'), 'cafile' => '', 'identityprefix' => 'AB12']);
    eq(0, count(moduleRows('breaker')));
    eq(['transferredAway' => true], $one(5));
    eq(['transferredAway' => true], $one(6));
});

test('sync: the breaker trips once even when two requests race for the last slot', function () {
    $r = new FakeRegistry();
    for ($i = 1; $i <= 5; $i++) {
        $r->addDomain("d{$i}.in", ['clID' => 'OTHERREG']);
    }
    fake($r);
    for ($i = 1; $i <= 3; $i++) {
        IR\ok_epp_SyncDomain(params(['domainid' => 900 + $i, 'domainname' => "d{$i}.in"]), "d{$i}.in");
    }
    // Two requests that both found no free slot insert the latch: the UNIQUE key keeps one,
    // the second insert is no error.
    eq(true, IR\ModuleTable::insertOnce([], 'd4.in', ['kind' => 'breaker', 'state' => 'tripped', 'lock_key' => 'breaker']));
    eq(false, IR\ModuleTable::insertOnce([], 'd5.in', ['kind' => 'breaker', 'state' => 'tripped', 'lock_key' => 'breaker']));
    eq(1, count(moduleRows('breaker')));
    contains('check the Client ID setting', IR\ok_epp_SyncDomain(params(['domainid' => 905, 'domainname' => 'd5.in']), 'd5.in')['error']);

    // A slot is claimed by one conditional UPDATE: the second request finds it taken.
    IR\TransfersAway::reset();
    eq(['transferredAway' => true], IR\ok_epp_SyncDomain(params(['domainid' => 901, 'domainname' => 'd1.in']), 'd1.in'));
    $since = gmdate('Y-m-d H:i:s', time() - 86400);
    eq(0, \WHMCS\Database\Capsule::table('mod_inregistry')->where('lock_key', 'away-1')->where('created_at', '<', $since)->update(['domain' => 'd2.in']));
    eq(3, count(moduleRows('away')), 'slot rows are created once');
});

test('renew: a retry the registry refuses with the generic 2400 settles when the target is there', function () {
    $w = day(20);
    $r = renewSetup($w, $w);
    $r->failures['renew:domain'] = ['dropAfter' => true, 'times' => 1, 'code' => 0, 'msg' => ''];
    ok(isset(renew(1)['error']));
    // EPP Technical Operations Guide #20016 / #31096: 2400 for an abnormal request.
    $r->staleCurExpDate = [2400, 'Command failed', 'cannot complete operation'];
    eq(['success' => true], renew(1), 'retry of a carried-out renewal');
    eq('done', moduleRows('renew')[0]['state']);
    eq(plusYears($w, 1), registryExpiry($r));

    // 2400 while the registry is still at curExpDate: kept pending, resent unchanged.
    $r = renewSetup('2027-01-10', '2027-01-10');
    $r->failures['renew:domain'] = ['code' => 2400, 'msg' => 'Command failed', 'times' => 1];
    ok(isset(renew(1)['error']));
    $rows = moduleRows('renew');
    eq('pending', end($rows)['state']);
    eq(['success' => true], renew(1));
    eq('2028-01-10', registryExpiry($r));

    // 2400 with the registry somewhere else: closed.
    $r = renewSetup('2027-01-10', '2027-01-10');
    $r->failures['renew:domain'] = ['drop' => true, 'times' => 1, 'code' => 0, 'msg' => ''];
    renew(1);
    $r->domains['example.in']['exDate'] = strtotime('2030-01-10 10:00:00 UTC');
    $r->staleCurExpDate = [2400, 'Command failed', ''];
    contains('closed', renew(1)['error']);
});

test('renew: the stale-curExpDate answer measured on OT&E (2004, no reason) settles a carried-out retry', function () {
    $r = renewSetup('2027-01-10', '2027-01-10');
    eq([2004, 'Parameter value range error', ''], $r->staleCurExpDate);
    $r->failures['renew:domain'] = ['dropAfter' => true, 'times' => 1, 'code' => 0, 'msg' => ''];
    renew(1);
    eq(['success' => true], renew(1));
    contains('Parameter value range error (EPP 2004)', logged('RenewDomain-alreadyDone'));
});

function indexRows()
{
    return \WHMCS\Database\Capsule::connection()->select('SHOW INDEX FROM `mod_inregistry`');
}

test('table: lengths fit ROW_FORMAT=COMPACT, and the UNIQUE key is added before the other index', function () {
    IR\ModuleTable::ensure();
    $calls = \WHMCS\Database\Capsule::$schemas['mod_inregistry'];
    $lengths = [];
    $order = [];
    foreach ($calls as $call) {
        if ($call[0] === 'string') {
            $lengths[$call[1][0]] = $call[1][1];
        }
        if (in_array($call[0], ['unique', 'index'], true)) {
            $order[] = $call[0];
        }
    }
    // 767-byte key prefix of COMPACT / REDUNDANT rows; utf8mb4 needs 4 bytes a character.
    foreach (['domain', 'kind', 'lock_key'] as $indexed) {
        ok($lengths[$indexed] * 4 <= 767, "{$indexed}({$lengths[$indexed]}) fits 767 bytes");
    }
    eq(['unique', 'index'], $order);
    ok(IR\ModuleTable::hasLockKeyUnique());
});

test('table: an index that fails to be added is an error, not swallowed; without the UNIQUE key transferredAway is refused', function () {
    $r = registryWithDomain(['clID' => 'OTHERREG']);

    // The second index fails (key too long): reported on the call that created the table.
    \WHMCS\Database\Capsule::$failAlter = 'index';
    $res = sync();
    contains('1071 Specified key was too long', $res['error']);
    contains('mod_inregistry', $res['error']);
    ok(IR\ModuleTable::hasLockKeyUnique(), 'the UNIQUE key came first and exists');
    eq(['transferredAway' => true], sync(), 'the breaker works');

    // The UNIQUE key itself fails: transferredAway refused, loudly, with the fix.
    \WHMCS\Database\Capsule::$schemas = [];
    \WHMCS\Database\Capsule::$tables = [];
    \WHMCS\Database\Capsule::$failAlter = 'unique';
    ok(isset(sync()['error']));
    ok(!IR\ModuleTable::hasLockKeyUnique());
    $GLOBALS['__modulelog'] = [];
    $res = sync();
    ok(!isset($res['transferredAway']));
    contains('has no UNIQUE key on lock_key', $res['error']);
    $log = logged('Sync-transferredAway-noUniqueKey');
    contains('ERROR', $log);
    contains('ADD UNIQUE', $log);
    eq([], moduleRows('away'), 'no slot written without the key');

    // Renewals do not need that key.
    $r = renewSetup('2027-01-10', '2027-01-10');
    eq(['success' => true], renew(1));

    // The reviewer's probe: indexes gone after create, six transferred-away domains: none marked.
    $r = new FakeRegistry();
    for ($i = 1; $i <= 6; $i++) {
        $r->addDomain("d{$i}.in", ['clID' => 'OTHERREG']);
    }
    fake($r);
    \WHMCS\Database\Capsule::$schemas = [];
    IR\ModuleTable::ensure();
    \WHMCS\Database\Capsule::$schemas['mod_inregistry'] = array_values(array_filter(\WHMCS\Database\Capsule::$schemas['mod_inregistry'], function ($c) {
        return $c[0] !== 'unique' && $c[0] !== 'index';
    }));
    $marked = 0;
    for ($i = 1; $i <= 6; $i++) {
        $res = IR\ok_epp_SyncDomain(params(['domainid' => 900 + $i, 'domainname' => "d{$i}.in", 'sld' => "d{$i}"]), "d{$i}.in");
        $marked += !empty($res['transferredAway']) ? 1 : 0;
    }
    eq(0, $marked);
});

test('table: "already exists" from a parallel request is the only create error ignored', function () {
    \WHMCS\Database\Capsule::$beforeCreate = function () {
        \WHMCS\Database\Capsule::$schemas['mod_inregistry'] = [['increments', ['id']], ['unique', ['lock_key']]];
        \WHMCS\Database\Capsule::$tables['mod_inregistry'] = [];
    };
    // hasTable() said no, then create() met the table made in between.
    $orig = \WHMCS\Database\Capsule::$schemas;
    IR\ModuleTable::ensure();
    ok(IR\ModuleTable::hasLockKeyUnique());

    \WHMCS\Database\Capsule::$schemas = [];
    \WHMCS\Database\Capsule::$failCreate = new \RuntimeException('SQLSTATE[HY000]: General error: 1709 Index column size too large. The maximum column size is 767 bytes.');
    throws(function () {
        IR\ModuleTable::ensure();
    }, \AllsWeb\InRegistry\EppException::class, '1709 Index column size too large');
});

test('ot&e: Sync and TransferSync read domain:info without an auth code, so a returned code proves sponsorship', function () {
    // Another registrar's domain: info without an auth code answers 1000 with its clID and no code.
    $r = registryWithDomain(['clID' => 'OTHERREG', 'authInfo' => 'Their-Code-1']);
    eq(['transferredAway' => true], sync());
    foreach ($r->commandsFor('info:domain') as $c) {
        eq(0, xp($c['xml'])->query('//domain:authInfo')->length, 'Sync sent no auth code');
    }
    // A wrong code would be 2202, the right one returns the code even to a non-sponsor.
    $c = client($r);
    throws(function () use ($c) {
        $c->domainInfo('example.in', 'wrong-code-x');
    }, \AllsWeb\InRegistry\EppException::class, '(EPP 2202)');
    eq('Their-Code-1', $c->domainInfo('example.in', 'Their-Code-1')['domain']['authInfo']);
    $c->logout();

    // TransferSync's fallback info carries no auth code either (the transfer query failed).
    $r = registryWithDomain(['clID' => 'OTHERREG']);
    $r->failures['transfer:domain'] = ['code' => 2301, 'msg' => 'Object not pending transfer'];
    IR\ok_epp_TransferDomainSync(params(['transfersecret' => 'Their-Code-1']), 'example.in');
    foreach ($r->commandsFor('info:domain') as $c) {
        eq(0, xp($c['xml'])->query('//domain:authInfo')->length, 'TransferSync sent no auth code');
    }
});

test('ot&e: dates with milliseconds, and a new domain without nameservers (ok, inactive, addPeriod)', function () {
    FakeRegistry::$millis = '.269';
    $r = registryWithDomain(['exDate' => strtotime('2027-12-12 07:40:04 UTC'), 'ns' => [], 'status' => ['ok', 'inactive'], 'rgp' => ['addPeriod']]);
    whmcsExpiry('2027-12-12');
    contains('2027-12-12T07:40:04.269Z', implode("\n", array_column($GLOBALS['__modulelog'], 'response')) . IR\ok_epp_GetDomainInformation(params(), 'example.in')['exDate']);
    eq(['active' => true, 'expirydate' => '2027-12-12'], sync());
    $d = inregistry_GetDomainInformation(params());
    eq('InActive', $d->values['RegistrationStatus']);
    eq('2027-12-12', $d->values['ExpiryDate']->toDateString());
    eq(['success' => true], renew(1));
    eq('2027-12-12', xp(lastCommand($r, 'renew:domain'))->query('//domain:curExpDate')->item(0)->textContent);
    eq('2028-12-12', registryExpiry($r));
    // Just before midnight UTC stays on its UTC date.
    $r->domains['example.in']['exDate'] = strtotime('2028-12-12 23:59:59 UTC');
    FakeRegistry::$millis = '.999';
    whmcsExpiry('2028-12-12');
    eq('2028-12-12', sync()['expirydate']);
});
