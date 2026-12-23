# Contributing

Thank you for helping with SC Killboard. This page says how a change gets in.
[GOVERNANCE.md](GOVERNANCE.md) says who decides, the [Code of Conduct](CODE_OF_CONDUCT.md)
holds for everybody here, and the [roadmap](ROADMAP.md) says what is planned.
[docs/architecture.md](docs/architecture.md) shows how the parts fit together, and
[docs/security-model.md](docs/security-model.md) how they are kept safe.

A security problem never goes into an issue or a pull request: [SECURITY.md](SECURITY.md)
says how to report it privately.

## Before you start

- For a bug, open an issue at <https://github.com/enigm4ticcode/sc-killboard/issues/new/choose>
  and say what you did, what you saw and what you expected.
- For something new, open an issue first, so that nobody builds what will not be taken.
- Never attach your `Game.log` or a capture of the game. They hold your own name, other
  players' names and where you were. Quote only the few lines that show the problem.

## Run it

The [README](README.md#run-it-locally) says how to run the site on your computer with
Docker, and how to run its tests. The Windows app is in [`windows-app/`](windows-app/).

## What a change needs

- **Tests.** A change of what the site or the app does comes with a test that fails
  without it, and a bug fix comes with a test that fails while the bug is there. The site's
  tests are Pest tests in `tests/`; the app's are Go tests next to its code. A pull request
  without them is not merged.
- **The site's checks pass**: `./vendor/bin/sail test`, `./vendor/bin/sail pint --test` and
  `./vendor/bin/sail npm run typecheck`. A change of a query or a migration is also tested
  on Postgres, as the README shows.
- **Enough of the code tested.** CI measures how much of the code the tests run. It fails
  below 95% of the site's PHP statements in `app/`, or below 80% of the app's Go statements,
  leaving out generated code and the fake game that only the tests use.
- **The app's checks pass**, in `windows-app/`: `gofmt -l .` prints nothing, and `go vet`
  and `go test -race` pass. `.github/workflows/windows-app.yml` runs them, and
  `govulncheck` too.
- **The coding standards.** PHP follows Laravel's style as Pint checks it, and declares the
  type of every parameter and return value. Go follows `gofmt` and `go vet`. TypeScript and
  the Vue pages pass the type check in strict mode. CI runs Pint, `gofmt`, `go vet` and the
  type check, and a pull request that fails one of them is not merged.
- **Documents that stay true.** A change that makes a document wrong corrects it in the same
  pull request: the README, SECURITY.md, the pages in `docs/`, and the app's
  [changelog](windows-app/CHANGELOG.md).
- **Every text in every language.** The site speaks nine languages, and each text is in
  `lang/<language>/site.php` for each of them: `en`, `de`, `es`, `fr`, `ko`, `ru`, `uk`,
  `zh-CN` and `zh-TW`; the terms of use are beside it in `terms.php`.
  `tests/Feature/LanguageFilesTest.php` fails when one is missing or has lost a placeholder.
- **Plain words.** A page says what a button does and what to do next, in words a player
  understands without knowing how the site is built.
- **Nothing of CIG's beyond the fankit.** Star Citizen's names, logos and pictures belong to
  Cloud Imperium. The site uses them only as CIG's fankit agreement allows, with its notice
  and its unchanged "Made by the Community" logo.

## Pull requests

- Every change reaches `main` through a pull request. A maintainer who did not write it
  approves it, and the check `laravel-tests` passes before it is merged. Nobody pushes to
  `main` directly.
- Keep one change to one pull request, and say in its description what changes for a
  player and how you tested it.
- A change of what the app does adds a line to the part "Unreleased" of
  [`windows-app/CHANGELOG.md`](windows-app/CHANGELOG.md).
- A merge to `main` deploys the site, once CI has passed on it again. The app is released
  from a tag, as the header of `.github/workflows/windows-app.yml` explains.

## Dependencies

Dependencies are fixed by `composer.lock`, `package-lock.json` and `windows-app/go.sum`, and
the Docker images by their digest, so that every build uses the same ones.

- On every pull request, CI runs `composer audit` and `npm audit`, and on every pull request
  that changes the app `govulncheck` too. A known vulnerability fails the check (for npm, one
  of high severity or more).
- Each week, Dependabot proposes the newer minor and patch versions, grouped by kind
  (`.github/dependabot.yml`). A security update comes at once, in a pull request of its own.
- A new major version is taken on purpose, in a pull request of its own, after its notes
  have been read.

## Licence

SC Killboard is under the MIT License in [LICENSE](LICENSE). By sending a pull request, you
agree that your contribution is under the same licence, and you certify the
[Developer Certificate of Origin 1.1](https://developercertificate.org/): that you wrote the
change, or have the right to send it under this licence. No `Signed-off-by` line is needed.
