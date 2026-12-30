<?php

// Writes phpunit.group.xml with one group of the test files:
//   php .github/test-group.php 1 4   (the first of four)
//   php artisan test --parallel --configuration=phpunit.group.xml

use Tests\Support\TestGroups;

require __DIR__.'/../tests/Support/TestGroups.php';

$root = dirname(__DIR__);
[$group, $groups] = [(int) ($argv[1] ?? 0), (int) ($argv[2] ?? 0)];
if ($group < 1 || $group > $groups) {
    fwrite(STDERR, "Say which group of how many, for example: php .github/test-group.php 1 4\n");
    exit(1);
}

$files = TestGroups::split($root, $groups)[$group - 1];
file_put_contents($root.'/phpunit.group.xml', TestGroups::config($root, $files));
echo "Group {$group} of {$groups}: ".count($files)." test files\n";
