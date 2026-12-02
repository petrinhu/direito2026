// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import PerguntaAvisoNovidades from '@/ui/componentes/PerguntaAvisoNovidades.vue';
import { CHAVE_AVISOS_NOVIDADES, type ClienteAvisosNovidades } from '@/app/restrito/avisosApi';
import { TEXTOS_AVISO_NOVIDADES } from '@/ui/area-restrita/textosAvisoNovidades';

/**
 * EMN-F4: pergunta única depois do login. Aparece só se a conta ainda não foi perguntada, com a caixa
 * já marcada. Confirmar grava a escolha e marca a pergunta; falha mantém a pergunta com "Tentar de novo".
 */
function apiFalsa(sobrescrever: Partial<ClienteAvisosNovidades> = {}): ClienteAvisosNovidades {
  return {
    ler: vi.fn(async () => ({ avisoNovidades: true, perguntado: false })),
    definir: vi.fn(async () => undefined),
    ...sobrescrever
  };
}

let montado: VueWrapper | null = null;
afterEach(() => {
  montado?.unmount();
  montado = null;
});

function montar(api: ClienteAvisosNovidades): VueWrapper {
  montado = mount(PerguntaAvisoNovidades, {
    attachTo: document.body,
    global: { provide: { [CHAVE_AVISOS_NOVIDADES as symbol]: api } }
  });
  return montado;
}

describe('PerguntaAvisoNovidades', () => {
  it('aparece no primeiro login, com a caixa já marcada', async () => {
    const w = montar(apiFalsa());
    await flushPromises();
    const caixa = w.get('input[type="checkbox"]').element as HTMLInputElement;
    expect(caixa.checked).toBe(true);
    expect(w.text()).toContain(TEXTOS_AVISO_NOVIDADES.rotuloPergunta);
  });

  it('não rouba o foco ao montar: o foco continua onde estava', async () => {
    const outro = document.createElement('button');
    document.body.appendChild(outro);
    outro.focus();
    const w = montar(apiFalsa());
    await flushPromises();
    expect(w.find('input[type="checkbox"]').exists()).toBe(true);
    expect(document.activeElement).toBe(outro);
    outro.remove();
  });

  it('é um bloco comum da página, não um diálogo: nada de role dialog nem aria-modal', async () => {
    const w = montar(apiFalsa());
    await flushPromises();
    const bloco = w.get('section.aviso-novidades');
    expect(bloco.attributes('role')).toBeUndefined();
    expect(bloco.attributes('aria-modal')).toBeUndefined();
  });

  it('não aparece quando a conta já foi perguntada (segundo login)', async () => {
    const w = montar(apiFalsa({ ler: async () => ({ avisoNovidades: true, perguntado: true }) }));
    await flushPromises();
    expect(w.find('input[type="checkbox"]').exists()).toBe(false);
  });

  it('não aparece quando a leitura falha (ex.: troca de senha pendente, 403)', async () => {
    const w = montar(
      apiFalsa({ ler: vi.fn(async () => Promise.reject(new Error('troca-obrigatoria'))) })
    );
    await flushPromises();
    expect(w.find('input[type="checkbox"]').exists()).toBe(false);
  });

  it('Confirmar com a caixa marcada grava ligado e marca a pergunta; some depois do sucesso', async () => {
    const definir = vi.fn(async () => undefined);
    const w = montar(apiFalsa({ definir }));
    await flushPromises();
    await w.get('button').trigger('click');
    await flushPromises();
    expect(definir).toHaveBeenCalledWith(true, { pergunta: true });
    expect(w.find('input[type="checkbox"]').exists()).toBe(false);
  });

  it('Confirmar com a caixa desmarcada grava desligado', async () => {
    const definir = vi.fn(async () => undefined);
    const w = montar(apiFalsa({ definir }));
    await flushPromises();
    await w.get('input[type="checkbox"]').setValue(false);
    await w.get('button').trigger('click');
    await flushPromises();
    expect(definir).toHaveBeenCalledWith(false, { pergunta: true });
  });

  it('falha ao confirmar: mantém a pergunta, mostra erro e oferece tentar de novo', async () => {
    const definir = vi.fn(async () => Promise.reject(new Error('rede')));
    const w = montar(apiFalsa({ definir }));
    await flushPromises();
    await w.get('button').trigger('click');
    await flushPromises();
    expect(w.find('input[type="checkbox"]').exists()).toBe(true);
    expect(w.get('[role="alert"]').text()).toContain(TEXTOS_AVISO_NOVIDADES.erro);
    expect(w.text()).toContain(TEXTOS_AVISO_NOVIDADES.tentarDeNovo);
  });

  it('quem já saiu pelo link (avisoNovidades false) não vê a pergunta e ela é marcada, sem religar', async () => {
    const definir = vi.fn(async () => undefined);
    const w = montar(
      apiFalsa({ ler: async () => ({ avisoNovidades: false, perguntado: false }), definir })
    );
    await flushPromises();
    expect(w.find('input[type="checkbox"]').exists()).toBe(false);
    expect(definir).toHaveBeenCalledWith(false, { pergunta: true });
  });
});
