<?php

/** Fail CI for every Composer advisory not explicitly accepted and reviewed. */
$accepted = [
    'PKSA-m5cs-t1y6-qpcs', // Laravel signed-URL path confusion; docs/security-advisories.md A-1
    'PKSA-3r5d-mb8f-1qw9', // Laravel CRLF advisory (GitHub source); mitigated by email:rfc,strict
    'PKSA-mdq4-51ck-6kdq', // Same CRLF advisory (FriendsOfPHP source)
];

$json = shell_exec('composer audit --format=json 2>&1');
$jsonStart = is_string($json) ? strpos($json, '{') : false;
$report = $jsonStart !== false ? json_decode(substr($json, $jsonStart), true) : null;
if (! is_array($report)) {
    fwrite(STDERR, "Could not parse Composer audit output.\n");
    exit(2);
}

$unexpected = [];
foreach (($report['advisories'] ?? []) as $package => $advisories) {
    foreach ($advisories as $advisory) {
        $id = $advisory['advisoryId'] ?? 'unknown';
        if (! in_array($id, $accepted, true)) {
            $unexpected[] = "{$package}: {$id} ".($advisory['title'] ?? 'untitled');
        }
    }
}

if ($unexpected !== []) {
    fwrite(STDERR, "Unaccepted Composer advisories:\n- ".implode("\n- ", $unexpected)."\n");
    exit(1);
}

echo 'Composer advisories match the reviewed acceptance register.'.PHP_EOL;
