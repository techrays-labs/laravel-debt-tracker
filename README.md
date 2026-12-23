<p align="center">
  <img src="art/logo.png" alt="Laravel Debt Tracker" width="160">
</p>

<h1 align="center">Laravel Debt Tracker</h1>

<p align="center">
  <a href="https://techrayslabs.com">
    <img src="https://img.shields.io/badge/Built%20by-Techrays%20Labs-0057FF?style=for-the-badge" alt="Built by Techrays Labs">
  </a>
  &nbsp;
  <a href="https://packagist.org/packages/techrays-labs/laravel-debt-tracker">
    <img src="https://img.shields.io/packagist/v/techrays-labs/laravel-debt-tracker?style=for-the-badge&label=stable" alt="Latest Stable Version">
  </a>
  &nbsp;
  <a href="https://packagist.org/packages/techrays-labs/laravel-debt-tracker">
    <img src="https://img.shields.io/packagist/dt/techrays-labs/laravel-debt-tracker?style=for-the-badge" alt="Total Downloads">
  </a>
  &nbsp;
  <img src="https://img.shields.io/badge/PHP-8.3%20%7C%208.4%20%7C%208.5-777BB4?style=for-the-badge&logo=php&logoColor=white" alt="PHP Version">
  &nbsp;
  <img src="https://img.shields.io/badge/Laravel-12%20%7C%2013-FF2D20?style=for-the-badge&logo=laravel&logoColor=white" alt="Laravel Version">
  &nbsp;
  <a href="https://laravel.com/docs/pulse">
    <img src="https://img.shields.io/badge/Pulse-Cards%20Included-FF2D20?style=for-the-badge&logo=laravel&logoColor=white" alt="Pulse Cards Included">
  </a>
  &nbsp;
  <a href="#agent--mcp-integration">
    <img src="https://img.shields.io/badge/AI%20Agent%20Ready-MCP-6E56CF?style=for-the-badge" alt="AI Agent Ready via MCP">
  </a>
  &nbsp;
  <a href="https://github.com/techrays-labs/laravel-debt-tracker/blob/master/LICENSE">
    <img src="https://img.shields.io/github/license/techrays-labs/laravel-debt-tracker?style=for-the-badge" alt="License">
  </a>
</p>

<p align="center">
  <strong>Scan, score, and report technical debt in your Laravel application — right from the CLI.</strong>
</p>

---

> **"We should fix this eventually"** — every engineering team, forever.
>
> Laravel Debt Tracker makes the invisible visible. It scans your codebase for technical debt across seven detectors, assigns a score, estimates developer hours to resolve, and produces a Markdown or JSON report you can actually show your product manager — and, as of v2.0.0, a JSON contract and local MCP server your AI coding agent can query directly.

---

## Features

- **Agent / MCP interface** — `--format=agent` JSON contract plus a local `debt:mcp-serve` MCP server, so AI coding agents query real debt data instead of grepping for it
- **TODO / FIXME detection** — finds every deferred problem in your comments
- **Complexity analysis** — cyclomatic complexity, long methods, God classes, deep nesting
- **N+1 query detection** — flags Eloquent lazy-load patterns inside loops and collection iterators
- **Security smell detection** — flags eval/exec, hardcoded credentials, md5/sha1 on passwords, SQL concatenation, unsafe unserialize, and debug leakage
- **Dead code detection** — flags unused private methods, properties, and constants within classes
- **Test coverage** — reads a Clover report when you give one, otherwise uses test file heuristics (no Xdebug required)
- **Dependency audit** — flags outdated or abandoned Composer packages
- **CI friendly** — grade and score gates, baseline, `--since`, SARIF and GitHub annotations
- **Inline ignores and custom detectors** — `@debt-ignore` comments and your own `DetectorInterface` classes
- **Opt-in AI commands** — `debt:explain` and `debt:fix`, using your own provider key
- **Git blame enrichment** — older debt scores higher; age is the multiplier
- **Git author leaderboard** — surfaces who owns the most debt across terminal, Markdown, and JSON reports
- **AI-authorship visibility** — detects `Co-authored-by:` trailers from Claude Code, GitHub Copilot, Cursor, Aider, Codex, and Devin, and splits the leaderboard by human vs. AI-assisted commits
- **Laravel Pulse cards** — grade summary, score trend, hottest files, and author leaderboard visible in your Pulse dashboard with zero extra packages
- **Debt grading** — A through F by score per 1,000 lines, with estimated dev hours to resolve
- **Markdown & JSON export** — shareable reports with a shield badge for your README

---

## Agent / MCP Integration

AI coding agents (Claude Code, Cursor, GitHub Copilot, or any MCP-capable
client) can query real debt data from this package directly — the AST-aware
complexity analysis and git-blame age scoring you already get from
`debt:scan`, instead of an agent approximating the same signals with grep.

Two ways in, both new in v2.0.0 and fully opt-in:

### `--format=agent`

`debt:scan` and `debt:summary` accept `--format=agent`, which prints a single
versioned JSON document to stdout instead of the terminal report — no
progress bar, no tables, nothing else mixed into stdout:

```bash
php artisan debt:scan --format=agent --limit=5
```

```json
{
  "schema_version": "1.1",
  "grade": "B",
  "total_score": 342,
  "density": 21.4,
  "estimated_hours": 85.5,
  "file_count": 128,
  "item_count": 47,
  "ignored_count": 0,
  "items": [
    {
      "type": "complexity",
      "file": "/absolute/path/to/app/Services/PaymentService.php",
      "line_range": { "start": 88, "end": 88 },
      "class_name": "App\\Services\\PaymentService",
      "method_name": "process",
      "final_score": 18,
      "age_band": "chronic",
      "age_days": 142,
      "summary": "This complexity issue in PaymentService::process() has been chronic for 142 days and carries a score of 18.",
      "ai_tool": null
    }
  ],
  "priority": [ /* same shape as "items", top-scored, capped by --limit (default 10) */ ],
  "meta": { "package": "techrays-labs/laravel-debt-tracker", "version": "3.0.0", "generated_at": "2026-12-23T10:00:00+00:00" }
}
```

`--format=agent` on `debt:summary` returns the identical schema — one
contract, whichever command you call it from. A zero-item scan still returns
the full schema with empty `items`/`priority` arrays; an internal failure
returns `{"error": {"code", "message"}}` and nothing else on stdout. Gate
flags (`--fail-on-grade`, `--max-score`) still apply and still control the
exit code (`0`/`1`); only a bad flag value or an internal error changes the
payload to the error shape (exit `2`/`3`).

With `--since`, `grade` and `density` are `null`. With `--baseline`, a
`new_items` list is added. `class_name` is the fully qualified name.

This JSON contract is versioned (`schema_version`) and tested independently
of `--export=json` — evolving one never silently changes the other.

### `debt:mcp-serve`

Starts a local MCP server over stdio, exposing four read-only tools backed by
the exact same scan/gate logic as the CLI:

| Tool | Same as |
|------|---------|
| `debt_scan` | `debt:scan --format=agent` (`path`, `only`, `limit` params) |
| `debt_show_file` | `debt:show-file` |
| `debt_show_class` | `debt:show-class` |
| `debt_gate_check` | the CI Debt Gate (`failOnGrade`, `maxScore` params) |

```bash
php artisan debt:mcp-serve
```

Requires the `mcp/sdk` package, which is **not** installed by a plain
`composer require --dev techrays-labs/laravel-debt-tracker` — same
suggest-only pattern as the optional Laravel Pulse integration:

```bash
composer require --dev "mcp/sdk:^0.10"
```

Running `debt:mcp-serve` without it prints a clear error instead of
fataling.

#### Claude Code

```bash
claude mcp add --transport stdio debt-tracker -- php artisan debt:mcp-serve
```

#### Cursor

Add to `.cursor/mcp.json`:

```json
{
  "mcpServers": {
    "debt-tracker": {
      "command": "php",
      "args": ["artisan", "debt:mcp-serve"]
    }
  }
}
```

#### Generic MCP client

```json
{
  "mcpServers": {
    "debt-tracker": {
      "command": "php",
      "args": ["artisan", "debt:mcp-serve"],
      "cwd": "/path/to/your/laravel/app"
    }
  }
}
```

#### Worked example

```
Agent → calls debt_scan {"limit": 3}
Server → { "grade": "B", "total_score": 342, "priority": [
             { "file": "app/Services/PaymentService.php", "method_name": "process",
               "final_score": 18, "summary": "This complexity issue in PaymentService::process() has been chronic for 142 days and carries a score of 18." },
             ...
           ], ... }
Agent → reads priority[0], calls debt_show_file {"path": "app/Services/PaymentService.php"}
Server → the full item list for that file, same agent-format shape
Agent → proposes a refactor of PaymentService::process() to the developer, citing the score and age
```

#### Threat model (MCP-5)

The server is **read-only by design**: no tool accepts a shell command or
changes your code. Path arguments are not confined to the project root, so
connect only agents you trust. Exactly four tools are exposed, enforced by an
integration test against the real protocol. Scan warnings (skipped files, an
unreadable coverage report) are not returned by the tools. Auto-fixing or
code-writing is explicitly out of scope for this interface; if you want an
agent to apply fixes, that's a separate concern from diagnostics.

---

## Requirements

| Requirement | Version |
|---|---|
| PHP | 8.3, 8.4, 8.5 |
| Laravel | 12, 13 |

`git` is needed for age scoring, `--since` and `debt:fix`.

---

> **Support policy:** The `v3.x` line receives bug fixes, security patches, and updates. `v2.x` and earlier have reached end of life. `3.0` has breaking changes — see [UPGRADE.md](UPGRADE.md) before upgrading.

---

## Installation

```bash
composer require --dev techrays-labs/laravel-debt-tracker
```

That's it. The package auto-discovers itself.

Optionally publish the config:

```bash
php artisan vendor:publish --tag=debt-tracker-config
```

---

## Usage

### Full scan

```bash
php artisan debt:scan
```

```
┌ Laravel Debt Tracker · by Techrays Labs ──────────────────┐

  Scanning files  ████████████████░░░░  249/312
  app/Services/LegacyPaymentService.php

  Project Grade: C    Total Score: 412    Density: 42.6 pts/1k lines
  Est. Hours: 103h    Ignored: 0

  Debt by Category:
  ┌─────────────────────────┬───────┬──────────┐
  │ Category                │ Items │ Score    │
  ├─────────────────────────┼───────┼──────────┤
  │ TODOs / FIXMEs          │  ---  │  112     │
  │ Complexity              │  ---  │  180     │
  │ Missing Test Coverage   │  ---  │   88     │
  │ Outdated Dependencies   │  ---  │   32     │
  │ N+1 Queries             │  ---  │   24     │
  │ Security Smells         │  ---  │   18     │
  │ Dead Code               │  ---  │    6     │
  └─────────────────────────┴───────┴──────────┘

  Top 10 Worst Files:
  ┌────────────────────────────────────────┬───────┬───────┐
  │ File                                   │ Items │ Score │
  ├────────────────────────────────────────┼───────┼───────┤
  │ app/Services/LegacyPaymentService.php  │  14   │  98   │
  │ app/Http/Controllers/OrderController   │   9   │  72   │
  │ ...                                    │       │       │
  └────────────────────────────────────────┴───────┴───────┘

└ Scan complete · Grade: C · Score: 412 · 47 items found ───┘
```

### Export to Markdown

```bash
php artisan debt:scan --export=markdown
```

Writes `DEBT_REPORT.md` to your project root — ready to commit or share.

### Export to JSON

```bash
php artisan debt:scan --export=json
```

Writes `DEBT_REPORT.json` — machine-readable output for dashboards, scripts, or CI integrations.

### Export both at once

```bash
php artisan debt:scan --export=markdown,json
```

### CI-friendly summary

```bash
php artisan debt:summary
# [Techrays Debt Tracker] Grade: C | Score: 412 | Density: 42.6 pts/1k lines | Est: 103.0h | Files: 47
# Exit code: 0 (A/B), 1 (C), 2 (D/F) — gate your pipeline on debt grade
```

`Files` counts the files that have debt.

### Scan a specific path

```bash
php artisan debt:scan --path=app/Services
```

### Run specific detectors only

Every detector has a key you can pass to `--only`. Combine as many as you need with commas.

```bash
# TODOs, FIXMEs, HACKs, XXXs, TEMPs and REFACTORs in comments
php artisan debt:scan --only=todos

# Cyclomatic complexity, long methods, God classes, deep nesting
php artisan debt:scan --only=complexity

# Missing test files and untested public methods
php artisan debt:scan --only=coverage

# Outdated or abandoned Composer packages
php artisan debt:scan --only=dependencies

# Eloquent lazy-load (N+1) patterns inside loops and collection iterators
php artisan debt:scan --only=n1_queries

# Security smells: eval/exec, hardcoded credentials, weak hashing,
# SQL concatenation, unsafe unserialize, debug leakage (dd/dump)
php artisan debt:scan --only=security

# Dead code: unused private methods, properties and constants
php artisan debt:scan --only=dead_code

# Combine any detectors in a single run
php artisan debt:scan --only=security,dead_code
php artisan debt:scan --only=todos,complexity,n1_queries
php artisan debt:scan --only=todos,complexity,coverage,dependencies,n1_queries,security,dead_code
```

> **Note:** `--only` works at the detector level. For example, `--only=dead_code` reports unused private methods, properties, and constants together — there is no sub-filter within a detector.

`--only` also takes the name of a [custom detector](#custom-detectors).

### Scan only what changed

```bash
php artisan debt:scan --since=origin/main
```

Scans the files changed since the merge base with a git ref, plus uncommitted
and untracked ones. Limits:

- No grade or density is given (terminal: not shown; agent format: `null`;
  JSON: grade `N/A`, density `null`), and `ci.fail_on_grade` is ignored.
- Items come from whole changed files, not only changed lines. `--max-score`
  applies to that partial total; use `--baseline` to fail only on new debt.
- Only files inside your scan paths count. Dependencies are checked only when
  `composer.json` or `composer.lock` changed.
- Nothing is pushed to Pulse.
- `--export` writes the partial result to the usual paths, **overwriting a full
  report**.
- `--fail-on-grade`, `--generate-baseline`, an unknown ref or missing history
  exit `2`. In CI, check out with `fetch-depth: 0`.

### SARIF and GitHub annotations

```bash
php artisan debt:scan --export=sarif    # SARIF 2.1.0, written to debt.sarif
php artisan debt:scan --format=github   # ::warning annotations, ::error for gate failures
```

With `--baseline`, both contain only the new items. File paths are relative to
the Laravel project root; if your app lives in a subfolder of the repository,
GitHub will not match them to files without adjusting the paths.

### Inspect a single file or class

```bash
php artisan debt:show-file app/Services/PaymentService.php
php artisan debt:show-class "App\Services\PaymentService"
```

---

## CI Debt Gate

Block a pull request when technical debt crosses a line you set. Both `debt:scan`
and `debt:summary` accept two opt-in flags:

| Flag | Fails (exit 1) when |
|------|---------------------|
| `--fail-on-grade=C` | the grade is `C` or worse (`C`, `D`, `F`) |
| `--max-score=500` | the total debt score is greater than `500` |

If both are set, the gate fails when **either** threshold is breached.

**Exit codes:** `0` = passed (or gate not configured), `1` = a threshold was
breached, `2` = the command could not do what was asked (invalid flag or
`--format` value, unusable baseline, `--since` ref or custom detector).

### Set the policy once in config

Instead of repeating flags in every workflow, set defaults in
`config/debt-tracker.php` — a CLI flag always overrides the config value:

```php
'ci' => [
    'fail_on_grade' => 'C',
    'max_score'     => 500,
],
```

### GitHub Actions

```yaml
- name: Technical debt gate
  run: php artisan debt:scan --fail-on-grade=C
```

### Adopting the gate on existing debt

Fail only on debt added after today, without cleaning up the backlog first:

```bash
php artisan debt:scan --generate-baseline   # writes debt-baseline.json; commit it
php artisan debt:scan --baseline            # exit 1 on any item not in the baseline
```

Items are matched by type, file, class and method (not line number), so edits
above existing debt do not trip the gate; fixing debt never does. Pass a path
(`--baseline=ci/debt.json`) to use another file. Regenerate the baseline after
moving or renaming files. A missing or invalid baseline exits `2`, as does a
baseline written by 2.x (regenerate it with `--generate-baseline`). With
`--format=agent` the JSON gains a `new_items` list. `--fail-on-grade` /
`--max-score` still apply alongside `--baseline`.

> **Note on `debt:summary`:** without any gate flag or `ci` config, `debt:summary`
> keeps its historical exit codes (`0` for A/B, `1` for C, `2` for D/F). Passing a
> gate flag (or setting the `ci` config) switches it to the gate's `0`/`1` scheme.

---

## Ignoring an item

```php
// @debt-ignore security the value is a fixed test fixture
$password = 'secret';
```

`// @debt-ignore <type>[,<type>] <reason>` on the flagged line or on the line
above it. Above a class or method (no blank line between) it covers the whole
block. Types: `todo`, `complexity`, `coverage`, `n1_queries`, `security`,
`dead_code`, or a custom detector's name. Reports show the ignored count.

- The reason is required. Without one the comment does nothing and is reported
  as a todo item.
- For a TODO, put the directive on the line **above** it. Written after the text
  in the same comment (`// TODO fix // @debt-ignore todo later`) it is ignored
  silently.
- On a method with attributes, a directive trailing the signature line does not
  suppress the method's items; put it above the method.
- Dependency items come from `composer.json`, which has no comments, so they
  cannot be ignored.

---

## Custom detectors

List classes implementing
`TechRaysLabs\DebtTracker\Detectors\Contracts\DetectorInterface`:

```php
'custom_detectors' => [App\Debt\MyDetector::class],
```

They are resolved from the container and work with `--only`, reports, the
baseline and MCP. Names and item types use letters, digits, `_` and `-`; make
the two equal. To turn one off, use its `isEnabled()` or remove it from the
list (the `detectors` toggles apply to built-in detectors only). A class that
cannot be used fails the scan (exit `2`); a detector that throws is named once
on stderr and the scan continues.

---

## Coverage from a Clover report

```php
'coverage' => ['clover_path' => 'coverage/clover.xml'],
```

```bash
./vendor/bin/pest --coverage-clover=coverage/clover.xml
php artisan debt:scan
```

Public methods the report shows as not executed are flagged. Files absent from
the report use the test file heuristic. A relative path is resolved from the
project root. A report that cannot be read is reported on stderr.

---

## AI commands

Two commands use an AI provider with your own key. Both are opt-in: nothing is
sent unless a driver, key and model are set, and each asks before sending.

> **These commands send your source code to a third-party provider** (Anthropic,
> OpenAI, or whatever `base_url` points to). Check that you are allowed to.

```ini
DEBT_TRACKER_AI_DRIVER=anthropic   # or openai (also OpenAI-compatible APIs)
DEBT_TRACKER_AI_KEY=
DEBT_TRACKER_AI_MODEL=
DEBT_TRACKER_AI_BASE_URL=          # optional; https, or http on localhost
```

### `debt:explain`

```bash
php artisan debt:explain app/Services/PaymentService.php 88
```

Explains why the debt at that line matters, its risk and urgency. `--force`
skips the question; without a terminal it is required. Exit `2` on any refusal
or failed request.

### `debt:fix`

```bash
php artisan debt:fix            # dry run: prints a diff, writes nothing to your project
php artisan debt:fix --apply    # writes the fixes to a new branch, uncommitted
```

Takes the `ai.max_items` (default 10) highest scoring `todo`, `complexity`,
`security`, `dead_code` and `n1_queries` items, sends one request per file and
prints a diff. `--dry-run` is accepted and is the default; `--force` works as
above.

With `--apply`, **the diff shown is what gets written**: the fixes go to a new
`debt-fix/YYYY-MM-DD` branch (`-2`, `-3` if taken) and are left uncommitted.
Nothing is committed, pushed or stashed. It needs a clean git tree with no
merge, cherry-pick, revert or rebase in progress, and does not run in
production. A file that is not committed as it is on disk, or that changes while
the fix is being made, is left alone.

A reply is rejected if it adds hidden or bidi characters, has a syntax error,
drops a class, function or method (private methods may go for `dead_code`), or
says in a comment that code was left out. These checks are not a review: a bare
`// ...` elision, or changed behaviour, can still get through. **Read the diff
and run your tests.**

Exit `2` when the command is refused or every request fails, and with `--apply`
when there were fixes but none was written. Very large files can exceed
`ai.max_tokens` (the reply is then refused) or PHP's memory limit.

### What is and is not sent

- Sent: the file's path, its full source, and the descriptions of its debt items.
- Only `.php` files inside the project.
- Never files in `vendor`, `node_modules`, `storage`, `bootstrap/cache` or your
  `exclude_paths`. **The default `exclude_paths` includes
  `app/Http/Middleware`**, so middleware cannot be explained or fixed unless you
  remove it.
- `.env` files and files that look like they hold credentials are not sent.

**The secret check is pattern matching and will not catch every secret.** Known
misses include: generic names such as `$key`, `$pin` or `$salt`;
`env('STRIPE_KEY', 'literal')`; a literal that is only `return`ed; positional
arguments such as `new PDO($dsn, 'user', 'literal')` or
`withBasicAuth('user', 'literal')`; and literals wrapped as in
`Hash::make(trim('literal'))` or `Str::of('literal')`. Keep secrets out of
source files.

---

## Configuration

```php
// config/debt-tracker.php

return [
    'scan_paths' => ['app'],
    'exclude_paths' => ['app/Http/Middleware', 'vendor'],

    'thresholds' => [
        'method_length'        => 30,   // lines
        'class_length'         => 500,  // lines
        'max_public_methods'   => 20,
        'nesting_depth'        => 4,
        'complexity_per_method'=> 10,
    ],

    // Highest score per 1,000 lines for each grade; above D is F.
    'grades' => ['A' => 10, 'B' => 30, 'C' => 60, 'D' => 100],

    'cost' => [
        'hours_per_point' => 0.25,
        'hourly_rate'     => null, // set to show $ estimates
    ],

    'detectors' => [
        'todos'        => true,
        'complexity'   => true,
        'coverage'     => true,
        'dependencies' => true,
        'n1_queries'   => true,
        'security'     => true,
        'dead_code'    => true,
    ],

    'custom_detectors' => [],
    'git'      => ['enabled' => true, 'blame_timeout' => 30], // seconds
    'coverage' => ['clover_path' => null],
    'pulse'    => ['enabled' => true],
    'ci'       => ['fail_on_grade' => null, 'max_score' => null],

    'ai' => [
        'driver'     => env('DEBT_TRACKER_AI_DRIVER'),
        'api_key'    => env('DEBT_TRACKER_AI_KEY'),
        'model'      => env('DEBT_TRACKER_AI_MODEL'),
        'base_url'   => env('DEBT_TRACKER_AI_BASE_URL'),
        'max_items'  => 10,    // items per debt:fix run
        'max_tokens' => 16000, // reply limit per request
    ],

    // Also: 'ai_co_authors', see AI-Authorship Visibility below.

    'n1_ignore_properties'     => ['id', 'uuid', 'created_at', 'updated_at', 'deleted_at'],
    'security_exclude_paths'   => ['tests', 'database/seeders'],
    'dead_code_ignore_methods' => [],

    'export' => [
        'path'      => base_path('DEBT_REPORT.md'),
        'json_path' => base_path('DEBT_REPORT.json'),
        'sarif_path' => base_path('debt.sarif'),
    ],
];
```

---

## Laravel Pulse Integration

Laravel Debt Tracker ships with four built-in Pulse dashboard cards. No extra package needed — the cards activate automatically when `laravel/pulse` and `livewire/livewire` are present in your app.

> **Requirements**
> - `laravel/pulse ^1.0` — tested with v1.0 through v1.7
> - `livewire/livewire ^3.0` — pulled in automatically as a dependency of Pulse
> - **MySQL 8 or MariaDB** — MySQL 9 is not currently supported due to a bug in Pulse's `DatabaseStorage` where `key_hash` is omitted from INSERTs on MySQL 9, causing a strict-mode constraint failure. Track progress at [laravel/pulse#476](https://github.com/laravel/pulse/issues/476) (or check the Pulse changelog for a fix).
>
> Neither package is a hard dependency of `laravel-debt-tracker`. Install them in your app and the integration activates on its own.

| Card | Component tag | What it shows |
|---|---|---|
| **Debt Summary** | `<livewire:debt-tracker-summary-card>` | Current grade (A–F), total score, estimated hours, category breakdown |
| **Score Over Time** | `<livewire:debt-tracker-score-card>` | Debt score trend chart — see when PRs made things worse |
| **Hottest Files** | `<livewire:debt-tracker-files-card>` | Top 10 files by debt score, updated every scan |
| **Top Debt Authors** | `<livewire:debt-tracker-authors-card>` | Top 10 authors by total debt score via git blame |

### Setup

**1. Publish the card views** (optional — only needed to customise them):

```bash
php artisan vendor:publish --tag=debt-tracker-pulse-views
```

**2. Add the cards to your Pulse dashboard** in `resources/views/vendor/pulse/dashboard.blade.php`:

```blade
<livewire:debt-tracker-summary-card cols="2" />
<livewire:debt-tracker-score-card cols="4" />
<livewire:debt-tracker-files-card cols="3" />
<livewire:debt-tracker-authors-card cols="3" />
```

> The `cols` values above fill a standard 12-column Pulse grid row. Adjust to your layout.

**3. Populate the cards** — run a scan:

```bash
php artisan debt:scan
```

Cards update automatically every time `debt:scan` runs.

### Scheduled scans

To keep your dashboard up to date automatically, schedule `debt:scan` in `routes/console.php`:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('debt:scan')->daily();
```

### Disabling Pulse push

To run ad-hoc scans without updating the dashboard, set in `config/debt-tracker.php`:

```php
'pulse' => [
    'enabled' => false,
],
```

---

## How Scoring Works

Each detected debt item gets a **base score** multiplied by an **age multiplier**:

```
Item Score = Base Weight × Age Multiplier
```

| Debt Type | Base Score |
|---|---|
| TODO / FIXME | 2 |
| Long method | 5 |
| God class | 15 |
| Deep nesting | 4 |
| High cyclomatic complexity | 2 per point over the threshold |
| Untested class | 8 |
| Untested public method | 4 |
| Outdated major dep | 10 per major version behind |
| Outdated minor dep | 3 |
| Abandoned package | 20 |
| N+1 property fetch | 6 |
| N+1 chained query | 10 |
| Dangerous function call (eval/exec) | 20 |
| Unsafe unserialize | 20 |
| Hardcoded credential | 15 |
| SQL concatenation | 15 |
| Weak hashing (md5/sha1) | 10 |
| Debug leakage (dd/dump) | 5 |
| Unused private method | 8 |
| Unused private property | 5 |
| Unused private constant | 3 |

| Debt Age | Multiplier |
|---|---|
| < 30 days | 1.0× |
| 30–90 days | 1.5× |
| 90–180 days | 2.0× |
| 180+ days | 3.0× |

The grade comes from **debt density**: non-dependency points per 1,000 scanned
lines, so a large codebase is not graded worse just for being large.

| Density (points per 1,000 lines) | Grade |
|---|---|
| up to 10 | A — Healthy |
| up to 30 | B — Manageable |
| up to 60 | C — Concerning |
| up to 100 | D — Critical |
| above 100 | F — Emergency |

Change the bounds with the `grades` config key. `--max-score` still works on the
total score.

---

## AI-Authorship Visibility

Is your AI coding agent your top debt author? `debt:scan` already attributes
every item to its git-blame author — as of v2.1.0, it also detects when that
commit carries a `Co-authored-by:` trailer for a known AI coding tool
(Claude Code, GitHub Copilot, Cursor, Aider, Codex, and Devin, out of the
box), and splits the leaderboard accordingly.

No new flag, no new command — it's pure `git log`/`git blame` parsing on top
of the existing author leaderboard:

```bash
php artisan debt:scan
```

```
  Top Debt Authors:
  ┌──────────────────────────┬────────────┐
  │ Author                   │ Debt Score │
  ├──────────────────────────┼────────────┤
  │ Jane Doe                 │        142 │
  └──────────────────────────┴────────────┘

  Top AI-Assisted Tools:
  ┌──────────────────────────┬────────────┐
  │ Tool                     │ Debt Score │
  ├──────────────────────────┼────────────┤
  │ Claude                   │        340 │
  └──────────────────────────┴────────────┘
```

Both tables appear in the terminal report, `--export=markdown` (`## Debt by
AI Tool`), `--export=json` (top-level `ai_tools` array), and as an `ai_tool`
field on every item in `--format=agent` — so your agent can ask "was this
debt AI-introduced?" directly.

### Recognizing a custom tool

Extend or override the default keyword map in `config/debt-tracker.php`:

```php
'ai_co_authors' => [
    'Claude' => ['claude', 'anthropic'],
    'GitHub Copilot' => ['copilot'],
    'Cursor' => ['cursor'],
    'Aider' => ['aider'],
    'Codex' => ['codex', 'openai'],
    'Devin' => ['devin'],
    'Internal Bot' => ['internal-bot'], // your own addition
],
```

Each entry's keywords are matched case-insensitively against the trailer's
name and email.

---

## Reports

### Markdown

The exported `DEBT_REPORT.md` includes a shields.io badge you can embed in your README:

```markdown
![Debt Grade](https://img.shields.io/badge/Debt%20Grade-C-yellow)
```

### JSON

`DEBT_REPORT.json` uses a stable schema suitable for CI dashboards or custom tooling:

```json
{
  "generated_at": "2026-06-09T19:49:00+00:00",
  "grade": "B",
  "total_score": 141,
  "density": 18.2,
  "estimated_hours": 35.3,
  "file_count": 18,
  "item_count": 21,
  "ignored_count": 0,
  "by_category": [...],
  "authors": [{"author": "Jane Doe", "debt_score": 87}, ...],
  "ai_tools": [{"tool": "Claude", "debt_score": 34}, ...],
  "top_files": [...],
  "top_classes": [...],
  "items": [...],
  "meta": { "package": "techrays-labs/laravel-debt-tracker", "url": "..." }
}
```

---

## Contributing

Contributions are welcome!

- Read [CONTRIBUTING.md](CONTRIBUTING.md) for setup instructions, coding standards, and how to add a new detector
- Read [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md) before participating in discussions or submitting contributions
- Report security vulnerabilities privately via [SECURITY.md](SECURITY.md) — do not open a public issue
- Use the [Bug Report](https://github.com/techrays-labs/laravel-debt-tracker/issues/new?template=bug_report.md) or [Feature Request](https://github.com/techrays-labs/laravel-debt-tracker/issues/new?template=feature_request.md) issue templates

```bash
git clone https://github.com/techrays-labs/laravel-debt-tracker
cd laravel-debt-tracker
composer install
./vendor/bin/pest
```

---

## License

MIT · © [Techrays Labs](https://techrayslabs.com)

---

<p align="center">
  Built with ❤️ by <a href="https://techrayslabs.com"><strong>Techrays Labs</strong></a> · Ahmedabad, India<br>
  <sub>We build software and the teams that build software.</sub>
</p>
