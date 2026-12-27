<?php

declare(strict_types=1);

namespace Prosper202\Home;

/**
 * Home's Special offers panel.
 *
 * @phpstan-import-type Offer from OfferPage
 */
final class OfferPanel
{
    /**
     * The panel, or '' without an offer: the page shows no empty one.
     *
     * @param Offer|null $offer
     * @param string $base the install's path, ending in a slash
     */
    public static function html(?array $offer, string $base, string $token): string
    {
        if ($offer === null) {
            return '';
        }
        $answers = '';
        foreach (HomeOffers::ANSWERS as $answer => [$label]) {
            $answers .= '<button type="submit" class="btn btn-secondary btn-sm" name="hide_offer_because" value="' . self::e($answer) . '">'
                . self::e($label) . '</button>';
        }

        return '<section class="p202-panel" id="special-offers">'
            . '<div class="p202-panel__head"><h2 class="p202-panel__title">Special offers</h2>'
            . '<span class="p202-panel__sub"><a href="' . self::e($base . '202-account/account.php#profile') . '">hide all</a></span></div>'
            . '<div class="p202-panel__body">'
            . '<p class="small text-secondary mb-1"><span class="badge text-bg-secondary">Ad</span> ' . self::e($offer['from']) . '</p>'
            . '<p class="fw-semibold mb-1">' . self::e($offer['title']) . '</p>'
            . ($offer['text'] === '' ? '' : '<p class="mb-0">' . self::e($offer['text']) . '</p>')
            . '<div class="p202-form-actions mt-3"><a class="btn btn-primary btn-sm" href="' . self::e($offer['url']) . '" target="_blank" rel="noopener sponsored">'
            . self::e($offer['button']) . '</a></div>'
            . '<details class="p202-disclosure mt-3"><summary>Hide this offer</summary><div class="p202-disclosure__body">'
            . '<form method="post" action="' . self::e($base . '202-account/') . '" class="d-flex flex-wrap gap-2">'
            . '<input type="hidden" name="token" value="' . self::e($token) . '">'
            . '<input type="hidden" name="hide_offer" value="' . self::e($offer['key']) . '">'
            . $answers . '</form>'
            . '<p class="form-text mb-0">Your answer stays on this install.</p>'
            . '</div></details></div></section>';
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
