<?php
declare(strict_types=1);

/**
 * Página pública de privacidade (EMN-F8). Nome de teste começa com "privacidade:" (filtro do rodar.php).
 * Sem login, sem sessão e sem cookie. O nome e o contato vêm do app (privacidade-titular.js, gerado pelo
 * build a partir de autoria.ts); o teste lê autoria.ts só para saber o valor esperado, e nunca o imprime.
 */

const PV_ALVO = '/api/privacidade.php';

/** Nome e contato do autoria.ts (cifrado no git: o teste exige a chave destravada). @return array{0:string,1:string} */
function pv_fonte(): array
{
    $ts = (string) file_get_contents(RAIZ_REPO . '/src/conteudo/sobre/autoria.ts');
    verdadeiro(!str_starts_with($ts, "\0GITCRYPT\0"), 'autoria.ts está cifrado: destrave a cópia (git-crypt) antes do teste');
    verdadeiro(preg_match("/export const TITULAR = '([^']+)'/", $ts, $t) === 1, 'TITULAR não achado em autoria.ts');
    verdadeiro(preg_match("/export const CONTATO_EMAIL = '([^']+)'/", $ts, $c) === 1, 'CONTATO_EMAIL não achado em autoria.ts');
    return [$t[1], $c[1]];
}

/** Grava o arquivo do titular no app da instância, como o build faria (versão atual em atual/). */
function pv_gravar_app(Ambiente $a, string $titular, string $contato, string $data = '2026-12-01'): void
{
    $dir = $a->app . '/atual';
    @mkdir($dir, 0700, true);
    $js = 'export const TITULAR = ' . json_encode($titular, JSON_UNESCAPED_UNICODE) . ";\n"
        . 'export const CONTATO_EMAIL = ' . json_encode($contato, JSON_UNESCAPED_UNICODE) . ";\n"
        . 'export const DATA_VERSAO = ' . json_encode($data, JSON_UNESCAPED_UNICODE) . ";\n";
    file_put_contents($dir . '/privacidade-titular.js', $js);
}

/** Corpo da página com o titular de teste (nunca o nome real), para os testes do texto versão 2. */
function pv_pagina_teste(): string
{
    $a = Ambiente::novo();
    pv_gravar_app($a, 'Nome de Teste', 'contato@drpetrus.top');
    $r = $a->cliente()->get(PV_ALVO, PORTAO_NAVEGACAO);
    igual(200, $r->status, 'página de privacidade com o titular de teste');
    return $r->corpo;
}

teste('privacidade: GET sem login responde 200, sem Set-Cookie, com o texto e o título', function (): void {
    $a = Ambiente::novo();
    pv_gravar_app($a, 'Nome de Teste', 'contato@drpetrus.top');
    $r = $a->cliente()->get(PV_ALVO, PORTAO_NAVEGACAO);
    igual(200, $r->status, 'página de privacidade sem sessão');
    verdadeiro($r->cabecalho('set-cookie') === null, 'a página não pode criar cookie');
    contem('<h1>Privacidade no Caderno de Direito</h1>', $r->corpo, 'título');
    contem('<h2>Em poucas palavras</h2>', $r->corpo, 'seção inicial do texto');
    contem('Versão 1, de 2026-12-01.', $r->corpo, 'data vem da versão do app');
    contem('<meta name="robots" content="noindex, nofollow">', $r->corpo, 'noindex como as outras telas');
});

teste('privacidade: com a fonte do app, traz o nome na frase do controlador e o contato por link', function (): void {
    [$nome, $contato] = pv_fonte();
    $a = Ambiente::novo();
    pv_gravar_app($a, $nome, $contato);
    $r = $a->cliente()->get(PV_ALVO, PORTAO_NAVEGACAO);
    igual(200, $r->status, 'página com o titular');
    contem('Quem cuida dos seus dados é ' . htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') . ', que criou e administra o site, e é quem controla esses dados na LGPD.', $r->corpo, 'frase do controlador com o nome');
    naoContem('{NOME}', $r->corpo, 'o marcador do nome não pode sobrar na página');
    contem('<a href="mailto:' . $contato . '">' . $contato . '</a>', $r->corpo, 'contato como link mailto');
});

teste('privacidade: sem a fonte do app, falha fechada: frase genérica, contato genérico, nenhum nome', function (): void {
    [$nome] = pv_fonte();
    $a = Ambiente::novo();
    $r = $a->cliente()->get(PV_ALVO, PORTAO_NAVEGACAO);
    igual(200, $r->status, 'página sem o arquivo do titular não pode quebrar');
    contem('Quem cuida dos seus dados é a pessoa que criou e administra o site, e é quem controla esses dados na LGPD.', $r->corpo, 'frase genérica');
    naoContem('{NOME}', $r->corpo, 'o marcador do nome não pode sobrar na forma genérica');
    contem('Contato para qualquer pedido sobre os seus dados: fale com quem administra o site.', $r->corpo, 'contato genérico');
    verdadeiro(!str_contains($r->corpo, $nome), 'sem o arquivo, o nome não pode aparecer');
    contem('Versão 1, de data a confirmar.', $r->corpo, 'data genérica sem o app');
});

teste('privacidade: arquivo do titular malformado cai no genérico (não derruba a página)', function (): void {
    $a = Ambiente::novo();
    @mkdir($a->app . '/atual', 0700, true);
    file_put_contents($a->app . '/atual/privacidade-titular.js', "export const TITULAR = 42;\n");
    $r = $a->cliente()->get(PV_ALVO, PORTAO_NAVEGACAO);
    igual(200, $r->status, 'arquivo malformado não pode dar 500');
    contem('Quem cuida dos seus dados é a pessoa que criou e administra o site', $r->corpo, 'frase genérica com arquivo malformado');
});

teste('privacidade: D10 com texto genérico (líder, 01/12): sem marcadores, e o registro de acessos cita o link de descadastro', function (): void {
    $a = Ambiente::novo();
    pv_gravar_app($a, 'Nome de Teste', 'contato@drpetrus.top');
    $r = $a->cliente()->get(PV_ALVO, PORTAO_NAVEGACAO);
    verdadeiro(!str_contains($r->corpo, '{PAÍS}'), 'o marcador do país sai do texto');
    verdadeiro(!str_contains($r->corpo, '{PRAZO DO REGISTRO DE ACESSOS}'), 'o marcador do prazo do registro de acessos sai do texto');
    contem('Os servidores são da empresa de hospedagem, que podem ficar fora do Brasil.', $r->corpo, 'texto genérico do país');
    contem('o registro de acessos da hospedagem segue o prazo dela.', $r->corpo, 'texto genérico do prazo');
    naoContem('Esse registro pode guardar o endereço do link de descadastro quando alguém clica nele.', $r->corpo, 'frase repetida sai: a de 22:10 já diz que o registro guarda o link de descadastro (texto versão 2, item 9)');
    contem('Esse registro guarda o endereço completo de cada página aberta, inclusive o link de "parar de receber", que leva o número da conta e um código.', $r->corpo, 'registro de acessos guarda o link completo de descadastro (aprovado pelo líder, 22:10)');
    verdadeiro(!str_contains($r->corpo, '{PRAZO DAS CÓPIAS}'), 'o prazo das cópias (7 dias, D9) já está fechado');
    contem('Quem administra o site apaga cada cópia à mão, em até 7 dias.', $r->corpo, 'prazo das cópias ratificado (7 dias, D9), com o descarte à mão (líder, 02/12)');
});

teste('privacidade: só GET; POST responde 405', function (): void {
    $a = Ambiente::novo();
    $r = $a->cliente()->post(PV_ALVO, ['x' => '1'], PORTAO_NAVEGACAO);
    igual(405, $r->status, 'método POST na página de privacidade');
});

teste('privacidade: a entrada e o rodapé apontam para a página', function (): void {
    $a = Ambiente::novo();
    $r = $a->cliente()->get('/', PORTAO_NAVEGACAO);
    igual(200, $r->status, 'tela de entrada anônima');
    contem('<a href="/api/privacidade.php">Privacidade</a>', $r->corpo, 'link Privacidade na entrada');
});

// Texto versão 2 (EMN-TEXTO-PRIV2, 01/12): um teste por item da revisão, para que cada item apareça vermelho
// sozinho no texto anterior (contem para no primeiro erro de cada teste).

teste('privacidade: [texto v2, item 1] o resumo cita a hospedagem e a emissora do rádio', function (): void {
    contem('Além de quem administra o site, a hospedagem recebe os seus dados, para guardar o site e enviar os e-mails. Se você ligar o rádio, a emissora recebe o seu endereço IP direto do seu navegador.', pv_pagina_teste(), 'item 1: o resumo não pode contradizer o item do rádio');
});

teste('privacidade: [texto v2, item 7] frase do controlador como o líder ratificou, sem o rodapé e sem gênero', function (): void {
    $corpo = pv_pagina_teste();
    contem('<p>Quem cuida dos seus dados é Nome de Teste, que criou e administra o site, e é quem controla esses dados na LGPD.</p>', $corpo, 'item 7: frase do controlador');
    naoContem('a mesma que aparece no rodapé', $corpo, 'item 7: o trecho do rodapé não foi ratificado');
    verdadeiro(preg_match('#<h2>Quem cuida dos seus dados</h2>\s*<p>([^<]*)</p>#u', $corpo, $m) === 1, 'item 7: parágrafo do controlador');
    foreach ([' ela ', ' ele ', 'controlador'] as $genero) {
        naoContem($genero, ' ' . $m[1] . ' ', 'item 7: a frase do controlador não marca gênero');
    }
});

teste('privacidade: [texto v2, item 9] uma frase só sobre o registro de acessos, a aprovada às 22:10', function (): void {
    contem('o registro de acessos da hospedagem segue o prazo dela. Esse registro guarda o endereço completo de cada página aberta, inclusive o link de "parar de receber", que leva o número da conta e um código. Quem administra pode baixar esse registro', pv_pagina_teste(), 'item 9: a frase de 22:10 vem logo depois do prazo (D10), sem a repetida');
});

teste('privacidade: [texto v2, item 10] direitos do art. 18, IV (anonimização, bloqueio ou eliminação) e V (portabilidade)', function (): void {
    contem('corrigir um dado, como o e-mail; anonimizar, bloquear ou apagar um dado desnecessário, excessivo ou usado em desacordo com a LGPD (art. 18, IV); receber os seus dados num formato que dá para levar a outro serviço (portabilidade, art. 18, V); excluir a conta e os dados;', pv_pagina_teste(), 'item 10: os dois direitos na lista do art. 18');
});

teste('privacidade: [texto v2, item 11] base legal separada: conta por execução do serviço; segurança e avisos por legítimo interesse', function (): void {
    $corpo = pv_pagina_teste();
    contem('<p><strong>Sua conta.</strong> Execução do serviço (LGPD, art. 7º, V)', $corpo, 'item 11: base da conta');
    contem('<p><strong>Segurança e avisos de novidades.</strong> Legítimo interesse (LGPD, art. 7º, IX, e art. 10).', $corpo, 'item 11: base da segurança e dos avisos');
});

teste('privacidade: [texto v2, item 12] o painel mostra quando e por qual caminho a pessoa saiu ou voltou aos avisos', function (): void {
    contem('se você recebe os avisos de novidades e quando e por qual caminho você saiu ou voltou aos avisos. O painel não mostra', pv_pagina_teste(), 'item 12: data e caminho da mudança, no que o painel mostra');
});

teste('privacidade: [texto v2, item 14] sem encarregado designado, o canal é o contato', function (): void {
    $corpo = pv_pagina_teste();
    $contato = strpos($corpo, 'Contato para qualquer pedido sobre os seus dados:');
    $encarregado = strpos($corpo, '<p>Não há encarregado designado; o canal é o contato acima.</p>');
    verdadeiro(is_int($contato) && is_int($encarregado) && $encarregado > $contato, 'item 14: a frase do encarregado vem depois da linha do contato');
});

// Decisões do líder de 02/12/2026 (EMN-PRIV3): I-4 aprovado ("o aviso cita o registro") e os menores (1) e (4).
// Um teste por ponto, como no texto versão 2. O comportamento vem do código do I-4 (novidades.php): cada mudança
// da escolha grava código (sha256 do uid), data, caminho e escolha; a linha da conta viva não sai; a exclusão
// apaga as linhas da conta e deixa a marca "excluida", que a faxina apaga só depois de 7 dias.

teste('privacidade: [I-4] cita o registro de descadastros: o que guarda, sem e-mail, e o prazo igual ao da conta', function (): void {
    $corpo = pv_pagina_teste();
    contem('<p><strong>Registro de descadastros.</strong> Cada vez que você escolhe receber ou não os avisos de novidades, o site anota um código da sua conta, a data, por qual caminho e qual foi a escolha.', $corpo, 'I-4: o que cada anotação do registro guarda');
    contem('O código é feito a partir do número interno da conta, nunca do e-mail nem do usuário, e o registro não guarda o seu e-mail.', $corpo, 'I-4: o código não vem do e-mail nem do usuário');
    contem('Ele serve para que a sua saída continue valendo mesmo que o site precise voltar a uma cópia de segurança. Essas anotações ficam enquanto a conta existir.', $corpo, 'I-4: para que serve e o prazo, o mesmo da conta');
    $guarda = strpos($corpo, '<h2>O que o site guarda, para quê e por quanto tempo</h2>');
    $registro = strpos($corpo, '<strong>Registro de descadastros.</strong>');
    $base = strpos($corpo, '<h2>Por que o site pode usar esses dados</h2>');
    verdadeiro(is_int($guarda) && is_int($registro) && is_int($base) && $guarda < $registro && $registro < $base, 'I-4: o registro fica na seção do que o site guarda');
});

teste('privacidade: [I-4] na exclusão, as anotações da conta saem e fica só a marca de conta excluída, que sai na limpeza depois de 7 dias', function (): void {
    contem('Quando a conta é excluída, as anotações dela são apagadas, e fica só uma marca de conta excluída, com o código e a data. Essa marca serve para a conta excluída não voltar com uma cópia de segurança. Passados 7 dias, o mesmo prazo das cópias de quem administra, ela sai na limpeza seguinte.</p>', pv_pagina_teste(), 'I-4: a exclusão apaga as anotações, e a marca sai na limpeza seguinte aos 7 dias (N-14 b)');
});

teste('privacidade: [menor 1] as medidas de segurança aparecem sem os números dos limites', function (): void {
    $corpo = pv_pagina_teste();
    contem('<li>A sessão, que é o login aberto, tem um prazo máximo e cai quando fica parada por um tempo.</li>', $corpo, 'menor 1: sessão sem 12 h e sem 2 h');
    contem('<li>O aparelho confiável vale 30 dias, com um número máximo de aparelhos por conta.', $corpo, 'menor 1: aparelho confiável sem o número de aparelhos');
    contem('Quando alguém erra a senha de uma conta muitas vezes em pouco tempo, o registro anota o usuário dessa conta.', $corpo, 'menor 1: registro de erros sem 10 erros em 15 minutos');
    contem('o da sessão (até você sair, fechar o navegador ou a sessão cair)', $corpo, 'menor 1: cookie da sessão sem as 12 horas');
    foreach (['12 horas', ' 2 horas', '5 aparelhos', '10 vezes', '15 minutos'] as $numero) {
        naoContem($numero, $corpo, 'menor 1: número de limite de segurança fora do aviso');
    }
});

// Menor 3 (líder, 02/12, ~06:23): o log das ações de aviso do admin (avisos-admin.jsonl, ramo emn-menores) segue a regra
// do registro de descadastros: guarda quem fez, a ação, o código da conta afetada e a data, sem IP; fica pelo prazo da
// conta, e as linhas da conta saem quando ela é excluída. Só o texto: o código fica no emn-menores.
// Líder, 02/12, ~06:40, os dois casos que essa regra não cobria: a chave geral, "Apagar depois de 90 dias (Recommended)"
// (as linhas sem conta afetada saem com mais de 90 dias); o admin excluído, "Trocar o login pelo código da conta
// (Recommended)" (nas linhas em que ele agiu, o login dá lugar ao código da conta, e elas não são apagadas por isso).
// Ajuste da coordenação (emn-menores 06e7011): a troca vale para qualquer conta excluída que aparece como quem agiu,
// também o ex-admin rebaixado, e não só para admin (minimiza o dado; não muda a decisão).
teste('privacidade: [menor 3] cita o registro das ações de quem administra nos avisos: sem IP, prazo da conta, apagado na exclusão', function (): void {
    $corpo = pv_pagina_teste();
    contem('<p><strong>Registro das ações de quem administra nos avisos.</strong> Quando quem administra liga ou desliga os seus avisos de novidades pelo painel, o site anota quem fez, a ação, o código da sua conta e a data, sem o endereço IP. Essas anotações ficam enquanto a conta existir e são apagadas quando ela é excluída. Quando quem administra liga ou desliga o envio dos avisos para o site inteiro, a anotação não tem conta afetada e, passados 90 dias, sai na limpeza seguinte. Se a conta de quem fez a ação for excluída, o usuário dela é trocado pelo código da conta, e as anotações não são apagadas por isso.</p>', $corpo, 'menor 3: o que o registro do painel guarda, sem IP, e os prazos');
    $descadastros = strpos($corpo, '<strong>Registro de descadastros.</strong>');
    $painel = strpos($corpo, '<strong>Registro das ações de quem administra nos avisos.</strong>');
    $copias = strpos($corpo, '<strong>Cópias de segurança.</strong>');
    verdadeiro(is_int($descadastros) && is_int($painel) && is_int($copias) && $descadastros < $painel && $painel < $copias, 'menor 3: o registro do painel vem logo depois do registro de descadastros');
});

teste('privacidade: [log do admin, 06:40] a chave geral sai depois de 90 dias; na conta excluída de quem agiu, o código da conta fica no lugar do usuário', function (): void {
    $corpo = pv_pagina_teste();
    contem('Essas anotações ficam enquanto a conta existir e são apagadas quando ela é excluída.', $corpo, '06:40: a regra da conta afetada continua igual');
    contem('Quando quem administra liga ou desliga o envio dos avisos para o site inteiro, a anotação não tem conta afetada e, passados 90 dias, sai na limpeza seguinte.', $corpo, '06:40 (a): a chave geral, sem conta afetada, sai depois de 90 dias, na limpeza seguinte (N-14 b)');
    contem('Se a conta de quem fez a ação for excluída, o usuário dela é trocado pelo código da conta, e as anotações não são apagadas por isso.</p>', $corpo, '06:40 (b): qualquer conta excluída de quem agiu, o código da conta no lugar do usuário, sem apagar');
});

teste('privacidade: [menor 4] quem administra apaga as cópias de segurança à mão, em até 7 dias', function (): void {
    $corpo = pv_pagina_teste();
    contem('A cópia fica no servidor da hospedagem e, cifrada, no computador de quem administra. Quem administra o site apaga cada cópia à mão, em até 7 dias. Além dessas cópias, a hospedagem faz toda semana uma cópia automática do site e dos dados acima. Ela guarda cada cópia automática por cerca de 6 semanas e depois a apaga. Por isso, qualquer dado apagado do site, como o e-mail de uma conta excluída, ainda pode existir numa dessas cópias até ela ser apagada: em até 7 dias nas cópias de quem administra e em cerca de 6 semanas nas cópias automáticas da hospedagem.</p>', $corpo, 'menor 4: descarte à mão, em até 7 dias');
    naoContem('Cada cópia é descartada em 7 dias.', $corpo, 'menor 4: a frase sem o descarte à mão sai');
});

// N-14 da 4ª revisão do CISO (02/12/2026), um teste por subitem pedido, como acima. A faxina dos registros (envios,
// marca de conta excluída e chave geral do log do painel) só roda no login de quem administra ou num envio, então
// 7 e 90 dias são piso, e não prazo exato. Texto aprovado pelo líder em 02/12/2026: "Aprovo (Recommended)".

teste('privacidade: [N-14 d] o registro dos envios segue o texto ratificado do runbook: códigos durante o envio e por 7 dias depois do último toque', function (): void {
    $corpo = pv_pagina_teste();
    contem('<p><strong>Registro dos envios de novidades.</strong> Para cada envio, o site guarda a versão, a data, uma marca que identifica o texto aprovado e as contagens: quantas contas receberam e quantas ficaram de fora. Enquanto o envio não termina, e por 7 dias depois do último toque dele (ou do fim, se terminou), o site guarda também um código de cada conta que já recebeu, para não mandar o mesmo aviso duas vezes. Esse código é feito a partir do número interno da conta, nunca do e-mail nem do usuário. Passados os 7 dias, os códigos saem na limpeza seguinte, que roda quando quem administra entra no site ou faz um envio. Depois disso, ficam só a versão, a data, a marca do texto e as contagens, que não identificam ninguém.</p>', $corpo, 'N-14 d: o parágrafo do registro de envios, como o texto de publicacao.md:472 ratificado às 06:05, com a saída como piso');
    naoContem('Por 7 dias depois de cada envio', $corpo, 'N-14 d: o prazo mais curto que o código e que o runbook sai');
});

teste('privacidade: [N-14 b] 7 e 90 dias são piso: a marca e a chave geral saem na limpeza seguinte, que roda quando quem administra entra no site ou faz um envio', function (): void {
    $corpo = pv_pagina_teste();
    contem('que roda quando quem administra entra no site ou faz um envio.', $corpo, 'N-14 b: quando a limpeza roda');
    contem('Passados 7 dias, o mesmo prazo das cópias de quem administra, ela sai na limpeza seguinte.', $corpo, 'N-14 b: a marca de conta excluída sai na limpeza seguinte aos 7 dias');
    contem('a anotação não tem conta afetada e, passados 90 dias, sai na limpeza seguinte.', $corpo, 'N-14 b: a chave geral do log do painel sai na limpeza seguinte aos 90 dias');
    naoContem('fica 7 dias', $corpo, 'N-14 b: a marca não tem prazo exato de 7 dias');
    naoContem('é apagada depois de 90 dias', $corpo, 'N-14 b: a chave geral não tem prazo exato de 90 dias');
});

teste('privacidade: [N-14 a] "Seus direitos" cita o que fica na exclusão: a marca de conta excluída, o código no registro dos envios e o código de quem agiu no painel', function (): void {
    contem('Na exclusão, o que estiver no registro de erros e nas cópias de segurança sai nos prazos acima. Também saem nos prazos acima a marca de conta excluída e o código da conta que estiver no registro dos envios de novidades. Se a conta excluída tiver agido no painel, o código dela fica no lugar do usuário nas anotações dessas ações. Peça pelo contato acima.', pv_pagina_teste(), 'N-14 a: a frase da exclusão cita os três restos, e o código de quem agiu fica sem prazo próprio');
});
