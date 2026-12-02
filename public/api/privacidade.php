<?php
declare(strict_types=1);

define('D26_API', true);
require __DIR__ . '/nucleo/inicio.php';
require_once __DIR__ . '/nucleo/portao.php';
require_once __DIR__ . '/nucleo/privacidade.php';

/**
 * Página pública de privacidade (EMN-F8). GET sem login, sem sessão e sem cookie: quem recebeu o convite ainda não
 * tem senha, e quem teve a conta excluída não entra mais, e os dois têm direito de ler o aviso.
 */
d26_metodo(['GET']);
d26_portao_tela(200, d26_privacidade_pagina(d26_privacidade_titular(d26_dir_app())), PORTAO_CSP_TELA);
