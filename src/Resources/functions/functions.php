<?php

/**
 * @package koko-analytics
 * @license GPL-3.0+
 * @author Danny van Kooten
 */

namespace KokoAnalytics;

use WP_Query;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Returns a closure that instantiates the class and calls the given method when called
 *
 * @param string $class
 * @param string $method
 * @return \Closure
 */
function lazy($class, $method)
{
    return function () use ($class, $method) {
        return call_user_func_array([new $class(), $method], func_get_args());
    };
}

function get_migrations(): Migrations_v2
{
    return new Migrations_v2(KOKO_ANALYTICS_PLUGIN_DIR . '/migrations/', 'koko_analytics_migrations');
}

function get_database_stats(): Database_Stats
{
    return new Database_Stats();
}

function get_settings(): array
{
    $default_settings = [
        'tracking_method' => 'cookie',
        'exclude_user_roles' => [],
        'exclude_ip_addresses' => [],
        'prune_data_after_months' => 3 * 12,
        'default_view' => 'last_28_days',
        'is_dashboard_public' => 0,
        'component_order' => [],
    ];
    $settings         = (array) get_option('koko_analytics_settings', []);
    $settings         = array_merge($default_settings, $settings);
    return apply_filters('koko_analytics_settings', $settings);
}

/**
 * Returns whether the current request may view the analytics dashboard.
 */
function can_view_dashboard(?array $settings = null): bool
{
    if (current_user_can('view_koko_analytics')) {
        return true;
    }

    $settings = $settings ?? get_settings();
    if (empty($settings['is_dashboard_public'])) {
        return false;
    }

    return (bool) apply_filters('koko_analytics_can_view_public_dashboard', true, $settings);
}

/**
 * Returns the title and permalink of the given post, but only if the current user is allowed to see it.
 *
 * Post ID's in the stats come from (unauthenticated) visitors and the dashboard may be public,
 * so we can not assume that every post ID in the stats refers to a post the viewer may see.
 *
 * @return array{title: string, permalink: string}|null
 */
function get_post_details_for_current_user(int $post_id): ?array
{
    $post = $post_id > 0 ? get_post($post_id) : null;
    if (!$post) {
        return null;
    }

    if (!is_post_publicly_viewable($post) && !current_user_can('read_post', $post->ID)) {
        return null;
    }

    $permalink = get_permalink($post);
    if (!$permalink) {
        return null;
    }

    return [
        'title' => get_the_title($post),
        'permalink' => $permalink,
    ];
}

/**
 * Wrapper around add_query_arg() that returns the URL with its query string in a canonical order.
 *
 * All dashboard links should be created through this function. Since add_query_arg() keeps the query
 * parameters of the current request in whatever order they came in, links pointing at the exact same
 * view can otherwise end up with a different query string on every request. Sorting the parameters
 * keeps the number of distinct dashboard URLs to a minimum, which helps any cache (browser, page
 * cache or CDN) in front of the public dashboard.
 *
 * Takes the same arguments as add_query_arg(), so a value of null removes that parameter.
 *
 * @param array<string, mixed> $args
 * @param string|null $url URL to add the query args to. Defaults to the URL of the current request.
 */
function dashboard_url(array $args = [], ?string $url = null): string
{
    return sort_query_string($url === null ? add_query_arg($args) : add_query_arg($args, $url));
}

/**
 * Sorts the query string of the given URL by parameter name, leaving the rest of the URL untouched.
 */
function sort_query_string(string $url): string
{
    $start = strpos($url, '?');
    if ($start === false) {
        return $url;
    }

    $query    = substr($url, $start + 1);
    $fragment = '';
    $hash     = strpos($query, '#');
    if ($hash !== false) {
        $fragment = substr($query, $hash);
        $query    = substr($query, 0, $hash);
    }

    if ($query === '') {
        return $url;
    }

    $pairs = explode('&', $query);
    $names = array_map(function ($pair) {
        return explode('=', $pair, 2)[0];
    }, $pairs);
    $order = array_keys($pairs);

    // sort by parameter name, keeping parameters that share a name in their original order
    array_multisort($names, SORT_ASC, SORT_STRING, $order, SORT_ASC, SORT_NUMERIC, $pairs);

    return substr($url, 0, $start + 1) . implode('&', $pairs) . $fragment;
}

function get_most_viewed_post_ids(array $args)
{
    global $wpdb;
    $args_hash = md5(serialize($args));
    $cache_key = "ka_most_viewed_{$args_hash}";
    $post_ids  = wp_cache_get($cache_key, 'koko-analytics');

    if (false === $post_ids) {
        $args = array_merge([
            'number'    => 5,
            'post_type' => 'post',
            'days'    => 30,
            'paged' => 0,
        ], $args);

        $args['paged']     = abs((int) $args['paged']);
        $args['number']    = abs((int) $args['number']);
        $args['days']      = abs((int) $args['days']);
        $args['post_type'] = is_array($args['post_type']) ? $args['post_type'] : explode(',', $args['post_type']);
        $args['post_type'] = array_map('trim', $args['post_type']);

        $timezone   = wp_timezone();
        $date_start = new \DateTimeImmutable($args['days'] === 0 ? 'today midnight' : "-{$args['days']} days", $timezone);
        $date_end   = new \DateTimeImmutable('tomorrow, midnight', $timezone);

        // build query
        $sql_params = [
            get_option('page_on_front', 0),
            $date_start->format('Y-m-d'),
            $date_end->format('Y-m-d'),
            ...$args['post_type'],
            $args['number'] * $args['paged'],
            $args['number'],
        ];

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared 
        // this is safe because we generate the entire string here
        $post_types_placeholder = rtrim(str_repeat('%s,', count($args['post_type'])), ',');
        $results                = $wpdb->get_results($wpdb->prepare("SELECT p.id, SUM(pageviews) AS pageviews
            FROM {$wpdb->prefix}koko_analytics_post_stats s
            JOIN {$wpdb->posts} p ON s.post_id = p.id
            WHERE p.id NOT IN (0, %d) AND s.date >= %s AND s.date <= %s AND p.post_status = 'publish' AND p.post_type IN ({$post_types_placeholder})
            GROUP BY p.id
            ORDER BY SUM(pageviews) DESC
            LIMIT %d, %d", $sql_params));
        $post_ids               = array_column($results, 'id');
        wp_cache_set($cache_key, $post_ids, 'koko-analytics', 3600);
    }

    return $post_ids;
}

/**
 * $args['number'] int Number of posts
 * $args['day'] int Number of days
 *
 * @args['post_type'] string|array List of post types to include
 * @args['paged'] int Number of current page *
 */
function get_most_viewed_posts($args = []): array
{
    $post_ids = get_most_viewed_post_ids($args);
    if (count($post_ids) === 0) {
        return [];
    }

    $query_args = [
        'posts_per_page' => -1,
        'post__in' => $post_ids,
        // indicates that we want to use the order of our $post_ids array
        'orderby' => 'post__in',

        // By default, WP_Query only returns "post" types
        // Without this argument, this function would not return any page types
        'post_type' => 'any',

        // Prevent sticky post from always being included
        'ignore_sticky_posts' => true,

        // Excludes SQL_CALC_FOUND_ROWS from the query (tiny performance gain)
        'no_found_rows'       => true,
    ];
    $r          = new WP_Query($query_args);
    return $r->posts;
}

/**
 * @param int|string|null $since Either an integer timestamp (in seconds since Unix epoch) or a relative time string that strtotime understands. Max is -1 hour.
 * @return int
 */
function get_realtime_pageview_count($since = null): int
{
    if (is_numeric($since)) {
        $since = (int) $since;
    } else {
        $since = strtotime($since ?? '-5 minutes');
    }

    $counts = (array) get_option('koko_analytics_realtime_pageview_count', []);
    $sum    = 0;
    foreach ($counts as $timestamp => $pageviews) {
        if ($timestamp > $since) {
            $sum += (int) $pageviews;
        }
    }
    return $sum;
}

function using_custom_endpoint(): bool
{
    if (\defined('KOKO_ANALYTICS_CUSTOM_ENDPOINT')) {
        return (bool) KOKO_ANALYTICS_CUSTOM_ENDPOINT;
    }

    return \is_file((new Endpoint_Installer())->get_file_name()) && get_option('koko_analytics_use_custom_endpoint', 0);
}

function create_local_datetime(string $timestr): \DateTimeImmutable
{
    return new \DateTimeImmutable($timestr, wp_timezone());
}

function is_request_excluded(): bool
{
    $settings = get_settings();

    // check if exclude by logged-in user role
    if (count($settings['exclude_user_roles']) > 0) {
        $user = wp_get_current_user();

        if ($user instanceof \WP_User && $user->exists() && user_has_roles($user, $settings['exclude_user_roles'])) {
            return true;
        }
    }

    // check if excluded by IP address
    if (count($settings['exclude_ip_addresses']) > 0) {
        $ip_address = get_client_ip();
        if ($ip_address !== '' && in_array($ip_address, $settings['exclude_ip_addresses'], true)) {
            return true;
        }
    }

    return false;
}

function user_has_roles(\WP_User $user, array $roles): bool
{
    foreach ($user->roles as $user_role) {
        if (in_array($user_role, $roles, true)) {
            return true;
        }
    }

    return false;
}
