<?php

declare(strict_types=1);

namespace Prosper202\Alerts;

use Prosper202\Click\TrackingBaseUrl;
use Prosper202\Click\TrackingDomain;
use Prosper202\Database\Connection;
use Prosper202\Ltv\MysqlWebhookRepository;
use Prosper202\Notifications\SlackWebhook;
use Prosper202\Notifications\TelegramBot;
use Prosper202\Security\UnreadableSecret;
use Prosper202\User\PasswordResetLink;

/**
 * Sends an alert on the account's own channels: its Slack incoming webhook
 * (SlackWebhook, guarded), its Telegram chat (TelegramBot), its email address (PHP's mail(), as the password
 * reset sends), and its webhooks subscribed to the alert's event (queued;
 * the cron's dispatcher signs and sends them; one held for a dead webhook
 * has reached no one, so it is no delivery). Each channel is read from the
 * alert's account, never another's.
 */
final class AlertNotifier
{
    public const SLACK = 'slack';
    public const TELEGRAM = 'telegram';
    public const EMAIL = 'email';
    public const WEBHOOK = 'webhook';
    /** The channels as a sentence names them. */
    public const CHANNEL_NAMES = [
        self::SLACK => 'Slack',
        self::TELEGRAM => 'Telegram',
        self::EMAIL => 'Email',
        self::WEBHOOK => 'Webhooks',
    ];

    /** Where the alerts are turned off, as every message names it. */
    public const SETTINGS_PLACE = 'Account › Personal settings › Money-loss alerts';
    public const SETTINGS_PAGE = '202-account/account.php#money-loss-alerts';

    /** @var callable(string, string, string, string): bool */
    private $mailer;

    /**
     * @param ?callable(string, string, string, string): bool $mailer to, subject, body, headers; mail() when null
     * @param ?string $settingsUrl the settings card's address (settingsUrl()); null names the place without a link
     */
    public function __construct(
        private readonly Connection $conn,
        private readonly SlackWebhook $slack = new SlackWebhook(),
        ?callable $mailer = null,
        private readonly ?string $settingsUrl = null,
        private readonly TelegramBot $telegram = new TelegramBot(),
    ) {
        $this->mailer = $mailer ?? static fn (string $to, string $subject, string $body, string $headers): bool
            => mail($to, $subject, $body, $headers);
    }

    /**
     * The settings card's address on this install, or null when it is not
     * known. The host is the install's stored address (user 1's tracking
     * domain, as the password reset links it), never the request's: the
     * message goes to someone else. The path and, for a domain stored
     * without one, the scheme are the request's when the run was started
     * through the web server, and otherwise what a web request last found
     * (rememberWebAddress()): a command-line run has no document root, and a
     * guessed path would link a subdirectory install to nothing.
     *
     * @param array<string, mixed> $server normally $_SERVER
     */
    public static function settingsUrl(Connection $conn, array $server, string $installRoot): ?string
    {
        $base = self::installUrl($conn, $server, $installRoot);

        return $base === null ? null : $base . self::SETTINGS_PAGE;
    }

    /**
     * The install's address for a message to someone else, by settingsUrl()'s rule; null when it is not known.
     *
     * @param array<string, mixed> $server normally $_SERVER
     */
    public static function installUrl(Connection $conn, array $server, string $installRoot): ?string
    {
        $row = $conn->fetchOne(
            $conn->prepareRead('SELECT user_tracking_domain FROM 202_users_pref WHERE user_id = 1 LIMIT 1')
        );
        $stored = (string) ($row['user_tracking_domain'] ?? '');
        if (TrackingDomain::normalize($stored) === '') {
            return null;
        }
        if (self::webAddress($server, $installRoot) === null) {
            $server = self::rememberedServer((new MysqlAlertStore($conn))->installAddress(), $installRoot);
            if ($server === null) {
                return null;
            }
        }

        return PasswordResetLink::base($stored, $server, $installRoot);
    }

    /**
     * Keeps where this web request found the install served, for the runs
     * that cannot tell (settingsUrl()). Home and the settings card call it:
     * a signed-in browser's request, not a cron fetch, which may reach the
     * server on another scheme. Nothing is written from a command-line run,
     * or when what is kept is already this.
     *
     * @param array<string, mixed> $server normally $_SERVER
     */
    public static function rememberWebAddress(Connection $conn, array $server, string $installRoot, int $now): void
    {
        $address = self::webAddress($server, $installRoot);
        $store = new MysqlAlertStore($conn);
        if ($address !== null && $store->installAddress() !== $address) {
            $store->saveInstallAddress($address['https'], $address['path'], $now);
        }
    }

    /**
     * The install's path under this request's document root and the
     * request's scheme; null when the request has no document root holding
     * the install (a command-line run).
     *
     * @param array<string, mixed> $server
     * @return ?array{https: bool, path: string}
     */
    private static function webAddress(array $server, string $installRoot): ?array
    {
        $docRoot = is_scalar($server['DOCUMENT_ROOT'] ?? null) ? realpath((string) $server['DOCUMENT_ROOT']) : false;
        $root = realpath($installRoot);
        if ($docRoot === false || $root === false || !str_starts_with($root . '/', rtrim($docRoot, '/') . '/')) {
            return null;
        }
        require_once dirname(__DIR__) . '/request-https.php';

        return [
            'https' => p202_request_is_https($server),
            'path' => TrackingBaseUrl::installPath($server, $installRoot),
        ];
    }

    /**
     * The server values that give a remembered address back: the document
     * root the install sits under at that path, and the scheme. Null when
     * nothing is remembered or the install no longer sits at that path.
     *
     * @param ?array{https: bool, path: string} $address
     * @return ?array<string, string>
     */
    private static function rememberedServer(?array $address, string $installRoot): ?array
    {
        $root = realpath($installRoot);
        if ($address === null || $root === false) {
            return null;
        }
        // A configured base path says itself where the install is, whatever its directory is called.
        $under = TrackingBaseUrl::configuredPath() !== null ? '' : rtrim($address['path'], '/');
        if ($under !== '' && !str_ends_with($root, $under)) {
            return null;
        }

        return [
            'DOCUMENT_ROOT' => $under === '' ? $root : substr($root, 0, -strlen($under)),
            'HTTPS' => $address['https'] ? 'on' : 'off',
        ];
    }

    /** The install's address, when the settings card's is known. */
    private function baseUrl(): ?string
    {
        return $this->settingsUrl !== null && str_ends_with($this->settingsUrl, self::SETTINGS_PAGE)
            ? substr($this->settingsUrl, 0, -strlen(self::SETTINGS_PAGE))
            : null;
    }

    /** The address of the page that shows the alert's problem, or null when the install's is not known. */
    public function pageUrl(Alert $alert): ?string
    {
        $base = $this->baseUrl();

        return $base === null ? null : $base . $alert->kind->page($alert->campaignId);
    }

    /**
     * The settings card's test: an alert about nothing, sent the way a real
     * one is, to the channels the settings turn on. Its webhook event goes
     * to the webhooks subscribed to any alert.
     */
    public static function testAlert(int $userId, int $now): Alert
    {
        return new Alert(
            AlertKind::Test,
            $userId,
            0,
            'your alerts reach you',
            $now,
            'This is a test of your Prosper202 money-loss alerts, sent from ' . self::SETTINGS_PLACE
            . '. Nothing is wrong: an alert about one of your campaigns arrives the way this did.',
            ['test' => 1]
        );
    }

    /** The line every message ends with: how to turn the alerts off. */
    public function optOutLine(): string
    {
        return 'To turn these alerts off: ' . self::SETTINGS_PLACE
            . ($this->settingsUrl !== null ? ' (' . $this->settingsUrl . ')' : '') . '.';
    }

    /**
     * Where the account's alerts go: its email, Slack webhook and tracking
     * domain (which names the sender), '' for each it has not set, and
     * whether it has a Telegram bot.
     *
     * @return array{email: string, slack: string, telegram: bool, domain: string}
     */
    public function contact(int $userId): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT u.user_email, p.user_slack_incoming_webhook, p.user_tracking_domain'
            . ' FROM 202_users u LEFT JOIN 202_users_pref p ON p.user_id = u.user_id WHERE u.user_id = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'i', [$userId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            throw new \UnexpectedValueException("Account $userId has no user row");
        }
        $email = str_replace(["\r", "\n"], '', trim((string) ($row['user_email'] ?? '')));

        return [
            'email' => filter_var($email, FILTER_VALIDATE_EMAIL) === false ? '' : $email,
            'slack' => trim((string) ($row['user_slack_incoming_webhook'] ?? '')),
            'telegram' => TelegramBot::isSetFor($this->conn, $userId),
            'domain' => (string) preg_replace(
                '/:[0-9]+$/D',
                '',
                TrackingDomain::normalize((string) ($row['user_tracking_domain'] ?? ''))
            ),
        ];
    }

    /**
     * Sends the alert on every channel the settings turn on: the channels
     * that took it, why each that was tried did not, and why each was not
     * tried (the account has no Slack webhook, Telegram bot, email address, or
     * webhook subscribed to the event).
     *
     * @param array{email: string, slack: string, telegram: bool, domain: string} $contact
     * @return array{taken: list<string>, failed: array<string, string>, skipped: array<string, string>}
     */
    public function deliver(Alert $alert, AlertSettings $settings, array $contact): array
    {
        $result = ['taken' => [], 'failed' => [], 'skipped' => []];
        if ($settings->notifySlack) {
            if ($contact['slack'] === '') {
                $result['skipped'][self::SLACK] = 'no Slack webhook is set';
            } else {
                try {
                    $why = $this->slack->post($contact['slack'], $this->slackBody($alert, $contact['domain']));
                } catch (\Throwable $e) {
                    $why = 'it could not be sent: ' . $e->getMessage();
                }
                self::outcome($result, self::SLACK, $why);
            }
        }
        if ($settings->notifyTelegram) {
            if (!$contact['telegram']) {
                $result['skipped'][self::TELEGRAM] = 'no Telegram bot is set';
            } else {
                self::outcome($result, self::TELEGRAM, $this->toTelegram($alert, $contact['domain']));
            }
        }
        if ($settings->notifyEmail) {
            if ($contact['email'] === '') {
                $result['skipped'][self::EMAIL] = 'the account has no valid email address';
            } else {
                self::outcome($result, self::EMAIL, $this->email($alert, $contact));
            }
        }
        if ($settings->notifyWebhook) {
            try {
                // A test reaches the webhooks the alerts themselves would.
                $subscribedTo = $alert->kind === AlertKind::Test
                    ? array_map(static fn (AlertKind $kind): string => $kind->value, AlertKind::DETECTED)
                    : [$alert->kind->value];
                $have = (new MysqlWebhookRepository($this->conn))->enqueueFor(
                    $alert->userId,
                    $alert->kind->value,
                    $subscribedTo,
                    $alert->payload() + ['url' => $this->pageUrl($alert)],
                    null,
                    MysqlAlertStore::incidentId($alert) . ':' . $alert->incidentKey
                );
                if ($have['active'] > 0) {
                    $result['taken'][] = self::WEBHOOK;
                } elseif ($have['held'] > 0) {
                    $result['failed'][self::WEBHOOK] = 'every webhook that takes '
                        . ($alert->kind === AlertKind::Test ? 'the alerts' : $alert->kind->value)
                        . ' is dead or switched off, so it is held and not sent; revive one (p202 ltv webhooks revive)';
                } else {
                    $result['skipped'][self::WEBHOOK] = $alert->kind === AlertKind::Test
                        ? 'no webhook subscribes to the alerts'
                        : 'no webhook subscribes to ' . $alert->kind->value;
                }
            } catch (\Throwable $e) {
                $result['failed'][self::WEBHOOK] = 'it could not be queued: ' . $e->getMessage();
            }
        }

        return $result;
    }

    /** @param array{taken: list<string>, failed: array<string, string>, skipped: array<string, string>} $result */
    private static function outcome(array &$result, string $channel, ?string $why): void
    {
        if ($why === null) {
            $result['taken'][] = $channel;
        } else {
            $result['failed'][$channel] = $why;
        }
    }

    /** Null when Telegram took it, else why not. */
    private function toTelegram(Alert $alert, string $domain): ?string
    {
        try {
            $bot = TelegramBot::ofAccount($this->conn, $alert->userId);
        } catch (UnreadableSecret $e) {
            error_log('Telegram: ' . $e->getMessage());

            return 'the saved bot cannot be read on this server, so save it again';
        } catch (\Throwable $e) {
            return 'the saved bot could not be read: ' . $e->getMessage();
        }
        if ($bot === null) {
            return 'no Telegram bot is set';
        }
        $result = $this->telegram->deliver($bot, $this->telegramText($alert, $domain));

        return $result->isDelivered() ? null : $result->reason;
    }

    public function telegramText(Alert $alert, string $domain): string
    {
        $escape = SlackWebhook::escape(...);
        $page = $this->pageUrl($alert);

        return TelegramBot::text(
            '<b>' . $escape($alert->kind->title()) . '</b>: ' . $escape($alert->message) . "\n"
            . ($page === null ? '' : TelegramBot::link($page, $alert->kind->pageLabel()) . "\n")
            . ($this->settingsUrl === null ? $escape($this->optOutLine())
                : 'To turn these alerts off: ' . TelegramBot::link($this->settingsUrl, self::SETTINGS_PLACE) . '.'),
            $domain
        );
    }

    /** The Slack body: a form field holding the JSON message. */
    public function slackBody(Alert $alert, string $domain): string
    {
        $escape = SlackWebhook::escape(...);
        $optOut = $this->settingsUrl !== null
            ? 'To turn these alerts off: <' . $escape($this->settingsUrl) . '|' . self::SETTINGS_PLACE . '>.'
            : $escape($this->optOutLine());
        $page = $this->pageUrl($alert);
        $link = $page === null ? '' : '<' . $escape($page) . '|' . $escape($alert->kind->pageLabel()) . ">\n";

        return SlackWebhook::body([
            'text' => '*' . $alert->kind->title() . '*: ' . $escape($alert->message) . "\n" . $link . $optOut,
            'username' => $domain !== '' ? $domain : 'Prosper202',
        ]);
    }

    /** @param array{email: string, slack: string, telegram: bool, domain: string} $contact */
    private function email(Alert $alert, array $contact): ?string
    {
        $subject = str_replace(
            ["\r", "\n"],
            ' ',
            '[Prosper202] ' . $alert->kind->title() . ': ' . $alert->campaignName
        );
        $page = $this->pageUrl($alert);
        $body = $alert->message . "\n\n"
            . ($page === null ? '' : $alert->kind->pageLabel() . ': ' . $page . "\n\n")
            . 'Money-loss alerts are on for your Prosper202 account. ' . $this->optOutLine() . "\n";

        return $this->mail($contact['email'], $subject, $body, $contact['domain']);
    }

    /** Sends one plain-text email from the account's domain (contact()): null when mail() took it, else why not. */
    public function mail(string $to, string $subject, string $body, string $domain): ?string
    {
        $headers = 'MIME-Version: 1.0' . "\r\n"
            . 'Content-Type: text/plain; charset=UTF-8' . "\r\n"
            . 'Content-Transfer-Encoding: 8bit';
        if ($domain !== '' && preg_match('/\A[A-Za-z0-9.-]+\z/', $domain) === 1) {
            $headers .= "\r\n" . 'From: Prosper202 <prosper202@' . $domain . '>';
        }

        try {
            $encoded = mb_encode_mimeheader($subject, 'UTF-8', 'Q', "\r\n");
            $sent = ($this->mailer)($to, $encoded, $body, $headers);
        } catch (\Throwable $e) {
            return 'mail() failed: ' . $e->getMessage();
        }

        return $sent ? null : 'mail() did not accept it (is this server set up to send email?)';
    }
}
