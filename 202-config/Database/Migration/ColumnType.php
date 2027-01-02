<?php

declare(strict_types=1);

namespace Prosper202\Database\Migration;

/**
 * A column's type, as a definition declares it or a server reports it, in one
 * form: MySQL 8 reports `int`, MariaDB `int(11)`, for the same column, and
 * MariaDB keeps JSON in a longtext.
 */
final readonly class ColumnType
{
    /** Bits of each integer type. */
    private const array INTEGERS = ['tinyint' => 8, 'smallint' => 16, 'mediumint' => 24, 'int' => 32, 'bigint' => 64];

    /** Bytes each text and blob type holds. */
    private const array TEXTS = [
        'tinytext' => 255,
        'text' => 65535,
        'mediumtext' => 2 ** 24 - 1,
        'longtext' => 2 ** 32 - 1,
    ];
    private const array BLOBS = [
        'tinyblob' => 255,
        'blob' => 65535,
        'mediumblob' => 2 ** 24 - 1,
        'longblob' => 2 ** 32 - 1,
    ];

    private const array ALIASES = [
        'integer' => 'int', 'bool' => 'tinyint', 'boolean' => 'tinyint', 'dec' => 'decimal', 'numeric' => 'decimal',
        'fixed' => 'decimal', 'real' => 'double', 'character' => 'char',
    ];

    /** UTF-8's longest character, in bytes. */
    private const int BYTES_PER_CHARACTER = 4;

    private function __construct(
        public string $name,
        /** @var list<string> the numbers, or the values of an enum or set */
        public array $arguments,
        public bool $unsigned,
    ) {
    }

    public static function parse(string $type): self
    {
        $type = trim($type);
        if (preg_match('/\A([a-z]+)\s*(?:\((.*)\))?\s*((?:\s*(?:unsigned|signed|zerofill))*)\z/is', $type, $m) !== 1) {
            return new self(strtolower($type), [], false);
        }
        $name = strtolower($m[1]);
        $name = self::ALIASES[$name] ?? $name;
        $inside = $m[2];
        $modifiers = strtolower($m[3]);
        if ($name === 'enum' || $name === 'set') {
            preg_match_all("/'((?:[^'\\\\]|''|\\\\.)*)'/s", $inside, $values);

            return new self(
                $name,
                array_map(static fn (string $v): string => str_replace("''", "'", $v), $values[1]),
                false
            );
        }
        $arguments = $inside === '' ? [] : array_map('trim', explode(',', $inside));
        if (isset(self::INTEGERS[$name]) || $name === 'year') {
            $arguments = []; // the display width
        } elseif ($name === 'decimal') {
            $arguments = [$arguments[0] ?? '10', $arguments[1] ?? '0'];
        } elseif (($name === 'char' || $name === 'binary' || $name === 'bit') && $arguments === []) {
            $arguments = ['1'];
        } elseif (in_array($name, ['datetime', 'timestamp', 'time'], true)) {
            $arguments = [$arguments[0] ?? '0'];
        } elseif (isset(self::TEXTS[$name]) || isset(self::BLOBS[$name])) {
            $arguments = [];
        }

        return new self(
            $name,
            $arguments,
            str_contains($modifiers, 'unsigned') || str_contains($modifiers, 'zerofill')
        );
    }

    /** One spelling for every spelling of the same type. */
    public function normal(): string
    {
        $inside = $this->name === 'enum' || $this->name === 'set'
            ? implode(
                ',',
                array_map(static fn (string $v): string => "'" . str_replace("'", "''", $v) . "'", $this->arguments)
            )
            : implode(',', $this->arguments);

        return $this->name . ($inside === '' ? '' : '(' . $inside . ')') . ($this->unsigned ? ' unsigned' : '');
    }

    /**
     * Whether a column of this type does for one a definition declares as $wanted.
     *
     * @param bool $neverNegative whether nothing below zero is ever stored in it, as in an id
     */
    public function fit(self $wanted, bool $neverNegative = false): Fit
    {
        if (
            $neverNegative
            && $this->unsigned
            && !$wanted->unsigned
            && isset(self::INTEGERS[$this->name], self::INTEGERS[$wanted->name])
        ) {
            return self::INTEGERS[$this->name] >= self::INTEGERS[$wanted->name] ? Fit::Wider : Fit::Narrower;
        }
        if ($this->normal() === $wanted->normal() || ($wanted->name === 'json' && $this->name === 'longtext')) {
            return Fit::Same;
        }
        $holds = $this->holds($wanted);

        return $holds === null ? Fit::Different : ($holds ? Fit::Wider : Fit::Narrower);
    }

    /** Null when the two are not of one kind. */
    private function holds(self $wanted): ?bool
    {
        if (isset(self::INTEGERS[$this->name], self::INTEGERS[$wanted->name])) {
            $bits = self::INTEGERS[$this->name];
            $needed = self::INTEGERS[$wanted->name];
            if ($this->unsigned === $wanted->unsigned) {
                return $bits >= $needed;
            }

            return !$this->unsigned && $bits > $needed;
        }
        if ($this->name === 'decimal' && $wanted->name === 'decimal') {
            [$digits, $scale] = array_map('intval', $this->arguments);
            [$neededDigits, $neededScale] = array_map('intval', $wanted->arguments);

            return $scale >= $neededScale && $digits - $scale >= $neededDigits - $neededScale
                && (!$this->unsigned || $wanted->unsigned);
        }
        if (in_array($this->name, ['float', 'double'], true) && in_array($wanted->name, ['float', 'double'], true)) {
            return ($this->name === 'double' || $wanted->name === 'float') && (!$this->unsigned || $wanted->unsigned);
        }
        if (($this->name === 'enum' || $this->name === 'set') && $this->name === $wanted->name) {
            return array_diff($wanted->arguments, $this->arguments) === [];
        }
        if ($this->name === $wanted->name && in_array($this->name, ['datetime', 'timestamp', 'time', 'bit'], true)) {
            return (int) $this->arguments[0] >= (int) $wanted->arguments[0];
        }

        return $this->holdsText($wanted, ['char', 'varchar'], self::TEXTS, self::BYTES_PER_CHARACTER)
            ?? $this->holdsText($wanted, ['binary', 'varbinary'], self::BLOBS, 1);
    }

    /**
     * @param array{string, string} $sized the fixed and the varying type, whose argument is a length
     * @param array<string, int> $bytes the others, each with the bytes it holds
     */
    private function holdsText(self $wanted, array $sized, array $bytes, int $width): ?bool
    {
        $isSized = in_array($this->name, $sized, true);
        $wantsSized = in_array($wanted->name, $sized, true);
        if ((!$isSized && !isset($bytes[$this->name])) || (!$wantsSized && !isset($bytes[$wanted->name]))) {
            return null;
        }
        // A fixed column cuts trailing spaces, or pads: what was stored is not what is read.
        if ($this->name === $sized[0] && $wanted->name !== $sized[0]) {
            return false;
        }
        if ($isSized) {
            return (int) $this->arguments[0] >= ($wantsSized ? (int) $wanted->arguments[0] : $bytes[$wanted->name]);
        }

        return $bytes[$this->name] >= ($wantsSized ? (int) $wanted->arguments[0] * $width : $bytes[$wanted->name]);
    }
}
