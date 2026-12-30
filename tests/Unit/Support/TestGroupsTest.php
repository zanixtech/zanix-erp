<?php

namespace Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use Tests\Support\TestGroups;

class TestGroupsTest extends TestCase
{
    public function test_every_test_file_is_in_exactly_one_group(): void
    {
        $root = dirname(__DIR__, 3);
        $all = TestGroups::files($root);
        $this->assertContains('tests/Unit/Support/TestGroupsTest.php', $all);

        $split = TestGroups::split($root, 4);
        $this->assertCount(4, $split);
        $together = array_merge(...$split);
        sort($together);
        $this->assertSame($all, $together);
    }

    public function test_the_group_config_runs_only_its_files_with_the_same_settings(): void
    {
        $root = dirname(__DIR__, 3);
        $config = simplexml_load_string(TestGroups::config($root, ['tests/Unit/Support/TestGroupsTest.php']));
        $original = simplexml_load_file($root.'/phpunit.xml');

        $this->assertSame(['tests/Unit/Support/TestGroupsTest.php'], array_map(strval(...), $config->xpath('//testsuites/testsuite/*')));
        $this->assertSame($original->php->asXML(), $config->php->asXML());
    }
}
