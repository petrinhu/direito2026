<script setup lang="ts">
import { inject, onMounted, ref } from 'vue';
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
/* Bloco no fluxo do <main>, no início do conteúdo: rola com a página, sem position fixed nem sticky.
   Mesmos tokens e pares de cor do AvisoArmazenamento (contraste AA já verificado).
   z-index 51 acima da pilha inferior (50), que tem o quadro Hoje: enquanto a pergunta está na tela,
   o quadro passa por baixo dela e nunca cobre o Confirmar (POS45-5). Some ao confirmar. */
.aviso-novidades {
  position: relative;
  z-index: 51;
  display: flex;
  flex-direction: column;
  align-items: stretch;
  gap: var(--esp-2, 0.5rem);
  margin: var(--esp-2, 0.5rem) 0;
  padding: var(--esp-3, 0.75rem) var(--esp-5, 1.5rem);
  border-radius: var(--raio-md, 10px);
  border: 1px solid var(--cor-borda-forte, #c3bca4);
  background: var(--cor-fundo-elevado, #fff);
  color: var(--cor-texto, #1c1c1c);
  box-shadow: var(--sombra-elevada, 0 8px 24px rgba(13, 36, 64, 0.12));
}
.aviso-novidades__titulo {
  margin: 0;
  font-size: var(--escala-md, 1.125rem);
}
.aviso-novidades__texto {
  margin: 0;
  font-size: var(--escala-sm, 0.9375rem);
  line-height: 1.5;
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
  padding: var(--esp-2, 0.5rem) var(--esp-5, 1.5rem);
  border: none;
  border-radius: var(--raio-md, 10px);
  /* Mesmo par do botão primário do AvisoArmazenamento. */
  background: var(--cor-primaria, #163a5f);
  color: var(--cor-texto-invertido, #faf9f5);
  font: inherit;
  font-weight: 600;
  cursor: pointer;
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
