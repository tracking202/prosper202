<?php

declare(strict_types=1);

namespace Prosper202\Http;

/**
 * An account's privacy switches, one setting (PrivacySetting::SETTINGS) per
 * purpose. A NULL column follows user_pref_privacy, the single setting there
 * was before 1.9.83; user_pref_privacy itself is kept as the strictest of the
 * three, so code that still reads it alone holds back at least as much.
 */
final class PrivacySwitches
{
    private function __construct(
        public readonly string $masking,
        public readonly string $cookies,
        public readonly string $consent
    ) {
    }

    /** Every purpose at one setting; anything that is not a setting is 'all'. */
    public static function uniform(mixed $setting): self
    {
        $setting = PrivacySetting::strictest($setting);

        return new self($setting, $setting, $setting);
    }

    /**
     * A 202_users_pref row's switches. A row without the purpose columns (the
     * 1.9.83 upgrade has not run) reads as its single setting. So does a row
     * whose single setting is not its purposes' strictest: whatever wrote it
     * knew only that column (an older version, after a rollback), and its
     * choice is the later one. A stored value that is not a setting is 'all'.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $single = $row['user_pref_privacy'] ?? null;
        $settings = [];
        $readable = true;
        foreach (PrivacyPurpose::cases() as $purpose) {
            $stored = $row[$purpose->column()] ?? null;
            $readable = $readable && ($stored === null || in_array($stored, PrivacySetting::SETTINGS, true));
            $settings[] = PrivacySetting::strictest($stored ?? $single);
        }
        $switches = new self(...$settings);

        return $readable && $switches->overall() !== PrivacySetting::strictest($single)
            ? self::uniform($single)
            : $switches;
    }

    /** The stricter setting of the two, purpose by purpose. */
    public function with(self $other): self
    {
        return new self(
            PrivacySetting::strictest($this->masking, $other->masking),
            PrivacySetting::strictest($this->cookies, $other->cookies),
            PrivacySetting::strictest($this->consent, $other->consent)
        );
    }

    /** These switches, asking at least every visitor who may be in Europe for consent first. */
    public function askingEurope(): self
    {
        return $this->with(new self('disabled', 'disabled', 'eu'));
    }

    public function of(PrivacyPurpose $purpose): string
    {
        return match ($purpose) {
            PrivacyPurpose::Masking => $this->masking,
            PrivacyPurpose::Cookies => $this->cookies,
            PrivacyPurpose::Consent => $this->consent,
        };
    }

    /** What user_pref_privacy holds for these switches. */
    public function overall(): string
    {
        return PrivacySetting::strictest($this->masking, $this->cookies, $this->consent);
    }

    /** What governs handing a visitor's whole address to a third party: it is neither masked nor waiting for a yes. */
    public function addressSharing(): string
    {
        return PrivacySetting::strictest($this->masking, $this->consent);
    }

    /** @param \Closure(): bool $visitorMayBeInEu asked only under 'eu' */
    public function holdsBack(PrivacyPurpose $purpose, \Closure $visitorMayBeInEu): bool
    {
        return !PrivacyMode::tracksInFull($this->of($purpose), $visitorMayBeInEu);
    }

    /**
     * Whether the visitor may be recognised: the cookie switch lets them be,
     * and where the consent switch asks first, they said yes.
     *
     * @param \Closure(): bool $visitorMayBeInEu
     */
    public function mayRecognise(bool $saidYes, \Closure $visitorMayBeInEu): bool
    {
        return !$this->holdsBack(PrivacyPurpose::Cookies, $visitorMayBeInEu)
            && ($saidYes || !$this->holdsBack(PrivacyPurpose::Consent, $visitorMayBeInEu));
    }

    /**
     * These switches with $settings applied. A purpose not named keeps the
     * setting it has; 'user_pref_privacy' alone sets every purpose. Named with
     * purposes it is either the value they have now (a GET body sent back) or
     * the one they come to.
     *
     * @param array<string, mixed> $settings column => setting, already held to
     *        PrivacySetting::SETTINGS; other columns are ignored
     * @throws \InvalidArgumentException when the settings contradict each other
     */
    public function changedBy(array $settings): self
    {
        $single = $settings['user_pref_privacy'] ?? null;
        $named = array_intersect_key($settings, array_flip(PrivacyPurpose::columns()));
        if ($named !== [] && $single === $this->overall()) {
            $single = null;
        }
        $of = fn (PrivacyPurpose $purpose): string
            => PrivacySetting::strictest($named[$purpose->column()] ?? $single ?? $this->of($purpose));
        $changed = new self($of(PrivacyPurpose::Masking), $of(PrivacyPurpose::Cookies), $of(PrivacyPurpose::Consent));
        if ($single !== null && $changed->overall() !== $single) {
            throw new \InvalidArgumentException(
                'Sets every privacy switch, and the switches sent with it come to ' . $changed->overall()
                . '. Send it alone, or send only the switches: ' . implode(', ', PrivacyPurpose::columns())
            );
        }

        return $changed;
    }

    /** @return array<string, string> the privacy columns that store these switches */
    public function columns(): array
    {
        $columns = ['user_pref_privacy' => $this->overall()];
        foreach (PrivacyPurpose::cases() as $purpose) {
            $columns[$purpose->column()] = $this->of($purpose);
        }

        return $columns;
    }

    /**
     * user_pref_privacy as SQL, read as PHP reads it: exactly a setting, and
     * 'all' for anything else ('EU' equals 'eu' under the column's collation).
     * The upgrade gives the purpose columns this value.
     */
    public static function singleSettingSql(): string
    {
        return "CASE WHEN CAST(`user_pref_privacy` AS BINARY) IN ('" . implode("', '", PrivacySetting::SETTINGS)
            . "') THEN `user_pref_privacy` ELSE 'all' END";
    }

    /**
     * A row's privacy columns as they are in force, never NULL.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed> the row
     */
    public static function effective(array $row): array
    {
        if (!isset($row['user_pref_privacy'])) {
            return $row;
        }

        // Before the 1.9.83 upgrade the row has no purpose column to answer.
        return array_replace($row, array_intersect_key(self::fromRow($row)->columns(), $row));
    }
}
