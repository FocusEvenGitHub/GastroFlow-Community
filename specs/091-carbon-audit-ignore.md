# Spec 091 — Ignore the two Carbon advisories in `composer audit`

Reduced spec: CI configuration, no application change.

## Metadata

- Status: Implemented
- Created: 2026-12-13
- Updated: 2026-12-13
- Owner: FocusEven
- Related issue: CI failing on PR #86 (spec 090)
- Related branch: `fix/091-carbon-audit-ignore`

## Context

On 2026-12-02 two advisories were published against `nesbot/carbon`, the date library the Eloquent ORM uses. Since then, the CI step "Audit dependencies for known vulnerabilities" (`composer audit`) fails on every push. It is how PR #86 (spec 090) failed. `master` would fail the same way.

## Problem

`composer audit --locked` reports, for `nesbot/carbon` 2.73.0:

- `PKSA-f7y1-63y2-26n7` / CVE-2026-141398: `isoFormat()` and `translatedFormat()` take quadratic time in the length of the format string. Affects `>=2.0.0,<=3.15.1`.
- `PKSA-4m8w-st5d-6d84` / CVE-2026-140253: `CarbonInterval::fromString()` takes quadratic time in the number of parts. Affects `>=1.25.0,<=3.15.1`.

No Carbon 2.x release has a fix, and `illuminate/support` 10 requires `nesbot/carbon ^2.67`. A dry run of `composer update nesbot/carbon --with-all-dependencies` on a throwaway copy was refused for that reason. The only real fix is upgrading Illuminate, which is a major-version upgrade out of scope for a hotfix.

## Goals

- CI passes again without hiding any other advisory.
- The decision and the way back are written down.

## Non-goals

- Upgrading Illuminate or Carbon. That is follow-up work, tracked as a Trello card in Backlog.
- Setting Composer's install-time policy (`policy.advisories`). `composer install` from the lockfile, which is what CI and the production image do, is not blocked.

## Current behavior

- `composer.json` has no `config` section. CI runs `composer audit` (`.github/workflows/ci.yml`), which exits 1 on the two advisories.
- `grep -rnE "isoFormat|translatedFormat|CarbonInterval" src bin public` finds nothing. In `vendor/illuminate`, `vendor/slim`, `vendor/monolog` and `vendor/php-di`, the only `::fromString(` is `Ulid`/`Uuid::fromString` in `illuminate/support/Carbon.php`, which is not Carbon's. The affected functions are never reached.

## Proposed behavior

`composer.json` gets `config.audit.ignore` with exactly these two advisory IDs, each with its reason. `composer audit` still lists them as "ignored", with the reason, and exits 0. Any other advisory still fails.

## Functional requirements

1. FR1: `composer audit --locked` exits 0 with the current lockfile.
2. FR2: only the two IDs above are ignored. There is no package-wide ignore and no blanket switch.
3. FR3: `composer validate --strict` still passes.

## Non-functional requirements

Not applicable: no runtime change.

## User flows

Not applicable: no screen or operator change.

## API changes

Not applicable.

## Data model and migrations

Not applicable.

## Architecture and affected components

`composer.json`, `docs/technical-decisions.md` (new row), `docs/commands.md` (CI line), `CHANGELOG.md`.

## Security considerations

The risk is CPU exhaustion if attacker-controlled text reaches one of the three functions. None of them is called by the application or by the framework code it uses. That argument stops holding if code ever starts calling them. The ignore reason says so, and the technical decision records it. Removing the ignore is part of the Illuminate upgrade.

## Backward compatibility

No change to installs, the image or behavior. `composer.lock` is unchanged: `config.audit` does not enter its content hash.

## Acceptance criteria

- AC1: `composer audit --locked --no-interaction` exits 0 and shows both advisories as ignored, each with its reason.
- AC2: `composer validate --strict` exits 0.
- AC3: CI on this branch passes the audit step.

## Implementation plan

1. Add `config.audit.ignore` to `composer.json`.
2. Run `composer validate --strict` and `composer audit --locked`.
3. Add the technical decision, the line in `docs/commands.md` and the CHANGELOG entry.

## Testing and validation strategy

Run AC1 and AC2 locally in the `gastroflow-web` image (Composer 2.11.1). Check AC3 in the PR's CI run.

## Rollout and rollback

It takes effect with the merge. Rollback is reverting the commit, which makes CI fail again.

## Open questions

None.

## Task checklist

- [x] `config.audit.ignore` in `composer.json`
- [x] Technical decision in `docs/technical-decisions.md`
- [x] `docs/commands.md` mentions where the ignored advisories are listed
- [x] CHANGELOG entry ("Não lançado" › Qualidade)
- [x] AC3 observed in CI

## Implementation log

- 2026-12-13: chose `config.audit.ignore` with the object form (ID → reason), so `composer audit` prints the reason next to each ignored advisory.

## Validation evidence

Run in the `gastroflow-web` image (Composer 2.11.1, PHP 8.2.35), against this branch:

- `composer validate --strict` → `./composer.json is valid`, exit 0 (AC2).
- `composer audit --locked --no-interaction` → `Found 2 ignored security vulnerability advisories affecting 1 package`, each with its "Ignore reason", exit 0 (AC1).
- Before the change, the same command exited 1 with both advisories as findings.
- AC3: CI on PR #87 (run 49178932687) passed the `test` job in 2m16s, audit step included.
