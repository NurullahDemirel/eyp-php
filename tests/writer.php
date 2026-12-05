<?php

declare(strict_types=1);

use Eyp\Digest\DigestAlgorithm;
use Eyp\Digest\DigestBuilder;
use Eyp\Digest\DigestStatus;
use Eyp\Digest\DigestType;
use Eyp\Digest\DigestVerifier;
use Eyp\Opc\OpcException;
use Eyp\Opc\PackageReader;
use Eyp\Opc\PackageWriter;
use Eyp\Version;

function expectWriterError(callable $callback, string $class, string $message): void
{
    try {
        $callback();
    } catch (Throwable $exception) {
        if (!$exception instanceof $class || !str_contains($exception->getMessage(), $message)) {
            throw new RuntimeException('Unexpected writer error: ' . $exception->getMessage(), previous: $exception);
        }
        return;
    }
    throw new RuntimeException('Expected writer error: ' . $message);
}

$id = '01234567-89AB-CDEF-0123-456789ABCDEF';
foreach (Version::cases() as $version) {
    $algorithms = $version === Version::V1_3
        ? [DigestAlgorithm::Sha256]
        : [DigestAlgorithm::Sha256, DigestAlgorithm::Sha512];
    $parts = ['Ustveri/Ustveri.xml' => '<content>örnek</content>', 'UstYazi/yazi.pdf' => '%PDF test'];
    $digest = (new DigestBuilder())->build($version, DigestType::Package, $id, $parts, $algorithms);
    $writer = new PackageWriter();
    foreach ($parts as $name => $bytes) {
        $writer->addPart($name, str_ends_with($name, '.pdf') ? 'application/pdf' : 'application/xml', $bytes);
    }
    $writer->addPart('PaketOzeti/PaketOzeti.xml', 'application/xml', $digest);
    $writer->addPart('Imzalar/ImzaCades.imz', 'application/octet-stream', 'test signature');
    $writer->addRelationship(null, 'IdUstveri', 'http://eyazisma.dpt/iliskiler/ustveri', 'Ustveri/Ustveri.xml');
    $writer->addRelationship(null, 'IdPaketOzeti', 'http://eyazisma.dpt/iliskiler/paketozeti', 'PaketOzeti/PaketOzeti.xml');
    $writer->addRelationship('PaketOzeti/PaketOzeti.xml', 'IdImzaCades', 'http://eyazisma.dpt/iliskiler/imzacades', 'Imzalar/ImzaCades.imz');

    $path = tempnam(sys_get_temp_dir(), 'eyp-output-');
    if ($path === false || !unlink($path)) {
        throw new RuntimeException('Cannot prepare test destination.');
    }
    try {
        $writer->save($path);
        $reader = new PackageReader($path);
        $report = (new DigestVerifier())->verify($reader, 'PaketOzeti/PaketOzeti.xml', 'PaketOzeti', $version->schemaMajor());
        if (
            count($report->checks) !== count($parts) * count($algorithms)
            || array_filter($report->checks, static fn ($check): bool => $check->status !== DigestStatus::Match) !== []
            || $reader->readPart('Ustveri/Ustveri.xml') !== $parts['Ustveri/Ustveri.xml']
            || $reader->contentType('UstYazi/yazi.pdf') !== 'application/pdf'
            || $reader->relationshipsFor('PaketOzeti/PaketOzeti.xml')[0]->partName !== 'Imzalar/ImzaCades.imz'
        ) {
            throw new RuntimeException('Generated OPC archive or digest is incorrect for ' . $version->value);
        }
        $before = file_get_contents($path);
        expectWriterError(static fn () => $writer->save($path), OpcException::class, 'Cannot publish');
        if ($before !== file_get_contents($path)) {
            throw new RuntimeException('Existing archive was modified.');
        }
    } finally {
        if (file_exists($path)) {
            unlink($path);
        }
    }
}

$builder = new DigestBuilder();
$parts = ['Ustveri/Ustveri.xml' => '<test/>'];
foreach ([Version::V1_3, Version::V2_0, Version::V2_1] as $version) {
    foreach ([DigestType::Final, DigestType::Initial] as $type) {
        if ($version === Version::V1_3 && $type === DigestType::Initial) {
            continue;
        }
        $algorithms = $version === Version::V1_3
            ? [DigestAlgorithm::Sha256] : [DigestAlgorithm::Sha256, DigestAlgorithm::Sha512];
        $xml = $builder->build($version, $type, $id, $parts, $algorithms);
        $document = new DOMDocument();
        if (!$document->loadXML($xml)) {
            throw new RuntimeException('Cannot parse generated digest.');
        }
        $reference = $document->documentElement?->firstElementChild;
        if ($reference?->namespaceURI !== 'urn:dpt:eyazisma:schema:xsd:PaketOzeti-' . $version->schemaMajor()) {
            throw new RuntimeException('Incorrect digest reference namespace.');
        }
        withArchive(
            static function (ZipArchive $zip) use ($xml): void {
                makePackage($zip, packageXml(''));
                $zip->addFromString('digest.xml', $xml);
            },
            static function (string $path) use ($version, $type, $algorithms): void {
                $report = (new DigestVerifier())->verify(new PackageReader($path), 'digest.xml', $type->value, $version->schemaMajor());
                if (count($report->checks) !== count($algorithms)
                    || array_filter($report->checks, static fn ($check): bool => $check->status !== DigestStatus::Match) !== []) {
                    throw new RuntimeException('Generated digest was not verified.');
                }
            },
        );
    }
}
expectWriterError(static fn () => $builder->build(Version::V2_0, DigestType::Package, $id, $parts, [DigestAlgorithm::Sha256]), InvalidArgumentException::class, 'SHA-512');
expectWriterError(static fn () => $builder->build(Version::V2_1, DigestType::Package, $id, $parts, [DigestAlgorithm::Sha512, DigestAlgorithm::Sha512]), InvalidArgumentException::class, 'distinct');
expectWriterError(static fn () => $builder->build(Version::V1_3, DigestType::Initial, $id, $parts, [DigestAlgorithm::Sha256]), InvalidArgumentException::class, 'does not support');
expectWriterError(static fn () => $builder->build(Version::V1_3, DigestType::Package, strtolower($id), $parts, [DigestAlgorithm::Sha256]), InvalidArgumentException::class, 'uppercase GUID');
expectWriterError(static fn () => $builder->build(Version::V1_3, DigestType::Package, $id, ['../file' => 'x'], [DigestAlgorithm::Sha256]), OpcException::class, 'unsafe');
expectWriterError(static fn () => $builder->build(Version::V1_3, DigestType::Package, $id, $parts, [DigestAlgorithm::Sha256, DigestAlgorithm::Sha512]), InvalidArgumentException::class, 'one digest');

$writer = new PackageWriter();
expectWriterError(static fn () => $writer->addPart('../bad', 'application/xml', ''), OpcException::class, 'unsafe');
expectWriterError(static fn () => $writer->addPart('_rels/.rels', 'application/xml', ''), OpcException::class, 'Reserved');
$writer->addPart('a.xml', 'application/xml', 'x');
expectWriterError(static fn () => $writer->addPart('A.xml', 'application/xml', 'x'), OpcException::class, 'Duplicate');
$writer->addRelationship(null, 'Id1', 'http://example.test/type', 'missing.xml');
expectWriterError(static fn () => $writer->addRelationship(null, 'Id1', 'http://example.test/type', 'a.xml'), OpcException::class, 'Duplicate');
expectWriterError(static fn () => $writer->save(sys_get_temp_dir() . '/never-created-eyp-test'), OpcException::class, 'does not exist');
