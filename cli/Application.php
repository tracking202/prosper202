<?php

declare(strict_types=1);

namespace P202Cli;

use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The legacy PHP CLI, bin/p202.
 *
 * Two command-line tools answer to `p202`: this one, and the Go CLI in
 * go-cli/ (documentation/cli/10-go-cli.md), which is the primary one: it has
 * the command set the documentation describes, with profiles, staged writes,
 * dry-run deletes and agent-readable errors, none of which this one has; this
 * one covers a subset, with Symfony-style `noun:verb` names. Nothing here
 * said which was which, so the name, the --version line and the head of
 * `list` now say it, and point at the Go CLI.
 * bin/p202 stays where it is: scripts call it by that path.
 */
class Application extends ConsoleApplication
{
    public const NAME = 'p202 legacy PHP CLI (bin/p202) - Prosper202';

    public const VERSION = '1.0.0';

    /** Where the full command set is. */
    public const GO_CLI_POINTER = 'The full command set is the Go CLI: go-cli/ (build with `make -C go-cli build`), '
        . 'documented in documentation/cli/10-go-cli.md.';

    public function __construct()
    {
        parent::__construct(self::NAME, self::VERSION);
        $this->registerCommands();
    }

    /**
     * The --version line and the head of `list` and the bare command:
     * which CLI this is, and where the other one is.
     */
    #[\Override]
    public function getLongVersion(): string
    {
        return parent::getLongVersion() . "\n" . self::GO_CLI_POINTER;
    }

    /** With no input given, argv is read with snake_case option names as their kebab-case spelling. */
    #[\Override]
    public function run(?InputInterface $input = null, ?OutputInterface $output = null): int
    {
        return parent::run($input ?? new KebabCaseArgvInput(), $output);
    }

    private function registerCommands(): void
    {
        // --- Config ---
        $this->add(new Commands\ConfigSetUrlCommand());
        $this->add(new Commands\ConfigSetKeyCommand());
        $this->add(new Commands\ConfigShowCommand());
        $this->add(new Commands\ConfigTestCommand());

        // --- CRUD entities (auto-generated) ---
        $this->registerCrudEntities();

        // --- Clicks ---
        $this->add(new Commands\ClickListCommand());
        $this->add(new Commands\ClickGetCommand());
        $this->add(new Commands\ClickConversionsCommand());

        // --- Conversions ---
        $this->add(new Commands\ConversionListCommand());
        $this->add(new Commands\ConversionGetCommand());
        $this->add(new Commands\ConversionCreateCommand());
        $this->add(new Commands\EventSendCommand());
        $this->add(new Commands\ConversionDeleteCommand());
        $this->add(new Commands\ConversionMatchMethodsCommand());

        // --- Reports ---
        $this->add(new Commands\ReportSummaryCommand());
        $this->add(new Commands\ReportBreakdownCommand());
        $this->add(new Commands\ReportTimeseriesCommand());
        $this->add(new Commands\ReportDaypartCommand());
        $this->add(new Commands\ReportWeekpartCommand());

        // --- LTV ---
        $this->add(new Commands\LtvSummaryCommand());
        $this->add(new Commands\LtvCustomersCommand());
        $this->add(new Commands\LtvBreakdownCommand());
        $this->add(new Commands\LtvMrrCommand());
        $this->add(new Commands\LtvPredictCommand());
        $this->add(new Commands\LtvAbmCommand());
        $this->add(new Commands\LtvEngagementCommand());
        $this->add(new Commands\LtvSubscriptionsCommand());
        $this->add(new Commands\LtvCompaniesCommand());
        $this->add(new Commands\LtvWebhookReviveCommand());
        $this->add(new Commands\LtvWebhookRotateSecretCommand());

        // --- Rotators ---
        $this->add(new Commands\RotatorListCommand());
        $this->add(new Commands\RotatorGetCommand());
        $this->add(new Commands\RotatorCreateCommand());
        $this->add(new Commands\RotatorUpdateCommand());
        $this->add(new Commands\RotatorDeleteCommand());
        $this->add(new Commands\RotatorRuleCreateCommand());
        $this->add(new Commands\RotatorRuleDeleteCommand());

        // --- Attribution ---
        $this->add(new Commands\AttributionModelListCommand());
        $this->add(new Commands\AttributionModelGetCommand());
        $this->add(new Commands\AttributionModelCreateCommand());
        $this->add(new Commands\AttributionModelUpdateCommand());
        $this->add(new Commands\AttributionModelDeleteCommand());
        $this->add(new Commands\AttributionBreakdownCommand());
        $this->add(new Commands\AttributionJourneyCommand());
        $this->add(new Commands\AttributionQueueCommand());
        $this->add(new Commands\AttributionRetryCommand());
        $this->add(new Commands\AttributionExportListCommand());
        $this->add(new Commands\AttributionExportGetCommand());
        $this->add(new Commands\AttributionExportCreateCommand());
        $this->add(new Commands\AttributionExportDownloadCommand());
        $this->add(new Commands\AttributionExportRetryCommand());
        $this->add(new Commands\AttributionExportDeleteCommand());

        // --- Users ---
        $this->add(new Commands\UserListCommand());
        $this->add(new Commands\UserGetCommand());
        $this->add(new Commands\UserCreateCommand());
        $this->add(new Commands\UserUpdateCommand());
        $this->add(new Commands\UserDeleteCommand());
        $this->add(new Commands\UserRoleListCommand());
        $this->add(new Commands\UserRoleAssignCommand());
        $this->add(new Commands\UserRoleRemoveCommand());
        $this->add(new Commands\UserApiKeyListCommand());
        $this->add(new Commands\UserApiKeyCreateCommand());
        $this->add(new Commands\UserApiKeyDeleteCommand());
        $this->add(new Commands\UserIdentityKeyGetCommand());
        $this->add(new Commands\UserIdentityKeyRotateCommand());
        $this->add(new Commands\UserPreferencesGetCommand());
        $this->add(new Commands\UserPreferencesUpdateCommand());

        // --- App measurement (Android installs; registrations are managed with the Go CLI's `p202 app`) ---
        $this->add(new Commands\AppInstallListCommand());
        $this->add(new Commands\AppInstallGetCommand());
        $this->add(new Commands\AppInstallTokenCommand());
        $this->add(new Commands\AppReportCommand());
        $this->add(new Commands\AppNotificationsCommand());
        $this->add(new Commands\AppLinkCommand());
        // Play Integrity: the status, the mode, and the service-account credential.
        $this->add(new Commands\AppIntegrityStatusCommand());
        $this->add(new Commands\AppIntegrityModeCommand());
        $this->add(new Commands\AppIntegrityCredentialSetCommand());
        $this->add(new Commands\AppIntegrityCredentialClearCommand());

        // --- System ---
        $this->add(new Commands\SystemHealthCommand());
        $this->add(new Commands\SystemVersionCommand());
        $this->add(new Commands\SystemDbStatsCommand());
        $this->add(new Commands\SystemCronCommand());
        $this->add(new Commands\SystemErrorsCommand());
        $this->add(new Commands\SystemDataengineCommand());
    }

    private function registerCrudEntities(): void
    {
        $entities = [
            [
                'name' => 'campaign',
                'endpoint' => 'campaigns',
                'fields' => [
                    'aff_campaign_name' => 'Campaign name',
                    'aff_campaign_url' => 'Primary offer URL',
                    'aff_campaign_url_2' => 'Offer URL #2 (rotation)',
                    'aff_campaign_url_3' => 'Offer URL #3 (rotation)',
                    'aff_campaign_url_4' => 'Offer URL #4 (rotation)',
                    'aff_campaign_url_5' => 'Offer URL #5 (rotation)',
                    'aff_campaign_payout' => 'Payout per conversion',
                    'aff_campaign_currency' => 'Currency code (USD, EUR, etc)',
                    'aff_campaign_foreign_payout' => 'Foreign currency payout',
                    'aff_network_id' => 'Category ID',
                    'aff_campaign_cloaking' => 'Enable cloaking (0|1)',
                    'aff_campaign_rotate' => 'Enable URL rotation (0|1)',
                    'payout_mode' => 'How conversions set a click\'s value (replace|accumulate)',
                    'identity_signals' => 'Link clicks into multi-touch journeys (1|0)',
                ],
                // Must match CampaignsController::fields() required flags, or
                // client-side validation passes and the server 422s anyway.
                'required' => ['aff_campaign_name', 'aff_campaign_url', 'aff_campaign_payout', 'aff_network_id'],
                'listParams' => ['filter[aff_network_id]' => 'Filter by category'],
            ],
            [
                'name' => 'aff-network',
                'endpoint' => 'aff-networks',
                'fields' => [
                    'aff_network_name' => 'Network name',
                    'dni_network_id' => 'DNI network ID',
                ],
                'required' => ['aff_network_name'],
            ],
            [
                'name' => 'ppc-network',
                'endpoint' => 'ppc-networks',
                'fields' => [
                    'ppc_network_name' => 'Traffic source name',
                ],
                'required' => ['ppc_network_name'],
            ],
            [
                'name' => 'ppc-account',
                'endpoint' => 'ppc-accounts',
                'fields' => [
                    'ppc_account_name' => 'Account name',
                    'ppc_network_id' => 'Traffic source ID',
                    'ppc_account_default' => 'Default account (0|1)',
                ],
                'required' => ['ppc_account_name', 'ppc_network_id'],
                'listParams' => ['filter[ppc_network_id]' => 'Filter by traffic source'],
            ],
            [
                'name' => 'tracker',
                'endpoint' => 'trackers',
                'fields' => [
                    'aff_campaign_id' => 'Campaign ID',
                    'ppc_account_id' => 'Traffic source account ID',
                    'text_ad_id' => 'Text ad ID',
                    'landing_page_id' => 'Landing page ID',
                    'rotator_id' => 'Rotator ID',
                    'click_cpc' => 'Cost per click',
                    'click_cpa' => 'Cost per action',
                    'click_cloaking' => 'Cloaking: -1 the campaign\'s setting (the default), 0 off, 1 on',
                ],
                'required' => ['aff_campaign_id'],
                'listParams' => [
                    'filter[aff_campaign_id]' => 'Filter by campaign',
                    'filter[ppc_account_id]' => 'Filter by traffic source account',
                ],
            ],
            [
                'name' => 'landing-page',
                'endpoint' => 'landing-pages',
                'fields' => [
                    'landing_page_url' => 'Landing page URL',
                    'aff_campaign_id' => 'Campaign ID',
                    'landing_page_nickname' => 'Nickname / label',
                    'leave_behind_page_url' => 'Leave-behind page URL',
                    'landing_page_type' => 'Page type (0|1)',
                ],
                'required' => ['landing_page_url', 'aff_campaign_id'],
                'listParams' => ['filter[aff_campaign_id]' => 'Filter by campaign'],
            ],
            [
                'name' => 'text-ad',
                'endpoint' => 'text-ads',
                'fields' => [
                    'text_ad_name' => 'Ad name',
                    'text_ad_headline' => 'Headline',
                    'text_ad_description' => 'Description text',
                    'text_ad_display_url' => 'Display URL',
                    'aff_campaign_id' => 'Campaign ID',
                    'landing_page_id' => 'Landing page ID',
                    'text_ad_type' => 'Ad type (0|1)',
                ],
                'required' => ['text_ad_name', 'text_ad_headline', 'text_ad_description', 'text_ad_display_url'],
                'listParams' => ['filter[aff_campaign_id]' => 'Filter by campaign'],
            ],
        ];

        foreach ($entities as $entity) {
            $commands = Commands\CrudCommands::generate(
                $entity['name'],
                $entity['endpoint'],
                $entity['fields'],
                $entity['required'] ?? [],
                $entity['listParams'] ?? []
            );
            foreach ($commands as $cmd) {
                $this->add($cmd);
            }
        }
    }
}
