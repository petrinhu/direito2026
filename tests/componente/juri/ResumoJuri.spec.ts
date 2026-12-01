// @vitest-environment jsdom
/* global Element */
import { afterEach, describe, expect, it } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import ResumoJuri from '@/ui/area-juri/ResumoJuri.vue';
import { validarConteudoJuri } from '@/core/juri/validar';
import {
  conteudoJuriFalso,
  conteudoJuriValidadoFalso,
  idsFalsos
} from '../../unidade/apoio/conteudoJuriFalso';

let w: VueWrapper | undefined;
afterEach(() => {
  w?.unmount();
  w = undefined;
  document.body.innerHTML = '';
});

type ConteudoValidado = ReturnType<typeof conteudoJuriValidadoFalso>;

function montarCom(conteudo: ConteudoValidado): VueWrapper {
  w = mount(ResumoJuri, { props: { conteudo }, attachTo: document.body });
  return w;
}

function montar(): VueWrapper {
  return montarCom(conteudoJuriValidadoFalso());
}

describe('ResumoJuri', () => {
  it('mostra o quadro dos termos, com termo, região e fontes', () => {
    const texto = montar().text();
    expect(texto).toContain('Termo fictício 1');
    expect(texto).toContain('Região fictícia 2');
    expect(texto).toContain('Fonte fictícia do termo 3');
  });

  it('mostra as linhas A e B lado a lado, com os rótulos neutros', () => {
    const quadro = montar();
    expect(quadro.findAll('.juri-linhas')).toHaveLength(1);
    expect(quadro.text()).toContain('Laudo dos autos');
    expect(quadro.text()).toContain('Elementos do caso real');
    expect(quadro.text()).toContain('Linha A fictícia do bloco um.');
    expect(quadro.text()).toContain('Linha B fictícia do bloco um.');
  });

  it('bloco sem linhas A e B não mostra os rótulos', () => {
    const quadro = montar();
    const segundo = quadro.get('#bloco-2');
    expect(segundo.text()).not.toContain('Laudo dos autos');
  });

  it('as fontes de cada bloco aparecem discretas, dentro do próprio bloco', () => {
    const quadro = montar();
    expect(quadro.get('#bloco-1').text()).toContain('Fonte fictícia um');
    expect(quadro.get('#bloco-2').text()).toContain('Fonte fictícia dois');
  });

  it('mostra as perguntas da defesa com a tese da defesa e a resposta da acusação', () => {
    const quadro = montar();
    expect(quadro.get('#juri-defesa-titulo').text()).toBe('Respostas à defesa');
    const texto = quadro.text();
    expect(texto).toContain('Tese da defesa');
    expect(texto).toContain('Tese fictícia da defesa.');
    expect(texto).toContain('Resposta da acusação');
    expect(texto).toContain('Resposta fictícia ao ataque.');
  });

  it('não mostra campo de limite da resposta', () => {
    expect(montar().text()).not.toContain('Limite');
  });

  it('a nota do quadro aparece logo depois dos termos', () => {
    const termos = montar().get('.juri-termos');
    const nota = termos.get('.juri-termos__nota');
    expect(nota.text()).toContain('Nota fictícia do quadro.');
    expect(termos.element.lastElementChild).toBe(nota.element);
  });

  it('as referências fecham o resumo, um item de texto por referência', () => {
    const quadro = montar();
    const refs = quadro.get('.juri-referencias');
    expect(refs.get('h2').text()).toBe('Referências');
    const itens = refs.findAll('li').map((li) => li.text());
    expect(itens).toEqual(conteudoJuriValidadoFalso().referencias);
    expect(quadro.element.lastElementChild).toBe(refs.element);
  });

  it('mostra as imagens do caso como img comum, pela rota com sessão, com a legenda', () => {
    const quadro = montar();
    expect(quadro.text()).toContain('Legenda fictícia da imagem um');
    expect(quadro.text()).toContain('Legenda fictícia da imagem dois');
    const srcs = quadro.findAll('img').map((img) => img.attributes('src'));
    expect(srcs[0]).toBe(`/api/juri/imagem.php?id=${'0'.repeat(32)}`);
    expect(srcs.every((src) => src?.startsWith('/api/juri/imagem.php?id='))).toBe(true);
  });

  it('repassa largura e altura da imagem ao img, para reservar o espaço', () => {
    const bruto = conteudoJuriFalso() as unknown as { imagens: Array<Record<string, unknown>> };
    const [primeira] = bruto.imagens;
    if (!primeira) throw new Error('fixture sem imagens');
    primeira.largura = 1754;
    primeira.altura = 1241;
    const r = validarConteudoJuri(bruto, idsFalsos());
    if (!r.ok) throw new Error('fixture com dimensões deveria ser válida');
    const img = montarCom(r.conteudo).get('img');
    expect(img.attributes('width')).toBe('1754');
    expect(img.attributes('height')).toBe('1241');
  });
});

describe('ResumoJuri: ids únicos com mais de um bloco com linhas A e B', () => {
  it('nenhum id se repete no DOM, e cada aria-labelledby aponta para um único alvo', () => {
    const bruto = conteudoJuriFalso() as { resumo: Record<string, unknown>[] };
    bruto.resumo[1] = {
      ...bruto.resumo[1],
      linhaA: '<p>Linha A fictícia do bloco dois.</p>',
      linhaB: '<p>Linha B fictícia do bloco dois.</p>'
    };
    const resultado = validarConteudoJuri(bruto, idsFalsos());
    if (!resultado.ok) throw new Error(JSON.stringify(resultado.erros));
    w = mount(ResumoJuri, {
      props: { conteudo: resultado.conteudo },
      attachTo: document.body
    });

    const raiz = w.element as HTMLElement;
    const ids = Array.from(raiz.querySelectorAll('[id]'), (el: Element) => el.id);
    expect(new Set(ids).size).toBe(ids.length);

    // Dois blocos com linhas: quatro rótulos de coluna (laudo e caso, em cada bloco).
    const rotulos = Array.from(raiz.querySelectorAll('[aria-labelledby]'), (el: Element) =>
      el.getAttribute('aria-labelledby')
    ).filter((id): id is string => id !== null && /^juri-(laudo|caso)-/.test(id));
    expect(rotulos).toHaveLength(4);
    for (const id of rotulos) {
      expect(raiz.querySelectorAll(`#${id}`)).toHaveLength(1);
    }
  });
});
