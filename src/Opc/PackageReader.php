<?php

declare(strict_types=1);

namespace Eyp\Opc;

use DOMDocument;
use DOMElement;
use Eyp\Archive\ArchiveLimits;
use Eyp\Archive\BoundedArchive;

final class PackageReader
{
    private const RELATIONSHIPS_NS = 'http://schemas.openxmlformats.org/package/2006/relationships';
    private const CONTENT_TYPES_NS = 'http://schemas.openxmlformats.org/package/2006/content-types';
    private const MAX_XML_BYTES = 4194304;

    private readonly BoundedArchive $archive;

    /** @var list<Relationship> */
    private array $rootRelationships;

    /** @var array<string, string> */
    private array $defaults = [];

    /** @var array<string, string> */
    private array $overrides = [];

    public function __construct(string $path, ArchiveLimits $limits = new ArchiveLimits())
    {
        $this->archive = new BoundedArchive($path, $limits);
        $this->readContentTypes();
        $this->rootRelationships = $this->readRelationships(null);
    }

    /** @return list<Relationship> */
    public function rootRelationships(): array
    {
        return $this->rootRelationships;
    }

    /** @return list<Relationship> */
    public function relationshipsFor(string $source): array
    {
        if (!$this->archive->has($source)) {
            throw new OpcException('Relationship source does not exist: ' . $source);
        }

        return $this->readRelationships($source);
    }

    public function readPart(string $name, ?int $maxBytes = null): string
    {
        return $this->archive->read($name, $maxBytes);
    }

    public function hasPart(string $name): bool
    {
        return $this->archive->has($name);
    }

    public function contentType(string $name): ?string
    {
        if (!$this->archive->has($name)) {
            throw new OpcException('Part does not exist: ' . $name);
        }
        if (isset($this->overrides[$name])) {
            return $this->overrides[$name];
        }
        $extension = pathinfo($name, PATHINFO_EXTENSION);

        return $extension === '' ? null : ($this->defaults[strtolower($extension)] ?? null);
    }

    private function readContentTypes(): void
    {
        $root = $this->xmlRoot('[Content_Types].xml', 'Types', self::CONTENT_TYPES_NS);
        foreach ($root->childNodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            if ($node->namespaceURI !== self::CONTENT_TYPES_NS) {
                throw new OpcException('Unexpected content type element namespace.');
            }
            $type = $node->getAttribute('ContentType');
            if ($type === '') {
                throw new OpcException('Content type must not be empty.');
            }
            if ($node->localName === 'Default') {
                $extension = strtolower($node->getAttribute('Extension'));
                if ($extension === '' || str_contains($extension, '.') || isset($this->defaults[$extension])) {
                    throw new OpcException('Invalid or duplicate default extension.');
                }
                $this->defaults[$extension] = $type;
            } elseif ($node->localName === 'Override') {
                $name = $node->getAttribute('PartName');
                if (!str_starts_with($name, '/')) {
                    throw new OpcException('Content type override must have an absolute part name.');
                }
                $part = $this->resolveTarget($name, null);
                if (isset($this->overrides[$part])) {
                    throw new OpcException('Duplicate content type override: ' . $part);
                }
                $this->overrides[$part] = $type;
            } else {
                throw new OpcException('Unexpected content type element: ' . $node->localName);
            }
        }
    }

    /** @return list<Relationship> */
    private function readRelationships(?string $source): array
    {
        $relationshipFile = '_rels/.rels';
        if ($source !== null) {
            $directory = dirname($source);
            $relationshipFile = ($directory === '.' ? '' : $directory . '/') . '_rels/' . basename($source) . '.rels';
            if (!$this->archive->has($relationshipFile)) {
                return [];
            }
        }
        $root = $this->xmlRoot($relationshipFile, 'Relationships', self::RELATIONSHIPS_NS);
        $relationships = [];
        $ids = [];
        foreach ($root->childNodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            if ($node->namespaceURI !== self::RELATIONSHIPS_NS || $node->localName !== 'Relationship') {
                throw new OpcException('Unexpected relationship element.');
            }
            $id = $node->getAttribute('Id');
            $type = $node->getAttribute('Type');
            $target = $node->getAttribute('Target');
            $mode = $node->getAttribute('TargetMode');
            if ($id === '' || $type === '' || $target === '' || isset($ids[$id])) {
                throw new OpcException('Missing relationship attribute or duplicate relationship ID.');
            }
            if ($mode !== '' && $mode !== 'Internal' && $mode !== 'External') {
                throw new OpcException('Invalid relationship target mode.');
            }
            $ids[$id] = true;
            $external = $mode === 'External';
            $part = $external ? null : $this->resolveTarget($target, $source);
            if ($part !== null && !$this->archive->has($part)) {
                throw new OpcException('Relationship target does not exist: ' . $part);
            }
            $relationships[] = new Relationship($id, $type, $target, $external, $part);
        }

        return $relationships;
    }

    private function xmlRoot(string $name, string $localName, string $namespace): DOMElement
    {
        $xml = $this->archive->read($name, self::MAX_XML_BYTES);
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument();
            if (!$document->loadXML($xml, LIBXML_NONET) || $document->doctype !== null) {
                throw new OpcException('Invalid or DTD-containing XML: ' . $name);
            }
            $root = $document->documentElement;
            if ($root === null || $root->localName !== $localName || $root->namespaceURI !== $namespace) {
                throw new OpcException('Unexpected XML root: ' . $name);
            }

            return $root;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function resolveTarget(string $target, ?string $source): string
    {
        if (
            $target === '' || str_starts_with($target, '//')
            || preg_match('/[\\x00-\\x20\\x7f\\\\?#]|%2e|%2f|%5c/i', $target) === 1
            || preg_match('/^[a-z][a-z0-9+.-]*:/i', $target) === 1
            || preg_match('/%(?![0-9a-f]{2})/i', $target) === 1
        ) {
            throw new OpcException('Unsafe internal part target: ' . $target);
        }
        $base = $source !== null && !str_starts_with($target, '/') ? dirname($source) : '.';
        $segments = $base === '.' ? [] : explode('/', $base);
        foreach (explode('/', ltrim($target, '/')) as $segment) {
            if ($segment === '') {
                throw new OpcException('Unsafe internal part target: ' . $target);
            }
            if ($segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($segments === []) {
                    throw new OpcException('Internal part target escapes package: ' . $target);
                }
                array_pop($segments);
            } else {
                $segments[] = $segment;
            }
        }
        if ($segments === [] || str_ends_with($target, '/.') || str_ends_with($target, '/..')) {
            throw new OpcException('Unsafe internal part target: ' . $target);
        }

        return implode('/', $segments);
    }
}
