<p align="center">
  <a href="https://glimpseimg.com"><img src="art/banner.avif" alt="glimpse: ship smaller images, skip the toolchain" width="100%"></a>
</p>

<p align="center">
  Ship smaller images. Skip the toolchain.<br>
  Convert, optimize, resize, thumbnail and analyze images from your terminal.<br>
  The first-party CLI for <a href="https://glimpseimg.com"><strong>glimpseimg.com</strong></a>, the image API for developers.
</p>

<p align="center">
  <a href="https://packagist.org/packages/mathiasgrimm/glimpse-cli"><img src="https://img.shields.io/packagist/v/mathiasgrimm/glimpse-cli?style=flat-square&label=packagist" alt="Latest Version on Packagist"></a>
  <a href="https://github.com/mathiasgrimm/glimpse-cli/actions/workflows/ci.yml"><img src="https://img.shields.io/github/actions/workflow/status/mathiasgrimm/glimpse-cli/ci.yml?branch=main&label=tests&style=flat-square" alt="Tests"></a>
  <a href="https://packagist.org/packages/mathiasgrimm/glimpse-cli"><img src="https://img.shields.io/packagist/dt/mathiasgrimm/glimpse-cli?style=flat-square" alt="Total Downloads"></a>
  <a href="https://packagist.org/packages/mathiasgrimm/glimpse-cli"><img src="https://img.shields.io/packagist/dependency-v/mathiasgrimm/glimpse-cli/php?style=flat-square&label=php" alt="PHP Version"></a>
  <a href="LICENSE"><img src="https://img.shields.io/packagist/l/mathiasgrimm/glimpse-cli?style=flat-square" alt="License"></a>
</p>

---

Shipping images means wrangling ImageMagick, libvips, mozjpeg, cwebp and avifenc: compiled binaries that differ between your laptop, your teammate's laptop, and CI. **glimpse replaces all of them with one command**, with zero binary dependencies. The heavy lifting happens on the [Glimpse API](https://glimpseimg.com): stateless, nothing stored, your bytes never linger. Run it with [cpx](https://github.com/laravel/cpx#installation):

```bash
cpx mathiasgrimm/glimpse-cli convert banner.png --format=avif
```

```
Wrote banner.avif (image/avif, 24.2 KB, 3200x840)
```

Image commands work with the built-in public token. Use `glimpse auth` or set `GLIMPSE_TOKEN` for higher limits. Account and usage commands require a personal token. Both workflow modes can run without `GLIMPSE_TOKEN`. Transform and info commands upload your image; analyze and check send image measurements.

Use `glimpse analyze` to estimate the output size for each format before
converting. It sends image measurements without uploading your image:

<p align="center">
  <img src="art/terminal.avif" alt="glimpse analyze and convert running in a terminal" width="100%">
</p>

Run `glimpse` with no arguments to see everything it can do:

<p align="center">
  <img src="art/cli-banner.avif" alt="the glimpse banner and command list printed when running glimpse without arguments" width="100%">
</p>

## Keep an original image

From your Git repository root, restore an image and skip it in future checks:

```bash
cpx mathiasgrimm/glimpse-cli skip public/img/hero.png
```

This restores the image from `HEAD` and records `via: "skip"` in the baseline.
Use `--from=COMMIT` to restore from another commit. The original must exist
in Git. If it does not, the command leaves the file unchanged.
The image stays skipped until its contents change.

On an automatic optimization PR, open **Files changed** and add an inline
comment on the image:

```text
glimpse skip
```

The workflow restores the original and updates the same PR. You need
repository write access. See [automatic optimization](https://glimpseimg.com/docs/cli/automatic-optimization)
for setup and details.

## Keep the workflows up to date

`glimpse init` pins the optimization workflow to the exact commit of a release. The version is in the comment behind it. There are two ways to get new versions:

- **Dependabot (recommended).** It looks for a new version once a week and opens a PR. You review it and decide when to merge. When there were several versions in that week, the PR goes straight to the newest one. `glimpse init` offers to create `.github/dependabot.yml`. To create it later, run `glimpse init --dependabot`. An existing file is never changed.
- **`@v1`.** In `.github/workflows/glimpse.yml`, replace everything after `@` with `v1` in both `uses` lines. You then get new 1.x versions automatically, without a review. This happens when the maintainer moves the `v1` tag, after the release was tested.

## Documentation

The full documentation lives at **[glimpseimg.com/docs/cli](https://glimpseimg.com/docs/cli)**:

- [Installation](https://glimpseimg.com/docs/cli/installation): cpx, the standalone PHAR, and `self-update`.
- [Authentication](https://glimpseimg.com/docs/cli/authentication): `glimpse auth` and the environment variables.
- [Commands](https://glimpseimg.com/docs/cli/commands): convert, optimize, resize, thumbnail, analyze, info, and usage.
- [Project files](https://glimpseimg.com/docs/cli/project-setup): `glimpse init`, `glimpse check`, `glimpse skip`, `.glimpseignore`, and the baseline.
- [Continuous integration](https://glimpseimg.com/docs/cli/continuous-integration): the scaffolded GitHub Actions workflow.
- [Scripting](https://glimpseimg.com/docs/cli/scripting): stdin, stdout, `--json`, and clean pipes.

Adding glimpse to an existing project? Follow [Add Glimpse to Your Project](https://glimpseimg.com/docs/add-to-your-project); it goes from install to a CI gate in about ten minutes.

This repository uses automatic image optimization: see [`.github/workflows/glimpse.yml`](.github/workflows/glimpse.yml).

## Development

```bash
composer test        # Pint (check), PHPStan, and the Pest suite
```

### Releasing

```bash
make release VERSION=vX.Y.Z
```

Run it on an up-to-date `main`, with a version that has no tag yet. It runs the test suite, compiles the PHAR, commits `builds/glimpse`, pushes, and creates the GitHub release with the binary attached.

If a release stops midway, do not finish it by hand. First look at the version on GitHub:

- A published release is complete. Do not run `make release` again. Continue with the live test below, at the commit its tag points to.
- A draft: delete it.
- A version tag without a release: use the next version number.

Then look at your local `main`:

- `builds/glimpse` is changed but not committed: restore it with `git restore --staged --worktree builds/glimpse`.
- The build was killed: `config/app.php` and `box.json` can still have the values of the build, because the build command restores them only at its end. Look at `git diff config/app.php box.json` first. If the changes come from the build, restore the files with `git restore config/app.php box.json`. An unfinished `glimpse.phar` can also stay behind in the project folder. Delete it. `make release` does not start while one of these is left.
- The build commit is not pushed: push it with `git push --no-follow-tags origin refs/heads/main:refs/heads/main`. If `main` moved on GitHub in the meantime, drop the local build commit and pull instead.

Then run `make release` again. If a build commit is already on `main`, this adds another one, because two builds of the same source are not byte-identical.

Other repositories call the workflows at the major tag, such as `v1`. A release does not move it. First try the workflows live at the release commit, which `make release` prints. Then move the tag:

```bash
make update-major-tag VERSION=vX.Y.Z
```

This only accepts a published, immutable, stable release whose commit is on `main` and contains the released binary. It prints the old and the new commit. To go back to an older release:

```bash
make update-major-tag VERSION=vX.Y.Z ROLLBACK=1
```

For a prerelease, use a version such as `vX.Y.Z-rc.1` (`alpha`, `beta` or `rc`). `self-update` and the major tag ignore prereleases.

`glimpse init` pins the workflows to a release. A build cannot contain its own commit, so the pin always names an earlier release. After each stable release, raise it with a PR: change both pins in `OPTIMIZE_TEMPLATE` in `app/Commands/InitCommand.php`, and the pin in `tests/Feature/OptimizeWorkflowTest.php`.

`make release` stops when the two pins differ, when they have no `# vX.Y.Z` comment, or when they are not the commit of that tag on GitHub. When a newer stable tag exists, it prints a warning and goes on. It only looks at the tags on GitHub, not at whether their releases are published.

Dependabot looks for updates of the GitHub Actions once a week and puts them into one PR. A new release waits 7 days first. Dependabot does not see the check-only template in `app/Commands/InitCommand.php`, so a test fails on a PR that updates `actions/checkout` or `setup-php` until you copy the new pins from `ci.yml` to `WORKFLOW_TEMPLATE`.

Repository rules protect `main` and the version tags.

`self-update` discovers versions through Packagist and downloads the `glimpse` PHAR attached to the GitHub release of the matching tag, so the release must carry the binary as an asset under exactly that name. Committing the fresh build keeps `composer global require` working (composer's `bin` points at `builds/glimpse`) and lets pre-0.1.1 installs, which download `builds/glimpse` from the tag itself, still update.

`make release` stamps the build with the version (`--build-version`). It must be the tag name verbatim, including the `v` prefix. The updater compares the embedded build version against the Packagist tag as plain strings, so a build stamped `0.1.0` never equals the tag `v0.1.0` and `self-update` would keep re-downloading the release it is already running.

## License

glimpse-cli is open-source software licensed under the [MIT license](LICENSE).

---

<p align="center">
  <sub>Image commands work without an account or a token of your own.<br>
  Visit <a href="https://glimpseimg.com"><strong>glimpseimg.com</strong></a> for the docs and optional personal tokens.</sub>
</p>
