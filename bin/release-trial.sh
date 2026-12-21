#!/usr/bin/env bash
#
# Checks and clean-up commands for a trial tag: a tag put on a pull request's
# commit to run a release workflow (release.yml, release-woo.yml) before the
# pull request is merged, since the pull request's CI never runs them.
# .claude/rules/build-packaging.md says when to try a workflow this way.
#
#   bin/release-trial.sh plan <free|woo> <issue>   before pushing the tag: the
#                                                  branch, the workflow, no tag
#                                                  or release by that name yet;
#                                                  prints the commands to run
#   bin/release-trial.sh check <tag> [--expect-failure]
#                                                  after the run: its result and
#                                                  the release it made (or not)
#   bin/release-trial.sh clean <tag>               what is left (releases,
#                                                  drafts, tags) and the
#                                                  commands that delete it;
#                                                  DONE once nothing is left
#                                                  and Latest is back
#
# It never tags, pushes or deletes anything: it prints the commands, which
# are run by hand after approval (the hook that asks before a tag push reads
# the command line, so a push run from inside a script would not be asked
# about). clean refuses release tags. The free plugin's trial tags are
# v0.0.0-issue<N>, and it takes no other v* tag. An add-on trial tag has the
# same name as a release tag (woo-v<x.y.z>), so clean refuses it once its
# commit is on main: clean up an add-on trial before merging.
#
# Checks print OK / FAIL / WARN / INFO lines; the script exits 1 if any FAIL
# was printed. It stops with an error line and exit 2 (no verdict) when it
# cannot go on: a usage error, a refused tag, no python3, a release or run
# list from gh that it cannot read, the add-on's version it cannot read
# (plan), and origin's tags or the release list it cannot get (clean). Other
# failures to reach GitHub are FAIL lines. Works with macOS's bash 3.2.
# bin/release-trial-test.sh tests it against a fake gh.
set -uo pipefail

FAILS=0
ok() { printf 'OK    %s\n' "$*"; }
fail() {
	printf 'FAIL  %s\n' "$*"
	FAILS=$((FAILS + 1))
}
warn() { printf 'WARN  %s\n' "$*"; }
info() { printf 'INFO  %s\n' "$*"; }
# A command for the user to run (after approval, for a push or a delete).
cmd() { printf '      %s\n' "$*"; }
die() {
	printf 'error: %s\n' "$*" >&2
	exit 2
}
# Ends the command (it is also called part way through, to stop there).
finish() {
	if [ "$FAILS" -gt 0 ]; then
		echo "NG ($FAILS failed)"
		exit 1
	fi
	echo "DONE"
	exit 0
}

ROOT="$(git rev-parse --show-toplevel 2>/dev/null)" || die "run this inside the repository"
cd "$ROOT" || die "cannot cd to $ROOT"
command -v python3 >/dev/null 2>&1 || die "python3 is needed: it reads gh's JSON"

FREE_ZIP=saai-knowledge.zip
WOO_SLUG=saai-knowledge-for-woocommerce
WOO_MAIN="plugins/$WOO_SLUG/$WOO_SLUG.php"

TMP="$(mktemp -d)" || die "mktemp failed"
trap 'rm -rf "$TMP"' EXIT

# Queries on JSON that gh wrote to a file; prints tab-separated fields, with
# '-' for an empty one (read with IFS=tab would merge empty fields).
q() { # <query> <file> [args...]
	python3 -I - "$@" <<'PY'
import json
import re
import sys

query, path, args = sys.argv[1], sys.argv[2], sys.argv[3:]
with open(path, encoding='utf-8') as f:
    data = json.load(f)


def releases():
    # gh api --paginate --slurp wraps the pages in an outer array.
    out = []
    for page in data:
        out.extend(page if isinstance(page, list) else [page])
    return out


def version(tag):
    m = re.fullmatch(r'v(\d+)\.(\d+)\.(\d+)', tag or '')
    return tuple(int(x) for x in m.groups()) if m else None


def row(*fields):
    print('\t'.join(str(x) if x not in (None, '') else '-' for x in fields))


if query == 'releases':  # <tag>: id, draft|published, prerelease|release
    for r in releases():
        if r.get('tag_name') == args[0]:
            row(r['id'], 'draft' if r.get('draft') else 'published',
                'prerelease' if r.get('prerelease') else 'release')
elif query == 'assets':  # <release id>: id, name, download URL
    for r in releases():
        if str(r.get('id')) == args[0]:
            for a in r.get('assets') or []:
                row(a['id'], a['name'], a.get('browser_download_url'))
elif query == 'caution':  # <release id>: yes if its body starts with a CAUTION
    for r in releases():
        if str(r.get('id')) == args[0]:
            print('yes' if (r.get('body') or '').lstrip().startswith('> [!CAUTION]') else 'no')
elif query == 'newest':  # the newest v<x.y.z> release, not a draft or prerelease
    found = [(version(r.get('tag_name')), r['tag_name']) for r in releases()
             if version(r.get('tag_name')) and not r.get('draft') and not r.get('prerelease')]
    if found:
        print(max(found)[1])
elif query == 'tag':  # a release object: its tag
    print(data.get('tag_name') or '')
elif query == 'compare':  # a compare object: its status
    print(data.get('status') or '')
elif query == 'run':  # [<commit>]: the newest run on the commit (on any if empty)
    runs = [r for r in data if not args or not args[0] or r.get('headSha') == args[0]]
    runs.sort(key=lambda r: r.get('createdAt') or '', reverse=True)
    if runs:
        r = runs[0]
        row(r.get('databaseId'), r.get('status'), r.get('conclusion'), r.get('headSha'), r.get('url'))
elif query == 'count':  # [<commit>]: runs (on the commit if given)
    print(len([r for r in data if not args or not args[0] or r.get('headSha') == args[0]]))
elif query == 'active':  # runs that have not finished: id, status
    for r in data:
        if r.get('status') != 'completed':
            row(r.get('databaseId'), r.get('status'))
else:
    sys.exit('unknown query ' + query)
PY
}

# Runs q and puts its output in the variable named first. A query that fails
# (JSON it cannot read) stops the script: read as empty, it would say there is
# no release or no run left.
qset() { # <variable> <query> <file> [args...]
	local _qset_out _qset_var="$1"
	shift
	_qset_out="$(q "$@")" || die "could not read $(basename "$2") (query $1); see the error above"
	printf -v "$_qset_var" '%s' "$_qset_out"
}

# All of the repository's releases, drafts included (a draft shows only to
# users who can push), to $TMP/releases.json. Not `gh release view`: it finds
# one release per tag, and a failed run can leave a draft next to another.
load_releases() {
	gh api --paginate --slurp 'repos/{owner}/{repo}/releases?per_page=100' >"$TMP/releases.json" 2>"$TMP/gh.err"
}

# The runs of a workflow for a tag (a tag's runs are listed under its name as
# the branch), to a file. Runs stay listed after the tag is deleted, so a tag
# name tried twice has runs on two commits.
load_runs() { # <workflow file> <tag> <out>
	gh run list --workflow "$1" --branch "$2" --limit 50 \
		--json databaseId,status,conclusion,headSha,createdAt,url >"$3" 2>"$TMP/gh.err"
}

# The Latest release's tag; empty when there is none (the API answers 404).
latest_tag() {
	if gh api 'repos/{owner}/{repo}/releases/latest' >"$TMP/latest.json" 2>"$TMP/gh.err"; then
		q tag "$TMP/latest.json"
	elif grep -q 'HTTP 404' "$TMP/gh.err"; then
		return 0
	else
		return 1
	fi
}

# Whether a commit is on GitHub's main (the commit need not be local).
# Returns 0 on main, 1 not on main, 2 could not tell.
on_main() { # <commit>
	local s
	gh api "repos/{owner}/{repo}/compare/main...$1" >"$TMP/compare.json" 2>"$TMP/gh.err" || return 2
	s="$(q compare "$TMP/compare.json")" || return 2
	case "$s" in
	identical | behind) return 0 ;;
	ahead | diverged) return 1 ;;
	*) return 2 ;;
	esac
}

download_asset() { # <asset id> <out>
	gh api -H 'Accept: application/octet-stream' "repos/{owner}/{repo}/releases/assets/$1" >"$2" 2>"$TMP/gh.err"
}

# The commit a tag on origin points to, peeled (an annotated tag's own object
# is not the commit its run reports as headSha); empty if origin has no such
# tag. Fails if origin cannot be read.
remote_tag_commit() { # <tag>
	local out
	out="$(git ls-remote origin "refs/tags/$1" "refs/tags/$1^{}")" || return 1
	printf '%s\n' "$out" | awk -v ref="refs/tags/$1" '
		$2 == ref "^{}" { peeled = $1 }
		$2 == ref { plain = $1 }
		END { if (peeled != "") print peeled; else if (plain != "") print plain }'
}

# The commit a local tag points to; empty if there is no such tag.
local_tag_commit() { # <tag>
	git rev-parse -q --verify "refs/tags/$1^{commit}" 2>/dev/null || true
}

# Sets KIND, WF (the workflow a tag runs) and OTHER_WF from a tag's name.
# release.yml's 'v*' does not match 'woo-v*': tags match from the start.
kind_of() { # <tag>
	case "$1" in
	woo-v*) KIND=woo WF=release-woo.yml OTHER_WF=release.yml ;;
	v*) KIND=free WF=release.yml OTHER_WF=release-woo.yml ;;
	*) return 1 ;;
	esac
}

short() { printf '%s' "${1:0:7}"; }

count_lines() { # <text>: non-empty lines
	if [ -z "$1" ]; then echo 0; else printf '%s\n' "$1" | grep -c .; fi
}

cmd_plan() {
	local kind="${1:-}" issue="${2:-}" branch head ver t c rels latest files expect
	local -a tags
	case "$kind" in
	free | woo) ;;
	*) die "usage: plan <free|woo> <issue number>" ;;
	esac
	[[ "$issue" =~ ^[1-9][0-9]*$ ]] || die "usage: plan <free|woo> <issue number>"

	branch="$(git branch --show-current)"
	head="$(git rev-parse HEAD)" || die "no HEAD"
	if [ -z "$branch" ]; then
		fail "HEAD is detached: check out the pull request's branch"
	elif [ "$branch" = main ] || [ "$branch" = master ]; then
		fail "on $branch: a trial tag goes on a pull request's commit"
	else
		ok "on $branch"
		if ! git fetch -q origin "$branch" 2>/dev/null; then
			fail "$branch is not on origin: push it first (the tag must point at the pull request's commit)"
		elif [ "$head" = "$(git rev-parse -q --verify "refs/remotes/origin/$branch")" ]; then
			ok "HEAD $(short "$head") is pushed (origin/$branch)"
		else
			fail "HEAD $(short "$head") is not origin/$branch: push it first"
		fi
	fi
	if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
		warn "uncommitted changes in tracked files: the tag gets HEAD, not them"
	fi

	if [ "$kind" = free ]; then
		files=".github/workflows/release.yml"
		tags=("v0.0.0-issue$issue")
	else
		files=".github/workflows/release-woo.yml bin/verify-woo-zip.sh"
		ver="$(git show "HEAD:$WOO_MAIN" 2>/dev/null | sed -n "s/^[[:space:]]*define( 'SAAI_KNOWLEDGE_WOO_VERSION', '\([^']*\)' );.*/\1/p" | head -1)"
		[[ "$ver" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || die "could not read SAAI_KNOWLEDGE_WOO_VERSION from HEAD:$WOO_MAIN"
		[ "$ver" != 0.0.0 ] || die "the add-on's version is 0.0.0, which the failure trial uses"
		# woo-v0.0.0 names a version the ZIP does not have, so the run must
		# fail at bin/verify-woo-zip.sh --tag before making any release.
		tags=("woo-v$ver" "woo-v0.0.0")
	fi
	# A woo-v<x.y.z> tag on a commit main has is the add-on's release, and
	# clean refuses it (a branch with no commits of its own, or one merged).
	# That needs an up-to-date origin/main, so the add-on stops without one.
	if ! git fetch -q origin main 2>/dev/null; then
		if [ "$kind" = woo ]; then
			fail "git fetch origin main failed: cannot tell whether HEAD is on main, where a ${tags[0]} tag is the add-on's release"
		else
			warn "git fetch origin main failed: the workflow comparison below may be stale"
		fi
	elif [ "$kind" = woo ]; then
		git merge-base --is-ancestor HEAD refs/remotes/origin/main 2>/dev/null
		case $? in
		0) fail "HEAD $(short "$head") is on origin/main: a ${tags[0]} tag there is the add-on's release, which clean refuses; tag a commit of the pull request's own" ;;
		1) ;;
		*) fail "could not tell whether HEAD $(short "$head") is on origin/main" ;;
		esac
	fi
	# shellcheck disable=SC2086 # $files is a list of paths without spaces
	git diff --quiet refs/remotes/origin/main HEAD -- $files 2>/dev/null
	case $? in
	0) warn "$files: no change from origin/main, so a trial may not be needed" ;;
	1) info "$files: changed from origin/main" ;;
	*) warn "could not compare $files with origin/main" ;;
	esac

	if ! load_releases; then
		fail "could not list the releases: $(tail -1 "$TMP/gh.err")"
		rels=unknown
	fi
	for t in "${tags[@]}"; do
		c="$(local_tag_commit "$t")"
		[ -z "$c" ] || fail "tag $t exists locally ($(short "$c")): bin/release-trial.sh clean $t"
		if ! c="$(remote_tag_commit "$t")"; then
			fail "could not read origin's tags"
		elif [ -n "$c" ]; then
			if [ "$t" = "${tags[0]}" ] && [ "$kind" = woo ] && on_main "$c"; then
				fail "$t is on origin at $(short "$c"), which is on main: it is the add-on's release tag, so a trial cannot use this version (see .claude/rules/build-packaging.md)"
			else
				fail "tag $t is on origin ($(short "$c")): bin/release-trial.sh clean $t"
			fi
		fi
		if [ "${rels:-}" != unknown ]; then
			qset c releases "$TMP/releases.json" "$t"
			if [ -n "$c" ]; then
				fail "a release for $t exists ($(printf '%s\n' "$c" | cut -f2 | tr '\n' ' ')): bin/release-trial.sh clean $t"
			fi
		fi
	done
	if latest="$(latest_tag)"; then info "Latest release: ${latest:-none}"; else warn "could not read the Latest release"; fi

	if [ "$FAILS" -eq 0 ]; then
		ok "no tag or release named ${tags[*]} yet"
		info "after approval, tag the pushed HEAD and push the tag (the push starts $([ "$kind" = free ] && echo release.yml || echo release-woo.yml)):"
		for t in "${tags[@]}"; do
			cmd "git tag $t $head"
			cmd "git push origin refs/tags/$t"
		done
		info "when the run has finished (gh run list --workflow $([ "$kind" = free ] && echo release.yml || echo release-woo.yml) --branch <tag>):"
		for t in "${tags[@]}"; do
			expect=""
			[ "$t" = woo-v0.0.0 ] && expect=" --expect-failure"
			cmd "bin/release-trial.sh check $t$expect"
		done
		if [ "$kind" = free ]; then
			info "release.yml publishes the release: it is public and, unless it is a prerelease, the Latest until it is deleted; watchers are notified, and deleting it does not take that back"
		else
			info "release-woo.yml keeps the ZIP in a draft. Clean up before merging: once the commit is on main, clean refuses ${tags[0]}"
		fi
	fi
	finish
}

cmd_check() {
	local tag="${1:-}" expect=success commit run id status conclusion sha url n rel rid state pre latest
	[ -n "$tag" ] || die "usage: check <tag> [--expect-failure]"
	case "${2:-}" in
	"") ;;
	--expect-failure) expect=failure ;;
	*) die "usage: check <tag> [--expect-failure]" ;;
	esac
	kind_of "$tag" || die "$tag is not a v* or woo-v* tag"
	# The tag goes into the commands printed below, which are copied into a shell.
	[[ "$tag" =~ ^(woo-)?v[0-9A-Za-z._-]+$ ]] || die "refusing $tag: a tag here has only letters, digits, '.', '_' and '-'"

	# The run is picked by the tag's commit: runs stay listed under a tag name
	# after the tag is deleted, so without the tag an earlier trial's run
	# (woo-v0.0.0 is tried under the same name every time) would pass for this
	# one.
	if ! commit="$(remote_tag_commit "$tag")"; then
		fail "could not read origin's tags"
		finish
	elif [ -z "$commit" ]; then
		fail "tag $tag is not on origin: push it first (bin/release-trial.sh plan prints the commands)"
		finish
	fi
	if ! load_runs "$WF" "$tag" "$TMP/runs.json"; then
		fail "could not list the runs of $WF: $(tail -1 "$TMP/gh.err")"
		finish
	fi
	qset run run "$TMP/runs.json" "$commit"
	if [ -z "$run" ]; then
		qset n count "$TMP/runs.json"
		if [ "$n" -gt 0 ]; then
			fail "no $WF run for $tag on $(short "$commit") yet (the runs listed for this tag name are on other commits: earlier trials)"
		else
			fail "no $WF run for $tag yet: it shows a few seconds after the push"
		fi
		finish
	fi
	IFS=$'\t' read -r id status conclusion sha url <<<"$run"
	if [ "$status" != completed ]; then
		fail "run $id is $status: check again when it has finished"
		info "to wait for it: gh run watch $id --exit-status"
		finish
	fi
	ok "run $id is on the tag's commit $(short "$sha")"

	if load_runs "$OTHER_WF" "$tag" "$TMP/other.json"; then
		qset n count "$TMP/other.json"
		if [ "$n" -eq 0 ]; then ok "$OTHER_WF did not run for $tag"; else fail "$OTHER_WF also ran for $tag ($n runs)"; fi
	else
		warn "could not list the runs of $OTHER_WF"
	fi

	if ! load_releases; then
		fail "could not list the releases: $(tail -1 "$TMP/gh.err")"
		finish
	fi
	qset rel releases "$TMP/releases.json" "$tag"
	n="$(count_lines "$rel")"

	if [ "$expect" = failure ]; then
		if [ "$conclusion" = failure ]; then ok "run $id failed, as expected ($url)"; else fail "run $id: $conclusion, not the expected failure ($url)"; fi
		if [ "$n" -eq 0 ]; then ok "no release for $tag"; else fail "$n release(s) for $tag, where the run should have made none"; fi
		info "next: bin/release-trial.sh clean $tag"
		finish
	fi

	if [ "$conclusion" = success ]; then
		ok "run $id succeeded ($url)"
	else
		fail "run $id: $conclusion ($url; gh run view $id --log-failed)"
	fi
	if [ "$n" -ne 1 ]; then
		if [ "$n" -eq 0 ]; then fail "no release for $tag"; else fail "$n releases for $tag, where the run makes one"; fi
		info "next: bin/release-trial.sh clean $tag"
		finish
	fi
	IFS=$'\t' read -r rid state pre <<<"$rel"
	if [ "$KIND" = free ]; then
		check_free_release "$tag" "$rid" "$state" "$pre"
	else
		check_woo_release "$tag" "$rid" "$state"
	fi
	if latest="$(latest_tag)"; then
		if [ "$latest" = "$tag" ]; then info "$tag is the Latest release now (once it is deleted, clean checks that the Latest went back)"; else info "Latest release: ${latest:-none}"; fi
	fi
	info "next: bin/release-trial.sh clean $tag"
	finish
}

check_free_release() { # <tag> <release id> <state> <prerelease|release>
	local assets aid name url list
	if [ "$3" = published ]; then ok "the release for $1 is published"; else fail "the release for $1 is a $3: release.yml publishes it"; fi
	[ "$4" = prerelease ] && info "it is a prerelease"
	qset assets assets "$TMP/releases.json" "$2"
	IFS=$'\t' read -r aid name url <<<"$(printf '%s\n' "$assets" | awk -F '\t' -v n="$FREE_ZIP" '$2 == n')"
	if [ -z "${aid:-}" ]; then
		fail "the release for $1 has no $FREE_ZIP"
		return
	fi
	# grep -c, not -q: with pipefail, grep -q quitting at the first match
	# fails the pipeline when the writer gets SIGPIPE.
	if ! download_asset "$aid" "$TMP/$FREE_ZIP"; then
		fail "could not download $FREE_ZIP: $(tail -1 "$TMP/gh.err")"
	elif list="$(unzip -l "$TMP/$FREE_ZIP" 2>/dev/null)" &&
		[ "$(printf '%s\n' "$list" | grep -c ' saai-knowledge/saai-knowledge\.php$')" -gt 0 ]; then
		ok "$FREE_ZIP is attached and has saai-knowledge/saai-knowledge.php"
	else
		fail "$FREE_ZIP is attached but is not the plugin's ZIP (no saai-knowledge/saai-knowledge.php)"
	fi
}

# A file's SHA-256, taken as bin/verify-woo-zip.sh takes it: sha256sum where
# there is one, else shasum. Fails when there is neither.
sha256_of() { # <file>
	if command -v sha256sum >/dev/null 2>&1; then
		sha256sum "$1" | awk '{ print $1 }'
	elif command -v shasum >/dev/null 2>&1; then
		shasum -a 256 "$1" | awk '{ print $1 }'
	else
		return 1
	fi
}

check_woo_release() { # <tag> <release id> <state>
	local assets names aid name url zip_id sum_id code expected actual out caution
	if [ "$3" = draft ]; then
		ok "the release for $1 is a draft"
	else
		# Not a delete: the tag may be the add-on's release, whose ZIP is the
		# copy uploaded to WooCommerce.com (clean refuses a tag on main).
		fail "the release for $1 is published: anyone can download the paid add-on"
		info "after approval, make it a draft again at once, then look at it (for a trial, clean deletes it after that):"
		cmd "gh release edit $1 --draft=true"
	fi
	qset assets assets "$TMP/releases.json" "$2"
	names="$(printf '%s\n' "$assets" | cut -f2 | sort | tr '\n' ' ')"
	if [ "$names" = "$WOO_SLUG.zip $WOO_SLUG.zip.sha256 " ]; then
		ok "assets: $WOO_SLUG.zip and $WOO_SLUG.zip.sha256"
	else
		fail "assets are '${names% }', not $WOO_SLUG.zip and $WOO_SLUG.zip.sha256"
	fi
	zip_id="$(printf '%s\n' "$assets" | awk -F '\t' -v n="$WOO_SLUG.zip" '$2 == n { print $1 }')"
	sum_id="$(printf '%s\n' "$assets" | awk -F '\t' -v n="$WOO_SLUG.zip.sha256" '$2 == n { print $1 }')"
	if [ -n "$zip_id" ] && [ -n "$sum_id" ]; then
		mkdir -p "$TMP/woo"
		if download_asset "$zip_id" "$TMP/woo/$WOO_SLUG.zip" && download_asset "$sum_id" "$TMP/woo/$WOO_SLUG.zip.sha256"; then
			expected="$(awk '{ print $1; exit }' "$TMP/woo/$WOO_SLUG.zip.sha256")"
			if ! actual="$(sha256_of "$TMP/woo/$WOO_SLUG.zip")"; then
				fail "neither sha256sum nor shasum could take the ZIP's SHA-256"
			elif [ -n "$expected" ] && [ "$expected" = "$actual" ]; then
				ok "the ZIP's SHA-256 matches the .sha256"
			else
				fail "the ZIP's SHA-256 is $actual, the .sha256 says '$expected'"
			fi
			if out="$(bash bin/verify-woo-zip.sh --tag "$1" "$TMP/woo/$WOO_SLUG.zip" 2>&1)"; then
				ok "bin/verify-woo-zip.sh --tag $1 passes on the ZIP"
			else
				fail "bin/verify-woo-zip.sh --tag $1 fails on the ZIP:"
				printf '%s\n' "$out" | tail -5 | sed 's/^/      /'
			fi
		else
			fail "could not download the assets: $(tail -1 "$TMP/gh.err")"
		fi
	fi
	# curl sends no credentials, and without -L a public asset answers 302
	# where a draft's answers 404.
	while IFS=$'\t' read -r aid name url; do
		[ -n "${aid:-}" ] || continue
		code="$(curl -s -o /dev/null -w '%{http_code}' "$url")"
		if [ "$code" = 404 ]; then ok "$name: 404 to a client that is not signed in"; else fail "$name: $code, not 404, to a client that is not signed in ($url)"; fi
	done <<<"$assets"
	qset caution caution "$TMP/releases.json" "$2"
	[ "$caution" = yes ] && info "the release body starts with a CAUTION (the commit is not on main, as expected for a trial)"
}

cmd_clean() {
	local tag="${1:-}" rc lc c rels n left=0 latest newest id state pre active
	local -a todo
	[ $# -le 1 ] || die "usage: clean <tag>"
	case "$tag" in
	woo-v*)
		[[ "$tag" =~ ^woo-v[0-9]+\.[0-9]+\.[0-9]+$ ]] || die "refusing $tag: an add-on trial tag is woo-v<x.y.z>"
		;;
	v*)
		[[ "$tag" =~ ^v0\.0\.0-issue[0-9]+$ ]] || die "refusing $tag: only the free plugin's trial tags (v0.0.0-issue<N>) are cleaned up, never a release tag"
		;;
	*) die "usage: clean <v0.0.0-issue<N> | woo-v<x.y.z>>" ;;
	esac
	kind_of "$tag"

	rc="$(remote_tag_commit "$tag")" || die "could not read origin's tags"
	lc="$(local_tag_commit "$tag")"
	load_releases || die "could not list the releases: $(tail -1 "$TMP/gh.err")"
	qset rels releases "$TMP/releases.json" "$tag"
	n="$(count_lines "$rels")"

	# An add-on trial tag has a release tag's name: refuse it when its commit
	# is on main, and when that cannot be told. A release with no tag on
	# origin is refused even when a local tag is left: the local tag does not
	# show which commit the release on GitHub was made from.
	if [ "$KIND" = woo ]; then
		if [ -z "$rc" ] && [ "$n" -gt 0 ]; then
			die "refusing $tag: a release is left but no tag on origin, so its commit cannot be checked against main; look at it by hand"
		fi
		for c in $(printf '%s\n%s\n' "$rc" "$lc" | sort -u); do
			on_main "$c"
			case $? in
			0) die "refusing $tag: its commit $(short "$c") is on main, so it is a release tag or a trial left after merging; delete a leftover by hand" ;;
			1) ;;
			*) die "refusing $tag: could not tell whether $(short "$c") is on main" ;;
			esac
		done
	fi

	# A run still going can make the release (and the tag) after they are
	# deleted.
	if load_runs "$WF" "$tag" "$TMP/runs.json"; then
		qset active active "$TMP/runs.json"
		c="${active%%$'\n'*}"
		if [ -n "$c" ]; then
			fail "run ${c%%$'\t'*} is ${c#*$'\t'}: wait for it to finish (gh run watch ${c%%$'\t'*}), then run clean again"
			finish
		fi
	else
		fail "could not list the runs of $WF: $(tail -1 "$TMP/gh.err")"
		finish
	fi

	todo=()
	while IFS=$'\t' read -r id state pre; do
		[ -n "${id:-}" ] || continue
		fail "release $id for $tag is left ($state${pre:+, $pre})"
		left=1
	done <<<"$rels"
	[ -z "$rc" ] || {
		fail "tag $tag is on origin ($(short "$rc"))"
		left=1
	}
	[ -z "$lc" ] || {
		fail "tag $tag is in this clone ($(short "$lc"))"
		left=1
	}
	if [ "$n" -eq 1 ]; then
		if [ -n "$rc" ]; then
			# Run here without -R, gh also deletes the local tag.
			todo+=("gh release delete $tag --yes --cleanup-tag")
		else
			todo+=("gh release delete $tag --yes")
			[ -z "$lc" ] || todo+=("git tag -d $tag")
		fi
	else
		# gh release delete takes one release per tag: name each by its id.
		while IFS=$'\t' read -r id state pre; do
			[ -n "${id:-}" ] || continue
			todo+=("gh api -X DELETE 'repos/{owner}/{repo}/releases/$id'")
		done <<<"$rels"
		[ -z "$rc" ] || todo+=("git push origin :refs/tags/$tag")
		[ -z "$lc" ] || todo+=("git tag -d $tag")
	fi

	if [ "$left" -eq 1 ]; then
		info "after approval, delete them with:"
		for c in "${todo[@]}"; do cmd "$c"; done
		info "then run bin/release-trial.sh clean $tag again"
		finish
	fi

	ok "no release for $tag, no tag on origin, no tag in this clone"
	if ! latest="$(latest_tag)"; then
		fail "could not read the Latest release: $(tail -1 "$TMP/gh.err")"
		finish
	fi
	qset newest newest "$TMP/releases.json"
	if [ -z "$newest" ]; then
		info "no v<x.y.z> release to compare the Latest (${latest:-none}) with"
	elif [ "$latest" = "$newest" ]; then
		ok "Latest is $latest, the newest v<x.y.z> release"
	else
		fail "Latest is '${latest:-none}', not the newest v<x.y.z> release $newest"
		info "after approval:"
		cmd "gh release edit $newest --latest"
	fi
	finish
}

sub="${1:-}"
[ $# -gt 0 ] && shift
case "$sub" in
plan) cmd_plan "$@" ;;
check) cmd_check "$@" ;;
clean) cmd_clean "$@" ;;
*)
	awk 'NR > 1 && /^#/ { sub(/^# ?/, ""); print; next } NR > 1 { exit }' "$0"
	exit 2
	;;
esac
