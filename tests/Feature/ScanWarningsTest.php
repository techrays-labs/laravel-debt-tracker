<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use TechRaysLabs\DebtTracker\Tests\TestCase;

uses(TestCase::class);

it('prints scan warnings to stderr and keeps agent output on stdout clean', function (string $command) {
    config(['debt-tracker.coverage.clover_path' => 'nope.xml']);

    $output = new class extends BufferedOutput implements ConsoleOutputInterface
    {
        public BufferedOutput $errors;

        public function __construct()
        {
            parent::__construct();
            $this->errors = new BufferedOutput;
        }

        public function getErrorOutput(): OutputInterface
        {
            return $this->errors;
        }

        public function setErrorOutput(OutputInterface $error): void {}

        public function section(): ConsoleSectionOutput
        {
            throw new LogicException('Sections are not used.');
        }
    };

    Artisan::call($command, ['--format' => 'agent'], $output);

    expect(json_decode($output->fetch(), true))->toBeArray()
        ->and($output->errors->fetch())->toContain('nope.xml');
})->with(['debt:scan', 'debt:summary']);
