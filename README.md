# tkotosz/personal-hub-flysystem

[![License](https://poser.pugx.org/tkotosz/personal-hub-flysystem/license)](https://packagist.org/packages/tkotosz/personal-hub-flysystem)
[![Latest Stable Version](https://poser.pugx.org/tkotosz/personal-hub-flysystem/version)](https://packagist.org/packages/tkotosz/personal-hub-flysystem)
[![CI](https://github.com/tkotosz/personal-hub-flysystem/actions/workflows/ci.yml/badge.svg)](https://github.com/tkotosz/personal-hub-flysystem/actions/workflows/ci.yml)

A [Flysystem](https://flysystem.thephpleague.com/) adapter for
[personal-hub](https://github.com/tkotosz/personal-hub)'s files service: a PHP service of the
platform keeps its files through Flysystem's `Filesystem`, as it would with any other storage,
and its tests swap in Flysystem's in-memory or local adapter.

It talks to the files service's internal HTTP API (personal-hub's `contract/files.md`) with the
service's `SERVICE_TOKEN`, and streams the bytes both ways: a large file is never held in
memory. It needs `league/flysystem` and a Symfony HTTP client (`symfony/http-client`, or any
implementation of `symfony/http-client-contracts`).

```sh
composer require tkotosz/personal-hub-flysystem symfony/http-client
```

PHP 8.4 or later.

## Usage

```php
<?php

use League\Flysystem\Filesystem;
use Symfony\Component\HttpClient\HttpClient;
use Tkotosz\PersonalHubFlysystem\FilesServiceAdapter;

$files = new Filesystem(new FilesServiceAdapter(
    HttpClient::create(),
    (string) getenv('FILES_URL'),     // http://files:8080 on the platform's network
    (string) getenv('SERVICE_TOKEN'), // written into the service's env file by bin/add-service
    'wornways',                       // the folder: the service's own (its name), or a granted one
));

$files->write('videos/hello.txt', 'Hello, files!');
echo $files->read('videos/hello.txt'), "\n";
// Hello, files!
echo $files->mimeType('videos/hello.txt'), "\n";
// text/plain
```

- **Folders:** a service reads and writes its own folder (named after the service), and reads
  or writes the folders its labels grant (`personal-hub.files.read=activities`). One adapter
  works in one folder; a service using two folders makes two filesystems.
- **Private only:** every file of personal-hub is private. Writing with the `public` visibility
  and `setVisibility()` are refused (`UnableToWriteFile`, `UnableToSetVisibility`), and
  `visibility()` answers `private`. A file is made public through personal-hub's shares
  service.
- **Media types** are detected from the path and the contents when writing (a stream: from the
  path), or taken from the `mimetype` option; a file without a known type has none
  (`UnableToRetrieveMetadata` from `mimeType()`).
- **Checksums:** `sha256` comes from the files service, which keeps every file's; other
  algorithms (Flysystem's default, `md5`) are computed by reading the file.
- **Moving or copying onto an existing file replaces it**, as Flysystem expects.
- Errors are Flysystem's exceptions; the answer of the files service, when there was one, is
  their previous exception (`FilesServiceError`, its status as the code).

## Development

```sh
composer install
vendor/bin/phpunit                 # the tests, and the README's example
vendor/bin/phpstan analyse         # level max, strict rules
vendor/bin/phpcs                   # code style (PSR-12, classes imported with use); vendor/bin/phpcbf fixes it
```

The tests run Flysystem's own adapter test suite against a stand-in for the files service
(`tests/Fake/`, on PHP's built-in server, ports from 58200). Against a real files service:
`FILES_TEST_URL=<its address> FILES_TEST_SECRET=<its SERVICE_TOKEN_SECRET> vendor/bin/phpunit`
(it must grant `wornways` read access to `activities`).

## License

MIT, see `LICENSE`.
