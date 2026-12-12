<?php

declare(strict_types=1);

namespace Tkotosz\PersonalHubFlysystem;

use RuntimeException;

use function sprintf;

/** An answer of the files service other than the one expected; the cause of Flysystem's exceptions. */
final class FilesServiceError extends RuntimeException
{
    public static function status(int $status): self
    {
        return new self(sprintf('the files service answered %d', $status), $status);
    }

    public static function answer(int $status, ?string $code, ?string $message): self
    {
        return new self(
            sprintf('the files service answered %d %s: %s', $status, $code ?? '-', $message ?? ''),
            $status,
        );
    }

    public static function malformed(string $what): self
    {
        return new self(sprintf('the files service answered with an unexpected %s', $what));
    }
}
