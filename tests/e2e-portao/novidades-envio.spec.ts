import { execFileSync } from 'node:child_process';
import { readFileSync, rmSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { expect, test, type Browser, type BrowserContext, type Page } from '@playwright/test';
import { AMBIENTE, PRIVADO, resetarPrivado } from './apoio/ambiente';
import { entrarNoApp } from './apoio/acoes';
import { CONTA_ADMIN, CONTA_COMUM, ORIGEM, PORTA_SMTP } from './apoio/constantes';
import { type EmailCapturado, emailsDesde, marcarCapturas } from './apoio/emailsCapturados';

// EMN-F7b: fluxo completo do aviso de novidades numa caixa só, com o SMTP falso da suíte (PORTA_SMTP, repasse).
// Painel liga a chave geral, aluno responde a pergunta, CLI faz --simular e --enviar (com --smtp-local, só loopback),
// aluno sai pelo link do e-mail, o envio seguinte não o alcança (controle: o admin recebe), a chave geral desligada
// manda zero, e religar quem saiu exige a confirmação "o aluno pediu". Só domínio de teste do site (nunca real).

const RAIZ = process.env.E2E_PORTAO_RAIZ ?? process.cwd();
const CLI = join(RAIZ, 'servidor', 'cli', 'avisar-novidades.php');
const EMAIL_ADMIN = 'admin-sintetico@teste.drpetrus.top';
const EMAIL_ALUNO = 'comum-sintetico@teste.drpetrus.top';
const ARQUIVO_GERAL = join(PRIVADO, 'avisos-novidades.json');
const PASTA_ENVIOS = join(PRIVADO, 'envios-novidades');
const ARQUIVO_CHAVE = join(PRIVADO, 'novidades.chave');
const ARQUIVO_CONTAGENS = join(PRIVADO, 'novidades-contagens.jsonl');
const LINHA_PRIVACIDADE =
  'Como o site cuida dos seus dados:\nhttps://direito2026.drpetrus.top/api/privacidade.php';
const ROTULO_PERGUNTA = 'Receber as novidades do site por e-mail';
const TEXTO_SAIU = 'Pronto. Você não vai mais receber os avisos de novidades por e-mail.';
const BOTAO_SAIR = 'Não receber mais estes avisos';

interface ContaCrua {
  readonly usuario: string;
  readonly avisoNovidades?: boolean;
  readonly avisoPerguntadoEm?: string;
  readonly email?: string;
}

function garantirAmbienteSeguro(): void {
  if (!AMBIENTE.includes('site-login-unico'))
    throw new Error('ambiente fora de site-login-unico: recusado (L-53)');
}

function contaNoPrivado(login: string): ContaCrua {
  const dados = JSON.parse(readFileSync(join(PRIVADO, 'usuarios.json'), 'utf8')) as {
    usuarios: ContaCrua[];
  };
  const conta = dados.usuarios.find((c) => c.usuario === login);
  if (conta === undefined) throw new Error(`conta ${login} ausente no privado`);
  return conta;
}

/** Regra da F1: campo ausente vale ligado. */
function avisoLigado(login: string): boolean {
  return contaNoPrivado(login).avisoNovidades ?? true;
}

/** Os dois e-mails de teste entram nas contas do privado sintético; não há e-mail real neste fluxo. */
function semearEmails(): void {
  garantirAmbienteSeguro();
  const arquivo = join(PRIVADO, 'usuarios.json');
  const dados = JSON.parse(readFileSync(arquivo, 'utf8')) as {
    usuarios: Array<Record<string, unknown>>;
  };
  for (const c of dados.usuarios) {
    if (c.usuario === CONTA_ADMIN.usuario) c.email = EMAIL_ADMIN;
    if (c.usuario === CONTA_COMUM.usuario) c.email = EMAIL_ALUNO;
  }
  writeFileSync(arquivo, JSON.stringify(dados), { mode: 0o600 });
}

/** Zera o estado do aviso (chave geral, chave do token, registros de envio), sob a guarda do ambiente. */
function zerarAviso(): void {
  garantirAmbienteSeguro();
  // contagens: a CLI grava uma linha por envio; sem zerar, a guarda do I-3 (chave ausente com rastro) recusa no 2º projeto
  for (const alvo of [ARQUIVO_GERAL, ARQUIVO_CHAVE, ARQUIVO_CONTAGENS])
    rmSync(alvo, { force: true });
  rmSync(PASTA_ENVIOS, { recursive: true, force: true });
}

/** Versão no ar, em arquivo dentro do ambiente sintético: o CLI lê o versao.json que recebe. */
function versaoNoAr(numero: number): string {
  garantirAmbienteSeguro();
  const caminho = join(AMBIENTE, `versao-envio-${numero}.json`);
  const versao = `9.${numero}.0-teste`;
  writeFileSync(
    caminho,
    JSON.stringify({ versao, historico: [{ versao, novidades: ['Novidade sintética do teste.'] }] })
  );
  return caminho;
}

/** Roda a CLI no privado sintético. Lança se a CLI sair com código diferente de zero. */
function cli(args: string[]): string {
  // I-1: --smtp-local só roda com D26_E2E=1 e com o marcador do privado sintético (o CLI recusa sem os dois).
  garantirAmbienteSeguro();
  writeFileSync(join(PRIVADO, 'e2e-sintetico.marcador'), 'sintetico\n');
  return execFileSync('php', [CLI, PRIVADO, ...args], {
    encoding: 'utf8',
    stdio: 'pipe',
    env: { ...process.env, D26_E2E: '1' }
  });
}

/** Saída da CLI em que o envio falha: devolve o código de saída, sem lançar. */
function cliCodigo(args: string[]): number {
  try {
    cli(args);
    return 0;
  } catch (erro) {
    return (erro as { status?: number }).status ?? -1;
  }
}

function hashDoSimular(saida: string): string {
  const achado = /^hash: ([0-9a-f]{64})$/m.exec(saida);
  if (achado === null) throw new Error('--simular sem hash');
  return achado[1]!;
}

/** Caminho do link de sair do e-mail (o link traz a origem de produção; o teste navega só o caminho local). */
function caminhoDeSair(corpo: string): string | undefined {
  const origem = 'https://direito2026\\.drpetrus\\.top';
  return new RegExp(`${origem}(/api/novidades-parar\\.php\\?\\S+)`).exec(corpo)?.[1];
}

async function novaPagina(navegador: Browser): Promise<{ contexto: BrowserContext; page: Page }> {
  const contexto = await navegador.newContext({ baseURL: ORIGEM });
  return { contexto, page: await contexto.newPage() };
}

/** A pergunta única aparece depois do login com a caixa marcada; o aluno ou o admin confirma (mantém ligado). */
async function responderPergunta(page: Page): Promise<void> {
  await expect(page.getByRole('checkbox', { name: ROTULO_PERGUNTA })).toBeChecked();
  await page.getByRole('button', { name: 'Confirmar', exact: true }).click();
  await expect(page.getByRole('checkbox', { name: ROTULO_PERGUNTA })).toHaveCount(0);
}

/** Linha do painel de uma conta, pelo nome que o painel mostra. */
function linhaDaConta(page: Page, login: string) {
  return page.locator('tr').filter({ has: page.locator(`span[id$="-nome-${login}"]`) });
}

async function estadoDaChaveGeral(page: Page, esperado: 'ligado' | 'desligado'): Promise<void> {
  await expect(page.locator('[id$="-avisos-estado"] strong')).toHaveText(esperado);
}

test.beforeEach(() => {
  resetarPrivado();
  zerarAviso();
  semearEmails();
});

test.setTimeout(300_000);

test('aviso de novidades ponta a ponta: liga, responde, envia, sai pelo link, não recebe no envio seguinte, religa só com confirmação', async ({
  browser
}) => {
  const adm = await novaPagina(browser);
  const alu = await novaPagina(browser);
  const versao1 = versaoNoAr(1);
  const versao2 = versaoNoAr(2);
  const versao3 = versaoNoAr(3);
  const versao4 = versaoNoAr(4);

  await test.step('a página de privacidade no ar não tem marcador sem preencher', async () => {
    const resposta = await adm.page.request.get(`${ORIGEM}/api/privacidade.php`);
    expect(resposta.status()).toBe(200);
    expect(await resposta.text()).not.toMatch(/\{(NOME|CONTATO|DATA|PAÍS|PRAZO[^}]*)\}/);
  });

  await test.step('o admin liga a chave geral no painel', async () => {
    await entrarNoApp(adm.page, CONTA_ADMIN);
    await responderPergunta(adm.page);
    await adm.page.goto('/usuarios');
    await estadoDaChaveGeral(adm.page, 'desligado');
    await adm.page.getByRole('button', { name: 'Ligar o aviso geral' }).click();
    await estadoDaChaveGeral(adm.page, 'ligado');
    expect(JSON.parse(readFileSync(ARQUIVO_GERAL, 'utf8'))).toEqual({ ligado: true });
  });

  await test.step('o aluno responde a pergunta depois do login', async () => {
    await entrarNoApp(alu.page, CONTA_COMUM);
    await responderPergunta(alu.page);
    expect(avisoLigado(CONTA_COMUM.usuario)).toBe(true);
    expect(contaNoPrivado(CONTA_COMUM.usuario).avisoPerguntadoEm).toBeDefined();
  });

  await test.step('--simular não conecta e mostra o hash', async () => {
    const antes = marcarCapturas();
    const hash = hashDoSimular(cli(['--versao=' + versao1, '--simular']));
    expect(hash).toMatch(/^[0-9a-f]{64}$/);
    expect(emailsDesde(antes)).toHaveLength(0);
  });

  let caminhoSair = '';
  let hashDoEnvioCompleto = '';
  await test.step('--enviar --somente-admin entrega 1 e-mail ao admin, com privacidade e List-Unsubscribe', async () => {
    const hash = hashDoSimular(cli(['--versao=' + versao1, '--simular', '--somente-admin']));
    const antes = marcarCapturas();
    cli([
      '--versao=' + versao1,
      '--enviar',
      '--confirmar=' + hash,
      '--somente-admin',
      '--smtp-local=' + PORTA_SMTP
    ]);
    const enviados: EmailCapturado[] = emailsDesde(antes);
    expect(enviados).toHaveLength(1);
    const [unico] = enviados;
    expect(unico!.destinatario).toBe(EMAIL_ADMIN);
    expect(unico!.corpo).toContain(LINHA_PRIVACIDADE);
    expect(unico!.cabecalhos).toMatch(
      /^List-Unsubscribe: <https:\/\/direito2026\.drpetrus\.top\/api\/novidades-parar\.php\?/m
    );
    expect(unico!.cabecalhos).toMatch(/^List-Unsubscribe-Post: List-Unsubscribe=One-Click/m);
  });

  await test.step('o envio completo leva o link de sair ao aluno', async () => {
    const hash = hashDoSimular(cli(['--versao=' + versao2, '--simular']));
    hashDoEnvioCompleto = hash;
    const antes = marcarCapturas();
    cli(['--versao=' + versao2, '--enviar', '--confirmar=' + hash, '--smtp-local=' + PORTA_SMTP]);
    const doAluno = emailsDesde(antes).find((e) => e.destinatario === EMAIL_ALUNO);
    expect(doAluno).toBeDefined();
    caminhoSair = caminhoDeSair(doAluno!.corpo) ?? '';
    expect(caminhoSair).not.toBe('');
  });

  await test.step('o aluno clica no link de sair e a conta desliga', async () => {
    await alu.page.goto(caminhoSair);
    await alu.page.getByRole('button', { name: BOTAO_SAIR }).click();
    await expect(alu.page.getByRole('status')).toHaveText(TEXTO_SAIU);
    expect(avisoLigado(CONTA_COMUM.usuario)).toBe(false);
  });

  await test.step('o envio seguinte não alcança o aluno, e o admin recebe (controle)', async () => {
    const hash = hashDoSimular(cli(['--versao=' + versao3, '--simular']));
    const antes = marcarCapturas();
    cli(['--versao=' + versao3, '--enviar', '--confirmar=' + hash, '--smtp-local=' + PORTA_SMTP]);
    const enviados = emailsDesde(antes);
    expect(enviados.filter((e) => e.destinatario === EMAIL_ALUNO)).toHaveLength(0);
    expect(enviados.filter((e) => e.destinatario === EMAIL_ADMIN)).toHaveLength(1);
    expect(hash).not.toBe(hashDoEnvioCompleto);
  });

  await test.step('com a chave geral desligada, nenhum e-mail sai', async () => {
    await adm.page.goto('/usuarios');
    await adm.page.getByRole('button', { name: 'Desligar o aviso geral' }).click();
    await estadoDaChaveGeral(adm.page, 'desligado');
    const hash = hashDoSimular(cli(['--versao=' + versao4, '--simular']));
    const antes = marcarCapturas();
    expect(
      cliCodigo([
        '--versao=' + versao4,
        '--enviar',
        '--confirmar=' + hash,
        '--smtp-local=' + PORTA_SMTP
      ])
    ).not.toBe(0);
    expect(emailsDesde(antes)).toHaveLength(0);
  });

  await test.step('o painel mostra a conta do aluno desligada e só religa com a confirmação', async () => {
    await adm.page.goto('/usuarios');
    const linha = linhaDaConta(adm.page, CONTA_COMUM.usuario);
    await expect(linha).toContainText('Sem avisos de novidades');
    await linha.locator('button[data-acao="avisos-ligar"]').click();
    const alerta = adm.page.getByRole('alertdialog');
    await expect(alerta).toContainText('O aluno pediu para voltar a receber?');
    expect(avisoLigado(CONTA_COMUM.usuario)).toBe(false);

    await alerta.locator('button[data-acao="cancelar-avisos-ligar"]').click();
    await expect(adm.page.getByRole('alertdialog')).toHaveCount(0);
    expect(avisoLigado(CONTA_COMUM.usuario)).toBe(false);

    await linha.locator('button[data-acao="avisos-ligar"]').click();
    await adm.page
      .getByRole('alertdialog')
      .locator('button[data-acao="confirmar-avisos-ligar"]')
      .click();
    await expect.poll(() => avisoLigado(CONTA_COMUM.usuario)).toBe(true);
  });

  await adm.contexto.close();
  await alu.contexto.close();
});
