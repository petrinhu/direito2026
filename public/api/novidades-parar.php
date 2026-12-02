<?php
declare(strict_types=1);

define('D26_API', true);
// O uid e o token vão na URL: em toda resposta deste endpoint o Referer leva só a origem (como o convite).
define('D26_REFERRER_API', 'strict-origin');
require __DIR__ . '/nucleo/inicio.php';
require_once __DIR__ . '/nucleo/portao.php';
require_once __DIR__ . '/nucleo/novidades.php';

/**
 * Descadastro público do aviso de novidades (EMN-F2). Sem login, sem sessão e sem cookie: o token derivado
 * (EMN-F1, `uid.HMAC`) é a autorização. GET mostra a tela com o botão e não lê conta. POST, e o one-click do
 * RFC 8058 (que chega sem Origin e sem cookie), só DESLIGA a preferência; nunca liga.
 *
 * Token errado, uid inexistente e token de outra conta saem com a mesma resposta (status e corpo), para não
 * revelar se a conta existe. Limite por IP com reserva própria ('descadastro'), separada do Esqueci, para que
 * um descadastro em massa de muitos alunos atrás do mesmo IP não tranque o site.
 */

/** Janela e teto do limite por IP do descadastro: 30 pedidos POST em 15 min por grupo de IP. */
const D26_DESCADASTRO_JANELA = 900;
const D26_DESCADASTRO_MAX_IP = 30;

/** Mensagem da tela de indisponibilidade: a chave do token falta ou está malformada (o detalhe vai só ao erros.log). */
const D26_DESCADASTRO_INDISPONIVEL = 'Não foi possível atender agora. Tente de novo em instantes.';

/** Conta de um uid, ou null. Lê o usuarios.json sem trava: a escrita que importa é a de d26_novidades_preferencia. */
function d26_descadastro_conta(string $priv, string $uid): ?array
{
    foreach (d26_contas_listar($priv) as $conta) {
        if (($conta['uid'] ?? null) === $uid) {
            return $conta;
        }
    }
    return null;
}


d26_metodo(['GET', 'POST']);
$priv = d26_priv();
$uid = is_string($_GET['uid'] ?? null) ? $_GET['uid'] : '';
$token = $_GET['token'] ?? null;
$tokenTexto = is_string($token) ? $token : '';
$acao = 'novidades-parar.php?' . http_build_query(['uid' => $uid, 'token' => $tokenTexto]);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    d26_portao_tela(200, d26_tela_novidades_parar('/api/' . $acao), PORTAO_CSP_TELA, D26_REFERRER_API);
}

// Descadastro válido: desliga e responde 200, sem tocar o limite (LGPD art. 18, § 2º: oposição imediata e gratuita).
// Já desligada: responde igual, sem regravar o usuarios.json (M5). Sem a chave: 503, e nada é criado (I1).
// Só a checagem do token toca a chave: o D26Indisponivel é da chave, e não de outra leitura (usuarios.json).
try {
    $confere = d26_novidades_token_confere($priv, $uid, $token);
} catch (D26Indisponivel) {
    d26_log_erro_em($priv, 'novidades-parar', 'chave do aviso de novidades ausente ou malformada');
    d26_portao_tela(503, d26_tela_novidades_mensagem(D26_DESCADASTRO_INDISPONIVEL), PORTAO_CSP_TELA, D26_REFERRER_API);
}
$conta = $confere ? d26_descadastro_conta($priv, $uid) : null;
if ($conta !== null && (($conta['avisoNovidades'] ?? true) === false
    || d26_novidades_preferencia($priv, (string) $conta['usuario'], false, 'link') === 'ok')) {
    d26_portao_tela(200, d26_tela_novidades_mensagem(D26_NOVIDADES_FEITO), PORTAO_CSP_TELA, D26_REFERRER_API);
}

// Só a tentativa inválida consome a reserva por IP: contra força bruta. Estourou, 429; senão, 400 (mesma resposta
// para token errado, uid inexistente e token de outra conta).
$ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$agora = time();
$coube = d26_limite_envio_reservar(
    $priv,
    d26_limite_chave_envio('descadastro', d26_limite_ip_agrupado($ip)),
    $agora,
    static fn (array $marcas, int $t): bool => d26_limite_envio_recentes($marcas, $t, D26_DESCADASTRO_JANELA) < D26_DESCADASTRO_MAX_IP
);
if (!$coube) {
    d26_portao_tela(429, d26_tela_novidades_mensagem(d26_frase_espera(D26_DESCADASTRO_JANELA)), PORTAO_CSP_TELA, D26_REFERRER_API);
}
d26_portao_tela(400, d26_tela_novidades_mensagem(D26_NOVIDADES_INVALIDO), PORTAO_CSP_TELA, D26_REFERRER_API);
