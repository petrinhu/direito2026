#!/usr/bin/env bash
# Invólucro fail-closed do publicar, para a sessão do Claude publicar sozinha (L-02: proibição fixa
# mais exceção estreita). Só roda `bash scripts/publicar.sh "$@"` se TODAS as condições valerem;
# se qualquer uma falhar, sai com rc≠0 e diz qual foi, em pt-br.
#
# Uso: bash scripts/publicar-autonomo.sh --versao A.B.C.D [demais argumentos do publicar.sh]
#
# Configuração: fica FORA do repo, em ${XDG_CONFIG_HOME:-$HOME/.config}/site_direito2026/publicar-autonomo.conf,
# com as chaves BANDEIRA (registro do modo autônomo) e RAIZ_PROJETO (pasta do projeto esperada).
# Sem o arquivo, com permissão diferente de 600, ou com uma das chaves vazia, o script recusa.
#
# Condições:
#   1. registro do modo autônomo existe, é do projeto configurado e não expirou (só leitura, com jq;
#      o arquivo nunca é escrito nem criado).
#   2. árvore limpa (ignora mockups/selo-home.html não rastreado), HEAD = main e main = github/main
#      depois de um git fetch github.
#   3. as 3 entradas de conteúdo e a caixa existem (test -f, sem abrir nenhuma) e TMPDIR é exportado.
#   4. roda o publicar pelo pesado (PUBLICAR_PESADO, como no publicar.sh), com o rc preservado.
#   5. grava o log com data em PUBLICAR_AUTONOMO_LOGDIR (padrão /var/tmp/publicar-autonomo).
# O recibo velho é conferido pelo próprio publicar.sh, não aqui.
set -euo pipefail

RAIZ="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$RAIZ"

LOGDIR="${PUBLICAR_AUTONOMO_LOGDIR:-/var/tmp/publicar-autonomo}"
PESADO="${PUBLICAR_PESADO-$HOME/.claude/bin/pesado}"

recusar() {
  echo "publicar-autonomo: RECUSADO: $*" >&2
  echo "publicar-autonomo: nada foi publicado." >&2
  exit 1
}

# 0. configuração externa ao repo (leitura por grep/sed, sem source)
CONF="${XDG_CONFIG_HOME:-$HOME/.config}/site_direito2026/publicar-autonomo.conf"
[ -f "$CONF" ] || recusar "configuração ausente ($CONF)"
[ "$(stat -c '%u' "$CONF")" = "$(id -u)" ] || recusar "configuração não pertence ao usuário atual"
[ "$(stat -c '%a' "$CONF")" = "600" ] || recusar "configuração com permissão diferente de 600"
REGISTRO="$(sed -n 's/^BANDEIRA=//p' "$CONF" | head -n1)"
RAIZ_ESPERADA="$(sed -n 's/^RAIZ_PROJETO=//p' "$CONF" | head -n1)"
[ -n "$REGISTRO" ] || recusar "BANDEIRA ausente ou vazia na configuração"
[ -n "$RAIZ_ESPERADA" ] || recusar "RAIZ_PROJETO ausente ou vazia na configuração"

# 1. registro do modo autônomo (leitura apenas)
[ -f "$REGISTRO" ] || recusar "registro do modo autônomo ausente ($REGISTRO)"
command -v jq >/dev/null 2>&1 || recusar "jq ausente: não dá para ler o registro"
raiz_reg="$(jq -r '.project_root // empty' "$REGISTRO" 2>/dev/null)" ||
  recusar "registro do modo autônomo ilegível (JSON inválido)"
expira="$(jq -r '.expira_epoch // empty' "$REGISTRO" 2>/dev/null)" ||
  recusar "registro do modo autônomo ilegível (JSON inválido)"
[ "$raiz_reg" = "$RAIZ_ESPERADA" ] || recusar "registro do modo autônomo não é do projeto configurado"
[[ "$expira" =~ ^[0-9]+$ ]] || recusar "registro do modo autônomo sem expira_epoch válido"
[ "$expira" -gt "$(date +%s)" ] || recusar "registro do modo autônomo expirado"

# 2. árvore, ramo e remoto
git fetch -q github || recusar "git fetch github falhou"
[ "$(git rev-parse --abbrev-ref HEAD)" = "main" ] || recusar "HEAD não é a main"
sujos="$(git status --porcelain | grep -v '^?? mockups/selo-home.html$' || true)"
[ -z "$sujos" ] || recusar "árvore suja (há alterações ou arquivos não rastreados)"
[ "$(git rev-parse main)" = "$(git rev-parse github/main)" ] ||
  recusar "main diverge de github/main"

# 3. conteúdo e caixa: existência apenas, sem abrir nada
export CADERNO_CAIXA="${CADERNO_CAIXA:-/var/tmp/site-login-unico/caixa.sh}"
export CADERNO_RESTRITO="${CADERNO_RESTRITO:-/home/petrus/IDrive/Documentos/direito/site_direito2026_restrito/conteudo/interdisciplinar.json}"
export CADERNO_RESTRITO_JURI="${CADERNO_RESTRITO_JURI:-/var/tmp/site-login-unico/qa/privado/conteudo/juri.json}"
export TMPDIR="${TMPDIR:-/var/tmp}"
for nome in CADERNO_CAIXA CADERNO_RESTRITO CADERNO_RESTRITO_JURI; do
  [ -f "${!nome}" ] || recusar "$nome aponta para arquivo inexistente (o conteúdo não é mostrado)"
done

# 4 e 5. publicar pelo pesado, com log por tee e rc preservado
mkdir -p "$LOGDIR"
LOG="$LOGDIR/$(date +%Y%m%d-%H%M%S).log"
echo "publicar-autonomo: registro válido, árvore limpa; publicando. Log: $LOG" >&2
set +e
"$PESADO" --teto 60 -- bash scripts/publicar.sh "$@" 2>&1 | tee "$LOG"
rc="${PIPESTATUS[0]}"
set -e
exit "$rc"
