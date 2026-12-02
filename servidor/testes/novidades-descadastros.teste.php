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

// ---------- I-2 (CISO 2ª rev., 01/12): a reaplicação restaura o avisoMudanca e não traz de volta conta excluída ----

teste('EMN-R-USU [I-2]: saída depois do backup restaura o avisoMudanca (caminho conta): religar sem confirmação dá aluno-saiu-sozinho', function (): void {
    [$dir, $priv, $backup] = rusuCenario();
    igual(0, rodarCliScript('reaplicar-descadastros.php', [$priv, '--aplicar'], '')[0], 'reaplica');
    $ana = cliContasPorLogin($priv)['ana'];
    igual('conta', $ana['avisoMudanca']['caminho'] ?? null, 'avisoMudanca de ana vem do registro');
    $ator = rusuAdmin($priv);
    igual('aluno-saiu-sozinho', d26_admin_agir($priv, $ator, 'avisos-ligar', 'ana'), 'ligar sem o aluno pedir é recusado (D8)');
    apagarArvore($dir);
}, false);

teste('EMN-R-USU [I-2]: conta já desligada no backup com avisoMudanca de outro caminho: a reaplicação corrige para o último registrado', function (): void {
    [$dir, $priv] = rusuPriv(['petrus' => ['admin' => true], 'bia' => []]);
    $ator = rusuAdmin($priv);
    d26_admin_agir($priv, $ator, 'avisos-desligar', 'bia');            // painel, antes do backup
    d26_admin_agir($priv, $ator, 'avisos-ligar', 'bia', null, null, null, $lido, true); // painel, religada com o aluno
    $backup = $dir . '/backup-usuarios.json';
    copy($priv . '/usuarios.json', $backup);
    d26_novidades_preferencia($priv, 'bia', false, 'link');             // depois do backup: saiu pelo link
    copy($backup, $priv . '/usuarios.json');
    igual(0, rodarCliScript('reaplicar-descadastros.php', [$priv, '--aplicar'], '')[0], 'reaplica');
    $bia = cliContasPorLogin($priv)['bia'];
    igual(false, $bia['avisoNovidades'] ?? 'AUSENTE', 'segue desligada');
    igual('link', $bia['avisoMudanca']['caminho'] ?? null, 'o caminho do registro (link), não o do backup (painel)');
    igual('aluno-saiu-sozinho', d26_admin_agir($priv, $ator, 'avisos-ligar', 'bia'), 'a proteção D8 vale depois da reaplicação');
    apagarArvore($dir);
}, false);

teste('EMN-R-USU [I-2]: conta excluída depois da cópia não volta com o backup restaurado, e a saída diz só a contagem', function (): void {
    [$dir, $priv] = rusuCenario();
    igual('excluida', d26_contas_excluir($priv, 'ana'), 'ana é excluída depois do backup');
    igual(0, rodarCliScript('reaplicar-descadastros.php', [$priv, '--aplicar'], '')[0], 'reaplica');
    igual(false, array_key_exists('ana', cliContasPorLogin($priv)), 'ana não voltou');
    $saida = rodarCliScript('reaplicar-descadastros.php', [$priv, '--simular'], '');
    igual(0, $saida[0], 'simular sai 0');
    contem('excluidas', $saida[1], 'o simular mostra a contagem de excluídas');
    naoContem('ana', $saida[1] . $saida[2], 'sem login na saída');
    apagarArvore($dir);
}, false);

teste('EMN-R-USU [I-2]: a exclusão pelo CLI remover-conta (admin) também deixa a linha de exclusão no registro', function (): void {
    [$dir, $priv] = rusuPriv(['petrus' => ['admin' => true], 'ana' => []]);
    $uid = rusuUid($priv, 'ana');
    require_once RAIZ_REPO . '/servidor/cli/apoio/admin.php';
    igual('ok', d26_admin_cli_remover($priv, 'ana'), 'remove');
    $linhas = rusuLinhas($priv);
    igual(1, count($linhas), 'a exclusão gravou uma linha');
    $l = json_decode($linhas[0], true, 512, JSON_THROW_ON_ERROR);
    igual(d26_aviso_codigo_uid($uid), $l['codigo'] ?? null, 'código da conta removida');
    naoContem($uid, implode("\n", $linhas), 'uid cru fora do registro');
    apagarArvore($dir);
}, false);

teste('EMN-R-USU [I-2]: a reaplicação recusa, sem gravar, se tirar o último administrador ativo', function (): void {
    [$dir, $priv] = rusuPriv(['petrus' => ['admin' => true], 'ana' => []]);
    copy($priv . '/usuarios.json', $dir . '/backup-usuarios.json');
    igual('excluida', d26_contas_excluir($priv, 'petrus'), 'o único admin sai depois do backup');
    copy($dir . '/backup-usuarios.json', $priv . '/usuarios.json');
    $antes = (string) file_get_contents($priv . '/usuarios.json');
    verdadeiro(rodarCliScript('reaplicar-descadastros.php', [$priv, '--aplicar'], '')[0] !== 0, 'recusa');
    igual($antes, (string) file_get_contents($priv . '/usuarios.json'), 'nada gravado');
    apagarArvore($dir);
}, false);

// ---- N-6 (CISO 3ª rev., delta f377c57): a linha de exclusão só sai depois da gravação do usuarios.json ---------

teste('EMN-R-USU [N-6]: falha ao gravar o usuarios.json na exclusão não deixa linha de exclusão fantasma', function (): void {
    [$dir, $priv] = rusuPriv(['petrus' => ['admin' => true], 'ana' => []]);
    touch($priv . '/usuarios.json.lock');
    touch($priv . '/novidades-descadastros.jsonl');
    chmod($priv, 0500); // a gravação atômica do usuarios.json precisa criar arquivo no diretório: falha aqui
    $falhou = false;
    try {
        d26_contas_excluir($priv, 'ana');
    } catch (Throwable) {
        $falhou = true;
    }
    chmod($priv, 0700);
    verdadeiro($falhou, 'a gravação do usuarios.json falhou');
    igual(0, count(rusuLinhas($priv)), 'sem linha de exclusão fantasma');
    igual(true, array_key_exists('ana', cliContasPorLogin($priv)), 'ana segue viva');
    apagarArvore($dir);
}, false);

// ---- I-4 (CISO 3ª rev., delta f377c57): excluir a conta apaga TODAS as linhas dela e deixa só a "excluida";
// a faxina dos 7 dias apaga as "excluida" mais antigas que o prazo das cópias. Nomes começam com "EMN-R-USU [I-4]".

/** Acrescenta uma linha (fixture) ao registro. @param array<string, mixed> $linha */
function rusuAcrescentar(string $priv, array $linha): void
{
    file_put_contents($priv . '/novidades-descadastros.jsonl', json_encode($linha, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND);
}

/** Cenário: ana tem três linhas de mudança (link, pergunta, painel) e bia uma. @return array{string, string, string} [dir, priv, linha de bia] */
function rusuComAnaEBia(): array
{
    [$dir, $priv] = rusuPriv(['petrus' => ['admin' => true], 'ana' => [], 'bia' => []]);
    $ator = rusuAdmin($priv);
    d26_novidades_preferencia($priv, 'ana', false, 'link');
    d26_novidades_preferencia($priv, 'ana', true, 'pergunta');
    d26_admin_agir($priv, $ator, 'avisos-desligar', 'ana');
    d26_novidades_preferencia($priv, 'bia', false, 'link');
    $linhas = rusuLinhas($priv);
    igual(4, count($linhas), 'antes: três linhas de ana e uma de bia');
    return [$dir, $priv, $linhas[3]];
}

/** Afirma o estado depois da exclusão: a de bia intacta e, para ana, só a linha "excluida" (modo 600, fim limpo). */
function rusuAfirmaSoExcluida(string $priv, string $codigo, string $linhaBia): void
{
    $linhas = rusuLinhas($priv);
    igual(2, count($linhas), 'sobram a de bia e a de exclusão');
    igual($linhaBia, $linhas[0], 'a linha de bia sai byte a byte igual');
    $ex = json_decode($linhas[1], true, 512, JSON_THROW_ON_ERROR);
    igual(['codigo', 'em', 'evento'], array_keys($ex), 'só código, data e evento');
    igual('excluida', $ex['evento'], 'evento excluida');
    igual($codigo, $ex['codigo'], 'código da conta excluída');
    $texto = (string) file_get_contents($priv . '/novidades-descadastros.jsonl');
    igual(0600, fileperms($priv . '/novidades-descadastros.jsonl') & 0777, 'modo 600 depois da reescrita');
    igual("\n", substr($texto, -1), 'termina em quebra de linha');
    naoContem("\n\n", $texto, 'sem linha em branco');
}

teste('EMN-R-USU [I-4]: excluir pela rota de contas (d26_contas_excluir) apaga todas as linhas da conta', function (): void {
    [$dir, $priv, $linhaBia] = rusuComAnaEBia();
    $codigo = d26_aviso_codigo_uid(rusuUid($priv, 'ana'));
    igual('excluida', d26_contas_excluir($priv, 'ana'), 'exclui ana');
    rusuAfirmaSoExcluida($priv, (string) $codigo, $linhaBia);
    apagarArvore($dir);
}, false);

teste('EMN-R-USU [I-4]: excluir pelo painel do admin (d26_admin_agir excluir) apaga todas as linhas da conta', function (): void {
    [$dir, $priv, $linhaBia] = rusuComAnaEBia();
    $codigo = d26_aviso_codigo_uid(rusuUid($priv, 'ana'));
    igual('ok', d26_admin_agir($priv, rusuAdmin($priv), 'excluir', 'ana'), 'admin exclui ana');
    rusuAfirmaSoExcluida($priv, (string) $codigo, $linhaBia);
    apagarArvore($dir);
}, false);

teste('EMN-R-USU [I-4]: excluir pelo CLI (d26_admin_cli_remover) apaga todas as linhas da conta', function (): void {
    [$dir, $priv, $linhaBia] = rusuComAnaEBia();
    require_once RAIZ_REPO . '/servidor/cli/apoio/admin.php';
    $codigo = d26_aviso_codigo_uid(rusuUid($priv, 'ana'));
    igual('ok', d26_admin_cli_remover($priv, 'ana'), 'remove ana');
    rusuAfirmaSoExcluida($priv, (string) $codigo, $linhaBia);
    apagarArvore($dir);
}, false);

teste('EMN-R-USU [I-4] (N-6): falha ao gravar o usuarios.json na exclusão não apaga as linhas de mudança da conta', function (): void {
    [$dir, $priv] = rusuComAnaEBia();
    $antes = (string) file_get_contents($priv . '/novidades-descadastros.jsonl');
    chmod($priv, 0500); // a gravação atômica do usuarios.json precisa criar arquivo no diretório: falha aqui
    $falhou = false;
    try {
        d26_contas_excluir($priv, 'ana');
    } catch (Throwable) {
        $falhou = true;
    }
    chmod($priv, 0700);
    verdadeiro($falhou, 'a gravação do usuarios.json falhou');
    igual($antes, (string) file_get_contents($priv . '/novidades-descadastros.jsonl'), 'o registro fica como estava: nenhuma linha de ana sai');
    apagarArvore($dir);
}, false);

// ---- N-10 (CISO 4ª rev.): a limpeza da exclusão (registro, log do admin e presença) roda ANTES de a conta sair do
// usuarios.json. Falha na limpeza devolve erro e deixa conta, registro e presença como estavam; repetir a exclusão
// refaz tudo e não deixa resíduo. Três caminhos: rota de contas, painel do admin e CLI remover-conta.

/** Cenário N-10: ana com linhas de mudança, uma linha do log do admin com ela como alvo, e a presença dela. @return array{string, string, string} [dir, priv, código de ana] */
function n10Cenario(): array
{
    [$dir, $priv] = rusuPriv(['petrus' => ['admin' => true], 'ana' => [], 'bia' => []]);
    require_once RAIZ_REPO . '/public/api/nucleo/presenca-arquivo.php';
    d26_novidades_preferencia($priv, 'ana', false, 'link');
    d26_novidades_preferencia($priv, 'bia', false, 'link');
    d26_admin_agir($priv, rusuAdmin($priv), 'avisos-desligar', 'ana');
    if (!is_dir($priv . '/presenca')) {
        mkdir($priv . '/presenca', 0700, true);
    }
    file_put_contents(d26_presenca_arquivo($priv, 'ana'), '{}');
    return [$dir, $priv, (string) d26_aviso_codigo_uid(rusuUid($priv, 'ana'))];
}

/** Depois da falha: ana segue com a conta, o registro e a presença como estavam antes. */
function n10AfirmaIntacta(string $priv, string $antesRegistro): void
{
    verdadeiro(array_key_exists('ana', cliContasPorLogin($priv)), 'a conta ana continua no usuarios.json');
    igual($antesRegistro, (string) file_get_contents($priv . '/' . D26_DESCADASTROS_REGISTRO), 'o registro fica como estava');
    verdadeiro(is_file(d26_presenca_arquivo($priv, 'ana')), 'a presença continua (a limpeza parou antes de apagar)');
}

/** Depois da repetição: sem conta, uma só linha "excluida" para o código dela, nada de ana no log do admin, sem presença. */
function n10AfirmaLimpa(string $priv, string $codigo): void
{
    verdadeiro(!array_key_exists('ana', cliContasPorLogin($priv)), 'ana saiu do usuarios.json');
    $linhas = rusuLinhas($priv);
    igual(2, count($linhas), 'sobram a de bia e a única de exclusão de ana');
    $doCodigo = array_values(array_filter($linhas, static fn (string $l): bool => str_contains($l, $codigo)));
    igual(1, count($doCodigo), 'uma só linha com o código de ana');
    $ex = json_decode($doCodigo[0], true, 512, JSON_THROW_ON_ERROR);
    igual('excluida', $ex['evento'] ?? null, 'a linha é a de exclusão');
    $logAdmin = (string) @file_get_contents($priv . '/' . D26_AVISOS_ADMIN_REGISTRO);
    naoContem($codigo, $logAdmin, 'nenhuma linha de ana (alvo) no log do admin');
    verdadeiro(!is_file(d26_presenca_arquivo($priv, 'ana')), 'a presença de ana saiu');
}

teste('EMN-R-USU [N-10]: falha na limpeza pela rota de contas devolve erro e deixa a conta intacta; repetir a exclusão não deixa resíduo', function (): void {
    [$dir, $priv, $codigo] = n10Cenario();
    $antesRegistro = (string) file_get_contents($priv . '/' . D26_DESCADASTROS_REGISTRO);
    $log = $priv . '/' . D26_AVISOS_ADMIN_REGISTRO;
    chmod($log, 0000); // o log do admin não lê: a limpeza falha
    $falhou = false;
    try {
        d26_contas_excluir($priv, 'ana');
    } catch (Throwable) {
        $falhou = true;
    }
    chmod($log, 0600);
    verdadeiro($falhou, 'a falha da limpeza sobe como erro');
    n10AfirmaIntacta($priv, $antesRegistro);
    igual('excluida', d26_contas_excluir($priv, 'ana'), 'repetir a exclusão funciona');
    n10AfirmaLimpa($priv, $codigo);
    apagarArvore($dir);
}, false);

teste('EMN-R-USU [N-10]: falha na limpeza pelo painel do admin devolve erro e deixa a conta intacta; repetir a exclusão não deixa resíduo', function (): void {
    [$dir, $priv, $codigo] = n10Cenario();
    $antesRegistro = (string) file_get_contents($priv . '/' . D26_DESCADASTROS_REGISTRO);
    $log = $priv . '/' . D26_AVISOS_ADMIN_REGISTRO;
    chmod($log, 0000);
    $falhou = false;
    try {
        d26_admin_agir($priv, rusuAdmin($priv), 'excluir', 'ana');
    } catch (Throwable) {
        $falhou = true;
    }
    chmod($log, 0600);
    verdadeiro($falhou, 'a falha da limpeza sobe como erro');
    n10AfirmaIntacta($priv, $antesRegistro);
    igual('ok', d26_admin_agir($priv, rusuAdmin($priv), 'excluir', 'ana'), 'repetir a exclusão pelo painel funciona');
    n10AfirmaLimpa($priv, $codigo);
    apagarArvore($dir);
}, false);

teste('EMN-R-USU [N-10]: falha na limpeza pelo CLI remover-conta devolve erro e deixa a conta intacta; repetir a exclusão não deixa resíduo', function (): void {
    [$dir, $priv, $codigo] = n10Cenario();
    require_once RAIZ_REPO . '/servidor/cli/apoio/admin.php';
    $antesRegistro = (string) file_get_contents($priv . '/' . D26_DESCADASTROS_REGISTRO);
    $log = $priv . '/' . D26_AVISOS_ADMIN_REGISTRO;
    chmod($log, 0000);
    $falhou = false;
    try {
        d26_admin_cli_remover($priv, 'ana');
    } catch (Throwable) {
        $falhou = true;
    }
    chmod($log, 0600);
    verdadeiro($falhou, 'a falha da limpeza sobe como erro');
    n10AfirmaIntacta($priv, $antesRegistro);
    igual('ok', d26_admin_cli_remover($priv, 'ana'), 'repetir a remoção pelo CLI funciona');
    n10AfirmaLimpa($priv, $codigo);
    apagarArvore($dir);
}, false);

teste('EMN-R-USU [I-4]: a faxina apaga só as "excluida" mais velhas que 7 dias (7 dias exatos ficam, 8 saem), e nunca mexe em mudança de conta viva', function (): void {
    [$dir, $priv] = rusuPriv(['petrus' => ['admin' => true]]);
    $agora = 1_800_000_000;
    $dia = 86400;
    rusuAcrescentar($priv, ['codigo' => str_repeat('a', 64), 'em' => gmdate('c', $agora - 8 * $dia), 'evento' => 'excluida']);
    rusuAcrescentar($priv, ['codigo' => str_repeat('b', 64), 'em' => gmdate('c', $agora - 7 * $dia), 'evento' => 'excluida']);
    rusuAcrescentar($priv, ['codigo' => str_repeat('d', 64), 'em' => gmdate('c', $agora - 6 * $dia), 'evento' => 'excluida']);
    rusuAcrescentar($priv, ['codigo' => str_repeat('c', 64), 'em' => gmdate('c', $agora - 400 * $dia), 'caminho' => 'link', 'avisoNovidades' => false]);
    d26_novidades_faxina_login($priv, $agora);
    $texto = (string) file_get_contents($priv . '/novidades-descadastros.jsonl');
    naoContem(str_repeat('a', 64), $texto, 'a excluida de 8 dias saiu');
    contem(str_repeat('b', 64), $texto, 'a excluida de 7 dias exatos fica (mesma fronteira da poda)');
    contem(str_repeat('d', 64), $texto, 'a excluida de 6 dias fica');
    contem(str_repeat('c', 64), $texto, 'a mudança de conta viva de 400 dias fica');
    apagarArvore($dir);
}, false);

teste('EMN-R-USU [I-4]: a faxina roda sem a pasta envios-novidades (a exclusão antiga existe antes de qualquer envio)', function (): void {
    [$dir, $priv] = rusuPriv(['petrus' => ['admin' => true]]);
    igual(false, is_dir($priv . '/envios-novidades'), 'sem pasta de envios');
    rusuAcrescentar($priv, ['codigo' => str_repeat('a', 64), 'em' => gmdate('c', 1_800_000_000 - 8 * 86400), 'evento' => 'excluida']);
    d26_novidades_faxina_login($priv, 1_800_000_000);
    igual('', (string) file_get_contents($priv . '/novidades-descadastros.jsonl'), 'a excluida velha saiu e o arquivo ficou vazio');
    apagarArvore($dir);
}, false);

teste('EMN-R-USU [I-4]: registro esvaziado pela faxina é aceito pela reaplicação (sai 0, sem gravar)', function (): void {
    [$dir, $priv] = rusuPriv(['petrus' => ['admin' => true], 'ana' => []]);
    rusuAcrescentar($priv, ['codigo' => str_repeat('a', 64), 'em' => gmdate('c', 1_800_000_000 - 8 * 86400), 'evento' => 'excluida']);
    d26_novidades_faxina_login($priv, 1_800_000_000);
    $antes = (string) file_get_contents($priv . '/usuarios.json');
    igual(0, rodarCliScript('reaplicar-descadastros.php', [$priv, '--aplicar'], '')[0], 'reaplica: nada a fazer');
    igual($antes, (string) file_get_contents($priv . '/usuarios.json'), 'nada gravado');
    apagarArvore($dir);
}, false);

teste('EMN-R-USU [I-4]: linha que não lê como registro fica byte a byte, na exclusão e na faxina, e a reaplicação continua recusando', function (): void {
    [$dir, $priv, $linhaBia] = rusuComAnaEBia();
    file_put_contents($priv . '/novidades-descadastros.jsonl', "{nao-json\n", FILE_APPEND);
    igual('excluida', d26_contas_excluir($priv, 'ana'), 'exclui ana');
    $texto = (string) file_get_contents($priv . '/novidades-descadastros.jsonl');
    igual(3, count(rusuLinhas($priv)), 'bia, a malformada e a exclusão');
    verdadeiro(str_contains($texto, "{nao-json\n"), 'a malformada fica como estava');
    verdadeiro(rodarCliScript('reaplicar-descadastros.php', [$priv, '--aplicar'], '')[0] !== 0, 'a reaplicação continua recusando');
    apagarArvore($dir);
}, false);

teste('EMN-R-USU [I-4]: com a trava do usuarios.json ocupada, a faxina não mexe no registro (espera a trava certa)', function (): void {
    [$dir, $priv] = rusuPriv(['petrus' => ['admin' => true]]);
    rusuAcrescentar($priv, ['codigo' => str_repeat('a', 64), 'em' => gmdate('c', 1_800_000_000 - 8 * 86400), 'evento' => 'excluida']);
    $antes = (string) file_get_contents($priv . '/novidades-descadastros.jsonl');
    $h = d26_travar(d26_contas_arquivo($priv));
    try {
        d26_novidades_faxina_login($priv, 1_800_000_000); // a trava ocupada vira erro, que o login registra e engole
    } finally {
        d26_destravar($h);
    }
    igual($antes, (string) file_get_contents($priv . '/novidades-descadastros.jsonl'), 'nada mudou com a trava ocupada');
    apagarArvore($dir);
}, false);

teste('EMN-R-USU [I-4]: depois da exclusão e da faxina de 8 dias, a reaplicação não traz a conta de volta e sai 0', function (): void {
    [$dir, $priv] = rusuPriv(['petrus' => ['admin' => true], 'ana' => [], 'eva' => []]);
    copy($priv . '/usuarios.json', $dir . '/backup-usuarios.json');
    d26_novidades_preferencia($priv, 'ana', false, 'conta');
    d26_novidades_preferencia($priv, 'eva', false, 'link');
    igual('excluida', d26_contas_excluir($priv, 'ana'), 'ana sai depois do backup');
    copy($dir . '/backup-usuarios.json', $priv . '/usuarios.json');
    igual(0, rodarCliScript('reaplicar-descadastros.php', [$priv, '--aplicar'], '')[0], 'reaplica');
    $contas = cliContasPorLogin($priv);
    igual(false, array_key_exists('ana', $contas), 'ana não volta');
    igual(false, $contas['eva']['avisoNovidades'] ?? 'AUSENTE', 'eva, que saiu depois do backup, segue fora');
    d26_novidades_faxina_login($priv, time() + 8 * 86400);
    naoContem('excluida', (string) file_get_contents($priv . '/novidades-descadastros.jsonl'), 'a linha de exclusão de ana saiu na faxina');
    igual(0, rodarCliScript('reaplicar-descadastros.php', [$priv, '--simular'], '')[0], 'simular sai 0 depois da faxina');
    igual(0, rodarCliScript('reaplicar-descadastros.php', [$priv, '--aplicar'], '')[0], 'aplicar sai 0 depois da faxina');
    igual(false, cliContasPorLogin($priv)['eva']['avisoNovidades'] ?? 'AUSENTE', 'eva continua fora');
    apagarArvore($dir);
}, false);
