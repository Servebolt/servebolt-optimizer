<?php

namespace Unit;

use Servebolt\Optimizer\DatabaseOptimizer\DatabaseChecks;
use Servebolt\Optimizer\DatabaseOptimizer\DatabaseOptimizer;
use ServeboltWPUnitTestCase;

class DatabaseChecksTest extends ServeboltWPUnitTestCase
{
    /**
     * @dataProvider postMetaIndexProvider
     *
     * @param string[] $indexedColumns Columns in the order "SHOW INDEX" returns them.
     * @param bool $expected
     */
    public function testPostMetaIndexDetection(array $indexedColumns, bool $expected): void
    {
        global $wpdb;
        $this->fakeIndexedColumns($wpdb->postmeta, $indexedColumns);

        $this->assertSame($expected, $this->getPostMetaCheck()['has_index']);

        // The index creation must agree with what we display.
        $this->assertSame(
            $expected,
            DatabaseOptimizer::tableHasIndexOnColumn($wpdb->postmeta, 'meta_value')
        );
    }

    public function postMetaIndexProvider(): array
    {
        return [
            'matching column is followed by another index' => [['meta_id', 'meta_key', 'meta_value', 'post_id'], true],
            'matching column is last'                      => [['meta_id', 'post_id', 'meta_key', 'meta_value'], true],
            'no matching column'                           => [['meta_id', 'post_id', 'meta_key'], false],
            'no indexes'                                   => [[], false],
        ];
    }

    public function testThatCheckingIndexesDoesNotScheduleCron(): void
    {
        $hook = 'sb_optimizer_cron_hook_analyze_tables';
        DatabaseOptimizer::destroyInstance();
        wp_clear_scheduled_hook($hook);

        DatabaseChecks::getInstance()->tablesToHaveIndexed();

        $this->assertFalse(wp_next_scheduled($hook));
    }

    /**
     * Get the check result for the post meta table of the current site.
     */
    private function getPostMetaCheck(): array
    {
        global $wpdb;
        foreach (DatabaseChecks::getInstance()->tablesToHaveIndexed() as $table) {
            if ($table['name'] === $wpdb->postmeta) {
                return $table;
            }
        }
        $this->fail('Post meta table was not checked.');
    }

    /**
     * Replace the "SHOW INDEX"-result for a table. The filter is removed by WP_UnitTestCase on tear down.
     */
    private function fakeIndexedColumns(string $tableName, array $columns): void
    {
        add_filter('query', function ($query) use ($tableName, $columns) {
            if ($query !== "SHOW INDEX FROM {$tableName}") {
                return $query;
            }
            if (!$columns) {
                return 'SELECT 1 FROM DUAL WHERE 1 = 0';
            }
            return implode(' UNION ALL ', array_map(function ($column) {
                return "SELECT '{$column}' AS Column_name";
            }, $columns));
        });
    }
}
