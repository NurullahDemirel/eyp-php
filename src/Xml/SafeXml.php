<?php

declare(strict_types=1);

namespace Eyp\Xml;

use DOMDocument;
use DOMElement;

final class SafeXml
{
    public static function root(string $xml, string $localName, string $namespace): DOMElement
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument();
            if (!$document->loadXML($xml, LIBXML_NONET) || $document->doctype !== null) {
                throw new XmlException('Invalid XML or prohibited DTD.');
            }
            $root = $document->documentElement;
            if ($root === null || $root->localName !== $localName || $root->namespaceURI !== $namespace) {
                throw new XmlException('Unexpected XML root or namespace.');
            }

            return $root;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
