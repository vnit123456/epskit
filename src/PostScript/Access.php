<?php

declare(strict_types=1);

namespace Epskit\PostScript;

/**
 * Access attributes of composite objects (PostScript Language Reference, section 3.3.2).
 */
final class Access
{
    public const NONE = 0;
    public const EXECUTE_ONLY = 1;
    public const READ_ONLY = 2;
    public const UNLIMITED = 3;
}
