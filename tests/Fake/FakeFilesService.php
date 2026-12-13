<?php

declare(strict_types=1);

namespace Tkotosz\PersonalHubFlysystem\Tests\Fake;

use RuntimeException;
use Safe\Exceptions\NetworkException;

use function Safe\fclose;
use function Safe\fsockopen;
use function Safe\json_encode;
use function Safe\mkdir;
use function Safe\proc_open;
use function Safe\tempnam;
use function Safe\unlink;

/**
 * Runs tests/Fake/files-service.php under PHP's built-in server (a few workers, so a stream
 * still being read does not block the next request), on the first free port from 58200 (the
 * range this package's tests use), with a fresh storage folder.
 *
 * With FILES_TEST_URL (and FILES_TEST_SECRET, its SERVICE_TOKEN_SECRET) set, the tests run
 * against that files service instead, a real one: it must grant what GRANTS says.
 */
final class FakeFilesService
{
    public const string SECRET = 'test-secret-for-the-fake-files-service';

    /** What the labels would grant: wornways may read `activities`, shares every folder. */
    public const array GRANTS = ['wornways' => ['read' => ['activities']], 'shares' => ['read' => ['*']]];

    private static ?self $running = null;

    /** @param ?resource $process */
    private function __construct(public readonly string $url, private $process)
    {
    }

    /** The one fake service of a test run, started on first use and stopped when PHP exits. */
    public static function start(): self
    {
        if (self::$running !== null) {
            return self::$running;
        }
        $real = getenv('FILES_TEST_URL');
        if (is_string($real) && $real !== '') {
            return self::$running = new self($real, null);
        }
        $root = tempnam(sys_get_temp_dir(), 'fake-files');
        unlink($root);
        mkdir($root);
        for ($port = 58200; $port < 58300; $port++) {
            if (self::answers($port)) {
                continue;
            }
            // `exec`: the shell becomes the server, so stopping the process stops the server
            $process = proc_open(
                sprintf(
                    // PHP 8.6's built-in server refuses bodies over post_max_size (413); the
                    // streaming test sends 64 MB
                    'exec %s -d post_max_size=512M -S 127.0.0.1:%d %s',
                    escapeshellarg(PHP_BINARY),
                    $port,
                    escapeshellarg(__DIR__ . '/files-service.php'),
                ),
                [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['file', '/dev/null', 'w'],
                    2 => ['file', '/dev/null', 'w'],
                ],
                $pipes,
                null,
                [
                    'FAKE_ROOT' => $root,
                    'FAKE_SECRET' => self::SECRET,
                    'FAKE_GRANTS' => json_encode(self::GRANTS),
                    'PHP_CLI_SERVER_WORKERS' => '4',
                ],
            );
            for ($try = 0; $try < 50; $try++) {
                if (self::answers($port)) {
                    self::$running = new self("http://127.0.0.1:$port", $process);
                    register_shutdown_function(self::$running->stop(...));
                    return self::$running;
                }
                usleep(100_000);
            }
            proc_terminate($process);
        }
        throw new RuntimeException('no free port for the fake files service in 58200-58299');
    }

    /** A token as personal-hub's bin/add-service writes it: `<caller>.<signature>`. */
    public static function token(string $caller, ?string $secret = null): string
    {
        $secret ??= is_string(getenv('FILES_TEST_SECRET')) ? (string) getenv('FILES_TEST_SECRET') : self::SECRET;
        $signature = hash_hmac('sha256', 'personal-hub:' . $caller, $secret, true);
        return $caller . '.' . rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }

    public function stop(): void
    {
        if ($this->process !== null) {
            proc_terminate($this->process);
        }
    }

    /** @phpstan-impure the server may start answering between two calls */
    private static function answers(int $port): bool
    {
        try {
            // `@`: a refused connection is the expected answer here, not a warning
            fclose(@fsockopen('127.0.0.1', $port, $code, $message, 0.1));
            return true;
        } catch (NetworkException) {
            return false;
        }
    }
}
