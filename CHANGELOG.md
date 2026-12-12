# Changelog

All notable changes to this project are listed here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [2.1.0] - 2026-12-12

### Security

- The registry's TLS certificate is now always verified. With *Registry CA Certificate*
  empty, the module uses the CA it ships with: `lib/registry-ca-production.pem`
  (*TRS Production Server Root CA 2026*) or `lib/registry-ca-ote.pem` (*TRS OT&E Server
  Root CA 2026*), both valid to 4 March 2031. Without a CA the module does not connect,
  so the EPP password never goes to an unverified server.
- A configured CA file that PHP could not read switched verification off without a word.
  It now stops the connection with a clear message.
- Saving the settings refuses a certificate or key path inside the WHMCS folder or the web
  server's document root (symbolic links included), because such a file may be
  downloadable over HTTP. The message gives the commands to move it and the new path.
- PHP added the CA folder of `openssl.capath` in php.ini to the trusted CAs even with a CA
  file set, so a server any of those CAs vouched for got the EPP password. The module now
  also gives TLS an empty folder of its own (`lib/capath`), so only the registry CA it ships
  with, or the file you set, is trusted. Tested with a rogue server on PHP 7.4 to 8.6.
- An auth code the registry echoed inside `<value><domain:authInfo><domain:pw>` reached
  the error shown to admins and clients and WHMCS's failed-actions log. Every password
  and auth code of a command is now masked in error text, in all its written forms.
- With `zend.exception_ignore_args=0` (common, and PHP before 8.2 has no
  `#[\SensitiveParameter]`), an exception the module threw to WHMCS (Save Changes, the
  domain page) carried every function's arguments in its trace, the EPP password, the pass
  phrase and auth codes among them, and WHMCS writes such traces to its logs. Those
  exceptions now leave the module without call arguments and with secrets masked.
- Connection errors name the CA path and the certificate's CN and expiry. Outside the
  admin area and the cron they now read "The domain registry cannot be reached right
  now"; the full text goes to the Module Log, which had no entry for a failed connection.

### Fixed

- **A renew retried after a lost answer renewed again.** The registry ended a year ahead
  of WHMCS and the registrar paid twice. Every renewal is now recorded in the new table
  `mod_inregistry` before it is sent. A retry of the same renewal (same years, same WHMCS
  expiry date) sends the same command with the same `curExpDate`, which the registry
  refuses once the first attempt was carried out (RFC 5731 §3.2.3). Any other renewal
  settles the old record against the registry first and never sends its years. Years
  the registry already has exactly past WHMCS's date are not renewed again; the record's
  target is WHMCS's date plus the years paid, so an unpaid year never shows as paid. A
  renew that ends past its expected date writes an `ERROR: possible double renewal` line
  to the Module Log.
- **An unpaid auto-renewal showed as paid.** The registry renews .IN domains itself and
  bills the registrar; after the 45-day grace period the sync reported the registry's new
  date, so WHMCS showed the domain active for a year nobody paid. The sync now compares
  the registry date with WHMCS's date (one day either way, no other slack) and the
  module's renewal records; a later registry date that no renewal of the module explains
  and that WHMCS has not reached yet is reported as WHMCS's date. See the README table.
- **Domains transferred to another registrar stayed active** and kept being invoiced.
  The sync now reports `transferredAway` when `domain:info` names another sponsor without
  returning the auth code, or refuses with 2201 *not authorized to access domain object*
  for a name `domain:check` reports as existing. Any other error, any other 2201
  included, stays an error. A 4th domain within 24 hours trips a breaker that stops all
  such reports until the registrar settings are saved again, with a request to check the
  *Client ID* setting.
- Certificate problems were reported only as a failed TLS handshake. Saving the settings,
  and every failed connection, now name the problem: an expired or not yet valid client
  certificate, a key that belongs to another certificate, a CA certificate placed before
  your certificate, a CSR or key instead of a certificate, an encrypted key without or
  with a wrong pass phrase, a CA file without a valid certificate. Certificate files with
  the full chain, including expired CA certificates after yours, are accepted.
- Contact data with characters outside ASCII failed with the registry's bare
  "Parameter value syntax error (2005)" after the registration had started. It is now
  refused before anything is sent, naming the field and the character.
- *Register Nameserver* reported success for a nameserver that already existed with
  another IP address, without changing it. It now names the current address and points
  to *Modify Nameserver*.
- A login refused because the password is longer than 16 characters now says why: the
  production registry does not offer the Login Security extension.
- Saving the settings with a relative path (1.x defaulted to `csr-signed.pem`) now says
  so; PHP resolved such a path differently in the admin area and in the cron.

### Added

- The table `mod_inregistry`, the only one the module adds to the WHMCS database,
  created the first time the module renews or syncs a domain or shows a domain page:
  renewal records, transferred-away slots and the breaker's latch.

### Changed

- **One-time change of some expiry dates.** Dates are the registry's UTC date. 1.x
  converted them to the server's time zone: on a server set to India time, a registry
  expiry of `2027-03-04T18:30:00Z` or later in the day showed as 2027-03-05 and now shows
  as 2027-03-04. The first sync after the upgrade moves such dates back by one day.
- README: renewals, the domain sync table, the module's table, *Domain Sync Notify Only*
  for the first sync, the other names of the registry, related libraries, the upgrade steps from 1.x, what behaves differently, and the rollback; the
  registry's IP access lists; the certificate formats the registrar console offers.

## [2.0.0] - 2026-11-14

Version 2 makes the module work on the registry platform NIXI has used since 28 May 2025
(Tucows Registry Services, `epp.nixiregistry.in`). Version 1.x had only been pointed at
the new host name and still sent requests that only the previous platform understood.

The EPP commands are validated against the official IETF XML schemas and the WHMCS
functions are tested against a scripted registry on PHP 7.4 to 8.4. Run your own cycle in
OT&E mode before you use it in production.

### Fixed

- **Domain registration failed with "Command syntax error"**
  ([#3](https://github.com/allswebtech/inregistry-registrars-whmcs-module/issues/3)).
  The availability check used an extension of the previous registry platform
  (`urn:ar:params:xml:ns:exAvail-1.0`). It now uses the standard EPP domain check.
- Values that contain `$` or `\` followed by a digit (common in passwords) were altered
  before they were sent to the registry.
- Registry answers longer than about 8 KB were cut off while reading.
- An error answer with more than one result was treated as success.
- Domains with exactly one nameserver, or with fewer than three contacts, could not be
  read (PHP error on PHP 8).
- A registration was reported as failed when the domain had been created but the transfer
  lock or the logout afterwards failed.
- Saving nameservers failed when a nameserver did not exist at the registry yet, or when
  only the letter case differed.
- Saving contact details sent the phone number without the `+CC.NUMBER` separator, which
  the registry rejects.
- A completed transfer was never marked complete by the sync cron, because the follow-up
  contact update needed client details that WHMCS does not pass to the cron.
- The domain page showed invalid data instead of an error when the registry could not be
  reached.
- Contact IDs could become longer than the 16 characters EPP allows.
- Contact data with `&` was encoded twice (the module declared an invalid module API
  version).
- Error messages no longer end in a dangling `:` and now include the EPP result code.
- A nameserver under the domain itself that is not registered yet is refused with a clear
  message before anything is created at the registry.

### Changed

- The login now declares only the extensions the registry advertises in its greeting.
- Renewals, the domain sync and the domain page understand the registry's 45-day
  auto-renew grace period, so a late renewal is not charged twice (see the README).
- The connection uses TLS 1.2 or 1.3, whichever the registry offers.
- "Get EPP Code" sets and returns a new auth code when the registry does not return the
  stored one.
- The registrar lock is only changed when its state really changes.
- The fixed list of TLDs no longer blocks registrations. The registry decides which zones
  you may register.
- All library code is in the PHP namespace `AllsWeb\InRegistry`, so it cannot collide
  with another EPP module in the same WHMCS installation.
- Auth codes and contact IDs are generated with a cryptographically secure random source.

### Added

- Optional verification of the registry's TLS certificate (setting
  *Registry CA Certificate*).
- EPP Login Security extension (RFC 8807) for passwords longer than 16 characters.
- A test suite and a GitHub Actions workflow for PHP 7.4 to 8.4.

### Removed

- File logging into `modules/registrars/inregistry/logs`. In debug mode that folder
  received EPP passwords and auth codes and could be reached from the web. Requests are
  logged in the WHMCS Module Log only, with secrets masked. **Delete the old `logs`
  folder when you upgrade.**
- The module no longer changes PHP's `error_log`, `error_reporting` and `display_errors`
  settings for the whole WHMCS request.
- Client methods for extensions of the previous registry platform (price check, claims
  check, extended availability check).

### Security

- The login password and all auth codes are masked in the WHMCS Module Log, in requests
  and in responses.

## [1.1.0] - 2025-12-12

Not published as a tagged release; this is the state of the `main` branch at commit
`ef48d57`.

- Changed the EPP host names to `epp.nixiregistry.in` and `epp.ote.nixiregistry.in`.
- Removed duplicated code.

## [1.0.2] - 2023-04-28

- Improved the transfer sync.
- Reworked reading of domain information and disabled the ID-protection toggle, which the
  registry does not support.
- Fixed cancelling a pending transfer.

## [1.0.1] - 2023-04-08

- First release.

[2.1.0]: https://github.com/allswebtech/inregistry-registrars-whmcs-module/releases
[2.0.0]: https://github.com/allswebtech/inregistry-registrars-whmcs-module/releases
[1.0.2]: https://github.com/allswebtech/inregistry-registrars-whmcs-module/releases/tag/v1.0.2
[1.0.1]: https://github.com/allswebtech/inregistry-registrars-whmcs-module/releases/tag/v1.0.1
