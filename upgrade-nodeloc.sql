-- freedns.my - signing in with a NodeLoc account over OpenID Connect.
--
-- One row per account that used it. The e-mail is kept for the back office only; the comparison the
-- sign-in makes is on nodeloc_id (the issuer's "sub"), which never changes.

ALTER TABLE users
  ADD COLUMN nodeloc_id        VARCHAR(64)  DEFAULT NULL,
  ADD COLUMN nodeloc_email     VARCHAR(190) DEFAULT NULL,
  ADD COLUMN nodeloc_linked_at DATETIME     DEFAULT NULL,
  ADD UNIQUE KEY uniq_users_nodeloc (nodeloc_id);
