<?php
declare(strict_types=1);

/**
 * freedns.my - write the public name list.
 *
 * The list is the registry's own record kept in the repository, one line per active name, in the shape
 * a reviewer can read and diff:
 *
 *   // freedns.my - generated 2026-11-26 23:40 UTC
 *   alice.pvf.cc,alice@example.com
 *   blog.kz.ci,alice@example.com
 *
 *   php tools-export-names.php                 write data/names.txt
 *   php tools-export-names.php --stdout        print it instead
 *
 * A pull request against data/names.txt is how a change can be reviewed before it reaches the registry.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require __DIR__ . '/inc/bootstrap.php';

$stdout = in_array('--stdout', $argv ?? [], true);

$rows = db_all(
    "SELECT name, registrant_email, status FROM domains
      WHERE status = 'active' AND name <> ''
      ORDER BY name ASC"
);

$out  = "// freedns.my - names in this registry\n";
$out .= "// generated " . gmdate('Y-m-d H:i:s') . " UTC\n";
$out .= "// format: name,owner-address\n";
$out .= "//\n";
foreach ($rows as $row) {
    $out .= strtolower((string)$row['name']) . ',' . strtolower((string)($row['registrant_email'] ?? '')) . "\n";
}

if ($stdout) {
    echo $out;
    exit(0);
}

$dir = __DIR__ . '/data';
if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
    fwrite(STDERR, "cannot create " . $dir . "\n");
    exit(1);
}
$file = $dir . '/names.txt';
if (file_put_contents($file, $out) === false) {
    fwrite(STDERR, "cannot write " . $file . "\n");
    exit(1);
}
echo "wrote " . $file . " (" . count($rows) . " names)\n";