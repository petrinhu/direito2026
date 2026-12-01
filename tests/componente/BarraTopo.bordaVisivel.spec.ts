// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import BarraTopo from '@/ui/layout/BarraTopo.vue';
import { criarStoreTema } from '@/app/stores/tema';
import { criarStoreBusca } from '@/app/stores/busca';
import { criarStoreModoAdaptado } from '@/app/stores/modoAdaptado';
import { RepositorioMemoria } from '@/app/persistencia/RepositorioMemoria';

/**
 * D-F13-1 e D-F13-2 (QA-F13): a faixa do aviso começa na borda de baixo VISÍVEL do cabeçalho, no
 * mínimo 0. O cabeçalho publica essa borda em --base-visivel-cabecalho em cada rolagem, mudança de
 * tamanho e fim de transição (ao recolher ou ao rolar para fora, a borda desce para 0).
 */
const VARIAVEL = '--base-visivel-cabecalho';

function montar(): VueWrapper {
  const repo = new RepositorioMemoria();
  return mount(BarraTopo, {
    props: {
      curriculo: [],
      caminhoAtual: '',
      storeTema: criarStoreTema(repo),
      storeBusca: criarStoreBusca(),
      storeModoAdaptado: criarStoreModoAdaptado(repo)
    }
  });
}

function evento(tipo: 'transitionrun' | 'transitionend', propriedade: string): Event {
  const e = new Event(tipo, { bubbles: true });
  Object.defineProperty(e, 'propertyName', { value: propriedade });
  return e;
}

function bordaDeBaixo(wrapper: VueWrapper, bottom: number): void {
  (wrapper.find('header').element as HTMLElement).getBoundingClientRect = () =>
    ({
      top: bottom - 71,
      bottom,
      left: 0,
      right: 0,
      width: 1280,
      height: 71,
      x: 0,
      y: bottom - 71,
      toJSON: () => ({})
    }) as unknown as globalThis.DOMRect;
}

describe('BarraTopo publica a borda de baixo visível', () => {
  let wrapper: VueWrapper | undefined;
  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.documentElement.style.removeProperty(VARIAVEL);
  });

  it('com o cabeçalho inteiro na tela, a borda é a base dele', () => {
    wrapper = montar();
    bordaDeBaixo(wrapper, 71);
    window.dispatchEvent(new Event('scroll'));
    expect(document.documentElement.style.getPropertyValue(VARIAVEL)).toBe('71px');
  });

  it('com o cabeçalho recolhido para fora da tela, a borda vale 0 (nunca negativa)', () => {
    wrapper = montar();
    bordaDeBaixo(wrapper, -40);
    window.dispatchEvent(new Event('scroll'));
    expect(document.documentElement.style.getPropertyValue(VARIAVEL)).toBe('0px');
  });

  it('transitionend de um descendente (ainda com o cabeçalho animando) não publica a borda', () => {
    wrapper = montar();
    bordaDeBaixo(wrapper, 71);
    window.dispatchEvent(new Event('scroll'));
    bordaDeBaixo(wrapper, 40);
    wrapper
      .find('.barra-topo__linha')
      .element.dispatchEvent(new Event('transitionend', { bubbles: true }));
    expect(document.documentElement.style.getPropertyValue(VARIAVEL)).toBe('71px');
  });

  it('transitionend do próprio cabeçalho republica a borda depois de assentar', async () => {
    wrapper = montar();
    bordaDeBaixo(wrapper, 71);
    window.dispatchEvent(new Event('scroll'));
    bordaDeBaixo(wrapper, 40);
    wrapper.find('header').element.dispatchEvent(evento('transitionend', 'transform'));
    await new Promise<void>((resolver) => requestAnimationFrame(() => resolver()));
    expect(document.documentElement.style.getPropertyValue(VARIAVEL)).toBe('40px');
  });

  it('ao desmontar, a variável sai da página', () => {
    wrapper = montar();
    bordaDeBaixo(wrapper, 71);
    window.dispatchEvent(new Event('scroll'));
    wrapper.unmount();
    wrapper = undefined;
    expect(document.documentElement.style.getPropertyValue(VARIAVEL)).toBe('');
  });

  describe('acompanha a transição do próprio cabeçalho frame a frame', () => {
    const esperarQuadro = (): Promise<void> =>
      new Promise<void>((resolver) => requestAnimationFrame(() => resolver()));

    it('com a transição de transform em curso, a borda segue o cabeçalho a cada frame', async () => {
      wrapper = montar();
      bordaDeBaixo(wrapper, 71);
      wrapper.find('header').element.dispatchEvent(evento('transitionrun', 'transform'));
      await esperarQuadro();
      expect(document.documentElement.style.getPropertyValue(VARIAVEL)).toBe('71px');
      bordaDeBaixo(wrapper, 40);
      await esperarQuadro();
      expect(document.documentElement.style.getPropertyValue(VARIAVEL)).toBe('40px');
    });

    it('o fim da transição de background-color não para o acompanhamento do transform', async () => {
      wrapper = montar();
      bordaDeBaixo(wrapper, 71);
      wrapper.find('header').element.dispatchEvent(evento('transitionrun', 'transform'));
      wrapper.find('header').element.dispatchEvent(evento('transitionend', 'background-color'));
      bordaDeBaixo(wrapper, 40);
      await esperarQuadro();
      expect(document.documentElement.style.getPropertyValue(VARIAVEL)).toBe('40px');
    });

    it('o fim da transição de transform para o acompanhamento e fixa a borda assentada', async () => {
      wrapper = montar();
      bordaDeBaixo(wrapper, 71);
      wrapper.find('header').element.dispatchEvent(evento('transitionrun', 'transform'));
      bordaDeBaixo(wrapper, 0);
      wrapper.find('header').element.dispatchEvent(evento('transitionend', 'transform'));
      bordaDeBaixo(wrapper, 30);
      await esperarQuadro();
      await esperarQuadro();
      expect(document.documentElement.style.getPropertyValue(VARIAVEL)).toBe('0px');
    });
  });
});

describe('teto do acompanhamento da transição', () => {
  afterEach(() => {
    vi.restoreAllMocks();
    document.documentElement.style.removeProperty(VARIAVEL);
  });

  it('um transitionrun sem transitionend não deixa o rAF pendente depois de 1000 ms', () => {
    const quadros: Array<(t: number) => void> = [];
    let agora = 0;
    vi.spyOn(window.performance, 'now').mockImplementation(() => agora);
    vi.spyOn(window, 'requestAnimationFrame').mockImplementation((cb) => {
      quadros.push(cb);
      return quadros.length;
    });
    vi.spyOn(window, 'cancelAnimationFrame').mockImplementation(() => undefined);
    const wrapper = montar();
    bordaDeBaixo(wrapper, 71);
    wrapper.find('header').element.dispatchEvent(evento('transitionrun', 'transform'));
    for (let t = 0; t <= 3000 && quadros.length > 0; t += 16) {
      agora = t;
      for (const cb of quadros.splice(0)) cb(t);
    }
    expect(quadros).toHaveLength(0);
    wrapper.unmount();
  });
});
