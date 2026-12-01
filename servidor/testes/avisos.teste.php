<?php
declare(strict_types=1);

// EMN-F4: a conta lê e altera só a PRÓPRIA preferência de aviso de novidades (endpoint com sessão e CSRF).

teste('EMN-F4 avisos: sem sessão, GET e POST dão 401', function (): void {
    $a = Ambiente::novo();
    $a->semearUsuario('ana', 'SenhaAna12345', false, false);
    $anonimo = $a->clienteComSessao();
    igual(401, $anonimo->get('/api/avisos.php')->status, 'GET anônimo');
    igual(401, $anonimo->post('/api/avisos.php', ['ligado' => false])->status, 'POST anônimo');
});

teste('EMN-F4 avisos: POST sem X-CSRF-Token é recusado com 403 csrf, e nada muda', function (): void {
    $a = Ambiente::novo();
    $a->semearUsuario('ana', 'SenhaAna12345', false, false);
    $c = $a->entrar('ana', 'SenhaAna12345');
    $r = $c->post('/api/avisos.php', ['ligado' => false], ['X-CSRF-Token' => null]);
    igual(403, $r->status);
    igual('csrf', $r->json()['erro']);
    $ana = array_values(array_filter($a->lerUsuarios()['usuarios'], static fn (array $u): bool => $u['usuario'] === 'ana'))[0];
    igual(false, array_key_exists('avisoNovidades', $ana), 'a conta antiga segue sem o campo');
});

teste('EMN-F4 avisos: GET devolve só avisoNovidades (ausente vale ligado) e perguntado false, sem data', function (): void {
    $a = Ambiente::novo();
    $a->semearUsuario('ana', 'SenhaAna12345', false, false);
    $r = $a->entrar('ana', 'SenhaAna12345')->get('/api/avisos.php');
    igual(200, $r->status);
    $corpo = $r->json();
    igual(true, $corpo['avisoNovidades'], 'campo ausente vale ligado');
    igual(false, $corpo['perguntado'], 'sem avisoPerguntadoEm, ainda não foi perguntado');
    igual(false, array_key_exists('avisoPerguntadoEm', $corpo), 'a data não sai');
    naoContem('hash', $r->corpo);
});

teste('EMN-F4 avisos: POST da pergunta única grava a preferência e marca avisoPerguntadoEm', function (): void {
    $a = Ambiente::novo();
    $a->semearUsuario('ana', 'SenhaAna12345', false, false);
    $c = $a->entrar('ana', 'SenhaAna12345');
    $r = $c->post('/api/avisos.php', ['ligado' => false, 'pergunta' => true]);
    igual(200, $r->status);
    $ana = array_values(array_filter($a->lerUsuarios()['usuarios'], static fn (array $u): bool => $u['usuario'] === 'ana'))[0];
    igual(false, $ana['avisoNovidades'], 'desligou');
    verdadeiro(is_string($ana['avisoPerguntadoEm'] ?? null), 'marcou a pergunta');
    $depois = $c->get('/api/avisos.php')->json();
    igual(false, $depois['avisoNovidades']);
    igual(true, $depois['perguntado'], 'não pergunta de novo');
});

teste('EMN-F4 avisos: POST que não vem da pergunta não marca avisoPerguntadoEm', function (): void {
    $a = Ambiente::novo();
    $a->semearUsuario('ana', 'SenhaAna12345', false, false);
    $c = $a->entrar('ana', 'SenhaAna12345');
    igual(200, $c->post('/api/avisos.php', ['ligado' => false])->status);
    $ana = array_values(array_filter($a->lerUsuarios()['usuarios'], static fn (array $u): bool => $u['usuario'] === 'ana'))[0];
    igual(false, $ana['avisoNovidades']);
    igual(false, array_key_exists('avisoPerguntadoEm', $ana), 'só a pergunta única marca');
});

teste('EMN-F4 avisos: liga e desliga a própria preferência', function (): void {
    $a = Ambiente::novo();
    $a->semearUsuario('ana', 'SenhaAna12345', false, false);
    $c = $a->entrar('ana', 'SenhaAna12345');
    igual(200, $c->post('/api/avisos.php', ['ligado' => false])->status);
    igual(false, $c->get('/api/avisos.php')->json()['avisoNovidades']);
    igual(200, $c->post('/api/avisos.php', ['ligado' => true])->status);
    igual(true, $c->get('/api/avisos.php')->json()['avisoNovidades']);
});

teste('EMN-F4 avisos: valor não booleano é recusado com 400 e nada muda', function (): void {
    $a = Ambiente::novo();
    $a->semearUsuario('ana', 'SenhaAna12345', false, false);
    $c = $a->entrar('ana', 'SenhaAna12345');
    foreach ([null, 'false', 0, 1, []] as $v) {
        $r = $c->post('/api/avisos.php', ['ligado' => $v]);
        igual(400, $r->status, 'valor ' . json_encode($v));
    }
    igual(true, $c->get('/api/avisos.php')->json()['avisoNovidades'], 'continua ligado');
});

teste('EMN-F4 avisos: um usuário não altera a preferência de outro, mesmo com o nome no corpo', function (): void {
    $a = Ambiente::novo();
    $a->semearUsuario('ana', 'SenhaAna12345', false, false);
    $a->semearUsuario('bia', 'SenhaBia123456', false, false);
    $c = $a->entrar('ana', 'SenhaAna12345');
    igual(200, $c->post('/api/avisos.php', ['ligado' => false, 'usuario' => 'bia', 'login' => 'bia'], [])->status);
    $usuarios = $a->lerUsuarios()['usuarios'];
    $bia = array_values(array_filter($usuarios, static fn (array $u): bool => $u['usuario'] === 'bia'))[0];
    $ana = array_values(array_filter($usuarios, static fn (array $u): bool => $u['usuario'] === 'ana'))[0];
    igual(false, array_key_exists('avisoNovidades', $bia), 'bia segue como estava');
    igual(false, $ana['avisoNovidades'], 'só ana mudou');
});

teste('EMN-F4 avisos: com troca de senha obrigatória pendente, recusa com 403 troca-obrigatoria', function (): void {
    $a = Ambiente::novo();
    $a->semearUsuario('ana', 'SenhaAna12345', false, true);
    $c = $a->entrar('ana', 'SenhaAna12345');
    $r = $c->get('/api/avisos.php');
    igual(403, $r->status);
    igual('troca-obrigatoria', $r->json()['erro']);
});
