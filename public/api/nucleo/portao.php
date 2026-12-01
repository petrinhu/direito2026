<?php
declare(strict_types=1);

if (!defined('D26_API')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/telas.php';

/**
 * Portão do site inteiro (plano do CTO do login único, seção 1.3). Ordem de decisão:
 * método, caminho, sessão, navegação, troca de senha, manifesto. Cada resposta sai
 * com os cabeçalhos do portão (sobrescrevem os de inicio.php, T18), e nenhum byte do
 * app sai antes da sessão válida e da troca feita.
 */

/** Diretório do app: irmão do privado, em direito2026_app. Sob php -S, D26_APP substitui. */
function d26_dir_app(): string
{
    $env = getenv('D26_APP');
    if (PHP_SAPI === 'cli-server' && is_string($env) && $env !== '') {
        return $env;
    }
    return dirname(__DIR__, 4) . '/direito2026_app';
}

/**
 * Limpeza do navegador só para visitante (sem sessão): cache e storage do site, para que um service worker
 * antigo ou dado guardado não prenda a tela de entrada. "cookies" e "*" ficam de fora: derrubariam o login
 * e o domínio-pai (T19). Quem entrou não recebe este cabeçalho.
 */
const D26_LIMPEZA_VISITANTE = '"cache", "storage"';

/** Cabeçalhos de toda resposta do portão. Limpa os de inicio.php (JSON, CSP none) antes. */
function d26_portao_cabecalhos(int $status, string $tipo, string $csp, ?int $tamanho = null, string $referrer = 'same-origin', bool $limpar = false): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    // header_remove() sem nome apaga também os Set-Cookie já emitidos (setcookie usa a mesma
    // lista de cabeçalhos). Sem reaplicá-los, a tela de entrada sairia sem o cookie pré e o
    // login pelo formulário daria 403 (LU-F2.4, LU-F2.5): guarda e devolve os cookies.
    $cookies = array_values(array_filter(
        headers_list(),
        static fn (string $linha): bool => stripos($linha, 'set-cookie:') === 0
    ));
    header_remove();
    foreach ($cookies as $cookie) {
        header($cookie, false);
    }
    http_response_code($status);
    header('Content-Type: ' . $tipo);
    header('Cache-Control: private, no-store');
    header('Cross-Origin-Resource-Policy: same-origin');
    header('Content-Security-Policy: ' . $csp);
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: ' . $referrer);
    header('Strict-Transport-Security: max-age=31536000');
    header('Permissions-Policy: ' . D26_PERMISSIONS_POLICY);
    if ($tamanho !== null) {
        header('Content-Length: ' . $tamanho);
    }
    if ($limpar) {
        header('Clear-Site-Data: ' . D26_LIMPEZA_VISITANTE);
    }
}

/** Resposta sem corpo (401, 403, 404, 405, 400). */
function d26_portao_vazio(int $status, array $cabecalhos = [], string $referrer = 'same-origin'): never
{
    d26_portao_cabecalhos($status, 'text/plain; charset=utf-8', d26_tela_csp(), 0, $referrer);
    foreach ($cabecalhos as $nome => $valor) {
        header($nome . ': ' . $valor);
    }
    exit;
}

/** Tela HTML do portão (entrada, troca ou indisponível), sem JavaScript. */
function d26_portao_tela(int $status, string $html, string $csp, string $referrer = 'same-origin', bool $limpar = false): never
{
    d26_portao_cabecalhos($status, 'text/html; charset=utf-8', $csp, strlen($html), $referrer, $limpar);
    echo $html;
    exit;
}

/**
 * Arquivo do app, com o tipo que o manifesto declara. Só sai o que, depois de resolver symlink,
 * continua dentro da pasta do app ($raizApp, a versão atual): link para fora dela é 503 sem corpo
 * (LU-F2.4, revisão F5.2, I-1). Ausente, ilegível ou fora do app é 503.
 */
function d26_portao_arquivo(string $arquivo, string $tipo, string $raizApp): never
{
    $real = is_file($arquivo) ? realpath($arquivo) : false;
    $base = realpath($raizApp);
    if ($real === false || $base === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR)) {
        throw new D26Indisponivel('arquivo do manifesto ausente ou fora do diretório do app');
    }
    $tamanho = is_readable($real) ? filesize($real) : false;
    if ($tamanho === false) {
        throw new D26Indisponivel('arquivo do manifesto ilegível no app');
    }
    d26_portao_cabecalhos(200, $tipo, PORTAO_CSP_SHELL, $tamanho);
    readfile($real);
    exit;
}

/** 503 fechado: página mínima em navegação, vazio fora dela. Nunca conteúdo parcial. */
function d26_portao_indisponivel(bool $navegacao): never
{
    if ($navegacao) {
        d26_portao_tela(503, d26_tela_indisponivel(), PORTAO_CSP_TELA);
    }
    d26_portao_vazio(503);
}

/** Navegação de página (Sec-Fetch-Mode: navigate, ou Accept text/html em navegador sem o cabeçalho). */
function d26_portao_navegacao(): bool
{
    $modo = $_SERVER['HTTP_SEC_FETCH_MODE'] ?? null;
    if (is_string($modo)) {
        return $modo === 'navigate';
    }
    return str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html');
}

/**
 * Tipo de mídia (sem parâmetros) de cada extensão que o gerador do pacote produz. Espelha
 * TIPO_POR_EXTENSAO de scripts/apoio/pacotePublico.ts; a suíte (portao.teste.php) confere os dois.
 * Lista fechada: extensão fora dela reprova o manifesto inteiro (LU-F2.4-N2).
 */
const D26_TIPO_POR_EXTENSAO = [
    'html' => 'text/html',
    'js' => 'text/javascript',
    'css' => 'text/css',
    'json' => 'application/json',
    'woff2' => 'font/woff2',
    'png' => 'image/png',
    'jpg' => 'image/jpeg',
    'avif' => 'image/avif',
    'webp' => 'image/webp',
];

/**
 * Extensão do nome do arquivo, pela mesma regra de tipoDoApp: depois do último ponto, que não pode
 * ser o primeiro caractere do nome. Sem baixar caixa. Null quando não há extensão.
 */
function d26_extensao_do_app(string $chave): ?string
{
    $barra = strrpos($chave, '/');
    $nome = $barra === false ? $chave : substr($chave, $barra + 1);
    $ponto = strrpos($nome, '.');
    if ($ponto === false || $ponto === 0) {
        return null;
    }
    return substr($nome, $ponto + 1);
}

/**
 * Verdadeiro quando o tipo declarado (tipo de mídia, antes do ';', sem caixa) é o que a extensão
 * da chave pede. Extensão fora da tabela é falso: a lista é fechada.
 */
function d26_tipo_confere(string $chave, string $tipo): bool
{
    $extensao = d26_extensao_do_app($chave);
    if ($extensao === null || !isset(D26_TIPO_POR_EXTENSAO[$extensao])) {
        return false;
    }
    $midia = strtolower(trim(explode(';', $tipo, 2)[0]));
    return $midia === D26_TIPO_POR_EXTENSAO[$extensao];
}

/**
 * Manifesto do app, validado por inteiro. Qualquer desvio é D26Indisponivel: chave com
 * '..', barra inicial, NUL ou vazia; entrada sem tipo textual; tipo que não casa com a extensão
 * da chave (ou extensão fora da tabela fechada), para que um .js nunca saia como text/html.
 * Manifesto ilegível também. Nada parcial sai.
 *
 * @return array<string, array{tipo: string}>
 */
function d26_portao_manifesto(string $atual): array
{
    $arq = $atual . '/manifesto.json';
    if (!is_file($arq)) {
        throw new D26Indisponivel('manifesto do app ausente');
    }
    $dados = d26_ler_json($arq, []);
    $arquivos = $dados['arquivos'] ?? null;
    if (!is_array($arquivos) || $arquivos === []) {
        throw new D26Indisponivel('manifesto sem arquivos');
    }
    foreach ($arquivos as $chave => $entrada) {
        $ruim = !is_string($chave) || $chave === '' || str_contains($chave, '..')
            || str_contains($chave, "\0") || str_starts_with($chave, '/')
            || !is_array($entrada) || !is_string($entrada['tipo'] ?? null) || $entrada['tipo'] === ''
            || !d26_tipo_confere($chave, $entrada['tipo']);
        if ($ruim) {
            throw new D26Indisponivel('manifesto com entrada inválida');
        }
    }
    return $arquivos;
}

/**
 * Texto do aviso da tela de entrada: o motivo da queda desta leitura (navegação que detecta, sem cookie: SU-B2 e
 * BL-B1) ou o do cookie do pedido, se estiver na lista fechada. Sem nenhum dos dois, null.
 */
function d26_aviso_da_tela(?string $motivo): ?string
{
    $codigo = $motivo ?? d26_aviso_pedido();
    return $codigo === null ? null : d26_tela_texto_aviso($codigo);
}

/** Decisão completa do portão. Sempre termina com uma resposta (exit). */
function d26_portao_decidir(): never
{
    // AV-F6b: o cache de realpath do PHP sobrevive entre pedidos no mesmo processo (php -S, e
    // um SAPI de longa duração). Sem limpar, o link atual que a publicação troca continua
    // apontando para a versão antiga até o cache expirar. clearstatcache(true) limpa esse cache.
    clearstatcache(true);
    $metodo = (string) ($_SERVER['REQUEST_METHOD'] ?? '');
    if ($metodo !== 'GET' && $metodo !== 'HEAD') {
        d26_portao_vazio(405, ['Allow' => 'GET, HEAD']);
    }

    $caminho = rawurldecode((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH));
    if (str_contains($caminho, "\0") || str_contains($caminho, '..')) {
        d26_portao_vazio(400);
    }

    $navegacao = d26_portao_navegacao();
    $priv = d26_priv();
    $motivo = null;
    $conta = d26_sessao_ler($priv, $motivo);
    d26_teste_pausar('portao-depois-de-ler');

    if ($conta === null) {
        if ($navegacao) {
            $nonce = d26_pre_nonce();
            if ($nonce === '') {
                $nonce = d26_pre_emitir();
            }
            $aviso = d26_aviso_da_tela($motivo);
            d26_aviso_consumir();
            d26_portao_tela(200, d26_tela_entrada(d26_csrf_pre_token($nonce, d26_segredo($priv)), $caminho, null, $aviso), PORTAO_CSP_TELA, 'same-origin', true);
        }
        // Pedido que não é navegação não mostra tela: a queda por outro aparelho ou bloqueio leva o cookie para a próxima navegação (SU-B2, BL-B1).
        if ($motivo !== null) {
            d26_aviso_emitir($motivo);
        }
        d26_portao_vazio(401);
    }

    if ($conta['deveTrocarSenha'] !== false) {
        if ($navegacao) {
            d26_portao_tela(200, d26_tela_troca(d26_csrf_pre_atual($priv)), PORTAO_CSP_TELA);
        }
        d26_portao_vazio(403);
    }

    $atual = d26_dir_app() . '/atual';
    $manifesto = d26_portao_manifesto($atual);
    $chave = ltrim($caminho, '/');
    if ($chave !== '' && isset($manifesto[$chave])) {
        d26_portao_arquivo($atual . '/' . $chave, $manifesto[$chave]['tipo'], $atual);
    }
    if ($navegacao && isset($manifesto['index.html'])) {
        d26_portao_arquivo($atual . '/index.html', $manifesto['index.html']['tipo'], $atual);
    }
    d26_portao_vazio(404);
}

/** Ponto de entrada do portão: qualquer falha inesperada vira 503 fechado, com registro. */
function d26_portao_executar(): never
{
    try {
        d26_portao_decidir();
    } catch (Throwable $e) {
        d26_log_erro('portao', get_class($e) . ': ' . $e->getMessage() . ' em ' . basename($e->getFile()) . ':' . $e->getLine());
        d26_portao_indisponivel(d26_portao_navegacao());
    }
}
