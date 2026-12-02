/**
 * Monta e reinicia o ambiente SINTÉTICO do teste do portão: privado (contas, conteúdo, acervo
 * de imagens) e app (cópia do dist com manifesto por md5). Roda antes do php -S (subir.ts) e
 * antes de cada teste (resetarPrivado). Nada real entra aqui (L-28).
 *
 * O formato do manifesto é o que o portão lê (public/api/nucleo/portao.php, d26_portao_manifesto):
 * {"arquivos": {"<caminho>": {"tipo": "...", "bytes": n, "md5": "..."}}}. Não depende do
 * separar-pacote da F4.2, que ainda não existe no HEAD.
 */
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import {
  chmodSync,
  copyFileSync,
  existsSync,
  mkdirSync,
  readFileSync,
  readdirSync,
  rmSync,
  statSync,
  writeFileSync
} from 'node:fs';
import { dirname, extname, join, relative, sep } from 'node:path';
import { ambienteDaRaiz, RAIZ_DO_TESTE } from './isolamento';
import { conteudoRestritoFalso } from '../../unidade/apoio/conteudoRestritoFalso';
import { conteudoJuriFalso } from '../../unidade/apoio/conteudoJuriFalso';
import { deflateSync, crc32 } from 'node:zlib';
import {
  ALTURA_IMAGEM_SINTETICA,
  ID_IMAGEM_SINTETICA,
  LARGURA_IMAGEM_SINTETICA
} from './constantes';

/**
 * Raiz do ambiente de teste, uma por worktree (isolamento.ts). Só aceita caminho sob site-login-unico
 * (guarda do rmSync, L-53). E2E_PORTAO_AMBIENTE sobrescreve.
 */
export const AMBIENTE = process.env.E2E_PORTAO_AMBIENTE ?? ambienteDaRaiz(RAIZ_DO_TESTE);
export const PRIVADO = join(AMBIENTE, 'privado');
export const APP = join(AMBIENTE, 'app');
/** SMTP falso (EM-F1): conversas capturadas, uma por conexão, e o roteiro que o próximo falso vai seguir. */
export const PASTA_SMTP = join(AMBIENTE, 'smtp');
export const ROTEIRO_SMTP = join(PASTA_SMTP, 'roteiro.json');
/** Senha da caixa, SINTÉTICA: só existe para o envio não falhar antes de conectar (modo 600, sem quebra de linha). */
const SENHA_SMTP_SINTETICA = 'senha-smtp-sintetica-do-teste';
/** Login sintético do SMTP (EM-SMTP-APELIDO): vive em smtp.usuario, diferente do remetente do site. */
const LOGIN_SMTP_SINTETICO = 'caixa-dona@example.com';

/** Arquivos que vivem na webroot (public/), não no app: o portão nunca os lista no manifesto. */
const SO_WEBROOT = new Set([
  'sw.js',
  'robots.txt',
  'entrada.css',
  'convite.js',
  'icones/favicon.svg',
  'fontes/inter-400.woff2',
  'fontes/cormorant-garamond-700.woff2',
  'fontes/OFL.txt',
  '.htaccess'
]);

/** Tipos aceitos no manifesto. Extensão fora da lista reprova a montagem (fail-closed, como a F4.2). */
const TIPOS: Record<string, string> = {
  '.html': 'text/html; charset=utf-8',
  '.js': 'text/javascript; charset=utf-8',
  '.mjs': 'text/javascript; charset=utf-8',
  '.css': 'text/css; charset=utf-8',
  '.json': 'application/json; charset=utf-8',
  '.svg': 'image/svg+xml',
  '.png': 'image/png',
  '.jpg': 'image/jpeg',
  '.webp': 'image/webp',
  '.avif': 'image/avif',
  '.woff': 'font/woff',
  '.woff2': 'font/woff2',
  '.txt': 'text/plain; charset=utf-8',
  '.webmanifest': 'application/manifest+json; charset=utf-8'
};

/**
 * PNG sintético de cor única, do tamanho declarado no juri.json: a reserva de espaço só se
 * prova com uma imagem de altura real (a de 1x1 não moveria nada). Bytes inventados (L-28).
 */
function pngSintetico(largura: number, altura: number): Buffer {
  const trecho = (tipo: string, dados: Buffer): Buffer => {
    const cabeca = Buffer.alloc(8);
    cabeca.writeUInt32BE(dados.length, 0);
    cabeca.write(tipo, 4, 'ascii');
    const crc = Buffer.alloc(4);
    crc.writeUInt32BE(crc32(Buffer.concat([Buffer.from(tipo, 'ascii'), dados])) >>> 0, 0);
    return Buffer.concat([cabeca, dados, crc]);
  };
  const cabecalho = Buffer.alloc(13);
  cabecalho.writeUInt32BE(largura, 0);
  cabecalho.writeUInt32BE(altura, 4);
  cabecalho.set([8, 2, 0, 0, 0], 8);
  const linha = Buffer.alloc(1 + largura * 3, 0xc8);
  linha[0] = 0;
  const brutos = Buffer.concat(Array.from({ length: altura }, () => linha));
  return Buffer.concat([
    Buffer.from('89504e470d0a1a0a', 'hex'),
    trecho('IHDR', cabecalho),
    trecho('IDAT', deflateSync(brutos)),
    trecho('IEND', Buffer.alloc(0))
  ]);
}

const PNG_SINTETICO = pngSintetico(LARGURA_IMAGEM_SINTETICA, ALTURA_IMAGEM_SINTETICA);

/** juri.json válido e sintético: uma imagem, do índice do acervo, com as dimensões da foto. */
function juriSintetico(): unknown {
  const base = conteudoJuriFalso() as unknown as Record<string, unknown>;
  return {
    ...base,
    imagens: [
      {
        id: ID_IMAGEM_SINTETICA,
        legenda: 'Legenda sintética da imagem',
        fontes: ['Fonte sintética da imagem'],
        largura: LARGURA_IMAGEM_SINTETICA,
        altura: ALTURA_IMAGEM_SINTETICA
      }
    ]
  };
}

function garantirSeguro(caminho: string): void {
  if (!caminho.includes('site-login-unico')) {
    throw new Error('ambiente fora de site-login-unico: recusado (L-53)');
  }
}

function listarArquivos(raiz: string, atual = raiz, saida: string[] = []): string[] {
  for (const nome of readdirSync(atual)) {
    const caminho = join(atual, nome);
    if (statSync(caminho).isDirectory()) listarArquivos(raiz, caminho, saida);
    else saida.push(relative(raiz, caminho).split(sep).join('/'));
  }
  return saida;
}

/** Chave do app: relativa, sem "..", sem barra inicial. Os itens da webroot não entram. */
function ehDoApp(chave: string): boolean {
  if (chave.startsWith('api/') || SO_WEBROOT.has(chave)) return false;
  return true;
}

function tipoDe(chave: string): string {
  const tipo = TIPOS[extname(chave).toLowerCase()];
  if (tipo === undefined) throw new Error(`extensão fora da lista de tipos: ${chave}`);
  return tipo;
}

function md5(caminho: string): string {
  return createHash('md5').update(readFileSync(caminho)).digest('hex');
}

/** Copia o dist do app para APP/atual e grava o manifesto por md5. Falha se o dist não existir. */
function montarApp(dist: string): void {
  if (!existsSync(join(dist, 'index.html')))
    throw new Error('dist sem index.html: rode o build antes');
  const atual = join(APP, 'atual');
  mkdirSync(atual, { recursive: true, mode: 0o700 });
  const arquivos: Record<string, { tipo: string; bytes: number; md5: string }> = {};
  for (const chave of listarArquivos(dist)) {
    if (!ehDoApp(chave)) continue;
    const origem = join(dist, chave);
    const destino = join(atual, chave);
    mkdirSync(dirname(destino), { recursive: true });
    copyFileSync(origem, destino);
    arquivos[chave] = { tipo: tipoDe(chave), bytes: statSync(destino).size, md5: md5(destino) };
  }
  writeFileSync(join(atual, 'manifesto.json'), JSON.stringify({ versao: 'e2e-portao', arquivos }));
}

/** Semeia contas e limite zerado pelo PHP (hash Argon2id, mesmo formato do núcleo). */
export function semearContas(): void {
  execFileSync('php', [join(import.meta.dirname, 'semear.php'), PRIVADO], {
    stdio: 'pipe',
    timeout: 60_000
  });
}

/** Sessões de testes anteriores somem: cookie de outro teste não pode valer no seguinte. */
export function esvaziarSessoes(): void {
  const pasta = join(PRIVADO, 'sessoes');
  for (const nome of readdirSync(pasta)) rmSync(join(pasta, nome), { force: true });
}

/** Roteiro do SMTP falso (smtpFalso.php): vazio é o caminho feliz. Os testes de falha gravam as respostas que querem. */
export function definirRoteiroSmtp(roteiro: Record<string, unknown> = {}): void {
  writeFileSync(ROTEIRO_SMTP, JSON.stringify(roteiro));
}

/** Estado de um teste: contas novas, sessões vazias, limite zerado, SMTP falso com o roteiro feliz. */
export function resetarPrivado(): void {
  semearContas();
  esvaziarSessoes();
  definirRoteiroSmtp();
}

/** Monta o ambiente inteiro: privado com conteúdo sintético, imagem e app a partir do dist. */
export function prepararAmbiente(dist: string): void {
  garantirSeguro(AMBIENTE);
  rmSync(AMBIENTE, { recursive: true, force: true });
  mkdirSync(PRIVADO, { recursive: true, mode: 0o700 });
  semearContas();

  mkdirSync(PASTA_SMTP, { recursive: true, mode: 0o700 });
  definirRoteiroSmtp();
  const senhaSmtp = join(PRIVADO, 'smtp.senha');
  writeFileSync(senhaSmtp, SENHA_SMTP_SINTETICA);
  chmodSync(senhaSmtp, 0o600);
  const usuarioSmtp = join(PRIVADO, 'smtp.usuario');
  writeFileSync(usuarioSmtp, LOGIN_SMTP_SINTETICO);
  chmodSync(usuarioSmtp, 0o600);

  const conteudo = join(PRIVADO, 'conteudo');
  writeFileSync(join(conteudo, 'interdisciplinar.json'), JSON.stringify(conteudoRestritoFalso()));
  writeFileSync(join(conteudo, 'juri.json'), JSON.stringify(juriSintetico()));
  for (const arq of ['interdisciplinar.json', 'juri.json']) chmodSync(join(conteudo, arq), 0o600);

  const imagens = join(PRIVADO, 'imagens');
  writeFileSync(join(imagens, ID_IMAGEM_SINTETICA), PNG_SINTETICO);
  chmodSync(join(imagens, ID_IMAGEM_SINTETICA), 0o600);
  const acervo = {
    indice: [
      {
        id: ID_IMAGEM_SINTETICA,
        tipo: 'png',
        bytes: PNG_SINTETICO.length,
        sha256: createHash('sha256').update(PNG_SINTETICO).digest('hex')
      }
    ]
  };
  writeFileSync(join(PRIVADO, 'acervo.json'), JSON.stringify(acervo));
  chmodSync(join(PRIVADO, 'acervo.json'), 0o600);

  // NIST-SENHAS-PROIBIDAS: a lista vai ao privado, como o deploy a leva. Sem ela a troca de senha recusa tudo (fail secure).
  const listaSenhas = join(
    import.meta.dirname,
    '..',
    '..',
    '..',
    'servidor',
    'dados',
    'senhas-proibidas.txt'
  );
  copyFileSync(listaSenhas, join(PRIVADO, 'senhas-proibidas.txt'));
  chmodSync(join(PRIVADO, 'senhas-proibidas.txt'), 0o600);

  montarApp(dist);
  restaurarVersaoBase();
}

/** Versão do build sob teste: a do package.json da raiz (E2E_PORTAO_RAIZ ou a árvore de trabalho). */
export function versaoDoBuild(): string {
  const raiz = process.env.E2E_PORTAO_RAIZ ?? process.cwd();
  const pacote = JSON.parse(readFileSync(join(raiz, 'package.json'), 'utf8')) as {
    version: string;
  };
  return pacote.version;
}

/**
 * Grava APP/atual/versao.json e a entrada dele no manifesto. O portão só serve o que está no
 * manifesto, então sem a entrada o /versao.json dá 404 (sem informação).
 */
function gravarVersaoBruta(
  corpo: string,
  entrada: { tipo: string; bytes: number; md5: string }
): void {
  garantirSeguro(APP);
  const atual = join(APP, 'atual');
  writeFileSync(join(atual, 'versao.json'), corpo);
  const caminhoManifesto = join(atual, 'manifesto.json');
  const manifesto = JSON.parse(readFileSync(caminhoManifesto, 'utf8')) as {
    versao: string;
    arquivos: Record<string, { tipo: string; bytes: number; md5: string }>;
  };
  manifesto.arquivos['versao.json'] = entrada;
  writeFileSync(caminhoManifesto, JSON.stringify(manifesto));
}

/** Versão sintética (publicação simulada): grava o corpo e a entrada calculados aqui. */
function gravarVersaoPublicada(versao: string, historico: EntradaVersaoSintetica[]): void {
  const corpo = JSON.stringify({ versao, historico });
  gravarVersaoBruta(corpo, {
    tipo: 'application/json; charset=utf-8',
    bytes: Buffer.byteLength(corpo),
    md5: createHash('md5').update(corpo).digest('hex')
  });
}

/** Uma entrada do histórico de versões publicadas (formato de versao.json, separar-pacote). */
export interface EntradaVersaoSintetica {
  versao: string;
  novidades: string[];
}

/**
 * Estado base: o versao.json que o BUILD gravou (dist-pacote/app, pelo separar-pacote), com a
 * entrada do manifesto dele. A publicada é a do build, então a aba não mostra aviso. Roda antes e
 * depois de cada teste. Falha se o md5 do arquivo não bater com o manifesto do build.
 */
export function restaurarVersaoBase(): void {
  const pacote = join(process.env.E2E_PORTAO_RAIZ ?? process.cwd(), 'dist-pacote', 'app');
  const corpo = readFileSync(join(pacote, 'versao.json'), 'utf8');
  const manifesto = JSON.parse(readFileSync(join(pacote, 'manifesto.json'), 'utf8')) as {
    arquivos: Record<string, { tipo: string; bytes: number; md5: string }>;
  };
  const entrada = manifesto.arquivos['versao.json'];
  if (entrada === undefined) throw new Error('manifesto do build sem versao.json');
  const md5 = createHash('md5').update(corpo).digest('hex');
  if (md5 !== entrada.md5) throw new Error('versao.json do build não confere com o manifesto dele');
  gravarVersaoBruta(corpo, entrada);
}

/**
 * Simula uma publicação nova: a publicada passa a ser `versao`, com `novidades`, e o histórico
 * traz a versão do build logo atrás (o cliente para nela). Só texto sintético.
 */
export function publicarVersaoSintetica(versao: string, novidades: readonly string[]): void {
  gravarVersaoPublicada(versao, [
    { versao, novidades: [...novidades] },
    { versao: versaoDoBuild(), novidades: [] }
  ]);
}

/** Chave de um asset JS do app, para o teste de asset anônimo (sai do manifesto, não é fixa). */
export function chaveAssetJs(): string {
  const manifesto = JSON.parse(readFileSync(join(APP, 'atual', 'manifesto.json'), 'utf8')) as {
    arquivos: Record<string, unknown>;
  };
  const chave = Object.keys(manifesto.arquivos).find(
    (k) => k.startsWith('assets/') && k.endsWith('.js')
  );
  if (chave === undefined) throw new Error('manifesto sem asset JS');
  return chave;
}
