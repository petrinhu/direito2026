<?php
declare(strict_types=1);

define('D26_API', true);
require __DIR__ . '/nucleo/inicio.php';
require_once __DIR__ . '/nucleo/novidades.php';

d26_metodo(['GET', 'POST']);
$priv = d26_priv();
// Sem sessão: 401. Troca de senha pendente: 403 (a pergunta espera a troca).
$conta = d26_exigir_conta(d26_sessao_iniciar($priv));

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    d26_responder(200, [
        'ok' => true,
        'avisoNovidades' => ($conta['avisoNovidades'] ?? true) === true,
        'perguntado' => is_string($conta['avisoPerguntadoEm'] ?? null),
        'csrf' => d26_csrf_token($priv),
    ]);
}

d26_exigir_post_seguro();
$corpo = d26_corpo_json();
$ligado = $corpo['ligado'] ?? null;
if (!is_bool($ligado)) {
    d26_erro(400, 'invalido', 'Informe ligado como verdadeiro ou falso.');
}

// Só a PRÓPRIA conta: o alvo é o usuário da sessão, nunca um campo do corpo.
// Preferência, marca da pergunta e marca de mudança (avisoMudanca, F1b) saem numa só mutação sob a trava do
// usuarios.json: ou gravam juntas, ou nenhuma. Assim a pergunta nunca fica marcada sem a preferência gravada.
$pergunta = ($corpo['pergunta'] ?? false) === true;
$caminho = $pergunta ? 'pergunta' : 'conta';
$efetivo = $ligado;
$status = d26_contas_mutar($priv, (string) $conta['usuario'], static function (array &$c) use ($priv, $ligado, $pergunta, $caminho, &$efetivo): string {
    // Com a pergunta, ligado:true não religa quem já saiu pelo link: a caixa pode ter ficado marcada na tela aberta.
    if ($pergunta && $ligado && ($c['avisoNovidades'] ?? true) === false) {
        $efetivo = false;
    } else {
        $c['avisoNovidades'] = $ligado;
        $c['avisoMudanca'] = d26_aviso_mudanca_nova($caminho);
        d26_aviso_registrar($priv, $c, $ligado, $caminho);
    }
    if ($pergunta) {
        $c['avisoPerguntadoEm'] = gmdate('c');
    }
    return 'ok';
});
if ($status !== 'ok') {
    d26_erro(401, 'sem-sessao', 'É preciso entrar para continuar.');
}

d26_responder(200, ['ok' => true, 'avisoNovidades' => $efetivo]);
