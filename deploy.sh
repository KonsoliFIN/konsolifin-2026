#!/usr/bin/env bash
# Deploys the code that is checked out: installs packages, runs database
# updates and imports config. Usage: ./deploy.sh [--backup]
#
#   --backup  Dump the database to backups/ first (keeps the last 5).
#
# On failure the site is left in maintenance mode, so a half-updated site
# is never served. Fix the problem and run the script again.
set -euo pipefail

backup=0
for arg in "$@"; do
  case "$arg" in
    --backup) backup=1 ;;
    *) echo "Unknown option: $arg" >&2; exit 2 ;;
  esac
done

root="$(cd "$(dirname "$0")" && pwd)"
cd "$root/drupal"
drush() { "$root/drupal/vendor/bin/drush" "$@"; }

trap 'echo "DEPLOY FAILED at line $LINENO (exit code $?). The site is left in maintenance mode." >&2' ERR

echo "Deploying $(git -C "$root" rev-parse --abbrev-ref HEAD) @ $(git -C "$root" rev-parse --short HEAD) at $(date '+%Y-%m-%d %H:%M:%S')"

drush maint:set 1

if [ "$backup" = 1 ]; then
  mkdir -p "$root/backups"
  drush sql:dump --gzip --result-file="$root/backups/pre-deploy-$(date +%Y%m%d-%H%M%S).sql"
  # Keep the five newest backups.
  ls -1t "$root"/backups/pre-deploy-*.sql.gz | tail -n +6 | xargs -r rm --
fi

composer install --no-dev --no-interaction --optimize-autoloader

# The site UUID must match the one in config/sync for the import to work.
drush config:set -y system.site uuid "55068876-fcca-43bb-b0ea-0b5929f25973"

# updatedb, config:import, cache:rebuild and deploy hooks, in that order.
drush deploy -y

drush maint:set 0
echo "Deploy finished at $(date '+%Y-%m-%d %H:%M:%S')"
