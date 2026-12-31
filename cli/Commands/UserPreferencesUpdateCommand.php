<?php

declare(strict_types=1);

namespace P202Cli\Commands;

use P202Cli\OptionName;
use P202Cli\ServerLists;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class UserPreferencesUpdateCommand extends BaseCommand
{
    protected static $defaultName = 'user:prefs:update';

    #[\Override]
    protected function configure(): void
    {
        parent::configure();
        $this->setDescription('Update user preferences')
            ->setHelp('The answer shows each integration secret only as (stored) or (not stored), and {"stored": true} '
                . 'under --json.')
            ->addArgument('user_id', InputArgument::REQUIRED, 'User ID')
            ->addOption('user-tracking-domain', null, InputOption::VALUE_REQUIRED, 'Tracking domain')
            ->addOption('user-account-currency', null, InputOption::VALUE_REQUIRED, 'Currency (3-letter code)')
            ->addOption(
                'user-daily-email',
                null,
                InputOption::VALUE_REQUIRED,
                'No effect since 1.9.79: the hosted daily email report was switched off.'
                . ' Still accepted: an hour 00-23 (e.g. 07), or ""'
            )
            ->addOption(
                'user-pref-privacy',
                null,
                InputOption::VALUE_REQUIRED,
                'Every privacy switch at once: disabled, eu (European traffic only) or all'
            )
            ->addOption(
                'user-pref-privacy-masking',
                null,
                InputOption::VALUE_REQUIRED,
                'Whose IP address is stored shortened: disabled (nobody\'s), eu or all'
            )
            ->addOption(
                'user-pref-privacy-cookies',
                null,
                InputOption::VALUE_REQUIRED,
                'Who gets no tracking cookies, whatever they answer: disabled (nobody), eu or all'
            )
            ->addOption(
                'user-pref-privacy-consent',
                null,
                InputOption::VALUE_REQUIRED,
                'Who is linked only after a yes, and never sent to destinations: disabled (nobody), eu or all'
            )
            ->addOption(
                'user-pref-consent-banner',
                null,
                InputOption::VALUE_REQUIRED,
                'Landing pages show a consent banner to visitors the privacy mode holds back: 1 on, 0 off'
            )
            ->addOption(
                'user-pref-consent-tools',
                null,
                InputOption::VALUE_REQUIRED,
                'Landing pages take the answer of the page\'s IAB TCF v2 or Google Consent Mode tool: 1 on, 0 off'
            )
            ->addOption(
                'user-pref-consent-signals',
                null,
                InputOption::VALUE_REQUIRED,
                'Consent cookies (TCF, GPP, US Privacy) on clicks: restricted (for visitors who must be asked),'
                . ' all (everyone; Europe is asked first) or off'
            )
            ->addOption(
                'user-pref-visitor-cookie-days',
                null,
                InputOption::VALUE_REQUIRED,
                'Days the p202vid visitor cookie lasts, 1 to 395 (90 unless set)'
            )
            ->addOption(
                'user-retention-clicks-days',
                null,
                InputOption::VALUE_REQUIRED,
                'Delete this account\'s clicks after this many days: 30 to 3650, or 0 to keep them'
            )
            ->addOption(
                'user-retention-conversions-days',
                null,
                InputOption::VALUE_REQUIRED,
                'Delete this account\'s conversions, with their clicks, after this many days (revenue in LTV stays): 30 to 3650, or 0 to keep them'
            )
            ->addOption(
                'user-retention-ips-days',
                null,
                InputOption::VALUE_REQUIRED,
                'Shorten this account\'s stored IP addresses after this many days, and remove conversions\' user agents: 1 to 3650, or 0 to keep them'
            )
            ->addOption(
                'user-retention-identity-days',
                null,
                InputOption::VALUE_REQUIRED,
                'Delete this account\'s links between visits after this many days: 7 to 3650, or 0 to keep them'
            )
            ->addOption(
                'user-retention-deliveries-days',
                null,
                InputOption::VALUE_REQUIRED,
                'Delete finished LTV webhook deliveries after this many days: 7 to 3650, or 0 to keep them'
            )
            ->addOption(
                'user-consent-title',
                null,
                InputOption::VALUE_REQUIRED,
                'Consent banner title, at most 80 characters ("" the default wording)'
            )
            ->addOption(
                'user-consent-text',
                null,
                InputOption::VALUE_REQUIRED,
                'Consent banner text, at most 600 characters ("" the default wording)'
            )
            ->addOption(
                'user-consent-accept',
                null,
                InputOption::VALUE_REQUIRED,
                'Consent banner Accept button, at most 40 characters ("" the default)'
            )
            ->addOption(
                'user-consent-reject',
                null,
                InputOption::VALUE_REQUIRED,
                'Consent banner Reject button, at most 40 characters ("" the default)'
            )
            ->addOption(
                'user-consent-link',
                null,
                InputOption::VALUE_REQUIRED,
                'Consent banner privacy policy link text, at most 40 characters ("" the default)'
            )
            ->addOption(
                'user-consent-policy-url',
                null,
                InputOption::VALUE_REQUIRED,
                'Privacy policy the consent banner links to, http:// or https:// ("" no link)'
            )
            ->addOption('user-pref-fast-postbacks', null, InputOption::VALUE_REQUIRED, 'Answer a network\'s postback: 1 once it is kept, recording it right after; 0 after it is recorded')
            ->addOption('user-pref-same-ip-fallback', null, InputOption::VALUE_REQUIRED, 'When a pixel names no click: 1 credits your latest click from the visitor\'s IP address in the last 30 days, on the pixel\'s campaign when it names one (a guess), 0 none')
            ->addOption(
                'user-pref-click-id-params',
                null,
                InputOption::VALUE_REQUIRED,
                'Postback parameters your networks send an ad click id back in, comma-separated (aff_sub3):'
                . ' read when a postback\'s SubID is empty. "" for none'
            );
        foreach (ServerLists::integrationSecrets() as $name => $help) {
            $this->addOption(OptionName::of($name), null, InputOption::VALUE_REQUIRED, $help);
        }
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $body = $this->collectOptions($input, [...array_keys(ServerLists::integrationSecrets()), 'user_tracking_domain', 'user_account_currency', 'user_daily_email', 'user_pref_same_ip_fallback', 'user_pref_fast_postbacks', 'user_pref_click_id_params',
            'user_pref_privacy', 'user_pref_privacy_masking', 'user_pref_privacy_cookies', 'user_pref_privacy_consent',
            'user_pref_consent_banner', 'user_pref_consent_tools', 'user_pref_consent_signals', 'user_pref_visitor_cookie_days', 'user_retention_clicks_days', 'user_retention_conversions_days', 'user_retention_ips_days', 'user_retention_identity_days', 'user_retention_deliveries_days',
            'user_consent_title', 'user_consent_text',
            'user_consent_accept', 'user_consent_reject', 'user_consent_link', 'user_consent_policy_url']);
        if (empty($body)) {
            $output->writeln('<error>Provide at least one preference to update</error>');
            return Command::FAILURE;
        }
        $answer = $this->client()->put('users/' . $input->getArgument('user_id') . '/preferences', $body);
        $shown = $this->isJson($input) ? $answer : UserPreferencesGetCommand::withStoredStates($answer);
        $this->render($output, $shown, $input);
        // What a change of the account's currency does to what is already
        // recorded, as the server says it (--json carries it in the answer).
        $note = $answer['currency_change']['earlier_conversions'] ?? null;
        if (is_string($note) && $note !== '' && !$this->isJson($input)) {
            $output->writeln('<comment>' . $note . '</comment>');
        }
        return Command::SUCCESS;
    }
}
