// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import Rodape from '@/ui/layout/Rodape.vue';
import { RepositorioMemoria } from '@/app/persistencia/RepositorioMemoria';
import { CONTATO_EMAIL, TITULAR } from '@/app/rodape/titular';

/**
 * Ordem do líder, 22/09/2026, verbatim: "ponha discretamente no rodapé
 * que o caderno de direito é oferecimento de [logo]-[link drpetrus.top].".
 * O link de apagar dados, a mesma data, é testado aqui só para existir.
 *
 * A linha de direitos segue a decisão de 20/10/2026 (substitui a ordem de
 * 22/09/2026 sobre o copyright): "v{versão} · © 2026 Caderno de Direito",
 * e a partir de 2027 "© 2026-2027". A versão vem do package.json (campo
 * version), nunca escrita à mão: o líder troca 0.1.0 por 1.0.0.0 no dia da
 * tag, e este teste não pode quebrar por isso.
 */
const pacote = JSON.parse(readFileSync(resolve(__dirname, '../../package.json'), 'utf-8')) as {
  version: string;
};

function montarProps() {
  return { repositorio: new RepositorioMemoria() };
}

describe('Rodape', () => {
  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  it('a versão injetada no build é a do package.json (prova o define do Vite e do Vitest)', () => {
    expect(__VERSAO_SITE__).toBe(pacote.version);
  });

  it('em 2026, a linha de direitos mostra a versão e um ano só', () => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2026-06-15T12:00:00Z'));
    const wrapper = mount(Rodape, { props: montarProps() });
    expect(wrapper.text()).toContain(`v${pacote.version} · © 2026 ${TITULAR} · Caderno de Direito`);
  });

  it('em 2030, a faixa de anos vem da data, não está escrita à mão', () => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2030-01-05T12:00:00Z'));
    const wrapper = mount(Rodape, { props: montarProps() });
    expect(wrapper.text()).toContain(
      `v${pacote.version} · © 2026-2030 ${TITULAR} · Caderno de Direito`
    );
    expect(wrapper.text()).not.toContain('© 2026 ');
  });

  it('mostra a linha de oferecimento com logo e link para drpetrus.top, abrindo em nova aba com noopener', () => {
    const wrapper = mount(Rodape, { props: montarProps() });
    const link = wrapper.find('a.rodape__link-oferecimento');
    expect(link.exists()).toBe(true);
    expect(link.attributes('href')).toBe('https://drpetrus.top');
    expect(link.attributes('target')).toBe('_blank');
    expect(link.attributes('rel')).toContain('noopener');

    const img = wrapper.find('img.rodape__logo');
    expect(img.exists()).toBe(true);
    expect(img.attributes('width')).toBe('95');
    expect(img.attributes('height')).toBe('53');

    expect(wrapper.text()).toContain('drpetrus.top');
    expect(wrapper.text().toLowerCase()).toContain('oferecimento');
  });

  it('a linha de oferecimento vem antes da linha de direitos', () => {
    const wrapper = mount(Rodape, { props: montarProps() });
    const texto = wrapper.text();
    expect(texto.indexOf('oferecimento')).toBeLessThan(texto.indexOf('©'));
  });

  it('a linha de direitos não contém travessão longo nem meia-risca', () => {
    const wrapper = mount(Rodape, { props: montarProps() });
    expect(wrapper.find('.rodape__direitos').text()).not.toMatch(/[–—]/);
  });

  it('tem um link para apagar os dados guardados, que confirma antes de limpar', async () => {
    vi.stubGlobal('confirm', () => true);
    vi.stubGlobal('location', { ...window.location, reload: vi.fn() });

    const repositorio = new RepositorioMemoria();
    repositorio.salvarTema('escuro');
    const wrapper = mount(Rodape, { props: { repositorio } });

    const botaoApagar = wrapper.find('.rodape__apagar');
    expect(botaoApagar.exists()).toBe(true);
    await botaoApagar.trigger('click');

    expect(repositorio.lerTema()).toBeUndefined();
  });

  it('tem um link "Privacidade" para a página pública de privacidade (EMN-F8)', () => {
    const wrapper = mount(Rodape, { props: montarProps() });
    const link = wrapper.findAll('a').find((a) => a.text() === 'Privacidade');
    expect(link).toBeDefined();
    expect(link?.attributes('href')).toBe('/api/privacidade.php');
  });

  it('o titular vem da fonte única e aparece como link mailto para o contato, sem outro nome na tela', () => {
    const wrapper = mount(Rodape, { props: montarProps() });
    const autor = wrapper.find('a.rodape__autor');
    expect(autor.exists()).toBe(true);
    expect(autor.text()).toBe(TITULAR);
    expect(autor.attributes('href')).toBe(`mailto:${CONTATO_EMAIL}`);
    expect(CONTATO_EMAIL).toBe('contato@drpetrus.top');
  });

  it('o link de oferecimento anuncia "abre em nova aba" no texto acessível', () => {
    const wrapper = mount(Rodape, { props: montarProps() });
    const link = wrapper.get('a.rodape__link-oferecimento');
    expect(link.attributes('target')).toBe('_blank');
    expect(link.text()).toContain('(abre em nova aba)');
  });

  it('o logo tem alt vazio, para o leitor de tela não ler o nome duas vezes (decisão do líder, 02/12/2026)', () => {
    const wrapper = mount(Rodape, { props: montarProps() });
    const img = wrapper.find('img.rodape__logo');
    expect(img.exists()).toBe(true);
    expect(img.attributes('alt')).toBe('');
  });

  it('o link de oferecimento continua com nome acessível, mesmo com o logo de alt vazio', () => {
    const wrapper = mount(Rodape, { props: montarProps() });
    const link = wrapper.get('a.rodape__link-oferecimento');
    expect(link.text()).toContain('Caderno de Direito é um oferecimento de drpetrus.top');
    expect(link.text()).toContain('(abre em nova aba)');
  });

  it('o link do nome tem contorno de foco visível no próprio estilo do componente', () => {
    const fonte = readFileSync(resolve(__dirname, '../../src/ui/layout/Rodape.vue'), 'utf-8');
    const bloco = fonte.slice(fonte.indexOf('.rodape__autor:focus-visible'));
    expect(fonte).toContain('.rodape__autor:focus-visible');
    expect(bloco.slice(0, 200)).toMatch(/outline:\s*var\(--foco-espessura/);
  });
});
