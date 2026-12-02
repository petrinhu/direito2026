import { expect, test } from '@playwright/test';
import { resetarPrivado } from './apoio/ambiente';
import { entrarNoApp } from './apoio/acoes';
import { CONTA_COMUM } from './apoio/constantes';

// EMN-F4: a pergunta única de novidades aparece depois do primeiro login, com a caixa marcada e alvo de 44 px.
// NÃO RODADO: exige build da worktree (dist), fora do escopo desta fatia. Rodar depois do build.
const LARGURAS = [360, 768, 1280];

test.beforeEach(() => resetarPrivado());

for (const largura of LARGURAS) {
  test(`pergunta de novidades em ${largura}px: caixa marcada e alvo de 44 px`, async ({ page }) => {
    await page.setViewportSize({ width: largura, height: 800 });
    await entrarNoApp(page, CONTA_COMUM);
    const caixa = page.getByRole('checkbox', { name: 'Receber as novidades do site por e-mail' });
    await expect(caixa).toBeChecked();
    // D1 (commit 4e2c0d9): a pergunta não rouba o foco nem rola a página ao montar.
    await expect(caixa).not.toBeFocused();
    expect(await page.evaluate(() => window.scrollY)).toBe(0);
    // Alcançável pelo teclado a partir do início, em número finito de Tab.
    await page.evaluate(() => (document.activeElement as HTMLElement | null)?.blur());
    let alcancou = false;
    for (let passo = 0; passo < 40 && !alcancou; passo++) {
      await page.keyboard.press('Tab');
      alcancou = await caixa.evaluate((el) => el === document.activeElement);
    }
    expect(alcancou).toBe(true);
    await expect(caixa).toBeFocused();
    const rotulo = await page.getByText('Receber as novidades do site por e-mail').boundingBox();
    expect(rotulo?.height ?? 0).toBeGreaterThanOrEqual(44);
  });
}
