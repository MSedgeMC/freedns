# FreeDns v382 — GitHub source package

**Release date:** 2026-12-13  
This is the current source tree for the public GitHub repository.

## Added in this release

- `inc/security-shield.php`: blocks common scanner paths (`.env`, `.git`, `wp-login`, `phpmyadmin`, `phpinfo`, credential dumps, injection probes) before application logic.
- `tools-security-autoban.php`: dry-run-first offender review; writes blocklist entries only with `--apply`; skips private addresses, configured allowlists and Cloudflare edge ranges.
- `tools-security-report.php`: current flood/hold/blocklist/login/abuse summary.

## Earlier v381 features

- Console site messages with read state, admin send log and recipient read details.
- Floating support chat widget backed by existing chat threads.
- Reusable PERM voucher codes, per-user voucher limits and voucher quantity.
- Highlighted one-time voucher code display with copy button and clearer shop checkout labels.
- Password changes by e-mail confirmation; first password direct.
- TOTP recovery codes.
- Consistent DNS record cleanup on domain suspension.
- DNSHE stale-record repair, admin binding search.
- Responsive console, mobile drawer navigation, admin icons and AI partner entry.

## Install / upgrade

1. Copy `inc/config.sample.php` to `inc/config.php` on the server and fill in credentials. Never commit `inc/config.php`.
2. Import new SQL files (see `UPGRADING.md` and the `upgrade-*.sql` files).
3. Reload PHP-FPM after deployment.

## Package hygiene

The archive excludes configuration, `.env`, backups, logs, uploads, generated sitemap data and one-off delete scripts. The server-generated sitemap is represented by an empty placeholder.
