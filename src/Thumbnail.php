<?php

declare(strict_types=1);

namespace Epskit;

/** An image made by Thumbnailer. */
final class Thumbnail
{
    public const SOURCE_PDF = 'pdf';
    public const SOURCE_POSTSCRIPT = 'postscript';

    /**
     * @param string $image PNG or JPEG file bytes
     * @param string $source SOURCE_PDF (PDF, Illustrator 9+ .ai) or SOURCE_POSTSCRIPT (EPS, PostScript, older .ai)
     * @param PdfResult|null $conversion the EPS → PDF conversion (PostScript sources), with its warnings
     */
    public function __construct(
        public readonly string $image,
        public readonly string $format,
        public readonly int $width,
        public readonly int $height,
        public readonly string $source,
        public readonly ?PdfResult $conversion = null,
        public readonly int $milliseconds = 0,
    ) {
    }

    /**
     * Warnings of the conversion (fonts substituted, features not converted…), first the error that stopped
     * the PostScript program when it did not finish (the image then shows what was drawn before).
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        $c = $this->conversion;
        if ($c === null) {
            return [];
        }
        $stop = !$c->complete && $c->failure !== null
            ? ['not complete: PostScript error ' . ($c->failure['error'] ?? '?') . ' in ' . ($c->failure['command'] ?? '?')] : [];

        return array_merge($stop, $c->warnings);
    }

    public function save(string $path): void
    {
        if (file_put_contents($path, $this->image) === false) {
            throw new EpskitException('cannot write ' . $path);
        }
    }
}
