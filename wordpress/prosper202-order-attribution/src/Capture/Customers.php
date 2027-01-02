<?php

namespace Prosper202\OrderAttribution\Capture;

use Prosper202\OrderAttribution\DatabaseError;
use Prosper202\OrderAttribution\Identities;
use Prosper202\OrderAttribution\Plugin;
use Prosper202\OrderAttribution\Schema;
use Prosper202\OrderAttribution\Touches;

defined('ABSPATH') || exit;

/**
 * Links this browser to its customer when that person signs in or registers, so an ad clicked here can explain an order
 * placed elsewhere. An email only typed into a checkout proves nobody; an order placed with it does, in Recorder.
 */
final class Customers
{
    public static function register(): void
    {
        add_action('wp_login', array(self::class, 'signedIn'), 20, 2);
        add_action('user_register', array(self::class, 'registered'), 20);
    }

    /** @param mixed $user */
    public static function signedIn($login, $user = null): void
    {
        if ($user instanceof \WP_User) {
            self::whenAllowed(static function () use ($user) {
                self::linkAccount($user);
            });
        }
    }

    /** @param mixed $id */
    public static function registered($id): void
    {
        self::signedIn('', get_userdata((int) $id));
    }

    /** @throws \RuntimeException */
    public static function linkAccount(\WP_User $user): void
    {
        // isStaff() can be overruled by a filter, but only speaks of who is signed in now.
        if (!($user->ID === get_current_user_id() ? Visit::isStaff() : Visit::runsTheStore($user))) {
            self::link(Identities::ACCOUNT, (string) $user->ID);
            self::link(Identities::EMAIL, (string) $user->user_email);
        }
    }

    private static function whenAllowed(callable $work): void
    {
        if (Visitor::current() === '') {
            return;
        }
        // Whether it may is the banner plugin's word, and a fault in that must not stop anybody from signing in.
        Plugin::quietly(static function () use ($work) {
            // Staff who sign in as, or make an account for, a customer are not that customer's browser.
            if (Consent::allowed() && !Visitor::isBeingAsked() && !Visit::isStaff()) {
                $work();
            }
        }, 'linking a browser to its customer');
    }

    private static function link(string $kind, string $value): void
    {
        global $wpdb;
        $visitor = Visitor::current();
        $hash = Identities::hash($kind, $value);
        if ($visitor === '' || $hash === '') {
            return;
        }
        $known = $wpdb->get_var($wpdb->prepare('SELECT identity_id FROM %i WHERE kind = %s AND hash = %s AND visitor = %s', Schema::table('identities'), $kind, $hash, $visitor));
        if ($wpdb->last_error !== '') {
            throw DatabaseError::after('reading a customer\'s browsers');
        }
        Identities::link($kind, $hash, $visitor);
        // Only a new link to a browser that came from an ad can change what is known about earlier orders.
        if (!$known && Touches::between(array($visitor), 0, time(), 1)) {
            do_action('prosper202_oa_identity_linked', $kind, $hash, $visitor);
        }
    }
}
