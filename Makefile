.PHONY: dev preview release benchmark benchmark-compare test test-php test-browser test-drag test-folder-reads test-styles test-assets test-safari test-terminal browsers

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

benchmark: $(PHPUNIT)
	@FM_BENCHMARK=1 $(PHPUNIT) tests/Feature/PerformanceBudgetTest.php tests/Feature/WorkloadBudgetTest.php tests/Feature/RuntimePerformanceTest.php tests/Feature/WorkspaceContentionTest.php tests/Feature/WorkspaceJobRecoveryTest.php
	@$(PHPUNIT) --filter 'testConcurrentSavesAndQuota|testPublishQueueRejectsStaleReviewAndRecoversInterruptedWrite|testInterruptedExtraction|testDefaultWorkspaceUsesReadOnlyPolicyForAnOverlappingProject' tests/Feature/FilesTest.php tests/Feature/ArchiveTest.php tests/Feature/ProjectsTest.php
	@if [ "$$FM_TEST_RELEASE" != "1" ]; then FM_BENCHMARK=1 $(PHPUNIT) tests/Feature/SqlitePerformanceTest.php tests/Feature/WorkspaceIndexTest.php tests/Feature/LargeOperationProfileTest.php tests/Feature/LargeInputTest.php; fi
	@node tests/Unit/benchmark.test.mjs

benchmark-compare: $(PHPUNIT)
	@node tools/benchmark.mjs "$(BASE_ZIP)" "$(CANDIDATE_ZIP)"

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
