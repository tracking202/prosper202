<?php

declare(strict_types=1);

namespace Prosper202\Consent;

use Prosper202\Database\Connection;

/**
 * An account's consent settings for its landing pages (Personal settings,
 * `PUT /users/{id}/preferences`): whether the landing page script shows its
 * built-in banner, whether it reads the page's own consent tool (IAB TCF v2,
 * Google Consent Mode), and the banner's wording, where '' stands for the
 * default wording.
 *
 * Whether a visitor is asked at all is not here: the account's privacy
 * setting decides that (trackingEnabled(); a visitor it holds back is linked
 * by nothing until they say yes). With the banner off and no tool on the
 * page, such a visitor stays unasked, and so unlinked.
 */
final class BannerSettings
{
    public const DEFAULT_TITLE = 'Your privacy choices';
    public const DEFAULT_TEXT = 'We use an identifier kept in your browser to measure which ads and pages'
        . ' brought you here. Nothing is stored or linked to you unless you accept.'
        . ' You can change your choice at any time.';
    public const DEFAULT_ACCEPT = 'Accept';
    public const DEFAULT_REJECT = 'Reject';
    public const DEFAULT_LINK = 'Privacy policy';

    /**
     * The wording columns, column => [the text the banner shows when it is
     * '', the column's width in characters].
     *
     * @var array<string, array{0: string, 1: int}>
     */
    public const TEXT_COLUMNS = [
        'user_consent_title' => [self::DEFAULT_TITLE, 80],
        'user_consent_text' => [self::DEFAULT_TEXT, 600],
        'user_consent_accept' => [self::DEFAULT_ACCEPT, 40],
        'user_consent_reject' => [self::DEFAULT_REJECT, 40],
        'user_consent_link' => [self::DEFAULT_LINK, 40],
    ];
    public const POLICY_URL_COLUMN = 'user_consent_policy_url';
    public const POLICY_URL_WIDTH = 255;
    /** The switches: 1 on, 0 off. */
    public const SWITCH_COLUMNS = ['user_pref_consent_banner', 'user_pref_consent_tools'];

    /** @param array<string, string> $texts column => the text shown */
    private function __construct(
        public readonly bool $bannerOn,
        public readonly bool $readsTools,
        public readonly array $texts,
        public readonly string $policyUrl,
    ) {
    }

    /**
     * The settings a stored row holds. A switch that is not 0 or 1 is not a
     * setting this code wrote: the banner then shows and tools are read, the
     * reading under which a visitor can still be asked, since neither switch
     * lets anything be linked without a yes.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $texts = [];
        foreach (self::TEXT_COLUMNS as $column => [$default, $width]) {
            $value = $row[$column] ?? '';
            $value = is_string($value) ? trim($value) : '';
            $texts[$column] = $value === '' ? $default : mb_substr($value, 0, $width);
        }
        $policy = $row[self::POLICY_URL_COLUMN] ?? '';
        $policy = is_string($policy) ? self::acceptedPolicyUrlOrEmpty($policy) : '';

        return new self(
            self::switchOn($row['user_pref_consent_banner'] ?? null),
            self::switchOn($row['user_pref_consent_tools'] ?? null),
            $texts,
            $policy
        );
    }

    /** No row (an account made before its preferences row): the defaults of a new account. */
    public static function defaults(): self
    {
        return self::fromRow(['user_pref_consent_banner' => 1, 'user_pref_consent_tools' => 1]);
    }

    /**
     * What a page's script uses when the settings cannot be read: no banner
     * (a page with a consent tool of its own must not get a second one), the
     * tools read. The visitor stays unasked rather than linked.
     */
    public static function unreadable(): self
    {
        return self::fromRow(['user_pref_consent_banner' => 0, 'user_pref_consent_tools' => 1]);
    }

    /** The account's settings; a failed read throws. */
    public static function forAccount(Connection $conn, int $userId): self
    {
        $stmt = $conn->prepareRead(
            'SELECT user_pref_consent_banner, user_pref_consent_tools, user_consent_title, user_consent_text,'
            . ' user_consent_accept, user_consent_reject, user_consent_link, user_consent_policy_url'
            . ' FROM 202_users_pref WHERE user_id = ? LIMIT 1'
        );
        $conn->bind($stmt, 'i', [$userId]);
        $row = $conn->fetchOne($stmt);

        return $row === null ? self::defaults() : self::fromRow($row);
    }

    /**
     * The notice a visitor is shown, as one string that changes whenever any
     * part of it does: each part length-prefixed, so no two notices hash
     * alike by moving text between parts (CLAUDE.md #17).
     */
    public function notice(): string
    {
        $parts = array_values($this->texts);
        $parts[] = $this->policyUrl;
        $out = '';
        foreach ($parts as $part) {
            $out .= strlen($part) . ':' . $part . ';';
        }

        return $out;
    }

    public function noticeHash(): string
    {
        return hash('sha256', 'p202-consent-notice-v1' . "\0" . $this->notice());
    }

    /**
     * The notice as stored beside its records (202_consent_notices).
     *
     * @throws \JsonException
     */
    public function noticeJson(): string
    {
        return json_encode(
            ['title' => $this->texts['user_consent_title'], 'text' => $this->texts['user_consent_text'],
                'accept' => $this->texts['user_consent_accept'], 'reject' => $this->texts['user_consent_reject'],
                'link' => $this->texts['user_consent_link'], 'policy_url' => $this->policyUrl],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    /**
     * What the landing page script is given.
     *
     * @return array<string, mixed>
     */
    public function forScript(): array
    {
        return [
            'banner' => $this->bannerOn,
            'tools' => $this->readsTools,
            'title' => $this->texts['user_consent_title'],
            'text' => $this->texts['user_consent_text'],
            'accept' => $this->texts['user_consent_accept'],
            'reject' => $this->texts['user_consent_reject'],
            'link' => $this->texts['user_consent_link'],
            'policyUrl' => $this->policyUrl,
            'notice' => $this->noticeHash(),
        ];
    }

    /**
     * A wording column's value for the write: trimmed, '' for the default,
     * at most the column's width in characters, and no control characters
     * (the banner shows it as text, never as HTML).
     *
     * @throws \InvalidArgumentException naming what the column takes
     */
    public static function acceptedText(string $column, string $value): string
    {
        if (!isset(self::TEXT_COLUMNS[$column])) {
            throw new \LogicException("BannerSettings: $column is not a wording column");
        }
        $value = trim($value);
        if (preg_match('//u', $value) !== 1) {
            throw new \InvalidArgumentException('Must be UTF-8 text');
        }
        $width = self::TEXT_COLUMNS[$column][1];
        if (mb_strlen($value) > $width) {
            throw new \InvalidArgumentException("At most $width characters (\"\" for the default wording)");
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
            throw new \InvalidArgumentException('Must not contain control characters');
        }

        return $value;
    }

    /**
     * The privacy policy link: '' for none, else an http or https URL with
     * a host, at most 255 characters. Anything else (javascript:, a bare
     * path) is refused rather than shown as a link.
     *
     * @throws \InvalidArgumentException
     */
    public static function acceptedPolicyUrl(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (strlen($value) > self::POLICY_URL_WIDTH) {
            throw new \InvalidArgumentException('At most ' . self::POLICY_URL_WIDTH . ' characters');
        }
        $parts = parse_url($value);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        if (
            !is_array($parts) || !in_array($scheme, ['http', 'https'], true) || ($parts['host'] ?? '') === ''
            || preg_match('/[\x00-\x20\x7F"<>\\\\`]/', $value) === 1
        ) {
            throw new \InvalidArgumentException(
                'Must be an http:// or https:// address such as https://example.com/privacy (or "" for none)'
            );
        }

        return $value;
    }

    /** A stored link read for the page: one that would be refused now is not shown. */
    private static function acceptedPolicyUrlOrEmpty(string $value): string
    {
        try {
            return self::acceptedPolicyUrl($value);
        } catch (\InvalidArgumentException) {
            return '';
        }
    }

    private static function switchOn(mixed $stored): bool
    {
        $value = is_int($stored) ? (string) $stored : $stored;

        return $value !== '0';
    }
}
