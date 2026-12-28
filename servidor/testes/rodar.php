<?php
declare(strict_types=1);

/**
 * Runner de testes em PHP CLI puro (sem phpunit, nada a instalar).
 * Uso: php servidor/testes/rodar.php [filtro-no-nome] [--sem-servidor] [--sem-laco] [--processos=N]
 *      [--grupo=seguranca]
 * Descobre servidor/testes/*.teste.php. Sai com 1 se algum teste falhar ou
 * se nenhum for executado (piso de varredura não-vazia, L-36).
 *
 * Marcas: --sem-servidor pula os testes que precisam do php -S local; --sem-laco
 * pula os que precisam de escuta local ou de exec. Sem --sem-laco, o runner
 * pula os mesmos testes sozinho quando falta ao ambiente o exec ou a escuta
 * (função desabilitada): saem como "pulado por ambiente", nunca como falha.
 *
 * Parallel run (CI-MINIMO): with no filter, the test files are split into batches that run in 6
 * processes, and the files of EM_SERIE run alone at the end, one by one. With a filter, or without
 * exec or proc_open, everything runs in this process, as with --processos=1. --arquivos=a,b is what
 * the parent passes to each child. The parent registers every test too, so a child that dies or
 * skips one is a failure.
 *
 * --grupo=seguranca runs the security and privacy tests: every file but the ones in FORA_DA_SEGURANCA.
 */

require __DIR__ . '/apoio/base.php';

/** Verdadeiro quando o PHP deste processo consegue abrir escuta local e executar comando. */
function ambienteTemLaco(): bool
{
    return function_exists('exec') && function_exists('stream_socket_server');
}

/** Files that measure time or contention: other tests at their side would change what they measure. */
const EM_SERIE = '/^(limite|teto-|paralelo)/';

/** Slowest files: a batch of their own, started first, so that none holds the end of the run. A file missing here still runs. */
const LENTOS = [
    'convite.teste.php',
    'uso-simultaneo.teste.php',
    'email.teste.php',
    'concorrencia.teste.php',
    'avisos-admin.teste.php',
    'sessao-unica.teste.php',
    'dispositivo.teste.php',
    'acesso.teste.php',
    'correio-prazo.teste.php',
    'portao.teste.php',
    'usuarios.teste.php',
    'avisar-novidades.teste.php',
    'correio.teste.php',
    'convite-legado.teste.php',
    'troca-tela.teste.php',
    'troca.teste.php',
    'entrar.teste.php',
];

/** The other files share a process in batches of this size: each start costs a load of the suite and new Argon2id hashes. */
const POR_LOTE = 6;

/** Files with no test of login, session, permission, secret or personal data. In doubt, a file stays out of this list. */
const FORA_DA_SEGURANCA = [
    'correio-prazo.teste.php', // time limits of the mail client
    'presenca-aviso.teste.php', // one log line a day for the same failure
    'presenca-estrutura.teste.php', // which file each function lives in
    'temporarios.teste.php', // temporary folders of the tests themselves
];

/** @param list<array<string, mixed>> $testes @return array{int, int, int} executados, falharam, pulados */
function executarTestes(array $testes, bool $semLaco): array
{
    $executados = $falharam = $pulados = 0;
    foreach ($testes as $t) {
        if ($semLaco && $t['laco']) {
            $pulados++;
            echo "  pulado por ambiente  {$t['nome']}\n";
            continue;
        }
        $executados++;
        try {
            ($t['corpo'])();
            echo "  ok  {$t['nome']}\n";
        } catch (Throwable $e) {
            $falharam++;
            echo "FALHA {$t['nome']}\n      " . str_replace("\n", "\n      ", $e->getMessage()) . "\n";
        }
        Ambiente::limparTudo();
    }
    return [$executados, $falharam, $pulados];
}

/** Runs the files in this process and prints the time of each. @return array{int, int, int} executados, falharam, pulados */
function executarAqui(array $porArquivo, bool $semLaco): array
{
    $total = [0, 0, 0];
    foreach ($porArquivo as $arquivo => $testes) {
        $inicio = microtime(true);
        $deste = executarTestes($testes, $semLaco);
        printf("  -- %s: %d testes em %.1fs\n", $arquivo, $deste[0], microtime(true) - $inicio);
        $total = [$total[0] + $deste[0], $total[1] + $deste[1], $total[2] + $deste[2]];
    }
    return $total;
}

/** Starts the child of one batch; its output goes to an anonymous temporary file. @return array<string, mixed> */
function iniciarLote(string $lote, array $argumentos): array
{
    $saida = tmpfile();
    $proc = $saida === false ? false : proc_open(
        [PHP_BINARY, __FILE__, "--arquivos=$lote", ...$argumentos],
        [0 => ['file', '/dev/null', 'r'], 1 => $saida, 2 => $saida],
        $canos
    );
    if ($proc === false) {
        fwrite(STDERR, "rodar: não consegui iniciar o processo de $lote\n");
        exit(1);
    }
    return ['lote' => $lote, 'proc' => $proc, 'saida' => $saida];
}

/** Prints the child's output, and checks it against what the parent expected. @return array{int, int} */
function fecharLote(array $filho, int $rc, int $esperados): array
{
    rewind($filho['saida']);
    $texto = (string) stream_get_contents($filho['saida']);
    fclose($filho['saida']);
    proc_close($filho['proc']);
    $lido = preg_match('/^encontrados: \d+ \/ executados: (\d+) \/ falharam: (\d+) .*\npulados por ambiente: \d+\n/m', $texto, $m, PREG_OFFSET_CAPTURE);
    [$executados, $falharam] = $lido === 1 ? [(int) $m[1][0], (int) $m[2][0]] : [0, 0];
    echo $lido === 1 ? rtrim(substr($texto, 0, $m[0][1])) . "\n" . substr($texto, $m[0][1] + strlen($m[0][0])) : $texto;
    if ($falharam === 0 && ($rc !== 0 || $executados !== $esperados)) {
        $falharam = max(1, $esperados - $executados);
        echo "FALHA {$filho['lote']}: o processo saiu com $rc e executou $executados de $esperados testes\n";
    }
    return [$executados, $falharam];
}

/** @param array<string, int> $fila lote => testes esperados @return array{int, int} executados, falharam */
function executarFila(array $fila, int $processos, array $argumentos): array
{
    $total = [0, 0];
    $vivos = [];
    $espera = array_keys($fila);
    while ($espera !== [] || $vivos !== []) {
        while ($espera !== [] && count($vivos) < $processos) {
            $vivos[] = iniciarLote(array_shift($espera), $argumentos);
        }
        usleep(20000);
        foreach ($vivos as $i => $filho) {
            $estado = proc_get_status($filho['proc']);
            if ($estado['running']) {
                continue;
            }
            unset($vivos[$i]);
            [$executados, $falharam] = fecharLote($filho, $estado['exitcode'], $fila[$filho['lote']]);
            $total = [$total[0] + $executados, $total[1] + $falharam];
        }
    }
    return $total;
}

$argumentos = array_slice($argv, 1);
$semServidor = in_array('--sem-servidor', $argumentos, true);
$semLaco = in_array('--sem-laco', $argumentos, true) || !ambienteTemLaco();
$filtro = '';
$soArquivos = null;
$foraDoGrupo = [];
$processos = 6;
foreach ($argumentos as $a) {
    if (str_starts_with($a, '--arquivos=')) {
        $soArquivos = explode(',', substr($a, strlen('--arquivos=')));
    } elseif (str_starts_with($a, '--processos=')) {
        $processos = max(1, (int) substr($a, strlen('--processos=')));
    } elseif ($a === '--grupo=seguranca') {
        $foraDoGrupo = FORA_DA_SEGURANCA;
    } elseif (str_starts_with($a, '--grupo=')) {
        fwrite(STDERR, "rodar: grupo desconhecido\n");
        exit(1);
    } elseif (!str_starts_with($a, '--')) {
        $filtro = $a;
    }
}
if ($soArquivos !== null || $filtro !== '' || $semLaco || !function_exists('proc_open')) {
    $processos = 1;
}

/** @var array<string, list<array<string, mixed>>> $porArquivo tests to run, by file */
$porArquivo = [];
$arquivos = glob(__DIR__ . '/*.teste.php') ?: [];
sort($arquivos);
foreach ($arquivos as $arquivo) {
    $antes = count(Registro::$testes);
    require $arquivo;
    $nome = basename($arquivo);
    foreach (array_slice(Registro::$testes, $antes) as $t) {
        if (
            ($soArquivos === null || in_array($nome, $soArquivos, true))
            && !in_array($nome, $foraDoGrupo, true)
            && ($filtro === '' || str_contains($t['nome'], $filtro))
            && !($semServidor && $t['servidor'])
        ) {
            $porArquivo[$nome][] = $t;
        }
    }
}

$pulados = 0;
$inicio = microtime(true);
if ($semLaco && !ambienteTemLaco()) {
    echo "ambiente sem exec ou escuta local: testes com laço saem como pulado por ambiente\n";
}

if ($processos === 1) {
    [$executados, $falharam, $pulados] = executarAqui($porArquivo, $semLaco);
} else {
    $repassar = $semServidor ? ['--sem-servidor'] : [];
    $nomes = array_keys($porArquivo);
    $emSerie = array_values(preg_grep(EM_SERIE, $nomes) ?: []);
    $lentos = array_values(array_diff(array_intersect(LENTOS, $nomes), $emSerie));
    $lotes = array_merge(array_chunk($lentos, 1), array_chunk(array_diff($nomes, $emSerie, $lentos), POR_LOTE));
    // Batch name => number of tests that its child has to run.
    $esperados = static fn (array $lotes): array => array_combine(
        array_map(static fn (array $l): string => implode(',', $l), $lotes),
        array_map(static fn (array $l): int => array_sum(array_map(static fn (string $f): int => count($porArquivo[$f]), $l)), $lotes)
    );
    [$executados, $falharam] = executarFila($esperados($lotes), $processos, $repassar);
    [$maisExecutados, $maisFalhas] = executarFila($esperados($emSerie === [] ? [] : [$emSerie]), 1, $repassar);
    $executados += $maisExecutados;
    $falharam += $maisFalhas;
}

printf(
    "\nencontrados: %d / executados: %d / falharam: %d / %.1fs (PHP %s)\n",
    count(Registro::$testes),
    $executados,
    $falharam,
    microtime(true) - $inicio,
    PHP_VERSION
);
printf("pulados por ambiente: %d\n", $pulados);

if ($executados === 0) {
    fwrite(STDERR, "rodar: zero teste executado é portão quebrado, não suíte limpa\n");
    exit(1);
}
exit($falharam > 0 ? 1 : 0);
