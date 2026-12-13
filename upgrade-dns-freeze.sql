-- freedns.my - freeze DNS editing for one suffix.
ALTER TABLE zones ADD COLUMN IF NOT EXISTS dns_frozen TINYINT(1) NOT NULL DEFAULT 0;
