/**
 * Cliente da API PHP da área restrita (contrato: docs/arquitetura.md,
 * seção "Área restrita"). O transporte (fetch na mesma origem, JSON e token
 * CSRF) mora em ./transporte.ts; aqui fica só o contrato dos endpoints.
 */
import { criarTransporte, ErroDeApi, type OpcoesTransporte } from './transporte';

export { ErroDeApi, type Buscador } from './transporte';

export interface RespostaSessao {
  readonly autenticado: boolean;
  readonly usuario?: string;
  readonly admin?: boolean;
  readonly deveTrocarSenha?: boolean;
}

export interface UsuarioAdmin {
  readonly usuario: string;
  readonly admin: boolean;
  readonly ativo: boolean;
  readonly deveTrocarSenha: boolean;
  readonly criadoEm: string | null;
  readonly ultimoLogin: string | null;
  /** Estado do convite por link, decidido pelo servidor (nunca pelo relógio do navegador). Ausente em servidor antigo. */
  readonly convite?: 'pendente' | 'vencido' | null;
  /** Fim do prazo do convite, em epoch de segundos. */
  readonly conviteExpiraEm?: number | null;
  /** E-mail da conta, em minúsculas (só o administrador o recebe). `null`: a conta ainda não tem. Ausente em servidor antigo. */
  readonly email?: string | null;
  /** Instante (ISO 8601) do último e-mail que o site tentou mandar a esta conta e não saiu. Ausente ou `null`: sem falha pendente. */
  readonly envioFalhouEm?: string | null;
  /** Sessão aberta e válida agora (pelas regras da sessão do servidor). Ausente em servidor antigo. */
  readonly conectado?: boolean;
  /** Instante (epoch de segundos) em que o uso simultâneo bloqueou a conta. Ausente ou `null`: a conta não está bloqueada. */
  readonly bloqueadaEm?: number | null;
  /** Aviso de novidades da conta (EMN-F1). Ausente em servidor antigo: conta sem o campo vale ligada. */
  readonly avisoNovidades?: boolean;
  /** Última mudança da preferência: data e caminho. Ausente ou `null`: nunca mudou. Só o administrador recebe. */
  readonly avisoMudanca?: {
    readonly em: string;
    readonly caminho: 'link' | 'conta' | 'pergunta' | 'painel';
  } | null;
}

/**
 * O que o servidor fez com o e-mail do convite: `enviado`, `falhou` (a conta e o link existem mesmo assim) ou
 * `sem-email` (conta sem endereço: só o link vai para copiar), `teto` (limite diário de envios do site atingido: o
 * link vai para copiar, e o e-mail não saiu) ou `reservado` (destino de teste, como example.com: o servidor não envia
 * nem reserva o teto, e o link vai para copiar).
 */
export type EnvioDoEmail = 'enviado' | 'falhou' | 'sem-email' | 'teto' | 'reservado';

const ENVIOS_DO_EMAIL: ReadonlySet<string> = new Set<EnvioDoEmail>([
  'enviado',
  'falhou',
  'sem-email',
  'teto',
  'reservado'
]);

export type AcaoUsuario =
  | {
      readonly acao: 'avisos-geral';
      readonly ligado: boolean;
    }
  | {
      readonly acao: 'avisos-ligar';
      readonly usuario: string;
      /** Só para religar quem saiu sozinho: true diz que o aluno pediu para voltar a receber. */
      readonly confirmacaoAlunoPediu?: true;
    }
  | {
      readonly acao: 'avisos-desligar';
      readonly usuario: string;
    }
  | {
      readonly acao: 'criar';
      readonly usuario: string;
      readonly email: string;
    }
  | {
      readonly acao: 'email';
      readonly usuario: string;
      readonly email: string;
      /** Só na própria conta: o servidor reconfere a senha antes de trocar o e-mail. */
      readonly senhaAtual?: string;
    }
  | {
      readonly acao: 'redefinir' | 'ativar' | 'desativar' | 'excluir' | 'desbloquear';
      readonly usuario: string;
    };

/** Caminho do convite que o servidor devolve ao criar e ao redefinir: o token vai no fragmento (#t=), nunca na consulta. O painel compõe o endereço com `location.origin`. */
const CAMINHO_CONVITE = /^\/api\/convite\.php#t=[0-9a-f]{64}$/;

export interface ClienteApi {
  sessao(): Promise<RespostaSessao>;
  sair(): Promise<void>;
  trocarSenha(senhaAtual: string, senhaNova: string): Promise<void>;
  /** JSON cru: quem chama é obrigado a passar por validarConteudoRestrito. */
  obterConteudo(): Promise<unknown>;
  /** JSON cru da Júri (juri/conteudo.php): mesma sessão, sem senha; quem chama valida antes de usar. */
  obterConteudoJuri(): Promise<unknown>;
  listarUsuarios(): Promise<readonly UsuarioAdmin[]>;
  /** Estado da chave geral do aviso de novidades (EMN-F5): true quando o envio pode sair. */
  lerAvisoGeral(): Promise<boolean>;
  acaoUsuario(
    pedido: AcaoUsuario
  ): Promise<{ readonly convite?: string; readonly email?: EnvioDoEmail }>;
}

export function criarClienteApi(opcoes: OpcoesTransporte = {}): ClienteApi {
  const transporte = criarTransporte(opcoes);
  const { ler, enviar } = transporte;

  return {
    async sessao() {
      const c = await ler('sessao.php');
      return {
        autenticado: c.autenticado === true,
        ...(typeof c.usuario === 'string' ? { usuario: c.usuario } : {}),
        admin: c.admin === true,
        deveTrocarSenha: c.deveTrocarSenha === true
      };
    },
    async sair() {
      await enviar('sair.php', {});
      transporte.esquecerToken();
    },
    async trocarSenha(senhaAtual, senhaNova) {
      await enviar('trocar-senha.php', { senhaAtual, senhaNova });
    },
    async obterConteudo() {
      const c = await ler('conteudo.php');
      return c.conteudo;
    },
    async obterConteudoJuri() {
      const c = await ler('juri/conteudo.php');
      return c.conteudo;
    },
    async listarUsuarios() {
      const c = await ler('usuarios.php');
      if (!Array.isArray(c.usuarios)) throw new ErroDeApi(200, 'resposta-invalida');
      return c.usuarios as UsuarioAdmin[];
    },
    async lerAvisoGeral() {
      const c = await ler('usuarios.php');
      if (typeof c.avisosGeral !== 'boolean') throw new ErroDeApi(200, 'resposta-invalida');
      return c.avisosGeral;
    },
    async acaoUsuario(pedido) {
      const c = await enviar('usuarios.php', { ...pedido });
      if (c.email !== undefined && (typeof c.email !== 'string' || !ENVIOS_DO_EMAIL.has(c.email))) {
        throw new ErroDeApi(200, 'resposta-invalida');
      }
      const email = c.email as EnvioDoEmail | undefined;
      if (c.convite === undefined) return email === undefined ? {} : { email };
      if (typeof c.convite !== 'string' || !CAMINHO_CONVITE.test(c.convite)) {
        throw new ErroDeApi(200, 'resposta-invalida');
      }
      return { convite: c.convite, ...(email === undefined ? {} : { email }) };
    }
  };
}
