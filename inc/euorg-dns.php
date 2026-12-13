<?php
declare(strict_types=1);

/**
 * freedns.my - a tiny DNS client, because `exec()` is disabled on this box.
 *
 * The name-server check has to ask a *specific* server a question, which the system resolver cannot do and
 * which `dig` would need a shell for. So the wire format is built here: one UDP query, one answer, parsed
 * far enough to read the response code, the SOA serial and the NS target names.
 */

/** Where one type name maps to its number. */
function euorg_dns_type(string $type): int
{
    return ['A' => 1, 'NS' => 2, 'CNAME' => 5, 'SOA' => 6, 'AAAA' => 28, 'TXT' => 16][strtoupper($type)] ?? 1;
}

/** Encode a domain name as a sequence of labels. */
function euorg_dns_name(string $name): string
{
    $out = '';
    foreach (explode('.', trim($name, '.')) as $label) {
        if ($label === '') {
            continue;
        }
        $out .= chr(strlen($label)) . $label;
    }

    return $out . "\0";
}

/** Read a (possibly compressed) name from a packet; returns [name, bytes consumed]. */
function euorg_dns_read_name(string $packet, int $offset): array
{
    $parts   = [];
    $jumped  = false;
    $next    = $offset;
    $steps   = 0;

    while ($steps++ < 30) {
        if ($offset >= strlen($packet)) {
            break;
        }
        $len = ord($packet[$offset]);
        if ($len === 0) {
            if (!$jumped) {
                $next = $offset + 1;
            }
            break;
        }
        if (($len & 0xC0) === 0xC0) {
            if ($offset + 1 >= strlen($packet)) {
                break;
            }
            $ptr = (($len & 0x3F) << 8) | ord($packet[$offset + 1]);
            if (!$jumped) {
                $next = $offset + 2;
            }
            $jumped = true;
            $offset = $ptr;
            continue;
        }
        $parts[] = substr($packet, $offset + 1, $len);
        $offset += $len + 1;
        if (!$jumped) {
            $next = $offset;
        }
    }

    return [implode('.', $parts), $next];
}

/**
 * Ask one server one question.
 *
 * @return array{ok:bool,rcode:int,status:string,answers:array<int,array{type:int,data:mixed}>,error:string,ms:int}
 */
function euorg_dns_query(string $server, string $name, string $type): array
{
    $start = microtime(true);
    $fail = static function (string $error) use ($start): array {
        return [
            'ok' => false, 'rcode' => -1, 'status' => 'ERROR', 'answers' => [],
            'error' => $error, 'ms' => (int)round((microtime(true) - $start) * 1000),
        ];
    };

    $server = preg_replace('/[^0-9a-fA-F:.]/', '', $server) ?? '';
    if ($server === '') {
        return $fail('no address to query');
    }

    $id = random_int(1, 65535);
    $header = pack('n6', $id, 0x0100, 1, 0, 0, 0);   // RD set, one question
    $question = euorg_dns_name($name) . pack('n2', euorg_dns_type($type), 1);
    $packet = $header . $question;
    $debug = $packet;

    $socket = @fsockopen('udp://' . $server, 53, $errno, $errstr, 3);
    if ($socket === false) {
        return $fail('cannot reach ' . $server . ': ' . $errstr);
    }
    stream_set_timeout($socket, 4);
    @fwrite($socket, $packet);
    $reply = @fread($socket, 2048);
    @fclose($socket);

    if ($reply === false || strlen($reply) < 12) {
        return $fail('no answer from ' . $server);
    }

    $h = unpack('nid/nflags/nqd/nan/nns/nar', substr($reply, 0, 12));
    if ((int)$h['id'] !== $id) {
        return $fail('answer came from a different query');
    }
    $rcode = (int)$h['flags'] & 0x000F;
    $status = [0 => 'NOERROR', 2 => 'SERVFAIL', 3 => 'NXDOMAIN', 5 => 'REFUSED'][$rcode] ?? ('RCODE' . $rcode);

    if ($status !== 'NOERROR' && $status !== 'NXDOMAIN') {
        return [
            'ok' => false, 'rcode' => $rcode, 'status' => $status, 'answers' => [],
            'error' => $status, 'ms' => (int)round((microtime(true) - $start) * 1000),
        ];
    }

    /* walk the answer records */
    $offset = 12;
    for ($i = 0; $i < (int)$h['qd']; $i++) {
        [, $offset] = euorg_dns_read_name($reply, $offset);
        $offset += 4;
    }

    $answers = [];
    for ($i = 0; $i < (int)$h['an']; $i++) {
        [, $offset] = euorg_dns_read_name($reply, $offset);
        if ($offset + 10 > strlen($reply)) {
            break;
        }
        $rr = unpack('ntype/nclass/Nttl/nrdlength', substr($reply, $offset, 10));
        $offset += 10;
        $rdlen = (int)$rr['rdlength'];
        $rdata = substr($reply, $offset, $rdlen);
        $typeNo = (int)$rr['type'];

        if ($typeNo === 6 && strlen($rdata) >= 20) {
            /* mname, rname, then five 32-bit fields: serial is the first */
            [$mname, $off] = euorg_dns_read_name($reply, $offset);
            [$rname, $off] = euorg_dns_read_name($reply, $off);
            $serial = $off + 3 < strlen($reply) ? unpack('N', substr($reply, $off, 4))[1] : 0;
            $answers[] = ['type' => $typeNo, 'data' => ['serial' => $serial, 'primary' => $mname, 'contact' => $rname]];
        } elseif ($typeNo === 2) {
            [$target] = euorg_dns_read_name($reply, $offset);
            $answers[] = ['type' => $typeNo, 'data' => $target];
        } elseif ($typeNo === 1 && $rdlen === 4) {
            $answers[] = ['type' => $typeNo, 'data' => inet_ntop($rdata)];
        } elseif ($typeNo === 28 && $rdlen === 16) {
            $answers[] = ['type' => $typeNo, 'data' => inet_ntop($rdata)];
        }

        $offset += $rdlen;
    }

    return [
        'ok' => true, 'rcode' => $rcode, 'status' => $status, 'answers' => $answers,
        'error' => '', 'ms' => (int)round((microtime(true) - $start) * 1000),
    ];
}

/** Resolve a name to its addresses using the system resolver. */
function euorg_resolve_addresses(string $host): array
{
    $out = [];
    $v4 = @gethostbynamel($host);
    if (is_array($v4)) {
        $out = array_merge($out, $v4);
    }
    $recs = @dns_get_record($host, DNS_AAAA);
    if (is_array($recs)) {
        foreach ($recs as $r) {
            if (!empty($r['ipv6'])) {
                $out[] = $r['ipv6'];
            }
        }
    }

    return array_values(array_unique($out));
}
