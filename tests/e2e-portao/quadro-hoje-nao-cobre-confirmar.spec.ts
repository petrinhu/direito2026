import { expect, test } from '@playwright/test';
import { resetarPrivado } from './apoio/ambiente';
import { entrarNoApp } from './apoio/acoes';
import { CONTA_COMUM } from './apoio/constantes';

// POS45-5: o quadro Hoje não pode cobrir o botão Confirmar da pergunta de novidades em nenhuma posição
// de rolagem em que o botão aparece na janela. O teste varre a rolagem inteira e confere pontos do
// botão (não só o centro): o quadro fica à direita e cobre só a parte direita do botão.
const VIEWPORT = { width: 1280, height: 720 };

test.beforeEach(() => resetarPrivado());

test('a 1280x720, em nenhuma rolagem em que aparece, o quadro Hoje cobre o Confirmar', async ({
  page
}) => {
  await page.setViewportSize(VIEWPORT);
  await entrarNoApp(page, CONTA_COMUM);
  await page.waitForTimeout(300);

  const coberturas = await page.evaluate(async () => {
    const botao = document.querySelector<HTMLElement>(
      'section.aviso-novidades button.aviso-novidades__botao'
    );
    if (!botao) throw new Error('a pergunta de novidades não apareceu');
    const maximo = document.documentElement.scrollHeight - window.innerHeight;
    const cobertos: number[] = [];
    for (let y = 0; y <= maximo; y += 8) {
      window.scrollTo({ top: y, behavior: 'instant' });
      await new Promise((resolver) => requestAnimationFrame(() => resolver(null)));
      const r = botao.getBoundingClientRect();
      if (r.bottom <= 0 || r.top >= window.innerHeight) continue;
      let coberto = false;
      for (let x = r.left + 2; x < r.right - 1 && !coberto; x += 16) {
        for (let py = r.top + 2; py < r.bottom - 1 && !coberto; py += 8) {
          if (py < 0 || py > window.innerHeight || x < 0 || x > window.innerWidth) continue;
          coberto = !!document.elementFromPoint(x, py)?.closest('aside.quadro-prova');
        }
      }
      if (coberto) cobertos.push(y);
    }
    return cobertos;
  });

  expect(coberturas, 'posições de rolagem em que o quadro Hoje cobre o Confirmar').toEqual([]);
});
