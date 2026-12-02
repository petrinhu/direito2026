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
    contem('Quem cuida dos seus dados é ' . htmlspecialchars($nome, ENT_QUOTES, 'UTF-8') . ', que criou e administra o site, a mesma que aparece no rodapé depois que você entra.', $r->corpo, 'frase do controlador com o nome');
    contem('<a href="mailto:' . $contato . '">' . $contato . '</a>', $r->corpo, 'contato como link mailto');
});

teste('privacidade: sem a fonte do app, falha fechada: frase genérica, contato genérico, nenhum nome', function (): void {
    [$nome] = pv_fonte();
    $a = Ambiente::novo();
    $r = $a->cliente()->get(PV_ALVO, PORTAO_NAVEGACAO);
    igual(200, $r->status, 'página sem o arquivo do titular não pode quebrar');
    contem('Quem cuida dos seus dados é a pessoa que criou e administra o site, a mesma que aparece no rodapé depois que você entra.', $r->corpo, 'frase genérica (texto original)');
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
    contem('Esse registro pode guardar o endereço do link de descadastro quando alguém clica nele.', $r->corpo, 'registro de acessos e link de descadastro');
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
