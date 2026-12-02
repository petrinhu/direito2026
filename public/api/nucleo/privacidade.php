<?php
declare(strict_types=1);

if (!defined('D26_API')) {
    http_response_code(404);
    exit;
}

/**
 * Página pública de privacidade (EMN-F8). Helpers de public/api/privacidade.php. O titular e o contato vêm do
 * app (atual/privacidade-titular.js, gerado pelo build a partir de autoria.ts), porque o servidor não tem src/.
 * Arquivo ausente, malformado ou fora do app: a página cai no texto genérico, sem nome e sem quebrar.
 */

/** Titular, contato e data do app, ou null. Confere que o arquivo, depois de resolver links, fica dentro do app. */
function d26_privacidade_titular(string $raizApp): ?array
{
    $pasta = realpath($raizApp . '/atual');
    $arquivo = $raizApp . '/atual/privacidade-titular.js';
    if ($pasta === false || !is_file($arquivo)) {
        return null;
    }
    $real = realpath($arquivo);
    if ($real === false || !str_starts_with($real, $pasta . DIRECTORY_SEPARATOR)) {
        return null;
    }
    $texto = @file_get_contents($real);
    if ($texto === false) {
        return null;
    }
    $campos = [];
    foreach (['TITULAR' => 'titular', 'CONTATO_EMAIL' => 'contato', 'DATA_VERSAO' => 'data'] as $constante => $chave) {
        if (preg_match('/^export const ' . $constante . ' = (".*");$/m', $texto, $m) !== 1) {
            return null;
        }
        $valor = json_decode($m[1], true);
        if (!is_string($valor) || $valor === '') {
            return null;
        }
        $campos[$chave] = $valor;
    }
    return $campos;
}

/** Página HTML: o texto ratificado, com {NOME}, {CONTATO} e {DATA} preenchidos; sem o titular, a forma genérica. */
function d26_privacidade_pagina(?array $titular): string
{
    $corpo = require __DIR__ . '/privacidade-texto.php';
    if ($titular === null) {
        $frase = 'é a pessoa que criou e administra o site,';
        $contato = 'fale com quem administra o site';
        $data = 'data a confirmar';
    } else {
        $nome = d26_tela_e($titular['titular']);
        $frase = 'é ' . $nome . ', que criou e administra o site,';
        $endereco = d26_tela_e($titular['contato']);
        $contato = '<a href="mailto:' . $endereco . '">' . $endereco . '</a>';
        $data = d26_tela_e($titular['data']);
    }
    $corpo = str_replace('é {NOME}, que criou e administra o site,', $frase, $corpo);
    $corpo = str_replace('{CONTATO}', $contato, $corpo);
    $corpo = str_replace('{DATA}', $data, $corpo);
    return d26_tela_documento('Privacidade no Caderno de Direito', '<h1>Privacidade no Caderno de Direito</h1>'
        . $corpo . '<p><a href="/">Voltar para a entrada</a></p>');
}
