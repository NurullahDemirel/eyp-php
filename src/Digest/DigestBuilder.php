<?php

declare(strict_types=1);

namespace Eyp\Digest;

use DOMDocument;
use Eyp\Opc\PartName;
use Eyp\Version;
use InvalidArgumentException;

final readonly class DigestBuilder
{
    /**
     * @param non-empty-array<string, string> $parts Part names mapped to their exact bytes.
     * @param non-empty-list<DigestAlgorithm> $algorithms
     */
    public function build(
        Version $version,
        DigestType $type,
        string $packageId,
        array $parts,
        array $algorithms,
    ): string {
        if (!preg_match('/^[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}$/D', $packageId)) {
            throw new InvalidArgumentException('Package ID must be an uppercase GUID.');
        }
        if ($parts === [] || $algorithms === [] || !array_is_list($algorithms)) {
            throw new InvalidArgumentException('Parts and algorithm list must not be empty.');
        }
        if ($version === Version::V1_3 && $type === DigestType::Initial) {
            throw new InvalidArgumentException('Version 1.3 does not support initial digest.');
        }
        foreach ($algorithms as $algorithm) {
            if (!$algorithm instanceof DigestAlgorithm) {
                throw new InvalidArgumentException('Every algorithm must be a DigestAlgorithm.');
            }
        }
        $algorithmValues = array_map(static fn (DigestAlgorithm $algorithm): string => $algorithm->value, $algorithms);
        if (count(array_unique($algorithmValues)) !== count($algorithms)) {
            throw new InvalidArgumentException('Digest algorithms must be distinct.');
        }
        if ($version->schemaMajor() === 1 && count($algorithms) !== 1) {
            throw new InvalidArgumentException('Version 1.3 requires one digest algorithm per reference.');
        }
        if ($version->schemaMajor() === 2 && (count($algorithms) !== 2 || !in_array(DigestAlgorithm::Sha512, $algorithms, true))) {
            throw new InvalidArgumentException('Version 2.x requires two distinct algorithms including SHA-512.');
        }

        $document = new DOMDocument('1.0', 'UTF-8');
        $namespace = 'urn:dpt:eyazisma:schema:xsd:' . $type->value . '-' . $version->schemaMajor();
        $referenceNamespace = 'urn:dpt:eyazisma:schema:xsd:PaketOzeti-' . $version->schemaMajor();
        $root = $document->createElementNS($namespace, $type->value);
        $root->setAttribute('Id', $packageId);
        $document->appendChild($root);

        foreach ($parts as $name => $bytes) {
            if (!is_string($name) || !is_string($bytes)) {
                throw new InvalidArgumentException('Parts must map part names to byte strings.');
            }
            PartName::assertSupported($name);
            $reference = $document->createElementNS($referenceNamespace, 'Reference');
            $reference->setAttribute('URI', '/' . $name);
            $reference->setAttribute('Type', 'http://eyazisma.dpt/bilesen#dahili');
            $root->appendChild($reference);
            foreach ($algorithms as $algorithm) {
                $parent = $reference;
                if ($version->schemaMajor() === 2) {
                    $parent = $document->createElementNS($referenceNamespace, 'DigestItem');
                    $reference->appendChild($parent);
                }
                $method = $document->createElementNS($referenceNamespace, 'DigestMethod');
                $method->setAttribute('Algorithm', $algorithm->value);
                $parent->appendChild($method);
                $value = $document->createElementNS($referenceNamespace, 'DigestValue');
                $value->appendChild($document->createTextNode(base64_encode(hash($algorithm->hashName(), $bytes, true))));
                $parent->appendChild($value);
            }
        }

        $xml = $document->saveXML();
        if ($xml === false) {
            throw new DigestException('Cannot serialize digest XML.');
        }

        return $xml;
    }
}
