import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

/**
 * scripts/publicar.sh recusa ANTES do clone e do bump quando src/dados/versoes/historico.json não tem a
 * versão que vai ser publicada com data válida. Sem essa checagem, o bump faz o separador do preci
 * reprovar (titular da página de privacidade: versão ausente do histórico), depois de clone, unlock e
 * preci. A data vem só da entrada curada do histórico (a mesma regra de dataDaVersao); nada é inventado.
 */
const RAIZ = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const FONTE = readFileSync(join(RAIZ, 'scripts/publicar.sh'), 'utf-8');
const CLI = join(RAIZ, 'scripts/apoio/novidades-cli.ts');

function funcao(nome: string): string {
  const m = FONTE.match(new RegExp(`^${nome}\\(\\) \\{[\\s\\S]*?^\\}`, 'm'));
  return m ? m[0] : '';
}

describe('publicar.sh: conferência da data da versão antes do bump (PUB-HIST-DATA)', () => {
  it('principal chama a conferência depois de conferir_tag_local e antes do --seco e do clone', () => {
    const principal = funcao('principal');
    expect(principal).not.toBe('');
    const ordem = [
      'calcular_versoes',
      'conferir_historico_da_versao',
      'if [ "$SECO" = 1 ]',
      'preparar_clone'
    ].map((trecho) => principal.indexOf(trecho));
    expect(ordem.every((i) => i >= 0)).toBe(true);
    expect([...ordem].sort((a, b) => a - b)).toEqual(ordem);
  });

  it('a função lê o histórico do próprio repositório pela CLI, com a mesma regra da data', () => {
    const corpo = funcao('conferir_historico_da_versao');
    expect(corpo).toMatch(/novidades-cli\.ts" conferir-data/);
    expect(corpo).toContain('$RAIZ/src/dados/versoes/historico.json');
    expect(corpo).toContain('$VERSAO_NOVA');
    expect(corpo).toContain('nada foi');
  });
});

describe('novidades-cli conferir-data: a versão a publicar tem data curada no histórico', () => {
  let pasta: string;
  beforeEach(() => {
    pasta = mkdtempSync(join(tmpdir(), 'hist-data-'));
  });
  afterEach(() => {
    rmSync(pasta, { recursive: true, force: true });
  });

  function rodar(historico: unknown, versao: string) {
    const arquivo = join(pasta, 'historico.json');
    writeFileSync(arquivo, JSON.stringify(historico));
    try {
      const saida = execFileSync(
        'node',
        ['--import', 'tsx', CLI, 'conferir-data', arquivo, versao],
        {
          cwd: RAIZ,
          encoding: 'utf-8',
          stdio: ['ignore', 'pipe', 'pipe']
        }
      );
      return { rc: 0, saida, erro: '' };
    } catch (erro) {
      const e = erro as { status: number; stderr: string };
      return { rc: e.status, saida: '', erro: String(e.stderr) };
    }
  }

  it('recusa (rc 1, motivo claro) quando a versão nova não está no histórico', () => {
    const r = rodar([{ versao: '1.0.0.0', data: '2026-10-20' }], '1.0.0.1');
    expect(r.rc).toBe(1);
    expect(r.erro).toContain('1.0.0.1');
    expect(r.erro).toContain('ausente do histórico');
  });

  it('recusa entrada da versão nova sem data válida (não aceita texto vazio como data)', () => {
    const r = rodar([{ versao: '1.0.0.1', data: '' }], '1.0.0.1');
    expect(r.rc).toBe(1);
    expect(r.erro).toContain('data');
  });

  it('gêmeo positivo: aceita a versão nova com data AAAA-MM-DD curada', () => {
    const r = rodar([{ versao: '1.0.0.1', data: '2026-12-07' }], '1.0.0.1');
    expect(r.rc).toBe(0);
    expect(r.saida).toContain('2026-12-07');
  });
});
