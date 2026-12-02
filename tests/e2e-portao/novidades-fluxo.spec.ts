import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { URLSearchParams } from 'node:url';
import { expect, test, type Page } from '@playwright/test';
import { PRIVADO, resetarPrivado } from './apoio/ambiente';
import { entrarNoApp } from './apoio/acoes';
import { CONTA_ANA_PAULA, CONTA_COMUM } from './apoio/constantes';

// EMN-F7a: fluxo de descadastro do aviso de novidades, ponta a ponta no portão (privado e app sintéticos).
// /conta tem formulário de senha, então o login entra pela raiz (esperarApp) e depois abre /conta com a sessão.
// Cobre o link válido, o link inválido, a chave em /conta depois de sair pelo link e o one-click sem cookie.
// O token sai da própria d26_novidades_token, pelo apoio/tokenNovidades.php, como fazem os testes PHP.

const PAGINA_DESCADASTRO = '/api/novidades-parar.php';
const TEXTO_FEITO = 'Pronto. Você não vai mais receber os avisos de novidades por e-mail.';
const TEXTO_INVALIDO = 'Este link não é válido.';
const BOTAO_DESCADASTRO = 'Não receber mais estes avisos';
const ROTULO_CONTA = 'Receber as novidades do site por e-mail';
const ROTULO_PERGUNTA = 'Receber as novidades do site por e-mail';

interface ContaCrua {
  readonly usuario: string;
  readonly uid: string;
  readonly avisoNovidades?: boolean;
  readonly avisoPerguntadoEm?: string;
}

/** Conta crua do privado, sem validação: lê o campo como está gravado. */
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

/** Token da conta, gerado pela d26_novidades_token (apoio/tokenNovidades.php). */
function tokenDaConta(login: string): string {
  return execFileSync(
    'php',
    [join(import.meta.dirname, 'apoio', 'tokenNovidades.php'), PRIVADO, login],
    {
      stdio: 'pipe'
    }
  )
    .toString()
    .trim();
}

/** Caminho do link de descadastro, com uid e token na query, como o link do e-mail. */
function linkDeDescadastro(login: string, token = tokenDaConta(login)): string {
  return `${PAGINA_DESCADASTRO}?${new URLSearchParams({ uid: contaNoPrivado(login).uid, token })}`;
}

/** Troca o último caractere do MAC do token: um token da mesma forma, mas que não confere. */
function tokenAdulterado(token: string): string {
  const ultimo = token[token.length - 1];
  return token.slice(0, -1) + (ultimo === '0' ? '1' : '0');
}

/** Abre o link e envia o botão da tela de descadastro, esperando a resposta do POST. */
async function descadastrarPeloLink(page: Page, link: string): Promise<number> {
  await page.goto(link);
  const resposta = page.waitForResponse(
    (r) => r.request().method() === 'POST' && r.url().includes('novidades-parar.php')
  );
  await page.getByRole('button', { name: BOTAO_DESCADASTRO }).click();
  return (await resposta).status();
}

test.beforeEach(() => resetarPrivado());

test('link de descadastro válido desliga o aviso e mostra a confirmação', async ({ page }) => {
  const login = CONTA_COMUM.usuario;
  expect(avisoLigado(login)).toBe(true);

  const status = await descadastrarPeloLink(page, linkDeDescadastro(login));

  expect(status).toBe(200);
  await expect(page.getByRole('status')).toHaveText(TEXTO_FEITO);
  expect(avisoLigado(login)).toBe(false);
});

test('link inválido mostra a frase de link inválido e não muda a preferência', async ({ page }) => {
  const login = CONTA_COMUM.usuario;
  const tokenErrado = tokenAdulterado(tokenDaConta(login));
  expect(avisoLigado(login)).toBe(true);

  const status = await descadastrarPeloLink(page, linkDeDescadastro(login, tokenErrado));

  expect(status).toBe(400);
  await expect(page.getByRole('status')).toHaveText(TEXTO_INVALIDO);
  expect(avisoLigado(login)).toBe(true);
});

test('depois de sair pelo link, /conta mostra a chave desligada e a pergunta pós-login não aparece', async ({
  page
}) => {
  const login = CONTA_COMUM.usuario;
  await descadastrarPeloLink(page, linkDeDescadastro(login));
  expect(avisoLigado(login)).toBe(false);

  await entrarNoApp(page, CONTA_COMUM);
  await page.goto('/conta');

  // A tela só monta a caixa depois de ler a conta ("Carregando…" antes), então a asserção espera o estado real.
  await expect(page.getByRole('checkbox', { name: ROTULO_CONTA })).not.toBeChecked();
  // A pergunta é decidida pelo mesmo login. Quem saiu pelo link recebe a marca "pergunta respondida" sem a tela:
  // espera a marca (sinal de que o componente rodou) antes de afirmar que a pergunta não apareceu.
  await expect.poll(() => contaNoPrivado(login).avisoPerguntadoEm !== undefined).toBe(true);
  await expect(page.getByRole('checkbox', { name: ROTULO_PERGUNTA })).toHaveCount(0);
  expect(avisoLigado(login)).toBe(false);
});

test('controle: conta que não saiu vê a chave ligada e a pergunta pós-login', async ({ page }) => {
  // Prova que a asserção de "não aparece" do teste anterior não é vazia: a mesma tela, sem descadastro.
  await entrarNoApp(page, CONTA_ANA_PAULA);
  await page.goto('/conta');

  await expect(page.getByRole('checkbox', { name: ROTULO_CONTA })).toBeChecked();
  await expect(page.getByRole('checkbox', { name: ROTULO_PERGUNTA })).toBeVisible();
});

test('POST de descadastro sem cookie de sessão (one-click, RFC 8058) desliga o aviso', async ({
  request
}) => {
  const login = CONTA_COMUM.usuario;
  const link = linkDeDescadastro(login);
  expect(avisoLigado(login)).toBe(true);

  const resposta = await request.post(link, { form: { 'List-Unsubscribe': 'One-Click' } });

  expect(resposta.status()).toBe(200);
  expect(await resposta.text()).toContain(TEXTO_FEITO);
  expect(resposta.headers()['set-cookie']).toBeUndefined();
  expect(avisoLigado(login)).toBe(false);
});
