<?php

declare(strict_types=1);

namespace KokoAnalytics\Tests;

use KokoAnalytics\Stats;
use PHPUnit\Framework\TestCase;

final class StatsTest extends TestCase
{
    private Stats $stats;

    protected function setUp(): void
    {
        $this->stats = new Stats();
    }

    public function testGenerateDateRangeByDay(): void
    {
        $result = $this->stats->generate_date_range('2025-01-01', '2025-01-05', 'day');
        self::assertEquals(['2025-01-01', '2025-01-02', '2025-01-03', '2025-01-04', '2025-01-05'], $result);
    }

    public function testGenerateDateRangeSingleDay(): void
    {
        $result = $this->stats->generate_date_range('2025-03-15', '2025-03-15', 'day');
        self::assertEquals(['2025-03-15'], $result);
    }

    public function testGenerateDateRangeByWeekStartingSunday(): void
    {
        // 2025-01-08 is a Wednesday; aligned back to the previous Sunday (2025-01-05)
        update_option('start_of_week', 0);
        $result = $this->stats->generate_date_range('2025-01-08', '2025-01-22', 'week');
        self::assertEquals(['2025-01-05', '2025-01-12', '2025-01-19'], $result);
    }

    public function testGenerateDateRangeByWeekStartingMonday(): void
    {
        // 2025-01-08 is a Wednesday; aligned back to the previous Monday (2025-01-06)
        update_option('start_of_week', 1);
        $result = $this->stats->generate_date_range('2025-01-08', '2025-01-22', 'week');
        self::assertEquals(['2025-01-06', '2025-01-13', '2025-01-20'], $result);
    }

    public function testGenerateDateRangeByWeekStartAlreadyAligned(): void
    {
        // 2025-01-06 is a Monday; no alignment needed when week starts on Monday
        update_option('start_of_week', 1);
        $result = $this->stats->generate_date_range('2025-01-06', '2025-01-19', 'week');
        self::assertEquals(['2025-01-06', '2025-01-13'], $result);
    }

    public function testGenerateDateRangeByMonth(): void
    {
        // Start mid-month; aligns to first day of month
        $result = $this->stats->generate_date_range('2025-01-15', '2025-03-10', 'month');
        self::assertEquals(['2025-01-01', '2025-02-01', '2025-03-01'], $result);
    }

    public function testGenerateDateRangeByMonthAlreadyAligned(): void
    {
        $result = $this->stats->generate_date_range('2025-01-01', '2025-02-01', 'month');
        self::assertEquals(['2025-01-01', '2025-02-01'], $result);
    }

    public function testGenerateDateRangeByYear(): void
    {
        // Start mid-year; aligns to Jan 1st of that year
        $result = $this->stats->generate_date_range('2024-06-15', '2025-03-10', 'year');
        self::assertEquals(['2024-01-01', '2025-01-01'], $result);
    }

    public function testGenerateDateRangeByYearAlreadyAligned(): void
    {
        $result = $this->stats->generate_date_range('2024-01-01', '2024-12-31', 'year');
        self::assertEquals(['2024-01-01'], $result);
    }

    public function testGetStatsReportsAtLeastOneVisitorWhenThereArePageviews(): void
    {
        $db = new class extends \wpdb {
            public $prefix = 'wp_';

            public function __construct()
            {
            }

            public function get_results($query = null, $output = null): array
            {
                return [
                    (object) ['date' => '2025-01-01', 'visitors' => '0', 'pageviews' => '3'],
                    (object) ['date' => '2025-01-02', 'visitors' => '2', 'pageviews' => '5'],
                    (object) ['date' => '2025-01-03', 'visitors' => '0', 'pageviews' => '0'],
                ];
            }
        };
        $result = (new Stats($db))->get_stats('2025-01-01', '2025-01-04', 'day');

        self::assertCount(4, $result);
        self::assertSame(1, $result[0]->visitors);
        self::assertSame(3, $result[0]->pageviews);
        self::assertSame(2, $result[1]->visitors);
        self::assertSame(0, $result[2]->visitors);
        self::assertSame(0, $result[3]->visitors);
    }

    public function testGetPostsHidesPostsTheCurrentUserCanNotRead(): void
    {
        global $posts_by_id, $current_user_can;
        $db = new class extends \wpdb {
            public function __construct()
            {
            }

            public function get_results($query = null, $output = null): array
            {
                return [
                    (object) ['post_id' => '42', 'path' => '/private-slug/', 'label' => '/private-slug/', 'visitors' => '1', 'pageviews' => '3'],
                    (object) ['post_id' => '0', 'path' => '/archive/', 'label' => '/archive/', 'visitors' => '1', 'pageviews' => '1'],
                ];
            }
        };
        $stats = new Stats($db);
        $posts_by_id = [
            42 => (object) [
                'ID' => 42,
                'post_type' => 'post',
                'post_status' => 'private',
                'post_title' => 'Private: Secret title',
                'post_name' => 'private-slug',
            ],
        ];

        try {
            // guest
            $current_user_can = false;
            [$hidden, $archive] = $stats->get_posts('2026-01-01', '2026-01-01');
            self::assertSame(42, $hidden->post_id);
            self::assertSame('#42', $hidden->label);
            self::assertSame('#42', $hidden->post_title);
            self::assertSame('/?p=42', $hidden->path);
            self::assertSame('/?p=42', $hidden->post_permalink);
            self::assertSame(3, $hidden->pageviews);
            self::assertSame('/archive/', $archive->label);
            self::assertSame('/archive/', $archive->path);

            // user that can read the private post
            $current_user_can = static fn ($capability, $id = null) => $capability === 'read_post' && $id === 42;
            $visible = $stats->get_posts('2026-01-01', '2026-01-01')[0];
            self::assertSame('Private: Secret title', $visible->label);
            self::assertSame('Private: Secret title', $visible->post_title);
            self::assertSame('/private-slug/', $visible->path);
        } finally {
            $posts_by_id = [];
            $current_user_can = false;
        }
    }
}
