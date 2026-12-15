<?php declare(strict_types = 1);

namespace ShipMonk\Turbocov;

use LogicException;
use SebastianBergmann\CodeCoverage\BranchCoverageNotSupportedException;
use SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData;
use SebastianBergmann\CodeCoverage\Driver\Driver;
use SebastianBergmann\CodeCoverage\Driver\Granularity;
use SebastianBergmann\CodeCoverage\PathCoverageNotSupportedException;
use turbocov\CannotCollectException;
use function array_diff_key;
use function array_keys;
use function array_replace;
use function extension_loaded;
use function function_exists;
use function ini_get;
use function phpversion;
use function str_starts_with;
use function strpos;
use function substr;
use function turbocov\ensure_can_collect;
use function turbocov\get_executable_branches;
use function turbocov\get_executable_lines;
use function turbocov\start;
use function turbocov\stop;
use function turbocov\stop_with_branches;

/**
 * @phpstan-import-type BranchCoverageType from RawCodeCoverageData
 * @phpstan-import-type FunctionsCoverageType from RawCodeCoverageData
 */
final class TurbocovDriver extends Driver
{

    /**
     * @var array<string, true>
     */
    private array $knownFiles = [];

    /**
     * @var array<string, array<string, list<array{int, int}>>> file => function => [first line, last line] of each branch
     */
    private array $knownBranches = [];

    /**
     * @throws CannotCollectException
     * @throws TurbocovNotLoadedException
     */
    public function __construct()
    {
        if (!extension_loaded('turbocov')) {
            throw new TurbocovNotLoadedException();
        }

        ensure_can_collect();
    }

    public function name(): string
    {
        return 'turbocov';
    }

    public function version(): string
    {
        $version = phpversion('turbocov');

        if ($version === false || $version === '') {
            throw new LogicException('The turbocov extension has no version');
        }

        return $version;
    }

    /**
     * @throws BranchCoverageNotSupportedException
     * @throws PathCoverageNotSupportedException
     */
    public function setGranularity(Granularity $granularity): void
    {
        // The parent checks the branches first, thus without the branch mode it tells that branch coverage is the problem
        if ($granularity === Granularity::LineBranchAndPath) {
            throw new PathCoverageNotSupportedException("{$this->nameAndVersion()} does not support path coverage");
        }

        // The message of the parent does not tell the reason
        if ($granularity === Granularity::LineAndBranch && !$this->canCollectBranchCoverage()) {
            throw new BranchCoverageNotSupportedException(
                function_exists('turbocov\stop_with_branches')
                    ? 'turbocov cannot collect branches: turbocov.branches is 0. Start PHP with turbocov.branches=1.'
                    : "turbocov cannot collect branches: turbocov {$this->version()} has no branch mode",
            );
        }

        parent::setGranularity($granularity);
    }

    public function start(): void
    {
        try {
            start();
        } catch (CannotCollectException $e) {
            throw new LogicException($e->getMessage(), 0, $e); // the constructor did the same check
        }
    }

    public function stop(): RawCodeCoverageData
    {
        if ($this->granularity() !== Granularity::LineAndBranch) {
            return RawCodeCoverageData::fromLineCoverage($this->addExecutableLines(stop()));
        }

        try {
            ['lines' => $lines, 'branches' => $branches] = stop_with_branches();
            $functions = $this->toFunctionCoverage($branches);
        } catch (CannotCollectException $e) {
            throw new LogicException($e->getMessage(), 0, $e); // canCollectBranchCoverage() did the same check
        }

        return RawCodeCoverageData::fromLineAndBranchCoverage($this->addExecutableLines($lines), $functions);
    }

    protected function canCollectBranchCoverage(): bool
    {
        return function_exists('turbocov\stop_with_branches') && ini_get('turbocov.branches') === '1';
    }

    /**
     * @param array<non-empty-string, array<int<1, max>, 1>> $lines
     * @return array<non-empty-string, array<int<1, max>, int>>
     */
    private function addExecutableLines(array $lines): array
    {
        $newFiles = array_diff_key($lines, $this->knownFiles);

        // php-code-coverage needs the lines that did not run one time for each file.
        // Before 14.6 it reads them only from the first data of a file.
        if ($newFiles !== []) {
            $executableLines = get_executable_lines(array_keys($newFiles));

            foreach ($newFiles as $file => $executedLines) {
                if (!isset($executableLines[$file])) {
                    throw new LogicException("turbocov has no executable lines for {$file}");
                }

                $lines[$file] = array_replace($executableLines[$file], $executedLines);
                $this->knownFiles[$file] = true;
            }
        }

        return $lines;
    }

    /**
     * @param array<non-empty-string, array<non-empty-string, array<int<0, max>, 1>>> $branches file => function => number => 1, for the branches that ran
     * @return array<non-empty-string, FunctionsCoverageType>
     *
     * @throws CannotCollectException
     */
    private function toFunctionCoverage(array $branches): array
    {
        $functions = [];
        $filesWithNewFunctions = [];

        foreach ($branches as $file => $executedFunctions) {
            if (array_diff_key($executedFunctions, $this->knownBranches[$file] ?? []) !== []) {
                $filesWithNewFunctions[] = $file;
            }
        }

        // php-code-coverage takes the branches of a function from its first data, and later only the branches that ran
        if ($filesWithNewFunctions !== []) {
            foreach (get_executable_branches($filesWithNewFunctions) as $file => $fileBranches) {
                foreach (array_diff_key($fileBranches, $this->knownBranches[$file] ?? []) as $function => $ranges) {
                    $notHit = [];

                    foreach ($ranges as $number => $range) {
                        $notHit[$number] = self::toBranch($range, self::BRANCH_NOT_HIT);
                    }

                    $functions[$file][self::toFunctionKey($function)] = ['branches' => $notHit, 'paths' => []];
                }

                $this->knownBranches[$file] = $fileBranches;
            }
        }

        foreach ($branches as $file => $executedFunctions) {
            foreach ($executedFunctions as $function => $numbers) {
                $key = self::toFunctionKey($function);
                $functions[$file][$key] ??= ['branches' => [], 'paths' => []];

                foreach (array_keys($numbers) as $number) {
                    $range = $this->knownBranches[$file][$function][$number] ?? throw new LogicException("turbocov has no branch {$number} of {$function} in {$file}");
                    $functions[$file][$key]['branches'][$number] = self::toBranch($range, self::BRANCH_HIT);
                }
            }
        }

        return $functions;
    }

    /**
     * "Class::method" of turbocov is "Class->method" in php-code-coverage
     *
     * @param non-empty-string $function
     * @return non-empty-string
     */
    private static function toFunctionKey(string $function): string
    {
        $separator = strpos($function, '::');

        if ($separator === false || str_starts_with($function, '{')) {
            return $function;
        }

        return substr($function, 0, $separator) . '->' . substr($function, $separator + 2);
    }

    /**
     * @param array{int, int} $range
     * @return BranchCoverageType
     */
    private static function toBranch(
        array $range,
        int $hit,
    ): array
    {
        return [
            'op_start' => 0,
            'op_end' => 0,
            'line_start' => $range[0],
            'line_end' => $range[1],
            'hit' => $hit,
            'out' => [],
            'out_hit' => [],
        ];
    }

}
