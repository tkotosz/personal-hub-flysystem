<?php

declare(strict_types=1);

namespace Tkotosz\PersonalHubFlysystem\Tests;

use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToWriteFile;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;
use Tkotosz\PersonalHubFlysystem\FilesServiceAdapter;
use Tkotosz\PersonalHubFlysystem\FilesServiceError;
use Tkotosz\PersonalHubFlysystem\Tests\Fake\FakeFilesService;

use function Safe\fclose;
use function Safe\fopen;
use function Safe\fread;
use function Safe\fwrite;
use function Safe\rewind;

/** Tokens and folders as the files service checks them, and large files streamed both ways. */
final class AccessAndStreamingTest extends TestCase
{
    private static function adapter(string $token, string $folder): FilesServiceAdapter
    {
        return new FilesServiceAdapter(HttpClient::create(), FakeFilesService::start()->url, $token, $folder);
    }

    #[Test]
    public function aWrongTokenIsRefused(): void
    {
        $adapter = self::adapter(FakeFilesService::token('wornways', 'another secret'), 'wornways');
        try {
            $adapter->write('a.txt', 'contents', new Config());
            self::fail('written with a wrong token');
        } catch (UnableToWriteFile $error) {
            $cause = $error->getPrevious();
            self::assertInstanceOf(FilesServiceError::class, $cause);
            self::assertSame(401, $cause->getCode());
            self::assertStringContainsString('unauthenticated', $cause->getMessage());
        }
    }

    #[Test]
    public function aServiceStaysInItsOwnFolder(): void
    {
        $adapter = self::adapter(FakeFilesService::token('wornways'), 'notes');
        try {
            $adapter->write('a.txt', 'contents', new Config());
            self::fail('written into another service\'s folder');
        } catch (UnableToWriteFile $error) {
            self::assertSame(403, $error->getPrevious()?->getCode());
        }
    }

    #[Test]
    public function aGrantedFolderCanBeReadButNotWritten(): void
    {
        $owner = new Filesystem(self::adapter(FakeFilesService::token('owner'), 'activities'));
        $owner->write('2026/ride.fit', 'a ride');
        $wornways = new Filesystem(self::adapter(FakeFilesService::token('wornways'), 'activities'));

        self::assertSame('a ride', $wornways->read('2026/ride.fit'));
        self::assertSame(['2026', '2026/ride.fit'], array_map(
            static fn ($item) => $item->path(),
            $wornways->listContents('', true)->sortByPath()->toArray(),
        ));
        $this->expectException(UnableToWriteFile::class);
        $wornways->write('2026/run.fit', 'a run');
    }

    #[Test]
    public function aFileOfAnotherFolderCannotBeRead(): void
    {
        $owner = new Filesystem(self::adapter(FakeFilesService::token('owner'), 'notes'));
        $owner->write('secret.txt', 'not for wornways');
        $this->expectException(UnableToReadFile::class);
        (new Filesystem(self::adapter(FakeFilesService::token('wornways'), 'notes')))->read('secret.txt');
    }

    #[Test]
    public function largeFilesAreStreamedNotHeldInMemory(): void
    {
        $size = 64 * 1024 * 1024;
        $chunk = str_repeat('0123456789abcdef', 4096);
        $source = fopen('php://temp/maxmemory:1048576', 'w+b');
        for ($written = 0; $written < $size; $written += strlen($chunk)) {
            fwrite($source, $chunk);
        }
        rewind($source);
        $files = new Filesystem(self::adapter(FakeFilesService::token('wornways'), 'wornways'));
        $before = memory_get_peak_usage();

        $files->writeStream('big.bin', $source);
        fclose($source);
        $read = 0;
        $stream = $files->readStream('big.bin');
        while (!feof($stream)) {
            $read += strlen(fread($stream, 1024 * 1024));
        }
        fclose($stream);

        self::assertSame($size, $read);
        self::assertSame($size, $files->fileSize('big.bin'));
        self::assertLessThan(
            16 * 1024 * 1024,
            memory_get_peak_usage() - $before,
            'peak memory grew by more than 16 MB',
        );
        $files->delete('big.bin');
    }
}
