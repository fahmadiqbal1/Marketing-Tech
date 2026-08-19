<?php

/**
 * CI guard: SystemEvent has no `level` column (only `severity`), and it is
 * not fillable under that name — SystemEvent::create(['level' => ...]) is
 * silently accepted by Eloquent, drops the key, and the row lands with
 * severity defaulting to 'info' regardless of what was intended. This exact
 * bug recurred independently at 13+ call sites (see the 2026-08-19
 * remediation plan) before every one of them was fixed to use
 * SystemEvent::emit(), which has no such trap. Fails the build if it comes
 * back a 14th time.
 *
 * Usage: php deploy/check-no-level-key.php
 */

$root = dirname(__DIR__) . '/app';
$offenders = [];

$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
);

foreach ($iterator as $file) {
    if (! $file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }

    $content = file_get_contents($file->getPathname());

    // SystemEvent::create( ... 'level' ... ) — allow up to ~300 chars between
    // the call and the key so a multi-line array literal is still caught,
    // without matching all the way across an unrelated later statement.
    if (preg_match('/SystemEvent::create\s*\(\s*\[.{0,300}?[\'"]level[\'"]\s*=>/s', $content, $m, PREG_OFFSET_CAPTURE)) {
        $line = substr_count(substr($content, 0, $m[0][1]), "\n") + 1;
        $offenders[] = str_replace(dirname(__DIR__) . '/', '', $file->getPathname()) . ":{$line}";
    }
}

if ($offenders) {
    fwrite(STDERR, "SystemEvent::create(['level' => ...]) found — SystemEvent has no `level` column, only `severity`, and this silently drops to severity=info. Use SystemEvent::emit() instead:\n");
    foreach ($offenders as $o) {
        fwrite(STDERR, "  - {$o}\n");
    }
    exit(1);
}

echo "OK: no SystemEvent::create(['level' => ...]) found.\n";
exit(0);
