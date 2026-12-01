<?php

declare(strict_types=1);

namespace Epskit;

/**
 * An EPS (or plain PostScript) file held in memory: locates the PostScript section, the optional
 * DOS EPS binary header with its TIFF / WMF previews, and the DSC header comments.
 */
final class EpsFile
{
    /** How far into the file a "%!PS" signature is searched when there is no DOS header (MacBinary, Ctrl-D…). */
    private const SIGNATURE_SEARCH = 1024;

    private ?DscComments $dsc = null;
    private ?string $postScript = null;

    private function __construct(
        private readonly string $data,
        private readonly ?DosHeader $dosHeader,
        private readonly int $psOffset,
        private readonly int $psLength,
    ) {
    }

    /** @throws EpskitException when the data is not an EPS / PostScript file */
    public static function fromString(string $data): self
    {
        $dos = DosHeader::parse($data);
        if ($dos !== null) {
            $section = DosHeader::section($dos->psOffset, $dos->psLength, strlen($data));
            if ($section === null) {
                throw new EpskitException('DOS EPS header points to an invalid PostScript section');
            }

            return new self($data, $dos, $section[0], $section[1]);
        }
        $pos = strpos(substr($data, 0, self::SIGNATURE_SEARCH), '%!PS');
        if ($pos === false) {
            throw new EpskitException('Not an EPS file: no DOS EPS header and no %!PS signature');
        }

        return new self($data, null, $pos, strlen($data) - $pos);
    }

    /** @throws EpskitException when the file cannot be read or is not an EPS file */
    public static function fromFile(string $path): self
    {
        $data = @file_get_contents($path);
        if ($data === false) {
            throw new EpskitException('Cannot read file: ' . $path);
        }

        return self::fromString($data);
    }

    /** The whole file as given. */
    public function data(): string
    {
        return $this->data;
    }

    public function dosHeader(): ?DosHeader
    {
        return $this->dosHeader;
    }

    /** The PostScript section (the whole file when there is no DOS header). */
    public function postScript(): string
    {
        return $this->postScript ??= substr($this->data, $this->psOffset, $this->psLength);
    }

    /** Raw TIFF preview from the DOS header, or null. */
    public function dosTiff(): ?string
    {
        return $this->dosSection($this->dosHeader?->tiffOffset ?? 0, $this->dosHeader?->tiffLength ?? 0);
    }

    /** Raw Windows Metafile preview from the DOS header, or null. */
    public function dosWmf(): ?string
    {
        return $this->dosSection($this->dosHeader?->wmfOffset ?? 0, $this->dosHeader?->wmfLength ?? 0);
    }

    public function dsc(): DscComments
    {
        return $this->dsc ??= DscComments::parse($this->postScript());
    }

    public function isEpsf(): bool
    {
        return $this->dsc()->isEpsf();
    }

    /** @return array{float, float, float, float}|null */
    public function boundingBox(): ?array
    {
        return $this->dsc()->boundingBox();
    }

    /** The ICC profile the file declares for its colors (%%BeginICCProfile, written by Photoshop), or null. */
    public function iccProfile(): ?Pdf\IccProfile
    {
        return Pdf\IccProfile::fromPostScript($this->postScript());
    }

    private function dosSection(int $offset, int $length): ?string
    {
        if ($this->dosHeader === null) {
            return null;
        }
        $section = DosHeader::section($offset, $length, strlen($this->data));

        return $section === null ? null : substr($this->data, $section[0], $section[1]);
    }
}
