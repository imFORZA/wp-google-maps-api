<?php
/**
 * Fails while a Code Climate reporter token is committed in this tree.
 *
 * The token is read from the raw file, including YAML comments, then handed
 * to the locked codeclimate/php-test-reporter classes. Those classes build
 * the coverage JSON and POST it. The POST is forced onto 127.0.0.1. Nothing
 * in this test contacts Code Climate, and it never prints a token value.
 *
 * Run: php tests/code_climate_repo_token_leak_test.php
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

set_error_handler(function ($severity, $message) {
    if (preg_match('/[0-9a-fA-F]{32,}/', $message)) {
        $message = 'php diagnostic contained credential-like material and was redacted';
    }
    fwrite(STDERR, "php diagnostic: {$message}\n");
    return true;
});

$root = dirname(__DIR__);
$failures = 0;

function note($line)
{
    fwrite(STDOUT, $line . "\n");
}

function fail($line)
{
    global $failures;
    $failures++;
    note('not ok - ' . $line);
}

function pass($line)
{
    note('ok - ' . $line);
}

spl_autoload_register(function ($class) {
    $prefixes = array(
        'CodeClimate\\PhpTestReporter\\' => __DIR__ . '/support/php-test-reporter/src/',
        'Satooshi\\' => __DIR__ . '/support/php-coveralls/src/Satooshi/',
    );
    foreach ($prefixes as $prefix => $dir) {
        if (strpos($class, $prefix) !== 0) {
            continue;
        }
        $relative = str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        $path = $dir . $relative;
        if (is_file($path)) {
            require $path;
            return;
        }
    }
});

/**
 * Reporter tokens assigned in the raw text, including commented lines.
 * A Travis secure: blob is not plaintext and is ignored.
 *
 * @return array<int, array{file: string, line: int, commented: bool, value: string}>
 */
function committedRepoTokens($root)
{
    $found = array();
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $path = $file->getPathname();
        if (strpos($path, DIRECTORY_SEPARATOR . '.git' . DIRECTORY_SEPARATOR) !== false) {
            continue;
        }
        if (strpos($path, DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR) !== false) {
            continue;
        }
        if (strpos($path, DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR) !== false) {
            continue;
        }
        if ($file->getSize() > 2000000) {
            continue;
        }
        $text = file_get_contents($path);
        if ($text === false || strpos($text, "\0") !== false) {
            continue;
        }
        if (!preg_match_all('/repo_token\s*:\s*[\'"]?([0-9A-Fa-f]{64})\b/', $text, $matches, PREG_OFFSET_CAPTURE)) {
            continue;
        }
        $relative = substr($path, strlen($root) + 1);
        foreach ($matches[1] as $match) {
            $value = $match[0];
            $offset = $match[1];
            $line = substr_count(substr($text, 0, $offset), "\n") + 1;
            $lineStart = strrpos(substr($text, 0, $offset), "\n");
            $lineText = substr($text, $lineStart === false ? 0 : $lineStart + 1, 200);
            $commented = strpos(ltrim($lineText), '#') === 0;
            $found[] = array(
                'file' => $relative,
                'line' => $line,
                'commented' => $commented,
                'value' => $value,
            );
        }
    }
    return $found;
}

function tokensInText($text)
{
    $found = array();
    if (!preg_match_all('/repo_token\s*:\s*[\'"]?([0-9A-Fa-f]{64})\b/', $text, $matches)) {
        return $found;
    }
    foreach ($matches[1] as $value) {
        $found[] = $value;
    }
    return $found;
}

function postCoverageReport($root, $token)
{
    $resultPath = tempnam(sys_get_temp_dir(), 'ccsink');
    if ($resultPath === false) {
        throw new RuntimeException('could not create sink result file');
    }
    $pipes = array();
    $process = proc_open(
        array(PHP_BINARY, __DIR__ . '/support/local_report_sink.php', $resultPath),
        array(
            0 => array('pipe', 'r'),
            1 => array('pipe', 'w'),
            2 => array('pipe', 'w'),
        ),
        $pipes,
        $root
    );
    if (!is_resource($process)) {
        throw new RuntimeException('could not start loopback sink');
    }
    $address = trim((string) fgets($pipes[1]));
    if (!preg_match('/^127\.0\.0\.1:\d+$/', $address)) {
        proc_terminate($process);
        throw new RuntimeException('sink did not bind to loopback');
    }

    $_SERVER['CODECLIMATE_API_HOST'] = 'http://' . $address;
    $_SERVER['CODECLIMATE_REPO_TOKEN'] = $token;
    $_SERVER['TRAVIS'] = '1';
    $_SERVER['TRAVIS_BRANCH'] = 'master';
    $_SERVER['TRAVIS_JOB_ID'] = '1';
    $_SERVER['TRAVIS_PULL_REQUEST'] = 'false';

    $previous = getcwd();
    chdir($root);
    try {
        $report = new CodeClimate\PhpTestReporter\TestReporter\Entity\JsonFile();
        $report->setRunAt('2017-02-03 01:58:38 -0800');
        $source = new Satooshi\Bundle\CoverallsV1Bundle\Entity\SourceFile(
            $root . '/README.md',
            'README.md'
        );
        $report->addSourceFile($source);

        $client = new CodeClimate\PhpTestReporter\TestReporter\ApiClient();
        $property = new ReflectionProperty($client, 'apiHost');
        $property->setAccessible(true);
        $apiHost = $property->getValue($client);
        if (!preg_match('#^http://127\.0\.0\.1:\d+$#', $apiHost)) {
            throw new RuntimeException('refusing to send a reporter payload off loopback');
        }
        $client->send($report);
    } finally {
        chdir($previous);
        unset($_SERVER['CODECLIMATE_REPO_TOKEN'], $_SERVER['CODECLIMATE_API_HOST']);
    }

    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[0]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    $record = json_decode((string) file_get_contents($resultPath), true);
    unlink($resultPath);
    if (!is_array($record)) {
        $detail = 'loopback sink produced no record';
        if (is_string($stderr) && $stderr !== '' && !preg_match('/[0-9a-fA-F]{32,}/', $stderr)) {
            $detail .= ': ' . trim($stderr);
        }
        throw new RuntimeException($detail . " (exit {$exit})");
    }
    return $record;
}

function reportCarriesToken(array $record, $token)
{
    return isset($record['method'], $record['path'], $record['token_sha256'], $record['has_repo_token'], $record['content_type'], $record['source_file_count'])
        && $record['method'] === 'POST'
        && $record['path'] === '/test_reports'
        && $record['has_repo_token'] === true
        && $record['content_type'] === 'application/json'
        && $record['source_file_count'] >= 1
        && $record['body_complete'] === true
        && hash_equals(hash('sha256', $token), $record['token_sha256']);
}

$commented = "addons:\n  code_climate:\n    #repo_token: " . str_repeat('a', 64) . "\n";
$active = "addons:\n  code_climate:\n    repo_token: " . str_repeat('b', 64) . "\n";
$secure = "addons:\n  code_climate:\n    repo_token:\n      secure: \"" . str_repeat('c', 64) . "\"\n";

if (tokensInText($commented) !== array(str_repeat('a', 64))) {
    fail('a commented repo_token assignment must still count as committed credential material');
} else {
    pass('a commented repo_token assignment is visible in the raw file');
}
if (tokensInText($active) !== array(str_repeat('b', 64))) {
    fail('an active repo_token assignment must count as committed credential material');
} else {
    pass('an active repo_token assignment is visible in the raw file');
}
if (tokensInText($secure) !== array()) {
    fail('a Travis secure: blob must not be treated as the plaintext reporter token');
} else {
    pass('a Travis secure: blob is not treated as a plaintext reporter token');
}

try {
    $committed = committedRepoTokens($root);
    if ($committed === array()) {
        $placeholder = 'PLACEHOLDER_REPO_TOKEN';
        $record = postCoverageReport($root, $placeholder);
        if (!reportCarriesToken($record, $placeholder)) {
            fail('with no committed token, the locked reporter did not POST the placeholder coverage payload to /test_reports');
        } else {
            pass('no committed Code Climate repo token is available for the reporter to POST');
        }
    } else {
        foreach ($committed as $token) {
            $record = postCoverageReport($root, $token['value']);
            $where = $token['file'] . ':' . $token['line'];
            $form = $token['commented'] ? 'commented assignment' : 'assignment';
            if (!reportCarriesToken($record, $token['value'])) {
                fail($where . ' contains a repo token but the locked reporter did not POST it to /test_reports');
                continue;
            }
            fail($where . ' ' . $form . ' is a Code Climate repo token and codeclimate/php-test-reporter posts it as repo_token to /test_reports');
        }
    }
} catch (Exception $exception) {
    $message = $exception->getMessage();
    if (preg_match('/[0-9a-fA-F]{32,}/', $message)) {
        $message = 'reporter path failed and the diagnostic was redacted';
    }
    fail($message);
}

if ($failures > 0) {
    exit(1);
}
exit(0);
