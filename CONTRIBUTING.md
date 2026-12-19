# Contributing

Thank you for helping with SC Killboard. This page says how a change gets in.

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
  without it. The site's tests are Pest tests in `tests/`; the app's are Go tests next to
  its code.
- **The site's checks pass**: `./vendor/bin/sail test`, `./vendor/bin/sail pint --test` and
  `./vendor/bin/sail npm run typecheck`. A change of a query or a migration is also tested
  on Postgres, as the README shows.
- **Enough of the code tested.** CI measures how much of the code the tests run. It fails
  below 95% of the site's PHP statements in `app/`, or below 80% of the app's Go statements,
  leaving out generated code and the fake game that only the tests use.
- **The app's checks pass**, in `windows-app/`: `gofmt -l .` prints nothing, and `go vet`
  and `go test -race` pass. `.github/workflows/windows-app.yml` runs them, and
  `govulncheck` too.
- **Every text in every language.** The site speaks nine languages, and each text is in
  `lang/<language>/site.php` for each of them: `en`, `de`, `es`, `fr`, `ko`, `ru`, `uk`,
  `zh-CN` and `zh-TW`. `tests/Feature/LanguageFilesTest.php` fails when one is missing or
  has lost a placeholder.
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

## Licence

SC Killboard is under the MIT License in [LICENSE](LICENSE). By sending a pull request, you
agree that your contribution is under the same licence.
