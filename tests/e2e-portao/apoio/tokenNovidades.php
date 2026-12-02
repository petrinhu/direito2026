<?php
declare(strict_types=1);

/**
 * Imprime o token de descadastro do aviso de novidades de uma conta SINTÉTICA do privado do teste do portão
 * (EMN-F7a). Uso: php tokenNovidades.php <dir-privado> <login>. Sai com o token na saída padrão, sem quebra.
 * O token sai da própria d26_novidades_token (public/api/nucleo/novidades.php), o mesmo que os testes PHP
 * usam: nenhum HMAC é reimplementado aqui. A chave do token nasce no privado se ainda não existe.
 */

if (PHP_SAPI !== 'cli' || $argc !== 3) {
    fwrite(STDERR, "uso: php tokenNovidades.php <dir-privado> <login>\n");
    exit(2);
}

[, $priv, $login] = $argv;
if (!is_dir($priv)) {
    fwrite(STDERR, "tokenNovidades: dir-privado ausente\n");
    exit(2);
}

// O núcleo sai com 404 e exit silencioso quando D26_API não está definida (guarda de acesso direto).
define('D26_API', true);
$raiz = dirname(__DIR__, 3);
foreach (['config.php', 'armazenamento.php', 'respostas.php', 'contas.php', 'novidades.php'] as $arquivo) {
    require_once $raiz . '/public/api/nucleo/' . $arquivo;
}
if (!function_exists('d26_novidades_token')) {
    fwrite(STDERR, "tokenNovidades: o núcleo não carregou (função de token ausente)\n");
    exit(1);
}

$dados = json_decode((string) file_get_contents($priv . '/usuarios.json'), true, 512, JSON_THROW_ON_ERROR);
foreach ($dados['usuarios'] as $conta) {
    if (($conta['usuario'] ?? null) === $login) {
        $token = d26_novidades_token($priv, $conta);
        if ($token === null) {
            fwrite(STDERR, "tokenNovidades: conta sem uid no formato\n");
            exit(1);
        }
        echo $token;
        exit(0);
    }
}

fwrite(STDERR, "tokenNovidades: conta ausente no privado\n");
exit(1);
