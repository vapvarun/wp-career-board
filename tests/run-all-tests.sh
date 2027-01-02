#!/bin/bash
#
# WP Career Board — run all test suites.
#
# Usage (from the WP root):
#   bash wp-content/plugins/wp-career-board/tests/run-all-tests.sh
#
# Or make executable:
#   chmod +x wp-content/plugins/wp-career-board/tests/run-all-tests.sh
#   ./wp-content/plugins/wp-career-board/tests/run-all-tests.sh

set -e

# The suite seeds, rewrites and deletes data, and some tests act on the whole
# site (settings, expiry sweeps). Run it only on a throwaway install, never on a
# shared or real one: say so explicitly.
if [ "${WCB_TESTS_DISPOSABLE_SITE:-}" != "1" ]; then
	echo "Refusing to run: this suite changes site data. On a throwaway test site, run:"
	echo "  WCB_TESTS_DISPOSABLE_SITE=1 bash wp-content/plugins/wp-career-board/tests/run-all-tests.sh"
	exit 2
fi

# Clean up even when a suite fails - otherwise a red run leaves seed data
# behind and the next run starts dirty.
trap 'echo ""; echo "=== Cleaning up test data ==="; wp eval-file wp-content/plugins/wp-career-board/tests/fixtures/cleanup-seed-data.php' EXIT

echo "=== Seeding test data ==="
wp eval-file wp-content/plugins/wp-career-board/tests/fixtures/seed-data.php
echo ""

echo "=== REST Exposure Contract ==="
wp eval-file wp-content/plugins/wp-career-board/tests/audit/rest-exposure.php
echo ""

echo "=== Editor Preview ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-editor-preview.php
echo ""

echo "=== Owner fixes of 1.9.4 ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-owner-fixes-194.php
echo ""

echo "=== Route Authority (Gate G2) ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-route-authority.php
if [ -f wp-content/plugins/wp-career-board-pro/tests/test-route-authority.php ]; then
	wp eval-file wp-content/plugins/wp-career-board-pro/tests/test-route-authority.php
fi
echo ""

echo "=== Block query budget ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-block-query-budget.php
echo ""

echo "=== WP-CLI Command Tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-cli-commands.php
echo ""

echo "=== Text helper tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-text-dash-lists.php
echo ""

echo "=== REST API Tests (Free) ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-rest-api-free.php
echo ""

echo "=== REST API Tests (Pro) ==="
wp eval-file wp-content/plugins/wp-career-board-pro/tests/test-rest-api-pro.php
echo ""

echo "=== Settings Accessor Tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-settings-accessor.php
echo ""

echo "=== Pages Resolver Tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-pages-resolver.php
echo ""

echo "=== Template Override Tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-template-override.php
echo ""

echo "=== Apply and Notes Concurrency Tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-apply-concurrency.php
echo ""

echo "=== App Auth Tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-app-auth.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-app-second-factor-failclosed.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-app-off-reason.php
echo ""

echo "=== Pro-only Wording Tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-pro-only-wording.php
echo ""

echo "=== App Connect Prune Tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-app-connect-prune.php
echo ""

echo "=== Applications Role Split Tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-applications-role-split.php
echo ""

echo "=== Employer Multi-Company Scope Tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-employer-multi-company.php
echo ""

echo "=== Cron Event Tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-cron-events.php
echo ""

echo "=== Application Lifecycle Tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-application-lifecycle.php
echo ""

echo "=== Community Notification Contract Tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-community-notification-contract.php
echo ""

echo "=== Apply Questions Flag Tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-apply-questions-required.php
echo ""

echo "=== Job Lifecycle Tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-job-lifecycle.php
echo ""

echo "=== Personal Data Tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-personal-data.php
echo ""

echo "=== Trust and Safety Tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-trust-safety.php
echo ""

echo "=== Job Schema Tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-job-schema.php
echo ""

echo "=== Job Search Tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-job-search.php
echo ""

echo "=== WPJM Import Tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-wpjm-import.php
echo ""

echo "=== Scale Harness Tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-scale-harness.php
echo ""

echo "=== Credential Guard Tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-credential-guard.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-salary-format.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-text-excerpt.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-email-locale.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-guest-application.php
echo ""

echo "=== RTL Style Opt-in Tests ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-rtl-styles.php
echo ""

echo "=== ALL SUITES COMPLETE ==="

echo "=== Accounts, companies, privacy, search, time (1.8.x) ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-accounts.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-admin-free-posting.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-brand.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-candidate-visibility.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-company-type.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-default-board.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-employer-companies.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-job-categories-write.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-job-company-picker.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-job-search-multi-category.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-labelled-values.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-privacy-gates.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-private-files.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-private-file-access-scale.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-withdrawn-application-privacy.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-trashed-application-writes.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-cpt-capabilities.php
echo ""

echo "=== Abilities: what an administrator does in the lists ==="
wp eval-file wp-content/plugins/wp-career-board/tests/test-abilities-admin-lists.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-abilities-form-lists.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-abilities-tools.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-applications-name-search.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-admin-title-kept.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-abilities-short-lists.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-lists-stay-fresh.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-company-owners.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-job-returned-and-review-label.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-stored-language.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-term-names.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-rest-term-order.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-time.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-wizard-settings.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-write-validation.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-ended-job-readable.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-application-candidate-view.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-app-login-unverified-email.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-job-company-id.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-app-choice-lists.php
wp eval-file wp-content/plugins/wp-career-board/tests/test-candidate-list-filters.php
echo ""
