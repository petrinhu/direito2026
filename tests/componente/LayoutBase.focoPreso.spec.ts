// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { nextTick } from 'vue';
import LayoutBase from '@/ui/layout/LayoutBase.vue';
import { CONSULTA_CELULAR } from '@/ui/composables/esconderAoRolar';
import { criarStoreTema } from '@/app/stores/tema';
import { criarStoreBusca } from '@/app/stores/busca';
import { criarStoreModoAdaptado } from '@/app/stores/modoAdaptado';
import { RepositorioMemoria } from '@/app/persistencia/RepositorioMemoria';
import type { Curriculo } from '@/core/curriculo/tipos';

/**
 * Item 7 do briefing (pendência da onda, não estava na especificação
 * original): com a gaveta aberta (celular, largura <=880px), o foco do
 * teclado não pode escapar para o conteúdo atrás dela, e fechar devolve o
 * foco ao botão que abriu.
 */
function curriculoDeTeste(): Curriculo {
  return [
    {
      id: 'p1',
      numero: 1,
      rotulo: '1o período',
      cadeiras: [
        {
          id: 'intr-direito',
          nome: 'Introdução ao Direito',
          estado: 'publicado',
          unidades: [
            {
              id: 'u1',
              rotulo: 'Unidade 1',
              titulo: 'Unidade 1',
              estado: 'publicado',
              abas: ['resumo']
            }
          ]
        }
      ]
    }
  ];
}

function montarProps() {
  const repo = new RepositorioMemoria();
  return {
    curriculo: curriculoDeTeste(),
    caminhoAtual: '',
    repositorio: repo,
    storeTema: criarStoreTema(repo),
    storeBusca: criarStoreBusca(),
    storeModoAdaptado: criarStoreModoAdaptado(repo)
  };
}

describe('LayoutBase, foco preso na gaveta (mobile)', () => {
  it('abrir a gaveta move o foco para dentro dela', async () => {
    const wrapper = mount(LayoutBase, { props: montarProps(), attachTo: document.body });
    const botaoAbrir = wrapper.find('.barra-topo__botao-gaveta');
    (botaoAbrir.element as HTMLElement).focus();
    await botaoAbrir.trigger('click');
    await wrapper.vm.$nextTick();

    const gaveta = wrapper.find('.layout-base__gaveta').element as HTMLElement;
    expect(gaveta.contains(document.activeElement)).toBe(true);
    wrapper.unmount();
  });

  it('Tab no último elemento focável da gaveta volta para o primeiro (armadilha de foco)', async () => {
    const wrapper = mount(LayoutBase, { props: montarProps(), attachTo: document.body });
    const botaoAbrir = wrapper.find('.barra-topo__botao-gaveta');
    (botaoAbrir.element as HTMLElement).focus();
    await botaoAbrir.trigger('click');
    await wrapper.vm.$nextTick();

    const gaveta = wrapper.find('.layout-base__gaveta').element as HTMLElement;
    const focaveis = gaveta.querySelectorAll<HTMLElement>(
      'a[href], button:not([disabled]), [tabindex]:not([tabindex="-1"])'
    );
    expect(focaveis.length).toBeGreaterThan(0);
    const ultimo = focaveis[focaveis.length - 1]!;
    const primeiro = focaveis[0]!;
    ultimo.focus();

    await wrapper.find('.layout-base__gaveta').trigger('keydown', { key: 'Tab' });

    expect(document.activeElement).toBe(primeiro);
    wrapper.unmount();
  });

  it('Escape fecha a gaveta e devolve o foco ao botão que abriu', async () => {
    const wrapper = mount(LayoutBase, { props: montarProps(), attachTo: document.body });
    const botaoAbrir = wrapper.find('.barra-topo__botao-gaveta');
    (botaoAbrir.element as HTMLElement).focus();
    await botaoAbrir.trigger('click');
    await wrapper.vm.$nextTick();

    await wrapper.find('.layout-base__gaveta').trigger('keydown', { key: 'Escape' });
    await wrapper.vm.$nextTick();

    expect(document.activeElement).toBe(botaoAbrir.element);
    wrapper.unmount();
  });
});

type OuvinteDeConsulta = (evento: { readonly matches: boolean }) => void;
interface RegistroDeConsulta {
  matches: boolean;
  readonly ouvintes: Set<OuvinteDeConsulta>;
}

describe('LayoutBase, fecha ao cruzar 880 px', () => {
  const consultas = new Map<string, RegistroDeConsulta>();

  function registroDe(query: string): RegistroDeConsulta {
    let registro = consultas.get(query);
    if (!registro) {
      registro = { matches: query === CONSULTA_CELULAR, ouvintes: new Set() };
      consultas.set(query, registro);
    }
    return registro;
  }

  /** Troca a largura do celular: o mesmo que o navegador faz ao cruzar o ponto de quebra. */
  function mudarLargura(celular: boolean): void {
    const registro = registroDe(CONSULTA_CELULAR);
    registro.matches = celular;
    for (const ouvinte of registro.ouvintes) ouvinte({ matches: celular });
  }

  beforeEach(() => {
    consultas.clear();
    vi.stubGlobal('matchMedia', (query: string) => {
      const registro = registroDe(query);
      return {
        get matches() {
          return registro.matches;
        },
        media: query,
        addEventListener: (_tipo: string, ouvinte: OuvinteDeConsulta) => {
          registro.ouvintes.add(ouvinte);
        },
        removeEventListener: (_tipo: string, ouvinte: OuvinteDeConsulta) => {
          registro.ouvintes.delete(ouvinte);
        }
      };
    });
  });

  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('A: com a gaveta aberta, ao cruzar para largura de desktop ela fecha e o Tab não fica preso', async () => {
    const wrapper = mount(LayoutBase, { props: montarProps(), attachTo: document.body });
    const botaoAbrir = wrapper.find('.barra-topo__botao-gaveta');
    (botaoAbrir.element as HTMLElement).focus();
    await botaoAbrir.trigger('click');
    await nextTick();

    mudarLargura(false);
    await nextTick();

    expect(wrapper.find('.layout-base__sobreposicao').exists()).toBe(false);
    const gaveta = wrapper.find('.layout-base__gaveta');
    expect(gaveta.classes()).not.toContain('layout-base__gaveta--aberta');
    expect(gaveta.classes()).not.toContain('layout-base__gaveta--saindo');
    expect(botaoAbrir.attributes('aria-expanded')).toBe('false');

    const focaveis = (gaveta.element as HTMLElement).querySelectorAll<HTMLElement>(
      'a[href], button:not([disabled]), [tabindex]:not([tabindex="-1"])'
    );
    const ultimo = focaveis[focaveis.length - 1]!;
    ultimo.focus();
    await gaveta.trigger('keydown', { key: 'Tab' });

    expect(document.activeElement).toBe(ultimo);
    wrapper.unmount();
  });

  it('B: com o foco em "Fechar menu", ao cruzar para desktop o foco vai ao 1º focável da gaveta que não seja esse botão', async () => {
    const wrapper = mount(LayoutBase, { props: montarProps(), attachTo: document.body });
    const botaoAbrir = wrapper.find('.barra-topo__botao-gaveta');
    (botaoAbrir.element as HTMLElement).focus();
    await botaoAbrir.trigger('click');
    await nextTick();

    const gaveta = wrapper.find('.layout-base__gaveta').element as HTMLElement;
    const focaveis = Array.from(
      gaveta.querySelectorAll<HTMLElement>(
        'a[href], button:not([disabled]), [tabindex]:not([tabindex="-1"])'
      )
    );
    const fecharMenu = focaveis.find((el) => el.textContent?.trim() === 'Fechar menu')!;
    fecharMenu.focus();

    mudarLargura(false);
    await nextTick();

    const esperado = focaveis.find(
      (el) => !el.classList.contains('layout-base__fechar-gaveta')
    );
    expect(esperado).toBeDefined();
    expect(document.activeElement).toBe(esperado);
    wrapper.unmount();
  });
});
