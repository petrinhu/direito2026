import { spawnSync } from 'node:child_process';
import {
  copyFileSync,
  existsSync,
  mkdirSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  rmSync,
  utimesSync,
  writeFileSync
} from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

/**
 * Recibo da rodada de navegador do portão (CISO-52-PUBLICAR, decisão do líder de 25/11/2026: "Recibo
 * do teste (Recomendado). O teste roda na fila normal e grava um recibo. A publicação recusa se essas
 * partes mudaram e o recibo não confere. Custa quase nada na hora de publicar.").
 *
 * Partes cobertas: public/api, src/ui, tests/e2e-portao, a configuração do Playwright e as dependências
 * (CISO-CAD-E2E e decisão do líder de 28/12/2026). "Mudaram" = o hash do conteúdo dessas
 * partes no HEAD é diferente do hash delas na última tag v*. Sem base (nenhuma tag), mudaram.
 * Os testes montam um repositório descartável com tag e rodam o script de verdade; não rodam o portão.
 */
const RAIZ = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const SCRIPT_FONTE = join(RAIZ, 'scripts/apoio/recibo-navegador.sh');
const PUBLICAR = readFileSync(join(RAIZ, 'scripts/publicar.sh'), 'utf-8');

let tmp: string;
let repo: string;
let pasta: string;

function git(...args: string[]): string {
  const r = spawnSync(
    'git',
    [
      '-C',
      repo,
      '-c',
      'user.name=teste',
      '-c',
      'user.email=teste@example.com',
      '-c',
      'commit.gpgsign=false',
      '-c',
      'tag.gpgsign=false',
      ...args
    ],
    { encoding: 'utf-8' }
  );
  if (r.status !== 0) throw new Error(`git ${args.join(' ')}: ${r.stderr}`);
  return r.stdout.trim();
}

function escrever(caminho: string, conteudo: string): void {
  const completo = join(repo, caminho);
  mkdirSync(dirname(completo), { recursive: true });
  writeFileSync(completo, conteudo);
}

function commit(mensagem: string): void {
  git('add', '-A');
  git('commit', '-q', '-m', mensagem);
}

function script(...args: string[]): { status: number | null; saida: string } {
  const r = spawnSync('bash', [join(repo, 'scripts/apoio/recibo-navegador.sh'), ...args], {
    encoding: 'utf-8',
    env: { ...process.env, RECIBO_PASTA: pasta }
  });
  return { status: r.status, saida: `${r.stdout}${r.stderr}` };
}

/** Hash das partes no HEAD, como o próprio script o calcula (modo "hash"). */
function hashAtual(): string {
  const r = script('hash');
  expect(r.status, r.saida).toBe(0);
  return r.saida.trim();
}

function gravarRecibo(partes: string, resultado = 'verde'): void {
  mkdirSync(pasta, { recursive: true, mode: 0o700 });
  writeFileSync(
    join(pasta, 'navegador.recibo'),
    `sha=${git('rev-parse', 'HEAD')}\npartes=${partes}\nresultado=${resultado}\n`
  );
}

beforeEach(() => {
  tmp = mkdtempSync(join(tmpdir(), 'publicar-recibo-'));
  repo = join(tmp, 'repo');
  pasta = join(tmp, 'recibos');
  mkdirSync(repo);
  git('init', '-q', '-b', 'main');
  mkdirSync(join(repo, 'scripts/apoio'), { recursive: true });
  copyFileSync(SCRIPT_FONTE, join(repo, 'scripts/apoio/recibo-navegador.sh'));
  escrever('public/api/convite.php', '<?php // v1');
  escrever('tests/e2e-portao/convite.spec.ts', '// v1');
  escrever('src/conteudo.txt', 'texto v1');
  commit('base');
  git('tag', '-a', 'v1.0.0', '-m', 'versão 1.0.0');
});

afterEach(() => {
  rmSync(tmp, { recursive: true, force: true });
});

describe('recibo da rodada de navegador (CISO-52-PUBLICAR)', () => {
  it('partes mudaram e não há recibo: recusa, e a mensagem diz o comando a rodar', () => {
    escrever('public/api/convite.php', '<?php // v2');
    commit('mudança na API');
    const r = script('conferir');
    expect(r.status).toBe(1);
    expect(r.saida).toContain('scripts/apoio/recibo-navegador.sh gravar');
    expect(r.saida).toContain('pesado');
  });

  it('partes mudaram e o recibo tem o hash velho: recusa', () => {
    const antes = hashAtual();
    escrever('tests/e2e-portao/convite.spec.ts', '// v2');
    commit('mudança no e2e');
    gravarRecibo(antes);
    const r = script('conferir');
    expect(r.status).toBe(1);
    expect(r.saida).toContain('não confere');
  });

  it('partes mudaram, recibo com o hash atual mas resultado que não é verde: recusa', () => {
    escrever('public/api/convite.php', '<?php // v2');
    commit('mudança na API');
    gravarRecibo(hashAtual(), 'vermelho');
    expect(script('conferir').status).toBe(1);
  });

  it('partes mudaram e o recibo confere (hash atual e verde): passa', () => {
    escrever('public/api/convite.php', '<?php // v2');
    commit('mudança na API');
    gravarRecibo(hashAtual());
    const r = script('conferir');
    expect(r.status, r.saida).toBe(0);
    expect(r.saida).toContain('confere');
  });

  it('partes intactas desde a última tag, mesmo sem recibo: passa', () => {
    escrever('src/conteudo.txt', 'texto v2, fora das partes');
    commit('mudança fora das partes');
    const r = script('conferir');
    expect(r.status, r.saida).toBe(0);
    expect(r.saida).toContain('intactas');
  });

  it('sem nenhuma tag v* não há base: as partes contam como mudadas, sem recibo recusa', () => {
    git('tag', '-d', 'v1.0.0');
    const r = script('conferir');
    expect(r.status).toBe(1);
  });

  it('o recibo guarda o SHA testado, o hash das partes e o resultado, e não fica no repositório', () => {
    const r = script('hash');
    expect(r.status).toBe(0);
    const caminho = script('caminho');
    expect(caminho.status).toBe(0);
    expect(caminho.saida.trim().startsWith(pasta)).toBe(true);
    expect(caminho.saida.trim().startsWith(repo)).toBe(false);
  });
});

describe('publicar exige o recibo (ponto de chamada)', () => {
  it('a função do publicar recusa com o recibo ausente e passa com o recibo certo', () => {
    const corpo = PUBLICAR.match(/^conferir_recibo_navegador\(\) \{[\s\S]*?^\}/m)?.[0];
    expect(corpo, 'conferir_recibo_navegador precisa existir em publicar.sh').toBeDefined();
    escrever('public/api/convite.php', '<?php // v2');
    commit('mudança na API');
    const chamada = (): { status: number | null; saida: string } => {
      const r = spawnSync(
        'bash',
        [
          '-c',
          [
            'set -euo pipefail',
            'recusar() { echo "publicar: RECUSADO: $*" >&2; exit 1; }',
            `RAIZ='${repo}'`,
            `PASTA_PACOTES='${tmp}'`,
            corpo,
            'conferir_recibo_navegador',
            'echo passou'
          ].join('\n')
        ],
        { encoding: 'utf-8', env: { ...process.env, RECIBO_PASTA: pasta } }
      );
      return { status: r.status, saida: `${r.stdout}${r.stderr}` };
    };
    const sem = chamada();
    expect(sem.status).toBe(1);
    expect(sem.saida).toContain('RECUSADO');
    gravarRecibo(hashAtual());
    const com = chamada();
    expect(com.status, com.saida).toBe(0);
    expect(com.saida).toContain('passou');
  });

  it('o publicar chama o recibo no fluxo normal e no --preparar, antes de qualquer escrita', () => {
    const principal = PUBLICAR.match(/^principal\(\) \{[\s\S]*?^\}/m)?.[0] ?? '';
    const posRecibo = principal.indexOf('conferir_recibo_navegador');
    expect(posRecibo).toBeGreaterThan(-1);
    expect(posRecibo).toBeLessThan(principal.indexOf('marcar_em_andamento'));
    expect(posRecibo).toBeLessThan(principal.indexOf('preparar_clone'));
  });
});

describe('decisão do gravar: repetição de uma vez só do piramide3d (PIR-H7)', () => {
  const LINHA_PIRAMIDE =
    '  1) [chromium] › tests/e2e-portao/piramide3d.spec.ts:376:3 › a 1280 px, com WebGL › Esc a devolve';
  const LINHA_CONVITE =
    '  2) [brave] › tests/e2e-portao/convite.spec.ts:578:3 › exigirRefererSemToken';

  function decidir(log: string, rc: number): { status: number | null; saida: string } {
    const arquivo = join(tmp, 'rodada.log');
    writeFileSync(arquivo, log);
    const r = spawnSync('bash', [SCRIPT_FONTE, 'decidir', arquivo, String(rc)], {
      encoding: 'utf-8'
    });
    return { status: r.status, saida: `${r.stdout}${r.stderr}` };
  }

  it('rodada verde: resultado verde e nenhuma observação', () => {
    const r = decidir('  524 passed (22.3m)\n', 0);
    expect(r.status, r.saida).toBe(0);
    expect(r.saida).toContain('resultado=verde');
    expect(r.saida).not.toContain('observacao=');
  });

  it('falha só no piramide3d: manda repetir esse spec uma vez', () => {
    const r = decidir(`${LINHA_PIRAMIDE}\n  1 failed\n  524 passed\n`, 1);
    expect(r.saida).toContain('resultado=repetir');
  });

  it('falha no piramide3d e em outro arquivo: vermelho, sem repetição', () => {
    const r = decidir(`${LINHA_PIRAMIDE}\n${LINHA_CONVITE}\n`, 1);
    expect(r.saida).toContain('resultado=vermelho');
    expect(r.saida).not.toContain('resultado=repetir');
  });

  it('rc diferente de zero sem linha de falha reconhecível: vermelho', () => {
    const r = decidir('  Error: algo sem arquivo\n', 1);
    expect(r.saida).toContain('resultado=vermelho');
  });

  it('repetição do piramide3d que passa: verde com a observação que diz que foi repetido', () => {
    const r = spawnSync('bash', [SCRIPT_FONTE, 'decidir-repeticao', '0'], { encoding: 'utf-8' });
    expect(r.stdout).toContain('resultado=verde');
    expect(r.stdout).toContain('observacao=piramide3d repetido 1 vez (instável, PIR-H7)');
  });

  it('repetição do piramide3d que falha de novo: vermelho', () => {
    const r = spawnSync('bash', [SCRIPT_FONTE, 'decidir-repeticao', '1'], { encoding: 'utf-8' });
    expect(r.stdout).toContain('resultado=vermelho');
    expect(r.stdout).not.toContain('resultado=verde');
  });
});

describe('extração do resultado da decisão (gravar)', () => {
  it('extrai só o campo pedido de uma decisão de duas linhas (verde com observação)', () => {
    const decisao = spawnSync('bash', [SCRIPT_FONTE, 'decidir-repeticao', '0'], {
      encoding: 'utf-8'
    }).stdout;
    const resultado = spawnSync('bash', [SCRIPT_FONTE, 'extrair', 'resultado', decisao], {
      encoding: 'utf-8'
    });
    expect(resultado.stdout.trim()).toBe('verde');
    const observacao = spawnSync('bash', [SCRIPT_FONTE, 'extrair', 'observacao', decisao], {
      encoding: 'utf-8'
    });
    expect(observacao.stdout.trim()).toBe('piramide3d repetido 1 vez (instável, PIR-H7)');
  });
});

/**
 * RECIBO-BUILD-VELHO: o portão testa o build que estiver em dist-pacote/app. Se ele for de outra versão
 * que o package.json, o recibo fica vermelho por motivo falso. O gravar confere as duas versões antes de
 * rodar a suíte. A suíte de verdade (22 min) não roda aqui: o "npm run test:e2e:portao" da fixture só
 * grava uma marca no disco, e a marca mostra se a rodada foi chamada.
 */
describe('gravar confere o build antes da rodada (RECIBO-BUILD-VELHO)', () => {
  const MARCA = 'rodada-chamada';

  /** Pacote falso: a rodada grava a marca e imprime o resumo que o Playwright imprime (ou não imprime). */
  function escreverPacote(versao: string, rodada = `console.log('  1 passed (0.1s)')`): void {
    escrever(
      'package.json',
      JSON.stringify({
        name: 'teste',
        version: versao,
        scripts: {
          'test:e2e:portao': `node -e "require('fs').writeFileSync('${MARCA}', ''); ${rodada}" --`
        }
      })
    );
  }

  function escreverBuild(versao: string): string {
    escrever('dist-pacote/app/versao.json', JSON.stringify({ versao, historico: [] }));
    return join(repo, 'dist-pacote/app/versao.json');
  }

  function rodadaFoiChamada(): boolean {
    return existsSync(join(repo, MARCA));
  }

  it('versão do build igual à do package.json: segue até a rodada e grava o recibo', () => {
    escreverPacote('1.18.41.38');
    escreverBuild('1.18.41.38');
    const r = script('gravar');
    expect(r.status, r.saida).toBe(0);
    expect(rodadaFoiChamada()).toBe(true);
    expect(existsSync(join(pasta, 'navegador.recibo'))).toBe(true);
  });

  it('build mais antigo que o commit do HEAD (mesma versão, feito antes das mudanças): recusa sem rodar', () => {
    escreverPacote('1.18.41.38');
    const arquivo = escreverBuild('1.18.41.38');
    utimesSync(arquivo, new Date('2001-01-01T00:00:00Z'), new Date('2001-01-01T00:00:00Z'));
    const r = script('gravar');
    expect(r.status).toBe(1);
    expect(r.saida).toContain('npm run build');
    expect(r.saida).toContain('commit');
    expect(rodadaFoiChamada()).toBe(false);
    expect(existsSync(join(pasta, 'navegador.recibo'))).toBe(false);
  });

  it('rodada sem nenhum resumo de passed (rc 0, zero testes): nada gravado, rc não zero', () => {
    escreverPacote('1.18.41.38', '');
    escreverBuild('1.18.41.38');
    const r = script('gravar');
    expect(r.status).toBe(1);
    expect(existsSync(join(pasta, 'navegador.recibo'))).toBe(false);
  });

  it('rodada que sai com rc não zero, sem linha de falha reconhecível: rc não zero, nada gravado', () => {
    escreverPacote('1.18.41.38', 'process.exit(1)');
    escreverBuild('1.18.41.38');
    const r = script('gravar');
    expect(r.status).not.toBe(0);
    expect(existsSync(join(pasta, 'navegador.recibo'))).toBe(false);
  });

  it('versão do build diferente da do package.json: recusa com as duas versões e o comando, sem rodar a suíte', () => {
    escreverPacote('1.18.41.38');
    escreverBuild('1.18.41.37');
    const r = script('gravar');
    expect(r.status).toBe(1);
    expect(r.saida).toContain('1.18.41.37');
    expect(r.saida).toContain('1.18.41.38');
    expect(r.saida).toContain('npm run build');
    expect(r.saida).toContain('gravar');
    expect(rodadaFoiChamada()).toBe(false);
    expect(existsSync(join(pasta, 'navegador.recibo'))).toBe(false);
  });

  it('build ausente (sem dist-pacote/app): recusa com código não zero, sem rodar a suíte', () => {
    escreverPacote('1.18.41.38');
    const r = script('gravar');
    expect(r.status).toBe(1);
    expect(r.saida).toContain('npm run build');
    expect(r.saida).toContain('1.18.41.38');
    expect(rodadaFoiChamada()).toBe(false);
  });
});

/**
 * Round by touched screen (leader's decision of 28/12/2026: "Só as telas tocadas (Recomendado)"). `plano`
 * prints what `gravar` would run, against the last v* tag, without running anything.
 */
describe('plano: only the touched screens (28/12/2026)', () => {
  const SEMPRE = ['link-externo', 'login', 'sair-offline', 'sessao-unica'];
  const LOCK = (versao: string, vue: string): string =>
    JSON.stringify(
      {
        name: 'x',
        version: versao,
        packages: { '': { name: 'x', version: versao }, 'node_modules/vue': { version: vue } }
      },
      null,
      2
    );

  function mudar(...caminhos: string[]): void {
    for (const c of caminhos) escrever(c, '// changed');
    commit('mudança');
  }

  function plano(...args: string[]): { inteira: boolean; specs: string[]; saida: string } {
    const r = script('plano', ...args);
    expect(r.status, r.saida).toBe(0);
    const linha = r.saida.match(/^specs=(.*)$/m)?.[1] ?? '';
    return {
      inteira: /^rodada=inteira$/m.test(r.saida),
      specs: linha.split(' ').filter((x) => x !== ''),
      saida: r.saida
    };
  }

  it('one screen: its specs, the focus sweep and the login and session specs, and no other', () => {
    mudar('src/ui/paginas/Sobre.vue');
    const p = plano();
    expect(p.inteira).toBe(false);
    expect(p.specs).toEqual(expect.arrayContaining([...SEMPRE, 'sobre-portao', 'foco-visivel']));
    expect(p.specs).not.toContain('piramide3d');
    expect(p.specs).not.toContain('convite');
  });

  it('two screens add up, and a changed spec runs itself', () => {
    mudar('src/ui/piramide3d/motor.ts', 'tests/e2e-portao/radio.spec.ts');
    const p = plano();
    expect(p.inteira).toBe(false);
    expect(p.specs).toEqual(expect.arrayContaining([...SEMPRE, 'piramide3d', 'radio']));
    expect(p.specs).not.toContain('foco-visivel');
  });

  it.each([
    ['shared test support', 'tests/e2e-portao/apoio/acoes.ts'],
    ['Playwright config', 'playwright.portao.config.ts'],
    ['shell of every screen', 'src/ui/layout/LayoutBase.vue'],
    ['server file with no entry', 'public/api/nucleo/arquivo-novo.php'],
    ['screen file with no entry', 'src/ui/paginas/TelaNova.vue']
  ])('runs everything: %s', (_nome, caminho) => {
    mudar(caminho, 'src/ui/paginas/Sobre.vue');
    const p = plano();
    expect(p.inteira, p.saida).toBe(true);
    expect(p.saida).toContain(caminho);
  });

  it('runs everything with --completo, and without a v* tag', () => {
    mudar('src/ui/paginas/Sobre.vue');
    expect(plano('--completo').inteira).toBe(true);
    git('tag', '-d', 'v1.0.0');
    expect(plano().inteira).toBe(true);
  });

  it('a dependency change runs everything; the version number of a release does not count', () => {
    escrever('package-lock.json', LOCK('1.0.0', '3.0.0'));
    commit('lock');
    git('tag', '-a', 'v1.0.1', '-m', 'v1.0.1');
    escrever('package-lock.json', LOCK('1.0.2', '3.0.0'));
    commit('release');
    expect(script('conferir').status).toBe(0);
    escrever('package-lock.json', LOCK('1.0.2', '3.0.1'));
    commit('dependência');
    expect(script('conferir').status).toBe(1);
    expect(plano().inteira).toBe(true);
  });

  it('a change in src/ui requires a receipt', () => {
    mudar('src/ui/paginas/Sobre.vue');
    expect(script('conferir').status).toBe(1);
  });

  it('gravar runs the touched specs in Chromium only, and the receipt says which', () => {
    const rodada = `node -e "require('fs').writeFileSync('args.txt', process.argv.slice(1).join(' ')); console.log('  1 passed (0.1s)')" --`;
    escrever(
      'package.json',
      JSON.stringify({ name: 't', version: '1.0.0', scripts: { 'test:e2e:portao': rodada } })
    );
    mudar('src/ui/paginas/Sobre.vue');
    escrever('dist-pacote/app/versao.json', JSON.stringify({ versao: '1.0.0' }));
    const recibo = (): string => readFileSync(join(pasta, 'navegador.recibo'), 'utf-8');
    const args = (): string => readFileSync(join(repo, 'args.txt'), 'utf-8');

    expect(script('gravar').status).toBe(0);
    expect(args()).toContain('--project=chromium');
    expect(args()).toContain('tests/e2e-portao/sobre-portao.spec.ts');
    expect(args()).not.toContain('convite.spec.ts');
    expect(recibo()).toMatch(/^navegadores=chromium$/m);
    expect(recibo()).toMatch(/^specs=.*sobre-portao/m);
    expect(script('conferir').status).toBe(0);

    expect(script('gravar', '--completo').status).toBe(0);
    expect(args()).toBe('');
    expect(recibo()).toMatch(/^navegadores=chromium,brave$/m);
    expect(recibo()).toMatch(/^specs=todos$/m);
  });

  it('map and disk agree: every src/ui and public/api file is decided, and every spec has a way in', () => {
    const r = spawnSync('bash', [SCRIPT_FONTE, 'mapa'], { encoding: 'utf-8' });
    expect(r.status, r.stderr).toBe(0);
    const noDisco = readdirSync(join(RAIZ, 'tests/e2e-portao'))
      .filter((f) => f.endsWith('.spec.ts'))
      .map((f) => f.replace('.spec.ts', ''));
    const linhas = r.stdout.trim().split('\n');
    const citados = new Set(linhas.flatMap((l) => (l.split('\t')[1] ?? '').split(' ')));
    citados.delete('tudo');
    citados.delete('');
    expect(linhas.length).toBeGreaterThan(100);
    expect([...citados].sort()).toEqual(noDisco.sort());
  });

  it(
    'a page change leaves the shell targets out of the focus spec, by Playwright itself',
    { timeout: 60_000 },
    () => {
      const filtro =
        readFileSync(SCRIPT_FONTE, 'utf-8').match(/^FOCO_DA_CASCA='(.*)'$/m)?.[1] ?? '';
      const listar = (...args: string[]): string[] => {
        const r = spawnSync(
          'npx',
          [
            'playwright',
            'test',
            '--config=playwright.portao.config.ts',
            '--project=chromium',
            '--list',
            'tests/e2e-portao/foco-visivel.spec.ts',
            ...args
          ],
          { cwd: RAIZ, encoding: 'utf-8' }
        );
        const titulos = [...r.stdout.matchAll(/ › ([AB]: [^(\n]*)/g)].map((m) => m[1]!);
        return [...new Set(titulos)].sort();
      };
      const todos = listar();
      const daPagina = listar('--grep-invert', filtro);
      expect(daPagina.map((t) => t.replace(/ mostra o contorno.*/, '').trim())).toEqual([
        'A: primeira linha da lista de cadeiras',
        'A: região rolável da tabela de conteúdo',
        'A: região rolável da tabela do painel',
        'B: varredura de todo elemento que recebe foco por Tab'
      ]);
      // One alternative of the filter per target left out: a renamed target would come back here.
      expect(todos.length - daPagina.length).toBe(filtro.split('|').length);
    }
  );
});
