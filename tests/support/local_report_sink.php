<?php
/**
 * Loopback HTTP sink for one reporter POST.
 *
 * Writes method, path, host, content type, source-file count, and a SHA-256
 * of the repo_token field. The token value is never written or printed.
 */

if ($argc < 2) {
    fwrite(STDERR, "sink missing result path\n");
    exit(2);
}

$resultPath = $argv[1];
$errno = 0;
$errstr = '';
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "sink could not bind\n");
    exit(2);
}

$address = stream_socket_get_name($server, false);
fwrite(STDOUT, $address . "\n");
fflush(STDOUT);

$connection = stream_socket_accept($server, 15);
if ($connection === false) {
    file_put_contents($resultPath, json_encode(array('error' => 'accept timeout')));
    exit(2);
}

$raw = '';
while (strpos($raw, "\r\n\r\n") === false) {
    $chunk = fread($connection, 8192);
    if ($chunk === false || $chunk === '') {
        break;
    }
    $raw .= $chunk;
    if (strlen($raw) > 2000000) {
        break;
    }
}

$parts = explode("\r\n\r\n", $raw, 2);
$header = isset($parts[0]) ? $parts[0] : '';
$body = isset($parts[1]) ? $parts[1] : '';
$length = 0;
if (preg_match('/^Content-Length:\s*(\d+)/mi', $header, $match)) {
    $length = (int) $match[1];
}
while (strlen($body) < $length) {
    $chunk = fread($connection, $length - strlen($body));
    if ($chunk === false || $chunk === '') {
        break;
    }
    $body .= $chunk;
}

$method = '';
$path = '';
if (preg_match('/^([A-Z]+) (\S+)/', $header, $request)) {
    $method = $request[1];
    $path = $request[2];
}
$host = '';
if (preg_match('/^Host:\s*(\S+)/mi', $header, $hostMatch)) {
    $host = $hostMatch[1];
}
$contentType = '';
if (preg_match('/^Content-Type:\s*(\S+)/mi', $header, $typeMatch)) {
    $contentType = $typeMatch[1];
}

$decoded = json_decode($body, true);
$token = '';
$sourceFileCount = 0;
$hasRepoToken = false;
if (is_array($decoded)) {
    $hasRepoToken = array_key_exists('repo_token', $decoded);
    if ($hasRepoToken && is_string($decoded['repo_token'])) {
        $token = $decoded['repo_token'];
    }
    if (isset($decoded['source_files']) && is_array($decoded['source_files'])) {
        $sourceFileCount = count($decoded['source_files']);
    }
}

$record = array(
    'method' => $method,
    'path' => $path,
    'host' => $host,
    'content_type' => $contentType,
    'has_repo_token' => $hasRepoToken,
    'token_sha256' => hash('sha256', $token),
    'source_file_count' => $sourceFileCount,
    'body_complete' => strlen($body) === $length,
);
file_put_contents($resultPath, json_encode($record));

$response = "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok";
fwrite($connection, $response);
fclose($connection);
fclose($server);
exit(0);
