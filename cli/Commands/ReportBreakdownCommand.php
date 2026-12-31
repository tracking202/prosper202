<?php

declare(strict_types=1);

namespace P202Cli\Commands;

use Api\V3\Controllers\ReportsController;
use P202Cli\ServerLists;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class ReportBreakdownCommand extends BaseCommand
{
    protected static $defaultName = 'report:breakdown';

    #[\Override]
    protected function configure(): void
    {
        parent::configure();
        $this->setDescription('Get performance breakdown by dimension')
            ->addOption('breakdown', 'b', InputOption::VALUE_REQUIRED, 'Dimension: ' . ServerLists::list(ServerLists::breakdownDimensions()) . ', or var:<parameter> for a custom variable', 'campaign')
            ->addOption('period', 'p', InputOption::VALUE_REQUIRED, 'Period: ' . ServerLists::list(ServerLists::periods()))
            ->addOption('time-from', null, InputOption::VALUE_REQUIRED, 'Start timestamp')
            ->addOption('time-to', null, InputOption::VALUE_REQUIRED, 'End timestamp')
            ->addOption('sort', 's', InputOption::VALUE_REQUIRED, 'Sort by: ' . ServerLists::list(ServerLists::BREAKDOWN_SORTS), 'total_clicks')
            ->addOption('sort-dir', null, InputOption::VALUE_REQUIRED, 'Sort direction: ASC or DESC', 'DESC')
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Max results', '50')
            ->addOption('offset', 'o', InputOption::VALUE_REQUIRED, 'Offset', '0')
            ->addOption('aff-campaign-id', null, InputOption::VALUE_REQUIRED, 'Filter by campaign ID')
            ->addOption('ppc-account-id', null, InputOption::VALUE_REQUIRED, 'Filter by traffic source account ID')
            ->addOption('aff-network-id', null, InputOption::VALUE_REQUIRED, 'Filter by category ID')
            ->addOption('ppc-network-id', null, InputOption::VALUE_REQUIRED, 'Filter by traffic source ID')
            ->addOption('landing-page-id', null, InputOption::VALUE_REQUIRED, 'Filter by landing page ID')
            ->addOption('country-id', null, InputOption::VALUE_REQUIRED, 'Filter by country ID')
            ->addOption('agent-id', null, InputOption::VALUE_REQUIRED, 'Filter by AI agent (the id of an agent breakdown row), or none for clicks from no AI agent')
            ->addOption('agent-kind', null, InputOption::VALUE_REQUIRED, 'Filter by kind of AI agent: person (acting for a person), crawler, unknown; several separated by commas')
            ->addOption('chatgpt', null, InputOption::VALUE_REQUIRED, 'Filter visits from ChatGPT: paid (your ChatGPT ads) or unpaid (links in its answers)')
            ->addOption(
                'goals',
                null,
                InputOption::VALUE_REQUIRED,
                'Goal ids in funnel order, comma separated (up to 10): each row gets its funnel'
            );
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $params = $this->collectOptions($input, ReportSummaryCommand::FILTER_PARAMS);
        $params['breakdown'] = $input->getOption('breakdown');
        $params['sort'] = $input->getOption('sort');
        $params['sort_dir'] = $input->getOption('sort-dir');
        $params['limit'] = $input->getOption('limit');
        $params['offset'] = $input->getOption('offset');
        $goals = $input->getOption('goals');
        if ($goals !== null) {
            $params['goals'] = $goals;
        }

        $result = $this->client()->get('reports/breakdown', $params);
        $this->render($output, $this->isJson($input) ? $result : self::withGoalColumns($result), $input);
        // --json carries `truncated` itself; a table says it on stderr.
        $note = $this->isJson($input) ? null : self::moreRowsNote($result);
        if ($note !== null) {
            ($output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output)->writeln($note);
        }
        return Command::SUCCESS;
    }

    /**
     * A funnel's rows for a table: each step's reached, rate, step rate and
     * drop-off as columns named by the step's number and goal, in place of
     * the nested list.
     * --json keeps the answer as the server sent it.
     *
     * @param array<mixed> $result
     * @return array<mixed>
     */
    public static function withGoalColumns(array $result): array
    {
        if (!is_array($result['goals'] ?? null) || !is_array($result['data'] ?? null)) {
            return $result;
        }
        $names = [];
        foreach ($result['goals'] as $goal) {
            if (is_array($goal) && isset($goal['goal_id'])) {
                $names[$goal['goal_id']] = (string) ($goal['name'] ?? ('goal ' . $goal['goal_id']));
            }
        }
        foreach ($result['data'] as $i => $row) {
            if (!is_array($row) || !is_array($row['goals'] ?? null)) {
                continue;
            }
            $steps = $row['goals'];
            unset($row['goals']);
            foreach ($steps as $n => $step) {
                // Numbered: two owners' goals can share a name.
                $name = ($n + 1) . '. ' . ($names[$step['goal_id']] ?? ('goal ' . $step['goal_id']));
                $row["$name reached"] = $step['reached'];
                $row["$name rate"] = $step['rate'];
                $row["$name step rate"] = $step['step_rate'];
                $row["$name drop-off"] = $step['drop_off'];
            }
            $result['data'][$i] = $row;
        }

        return $result;
    }

    /**
     * The note under a page with rows after it (`truncated`), naming the
     * --offset that reads them; null for the last page.
     *
     * @param array<mixed> $result
     */
    public static function moreRowsNote(array $result): ?string
    {
        if (($result['truncated'] ?? null) !== true) {
            return null;
        }
        $rows = is_array($result['data'] ?? null) ? count($result['data']) : 0;
        $offset = is_int($result['offset'] ?? null) ? $result['offset'] : 0;
        $limit = is_int($result['limit'] ?? null) ? $result['limit'] : $rows;
        $note = sprintf(
            'Note: more rows remain after rows %d-%d; --offset %d reads the next page',
            $offset + 1,
            $offset + $rows,
            $offset + $rows
        );
        if ($limit < ReportsController::BREAKDOWN_MAX_LIMIT) {
            $note .= sprintf(' (--limit takes up to %d)', ReportsController::BREAKDOWN_MAX_LIMIT);
        }

        return $note . '.';
    }
}
