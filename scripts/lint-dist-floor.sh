#!/bin/bash

# Parse the STAGED, DOWNGRADED distribution tree with the older PHP interpreters
# the shipped artifact promises to run on.
#
# Usage: ./scripts/lint-dist-floor.sh [dist-dir]   (default: build/dist/carve-markup)
#
# Why this exists, and why it does not reuse the deploy workflow's `php -l`:
# that lint runs on the job's own PHP, which is the version this repository
# develops against, and it runs BEFORE the downgrade. An un-downgraded tree is
# perfectly valid syntax for that interpreter, so the check passes identically
# whether scripts/downgrade-dist.sh did its job, did half of it, or fatalled and
# did nothing at all. Only an older parser can tell those apart. Measured on the
# tree as it stands: at the repository's own PHP floor a downgraded tree and an
# untouched one both report zero parse errors; at the downgrade target the
# untouched tree reports 67 and the downgraded one 33.
#
# Two assertions, both against real interpreters in Docker rather than a
# reimplementation of PHP's parser:
#
#   1. DECLARED FLOOR - every staged file must parse on the version readme.txt
#      advertises under "Requires PHP". No tolerance. A file that does not parse
#      here cannot run on a supported install, so there is nothing to ratchet.
#
#   2. DOWNGRADE TARGET - the version rector.php's DOWN_TO_PHP_8x set aims at.
#      Zero is not the honest number here: the DOWN_TO_PHP_80 set leaves native
#      enum declarations, trait constants, enum values in constants, standalone
#      true union types and named arguments after unpacking in place. Some staged
#      files therefore do not parse at the target. What the check asserts is not
#      HOW MANY files fail but WHY each one fails: every failure must match a
#      specific construct. Anything else - a construct rector does rewrite,
#      a file it never visited, or a tree the downgrade skipped - is unaccounted
#      and fails the job by name.
#
#      This used to be a count against a hand-edited ceiling, which meant every
#      engine release that added an enum or a trait constant raised the number
#      instead of the rule being written down: 33, 37, 25, 26 in six weeks. The
#      construct rule does not move when upstream adds another enum, and it
#      still catches the thing the count was watching for, because a skipped or
#      partial downgrade leaves failures on lines that spell something else.
#
# Both versions are read out of the files that make the promise, so neither can
# drift away from the claim it is checking.

set -euo pipefail

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DIST="${1:-$REPO/build/dist/carve-markup}"

if [ ! -d "$DIST" ]; then
	echo "::error::Staged distribution not found at $DIST. Run scripts/build-dist.sh first."
	exit 2
fi

if ! command -v docker > /dev/null 2>&1; then
	# Deliberately not a skip. A check that quietly opts out on the machine that
	# matters is the failure mode this script was written to remove.
	echo "::error::docker is required to parse the staged tree with older PHP interpreters."
	exit 2
fi

# --- the versions, read from the files that promise them ----------------------

DECLARED_FLOOR="$(grep -oP '^Requires PHP:\s*\K[0-9]+\.[0-9]+' "$REPO/readme.txt" || true)"
if [ -z "$DECLARED_FLOOR" ]; then
	echo "::error::readme.txt does not state a 'Requires PHP' version, so there is no floor to lint against."
	exit 2
fi

# DowngradeLevelSetList::DOWN_TO_PHP_80 -> 8.0
RECTOR_LEVEL="$(grep -oP 'DOWN_TO_PHP_\K[0-9]{2}' "$REPO/rector.php" || true)"
if [ -z "$RECTOR_LEVEL" ]; then
	echo "::error::rector.php declares no DOWN_TO_PHP_8x set, so there is no downgrade target to lint against."
	exit 2
fi
DOWNGRADE_TARGET="${RECTOR_LEVEL:0:1}.${RECTOR_LEVEL:1:1}"

echo "Declared floor (readme.txt):   PHP $DECLARED_FLOOR"
echo "Downgrade target (rector.php): PHP $DOWNGRADE_TARGET"
echo

# --- population guard ---------------------------------------------------------
#
# A count of parse failures is only worth reading if the thing counted is the
# whole plugin. A staged tree that lost most of its files reports few failures
# and would sail past a ceiling, so the population is checked against an
# independent statement of what it should be: the repository's own src/, which
# ships verbatim and is not produced by the staging step being checked.

REPO_SRC_FILES="$(find "$REPO/src" -name '*.php' | wc -l)"
DIST_SRC_FILES="$(find "$DIST/src" -name '*.php' 2>/dev/null | wc -l)"
if [ "$REPO_SRC_FILES" -eq 0 ]; then
	echo "::error::The repository's own src/ holds no PHP files, so it cannot vouch for the staged tree."
	exit 2
fi
if [ "$DIST_SRC_FILES" -ne "$REPO_SRC_FILES" ]; then
	echo "::error::Staged src/ holds $DIST_SRC_FILES PHP files, the repository's src/ holds $REPO_SRC_FILES. The staged tree is not the plugin."
	exit 1
fi

# Every package rector.php claims to rewrite has to actually be in the tree,
# otherwise the downgrade target was measured over something else.
MISSING=0
while read -r PKG; do
	[ -z "$PKG" ] && continue
	if [ ! -d "$DIST/$PKG" ] || [ "$(find "$DIST/$PKG" -name '*.php' | wc -l)" -eq 0 ]; then
		echo "::error::rector.php targets $PKG but the staged tree has no PHP files there."
		MISSING=1
	fi
done < <(grep -oP "__DIR__ \. '/\Kvendor/[^']+" "$REPO/rector.php")
if [ "$MISSING" -ne 0 ]; then
	exit 1
fi

TOTAL="$(find "$DIST" -name '*.php' | wc -l)"
echo "Population: $TOTAL PHP files staged, src/ matches the repository at $REPO_SRC_FILES."
echo

# --- lint ---------------------------------------------------------------------

# Parse every staged file with a real interpreter of $1, print the failing paths,
# and return the failure count on stdout's last line.
# Parse every staged file with a real interpreter of $1 and print one TAB
# separated "path<TAB>line<TAB>message" record per failing file.
lint_at() {
	local version="$1"
	docker run --rm -v "$DIST:/app:ro" -w /app "php:${version}-cli" sh -c '
		for f in $(find . -name "*.php"); do
			out=$(php -l "$f" 2>&1) || printf "%s\t%s\t%s\n" \
				"$f" \
				"$(printf "%s" "$out" | sed -n "s/.* on line \([0-9]*\).*/\1/p" | head -1)" \
				"$(printf "%s" "$out" | grep -m1 -iE "error" | sed "s/ in \/app[^ ]*//")"
		done
	'
}

# Say why one failure happened, or nothing at all if no known construct explains
# it. $1 is the staged path as lint_at reported it, $2 the line, $3 the message.
#
# The constructs below are PHP 8.1/8.2 syntax that rector's DOWN_TO_PHP_80 set
# has no rule for, which is why they survive a downgrade that worked. All parse
# at the declared floor, which assertion 1 checks without tolerance.
explain_failure() {
	local path="$1" line="$2" message="$3" source_line
	case "$message" in
		*'Traits cannot have constants'*)
			echo 'trait constants (PHP 8.2)'
			return
			;;
		*'Cannot combine named arguments and argument unpacking'*)
			if sed -n "${line}p" "$DIST/${path#./}" | grep -qE '\.\.\.\$[A-Za-z_][A-Za-z0-9_]*, [A-Za-z_][A-Za-z0-9_]*:'; then
				echo 'named argument after unpacking (PHP 8.1)'
				return
			fi
			;;
		*'as class name as it is reserved'*)
			if grep -qE '\|true([^A-Za-z0-9_]|$)' "$DIST/${path#./}"; then
				echo 'standalone true union type (PHP 8.2)'
				return
			fi
			;;
	esac
	source_line="$(sed -n "${line}p" "$DIST/${path#./}" 2>/dev/null || true)"
	if printf '%s' "$source_line" | grep -qE '^[[:space:]]*enum[[:space:]]+[A-Za-z_]'; then
		echo 'native enum declaration (PHP 8.1)'
		return
	fi
	if [[ "$message" == *'Constant expression contains invalid operations'* ]] \
		&& printf '%s' "$source_line" | grep -qE '^[[:space:]]*(private|protected|public)?[[:space:]]*const[[:space:]]+' \
		&& sed -n "${line},$((line + 16))p" "$DIST/${path#./}" | grep -qE '::[A-Za-z_][A-Za-z0-9_]*->value'; then
		echo 'enum value in constant (PHP 8.2)'
		return
	fi
	echo ''
}

echo "Parsing the staged tree on PHP $DECLARED_FLOOR (declared floor, no tolerance)..."
FLOOR_OUT="$(lint_at "$DECLARED_FLOOR")"
FLOOR_FAILED="$(printf '%s' "$FLOOR_OUT" | grep -c . || true)"
if [ "$FLOOR_FAILED" -ne 0 ]; then
	printf '%s\n' "$FLOOR_OUT" | cut -f1,3 | sed 's/^/  /'
fi
echo "  $FLOOR_FAILED of $TOTAL files fail to parse on PHP $DECLARED_FLOOR"
echo

echo "Parsing the staged tree on PHP $DOWNGRADE_TARGET (downgrade target, every failure must name a known construct)..."
TARGET_OUT="$(lint_at "$DOWNGRADE_TARGET")"
TARGET_FAILED="$(printf '%s' "$TARGET_OUT" | grep -c . || true)"

UNACCOUNTED=0
ACCOUNTED_REPORT=""
while IFS=$'\t' read -r path line message; do
	[ -z "$path" ] && continue
	REASON="$(explain_failure "$path" "$line" "$message")"
	if [ -z "$REASON" ]; then
		UNACCOUNTED=$((UNACCOUNTED + 1))
		echo "  UNACCOUNTED  $path:$line"
		echo "               $message"
		echo "               $(sed -n "${line}p" "$DIST/${path#./}" 2>/dev/null | sed 's/^[[:space:]]*//')"
	else
		ACCOUNTED_REPORT="${ACCOUNTED_REPORT}${REASON}"$'\n'
	fi
done < <(printf '%s\n' "$TARGET_OUT")

echo "  $TARGET_FAILED of $TOTAL files fail to parse on PHP $DOWNGRADE_TARGET, $UNACCOUNTED of them unaccounted for"
if [ -n "$ACCOUNTED_REPORT" ]; then
	printf '%s' "$ACCOUNTED_REPORT" | sort | uniq -c | sed 's/^/  accounted for: /'
fi
echo

STATUS=0

if [ "$FLOOR_FAILED" -ne 0 ]; then
	echo "::error::$FLOOR_FAILED staged files do not parse on PHP $DECLARED_FLOOR, the version readme.txt tells users to run. The distribution is not shippable."
	STATUS=1
fi

if [ "$UNACCOUNTED" -ne 0 ]; then
	echo "::error::$UNACCOUNTED staged files fail to parse on PHP $DOWNGRADE_TARGET for a reason no known construct explains, listed above. The downgrade did not run, ran over less of the tree than it used to, or upstream reached for syntax rector's DOWN_TO_PHP_80 set does not rewrite. If the construct is genuinely one that set leaves alone, add it to explain_failure() with the reason."
	STATUS=1
fi

if [ "$STATUS" -eq 0 ]; then
	echo "Staged distribution parses at the declared floor, and every remaining failure at the downgrade target is a construct the downgrade set is known to leave."
fi

exit "$STATUS"
