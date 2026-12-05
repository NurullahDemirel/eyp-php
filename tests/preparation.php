<?php

declare(strict_types=1);

use Eyp\Creation\SignaturePreparation;
use Eyp\Digest\DigestStatus;
use Eyp\Digest\DigestVerifier;
use Eyp\Opc\PackageReader;
use Eyp\Opc\PackageWriter;
use Eyp\Version;
use Eyp\Xml\XmlException;

function metadataFixture(Version $version, string $id): string
{
    $major = $version->schemaMajor();
    $root = $major === 1 ? 'Ustveri' : 'UstVeri';
    return '<' . $root . ' xmlns="urn:dpt:eyazisma:schema:xsd:Ustveri-' . $major . '"'
        . ' xmlns:t="urn:dpt:eyazisma:schema:xsd:Tipler-' . $major . '">'
        . '<t:BelgeId>' . $id . '</t:BelgeId></' . $root . '>';
}

$id = '01234567-89AB-CDEF-0123-456789ABCDEF';
$target = '<BelgeHedef xmlns="urn:dpt:eyazisma:schema:xsd:BelgeHedef-1"/>';
$preparer = new SignaturePreparation();
foreach (Version::cases() as $version) {
    $prepared = $preparer->prepare(
        $version,
        $id,
        'UstYazi/yazi.pdf',
        '%PDF-test',
        metadataFixture($version, $id),
        $version === Version::V1_3 ? $target : null,
        ['Ekler/ek.txt' => 'attachment'],
    );
    $writer = new PackageWriter();
    foreach ($prepared->signedParts as $name => $bytes) {
        $writer->addPart($name, 'application/octet-stream', $bytes);
    }
    $writer->addPart('PaketOzeti/PaketOzeti.xml', 'application/xml', $prepared->packageDigest);
    $path = tempnam(sys_get_temp_dir(), 'eyp-prep-');
    if ($path === false || !unlink($path)) {
        throw new RuntimeException('Cannot prepare test destination.');
    }
    try {
        $writer->save($path);
        $report = (new DigestVerifier())->verify(new PackageReader($path), 'PaketOzeti/PaketOzeti.xml', 'PaketOzeti', $version->schemaMajor());
        $expectedCount = ($version === Version::V1_3 ? 4 : 3) * ($version === Version::V1_3 ? 1 : 2);
        if (count($report->checks) !== $expectedCount
            || array_filter($report->checks, static fn ($check): bool => $check->status !== DigestStatus::Match) !== []) {
            throw new RuntimeException('Prepared signature digest does not cover the expected parts.');
        }
    } finally {
        if (file_exists($path)) {
            unlink($path);
        }
    }
}

expectWriterError(
    static fn () => $preparer->prepare(Version::V1_3, $id, 'UstYazi/yazi.pdf', 'pdf', metadataFixture(Version::V1_3, $id)),
    InvalidArgumentException::class,
    'requires recipient',
);
expectWriterError(
    static fn () => $preparer->prepare(Version::V2_0, $id, 'UstYazi/yazi.pdf', 'pdf', metadataFixture(Version::V2_0, $id), $target),
    InvalidArgumentException::class,
    'not part',
);
expectWriterError(
    static fn () => $preparer->prepare(Version::V2_1, $id, 'UstYazi/yazi.pdf', 'pdf', metadataFixture(Version::V2_1, 'AAAAAAAA-AAAA-AAAA-AAAA-AAAAAAAAAAAA')),
    InvalidArgumentException::class,
    'must exactly match',
);
expectWriterError(
    static fn () => $preparer->prepare(Version::V2_0, $id, 'UstYazi/yazi.pdf', 'pdf', metadataFixture(Version::V1_3, $id)),
    XmlException::class,
    'Unexpected XML root',
);
expectWriterError(
    static fn () => $preparer->prepare(Version::V2_0, $id, 'UstYazi/yazi.pdf', 'pdf', metadataFixture(Version::V2_0, $id), null, ['Other/file.txt' => 'x']),
    InvalidArgumentException::class,
    'under Ekler',
);
expectWriterError(
    static fn () => $preparer->prepare(Version::V2_0, $id, 'UstYazi/yazi.pdf', 'pdf', metadataFixture(Version::V2_0, $id), null, ['Ekler/x' => 'a', 'Ekler/X' => 'b']),
    InvalidArgumentException::class,
    'Duplicate',
);
