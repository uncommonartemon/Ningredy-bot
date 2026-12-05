#!/usr/bin/env bash
# Update of a Linux server installation from origin/main - the twin of
# update-and-start.ps1 for a machine where systemd runs the bot.
#
#   scripts/update-server.sh            update; refuses while the bot is running
#   scripts/update-server.sh --restart  stop the bot, update, start it again
#   scripts/update-server.sh --check    only show what would arrive
#
# Run it as the user who owns the code, not as root. That user needs sudo for
# three things: systemctl on the bot's target, a reload of php-fpm, and artisan
# as the user the web and the workers run under.
#
# Before any code is replaced it saves .env, a verified snapshot of the SQLite
# database and storage/app (without the browser's own profiles, see
# backup-storage.sh) into a folder next to the project. A failed step stops the
# update with the reason; nothing is rolled back automatically.
#
# Knobs (environment): NINGREDY_APP_USER (www-data), NINGREDY_TARGET
# (ningredy.target), NINGREDY_BACKUP_DIR (<project>-backups next to the project).
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
APP_USER="${NINGREDY_APP_USER:-www-data}"
TARGET="${NINGREDY_TARGET:-ningredy.target}"
BACKUP_HOME="${NINGREDY_BACKUP_DIR:-$(dirname "$ROOT")/$(basename "$ROOT")-backups}"
BRANCH="main"

restart=0
check=0
for argument in "$@"; do
    case "$argument" in
        --restart) restart=1 ;;
        --check) check=1 ;;
        -h|--help) sed -n '2,18p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) echo "Неизвестный параметр: $argument" >&2; exit 2 ;;
    esac
done

step() { printf '\n== %s\n' "$*"; }
stop() { printf '\nОбновление остановлено: %s\n' "$1" >&2; shift; for line in "$@"; do printf '  %s\n' "$line" >&2; done; exit 1; }
artisan() { sudo -u "$APP_USER" php "$ROOT/artisan" "$@"; }

[[ $EUID -ne 0 ]] || stop 'скрипт запущен от root.' 'Запустите его от пользователя, которому принадлежит код.'
cd "$ROOT"
for tool in git php composer npm node sudo tar; do
    command -v "$tool" >/dev/null || stop "не найдена программа $tool."
done
for required in .env vendor/autoload.php composer.lock package-lock.json artisan; do
    [[ -e $required ]] || stop "нет файла $required." 'Это не установленный проект: сначала выполните первую установку.'
done

# ------------------------------------------------------------ what would arrive
[[ "$(git rev-parse --abbrev-ref HEAD)" == "$BRANCH" ]] || stop "проект стоит не на ветке $BRANCH."
changes="$(git status --porcelain)"
[[ -z $changes ]] || stop 'в папке проекта есть локальные правки.' "$changes"

step 'Проверяю GitHub'
git fetch --quiet origin "$BRANCH"
before="$(git rev-parse HEAD)"
after="$(git rev-parse "origin/$BRANCH")"
if [[ $before == "$after" ]]; then
    echo "Уже свежая версия: $(git log -1 --format='%h %s')"
    exit 0
fi
git merge-base --is-ancestor "$before" "$after" || stop 'история проекта разошлась с GitHub.' 'Здесь есть коммиты, которых нет в origin/main. Разберитесь с ними вручную.'
git log --format='  %h %ad %s' --date=short "$before..$after"
if [[ $check -eq 1 ]]; then
    exit 0
fi

# ------------------------------------------------------------ the bot
bot_was_running=0
if systemctl is-active --quiet "$TARGET"; then
    bot_was_running=1
    [[ $restart -eq 1 ]] || stop 'бот работает.' \
        'Дождитесь конца текущего поиска и остановите его:  sudo systemctl stop '"$TARGET" \
        'или запустите обновление с --restart: оно само остановит и запустит бота.'
fi

# ------------------------------------------------------------ backup
step 'Резервная копия'
[[ -d $BACKUP_HOME ]] || sudo install -d -o "$(id -un)" -g "$(id -gn)" -m 750 "$BACKUP_HOME"
backup="$BACKUP_HOME/$(date +%Y%m%d-%H%M%S)-$(git rev-parse --short HEAD)"
mkdir -m 750 "$backup"
install -m 600 .env "$backup/.env"
php scripts/backup-before-update.php "$ROOT" "$backup" || stop 'не удалось снять копию базы.' 'Код и база не менялись.'
bash scripts/backup-storage.sh "$ROOT" "$backup" || stop 'не удалось снять копию файлов магазина (storage/app).' 'Код и база не менялись.'
echo "$before" > "$backup/git-commit-before.txt"
echo 'Backup completed.' > "$backup/COMPLETE.txt"
echo "Копия: $backup ($(du -sh "$backup" | cut -f1))"

# ------------------------------------------------------------ replace the code
# From here a failure leaves the site in maintenance mode on purpose: half an
# update must not serve pages or take Telegram requests.
failed() {
    printf '\nОбновление НЕ завершено. Сайт оставлен в режиме обслуживания.\n' >&2
    printf '  Копия до обновления: %s\n' "$backup" >&2
    printf '  После исправления: повторите шаг вручную, затем  sudo -u %s php artisan up\n' "$APP_USER" >&2
    [[ $bot_was_running -eq 0 ]] || printf '  Бот остановлен. Запуск:  sudo systemctl start %s\n' "$TARGET" >&2
}
trap failed ERR

if [[ $bot_was_running -eq 1 ]]; then
    step 'Останавливаю бота'
    sudo systemctl stop "$TARGET"
fi
artisan down --retry=15 >/dev/null

step '1/6 Код'
git merge --quiet --ff-only "origin/$BRANCH"

step '2/6 PHP-зависимости'
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-scripts --no-progress
# Old manifests can name providers the new vendor/ no longer has, and then not
# even a cache clear boots. They are generated files, not data.
rm -f bootstrap/cache/packages.php bootstrap/cache/services.php
composer run-script post-autoload-dump --no-interaction

step '3/6 Зависимости интерфейса'
# The postinstall script of package.json sets up the Windows desktop panel.
npm ci --ignore-scripts --no-audit --no-fund

step '4/6 Миграции'
artisan migrate --force

step '5/6 Кэш приложения'
artisan optimize:clear
[[ -e public/storage ]] || php artisan storage:link

step '6/6 Сборка интерфейса'
npm run build

# php-fpm keeps compiled code in memory; workers read theirs once at start.
while read -r unit _; do
    [[ -z $unit ]] || sudo systemctl reload "$unit"
done < <(systemctl list-units --type=service --state=active --no-legend --plain 'php*-fpm.service')
artisan queue:restart >/dev/null

trap - ERR
artisan up >/dev/null
if [[ $bot_was_running -eq 1 ]]; then
    step 'Запускаю бота'
    sudo systemctl start "$TARGET"
fi

printf '\nОбновлено: %s -> %s\n' "$(git rev-parse --short "$before")" "$(git log -1 --format='%h %s')"
printf 'Копия до обновления: %s\n' "$backup"
if [[ $bot_was_running -eq 0 ]]; then
    printf 'Бот не запущен. Запуск:  sudo systemctl start %s\n' "$TARGET"
fi
