#!/usr/bin/env bash
#
# Tests bin/release-trial.sh without GitHub and without pushing a tag
# anywhere real: a temporary repository with a bare origin (real git), and a
# fake gh and curl on PATH that answer from fixture files. A git wrapper on
# PATH records any push or tag change made by the script, and so does the
# fake gh for any call that would change a release: the script only prints
# such commands, so the test fails if one runs.
#
#   /bin/bash bin/release-trial-test.sh
#
# The script runs under /bin/bash (3.2 on macOS); RT_BASH=<path> picks
# another bash.
set -uo pipefail

SCRIPT="$(cd "$(dirname "$0")" && pwd)/release-trial.sh"
RT_BASH="${RT_BASH:-/bin/bash}"
REAL_GIT="$(command -v git)"
W="$(mktemp -d)"
trap 'rm -rf "$W"' EXIT
ORIGIN="$W/origin.git"
REPO="$W/repo"
FX="$W/fx"
LOG="$W/log"
FAKE="$W/bin"
mkdir -p "$FX" "$LOG" "$FAKE"
export REAL_GIT ORIGIN FX LOG

g() { "$REAL_GIT" -C "$REPO" "$@"; }

# --- fakes -------------------------------------------------------------------

cat >"$FAKE/gh" <<'SH'
#!/bin/bash
printf '%s\n' "$*" >>"$LOG/gh.log"
forbid() {
	printf 'gh %s\n' "$*" >>"$LOG/forbidden.log"
	echo "fake gh: refusing a call that changes something: $*" >&2
	exit 1
}
case "${1:-}" in
release) forbid "$@" ;;
run)
	[ "${2:-}" = list ] || forbid "$@"
	wf=""
	while [ $# -gt 0 ]; do
		[ "$1" = --workflow ] && wf="$2"
		shift
	done
	if [ -f "$FX/runs-fail-$wf" ]; then
		echo 'gh: Server Error (HTTP 500)' >&2
		exit 1
	fi
	if [ -f "$FX/runs-$wf.json" ]; then cat "$FX/runs-$wf.json"; else echo '[]'; fi
	;;
api)
	shift
	ep=""
	for a in "$@"; do
		case "$a" in
		-X | --method | -f | -F | --field | --raw-field | --input) forbid api "$@" ;;
		repos/*) ep="$a" ;;
		esac
	done
	case "$ep" in
	'repos/{owner}/{repo}/releases?per_page=100')
		if [ -f "$FX/releases-fail" ]; then
			echo 'gh: Server Error (HTTP 500)' >&2
			exit 1
		fi
		cat "$FX/releases.json"
		;;
	'repos/{owner}/{repo}/releases/latest')
		if [ -f "$FX/latest-fail" ]; then
			echo 'gh: Server Error (HTTP 500)' >&2
			exit 1
		elif [ -f "$FX/latest.json" ]; then
			cat "$FX/latest.json"
		else
			echo '{"message":"Not Found","status":"404"}'
			echo 'gh: Not Found (HTTP 404)' >&2
			exit 1
		fi
		;;
	'repos/{owner}/{repo}/compare/main...'*)
		if [ -f "$FX/compare-fail" ]; then
			echo 'gh: Server Error (HTTP 502)' >&2
			exit 1
		fi
		sha="${ep##*...}"
		if [ "$sha" = "$("$REAL_GIT" -C "$ORIGIN" rev-parse main)" ]; then
			s=identical
		elif "$REAL_GIT" -C "$ORIGIN" merge-base --is-ancestor "$sha" main 2>/dev/null; then
			s=behind
		else
			s=ahead
		fi
		printf '{"status":"%s"}\n' "$s"
		;;
	'repos/{owner}/{repo}/releases/assets/'*) cat "$FX/asset-${ep##*/}" ;;
	*)
		echo "fake gh: unexpected api call: $*" >&2
		exit 1
		;;
	esac
	;;
*)
	echo "fake gh: unexpected call: $*" >&2
	exit 1
	;;
esac
SH

cat >"$FAKE/git" <<'SH'
#!/bin/bash
for a in "$@"; do
	if [ "$a" = push ]; then
		printf 'git %s\n' "$*" >>"$LOG/forbidden.log"
		exit 1
	fi
done
if [ "${1:-}" = tag ] && [ $# -gt 1 ] && [ "$2" != -l ] && [ "$2" != --list ]; then
	printf 'git %s\n' "$*" >>"$LOG/forbidden.log"
	exit 1
fi
if [ "${1:-}" = ls-remote ] && [ -f "$FX/ls-remote-fail" ]; then
	echo 'fatal: Could not read from remote repository.' >&2
	exit 128
fi
if [ "${1:-}" = fetch ] && [ "${!#}" = main ] && [ -f "$FX/fetch-main-fail" ]; then
	echo 'fatal: Could not read from remote repository.' >&2
	exit 128
fi
if [ "${1:-}" = merge-base ] && [ -f "$FX/merge-base-fail" ]; then
	echo 'fatal: Not a valid commit name' >&2
	exit 128
fi
exec "$REAL_GIT" "$@"
SH

cat >"$FAKE/curl" <<'SH'
#!/bin/bash
printf '%s\n' "$*" >>"$LOG/curl.log"
for a in "$@"; do
	if [ "$a" = -L ]; then
		echo "fake curl: -L follows a public asset's redirect" >&2
		exit 1
	fi
done
if [ -f "$FX/curl-code" ]; then cat "$FX/curl-code"; else printf 404; fi
SH
chmod +x "$FAKE/gh" "$FAKE/git" "$FAKE/curl"

# --- the repository ----------------------------------------------------------

"$REAL_GIT" init -q --bare "$ORIGIN"
"$REAL_GIT" -C "$ORIGIN" symbolic-ref HEAD refs/heads/main
"$REAL_GIT" init -q "$REPO"
g symbolic-ref HEAD refs/heads/main
g config user.name test
g config user.email test@example.invalid
g config commit.gpgsign false
g config tag.gpgsign false
g remote add origin "$ORIGIN"
mkdir -p "$REPO/.github/workflows" "$REPO/bin" "$REPO/plugins/saai-knowledge-for-woocommerce"
echo 'name: Release' >"$REPO/.github/workflows/release.yml"
echo 'name: Release (WooCommerce add-on)' >"$REPO/.github/workflows/release-woo.yml"
cat >"$REPO/bin/verify-woo-zip.sh" <<'SH'
#!/usr/bin/env bash
# Stands in for the real check: fails when the test says so.
if [ -f "$FX/verify-fail" ]; then
	echo "::error::Tag $2 does not name the ZIP's version"
	exit 1
fi
echo "ok $*"
SH
cat >"$REPO/plugins/saai-knowledge-for-woocommerce/saai-knowledge-for-woocommerce.php" <<'PHP'
<?php
/**
 * Plugin Name: SAAI Knowledge for WooCommerce
 * Version:     1.0.0
 */
define( 'SAAI_KNOWLEDGE_WOO_VERSION', '1.0.0' );
PHP
g add -A
g commit -q -m main
g push -q origin main
MAINC="$(g rev-parse HEAD)"
g switch -q -c issue-9-trial
echo '# changed' >>"$REPO/.github/workflows/release.yml"
g commit -q -am branch
g push -q -u origin issue-9-trial
BRC="$(g rev-parse HEAD)"

# ZIPs for the assets.
mkdir -p "$W/z/free/saai-knowledge" "$W/z/other/something"
echo '<?php' >"$W/z/free/saai-knowledge/saai-knowledge.php"
echo x >"$W/z/other/something/file.txt"
(cd "$W/z/free" && python3 -I -m zipfile -c "$W/free.zip" saai-knowledge)
(cd "$W/z/other" && python3 -I -m zipfile -c "$W/other.zip" something)
cp "$W/free.zip" "$W/woo.zip"
WOO_SUM="$(shasum -a 256 "$W/woo.zip" | awk '{ print $1 }')"

# --- fixtures ----------------------------------------------------------------

release() { # <id> <tag> <draft> <prerelease> [<assets JSON>] [<body>]
	printf '{"id":%s,"tag_name":"%s","draft":%s,"prerelease":%s,"assets":%s,"body":"%s"}' \
		"$1" "$2" "$3" "$4" "${5:-[]}" "${6:-}"
}
asset() { # <id> <name>
	printf '{"id":%s,"name":"%s","browser_download_url":"https://github.com/o/r/releases/download/t/%s"}' "$1" "$2" "$2"
}
run_json() { # <id> <status> <conclusion> <sha> <createdAt>
	printf '{"databaseId":%s,"status":"%s","conclusion":"%s","headSha":"%s","createdAt":"%s","url":"https://github.com/o/r/actions/runs/%s"}' \
		"$1" "$2" "$3" "$4" "$5" "$1"
}
BASE_RELEASES="$(release 5 v1.0.5 false false),$(release 4 v1.0.4 false false)"
set_releases() { # [<release JSON>...]: the base releases are kept after them
	local IFS=,
	if [ $# -gt 0 ]; then
		printf '[[%s,%s]]\n' "$*" "$BASE_RELEASES" >"$FX/releases.json"
	else
		printf '[[%s]]\n' "$BASE_RELEASES" >"$FX/releases.json"
	fi
}
set_latest() { # <tag> | none
	if [ "$1" = none ]; then rm -f "$FX/latest.json"; else printf '{"tag_name":"%s"}\n' "$1" >"$FX/latest.json"; fi
}
set_runs() { # <workflow file> [<run JSON>...]
	local wf="$1" IFS=,
	shift
	printf '[%s]\n' "$*" >"$FX/runs-$wf.json"
}
# A tag on origin only (as after git push and a fresh clone).
remote_tag() { # <name> <commit> [annotated]
	if [ "${3:-}" = annotated ]; then g tag -a -m trial "$1" "$2"; else g tag "$1" "$2"; fi
	g push -q origin "refs/tags/$1"
	g tag -d "$1" >/dev/null
}
local_tag() { g tag "$1" "$2"; }

reset() {
	rm -f "$FX"/* "$LOG"/*
	set_releases
	set_latest v1.0.5
	g tag -l | while read -r t; do g tag -d "$t" >/dev/null; done
	"$REAL_GIT" -C "$ORIGIN" tag -l | while read -r t; do "$REAL_GIT" -C "$ORIGIN" tag -d "$t" >/dev/null; done
	g switch -q issue-9-trial
	g reset -q --hard "$BRC"
}

# --- the runner --------------------------------------------------------------

TESTS=0
FAILED=0
NAME=""
OUT=""
bad() {
	echo "not ok - $NAME: $*"
	printf '%s\n' "$OUT" | sed 's/^/    | /'
	FAILED=$((FAILED + 1))
}
# Runs the script in the repository with the fakes first on PATH.
t() { # <name> <expected exit> <args...>
	local want="$2" got
	NAME="$1"
	shift 2
	TESTS=$((TESTS + 1))
	OUT="$(cd "$REPO" && PATH="$FAKE:$PATH" "$RT_BASH" "$SCRIPT" "$@" 2>&1)"
	got=$?
	[ "$got" = "$want" ] || bad "exit $got, expected $want"
	# One verdict, at the end: a command that stops early must not go on.
	if [ "$(grep -cE '^(DONE|NG \()' <<<"$OUT")" -gt 1 ]; then bad "more than one DONE / NG line"; fi
	if [ "$got" = 0 ] && grep -q '^FAIL' <<<"$OUT"; then bad "exit 0 after a FAIL line"; fi
	if [ -s "$LOG/forbidden.log" ]; then
		bad "ran a command that changes something: $(cat "$LOG/forbidden.log")"
		: >"$LOG/forbidden.log"
	fi
}
has() { grep -qF -- "$1" <<<"$OUT" || bad "no line with: $1"; }
hasnt() { if grep -qF -- "$1" <<<"$OUT"; then bad "unexpected line with: $1"; fi; }

FT=v0.0.0-issue9
WT=woo-v1.0.0

# --- clean -------------------------------------------------------------------

reset
t "clean refuses a release tag" 2 clean v1.0.4
has "refusing v1.0.4"
t "clean refuses another v* tag" 2 clean v1.0.6-rc.1
t "clean refuses an unknown tag" 2 clean foo
t "clean refuses a malformed woo tag" 2 clean woo-v1.0

reset
remote_tag "$FT" "$BRC"
local_tag "$FT" "$BRC"
set_releases "$(release 100 "$FT" false false "[$(asset 1001 saai-knowledge.zip)]")"
set_latest "$FT"
t "clean: published release, tag on origin and here" 1 clean "$FT"
has "release 100 for $FT is left (published, release)"
has "tag $FT is on origin (${BRC:0:7})"
has "tag $FT is in this clone"
has "gh release delete $FT --yes --cleanup-tag"
hasnt "git push origin"
hasnt "git tag -d"
hasnt "DONE"

reset
remote_tag "$WT" "$BRC" annotated
set_releases "$(release 200 "$WT" true false)"
t "clean: draft, annotated tag on origin only" 1 clean "$WT"
has "release 200 for $WT is left (draft, release)"
has "tag $WT is on origin (${BRC:0:7})"
has "gh release delete $WT --yes --cleanup-tag"
hasnt "is in this clone"
hasnt "git tag -d"

reset
remote_tag "$FT" "$BRC"
t "clean: no release, tag on origin" 1 clean "$FT"
has "git push origin :refs/tags/$FT"
hasnt "gh release delete"
hasnt "git tag -d"

reset
local_tag "$FT" "$BRC"
t "clean: a local tag only" 1 clean "$FT"
has "git tag -d $FT"
hasnt "gh release delete"
hasnt "git push origin"

reset
set_releases "$(release 101 "$FT" true false)"
t "clean: a draft whose tag is gone" 1 clean "$FT"
has "gh release delete $FT --yes"
hasnt "--cleanup-tag"

reset
remote_tag "$WT" "$BRC"
local_tag "$WT" "$BRC"
set_releases "$(release 201 "$WT" true false)" "$(release 202 "$WT" true false)"
t "clean: two drafts for one tag" 1 clean "$WT"
has "gh api -X DELETE 'repos/{owner}/{repo}/releases/201'"
has "gh api -X DELETE 'repos/{owner}/{repo}/releases/202'"
has "git push origin :refs/tags/$WT"
has "git tag -d $WT"
hasnt "gh release delete"

reset
t "clean: nothing left, Latest is back" 0 clean "$FT"
has "Latest is v1.0.5, the newest v<x.y.z> release"
has "DONE"

reset
set_latest v1.0.4
t "clean: nothing left, Latest is not back" 1 clean "$FT"
has "gh release edit v1.0.5 --latest"

reset
set_latest none
t "clean: nothing left, no Latest at all" 1 clean "$FT"
has "Latest is 'none', not the newest v<x.y.z> release v1.0.5"

reset
set_releases "$(release 102 "$FT" false true)"
set_latest v1.0.5
remote_tag "$FT" "$BRC"
t "clean: a prerelease is left" 1 clean "$FT"
has "release 102 for $FT is left (published, prerelease)"

reset
remote_tag "$WT" "$MAINC" annotated
set_releases "$(release 203 "$WT" true false)"
t "clean refuses a woo tag whose commit is on main" 2 clean "$WT"
has "is on main"
hasnt "gh release delete"

reset
local_tag "$WT" "$MAINC"
t "clean refuses a local woo tag on main" 2 clean "$WT"

reset
set_releases "$(release 204 "$WT" true false)"
t "clean refuses a woo draft with no tag" 2 clean "$WT"
has "no tag"

reset
local_tag "$WT" "$BRC"
set_releases "$(release 209 "$WT" true false)"
t "clean refuses a woo draft whose tag is only in this clone" 2 clean "$WT"
has "no tag on origin"
hasnt "gh release delete"

reset
remote_tag "$WT" "$BRC"
touch "$FX/compare-fail"
t "clean refuses a woo tag it cannot check against main" 2 clean "$WT"
has "could not tell"

reset
remote_tag "$FT" "$BRC"
set_releases "$(release 103 "$FT" true false)"
set_runs release.yml "$(run_json 11 in_progress "" "$BRC" 2026-12-21T10:00:00Z)"
t "clean waits for a run still going" 1 clean "$FT"
has "run 11 is in_progress"
hasnt "gh release delete"
hasnt "git push origin"

reset
touch "$FX/releases-fail"
t "clean stops when the releases cannot be listed" 2 clean "$FT"

reset
local_tag "$FT" "$BRC"
set_releases "$(release 107 "$FT" false false)"
t "clean: one release, the tag only in this clone" 1 clean "$FT"
has "gh release delete $FT --yes"
has "git tag -d $FT"
hasnt "--cleanup-tag"
hasnt "git push origin"

reset
remote_tag "$WT" "$BRC"
local_tag "$WT" "$MAINC"
t "clean refuses a woo tag whose local copy is on main" 2 clean "$WT"
has "${MAINC:0:7} is on main"

reset
remote_tag "$FT" "$BRC"
touch "$FX/runs-fail-release.yml"
t "clean stops when the runs cannot be listed" 1 clean "$FT"
has "could not list the runs of release.yml"
hasnt "git push origin"

reset
touch "$FX/ls-remote-fail"
t "clean stops when origin's tags cannot be read" 2 clean "$FT"
has "could not read origin's tags"

reset
touch "$FX/latest-fail"
t "clean: the Latest cannot be read" 1 clean "$FT"
has "could not read the Latest release"
hasnt "DONE"

reset
remote_tag "$FT" "$BRC"
echo 'not json' >"$FX/releases.json"
t "clean stops on releases it cannot read" 2 clean "$FT"
has "could not read releases.json"
hasnt "git push origin"
hasnt "DONE"

reset
remote_tag "$FT" "$BRC"
echo 'not json' >"$FX/runs-release.yml.json"
t "clean stops on runs it cannot read" 2 clean "$FT"
has "could not read runs.json"
hasnt "git push origin"

# --- plan --------------------------------------------------------------------

reset
t "plan free: prints the commands" 0 plan free 9
has "HEAD ${BRC:0:7} is pushed"
has ".github/workflows/release.yml: changed from origin/main"
has "git tag $FT $BRC"
has "git push origin refs/tags/$FT"
has "bin/release-trial.sh check $FT"
hasnt "--expect-failure"
has "Latest release: v1.0.5"

reset
remote_tag "$FT" "$BRC"
t "plan free: the tag is on origin" 1 plan free 9
has "tag $FT is on origin"
hasnt "git push origin refs/tags"

reset
local_tag "$FT" "$BRC"
t "plan free: the tag is here" 1 plan free 9
has "tag $FT exists locally"

reset
set_releases "$(release 104 "$FT" true false)"
t "plan free: a draft is left" 1 plan free 9
has "a release for $FT exists (draft"

reset
g switch -q main
t "plan on main" 1 plan free 9
has "on main"

reset
echo '# more' >>"$REPO/.github/workflows/release.yml"
g commit -q -am unpushed
t "plan with HEAD not pushed" 1 plan free 9
has "is not origin/issue-9-trial"

reset
t "plan woo: success and failure tags" 0 plan woo 9
has "git tag $WT $BRC"
has "git tag woo-v0.0.0 $BRC"
has "bin/release-trial.sh check $WT"
has "bin/release-trial.sh check woo-v0.0.0 --expect-failure"
has "no change from origin/main"
has "Clean up before merging"

reset
remote_tag "$WT" "$MAINC" annotated
t "plan woo: the release tag exists" 1 plan woo 9
has "it is the add-on's release tag"

reset
g switch -q -c issue-9-merged "$MAINC"
g push -q -u origin issue-9-merged
t "plan woo: HEAD is on main" 1 plan woo 9
has "HEAD ${MAINC:0:7} is on origin/main"
hasnt "git tag $WT"
t "plan free: HEAD on main is fine for a v0.0.0 tag" 0 plan free 9
hasnt "is on origin/main"

reset
touch "$FX/fetch-main-fail"
t "plan woo: origin/main cannot be fetched" 1 plan woo 9
has "cannot tell whether HEAD is on main"
hasnt "git tag $WT"
t "plan free: origin/main cannot be fetched (a warning)" 0 plan free 9
has "may be stale"

reset
touch "$FX/merge-base-fail"
t "plan woo: cannot tell whether HEAD is on main" 1 plan woo 9
has "could not tell whether HEAD"
hasnt "git tag $WT"

reset
touch "$FX/releases-fail"
t "plan: the releases cannot be listed" 1 plan free 9
has "could not list the releases"
hasnt "git tag $FT"

reset
echo 'not json' >"$FX/releases.json"
t "plan stops on releases it cannot read" 2 plan free 9
has "could not read releases.json"
hasnt "git tag $FT"

reset
touch "$FX/ls-remote-fail"
t "plan: origin's tags cannot be read" 1 plan free 9
has "could not read origin's tags"
hasnt "git tag $FT"

reset
touch "$FX/latest-fail"
t "plan: the Latest cannot be read" 0 plan free 9
has "could not read the Latest release"
hasnt "Latest release: none"

reset
t "plan: bad kind" 2 plan both 9
t "plan: bad issue" 2 plan free x

# --- check -------------------------------------------------------------------

reset
remote_tag "$FT" "$BRC"
set_runs release.yml "$(run_json 12 completed success "$BRC" 2026-12-21T10:00:00Z)"
set_releases "$(release 105 "$FT" false false "[$(asset 1005 saai-knowledge.zip)]")"
cp "$W/free.zip" "$FX/asset-1005"
set_latest "$FT"
t "check refuses a tag with shell characters" 2 check 'v0.0.0-issue9;echo'
has "refusing"
# shellcheck disable=SC2016 # the tag holds a literal $(...)
t "check refuses a tag with a command substitution" 2 check 'woo-v1.0.0$(echo)'
has "refusing"

t "check free: success" 0 check "$FT"
has "run 12 is on the tag's commit"
has "release-woo.yml did not run"
has "run 12 succeeded"
has "the release for $FT is published"
has "saai-knowledge.zip is attached and has saai-knowledge/saai-knowledge.php"
has "$FT is the Latest release now"
has "next: bin/release-trial.sh clean $FT"

cp "$W/other.zip" "$FX/asset-1005"
t "check free: the ZIP is not the plugin" 1 check "$FT"
has "is not the plugin's ZIP"

reset
remote_tag "$FT" "$BRC"
set_runs release.yml "$(run_json 13 completed success "$MAINC" 2026-12-21T12:00:00Z)" "$(run_json 14 completed failure "$BRC" 2026-12-21T09:00:00Z)"
t "check: takes the run on the tag's commit, not a newer one" 1 check "$FT"
has "run 14: failure"
hasnt "run 13"

reset
remote_tag "$FT" "$BRC"
set_runs release.yml "$(run_json 15 completed success "$MAINC" 2026-12-21T12:00:00Z)"
t "check: only an earlier trial's run" 1 check "$FT"
has "the runs listed for this tag name are on other commits"

reset
remote_tag "$FT" "$BRC"
t "check: no run yet" 1 check "$FT"
has "no release.yml run for $FT yet"

reset
remote_tag "$FT" "$BRC"
set_runs release.yml "$(run_json 16 queued "" "$BRC" 2026-12-21T10:00:00Z)"
t "check: run still queued" 1 check "$FT"
has "run 16 is queued"
has "gh run watch 16 --exit-status"

reset
remote_tag "$FT" "$BRC"
set_runs release.yml "$(run_json 17 completed success "$BRC" 2026-12-21T10:00:00Z)"
set_runs release-woo.yml "$(run_json 18 completed failure "$BRC" 2026-12-21T10:00:00Z)"
set_releases "$(release 106 "$FT" true false "[$(asset 1006 saai-knowledge.zip)]")"
cp "$W/free.zip" "$FX/asset-1006"
t "check free: a draft, and the other workflow ran" 1 check "$FT"
has "release-woo.yml also ran"
has "is a draft: release.yml publishes it"

reset
remote_tag woo-v0.0.0 "$BRC"
set_runs release-woo.yml "$(run_json 21 completed failure "$BRC" 2026-12-21T10:00:00Z)"
t "check --expect-failure: failed, no release" 0 check woo-v0.0.0 --expect-failure
has "run 21 failed, as expected"
has "no release for woo-v0.0.0"

set_releases "$(release 205 woo-v0.0.0 true false)"
t "check --expect-failure: a release was made" 1 check woo-v0.0.0 --expect-failure
has "1 release(s) for woo-v0.0.0"

reset
remote_tag woo-v0.0.0 "$BRC"
set_runs release-woo.yml "$(run_json 23 completed success "$BRC" 2026-12-21T10:00:00Z)"
t "check --expect-failure: the run succeeded" 1 check woo-v0.0.0 --expect-failure
has "run 23: success, not the expected failure"
hasnt "as expected"

reset
set_runs release-woo.yml "$(run_json 24 completed failure "$MAINC" 2026-11-21T10:00:00Z)"
t "check: the tag is not on origin (an earlier trial's run is listed)" 1 check woo-v0.0.0 --expect-failure
has "tag woo-v0.0.0 is not on origin"
hasnt "as expected"

reset
touch "$FX/ls-remote-fail"
set_runs release.yml "$(run_json 27 completed success "$MAINC" 2026-12-21T10:00:00Z)"
t "check: origin's tags cannot be read" 1 check "$FT"
has "could not read origin's tags"
hasnt "is on the tag's commit"
hasnt "run 27"

reset
remote_tag "$FT" "$BRC"
touch "$FX/runs-fail-release.yml"
t "check: the runs cannot be listed" 1 check "$FT"
has "could not list the runs of release.yml"

reset
remote_tag "$FT" "$BRC"
echo 'not json' >"$FX/runs-release.yml.json"
t "check stops on runs it cannot read" 2 check "$FT"
has "could not read runs.json"

reset
remote_tag "$FT" "$BRC"
set_runs release.yml "$(run_json 28 completed success "$BRC" 2026-12-21T10:00:00Z)"
echo 'not json' >"$FX/runs-release-woo.yml.json"
t "check stops on the other workflow's runs it cannot read" 2 check "$FT"
has "could not read other.json"
hasnt "also ran"

reset
remote_tag woo-v0.0.0 "$BRC"
set_runs release-woo.yml "$(run_json 29 completed failure "$BRC" 2026-12-21T10:00:00Z)"
echo 'not json' >"$FX/releases.json"
t "check --expect-failure stops on releases it cannot read" 2 check woo-v0.0.0 --expect-failure
has "could not read releases.json"
hasnt "no release for"
hasnt "DONE"

reset
remote_tag "$FT" "$BRC"
set_runs release.yml "$(run_json 25 completed success "$BRC" 2026-12-21T10:00:00Z)"
touch "$FX/releases-fail"
t "check: the releases cannot be listed" 1 check "$FT"
has "could not list the releases"
hasnt "no release for"

reset
remote_tag "$FT" "$BRC"
set_runs release.yml "$(run_json 26 completed success "$BRC" 2026-12-21T10:00:00Z)"
set_releases "$(release 108 "$FT" false false "[$(asset 1008 saai-knowledge.zip)]")"
t "check free: the ZIP cannot be downloaded" 1 check "$FT"
has "could not download saai-knowledge.zip"
hasnt "is attached and has"

reset
remote_tag "$WT" "$BRC" annotated
set_runs release-woo.yml "$(run_json 22 completed success "$BRC" 2026-12-21T10:00:00Z)"
set_releases "$(release 206 "$WT" true false "[$(asset 2061 saai-knowledge-for-woocommerce.zip),$(asset 2062 saai-knowledge-for-woocommerce.zip.sha256)]" '> [!CAUTION]\n> Built from a branch.')"
cp "$W/woo.zip" "$FX/asset-2061"
printf '%s  saai-knowledge-for-woocommerce.zip\n' "$WOO_SUM" >"$FX/asset-2062"
t "check woo: draft, SHA-256, verify, 404" 0 check "$WT"
has "run 22 is on the tag's commit ${BRC:0:7}"
has "the release for $WT is a draft"
has "assets: saai-knowledge-for-woocommerce.zip and saai-knowledge-for-woocommerce.zip.sha256"
has "the ZIP's SHA-256 matches the .sha256"
has "bin/verify-woo-zip.sh --tag $WT passes on the ZIP"
has "saai-knowledge-for-woocommerce.zip: 404 to a client that is not signed in"
has "starts with a CAUTION"

printf 302 >"$FX/curl-code"
t "check woo: an asset is public" 1 check "$WT"
has "302, not 404"
rm -f "$FX/curl-code"

touch "$FX/verify-fail"
t "check woo: verify-woo-zip.sh fails" 1 check "$WT"
has "bin/verify-woo-zip.sh --tag $WT fails on the ZIP"
rm -f "$FX/verify-fail"

printf '%s  saai-knowledge-for-woocommerce.zip\n' 0000 >"$FX/asset-2062"
t "check woo: the SHA-256 does not match" 1 check "$WT"
has "the .sha256 says '0000'"

# sha256sum comes first where there is one, as in bin/verify-woo-zip.sh.
printf '%s  saai-knowledge-for-woocommerce.zip\n' "$WOO_SUM" >"$FX/asset-2062"
cat >"$FAKE/sha256sum" <<'SH'
#!/bin/bash
echo "1111  $1"
SH
chmod +x "$FAKE/sha256sum"
t "check woo: takes the SHA-256 with sha256sum where there is one" 1 check "$WT"
has "the ZIP's SHA-256 is 1111"
rm -f "$FAKE/sha256sum"

set_releases "$(release 207 "$WT" false false "[$(asset 2071 saai-knowledge-for-woocommerce.zip)]")"
cp "$W/woo.zip" "$FX/asset-2071"
t "check woo: published, one asset" 1 check "$WT"
has "is published: anyone can download the paid add-on"
has "gh release edit $WT --draft=true"
hasnt "gh release delete"
has "assets are 'saai-knowledge-for-woocommerce.zip'"

set_releases "$(release 208 "$WT" true false "[$(asset 2081 saai-knowledge-for-woocommerce.zip),$(asset 2082 saai-knowledge-for-woocommerce.zip.sha256)]")"
printf '%s  saai-knowledge-for-woocommerce.zip\n' "$WOO_SUM" >"$FX/asset-2082"
t "check woo: the assets cannot be downloaded" 1 check "$WT"
has "could not download the assets"
hasnt "SHA-256 matches"

reset
t "check: not a release tag" 2 check foo
t "check: bad option" 2 check "$FT" --expect-success

# -----------------------------------------------------------------------------

if [ "$FAILED" -gt 0 ]; then
	echo "$FAILED of $TESTS tests failed"
	exit 1
fi
echo "all $TESTS tests passed"
