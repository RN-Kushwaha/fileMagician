.PHONY: dev preview release test test-php test-browser test-drag test-folder-reads test-styles test-assets test-safari test-terminal browsers

PHPUNIT := vendor/php/bin/phpunit

dev: $(PHPUNIT)
	@npm run typecheck
	@node tools/dev.mjs

preview: release
	@node tools/preview.mjs

release: $(PHPUNIT)
	@npm ci --include=dev --ignore-scripts --no-fund --no-audit
	@npm run release

$(PHPUNIT): composer.json composer.lock
	@composer install --no-interaction --prefer-dist --no-scripts --no-plugins

browsers: release
	@node_modules/.bin/playwright install --only-shell chromium firefox webkit

test: $(PHPUNIT) browsers test-drag test-folder-reads test-styles test-assets
	@$(PHPUNIT)
	@FM_TEST_RELEASE=1 $(PHPUNIT) tests/Feature/AuthenticationTest.php tests/Feature/FilesTest.php tests/Feature/ArchiveTest.php tests/Feature/ActivityTest.php tests/Feature/SourceControlTest.php

test-php: $(PHPUNIT) release
	@$(PHPUNIT) --testsuite app

test-browser: $(PHPUNIT) browsers test-drag test-folder-reads test-styles test-assets
	@$(PHPUNIT) --testsuite browser

test-styles:
	@node tests/Unit/module-styles.test.mjs

test-drag:
	@node --experimental-vm-modules tests/Unit/file-drag.test.mjs

test-folder-reads:
	@node --experimental-vm-modules tests/Unit/folder-reads.test.mjs

test-safari: $(PHPUNIT) release
	@$(PHPUNIT) tests/Safari

test-terminal: $(PHPUNIT)
	@node_modules/.bin/playwright install --only-shell chromium
	@$(PHPUNIT) tests/Development

test-assets:
	@node tests/Unit/asset-build.test.mjs
	@node tests/Unit/diff-worker.test.mjs
