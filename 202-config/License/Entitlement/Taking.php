<?php

declare(strict_types=1);

namespace Prosper202\License\Entitlement;

/**
 * Taking new documents, however they arrived (section 8 of the format): the
 * key document by its version, the withdrawn list by its issue time, then
 * the licence. Pure: the store calls it with its row locked, so of two at
 * once the newer licence stays whichever is written last.
 */
final class Taking
{
    /** @param array<string, string> $roots RootKeys::usable() */
    public static function of(Held $held, Bundle $offer, array $roots, Identity $identity, int $clock): Taken
    {
        [$keyDocument, $document, $documentRefusal] = self::keyDocument($held, $offer, $roots);
        if ($document === null) {
            return new Taken($held, Taken::REFUSED, 'The key document was refused, so nothing was installed. '
                . ($documentRefusal ?? 'None was sent, and this install holds none.'));
        }
        [$revocations, $listRefusal] = self::revocations($held, $offer, $document);
        $base = $held->with($held->entitlement, $keyDocument, $revocations, $held->lastSeen, $held->renewAfter);
        if ($offer->entitlement === null) {
            return $listRefusal === null
                ? new Taken($base, Taken::DOCUMENTS, 'The list of withdrawn licences is up to date.')
                : new Taken($base, Taken::REFUSED, 'The list of withdrawn licences was refused, so nothing changed. ' . $listRefusal);
        }
        $refuse = static fn (string $why): Taken => new Taken($base, Taken::REFUSED, $why);

        try {
            $new = Entitlement::open($offer->entitlement, $document);
        } catch (TokenRefused $e) {
            return $refuse('The licence was refused. ' . $e->getMessage()
                . ($documentRefusal !== null ? ' Its key document was refused too. ' . $documentRefusal : ''));
        }
        if ($identity->problem !== null) {
            return $refuse($identity->problem);
        }
        if (!$identity->isNamedBy($new)) {
            return $refuse('The licence is for another install: it names ' . $new->subject . ' on ' . $new->trackingDomain
                . ', and this one is ' . $identity->subject . ' on ' . $identity->trackingDomain . '.');
        }

        $installed = new Taken(
            $base->with($offer->entitlement, $keyDocument, $revocations, $new->issuedAt, $offer->renewAfter),
            Taken::INSTALLED,
            'The licence is installed.'
        );
        $current = LicenceState::of($base, $roots, $identity, $clock);
        $old = $current->entitlement;
        if ($old === null || $current->standing === Standing::NotThisInstall) {
            // Nothing of this install's is held, so nothing says how old is
            // too old: only a licence that is good now.
            $offered = LicenceState::of(
                $base->with($offer->entitlement, $keyDocument, $revocations, $held->lastSeen, null),
                $roots,
                $identity,
                $clock
            );

            return $offered->admits() ? $installed : $refuse($offered->standing === Standing::Revoked
                ? 'That licence was withdrawn, so it was not installed.'
                : 'That licence has run out, so it was not installed.');
        }
        if ($new->issuedAt > $old->issuedAt) {
            // A newer one that is worth nothing now does not end one that is.
            return $current->admits() && !LicenceState::of($installed->held, $roots, $identity, $clock)->admits()
                ? $refuse('That licence has run out or was withdrawn, and the one installed still works, so it stays.')
                : $installed;
        }
        if ($new->issuedAt === $old->issuedAt && $new->id === $old->id) {
            return new Taken(
                $base->with($held->entitlement, $keyDocument, $revocations, $held->lastSeen, $offer->renewAfter ?? $held->renewAfter),
                Taken::SAME,
                'That licence is already installed.'
            );
        }

        return $refuse('A newer licence is already installed, so this one was not.');
    }

    /**
     * The key document to hold and what it says: the offered one when it
     * verifies and is of a later version than the held one. One this release
     * cannot verify is passed over while the held one still does: a root
     * replaced at Tracking202 must not stop an older release renewing.
     *
     * @param array<string, string> $roots
     * @return array{?string, ?KeyDocument, ?string} [token, document, why the offered one was refused]
     */
    private static function keyDocument(Held $held, Bundle $offer, array $roots): array
    {
        $current = LicenceState::document($held, $roots);
        $refusal = null;
        if ($offer->keyDocument !== null) {
            try {
                $new = KeyDocument::open($offer->keyDocument, $roots);
                if ($current === null || $new->version > $current->version) {
                    return [$offer->keyDocument, $new, null];
                }
            } catch (TokenRefused $e) {
                $refusal = $e->getMessage();
            }
        }

        return [$held->keyDocument, $current, $refusal];
    }

    /**
     * Each issuer's newest list. A list that does not verify changes nothing;
     * neither does one no newer than the held one, unless the held one's key
     * was since dropped.
     *
     * @return array{array<string, string>, ?string} [each issuer's list, why the offered one was refused]
     */
    private static function revocations(Held $held, Bundle $offer, KeyDocument $document): array
    {
        if ($offer->revocations === null) {
            return [$held->revocations, null];
        }
        try {
            $new = Revocations::open($offer->revocations, $document);
        } catch (TokenRefused $e) {
            error_log('p202: a list of withdrawn licences was not taken: ' . $e->getMessage());

            return [$held->revocations, $e->getMessage()];
        }
        $current = LicenceState::revocations($held, $document, $new->issuer);

        return [$current !== null && $current->issuedAt >= $new->issuedAt
            ? $held->revocations
            : [$new->issuer => $offer->revocations] + $held->revocations, null];
    }
}
