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
# Placing the code touches only files that git tracks in the old or the new version.
#
# Knobs (environment): NINGREDY_ROOT (the project; by default the one this script
# lies in, so a copy from outside can update it), NINGREDY_APP_USER (www-data),
# NINGREDY_TARGET (ningredy.target), NINGREDY_BACKUP_DIR (<project>-backups next
# to the project).
set -euo pipefail

SELF="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/$(basename "${BASH_SOURCE[0]}")"
ROOT="$(cd "${NINGREDY_ROOT:-$(dirname "$SELF")/..}" 2>/dev/null && pwd)" || ROOT="${NINGREDY_ROOT:-}"
# The command as it was run: a person is told to run this one again.
COMMAND='scripts/update-server.sh'
[[ $SELF -ef $ROOT/scripts/update-server.sh ]] || COMMAND="$(printf 'NINGREDY_ROOT=%q bash %q' "$ROOT" "$SELF")"
APP_USER="${NINGREDY_APP_USER:-www-data}"
TARGET="${NINGREDY_TARGET:-ningredy.target}"
BACKUP_HOME="${NINGREDY_BACKUP_DIR:-$(dirname "$ROOT")/$(basename "$ROOT")-backups}"
BRANCH="main"
# Left while an update is not finished, taken away when it ends well. It lies beside Laravel's own `down`: both the
# updater and the application's user reach the folder, git ignores the file, and a backup copies only storage/app.
# Its stage says how far the update came: begun - nothing has changed yet; code - git may be cut in the middle of
# placing the files; steps - the code is new, the steps after it may be done or not; installed - all of them are done,
# only opening the site and starting the bot are left. The updater's other files there have its name as their beginning.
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
        -h|--help) sed -n '2,25p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) echo "Неизвестный параметр: $argument" >&2; exit 2 ;;
    esac
done

unfinished=0
installed=0
stage=''
backup=''
started_from=''
bot_was_running=0
going_to=''     # the version git was putting in place
set_aside=''    # commits that hold the files put aside
# Laravel's own file is looked at, not what this run has done: a run before it, or a person, may have closed or opened the site.
site_is_closed() { [[ -e "$ROOT/storage/framework/down" ]]; }
bot_is_active() { systemctl is-active --quiet "$TARGET"; }
marked() { sed -n "s/^$1=//p" "$MARK" 2>/dev/null | head -n 1 || true; }
# Written whole and then put in place, so that a cut leaves the old mark or the new one.
mark() {
    printf 'stage=%s\nbefore=%s\nto=%s\nbackup=%s\nbot=%s\naside=%s\n' \
        "$1" "$started_from" "$going_to" "$backup" "$bot_was_running" "$set_aside" > "$MARK.new" \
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

# The updater's own files are nobody's changes, whether .gitignore knows them yet or not.
local_changes() { git status --porcelain "$@" -- . ':(exclude,glob)storage/framework/update-unfinished*'; }
again() { printf '%s' "$COMMAND"; [[ $restart -eq 0 ]] || printf ' --restart'; }

step() { printf '\n== %s\n' "$*"; }
stop() { printf '\nОбновление остановлено: %s\n' "$1" >&2; shift; for line in "$@"; do printf '  %s\n' "$line" >&2; done
    if [[ $unfinished -eq 1 ]] && site_is_closed; then
        printf '  Прошлое обновление не закончено, сайт в режиме обслуживания.\n' >&2
    elif site_is_closed; then
        printf '  Сайт в режиме обслуживания.\n' >&2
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
        printf '%sКопия до обновления неизвестна: записи о ней нет. Копии лежат в %s\n' "$1" "$BACKUP_HOME"
    elif [[ -e $backup/COMPLETE.txt ]]; then
        printf '%sКопия до обновления: %s\n' "$1" "$backup"
    else
        printf '%sКопии состояния до этого обновления нет: папка %s удалена или неполна.\n' "$1" "$backup"
    fi
}
# Says how things stand, from what is seen and done, not from where the script happens to be.
failed() {
    local bot_is_down=0
    if [[ $bot_was_running -eq 1 ]] && ! bot_is_active; then bot_is_down=1; fi
    if [[ $installed -eq 1 ]]; then
        if site_is_closed; then
            printf '\nНовая версия установлена, но сайт ещё в режиме обслуживания.\n' >&2
            printf '  Откройте его:  sudo -u %s php artisan up\n' "$APP_USER" >&2
        else
            printf '\nНовая версия установлена, сайт работает.\n' >&2
        fi
        [[ $bot_is_down -eq 0 ]] || printf '  Бот остановлен. Запуск:  sudo systemctl start %s\n' "$TARGET" >&2
        printf '  Или запустите обновление снова, оно сделает только это:  %s\n' "$(again)" >&2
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
        printf '  Устраните причину и запустите обновление снова:  %s\n' "$(again)" >&2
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
    forget_mark
}
forget_mark() { rm -f "$MARK" "$MARK".{new,git,index,index.lock,list,said}; }
tell_done() {
    if [[ -n $started_from ]]; then
        printf '\nОбновлено: %s -> %s\n' "$(git rev-parse --short "$started_from")" "$(git log -1 --format='%h %s')"
    else
        printf '\nОбновлено до: %s\n' "$(git log -1 --format='%h %s')"
    fi
    tell_copy ''
    tell_set_aside $set_aside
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

# ------------------------------------------------------------ files in the way of the code
# None of this asks .gitignore: an update cut while that file is empty would call .env and vendor/ strangers. Only paths
# that git tracks in the version the folder stood at or in the one it is going to are ever touched.
lies_there() { [[ -f $1 || -L $1 ]]; }
# read_paths <name of a set> <command that prints paths ending in NUL>
read_paths() {
    local -n paths="$1"
    local found path
    shift
    "$@" > "$MARK.list" || return
    mapfile -d '' -t found < "$MARK.list"
    for path in "${found[@]}"; do paths["$path"]=1; done
    rm -f "$MARK.list"
}
paths_of() { git ls-tree -r -z --name-only "$1"; }
# The paths of a version whose file is missing or is not that version's.
differ_from() {
    rm -f "$MARK.index" "$MARK.index.lock"
    GIT_INDEX_FILE="$MARK.index" git read-tree "$1" || return
    GIT_INDEX_FILE="$MARK.index" git update-index -q --refresh > /dev/null || true
    GIT_INDEX_FILE="$MARK.index" git diff-files --name-only --no-renames -z || return
    rm -f "$MARK.index"
}
# Git fills a file from its beginning, so what it did not finish is the beginning of a version's file.
is_begun_from() {
    [[ -f $2 && ! -L $2 ]] && cmp -s -n "$(stat -c %s "$2")" <(git cat-file --filters "$1:$2" 2>/dev/null) "$2"
}
tell_set_aside() {
    local commit path
    for commit in "$@"; do
        echo 'Файлы с правками, которых нет ни в прежней версии, ни в новой, отложены:'
        while IFS= read -r -d '' path; do printf '  %s\n' "$path"; done < <(paths_of "$commit")
        printf '  Вернуть их:  git -C %q checkout %s -- .\n' "$ROOT" "$(git rev-parse --short "$commit")"
    done
}
# Keeps the files in a commit of their own, byte for byte; it holds nothing else, so one command brings back just them.
put_aside() {
    local tree commit last="${set_aside##* }"
    rm -f "$MARK.index" "$MARK.index.lock"
    tree="$(export GIT_INDEX_FILE="$MARK.index" GIT_ATTR_SOURCE="$(git hash-object -t tree /dev/null)"
        printf '%s\0' "$@" | git update-index --add -z --stdin && git write-tree)" || return
    rm -f "$MARK.index"
    # A run cut right after this had them already.
    [[ -z $last || "$(git rev-parse "$last^{tree}")" != "$tree" ]] || return 0
    commit="$(git -c user.name=update-server -c user.email=update-server@localhost commit-tree -m 'update-server: отложенные файлы' "$tree")" || return
    git update-ref "refs/update-server/$commit" "$commit" || return
    sync -f "$(git rev-parse --git-common-dir)" || return
    set_aside="${set_aside:+$set_aside }$commit"
    mark "$stage" || return
    tell_set_aside "$commit"
}
not_put_aside() { stop 'не удалось отложить файлы с правками, они остались на месте.' "${@@Q}" "Устраните причину и запустите обновление снова:  $(again)"; }
# A folder or a link that git does not know, where a file of the project belongs: git would delete it to make room.
stop_if_blocked() {
    local path part
    local -A seen=()
    for path in "$@"; do
        part="$path"
        while [[ $part == */* ]]; do
            part="${part%/*}"
            [[ -z ${seen[$part]+x} ]] || break
            seen["$part"]=1
            if [[ -L $part || ( -e $part && ! -d $part ) ]] && [[ -z "$(git ls-files -- "$part")" ]]; then stop_blocked "$part"; fi
        done
        if [[ -d $path && ! -L $path && -n "$(git ls-files --others -- "$path/" | head -n 1)" ]]; then stop_blocked "$path"; fi
    done
}
stop_blocked() { stop "на месте файлов проекта лежит то, чего git не знает: $1" "Уберите это в другое место и запустите обновление снова:  $(again)"; }

# A cut checkout is brought back to the last commit, from which git then begins again. The folder was clean before git
# began, so a file that is neither version's, nor the beginning of one, was changed by a person: it is put aside.
finish_cut_checkout() {
    local from="${started_from:-HEAD}" path
    local -A changed=() of_head=() of_from=() of_to=() not_head=() not_from=() not_to=()
    local foreign=() extra=() back=()
    # The index may be cut short too: it is made anew from the last commit, which also ends an unfinished merge.
    rm -f "$(git rev-parse --git-path index)"
    git reset --quiet || return
    read_paths changed git diff-tree -r -z --no-renames --name-only "$from" "$going_to" || return
    read_paths of_head paths_of HEAD || return
    read_paths of_from paths_of "$from" || return
    read_paths of_to paths_of "$going_to" || return
    read_paths not_head differ_from HEAD || return
    read_paths not_from differ_from "$from" || return
    read_paths not_to differ_from "$going_to" || return
    is_gits() {
        [[ -n ${changed[$1]+x} ]] || return 1
        [[ -z ${of_from[$1]+x} || -n ${not_from[$1]+x} ]] || return 0
        [[ -z ${of_to[$1]+x} || -n ${not_to[$1]+x} ]] || return 0
        is_begun_from "$going_to" "$1" || is_begun_from "$from" "$1"
    }
    for path in "${!of_from[@]}" "${!of_to[@]}"; do
        if [[ -z ${of_head[$path]+x} ]] && lies_there "$path"; then extra+=("$path"); of_head["$path"]=1; fi
    done
    back=("${!not_head[@]}")
    for path in "${back[@]}" "${extra[@]}"; do
        if lies_there "$path" && ! is_gits "$path"; then foreign+=("$path"); fi
    done
    if [[ ${#foreign[@]} -gt 0 ]]; then put_aside "${foreign[@]}" || not_put_aside "${foreign[@]}"; fi
    if [[ ${#extra[@]} -gt 0 ]]; then printf '%s\0' "${extra[@]}" | xargs -0 rm -f -- || return; fi
    if [[ ${#back[@]} -gt 0 ]]; then
        # --force makes room for a file where git has begun a folder: by now it may hold nothing of anybody's.
        stop_if_blocked "${back[@]}"
        printf '%s\0' "${back[@]}" | git checkout-index --force -z --stdin || return
    fi
}

[[ $EUID -ne 0 ]] || stop 'скрипт запущен от root.' 'Запустите его от пользователя, которому принадлежит код.'
[[ -e $ROOT/.git ]] || stop "проекта нет в папке ${ROOT:-/}." "Укажите его папку:  NINGREDY_ROOT=<папка проекта> bash $(printf %q "$SELF")"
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
    going_to="$(marked to)"
    git rev-parse --quiet --verify "$going_to^{commit}" >/dev/null || going_to="$(git rev-parse "origin/$BRANCH")"
    for commit in $(marked aside); do
        if git rev-parse --quiet --verify "$commit^{commit}" >/dev/null; then set_aside="${set_aside:+$set_aside }$commit"; fi
    done
    # A spoilt mark does not remember the bot; then the option decides.
    case "$(marked bot)" in 1) bot_was_running=1 ;; 0) ;; *) bot_was_running=$restart ;; esac
    if [[ $stage == installed ]] && ! site_is_closed && { [[ $bot_was_running -eq 0 ]] || bot_is_active; }; then
        # A person has done what was left.
        tell_set_aside $set_aside
        [[ $check -eq 1 ]] || forget_mark
        unfinished=0
    fi
fi
if [[ $unfinished -eq 1 ]]; then
    [[ $check -eq 0 ]] || stop 'прошлое обновление не закончено.' "Запустите обновление без --check, оно сделает то, что осталось:  $COMMAND"
    if [[ $stage == installed ]]; then installed=1; fi
    tell_from_here
    if [[ $installed -eq 1 ]]; then
        echo 'Прошлое обновление установлено: осталось открыть сайт и запустить бота, если он был остановлен.'
        open_and_start
        trap - ERR INT TERM HUP
        tell_done
        echo "Если вышла версия новее, запустите обновление ещё раз:  $(again)"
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
    finish_cut_checkout || { failed; exit 1; }
fi
# The state of the shop speaks too, not the mark alone: a site that stands closed without one was closed by an update
# whose mark is lost, by the script from before the mark, or by a person.
closed_without_mark=0
if [[ $unfinished -eq 0 ]] && site_is_closed; then closed_without_mark=1; fi
for required in .env vendor/autoload.php composer.lock package-lock.json artisan; do
    # A run killed inside composer may have left vendor/ in pieces; this one puts it together.
    [[ -e $required || ( $required == vendor/* && ( $unfinished -eq 1 || $closed_without_mark -eq 1 ) ) ]] || stop "нет файла $required." 'Это не установленный проект: сначала выполните первую установку.'
done

# ------------------------------------------------------------ what would arrive
[[ "$(git rev-parse --abbrev-ref HEAD)" == "$BRANCH" ]] || stop "проект стоит не на ветке $BRANCH."
# What git does not track cannot be harmed by a run that goes on, and is no reason to leave the shop half-updated.
if [[ $unfinished -eq 1 ]]; then changes="$(local_changes --untracked-files=no)"; else changes="$(local_changes)"; fi
[[ -z $changes ]] || stop 'в папке проекта есть локальные правки.' "$changes"

step 'Проверяю GitHub'
# Git tidies up after a fetch; not in the background, where it would hold the lock after this script has ended.
git_writes -c gc.autoDetach=false -c maintenance.autoDetach=false fetch --quiet origin "$BRANCH" || stop 'не удалось получить версию с GitHub.'
before="$(git rev-parse HEAD)"
after="$(git rev-parse "origin/$BRANCH")"
if [[ $unfinished -eq 0 && $closed_without_mark -eq 0 && $before == "$after" ]]; then
    if bot_is_active; then bot='бот работает.'; else bot="бот не запущен. Запуск:  sudo systemctl start $TARGET"; fi
    printf 'Уже свежая версия: %s. Сайт открыт, %s\n' "$(git log -1 --format='%h %s')" "$bot"
    exit 0
fi
if [[ $closed_without_mark -eq 1 ]]; then
    bot_was_running=$restart
    if [[ $before == "$after" || ! -e vendor/autoload.php ]]; then
        [[ $check -eq 0 ]] || stop 'сайт закрыт, а записи о начатом обновлении нет: похоже, оно было прервано.' "Запустите обновление без --check, оно пройдёт все шаги заново:  $COMMAND"
        echo 'Сайт закрыт, а записи о начатом обновлении нет. Похоже, оно было прервано, и неизвестно, на каком шаге: прохожу все шаги заново.'
        unfinished=1
        stage=steps
    else
        echo 'Сайт уже закрыт, а записи о начатом обновлении нет: копия будет снята с того, что есть сейчас, в конце сайт откроется.'
    fi
fi
git merge-base --is-ancestor "$before" "$after" || stop 'история проекта разошлась с GitHub.' 'Здесь есть коммиты, которых нет в origin/main. Разберитесь с ними вручную.'
git log --format='  %h %ad %s' --date=short "$before..$after"
mapfile -d '' -t arriving < <(git diff-tree -r -z --no-renames --diff-filter=A --name-only "$before" "$after")
stop_if_blocked "${arriving[@]}"
if [[ $check -eq 1 ]]; then
    exit 0
fi

# ------------------------------------------------------------ the bot
if bot_is_active; then
    [[ $restart -eq 1 ]] || stop 'бот работает.' \
        'Дождитесь конца текущего поиска и остановите его:  sudo systemctl stop '"$TARGET" \
        "или запустите обновление с --restart, оно само остановит и запустит бота:  $COMMAND --restart"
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
    [[ ! -e $copy ]] || stop 'в эту же секунду уже начата другая копия.' "Запустите обновление ещё раз:  $(again)" 'Этот запуск ничего не изменил.'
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
    going_to="$after"
    mark code
    # Git would overwrite an ignored file that lies where the new version brings one.
    in_the_way=()
    foreign=()
    for path in "${arriving[@]}"; do
        lies_there "$path" || continue
        in_the_way+=("$path")
        if [[ -L $path || "$(git hash-object -- "$path")" != "$(git rev-parse "$after:$path")" ]]; then foreign+=("$path"); fi
    done
    if [[ ${#foreign[@]} -gt 0 ]]; then put_aside "${foreign[@]}" || not_put_aside "${foreign[@]}"; fi
    if [[ ${#in_the_way[@]} -gt 0 ]]; then rm -f -- "${in_the_way[@]}"; fi
    if ! git_writes -c maintenance.auto=false merge --quiet --ff-only "$after" 2> "$MARK.said"; then
        if grep -q '\.lock' "$MARK.said"; then
            printf '\nКод не заменён: в эту минуту с папкой проекта работала другая программа git. Новый запуск закончит обновление.\n' >&2
        else
            cat "$MARK.said" >&2
        fi
        failed
        exit 1
    fi
    rm -f "$MARK.said"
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
