<?php
declare(strict_types=1);

require_once __DIR__ . '/apoio/nucleo.php';
require_once RAIZ_REPO . '/public/api/nucleo/novidades.php';

/**
 * EMN-F5: ações do admin sobre o aviso de novidades (usuarios.php). Só o admin age; religar quem saiu sozinho
 * (caminho 'link' ou 'conta') exige confirmacaoAlunoPediu=true, porque o aluno já disse não.
 */

/** Conta de um login no arquivo de contas, como o servidor a vê agora. */
function avisosContaDe(Ambiente $a, string $login): array
{
    return array_values(array_filter($a->lerUsuarios()['usuarios'], static fn (array $u): bool => $u['usuario'] === $login))[0];
}

/** Ambiente com o admin (chefe) e um aluno, ana, que saiu pelo caminho dado. */
function avisosAmbiente(string $caminho): Ambiente
{
    $a = Ambiente::novo();
    $a->semearUsuario('ana', 'SenhaAnaTeste1', false, false);
    d26_novidades_preferencia($a->priv, 'ana', false, $caminho);
    return $a;
}

teste('EMN-F5 avisos: as três ações recusam quem não é admin (403) e não gravam nada', function (): void {
    $a = avisosAmbiente('link');
    $a->semearUsuario('comum1', 'SenhaComum12345', false, false);
    $c = $a->entrar('comum1', 'SenhaComum12345');
    $antes = $a->lerUsuarios();
    foreach ([
        ['acao' => 'avisos-geral', 'ligado' => true],
        ['acao' => 'avisos-ligar', 'usuario' => 'ana', 'confirmacaoAlunoPediu' => true],
        ['acao' => 'avisos-desligar', 'usuario' => 'ana'],
    ] as $corpo) {
        $r = $c->post('/api/usuarios.php', $corpo);
        igual(403, $r->status, $corpo['acao'] . ' de não admin');
        igual('nao-admin', $r->json()['erro'], $corpo['acao'] . ': código');
    }
    igual($antes, $a->lerUsuarios(), 'nenhuma conta mudou');
    igual(false, is_file($a->priv . '/avisos-novidades.json'), 'a chave geral não foi criada');
    $a->parar();
});

teste('EMN-F5 avisos: a chave geral liga e desliga pelo admin, com resposta ok', function (): void {
    $a = avisosAmbiente('conta');
    $admin = $a->entrar();
    igual(200, $admin->post('/api/usuarios.php', ['acao' => 'avisos-geral', 'ligado' => true])->status, 'ligar a chave geral');
    igual(true, d26_novidades_geral_ligada($a->priv), 'a chave geral ficou ligada');
    igual(200, $admin->post('/api/usuarios.php', ['acao' => 'avisos-geral', 'ligado' => false])->status, 'desligar a chave geral');
    igual(false, d26_novidades_geral_ligada($a->priv), 'a chave geral ficou desligada');
    $a->parar();
});

teste('EMN-F5 avisos: a chave geral recusa valor que não seja booleano (400), sem gravar', function (): void {
    $a = avisosAmbiente('conta');
    $admin = $a->entrar();
    foreach (['true', 1, null] as $ruim) {
        $r = $admin->post('/api/usuarios.php', ['acao' => 'avisos-geral', 'ligado' => $ruim]);
        igual(400, $r->status, 'ligado = ' . var_export($ruim, true));
    }
    igual(false, is_file($a->priv . '/avisos-novidades.json'), 'nada gravado');
    $a->parar();
});

teste('EMN-F5 avisos: religar quem saiu pelo link recusa sem confirmação (409 aluno-saiu-sozinho)', function (): void {
    $a = avisosAmbiente('link');
    $r = $a->entrar()->post('/api/usuarios.php', ['acao' => 'avisos-ligar', 'usuario' => 'ana']);
    igual(409, $r->status, 'recusa');
    igual('aluno-saiu-sozinho', $r->json()['erro'], 'código');
    igual(false, avisosContaDe($a, 'ana')['avisoNovidades'] ?? 'AUSENTE', 'continua desligada');
    igual('link', avisosContaDe($a, 'ana')['avisoMudanca']['caminho'] ?? 'AUSENTE', 'a marca do aluno continua');
    $a->parar();
});

teste('EMN-F5 avisos: religar quem saiu em /conta recusa sem confirmação', function (): void {
    $a = avisosAmbiente('conta');
    igual(409, $a->entrar()->post('/api/usuarios.php', ['acao' => 'avisos-ligar', 'usuario' => 'ana'])->status, 'caminho conta recusa');
    $a->parar();
});

teste('EMN-F5 avisos: confirmacaoAlunoPediu só vale como true booleano; "true" em texto continua recusando', function (): void {
    $a = avisosAmbiente('link');
    igual(409, $a->entrar()->post('/api/usuarios.php', ['acao' => 'avisos-ligar', 'usuario' => 'ana', 'confirmacaoAlunoPediu' => 'true'])->status, 'texto não confirma');
    $a->parar();
});

teste('EMN-F5 avisos: com confirmacaoAlunoPediu=true, religa e grava o caminho painel', function (): void {
    $a = avisosAmbiente('link');
    $r = $a->entrar()->post('/api/usuarios.php', ['acao' => 'avisos-ligar', 'usuario' => 'ana', 'confirmacaoAlunoPediu' => true]);
    igual(200, $r->status, 'religa com a confirmação');
    igual(true, avisosContaDe($a, 'ana')['avisoNovidades'] ?? 'AUSENTE', 'ligada');
    igual('painel', avisosContaDe($a, 'ana')['avisoMudanca']['caminho'] ?? 'AUSENTE', 'a mudança foi do painel');
    $a->parar();
});

teste('EMN-F5 avisos: avisos-desligar desliga a conta e grava o caminho painel', function (): void {
    $a = avisosAmbiente('conta');
    $a->semearUsuario('bia', 'SenhaBiaTeste1', false, false);
    d26_novidades_preferencia($a->priv, 'bia', true, 'conta');
    igual(200, $a->entrar()->post('/api/usuarios.php', ['acao' => 'avisos-desligar', 'usuario' => 'bia'])->status, 'desliga');
    igual(false, avisosContaDe($a, 'bia')['avisoNovidades'] ?? 'AUSENTE', 'bia desligada');
    igual('painel', avisosContaDe($a, 'bia')['avisoMudanca']['caminho'] ?? 'AUSENTE', 'caminho painel');
    $a->parar();
});

teste('EMN-F5 avisos: conta antiga, sem avisoMudanca, religa sem pedir confirmação', function (): void {
    $a = Ambiente::novo();
    $a->semearUsuario('ana', 'SenhaAnaTeste1', false, false);
    igual(200, $a->entrar()->post('/api/usuarios.php', ['acao' => 'avisos-ligar', 'usuario' => 'ana'])->status, 'sem marca anterior, sem recusa');
    $a->parar();
});

teste('EMN-F5 avisos: conta inexistente dá 400 nao-encontrado', function (): void {
    $a = avisosAmbiente('link');
    igual(400, $a->entrar()->post('/api/usuarios.php', ['acao' => 'avisos-ligar', 'usuario' => 'ninguem', 'confirmacaoAlunoPediu' => true])->status, 'login ausente');
    $a->parar();
});

teste('EMN-F5 avisos: a listagem do admin traz a chave geral e a marca; o aluno não lê a listagem', function (): void {
    $a = avisosAmbiente('link');
    $admin = $a->entrar();
    $r = $admin->get('/api/usuarios.php');
    igual(false, $r->json()['avisosGeral'] ?? 'AUSENTE', 'chave geral ausente vale desligada');
    $ana = array_values(array_filter($r->json()['usuarios'], static fn (array $u): bool => $u['usuario'] === 'ana'))[0];
    igual('link', $ana['avisoMudanca']['caminho'] ?? 'AUSENTE', 'a marca sai só para o admin');
    $a->semearUsuario('bia', 'SenhaBiaTeste1', false, false);
    igual(403, $a->entrar('bia', 'SenhaBiaTeste1')->get('/api/usuarios.php')->status, 'o aluno não lê a listagem');
    $a->parar();
});

teste('EMN-F5 avisos: religar quem respondeu "não" na pergunta (caminho pergunta) recusa sem confirmação', function (): void {
    $a = avisosAmbiente('pergunta');
    igual(409, $a->entrar()->post('/api/usuarios.php', ['acao' => 'avisos-ligar', 'usuario' => 'ana'])->status, 'pergunta recusa');
    igual(200, $a->entrar()->post('/api/usuarios.php', ['acao' => 'avisos-ligar', 'usuario' => 'ana', 'confirmacaoAlunoPediu' => true])->status, 'com confirmação religa');
    $a->parar();
});

teste('EMN-SEG2 avisos: desligar uma conta já desligada pelo link não regrava o caminho (link, desligar, ligar sem confirmação dá aluno-saiu-sozinho)', function (): void {
    $a = avisosAmbiente('link');
    $admin = $a->entrar();
    igual(200, $admin->post('/api/usuarios.php', ['acao' => 'avisos-desligar', 'usuario' => 'ana'])->status, 'desligar a conta já desligada');
    igual('link', avisosContaDe($a, 'ana')['avisoMudanca']['caminho'] ?? 'AUSENTE', 'o caminho link continua gravado');
    $r = $admin->post('/api/usuarios.php', ['acao' => 'avisos-ligar', 'usuario' => 'ana']);
    igual(409, $r->status, 'religar sem confirmação recusa');
    igual('aluno-saiu-sozinho', $r->json()['erro'] ?? 'AUSENTE', 'código aluno-saiu-sozinho');
    igual(false, avisosContaDe($a, 'ana')['avisoNovidades'] ?? 'AUSENTE', 'ana segue desligada');
    $a->parar();
});

teste('EMN-SEG2 avisos-geral: admin desativado entre a leitura da sessão e a ação NÃO liga a chave geral (401, nada gravado)', function (): void {
    $a = Ambiente::novo(['workers' => 4]);
    $a->semearUsuario('segundo', 'SenhaSegundo123', true, false);
    $um = $a->entrar();
    $dois = $a->entrar('segundo', 'SenhaSegundo123');
    pausaLigar($a, 'usuarios-antes-agir', Ambiente::LOGIN_ADMIN);
    $req = postSemEsperar($um, '/api/usuarios.php', ['acao' => 'avisos-geral', 'ligado' => true]);
    pausaEsperarChegada($req, $a, 'usuarios-antes-agir');
    igual(200, $dois->post('/api/usuarios.php', ['acao' => 'desativar', 'usuario' => Ambiente::LOGIN_ADMIN])->status, 'o segundo admin desativa o primeiro');
    pausaSoltar($a, 'usuarios-antes-agir');
    [$status] = postConcluir($req);
    igual(401, $status, 'o ator já não é um admin ativo');
    igual(false, d26_novidades_geral_ligada($a->priv), 'a chave geral não foi ligada');
    $a->parar();
});

/** Linhas do log de auditoria das ações de aviso do admin (avisos-admin.jsonl, sem IP). */
function avisosLogLinhas(Ambiente $a): array
{
    $arq = $a->priv . '/avisos-admin.jsonl';
    if (!is_file($arq)) {
        return [];
    }
    return array_values(array_filter(explode("\n", (string) file_get_contents($arq)), static fn (string $l): bool => $l !== ''));
}

teste('EMN-AUD avisos: cada ação de aviso do admin grava quem, o quê e quando, sem nenhum IP no log', function (): void {
    $a = avisosAmbiente('conta');
    $admin = $a->entrar();
    igual(200, $admin->post('/api/usuarios.php', ['acao' => 'avisos-geral', 'ligado' => true])->status, 'ligar a chave geral');
    igual(200, $admin->post('/api/usuarios.php', ['acao' => 'avisos-ligar', 'usuario' => 'ana', 'confirmacaoAlunoPediu' => true])->status, 'religar ana');
    igual(200, $admin->post('/api/usuarios.php', ['acao' => 'avisos-desligar', 'usuario' => 'ana'])->status, 'desligar ana');

    $linhas = avisosLogLinhas($a);
    igual(3, count($linhas), 'uma linha por ação de aviso');
    $dados = array_map(static fn (string $l): array => json_decode($l, true, 512, JSON_THROW_ON_ERROR), $linhas);
    foreach ($dados as $d) {
        igual(Ambiente::LOGIN_ADMIN, $d['quem'] ?? null, 'quem é o admin que agiu');
        verdadeiro(is_string($d['quando'] ?? null) && strtotime($d['quando']) !== false, 'quando é data legível');
    }
    igual(['avisos-geral', 'avisos-ligar', 'avisos-desligar'], array_column($dados, 'acao'), 'o quê: ação, na ordem');
    igual([true, true, false], array_column($dados, 'ligado'), 'o quê: estado novo');
    igual(d26_aviso_codigo_uid(avisosContaDe($a, 'ana')['uid']), $dados[1]['alvo'] ?? null, 'o alvo é o código do uid, não o login');
    verdadeiro(strpos(file_get_contents($a->priv . '/avisos-admin.jsonl'), 'ana') === false, 'o login do aluno não aparece no log');

    $bruto = (string) file_get_contents($a->priv . '/avisos-admin.jsonl');
    verdadeiro(strpos($bruto, '127.0.0.1') === false && strpos($bruto, '::1') === false, 'o IP do cliente de teste não aparece no log');
    verdadeiro(preg_match('/\b\d{1,3}(\.\d{1,3}){3}\b/', $bruto) === 0, 'nenhum endereço IPv4 no log');
    // O registro que já existia para as mudanças de aviso (caminho painel) também não guarda IP.
    $descadastros = (string) @file_get_contents($a->priv . '/' . D26_DESCADASTROS_REGISTRO);
    verdadeiro($descadastros !== '' && strpos($descadastros, '127.0.0.1') === false && preg_match('/\b\d{1,3}(\.\d{1,3}){3}\b/', $descadastros) === 0, 'o registro de mudanças do aviso (painel) não guarda IP');
    $a->parar();
});

teste('EMN-AUD [R1]: excluir a conta apaga do log de avisos as linhas em que ela é o alvo, sem marca de 7 dias (API e função)', function (): void {
    $a = avisosAmbiente('conta');
    $a->semearUsuario('bia', 'SenhaBiaTeste123', false, false);
    $admin = $a->entrar();
    igual(200, $admin->post('/api/usuarios.php', ['acao' => 'avisos-geral', 'ligado' => true])->status, 'ligar a chave geral');
    igual(200, $admin->post('/api/usuarios.php', ['acao' => 'avisos-ligar', 'usuario' => 'ana', 'confirmacaoAlunoPediu' => true])->status, 'religar ana');
    igual(200, $admin->post('/api/usuarios.php', ['acao' => 'avisos-desligar', 'usuario' => 'bia'])->status, 'desligar bia');
    $codAna = d26_aviso_codigo_uid(avisosContaDe($a, 'ana')['uid']);
    $codBia = d26_aviso_codigo_uid(avisosContaDe($a, 'bia')['uid']);
    igual(3, count(avisosLogLinhas($a)), 'três linhas antes: geral, ana e bia');
    igual(200, $admin->post('/api/usuarios.php', ['acao' => 'excluir', 'usuario' => 'ana'])->status, 'excluir ana pela API');
    $texto = (string) file_get_contents($a->priv . '/avisos-admin.jsonl');
    naoContem($codAna, $texto, 'nenhuma linha de ana sobrou');
    naoContem('excluida', $texto, 'nenhuma marca de exclusão de 7 dias');
    igual(2, count(avisosLogLinhas($a)), 'sobram a geral e a de bia, sem tocar nelas');
    verdadeiro(str_contains($texto, $codBia), 'a linha de bia continua');
    igual('excluida', d26_contas_excluir($a->priv, 'bia'), 'excluir bia pela função');
    $texto = (string) file_get_contents($a->priv . '/avisos-admin.jsonl');
    naoContem($codBia, $texto, 'a linha de bia saiu pela função também');
    igual(1, count(avisosLogLinhas($a)), 'sobra só a linha da chave geral');
    $a->parar();
});

teste('EMN-AUD [R2]: excluir um admin troca o login dele pelo código da conta nas linhas em que ele é quem agiu, sem apagar nenhuma', function (): void {
    $a = avisosAmbiente('conta');
    $a->semearUsuario('vice', 'SenhaViceTeste123', true, false);
    $admin = $a->entrar();
    $vice = $a->entrar('vice', 'SenhaViceTeste123');
    igual(200, $admin->post('/api/usuarios.php', ['acao' => 'avisos-geral', 'ligado' => true])->status, 'o chefe liga a chave geral');
    igual(200, $vice->post('/api/usuarios.php', ['acao' => 'avisos-geral', 'ligado' => false])->status, 'o vice desliga a chave geral');
    igual(200, $vice->post('/api/usuarios.php', ['acao' => 'avisos-ligar', 'usuario' => 'ana', 'confirmacaoAlunoPediu' => true])->status, 'o vice religa ana');
    $codVice = d26_aviso_codigo_uid(avisosContaDe($a, 'vice')['uid']);
    $codAna = d26_aviso_codigo_uid(avisosContaDe($a, 'ana')['uid']);
    igual(3, count(avisosLogLinhas($a)), 'três linhas antes: geral do chefe, geral do vice e ana');
    igual(200, $admin->post('/api/usuarios.php', ['acao' => 'excluir', 'usuario' => 'vice'])->status, 'o chefe exclui o vice');

    $linhas = array_map(static fn (string $l): array => json_decode($l, true, 512, JSON_THROW_ON_ERROR), avisosLogLinhas($a));
    igual(3, count($linhas), 'nenhuma linha sai: a ação do vice continua no log');
    igual([Ambiente::LOGIN_ADMIN, $codVice, $codVice], array_column($linhas, 'quem'), 'quem: o login do vice virou o código da conta');
    igual([null, null, $codAna], array_column($linhas, 'alvo'), 'o alvo não muda');
    igual(['avisos-geral', 'avisos-geral', 'avisos-ligar'], array_column($linhas, 'acao'), 'ação, na ordem');
    naoContem('vice', (string) file_get_contents($a->priv . '/avisos-admin.jsonl'), 'o login do vice não aparece no log');
    $a->parar();
});

teste('EMN-AUD [R2]: a exclusão recusada (último admin) não mexe no log de avisos', function (): void {
    $dir = dirTemporario();
    $priv = $dir . '/privado';
    mkdir($priv, 0700, true);
    d26_contas_criar($priv, 'chefe', 'h', true);
    d26_contas_criar($priv, 'ana', 'h', false);
    $ator = d26_contas_buscar($priv, 'chefe');
    igual('ok', d26_admin_agir($priv, $ator, 'avisos-desligar', 'ana'), 'uma linha no log');
    $antes = (string) file_get_contents($priv . '/avisos-admin.jsonl');
    igual('ultimo-admin', d26_admin_agir($priv, $ator, 'excluir', 'chefe'), 'o único admin não sai');
    igual($antes, (string) file_get_contents($priv . '/avisos-admin.jsonl'), 'o log ficou como estava');
    apagarArvore($dir);
});

/** Linha do log de avisos do admin, no formato de d26_avisos_admin_registrar (chaves e ordem iguais). */
function avisosLinha(string $quem, string $quando, string $acao, ?string $alvo, bool $ligado): string
{
    return json_encode(['quem' => $quem, 'quando' => $quando, 'acao' => $acao, 'alvo' => $alvo, 'ligado' => $ligado], JSON_THROW_ON_ERROR) . "\n";
}

teste('EMN-AUD [R3]: a faxina do login tira a linha da chave geral com mais de 90 dias, e só ela (90 exatos ficam, linha ilegível fica)', function (): void {
    $a = avisosAmbiente('conta');
    $agora = time();
    $dia = 86400;
    $texto = avisosLinha('velho91', gmdate('c', $agora - 91 * $dia), 'avisos-geral', null, true)
        . avisosLinha('limite90', gmdate('c', $agora - 90 * $dia), 'avisos-geral', null, true)
        . avisosLinha('novo89', gmdate('c', $agora - 89 * $dia), 'avisos-geral', null, false)
        . avisosLinha('antigo400', gmdate('c', $agora - 400 * $dia), 'avisos-ligar', d26_aviso_codigo_uid(str_repeat('a', 32)), true)
        . "linha quebrada\n";
    file_put_contents($a->priv . '/avisos-admin.jsonl', $texto);
    d26_novidades_faxina_login($a->priv, $agora);
    $depois = (string) file_get_contents($a->priv . '/avisos-admin.jsonl');
    naoContem('velho91', $depois, 'a chave geral de 91 dias saiu');
    contem('limite90', $depois, 'a chave geral de 90 dias exatos fica');
    contem('novo89', $depois, 'a chave geral de 89 dias fica');
    contem('antigo400', $depois, 'a linha de conta, sem prazo fixo, fica com 400 dias');
    contem('linha quebrada', $depois, 'linha ilegível fica');
    $a->parar();
});

teste('EMN-AUD [R3]: o envio (--enviar) faz a mesma faxina da chave geral com mais de 90 dias', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $agora = 1_800_000_000;
    file_put_contents($priv . '/avisos-admin.jsonl',
        avisosLinha('velho91', gmdate('c', $agora - 91 * 86400), 'avisos-geral', null, true)
        . avisosLinha('novo89', gmdate('c', $agora - 89 * 86400), 'avisos-geral', null, true));
    $enviados = [];
    $pausas = [];
    $base = avisarOpcoes($priv, [avisarConta(1)], $enviados, $pausas);
    $hash = d26_avisar_simular($base)['hash'];
    d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    $depois = (string) file_get_contents($priv . '/avisos-admin.jsonl');
    naoContem('velho91', $depois, 'o envio tirou a chave geral de 91 dias');
    contem('novo89', $depois, 'o envio manteve a de 89 dias');
    apagarArvore(dirname($priv));
});

teste('EMN-AUD [R2b]: excluir uma conta troca o login dela pelo código nas linhas em que agiu, mesmo rebaixada de admin ou não admin', function (): void {
    $a = avisosAmbiente('conta');
    $a->semearUsuario('vice', 'SenhaViceTeste123', true, false);
    $admin = $a->entrar();
    $vice = $a->entrar('vice', 'SenhaViceTeste123');
    igual(200, $vice->post('/api/usuarios.php', ['acao' => 'avisos-geral', 'ligado' => true])->status, 'o vice liga a chave geral');
    $codVice = d26_aviso_codigo_uid(avisosContaDe($a, 'vice')['uid']);
    // Rebaixa o vice: a conta deixa de ser admin, mas as linhas dele continuam no log.
    $dados = $a->lerUsuarios();
    foreach ($dados['usuarios'] as $k => $c) {
        if ($c['usuario'] === 'vice') {
            $dados['usuarios'][$k]['admin'] = false;
        }
    }
    file_put_contents($a->priv . '/usuarios.json', json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    // Um aluno que agiu sem ser admin (linha escrita direto pela função de registro) também tem o login trocado.
    d26_avisos_admin_registrar($a->priv, 'ana', 'avisos-desligar', d26_aviso_codigo_uid(avisosContaDe($a, 'ana')['uid']), false);
    igual(200, $admin->post('/api/usuarios.php', ['acao' => 'excluir', 'usuario' => 'vice'])->status, 'o chefe exclui o vice rebaixado');
    $texto = (string) file_get_contents($a->priv . '/avisos-admin.jsonl');
    naoContem('vice', $texto, 'o login do vice rebaixado não aparece no log');
    igual(2, count(avisosLogLinhas($a)), 'a linha do vice fica, trocada pelo código');
    $linhas = array_map(static fn (string $l): array => json_decode($l, true, 512, JSON_THROW_ON_ERROR), avisosLogLinhas($a));
    igual([$codVice, 'ana'], array_column($linhas, 'quem'), 'quem é o código do vice; ana segue igual');
    $a->parar();
});

// ---- N-13 (CISO 4ª rev.): o log do admin não pode impedir o DESLIGAR (o lado seguro). Desligar passa mesmo se o log
// não grava, e a falha vai ao erros.log. Ligar continua falhando fechado. O log é tornado ilegível com um diretório no
// lugar do arquivo. Nomes começam com "EMN-AUD [N-13]".

teste('EMN-AUD [N-13]: desligar o aviso de um aluno passa mesmo com o log do admin inacessível; a falha vai ao erros.log', function (): void {
    $a = Ambiente::novo();
    $a->semearUsuario('ana', 'SenhaAnaTeste1', false, false);
    $admin = $a->entrar();
    mkdir($a->priv . '/' . D26_AVISOS_ADMIN_REGISTRO); // o log não pode ser gravado: é um diretório
    igual(200, $admin->post('/api/usuarios.php', ['acao' => 'avisos-desligar', 'usuario' => 'ana'])->status, 'desligar passa');
    igual(false, avisosContaDe($a, 'ana')['avisoNovidades'] ?? null, 'ana ficou desligada');
    verdadeiro(strpos((string) @file_get_contents($a->priv . '/erros.log'), 'avisos-admin') !== false, 'a falha do log foi ao erros.log');
    $a->parar();
});

teste('EMN-AUD [N-13]: desligar a chave geral passa mesmo com o log do admin inacessível; a falha vai ao erros.log', function (): void {
    $a = Ambiente::novo();
    $a->semearUsuario('ana', 'SenhaAnaTeste1', false, false);
    file_put_contents($a->priv . '/avisos-novidades.json', json_encode(['ligado' => true]));
    $admin = $a->entrar();
    mkdir($a->priv . '/' . D26_AVISOS_ADMIN_REGISTRO);
    igual(200, $admin->post('/api/usuarios.php', ['acao' => 'avisos-geral', 'ligado' => false])->status, 'desligar a chave geral passa');
    $geral = json_decode((string) file_get_contents($a->priv . '/avisos-novidades.json'), true);
    igual(false, $geral['ligado'] ?? null, 'a chave geral ficou desligada');
    verdadeiro(strpos((string) @file_get_contents($a->priv . '/erros.log'), 'avisos-admin') !== false, 'a falha do log foi ao erros.log');
    $a->parar();
});

teste('EMN-AUD [N-13]: ligar com o log do admin inacessível continua falhando fechado (nada muda)', function (): void {
    $a = Ambiente::novo();
    $a->semearUsuario('ana', 'SenhaAnaTeste1', false, false);
    d26_novidades_preferencia($a->priv, 'ana', false, 'painel');
    $admin = $a->entrar();
    mkdir($a->priv . '/' . D26_AVISOS_ADMIN_REGISTRO);
    $s = $admin->post('/api/usuarios.php', ['acao' => 'avisos-geral', 'ligado' => true])->status;
    verdadeiro($s !== 200, 'ligar a chave geral recusa quando o log não grava (status ' . $s . ')');
    verdadeiro(!is_file($a->priv . '/avisos-novidades.json') || json_decode((string) file_get_contents($a->priv . '/avisos-novidades.json'), true)['ligado'] !== true, 'a chave geral não ficou ligada');
    $s2 = $admin->post('/api/usuarios.php', ['acao' => 'avisos-ligar', 'usuario' => 'ana', 'confirmacaoAlunoPediu' => true])->status;
    verdadeiro($s2 !== 200, 'religar o aluno recusa quando o log não grava (status ' . $s2 . ')');
    igual(false, avisosContaDe($a, 'ana')['avisoNovidades'] ?? null, 'ana segue desligada');
    $a->parar();
});
