<?php
// Test bed only: no mail leaves the container.
defined('ABSPATH') || exit;

add_filter('pre_wp_mail', '__return_true');
