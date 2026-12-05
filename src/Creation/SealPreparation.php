<?php

declare(strict_types=1);

namespace Eyp\Creation;

use DOMElement;
use Eyp\Digest\DigestAlgorithm;
use Eyp\Digest\DigestBuilder;
use Eyp\Digest\DigestType;
use Eyp\Version;
use Eyp\Xml\SafeXml;
use InvalidArgumentException;

final readonly class SealPreparation
{
    public function __construct(private SignatureVerifier $verifier)
    {
    }

    /**
     * Prepare the final digest to be sealed; no EYP is emitted or validated.
     * Core and final metadata must already be generated and independently checked.
     */
    public function prepare(
        PreparedSignature $prepared,
        string $signature,
        string $coreXml,
        ?string $finalMetadataXml = null,
    ): PreparedSeal {
        if ($signature === '') {
            throw new InvalidArgumentException('Package signature is required.');
        }
        if (strlen($coreXml) > 4194304 || ($finalMetadataXml !== null && strlen($finalMetadataXml) > 4194304)) {
            throw new InvalidArgumentException('XML exceeds the size limit.');
        }

        $parts = $prepared->signedParts;
        $coverNames = array_values(array_filter(
            array_keys($parts),
            static fn ($name): bool => is_string($name) && str_starts_with($name, 'UstYazi/'),
        ));
        if (count($coverNames) !== 1 || !isset($parts['Ustveri/Ustveri.xml'])) {
            throw new InvalidArgumentException('Prepared signature has invalid signed parts.');
        }
        $attachments = $parts;
        unset($attachments[$coverNames[0]], $attachments['Ustveri/Ustveri.xml'], $attachments['BelgeHedef/BelgeHedef.xml']);
        $recreated = (new SignaturePreparation())->prepare(
            $prepared->version,
            $prepared->packageId,
            $coverNames[0],
            $parts[$coverNames[0]],
            $parts['Ustveri/Ustveri.xml'],
            $parts['BelgeHedef/BelgeHedef.xml'] ?? null,
            $attachments,
        );
        if (!hash_equals($recreated->packageDigest, $prepared->packageDigest)) {
            throw new InvalidArgumentException('Prepared package digest does not match signed parts.');
        }
        $core = SafeXml::root(
            $coreXml,
            'coreProperties',
            'http://schemas.openxmlformats.org/package/2006/metadata/core-properties',
        );
        $this->checkCore($core, $prepared->packageId, $prepared->version);
        if ($prepared->version === Version::V1_3 && $finalMetadataXml !== null) {
            throw new InvalidArgumentException('Version 1.3 does not support final metadata.');
        }
        if ($prepared->version !== Version::V1_3) {
            if ($finalMetadataXml === null) {
                throw new InvalidArgumentException('Version 2.x requires final metadata.');
            }
            SafeXml::root($finalMetadataXml, 'NihaiUstVeri', 'urn:dpt:eyazisma:schema:xsd:NihaiUstveri-2');
        }

        $this->verifier->assertValid($signature, $prepared->packageDigest, $prepared->version);
        $parts['PaketOzeti/PaketOzeti.xml'] = $prepared->packageDigest;
        $parts['Imzalar/ImzaCades.imz'] = $signature;
        $parts['Core/Core.xml'] = $coreXml;
        if ($finalMetadataXml !== null) {
            $parts['NihaiUstveri/NihaiUstveri.xml'] = $finalMetadataXml;
        }
        $algorithms = $prepared->version === Version::V1_3
            ? [DigestAlgorithm::Sha256] : [DigestAlgorithm::Sha256, DigestAlgorithm::Sha512];
        $digest = (new DigestBuilder())->build(
            $prepared->version,
            DigestType::Final,
            $prepared->packageId,
            $parts,
            $algorithms,
        );

        return new PreparedSeal($prepared->version, $prepared->packageId, $parts, $digest);
    }

    private function checkCore(DOMElement $core, string $id, Version $version): void
    {
        $names = [
            'http://purl.org/dc/elements/1.1/|identifier' => $id,
            'http://schemas.openxmlformats.org/package/2006/metadata/core-properties|version' => $version->value,
            'http://schemas.openxmlformats.org/package/2006/metadata/core-properties|category' => 'RESMIYAZISMA',
            'http://schemas.openxmlformats.org/package/2006/metadata/core-properties|contentType' => 'application/eyazisma',
        ];
        $found = [];
        foreach ($core->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }
            $key = $child->namespaceURI . '|' . $child->localName;
            if (!array_key_exists($key, $names)) {
                continue;
            }
            if (isset($found[$key]) || $child->childElementCount !== 0 || trim($child->textContent) !== $names[$key]) {
                throw new InvalidArgumentException('Invalid or ambiguous Core field: ' . $child->localName);
            }
            $found[$key] = true;
        }
        if (count($found) !== count($names)) {
            throw new InvalidArgumentException('Missing required Core fields.');
        }
    }
}
