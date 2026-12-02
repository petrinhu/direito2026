<?php
declare(strict_types=1);

define('D26_API', true);
require __DIR__ . '/nucleo/inicio.php';
require_once __DIR__ . '/nucleo/correio.php'; // fora do preâmbulo: só o painel envia e-mail (EM-B3)
require_once __DIR__ . '/nucleo/novidades.php'; // EMN-F5: a chave geral do aviso (d26_novidades_geral_gravar)

d26_metodo(['GET', 'POST']);
$priv = d26_priv();
$conta = d26_sessao_iniciar($priv);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    d26_exigir_post_seguro();
}
$conta = d26_exigir_conta($conta);
if ($conta['admin'] !== true) {
    d26_erro(403, 'nao-admin', 'Acesso restrito a quem administra.');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $agora = time();
    d26_presenca_faxina_oportunista($priv, $agora); // ADM-F6b: a abertura do painel também faxina (no máximo a cada 10 min)
    d26_responder(200, ['ok' => true, 'avisosGeral' => d26_novidades_geral_ligada($priv), 'usuarios' => array_map(
        static fn (array $c): array => d26_conta_publica($c, $agora, d26_presenca_conectada_conta($priv, $c, $agora)),
        d26_contas_listar($priv)
    )]);
}

$corpo = d26_corpo_json();
$acao = $corpo['acao'] ?? null;
$alvo = $corpo['usuario'] ?? null;
// EMN-F5: 'avisos-geral' é da chave do site inteira, não de uma conta: não pede usuário.
if (!is_string($acao) || ($acao !== 'avisos-geral' && !is_string($alvo))) {
    d26_erro(400, 'invalido', 'Informe a ação e o usuário.');
}
if (!in_array($acao, ['criar', 'redefinir', 'ativar', 'desativar', 'excluir', 'revogar-aparelhos', 'email', 'desbloquear', 'avisos-geral', 'avisos-ligar', 'avisos-desligar'], true)) {
    d26_erro(400, 'acao-invalida', 'Ação desconhecida.');
}
// R9 (decisão do líder, 08/11/2026): a senha não passa pelo painel. Quem cria ou redefine recebe um link.
if (in_array($acao, ['criar', 'redefinir'], true) && array_key_exists('senhaProvisoria', $corpo)) {
    d26_erro(400, 'senha-provisoria-recusada', 'O painel não define senha. Use o link de primeiro acesso.');
}
// EM-B1: a ação 'email' é a única liberada sobre a própria conta, e só com a senha atual (8.1.2).
if (!in_array($acao, ['criar', 'email'], true) && $alvo === $conta['usuario']) {
    d26_erro(409, 'si-mesmo', 'Esta ação não pode ser feita sobre a própria conta.');
}

/**
 * Toda ação roda em d26_admin_agir: UMA mutação sob lock que revalida o ator
 * (admin, ativo, uid/versão da sessão) e recusa deixar o sistema sem admin ativo.
 */
$agir = static function (string $acao, string $alvo, ?string $hash, ?array $convite = null, ?string $email = null, ?string &$emailLido = null, bool $confirmacaoAluno = false, ?bool $geral = null) use ($priv, $conta): string {
    d26_teste_pausar('usuarios-antes-agir', (string) $conta['usuario']); // fora de lock; no-op em produção
    $r = d26_admin_agir($priv, $conta, $acao, $alvo, $hash, $convite, $email, $emailLido, $confirmacaoAluno, $geral);
    if ($r === 'ator-invalido') {
        d26_erro(401, 'sem-sessao', 'É preciso entrar para continuar.');
    }
    if ($r === 'ultimo-admin') {
        d26_erro(409, 'ultimo-admin', 'Esta ação deixaria o sistema sem nenhum administrador ativo.');
    }
    if ($r === 'aluno-saiu-sozinho') {
        d26_erro(409, 'aluno-saiu-sozinho', 'O aluno saiu sozinho. Religue só se ele pediu para voltar a receber.');
    }
    return $r;
};

// EMN-F5 / SEG2 (5): chave geral do aviso de novidades. Passa por d26_admin_agir, que revalida o ator sob a trava
// de usuarios.json antes de gravar a chave; o alvo não existe nesta ação.
if ($acao === 'avisos-geral') {
    $ligado = $corpo['ligado'] ?? null;
    if (!is_bool($ligado)) {
        d26_erro(400, 'invalido', 'Informe ligado como verdadeiro ou falso.');
    }
    $semEmail = null;
    $agir('avisos-geral', '', null, null, null, $semEmail, false, $ligado);
    d26_responder(200, ['ok' => true, 'ligado' => $ligado]);
}

/**
 * Link novo (CV-B1): o token nasce AQUI, fora do lock. A conta recebe só o sha256 e o prazo
 * (d26_convite_registro). A senha da conta fica inverificável até a pessoa usar o link (CV-B2).
 *
 * @return array{string, array{hash: string, expiraEm: int}} [token, registro]
 */
$novoConvite = static function (): array {
    $token = d26_convite_token();
    return [$token, d26_convite_registro($token, time())];
};

/**
 * Reautenticação da PRÓPRIA conta para trocar o e-mail (EM-B1, 8.1.2): a senha atual é conferida com o mesmo
 * Argon2id do login, e a tentativa passa pelo mesmo limite (reserva ANTES do hash, ordem de locks: tentativas,
 * depois usuários). Sem senha: 403 sem contar tentativa. Errada: 403, a tentativa fica contada.
 */
$reautenticar = static function (array $conta, mixed $senhaAtual) use ($priv): void {
    if (!is_string($senhaAtual) || $senhaAtual === '') {
        d26_erro(403, 'senha-atual-exigida', 'Informe a senha atual para trocar o seu e-mail.');
    }
    $login = (string) $conta['usuario'];
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $reserva = time();
    $res = d26_limite_reservar_detalhado($priv, $login, $ip, $reserva, static fn (): bool => d26_dispositivo_confiavel($priv, $login));
    if ($res['espera'] > 0) {
        d26_erro(429, 'aguarde', "Muitas tentativas. Aguarde {$res['espera']} segundos e tente de novo.", ['segundos' => $res['espera']]);
    }
    if (!d26_senha_confere($conta, $senhaAtual)) {
        d26_erro(403, 'senha-atual', 'A senha atual não confere.');
    }
    d26_limite_sucesso($priv, $login, $ip, $reserva, $res['inseriu']['c']);
};

if ($acao === 'criar') {
    if (!d26_login_valido($alvo)) {
        d26_erro(400, 'login-invalido', 'Use de 3 a 32 caracteres: letras, números, ponto, hífen ou sublinhado.');
    }
    // EM-B1: o e-mail é obrigatório na criação. Sem ele válido, nada é gravado.
    $email = d26_email_normalizar($corpo['email'] ?? null);
    if ($email === null) {
        d26_erro(400, 'email-invalido', 'E-mail inválido.');
    }
    [$token, $registro] = $novoConvite();
    $r = $agir('criar', $alvo, d26_hash_inverificavel(), $registro, $email);
    if ($r === 'existe') {
        d26_erro(409, 'existe', 'Já existe um usuário com esse nome.');
    }
    if ($r === 'email-em-uso') {
        d26_erro(409, 'email-em-uso', 'Este e-mail já está em outra conta.');
    }
    // E1 (8.1.4): depois do agir, fora de qualquer lock (TE1). A conta já existe, mesmo se o e-mail falhar.
    $envio = d26_painel_enviar($priv, $alvo, d26_correio_msg_convite($email, $alvo, D26_ORIGEM . d26_convite_caminho($token)));
    d26_responder(200, ['ok' => true, 'convite' => d26_convite_caminho($token), 'email' => $envio]);
}

if (!d26_login_valido($alvo)) {
    d26_erro(400, 'nao-encontrado', 'Usuário não encontrado.');
}

if ($acao === 'email') {
    $email = d26_email_normalizar($corpo['email'] ?? null);
    if ($email === null) {
        d26_erro(400, 'email-invalido', 'E-mail inválido.');
    }
    if ($alvo === $conta['usuario']) {
        $reautenticar($conta, $corpo['senhaAtual'] ?? null);
    }
    // Fora de qualquer lock: ponto de pausa do teste de corrida (no-op em produção). Chave = o alvo.
    d26_teste_pausar('email-antes-gravar', $alvo);
    $r = $agir('email', $alvo, null, null, $email);
    if ($r === 'email-em-uso') {
        d26_erro(409, 'email-em-uso', 'Este e-mail já está em outra conta.');
    }
    if ($r !== 'ok') {
        d26_erro(400, 'nao-encontrado', 'Usuário não encontrado.');
    }
    d26_responder(200, ['ok' => true]);
}

if ($acao === 'redefinir') {
    [$token, $registro] = $novoConvite();
    $emailAlvo = null; // preenchido DENTRO do lock do agir (P9): o E3 vai ao e-mail que a conta tinha ali
    if ($agir('redefinir', $alvo, d26_hash_inverificavel(), $registro, null, $emailAlvo) !== 'ok') {
        d26_erro(400, 'nao-encontrado', 'Usuário não encontrado.');
    }
    // Janela entre o lock do agir e o envio (P9). Fora de lock; no-op em produção.
    d26_teste_pausar('redefinir-antes-enviar', $alvo);
    // Depois do agir e fora do lock, como o CLI redefinir-senha: a pessoa não fica presa ao limite antigo.
    try {
        d26_limite_desbloquear_conta($priv, $alvo);
    } catch (Throwable $e) {
        d26_log_erro_em($priv, 'usuarios', 'redefinir: contadores não zerados (' . get_class($e) . ')');
    }
    // E3 (8.1.4): o destino é o e-mail lido no lock do agir, nunca um segundo acesso depois dele. Sem e-mail, a
    // resposta diz sem-email e só o link vai para copiar.
    $envio = $emailAlvo === null
        ? 'sem-email'
        : d26_painel_enviar($priv, $alvo, d26_correio_msg_redefinicao($emailAlvo, $alvo, D26_ORIGEM . d26_convite_caminho($token)));
    d26_responder(200, ['ok' => true, 'convite' => d26_convite_caminho($token), 'email' => $envio]);
}

// EMN-F5: religar quem saiu sozinho só com confirmacaoAlunoPediu === true (booleano). Nos demais, é false.
$confirmacaoAluno = ($corpo['confirmacaoAlunoPediu'] ?? null) === true;
$semEmail = null;
if ($agir($acao, $alvo, null, null, null, $semEmail, $confirmacaoAluno) !== 'ok') {
    d26_erro(400, 'nao-encontrado', 'Usuário não encontrado.');
}
// BL-B1 (9.1.4): Desbloquear também zera o limite de tentativas da conta, fora do lock, como o CLI faz.
if ($acao === 'desbloquear') {
    try {
        d26_limite_desbloquear_conta($priv, $alvo);
    } catch (Throwable $e) {
        d26_log_erro_em($priv, 'usuarios', 'desbloquear: contadores não zerados (' . get_class($e) . ')');
    }
}
// ADM-F6b: desativada sai da presença (sem conta ativa não há sessão aberta para mostrar). A presença da conta
// excluída sai antes, na limpeza de d26_admin_agir (N-10), e não por aqui.
if ($acao === 'desativar') {
    d26_presenca_apagar($priv, $alvo, null);
}
d26_responder(200, ['ok' => true]);

/**
 * Envio do painel (8.1.4) e marca de falha (8.1.2). O e-mail sai aqui, depois do lock do agir (TE1). Devolve
 * 'enviado', 'falhou', 'teto' ou 'reservado': a marca envioFalhouEm é gravada na falha e apagada no envio bem-sucedido.
 * 'reservado' (ROBO-EMAIL-RESERVADO) é destino em domínio reservado: não sai, não reserva o teto e não grava marca nem erro.
 *
 * @param array{destinatario: string, assunto: string, corpo: string} $mensagem
 */
function d26_painel_enviar(string $priv, string $login, array $mensagem): string
{
    if (d26_correio_destino_reservado($mensagem['destinatario'])) {
        return 'reservado';
    }
    // EM-SMTP-TETO-TOTAL: com o total do dia cheio, o e-mail não sai. A conta e o link existem; a marca fica.
    if (!d26_correio_reservar_total($priv, time())) {
        d26_contas_marcar_envio($priv, $login, gmdate('c'));
        return 'teto';
    }
    $saiu = d26_correio_avisar($priv, $mensagem);
    d26_contas_marcar_envio($priv, $login, $saiu ? null : gmdate('c'));
    return $saiu ? 'enviado' : 'falhou';
}
