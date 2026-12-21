<?php

declare(strict_types=1);

namespace Inverge\Nexus;

/**
 * The SDK's version — the one place it is set (`tools/release.sh` bumps it).
 * Merging dev → main with a new version here tags it, and Packagist publishes
 * the tag.
 */
final class Version
{
    public const VERSION = '1.13.1';
}
