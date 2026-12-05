<?php

declare(strict_types=1);

namespace Eyp\Creation;

use DOMElement;
use Eyp\Digest\DigestAlgorithm;
use Eyp\Digest\DigestBuilder;
use Eyp\Digest\DigestType;
use Eyp\Opc\PartName;
use Eyp\Version;
use Eyp\Xml\SafeXml;
use InvalidArgumentException;

final class SignaturePreparation
{
    private const MAX_XML_BYTES = 4194304;

    /**
     * Prepares immutable bytes for the package signature; it does not create a valid EYP.
     *
     * @param array<string, string> $attachments Full OPC part names under Ekler/ mapped to bytes.
     */
    public function prepare(
        Version $version,
        string $packageId,
        string $coverName,
        string $coverBytes,
        string $metadataXml,
        ?string $recipientXml = null,
        array $attachments = [],
    ): PreparedSignature {
        PartName::assertSupported($coverName);
        if (!str_starts_with($coverName, 'UstYazi/') || substr_count($coverName, '/') !== 1) {
            throw new InvalidArgumentException('Cover must be a file directly under UstYazi/.');
        }
        if ($coverBytes === '') {
            throw new InvalidArgumentException('Cover must not be empty.');
        }
        if (strlen($metadataXml) > self::MAX_XML_BYTES) {
            throw new InvalidArgumentException('Metadata XML exceeds size limit.');
        }
        $major = $version->schemaMajor();
        $rootName = $major === 1 ? 'Ustveri' : 'UstVeri';
        $metadata = SafeXml::root($metadataXml, $rootName, 'urn:dpt:eyazisma:schema:xsd:Ustveri-' . $major);
        $ids = [];
        foreach ($metadata->childNodes as $node) {
            if ($node instanceof DOMElement && $node->localName === 'BelgeId'
                && $node->namespaceURI === 'urn:dpt:eyazisma:schema:xsd:Tipler-' . $major) {
                if ($node->childElementCount !== 0) {
                    throw new InvalidArgumentException('Metadata BelgeId must be text.');
                }
                $ids[] = trim($node->textContent);
            }
        }
        if (count($ids) !== 1 || $ids[0] !== $packageId) {
            throw new InvalidArgumentException('Metadata BelgeId must exactly match the package ID.');
        }
        if ($version === Version::V1_3) {
            if ($recipientXml === null || strlen($recipientXml) > self::MAX_XML_BYTES) {
                throw new InvalidArgumentException('Version 1.3 requires recipient XML within the size limit.');
            }
            SafeXml::root($recipientXml, 'BelgeHedef', 'urn:dpt:eyazisma:schema:xsd:BelgeHedef-1');
        } elseif ($recipientXml !== null) {
            throw new InvalidArgumentException('Recipient XML is not part of an unencrypted 2.x package.');
        }

        $parts = [$coverName => $coverBytes, 'Ustveri/Ustveri.xml' => $metadataXml];
        if ($recipientXml !== null) {
            $parts['BelgeHedef/BelgeHedef.xml'] = $recipientXml;
        }
        foreach ($attachments as $name => $bytes) {
            if (!is_string($name) || !is_string($bytes)) {
                throw new InvalidArgumentException('Attachments must map part names to byte strings.');
            }
            PartName::assertSupported($name);
            if (!str_starts_with($name, 'Ekler/') || substr_count($name, '/') !== 1) {
                throw new InvalidArgumentException('Signed attachments must be files directly under Ekler/.');
            }
            foreach (array_keys($parts) as $existing) {
                if (strcasecmp($existing, $name) === 0) {
                    throw new InvalidArgumentException('Duplicate part name: ' . $name);
                }
            }
            $parts[$name] = $bytes;
        }
        $algorithms = $major === 1
            ? [DigestAlgorithm::Sha256]
            : [DigestAlgorithm::Sha256, DigestAlgorithm::Sha512];
        $digest = (new DigestBuilder())->build($version, DigestType::Package, $packageId, $parts, $algorithms);

        return new PreparedSignature($version, $packageId, $parts, $digest);
    }
}
