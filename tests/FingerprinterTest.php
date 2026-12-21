<?php

declare(strict_types=1);

namespace KokoAnalytics\Tests;

use PHPUnit\Framework\TestCase;

use function KokoAnalytics\determine_uniqueness_fingerprint;

final class FingerprinterTest extends TestCase
{
    private const SESSIONS_DIR = '/tmp/koko-analytics/sessions';

    private array $existing_hooks = [];

    protected function setUp(): void
    {
        global $hooks;
        $this->existing_hooks = $hooks;

        $this->removeSessionsDir();

        $_SERVER['HTTP_USER_AGENT'] = 'Unit Test';
        $_SERVER['REMOTE_ADDR']     = '1.1.1.1';
    }

    protected function tearDown(): void
    {
        global $hooks;
        $hooks = $this->existing_hooks;

        $this->removeSessionsDir();

        unset($_SERVER['HTTP_USER_AGENT'], $_SERVER['REMOTE_ADDR']);
    }

    private function removeSessionsDir(): void
    {
        if (! is_dir(self::SESSIONS_DIR)) {
            return;
        }

        foreach (new \DirectoryIterator(self::SESSIONS_DIR) as $file) {
            if ($file->isDot()) {
                continue;
            }
            unlink($file->getPathname());
        }
        rmdir(self::SESSIONS_DIR);
    }

    public function testStorageIsCreatedWhenTrackingMethodIsSetThroughFilter(): void
    {
        // the settings page is never saved in this scenario, so nothing provisioned the storage directory
        add_filter('koko_analytics_settings', static function (array $settings): array {
            $settings['tracking_method'] = 'fingerprint';
            return $settings;
        });

        do_action('wp');

        self::assertFileExists(self::SESSIONS_DIR . '/.daily_seed');

        // same visitor viewing two different pages
        self::assertSame([true, true], determine_uniqueness_fingerprint('pageview', 'abc'));
        self::assertSame([false, true], determine_uniqueness_fingerprint('pageview', 'def'));
    }

    public function testStorageIsNotCreatedWhenUploadDirIsNotWritable(): void
    {
        add_filter('koko_analytics_settings', static function (array $settings): array {
            $settings['tracking_method'] = 'fingerprint';
            return $settings;
        });

        $upload_dir = dirname(self::SESSIONS_DIR);
        if (! is_dir($upload_dir)) {
            mkdir($upload_dir, 0775, true);
        }

        $warnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
            $warnings[] = $errstr;
            return true;
        });
        chmod($upload_dir, 0555);

        try {
            do_action('wp');
        } finally {
            chmod($upload_dir, 0775);
            restore_error_handler();
        }

        self::assertSame([], $warnings);
        self::assertDirectoryDoesNotExist(self::SESSIONS_DIR);
    }

    public function testStorageIsNotCreatedForOtherTrackingMethods(): void
    {
        do_action('wp');

        self::assertDirectoryDoesNotExist(self::SESSIONS_DIR);
    }
}
