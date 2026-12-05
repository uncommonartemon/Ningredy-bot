import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { chmodSync, existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

// The copy of the shop's files the Linux server takes before an update. Real folders and real
// file modes in a temporary place; no project, bot or network is touched.
const script = fileURLToPath(new URL('../../scripts/backup-storage.sh', import.meta.url));
const skip = process.platform === 'win32' ? 'the server update runs on Linux: bash, tar and POSIX file modes' : false;
// Nothing is closed to root, so a test about a file that cannot be read has no meaning for it.
const root = typeof process.getuid === 'function' && process.getuid() === 0;

function fixture(t, files) {
    const work = mkdtempSync(join(tmpdir(), 'ningredy-backup-'));
    const project = join(work, 'project');
    const backup = join(work, 'backup');
    mkdirSync(project);
    mkdirSync(backup);
    const closed = [];
    for (const [file, text] of Object.entries(files)) {
        mkdirSync(join(project, file, '..'), { recursive: true });
        writeFileSync(join(project, file), text);
    }
    t.after(() => {
        closed.forEach((path) => chmodSync(path, 0o700));
        rmSync(work, { recursive: true, force: true });
    });

    return {
        project, backup,
        close(path) { chmodSync(join(project, path), 0o000); closed.push(join(project, path)); },
        run: () => spawnSync('bash', [script, project, backup], { encoding: 'utf8' }),
    };
}

test('the backup holds the photos and the private files, and leaves the browser profiles out even when they are closed', { skip }, (t) => {
    const copy = fixture(t, {
        'storage/app/public/products/7/front.jpg': 'photo',
        'storage/app/private/invoice.txt': 'private',
        'storage/app/browser-profiles/shop.example/Default/Cookies': 'cookies',
        'storage/app/browser-profiles/shop.example/Local State': 'state',
    });
    // As Chromium leaves them: nobody but the user it ran as may look inside.
    copy.close('storage/app/browser-profiles/shop.example/Default');
    const result = copy.run();
    assert.equal(result.status, 0, result.stderr);
    assert.equal(readFileSync(join(copy.backup, 'storage-app/public/products/7/front.jpg'), 'utf8'), 'photo');
    assert.equal(readFileSync(join(copy.backup, 'storage-app/private/invoice.txt'), 'utf8'), 'private');
    assert.equal(existsSync(join(copy.backup, 'storage-app/browser-profiles')), false);
});

test('a folder named like the profiles deeper among the photos is the shop\'s own and is copied', { skip }, (t) => {
    const copy = fixture(t, { 'storage/app/public/browser-profiles/note.txt': 'kept' });
    assert.equal(copy.run().status, 0);
    assert.equal(readFileSync(join(copy.backup, 'storage-app/public/browser-profiles/note.txt'), 'utf8'), 'kept');
});

test('a photo that cannot be read stops the backup with an error', { skip: skip || (root ? 'nothing is closed to root' : false) }, (t) => {
    const copy = fixture(t, { 'storage/app/public/products/7/front.jpg': 'photo', 'storage/app/public/products/8/front.jpg': 'photo' });
    copy.close('storage/app/public/products/8');
    const result = copy.run();
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /products\/8/);
});

test('a project that stores no files yet is not an error', { skip }, (t) => {
    const copy = fixture(t, { 'artisan': '<?php' });
    assert.equal(copy.run().status, 0);
    assert.equal(existsSync(join(copy.backup, 'storage-app')), false);
});
