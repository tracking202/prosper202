<?php

declare(strict_types=1);

namespace Prosper202\HostSurvey;

use Prosper202\Http\FixedHostRoute;

/**
 * Posts the hosting survey's message to Tracking202 (HOST_SURVEY_API_URL,
 * defined in connect.php with an environment override). The request carries
 * the message and nothing of the install: no cookie, key or referrer, and a
 * user agent that is the same on every install and version. Its transport is
 * MessagingClient's (transportOptions()): https, or http to loopback only.
 */
final class HostSurveyClient
{
    public const DEFAULT_URL = 'https://my.tracking202.com/api/v3/host-survey';

    /** @return bool Whether the receiver says it counted the message; every other answer is logged */
    public static function send(string $message, ?string $url = null): bool
    {
        require_once dirname(__DIR__) . '/Messaging/MessagingClient.class.php';
        $url ??= defined('HOST_SURVEY_API_URL') ? (string) constant('HOST_SURVEY_API_URL') : self::DEFAULT_URL;
        $url = trim($url);
        $transport = \MessagingClient::transportOptions($url);
        $ch = curl_init();
        if ($transport === null || $ch === false) {
            error_log('Hosting survey: not sent: '
                . ($ch === false ? 'curl could not start' : 'HOST_SURVEY_API_URL is not an https URL'));

            return false;
        }
        // The transport options on the left: in `+` the left side wins (CLAUDE.md #24).
        $response = FixedHostRoute::exec($ch, $transport + [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $message,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_USERAGENT => 'Prosper202',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json'],
        ], 64 * 1024);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        $answer = is_string($response) ? json_decode($response, true) : null;
        if ($status === 200 && is_array($answer) && ($answer['ok'] ?? null) === true) {
            return true;
        }
        error_log('Hosting survey: not counted: ' . ($error !== '' ? $error : "HTTP $status without ok: true"));

        return false;
    }
}
