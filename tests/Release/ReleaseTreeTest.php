<?php

declare(strict_types=1);

namespace Tests\Release;

use P202Build\ReleaseTree;
use Tests\Support\ScratchDir;
use Tests\Support\SourceScan;
use Tests\TestCase;

/**
 * The release zip is extracted straight into the web root of hosts with no
 * terminal, so what it carries is decided by build/release-manifest.php and
 * enforced by build/scripts/release-tree.php. These tests hold the checker
 * itself to account: a classifier that passes everything, or a resolver that
 * exits before reporting, would let a broken or bloated zip ship green.
 */
final class ReleaseTreeTest extends TestCase
{
    private const REPO = __DIR__ . '/../..';

    /** @var list<string> */
    private array $tempDirs = [];

    public static function setUpBeforeClass(): void
    {
        require_once self::REPO . '/build/scripts/ReleaseTree.php';
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->removeTree($dir);
        }
        parent::tearDown();
    }

    public function testEveryTrackedTopLevelPathIsClassified(): void
    {
        if (!is_dir(self::REPO . '/.git') && !is_file(self::REPO . '/.git')) {
            self::markTestSkipped('not a git checkout');
        }
        [$status, $output] = $this->runCommand(
            [PHP_BINARY, self::REPO . '/build/scripts/release-tree.php', 'check-manifest']
        );

        self::assertSame(0, $status, "release-tree check-manifest reported problems:\n{$output}");
        self::assertStringContainsString('release-tree check-manifest: ok', $output);
    }

    public function testManifestShapeLoads(): void
    {
        $tree = ReleaseTree::load(self::REPO . '/build/release-manifest.php');

        // The app itself and its bundled dependencies must ship; tests must not.
        self::assertSame([], $tree->classify(['index.php', 'tracking202', 'vendor', 'tests']));
    }

    public function testUnclassifiedAndDoublyClassifiedEntriesAreReported(): void
    {
        $tree = new ReleaseTree($this->manifest(
            ship: ['index.php', 'docs*'],
            exclude: ['docs-internal', 'notes-*.md'],
        ));

        $problems = $tree->classify(['index.php', 'notes-1.md', 'docs-internal', 'surprise.md']);

        self::assertCount(2, $problems, implode("\n", $problems));
        self::assertStringContainsString("'docs-internal' matches both", $problems[0]);
        self::assertStringContainsString("'surprise.md' is not classified", $problems[1]);
    }

    public function testDotfilesNeedAnExplicitPattern(): void
    {
        // FNM_PERIOD: '*' must not quietly classify .env or .git-anything.
        $tree = new ReleaseTree($this->manifest(ship: ['*']));

        self::assertCount(1, $tree->classify(['.env']));
    }

    public function testCheckTrackedReportsPathsTheManifestMisspells(): void
    {
        $tree = new ReleaseTree($this->manifest(
            ship: ['202-config', 'go-cli'],
            keepOnly: ['go-cli' => ['dist'], 'go-ci' => ['dist']],
            excludeNested: ['202-config/PHPStan', '202-config/PHPstan'],
        ));

        $problems = $tree->checkTracked(['202-config/PHPStan/Rules/A.php', '202-config/x.php', 'go-cli/main.go']);

        self::assertCount(2, $problems, implode("\n", $problems));
        self::assertStringContainsString("'202-config/PHPstan'", $problems[0]);
        self::assertStringContainsString("'go-ci'", $problems[1]);
    }

    public function testPruneRefusesAnUnclassifiedTreeBeforeDeletingAnything(): void
    {
        $stage = $this->tree(['index.php' => '', 'tests/a.php' => '', 'new-thing.md' => '']);
        $tree = new ReleaseTree($this->manifest(ship: ['index.php'], exclude: ['tests']));

        $problems = $tree->prune($stage);

        self::assertCount(1, $problems);
        self::assertStringContainsString("'new-thing.md' is not classified", $problems[0]);
        self::assertFileExists("{$stage}/tests/a.php", 'prune deleted files although it refused the tree');
    }

    public function testPruneRemovesExactlyWhatTheManifestExcludes(): void
    {
        $stage = $this->tree([
            'index.php' => '',
            'task-plan-x.md' => '',
            'tests/a.php' => '',
            '202-config/connect.php' => '',
            '202-config/PHPStan/Rules/R.php' => '',
            '202-config/Messaging/CENTRAL-API.md' => '',
            '202-config/Messaging/MessagingClient.class.php' => '',
            'go-cli/main.go' => '',
            'go-cli/.ax-session/state' => '',
            'go-cli/dist/linux-amd64/p202' => 'bin',
            '.claude/settings.json' => '',
            '.claude/skills/onboard-prosper202/SKILL.md' => '',
            '.claude/skills/p202-verify/SKILL.md' => '',
        ]);
        $tree = new ReleaseTree($this->manifest(
            ship: ['index.php', '202-config', 'go-cli', '.claude'],
            exclude: ['tests', 'task-plan-*.md'],
            keepOnly: ['.claude' => ['skills'], '.claude/skills' => ['onboard-prosper202'], 'go-cli' => ['dist']],
            excludeNested: ['202-config/PHPStan', '202-config/Messaging/CENTRAL-API.md'],
        ));

        self::assertSame([], $tree->prune($stage));

        self::assertSame([
            '.claude/skills/onboard-prosper202/SKILL.md',
            '202-config/Messaging/MessagingClient.class.php',
            '202-config/connect.php',
            'go-cli/dist/linux-amd64/p202',
            'index.php',
        ], $this->files($stage));
    }

    /**
     * Git tracks tracking202/Redirect/ beside tracking202/redirect/. Staged on
     * a case-insensitive filesystem the two merge and the click endpoints land
     * in Redirect/, which a Linux host serves as 404s. A file that is in the
     * tree only under a different case must count as missing, on every OS.
     */
    public function testVerifyReportsTrackedFilesNotAtTheirExactPath(): void
    {
        $stage = $this->tree([
            'app/Redirect/Helper.php' => '',
            'app/Redirect/dl.php' => '',   // tracked as app/redirect/dl.php
            'app/index.php' => '',
        ]);
        $tree = new ReleaseTree($this->manifest(ship: ['app'], exclude: ['tests']));

        $problems = $tree->verify($stage, [
            'app/Redirect/Helper.php',
            'app/redirect/dl.php',
            'app/index.php',
            'tests/SomeTest.php',          // excluded: never expected in the tree
        ]);

        $paths = preg_grep('/^tracked file/', $problems);
        self::assertSame(
            ["tracked file 'app/redirect/dl.php' is not in the release tree at that exact path"
                . ' (built on a case-insensitive filesystem?)'],
            array_values($paths),
            implode("\n", $problems)
        );

        // A second verification in the same process reads the tree as it is
        // now, not the directory listings the first one cached: a file added
        // since is at its exact path.
        self::assertNotFalse(file_put_contents("{$stage}/app/added.php", ''));
        $problems = $tree->verify($stage, ['app/added.php']);
        self::assertSame([], array_values(preg_grep('/^tracked file/', $problems)), implode("\n", $problems));
    }

    public function testVerifyVendorAcceptsAMetapackageAndReportsAMissingPackage(): void
    {
        $classLoader = realpath(self::REPO . '/vendor/composer/ClassLoader.php');
        if ($classLoader === false) {
            self::markTestSkipped('vendor/composer/ClassLoader.php is not installed');
        }
        $lock = static fn (array $packages): string => json_encode(['packages' => $packages], JSON_THROW_ON_ERROR);
        // The shape `composer install` writes: a metapackage is installed with
        // no install_path, a provided name has no version of its own.
        $installed = "<?php return " . var_export([
            'root' => ['name' => 'acme/root', 'dev' => false],
            'versions' => [
                'acme/root' => ['pretty_version' => 'dev-main', 'install_path' => '/stage'],
                'acme/meta' => ['pretty_version' => '1.0.0', 'type' => 'metapackage', 'install_path' => null],
                'acme/lib' => [
                    'pretty_version' => '2.0.0', 'type' => 'library', 'install_path' => '/stage/vendor/acme/lib',
                ],
                'psr/log-implementation' => ['dev_requirement' => false, 'provided' => ['1.0']],
            ],
        ], true) . ";\n";
        $stage = $this->tree([
            'vendor/autoload.php' => "<?php\nrequire " . var_export($classLoader, true) . ";\n"
                . "return new \\Composer\\Autoload\\ClassLoader();\n",
            'vendor/composer/installed.php' => $installed,
            'vendor/acme/lib/.keep' => '',
            'composer.lock' => $lock([
                ['name' => 'acme/meta', 'version' => '1.0.0'],
                ['name' => 'acme/lib', 'version' => '2.0.0'],
                ['name' => 'acme/absent', 'version' => '3.0.0'],
            ]),
        ]);
        $tree = new ReleaseTree($this->manifest(ship: ['vendor', 'composer.lock']));

        $problems = preg_grep('/acme\//', $tree->verify($stage));

        self::assertSame(
            ['locked runtime package acme/absent 3.0.0 is not installed in vendor/'],
            array_values($problems),
            implode("\n", $tree->verify($stage))
        );
    }

    public function testVerifyReportsAVendorInstalledWithDevDependencies(): void
    {
        $classLoader = realpath(self::REPO . '/vendor/composer/ClassLoader.php');
        if ($classLoader === false) {
            self::markTestSkipped('vendor/composer/ClassLoader.php is not installed');
        }
        // What `composer install` without --no-dev records: the lock and the
        // tree agree, only the root's dev flag says the zip carries PHPUnit.
        $installed = "<?php return " . var_export([
            'root' => ['name' => 'acme/root', 'dev' => true],
            'versions' => [
                'acme/root' => ['pretty_version' => 'dev-main', 'install_path' => '/stage'],
                'acme/lib' => [
                    'pretty_version' => '2.0.0', 'type' => 'library', 'install_path' => '/stage/vendor/acme/lib',
                ],
            ],
        ], true) . ";\n";
        $stage = $this->tree([
            'vendor/autoload.php' => "<?php\nrequire " . var_export($classLoader, true) . ";\n"
                . "return new \\Composer\\Autoload\\ClassLoader();\n",
            'vendor/composer/installed.php' => $installed,
            'vendor/acme/lib/.keep' => '',
            'composer.lock' => json_encode(['packages' => [['name' => 'acme/lib', 'version' => '2.0.0']]], JSON_THROW_ON_ERROR),
        ]);
        $tree = new ReleaseTree($this->manifest(ship: ['vendor', 'composer.lock']));

        $problems = $tree->verify($stage);

        self::assertContains(
            'vendor/ was installed with dev dependencies; package with composer install --no-dev',
            $problems,
            implode("\n", $problems)
        );
        self::assertSame([], array_values(preg_grep('/^(locked|vendor\/ has)/', $problems)), implode("\n", $problems));
    }

    public function testVendorCommandHoldsAnAppDirectoryToTheLockItIsGiven(): void
    {
        $classLoader = realpath(self::REPO . '/vendor/composer/ClassLoader.php');
        if ($classLoader === false) {
            self::markTestSkipped('vendor/composer/ClassLoader.php is not installed');
        }
        // The Docker Image workflow's call: the image's docroot and the
        // checkout's lock. The docroot's own lock is not the one read.
        $lock = static fn (string $version): string
            => json_encode(['packages' => [['name' => 'acme/lib', 'version' => $version]]], JSON_THROW_ON_ERROR);
        $app = $this->tree([
            'vendor/autoload.php' => "<?php\nrequire " . var_export($classLoader, true) . ";\n"
                . "return new \\Composer\\Autoload\\ClassLoader();\n",
            'vendor/composer/installed.php' => "<?php return " . var_export([
                'root' => ['name' => 'acme/root', 'dev' => false],
                'versions' => [
                    'acme/root' => ['pretty_version' => 'dev-main', 'install_path' => '/app'],
                    'acme/lib' => [
                        'pretty_version' => '2.1.0', 'type' => 'library', 'install_path' => '/app/vendor/acme/lib',
                    ],
                ],
            ], true) . ";\n",
            'vendor/acme/lib/.keep' => '',
            'composer.lock' => $lock('2.1.0'),
        ]);
        $locks = $this->tree(['matching.lock' => $lock('2.1.0'), 'differing.lock' => $lock('2.0.0')]);
        $script = self::REPO . '/build/scripts/release-tree.php';

        [$status, $output] = $this->runCommand([PHP_BINARY, $script, 'vendor', $app, "{$locks}/differing.lock"]);
        self::assertSame(1, $status, $output);
        self::assertStringContainsString('vendor/ has acme/lib 2.1.0 but composer.lock pins 2.0.0', $output);

        [$status, $output] = $this->runCommand([PHP_BINARY, $script, 'vendor', $app, "{$locks}/matching.lock"]);
        self::assertSame(0, $status, $output);
        self::assertStringContainsString('release-tree vendor: ok', $output);

        [$status, $output] = $this->runCommand([PHP_BINARY, $script, 'vendor', $app]);
        self::assertSame(2, $status, $output);
        self::assertStringContainsString('usage: release-tree.php vendor', $output);
    }

    public function testVerifyReportsGoBinariesThatAreMissingEmptyOrNotExecutable(): void
    {
        $stage = $this->tree([
            'go-cli/dist/linux-amd64/p202' => 'ELF',
            'go-cli/dist/linux-arm64/p202' => '',            // built, but zero bytes
            'go-cli/dist/darwin-amd64/p202' => 'MACH-O',     // built without +x
            'go-cli/dist/windows-amd64/p202.exe' => 'MZ',    // Windows has no execute bit
            // darwin-arm64 was never built
        ]);
        self::assertTrue(chmod("{$stage}/go-cli/dist/linux-amd64/p202", 0o755));
        self::assertTrue(chmod("{$stage}/go-cli/dist/linux-arm64/p202", 0o755));
        self::assertTrue(chmod("{$stage}/go-cli/dist/darwin-amd64/p202", 0o644));
        self::assertTrue(chmod("{$stage}/go-cli/dist/windows-amd64/p202.exe", 0o644));
        $tree = new ReleaseTree($this->manifest(ship: ['go-cli'], goBinaries: [
            'go-cli/dist/linux-amd64/p202',
            'go-cli/dist/linux-arm64/p202',
            'go-cli/dist/darwin-amd64/p202',
            'go-cli/dist/darwin-arm64/p202',
            'go-cli/dist/windows-amd64/p202.exe',
        ]));

        $problems = $tree->verify($stage);

        self::assertSame(
            [
                "Go CLI binary 'go-cli/dist/linux-arm64/p202' is missing or empty",
                "Go CLI binary 'go-cli/dist/darwin-amd64/p202' is not executable",
                "Go CLI binary 'go-cli/dist/darwin-arm64/p202' is missing or empty",
            ],
            array_values(preg_grep('/^Go CLI binary/', $problems)),
            implode("\n", $problems)
        );
    }

    public function testVerifyReportsGroupOrWorldWritableFilesAndDirectories(): void
    {
        $stage = $this->tree([
            'app/index.php' => '<?php',
            'app/lib/helper.php' => '<?php',
            'app/upload/.keep' => '',
        ]);
        self::assertTrue(chmod("{$stage}/app/index.php", 0o644));
        self::assertTrue(chmod("{$stage}/app/lib/helper.php", 0o664));   // group-writable file
        self::assertTrue(chmod("{$stage}/app/upload", 0o777));            // world-writable directory
        $tree = new ReleaseTree($this->manifest(ship: ['app']));

        $problems = $tree->verify($stage);

        self::assertSame(
            [
                "'app/lib/helper.php' is group- or world-writable (664); shared hosts running suPHP answer 500 for it",
                "'app/upload' is group- or world-writable (777); shared hosts running suPHP answer 500 for it",
            ],
            array_values(preg_grep('/writable/', $problems)),
            implode("\n", $problems)
        );

        // Fixed, the same tree is clean.
        self::assertTrue(chmod("{$stage}/app/lib/helper.php", 0o644));
        self::assertTrue(chmod("{$stage}/app/upload", 0o755));
        self::assertSame([], array_values(preg_grep('/writable/', $tree->verify($stage))));
    }

    /**
     * The pull request's half of verify()'s reference check: a wrong import
     * in a file that ships is named, a class only an unshipped file declares
     * does not resolve, and what does not ship is not read.
     */
    public function testCheckReferencesReadsACheckoutAsTheReleaseItWouldMake(): void
    {
        $classLoader = realpath(self::REPO . '/vendor/composer/ClassLoader.php');
        if ($classLoader === false) {
            self::markTestSkipped('vendor/composer/ClassLoader.php is not installed');
        }
        $files = [
            'app/Http/Refused.php' => "<?php\nnamespace App\\Http;\nclass Refused extends \\Exception {}\n",
            'app/right.php' => "<?php\nuse App\\Http\\Refused;\nuse Lib\\Thing;\n",
            'app/wrong.php' => "<?php\nuse App\\Errors\\Refused;\ntry {} catch (Refused) {}\n",
            'app/dev.php' => "<?php\nuse App\\Dev\\Tool;\n",
            'app/Dev/Tool.php' => "<?php\nnamespace App\\Dev;\nfinal class Tool {}\n",
            'tests/T.php' => "<?php\nuse Nowhere\\AtAll;\n",
        ];
        $root = $this->tree($files + [
            'vendor/lib/Thing.php' => "<?php\nnamespace Lib;\nfinal class Thing {}\n",
            'vendor/autoload.php' => "<?php\n"
                . "if (!class_exists(\\Composer\\Autoload\\ClassLoader::class, false)) {\n"
                . '    require ' . var_export($classLoader, true) . ";\n}\n"
                . "\$loader = new \\Composer\\Autoload\\ClassLoader();\n"
                . "\$loader->setPsr4('App\\\\', dirname(__DIR__) . '/app');\n"
                . "\$loader->setPsr4('Lib\\\\', __DIR__ . '/lib');\n"
                . "return \$loader;\n",
        ]);
        $tree = new ReleaseTree($this->manifest(ship: ['app', 'vendor'], exclude: ['tests'], excludeNested: ['app/Dev']));

        $problems = $tree->checkReferences($root, array_keys($files));

        $named = [];
        foreach ($problems as $problem) {
            self::assertSame(1, preg_match("/^'([^']+)' \\(referenced at ([^)]+)\\)/", $problem, $m), $problem);
            $named[$m[1]] = $m[2];
        }
        self::assertSame(['App\\Dev\\Tool' => 'app/dev.php:2', 'App\\Errors\\Refused' => 'app/wrong.php:2'], $named);

        self::assertTrue(unlink("{$root}/vendor/autoload.php"));
        self::assertSame(
            ['vendor/autoload.php is missing; run composer install --no-dev first'],
            $tree->checkReferences($root, array_keys($files))
        );
    }

    public function testShipsFollowsTheSameRulesAsPrune(): void
    {
        $tree = new ReleaseTree($this->manifest(
            ship: ['202-config', 'go-cli', '.claude'],
            exclude: ['tests'],
            keepOnly: ['.claude' => ['skills'], '.claude/skills' => ['onboard-prosper202'], 'go-cli' => ['dist']],
            excludeNested: ['202-config/PHPStan'],
        ));

        self::assertTrue($tree->ships('202-config/connect.php'));
        self::assertTrue($tree->ships('.claude/skills/onboard-prosper202/SKILL.md'));
        self::assertFalse($tree->ships('tests/A.php'));
        self::assertFalse($tree->ships('202-config/PHPStan/Rules/R.php'));
        self::assertFalse($tree->ships('go-cli/main.go'));
        self::assertFalse($tree->ships('.claude/skills/p202-verify/SKILL.md'));
        self::assertFalse($tree->ships('unlisted.md'));
    }

    public function testGa4ReconciliationRunsFromTheReleasedTree(): void
    {
        $tree = ReleaseTree::load(self::REPO . '/build/release-manifest.php');
        $command = 'bin/reconcile-ga4-refund.php';
        self::assertTrue($tree->ships($command));
        [$status, $output] = $this->runCommand([PHP_BINARY, self::REPO . '/' . $command]);
        self::assertSame(2, $status);
        self::assertStringContainsString('php ' . $command . ' initialize', $output);
    }

    public function testTheReleaseShipsTheSkillsItsCommandsAreReadWith(): void
    {
        $tree = ReleaseTree::load(self::REPO . '/build/release-manifest.php');

        // `p202 autopilot suggest` is read through this skill; left out, an
        // unpacked release has the command and not the review it is for.
        self::assertTrue($tree->ships('.claude/skills/autopilot-review-with-prosper202/SKILL.md'));
        self::assertTrue($tree->ships('.claude/skills/onboard-prosper202/SKILL.md'));
        self::assertFalse($tree->ships('.claude/skills/p202-verify/SKILL.md'));
    }

    public function testReferencesInFindsImportsAndQualifiedNames(): void
    {
        $code = <<<'PHP'
            <?php
            namespace App;

            use Vendor\Pkg\Thing;
            use Vendor\Pkg\Other as Alias;
            use Group\Pre\{A, B as BAlias, function helper, const LIMIT,};
            use function Fn\Space\call;
            use const Const\Space\MAX;

            #[\Attr\Marker(1)]
            #[Local\Attr]
            final class C
            {
                use SomeTrait;

                public function f(\Hint\Type $t, Thing\Sub $s): void
                {
                    $x = new \Made\Here(1);
                    \Static\Call::go();
                    \Ns\fn_call();
                    // Qualified names resolve through the imports (first
                    // segment) or under the namespace, as PHP resolves them.
                    Alias\Deep::y();
                    new BAlias\Made();
                    Local\Made::z();
                    Local\fn_call();
                    namespace\Rel\Name::q();
                    $cb = function () use ($x) { return $x; };
                    // Positions only a class can fill, and the ones a
                    // namespaced constant could: the resolver may answer the
                    // latter with defined(), never the former.
                    $ok = $x instanceof \Is\Inst;
                    try {
                    } catch (\Err\Kind $e) {
                    }
                    echo \Consts\VALUE, Thing\SUB_CONST;
                }
            }

            final class D extends \Base\Parents implements \Iface\One, \Iface\Two
            {
            }
            PHP;

        $refs = array_map(static fn (array $r): string => "{$r[1]} {$r[0]}", ReleaseTree::referencesIn($code));
        sort($refs);

        self::assertSame([
            'class App\Local\Attr',
            'class App\Local\Made',
            'class App\Rel\Name',
            'class Attr\Marker',
            'class Base\Parents',
            'class Group\Pre\B\Made',
            'class Iface\One',
            'class Is\Inst',
            'class Made\Here',
            'class Static\Call',
            'class Vendor\Pkg\Other\Deep',
            'const Const\Space\MAX',
            'const Group\Pre\LIMIT',
            'function App\Local\fn_call',
            'function Fn\Space\call',
            'function Group\Pre\helper',
            'function Ns\fn_call',
            'import Group\Pre\A',
            'import Group\Pre\B',
            'import Vendor\Pkg\Other',
            'import Vendor\Pkg\Thing',
            'name Consts\VALUE',
            'name Err\Kind',
            'name Hint\Type',
            'name Iface\Two',
            'name Vendor\Pkg\Thing\SUB_CONST',
            'name Vendor\Pkg\Thing\Sub',
        ], $refs);
    }

    public function testQualifiedNamesResolveInTheNamespaceThatWritesThem(): void
    {
        $code = <<<'PHP'
            <?php
            namespace {
                use A\B;
                B\C::x();
                Foo\Bar::y();
            }
            namespace Q {
                B\C::x();
                Foo\Bar::y();
            }
            PHP;

        $refs = array_map(static fn (array $r): string => "{$r[1]} {$r[0]}", ReleaseTree::referencesIn($code));
        sort($refs);

        // The global block's import does not reach Q, where B\C is Q\B\C.
        self::assertSame([
            'class A\B\C',
            'class Foo\Bar',
            'class Q\B\C',
            'class Q\Foo\Bar',
            'import A\B',
        ], $refs);
    }

    public function testDeclarationsInFindsEveryKindAndSkipsClassConstants(): void
    {
        $code = <<<'PHP'
            <?php
            namespace A\B;
            final class C {}
            interface I {}
            trait T {}
            enum E: string {}
            readonly class R {}
            $x = C::class;
            $y = new class {};
            PHP;

        self::assertSame(
            ['A\B\C', 'A\B\I', 'A\B\T', 'A\B\E', 'A\B\R'],
            ReleaseTree::declarationsIn($code)
        );
        self::assertSame(
            ['G', 'N\In'],
            ReleaseTree::declarationsIn("<?php\nclass G {}\nnamespace N { class In {} }\n")
        );
    }

    public function testTraitUseInsideABracketedNamespaceIsNotAnImport(): void
    {
        $code = <<<'PHP'
            <?php
            namespace App {
                use Real\Import;
                class C { use Trait\NotImport; }
            }
            PHP;

        $refs = array_map(static fn (array $r): string => "{$r[1]} {$r[0]}", ReleaseTree::referencesIn($code));

        // The trait is a class the file needs, named relative to App; it is
        // not an import, so it does not become an alias for later names.
        self::assertSame(['import Real\Import', 'class App\Trait\NotImport'], $refs);
    }

    /**
     * Runs the real child process. A shipped class file that includes the
     * bootstrap exits the process when loaded; the resolver once did exactly
     * that and reported nothing, so it must locate files without loading them.
     */
    public function testVerifyReportsNamesTheShippedAutoloaderCannotResolve(): void
    {
        $classLoader = realpath(self::REPO . '/vendor/composer/ClassLoader.php');
        if ($classLoader === false) {
            self::markTestSkipped('vendor/composer/ClassLoader.php is not installed');
        }
        $stage = $this->tree([
            'vendor/autoload.php' => "<?php\n"
                . "if (!class_exists(\\Composer\\Autoload\\ClassLoader::class, false)) {\n"
                . '    require ' . var_export($classLoader, true) . ";\n"
                . "}\n"
                . "\$loader = new \\Composer\\Autoload\\ClassLoader();\n"
                . "\$loader->addPsr4('App\\\\', dirname(__DIR__) . '/src/');\n"
                . "\$loader->addPsr4('Acme\\\\', __DIR__ . '/acme/src/');\n"
                . "\$loader->addPsr4('Lib\\\\', __DIR__ . '/lib/src/');\n"
                . "\$loader->register();\n"
                . "define('Trap\\\\Thing', 1);\n"   // a namespaced constant, as a package's files autoload might define
                . "return \$loader;\n",
            'src/Present.php' => "<?php\nnamespace App;\nfinal class Present {}\n",
            'src/Bootstraps.php' => "<?php\nexit(0);\n",
            'index.php' => "<?php\n"
                . "use App\\Present;\n"
                . "use App\\Bootstraps;\n"
                . "use App\\Missing;\n"
                . "use Gone\\Package\\Thing;\n"
                . "new \\Tolerated\\Legacy();\n"
                . "new \\Trap\\Thing();\n"      // a class; the constant of that name is no answer
                . "echo \\Trap\\Thing;\n",      // the constant itself, which is defined
            // A namespace import is not a missing class; the class it prefixes
            // is checked where it is written, resolved through the import.
            // (Lib\Sub is a directory under a PSR-4 root that the fixture's
            // classmap does not list; the real build's optimized classmap
            // would, so both routes to "this is a namespace" are exercised.)
            'prefixed.php' => "<?php\n"
                . "namespace Site;\n"
                . "use Lib\\Sub;\n"
                . "use App as Application;\n"
                . "new Sub\\Gadget();\n"
                . "Application\\Present::class;\n"
                . "Local\\Nowhere::run();\n",
            'vendor/lib/src/Sub/Gadget.php' => "<?php\nnamespace Lib\\Sub;\nfinal class Gadget {}\n",
            'bin/tool' => "#!/usr/bin/env php\n<?php\n\\Cli\\Absent::run();\n",
            // A vendor class only the autoloader can answer for. PSR-4 maps
            // Acme\\ to vendor/acme/src/ but the file is in Src/: on a
            // case-insensitive disk (macOS) is_file() finds it anyway; Linux
            // does not, so the verifier must not either.
            'vendor/acme/Src/Widget.php' => "<?php\nnamespace Acme;\nfinal class Widget {}\n",
            'case.php' => "<?php\nuse Acme\\Widget;\n",
            // Declared in the shipped tree but in no PSR-4 directory, like the
            // page controllers beside their pages: present, so resolved.
            'pages/controller.php' => "<?php\nnamespace App\\Pages;\nfinal class Controller {}\n",
            'page.php' => "<?php\nrequire_once __DIR__ . '/pages/controller.php';\nnew \\App\\Pages\\Controller();\n",
        ]);
        $tree = new ReleaseTree($this->manifest(
            ship: ['index.php', 'src', 'vendor', 'bin', 'case.php', 'pages', 'page.php', 'prefixed.php'],
            knownUnresolved: ['Tolerated\Legacy' => 'test', 'Long\Fixed' => 'test'],
        ));

        $problems = $tree->verify($stage);

        self::assertSame([], preg_grep('/did not finish/', $problems), implode("\n", $problems));
        $unresolved = [];
        foreach ($problems as $problem) {
            $pattern = "/^'([^']+)' \\(referenced at ([^)]+)\\) is not declared in the shipped code/";
            if (preg_match($pattern, $problem, $m) === 1) {
                $unresolved[$m[1]] = $m[2];
            }
        }
        ksort($unresolved);
        self::assertSame([
            'Acme\Widget' => 'case.php:2',
            'App\Missing' => 'index.php:4',
            'Cli\Absent' => 'bin/tool:3',
            'Gone\Package\Thing' => 'index.php:5',
            'Site\Local\Nowhere' => 'prefixed.php:7',
            'Trap\Thing' => 'index.php:7',
        ], $unresolved);
        self::assertNotEmpty(
            preg_grep("/'known_unresolved' lists 'Long\\\\Fixed', which no longer fails to resolve/", $problems),
            'a stale known_unresolved entry must be reported so the list shrinks'
        );
    }

    /**
     * @param list<string> $ship
     * @param list<string> $exclude
     * @param array<string, list<string>> $keepOnly
     * @param list<string> $excludeNested
     * @param array<string, string> $knownUnresolved
     * @return array{
     *     ship: list<string>,
     *     exclude: list<string>,
     *     keep_only: array<string, list<string>>,
     *     exclude_nested: list<string>,
     *     go_binaries: list<string>,
     *     known_unresolved: array<string, string>
     * }
     */
    private function manifest(
        array $ship = [],
        array $exclude = [],
        array $keepOnly = [],
        array $excludeNested = [],
        array $knownUnresolved = [],
        array $goBinaries = [],
    ): array {
        return [
            'ship' => $ship,
            'exclude' => $exclude,
            'keep_only' => $keepOnly,
            'exclude_nested' => $excludeNested,
            'go_binaries' => $goBinaries,
            'known_unresolved' => $knownUnresolved,
        ];
    }

    /** @param array<string, string> $files relative path => contents */
    private function tree(array $files): string
    {
        $root = sys_get_temp_dir() . '/p202-release-tree-' . bin2hex(random_bytes(6));
        $this->tempDirs[] = $root;
        foreach ($files as $path => $contents) {
            $full = "{$root}/{$path}";
            if (!is_dir(dirname($full)) && !mkdir(dirname($full), 0755, true)) {
                self::fail("cannot create " . dirname($full));
            }
            if (file_put_contents($full, $contents) === false) {
                self::fail("cannot write {$full}");
            }
        }
        if (!is_dir($root) && !mkdir($root, 0755, true)) {
            self::fail("cannot create {$root}");
        }

        return $root;
    }

    /** @return list<string> */
    private function files(string $root): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            $files[] = substr($file->getPathname(), strlen($root) + 1);
        }
        sort($files);

        return $files;
    }

    /**
     * verify() runs when a release is built, after the tag: a class name that
     * resolves to nothing passed every pull request (PHPStan ignores
     * class.notFound) and stopped the build. This asks it of the app's own
     * classes; a vendor class still waits for the build.
     */
    public function testTheAppsOwnClassNamesResolve(): void
    {
        $code = [];
        foreach (['202-account', '202-config', '202-cronjobs', 'api', 'cli', 'tracking202'] as $dir) {
            $files = new \RecursiveIteratorIterator(SourceScan::tree(self::REPO . '/' . $dir));
            foreach ($files as $file) {
                if ($file->getExtension() === 'php') {
                    $code[substr($file->getPathname(), strlen(self::REPO) + 1)] = (string) file_get_contents($file->getPathname());
                }
            }
        }
        self::assertGreaterThan(800, count($code));

        self::assertSame([], self::unresolvedOwnNames($code));

        // The spellings it refuses, and the namespace import it allows.
        $class = "<?php\nnamespace Api\\V3;\nclass HttpException {}\n";
        $spellings = [
            "use Api\\V3\\Exception\\HttpException;" => 'Api\V3\Exception\HttpException',
            "try { f(); } catch (\\Api\\V3\\Nope \$e) {}" => 'Api\V3\Nope',
            "new \\Prosper202\\Gone();" => 'Prosper202\Gone',
            "use Api\\V3\\HttpException; use Api\\V3; use Vendor\\Thing;" => null,
        ];
        foreach ($spellings as $line => $name) {
            $found = self::unresolvedOwnNames(['a.php' => $class, 'b.php' => "<?php\n$line\n"]);
            self::assertSame($name === null ? [] : [$name], array_keys($found), $line);
        }
    }

    /**
     * @param array<string, string> $code path => source
     * @return array<string, string> name => first site
     */
    private static function unresolvedOwnNames(array $code): array
    {
        $known = [];
        foreach ($code as $source) {
            foreach (ReleaseTree::declarationsIn($source) as $name) {
                $parts = explode('\\', strtolower($name));
                $known[implode('\\', $parts)] = 'class';
                while (array_pop($parts) !== null && $parts !== []) {
                    $known[implode('\\', $parts)] ??= 'namespace';
                }
            }
        }
        $unresolved = [];
        foreach ($code as $path => $source) {
            foreach (ReleaseTree::referencesIn($source) as [$name, $kind, $line]) {
                if (!preg_match('/^(Api|Prosper202)\\\\/', $name) || $kind === 'function' || $kind === 'const') {
                    continue;
                }
                $is = $known[strtolower($name)] ?? null;
                if ($is === null || ($is === 'namespace' && $kind !== 'import')) {
                    $unresolved[$name] ??= "$path:$line";
                }
            }
        }

        return $unresolved;
    }

    private function removeTree(string $path): void
    {
        ScratchDir::remove($path);
    }

    /**
     * @param list<string> $command
     * @return array{0: int, 1: string}
     */
    private function runCommand(array $command): array
    {
        $log = tempnam(sys_get_temp_dir(), 'p202-release-tree-test-');
        self::assertIsString($log);
        $process = proc_open($command, [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes);
        self::assertIsResource($process);
        $status = proc_close($process);
        $output = (string) file_get_contents($log);
        unlink($log);

        return [$status, $output];
    }
}
