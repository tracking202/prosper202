<?php

declare(strict_types=1);

namespace Prosper202\PaymentNotification\JVZoo;

use Prosper202\Click\ClickRef;
use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\Database\Connection;
use Prosper202\PaymentNotification\AccountSecrets;
use Prosper202\PaymentNotification\ClickField;
use Prosper202\PaymentNotification\InboundRequest;
use Prosper202\PaymentNotification\NotesHowItReadTheRequest;
use Prosper202\PaymentNotification\Notification;
use Prosper202\PaymentNotification\NotificationKind;
use Prosper202\PaymentNotification\OutcomeKind;
use Prosper202\PaymentNotification\ProviderAdapter;
use Prosper202\PaymentNotification\Refusal;
use Prosper202\PaymentNotification\Verification;

/**
 * JVZoo's JVZIPN (v1), as support.jvzoo.com documents it: a form post signed
 * with the receiving JVZoo account's JVZIPN secret key (JVZooSignature),
 * sent to an affiliate's Affiliate IPN or a product's JVZIPN URL. The URL
 * says which (JVZooRole), and that decides the field naming the click. The
 * URL 1.9.56 showed names none: it is read as the role the verifying
 * account chose for it (JVZooRole::ROLELESS_COLUMN), the affiliate's unless
 * it chose the vendor's. One there that names no affiliate at all (no
 * caffitid and no ctransaffiliate) is the vendor's whatever was chosen:
 * JVZoo sends a sale to its vendor and its affiliate, and it has no affiliate.
 *
 * `ctransaction` decides what is done: SALE and BILL (a rebill, under its
 * own receipt) are recorded at `ctransamount`, the amount paid to the party
 * receiving the notification, and every money event is dated by
 * `ctranstime`; RFND, CGBK and INSF (an eCheck chargeback)
 * reverse the whole sale `ctransreceipt` names, since JVZoo refunds a
 * payment whole and sends the refund under the sale's receipt.
 * CANCEL-REBILL and UNCANCEL-REBILL move no money. JVZoo lists tests among
 * the reasons it posts and names no test type; JVZIPN follows ClickBank's
 * INS, whose test is `TEST`, so that is read as one. Any other type is
 * refused by name.
 *
 * The signature joins the values in name order, each followed by "|", with
 * no names, so it names one notification only when the field boundaries
 * cannot move: a notification is taken only with exactly the fields JVZIPN
 * v1 documents, every one of them present (an empty value is still a
 * field), and no value holding a "|". Then the signed string splits back
 * into one value per field (CLAUDE.md #17). Anything else is refused as
 * malformed, naming the field, before a value is read.
 *
 * JVZIPN v2 is not taken: its cverify covers five fields, neither the
 * amount nor the tid, so anyone holding one notification could change both.
 */
final class JVZooAdapter implements ProviderAdapter, NotesHowItReadTheRequest
{
    /** Every field JVZIPN v1 posts, each required (cupsellreceipt has a value for an upsell). */
    public const FIELDS = [
        'caffitid', 'ccustcc', 'ccustemail', 'ccustname', 'ccuststate', 'cproditem', 'cprodtitle', 'cprodtype',
        'ctransaction', 'ctransaffiliate', 'ctransamount', 'ctranspaymentmethod', 'ctransreceipt', 'ctranstime',
        'ctransvendor', 'cupsellreceipt', 'cvendthru', 'cverify',
    ];

    /** decimal(11,5): at most six whole digits and five decimals, with the point JVZoo writes (47.00). */
    private const AMOUNT = '/^\d{1,6}\.\d{1,5}$/D';

    /** A JVZoo payment id (5CA16795AA047184W; a rebill's ends -B002). */
    private const RECEIPT = '/^[A-Za-z0-9][A-Za-z0-9-]{0,63}$/D';

    /** The vendor's pass-through variable on the buy link. */
    public const VENDOR_VARIABLE = 'subid';

    /**
     * At 1.9.56's URL read as the affiliate's, a notification that names an
     * affiliate and no caffitid: refused so JVZoo retries and says why.
     */
    public const ROLELESS_NO_AFFILIATE = 'This notification has no caffitid, so it is not an affiliate\'s, and this URL'
        . ' (the one Prosper202 1.9.56 showed, with no ?role=) reads your notifications as an affiliate\'s.'
        . ' Nothing was recorded. If you sell your own product on JVZoo, choose "vendor" for the 1.9.56 URL on'
        . ' Account > API integrations > JVZoo, or paste the URL ending ?role=vendor from there into your'
        . ' product\'s JVZIPN URL.';

    /** Added to the answer of a notification at 1.9.56's URL read as the vendor's because it names no affiliate. */
    public const ROLELESS_READ_AS_VENDOR = ' This URL (the one Prosper202 1.9.56 showed, with no ?role=) read it as a'
        . ' vendor\'s, since it names no affiliate. A sale an affiliate referred is read there as you chose on'
        . ' Account > API integrations > JVZoo: choose "vendor" there, or paste the URL ending ?role=vendor into'
        . ' your product\'s JVZIPN URL.';

    /** The inbound log field saying how a verified request at 1.9.56's URL was read (READ_*). */
    public const ROLELESS_LOG_FIELD = '_no_role_read_as';
    public const READ_AFFILIATE = 'affiliate';
    public const READ_VENDOR = 'vendor';
    /** Read as the vendor's because it names no affiliate, whatever the account chose. */
    public const READ_VENDOR_NO_AFFILIATE = 'vendor_no_affiliate';
    public const READ_CONFLICT = 'conflict';

    /** Accounts sharing the key that verified a notification at 1.9.56's URL read it as different roles. */
    public const ROLELESS_CONFLICT = 'This notification verifies with the JVZIPN secret key of more than one account,'
        . ' and they read the 1.9.56 URL (no ?role=) differently, one as an affiliate\'s and one as a vendor\'s.'
        . ' Nothing was recorded. Choose the same for the 1.9.56 URL on Account > API integrations > JVZoo in each'
        . ' account, or paste the URL ending ?role=affiliate or ?role=vendor into JVZoo instead.';

    /** Set by verify() at 1.9.56's URL when the verifying accounts' choices differ; parse() refuses. */
    private bool $rolelessConflict = false;

    /** How verify() read a request at 1.9.56's URL (READ_*), or null before it verified one. */
    private ?string $rolelessRead = null;

    /**
     * @param array<int, JVZooRole> $rolelessRoles account id => how it reads 1.9.56's URL; storedSecrets() fills
     *     it from JVZooRole::ROLELESS_COLUMN, and an account not in it reads it as the affiliate's
     */
    public function __construct(
        private ?JVZooRole $role,
        private readonly bool $roleless = false,
        private array $rolelessRoles = [],
    ) {
    }

    /** The adapter for a request's ?role: none (absent or empty) is 1.9.56's URL, read as each account chose. */
    public static function forQuery(mixed $role): self
    {
        return $role === null || $role === ''
            ? new self(JVZooRole::AFFILIATE, true)
            : new self(JVZooRole::fromQuery($role));
    }

    public function name(): string
    {
        return 'JVZoo';
    }

    public function source(): ConversionSource
    {
        return ConversionSource::JVZOO;
    }

    public function signatureField(): string
    {
        return 'cverify';
    }

    public function clickField(): ClickField
    {
        if ($this->role === null) {
            throw new \LogicException('a JVZoo URL with an unknown role has no click field; parse() refuses it');
        }

        return $this->role->clickField();
    }

    public function storedSecrets(Connection $conn): array
    {
        $secrets = [];
        foreach (AccountSecrets::stored($conn, JVZooKey::COLUMN) as $accountId => $column) {
            $key = JVZooKey::stored($column);
            if ($key !== null) {
                $secrets[$accountId] = [$key];
            } elseif (JVZooKey::unreadable($column)) {
                error_log(sprintf(
                    'JVZoo notification: account %d\'s stored JVZIPN secret key is not a key; it verifies nothing',
                    $accountId
                ));
            }
        }
        if ($this->roleless) {
            foreach (AccountSecrets::stored($conn, JVZooRole::ROLELESS_COLUMN) as $accountId => $value) {
                $this->rolelessRoles[$accountId] = JVZooRole::fromQuery($value) ?? JVZooRole::AFFILIATE;
            }
        }

        return $secrets;
    }

    public function verify(InboundRequest $request, array $secrets): ?Verification
    {
        $fields = $request->fields;
        if ($fields === []) {
            if (stripos($request->contentType, 'json') !== false) {
                throw Refusal::of(
                    OutcomeKind::UNSUPPORTED_BODY,
                    'This URL takes JVZoo\'s JVZIPN, a signed form post; a JSON body is not one.'
                );
            }
            throw Refusal::of(
                OutcomeKind::MALFORMED,
                'The notification has no form fields: JVZoo posts JVZIPN as application/x-www-form-urlencoded.'
            );
        }
        if (!array_key_exists('ctransaction', $fields) && array_key_exists('transaction_type', $fields)) {
            throw Refusal::of(
                OutcomeKind::UNSUPPORTED_BODY,
                'This is a JVZIPN v2 notification. Its cverify covers five fields and neither the amount nor the'
                . ' tid, so it cannot update conversions; paste this URL into the JVZIPN v1 URL instead.'
            );
        }
        $cverify = $fields['cverify'] ?? null;
        if (!is_string($cverify) || $cverify === '') {
            throw Refusal::of(
                OutcomeKind::UNVERIFIED,
                'The notification carries no cverify, so it cannot be verified; nothing was recorded.'
            );
        }
        $message = JVZooSignature::message($fields);
        if ($message === null) {
            throw self::malformed(
                'A field arrived as a list or as text that is not UTF-8; JVZoo signs UTF-8 values, so the'
                . ' notification cannot be verified.'
            );
        }

        $verified = [];
        foreach ($secrets as $accountId => $keys) {
            foreach (array_values($keys) as $index => $key) {
                if (hash_equals(JVZooSignature::sign($message, $key), $cverify)) {
                    $verified[$accountId] = $index;
                    break;
                }
            }
        }

        if ($verified === []) {
            return null;
        }
        if ($this->roleless && self::namesNoAffiliate($fields)) {
            $this->rolelessConflict = false;
            $this->role = JVZooRole::VENDOR;
            $this->rolelessRead = self::READ_VENDOR_NO_AFFILIATE;
        } elseif ($this->roleless) {
            // At 1.9.56's URL the verifying accounts' setting picks the role.
            $roles = array_unique(array_map(
                fn (int $id): string => ($this->rolelessRoles[$id] ?? JVZooRole::AFFILIATE)->value,
                array_keys($verified)
            ));
            $this->rolelessConflict = count($roles) > 1;
            $this->role = $this->rolelessConflict ? JVZooRole::AFFILIATE : JVZooRole::from($roles[array_key_first($roles)]);
            $this->rolelessRead = $this->rolelessConflict ? self::READ_CONFLICT : $this->role->value;
        }

        return new Verification($verified);
    }

    public function readingNote(): string
    {
        return $this->rolelessRead === self::READ_VENDOR_NO_AFFILIATE ? self::ROLELESS_READ_AS_VENDOR : '';
    }

    public function logFields(): array
    {
        return $this->rolelessRead === null ? [] : [self::ROLELESS_LOG_FIELD => $this->rolelessRead];
    }

    /**
     * A verified notification that names no affiliate: no tid from an
     * affiliate link, and no affiliate on the sale (JVZoo's id for one, which
     * starts at 1). JVZoo sends it only to the vendor.
     *
     * @param array<array-key, mixed> $fields
     */
    private static function namesNoAffiliate(array $fields): bool
    {
        return ($fields['caffitid'] ?? '') === '' && in_array($fields['ctransaffiliate'] ?? '', ['', '0'], true);
    }

    public function parse(InboundRequest $request): Notification
    {
        $fields = $request->fields;
        if ($this->role === null) {
            throw self::malformed(
                'This URL\'s role is neither affiliate nor vendor. Paste the URL Account > API integrations > JVZoo'
                . ' gives: the one ending'
                . ' ?role=affiliate into your Affiliate IPN, the one ending ?role=vendor into your product\'s JVZIPN'
                . ' URL.'
            );
        }
        $unknown = array_diff(array_map('strval', array_keys($fields)), self::FIELDS);
        if ($unknown !== []) {
            sort($unknown, SORT_STRING);
            throw self::malformed(
                'The notification carries ' . (count($unknown) === 1 ? 'a field' : 'fields') . ' JVZIPN v1 does not'
                . ' post (' . implode(', ', array_map(self::shown(...), array_slice($unknown, 0, 5)))
                . '); nothing was recorded.'
            );
        }

        self::refuseMovableBoundaries($fields);

        $type = self::text($fields, 'ctransaction');
        if ($type === null) {
            throw self::malformed('The notification carries no ctransaction.');
        }
        $kind = match ($type) {
            'SALE' => NotificationKind::SALE,
            'BILL' => NotificationKind::REBILL,
            'RFND' => NotificationKind::REFUND,
            'CGBK', 'INSF' => NotificationKind::CHARGEBACK,
            'CANCEL-REBILL', 'UNCANCEL-REBILL' => NotificationKind::IGNORED,
            'TEST' => NotificationKind::TEST,
            default => null,
        };
        if ($kind === null) {
            throw self::malformed(
                'ctransaction is "' . self::shown($type) . '", which JVZIPN does not send: SALE, BILL, RFND, CGBK,'
                . ' INSF, CANCEL-REBILL or UNCANCEL-REBILL.'
            );
        }
        if ($kind === NotificationKind::TEST || $kind === NotificationKind::IGNORED) {
            return new Notification($kind, $type);
        }
        if ($this->rolelessConflict) {
            throw self::malformed(self::ROLELESS_CONFLICT);
        }
        if ($this->roleless && $this->role === JVZooRole::AFFILIATE && self::text($fields, 'caffitid') === null) {
            throw self::malformed(self::ROLELESS_NO_AFFILIATE);
        }

        $receipt = self::text($fields, 'ctransreceipt');
        if ($receipt === null) {
            throw self::malformed('The ' . $type . ' notification carries no ctransreceipt.');
        }
        if (preg_match(self::RECEIPT, $receipt) !== 1) {
            throw self::malformed(
                'ctransreceipt is "' . self::shown($receipt) . '", which is not a JVZoo payment id (letters, digits'
                . ' and "-", at most 64).'
            );
        }
        // When it happened, which dates the row: a time that cannot be read is
        // refused, never replaced by the time it arrived (CLAUDE.md #4).
        $time = self::text($fields, 'ctranstime');
        if ($time !== null && (preg_match('/^[1-9]\d{0,9}$/D', $time) !== 1 || (int) $time > Notification::LAST_TIME)) {
            throw self::malformed(
                'ctranstime is "' . self::shown($time) . '"; JVZoo sends it as a Unix time (seconds since 1970,'
                . ' such as 1613419768).'
            );
        }
        $occurredAt = $time !== null ? (int) $time : null;
        if ($kind->records()) {
            $amount = self::amount($fields);

            return new Notification(
                $kind,
                $type,
                $receipt,
                null,
                $amount,
                null,
                $this->clickId($fields, $type, $receipt),
                $occurredAt
            );
        }

        // A refund or chargeback takes back the whole payment its receipt names.
        return new Notification(
            $kind,
            $type,
            $receipt,
            $receipt,
            null,
            null,
            $this->clickId($fields, $type, $receipt),
            $occurredAt
        );
    }

    /**
     * The fields the cverify covers (all but cverify) must each be present
     * and hold no "|", or the values could be moved between names under the
     * same signature. A list is left to text(), which refuses it by name.
     *
     * @param array<array-key, mixed> $fields
     */
    private static function refuseMovableBoundaries(array $fields): void
    {
        $signed = array_values(array_diff(self::FIELDS, ['cverify']));
        $missing = array_values(array_filter(
            $signed,
            static fn (string $name): bool => !array_key_exists($name, $fields)
        ));
        if ($missing !== []) {
            throw self::malformed(
                'The notification carries no ' . implode(', ', $missing) . '. JVZIPN v1 posts every one of its'
                . ' fields, and its cverify covers their values without their names, so a notification missing one'
                . ' could be another\'s values moved between fields; nothing was recorded.'
            );
        }
        foreach ($signed as $name) {
            $value = $fields[$name];
            if (is_string($value) && str_contains($value, '|')) {
                throw self::malformed(
                    $name . ' is "' . self::shown($value) . '", which holds a "|". The cverify joins the values with'
                    . ' "|" and without their names, so a value holding one could be two fields\' values; nothing'
                    . ' was recorded.'
                );
            }
        }
    }

    /**
     * The click this role's field names, or null when it is empty, which the
     * processor answers as no_click (200) in this role's names
     * (JVZooRole::clickField()).
     *
     * @param array<array-key, mixed> $fields
     */
    private function clickId(array $fields, string $type, string $receipt): ?ClickRef
    {
        if ($this->role === JVZooRole::AFFILIATE) {
            $tid = self::text($fields, 'caffitid');
            if ($tid === null) {
                return null;
            }
            $clickId = ClickRef::parse($tid);
            if ($clickId !== null) {
                return $clickId;
            }
            // The tid is the affiliate's to use for any tracker: one that is
            // not a click id names no click here, and the answer shows it.
            throw Refusal::of(
                OutcomeKind::NO_CLICK,
                'Verified. The ' . $type . ' of receipt ' . $receipt . ' carries tid "' . self::shown($tid) . '",'
                . ' which is not a Prosper202 click id, so nothing was recorded. A tracker fills ?tid=[[subid]] on'
                . ' the affiliate link with the click id.'
            );
        }

        $subids = self::vendorSubids(self::text($fields, 'cvendthru') ?? '');
        if ($subids === []) {
            return null;
        }
        if (count($subids) > 1) {
            throw self::malformed('cvendthru carries subid more than once, with different values.');
        }
        $clickId = ClickRef::parse($subids[0]);
        if ($clickId === null) {
            throw self::malformed(
                'cvendthru carries subid "' . self::shown($subids[0]) . '", which is not a click id. The buy link'
                . ' carries subid=[[subid]], which a Prosper202 tracker fills with the click id; open the buy link'
                . ' through the tracker.'
            );
        }

        return $clickId;
    }

    /**
     * The distinct values of `subid` among the buy link's variables, which
     * JVZoo hands back in cvendthru as a query string ("subid=42&x=y").
     *
     * @return list<string>
     */
    public static function vendorSubids(string $cvendthru): array
    {
        $values = [];
        foreach (explode('&', ltrim($cvendthru, '?')) as $pair) {
            $parts = explode('=', $pair, 2);
            if (count($parts) === 2 && urldecode($parts[0]) === self::VENDOR_VARIABLE) {
                $values[] = urldecode($parts[1]);
            }
        }

        return array_values(array_unique($values));
    }

    /**
     * A field's value, or null when it is absent or empty. A list where one
     * value belongs is refused.
     *
     * @param array<array-key, mixed> $fields
     */
    private static function text(array $fields, string $name): ?string
    {
        if (!array_key_exists($name, $fields)) {
            return null;
        }
        $value = $fields[$name];
        if (!is_string($value)) {
            throw self::malformed($name . ' arrived as a list; JVZoo sends it as one value.');
        }

        return $value === '' ? null : $value;
    }

    /**
     * ctransamount as an exact decimal string. JVZoo's field table calls it
     * pennies (1000 = $10.00) and its sample and its notifications state
     * dollars (10.00, 0.10), so one without a decimal point is not read either
     * way.
     *
     * @param array<array-key, mixed> $fields
     */
    private static function amount(array $fields): string
    {
        $raw = self::text($fields, 'ctransamount');
        if ($raw === null) {
            throw self::malformed('The sale carries no ctransamount.');
        }
        if (preg_match('/^\d+$/D', $raw) === 1) {
            throw self::malformed(
                'ctransamount is "' . self::shown($raw) . '", a whole number. JVZoo\'s documentation calls the'
                . ' field pennies (1000 = $10.00) while its notifications state dollars (10.00), so it is not read'
                . ' either way; nothing was recorded.'
            );
        }
        if (preg_match(self::AMOUNT, $raw) !== 1) {
            throw self::malformed(
                'ctransamount is "' . self::shown($raw) . '"; an amount is an exact decimal such as 47.00, not'
                . ' negative, at most 999999.99999.'
            );
        }

        return $raw;
    }

    /** A value of the request as an answer or the log may show it. */
    private static function shown(string $value): string
    {
        return substr((string) preg_replace('/[^\x20-\x7E]/', '?', $value), 0, 64);
    }

    private static function malformed(string $message): Refusal
    {
        return Refusal::of(OutcomeKind::MALFORMED, $message);
    }
}
