# Upgrade Guide

## Upgrading to 3.0 from 2.x

3.0 has breaking changes, and the `2.x` line is now end of life.

1. **Requirements:** PHP 8.3+ and Laravel 12 or 13. On PHP 8.2 or Laravel 10/11, upgrade those first.
2. Bump the constraint:

   ```bash
   composer require --dev "techrays-labs/laravel-debt-tracker:^3.0"
   ```

3. **Regenerate your baseline**, if you use one. 2.x baselines exit `2`:

   ```bash
   php artisan debt:scan --generate-baseline
   ```

4. **Replace `--format=compact`.** It is removed, and `debt:scan` / `debt:summary` now exit `2` on any unknown `--format` value.
5. **Check your gate.** The grade now comes from score per 1,000 lines (A up to 10, B up to 30, C up to 60, D up to 100, then F), not the total score, so your grade may change. Tune it with the `grades` config key. `--max-score` is unchanged. Dependency points no longer count towards the grade, so `--fail-on-grade` ignores them and `--only=dependencies` grades A. The exit codes `debt:summary` returns without a gate (0 for A/B, 1 for C, 2 for D/F) follow the new grade.

Also changed:

- `detectors.git_age` is removed. A leftover key in a published config is ignored; new keys (`grades`, `coverage`, `custom_detectors`, `ai`, `export.sarif_path`) have defaults, so republishing is optional.
- Class names in items (`className`, agent `class_name`) are fully qualified.
- The agent `schema_version` is `1.1`; fields were only added.
- The `debt:summary` line now includes `Density`; update anything that parses it.
- Coverage exclusions are additive: setting `exclude_paths` no longer drops the built-in ones, so coverage debt for `app/Http/Middleware`, `app/Providers` and `app/Console/Kernel.php` disappears.

See [CHANGELOG.md](CHANGELOG.md) for what is new.

## Upgrading to 2.0 from 1.x

**No code or config changes required — upgrade by bumping the version constraint.**

v2.0.0 is additive-only. Every existing command, config key, CLI flag, and
export schema (`--export=markdown`, `--export=json`) behaves exactly as it
did in 1.3.x. The major version bump is a support-policy decision, not a
breaking-change signal: it resets the "only the current release is
supported" clock, so **all `1.x` releases are now end of life** (see
[CHANGELOG.md](CHANGELOG.md) and [SECURITY.md](SECURITY.md)).

```bash
composer require --dev "techrays-labs/laravel-debt-tracker:^2.0"
```

That's the whole migration. Nothing to publish again, no config keys to add
or rename, no class to update a reference to.

### What's new (all opt-in)

- **`--format=agent`** on `debt:scan` / `debt:summary` — a versioned JSON
  contract for AI coding agents. Existing output (the terminal report,
  `--export=markdown`, `--export=json`) is unaffected; this is a new flag
  value, not a change to an existing one.
- **`debt:mcp-serve`** — a new artisan command starting a local MCP server.
  Requires a separate `composer require --dev mcp/sdk` — it is not pulled in
  by upgrading the package itself.

See the [Agent / MCP Integration](README.md#agent--mcp-integration) section
of the README for setup.

### If you were already on a pre-1.3 release

You were already unsupported before this release (see the 1.3.0 CHANGELOG
entry). The advice is unchanged: upgrade straight to `^2.0` — there is no
intermediate migration step, since 1.3.x → 2.0.0 itself introduces no
breaking changes.
