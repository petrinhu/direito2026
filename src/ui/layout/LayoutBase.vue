<script setup lang="ts">
import {
  computed,
  nextTick,
  onBeforeUnmount,
  onMounted,
  provide,
  ref,
  shallowRef,
  watch
} from 'vue';
import { caminhoEmAreaRestrita } from '@/app/curriculo/areaRestrita';
import type { Curriculo } from '@/core/curriculo/tipos';
import type { RepositorioProgresso } from '@/core/progresso/tipos';
import type { StoreTema } from '@/app/stores/tema';
import type { StoreBusca } from '@/app/stores/busca';
import type { StoreModoAdaptado } from '@/app/stores/modoAdaptado';
import BarraTopo from './BarraTopo.vue';
import Rodape from './Rodape.vue';
import MenuCurriculo from '../componentes/MenuCurriculo.vue';
import AvisoArmazenamento from '../componentes/AvisoArmazenamento.vue';
import AvisoLegal from '../componentes/AvisoLegal.vue';
import QuadroProva from '../componentes/QuadroProva.vue';
import BotaoHome from '../componentes/BotaoHome.vue';
import { CHAVE_ALVO_QUADRO_APOS_TITULO } from '../componentes/alvoQuadroProva';
import { CONSULTA_CELULAR, useEsconderAoRolar } from '../composables/esconderAoRolar';

const props = withDefaults(
  defineProps<{
    curriculo: Curriculo;
    caminhoAtual: string;
    repositorio: RepositorioProgresso;
    storeTema: StoreTema;
    storeBusca: StoreBusca;
    storeModoAdaptado: StoreModoAdaptado;
    /**
     * Faixa de topo: a página (só a inicial) preenche por Teleport o alvo
     * `#faixa-do-layout`, de lado a lado, logo abaixo do cabeçalho e por cima
     * da coluna da barra lateral. Sem a faixa, o layout fica como sempre.
     */
    comFaixa?: boolean;
    /** Login de quem está logado (bloco da conta do menu); vazio = ninguém. */
    usuario?: string;
    /** Administrador vê Gerenciar usuários no menu. */
    admin?: boolean;
  }>(),
  { comFaixa: false, usuario: '', admin: false }
);

// Aviso legal e quadro de prova não aparecem na área restrita. O aviso de
// armazenamento aparece em todo o site: o texto dele vale nas duas áreas (LU-F3.5).
const emAreaRestrita = computed(() => caminhoEmAreaRestrita(props.curriculo, props.caminhoAtual));

// A página inicial tem caminho vazio (App.vue passa route.path sem a barra inicial).
// Lá o botão Home não aparece: a própria página já é a home.
const naPaginaInicial = computed(() => props.caminhoAtual === '');
// Na página do calendário o quadro de contagem começa minimizado, sem escolha
// gravada (ordem do orquestrador, para ratificação do líder, 20/10/2026).
const naPaginaDoCalendario = computed(() => props.caminhoAtual === 'calendario');
// KELSEN-JUMP: na página do jogo o quadro de prova também começa minimizado, para o jogo e a lição
// de fim de partida ficarem inteiros na tela a 360 px. Só essa rota muda; as outras seguem como antes.
const naPaginaDoJogo = computed(() => props.caminhoAtual === 'kelsen-jump');
// No modo adaptado o quadro de prova não flutua: vai para o topo da coluna de conteúdo, em espaço
// próprio do fluxo (AV3-F0f, decisão do CPO a ratificar pelo líder). É a mesma instância, só muda o
// lugar, por Teleport. Fora do modo, o quadro segue na pilha inferior, como sempre.
const cartaoNoConteudo = computed(() => props.storeModoAdaptado.efetivo.value);
// E2E-G1A-ADAPTADO (decisão do CTO de 20/11/2026, a ratificar pelo líder): na página de unidade o quadro
// vai para logo depois do título, ainda dentro de main, para o título caber na primeira tela. A página
// entrega esse lugar (AlvoQuadroProva.vue). O alvo é o próprio elemento, não um seletor, para que uma
// página nova nunca herde o alvo de uma página que já saiu. Sem ele, vale o topo do conteúdo.
const alvoAposTitulo = shallowRef<HTMLElement | null>(null);
provide(CHAVE_ALVO_QUADRO_APOS_TITULO, (elemento) => {
  alvoAposTitulo.value = elemento;
});
const alvoDoQuadro = computed<string | HTMLElement>(
  () => alvoAposTitulo.value ?? '#quadro-prova-do-conteudo'
);
// Só no calendário, com o quadro expandido, ele vai ao topo da coluna de conteúdo (CAL-QUADRO-1280,
// decisão do líder, 21/11/2026: "Quadro no topo, só no calendário"). Assim não cobre o rótulo da grade
// nem fica sobre a rolagem. Minimizado, segue na pilha inferior, como em todas as páginas.
const quadroMinimizado = ref(true);
const quadroNoTopoDoCalendario = computed(
  () => naPaginaDoCalendario.value && !quadroMinimizado.value
);
const quadroNoConteudo = computed(() => cartaoNoConteudo.value || quadroNoTopoDoCalendario.value);

function aoMudarMinimizadoDoQuadro(minimizado: boolean): void {
  quadroMinimizado.value = minimizado;
}

const emit = defineEmits<{ buscar: [string]; sair: [] }>();

const gavetaAberta = ref(false);
const gavetaRef = ref<HTMLElement | undefined>();

// Pendência da onda (não fazia parte da especificação original): com a
// gaveta aberta em tela estreita, o foco do teclado não pode escapar para
// o conteúdo atrás dela (WCAG 2.4.3 Ordem de foco / prática de diálogo
// modal do WAI-ARIA Authoring Practices), e fechar devolve o foco a quem
// abriu, nunca deixa o foco "perdido" no topo da página.
const SELETOR_FOCAVEL = 'a[href], button:not([disabled]), [tabindex]:not([tabindex="-1"])';
let elementoAntesDeAbrir: HTMLElement | null = null;

function elementosFocaveis(): HTMLElement[] {
  if (!gavetaRef.value) return [];
  return Array.from(gavetaRef.value.querySelectorAll<HTMLElement>(SELETOR_FOCAVEL));
}

function abrirGaveta(): void {
  elementoAntesDeAbrir = document.activeElement as HTMLElement | null;
  gavetaAberta.value = true;
  nextTick(() => {
    elementosFocaveis()[0]?.focus();
  });
}

// Deslize de fechar, igual à transição de transform do CSS (--transicao-rapida, 150 ms).
const DURACAO_DO_DESLIZE_MS = 150;
const saindo = ref(false);
let fimDoDeslize: number | undefined;

/**
 * Fecha pela pessoa (botão, Esc, véu, link, Voltar): a gaveta segue visível durante o deslize e só
 * então sai da ordem de Tab. A troca de largura com a gaveta fechada não passa por aqui: ela fica
 * oculta já no primeiro quadro (AV3-F0g, E2).
 */
function fecharComDeslize(): void {
  gavetaAberta.value = false;
  saindo.value = true;
  window.clearTimeout(fimDoDeslize);
  fimDoDeslize = window.setTimeout(() => {
    saindo.value = false;
  }, DURACAO_DO_DESLIZE_MS);
}

function fecharGaveta(): void {
  fecharComDeslize();
  elementoAntesDeAbrir?.focus();
  elementoAntesDeAbrir = null;
}

/**
 * Fechar por navegação (link do menu ou Voltar do navegador) não devolve o foco ao botão de
 * abrir: o foco vai ao conteúdo (AV3-F0e). Vai já aqui, no clique, e não só depois da troca de
 * rota: o link da página atual não troca de rota, e sem isso o foco ficaria no link dentro da
 * gaveta já fechada (AV3-F0g, ii).
 */
function fecharPorNavegacao(): void {
  fecharComDeslize();
  elementoAntesDeAbrir = null;
  document.getElementById('conteudo-principal')?.focus({ preventScroll: true });
}

/**
 * Cruzar para largura de desktop com a gaveta aberta: ela vira barra lateral fixa na hora, sem deslize.
 * Se o foco estava no botão Fechar menu (que some) ou se perdeu no body, vai ao primeiro focável da
 * gaveta que não seja esse botão. Sem isso o véu e a armadilha de Tab continuariam ativos no desktop.
 */
function fecharPorLargura(): void {
  gavetaAberta.value = false;
  saindo.value = false;
  window.clearTimeout(fimDoDeslize);
  elementoAntesDeAbrir = null;
  const ativo = document.activeElement;
  if (
    ativo === null ||
    ativo === document.body ||
    ativo.classList.contains('layout-base__fechar-gaveta')
  ) {
    elementosFocaveis()
      .find((elemento) => !elemento.classList.contains('layout-base__fechar-gaveta'))
      ?.focus();
  }
}

let consultaGaveta: ReturnType<typeof window.matchMedia> | undefined;

function aoMudarLarguraDaGaveta(evento: { readonly matches: boolean }): void {
  if (!evento.matches && gavetaAberta.value) fecharPorLargura();
}

/** Link da página atual não troca de rota, então não muda caminhoAtual: o clique cobre esse caso. */
function aoCliqueNaGaveta(evento: MouseEvent): void {
  if (evento.target instanceof window.Element && evento.target.closest('a[href]')) {
    fecharPorNavegacao();
  }
}

watch(
  () => props.caminhoAtual,
  () => {
    if (gavetaAberta.value) fecharPorNavegacao();
  }
);

function aoTeclaNaGaveta(evento: KeyboardEvent): void {
  if (evento.key === 'Escape') {
    fecharGaveta();
    return;
  }
  if (evento.key !== 'Tab') return;
  // Com a gaveta fechada (desktop: barra lateral fixa) o Tab segue a ordem natural da página.
  // Prender o foco aqui deixa quem navega pelo teclado sem chegar ao conteúdo (WCAG 2.1.2).
  if (!gavetaAberta.value) return;

  const focaveis = elementosFocaveis();
  if (focaveis.length === 0) {
    evento.preventDefault();
    return;
  }
  const primeiro = focaveis[0]!;
  const ultimo = focaveis[focaveis.length - 1]!;
  if (evento.shiftKey && document.activeElement === primeiro) {
    evento.preventDefault();
    ultimo.focus();
  } else if (!evento.shiftKey && document.activeElement === ultimo) {
    evento.preventDefault();
    primeiro.focus();
  }
}

/**
 * Recuo de rolagem pela pilha inferior (quadro de contagem e botão Home). A pilha é sticky e
 * fica 16 px acima da base da janela (--esp-4), então cobre a altura dela mais essa folga. O
 * recuo de 8 px a mais é o respiro. Assim o campo focado, rolado para a vista, nunca fica
 * escondido atrás da pilha (WCAG 2.4.11, técnica C43). Decisão do líder: "nunca cobre campo nem
 * menu" (07/11/2026), executada como opção A, para ratificação (L-15).
 */
const FOLGA_DE_BAIXO_PX = 16;
const RESPIRO_PX = 8;
const pilhaRef = ref<HTMLElement>();
// FLUTUANTES-ROLAGEM: no celular a pilha some ao rolar para baixo; inert tira-a do Tab enquanto some.
const pilhaEscondida = useEsconderAoRolar(pilhaRef);
let observadorPilha: InstanceType<typeof window.ResizeObserver> | undefined;

function publicarRecuoDaPilha(altura: number): void {
  document.documentElement.style.scrollPaddingBottom =
    altura > 0 ? `${altura + FOLGA_DE_BAIXO_PX + RESPIRO_PX}px` : '';
}

/**
 * Foco de teclado sob o cartão "Faltam N dias" (WCAG 2.4.11, LU-F5.1-N1). O navegador rola ao focar só
 * quando o elemento não está visível na janela inteira, e não conta o cartão fixo, então um foco
 * parcialmente visível fica sob ele. Este recuo rola o mínimo para o foco ficar fora do cartão, com até
 * 24 px de respiro. Se o foco for mais alto que a área livre, rola até o topo dele ficar abaixo do
 * cabeçalho. A área livre usa a altura de repouso do cabeçalho (offsetHeight): ele some ao descer e volta
 * ao subir, então medir pelo retângulo do momento daria um topo que ele cobre depois.
 * Não move nem minimiza o cartão. Só age sobre foco por teclado (última entrada e :focus-visible) e ignora
 * elemento em camada fixa (gaveta, cabeçalho), que a rolagem da janela não move.
 */
const RESPIRO_DO_FOCO_PX = 24;
let ultimaEntradaFoiTeclado = false;

function registrarTeclado(): void {
  ultimaEntradaFoiTeclado = true;
}

function registrarPonteiro(): void {
  ultimaEntradaFoiTeclado = false;
}

function estaEmCamadaFixa(alvo: HTMLElement): boolean {
  for (let no: HTMLElement | null = alvo; no; no = no.parentElement) {
    if (getComputedStyle(no).position === 'fixed') return true;
  }
  return false;
}

function rolarFocoParaFora(alvo: HTMLElement): void {
  if (!ultimaEntradaFoiTeclado || pilhaEscondida.value || !alvo.matches(':focus-visible')) return;
  if (estaEmCamadaFixa(alvo)) return;
  const cartao = document.querySelector<HTMLElement>('aside.quadro-prova');
  if (!cartao || cartao.contains(alvo) || pilhaRef.value?.contains(alvo)) return;
  const c = cartao.getBoundingClientRect();
  const r = alvo.getBoundingClientRect();
  if (!(r.left < c.right && r.right > c.left)) return;
  const cabecalho = document.querySelector<HTMLElement>('header.barra-topo');
  const topoLivre = cabecalho?.offsetHeight ?? 0;
  const area = c.top - topoLivre;
  const estilo = getComputedStyle(alvo);
  const contorno =
    estilo.outlineStyle === 'none'
      ? 0
      : parseFloat(estilo.outlineWidth) + parseFloat(estilo.outlineOffset);
  const topoDoContorno = r.top - contorno;
  let delta = 0;
  if (r.height <= area) {
    const limite = c.top - Math.min(RESPIRO_DO_FOCO_PX, area - r.height);
    if (topoDoContorno < topoLivre) delta = topoDoContorno - topoLivre;
    else if (r.bottom > limite) delta = r.bottom - limite;
  } else if (topoDoContorno < topoLivre || topoDoContorno > c.top) {
    delta = topoDoContorno - topoLivre;
  }
  if (delta === 0) return;
  const reduzirMovimento = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  window.scrollBy({ top: delta, behavior: reduzirMovimento ? 'auto' : 'smooth' });
}

function aoReceberFoco(evento: FocusEvent): void {
  if (evento.target instanceof HTMLElement) rolarFocoParaFora(evento.target);
}

onMounted(() => {
  if (typeof window.matchMedia === 'function') {
    consultaGaveta = window.matchMedia(CONSULTA_CELULAR);
    consultaGaveta.addEventListener('change', aoMudarLarguraDaGaveta);
  }
  document.addEventListener('focusin', aoReceberFoco);
  document.addEventListener('keydown', registrarTeclado, true);
  document.addEventListener('pointerdown', registrarPonteiro, true);
  const pilha = pilhaRef.value;
  if (!pilha) return;
  publicarRecuoDaPilha(pilha.offsetHeight);
  if (typeof window.ResizeObserver === 'function') {
    observadorPilha = new window.ResizeObserver(() => publicarRecuoDaPilha(pilha.offsetHeight));
    observadorPilha.observe(pilha);
  }
});

onBeforeUnmount(() => {
  consultaGaveta?.removeEventListener('change', aoMudarLarguraDaGaveta);
  document.removeEventListener('focusin', aoReceberFoco);
  document.removeEventListener('keydown', registrarTeclado, true);
  document.removeEventListener('pointerdown', registrarPonteiro, true);
  window.clearTimeout(fimDoDeslize);
  observadorPilha?.disconnect();
  observadorPilha = undefined;
  document.documentElement.style.removeProperty('scroll-padding-bottom');
});
</script>

<template>
  <a href="#conteudo-principal" class="layout-base__pular">Pular para o conteúdo</a>
  <BarraTopo
    :curriculo="curriculo"
    :caminho-atual="caminhoAtual"
    :store-tema="storeTema"
    :store-busca="storeBusca"
    :store-modo-adaptado="storeModoAdaptado"
    :na-pagina-inicial="naPaginaInicial"
    :gaveta-aberta="gavetaAberta"
    @abrir-gaveta="abrirGaveta"
    @buscar="(termo) => emit('buscar', termo)"
  />
  <!--
    Topo do conteúdo, logo abaixo da barra: o aviso de armazenamento vem primeiro (decisão do líder,
    07/11/2026: bloco no alto da página, que rola com ela), e depois a faixa da página inicial. O
    recuo do cabeçalho fixo está aqui, não na faixa nem no corpo.
  -->
  <div class="layout-base__topo">
    <AvisoArmazenamento :repositorio="repositorio" />
    <div v-if="comFaixa" id="faixa-do-layout" class="layout-base__faixa" />
  </div>
  <div class="layout-base__corpo" :class="{ 'layout-base__corpo--com-faixa': comFaixa }">
    <div v-if="gavetaAberta" class="layout-base__sobreposicao" @click="fecharGaveta" />
    <aside
      id="gaveta-do-curriculo"
      ref="gavetaRef"
      class="layout-base__gaveta"
      :class="{
        'layout-base__gaveta--aberta': gavetaAberta,
        'layout-base__gaveta--saindo': saindo
      }"
      @keydown="aoTeclaNaGaveta"
      @click="aoCliqueNaGaveta"
    >
      <!-- Primeiro item focável da gaveta: o foco do teclado entra por ele ao abrir (AV3-F0e). -->
      <button type="button" class="layout-base__fechar-gaveta" @click="fecharGaveta">
        Fechar menu
      </button>
      <MenuCurriculo
        :curriculo="curriculo"
        :caminho-atual="caminhoAtual"
        :usuario="usuario"
        :admin="admin"
        @sair="emit('sair')"
      />
    </aside>
    <main id="conteudo-principal" tabindex="-1" class="layout-base__conteudo">
      <!-- Alvo do quadro de prova no topo do conteúdo (modo adaptado e calendário expandido). Vazio, sem altura. -->
      <div id="quadro-prova-do-conteudo" class="layout-base__quadro-do-conteudo" />
      <slot />
    </main>
  </div>
  <!--
    Aviso legal (ordem do líder, 20/10/2026): fica FORA do Rodape de propósito,
    porque o rodapé some na impressão (display:none em @media print) e o aviso
    tem de aparecer no papel. Mesmo critério de área restrita do quadro: não
    aparece na cadeira Interdisciplinar.
  -->
  <AvisoLegal v-if="!emAreaRestrita" />
  <Rodape :repositorio="repositorio" />
  <!--
    Pilha inferior: quadro de contagem e botão Home. Os dois são sticky dentro desta caixa (que é
    sticky no fim do documento), então ficam empilhados e nunca se sobrepõem nem cobrem o conteúdo
    do fim da página. O botão Home vai por último, no canto inferior direito, abaixo do quadro.
    No modo adaptado os dois saem da pilha (cada um pelo próprio Teleport) e seguem no fluxo: o
    Home vai logo depois do cartão, para não cobri-lo ao rolar (ordem do CPO, ratificada pelo líder
    em 25/11/2026).
  -->
  <div
    ref="pilhaRef"
    class="layout-base__inferior"
    :class="{ 'layout-base__inferior--escondida': pilhaEscondida }"
    :inert="pilhaEscondida"
  >
    <!-- O quadro de prova não aparece na área restrita (ordem do líder, 20/10/2026). -->
    <Teleport :to="alvoDoQuadro" :disabled="!quadroNoConteudo">
      <QuadroProva
        v-if="!emAreaRestrita"
        :minimizado-por-padrao="naPaginaDoCalendario || naPaginaDoJogo"
        @mudou-minimizado="aoMudarMinimizadoDoQuadro"
      />
    </Teleport>
    <!--
      Só o modo adaptado move o Home, e só para o mesmo alvo do cartão, depois dele (o Teleport do
      cartão vem antes, então o Home entra logo depois). Fora do modo, nem o calendário com o quadro
      expandido o move: o Home fica na pilha, como sempre.
    -->
    <Teleport :to="alvoDoQuadro" :disabled="!cartaoNoConteudo">
      <nav
        v-if="!naPaginaInicial"
        class="layout-base__nav-home"
        aria-label="Atalho da página inicial"
      >
        <BotaoHome />
      </nav>
    </Teleport>
  </div>
</template>

<style scoped>
.layout-base__pular {
  position: absolute;
  left: -9999px;
  top: 0;
  z-index: 100;
  background: var(--cor-fundo-elevado, #fff);
  padding: var(--esp-3, 0.75rem);
}

.layout-base__pular:focus {
  left: var(--esp-3, 0.75rem);
  top: var(--esp-3, 0.75rem);
  /* A11Y-FOCO-ACHADOS: na Leitura ampliada o anel de fora passava da janela a 360. Por dentro da caixa. */
  outline-offset: calc(var(--foco-espessura, 2px) * -1);
}

.layout-base__corpo {
  display: flex;
  /* BarraTopo.vue virou position:fixed (cabeçalho recolhível, ordem do
     líder, 22/09/2026): sem este respiro o conteúdo nasceria coberto
     pela faixa. A folga extra (esp-2) absorve a onda + o fio de
     progresso, que ficam pendurados um pouco abaixo do cabeçalho. */
  padding-top: var(--esp-2, 0.5rem);
}

.layout-base__gaveta {
  width: var(--largura-sidebar, 280px);
  flex-shrink: 0;
  /* Par dedicado da lateral (achado do líder, 22/09/2026): fundo escuro
     nos dois temas, por desenho, então nunca uma variável que inverte
     com o tema (--cor-primaria-escura e --cor-texto-invertido colapsavam
     no mesmo valor no tema escuro, texto sumindo). */
  background: var(--cor-sidebar-fundo, #0d2440);
  color: var(--cor-sidebar-texto, #faf9f5);
  min-height: 100dvh;
  min-height: 100vh;
}

.layout-base__conteudo {
  flex: 1;
  min-width: 0;
}

/* Pilha inferior (quadro de contagem + botão Home). Sticky e no fluxo do documento: reserva a
   própria altura no fim da página. pointer-events: none deixa passar o clique pelo vão
   transparente; os filhos reativam o próprio toque. */
/* z-index 50: abaixo da barra do topo (60), do véu da gaveta (80) e da gaveta (90), para que a
   pilha nunca cubra os controles do cabeçalho e do menu (QA F5.1). */
.layout-base__inferior {
  position: sticky;
  bottom: var(--esp-4, 1rem);
  z-index: 50;
  display: flex;
  flex-direction: column;
  gap: var(--esp-3, 0.75rem);
  pointer-events: none;
}

.layout-base__inferior > * {
  pointer-events: auto;
}

/* FLUTUANTES-ROLAGEM: no celular a pilha sai pela base ao rolar para baixo e volta ao subir ou
   parar. O transform some para fora da tela; visibility tira o conteúdo da árvore de acessibilidade. */
@media (max-width: 880px) {
  .layout-base__inferior {
    transition:
      transform var(--transicao-rapida, 150ms ease),
      visibility var(--transicao-rapida, 150ms ease);
  }

  .layout-base__inferior--escondida {
    transform: translateY(calc(100% + var(--esp-6, 2rem)));
    visibility: hidden;
  }
}

@media (max-width: 880px) and (prefers-reduced-motion: reduce) {
  .layout-base__inferior {
    transition: none;
  }
}

/* Botão Home: canto inferior direito da pilha, alinhado à mesma margem direita
   do quadro de contagem. Fica sempre abaixo do quadro (em 1280 e em 390), então
   os dois nunca se sobrepõem. */
/* O botão Home vai dentro de um <nav> (marco de página, CV-F1-REGION). O nav é flex para o link não
   ganhar a folga de linha de um inline-flex, e leva a posição que antes era do próprio link. */
.layout-base__nav-home {
  display: flex;
  align-self: flex-end;
  margin-right: var(--esp-4, 1rem);
}

/* Modo adaptado: o Home está no fluxo, logo depois do cartão (sai da pilha sticky). Fica à direita, com
   o respiro de cima do espaço entre blocos. Como rola com a página, não cobre o cartão. */
:root[data-modo-adaptado='on'] .layout-base__nav-home {
  justify-content: flex-end;
  margin: var(--esp-3, 0.75rem) var(--esp-4, 1rem) 0 0;
}

.layout-base__sobreposicao {
  display: none;
}

/* Alvo do quadro de prova: só ganha altura quando o quadro chega dentro dele (modo adaptado ou calendário
   expandido). O respiro até o conteúdo abaixo é o mesmo espaço entre blocos (AV3-F0f). */
.layout-base__quadro-do-conteudo:not(:empty) {
  padding-bottom: var(--esp-4, 1rem);
}

/* Topo do conteúdo: o respiro de cima é a altura do cabeçalho fixo, para o aviso e a faixa
   nunca nascerem escondidos atrás da barra. Antes, esse respiro ficava no corpo e na faixa. */
.layout-base__topo {
  padding-top: var(--altura-cabecalho, 64px);
}

/* Faixa de topo (só com comFaixa): a grade começa logo abaixo dela. A barra lateral nasce na base
   da faixa e fica presa logo abaixo do cabeçalho ao rolar (sticky), como no protótipo aprovado. Só
   em tela larga: em tela estreita a gaveta continua fixa (regra abaixo, mesmo ponto de quebra de
   880px). */
.layout-base__faixa {
  min-width: 0;
}

.layout-base__corpo--com-faixa {
  padding-top: 0;
}

@media (min-width: 881px) {
  .layout-base__corpo--com-faixa .layout-base__gaveta {
    position: sticky;
    top: var(--altura-cabecalho, 64px);
    align-self: flex-start;
    min-height: 0;
    height: calc(100vh - var(--altura-cabecalho, 64px));
    height: calc(100dvh - var(--altura-cabecalho, 64px));
    overflow-y: auto;
  }
}

@media (max-width: 880px) {
  /*
    Fechada, a gaveta sai da ordem de Tab e da árvore de acessibilidade (visibility) já no primeiro
    quadro, também quando a largura muda com ela fechada (AV3-F0g, E2). Só o fechamento pela pessoa
    (classe --saindo, mantida pelo script durante o deslize) a deixa visível até o deslize acabar.
    CSS no mesmo breakpoint: a 1280 px a gaveta segue navegável (AV3-F0g, iii).
  */
  .layout-base__gaveta {
    position: fixed;
    inset-block: 0;
    left: 0;
    transform: translateX(-100%);
    visibility: hidden;
    transition: transform var(--transicao-rapida, 150ms ease);
    z-index: 90;
    overflow-y: auto;
  }

  .layout-base__gaveta--aberta {
    transform: translateX(0);
  }

  .layout-base__gaveta--aberta,
  .layout-base__gaveta--saindo {
    visibility: visible;
  }

  /* Adaptado: sem deslize, a gaveta fechada some já (sem resto visível fora da tela). */
  :root[data-modo-adaptado='on'] .layout-base__gaveta--saindo {
    visibility: hidden;
  }

  .layout-base__sobreposicao {
    display: block;
    position: fixed;
    inset: 0;
    background: rgba(0, 0, 0, 0.4);
    z-index: 80;
  }
}

/* Botão Fechar menu: só existe em tela estreita, onde a gaveta é sobreposição. Alvo de toque de 44 px
   (mesmo token do botão de abrir), alinhado à direita no topo da gaveta, com a cor do texto dela. */
.layout-base__fechar-gaveta {
  display: none;
}

@media (max-width: 880px) {
  .layout-base__fechar-gaveta {
    display: block;
    width: fit-content;
    min-height: var(--alvo-toque-minimo, 44px);
    min-width: var(--alvo-toque-minimo, 44px);
    margin: var(--esp-3, 0.75rem) var(--esp-3, 0.75rem) 0 auto;
    padding: var(--esp-2, 0.5rem) var(--esp-3, 0.75rem);
    background: none;
    border: 1px solid currentColor;
    border-radius: var(--raio-md, 10px);
    color: inherit;
    font: inherit;
    font-weight: 700;
    cursor: pointer;
  }

  .layout-base__fechar-gaveta:focus-visible {
    outline: var(--foco-espessura, 2px) solid var(--cor-sidebar-texto, #faf9f5);
    outline-offset: var(--foco-deslocamento, 2px);
  }
}

/* Achado 2 da revisão (docs/revisao-modo-adaptado.md): a transição da
   gaveta em tela estreita nunca era desligada, nem pelo modo adaptado nem
   por prefers-reduced-motion, apesar de a especificação (docs/modo-
   adaptado.md, seção 6) e a media query de movimento reduzido do resto do
   site pedirem os dois. Mesmo padrão já usado em BarraTopo.vue (seletor
   :root[data-modo-adaptado='on'], que o compilador scoped do Vue deixa
   fora da escopagem por ser ancestral, não o elemento do próprio
   componente). */
@media (max-width: 880px) {
  :root[data-modo-adaptado='on'] .layout-base__gaveta {
    transition: none;
  }
}

@media (max-width: 880px) and (prefers-reduced-motion: reduce) {
  .layout-base__gaveta {
    transition: none;
  }

  .layout-base__gaveta--saindo {
    visibility: hidden;
  }
}

@media print {
  .layout-base__gaveta {
    display: none;
  }

  .layout-base__inferior {
    display: none;
  }

  /* No modo adaptado o Home sai da pilha e vai para o fluxo: na impressão ele some, como na pilha. */
  .layout-base__nav-home {
    display: none;
  }
}
</style>
