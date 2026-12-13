-- freedns.my - group sent site messages so the back office can inspect a broadcast and its readers.
ALTER TABLE site_messages
    ADD COLUMN IF NOT EXISTS batch_id CHAR(32) NULL AFTER kind,
    ADD COLUMN IF NOT EXISTS created_by VARCHAR(64) NULL AFTER batch_id,
    ADD KEY idx_site_msg_batch (batch_id);
