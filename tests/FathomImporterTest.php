<?php

declare(strict_types=1);

// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses

namespace KokoAnalytics\Tests;

use Exception;
use KokoAnalytics\Import\Fathom_Importer;
use PHPUnit\Framework\TestCase;

final class FathomImporterTest extends TestCase
{
    private \wpdb $original_db;
    private string $file;

    protected function setUp(): void
    {
        $this->original_db = $GLOBALS['wpdb'];
        $this->file        = (string) tempnam(sys_get_temp_dir(), 'koko-fathom-');
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = $this->original_db;
        @unlink($this->file);
    }

    public function testImportsSitePageAndReferrerStatsFromFathomExport(): void
    {
        file_put_contents($this->file, implode("\n", [
            "\xEF\xBB\xBFdate,country,browser,country_code,state,city,device_type,utm_source,utm_medium,utm_campaign,utm_term,utm_content,ai_source,referrer_hostname,referrer_pathname,hostname,pathname,operating_system,pageviews,visits,uniques,bounce_rate,avg_time_on_page",
            '2026-09-01,Netherlands,Chrome,NL,"North Holland",Amsterdam,Phone,,,,,,,www.google.com,/,https://example.com,/first/,AndroidOS,4,2,2,0,30.5',
            '2026-09-01,Belgium,Chrome,BE,Flanders,Meldert,Desktop,,,,,,,,,https://example.com,/first/,Windows,2,1,1,0,29',
            '2026-09-01,  ,,  ,,,,,,,,,,,,https://example.com,/second/,,0,0,0,0,1800',
            '2026-10-01,Netherlands,Safari,NL,Utrecht,Utrecht,Phone,,,,,,,www.google.com,/,https://example.com,/first/,iOS,2,1,1,0,10',
            '',
        ]));

        $db              = new FathomImporterTestDb();
        $GLOBALS['wpdb'] = $db;

        (new Fathom_Importer())->import_file($this->file, '2026-09-01', '2026-09-30');

        self::assertSame(
            ['2026-09-01', 3, 6],
            $db->getPreparedParameters('INSERT INTO wp_koko_analytics_site_stats')
        );
        self::assertSame(
            ['2026-09-01', 11, 5, 3, 6],
            $db->getPreparedParameters('INSERT INTO wp_koko_analytics_post_stats')
        );
        self::assertSame(
            ['2026-09-01', 12, 2, 4],
            $db->getPreparedParameters('INSERT INTO wp_koko_analytics_referrer_stats')
        );
        self::assertSame(
            ['google.com'],
            $db->getPreparedParameters('INSERT IGNORE INTO wp_koko_analytics_referrer_labels')
        );
    }

    public function testImportsSiteStatsFromExportWithoutPageOrReferrerDimensions(): void
    {
        file_put_contents($this->file, "date,pageviews,visits,uniques,bounce_rate,avg_time_on_page\n2026-09-01,10,4,3,0,12\n");

        $db              = new FathomImporterTestDb();
        $GLOBALS['wpdb'] = $db;

        (new Fathom_Importer())->import_file($this->file, '2026-09-01', '2026-09-30');

        self::assertSame(['2026-09-01', 3, 10], $db->getPreparedParameters('INSERT INTO wp_koko_analytics_site_stats'));
        self::assertSame([], $db->getPreparedParameters('INSERT INTO wp_koko_analytics_post_stats'));
        self::assertSame([], $db->getPreparedParameters('INSERT INTO wp_koko_analytics_referrer_stats'));
    }

    public function testThrowsOnUnsupportedFile(): void
    {
        file_put_contents($this->file, "date,pageviews,visits\n2026-09-01,10,4\n");

        $GLOBALS['wpdb'] = new FathomImporterTestDb();

        $this->expectException(Exception::class);
        (new Fathom_Importer())->import_file($this->file, '2026-09-01', '2026-09-30');
    }
}

class FathomImporterTestDb extends \wpdb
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

        return [(object) ['id' => 12, 'value' => 'google.com']];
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
