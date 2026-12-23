# Changelog

> **Support policy:** The `v3.x` line is actively maintained. `v2.x` and earlier are end of life — no further bug fixes or security patches will be issued for them.

## [3.0.0] - Unreleased

**This release has breaking changes, and the 2.x line is now end of life.** See [UPGRADE.md](UPGRADE.md).

### Changed
- **Breaking:** PHP 8.3+ and Laravel 12 or 13 are now required. PHP 8.2 and Laravel 10/11 are no longer supported.
- **Breaking:** the grade is now based on debt density (non-dependency points per 1,000 scanned lines), not the total score: A up to 10, B up to 30, C up to 60, D up to 100, then F (change with the `grades` config key). Density is shown in the terminal, Markdown, `debt:summary` and Pulse outputs and added as `density` to the JSON and agent formats (agent `schema_version` `1.1`). `--max-score` is unchanged.
- **Breaking:** the baseline file format is now version 2. A 2.x (version 1) baseline exits 2; regenerate it with `debt:scan --generate-baseline`.
- **Breaking:** an item's `className` (`class_name` in the agent format) is now the fully qualified name, and line-level items (TODO, security, N+1, dead code) now carry their class and method. Classes with the same short name are no longer merged. Baselines must be regenerated.
- Faster scans: `git blame` runs once per file instead of once per item, tracked files are listed with one `git ls-files` per scan instead of one per file, and dependency checks only pause between real Packagist requests, not for cached packages.
- PHP files are now parsed with the host PHP version's grammar instead of 8.2.

### Removed
- **Breaking:** `--format=compact` is removed, and `debt:scan` / `debt:summary` now exit 2 on any unknown `--format` value.
- **Breaking:** the unused `detectors.git_age` config key is removed (a leftover key in a published config is ignored).

### Added
- `debt:scan --format=github` prints GitHub Actions annotations (plus `::error` lines for gate failures), and `--export=sarif` writes SARIF 2.1.0 to `export.sarif_path` (default `debt.sarif`). With `--baseline`, both contain only the new items.
- `ai` config (`DEBT_TRACKER_AI_DRIVER`, `_KEY`, `_MODEL`, `_BASE_URL`; `max_items`, `max_tokens`; the base URL must be https, except on localhost) with an `anthropic` / `openai` client and a secret check that keeps `.env` files and files that look like they hold credentials from being sent. The check is pattern matching and cannot promise to catch every secret.
- `debt:fix` (dry run; `--dry-run` is accepted): asks your AI provider to fix the top `ai.max_items` `todo`, `complexity`, `security`, `dead_code` and `n1_queries` items, one request per file, and prints a diff (needs `git`). It writes nothing to your project. The same sending rules and confirmation as `debt:explain` apply, asked once for all files; a file that cannot be sent or a reply that cannot be used is reported as skipped, including one that adds control or bidi characters, drops a class, function or method, or leaves code out behind a comment. Both AI commands show control and bidi characters by name (e.g. `<U+202E>`).
- `debt:fix --apply`: writes those fixes to a new `debt-fix/YYYY-MM-DD` branch (`-2`, `-3` if taken) and leaves them uncommitted; nothing is committed, pushed or stashed. It needs a clean git tree with no merge, cherry-pick, revert or rebase in progress, does not run in production, and exits 2 when there were fixes but none was applied. A file that is not committed as it is on disk (e.g. ignored by git), or that changed while the fix was being made, is left alone.
- `debt:explain {file} {line}` asks your AI provider why the debt at that line matters, its risk and urgency. It sends that PHP file (never one in `vendor`, `node_modules`, `storage`, `bootstrap/cache` or your `exclude_paths`) and the item descriptions, after showing what goes where and asking (`--force` skips the question; without a terminal it is required).
- `debt:scan --since=<ref>`: scan only files changed since the merge base with a git ref, including uncommitted and untracked ones; dependencies are checked only when `composer.json` or `composer.lock` changed. No grade or density is given (agent format: `null`; JSON: grade `N/A`, density `null`), nothing is pushed to Pulse, and `ci.fail_on_grade` is ignored. `--max-score` and `--baseline` work; `--fail-on-grade`, `--generate-baseline`, an unknown ref or missing history (in CI, use `fetch-depth: 0`) exit 2.
- Coverage from a Clover report: set `coverage.clover_path` and public methods the report shows as not executed are flagged. Files absent from the report use the test file heuristic. A report that cannot be read is reported on stderr by `debt:scan` and `debt:summary`.
- Inline ignores: `// @debt-ignore <type>[,<type>] <reason>` on the flagged line or the line above; above a class or method it covers the whole block. Without a reason it does nothing and is reported as a todo item. Reports show the ignored count (`ignored_count` in JSON and agent formats). Dependency items come from `composer.json`, which has no comments, so they cannot be ignored.
- Custom detectors: list classes implementing `DetectorInterface` under `custom_detectors`. They are resolved from the container and work with `--only`, reports, baseline and MCP; a class that cannot be used fails the scan with its name (`debt:scan` and `debt:summary` exit 2). A detector that throws is named once on stderr and the scan continues. `@debt-ignore` accepts a custom detector's name or item type (make them equal, or a lone item type is reported as unknown in files where the detector found nothing).

### Fixed
- A report that cannot be written by `debt:scan --export` now exits 2 (agent format: error code `EXPORT_FAILED`) instead of exiting 1 with exception text.
- A multibyte character at the end of a long TODO, or a source file that is not UTF-8, no longer breaks the JSON export or the agent format.
- Line breaks in file names and detector error messages are replaced by spaces in warnings, so they cannot start a line such as a GitHub workflow command.
- A custom detector that returns something other than debt items is named on stderr like one that throws, and the scan continues.
- `--path`, `debt:show-file`, the MCP tools and `debt:explain` no longer report private methods as unused when a trait outside the given path uses them.
- The `debt_scan` and `debt_show_file` MCP tools reject paths outside the project root.
- The agent format summary no longer drops the first letter of a class without a namespace.
- `debt:fix` skips a reply that adds a `@debt-ignore` comment.
- An unreadable or unparsable PHP file no longer aborts the scan: it is skipped and named on stderr by `debt:scan` and `debt:summary`.
- A line in a class or method docblock (for example a TODO) is now attributed to that class or method.
- Anonymous classes are no longer combined into a single `Anonymous` class row.
- `git.enabled => false` now actually skips git blame.
- The `ai_co_authors` config key is now honoured (it was ignored).
- Setting `exclude_paths` no longer drops the coverage detector's built-in exclusions (`app/Http/Middleware`, `app/Providers`, `app/Console/Kernel.php`), so coverage debt for those files disappears.
- The coverage detector indexes `tests/` once per scan instead of once per class without a matching test file.
- Dead code: private methods used as `[$this, 'x']` / `[self::class, 'x']` callables, and private members used only by a trait, are no longer flagged.

### Upgrade notes
- Upgrade PHP and Laravel first if you are on PHP 8.2 or Laravel 10/11.
- Regenerate your baseline with `debt:scan --generate-baseline`.
- Your grade may change; tune `grades` if needed, and replace any `--format=compact`.

## [2.2.1] - 2026-12-18

No runtime change from 2.2.0. This release exists so the tag points at a commit where the full CI matrix (Laravel 10–13 × PHP 8.2–8.5) is green.

### Fixed
- Tests: the `new_items` agent-format test failed on Laravel 10 because `$this->artisan()` leaves a mocked console output bound there, so a later `Artisan::output()` came back empty. It now uses `Artisan::call()` throughout.

### Changed
- CI: the Tests workflow can now be run manually (`workflow_dispatch`).
- The landing page now covers the baseline gate.

## [2.2.0] - 2026-12-18

### Added
- Baseline gate: `debt:scan --generate-baseline[=path]` snapshots current debt and `debt:scan --baseline[=path]` exits 1 on any item not in that snapshot (default file `debt-baseline.json`). An item's identity is type + file + class + method; line numbers and descriptions are ignored, so shifting code does not trigger failures, and fixing debt never does. Regenerate the baseline after moving or renaming files. With `--format=agent` the payload gains `new_items`. A missing or invalid baseline exits 2.

### Fixed
- The project root is now resolved through symlinks before scanning, so relative file paths in reports and baselines are stable when the checkout is reached through a symlink (for example a Deployer `current/` directory).

### Changed
- CI now runs PHPStan and Pint on every push and pull request.
- `DependencyDetector` checks that `composer.json` exists before reading it, matching how it already reads `composer.lock` and its cache file.
- Tests: `DependencyDetectorTest` cleans up its temp directories recursively (they were being left behind, with six PHP warnings per run).

## [2.1.1] - 2026-11-12

### Fixed
- `debt:mcp-serve` now works with `mcp/sdk` 0.10. That release moved `Mcp\Server` to `Mcp\Server\Server`, so a fresh `composer require --dev mcp/sdk` made the command report the SDK as "not installed".

### Security
- `mcp/sdk` constraint raised from `^0.8` to `^0.10`. Every 0.8.x release is affected by [GHSA-f4rf-6ghj-mhr6](https://github.com/modelcontextprotocol/php-sdk/security/advisories/GHSA-f4rf-6ghj-mhr6) (OAuth middleware memory exhaustion). `debt:mcp-serve` is stdio-only and never loaded that middleware, but the vulnerable range is no longer installable. If you installed the SDK for 2.0/2.1, run `composer require --dev "mcp/sdk:^0.10"`.

### Added
- **PHP 8.5 support** — tested in CI against Laravel 12 and 13.

### Changed
- Removed a redundant `method_exists()` guard around `Pulse::ingest()` (present since Pulse 1.0).
- CI now really tests each Laravel line. The workflow declared a Laravel 10–13 matrix but never used the value, so every job installed the latest Laravel. Each job now pins `laravel/framework` to its matrix version, on the PHP versions that Laravel line supports.
- Dev dependencies: `larastan/larastan` widened to `^2.9|^3.0` and `phpstan/phpstan` to `^1.12|^2.0`, so the dev toolchain installs on Laravel 10.
- CI: `shivammathur/setup-php` pinned to v2.40.0.

## [2.1.0] - 2026-09-19

### Added
- **AI-authorship visibility** — debt score now splits by human vs. AI-assisted commits, alongside the existing git-blame author leaderboard.
  - `GitBlameReader::getLineAiTool()` resolves the commit that introduced a line via `git blame`, then reads its `Co-authored-by:` trailer(s) via `git log`'s `%(trailers:...)` format specifier and matches them against a configurable `ai_co_authors` map. Pure git-log parsing — no new dependency.
  - Recognizes Claude, GitHub Copilot, Cursor, Aider, Codex, and Devin out of the box; the `ai_co_authors` config key lets you add an in-house bot or any tool not listed by default.
  - New `DebtItem::$aiTool` (nullable, additive) — populated by the five line-level detectors (`todos`, `complexity`, `n1_queries`, `security`, `dead_code`). `coverage` intentionally stays untouched — it already has no single line to blame for a whole-class finding, so `aiTool` stays `null` there too, same as `gitAuthor`.
  - New `ScanResult::$byAiTool` / `topAiTools()`, built by `DebtTracker::scan()` alongside the existing `byAuthor`/`topAuthors()` — fully additive, defaults to `[]`.
  - `debt:scan`'s terminal output gains a "Top AI-Assisted Tools" table right after "Top Debt Authors" (hidden when empty). `MarkdownReporter` gains a matching "## Debt by AI Tool" section. `JsonReporter` gains a top-level `ai_tools` array and a per-item `ai_tool` field.
  - `--format=agent` items gain the same `ai_tool` field, so an agent can ask "was this debt AI-introduced?" directly from `debt_scan`/`debt_show_file`/`debt_show_class`.

## [2.0.0] - 2026-09-18

**All versions prior to 2.0 are now end of life.** See the Support policy note
above and [UPGRADE.md](UPGRADE.md) — this release is additive-only, so
upgrading is a version-constraint bump with no code or config changes.

### Added
- **Agent-facing interface** — a stable, machine-readable output contract and a local MCP server, so AI coding agents (Claude Code, Cursor, GitHub Copilot) query real debt data instead of approximating it with grep.
  - **`--format=agent`** on `debt:scan` and `debt:summary` — prints a single versioned JSON document to stdout, independent of the existing `--export=json` schema. No progress bar, tables, or other output is mixed into stdout in this mode.
    - Every response includes `schema_version` (`"1.0"`, versioned independently of the package's own semver).
    - Every debt item includes `file`, `line_range`, `type`, `final_score`, `age_band`/`age_days`, `class_name`/`method_name` where applicable, and a one-sentence natural-language `summary`.
    - A `priority` array — the top-scored items, capped by the new `--limit=N` flag (default `10`) — reserved for hotspot/churn-weighted sorting in a future release without a breaking change to the field.
    - A zero-item scan returns the full schema with empty `items`/`priority` arrays. An internal failure returns `{"error": {"code", "message"}}` and nothing else on stdout, with a non-zero exit code.
    - Existing CI gate flags (`--fail-on-grade`, `--max-score`) still control the exit code in agent format; only invalid flag input or an internal error changes the payload to the error shape.
    - New `TechRaysLabs\DebtTracker\Agent\AgentFormatSerializer` and `AgentSummaryBuilder`, tested and versioned separately from `Reports\JsonReporter` — a regression test pins `--export=json`'s existing byte shape so the two can never silently couple.
  - **`debt:mcp-serve`** — starts a local, read-only MCP server over stdio, exposing exactly four tools backed by the same scan/gate logic as the CLI:
    - `debt_scan`, `debt_show_file`, `debt_show_class`, `debt_gate_check`.
    - No tool accepts a shell command, a file path outside the scanned project, or performs a write — enforced by an integration test against the real MCP protocol, not just documentation.
    - Requires the new `mcp/sdk` package (official PHP MCP SDK), added as `suggest`-only — same pattern as the optional Pulse integration. A plain `composer require --dev techrays-labs/laravel-debt-tracker` install pulls in nothing new.
  - New README "Agent / MCP Integration" section with copy-pasteable registration snippets for Claude Code, Cursor, and a generic MCP client, and a worked `debt_scan` → `debt_show_file` example transcript.

### Changed
- `--format` on `debt:scan` (previously declared but never read anywhere — `full`/`compact` were no-ops) now has real behavior for the new `agent` value. `full`/`compact` remain unchanged no-ops.
- `GateResult` gained additive `gradeBreached`/`scoreBreached` booleans (default `false`) so `debt_gate_check` can report which threshold breached as structured data, alongside the existing human-readable `reasons`.

### Fixed
- **Memory exhaustion on large projects** — `debt:scan` (and now `debt:mcp-serve`) could fatally crash partway through a scan of a ~1,000+ file project. `AstParser` was caching every parsed AST for the life of a scan, with a 0% hit rate in practice (each file is only ever parsed once per scan), so memory usage grew unbounded until PHP's `memory_limit` was exhausted. Found via this release's own QA-4 large-repo testing; verified fix scans a real 1,700-file project in ~10s with no crash.

### Internal
- Extracted `TechRaysLabs\DebtTracker\Gating\GateOptions` (grade/score validation) out of the `ResolvesGateOptions` command trait, and `TechRaysLabs\DebtTracker\Support\DebtResultLookup` (file/class lookup) out of `ShowFileCommand`/`ShowClassCommand` — both now shared by the CLI commands and the corresponding MCP tools, so there is one implementation of each, not two.
- Bumped `guzzlehttp/guzzle`, `guzzlehttp/psr7`, `league/commonmark`, and `livewire/livewire` (dev dependencies) to clear 22 pre-existing security advisories surfaced by `composer audit` when `mcp/sdk`'s transitive dependencies were resolved.

## [1.3.1] - 2026-07-23

### Added
- **CI Debt Gate** — block merges when technical debt breaches an absolute policy.
  - New `--fail-on-grade=<A-F>` flag on `debt:scan` and `debt:summary` — exits `1` when the grade is that letter or worse.
  - New `--max-score=<int>` flag on `debt:scan` and `debt:summary` — exits `1` when the total debt score exceeds the value. If both flags are set, the gate fails when either is breached.
  - Invalid flag input (unknown grade letter or non-numeric score) exits `2`.
  - New `ci` config block (`fail_on_grade`, `max_score`, both `null` by default) sets the policy once; CLI flags override the config.
  - New `TechRaysLabs\DebtTracker\Gating\DebtGate` evaluator, `GateResult` value object, and `ResolvesGateOptions` command trait.
  - `GradeResolver::rank()` exposes grade severity ordering (A=1 … F=5).

### Changed
- `debt:scan` now returns exit code `1` when a configured gate threshold is breached (previously always `0`). With no gate configured, it still returns `0`.

### Notes
- `debt:summary` default exit codes are **unchanged** (`0` = A/B, `1` = C, `2` = D/F) unless a gate flag or `ci` config is provided, in which case the gate's `0`/`1` scheme applies.

## [1.3.0] - 2026-06-11

### Added
- **Laravel Pulse integration** — built-in, zero extra package required. Activates automatically when `laravel/pulse ^1.0` and `livewire/livewire ^3.0` are installed in the host app. Tested with Pulse v1.0–v1.7
- **Four Pulse dashboard cards:**
  - `debt-tracker-summary-card` — current grade (A–F), total score, estimated hours, and category breakdown
  - `debt-tracker-score-card` — debt score trend chart — see when PRs made things worse
  - `debt-tracker-files-card` — top 10 files by debt score, updated every scan
  - `debt-tracker-authors-card` — top 10 authors by total debt score via git blame
- `debt:scan` now pushes results to Pulse automatically after every run (gated by `pulse.enabled` config key, default `true`)
- New `pulse.enabled` config key — set to `false` to disable Pulse push without uninstalling Pulse
- `laravel/pulse ^1.0` and `livewire/livewire ^3.0` added to `suggest` in `composer.json`
- Pulse card views are publishable: `php artisan vendor:publish --tag=debt-tracker-pulse-views`

### Fixed
- `DebtPulseIngestor` now explicitly calls `Pulse::ingest()` after writing entries when running in a console context. Pulse normally flushes its in-memory buffer via an HTTP terminating hook — without the explicit `ingest()` call, data written by `debt:scan` would be lost. The call is guarded by `method_exists()` for forward compatibility

### Known Issues
- **MySQL 9 not supported for Pulse integration** — Pulse 1.7.x omits `key_hash` from `pulse_entries` INSERTs on MySQL 9, causing a strict-mode constraint failure (`Field 'key_hash' doesn't have a default value`). This is a bug in Pulse's `DatabaseStorage::requiresManualKeyHash()` which only enables manual hashing for SQLite, not MySQL 9. Use MySQL 8 or MariaDB until an upstream fix is available

## [1.2.4] - 2026-06-09

### Fixed
- `exclude_paths` path patterns (`Modules/User/tests`, `Modules/*/tests`) now work correctly when `scan_paths` points inside a subdirectory (e.g. `['Modules']`). The v1.2.3 fix used Symfony Finder's `notPath()` which measures against the *relative* path from the `in()` root — so when scanning `in('Modules/')`, relative paths start with `User/…` and `Modules/User/tests` was never found. Exclusion is now applied against the **absolute path** (`getRealPath()`) of each file, which always contains the full directory chain regardless of scan root. This fixes the nWidart/laravel-modules layout where `Modules/` sits at the same level as `app/`

## [1.2.3] - 2026-06-09

### Fixed
- `exclude_paths` now supports path-based patterns (e.g. `Modules/User/tests`) and glob wildcards (e.g. `Modules/*/tests`) — previously `Finder::exclude()` was used for all entries, which only understands bare directory basenames and silently ignored anything containing a `/`
- `security_exclude_paths` and the coverage detector's excluded paths also support glob wildcards
- Added `src/Support/PathMatcher` — shared utility that normalises path separators and converts `*` to a single-segment regex so exclusion patterns work consistently across all detectors

## [1.2.2] - 2026-06-09

### Fixed
- `laravel/prompts` version constraint broadened from `^0.1|^1.0` to `^0.1|^0.2|^0.3` — the previous constraint excluded `0.3.x` which Laravel 12 and 13 ship with, causing `composer install` to fail on fresh installs

## [1.2.1] - 2026-06-09

### Improved
- Real-time per-file progress bar during `debt:scan` using `laravel/prompts` — no more silent wait on large projects
- Polished CLI: `intro()` header replaces ASCII art box, `outro()` shows grade + score on completion, export paths shown via `note()`
- Added `laravel/prompts` as an explicit dependency (was previously transitive via `laravel/framework`)
- `debt:scan` signature updated to document `security` and `dead_code` in the `--only` help text

## [1.2.0] - 2026-06-09

### Added
- Security Smell Detector: flags `eval()`/`shell_exec()`/`exec()`, hardcoded credentials, `md5()`/`sha1()` on password-like variables, SQL string concatenation, `unserialize()` on variable input, and `dd()`/`var_dump()` debug leakage
- Dead Code Detector: flags unused `private` methods (score 8), properties (score 5), and constants (score 3) within their own class; skips magic methods, Laravel lifecycle methods, and constructor-promoted properties
- Git Author Leaderboard: all debt items are grouped by git blame author and surfaced as a "Top Debt Authors" table in terminal output, a `## Debt by Author` section in Markdown reports, and an `authors` array in JSON reports
- `detectors.security` and `detectors.dead_code` config keys (both default `true`)
- `security_exclude_paths` config key — files whose path contains any listed string are skipped by the security detector (default: `['tests', 'database/seeders']`)
- `dead_code_ignore_methods` config key — extra method names to never flag as dead code

## [1.1.1] - 2026-06-08

### Fixed
- Dependency detector no longer flags packages as outdated when the installed version is newer than what Packagist reports as latest (e.g. `laravel/framework 13.14.0` was incorrectly flagged as behind `10.50.2`)

## [1.1.0] - 2026-06-08

### Added
- N+1 query detector: flags Eloquent lazy-load patterns inside `foreach` loops and collection iterators (`->each()`, `->map()`, `->filter()`)
- JSON export: `php artisan debt:scan --export=json` writes `DEBT_REPORT.json`
- `--export=markdown,json` runs both exports in a single scan
- `n1_queries` detector toggle and `n1_ignore_properties` config keys
- `json_path` export config key

## [1.0.0] - 2025-06-03

### Added
- Initial release
- TODO/FIXME/HACK/XXX/TEMP/REFACTOR detection
- Cyclomatic complexity analysis
- God class and long method detection
- Deep nesting detection
- Missing test coverage heuristic
- Outdated dependency detection via Packagist API
- Git blame age enrichment
- Terminal reporter with colored output
- Markdown report export
- `debt:scan`, `debt:summary`, `debt:show-file`, `debt:show-class` commands
