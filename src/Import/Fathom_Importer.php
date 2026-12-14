<?php

/**
 * @package koko-analytics
 * @license GPL-3.0+
 * @author Danny van Kooten
 */

namespace KokoAnalytics\Import;

use DateTimeImmutable;
use Exception;
use KokoAnalytics\Normalizers\Path;
use KokoAnalytics\Normalizers\Referrer;

/**
 * Imports a CSV export from Fathom Analytics.
 *
 * Fathom exports one row per unique combination of the selected dimensions per date,
 * so rows are summed per date (site stats), per date + page (page stats) and per date + referrer (referrer stats).
 */
class Fathom_Importer extends Importer
{
    private const INSERT_BATCH_SIZE = 100;

    protected function get_admin_url(): string
    {
        return admin_url('options-general.php?page=koko-analytics-settings&tab=fathom_importer');
    }

    public function start_import(): void
    {
        // authorize user & verify nonce
        if (!current_user_can('manage_koko_analytics') || !check_admin_referer('koko_analytics_start_fathom_import')) {
            return;
        }

        // verify file upload
        $export_file = $_FILES['fathom-export-file'] ?? [];
        if (empty($export_file) || $export_file['error'] !== 0) {
            $this->redirect_with_error($this->get_admin_url(), __('A file upload error occurred.', 'koko-analytics'));
        }

        $date_start = trim(wp_unslash($_POST['date-start'] ?? ''));
        $date_end   = trim(wp_unslash($_POST['date-end'] ?? ''));
        if (!$this->is_valid_date($date_start) || !$this->is_valid_date($date_end) || $date_end < $date_start) {
            $this->redirect_with_error($this->get_admin_url(), __('Invalid date fields', 'koko-analytics'));
        }

        @set_time_limit(300);

        try {
            $this->import_file($export_file['tmp_name'], $date_start, $date_end);
        } catch (Exception $e) {
            $this->redirect_with_error($this->get_admin_url(), $e->getMessage());
        }

        $this->redirect($this->get_admin_url(), ['success' => 1]);
    }

    /**
     * @param string $filename Path to a Fathom Analytics CSV export
     * @param string $date_start Earliest date to import (Y-m-d)
     * @param string $date_end Last date to import (Y-m-d)
     */
    public function import_file(string $filename, string $date_start, string $date_end): void
    {
        $fh = fopen($filename, 'r');
        if ($fh === false) {
            throw new Exception(esc_html__('Could not read the uploaded file.', 'koko-analytics'));
        }

        try {
            $this->import_stream($fh, $date_start, $date_end);
        } finally {
            fclose($fh);
        }
    }

    /**
     * @param resource $fh
     */
    private function import_stream($fh, string $date_start, string $date_end): void
    {
        $header = fgetcsv($fh, 0, ',', '"', '');
        if (!is_array($header)) {
            throw new Exception(esc_html__('Sorry, that file is not supported.', 'koko-analytics'));
        }

        // strip UTF-8 BOM and surrounding whitespace from column names
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
        $header    = array_map(fn($column) => trim((string) $column), $header);

        if (array_diff(['date', 'pageviews', 'uniques'], $header) !== []) {
            throw new Exception(esc_html__('Sorry, that file is not supported.', 'koko-analytics'));
        }

        $has_pages     = in_array('pathname', $header, true);
        $has_referrers = in_array('referrer_hostname', $header, true);
        $site_host     = $this->get_site_host();
        $column_count  = count($header);

        $site_stats     = [];
        $page_stats     = [];
        $referrer_stats = [];
        $post_ids       = [];

        while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            if (count($row) !== $column_count) {
                continue;
            }

            $row  = array_combine($header, $row);
            $date = trim($row['date']);

            // skip rows outside of date range or with an invalid date
            if (!$this->is_valid_date($date) || $date < $date_start || $date > $date_end) {
                continue;
            }

            $pageviews = (int) $row['pageviews'];
            $visitors  = (int) $row['uniques'];

            // skip rows without any pageviews or visitors (eg. rows that only contain time on page data)
            if ($pageviews === 0 && $visitors === 0) {
                continue;
            }

            $site_stats[$date] ??= [0, 0];
            $site_stats[$date][0] += $visitors;
            $site_stats[$date][1] += $pageviews;

            if ($has_pages && trim($row['pathname']) !== '') {
                $path                              = Path::normalize(trim($row['pathname']));
                $post_ids[$path]                 ??= url_to_postid(home_url($path));
                $page_stats[$date][$path]        ??= [0, 0];
                $page_stats[$date][$path][0]      += $visitors;
                $page_stats[$date][$path][1]      += $pageviews;
            }

            if ($has_referrers && trim($row['referrer_hostname']) !== '') {
                $referrer_path = trim($row['referrer_pathname'] ?? '');
                $referrer      = Referrer::normalize('https://' . trim($row['referrer_hostname']) . ($referrer_path !== '' ? '/' . ltrim($referrer_path, '/') : '/'));
                if ($referrer !== '' && $referrer !== $site_host) {
                    $referrer_stats[$date][$referrer]  ??= [0, 0];
                    $referrer_stats[$date][$referrer][0] += $visitors;
                    $referrer_stats[$date][$referrer][1] += $pageviews;
                }
            }
        }

        $rows = [];
        foreach ($site_stats as $date => [$visitors, $pageviews]) {
            $rows[] = [(string) $date, $visitors, $pageviews];
        }
        foreach (array_chunk($rows, self::INSERT_BATCH_SIZE) as $batch) {
            $this->bulk_insert_site_stats($batch);
        }

        $rows = [];
        foreach ($page_stats as $date => $paths) {
            foreach ($paths as $path => [$visitors, $pageviews]) {
                $path   = (string) $path;
                $rows[] = [(string) $date, $path, (int) $post_ids[$path], $visitors, $pageviews];
            }
        }
        foreach (array_chunk($rows, self::INSERT_BATCH_SIZE) as $batch) {
            $this->bulk_insert_page_stats($batch);
        }

        $rows = [];
        foreach ($referrer_stats as $date => $referrers) {
            foreach ($referrers as $referrer => [$visitors, $pageviews]) {
                $rows[] = [(string) $date, (string) $referrer, $visitors, $pageviews];
            }
        }
        foreach (array_chunk($rows, self::INSERT_BATCH_SIZE) as $batch) {
            $this->bulk_insert_referrer_stats($batch);
        }
    }

    private function is_valid_date(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    /**
     * Returns the host of this site in the same format as normalized referrers, so self-referrals can be skipped.
     */
    private function get_site_host(): string
    {
        $host = (string) parse_url(home_url(), PHP_URL_HOST);
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
