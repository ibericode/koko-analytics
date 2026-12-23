<?php

/**
 * By default, Koko Analytics only stores the domain of a referrer (eg "example.com").
 * For whitelisted referrer domains, the full path is kept as well (eg "example.com/some/page"),
 * so you can see exactly which page on that website sent you traffic.
 *
 * The `koko_analytics_whitelisted_referrer_domains` filter lets you add your own domains to this whitelist.
 * Domains should be specified without a "www." prefix.
 */

add_filter('koko_analytics_whitelisted_referrer_domains', function ($domains) {
    $domains[] = 'news.ycombinator.com';
    return $domains;
});
