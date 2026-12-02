<?php
declare(strict_types=1);

require_once __DIR__ . '/cli-apoio.php';

/**
 * Privado com uma admin (petrus) e uma aluna (ana), ambas com e-mail de teste não suprimido e
 * login recente, a chave geral ligada e a chave do token criada. O envio da CLI sai para ana.
 *
 * @return array{string, string, string} [dir, priv, versao]
 */
function smtpLocalPrivadoComEnvio(): array
{
    [$dir, $priv] = cliPrivComContas(['petrus' => ['admin' => true], 'ana' => ['admin' => false]]);
    $arquivo = $priv . '/usuarios.json';
    $dados = json_decode((string) file_get_contents($arquivo), true, 512, JSON_THROW_ON_ERROR);
    foreach ($dados['usuarios'] as $i => $c) {
        $dados['usuarios'][$i]['email'] = $c['usuario'] . '@teste.drpetrus.top';
        $dados['usuarios'][$i]['ultimoLogin'] = gmdate('c');
    }
    file_put_contents($arquivo, json_encode($dados, JSON_THROW_ON_ERROR));
    file_put_contents($priv . '/' . D26_SMTP_LOGIN_ARQUIVO, 'caixa-dona@example.com');
    file_put_contents($priv . '/' . D26_SMTP_SENHA_ARQUIVO, 'senha-smtp-sintetica-do-teste');
    // I-1: o --smtp-local só roda com D26_E2E=1 e com o marcador de privado sintético (nunca no servidor)
    file_put_contents($priv . '/' . D26_E2E_MARCADOR, "sintetico\n");
    putenv('D26_E2E=1');
    chmod($priv . '/' . D26_SMTP_LOGIN_ARQUIVO, 0600);
    chmod($priv . '/' . D26_SMTP_SENHA_ARQUIVO, 0600);
    d26_novidades_chave_criar($priv);
    d26_novidades_geral_gravar($priv, true);
    $versao = $dir . '/versao.json';
    file_put_contents($versao, json_encode([
        'versao' => '9.9.9',
        'historico' => [['versao' => '9.9.9', 'novidades' => ['Teste sintético.']]],
    ], JSON_THROW_ON_ERROR));
    return [$dir, $priv, $versao];
}

/** SMTP falso com roteiro feliz: devolve [processo, pipes, porta, arquivo da conversa]. */
function smtpLocalFalso(string $dir): array
{
    $roteiro = $dir . '/roteiro.json';
    $conversa = $dir . '/conversa.bin';
    // Uma conexão por destinatário: dois destinatários, duas conversas, e o falso sai sozinho ao fim delas.
    file_put_contents($roteiro, '{"conversas": 2}');
    $pipes = [];
    $proc = proc_open(
        [PHP_BINARY, RAIZ_REPO . '/servidor/testes/apoio/smtpFalso.php', $roteiro, $conversa],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $dir . '/falso.err', 'w']],
        $pipes
    );
    $porta = (int) trim((string) fgets($pipes[1]));
    return [$proc, $pipes, $porta, $conversa];
}

/** Hash do --simular, lido da saída real da CLI (não calculado aqui). */
function smtpLocalHash(string $priv, string $versao): string
{
    [, $out] = rodarCliScript('avisar-novidades.php', [$priv, '--versao=' . $versao, '--simular'], '');
    preg_match('/hash[^0-9a-f]*([0-9a-f]{64})/i', $out, $m);
    return $m[1] ?? '';
}

teste('cli avisar-novidades --smtp-local: recusa host que não é loopback e não envia nada', function (): void {
    [$dir, $priv, $versao] = smtpLocalPrivadoComEnvio();
    $hash = smtpLocalHash($priv, $versao);
    verdadeiro($hash !== '', 'hash do simular lido');
    foreach (['--smtp-local=tcp://smtp.hostinger.com:465', '--smtp-local=465abc', '--smtp-local=tcp://10.0.0.1:25'] as $flag) {
        [$rc, , $err] = rodarCliScript('avisar-novidades.php', [$priv, '--versao=' . $versao, '--enviar', '--confirmar=' . $hash, $flag], '');
        verdadeiro($rc !== 0, "$flag recusado");
        contem('smtp-local', $err, "$flag: a mensagem diz o motivo");
    }
    verdadeiro(!file_exists($dir . '/conversa.bin'), 'nenhuma conexão');
    apagarArvore($dir);
}, false, true);

teste('cli avisar-novidades --smtp-local=<porta>: a entrega vai para o SMTP falso em loopback, sem TLS', function (): void {
    [$dir, $priv, $versao] = smtpLocalPrivadoComEnvio();
    $hash = smtpLocalHash($priv, $versao);
    [$proc, $pipes, $porta, $conversa] = smtpLocalFalso($dir);
    verdadeiro($porta > 0, 'smtp falso informou a porta');
    [$rc, $out, $err] = rodarCliScript('avisar-novidades.php', [$priv, '--versao=' . $versao, '--enviar', '--confirmar=' . $hash, '--smtp-local=' . $porta], '');
    fclose($pipes[1]);
    proc_close($proc);
    igual(0, $rc, "saída: $out $err");
    $bruto = '';
    foreach (glob($conversa . '.*') ?: [] as $arq) {
        $bruto .= (string) file_get_contents($arq);
    }
    verdadeiro($bruto !== '', 'o SMTP falso recebeu as conversas');
    contem('RCPT TO:<ana@teste.drpetrus.top>', $bruto, 'a aluna de teste é destinatária');
    contem('RCPT TO:<petrus@teste.drpetrus.top>', $bruto, 'o admin de teste é destinatário');
    naoContem('ana@teste.drpetrus.top', $out . $err, 'endereço não impresso');
    apagarArvore($dir);
}, false, true);

// ---- I-1 (CISO 2ª rev., 01/12): --smtp-local nunca lê a senha real nem grava estado real ----------------------

teste('cli avisar-novidades [I-1]: --smtp-local sem D26_E2E=1 recusa antes de ler a senha e de conectar', function (): void {
    [$dir, $priv, $versao] = smtpLocalPrivadoComEnvio();
    $hash = smtpLocalHash($priv, $versao);
    putenv('D26_E2E');
    [$proc, $pipes, $porta, $conversa] = smtpLocalFalso($dir);
    [$rc, $out, $err] = rodarCliScript('avisar-novidades.php', [$priv, '--versao=' . $versao, '--enviar', '--confirmar=' . $hash, '--smtp-local=' . $porta], '');
    fclose($pipes[1]);
    proc_terminate($proc);
    proc_close($proc);
    verdadeiro($rc !== 0, 'recusa sem a variável');
    contem('D26_E2E', $err, 'a mensagem diz o motivo');
    verdadeiro((glob($conversa . '.*') ?: []) === [], 'nenhuma conexão');
    verdadeiro(!is_file($priv . '/envios-novidades/' . D26_NOVIDADES_ULTIMO), 'não gravou ultimo.json');
    apagarArvore($dir);
}, false, true);

teste('cli avisar-novidades [I-1]: --smtp-local com a variável, mas em privado SEM o marcador sintético, recusa e não grava estado', function (): void {
    [$dir, $priv, $versao] = smtpLocalPrivadoComEnvio();
    $hash = smtpLocalHash($priv, $versao);
    unlink($priv . '/' . D26_E2E_MARCADOR);
    [$proc, $pipes, $porta, $conversa] = smtpLocalFalso($dir);
    [$rc, $out, $err] = rodarCliScript('avisar-novidades.php', [$priv, '--versao=' . $versao, '--enviar', '--confirmar=' . $hash, '--smtp-local=' . $porta], '');
    fclose($pipes[1]);
    proc_terminate($proc);
    proc_close($proc);
    verdadeiro($rc !== 0, 'recusa sem o marcador');
    verdadeiro((glob($conversa . '.*') ?: []) === [], 'nenhuma conexão, nenhuma senha lida');
    verdadeiro(!is_file($priv . '/envios-novidades/' . D26_NOVIDADES_ULTIMO), 'não consumiu o 1º envio');
    verdadeiro(!is_file($priv . '/novidades-contagens.jsonl'), 'não gravou contagens');
    naoContem('senha-smtp-sintetica-do-teste', $out . $err, 'senha fora da saída');
    apagarArvore($dir);
}, false, true);

