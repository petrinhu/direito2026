<?php
declare(strict_types=1);

require_once __DIR__ . '/apoio/nucleo.php';
require_once RAIZ_REPO . '/servidor/cli/avisar-novidades.php';

// EMN-F6: CLI do envio de novidades. O núcleo puro recebe a montadora, o relógio, a pausa e o envio injetados;
// nenhum teste abre conexão. O SMTP real só aparece no teste de subprocesso, que recusa antes de conectar.

/** Conta de teste: uid de 32 hex, e-mail que não é real, e os campos que a triagem lê. */
function avisarConta(int $n, array $extra = []): array
{
    return array_merge([
        'usuario' => 'aluno' . $n,
        'uid' => sprintf('%032x', $n),
        'email' => 'aluno' . $n . '@dominio-de-teste.teste.drpetrus.top',
        'admin' => false,
        'ativo' => true,
        'ultimoLogin' => '2026-11-30T10:00:00+00:00',
    ], $extra);
}

/** Histórico de versao.json de teste: versão no ar 1.2.0.0 com item, e 1.1.0.0 só técnica. */
function avisarHistorico(): array
{
    return [
        ['versao' => '1.2.0.0', 'novidades' => ['Novo: prova de direito civil', 'Melhoria técnica']],
        ['versao' => '1.1.0.0', 'novidades' => ['Corrigido: link do glossário']],
        ['versao' => '1.0.0.0', 'novidades' => ['Melhoria técnica']],
    ];
}

/** Opções do núcleo com envio falso que anota o que sairia (sem e-mail no log, só o destinatário na lista). */
function avisarOpcoes(string $priv, array $contas, array &$enviados, array &$pausas, array $extra = []): array
{
    return array_merge([
        'priv' => $priv,
        'versaoNoAr' => '1.2.0.0',
        'historico' => avisarHistorico(),
        'contas' => $contas,
        'somenteAdmin' => false,
        'agora' => 1_800_000_000,
        'geralLigada' => true,
        'hashConfirmar' => null,
        'pausa' => static function (int $s) use (&$pausas): void {
            $pausas[] = $s;
        },
        'enviar' => static function (array $msg) use (&$enviados): void {
            $enviados[] = $msg;
        },
        'montadora' => static fn (array $dados): array => [
            'destinatario' => $dados['destinatario'],
            'assunto' => 'x',
            'corpo' => implode("\n", $dados['itens']),
            'cabecalhos' => [],
            'primeiroEnvio' => $dados['primeiroEnvio'],
        ],
        'linkSair' => static fn (string $uid, string $login): string => 'https://exemplo.invalid/sair?uid=' . $uid,
    ], $extra);
}

// ---- Triagem (D3, por preferência e por domínio reservado) ----------------------------------------------

teste('avisar-novidades: triagem exclui domínio reservado, desligado, nunca entrou, inativo e sem e-mail, e conta', function (): void {
    $contas = [
        avisarConta(1),
        avisarConta(2, ['email' => 'aluno2@example.com']),
        avisarConta(3, ['avisoNovidades' => false]),
        avisarConta(4, ['ultimoLogin' => null]),
        avisarConta(5, ['ativo' => false]),
        avisarConta(6, ['email' => null]),
        avisarConta(7, ['avisoNovidades' => true]),
    ];
    $t = d26_avisar_triagem($contas, false);
    igual(2, count($t['alvos']), 'alvos');
    igual(['aluno1', 'aluno7'], array_column($t['alvos'], 'login'), 'logins dos alvos');
    igual(1, $t['excluidos']['reservado'], 'reservado');
    igual(1, $t['excluidos']['desligado'], 'desligado');
    igual(1, $t['excluidos']['nuncaEntrou'], 'nunca entrou (D3)');
    igual(1, $t['excluidos']['inativo'], 'inativo');
    igual(1, $t['excluidos']['semEmail'], 'sem e-mail');
}, false);

teste('avisar-novidades: conta sem avisoNovidades vale ligada (campo ausente)', function (): void {
    $t = d26_avisar_triagem([avisarConta(1)], false);
    igual(1, count($t['alvos']), 'campo ausente vale ligado');
}, false);

teste('avisar-novidades: somente-admin filtra antes da triagem e deixa de fora os alunos', function (): void {
    $contas = [avisarConta(1), avisarConta(2, ['admin' => true])];
    $t = d26_avisar_triagem($contas, true);
    igual(['aluno2'], array_column($t['alvos'], 'login'), 'só o admin');
}, false);

// ---- Corpo (versão no ar, só técnica e desde o último envio) -----------------------------------------

teste('avisar-novidades: 1º envio usa só a versão no ar e tira a "Melhoria técnica"', function (): void {
    $c = d26_avisar_corpo(avisarHistorico(), '1.2.0.0', null);
    igual(['Novo: prova de direito civil'], $c['itens'], 'só o item não técnico da versão no ar');
}, false);

teste('avisar-novidades: versão só técnica não gera corpo (recusa "nada a enviar")', function (): void {
    $hist = [['versao' => '1.2.0.0', 'novidades' => ['Melhoria técnica']]];
    igual(null, d26_avisar_corpo($hist, '1.2.0.0', null), 'só técnica');
}, false);

teste('avisar-novidades: envio seguinte reúne as versões desde o último, até a versão no ar', function (): void {
    $c = d26_avisar_corpo(avisarHistorico(), '1.2.0.0', '1.0.0.0');
    igual(['Novo: prova de direito civil', 'Corrigido: link do glossário'], $c['itens'], 'desde 1.0.0.0');
    igual(null, d26_avisar_corpo(avisarHistorico(), '1.2.0.0', '1.2.0.0'), 'já enviado até a versão no ar');
}, false);

// ---- Hash (confirma o conteúdo, nunca endereço) ------------------------------------------------------------

teste('avisar-novidades: hash é estável para o mesmo conteúdo e muda quando o corpo muda', function (): void {
    $a = d26_avisar_hash('1.2.0.0', 'assunto', ['um'], ['c1'], true);
    igual($a, d26_avisar_hash('1.2.0.0', 'assunto', ['um'], ['c1'], true), 'mesmo conteúdo');
    verdadeiro($a !== d26_avisar_hash('1.2.0.0', 'assunto', ['dois'], ['c1'], true), 'corpo diferente muda o hash');
    igual(64, strlen($a), 'sha256 em hex');
}, false);

// ---- Simular (não conecta, não mostra endereço) -----------------------------------------------------------

teste('avisar-novidades: simular não envia, mostra assunto, corpo, contagens e hash, e nenhum endereço', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $enviados = [];
    $pausas = [];
    $contas = [avisarConta(1), avisarConta(2, ['email' => 'aluno2@example.com'])];
    $resumo = d26_avisar_simular(avisarOpcoes($priv, $contas, $enviados, $pausas));
    igual([], $enviados, 'simular não envia');
    igual(1, $resumo['destinatarios'], 'número de destinatários');
    igual(1, $resumo['excluidos']['reservado'], 'excluído por domínio reservado');
    igual(64, strlen($resumo['hash']), 'hash');
    $texto = d26_avisar_texto_simular($resumo);
    contem('Novo: prova de direito civil', $texto, 'corpo');
    contem($resumo['hash'], $texto, 'hash na saída');
    naoContem('aluno1@dominio-de-teste.teste.drpetrus.top', $texto, 'sem endereço');
    naoContem('aluno2@example.com', $texto, 'sem endereço reservado');
}, false);

// ---- Envio: recusas e chave geral -------------------------------------------------------------------------

teste('avisar-novidades: enviar sem hash ou com hash diferente recusa e não envia nada', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $enviados = [];
    $pausas = [];
    $r = d26_avisar_enviar(avisarOpcoes($priv, [avisarConta(1)], $enviados, $pausas, ['hashConfirmar' => 'errado']));
    igual('hash', $r['parou'], 'hash diferente');
    igual([], $enviados, 'zero envio');
    $r = d26_avisar_enviar(avisarOpcoes($priv, [avisarConta(1)], $enviados, $pausas, ['hashConfirmar' => null]));
    igual('hash', $r['parou'], 'sem hash');
    igual([], $enviados, 'zero envio sem hash');
}, false);

teste('avisar-novidades: chave geral desligada envia zero, mesmo com o hash certo', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $enviados = [];
    $pausas = [];
    $base = avisarOpcoes($priv, [avisarConta(1)], $enviados, $pausas);
    $hash = d26_avisar_simular($base)['hash'];
    $r = d26_avisar_enviar(array_merge($base, ['geralLigada' => false, 'hashConfirmar' => $hash]));
    igual('desligada', $r['parou'], 'parou pela chave geral');
    igual([], $enviados, 'zero envio');
}, false);

teste('avisar-novidades: aluno desligado e domínio reservado não recebem, mesmo com o envio ligado', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $enviados = [];
    $pausas = [];
    $contas = [avisarConta(1), avisarConta(2, ['avisoNovidades' => false]), avisarConta(3, ['email' => 'x@localhost'])];
    $base = avisarOpcoes($priv, $contas, $enviados, $pausas);
    $hash = d26_avisar_simular($base)['hash'];
    d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    igual(1, count($enviados), 'só o aluno 1');
    igual('aluno1@dominio-de-teste.teste.drpetrus.top', $enviados[0]['destinatario'], 'destinatário certo');
}, false);

// ---- Lote, pausa e subtetos (relógio e pausa injetados) -----------------------------------------------

teste('avisar-novidades: lote de 20 com pausa de 60 s entre lotes, relógio injetado, sem pausa depois do último', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $contas = [];
    for ($i = 1; $i <= 40; $i++) {
        $contas[] = avisarConta($i);
    }
    $enviados = [];
    $pausas = [];
    $base = avisarOpcoes($priv, $contas, $enviados, $pausas);
    $hash = d26_avisar_simular($base)['hash'];
    $r = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    igual(40, count($enviados), 'todos enviados (40 é o sub-teto do dia)');
    igual([60], $pausas, 'pausa antes do 21º, e nenhuma depois do último');
    igual(null, $r['parou'], 'concluiu');
}, false);

teste('avisar-novidades: sub-teto novidades de 40 por 24 h, e o restante sai no dia seguinte sem repetir', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $contas = [];
    for ($i = 1; $i <= 45; $i++) {
        $contas[] = avisarConta($i);
    }
    $enviados = [];
    $pausas = [];
    $agora = 1_800_000_000;
    $base = avisarOpcoes($priv, $contas, $enviados, $pausas, ['agora' => $agora]);
    $hash = d26_avisar_simular($base)['hash'];
    $r1 = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    igual(40, count($enviados), 'primeiro dia: 40');
    igual('teto-sub', $r1['parou'], 'parou no sub-teto');
    $r2 = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    igual(40, count($enviados), 'mesmo dia: nada a mais');
    igual('teto-sub', $r2['parou'], 'mesmo dia: continua parado');
    $r3 = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash, 'agora' => $agora + 86401]));
    igual(45, count($enviados), 'dia seguinte: sai o resto');
    igual(null, $r3['parou'], 'concluiu');
    igual(45, count(array_unique(array_column($enviados, 'destinatario'))), 'nenhum repetido');
}, false);

teste('avisar-novidades: teto total do site (100 em 24 h) para o envio antes de qualquer mensagem', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $agora = 1_800_000_000;
    for ($i = 0; $i < 100; $i++) {
        verdadeiro(d26_limite_envio_total($priv, $agora), "preenche o total $i");
    }
    $enviados = [];
    $pausas = [];
    $base = avisarOpcoes($priv, [avisarConta(1)], $enviados, $pausas, ['agora' => $agora]);
    $hash = d26_avisar_simular($base)['hash'];
    $r = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    igual('teto-total', $r['parou'], 'parou no total');
    igual([], $enviados, 'zero envio');
}, false);

// ---- Retomada sem repetir, registro por código e poda --------------------------------------------------

teste('avisar-novidades: falha no meio não repete o que saiu; o registro guarda código, nunca e-mail', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $contas = [avisarConta(1), avisarConta(2), avisarConta(3), avisarConta(4)];
    $enviados = [];
    $pausas = [];
    $contagem = 0;
    $base = avisarOpcoes($priv, $contas, $enviados, $pausas);
    $falha = array_merge($base, [
        'enviar' => static function (array $msg) use (&$enviados, &$contagem): void {
            $contagem++;
            if ($contagem === 3) {
                throw new D26EnvioFalhou('teste');
            }
            $enviados[] = $msg;
        },
    ]);
    $hash = d26_avisar_simular($base)['hash'];
    $r1 = d26_avisar_enviar(array_merge($falha, ['hashConfirmar' => $hash]));
    igual('falha', $r1['parou'], 'parou na falha');
    $r2 = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    igual(null, $r2['parou'], 'retoma e conclui');
    $destinos = array_column($enviados, 'destinatario');
    igual(count($destinos), count(array_unique($destinos)), 'nenhum destinatário repetido');
    $registro = '';
    foreach (glob($priv . '/envios-novidades/*.json') ?: [] as $arq) {
        $registro .= (string) file_get_contents($arq);
    }
    naoContem('aluno1@dominio-de-teste.teste.drpetrus.top', $registro, 'registro sem e-mail');
    contem(d26_avisar_codigo(sprintf('%032x', 1)), $registro, 'registro guarda o código');
}, false);

teste('avisar-novidades: código do registro é outra derivação, nunca o token de descadastro', function (): void {
    $uid = sprintf('%032x', 9);
    verdadeiro(d26_avisar_codigo($uid) !== hash_hmac('sha256', $uid, 'qualquer-chave'), 'derivação própria');
    igual(64, strlen(d26_avisar_codigo($uid)), 'sha256 em hex');
}, false);

teste('avisar-novidades: poda tira registro com fim há mais de 7 dias, mantém o recente e o em curso', function (): void {
    $agora = 1_800_000_000;
    $dia = 86400;
    $registros = [
        'velho' => ['codigos' => [], 'fim' => $agora - 8 * $dia],
        'limite' => ['codigos' => [], 'fim' => $agora - 7 * $dia],
        'recente' => ['codigos' => [], 'fim' => $agora - 2 * $dia],
        'em-curso' => ['codigos' => [], 'fim' => null],
    ];
    $mantidos = array_keys(d26_novidades_podar($registros, $agora));
    igual(['limite', 'recente', 'em-curso'], $mantidos, 'poda em 7 dias');
}, false);

teste('avisar-novidades [seg 3]: poda tira o em curso cujo último toque tem mais de 7 dias, e fica com o recente', function (): void {
    $agora = 1_800_000_000;
    $dia = 86400;
    $registros = [
        'curso-velho' => ['codigos' => [], 'fim' => null, 'versao' => '1.2.0.0', 'toque' => $agora - 8 * $dia],
        'curso-recente' => ['codigos' => [], 'fim' => null, 'versao' => '1.2.0.0', 'toque' => $agora - 2 * $dia],
    ];
    igual(['curso-recente'], array_keys(d26_novidades_podar($registros, $agora)), 'em curso segue o último toque');
}, false);

// ---- Primeiro envio, somente admin e montadora ---------------------------------------------------------

teste('avisar-novidades: primeiro envio leva a frase (d); depois do envio completo o próximo não leva', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $flags = [];
    $enviados = [];
    $pausas = [];
    $base = avisarOpcoes($priv, [avisarConta(1)], $enviados, $pausas, [
        'montadora' => static function (array $dados) use (&$flags): array {
            $flags[] = $dados['primeiroEnvio'];
            return ['destinatario' => $dados['destinatario'], 'assunto' => 'x', 'corpo' => 'c', 'cabecalhos' => []];
        },
    ]);
    $hash = d26_avisar_simular($base)['hash'];
    d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    igual([true], $flags, '1º envio');
    verdadeiro(is_file($priv . '/envios-novidades/ultimo.json'), 'ultimo.json nasce no 1º envio completo');
    $flags = [];
    $base2 = array_merge($base, [
        'versaoNoAr' => '1.3.0.0',
        'historico' => array_merge([['versao' => '1.3.0.0', 'novidades' => ['Novo: nova prova']]], avisarHistorico()),
    ]);
    $hash2 = d26_avisar_simular($base2)['hash'];
    d26_avisar_enviar(array_merge($base2, ['hashConfirmar' => $hash2]));
    igual([false], $flags, 'envio seguinte');
}, false);

teste('avisar-novidades [LIGAR-F8]: a montadora recebe o link da página de privacidade (D26_ORIGEM), e o 1º envio o leva', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $links = [];
    $enviados = [];
    $pausas = [];
    $base = avisarOpcoes($priv, [avisarConta(1)], $enviados, $pausas, [
        'montadora' => static function (array $dados) use (&$links): array {
            $links[] = ['primeiro' => $dados['primeiroEnvio'], 'link' => $dados['linkAviso']];
            return ['destinatario' => $dados['destinatario'], 'assunto' => 'x', 'corpo' => 'c', 'cabecalhos' => []];
        },
    ]);
    $hash = d26_avisar_simular($base)['hash'];
    d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    igual(D26_ORIGEM . '/api/privacidade.php', $links[0]['link'] ?? null, 'o 1º envio leva o link da privacidade');
    igual(true, $links[0]['primeiro'] ?? null, 'o link vai junto com o 1º envio');
}, false);

teste('avisar-novidades: somente-admin não grava registro nem ultimo.json, e não consome o 1º envio dos alunos', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $enviados = [];
    $pausas = [];
    $contas = [avisarConta(1), avisarConta(2, ['admin' => true])];
    $base = avisarOpcoes($priv, $contas, $enviados, $pausas, ['somenteAdmin' => true]);
    $hash = d26_avisar_simular($base)['hash'];
    d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    igual(1, count($enviados), 'só o admin');
    verdadeiro(!is_file($priv . '/envios-novidades/ultimo.json'), 'sem ultimo.json');
    igual([], glob($priv . '/envios-novidades/*.json') ?: [], 'sem registro');
}, false);

teste('avisar-novidades: montadora ausente recusa e envia zero (falha fechada, LIGAR-F3)', function (): void {
    verdadeiro(d26_avisar_montadora('d26_funcao_que_nao_existe_xyz') === null, 'nome inexistente');
    verdadeiro(is_callable(d26_avisar_montadora('strlen')), 'nome existente devolve chamável');
}, false);

// ---- Subprocesso: recusas antes de qualquer conexão ---------------------------------------------------

teste('avisar-novidades: --enviar sem --confirmar sai com erro e não conecta', function (): void {
    [$dir, $priv] = cliPrivComContas(['admin' => ['admin' => true]]);
    [$codigo, $saida, $erro] = rodarCliScript('avisar-novidades.php', [$priv, '--enviar', '--versao=' . $dir . '/nao.json'], '');
    igual(1, $codigo, 'sai com erro');
    naoContem('aluno', $saida . $erro, 'sem endereço na saída');
}, false);

teste('avisar-novidades: --simular e --enviar juntos são recusados', function (): void {
    [$dir, $priv] = cliPrivComContas(['admin' => ['admin' => true]]);
    [$codigo] = rodarCliScript('avisar-novidades.php', [$priv, '--simular', '--enviar', '--versao=' . $dir . '/nao.json'], '');
    igual(1, $codigo, 'recusa o par');
}, false);

teste('avisar-novidades: publicar.sh não cita o CLI', function (): void {
    naoContem('avisar-novidades', (string) file_get_contents(RAIZ_REPO . '/scripts/publicar.sh'), 'publicar.sh');
}, false);

// ---- Segurança (revisão de 01/12): um teste vermelho por item ----------------------------------------

teste('avisar-novidades [seg 1]: preferência mudada depois do --simular invalida o hash; --enviar com o hash antigo recusa', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $enviados = [];
    $pausas = [];
    $base = avisarOpcoes($priv, [avisarConta(1), avisarConta(2)], $enviados, $pausas);
    $hashAntigo = d26_avisar_simular($base)['hash'];
    $depois = [avisarConta(1), avisarConta(2, ['avisoNovidades' => false])];
    $r = d26_avisar_enviar(avisarOpcoes($priv, $depois, $enviados, $pausas, ['hashConfirmar' => $hashAntigo]));
    igual('hash', $r['parou'], 'hash antigo recusado');
    igual([], $enviados, 'zero envio');
}, false);

teste('avisar-novidades [seg 2]: falha no 2º envio não grava o código dele; na retomada, o 2º recebe', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $contas = [avisarConta(1), avisarConta(2), avisarConta(3)];
    $enviados = [];
    $pausas = [];
    $n = 0;
    $base = avisarOpcoes($priv, $contas, $enviados, $pausas);
    $hash = d26_avisar_simular($base)['hash'];
    $falha = array_merge($base, [
        'enviar' => static function (array $msg) use (&$enviados, &$n): void {
            $n++;
            if ($n === 2) {
                throw new D26EnvioFalhou('teste');
            }
            $enviados[] = $msg;
        },
    ]);
    $r1 = d26_avisar_enviar(array_merge($falha, ['hashConfirmar' => $hash]));
    igual('falha', $r1['parou'], 'parou na falha');
    igual(1, $r1['falhas'], 'uma falha contada');
    $registro = (string) @file_get_contents($priv . '/envios-novidades/' . d26_avisar_nome_registro('1.2.0.0') . '.json');
    verdadeiro($registro !== '', 'o registro da versão existe (senão o naoContem abaixo vira vácuo)');
    naoContem(d26_avisar_codigo(sprintf('%032x', 2)), $registro, 'código do 2º não ficou gravado');
    $r2 = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    igual(null, $r2['parou'], 'retoma e conclui');
    igual(
        ['aluno1@dominio-de-teste.teste.drpetrus.top', 'aluno2@dominio-de-teste.teste.drpetrus.top', 'aluno3@dominio-de-teste.teste.drpetrus.top'],
        array_column($enviados, 'destinatario'),
        'o 2º recebe na retomada, sem repetir o 1º'
    );
}, false);

teste('avisar-novidades [seg 3]: registro em curso de OUTRA versão não recusa --enviar (a versão nova segue)', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv . '/envios-novidades', 0700, true);
    file_put_contents($priv . '/novidades.chave', str_repeat('c', 64)); // depois do 1º envio a chave sempre existe
    $agora = 1_800_000_000;
    file_put_contents($priv . '/envios-novidades/' . str_repeat('a', 64) . '.json',
        json_encode(['codigos' => [d26_avisar_codigo(sprintf('%032x', 1))], 'fim' => null, 'versao' => '1.1.0.0', 'toque' => $agora - 60]));
    $enviados = [];
    $pausas = [];
    $base = avisarOpcoes($priv, [avisarConta(1), avisarConta(2)], $enviados, $pausas, ['agora' => $agora]);
    $hash = d26_avisar_simular($base)['hash'];
    $r = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    igual(null, $r['parou'], 'outra versão não bloqueia');
    igual(2, count($enviados), 'a versão nova sai para os dois');
}, false);

teste('avisar-novidades [B-1]: registro em curso da MESMA versão (nome por versão) é RETOMADO, não recusado: quem consta não recebe', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv . '/envios-novidades', 0700, true);
    file_put_contents($priv . '/novidades.chave', str_repeat('c', 64)); // depois do 1º envio a chave sempre existe
    $agora = 1_800_000_000;
    file_put_contents($priv . '/envios-novidades/' . d26_avisar_nome_registro('1.2.0.0') . '.json',
        json_encode(['codigos' => [d26_avisar_codigo(sprintf('%032x', 1))], 'fim' => null, 'versao' => '1.2.0.0', 'toque' => $agora - 60]));
    $enviados = [];
    $pausas = [];
    $base = avisarOpcoes($priv, [avisarConta(1), avisarConta(2)], $enviados, $pausas, ['agora' => $agora]);
    $hash = d26_avisar_simular($base)['hash'];
    $r = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    igual(null, $r['parou'], 'a retomada da mesma versão segue, sem recusa');
    igual(1, $r['ja'], 'aluno1 já consta no registro e não recebe de novo');
    igual(['aluno2@dominio-de-teste.teste.drpetrus.top'], array_column($enviados, 'destinatario'), 'só o aluno 2 sai');
    naoContem('aluno1@dominio-de-teste.teste.drpetrus.top', json_encode($r), 'sem endereço no resultado');
}, false);

teste('avisar-novidades [seg 3] + N-2: registro em curso da mesma versão com último toque há mais de 7 dias é podado e a retomada recusa, sem reenvio', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv . '/envios-novidades', 0700, true);
    $agora = 1_800_000_000;
    $nome = d26_avisar_nome_registro('1.2.0.0'); // o nome real do registro de uma versão (N-2): a marca sai com ele
    file_put_contents($priv . '/envios-novidades/' . $nome . '.json',
        json_encode(['codigos' => [d26_avisar_codigo(sprintf('%032x', 1))], 'fim' => null, 'versao' => '1.2.0.0', 'toque' => $agora - 8 * 86400]));
    $enviados = [];
    $pausas = [];
    $base = avisarOpcoes($priv, [avisarConta(1), avisarConta(2)], $enviados, $pausas, ['agora' => $agora]);
    $hash = d26_avisar_simular($base)['hash'];
    $r = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    igual('registro-podado', $r['parou'], 'a retomada da versão podada é recusada (antes do N-2 este teste usava outro nome e não via a marca)');
    igual([], $enviados, 'nada sai, nem para quem já recebeu');
    verdadeiro(!is_file($priv . '/envios-novidades/' . $nome . '.json'), 'o registro travado de 8 dias saiu (a faxina o tirou)');
    verdadeiro(is_file($priv . '/envios-novidades/podado-' . $nome . '.marca'), 'e deixou a marca');
}, false);

teste('avisar-novidades [seg 3]: o registro grava a versão e o último toque, além do fim', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $agora = 1_800_000_000;
    $enviados = [];
    $pausas = [];
    $base = avisarOpcoes($priv, [avisarConta(1)], $enviados, $pausas, ['agora' => $agora]);
    $hash = d26_avisar_simular($base)['hash'];
    d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    $reg = json_decode((string) file_get_contents($priv . '/envios-novidades/' . d26_avisar_nome_registro('1.2.0.0') . '.json'), true);
    igual('1.2.0.0', $reg['versao'] ?? null, 'versão gravada');
    igual($agora, $reg['toque'] ?? null, 'último toque gravado');
    igual($agora, $reg['fim'] ?? null, 'fim gravado');
}, false);

teste('avisar-novidades [seg 4]: faxina apaga registro com fim há mais de 7 dias, só em envios-novidades, relógio injetado', function (): void {
    $priv = dirTemporario() . '/privado';
    $dir = $priv . '/envios-novidades';
    mkdir($dir, 0700, true);
    $agora = 1_800_000_000;
    $dia = 86400;
    $gravar = static fn (string $nome, ?int $fim) => file_put_contents("$dir/$nome.json", json_encode(['codigos' => [], 'fim' => $fim]));
    $gravar('oito', $agora - 8 * $dia);
    $gravar('seis', $agora - 6 * $dia);
    $gravar('curso', null);
    file_put_contents($priv . '/fora.json', json_encode(['codigos' => [], 'fim' => $agora - 30 * $dia]));
    $enviados = [];
    $pausas = [];
    // SEG2 (6): a faxina roda no --enviar, não no --simular. O --enviar abaixo leva o mesmo corpo do simular.
    $base = avisarOpcoes($priv, [avisarConta(1)], $enviados, $pausas, ['agora' => $agora]);
    $hash = d26_avisar_simular($base)['hash'];
    d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    verdadeiro(!is_file("$dir/oito.json"), 'oito dias some');
    verdadeiro(is_file("$dir/seis.json"), 'seis dias fica');
    verdadeiro(is_file("$dir/curso.json"), 'sem fim fica');
    verdadeiro(is_file($priv . '/fora.json'), 'fora de envios-novidades fica');
}, false);

teste('avisar-novidades [seg 3]: faxina tira o em curso com último toque há mais de 7 dias, e fica com o recente e o sem toque', function (): void {
    $priv = dirTemporario() . '/privado';
    $dir = $priv . '/envios-novidades';
    mkdir($dir, 0700, true);
    $agora = 1_800_000_000;
    $dia = 86400;
    file_put_contents("$dir/velho.json", json_encode(['codigos' => ['x'], 'fim' => null, 'versao' => '1.2.0.0', 'toque' => $agora - 8 * $dia]));
    file_put_contents("$dir/recente.json", json_encode(['codigos' => ['y'], 'fim' => null, 'versao' => '1.2.0.0', 'toque' => $agora - 2 * $dia]));
    // Registro antigo, sem toque: não tem data para podar, e fica (falha fechada, como na poda pura).
    file_put_contents("$dir/sem-toque.json", json_encode(['codigos' => ['z'], 'fim' => null]));
    d26_novidades_faxina($dir, $agora);
    verdadeiro(!is_file("$dir/velho.json"), 'em curso de 8 dias sem toque recente sai');
    verdadeiro(is_file("$dir/recente.json"), 'em curso de 2 dias fica');
    verdadeiro(is_file("$dir/sem-toque.json"), 'em curso sem toque fica');
}, false);

teste('avisar-novidades [seg 5]: ativo ausente conta como inativa (critério de contas.php, === true)', function (): void {
    $c = avisarConta(1);
    unset($c['ativo']);
    $t = d26_avisar_triagem([$c], false);
    igual(0, count($t['alvos']), 'sem alvo');
    igual(1, $t['excluidos']['inativo'], 'contada como inativa');
}, false);

// ---- Montadora REAL + SMTP falso (F3 já no ramo) --------------------------------------------------------

/** SMTP falso do teste, no mesmo padrão de correio.teste.php (que não é carregado aqui para não duplicar testes). */
function avisarSmtpFalso(array $roteiro): array
{
    $dir = dirTemporario();
    $arqRoteiro = $dir . '/roteiro.json';
    $conversa = $dir . '/conversa.bin';
    file_put_contents($arqRoteiro, json_encode($roteiro, JSON_THROW_ON_ERROR));
    $pipes = [];
    $proc = proc_open(
        [PHP_BINARY, RAIZ_REPO . '/servidor/testes/apoio/smtpFalso.php', $arqRoteiro, $conversa],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $dir . '/falso.err', 'w']],
        $pipes
    );
    if (!is_resource($proc)) {
        falhar('smtp falso não iniciou');
    }
    $linha = fgets($pipes[1]);
    $porta = $linha === false ? 0 : (int) trim($linha);
    if ($porta <= 0) {
        falhar('smtp falso não informou a porta');
    }
    return ['proc' => $proc, 'pipes' => $pipes, 'porta' => $porta, 'conversa' => $conversa];
}

function avisarSmtpFalsoFechar(array $falso): void
{
    foreach ($falso['pipes'] as $pipe) {
        if (is_resource($pipe)) {
            fclose($pipe);
        }
    }
    if (is_resource($falso['proc'])) {
        proc_terminate($falso['proc']);
        proc_close($falso['proc']);
    }
}

teste('avisar-novidades: --somente-admin com a montadora REAL entrega ao admin pelo SMTP falso, sem registro', function (): void {
    require_once RAIZ_REPO . '/public/api/nucleo/correio.php';
    $dir = dirTemporario();
    $priv = $dir . '/privado';
    mkdir($priv, 0700, true);
    d26_garantir_estrutura($priv);
    file_put_contents($priv . '/smtp.usuario', 'caixa-dona@dominio-de-teste.teste.drpetrus.top');
    file_put_contents($priv . '/smtp.senha', 'SenhaSmtpSinteticaAvisar-1');
    chmod($priv . '/smtp.usuario', 0600);
    chmod($priv . '/smtp.senha', 0600);
    $falso = avisarSmtpFalso(['ehlo' => ['250-smtp.falso.teste', '250 AUTH LOGIN']]);
    try {
        $enviados = [];
        $pausas = [];
        $contas = [avisarConta(1), avisarConta(2, ['admin' => true, 'email' => 'admin@dominio-de-teste.teste.drpetrus.top'])];
        // Link no formato exato da porta de descadastro (I4): a montadora real recusa qualquer outro.
        $sair = static fn (string $uid): string => D26_ORIGEM . '/api/novidades-parar.php?uid=' . $uid . '&token=' . $uid . '.' . str_repeat('a', 64);
        $base = avisarOpcoes($priv, $contas, $enviados, $pausas, [
            'somenteAdmin' => true,
            'montadora' => d26_avisar_montadora('d26_correio_msg_novidades'),
            'linkSair' => static fn (string $uid, string $login): string => $sair($uid),
            'enviar' => static function (array $msg) use ($priv, $falso): void {
                d26_correio_enviar($msg, $priv, ['endereco' => 'tcp://127.0.0.1:' . $falso['porta'], 'tls' => false]);
            },
        ]);
        igual(true, $base['montadora'] !== null, 'montadora real encontrada');
        $hash = d26_avisar_simular($base)['hash'];
        $r = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
        igual(1, $r['enviados'], 'só o admin');
        igual(null, $r['parou'], 'concluiu');
        $conversa = (string) @file_get_contents($falso['conversa']);
        contem('RCPT TO:<admin@dominio-de-teste.teste.drpetrus.top>', $conversa, 'destinatário é o admin');
        contem('List-Unsubscribe: <' . D26_ORIGEM . '/api/novidades-parar.php?uid=', $conversa, 'cabeçalho de descadastro');
        contem('Subject: ', $conversa, 'cabeçalho Subject no fio');
        igual(D26_AVISAR_ASSUNTO, d26_correio_msg_novidades(['destinatario' => 'x@dominio-de-teste.teste.drpetrus.top', 'itens' => ['Novo: x'], 'primeiroEnvio' => false, 'linkSair' => $sair(sprintf('%032x', 9)), 'linkAviso' => null])['assunto'], 'assunto da F3 é o do CLI');
        naoContem('aluno1@dominio-de-teste.teste.drpetrus.top', $conversa, 'aluno fora');
        verdadeiro(glob($priv . '/envios-novidades/*.json') === [], 'somente-admin sem registro');
        verdadeiro(!is_file($priv . '/envios-novidades/ultimo.json'), 'somente-admin sem ultimo.json');
    } finally {
        avisarSmtpFalsoFechar($falso);
    }
}, true, true);


teste('avisar-novidades: 1º envio sem chave cria a chave e a usa no link (I1)', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $enviados = [];
    $pausas = [];
    $contas = [avisarConta(1)];
    // Hash do --simular com o núcleo de teste; o hash não depende da chave.
    $hash = d26_avisar_simular(avisarOpcoes($priv, $contas, $enviados, $pausas))['hash'];
    verdadeiro(!is_file($priv . '/novidades.chave'), 'sem chave antes do 1º envio');
    // linkSair REAL, como o CLI: lê a chave pelo token de descadastro. Sem a criação prévia, isto lança.
    $links = [];
    $linkReal = static function (string $uid, string $login) use ($priv): string {
        return 'https://exemplo.invalid/sair?uid=' . $uid . '&token=' . (d26_novidades_token($priv, ['uid' => $uid]) ?? '');
    };
    $montadora = static function (array $dados) use (&$links): array {
        $links[] = $dados['linkSair'];
        return [
            'destinatario' => $dados['destinatario'],
            'assunto' => 'x',
            'corpo' => implode("\n", $dados['itens']),
            'cabecalhos' => [],
            'primeiroEnvio' => $dados['primeiroEnvio'],
        ];
    };
    $r = d26_avisar_enviar(avisarOpcoes($priv, $contas, $enviados, $pausas, [
        'hashConfirmar' => $hash,
        'linkSair' => $linkReal,
        'montadora' => $montadora,
    ]));
    igual(null, $r['parou'], 'o 1º envio completa sem chave prévia');
    igual(1, $r['enviados'], 'um destinatário');
    verdadeiro(is_file($priv . '/novidades.chave'), 'o 1º envio cria a chave');
    $uid = sprintf('%032x', 1);
    $chave = (string) file_get_contents($priv . '/novidades.chave');
    igual(
        'https://exemplo.invalid/sair?uid=' . $uid . '&token=' . $uid . '.' . hash_hmac('sha256', $uid, $chave),
        $links[0],
        'o link usa a chave criada no 1º envio'
    );
}, false);

// ---- EMN-SEG2 itens 2 e 11: trava por envio, releitura sob a trava e da chave geral e da preferência -----

teste('avisar-novidades [seg 11a]: chave geral desligada no meio do lote para o envio (relida antes de cada envio)', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $enviados = [];
    $pausas = [];
    $geral = true;
    $contas = [avisarConta(1), avisarConta(2)];
    $base = avisarOpcoes($priv, $contas, $enviados, $pausas);
    $hash = d26_avisar_simular($base)['hash'];
    $r = d26_avisar_enviar(array_merge($base, [
        'hashConfirmar' => $hash,
        'lerGeral' => static function () use (&$geral): bool {
            return $geral;
        },
        'enviar' => static function (array $msg) use (&$enviados, &$geral): void {
            $enviados[] = $msg;
            $geral = false; // a chave é desligada logo depois do 1º envio
        },
    ]));
    igual(1, count($enviados), 'só o 1º sai');
    igual('desligada', $r['parou'], 'parou pela chave geral no meio');
}, false);

teste('avisar-novidades [seg 11b]: aluno desligado no meio do lote não recebe o envio seguinte', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $enviados = [];
    $pausas = [];
    $prefs = ['aluno1' => true, 'aluno2' => true];
    $contas = [avisarConta(1), avisarConta(2)];
    $base = avisarOpcoes($priv, $contas, $enviados, $pausas);
    $hash = d26_avisar_simular($base)['hash'];
    d26_avisar_enviar(array_merge($base, [
        'hashConfirmar' => $hash,
        'lerPreferencia' => static function (string $login) use (&$prefs): bool {
            return $prefs[$login] ?? false;
        },
        'enviar' => static function (array $msg) use (&$enviados, &$prefs): void {
            $enviados[] = $msg;
            $prefs['aluno2'] = false; // o aluno 2 desliga enquanto o lote ainda corre
        },
    ]));
    igual(1, count($enviados), 'o aluno 2 não recebe');
    igual('aluno1@dominio-de-teste.teste.drpetrus.top', $enviados[0]['destinatario'], 'só o aluno 1');
}, false);

teste('avisar-novidades [seg 2a]: envio com a trava de outro processo ocupada recusa, sem enviar nada', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $enviados = [];
    $pausas = [];
    $base = avisarOpcoes($priv, [avisarConta(1)], $enviados, $pausas);
    $hash = d26_avisar_simular($base)['hash'];
    mkdir($priv . '/envios-novidades', 0700, true);
    $outro = fopen($priv . '/envios-novidades/' . d26_avisar_nome_registro('1.2.0.0') . '.lock', 'c');
    flock($outro, LOCK_EX);
    $r = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    flock($outro, LOCK_UN);
    fclose($outro);
    igual('trava-ocupada', $r['parou'], 'parou pela trava');
    igual([], $enviados, 'zero envio');
}, false);

teste('avisar-novidades [seg 2b]: registro relido sob a trava: o aluno que já consta no registro não recebe de novo', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $enviados = [];
    $pausas = [];
    $base = avisarOpcoes($priv, [avisarConta(1), avisarConta(2)], $enviados, $pausas);
    $hash = d26_avisar_simular($base)['hash'];
    $dir = $priv . '/envios-novidades';
    d26_avisar_enviar(array_merge($base, [
        'hashConfirmar' => $hash,
        'enviar' => static function (array $msg) use (&$enviados, $dir): void {
            $enviados[] = $msg;
            // outro processo que respeita a trava registra o aluno 2 durante o 1º envio
            d26_avisar_registro_gravar($dir, d26_avisar_nome_registro('1.2.0.0'), ['codigos' => [d26_avisar_codigo(sprintf('%032x', 2))], 'fim' => null]);
        },
    ]));
    igual(1, count($enviados), 'só o aluno 1 sai');
    igual('aluno1@dominio-de-teste.teste.drpetrus.top', $enviados[0]['destinatario'], 'destinatário certo');
}, false);

teste('avisar-novidades [seg 8c]: login do admin faz a faxina dos registros com fim há mais de 7 dias, sem o CLI', function (): void {
    $a = Ambiente::novo();
    $dir = $a->priv . '/envios-novidades';
    mkdir($dir, 0700, true);
    $agora = time();
    file_put_contents($dir . '/antigo.json', json_encode(['codigos' => ['x'], 'fim' => $agora - 30 * 86400]));
    file_put_contents($dir . '/recente.json', json_encode(['codigos' => ['y'], 'fim' => $agora - 86400]));
    igual(200, $a->entrar()->get('/api/sessao.php')->status, 'o admin entra');
    verdadeiro(!is_file($dir . '/antigo.json'), 'o registro de 30 dias saiu no login');
    verdadeiro(is_file($dir . '/recente.json'), 'o de 1 dia fica');
    $a->parar();
});

teste('avisar-novidades [seg 8c]: registro ilegível não derruba o login do admin (a faxina no login é best effort)', function (): void {
    $a = Ambiente::novo();
    $dir = $a->priv . '/envios-novidades';
    mkdir($dir, 0700, true);
    file_put_contents($dir . '/ruim.json', '{nao é json');
    igual(200, $a->entrar()->get('/api/sessao.php')->status, 'o admin entra mesmo assim');
    $a->parar();
});

teste('avisar-novidades [seg 8d]: cada envio grava as contagens fora de envios-novidades, sem e-mail nem uid, e a faxina não as apaga', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $enviados = [];
    $pausas = [];
    $base = avisarOpcoes($priv, [avisarConta(1), avisarConta(2)], $enviados, $pausas);
    $hash = d26_avisar_simular($base)['hash'];
    d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    $arq = $priv . '/novidades-contagens.jsonl';
    verdadeiro(is_file($arq), 'contagens gravadas fora da pasta podada');
    $texto = (string) file_get_contents($arq);
    igual(1, substr_count($texto, "\n"), 'uma linha por envio');
    $linha = json_decode(trim($texto), true);
    igual(2, $linha['enviados'] ?? null, 'quantas contas receberam');
    igual('1.2.0.0', $linha['versao'] ?? null, 'versão');
    igual($hash, $linha['hash'] ?? null, 'a marca do texto aprovado (o hash)');
    igual(0, $linha['excluidos']['reservado'] ?? null, 'contagem de excluídos sai, sem endereço');
    verdadeiro(array_key_exists('desligado', $linha['excluidos'] ?? []), 'excluídos por motivo');
    verdadeiro(is_string($linha['data'] ?? null), 'data do envio');
    naoContem('@', $texto, 'nenhum e-mail');
    naoContem(sprintf('%032x', 1), $texto, 'nenhum uid');
    d26_novidades_faxina($priv . '/envios-novidades', time() + 30 * 86400);
    verdadeiro(is_file($arq), 'a faxina não apaga as contagens');
}, false);

teste('avisar-novidades [seg 6a]: --simular não faxina: registro de 8 dias continua no disco', function (): void {
    $priv = dirTemporario() . '/privado';
    $dir = $priv . '/envios-novidades';
    mkdir($dir, 0700, true);
    $agora = 1_800_000_000;
    file_put_contents("$dir/oito.json", json_encode(['codigos' => [], 'fim' => $agora - 8 * 86400]));
    $enviados = [];
    $pausas = [];
    d26_avisar_simular(avisarOpcoes($priv, [avisarConta(1)], $enviados, $pausas, ['agora' => $agora]));
    verdadeiro(is_file("$dir/oito.json"), 'o simular não apaga');
    igual([], $enviados, 'zero envio');
}, false);

teste('avisar-novidades [seg 6b]: parada pelo teto total não consome a sub-cota de 40: ela segue inteira', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $agora = 1_800_000_000;
    for ($i = 0; $i < 100; $i++) {
        verdadeiro(d26_limite_envio_total($priv, $agora), "preenche o total $i");
    }
    $enviados = [];
    $pausas = [];
    $base = avisarOpcoes($priv, [avisarConta(1)], $enviados, $pausas, ['agora' => $agora]);
    $hash = d26_avisar_simular($base)['hash'];
    $r = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    igual('teto-total', $r['parou'], 'parou no total');
    for ($i = 0; $i < 40; $i++) {
        verdadeiro(d26_avisar_reservar_subteto($priv, $agora), "sub-cota $i ainda livre");
    }
}, false);

teste('avisar-novidades [seg 7]: falha ambígua depois do DATA (etapa dados, sem código) conta como enviada, sem reenvio', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $enviados = [];
    $pausas = [];
    $falhou = false;
    $base = avisarOpcoes($priv, [avisarConta(1), avisarConta(2)], $enviados, $pausas);
    $hash = d26_avisar_simular($base)['hash'];
    $r1 = d26_avisar_enviar(array_merge($base, [
        'hashConfirmar' => $hash,
        'enviar' => static function (array $msg) use (&$enviados, &$falhou): void {
            if (!$falhou) {
                $falhou = true;
                throw new D26EnvioFalhou('dados'); // sem código: não se sabe se o servidor aceitou a mensagem
            }
            $enviados[] = $msg;
        },
    ]));
    igual('falha', $r1['parou'], 'o lote para na falha');
    $r2 = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    igual(1, count($enviados), 'na retomada sai só o 2º');
    igual('aluno2@dominio-de-teste.teste.drpetrus.top', $enviados[0]['destinatario'], 'o 1º não é reenviado');
    igual(1, $r2['ja'], 'o 1º consta como já enviado');
}, false);

teste('avisar-novidades [seg 8c]: a tela de entrada (acesso.php) do admin também faz a faxina no login', function (): void {
    $a = Ambiente::novo();
    $dir = $a->priv . '/envios-novidades';
    mkdir($dir, 0700, true);
    file_put_contents($dir . '/antigo.json', json_encode(['codigos' => ['x'], 'fim' => time() - 30 * 86400]));
    $c = $a->clienteComSessao();
    [$token, $destino] = acessoTela($c);
    $r = acessoEnviar($c, $token, $destino, Ambiente::LOGIN_ADMIN, Ambiente::SENHA_ADMIN);
    igual(303, $r->status, 'o admin entra pela tela de entrada');
    verdadeiro(!is_file($dir . '/antigo.json'), 'o registro de 30 dias saiu pelo acesso.php');
    $a->parar();
});

// ---- B-1 (CISO 2ª rev., 01/12): retomada depois de parada, com saída e entrada no meio --------------------------

teste('avisar-novidades [B-1]: parada no sub-teto, aluno que já recebeu sai e aluno novo entra: a retomada conclui sem repetir', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $contas = [];
    for ($i = 1; $i <= 45; $i++) {
        $contas[] = avisarConta($i);
    }
    $enviados = [];
    $pausas = [];
    $agora = 1_800_000_000;
    $base = avisarOpcoes($priv, $contas, $enviados, $pausas, ['agora' => $agora]);
    $h1 = d26_avisar_simular($base)['hash'];
    $r1 = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $h1]));
    igual('teto-sub', $r1['parou'], 'parou no sub-teto');
    igual(40, count($enviados), 'primeiro dia: 40 enviados');
    // aluno1 já recebeu e sai pelo link; aluno46 entra pela 1ª vez: o conjunto muda e o hash vira H2.
    $depois = $contas;
    $depois[0] = avisarConta(1, ['avisoNovidades' => false]);
    $depois[] = avisarConta(46);
    $baseDepois = avisarOpcoes($priv, $depois, $enviados, $pausas, ['agora' => $agora + 86401]);
    $simular = d26_avisar_simular($baseDepois);
    igual(39, $simular['jaEnviados'], 'simular mostra os já enviados nesta versão (aluno1 saiu)');
    $h2 = $simular['hash'];
    verdadeiro($h1 !== $h2, 'o conjunto mudou, então o hash mudou');
    igual('hash', d26_avisar_enviar(array_merge($baseDepois, ['hashConfirmar' => $h1]))['parou'], 'H1 recusa por hash');
    $r2 = d26_avisar_enviar(array_merge($baseDepois, ['hashConfirmar' => $h2]));
    igual(null, $r2['parou'], 'a retomada com H2 conclui, sem recusa por envio aberto');
    $destinatarios = array_column($enviados, 'destinatario');
    igual(46, count($destinatarios), 'total: 40 + 6 (aluno41..45 e aluno46)');
    igual(count($destinatarios), count(array_unique($destinatarios)), 'nenhum endereço repetido');
    naoContem('aluno2@dominio-de-teste.teste.drpetrus.top', implode(' ', array_slice($destinatarios, 40)), 'quem já recebeu não volta');
    contem('aluno46@dominio-de-teste.teste.drpetrus.top', implode(' ', array_slice($destinatarios, 40)), 'o aluno novo recebe');
}, false);

teste('avisar-novidades [B-1]: parada por falha no 2º envio, aluno que recebeu sai e aluno novo entra: a retomada conclui sem repetir', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $contas = [avisarConta(1), avisarConta(2), avisarConta(3)];
    $enviados = [];
    $pausas = [];
    $n = 0;
    $agora = 1_800_000_000;
    $base = avisarOpcoes($priv, $contas, $enviados, $pausas, ['agora' => $agora]);
    $h1 = d26_avisar_simular($base)['hash'];
    $falha = array_merge($base, ['enviar' => static function (array $msg) use (&$enviados, &$n): void {
        $n++;
        if ($n === 2) {
            throw new D26EnvioFalhou('rcpt');
        }
        $enviados[] = $msg;
    }]);
    igual('falha', d26_avisar_enviar(array_merge($falha, ['hashConfirmar' => $h1]))['parou'], 'parou na falha');
    // aluno1 recebeu e sai; aluno4 entra. Com H2 a retomada deve seguir do aluno2 sem reenviar o aluno1.
    $depois = [avisarConta(1, ['avisoNovidades' => false]), avisarConta(2), avisarConta(3), avisarConta(4)];
    $baseDepois = avisarOpcoes($priv, $depois, $enviados, $pausas, ['agora' => $agora + 60]);
    $h2 = d26_avisar_simular($baseDepois)['hash'];
    $r = d26_avisar_enviar(array_merge($baseDepois, ['hashConfirmar' => $h2]));
    igual(null, $r['parou'], 'a retomada conclui');
    $destinatarios = array_column($enviados, 'destinatario');
    igual(4, count($destinatarios), 'aluno1 (1º envio), aluno2, aluno3 e aluno4, sem repetir');
    igual(count($destinatarios), count(array_unique($destinatarios)), 'nenhum endereço repetido');
}, false);

// ---- M-1 (CISO 2ª rev., 01/12): a releitura da chave geral é DEPOIS da pausa, imediatamente antes do envio -----

teste('avisar-novidades [M-1]: chave geral desligada dentro da pausa de 60 s: o 21º não recebe e não consome cota', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $contas = [];
    for ($i = 1; $i <= 21; $i++) {
        $contas[] = avisarConta($i);
    }
    $enviados = [];
    $pausas = [];
    $geral = true;
    $agora = 1_800_000_000;
    $base = avisarOpcoes($priv, $contas, $enviados, $pausas, [
        'agora' => $agora,
        'lerGeral' => static function () use (&$geral): bool {
            return $geral; // por referência: a fn seta por valor e não veria a mudança da pausa
        },
        'pausa' => static function (int $s) use (&$geral, &$pausas): void {
            $pausas[] = $s;
            $geral = false; // o líder desliga o envio enquanto o lote espera
        },
    ]);
    $hash = d26_avisar_simular($base)['hash'];
    $r = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    igual('desligada', $r['parou'], 'parou pela chave geral relida depois da pausa');
    igual(20, count($enviados), 'só os 20 do primeiro lote saem');
    igual([60], $pausas, 'a pausa aconteceu antes da releitura');
    $cotas = json_decode((string) file_get_contents(d26_limite_arquivo($priv)), true);
    igual(20, count($cotas['e'][d26_limite_chave_envio('novidades')]['f'] ?? []), 'o 21º não consumiu a sub-cota');
}, false);

// ---- I-3 (CISO 2ª rev., 01/12): o CLI não cria a chave do token depois de um envio anterior ----------------

teste('avisar-novidades [I-3]: chave ausente com envio anterior (ultimo.json) recusa e NÃO cria a chave', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv . '/envios-novidades', 0700, true);
    file_put_contents($priv . '/envios-novidades/ultimo.json', json_encode(['versao' => '1.1.0.0', 'hash' => str_repeat('b', 64)]));
    $enviados = [];
    $pausas = [];
    $base = avisarOpcoes($priv, [avisarConta(1)], $enviados, $pausas);
    $hash = d26_avisar_simular($base)['hash'];
    $r = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    igual('chave-ausente', $r['parou'], 'recusa: chave ausente depois do 1º envio');
    igual([], $enviados, 'zero envio');
    verdadeiro(!is_file($priv . '/novidades.chave'), 'a chave não foi criada em silêncio');
}, false);

teste('avisar-novidades [I-3]: chave ausente com linha de contagens de envio anterior também recusa e não cria', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv . '/envios-novidades', 0700, true);
    // a faxina tira registro com fim há mais de 7 dias; a linha de contagens sobrevive e também é rastro
    file_put_contents($priv . '/novidades-contagens.jsonl', json_encode(['versao' => '1.1.0.0', 'enviados' => 3]) . "\n");
    $enviados = [];
    $pausas = [];
    $base = avisarOpcoes($priv, [avisarConta(1)], $enviados, $pausas);
    $hash = d26_avisar_simular($base)['hash'];
    $r = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    igual('chave-ausente', $r['parou'], 'recusa');
    verdadeiro(!is_file($priv . '/novidades.chave'), 'não criou a chave');
}, false);

teste('avisar-novidades [I-3]: 1º envio de verdade, sem nenhum rastro e sem chave, cria a chave (o caso K1 de hoje segue)', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $enviados = [];
    $pausas = [];
    $base = avisarOpcoes($priv, [avisarConta(1)], $enviados, $pausas);
    $hash = d26_avisar_simular($base)['hash'];
    $r = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    igual(null, $r['parou'], 'envia');
    verdadeiro(is_file($priv . '/novidades.chave'), 'a chave nasce no 1º envio');
}, false);

// ---- N-1 (CISO 3ª rev., delta f377c57): o 1º envio parado, com versão nova publicada no meio, não reenvia ------

teste('avisar-novidades [N-1]: 1º envio parado na 1.2.0.0, 1.3.0.0 publicada: quem já recebeu não ganha outro primeiro envio', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $contas = [];
    for ($i = 1; $i <= 45; $i++) {
        $contas[] = avisarConta($i);
    }
    $enviados = [];
    $pausas = [];
    $agora = 1_800_000_000;
    $base = avisarOpcoes($priv, $contas, $enviados, $pausas, ['agora' => $agora]);
    $h1 = d26_avisar_simular($base)['hash'];
    $r1 = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $h1]));
    igual('teto-sub', $r1['parou'], 'o 1º envio para no sub-teto');
    igual(40, count($enviados), '40 já receberam a 1.2.0.0');
    $historico2 = [
        ['versao' => '1.3.0.0', 'novidades' => ['Novo: segunda novidade']],
        ['versao' => '1.2.0.0', 'novidades' => ['Novo: prova de direito civil']],
    ];
    $base2 = avisarOpcoes($priv, $contas, $enviados, $pausas, [
        'agora' => $agora + 86401,
        'versaoNoAr' => '1.3.0.0',
        'historico' => $historico2,
    ]);
    $s = d26_avisar_simular($base2);
    igual(40, $s['jaEnviados'], 'quem recebeu a 1.2.0.0 conta como já atendido no 1º envio');
    $r2 = d26_avisar_enviar(array_merge($base2, ['hashConfirmar' => $s['hash']]));
    igual(null, $r2['parou'], 'a retomada conclui');
    $destinatarios = array_column($enviados, 'destinatario');
    igual(45, count($destinatarios), 'total: 40 + 5, sem segundo primeiro envio');
    igual(count($destinatarios), count(array_unique($destinatarios)), 'nenhum endereço repetido');
}, false);

// ---- N-8 (CISO 3ª rev., delta f377c57): o registro é relido sob a trava, não a cópia do preparo ----------------

teste('avisar-novidades [N-8]: registro gravado por outro processo depois do preparo não some na 1ª gravação sob a trava', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $enviados = [];
    $pausas = [];
    $agora = 1_800_000_000;
    $base = avisarOpcoes($priv, [avisarConta(1), avisarConta(2)], $enviados, $pausas, ['agora' => $agora]);
    $hash = d26_avisar_simular($base)['hash'];
    $o = array_merge($base, ['hashConfirmar' => $hash]);
    $p = d26_avisar_preparar($o);                 // leitura do preparo: registro ainda vazio
    d26_avisar_registro_gravar($p['dir'], $p['nome'], [ // outro processo, depois do preparo e antes da trava
        'codigos' => [d26_avisar_codigo(sprintf('%032x', 1))], 'fim' => null, 'versao' => '1.2.0.0', 'toque' => $agora,
    ]);
    $trava = d26_avisar_trava($p['dir'], $p['nome']);
    $r = d26_avisar_enviar_sob_trava($o, $p, ['enviados' => 0, 'ja' => 0, 'falhas' => 0, 'parou' => null, 'hash' => $hash], $trava);
    flock($trava, LOCK_UN);
    fclose($trava);
    igual(null, $r['parou'], 'o envio segue');
    igual(['aluno2@dominio-de-teste.teste.drpetrus.top'], array_column($enviados, 'destinatario'), 'só o aluno 2 sai');
    $gravados = d26_novidades_registro_ler($p['dir'], $p['nome'])['codigos'];
    verdadeiro(in_array(d26_avisar_codigo(sprintf('%032x', 1)), $gravados, true), 'o código do aluno 1 gravado por outro processo continua no registro');
    verdadeiro(in_array(d26_avisar_codigo(sprintf('%032x', 2)), $gravados, true), 'o código do aluno 2 foi gravado');
}, false);

// ---- N-2 (CISO 3ª rev., delta f377c57): a faxina de um envio parado deixa marca, e a retomada recusa ----------

teste('avisar-novidades [N-2]: envio parado há mais de 7 dias é podado; a faxina deixa marca mínima e a retomada recusa, sem reenvio', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv . '/envios-novidades', 0700, true);
    $agora = 1_800_000_000;
    $nome = d26_avisar_nome_registro('1.2.0.0');
    file_put_contents($priv . '/envios-novidades/' . $nome . '.json',
        json_encode(['codigos' => [d26_avisar_codigo(sprintf('%032x', 1))], 'fim' => null, 'versao' => '1.2.0.0', 'toque' => $agora - 8 * 86400]));
    file_put_contents($priv . '/novidades.chave', str_repeat('c', 64));
    $enviados = [];
    $pausas = [];
    $base = avisarOpcoes($priv, [avisarConta(1), avisarConta(2)], $enviados, $pausas, ['agora' => $agora]);
    $hash = d26_avisar_simular($base)['hash'];
    $r = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    igual('registro-podado', $r['parou'], 'recusa a retomada da versão podada');
    igual([], $enviados, 'nada sai, nem para quem já recebeu');
    verdadeiro(is_file($priv . '/envios-novidades/podado-' . $nome . '.marca'), 'a faxina deixou a marca');
    $marca = json_decode((string) file_get_contents($priv . '/envios-novidades/podado-' . $nome . '.marca'), true);
    igual('1.2.0.0', $marca['versao'] ?? null, 'a marca traz a versão');
    igual(1, $marca['total'] ?? null, 'e o total, sem código, uid nem e-mail');
    naoContem('aluno1', (string) file_get_contents($priv . '/envios-novidades/podado-' . $nome . '.marca'), 'sem login');
    $s = d26_avisar_simular($base);
    igual(true, $s['podado'] ?? null, 'o simular mostra que a versão está podada');
}, false);

// ---- N-12 (CISO 4ª rev.): a marca podada vale para a janela, não só para a versão no ar. Um 1º envio parado e podado
// não pode virar outro "primeiro envio" para todos quando sai uma versão nova. Nome começa com "avisar-novidades [N-12]".

teste('avisar-novidades [N-12]: 1º envio parado e podado; uma versão nova não gera outro "primeiro envio" para todos', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv . '/envios-novidades', 0700, true);
    $agora = 1_800_000_000;
    $nome = d26_avisar_nome_registro('1.2.0.0');
    file_put_contents($priv . '/envios-novidades/' . $nome . '.json',
        json_encode(['codigos' => [d26_avisar_codigo(sprintf('%032x', 1))], 'fim' => null, 'versao' => '1.2.0.0', 'primeiro' => true, 'toque' => $agora - 8 * 86400]));
    file_put_contents($priv . '/novidades.chave', str_repeat('c', 64));
    $enviados = [];
    $pausas = [];
    $base = avisarOpcoes($priv, [avisarConta(1), avisarConta(2)], $enviados, $pausas, ['agora' => $agora]);
    // O 1º envio da 1.2.0.0 para no teto e fica parado: a faxina de mais de 7 dias o poda e deixa a marca (N-2).
    $r1 = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => d26_avisar_simular($base)['hash']]));
    igual('registro-podado', $r1['parou'], 'a 1.2.0.0 podada não é retomada');
    igual([], $enviados, 'nada sai da 1.2.0.0');
    // Sai a 1.3.0.0, sem ultimo.json (nenhum envio terminou). Não pode haver outro "primeiro envio" para todos.
    $historico = array_merge([['versao' => '1.3.0.0', 'novidades' => ['Novo: outra coisa']]], avisarHistorico());
    $nova = array_merge($base, ['versaoNoAr' => '1.3.0.0', 'historico' => $historico]);
    $s = d26_avisar_simular($nova);
    igual(true, $s['podado'] ?? null, 'o simular da versão nova mostra o 1º envio podado');
    $r = d26_avisar_enviar(array_merge($nova, ['hashConfirmar' => $s['hash']]));
    igual('registro-podado', $r['parou'], 'a versão nova recusa o 1º envio por causa da marca podada');
    igual([], $enviados, 'ninguém recebe um segundo "primeiro envio"');
}, false);

teste('avisar-novidades [N-12]: versão nova com envio anterior concluído recusa a janela que tem envio podado', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv . '/envios-novidades', 0700, true);
    $agora = 1_800_000_000;
    $nome = d26_avisar_nome_registro('1.2.0.0');
    file_put_contents($priv . '/envios-novidades/' . $nome . '.json',
        json_encode(['codigos' => [d26_avisar_codigo(sprintf('%032x', 1))], 'fim' => null, 'versao' => '1.2.0.0', 'toque' => $agora - 8 * 86400]));
    file_put_contents($priv . '/envios-novidades/ultimo.json', json_encode(['versao' => '1.1.0.0']));
    file_put_contents($priv . '/novidades.chave', str_repeat('c', 64));
    $enviados = [];
    $pausas = [];
    $base = avisarOpcoes($priv, [avisarConta(1), avisarConta(2)], $enviados, $pausas, ['agora' => $agora, 'versaoNoAr' => '1.2.0.0']);
    d26_novidades_faxina($priv . '/envios-novidades', $agora); // a poda do N-2: a 1.2.0.0 parada sai e deixa a marca
    verdadeiro(is_file($priv . '/envios-novidades/podado-' . $nome . '.marca'), 'a marca da 1.2.0.0 existe');
    $historico = array_merge([['versao' => '1.3.0.0', 'novidades' => ['Novo: outra coisa']]], avisarHistorico());
    $nova = array_merge($base, ['versaoNoAr' => '1.3.0.0', 'historico' => $historico]);
    $s = d26_avisar_simular($nova);
    igual(true, $s['podado'] ?? null, 'a janela tem versão podada: o simular mostra');
    $r = d26_avisar_enviar(array_merge($nova, ['hashConfirmar' => $s['hash']]));
    igual('registro-podado', $r['parou'], 'a janela com a versão podada é recusada');
    igual([], $enviados, 'nada sai');
}, false);

// ---- N-2 (2ª parte): a guarda da marca podada não pode ler $somente antes de atribuí-la -------------------------

/** Cenário com a marca podada da 1.2.0.0 presente e sem registro: admin e aluno, envio já confirmado pelo hash. */
function avisarCenarioPodadoComMarca(string $priv, array &$enviados, array &$pausas, bool $somenteAdmin): array
{
    mkdir($priv . '/envios-novidades', 0700, true);
    file_put_contents($priv . '/envios-novidades/podado-' . d26_avisar_nome_registro('1.2.0.0') . '.marca',
        json_encode(['versao' => '1.2.0.0', 'total' => 1]));
    file_put_contents($priv . '/novidades.chave', str_repeat('c', 64));
    return avisarOpcoes($priv, [avisarConta(1), avisarConta(2, ['admin' => true])], $enviados, $pausas, [
        'agora' => 1_800_000_000,
        'somenteAdmin' => $somenteAdmin,
    ]);
}

teste('avisar-novidades [N-2b]: --somente-admin com a marca podada não é recusado e não emite warning nem notice', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $enviados = [];
    $pausas = [];
    $base = avisarCenarioPodadoComMarca($priv, $enviados, $pausas, true);
    $avisos = [];
    set_error_handler(static function (int $nivel, string $msg) use (&$avisos): bool {
        $avisos[] = 'nível ' . $nivel . ': ' . $msg;
        return true;
    });
    try {
        $hash = d26_avisar_simular($base)['hash'];
        $r = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    } finally {
        restore_error_handler();
    }
    igual([], $avisos, 'nenhum warning nem notice no --somente-admin');
    igual(null, $r['parou'], 'a marca podada não recusa o envio só ao admin');
    igual(1, count($enviados), 'só o admin recebe');
    verdadeiro(!is_file($priv . '/envios-novidades/ultimo.json'), 'sem ultimo.json');
}, false);

teste('avisar-novidades [N-2c]: envio normal, sem --somente-admin, com a marca podada segue recusado, sem warning', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $enviados = [];
    $pausas = [];
    $base = avisarCenarioPodadoComMarca($priv, $enviados, $pausas, false);
    $avisos = [];
    set_error_handler(static function (int $nivel, string $msg) use (&$avisos): bool {
        $avisos[] = 'nível ' . $nivel . ': ' . $msg;
        return true;
    });
    try {
        $hash = d26_avisar_simular($base)['hash'];
        $r = d26_avisar_enviar(array_merge($base, ['hashConfirmar' => $hash]));
    } finally {
        restore_error_handler();
    }
    igual([], $avisos, 'nenhum warning nem notice no envio normal');
    igual('registro-podado', $r['parou'], 'o envio normal com a marca segue recusado');
    igual([], $enviados, 'nada sai');
}, false);

// ---- N-9 (CISO 3ª rev., delta f377c57): texto velho sobre "hash" como chave do registro, no CLI e no runbook ----

teste('avisar-novidades [N-9]: o cabeçalho do CLI e o runbook não falam mais em "mesmo hash" nem em "trava do hash"', function (): void {
    $cli = (string) file_get_contents(RAIZ_REPO . '/servidor/cli/avisar-novidades.php');
    naoContem('com o mesmo hash', $cli, 'cabeçalho do CLI: a retomada é por versão, o hash é só a confirmação');
    $runbook = (string) file_get_contents(RAIZ_REPO . '/docs/publicacao.md');
    naoContem('trava do hash', $runbook, 'runbook: a trava é por versão');
}, false);

teste('EMN-R-USU [I-4] cli: --enviar faz a faxina da exclusão antiga mesmo sem a pasta de envios, antes de recusar o hash', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    file_put_contents($priv . '/novidades-descadastros.jsonl', json_encode(
        ['codigo' => str_repeat('a', 64), 'em' => gmdate('c', 1_800_000_000 - 8 * 86400), 'evento' => 'excluida'], JSON_THROW_ON_ERROR) . "\n");
    $enviados = [];
    $pausas = [];
    $r = d26_avisar_enviar(avisarOpcoes($priv, [avisarConta(1)], $enviados, $pausas, ['hashConfirmar' => 'errado']));
    igual('hash', $r['parou'], 'recusa pelo hash');
    igual('', (string) file_get_contents($priv . '/novidades-descadastros.jsonl'), 'a exclusão de 8 dias saiu');
    igual(0, count($enviados), 'nada enviado');
}, false);
