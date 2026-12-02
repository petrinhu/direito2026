<?php
declare(strict_types=1);

if (!defined('D26_API')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/presenca-arquivo.php'; // N-10: a limpeza da conta excluída apaga a presença dela (d26_presenca_apagar)

/**
 * Aviso de novidades (EMN-F1): preferência por conta, chave geral e token de descadastro.
 *
 * Invariantes:
 * - O token é DERIVADO: `uid.HMAC-SHA256(chave, uid)`, com a chave em PRIV/novidades.chave. Não é guardado
 *   na conta, por isso nunca sai em d26_conta_publica nem na listagem. Estável entre envios.
 * - Girar a chave invalida todo token já emitido (falha fechada para os links entregues).
 * - Ler a chave NUNCA a cria: o endpoint público só lê (ausente ou malformada é D26Indisponivel). A criação
 *   é d26_novidades_chave_criar, explícita, usada só pelo CLI e pelo admin, sob trava, com modo 600 desde a
 *   criação. Arquivo corrompido nunca é regenerado (regenerar mataria os links já entregues); uma restauração
 *   sem a chave, se fosse regenerada em silêncio, quebraria todo link entregue.
 * - Chave geral ausente, corrompida ou com valor que não seja `true` vale DESLIGADA (falha fechada para o envio).
 *
 * Depende de contas.php (d26_contas_mutar) e de armazenamento.php (d26_ler_json, d26_travar, d26_escrever_atomico).
 */

/** Caminho da chave do token dentro do privado. */
function d26_novidades_chave_arquivo(string $priv): string
{
    return $priv . '/novidades.chave';
}

/** Lê a chave de um arquivo existente. Formato estrito: 64 hex, sem quebra de linha. Fora disso, D26Indisponivel. */
function d26_novidades_chave_lida(string $arquivo): string
{
    $texto = @file_get_contents($arquivo);
    if ($texto === false || preg_match('/^[0-9a-f]{64}$/D', $texto) !== 1) {
        throw new D26Indisponivel('chave do aviso de novidades ausente ou malformada');
    }
    return $texto;
}

/**
 * Grava a chave com modo 600 desde a criação: a umask 0077 vale só durante a escrita,
 * então o temporário nunca existe com permissão mais aberta.
 */
function d26_novidades_chave_gravar(string $arquivo, string $chave): void
{
    $antiga = umask(0077);
    try {
        d26_escrever_atomico($arquivo, $chave);
    } finally {
        umask($antiga);
    }
}

/** Chave do token, só leitura. Ausente ou malformada é D26Indisponivel: nunca se cria por leitura (I1). */
function d26_novidades_chave(string $priv): string
{
    return d26_novidades_chave_lida(d26_novidades_chave_arquivo($priv));
}

/**
 * Cria a chave SÓ se ausente (sob trava, com releitura dentro dela) e devolve a existente se já houver.
 * Chamada explícita, do CLI e do admin: o endpoint público nunca chama esta função.
 */
function d26_novidades_chave_criar(string $priv): string
{
    $arquivo = d26_novidades_chave_arquivo($priv);
    if (is_file($arquivo)) {
        return d26_novidades_chave_lida($arquivo);
    }
    $trava = d26_travar($arquivo);
    try {
        if (is_file($arquivo)) {
            return d26_novidades_chave_lida($arquivo);
        }
        $chave = bin2hex(random_bytes(32));
        d26_novidades_chave_gravar($arquivo, $chave);
        return $chave;
    } finally {
        d26_destravar($trava);
    }
}

/** Gira a chave: todo token emitido até aqui deixa de valer. Devolve a chave nova. */
function d26_novidades_girar_chave(string $priv): string
{
    $arquivo = d26_novidades_chave_arquivo($priv);
    $trava = d26_travar($arquivo);
    try {
        $chave = bin2hex(random_bytes(32));
        d26_novidades_chave_gravar($arquivo, $chave);
        return $chave;
    } finally {
        d26_destravar($trava);
    }
}

function d26_novidades_mac(string $priv, string $uid): string
{
    return hash_hmac('sha256', $uid, d26_novidades_chave($priv));
}

/**
 * Token de descadastro da conta: `uid.mac`. Null se a conta não tem uid no formato (sem uid não há o que derivar).
 *
 * @param array<string, mixed> $conta
 */
function d26_novidades_token(string $priv, array $conta): ?string
{
    $uid = $conta['uid'] ?? null;
    if (!is_string($uid) || preg_match('/^[0-9a-f]{32}$/D', $uid) !== 1) {
        return null;
    }
    return $uid . '.' . d26_novidades_mac($priv, $uid);
}

/**
 * Confere que o token pertence a esse uid: formato estrito (sem espaço, quebra de linha ou maiúscula),
 * uid do token igual ao informado e MAC igual, em tempo constante.
 */
function d26_novidades_token_confere(string $priv, string $uid, mixed $token): bool
{
    if (!is_string($token) || preg_match('/^([0-9a-f]{32})\.([0-9a-f]{64})$/D', $token, $partes) !== 1) {
        return false;
    }
    if (preg_match('/^[0-9a-f]{32}$/D', $uid) !== 1 || !hash_equals($uid, $partes[1])) {
        return false;
    }
    return hash_equals(d26_novidades_mac($priv, $uid), $partes[2]);
}

/**
 * Chave geral do envio: PRIV/avisos-novidades.json, formato `{"ligado": true}`. Ausente, corrompido ou
 * com qualquer valor que não seja `true` vale desligada: o envio para, nunca dispara por engano.
 */
function d26_novidades_geral_ligada(string $priv): bool
{
    try {
        $dados = d26_ler_json($priv . '/avisos-novidades.json', ['ligado' => false]);
    } catch (D26Indisponivel) {
        return false;
    }
    return ($dados['ligado'] ?? null) === true;
}

/**
 * Preferência da conta, sob a trava do usuarios.json. Grava o campo avisoNovidades e a marca avisoMudanca
 * (data e caminho: link, conta, pergunta ou painel) da conta indicada. Devolve 'ok' ou 'nao-encontrado'.
 */
function d26_novidades_preferencia(string $priv, string $login, bool $ligado, string $caminho): string
{
    $marca = d26_aviso_mudanca_nova($caminho);
    return d26_contas_mutar($priv, $login, static function (array &$conta) use ($priv, $ligado, $marca, $caminho): string {
        $conta['avisoNovidades'] = $ligado;
        $conta['avisoMudanca'] = $marca;
        d26_aviso_registrar($priv, $conta, $ligado, $caminho);
        return 'ok';
    });
}

/** Arquivo do registro de mudanças do aviso (EMN-R-USU), dentro do privado. Acréscimo, e as exclusões (I-4) podem apagar linhas. */
const D26_DESCADASTROS_REGISTRO = 'novidades-descadastros.jsonl';

/**
 * Prazo das cópias de segurança (7 dias, privacidade-texto.php:53). Uma linha "excluida" do registro sai depois dele (I-4):
 * a reaplicação só precisa dela enquanto a cópia restaurada pode ser tão antiga quanto o prazo. Decisão própria, separada
 * do prazo de envios (D7). Decidido pelo líder em 02/12 (I-4), registrado em docs/publicacao.md, R-USU.
 */
const D26_COPIAS_SEGURANCA_S = 7 * 86400;

/**
 * Código de uma conta no registro de mudanças (EMN-R-USU): sha256 com domínio próprio, sobre o uid. É PSEUDONIMIZAÇÃO
 * (LGPD art. 13, § 4º), não anonimização. Sem HMAC, por decisão do CISO (02/12): o uid vem de random_bytes(16), 128 bits,
 * não se enumera nem se inverte por força bruta; uma chave ficaria no mesmo privado que o usuarios.json, e perdê-la ou
 * girá-la quebraria a reaplicação e a dedupe. O código não muda se a chave do token for girada (senão o CLI de
 * reaplicação deixaria de achar quem saiu). Null se o uid não está no formato.
 */
function d26_aviso_codigo_uid(mixed $uid): ?string
{
    if (!is_string($uid) || preg_match('/^[0-9a-f]{32}$/D', $uid) !== 1) {
        return null;
    }
    return hash('sha256', 'descadastro|' . $uid);
}

/**
 * Acrescenta UMA linha ao registro de mudanças do aviso: código, data ISO, caminho e estado novo. Nada mais
 * (LGPD: o mínimo para reaplicar um descadastro depois de restaurar o usuarios.json). Quem chama já tem o
 * usuarios.json sob a trava; a falha de gravação lança D26Indisponivel e a mudança não acontece (falha fechada).
 *
 * @param array<string, mixed> $conta
 */
function d26_aviso_registrar(string $priv, array $conta, bool $ligado, string $caminho): void
{
    $codigo = d26_aviso_codigo_uid($conta['uid'] ?? null);
    if ($codigo === null || !in_array($caminho, D26_AVISO_CAMINHOS, true)) {
        throw new D26Indisponivel('conta sem uid no formato: a mudança do aviso não tem código para o registro');
    }
    d26_aviso_acrescentar($priv, json_encode(
        ['codigo' => $codigo, 'em' => gmdate('c'), 'caminho' => $caminho, 'avisoNovidades' => $ligado],
        JSON_THROW_ON_ERROR
    ) . "\n");
}

/**
 * Reescreve o registro de mudanças de forma atômica, sob a trava do usuarios.json (a mesma dos acréscimos). $sai recebe
 * cada linha já decodificada (array), ou null se a linha não lê como registro, e devolve true se ela deve sair. Linha
 * que não lê como registro NUNCA é apagada aqui: a reaplicação precisa ver o defeito (falha fechada). $acrescentar, se
 * não null, vai no fim. Não grava se nada mudou. Não pode ser chamada com a trava do usuarios.json já tomada (não é
 * reentrante): quem chama o faz fora dela.
 *
 * @param callable(array<string, mixed>|null): bool $sai
 */
function d26_aviso_registro_reescrever(string $priv, callable $sai, ?string $acrescentar = null): void
{
    d26_log_reescrever($priv, D26_DESCADASTROS_REGISTRO, static function (?array $d, string $linha) use ($sai): ?string {
        return $sai($d) ? null : $linha;
    }, $acrescentar);
}

/**
 * Reescreve um registro de log do privado (descadastros ou avisos do admin) linha a linha, sob a trava do usuarios.json
 * (a mesma que as gravações do log usam), com temporário e rename. $fn recebe cada linha decodificada (array, ou null
 * se não lê como JSON) e a linha crua, e devolve a linha a manter (talvez reescrita, no mesmo formato), ou null para
 * apagá-la. Linha que não se altera fica byte a byte igual, e nada é gravado se nada mudou. Não é reentrante: quem
 * chama não pode ter a trava do usuarios.json tomada.
 *
 * @param callable(array<string, mixed>|null, string): ?string $fn
 */
function d26_log_reescrever(string $priv, string $nome, callable $fn, ?string $acrescentar = null): void
{
    $trava = d26_travar(d26_contas_arquivo($priv));
    try {
        d26_log_gravar($priv, $nome, d26_log_conteudo_novo($priv, $nome, $fn, $acrescentar));
    } finally {
        d26_destravar($trava);
    }
}

/**
 * N-10: o conteúdo novo de um registro de log do privado, SEM gravar (null se nada muda). Quem chama tem a trava do
 * usuarios.json tomada (é o que d26_log_reescrever faz antes). Arquivo que não é comum ou não lê lança D26Indisponivel.
 * O contrato de $fn está em d26_log_reescrever.
 *
 * @param callable(array<string, mixed>|null, string): ?string $fn
 */
function d26_log_conteudo_novo(string $priv, string $nome, callable $fn, ?string $acrescentar): ?string
{
    $arquivo = $priv . '/' . $nome;
    if (file_exists($arquivo) && !is_file($arquivo)) {
        throw new D26Indisponivel('o registro ' . $nome . ' não é um arquivo comum');
    }
    $texto = '';
    if (is_file($arquivo)) {
        $lido = @file_get_contents($arquivo);
        if ($lido === false) {
            throw new D26Indisponivel('falha ao ler o registro ' . $nome);
        }
        $texto = $lido;
    }
    // Lê as linhas sem perder nenhuma: o último \n é separador, não linha; linha vazia fica como está.
    $linhas = $texto === '' ? [] : explode("\n", $texto);
    if ($linhas !== [] && end($linhas) === '') {
        array_pop($linhas);
    }
    $novas = [];
    $mudou = false;
    foreach ($linhas as $linha) {
        $d = json_decode($linha, true, 512);
        $nova = $fn(is_array($d) ? $d : null, $linha);
        if ($nova === null) {
            $mudou = true;
            continue;
        }
        if ($nova !== $linha) {
            $mudou = true;
        }
        $novas[] = $nova;
    }
    if ($acrescentar !== null) {
        $novas[] = $acrescentar;
        $mudou = true;
    }
    if (!$mudou) {
        return null;
    }
    $conteudo = '';
    foreach ($novas as $linha) {
        $conteudo .= $linha . "\n";
    }
    return $conteudo;
}

/** N-10: grava o conteúdo de d26_log_conteudo_novo, atômico e em modo 600. Null não grava. Com a trava do usuarios.json tomada. */
function d26_log_gravar(string $priv, string $nome, ?string $conteudo): void
{
    if ($conteudo !== null) {
        d26_escrever_atomico($priv . '/' . $nome, $conteudo);
    }
}

/**
 * Limpeza da conta EXCLUÍDA (I-2, I-4, EMN-AUD, N-10), chamada SOB a trava do usuarios.json pela rotina que vai tirar a
 * conta dele, ANTES de a tirar. Cobre os três lugares: o registro de descadastros (apaga as linhas do código e grava uma
 * "excluida"), o log do admin (R1: apaga as linhas em que ela é o alvo; R2: troca o login dela pelo código onde ela agiu,
 * sem apagar) e a presença. O conteúdo novo dos registros é calculado antes de qualquer gravação, e a presença só sai
 * depois disso: uma falha de leitura deixa tudo como estava. Falha lança, a rotina não grava o usuarios.json, a conta
 * segue, e repetir a exclusão refaz a limpeza. Conta sem uid no formato não tem código: nada é apagado do registro.
 *
 * @param array<string, mixed> $conta
 */
function d26_conta_limpar_excluida_sob_trava(string $priv, array $conta): void
{
    $login = (string) ($conta['usuario'] ?? '');
    $codigo = d26_aviso_codigo_uid($conta['uid'] ?? null);
    $novoRegistro = null;
    $novoAdmin = null;
    if ($codigo !== null) {
        $saida = json_encode(['codigo' => $codigo, 'em' => gmdate('c'), 'evento' => 'excluida'], JSON_THROW_ON_ERROR);
        $novoRegistro = d26_log_conteudo_novo(
            $priv,
            D26_DESCADASTROS_REGISTRO,
            static fn (?array $d, string $linha): ?string => ($d !== null && ($d['codigo'] ?? null) === $codigo) ? null : $linha,
            $saida
        );
        $novoAdmin = d26_log_conteudo_novo($priv, D26_AVISOS_ADMIN_REGISTRO, static function (?array $d, string $linha) use ($codigo, $login): ?string {
            if ($d === null) {
                return $linha;
            }
            if (($d['alvo'] ?? null) === $codigo) {
                return null;
            }
            if ($login !== '' && ($d['quem'] ?? null) === $login) {
                $d['quem'] = $codigo;
                return json_encode($d, JSON_THROW_ON_ERROR);
            }
            return $linha;
        }, null);
    }
    d26_presenca_apagar($priv, $login, null);
    if ($login !== '' && is_file(d26_presenca_arquivo($priv, $login))) {
        throw new D26Indisponivel('a presença da conta excluída não pôde ser apagada');
    }
    d26_log_gravar($priv, D26_DESCADASTROS_REGISTRO, $novoRegistro);
    d26_log_gravar($priv, D26_AVISOS_ADMIN_REGISTRO, $novoAdmin);
}

/**
 * I-4: faxina do registro. Apaga só as linhas "excluida" com data mais antiga que o prazo das cópias (D26_COPIAS_SEGURANCA_S).
 * A mudança de cada conta viva fica sempre, e linha sem data legível também fica (falha fechada). Sob a trava do
 * usuarios.json, como a exclusão. Roda no login do admin e no --enviar, sem depender da pasta de envios.
 */
function d26_novidades_faxina_excluidas(string $priv, int $agora): void
{
    $limite = $agora - D26_COPIAS_SEGURANCA_S;
    d26_aviso_registro_reescrever($priv, static function (?array $d) use ($limite): bool {
        if ($d === null || ($d['evento'] ?? null) !== 'excluida') {
            return false;
        }
        $t = strtotime((string) ($d['em'] ?? ''));
        return $t !== false && $t < $limite;
    });
}

/**
 * Arquivo do log de auditoria das ações de aviso do admin (EMN-AUD). Acréscimo pelas ações do admin, reescrita só pelas regras de exclusão e de prazo (R1 a R3), modo 600, dentro do privado.
 * Nunca guarda IP: quem chama grava só quem agiu, o quê e quando (d26_avisos_admin_registrar).
 */
const D26_AVISOS_ADMIN_REGISTRO = 'avisos-admin.jsonl';

/**
 * Acrescenta uma linha ao registro de mudanças (modo 600, só acréscimo). Falha lança D26Indisponivel.
 * $arquivo é o nome dentro do privado; por padrão, o registro de descadastros.
 */
function d26_aviso_acrescentar(string $priv, string $linha, string $arquivo = D26_DESCADASTROS_REGISTRO): void
{
    $antiga = umask(0077);
    try {
        $h = @fopen($priv . '/' . $arquivo, 'ab');
        if ($h === false) {
            throw new D26Indisponivel('falha ao abrir o registro de mudanças do aviso');
        }
        try {
            if (fwrite($h, $linha) !== strlen($linha) || !fflush($h)) {
                throw new D26Indisponivel('falha ao gravar o registro de mudanças do aviso');
            }
            @fsync($h);
        } finally {
            fclose($h);
        }
    } finally {
        umask($antiga);
    }
}

/**
 * Chave geral do envio (EMN-F5): grava PRIV/avisos-novidades.json sob trava própria, só com o booleano.
 * O admin é conferido ANTES, em usuarios.php. Quem lê é d26_novidades_geral_ligada.
 */
function d26_novidades_geral_gravar(string $priv, bool $ligado): void
{
    $arquivo = $priv . '/avisos-novidades.json';
    $trava = d26_travar($arquivo);
    try {
        d26_escrever_atomico($arquivo, json_encode(['ligado' => $ligado], JSON_THROW_ON_ERROR));
    } finally {
        d26_destravar($trava);
    }
}

/**
 * Log de auditoria de uma ação de aviso do admin (EMN-AUD): quem agiu (login do admin), o quê (ação, alvo e estado
 * novo) e quando. NUNCA o IP do cliente: esta função não recebe IP, e o log não tem campo para ele.
 */
function d26_avisos_admin_registrar(string $priv, string $quem, string $acao, ?string $alvo, bool $ligado): void
{
    d26_aviso_acrescentar($priv, json_encode(
        ['quem' => $quem, 'quando' => gmdate('c'), 'acao' => $acao, 'alvo' => $alvo, 'ligado' => $ligado],
        JSON_THROW_ON_ERROR
    ) . "\n", D26_AVISOS_ADMIN_REGISTRO);
}

/**
 * N-13 (CISO 4ª rev.): o log do admin não pode impedir o DESLIGAR. Desligar (chave geral false, ou aviso de um aluno
 * false) passa mesmo se o log não puder ser gravado: a falha vai ao erros.log, pela classe, e o efeito segue. Ligar
 * continua falhando fechado: a exceção sobe e nada muda. Quem chama já tem a trava do usuarios.json tomada.
 */
function d26_avisos_admin_registrar_ou_desligar(string $priv, string $quem, string $acao, ?string $alvo, bool $ligado): void
{
    if ($ligado) {
        d26_avisos_admin_registrar($priv, $quem, $acao, $alvo, true);
        return;
    }
    try {
        d26_avisos_admin_registrar($priv, $quem, $acao, $alvo, false);
    } catch (Throwable $e) {
        d26_log_erro_em($priv, 'avisos-admin', 'log do desligar falhou (' . $e::class . ')');
    }
}

const D26_NOVIDADES_REGISTRO_S = 7 * 86400;
const D26_NOVIDADES_DIRETORIO = 'envios-novidades';
const D26_NOVIDADES_ULTIMO = 'ultimo.json';

/** Registro de envios de uma versão (B-1, nome de d26_avisar_nome_registro): versao, codigos, toque e fim (null em curso). */
function d26_novidades_registro_ler(string $dir, string $hash): array
{
    $arquivo = $dir . '/' . $hash . '.json';
    $dados = d26_ler_json($arquivo, ['codigos' => [], 'fim' => null]);
    $dados['codigos'] = array_values(array_filter((array) ($dados['codigos'] ?? []), 'is_string'));
    return $dados;
}

/** Apaga, só dentro de $dir, o que d26_novidades_podar não mantém; o envio parado deixa antes a marca do N-2. Corrompido fica. */
function d26_novidades_faxina(string $dir, int $agora): void
{
    $registros = [];
    foreach (glob($dir . '/*.json') ?: [] as $arq) {
        $nome = basename($arq, '.json');
        if ($nome === basename(D26_NOVIDADES_ULTIMO, '.json')) {
            continue;
        }
        try {
            $registros[$nome] = d26_novidades_registro_ler($dir, $nome);
        } catch (D26Indisponivel) {
            continue;
        }
    }
    foreach (array_keys(array_diff_key($registros, d26_novidades_podar($registros, $agora))) as $nome) {
        $arq = $dir . '/' . $nome . '.json';
        if (is_file($arq) && realpath(dirname($arq)) === realpath($dir)) {
            if (($registros[$nome]['fim'] ?? null) === null) {
                d26_novidades_marcar_podado($dir, $nome, $registros[$nome]); // N-2: antes de apagar o envio parado
            }
            unlink($arq);
        }
    }
}

/**
 * N-2: a faxina de um envio parado (fim nulo) deixa a marca mínima podado-<nome>.marca: a versão e o total de
 * códigos, sem código, uid nem e-mail. A CLI recusa retomar essa versão (registro-podado), para não reenviar a
 * quem já recebeu. A marca sai só com a ordem do líder (runbook, "Registro de envio travado").
 *
 * @param array<string, mixed> $registro
 */
function d26_novidades_marcar_podado(string $dir, string $nome, array $registro): void
{
    $marca = [
        'versao' => is_string($registro['versao'] ?? null) ? $registro['versao'] : null,
        'total' => count((array) ($registro['codigos'] ?? [])),
    ];
    $antiga = umask(0077);
    try {
        d26_escrever_atomico($dir . '/podado-' . $nome . '.marca', json_encode($marca, JSON_THROW_ON_ERROR));
    } finally {
        umask($antiga);
    }
}

/**
 * Poda pura. Com fim, sai quando o fim faz mais de 7 dias. Em curso (fim null), sai quando o último toque faz mais de
 * 7 dias (envio travado). Em curso sem toque (gravado antes deste campo) fica: falha fechada, sem data para podar.
 *
 * @param array<string, array<string, mixed>> $registros
 * @return array<string, array<string, mixed>>
 */
function d26_novidades_podar(array $registros, int $agora): array
{
    $limite = $agora - D26_NOVIDADES_REGISTRO_S;
    return array_filter($registros, static function (array $r) use ($limite): bool {
        if (is_int($r['fim'] ?? null)) {
            return $r['fim'] >= $limite;
        }
        if (is_int($r['toque'] ?? null)) {
            return $r['toque'] >= $limite;
        }
        return true;
    });
}

/**
 * Prazo das linhas da chave geral no log de avisos do admin (EMN-AUD, R3). Só essas linhas (sem alvo) têm prazo fixo;
 * as das contas saem pelas regras de exclusão (R1 e R2), não por tempo.
 */
const D26_AVISOS_GERAL_PRAZO_S = 90 * 86400;

/**
 * EMN-AUD R3: faxina do log de avisos do admin. Apaga só as linhas da chave geral (acao avisos-geral, sem alvo) com
 * "quando" mais antigo que o prazo (estritamente: 90 dias exatos ficam). Linha ilegível e linha de conta ficam.
 * Roda no login do admin e no --enviar, pela mesma rotina de reescrita sob a trava do usuarios.json.
 */
function d26_avisos_admin_faxina(string $priv, int $agora): void
{
    $limite = $agora - D26_AVISOS_GERAL_PRAZO_S;
    d26_log_reescrever($priv, D26_AVISOS_ADMIN_REGISTRO, static function (?array $d, string $linha) use ($limite): ?string {
        if ($d === null || ($d['acao'] ?? null) !== 'avisos-geral' || ($d['alvo'] ?? null) !== null) {
            return $linha;
        }
        $t = strtotime((string) ($d['quando'] ?? ''));
        return ($t !== false && $t < $limite) ? null : $linha;
    });
}

/**
 * SEG2 (8c), I-4 e EMN-AUD R3: as três faxinas por prazo (envios, marca de conta excluída e chave geral do log do
 * admin) rodam também no login do admin, sem o CLI. Best effort: cada falha vai para erros.log e não derruba o login.
 */
function d26_novidades_faxina_login(string $priv, int $agora): void
{
    try {
        $dir = $priv . '/' . D26_NOVIDADES_DIRETORIO;
        if (is_dir($dir)) {
            d26_novidades_faxina($dir, $agora);
        }
    } catch (Throwable $e) {
        d26_log_erro_em($priv, 'novidades', 'faxina-login-' . $e::class);
    }
    // I-4: fora do guarda da pasta de envios, porque a exclusão antiga existe antes de qualquer envio.
    try {
        d26_novidades_faxina_excluidas($priv, $agora);
    } catch (Throwable $e) {
        d26_log_erro_em($priv, 'novidades', 'faxina-excluidas-login-' . $e::class);
    }
    try {
        d26_avisos_admin_faxina($priv, $agora); // EMN-AUD R3: a chave geral de mais de 90 dias
    } catch (Throwable $e) {
        d26_log_erro_em($priv, 'novidades', 'faxina-avisos-login-' . $e::class);
    }
}

