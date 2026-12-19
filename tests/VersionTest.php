<?php

declare(strict_types=1);

namespace Inverge\Nexus\Tests;

use Inverge\Nexus\Version;
use PHPUnit\Framework\TestCase;

final class VersionTest extends TestCase
{
    public function testTheNewestChangelogSectionIsUnreleasedOrThisVersion(): void
    {
        $lines = file(__DIR__ . '/../CHANGELOG.md', FILE_IGNORE_NEW_LINES) ?: [];
        $first = '';
        foreach ($lines as $line) {
            if (str_starts_with($line, '## ')) {
                $first = $line;
                break;
            }
        }
        $this->assertTrue(str_starts_with($first, '## [Unreleased]') || str_starts_with($first, '## [' . Version::VERSION . ']'), $first);
    }
}
