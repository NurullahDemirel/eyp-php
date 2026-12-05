<?php

declare(strict_types=1);

namespace Eyp\Inspection;

use DOMElement;
use Eyp\Opc\PackageReader;
use Eyp\Opc\Relationship;
use Eyp\Xml\SafeXml;

final class PackageInspector
{
    private const PREFIX = 'http://eyazisma.dpt/iliskiler/';
    private const CORE_REL = 'http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties';
    private const CORE_NS = 'http://schemas.openxmlformats.org/package/2006/metadata/core-properties';
    private const DC_NS = 'http://purl.org/dc/elements/1.1/';
    private const MAX_CORE_BYTES = 1048576;

    private const ROOT_TYPES = [
        self::CORE_REL => 'core',
        self::PREFIX . 'ustyazi' => 'ustyazi',
        self::PREFIX . 'ustveri' => 'ustveri',
        self::PREFIX . 'nihaiustveri' => 'nihaiustveri',
        self::PREFIX . 'ek' => 'ek',
        self::PREFIX . 'imzasizEk' => 'imzasiz_ek',
        self::PREFIX . 'belgehedef' => 'belgehedef',
        self::PREFIX . 'belgeimza' => 'belgeimza',
        self::PREFIX . 'parafozeti' => 'parafozeti',
        self::PREFIX . 'paketozeti' => 'paketozeti',
        self::PREFIX . 'nihaiozet' => 'nihaiozet',
        self::PREFIX . 'sifreliicerikbilgisi' => 'sifreli_icerik_bilgisi',
        self::PREFIX . 'sifreliicerik' => 'sifreli_icerik',
        self::PREFIX . 'guncellemebilgisi' => 'guncelleme_bilgisi',
        self::PREFIX . 'orijinalpaket' => 'orijinal_paket',
    ];

    private const CHILD_TYPES = [
        'parafozeti' => [self::PREFIX . 'parafimzacades' => 'paraf_imza'],
        'paketozeti' => [self::PREFIX . 'imzacades' => 'elektronik_imza'],
        'nihaiozet' => [self::PREFIX . 'muhurcades' => 'elektronik_muhur'],
    ];

    public function inspect(PackageReader $package): InspectionResult
    {
        $components = [];
        $cores = [];
        foreach ($package->rootRelationships() as $relationship) {
            $kind = self::ROOT_TYPES[$relationship->type] ?? 'bilinmeyen';
            $component = $this->component($package, $relationship, $kind, null);
            $components[] = $component;
            if ($kind === 'core') {
                $cores[] = $component;
            }
            if ($component->partName !== null && isset(self::CHILD_TYPES[$kind])) {
                foreach ($package->relationshipsFor($component->partName) as $child) {
                    $childKind = self::CHILD_TYPES[$kind][$child->type] ?? 'bilinmeyen';
                    $components[] = $this->component($package, $child, $childKind, $component->partName);
                }
            }
        }
        if (count($cores) > 1) {
            throw new InspectionException('Multiple Core relationships are ambiguous.');
        }
        if ($cores !== [] && $cores[0]->partName === null) {
            throw new InspectionException('Core relationship must refer to an internal part.');
        }

        return new InspectionResult(
            $cores === [] ? null : $this->readCore($package, $cores[0]->partName),
            $components,
        );
    }

    private function component(PackageReader $package, Relationship $relationship, string $kind, ?string $source): Component
    {
        return new Component(
            $kind,
            $relationship->id,
            $relationship->type,
            $source,
            $relationship->partName,
            $relationship->partName === null ? null : $package->contentType($relationship->partName),
            $relationship->external ? $relationship->target : null,
        );
    }

    private function readCore(PackageReader $package, string $part): CoreProperties
    {
        $root = SafeXml::root($package->readPart($part, self::MAX_CORE_BYTES), 'coreProperties', self::CORE_NS);
        $fields = [];
        $allowed = [
            self::DC_NS . '|identifier' => 'identifier',
            self::DC_NS . '|subject' => 'subject',
            self::DC_NS . '|creator' => 'creator',
            self::CORE_NS . '|version' => 'version',
            self::CORE_NS . '|category' => 'category',
            self::CORE_NS . '|contentType' => 'contentType',
        ];
        foreach ($root->childNodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $field = $allowed[$node->namespaceURI . '|' . $node->localName] ?? null;
            if ($field === null) {
                continue;
            }
            if (array_key_exists($field, $fields) || $node->childElementCount !== 0) {
                throw new InspectionException('Ambiguous or invalid Core field: ' . $field);
            }
            $fields[$field] = trim($node->textContent);
        }

        return new CoreProperties(
            $fields['identifier'] ?? null,
            $fields['version'] ?? null,
            $fields['category'] ?? null,
            $fields['contentType'] ?? null,
            $fields['subject'] ?? null,
            $fields['creator'] ?? null,
        );
    }
}
