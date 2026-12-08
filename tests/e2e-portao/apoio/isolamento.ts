/**
 * Isolamento do e2e do portão entre worktrees: porta e ambiente derivados da raiz, para que duas
 * worktrees rodem a suíte ao mesmo tempo sem pisar uma na outra. Função pura, sem efeito colateral.
 *
 * Porta: pares (PORTA, PORTA + 1), o par do SMTP falso. Faixa 20000 a 29998, abaixo da efêmera
 * do Linux (32768), porque o smtpFalso.php abre porta aleatória. Sobrescrita: E2E_PORTAO_PORTA.
 * Ambiente: sufixo com o hash do caminho da raiz. Sobrescrita: E2E_PORTAO_AMBIENTE (ambiente.ts).
 */
import { createHash } from 'node:crypto';
import { join, resolve } from 'node:path';

/**
 * Raiz sob teste: E2E_PORTAO_RAIZ, ou a árvore onde este arquivo mora. Pelo arquivo, e não pelo
 * cwd, para o config, o webServer e os workers calcularem o mesmo valor.
 */
export const RAIZ_DO_TESTE =
  process.env.E2E_PORTAO_RAIZ ?? resolve(import.meta.dirname, '..', '..', '..');

const PORTA_MINIMA = 20000;
const QUANTIDADE_DE_PARES = 5000;
const PASTA_BASE_AMBIENTE = '/var/tmp/site-login-unico/f44';

/** Hash SHA-256 (hex) do caminho absoluto da raiz, já normalizado. */
function digestoDaRaiz(raiz: string): string {
  return createHash('sha256').update(resolve(raiz)).digest('hex');
}

/** Sufixo curto e estável da raiz: 8 caracteres hex. */
function sufixoDaRaiz(raiz: string): string {
  return digestoDaRaiz(raiz).slice(0, 8);
}

/** Porta par, na faixa, derivada da raiz. A SMTP é esta + 1. */
export function portaDaRaiz(raiz: string): number {
  const numero = parseInt(sufixoDaRaiz(raiz), 16);
  return PORTA_MINIMA + 2 * (numero % QUANTIDADE_DE_PARES);
}

/** Porta do php -S: a sobrescrita (E2E_PORTAO_PORTA) vence, se for porta válida; vazia é ausente. */
export function resolverPorta(raiz: string, sobrescrita: string | undefined): number {
  if (sobrescrita === undefined || sobrescrita === '') return portaDaRaiz(raiz);
  const porta = Number(sobrescrita);
  if (!Number.isInteger(porta) || porta < 1024 || porta > 65534)
    throw new Error(`E2E_PORTAO_PORTA inválida: "${sobrescrita}" (esperado 1024 a 65534)`);
  return porta;
}

/** Pasta do ambiente sintético da raiz, sob site-login-unico (a guarda de rmSync exige o nome). */
export function ambienteDaRaiz(raiz: string): string {
  return join(PASTA_BASE_AMBIENTE, `ambiente-${sufixoDaRaiz(raiz)}`);
}
