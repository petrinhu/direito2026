<script setup lang="ts">
import { inject, onMounted, ref } from 'vue';
import { CHAVE_SESSAO } from '@/app/chaves';
import '../area-restrita/estilo.css';
import FormularioTrocaSenha from '@/ui/area-restrita/FormularioTrocaSenha.vue';
import AlvoQuadroProva from '../componentes/AlvoQuadroProva.vue';
import {
  CHAVE_AVISOS_NOVIDADES,
  criarAvisosNovidadesApi,
  type ClienteAvisosNovidades
} from '@/app/restrito/avisosApi';
import { TEXTOS_AVISO_NOVIDADES } from '@/ui/area-restrita/textosAvisoNovidades';

// Trocar senha (ordem do líder, LU-F3.2): para todo usuário logado, pelo menu.
const sessao = inject(CHAVE_SESSAO)!;
const ocupado = ref(false);
const mensagem = ref('');
const aviso = ref('');
// Trocar a chave remonta o formulário: os campos com a senha antiga somem da tela.
const versao = ref(0);

// Chave de novidades por e-mail (EMN-F4): lê o estado da própria conta e grava a troca; se a gravação falha, volta.
const avisosApi: ClienteAvisosNovidades =
  inject(CHAVE_AVISOS_NOVIDADES, null) ?? criarAvisosNovidadesApi();
const novidadesLendo = ref(true);
const novidadesLigado = ref(true);
const novidadesErro = ref<'leitura' | 'gravacao' | null>(null);

onMounted(async () => {
  try {
    novidadesLigado.value = (await avisosApi.ler()).avisoNovidades;
  } catch {
    novidadesErro.value = 'leitura';
  } finally {
    novidadesLendo.value = false;
  }
});

async function alterarNovidades(valor: boolean): Promise<void> {
  const anterior = novidadesLigado.value;
  novidadesLigado.value = valor;
  novidadesErro.value = null;
  try {
    await avisosApi.definir(valor);
  } catch {
    novidadesLigado.value = anterior;
    novidadesErro.value = 'gravacao';
  }
}

async function trocar(atual: string, nova: string): Promise<void> {
  if (ocupado.value) return;
  ocupado.value = true;
  mensagem.value = '';
  aviso.value = '';
  const r = await sessao.trocarSenha(atual, nova);
  ocupado.value = false;
  if (r.ok) {
    aviso.value = 'Senha trocada. A nova senha vale a partir de agora.';
    versao.value += 1;
  } else {
    mensagem.value = r.mensagem;
  }
}
</script>

<template>
  <section class="conta">
    <h1>Trocar senha</h1>
    <section class="conta__novidades" aria-labelledby="conta-novidades-titulo">
      <h2 id="conta-novidades-titulo">Novidades</h2>
      <p v-if="novidadesLendo">{{ TEXTOS_AVISO_NOVIDADES.carregando }}</p>
      <template v-else>
        <div class="conta__novidades-linha">
          <input
            id="conta-novidades-caixa"
            type="checkbox"
            class="conta__novidades-caixa"
            aria-describedby="conta-novidades-ajuda"
            :checked="novidadesLigado"
            @change="alterarNovidades(($event.target as HTMLInputElement).checked)"
          />
          <label for="conta-novidades-caixa" class="conta__novidades-rotulo">{{
            TEXTOS_AVISO_NOVIDADES.rotuloConta
          }}</label>
        </div>
        <p id="conta-novidades-ajuda" class="conta__novidades-ajuda">
          {{ TEXTOS_AVISO_NOVIDADES.ajudaConta }}
        </p>
        <p v-if="novidadesErro" role="alert">
          {{
            novidadesErro === 'leitura'
              ? TEXTOS_AVISO_NOVIDADES.erroLeitura
              : TEXTOS_AVISO_NOVIDADES.erro
          }}
        </p>
      </template>
    </section>
    <AlvoQuadroProva />
    <p v-if="aviso" class="conta__aviso" role="status">{{ aviso }}</p>
    <FormularioTrocaSenha :key="versao" :ocupado="ocupado" :mensagem="mensagem" @trocar="trocar" />
  </section>
</template>

<style scoped>
.conta__novidades-linha {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  min-block-size: 44px;
}
.conta__novidades-caixa {
  inline-size: 24px;
  block-size: 24px;
}
.conta__novidades-rotulo {
  min-block-size: 44px;
  display: inline-flex;
  align-items: center;
}
</style>
