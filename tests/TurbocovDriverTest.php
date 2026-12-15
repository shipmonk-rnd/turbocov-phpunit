<?php declare(strict_types = 1);

namespace ShipMonk\Turbocov;

use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use turbocov\CannotCollectException;
use function array_map;
use function escapeshellarg;
use function exec;
use function file_get_contents;
use function function_exists;
use function implode;
use function is_file;
use function json_decode;
use function mkdir;
use function preg_match_all;
use function rmdir;
use function sys_get_temp_dir;
use function tempnam;
use function uniqid;
use function unlink;
use const PHP_BINARY;
use const PREG_SET_ORDER;

final class TurbocovDriverTest extends TestCase
{

    private const string PROJECT = __DIR__ . '/_fixtures/project';

    private const string BRANCHES = __DIR__ . '/_fixtures/branches';

    private const array PROJECT_LINE_COUNTS = [
        'Calculator.php' => [
            8 => 2, // add(), two tests
            10 => 2,
            13 => 1, // divide(), a test in a separate process
            15 => 1,
            16 => 0,
            19 => 1,
            22 => 0, // neverCalled()
            24 => 0,
        ],
        'Untouched.php' => [ // no test loads this file
            8 => 0,
            10 => 0,
        ],
    ];

    public function testCoverageOfProject(): void
    {
        $clover = $this->runProjectWithCoverage([], []);

        self::assertSame(self::PROJECT_LINE_COUNTS, $this->readLineCounts($clover));
    }

    public function testRunStopsWhenCollectPathsAreNotSet(): void
    {
        [$exitCode, $output] = $this->runPhp([
            __DIR__ . '/../vendor/bin/phpunit',
            '--configuration',
            self::PROJECT . '/phpunit.xml',
            '--cache-directory',
            sys_get_temp_dir() . '/turbocov-phpunit-cache',
            '--coverage-text',
        ]);

        self::assertNotSame(0, $exitCode, $output);
        self::assertStringContainsString('turbocov cannot collect coverage: turbocov.collect_paths is not set', $output);
        self::assertStringNotContainsString('OK (', $output);
    }

    /**
     * @throws CannotCollectException
     * @throws TurbocovNotLoadedException
     */
    public function testConstructorThrowsWhenCollectPathsAreNotSet(): void
    {
        $this->expectException(CannotCollectException::class);
        $this->expectExceptionMessage('turbocov cannot collect coverage: turbocov.collect_paths is not set');

        new TurbocovDriver();
    }

    public function testConstructorThrowsWhenExtensionIsNotLoaded(): void
    {
        $code = <<<'PHP'
            require $argv[1];

            try {
                new ShipMonk\Turbocov\TurbocovDriver();
            } catch (Throwable $e) {
                echo $e::class, ': ', $e->getMessage();
            }
            PHP;

        // -n starts PHP without any ini file, thus without the extension
        [$exitCode, $output] = $this->runPhp(['-n', '-r', $code, __DIR__ . '/../vendor/autoload.php']);

        self::assertSame(0, $exitCode, $output);
        self::assertStringStartsWith(TurbocovNotLoadedException::class . ': The turbocov extension is not loaded. Install it with "pie install shipmonk/turbocov".', $output);
    }

    #[RequiresFunction('turbocov\stop_with_branches')]
    public function testBranchSettingDoesNotChangeLineCoverage(): void
    {
        $clover = $this->runProjectWithCoverage(['-d', 'turbocov.branches=1'], []);

        self::assertSame(self::PROJECT_LINE_COUNTS, $this->readLineCounts($clover));
        self::assertSame(['Calculator.php' => [0, 0], 'Untouched.php' => [0, 0]], $this->readBranchCounts($clover));
    }

    #[RequiresFunction('turbocov\stop_with_branches')]
    public function testBranchCoverageOfProject(): void
    {
        $clover = $this->runProjectWithCoverage(['-d', 'turbocov.branches=1'], ['--branch-coverage']);

        self::assertSame(self::PROJECT_LINE_COUNTS, $this->readLineCounts($clover));
        self::assertSame(
            [
                'Calculator.php' => [5, 3], // add() 1 of 1, divide() 2 of 3 in a separate process, neverCalled() 0 of 1
                'Untouched.php' => [0, 0], // php-code-coverage has no branches for a file that no test loads
            ],
            $this->readBranchCounts($clover),
        );
    }

    #[RequiresFunction('turbocov\stop_with_branches')]
    public function testBranchCoverageWhenFirstTestOfFunctionIsDiscarded(): void
    {
        // The driver gives the branches that did not run only in the first test of a function.
        // PHPUnit discards the coverage of that test here, and php-code-coverage must still know these branches.
        $clover = $this->runProjectWithCoverage(
            ['-d', 'turbocov.branches=1'],
            ['--branch-coverage', '--testsuite', 'discarded'],
            'Tests: 2, Assertions: 1, Incomplete: 1.',
        );

        self::assertSame(
            [
                'Calculator.php' => [
                    8 => 0,
                    10 => 0,
                    13 => 1, // divide(): two tests ran it, the coverage of one is discarded
                    15 => 1,
                    16 => 0,
                    19 => 1,
                    22 => 0,
                    24 => 0,
                ],
                'Untouched.php' => self::PROJECT_LINE_COUNTS['Untouched.php'],
            ],
            $this->readLineCounts($clover),
        );
        self::assertSame(
            [
                'Calculator.php' => [5, 2], // add() 0 of 1, divide() 2 of 3, neverCalled() 0 of 1
                'Untouched.php' => [0, 0],
            ],
            $this->readBranchCounts($clover),
        );
    }

    #[RequiresFunction('turbocov\stop_with_branches')]
    public function testRunStopsWhenBranchCoverageIsRequestedWithoutBranchSetting(): void
    {
        [$exitCode, $output] = $this->runProject(['-d', 'turbocov.branches=0'], ['--branch-coverage', '--coverage-text']);

        self::assertNotSame(0, $exitCode, $output);
        self::assertStringContainsString('turbocov cannot collect branches: turbocov.branches is 0. Start PHP with turbocov.branches=1.', $output);
        self::assertStringNotContainsString('OK (', $output);
    }

    public function testRunStopsWhenBranchCoverageIsRequestedWithoutBranchMode(): void
    {
        if (function_exists('turbocov\stop_with_branches')) {
            self::markTestSkipped('The turbocov extension has the branch mode');
        }

        [$exitCode, $output] = $this->runProject([], ['--branch-coverage', '--coverage-text']);

        self::assertNotSame(0, $exitCode, $output);
        self::assertMatchesRegularExpression('~turbocov cannot collect branches: turbocov \S+ has no branch mode~', $output);
        self::assertStringNotContainsString('OK (', $output);
    }

    #[TestWith(['0'])]
    #[TestWith(['1'])]
    public function testRunStopsWhenPathCoverageIsRequested(string $branchSetting): void
    {
        [$exitCode, $output] = $this->runProject(['-d', "turbocov.branches={$branchSetting}"], ['--path-coverage', '--coverage-text']);

        self::assertNotSame(0, $exitCode, $output);
        self::assertMatchesRegularExpression('~turbocov \S+ does not support path coverage~', $output);
        self::assertStringNotContainsString('OK (', $output);
    }

    #[RequiresFunction('turbocov\stop_with_branches')]
    public function testStopGivesAllBranchesOfNewFile(): void
    {
        $functions = $this->runDriverWithBranches(self::BRANCHES, <<<'PHP'
            $driver->start();
            require $argv[2];
            echo json_encode($driver->stop()->functionCoverage());
            PHP, self::BRANCHES . '/Greeter.php');

        self::assertSame(
            [
                self::BRANCHES . '/Greeter.php' => [
                    '{main}' => self::branches([[28, 28, 1], [29, 29, 1], [31, 31, 1]]),
                    'Fixture\sign' => self::branches([[7, 7, 1], [8, 8, 0], [11, 11, 1]]),
                    'Fixture\Greeter->greet' => self::branches([[19, 19, 0], [20, 20, 0], [23, 23, 0]]), // did not run
                ],
            ],
            $functions,
        );
    }

    #[RequiresFunction('turbocov\stop_with_branches')]
    public function testStopGivesFunctionNamesOfPhpCodeCoverage(): void
    {
        $names = $this->runDriverWithBranches(self::BRANCHES, <<<'PHP'
            $driver->start();
            require $argv[2];
            echo json_encode(array_keys($driver->stop()->functionCoverage()[$argv[2]]));
            PHP, self::BRANCHES . '/Names.php');

        self::assertSame(
            [
                '{main}',
                'Fixture\Names->create', // php-code-coverage finds a method by "Class->method", also a static one
                'Fixture\Names->increment',
                '{closure:Fixture\Names::increment():17}', // not a method: the name of turbocov stays
            ],
            $names,
        );
    }

    #[RequiresFunction('turbocov\stop_with_branches')]
    public function testStopGivesOnlyBranchesThatRanForKnownFile(): void
    {
        $functions = $this->runDriverWithBranches(self::BRANCHES, <<<'PHP'
            $driver->start();
            require $argv[2];
            $driver->stop();

            $driver->start();
            (new Fixture\Greeter())->greet('Jan');
            echo json_encode($driver->stop()->functionCoverage());
            PHP, self::BRANCHES . '/Greeter.php');

        self::assertSame(
            [
                self::BRANCHES . '/Greeter.php' => [
                    'Fixture\Greeter->greet' => self::branches([0 => [19, 19, 1], 2 => [23, 23, 1]]),
                ],
            ],
            $functions,
        );
    }

    #[RequiresFunction('turbocov\stop_with_branches')]
    public function testStopGivesAllBranchesOfNewFunctionInKnownFile(): void
    {
        $directory = sys_get_temp_dir() . '/' . uniqid('turbocov-phpunit-', true);
        mkdir($directory);

        try {
            // PHP compiles the changed file again, and turbocov names its new code "{main}#2"
            $functions = $this->runDriverWithBranches($directory, <<<'PHP'
                $file = $argv[2] . '/changes.php';

                file_put_contents($file, "<?php\n\nreturn 1;\n");
                $driver->start();
                require $file;
                $driver->stop();

                file_put_contents($file, "<?php\n\nif (\$argc > 0) {\n    return 1;\n}\n\nreturn 2;\n");
                $driver->start();
                require $file;
                echo json_encode($driver->stop()->functionCoverage());
                PHP, $directory);

            self::assertSame(
                [
                    $directory . '/changes.php' => [
                        '{main}#2' => self::branches([[3, 3, 1], [4, 4, 1], [7, 7, 0]]),
                    ],
                ],
                $functions,
            );
        } finally {
            if (is_file($directory . '/changes.php')) {
                unlink($directory . '/changes.php');
            }

            rmdir($directory);
        }
    }

    /**
     * @param list<string> $phpOptions
     * @param list<string> $phpunitOptions
     * @return string clover report
     */
    private function runProjectWithCoverage(
        array $phpOptions,
        array $phpunitOptions,
        string $expectedResult = 'OK (3 tests, 3 assertions)',
    ): string
    {
        $clover = tempnam(sys_get_temp_dir(), 'turbocov-clover');
        self::assertIsString($clover);

        try {
            [$exitCode, $output] = $this->runProject($phpOptions, [...$phpunitOptions, '--coverage-clover', $clover]);

            self::assertSame(0, $exitCode, $output);
            self::assertStringContainsString('with turbocov ', $output);
            self::assertStringContainsString($expectedResult, $output);

            $xml = file_get_contents($clover);
            self::assertIsString($xml);

            return $xml;
        } finally {
            unlink($clover);
        }
    }

    /**
     * @param list<string> $phpOptions
     * @param list<string> $phpunitOptions
     * @return array{int, string}
     */
    private function runProject(
        array $phpOptions,
        array $phpunitOptions,
    ): array
    {
        return $this->runPhp([
            '-d',
            'turbocov.collect_paths=' . self::PROJECT . '/src',
            ...$phpOptions,
            __DIR__ . '/../vendor/bin/phpunit',
            '--configuration',
            self::PROJECT . '/phpunit.xml',
            '--cache-directory',
            sys_get_temp_dir() . '/turbocov-phpunit-cache',
            ...$phpunitOptions,
        ]);
    }

    /**
     * Runs the code in a new PHP process with turbocov.branches=1, $driver set for branch coverage and $argv[2] = $argument.
     *
     * @return array<mixed> what the code printed as JSON
     */
    private function runDriverWithBranches(
        string $collectPaths,
        string $code,
        string $argument,
    ): array
    {
        $setup = <<<'PHP'
            require $argv[1];

            $driver = new ShipMonk\Turbocov\TurbocovDriver();
            $driver->setGranularity(SebastianBergmann\CodeCoverage\Driver\Granularity::LineAndBranch);

            PHP;

        [$exitCode, $output] = $this->runPhp([
            '-d',
            'turbocov.collect_paths=' . $collectPaths,
            '-d',
            'turbocov.branches=1',
            '-r',
            $setup . $code,
            __DIR__ . '/../vendor/autoload.php',
            $argument,
        ]);

        self::assertSame(0, $exitCode, $output);

        $printed = json_decode($output, true);
        self::assertIsArray($printed, $output);

        return $printed;
    }

    /**
     * @param array<int, array{int, int, int}> $branches number => [first line, last line, hit]
     * @return array{branches: array<int, array<string, mixed>>, paths: array{}}
     */
    private static function branches(array $branches): array
    {
        $result = [];

        foreach ($branches as $number => [$firstLine, $lastLine, $hit]) {
            $result[$number] = [
                'op_start' => 0,
                'op_end' => 0,
                'line_start' => $firstLine,
                'line_end' => $lastLine,
                'hit' => $hit,
                'out' => [],
                'out_hit' => [],
            ];
        }

        return ['branches' => $result, 'paths' => []];
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string}
     */
    private function runPhp(array $arguments): array
    {
        $command = implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, ...$arguments]));

        exec("{$command} 2>&1", $output, $exitCode);

        return [$exitCode, implode("\n", $output)];
    }

    /**
     * @return array<string, array<int, int>> file => line => number of tests
     */
    private function readLineCounts(string $clover): array
    {
        $counts = [];

        preg_match_all('~<file name="[^"]*/([^"/]+)">(.*?)</file>~s', $clover, $files, PREG_SET_ORDER);

        foreach ($files as $file) {
            preg_match_all('~<line num="(\d+)"[^>]* count="(\d+)"~', $file[2], $lines, PREG_SET_ORDER);

            foreach ($lines as $line) {
                $counts[$file[1]][(int) $line[1]] = (int) $line[2];
            }
        }

        return $counts;
    }

    /**
     * @return array<string, array{int, int}> file => [branches, branches that ran]
     */
    private function readBranchCounts(string $clover): array
    {
        $counts = [];

        preg_match_all('~<file name="[^"]*/([^"/]+)">.*?<metrics loc="[^>]* conditionals="(\d+)" coveredconditionals="(\d+)"~s', $clover, $files, PREG_SET_ORDER);

        foreach ($files as $file) {
            $counts[$file[1]] = [(int) $file[2], (int) $file[3]];
        }

        return $counts;
    }

}
