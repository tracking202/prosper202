<?php

namespace Prosper202\Whmcs;

/** Replaces the partner credential of each Prosper202 server before it ends. For the cron job. */
final class Credentials
{
    /**
     * @param bool $say Whether what went wrong is logged: the cron job runs every few minutes, and once a day is enough
     */
    public static function renew(bool $say): void
    {
        foreach (Whmcs::servers() as $id) {
            try {
                self::renewOne($id);
            } catch (\Throwable $e) {
                if ($say) {
                    Whmcs::log("the credential of server $id could not be looked after: " . $e->getMessage());
                }
            }
        }
    }

    private static function renewOne(int $id): void
    {
        $stored = Whmcs::row('SELECT password FROM tblservers WHERE id = ?', [$id]);
        $client = Whmcs::clientOf($id);
        $now = $client->get('/v1/credential');
        $made = strtotime((string) ($now['created_at'] ?? ''));
        $ends = strtotime((string) ($now['expires_at'] ?? ''));
        if ($made === false || $ends === false || $ends <= $made) {
            throw new Unanswered('Prosper202 answered in a form this module does not know.');
        }
        if ($ends - time() > ($ends - $made) / 3) {
            return;
        }
        // One key for each credential: when the answer is lost, or two servers share it, the same new one comes back.
        $new = $client->post('/v1/credential/rotate', [], 'whmcs:rotate:' . $client->credentialId());
        if (!is_string($new['credential'] ?? null) || !is_string($new['expires_at'] ?? null)) {
            throw new Unanswered('Prosper202 answered in a form this module does not know.');
        }
        if (Whmcs::keepCredential($id, (string) $stored['password'], $new['credential'])) {
            Whmcs::log("server $id has a new credential, good until " . substr($new['expires_at'], 0, 10));
        }
    }
}
