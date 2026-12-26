<?php

declare(strict_types=1);

namespace Prosper202\Click;

use Prosper202\Database\Connection;
use Prosper202\Http\PrivacyMode;
use Prosper202\Http\PrivacySetting;
use Prosper202\Identity\ConsentRefusal;
use Prosper202\Identity\RequestSignals;
use Prosper202\Setup\LandingPageAiStep;

/**
 * An answer a visitor gave to a landing page's questions for AI ad visitors
 * (tracking202/static/ai-step.php), recorded in the C1-C4 the owner chose.
 *
 * The click is the one the pageview's own record request made, named by the
 * proof it gave the page for choices made there (PurLinkProof::CONSENT): a
 * held-back visitor's page has no update proof, but can still be told yes.
 * Only an answer the owner wrote for that question is kept, so no text of
 * the visitor's is stored.
 */
final class AiStepAnswer
{
    public const BODY_LIMIT = 2048;
    private const FIELDS = ['proof', 'variable', 'answer', RequestSignals::CONSENT_PARAM];

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * The request's fields, or the reason it is refused.
     *
     * @param array<array-key, mixed> $fields
     * @return array{proof: string, variable: string, answer: string, consent: array<string, mixed>}|string
     */
    public static function parse(array $fields): array|string
    {
        $unknown = array_diff(array_map('strval', array_keys($fields)), self::FIELDS);
        if ($unknown !== []) {
            return 'fields a page does not send: ' . implode(', ', array_map(
                static fn (string $name): string => preg_match('/\A[a-z0-9_]{1,40}\z/', $name) === 1 ? $name : '?',
                array_slice(array_values($unknown), 0, 5)
            ));
        }
        foreach (['proof', 'variable', 'answer'] as $name) {
            if (!is_string($fields[$name] ?? null) || $fields[$name] === '') {
                return 'no ' . $name;
            }
        }
        if (!isset(LandingPageAiStep::VARIABLES[$fields['variable']])) {
            return 'variable is not one of ' . implode(', ', array_keys(LandingPageAiStep::VARIABLES));
        }

        return [
            'proof' => $fields['proof'],
            'variable' => $fields['variable'],
            'answer' => $fields['answer'],
            'consent' => array_intersect_key($fields, [RequestSignals::CONSENT_PARAM => true]),
        ];
    }

    /**
     * Record a parsed answer on the proof's click, or say why it is refused;
     * null once recorded.
     *
     * @param array{proof: string, variable: string, answer: string, consent: array<string, mixed>} $parsed
     * @param array<string, mixed> $server
     * @param \Closure(): bool $visitorMayBeInEu
     */
    public function save(array $parsed, array $server, \Closure $visitorMayBeInEu, int $now, string $key): ?string
    {
        $consent = RequestSignals::withGlobalPrivacyControl($parsed['consent'], $server);
        if (!RequestSignals::consentGiven($consent)) {
            return 'the visitor refused tracking';
        }
        $claims = PurLinkProof::verify($parsed['proof'], PurLinkProof::CONSENT, $now, $key);
        if ($claims === null) {
            return 'the proof is invalid or expired';
        }
        if (
            !RequestSignals::consentSaidYes($consent)
            && !PrivacyMode::tracksInFull(PrivacySetting::forAccount($this->conn, $claims['user_id']), $visitorMayBeInEu)
        ) {
            return 'the privacy setting holds the visitor back, and they have not said yes';
        }
        $step = (new LandingPageAiStep($this->conn))->load($claims['user_id'], $claims['landing_page_id']);
        $answers = [];
        foreach (($step['status'] ?? 0) === 1 ? $step['questions'] : [] as $question) {
            if ($question['variable'] === $parsed['variable']) {
                $answers = $question['answers'];
            }
        }
        if (!in_array($parsed['answer'], $answers, true)) {
            return 'the page asks no question with that answer';
        }
        if ($this->clickRefused($claims['click_id'])) {
            return 'the click\'s visitor refused tracking';
        }
        $written = (new PageUpdate($this->conn))->write($claims, [$parsed['variable'] => $parsed['answer']]);

        return $written === 'updated' ? null : 'the proof no longer names its click on its page';
    }

    private function clickRefused(int $clickId): bool
    {
        // On the write handle: a refusal made moments ago counts.
        $stmt = $this->conn->prepareWrite('SELECT ' . ConsentRefusal::standsSql('?') . ' AS refused');
        $this->conn->bind($stmt, 'i', [$clickId]);

        return (int) ($this->conn->fetchOne($stmt)['refused'] ?? 1) !== 0;
    }
}
