#!/usr/bin/env bash
# Tests and the three CLI imports on 8.5, in parallel, each on its own throwaway DB. Exit 0 = clean.
# A skipped test counts as a failure: without the DB two thirds of the tests skip themselves.
# Usage: scripts/check.sh   (PHPUnit no longer starts on 7.4: composer requires ^8.5)
cd "$(dirname "$0")/.." || exit 1
[ -f vendor/autoload.php ] || scripts/bootstrap.sh >/dev/null 2>&1 || { echo "bootstrap failed"; exit 2; }
php -r 'exit((int) (PHP_VERSION_ID < 80500));' || scripts/php-use 8.5 >/dev/null || exit 2
rc=0
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
pids=()
i=0
for pair in "q3a baseq3.log" "q3a-xp xp.log" "q3a-osp osp.log"; do
  # shellcheck disable=SC2086 # two arguments
  TOP=5 scripts/with-test-db scripts/import.sh $pair >"$T/$i" 2>&1 & pids+=($!)
  i=$((i + 1))
done
echo "== PHPUnit on PHP $(php -r 'echo PHP_VERSION;')"
scripts/with-test-db vendor/bin/phpunit --no-coverage --fail-on-skipped --verbose >"$T/phpunit" 2>&1 \
  && tail -n 6 "$T/phpunit" || { tail -n 60 "$T/phpunit"; rc=1; }
i=0
for pair in "q3a baseq3.log" "q3a-xp xp.log" "q3a-osp osp.log"; do
  echo "== Import $pair"
  wait "${pids[$i]}" || rc=1
  cat "$T/$i"; [ ! -s "$T/$i" ] || rc=1
  i=$((i + 1))
done
exit $rc
