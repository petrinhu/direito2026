import { expect, test, type Page } from '@playwright/test';
import { resetarPrivado } from './apoio/ambiente';
import { entrarNoApp } from './apoio/acoes';
import { CONTA_COMUM, DESTINO_JURI } from './apoio/constantes';

/**
 * Reserva de espaço da imagem da Júri (IMG-CLS-RESERVA, medida LU-F3.4-N4).
 *
 * A asserção principal é determinística: a resposta da imagem fica SEGURADA. Com ela segurada,
 * a altura do img já é a final (reservada pela proporção, com width e height). Depois que a
 * resposta é liberada e a imagem carrega, a altura não pode mudar (tolerância de 1 px). Na main,
 * sem dimensões, a altura antes da carga é diferente da final, e o teste reprova.
 *
 * O CLS da figura é asserção secundária a 360 px. O CLS total da página só vai para o log, porque
 * o aviso de armazenamento e o rodapé do shell também deslocam a página e não são deste defeito.
 */
const TOLERANCIA_PX = 1;
const LIMITE_CLS_FIGURA = 0.1;

test.beforeEach(() => resetarPrivado());

interface Medidas {
  readonly alturaAntes: number;
  readonly alturaDepois: number;
  readonly figura: number;
  readonly total: number;
}

/** Soma o CLS sem interação recente: o da figura (fontes dentro de `.juri-imagem`) e o total. */
async function instalarMedidorCls(page: Page): Promise<void> {
  await page.addInitScript(() => {
    const w = window as unknown as { __figura: number; __total: number };
    w.__figura = 0;
    w.__total = 0;
    new globalThis.PerformanceObserver((lista) => {
      for (const entrada of lista.getEntries() as Array<
        globalThis.PerformanceEntry & {
          value: number;
          hadRecentInput: boolean;
          sources?: Array<{ node?: globalThis.Node | null }>;
        }
      >) {
        if (entrada.hadRecentInput) continue;
        w.__total += entrada.value;
        const naFigura = (entrada.sources ?? []).some(
          (fonte) =>
            fonte.node instanceof globalThis.Element && fonte.node.closest('.juri-imagem') !== null
        );
        if (naFigura) w.__figura += entrada.value;
      }
    }).observe({ type: 'layout-shift', buffered: true });
  });
}

/** Segura a resposta da imagem até `liberar()`: a altura antes da carga fica medível. */
function segurarImagem(page: Page): { liberar: () => void } {
  let liberar: () => void = () => undefined;
  const liberado = new Promise<void>((resolver) => {
    liberar = resolver;
  });
  void page.route('**/api/juri/imagem.php**', async (rota) => {
    await liberado;
    await rota.continue();
  });
  return { liberar };
}

async function cenario(page: Page): Promise<Medidas> {
  await instalarMedidorCls(page);
  const { liberar } = segurarImagem(page);
  await entrarNoApp(page, CONTA_COMUM, DESTINO_JURI);
  const figura = page.locator('figure.juri-imagem').first();
  await expect(figura).toBeVisible();
  await figura.scrollIntoViewIfNeeded();
  const imagem = page.locator('img.juri-imagem__foto').first();
  await expect(imagem).toHaveCount(1);
  const alturaAntes = await imagem.evaluate((el) => el.getBoundingClientRect().height);

  liberar();
  await expect(imagem).toHaveJSProperty('complete', true, { timeout: 10_000 });
  await page.waitForTimeout(300);
  const alturaDepois = await imagem.evaluate((el) => el.getBoundingClientRect().height);
  const { figura: cls, total } = await page.evaluate(() => {
    const w = window as unknown as { __figura: number; __total: number };
    return { figura: w.__figura, total: w.__total };
  });
  return { alturaAntes, alturaDepois, figura: cls, total };
}

function registrar(rotulo: string, medidas: Medidas): void {
  console.log(
    `${rotulo}: altura antes ${medidas.alturaAntes.toFixed(1)} px, depois ${medidas.alturaDepois.toFixed(1)} px, ` +
      `CLS figura ${medidas.figura.toFixed(4)}, CLS total da página (só registro) ${medidas.total.toFixed(4)}`
  );
}

test.describe('imagem da Júri: espaço reservado em celular', () => {
  test.use({ viewport: { width: 360, height: 800 } });
  test('a altura não muda quando a imagem carrega, e o CLS da figura fica abaixo de 0,1', async ({
    page
  }) => {
    const medidas = await cenario(page);
    registrar('360x800', medidas);
    expect(medidas.alturaAntes).toBeGreaterThan(0);
    expect(Math.abs(medidas.alturaAntes - medidas.alturaDepois)).toBeLessThanOrEqual(TOLERANCIA_PX);
    expect(medidas.figura).toBeLessThan(LIMITE_CLS_FIGURA);
  });
});

test.describe('imagem da Júri: espaço reservado em desktop', () => {
  test.use({ viewport: { width: 1280, height: 800 } });
  test('a altura não muda quando a imagem carrega', async ({ page }) => {
    const medidas = await cenario(page);
    registrar('1280x800', medidas);
    expect(medidas.alturaAntes).toBeGreaterThan(0);
    expect(Math.abs(medidas.alturaAntes - medidas.alturaDepois)).toBeLessThanOrEqual(TOLERANCIA_PX);
  });
});
