<?php

namespace Prosper202\Whmcs;

/** The Partner Platform's API, as one of its partners. */
final class Client
{
    private const MAX_BYTES = 262144;

    private $origin;
    private $credential;

    /**
     * @throws Refused when the server's settings in WHMCS cannot be used
     */
    public function __construct(string $hostname, bool $secure, string $port, string $credential)
    {
        $hostname = strtolower(trim($hostname));
        if (!preg_match('/\A(?=.{1,253}\z)[a-z0-9]([a-z0-9.-]*[a-z0-9])?\z/', $hostname)) {
            throw new Refused(
                'The Prosper202 server in WHMCS needs a hostname: the address of the partner API, without https://.'
            );
        }
        if (!$secure && !in_array($hostname, ['127.0.0.1', 'localhost'], true)) {
            throw new Refused(
                'Tick "Secure" for the Prosper202 server in WHMCS: '
                    . 'the partner credential is not sent without encryption.'
            );
        }
        if (!preg_match('/\Ap202p_[\x21-\x7e]+\z/', $credential)) {
            throw new Refused(
                'The password of the Prosper202 server in WHMCS must be the partner credential. It starts with p202p_.'
            );
        }
        if ($port !== '' && !preg_match('/\A[1-9][0-9]{0,4}\z/', $port)) {
            throw new Refused('The port of the Prosper202 server in WHMCS must be a number.');
        }
        $this->origin = ($secure ? 'https://' : 'http://') . $hostname . ($port === '' ? '' : ':' . $port);
        $this->credential = $credential;
    }

    /** The credential's own id, which is not a secret. */
    public function credentialId(): string
    {
        return explode('_', $this->credential)[1];
    }

    public function get(string $path): array
    {
        return $this->call('GET', $path, null, null);
    }

    /** @param string $key The Idempotency-Key: the same call again does nothing twice */
    public function post(string $path, array $body, string $key): array
    {
        return $this->call(
            'POST',
            $path,
            json_encode((object) $body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $key
        );
    }

    /**
     * @throws Refused when the API answered no, with its words
     * @throws Unanswered when nobody knows whether it was done
     */
    private function call(string $method, string $path, ?string $body, ?string $key): array
    {
        $headers = ['Accept: application/json', 'Authorization: Bearer ' . $this->credential];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $headers[] = 'Idempotency-Key: ' . $key;
        }
        $answer = '';
        $curl = curl_init($this->origin . $path);
        if ($curl === false) {
            throw new Unanswered('PHP could not prepare the request to Prosper202.');
        }
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_WRITEFUNCTION => static function ($curl, $part) use (&$answer) {
                $answer .= $part;

                return strlen($answer) > self::MAX_BYTES ? 0 : strlen($part);
            },
        ] + ($body === null ? [] : [CURLOPT_POSTFIELDS => $body]);
        foreach ($options as $option => $value) {
            if (!curl_setopt($curl, $option, $value)) {
                throw new Unanswered('PHP could not prepare the request to Prosper202.');
            }
        }
        $done = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        $data = json_decode($answer, true);
        // Whoever has the owner's link owns the install, and a new credential is in no list of secrets yet.
        $hidden = (substr($path, -11) === '/owner-link' && $method === 'GET') || $path === '/v1/credential/rotate';
        $logged = $hidden ? "$status (not shown)" : "$status $answer";
        Whmcs::logCall("$method $path", (string) $body, $done === false ? $error : $logged, [$this->credential]);
        if ($done === false) {
            throw new Unanswered("Prosper202 could not be reached: $error");
        }
        if ($status >= 200 && $status < 300 && is_array($data)) {
            return $data;
        }
        $said = is_array($data) && isset($data['error']) && is_array($data['error']) ? $data['error'] : [];
        $worded = is_string($said['message'] ?? null) && is_string($said['code'] ?? null);
        if ($status >= 400 && $status < 500 && $status !== 429 && $worded) {
            throw new Refused('Prosper202 answered: ' . $said['message'] . '.', $said['code']);
        }
        throw new Unanswered("Prosper202 did not give a usable answer (HTTP $status).");
    }
}
