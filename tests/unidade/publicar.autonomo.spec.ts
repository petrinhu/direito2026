import { spawnSync } from 'node:child_process';
import {
  chmodSync,
  existsSync,
  mkdirSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  copyFileSync,
  rmSync,
  writeFileSync
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

/**
 * Invólucro fail-closed do publicar (scripts/publicar-autonomo.sh). Cada teste roda o
 * script numa fixture descartável: um repositório com remote "github" apontando para um
 * repositório nu local. O PESADO é falso (PUBLICAR_PESADO) e só registra os argumentos.
 * A configuração vem de um publicar-autonomo.conf temporário (XDG_CONFIG_HOME apontado para
 * a fixture), e nunca do arquivo real. Nenhum teste abre conteúdo restrito, Júri nem o registro
 * real do modo autônomo.
 */
const SCRIPT_ORIGEM = resolve(__dirname, '../../scripts/publicar-autonomo.sh');

let base: string;
let repo: string;
let registro: string;
let raizProjeto: string;
let logs: string;
let argsFalso: string;

const git = (cwd: string, ...args: string[]) => spawnSync('git', args, { cwd, encoding: 'utf-8' });

function registrarRegistro(expiraEpoch: number, projectRoot = raizProjeto) {
  writeFileSync(registro, JSON.stringify({ project_root: projectRoot, expira_epoch: expiraEpoch }));
}

function rodar(): { status: number | null; saida: string } {
  const r = spawnSync('bash', [join(repo, 'scripts/publicar-autonomo.sh'), '--versao', '1.2.3.4'], {
    cwd: repo,
    encoding: 'utf-8',
    env: {
      ...process.env,
      XDG_CONFIG_HOME: join(base, 'xdg'),
      PUBLICAR_AUTONOMO_LOGDIR: logs,
      PUBLICAR_PESADO: join(base, 'pesado-falso.sh'),
      CADERNO_CAIXA: join(base, 'caixa.sh'),
      CADERNO_RESTRITO: join(base, 'restrito.json'),
      CADERNO_RESTRITO_JURI: join(base, 'juri.json'),
      TMPDIR: base
    }
  });
  return { status: r.status, saida: `${r.stdout}${r.stderr}` };
}

beforeEach(() => {
  base = mkdtempSync(join(tmpdir(), 'publicar-autonomo-'));
  registro = join(base, 'registro.json');
  raizProjeto = join(base, 'raiz-projeto');
  logs = join(base, 'logs');
  argsFalso = join(base, 'args.txt');
  mkdirSync(logs);

  // configuração temporária, no mesmo formato do arquivo real (permissão 600, fora do repo)
  const pastaConf = join(base, 'xdg', 'site_direito2026');
  mkdirSync(pastaConf, { recursive: true });
  const conf = join(pastaConf, 'publicar-autonomo.conf');
  writeFileSync(conf, `BANDEIRA=${registro}\nRAIZ_PROJETO=${raizProjeto}\n`);
  chmodSync(conf, 0o600);

  const nu = join(base, 'remoto.git');
  git(base, 'init', '--bare', '-q', nu);

  repo = join(base, 'repo');
  mkdirSync(join(repo, 'scripts'), { recursive: true });
  copyFileSync(SCRIPT_ORIGEM, join(repo, 'scripts/publicar-autonomo.sh'));
  chmodSync(join(repo, 'scripts/publicar-autonomo.sh'), 0o755);
  git(repo, 'init', '-q', '-b', 'main');
  git(repo, 'config', 'user.email', 'teste@example.com');
  git(repo, 'config', 'user.name', 'teste');
  git(repo, 'add', '.');
  git(repo, 'commit', '-q', '-m', 'base');
  git(repo, 'remote', 'add', 'github', nu);
  git(repo, 'push', '-q', 'github', 'main');

  writeFileSync(
    join(base, 'pesado-falso.sh'),
    '#!/usr/bin/env bash\nprintf "%s\\n" "$@" > "$(dirname "$0")/args.txt"\nexit 0\n'
  );
  chmodSync(join(base, 'pesado-falso.sh'), 0o755);
  for (const nome of ['caixa.sh', 'restrito.json', 'juri.json']) {
    writeFileSync(join(base, nome), '');
  }
});

afterEach(() => {
  rmSync(base, { recursive: true, force: true });
});

describe('publicar-autonomo: recusa e caso feliz', () => {
  it('recusa com registro do modo autônomo ausente, sem chamar o publicar', () => {
    const r = rodar();
    expect(r.status).not.toBe(0);
    expect(r.saida).toMatch(/registro/i);
    expect(existsSync(argsFalso)).toBe(false);
  });

  it('recusa com registro vencido, sem chamar o publicar', () => {
    registrarRegistro(Math.floor(Date.now() / 1000) - 600);
    const r = rodar();
    expect(r.status).not.toBe(0);
    expect(r.saida).toMatch(/expirad|vencid/i);
    expect(existsSync(argsFalso)).toBe(false);
  });

  it('recusa com árvore suja, sem chamar o publicar', () => {
    registrarRegistro(Math.floor(Date.now() / 1000) + 3600);
    writeFileSync(join(repo, 'sujo.txt'), 'não commitado');
    const r = rodar();
    expect(r.status).not.toBe(0);
    expect(r.saida).toMatch(/árvore|arvore/i);
    expect(existsSync(argsFalso)).toBe(false);
  });

  it('caso feliz: registro válido e árvore limpa chamam o publicar pelo pesado com os argumentos e gravam log', () => {
    registrarRegistro(Math.floor(Date.now() / 1000) + 3600);
    const r = rodar();
    expect(r.status).toBe(0);
    const args = readFileSync(argsFalso, 'utf-8').trim().split('\n');
    expect(args).toEqual([
      '--teto',
      '60',
      '--',
      'bash',
      'scripts/publicar.sh',
      '--versao',
      '1.2.3.4'
    ]);
    const arquivosLog = readdirSync(logs);
    expect(arquivosLog).toHaveLength(1);
    expect(arquivosLog[0]).toMatch(/^\d{8}-\d{6}\.log$/);
  });
});
