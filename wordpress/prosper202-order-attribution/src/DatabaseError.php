<?php

namespace Prosper202\OrderAttribution;

defined('ABSPATH') || exit;

/** A $wpdb call that failed. Its text is for the log and the command line; a page says it in its own words. */
final class DatabaseError extends \RuntimeException
{
    public static function after(string $what): self
    {
        global $wpdb;
        return new self($what . ' failed: ' . $wpdb->last_error);
    }
}
