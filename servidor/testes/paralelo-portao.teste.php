<?php
declare(strict_types=1);

/**
 * Concorrência do portão (plano do CTO do login único, F2.4): 30 pedidos de app
 * com a mesma sessão rodam ao mesmo tempo. A prova é por EVENTO, não por relógio:
 * cada pedido para num ponto nomeado depois de ler a sessão (d26_teste_pausar),
 * registra a chegada em PRIV/pausado-portao-depois-de-ler e fica parado até o
 * marcador sumir. O teste espera a 2ª chegada e confere, antes de soltar ninguém,
 * que nenhum pedido saiu do ponto (PRIV/saiu-portao-depois-de-ler). Com trava de
 * sessão na leitura, o 1º pedido segura a trava e o 2º nunca chega enquanto o 1º
 * está parado: a falha é "serializado" (o 1º sai pelo teto do gancho) ou "travou"
 * (nada chega nem sai dentro da rede de proteção).
 *
 * Os prazos aqui não decidem nada: o teto do gancho (D26_PAUSA_TETO) só serve
 * para um bug não pendurar o servidor, e a rede do teste só para um travamento
 * real. Com o servidor saudável, o resultado sai assim que o 2º pedido chega, na
 * velocidade que a máquina der.
 */

teste('paralelo portão: 30 pedidos de app com a mesma sessão, mais de um no ponto de pausa ao mesmo tempo (sem serialização)', function (): void {
    // Teto do gancho (60 s) bem acima do normal (ms) e abaixo da rede do teste (120 s): se a leitura
    // serializar, o gancho solta o 1º pedido antes de o teste desistir, e o teste diz "serializado".
    $a = Ambiente::novo(['workers' => 8, 'pausaTeto' => 60]);
    mkdir($a->app . '/atual/assets', 0700, true);
    file_put_contents($a->app . '/atual/index.html', '<!doctype html><p>CONTEUDO-SINTETICO-APP</p>');
    file_put_contents($a->app . '/atual/assets/app.js', 'var x = 1;');
    file_put_contents($a->app . '/atual/manifesto.json', json_encode([
        'versao' => 'teste',
        'arquivos' => ['assets/app.js' => ['tipo' => 'text/javascript; charset=utf-8']],
    ], JSON_THROW_ON_ERROR));
    $c = $a->entrar();
    $cookie = [];
    foreach ($c->cookies as $nome => $valor) {
        $cookie[] = "$nome=$valor";
    }

    $arq = $a->priv . '/pausado-portao-depois-de-ler';
    $saiu = $a->priv . '/saiu-portao-depois-de-ler';
    $marcador = $a->priv . '/pausa-portao-depois-de-ler';
    $redeSegundos = 120.0;

    file_put_contents($marcador, '*');
    $m = curl_multi_init();
    $hs = [];
    $ativos = 0;
    $adicionar = static function () use ($c, $cookie, $m, &$hs): void {
        $h = curl_init($c->origem() . '/assets/app.js');
        curl_setopt_array($h, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => ['Cookie: ' . implode('; ', $cookie), 'Connection: close'],
        ]);
        curl_multi_add_handle($m, $h);
        $hs[] = $h;
    };
    $contar = static function (string $caminho): int {
        clearstatcache(true, $caminho);
        return is_file($caminho) ? count(file($caminho, FILE_IGNORE_NEW_LINES) ?: []) : 0;
    };
    // Bombeia os pedidos até $ate() ser verdadeiro, ou até todos terminarem, ou até a rede estourar.
    $esperar = static function (callable $ate) use ($m, &$ativos, $redeSegundos): bool {
        $limite = microtime(true) + $redeSegundos;
        do {
            curl_multi_exec($m, $ativos);
            if ($ate()) {
                return true;
            }
            if ($ativos === 0) {
                return false;
            }
            curl_multi_select($m, 0.05);
        } while (microtime(true) < $limite);
        return false;
    };

    // Fase 1: um pedido chega ao ponto e fica parado (segura a trava, se houver).
    $adicionar();
    $umChegou = $esperar(static fn(): bool => $contar($arq) >= 1 || $contar($saiu) >= 1);
    verdadeiro($umChegou && $contar($arq) >= 1, 'travou: nenhum pedido chegou ao ponto de pausa dentro da rede de ' . (int) $redeSegundos . ' s');

    // Fase 2: os outros 29 entram com o primeiro já parado. Sem trava, todos chegam ao ponto juntos.
    for ($i = 1; $i < 30; $i++) {
        $adicionar();
    }
    $esperar(static fn(): bool => $contar($arq) >= 2 || $contar($saiu) >= 1);
    // Ordem fixa: lê as chegadas ANTES das saídas. Se ao menos 2 chegaram e nenhuma saiu até a leitura
    // das saídas, todos os que chegaram estavam parados ao mesmo tempo (ninguém tinha sido solto).
    $chegadas = $contar($arq);
    $saidas = $contar($saiu);

    unlink($marcador);
    do {
        curl_multi_exec($m, $ativos);
        if ($ativos > 0) {
            curl_multi_select($m, 0.2);
        }
    } while ($ativos > 0);

    if ($saidas >= 1) {
        falhar("serializado: um pedido saiu do ponto de pausa antes de o 2º chegar (chegadas=$chegadas, saídas=$saidas); com trava de sessão, o ponto só recebe um pedido por vez");
    }
    if ($chegadas < 2) {
        falhar("travou: em " . (int) $redeSegundos . " s só $chegadas pedido(s) chegaram ao ponto de pausa e nenhum saiu (rede de proteção, não serialização)");
    }

    foreach ($hs as $i => $h) {
        igual(200, (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE), "pedido $i: status");
        curl_multi_remove_handle($m, $h);
        curl_close($h);
    }
    curl_multi_close($m);
});
