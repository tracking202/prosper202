<?php
// Test bed only: every test shopper comes from one network address, which the plugin would stop after 120 in an hour.
defined('ABSPATH') || exit;

add_filter('prosper202_oa_new_visitors_max', static function () {
    return (int) get_option('bed_new_visitors_max', 0);
});
