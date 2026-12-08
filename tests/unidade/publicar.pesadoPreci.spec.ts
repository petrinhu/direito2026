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
 * PUB-DENTRO-PESADO: se o próprio publicar já roda dentro do pesado (ancestral do processo, lido em
 * /proc/<pid>/status e cmdline), o preci roda direto. Chamar o pesado de dentro entraria na fila atrás do
 * de fora, que o segura: deadlock até estourar o teto.
 *
 * Os testes extraem rodar_preci e dentro_do_pesado de publicar.sh e os rodam com clone, preci e pesado
 * falsos. PESADO (variável do publicar.sh) recebe o caminho do pesado falso.
 */
const RAIZ = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const PUBLICAR = readFileSync(join(RAIZ, 'scripts/publicar.sh'), 'utf-8');

let tmp: string;
let clone: string;
let espaco: string;
let fakePesado: string;
let argvLog: string;
let chamadasLog: string;

/**
 * Pesado falso: registra cada chamada (uma linha por chamada), grava os argumentos e executa o comando
 * depois do "--", devolvendo o rc. Não usa exec: o processo continua vivo como ancestral do comando.
 */
function escreverPesadoFalso(): void {
  fakePesado = join(tmp, 'pesado');
  writeFileSync(
    fakePesado,
    `#!/usr/bin/env bash
printf '%s\\n' "$@" > '${argvLog}'
echo CHAMADA >> '${chamadasLog}'
while [ "$#" -gt 0 ] && [ "$1" != "--" ]; do shift; done
[ "$#" -gt 0 ] && shift
"$@"
`
  );
  chmodSync(fakePesado, 0o755);
}

function escreverPreci(rc: number): void {
  mkdirSync(join(clone, 'scripts/apoio'), { recursive: true });
  writeFileSync(join(clone, 'scripts/preci.sh'), `echo "preci falso rc=${rc}"\nexit ${rc}\n`);
  writeFileSync(join(clone, 'scripts/apoio/preciBaseVerde.sh'), '# sem base\n');
}

function extrairFuncao(nome: string): string {
  const corpo = PUBLICAR.match(new RegExp(`^${nome}\\(\\) \\{[\\s\\S]*?^\\}`, 'm'))?.[0];
  expect(corpo, `${nome} precisa existir em publicar.sh`).toBeDefined();
  return corpo ?? '';
}

/**
 * Roda rodar_preci de publicar.sh. Com `dentroDoPesado`, o próprio shell do teste roda como filho do
 * pesado falso (que continua vivo), ou seja, o publicar "já está dentro" do pesado.
 */
function rodar(opcoes: { pesado: string; dentroDoPesado?: boolean }): {
  status: number | null;
  saida: string;
} {
  const script = [
    'set -uo pipefail',
    'recusar() { echo "publicar: RECUSADO: $*" >&2; exit 1; }',
    `CLONE='${clone}'`,
    `ESPACO='${espaco}'`,
    `PRECI_TMPDIR='${join(tmp, 'preci-tmp')}'`,
    `PESADO='${opcoes.pesado}'`,
    'PESADO_TETO_PRECI_MIN=40',
    `CONTEUDO_RESTRITO=''`,
    `CADERNO_RESTRITO_JURI=''`,
    extrairFuncao('dentro_do_pesado'),
    extrairFuncao('rodar_preci'),
    'rodar_preci',
    'echo "rodar_preci voltou"'
  ].join('\n');
  const env = { ...process.env, CADERNO_CAIXA: '' };
  const r = opcoes.dentroDoPesado
    ? spawnSync(opcoes.pesado, ['--teto', '40', '--', 'bash', '-c', script], {
        encoding: 'utf-8',
        env
      })
    : spawnSync('bash', ['-c', script], { encoding: 'utf-8', env });
  return { status: r.status, saida: `${r.stdout}${r.stderr}` };
}

function chamadasDoPesado(): number {
  try {
    return readFileSync(chamadasLog, 'utf-8').split('\n').filter(Boolean).length;
  } catch {
    return 0;
  }
}

beforeEach(() => {
  tmp = mkdtempSync(join(tmpdir(), 'publicar-pesado-'));
  clone = join(tmp, 'clone');
  espaco = join(tmp, 'espaco');
  argvLog = join(tmp, 'argv.txt');
  chamadasLog = join(tmp, 'chamadas.txt');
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
    const r = rodar({ pesado: fakePesado });
    expect(r.status, r.saida).toBe(0);
    expect(chamadasDoPesado()).toBe(1);
    const argv = readFileSync(argvLog, 'utf-8').trim().split('\n');
    expect(argv.slice(0, 3)).toEqual(['--teto', '40', '--']);
    expect(argv).toContain('scripts/preci.sh');
  });

  it('o rc do preci chega sem mudança: preci reprovado pelo pesado recusa com o mesmo código', () => {
    escreverPesadoFalso();
    escreverPreci(3);
    const r = rodar({ pesado: fakePesado });
    expect(r.status).toBe(1);
    expect(r.saida).toContain('preci reprovou (código 3)');
    expect(r.saida).not.toContain('rodar_preci voltou');
  });

  it('sem o pesado (outra máquina): roda o preci direto, como antes, e reprovação ainda recusa', () => {
    escreverPreci(0);
    const semPesado = rodar({ pesado: join(tmp, 'nao-existe-pesado') });
    expect(semPesado.status, semPesado.saida).toBe(0);
    expect(semPesado.saida).toContain('preci verde');
    escreverPreci(2);
    const reprovado = rodar({ pesado: join(tmp, 'nao-existe-pesado') });
    expect(reprovado.status).toBe(1);
    expect(reprovado.saida).toContain('preci reprovou (código 2)');
  });

  it('o pesado é pedido no próprio publicar.sh, com fallback quando o binário falta', () => {
    expect(PUBLICAR).toMatch(/^PESADO_TETO_PRECI_MIN=40$/m);
    expect(PUBLICAR).toMatch(/--teto "\$PESADO_TETO_PRECI_MIN" --/);
    expect(PUBLICAR).toMatch(/\[ -x "\$PESADO" \]/);
  });
});

describe('publicar: já dentro do pesado não chama o pesado de novo (PUB-DENTRO-PESADO)', () => {
  it('com o pesado como ancestral, o preci roda direto, sem nova chamada, e deixa a linha no log', () => {
    escreverPesadoFalso();
    escreverPreci(0);
    const r = rodar({ pesado: fakePesado, dentroDoPesado: true });
    expect(r.status, r.saida).toBe(0);
    expect(r.saida).toContain('rodar_preci voltou');
    expect(chamadasDoPesado()).toBe(1);
    expect(readFileSync(join(espaco, 'preci.log'), 'utf-8')).toContain('já dentro do pesado');
  });

  it('com o ancestral, o rc reprovado do preci continua chegando à recusa', () => {
    escreverPesadoFalso();
    escreverPreci(5);
    const r = rodar({ pesado: fakePesado, dentroDoPesado: true });
    expect(r.status).toBe(1);
    expect(r.saida).toContain('preci reprovou (código 5)');
    expect(chamadasDoPesado()).toBe(1);
  });
});
