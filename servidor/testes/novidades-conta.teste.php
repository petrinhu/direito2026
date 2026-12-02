<?php
declare(strict_types=1);

require_once __DIR__ . '/apoio/nucleo.php';
require_once RAIZ_REPO . '/public/api/nucleo/novidades.php';

/** Classe do erro que a validação da conta lança, ou null se a conta passa. */
function novidadesErroValidar(array $conta): ?string
{
    try {
        d26_conta_validar($conta);
        return null;
    } catch (Throwable $e) {
        return $e::class;
    }
}

/** Privado com duas contas (ana, bia) já criadas; devolve [priv, ana, bia] lidas da listagem. */
function novidadesDoisUsuarios(): array
{
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    igual('ok', d26_contas_criar($priv, 'ana', 'hash-a', false));
    igual('ok', d26_contas_criar($priv, 'bia', 'hash-b', false));
    d26_novidades_chave_criar($priv);
    [$ana, $bia] = d26_contas_listar($priv);
    return [$priv, $ana, $bia];
}

teste('EMN-F1 novidades: conta antiga, sem os campos novos, passa na validação e vale ligada', function (): void {
    $conta = d26_conta_nova('ana', 'hash-ana', false);
    igual(null, novidadesErroValidar($conta), 'conta sem avisoNovidades nem avisoPerguntadoEm passa');
    igual(true, d26_conta_publica($conta)['avisoNovidades'] ?? 'AUSENTE', 'ausente vale ligado na listagem');
}, false);

teste('EMN-F1 novidades: avisoNovidades ou avisoPerguntadoEm malformado é D26Indisponivel, como os outros campos', function (): void {
    foreach ([1, 'true', null] as $ruim) {
        $conta = d26_conta_nova('ana', 'hash-ana', false);
        $conta['avisoNovidades'] = $ruim;
        igual(D26Indisponivel::class, novidadesErroValidar($conta), 'avisoNovidades = ' . var_export($ruim, true));
    }
    foreach ([123, true] as $ruim) {
        $conta = d26_conta_nova('ana', 'hash-ana', false);
        $conta['avisoPerguntadoEm'] = $ruim;
        igual(D26Indisponivel::class, novidadesErroValidar($conta), 'avisoPerguntadoEm = ' . var_export($ruim, true));
    }
    $ok = d26_conta_nova('ana', 'hash-ana', false);
    $ok['avisoNovidades'] = false;
    $ok['avisoPerguntadoEm'] = '2026-12-01T10:00:00-03:00';
    igual(null, novidadesErroValidar($ok), 'tipos certos (bool e string) passam');
}, false);

teste('EMN-F1 novidades: o token é estável entre chamadas e só vale para o próprio uid', function (): void {
    [$priv, $ana, $bia] = novidadesDoisUsuarios();
    $t1 = d26_novidades_token($priv, $ana);
    igual($t1, d26_novidades_token($priv, $ana), 'o mesmo uid dá o mesmo token entre chamadas');
    verdadeiro(is_string($t1) && $t1 !== '', 'o token existe para conta com uid');
    verdadeiro(d26_novidades_token_confere($priv, $ana['uid'], $t1), 'o token vale para o dono');
    verdadeiro(!d26_novidades_token_confere($priv, $bia['uid'], $t1), 'token de outro uid é recusado');
    $adulterado = substr($t1, 0, -1) . ($t1[-1] === '0' ? '1' : '0');
    verdadeiro(!d26_novidades_token_confere($priv, $ana['uid'], $adulterado), 'token adulterado é recusado');
    verdadeiro(!d26_novidades_token_confere($priv, $ana['uid'], strtoupper($t1)), 'token em maiúsculas é recusado');
    verdadeiro(!d26_novidades_token_confere($priv, $ana['uid'], $t1 . "\n"), 'token com quebra de linha no fim é recusado');
    verdadeiro(!d26_novidades_token_confere($priv, $ana['uid'], ''), 'token vazio é recusado');
    verdadeiro(!d26_novidades_token_confere($priv, $ana['uid'], ['x']), 'token que não é string é recusado');
}, false);

teste('EMN-F1 novidades: conta sem uid não gera token', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $conta = d26_conta_nova('ana', 'hash-ana', false);
    unset($conta['uid']);
    igual(null, d26_novidades_token($priv, $conta), 'sem uid não há o que derivar');
}, false);

teste('EMN-F1 novidades: girar a chave invalida todos os tokens já enviados', function (): void {
    [$priv, $ana] = novidadesDoisUsuarios();
    $antiga = d26_novidades_chave_criar($priv);
    $t1 = d26_novidades_token($priv, $ana);
    verdadeiro(d26_novidades_token_confere($priv, $ana['uid'], $t1), 'antes de girar, o token vale');
    $nova = d26_novidades_girar_chave($priv);
    verdadeiro($nova !== $antiga, 'a chave girada é outra');
    verdadeiro(!d26_novidades_token_confere($priv, $ana['uid'], $t1), 'depois de girar, o token antigo não vale');
    $t2 = d26_novidades_token($priv, $ana);
    verdadeiro($t2 !== $t1 && d26_novidades_token_confere($priv, $ana['uid'], $t2), 'o token novo vale e é outro');
}, false);

teste('EMN-F1 novidades: o token nunca aparece na listagem da conta nem no arquivo de contas', function (): void {
    [$priv, $ana] = novidadesDoisUsuarios();
    $t = d26_novidades_token($priv, $ana);
    verdadeiro(is_string($t), 'token gerado');
    naoContem($t, json_encode(d26_conta_publica($ana), JSON_THROW_ON_ERROR), 'a listagem pública não tem o token');
    naoContem($t, json_encode(d26_contas_listar($priv), JSON_THROW_ON_ERROR), 'a listagem de contas não tem o token');
    naoContem($t, (string) file_get_contents($priv . '/usuarios.json'), 'o arquivo de contas não guarda o token');
    verdadeiro(!array_key_exists('token', d26_conta_publica($ana)), 'a listagem pública não tem campo token');
}, false);

teste('EMN-F1 novidades: o arquivo da chave nasce com modo 600 e é criado só uma vez', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $k = d26_novidades_chave_criar($priv);
    clearstatcache();
    igual(0600, fileperms($priv . '/novidades.chave') & 0777, 'a chave nasce com modo 600');
    igual($k, d26_novidades_chave($priv), 'a leitura devolve a mesma chave, sem regerar');
    verdadeiro(preg_match('/^[0-9a-f]{64}$/D', $k) === 1, 'a chave tem 64 hex');
}, false);

teste('EMN-F1 novidades: ler a chave nunca a cria: ausente é D26Indisponivel e o arquivo não nasce (I1)', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    try {
        d26_novidades_chave($priv);
        falhar('chave ausente devia lançar D26Indisponivel na leitura');
    } catch (D26Indisponivel) {
        // esperado
    }
    verdadeiro(!is_file($priv . '/novidades.chave'), 'a leitura não criou a chave');
}, false);

teste('EMN-F1 novidades: a criação explícita cria uma vez e é idempotente (I1)', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    $k = d26_novidades_chave_criar($priv);
    igual($k, d26_novidades_chave_criar($priv), 'criar de novo devolve a mesma chave');
    igual($k, d26_novidades_chave($priv), 'a leitura devolve a chave criada');
}, false);

teste('EMN-F1 novidades: chave corrompida é D26Indisponivel e nunca é regenerada', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    file_put_contents($priv . '/novidades.chave', 'curta');
    try {
        d26_novidades_chave($priv);
        falhar('chave corrompida devia lançar D26Indisponivel');
    } catch (D26Indisponivel) {
        // esperado
    }
    igual('curta', file_get_contents($priv . '/novidades.chave'), 'o arquivo corrompido fica como está');
}, false);

teste('EMN-F1 novidades: chave geral ausente, corrompida ou não-true vale desligada', function (): void {
    $priv = dirTemporario() . '/privado';
    mkdir($priv, 0700, true);
    igual(false, d26_novidades_geral_ligada($priv), 'ausente vale desligada');
    file_put_contents($priv . '/avisos-novidades.json', '{ruim');
    igual(false, d26_novidades_geral_ligada($priv), 'JSON corrompido vale desligada');
    file_put_contents($priv . '/avisos-novidades.json', json_encode(['ligado' => 1]));
    igual(false, d26_novidades_geral_ligada($priv), '1 não é true');
    file_put_contents($priv . '/avisos-novidades.json', json_encode(['ligado' => 'true']));
    igual(false, d26_novidades_geral_ligada($priv), '"true" não é true');
    file_put_contents($priv . '/avisos-novidades.json', json_encode(['ligado' => true]));
    igual(true, d26_novidades_geral_ligada($priv), 'só true liga');
}, false);

teste('EMN-F1 novidades: a preferência muda só a conta indicada, sem regravar as outras', function (): void {
    [$priv, $ana, $bia] = novidadesDoisUsuarios();
    igual('ok', d26_novidades_preferencia($priv, 'ana', false, 'conta'));
    $contas = d26_contas_listar($priv);
    igual(false, $contas[0]['avisoNovidades'] ?? 'AUSENTE', 'ana saiu');
    igual($bia, $contas[1], 'bia fica exatamente como estava');
    igual('nao-encontrado', d26_novidades_preferencia($priv, 'ninguem', true, 'conta'), 'login inexistente não cria conta');
}, false);

teste('EMN-F1b novidades: avisoMudanca malformado é D26Indisponivel; caminho fora da lista também', function (): void {
    foreach ([null, 'ontem', ['em' => '2026-12-01T10:00:00-03:00']] as $ruim) {
        $conta = d26_conta_nova('ana', 'hash-ana', false);
        $conta['avisoMudanca'] = $ruim;
        igual(D26Indisponivel::class, novidadesErroValidar($conta), 'avisoMudanca = ' . var_export($ruim, true));
    }
    foreach (['link', 'conta', 'pergunta', 'painel'] as $ok) {
        $conta = d26_conta_nova('ana', 'hash-ana', false);
        $conta['avisoMudanca'] = ['em' => '2026-12-01T10:00:00-03:00', 'caminho' => $ok];
        igual(null, novidadesErroValidar($conta), "caminho {$ok} passa");
    }
    $conta = d26_conta_nova('ana', 'hash-ana', false);
    $conta['avisoMudanca'] = ['em' => '2026-12-01T10:00:00-03:00', 'caminho' => 'chefe'];
    igual(D26Indisponivel::class, novidadesErroValidar($conta), 'caminho desconhecido');
}, false);

teste('EMN-F1b novidades: a preferência grava avisoMudanca com a data e o caminho da mudança', function (): void {
    [$priv, $ana] = novidadesDoisUsuarios();
    igual('ok', d26_novidades_preferencia($priv, 'ana', false, 'link'));
    $conta = d26_contas_buscar($priv, 'ana');
    igual('link', $conta['avisoMudanca']['caminho'] ?? 'AUSENTE', 'caminho gravado');
    verdadeiro(is_string($conta['avisoMudanca']['em'] ?? null), 'data gravada em ISO');
    igual(false, $conta['avisoNovidades'] ?? 'AUSENTE', 'a preferência continua gravada');
}, false);
