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
    contem('Cada cópia é descartada em 7 dias.', $r->corpo, 'prazo das cópias ratificado');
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
