/**
 * Cliente do aviso de novidades da PRÓPRIA conta (public/api/avisos.php). Usa o transporte comum
 * (CSRF e JSON), mas não o contrato de clienteApi.ts, para não colidir com outras frentes.
 * Sem aoNaoAutorizado de propósito: a leitura do aviso não pode derrubar a sessão da página.
 */
import type { InjectionKey } from 'vue';
import { criarTransporte, type OpcoesTransporte } from './transporte';

export interface EstadoAvisoNovidades {
  readonly avisoNovidades: boolean;
  /** Verdadeiro depois da pergunta única (avisoPerguntadoEm gravado no servidor). */
  readonly perguntado: boolean;
}

export interface ClienteAvisosNovidades {
  ler(): Promise<EstadoAvisoNovidades>;
  definir(ligado: boolean, { pergunta }?: { pergunta?: boolean }): Promise<void>;
}

/** Chave para trocar o cliente em teste; sem ela, cada componente cria o seu. */
export const CHAVE_AVISOS_NOVIDADES: InjectionKey<ClienteAvisosNovidades> =
  Symbol('avisos-novidades');

export function criarAvisosNovidadesApi(opcoes: OpcoesTransporte = {}): ClienteAvisosNovidades {
  const transporte = criarTransporte(opcoes);
  return {
    async ler() {
      const corpo = await transporte.ler('avisos.php');
      return {
        avisoNovidades: corpo.avisoNovidades === true,
        perguntado: corpo.perguntado === true
      };
    },
    async definir(ligado, { pergunta = false } = {}) {
      await transporte.enviar('avisos.php', pergunta ? { ligado, pergunta: true } : { ligado });
    }
  };
}
