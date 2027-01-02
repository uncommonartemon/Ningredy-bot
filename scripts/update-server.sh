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
# stopped, or was killed at any moment, is started again the same way: it does
# what was left, and the copy from before the update stays the one it began with.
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
# Its stage says how far the update came: begun - nothing has changed yet; code - git may be cut in the middle of
# placing the files; steps - the code is new, the steps after it may be done or not; installed - all of them are done,
# only opening the site and starting the bot are left.
MARK="$ROOT/storage/framework/update-unfinished"
# Lies there while git works for this script: found later, that git was cut short.
GIT_AT_WORK="$MARK.git"
# `git status` would otherwise take the index's lock to write down what it has learnt.
export GIT_OPTIONAL_LOCKS=0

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
installed=0
stage=''
backup=''
started_from=''
bot_was_running=0
# Laravel's own file is looked at, not what this run has done: a run before it, or a person, may have closed or opened the site.
site_is_closed() { [[ -e "$ROOT/storage/framework/down" ]]; }
bot_is_active() { systemctl is-active --quiet "$TARGET"; }
marked() { sed -n "s/^$1=//p" "$MARK" 2>/dev/null | head -n 1 || true; }
# Written whole and then put in place, so that a cut leaves the old mark or the new one.
mark() {
    printf 'stage=%s\nbefore=%s\nbackup=%s\nbot=%s\n' "$1" "$started_from" "$backup" "$bot_was_running" > "$MARK.new" \
        && mv -f "$MARK.new" "$MARK" || return
    stage="$1"
}
git_writes() {
    local result=0
    : > "$GIT_AT_WORK" || return
    git "$@" || result=$?
    rm -f "$GIT_AT_WORK"
    return "$result"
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
close_site() { site_is_closed || artisan down --retry=15 >/dev/null || return; }

# The copy the update began with, and no other: one taken later would hold a changed database.
tell_copy() {
    if [[ -z $backup ]]; then
        printf '%sКопия до обновления не названа: отметка о прерванном обновлении повреждена. Копии лежат в %s\n' "$1" "$BACKUP_HOME"
    elif [[ -e $backup/COMPLETE.txt ]]; then
        printf '%sКопия до обновления: %s\n' "$1" "$backup"
    else
        printf '%sКопии состояния до этого обновления нет: папка %s удалена или неполна.\n' "$1" "$backup"
    fi
}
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
        printf '  Или запустите обновление снова, оно сделает только это:  %s\n' "$again" >&2
    else
        if site_is_closed; then
            printf '\nОбновление НЕ завершено. Сайт в режиме обслуживания.\n' >&2
            [[ $bot_is_down -eq 0 ]] || printf '  Бот остановлен: его запустит законченное обновление.\n' >&2
        else
            if [[ -n $started_from && "$(git rev-parse HEAD)" == "$started_from" ]]; then
                printf '\nОбновление НЕ завершено. Сайт работает на прежней версии.\n' >&2
            else
                printf '\nОбновление НЕ завершено. Сайт открыт, но код уже новый, а остальные шаги пройдены не все.\n' >&2
            fi
            [[ $bot_is_down -eq 0 ]] || printf '  Бот остановлен. Запуск:  sudo systemctl start %s\n' "$TARGET" >&2
        fi
        printf '  Устраните причину и запустите обновление снова:  %s\n' "$again" >&2
    fi
    tell_copy '  ' >&2
}
tell_from_here() {
    trap failed ERR
    trap 'failed; exit 130' INT TERM HUP
}

# What is left once every step is done: also all that a run finding the stage «installed» does.
open_and_start() {
    artisan up >/dev/null || return
    if [[ $bot_was_running -eq 1 ]] && ! bot_is_active; then
        step 'Запускаю бота'
        sudo systemctl start "$TARGET" || return
    fi
    rm -f "$MARK"
}
tell_done() {
    if [[ -n $started_from ]]; then
        printf '\nОбновлено: %s -> %s\n' "$(git rev-parse --short "$started_from")" "$(git log -1 --format='%h %s')"
    else
        printf '\nОбновлено до: %s\n' "$(git log -1 --format='%h %s')"
    fi
    tell_copy ''
    if ! bot_is_active; then
        printf 'Бот не запущен. Запуск:  sudo systemctl start %s\n' "$TARGET"
    fi
}

# Whoever still has the folder's descriptor holds the lock, a child left by a killed run too. Processes of other
# users cannot be looked into.
tell_holders() {
    local descriptor process last='' words
    for descriptor in /proc/[0-9]*/fd/*; do
        process="${descriptor#/proc/}"; process="${process%%/*}"
        [[ $process != "$$" && $process != "$last" && $descriptor -ef $ROOT/storage/framework ]] || continue
        words=()
        mapfile -d '' -t words < "/proc/$process/cmdline" || true
        words="${words[*]}"
        printf 'Работает процесс %s: %s\n' "$process" "${words:0:200}"
        last="$process"
    done 2>/dev/null
    [[ -n $last ]] || echo 'Чей процесс его держит, прочитать не удалось.'
}

[[ $EUID -ne 0 ]] || stop 'скрипт запущен от root.' 'Запустите его от пользователя, которому принадлежит код.'
cd "$ROOT"
for tool in git php composer npm node sudo tar flock; do
    command -v "$tool" >/dev/null || stop "не найдена программа $tool."
done

# ------------------------------------------------------------ an update that did not finish
framework="$ROOT/storage/framework"
[[ -d $framework && -r $framework && -w $framework && -x $framework ]] \
    || stop 'папки storage/framework нет, или она закрыта для вас.' 'Этот запуск ничего не изменил.'
# Two updates at once would each undo the other's steps. What a killed run left working (git, npm, composer) holds the
# folder as well, so the next run does not join in.
exec 9< "$framework"
if ! flock -n 9; then
    mapfile -t holders < <(exec 9<&-; tell_holders)
    stop 'обновление уже идёт.' "${holders[@]}" 'Дождитесь, пока оно закончится; зависший процесс завершите сами.'
fi

if [[ -e $MARK ]]; then
    unfinished=1
    stage="$(marked stage)"
    # A mark that a power cut has spoilt: the worst is taken for true, that git was at work.
    case "$stage" in begun|code|steps|installed) ;; *) stage=code ;; esac
    backup="$(marked backup)"
    first="$(marked before)"
    if [[ -n $first ]] && git rev-parse --quiet --verify "$first^{commit}" >/dev/null; then started_from="$first"; fi
    if [[ $(marked bot) == 1 ]]; then bot_was_running=1; fi
    if [[ $stage == installed ]] && ! site_is_closed && { [[ $bot_was_running -eq 0 ]] || bot_is_active; }; then
        # A person has done what was left.
        [[ $check -eq 1 ]] || rm -f "$MARK"
        unfinished=0
    fi
fi
if [[ $unfinished -eq 1 ]]; then
    [[ $check -eq 0 ]] || stop 'прошлое обновление не закончено.' 'Запустите обновление без --check: оно сделает то, что осталось.'
    if [[ $stage == installed ]]; then installed=1; fi
    tell_from_here
    if [[ $installed -eq 1 ]]; then
        echo 'Прошлое обновление установлено: осталось открыть сайт и запустить бота, если он был остановлен.'
        open_and_start
        trap - ERR INT TERM HUP
        tell_done
        echo 'Если вышла версия новее, запустите обновление ещё раз.'
        exit 0
    fi
    echo 'Прошлое обновление не закончено: делаю то, что осталось.'
fi
if [[ -e $GIT_AT_WORK || ( $unfinished -eq 1 && $stage == code ) ]]; then
    # The updater's own lock is held, so the git that made these is dead. Other checkouts of the repository keep theirs.
    common="$(cd "$(git rev-parse --git-common-dir)" && pwd)"
    find "$common" "$(git rev-parse --absolute-git-dir)" -path "$common/worktrees" -prune -o -type f -name '*.lock' -exec rm -f {} +
    rm -f "$GIT_AT_WORK"
fi
if [[ $unfinished -eq 1 && $stage == code ]]; then
    # The folder was clean before git began. The index may be cut short too: it is made anew from the last commit, which
    # also ends a merge that was not finished. Whatever then differs is put aside, not thrown away.
    rm -f "$(git rev-parse --git-path index)"
    git reset --quiet
    if [[ -n "$(git status --porcelain)" ]]; then
        git stash push --quiet --include-untracked -m 'update-server: файлы прерванного обновления' \
            || stop 'не удалось убрать файлы прерванного обновления.'
        echo 'Файлы, оставшиеся от прерванного обновления, убраны в git stash, вместе с другими лишними файлами папки.'
    fi
fi
for required in .env vendor/autoload.php composer.lock package-lock.json artisan; do
    # A run killed inside composer may have left vendor/ in pieces; this one puts it together.
    [[ -e $required || ( $required == vendor/* && $unfinished -eq 1 ) ]] || stop "нет файла $required." 'Это не установленный проект: сначала выполните первую установку.'
done

# ------------------------------------------------------------ what would arrive
[[ "$(git rev-parse --abbrev-ref HEAD)" == "$BRANCH" ]] || stop "проект стоит не на ветке $BRANCH."
changes="$(git status --porcelain)"
[[ -z $changes ]] || stop 'в папке проекта есть локальные правки.' "$changes"

step 'Проверяю GitHub'
# Git tidies up after a fetch; not in the background, where it would hold the lock after this script has ended.
git_writes -c gc.autoDetach=false -c maintenance.autoDetach=false fetch --quiet origin "$BRANCH" || stop 'не удалось получить версию с GitHub.'
before="$(git rev-parse HEAD)"
after="$(git rev-parse "origin/$BRANCH")"
if [[ $unfinished -eq 0 && $before == "$after" ]]; then
    echo "Уже свежая версия: $(git log -1 --format='%h %s')"
    exit 0
fi
git merge-base --is-ancestor "$before" "$after" || stop 'история проекта разошлась с GitHub.' 'Здесь есть коммиты, которых нет в origin/main. Разберитесь с ними вручную.'
git log --format='  %h %ad %s' --date=short "$before..$after"
if [[ $check -eq 1 ]]; then
    exit 0
fi

# ------------------------------------------------------------ the bot
if bot_is_active; then
    [[ $restart -eq 1 ]] || stop 'бот работает.' \
        'Дождитесь конца текущего поиска и остановите его:  sudo systemctl stop '"$TARGET" \
        'или запустите обновление с --restart: оно само остановит и запустит бота.'
    bot_was_running=1
fi

# ------------------------------------------------------------ backup
# Taken by the run that begins the update, before anything has changed; a run that goes on after that keeps to it.
step 'Резервная копия'
if [[ $unfinished -eq 1 && $stage != begun ]]; then
    tell_copy ''
    mark "$stage"
else
    [[ -d $BACKUP_HOME ]] || sudo install -d -o "$(id -un)" -g "$(id -gn)" -m 750 "$BACKUP_HOME"
    copy="$BACKUP_HOME/$(date +%Y%m%d-%H%M%S)-$(git rev-parse --short HEAD)"
    [[ ! -e $copy ]] || stop 'в эту же секунду уже начата другая копия.' 'Запустите обновление ещё раз.' 'Этот запуск ничего не изменил.'
    mkdir -m 750 "$copy" && install -m 600 .env "$copy/.env" || stop "не удалось создать папку копии $copy." 'Этот запуск ничего не изменил.'
    php scripts/backup-before-update.php "$ROOT" "$copy" || stop 'не удалось снять копию базы.' 'Этот запуск ничего не изменил.'
    bash scripts/backup-storage.sh "$ROOT" "$copy" || stop 'не удалось снять копию файлов магазина (storage/app).' 'Этот запуск ничего не изменил.'
    echo "$before" > "$copy/git-commit-before.txt"
    # On the disk before it is called whole.
    sync -f "$copy"
    echo 'Backup completed.' > "$copy/COMPLETE.txt"
    echo "Копия: $copy ($(du -sh "$copy" | cut -f1))"
    backup="$copy"
    started_from="$before"
    mark begun || stop 'не удалось оставить отметку о начатом обновлении (storage/framework).' 'Этот запуск ничего не изменил.'
fi

# ------------------------------------------------------------ replace the code
# From here a failure leaves the site in maintenance mode on purpose: half an
# update must not serve pages or take Telegram requests.
tell_from_here
if bot_is_active; then
    step 'Останавливаю бота'
    sudo systemctl stop "$TARGET"
fi
if [[ $stage == begun ]]; then
    close_site
else
    # A person may have opened the site while vendor/ lay in pieces: artisan starts again after composer.
    close_site || echo 'Закрыть сайт пока нельзя: это будет сделано после PHP-зависимостей.' >&2
fi

# Every step after the code may be done twice: composer has nothing left to do, npm ci starts from an empty folder,
# finished migrations are not run again, the top-up adds only what is missing, the rest is made anew.
step '1/7 Код'
if [[ $before != "$after" ]]; then
    mark code
    git_writes -c maintenance.auto=false merge --quiet --ff-only "origin/$BRANCH"
fi
if [[ $stage != steps ]]; then
    # A power cut must not empty files that git has already called placed.
    sync -f "$ROOT"
    mark steps
fi

step '2/7 PHP-зависимости'
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-scripts --no-progress
# Old manifests can name providers the new vendor/ no longer has, and then not
# even a cache clear boots. They are generated files, not data.
rm -f bootstrap/cache/packages.php bootstrap/cache/services.php
composer run-script post-autoload-dump --no-interaction
close_site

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

mark installed
installed=1
open_and_start
trap - ERR INT TERM HUP
tell_done
