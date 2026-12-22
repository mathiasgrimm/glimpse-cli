.PHONY: test build release check-version check-public-token verify-phar update-major-tag

# Usage:
#   make test                        run Pint, PHPStan, and the Pest suite
#   make build VERSION=vX.Y.Z        compile builds/glimpse stamped with VERSION
#                                    and verify no excluded package got bundled
#   make release VERSION=vX.Y.Z      test, build, commit the PHAR, push, and
#                                    create the GitHub release with it attached
#   make update-major-tag VERSION=vX.Y.Z
#                                    move the major tag (v1) to that release;
#                                    add ROLLBACK=1 to go back to an older one
#
# VERSION must be the tag name verbatim, including the v prefix: self-update
# compares the embedded build version against the Packagist tag as plain
# strings (see README).

# Take VERSION literally, so make expands nothing inside it before
# check-version has seen it. The guard script reads it from the environment.
override VERSION := $(value VERSION)

# Ignore a ROLLBACK environment variable, also with make -e: a value left in the
# shell by an earlier rollback must not switch off the forward-only check. Make
# treats ROLLBACK=1 inside MAKEFLAGS as its command line, so that still counts.
ifneq ($(origin ROLLBACK),command line)
override ROLLBACK :=
endif

export VERSION ROLLBACK

test:
	composer test

build: check-version
	php glimpse app:build glimpse --build-version=$(VERSION)
	$(MAKE) verify-phar

# Box config mistakes fail silently (a misspelled exclude key just bundles
# everything), so inspect the artifact itself: the built phar must not
# contain any package the vendor finder in box.json claims to exclude.
# BoxExcludeListTest guards box.json against composer.lock; this guards the
# phar against box.json.
verify-phar:
	@php scripts/verify-phar.php

# The workflow template no longer skips runs without a token, so the
# shipped CLI must carry a real public token: with an empty constant,
# fork pull requests fail on authentication instead of being checked.
check-public-token:
	@! grep -q "private const PUBLIC_TOKEN = '';" app/Glimpse/Config.php || { echo "Config::PUBLIC_TOKEN is empty. Bake the published image-only token before releasing."; exit 1; }

release: check-version check-public-token
	@[ "$$(git branch --show-current)" = "main" ] || { echo "Releases are cut from main."; exit 1; }
	@[ -z "$$(git status --porcelain)" ] || { echo "Working tree is dirty; commit or stash first."; exit 1; }
	@php scripts/release-guard.php check-release
	# vendor/ is what actually gets compiled in, so sync it to the lock: a
	# package left behind by a branch switch would otherwise ship inside the
	# phar, unseen by both guards (they only know composer.lock and box.json).
	composer install --no-interaction
	composer test
	$(MAKE) build VERSION=$(VERSION)
	git add builds/glimpse
	git commit -m "Build $(VERSION)"
	# Name the branch: a bare push also sends what push.followTags and
	# remote.origin.push are configured to send, which can include a major tag.
	git push --no-follow-tags origin refs/heads/main:refs/heads/main
	gh release create $(VERSION) builds/glimpse --repo "$$(git remote get-url origin)" --title $(VERSION) --generate-notes --target "$$(git rev-parse HEAD)" $(if $(findstring -,$(VERSION)),--prerelease)
	@echo "Released $(VERSION) at commit $$(git rev-parse HEAD). The major tag has not moved."
	@echo "Next, try the workflows live at that commit."
	@$(if $(findstring -,$(VERSION)),echo "The major tag never moves to a prerelease.",echo "Then run: make update-major-tag VERSION=$(VERSION)")

check-version:
	@php scripts/release-guard.php check-version

# Move the major tag, which other repositories call, to a published release.
update-major-tag:
	@php scripts/release-guard.php update-major-tag
