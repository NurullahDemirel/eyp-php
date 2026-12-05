<?php

declare(strict_types=1);

namespace Eyp\Archive;

use ZipArchive;

final class BoundedArchive
{
    private ZipArchive $zip;

    /** @var array<string, array{index: int, entry: ArchiveEntry, crc: string}> */
    private array $entries = [];

    public function __construct(string $path, private readonly ArchiveLimits $limits = new ArchiveLimits())
    {
        clearstatcache(true, $path);
        $size = is_file($path) ? filesize($path) : false;
        if ($size === false || $size > $limits->maxArchiveBytes) {
            throw new ArchiveException('Archive is unavailable or exceeds the archive size limit.');
        }

        $this->zip = new ZipArchive();
        $result = $this->zip->open($path, ZipArchive::RDONLY);
        if ($result !== true) {
            throw new ArchiveException('Cannot open ZIP archive (error ' . $result . ').');
        }

        try {
            foreach ((new ArchiveInspector($limits))->inspectOpen($this->zip) as $index => $entry) {
                $stat = $this->zip->statIndex($index, ZipArchive::FL_UNCHANGED);
                if ($stat === false || !isset($stat['crc'])) {
                    throw new ArchiveException('Cannot inspect entry checksum: ' . $entry->name);
                }
                $this->entries[$entry->name] = [
                    'index' => $index,
                    'entry' => $entry,
                    'crc' => sprintf('%08x', $stat['crc']),
                ];
            }
        } catch (\Throwable $exception) {
            $this->zip->close();
            throw $exception;
        }
    }

    public function __destruct()
    {
        $this->zip->close();
    }

    /** @return list<ArchiveEntry> */
    public function entries(): array
    {
        return array_values(array_map(static fn (array $item): ArchiveEntry => $item['entry'], $this->entries));
    }

    public function has(string $name): bool
    {
        return isset($this->entries[$name]) && !$this->entries[$name]['entry']->directory;
    }

    public function read(string $name, ?int $maxBytes = null): string
    {
        if ($maxBytes !== null && $maxBytes < 1) {
            throw new \InvalidArgumentException('Read limit must be positive.');
        }
        if (!$this->has($name)) {
            throw new ArchiveException('Archive entry not found: ' . $name);
        }

        $item = $this->entries[$name];
        $limit = min($this->limits->maxEntryBytes, $maxBytes ?? $this->limits->maxEntryBytes);
        if ($item['entry']->size > $limit) {
            throw new ArchiveException('Entry exceeds the read limit: ' . $name);
        }
        $stream = $this->zip->getStreamIndex($item['index'], ZipArchive::FL_UNCHANGED);
        if ($stream === false) {
            throw new ArchiveException('Cannot open entry stream: ' . $name);
        }

        try {
            $bytes = '';
            $hash = hash_init('crc32b');
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false || ($chunk === '' && !feof($stream))) {
                    throw new ArchiveException('Cannot read entry stream: ' . $name);
                }
                if (strlen($chunk) > $limit - strlen($bytes)) {
                    throw new ArchiveException('Entry exceeds the read limit: ' . $name);
                }
                $bytes .= $chunk;
                hash_update($hash, $chunk);
            }
            if (strlen($bytes) !== $item['entry']->size || hash_final($hash) !== $item['crc']) {
                throw new ArchiveException('Entry size or checksum mismatch: ' . $name);
            }

            return $bytes;
        } finally {
            fclose($stream);
        }
    }
}
