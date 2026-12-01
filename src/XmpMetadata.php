<?php

declare(strict_types=1);

namespace Epskit;

use Epskit\Photoshop\ImageResources;

/**
 * XMP metadata for thumbnails: fields given by the caller and / or the document's own XMP packet copied
 * from the source file (without its embedded thumbnails and edit history, which only make it large).
 * The packet is written into the JPEG (APP1) or PNG (iTXt) by Render\ImageSize::embedXmp().
 */
final class XmpMetadata
{
    /** Largest packet written: one JPEG APP1 segment holds 65 502 bytes of XMP after its name. */
    public const MAX_BYTES = 65_000;

    /** Source packets larger than this are not parsed. */
    private const MAX_SOURCE = 8 << 20;

    private const NS = [
        'x' => 'adobe:ns:meta/',
        'rdf' => 'http://www.w3.org/1999/02/22-rdf-syntax-ns#',
        'dc' => 'http://purl.org/dc/elements/1.1/',
        'xmp' => 'http://ns.adobe.com/xap/1.0/',
        'xmpRights' => 'http://ns.adobe.com/xap/1.0/rights/',
        'photoshop' => 'http://ns.adobe.com/photoshop/1.0/',
        // other names given by the caller (e.g. an asset id) go into a namespace of their own
        'epskit' => 'urn:epskit:xmp:1.0/',
    ];

    /** Short names of the usual fields: [prefix, property, kind] (kind: text, alt, seq or bag). */
    private const FIELDS = [
        'title' => ['dc', 'title', 'alt'],
        'description' => ['dc', 'description', 'alt'],
        'creator' => ['dc', 'creator', 'seq'],
        'copyright' => ['dc', 'rights', 'alt'],
        'keywords' => ['dc', 'subject', 'bag'],
        'source' => ['dc', 'source', 'text'],
        'created' => ['xmp', 'CreateDate', 'text'],
        'rating' => ['xmp', 'Rating', 'text'],
        'credit' => ['photoshop', 'Credit', 'text'],
        'copyrightUrl' => ['xmpRights', 'WebStatement', 'text'],
    ];

    /** Parts of a document's packet left out of a thumbnail's (thumbnails, edit history, resources). */
    private const DROP = ['Thumbnails', 'History', 'DocumentAncestors', 'Manifest', 'Ingredients', 'Pantry', 'SwatchGroups',
        'Fonts', 'PlateNames', 'PageInfo', 'Versions'];

    /** Namespaces kept when a cleaned packet is still too large. */
    private const ESSENTIAL = ['dc', 'xmp', 'xmpRights', 'photoshop'];

    /**
     * The packet to write, or null when there is nothing to write.
     *
     * @param array<string, string|int|float|list<string>> $fields title, description, creator, copyright,
     *        keywords, source, created, rating, credit, copyrightUrl, or other names (stored as epskit:name);
     *        creator and keywords may be lists
     * @param string|null $source the document's own <x:xmpmeta> packet, to copy first
     */
    public static function packet(array $fields, ?string $source = null): ?string
    {
        if ($fields === [] && $source === null) {
            return null;
        }
        if (!class_exists(\DOMDocument::class)) {
            throw new EpskitException('ext-dom is needed to write metadata');
        }
        $doc = $source !== null ? self::load($source) : null;
        if ($doc === null && $fields === []) {
            return null;
        }
        $doc ??= self::empty();
        $desc = self::description($doc);
        foreach ($fields as $name => $value) {
            [$prefix, $local, $kind] = self::FIELDS[$name] ?? ['epskit', self::localName((string) $name), 'text'];
            self::remove($doc, self::NS[$prefix], $local);
            if ($desc->lookupNamespaceURI($prefix) !== self::NS[$prefix]) {
                $desc->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:' . $prefix, self::NS[$prefix]);
            }
            self::property($desc, $prefix, $local, $kind, $value);
        }
        $xml = self::serialize($doc);
        if (strlen($xml) > self::MAX_BYTES && $source !== null) {
            // keep the essential namespaces only, then give up the document's packet
            self::keepEssential($doc);
            $xml = self::serialize($doc);
            if (strlen($xml) > self::MAX_BYTES) {
                return self::packet($fields);
            }
        }
        if (strlen($xml) > self::MAX_BYTES) {
            throw new EpskitException(sprintf('metadata of %d bytes is too large (at most %d)', strlen($xml), self::MAX_BYTES));
        }

        return $xml;
    }

    /**
     * The document's XMP packet (<x:xmpmeta>…</x:xmpmeta>) in file contents: the first packet in the file
     * (later ones usually belong to placed images), else Photoshop's XMP resource (1060). Null when none.
     */
    public static function find(string $data): ?string
    {
        $start = strpos($data, '<x:xmpmeta');
        if ($start !== false) {
            $end = strpos($data, '</x:xmpmeta>', $start);
            if ($end !== false) {
                return substr($data, $start, $end + 12 - $start);
            }
        }
        $res = str_contains($data, '%BeginPhotoshop') ? ImageResources::fromPostScript($data) : null;
        $xmp = $res?->get(1060);

        return $xmp !== null && $xmp !== '' ? self::find($xmp) : null;
    }

    /** The same for a file on disk, read in blocks (large PDF files are not loaded). */
    public static function findInFile(string $path, int $maxScan = 256 << 20): ?string
    {
        $h = @fopen($path, 'rb');
        if ($h === false) {
            throw new EpskitException('cannot read ' . $path);
        }
        try {
            $buf = '';
            $read = 0;
            while (!feof($h) && $read < $maxScan) {
                $chunk = (string) fread($h, 1 << 20);
                $read += strlen($chunk);
                $buf .= $chunk;
                $start = strpos($buf, '<x:xmpmeta');
                if ($start === false) {
                    $buf = substr($buf, -16); // a tag cut between two blocks
                    continue;
                }
                $buf = substr($buf, $start);
                while (!str_contains($buf, '</x:xmpmeta>') && !feof($h) && strlen($buf) <= self::MAX_SOURCE) {
                    $buf .= (string) fread($h, 1 << 20);
                }

                return self::find($buf);
            }

            return null;
        } finally {
            fclose($h);
        }
    }

    private static function load(string $xml): ?\DOMDocument
    {
        if (strlen($xml) > self::MAX_SOURCE || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            return null;
        }
        $doc = new \DOMDocument();
        $saved = libxml_use_internal_errors(true);
        try {
            // no DTD, no entities, no network: the packet comes from an untrusted file
            $ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($saved);
        }
        if (!$ok || $doc->documentElement === null || $doc->getElementsByTagNameNS(self::NS['rdf'], 'RDF')->length === 0) {
            return null;
        }
        // thumbnails, history and the like, as elements or as attributes
        $xpath = new \DOMXPath($doc);
        foreach (self::DROP as $local) {
            foreach (iterator_to_array($xpath->query("//*[local-name()='$local']") ?: []) as $n) {
                $n->parentNode?->removeChild($n);
            }
            foreach (iterator_to_array($xpath->query("//@*[local-name()='$local']") ?: []) as $a) {
                if ($a instanceof \DOMAttr) {
                    $a->ownerElement?->removeAttributeNode($a);
                }
            }
        }

        return $doc;
    }

    private static function empty(): \DOMDocument
    {
        $doc = new \DOMDocument();
        $meta = $doc->createElementNS(self::NS['x'], 'x:xmpmeta');
        $doc->appendChild($meta);
        $meta->appendChild($doc->createElementNS(self::NS['rdf'], 'rdf:RDF'));

        return $doc;
    }

    /** The rdf:Description the fields go into (the first one, or a new one). */
    private static function description(\DOMDocument $doc): \DOMElement
    {
        $found = $doc->getElementsByTagNameNS(self::NS['rdf'], 'Description')->item(0);
        if ($found instanceof \DOMElement) {
            return $found;
        }
        $rdf = $doc->getElementsByTagNameNS(self::NS['rdf'], 'RDF')->item(0);
        $desc = $doc->createElementNS(self::NS['rdf'], 'rdf:Description');
        $desc->setAttributeNS(self::NS['rdf'], 'rdf:about', '');
        $rdf?->appendChild($desc);

        return $desc;
    }

    /** Removes a property, written as an element or as an attribute of an rdf:Description. */
    private static function remove(\DOMDocument $doc, string $ns, string $local): void
    {
        foreach (iterator_to_array($doc->getElementsByTagNameNS($ns, $local)) as $n) {
            $n->parentNode?->removeChild($n);
        }
        foreach ($doc->getElementsByTagNameNS(self::NS['rdf'], 'Description') as $d) {
            if ($d instanceof \DOMElement && $d->hasAttributeNS($ns, $local)) {
                $d->removeAttributeNS($ns, $local);
            }
        }
    }

    /** Adds the property to $desc (in the tree first, so its children reuse the declared namespaces). */
    private static function property(\DOMElement $desc, string $prefix, string $local, string $kind, mixed $value): void
    {
        $doc = $desc->ownerDocument ?? throw new EpskitException('detached description');
        $values = is_array($value) ? array_values($value) : [$value];
        foreach ($values as $v) {
            if (!is_string($v) && !is_int($v) && !is_float($v)) {
                throw new EpskitException(sprintf('metadata %s: values must be text', $local));
            }
        }
        $values = array_map(static fn ($v): string => self::text((string) $v), $values);
        $el = $desc->appendChild($doc->createElementNS(self::NS[$prefix], $prefix . ':' . $local));
        if ($kind === 'text') {
            $el->appendChild($doc->createTextNode(implode(', ', $values)));

            return;
        }
        $container = $el->appendChild($doc->createElementNS(self::NS['rdf'], 'rdf:' . ['alt' => 'Alt', 'seq' => 'Seq', 'bag' => 'Bag'][$kind]));
        foreach ($kind === 'alt' ? [implode(', ', $values)] : $values as $v) {
            $li = $container->appendChild($doc->createElementNS(self::NS['rdf'], 'rdf:li'));
            $li->appendChild($doc->createTextNode($v));
            if ($kind === 'alt') {
                $li->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:lang', 'x-default');
            }
        }
    }

    /** Valid UTF-8 text without control characters (which XML cannot hold). */
    private static function text(string $s): string
    {
        if (!mb_check_encoding($s, 'UTF-8')) {
            throw new EpskitException('metadata values must be UTF-8 text');
        }

        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $s);
    }

    private static function localName(string $name): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_.-]{0,63}$/D', $name) !== 1) {
            throw new EpskitException('metadata names are letters, digits, "_", "." and "-" (not ' . json_encode($name) . ')');
        }

        return $name;
    }

    private static function keepEssential(\DOMDocument $doc): void
    {
        $keep = array_map(static fn (string $p): string => self::NS[$p], [...self::ESSENTIAL, 'epskit', 'rdf', 'x']);
        foreach ($doc->getElementsByTagNameNS(self::NS['rdf'], 'Description') as $d) {
            foreach (iterator_to_array($d->childNodes) as $c) {
                if ($c instanceof \DOMElement && !in_array($c->namespaceURI, $keep, true)) {
                    $d->removeChild($c);
                }
            }
            foreach (iterator_to_array($d->attributes ?? []) as $a) {
                if ($a instanceof \DOMAttr && $a->namespaceURI !== null && !in_array($a->namespaceURI, $keep, true)) {
                    $d->removeAttributeNode($a);
                }
            }
        }
    }

    private static function serialize(\DOMDocument $doc): string
    {
        $doc->formatOutput = false;
        $body = (string) $doc->saveXML($doc->documentElement);

        return "<?xpacket begin=\"\u{FEFF}\" id=\"W5M0MpCehiHzreSzNTczkc9d\"?>\n" . $body . "\n<?xpacket end=\"r\"?>";
    }
}
