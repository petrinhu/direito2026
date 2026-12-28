import { spawnSync } from 'node:child_process';
import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

/**
 * scripts/verificar-proibicoes.sh, modos antigos (fonte, público, dist, stdin): a saída de achado
 * traz caminho e número da linha, nunca o termo nem o trecho da linha. O modo --amplo já era assim
 * (PROIBICOES-SAIDA-SEM-TERMO). Todo termo deste spec é inventado e injetado por arquivo temporário
 * (VERIFICAR_PROIBICOES_TERMOS): a lista real, em ~/.config/secrets, nunca entra em arquivo versionado.
 */
const RAIZ = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const SCRIPT = join(RAIZ, 'scripts/verificar-proibicoes.sh');
// Termo com acento e caixa mista: o script compara sem caixa e sem acento, então o achado pega
// a forma em caixa alta e sem acento. O spec confere a saída pela mesma regra.
const TERMO = 'Inventárioqzx';
const FORMA_NO_ARQUIVO = 'INVENTARIOQZX';

let tmp: string;
let termos: string;

/** Saída em forma comparável: sem caixa e sem acento, como o próprio script compara. */
function comparavel(texto: string): string {
  return texto
    .normalize('NFD')
    .replace(/\p{Mn}/gu, '')
    .toLowerCase();
}

function rodar(args: string[], entrada?: string | Buffer, ambiente: Record<string, string> = {}) {
  return spawnSync('bash', [SCRIPT, ...args], {
    encoding: 'utf-8',
    input: entrada,
    env: { ...process.env, VERIFICAR_PROIBICOES_TERMOS: termos, ...ambiente }
  });
}

/** Diretório temporário com os arquivos dados (caminho relativo ao diretório). */
function criarDir(arquivos: Record<string, string | Buffer>): string {
  const dir = join(tmp, 'alvo');
  for (const [caminho, conteudo] of Object.entries(arquivos)) {
    const abs = join(dir, caminho);
    mkdirSync(dirname(abs), { recursive: true });
    writeFileSync(abs, conteudo);
  }
  return dir;
}

beforeEach(() => {
  tmp = mkdtempSync(join(tmpdir(), 'vp-saida-'));
  termos = join(tmp, 'termos.txt');
  writeFileSync(termos, `${TERMO}\n`);
});

afterEach(() => {
  rmSync(tmp, { recursive: true, force: true });
});

describe('verificar-proibicoes, saída sem o termo (PROIBICOES-SAIDA-SEM-TERMO)', () => {
  it('modo de diretório: arquivo com termo reprova, com caminho e linha, sem o termo', () => {
    const dir = criarDir({
      'sub/a.ts': `linha um\nlinha dois com ${FORMA_NO_ARQUIVO} no meio\n`,
      'b.ts': 'texto neutro\n'
    });
    const r = rodar([dir]);
    const saida = r.stdout + r.stderr;
    expect(r.status).not.toBe(0);
    expect(r.stderr).toContain(`PROIBIÇÃO ENCONTRADA em ${join(dir, 'sub/a.ts')}, linha 2`);
    expect(comparavel(saida)).not.toContain(comparavel(TERMO));
    expect(saida).not.toContain(FORMA_NO_ARQUIVO);
    expect(saida).not.toContain('Inventário');
  });

  it('modo de diretório: arquivo limpo passa e a contagem aparece', () => {
    const dir = criarDir({ 'a.ts': 'export const x = 1;\n' });
    const r = rodar([dir]);
    expect(r.status).toBe(0);
    expect(r.stdout).toContain('arquivos varridos: 1');
    expect(r.stderr).toBe('');
  });

  it('modo de entrada padrão (-): reprova, com número da linha, sem o termo', () => {
    const r = rodar(['-'], `primeira linha\nsegunda ${FORMA_NO_ARQUIVO}\n`);
    const saida = r.stdout + r.stderr;
    expect(r.status).not.toBe(0);
    expect(r.stderr).toContain('PROIBIÇÃO ENCONTRADA (resposta do servidor), linha 2');
    expect(comparavel(saida)).not.toContain(comparavel(TERMO));
    expect(saida).not.toContain(FORMA_NO_ARQUIVO);
  });

  it('nome de arquivo: reprova com a forma só de caminho, sem a forma antiga entre aspas', () => {
    const dir = criarDir({ [`nota-${FORMA_NO_ARQUIVO}.txt`]: 'texto neutro\n' });
    const r = rodar([dir]);
    expect(r.status).not.toBe(0);
    expect(r.stderr).toContain(
      `PROIBIÇÃO NO NOME DO ARQUIVO: ${join(dir, `nota-${FORMA_NO_ARQUIVO}.txt`)}`
    );
    expect(r.stderr).not.toMatch(/'[^']*' em /);
  });
});

describe('verificar-proibicoes, single pass (CI-MINIMO)', () => {
  it('starts one python process however many files and terms there are, and no grep per term', () => {
    const bin = join(tmp, 'bin');
    const log = join(tmp, 'processos.log');
    mkdirSync(bin);
    for (const programa of ['python3', 'grep']) {
      const real = spawnSync('bash', ['-c', `command -v ${programa}`], { encoding: 'utf-8' });
      writeFileSync(
        join(bin, programa),
        `#!/bin/sh\necho ${programa} >> '${log}'\nexec '${real.stdout.trim()}' "$@"\n`,
        { mode: 0o755 }
      );
    }
    writeFileSync(termos, `${TERMO}\noutroqzx\n`);
    const dir = criarDir({ 'a.ts': 'a\n', 'b.ts': 'b\n', 'sub/c.ts': 'c\n' });
    const r = rodar([dir], undefined, { PATH: `${bin}:${process.env.PATH}` });
    expect(r.stdout).toContain('arquivos varridos: 3');
    expect(readFileSync(log, 'utf-8')).toBe('python3\n');
  });

  it('finds the term on a line that also has a byte that is not UTF-8', () => {
    const bruto = Buffer.concat([Buffer.from('um\n'), Buffer.from([0xe9]), Buffer.from(TERMO)]);
    const dir = criarDir({ 'a.bin': bruto });
    expect(rodar([dir]).stderr).toContain(`em ${join(dir, 'a.bin')}, linha 2`);
    expect(rodar(['-'], bruto).status).toBe(1);
  });

  it('reports the first line among the terms, and fails', () => {
    writeFileSync(termos, `${TERMO}\noutroqzx\n`);
    const dir = criarDir({ 'a.ts': `um\nOUTROQZX\ntrês\n${FORMA_NO_ARQUIVO}\n` });
    const r = rodar([dir]);
    expect(r.status).toBe(1);
    expect(r.stderr).toContain(`${join(dir, 'a.ts')}, linha 2`);
  });

  it('skips node_modules, .git and dist, and reads only the name of an image', () => {
    const dir = criarDir({
      'node_modules/a.ts': TERMO,
      '.git/a.ts': TERMO,
      'sub/dist/a.ts': TERMO,
      'foto.png': TERMO,
      'ok.ts': 'neutro\n'
    });
    const r = rodar([dir]);
    expect(r.status).toBe(0);
    expect(r.stdout).toContain('arquivos varridos: 1');
  });

  it.each([
    ['folder without a readable file', () => criarDir({ 'foto.png': 'x' })],
    ['missing target', () => join(tmp, 'nada')]
  ])('fails closed: %s', (_nome, alvo) => {
    expect(rodar([alvo()]).status).toBe(1);
  });

  it('fails closed in every mode when the term list is missing or empty', () => {
    const dir = criarDir({ 'a.ts': 'neutro\n' });
    writeFileSync(termos, '\n  \n');
    for (const lista of [termos, join(tmp, 'nada.txt')]) {
      for (const args of [[dir], ['-'], ['--amplo', RAIZ]]) {
        const r = rodar(args, 'neutro\n', { VERIFICAR_PROIBICOES_TERMOS: lista });
        expect(r.status, `${args[0]} ${lista}`).toBe(1);
      }
    }
  });
});
