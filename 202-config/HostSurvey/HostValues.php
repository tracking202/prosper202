<?php

declare(strict_types=1);

namespace Prosper202\HostSurvey;

/**
 * What the hosting survey says about a server: four values, each from a
 * closed list, and nothing else. They are coarse on purpose: a full version
 * or an unlisted panel could single an install out, so it is "other".
 *
 * The lists are the receiver's too (App\Services\HostSurvey in the
 * backend-api repository), which refuses a value it does not list: add one
 * there first.
 */
final readonly class HostValues
{
    /** The message's version, which the receiver checks. */
    public const VERSION = 1;

    public const UNKNOWN = 'unknown';

    /** field => [what it is called, value => how it reads] */
    public const LISTS = [
        'panel' => ['Control panel', [
            'none' => 'None', 'cpanel' => 'cPanel', 'plesk' => 'Plesk', 'directadmin' => 'DirectAdmin',
            'cyberpanel' => 'CyberPanel', 'hestia' => 'Hestia', 'aapanel' => 'aaPanel', 'cloudpanel' => 'CloudPanel',
            'cwp' => 'CWP', 'ispconfig' => 'ISPConfig', 'webmin' => 'Webmin', 'runcloud' => 'RunCloud',
            'other' => 'Another panel', self::UNKNOWN => 'Unknown',
        ]],
        'container' => ['In a container, such as Docker', [
            'yes' => 'Yes', 'no' => 'No', self::UNKNOWN => 'Unknown',
        ]],
        'php' => ['PHP', ['8.3' => '8.3', '8.4' => '8.4', '8.5' => '8.5', 'other' => 'Another version']],
        'database' => ['Database', [
            'mysql-8.0' => 'MySQL 8.0', 'mysql-8.4' => 'MySQL 8.4', 'mysql-9' => 'MySQL 9',
            'mysql-other' => 'Another MySQL',
            'mariadb-10.6' => 'MariaDB 10.6', 'mariadb-10.11' => 'MariaDB 10.11', 'mariadb-11.4' => 'MariaDB 11.4',
            'mariadb-11.8' => 'MariaDB 11.8', 'mariadb-other' => 'Another MariaDB', self::UNKNOWN => 'Unknown',
        ]],
    ];

    /** The fields an administrator fills in when this server cannot tell. */
    public const ASKED = ['panel', 'container'];

    private function __construct(
        public string $panel,
        public string $container,
        public string $php,
        public string $database,
    ) {
    }

    /**
     * @param array<array-key, mixed> $values
     * @throws ValueRefused naming the field
     */
    public static function of(array $values): self
    {
        foreach (self::LISTS as $field => [, $list]) {
            $value = $values[$field] ?? null;
            // Keys such as '8.3' stay strings; no list has a whole number.
            if (!is_string($value) || !array_key_exists($value, $list)) {
                throw new ValueRefused($field, 'must be one of: ' . implode(', ', array_keys($list)));
            }
        }
        foreach (array_keys($values) as $field) {
            if (!array_key_exists($field, self::LISTS)) {
                throw new ValueRefused((string) $field, 'is not a value of the hosting survey');
            }
        }

        return new self($values['panel'], $values['container'], $values['php'], $values['database']);
    }

    /**
     * The values to agree to: this server's own ($here), with the
     * administrator's where the server cannot tell. A value this server does
     * know is refused when it differs: what is agreed to is what was shown.
     *
     * @param array<array-key, mixed> $shown
     * @throws ValueRefused naming the field
     */
    public static function agreed(self $here, array $shown): self
    {
        $agreed = self::of($shown);
        foreach ($here->toArray() as $field => $value) {
            $asked = in_array($field, self::ASKED, true) && $value === self::UNKNOWN;
            if (!$asked && $agreed->toArray()[$field] !== $value) {
                throw new ValueRefused($field, "is $value on this server now; look at the values again");
            }
        }

        return $agreed;
    }

    /** @return array{panel: string, container: string, php: string, database: string} */
    public function toArray(): array
    {
        return [
            'panel' => $this->panel,
            'container' => $this->container,
            'php' => $this->php,
            'database' => $this->database,
        ];
    }

    /** The whole message, as it is sent. */
    public function message(): string
    {
        return json_encode(['version' => self::VERSION] + $this->toArray(), JSON_THROW_ON_ERROR);
    }
}
