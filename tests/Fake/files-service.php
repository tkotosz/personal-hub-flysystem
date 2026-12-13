<?php

/*
 * A small stand-in for personal-hub's files service: its internal HTTP API (personal-hub's
 * `contract/files.md`) on a local folder, for PHP's built-in server. Tokens are checked as the
 * contract says (`<caller>.<HMAC>` with FAKE_SECRET); a service reaches its own folder and the
 * folders in FAKE_GRANTS (JSON: {"service": {"read": [..], "write": [..]}}), the owner every
 * folder. No soft delete, no ids beyond what the API shows: enough for the adapter's tests.
 *
 * Environment: FAKE_ROOT (the storage folder), FAKE_SECRET, FAKE_GRANTS.
 */

declare(strict_types=1);

$root = (string) getenv('FAKE_ROOT');
$data = $root . '/data';
$meta = $root . '/meta';
@mkdir($data, 0777, true);
@mkdir($meta, 0777, true);

function answer(int $status, ?array $json = null, array $headers = []): never
{
    http_response_code($status);
    foreach ($headers as $name => $value) {
        header("$name: $value");
    }
    if ($json !== null) {
        header('Content-Type: application/json');
        echo json_encode($json);
    }
    exit;
}

function fail(int $status, string $code, string $message = ''): never
{
    answer($status, ['error' => $code, 'message' => $message]);
}

function caller(): string
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (preg_match('/^Bearer ([a-z][a-z0-9_]*)\.([A-Za-z0-9_-]+)$/', $header, $m) !== 1) {
        fail(401, 'unauthenticated');
    }
    $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', 'personal-hub:' . $m[1], (string) getenv('FAKE_SECRET'), true)), '+/', '-_'), '=');
    if (!hash_equals($expected, $m[2])) {
        fail(401, 'unauthenticated');
    }
    return $m[1];
}

function allowed(string $caller, string $path, bool $write): bool
{
    $folder = explode('/', $path)[0];
    if ($caller === 'owner' || $folder === $caller) {
        return true;
    }
    $grants = json_decode((string) (getenv('FAKE_GRANTS') ?: '{}'), true)[$caller] ?? [];
    $writable = $grants['write'] ?? [];
    $readable = array_merge($grants['read'] ?? [], $writable);
    $list = $write ? $writable : $readable;
    return in_array($folder, $list, true) || (!$write && in_array('*', $list, true));
}

function checkedPath(string $raw): string
{
    $path = implode('/', array_map('rawurldecode', explode('/', $raw)));
    $segments = explode('/', $path);
    if ($path === '' || strlen($path) > 1024 || in_array('', $segments, true)
        || in_array('.', $segments, true) || in_array('..', $segments, true)) {
        fail(400, 'invalid_path', $path);
    }
    return $path;
}

function need(string $caller, string $path, bool $write): void
{
    if (!allowed($caller, $path, $write)) {
        fail(403, 'forbidden', $path);
    }
}

function fileJson(string $path): array
{
    global $data, $meta;
    $file = "$data/$path";
    $info = json_decode((string) @file_get_contents("$meta/" . sha1($path) . '.json'), true) ?: [];
    return [
        'id' => $info['id'] ?? sha1($path),
        'path' => $path,
        'size' => filesize($file),
        'mediaType' => $info['mediaType'] ?? 'application/octet-stream',
        'sha256' => hash_file('sha256', $file),
        'createdAt' => gmdate('Y-m-d\TH:i:s\Z', filectime($file)),
        'updatedAt' => gmdate('Y-m-d\TH:i:s\Z', filemtime($file)),
    ];
}

function removeTree(string $dir): void
{
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        is_dir("$dir/$entry") ? removeTree("$dir/$entry") : unlink("$dir/$entry");
    }
    rmdir($dir);
}

$method = $_SERVER['REQUEST_METHOD'];
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$caller = caller();

if (preg_match('~^/files/(.+)$~', $uri, $m) === 1) {
    $path = checkedPath($m[1]);
    need($caller, $path, $method === 'PUT' || $method === 'DELETE');
    $file = "$data/$path";
    if ($method === 'PUT') {
        if (is_dir($file)) {
            fail(409, 'conflict', 'a directory');
        }
        $existed = is_file($file);
        if ($existed && ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === '*') {
            fail(412, 'precondition_failed');
        }
        @mkdir(dirname($file), 0777, true);
        $in = fopen('php://input', 'rb');
        $out = fopen($file, 'wb');
        stream_copy_to_stream($in, $out);
        fclose($out);
        file_put_contents("$meta/" . sha1($path) . '.json', json_encode([
            'id' => sha1($path . microtime()),
            'mediaType' => $_SERVER['CONTENT_TYPE'] ?? 'application/octet-stream',
        ]));
        answer($existed ? 200 : 201, fileJson($path));
    }
    if (!is_file($file)) {
        fail(404, 'not_found', $path);
    }
    if ($method === 'DELETE') {
        unlink($file);
        answer(204);
    }
    $json = fileJson($path);
    header('Content-Type: ' . $json['mediaType']);
    header('Content-Length: ' . $json['size']);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', filemtime($file)) . ' GMT');
    header('ETag: "' . $json['sha256'] . '"');
    header('Accept-Ranges: bytes');
    if ($method === 'GET') {
        readfile($file);
    }
    exit;
}

if (preg_match('~^/directories/(.+)$~', $uri, $m) === 1) {
    $path = checkedPath($m[1]);
    need($caller, $path, $method !== 'HEAD');
    $dir = "$data/$path";
    if ($method === 'PUT') {
        if (is_file($dir)) {
            fail(409, 'conflict', 'a file');
        }
        $existed = is_dir($dir);
        @mkdir($dir, 0777, true);
        answer($existed ? 200 : 201, ['path' => $path]);
    }
    if (!is_dir($dir)) {
        fail(404, 'not_found', $path);
    }
    if ($method === 'DELETE') {
        removeTree($dir);
        answer(204);
    }
    answer(200);
}

if (preg_match('~^/list/(.+)$~', $uri, $m) === 1 && $method === 'GET') {
    $path = checkedPath($m[1]);
    need($caller, $path, false);
    $dir = "$data/$path";
    if (!is_dir($dir)) {
        fail(404, 'not_found', $path);
    }
    $entries = [];
    $walk = function (string $relative) use (&$walk, &$entries, $data): void {
        foreach (scandir("$data/$relative") ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $child = "$relative/$entry";
            if (is_dir("$data/$child")) {
                $entries[] = ['type' => 'directory', 'path' => $child];
                if (($_GET['deep'] ?? 'false') === 'true') {
                    $walk($child);
                }
            } else {
                $entries[] = ['type' => 'file'] + fileJson($child);
            }
        }
    };
    $walk($path);
    $offset = (int) ($_GET['after'] ?? 0);
    $limit = min(1000, max(1, (int) ($_GET['limit'] ?? 1000)));
    $page = array_slice($entries, $offset, $limit);
    $next = $offset + $limit < count($entries) ? (string) ($offset + $limit) : null;
    answer(200, ['items' => $page, 'next' => $next]);
}

if (($uri === '/move' || $uri === '/copy') && $method === 'POST') {
    $body = json_decode((string) file_get_contents('php://input'), true);
    $from = checkedPath((string) ($body['from'] ?? ''));
    $to = checkedPath((string) ($body['to'] ?? ''));
    need($caller, $from, $uri === '/move');
    need($caller, $to, true);
    if (!is_file("$data/$from")) {
        fail(404, 'not_found', $from);
    }
    if (is_dir("$data/$to") || (is_file("$data/$to") && ($body['overwrite'] ?? false) !== true)) {
        fail(409, 'conflict', $to);
    }
    if (is_file("$data/$to")) {
        unlink("$data/$to"); // overwrite: the real service soft-deletes it
    }
    @mkdir(dirname("$data/$to"), 0777, true);
    $uri === '/move' ? rename("$data/$from", "$data/$to") : copy("$data/$from", "$data/$to");
    $fromMeta = "$meta/" . sha1($from) . '.json';
    if (is_file($fromMeta)) {
        $uri === '/move' ? rename($fromMeta, "$meta/" . sha1($to) . '.json') : copy($fromMeta, "$meta/" . sha1($to) . '.json');
    }
    answer(200, fileJson($to));
}

fail(404, 'not_found', $uri);
