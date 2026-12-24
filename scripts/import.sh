#!/usr/bin/env bash
# Run a CLI import on a fresh DB and print deduplicated PHP messages. Exit 0 = games were imported.
# Drops the database `vsp` of the server `mysql` connects to; use scripts/with-test-db to run it on a throwaway one.
# Usage: scripts/import.sh <q3a|q3a-xp|q3a-osp> <log>   (PHP version: current `php`)
cd "$(dirname "$0")/.." || exit 1
mysql -e "DROP DATABASE IF EXISTS vsp; CREATE DATABASE vsp" || exit 2
out=$(mktemp); trap 'rm -f "$out"' EXIT
php vsp.php -c pub/configs/cfg-default.php -l "$1" -p savestate 1 "$2" </dev/null >"$out" 2>&1; rc=$?
grep -aoE "(Warning|Notice|Deprecated|Fatal error): .{0,140}" "$out" | sed -E "s/: +/: /" | sort | uniq -c | sort -rn | head -n "${TOP:-10}"
if [ "$rc" -ne 0 ] || ! grep -aqE "inserted: [1-9]" "$out"; then
  echo "import failed (exit $rc, no game inserted):"; tail -n 5 "$out"; exit 1
fi
