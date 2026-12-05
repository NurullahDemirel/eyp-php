<?php

declare(strict_types=1);

use Eyp\Inspection\InspectionException;
use Eyp\Inspection\PackageInspector;
use Eyp\Opc\PackageReader;
use Eyp\Xml\XmlException;

function coreXml(string $children): string
{
    return '<coreProperties xmlns="http://schemas.openxmlformats.org/package/2006/metadata/core-properties"'
        . ' xmlns:dc="http://purl.org/dc/elements/1.1/">' . $children . '</coreProperties>';
}

function makeEyp(ZipArchive $zip, string $core, string $extraRelationships = ''): void
{
    $coreType = 'http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties';
    makePackage($zip, packageXml(
        '<Relationship Id="core" Type="' . $coreType . '" Target="/meta/core.xml"/>'
        . '<Relationship Id="digest" Type="http://eyazisma.dpt/iliskiler/paketozeti" Target="/digest/PaketOzeti.xml"/>'
        . '<Relationship Id="external" Type="urn:unknown" Target="https://example.test/x" TargetMode="External"/>'
        . $extraRelationships,
    ));
    $zip->addFromString('meta/core.xml', $core);
    $zip->addFromString('digest/PaketOzeti.xml', '<test/>');
    $zip->addFromString('digest/_rels/PaketOzeti.xml.rels', packageXml(
        '<Relationship Id="signature" Type="http://eyazisma.dpt/iliskiler/imzacades" Target="../Muhur/Seal.imz"/>',
    ));
}

function expectInspectionFailure(callable $callback, string $message, string $exceptionClass): void
{
    try {
        $callback();
    } catch (Throwable $exception) {
        if (!$exception instanceof $exceptionClass || !str_contains($exception->getMessage(), $message)) {
            throw new RuntimeException('Unexpected error: ' . $exception->getMessage(), previous: $exception);
        }

        return;
    }

    throw new RuntimeException('Expected an inspection error containing: ' . $message);
}

foreach (['1.3', '2.0', '2.1', 'unrecognized'] as $version) {
    withArchive(
        static fn (ZipArchive $zip) => makeEyp($zip, coreXml(
            '<dc:identifier>ABC</dc:identifier><dc:subject>Konu</dc:subject><dc:creator>Kurum</dc:creator>'
            . '<version>' . $version . '</version><category>RESMIYAZISMA</category><contentType>application/eyazisma</contentType>',
        )),
        static function (string $path) use ($version): void {
            $package = new PackageReader($path);
            $result = (new PackageInspector())->inspect($package);
            if (
                $result->core?->version !== $version || $result->core?->identifier !== 'ABC'
                || $result->core?->subject !== 'Konu' || $result->core?->creator !== 'Kurum'
                || $result->core?->category !== 'RESMIYAZISMA' || $result->core?->contentType !== 'application/eyazisma'
                || count($result->componentsOf('elektronik_imza')) !== 1
                || $result->componentsOf('elektronik_imza')[0]->sourcePart !== 'digest/PaketOzeti.xml'
                || $result->componentsOf('elektronik_imza')[0]->partName !== 'Muhur/Seal.imz'
                || $result->componentsOf('bilinmeyen')[0]->externalTarget !== 'https://example.test/x'
            ) {
                throw new RuntimeException('EYP inspection returned incorrect evidence.');
            }
        },
    );
}

withArchive(
    static fn (ZipArchive $zip) => makePackage($zip, packageXml('')),
    static function (string $path): void {
        $result = (new PackageInspector())->inspect(new PackageReader($path));
        if ($result->core !== null || $result->components !== []) {
            throw new RuntimeException('Missing Core must remain unknown.');
        }
    },
);

withArchive(
    static function (ZipArchive $zip): void {
        makeEyp(
            $zip,
            coreXml('<version>2.1</version><category>RESMIYAZISMA/SIFRELI</category>'),
            '<Relationship Id="encrypted" Type="http://eyazisma.dpt/iliskiler/sifreliicerik" Target="/encrypted.bin"/>'
            . '<Relationship Id="encryptedInfo" Type="http://eyazisma.dpt/iliskiler/sifreliicerikbilgisi" Target="/info.xml"/>'
            . '<Relationship Id="update" Type="http://eyazisma.dpt/iliskiler/guncellemebilgisi" Target="/update.xml"/>'
            . '<Relationship Id="original" Type="http://eyazisma.dpt/iliskiler/orijinalpaket" Target="/original.eyp"/>',
        );
        foreach (['encrypted.bin', 'info.xml', 'update.xml', 'original.eyp'] as $name) {
            $zip->addFromString($name, 'fixture');
        }
    },
    static function (string $path): void {
        $result = (new PackageInspector())->inspect(new PackageReader($path));
        foreach (['sifreli_icerik', 'sifreli_icerik_bilgisi', 'guncelleme_bilgisi', 'orijinal_paket'] as $kind) {
            if (count($result->componentsOf($kind)) !== 1) {
                throw new RuntimeException('Missing component evidence: ' . $kind);
            }
        }
    },
);

withArchive(
    static fn (ZipArchive $zip) => makeEyp($zip, coreXml('<version>2.0</version><version>2.1</version>')),
    static fn (string $path) => expectInspectionFailure(
        static fn () => (new PackageInspector())->inspect(new PackageReader($path)),
        'Ambiguous',
        InspectionException::class,
    ),
);
withArchive(
    static fn (ZipArchive $zip) => makeEyp($zip, '<!DOCTYPE coreProperties [<!ENTITY x SYSTEM "file:///etc/passwd">]>' . coreXml('<version>&x;</version>')),
    static fn (string $path) => expectInspectionFailure(
        static fn () => (new PackageInspector())->inspect(new PackageReader($path)),
        'DTD',
        XmlException::class,
    ),
);
withArchive(
    static fn (ZipArchive $zip) => makeEyp(
        $zip,
        coreXml(''),
        '<Relationship Id="core2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="/meta/core.xml"/>',
    ),
    static fn (string $path) => expectInspectionFailure(
        static fn () => (new PackageInspector())->inspect(new PackageReader($path)),
        'Multiple Core',
        InspectionException::class,
    ),
);
