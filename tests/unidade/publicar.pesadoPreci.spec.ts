import { spawnSync } from 'node:child_process';
import { chmodSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

/**
 * PUB-PESADO: o pré-CI (scripts/preci.sh, com vitest e build) roda no clone da publicação. Numa máquina
 * compartilhada ele tem de passar pela fila do pesado, com teto de 40 min. Sem o pesado (outra máquina),
 * segue direto, como antes. O rc do preci tem de chegar a rodar_preci sem mudança: falha = recusa.
 *
 * Os testes extraem a função rodar_preci de publicar.sh e a rodam com clone, preci e pesado falsos.
 * PUBLICAR_PESADO troca o caminho do pesado (uso dos testes); o padrão é ~/.claude/bin/pesado.
 */
const RAIZ = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const PUBLICAR = readFileSync(join(RAIZ, 'scripts/publicar.sh'), 'utf-8');

let tmp: string;
let clone: string;
let espaco: string;
let fakePesado: string;
let argvLog: string;

/** Pesado falso: grava os argumentos antes do "--" e executa o comando depois dele, devolvendo o rc. */
function escreverPesadoFalso(): void {
  fakePesado = join(tmp, 'pesado');
  writeFileSync(
    fakePesado,
    `#!/usr/bin/env bash
printf '%s\\n' "$@" > '${argvLog}'
while [ "$#" -gt 0 ] && [ "$1" != "--" ]; do shift; done
[ "$#" -gt 0 ] && shift
exec "$@"
`
  );
  chmodSync(fakePesado, 0o755);
}

function escreverPreci(rc: number): void {
  mkdirSync(join(clone, 'scripts/apoio'), { recursive: true });
  writeFileSync(join(clone, 'scripts/preci.sh'), `echo "preci falso rc=${rc}"\nexit ${rc}\n`);
  writeFileSync(join(clone, 'scripts/apoio/preciBaseVerde.sh'), '# sem base\n');
}

/** Roda rodar_preci de publicar.sh com o pesado indicado (ou um caminho inexistente). */
function rodar(pesado: string): { status: number | null; saida: string } {
  const corpo = PUBLICAR.match(/^rodar_preci\(\) \{[\s\S]*?^\}/m)?.[0];
  expect(corpo, 'rodar_preci precisa existir em publicar.sh').toBeDefined();
  const r = spawnSync(
    'bash',
    [
      '-c',
      [
        'set -uo pipefail',
        'recusar() { echo "publicar: RECUSADO: $*" >&2; exit 1; }',
        `CLONE='${clone}'`,
        `ESPACO='${espaco}'`,
        `PRECI_TMPDIR='${join(tmp, 'preci-tmp')}'`,
        `PESADO='${pesado}'`,
        'PESADO_TETO_PRECI_MIN=40',
        `CONTEUDO_RESTRITO=''`,
        `CADERNO_RESTRITO_JURI=''`,
        corpo,
        'rodar_preci',
        'echo "rodar_preci voltou"'
      ].join('\n')
    ],
    { encoding: 'utf-8', env: { ...process.env, CADERNO_CAIXA: '' } }
  );
  return { status: r.status, saida: `${r.stdout}${r.stderr}` };
}

beforeEach(() => {
  tmp = mkdtempSync(join(tmpdir(), 'publicar-pesado-'));
  clone = join(tmp, 'clone');
  espaco = join(tmp, 'espaco');
  argvLog = join(tmp, 'argv.txt');
  mkdirSync(clone, { recursive: true });
  mkdirSync(espaco, { recursive: true });
});

afterEach(() => {
  rmSync(tmp, { recursive: true, force: true });
});

describe('publicar: o pré-CI passa pela fila do pesado (PUB-PESADO)', () => {
  it('com o pesado presente, o preci roda dentro dele com teto de 40 min', () => {
    escreverPesadoFalso();
    escreverPreci(0);
    const r = rodar(fakePesado);
    expect(r.status, r.saida).toBe(0);
    const argv = readFileSync(argvLog, 'utf-8').trim().split('\n');
    expect(argv.slice(0, 3)).toEqual(['--teto', '40', '--']);
    expect(argv).toContain('bash');
    expect(argv).toContain('scripts/preci.sh');
  });

  it('o rc do preci chega sem mudança: preci reprovado pelo pesado recusa com o mesmo código', () => {
    escreverPesadoFalso();
    escreverPreci(3);
    const r = rodar(fakePesado);
    expect(r.status).toBe(1);
    expect(r.saida).toContain('preci reprovou (código 3)');
    expect(r.saida).not.toContain('rodar_preci voltou');
  });

  it('sem o pesado (outra máquina): roda o preci direto, como antes, e reprovação ainda recusa', () => {
    escreverPreci(0);
    const semPesado = rodar(join(tmp, 'nao-existe-pesado'));
    expect(semPesado.status, semPesado.saida).toBe(0);
    expect(semPesado.saida).toContain('preci verde');
    escreverPreci(2);
    const reprovado = rodar(join(tmp, 'nao-existe-pesado'));
    expect(reprovado.status).toBe(1);
    expect(reprovado.saida).toContain('preci reprovou (código 2)');
  });

  it('o pesado é pedido no próprio publicar.sh, com fallback quando o binário falta', () => {
    expect(PUBLICAR).toMatch(/^PESADO_TETO_PRECI_MIN=40$/m);
    expect(PUBLICAR).toMatch(/--teto "\$PESADO_TETO_PRECI_MIN" --/);
    expect(PUBLICAR).toMatch(/\[ -x "\$PESADO" \]/);
  });
});
