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
// A preferência vai antes da marca da pergunta: se a segunda falhar, a pergunta volta, e nunca religa quem desligou.
$pergunta = ($corpo['pergunta'] ?? false) === true;
if (d26_novidades_preferencia($priv, (string) $conta['usuario'], $ligado, $pergunta ? 'pergunta' : 'conta') !== 'ok') {
    d26_erro(401, 'sem-sessao', 'É preciso entrar para continuar.');
}
if ($pergunta) {
    d26_contas_mutar($priv, (string) $conta['usuario'], static function (array &$c): string {
        $c['avisoPerguntadoEm'] = gmdate('c');
        return 'ok';
    });
}

d26_responder(200, ['ok' => true, 'avisoNovidades' => $ligado]);
