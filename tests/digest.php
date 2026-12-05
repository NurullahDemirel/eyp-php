<?php

declare(strict_types=1);

use Eyp\Digest\DigestException;
use Eyp\Digest\DigestStatus;
use Eyp\Digest\DigestVerifier;
use Eyp\Opc\PackageReader;

function digestPairXml(string $algorithm, string $value): string
{
    return '<DigestMethod Algorithm="' . $algorithm . '"/><DigestValue>' . $value . '</DigestValue>';
}

function digestXml(string $reference, int $major = 2): string
{
    return '<PaketOzeti xmlns="urn:dpt:eyazisma:schema:xsd:PaketOzeti-' . $major . '" Id="ABC">'
        . $reference . '</PaketOzeti>';
}

function referenceXml(string $uri, string $contents, bool $external = false): string
{
    return '<Reference URI="' . $uri . '" Type="http://eyazisma.dpt/bilesen#'
        . ($external ? 'harici' : 'dahili') . '">' . $contents . '</Reference>';
}

function withDigest(string $xml, callable $test): void
{
    withArchive(
        static function (ZipArchive $zip) use ($xml): void {
            makePackage($zip, packageXml(''));
            $zip->addFromString('PaketOzeti/PaketOzeti.xml', $xml);
        },
        static fn (string $path) => $test(new PackageReader($path)),
    );
}

$sha256 = 'http://www.w3.org/2001/04/xmlenc#sha256';
$sha512 = 'http://www.w3.org/2001/04/xmlenc#sha512';
$sha384 = 'http://www.w3.org/2001/04/xmldsig-more#sha384';
$actual256 = base64_encode(hash('sha256', '<test/>', true));
$actual512 = base64_encode(hash('sha512', '<test/>', true));

withDigest(
    digestXml(referenceXml('/Ustveri/Ustveri.xml', digestPairXml($sha256, $actual256)), 1),
    static function (PackageReader $package): void {
        $report = (new DigestVerifier())->verify($package, 'PaketOzeti/PaketOzeti.xml', 'PaketOzeti', 1);
        if ($report->packageId !== 'ABC' || $report->checks[0]->status !== DigestStatus::Match) {
            throw new RuntimeException('Version 1 digest check failed.');
        }
    },
);

$item256 = '<DigestItem>' . digestPairXml($sha256, $actual256) . '</DigestItem>';
$item512 = '<DigestItem>' . digestPairXml($sha512, $actual512) . '</DigestItem>';
withDigest(
    digestXml(
        referenceXml('/Ustveri/Ustveri.xml', $item256 . $item512)
        . referenceXml('/missing', $item256)
        . referenceXml('/external', $item256, true)
        . referenceXml('/Muhur/Seal.imz', '<DigestItem>' . digestPairXml('urn:unsupported', 'YWJj') . '</DigestItem>'),
    ),
    static function (PackageReader $package): void {
        $report = (new DigestVerifier())->verify($package, 'PaketOzeti/PaketOzeti.xml', 'PaketOzeti', 2);
        $statuses = array_map(static fn ($check) => $check->status, $report->checks);
        if ($statuses !== [DigestStatus::Match, DigestStatus::Match, DigestStatus::Missing, DigestStatus::External, DigestStatus::UnsupportedAlgorithm]) {
            throw new RuntimeException('Digest status reporting is incorrect.');
        }
    },
);
withDigest(
    digestXml(referenceXml('/Ustveri/Ustveri.xml', '<DigestItem>' . digestPairXml($sha384, base64_encode(str_repeat('x', 48))) . '</DigestItem>')),
    static function (PackageReader $package): void {
        $report = (new DigestVerifier())->verify($package, 'PaketOzeti/PaketOzeti.xml', 'PaketOzeti', 2);
        if ($report->checks[0]->status !== DigestStatus::Mismatch) {
            throw new RuntimeException('Modified digest was not detected.');
        }
    },
);

$invalidDigests = [
    [digestXml(''), 'no references'],
    [digestXml(referenceXml('/Ustveri/Ustveri.xml', '')), 'no digest'],
    [digestXml(referenceXml('/../secret', $item256)), 'unsafe'],
    [digestXml(referenceXml('/Ustveri/Ustveri.xml', $item256 . $item256)), 'Duplicate digest algorithm'],
    [digestXml(referenceXml('/Ustveri/Ustveri.xml', '<DigestItem>' . digestPairXml($sha256, '!!!') . '</DigestItem>')), 'base64'],
    [digestXml(referenceXml('/Ustveri/Ustveri.xml', $item256) . referenceXml('/Ustveri/Ustveri.xml', $item512)), 'Duplicate digest reference'],
];
foreach ($invalidDigests as [$xml, $message]) {
    withDigest(
        $xml,
        static fn (PackageReader $package) => expectInspectionFailure(
            static fn () => (new DigestVerifier())->verify($package, 'PaketOzeti/PaketOzeti.xml', 'PaketOzeti', 2),
            $message,
            DigestException::class,
        ),
    );
}

withDigest(
    digestXml(referenceXml('/Ustveri/Ustveri.xml', $item256)),
    static fn (PackageReader $package) => expectFailure(
        static fn () => (new DigestVerifier(maxPartBytes: 6))->verify($package, 'PaketOzeti/PaketOzeti.xml', 'PaketOzeti', 2),
        'read limit',
    ),
);
