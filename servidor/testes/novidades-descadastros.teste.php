<?php
declare(strict_types=1);

// EMN-R-USU: registro só de acréscimo das mudanças do aviso de novidades (PRIV/novidades-descadastros.jsonl)
// e o CLI que reaplica os descadastros no usuarios.json restaurado. Nomes começam com "EMN-R-USU".

require_once __DIR__ . '/apoio/nucleo.php';
require_once RAIZ_REPO . '/public/api/nucleo/novidades.php';
require_once __DIR__ . '/cli-apoio.php';

/** Privado com as contas dadas e o registro lido como linhas decodificadas. @return array{string, string} [dir, priv] */
function rusuPriv(array $contas): array
{
    $normalizadas = [];
    foreach ($contas as $login => $c) {
        $normalizadas[$login] = $c + ['admin' => false];
    }
    return cliPrivComContas($normalizadas);
}

/** Ator admin pelo login (a ordem de d26_contas_listar não é a de criação). @return array<string, mixed> */
function rusuAdmin(string $priv): array
{
    foreach (d26_contas_listar($priv) as $c) {
        if ($c['usuario'] === 'petrus') {
            return $c;
        }
    }
    throw new RuntimeException('admin de teste ausente');
}

/** @return list<string> linhas do registro (vazio se não existe) */
function rusuLinhas(string $priv): array
{
    $arq = $priv . '/novidades-descadastros.jsonl';
    if (!is_file($arq)) {
        return [];
    }
    return array_values(array_filter(explode("\n", (string) file_get_contents($arq)), static fn (string $l): bool => $l !== ''));
}

/** Uid de uma conta do usuarios.json pelo login. */
function rusuUid(string $priv, string $login): string
{
    return (string) cliContasPorLogin($priv)[$login]['uid'];
}

teste('EMN-R-USU registro: o código é sha256 de 64 hex, estável, e nunca é o uid cru', function (): void {
    $uid = bin2hex(random_bytes(16));
    $codigo = d26_aviso_codigo_uid($uid);
    igual(1, preg_match('/^[0-9a-f]{64}$/D', (string) $codigo), 'formato 64 hex');
    igual($codigo, d26_aviso_codigo_uid($uid), 'estável');
    naoContem($uid, (string) $codigo, 'não contém o uid');
    igual(null, d26_aviso_codigo_uid('nao-e-uid'), 'uid malformado não gera código');
});

teste('EMN-R-USU registro: a preferência pelo link grava uma linha com código, data ISO, caminho e estado, sem uid nem e-mail', function (): void {
    [$dir, $priv] = rusuPriv(['ana' => []]);
    $uid = rusuUid($priv, 'ana');
    igual('ok', d26_novidades_preferencia($priv, 'ana', false, 'link'));
    $linhas = rusuLinhas($priv);
    igual(1, count($linhas), 'uma linha');
    $l = json_decode($linhas[0], true, 512, JSON_THROW_ON_ERROR);
    igual(['avisoNovidades', 'caminho', 'codigo', 'em'], (function (array $k): array { sort($k); return $k; })(array_keys($l)), 'campos exatos');
    igual(d26_aviso_codigo_uid($uid), $l['codigo'], 'código do uid');
    igual('link', $l['caminho']);
    igual(false, $l['avisoNovidades']);
    verdadeiro(preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', (string) $l['em']) === 1, 'data ISO');
    naoContem($uid, implode("\n", $linhas), 'uid cru fora do registro');
    naoContem('@', implode("\n", $linhas), 'sem e-mail');
    igual(0600, fileperms($priv . '/novidades-descadastros.jsonl') & 0777, 'modo 600');
    apagarArvore($dir);
}, false);

teste('EMN-R-USU registro: o registro cresce só de acréscimo; as mudanças do painel e da chave também entram', function (): void {
    [$dir, $priv] = rusuPriv(['petrus' => ['admin' => true], 'ana' => ['admin' => false]]);
    $antes = cliContasPorLogin($priv);
    $ator = rusuAdmin($priv);
    igual('ok', d26_admin_agir($priv, $ator, 'avisos-desligar', 'ana'), 'admin desliga ana');
    igual('ok', d26_novidades_preferencia($priv, 'ana', true, 'pergunta'), 'religa pela pergunta');
    $linhas = rusuLinhas($priv);
    igual(2, count($linhas), 'duas linhas, nenhuma reescrita');
    $p = json_decode($linhas[0], true, 512, JSON_THROW_ON_ERROR);
    $q = json_decode($linhas[1], true, 512, JSON_THROW_ON_ERROR);
    igual('painel', $p['caminho'], 'o painel grava o caminho painel');
    igual(false, $p['avisoNovidades']);
    igual('pergunta', $q['caminho']);
    igual(true, $q['avisoNovidades']);
    igual(d26_aviso_codigo_uid((string) $antes['ana']['uid']), $p['codigo']);
    apagarArvore($dir);
}, false);

teste('EMN-R-USU registro: desligar conta já desligada não grava linha nova', function (): void {
    [$dir, $priv] = rusuPriv(['petrus' => ['admin' => true], 'ana' => ['admin' => false]]);
    $ator = rusuAdmin($priv);
    d26_admin_agir($priv, $ator, 'avisos-desligar', 'ana');
    d26_admin_agir($priv, $ator, 'avisos-desligar', 'ana');
    igual(1, count(rusuLinhas($priv)), 'a segunda não regrava');
    apagarArvore($dir);
}, false);

teste('EMN-R-USU registro: se o registro não puder ser gravado, a mudança não acontece (falha fechada, nada gravado)', function (): void {
    [$dir, $priv] = rusuPriv(['ana' => []]);
    $antes = (string) file_get_contents($priv . '/usuarios.json');
    mkdir($priv . '/novidades-descadastros.jsonl');
    $erro = null;
    try {
        d26_novidades_preferencia($priv, 'ana', false, 'link');
    } catch (D26Indisponivel $e) {
        $erro = $e::class;
    }
    igual(D26Indisponivel::class, $erro, 'lança D26Indisponivel');
    igual($antes, (string) file_get_contents($priv . '/usuarios.json'), 'usuarios.json intacto');
    apagarArvore($dir);
}, false);

teste('EMN-R-USU endpoint: o aluno que desliga em /api/avisos.php deixa uma linha no registro, com o caminho conta', function (): void {
    $a = Ambiente::novo();
    $a->semearUsuario('ana', 'SenhaAna12345', false, false);
    $c = $a->entrar('ana', 'SenhaAna12345');
    igual(200, $c->post('/api/avisos.php', ['ligado' => false])->status);
    $linhas = array_values(array_filter(explode("\n", (string) @file_get_contents($a->priv . '/novidades-descadastros.jsonl'))));
    igual(1, count($linhas), 'uma linha');
    $l = json_decode($linhas[0], true, 512, JSON_THROW_ON_ERROR);
    igual('conta', $l['caminho']);
    $uid = (string) cliContasPorLogin($a->priv)['ana']['uid'];
    igual(d26_aviso_codigo_uid($uid), $l['codigo']);
    naoContem($uid, implode("\n", $linhas), 'uid cru fora do registro');
});

// ---------- CLI ----------

/** Cenário de restauração: backup do usuarios.json, depois mudanças, depois o backup volta. @return array{string, string, string} [dir, priv, backup] */
function rusuCenario(): array
{
    [$dir, $priv] = rusuPriv(['petrus' => ['admin' => true], 'bia' => [], 'ana' => [], 'dave' => []]);
    $ator = rusuAdmin($priv);
    // antes do backup: bia sai pelo link (fica com avisoMudanca), dave sai e depois volta pelo admin (a ligação é a última linha)
    d26_novidades_preferencia($priv, 'bia', false, 'link');
    d26_admin_agir($priv, $ator, 'avisos-desligar', 'dave');
    $backup = $dir . '/backup-usuarios.json';
    copy($priv . '/usuarios.json', $backup);
    // depois do backup: ana sai; dave volta (última linha = ligado)
    d26_novidades_preferencia($priv, 'ana', false, 'conta');
    d26_admin_agir($priv, $ator, 'avisos-ligar', 'dave');
    // o backup restaurado: ana ligada, bia desligada, dave desligada
    copy($backup, $priv . '/usuarios.json');
    return [$dir, $priv, $backup];
}

teste('EMN-R-USU cli: --simular (padrão) não grava nada e não imprime login nem uid', function (): void {
    [$dir, $priv] = rusuCenario();
    $antes = (string) file_get_contents($priv . '/usuarios.json');
    [$rc, $out, $err] = rodarCliScript('reaplicar-descadastros.php', [$priv], '');
    igual(0, $rc, "saída: $out $err");
    igual($antes, (string) file_get_contents($priv . '/usuarios.json'), 'arquivo byte a byte igual');
    contem('simular', $out, 'diz que simulou');
    naoContem('ana', $out . $err, 'sem login');
    naoContem((string) cliContasPorLogin($priv)['ana']['uid'], $out . $err, 'sem uid');
    apagarArvore($dir);
}, false);

teste('EMN-R-USU cli: --aplicar desliga quem saiu depois do backup, mantém avisoMudanca e é idempotente', function (): void {
    [$dir, $priv] = rusuCenario();
    $mudancaBia = cliContasPorLogin($priv)['bia']['avisoMudanca'] ?? null;
    [$rc, $out, $err] = rodarCliScript('reaplicar-descadastros.php', [$priv, '--aplicar'], '');
    igual(0, $rc, "saída: $out $err");
    $depois = cliContasPorLogin($priv);
    igual(false, $depois['ana']['avisoNovidades'] ?? null, 'ana volta a sair');
    igual(false, $depois['bia']['avisoNovidades'] ?? null, 'bia continua fora');
    igual($mudancaBia, $depois['bia']['avisoMudanca'] ?? null, 'avisoMudanca de bia intacto');
    $aposPrimeiro = (string) file_get_contents($priv . '/usuarios.json');
    igual(0, rodarCliScript('reaplicar-descadastros.php', [$priv, '--aplicar'], '')[0], 'segunda rodada');
    igual($aposPrimeiro, (string) file_get_contents($priv . '/usuarios.json'), 'segunda rodada não regrava');
    apagarArvore($dir);
}, false);

teste('EMN-R-USU cli: nunca liga; quem voltou depois do backup (última linha ligado) fica como o backup deixou, desligado', function (): void {
    [$dir, $priv] = rusuCenario();
    igual(0, rodarCliScript('reaplicar-descadastros.php', [$priv, '--aplicar'], '')[0]);
    igual(false, cliContasPorLogin($priv)['dave']['avisoNovidades'] ?? 'AUSENTE', 'dave: o CLI não religou');
    apagarArvore($dir);
}, false);

teste('EMN-R-USU cli: registro com linha malformada aborta sem gravar, e a mensagem não ecoa o conteúdo', function (): void {
    [$dir, $priv] = rusuCenario();
    file_put_contents($priv . '/novidades-descadastros.jsonl', "{nao-json\n", FILE_APPEND);
    $numero = count(rusuLinhas($priv));
    $antes = (string) file_get_contents($priv . '/usuarios.json');
    [$rc, $out, $err] = rodarCliScript('reaplicar-descadastros.php', [$priv, '--aplicar'], '');
    verdadeiro($rc !== 0, 'sai com erro');
    igual($antes, (string) file_get_contents($priv . '/usuarios.json'), 'nada gravado');
    contem("linha $numero", $err, 'aponta o número da linha');
    naoContem('nao-json', $out . $err, 'não ecoa o conteúdo');
    apagarArvore($dir);
}, false);

teste('EMN-R-USU cli: modos conflitantes ou desconhecidos recusam; sem registro, sai 0 sem gravar', function (): void {
    [$dir, $priv] = rusuCenario();
    verdadeiro(rodarCliScript('reaplicar-descadastros.php', [$priv, '--aplicar', '--simular'], '')[0] !== 0, 'dois modos');
    verdadeiro(rodarCliScript('reaplicar-descadastros.php', [$priv, '--apagar'], '')[0] !== 0, 'modo desconhecido');
    apagarArvore($dir);
    [$dir2, $priv2] = rusuPriv(['ana' => []]);
    $antes = (string) file_get_contents($priv2 . '/usuarios.json');
    igual(0, rodarCliScript('reaplicar-descadastros.php', [$priv2, '--aplicar'], '')[0], 'sem registro, nada a fazer');
    igual($antes, (string) file_get_contents($priv2 . '/usuarios.json'), 'nada gravado');
    apagarArvore($dir2);
}, false);
