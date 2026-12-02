/**
 * Titular e contato para a página pública de privacidade (EMN-F8). A fonte é a única permitida:
 * src/conteudo/sobre/autoria.ts. O build copia os dois valores, mais a data da versão publicada,
 * para app/privacidade-titular.js (fora do webroot). O PHP lê esse arquivo em tempo de requisição,
 * porque o servidor não recebe src/. Fonte cifrada, constante ausente ou versão sem data reprovam
 * o build: não há valor inventado nem pulo silencioso.
 */

export const NOME_ARQUIVO_TITULAR = 'privacidade-titular.js';
const CABECALHO_CIFRA = Buffer.from('\0GITCRYPT\0');

export interface Titular {
  readonly titular: string;
  readonly contato: string;
}

export interface TitularComData extends Titular {
  readonly data: string;
}

/** Lê TITULAR e CONTATO_EMAIL do autoria.ts. Reprova se estiver cifrado ou se faltar uma das constantes. */
export function lerFonteTitular(fonte: Buffer | string): Titular {
  const bruto = typeof fonte === 'string' ? Buffer.from(fonte, 'utf-8') : fonte;
  if (bruto.subarray(0, CABECALHO_CIFRA.length).equals(CABECALHO_CIFRA)) {
    throw new Error('autoria.ts está cifrado (git-crypt): destrave a chave antes do build');
  }
  const texto = bruto.toString('utf-8');
  const titular = /export const TITULAR = '([^']+)'/.exec(texto)?.[1];
  if (titular === undefined) throw new Error('constante TITULAR não achada em autoria.ts');
  const contato = /export const CONTATO_EMAIL = '([^']+)'/.exec(texto)?.[1];
  if (contato === undefined) throw new Error('constante CONTATO_EMAIL não achada em autoria.ts');
  return { titular, contato };
}

/** Data da entrada do histórico cuja versão é a do pacote. Sem entrada, reprova (não inventa data). */
export function dataDaVersao(
  historico: readonly { versao: string; data: string }[],
  versao: string
): string {
  const entrada = historico.find((e) => e.versao === versao);
  if (entrada === undefined) {
    throw new Error(`versão ${versao} ausente do histórico: sem data para a página de privacidade`);
  }
  return entrada.data;
}

/** Conteúdo do módulo JS do titular. Strings por JSON.stringify: aspas e barras saem escapadas. */
export function arquivoTitularJs(valor: TitularComData): string {
  return [
    `export const TITULAR = ${JSON.stringify(valor.titular)};`,
    `export const CONTATO_EMAIL = ${JSON.stringify(valor.contato)};`,
    `export const DATA_VERSAO = ${JSON.stringify(valor.data)};`,
    ''
  ].join('\n');
}
