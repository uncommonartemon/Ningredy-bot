import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync, spawn, spawnSync } from 'node:child_process';
import { once } from 'node:events';
import { chmodSync, copyFileSync, existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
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

function server(t, { bot = false } = {}) {
    const work = mkdtempSync(join(tmpdir(), 'ningredy-update-'));
    t.after(() => rmSync(work, { recursive: true, force: true }));
    const [installed, remote, upstream, tools, backups] = ['shop', 'remote.git', 'upstream', 'tools', 'backups'].map((name) => join(work, name));
    const at = (name) => join(installed, 'storage/framework', name);
    for (const folder of [join(installed, 'scripts'), join(installed, 'vendor'), at(''), tools, backups]) mkdirSync(folder, { recursive: true });
    for (const file of ['scripts/update-server.sh', 'scripts/backup-storage.sh', 'storage/framework/.gitignore']) copyFileSync(join(project, file), join(installed, file));
    for (const file of ['artisan', 'composer.lock', 'package-lock.json', '.env', 'vendor/autoload.php']) writeFileSync(join(installed, file), '');
    writeFileSync(join(installed, '.gitignore'), '.env\nvendor/\n');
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
    [[ $action != merging ]] || { echo half > version.txt; echo new > arrived.txt; touch .git/index.lock; action=KILL; }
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
    for (const tool of ['composer', 'npm']) stub(tool, 'exit 0');
    stub('php', 'case "$*" in *"artisan down"*) touch storage/framework/down ;; *"artisan up") rm -f storage/framework/down ;; esac');

    return {
        installed, backups, release, at,
        startBot: () => writeFileSync(active, ''),
        botRuns: () => existsSync(active),
        siteIsClosed: () => existsSync(at('down')),
        marked: () => existsSync(at('update-unfinished')),
        version: () => readFileSync(join(installed, 'version.txt'), 'utf8'),
        run({ trouble: asked = '', restart = bot, check = false } = {}) {
            writeFileSync(trouble, `${asked}\n`);
            writeFileSync(trace, '');
            const result = spawnSync('bash', [join(installed, 'scripts/update-server.sh'), ...(restart ? ['--restart'] : []), ...(check ? ['--check'] : [])], {
                env: { ...environment, PATH: `${tools}:${process.env.PATH}`, NINGREDY_BACKUP_DIR: backups, NINGREDY_APP_USER: 'nobody', NINGREDY_TARGET: 'fixture.target' },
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

test('the server update tops up the reference data between the migrations and the caches', { skip }, (t) => {
    const shop = server(t);
    const update = shop.run();
    completed(shop, update);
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
        await new Promise((resolve) => setTimeout(resolve, 1100)); // The folder of a copy is named by the second.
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

    completed(shop, shop.run(), true);

    shop.release('newer');
    shop.run({ trouble: 'fail|systemctl start' });
    assert.deepEqual([shop.siteIsClosed(), shop.botRuns()], [false, false]);
    shop.startBot();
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
        completed(shop, shop.run(), true);
    });
}

test('a server update killed while git was placing the files goes on, and nothing that lay there is lost', { skip }, (t) => {
    const shop = server(t);
    assert.equal(shop.run({ trouble: 'merging|git -c maintenance.auto=false merge' }).signal, 'SIGKILL');
    assert.equal(shop.version(), 'half\n');
    completed(shop, shop.run());
    assert.equal(git(shop.installed, 'stash', 'list').split('\n').length, 1);
    assert.equal(git(shop.installed, 'show', 'stash@{0}:version.txt'), 'half');
});

test('a server update interrupted from the keyboard says how the shop is left', { skip }, (t) => {
    const shop = server(t);
    const update = shop.run({ trouble: 'INT|artisan migrate' });
    assert.equal(update.status, 130, update.told);
    assert.match(update.stderr, /Сайт в режиме обслуживания/);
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
    await once(holder.stdout, 'data');
    const update = shop.run();
    holder.stdin.end('\n');
    await once(holder, 'close');
    assert.notEqual(update.status, 0);
    assert.match(update.stderr, /обновление уже идёт/);
    assert.equal(shop.version(), 'old');
});
