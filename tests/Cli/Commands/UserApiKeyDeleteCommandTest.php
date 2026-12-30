<?php

declare(strict_types=1);

namespace Tests\Cli\Commands;

use P202Cli\ApiClient;
use P202Cli\Commands\BaseCommand;
use P202Cli\Commands\UserApiKeyDeleteCommand;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\TestCase;

/** user:apikey:delete names the key by itself or by its ref, as `p202 user apikey delete` does. */
class UserApiKeyDeleteCommandTest extends TestCase
{
    /** @var list<string> */
    private array $sent = [];

    private function tester(): CommandTester
    {
        $command = new UserApiKeyDeleteCommand();
        (new Application('test', '1.0'))->add($command);
        $sent = &$this->sent;
        $client = new class ($sent) extends ApiClient {
            /** @param list<string> $sent */
            public function __construct(private array &$sent)
            {
                parent::__construct('http://127.0.0.1:9', 'test-key');
            }

            public function delete(string $path): array
            {
                $this->sent[] = $path;

                return [];
            }
        };
        (new \ReflectionProperty(BaseCommand::class, 'client'))->setValue($command, $client);

        return new CommandTester($command);
    }

    public function testTheKeyOrItsRef(): void
    {
        $ref = str_repeat('0a', 32);
        self::assertSame(0, $this->tester()->execute(['user_id' => '1', '--ref' => $ref, '--force' => true]));
        self::assertSame(0, $this->tester()->execute(['user_id' => '1', 'api_key' => $ref, '--force' => true]));
        self::assertSame(["users/1/api-keys/by-ref/$ref", "users/1/api-keys/$ref"], $this->sent);
    }

    public function testNeitherBothOrAMalformedRefIsRefused(): void
    {
        $ref = str_repeat('0a', 32);
        foreach ([[], ['api_key' => 'k', '--ref' => $ref], ['api_key' => '']] as $input) {
            $tester = $this->tester();
            self::assertSame(1, $tester->execute(['user_id' => '1', '--force' => true] + $input));
            self::assertStringContainsString('Name the key once', $tester->getDisplay());
        }
        foreach ([strtoupper($ref), "$ref\n", substr($ref, 1), ''] as $bad) {
            $tester = $this->tester();
            self::assertSame(1, $tester->execute(['user_id' => '1', '--ref' => $bad, '--force' => true]));
            self::assertStringContainsString('--ref must be 64', $tester->getDisplay());
        }
        self::assertSame([], $this->sent);
    }
}
