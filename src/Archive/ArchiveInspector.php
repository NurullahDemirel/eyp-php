<?php

declare(strict_types=1);

namespace Eyp\Archive;

use ZipArchive;

final readonly class ArchiveInspector
{
    public function __construct(private ArchiveLimits $limits = new ArchiveLimits())
    {
    }

    /**
     * Inspects ZIP metadata without extracting or validating EYP content.
     *
     * @return list<ArchiveEntry>
     */
    public function inspect(string $path): array
    {
        clearstatcache(true, $path);
        $size = is_file($path) ? filesize($path) : false;
        if ($size === false || $size > $this->limits->maxArchiveBytes) {
            throw new ArchiveException('Archive is unavailable or exceeds the archive size limit.');
        }

        $zip = new ZipArchive();
        $result = $zip->open($path, ZipArchive::RDONLY);
        if ($result !== true) {
            throw new ArchiveException('Cannot open ZIP archive (error ' . $result . ').');
        }

        try {
            return $this->inspectOpen($zip);
        } finally {
            $zip->close();
        }
    }

    /**
     * @return list<ArchiveEntry>
     */
    public function inspectOpen(ZipArchive $zip): array
    {
        if ($zip->numFiles > $this->limits->maxEntries) {
            throw new ArchiveException('Archive exceeds the entry count limit.');
        }

        $entries = [];
        $names = [];
        $total = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index, ZipArchive::FL_UNCHANGED);
            if ($stat === false || !isset($stat['name'], $stat['size'], $stat['comp_size'], $stat['encryption_method'])) {
                throw new ArchiveException('Cannot inspect ZIP entry metadata.');
            }

            $name = $stat['name'];
            $entrySize = $stat['size'];
            $compressedSize = $stat['comp_size'];
            $this->assertSafeName($name);
            if (isset($names[$name])) {
                throw new ArchiveException('Archive contains duplicate entry: ' . $name);
            }
            $names[$name] = true;

            if ($stat['encryption_method'] !== ZipArchive::EM_NONE) {
                throw new ArchiveException('ZIP-encrypted entries are not supported: ' . $name);
            }
            if ($entrySize < 0 || $compressedSize < 0 || $entrySize > $this->limits->maxEntryBytes) {
                throw new ArchiveException('Entry exceeds the size limit: ' . $name);
            }
            if ($entrySize > $this->limits->maxTotalBytes - $total) {
                throw new ArchiveException('Archive exceeds the total uncompressed size limit.');
            }
            if ($entrySize > 0 && ($compressedSize === 0 || $entrySize / $compressedSize > $this->limits->maxCompressionRatio)) {
                throw new ArchiveException('Entry exceeds the compression ratio limit: ' . $name);
            }

            $operatingSystem = 0;
            $attributes = 0;
            if (!$zip->getExternalAttributesIndex($index, $operatingSystem, $attributes, ZipArchive::FL_UNCHANGED)) {
                throw new ArchiveException('Cannot inspect ZIP entry attributes: ' . $name);
            }
            if ($operatingSystem === ZipArchive::OPSYS_UNIX && (($attributes >> 16) & 0170000) === 0120000) {
                throw new ArchiveException('Symbolic links are not supported: ' . $name);
            }

            $total += $entrySize;
            $entries[] = new ArchiveEntry($name, $entrySize, $compressedSize, str_ends_with($name, '/'));
        }

        return $entries;
    }

    private function assertSafeName(string $name): void
    {
        if (
            $name === '' || str_starts_with($name, '/') || str_contains($name, '\\')
            || preg_match('/[\\x00-\\x1f\\x7f]|%2e|%2f|%5c/i', $name) === 1
            || preg_match('/^[a-z]:/i', $name) === 1
        ) {
            throw new ArchiveException('Unsafe ZIP entry name: ' . $name);
        }

        $parts = explode('/', rtrim($name, '/'));
        if (in_array('', $parts, true) || in_array('.', $parts, true) || in_array('..', $parts, true)) {
            throw new ArchiveException('Unsafe ZIP entry path: ' . $name);
        }
    }
}
