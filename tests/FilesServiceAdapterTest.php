<?php

declare(strict_types=1);

namespace Tkotosz\PersonalHubFlysystem\Tests;

use League\Flysystem\AdapterTestUtilities\FilesystemAdapterTestCase;
use League\Flysystem\Config;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\Visibility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpClient\HttpClient;
use Tkotosz\PersonalHubFlysystem\FilesServiceAdapter;
use Tkotosz\PersonalHubFlysystem\Tests\Fake\FakeFilesService;

use function Safe\fclose;
use function Safe\fopen;
use function Safe\fwrite;
use function Safe\rewind;

/**
 * Flysystem's own adapter test suite against the files service's HTTP API (the fake one,
 * tests/Fake). The suite marks its tests with `@test` doc comments, which PHPUnit 13 no
 * longer reads, so each one it runs is listed here with #[Test]; the ones left out, and why,
 * are at the end.
 */
final class FilesServiceAdapterTest extends FilesystemAdapterTestCase
{
    protected static function createFilesystemAdapter(): FilesystemAdapter
    {
        $service = FakeFilesService::start();
        return new FilesServiceAdapter(
            HttpClient::create(),
            $service->url,
            FakeFilesService::token('wornways'),
            'wornways',
        );
    }

    /** The suite's own cleanup is an `@after` doc comment too. */
    protected function tearDown(): void
    {
        $this->cleanupAdapter();
        parent::tearDown();
    }

    #[Test] public function writingAndReadingWithString(): void
    {
        $this->writing_and_reading_with_string();
    }
    #[Test] public function writingAnEmptyStream(): void
    {
        $this->writing_a_file_with_an_empty_stream();
    }
    #[Test] public function listingADirectoryNamed0(): void
    {
        $this->listing_a_directory_named_0();
    }
    #[Test] public function readingAFile(): void
    {
        $this->reading_a_file();
    }
    #[Test] public function readingAFileWithAStream(): void
    {
        $this->reading_a_file_with_a_stream();
    }
    #[Test] public function aFileExistsOnlyWhenWrittenAndNotDeleted(): void
    {
        $this->a_file_exists_only_when_it_is_written_and_not_deleted();
    }
    #[Test] public function listingContentsShallow(): void
    {
        $this->listing_contents_shallow();
    }
    #[Test] public function checkingANonExistingDirectory(): void
    {
        $this->checking_if_a_non_existing_directory_exists();
    }
    #[Test] public function directoryExistsAfterWritingAFile(): void
    {
        $this->checking_if_a_directory_exists_after_writing_a_file();
    }
    #[Test] public function directoryExistsAfterCreatingIt(): void
    {
        $this->checking_if_a_directory_exists_after_creating_it();
    }
    #[Test] public function listingContentsRecursive(): void
    {
        $this->listing_contents_recursive();
    }
    #[Test] public function fetchingFileSize(): void
    {
        $this->fetching_file_size();
    }
    #[Test] public function fetchingFileSizeOfADirectory(): void
    {
        $this->fetching_file_size_of_a_directory();
    }
    #[Test] public function fetchingFileSizeOfANonExistingFile(): void
    {
        $this->fetching_file_size_of_non_existing_file();
    }
    #[Test] public function fetchingLastModifiedOfANonExistingFile(): void
    {
        $this->fetching_last_modified_of_non_existing_file();
    }
    #[Test] public function fetchingVisibilityOfANonExistingFile(): void
    {
        $this->fetching_visibility_of_non_existing_file();
    }
    #[Test] public function fetchingTheMimeTypeOfAnSvgFile(): void
    {
        $this->fetching_the_mime_type_of_an_svg_file();
    }
    #[Test] public function fetchingTheMimeTypeOfANonExistingFile(): void
    {
        $this->fetching_mime_type_of_non_existing_file();
    }
    #[Test] public function fetchingAnUnknownMimeType(): void
    {
        $this->fetching_unknown_mime_type_of_a_file();
    }
    #[Test] public function listingATopLevelDirectory(): void
    {
        $this->listing_a_toplevel_directory();
    }
    #[Test] public function writingAndReadingWithStreams(): void
    {
        $this->writing_and_reading_with_streams();
    }
    #[Test] public function settingVisibilityOnAFileThatDoesNotExist(): void
    {
        $this->setting_visibility_on_a_file_that_does_not_exist();
    }
    #[Test] public function copyingAFileThatDoesNotExist(): void
    {
        $this->copying_a_file_that_does_not_exist();
    }
    #[Test] public function fileExistsOnADirectoryIsFalse(): void
    {
        $this->file_exists_on_directory_is_false();
    }
    #[Test] public function directoryExistsOnAFileIsFalse(): void
    {
        $this->directory_exists_on_file_is_false();
    }
    #[Test] public function readingAFileThatDoesNotExist(): void
    {
        $this->reading_a_file_that_does_not_exist();
    }
    #[Test] public function movingAFileThatDoesNotExist(): void
    {
        $this->moving_a_file_that_does_not_exist();
    }
    #[Test] public function deletingANonExistingFile(): void
    {
        $this->trying_to_delete_a_non_existing_file();
    }
    #[Test] public function checkingIfFilesExist(): void
    {
        $this->checking_if_files_exist();
    }
    #[Test] public function fetchingLastModified(): void
    {
        $this->fetching_last_modified();
    }
    #[Test] public function failingToReadANonExistingFileIntoAStream(): void
    {
        $this->failing_to_read_a_non_existing_file_into_a_stream();
    }
    #[Test] public function failingToReadANonExistingFile(): void
    {
        $this->failing_to_read_a_non_existing_file();
    }
    #[Test] public function creatingADirectory(): void
    {
        $this->creating_a_directory();
    }
    #[Test] public function copyingAFileWithCollision(): void
    {
        $this->copying_a_file_with_collision();
    }
    #[Test] public function movingAFileWithCollision(): void
    {
        $this->moving_a_file_with_collision();
    }
    #[Test] public function copyingAFileWithTheSameDestination(): void
    {
        $this->copying_a_file_with_same_destination();
    }
    #[Test] public function movingAFileWithTheSameDestination(): void
    {
        $this->moving_a_file_with_same_destination();
    }
    #[Test] public function checksum(): void
    {
        $this->get_checksum();
    }
    #[Test] public function noChecksumForANonExistingFile(): void
    {
        $this->cannot_get_checksum_for_non_existent_file();
    }
    #[Test] public function noChecksumForADirectory(): void
    {
        $this->cannot_get_checksum_for_directory();
    }

    #[Test]
    #[DataProvider('filenameProvider')]
    public function writingAndReadingFilesWithSpecialPaths(string $path): void
    {
        $this->writing_and_reading_files_with_special_path($path);
    }

    /*
     * Left out of the suite, and replaced below:
     * - writing_a_file_with_a_stream, overwriting_a_file, setting_visibility, copying_a_file,
     *   copying_a_file_again, moving_a_file: they write files as public, or expect a copy to stay public. Every file
     *   of personal-hub is private (sharing goes through the shares service), so a public
     *   visibility is refused.
     * - generating_a_public_url, generating_a_temporary_url: the adapter offers no URLs (they
     *   skip themselves anyway).
     */

    #[Test]
    public function aPublicVisibilityIsRefused(): void
    {
        $this->expectException(UnableToWriteFile::class);
        $this->adapter()->write('path.txt', 'contents', new Config([Config::OPTION_VISIBILITY => Visibility::PUBLIC]));
    }

    #[Test]
    public function settingAVisibilityIsRefused(): void
    {
        $this->givenWeHaveAnExistingFile('path.txt');
        self::assertSame(Visibility::PRIVATE, $this->adapter()->visibility('path.txt')->visibility());
        $this->expectException(UnableToSetVisibility::class);
        $this->adapter()->setVisibility('path.txt', Visibility::PRIVATE);
    }

    #[Test]
    public function writingAFileWithAStream(): void
    {
        $stream = $this->streamWith('contents');
        $this->adapter()->writeStream('path.txt', $stream, new Config());
        fclose($stream);
        self::assertTrue($this->adapter()->fileExists('path.txt'));
    }

    #[Test]
    public function overwritingAFile(): void
    {
        $this->givenWeHaveAnExistingFile('path.txt', 'contents');
        $private = new Config([Config::OPTION_VISIBILITY => Visibility::PRIVATE]);
        $this->adapter()->write('path.txt', 'new contents', $private);

        self::assertSame('new contents', $this->adapter()->read('path.txt'));
        self::assertSame(Visibility::PRIVATE, $this->adapter()->visibility('path.txt')->visibility());
    }

    #[Test]
    public function copyingAFile(): void
    {
        $adapter = $this->adapter();
        $adapter->write('source.txt', 'contents to be copied', new Config());
        $adapter->copy('source.txt', 'destination.txt', new Config());
        $adapter->copy('source.txt', 'destination.txt', new Config());

        self::assertTrue($adapter->fileExists('source.txt'));
        self::assertSame('text/plain', $adapter->mimeType('destination.txt')->mimeType());
        self::assertSame('contents to be copied', $adapter->read('destination.txt'));
    }

    #[Test]
    public function movingAFile(): void
    {
        $adapter = $this->adapter();
        $adapter->write('source.txt', 'contents to be moved', new Config());
        $adapter->move('source.txt', 'destination.txt', new Config());

        self::assertFalse($adapter->fileExists('source.txt'));
        self::assertSame('text/plain', $adapter->mimeType('destination.txt')->mimeType());
        self::assertSame('contents to be moved', $adapter->read('destination.txt'));
    }

    /** @return resource */
    private function streamWith(string $contents)
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $contents);
        rewind($stream);
        return $stream;
    }
}
