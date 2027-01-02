<?php

declare(strict_types=1);

// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses

namespace KokoAnalytics\Tests;

use KokoAnalytics\Import\Plausible_Importer;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class PlausibleImporterTest extends TestCase
{
    private \wpdb $original_db;

    protected function setUp(): void
    {
        $this->original_db = $GLOBALS['wpdb'];
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->original_db;
    }

    public function testImportsPageStatsWithNormalizedPathAndPostId(): void
    {
        $db = $this->import('import_page_stats', [
            'date,hostname,page,visits,visitors,pageviews',
            '2026-09-01,example.com,/first/?utm_source=newsletter,3,2,4',
            '2026-10-01,example.com,/first/,1,1,1',
        ]);

        self::assertSame(
            ['/first/'],
            $db->getPreparedParameters('INSERT IGNORE INTO wp_koko_analytics_paths')
        );
        self::assertSame(
            ['2026-09-01', 11, 5, '2', '4'],
            $db->getPreparedParameters('INSERT INTO wp_koko_analytics_post_stats')
        );
    }

    public function testImportsReferrerStatsWithNormalizedReferrers(): void
    {
        $db = $this->import('import_referrer_stats', [
            'date,source,referrer,utm_source,pageviews,visitors',
            '2026-09-01,Facebook,l.facebook.com,,4,2',
            '2026-09-01,npmjs.com,npmjs.com/package/koko,,3,1',
            '2026-09-01,Android,android-app://com.reddit.frontpage,,2,1',
            '2026-09-01,Direct / None,,,9,9',
        ]);

        self::assertSame(
            ['facebook.com', 'npmjs.com', 'reddit.com'],
            $db->getPreparedParameters('INSERT IGNORE INTO wp_koko_analytics_referrer_labels')
        );
        self::assertSame(
            ['2026-09-01', 21, '2', '4', '2026-09-01', 22, '1', '3', '2026-09-01', 23, '1', '2'],
            $db->getPreparedParameters('INSERT INTO wp_koko_analytics_referrer_stats')
        );
    }

    /**
     * @param array<int, string> $lines
     */
    private function import(string $method, array $lines): PlausibleImporterTestDb
    {
        $db              = new PlausibleImporterTestDb();
        $GLOBALS['wpdb'] = $db;

        $fh = fopen('php://memory', 'r+');
        fwrite($fh, implode("\n", $lines));
        rewind($fh);
        $header = fgetcsv($fh, 1024, ',', '"', '');

        (new ReflectionMethod(Plausible_Importer::class, $method))->invoke(new Plausible_Importer(), $fh, $header, '2026-09-01', '2026-09-30');
        fclose($fh);

        return $db;
    }
}

class PlausibleImporterTestDb extends \wpdb
{
    public $prefix = 'wp_';
    public $last_error = '';

    /** @var array<int, array{query: string, parameters: array}> */
    private array $prepared = [];

    public function __construct()
    {
    }

    public function prepare($query, ...$params)
    {
        $this->prepared[] = [
            'query' => $query,
            'parameters' => $params[0] ?? [],
        ];
        return $query;
    }

    public function query($query)
    {
        return true;
    }

    public function get_results($query = null, $output = 'OBJECT')
    {
        if (str_contains($query, 'koko_analytics_paths')) {
            return [(object) ['id' => 11, 'path' => '/first/']];
        }

        return [
            (object) ['id' => 21, 'value' => 'facebook.com'],
            (object) ['id' => 22, 'value' => 'npmjs.com'],
            (object) ['id' => 23, 'value' => 'reddit.com'],
        ];
    }

    /**
     * @return array<int, mixed>
     */
    public function getPreparedParameters(string $query_fragment): array
    {
        foreach ($this->prepared as $call) {
            if (str_contains($call['query'], $query_fragment)) {
                return $call['parameters'];
            }
        }

        return [];
    }
}
