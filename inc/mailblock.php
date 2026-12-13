<?php
declare(strict_types=1);

/**
 * freedns.my - the mail blacklist.
 *
 * An address on this list receives nothing at all: no product note, no registration confirmation, no
 * password reset, no operator reply. That is what "unsubscribe" means here, and it is checked inside
 * send_mail() so every caller is covered without knowing about it.
 *
 * Rows arrive three ways: the unsubscribe page, a scan of the sending mailboxes for replies that say
 * "unsubscribe", and the operator adding one by hand.
 */

function mail_blacklist_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    try {
        $ready = db_one("SHOW TABLES LIKE 'mail_blacklist'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }

    return $ready;
}

function mail_blacklist_norm(string $email): string
{
    return strtolower(trim($email));
}

/** Is this address blacklisted? Fails open (returns false) if the table is missing. */
function mail_blacklisted(string $email): bool
{
    $norm = mail_blacklist_norm($email);
    if ($norm === '' || !mail_blacklist_ready()) {
        return false;
    }
    try {
        return db_one('SELECT id FROM mail_blacklist WHERE email_norm = ? LIMIT 1', [$norm]) !== null;
    } catch (Throwable $e) {
        return false;
    }
}

/** Add an address. Returns true when a new row was written. */
function mail_blacklist_add(string $email, string $source = 'unsubscribe', string $note = ''): bool
{
    $norm = mail_blacklist_norm($email);
    if ($norm === '' || !valid_email_addr($norm) || !mail_blacklist_ready()) {
        return false;
    }
    try {
        db_query(
            'INSERT INTO mail_blacklist (email, email_norm, source, note, created_at) VALUES (?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE note = VALUES(note)',
            [$norm, $norm, mb_substr($source, 0, 30), $note === '' ? null : mb_substr($note, 0, 180)]
        );
        log_action('mail_unsubscribed', 'mail', null, $norm . ' via ' . $source);

        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function mail_blacklist_remove(string $email): bool
{
    $norm = mail_blacklist_norm($email);
    if ($norm === '' || !mail_blacklist_ready()) {
        return false;
    }
    try {
        db_query('DELETE FROM mail_blacklist WHERE email_norm = ?', [$norm]);

        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/** Newest first, for the back office. */
function mail_blacklist_recent(int $limit = 200): array
{
    if (!mail_blacklist_ready()) {
        return [];
    }
    $limit = max(1, min(500, $limit));
    try {
        return db_all('SELECT * FROM mail_blacklist ORDER BY id DESC LIMIT ' . $limit);
    } catch (Throwable $e) {
        return [];
    }
}
