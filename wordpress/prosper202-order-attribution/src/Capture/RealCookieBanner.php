<?php

namespace Prosper202\OrderAttribution\Capture;

use Prosper202\OrderAttribution\Plugin;

defined('ABSPATH') || exit;

/**
 * Which services in Real Cookie Banner stand for advertising. It sorts them into groups that carry the store's own words, in
 * the store's own language, and the browser learns no more than the numbers of those a shopper agreed to.
 */
final class RealCookieBanner
{
    /**
     * The numbers of those services; only this plugin's own where the owner listed it. None in the group for what needs no
     * yes, which everybody "agrees" to.
     *
     * @return int[]|null null when that cannot be told
     */
    public static function adServices(): ?array
    {
        $found = null;
        Plugin::quietly(static function () use (&$found) {
            $found = self::find();
        }, 'asking Real Cookie Banner for its services');
        return $found;
    }

    /** @return int[]|null */
    private static function find(): ?array
    {
        $own = 'DevOwl\\RealCookieBanner\\settings\\CookieGroup';
        $groups = is_callable(array($own, 'getInstance')) ? $own::getInstance() : null;
        if (!is_callable(array($groups, 'toJson'))) {
            return null;
        }
        $names = is_callable(array($groups, 'getDefaultGroupNames')) ? (array) $groups->getDefaultGroupNames() : array();
        $ads = array();
        $ours = array();
        foreach ((array) json_decode((string) wp_json_encode($groups->toJson()), true) as $group) {
            if (!empty($group['isEssential'])) {
                continue;
            }
            $name = (string) ($group['name'] ?? '');
            // Its own word for Marketing in today's language, or a word for it in the language it was set up in.
            $isForAds = $name !== '' && $name === ($names['marketing'] ?? '') || preg_match('/market|marked|markn|markk|werb|advert/i', $name . ' ' . ($group['slug'] ?? ''));
            foreach ((array) ($group['items'] ?? array()) as $service) {
                if (stripos(($service['name'] ?? '') . ' ' . ($service['uniqueName'] ?? ''), 'prosper202') !== false) {
                    $ours[] = (int) $service['id'];
                } elseif ($isForAds) {
                    $ads[] = (int) $service['id'];
                }
            }
        }
        return $ours ?: $ads;
    }
}
