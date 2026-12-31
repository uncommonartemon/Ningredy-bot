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
# update with the reason; nothing is rolled back automatically. An update that
# stopped, or was killed, is started again the same way: it then goes through
# every step once more, also when no newer version has come.
#
# Knobs (environment): NINGREDY_APP_USER (www-data), NINGREDY_TARGET
# (ningredy.target), NINGREDY_BACKUP_DIR (<project>-backups next to the project).
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
APP_USER="${NINGREDY_APP_USER:-www-data}"
TARGET="${NINGREDY_TARGET:-ningredy.target}"
BACKUP_HOME="${NINGREDY_BACKUP_DIR:-$(dirname "$ROOT")/$(basename "$ROOT")-backups}"
BRANCH="main"
# Left while an update is not finished, taken away when it ends well. It lies beside Laravel's own `down`: both the
# updater and the application's user reach the folder, git ignores the file, and a backup copies only storage/app.
MARK="$ROOT/storage/framework/update-unfinished"

restart=0
check=0
for argument in "$@"; do
    case "$argument" in
        --restart) restart=1 ;;
        --check) check=1 ;;
        -h|--help) sed -n '2,21p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) echo "Неизвестный параметр: $argument" >&2; exit 2 ;;
    esac
done

unfinished=0
closed_here=0
# Laravel's own file is looked at, not only what this run did: an earlier run may have closed the site.
site_is_closed() { [[ $closed_here -eq 1 || -e "$ROOT/storage/framework/down" ]]; }
bot_is_active() { systemctl is-active --quiet "$TARGET"; }
marked() { sed -n "s/^$1=//p" "$MARK" 2>/dev/null | head -n 1 || true; }
# Written whole and then put in place, so that a power cut leaves the old mark or the new one.
mark() {
    printf 'stage=%s\nbefore=%s\nbackup=%s\nbot=%s\n' "$1" "$started_from" "$backup" "$bot_was_running" > "$MARK.new" \
        && mv -f "$MARK.new" "$MARK" || return
}

step() { printf '\n== %s\n' "$*"; }
stop() { printf '\nОбновление остановлено: %s\n' "$1" >&2; shift; for line in "$@"; do printf '  %s\n' "$line" >&2; done
    if [[ $unfinished -eq 1 ]] && site_is_closed; then
        printf '  Прошлое обновление не закончено, сайт в режиме обслуживания.\n' >&2
    fi
    exit 1
}
# «|| return»: a command that fails inside a function would end the script there and
# then, past the ERR trap that says what state the shop was left in.
artisan() { sudo -u "$APP_USER" php "$ROOT/artisan" "$@" || return; }

[[ $EUID -ne 0 ]] || stop 'скрипт запущен от root.' 'Запустите его от пользователя, которому принадлежит код.'
cd "$ROOT"
for tool in git php composer npm node sudo tar flock; do
    command -v "$tool" >/dev/null || stop "не найдена программа $tool."
done
for required in .env vendor/autoload.php composer.lock package-lock.json artisan; do
    # A run killed inside composer may have left vendor/ in pieces; the next one puts it together.
    [[ -e $required || ( $required == vendor/* && -e $MARK ) ]] || stop "нет файла $required." 'Это не установленный проект: сначала выполните первую установку.'
done

# ------------------------------------------------------------ an update that did not finish
if [[ $check -eq 0 ]]; then
    # Two updates at once would each undo the other's steps. What a killed run left working (npm, composer) holds the
    # folder as well, so the next run waits for a person instead of joining in.
    exec 9< "$ROOT/storage/framework"
    flock -n 9 || stop 'обновление уже идёт.' 'Дождитесь, пока оно закончится.'
fi
if [[ -e $MARK ]]; then
    unfinished=1
    if [[ $check -eq 0 && $(marked stage) == code && -n "$(git status --porcelain)" ]]; then
        # Killed while git was putting the files in place. The folder was clean before that; whatever lies there now is
        # put aside, not thrown away.
        rm -f "$(git rev-parse --git-path index.lock)"
        git stash push --quiet --include-untracked -m 'update-server: файлы прерванного обновления' \
            || stop 'не удалось убрать файлы прерванного обновления.'
        echo 'Файлы, оставшиеся от прерванного обновления, убраны в git stash.'
    fi
fi

# ------------------------------------------------------------ what would arrive
[[ "$(git rev-parse --abbrev-ref HEAD)" == "$BRANCH" ]] || stop "проект стоит не на ветке $BRANCH."
changes="$(git status --porcelain)"
[[ -z $changes ]] || stop 'в папке проекта есть локальные правки.' "$changes"

step 'Проверяю GitHub'
# Git tidies up after a fetch in the background; without the lock, or the next run would be told to wait for it.
git fetch --quiet origin "$BRANCH" 9<&- || stop 'не удалось получить версию с GitHub.'
before="$(git rev-parse HEAD)"
after="$(git rev-parse "origin/$BRANCH")"
started_from="$before"
if [[ $unfinished -eq 1 ]]; then
    first="$(marked before)"
    if [[ -n $first ]] && git rev-parse --quiet --verify "$first^{commit}" >/dev/null; then started_from="$first"; fi
    if [[ $check -eq 0 && $(marked stage) == installed ]] && ! site_is_closed && { [[ $(marked bot) != 1 ]] || bot_is_active; }; then
        # Only opening the site or starting the bot was left, and a person has done it.
        rm -f "$MARK"
        unfinished=0
        started_from="$before"
    fi
fi
if [[ $unfinished -eq 1 ]]; then
    [[ $check -eq 0 ]] || stop 'прошлое обновление не закончено.' 'Запустите обновление без --check: оно пройдёт все шаги заново.'
    echo 'Прошлое обновление не закончено: его шаги выполняются заново.'
elif [[ $before == "$after" ]]; then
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
if bot_is_active; then
    bot_was_running=1
    [[ $restart -eq 1 ]] || stop 'бот работает.' \
        'Дождитесь конца текущего поиска и остановите его:  sudo systemctl stop '"$TARGET" \
        'или запустите обновление с --restart: оно само остановит и запустит бота.'
elif [[ $unfinished -eq 1 && $(marked bot) == 1 ]]; then
    # The run that did not finish stopped it.
    bot_was_running=1
fi

# ------------------------------------------------------------ backup
step 'Резервная копия'
backup="$(marked backup)"
if [[ $unfinished -eq 1 && -n $backup && -e $backup/COMPLETE.txt ]] && site_is_closed; then
    # Nobody has used the shop since, and vendor/ may be in pieces: the copy from before the update is the one to keep.
    echo "Копия уже есть: $backup"
else
    [[ -d $BACKUP_HOME ]] || sudo install -d -o "$(id -un)" -g "$(id -gn)" -m 750 "$BACKUP_HOME"
    backup="$BACKUP_HOME/$(date +%Y%m%d-%H%M%S)-$(git rev-parse --short HEAD)"
    mkdir -m 750 "$backup"
    install -m 600 .env "$backup/.env"
    php scripts/backup-before-update.php "$ROOT" "$backup" || stop 'не удалось снять копию базы.' 'Код и база не менялись.'
    bash scripts/backup-storage.sh "$ROOT" "$backup" || stop 'не удалось снять копию файлов магазина (storage/app).' 'Код и база не менялись.'
    echo "$before" > "$backup/git-commit-before.txt"
    echo 'Backup completed.' > "$backup/COMPLETE.txt"
    echo "Копия: $backup ($(du -sh "$backup" | cut -f1))"
fi

# ------------------------------------------------------------ replace the code
# From here a failure leaves the site in maintenance mode on purpose: half an
# update must not serve pages or take Telegram requests.
installed=0
# Says how things stand, from what is seen and done, not from where the script happens to be.
failed() {
    local again='scripts/update-server.sh' bot_is_down=0
    [[ $restart -eq 0 ]] || again+=' --restart'
    if [[ $bot_was_running -eq 1 ]] && ! bot_is_active; then bot_is_down=1; fi
    if [[ $installed -eq 1 ]]; then
        if site_is_closed; then
            printf '\nНовая версия установлена, но сайт ещё в режиме обслуживания.\n' >&2
            printf '  Откройте его:  sudo -u %s php artisan up\n' "$APP_USER" >&2
        else
            printf '\nНовая версия установлена, сайт работает.\n' >&2
        fi
        [[ $bot_is_down -eq 0 ]] || printf '  Бот остановлен. Запуск:  sudo systemctl start %s\n' "$TARGET" >&2
    else
        if site_is_closed; then
            printf '\nОбновление НЕ завершено. Сайт в режиме обслуживания.\n' >&2
            [[ $bot_is_down -eq 0 ]] || printf '  Бот остановлен: его запустит законченное обновление.\n' >&2
        else
            if [[ "$(git rev-parse HEAD)" == "$started_from" ]]; then
                printf '\nОбновление НЕ завершено. Сайт работает на прежней версии.\n' >&2
            else
                printf '\nОбновление НЕ завершено. Сайт открыт, но код уже новый, а остальные шаги не пройдены.\n' >&2
            fi
            [[ $bot_is_down -eq 0 ]] || printf '  Бот остановлен. Запуск:  sudo systemctl start %s\n' "$TARGET" >&2
        fi
        printf '  Устраните причину и запустите обновление снова:  %s\n' "$again" >&2
    fi
    printf '  Копия до обновления: %s\n' "$backup" >&2
}
mark begun || stop 'не удалось оставить отметку о начатом обновлении (storage/framework).' 'Код и база не менялись.'
trap failed ERR
trap 'failed; exit 130' INT TERM HUP

if [[ $bot_was_running -eq 1 ]] && bot_is_active; then
    step 'Останавливаю бота'
    sudo systemctl stop "$TARGET"
fi
# Closed by the run that did not finish, it stays so: artisan may not even start before composer has run.
if ! site_is_closed; then
    artisan down --retry=15 >/dev/null
    closed_here=1
fi

# Every step from here on may be done twice: git and composer have nothing left to do, npm ci starts from an empty
# folder, finished migrations are not run again, the top-up adds only what is missing, the rest is made anew.
step '1/7 Код'
mark code
git -c maintenance.auto=false merge --quiet --ff-only "origin/$BRANCH"
mark steps

step '2/7 PHP-зависимости'
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-scripts --no-progress
# Old manifests can name providers the new vendor/ no longer has, and then not
# even a cache clear boots. They are generated files, not data.
rm -f bootstrap/cache/packages.php bootstrap/cache/services.php
composer run-script post-autoload-dump --no-interaction

step '3/7 Зависимости интерфейса'
# The postinstall script of package.json sets up the Windows desktop panel.
npm ci --ignore-scripts --no-audit --no-fund

step '4/7 Миграции'
artisan migrate --force

# What an update brings as reference data; the command holds the list and only
# adds what is missing.
step '5/7 Справочные данные'
artisan catalog:top-up

step '6/7 Кэш приложения'
artisan optimize:clear
[[ -e public/storage ]] || php artisan storage:link

step '7/7 Сборка интерфейса'
npm run build

# php-fpm keeps compiled code in memory; workers read theirs once at start.
while read -r unit _; do
    [[ -z $unit ]] || sudo systemctl reload "$unit"
done < <(systemctl list-units --type=service --state=active --no-legend --plain 'php*-fpm.service')
artisan queue:restart >/dev/null

installed=1
mark installed
artisan up >/dev/null
closed_here=0
if [[ $bot_was_running -eq 1 ]]; then
    step 'Запускаю бота'
    sudo systemctl start "$TARGET"
fi
rm -f "$MARK"
trap - ERR INT TERM HUP

printf '\nОбновлено: %s -> %s\n' "$(git rev-parse --short "$started_from")" "$(git log -1 --format='%h %s')"
printf 'Копия до обновления: %s\n' "$backup"
if [[ $bot_was_running -eq 0 ]]; then
    printf 'Бот не запущен. Запуск:  sudo systemctl start %s\n' "$TARGET"
fi
