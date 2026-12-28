import { spawnSync } from 'node:child_process';
import {
  copyFileSync,
  existsSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  rmSync,
  writeFileSync
} from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

/**
 * servidor/testes/rodar.php with parallel processes (CI-MINIMO). The real runner runs over a small
 * suite made up in a temporary folder: no server, no real test.
 */
const RAIZ = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
let tmp: string;

function arquivo(nome: string, corpo: string): void {
  writeFileSync(join(tmp, 'servidor/testes', `${nome}.teste.php`), `<?php\n${corpo}\n`);
}

function rodar(...args: string[]): { status: number | null; saida: string; oks: string[] } {
  const r = spawnSync('php', [join(tmp, 'servidor/testes/rodar.php'), ...args], {
    encoding: 'utf-8',
    env: { ...process.env, MARCAS: join(tmp, 'marcas.log') }
  });
  const saida = `${r.stdout}${r.stderr}`;
  return { status: r.status, saida, oks: (saida.match(/^ {2}ok .*$/gm) ?? []).sort() };
}

beforeEach(() => {
  tmp = mkdtempSync(join(tmpdir(), 'rodar-php-'));
  mkdirSync(join(tmp, 'servidor/testes/apoio'), { recursive: true });
  for (const f of ['rodar.php', 'apoio/base.php']) {
    copyFileSync(join(RAIZ, 'servidor/testes', f), join(tmp, 'servidor/testes', f));
  }
});

afterEach(() => {
  rmSync(tmp, { recursive: true, force: true });
});

describe('rodar.php, parallel processes (CI-MINIMO)', () => {
  it('runs two batches at the same time, and the ones that measure time alone at the end', () => {
    // Each of a and b waits for the other's mark: only a parallel run passes. The serial files note
    // who is running, and must find nobody.
    const par = (eu: string, outro: string): string => `teste('par ${eu}', function (): void {
      touch(getenv('MARCAS') . '.${eu}');
      for ($i = 0; $i < 150 && !is_file(getenv('MARCAS') . '.${outro}'); $i++) { usleep(20000); clearstatcache(); }
      verdadeiro(is_file(getenv('MARCAS') . '.${outro}'), 'the other file is running too');
      usleep(200000);
      touch(getenv('MARCAS') . '.fim-${eu}');
    }, false);`;
    // Two names of LENTOS: each has a batch of its own.
    arquivo('convite', par('a', 'b'));
    arquivo('email', par('b', 'a'));
    for (const nome of ['limite-x', 'paralelo', 'teto-y']) {
      arquivo(
        nome,
        `teste('serie ${nome}', function (): void {
          verdadeiro(is_file(getenv('MARCAS') . '.fim-a') && is_file(getenv('MARCAS') . '.fim-b'), 'the group ended');
          verdadeiro(@mkdir(getenv('MARCAS') . '.so-eu'), 'no other serial file is running');
          usleep(100000);
          rmdir(getenv('MARCAS') . '.so-eu');
        }, false);`
      );
    }
    const r = rodar();
    expect(r.status, r.saida).toBe(0);
    expect(r.oks).toHaveLength(5);
    expect(r.saida).toContain('encontrados: 5 / executados: 5 / falharam: 0 /');
  });

  it('a failure in one file fails the run, and the other files still count', () => {
    arquivo('a', `teste('ruim', fn () => falhar('motivo'), false);`);
    arquivo('b', `teste('bom', fn () => igual(1, 1), false);`);
    const r = rodar();
    expect(r.status).toBe(1);
    expect(r.saida).toContain('FALHA ruim\n      motivo');
    expect(r.saida).toContain('executados: 2 / falharam: 1 /');
  });

  it.each([
    ['dies halfway', `teste('um', fn () => 1, false); teste('dois', fn () => exit(0), false);`],
    [
      'registers fewer tests than the parent saw',
      `teste('um', fn () => 1, false);
       if (!in_array('--arquivos=a.teste.php', $argv, true)) { teste('dois', fn () => 1, false); }`
    ]
  ])('a file that %s fails the run', (_caso, corpo) => {
    arquivo('a', corpo);
    const r = rodar();
    expect(r.status, r.saida).toBe(1);
    expect(r.saida).toContain('FALHA a.teste.php: ');
  });

  // Five suite starts in one case: the default 5 s is short on a loaded machine.
  it(
    'runs the same tests in one process, and a filter that finds nothing fails',
    { timeout: 30_000 },
    () => {
      arquivo('a', `teste('um', fn () => 1, false); teste('dois', fn () => 1, false);`);
      for (let i = 0; i < 14; i++) arquivo(`b${i}`, `teste('outro ${i}', fn () => 1, false);`);
      expect(rodar().oks).toHaveLength(16);
      expect(rodar('--processos=1').oks).toEqual(rodar().oks);
      expect(rodar('dois').oks).toEqual(['  ok  dois']);
      expect(rodar('nenhum').status).toBe(1);
    }
  );

  it('--grupo=seguranca leaves out only the files of FORA_DA_SEGURANCA, and a new file is in', () => {
    arquivo('temporarios', `teste('de fora', fn () => 1, false);`);
    arquivo('arquivo-novo', `teste('de dentro', fn () => 1, false);`);
    const r = rodar('--grupo=seguranca');
    expect(r.status, r.saida).toBe(0);
    expect(r.oks).toEqual(['  ok  de dentro']);
    expect(rodar('--grupo=outro').status).toBe(1);
  });

  it('FORA_DA_SEGURANCA names only files that exist, and never the real package gate', () => {
    const fonte = readFileSync(join(RAIZ, 'servidor/testes/rodar.php'), 'utf-8');
    const lista = /const FORA_DA_SEGURANCA = \[([\s\S]*?)\n\];/.exec(fonte)?.[1] ?? '';
    const fora = [...lista.matchAll(/^ {4}'([^']+)'/gm)].map((m) => m[1] ?? '');
    expect(fora.length).toBeGreaterThan(0);
    for (const f of fora) expect(existsSync(join(RAIZ, 'servidor/testes', f)), f).toBe(true);
    expect(fora).not.toContain('portao-pacote.teste.php');
  });
});
