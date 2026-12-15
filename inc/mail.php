<?php
declare(strict_types=1);

/**
 * freedns.my - outgoing mail.
 *
 * Two transports:
 *   smtp - a plain socket SMTP client (no library needed), with implicit TLS (port 465),
 *          STARTTLS (port 587) or an unencrypted connection, and AUTH LOGIN;
 *   mail - the PHP mail() function, which needs a working MTA on the server.
 *
 * The transport is chosen automatically: SMTP when a host is configured, mail() otherwise.
 * The last SMTP conversation and error are kept in $GLOBALS for the test page in the back office.
 */

function mail_settings(): array
{
    $secure = strtolower(trim((string)setting('smtp_secure', 'ssl')));
    if (!in_array($secure, ['ssl', 'tls', 'none'], true)) {
        $secure = 'ssl';
    }

    /* Up to nine sending mailboxes on the same provider: noreply, noreply2 … noreply9 and support. Slot 1
     * keeps the old single-account settings. Rotation keeps any one mailbox from running into the
     * provider's per-account rate limit. Only a mailbox with a password takes part - a half-configured
     * slot would fail authentication and only waste a try. */
    $accounts = [];
    $slot1User = trim((string)setting('smtp_user', ''));
    $slot1Pass = (string)setting('smtp_pass', '');
    if ($slot1User !== '' && $slot1Pass !== '') {
        $accounts[] = ['user' => $slot1User, 'pass' => $slot1Pass];
    }
    foreach ([2, 3, 4, 5, 6, 7, 8, 9] as $n) {
        $u = trim((string)setting('smtp_user_' . $n, ''));
        $p2 = (string)setting('smtp_pass_' . $n, '');
        if ($u !== '' && $p2 !== '') {
            $accounts[] = ['user' => $u, 'pass' => $p2];
        }
    }

    $slot = (int)setting('mail_slot', '0');
    if ($accounts !== []) {
        $slot = $slot % count($accounts);
    } else {
        $slot = 0;
    }
    $active = $accounts[$slot] ?? ['user' => '', 'pass' => ''];

    return [
        'transport' => strtolower(trim((string)setting('mail_transport', 'auto'))),
        'host'      => trim((string)setting('smtp_host', '')),
        'port'      => max(1, min(65535, (int)setting('smtp_port', '465'))),
        'secure'    => $secure,
        'user'      => $active['user'],
        'pass'      => $active['pass'],
        'accounts'  => $accounts,
        'slot'      => $slot,
        'timeout'   => max(5, min(60, (int)setting('smtp_timeout', '15'))),
        'insecure'  => setting_bool('smtp_insecure', false),
    ];
}

/** Which transport the next message will use. */
function mail_transport(): string
{
    $settings = mail_settings();

    if ($settings['transport'] === 'mail') {
        return 'mail';
    }
    if ($settings['transport'] === 'smtp') {
        return 'smtp';
    }

    return $settings['host'] === '' ? 'mail' : 'smtp';
}

function mail_from_address(): string
{
    $from = trim((string)setting('mail_from', ''));
    if ($from !== '' && valid_email_addr($from)) {
        return $from;
    }

    // Most mail providers insist that the sender is the authenticated mailbox, so use the active slot.
    $settings = mail_settings();
    $user     = (string)($settings['user'] ?? '');
    if ($user !== '' && valid_email_addr($user) && mail_transport() === 'smtp') {
        return $user;
    }

    $zone = default_zone();
    $host = $zone === null ? 'localhost' : (string)$zone['name'];

    return 'no-reply@' . preg_replace('/[^a-z0-9.\-]/i', '', $host);
}

/**
 * The old settings describe the management stream: the Aliyun SMTP account that writes as
 * support@freedns.my. Transactional mail has moved to the local BillionMail instance, which signs as
 * @nic.freedns.my; the settings below are the small, separate set that stream needs.
 *
 * @return array<string, mixed>
 */
function mail_tx_settings(): array
{
    $secure = strtolower(trim((string)setting('mail_tx_secure', 'ssl')));
    if (!in_array($secure, ['ssl', 'tls', 'none'], true)) {
        $secure = 'ssl';
    }

    return [
        'transport' => strtolower(trim((string)setting('mail_tx_transport', 'smtp'))),
        'host'      => trim((string)setting('mail_tx_host', '')),
        'port'      => max(1, min(65535, (int)setting('mail_tx_port', '465'))),
        'secure'    => $secure,
        'user'      => trim((string)setting('mail_tx_user', '')),
        'pass'      => (string)setting('mail_tx_pass', ''),
        'from'      => trim((string)setting('mail_tx_from', '')),
        'name'      => trim((string)setting('mail_tx_name', '')),
        'timeout'   => max(5, min(60, (int)setting('mail_tx_timeout', '15'))),
        'insecure'  => setting_bool('mail_tx_insecure', false),
        'enabled'   => setting_bool('mail_tx_enabled', true),
    ];
}

/** Is the transactional stream configured and switched on? */
function mail_tx_ready(): bool
{
    $settings = mail_tx_settings();

    return $settings['enabled'] && $settings['host'] !== ''
        && $settings['user'] !== '' && $settings['pass'] !== '';
}

/** The envelope/header sender for transactional mail: normalised to noreply@nic.freedns.my. */
function mail_tx_from_address(): string
{
    $settings = mail_tx_settings();
    if ($settings['from'] !== '' && valid_email_addr($settings['from'])) {
        return $settings['from'];
    }
    if ($settings['user'] !== '' && valid_email_addr($settings['user'])) {
        return $settings['user'];
    }

    return '';
}

/**
 * Management mail: the Aliyun accounts, with the support@freedns.my mailbox tried first.
 *
 * The account list is reordered instead of replaced, so if the support mailbox is throttled the old
 * rotation still gets the message out through another @freedns.my address. The sender is adjusted to
 * the account that actually authenticated, which is what Aliyun requires.
 *
 * @return array<string, mixed>
 */
function mail_management_settings(): array
{
    $settings = mail_settings();
    $wanted   = strtolower(trim((string)setting('mail_mgmt_from', 'support@freedns.my')));
    if ($wanted === '') {
        $wanted = strtolower(trim((string)setting('mail_from', '')));
    }

    $accounts = (array)($settings['accounts'] ?? []);
    if ($wanted !== '' && $accounts !== []) {
        $first = null;
        $rest  = [];
        foreach ($accounts as $account) {
            if ($first === null && strcasecmp((string)($account['user'] ?? ''), $wanted) === 0) {
                $first = $account;
            } else {
                $rest[] = $account;
            }
        }
        if ($first !== null) {
            $settings['accounts'] = array_merge([$first], $rest);
            $settings['user']     = (string)$first['user'];
            $settings['pass']     = (string)$first['pass'];
            $settings['slot']     = 0;
        }
    }

    return $settings;
}

/** The management sender; defaults to the support mailbox, then the legacy mail_from setting. */
function mail_management_from(): string
{
    foreach ([
        trim((string)setting('mail_mgmt_from', 'support@freedns.my')),
        trim((string)setting('mail_from', '')),
    ] as $candidate) {
        if ($candidate !== '' && valid_email_addr($candidate)) {
            return $candidate;
        }
    }

    $settings = mail_management_settings();
    $user     = (string)($settings['user'] ?? '');
    if ($user !== '' && valid_email_addr($user) && mail_transport() === 'smtp') {
        return $user;
    }

    $zone = default_zone();
    $host = $zone === null ? 'localhost' : (string)$zone['name'];

    return 'support@' . preg_replace('/[^a-z0-9.\-]/i', '', $host);
}

/** Encodes a header value that may contain non-ASCII characters (RFC 2047). */
function mail_header_text(string $value): string
{
    $value = header_safe($value);
    if ($value === '') {
        return '';
    }
    if (preg_match('/[\x80-\xff]/', $value)) {
        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }

    return $value;
}

/** Builds the complete RFC 5322 message used by both transports. */
function mail_build_message(string $fromAddress, string $fromName, string $to, string $subject, string $body): string
{
    $host = 'localhost';
    $at   = strrpos($fromAddress, '@');
    if ($at !== false) {
        $domain = substr($fromAddress, $at + 1);
        if ($domain !== '' && preg_match('/^[a-z0-9.-]+$/i', $domain) === 1) {
            $host = $domain;
        }
    }
    if ($host === 'localhost' && function_exists('gethostname')) {
        $name = gethostname();
        if (is_string($name) && $name !== '') {
            $host = $name;
        }
    }

    $headers = [
        'Date: ' . date('r'),
        'From: ' . ($fromName === '' ? '' : mail_header_text($fromName) . ' ') . '<' . $fromAddress . '>',
        'To: <' . $to . '>',
        'Subject: ' . mail_header_text($subject),
        'Message-ID: <' . bin2hex(random_bytes(10)) . '@' . preg_replace('/[^a-z0-9.\-]/i', '', $host) . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
        'X-Mailer: freedns.my',
    ];

    $encoded = chunk_split(base64_encode($body), 76, "\r\n");

    return implode("\r\n", $headers) . "\r\n\r\n" . $encoded;
}

/**
 * Talks SMTP to the configured server.
 *
 * @param array<int, string> $log filled with the conversation, for the test page
 */
function smtp_deliver(array $settings, string $from, string $to, string $message, string &$error, array &$log): bool
{
    $error = '';
    $log   = [];

    $prefix = $settings['secure'] === 'ssl' ? 'ssl://' : '';
    $context = stream_context_create([
        'ssl' => [
            'verify_peer'       => !$settings['insecure'],
            'verify_peer_name'  => !$settings['insecure'],
            'allow_self_signed' => (bool)$settings['insecure'],
        ],
    ]);

    $errno  = 0;
    $errstr = '';
    $socket = @stream_socket_client(
        $prefix . $settings['host'] . ':' . $settings['port'],
        $errno,
        $errstr,
        (float)$settings['timeout'],
        STREAM_CLIENT_CONNECT,
        $context
    );

    if (!is_resource($socket)) {
        $error = 'Could not connect to ' . $settings['host'] . ':' . $settings['port'] . ' — '
            . ($errstr === '' ? 'unknown error' : $errstr) . ' (' . $errno . ')';

        return false;
    }
    stream_set_timeout($socket, (int)$settings['timeout']);

    $lastCode = 0;
    $readReply = static function () use ($socket, &$log, &$error, &$lastCode): int {
        $data = '';
        while (($line = fgets($socket, 2048)) !== false) {
            $data .= $line;
            $separator = $line[3] ?? ' ';
            if ($separator === ' ' || $separator === "\r" || $separator === "\n") {
                break;
            }
        }
        $log[] = '< ' . trim($data);
        if ($data === '') {
            $error    = 'The mail server closed the connection without an answer.';
            $lastCode = 0;

            return 0;
        }
        $lastCode = (int)substr($data, 0, 3);

        return $lastCode;
    };

    $command = static function (string $line) use ($socket, &$log): void {
        $log[] = '> ' . (strlen($line) > 120 ? substr($line, 0, 120) . '...' : $line);
        fwrite($socket, $line . "\r\n");
    };

    /** Sets the error message and closes the connection. */
    $abort = static function (string $message) use (&$error, $socket): bool {
        $error = $message;
        @fclose($socket);

        return false;
    };

    if ($readReply() !== 220) {
        return $abort($error !== '' ? $error
            : 'The mail server refused the connection (code ' . $lastCode . ').');
    }
    $hostname = 'localhost';
    if (function_exists('gethostname')) {
        $name = gethostname();
        if (is_string($name) && $name !== '') {
            $hostname = $name;
        }
    }

    $command('EHLO ' . $hostname);
    if ($readReply() !== 250) {
        return $abort('The mail server rejected EHLO (code ' . $lastCode . '). '
            . 'Check the host name and whether the server expects SSL or STARTTLS.');
    }

    if ($settings['secure'] === 'tls') {
        $command('STARTTLS');
        if ($readReply() !== 220) {
            return $abort('The mail server refused STARTTLS (code ' . $lastCode . '). '
                . 'Try SSL on port 465 instead.');
        }
        if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            return $abort('The TLS handshake failed. If the certificate is fine but the server reports an '
                . 'error, tick "Skip TLS certificate verification".');
        }
        $command('EHLO ' . $hostname);
        if ($readReply() !== 250) {
            return $abort('The mail server rejected EHLO after STARTTLS (code ' . $lastCode . ').');
        }
    }

    if ($settings['user'] !== '') {
        $command('AUTH LOGIN');
        if ($readReply() !== 334) {
            return $abort('The mail server does not offer AUTH LOGIN (code ' . $lastCode . ').');
        }
        $command(base64_encode($settings['user']));
        if ($readReply() !== 334) {
            return $abort('The mail server rejected the mailbox name (code ' . $lastCode . ').');
        }
        $command(base64_encode($settings['pass']));
        if ($readReply() !== 235) {
            return $abort('Authentication failed (code ' . $lastCode . '). Use the client password / '
                . 'authorisation code of the mailbox, not the web password.');
        }
    }

    $command('MAIL FROM:<' . $from . '>');
    if ($readReply() !== 250) {
        return $abort('The mail server refused the sender address ' . $from . ' (code ' . $lastCode . '). '
            . 'Many providers only accept the authenticated mailbox here.');
    }

    $command('RCPT TO:<' . $to . '>');
    $code = $readReply();
    if ($code !== 250 && $code !== 251) {
        return $abort('The mail server refused the recipient ' . $to . ' (code ' . $code . ').');
    }

    $command('DATA');
    if ($readReply() !== 354) {
        return $abort('The mail server refused the message data (code ' . $lastCode . ').');
    }

    $normalised = str_replace(["\r\n", "\r", "\n"], "\n", $message);
    $normalised = preg_replace('/^\./m', '..', $normalised) ?? $normalised;
    $normalised = str_replace("\n", "\r\n", $normalised);

    $log[] = '> [message: ' . strlen($normalised) . ' bytes]';
    fwrite($socket, $normalised . "\r\n.\r\n");

    if ($readReply() !== 250) {
        return $abort('The message was not accepted (code ' . $lastCode . '): '
            . trim((string)end($log)));
    }

    $command('QUIT');
    @fclose($socket);

    return true;
}

/** Delivers one message through PHP's mail(), used only when a stream is set to the mail transport. */
function mail_php_deliver(string $fromAddr, string $fromName, string $to, string $subject, string $body): bool
{
    $message    = mail_build_message($fromAddr, $fromName, $to, $subject, $body);
    $nameHeader = mail_header_text($fromName);
    $headers    = 'From: ' . ($nameHeader === '' ? '' : $nameHeader . ' ') . '<' . $fromAddr . ">\r\n"
        . "MIME-Version: 1.0\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n"
        . "X-Mailer: freedns.my\r\n";

    $parts       = explode("\r\n\r\n", $message, 2);
    $encodedBody = $parts[1] ?? base64_encode($body);

    $sent = @mail($to, mail_header_text($subject), $encodedBody, $headers);
    if (!$sent) {
        $GLOBALS['FD_MAIL_ERROR'] = 'PHP mail() returned false: no working mail service on the server '
            . '(configure SMTP under Administration -> Mail).';
        log_action('mail_failed', 'mail', null, 'mail() to ' . $to . ' failed');
    }

    return (bool)$sent;
}

/**
 * Sends one message. Returns true when the mail server (or mail()) accepted it.
 * On failure the reason is kept in $GLOBALS['FD_MAIL_ERROR'].
 *
 * Two streams:
 *   transactional (default) - account verification, password resets, domain/record/transfer notices and
 *                             other automated messages; sent through the local BillionMail as
 *                             noreply@nic.freedns.my, so DKIM/SPF/DMARC align on that domain;
 *   management              - replies, tickets, conversations, operator notices and campaigns; sent
 *                             through the existing Aliyun SMTP as support@freedns.my.
 *
 * If the transactional stream is not configured yet, the message falls back to management rather than
 * being lost; the fallback flag is recorded in $GLOBALS['FD_MAIL_FALLBACK'] for the test page.
 */
function send_mail(string $to, string $subject, string $body, string $stream = 'transactional'): bool
{
    if (!valid_email_addr($to)) {
        $GLOBALS['FD_MAIL_ERROR'] = 'Not a valid recipient address: ' . $to;

        return false;
    }

    /* An address on the mail blacklist receives nothing at all - that is what an unsubscribe means here.
     * The check sits before every transport so no caller can bypass it by accident. */
    if (function_exists('mail_blacklisted') && mail_blacklisted($to)) {
        $GLOBALS['FD_MAIL_ERROR'] = 'The recipient asked not to be contacted: ' . $to;
        log_action('mail_suppressed', 'mail', null, $to);

        return false;
    }

    $stream = $stream === 'management' ? 'management' : 'transactional';
    $GLOBALS['FD_MAIL_ERROR']    = '';
    $GLOBALS['FD_SMTP_LOG']      = [];
    $GLOBALS['FD_MAIL_FALLBACK'] = false;
    $siteName = (string)setting('site_title', 'freedns.my');

    if ($stream === 'transactional') {
        $tx     = mail_tx_settings();
        $txFrom = mail_tx_from_address();
        if (mail_tx_ready() && $txFrom !== '') {
            $GLOBALS['FD_MAIL_STREAM'] = 'transactional';
            $name = $tx['name'] !== '' ? $tx['name'] : $siteName;

            if ($tx['transport'] === 'mail') {
                $ok = mail_php_deliver($txFrom, $name, $to, $subject, $body);
                if (!$ok) {
                    log_action('mail_failed', 'mail', null, 'transactional mail() to ' . $to . ' failed');
                }

                return $ok;
            }

            $message = mail_build_message($txFrom, $name, $to, $subject, $body);
            $error   = '';
            $log     = [];
            $ok      = smtp_deliver($tx, $txFrom, $to, $message, $error, $log);
            $GLOBALS['FD_SMTP_LOG']   = $log;
            $GLOBALS['FD_MAIL_ERROR'] = $error;

            if ($ok) {
                return true;
            }
            log_action('mail_failed', 'mail', null,
                'transactional SMTP to ' . $to . ': ' . shorten($error, 300));

            return false;
        }

        // Not configured yet: keep mail flowing through the old provider instead of dropping it.
        $stream = 'management';
        $GLOBALS['FD_MAIL_FALLBACK'] = true;
    }

    $GLOBALS['FD_MAIL_STREAM'] = 'management';
    $fromName = $siteName;
    $fromAddr = mail_management_from();
    if (!valid_email_addr($fromAddr)) {
        $GLOBALS['FD_MAIL_ERROR'] = 'Not a valid sender address: ' . $fromAddr;

        return false;
    }

    if (mail_transport() === 'smtp') {
        $settings = mail_management_settings();
        $accounts = (array)($settings['accounts'] ?? []);
        if ($accounts === []) {
            $accounts = [['user' => $settings['user'], 'pass' => $settings['pass']]];
        }

        /* Try the support mailbox first (mail_management_settings() moves it to the front), then the
         * others: a provider that throttled one account still lets the message out through the next. */
        $count   = count($accounts);
        $start   = (int)($settings['slot'] ?? 0) % max(1, $count);
        $lastErr = '';
        $lastLog = [];

        for ($i = 0; $i < $count; $i++) {
            $slotNo = ($start + $i) % $count;
            $one    = $settings;
            $one['user'] = (string)($accounts[$slotNo]['user'] ?? '');
            $one['pass'] = (string)($accounts[$slotNo]['pass'] ?? '');

            $from = $fromAddr;
            if (!valid_email_addr($from) || strcasecmp($from, $one['user']) !== 0) {
                $from = $one['user'] !== '' && valid_email_addr($one['user']) ? $one['user'] : $fromAddr;
            }
            $message = mail_build_message($from, $fromName, $to, $subject, $body);

            $error = '';
            $log   = [];
            $ok    = smtp_deliver($one, $from, $to, $message, $error, $log);
            $lastErr = $error;
            $lastLog = $log;

            if ($ok) {
                $GLOBALS['FD_SMTP_LOG'] = $log;
                try {
                    set_setting('mail_slot', (string)(($slotNo + 1) % $count));
                } catch (Throwable $e) {
                    // rotation is a nicety, not a requirement
                }

                return true;
            }
        }

        $GLOBALS['FD_SMTP_LOG']   = $lastLog;
        $GLOBALS['FD_MAIL_ERROR'] = $lastErr;
        log_action('mail_failed', 'mail', null, 'management SMTP to ' . $to . ': ' . shorten($lastErr, 300));

        return false;
    }

    return mail_php_deliver($fromAddr, $fromName, $to, $subject, $body);
}
