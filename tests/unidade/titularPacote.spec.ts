import { describe, expect, it } from 'vitest';
import {
  arquivoTitularJs,
  dataDaVersao,
  lerFonteTitular,
  NOME_ARQUIVO_TITULAR
} from '../../scripts/apoio/titularPacote';

const FONTE_CLARA = `export const TITULAR = 'Nome de Teste';
export const CONTATO_EMAIL = 'contato@drpetrus.top';
`;

describe('titularPacote: leitura da fonte única', () => {
  it('lê TITULAR e CONTATO_EMAIL de um autoria.ts em claro', () => {
    expect(lerFonteTitular(FONTE_CLARA)).toEqual({
      titular: 'Nome de Teste',
      contato: 'contato@drpetrus.top'
    });
  });

  it('recusa fonte cifrada pelo git-crypt (falha fechada, nunca pula)', () => {
    const cifrada = Buffer.concat([Buffer.from('\0GITCRYPT\0'), Buffer.from([1, 2, 3])]);
    expect(() => lerFonteTitular(cifrada)).toThrow(/cifrad/);
  });

  it('recusa fonte sem TITULAR ou sem CONTATO_EMAIL', () => {
    expect(() => lerFonteTitular("export const CONTATO_EMAIL = 'a@b.test';")).toThrow(/TITULAR/);
    expect(() => lerFonteTitular("export const TITULAR = 'X';")).toThrow(/CONTATO_EMAIL/);
  });
});

describe('titularPacote: data da versão publicada', () => {
  const historico = [
    { versao: '1.18.41.43', data: '2026-12-01' },
    { versao: '1.18.41.44', data: '2026-12-02' }
  ];

  it('devolve a data da entrada cuja versão é a do pacote', () => {
    expect(dataDaVersao(historico, '1.18.41.43')).toBe('2026-12-01');
  });

  it('recusa versão do pacote ausente do histórico (não inventa data)', () => {
    expect(() => dataDaVersao(historico, '9.9.9.9')).toThrow(/9\.9\.9\.9/);
  });
});

describe('titularPacote: arquivo do titular no app', () => {
  it('é um módulo JS com as três constantes e nome de arquivo fixo', () => {
    const texto = arquivoTitularJs({
      titular: 'Nome com \'aspas\' e "duplas"',
      contato: 'contato@drpetrus.top',
      data: '2026-12-01'
    });
    expect(NOME_ARQUIVO_TITULAR).toBe('privacidade-titular.js');
    expect(texto).toMatch(/^export const TITULAR = ".*";$/m);
    expect(texto).toMatch(/^export const CONTATO_EMAIL = ".*";$/m);
    expect(texto).toMatch(/^export const DATA_VERSAO = "2026-12-01";$/m);
  });

  it('escapa aspas do nome de modo que a leitura de volta dê o mesmo valor', () => {
    const titular = 'Nome com \'aspas\' e "duplas"';
    const texto = arquivoTitularJs({ titular, contato: 'c@d.test', data: '2026-12-01' });
    const achado = /^export const TITULAR = (".*");$/m.exec(texto);
    expect(achado).not.toBeNull();
    expect(JSON.parse(achado?.[1] ?? '""')).toBe(titular);
  });
});
