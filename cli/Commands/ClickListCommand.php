<?php

declare(strict_types=1);

namespace P202Cli\Commands;

use P202Cli\OptionName;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class ClickListCommand extends BaseCommand
{
    protected static $defaultName = 'click:list';

    #[\Override]
    protected function configure(): void
    {
        parent::configure();
        $this->setDescription('List clicks with optional filters')
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Max results', '50')
            ->addOption('offset', 'o', InputOption::VALUE_REQUIRED, 'Offset', '0')
            ->addOption('time-from', null, InputOption::VALUE_REQUIRED, 'Start timestamp (unix)')
            ->addOption('time-to', null, InputOption::VALUE_REQUIRED, 'End timestamp (unix)')
            ->addOption('aff-campaign-id', null, InputOption::VALUE_REQUIRED, 'Filter by campaign')
            ->addOption('ppc-account-id', null, InputOption::VALUE_REQUIRED, 'Filter by traffic source account')
            ->addOption('landing-page-id', null, InputOption::VALUE_REQUIRED, 'Filter by landing page')
            ->addOption('agent-id', null, InputOption::VALUE_REQUIRED, 'Filter by AI agent (the id of an agent breakdown row), or none for clicks from no AI agent')
            ->addOption('agent-kind', null, InputOption::VALUE_REQUIRED, 'Filter by kind of AI agent: person (acting for a person), crawler, unknown; several separated by commas')
            ->addOption('chatgpt', null, InputOption::VALUE_REQUIRED, 'Filter visits from ChatGPT: paid (your ChatGPT ads) or unpaid (links in its answers)')
            ->addOption('click-lead', null, InputOption::VALUE_REQUIRED, 'Filter by conversion: 0=clicks only, 1=conversions only')
            ->addOption('click-bot', null, InputOption::VALUE_REQUIRED, 'Filter by bot: 0=human, 1=bot');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $params = ['limit' => $input->getOption('limit'), 'offset' => $input->getOption('offset')];

        foreach (['time_from', 'time_to', 'aff_campaign_id', 'ppc_account_id', 'landing_page_id', 'agent_id', 'agent_kind', 'chatgpt', 'click_lead', 'click_bot'] as $p) {
            $val = $input->getOption(OptionName::of($p));
            if ($val !== null) {
                $params[$p] = $val;
            }
        }

        $result = $this->client()->get('clicks', $params);
        $this->render($output, $result, $input);
        return Command::SUCCESS;
    }
}
