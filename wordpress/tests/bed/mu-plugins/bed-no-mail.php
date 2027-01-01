<?php
// Test bed only: no mail leaves the container.
add_filter('pre_wp_mail', '__return_true');
