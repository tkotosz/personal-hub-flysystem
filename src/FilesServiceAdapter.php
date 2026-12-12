<?php

declare(strict_types=1);

namespace Tkotosz\PersonalHubFlysystem;

use DateTimeZone;
use Generator;
use League\Flysystem\CalculateChecksumFromStream;
use League\Flysystem\ChecksumProvider;
use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\PathPrefixer;
use League\Flysystem\StorageAttributes;
use League\Flysystem\UnableToCheckExistence;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToProvideChecksum;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\Visibility;
use League\MimeTypeDetection\FinfoMimeTypeDetector;
use League\MimeTypeDetection\MimeTypeDetector;
use Safe\DateTimeImmutable;
use Safe\Exceptions\DatetimeException;
use Symfony\Component\HttpClient\Response\StreamWrapper;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Throwable;

use function array_map;
use function explode;
use function get_debug_type;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function is_resource;
use function is_string;
use function json_decode;
use function ltrim;
use function rawurlencode;
use function rtrim;
use function Safe\fstat;
use function Safe\ftell;
use function Safe\json_encode;
use function sprintf;
use function stream_get_meta_data;
use function strtolower;
use function substr;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * Flysystem over personal-hub's files service: its internal HTTP API (personal-hub's
 * `contract/files.md`), with the calling service's `SERVICE_TOKEN`. Paths are relative to one
 * folder: the service's own (its name), or a folder granted to it (`activities`).
 *
 * Every file is private: sharing goes through the shares service, so a public visibility is
 * refused and `visibility()` answers private. Bytes are streamed both ways.
 */
final class FilesServiceAdapter implements FilesystemAdapter, ChecksumProvider
{
    use CalculateChecksumFromStream;

    /** HTTP's date format (`Last-Modified`), always in GMT. */
    private const string HTTP_DATE = 'D, d M Y H:i:s \\G\\M\\T';

    private readonly PathPrefixer $prefixer;
    private readonly string $baseUrl;
    private readonly MimeTypeDetector $mimeTypes;

    /**
     * @param string $baseUrl the files service, `http://files:8080` on the platform network
     * @param string $token the calling service's `SERVICE_TOKEN`
     * @param string $folder the folder the paths are relative to: the service's own (its name) or
     *                       a granted one
     */
    public function __construct(
        private readonly HttpClientInterface $client,
        string $baseUrl,
        private readonly string $token,
        string $folder,
        ?MimeTypeDetector $mimeTypes = null,
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->prefixer = new PathPrefixer(trim($folder, '/'));
        $this->mimeTypes = $mimeTypes ?? new FinfoMimeTypeDetector();
    }

    public function fileExists(string $path): bool
    {
        try {
            $status = $this->request('HEAD', '/files/' . $this->encodedPath($path))->getStatusCode();
        } catch (Throwable $error) {
            throw UnableToCheckExistence::forLocation($path, $error);
        }
        return match ($status) {
            200 => true,
            404, 409 => false,
            default => throw UnableToCheckExistence::forLocation($path, FilesServiceError::status($status)),
        };
    }

    public function directoryExists(string $path): bool
    {
        try {
            $status = $this->request('HEAD', '/directories/' . $this->encodedPath($path))->getStatusCode();
        } catch (Throwable $error) {
            throw UnableToCheckExistence::forLocation($path, $error);
        }
        return match ($status) {
            200 => true,
            404, 409 => false,
            default => throw UnableToCheckExistence::forLocation($path, FilesServiceError::status($status)),
        };
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $this->upload($path, $contents, $this->mimeTypes->detectMimeType($path, $contents), $config);
    }

    /** @param resource $contents */
    public function writeStream(string $path, $contents, Config $config): void
    {
        $this->upload($path, $contents, $this->mimeTypes->detectMimeTypeFromPath($path), $config);
    }

    public function read(string $path): string
    {
        $response = $this->download($path);
        try {
            return $response->getContent();
        } catch (ExceptionInterface $error) {
            throw UnableToReadFile::fromLocation($path, $error->getMessage(), $error);
        }
    }

    /** @return resource */
    public function readStream(string $path)
    {
        $response = $this->download($path);
        try {
            return StreamWrapper::createResource($response, $this->client);
        } catch (ExceptionInterface $error) {
            throw UnableToReadFile::fromLocation($path, $error->getMessage(), $error);
        }
    }

    /** A file that is not there is already deleted. */
    public function delete(string $path): void
    {
        try {
            $status = $this->request('DELETE', '/files/' . $this->encodedPath($path))->getStatusCode();
        } catch (Throwable $error) {
            throw UnableToDeleteFile::atLocation($path, $error->getMessage(), $error);
        }
        if (!in_array($status, [204, 404], true)) {
            $error = FilesServiceError::status($status);
            throw UnableToDeleteFile::atLocation($path, $error->getMessage(), $error);
        }
    }

    public function deleteDirectory(string $path): void
    {
        try {
            $status = $this->request('DELETE', '/directories/' . $this->encodedPath($path))->getStatusCode();
        } catch (Throwable $error) {
            throw UnableToDeleteDirectory::atLocation($path, $error->getMessage(), $error);
        }
        if (!in_array($status, [204, 404], true)) {
            $error = FilesServiceError::status($status);
            throw UnableToDeleteDirectory::atLocation($path, $error->getMessage(), $error);
        }
    }

    public function createDirectory(string $path, Config $config): void
    {
        try {
            $status = $this->request('PUT', '/directories/' . $this->encodedPath($path))->getStatusCode();
        } catch (Throwable $error) {
            throw UnableToCreateDirectory::dueToFailure($path, $error);
        }
        if (!in_array($status, [200, 201], true)) {
            throw UnableToCreateDirectory::dueToFailure($path, FilesServiceError::status($status));
        }
    }

    /** Every file is private; a file is made public through the shares service instead. */
    public function setVisibility(string $path, string $visibility): void
    {
        throw UnableToSetVisibility::atLocation(
            $path,
            'files of personal-hub are private; share a file through the shares service',
        );
    }

    public function visibility(string $path): FileAttributes
    {
        $this->metadata($path, FileAttributes::ATTRIBUTE_VISIBILITY);
        return new FileAttributes($path, null, Visibility::PRIVATE);
    }

    /** A file stored without a recognizable type (`application/octet-stream`) has none. */
    public function mimeType(string $path): FileAttributes
    {
        $attributes = $this->metadata($path, FileAttributes::ATTRIBUTE_MIME_TYPE);
        if ($attributes->mimeType() === null || $attributes->mimeType() === 'application/octet-stream') {
            throw UnableToRetrieveMetadata::mimeType($path, 'the file has no known media type');
        }
        return $attributes;
    }

    public function lastModified(string $path): FileAttributes
    {
        return $this->metadata($path, FileAttributes::ATTRIBUTE_LAST_MODIFIED);
    }

    public function fileSize(string $path): FileAttributes
    {
        return $this->metadata($path, FileAttributes::ATTRIBUTE_FILE_SIZE);
    }

    /** @return iterable<StorageAttributes> */
    public function listContents(string $path, bool $deep): iterable
    {
        return $this->list(trim($path, '/'), $deep);
    }

    /**
     * Moving onto an existing file replaces it, as Flysystem expects: the files service refuses
     * that (409), so the file there is deleted first.
     */
    public function move(string $source, string $destination, Config $config): void
    {
        if (trim($source, '/') === trim($destination, '/')) {
            if (!$this->fileExists($source)) {
                throw UnableToMoveFile::fromLocationTo($source, $destination);
            }
            return;
        }
        try {
            $this->transfer('/move', $source, $destination);
        } catch (Throwable $error) {
            throw UnableToMoveFile::fromLocationTo($source, $destination, $error);
        }
    }

    /** Copying onto an existing file replaces it, as for move(). */
    public function copy(string $source, string $destination, Config $config): void
    {
        if (trim($source, '/') === trim($destination, '/')) {
            if (!$this->fileExists($source)) {
                throw UnableToCopyFile::fromLocationTo($source, $destination);
            }
            return;
        }
        try {
            $this->transfer('/copy', $source, $destination);
        } catch (Throwable $error) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $error);
        }
    }

    /**
     * SHA-256 comes from the files service (it keeps every file's); other algorithms (`md5`,
     * Flysystem's default) are computed by reading the file.
     */
    public function checksum(string $path, Config $config): string
    {
        $algorithm = $config->get('checksum_algo', 'md5');
        if ($algorithm === 'sha256') {
            try {
                $response = $this->request('HEAD', '/files/' . $this->encodedPath($path));
                $status = $response->getStatusCode();
                $etag = $response->getHeaders(false)['etag'][0] ?? null;
            } catch (Throwable $error) {
                throw new UnableToProvideChecksum($error->getMessage(), $path, $error);
            }
            if ($status !== 200 || $etag === null) {
                $error = FilesServiceError::status($status);
                throw new UnableToProvideChecksum($error->getMessage(), $path, $error);
            }
            return trim($etag, '"');
        }
        try {
            return $this->calculateChecksumFromStream($path, $config);
        } catch (UnableToReadFile $error) {
            throw new UnableToProvideChecksum($error->reason(), $path, $error);
        }
    }

    /** @param string|resource $contents */
    private function upload(string $path, $contents, ?string $mimeType, Config $config): void
    {
        if ($config->get(Config::OPTION_VISIBILITY, Visibility::PRIVATE) !== Visibility::PRIVATE) {
            throw UnableToWriteFile::atLocation(
                $path,
                'files of personal-hub are private; share a file through the shares service',
            );
        }
        $headers = ['content-type' => $config->get('mimetype', $mimeType ?? 'application/octet-stream')];
        $size = $this->sizeOf($contents);
        if ($size !== null) {
            $headers['content-length'] = (string) $size;
        }
        try {
            $response = $this->request('PUT', '/files/' . $this->encodedPath($path), [
                'headers' => $headers,
                'body' => $contents,
            ]);
            $status = $response->getStatusCode();
        } catch (Throwable $error) {
            throw UnableToWriteFile::atLocation($path, $error->getMessage(), $error);
        }
        if (!in_array($status, [200, 201], true)) {
            $error = $this->errorOf($response);
            throw UnableToWriteFile::atLocation($path, $error->getMessage(), $error);
        }
    }

    /**
     * The length of a string, or of a seekable stream from its position, so the files service
     * gets a Content-Length; null for a stream of unknown length (sent chunked).
     *
     * @param string|resource $contents
     */
    private function sizeOf($contents): ?int
    {
        if (is_string($contents)) {
            return strlen($contents);
        }
        if (!is_resource($contents) || stream_get_meta_data($contents)['seekable'] !== true) {
            return null;
        }
        return fstat($contents)['size'] - ftell($contents);
    }

    private function download(string $path): ResponseInterface
    {
        try {
            $response = $this->request('GET', '/files/' . $this->encodedPath($path));
            $status = $response->getStatusCode();
        } catch (Throwable $error) {
            throw UnableToReadFile::fromLocation($path, $error->getMessage(), $error);
        }
        if ($status !== 200) {
            $error = $this->errorOf($response);
            throw UnableToReadFile::fromLocation($path, $error->getMessage(), $error);
        }
        return $response;
    }

    private function metadata(string $path, string $type): FileAttributes
    {
        try {
            $response = $this->request('HEAD', '/files/' . $this->encodedPath($path));
            $status = $response->getStatusCode();
            $headers = $response->getHeaders(false);
        } catch (Throwable $error) {
            throw UnableToRetrieveMetadata::create($path, $type, $error->getMessage(), $error);
        }
        if ($status !== 200) {
            $error = FilesServiceError::status($status);
            throw UnableToRetrieveMetadata::create($path, $type, $error->getMessage(), $error);
        }
        $modified = null;
        if (isset($headers['last-modified'][0])) {
            try {
                $modified = DateTimeImmutable::createFromFormat(
                    self::HTTP_DATE,
                    $headers['last-modified'][0],
                    new DateTimeZone('UTC'),
                );
            } catch (DatetimeException) {
                // an unreadable date is left out
            }
        }
        $mimeType = isset($headers['content-type'][0]) ? explode(';', $headers['content-type'][0])[0] : null;
        return new FileAttributes(
            $path,
            isset($headers['content-length'][0]) ? (int) $headers['content-length'][0] : null,
            Visibility::PRIVATE,
            $modified?->getTimestamp(),
            $mimeType,
        );
    }

    /** @return Generator<StorageAttributes> */
    private function list(string $path, bool $deep): Generator
    {
        $directory = $this->prefixer->prefixPath($path);
        $cursor = null;
        do {
            $query = ['deep' => $deep ? 'true' : 'false', 'limit' => '1000'];
            if ($cursor !== null) {
                $query['after'] = $cursor;
            }
            try {
                $response = $this->request('GET', '/list/' . $this->encodedPrefixed($directory), ['query' => $query]);
                $status = $response->getStatusCode();
            } catch (Throwable $error) {
                throw UnableToListContents::atLocation($path, $deep, $error);
            }
            if ($status === 404) {
                return;
            }
            if ($status !== 200) {
                throw UnableToListContents::atLocation($path, $deep, $this->errorOf($response));
            }
            try {
                $page = $this->json($response->getContent());
            } catch (Throwable $error) {
                throw UnableToListContents::atLocation($path, $deep, $error);
            }
            $items = $page['items'] ?? [];
            if (!is_array($items)) {
                throw UnableToListContents::atLocation($path, $deep, FilesServiceError::malformed('items'));
            }
            foreach ($items as $item) {
                yield $this->attributesOf($item);
            }
            $next = $page['next'] ?? null;
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);
    }

    private function attributesOf(mixed $item): StorageAttributes
    {
        if (!is_array($item) || !is_string($item['path'] ?? null)) {
            throw FilesServiceError::malformed('a listing item');
        }
        $path = $this->prefixer->stripPrefix($item['path']);
        if (($item['type'] ?? null) === 'directory') {
            return new DirectoryAttributes($path);
        }
        $updated = is_string($item['updatedAt'] ?? null) ? new DateTimeImmutable($item['updatedAt']) : null;
        return new FileAttributes(
            $path,
            is_int($item['size'] ?? null) ? $item['size'] : null,
            Visibility::PRIVATE,
            $updated?->getTimestamp(),
            is_string($item['mediaType'] ?? null) ? $item['mediaType'] : null,
        );
    }

    /** `/move` or `/copy`; a file already at the destination is deleted first and the call repeated. */
    private function transfer(string $endpoint, string $source, string $destination): void
    {
        $body = json_encode([
            'from' => $this->prefixer->prefixPath($source),
            'to' => $this->prefixer->prefixPath($destination),
        ], JSON_THROW_ON_ERROR);
        $send = fn (): ResponseInterface => $this->request('POST', $endpoint, [
            'headers' => ['content-type' => 'application/json'],
            'body' => $body,
        ]);
        $response = $send();
        if ($response->getStatusCode() === 409) {
            $this->delete($destination);
            $response = $send();
        }
        if ($response->getStatusCode() !== 200) {
            throw $this->errorOf($response);
        }
    }

    /** @param array<string, mixed> $options */
    private function request(string $method, string $path, array $options = []): ResponseInterface
    {
        $options['auth_bearer'] = $this->token;
        return $this->client->request($method, $this->baseUrl . $path, $options);
    }

    private function encodedPath(string $path): string
    {
        return $this->encodedPrefixed($this->prefixer->prefixPath(ltrim($path, '/')));
    }

    private function encodedPrefixed(string $path): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', trim($path, '/'))));
    }

    private function errorOf(ResponseInterface $response): FilesServiceError
    {
        try {
            $body = $this->json($response->getContent(false));
            return FilesServiceError::answer(
                $response->getStatusCode(),
                is_string($body['error'] ?? null) ? $body['error'] : null,
                is_string($body['message'] ?? null) ? $body['message'] : null,
            );
        } catch (Throwable) {
            return FilesServiceError::status($response->getStatusCode());
        }
    }

    /** @return array<mixed> */
    private function json(string $text): array
    {
        $value = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($value)) {
            throw FilesServiceError::malformed(get_debug_type($value));
        }
        return $value;
    }
}
