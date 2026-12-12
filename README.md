# .IN Registry (NIXI) WHMCS Registrar Module — EPP

[![CI](https://github.com/allswebtech/inregistry-registrars-whmcs-module/actions/workflows/ci.yml/badge.svg)](https://github.com/allswebtech/inregistry-registrars-whmcs-module/actions/workflows/ci.yml)
[![Latest release](https://img.shields.io/github/v/release/allswebtech/inregistry-registrars-whmcs-module?include_prereleases&sort=semver)](https://github.com/allswebtech/inregistry-registrars-whmcs-module/releases)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
![PHP 7.4 – 8.4](https://img.shields.io/badge/PHP-7.4%20–%208.4-777bb4.svg)

A free, open-source **WHMCS registrar module for `.in` domains**. It connects WHMCS
directly to the **.IN Registry (NIXI)** over **EPP**, so an accredited .IN registrar can
register, transfer, renew and manage `.in`, `.co.in`, `.net.in`, `.org.in` and the other
.IN zones from WHMCS, without a reseller in between.

It speaks plain IETF-standard EPP (RFC 5730 – 5734, RFC 3915, RFC 5910, RFC 8807) to the
registry platform that NIXI has used since 28 May 2025 (`epp.nixiregistry.in`, operated
by Tucows Registry Services).

**Also known as:** NIXI EPP · .IN Registry / inregistry EPP · Tucows Registry / TRS
(`tucowsregistry`) EPP for `.in`.

> **Unofficial module.** This project is made by [AllsWeb](https://www.allsweb.com) and
> is not affiliated with, or endorsed by, NIXI, the .IN Registry, Tucows or WHMCS. You
> need your own .IN registrar accreditation and EPP credentials to use it.

## Contents

- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Registry connection details](#registry-connection-details)
- [How the module behaves](#how-the-module-behaves)
- [Troubleshooting](#troubleshooting)
- [Upgrading from 1.x](#upgrading-from-1x)
- [FAQ](#faq)
- [Related](#related)
- [Development and tests](#development-and-tests)
- [Security](#security)
- [License](#license)

## Features

| In WHMCS | What the module does at the registry |
|---|---|
| Register a domain | Checks availability, creates the contact, creates missing nameserver host objects, creates the domain, then sets the transfer lock |
| Transfer a domain in | Sends the transfer request with the EPP/auth code; a custom admin button cancels a pending transfer |
| Renew a domain | Renews for the period chosen in WHMCS; understands the registry's auto-renew grace period (see below) |
| Nameservers | Reads and saves nameservers; creates host objects that do not exist yet |
| Registrar lock | Reads and toggles `clientTransferProhibited` |
| Contact details | Reads and updates registrant, admin, tech and billing contacts |
| EPP code | Shows the transfer auth code; an admin button generates a new one |
| Private nameservers | Registers, modifies and deletes child nameservers (glue records) |
| Delete | Sends a domain delete request |
| Domain sync and transfer sync | Keeps expiry dates and transfer status in WHMCS up to date from the cron |
| Domain information | Live status, nameservers, lock and expiry on the WHMCS domain page |

Under the hood:

- Extensions are negotiated from the server greeting, so the module only uses what the
  registry advertises.
- Passwords longer than 16 characters are sent with the EPP Login Security extension
  (RFC 8807) when the registry offers it. The production registry does not offer it
  (December 2026), so keep the EPP password at 6 to 16 characters.
- The registry's TLS certificate is always verified, against the registry CA that ships
  with the module for production and for OT&E, or against your own CA file. Without a CA
  the module does not connect, so the password never goes to an unverified server.
- The certificate, key and CA files are checked when you save the settings, and an
  expired certificate, a key that does not match, a wrong pass phrase or a file inside
  the web root is named in plain words.
- Every request and response goes to the WHMCS **Module Log**, with the login password
  and all domain and contact auth codes masked. Nothing is written to web-reachable files.
- No Composer packages and no ionCube: plain PHP that you can read.

## Requirements

- **WHMCS 8.0 or later** (the module uses module API version 1.1).
- **PHP 7.4 to 8.4** with the `openssl`, `dom` and `xml` extensions. The test suite runs
  on every one of those PHP versions.
- **.IN registrar accreditation** from NIXI, with:
  - your EPP **client ID** and **password**,
  - the **client certificate** issued to you by the registry and its **private key**
    (PEM files),
  - your registrar **contact ID prefix**, if the registry gave you one.
- Outbound **TCP port 700** from the WHMCS server to the registry.

## Installation

1. Download the latest release ZIP from the
   [releases page](https://github.com/allswebtech/inregistry-registrars-whmcs-module/releases)
   (or clone this repository).
2. Copy the `modules/registrars/inregistry` folder into your WHMCS installation, so that
   this file exists:

   ```text
   <whmcs>/modules/registrars/inregistry/inregistry.php
   ```

3. Put your certificate and private key on the server, **outside the web root**, and make
   them readable only by the user PHP runs as:

   ```bash
   mkdir -p /home/whmcs/epp-certs
   cp registrar-cert.pem registrar-key.pem /home/whmcs/epp-certs/
   chmod 700 /home/whmcs/epp-certs
   chmod 600 /home/whmcs/epp-certs/*.pem
   ```

   Never put them in the WHMCS folder, in `public_html` or anywhere else the web server
   serves: anyone who can download the key can act as your registrar account. The module
   refuses to save such a path.

4. In WHMCS go to **Configuration → System Settings → Domain Registrars**, find
   **IN Registry** and click **Activate**.
5. Fill in the settings described below and click **Save Changes**. WHMCS tests the
   connection and login when you save.
6. Go to **Configuration → System Settings → Domain Pricing**, add the TLDs you sell
   (`.in`, `.co.in`, …) and choose **IN Registry** in the *Auto Registration* column.

Start with **OT&E (Test) Mode** switched on and run a full register, update, renew and
transfer cycle against the registry's test system before you go live.

## Configuration

| Setting | What to enter |
|---|---|
| **Signed Certificate** | Absolute path to the client certificate (PEM) the registry issued to you, for example `/home/whmcs/epp-certs/registrar-cert.pem`. Any of the registrar console's downloads works: the certificate alone, the certificate with the client CA, or the full chain. Your certificate must be the first one in the file |
| **Private Key** | Absolute path to the private key (PEM) that belongs to the certificate. Leave empty if the key is in the same file as the certificate |
| **Pass Phrase** | Pass phrase of the private key, if it has one. Leave empty for an unencrypted key |
| **Registry CA Certificate** (optional) | Absolute path to the registry's server CA certificate or CA chain (PEM). Leave empty: the module then verifies the registry against the CA it ships with (*TRS Production Server Root CA 2026* or *TRS OT&E Server Root CA 2026*, both valid to 4 March 2031). A chain file that also holds expired CA certificates is fine |
| **Client ID** | Your EPP login (registrar ID) |
| **Password** | Your EPP password |
| **Identity Prefix** | Up to 4 letters or digits. The module puts it at the start of every contact ID and transaction ID it creates |
| **OT&E (Test) Mode** | Tick to connect to the test system `epp.ote.nixiregistry.in` instead of production |

OT&E and production have separate credentials and certificates.

## Registry connection details

| | Production | OT&E (test) |
|---|---|---|
| EPP server (TCP 700) | `epp.nixiregistry.in` | `epp.ote.nixiregistry.in` |
| Registrar console | <https://console.nixiregistry.in> | <https://console.ote.nixiregistry.in> |
| WHOIS (web) | <https://whois.nixiregistry.in/> | <https://whois.ote.nixiregistry.in/> |
| WHOIS (TCP 43) | `whois.nixiregistry.in` | |
| RDAP | `rdap.nixiregistry.in` | |

- Registry status page: <https://www.tucowsregistrystatus.com/>
- Registry support for registrars:
  [Tucows Registry knowledge base, NIXI section](https://support.tucowsregistry.com/support/solutions/201000106008)
- The registry authenticates you by client certificate and password, and its EPP
  Technical Operations Guide also lists IP address access lists: make sure the WHMCS
  server's outbound IP address is allowed for your registrar account.

## How the module behaves

### Registration

The module creates **one contact** from the WHMCS client's details and uses it as
registrant, admin, tech and billing contact. Nameservers that are not yet known to the
registry are created as host objects first. After the domain is created the module adds
`clientTransferProhibited` (the registrar lock).

If the lock cannot be set, the registration is still reported as successful, because the
domain exists and has been billed; the failure is written to the Module Log.

A nameserver under the domain itself (for example `ns1.example.in` for `example.in`)
needs an IP address at the registry. Register the domain with other nameservers first,
create the nameserver under **Private Nameservers**, then switch to it.

### Auto-renew grace period

The registry **renews a domain automatically on its expiry date** and adds one year. The
domain then stays in a 45-day *auto-renew grace period*. The registry charges the renewal
when those 45 days end, or earlier if you send a renew or a transfer. Deleting the domain
inside the 45 days costs nothing.

So the registry's expiry date says nothing about what your customer paid. The module
compares it with the expiry date stored in WHMCS (*W*), one day either way (1.x stored
dates in the server's time zone), and never moves a domain past what WHMCS has billed.

WHMCS does not delete unpaid domains at the registry. **Delete domains your customer did
not renew within the 45 days**, otherwise the registry charges you for the year.

### Renewals

Every renewal is recorded in the module's table `mod_inregistry` before the renew
command is sent. The record holds the registry expiry it starts from (`curExpDate`), the
years sent, the years WHMCS asked for, WHMCS's expiry date *W* at that moment, and the
target: *W* plus the years asked for, the date WHMCS will show.

- **A retry of the same renewal is safe.** When the registry's answer is lost (time-out,
  dropped connection) the record stays *pending*; so it does after a generic 2400 or
  2500–2502 while the registry date has not moved. A new call for the
  same renewal, with the same years and the same *W*, sends the same command again with
  the same `curExpDate`. RFC 5731 §3.2.3 defines `curExpDate` for exactly this: it is the
  date the current validity period ends, so that repeated renew commands do not lead to
  several unanticipated renewals, and a server refuses a renew whose `curExpDate` is not
  the current expiry. So the registry carries it out only if the first attempt did not.
  If the first one did, the registry refuses the retry: on OT&E with 2004 *Parameter
  value range error* and the domain unchanged (measured in December 2026), possibly with
  the generic 2400. On either answer the module reads the registry date, finds the date
  the renewal leads to, marks the record *done* and answers success.
- **Any other renewal starts fresh.** A call with other years or another *W* first
  settles a pending record against the registry: *done* if its renew was carried out,
  *abandoned* if the registry did not move, *closed* otherwise. A definite refusal (any
  other 2xxx answer) at an unchanged registry date marks the record *failed*. No call
  ever sends the years of another call.
- **Years the registry already has are not renewed again.** When the registry date is
  exactly one or more years past *W* (its own auto-renewal, a renewal in the registrar
  console), those years are the ones being paid: a 1-year renewal sends no command, a
  2-year renewal renews one year. A gap that is not whole years is no renewed year. The
  record's target is still *W* plus the years paid, never the registry date.
- With *W* unknown, a domain in the auto-renew grace period counts the auto-renewed year
  as the first renewed year.
- If a renew ends past the date it should reach (a registry that did not refuse an old
  `curExpDate`), the Module Log gets an `ERROR: possible double renewal` line (action
  `RenewDomain-DOUBLE-RENEWAL`).

**After a failed renewal in WHMCS,** retry it before the next domain sync, or close the
queue item if the sync has already shown the new expiry date: the sync cron marks a
pending record done once the registry shows its renew was carried out, and after that a
renewal is a new one. Opening the domain page changes nothing.

The Module Log says why for each of these.

### Domain sync

What the sync cron (and the domain page) reports to WHMCS, with the registry date *R*
(UTC) and *W*, dates compared one day either way:

| Registry answer | Reported to WHMCS |
|---|---|
| `domain:info` names another registrar as sponsor (`clID`, letter case and spaces ignored) and returns no auth code | `transferredAway`: WHMCS marks the domain *Transferred Away* and stops invoicing it |
| `domain:info` refused with 2201 *not authorized to access domain object*, and `domain:check` says the name exists | `transferredAway` |
| Any other 2201, and any other error (time-outs, 2303, 2400, a refused login, …) | an error; nothing changes in WHMCS |
| *R* = *W* | *R* |
| *R* < *W* | *R*. The Module Log warns that WHMCS counted more than the registry has |
| *R* > *W* and a *done* renewal in `mod_inregistry` has *R* as its target | *R* (this module's renew) |
| *R* > *W* and a *done* renewal has *W* as its target | *W*: WHMCS shows what was paid, the registry's further years were not paid here. Logged |
| *R* > *W*, no such renewal, *W* more than one day ahead | *R* (renewed in the registrar console). Logged |
| *R* > *W*, no such renewal, *W* today, tomorrow or past | *W*, expired once *W* has passed. The registry renewed the domain itself and the customer has not paid. The Module Log names *R* |
| *W* unknown | *R*, or *R* minus one year in the auto-renew grace period |

Expired means the reported date is before today (UTC). Before these rules, the sync cron
marks *pending* renewals *done* whose renew the registry date shows carried out; the
domain page only reads.

**A circuit breaker** stops `transferredAway` when a 4th domain would be marked within
24 hours, because a Client ID written differently from the registry's `domain:clID` would
make every domain look transferred. Once tripped it stays tripped: every further report
is an error asking you to check the *Client ID* setting. Check one `domain:info` answer in
the Module Log (its `domain:clID` must be your Client ID), then open the registrar
settings and click **Save Changes**: a successful save resets the breaker. Without the
admin area, this SQL does the same:

```sql
DELETE FROM mod_inregistry WHERE kind IN ('breaker', 'away');
```

**For the first sync after an upgrade, switch on *Domain Sync Notify Only*** (WHMCS,
Configuration → System Settings → Automation Settings, Domain Sync Settings). WHMCS then
emails you the changes the sync would make instead of making them. Switch it off when
they look right.

### The module's table

`mod_inregistry` is the only table the module adds to the WHMCS database. It is created
the first time the module renews a domain, syncs a domain or shows a domain page. It
holds the renewals (`kind` = `renew`), the three slots of domains reported as transferred
away within 24 hours (`kind` = `away`) and the breaker's latch (`kind` = `breaker`). The module never
changes WHMCS's own tables except the status of a domain whose transfer you cancel with
the *Cancel Domain Transfer* button. Its UNIQUE key on `lock_key` is created first, and the
`domain` column is sized so that both indexes fit the 767-byte key limit of older
`ROW_FORMAT=COMPACT` tables with utf8mb4 (tested on MariaDB 10.6 and MySQL 5.7). If the
database refuses an index, the call that created the table reports the error. Without the
UNIQUE key the sync never reports `transferredAway`: it answers an error that gives the SQL
to add the key, and writes an `ERROR` line to the Module Log. If the table cannot be created, a renewal sends
nothing and reports the error. You can drop the table after a rollback to 1.x, which does
not use it.

### Transfers

A transfer in is requested with a one-year extension. When the transfer
completes, the sync cron marks it complete in WHMCS and then, as a best effort, replaces
the contacts with a new contact from the client's details, sets the registrar lock and
sets a new auth code.

The registry does not enforce a 60-day lock after registration or transfer. Use the
registrar lock if your policy needs one.

### Contact IDs and phone numbers

Contact IDs are upper-case, at most 16 characters, and start with your identity prefix.
Phone numbers are sent in the EPP format `+CC.NUMBER` (for example `+91.9876543210`); the
module converts the usual ways of writing a number into that format.

### Supported TLDs

The module does not keep its own allow-list. It works with every zone the registry lets
you register: `.in` and the second-level zones such as `.co.in`, `.net.in`, `.org.in`,
`.firm.in`, `.gen.in`, `.ind.in`, `.ai.in`, `.io.in`, `.me.in`, `.info.in`, `.biz.in`
and the others listed in the registrar console. Add the ones you sell under
**Domain Pricing**.

## Troubleshooting

Open **Configuration → System Logs → Module Log** in WHMCS (enable module logging first)
to see the exact EPP request and the registry's answer.

| Symptom | Likely cause and fix |
|---|---|
| `Command syntax error` on registration with version 1.x | Version 1.x still used an availability-check extension from the previous registry platform. Upgrade to 2.x |
| Connection error with `(code 0)` or an empty message | The TLS handshake failed. Check the certificate and key paths, that PHP can read both files, the pass phrase, and that port 700 is open outbound |
| `certificate required` or `unknown ca` | The certificate is missing, expired, or belongs to the other environment (OT&E vs production) |
| `Authentication error` (2200) | Wrong client ID or password, or the certificate does not belong to this client ID |
| `Object does not exist` (2303) when saving nameservers on 1.x | 1.x did not create missing host objects. 2.x does |
| `Parameter value policy error` (2306) on a contact | The registry rejected a contact field. The Module Log shows which one |
| `The registry's server certificate could not be verified` | The CA file is not the one that issued the registry's server certificate. Use the CA file for the environment you connect to (OT&E or production). If the registry has moved to a new CA, set *Registry CA Certificate* to the new CA file from the registrar console |
| `Signed Certificate expired on …`, `Private Key does not belong to the Signed Certificate`, `put your certificate (…) first` | Shown when you save the settings and with every failed connection. Install the certificate the registry issued for your current key, with your certificate first in the file |
| `… is inside the web root` | The message gives the `mkdir`, `mv` and `chmod` commands and the new path to enter |
| `… path "…" is relative` | Enter the absolute path of the file |
| Clients see `The domain registry cannot be reached right now` | The connection failed. The Module Log has the full reason (action `connect-error`) |
| `Command syntax error (EPP 2001)` on login with a long password | The production registry does not offer RFC 8807, so passwords are limited to 16 characters. Set a shorter password in the registrar console |
| `only English letters, digits and ASCII punctuation in contact details` | The registry accepts ASCII only in the international postal address. Change the named field in the client's details |

Check the handshake from the WHMCS server with OpenSSL:

```bash
openssl s_client -connect epp.ote.nixiregistry.in:700 \
  -cert /home/whmcs/epp-certs/registrar-cert.pem \
  -key  /home/whmcs/epp-certs/registrar-key.pem
```

A working connection prints the certificate chain and then an XML `<greeting>`.

## Upgrading from 1.x

Version 2 reads the settings that 1.x saved: the setting names (`local_cert`, `local_pk`,
`passphrase`, `clid`, `pw`, `identityprefix`, `TestMode`) are unchanged, and the upgrade
changes no data in WHMCS's own tables. The module adds one table, `mod_inregistry`, on
first use. To go back, put the old files back.

1. Back up the folder `modules/registrars/inregistry`.
2. If your certificate or key is inside the WHMCS folder or the web root, move it outside
   first (see [Installation](#installation)). 1.x did not check this; 2.x refuses such a
   path when you save the settings.
3. Replace all files in `modules/registrars/inregistry` with the ones from the release,
   including `lib/registry-ca-production.pem`.
4. Delete the old `modules/registrars/inregistry/logs` folder. Version 2 does not use it,
   and old debug logs in it can contain EPP passwords and auth codes.
5. Open the registrar settings, correct the certificate and key paths if you moved them,
   leave *Registry CA Certificate* empty, and click **Save Changes**. The
   module checks the files and then logs in to the registry.
6. Open one domain in WHMCS and check that nameservers, lock and expiry date are shown.

What works differently from 1.x:

- **TLS verification.** 1.x never verified the registry's server certificate. 2.x does in
  production, with the CA it ships with or the file you set.
- **Identity Prefix** must be letters and digits only (1.x accepted any 4 characters).
  This is checked when you save; saved settings keep working until then.
- **Expiry dates (a one-time change).** The sync reports the registry's date in UTC.
  1.x converted it to the server's time zone. On a server set to India time (UTC+5:30),
  a registry expiry of `2027-03-04T18:30:00Z` or later in the day was shown by 1.x as
  2027-03-05; 2.x shows 2027-03-04. The first sync after the upgrade moves such dates
  back by one day, once.
- **Unpaid renewals and transfers away.** The sync no longer reports a year the
  registry renewed but the customer did not pay, and it marks domains another registrar
  now sponsors as *Transferred Away* (see [Domain sync](#domain-sync)). Domains that 1.x
  already moved forward stay as they are. Switch on *Domain Sync Notify Only* for the
  first sync.
- **Renewals** are recorded in the new table `mod_inregistry` and are safe to retry
  (see [Renewals](#renewals)).
- **Get EPP Code** sets and shows a new auth code when the registry does not return the
  current one.
- **Errors** include the EPP result code, and contact data with characters outside ASCII
  is refused with the field named instead of the registry's bare error. In the client
  area, connection and module errors read "The domain registry cannot be reached right
  now"; the details are in the Module Log.
- **Paths.** Certificate, key and CA paths must be absolute (1.x defaulted to bare file
  names) and outside the web root. Saving the settings says how to fix either.

Rollback: put the backed-up folder back. Version 2 adds the *Registry CA Certificate*
setting and the table `mod_inregistry`; 1.x ignores both, and you may drop the table.

What changed is listed in the [changelog](CHANGELOG.md).

## FAQ

**Can I use this module without being a .IN accredited registrar?**
No. It connects to the registry itself. If you buy `.in` domains through a reseller
account, use your reseller's WHMCS module instead.

**Does it work with the new NIXI registry platform (nixiregistry.in)?**
Yes, version 2 is written for it. The old `epp.registry.in` endpoints were retired at the
platform transition on 28 May 2025.

**Is this a Tucows Registry EPP module?**
Yes: it is an EPP client for the platform Tucows Registry Services (TRS) runs for NIXI's
`.in` registry, written for WHMCS. It speaks the EPP that the TRS EPP Technical Operations
Guide describes and is tested against the official IETF schemas. It does not cover other
TLDs that Tucows Registry operates.

**What is the .IN Registry (inregistry) EPP?**
It is the EPP service (`epp.nixiregistry.in`, TCP port 700) through which accredited
registrars register and manage `.in` domains at NIXI's .IN Registry. *inregistry* is this
module's name in WHMCS; since 28 May 2025 the service runs on the Tucows Registry
Services platform.

**Is this the official NIXI or WHMCS module?**
No. It is an independent open-source project under the MIT license.

**Does it support ID protection (WHOIS privacy)?**
No. The module has no ID-protection toggle. What the .IN WHOIS shows is decided by
registry policy.

**Does it support DNS management, email forwarding or premium domains in WHMCS?**
No. DNS hosting and email forwarding are not registry services. Premium pricing and the
WHMCS domain-lookup provider are not implemented.

**Does it support DNSSEC?**
The EPP client can send DS records (RFC 5910), but there is no client-area screen for it
yet.

**Where do I report a bug?**
Open an issue with the WHMCS and PHP versions and the relevant Module Log entry. Remove
passwords and auth codes before you post it.

## Related

- [nixi-epp-php](https://github.com/allswebtech/nixi-epp-php) (Composer
  `allsweb/nixi-epp`): an EPP client library for the .IN Registry in PHP.
- [nixi-epp-node](https://github.com/allswebtech/nixi-epp-node) (npm `nixi-epp`): the same
  for Node.js.

## Development and tests

The EPP client lives in `modules/registrars/inregistry/lib` under the PHP namespace
`AllsWeb\InRegistry`. The tests need only PHP:

```bash
php tests/run.php
```

They validate every EPP command the module can send against the official IETF XML
schemas (in `tests/xsd`), run the WHMCS functions against a scripted registry, and check
certificate handling with real TLS handshakes against a test server on `127.0.0.1` (the
tests never contact the registry). The
same suite runs in GitHub Actions on PHP 7.4 to 8.4. See [CONTRIBUTING.md](CONTRIBUTING.md).

### OT&E live suite

`php tests/ote/run.php` runs every module function once against the registry's OT&E system with two of
your OT&E registrar accounts: settings check, registration, nameservers, lock, contacts, EPP code,
private nameservers, renewal and a renewal whose answer is dropped, every row of the domain sync
table, a transfer from A to B (wrong code, reject, approve), `transferredAway`, delete, cleanup. Every
step checks the module's answer and the registry state. It needs PHP 7.4 or later with `openssl` and
`dom`, from a git clone (the release archive leaves out `tests/`). It is never run in CI and refuses a
production host, CA or certificate.

Settings are environment variables: `NIXI_OTE_A_CLIENT_ID`, `NIXI_OTE_A_PASSWORD`, `NIXI_OTE_A_CERT`,
`NIXI_OTE_A_KEY`, `NIXI_OTE_A_PASSPHRASE` (optional), the same five with `_B_`, and optionally
`NIXI_OTE_HOST` (`epp.ote.nixiregistry.in`), `NIXI_OTE_PORT` (700), `NIXI_OTE_CA`, `NIXI_OTE_PREFIX`,
`NIXI_OTE_NS` (three nameservers outside `.in`), `NIXI_OTE_GLUE_IPV4`, `NIXI_OTE_GLUE_IPV6`,
`NIXI_OTE_EMAIL`, `NIXI_OTE_OUT` and `NIXI_OTE_ONLY` (groups: NS, LOCK, CONTACT, EPPCODE, GLUE, RENEW,
SYNC, TRANSFER, DELETE). It writes `report.json` and a masked `transcript.txt` and exits 1 when a step
fails.

## Security

Please report vulnerabilities privately, as described in [SECURITY.md](SECURITY.md).

## License

Released under the [MIT license](LICENSE).

---

Built and maintained by [AllsWeb](https://www.allsweb.com): managed IT services, hosting
and AI automation from Jaipur, India.
