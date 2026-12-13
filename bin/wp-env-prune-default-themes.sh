#!/usr/bin/env bash
#
# Keep only the latest 2 block-theme releases plus Twenty Twenty-One (the
# classic theme used by the KB layout's classic-theme E2E coverage) and
# Storefront (WooCommerce's classic theme, used by the add-on's product-page
# E2E coverage) installed in the wp-env dev and tests sites. Runs as the
# wp-env "afterStart" lifecycle script.
#
# WordPress 7.2 made `ipsum` its default theme, so a fresh install (every CI
# run) activates it. `wp theme delete` refuses the active theme, which failed
# the whole script, so a site whose active theme isn't kept is switched to
# Twenty Twenty-Five first — the theme the E2E specs ran on before 7.2.
#
# Every `wp` call runs with `--context=cli`: WP-CLI 3 otherwise runs `theme`
# commands in an admin context, where a pending WooCommerce setup-wizard
# redirect makes them exit 0 without doing anything (see
# bin/wp-env-configure-permalinks.sh).
set -euo pipefail

KEEP_THEMES='twentytwentyfive|twentytwentyfour|twentytwentyone|storefront'

for container in cli tests-cli; do
	# Neither twentytwentyone nor storefront is bundled with core; install (not
	# activate) so they're available for the classic-theme E2E specs to switch
	# to. Skip the install when already there — `--force` unconditionally
	# re-downloads and reinstalls on every wp-env start otherwise.
	for theme in twentytwentyone storefront; do
		npx wp-env run "$container" bash -c \
			"wp --context=cli theme is-installed $theme || wp --context=cli theme install $theme"
	done
	npx wp-env run "$container" bash -c \
		"wp --context=cli theme list --status=active --field=name | grep -qE '^(${KEEP_THEMES})\$' || wp --context=cli theme activate twentytwentyfive"
	npx wp-env run "$container" bash -c \
		"wp --context=cli theme list --field=name | grep -vE '^(${KEEP_THEMES})\$' | xargs -r wp --context=cli theme delete"
done
