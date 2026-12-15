-- freedns.my - signing in with a Cloudflare account (OAuth 2.0).
--
-- One row per account that linked Cloudflare. The sign-in comparison is on cloudflare_id (the account
-- id from the Cloudflare API /user endpoint), which never changes. The e-mail is kept for the back office
-- and for the status page only; an existing local account is never linked automatically by e-mail.
--
-- Run once (phpMyAdmin -> Import, or mysql client):
--   mysql -u USER -p DATABASE < upgrade-cloudflare-oauth.sql

ALTER TABLE users
  ADD COLUMN cloudflare_id        VARCHAR(64)  DEFAULT NULL,
  ADD COLUMN cloudflare_email     VARCHAR(190) DEFAULT NULL,
  ADD COLUMN cloudflare_linked_at DATETIME     DEFAULT NULL,
  ADD UNIQUE KEY uniq_users_cloudflare (cloudflare_id);
