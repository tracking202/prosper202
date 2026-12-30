<?php

declare(strict_types=1);

namespace Prosper202\Report\Geo;

/**
 * The Geo Confidence map: every country drawn, each judged one in its
 * verdict's colour, darker the surer the call, with its line on hover. Drawn
 * on the server from WorldMapShapes, so it needs no script and no host.
 */
final class WorldMap
{
    /** The tone each verdict is drawn in (.p202-geo-map__land.is-*). */
    public const array TONES = ['scale', 'keep', 'early', 'pull', 'exclude'];

    /**
     * @param array<string, array{class: ?string, sure: ?float, title: string}> $countries
     *   ISO alpha-2 => its verdict, how sure (0 to 1, or null), and its hover line
     */
    public static function svg(array $countries, string $label): string
    {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $draw = static function (string $code, string $tag, string $attributes) use ($countries, $e): string {
            $country = $countries[$code] ?? null;
            $class = 'p202-geo-map__land';
            if ($country !== null && in_array($country['class'], self::TONES, true)) {
                $class .= ' is-' . $country['class'] . self::shade($country['class'], $country['sure']);
            } elseif ($country !== null) {
                $class .= ' is-listed';
            }
            $title = $country === null ? '' : '<title>' . $e($country['title']) . '</title>';

            return "<$tag $attributes class=\"$class\">$title</$tag>";
        };

        $out = sprintf(
            '<svg class="p202-geo-map__svg" viewBox="0 0 %s %s" role="img" aria-label="%s" xmlns="http://www.w3.org/2000/svg">',
            self::number(WorldMapShapes::WIDTH),
            self::number(WorldMapShapes::HEIGHT),
            $e($label)
        );
        foreach (WorldMapShapes::SHAPES as $code => $d) {
            $out .= $draw($code, 'path', 'd="' . $d . '"');
        }
        foreach (WorldMapShapes::DOTS as $code => [$x, $y]) {
            // A dot only for a country with traffic: the rest would be clutter.
            if (isset($countries[$code])) {
                $out .= $draw($code, 'circle', 'cx="' . self::number($x) . '" cy="' . self::number($y) . '" r="3"');
            }
        }

        return $out . '</svg>';
    }

    /**
     * How dark a call draws: 80% sure, the least a call is, draws lightest;
     * 90% and 97% darker. Keep and early draw in one muted tone.
     */
    private static function shade(?string $class, ?float $sure): string
    {
        if (!in_array($class, ['scale', 'pull', 'exclude'], true) || $sure === null || !is_finite($sure)) {
            return '';
        }

        return match (true) {
            $sure >= 0.97 => ' is-surest',
            $sure >= 0.9 => ' is-surer',
            default => '',
        };
    }

    /** The codes the map can draw, outlined or as a dot. */
    public static function drawn(string $code): bool
    {
        return isset(WorldMapShapes::SHAPES[$code]) || isset(WorldMapShapes::DOTS[$code]);
    }

    private static function number(float $v): string
    {
        return rtrim(rtrim(sprintf('%.1f', $v), '0'), '.');
    }
}
