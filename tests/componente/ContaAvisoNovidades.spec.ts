// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import Conta from '@/ui/paginas/Conta.vue';
import { CHAVE_SESSAO } from '@/app/chaves';
import { CHAVE_AVISOS_NOVIDADES, type ClienteAvisosNovidades } from '@/app/restrito/avisosApi';
import { TEXTOS_AVISO_NOVIDADES } from '@/ui/area-restrita/textosAvisoNovidades';

/**
 * EMN-F4: a chave "Receber as novidades do site por e-mail" fica em /conta, com rótulo associado e lê o estado da
 * própria conta. Desligar grava no servidor; se a gravação falha, a caixa volta ao estado anterior.
 */
function apiFalsa(sobrescrever: Partial<ClienteAvisosNovidades> = {}): ClienteAvisosNovidades {
  return {
    ler: vi.fn(async () => ({ avisoNovidades: true, perguntado: true })),
    definir: vi.fn(async () => undefined),
    ...sobrescrever
  };
}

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

function montar(api: ClienteAvisosNovidades): VueWrapper {
  montado = mount(Conta, {
    attachTo: document.body,
    global: {
      provide: { [CHAVE_SESSAO as symbol]: sessaoFalsa, [CHAVE_AVISOS_NOVIDADES as symbol]: api }
    }
  });
  return montado;
}

describe('Conta: receber e-mail de novidades', () => {
  it('mostra a chave com o rótulo do texto e marcada conforme a conta', async () => {
    const w = montar(apiFalsa());
    await flushPromises();
    const caixa = w.get('input[type="checkbox"]');
    expect((caixa.element as HTMLInputElement).checked).toBe(true);
    const rotulo = w.get(`label[for="${caixa.attributes('id')}"]`);
    expect(rotulo.text()).toBe(TEXTOS_AVISO_NOVIDADES.rotuloConta);
  });

  it('desmarcar grava desligado no servidor', async () => {
    const definir = vi.fn(async () => undefined);
    const w = montar(apiFalsa({ definir }));
    await flushPromises();
    await w.get('input[type="checkbox"]').setValue(false);
    await flushPromises();
    expect(definir).toHaveBeenCalledWith(false);
  });

  it('se a gravação falha, a caixa volta ao estado anterior e aparece o erro', async () => {
    const definir = vi.fn(async () => Promise.reject(new Error('rede')));
    const w = montar(apiFalsa({ definir }));
    await flushPromises();
    await w.get('input[type="checkbox"]').setValue(false);
    await flushPromises();
    expect((w.get('input[type="checkbox"]').element as HTMLInputElement).checked).toBe(true);
    expect(w.get('[role="alert"]').text()).toContain(TEXTOS_AVISO_NOVIDADES.erro);
  });

  it('se a leitura falha, o alerta diz que não carregou, e não que não salvou', async () => {
    const ler = vi.fn(async () => Promise.reject(new Error('rede')));
    const w = montar(apiFalsa({ ler }));
    await flushPromises();
    const alerta = w.get('[role="alert"]').text();
    expect(alerta).toBe('Não foi possível carregar sua preferência agora.');
    expect(alerta).not.toContain('salvar');
  });
});
