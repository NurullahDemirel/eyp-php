<?php

declare(strict_types=1);

namespace Eyp\Digest;

use DOMElement;
use Eyp\Opc\PackageReader;
use Eyp\Xml\SafeXml;
use InvalidArgumentException;

final readonly class DigestVerifier
{
    private const INTERNAL = 'http://eyazisma.dpt/bilesen#dahili';
    private const EXTERNAL = 'http://eyazisma.dpt/bilesen#harici';
    private const ALGORITHMS = [
        'http://www.w3.org/2001/04/xmlenc#sha256' => 'sha256',
        'http://www.w3.org/2001/04/xmldsig-more#sha384' => 'sha384',
        'http://www.w3.org/2001/04/xmlenc#sha512' => 'sha512',
    ];

    public function __construct(
        private int $maxDigestBytes = 4194304,
        private int $maxPartBytes = 67108864,
    ) {
        if ($maxDigestBytes < 1 || $maxPartBytes < 1) {
            throw new InvalidArgumentException('Digest limits must be positive.');
        }
    }

    public function verify(PackageReader $package, string $part, string $component, int $schemaMajor): DigestReport
    {
        if (!in_array($component, ['PaketOzeti', 'NihaiOzet', 'ParafOzeti'], true)
            || !in_array($schemaMajor, [1, 2], true)
            || ($component === 'ParafOzeti' && $schemaMajor === 1)) {
            throw new InvalidArgumentException('Unsupported digest component or schema major version.');
        }

        $namespace = 'urn:dpt:eyazisma:schema:xsd:' . $component . '-' . $schemaMajor;
        $referenceNamespace = 'urn:dpt:eyazisma:schema:xsd:PaketOzeti-' . $schemaMajor;
        $root = SafeXml::root($package->readPart($part, $this->maxDigestBytes), $component, $namespace);
        $id = $root->getAttribute('Id');
        if ($id === '') {
            throw new DigestException('Digest component has no package Id.');
        }
        $checks = [];
        $seen = [];
        foreach ($this->elements($root, $referenceNamespace) as $reference) {
            if ($reference->localName !== 'Reference') {
                throw new DigestException('Unexpected digest component element.');
            }
            $uri = $reference->getAttribute('URI');
            $type = $reference->getAttribute('Type');
            if ($uri === '' || !in_array($type, [self::INTERNAL, self::EXTERNAL], true)) {
                throw new DigestException('Invalid digest reference URI or type.');
            }
            if (isset($seen[$type . "\0" . $uri])) {
                throw new DigestException('Duplicate digest reference: ' . $uri);
            }
            $seen[$type . "\0" . $uri] = true;
            $partName = $type === self::INTERNAL ? $this->partName($uri) : null;
            $children = $this->elements($reference, $referenceNamespace);
            $pairs = [];
            if ($schemaMajor === 1) {
                $pairs[] = $this->digestPair($children);
            } else {
                foreach ($children as $item) {
                    if ($item->localName !== 'DigestItem') {
                        throw new DigestException('Expected DigestItem.');
                    }
                    $pairs[] = $this->digestPair($this->elements($item, $referenceNamespace));
                }
            }
            if ($pairs === []) {
                throw new DigestException('Digest reference has no digest values.');
            }
            $algorithms = [];
            foreach ($pairs as [$algorithm, $expected]) {
                if (isset($algorithms[$algorithm])) {
                    throw new DigestException('Duplicate digest algorithm for reference: ' . $uri);
                }
                $algorithms[$algorithm] = true;
                if ($type === self::EXTERNAL) {
                    $status = DigestStatus::External;
                } elseif (!isset(self::ALGORITHMS[$algorithm])) {
                    $status = DigestStatus::UnsupportedAlgorithm;
                } elseif (!$package->hasPart($partName)) {
                    $status = DigestStatus::Missing;
                } else {
                    $actual = hash(self::ALGORITHMS[$algorithm], $package->readPart($partName, $this->maxPartBytes), true);
                    $status = hash_equals($expected, $actual) ? DigestStatus::Match : DigestStatus::Mismatch;
                }
                $checks[] = new DigestCheck($uri, $algorithm, $status);
            }
        }
        if ($checks === []) {
            throw new DigestException('Digest component has no references.');
        }

        return new DigestReport($id, $component, $schemaMajor, $checks);
    }

    /** @return list<DOMElement> */
    private function elements(DOMElement $parent, string $namespace): array
    {
        $elements = [];
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement) {
                if ($child->namespaceURI !== $namespace) {
                    throw new DigestException('Unexpected digest element namespace.');
                }
                $elements[] = $child;
            }
        }

        return $elements;
    }

    /** @param list<DOMElement> $elements
     *  @return array{string, string}
     */
    private function digestPair(array $elements): array
    {
        if (count($elements) !== 2 || $elements[0]->localName !== 'DigestMethod'
            || $elements[1]->localName !== 'DigestValue'
            || $elements[0]->childElementCount !== 0 || $elements[1]->childElementCount !== 0) {
            throw new DigestException('Invalid digest method or value.');
        }
        $algorithm = $elements[0]->getAttribute('Algorithm');
        $encoded = preg_replace('/[ \t\r\n]+/', '', $elements[1]->textContent);
        $value = $encoded === null ? false : base64_decode($encoded, true);
        if ($algorithm === '' || $value === false || $value === '') {
            throw new DigestException('Invalid digest algorithm or base64 value.');
        }

        return [$algorithm, $value];
    }

    private function partName(string $uri): string
    {
        if (!str_starts_with($uri, '/') || str_starts_with($uri, '//')
            || preg_match('/[\\x00-\\x20\\x7f\\\\?#%]/', $uri) === 1) {
            throw new DigestException('Unsupported or unsafe internal reference URI: ' . $uri);
        }
        $name = substr($uri, 1);
        $segments = explode('/', $name);
        if (in_array('', $segments, true) || in_array('.', $segments, true) || in_array('..', $segments, true)) {
            throw new DigestException('Unsupported or unsafe internal reference URI: ' . $uri);
        }

        return $name;
    }
}
