<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Eyp\Archive\ArchiveException;
use Eyp\Archive\ArchiveInspector;
use Eyp\Archive\ArchiveLimits;

function expectFailure(callable $callback, string $message): void
{
    try {
        $callback();
    } catch (ArchiveException $exception) {
        if (!str_contains($exception->getMessage(), $message)) {
            throw new RuntimeException('Unexpected error: ' . $exception->getMessage(), previous: $exception);
        }

        return;
    }

    throw new RuntimeException('Expected an archive exception containing: ' . $message);
}

function withArchive(callable $create, callable $test): void
{
    $path = tempnam(sys_get_temp_dir(), 'eyp-test-');
    if ($path === false) {
        throw new RuntimeException('Cannot create temporary archive.');
    }

    try {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot open temporary archive.');
        }
        $create($zip);
        if (!$zip->close()) {
            throw new RuntimeException('Cannot write temporary archive.');
        }
        $test($path);
    } finally {
        if (file_exists($path)) {
            unlink($path);
        }
    }
}

withArchive(
    static function (ZipArchive $zip): void {
        $zip->addFromString('Ustveri/Ustveri.xml', '<test/>');
        $zip->addFromString('Ekler/test.txt', 'abc');
    },
    static function (string $path): void {
        $entries = (new ArchiveInspector())->inspect($path);
        if (count($entries) !== 2 || $entries[0]->name !== 'Ustveri/Ustveri.xml' || $entries[0]->size !== 7) {
            throw new RuntimeException('Archive entries were not inspected correctly.');
        }
        expectFailure(
            static fn () => (new ArchiveInspector(new ArchiveLimits(maxEntries: 1)))->inspect($path),
            'entry count',
        );
        expectFailure(
            static fn () => (new ArchiveInspector(new ArchiveLimits(maxEntryBytes: 6)))->inspect($path),
            'size limit',
        );
        expectFailure(
            static fn () => (new ArchiveInspector(new ArchiveLimits(maxTotalBytes: 9)))->inspect($path),
            'total uncompressed',
        );
        expectFailure(
            static fn () => (new ArchiveInspector(new ArchiveLimits(maxArchiveBytes: 1)))->inspect($path),
            'archive size',
        );
    },
);

foreach (['../outside.txt', '/absolute.txt', 'folder\\file', 'folder/%2e%2e/file', 'folder//file'] as $name) {
    withArchive(
        static fn (ZipArchive $zip) => $zip->addFromString($name, 'content'),
        static fn (string $path) => expectFailure(
            static fn () => (new ArchiveInspector())->inspect($path),
            'Unsafe ZIP entry',
        ),
    );
}

withArchive(
    static function (ZipArchive $zip): void {
        $zip->addFromString('link', 'target');
        $zip->setExternalAttributesName('link', ZipArchive::OPSYS_UNIX, 0120777 << 16);
    },
    static fn (string $path) => expectFailure(
        static fn () => (new ArchiveInspector())->inspect($path),
        'Symbolic links',
    ),
);

withArchive(
    static fn (ZipArchive $zip) => $zip->addFromString('large.txt', str_repeat('a', 10000)),
    static fn (string $path) => expectFailure(
        static fn () => (new ArchiveInspector(new ArchiveLimits(maxCompressionRatio: 2)))->inspect($path),
        'compression ratio',
    ),
);

withArchive(
    static function (ZipArchive $zip): void {
        $zip->addFromString('secret.txt', 'content');
        if (!$zip->setEncryptionName('secret.txt', ZipArchive::EM_AES_256, 'test-password')) {
            throw new RuntimeException('Cannot create encrypted test entry.');
        }
    },
    static fn (string $path) => expectFailure(
        static fn () => (new ArchiveInspector())->inspect($path),
        'ZIP-encrypted',
    ),
);

try {
    new ArchiveLimits(maxEntries: 0);
    throw new RuntimeException('Expected invalid limits to be rejected.');
} catch (InvalidArgumentException) {
}

expectFailure(
    static fn () => (new ArchiveInspector())->inspect(__DIR__ . '/missing.eyp'),
    'unavailable',
);

require __DIR__ . '/opc.php';
require __DIR__ . '/inspection.php';
require __DIR__ . '/digest.php';
require __DIR__ . '/writer.php';
require __DIR__ . '/preparation.php';
require __DIR__ . '/seal.php';

echo "Archive, OPC, EYP inspection, digest, writer and signing preparation tests passed.\n";
