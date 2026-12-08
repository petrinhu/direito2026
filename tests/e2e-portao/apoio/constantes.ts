/**
 * Constantes do teste de ponta a ponta do portão (plano do CTO do login único, seção 7.4).
 * Tudo aqui é SINTÉTICO (L-28): logins, senhas, id de imagem e conteúdo são inventados.
 */
import { RAIZ_DO_TESTE, resolverPorta } from './isolamento';

/**
 * Porta do php -S de teste, derivada da raiz (isolamento.ts): duas worktrees não disputam a mesma.
 * E2E_PORTAO_PORTA sobrescreve. Fora da 4173 (estudo), 4273 (firefox), 4751 (e2e-ar) e 8731 (matador).
 */
export const PORTA = resolverPorta(RAIZ_DO_TESTE, process.env.E2E_PORTAO_PORTA);

/**
 * Porta de loopback do repasse ao SMTP falso (EM-F1): a par da PORTA, então é a seguinte. O php -S sobe uma
 * vez e lê D26_SMTP_TESTE do ambiente; o repasse (smtpRepasse.ts) escuta nela e sobe um falso novo por conexão.
 */
export const PORTA_SMTP = PORTA + 1;

/** Origem do app: o domínio que o teste usa como "o site" (T8: cookie __Host- só em origem segura). */
export const ORIGEM = `http://localhost:${PORTA}`;

/**
 * Origem de outro site (127.0.0.1 não é o mesmo site que localhost): é dela que sai o clique
 * do link externo. Com cookie SameSite=Strict, a navegação vinda daqui não leva a sessão.
 */
export const ORIGEM_EXTERNA = `http://127.0.0.1:${PORTA}`;

/** Remetente e origem que o servidor usa nos e-mails (D26_ORIGEM, nucleo/config.php): o e-mail carrega o domínio de produção. */
export const REMETENTE_DO_SITE = 'nao-responda@drpetrus.top';
export const ORIGEM_NO_EMAIL = 'https://direito2026.drpetrus.top';

/** Frase do líder: verbatim em toda falha de entrada. Não alterar (login.php, D26_FRASE_RECUSA). */
export const FRASE_RECUSA = 'Site exclusivo para público seleto!';

/** Contas sintéticas. Espelho de tests/e2e-portao/apoio/semear.php: mudar um sem o outro reprova. */
export const CONTA_ADMIN = { usuario: 'admin-sintetico', senha: 'senha-sintetica-admin-1' };
export const CONTA_COMUM = { usuario: 'comum-sintetico', senha: 'senha-sintetica-comum-1' };
export const CONTA_TROCA = { usuario: 'troca-sintetica', senha: 'senha-provisoria-1234' };
/** Login com ponto (nome composto do aviso de versão: "ana.paula" vira "Ana Paula", ratificado 46c). Espelho de semear.php. */
export const CONTA_ANA_PAULA = { usuario: 'ana.paula', senha: 'senha-sintetica-ana-1' };
/** Senha nova usada só na troca de senha de CONTA_TROCA (15 caracteres ou mais, D3). */
export const SENHA_NOVA_TROCA = 'senha-nova-sintetica-99';

/** Destinos do app usados nos casos. Interdisciplinar e Júri são as duas cadeiras restritas. */
export const DESTINO_INTERDISCIPLINAR = '/p/p1/interdisciplinar';
export const DESTINO_JURI = '/p/p1/juri-simulado';

/** Id de imagem sintética da Júri: 32 hex, como o formato do índice (imagem.php). */
export const ID_IMAGEM_SINTETICA = '0123456789abcdef0123456789abcdef';

/** Dimensões da imagem sintética da Júri: o juri.json as declara para o espaço reservado (IMG-CLS-RESERVA). */
export const LARGURA_IMAGEM_SINTETICA = 1200;
export const ALTURA_IMAGEM_SINTETICA = 800;

/** Trecho do conteúdo sintético do Interdisciplinar (conteudoRestritoFalso), para provar que chegou. */
export const TRECHO_CONTEUDO_INTERDISCIPLINAR = 'Bloco fictício 1';

/** Pasta das capturas de tela (L-13): a observação visual é lida por quem fechou a fatia. */
export const PASTA_CAPTURAS = process.env.E2E_PORTAO_CAPTURAS ?? '/var/tmp/site-login-unico/f44';
