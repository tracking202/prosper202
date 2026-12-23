<?php

declare(strict_types=1);

namespace Prosper202\Extension;

/**
 * The values an account gives an extension's settings, checked against what
 * its manifest declares. A secret's value goes to the secrets store under
 * secretName() and is never kept with the others.
 *
 * @phpstan-type Setting array{name: string, title: string, kind: string, required: bool, default: string|int|bool|null, choices: list<string>}
 */
final class Settings
{
    private function __construct()
    {
    }

    /**
     * Why $value is not one of the setting's, or null.
     *
     * @param Setting $setting
     */
    public static function problem(array $setting, mixed $value): ?string
    {
        switch ($setting['kind']) {
            case 'integer':
                return is_int($value) ? null : 'must be a whole number';
            case 'boolean':
                return is_bool($value) ? null : 'must be true or false';
            case 'choice':
                return is_string($value) && in_array($value, $setting['choices'], true)
                    ? null
                    : 'must be one of: ' . implode(', ', $setting['choices']);
            case 'secret':
                return is_string($value) && $value !== '' && strlen($value) <= Manifest::MAX_SECRET_BYTES
                    ? null
                    : 'must be text of 1 to ' . Manifest::MAX_SECRET_BYTES . ' bytes';
            case 'string':
                return is_string($value) && mb_check_encoding($value, 'UTF-8')
                    && mb_strlen($value, 'UTF-8') <= Manifest::MAX_STRING_CHARS
                    ? null
                    : 'must be text of at most ' . Manifest::MAX_STRING_CHARS . ' characters';
        }

        return 'has a kind this install does not know: ' . $setting['kind'];
    }

    /**
     * The changes a request asks for, split into plain values and secrets. A
     * null puts a setting back to its default, or removes a secret.
     *
     * @param array<array-key, mixed> $sent
     * @return array{values: array<string, string|int|bool|null>, secrets: array<string, ?string>}
     * @throws ExtensionProblem naming every setting that is wrong; nothing is changed
     */
    public static function changes(Manifest $manifest, array $sent): array
    {
        $declared = array_column($manifest->settings, null, 'name');
        $errors = [];
        $values = [];
        $secrets = [];
        foreach ($sent as $name => $value) {
            $setting = $declared[$name] ?? null;
            if ($setting === null) {
                $errors['settings.' . $name] = $declared === []
                    ? 'is not a setting: this extension has none'
                    : 'is not a setting of this extension; it has ' . implode(', ', array_keys($declared));
                continue;
            }
            $problem = $value === null ? null : self::problem($setting, $value);
            if ($problem !== null) {
                $errors['settings.' . $name] = $problem;
                continue;
            }
            if ($setting['kind'] === 'secret') {
                $secrets[$name] = is_string($value) ? $value : null;
            } elseif ($value === null || is_string($value) || is_int($value) || is_bool($value)) {
                $values[$name] = $value;
            }
        }
        if ($errors !== []) {
            throw ExtensionProblem::invalid('A setting cannot be used', $errors);
        }

        return ['values' => $values, 'secrets' => $secrets];
    }

    /**
     * The plain settings as the extension reads them: what is stored where it
     * still fits the manifest, the default otherwise. An upgrade can narrow a
     * setting, so a stored value is checked again here.
     *
     * @param array<string, mixed> $stored
     * @return array<string, string|int|bool|null>
     */
    public static function effective(Manifest $manifest, array $stored): array
    {
        $values = [];
        foreach ($manifest->settings as $setting) {
            if ($setting['kind'] === 'secret') {
                continue;
            }
            $value = $stored[$setting['name']] ?? null;
            $fits = $value !== null && self::problem($setting, $value) === null;
            $values[$setting['name']] = $fits && (is_string($value) || is_int($value) || is_bool($value))
                ? $value
                : $setting['default'];
        }

        return $values;
    }

    /**
     * The required settings that have no value.
     *
     * @param array<string, mixed> $stored
     * @param list<string> $secretsSet the secrets that are stored
     * @return list<string>
     */
    public static function missing(Manifest $manifest, array $stored, array $secretsSet): array
    {
        $effective = self::effective($manifest, $stored);
        $missing = [];
        foreach ($manifest->settings as $setting) {
            $has = $setting['kind'] === 'secret'
                ? in_array($setting['name'], $secretsSet, true)
                : ($effective[$setting['name']] ?? null) !== null;
            if ($setting['required'] && !$has) {
                $missing[] = $setting['name'];
            }
        }

        return $missing;
    }

    /** A setting's name in the secrets store, which keeps one name per account. */
    public static function secretName(int $installationId, string $setting): string
    {
        return 'ext_' . $installationId . '_' . $setting;
    }
}
