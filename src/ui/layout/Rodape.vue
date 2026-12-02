<script setup lang="ts">
import type { RepositorioProgresso } from '@/core/progresso/tipos';
import { partesDaLinhaDeDireitos } from '@/app/rodape/linhaDeDireitos';
import { CONTATO_EMAIL, TITULAR } from '@/app/rodape/titular';
import { apagarTudoComConfirmacao } from '@/app/persistencia/apagarTudoComConfirmacao';
// Import (não caminho cru em public/): achado do líder, medido no site já
// publicado, 22/09/2026 - arquivo em public/ tem nome fixo, e
// public/.htaccess marca .png como cache imutável de um ano; nome fixo +
// cache imutável é inseguro (quem já visitou fica até um ano com a
// versão velha). Importado, o Vite processa como asset e dá ao arquivo
// final um nome com o hash do conteúdo.
import logoOferecimento from './oferecimento-logo.png';

/**
 * ANO_INICIAL é o ano do lançamento (2026), fixo por decisão do líder,
 * 22/09/2026. O segundo ano da linha de direitos vem de Date, nunca
 * escrito à mão (tests/componente/Rodape.spec.ts prova isso congelando o
 * relógio em anos diferentes): hoje os dois números empatam em 2026, e a
 * cada virada de ano o segundo avança sozinho.
 *
 * A versão vem da constante de build __VERSAO_SITE__ (campo "version" do
 * package.json, ver vite.config.ts). A forma da linha é decidida em
 * partesDaLinhaDeDireitos (src/core/rodape).
 */
const ANO_INICIAL = 2026;
const anoAtual = new Date().getFullYear();
const partesDireitos = partesDaLinhaDeDireitos(__VERSAO_SITE__, ANO_INICIAL, anoAtual, TITULAR);
const linkContato = `mailto:${CONTATO_EMAIL}`;

const props = defineProps<{ repositorio: RepositorioProgresso }>();

function apagar(): void {
  apagarTudoComConfirmacao(props.repositorio);
}
</script>

<template>
  <!--
    Três coisas decididas pelo líder em 21/09/2026 (seção 6 da
    arquitetura): aviso de material de estudo sem valor oficial, aviso de
    progresso salvo no navegador, e nome/ano (este último agora expresso
    na linha de direitos, ver comentário abaixo). Sem instituição e sem
    contato de professor: o titular aparece só depois do login, como link (SB-F5); ponto
    mais sensível de R3, coberto por
    scripts/verificar-proibicoes.sh.

    A linha de oferecimento é ordem do líder, 22/09/2026, verbatim:
    "ponha discretamente no rodapé que o caderno de direito é
    oferecimento de [logo]-[link drpetrus.top]". A linha de direitos
    (versão e copyright) é decisão do líder, 20/10/2026, verbatim: "quero
    que a tag vá junto do copyright: [vx.y.z.w Copyright 2026-[ano atual]].
    Existe outro formato mais padronizado?"; escolheu "v1.0.0.0 · © 2026
    Caderno de Direito. A partir de 2027 vira © 2026-2027". Substitui a
    forma antiga de 22/09/2026 (copyright com travessões); sem travessão
    em lugar nenhum desta linha (L-32).

    Nome próprio na imagem: EXCEÇÃO declarada e única, autorizada pelo
    líder por pergunta direta, 22/09/2026 ("Nome do líder: liberado
    APENAS no rodapé, como marca"). Em qualquer outro lugar do produto a
    proibição de R3 continua valendo integralmente; esta exceção não
    altera scripts/verificar-proibicoes.sh, que nunca listou este nome
    como termo proibido (R3 proíbe só o nome do professor e o nome da
    instituição do piloto).
  -->
  <footer class="rodape">
    <p class="rodape__oferecimento">
      <a
        href="https://drpetrus.top"
        target="_blank"
        rel="noopener"
        class="rodape__link-oferecimento"
      >
        <img
          :src="logoOferecimento"
          width="95"
          height="53"
          alt="Caderno de Direito"
          class="rodape__logo"
        />
        <span>Caderno de Direito é um oferecimento de drpetrus.top</span>
        <span class="rodape__so-leitor">(abre em nova aba)</span>
      </a>
    </p>
    <p class="rodape__direitos">
      {{ partesDireitos.antes
      }}<a v-if="partesDireitos.titular !== ''" :href="linkContato" class="rodape__autor">{{
        partesDireitos.titular
      }}</a
      >{{ partesDireitos.depois }}
    </p>
    <p>Material de estudo sem valor oficial.</p>
    <p><a href="/api/privacidade.php">Privacidade</a></p>
    <p>
      O progresso fica salvo neste navegador.
      <button type="button" class="rodape__apagar" @click="apagar">
        Apagar os dados guardados
      </button>
    </p>
  </footer>
</template>

<style scoped>
.rodape__so-leitor {
  position: absolute;
  inline-size: 1px;
  block-size: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}
.rodape {
  padding: var(--esp-6, 2rem) var(--esp-5, 1.5rem);
  text-align: center;
  font-size: var(--escala-xs, 0.8125rem);
  color: var(--cor-texto-suave, #4a4a4a);
  border-top: 1px solid var(--cor-borda, #dcd7c8);
}

.rodape p {
  margin: var(--esp-1, 0.25rem) 0;
}

.rodape__oferecimento {
  margin-bottom: var(--esp-3, 0.75rem);
}

/*
  O logo (baixado de drpetrus.top/assets/img/Logo.png, servido local em
  public/assets/) é branco/claro sobre fundo transparente, desenhado para
  ficar sobre superfície escura (medido por amostragem de pixel: cantos
  transparentes, miolo em branco/azul-acinzentado claro). Sobre
  --cor-fundo, que no tema claro é claro, o logo ficaria invisível. Em
  vez de inverter a arte (distorceria a marca) ou de um token que muda
  com o tema (proibido pela regra já reincidente 3x neste projeto: par
  dedicado para fundo sempre escuro), a linha inteira ganha o MESMO par
  fixo já usado na lateral (--cor-sidebar-fundo/--cor-sidebar-texto*),
  já aprovado no portão de contraste — o logo sempre repousa sobre esse
  fundo escuro, nos dois temas, sem exceção nova nele.
*/
.rodape__link-oferecimento {
  display: inline-flex;
  align-items: center;
  gap: var(--esp-2, 0.5rem);
  padding: var(--esp-1, 0.25rem) var(--esp-3, 0.75rem);
  border-radius: var(--raio-sm, 6px);
  background: var(--cor-sidebar-fundo, #0d2440);
  color: var(--cor-sidebar-texto-suave, #b8c0cc);
  text-decoration: none;
  font-size: var(--escala-xs, 0.8125rem);
}

.rodape__link-oferecimento:hover,
.rodape__link-oferecimento:focus-visible {
  color: var(--cor-sidebar-texto, #faf9f5);
}

/* O anel fica FORA da pílula escura, sobre o fundo da página, que no tema claro é
   creme: o anel do site (--cor-foco) contrasta com ele nos dois temas e no modo
   adaptado. A cor do texto da superfície escura sumia no claro (creme sobre creme). */
.rodape__link-oferecimento:focus-visible {
  outline: var(--foco-espessura, 2px) solid var(--cor-foco, var(--cor-primaria, #163a5f));
  outline-offset: var(--foco-deslocamento, 2px);
}

/*
  Nome do titular, link para o e-mail de contato (ordem do líder, 15/11/2026). Herda a cor da linha
  de direitos e tem o mesmo anel de foco do rodapé: o foco visível é exigência de acessibilidade, não detalhe.
*/
.rodape__autor {
  color: inherit;
  text-decoration: underline;
}

.rodape__autor:focus-visible {
  outline: var(--foco-espessura, 2px) solid var(--cor-foco, var(--cor-primaria, #163a5f));
  outline-offset: var(--foco-deslocamento, 2px);
}

.rodape__logo {
  display: block;
  width: 47.5px;
  height: 26.5px;
}

.rodape__apagar {
  /* Herda a cor do <p> pai (--cor-texto-suave sobre --cor-fundo, já
     medido no portão de contraste), não introduz par novo. */
  background: none;
  border: none;
  color: inherit;
  font: inherit;
  text-decoration: underline;
  cursor: pointer;
  padding: 0;
  /* Achado 3 da revisão (docs/revisao-modo-adaptado.md): min-width nunca
     tinha sido conferido; o texto do rótulo já é largo o bastante, mas o
     piso agora é garantido por CSS, não por coincidência de conteúdo. */
  min-width: 44px;
  min-height: 44px;
}

.rodape__apagar:focus-visible {
  outline: 2px solid var(--cor-primaria, #163a5f);
  outline-offset: 2px;
}

@media print {
  .rodape {
    display: none;
  }
}
</style>
