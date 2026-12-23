<?php

declare(strict_types=1);

return [
    'scan_paths' => ['app'],
    'exclude_paths' => ['app/Http/Middleware', 'vendor'],
    'thresholds' => [
        'method_length' => 30,
        'class_length' => 500,
        'max_public_methods' => 20,
        'nesting_depth' => 4,
        'complexity_per_method' => 10,
    ],
    // Highest debt density (non-dependency points per 1,000 lines) for each grade; above D is F.
    'grades' => ['A' => 10, 'B' => 30, 'C' => 60, 'D' => 100],
    'cost' => [
        'hours_per_point' => 0.25,
        'hourly_rate' => null,
    ],
    'git' => [
        'enabled' => true,
        'blame_timeout' => 30,
    ],
    // Results per file, reused while the file, its git history and this config stay the same.
    'cache' => [
        'enabled' => true,
        // Relative to the project root. null uses storage/app/debt-tracker-scan-cache.json.
        'path' => null,
    ],
    'coverage' => [
        // Clover XML report (relative to the project root). null uses the test file heuristic.
        'clover_path' => null,
    ],
    'export' => [
        'path' => base_path('DEBT_REPORT.md'),
        'json_path' => base_path('DEBT_REPORT.json'),
        'sarif_path' => base_path('debt.sarif'),
    ],
    'detectors' => [
        'todos' => true,
        'complexity' => true,
        'coverage' => true,
        'dependencies' => true,
        'n1_queries' => true,
        'security' => true,
        'dead_code' => true,
    ],
    // Your own DetectorInterface classes, resolved from the container; --only takes their getName().
    // Names and item types use letters, digits, _ and - only.
    'custom_detectors' => [],
    'n1_ignore_properties' => ['id', 'uuid', 'created_at', 'updated_at', 'deleted_at'],
    'security_exclude_paths' => ['tests', 'database/seeders'],
    'dead_code_ignore_methods' => [],

    // Maps a display label to the keywords matched (case-insensitively) against
    // a commit's `Co-authored-by:` trailer name/email, to attribute debt to an
    // AI coding tool alongside the human git-blame author. Extend this to
    // recognize an in-house bot or a tool not listed by default.
    'ai_co_authors' => [
        'Claude' => ['claude', 'anthropic'],
        'GitHub Copilot' => ['copilot'],
        'Cursor' => ['cursor'],
        'Aider' => ['aider'],
        'Codex' => ['codex', 'openai'],
        'Devin' => ['devin'],
    ],
    'pulse' => [
        'enabled' => true,
    ],
    'ci' => [
        // Fail the debt:scan / debt:summary commands (exit 1) when the grade is
        // this letter or worse: A, B, C, D, or F. null disables the grade gate.
        'fail_on_grade' => null,

        // Fail (exit 1) when the total debt score exceeds this number.
        // null disables the score gate.
        'max_score' => null,
    ],
];
