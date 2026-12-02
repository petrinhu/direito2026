// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import PerguntaAvisoNovidades from '@/ui/componentes/PerguntaAvisoNovidades.vue';
import { CHAVE_AVISOS_NOVIDADES, type ClienteAvisosNovidades } from '@/app/restrito/avisosApi';

/** Revisão de acessibilidade (WCAG 2.2 AA): a caixa da pergunta é descrita pela explicação do aviso. */
let montado: VueWrapper | null = null;
afterEach(() => {
  montado?.unmount();
  montado = null;
});

describe('PerguntaAvisoNovidades: acessibilidade', () => {
  it('a caixa aponta por aria-describedby para o texto da explicação', async () => {
    const api: ClienteAvisosNovidades = {
      ler: vi.fn(async () => ({ avisoNovidades: true, perguntado: false })),
      definir: vi.fn(async () => undefined)
    };
    montado = mount(PerguntaAvisoNovidades, {
      attachTo: document.body,
      global: { provide: { [CHAVE_AVISOS_NOVIDADES as symbol]: api } }
    });
    await flushPromises();
    const caixa = montado.get('input[type="checkbox"]');
    const idExplicacao = caixa.attributes('aria-describedby');
    expect(idExplicacao).toBeTruthy();
    expect(montado.get(`[id="${idExplicacao}"]`).classes()).toContain('aviso-novidades__texto');
  });
});
