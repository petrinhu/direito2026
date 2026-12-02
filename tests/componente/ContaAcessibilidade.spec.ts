// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import Conta from '@/ui/paginas/Conta.vue';
import { CHAVE_SESSAO } from '@/app/chaves';
import { CHAVE_AVISOS_NOVIDADES, type ClienteAvisosNovidades } from '@/app/restrito/avisosApi';

/**
 * Revisão de acessibilidade (WCAG 2.2 AA), EMN: a seção Novidades vem depois do h1 "Trocar senha" e a
 * caixa de /conta é descrita pela ajuda do controle.
 */
const apiFalsa: ClienteAvisosNovidades = {
  ler: vi.fn(async () => ({ avisoNovidades: true, perguntado: true })),
  definir: vi.fn(async () => undefined)
};

const sessaoFalsa = {
  trocarSenha: vi.fn(async () => ({ ok: true as const })),
  usuario: { value: 'ana' },
  admin: { value: false }
};

let montado: VueWrapper | null = null;
afterEach(() => {
  montado?.unmount();
  montado = null;
});

describe('Conta: acessibilidade', () => {
  it('o h1 "Trocar senha" vem antes do h2 "Novidades" na ordem da página', async () => {
    montado = mount(Conta, {
      attachTo: document.body,
      global: {
        provide: {
          [CHAVE_SESSAO as symbol]: sessaoFalsa,
          [CHAVE_AVISOS_NOVIDADES as symbol]: apiFalsa
        }
      }
    });
    await flushPromises();
    const titulos = montado.findAll('h1, h2').map((t) => `${t.element.tagName}:${t.text()}`);
    expect(titulos[0]).toBe('H1:Trocar senha');
    expect(titulos).toContain('H2:Novidades');
    expect(titulos.indexOf('H2:Novidades')).toBeGreaterThan(titulos.indexOf('H1:Trocar senha'));
  });

  it('a caixa de novidades é descrita pelo texto de ajuda do próprio controle', async () => {
    montado = mount(Conta, {
      attachTo: document.body,
      global: {
        provide: {
          [CHAVE_SESSAO as symbol]: sessaoFalsa,
          [CHAVE_AVISOS_NOVIDADES as symbol]: apiFalsa
        }
      }
    });
    await flushPromises();
    const caixa = montado.get('#conta-novidades-caixa');
    const idAjuda = caixa.attributes('aria-describedby');
    expect(idAjuda).toBeTruthy();
    expect(montado.get(`[id="${idAjuda}"]`).classes()).toContain('conta__novidades-ajuda');
  });
});
