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
 * dentro do teto total do site. Retoma sem repetir (B-1): o registro é por versão e guarda o código derivado do uid,
 * nunca o e-mail; a retomada com outro hash (aluno que saiu ou entrou) conta quem já recebeu em todas as versões da janela.
 *
 * Saídas: 0 concluiu ou simulou; 1 recusou ou falhou; 2 parou no teto (retoma no dia seguinte; o hash que o líder confirma é o do --simular da retomada).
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
/** Marcador que só um privado sintético de teste tem (I-1): sem ele, --smtp-local recusa. Nunca no servidor. */
const D26_E2E_MARCADOR = 'e2e-sintetico.marcador';

/**
 * Código do registro de envios: derivado do uid, sha256 com domínio próprio, sem chave (nunca o e-mail). É
 * pseudonimização (LGPD art. 13, § 4º), e não anonimização; sem HMAC, por decisão do CISO (02/12), porque o uid
 * vem de random_bytes(16).
 */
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
        if (!d26_avisar_no_corpo($versao, $versaoNoAr, $ultimo)) {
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

/** Uma versão entra no corpo? Sem $ultimo (1º envio), só a versão no ar; depois, as versões após o último envio, até a no ar. */
function d26_avisar_no_corpo(string $versao, string $versaoNoAr, ?string $ultimo): bool
{
    if ($ultimo === null) {
        return $versao === $versaoNoAr;
    }
    return !(version_compare($versao, $ultimo, '<=') || version_compare($versao, $versaoNoAr, '>'));
}

/**
 * Versões cujo registro de envios conta para a dedupe deste envio: as do corpo, mais a versão no ar.
 *
 * @param list<array{versao?: mixed}> $historico
 * @return list<string>
 */
function d26_avisar_janela(array $historico, string $versaoNoAr, ?string $ultimo): array
{
    $janela = [$versaoNoAr];
    foreach ($historico as $entrada) {
        $versao = (string) ($entrada['versao'] ?? '');
        if ($versao !== '' && d26_avisar_no_corpo($versao, $versaoNoAr, $ultimo)) {
            $janela[] = $versao;
        }
    }
    return array_values(array_unique($janela));
}

/**
 * Nome do registro de envios de UMA versão. Derivado por hash: a versão vem do versao.json e nunca entra crua no
 * nome do arquivo. A trava do envio usa o mesmo nome.
 */
function d26_avisar_nome_registro(string $versao): string
{
    return 'v' . hash('sha256', 'envio-versao' . "\0" . $versao);
}

/**
 * Conjunto de códigos que já receberam, contando TODAS as versões da janela (B-1: por versão, não por hash). Assim,
 * uma retomada com outro hash (outro conjunto de destinatários) nunca reenvia a quem já recebeu, e um V2 publicado
 * no meio de um envio de V não repete V. Registro ilegível lança D26Indisponivel (falha fechada).
 *
 * @param list<string> $janela
 * @return array<string, true>
 */
function d26_avisar_ja_enviados(string $dir, array $janela, bool $primeiro = false): array
{
    $vistos = [];
    foreach ($janela as $versao) {
        foreach (d26_novidades_registro_ler($dir, d26_avisar_nome_registro($versao))['codigos'] as $codigo) {
            $vistos[$codigo] = true;
        }
    }
    if ($primeiro) {
        // N-1: no 1º envio, quem já recebeu num 1º envio parado (qualquer versão) não ganha outro primeiro envio.
        foreach (glob($dir . '/v*.json') ?: [] as $arq) {
            try {
                $registro = d26_novidades_registro_ler($dir, basename($arq, '.json'));
            } catch (D26Indisponivel) {
                throw new D26Indisponivel('registro de envio ilegível: a dedupe do 1º envio não pode fechar');
            }
            if (($registro['primeiro'] ?? null) === true) {
                foreach ($registro['codigos'] as $codigo) {
                    $vistos[$codigo] = true;
                }
            }
        }
    }
    return $vistos;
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
    $arquivo = $dir . '/' . D26_NOVIDADES_ULTIMO;
    if (!is_file($arquivo)) {
        return null;
    }
    $dados = d26_ler_json($arquivo, []);
    return is_string($dados['versao'] ?? null) ? $dados['versao'] : null;
}

/**
 * N-2 e N-12: há marca de envio podado que a retomada deve respeitar? Sem ultimo.json (1º envio), vale QUALQUER marca
 * do diretório: um 1º envio parado e podado não pode virar outro 1º envio para todos, seja qual for a versão nova. Com
 * envio anterior concluído, vale a marca de qualquer versão da janela (a da versão no ar inclusive). A marca só sai
 * com a ordem do líder (runbook, "Registro de envio travado").
 *
 * @param list<string> $janela
 */
function d26_avisar_podada(string $dir, array $janela, ?string $ultimo): bool
{
    if ($ultimo === null) {
        return (glob($dir . '/podado-*.marca') ?: []) !== [];
    }
    foreach ($janela as $versao) {
        if (is_file($dir . '/podado-' . d26_avisar_nome_registro($versao) . '.marca')) {
            return true;
        }
    }
    return false;
}

/** Estado comum ao simular e ao enviar: nada sai daqui. */
function d26_avisar_preparar(array $o): array
{
    $dir = $o['priv'] . '/' . D26_NOVIDADES_DIRETORIO;
    $ultimo = d26_avisar_ultimo($dir);
    $corpo = d26_avisar_corpo($o['historico'], $o['versaoNoAr'], $ultimo);
    $triagem = d26_avisar_triagem($o['contas'], $o['somenteAdmin']);
    $codigos = array_map(static fn (array $a): string => d26_avisar_codigo($a['uid']), $triagem['alvos']);
    $hash = $corpo === null ? '' : d26_avisar_hash($corpo['versao'], $corpo['assunto'], $corpo['itens'], $codigos, $ultimo === null);
    $nome = d26_avisar_nome_registro($o['versaoNoAr']);
    $janela = d26_avisar_janela($o['historico'], $o['versaoNoAr'], $ultimo);
    $registro = $o['somenteAdmin'] ? ['codigos' => [], 'fim' => null] : d26_novidades_registro_ler($dir, $nome);
    $vistos = $o['somenteAdmin'] ? [] : d26_avisar_ja_enviados($dir, $janela, $ultimo === null);
    return ['dir' => $dir, 'ultimo' => $ultimo, 'corpo' => $corpo, 'triagem' => $triagem, 'hash' => $hash,
        'nome' => $nome, 'janela' => $janela, 'registro' => $registro, 'vistos' => $vistos];
}

/**
 * Resumo do --simular. Não chama nada que conecte. Traz contagens e o corpo, nunca endereço.
 *
 * @return array<string, mixed>
 */
function d26_avisar_simular(array $o): array
{
    $p = d26_avisar_preparar($o);
    $ja = 0;
    foreach ($p['triagem']['alvos'] as $alvo) {
        if (!$o['somenteAdmin'] && isset($p['vistos'][d26_avisar_codigo($alvo['uid'])])) {
            $ja++;
        }
    }
    return [
        'podado' => !$o['somenteAdmin'] && d26_avisar_podada($p['dir'], $p['janela'], $p['ultimo']),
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
        'envio parado podado (retomada recusada): ' . ($resumo['podado'] ? 'sim' : 'não'),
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

/** Grava o registro da versão (nome por d26_avisar_nome_registro) com modo 600 e atômico, antes de cada envio. */
function d26_avisar_registro_gravar(string $dir, string $nome, array $registro): void
{
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    $antiga = umask(0077);
    try {
        d26_escrever_atomico($dir . '/' . $nome . '.json', json_encode($registro, JSON_THROW_ON_ERROR));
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
    // SEG2 (6): a faxina (D7) roda só no --enviar, nunca no --simular. Só apaga dentro de envios-novidades.
    $dirEnvios = $o['priv'] . '/' . D26_NOVIDADES_DIRETORIO;
    if (is_dir($dirEnvios)) {
        d26_novidades_faxina($dirEnvios, $o['agora']);
    }
    d26_novidades_faxina_excluidas($o['priv'], $o['agora']); // I-4: a exclusão antiga sai no envio, com ou sem pasta de envios
    d26_avisos_admin_faxina($o['priv'], $o['agora']); // EMN-AUD R3: a chave geral de mais de 90 dias sai no envio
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
    $somente = $o['somenteAdmin'];
    // N-2: a versão deste envio (ou, N-12, qualquer da janela) foi podada pela faxina: recusa, para não reenviar a quem
    // já recebeu. O somente-admin não grava registro, então não reenvia a ninguém e não é recusado por esta marca.
    if (!$somente && d26_avisar_podada($p['dir'], $p['janela'], $p['ultimo'])) {
        $res['parou'] = 'registro-podado';
        return $res;
    }
    // I-3 (K1, opção 1, líder em 02/12): a chave do token é criada num passo do rito, antes do backup. Sem a chave, mas com rastro de envio anterior (ultimo.json,
    // registro ou contagens), recusa e não cria: uma chave nova daria 400 em todo link já entregue (art. 18, § 2º).
    if (!is_file(d26_novidades_chave_arquivo($o['priv'])) && d26_avisar_ha_envio_anterior($o['priv'])) {
        $res['parou'] = 'chave-ausente';
        return $res;
    }
    // I1: o endpoint público só LÊ a chave. Ela vem do passo do rito; este CLI a cria só se ela faltar, sem rastro de envio anterior.
    d26_novidades_chave_criar($o['priv']);
    // SEG2/B-1: a trava é por VERSÃO. Invariante: só um processo grava o registro desta versão por vez; dois hashes da
    // mesma versão (H1 e H2) nunca rodam juntos, senão duplicariam. Outro processo da versão recusa, sem esperar.
    $trava = $somente ? null : d26_avisar_trava($p['dir'], $p['nome']);
    if (!$somente && $trava === null) {
        $res['parou'] = 'trava-ocupada';
        return $res;
    }
    try {
        $r = d26_avisar_enviar_sob_trava($o, $p, $res, $trava);
        if (!$somente) {
            // SEG2 (8d): as contagens ficam fora de envios-novidades (a faxina não as toca), sem e-mail nem uid.
            d26_avisar_contagem_gravar($o['priv'], [
                'versao' => $p['corpo']['versao'],
                'data' => gmdate('c', (int) $o['agora']),
                'enviados' => $r['enviados'],
                'ja' => $r['ja'],
                'falhas' => $r['falhas'],
                'parou' => $r['parou'],
                'hash' => $p['hash'],
                'excluidos' => $p['triagem']['excluidos'],
            ]);
        }
        return $r;
    } finally {
        if ($trava !== null) {
            flock($trava, LOCK_UN);
            fclose($trava);
        }
    }
}

/** Há rastro de envio anterior no privado: ultimo.json, algum registro em envios-novidades ou a linha de contagens. */
function d26_avisar_ha_envio_anterior(string $priv): bool
{
    $dir = $priv . '/' . D26_NOVIDADES_DIRETORIO;
    return is_file($dir . '/' . D26_NOVIDADES_ULTIMO)
        || (glob($dir . '/*.json') ?: []) !== []
        || is_file($priv . '/novidades-contagens.jsonl');
}

/** Uma linha JSON por envio, em PRIV/novidades-contagens.jsonl (modo 600, fora de envios-novidades). Só contagens. */
function d26_avisar_contagem_gravar(string $priv, array $linha): void
{
    $antiga = umask(0077);
    try {
        file_put_contents($priv . '/novidades-contagens.jsonl', json_encode($linha, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    } finally {
        umask($antiga);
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
 * Laço do envio, sempre com a trava da versão (ou somente-admin). B-1: o dedupe conta quem já recebeu em TODAS as
 * versões da janela, então uma retomada com outro hash segue do ponto certo. M-1: antes de cada envio, a pausa de lote
 * vem primeiro, e só depois relê a chave geral e a preferência da conta; a cota é reservada depois dessas releituras,
 * para que uma parada não consuma cota à toa.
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
    $lerGeral = $o['lerGeral'] ?? static fn (): bool => $o['geralLigada'] === true;
    $lerPreferencia = $o['lerPreferencia'] ?? static fn (string $login): bool => true;
    $lote = 0;
    // N-8: relê o registro SOB a trava. A cópia do preparo é anterior à trava: gravar a partir dela apagaria os códigos
    // que outro processo gravou entre o preparo e a trava.
    $registro = $somente ? $p['registro'] : d26_novidades_registro_ler($p['dir'], $p['nome']);
    $registro['primeiro'] = $p['ultimo'] === null; // N-1: marca o registro de 1º envio, para a dedupe das versões seguintes
    $vistos = $p['vistos'];
    foreach ($p['triagem']['alvos'] as $alvo) {
        if ($lote === D26_AVISAR_LOTE) {
            ($o['pausa'])(D26_AVISAR_PAUSA_S);
            $lote = 0;
        }
        if (($lerGeral)() !== true) {
            $res['parou'] = 'desligada';
            break;
        }
        if (!($lerPreferencia)($alvo['login'])) {
            continue; // o aluno desligou (ou saiu da conta) depois da triagem: não recebe o envio seguinte
        }
        if (!$somente) {
            $vistos = d26_avisar_ja_enviados($p['dir'], $p['janela'], $p['ultimo'] === null);
        }
        $codigo = d26_avisar_codigo($alvo['uid']);
        if (!$somente && isset($vistos[$codigo])) {
            $res['ja']++;
            continue;
        }
        // SEG2 (6): o total vem antes da sub-cota, para que uma parada no total não consuma a sub-cota de 40.
        if (!d26_correio_reservar_total($o['escrita'] ?? $o['priv'], $o['agora'])) {
            $res['parou'] = 'teto-total';
            break;
        }
        if (!d26_avisar_reservar_subteto($o['escrita'] ?? $o['priv'], $o['agora'])) {
            $res['parou'] = 'teto-sub';
            break;
        }
        if (!$somente) {
            $registro['codigos'][] = $codigo;
            $vistos[$codigo] = true;
            d26_avisar_registro_gravar($p['dir'], $p['nome'], d26_avisar_marcado($registro, $p['corpo']['versao'], $o['agora']));
        }
        try {
            $msg = ($o['montadora'])([
                'destinatario' => $alvo['email'],
                'itens' => $p['corpo']['itens'],
                'primeiroEnvio' => $p['ultimo'] === null,
                'linkSair' => ($o['linkSair'])($alvo['uid'], $alvo['login']),
                'linkAviso' => D26_ORIGEM . '/api/privacidade.php', // LIGAR-F8 e EMN-RODAPE: a montadora usa em todo envio
            ]);
            ($o['enviar'])($msg);
        } catch (Throwable $e) {
            d26_log_erro_em($o['escrita'] ?? $o['priv'], 'novidades', 'envio-' . $e::class);
            // SEG2 (7): falha de SMTP depois do DATA, sem código do servidor, é ambígua: a mensagem pode ter sido aceita.
            // Conta como enviada e o código fica no registro, sem reenvio. Um código do servidor (554 etc.) é recusa
            // definitiva: esse código sai do registro e o aluno recebe na retomada.
            $ambigua = $e instanceof D26EnvioFalhou && $e->etapa === 'dados' && $e->codigo === null;
            if ($ambigua) {
                $res['enviados']++;
            } else {
                if (!$somente) {
                    $registro['codigos'] = array_values(array_filter($registro['codigos'], static fn (string $c): bool => $c !== $codigo));
                    d26_avisar_registro_gravar($p['dir'], $p['nome'], d26_avisar_marcado($registro, $p['corpo']['versao'], $o['agora']));
                }
                $res['falhas']++;
            }
            $res['parou'] = 'falha';
            break;
        }
        $res['enviados']++;
        $lote++;
    }
    if ($res['parou'] === null && !$somente) {
        $registro['fim'] = $o['agora'];
        d26_avisar_registro_gravar($p['dir'], $p['nome'], d26_avisar_marcado($registro, $p['corpo']['versao'], $o['agora']));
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
        d26_escrever_atomico($dir . '/' . D26_NOVIDADES_ULTIMO, json_encode(['versao' => $versao, 'hash' => $hash], JSON_THROW_ON_ERROR));
    } finally {
        umask($antiga);
    }
}

/** Marca o registro com a versão e o último toque antes de cada gravação (o toque renova a janela de 7 dias). */
function d26_avisar_marcado(array $registro, string $versao, int $agora): array
{
    $registro['versao'] = $versao;
    $registro['toque'] = $agora;
    return $registro;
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

    [$pos, $opc] = d26_cli_separar($cmd, array_slice($argv, 1), ['simular', 'enviar', 'somente-admin', 'versao', 'confirmar', 'smtp-local']);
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

    // Só para o teste do e2e: o SMTP falso em loopback. Sem a flag, o envio segue o caminho de produção.
    $transporte = null;
    if (array_key_exists('smtp-local', $opc)) {
        // I-1: a senha que este modo usa é a do privado sintético de teste. Sem D26_E2E=1 e sem o marcador, recusa
        // ANTES de ler smtp.senha (correio.php lê a senha do privado) e antes de qualquer conexão ou gravação.
        if (getenv('D26_E2E') !== '1' || !is_file($priv . '/' . D26_E2E_MARCADOR)) {
            d26_cli_falha($cmd, '--smtp-local recusado: só com D26_E2E=1 e privado sintético de teste (nunca no servidor)');
        }
        $porta = $opc['smtp-local'];
        $loopback = preg_match('/^[1-9][0-9]{0,4}$/D', $porta) === 1 ? d26_correio_loopback('tcp://127.0.0.1:' . $porta) : null;
        if ($loopback === null) {
            d26_cli_falha($cmd, '--smtp-local recusado: só a porta numérica de 127.0.0.1');
        }
        $transporte = ['endereco' => $loopback, 'tls' => false];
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
        'enviar' => static function (array $msg) use ($priv, $transporte): void {
            d26_correio_enviar($msg, $priv, $transporte);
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
    if ($r['parou'] === 'registro-podado') {
        fwrite(STDERR, "$cmd: esta versão tem um envio parado que a faxina já podou. Retomar reenviaria a quem já recebeu. Nada foi enviado; só com a ordem do líder (runbook, registro de envio travado).\n");
    }
    if ($r['parou'] === 'chave-ausente') {
        fwrite(STDERR, "$cmd: chave do token ausente depois de um envio anterior: restaure novidades.chave do backup. Nada foi enviado.\n");
    }
    return in_array($r['parou'], ['teto-sub', 'teto-total'], true) ? 2 : 1;
}

if (realpath($_SERVER['argv'][0] ?? '') === __FILE__) {
    exit(d26_avisar_principal($argv));
}
