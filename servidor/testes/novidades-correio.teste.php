<?php
declare(strict_types=1);

require_once __DIR__ . '/apoio/nucleo.php';
require_once __DIR__ . '/cli-apoio.php';

/*
 * EMN-F3: e-mail de novidades (d26_correio_msg_novidades), cabeçalhos extras opcionais de
 * d26_correio_montar (List-Unsubscribe, RFC 8058) e texto novo do convite (c). Textos verbatim de
 * /var/tmp/em-b/f0/textos.md, ratificados pelo líder. Nome de teste começa com "novidades-correio:".
 */

/** (d) Frase que abre o 1º e-mail de novidades, verbatim, sem o bloco do aviso. */
const NOVIDADES_FRASE_PRIMEIRO = 'A partir de agora, o Caderno de Direito avisa por e-mail quando o site ganha novidades. '
    . 'Até aqui, seu e-mail era usado só para links e avisos de acesso. Se não quiser estes avisos, use o link para parar '
    . 'de receber, no fim desta mensagem: eles param na hora, sem precisar entrar no site.';

/** Bloco do aviso de privacidade, verbatim (ele só sai quando há link para a página). */
const NOVIDADES_BLOCO_AVISO = "Como o site cuida dos seus dados:\n";

/** Rodapé de todo e-mail de novidades, verbatim, antes de {linkSair}. */
const NOVIDADES_RODAPE_ANTES = "Veja as novidades em https://direito2026.drpetrus.top/\n\n"
    . "Você recebe este aviso porque tem conta no Caderno de Direito. Para parar de receber estes avisos, abra o link abaixo e confirme. Não precisa entrar no site.\n";
const NOVIDADES_RODAPE_DEPOIS = "\n\nE-mail automático, não responda. Se você responder, a mensagem chega a quem administra o site e é tratada só para atender ao seu pedido.";

/** Cauda do convite (R14), que não muda. */
const CONVITE_NOVO_PARAGRAFO = 'Seu e-mail fica guardado para enviar links de acesso como este e avisos de novidades do site, e é apagado quando a conta é excluída. Se não quiser esses avisos, use o link para parar de receber que vem em cada um. Não responda a este e-mail. Se você responder, a mensagem chega a quem administra o site e é tratada só para atender ao seu pedido.';
const CONVITE_ANTIGO_PARAGRAFO = 'Seu e-mail fica guardado só para enviar links de acesso como este e é apagado quando a conta é excluída. Não responda a este e-mail. Se você responder, a mensagem chega a quem administra o site e é tratada só para atender ao seu pedido.';

const NOVIDADES_LINK_SAIR = 'https://direito2026.drpetrus.top/api/novidades-parar.php?uid=7d8f0e2c1b3a49586f7e6d5c4b3a2918&token=7d8f0e2c1b3a49586f7e6d5c4b3a2918.' . 'abababababababababababababababababababababababababababababababab';
const NOVIDADES_LINK_AVISO = 'https://direito2026.drpetrus.top/api/privacidade.php';

/** Chamada à função nova, só depois de carregá-la; sem ela, o teste fica vermelho (Red), não o runner. */
function novidadesFuncao(): void
{
    correioCarregar();
    if (!function_exists('d26_correio_msg_novidades')) {
        falhar('d26_correio_msg_novidades ainda não existe (Red esperado)');
    }
}

/** @return array<string, mixed> */
function novidadesDados(bool $primeiro, ?string $linkAviso = null): array
{
    return [
        'destinatario' => 'ana@example.com',
        'itens' => ['Primeira novidade do site.', 'Segunda novidade do site.'],
        'primeiroEnvio' => $primeiro,
        'linkSair' => NOVIDADES_LINK_SAIR,
        'linkAviso' => $linkAviso,
    ];
}

/** Mensagem da função nova, lida como texto puro (o corpo fica como montado, sem quoted-printable). */
function novidadesCorpo(array $dados): string
{
    return d26_correio_msg_novidades($dados)['corpo'];
}

/** Etapa com que d26_correio_validar recusa o envio, ou null se aceita. */
function novidadesEtapaRecusa(array $envio): ?string
{
    try {
        d26_correio_validar($envio);
        return null;
    } catch (D26EnvioFalhou $e) {
        return $e->etapa;
    }
}

/** Etapa com que d26_correio_msg_novidades recusa a mensagem, ou null se aceita. */
function novidadesFalhaMensagem(array $dados): ?string
{
    try {
        d26_correio_msg_novidades($dados);
        return null;
    } catch (D26EnvioFalhou $e) {
        return $e->etapa;
    }
}

/** Normaliza só Date e Message-ID, que variam a cada chamada; o resto tem de bater byte a byte. */
function novidadesNormalizar(string $montada): string
{
    $montada = (string) preg_replace('/^Date: .*$/m', 'Date: DATA', $montada);
    return (string) preg_replace('/^Message-ID: <[0-9a-f]{32}@[^>]+>/m', 'Message-ID: <ID@example.test>', $montada);
}

teste('novidades-correio: (c) convite novo: parágrafo verbatim, cauda de R14 preservada e o antigo sai', function (): void {
    correioCarregar();
    $link = 'https://direito2026.drpetrus.top/api/convite.php#t=' . str_repeat('ab', 32);
    $corpo = d26_correio_msg_convite('ana@example.com', 'ana', $link)['corpo'];
    contem(CONVITE_NOVO_PARAGRAFO, $corpo, 'parágrafo novo do convite');
    naoContem(CONVITE_ANTIGO_PARAGRAFO, $corpo, 'frase antiga do convite sumiu');
    contem('Não responda a este e-mail. Se você responder, a mensagem chega a quem administra o site e é tratada só para atender ao seu pedido.' . "\n\nComo o site cuida dos seus dados:\n" . D26_ORIGEM . '/api/privacidade.php', $corpo, 'cauda de R14 seguida do bloco do aviso e do link no fim');
});

teste('novidades-correio: (d) frase do 1º envio verbatim, com o bloco do aviso quando há link', function (): void {
    novidadesFuncao();
    $corpo = novidadesCorpo(novidadesDados(true, NOVIDADES_LINK_AVISO));
    igual(true, str_starts_with($corpo, NOVIDADES_FRASE_PRIMEIRO . "\n\n"), 'abre com a frase (d) e uma linha em branco');
    contem(NOVIDADES_BLOCO_AVISO . NOVIDADES_LINK_AVISO, $corpo, 'bloco do aviso com o link da página');
});

teste('novidades-correio: (d) sem link para o aviso, o 1º envio é recusado (I4, D2: aviso antes do 1º e-mail)', function (): void {
    novidadesFuncao();
    igual('aviso', novidadesFalhaMensagem(novidadesDados(true, null)), 'linkAviso null no 1º envio');
    igual('aviso', novidadesFalhaMensagem(novidadesDados(true, '')), 'linkAviso vazio no 1º envio');
    $corpo = novidadesCorpo(novidadesDados(false, null));
    naoContem('Como o site cuida', $corpo, 'fora do 1º envio, sem link não há bloco do aviso');
});

teste('novidades-correio: (I4) linkSair fora do formato da porta de descadastro é recusado', function (): void {
    novidadesFuncao();
    $uid = '7d8f0e2c1b3a49586f7e6d5c4b3a2918';
    $mac = str_repeat('ab', 32);
    $origem = 'https://direito2026.drpetrus.top';
    $ruins = [
        'https://evil.example/api/novidades-parar.php?uid=' . $uid . '&token=' . $uid . '.' . $mac,
        'http://direito2026.drpetrus.top/api/novidades-parar.php?uid=' . $uid . '&token=' . $uid . '.' . $mac,
        $origem . '/api/novidades-parar.php?uid=7&token=ab',
        $origem . '/api/novidades-parar.php?uid=' . strtoupper($uid) . '&token=' . $uid . '.' . $mac,
        $origem . '/api/novidades-parar.php?uid=' . $uid . '&token=' . $uid,
        $origem . '/api/novidades-parar.php?uid=' . $uid . '&token=' . $uid . '.' . $mac . '&x=1',
        $origem . '/api/novidades-parar.php?uid=' . $uid . '&token=' . $uid . '.' . $mac . '>, <https://evil.example/',
        '<' . $origem . '/api/novidades-parar.php?uid=' . $uid . '&token=' . $uid . '.' . $mac . '>',
    ];
    foreach ($ruins as $i => $link) {
        $dados = novidadesDados(false, null);
        $dados['linkSair'] = $link;
        igual('cabecalho', novidadesFalhaMensagem($dados), "linkSair ruim $i");
    }
    $dados = novidadesDados(false, null);
    $dados['linkSair'] = $origem . '/api/novidades-parar.php?uid=' . $uid . '&token=' . $uid . '.' . $mac;
    igual(null, novidadesFalhaMensagem($dados), 'o formato exato passa');
});

teste('novidades-correio: (M7) cabeçalho extra que não é string vira D26EnvioFalhou, nunca TypeError', function (): void {
    novidadesFuncao();
    $envio = d26_correio_msg_novidades(novidadesDados(false, null));
    $envio['cabecalhos'] = ['List-Unsubscribe' => ['<x>']];
    igual('cabecalho', novidadesEtapaRecusa($envio), 'valor array recusado como cabeçalho');
    $envio['cabecalhos'] = ['List-Unsubscribe' => 123];
    igual('cabecalho', novidadesEtapaRecusa($envio), 'valor int recusado como cabeçalho');
});

teste('novidades-correio: primeiroEnvio com e sem: só o 1º envio abre com a frase (d)', function (): void {
    novidadesFuncao();
    $com = novidadesCorpo(novidadesDados(true, NOVIDADES_LINK_AVISO));
    $sem = novidadesCorpo(novidadesDados(false, NOVIDADES_LINK_AVISO));
    contem(NOVIDADES_FRASE_PRIMEIRO, $com, 'com primeiroEnvio');
    naoContem(NOVIDADES_FRASE_PRIMEIRO, $sem, 'sem primeiroEnvio');
    igual(true, str_starts_with($sem, "Primeira novidade do site.\n\n"), 'sem o flag, o corpo abre com o 1º item');
});

teste('novidades-correio: (EMN-RODAPE) envio que não é o 1º leva o link da privacidade no corpo, uma vez; o 1º envio não duplica', function (): void {
    novidadesFuncao();
    $seguinte = novidadesCorpo(novidadesDados(false, NOVIDADES_LINK_AVISO));
    contem(NOVIDADES_BLOCO_AVISO . NOVIDADES_LINK_AVISO, $seguinte, 'envio seguinte: bloco do aviso com o link da privacidade');
    igual(1, substr_count($seguinte, NOVIDADES_LINK_AVISO), 'envio seguinte: o link aparece uma única vez');
    $primeiro = novidadesCorpo(novidadesDados(true, NOVIDADES_LINK_AVISO));
    igual(1, substr_count($primeiro, NOVIDADES_LINK_AVISO), '1º envio: o link aparece uma única vez, sem duplicar');
    igual(1, substr_count($primeiro, NOVIDADES_BLOCO_AVISO), '1º envio: o bloco do aviso aparece uma única vez');
});

teste('novidades-correio: rodapé de descadastro presente em todo e-mail, com o link pessoal', function (): void {
    novidadesFuncao();
    foreach ([true, false] as $primeiro) {
        $corpo = novidadesCorpo(novidadesDados($primeiro, NOVIDADES_LINK_AVISO));
        contem(NOVIDADES_RODAPE_ANTES . NOVIDADES_LINK_SAIR . NOVIDADES_RODAPE_DEPOIS, $corpo, 'rodapé verbatim com {linkSair}, primeiroEnvio=' . ($primeiro ? 'sim' : 'não'));
    }
});

teste('novidades-correio: cabeçalhos extras: List-Unsubscribe e List-Unsubscribe-Post no e-mail de novidades', function (): void {
    novidadesFuncao();
    $mensagem = d26_correio_msg_novidades(novidadesDados(false, null));
    $montada = d26_correio_montar($mensagem);
    contem("\r\nList-Unsubscribe: <" . NOVIDADES_LINK_SAIR . ">\r\n", $montada, 'List-Unsubscribe com a URL entre < e >');
    contem("\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n", $montada, 'List-Unsubscribe-Post One-Click');
    igual('Temos novidades no site de resumos de direito', $mensagem['assunto'], 'assunto verbatim do plano');
});

teste('novidades-correio: e-mails antigos ficam iguais byte a byte (golden de antes da F3)', function (): void {
    correioCarregar();
    $link = 'https://direito2026.drpetrus.top/api/convite.php#t=' . str_repeat('ab', 32);
    $casos = [
        'redefinicao' => d26_correio_msg_redefinicao('ana@example.com', 'ana', $link),
        'senha_criada' => d26_correio_msg_senha_criada('ana@example.com', 'ana'),
        'esqueci' => d26_correio_msg_esqueci('ana@example.com', 'ana', $link),
        'uso_comum' => d26_correio_msg_uso('ana@example.com', 'ana', 1, false, 1764000000),
        'uso_admin' => d26_correio_msg_uso('ana@example.com', 'ana', 2, true, 1764000000),
        'bloqueio' => d26_correio_msg_bloqueio('ana@example.com', 'ana', 1764000000),
    ];
    $golden = json_decode((string) file_get_contents(__DIR__ . '/apoio/correio-antigos-golden.json'), true, 512, JSON_THROW_ON_ERROR);
    foreach ($casos as $nome => $mensagem) {
        igual($golden[$nome], novidadesNormalizar(d26_correio_montar($mensagem)), "$nome: saída idêntica à de antes da F3");
        naoContem('List-Unsubscribe', d26_correio_montar($mensagem), "$nome: sem cabeçalho extra");
    }
});

teste('novidades-correio: injeção em cabeçalho extra é recusada (CR, LF, NUL, nome fora da lista)', function (): void {
    correioCarregar();
    $base = d26_correio_mensagem('ana@example.com', 'Assunto', 'Corpo');
    $casos = [
        'CRLF no valor' => ['List-Unsubscribe' => "<https://x.example/a>\r\nBcc: alguem@example.com"],
        'LF no valor' => ['List-Unsubscribe' => "<https://x.example/a>\nBcc: alguem@example.com"],
        'NUL no valor' => ['List-Unsubscribe' => "<https://x.example/a>\0"],
        'nome com quebra' => ["List-Unsubscribe\r\nBcc" => '<https://x.example/a>'],
        'nome fora da lista' => ['Bcc' => 'alguem@example.com'],
        'nome com dois-pontos' => ['List-Unsubscribe:' => '<https://x.example/a>'],
    ];
    foreach ($casos as $nome => $cabecalhos) {
        igual('cabecalho', novidadesEtapaRecusa($base + ['cabecalhos' => $cabecalhos]), "recusado: $nome");
    }
    igual(null, novidadesEtapaRecusa($base + ['cabecalhos' => ['List-Unsubscribe' => '<https://x.example/a>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click']]), 'os dois nomes da lista passam');
});
