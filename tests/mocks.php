<?php

/** phpcs:ignoreFile */

define('ABSPATH', dirname(__DIR__, 1));
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);

$options = [];
$hooks = [];
$option_updates = [];
$current_user_can = false;
$posts_by_id = [];
$is_multisite = false;
$current_blog_id = 1;

function is_admin()
{
    return false;
}

function current_user_can($capability, ...$args)
{
    global $current_user_can;
    if (is_callable($current_user_can)) {
        return $current_user_can($capability, ...$args);
    }
    return $current_user_can;
}

function get_posts($args = [])
{
    return [];
}

function get_post($post_id)
{
    global $posts_by_id;
    return $posts_by_id[$post_id] ?? null;
}

function is_post_publicly_viewable($post)
{
    return $post->post_type === 'post' && $post->post_status === 'publish';
}

function get_permalink($post)
{
    $post = is_object($post) ? $post : get_post($post);
    return $post ? 'https://example.com/' . $post->post_name . '/' : false;
}

function get_the_title($post)
{
    $post = is_object($post) ? $post : get_post($post);
    return $post->post_title ?? '';
}

function add_action($hook, $callback, $c = 10, $d = 1)
{
    global $hooks;
    $hooks[$hook] ??= [];
    $hooks[$hook][] = $callback;
}

function do_action($hook, ...$args)
{
    global $hooks;
    $actions = $hooks[$hook] ?? [];
    foreach ($actions as $a) {
        $a(...$args);
    }
}

function add_filter($hook, $callback, $c = 10, $d = 1)
{
    add_action($hook, $callback, $c, $d);
}

function apply_filters($hook, $value, ...$args)
{
    global $hooks;

    $filters = $hooks[$hook] ?? [];
    foreach ($filters as $cb) {
        $value = $cb($value, ...$args);
    }

    return $value;
}

function add_shortcode($a, $b)
{
}
function register_widget($a)
{
}

function number_format_i18n($number, $decimals = 0)
{
    return number_format($number, $decimals);
}

function esc_attr($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function esc_html__($text, $domain = 'default')
{
    return $text;
}

function esc_html_e($text, $domain = 'default')
{
    echo $text;
}

function add_query_arg($args, $url = 'https://example.com/')
{
    foreach ($args as $key => $value) {
        if ($value === null) {
            unset($args[$key]);
        }
    }
    return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($args, '', '&');
}

function absint($value)
{
    return abs((int) $value);
}

function register_activation_hook($file, $callback)
{
}

function register_deactivation_hook($file, $callback)
{
}

function update_option($option_name, $value, $autoload = false)
{
    global $options, $option_updates;
    $options[$option_name] = $value;
    $option_updates[$option_name] = ($option_updates[$option_name] ?? 0) + 1;
}

function get_option($option_name, $default = null)
{
    global $options;
    return $options[$option_name] ?? $default;
}

function delete_option($option_name)
{
    global $options;
    unset($options[$option_name]);
}

function get_transient($name)
{
    return get_option($name);
}

function set_transient($name, $value, $ttl)
{
    return update_option($name, $value);
}

function delete_transient($name)
{
    return delete_option($name);
}

function get_role($role)
{
    return null;
}

function get_site_url()
{
    return '';
}

function site_url($path = '')
{
    return '';
}

function home_url($path = '')
{
    return $path;
}

function url_to_postid($url)
{
    return str_contains($url, '/first/') ? 5 : 0;
}

function is_multisite()
{
    global $is_multisite;
    return $is_multisite;
}

function get_current_blog_id()
{
    global $current_blog_id;
    return $current_blog_id;
}

function wp_next_scheduled($event)
{
    return false;
}

function wp_schedule_event($timestamp, $recurrence, $hook, $args = [])
{
}

function wp_upload_dir()
{
    return [
        'basedir' => '/tmp',
    ];
}

function wp_remote_get($url, $args = [])
{
    return null;
}

function wp_remote_retrieve_response_code($response)
{
    return '';
}

function wp_remote_retrieve_headers($response)
{
    return [];
}

function is_wp_error($thing)
{
    return false;
}

function _deprecated_function($function, $version, $replacement)
{
}

function wp_timezone(): DateTimeZone
{
    return new DateTimeZone('UTC');
}

function wp_register_script($handle, $src, $deps = [])
{
}
function plugins_url($file, $path)
{
}
function register_block_type($file, $args = [])
{
}

function wp_unslash($value)
{
    return stripslashes_deep($value);
}

function stripslashes_deep($value)
{
    return is_array($value) ? array_map('stripslashes_deep', $value) : stripslashes($value);
}

class wpdb
{
    public $prefix = '';
    public function query($sql)
    {
        return null;
    }

    public function prepare($query, ...$params)
    {
        return $query;
    }
}

$GLOBALS['wpdb'] = new wpdb();
