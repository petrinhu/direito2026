import { describe, expect, it } from 'vitest';
import { ambienteDaRaiz, portaDaRaiz, resolverPorta } from '../e2e-portao/apoio/isolamento';

// Duas worktrees do mesmo repositório rodam o e2e do portão ao mesmo tempo: cada uma precisa de
// porta e de ambiente próprios, derivados da raiz, e o mesmo caminho sempre dá o mesmo resultado.

const RAIZES = Array.from({ length: 200 }, (_, i) => `/home/dev/projeto-${i}/worktree`);

describe('portaDaRaiz', () => {
  it('dá a mesma porta para a mesma raiz, em chamadas repetidas', () => {
    expect(portaDaRaiz('/home/dev/repo')).toBe(portaDaRaiz('/home/dev/repo'));
  });

  it('dá portas diferentes para duas worktrees de caminhos diferentes', () => {
    expect(portaDaRaiz('/home/dev/repo/.worktrees/emn-e2e')).not.toBe(
      portaDaRaiz('/home/dev/repo/.worktrees/emn-integ')
    );
  });

  it('nunca sai da faixa abaixo da efêmera do Linux, e a porta é sempre par', () => {
    for (const raiz of RAIZES) {
      const porta = portaDaRaiz(raiz);
      expect(porta).toBeGreaterThanOrEqual(20000);
      expect(porta).toBeLessThanOrEqual(29998);
      expect(porta % 2).toBe(0);
    }
  });

  it('trata caminho com barra final e com ".." como a mesma raiz', () => {
    expect(portaDaRaiz('/home/dev/repo/')).toBe(portaDaRaiz('/home/dev/repo'));
    expect(portaDaRaiz('/home/dev/x/../repo')).toBe(portaDaRaiz('/home/dev/repo'));
  });
});

describe('resolverPorta', () => {
  it('usa a porta derivada da raiz quando não há sobrescrita', () => {
    expect(resolverPorta('/home/dev/repo', undefined)).toBe(portaDaRaiz('/home/dev/repo'));
  });

  it('trata sobrescrita vazia como ausente', () => {
    expect(resolverPorta('/home/dev/repo', '')).toBe(portaDaRaiz('/home/dev/repo'));
  });

  it('aceita a sobrescrita por variável de ambiente', () => {
    expect(resolverPorta('/home/dev/repo', '4900')).toBe(4900);
  });

  it('recusa sobrescrita que não é porta válida, sem cair no padrão em silêncio', () => {
    expect(() => resolverPorta('/home/dev/repo', 'abc')).toThrow(/E2E_PORTAO_PORTA/);
    expect(() => resolverPorta('/home/dev/repo', '70000')).toThrow(/E2E_PORTAO_PORTA/);
    expect(() => resolverPorta('/home/dev/repo', '0')).toThrow(/E2E_PORTAO_PORTA/);
  });
});

describe('ambienteDaRaiz', () => {
  it('fica sob site-login-unico, para a guarda de rmSync (L-53) continuar valendo', () => {
    expect(ambienteDaRaiz('/home/dev/repo')).toContain('site-login-unico');
  });

  it('tem sufixo próprio por raiz, e o mesmo sufixo para a mesma raiz', () => {
    const a = ambienteDaRaiz('/home/dev/repo/.worktrees/emn-e2e');
    const b = ambienteDaRaiz('/home/dev/repo/.worktrees/emn-integ');
    expect(a).not.toBe(b);
    expect(ambienteDaRaiz('/home/dev/repo/.worktrees/emn-e2e')).toBe(a);
  });
});
