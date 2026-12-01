<?php
declare(strict_types=1);

require_once __DIR__ . '/apoio/nucleo.php';

/**
 * Regra do último admin num lugar só (LU-F2.7-N2). A função d26_deixaria_sem_admin, no
 * núcleo (public/api/nucleo/contas.php), é a única que decide. O CLI (servidor/cli/apoio/admin.php)
 * e d26_admin_agir chamam essa função. O teste prova dois pontos: a tabela de casos da função, e que
 * as duas portas a chamam (e que não sobra cópia da regra). Se alguém reinlinar a regra numa porta,
 * a contagem de chamadas cai e o teste fica vermelho.
 */

/** Conta, sem comentário nem texto, quantas vezes um identificador aparece no código PHP de um arquivo. */
function ultimoAdminContarIdentificador(string $arquivo, string $nome): int
{
    $n = 0;
    foreach (token_get_all((string) file_get_contents($arquivo)) as $token) {
        if (is_array($token) && $token[0] === T_STRING && $token[1] === $nome) {
            $n++;
        }
    }
    return $n;
}

/** @return array<string, mixed> */
function ultimoAdminConta(string $login, bool $admin, bool $ativo): array
{
    return ['usuario' => $login, 'admin' => $admin, 'ativo' => $ativo];
}

teste('ultimo-admin (única): d26_deixaria_sem_admin decide pela transição (havia admin ativo e deixa de haver)', function (): void {
    $casos = [
        'único admin ativo sai do sistema' => [
            [ultimoAdminConta('chefe', true, true), ultimoAdminConta('ana', false, true)],
            [ultimoAdminConta('ana', false, true)],
            true,
        ],
        'único admin ativo fica inativo' => [
            [ultimoAdminConta('chefe', true, true), ultimoAdminConta('ana', false, true)],
            [ultimoAdminConta('chefe', true, false), ultimoAdminConta('ana', false, true)],
            true,
        ],
        'admin ativo sai, mas outro admin ativo sobra' => [
            [ultimoAdminConta('chefe', true, true), ultimoAdminConta('ana', true, true)],
            [ultimoAdminConta('ana', true, true)],
            false,
        ],
        'base sem admin ativo: nada a recusar' => [
            [ultimoAdminConta('chefe', true, false), ultimoAdminConta('ana', false, true)],
            [ultimoAdminConta('ana', false, true)],
            false,
        ],
        'ação que não tira admin: nada a recusar' => [
            [ultimoAdminConta('chefe', true, true), ultimoAdminConta('ana', false, true)],
            [ultimoAdminConta('chefe', true, true), ultimoAdminConta('ana', true, true)],
            false,
        ],
    ];
    foreach ($casos as $nome => [$antes, $depois, $esperado]) {
        igual($esperado, d26_deixaria_sem_admin($antes, $depois), $nome);
    }
}, false);

teste('ultimo-admin (única): o núcleo define a regra uma vez, e as duas portas a chamam (nenhuma cópia sobra)', function (): void {
    $contas = RAIZ_REPO . '/public/api/nucleo/contas.php';
    $admin = RAIZ_REPO . '/servidor/cli/apoio/admin.php';

    igual(2, ultimoAdminContarIdentificador($contas, 'd26_deixaria_sem_admin'), 'contas.php: uma definição e uma chamada (d26_admin_agir)');
    igual(2, ultimoAdminContarIdentificador($admin, 'd26_deixaria_sem_admin'), 'admin.php: uma chamada em definir e uma em remover');
    igual(0, ultimoAdminContarIdentificador($admin, 'd26_admin_cli_admin_ativo'), 'a cópia antiga do CLI não existe mais');

    $fonte = (string) file_get_contents($contas);
    $inicio = strpos($fonte, 'function d26_admin_agir(');
    $fim = strpos($fonte, 'function d26_contas_pedido_achar(');
    verdadeiro($inicio !== false && $fim !== false && $fim > $inicio, 'localiza o corpo de d26_admin_agir');
    verdadeiro(str_contains(substr($fonte, $inicio, $fim - $inicio), 'd26_deixaria_sem_admin('), 'd26_admin_agir chama a função do núcleo');
});
