import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';

/**
 * RAD-REFERER: o padrão do site é same-origin (linha global, always set). O descadastro (novidades-parar.php) pede
 * strict-origin, e um bloco FilesMatch só para ele sobrepõe a linha global, porque o Files é avaliado depois do
 * diretório. Não usar setifempty: o LiteSpeed da hospedagem não tem essa diretiva documentada.
 */
const HTACCESS = fileURLToPath(new URL('../../public/.htaccess', import.meta.url));

describe('public/.htaccess: Referrer-Policy (REF-POL, REF-POL-DESC)', () => {
  const texto = readFileSync(HTACCESS, 'utf8');

  it('tem a linha global same-origin e o bloco FilesMatch do descadastro, nessa ordem, e nenhum setifempty', () => {
    const linhas = texto
      .split('\n')
      .map((linha) => linha.trim())
      .filter((linha) => /^Header\b/.test(linha) && /Referrer-Policy/i.test(linha));
    expect(linhas).toEqual([
      'Header always set Referrer-Policy "same-origin"',
      'Header always set Referrer-Policy "strict-origin"'
    ]);
    expect(texto.split('\n').filter((linha) => /^\s*Header\b.*setifempty/.test(linha))).toEqual([]);
  });

  it('o strict-origin está dentro de FilesMatch "^novidades-parar\\.php$"', () => {
    const bloco =
      /<FilesMatch "\^novidades-parar\\\.php\$">\s*Header always set Referrer-Policy "strict-origin"\s*<\/FilesMatch>/;
    expect(texto).toMatch(bloco);
  });
});
