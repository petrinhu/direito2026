<script setup lang="ts">
import { inject, nextTick, onMounted, ref } from 'vue';
import {
  CHAVE_AVISOS_NOVIDADES,
  criarAvisosNovidadesApi,
  type ClienteAvisosNovidades
} from '@/app/restrito/avisosApi';
import { TEXTOS_AVISO_NOVIDADES } from '@/ui/area-restrita/textosAvisoNovidades';

// Pergunta única depois do login (EMN, opção B): aparece só se a conta ainda não foi perguntada.
// A caixa vem marcada (opt-out): confirmar com ela marcada mantém o envio, desmarcada desliga.
const api: ClienteAvisosNovidades =
  inject(CHAVE_AVISOS_NOVIDADES, null) ?? criarAvisosNovidadesApi();

const visivel = ref(false);
const ligado = ref(true);
const ocupado = ref(false);
const falhou = ref(false);
const caixa = ref<HTMLInputElement | null>(null);

onMounted(async () => {
  try {
    const estado = await api.ler();
    if (estado.perguntado) return;
    if (!estado.avisoNovidades) {
      // Quem já saiu pelo link não vê a pergunta: marca-a como respondida sem religar o aviso.
      await api.definir(false, { pergunta: true });
      return;
    }
    ligado.value = true;
    visivel.value = true;
    await nextTick();
    caixa.value?.focus();
  } catch {
    // Sem leitura (rede, ou troca de senha pendente): a pergunta não aparece agora.
    visivel.value = false;
  }
});

async function confirmar(): Promise<void> {
  if (ocupado.value) return;
  ocupado.value = true;
  falhou.value = false;
  try {
    await api.definir(ligado.value, { pergunta: true });
    visivel.value = false;
  } catch {
    falhou.value = true;
  } finally {
    ocupado.value = false;
  }
}
</script>

<template>
  <section v-if="visivel" class="aviso-novidades" :aria-labelledby="'aviso-novidades-titulo'">
    <h2 id="aviso-novidades-titulo" class="aviso-novidades__titulo">
      {{ TEXTOS_AVISO_NOVIDADES.tituloPergunta }}
    </h2>
    <p id="aviso-novidades-explicacao" class="aviso-novidades__texto">
      {{ TEXTOS_AVISO_NOVIDADES.explicacaoPergunta }}
    </p>
    <div class="aviso-novidades__linha">
      <input
        id="aviso-novidades-caixa"
        ref="caixa"
        v-model="ligado"
        type="checkbox"
        class="aviso-novidades__caixa"
        aria-describedby="aviso-novidades-explicacao"
        :disabled="ocupado"
      />
      <label for="aviso-novidades-caixa" class="aviso-novidades__rotulo">
        {{ TEXTOS_AVISO_NOVIDADES.rotuloPergunta }}
      </label>
    </div>
    <button type="button" class="aviso-novidades__botao" :disabled="ocupado" @click="confirmar">
      {{ TEXTOS_AVISO_NOVIDADES.confirmar }}
    </button>
    <p v-if="falhou" role="alert" class="aviso-novidades__erro">
      {{ TEXTOS_AVISO_NOVIDADES.erro }}
      <button type="button" class="aviso-novidades__botao" @click="confirmar">
        {{ TEXTOS_AVISO_NOVIDADES.tentarDeNovo }}
      </button>
    </p>
  </section>
</template>

<style scoped>
.aviso-novidades {
  position: fixed;
  inset-inline: 0;
  inset-block-end: 0;
  z-index: 50;
  display: grid;
  gap: 0.75rem;
  padding: 1rem;
  background: var(--cor-fundo, #fff);
  border-block-start: 2px solid currentColor;
}
.aviso-novidades__linha {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  min-block-size: 44px;
}
.aviso-novidades__caixa {
  inline-size: 24px;
  block-size: 24px;
}
.aviso-novidades__rotulo {
  min-block-size: 44px;
  display: inline-flex;
  align-items: center;
}
.aviso-novidades__botao {
  min-block-size: 44px;
  min-inline-size: 44px;
  justify-self: start;
  padding-inline: 1rem;
}
.aviso-novidades__caixa:focus-visible,
.aviso-novidades__botao:focus-visible {
  outline: 3px solid currentColor;
  outline-offset: 2px;
}
.aviso-novidades__erro {
  margin: 0;
}
</style>
