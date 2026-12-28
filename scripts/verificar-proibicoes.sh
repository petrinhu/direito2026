#!/usr/bin/env bash
# Portão de R3 (docs/arquitetura.md, seção 1): as duas palavras proibidas
# (nome do professor e nome da instituição) nunca aparecem em texto
# visível, metadado, comentário de código, nome de arquivo ou URL.
#
# Os termos moram fora do repositório, em ~/.config/secrets/, um por
# linha, nunca em arquivo versionado. Se o arquivo de termos não existir,
# o portão falha (não deixa passar em silêncio): é a mesma regra do piso
# de varredura, aplicada aos próprios termos.
#
# Uso:
#   scripts/verificar-proibicoes.sh            varre src/, public/ e nomes de arquivo/diretório do repo
#   scripts/verificar-proibicoes.sh dist/      varre a pasta dist/ construída
#   scripts/verificar-proibicoes.sh -          lê da entrada padrão (resposta HTTP do servidor)
#   scripts/verificar-proibicoes.sh --amplo [raiz]
#       varredura ampliada (LU-F1.3-N3): README.md e CLAUDE.md da raiz, e os docs/**/*.md
#       que estão em claro (sem a assinatura do git-crypt), mais o NOME de todo arquivo
#       rastreado (git ls-files), cifrado inclusive. Conteúdo cifrado não é lido. O conjunto
#       vem do git, então .worktrees e node_modules ficam de fora. Imprime só caminho e contagem.
#
# Regra de saída de TODOS os modos (PROIBICOES-SAIDA-SEM-TERMO): um achado sai como caminho (ou
# "resposta do servidor") e número da linha. Nunca sai o termo, nem o trecho da linha. O preci
# repassa essa saída ao terminal, por isso ela não pode carregar o termo.
set -uo pipefail

ARQUIVO_TERMOS="${VERIFICAR_PROIBICOES_TERMOS:-$HOME/.config/secrets/caderno-direito-termos-proibidos.txt}"

if [ ! -f "$ARQUIVO_TERMOS" ]; then
  echo "verificar-proibicoes: arquivo de termos ausente em $ARQUIVO_TERMOS" >&2
  echo "termos varridos: 0" >&2
  exit 1
fi

# One Python pass serves every mode: one interpreter start per run, not a few per file and one grep
# per term. The program travels in a variable (python3 -c) because the "-" mode needs stdin free for
# the server response.
read -r -d '' PROGRAMA <<'PY' || true
import os
import subprocess
import sys
import unicodedata

arq_termos, modo, alvo = sys.argv[1:4]
MAGICA_GIT_CRYPT = b'\x00GITCRYPT\x00'
AMPLO = 'verificar-proibicoes --amplo'
CONTEUDO_FIXO = ['README.md', 'CLAUDE.md']
PODADOS = {'node_modules', '.git', 'dist'}
# Binary or vector: the name is checked, the content is not.
SO_NOME = ('.png', '.jpg', '.jpeg', '.svg', '.woff2', '.ico', '.zip')


def norm(texto):
    # No case and no accent: the institution's name shows up in capitals, a person's name with accents.
    if texto.isascii():
        return texto.lower()
    sem_acento = ''.join(c for c in unicodedata.normalize('NFD', texto) if unicodedata.category(c) != 'Mn')
    return sem_acento.lower()


def aviso(mensagem):
    print(mensagem, file=sys.stderr)


def falha(mensagem, quem='verificar-proibicoes'):
    aviso(f'{quem}: {mensagem}')
    sys.exit(1)


def ler_termos():
    try:
        with open(arq_termos, encoding='utf-8') as f:
            linhas = [linha.rstrip('\n') for linha in f if linha.strip()]
    except (OSError, UnicodeDecodeError):
        falha('arquivo de termos ilegível')
    termos = [norm(linha.strip() if modo == 'amplo' else linha) for linha in linhas]
    if not termos:
        falha('arquivo de termos vazio')
    return termos


def decodificar(bruto):
    # NUL is dropped, as always in these modes. A stray byte that is not UTF-8 does not hide the rest.
    return norm(bruto.decode('utf-8', 'surrogateescape').replace('\0', ''))


def primeira_linha(texto):
    """Line of the first term found, or 0. Never returns the term itself."""
    posicoes = [p for p in (texto.find(t) for t in termos) if p >= 0]
    return texto.count('\n', 0, min(posicoes)) + 1 if posicoes else 0


def listar(pasta):
    """Regular files under the folder, links not followed, pruned names left out."""
    try:
        entradas = sorted(os.scandir(pasta), key=lambda e: e.name)
    except OSError as erro:
        aviso(f'verificar-proibicoes: pasta ilegível: {pasta} ({erro.strerror})')
        return
    for e in entradas:
        if e.name in PODADOS:
            continue
        if e.is_dir(follow_symlinks=False):
            yield from listar(e.path)
        elif e.is_file(follow_symlinks=False):
            yield e.path


def varrer_entrada():
    linha = primeira_linha(decodificar(sys.stdin.buffer.read()))
    if linha:
        aviso(f'PROIBIÇÃO ENCONTRADA (resposta do servidor), linha {linha}')
    return 1, int(linha > 0)


def varrer_pasta(pasta):
    if not os.path.exists(pasta):
        falha(f'alvo inexistente: {pasta}')
    # A link given without a trailing slash is not followed, as find does; a file has nothing below it.
    arquivos = [] if os.path.islink(pasta) or not os.path.isdir(pasta) else listar(pasta)
    varridos = achados = 0
    for caminho in arquivos:
        if primeira_linha(decodificar(os.fsencode(caminho))):
            aviso(f'PROIBIÇÃO NO NOME DO ARQUIVO: {caminho}')
            achados += 1
        if caminho.endswith(SO_NOME):
            continue
        varridos += 1
        try:
            with open(caminho, 'rb') as f:
                linha = primeira_linha(decodificar(f.read()))
        except OSError as erro:
            aviso(f'verificar-proibicoes: arquivo ilegível: {caminho} ({erro.strerror})')
            continue
        if linha:
            aviso(f'PROIBIÇÃO ENCONTRADA em {caminho}, linha {linha}')
            achados += 1
    return varridos, achados


def varrer_amplo(raiz):
    try:
        bruto = subprocess.run(['git', '-C', raiz, 'ls-files', '-z'], capture_output=True, check=True).stdout
    except (subprocess.CalledProcessError, FileNotFoundError):
        falha(f'git ls-files falhou em {raiz}', AMPLO)
    rastreados = [p.decode('utf-8', 'replace') for p in bruto.split(b'\0') if p]
    if not rastreados:
        falha('zero arquivo rastreado é portão quebrado, não código limpo', AMPLO)
    conjunto = set(rastreados)
    for obrigatorio in CONTEUDO_FIXO:
        if obrigatorio not in conjunto:
            falha(f'{obrigatorio} não está entre os arquivos rastreados', AMPLO)

    achados = 0
    for nome in rastreados:
        if any(t in norm(nome) for t in termos):
            aviso(f'PROIBIÇÃO NO NOME DO ARQUIVO: {nome}')
            achados += 1

    candidatos = CONTEUDO_FIXO + sorted(p for p in rastreados if p.startswith('docs/') and p.endswith('.md'))
    lidos = cifrados = 0
    for caminho in candidatos:
        try:
            with open(os.path.join(raiz, caminho), 'rb') as f:
                conteudo = f.read()
        except OSError:
            aviso(f'ARQUIVO RASTREADO AUSENTE DA ÁRVORE: {caminho}')
            achados += 1
            continue
        if conteudo.startswith(MAGICA_GIT_CRYPT):
            cifrados += 1
            continue
        lidos += 1
        texto = norm(conteudo.decode('utf-8', 'replace'))
        if any(t in texto for t in termos):
            aviso(f'PROIBIÇÃO NO CONTEÚDO: {caminho}')
            achados += 1

    print(f'amplo: nomes rastreados varridos: {len(rastreados)}')
    print(f'amplo: conteúdo em claro varrido: {lidos}; cifrado pulado: {cifrados}')
    print(f'amplo: achados: {achados}')
    return achados


termos = ler_termos()
if modo == 'amplo':
    sys.exit(1 if varrer_amplo(alvo) else 0)
varridos, achados = varrer_entrada() if modo == 'entrada' else varrer_pasta(alvo)
print(f'arquivos varridos: {varridos}')
if varridos == 0:
    falha('zero arquivo varrido é portão quebrado, não código limpo')
sys.exit(1 if achados else 0)
PY

case "${1:-}" in
  --amplo) MODO=amplo ALVO="${2:-.}" ;;
  -) MODO=entrada ALVO=- ;;
  *) MODO=pasta ALVO="${1:-.}" ;;
esac
exec python3 -I -c "$PROGRAMA" "$ARQUIVO_TERMOS" "$MODO" "$ALVO"
