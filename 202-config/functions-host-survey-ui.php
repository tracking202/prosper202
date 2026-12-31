<?php

declare(strict_types=1);

use Prosper202\HostSurvey\HostValues;

/**
 * The hosting survey's question, as the installer and Account › Settings ask
 * it: the values that would be sent, then yes or no. Neither is chosen
 * unless $answer says which was. Fields: host_survey (yes|no) and
 * host_values_panel, _container, _php and _database, the values shown.
 */

/**
 * @param HostValues $values this server's own; what it cannot tell is a list to choose from
 * @param array<string, mixed> $chosen what was posted or stored for those
 */
function p202_host_survey_fields(HostValues $values, ?string $answer, array $chosen = []): string
{
    $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $rows = '';
    foreach ($values->toArray() as $field => $value) {
        [$label, $list] = HostValues::LISTS[$field];
        $id = 'host_values_' . $field;
        if (in_array($field, HostValues::ASKED, true) && $value === HostValues::UNKNOWN) {
            $picked = $chosen[$field] ?? null;
            if (!is_string($picked) || !isset($list[$picked])) {
                $picked = $value;
            }
            $options = '';
            foreach ($list as $key => $reads) {
                $options .= '<option value="' . $e((string) $key) . '"' . ((string) $key === $picked ? ' selected' : '')
                    . '>' . $e((string) $reads) . '</option>';
            }
            $rows .= '<div class="row g-2 align-items-center mb-2">'
                . '<label class="col-sm-5 col-form-label col-form-label-sm" for="' . $id . '">'
                . $e($label) . '</label>'
                . '<div class="col-sm-7"><select class="form-select form-select-sm" id="' . $id . '"'
                . ' name="' . $id . '">' . $options . '</select></div></div>';
            continue;
        }
        $rows .= '<div class="row g-2 mb-2"><div class="col-sm-5 small">' . $e($label) . '</div>'
            . '<div class="col-sm-7 small"><strong>' . $e((string) $list[$value]) . '</strong>'
            . '<input type="hidden" name="' . $id . '" value="' . $e($value) . '"></div></div>';
    }
    $radio = static fn (string $value, string $label): string => '<div class="form-check">'
        . '<input class="form-check-input" type="radio" name="host_survey" id="host_survey_' . $value . '"'
        . ' value="' . $value . '"' . ($answer === $value ? ' checked' : '') . '>'
        . '<label class="form-check-label" for="host_survey_' . $value . '">' . $e($label) . '</label></div>';

    return '<div id="host-survey-values">' . $rows . '</div>'
        . '<p class="form-text">Yes sends these four values to Tracking202, once. Nothing else goes with them: no'
        . ' web or email address, name, licence key or install id. Tracking202 keeps only a count for each month,'
        . ' and does not store the address the request comes from with it. So a sent answer cannot be traced to this'
        . ' install, or taken back.</p>'
        . '<div class="d-flex flex-wrap gap-3" role="radiogroup" aria-label="Share these values with Tracking202">'
        . $radio('yes', 'Yes, send these values') . $radio('no', 'No, send nothing') . '</div>';
}

/**
 * The values a posted form showed, as they were posted.
 *
 * @param array<string, mixed> $post
 * @return array<string, mixed>
 */
function p202_host_survey_shown(array $post): array
{
    $shown = [];
    foreach (array_keys(HostValues::LISTS) as $field) {
        if (array_key_exists('host_values_' . $field, $post)) {
            $shown[$field] = $post['host_values_' . $field];
        }
    }

    return $shown;
}

/**
 * Read the question's answer from a form.
 *
 * @param array<string, mixed> $post
 * @param HostValues|null $agreed the values a yes agreed to
 * @return string|null 'yes', 'no', or null when neither was chosen
 * @throws \Prosper202\HostSurvey\ValueRefused when an answer or value is not one the form offers
 */
function p202_host_survey_posted(array $post, HostValues $here, ?HostValues &$agreed): ?string
{
    $agreed = null;
    $answer = $post['host_survey'] ?? null;
    if ($answer === null || $answer === 'no') {
        return $answer;
    }
    if ($answer !== 'yes') {
        throw new \Prosper202\HostSurvey\ValueRefused('host_survey', 'must be yes or no');
    }
    $agreed = HostValues::agreed($here, p202_host_survey_shown($post));

    return 'yes';
}
