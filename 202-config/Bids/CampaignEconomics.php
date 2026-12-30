<?php

declare(strict_types=1);

namespace Prosper202\Bids;

use Api\V3\Controllers\UsersController;
use JsonException;
use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;
use UnexpectedValueException;

/**
 * A campaign's unit economics, as its owner gave them, kept in
 * 202_campaign_economics (one row per campaign). Every field is optional:
 * null means "not given", and the bids then take the figure measured from
 * the campaign's traffic and customers, or a default (BidReport). Rates are
 * percent, 0 to 100; money is in the account's currency.
 *
 * The API, the CLI and Analyze › Target Bids write through one check
 * (fromBody() for a JSON body, fromForm() for the page's text fields), so
 * every surface accepts the same values and names the field it refuses.
 *
 * @phpstan-type Platform array{name: string, ctr_pct: float, converts_pct: float}
 * @phpstan-type Economics array{model: ?string, order_value: ?float, monthly_churn_pct: ?float,
 *     repeat_orders_per_year: ?float, horizon_months: ?int, gross_margin_pct: ?float, payment_fees_pct: ?float,
 *     refund_rate_pct: ?float, fixed_cost_per_customer: ?float, conv_rate_pct: ?float, close_rate_pct: ?float,
 *     keep_profit_pct: ?float, platforms: ?list<Platform>}
 */
final class CampaignEconomics
{
    public const array MODELS = ['subscription', 'orders'];
    public const int HORIZON_MAX = 60;
    public const int PLATFORMS_MAX = 10;
    public const int PLATFORM_NAME_MAX = 50;
    public const float MONEY_MAX = 100000000.0;
    /** The decimal places every figure's column keeps (decimal(n,5)). */
    public const int DECIMALS = 5;

    /**
     * The numbers: [lowest, whether the lowest is allowed, highest, whether
     * the highest is allowed, what the field is].
     *
     * @var array<string, array{0: float, 1: bool, 2: float, 3: bool, 4: string}>
     */
    public const array NUMBERS = [
        'order_value' => [0.0, false, self::MONEY_MAX, true, 'the order value, or a subscription\'s monthly price'],
        'monthly_churn_pct' => [0.0, true, 100.0, false, 'the share of subscribers who cancel each month, in percent'],
        'repeat_orders_per_year' => [0.0, true, 365.0, true, 'the extra orders a customer places a year'],
        'gross_margin_pct' => [0.0, false, 100.0, true, 'the gross margin, in percent'],
        'payment_fees_pct' => [0.0, true, 100.0, false, 'the payment fees, in percent of a sale'],
        'refund_rate_pct' => [0.0, true, 100.0, true, 'the share of first-sale value refunded, in percent'],
        'fixed_cost_per_customer' => [0.0, true, self::MONEY_MAX, true, 'what each new customer costs besides the ads'],
        'conv_rate_pct' => [0.0, false, 100.0, true, 'the share of clicks that become a lead or a sale, in percent'],
        'close_rate_pct' => [0.0, false, 100.0, true, 'the share of leads that become customers, in percent'],
        'keep_profit_pct' => [
            0.0, true, 95.0, true, 'the share of a customer\'s profit to keep rather than spend on ads, in percent',
        ],
    ];

    /** Every field, in the order the answers list them. */
    public const array FIELDS = [
        'model', 'order_value', 'monthly_churn_pct', 'repeat_orders_per_year', 'horizon_months',
        'gross_margin_pct', 'payment_fees_pct', 'refund_rate_pct', 'fixed_cost_per_customer',
        'conv_rate_pct', 'close_rate_pct', 'keep_profit_pct', 'platforms',
    ];

    public function __construct(private readonly Connection $conn)
    {
    }

    /** @return Economics nothing given */
    public static function none(): array
    {
        return array_fill_keys(self::FIELDS, null);
    }

    /**
     * The fields of a JSON body, each checked: a number is a JSON number,
     * `model` one of MODELS, `horizon_months` a whole number, `platforms` a
     * list of {name, ctr_pct, converts_pct}, and null clears the field.
     * Only the keys present are returned; one that cannot be stored as sent
     * is in $errors under its name, never dropped or cut. The caller refuses
     * keys that are not FIELDS before this runs.
     *
     * @param array<string, mixed> $body
     * @param array<string, string> $errors
     * @return array<string, mixed> field => checked value or null
     */
    public static function fromBody(array $body, array &$errors): array
    {
        $out = [];
        foreach (self::FIELDS as $field) {
            if (!array_key_exists($field, $body)) {
                continue;
            }
            $value = $body[$field];
            if ($value === null) {
                $out[$field] = null;
                continue;
            }
            $out[$field] = match ($field) {
                'model' => self::model($value, $field, $errors),
                'horizon_months' => self::horizon($value, $field, $errors),
                'platforms' => self::platforms($value, $field, $errors),
                default => self::number($value, $field, $errors),
            };
        }

        return $out;
    }

    /**
     * The page's form: every field as text, an empty one meaning "not
     * given"; platforms one a line as "name, CTR %, converts %", or [] for no platforms.
     *
     * @param array<string, mixed> $post
     * @param array<string, string> $errors
     * @return Economics
     */
    public static function fromForm(array $post, array &$errors): array
    {
        $body = [];
        foreach (self::FIELDS as $field) {
            $raw = $post[$field] ?? '';
            if (!is_string($raw)) {
                $errors[$field] = 'Send ' . self::what($field) . ' as text.';
                continue;
            }
            $raw = trim($raw);
            if ($raw === '') {
                $body[$field] = null;
                continue;
            }
            $body[$field] = match ($field) {
                'model' => $raw,
                'platforms' => self::platformLines($raw, $errors),
                default => self::numericText($raw, $field, $errors),
            };
        }
        if (($body['platforms'] ?? null) === false) {
            unset($body['platforms']);
        }

        return self::fromBody($body, $errors) + self::none();
    }

    /**
     * The campaign's economics, when the campaign is the user's and has
     * any; null otherwise. A stored row that does not read is an
     * UnexpectedValueException naming the column, never "none given".
     *
     * @return Economics|null
     */
    public function load(int $userId, int $campaignId): ?array
    {
        return $this->read($userId, $campaignId, false);
    }

    /**
     * Change the figures $changes names (a checked fromBody() answer; null
     * clears one) and keep the rest, for a live campaign of the user's:
     * the campaign's row is locked first and the stored figures read on
     * the write connection under it, so two changes at once each keep the
     * other's. Answers the economics as stored, or null when the campaign
     * is not the user's.
     *
     * @param array<string, mixed> $changes
     * @return Economics|null
     */
    public function update(int $userId, int $campaignId, array $changes): ?array
    {
        return $this->conn->transaction(function () use ($userId, $campaignId, $changes): ?array {
            $lock = $this->conn->prepareWrite(
                'SELECT aff_campaign_id FROM 202_aff_campaigns
                  WHERE aff_campaign_id = ? AND user_id = ? AND aff_campaign_deleted = 0 LIMIT 1 FOR UPDATE'
            );
            $this->conn->bind($lock, 'ii', [$campaignId, $userId]);
            if ($this->conn->fetchOne($lock) === null) {
                return null;
            }
            $stored = $this->read($userId, $campaignId, true) ?? self::none();
            $economics = array_replace($stored, array_intersect_key($changes, self::none()));
            $this->write($userId, $campaignId, $economics);

            return $economics;
        });
    }

    /** @return Economics|null */
    private function read(int $userId, int $campaignId, bool $onWrite): ?array
    {
        $sql =
            'SELECT ce.econ_model, ce.econ_order_value, ce.econ_monthly_churn_pct, ce.econ_repeat_orders_per_year,
                    ce.econ_horizon_months, ce.econ_gross_margin_pct, ce.econ_payment_fees_pct, ce.econ_refund_rate_pct,
                    ce.econ_fixed_cost_per_customer, ce.econ_conv_rate_pct, ce.econ_close_rate_pct,
                    ce.econ_keep_profit_pct, ce.econ_platforms, ce.econ_updated_at
               FROM ' . TableRegistry::CAMPAIGN_ECONOMICS . ' AS ce
               JOIN 202_aff_campaigns AS ac ON ac.aff_campaign_id = ce.aff_campaign_id AND ac.user_id = ce.user_id
              WHERE ce.aff_campaign_id = ? AND ce.user_id = ? AND ac.aff_campaign_deleted = 0
              LIMIT 1';
        $stmt = $onWrite ? $this->conn->prepareWrite($sql) : $this->conn->prepareRead($sql);
        $this->conn->bind($stmt, 'ii', [$campaignId, $userId]);
        $row = $this->conn->fetchOne($stmt);

        return $row === null ? null : self::fromRow($row);
    }

    /** When the campaign's economics were last saved, or null when it has none. */
    public function updatedAt(int $userId, int $campaignId): ?int
    {
        $stmt = $this->conn->prepareRead(
            'SELECT econ_updated_at FROM ' . TableRegistry::CAMPAIGN_ECONOMICS
                . ' WHERE aff_campaign_id = ? AND user_id = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'ii', [$campaignId, $userId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return null;
        }
        $at = $row['econ_updated_at'];
        if (!is_int($at) && !(is_string($at) && ctype_digit($at))) {
            throw new UnexpectedValueException('The stored econ_updated_at is not a time');
        }

        return (int) $at;
    }

    /**
     * Store the campaign's economics whole, for a live campaign of the
     * user's only: the row is selected from 202_aff_campaigns under the
     * user's id, so another account's campaign id writes nothing. Nothing
     * given removes the row. Answers whether the campaign was the user's.
     *
     * @param Economics $economics
     */
    public function save(int $userId, int $campaignId, array $economics): bool
    {
        if (!$this->isTheirs($userId, $campaignId)) {
            return false;
        }
        $this->write($userId, $campaignId, $economics);

        return true;
    }

    /**
     * Read the currency and its latest change together, from the writer.
     *
     * @return ?array{currency: string, version: string}
     */
    public function formCurrency(int $userId): ?array
    {
        $stmt = $this->conn->prepareWrite(
            "SELECT p.user_account_currency,
                    COALESCE((SELECT MAX(cc.change_id) FROM 202_currency_changes cc
                              WHERE cc.user_id = p.user_id AND cc.kind = 'change'), 0) AS revision
             FROM 202_users_pref p WHERE p.user_id = ?"
        );
        $this->conn->bind($stmt, 'i', [$userId]);
        $pref = $this->conn->fetchOne($stmt);
        if ($pref === null) {
            return null;
        }
        $currency = UsersController::normalizeCurrency($pref['user_account_currency']);

        return ['currency' => $currency, 'version' => $currency . ':' . $pref['revision']];
    }

    /**
     * Save a rendered form only while its currency version still matches.
     * Lock preferences before writing economics, in currency changes' order.
     * Null means the form's currency version no longer matches.
     *
     * @param Economics $economics
     */
    public function saveForCurrency(int $userId, int $campaignId, array $economics, string $formVersion): ?bool
    {
        return $this->conn->transaction(function () use ($userId, $campaignId, $economics, $formVersion): ?bool {
            $stmt = $this->conn->prepareWrite('SELECT user_id FROM 202_users_pref WHERE user_id = ? FOR UPDATE');
            $this->conn->bind($stmt, 'i', [$userId]);
            $locked = $this->conn->fetchOne($stmt);
            if ($locked === null || $formVersion !== ($this->formCurrency($userId)['version'] ?? null)) {
                return null;
            }

            return $this->save($userId, $campaignId, $economics);
        });
    }

    /** @param Economics $economics */
    private function write(int $userId, int $campaignId, array $economics): void
    {
        if ($economics === self::none()) {
            $stmt = $this->conn->prepareWrite(
                'DELETE FROM ' . TableRegistry::CAMPAIGN_ECONOMICS . ' WHERE aff_campaign_id = ? AND user_id = ?'
            );
            $this->conn->bind($stmt, 'ii', [$campaignId, $userId]);
            $this->conn->executeUpdate($stmt);

            return;
        }
        $platforms = null;
        if ($economics['platforms'] !== null) {
            try {
                $platforms = json_encode($economics['platforms'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            } catch (JsonException $e) {
                throw new UnexpectedValueException('The platforms could not be encoded', 0, $e);
            }
        }
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO ' . TableRegistry::CAMPAIGN_ECONOMICS . '
                    (aff_campaign_id, user_id, econ_model, econ_order_value, econ_monthly_churn_pct,
                     econ_repeat_orders_per_year, econ_horizon_months, econ_gross_margin_pct, econ_payment_fees_pct,
                     econ_refund_rate_pct, econ_fixed_cost_per_customer, econ_conv_rate_pct, econ_close_rate_pct,
                     econ_keep_profit_pct, econ_platforms, econ_updated_at)
             SELECT ac.aff_campaign_id, ac.user_id, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
               FROM 202_aff_campaigns AS ac
              WHERE ac.aff_campaign_id = ? AND ac.user_id = ? AND ac.aff_campaign_deleted = 0
             ON DUPLICATE KEY UPDATE
                    user_id = VALUES(user_id),
                    econ_model = VALUES(econ_model),
                    econ_order_value = VALUES(econ_order_value),
                    econ_monthly_churn_pct = VALUES(econ_monthly_churn_pct),
                    econ_repeat_orders_per_year = VALUES(econ_repeat_orders_per_year),
                    econ_horizon_months = VALUES(econ_horizon_months),
                    econ_gross_margin_pct = VALUES(econ_gross_margin_pct),
                    econ_payment_fees_pct = VALUES(econ_payment_fees_pct),
                    econ_refund_rate_pct = VALUES(econ_refund_rate_pct),
                    econ_fixed_cost_per_customer = VALUES(econ_fixed_cost_per_customer),
                    econ_conv_rate_pct = VALUES(econ_conv_rate_pct),
                    econ_close_rate_pct = VALUES(econ_close_rate_pct),
                    econ_keep_profit_pct = VALUES(econ_keep_profit_pct),
                    econ_platforms = VALUES(econ_platforms),
                    econ_updated_at = VALUES(econ_updated_at)'
        );
        $this->conn->bind($stmt, 'sdddidddddddsiii', [
            $economics['model'],
            $economics['order_value'],
            $economics['monthly_churn_pct'],
            $economics['repeat_orders_per_year'],
            $economics['horizon_months'],
            $economics['gross_margin_pct'],
            $economics['payment_fees_pct'],
            $economics['refund_rate_pct'],
            $economics['fixed_cost_per_customer'],
            $economics['conv_rate_pct'],
            $economics['close_rate_pct'],
            $economics['keep_profit_pct'],
            $platforms,
            time(),
            $campaignId,
            $userId,
        ]);
        $this->conn->executeUpdate($stmt);
    }

    /** Whether the id names a live campaign of the user's. */
    public function isTheirs(int $userId, int $campaignId): bool
    {
        $stmt = $this->conn->prepareRead(
            'SELECT aff_campaign_id FROM 202_aff_campaigns
              WHERE aff_campaign_id = ? AND user_id = ? AND aff_campaign_deleted = 0 LIMIT 1'
        );
        $this->conn->bind($stmt, 'ii', [$campaignId, $userId]);

        return $this->conn->fetchOne($stmt) !== null;
    }

    /**
     * A stored row, read exactly.
     *
     * @param array<string, mixed> $row
     * @return Economics
     */
    public static function fromRow(array $row): array
    {
        $out = self::none();
        $model = $row['econ_model'] ?? null;
        if ($model !== null) {
            if (!in_array($model, self::MODELS, true)) {
                throw new UnexpectedValueException(
                    'The stored econ_model is not one of ' . implode(', ', self::MODELS)
                );
            }
            $out['model'] = $model;
        }
        foreach (array_keys(self::NUMBERS) as $field) {
            $value = $row['econ_' . $field] ?? null;
            if ($value === null) {
                continue;
            }
            if (!is_numeric($value)) {
                throw new UnexpectedValueException("The stored econ_$field is not a number");
            }
            $errors = [];
            $out[$field] = self::number((float) $value, $field, $errors);
            if ($errors !== []) {
                throw new UnexpectedValueException("The stored econ_$field is out of range: " . $errors[$field]);
            }
        }
        $horizon = $row['econ_horizon_months'] ?? null;
        if ($horizon !== null) {
            $errors = [];
            $months = is_string($horizon) && ctype_digit($horizon) ? (int) $horizon : $horizon;
            $out['horizon_months'] = self::horizon($months, 'horizon_months', $errors);
            if ($errors !== []) {
                throw new UnexpectedValueException('The stored econ_horizon_months is out of range');
            }
        }
        $json = $row['econ_platforms'] ?? null;
        if ($json !== null) {
            if (!is_string($json)) {
                throw new UnexpectedValueException('The stored econ_platforms is not text');
            }
            try {
                $list = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new UnexpectedValueException('The stored econ_platforms is not JSON: ' . $e->getMessage(), 0, $e);
            }
            $errors = [];
            $out['platforms'] = self::platforms($list, 'platforms', $errors);
            if ($errors !== []) {
                throw new UnexpectedValueException('The stored econ_platforms does not read: '
                    . implode(' ', array_map(
                        static fn (string $k, string $v): string => "$k: $v",
                        array_keys($errors),
                        $errors
                    )));
            }
        }

        return $out;
    }

    /** What a field is, as an error names it. */
    public static function what(string $field): string
    {
        return match ($field) {
            'model' => 'the revenue model (' . implode(' or ', self::MODELS) . ')',
            'horizon_months' => 'the months of revenue to count',
            'platforms' => 'the ad platforms',
            default => self::NUMBERS[$field][4],
        };
    }

    /** @param array<string, string> $errors */
    private static function model(mixed $value, string $field, array &$errors): ?string
    {
        if (is_string($value) && in_array($value, self::MODELS, true)) {
            return $value;
        }
        $errors[$field] = 'The revenue model is one of: ' . implode(', ', self::MODELS) . '.';

        return null;
    }

    /** @param array<string, string> $errors */
    private static function horizon(mixed $value, string $field, array &$errors): ?int
    {
        if (is_int($value) && $value >= 1 && $value <= self::HORIZON_MAX) {
            return $value;
        }
        if (is_float($value) && floor($value) === $value && $value >= 1 && $value <= self::HORIZON_MAX) {
            return (int) $value;
        }
        $errors[$field] = 'The months of revenue to count is a whole number from 1 to ' . self::HORIZON_MAX . '.';

        return null;
    }

    /** @param array<string, string> $errors */
    private static function number(mixed $value, string $field, array &$errors): ?float
    {
        [$low, $lowIn, $high, $highIn, $what] = self::NUMBERS[$field];
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) {
            $errors[$field] = ucfirst($what) . ' is a number.';

            return null;
        }
        $value = (float) $value;
        // The column rounds a finer figure in silence, even in strict mode,
        // and the rounded one can fall outside the range (0.000001 is 0).
        if (round($value, self::DECIMALS) !== $value) {
            $errors[$field] = ucfirst($what) . ' takes at most ' . self::DECIMALS . ' decimal places.';

            return null;
        }
        $aboveLow = $lowIn ? $value >= $low : $value > $low;
        $belowHigh = $highIn ? $value <= $high : $value < $high;
        if (!$aboveLow || !$belowHigh) {
            $errors[$field] = ucfirst($what) . ' is ' . ($lowIn ? 'from ' : 'above ') . self::shown($low)
                . ($highIn ? ' to ' : ' and under ') . self::shown($high) . '.';

            return null;
        }

        return $value;
    }

    /**
     * @param array<string, string> $errors
     * @return list<Platform>|null
     */
    private static function platforms(mixed $value, string $field, array &$errors): ?array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > self::PLATFORMS_MAX) {
            $errors[$field] = 'A list of at most ' . self::PLATFORMS_MAX
                . ' ad platforms, each {name, ctr_pct, converts_pct}.';

            return null;
        }
        $out = [];
        $seen = [];
        $failed = false;
        foreach ($value as $n => $p) {
            $at = "$field.$n";
            if (!is_array($p) || ($p !== [] && array_is_list($p))) {
                $errors[$at] = 'An ad platform is an object: {name, ctr_pct, converts_pct}.';
                $failed = true;
                continue;
            }
            foreach (array_diff(array_keys($p), ['name', 'ctr_pct', 'converts_pct']) as $key) {
                $errors["$at.$key"] = 'An ad platform takes name, ctr_pct and converts_pct.';
                $failed = true;
            }
            $name = $p['name'] ?? null;
            if (
                !is_string($name) || trim($name) !== $name || $name === ''
                || mb_strlen($name, 'UTF-8') > self::PLATFORM_NAME_MAX
                || preg_match('/[\x00-\x1f\x7f]/', $name) === 1
            ) {
                $errors["$at.name"] = 'A name of 1 to ' . self::PLATFORM_NAME_MAX
                    . ' characters, with no spaces around it.';
                $failed = true;
            } elseif (isset($seen[mb_strtolower($name, 'UTF-8')])) {
                $errors["$at.name"] = $name . ' is listed already.';
                $failed = true;
            } else {
                $seen[mb_strtolower($name, 'UTF-8')] = true;
            }
            $ctr = $p['ctr_pct'] ?? null;
            if ((!is_int($ctr) && !is_float($ctr)) || !($ctr > 0 && $ctr <= 100)) {
                $errors["$at.ctr_pct"] = 'The share of views that are clicked, in percent: above 0 and at most 100.';
                $failed = true;
            }
            $converts = array_key_exists('converts_pct', $p) ? $p['converts_pct'] : 100;
            if ((!is_int($converts) && !is_float($converts)) || !($converts > 0 && $converts <= 1000)) {
                $errors["$at.converts_pct"] = 'How well its clicks convert against the campaign\'s, in percent'
                    . ' (100 is the same): above 0 and at most 1000.';
                $failed = true;
            }
            $numbers = (is_int($ctr) || is_float($ctr)) && (is_int($converts) || is_float($converts));
            if (!$failed && is_string($name) && $numbers) {
                $out[] = ['name' => $name, 'ctr_pct' => (float) $ctr, 'converts_pct' => (float) $converts];
            }
        }

        return $failed ? null : $out;
    }

    /**
     * @param array<string, string> $errors
     * @return list<array<string, mixed>>|false
     */
    private static function platformLines(string $text, array &$errors): array|false
    {
        if ($text === '[]') {
            return [];
        }
        $lines = preg_split('/\r\n|\r|\n/', $text);
        if ($lines === false) {
            $errors['platforms'] = 'The ad platforms could not be read.';

            return false;
        }
        $out = [];
        foreach ($lines as $n => $line) {
            if (trim($line) === '') {
                continue;
            }
            $parts = array_map(static fn (?string $part): string => trim($part ?? ''), str_getcsv($line, ',', '"', ''));
            if (count($parts) < 2 || count($parts) > 3) {
                $errors['platforms'] = 'Line ' . ($n + 1)
                    . ' of the ad platforms is not "name, CTR %" or "name, CTR %, converts %".';

                return false;
            }
            $p = ['name' => $parts[0]];
            foreach (['ctr_pct' => 1, 'converts_pct' => 2] as $key => $at) {
                if (!isset($parts[$at])) {
                    continue;
                }
                if (!is_numeric($parts[$at])) {
                    $errors['platforms'] = 'Line ' . ($n + 1) . ' of the ad platforms: '
                        . $parts[$at] . ' is not a number.';

                    return false;
                }
                $p[$key] = (float) $parts[$at];
            }
            $out[] = $p;
        }

        return $out;
    }

    /** @param array<string, string> $errors */
    private static function numericText(string $raw, string $field, array &$errors): int|float|string
    {
        if ($field === 'horizon_months') {
            return preg_match('/^[0-9]{1,3}$/D', $raw) === 1 ? (int) $raw : $raw;
        }
        // A comma is read only as a thousands separator ("1,250.50"): "1,2"
        // is left as typed, to be refused naming the field.
        if (preg_match('/^([0-9]+|[0-9]{1,3}(,[0-9]{3})+)(\.[0-9]+)?$/D', $raw) === 1) {
            return (float) str_replace(',', '', $raw);
        }

        return $raw;
    }

    /**
     * The economics as the page's form shows them: each figure as text, ""
     * for one not given, platforms one a line as fromForm() reads them back.
     *
     * @param Economics $economics
     * @return array<string, string>
     */
    public static function asForm(array $economics): array
    {
        $out = [];
        foreach (self::FIELDS as $field) {
            $value = $economics[$field] ?? null;
            $out[$field] = match (true) {
                $value === null => '',
                $field === 'platforms' => $value === [] ? '[]' : implode("\n", array_map(
                    static fn (array $p): string => '"' . str_replace('"', '""', $p['name']) . '", '
                        . json_encode($p['ctr_pct'], JSON_THROW_ON_ERROR)
                        . ', ' . json_encode($p['converts_pct'], JSON_THROW_ON_ERROR),
                    $value
                )),
                is_float($value) => self::shown($value),
                default => (string) $value,
            };
        }

        return $out;
    }

    private static function shown(float $n): string
    {
        return rtrim(rtrim(number_format($n, 5, '.', ''), '0'), '.');
    }
}
