# emapiext - Makefile
# ===================

MODULE_NAME := emapiext
MODULE_FILE := core/modules/modEmapiext.class.php
RELEASE_DIR ?= $(CURDIR)/dist
PHP74_IMAGE ?= php:7.4-cli

VERSION := $(shell grep -oP "\\\$$this->version\s*=\s*'\K[^']+" $(MODULE_FILE))
RELEASE_FILENAME := module_$(MODULE_NAME)-$(VERSION).zip

.PHONY: help version lint lint74 test test-local test74 build-release clean

help:
	@echo "emapiext $(VERSION)"
	@echo "  make test          - unit tests under PHP 7.4 (Docker) and the local PHP, php -l under both"
	@echo "  make test-local    - unit tests and php -l under the local PHP only"
	@echo "  make build-release - build $(RELEASE_FILENAME) in $(RELEASE_DIR)/"
	@echo "  make clean         - remove the build directory"
	@echo "Integration tests: see tests/integration/README.md"

version:
	@echo "$(VERSION)"

# Files and folders shipped in the zip (whitelist: tests/, Makefile and anything else stay out).
SHIP_DIRS  := admin class core langs lib
SHIP_FILES := CHANGELOG.md README.md README.fr.md LICENSE
ENTRYPOINTS := core/modules/modEmapiext.class.php class/api_emapiext.class.php class/emapiextregistry.class.php \
	class/emapiextexception.class.php class/emapiextvalidator.class.php class/emapiexttimespent.class.php \
	class/emapiextdocuments.class.php class/emapiextholidays.class.php class/emapiextmisc.class.php \
	admin/setup.php admin/about.php lib/emapiext.lib.php langs/fr_FR/emapiext.lang langs/en_US/emapiext.lang LICENSE README.md

lint:
	@find . -name '*.php' -not -path './build/*' -not -path './dist/*' -print0 | xargs -0 -n1 php -l > /dev/null
	@echo "php -l OK under the local PHP ($$(php -r 'echo PHP_VERSION;'))"

lint74:
	@docker run --rm -v "$(CURDIR)":/m:ro -w /m $(PHP74_IMAGE) sh -c "find . -name '*.php' -not -path './build/*' -not -path './dist/*' -print0 | xargs -0 -n1 php -l > /dev/null && php -r 'echo \"php -l OK under PHP \".PHP_VERSION.\"\n\";'"

test-local: lint
	@php tests/unit/run.php

test74: lint74
	@docker run --rm -v "$(CURDIR)":/m:ro -w /m $(PHP74_IMAGE) php tests/unit/run.php

test: test74 test-local

# Build the release ZIP from the files tracked by Git only, dated by the commit
# (a constant date would let opcache keep serving the previous version).
build-release: clean
	@test -n "$(VERSION)" || { echo "Version not found in $(MODULE_FILE)"; exit 1; }
	@grep -q "MODULE_VERSION = '$(VERSION)'" class/emapiextregistry.class.php || { echo "Version mismatch between the descriptor and EmapiextRegistry::MODULE_VERSION"; exit 1; }
	@SDE=$$(git log -1 --format=%ct HEAD 2>/dev/null); test -n "$$SDE" || { echo "No commit: cannot date the files"; exit 1; }; \
	mkdir -p "$(RELEASE_DIR)" build/$(MODULE_NAME) && \
	git ls-files -z -- $(SHIP_DIRS) $(SHIP_FILES) | xargs -0 cp --parents -t build/$(MODULE_NAME)/ && \
	for f in $(ENTRYPOINTS); do \
		if [ ! -f build/$(MODULE_NAME)/$$f ]; then echo "Missing in package: $$f"; exit 1; fi; \
	done && \
	find build/$(MODULE_NAME) -exec touch -h -d "@$$SDE" {} + && \
	rm -f "$(RELEASE_DIR)/$(RELEASE_FILENAME)" "$(RELEASE_DIR)/$(RELEASE_FILENAME).sha256" && \
	(cd build && find $(MODULE_NAME) | LC_ALL=C sort | TZ=UTC zip -qX "$(RELEASE_DIR)/$(RELEASE_FILENAME)" -@) && \
	(cd "$(RELEASE_DIR)" && sha256sum $(RELEASE_FILENAME) > $(RELEASE_FILENAME).sha256) && \
	ls -l "$(RELEASE_DIR)/$(RELEASE_FILENAME)" && cat "$(RELEASE_DIR)/$(RELEASE_FILENAME).sha256"
	@$(MAKE) --no-print-directory clean

clean:
	@rm -rf ./build

# GitHub release of the zip built by build-release (free module: GitHub is its
# download channel). Checks tag, zip and notes, then publishes; see
# dolibarr-release-tooling/github-release.sh. Typical: make release && git push
# origin HEAD v$(VERSION) && make github-release
GITHUB_RELEASE_NAME := emAPI Extended
RELEASE_TOOLING ?= $(HOME)/project/dolibarr/scripts
.PHONY: github-release github-release-dry
github-release:
	@test -x "$(RELEASE_TOOLING)/github-release.sh" || { echo "github-release.sh not found in $(RELEASE_TOOLING) (set RELEASE_TOOLING)"; exit 1; }
	@"$(RELEASE_TOOLING)/github-release.sh"
github-release-dry:
	@test -x "$(RELEASE_TOOLING)/github-release.sh" || { echo "github-release.sh not found in $(RELEASE_TOOLING) (set RELEASE_TOOLING)"; exit 1; }
	@"$(RELEASE_TOOLING)/github-release.sh" --dry-run
