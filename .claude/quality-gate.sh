#!/usr/bin/env bash
#
# Runs the quality gates in order and prints each exit code at the end.
#
# Based on .claude/quality-gate.sh of sloopphp/framework@53110b2,
# without its database, baseline and ignore checks, its lock against a second run
# in the same checkout, and its --help.
#
# Each command runs on its own, so its exit code is not replaced by that of a
# pipe. A gate that exits 0 without having inspected anything fails too: the
# number of items is read from the output of the tools that report one.
#
# Usage:
#   .claude/quality-gate.sh                 # static checks and tests
#   .claude/quality-gate.sh --with-mutation # also run Infection
#
# Exit code: 0 if all pass, 1 if any gate fails, 2 for an unknown argument.

set -uo pipefail

cd "$(dirname "$0")/.." || exit 1

with_mutation=0
for arg in "$@"; do
    case "$arg" in
        --with-mutation) with_mutation=1 ;;
        *) echo "unknown argument: $arg" >&2; exit 2 ;;
    esac
done

names=()
codes=()
counts=()

# Print how many items a gate inspected, or -- when the tool reports no count.
# Nothing means that the tool reports one and its output no longer matches.
gate_count() {
    local name="$1" plain="$2"
    case "$name" in
        'PHP-CS-Fixer') sed -n 's/.*Found [0-9][0-9]* of \([0-9][0-9]*\) files.*/\1/p' "$plain" ;;
        'PHPCS') sed -n 's|.*[^0-9]\([0-9][0-9]*\) / \([0-9][0-9]*\) (100%).*|\2|p' "$plain" ;;
        'PHPUnit')
            sed -n -e 's/.*OK (\([0-9][0-9]*\) tests\{0,1\},.*/\1/p' \
                   -e 's/^Tests: \([0-9][0-9]*\),.*/\1/p' "$plain"
            ;;
        'composer deps') sed -n 's/.*scanned \([0-9][0-9]*\) files.*/\1/p' "$plain" ;;
        'actionlint') sed -n 's/.*Collected \([0-9][0-9]*\) YAML files.*/\1/p' "$plain" ;;
        'gitleaks') sed -n 's/.*[^0-9]\([0-9][0-9]*\) commits scanned.*/\1/p' "$plain" ;;
        'typos') typos --files | wc -l | tr -d ' ' ;;
        'Infection') sed -n 's/^\([0-9][0-9]*\) mutations were generated.*/\1/p' "$plain" ;;
        *) echo '--' ;;
    esac | tail -n 1
}

run_gate() {
    local name="$1"
    shift
    printf '\n▶ %s\n' "$name"

    # A file, not a pipe: a pipe would replace the exit code below.
    local out plain
    out=$(mktemp) || exit 1
    plain=$(mktemp) || exit 1
    "$@" > "$out" 2>&1
    local code=$?
    cat "$out"

    # Colors carry digits that would be read as a count.
    sed "s/$(printf '\033')\[[0-9;]*[a-zA-Z]//g" "$out" > "$plain"
    names+=("$name")
    codes+=("$code")
    counts+=("$(gate_count "$name" "$plain")")
    rm -f "$out" "$plain"
}

# Run a gate whose tool is installed per machine. CI always runs these.
run_installed_gate() {
    local name="$1" tool="$2"
    shift 2
    if command -v "$tool" > /dev/null 2>&1; then
        run_gate "$name" "$@"
    else
        printf '\n  (%s is not installed, skipped)\n' "$tool"
    fi
}

# actionlint checks the run: blocks through shellcheck, and turns that rule off
# without failing when it cannot run it.
# shellcheck disable=SC2329
run_actionlint() {
    local out
    out=$(mktemp) || return 1
    actionlint -verbose > "$out" 2>&1
    local code=$?
    cat "$out"
    if command -v shellcheck > /dev/null 2>&1 && grep -q 'Rule "shellcheck" was disabled' "$out"; then
        echo 'shellcheck is installed but actionlint did not use it' >&2
        code=1
    fi
    rm -f "$out"
    return "$code"
}

run_gate 'PHP-CS-Fixer' vendor/bin/php-cs-fixer fix --dry-run --diff
run_gate 'PHPCS' vendor/bin/phpcs
run_gate 'PHPStan' vendor/bin/phpstan analyse --no-progress
run_gate 'PHPUnit' vendor/bin/phpunit --display-skipped
run_gate 'Rector' vendor/bin/rector process --dry-run --no-progress-bar
run_gate 'composer audit' composer audit
run_gate 'composer deps' vendor/bin/composer-dependency-analyser
run_gate 'composer validate' composer validate --strict
run_installed_gate 'typos' typos typos
run_installed_gate 'actionlint' actionlint run_actionlint

shell_files=()
while IFS= read -r file; do
    shell_files+=("$file")
done < <(git ls-files '*.sh' .githooks)
if [ "${#shell_files[@]}" -eq 0 ]; then
    echo 'git ls-files matched no shell script' >&2
    exit 1
fi
run_installed_gate 'shellcheck' shellcheck shellcheck "${shell_files[@]}"
run_installed_gate 'gitleaks' gitleaks gitleaks git --no-banner --redact .

if [ "$with_mutation" -eq 1 ]; then
    run_gate 'Infection' vendor/bin/infection --threads=4 --no-progress --with-uncovered
fi

printf '\n=== Exit codes ===\n'
failed=0
for i in "${!names[@]}"; do
    status='OK  '
    if [ "${codes[$i]}" -ne 0 ] || [ "${counts[$i]:-0}" = '0' ]; then
        status='FAIL'
        failed=1
    fi
    printf '  %s %-18s EXIT=%s  items=%s\n' "$status" "${names[$i]}" "${codes[$i]}" "${counts[$i]:-?}"
done
printf '\n  items=-- means the tool reports no count, items=? that it could not be read.\n'

exit "$failed"
