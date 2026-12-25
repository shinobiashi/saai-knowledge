#!/usr/bin/env bash
#
# Puts the wp-env dev and tests sites into the state the plugins and the E2E
# specs need: WooCommerce, saai-knowledge and the add-on active, some theme
# active, and a pretty permalink structure instead of the default "Plain" one.
# The plugin's CPT/taxonomy URLs (docs/DESIGN.md section 3.5, e.g. /kb/,
# /knowledge-category/{term}/) only resolve under a pretty permalink
# structure, same as any real site — this mirrors the Settings > Permalinks
# step a site owner would otherwise have to do by hand.
#
# Runs as the wp-env "afterStart" lifecycle script, and again from
# package.json's `pretest:e2e`: `composer test` reinstalls the tests-cli
# site's DB via the WP core test bootstrap, which resets all of the above
# (.claude/rules/testing.md), so E2E needs them restored if it runs after
# PHPUnit. On a site that is already set up every step is a harmless no-op,
# so running this unconditionally from both callers is safe. The plugins are
# always switched back on, on the dev site too, even if one was deactivated by
# hand.
#
# WooCommerce goes first, in a command of its own: the add-on can't be
# activated without it (its "Requires Plugins" header). After `composer test`
# it counts as a new install, so activating it leaves a 30-second transient
# that sends the next wp-admin page view to its setup wizard. Playwright
# starts well within that time, so the transient is deleted (WP-CLI only warns
# when there is none).
#
# The theme is only touched when the site has none. The test bootstrap leaves
# `stylesheet` at a theme that doesn't exist ("default"), which breaks the
# URLs of the blocks' editor scripts; but this also runs on the dev site,
# where whichever theme the developer picked has to stay. The list is read
# into a variable so that a failure to read it stops the script instead of
# passing for "no active theme".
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
	npx wp-env run "$container" wp --context=cli plugin activate woocommerce
	npx wp-env run "$container" wp --context=cli transient delete _wc_activation_redirect
	npx wp-env run "$container" wp --context=cli plugin activate saai-knowledge saai-knowledge-for-woocommerce
	npx wp-env run "$container" bash -c \
		'active=$(wp --context=cli theme list --status=active --field=name) || exit 1; [ -n "$active" ] || wp --context=cli theme activate twentytwentyfive'
	npx wp-env run "$container" wp --context=cli rewrite structure '/%postname%/' --hard
done
