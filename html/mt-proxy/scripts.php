<?php
/**
 * scripts.php - listing and download of the device helper scripts (*.rsc)
 * that docker/bin/entrypoint.sh installs into the mirror directory.
 *
 * The static /routeros/*.rsc URLs answer only to RouterOS user agents
 * (conf/lighttpd-mirror.conf), so an admin's browser would get 403 there.
 * This endpoint runs inside the authenticated /mt-proxy/ scope and serves
 * the same files from disk instead:
 *
 *   ?action=list                    -> JSON [{name, size, mtime, md5}, ...]
 *   ?action=download&file=dns.rsc   -> the script as an attachment
 */

$CFG = require __DIR__ . '/mt_proxy_config.php';
$dir = $CFG['routeros_dir'];

/** Plain names only: no traversal, no dotfiles, nothing but *.rsc. */
function validScriptName(string $name): bool
{
    return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*\.rsc$/', $name);
}

function fail(int $code, string $message): void
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message;
    exit;
}

$action = $_GET['action'] ?? 'list';

if ($action === 'download') {
    // The raw input must already be a plain name: anything that basename()
    // would collapse (nested paths, dot-dot segments) is rejected outright
    // instead of silently resolving to the final component.
    $name = (string)($_GET['file'] ?? '');
    if ($name !== basename($name) || !validScriptName($name)) {
        fail(400, 'Invalid script name');
    }
    // realpath containment on top of the name check: the mirror dir is a
    // symlink in the container (/var/www/html/routeros -> /data/routeros),
    // resolving both sides keeps the comparison correct.
    $base = realpath($dir);
    $real = $base === false ? false : realpath($dir . '/' . $name);
    if ($real === false || !is_file($real) || strpos($real, $base . DIRECTORY_SEPARATOR) !== 0) {
        fail(404, 'Script not found: ' . $name);
    }
    header('Content-Type: application/octet-stream');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . filesize($real));
    header('Content-Disposition: attachment; filename="' . $name . '"');
    readfile($real);
    exit;
}

if ($action !== 'list') {
    fail(400, 'Unknown action');
}

header('Content-Type: application/json; charset=utf-8');

$files = [];
foreach (glob($dir . '/*.rsc') ?: [] as $path) {
    $name = basename($path);
    if (!validScriptName($name) || !is_file($path)) {
        continue;
    }
    // entrypoint writes the checksum next to the script: dns.rsc -> dns.md5
    $md5Path = $dir . '/' . substr($name, 0, -4) . '.md5';
    $md5 = null;
    if (is_file($md5Path) && is_readable($md5Path)) {
        $raw = trim((string)file_get_contents($md5Path));
        if (preg_match('/^[0-9a-f]{32}$/i', $raw)) {
            $md5 = strtolower($raw);
        }
    }
    $files[] = [
        'name'  => $name,
        'size'  => filesize($path),
        'mtime' => date('Y-m-d H:i:s', (int)filemtime($path)),
        'md5'   => $md5,
    ];
}
usort($files, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));

echo json_encode($files, JSON_UNESCAPED_SLASHES);
