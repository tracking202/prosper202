<?php

declare(strict_types=1);

namespace P202Cli\Commands;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class UserApiKeyDeleteCommand extends BaseCommand
{
    protected static $defaultName = 'user:apikey:delete';

    #[\Override]
    protected function configure(): void
    {
        parent::configure();
        $this->setDescription('Delete an API key')
            ->addArgument('user_id', InputArgument::REQUIRED, 'User ID')
            ->addArgument('api_key', InputArgument::OPTIONAL, 'The API key to delete, unless --ref names it')
            ->addOption(
                'ref',
                null,
                InputOption::VALUE_REQUIRED,
                'The key\'s ref, as user:apikey:list shows it, for a key you no longer have'
            )
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Skip confirmation prompt');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $userId = $input->getArgument('user_id');
        $apiKey = (string) $input->getArgument('api_key');
        $ref = $input->getOption('ref');
        if (($apiKey === '') === ($ref === null)) {
            throw new \RuntimeException('Name the key once: the API key itself, or --ref with the ref'
                . ' user:apikey:list shows for it.');
        }
        if ($ref !== null && preg_match('/^[0-9a-f]{64}$/D', $ref) !== 1) {
            throw new \RuntimeException('--ref must be 64 lower-case hex characters, as user:apikey:list shows it.');
        }

        $what = $ref !== null ? 'the API key with ref ' . $ref : 'API key ' . $apiKey;
        if (!$this->confirmDestructive($input, $output, sprintf('delete %s for user %s', $what, $userId))) {
            return Command::SUCCESS;
        }

        $this->client()->delete('users/' . $userId . '/api-keys/' . ($ref !== null ? 'by-ref/' . $ref : $apiKey));
        $output->writeln('<info>API key deleted.</info>');
        return Command::SUCCESS;
    }
}
