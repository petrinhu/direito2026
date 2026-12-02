// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import PainelAdmin from '@/ui/usuarios/PainelAdmin.vue';
import type { ClienteApi, UsuarioAdmin } from '@/app/sessao/administracao';
import type { ResultadoAdministracao } from '@/app/sessao/administracao';

/**
 * EMN-F5: a chave geral do aviso de novidades e, por conta, ligar e desligar. Religar quem saiu sozinho
 * (caminho 'link' ou 'conta') pede a confirmação "O aluno pediu para voltar a receber?" num diálogo acessível.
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
    usuario: 'ana',
    admin: false,
    ativo: true,
    deveTrocarSenha: false,
    criadoEm: '2026-10-02',
    ultimoLogin: null,
    email: 'ana@example.com',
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
  },
  {
    usuario: 'eva',
    admin: false,
    ativo: true,
    deveTrocarSenha: false,
    criadoEm: '2026-10-02',
    ultimoLogin: null,
    email: 'eva@example.com',
    avisoNovidades: false,
    avisoMudanca: { em: '2026-11-30T10:00:00-03:00', caminho: 'pergunta' }
  },
  {
    usuario: 'caio',
    admin: false,
    ativo: true,
    deveTrocarSenha: false,
    criadoEm: '2026-10-02',
    ultimoLogin: null,
    email: 'caio@example.com',
    avisoNovidades: false,
    avisoMudanca: { em: '2026-11-30T10:00:00-03:00', caminho: 'painel' }
  }
];

function montar(geral: boolean) {
  const cliente = {
    listarUsuarios: vi.fn(async () => usuarios),
    lerAvisoGeral: vi.fn(async () => geral),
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

describe('PainelAdmin: aviso de novidades', () => {
  it('mostra a chave geral com o texto do estado e liga pelo botão', async () => {
    const { w, cliente } = montar(false);
    await flushPromises();
    expect(w.text()).toContain('Aviso de novidades');
    expect(w.text()).toContain('desligado');
    const botao = w.find('[data-acao="avisos-geral"]');
    expect(botao.text()).toBe('Ligar o aviso geral');
    await botao.trigger('click');
    await flushPromises();
    expect(cliente.acaoUsuario).toHaveBeenCalledWith({ acao: 'avisos-geral', ligado: true });
    w.unmount();
  });

  it('com a chave geral ligada, o botão desliga', async () => {
    const { w, cliente } = montar(true);
    await flushPromises();
    const botao = w.find('[data-acao="avisos-geral"]');
    expect(botao.text()).toBe('Desligar o aviso geral');
    await botao.trigger('click');
    await flushPromises();
    expect(cliente.acaoUsuario).toHaveBeenCalledWith({ acao: 'avisos-geral', ligado: false });
    w.unmount();
  });

  it('desliga um aluno ligado, sem confirmação', async () => {
    const { w, cliente } = montar(true);
    await flushPromises();
    await w.find('[data-acao="avisos-desligar"][data-usuario="ana"]').trigger('click');
    await flushPromises();
    expect(cliente.acaoUsuario).toHaveBeenCalledWith({ acao: 'avisos-desligar', usuario: 'ana' });
    w.unmount();
  });

  it('religar quem saiu sozinho pede a confirmação e só envia com o sim', async () => {
    const confirm = vi.spyOn(window, 'confirm');
    const { w, cliente } = montar(true);
    await flushPromises();
    await w.find('[data-acao="avisos-ligar"][data-usuario="bia"]').trigger('click');
    await flushPromises();
    const dialogo = w.find('[role="alertdialog"]');
    expect(dialogo.exists()).toBe(true);
    expect(dialogo.text()).toContain('O aluno pediu para voltar a receber?');
    expect(cliente.acaoUsuario).not.toHaveBeenCalled();
    await dialogo.find('[data-acao="confirmar-avisos-ligar"]').trigger('click');
    await flushPromises();
    expect(cliente.acaoUsuario).toHaveBeenCalledWith({
      acao: 'avisos-ligar',
      usuario: 'bia',
      confirmacaoAlunoPediu: true
    });
    expect(confirm).not.toHaveBeenCalled();
    w.unmount();
  });

  it('cancelar a confirmação não envia nada', async () => {
    const { w, cliente } = montar(true);
    await flushPromises();
    await w.find('[data-acao="avisos-ligar"][data-usuario="bia"]').trigger('click');
    await flushPromises();
    await w.find('[role="alertdialog"] [data-acao="cancelar-avisos-ligar"]').trigger('click');
    await flushPromises();
    expect(w.find('[role="alertdialog"]').exists()).toBe(false);
    expect(cliente.acaoUsuario).not.toHaveBeenCalled();
    w.unmount();
  });

  it('religar quem o admin desligou (caminho painel) não pede confirmação', async () => {
    const { w, cliente } = montar(true);
    await flushPromises();
    await w.find('[data-acao="avisos-ligar"][data-usuario="caio"]').trigger('click');
    await flushPromises();
    expect(w.find('[role="alertdialog"]').exists()).toBe(false);
    expect(cliente.acaoUsuario).toHaveBeenCalledWith({ acao: 'avisos-ligar', usuario: 'caio' });
    w.unmount();
  });

  it('religar quem respondeu "não" na pergunta também pede a confirmação', async () => {
    const { w, cliente } = montar(true);
    await flushPromises();
    await w.find('[data-acao="avisos-ligar"][data-usuario="eva"]').trigger('click');
    await flushPromises();
    expect(w.find('[role="alertdialog"]').exists()).toBe(true);
    expect(cliente.acaoUsuario).not.toHaveBeenCalled();
    w.unmount();
  });
});
