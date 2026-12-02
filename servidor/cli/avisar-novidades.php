<?php
declare(strict_types=1);

/**
 * Envio do aviso de novidades (EMN-F6, plano opção B, seção 4 e 5). Só o líder manda, por este CLI.
 *
 * Uso:
 *   php avisar-novidades.php <dir-privado> --versao=<versao.json no ar> --simular [--somente-admin]
 *   php avisar-novidades.php <dir-privado> --versao=<versao.json no ar> --enviar --confirmar=<hash> [--somente-admin]
 *
 * --simular não conecta. Mostra assunto, corpo, número de destinatários, excluídos por motivo e o hash. Nunca mostra
 * endereço. --enviar sem --confirmar igual ao hash do --simular recusa e não envia nada. A chave geral
 * (PRIV/avisos-novidades.json) precisa estar ligada. Lote de 20 com pausa de 60 s. Sub-teto 'novidades' de 40 por 24 h
 * dentro do teto total do site. Retoma sem repetir: o registro guarda o código derivado do uid, nunca o e-mail.
 *
 * Saídas: 0 concluiu ou simulou; 1 recusou ou falhou; 2 parou no teto (retoma no dia seguinte, com o mesmo hash).
 * Nenhum endereço sai na saída nem no erros.log.
 *
 * O núcleo puro (d26_avisar_*) recebe montadora, pausa e envio injetados: os testes o usam sem conectar.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

const D26_AVISAR_ASSUNTO = 'Temos novidades no site de resumos de direito';
const D26_AVISAR_TECNICA = 'Melhoria técnica';
const D26_AVISAR_LOTE = 20;
const D26_AVISAR_PAUSA_S = 60;
const D26_AVISAR_SUBTETO = 40;
const D26_AVISAR_REGISTRO_S = 7 * 86400;
const D26_AVISAR_DIRETORIO = 'envios-novidades';
const D26_AVISAR_ULTIMO = 'ultimo.json';

/** Código do registro de envios: derivado do uid, por outra chave que a do token de descadastro (nunca o e-mail). */
function d26_avisar_codigo(string $uid): string
{
    return hash('sha256', 'envio-novidades' . "\0" . $uid);
}

/**
 * Triagem pura. Ordem de exclusão: inativo, sem e-mail, sem uid, domínio reservado, desligado, nunca entrou (D3).
 * Só os alvos saem com o e-mail (para o envio); a contagem não traz endereço.
 *
 * @param list<array<string, mixed>> $contas
 * @return array{alvos: list<array{uid: string, login: string, email: string}>, excluidos: array<string, int>}
 */
function d26_avisar_triagem(array $contas, bool $somenteAdmin): array
{
    $excluidos = ['reservado' => 0, 'desligado' => 0, 'nuncaEntrou' => 0, 'inativo' => 0, 'semEmail' => 0, 'semUid' => 0];
    $alvos = [];
    foreach ($contas as $c) {
        if ($somenteAdmin && ($c['admin'] ?? false) !== true) {
            continue;
        }
        if (($c['ativo'] ?? null) !== true) {
            $excluidos['inativo']++;
            continue;
        }
        $email = $c['email'] ?? null;
        if (!is_string($email) || $email === '') {
            $excluidos['semEmail']++;
            continue;
        }
        $uid = $c['uid'] ?? null;
        if (!is_string($uid) || preg_match('/^[0-9a-f]{32}$/D', $uid) !== 1) {
            $excluidos['semUid']++;
            continue;
        }
        if (d26_correio_destino_reservado($email)) {
            $excluidos['reservado']++;
            continue;
        }
        if (($c['avisoNovidades'] ?? true) !== true) {
            $excluidos['desligado']++;
            continue;
        }
        if (!is_string($c['ultimoLogin'] ?? null)) {
            $excluidos['nuncaEntrou']++;
            continue;
        }
        $alvos[] = ['uid' => $uid, 'login' => (string) ($c['usuario'] ?? ''), 'email' => $email];
    }
    return ['alvos' => $alvos, 'excluidos' => $excluidos];
}

/**
 * Corpo do envio, pura. Sem $ultimo (1º envio): só a versão no ar. Com $ultimo: as versões depois dele, até a versão
 * no ar. "Melhoria técnica" não entra. Devolve null se não sobrou nenhum item (recusa "nada a enviar").
 *
 * @param list<array{versao?: mixed, novidades?: mixed}> $historico
 * @return array{versao: string, assunto: string, itens: list<string>}|null
 */
function d26_avisar_corpo(array $historico, string $versaoNoAr, ?string $ultimo): ?array
{
    $itens = [];
    foreach ($historico as $entrada) {
        $versao = (string) ($entrada['versao'] ?? '');
        if ($ultimo === null) {
            if ($versao !== $versaoNoAr) {
                continue;
            }
        } elseif (version_compare($versao, $ultimo, '<=') || version_compare($versao, $versaoNoAr, '>')) {
            continue;
        }
        foreach ((array) ($entrada['novidades'] ?? []) as $item) {
            if (is_string($item) && $item !== '' && $item !== D26_AVISAR_TECNICA) {
                $itens[] = $item;
            }
        }
    }
    if ($itens === []) {
        return null;
    }
    return ['versao' => $versaoNoAr, 'assunto' => D26_AVISAR_ASSUNTO, 'itens' => $itens];
}

/**
 * Hash que o líder confirma: versão, assunto, corpo, primeiroEnvio e a lista ORDENADA dos códigos (derivados do uid)
 * dos destinatários. Mudar a preferência de um aluno muda o conjunto e invalida o hash. Nunca entra e-mail.
 *
 * @param list<string> $codigos
 */
function d26_avisar_hash(string $versao, string $assunto, array $itens, array $codigos, bool $primeiroEnvio): string
{
    sort($codigos, SORT_STRING);
    return hash('sha256', json_encode(
        ['v' => $versao, 'a' => $assunto, 'i' => $itens, 'p' => $primeiroEnvio, 'c' => $codigos],
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
    ));
}

/** Versão do último envio concluído, ou null (1º envio). Corrompido lança, nunca vira 1º envio por engano. */
function d26_avisar_ultimo(string $dir): ?string
{
    $arquivo = $dir . '/' . D26_AVISAR_ULTIMO;
    if (!is_file($arquivo)) {
        return null;
    }
    $dados = d26_ler_json($arquivo, []);
    return is_string($dados['versao'] ?? null) ? $dados['versao'] : null;
}

/** Estado comum ao simular e ao enviar: nada sai daqui. */
function d26_avisar_preparar(array $o): array
{
    $dir = $o['priv'] . '/' . D26_AVISAR_DIRETORIO;
    if (is_dir($dir)) {
        d26_avisar_faxina($dir, $o['agora']); // D7: registro com fim há mais de 7 dias sai, só dentro de envios-novidades
    }
    $ultimo = d26_avisar_ultimo($dir);
    $corpo = d26_avisar_corpo($o['historico'], $o['versaoNoAr'], $ultimo);
    $triagem = d26_avisar_triagem($o['contas'], $o['somenteAdmin']);
    $codigos = array_map(static fn (array $a): string => d26_avisar_codigo($a['uid']), $triagem['alvos']);
    $hash = $corpo === null ? '' : d26_avisar_hash($corpo['versao'], $corpo['assunto'], $corpo['itens'], $codigos, $ultimo === null);
    $registro = $o['somenteAdmin'] ? ['codigos' => [], 'fim' => null] : d26_avisar_registro_ler($dir, $hash);
    return ['dir' => $dir, 'ultimo' => $ultimo, 'corpo' => $corpo, 'triagem' => $triagem, 'hash' => $hash, 'registro' => $registro];
}

/**
 * Resumo do --simular. Não chama nada que conecte. Traz contagens e o corpo, nunca endereço.
 *
 * @return array<string, mixed>
 */
function d26_avisar_simular(array $o): array
{
    $p = d26_avisar_preparar($o);
    $vistos = array_flip($p['registro']['codigos']);
    $ja = 0;
    foreach ($p['triagem']['alvos'] as $alvo) {
        if (!$o['somenteAdmin'] && isset($vistos[d26_avisar_codigo($alvo['uid'])])) {
            $ja++;
        }
    }
    return [
        'assunto' => $p['corpo']['assunto'] ?? D26_AVISAR_ASSUNTO,
        'versao' => $o['versaoNoAr'],
        'itens' => $p['corpo']['itens'] ?? [],
        'primeiroEnvio' => $p['ultimo'] === null,
        'geralLigada' => $o['geralLigada'],
        'destinatarios' => count($p['triagem']['alvos']),
        'jaEnviados' => $ja,
        'excluidos' => $p['triagem']['excluidos'],
        'hash' => $p['hash'],
    ];
}

/** Texto do --simular, em pt-br, sem endereço. */
function d26_avisar_texto_simular(array $resumo): string
{
    $linhas = [
        'assunto: ' . $resumo['assunto'],
        'versao no ar: ' . $resumo['versao'],
        'primeiro envio: ' . ($resumo['primeiroEnvio'] ? 'sim' : 'não'),
        'chave geral: ' . ($resumo['geralLigada'] ? 'ligada' : 'desligada'),
        'corpo:',
        $resumo['itens'] === [] ? '(nada a enviar)' : implode("\n\n", $resumo['itens']),
        '',
        'destinatarios: ' . $resumo['destinatarios'],
        'ja enviados nesta versão: ' . $resumo['jaEnviados'],
        'excluidos: reservado=' . $resumo['excluidos']['reservado']
            . ', desligado=' . $resumo['excluidos']['desligado']
            . ', nunca-entrou=' . $resumo['excluidos']['nuncaEntrou']
            . ', inativo=' . $resumo['excluidos']['inativo']
            . ', sem-email=' . $resumo['excluidos']['semEmail']
            . ', sem-uid=' . $resumo['excluidos']['semUid'],
        'hash: ' . $resumo['hash'],
    ];
    return implode("\n", $linhas) . "\n";
}

/** Registro de envios de um corpo (hash): codigos (derivados do uid) e fim (instante, ou null em curso). */
function d26_avisar_registro_ler(string $dir, string $hash): array
{
    $arquivo = $dir . '/' . $hash . '.json';
    $dados = d26_ler_json($arquivo, ['codigos' => [], 'fim' => null]);
    $dados['codigos'] = array_values(array_filter((array) ($dados['codigos'] ?? []), 'is_string'));
    return $dados;
}

/** Grava o registro com modo 600 e atômico, antes de cada envio: falha no meio não repete, só perde um aviso. */
function d26_avisar_registro_gravar(string $dir, string $hash, array $registro): void
{
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    $antiga = umask(0077);
    try {
        d26_escrever_atomico($dir . '/' . $hash . '.json', json_encode($registro, JSON_THROW_ON_ERROR));
    } finally {
        umask($antiga);
    }
}

/** Reserva um envio no sub-teto 'novidades' (40 em 24 h), dentro do total do site. */
function d26_avisar_reservar_subteto(string $priv, int $agora): bool
{
    return d26_limite_envio_reservar($priv, d26_limite_chave_envio('novidades'), $agora,
        static fn (array $marcas, int $t): bool => d26_limite_envio_recentes($marcas, $t, D26_ENVIO_JANELA_LONGA) < D26_AVISAR_SUBTETO);
}

/**
 * Envio. Ordem: corpo, chave geral, hash confirmado; depois, por destinatário: pula o que já saiu, reserva o sub-teto e
 * o total, pausa a cada lote, grava o código ANTES do envio e envia. Falha no meio para o lote e não repete.
 *
 * @return array{enviados: int, ja: int, parou: ?string, hash: string}
 */
function d26_avisar_enviar(array $o): array
{
    $p = d26_avisar_preparar($o);
    $res = ['enviados' => 0, 'ja' => 0, 'falhas' => 0, 'parou' => null, 'hash' => $p['hash']];
    if ($p['corpo'] === null) {
        $res['parou'] = 'nada';
        return $res;
    }
    if ($o['geralLigada'] !== true) {
        $res['parou'] = 'desligada';
        return $res;
    }
    if (!is_string($o['hashConfirmar']) || !hash_equals($p['hash'], $o['hashConfirmar'])) {
        $res['parou'] = 'hash';
        return $res;
    }
    // I1: o endpoint público só LÊ a chave. Quem a cria antes do 1º envio é este CLI, explicitamente.
    d26_novidades_chave_criar($o['priv']);
    $somente = $o['somenteAdmin'];
    // SEG2: a trava por hash vale durante todo o envio. Outro CLI com o mesmo hash recusa, sem esperar.
    // Invariante: só um processo grava o registro deste hash por vez, e a releitura abaixo vê o que o outro gravou.
    $trava = $somente ? null : d26_avisar_trava($p['dir'], $p['hash']);
    if (!$somente && $trava === null) {
        $res['parou'] = 'trava-ocupada';
        return $res;
    }
    try {
        return d26_avisar_enviar_sob_trava($o, $p, $res, $trava);
    } finally {
        if ($trava !== null) {
            flock($trava, LOCK_UN);
            fclose($trava);
        }
    }
}

/**
 * Trava exclusiva e não bloqueante do envio de um hash: envios-novidades/<hash>.lock, modo 600. Null se outro segura.
 *
 * @return resource|null
 */
function d26_avisar_trava(string $dir, string $hash)
{
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    $antiga = umask(0077);
    try {
        $h = fopen($dir . '/' . $hash . '.lock', 'c');
    } finally {
        umask($antiga);
    }
    if ($h === false) {
        return null;
    }
    if (!flock($h, LOCK_EX | LOCK_NB)) {
        fclose($h);
        return null;
    }
    return $h;
}

/**
 * Laço do envio, sempre com a trava do hash (ou somente-admin). Antes de cada destinatário relê: o registro, a chave
 * geral e a preferência da conta. Assim, "param na hora" vale no meio do lote e nenhum código sai duas vezes.
 *
 * @param array<string, mixed> $o
 * @param array<string, mixed> $p
 * @param array<string, mixed> $res
 * @param resource|null $trava
 * @return array<string, mixed>
 */
function d26_avisar_enviar_sob_trava(array $o, array $p, array $res, $trava): array
{
    $somente = $o['somenteAdmin'];
    if (!$somente && d26_avisar_envio_aberto($p['dir'], $p['hash'])) {
        $res['parou'] = 'outro-envio-aberto';
        return $res;
    }
    $lerGeral = $o['lerGeral'] ?? static fn (): bool => $o['geralLigada'] === true;
    $lerPreferencia = $o['lerPreferencia'] ?? static fn (string $login): bool => true;
    $lote = 0;
    $registro = $p['registro'];
    foreach ($p['triagem']['alvos'] as $alvo) {
        if (($lerGeral)() !== true) {
            $res['parou'] = 'desligada';
            break;
        }
        if (!($lerPreferencia)($alvo['login'])) {
            continue; // o aluno desligou (ou saiu da conta) depois da triagem: não recebe o envio seguinte
        }
        $registro = $somente ? $p['registro'] : d26_avisar_registro_ler($p['dir'], $p['hash']);
        $vistos = array_flip($registro['codigos']);
        $codigo = d26_avisar_codigo($alvo['uid']);
        if (!$somente && isset($vistos[$codigo])) {
            $res['ja']++;
            continue;
        }
        if (!d26_avisar_reservar_subteto($o['priv'], $o['agora'])) {
            $res['parou'] = 'teto-sub';
            break;
        }
        if (!d26_correio_reservar_total($o['priv'], $o['agora'])) {
            $res['parou'] = 'teto-total';
            break;
        }
        if ($lote === D26_AVISAR_LOTE) {
            ($o['pausa'])(D26_AVISAR_PAUSA_S);
            $lote = 0;
        }
        if (!$somente) {
            $registro['codigos'][] = $codigo;
            $vistos[$codigo] = true;
            d26_avisar_registro_gravar($p['dir'], $p['hash'], $registro);
        }
        try {
            $msg = ($o['montadora'])([
                'destinatario' => $alvo['email'],
                'itens' => $p['corpo']['itens'],
                'primeiroEnvio' => $p['ultimo'] === null,
                'linkSair' => ($o['linkSair'])($alvo['uid'], $alvo['login']),
                'linkAviso' => D26_ORIGEM . '/api/privacidade.php', // LIGAR-F8: a montadora só usa no 1º envio
            ]);
            ($o['enviar'])($msg);
        } catch (Throwable $e) {
            d26_log_erro_em($o['priv'], 'novidades', 'envio-' . $e::class);
            if (!$somente) {
                // Falha não conta como enviado: o código sai do registro e o aluno recebe na retomada.
                $registro['codigos'] = array_values(array_filter($registro['codigos'], static fn (string $c): bool => $c !== $codigo));
                d26_avisar_registro_gravar($p['dir'], $p['hash'], $registro);
            }
            $res['falhas']++;
            $res['parou'] = 'falha';
            break;
        }
        $res['enviados']++;
        $lote++;
    }
    if ($res['parou'] === null && !$somente) {
        $registro['fim'] = $o['agora'];
        d26_avisar_registro_gravar($p['dir'], $p['hash'], $registro);
        d26_avisar_ultimo_gravar($p['dir'], $p['corpo']['versao'], $p['hash']);
    }
    return $res;
}

/** Marca a versão como enviada. Só chamada quando o envio completo termina e não é somente admin. */
function d26_avisar_ultimo_gravar(string $dir, string $versao, string $hash): void
{
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    $antiga = umask(0077);
    try {
        d26_escrever_atomico($dir . '/' . D26_AVISAR_ULTIMO, json_encode(['versao' => $versao, 'hash' => $hash], JSON_THROW_ON_ERROR));
    } finally {
        umask($antiga);
    }
}

/** Há registro em curso (fim null) de OUTRO hash, falha fechada se não der para ler. Nunca mostra endereço. */
function d26_avisar_envio_aberto(string $dir, string $hashAtual): bool
{
    foreach (glob($dir . '/*.json') ?: [] as $arq) {
        $nome = basename($arq, '.json');
        if ($nome === basename(D26_AVISAR_ULTIMO, '.json') || $nome === $hashAtual) {
            continue;
        }
        try {
            $registro = d26_avisar_registro_ler($dir, $nome);
        } catch (D26Indisponivel) {
            return true;
        }
        if (($registro['fim'] ?? null) === null) {
            return true;
        }
    }
    return false;
}

/** Apaga, só dentro de $dir, os registros que a poda não mantém (fim há mais de 7 dias). Corrompido fica. */
function d26_avisar_faxina(string $dir, int $agora): void
{
    $registros = [];
    foreach (glob($dir . '/*.json') ?: [] as $arq) {
        $nome = basename($arq, '.json');
        if ($nome === basename(D26_AVISAR_ULTIMO, '.json')) {
            continue;
        }
        try {
            $registros[$nome] = d26_avisar_registro_ler($dir, $nome);
        } catch (D26Indisponivel) {
            continue;
        }
    }
    foreach (array_keys(array_diff_key($registros, d26_avisar_podar($registros, $agora))) as $nome) {
        $arq = $dir . '/' . $nome . '.json';
        if (is_file($arq) && realpath(dirname($arq)) === realpath($dir)) {
            unlink($arq);
        }
    }
}

/**
 * Poda pura: tira o registro cujo fim faz mais de 7 dias. Registro em curso (fim null) fica.
 *
 * @param array<string, array{codigos: list<string>, fim: ?int}> $registros
 * @return array<string, array{codigos: list<string>, fim: ?int}>
 */
function d26_avisar_podar(array $registros, int $agora): array
{
    return array_filter($registros, static fn (array $r): bool => !(is_int($r['fim'] ?? null) && $r['fim'] < $agora - D26_AVISAR_REGISTRO_S));
}

/**
 * Montadora do e-mail. Devolve a função de F3 ou null: sem ela, o CLI recusa e envia zero (falha fechada).
 * LIGAR-F3: único ponto de ligação com d26_correio_msg_novidades (correio.php, depois do merge da F3).
 */
function d26_avisar_montadora(string $nome): ?callable
{
    return function_exists($nome) ? Closure::fromCallable($nome) : null;
}

function d26_avisar_principal(array $argv): int
{
    $cmd = 'avisar-novidades';
    set_exception_handler(static function (Throwable $e) use ($cmd): void {
        fwrite(STDERR, "$cmd: erro interno (detalhes omitidos de propósito)\n");
        exit(1);
    });
    require __DIR__ . '/apoio/cli.php';
    d26_cli_carregar_nucleo($cmd, ['config', 'armazenamento', 'respostas', 'contas', 'limite', 'correio', 'novidades']);

    [$pos, $opc] = d26_cli_separar($cmd, array_slice($argv, 1), ['simular', 'enviar', 'somente-admin', 'versao', 'confirmar']);
    foreach (['simular', 'enviar', 'somente-admin'] as $flag) {
        if (($opc[$flag] ?? '') !== '') {
            d26_cli_falha($cmd, "--$flag não leva valor");
        }
    }
    $simular = array_key_exists('simular', $opc);
    $enviar = array_key_exists('enviar', $opc);
    if ($simular === $enviar) {
        d26_cli_falha($cmd, 'uso: informe exatamente um entre --simular e --enviar');
    }
    if (count($pos) !== 1) {
        d26_cli_falha($cmd, 'uso: php avisar-novidades.php <dir-privado> --versao=<versao.json> (--simular | --enviar --confirmar=<hash>) [--somente-admin]');
    }
    $priv = d26_cli_privado($cmd, $pos[0]);
    $caminhoVersao = $opc['versao'] ?? '';
    if ($caminhoVersao === '' || !is_file($caminhoVersao)) {
        d26_cli_falha($cmd, '--versao=<versao.json no ar> é obrigatório');
    }
    $versao = json_decode((string) file_get_contents($caminhoVersao), true, 64);
    if (!is_array($versao) || !is_string($versao['versao'] ?? null) || !is_array($versao['historico'] ?? null)) {
        d26_cli_falha($cmd, 'versao.json ilegível: falta versao ou historico');
    }

    $o = [
        'priv' => $priv,
        'versaoNoAr' => $versao['versao'],
        'historico' => $versao['historico'],
        'contas' => d26_contas_listar($priv),
        'somenteAdmin' => array_key_exists('somente-admin', $opc),
        'agora' => time(),
        'geralLigada' => d26_novidades_geral_ligada($priv),
        // SEG2: a chave geral e a preferência de cada conta são relidas antes de cada envio, não só no início.
        'lerGeral' => static fn (): bool => d26_novidades_geral_ligada($priv),
        'lerPreferencia' => static function (string $login) use ($priv): bool {
            $c = d26_contas_buscar($priv, $login);
            return $c !== null && ($c['ativo'] ?? null) === true && ($c['avisoNovidades'] ?? true) === true;
        },
        'hashConfirmar' => $opc['confirmar'] ?? null,
        'pausa' => static function (int $s): void {
            sleep($s);
        },
        'enviar' => static function (array $msg) use ($priv): void {
            d26_correio_enviar($msg, $priv);
        },
        'linkSair' => static function (string $uid, string $login) use ($priv): string {
            $token = d26_novidades_token($priv, ['uid' => $uid]) ?? '';
            return D26_ORIGEM . '/api/novidades-parar.php?' . http_build_query(['uid' => $uid, 'token' => $token]);
        },
    ];

    if ($simular) {
        echo d26_avisar_texto_simular(d26_avisar_simular($o));
        return 0;
    }

    $montadora = d26_avisar_montadora('d26_correio_msg_novidades'); // LIGAR-F3
    if ($montadora === null) {
        fwrite(STDERR, "$cmd: montadora do e-mail ausente (F3 não ligada): nada enviado\n");
        return 1;
    }
    $o['montadora'] = $montadora;
    $r = d26_avisar_enviar($o);
    echo "enviados: {$r['enviados']}\nja enviados: {$r['ja']}\nfalhas: {$r['falhas']}\nhash: {$r['hash']}\n";
    if ($r['parou'] === null) {
        return 0;
    }
    echo "parou: {$r['parou']}\n";
    return in_array($r['parou'], ['teto-sub', 'teto-total'], true) ? 2 : 1;
}

if (realpath($_SERVER['argv'][0] ?? '') === __FILE__) {
    exit(d26_avisar_principal($argv));
}
