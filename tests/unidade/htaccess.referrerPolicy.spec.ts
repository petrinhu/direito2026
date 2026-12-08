import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';

/** RAD-REFERER: o padrão do site é same-origin. REF-POL-DESC: o .htaccess não pode apagar o valor que o PHP escolhe. */
const HTACCESS = fileURLToPath(new URL('../../public/.htaccess', import.meta.url));

describe('public/.htaccess: Referrer-Policy padrão (REF-POL)', () => {
  it('põe same-origin só quando a resposta não traz Referrer-Policy (setifempty), uma única vez', () => {
    const linhas = readFileSync(HTACCESS, 'utf8')
      .split('\n')
      .map((linha) => linha.trim())
      .filter((linha) => /^Header\b/.test(linha) && /Referrer-Policy/i.test(linha));
    expect(linhas).toEqual(['Header always setifempty Referrer-Policy "same-origin"']);
  });
});
