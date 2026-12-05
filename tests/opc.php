<?php

declare(strict_types=1);

use Eyp\Archive\ArchiveException;
use Eyp\Archive\BoundedArchive;
use Eyp\Opc\OpcException;
use Eyp\Opc\PackageReader;

function expectOpcFailure(callable $callback, string $message): void
{
    try {
        $callback();
    } catch (OpcException $exception) {
        if (!str_contains($exception->getMessage(), $message)) {
            throw new RuntimeException('Unexpected error: ' . $exception->getMessage(), previous: $exception);
        }

        return;
    }

    throw new RuntimeException('Expected an OPC exception containing: ' . $message);
}

function packageXml(string $children): string
{
    return '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . $children . '</Relationships>';
}

function contentTypes(string $children): string
{
    return '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . $children . '</Types>';
}

function makePackage(ZipArchive $zip, string $relationships, ?string $types = null): void
{
    $zip->addFromString('[Content_Types].xml', $types ?? contentTypes(
        '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/Ustveri/Ustveri.xml" ContentType="application/example"/>',
    ));
    $zip->addFromString('_rels/.rels', $relationships);
    $zip->addFromString('Ustveri/Ustveri.xml', '<test/>');
    $zip->addFromString('Muhur/Seal.imz', 'signed');
}

withArchive(
    static function (ZipArchive $zip): void {
        makePackage($zip, packageXml(
            '<Relationship Id="main" Type="urn:example" Target="/Ustveri/Ustveri.xml"/>'
            . '<Relationship Id="external" Type="urn:external" Target="https://example.test/a" TargetMode="External"/>',
        ));
        $zip->addFromString('Ustveri/_rels/Ustveri.xml.rels', packageXml(
            '<Relationship Id="seal" Type="urn:seal" Target="../Muhur/Seal.imz"/>',
        ));
    },
    static function (string $path): void {
        $archive = new BoundedArchive($path);
        if (!$archive->has('Ustveri/Ustveri.xml') || $archive->read('Ustveri/Ustveri.xml') !== '<test/>') {
            throw new RuntimeException('Bounded archive read failed.');
        }
        expectFailure(static fn () => $archive->read('Ustveri/Ustveri.xml', 6), 'read limit');
        expectFailure(static fn () => $archive->read('missing.xml'), 'not found');
        $reader = new PackageReader($path);
        $relationships = $reader->rootRelationships();
        if (
            count($relationships) !== 2 || $relationships[0]->partName !== 'Ustveri/Ustveri.xml'
            || !$relationships[1]->external || $relationships[1]->partName !== null
            || $reader->contentType('Ustveri/Ustveri.xml') !== 'application/example'
            || $reader->readPart($relationships[0]->partName) !== '<test/>'
            || $reader->contentType('Muhur/Seal.imz') !== null
            || $reader->relationshipsFor('Ustveri/Ustveri.xml')[0]->partName !== 'Muhur/Seal.imz'
            || $reader->relationshipsFor('Muhur/Seal.imz') !== []
        ) {
            throw new RuntimeException('OPC relationships or content types were not read correctly.');
        }
        expectOpcFailure(static fn () => $reader->relationshipsFor('missing.xml'), 'does not exist');
    },
);

$invalidRelationships = [
    [packageXml('<Relationship Id="same" Type="urn:x" Target="/Ustveri/Ustveri.xml"/><Relationship Id="same" Type="urn:x" Target="/Ustveri/Ustveri.xml"/>'), 'duplicate'],
    [packageXml('<Relationship Id="x" Type="urn:x" Target="/missing"/>'), 'does not exist'],
    [packageXml('<Relationship Id="x" Type="urn:x" Target="https://example.test"/>'), 'Unsafe'],
    [packageXml('<Relationship Id="x" Type="urn:x" Target="/%2e%2e/secret"/>'), 'Unsafe'],
    [packageXml('<Relationship Id="x" Type="urn:x" Target="../secret"/>'), 'escapes package'],
    [packageXml('<Relationship Id="x" Type="urn:x" Target="/Ustveri/Ustveri.xml" TargetMode="invalid"/>'), 'target mode'],
    ['<!DOCTYPE Relationships [<!ENTITY x SYSTEM "file:///etc/passwd">]>' . packageXml('&x;'), 'DTD-containing'],
    ['<Relationships xmlns="urn:wrong"/>', 'Unexpected XML root'],
];

foreach ($invalidRelationships as [$xml, $error]) {
    withArchive(
        static fn (ZipArchive $zip) => makePackage($zip, $xml),
        static fn (string $path) => expectOpcFailure(static fn () => new PackageReader($path), $error),
    );
}

$invalidTypes = [
    [contentTypes('<Default Extension="xml" ContentType="a"/><Default Extension="XML" ContentType="b"/>'), 'duplicate'],
    [contentTypes('<Override PartName="relative.xml" ContentType="a"/>'), 'absolute'],
    [contentTypes('<Unknown ContentType="a"/>'), 'Unexpected'],
];

foreach ($invalidTypes as [$xml, $error]) {
    withArchive(
        static fn (ZipArchive $zip) => makePackage($zip, packageXml(''), $xml),
        static fn (string $path) => expectOpcFailure(static fn () => new PackageReader($path), $error),
    );
}

withArchive(
    static fn (ZipArchive $zip) => $zip->addFromString('_rels/.rels', packageXml('')),
    static fn (string $path) => expectFailure(static fn () => new PackageReader($path), 'not found'),
);

withArchive(
    static function (ZipArchive $zip): void {
        $zip->addFromString('data.bin', 'unique-uncompressed-content');
        if (!$zip->setCompressionName('data.bin', ZipArchive::CM_STORE)) {
            throw new RuntimeException('Cannot create uncompressed test entry.');
        }
    },
    static function (string $path): void {
        $bytes = file_get_contents($path);
        if ($bytes === false || !str_contains($bytes, 'unique-uncompressed-content')) {
            throw new RuntimeException('Cannot locate test entry bytes.');
        }
        $bytes = str_replace('unique-uncompressed-content', 'Unique-uncompressed-content', $bytes);
        if (file_put_contents($path, $bytes) === false) {
            throw new RuntimeException('Cannot corrupt test archive.');
        }
        expectFailure(static fn () => (new BoundedArchive($path))->read('data.bin'), 'checksum mismatch');
    },
);
