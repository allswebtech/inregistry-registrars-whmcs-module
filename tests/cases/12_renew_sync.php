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

test('renew: early renewal, answer lost, a Sync, then the retry: one renew at the registry', function () {
    $w = day(20);
    $r = renewSetup($w, $w);
    $r->failures['renew:domain'] = ['dropAfter' => true, 'times' => 1, 'code' => 0, 'msg' => ''];
    ok(isset(renew(1)['error']), 'WHMCS sees a failure');
    eq(plusYears($w, 1), registryExpiry($r), 'the renew was carried out');
    $rows = moduleRows('renew');
    eq(1, count($rows));
    eq(['pending', $w, 1, plusYears($w, 1)], [$rows[0]['state'], $rows[0]['cur_exp_date'], (int) $rows[0]['years'], $rows[0]['target_exp_date']]);

    // The daily Sync finds the registry a year ahead: our renew, so the registry date.
    eq(['active' => true, 'expirydate' => plusYears($w, 1)], sync());
    whmcsExpiry(plusYears($w, 1)); // WHMCS stores it

    // The admin retries: same curExpDate, the registry refuses it, the target is there: success.
    eq(['success' => true], renew(1));
    eq(plusYears($w, 1), registryExpiry($r), 'still one year');
    eq(2, count($r->commandsFor('renew:domain')));
    $xml = $r->commandsFor('renew:domain');
    eq($w, xp($xml[1]['xml'])->query('//domain:curExpDate')->item(0)->textContent, 'retry reused curExpDate');
    eq('done', moduleRows('renew')[0]['state']);
    contains(plusYears($w, 1), logged('RenewDomain-alreadyDone'));

    // WHMCS added a year on that success; the next Sync puts it back to the registry date.
    whmcsExpiry(plusYears($w, 2));
    eq(['active' => true, 'expirydate' => plusYears($w, 1)], sync());
    contains('later than the registry expiry', logged('Sync-registryBehind'));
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

test('renew: a renew that never reached the registry is sent again with the same curExpDate', function () {
    $r = renewSetup('2027-01-10', '2027-01-10');
    $r->failures['renew:domain'] = ['drop' => true, 'times' => 1, 'code' => 0, 'msg' => ''];
    ok(isset(renew(2)['error']));
    eq('2027-01-10', registryExpiry($r));
    eq(['success' => true], renew(1), 'the retry keeps the recorded 2 years');
    eq('2029-01-10', registryExpiry($r));
    foreach ($r->commandsFor('renew:domain') as $c) {
        eq('2027-01-10', xp($c['xml'])->query('//domain:curExpDate')->item(0)->textContent);
        eq('2', xp($c['xml'])->query('//domain:period')->item(0)->textContent);
    }
});

test('renew: two legitimate consecutive renewals are both carried out', function () {
    $r = renewSetup('2027-01-10', '2027-01-10');
    eq(['success' => true], renew(1));
    whmcsExpiry('2028-01-10');
    eq(['success' => true], renew(1));
    eq('2029-01-10', registryExpiry($r));
    eq(['done', 'done'], array_column(moduleRows('renew'), 'state'));
    eq(['2027-01-10', '2028-01-10'], array_column(moduleRows('renew'), 'cur_exp_date'));
});

test('renew: late payment after the grace sends nothing for the year the registry already renewed', function () {
    $w = day(-50);
    $r = renewSetup(plusYears($w, 1), $w);
    eq(['expired' => true, 'expirydate' => $w], sync());
    eq(['success' => true], renew(1));
    eq([], $r->commandsFor('renew:domain'));
    contains(plusYears($w, 1), logged('RenewDomain-alreadyRenewed'));
    whmcsExpiry(plusYears($w, 1));
    eq(['active' => true, 'expirydate' => plusYears($w, 1)], sync());

    // Paying 2 years renews the one the registry does not have.
    $r = renewSetup(plusYears($w, 1), $w);
    eq(['success' => true], renew(2));
    eq(plusYears($w, 2), registryExpiry($r));
});

test('renew: a registry date half a year past WHMCS is not a paid year', function () {
    $r = renewSetup('2027-07-02', '2027-01-01');
    eq(['success' => true], renew(1));
    $xp = xp(lastCommand($r, 'renew:domain'));
    eq('2027-07-02', $xp->query('//domain:curExpDate')->item(0)->textContent);
    eq('1', $xp->query('//domain:period')->item(0)->textContent);
    eq('2028-07-02', registryExpiry($r));
});

test('renew: a refusal with the registry unchanged keeps the attempt; a registry date that moved closes it', function () {
    $r = renewSetup('2027-01-10', '2027-01-10');
    $r->failures['renew:domain'] = ['code' => 2105, 'msg' => 'Object is not eligible for renewal', 'times' => 1];
    eq(['error' => 'Object is not eligible for renewal (EPP 2105)'], renew(1));
    eq('pending', moduleRows('renew')[0]['state']);
    eq(['success' => true], renew(1));
    eq('2028-01-10', registryExpiry($r));

    // A pending attempt from 2027-01-10 while the registry has moved to 2030-01-10.
    $r = renewSetup('2027-01-10', '2027-01-10');
    $r->failures['renew:domain'] = ['drop' => true, 'times' => 1, 'code' => 0, 'msg' => ''];
    renew(1);
    $r->domains['example.in']['exDate'] = strtotime('2030-01-10 10:00:00 UTC');
    $res = renew(1);
    contains('Parameter value policy error', $res['error']);
    contains('closed', $res['error']);
    $last = moduleRows('renew');
    eq('closed', end($last)['state']);
    whmcsExpiry('2030-01-10');
    eq(['success' => true], renew(1), 'the next attempt starts from the registry date');
    eq('2031-01-10', registryExpiry($r));
});

test('renew: the module table is created on first use; when it cannot be, nothing is sent', function () {
    $r = renewSetup('2027-01-10', '2027-01-10');
    \WHMCS\Database\Capsule::$failCreate = new \RuntimeException('CREATE command denied');
    $res = renew(1);
    contains('mod_inregistry', $res['error']);
    eq([], $r->commandsFor('renew:domain'));

    eq(['success' => true], renew(1));
    $columns = [];
    foreach (\WHMCS\Database\Capsule::$schemas['mod_inregistry'] as $call) {
        if (isset($call[1][0]) && is_string($call[1][0])) {
            $columns[] = $call[1][0];
        }
    }
    foreach (['id', 'kind', 'domainid', 'domain', 'cur_exp_date', 'years', 'target_exp_date', 'state', 'created_at', 'updated_at'] as $column) {
        ok(in_array($column, $columns, true), "column {$column}");
    }
    eq(123, (int) moduleRows('renew')[0]['domainid']);
    eq('example.in', moduleRows('renew')[0]['domain']);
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
    eq(['example.in'], array_column(moduleRows('away'), 'domain'));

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

test('sync: more than 3 domains transferred away within 24 hours stops the flagging', function () {
    $r = new FakeRegistry();
    $r->addContact('CON1');
    for ($i = 1; $i <= 5; $i++) {
        $r->addDomain("d{$i}.in", ['clID' => 'OTHERREG']);
    }
    fake($r);
    $one = function ($i) {
        return IR\ok_epp_SyncDomain(params(['domainid' => 900 + $i, 'domainname' => "d{$i}.in", 'sld' => "d{$i}"]), "d{$i}.in");
    };
    for ($i = 1; $i <= 3; $i++) {
        eq(['transferredAway' => true], $one($i), "d{$i}");
    }
    $GLOBALS['__modulelog'] = [];
    $res = $one(4);
    contains('check the Client ID setting', $res['error']);
    ok(!isset($res['transferredAway']));
    contains('check the Client ID setting', logged('Sync-transferredAway-blocked'));
    eq(['transferredAway' => true], $one(2), 'a domain already counted is still reported');
    eq(3, count(moduleRows('away')));

    // A day later the window has moved on.
    foreach (\WHMCS\Database\Capsule::$tables['mod_inregistry'] as $i => $row) {
        \WHMCS\Database\Capsule::$tables['mod_inregistry'][$i]['created_at'] = gmdate('Y-m-d H:i:s', time() - 86401);
    }
    eq(['transferredAway' => true], $one(4));
});
