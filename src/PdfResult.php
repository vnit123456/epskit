<?php

declare(strict_types=1);

namespace Epskit;

/**
 * The outcome of an EPS → PDF conversion. A PDF is produced even when the program stopped on an error:
 * it then holds what was painted before the error ($complete is false, $failure says why).
 */
final class PdfResult
{
    /**
     * @param array{error: string, command: string, offset: int|null}|null $failure
     * @param list<string> $warnings features not converted yet, substituted fonts…
     * @param array<string, int> $counts painting operations received
     */
    public function __construct(
        public readonly string $pdf,
        public readonly bool $complete,
        public readonly ?array $failure,
        public readonly array $warnings,
        public readonly array $counts,
        public readonly int $milliseconds,
    ) {
    }
}
