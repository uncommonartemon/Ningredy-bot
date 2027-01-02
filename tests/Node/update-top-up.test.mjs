import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync, spawn, spawnSync } from 'node:child_process';
import { once } from 'node:events';
import { chmodSync, copyFileSync, existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, utimesSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

// Every way of updating an installation tops up the reference data with the one command that holds
// the list. The server's script runs here for real on a temporary project with a real Git remote;
// sudo, systemctl, php, composer and npm are substitutes that only write down what was asked.
const project = fileURLToPath(new URL('../..', import.meta.url));
const text = (file) => readFileSync(join(project, file), 'utf8');
const nullDevice = process.platform === 'win32' ? 'NUL' : '/dev/null';
const environment = { ...process.env, GIT_CONFIG_GLOBAL: nullDevice, GIT_CONFIG_NOSYSTEM: '1' };
const root = typeof process.getuid === 'function' && process.getuid() === 0;
const skip = process.platform === 'win32' ? 'the server update runs on Linux' : root ? 'the script refuses root' : false;

for (const [file, migrate, topUp, clear] of [
    ['scripts/update-server.sh', 'artisan migrate --force', 'artisan catalog:top-up', 'artisan optimize:clear'],
    ['scripts/update-and-start.ps1', "@('artisan', 'migrate', '--force')", "@('artisan', 'catalog:top-up')", "@('artisan', 'optimize:clear')"],
    ['.claude/skills/update-bot/SKILL.md', 'php artisan migrate --force', 'php artisan catalog:top-up', 'php artisan optimize:clear'],
]) {
    test(`${file} tops up after the migrations and names no seeder`, () => {
        const steps = text(file);
        assert.equal(steps.split(/\r?\n/).filter((line) => line.includes(topUp) && !line.startsWith('- ')).length, 1);
        assert.ok(steps.indexOf(migrate) !== -1 && steps.indexOf(migrate) < steps.indexOf(topUp));
        assert.ok(steps.indexOf(topUp) < steps.indexOf(clear));
        // The skill's one seeder is for a branch older than the command.
        assert.doesNotMatch(steps.replace(/^- A branch cut before the command existed.*$/m, ''), /db:seed|\w+Seeder\b/);
    });
}

// A first installation runs the same command, or it would lack the data until its first update.
for (const [file, ways] of [['README.md', 2], ['composer.json', 2], ['scripts/start-ningredy.ps1', 1]]) {
    test(`${file}: every first migration is followed by the top-up`, () => {
        const lines = text(file).split(/\r?\n/);
        const migrations = lines.flatMap((line, index) => /php artisan migrate\b/.test(line) ? [index] : []);
        assert.equal(migrations.length, ways);
        for (const index of migrations) assert.match(lines[index + 1], /php artisan catalog:top-up/, lines[index]);
    });
}

test('a branch older than the command still gets the starter data', () => {
    assert.match(text('.claude/skills/update-bot/SKILL.md'), /branch cut before the command existed.*db:seed --class="Database\\\\Seeders\\\\StarterCatalogSeeder" --force/);
});

function git(cwd, ...args) {
    return execFileSync('git', args, { cwd, env: environment, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
}

const own = { '.env': 'KEY=1\n', 'database/database.sqlite': 'rows\0', 'storage/app/public/photo.jpg': 'photo', 'vendor/autoload.php': '', 'vendor/package/file.php': '<?php', 'public/build/manifest.json': '{}' };

function server(t, { bot = false, bare = false } = {}) {
    const work = mkdtempSync(join(tmpdir(), 'ningredy-update-'));
    t.after(() => rmSync(work, { recursive: true, force: true }));
    const [installed, remote, upstream, tools, backups] = ['shop', 'remote.git', 'upstream', 'tools', 'backups'].map((name) => join(work, name));
    const at = (name) => join(installed, 'storage/framework', name);
    for (const folder of [join(installed, 'scripts'), join(installed, 'vendor'), at(''), tools, backups]) mkdirSync(folder, { recursive: true });
    for (const file of ['scripts/update-server.sh', 'scripts/backup-storage.sh', 'storage/framework/.gitignore']) copyFileSync(join(project, file), join(installed, file));
    writeFileSync(join(work, 'database'), 'before\n');
    for (const file of ['artisan', 'composer.lock', 'package-lock.json', '.env', 'vendor/autoload.php']) writeFileSync(join(installed, file), '');
    writeFileSync(join(installed, '.gitignore'), '.env\nvendor/\n');
    if (bare) {
        // Nothing but the root .gitignore protects what belongs to the shop.
        rmSync(at('.gitignore'));
        writeFileSync(join(installed, '.gitignore'), '.env\n/vendor/\n/public/build/\n/storage/\n/database/*.sqlite\n');
        for (const [file, body] of Object.entries(own)) {
            mkdirSync(join(installed, file, '..'), { recursive: true });
            writeFileSync(join(installed, file), body);
        }
    }
    git(installed, 'init', '-b', 'main');
    git(work, 'init', '--bare', '-b', 'main', remote);
    git(installed, 'remote', 'add', 'origin', remote);
    const release = (version, folder = upstream) => {
        writeFileSync(join(folder, 'version.txt'), version);
        git(folder, 'add', '.');
        git(folder, '-c', 'user.name=Updater test', '-c', 'user.email=fixture@example.invalid', 'commit', '-m', version);
        git(folder, 'push', '-u', 'origin', 'main');
    };
    release('old', installed);
    git(work, 'clone', '-b', 'main', remote, upstream);
    release('new');

    const [trace, active, trouble] = ['trace.txt', 'bot-is-active', 'trouble'].map((name) => join(work, name));
    if (bot) writeFileSync(active, '');
    // One line in `trouble`, «action|words of the command», makes that command fail or kill the update.
    const stub = (name, body) => {
        writeFileSync(join(tools, name), `#!/usr/bin/env bash
asked="$(basename "$0") $*"
asked="\${asked//"${installed}/"/}"
echo "$asked" >> "${trace}"
IFS='|' read -r action words < "${trouble}" 2>/dev/null
if [[ -n $words && $asked == *"$words"* ]]; then
    [[ $action != merging ]] || { echo half > version.txt; touch .git/index.lock; action=KILL; }
    [[ $action != locked ]] || { touch .git/index.lock; PATH="\${PATH#*:}" exec git "$@"; }
    [[ $action == fail ]] || { kill -s "$action" "$PPID"; exit 0; }
    exit 9
fi
${body}
`);
        chmodSync(join(tools, name), 0o755);
    };
    // «sudo -u somebody php …» becomes the php below; nothing is ever run as another user.
    writeFileSync(join(tools, 'sudo'), '#!/usr/bin/env bash\n[[ $1 != -u ]] || shift 2\nexec "$@"\n');
    chmodSync(join(tools, 'sudo'), 0o755);
    stub('systemctl', `case $1 in is-active) [[ -e "${active}" ]] ;; start) touch "${active}" ;; stop) rm -f "${active}" ;; esac`);
    stub('git', `PATH="\${PATH#*:}" exec git "$@"`);
    for (const tool of ['sync', 'npm']) stub(tool, 'exit 0');
    for (const tool of ['mv', 'install']) stub(tool, `PATH="\${PATH#*:}" exec ${tool} "$@"`);
    stub('composer', '[[ $1 != install ]] || touch vendor/autoload.php');
    // Without vendor/ neither artisan nor the copy of the database starts, as in life.
    stub('php', `[[ -e vendor/autoload.php ]] || exit 1
case "$*" in
    *"artisan down"*) touch storage/framework/down ;;
    *"artisan up") rm -f storage/framework/down ;;
    *"artisan migrate"*) echo migrated >> "${join(work, 'database')}" ;;
    *backup-before-update.php*) cp "${join(work, 'database')}" "$3/database.sqlite" ;;
esac`);

    return {
        installed, upstream, backups, release, at,
        startBot: () => writeFileSync(active, ''),
        mark: (change) => writeFileSync(at('update-unfinished'), change(readFileSync(at('update-unfinished'), 'utf8'))),
        openByHand: () => rmSync(at('down')),
        commit: (name = 'HEAD') => git(installed, 'rev-parse', name),
        copies: () => readdirSync(backups).map((name) => join(backups, name)),
        // What the copy holds, looked at and not taken from the script's words.
        copy: (folder) => ({ commit: readFileSync(join(folder, 'git-commit-before.txt'), 'utf8').trim(), database: readFileSync(join(folder, 'database.sqlite'), 'utf8') }),
        botRuns: () => existsSync(active),
        siteIsClosed: () => existsSync(at('down')),
        marked: () => existsSync(at('update-unfinished')),
        version: () => readFileSync(join(installed, 'version.txt'), 'utf8'),
        untouched: () => Object.entries(own).forEach(([file, body]) => assert.equal(readFileSync(join(installed, file), 'utf8'), body, file)),
        asides: () => git(installed, 'for-each-ref', '--format=%(objectname)', 'refs/update-server').split('\n').filter(Boolean),
        run({ trouble: asked = '', restart = bot, check = false, outside = '' } = {}) {
            writeFileSync(trouble, `${asked}\n`);
            writeFileSync(trace, '');
            const result = spawnSync('bash', [outside || join(installed, 'scripts/update-server.sh'), ...(restart ? ['--restart'] : []), ...(check ? ['--check'] : [])], {
                env: { ...environment, PATH: `${tools}:${process.env.PATH}`, NINGREDY_BACKUP_DIR: backups, NINGREDY_APP_USER: 'nobody', NINGREDY_TARGET: 'fixture.target', ...(outside ? { NINGREDY_ROOT: installed } : {}) },
                encoding: 'utf8', timeout: 30000,
            });

            return { ...result, trace: readFileSync(trace, 'utf8'), told: result.stdout + result.stderr };
        },
    };
}

const steps = ['composer install', 'composer run-script', 'npm ci', 'artisan migrate --force', 'artisan catalog:top-up', 'artisan optimize:clear', 'npm run build', 'artisan queue:restart', 'artisan up'];

/** Every step ran, in its order, and the shop stands as after an ordinary update. */
function completed(shop, update, bot = false) {
    assert.equal(update.status, 0, update.told);
    const order = steps.map((step) => update.trace.indexOf(step));
    assert.ok(!order.includes(-1), update.trace);
    assert.deepEqual(order, [...order].sort((a, b) => a - b), update.trace);
    assert.deepEqual([shop.version(), shop.siteIsClosed(), shop.marked(), shop.botRuns()], ['new', false, false, bot], update.told);
    assert.match(update.stdout, /Обновлено: \w+ -> \w+ new/);
}

/** Every step was done before: the site was opened, the bot started, and nothing else was touched. */
function onlyFinished(shop, update) {
    assert.equal(update.status, 0, update.told);
    assert.doesNotMatch(update.trace, /artisan (?!up)|composer|npm|stop|fetch|merge|backup/);
    assert.deepEqual([shop.siteIsClosed(), shop.marked(), shop.botRuns()], [false, false, true], update.told);
    const [copy] = shop.copies();
    assert.equal(shop.copies().length, 1);
    assert.ok(update.stdout.includes(`\nОбновлено: ${shop.copy(copy).commit.slice(0, 7)} -> ${shop.commit().slice(0, 7)} new\nКопия до обновления: ${copy}\n`), update.stdout);
}

/** The one copy is of the state before the update, and the last words name it. */
function keptTheFirstCopy(shop, update, old) {
    assert.equal(shop.copies().length, 1);
    assert.deepEqual(shop.copy(shop.copies()[0]), { commit: old, database: 'before\n' });
    assert.ok(update.stdout.includes(`Обновлено: ${old.slice(0, 7)} -> ${shop.commit().slice(0, 7)} `), update.stdout);
    assert.ok(update.stdout.includes(`\nКопия до обновления: ${shop.copies()[0]}\n`), update.stdout);
}

const nextSecond = () => new Promise((resolve) => setTimeout(resolve, 1100)); // The folder of a copy is named by the second.

test('the server update tops up the reference data between the migrations and the caches', { skip }, (t) => {
    const shop = server(t);
    const update = shop.run();
    completed(shop, update);
    // The copy is on the disk before anything is touched.
    assert.ok(update.trace.indexOf(`sync -f ${shop.copies()[0]}`) !== -1 && update.trace.indexOf(`sync -f ${shop.copies()[0]}`) < update.trace.indexOf('artisan down'), update.trace);
    const headings = [...update.stdout.matchAll(/^== (\d+)\/(\d+) /gm)].map((match) => [Number(match[1]), Number(match[2])]);
    assert.deepEqual(headings, headings.map((_, index) => [index + 1, headings.length]), 'The steps are numbered without a gap.');

    const again = shop.run();
    assert.equal(again.status, 0, again.told);
    assert.match(again.stdout, /Уже свежая версия/);
    assert.doesNotMatch(again.trace, /artisan|composer|npm/);
});

for (const step of ['git -c maintenance.auto=false merge', ...steps.slice(0, -1)]) {
    test(`a server update stopped at «${step}» says so, and the next run finishes it`, { skip }, (t) => {
        const shop = server(t, { bot: true });
        const update = shop.run({ trouble: `fail|${step}` });
        assert.notEqual(update.status, 0);
        assert.match(update.stderr, /Обновление НЕ завершено\. Сайт в режиме обслуживания\./);
        assert.match(update.stderr, /Устраните причину и запустите обновление снова: {2}scripts\/update-server\.sh --restart/);
        assert.match(update.stderr, /Бот остановлен: его запустит законченное обновление/);
        assert.doesNotMatch(update.trace, /artisan up/);
        assert.deepEqual([shop.siteIsClosed(), shop.marked(), shop.botRuns()], [true, true, false]);

        const again = shop.run();
        completed(shop, again, true);
        assert.equal(readdirSync(shop.backups).length, 1, 'The copy from before the update is the one that is kept.');
        assert.match(shop.run({ restart: false }).stdout, /Уже свежая версия/);
    });
}

test('a server update whose top-up fails names the step', { skip }, (t) => {
    assert.ok(server(t).run({ trouble: 'fail|artisan catalog:top-up' }).stdout.trimEnd().endsWith('Справочные данные'));
});

for (const [step, stopped] of [['artisan down', true], ['systemctl stop', false]]) {
    test(`a server update stopped at «${step}» says that the site works on the old version`, { skip }, async (t) => {
        const shop = server(t, { bot: true });
        const update = shop.run({ trouble: `fail|${step}` });
        assert.notEqual(update.status, 0);
        assert.match(update.stderr, /Сайт работает на прежней версии/);
        assert.doesNotMatch(update.told, /режиме обслуживания/);
        assert.equal(/Бот остановлен\. Запуск: {2}sudo systemctl start fixture\.target/.test(update.stderr), stopped, update.stderr);
        assert.deepEqual([shop.version(), shop.siteIsClosed(), shop.botRuns()], ['old', false, !stopped]);
        await nextSecond();
        completed(shop, shop.run(), true);
    });
}

test('a site that cannot be opened again is told with the one command, and the next run knows that a person has given it', { skip }, (t) => {
    const shop = server(t, { bot: true });
    const update = shop.run({ trouble: 'fail|artisan up' });
    assert.notEqual(update.status, 0);
    assert.match(update.stderr, /Новая версия установлена, но сайт ещё в режиме обслуживания/);
    assert.match(update.stderr, /sudo -u nobody php artisan up/);
    assert.match(update.stderr, /sudo systemctl start fixture\.target/);
    assert.doesNotMatch(update.stderr, /НЕ завершено/);
    assert.equal(shop.siteIsClosed(), true);

    onlyFinished(shop, shop.run());

    shop.release('newer');
    shop.run({ trouble: 'fail|systemctl start' });
    assert.deepEqual([shop.siteIsClosed(), shop.botRuns()], [false, false]);
    shop.startBot();
    shop.run({ check: true });
    assert.equal(shop.marked(), true, 'A look changes nothing.');
    const fresh = shop.run({ restart: false });
    assert.match(fresh.stdout, /Уже свежая версия/, fresh.told);
    assert.equal(shop.marked(), false);
});

test('a bot that does not start after the update is told apart from an unfinished update', { skip }, (t) => {
    const update = server(t, { bot: true }).run({ trouble: 'fail|systemctl start' });
    assert.notEqual(update.status, 0);
    assert.match(update.stderr, /Новая версия установлена, сайт работает\.\n {2}Бот остановлен\. Запуск: {2}sudo systemctl start fixture\.target/);
});

for (const step of ['composer install', 'artisan migrate', 'npm run build', 'artisan up']) {
    test(`a server update killed at «${step}» is finished by the next run`, { skip }, (t) => {
        const shop = server(t, { bot: true });
        const update = shop.run({ trouble: `KILL|${step}` });
        assert.equal(update.signal, 'SIGKILL');
        // Killed inside composer: the packages lie in pieces.
        if (step === 'composer install') rmSync(join(shop.installed, 'vendor/autoload.php'));
        assert.equal(shop.marked(), true);
        assert.match(shop.run({ check: true }).stderr, /прошлое обновление не закончено/);
        (step === 'artisan up' ? onlyFinished : completed)(shop, shop.run(), true);
        assert.equal(shop.copies().length, 1);
    });
}

test('a server update killed while git was placing the files goes on, and nothing that lay there is lost', { skip }, (t) => {
    const shop = server(t);
    assert.equal(shop.run({ trouble: 'merging|git -c maintenance.auto=false merge' }).signal, 'SIGKILL');
    assert.equal(shop.version(), 'half\n');
    completed(shop, shop.run());
    assert.equal(shop.asides().length, 1);
    assert.equal(git(shop.installed, 'show', `${shop.asides()[0]}:version.txt`), 'half');
});

test('a server update interrupted from the keyboard says how the shop is left', { skip }, (t) => {
    const shop = server(t);
    const update = shop.run({ trouble: 'INT|artisan migrate' });
    assert.equal(update.status, 130, update.told);
    assert.match(update.stderr, /Сайт в режиме обслуживания/);
    completed(shop, shop.run());
});

test('a run that goes on and is interrupted before its first step says how the shop is left too', { skip }, (t) => {
    const shop = server(t);
    shop.run({ trouble: 'KILL|npm ci' });
    const update = shop.run({ trouble: 'INT|fetch' });
    assert.notEqual(update.status, 0);
    assert.match(update.stderr, /НЕ завершено\. Сайт в режиме обслуживания/);
    assert.ok(update.stderr.includes(shop.copies()[0]), update.stderr);
    completed(shop, shop.run());
});

test('a fix that arrives after a stopped update is taken with the next run', { skip }, (t) => {
    const shop = server(t);
    shop.run({ trouble: 'fail|artisan migrate' });
    shop.release('the fix');
    const again = shop.run();
    assert.equal(again.status, 0, again.told);
    assert.deepEqual([shop.version(), shop.siteIsClosed(), shop.marked()], ['the fix', false, false]);
});

test('a second server update does not join one that is still running', { skip }, async (t) => {
    const shop = server(t);
    const holder = spawn('flock', [shop.at(''), 'sh', '-c', 'echo held; read -r _'], { stdio: ['pipe', 'pipe', 'inherit'] });
    t.after(() => holder.stdin.destroy()); // A failed assertion must not leave it waiting.
    await once(holder.stdout, 'data');
    const update = shop.run();
    holder.stdin.end('\n');
    await once(holder, 'close');
    assert.notEqual(update.status, 0);
    assert.match(update.stderr, /обновление уже идёт/);
    assert.equal(shop.version(), 'old');
});

const gitDied = 'KILL|git -c maintenance.auto=false merge';

for (const dirty of [false, true]) {
    test(`whatever lock git left in a ${dirty ? 'half-changed' : 'clean'} folder, the next server update goes on`, { skip }, (t) => {
        for (const lock of ['index.lock', 'HEAD.lock', 'refs/heads/main.lock', 'ORIG_HEAD.lock', 'packed-refs.lock', 'refs/remotes/origin/main.lock']) {
            const shop = server(t);
            assert.equal(shop.run({ trouble: gitDied }).signal, 'SIGKILL');
            writeFileSync(join(shop.installed, '.git', lock), '');
            if (dirty) writeFileSync(join(shop.installed, 'version.txt'), 'half');
            completed(shop, shop.run());
            assert.equal(shop.copies().length, 1, lock);
            assert.equal(shop.asides().length, Number(dirty), 'Only what differs is put aside.');
        }
    });
}

for (const [what, cut] of [
    ['an index cut short', (at) => writeFileSync(at('index'), 'DIRC')],
    ['a merge that was not finished', (at) => { copyFileSync(at('refs/remotes/origin/main'), at('MERGE_HEAD')); writeFileSync(at('MERGE_MODE'), ''); }],
    ['a file of the project itself missing', (at) => rmSync(at('../artisan'))],
]) {
    test(`a server update goes on after ${what}`, { skip }, (t) => {
        const shop = server(t);
        shop.run({ trouble: gitDied });
        cut((name) => join(shop.installed, '.git', name));
        completed(shop, shop.run());
        assert.equal(existsSync(join(shop.installed, '.git/MERGE_HEAD')), false);
    });
}

test('a server update killed while git was fetching leaves no lock in the way', { skip }, (t) => {
    const shop = server(t);
    shop.run({ trouble: 'KILL|git -c gc.autoDetach=false' });
    writeFileSync(join(shop.installed, '.git/refs/remotes/origin/main.lock'), '');
    assert.equal(shop.siteIsClosed(), false);
    completed(shop, shop.run());
    // A lock that this script did not make is not its to remove.
    shop.release('newer');
    writeFileSync(join(shop.installed, '.git/refs/remotes/origin/main.lock'), '');
    const refused = shop.run();
    assert.match(refused.stderr, /не удалось получить версию с GitHub/);
    assert.equal(existsSync(join(shop.installed, '.git/refs/remotes/origin/main.lock')), true);
});

for (const action of ['fail', 'KILL']) {
    test(`after a bot that did not start (${action}) the next run only starts it: the site stays open, the copy is the first one`, { skip }, async (t) => {
        const shop = server(t, { bot: true });
        const old = shop.commit();
        shop.run({ trouble: `${action}|systemctl start` });
        await nextSecond();
        const again = shop.run();
        onlyFinished(shop, again);
        keptTheFirstCopy(shop, again, old);
    });
}

test('a site opened by hand after a stopped step: the steps are done, and no copy of the changed database is taken', { skip }, async (t) => {
    const shop = server(t, { bot: true });
    const old = shop.commit();
    shop.run({ trouble: 'fail|npm run build' });
    shop.openByHand();
    await nextSecond();
    const again = shop.run();
    completed(shop, again, true);
    assert.match(again.trace, /artisan down/);
    keptTheFirstCopy(shop, again, old);
});

test('a newer version taken by the next run does not change which copy is the one before the update', { skip }, async (t) => {
    const shop = server(t);
    const old = shop.commit();
    shop.run({ trouble: 'fail|artisan catalog:top-up' });
    shop.release('newer');
    await nextSecond();
    const again = shop.run();
    assert.equal(again.status, 0, again.told);
    assert.equal(shop.version(), 'newer');
    assert.doesNotMatch(again.trace, /artisan down/, 'A closed site is not closed again.');
    keptTheFirstCopy(shop, again, old);
});

test('a run that finds that nothing had changed takes the copy as the first run does', { skip }, async (t) => {
    const shop = server(t, { bot: true });
    const old = shop.commit();
    shop.run({ trouble: 'KILL|artisan down' });
    await nextSecond();
    const again = shop.run();
    completed(shop, again, true);
    assert.equal(shop.copies().length, 2);
    for (const copy of shop.copies()) assert.deepEqual(shop.copy(copy), { commit: old, database: 'before\n' });
    assert.ok(again.stdout.includes(`\nКопия до обновления: ${shop.copies()[1]}\n`), again.stdout);
});

for (const [what, spoil, said] of [
    ['is gone', (shop) => rmSync(shop.copies()[0], { recursive: true }), (copy) => `Копии состояния до этого обновления нет: папка ${copy} удалена или неполна.`],
    ['is not whole', (shop) => rmSync(join(shop.copies()[0], 'COMPLETE.txt')), (copy) => `Копии состояния до этого обновления нет: папка ${copy} удалена или неполна.`],
    ['is not known, the mark being empty', (shop) => shop.mark(() => ''), (copy, shop) => `Копия до обновления неизвестна: записи о ней нет. Копии лежат в ${shop.backups}`],
]) {
    test(`a copy that ${what} is said, and the update goes on even with vendor/ in pieces`, { skip }, (t) => {
        const shop = server(t);
        shop.run({ trouble: 'KILL|composer install' });
        const [copy] = shop.copies();
        spoil(shop);
        const left = shop.copies().length;
        rmSync(join(shop.installed, 'vendor/autoload.php'));
        const again = shop.run();
        assert.equal(again.status, 0, again.told);
        assert.ok(again.stdout.includes(`\n${said(copy, shop)}\n`), again.stdout);
        assert.doesNotMatch(again.told, /Копия до обновления:|не менялись/);
        assert.deepEqual([shop.siteIsClosed(), shop.marked(), shop.copies().length], [false, false, left]);
    });
}

test('a site opened while vendor/ lay in pieces is closed as soon as artisan starts again', { skip }, (t) => {
    const shop = server(t);
    shop.run({ trouble: 'KILL|composer install' });
    rmSync(join(shop.installed, 'vendor/autoload.php'));
    shop.openByHand();
    const stopped = shop.run({ trouble: 'fail|composer install' });
    assert.match(stopped.stderr, /Сайт открыт, но код уже новый, а остальные шаги пройдены не все\./);
    const again = shop.run();
    completed(shop, again);
    assert.ok(again.trace.lastIndexOf('artisan down') > again.trace.indexOf('composer install'), again.trace);
    assert.ok(again.trace.lastIndexOf('artisan down') < again.trace.indexOf('artisan migrate'), again.trace);
});

test('the mark is whole at every moment, and says «steps» only when the files are on the disk', { skip }, (t) => {
    const shop = server(t);
    assert.equal(shop.run({ trouble: 'KILL|sync -f shop'.replace('shop', shop.installed) }).signal, 'SIGKILL');
    let mark;
    shop.mark((text) => (mark = text));
    assert.match(mark, /^stage=code\nbefore=\w{40}\nto=\w{40}\nbackup=\S+\nbot=0\naside=\n$/);
    // Killed as the next mark is put in place: the one before it stands.
    assert.equal(shop.run({ trouble: 'KILL|mv -f' }).signal, 'SIGKILL');
    shop.mark((text) => (assert.equal(text, mark), text));
    completed(shop, shop.run());
});

test('files changed after the code was in place are a person\'s and are not put aside', { skip }, (t) => {
    const shop = server(t);
    shop.run({ trouble: 'fail|npm ci' });
    writeFileSync(join(shop.installed, 'version.txt'), 'edited');
    const update = shop.run();
    assert.notEqual(update.status, 0);
    assert.match(update.stderr, /есть локальные правки[^]*Прошлое обновление не закончено, сайт в режиме обслуживания\./);
    assert.equal(shop.version(), 'edited');
    assert.deepEqual(shop.asides(), []);
});

for (const signal of ['TERM', 'HUP']) {
    test(`a server update ended by ${signal} says how the shop is left`, { skip }, (t) => {
        const update = server(t).run({ trouble: `${signal}|artisan migrate` });
        assert.equal(update.status, 130, update.told);
        assert.match(update.stderr, /НЕ завершено\. Сайт в режиме обслуживания/);
    });
}

test('git tidies up in front of the script and not behind it, where it would hold the lock', { skip }, (t) => {
    const { trace } = server(t).run();
    assert.match(trace, /git -c gc\.autoDetach=false -c maintenance\.autoDetach=false fetch/);
});

test('a look at what would come does not write to git\'s index, which takes its lock', { skip }, (t) => {
    const shop = server(t);
    // The same file with another date: `git status` would note the date in the index.
    utimesSync(join(shop.installed, 'version.txt'), 1, 1);
    const index = readFileSync(join(shop.installed, '.git/index'));
    assert.equal(shop.run({ check: true }).status, 0);
    assert.deepEqual(readFileSync(join(shop.installed, '.git/index')), index);
});

test('who holds the lock is named, and a look at what would come says that an update is running now', { skip }, async (t) => {
    const shop = server(t);
    shop.run({ trouble: 'fail|npm ci' });
    const holder = spawn('flock', [shop.at(''), 'sh', '-c', 'echo held; read -r _'], { stdio: ['pipe', 'pipe', 'inherit'] });
    t.after(() => holder.stdin.destroy()); // A failed assertion must not leave it waiting.
    await once(holder.stdout, 'data');
    for (const check of [false, true]) {
        const update = shop.run({ check });
        assert.notEqual(update.status, 0);
        assert.match(update.stderr, /обновление уже идёт/);
        assert.match(update.stderr, new RegExp(`Работает процесс ${holder.pid}: flock .*echo held`));
        assert.doesNotMatch(update.told, /не закончено/);
    }
    holder.stdin.end('\n');
    await once(holder, 'close');
});

test('a server update that cannot begin says why in plain words and changes nothing', { skip }, (t) => {
    const shop = server(t);
    chmodSync(shop.at(''), 0o300);
    const closed = shop.run();
    chmodSync(shop.at(''), 0o755);
    assert.equal(closed.stderr, '\nОбновление остановлено: папки storage/framework нет, или она закрыта для вас.\n  Этот запуск ничего не изменил.\n');
    rmSync(shop.at(''), { recursive: true });
    assert.equal(shop.run().stderr, closed.stderr);

    const other = server(t);
    const now = Date.now();
    for (let second = 0; second < 20; second++) {
        const at = new Date(now + second * 1000);
        const name = [at.getFullYear(), at.getMonth() + 1, at.getDate()].map((part) => String(part).padStart(2, '0')).join('')
            + `-${[at.getHours(), at.getMinutes(), at.getSeconds()].map((part) => String(part).padStart(2, '0')).join('')}`;
        mkdirSync(join(other.backups, `${name}-${git(other.installed, 'rev-parse', '--short', 'HEAD')}`));
    }
    const twice = other.run();
    assert.equal(twice.stderr, '\nОбновление остановлено: в эту же секунду уже начата другая копия.\n  Запустите обновление ещё раз:  scripts/update-server.sh\n  Этот запуск ничего не изменил.\n');
    assert.deepEqual([other.version(), other.siteIsClosed(), other.marked()], ['old', false, false]);
});

/** An update to a version that changes, brings and takes away files, cut before git placed the first of them. */
function cutBeforeThePlacing(t) {
    const shop = server(t, { bare: true, bot: true });
    const write = (files) => Object.entries(files).forEach(([file, body]) => {
        mkdirSync(join(shop.upstream, file, '..'), { recursive: true });
        writeFileSync(join(shop.upstream, file), body);
    });
    write({ 'app/gone.php': 'gone\n', 'app/kind': 'a file\n', 'app/folder/inside.php': 'inside\n', 'hand.txt': 'as it was\n', 'shortened.txt': 'long enough\n', '.gitattributes': '* text=auto eol=lf\n' });
    shop.release('before the cut');
    assert.equal(shop.run().status, 0);
    rmSync(join(shop.upstream, 'app'), { recursive: true });
    write({ 'app/kind/now-a-folder.php': 'a folder\n', 'app/folder': 'now a file\n', 'app/brought.php': 'brought\n', '.gitignore': `${readFileSync(join(shop.installed, '.gitignore'), 'utf8')}/more/\n` });
    shop.release('new');
    for (const folder of shop.copies()) rmSync(folder, { recursive: true });
    assert.equal(shop.run({ trouble: gitDied }).signal, 'SIGKILL');
    return shop;
}

// What git does to the folder on the way to the new version: first it takes away, then it writes one file after another.
const placing = [
    (at) => rmSync(at('app/gone.php')),
    (at) => rmSync(at('app/kind')),
    (at) => rmSync(at('app/folder'), { recursive: true }),
    (at) => writeFileSync(at('app/brought.php'), 'brou'),
    (at) => writeFileSync(at('app/brought.php'), 'brought\n'),
    (at) => writeFileSync(at('app/folder'), 'now a'),
    (at) => writeFileSync(at('app/folder'), 'now a file\n'),
    (at) => { mkdirSync(at('app/kind')); writeFileSync(at('app/kind/now-a-folder.php'), ''); },
    (at) => writeFileSync(at('app/kind/now-a-folder.php'), 'a folder\n'),
    (at) => writeFileSync(at('version.txt'), 'n'),
    (at) => writeFileSync(at('version.txt'), 'new'),
];
for (const [what, spoil] of [['empty', (file) => writeFileSync(file, '')], ['absent', (file) => rmSync(file)]]) {
    test(`an update cut while .gitignore was ${what} is finished, and nothing that git does not track is touched`, { skip }, (t) => {
        for (let point = 0; point <= placing.length; point++) {
            const shop = cutBeforeThePlacing(t);
            const at = (file) => join(shop.installed, file);
            placing.slice(0, point).forEach((step) => step(at));
            spoil(at('.gitignore'));
            const update = shop.run();
            completed(shop, update, true);
            shop.untouched();
            assert.deepEqual(shop.asides(), [], `Git's own halves are not a person's: point ${point}\n${update.told}`);
            assert.equal(git(shop.installed, 'stash', 'list'), '');
            assert.equal(readFileSync(at('app/kind/now-a-folder.php'), 'utf8') + readFileSync(at('app/folder'), 'utf8'), 'a folder\nnow a file\n');
            assert.equal(existsSync(at('app/gone.php')), false);
        }
    });
}

test('a file edited by hand after a cut is named, kept byte for byte, and comes back with the command that is told', { skip }, (t) => {
    const shop = cutBeforeThePlacing(t);
    const at = (file) => join(shop.installed, file);
    writeFileSync(at('hand.txt'), 'mine\r\n');
    writeFileSync(at('version.txt'), 'mine too');
    // Git had nothing to write here, so the beginning of the file is not its half.
    writeFileSync(at('shortened.txt'), 'long');
    writeFileSync(at('app/brought.php'), 'not what the version brings');
    writeFileSync(at('notes of mine.txt'), 'git does not know me');
    writeFileSync(at('.gitignore'), '');
    // Cut once more after the files were put aside: the last run still names them.
    assert.notEqual(shop.run({ trouble: 'fail|npm ci' }).status, 0);
    const update = shop.run();
    completed(shop, update, true);
    shop.untouched();
    const [aside] = shop.asides();
    const command = `git -C ${shop.installed} checkout ${git(shop.installed, 'rev-parse', '--short', aside)} -- .`;
    assert.ok(update.stdout.includes(`отложены:\n  app/brought.php\n  hand.txt\n  shortened.txt\n  version.txt\n  Вернуть их:  ${command}\n`), update.stdout);
    assert.equal(readFileSync(at('hand.txt'), 'utf8'), 'as it was\n');
    assert.equal(readFileSync(at('notes of mine.txt'), 'utf8'), 'git does not know me');
    execFileSync('bash', ['-c', command], { env: environment, stdio: 'pipe' });
    assert.deepEqual(['hand.txt', 'version.txt', 'app/brought.php'].map((file) => readFileSync(at(file), 'utf8')), ['mine\r\n', 'mine too', 'not what the version brings']);
    assert.equal(readFileSync(at('app/folder'), 'utf8'), 'now a file\n', 'Nothing else comes back.');
});

test('a folder of somebody\'s in the place of a file stops the run that goes on, and is not deleted', { skip }, (t) => {
    const shop = cutBeforeThePlacing(t);
    const at = (file) => join(shop.installed, file);
    rmSync(at('app/kind'));
    mkdirSync(at('app/kind'));
    writeFileSync(at('app/kind/mine.txt'), 'mine');
    const update = shop.run();
    assert.equal(update.status, 1);
    assert.match(update.stderr, /на месте файлов проекта лежит то, чего git не знает: app\/kind\n/);
    assert.equal(readFileSync(at('app/kind/mine.txt'), 'utf8'), 'mine');
    rmSync(at('app/kind'), { recursive: true });
    completed(shop, shop.run(), true);
});

test('files that cannot be put aside stay where they are, and the update says so and stops', { skip }, (t) => {
    const shop = cutBeforeThePlacing(t);
    writeFileSync(join(shop.installed, 'hand.txt'), 'mine');
    const update = shop.run({ trouble: 'fail|git update-ref' });
    assert.equal(update.status, 1);
    assert.match(update.stderr, /не удалось отложить файлы с правками, они остались на месте\.\n {2}'hand\.txt'\n.*scripts\/update-server\.sh --restart/);
    assert.equal(readFileSync(join(shop.installed, 'hand.txt'), 'utf8'), 'mine');
    assert.equal(shop.siteIsClosed(), true);
    completed(shop, shop.run(), true);
});

test('an ignored file that lies where the new version brings one is put aside, and a strange folder there stops the update before it begins', { skip }, (t) => {
    const shop = server(t, { bare: true });
    writeFileSync(join(shop.upstream, 'public-note'), 'of the version');
    writeFileSync(join(shop.installed, '.git/info/exclude'), 'public-note*\nplace\n');
    writeFileSync(join(shop.installed, 'public-note'), 'mine');
    shop.release('new ');
    const update = shop.run();
    assert.equal(update.status, 0, update.told);
    assert.equal(git(shop.installed, 'show', `${shop.asides()[0]}:public-note`), 'mine');
    assert.match(update.stdout, /отложены:\n {2}public-note\n/);

    mkdirSync(join(shop.installed, 'place'));
    writeFileSync(join(shop.installed, 'place/photo.jpg'), 'mine');
    writeFileSync(join(shop.upstream, 'place'), 'a file of the version');
    shop.release('newer');
    const refused = shop.run();
    assert.match(refused.stderr, /на месте файлов проекта лежит то, чего git не знает: place\n/);
    assert.deepEqual([shop.siteIsClosed(), shop.marked(), readFileSync(join(shop.installed, 'place/photo.jpg'), 'utf8')], [false, false, 'mine']);
});

test('a mark whose stage is not known means that git may have been cut', { skip }, (t) => {
    const shop = server(t);
    shop.run({ trouble: gitDied });
    shop.mark((text) => text.replace('stage=code', 'stage=rolling'));
    writeFileSync(join(shop.installed, 'version.txt'), 'ne');
    completed(shop, shop.run());
});

test('a newer version fetched by hand after a cut does not make a person\'s edits of git\'s own files', { skip }, (t) => {
    const shop = server(t);
    shop.run({ trouble: gitDied });
    writeFileSync(join(shop.installed, 'version.txt'), 'new');
    shop.release('later');
    git(shop.installed, 'fetch', 'origin', 'main');
    const update = shop.run();
    assert.equal(update.status, 0, update.told);
    assert.equal(shop.version(), 'later');
    assert.deepEqual(shop.asides(), []);
});

test('a mark that a power cut has emptied does not remember the bot: the option decides', { skip }, (t) => {
    for (const restart of [true, false]) {
        const shop = server(t, { bot: true });
        shop.run({ trouble: 'KILL|npm ci' });
        shop.mark(() => '');
        assert.equal(shop.run({ restart }).status, 0);
        assert.equal(shop.botRuns(), restart);
    }
});

test('the locks of another checkout of the repository are left alone', { skip }, (t) => {
    const shop = server(t);
    git(shop.installed, 'worktree', 'add', '--detach', join(shop.backups, '../other'));
    shop.run({ trouble: gitDied });
    const [theirs, ours] = ['.git/worktrees/other/index.lock', '.git/index.lock'].map((file) => join(shop.installed, file));
    for (const lock of [theirs, ours]) writeFileSync(lock, '');
    completed(shop, shop.run());
    assert.deepEqual([existsSync(theirs), existsSync(ours)], [true, false]);
});

const noMark = (shop) => rmSync(shop.at('update-unfinished'));

for (const [what, lose] of [['', () => {}], [', vendor/ in pieces', (shop) => rmSync(join(shop.installed, 'vendor/autoload.php'))]]) {
    test(`a shop left closed without a mark${what} is not called fresh: every step is done again`, { skip }, (t) => {
        const shop = server(t, { bot: true });
        shop.run({ trouble: 'KILL|composer install' });
        noMark(shop);
        lose(shop);
        const look = shop.run({ check: true });
        assert.equal(look.status, 1);
        assert.match(look.stderr, /сайт закрыт, а записи о начатом обновлении нет/);
        const update = shop.run();
        assert.equal(update.status, 0, update.told);
        for (const step of steps) assert.ok(update.trace.includes(step), step);
        assert.match(update.stdout, /Сайт закрыт, а записи о начатом обновлении нет\. Похоже, оно было прервано/);
        assert.ok(update.stdout.includes(`Обновлено до: ${shop.commit().slice(0, 7)} new\nКопия до обновления неизвестна: записи о ней нет. Копии лежат в ${shop.backups}\n`), update.stdout);
        assert.deepEqual([shop.siteIsClosed(), shop.marked(), shop.botRuns(), shop.copies().length], [false, false, true, 1]);
    });
}

test('without --restart a shop left closed without a mark is opened, and the stopped bot is named', { skip }, (t) => {
    const shop = server(t, { bot: true });
    shop.run({ trouble: 'KILL|npm ci' });
    noMark(shop);
    const update = shop.run({ restart: false });
    assert.equal(update.status, 0, update.told);
    assert.match(update.stdout, /Бот не запущен\. Запуск: {2}sudo systemctl start fixture\.target\n$/);
    assert.deepEqual([shop.siteIsClosed(), shop.botRuns()], [false, false]);
    assert.match(shop.run({ restart: false }).stdout, /Уже свежая версия: \w+ new\. Сайт открыт, бот не запущен\. Запуск: {2}sudo systemctl start fixture\.target\n$/);
    shop.startBot();
    assert.match(shop.run().stdout, /Уже свежая версия: \w+ new\. Сайт открыт, бот работает\.\n$/);
});

test('a closed site with a newer version waiting is copied as it is, updated and opened, and the bot started', { skip }, (t) => {
    const shop = server(t, { bot: true });
    shop.run({ trouble: 'KILL|git -c maintenance' });
    noMark(shop);
    for (const folder of shop.copies()) rmSync(folder, { recursive: true });
    const old = shop.commit();
    const update = shop.run();
    completed(shop, update, true);
    keptTheFirstCopy(shop, update, old);
    assert.match(update.stdout, /Сайт уже закрыт, а записи о начатом обновлении нет/);
});

test('a changed folder without a mark is refused, and the closed site is said', { skip }, (t) => {
    const shop = server(t);
    shop.run({ trouble: gitDied });
    noMark(shop);
    writeFileSync(join(shop.installed, 'version.txt'), 'ne');
    assert.match(shop.run().stderr, /есть локальные правки\.\n {3}M version\.txt\n {2}Сайт в режиме обслуживания\.\n$/);
    assert.equal(shop.version(), 'ne');
});

// The update that brings this script is run with it from outside: the folder still has the script before the mark, and a
// .gitignore that does not know the mark.
for (const cut of ['', 'KILL|mv -f', 'KILL|artisan down', gitDied, 'merging|git -c maintenance.auto=false merge', 'KILL|composer install', 'fail|npm ci', 'KILL|artisan up']) {
    test(`the new script, run from outside the project, updates a shop that has the old one${cut && `, cut at «${cut}»`}`, { skip }, async (t) => {
        const shop = server(t, { bot: true });
        const before = () => {
            writeFileSync(join(shop.installed, 'scripts/update-server.sh'), 'echo the old script; exit 7\n');
            writeFileSync(shop.at('.gitignore'), 'down\n');
            git(shop.installed, 'rm', '-q', '--cached', 'vendor', '-r', '--ignore-unmatch');
        };
        before();
        git(shop.installed, 'add', '.');
        git(shop.installed, '-c', 'user.name=t', '-c', 'user.email=fixture@example.invalid', 'commit', '-m', 'the main line');
        git(shop.installed, 'push', '--force', 'origin', 'main');
        git(shop.upstream, 'fetch', 'origin');
        git(shop.upstream, 'reset', '--hard', 'origin/main');
        for (const file of ['scripts/update-server.sh', 'storage/framework/.gitignore']) copyFileSync(join(project, file), join(shop.upstream, file));
        shop.release('new');

        // The three lines of the README.
        git(shop.installed, 'fetch', 'origin', 'main');
        const outside = join(shop.backups, '../update of the server.sh');
        writeFileSync(outside, `${git(shop.installed, 'show', 'origin/main:scripts/update-server.sh')}\n`);
        const old = shop.commit();
        let update = shop.run({ outside, trouble: cut });
        if (cut) {
            assert.notEqual(update.status, 0);
            const command = `NINGREDY_ROOT=${shop.installed} bash ${outside.replaceAll(' ', '\\ ')}`;
            if (cut.startsWith('fail')) assert.ok(update.stderr.includes(`запустите обновление снова:  ${command} --restart\n`), update.stderr);
            if (shop.marked()) assert.ok(shop.run({ outside, check: true }).stderr.includes(command));
            await nextSecond();
            update = shop.run({ outside });
        }
        (cut.endsWith('artisan up') ? onlyFinished : completed)(shop, update, true);
        assert.deepEqual(shop.copy(shop.copies()[0]), { commit: old, database: 'before\n' });
        assert.equal(git(shop.installed, 'status', '--porcelain'), '');
        assert.match(shop.run().stdout, /Уже свежая версия/);
    });
}

test('a copy of the script that is not told where the project is asks for it', { skip }, (t) => {
    const shop = server(t);
    const copy = join(shop.backups, 'copy.sh');
    copyFileSync(join(project, 'scripts/update-server.sh'), copy);
    const update = spawnSync('bash', [copy], { env: environment, encoding: 'utf8' });
    assert.equal(update.status, 1);
    assert.match(update.stderr, /^\nОбновление остановлено: проекта нет в папке .*\n {2}Укажите его папку: {2}NINGREDY_ROOT=<папка проекта> bash .*copy\.sh\n$/);
});

test('another git at work in the folder stops the update with plain words, and starting again finishes it', { skip }, (t) => {
    const shop = server(t, { bot: true });
    const update = shop.run({ trouble: 'locked|git -c maintenance.auto=false merge' });
    assert.equal(update.status, 1, update.told);
    assert.match(update.stderr, /Код не заменён: в эту минуту с папкой проекта работала другая программа git\. Новый запуск закончит обновление\./);
    assert.doesNotMatch(update.stderr, /fatal|index\.lock|Another git/);
    assert.match(update.stderr, /НЕ завершено\. Сайт в режиме обслуживания/);
    completed(shop, shop.run(), true);
});
