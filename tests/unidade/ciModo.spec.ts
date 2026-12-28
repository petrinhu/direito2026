import { spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';

/** .github/ci_modo.py: the final job of the cloud CI fails in doubt, and so does the CVE choice. */
const RAIZ = resolve(dirname(fileURLToPath(import.meta.url)), '../..');

function rodar(
  comando: string,
  env: Record<string, string>,
  cwd = RAIZ
): { rc: number | null; saida: string } {
  const pasta = mkdtempSync(join(tmpdir(), 'ci-modo-'));
  try {
    const saida = join(pasta, 'saida');
    const r = spawnSync('python3', ['-I', join(RAIZ, '.github/ci_modo.py'), comando], {
      cwd,
      env: { PATH: process.env.PATH, GITHUB_OUTPUT: saida, ...env },
      encoding: 'utf-8'
    });
    return { rc: r.status, saida: comando === 'decidir' ? readFileSync(saida, 'utf-8') : r.stdout };
  } finally {
    rmSync(pasta, { recursive: true, force: true });
  }
}

const needs = (cve: string, fins: Record<string, string>): Record<string, string> => ({
  NEEDS: JSON.stringify({
    modo: { result: fins.modo ?? 'success', outputs: cve ? { cve } : {} },
    protecao: { result: fins.protecao ?? 'success', outputs: {} },
    cve: { result: fins.cve ?? 'success', outputs: {} }
  })
});

describe('conferir (job final)', () => {
  it.each([
    ['everything passed', 'true', {}, 0],
    ['the CVE check was not called for', 'false', { cve: 'skipped' }, 0],
    ['the CVE check was called for and skipped', 'true', { cve: 'skipped' }, 1],
    ['the CVE check failed', 'true', { cve: 'failure' }, 1],
    ['the protection failed', 'false', { protecao: 'failure', cve: 'skipped' }, 1],
    ['the protection was cancelled', 'true', { protecao: 'cancelled' }, 1],
    ['no decision was written', '', { cve: 'skipped' }, 1]
  ] as const)('%s', (_caso, cve, fins, rc) => {
    expect(rodar('conferir', needs(cve, fins)).rc).toBe(rc);
  });
});

describe('decidir (CVE check)', () => {
  it.each([
    ['daily run', { GITHUB_EVENT_NAME: 'schedule' }, 'true'],
    ['tag', { GITHUB_EVENT_NAME: 'push', GITHUB_REF: 'refs/tags/v1', BASE: 'HEAD' }, 'true'],
    ['unknown base', { GITHUB_EVENT_NAME: 'pull_request', BASE: 'f'.repeat(40) }, 'true'],
    ['nothing changed', { GITHUB_EVENT_NAME: 'pull_request', BASE: 'HEAD' }, 'false']
  ])('%s', (_caso, env, cve) => {
    expect(rodar('decidir', env).saida).toBe(`cve=${cve}\n`);
  });
});

describe('decidir (CVE check on main: since the last green push, and after a red daily run)', () => {
  it.each([
    ['text after a red push', 'verde', 'push', 'success', 'true'],
    ['text after a green push', 'ruim', 'push', 'success', 'false'],
    ['text after a red daily run', 'ruim', 'push', 'failure', 'true'],
    ['only the pull request was green', 'ruim', 'pull_request', 'success', 'true'],
    ['the API answers nothing useful', '', '', '', 'true']
  ])('%s', (_caso, provado, event, diaria, cve) => {
    const repo = mkdtempSync(join(tmpdir(), 'ci-modo-repo-'));
    try {
      const git = (...args: string[]): string => {
        const quem = [
          '-c',
          'user.name=t',
          '-c',
          'user.email=t@t',
          '-c',
          'core.hooksPath=/dev/null'
        ];
        const r = spawnSync('git', [...quem, ...args], { cwd: repo, encoding: 'utf-8' });
        expect(r.status, r.stderr).toBe(0);
        return r.stdout.trim();
      };
      const commit = (nome: string): string => {
        writeFileSync(join(repo, nome), nome);
        git('add', '-A');
        git('commit', '-qm', nome);
        return git('rev-parse', 'HEAD');
      };
      git('init', '-q');
      const commits: Record<string, string> = {
        verde: commit('a.md'),
        ruim: commit('package-lock.json')
      };
      commit('README.md');
      // Fake `gh`, first in the PATH: the last daily run, or the list of green runs.
      const verdes = provado ? JSON.stringify([{ headSha: commits[provado], event }]) : 'error';
      const agenda = JSON.stringify([{ conclusion: diaria }]);
      const gh = `#!/bin/sh\ncase "$*" in *schedule*) echo '${agenda}' ;; *) echo '${verdes}' ;; esac\n`;
      writeFileSync(join(repo, 'gh'), gh, { mode: 0o755 });
      const env = { GITHUB_EVENT_NAME: 'push', PATH: `${repo}:${process.env.PATH}` };
      expect(rodar('decidir', env, repo).saida).toBe(`cve=${cve}\n`);
    } finally {
      rmSync(repo, { recursive: true, force: true });
    }
  });
});
