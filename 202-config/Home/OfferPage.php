<?php

declare(strict_types=1);

namespace Prosper202\Home;

/**
 * Home's offers, read from the ads host's page as plain values: nothing of
 * its markup, styles or scripts is kept. The page is a `.card` with a
 * `data-variant` per offer, holding `.l1` (the headline), `.l2` (a line
 * under it), `.tag` (who it is from, after a bold "Ad") and `a.cta`. Its
 * script names the offers that run now (`var ROTATION = ['pro'];`); without
 * that list every card runs.
 *
 * @phpstan-type Offer array{key: string, from: string, title: string, text: string, button: string, url: string}
 */
final class OfferPage
{
    public const MAX_OFFERS = 20;

    private const KEY = '/\A[a-z0-9][a-z0-9_-]{0,31}\z/';

    /**
     * The offers that run now, in the page's order. A card that cannot be
     * shown (no headline, no button, a link that is not https) is logged and
     * left out.
     *
     * @param string $origin the ads host, https://host
     * @return list<Offer>
     */
    public static function read(string $html, string $origin): array
    {
        $previous = libxml_use_internal_errors(true);
        $doc = new \DOMDocument();
        $loaded = $doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            throw new \UnexpectedValueException('the page is not HTML');
        }
        $running = self::running($html);
        $xpath = new \DOMXPath($doc);
        $cards = $xpath->query('//*[@data-variant]');
        $offers = [];
        foreach ($cards === false ? [] : $cards as $card) {
            if (!$card instanceof \DOMElement || !self::has($card, 'card') || count($offers) >= self::MAX_OFFERS) {
                continue;
            }
            $key = $card->getAttribute('data-variant');
            if (preg_match(self::KEY, $key) !== 1) {
                error_log('Home offers: a card whose name is not a plain one was left out.');
                continue;
            }
            if ($running !== null && !in_array($key, $running, true)) {
                continue;
            }
            $tag = self::part($card, 'tag');
            $link = self::part($card, 'cta');
            $offer = [
                'key' => $key,
                'from' => $tag === null ? '' : self::text(self::withoutBold($tag), 80),
                'title' => self::text(self::part($card, 'l1'), 300),
                'text' => self::text(self::part($card, 'l2'), 300),
                'button' => self::text($link, 60),
                'url' => $link === null ? '' : (self::address($link->getAttribute('href'), $origin) ?? ''),
            ];
            if ($offer['title'] === '' || $offer['button'] === '' || $offer['url'] === '') {
                error_log('Home offers: the card "' . $key . '" has no headline, button or https link, and was left out.');
                continue;
            }
            $offers[$key] = $offer;
        }

        return array_values($offers);
    }

    /** The https address a card's link names, resolved against the ads host; null for anything else. */
    public static function address(string $href, string $origin): ?string
    {
        $href = trim($href);
        if (preg_match('~\A/(?![/\\\\])~', $href) === 1) {
            $href = $origin . $href;
        }

        return strlen($href) <= 500 && preg_match('~\Ahttps://[a-z0-9.-]+(?::\d+)?(?:[/?#][^\s"\'<>\\\\]*)?\z~i', $href) === 1 ? $href : null;
    }

    /** @return list<string>|null the offers the page's script runs, or null when it names none */
    private static function running(string $html): ?array
    {
        if (preg_match('/\bROTATION\s*=\s*\[([^\]]*)\]/', $html, $list) !== 1) {
            return null;
        }
        preg_match_all('/["\']([^"\']*)["\']/', $list[1], $keys);

        return $keys[1];
    }

    private static function part(\DOMElement $card, string $class): ?\DOMElement
    {
        foreach ($card->getElementsByTagName('*') as $node) {
            if (self::has($node, $class)) {
                return $node;
            }
        }

        return null;
    }

    private static function has(\DOMElement $node, string $class): bool
    {
        return in_array($class, preg_split('/\s+/', $node->getAttribute('class')) ?: [], true);
    }

    private static function withoutBold(\DOMElement $tag): \DOMElement
    {
        foreach (iterator_to_array($tag->getElementsByTagName('b')) as $bold) {
            $bold->parentNode?->removeChild($bold);
        }

        return $tag;
    }

    private static function text(?\DOMElement $node, int $characters): string
    {
        return $node === null ? '' : mb_substr(trim((string) preg_replace('/\s+/u', ' ', $node->textContent)), 0, $characters);
    }
}
