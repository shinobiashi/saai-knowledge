#!/usr/bin/env bash
#
# Switches the wp-env dev and tests sites off the default "Plain" permalink
# structure, and makes sure saai-knowledge and the add-on are active. The
# plugin's CPT/taxonomy URLs (docs/DESIGN.md section 3.5, e.g. /kb/,
# /knowledge-category/{term}/) only resolve under a pretty permalink
# structure, same as any real site — this mirrors the Settings > Permalinks
# step a site owner would otherwise have to do by hand. Runs as the wp-env
# "afterStart" lifecycle script, and again from package.json's
# `pretest:e2e`: `composer test` reinstalls the tests-cli site's DB via the
# WP core test bootstrap, which resets both of these
# (.claude/rules/testing.md), so E2E
# needs them restored again if it runs after PHPUnit. Re-activating an
# already-active plugin is a harmless no-op, so running this unconditionally
# from both callers is safe. The add-on needs WooCommerce active (its
# "Requires Plugins" header), which wp-env's own setup and the documented
# post-`composer test` steps both take care of.
#
# wp-env's own setup can leave the add-on inactive on a fresh install (every
# CI run): WP-CLI 3 runs `plugin`/`theme` commands in an admin context that
# fires `admin_init`, where WooCommerce's new-install redirect to its setup
# wizard (`_wc_activation_redirect`) calls `exit` — so the
# `wp plugin activate` right after WooCommerce's quits with status 0 without
# activating anything. `--context=cli` (WP-CLI 2's default) keeps
# `admin_init` and that redirect out of these commands.
set -euo pipefail

for container in cli tests-cli; do
	npx wp-env run "$container" wp --context=cli plugin activate saai-knowledge saai-knowledge-for-woocommerce
	npx wp-env run "$container" wp --context=cli rewrite structure '/%postname%/' --hard
done
