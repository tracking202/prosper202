<?php

declare(strict_types=1);

namespace Tests\Install;

use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the installer's pure helpers: field rules, CSRF token check,
 * account validation, JSON encoding, base-URL building, and success rendering.
 *
 * @covers ::install_default_rules
 * @covers ::install_csrf_ok
 * @covers ::install_validate_account
 * @covers ::install_encode_response
 * @covers ::install_request_base_url
 * @covers ::render_install_success
 * @covers ::install_license_key_is_valid
 */
final class InstallHelpersTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../202-config/functions-install-helpers.php';
    }

    /** @return array{username_min:int,username_max:int,password_min:int,password_max:int} */
    private function rules(): array
    {
        return install_default_rules();
    }

    /** A fully valid submission, overridable per field. */
    private function validPost(array $overrides = []): array
    {
        return array_merge([
            'user_email'       => 'owner@example.com',
            'user_name'        => 'admin1',
            'user_pass'        => 'secret9',
            'verify_user_pass' => 'secret9',
        ], $overrides);
    }

    public function testDefaultRulesAreStable(): void
    {
        $this->assertSame(
            ['username_min' => 4, 'username_max' => 20, 'password_min' => 6, 'password_max' => 35],
            install_default_rules()
        );
    }

    public function testCsrfRejectsEmptyExpectedToken(): void
    {
        $this->assertFalse(install_csrf_ok('', ''));
        $this->assertFalse(install_csrf_ok('', 'anything'));
    }

    public function testCsrfRejectsMismatchAndEmptySubmission(): void
    {
        $this->assertFalse(install_csrf_ok('expected-token', 'wrong-token'));
        $this->assertFalse(install_csrf_ok('expected-token', ''));
    }

    public function testCsrfAcceptsExactMatch(): void
    {
        $this->assertTrue(install_csrf_ok('a-real-token', 'a-real-token'));
    }

    public function testValidSubmissionHasNoErrors(): void
    {
        $errors = install_validate_account($this->validPost(), $this->rules());

        $this->assertSame(
            ['user_email' => '', 'user_name' => '', 'user_pass' => ''],
            $errors
        );
    }

    public function testInvalidEmailIsRejected(): void
    {
        $errors = install_validate_account($this->validPost(['user_email' => 'not-an-email']), $this->rules());

        $this->assertStringContainsString('valid email address', $errors['user_email']);
        $this->assertSame('', $errors['user_name']);
        $this->assertSame('', $errors['user_pass']);
    }

    public function testMissingEmailKeyIsRejectedWithoutWarning(): void
    {
        $post = $this->validPost();
        unset($post['user_email']);

        $errors = install_validate_account($post, $this->rules());

        $this->assertStringContainsString('valid email address', $errors['user_email']);
    }

    public function testEmptyUsernameIsRejected(): void
    {
        $errors = install_validate_account($this->validPost(['user_name' => '']), $this->rules());

        $this->assertStringContainsString('type in your desired username', $errors['user_name']);
    }

    public function testNonAlphanumericUsernameIsRejected(): void
    {
        $errors = install_validate_account($this->validPost(['user_name' => 'bad name!']), $this->rules());

        $this->assertStringContainsString('alphanumeric', $errors['user_name']);
    }

    public function testTooShortUsernameIsRejected(): void
    {
        $errors = install_validate_account($this->validPost(['user_name' => 'ab']), $this->rules());

        $this->assertStringContainsString('between 4 and 20', $errors['user_name']);
    }

    public function testTooLongUsernameIsRejected(): void
    {
        $errors = install_validate_account($this->validPost(['user_name' => str_repeat('a', 21)]), $this->rules());

        $this->assertStringContainsString('between 4 and 20', $errors['user_name']);
    }

    public function testMissingPasswordIsRejected(): void
    {
        $post = $this->validPost();
        unset($post['user_pass'], $post['verify_user_pass']);

        $errors = install_validate_account($post, $this->rules());

        $this->assertStringContainsString('type in your desired password', $errors['user_pass']);
        $this->assertStringContainsString('verify your password', $errors['user_pass']);
    }

    public function testTooShortPasswordIsRejected(): void
    {
        $errors = install_validate_account(
            $this->validPost(['user_pass' => 'ab1', 'verify_user_pass' => 'ab1']),
            $this->rules()
        );

        $this->assertStringContainsString('at least 6 characters', $errors['user_pass']);
    }

    public function testTooLongPasswordIsRejected(): void
    {
        $long = str_repeat('x', 36);
        $errors = install_validate_account(
            $this->validPost(['user_pass' => $long, 'verify_user_pass' => $long]),
            $this->rules()
        );

        $this->assertStringContainsString('no more than 35 characters', $errors['user_pass']);
    }

    public function testMismatchedPasswordsAreRejected(): void
    {
        $errors = install_validate_account(
            $this->validPost(['user_pass' => 'secret9', 'verify_user_pass' => 'secret8']),
            $this->rules()
        );

        $this->assertStringContainsString('did not match', $errors['user_pass']);
    }

    public function testRuleBoundsAreHonored(): void
    {
        // With a relaxed min, a 2-char username that fails the default passes here.
        $relaxed = ['username_min' => 2, 'username_max' => 20, 'password_min' => 6, 'password_max' => 35];

        $errors = install_validate_account($this->validPost(['user_name' => 'ab']), $relaxed);

        $this->assertSame('', $errors['user_name']);
    }

    public function testEncodeResponseRoundTripsValidPayload(): void
    {
        $payload = ['success' => true, 'warnings' => ['a'], 'errors' => ['general' => '<div>x</div>']];

        $encoded = install_encode_response($payload);

        $this->assertTrue($encoded['ok']);
        $this->assertSame($payload, json_decode($encoded['body'], true));
    }

    public function testEncodeResponseFallsBackOnUnencodablePayload(): void
    {
        // Malformed UTF-8 makes json_encode() return false.
        $encoded = install_encode_response(['errors' => ['general' => "\xB1\x31"]]);

        $this->assertFalse($encoded['ok']);
        $decoded = json_decode($encoded['body'], true);
        $this->assertIsArray($decoded);
        $this->assertFalse($decoded['success']);
        $this->assertTrue($decoded['retryable']);
        $this->assertStringContainsString('unexpected error', $decoded['errors']['general']);
    }

    /** Capture the success panel HTML. */
    private function renderSuccess(array $html, array $warnings, string $base, string $serverName, string $baseUrl = 'https://host.test/'): string
    {
        ob_start();
        render_install_success($html, $warnings, $base, $serverName, $baseUrl);
        return (string) ob_get_clean();
    }

    public function testRequestBaseUrlPrefersHostHeaderAndScheme(): void
    {
        $this->assertSame(
            'https://host.test:8000/',
            install_request_base_url(['HTTPS' => 'on', 'HTTP_HOST' => 'host.test:8000', 'SERVER_NAME' => 'host.test'], '/')
        );
        $this->assertSame(
            'http://fallback.test/p/',
            install_request_base_url(['SERVER_NAME' => 'fallback.test'], '/p/')
        );
        $this->assertSame(
            'http://localhost/',
            install_request_base_url([], '/')
        );
    }

    public function testSuccessPanelRendersCronLine(): void
    {
        $out = $this->renderSuccess(['user_name' => 'admin1'], [], 'https://host.test/', 'host.test', 'https://host.test:8000/');

        $this->assertStringContainsString('Keep background jobs running', $out);
        $this->assertStringContainsString('https://host.test:8000/202-cronjobs/index.php', $out);
    }

    public function testSuccessPanelShowsApiKeyOnlyWhenPresent(): void
    {
        $without = $this->renderSuccess(['user_name' => 'admin1'], [], 'https://host.test/', 'host.test');
        $this->assertStringNotContainsString('Connect the CLI', $without);

        $with = $this->renderSuccess(
            ['user_name' => 'admin1', 'rest_api_key' => 'deadbeef', 'user_id' => 7],
            [],
            'https://host.test/',
            'host.test'
        );
        $this->assertStringContainsString('Connect the CLI', $with);
        $this->assertStringContainsString('deadbeef', $with);
        $this->assertStringContainsString('<code>7</code>', $with);
    }

    public function testSuccessPanelRendersAccountAndLoginLink(): void
    {
        $out = $this->renderSuccess(['user_name' => 'admin1'], [], 'https://host.test/', 'host.test');

        $this->assertStringContainsString('Success!', $out);
        $this->assertStringContainsString('admin1', $out);
        $this->assertStringContainsString('https://host.test/202-login.php', $out);
        // No warnings block when there are no warnings.
        $this->assertStringNotContainsString('need a quick follow-up', $out);
    }

    public function testSuccessPanelRendersWarnings(): void
    {
        $out = $this->renderSuccess(
            ['user_name' => 'admin1'],
            ['Cron setup did not complete.'],
            'https://host.test/',
            'host.test'
        );

        $this->assertStringContainsString('need a quick follow-up', $out);
        $this->assertStringContainsString('Cron setup did not complete.', $out);
    }

    public function testSuccessPanelEscapesServerName(): void
    {
        $out = $this->renderSuccess(
            ['user_name' => 'admin1'],
            [],
            'https://host.test/',
            '"><img src=x onerror=alert(1)>'
        );

        // The injected markup must be escaped, never reflected raw.
        $this->assertStringNotContainsString('<img src=x', $out);
        $this->assertStringContainsString('&lt;img', $out);
    }

    public function testLicenseKeyValidAcceptsOnlyKeyValid(): void
    {
        $this->assertTrue(install_license_key_is_valid('{"code":200,"msg":"Key valid","paid":true}'));
    }

    /**
     * Everything that is not an explicit "Key valid" is not valid, so the
     * installer fails closed: an invalid-key reply, an HTML error page, an
     * empty body (an unreachable service), malformed JSON, a JSON non-object,
     * and a near-miss message all return false.
     */
    public function testLicenseKeyValidFailsClosed(): void
    {
        $this->assertFalse(install_license_key_is_valid('{"code":404,"msg":"Key not found"}'));
        $this->assertFalse(install_license_key_is_valid('<!DOCTYPE html><html>Set up</html>'));
        $this->assertFalse(install_license_key_is_valid(''));
        $this->assertFalse(install_license_key_is_valid(false));
        $this->assertFalse(install_license_key_is_valid(true));
        $this->assertFalse(install_license_key_is_valid('{"msg":'));
        $this->assertFalse(install_license_key_is_valid('"Key valid"'));
        $this->assertFalse(install_license_key_is_valid('null'));
        $this->assertFalse(install_license_key_is_valid('{"msg":"key valid"}'));
    }

    /** The installer checks and stores one value: the posted key, trimmed. */
    public function testTheLicenceKeyIsReadOnceAndTrimmed(): void
    {
        self::assertSame('ABC123', install_typed_license_key(['user_api' => "  ABC123\n"]));
        self::assertSame('', install_typed_license_key([]));
        self::assertSame('', install_typed_license_key(['user_api' => ['ABC123']]));
        $page = (string) file_get_contents(__DIR__ . '/../../202-config/install.php');
        self::assertSame(1, substr_count($page, '$typed_license_key = install_typed_license_key($_POST);'));
        self::assertSame(1, substr_count($page, 'api_key_validate($typed_license_key, $typed_licence)'));
        self::assertSame(1, substr_count($page, '$user_api           = $typed_license_key;'));
        // Besides the helper, the posted key is only shown back in the form.
        self::assertSame(4, substr_count($page, "\$_POST['user_api']"));
        self::assertSame(2, substr_count($page, "htmlentities((string) \$_POST['user_api'], ENT_QUOTES, 'UTF-8')"));
    }

    public function testAnInstallOnADomainOfItsOwnIsWhatAFormWithoutTheChoiceMeans(): void
    {
        $none = ['path' => null, 'domain' => '', 'url' => '', 'error' => ''];
        self::assertSame($none, install_read_location([], null, false));
        self::assertSame($none, install_read_location(['install_location' => 'standalone', 'install_url' => 'left over'], '/t/', false));
        self::assertSame($none, install_read_location(['install_location' => 'standalone'], '/', true));
        self::assertStringContainsString('P202_BASE_PATH', install_read_location(['install_location' => 'standalone'], '/t/', true)['error']);
    }

    public function testAPathOfAnExistingSite(): void
    {
        $read = static fn (string $url, ?string $configured = null, bool $env = false): array
            => install_read_location(['install_location' => 'path', 'install_url' => $url], $configured, $env);
        foreach (['https://www.example.com/t/', ' https://WWW.example.com/t ', 'HTTPS://www.example.com/t'] as $url) {
            $location = $read($url);
            self::assertSame(['/t/', ''], [$location['path'], $location['error']], $url);
            self::assertSame('https://www.example.com', strtolower($location['domain']));
        }
        self::assertSame('http://localhost:8080/go/t/', $read('http://localhost:8080/go/t')['url']);
        self::assertSame('/t/', $read('https://www.example.com/t/', '/t/', true)['path'], 'the path the environment sets');
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function refusedLocations(): iterable
    {
        foreach (
            ['', 'www.example.com/t/', 'ftp://www.example.com/t/', 'https://u:p@www.example.com/t/', 'https://www.example.com/t/?x=1',
            'https://www.example.com/t/#x', 'https:///t/', ['https://www.example.com/t/']] as $i => $url
        ) {
            yield "not an address $i" => [$url, 'Enter the full address'];
        }
        yield 'no path' => ['https://www.example.com/', 'has no path'];
        yield 'the install\'s own directory' => ['https://www.example.com/tracking202/', 'directory of its own'];
        yield 'no base path' => ['https://www.example.com/a b/', 'must be a path'];
        yield 'markup' => ['https://www.example.com/<script>/', 'must be a path'];
        yield 'another path than the environment\'s' => ['https://www.example.com/x/', 'sets the base path to /t/'];
    }

    /** @dataProvider refusedLocations */
    public function testALocationThatCannotBeUsedIsRefused(mixed $url, string $why): void
    {
        $answer = install_read_location(['install_location' => 'path', 'install_url' => $url], '/t/', true);
        self::assertStringContainsString($why, $answer['error']);
        self::assertStringNotContainsString('<script', $answer['error']);
        self::assertSame([null, '', ''], [$answer['path'], $answer['domain'], $answer['url']]);
    }

    public function testAnUnknownChoiceIsRefused(): void
    {
        self::assertStringContainsString('Choose whether', install_read_location(['install_location' => ['path']], null, false)['error']);
    }
}
