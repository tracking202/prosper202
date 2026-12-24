<?php

declare(strict_types=1);

namespace Prosper202\Setup\TrackingCheck;

use Prosper202\Click\ClickRecord;
use Prosper202\Conversion\PostbackAuth\PostbackReference;
use Prosper202\Conversion\SentAmount;
use Prosper202\Conversion\UnfilledPlaceholder;

/**
 * A postback or pixel URL as an operator pasted it into a network, read so a
 * tracking check can call this install's own endpoint the way the network
 * would. The URL is never requested as given: its host is only compared and
 * named, and the request is made from the parameters the endpoints match,
 * value and authenticate a conversion by. The rest is named, not sent.
 */
final class TestUrl
{
    public const MAX_LENGTH = 2000;
    public const POSTBACK = 'gpb';
    /** The endpoints Setup › Postback / Pixel hands out. */
    public const ENDPOINTS = ['gpb', 'gpx', 'upx'];
    /** The names an order number is read from, in the order static-endpoint-helpers.php reads them. */
    public const TRANSACTION_NAMES = ['txid', 'transaction_id', 'transactionid', 'order_id', 'orderid', 'oid', 't202txid'];
    private const TOKEN = 'p202_token';

    /**
     * @param array<string, string> $values the URL's parameters, decoded
     * @param list<string> $clickIdNames
     * @param string $directory the path above tracking202/static/, with its slashes
     */
    private function __construct(
        public readonly string $endpoint,
        public readonly string $host,
        private readonly array $values,
        private readonly array $clickIdNames,
        private readonly string $directory,
        private readonly string $base,
    ) {
    }

    /**
     * The URL in $text (a URL, or a pixel tag's src), or why it cannot be tested.
     *
     * @param list<string> $clickIdNames the parameters the account lists as carrying an ad click id (ClickIdParameters)
     * @param string $base what the URLs Setup hands this account start with (TrackingBaseUrl); '' compares no address
     */
    public static function parse(string $text, array $clickIdNames = [], string $base = ''): self|string
    {
        $text = trim($text);
        if (strlen($text) > self::MAX_LENGTH) {
            return 'The URL is longer than ' . self::MAX_LENGTH . ' characters.';
        }
        if (str_starts_with($text, '<')) {
            if (str_contains($text, 'vars202') || preg_match('/\ssrc\s*=\s*(["\'])(.*?)\1/is', $text, $m) !== 1) {
                return 'Paste the URL itself, or the image or iframe tag: a script tag has no single URL to test.';
            }
            $text = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        // Read by hand: a macro such as #s2# would end the query as a fragment.
        if (preg_match('~\Ahttps?://([A-Za-z0-9.\-]+(?::[0-9]{1,5})?|\[[0-9A-Fa-f:.]+\](?::[0-9]{1,5})?)(/[^?#\s]*)(?:\?(.*))?\z~is', $text, $m) !== 1) {
            return 'Paste the whole URL, from http:// or https:// on.';
        }
        if (preg_match('~/tracking202/static/([a-z0-9_]+)\.php\z~', $m[2], $file) !== 1 || !in_array($file[1], self::ENDPOINTS, true)) {
            return 'This is not a postback or pixel URL from Setup › Postback / Pixel: those end in'
                . ' /tracking202/static/gpb.php, gpx.php or upx.php.';
        }
        $values = [];
        foreach (explode('&', $m[3] ?? '') as $pair) {
            [$name, $value] = explode('=', $pair, 2) + [1 => ''];
            $name = urldecode($name);
            $value = urldecode($value);
            if (!mb_check_encoding($name, 'UTF-8') || !mb_check_encoding($value, 'UTF-8')) {
                return 'The URL holds an encoded character that is not UTF-8 text. Copy the URL again.';
            }
            if (str_starts_with($name, 'amp;')) {
                return 'The URL has &amp; between its parameters, as a web page\'s code does. Write & there, in your network too.';
            }
            if (strtolower($name) === PostbackReference::PARAMETER) {
                $name = PostbackReference::PARAMETER; // as the endpoints read it
            }
            if ($name !== '') {
                $values[$name] = $value;
            }
        }
        if (isset($values['p202_sig'])) {
            return 'This URL carries a signature, which is made for each request. Paste the URL without p202_sig.';
        }
        $reference = PostbackReference::fromRequest($m[3] ?? '');
        if ($reference->problem !== null) {
            return $reference->problem;
        }

        $directory = substr($m[2], 0, -strlen('tracking202/static/' . $file[1] . '.php'));

        return new self($file[1], self::plainHost($m[1]), $values, $clickIdNames, self::plainPath($directory), $base);
    }

    /** The saved postback the URL names, whose own setting its requests are held to, or null. */
    public function savedPostback(): ?string
    {
        return $this->values[PostbackReference::PARAMETER] ?? null;
    }

    /** Why no conversion the network sends could name its click, or null. */
    public function problem(): ?string
    {
        [$host, $directory] = $this->setupAddress();
        if ($host === $this->host && $directory !== $this->directory) {
            $file = 'tracking202/static/' . $this->endpoint . '.php';

            return 'The URL\'s path is ' . $this->directory . $file . ', and on ' . $host . ' this install is at ' . $directory . $file
                . '. Copy the URL again from Setup › Postback / Pixel.';
        }
        if ($this->endpoint === self::POSTBACK && strtolower(trim($this->values['status'] ?? '')) === 'reversed') {
            return 'status=reversed takes a sale back instead of recording one. Test the URL that reports a sale.';
        }
        [$name, $problem] = $this->subid();
        if ($problem !== null) {
            return $problem;
        }
        if ($name !== null || $this->endpoint !== self::POSTBACK || $this->adClickIdName() !== null) {
            return null;
        }

        return $this->ownTokenProblem()
            ?? 'The URL gives no SubID, so your network cannot say which click converted. Put its SubID macro after subid=, such as subid={aff_sub}.';
    }

    /**
     * Why the endpoints refuse the URL's amount, or take the campaign's payout
     * instead of it, as SentAmount reads it; null when they read it or the URL
     * sends none.
     */
    public function amountProblem(): ?string
    {
        $pasted = trim($this->values['amount'] ?? '');
        $sent = self::fill($pasted, TrackingCheck::AMOUNT);
        $read = SentAmount::of($sent);
        if ($sent === '' || $read->value !== null) {
            return null;
        }

        return ($read->refusal === null ? 'The conversion was recorded, but not its amount: ' : '') . 'amount=' . $pasted
            . ($sent === $pasted ? '' : ' arrives as ' . $sent . ', which')
            . (self::isOwnToken($pasted) ? ' is Prosper202\'s own token, which your network does not fill,' : ' is not a plain number,')
            . ($read->refusal === null ? ' so each conversion is worth its campaign\'s payout.' : ' so each conversion is refused.')
            . ' After amount=, put your network\'s payout macro alone, or a number such as 25.00.';
    }

    /**
     * What the test click's own link carries: the ad click id the URL sends back, when that is what names the click.
     *
     * @return array<string, string>
     */
    public function clickQuery(string $testId): array
    {
        $kind = $this->adClickIdKind();

        return $kind === null ? [] : [$kind => $testId];
    }

    /**
     * What a network would send for click $clickId, and what the ledger should then hold.
     *
     * @param string $testId the test's own transaction id, and the ad click id clickQuery() put on the click
     * @return array{query: array<string, string>, cookie_header: ?string, amount: ?string, transaction_id: ?string}
     */
    public function request(int $clickId, string $testId): array
    {
        $query = [];
        [$subid] = $this->subid();
        if ($subid !== null) {
            $query[$subid] = (string) $clickId;
        }
        $amount = trim($this->values['amount'] ?? '');
        if ($amount !== '') {
            $query['amount'] = $amount = self::fill($amount, TrackingCheck::AMOUNT);
        }
        [$name, $transactionId] = $this->transaction();
        if ($name !== null) {
            $query[$name] = $transactionId = self::isFixed($transactionId) ? $transactionId : $testId;
        }
        $kind = $this->adClickIdKind();
        if ($kind !== null) {
            $query[$kind] = self::fill(trim($this->values[(string) $this->adClickIdName()]), $testId);
        }
        foreach ([PostbackReference::PARAMETER, self::TOKEN] as $credential) {
            if (isset($this->values[$credential])) {
                $query[$credential] = $this->values[$credential];
            }
        }

        return [
            'query' => $query,
            // The cookie the click left in the visitor's browser, where the pixel would be loaded.
            'cookie_header' => $subid === null && $this->endpoint !== self::POSTBACK ? 'tracking202subid=' . $clickId : null,
            'amount' => $amount === '' ? null : $amount,
            'transaction_id' => $name === null ? null : $transactionId,
        ];
    }

    /** @return list<string> the URL's parameters the test leaves out */
    public function notSent(): array
    {
        $sent = $this->request(1, 'x')['query'];

        return array_values(array_filter(
            array_map(strval(...), array_keys($this->values)),
            fn (string $name): bool => !isset($sent[$name]) && trim($this->values[$name]) !== ''
        ));
    }

    /** @return list<string> what works, and may still not be what was meant */
    public function notes(): array
    {
        $notes = [];
        [$host, $directory] = $this->setupAddress();
        if ($host !== null && $host !== $this->host) {
            $notes[] = 'This URL goes to ' . $this->host . rtrim($this->directory, '/') . ', and the one in Setup › Postback / Pixel goes to '
                . $host . rtrim($directory, '/') . '. The test did not open ' . $this->host . ': check that it points to this install.';
        }
        [$subid, $problem] = $this->subid();
        $adClickId = $this->adClickIdName();
        if ($subid === null && $problem === null && $this->endpoint !== self::POSTBACK) {
            $notes[] = $this->ownTokenProblem();
            $notes[] = 'The pixel names no SubID, so it relies on the cookie from the click. ' . ($adClickId === null
                ? 'Browsers that block it lose the conversion: add your network\'s SubID macro after subid= if it has one.'
                : 'Where a browser blocks it, the ad click id in ' . $adClickId . ' has to name the click, which was not tested.');
        } elseif ($subid === null && $problem === null && $adClickId !== null) {
            $notes[] = 'The URL gives no SubID, so a conversion is matched by the ad click id in ' . $adClickId
                . ', and one whose click had none is lost. Add your network\'s SubID macro after subid= if it has one.';
            if ($this->adClickIdKind() !== $adClickId) {
                $notes[] = $adClickId . ' is one of the parameters your settings list for an ad click id. The test sent its id as '
                    . $this->adClickIdKind() . ' instead.';
            }
        }
        $amount = trim($this->values['amount'] ?? '');
        if ($amount === '') {
            $notes[] = 'The URL sends no amount, so each conversion is worth its campaign\'s payout.';
        } elseif (SentAmount::of($amount)->value !== null) {
            $notes[] = 'Every conversion will be worth ' . $amount . '. To record what each sale paid, put your network\'s payout macro after amount=.';
        }
        [$name, $transactionId] = $this->transaction();
        if ($name === null) {
            $notes[] = 'The URL sends no transaction id, so a click converts once, however many sales follow. Add your network\'s macro as txid= to record each one.';
        } elseif (self::isFixed($transactionId)) {
            $notes[] = $name . '=' . $transactionId . (self::isOwnToken($transactionId) ? ' is Prosper202\'s own token, which your network does not fill, so it' : '')
                . ' is the same for every sale, so a click converts once. Put your network\'s transaction id macro there.';
        }
        $guessed = array_filter(
            [$subid, $amount === '' ? null : 'amount', $name, $this->adClickIdKind() === null ? null : $adClickId],
            fn (?string $parameter): bool => $parameter !== null && self::isGuess(trim($this->values[$parameter]))
        );
        if ($guessed !== []) {
            $notes[] = 'The test took ' . implode(' and ', array_map(fn (string $parameter): string => $parameter . '=' . trim($this->values[$parameter]), $guessed))
                . ' for your network\'s macro and filled it in. If your network sends it as written, the real conversion will differ from this one.';
        }
        if ($this->notSent() !== []) {
            $notes[] = 'Not tested: ' . implode(', ', $this->notSent()) . '.';
        }

        return array_values(array_filter($notes, is_string(...)));
    }

    /**
     * The parameter that names the click, as the endpoints pick it, or why the
     * one they pick names none. Both null when the URL gives no SubID: it is
     * absent, empty, or Prosper202's own token, which arrives unfilled.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function subid(): array
    {
        $problem = null;
        foreach (['subid', 'sid'] as $name) {
            $value = trim($this->values[$name] ?? '');
            if ($value === '' || self::isOwnToken($value)) {
                continue;
            }
            if (preg_match('/\A[0-9]+\z/', $value) === 1) {
                return [null, $name . '=' . $value . ' is a fixed number, so every conversion would go to that click. Put your network\'s SubID macro there.'];
            }
            $arrives = self::fill($value, '123');
            if ($arrives === '123') {
                return [$name, null];
            }
            $problem ??= $name . '=' . $value . ($arrives === $value ? '' : ' would arrive as ' . $arrives . ', which')
                . ' names no click. Put your network\'s SubID macro alone after ' . $name . '=.';
            if ($this->endpoint !== self::POSTBACK) {
                break; // a pixel refuses the first SubID it cannot read; a postback goes on to sid
            }
        }

        return [null, $problem];
    }

    /** @return array{0: ?string, 1: string} the host and directory of the URLs Setup hands out; no host when they are not known */
    private function setupAddress(): array
    {
        if (preg_match('~\Ahttps?://([^/]+)(/.*)?\z~is', $this->base, $m) !== 1) {
            return [null, ''];
        }

        return [self::plainHost($m[1]), self::plainPath($m[2] ?? '/')];
    }

    private static function plainHost(string $host): string
    {
        return (string) preg_replace('/:(?:80|443)\z/', '', strtolower($host));
    }

    /** Web servers read // as /. */
    private static function plainPath(string $path): string
    {
        return (string) preg_replace('~/{2,}~', '/', $path);
    }

    private function ownTokenProblem(): ?string
    {
        foreach (['subid', 'sid'] as $name) {
            $value = trim($this->values[$name] ?? '');
            if (self::isOwnToken($value)) {
                return $value . ' is Prosper202\'s own token, which your network does not fill. Put the network\'s SubID macro after ' . $name . '=.';
            }
        }

        return null;
    }

    /** The parameter an ad click id comes back in, which the endpoints ask when the URL gives no SubID. */
    private function adClickIdName(): ?string
    {
        foreach ([...array_keys(ClickRecord::AD_CLICK_IDS), ...$this->clickIdNames] as $name) {
            $value = trim($this->values[$name] ?? '');
            if ($value !== '' && !self::isOwnToken($value) && !self::isFixed($value)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * The kind of ad click id the test uses, or null when a SubID or the cookie
     * names the click. The account's own parameter names are read among its own
     * clicks only, and the test click is the test account's, so those go as the first kind.
     */
    private function adClickIdKind(): ?string
    {
        $name = $this->adClickIdName();
        if ($name === null || $this->endpoint !== self::POSTBACK || $this->subid() !== [null, null]) {
            return null;
        }

        return isset(ClickRecord::AD_CLICK_IDS[$name]) ? $name : array_key_first(ClickRecord::AD_CLICK_IDS);
    }

    /** @return array{0: ?string, 1: string} */
    private function transaction(): array
    {
        foreach (self::TRANSACTION_NAMES as $name) {
            $value = trim($this->values[$name] ?? '');
            if ($value !== '') {
                return [$name, $value];
            }
        }

        return [null, ''];
    }

    private static function isOwnToken(string $value): bool
    {
        return preg_match('/\A\[\[.*\]\]\z/s', $value) === 1;
    }

    /**
     * $value as it arrives once the network has put $with where its macro is.
     * Text around a macro stays, and so does a value that cannot be one: its
     * first letter or digit is a digit ($25, 1,50, 25USD) and nothing encloses
     * it, or is Prosper202's own token, which no network fills. Anything else
     * may be a macro (xxC1xx has no delimiters).
     */
    private static function fill(string $value, string $with): string
    {
        if (self::isOwnToken($value)) {
            return $value;
        }
        $filled = UnfilledPlaceholder::fill($value, $with);
        if ($filled !== $value) {
            // {{{payout}}} is one macro, not a macro in braces.
            return trim($filled, '{}[]<>#%') === $with ? $with : $filled;
        }
        $enclosed = preg_match('/\A(?:\{.+\}|\[.+\]|<.+>|#.+#|%.+%)\z/s', $value) === 1;

        return $enclosed || preg_match('/\A[^A-Za-z0-9]*[A-Za-z]/', $value) === 1 ? $with : $value;
    }

    private static function isFixed(string $value): bool
    {
        return self::fill($value, '') === $value;
    }

    /** Whether fill() took $value for a macro without knowing it for one; ${payout} may be a $ before {payout}. */
    private static function isGuess(string $value): bool
    {
        return !self::isFixed($value) && (UnfilledPlaceholder::fill($value, '') === $value || str_starts_with($value, '${'));
    }
}
