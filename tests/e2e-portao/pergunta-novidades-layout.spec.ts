import { expect, test, type Page } from '@playwright/test';
import { resetarPrivado } from './apoio/ambiente';
import { entrarNoApp } from './apoio/acoes';
import { CONTA_ANA_PAULA } from './apoio/constantes';

// EMN G1: a pergunta pós-login é um bloco do fluxo do <main>, nunca uma faixa fixa por cima da página.
// Uma faixa fixa cobre a barra, o menu e o foco (WCAG 2.4.11), então o teste mede a caixa real contra
// cada elemento focável que ficou fora dela.

const BLOCO_PERGUNTA = '.aviso-novidades';
const CAIXA_PERGUNTA = '#aviso-novidades-caixa';
const CHAVE_MODO_ADAPTADO = 'caderno-direito:v1:modo-adaptado';

test.beforeEach(() => resetarPrivado());

/** Elementos focáveis, fora da pergunta, que a caixa da pergunta cobre (retângulos sobrepostos). */
async function focaveisCobertos(page: Page): Promise<string[]> {
  return page.evaluate((seletorBloco) => {
    const bloco = document.querySelector<HTMLElement>(seletorBloco);
    if (bloco === null) throw new Error('bloco da pergunta ausente');
    const caixa = bloco.getBoundingClientRect();
    const focaveis = document.querySelectorAll<HTMLElement>(
      'a[href], button, input, select, textarea, [tabindex]:not([tabindex="-1"])'
    );
    const cobertos: string[] = [];
    for (const el of focaveis) {
      if (bloco.contains(el) || el.getClientRects().length === 0) continue;
      const r = el.getBoundingClientRect();
      const cruza =
        r.left < caixa.right &&
        r.right > caixa.left &&
        r.top < caixa.bottom &&
        r.bottom > caixa.top;
      if (cruza) cobertos.push(el.outerHTML.slice(0, 120));
    }
    return cobertos;
  }, BLOCO_PERGUNTA);
}

for (const largura of [360, 1280]) {
  for (const ampliada of [false, true]) {
    const modo = ampliada ? 'Leitura ampliada' : 'normal';

    test(`a pergunta é bloco do conteúdo e não cobre nenhum focável a ${largura} px (${modo})`, async ({
      page
    }) => {
      if (ampliada) {
        await page.addInitScript(
          (chave) => localStorage.setItem(chave, 'true'),
          CHAVE_MODO_ADAPTADO
        );
      }
      await page.setViewportSize({ width: largura, height: 740 });
      await entrarNoApp(page, CONTA_ANA_PAULA);
      await expect(page.locator(CAIXA_PERGUNTA)).toBeVisible();
      await page.evaluate(() => window.scrollTo(0, 0));

      const posicao = await page.locator(BLOCO_PERGUNTA).evaluate((el) => ({
        dentroDoMain: el.closest('#conteudo-principal') !== null,
        position: getComputedStyle(el).position
      }));

      expect(posicao.dentroDoMain, 'a pergunta fica dentro do <main>').toBe(true);
      expect(posicao.position, 'a pergunta não é fixa nem sticky').not.toMatch(/fixed|sticky/);
      expect(await focaveisCobertos(page), 'focáveis cobertos pela pergunta').toEqual([]);
    });
  }
}
