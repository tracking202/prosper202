<?php

/**
 * my.tracking202.com for SignInPageAdIntegrationTest: a CONNECT proxy on a
 * loopback port that answers every tunnel itself, over TLS with a certificate
 * made here, so 202-login.php's own request runs and leaves the machine never.
 *
 * argv: <directory>. Writes ca.pem, then port; answers each request with the
 * file "answer" (its absence is a 502) and adds a line to "requests".
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$dir = $argv[1];
$conf = $dir . '/openssl.cnf';
file_put_contents($conf, "[req]\ndistinguished_name=dn\n[dn]\n[v3]\nsubjectAltName=DNS:my.tracking202.com\nbasicConstraints=critical,CA:TRUE\n");
$options = ['config' => $conf, 'x509_extensions' => 'v3', 'digest_alg' => 'sha256', 'private_key_bits' => 2048];
$key = openssl_pkey_new($options);
$request = openssl_csr_new(['commonName' => 'my.tracking202.com'], $key, $options);
$certificate = openssl_csr_sign($request, null, $key, 2, $options, 1);
if (!openssl_x509_export($certificate, $pem) || !openssl_pkey_export($key, $keyPem, null, $options)) {
    fwrite(STDERR, 'no certificate: ' . openssl_error_string() . "\n");
    exit(2);
}
file_put_contents($dir . '/ca.pem', $pem);
file_put_contents($dir . '/server.pem', $pem . $keyPem);

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    stream_context_create(['ssl' => ['local_cert' => $dir . '/server.pem']]));
if ($server === false) {
    fwrite(STDERR, "no port: $error\n");
    exit(2);
}
file_put_contents($dir . '/port.part', substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1));
rename($dir . '/port.part', $dir . '/port');

$head = static function ($client): string {
    $read = '';
    while (!str_ends_with($read, "\r\n\r\n") && ($line = fgets($client)) !== false) {
        $read .= $line;
    }

    return $read;
};
while (true) {
    $client = @stream_socket_accept($server, 3600);
    if ($client === false) {
        continue;
    }
    stream_set_timeout($client, 5);
    $tunnel = strtok($head($client), "\r\n");
    fwrite($client, "HTTP/1.1 200 ok\r\n\r\n");
    if (@stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER) === true) {
        file_put_contents($dir . '/requests', $tunnel . ' | ' . strtok($head($client), "\r\n") . "\n", FILE_APPEND);
        $answer = is_file($dir . '/answer') ? file_get_contents($dir . '/answer') : null;
        fwrite($client, 'HTTP/1.1 ' . ($answer === null ? '502 bad' : '200 ok') . "\r\nContent-Length: " . strlen((string) $answer)
            . "\r\nConnection: close\r\n\r\n" . $answer);
    }
    fclose($client);
}
