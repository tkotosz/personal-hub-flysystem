<?php

declare(strict_types=1);

namespace Tkotosz\PersonalHubFlysystem;

use Generator;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

use function in_array;
use function is_array;
use function Safe\fopen;
use function Safe\stream_wrapper_register;
use function stream_context_create;
use function stream_context_get_options;
use function stream_get_wrappers;
use function stream_set_chunk_size;
use function strlen;
use function substr;
use function trigger_error;

use const E_USER_WARNING;
use const SEEK_SET;

/**
 * An HTTP response as a PHP stream that holds one piece of it at a time. Symfony's own
 * `StreamWrapper` asks the client anew for each read, which takes in several pieces and gives one:
 * from a server faster than the reader, the rest piles up until the memory is full.
 *
 * It is read from start to end; a connection that breaks is a warning and the end of the stream.
 *
 * @internal
 */
final class ResponseStream
{
    private const string SCHEME = 'personal-hub-response';

    private const int CHUNK = 65536;

    /** @var resource|null set by PHP */
    public $context;

    /** @var Generator<int, string> */
    private Generator $pieces;

    private string $piece = '';

    private int $given = 0;

    private int $position = 0;

    private bool $hasStarted = false;

    private bool $hasEnded = false;

    /** @return resource */
    public static function of(HttpClientInterface $client, ResponseInterface $response)
    {
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
        $context = stream_context_create([self::SCHEME => ['pieces' => self::pieces($client, $response)]]);
        $stream = fopen(self::SCHEME . '://', 'rb', false, $context);
        stream_set_chunk_size($stream, self::CHUNK);

        return $stream;
    }

    // phpcs:disable PSR1.Methods.CamelCapsMethodName -- PHP calls a stream's methods by these names

    public function stream_open(): bool
    {
        $options = $this->context === null ? null : stream_context_get_options($this->context)[self::SCHEME] ?? null;
        $pieces = is_array($options) ? $options['pieces'] ?? null : null;
        if (!$pieces instanceof Generator) {
            return false;
        }
        /** @var Generator<int, string> $pieces */
        $this->pieces = $pieces;

        return true;
    }

    public function stream_read(int $count): string|false
    {
        if ($this->given >= strlen($this->piece)) {
            try {
                $this->piece = $this->nextPiece();
            } catch (ExceptionInterface $error) {
                $this->hasEnded = true;
                trigger_error($error->getMessage(), E_USER_WARNING);

                return false;
            }
            $this->given = 0;
        }
        $data = substr($this->piece, $this->given, $count);
        $this->given += strlen($data);
        $this->position += strlen($data);

        return $data;
    }

    public function stream_eof(): bool
    {
        return $this->hasEnded;
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    /** Only to where it is already. */
    public function stream_seek(int $offset, int $whence): bool
    {
        return $whence === SEEK_SET && $offset === $this->position;
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return [];
    }

    public function stream_set_option(): bool
    {
        return false;
    }

    // phpcs:enable

    /** Empty at the end. The next one is asked for only when this one is used up. */
    private function nextPiece(): string
    {
        if ($this->hasStarted) {
            $this->pieces->next();
        }
        $this->hasStarted = true;
        $this->hasEnded = !$this->pieces->valid();

        return $this->hasEnded ? '' : $this->pieces->current();
    }

    /** @return Generator<int, string> */
    private static function pieces(HttpClientInterface $client, ResponseInterface $response): Generator
    {
        foreach ($client->stream($response) as $chunk) {
            $content = $chunk->getContent();
            if ($content !== '') {
                yield $content;
            }
        }
    }
}
