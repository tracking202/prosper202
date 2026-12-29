<?php

declare(strict_types=1);

/**
 * Posts the Telegram card's form as the browser does, with the version it
 * showed, to p202_telegram_post(), and prints as JSON what it answered, or
 * the flash it redirected with. Only curl is replaced: Telegram's answers are
 * given, and what it was asked is printed.
 *
 * argv: <user id> <the posted fields, JSON> <Telegram's answers in turn, JSON: [[status, body], ...]>
 * env:  P202_TEST_DB_HOST/PORT/USER/PASS/NAME
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Notifications\TelegramBot;

require dirname(__DIR__, 3) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/202-config/functions-account-ui.php';
require dirname(__DIR__, 3) . '/202-config/functions-telegram-ui.php';

function get_absolute_url(): string
{
    return '/';
}

mysqli_report(MYSQLI_REPORT_OFF);
$db = new mysqli(
    (string) getenv('P202_TEST_DB_HOST'),
    (string) getenv('P202_TEST_DB_USER'),
    (string) getenv('P202_TEST_DB_PASS'),
    (string) getenv('P202_TEST_DB_NAME'),
    (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
);
$user = (int) $argv[1];
$answers = json_decode($argv[3], true, 8, JSON_THROW_ON_ERROR);
$asked = [];
$transport = static function (array $options) use (&$answers, &$asked): array {
    $asked[] = [
        basename((string) parse_url($options[CURLOPT_URL], PHP_URL_PATH)),
        json_decode((string) $options[CURLOPT_POSTFIELDS], true)['chat_id'] ?? null,
    ];
    [$status, $body] = array_shift($answers) ?? throw new RuntimeException('Telegram was asked more than expected');

    return [
        'status' => $status,
        'error' => null,
        'primary_ip' => null,
        'location' => null,
        'body' => json_encode($body),
    ];
};

session_start(['use_cookies' => false, 'cache_limiter' => '']);
preg_match(
    '/ name="([^"]+)" value="([^"]*)"/',
    p202_account_shown_field('telegram', p202_telegram_shown($db, $user)),
    $shown
);
parse_str($shown[1] . '=' . $shown[2], $version);
$_POST = json_decode($argv[2], true, 8, JSON_THROW_ON_ERROR) + $version;

$changed = 0;
$answer = null;
register_shutdown_function(static function () use (&$answer, &$changed, &$asked): void {
    echo json_encode([
        'answer' => $answer,
        'flash' => $_SESSION['p202_account_flash'] ?? null,
        'changed' => $changed,
        'asked' => $asked,
    ]);
    session_destroy();
});
$answer = p202_telegram_post($db, $user, $_POST, static function () use (&$changed): void {
    $changed++;
}, new TelegramBot(new WebhookSender(new WebhookGuard(static fn (): array => ['149.154.167.220'], ''), $transport)));
