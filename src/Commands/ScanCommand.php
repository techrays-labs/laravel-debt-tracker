<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Commands;

use Illuminate\Console\Command;
use Laravel\Prompts\Progress;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use TechRaysLabs\DebtTracker\Agent\AgentFormatSerializer;
use TechRaysLabs\DebtTracker\Agent\RendersAgentFormat;
use TechRaysLabs\DebtTracker\DebtTracker;
use TechRaysLabs\DebtTracker\Exceptions\ScanFailedException;
use TechRaysLabs\DebtTracker\Gating\BaselineFilter;
use TechRaysLabs\DebtTracker\Gating\DebtGate;
use TechRaysLabs\DebtTracker\Gating\ResolvesGateOptions;
use TechRaysLabs\DebtTracker\Git\ChangedFiles;
use TechRaysLabs\DebtTracker\Pulse\DebtPulseIngestor;
use TechRaysLabs\DebtTracker\Reports\GithubReporter;
use TechRaysLabs\DebtTracker\Reports\JsonReporter;
use TechRaysLabs\DebtTracker\Reports\MarkdownReporter;
use TechRaysLabs\DebtTracker\Reports\SarifReporter;
use TechRaysLabs\DebtTracker\Reports\TerminalReporter;

use function Laravel\Prompts\intro;
use function Laravel\Prompts\note;
use function Laravel\Prompts\outro;
use function Laravel\Prompts\progress;

/**
 * Primary scan command — runs all detectors and renders a full terminal report.
 */
class ScanCommand extends Command
{
    use RendersAgentFormat;
    use ResolvesGateOptions;

    protected $signature = 'debt:scan
        {--only= : Comma-separated list of detectors to run (todos,complexity,coverage,dependencies,n1_queries,security,dead_code, or a custom detector name)}
        {--since= : Scan only files changed since this git ref; no grade is given}
        {--path= : Subdirectory to scan instead of configured scan_paths}
        {--export= : Export formats, comma-separated: markdown, json, sarif}
        {--min-score=0 : Minimum item score to include in output}
        {--format=full : Output format (full|agent|github)}
        {--limit=10 : Caps the "priority" array size in --format=agent}
        {--fail-on-grade= : Fail (exit 1) when the grade is this letter or worse (A-F)}
        {--max-score= : Fail (exit 1) when the total debt score exceeds this number}
        {--baseline= : Fail (exit 1) on debt not in this baseline file (default: debt-baseline.json)}
        {--generate-baseline= : Write the current debt to a baseline file and exit 0 (default: debt-baseline.json)}';

    protected $description = 'Scan your Laravel application for technical debt';

    public function handle(
        DebtTracker $tracker,
        MarkdownReporter $markdownReporter,
        JsonReporter $jsonReporter,
        DebtGate $gate,
        AgentFormatSerializer $serializer,
        BaselineFilter $baseline,
        ChangedFiles $changedFiles,
        SarifReporter $sarifReporter,
        GithubReporter $github,
    ): int {
        $isAgentFormat = $this->isAgentFormat();
        $isGithub = $this->option('format') === 'github';
        $isMachine = $isAgentFormat || $isGithub;
        $fail = function (string $code, string $message, int $exit = self::INVALID) use ($serializer, $github, $isAgentFormat, $isGithub): int {
            if ($isAgentFormat) {
                $this->renderAgentError($serializer, $code, $message);
            } elseif ($isGithub) {
                $this->output->writeln($github->error($message), OutputInterface::OUTPUT_RAW);
            } else {
                $this->components->error($message);
            }

            return $exit;
        };

        if (! in_array($this->option('format'), ['full', 'agent', 'github'], true)) {
            $this->components->error('Invalid --format value. Use full, agent or github.');

            return self::INVALID;
        }

        try {
            [$failOnGrade, $maxScore] = $this->resolveGateThresholds();
        } catch (\InvalidArgumentException $e) {
            return $fail('INVALID_OPTION', $e->getMessage());
        }

        $useBaseline = $this->input->hasParameterOption('--baseline');
        $generate = $this->input->hasParameterOption('--generate-baseline');
        $baselinePath = (string) ($this->option($generate ? 'generate-baseline' : 'baseline') ?: base_path('debt-baseline.json'));
        $baselineItems = null;
        $since = $this->input->hasParameterOption('--since');
        $onlyFiles = null;

        try {
            if ($useBaseline && $generate) {
                throw new \InvalidArgumentException('--baseline and --generate-baseline cannot be used together.');
            }

            if ($since && $generate) {
                throw new \InvalidArgumentException('--since and --generate-baseline cannot be used together.');
            }

            if ($since) {
                $onlyFiles = $changedFiles->since(base_path(), (string) $this->option('since'));
            }

            if ($useBaseline) {
                $baselineItems = $baseline->load($baselinePath);
            }
        } catch (\InvalidArgumentException $e) {
            return $fail('INVALID_OPTION', $e->getMessage());
        }

        $only = $this->option('only')
            ? array_map('trim', explode(',', (string) $this->option('only')))
            : [];

        $paths = $this->option('path')
            ? [(string) $this->option('path')]
            : [];

        if ($isMachine) {
            try {
                $result = $tracker->scan(paths: $paths, onlyDetectors: $only, onlyFiles: $onlyFiles);
            } catch (ScanFailedException $e) {
                return $fail('SCAN_FAILED', $e->getMessage());
            } catch (\Throwable $e) {
                return $fail('SCAN_FAILED', $e->getMessage(), 3);
            }
        } else {
            intro('Laravel Debt Tracker · by Techrays Labs');

            /** @var Progress<int>|null $bar */
            $bar = null;

            try {
                $result = $tracker->scan(
                    paths: $paths,
                    onlyDetectors: $only,
                    onlyFiles: $onlyFiles,
                    onProgress: function (int $current, int $total, string $filePath) use (&$bar): void {
                        if ($bar === null) {
                            $bar = progress(label: 'Scanning files', steps: $total);
                            $bar->start();
                        }

                        $bar->label(basename($filePath));
                        $bar->advance();

                        if ($current === $total) {
                            $bar->finish();
                        }
                    },
                );
            } catch (ScanFailedException $e) {
                $this->components->error($e->getMessage());

                return self::INVALID;
            }

            $reporter = new TerminalReporter($this->output);
            $reporter->render($result);
        }

        foreach ($tracker->warnings() as $warning) {
            $this->output->getErrorStyle()->writeln(OutputFormatter::escape($warning));
        }

        // With --baseline, annotations and SARIF carry only the new debt.
        $newItems = $baselineItems === null ? null : $baseline->newItems($result, $baselineItems);

        $exportFormats = $this->option('export')
            ? array_map('trim', explode(',', (string) $this->option('export')))
            : [];

        try {
            if (in_array('markdown', $exportFormats, true)) {
                $exportPath = config('debt-tracker.export.path', base_path('DEBT_REPORT.md'));
                $markdownReporter->writeToFile($result, $exportPath);

                if (! $isMachine) {
                    note("Markdown report saved to: {$exportPath}");
                }
            }

            if (in_array('json', $exportFormats, true)) {
                $jsonPath = config('debt-tracker.export.json_path', base_path('DEBT_REPORT.json'));
                $jsonReporter->writeToFile($result, $jsonPath);

                if (! $isMachine) {
                    note("JSON report saved to: {$jsonPath}");
                }
            }

            if (in_array('sarif', $exportFormats, true)) {
                $sarifPath = config('debt-tracker.export.sarif_path', base_path('debt.sarif'));
                $sarifReporter->writeToFile($result, $sarifPath, $newItems);

                if (! $isMachine) {
                    note("SARIF report saved to: {$sarifPath}");
                }
            }
        } catch (\Throwable $e) {
            return $fail('EXPORT_FAILED', $e->getMessage());
        }

        if (! $isMachine) {
            $grade = $since ? 'Grade not shown for --since' : "Grade: {$result->grade}";
            outro("Scan complete · {$grade} · Score: {$result->totalScore} · {$result->totalItems()} items found");
        }

        // A partial scan would overwrite the project snapshot, so it is never pushed.
        if (! $since && config('debt-tracker.pulse.enabled', true)) {
            try {
                app(DebtPulseIngestor::class)->push($result);
            } catch (\Throwable $e) {
                if (! $isMachine) {
                    $this->components->warn("Pulse push failed: {$e->getMessage()}");
                }
            }
        }

        if ($generate) {
            try {
                $count = $baseline->write($result, $baselinePath);
            } catch (\InvalidArgumentException $e) {
                return $fail('INVALID_OPTION', $e->getMessage());
            }

            if ($isAgentFormat) {
                $this->renderAgentPayload($serializer, $result, (int) $this->option('limit'));
            } elseif (! $isGithub) {
                $this->components->info("Baseline of {$count} items written to {$baselinePath}");
            }

            return self::SUCCESS;
        }

        $gateResult = $gate->evaluate($result, $failOnGrade, $maxScore);

        if ($isAgentFormat) {
            $this->renderAgentPayload($serializer, $result, (int) $this->option('limit'), $newItems);

            return (($gateResult->active && ! $gateResult->passed) || $newItems) ? self::FAILURE : self::SUCCESS;
        }

        $failed = $gateResult->active && ! $gateResult->passed;

        if ($isGithub) {
            $lines = $github->lines($result, $newItems);

            foreach ($failed ? $gateResult->reasons : [] as $reason) {
                $lines[] = $github->error("Debt gate failed: {$reason}");
            }

            if ($newItems) {
                $lines[] = $github->error(count($newItems).' new debt item(s) not in the baseline.');
            }

            // Raw, so console style tags in source text are printed as written.
            $this->output->writeln($lines, OutputInterface::OUTPUT_RAW);

            return ($failed || $newItems) ? self::FAILURE : self::SUCCESS;
        }

        if ($failed) {
            foreach ($gateResult->reasons as $reason) {
                $this->components->error("Debt gate failed: {$reason}");
            }
        }

        if ($newItems) {
            foreach ($newItems as $item) {
                $file = $result->relativePath($item->filePath);
                $this->components->error("New debt: {$item->type} in {$file} — {$item->description}");
            }

            $this->components->error(count($newItems).' new debt item(s) not in the baseline.');
        }

        return ($failed || $newItems) ? self::FAILURE : self::SUCCESS;
    }
}
