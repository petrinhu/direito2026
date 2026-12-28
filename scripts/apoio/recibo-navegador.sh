#!/usr/bin/env bash
# Recibo da rodada de navegador do portão (CISO-52-PUBLICAR, decisão do líder de 25/11/2026: "Recibo
# do teste (Recomendado). O teste roda na fila normal e grava um recibo. A publicação recusa se essas
# partes mudaram e o recibo não confere. Custa quase nada na hora de publicar.").
#
# Partes cobertas (cadência CISO-CAD-E2E): public/api (inclui as telas do servidor, public/api/nucleo/telas.php),
# tests/e2e-portao e, desde 28/12/2026, src/ui, a configuração do Playwright e as dependências.
#
# Round by touched screen (leader's decision of 28/12/2026, "Só as telas tocadas (Recomendado)", which replaces
# "whole, no filter" of 25/11/2026). The files changed since the last v* tag choose the specs, by the map in
# specs_do_caminho, and they run in Chromium only. The login and session specs (SEMPRE) go in every round. The
# whole round, in Chromium and Brave, runs when something shared by the screens changes, when a changed file has
# no entry in the map, when there is no v* tag, or with --completo.
#
# Uso:
#   recibo-navegador.sh caminho     imprime o caminho do recibo (fora do git)
#   recibo-navegador.sh hash        imprime o hash do conteúdo das partes no HEAD
#   recibo-navegador.sh plano [--completo]   prints what gravar would run, and why; runs nothing
#   recibo-navegador.sh mapa        prints each file of public/api and src/ui with its specs ("tudo" = whole round)
#   recibo-navegador.sh gravar [--completo]
#                                   confere antes que o build em dist-pacote/app é da versão do package.json
#                                   (senão recusa, sem rodar a suíte); roda a rodada do plano e, com rc=0 e
#                                   partes limpas, grava o recibo
#   recibo-navegador.sh conferir    rc=0 se as partes estão intactas desde a última tag v* ou se o recibo
#                                   confere (hash atual e resultado verde); senão rc=1 e a frase com o comando
#
# O build conferido é o de E2E_PORTAO_RAIZ (se definida) ou da raiz, o mesmo que a suíte testa: o
# dist-pacote/app/versao.json (gravado pelo separar-pacote) precisa ter a mesma "versao" do package.json.
#
# A rodada é para a fila normal: rode `gravar` com ~/.claude/bin/pesado -- (um pesado por vez na máquina).
#
# "Mudaram" = o hash das partes no HEAD difere do hash delas na última tag v*. Sem tag v*, não há base:
# as partes contam como mudadas. O hash é de conteúdo (ls-tree), não do disco e não do SHA, então um commit
# de release que não toca as partes não exige recibo novo.
#
# RECIBO_RAIZ troca a árvore (uso dos testes). RECIBO_PASTA troca a pasta do recibo (uso dos testes).
# Sem elas: a árvore do próprio script, e $XDG_STATE_HOME ou $HOME/.local/state em caderno-publicar/recibos (700).
set -uo pipefail

RAIZ="${RECIBO_RAIZ:-$(cd "$(dirname "$0")/../.." && pwd -P)}"
PARTES=(public/api src/ui tests/e2e-portao playwright.portao.config.ts)
COMANDO_GRAVAR="bash scripts/apoio/recibo-navegador.sh gravar"

# Specs that go in every round: login and session. Short ones, about 35 s in all.
SEMPRE="login sessao-unica link-externo limpeza-visitante pagina-vencida sair-conferencia-volta sair-offline sw"

# foco-visivel part A measures the shell (menu, top bar, footer) one element at a time. A change in one page does
# not touch the shell, and part B sweeps every focusable element anyway, so the token foco-da-pagina leaves these out.
FOCO_DA_CASCA='A: (link de oferecimento do rodapé|item do menu lateral|botão de pular para o conteúdo|alternador de tema da barra do topo|botão do modo de leitura da barra do topo|campo de busca da barra do topo|botão da gaveta da barra do topo)'

# Specs of one changed file. "tudo" = whole round. A file with no entry is "tudo": the doubt never cuts a test.
# An empty answer is a decision too: no spec opens that screen, so only SEMPRE (and the focus sweep) covers it.
specs_do_caminho() {
  local painel="admin-presenca convite gerenciar-linhas leitura-ampliada novidades-envio uso-simultaneo"
  local novidades="aviso-novidades novidades-envio novidades-fluxo pergunta-novidades-layout quadro-hoje-nao-cobre-confirmar"
  local foco="" specs
  case "$1" in
    src/ui/componentes/AlternadorTema.vue | src/ui/componentes/BotaoHome.vue | \
      src/ui/componentes/BotaoModoAdaptado.vue | src/ui/componentes/CampoBusca.vue | \
      src/ui/componentes/MenuCurriculo.vue | src/ui/componentes/MenuSessao.vue | \
      src/ui/componentes/MenuUnidadeComAbas.vue | src/ui/componentes/SeloHome.vue | \
      src/ui/componentes/TocadorRadio.vue | src/ui/componentes/TrilhaNavegacao.vue)
      foco='foco-visivel' ;;
    src/ui/*.vue | src/ui/*.css | public/api/nucleo/telas.php) foco='foco-da-pagina' ;;
  esac
  case "$1" in
    tests/e2e-portao/apoio/*) specs=tudo ;;
    tests/e2e-portao/*.spec.ts) specs="$(basename "$1" .spec.ts)" ;;

    public/api/nucleo/telas.php) specs="entrada convite novidades-fluxo sobre-portao uso-simultaneo" ;;
    public/api/convite.php | public/api/esqueci.php | public/api/nucleo/esqueci.php) specs=convite ;;
    public/api/nucleo/correio.php) specs="convite novidades-envio" ;;
    public/api/avisos.php | public/api/novidades-parar.php | public/api/nucleo/novidades.php) specs="$novidades" ;;
    public/api/usuarios.php) specs="$painel" ;;
    public/api/nucleo/presenca*.php) specs="admin-presenca uso-simultaneo" ;;
    public/api/conteudo.php) specs=conteudo ;;
    public/api/juri/*) specs="conteudo juri-cls-imagem" ;;
    public/api/troca.php | public/api/trocar-senha.php) specs="convite leitura-ampliada" ;;
    public/api/privacidade.php | public/api/nucleo/privacidade*.php) specs="convite novidades-envio" ;;

    src/ui/usuarios/* | src/ui/paginas/Usuarios.vue) specs="$painel" ;;
    src/ui/paginas/Conta.vue | src/ui/area-restrita/FormularioTrocaSenha.vue) specs="leitura-ampliada novidades-fluxo" ;;
    src/ui/area-restrita/textosAvisoNovidades.ts | src/ui/componentes/PerguntaAvisoNovidades.vue) specs="$novidades" ;;
    src/ui/area-restrita/* | src/ui/paginas/AreaRestrita.vue) specs=conteudo ;;
    src/ui/area-juri/* | src/ui/paginas/AreaJuri.vue) specs="conteudo juri-cls-imagem" ;;
    src/ui/piramide3d/*) specs=piramide3d ;;
    src/ui/kelsenJump/* | src/ui/paginas/KelsenJump.vue) specs="" ;;
    src/ui/paginas/Sobre.vue) specs=sobre-portao ;;
    src/ui/paginas/Busca.vue | src/ui/paginas/Cadeira.vue | src/ui/paginas/Calendario.vue | \
      src/ui/paginas/Changelog.vue | src/ui/paginas/NaoEncontrado.vue | src/ui/paginas/Novidades.vue | \
      src/ui/paginas/Periodo.vue) specs="" ;;
    src/ui/paginas/Home.vue) specs="menu quadro-hoje-nao-cobre-confirmar" ;;
    src/ui/paginas/Unidade.vue) specs="aviso-versao piramide3d" ;;
    src/ui/layout/AvisoVersaoPosicao.vue | src/ui/componentes/AvisoVersaoNova.vue) specs=aviso-versao ;;
    src/ui/componentes/AvisoArmazenamento.vue) specs=leitura-ampliada ;;
    src/ui/componentes/TocadorRadio.vue) specs=radio ;;
    src/ui/componentes/Menu*.vue | src/ui/componentes/menuEstado.ts | src/ui/componentes/rotuloDoMenu.ts) specs="menu leitura-ampliada" ;;
    src/ui/componentes/*QuadroProva.vue | src/ui/componentes/alvoQuadroProva.ts) specs=quadro-hoje-nao-cobre-confirmar ;;
    src/ui/componentes/CartaoPergunta.vue | src/ui/componentes/MotorQuiz.vue | src/ui/componentes/PlacarQuiz.vue | \
      src/ui/componentes/ResultadoQuiz.vue) specs=aviso-versao ;;
    src/ui/componentes/BlocoTeorico.vue | src/ui/componentes/VisorResumo.vue) specs=piramide3d ;;
    src/ui/componentes/rolagemLateral.ts) specs="gerenciar-linhas foco-da-pagina" ;;
    src/ui/componentes/AbasUnidade.vue | src/ui/componentes/AberturaHome.vue | \
      src/ui/componentes/AlternadorTema.vue | src/ui/componentes/ApendiceDispositivos.vue | \
      src/ui/componentes/AvisoLegal.vue | src/ui/componentes/BalaoDispositivo.vue | \
      src/ui/componentes/BotaoHome.vue | src/ui/componentes/BotaoModoAdaptado.vue | \
      src/ui/componentes/CalendarioCompleto.vue | src/ui/componentes/CampoBusca.vue | \
      src/ui/componentes/CartaoMnemonico.vue | src/ui/componentes/CartaoUnidade.vue | \
      src/ui/componentes/CartoesCincoPerguntas.vue | src/ui/componentes/ChecklistArt319.vue | \
      src/ui/componentes/DicasFormaProfessora.vue | src/ui/componentes/EstadoEmBreve.vue | \
      src/ui/componentes/FachadaTemplo.vue | src/ui/componentes/FaixaGrega.vue | \
      src/ui/componentes/FichaPensadorCartao.vue | src/ui/componentes/FichamentoVisor.vue | \
      src/ui/componentes/GradeCalendario.vue | src/ui/componentes/GradeRevisao.vue | \
      src/ui/componentes/IconeCalendario.vue | src/ui/componentes/IndicadorProgresso.vue | \
      src/ui/componentes/LegendaCalendario.vue | src/ui/componentes/ListaDatasDoMes.vue | \
      src/ui/componentes/MapaMarkmap.vue | src/ui/componentes/MapaMental.vue | \
      src/ui/componentes/MapaMentalVisor.vue | src/ui/componentes/MnemonicosVisor.vue | \
      src/ui/componentes/ModalCalendario.vue | src/ui/componentes/NoMapaMental.vue | \
      src/ui/componentes/PainelDoDia.vue | src/ui/componentes/PainelResultadosBusca.vue | \
      src/ui/componentes/PecaComentadaVisor.vue | src/ui/componentes/PlacaCadeira.vue | \
      src/ui/componentes/QuadroResumo.vue | src/ui/componentes/SeloHome.vue | \
      src/ui/componentes/TextoIntegralVisor.vue | src/ui/componentes/TrilhaNavegacao.vue)
      specs="" ;;

    *) specs=tudo ;;
  esac
  [ "$specs" = tudo ] || specs="$specs $foco"
  echo "$specs" | xargs
}

pasta() {
  if [ -n "${RECIBO_PASTA:-}" ]; then
    printf '%s\n' "$RECIBO_PASTA"
    return 0
  fi
  printf '%s\n' "${XDG_STATE_HOME:-$HOME/.local/state}/caderno-publicar/recibos"
}

caminho() {
  printf '%s/navegador.recibo\n' "$(pasta)"
}

# Dependencies in a commit: the lock without the project's own version, which every release bumps.
dependencias_no_commit() {
  git -C "$RAIZ" show "$1:package-lock.json" 2> /dev/null | sed -E '1,/"node_modules\//{/^ +"version":/d}' || true
}

# Hash do conteúdo das partes num commit: ids de árvore e de blob, que não dependem do disco.
hash_no_commit() {
  { git -C "$RAIZ" ls-tree -r "$1" -- "${PARTES[@]}"; dependencias_no_commit "$1"; } | sha256sum | cut -d' ' -f1
}

ultima_tag() {
  git -C "$RAIZ" tag --list 'v[0-9]*' --sort=-v:refname | head -n 1
}

hash_da_ultima_tag() {
  local tag
  tag="$(ultima_tag)"
  [ -n "$tag" ] || return 0
  hash_no_commit "$(git -C "$RAIZ" rev-list -n 1 "$tag")"
}

# Arquivos com falha, pelo resumo do list reporter ("  N) [navegador] › tests/e2e-portao/arquivo:linha › nome").
arquivos_com_falha() {
  sed -n -E 's/^ +[0-9]+\) \[[^]]+\] › (tests\/e2e-portao\/[^:]+):.*/\1/p' -- "$1" | sort -u
}

# What gravar runs: "rodada=inteira" or "rodada=telas" plus "specs=...", and "motivo=..." for each.
planejar() {
  local tag commit caminho specs todos="" arquivos
  inteira() { printf 'rodada=inteira\nmotivo=%s\n' "$1"; }
  [ "${1:-}" != --completo ] || { inteira "--completo"; return 0; }
  tag="$(ultima_tag)"
  [ -n "$tag" ] || { inteira "sem tag v* para comparar"; return 0; }
  commit="$(git -C "$RAIZ" rev-list -n 1 "$tag")" || return 1
  if [ "$(dependencias_no_commit "$commit")" != "$(dependencias_no_commit HEAD)" ]; then
    inteira "dependência mudou (package-lock.json)"
    return 0
  fi
  arquivos="$(git -C "$RAIZ" -c core.quotePath=false diff --name-only --no-renames "$commit" HEAD -- "${PARTES[@]}")" || return 1
  while IFS= read -r caminho; do
    [ -n "$caminho" ] || continue
    specs="$(specs_do_caminho "$caminho")"
    [ "$specs" != tudo ] || { inteira "comum às telas, ou sem entrada no mapa: $caminho"; return 0; }
    # A spec that was deleted has nothing to run.
    case "$caminho" in tests/e2e-portao/*) [ -f "$RAIZ/$caminho" ] || specs="" ;; esac
    todos="$todos $specs"
  done <<< "$arquivos"
  todos="$(xargs -n1 <<< "$SEMPRE $todos" | sort -u)"
  # The whole focus spec already includes the page part.
  ! grep -qx foco-visivel <<< "$todos" || todos="$(grep -vx foco-da-pagina <<< "$todos")"
  printf 'rodada=telas\nmotivo=mudanças desde %s\nspecs=%s\n' "$tag" \
    "$(sed 's/^foco-da-pagina$/foco-visivel/' <<< "$todos" | xargs)"
  ! grep -qx foco-da-pagina <<< "$todos" || echo "foco=pagina"
}

mapa() {
  local caminho
  printf '(sempre)\t%s\n' "$SEMPRE"
  git -C "$RAIZ" -c core.quotePath=false ls-files -- public/api src/ui | while IFS= read -r caminho; do
    printf '%s\t%s\n' "$caminho" "$(specs_do_caminho "$caminho" | sed 's/foco-da-pagina/foco-visivel/')"
  done
}

# Valor de um campo ("chave=valor") de uma decisão de várias linhas: só a primeira linha com a chave.
extrair() {
  printf '%s\n' "$2" | sed -n "s/^$1=//p" | head -n 1
}

# Decisão da rodada inteira: verde (rc 0); repetir (falha só no piramide3d, uma vez); vermelho (o resto).
decidir() {
  local log="$1" rc="$2" falhas
  if [ "$rc" -eq 0 ]; then
    echo "resultado=verde"
    return 0
  fi
  falhas="$(arquivos_com_falha "$log")"
  if [ "$falhas" = "tests/e2e-portao/piramide3d.spec.ts" ]; then
    echo "resultado=repetir"
  else
    echo "resultado=vermelho"
  fi
}

# Decisão da repetição única do piramide3d (PIR-H7, instável): passou = verde, com a observação no recibo.
decidir_repeticao() {
  if [ "$1" -eq 0 ]; then
    echo "resultado=verde"
    echo "observacao=piramide3d repetido 1 vez (instável, PIR-H7)"
  else
    echo "resultado=vermelho"
  fi
}

# Valor de uma chave de primeiro nível de um JSON; vazio se o arquivo falta, não lê ou o valor não é texto.
ler_chave_json() {
  node -e '
    const fs = require("fs");
    try {
      const valor = JSON.parse(fs.readFileSync(process.argv[1], "utf8"))[process.argv[2]];
      if (typeof valor === "string" && valor !== "") process.stdout.write(valor);
    } catch (erro) {
      // Sem valor: quem chama recusa.
    }
  ' "$1" "$2"
}

# Recusa o gravar se o build não é da versão do package.json (RECIBO-BUILD-VELHO). Não monta o build:
# só confere e diz o comando. Sem build, sem versão no package.json ou versões diferentes: rc 1.
conferir_build() {
  local raiz_build="${E2E_PORTAO_RAIZ:-$RAIZ}" esperada versao_build comando
  esperada="$(ler_chave_json "$raiz_build/package.json" version)"
  if [ -z "$esperada" ]; then
    echo "recibo: não foi possível ler a versão de $raiz_build/package.json; nada rodado, nada gravado" >&2
    return 1
  fi
  comando="~/.claude/bin/pesado -- npm run build (e depois ~/.claude/bin/pesado -- $COMANDO_GRAVAR)"
  versao_build="$(ler_chave_json "$raiz_build/dist-pacote/app/versao.json" versao)"
  if [ -z "$versao_build" ]; then
    echo "recibo: não há build em dist-pacote/app (versao.json ausente ou ilegível); a versão do package.json é $esperada." >&2
    echo "recibo: rode $comando. Nada rodado, nada gravado." >&2
    return 1
  fi
  if [ "$versao_build" != "$esperada" ]; then
    echo "recibo: o build em dist-pacote/app é da versão $versao_build, e o package.json é da versão $esperada." >&2
    echo "recibo: a rodada testaria um build velho. Rode $comando. Nada rodado, nada gravado." >&2
    return 1
  fi
  # RECIBO-BUILD-DO-HEAD: o build tem de ser posterior ao commit do HEAD. Mesma versão não basta: um build
  # feito antes das mudanças de API tem a mesma "versao" e testaria código velho. Resolução de segundos
  # (commit e mtime); um build feito no mesmo segundo do commit passa.
  local t_commit t_build sha_curto
  t_commit="$(git -C "$raiz_build" log -1 --format=%ct HEAD 2>/dev/null)" || t_commit=""
  t_build="$(node -e 'process.stdout.write(String(Math.floor(require("fs").statSync(process.argv[1]).mtimeMs / 1000)))' \
    "$raiz_build/dist-pacote/app/versao.json" 2>/dev/null)" || t_build=""
  if [ -z "$t_commit" ] || [ -z "$t_build" ]; then
    echo "recibo: não foi possível comparar o build com o commit HEAD; nada rodado, nada gravado" >&2
    return 1
  fi
  if [ "$t_build" -lt "$t_commit" ]; then
    sha_curto="$(git -C "$raiz_build" rev-parse --short HEAD 2>/dev/null)"
    echo "recibo: o build em dist-pacote/app é anterior ao commit HEAD ${sha_curto:-?}, e pode não ser o código testado." >&2
    echo "recibo: rode $comando. Nada rodado, nada gravado." >&2
    return 1
  fi
  echo "recibo: build em dist-pacote/app da versão $esperada, igual ao package.json e posterior ao HEAD"
}

# Resumo de testes passados na rodada (a linha "N passed" do list reporter). Sem ele, rc 0 não prova nada:
# o Playwright sai com 0 quando nenhum teste roda (RECIBO-SEM-TESTE).
tem_resumo_passed() {
  grep -Eq '^ +[0-9]+ passed' -- "$1"
}

# rc efetivo de uma rodada: 0 só com o resumo de passed; senão, o rc que saiu (ou 1, se saiu 0 sem testes).
rc_efetivo() {
  local log="$1" rc="$2"
  if [ "$rc" -eq 0 ] && ! tem_resumo_passed "$log"; then
    echo "recibo: a rodada saiu com 0 sem linha de testes passados; tratada como falha" >&2
    echo 1
    return 0
  fi
  echo "$rc"
}

gravar() {
  local sha hash rc dir tmp arquivo log decisao resultado observacao="" plano specs navegadores="chromium,brave" spec
  local -a filtro=() projeto=()
  conferir_build || return 1
  sha="$(git -C "$RAIZ" rev-parse HEAD)" || return 1
  if [ -n "$(git -C "$RAIZ" status --porcelain -- "${PARTES[@]}")" ]; then
    echo "recibo: as partes têm mudança sem commit; commite antes de gravar o recibo (nada gravado)" >&2
    return 1
  fi
  hash="$(hash_no_commit HEAD)"
  plano="$(planejar "${1:-}")" || return 1
  echo "recibo: $(tr '\n' ' ' <<< "$plano")"
  specs=todos
  if [ "$(extrair rodada "$plano")" = telas ]; then
    specs="$(extrair specs "$plano")"
    navegadores=chromium
    projeto=(-- --project=chromium)
    filtro=("${projeto[@]}")
    for spec in $specs; do filtro+=("tests/e2e-portao/$spec.spec.ts"); done
    [ -z "$(extrair foco "$plano")" ] || filtro+=(--grep-invert "$FOCO_DA_CASCA")
  fi
  log="$(mktemp)" || return 1
  (cd "$RAIZ" && npm run test:e2e:portao "${filtro[@]}") 2>&1 | tee "$log"
  rc=${PIPESTATUS[0]}
  rc="$(rc_efetivo "$log" "$rc")"
  decisao="$(decidir "$log" "$rc")"
  if [ "$decisao" = "resultado=repetir" ]; then
    echo "recibo: só o piramide3d falhou; repetindo esse spec uma vez (PIR-H7, instável)" >&2
    [ "${#projeto[@]}" -gt 0 ] || projeto=(--)
    (cd "$RAIZ" && npm run test:e2e:portao "${projeto[@]}" tests/e2e-portao/piramide3d.spec.ts) 2>&1 | tee "$log.repeticao"
    rc=${PIPESTATUS[0]}
    rc="$(rc_efetivo "$log.repeticao" "$rc")"
    decisao="$(decidir_repeticao "$rc")"
  fi
  rm -f -- "$log" "$log.repeticao"
  resultado="$(extrair resultado "$decisao")"
  if [ "$resultado" != verde ]; then
    echo "recibo: a rodada de navegador não fechou verde ($decisao); nada gravado" >&2
    return 1
  fi
  observacao="$(extrair observacao "$decisao")"
  arquivo="$(caminho)"
  dir="$(dirname -- "$arquivo")"
  (umask 077 && mkdir -p -- "$dir") || return 1
  tmp="$(mktemp -- "$dir/.recibo.XXXXXX")" || return 1
  if printf 'sha=%s\npartes=%s\nresultado=verde\nnavegadores=%s\nspecs=%s\ndata=%s\n%s' \
    "$sha" "$hash" "$navegadores" "$specs" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" \
    "${observacao:+observacao=$observacao
}" > "$tmp" &&
    chmod 600 -- "$tmp" && mv -f -- "$tmp" "$arquivo"; then
    echo "recibo: gravado para o SHA $sha (partes $hash)${observacao:+; $observacao}"
    return 0
  fi
  rm -f -- "$tmp"
  return 1
}

conferir() {
  local atual base arquivo hash_recibo resultado motivo tag
  atual="$(hash_no_commit HEAD)"
  base="$(hash_da_ultima_tag)"
  tag="$(ultima_tag)"
  if [ -n "$base" ] && [ "$atual" = "$base" ]; then
    echo "recibo: partes do navegador intactas desde $tag: não precisam de recibo"
    return 0
  fi
  arquivo="$(caminho)"
  if [ -f "$arquivo" ] && [ ! -L "$arquivo" ]; then
    hash_recibo="$(grep -m1 '^partes=' -- "$arquivo" | cut -d= -f2-)"
    resultado="$(grep -m1 '^resultado=' -- "$arquivo" | cut -d= -f2-)"
    if [ "$hash_recibo" = "$atual" ] && [ "$resultado" = verde ]; then
      echo "recibo: confere com as partes atuais (verde)"
      return 0
    fi
    motivo="o recibo não confere com as partes atuais (outro conteúdo, ou resultado que não é verde)"
  elif [ -z "$tag" ]; then
    motivo="não há tag v* para comparar, e não há recibo"
  else
    motivo="não há recibo"
  fi
  echo "recibo: as partes do navegador (public/api, src/ui, tests/e2e-portao, Playwright ou dependências) mudaram desde ${tag:-a origem}, e $motivo." >&2
  echo "recibo: rode a rodada pela fila do pesado: ~/.claude/bin/pesado -- $COMANDO_GRAVAR" >&2
  return 1
}

case "${1:-}" in
  caminho) caminho ;;
  hash) hash_no_commit HEAD ;;
  plano) planejar "${2:-}" ;;
  mapa) mapa ;;
  gravar) gravar "${2:-}" ;;
  extrair) extrair "${2:-}" "${3:-}" ;;
  decidir) decidir "${2:-}" "${3:-1}" ;;
  decidir-repeticao) decidir_repeticao "${2:-1}" ;;
  conferir) conferir ;;
  *)
    echo "uso: recibo-navegador.sh caminho | hash | plano [--completo] | mapa | gravar [--completo] | conferir" >&2
    exit 2
    ;;
esac
