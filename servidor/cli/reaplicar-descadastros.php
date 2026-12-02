<?php
declare(strict_types=1);

/**
 * Reaplica os descadastros do aviso de novidades (EMN-R-USU) num usuarios.json RESTAURADO de backup.
 *
 * Lê PRIV/novidades-descadastros.jsonl (registro só de acréscimo, uma linha por mudança do aviso) e, para cada
 * conta cujo ÚLTIMO estado registrado é desligado, grava avisoNovidades=false. Regras:
 *  - só DESLIGA: nunca liga, mesmo que o registro diga ligado (quem voltou depois do backup fica como o backup deixou);
 *  - não toca avisoMudanca (data e caminho originais ficam como estão);
 *  - idempotente: rodar de novo não regrava nada;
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
 * Último estado registrado por código (true ligado, false desligado). Linha que não bate com o formato
 * aborta: um descadastro perdido em silêncio seria pior que parar.
 *
 * @return array<string, bool>
 */
function reaplicarLerRegistro(string $arquivo): array
{
    if (!is_file($arquivo)) {
        return [];
    }
    $estados = [];
    foreach (file($arquivo, FILE_IGNORE_NEW_LINES) ?: [] as $i => $linha) {
        $n = $i + 1;
        $d = json_decode($linha, true);
        if (!is_array($d) || !is_string($d['codigo'] ?? null) || preg_match('/^[0-9a-f]{64}$/D', $d['codigo']) !== 1
            || !is_string($d['em'] ?? null) || !in_array($d['caminho'] ?? null, D26_AVISO_CAMINHOS, true)
            || !is_bool($d['avisoNovidades'] ?? null)) {
            falha("registro malformado na linha $n; nada foi alterado");
        }
        $estados[$d['codigo']] = $d['avisoNovidades'];
    }
    return $estados;
}

/**
 * Função pura: aplica os desligamentos sobre os dados do usuarios.json e devolve os dados novos e as contagens.
 *
 * @param array<string, mixed> $dados
 * @param array<string, bool> $estados
 * @return array{dados: array<string, mixed>, contagem: array<string, int>}
 */
function reaplicarPlano(array $dados, array $estados): array
{
    $contagem = ['contas' => 0, 'a_desligar' => 0, 'ja_desligadas' => 0, 'registro_ligado' => 0, 'codigos_sem_conta' => 0];
    $vistos = [];
    foreach (($dados['usuarios'] ?? []) as $i => $c) {
        if (!is_array($c)) {
            continue;
        }
        $contagem['contas']++;
        $codigo = d26_aviso_codigo_uid($c['uid'] ?? null);
        if ($codigo === null || !array_key_exists($codigo, $estados)) {
            continue;
        }
        $vistos[$codigo] = true;
        if ($estados[$codigo] === true) {
            $contagem['registro_ligado']++;
            continue;
        }
        if (($c['avisoNovidades'] ?? true) === false) {
            $contagem['ja_desligadas']++;
            continue;
        }
        $dados['usuarios'][$i]['avisoNovidades'] = false;
        $contagem['a_desligar']++;
    }
    foreach ($estados as $codigo => $ligado) {
        if ($ligado === false && !isset($vistos[$codigo])) {
            $contagem['codigos_sem_conta']++;
        }
    }
    return ['dados' => $dados, 'contagem' => $contagem];
}

/** @param array<string, int> $c */
function reaplicarResumo(array $c): string
{
    return "contas no arquivo: {$c['contas']}; a desligar: {$c['a_desligar']}; já desligadas: {$c['ja_desligadas']}; "
        . "registro diz ligada (não se liga aqui): {$c['registro_ligado']}; códigos do registro sem conta: {$c['codigos_sem_conta']}";
}

if (!$aplicar) {
    $plano = reaplicarPlano(d26_ler_json($arquivoContas, D26_CONTAS_PADRAO), reaplicarLerRegistro($registro));
    echo 'simular (nada gravado) - ' . reaplicarResumo($plano['contagem']) . "\n";
    echo "Para gravar: php reaplicar-descadastros.php <dir-privado> --aplicar\n";
    exit(0);
}

$contagem = [];
d26_atualizar_json(
    $arquivoContas,
    D26_CONTAS_PADRAO,
    static function (array &$dados) use ($registro, &$contagem): string {
        $plano = reaplicarPlano($dados, reaplicarLerRegistro($registro));
        $dados = $plano['dados'];
        $contagem = $plano['contagem'];
        return 'ok';
    },
    true,
    false
);
echo 'aplicado - ' . reaplicarResumo($contagem) . "\n";
