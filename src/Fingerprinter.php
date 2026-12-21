<?php

namespace KokoAnalytics;

class Fingerprinter
{
    public function create_storage_dir(): void
    {
        $upload_dir   = get_upload_dir();
        $sessions_dir = "{$upload_dir}/sessions";
        $seed_file    = "{$sessions_dir}/.daily_seed";

        if (! is_dir($upload_dir)) {
            mkdir($upload_dir, 0775, true);
        }

        if (! is_dir($sessions_dir)) {
            mkdir($sessions_dir, 0775, true);
        }

        if (! is_file($seed_file)) {
            file_put_contents($seed_file, bin2hex(random_bytes(16)));
        }

        // create empty index.html to prevent directory listing
        file_put_contents("$sessions_dir/index.html", '');

        // create .htaccess in case we're using apache
        $lines = [
            '<IfModule !authz_core_module>',
            'Order deny,allow',
            'Deny from all',
            '</IfModule>',
            '<IfModule authz_core_module>',
            'Require all denied',
            '</IfModule>',
            '',
        ];
        file_put_contents("$sessions_dir/.htaccess", join(PHP_EOL, $lines));
    }

    /**
     * The storage directory is normally created when saving the settings page.
     * ensure creation of storage dir when tracking method is set outside of settings page e.g. through usage of koko_analytics_settings filter.
     */
    public function ensure_storage_dir(): void
    {
        $settings = get_settings();
        if ($settings['tracking_method'] !== 'fingerprint') {
            return;
        }

        $sessions_dir = get_upload_dir() . '/sessions';
        if (is_file("{$sessions_dir}/.daily_seed")) {
            return;
        }

        // This runs on every front-end request until the seed file exists.
        // Bail silently if we can not write to the closest existing directory, to prevent emitting warnings on every request.
        $dir = $sessions_dir;
        while (! is_dir($dir) && $dir !== dirname($dir)) {
            $dir = dirname($dir);
        }
        if (! is_writable($dir)) {
            return;
        }

        $this->create_storage_dir();

        // Plugin activation schedules the seed rotation event, but activation hooks do not run for every install method (e.g. as must-use plugin).
        (new Cron())->setup();
    }

    public function run_daily_maintenance(): void
    {
        $settings = get_settings();
        if ($settings['tracking_method'] !== 'fingerprint') {
            return;
        }

        $upload_dir   = get_upload_dir();
        $sessions_dir = "{$upload_dir}/sessions";
        $seed_file    = "{$sessions_dir}/.daily_seed";

        // ensure directory exists
        $this->create_storage_dir();

        // remove every file in directory
        foreach (new \DirectoryIterator($sessions_dir) as $f) {
            if ($f->isDot()) {
                continue;
            }

            unlink($f->getPathname());
        }

        // create new seed file
        file_put_contents($seed_file, bin2hex(random_bytes(16)));
    }
}
