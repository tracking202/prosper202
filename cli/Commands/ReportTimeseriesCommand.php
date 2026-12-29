<?php

declare(strict_types=1);

namespace P202Cli\Commands;

use P202Cli\ServerLists;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class ReportTimeseriesCommand extends BaseCommand
{
    protected static $defaultName = 'report:timeseries';

    #[\Override]
    protected function configure(): void
    {
        parent::configure();
        $this->setDescription('Get performance over time')
            ->addOption('interval', 'i', InputOption::VALUE_REQUIRED, 'Interval: ' . ServerLists::list(ServerLists::TIMESERIES_INTERVALS), 'day')
            ->addOption('period', 'p', InputOption::VALUE_REQUIRED, 'Period: ' . ServerLists::list(ServerLists::periods()))
            ->addOption('time-from', null, InputOption::VALUE_REQUIRED, 'Start timestamp')
            ->addOption('time-to', null, InputOption::VALUE_REQUIRED, 'End timestamp')
            ->addOption('aff-campaign-id', null, InputOption::VALUE_REQUIRED, 'Filter by campaign ID')
            ->addOption('ppc-account-id', null, InputOption::VALUE_REQUIRED, 'Filter by traffic source account ID')
            ->addOption('aff-network-id', null, InputOption::VALUE_REQUIRED, 'Filter by category ID')
            ->addOption('ppc-network-id', null, InputOption::VALUE_REQUIRED, 'Filter by traffic source ID')
            ->addOption('landing-page-id', null, InputOption::VALUE_REQUIRED, 'Filter by landing page ID')
            ->addOption('country-id', null, InputOption::VALUE_REQUIRED, 'Filter by country ID')
            ->addOption('agent-id', null, InputOption::VALUE_REQUIRED, 'Filter by AI agent (the id of an agent breakdown row), or none for clicks from no AI agent')
            ->addOption('agent-kind', null, InputOption::VALUE_REQUIRED, 'Filter by kind of AI agent: person (acting for a person), crawler, unknown; several separated by commas')
            ->addOption('chatgpt', null, InputOption::VALUE_REQUIRED, 'Filter visits from ChatGPT: paid (your ChatGPT ads) or unpaid (links in its answers)');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $params = $this->collectOptions($input, ReportSummaryCommand::FILTER_PARAMS);
        $params['interval'] = $input->getOption('interval');

        $result = $this->client()->get('reports/timeseries', $params);
        $this->render($output, $result, $input);
        return Command::SUCCESS;
    }
}
