<?php

declare(strict_types=1);

namespace TechRaysLabs\DebtTracker\Commands;

use Illuminate\Console\Command;
use Laravel\Prompts\Progress;
use Symfony\Component\Console\Formatter\OutputFormatter;
use TechRaysLabs\DebtTracker\Agent\AgentFormatSerializer;
use TechRaysLabs\DebtTracker\Agent\RendersAgentFormat;
use TechRaysLabs\DebtTracker\DebtTracker;
use TechRaysLabs\DebtTracker\Exceptions\ScanFailedException;
use TechRaysLabs\DebtTracker\Gating\BaselineFilter;
use TechRaysLabs\DebtTracker\Gating\DebtGate;
use TechRaysLabs\DebtTracker\Gating\ResolvesGateOptions;
use TechRaysLabs\DebtTracker\Git\ChangedFiles;
use TechRaysLabs\DebtTracker\Pulse\DebtPulseIngestor;
use TechRaysLabs\DebtTracker\Reports\JsonReporter;
use TechRaysLabs\DebtTracker\Reports\MarkdownReporter;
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
        {--export= : Export format: markdown, json, or markdown,json}
        {--min-score=0 : Minimum item score to include in output}
        {--format=full : Output format (full|agent)}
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
    ): int {
        $isAgentFormat = $this->isAgentFormat();

        if (! in_array($this->option('format'), ['full', 'agent'], true)) {
            $this->components->error('Invalid --format value. Use full or agent.');

            return self::INVALID;
        }

        try {
            [$failOnGrade, $maxScore] = $this->resolveGateThresholds();
        } catch (\InvalidArgumentException $e) {
            if ($isAgentFormat) {
                $this->renderAgentError($serializer, 'INVALID_OPTION', $e->getMessage());

                return self::INVALID;
            }

            $this->components->error($e->getMessage());

            return self::INVALID;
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
            if ($isAgentFormat) {
                $this->renderAgentError($serializer, 'INVALID_OPTION', $e->getMessage());

                return self::INVALID;
            }

            $this->components->error($e->getMessage());

            return self::INVALID;
        }

        $only = $this->option('only')
            ? array_map('trim', explode(',', (string) $this->option('only')))
            : [];

        $paths = $this->option('path')
            ? [(string) $this->option('path')]
            : [];

        if ($isAgentFormat) {
            try {
                $result = $tracker->scan(paths: $paths, onlyDetectors: $only, onlyFiles: $onlyFiles);
            } catch (ScanFailedException $e) {
                $this->renderAgentError($serializer, 'SCAN_FAILED', $e->getMessage());

                return self::INVALID;
            } catch (\Throwable $e) {
                $this->renderAgentError($serializer, 'SCAN_FAILED', $e->getMessage());

                return 3;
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

        $exportFormats = $this->option('export')
            ? array_map('trim', explode(',', (string) $this->option('export')))
            : [];

        if (in_array('markdown', $exportFormats, true)) {
            $exportPath = config('debt-tracker.export.path', base_path('DEBT_REPORT.md'));
            $markdownReporter->writeToFile($result, $exportPath);

            if (! $isAgentFormat) {
                note("Markdown report saved to: {$exportPath}");
            }
        }

        if (in_array('json', $exportFormats, true)) {
            $jsonPath = config('debt-tracker.export.json_path', base_path('DEBT_REPORT.json'));
            $jsonReporter->writeToFile($result, $jsonPath);

            if (! $isAgentFormat) {
                note("JSON report saved to: {$jsonPath}");
            }
        }

        if (! $isAgentFormat) {
            $grade = $since ? 'Grade not shown for --since' : "Grade: {$result->grade}";
            outro("Scan complete · {$grade} · Score: {$result->totalScore} · {$result->totalItems()} items found");
        }

        // A partial scan would overwrite the project snapshot, so it is never pushed.
        if (! $since && config('debt-tracker.pulse.enabled', true)) {
            try {
                app(DebtPulseIngestor::class)->push($result);
            } catch (\Throwable $e) {
                if (! $isAgentFormat) {
                    $this->components->warn("Pulse push failed: {$e->getMessage()}");
                }
            }
        }

        if ($generate) {
            try {
                $count = $baseline->write($result, $baselinePath);
            } catch (\InvalidArgumentException $e) {
                if ($isAgentFormat) {
                    $this->renderAgentError($serializer, 'INVALID_OPTION', $e->getMessage());
                } else {
                    $this->components->error($e->getMessage());
                }

                return self::INVALID;
            }

            if ($isAgentFormat) {
                $this->renderAgentPayload($serializer, $result, (int) $this->option('limit'));
            } else {
                $this->components->info("Baseline of {$count} items written to {$baselinePath}");
            }

            return self::SUCCESS;
        }

        $newItems = $baselineItems === null ? null : $baseline->newItems($result, $baselineItems);
        $gateResult = $gate->evaluate($result, $failOnGrade, $maxScore);

        if ($isAgentFormat) {
            $this->renderAgentPayload($serializer, $result, (int) $this->option('limit'), $newItems);

            return (($gateResult->active && ! $gateResult->passed) || $newItems) ? self::FAILURE : self::SUCCESS;
        }

        $failed = $gateResult->active && ! $gateResult->passed;

        if ($failed) {
            foreach ($gateResult->reasons as $reason) {
                $this->components->error("Debt gate failed: {$reason}");
            }
        }

        if ($newItems) {
            $prefix = rtrim($result->projectPath, '/').'/';

            foreach ($newItems as $item) {
                $file = str_starts_with($item->filePath, $prefix) ? substr($item->filePath, strlen($prefix)) : $item->filePath;
                $this->components->error("New debt: {$item->type} in {$file} — {$item->description}");
            }

            $this->components->error(count($newItems).' new debt item(s) not in the baseline.');
        }

        return ($failed || $newItems) ? self::FAILURE : self::SUCCESS;
    }
}
