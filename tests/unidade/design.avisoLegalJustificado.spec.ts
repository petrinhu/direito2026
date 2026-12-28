import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

/**
 * Accessibility of the legal notice: the text declares its language (screen reader, hyphenation),
 * and the adapted mode (low vision, docs/modo-adaptado.md) does not justify it nor indent the first
 * line, as WCAG 1.4.8 recommends. Reads the component itself and never copies a value here.
 */
const CAMINHO_COMPONENTE = resolve(__dirname, '../../src/ui/componentes/AvisoLegal.vue');
const fonte = readFileSync(CAMINHO_COMPONENTE, 'utf-8');
const template = fonte.slice(0, fonte.indexOf('<style'));
const estilo = fonte.slice(fonte.indexOf('<style'));

function escaparRegex(texto: string): string {
  return texto.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

function corpoDaRegra(seletor: string): string | undefined {
  const regra = new RegExp(`(?:^|\\n)${escaparRegex(seletor)}\\s*\\{([^}]*)\\}`);
  return estilo.match(regra)?.[1];
}

const SELETOR_TEXTO_MODO_ADAPTADO = ":root[data-modo-adaptado='on'] .aviso-legal__texto";

describe('AvisoLegal: idioma do parágrafo', () => {
  it('o elemento de texto declara lang="pt-BR" (a hifenização depende do idioma)', () => {
    const abertura = template.match(/<p\b[^>]*\bclass="aviso-legal__texto"[^>]*>/);
    expect(abertura).not.toBeNull();
    expect(abertura![0]).toMatch(/\blang="pt-BR"/);
  });
});

describe('AvisoLegal: modo adaptado sem justificar e sem recuo', () => {
  const regraAdaptado = corpoDaRegra(SELETOR_TEXTO_MODO_ADAPTADO);

  it('no modo adaptado existe regra própria do parágrafo', () => {
    expect(regraAdaptado).toBeDefined();
  });

  it('no modo adaptado o texto fica alinhado à esquerda (text-align: left)', () => {
    expect(regraAdaptado).toMatch(/text-align:\s*left\s*;/);
  });

  it('no modo adaptado não há recuo de primeira linha (text-indent: 0)', () => {
    expect(regraAdaptado).toMatch(/text-indent:\s*0\s*;/);
  });
});
