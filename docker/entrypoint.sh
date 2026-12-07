#!/bin/sh
# Waits for the database, creates the tables + demo data on the very first start, then runs
# the container's command (Apache for "app", php worker.php for "worker").
set -e

echo "UniPrint: waiting for the database at ${UNIPRINT_DB_HOST:-db}..."
tries=0
until php -r '
  try {
    new PDO("mysql:host=" . getenv("UNIPRINT_DB_HOST") . ";port=" . (getenv("UNIPRINT_DB_PORT") ?: 3306),
            getenv("UNIPRINT_DB_USER"), getenv("UNIPRINT_DB_PASS"));
  } catch (Throwable $e) { exit(1); }'; do
  tries=$((tries + 1))
  if [ "$tries" -gt 60 ]; then
    echo "UniPrint: the database did not come up. Check the db service logs." >&2
    exit 1
  fi
  sleep 2
done

if [ "${UNIPRINT_SKIP_INSTALL:-0}" != "1" ]; then
  # --if-empty: only installs when there are no tables yet, so restarts keep your data.
  php database/install.php --if-empty
  chown -R www-data:www-data storage assets/samples
fi

exec "$@"
