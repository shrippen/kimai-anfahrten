<?php

namespace KimaiPlugin\MileageBundle\Tests;

use PHPUnit\Framework\TestCase;

class TemplateTest extends TestCase
{
    /**
     * Older Twig (e.g. 3.22) escapes include() as an argument of a macro: the page shows the source of the map.
     */
    public function testNoIncludeGoesStraightIntoAMacro(): void
    {
        $views = \dirname(__DIR__) . '/Resources/views';
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($views, \FilesystemIterator::SKIP_DOTS)) as $file) {
            // the kit comes from Kante
            if (str_contains((string) $file, '/_kit/')) {
                continue;
            }
            if (preg_match('/\bkit\.\w+\((?:(?!\}\}).)*?\binclude\(/s', (string) file_get_contents((string) $file)) === 1) {
                $found[] = substr((string) $file, \strlen($views) + 1);
            }
        }

        self::assertSame([], $found);
    }
}
