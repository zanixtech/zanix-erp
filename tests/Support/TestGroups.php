<?php

namespace Tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Splits the test files into groups, so CI can run them on several machines
 * at once (.github/workflows/ci.yml). Every file is in exactly one group.
 */
class TestGroups
{
    /** @return list<string> every test file phpunit.xml runs, relative to the project, sorted */
    public static function files(string $root): array
    {
        $files = [];
        $config = simplexml_load_file($root.'/phpunit.xml');
        foreach ($config->xpath('//testsuites/testsuite/directory') as $directory) {
            $found = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS));
            foreach ($found as $file) {
                if (str_ends_with($file->getFilename(), 'Test.php')) {
                    $files[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }
        sort($files);

        return array_values(array_unique($files));
    }

    /**
     * The files with the most tests first, each to the group with the fewest tests so far.
     *
     * @return list<list<string>>
     */
    public static function split(string $root, int $groups): array
    {
        $weights = [];
        foreach (self::files($root) as $file) {
            $weights[$file] = 1 + preg_match_all('/function test|#\[Test\]/', file_get_contents($root.'/'.$file));
        }
        arsort($weights); // stable: equal weights stay in name order, so every machine gets the same split

        $split = array_fill(0, $groups, []);
        $totals = array_fill(0, $groups, 0);
        foreach ($weights as $file => $weight) {
            $lightest = array_search(min($totals), $totals, true);
            $split[$lightest][] = $file;
            $totals[$lightest] += $weight;
        }

        return $split;
    }

    /** phpunit.xml with only the given files as its tests; everything else stays the same. */
    public static function config(string $root, array $files): string
    {
        $suite = '<testsuites><testsuite name="Group">'
            .implode('', array_map(fn (string $file) => '<file>'.htmlspecialchars($file, ENT_XML1).'</file>', $files))
            .'</testsuite></testsuites>';

        return preg_replace_callback('#<testsuites>.*</testsuites>#s', fn () => $suite, file_get_contents($root.'/phpunit.xml'));
    }
}
