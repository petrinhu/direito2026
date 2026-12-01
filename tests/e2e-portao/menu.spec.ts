import { expect, test, type Locator, type Page } from '@playwright/test';
import { resetarPrivado } from './apoio/ambiente';
import { entrarNoApp } from './apoio/acoes';
import { CONTA_ADMIN, CONTA_COMUM } from './apoio/constantes';

test.beforeEach(() => resetarPrivado());

test('administrador vê Gerenciar usuários, Trocar senha e Sair no menu', async ({ page }) => {
  await entrarNoApp(page, CONTA_ADMIN, '/');
  await expect(page.getByRole('link', { name: 'Gerenciar usuários' })).toBeVisible();
  await expect(page.getByRole('link', { name: 'Trocar senha' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Sair' })).toBeVisible();
});

test('usuário comum vê Trocar senha e Sair, e não vê Gerenciar usuários', async ({ page }) => {
  await entrarNoApp(page, CONTA_COMUM, '/');
  await expect(page.getByRole('link', { name: 'Trocar senha' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Sair' })).toBeVisible();
  await expect(page.getByRole('link', { name: 'Gerenciar usuários' })).toHaveCount(0);
});

/**
 * Começo do conteúdo de um item: a borda esquerda da caixa mais padding e borda. Calendário
 * (ícone) e os itens do bloco da conta (texto) têm de começar na mesma coluna (QA F5.1, 8.6).
 */
async function inicioDoConteudo(alvo: Locator): Promise<number> {
  return alvo.evaluate((el) => {
    const estilo = getComputedStyle(el);
    return (
      el.getBoundingClientRect().left +
      parseFloat(estilo.paddingLeft) +
      parseFloat(estilo.borderLeftWidth)
    );
  });
}

test('os itens do bloco da conta começam na mesma coluna do Calendário, a 1280', async ({
  page
}) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  await entrarNoApp(page, CONTA_ADMIN, '/');
  const calendario = await inicioDoConteudo(page.locator('.menu-curriculo__calendario'));
  for (const alvo of [
    page.getByRole('link', { name: 'Gerenciar usuários' }),
    page.getByRole('link', { name: 'Trocar senha' }),
    page.getByRole('button', { name: 'Sair' })
  ]) {
    const inicio = await inicioDoConteudo(alvo);
    expect(Math.abs(inicio - calendario), 'recuo do item do bloco da conta').toBeLessThanOrEqual(1);
  }
});

/**
 * Foco do teclado no menu (WCAG 2.1.2, sem armadilha). No desktop a gaveta é a barra lateral
 * fixa: o Tab a partir do último item tem de chegar ao conteúdo, não ficar preso no menu.
 */
const BOTAO_GAVETA = 'Abrir menu do currículo';

/** Focáveis visíveis da gaveta, em ordem de Tab (o botão "Fechar menu" some acima de 880 px). */
function focaveisVisiveisDaGaveta(page: Page): Locator {
  return page.locator(
    '#gaveta-do-curriculo a[href]:visible, #gaveta-do-curriculo button:not([disabled]):visible'
  );
}

test('a 1280 px, Tab a partir de "Sair" leva o foco para fora do menu', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  await entrarNoApp(page, CONTA_COMUM, '/');
  await page.getByRole('button', { name: 'Sair' }).focus();
  await page.keyboard.press('Tab');
  const dentroDoMenu = await page.evaluate(
    () => document.getElementById('gaveta-do-curriculo')?.contains(document.activeElement) ?? false
  );
  expect(dentroDoMenu, 'o foco ficou preso no menu depois de Sair').toBe(false);
});

test('a 1280 px, Shift+Tab a partir do primeiro item visível sai do menu para trás', async ({
  page
}) => {
  await page.setViewportSize({ width: 1280, height: 800 });
  await entrarNoApp(page, CONTA_COMUM, '/');
  await focaveisVisiveisDaGaveta(page).first().focus();
  await page.keyboard.press('Shift+Tab');
  const dentroDoMenu = await page.evaluate(
    () => document.getElementById('gaveta-do-curriculo')?.contains(document.activeElement) ?? false
  );
  expect(dentroDoMenu, 'o Shift+Tab do primeiro item ficou no menu').toBe(false);
});

test('a 360 px, com a gaveta aberta, a armadilha segue: Tab e Shift+Tab dão a volta, Escape fecha', async ({
  page
}) => {
  await page.setViewportSize({ width: 360, height: 800 });
  await entrarNoApp(page, CONTA_ADMIN, '/');
  const botao = page.getByRole('button', { name: BOTAO_GAVETA });
  if ((await botao.getAttribute('aria-expanded')) !== 'true') await botao.click();

  const primeiro = page.getByRole('button', { name: 'Fechar menu' });
  const ultimo = page.getByRole('button', { name: 'Sair' });
  await expect(primeiro).toBeVisible();

  await ultimo.focus();
  await page.keyboard.press('Tab');
  await expect(primeiro, 'Tab a partir do último tem de voltar ao primeiro visível').toBeFocused();

  await page.keyboard.press('Shift+Tab');
  await expect(ultimo, 'Shift+Tab a partir do primeiro tem de ir ao último').toBeFocused();

  await page.keyboard.press('Escape');
  await expect(botao).toHaveAttribute('aria-expanded', 'false');
});

test('abrir a gaveta a 360 px e redimensionar para 1280 px fecha a gaveta e solta o Tab', async ({
  page
}) => {
  await page.setViewportSize({ width: 360, height: 800 });
  await entrarNoApp(page, CONTA_ADMIN, '/');
  await page.getByRole('button', { name: BOTAO_GAVETA }).click();
  await expect(page.getByRole('button', { name: 'Fechar menu' })).toBeVisible();

  await page.setViewportSize({ width: 1280, height: 800 });

  await expect(page.locator('.layout-base__sobreposicao')).toHaveCount(0);
  await expect(page.locator('#gaveta-do-curriculo')).not.toHaveClass(
    /layout-base__gaveta--aberta/
  );
  await expect(page.locator('.barra-topo__botao-gaveta')).toHaveAttribute('aria-expanded', 'false');

  await page.getByRole('button', { name: 'Sair' }).focus();
  await page.keyboard.press('Tab');
  const dentroDoMenu = await page.evaluate(
    () => document.getElementById('gaveta-do-curriculo')?.contains(document.activeElement) ?? false
  );
  expect(dentroDoMenu, 'o foco ficou preso no menu depois de Sair').toBe(false);
});
