<?php

/**
 * OT&E live suite of the WHMCS module (opt-in; never in CI, never production).
 * Runs the module's WHMCS functions against two OT&E registrar accounts.
 * Settings come from NIXI_OTE_* environment variables: see the README,
 * "OT&E live suite". Exit code: 0 passed, 1 a step failed, 2 refused.
 *
 *   php tests/ote/run.php
 */

if (PHP_VERSION_ID < 70400 || !extension_loaded('openssl') || !extension_loaded('dom')) {
    fwrite(STDERR, "PHP 7.4 or later with the openssl and dom extensions is needed.\n");
    exit(2);
}
error_reporting(E_ALL);
require __DIR__ . '/harness.php';
exit(\AllsWeb\InRegistry\Ote\main(getenv()));
