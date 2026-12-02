<?php
declare(strict_types=1);

require_once __DIR__ . '/apoio/nucleo.php';

// ROBO-EMAIL-RESERVADO (F-1): destino em domínio reservado (RFC 2606/6761) não sai e não reserva o teto diário.
// Os helpers emailB3* e cvb2* ficam em email.teste.php e convite*.teste.php; o SMTP é o falso dos testes.

/** Conta, no tentativas.json do privado, as marcas do teto total do dia. */
function rerContarTotal(string $priv): int
{
    $d = json_decode((string) @file_get_contents($priv . '/tentativas.json'), true);
    $marcas = is_array($d) ? ($d['e'][d26_limite_chave_envio('total')]['f'] ?? []) : [];
    return is_array($marcas) ? count($marcas) : 0;
}

/**
 * Linhas de envio do erros.log, sem a linha envio-sincrono: ela sai sob php -S em qualquer destino (artefato do
 * servidor de teste, não da supressão). Qualquer falha do caminho de envio aparece aqui.
 */
function rerLinhasEnvio(string $priv): string
{
    $linhas = array_filter(explode("\n", (string) @file_get_contents($priv . '/erros.log')),
        static fn (string $l): bool => str_contains($l, 'envio') && !str_contains($l, 'envio-sincrono'));
    return implode("\n", $linhas);
}

// ---- Predicado puro --------------------------------------------------------------------------------

teste('robo-email F1: o predicado suprime os domínios reservados, com subdomínios e sem diferenciar maiúsculas', function (): void {
    $reservados = [
        'ana@example.com', 'ana@sub.example.com', 'ana@a.b.example.com', 'ana@example.net', 'ana@example.org',
        'ana@foo.test', 'ana@foo.example', 'ana@foo.invalid', 'ana@foo.localhost',
        'ANA@EXAMPLE.COM', 'Ana@Sub.Example.NET', 'ana@Foo.TEST',
        'ana@example.com.', 'ana@sub.example.com.',
        ' ana@example.com ', 'a@b@example.com',
    ];
    foreach ($reservados as $destino) {
        verdadeiro(d26_correio_destino_reservado($destino), "deve suprimir: $destino");
    }
});

teste('robo-email F1: o predicado NÃO suprime domínios que só parecem reservados, nem endereço sem domínio', function (): void {
    $comuns = [
        // Só domínios do site (teste.drpetrus.top) ou parecidos montados sobre ele: nenhum domínio real no repositório.
        'ana@example.com.teste.drpetrus.top', 'ana@myexample.teste.drpetrus.top', 'aluno@teste.drpetrus.top',
        'ana@teste.drpetrus.top', 'ana@testexample.teste.drpetrus.top',
        'ana@example.com..', 'ana@ example.com', 'ana@example.com .br',
        'ana@invalid.teste.drpetrus.top', 'ana@localhost.teste.drpetrus.top',
        'ana', 'ana@', '', '@', 'example.com',
    ];
    foreach ($comuns as $destino) {
        verdadeiro(!d26_correio_destino_reservado($destino), "não deve suprimir: [$destino]");
    }
});

// ---- Efeito no painel (E1, criar conta) ----------------------------------------------------------------

teste('robo-email F1: criar com @example.com responde email reservado, zero conexões, teto total sem mudança, sem marca nem erros.log', function (): void {
    emailB3Com([], function (Ambiente $a, array $falso): void {
        $antesTotal = rerContarTotal($a->priv);
        $logAntes = rerLinhasEnvio($a->priv);
        $r = emailB3Criar($a, 'ana', 'ana@example.com');
        igual(200, $r->status, 'criar: ' . $r->corpo);
        igual('reservado', $r->json()['email'] ?? null, 'a resposta diz reservado');
        igual(false, is_file($falso['conversa']), 'o SMTP falso recebeu zero conexões');
        igual($antesTotal, rerContarTotal($a->priv), 'o teto total não muda');
        igual($logAntes, rerLinhasEnvio($a->priv), 'nenhuma linha de envio nova no erros.log');
        $c = emailContaCrua($a, 'ana');
        igual(null, $c['envioFalhouEm'] ?? null, 'envioFalhouEm não é gravado');
        igual('ana@example.com', $c['email'] ?? null, 'a conta foi criada com o e-mail');
    });
});

teste('robo-email F1: criar com domínio comum continua enviando e reservando o teto (controle sem regressão)', function (): void {
    emailB3Com([], function (Ambiente $a, array $falso): void {
        $antesTotal = rerContarTotal($a->priv);
        $r = emailB3Criar($a, 'bia', 'bia@teste.drpetrus.top');
        igual('enviado', $r->json()['email'] ?? null, 'a resposta diz enviado');
        verdadeiro(is_file($falso['conversa']), 'o SMTP falso recebeu a conexão');
        igual($antesTotal + 1, rerContarTotal($a->priv), 'o teto total avança em 1');
    });
});

// ---- Efeito no E4 (senha criada) -----------------------------------------------------------------------

teste('robo-email F1: senha criada com destino reservado não conecta ao SMTP e não reserva o teto', function (): void {
    emailB3Com([], function (Ambiente $a, array $falso): void {
        $token = emailB3SemearConvite($a, 'ana', 'ana@example.com');
        $antesTotal = rerContarTotal($a->priv);
        $logAntes = rerLinhasEnvio($a->priv);
        $c = $a->cliente();
        $csrf = cvb2Campo(cvb2Casca($c)->corpo, 'csrf');
        $req = cvb2PostSemEsperar($c, cvb2Campos($token, $csrf, EMB3_SENHA_NOVA));
        $r = cvb2ConcluirPost($req);
        igual(303, $r->status, 'a senha foi criada');
        igual(false, is_file($falso['conversa']), 'o SMTP falso recebeu zero conexões');
        igual($antesTotal, rerContarTotal($a->priv), 'o teto total não muda');
        igual($logAntes, rerLinhasEnvio($a->priv), 'nenhuma linha de envio nova no erros.log');
    });
});

teste('robo-email F1: senha criada com domínio comum envia o E4 (controle sem regressão)', function (): void {
    emailB3Com([], function (Ambiente $a, array $falso): void {
        $token = emailB3SemearConvite($a, 'bia', 'bia@teste.drpetrus.top');
        $antesTotal = rerContarTotal($a->priv);
        $c = $a->cliente();
        $csrf = cvb2Campo(cvb2Casca($c)->corpo, 'csrf');
        $req = cvb2PostSemEsperar($c, cvb2Campos($token, $csrf, EMB3_SENHA_NOVA));
        cvb2ConcluirPost($req);
        $m = emailB3Mensagem(correioConversaFinal($falso));
        igual('Sua senha foi criada', $m['assunto'], 'o E4 saiu');
        igual($antesTotal + 1, rerContarTotal($a->priv), 'o teto total avança em 1');
    });
});
