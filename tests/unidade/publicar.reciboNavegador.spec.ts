import { spawnSync } from 'node:child_process';
import {
  copyFileSync,
  existsSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  rmSync,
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
 * Partes cobertas: public/api e tests/e2e-portao (CISO-CAD-E2E). "Mudaram" = o hash do conteúdo dessas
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

/** Ambiente do filho sem a dispensa do líder, para ela não vazar para os testes de recibo. */
function ambienteSemDispensa(): Record<string, string | undefined> {
  const ambiente: Record<string, string | undefined> = { ...process.env, RECIBO_PASTA: pasta };
  delete ambiente.CADERNO_DISPENSA_RECIBO_LIDER;
  return ambiente;
}

function script(modo: string): { status: number | null; saida: string } {
  const r = spawnSync('bash', [join(repo, 'scripts/apoio/recibo-navegador.sh'), modo], {
    encoding: 'utf-8',
    env: ambienteSemDispensa()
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
        { encoding: 'utf-8', env: ambienteSemDispensa() }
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

describe('dispensa do líder de uso único (CADERNO_DISPENSA_RECIBO_LIDER, 01/12/2026)', () => {
  const corpoDaFuncao = (): string =>
    PUBLICAR.match(/^conferir_recibo_navegador\(\) \{[\s\S]*?^\}/m)?.[0] ?? '';

  /** Roda a função de verdade, com a versão e a dispensa dadas; o recibo fica ausente de propósito. */
  function chamarComDispensa(
    versao: string,
    dispensa: string | undefined
  ): { status: number | null; saida: string } {
    escrever('public/api/convite.php', '<?php // v2');
    commit('mudança na API sem recibo');
    const ambiente: Record<string, string | undefined> = { ...process.env, RECIBO_PASTA: pasta };
    delete ambiente.CADERNO_DISPENSA_RECIBO_LIDER;
    if (dispensa !== undefined) ambiente.CADERNO_DISPENSA_RECIBO_LIDER = dispensa;
    const r = spawnSync(
      'bash',
      [
        '-c',
        [
          'set -euo pipefail',
          'recusar() { echo "publicar: RECUSADO: $*" >&2; exit 1; }',
          `RAIZ='${repo}'`,
          `PASTA_PACOTES='${tmp}'`,
          `VERSAO_NOVA='${versao}'`,
          corpoDaFuncao(),
          'conferir_recibo_navegador',
          'echo passou'
        ].join('\n')
      ],
      { encoding: 'utf-8', env: ambiente }
    );
    return { status: r.status, saida: `${r.stdout}${r.stderr}` };
  }

  it('dispensa com a versão certa: passa sem recibo e diz que foi dispensado', () => {
    expect(corpoDaFuncao(), 'conferir_recibo_navegador precisa existir em publicar.sh').not.toBe(
      ''
    );
    const r = chamarComDispensa('1.18.41.44', '1.18.41.44');
    expect(r.status, r.saida).toBe(0);
    expect(r.saida).toContain('recibo DISPENSADO pelo líder para v1.18.41.44');
    expect(r.saida).toContain('passou');
  });

  it('dispensa com versão diferente da publicada: recusa', () => {
    const r = chamarComDispensa('1.18.41.44', '1.18.41.43');
    expect(r.status).toBe(1);
    expect(r.saida).toContain('dispensa de recibo não confere com a versão');
    expect(r.saida).not.toContain('passou');
  });

  it('variável ausente: segue exigindo o recibo e recusa sem ele', () => {
    const r = chamarComDispensa('1.18.41.44', undefined);
    expect(r.status).toBe(1);
    expect(r.saida).toContain('recibo do teste de navegador não confere');
    expect(r.saida).not.toContain('DISPENSADO');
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

  function escreverPacote(versao: string): void {
    escrever(
      'package.json',
      JSON.stringify({
        name: 'teste',
        version: versao,
        scripts: { 'test:e2e:portao': `node -e "require('fs').writeFileSync('${MARCA}', '')"` }
      })
    );
  }

  function escreverBuild(versao: string): void {
    escrever('dist-pacote/app/versao.json', JSON.stringify({ versao, historico: [] }));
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
