"""Decides whether this CI run checks the dependencies and, at the end, whether every job passed.

Commands (standard library only, Python 3.11 or newer):
  decidir   writes `cve` (true or false)
  conferir  final job: fails when a job failed, or was expected and did not pass

Cut from the template of the bigtech plugin (skills/proj_software/templates/ci, 45d162e6). The part
that chooses tests is out: this repository has an encrypted part, the cloud has no key, and no test
runs there. Tests are the job of scripts/preci.sh.
"""

import json
import os
import re
import subprocess
import sys

TRABALHOS = ("modo", "protecao", "cve")  # the secret scan is in secrets.yml
# In a pull request, only these call for the CVE check: the dependencies and the CI itself.
DEPENDENCIAS = re.compile(r"\.github/.*|(.*/)?(package[^/]*\.json|\.npmrc)", re.DOTALL)
TEXTO = re.compile(r".*\.md|docs/.*\.(txt|rst|png|jpe?g|gif|svg|webp|pdf)", re.DOTALL | re.IGNORECASE)


def mudados(base: str) -> list[str]:
    saida = subprocess.run(
        ["git", "diff", "--name-only", "--no-renames", "--no-ext-diff", "-z", f"{base}...HEAD"],
        capture_output=True, check=True, timeout=60).stdout
    return os.fsdecode(saida).split("\0")[:-1]


def rodadas(*filtro: str) -> list[dict]:
    comando = ["gh", "run", "list", "--workflow", "ci.yml", "--json", "headSha,event,conclusion"]
    return json.loads(subprocess.run([*comando, *filtro], capture_output=True, check=True, timeout=60).stdout)


def quer_cve(evento: str, ref: str, base: str) -> bool:
    """In doubt, true: the vulnerability database changes without the code changing."""
    if ref.startswith("refs/tags/") or evento != "push" and (evento != "pull_request" or not base):
        return True
    try:
        if evento == "push":
            if any(r["conclusion"] != "success" for r in rodadas("--event", "schedule", "--limit", "1")):
                return True  # a flaw published after the last green push
            # Since the last green push: a text after a red one must not look green.
            verdes = {r["headSha"] for r in rodadas("--status", "success", "--limit", "100")
                      if r["event"] != "pull_request"}
            linha = subprocess.run(["git", "rev-list", "--first-parent", "HEAD^"],
                                   capture_output=True, check=True, timeout=60, text=True).stdout
            base = next(filter(verdes.__contains__, linha.split()))
        nomes = mudados(base)
    except Exception:  # no green push, unknown base, API down
        return True
    if evento == "push":
        return any(not TEXTO.fullmatch(nome) for nome in nomes)
    return any(DEPENDENCIAS.fullmatch(nome) for nome in nomes)


def conferir(needs: dict) -> list[str]:
    """Problems found in the results of the jobs (empty: approved)."""
    cve = needs.get("modo", {}).get("outputs", {}).get("cve")
    problemas = [] if cve in ("true", "false") else ["modo: wrote no decision"]
    for nome in sorted({*needs, *TRABALHOS}):
        fim = needs.get(nome, {}).get("result", "absent")
        if fim != "success" and not (nome == "cve" and cve == "false" and fim == "skipped"):
            problemas.append(f"{nome}: {fim}")
    return problemas


def main(argv: list[str]) -> int:
    if argv == ["conferir"]:
        problemas = conferir(json.loads(os.environ["NEEDS"]))
        print("\n".join(problemas) or "every expected job passed")
        return 1 if problemas else 0
    if argv != ["decidir"]:
        sys.exit("usage: ci_modo.py decidir | conferir")
    cve = quer_cve(*(os.environ.get(n, "") for n in ("GITHUB_EVENT_NAME", "GITHUB_REF", "BASE")))
    linha = f"cve={'true' if cve else 'false'}"
    print(linha)
    with open(os.environ["GITHUB_OUTPUT"], "a", encoding="utf-8") as arquivo:
        arquivo.write(linha + "\n")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
