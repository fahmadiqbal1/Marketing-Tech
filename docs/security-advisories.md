# Dependency Advisory Register

Gate 0 exit criterion: *"Composer/npm advisories have zero **unaccepted** critical/high
findings."* This file is where a finding becomes **accepted** — with a reason, a
mitigation, and a review trigger. An advisory that is not patched and not listed here is
not accepted; it is simply open.

Re-run the checks with:

```bash
composer audit
npm audit --omit=dev     # production graph
npm audit                # includes developer tooling
```

Last reviewed: **2026-08-21**

---

## Current status

| Graph | Critical | High | Medium/Low | Notes |
|---|---|---|---|---|
| npm — production (`--omit=dev`) | 0 | 0 | 0 | Clean |
| npm — including dev tooling | 1 | 24 | 35 | All from `@claude-flow/cli`; see A-2 |
| Composer | 0 | 1 | 2 | All `laravel/framework`; see A-1 |

Before this pass: Composer had **31 advisories across 10 packages**; the npm *production*
graph had **77 (1 critical, 26 high, 50 moderate)**.

---

## Resolved by patching (2026-08-21)

`composer update` within existing major constraints cleared 28 of 31 advisories —
`guzzlehttp/guzzle` 7.10.0 → patched, `guzzlehttp/psr7` 2.9.0 → patched,
`league/commonmark` 2.8.1 → 2.10.0, `symfony/*` 7.4.x → 7.4.14-16,
`laravel/framework` v11.48.0 → v11.56.0. The current suite contains 500 tests;
CI is the authoritative count. `deploy/check-composer-advisories.php` now fails
for any advisory ID not explicitly accepted below.

---

## A-1 — `laravel/framework`: 3 advisories with no fix in the 11.x line

**Status:** Accepted with mitigation · **Review:** on any Laravel 12 upgrade evaluation

| Advisory | Severity | Fixed in |
|---|---|---|
| [GHSA-5vg9-5847-vvmq](https://github.com/advisories/GHSA-5vg9-5847-vvmq) — CRLF injection in default `email` rule | **high** | ≥ 12.60.0 |
| [GHSA-crmm-hgp2-wgrp](https://github.com/advisories/GHSA-crmm-hgp2-wgrp) — Temporary Signed URL path confusion | medium | ≥ 12.61.1 |
| GHSA-5vg9-5847-vvmq (duplicate advisory record) | — | ≥ 12.60.0 |

**Why not patched:** every fixed version is Laravel **12.60+**. This application is on
`^11.0` and `v11.56.0` is the newest 11.x release in existence — there is no patched 11.x.
Closing these requires a major framework upgrade, which is a scoped project of its own
(breaking changes across the framework, all first-party packages, and a committed
`vendor/`), not a dependency bump.

**Mitigation applied for the high finding — verified, not assumed.**
The vulnerable behaviour was reproduced directly against the installed v11.56.0:

```
default rule       "a\r\nBcc: attacker@evil.com"@example.com   -> PASSES  (vulnerable)
email:rfc,strict   same payload                                -> rejected (mitigated)
```

Every email validation rule in the application (8 sites) now uses `email:rfc,strict`,
which routes through `egulias/email-validator`'s `NoRFCWarningsValidation` and rejects the
quoted-local-part CRLF payload. The two genuinely exposed paths are public **and**
mail-sending:

- `POST /forgot-password` — unauthenticated, sends mail
- `POST /careers/{slug}/{job}/apply` — unauthenticated, public careers page

Both are covered by `tests/Feature/EmailValidationHardeningTest.php`, which pins the
mitigation so a refactor cannot silently revert `:rfc,strict` to a bare `email` rule. That
test also asserts the *default* rule is still vulnerable — so if a future framework release
fixes it, the test flips and tells us this workaround can be reconsidered.

**Residual:** a Unicode line-separator (U+2028) still passes both rules. Not treated as
exploitable for header injection — mail headers terminate on CRLF, not U+2028 — but noted
here rather than left unrecorded.

**Signed-URL finding (medium):** signed URLs are used only for email verification. The
practical exposure is low and there is no 11.x fix; carried as accepted, to be closed by
the same Laravel 12 upgrade.

---

## A-2 — `@claude-flow/cli`: 60 advisories in developer tooling

**Status:** Accepted (out of the production graph) · **Review:** if it is ever imported by
application code

`@claude-flow/cli` is developer agent tooling. It was the sole entry in `dependencies`, so
its whole transitive tree — including a **critical** `protobufjs` advisory — was inherited
by any SBOM or audit of the production graph.

It is now a **devDependency**. It is never imported by application code, never installed
by `deploy/deploy.sh`, and is excluded from `npm ci --omit=dev`. The production graph is
clean:

```
$ npm audit --omit=dev
found 0 vulnerabilities
```

Its remaining advisories are correctly scoped as local-developer-machine risk, not
production risk.

---

## Adding to this register

An entry must state: the advisory and severity, why it is not patched, what compensating
control exists (with evidence it works), what residual risk remains, and what event should
trigger re-review. "No fix available" alone is not an acceptance.
