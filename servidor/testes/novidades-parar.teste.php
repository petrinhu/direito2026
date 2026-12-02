<?php
declare(strict_types=1);

require_once __DIR__ . '/apoio/nucleo.php';
require_once RAIZ_REPO . '/public/api/nucleo/novidades.php';

/**
 * Porta pública de descadastro do aviso de novidades (EMN-F2). Nome de teste começa com "novidades-parar:"
 * (filtro do rodar.php). Sem login, sem sessão e sem cookie: o token derivado (EMN-F1) é a autorização.
 * GET mostra a tela com o botão e não muda nada; POST, e o one-click do RFC 8058, só DESLIGAM a preferência.
 */

const NP_NAVEGACAO = ['Sec-Fetch-Mode' => 'navigate'];
const NP_ONE_CLICK = ['Content-Type' => 'application/x-www-form-urlencoded', 'Origin' => null, 'Sec-Fetch-Mode' => 'navigate'];
const NP_ALVO = '/api/novidades-parar.php';

/** Conta crua do usuarios.json pelo login (sem validação, para ler o campo como está gravado). @return array<string, mixed> */
function npConta(Ambiente $a, string $login): array
{
    foreach ($a->lerUsuarios()['usuarios'] as $c) {
        if ($c['usuario'] === $login) {
            return $c;
        }
    }
    throw new RuntimeException("conta $login ausente no teste");
}

/** Avisos ligados, com a regra da F1: campo ausente vale ligado. */
function npLigado(Ambiente $a, string $login): bool
{
    return (npConta($a, $login)['avisoNovidades'] ?? true) === true;
}

/** Ambiente com duas contas: ana (ligada, gravada explicitamente) e bia. @return array{0: Ambiente, 1: array<string,mixed>, 2: array<string,mixed>} */
function npDuasContas(): array
{
    $a = Ambiente::novo();
    $a->semearUsuario('ana', 'SenhaAnaTeste1', false, false);
    $a->semearUsuario('bia', 'SenhaBiaTeste1', false, false);
    d26_novidades_chave_criar($a->priv);
    d26_novidades_preferencia($a->priv, 'ana', true, 'conta');
    $ana = npConta($a, 'ana');
    $bia = npConta($a, 'bia');
    return [$a, $ana, $bia];
}

/** Caminho com uid e token na query, como o link do e-mail e o one-click carregam. */
function npLink(string $uid, string $token): string
{
    return NP_ALVO . '?' . http_build_query(['uid' => $uid, 'token' => $token]);
}

teste('novidades-parar: F2.1 GET com token válido mostra o botão e não desliga nada', function (): void {
    [$a, $ana] = npDuasContas();
    $token = d26_novidades_token($a->priv, $ana);
    $r = $a->cliente()->get(npLink($ana['uid'], (string) $token), NP_NAVEGACAO);
    igual(200, $r->status, 'GET da tela');
    contem('<form method="post"', $r->corpo, 'formulário de POST');
    contem('<button', $r->corpo, 'botão de descadastro');
    naoContem('<script', $r->corpo, 'tela sem script');
    verdadeiro(npLigado($a, 'ana'), 'GET não desliga a preferência');
    $a->parar();
}, false);

teste('novidades-parar: F2.2 POST com token válido desliga a preferência', function (): void {
    [$a, $ana] = npDuasContas();
    $token = (string) d26_novidades_token($a->priv, $ana);
    $r = $a->cliente()->post(npLink($ana['uid'], $token), '', NP_NAVEGACAO);
    igual(200, $r->status, 'POST válido');
    verdadeiro(!npLigado($a, 'ana'), 'POST válido desliga');
    verdadeiro(npLigado($a, 'bia'), 'outra conta não muda');
    $a->parar();
}, false);

teste('novidades-parar: F2.3 POST repetido continua 200 e desligado', function (): void {
    [$a, $ana] = npDuasContas();
    $token = (string) d26_novidades_token($a->priv, $ana);
    $c = $a->cliente();
    $primeira = $c->post(npLink($ana['uid'], $token), '', NP_NAVEGACAO);
    $segunda = $c->post(npLink($ana['uid'], $token), '', NP_NAVEGACAO);
    igual(200, $segunda->status, 'segundo POST');
    igual($primeira->corpo, $segunda->corpo, 'mesma tela nas duas vezes');
    verdadeiro(!npLigado($a, 'ana'), 'continua desligado');
    $a->parar();
}, false);

teste('novidades-parar: F2.4 token errado, uid inexistente e token de outra conta dão resposta idêntica', function (): void {
    [$a, $ana, $bia] = npDuasContas();
    $tokenAna = (string) d26_novidades_token($a->priv, $ana);
    $tokenBia = (string) d26_novidades_token($a->priv, $bia);
    $adulterado = substr($tokenAna, 0, -1) . ($tokenAna[-1] === '0' ? '1' : '0');
    $uidFantasma = str_repeat('a', 32);
    $tokenFantasma = $uidFantasma . '.' . str_repeat('b', 64);
    $c = $a->cliente();
    $errado = $c->post(npLink($ana['uid'], $adulterado), '', NP_NAVEGACAO);
    $inexistente = $c->post(npLink($uidFantasma, $tokenFantasma), '', NP_NAVEGACAO);
    $outraConta = $c->post(npLink($ana['uid'], $tokenBia), '', NP_NAVEGACAO);
    igual(400, $errado->status, 'token errado');
    igual($errado->status, $inexistente->status, 'uid inexistente: mesmo status');
    igual($errado->status, $outraConta->status, 'token de outra conta: mesmo status');
    igual($errado->corpo, $inexistente->corpo, 'uid inexistente: mesmo corpo');
    igual($errado->corpo, $outraConta->corpo, 'token de outra conta: mesmo corpo');
    verdadeiro(npLigado($a, 'ana'), 'nenhuma das falhas desliga a conta de ana');
    $a->parar();
}, false);

teste('novidades-parar: F2.5 nenhuma resposta emite Set-Cookie (GET, POST válido, falha e one-click)', function (): void {
    [$a, $ana] = npDuasContas();
    $token = (string) d26_novidades_token($a->priv, $ana);
    $respostas = [
        $a->cliente()->get(npLink($ana['uid'], $token), NP_NAVEGACAO),
        $a->cliente()->post(npLink($ana['uid'], $token), '', NP_NAVEGACAO),
        $a->cliente()->post(npLink($ana['uid'], 'x'), '', NP_NAVEGACAO),
        $a->cliente()->post(npLink($ana['uid'], $token), 'List-Unsubscribe=One-Click', NP_ONE_CLICK),
    ];
    foreach ($respostas as $i => $r) {
        igual(null, $r->cabecalho('set-cookie'), "resposta $i sem Set-Cookie");
    }
    $a->parar();
}, false);

teste('novidades-parar: F2.6 one-click do RFC 8058 (sem Origin, sem cookie) desliga', function (): void {
    [$a, $ana] = npDuasContas();
    $token = (string) d26_novidades_token($a->priv, $ana);
    $r = $a->cliente()->post(npLink($ana['uid'], $token), 'List-Unsubscribe=One-Click', NP_ONE_CLICK);
    igual(200, $r->status, 'one-click aceito');
    verdadeiro(!npLigado($a, 'ana'), 'one-click desliga');
    $a->parar();
}, false);

teste('novidades-parar: F2.7 POST nunca liga: conta desligada continua desligada com ligar=1 ou avisoNovidades=true', function (): void {
    [$a, $ana] = npDuasContas();
    d26_novidades_preferencia($a->priv, 'ana', false, 'link');
    $token = (string) d26_novidades_token($a->priv, $ana);
    $c = $a->cliente();
    $c->post(npLink($ana['uid'], $token), ['ligar' => 1, 'avisoNovidades' => true], NP_NAVEGACAO);
    $c->post(npLink($ana['uid'], $token), 'List-Unsubscribe=One-Click&avisoNovidades=1', NP_ONE_CLICK);
    $c->post(npLink($ana['uid'], $token), '', NP_NAVEGACAO);
    verdadeiro(!npLigado($a, 'ana'), 'nenhum POST liga a preferência');
    $a->parar();
}, false);

teste('novidades-parar: F2.8 limite por IP estoura: o 31º POST da mesma origem sai com 429', function (): void {
    [$a, $ana] = npDuasContas();
    $c = $a->cliente();
    $ultimo = null;
    for ($i = 1; $i <= 31; $i++) {
        $ultimo = $c->post(npLink($ana['uid'], 'x' . $i), '', NP_NAVEGACAO);
        if ($i < 31) {
            verdadeiro($ultimo->status !== 429, "POST $i ainda dentro do limite");
        }
    }
    igual(429, $ultimo->status, 'o 31º POST estoura o limite');
    verdadeiro(npLigado($a, 'ana'), 'o limite não muda a preferência');
    $a->parar();
}, false);

/** Sha256 de cada arquivo do privado, pelo caminho relativo (instantâneo para provar que o pedido não grava). @return array<string, string> */
function npInstantaneo(string $priv): array
{
    $hashes = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($priv, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile()) {
            $hashes[substr($f->getPathname(), strlen($priv))] = hash_file('sha256', $f->getPathname());
        }
    }
    ksort($hashes);
    return $hashes;
}

teste('novidades-parar: F2.9 GET não grava nada e nenhuma resposta cria sessão no privado', function (): void {
    [$a, $ana] = npDuasContas();
    $token = (string) d26_novidades_token($a->priv, $ana);
    $antes = npInstantaneo($a->priv);
    $a->cliente()->get(npLink($ana['uid'], $token), NP_NAVEGACAO);
    igual($antes, npInstantaneo($a->priv), 'GET não altera nenhum arquivo do privado');
    $a->cliente()->post(npLink($ana['uid'], $token), '', NP_NAVEGACAO);
    $depois = npInstantaneo($a->priv);
    $novos = array_diff_key($depois, $antes);
    foreach (array_keys($novos) as $caminho) {
        naoContem('/sessoes', $caminho, 'POST não cria arquivo de sessão');
    }
    $a->parar();
}, false);

teste('novidades-parar: F2.10 descadastro válido nunca leva 429: 31 POST válidos do mesmo IP dão todos 200', function (): void {
    [$a, $ana] = npDuasContas();
    $token = (string) d26_novidades_token($a->priv, $ana);
    $c = $a->cliente();
    for ($i = 1; $i <= 31; $i++) {
        $r = $c->post(npLink($ana['uid'], $token), '', NP_NAVEGACAO);
        igual(200, $r->status, "POST válido $i do mesmo IP");
    }
    verdadeiro(!npLigado($a, 'ana'), 'continua desligado');
    $a->parar();
}, false);

teste('novidades-parar: F2.11 chave ausente: POST com token bem formado dá 503, não cria a chave e registra em erros.log sem uid nem token (I1)', function (): void {
    $a = Ambiente::novo();
    $a->semearUsuario('ana', 'SenhaAnaTeste1', false, false);
    d26_novidades_preferencia($a->priv, 'ana', true, 'conta');
    $ana = npConta($a, 'ana');
    $token = $ana['uid'] . '.' . str_repeat('c', 64);
    $r = $a->cliente()->post(npLink($ana['uid'], $token), '', NP_NAVEGACAO);
    igual(503, $r->status, 'chave ausente responde 503');
    verdadeiro(!is_file($a->priv . '/novidades.chave'), 'o endpoint público não cria a chave');
    verdadeiro(npLigado($a, 'ana'), 'nada muda na conta');
    $log = (string) @file_get_contents($a->priv . '/erros.log');
    contem('novidades-parar', $log, 'o registro vai ao erros.log');
    naoContem($ana['uid'], $log, 'o log não leva o uid');
    naoContem($token, $log, 'o log não leva o token');
    $a->parar();
}, false);

teste('novidades-parar: F2.12 POST válido com a conta já desligada não regrava o usuarios.json (M5)', function (): void {
    [$a, $ana] = npDuasContas();
    $token = (string) d26_novidades_token($a->priv, $ana);
    $c = $a->cliente();
    igual(200, $c->post(npLink($ana['uid'], $token), '', NP_NAVEGACAO)->status, 'primeiro POST desliga');
    $arquivo = $a->priv . '/usuarios.json';
    touch($arquivo, 1000000000);
    clearstatcache();
    igual(200, $c->post(npLink($ana['uid'], $token), '', NP_NAVEGACAO)->status, 'segundo POST');
    clearstatcache();
    igual(1000000000, filemtime($arquivo), 'o segundo POST não regravou o usuarios.json');
    $a->parar();
}, false);
