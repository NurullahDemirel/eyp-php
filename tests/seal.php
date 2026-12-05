<?php

declare(strict_types=1);

use Eyp\Creation\PreparedSignature;
use Eyp\Creation\SealPreparation;
use Eyp\Creation\SignaturePreparation;
use Eyp\Creation\SignatureVerifier;
use Eyp\Digest\DigestStatus;
use Eyp\Digest\DigestVerifier;
use Eyp\Opc\PackageReader;
use Eyp\Version;

final class TestSignatureVerifier implements SignatureVerifier
{
    public function assertValid(string $signature, string $expectedContent, Version $version): void
    {
        if (!hash_equals('test:' . hash('sha256', $expectedContent), $signature)) {
            throw new RuntimeException('Invalid test signature.');
        }
    }
}

$id = '01234567-89AB-CDEF-0123-456789ABCDEF';
foreach (Version::cases() as $version) {
    $core = coreXml(
        '<dc:identifier>' . $id . '</dc:identifier><version>' . $version->value . '</version>'
        . '<category>RESMIYAZISMA</category><contentType>application/eyazisma</contentType>',
    );
    $finalMetadata = $version === Version::V1_3 ? null
        : '<NihaiUstVeri xmlns="urn:dpt:eyazisma:schema:xsd:NihaiUstveri-2"/>';
    $prepared = (new SignaturePreparation())->prepare(
        $version,
        $id,
        'UstYazi/yazi.pdf',
        '%PDF-test',
        metadataFixture($version, $id),
        $version === Version::V1_3 ? '<BelgeHedef xmlns="urn:dpt:eyazisma:schema:xsd:BelgeHedef-1"/>' : null,
        ['Ekler/ek.txt' => 'attachment'],
    );
    $signature = 'test:' . hash('sha256', $prepared->packageDigest);
    $preparer = new SealPreparation(new TestSignatureVerifier());
    $seal = $preparer->prepare($prepared, $signature, $core, $finalMetadata);
    withArchive(
        static function (ZipArchive $zip) use ($seal): void {
            $zip->addFromString('[Content_Types].xml', contentTypes('<Default Extension="xml" ContentType="application/xml"/>'));
            $zip->addFromString('_rels/.rels', packageXml(''));
            foreach ($seal->coveredParts as $name => $bytes) {
                $zip->addFromString($name, $bytes);
            }
            $zip->addFromString('NihaiOzet/NihaiOzet.xml', $seal->finalDigest);
        },
        static function (string $path) use ($version, $seal): void {
            $report = (new DigestVerifier())->verify(
                new PackageReader($path),
                'NihaiOzet/NihaiOzet.xml',
                'NihaiOzet',
                $version->schemaMajor(),
            );
            $expected = count($seal->coveredParts) * ($version === Version::V1_3 ? 1 : 2);
            if (count($report->checks) !== $expected
                || array_filter($report->checks, static fn ($check): bool => $check->status !== DigestStatus::Match) !== []) {
                throw new RuntimeException('Final digest does not cover all supplied parts.');
            }
        },
    );
    expectWriterError(
        static fn () => $preparer->prepare($prepared, 'invalid', $core, $finalMetadata),
        RuntimeException::class,
        'Invalid test signature',
    );
    $changedParts = $prepared->signedParts;
    $changedParts['UstYazi/yazi.pdf'] = 'changed';
    $tampered = new PreparedSignature($version, $id, $changedParts, $prepared->packageDigest);
    expectWriterError(
        static fn () => $preparer->prepare($tampered, $signature, $core, $finalMetadata),
        InvalidArgumentException::class,
        'does not match',
    );
    expectWriterError(
        static fn () => $preparer->prepare($prepared, $signature, str_replace($id, 'incorrect', $core), $finalMetadata),
        InvalidArgumentException::class,
        'Core field',
    );
    if ($version !== Version::V1_3) {
        expectWriterError(
            static fn () => $preparer->prepare($prepared, $signature, $core),
            InvalidArgumentException::class,
            'requires final metadata',
        );
    }
}
