import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdirSync, mkdtempSync, writeFileSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { fileURLToPath } from 'node:url';
import { join } from 'node:path';

const root = fileURLToPath(new URL('../../', import.meta.url));
const script = join(root, 'dev-start.sh');
const prodScript = join(root, 'prod-start.sh');
const fakeSearchCompose = join(root, 'docker-compose.prod.yml');
const missingEnvFile = join(root, 'tests', 'nonexistent-env-file');

function withDefaultSearchEnv(environment = {}) {
    return {
        DEV_START_ENV_FILE: missingEnvFile,
        SEARCH_COMPOSE_FILE_DEV: fakeSearchCompose,
        SEARCH_COMPOSE_FILE_PROD: fakeSearchCompose,
        ...environment,
    };
}

function preview(args = [], environment = {}, entry = script) {
    return spawnSync('bash', [entry, ...args, '--dry-run'], {
        cwd: root,
        encoding: 'utf8',
        env: { PATH: '/usr/bin:/bin', ...withDefaultSearchEnv(environment) },
    });
}

function withFakeDocker(body, exitCode = 0, appRunning = true) {
    const directory = mkdtempSync(join(root, 'tests', 'start-fixture-'));
    const log = join(directory, 'calls');
    try {
        // Records arguments and the inherited APP_ENV; `compose ps` reports the running services.
        const running = appRunning ? 'printf "app\\n"' : 'true';
        writeFileSync(join(directory, 'docker'), `#!/bin/bash\nprintf "%s|%s\\n" "$APP_ENV" "$*" >> "$START_SCRIPT_LOG"\n[[ " $* " == *" ps "* ]] && ${running}\nexit ${exitCode}\n`, { mode: 0o755 });
        return body(directory, log);
    } finally {
        rmSync(directory, { recursive: true, force: true });
    }
}

// The script probes `docker info` to detect rootless; tests care only about compose operations.
function composeCalls(log) {
    return readFileSync(log, 'utf8').trim().split('\n').filter(line => line.includes('|compose '));
}

test('dev-start fails with clear Polish prompt when SEARCH_COMPOSE_FILE_DEV is not set', () => {
    const result = spawnSync('bash', [script, '--dry-run'], {
        cwd: root,
        encoding: 'utf8',
        env: { PATH: '/usr/bin:/bin', DEV_START_ENV_FILE: missingEnvFile },
    });
    assert.equal(result.status, 1);
    assert.match(result.stderr, /SEARCH_COMPOSE_FILE_DEV/);
    assert.doesNotMatch(result.stdout, /docker compose/);
});

test('dev and prod select separate search compose paths from SEARCH_COMPOSE_FILE_DEV and SEARCH_COMPOSE_FILE_PROD', () => {
    const devPath = join(root, 'docker-compose.yml');
    const prodPath = join(root, 'docker-compose.prod.yml');

    const devResult = preview(['dev'], { SEARCH_COMPOSE_FILE_DEV: devPath, SEARCH_COMPOSE_FILE_PROD: prodPath });
    assert.equal(devResult.status, 0, devResult.stderr);
    assert.match(devResult.stdout, /Wyszukiwarka \(SEARCH_COMPOSE_FILE_DEV\):/);
    assert.ok(devResult.stdout.includes(`docker compose -f ${devPath} up -d`));

    const prodResult = preview([], { SEARCH_COMPOSE_FILE_DEV: devPath, SEARCH_COMPOSE_FILE_PROD: prodPath }, prodScript);
    assert.equal(prodResult.status, 0, prodResult.stderr);
    assert.match(prodResult.stdout, /Wyszukiwarka \(SEARCH_COMPOSE_FILE_PROD\):/);
    assert.ok(prodResult.stdout.includes(`docker compose -f ${prodPath} up -d`));
});

test('dev-start defaults to dev, starts search and application stack and never uses sudo', () => {
    const result = preview([], { APP_ENV: 'prod' });
    assert.equal(result.status, 0, result.stderr);
    assert.match(result.stdout, /Tryb: dev/);
    assert.match(result.stdout, /docker compose -f .* up -d/);
    assert.match(result.stdout, /docker compose -f docker-compose.yml up -d app/);
    assert.doesNotMatch(result.stdout, /sudo|mailpit|docker-compose\.dev\.yml|--profile|--force-recreate| down | rm /);
});

test('prod-start always selects prod with the production override', () => {
    for (const environment of [{}, { APP_ENV: 'dev' }, { APP_ENV: 'staging' }]) {
        const result = preview([], environment, prodScript);
        assert.equal(result.status, 0, result.stderr);
        assert.match(result.stdout, /Tryb: prod/);
        assert.match(result.stdout, /-f docker-compose.yml -f docker-compose.prod.yml up -d app/);
        assert.doesNotMatch(result.stdout, /mailpit|--profile/);
    }
});

test('explicit mode overrides the calling shell and invalid arguments cannot invoke Docker', () => {
    assert.match(preview(['prod'], { APP_ENV: 'dev' }).stdout, /Tryb: prod/);
    assert.match(preview(['dev'], { APP_ENV: 'prod' }).stdout, /Tryb: dev/);
    for (const args of [['deev'], ['dev', 'prod'], ['--unknown']]) {
        const result = preview(args);
        assert.equal(result.status, 2);
        assert.doesNotMatch(result.stdout, /sudo/);
    }
});

test('selected mode is exported to Compose even when the shell says otherwise', () => {
    withFakeDocker((directory, log) => {
        const result = spawnSync('bash', [script, 'dev'], {
            cwd: root,
            encoding: 'utf8',
            env: { PATH: directory + ':/usr/bin:/bin', START_SCRIPT_LOG: log, APP_ENV: 'prod', DEV_START_APP_WAIT: '0', ...withDefaultSearchEnv() },
        });
        assert.equal(result.status, 0, result.stderr);
        const calls = composeCalls(log);
        assert.ok(calls.every(line => line.startsWith('dev|compose ')));
    });
});

test('startup failure stops the script before touching nginx', () => {
    withFakeDocker((directory, log) => {
        const result = spawnSync('bash', [script, 'dev'], {
            cwd: root,
            encoding: 'utf8',
            env: { PATH: directory + ':/usr/bin:/bin', START_SCRIPT_LOG: log, DEV_START_APP_WAIT: '0', ...withDefaultSearchEnv() },
        });
        assert.equal(result.status, 17);
        const calls = composeCalls(log);
        assert.equal(calls.length, 1);
        assert.doesNotMatch(calls[0], /nginx/);
    }, 17);
});

test('successful production start brings up search, app, preserves nginx and reloads it', () => {
    withFakeDocker((directory, log) => {
        const result = spawnSync('bash', [prodScript], {
            cwd: root,
            encoding: 'utf8',
            env: { PATH: directory + ':/usr/bin:/bin', START_SCRIPT_LOG: log, DEV_START_APP_WAIT: '0', ...withDefaultSearchEnv() },
        });
        assert.equal(result.status, 0, result.stderr);
        const calls = composeCalls(log);
        assert.equal(calls.length, 6);
        assert.match(calls[0], /^prod\|compose -f .* up -d$/);
        assert.match(calls[1], /^prod\|.*-f docker-compose.prod.yml up -d app$/);
        assert.match(calls[2], /ps --status running --services$/);
        assert.match(calls[3], /up -d --no-deps --no-recreate nginx$/);
        assert.match(calls[4], /exec -T nginx nginx -s reload$/);
        assert.match(calls[5], /port nginx 80$/);
        assert.doesNotMatch(result.stdout, /Mailpit/);
    });
});

test('an app that exits after start stops the script before nginx with a clear hint', () => {
    withFakeDocker((directory, log) => {
        const result = spawnSync('bash', [script, 'dev'], {
            cwd: root,
            encoding: 'utf8',
            env: { PATH: directory + ':/usr/bin:/bin', START_SCRIPT_LOG: log, DEV_START_APP_WAIT: '0', ...withDefaultSearchEnv() },
        });
        assert.equal(result.status, 1);
        assert.match(result.stderr, /Kontener app nie działa/);
        const calls = composeCalls(log);
        assert.equal(calls.length, 3);
        assert.doesNotMatch(calls.join('\n'), /nginx/);
    }, 0, false);
});

test('prod-start cannot be switched to dev and forwards only known options', () => {
    for (const args of [['dev'], ['--unknown']]) {
        const result = spawnSync('bash', [prodScript, ...args, '--dry-run'], { cwd: root, encoding: 'utf8', env: { PATH: '/usr/bin:/bin' } });
        assert.equal(result.status, 2);
        assert.doesNotMatch(result.stdout, /sudo/);
    }
    assert.match(spawnSync('bash', [prodScript, '--help'], { cwd: root, encoding: 'utf8', env: { PATH: '/usr/bin:/bin' } }).stdout, /prod-start\.sh/);
});

test('dev-start accepts COMPOSE_FILE_PATH directory with trailing slash from .env', () => {
    const tmp = mkdtempSync(join(tmpdir(), 'virral-compose-path-'));
    try {
        const searchDir = join(tmp, 'szukaj');
        mkdirSync(searchDir);
        const searchFile = join(searchDir, 'docker-compose.yml');
        writeFileSync(searchFile, 'services: {}\n');
        const envFile = join(tmp, '.env');
        writeFileSync(envFile, `COMPOSE_FILE_PATH='${searchDir}/'\n`);

        const result = spawnSync('bash', [script, '--dry-run'], {
            cwd: root,
            encoding: 'utf8',
            env: { PATH: '/usr/bin:/bin', DEV_START_ENV_FILE: envFile },
        });
        assert.equal(result.status, 0, result.stderr);
        assert.match(result.stdout, new RegExp(`docker compose -f ${searchFile.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')} up -d`));
    } finally {
        rmSync(tmp, { recursive: true, force: true });
    }
});
