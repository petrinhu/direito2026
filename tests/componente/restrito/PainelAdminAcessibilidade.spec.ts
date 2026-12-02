// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import PainelAdmin from '@/ui/usuarios/PainelAdmin.vue';
import type { ClienteApi, UsuarioAdmin } from '@/app/sessao/administracao';
import type { ResultadoAdministracao } from '@/app/sessao/administracao';

/**
 * Revisão de acessibilidade (WCAG 2.2 AA) do aviso de novidades no painel: o diálogo "religar" fecha com Esc,
 * descreve o efeito, o foco volta à linha depois de confirmar, e a chave geral ligada ao seu estado.
 */
const usuarios: UsuarioAdmin[] = [
  {
    usuario: 'chefe',
    admin: true,
    ativo: true,
    deveTrocarSenha: false,
    criadoEm: '2026-10-01',
    ultimoLogin: '2026-10-05',
    email: 'chefe@example.com',
    avisoNovidades: true,
    avisoMudanca: null
  },
  {
    usuario: 'bia',
    admin: false,
    ativo: true,
    deveTrocarSenha: false,
    criadoEm: '2026-10-02',
    ultimoLogin: null,
    email: 'bia@example.com',
    avisoNovidades: false,
    avisoMudanca: { em: '2026-11-30T10:00:00-03:00', caminho: 'link' }
  }
];

function montar() {
  const cliente = {
    listarUsuarios: vi.fn(async () => usuarios),
    lerAvisoGeral: vi.fn(async () => true),
    acaoUsuario: vi.fn(async () => ({}))
  } as unknown as ClienteApi;
  const administrar = async <T>(
    f: (c: ClienteApi) => Promise<T>
  ): Promise<ResultadoAdministracao<T>> => ({ ok: true, valor: await f(cliente) });
  const w = mount(PainelAdmin, {
    props: { usuarioAtual: 'chefe', administrar },
    attachTo: document.body
  });
  return { w, cliente };
}

afterEach(() => {
  document.body.replaceChildren();
  vi.restoreAllMocks();
});

describe('PainelAdmin: acessibilidade do aviso de novidades', () => {
  it('Esc no diálogo de religar cancela, sem enviar nada', async () => {
    const { w, cliente } = montar();
    await flushPromises();
    await w.find('[data-acao="avisos-ligar"][data-usuario="bia"]').trigger('click');
    await flushPromises();
    await w.find('[role="alertdialog"]').trigger('keydown', { key: 'Escape' });
    await flushPromises();
    expect(w.find('[role="alertdialog"]').exists()).toBe(false);
    expect(cliente.acaoUsuario).not.toHaveBeenCalled();
    w.unmount();
  });

  it('o diálogo de religar descreve o efeito por aria-describedby', async () => {
    const { w } = montar();
    await flushPromises();
    await w.find('[data-acao="avisos-ligar"][data-usuario="bia"]').trigger('click');
    await flushPromises();
    const idEfeito = w.get('[role="alertdialog"]').attributes('aria-describedby');
    expect(idEfeito).toBeTruthy();
    expect(w.get(`[id="${idEfeito}"]`).text()).not.toBe('');
    w.unmount();
  });

  it('depois de confirmar, o foco vai para a linha da conta, não para o corpo da página', async () => {
    const { w } = montar();
    await flushPromises();
    await w.find('[data-acao="avisos-ligar"][data-usuario="bia"]').trigger('click');
    await flushPromises();
    await w.find('[role="alertdialog"] [data-acao="confirmar-avisos-ligar"]').trigger('click');
    await flushPromises();
    expect(document.activeElement).not.toBe(document.body);
    expect(w.element.contains(document.activeElement)).toBe(true);
    w.unmount();
  });

  it('a chave geral do aviso descreve o próprio estado por aria-describedby', async () => {
    const { w } = montar();
    await flushPromises();
    const botao = w.get('[data-acao="avisos-geral"]');
    const idEstado = botao.attributes('aria-describedby');
    expect(idEstado).toBeTruthy();
    expect(w.get(`[id="${idEstado}"]`).text()).toContain('ligado');
    w.unmount();
  });
});
