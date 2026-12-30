<?php

declare(strict_types=1);

namespace Tests\Cli;

use Api\V3\Exception\ValidationException;
use P202Cli\ApiClient;
use P202Cli\Application;
use P202Cli\Commands\BaseCommand;
use P202Cli\OptionName;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\FakeMysqliConnection;
use Tests\TestCase;

/**
 * A generated <entity>:create refuses, before any request, a create without
 * a field its endpoint requires, and sends one without any other.
 *
 * text-ad:create required only the name, so a create without the headline,
 * description or display URL came back as the API's 422. What the API
 * requires is its controller's own refusal of an empty create (over a fake
 * connection: it refuses before a statement is prepared).
 */
final class CreateRequiresWhatTheApiRequiresTest extends TestCase
{
    /**
     * Required by the API and not yet by the command, which sends the create
     * to be refused there. Entries are only removed.
     */
    private const SENT_WITHOUT = ['landing-page:create' => ['landing_page_nickname']];

    /** @return array<string, array{string}> the commands CrudCommands generates */
    public static function generatedCreates(): array
    {
        $creates = [];
        foreach ((new Application())->all() as $name => $command) {
            if (str_ends_with($name, ':create') && (new \ReflectionClass($command))->isAnonymous()) {
                $creates[$name] = [$name];
            }
        }

        return $creates;
    }

    public function testTheGeneratedCreatesAreFound(): void
    {
        $names = array_keys(self::generatedCreates());

        self::assertGreaterThanOrEqual(7, count($names), 'every entity of Application::registerCrudCommands()');
        self::assertContains('text-ad:create', $names);
        self::assertSame([], array_diff(array_keys(self::SENT_WITHOUT), $names), 'SENT_WITHOUT names creates');
    }

    /** @dataProvider generatedCreates */
    public function testACreateIsRefusedWithoutARequiredFieldAndSentWithoutAnyOther(string $name): void
    {
        $command = (new Application())->find($name);
        $client = new class ('http://127.0.0.1:9', 'test-key') extends ApiClient {
            /** @var list<array{string, array<string, mixed>}> */
            public array $posts = [];

            public function post(string $path, array $body = []): array
            {
                $this->posts[] = [$path, $body];

                return ['data' => []];
            }
        };
        (new \ReflectionProperty(BaseCommand::class, 'client'))->setValue($command, $client);
        $options = array_diff(array_keys($command->getDefinition()->getOptions()), ['json']);
        $everyField = array_fill_keys(array_map(static fn (string $option): string => '--' . $option, $options), 'x');

        self::assertSame(Command::SUCCESS, (new CommandTester($command))->execute($everyField));
        self::assertCount(1, $client->posts, "$name with every field given is one POST");
        [$endpoint, $body] = $client->posts[0];
        $required = self::requiredByTheApi($endpoint);
        $known = self::SENT_WITHOUT[$name] ?? [];
        $unoffered = array_diff($required, array_keys($body));
        self::assertSame([], $unoffered, "$name has an option for every field POST /$endpoint requires");
        self::assertSame([], array_diff($known, $required), "SENT_WITHOUT lists only fields POST /$endpoint requires");

        foreach (array_keys($body) as $field) {
            $flag = OptionName::flag($field);
            $client->posts = [];
            $tester = new CommandTester($command);
            $status = $tester->execute(array_diff_key($everyField, [$flag => true]));

            if (in_array($field, $required, true) && !in_array($field, $known, true)) {
                self::assertSame(Command::FAILURE, $status, "POST /$endpoint requires $field: $name fails without it");
                self::assertStringContainsString('Missing required option: ' . $flag, $tester->getDisplay());
                self::assertSame([], $client->posts, "$name without $flag made no request");
                $help = $command->getDefinition()->getOption(OptionName::of($field))->getDescription();
                self::assertStringEndsWith(' (required)', $help, "$name --help marks $flag");
                continue;
            }
            $why = in_array($field, $known, true)
                ? "$name now requires $flag: remove it from SENT_WITHOUT"
                : "POST /$endpoint does not require $field, so $name without $flag is sent";
            self::assertSame(Command::SUCCESS, $status, $why);
            self::assertCount(1, $client->posts, $why);
        }
    }

    /**
     * The fields the endpoint's controller (api/v3/index.php's $crudMap) names in its refusal of a create with none.
     *
     * @return list<string>
     */
    private static function requiredByTheApi(string $endpoint): array
    {
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/api/v3/index.php');
        self::assertSame(1, preg_match('/\$crudMap = \[(.*?)\];/s', $index, $map), 'api/v3/index.php has a $crudMap');
        $entry = '/\'' . preg_quote($endpoint, '/') . '\'\s*=>\s*(\\\\Api\\\\V3\\\\Controllers\\\\\w+)::class/';
        self::assertSame(1, preg_match($entry, $map[1], $class), "\$crudMap serves /$endpoint");

        try {
            (new $class[1](new FakeMysqliConnection(), 1))->create([]);
        } catch (ValidationException $e) {
            $errors = $e->getFieldErrors();
            foreach ($errors as $field => $message) {
                self::assertSame("Field '$field' is required", $message);
            }

            return array_keys($errors);
        }
        self::fail("POST /$endpoint took a create with no fields");
    }
}
