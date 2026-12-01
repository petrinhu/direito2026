<?php
declare(strict_types=1);

require_once __DIR__ . '/cli-apoio.php';

/**
 * Caracterização da regra do último admin ativo (LU-F2.7-N2). Fixa o comportamento
 * ATUAL das duas portas, o CLI (servidor/cli/apoio/admin.php) e d26_admin_agir (API),
 * e tem de passar antes e depois da unificação: mesma saída, mesmo código de saída,
 * mesmo arquivo gravado (ou não gravado) em cada caso.
 */

const ULTIMO_ADMIN_MSG_DEFINIR = "definir-admin: esta ação deixaria o sistema sem nenhum administrador ativo; nada foi alterado\n";
const ULTIMO_ADMIN_MSG_REMOVER = "remover-conta: esta ação deixaria o sistema sem nenhum administrador ativo; promova outro admin com definir-admin.php antes; nada foi alterado\n";

// ---- CLI ------------------------------------------------------------------------------------

teste('ultimo-admin: CLI definir-admin <único> 0 recusa com saída 1, mensagem literal e arquivo byte a byte igual', function (): void {
    [$dir, $priv] = cliPrivComContas(['petrus' => ['admin' => true], 'ana' => ['admin' => false]]);
    $bytes = (string) file_get_contents($priv . '/usuarios.json');
    [$rc, $out, $err] = rodarCliScript('definir-admin.php', [$priv, 'petrus', '0'], '');
    igual(1, $rc, 'código de saída');
    igual(ULTIMO_ADMIN_MSG_DEFINIR, $err, 'stderr literal');
    igual('', $out, 'nada no stdout');
    igual($bytes, (string) file_get_contents($priv . '/usuarios.json'), 'arquivo intacto');
    apagarArvore($dir);
}, false);

teste('ultimo-admin: CLI remover-conta <único> recusa com saída 1, mensagem literal e arquivo byte a byte igual', function (): void {
    [$dir, $priv] = cliPrivComContas(['petrus' => ['admin' => true], 'ana' => ['admin' => false]]);
    $bytes = (string) file_get_contents($priv . '/usuarios.json');
    [$rc, $out, $err] = rodarCliScript('remover-conta.php', [$priv, 'petrus'], '');
    igual(1, $rc, 'código de saída');
    igual(ULTIMO_ADMIN_MSG_REMOVER, $err, 'stderr literal');
    igual('', $out, 'nada no stdout');
    igual($bytes, (string) file_get_contents($priv . '/usuarios.json'), 'arquivo intacto');
    apagarArvore($dir);
}, false);

teste('ultimo-admin: CLI remover-conta de admin que não é o último sai 0, com a saída de hoje, e só some a conta removida', function (): void {
    [$dir, $priv] = cliPrivComContas(['petrus' => ['admin' => true], 'ana' => ['admin' => true], 'bia' => ['admin' => false]]);
    $antes = cliContasPorLogin($priv);
    [$rc, $out, $err] = rodarCliScript('remover-conta.php', [$priv, 'ana'], '');
    igual(0, $rc, "saída: $out $err");
    igual("Conta removida: ana.\n", $out, 'stdout literal');
    igual('', $err, 'sem stderr');
    $depois = cliContasPorLogin($priv);
    igual(['petrus', 'bia'], array_keys($depois), 'só ana saiu');
    igual($antes['petrus'], $depois['petrus'], 'petrus intacto');
    apagarArvore($dir);
}, false);

teste('ultimo-admin: CLI definir-admin <login> 0 de admin que não é o último sai 0, com a saída de hoje', function (): void {
    [$dir, $priv] = cliPrivComContas(['petrus' => ['admin' => true], 'ana' => ['admin' => true]]);
    [$rc, $out, $err] = rodarCliScript('definir-admin.php', [$priv, 'petrus', '0'], '');
    igual(0, $rc, "saída: $out $err");
    igual("Papel de admin de petrus: 0.\n", $out, 'stdout literal');
    igual('', $err, 'sem stderr');
    $d = cliContasPorLogin($priv);
    igual([false, true], [$d['petrus']['admin'], $d['ana']['admin']], 'só petrus deixou de ser admin');
    apagarArvore($dir);
}, false);

teste('ultimo-admin: CLI sem nenhum admin ativo na base não recusa nada (saída 0, como hoje)', function (): void {
    [$dir, $priv] = cliPrivComContas(['petrus' => ['admin' => true, 'ativo' => false], 'ana' => ['admin' => false]]);
    $antes = cliContasPorLogin($priv);
    [$rc, $out, $err] = rodarCliScript('remover-conta.php', [$priv, 'ana'], '');
    igual(0, $rc, "remover-conta com a base sem admin ativo: $out $err");
    igual("Conta removida: ana.\n", $out, 'stdout literal');
    igual(['petrus'], array_keys(cliContasPorLogin($priv)), 'ana saiu, o admin inativo fica');
    igual($antes['petrus'], cliContasPorLogin($priv)['petrus'], 'admin inativo intacto');
    apagarArvore($dir);

    [$dir2, $priv2] = cliPrivComContas(['petrus' => ['admin' => true, 'ativo' => false], 'ana' => ['admin' => false]]);
    [$rc2, $out2, $err2] = rodarCliScript('definir-admin.php', [$priv2, 'ana', '0'], '');
    igual(0, $rc2, "definir-admin 0 de comum com a base sem admin ativo: $out2 $err2");
    igual("Papel de admin de ana: 0.\n", $out2, 'stdout literal');
    apagarArvore($dir2);
}, false);

// ---- API: d26_admin_agir (a porta que usuarios.php chama) ----------------------------------

teste('ultimo-admin: d26_admin_agir desativar ou excluir o único admin ativo devolve ultimo-admin e não grava', function (): void {
    [$dir, $priv] = cliPrivComContas(['chefe' => ['admin' => true], 'ana' => ['admin' => false]]);
    $ator = d26_contas_buscar($priv, 'chefe');
    $bytes = (string) file_get_contents($priv . '/usuarios.json');
    igual('ultimo-admin', d26_admin_agir($priv, $ator, 'desativar', 'chefe'), 'desativar');
    igual('ultimo-admin', d26_admin_agir($priv, $ator, 'excluir', 'chefe'), 'excluir');
    igual($bytes, (string) file_get_contents($priv . '/usuarios.json'), 'arquivo intacto');
    apagarArvore($dir);
}, false);

teste('ultimo-admin: d26_admin_agir desativar ou excluir outro admin, com o ator ainda ativo, devolve ok e grava', function (): void {
    [$dir, $priv] = cliPrivComContas(['chefe' => ['admin' => true], 'ana' => ['admin' => true]]);
    $ator = d26_contas_buscar($priv, 'chefe');
    igual('ok', d26_admin_agir($priv, $ator, 'desativar', 'ana'), 'desativar o outro admin');
    $d = cliContasPorLogin($priv);
    igual([true, false], [$d['chefe']['ativo'], $d['ana']['ativo']], 'ana inativa, chefe ativo');
    igual('ok', d26_admin_agir($priv, $ator, 'excluir', 'ana'), 'excluir o outro admin (já inativo)');
    igual(['chefe'], array_keys(cliContasPorLogin($priv)), 'só ana saiu');
    apagarArvore($dir);
}, false);

teste('ultimo-admin: d26_admin_agir desativar o próprio ator com outro admin ativo devolve ok (a recusa 409 si-mesmo é do HTTP, antes)', function (): void {
    [$dir, $priv] = cliPrivComContas(['chefe' => ['admin' => true], 'ana' => ['admin' => true]]);
    $ator = d26_contas_buscar($priv, 'chefe');
    igual('ok', d26_admin_agir($priv, $ator, 'desativar', 'chefe'), 'a função só olha a regra do último admin');
    apagarArvore($dir);
}, false);

teste('ultimo-admin: d26_admin_agir com ator que não é admin ativo devolve ator-invalido antes da regra do último', function (): void {
    [$dir, $priv] = cliPrivComContas(['chefe' => ['admin' => true], 'ana' => ['admin' => false]]);
    $ana = d26_contas_buscar($priv, 'ana');
    $bytes = (string) file_get_contents($priv . '/usuarios.json');
    igual('ator-invalido', d26_admin_agir($priv, $ana, 'desativar', 'chefe'), 'ator comum');
    igual($bytes, (string) file_get_contents($priv . '/usuarios.json'), 'arquivo intacto');
    apagarArvore($dir);
}, false);

// ---- HTTP: o que usuarios.php devolve antes de chegar à regra ---------------------------------

teste('ultimo-admin (HTTP): o admin que desativa a própria conta recebe 409 si-mesmo e nada é gravado', function (): void {
    $a = Ambiente::novo();
    $c = $a->entrar();
    $antes = $a->lerUsuarios();
    $r = $c->post('/api/usuarios.php', ['acao' => 'desativar', 'usuario' => Ambiente::LOGIN_ADMIN]);
    igual(409, $r->status, 'status');
    igual('si-mesmo', $r->json()['erro'] ?? null, 'código de erro');
    igual($antes, $a->lerUsuarios(), 'nada gravado');
});
