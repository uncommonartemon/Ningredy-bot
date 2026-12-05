#!/usr/bin/env bash
# Copies the shop's stored files (storage/app) into a backup folder before an update of a
# Linux server installation. Reads the project, writes only inside the backup folder.
#
#   scripts/backup-storage.sh <project folder> <backup folder>
#
# The browser's own profiles (storage/app/browser-profiles) are left out (decision of
# 2026-12-05). Chromium closes its profile folders to everyone but the user it runs as, so the
# user who owns the code and runs the update cannot read them; they change while a search is
# running; and the next visit to a site makes its profile again. What cannot be made again is
# copied: the photos and the private files. A file of those that cannot be read stops the copy
# with an error, and the update with it.
set -euo pipefail

project="${1:?the project folder}"
backup="${2:?the backup folder}"
[[ -d "$project/storage/app" ]] || exit 0
mkdir "$backup/storage-app"
tar -C "$project/storage/app" --exclude=./browser-profiles -cf - . | tar -C "$backup/storage-app" -xf -
