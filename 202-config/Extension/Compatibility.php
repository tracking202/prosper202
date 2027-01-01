<?php

declare(strict_types=1);

namespace Prosper202\Extension;

/** Whether this core can run an extension, from its manifest and what the core offers. */
final class Compatibility
{
    private function __construct()
    {
    }

    /**
     * Every reason it cannot, [] when it can.
     *
     * @param array<string, bool> $features GET /capabilities' feature switches
     * @param array<string, list<int>> $slots slot => the versions rendered
     * @return list<string>
     */
    public static function problems(
        Manifest $manifest,
        array $features,
        string $extensionApi = ExtensionApi::VERSION,
        string $coreApi = ExtensionApi::CORE_API,
        array $slots = ExtensionApi::SLOTS
    ): array {
        $problems = [];
        if (!Version::inRange($extensionApi, $manifest->extensionApi)) {
            $problems[] = 'it is made for extension API ' . $manifest->extensionApi . ', and this install has ' . $extensionApi;
        }
        if ($manifest->coreApi !== $coreApi) {
            $problems[] = 'it needs REST API ' . $manifest->coreApi . ', and this install has ' . $coreApi;
        }
        foreach ($manifest->features as $feature) {
            if (($features[$feature] ?? false) !== true) {
                $problems[] = 'it needs the feature ' . $feature . ', which this install does not have';
            }
        }
        foreach ($manifest->ui as $ui) {
            if (!isset($slots[$ui['slot']])) {
                $problems[] = 'it adds to ' . $ui['slot'] . ', a place this install does not have';
            } elseif (!in_array($ui['version'], $slots[$ui['slot']], true)) {
                $problems[] = 'it needs version ' . $ui['version'] . ' of ' . $ui['slot'] . ', and this install has '
                    . implode(', ', $slots[$ui['slot']]);
            }
        }

        return $problems;
    }
}
