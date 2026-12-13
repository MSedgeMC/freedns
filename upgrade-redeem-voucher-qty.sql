-- freedns.my - a PERM redemption code can carry several permanent-domain vouchers.
ALTER TABLE redeem_codes
    ADD COLUMN IF NOT EXISTS voucher_qty INT NOT NULL DEFAULT 1 AFTER max_uses;

ALTER TABLE star_vouchers
    ADD COLUMN IF NOT EXISTS uses_total INT NOT NULL DEFAULT 1 AFTER status,
    ADD COLUMN IF NOT EXISTS uses_used INT NOT NULL DEFAULT 0 AFTER uses_total;
