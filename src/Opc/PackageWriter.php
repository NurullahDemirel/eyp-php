<?php

declare(strict_types=1);

namespace Eyp\Opc;

use DOMDocument;
use ZipArchive;

final class PackageWriter
{
    private const RELATIONSHIPS_NS = 'http://schemas.openxmlformats.org/package/2006/relationships';
    private const CONTENT_TYPES_NS = 'http://schemas.openxmlformats.org/package/2006/content-types';

    /** @var array<string, array{bytes: string, type: string}> */
    private array $parts = [];

    /** @var array<string, list<array{id: string, type: string, target: string}>> */
    private array $relationships = [];

    public function addPart(string $name, string $contentType, string $bytes): void
    {
        PartName::assertSupported($name);
        if (
            strcasecmp($name, '[Content_Types].xml') === 0
            || in_array('_rels', array_map('strtolower', explode('/', $name)), true)
            || str_ends_with(strtolower($name), '.rels')
        ) {
            throw new OpcException('Reserved OPC part name: ' . $name);
        }
        foreach (array_keys($this->parts) as $existing) {
            if (strcasecmp($existing, $name) === 0) {
                throw new OpcException('Duplicate part name: ' . $name);
            }
        }
        if ($contentType === '' || preg_match('/^[\\x21-\\x7e]+$/D', $contentType) !== 1 || !str_contains($contentType, '/')) {
            throw new OpcException('Invalid content type: ' . $contentType);
        }
        $this->parts[$name] = ['bytes' => $bytes, 'type' => $contentType];
    }

    public function addRelationship(?string $source, string $id, string $type, string $target): void
    {
        if ($source !== null) {
            PartName::assertSupported($source);
        }
        PartName::assertSupported($target);
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/D', $id) !== 1) {
            throw new OpcException('Invalid relationship ID: ' . $id);
        }
        if (filter_var($type, FILTER_VALIDATE_URL) === false) {
            throw new OpcException('Relationship type must be an absolute URL: ' . $type);
        }
        $key = $source ?? '';
        foreach ($this->relationships[$key] ?? [] as $relationship) {
            if ($relationship['id'] === $id) {
                throw new OpcException('Duplicate relationship ID: ' . $id);
            }
        }
        $this->relationships[$key][] = ['id' => $id, 'type' => $type, 'target' => $target];
    }

    /**
     * Writes an OPC archive without replacing an existing destination.
     * This generic writer does not validate EYP conformance.
     */
    public function save(string $path): void
    {
        foreach ($this->relationships as $source => $relationships) {
            if ($source !== '' && !isset($this->parts[$source])) {
                throw new OpcException('Relationship source does not exist: ' . $source);
            }
            foreach ($relationships as $relationship) {
                if (!isset($this->parts[$relationship['target']])) {
                    throw new OpcException('Relationship target does not exist: ' . $relationship['target']);
                }
            }
        }
        $directory = realpath(dirname($path));
        if ($directory === false || !is_dir($directory) || basename($path) === '' || basename($path) === '.' || basename($path) === '..') {
            throw new OpcException('Output directory is unavailable.');
        }
        $destination = $directory . DIRECTORY_SEPARATOR . basename($path);
        $temporary = tempnam($directory, '.eyp-');
        if ($temporary === false || realpath(dirname($temporary)) !== $directory) {
            if ($temporary !== false) {
                unlink($temporary);
            }
            throw new OpcException('Cannot create a temporary archive in the destination directory.');
        }
        try {
            $zip = new ZipArchive();
            $opened = $zip->open($temporary, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            if ($opened !== true) {
                throw new OpcException('Cannot create ZIP archive (error ' . $opened . ').');
            }
            try {
                $this->addZipEntry($zip, '[Content_Types].xml', $this->contentTypesXml());
                $this->addZipEntry($zip, '_rels/.rels', $this->relationshipsXml($this->relationships[''] ?? []));
                foreach ($this->parts as $name => $part) {
                    $this->addZipEntry($zip, $name, $part['bytes']);
                }
                foreach ($this->relationships as $source => $relationships) {
                    if ($source === '') {
                        continue;
                    }
                    $directoryName = dirname($source);
                    $name = ($directoryName === '.' ? '' : $directoryName . '/') . '_rels/' . basename($source) . '.rels';
                    $this->addZipEntry($zip, $name, $this->relationshipsXml($relationships));
                }
            } catch (\Throwable $exception) {
                $zip->close();
                throw $exception;
            }
            if (!$zip->close()) {
                throw new OpcException('Cannot finish ZIP archive.');
            }
            if (!@link($temporary, $destination)) {
                throw new OpcException('Cannot publish archive; destination may already exist or hard links may be unsupported.');
            }
        } finally {
            if (file_exists($temporary) && !unlink($temporary)) {
                throw new OpcException('Cannot remove temporary archive: ' . $temporary);
            }
        }
    }

    private function addZipEntry(ZipArchive $zip, string $name, string $bytes): void
    {
        if (!$zip->addFromString($name, $bytes)) {
            throw new OpcException('Cannot add ZIP entry: ' . $name);
        }
    }

    private function contentTypesXml(): string
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $root = $document->createElementNS(self::CONTENT_TYPES_NS, 'Types');
        $document->appendChild($root);
        $default = $document->createElementNS(self::CONTENT_TYPES_NS, 'Default');
        $default->setAttribute('Extension', 'rels');
        $default->setAttribute('ContentType', 'application/vnd.openxmlformats-package.relationships+xml');
        $root->appendChild($default);
        foreach ($this->parts as $name => $part) {
            $override = $document->createElementNS(self::CONTENT_TYPES_NS, 'Override');
            $override->setAttribute('PartName', '/' . $name);
            $override->setAttribute('ContentType', $part['type']);
            $root->appendChild($override);
        }

        return $this->serialize($document);
    }

    /** @param list<array{id: string, type: string, target: string}> $relationships */
    private function relationshipsXml(array $relationships): string
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $root = $document->createElementNS(self::RELATIONSHIPS_NS, 'Relationships');
        $document->appendChild($root);
        foreach ($relationships as $relationship) {
            $element = $document->createElementNS(self::RELATIONSHIPS_NS, 'Relationship');
            $element->setAttribute('Id', $relationship['id']);
            $element->setAttribute('Type', $relationship['type']);
            $element->setAttribute('Target', '/' . $relationship['target']);
            $root->appendChild($element);
        }

        return $this->serialize($document);
    }

    private function serialize(DOMDocument $document): string
    {
        $xml = $document->saveXML();
        if ($xml === false) {
            throw new OpcException('Cannot serialize OPC XML.');
        }

        return $xml;
    }
}
