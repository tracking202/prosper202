<?php

declare(strict_types=1);

/**
 * Pure, dependency-free helpers for the installer.
 *
 * These are kept in their own file (rather than inline in install.php, which runs
 * the whole install on include) so the field rules, CSRF check and account
 * validation can be unit-tested in isolation.
 */

if (!function_exists('install_default_rules')) {
    /**
     * Single source of truth for the install field rules, shared by the server-side
     * validation and injected into the client-side JS so the two can't drift.
     *
     * @return array{username_min:int,username_max:int,password_min:int,password_max:int}
     */
    function install_default_rules(): array
    {
        return [
            'username_min' => 4,
            'username_max' => 20,
            'password_min' => 6,
            'password_max' => 35,
        ];
    }
}

if (!function_exists('install_csrf_ok')) {
    /**
     * Constant-time CSRF token comparison. An empty expected token (no token ever
     * issued for this session) never matches.
     */
    function install_csrf_ok(string $expected, string $submitted): bool
    {
        return $expected !== '' && hash_equals($expected, $submitted);
    }
}

if (!function_exists('install_validate_account')) {
    /**
     * Validate the install account form. Returns a map of field => HTML error string
     * ('' when the field is valid), matching the markup install.php renders inline.
     *
     * Mirrors the original inline checks exactly, including the empty()/isset()
     * password semantics, so extracting them changed no behavior.
     *
     * @param  array<string,mixed> $post  raw $_POST
     * @param  array{username_min:int,username_max:int,password_min:int,password_max:int} $rules
     * @return array{user_email:string,user_name:string,user_pass:string}
     */
    function install_validate_account(array $post, array $rules): array
    {
        $errors = ['user_email' => '', 'user_name' => '', 'user_pass' => ''];

        $email = (string) ($post['user_email'] ?? '');
        $name  = (string) ($post['user_name'] ?? '');

        // Prefer the shared check_email_address() in production so the email rule
        // can't drift from the rest of the app (CLAUDE.md #5); fall back to the
        // identical filter_var only when this helper is loaded in isolation (tests).
        $emailValid = function_exists('check_email_address')
            ? (bool) check_email_address($email)
            : filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
        if (!$emailValid) {
            $errors['user_email'] = '<div class="error">Please enter a valid email address</div>';
        }

        if ($name === '') {
            $errors['user_name'] = '<div class="error">You must type in your desired username</div>';
        }
        if (!ctype_alnum($name)) {
            $errors['user_name'] .= '<div class="error">Your username may only contain alphanumeric characters</div>';
        }
        if (strlen($name) < $rules['username_min'] || strlen($name) > $rules['username_max']) {
            $errors['user_name'] .= '<div class="error">Your username must be between ' . $rules['username_min'] . ' and ' . $rules['username_max'] . ' characters long</div>';
        }

        // Preserve the original isset()/empty() password semantics.
        $hasPass   = isset($post['user_pass']) && !empty($post['user_pass']);
        $hasVerify = isset($post['verify_user_pass']) && !empty($post['verify_user_pass']);

        if (!$hasPass) {
            $errors['user_pass'] = '<div class="error">You must type in your desired password</div>';
        }
        if (!$hasVerify) {
            $errors['user_pass'] .= '<div class="error">You must verify your password</div>';
        }
        if ($hasPass) {
            $len = strlen((string) $post['user_pass']);
            if ($len < $rules['password_min']) {
                $errors['user_pass'] .= '<div class="error">Your password must be at least ' . $rules['password_min'] . ' characters long</div>';
            } elseif ($len > $rules['password_max']) {
                $errors['user_pass'] .= '<div class="error">Your password must be no more than ' . $rules['password_max'] . ' characters long</div>';
            } elseif (\Prosper202\Security\PlaceholderSecret::isPassword((string) $post['user_pass'])) {
                $errors['user_pass'] .= '<div class="error">That password is one anyone would guess. Choose another.</div>';
            }
        }
        if (isset($post['user_pass'], $post['verify_user_pass']) && $post['user_pass'] != $post['verify_user_pass']) {
            $errors['user_pass'] .= '<div class="error">Your passwords did not match, please try again</div>';
        }

        return $errors;
    }
}

if (!function_exists('install_license_key_is_valid')) {
    /**
     * Whether the license service's answer for a key reads as "Key valid".
     * `api_key_validate()` returns the raw HTTP body, which is normally the
     * service's JSON ({"code":200,"msg":"Key valid",...}); this parses that one
     * answer and nothing else. Anything that is not an explicit "Key valid" —
     * an invalid-key reply, an HTML error page, curl_exec()'s false from an
     * unreachable service, malformed JSON — is not valid, so the installer
     * fails closed exactly as the fetch-a-key page did: a license it cannot
     * confirm is not a license (CLAUDE.md #11).
     */
    function install_license_key_is_valid(string|bool $body): bool
    {
        if (!is_string($body)) {
            return false;
        }
        $decoded = json_decode($body, true);
        return is_array($decoded) && ($decoded['msg'] ?? null) === 'Key valid';
    }
}

if (!function_exists('install_typed_license_key')) {
    /**
     * The licence key the installer was given, read once: the posted field,
     * trimmed as the other key forms trim it, so the value checked with the
     * licence service is the value stored. Anything but a string is no key.
     *
     * @param array<string, mixed> $post
     */
    function install_typed_license_key(array $post): string
    {
        $key = $post['user_api'] ?? '';
        return is_string($key) ? trim($key) : '';
    }
}

if (!function_exists('install_encode_response')) {
    /**
     * Encode an install AJAX payload to JSON. On a json_encode() failure (e.g. a
     * value containing malformed UTF-8) it returns an explicit error body rather
     * than an empty one (CLAUDE.md #4).
     *
     * @param  array<string,mixed> $payload
     * @return array{ok:bool,body:string}
     */
    function install_encode_response(array $payload): array
    {
        $json = json_encode($payload);
        if ($json === false) {
            return [
                'ok'   => false,
                'body' => '{"success":false,"retryable":true,"errors":{"general":"<div class=\"error\">The server hit an unexpected error encoding its response. Please try again.</div>"}}',
            ];
        }

        return ['ok' => true, 'body' => $json];
    }
}

if (!function_exists('install_read_location')) {
    /**
     * Where the installer was told Prosper202 is served: on a domain of its
     * own, or under a path of an existing site ("https://brand.com/t/").
     * A form sent without the choice is a domain of its own, as every
     * install was before there was one.
     *
     * @param array<string, mixed> $post raw $_POST
     * @param ?string $configured the base path in force (TrackingBaseUrl::configuredPath())
     * @param bool $fromEnvironment whether the server's environment sets it
     * @return array{path: ?string, domain: string, url: string, error: string}
     *         path null and domain '' for a domain of its own; error is HTML, '' when valid
     */
    function install_read_location(array $post, ?string $configured, bool $fromEnvironment): array
    {
        $refuse = static fn (string $why): array => [
            'path' => null, 'domain' => '', 'url' => '',
            'error' => '<div class="error">' . htmlspecialchars($why, ENT_QUOTES, 'UTF-8') . '</div>',
        ];
        $env = \Prosper202\Click\TrackingBaseUrl::PATH_ENV;
        $choice = $post['install_location'] ?? 'standalone';
        if ($choice === 'standalone') {
            return $fromEnvironment && $configured !== null && $configured !== '/'
                ? $refuse('This server\'s ' . $env . ' says Prosper202 is served at ' . $configured
                    . '. Choose the path option, or take ' . $env . ' out of the server\'s environment first.')
                : ['path' => null, 'domain' => '', 'url' => '', 'error' => ''];
        }
        if ($choice !== 'path') {
            return $refuse('Choose whether Prosper202 has a domain of its own or a path on an existing one.');
        }
        $url = is_string($post['install_url'] ?? null) ? trim($post['install_url']) : '';
        $parts = preg_match('#^https?://#i', $url) === 1 ? parse_url($url) : false;
        if (!is_array($parts) || !isset($parts['host']) || array_diff_key($parts, ['scheme' => 1, 'host' => 1, 'port' => 1, 'path' => 1]) !== []) {
            return $refuse('Enter the full address Prosper202 will answer at, such as https://www.example.com/t/.');
        }
        $host = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (\Prosper202\Http\RequestHost::parse($host) === null) {
            return $refuse('"' . $host . '" is not a domain name.');
        }
        try {
            $path = \Prosper202\Click\TrackingBaseUrl::parsePath($parts['path'] ?? '/');
        } catch (\InvalidArgumentException $e) {
            return $refuse($e->getMessage());
        }
        if ($path === '/') {
            return $refuse('That address has no path. Add one, such as https://' . $host . '/t/, or choose a domain of its own.');
        }
        if ($fromEnvironment && $path !== $configured) {
            return $refuse('This server\'s ' . $env . ' sets the base path to ' . ($configured ?? 'something it cannot use')
                . ', and it wins over the address entered here. Use the same path in both.');
        }
        $domain = strtolower((string) strstr($url, '://', true)) . '://' . $host;

        return ['path' => $path, 'domain' => $domain, 'url' => $domain . $path, 'error' => ''];
    }
}

if (!function_exists('install_request_base_url')) {
    /**
     * Build the absolute base URL (scheme://host + app path) for the success screen's
     * cron line and CLI connection hints. Prefers the Host header so a non-default
     * port (e.g. Docker's :8000) or vhost is preserved — SERVER_NAME drops the port,
     * and inside a container SERVER_PORT is the internal 80, not the mapped port the
     * user sees. The origin is TrackingBaseUrl::requestOrigin(): the Host header only
     * when it is a host (RequestHost), the scheme as every other self-URL takes it.
     * $server is injected so this stays testable; callers still escape the result
     * before emitting it.
     *
     * @param array<string,mixed> $server $_SERVER
     * @param string               $base   get_absolute_url() (the app path)
     */
    function install_request_base_url(array $server, string $base): string
    {
        return \Prosper202\Click\TrackingBaseUrl::requestOrigin($server) . $base;
    }
}

if (!function_exists('render_install_success')) {
    /**
     * Render the post-install success panel (#install-panel) so it can be swapped
     * into the page over AJAX or printed directly on the no-JS path. The base URL
     * and server name are injected (no globals) so the markup can be unit-tested.
     *
     * $html['user_name'] is expected pre-escaped and $base is a trusted internal URL
     * (get_absolute_url()); both are emitted as-is. $serverName and $baseUrl are
     * escaped here. $html['rest_api_key'] is expected pre-escaped (an htmlentities
     * value); $warnings are developer-authored, safe HTML strings.
     *
     * @param array<string,mixed> $html
     * @param list<string>        $warnings
     */
    function render_install_success(array $html, array $warnings, string $base, string $serverName, string $baseUrl): void
    {
        $safeServerName = htmlentities($serverName, ENT_QUOTES, 'UTF-8');
        $cron_line = '* * * * * curl -s "' . $baseUrl . '202-cronjobs/index.php" >/dev/null 2>&1';
        ?>
        <div id="install-panel">
            <section class="card p202-standalone__card"><div class="card-body">
            <h1 class="p202-standalone__title">Success! Prosper202 is installed</h1>
            <p class="p202-standalone__desc">Your account is ready. <a href="<?php echo $base; ?>202-login.php">Sign in</a> to set up your first campaign.</p>
            <div class="p202-strip mb-4">
                <div class="p202-strip__row"><span class="p202-pill p202-pill--good">Ready</span><span class="p202-strip__label">Username</span><span class="p202-strip__value"><?php echo $html['user_name']; ?></span></div>
                <div class="p202-strip__row"><span class="p202-pill">Sign in</span><span class="p202-strip__label">Login address</span><span class="p202-strip__value"><?php printf('<a href="%s202-login.php">%s202-login.php</a>', $base, $safeServerName . $base); ?></span></div>
            </div>

            <?php if ($warnings) { ?>
                <div class="alert alert-warning p202-flash" role="status"><i class="bi bi-exclamation-triangle"></i><div class="p202-flash__body">
                    <strong>You're all set — a couple of optional steps need a quick follow-up:</strong>
                    <ul class="mb-0 mt-1">
                        <?php foreach ($warnings as $w) { echo '<li>' . $w . '</li>'; } ?>
                    </ul>
                </div></div>
            <?php } ?>

            <h2 class="h6 mt-4">Keep background jobs running (cron)</h2>
            <p class="small">Reports, attribution and emails run on a schedule. If you used Docker this is already handled by the <code>cron</code> service. Otherwise, add this one line to your crontab (<code>crontab -e</code>):</p>
            <div class="p202-code mb-3">
                <pre class="p202-code__value"><?php echo htmlspecialchars($cron_line, ENT_QUOTES, 'UTF-8'); ?></pre>
                <button type="button" class="btn btn-secondary btn-sm p202-copy" data-p202-copy="<?php echo htmlspecialchars($cron_line, ENT_QUOTES, 'UTF-8'); ?>"><i class="bi bi-clipboard"></i> Copy</button>
            </div>

            <?php if (($html['rest_api_key'] ?? '') !== '') { ?>
            <h2 class="h6 mt-4">Connect the CLI / Claude onboarding (optional)</h2>
            <p class="small">Use this REST API key with the <code>p202</code> CLI or the Claude <code>/onboard-prosper202</code> skill to finish setup hands-free. <strong>Copy it now</strong> — for security it isn't shown again (you can always generate a new one under Account &rarr; REST API Keys).</p>
            <dl class="row small mb-2">
                <dt class="col-sm-3">Instance URL</dt>
                <dd class="col-sm-9"><code><?php echo htmlspecialchars(rtrim($baseUrl, '/'), ENT_QUOTES, 'UTF-8'); ?></code> &mdash; use with <code>p202 config set-url</code> (the CLI appends <code>/api/v3</code> itself)</dd>
                <dt class="col-sm-3">User ID</dt>
                <dd class="col-sm-9"><code><?php echo (int) ($html['user_id'] ?? 0); ?></code></dd>
            </dl>
            <div class="form-label">API key</div>
            <div class="p202-code mb-3">
                <pre class="p202-code__value" id="install-api-key"><?php echo $html['rest_api_key']; ?></pre>
                <button type="button" class="btn btn-secondary btn-sm p202-copy" data-p202-copy="<?php echo $html['rest_api_key']; ?>"><i class="bi bi-clipboard"></i> Copy</button>
            </div>
            <?php } ?>

            <a class="btn btn-primary w-100 mt-2" href="<?php echo $base; ?>202-login.php">Sign in</a>
            <p class="small text-secondary mt-3 mb-0">Were you expecting more steps? Sorry, that's it!</p>
            </div></section>
        </div>
        <?php
    }
}

if (!function_exists('install_send_to_claim')) {
    /** Whoever has not shown that the install is theirs is sent to do so; a posted form is told in its answer. */
    function install_send_to_claim(bool $isAjax): never
    {
        $claim = get_absolute_url() . '202-config/claim.php';
        if ($isAjax) {
            install_json([
                'success' => false,
                'retryable' => false,
                'errors' => [
                    'general' => '<div class="error">This install is waiting for its owner, and your session no longer'
                        . ' shows that is you. <a href="' . $claim . '">Claim it again</a>.</div>',
                ],
            ]);
        }
        header('Location: ' . $claim);
        exit;
    }
}
