<?php
declare(strict_types=1);

/**
 * freedns.my - the name-server check behind the plain interface's "new domain request".
 *
 * The report is the same shape the registrar prints: resolve every name server, ask each of them for the
 * SOA of the name, then for its NS records, and time every answer. Nothing is claimed here that was not
 * actually asked.
 *
 * The questions go over UDP from inc/euorg-dns.php, a small DNS client written for this purpose: `exec()`
 * is disabled on this server, so `dig` cannot be called, and the system resolver cannot be pointed at a
 * particular server.
 */

require_once __DIR__ . '/euorg-dns.php';

/**
 * Check the name servers a request supplies.
 *
 * @return array{lines:string[], errors:string[], ok:bool, ips:array<string,string[]>}
 */
function euorg_ns_probe(array $nsNames, string $fqdn): array
{
    $lines  = [];
    $errors = [];
    $ips    = [];

    $nsNames = array_values(array_unique(array_filter(array_map(
        static fn($n): string => rtrim(strtolower(trim((string)$n)), '.'),
        $nsNames
    ), static fn(string $n): bool => $n !== '')));

    $lines[] = '---- Servers and domain names check';
    $lines[] = '';
    $lines[] = 'Domain: ' . $fqdn;
    $lines[] = '';

    if (count($nsNames) < 2) {
        $errors[] = 'At least two name servers are required.';
    }

    /* 1. resolve each server */
    foreach ($nsNames as $ns) {
        $all = euorg_resolve_addresses($ns);
        if ($all === []) {
            $errors[] = 'Could not resolve the name server ' . $ns . '.';
            $lines[]  = 'Getting IP for ' . strtoupper($ns) . ': could not resolve';
        } else {
            $ips[$ns] = $all;
            $lines[]  = 'Getting IP for ' . strtoupper($ns) . ': ' . implode(' ', $all);
        }
        usleep(80000);
    }

    $lines[] = '';

    /* 2. ask each server for the SOA of the name */
    $lines[] = '---- Checking SOA records for ' . strtoupper($fqdn);
    $lines[] = '';
    $soaSeen = 0;
    foreach ($nsNames as $ns) {
        if (!isset($ips[$ns])) {
            continue;
        }
        $r = euorg_dns_query($ips[$ns][0], $fqdn, 'SOA');
        $serial = 0;
        $primary = '';
        foreach ($r['answers'] as $one) {
            if ((int)$one['type'] === 6) {
                $serial  = (int)($one['data']['serial'] ?? 0);
                $primary = (string)($one['data']['primary'] ?? '');
                break;
            }
        }
        if ($r['status'] === 'NOERROR' && $serial > 0) {
            $soaSeen++;
            $lines[] = 'SOA from ' . strtoupper($ns) . ' at ' . $ips[$ns][0]
                . ': serial ' . $serial . ($primary !== '' ? ' (primary ' . $primary . ')' : '')
                . ' (' . $r['ms'] . ' ms)';
        } else {
            $why = $r['status'] === 'NOERROR'
                ? 'answered, but without an SOA record - the zone is not served here'
                : $r['status'];
            $lines[] = 'SOA from ' . strtoupper($ns) . ' at ' . $ips[$ns][0]
                . ': ' . $why . ' (' . $r['ms'] . ' ms)';
            $errors[] = 'The name server ' . $ns . ' does not serve ' . $fqdn . ': ' . $why . '.';
        }
        usleep(80000);
    }
    $lines[] = '';

    /* 3. ask each server for the NS set */
    $lines[] = '---- Checking NS records for ' . strtoupper($fqdn);
    $lines[] = '';
    foreach ($nsNames as $ns) {
        if (!isset($ips[$ns])) {
            continue;
        }
        $r = euorg_dns_query($ips[$ns][0], $fqdn, 'NS');
        if ($r['status'] === 'NOERROR' || $r['status'] === 'NXDOMAIN') {
            $count = 0;
            foreach ($r['answers'] as $one) {
                if ((int)$one['type'] === 2) {
                    $count++;
                }
            }
            $lines[] = 'NS from ' . strtoupper($ns) . ' at ' . $ips[$ns][0]
                . ': ok (' . $count . ' record' . ($count === 1 ? '' : 's') . ', ' . $r['ms'] . ' ms)';
        } else {
            $lines[] = 'NS from ' . strtoupper($ns) . ' at ' . $ips[$ns][0]
                . ': ' . $r['status'] . ' (' . $r['ms'] . ' ms)';
            $errors[] = 'The name server ' . $ns . ' did not answer the NS query for ' . $fqdn
                . ' (' . $r['status'] . ').';
        }
        usleep(80000);
    }

    $lines[] = '';

    if ($soaSeen === 0) {
        $errors[] = 'None of the name servers answers for the name yet. Create the zone there first, then '
            . 'request it here.';
    }

    $errors = array_values(array_unique($errors));

    return ['lines' => $lines, 'errors' => $errors, 'ok' => $errors === [], 'ips' => $ips];
}
