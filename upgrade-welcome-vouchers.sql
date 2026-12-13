-- freedns.my - welcome permanent-domain vouchers (new verified accounts).
ALTER TABLE star_vouchers
    ADD COLUMN IF NOT EXISTS expires_at DATETIME NULL AFTER used_at,
    ADD COLUMN IF NOT EXISTS source VARCHAR(20) NULL AFTER expires_at;
