<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useId } from 'vue';
import {
  formatarDataHora,
  formatarFalhaDeEnvio,
  formatarPrazo
} from '@/app/calendario/dataHoraDoSite';
import {
  loginValido,
  type Administrar,
  type ClienteApi,
  type UsuarioAdmin
} from '@/app/sessao/administracao';
import { usarRolagemLateral } from '@/ui/componentes/rolagemLateral';
import { classeDoLed, textoDaSessao } from '@/ui/usuarios/luzDeSessao';
import { usarReleituraDaLista } from '@/ui/usuarios/releituraDaLista';

const props = defineProps<{
  /** Login de quem está administrando: a própria conta não tem botões de ação. */
  usuarioAtual: string;
  administrar: Administrar;
}>();

const idBase = `ar-admin-${useId()}`;
const usuarios = ref<readonly UsuarioAdmin[]>([]);
const carregando = ref(true);
const erro = ref('');
const status = ref('');
const ocupado = ref(false);
const novoUsuario = ref('');
const novoEmail = ref('');
/**
 * O link do convite vive só aqui, na memória do componente (plano 7.1.7): some em "Já enviei", na ação
 * seguinte e ao desmontar. Guarda só o caminho que o servidor deu; o endereço completo é composto com
 * `location.origin` na hora de mostrar e de copiar, e nunca vai a armazenamento, console ou barra de endereço.
 */
const blocoDoLink = ref<HTMLElement>();
const secao = ref<HTMLElement>();
const tituloDaSecao = ref<HTMLElement>();
const campoNovoUsuario = ref<HTMLInputElement>();
const regiaoDaTabela = ref<HTMLElement>();
/** A11Y-TABINDEX-TABELA: a região só entra na ordem de Tab quando a tabela de fato rola. */
const { tabindex: tabindexDaTabela } = usarRolagemLateral(regiaoDaTabela);
type EnvioDoEmail = NonNullable<Awaited<ReturnType<ClienteApi['acaoUsuario']>>['email']>;
/**
 * `envio` e `destino` ficam com o link, na memória: o e-mail da pessoa vive só enquanto o bloco está na tela
 * (some em "Já enviei", na ação seguinte e ao desmontar), como o próprio link.
 */
const link = ref<
  | {
      usuario: string;
      acao: 'criar' | 'redefinir';
      caminho: string;
      envio?: EnvioDoEmail;
      destino?: string;
    }
  | undefined
>();
const copiaAvisada = ref('');
/** Campo com o endereço, aberto só quando nenhum modo de cópia deu certo. */
const mostrarCampoManual = ref(false);
const campoManual = ref<HTMLInputElement>();
/** Trocar e-mail: a conta aberta para edição, o valor digitado e, só na própria conta, a senha atual. */
const editandoEmail = ref<string | undefined>();
const emailEditado = ref('');
const senhaAtualEditada = ref('');

const confirmandoExclusao = ref<string | undefined>();
const botaoCancelar = ref<HTMLButtonElement[]>();
const confirmandoDesbloqueio = ref<string | undefined>();
const botaoCancelarDesbloqueio = ref<HTMLButtonElement[]>();
/** EMN-F5: chave geral do aviso de novidades (undefined até a primeira leitura) e a confirmação de religar. */
const avisoGeral = ref<boolean | undefined>();
const confirmandoAvisoLigar = ref<string | undefined>();
const botaoCancelarAvisoLigar = ref<HTMLButtonElement[]>();

const tituloDoLink = computed(() =>
  link.value
    ? `${link.value.acao === 'criar' ? 'Link de primeiro acesso de' : 'Link para nova senha de'} ${link.value.usuario}:`
    : ''
);
const enderecoDoLink = computed(() =>
  link.value ? `${window.location.origin}${link.value.caminho}` : ''
);
/** O link está na tela nos dois casos: a frase só diz se o e-mail também saiu. Conta sem e-mail: só o link. */
const fraseDoEnvio = computed(() => {
  const atual = link.value;
  if (atual?.envio === 'enviado' && atual.destino)
    return `O link também foi para ${atual.destino}.`;
  if (atual?.envio === 'falhou') return 'O e-mail não saiu. Copie o link e envie por outro canal.';
  if (atual?.envio === 'teto')
    return 'O limite diário de e-mails do site foi atingido, e o e-mail não saiu. Copie o link e envie por outro canal.';
  if (atual?.envio === 'reservado')
    return 'Endereço de teste (domínio reservado): o e-mail não sai. Copie o link.';
  return '';
});

/** Hora da última leitura (HH:MM:SS, fuso de Recife) e a releitura na volta da aba. */
const { atualizadoEm, marcarLeitura } = usarReleituraDaLista(() => void carregar());

/**
 * Coluna Estado. Com convite pendente, "Ativo" e "Troca de senha pendente" saem: a conta ainda não tem senha, então
 * a troca não é o assunto. Desativado, sem e-mail e falha de envio continuam, porque é aí que o admin vê o que reenviar.
 */
function textoDoEstado(u: UsuarioAdmin): string {
  const pendente = u.convite === 'pendente';
  const partes: string[] = [];
  if (!u.ativo) partes.push('Desativado');
  else if (!pendente) partes.push('Ativo');
  if (u.avisoNovidades === false) partes.push('Sem avisos de novidades');
  if (estaBloqueada(u)) partes.push('Bloqueada');
  if (!pendente && u.deveTrocarSenha) partes.push('Troca de senha pendente');
  if (u.email === null) partes.push('Sem e-mail');
  const falha = formatarFalhaDeEnvio(u.envioFalhouEm);
  if (falha) partes.push(`E-mail não saiu em ${falha}`);
  if (pendente) partes.push(`Convite pendente até ${formatarPrazo(u.conviteExpiraEm)}`);
  else if (u.convite === 'vencido') partes.push('Convite vencido');
  return partes.join(' · ');
}

async function carregar(): Promise<void> {
  const r = await props.administrar((c) => c.listarUsuarios());
  carregando.value = false;
  if (r.ok) {
    marcarLeitura();
    usuarios.value = r.valor;
    erro.value = '';
  } else {
    erro.value = r.mensagem;
  }
  const geral = await props.administrar((c) => c.lerAvisoGeral());
  if (geral.ok) avisoGeral.value = geral.valor;
}

/**
 * O link aparece uma vez só, e a conta pode estar numa linha baixa da lista: sem isto o bloco nasce fora da
 * janela e a pessoa não o vê. O foco vai ao bloco (tabindex -1, só por código, sem entrar na ordem de Tab) para o
 * leitor de tela anunciar o status. A rolagem leva o TOPO do bloco (título e começo do link) para a área livre,
 * abaixo do cabeçalho fixo: `start` respeita o scroll-padding que o layout já publica e o scroll-margin do
 * bloco. Com a letra na escala do site o bloco pode ser mais alto que a área livre entre o cabeçalho e a pilha
 * fixa de baixo; `nearest` alinharia a base e esconderia o título sob o cabeçalho. O resto do bloco e os
 * botões se alcançam rolando ou por Tab, e o scroll-padding da base os traz para a área livre. Sem animação:
 * não há movimento a reduzir.
 */
async function mostrarBlocoDoLink(): Promise<void> {
  await nextTick();
  const bloco = blocoDoLink.value;
  if (!bloco) return;
  bloco.focus({ preventScroll: true });
  bloco.scrollIntoView({ block: 'start' });
}

async function executar(
  pedido: Parameters<ClienteApi['acaoUsuario']>[0],
  aviso: string
): Promise<void> {
  if (ocupado.value) return;
  ocupado.value = true;
  erro.value = '';
  // A ação seguinte apaga o link da anterior, venha ou não um novo convite na resposta.
  dispensarLink();
  // Para onde o e-mail foi: o que o admin digitou ao criar (o servidor grava em minúsculas), ou o que a lista
  // mostrava da conta ao redefinir. A resposta do servidor só diz se saiu.
  const destino =
    pedido.acao === 'criar'
      ? pedido.email.toLowerCase()
      : 'usuario' in pedido
        ? usuarios.value.find((u) => u.usuario === pedido.usuario)?.email
        : undefined;
  const r = await props.administrar((c) => c.acaoUsuario(pedido));
  if (r.ok) {
    status.value = aviso;
    if (r.valor.convite && (pedido.acao === 'criar' || pedido.acao === 'redefinir')) {
      link.value = {
        usuario: pedido.usuario,
        acao: pedido.acao,
        caminho: r.valor.convite,
        ...(r.valor.email === undefined ? {} : { envio: r.valor.email }),
        ...(destino ? { destino } : {})
      };
      await mostrarBlocoDoLink();
    }
    await carregar();
  } else {
    erro.value = r.mensagem;
  }
  ocupado.value = false;
}

async function criar(): Promise<void> {
  if (!loginValido(novoUsuario.value)) {
    erro.value =
      'O usuário deve ter de 3 a 32 caracteres: letras sem acento, números, ponto, hífen ou sublinhado.';
    return;
  }
  const email = novoEmail.value.trim();
  if (email === '') {
    erro.value = 'E-mail inválido.';
    return;
  }
  const login = novoUsuario.value;
  await executar({ acao: 'criar', usuario: login, email }, `Usuário ${login} criado.`);
  if (!erro.value) {
    novoUsuario.value = '';
    novoEmail.value = '';
  }
}

/** Fecha o formulário de Trocar e-mail e apaga o que estava nele, a senha atual inclusive. */
function fecharTrocaDeEmail(): void {
  editandoEmail.value = undefined;
  emailEditado.value = '';
  senhaAtualEditada.value = '';
}

async function focarBotaoTrocarEmail(login: string): Promise<void> {
  await nextTick();
  Array.from(
    secao.value?.querySelectorAll<HTMLButtonElement>('button[data-acao="trocar-email"]') ?? []
  )
    .find((botao) => botao.dataset.usuario === login)
    ?.focus();
}

/** Campo do formulário de Trocar e-mail que está aberto (só há um por vez, dentro da linha da conta). */
function campoDaTroca(nome: 'emailEditado' | 'senhaAtual'): HTMLInputElement | null | undefined {
  return secao.value?.querySelector<HTMLInputElement>(
    `form.ar-admin__trocar-email input[name="${nome}"]`
  );
}

async function abrirTrocaDeEmail(u: UsuarioAdmin): Promise<void> {
  senhaAtualEditada.value = '';
  emailEditado.value = u.email ?? '';
  editandoEmail.value = u.usuario;
  await nextTick();
  campoDaTroca('emailEditado')?.focus();
}

async function cancelarTrocaDeEmail(): Promise<void> {
  const login = editandoEmail.value;
  fecharTrocaDeEmail();
  if (login) await focarBotaoTrocarEmail(login);
}

/**
 * O servidor decide o que vale (formato, e-mail em uso, senha atual): o painel só recusa o campo vazio, sem
 * chamada. Na própria conta a senha atual vai no mesmo pedido; em branco, o servidor responde com a frase dele.
 * Falhou: o formulário fica aberto com o e-mail digitado e a senha digitada é apagada.
 */
async function trocarEmail(): Promise<void> {
  const login = editandoEmail.value;
  if (!login || ocupado.value) return;
  const email = emailEditado.value.trim();
  if (email === '') {
    erro.value = 'E-mail inválido.';
    return;
  }
  const propria = login === props.usuarioAtual;
  const senhaAtual = senhaAtualEditada.value;
  await executar(
    { acao: 'email', usuario: login, email, ...(propria ? { senhaAtual } : {}) },
    'E-mail trocado.'
  );
  senhaAtualEditada.value = '';
  if (erro.value) {
    if (propria) campoDaTroca('senhaAtual')?.focus();
    return;
  }
  fecharTrocaDeEmail();
  await focarBotaoTrocarEmail(login);
}

async function pedirConfirmacao(login: string): Promise<void> {
  confirmandoExclusao.value = login;
  await nextTick();
  botaoCancelar.value?.[0]?.focus();
}

async function excluir(login: string): Promise<void> {
  confirmandoExclusao.value = undefined;
  await executar({ acao: 'excluir', usuario: login }, `Usuário ${login} excluído.`);
}

/** EMN-F5: liga ou desliga a chave geral. O envio só sai quando ela está ligada e o CLI é chamado. */
async function alternarAvisoGeral(): Promise<void> {
  const ligado = avisoGeral.value !== true;
  await executar(
    { acao: 'avisos-geral', ligado },
    ligado ? 'Aviso de novidades ligado.' : 'Aviso de novidades desligado.'
  );
}

/**
 * EMN-F5: religar quem saiu sozinho (caminhos link, conta e pergunta) pede a confirmação antes; quem o admin desligou
 * (caminho 'painel') religa direto.
 */
async function pedirLigarAviso(u: UsuarioAdmin): Promise<void> {
  const caminho = u.avisoMudanca?.caminho;
  if (caminho === 'link' || caminho === 'conta' || caminho === 'pergunta') {
    confirmandoAvisoLigar.value = u.usuario;
    await nextTick();
    botaoCancelarAvisoLigar.value?.[0]?.focus();
    return;
  }
  await executar({ acao: 'avisos-ligar', usuario: u.usuario }, `Avisos de ${u.usuario} ligados.`);
}

async function confirmarLigarAviso(login: string): Promise<void> {
  confirmandoAvisoLigar.value = undefined;
  await executar(
    { acao: 'avisos-ligar', usuario: login, confirmacaoAlunoPediu: true },
    `Avisos de ${login} ligados, a pedido do aluno.`
  );
  // O diálogo sai do DOM com o botão focado: sem isto o foco cairia no corpo da página.
  await nextTick();
  (botaoDaConta('avisos-desligar', login) ?? tituloDaSecao.value)?.focus();
}

async function cancelarLigarAviso(login: string): Promise<void> {
  confirmandoAvisoLigar.value = undefined;
  await nextTick();
  botaoDaConta('avisos-ligar', login)?.focus();
}

async function desligarAviso(login: string): Promise<void> {
  await executar({ acao: 'avisos-desligar', usuario: login }, `Avisos de ${login} desligados.`);
}

/** O servidor grava o instante do bloqueio por uso simultâneo; o painel só mostra se ele existe. */
function estaBloqueada(u: UsuarioAdmin): boolean {
  return typeof u.bloqueadaEm === 'number';
}

/** Botão de uma ação da linha, pelo nome da conta: o foco volta a um controle que continua na tela. */
function botaoDaConta(acao: string, login: string): HTMLButtonElement | undefined {
  return Array.from(
    secao.value?.querySelectorAll<HTMLButtonElement>(`button[data-acao="${acao}"]`) ?? []
  ).find((botao) => botao.dataset.usuario === login);
}

async function pedirDesbloqueio(login: string): Promise<void> {
  confirmandoDesbloqueio.value = login;
  await nextTick();
  botaoCancelarDesbloqueio.value?.[0]?.focus();
}

async function cancelarDesbloqueio(login: string): Promise<void> {
  confirmandoDesbloqueio.value = undefined;
  await nextTick();
  botaoDaConta('desbloquear', login)?.focus();
}

/**
 * O botão Desbloquear some quando a conta sai do bloqueio: o foco vai ao Redefinir da mesma linha. Se a ação
 * falhar, a conta segue bloqueada e o foco fica no próprio Desbloquear.
 */
async function desbloquear(login: string): Promise<void> {
  confirmandoDesbloqueio.value = undefined;
  await executar({ acao: 'desbloquear', usuario: login }, `Usuário ${login} desbloqueado.`);
  await nextTick();
  (botaoDaConta('desbloquear', login) ?? botaoDaConta('redefinir', login))?.focus();
}

/**
 * Copia por `execCommand` num textarea temporário, para navegador sem clipboard API (contexto sem HTTPS seguro,
 * navegador antigo) e para quando o `writeText` é recusado. Síncrono, sem `await` antes: o gesto do toque ainda
 * vale. Devolve o foco ao botão, porque selecionar o textarea o tira de lá. O textarea sai do DOM na hora.
 */
function copiarPeloExecCommand(texto: string): boolean {
  if (typeof document.execCommand !== 'function') return false;
  const foco = document.activeElement;
  const area = document.createElement('textarea');
  area.value = texto;
  area.readOnly = true;
  area.setAttribute('aria-hidden', 'true');
  area.style.position = 'fixed';
  area.style.top = '0';
  area.style.left = '0';
  area.style.opacity = '0';
  area.style.fontSize = '16px';
  document.body.appendChild(area);
  try {
    area.select();
    area.setSelectionRange(0, texto.length);
    return document.execCommand('copy');
  } catch {
    return false;
  } finally {
    area.remove();
    if (foco instanceof HTMLElement) foco.focus({ preventScroll: true });
  }
}

function avisarCopiado(): void {
  mostrarCampoManual.value = false;
  copiaAvisada.value = 'Link copiado.';
}

/** Nada copiou: o endereço vai para um campo já selecionado, para a pessoa copiar com o toque longo ou com Ctrl+C. */
async function oferecerCopiaManual(): Promise<void> {
  mostrarCampoManual.value = true;
  copiaAvisada.value = 'Não foi possível copiar. Selecione o link e copie à mão.';
  await nextTick();
  campoManual.value?.focus();
  campoManual.value?.select();
  campoManual.value?.setSelectionRange(0, enderecoDoLink.value.length);
}

/**
 * Cascata: `writeText`, depois `execCommand`, e por fim o campo selecionado. Sem clipboard API, o `execCommand`
 * roda já na chamada do clique, sem `await` antes, que é o que mantém o gesto do usuário no Safari e no Chrome
 * Android.
 */
async function copiar(): Promise<void> {
  if (!link.value) return;
  const texto = enderecoDoLink.value;
  const area = navigator.clipboard;
  if (!area?.writeText) {
    if (copiarPeloExecCommand(texto)) avisarCopiado();
    else await oferecerCopiaManual();
    return;
  }
  try {
    await area.writeText(texto);
    avisarCopiado();
  } catch {
    if (copiarPeloExecCommand(texto)) avisarCopiado();
    else await oferecerCopiaManual();
  }
}

function dispensarLink(): void {
  link.value = undefined;
  copiaAvisada.value = '';
  mostrarCampoManual.value = false;
}

/**
 * O foco estava no bloco; sem destino ele cairia no corpo da página. Vai ao que gerou o link, quando ainda existe
 * (o Redefinir daquela conta, ou o campo Usuário do formulário de criar); senão ao título da seção. Só aqui, no
 * botão: as ações seguintes e o desmonte também dispensam o link e não mexem no foco.
 */
async function jaEnviei(): Promise<void> {
  const origem = link.value;
  dispensarLink();
  await nextTick();
  const botaoDaConta = Array.from(
    secao.value?.querySelectorAll<HTMLButtonElement>('button[data-acao="redefinir"]') ?? []
  ).find((botao) => botao.dataset.usuario === origem?.usuario);
  const destino = origem?.acao === 'criar' ? campoNovoUsuario.value : botaoDaConta;
  (destino ?? tituloDaSecao.value)?.focus();
}

function atualizar(): void {
  void carregar();
}

onMounted(() => {
  void carregar();
});
onBeforeUnmount(() => {
  dispensarLink();
  fecharTrocaDeEmail();
});
</script>

<template>
  <section ref="secao" class="ar-admin" aria-labelledby="ar-admin-titulo">
    <h2 id="ar-admin-titulo" ref="tituloDaSecao" tabindex="-1">Administração de usuários</h2>

    <p v-if="erro" class="ar-alerta ar-alerta--erro" role="alert">{{ erro }}</p>
    <p class="ar-visualmente-oculto" role="status" aria-live="polite">{{ status }}</p>

    <section class="ar-admin__avisos" :aria-labelledby="`${idBase}-avisos-titulo`">
      <h3 :id="`${idBase}-avisos-titulo`">Aviso de novidades</h3>
      <p :id="`${idBase}-avisos-estado`">
        O aviso de novidades está
        <strong>{{
          avisoGeral === undefined ? 'carregando' : avisoGeral ? 'ligado' : 'desligado'
        }}</strong
        >. Com a chave desligada, nenhum e-mail de novidades sai, para ninguém.
      </p>
      <button
        type="button"
        class="ar-botao"
        data-acao="avisos-geral"
        :aria-describedby="`${idBase}-avisos-estado`"
        :disabled="avisoGeral === undefined"
        @click="alternarAvisoGeral"
      >
        {{ avisoGeral ? 'Desligar o aviso geral' : 'Ligar o aviso geral' }}
      </button>
    </section>

    <div
      v-if="link"
      ref="blocoDoLink"
      class="ar-alerta ar-alerta--aviso ar-admin__convite"
      role="status"
      tabindex="-1"
    >
      <p>{{ tituloDoLink }}</p>
      <p>
        <code class="ar-admin__link">{{ enderecoDoLink }}</code>
      </p>
      <p>Ele só aparece agora, vale por 48 horas e uma vez só. Envie por um canal privado.</p>
      <p v-if="fraseDoEnvio">{{ fraseDoEnvio }}</p>
      <p v-if="copiaAvisada">{{ copiaAvisada }}</p>
      <div v-if="mostrarCampoManual" class="ar-campo">
        <label :for="`${idBase}-link-manual`">Endereço do convite</label>
        <input
          :id="`${idBase}-link-manual`"
          ref="campoManual"
          data-acao="campo-link"
          type="text"
          readonly
          :value="enderecoDoLink"
          autocomplete="off"
          spellcheck="false"
        />
      </div>
      <div class="ar-admin__acoes-aviso">
        <button type="button" class="ar-botao" data-acao="copiar" @click="copiar">
          Copiar link
        </button>
        <button type="button" class="ar-botao" data-acao="dispensar" @click="jaEnviei">
          Já enviei
        </button>
      </div>
    </div>

    <form class="ar-cartao ar-admin__criar" novalidate @submit.prevent="criar">
      <h3>Novo usuário</h3>
      <div class="ar-campo">
        <label :for="`${idBase}-novo`">Usuário</label>
        <input
          :id="`${idBase}-novo`"
          ref="campoNovoUsuario"
          v-model="novoUsuario"
          name="novoUsuario"
          type="text"
          autocomplete="off"
          autocapitalize="none"
          spellcheck="false"
        />
      </div>
      <div class="ar-campo">
        <label :for="`${idBase}-novo-email`">E-mail</label>
        <input
          :id="`${idBase}-novo-email`"
          v-model="novoEmail"
          name="novoEmail"
          type="email"
          autocomplete="off"
          autocapitalize="none"
          spellcheck="false"
          required
        />
      </div>
      <button
        type="submit"
        class="ar-botao ar-botao--primario"
        :aria-disabled="ocupado ? 'true' : undefined"
      >
        Criar usuário
      </button>
    </form>

    <div class="ar-admin__atualizar">
      <button type="button" class="ar-botao" @click="atualizar">Atualizar</button>
      <p v-if="atualizadoEm" class="ar-admin__hora">Atualizado às {{ atualizadoEm }}</p>
    </div>
    <p v-if="carregando" role="status">Carregando usuários…</p>
    <div
      v-else
      ref="regiaoDaTabela"
      class="ar-tabela-rolavel"
      role="region"
      aria-label="Tabela de usuários"
      :tabindex="tabindexDaTabela"
    >
      <table class="ar-tabela">
        <caption>
          Usuários com acesso ao site
        </caption>
        <thead>
          <tr>
            <th scope="col">Usuário</th>
            <th scope="col">Papel</th>
            <th scope="col">E-mail</th>
            <th scope="col">Estado</th>
            <th scope="col">Último acesso</th>
            <th scope="col">Ações</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="u in usuarios" :key="u.usuario">
            <th scope="row">
              <span class="ar-led" :class="classeDoLed(u.conectado)" aria-hidden="true"></span>
              <!-- Só o nome: o botão de trocar e-mail o usa como nome acessível, sem o estado da luz. -->
              <span :id="`${idBase}-nome-${u.usuario}`">{{ u.usuario }}</span>
              <span class="ar-visualmente-oculto ar-led-texto">{{
                textoDaSessao(u.conectado)
              }}</span>
            </th>
            <td data-rotulo="Papel">{{ u.admin ? 'Administrador' : 'Participante' }}</td>
            <td data-rotulo="E-mail">{{ u.email ?? '' }}</td>
            <td data-rotulo="Estado">
              {{ textoDoEstado(u) }}
            </td>
            <td data-rotulo="Último acesso">{{ formatarDataHora(u.ultimoLogin) }}</td>
            <td data-rotulo="Ações">
              <form
                v-if="editandoEmail === u.usuario"
                class="ar-admin__acoes ar-admin__trocar-email"
                novalidate
                @submit.prevent="trocarEmail"
              >
                <div class="ar-campo">
                  <label :for="`${idBase}-email-editado`">E-mail</label>
                  <input
                    :id="`${idBase}-email-editado`"
                    v-model="emailEditado"
                    name="emailEditado"
                    type="email"
                    autocomplete="off"
                    autocapitalize="none"
                    spellcheck="false"
                    required
                  />
                </div>
                <div v-if="u.usuario === usuarioAtual" class="ar-campo">
                  <label :for="`${idBase}-senha-atual`">Senha atual</label>
                  <input
                    :id="`${idBase}-senha-atual`"
                    v-model="senhaAtualEditada"
                    name="senhaAtual"
                    type="password"
                    autocomplete="current-password"
                    required
                  />
                </div>
                <button
                  type="submit"
                  class="ar-botao ar-botao--primario"
                  data-acao="salvar-email"
                  :aria-disabled="ocupado ? 'true' : undefined"
                >
                  Trocar e-mail
                </button>
                <button
                  type="button"
                  class="ar-botao"
                  data-acao="cancelar-email"
                  @click="cancelarTrocaDeEmail"
                >
                  Cancelar
                </button>
              </form>
              <div v-else-if="u.usuario === usuarioAtual" class="ar-admin__acoes">
                <span>Sua conta</span>
                <button
                  :id="`${idBase}-trocar-${u.usuario}`"
                  type="button"
                  class="ar-botao"
                  data-acao="trocar-email"
                  :data-usuario="u.usuario"
                  :aria-labelledby="`${idBase}-trocar-${u.usuario} ${idBase}-nome-${u.usuario}`"
                  @click="abrirTrocaDeEmail(u)"
                >
                  Trocar e-mail
                </button>
              </div>
              <template v-else>
                <div
                  v-if="confirmandoExclusao === u.usuario"
                  class="ar-admin__confirmar"
                  role="group"
                  :aria-label="`Confirmar exclusão de ${u.usuario}`"
                >
                  <p>Excluir {{ u.usuario }}? Não dá para desfazer.</p>
                  <button
                    ref="botaoCancelar"
                    type="button"
                    class="ar-botao"
                    data-acao="cancelar"
                    @click="confirmandoExclusao = undefined"
                  >
                    Cancelar
                  </button>
                  <button
                    type="button"
                    class="ar-botao ar-botao--perigo"
                    data-acao="confirmar-exclusao"
                    @click="excluir(u.usuario)"
                  >
                    Excluir
                  </button>
                </div>
                <div
                  v-else-if="confirmandoDesbloqueio === u.usuario"
                  class="ar-admin__confirmar"
                  role="group"
                  :aria-label="`Confirmar desbloqueio de ${u.usuario}`"
                >
                  <p>Desbloquear esta conta?</p>
                  <button
                    ref="botaoCancelarDesbloqueio"
                    type="button"
                    class="ar-botao"
                    data-acao="cancelar-desbloqueio"
                    @click="cancelarDesbloqueio(u.usuario)"
                  >
                    Cancelar
                  </button>
                  <button
                    type="button"
                    class="ar-botao ar-botao--primario"
                    data-acao="confirmar-desbloqueio"
                    @click="desbloquear(u.usuario)"
                  >
                    Desbloquear
                  </button>
                </div>
                <div
                  v-else-if="confirmandoAvisoLigar === u.usuario"
                  class="ar-admin__confirmar"
                  role="alertdialog"
                  :aria-labelledby="`${idBase}-aviso-${u.usuario}`"
                  :aria-describedby="`${idBase}-efeito-${u.usuario}`"
                  @keydown.esc="cancelarLigarAviso(u.usuario)"
                >
                  <p :id="`${idBase}-aviso-${u.usuario}`">O aluno pediu para voltar a receber?</p>
                  <p :id="`${idBase}-efeito-${u.usuario}`">
                    Ao religar, o aviso de novidades volta a chegar a este aluno por e-mail.
                  </p>
                  <button
                    ref="botaoCancelarAvisoLigar"
                    type="button"
                    class="ar-botao"
                    data-acao="cancelar-avisos-ligar"
                    @click="cancelarLigarAviso(u.usuario)"
                  >
                    Cancelar
                  </button>
                  <button
                    type="button"
                    class="ar-botao ar-botao--primario"
                    data-acao="confirmar-avisos-ligar"
                    @click="confirmarLigarAviso(u.usuario)"
                  >
                    Sim, religar os avisos
                  </button>
                </div>
                <div v-else class="ar-admin__acoes">
                  <button
                    v-if="u.avisoNovidades === false"
                    type="button"
                    class="ar-botao"
                    data-acao="avisos-ligar"
                    :data-usuario="u.usuario"
                    :aria-label="`Ligar avisos de ${u.usuario}`"
                    @click="pedirLigarAviso(u)"
                  >
                    Ligar avisos
                  </button>
                  <button
                    v-else
                    type="button"
                    class="ar-botao"
                    data-acao="avisos-desligar"
                    :data-usuario="u.usuario"
                    :aria-label="`Desligar avisos de ${u.usuario}`"
                    @click="desligarAviso(u.usuario)"
                  >
                    Desligar avisos
                  </button>
                  <button
                    v-if="estaBloqueada(u)"
                    type="button"
                    class="ar-botao"
                    data-acao="desbloquear"
                    :data-usuario="u.usuario"
                    :aria-label="`Desbloquear ${u.usuario}`"
                    @click="pedirDesbloqueio(u.usuario)"
                  >
                    Desbloquear
                  </button>
                  <button
                    type="button"
                    class="ar-botao"
                    data-acao="redefinir"
                    :data-usuario="u.usuario"
                    :aria-label="`Redefinir senha de ${u.usuario}`"
                    @click="
                      executar(
                        { acao: 'redefinir', usuario: u.usuario },
                        `Senha de ${u.usuario} redefinida.`
                      )
                    "
                  >
                    Redefinir senha
                  </button>
                  <button
                    :id="`${idBase}-trocar-${u.usuario}`"
                    type="button"
                    class="ar-botao"
                    data-acao="trocar-email"
                    :data-usuario="u.usuario"
                    :aria-labelledby="`${idBase}-trocar-${u.usuario} ${idBase}-nome-${u.usuario}`"
                    @click="abrirTrocaDeEmail(u)"
                  >
                    Trocar e-mail
                  </button>
                  <button
                    v-if="u.ativo"
                    type="button"
                    class="ar-botao"
                    data-acao="desativar"
                    :data-usuario="u.usuario"
                    :aria-label="`Desativar ${u.usuario}`"
                    @click="
                      executar(
                        { acao: 'desativar', usuario: u.usuario },
                        `Usuário ${u.usuario} desativado.`
                      )
                    "
                  >
                    Desativar
                  </button>
                  <button
                    v-else
                    type="button"
                    class="ar-botao"
                    data-acao="ativar"
                    :data-usuario="u.usuario"
                    :aria-label="`Ativar ${u.usuario}`"
                    @click="
                      executar(
                        { acao: 'ativar', usuario: u.usuario },
                        `Usuário ${u.usuario} ativado.`
                      )
                    "
                  >
                    Ativar
                  </button>
                  <button
                    type="button"
                    class="ar-botao ar-botao--perigo"
                    data-acao="excluir"
                    :data-usuario="u.usuario"
                    :aria-label="`Excluir ${u.usuario}`"
                    @click="pedirConfirmacao(u.usuario)"
                  >
                    Excluir
                  </button>
                </div>
              </template>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>
