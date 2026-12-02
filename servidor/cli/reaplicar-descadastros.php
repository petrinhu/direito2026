<?php
declare(strict_types=1);

/**
 * Reaplica os descadastros do aviso de novidades (EMN-R-USU) num usuarios.json RESTAURADO de backup.
 *
 * Lê PRIV/novidades-descadastros.jsonl (acréscimo; a exclusão e a faxina de 7 dias apagam linhas, I-4) e, para cada conta cujo ÚLTIMO estado registrado é
 * desligado, grava avisoNovidades=false e o avisoMudanca ({em, caminho}) da última linha, para manter a proteção D8.
 * Regras:
 *  - só DESLIGA: nunca liga, mesmo que o registro diga ligado (quem voltou depois do backup fica como o backup deixou);
 *  - I-2: restaura o avisoMudanca do registro, também em conta que o backup já deixou desligada;
 *  - I-2: conta EXCLUÍDA depois da cópia (linha "evento": "excluida") sai da lista restaurada, e não volta;
 *  - idempotente: rodar de novo não regrava nada;
 *  - recusa, sem gravar, se a remoção deixaria o sistema sem nenhum administrador ativo;
 *  - a saída traz só contagens: sem login, sem uid, sem código.
 *
 * Modos: --simular (padrão, não grava) e --aplicar (grava sob a trava do usuarios.json).
 * Linha malformada no registro aborta antes de qualquer gravação, dizendo só o número da linha.
 *
 * Uso: php reaplicar-descadastros.php <dir-privado> [--simular|--aplicar]
 * No servidor, aponte o núcleo com D26_NUCLEO=<pasta api/nucleo publicada>.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

function falha(string $mensagem): never
{
    fwrite(STDERR, "reaplicar-descadastros: $mensagem\n");
    exit(1);
}

set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, "reaplicar-descadastros: erro interno ao ler ou gravar os arquivos (detalhes omitidos de propósito)\n");
    exit(1);
});

$nucleo = getenv('D26_NUCLEO') ?: __DIR__ . '/../../public/api/nucleo';
define('D26_API', true);
foreach (['config', 'armazenamento', 'respostas', 'contas', 'limite', 'novidades'] as $modulo) {
    $arquivo = rtrim($nucleo, '/') . "/$modulo.php";
    if (!is_file($arquivo)) {
        falha('núcleo não encontrado; defina D26_NUCLEO com a pasta api/nucleo');
    }
    require_once $arquivo;
}
umask(0077);

$args = array_slice($argv, 1);
$posicionais = array_values(array_filter($args, static fn (string $a): bool => !str_starts_with($a, '--')));
$flags = array_values(array_filter($args, static fn (string $a): bool => str_starts_with($a, '--')));
if (count($posicionais) !== 1 || count($flags) > 1
    || (count($flags) === 1 && !in_array($flags[0], ['--simular', '--aplicar'], true))) {
    falha('uso: php reaplicar-descadastros.php <dir-privado> [--simular|--aplicar]');
}
$aplicar = ($flags[0] ?? '--simular') === '--aplicar';
$priv = rtrim($posicionais[0], '/');
if (!is_dir($priv)) {
    falha('diretório privado não encontrado');
}
$arquivoContas = d26_contas_arquivo($priv);
$registro = $priv . '/' . D26_DESCADASTROS_REGISTRO;
if (!is_file($arquivoContas)) {
    falha('usuarios.json ausente: restaure o backup antes de reaplicar');
}

/**
 * Último estado registrado por código e conjunto das contas excluídas. Linha que não bate com o formato aborta: um
 * descadastro perdido em silêncio seria pior que parar. A exclusão é definitiva para o código (uid novo, conta nova).
 *
 * @return array{estados: array<string, array{avisoNovidades: bool, em: string, caminho: string}>, excluidas: array<string, true>}
 */
function reaplicarLerRegistro(string $arquivo): array
{
    $estados = [];
    $excluidas = [];
    if (!is_file($arquivo)) {
        return ['estados' => [], 'excluidas' => []];
    }
    foreach (file($arquivo, FILE_IGNORE_NEW_LINES) ?: [] as $i => $linha) {
        $n = $i + 1;
        $d = json_decode($linha, true);
        if (!is_array($d) || !is_string($d['codigo'] ?? null) || preg_match('/^[0-9a-f]{64}$/D', $d['codigo']) !== 1
            || !is_string($d['em'] ?? null)) {
            falha("registro malformado na linha $n; nada foi alterado");
        }
        if (array_key_exists('evento', $d)) {
            if ($d['evento'] !== 'excluida' || array_keys($d) !== ['codigo', 'em', 'evento']) {
                falha("registro malformado na linha $n; nada foi alterado");
            }
            $excluidas[$d['codigo']] = true;
            continue;
        }
        if (!in_array($d['caminho'] ?? null, D26_AVISO_CAMINHOS, true) || !is_bool($d['avisoNovidades'] ?? null)) {
            falha("registro malformado na linha $n; nada foi alterado");
        }
        $estados[$d['codigo']] = ['avisoNovidades' => $d['avisoNovidades'], 'em' => $d['em'], 'caminho' => $d['caminho']];
    }
    return ['estados' => $estados, 'excluidas' => $excluidas];
}

/**
 * Função pura: aplica os desligamentos e as exclusões sobre os dados do usuarios.json. Devolve os dados novos, as
 * contagens e o bloqueio (null, ou 'ultimo-admin' quando a remoção deixaria o sistema sem admin ativo).
 *
 * @param array<string, mixed> $dados
 * @param array{estados: array<string, array{avisoNovidades: bool, em: string, caminho: string}>, excluidas: array<string, true>} $lido
 * @return array{dados: array<string, mixed>, contagem: array<string, int>, bloqueio: ?string}
 */
function reaplicarPlano(array $dados, array $lido): array
{
    $estados = $lido['estados'];
    $excluidas = $lido['excluidas'];
    $contagem = ['contas' => 0, 'a_desligar' => 0, 'ja_desligadas' => 0, 'registro_ligado' => 0,
        'codigos_sem_conta' => 0, 'mudanca_restaurada' => 0, 'excluidas' => 0];
    $antes = array_values(array_filter($dados['usuarios'] ?? [], 'is_array'));
    $nova = [];
    $vistos = [];
    foreach (($dados['usuarios'] ?? []) as $c) {
        if (!is_array($c)) {
            $nova[] = $c;
            continue;
        }
        $contagem['contas']++;
        $codigo = d26_aviso_codigo_uid($c['uid'] ?? null);
        if ($codigo !== null && isset($excluidas[$codigo])) {
            $contagem['excluidas']++;
            continue;
        }
        if ($codigo === null || !isset($estados[$codigo])) {
            $nova[] = $c;
            continue;
        }
        $vistos[$codigo] = true;
        $est = $estados[$codigo];
        if ($est['avisoNovidades'] === true) {
            $contagem['registro_ligado']++;
            $nova[] = $c;
            continue;
        }
        $marca = ['em' => $est['em'], 'caminho' => $est['caminho']];
        if (($c['avisoNovidades'] ?? true) === false) {
            $contagem['ja_desligadas']++;
            if (($c['avisoMudanca']['em'] ?? null) !== $marca['em'] || ($c['avisoMudanca']['caminho'] ?? null) !== $marca['caminho']) {
                $c['avisoMudanca'] = $marca;
                $contagem['mudanca_restaurada']++;
            }
            $nova[] = $c;
            continue;
        }
        $c['avisoNovidades'] = false;
        $c['avisoMudanca'] = $marca;
        $contagem['a_desligar']++;
        $nova[] = $c;
    }
    foreach (array_keys($estados) as $codigo) {
        if ($estados[$codigo]['avisoNovidades'] === false && !isset($vistos[$codigo]) && !isset($excluidas[$codigo])) {
            $contagem['codigos_sem_conta']++;
        }
    }
    $bloqueio = $contagem['excluidas'] > 0 && d26_deixaria_sem_admin($antes, $nova) ? 'ultimo-admin' : null;
    $dados['usuarios'] = $nova;
    return ['dados' => $dados, 'contagem' => $contagem, 'bloqueio' => $bloqueio];
}

/** @param array<string, int> $c */
function reaplicarResumo(array $c): string
{
    return "contas no arquivo: {$c['contas']}; a desligar: {$c['a_desligar']}; já desligadas: {$c['ja_desligadas']}; "
        . "avisoMudanca restaurado: {$c['mudanca_restaurada']}; excluidas depois da cópia (não voltam): {$c['excluidas']}; "
        . "registro diz ligada (não se liga aqui): {$c['registro_ligado']}; códigos do registro sem conta: {$c['codigos_sem_conta']}";
}

if (!$aplicar) {
    $plano = reaplicarPlano(d26_ler_json($arquivoContas, D26_CONTAS_PADRAO), reaplicarLerRegistro($registro));
    echo 'simular (nada gravado) - ' . reaplicarResumo($plano['contagem']) . "\n";
    if ($plano['bloqueio'] !== null) {
        falha('a reaplicação tiraria o último administrador ativo; promova outro admin com definir-admin antes');
    }
    echo "Para gravar: php reaplicar-descadastros.php <dir-privado> --aplicar\n";
    exit(0);
}

$contagem = [];
try {
    d26_atualizar_json(
        $arquivoContas,
        D26_CONTAS_PADRAO,
        static function (array &$dados) use ($registro, &$contagem): string {
            $plano = reaplicarPlano($dados, reaplicarLerRegistro($registro));
            if ($plano['bloqueio'] !== null) {
                throw new RuntimeException($plano['bloqueio']); // antes da gravação: a trava solta e nada sai
            }
            $dados = $plano['dados'];
            $contagem = $plano['contagem'];
            return 'ok';
        },
        true,
        false
    );
} catch (RuntimeException) {
    falha('a reaplicação tiraria o último administrador ativo; nada foi gravado. Promova outro admin com definir-admin antes');
}
echo 'aplicado - ' . reaplicarResumo($contagem) . "\n";
