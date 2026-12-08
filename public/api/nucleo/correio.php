<?php
declare(strict_types=1);

if (!defined('D26_API')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/respostas.php'; // d26_log_erro_em: o envio grava a etapa e o código no erros.log

/**
 * Cliente SMTP mínimo do envio de e-mail (EM-B2, plano-sessao-unica.md 8.1.6 e 8.1.8).
 *
 * Sem biblioteca: decisão do orquestrador (R15, a ratificar), para não instalar nada (L-51). Usa só
 * stream_socket_client, quoted_printable_encode, base64_encode e a extensão openssl (K2).
 *
 * Invariantes:
 *  - Antes de qualquer conexão, o envio está validado: cabeçalhos sem CR, LF ou NUL, destinatário em
 *    ASCII, assunto em UTF-8 com até D26_SMTP_ASSUNTO_MAX bytes, em encoded-words dobradas (RFC 2047), corpo sem NUL, senha lida.
 *  - Produção fala só TLS verificado com smtp.hostinger.com (sem self-signed, sem texto puro, sem a porta
 *    587). Texto puro existe só para destino de teste em 127.0.0.1 com porta (d26_correio_transporte_permitido):
 *    sob cli-server com D26_SMTP_TESTE, ou pela opção --destino do CLI conferir-smtp.
 *  - O login e a senha saem só no AUTH, e chegam às funções por closure, nunca como string. O login mora em
 *    smtp.usuario, ao lado de smtp.senha, e tem as mesmas regras de forma. Erro, log e saída não levam login,
 *    senha, texto do servidor nem endereço (TE3). Exceção inesperada vira a etapa interno, sem causa anexada.
 *  - Toda leitura, escrita e o handshake TLS têm prazo, e o envio inteiro tem prazo total.
 *
 * Pior caso: o envio inteiro tem D26_SMTP_PRAZO_TOTAL_S (20 s), contados ANTES do connect (plano 8.1.4). O connect
 * espera no máximo D26_SMTP_PRAZO_LEITURA_S (10 s), dentro desse total, e o handshake, as leituras e as escritas
 * usam o que sobra. Logo, 20 s no total, sem somar o connect por fora.
 */

const D26_SMTP_SENHA_ARQUIVO = 'smtp.senha';
const D26_SMTP_SENHA_MAX = 256;
const D26_SMTP_LOGIN_ARQUIVO = 'smtp.usuario';
const D26_SMTP_LOGIN_MIN = 3;
const D26_SMTP_LOGIN_MAX = 254;
/**
 * Teto do assunto, em bytes (BL-B2, decisão do orquestrador, opção 1). Medido com PHP: o maior assunto que o produto
 * manda é o A2 com login de 32 caracteres, "Conta " + login + " bloqueada por uso simultâneo", com 68 bytes. O teto de
 * 160 deixa folga e cabe em até quatro palavras de 45 bytes. Acima disso, recusa como cabecalho.
 */
const D26_SMTP_ASSUNTO_MAX = 160;
/**
 * Bytes de texto por encoded-word RFC 2047 (UTF-8, B): 45 bytes viram 60 caracteres de base64; com "=?UTF-8?B?" (10) e
 * "?=" (2) a palavra tem 72 caracteres, no máximo 75. O corte nunca parte um caractere (d26_correio_partes_assunto).
 */
const D26_SMTP_PALAVRA_BYTES = 45;
const D26_SMTP_CORPO_MAX = 65536;
const D26_SMTP_LINHA_MAX = 1024;
const D26_SMTP_RESPOSTA_LINHAS_MAX = 100;
const D26_SMTP_TLS_METODO = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

/**
 * Falha de envio. `etapa` diz onde parou: alvo, smtp-usuario, smtp-senha, cabecalho, aviso, destino, corpo (antes de conectar);
 * conexao, tls, auth, remetente, destinatario, dados (depois); interno (exceção inesperada, sem detalhe).
 * `codigo` é o código de 3 dígitos do servidor, quando houve resposta. A mensagem leva só a etapa e o
 * código: o texto do servidor nunca entra aqui.
 */
final class D26EnvioFalhou extends RuntimeException
{
    public function __construct(public readonly string $etapa, public readonly ?int $codigo = null)
    {
        parent::__construct('envio falhou na etapa ' . $etapa . ($codigo === null ? '' : ' (código ' . $codigo . ')'));
    }
}

/**
 * Destino da conexão. Função pura, para o teste conferir sem rede. Fora do cli-server, é sempre produção,
 * e D26_SMTP_TESTE é ignorado (H3). Sob cli-server, só tcp://127.0.0.1:<porta> passa; sem ele, recusa.
 *
 * @return array{endereco: string, tls: bool}
 */
function d26_correio_alvo(string $sapi, ?string $envTeste): array
{
    if ($sapi !== 'cli-server') {
        return ['endereco' => 'tcp://' . D26_SMTP_HOST . ':' . D26_SMTP_PORTA, 'tls' => true];
    }
    $loopback = d26_correio_loopback($envTeste);
    if ($loopback === null) {
        throw new D26EnvioFalhou('alvo');
    }
    return ['endereco' => $loopback, 'tls' => false];
}

/** Aceita só tcp://127.0.0.1:<porta>. Qualquer outro valor é recusado: a senha nunca sai da máquina. */
function d26_correio_loopback(?string $valor): ?string
{
    if ($valor === null || preg_match('#^tcp://127\.0\.0\.1:([1-9][0-9]{0,4})$#D', $valor, $m) !== 1) {
        return null;
    }
    return (int) $m[1] <= 65535 ? $valor : null;
}

/**
 * Sem TLS, o transporte só existe para o SMTP falso em loopback (tcp://127.0.0.1:<porta>): AUTH em texto
 * puro para qualquer outro endereço é recusado antes de a rede ser tocada. Com TLS, vale o alvo dado.
 *
 * @param array{endereco: string, tls: bool} $alvo
 */
function d26_correio_transporte_permitido(array $alvo): bool
{
    return $alvo['tls'] || d26_correio_loopback($alvo['endereco']) !== null;
}

/**
 * Contexto TLS de produção (plano 8.1.6): certificado verificado contra o nome do servidor, sem self-signed,
 * só TLS 1.2 ou 1.3.
 *
 * @return array{ssl: array<string, mixed>}
 */
function d26_correio_contexto_tls(): array
{
    return ['ssl' => [
        'verify_peer' => true,
        'verify_peer_name' => true,
        'peer_name' => D26_SMTP_HOST,
        'allow_self_signed' => false,
        'SNI_enabled' => true,
        'crypto_method' => D26_SMTP_TLS_METODO,
    ]];
}

/** Destinatário em ASCII imprimível, sem espaço e sem quebra de linha no fim (\z, não $, que aceitaria o LF final). */
function d26_correio_destino_ascii(string $destino): bool
{
    return preg_match('/^[\x21-\x7E]+\z/', $destino) === 1;
}

/**
 * Domínios reservados: os de exemplo (RFC 2606), os TLDs de uso especial (RFC 6761: test, example, invalid, localhost,
 * e o local da RFC 6762 mDNS), home.arpa (RFC 8375) e onion (RFC 7686), com subdomínios.
 */
const D26_DOMINIOS_RESERVADOS = ['example.com', 'example.net', 'example.org', 'test', 'example', 'invalid', 'localhost', 'local', 'home.arpa', 'onion'];

/**
 * Pura. Diz se o destino cai num domínio reservado, para o servidor não enviar nem reservar o teto (ROBO-EMAIL-RESERVADO).
 * Normaliza: tira espaços das pontas, põe em minúsculas, pega o domínio depois do último @ e tira um ponto final.
 * Sem @ ou com domínio vazio não suprime: o validador de e-mail recusa esses casos antes.
 */
function d26_correio_destino_reservado(string $destino): bool
{
    $texto = strtolower(trim($destino));
    $arroba = strrpos($texto, '@');
    if ($arroba === false) {
        return false;
    }
    $dominio = substr($texto, $arroba + 1);
    if (str_ends_with($dominio, '.')) {
        $dominio = substr($dominio, 0, -1);
    }
    if ($dominio === '') {
        return false;
    }
    foreach (D26_DOMINIOS_RESERVADOS as $reservado) {
        if ($dominio === $reservado || str_ends_with($dominio, '.' . $reservado)) {
            return true;
        }
    }
    return false;
}

/**
 * Valida tudo o que vai ao fio antes de abrir conexão. Cabeçalho com CR, LF ou NUL é recusado aqui,
 * porque sem isso um destinatário ou um assunto abriria cabeçalho novo (injeção).
 *
 * @param array{destinatario: string, assunto: string, corpo: string} $envio
 */
function d26_correio_validar(array $envio): void
{
    foreach ([$envio['destinatario'], $envio['assunto']] as $valor) {
        if (preg_match('/[\x00-\x1F]/', $valor) === 1) {
            throw new D26EnvioFalhou('cabecalho');
        }
    }
    if (!d26_correio_destino_ascii($envio['destinatario'])
        || filter_var($envio['destinatario'], FILTER_VALIDATE_EMAIL) === false) {
        throw new D26EnvioFalhou('destino');
    }
    if ($envio['assunto'] === '' || preg_match('//u', $envio['assunto']) !== 1
        || strlen($envio['assunto']) > D26_SMTP_ASSUNTO_MAX) {
        throw new D26EnvioFalhou('cabecalho');
    }
    if (str_contains($envio['corpo'], "\0") || strlen($envio['corpo']) > D26_SMTP_CORPO_MAX) {
        throw new D26EnvioFalhou('corpo');
    }
    // Cabeçalho extra: nome só da lista fechada; valor string, sem CR, LF, NUL nem outro controle (injeção).
    foreach ($envio['cabecalhos'] ?? [] as $nome => $valor) {
        if (!in_array($nome, D26_CORREIO_CABECALHOS_EXTRAS, true) || !is_string($valor)
            || preg_match('/[\x00-\x1F\x7F]/', $valor) === 1 || $valor === '') {
            throw new D26EnvioFalhou('cabecalho');
        }
    }
}

/**
 * Lê a senha da caixa do privado. Recusa (etapa smtp-senha) se o arquivo faltar, estiver vazio, passar de
 * 256 bytes, tiver quebra de linha ou NUL, ou não for modo 600. Nunca devolve nem registra o conteúdo.
 */
function d26_correio_senha(string $priv): string
{
    $arquivo = $priv . '/' . D26_SMTP_SENHA_ARQUIVO;
    $tamanho = is_file($arquivo) ? filesize($arquivo) : false;
    if ($tamanho === false || $tamanho < 1 || $tamanho > D26_SMTP_SENHA_MAX || (fileperms($arquivo) & 0777) !== 0600) {
        throw new D26EnvioFalhou('smtp-senha');
    }
    $senha = file_get_contents($arquivo);
    if (!is_string($senha) || strlen($senha) !== $tamanho || preg_match('/[\r\n\0]/', $senha) === 1) {
        throw new D26EnvioFalhou('smtp-senha');
    }
    return $senha;
}

/**
 * Lê o login da caixa do privado (smtp.usuario), com as mesmas regras de forma da senha. Recusa (etapa smtp-usuario)
 * se o arquivo faltar, tiver menos de 3 ou mais de 254 bytes, não for modo exatamente 600, ou tiver qualquer byte
 * fora do ASCII imprimível sem espaço (isso cobre CR, LF, NUL e espaço). Não cai no remetente: sem o arquivo
 * válido, nada é enviado. Nunca devolve nem registra o conteúdo na falha.
 */
function d26_correio_usuario(string $priv): string
{
    $arquivo = $priv . '/' . D26_SMTP_LOGIN_ARQUIVO;
    $tamanho = is_file($arquivo) ? filesize($arquivo) : false;
    if ($tamanho === false || $tamanho < D26_SMTP_LOGIN_MIN || $tamanho > D26_SMTP_LOGIN_MAX
        || (fileperms($arquivo) & 0777) !== 0600) {
        throw new D26EnvioFalhou('smtp-usuario');
    }
    $usuario = file_get_contents($arquivo);
    if (!is_string($usuario) || strlen($usuario) !== $tamanho || preg_match('/^[\x21-\x7E]+\z/', $usuario) !== 1) {
        throw new D26EnvioFalhou('smtp-usuario');
    }
    return $usuario;
}

/**
 * Divide o assunto em partes de até D26_SMTP_PALAVRA_BYTES bytes, cortando só entre caracteres UTF-8 inteiros.
 * Assunto vazio ou UTF-8 inválido não chega aqui (d26_correio_validar recusa antes).
 *
 * @return list<string>
 */
function d26_correio_partes_assunto(string $assunto): array
{
    $partes = [];
    $atual = '';
    foreach (preg_split('//u', $assunto, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $caractere) {
        if ($atual !== '' && strlen($atual) + strlen($caractere) > D26_SMTP_PALAVRA_BYTES) {
            $partes[] = $atual;
            $atual = '';
        }
        $atual .= $caractere;
    }
    $partes[] = $atual;
    return $partes;
}

/**
 * Cabeçalho Subject: as partes em encoded-words RFC 2047 (UTF-8, B), dobradas com CRLF e espaço (RFC 5322, 2.2.3).
 * Assunto de até 45 bytes sai como antes: uma encoded-word só.
 */
function d26_correio_cabecalho_assunto(string $assunto): string
{
    $palavras = array_map(
        static fn (string $parte): string => '=?UTF-8?B?' . base64_encode($parte) . '?=',
        d26_correio_partes_assunto($assunto)
    );
    return 'Subject: ' . implode("\r\n ", $palavras);
}

/** Cabeçalhos extras permitidos (lista fechada): descadastro de um clique, RFC 8058. */
const D26_CORREIO_CABECALHOS_EXTRAS = ['List-Unsubscribe', 'List-Unsubscribe-Post'];

/**
 * Mensagem completa em CRLF, sem o ponto final do DATA. Texto puro em quoted-printable. Remetente exato,
 * sem nome de exibição; Message-ID aleatório no domínio do remetente; Auto-Submitted contra resposta
 * automática (RFC 3834). Cabeçalhos extras (opcionais, de D26_CORREIO_CABECALHOS_EXTRAS) vão no fim.
 *
 * @param array{destinatario: string, assunto: string, corpo: string, cabecalhos?: array<string, string>} $envio
 */
function d26_correio_montar(array $envio): string
{
    $dominio = substr((string) strrchr(D26_REMETENTE, '@'), 1);
    $corpo = str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", $envio['corpo']));
    $codificado = quoted_printable_encode($corpo);
    if (!str_ends_with($codificado, "\r\n")) {
        $codificado .= "\r\n";
    }
    $cabecalhos = [
        'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
        'From: ' . D26_REMETENTE,
        'To: ' . $envio['destinatario'],
        d26_correio_cabecalho_assunto($envio['assunto']),
        'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $dominio . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: quoted-printable',
        'Auto-Submitted: auto-generated',
    ];
    foreach ($envio['cabecalhos'] ?? [] as $nome => $valor) {
        $cabecalhos[] = $nome . ': ' . $valor;
    }
    return implode("\r\n", $cabecalhos) . "\r\n\r\n" . $codificado;
}

/** Mensagem como vai ao fio do DATA: ponto no início de linha vira dois pontos; fecha com ".". RFC 5321, 4.5.2. */
function d26_correio_fio(string $mensagem): string
{
    return (string) preg_replace('/^\./m', '..', $mensagem) . ".\r\n";
}

/**
 * Uma conversa SMTP com prazo. Cada leitura ou escrita respeita o menor entre o prazo por linha e o que
 * sobra do prazo total. Fechar é idempotente.
 */
final class D26SmtpSessao
{
    /** @var resource */
    private $sock;
    private readonly float $fim;

    /**
     * @param resource $sock
     * @param float|null $inicio instante em que o envio começou, antes do connect; sem ele, o total começa aqui
     */
    public function __construct($sock, private readonly int $prazoLeituraS, int $prazoTotalS, ?float $inicio = null)
    {
        $this->sock = $sock;
        $this->fim = ($inicio ?? microtime(true)) + $prazoTotalS;
    }

    /** Ajusta o prazo do próximo passo. Com o total esgotado, falha na etapa dada. */
    public function prazo(string $etapa): void
    {
        $restante = $this->fim - microtime(true);
        if ($restante <= 0.0) {
            throw new D26EnvioFalhou($etapa);
        }
        $segundos = min((float) $this->prazoLeituraS, $restante);
        $inteiro = (int) floor($segundos);
        stream_set_timeout($this->sock, $inteiro, max(1000, (int) (($segundos - $inteiro) * 1000000)));
    }

    /**
     * Handshake TLS com prazo. Enquanto dura, o socket é não bloqueante: o laço repete o handshake a cada
     * espera e para no menor entre o prazo de leitura e o que sobra do prazo total, contado desde o início do envio.
     * Sem isso, o handshake espera o timeout do connect (o prazo de leitura), e não o prazo total.
     */
    public function ativarTls(): void
    {
        $limite = microtime(true) + min((float) $this->prazoLeituraS, max(0.0, $this->fim - microtime(true)));
        stream_set_blocking($this->sock, false);
        while (true) {
            $resultado = @stream_socket_enable_crypto($this->sock, true, D26_SMTP_TLS_METODO);
            if ($resultado === true) {
                break;
            }
            $espera = $limite - microtime(true);
            if ($resultado === false || $espera <= 0.0) {
                throw new D26EnvioFalhou('tls');
            }
            // Retorno 0: o handshake precisa de mais bytes do peer. Espera em fatias curtas e tenta de novo.
            $segundos = min($espera, 0.05);
            $leitura = [$this->sock];
            $nulo = null;
            stream_select($leitura, $nulo, $nulo, (int) floor($segundos), (int) (($segundos - floor($segundos)) * 1000000));
        }
        stream_set_blocking($this->sock, true);
    }

    public function escrever(string $dados, string $etapa): void
    {
        $this->prazo($etapa);
        if (fwrite($this->sock, $dados) !== strlen($dados)) {
            throw new D26EnvioFalhou($etapa);
        }
    }

    /**
     * Escreve uma linha que leva o login ou a senha. O texto sai de $linha, dentro daqui, e nunca entra como argumento:
     * se a escrita falhar, o rastro traz o closure, sem o base64 do login nem da senha (que é a mesma informação).
     */
    public function escreverSigiloso(Closure $linha, string $etapa): void
    {
        $this->prazo($etapa);
        $dados = $linha();
        if (fwrite($this->sock, $dados) !== strlen($dados)) {
            throw new D26EnvioFalhou($etapa);
        }
    }

    /**
     * Lê uma resposta completa: uma linha, ou várias (`250-` até `250 `). Linha sem fim, sem código ou
     * depois do prazo falha na etapa dada, sem texto do servidor na exceção.
     *
     * @return array{int, list<string>} [código, textos das linhas]
     */
    public function resposta(string $etapa): array
    {
        $linhas = [];
        for ($i = 0; $i < D26_SMTP_RESPOSTA_LINHAS_MAX; $i++) {
            $this->prazo($etapa);
            $linha = fgets($this->sock, D26_SMTP_LINHA_MAX);
            if ($linha === false || !str_ends_with($linha, "\n")) {
                throw new D26EnvioFalhou($etapa);
            }
            if (preg_match('/^(\d{3})([ -])(.*)\r?\n$/', $linha, $m) !== 1) {
                throw new D26EnvioFalhou($etapa);
            }
            $linhas[] = $m[3];
            if ($m[2] === ' ') {
                return [(int) $m[1], $linhas];
            }
        }
        throw new D26EnvioFalhou($etapa);
    }

    /** @return list<string> textos da resposta, se o código for o esperado */
    public function esperar(string $etapa, int $codigo): array
    {
        [$recebido, $linhas] = $this->resposta($etapa);
        if ($recebido !== $codigo) {
            throw new D26EnvioFalhou($etapa, $recebido);
        }
        return $linhas;
    }

    /** QUIT, sem falhar por causa da resposta: quem chama já sabe o resultado da conversa. */
    public function sair(): void
    {
        try {
            $this->escrever("QUIT\r\n", 'conexao');
            $this->resposta('conexao');
        } catch (D26EnvioFalhou) {
            // Sem resposta ao QUIT o resultado não muda: o envio ou a conferência já estava decidido.
        }
    }

    public function fechar(): void
    {
        if (is_resource($this->sock)) {
            fclose($this->sock);
        }
    }
}

/**
 * Abre a conexão do alvo. Com TLS, o handshake usa o contexto verificado. As etapas são separadas: conexao
 * (TCP e saudação) e tls (certificado ou protocolo). Em qualquer falha, o socket é fechado. O prazo total começa
 * aqui, antes do connect, e o connect nunca passa do total.
 *
 * @param array{endereco: string, tls: bool} $alvo
 */
function d26_correio_abrir(array $alvo, int $prazoLeituraS, int $prazoTotalS): D26SmtpSessao
{
    $inicio = microtime(true);
    if (!d26_correio_transporte_permitido($alvo)) {
        throw new D26EnvioFalhou('alvo');
    }
    $contexto = stream_context_create($alvo['tls'] ? d26_correio_contexto_tls() : []);
    $sock = @stream_socket_client($alvo['endereco'], $numero, $texto, min($prazoLeituraS, $prazoTotalS), STREAM_CLIENT_CONNECT, $contexto);
    if ($sock === false) {
        throw new D26EnvioFalhou('conexao');
    }
    $sessao = new D26SmtpSessao($sock, $prazoLeituraS, $prazoTotalS, $inicio);
    try {
        if ($alvo['tls']) {
            $sessao->ativarTls();
        }
        $sessao->esperar('conexao', 220);
    } catch (Throwable $e) {
        $sessao->fechar();
        throw $e;
    }
    return $sessao;
}

/** EHLO e leitura dos mecanismos de AUTH anunciados. @return list<string> */
function d26_correio_ehlo(D26SmtpSessao $sessao): array
{
    $host = (string) parse_url(D26_ORIGEM, PHP_URL_HOST);
    $sessao->escrever('EHLO ' . $host . "\r\n", 'conexao');
    $mecanismos = [];
    foreach ($sessao->esperar('conexao', 250) as $linha) {
        if (preg_match('/^AUTH[ =](.*)$/i', $linha, $m) === 1) {
            foreach (preg_split('/\s+/', trim($m[1])) ?: [] as $nome) {
                $mecanismos[] = strtoupper($nome);
            }
        }
    }
    return $mecanismos;
}

/**
 * AUTH PLAIN quando anunciado; senão AUTH LOGIN; senão recusa (etapa auth, sem código). O login e a senha só saem aqui.
 * Recebem login e senha por closure, nunca como string: argumento de string aparece em rastro de exceção.
 *
 * @param list<string> $mecanismos
 * @param Closure(): string $usuario
 * @param Closure(): string $senha
 */
function d26_correio_autenticar(D26SmtpSessao $sessao, array $mecanismos, Closure $usuario, Closure $senha): void
{
    if (in_array('PLAIN', $mecanismos, true)) {
        $sessao->escreverSigiloso(
            static fn (): string => 'AUTH PLAIN ' . base64_encode("\0" . $usuario() . "\0" . $senha()) . "\r\n",
            'auth'
        );
        $sessao->esperar('auth', 235);
        return;
    }
    if (in_array('LOGIN', $mecanismos, true)) {
        $sessao->escrever("AUTH LOGIN\r\n", 'auth');
        $sessao->esperar('auth', 334);
        $sessao->escreverSigiloso(static fn (): string => base64_encode($usuario()) . "\r\n", 'auth');
        $sessao->esperar('auth', 334);
        $sessao->escreverSigiloso(static fn (): string => base64_encode($senha()) . "\r\n", 'auth');
        $sessao->esperar('auth', 235);
        return;
    }
    throw new D26EnvioFalhou('auth');
}

/**
 * Envia uma mensagem de texto pela caixa nao-responda. Valida e lê o login e a senha antes de conectar, fala TLS
 * verificado em produção e registra no erros.log do privado só a etapa e o código da falha.
 *
 * @param array{destinatario: string, assunto: string, corpo: string} $envio
 * @param array{endereco: string, tls: bool, prazoLeituraS?: int, prazoTotalS?: int}|null $transporte
 *        null em produção (destino pelo ambiente). Os testes passam o SMTP falso em loopback.
 */
function d26_correio_enviar(array $envio, string $priv, ?array $transporte = null): void
{
    $sessao = null;
    try {
        d26_correio_validar($envio);
        $usuario = d26_correio_usuario($priv);
        $senha = d26_correio_senha($priv);
        $login = static fn (): string => $usuario;
        $segredo = static fn (): string => $senha;
        $alvo = $transporte ?? d26_correio_alvo(PHP_SAPI, getenv('D26_SMTP_TESTE') ?: null);
        $mensagem = d26_correio_montar($envio);
        $sessao = d26_correio_abrir(
            $alvo,
            (int) ($alvo['prazoLeituraS'] ?? D26_SMTP_PRAZO_LEITURA_S),
            (int) ($alvo['prazoTotalS'] ?? D26_SMTP_PRAZO_TOTAL_S)
        );
        d26_correio_autenticar($sessao, d26_correio_ehlo($sessao), $login, $segredo);
        $sessao->escrever('MAIL FROM:<' . D26_REMETENTE . ">\r\n", 'remetente');
        $sessao->esperar('remetente', 250);
        $sessao->escrever('RCPT TO:<' . $envio['destinatario'] . ">\r\n", 'destinatario');
        $sessao->esperar('destinatario', 250);
        $sessao->escrever("DATA\r\n", 'dados');
        $sessao->esperar('dados', 354);
        $sessao->escrever(d26_correio_fio($mensagem), 'dados');
        $sessao->esperar('dados', 250);
        $sessao->sair();
    } catch (D26EnvioFalhou $e) {
        d26_log_erro_em($priv, 'envio', 'etapa=' . $e->etapa . ($e->codigo === null ? '' : ' codigo=' . $e->codigo));
        throw $e;
    } catch (Throwable) {
        // Falha inesperada: vira a etapa interno, sem a causa original (exceção anterior leva o rastro).
        d26_log_erro_em($priv, 'envio', 'etapa=interno');
        throw new D26EnvioFalhou('interno');
    } finally {
        $sessao?->fechar();
    }
}

/**
 * Conferência do SMTP da caixa, sem enviar nada: lê o login e a senha, abre (com TLS, em produção), faz EHLO e AUTH
 * e sai. Sem `$envelope`, nunca manda MAIL FROM. Com `$envelope`, depois do AUTH confere o envelope (MAIL FROM e
 * RCPT TO, os dois com o remetente) e sai com QUIT; nunca manda DATA, então nenhuma mensagem existe, e o QUIT
 * descarta a transação (sem RSET). O texto que o servidor devolve nunca é guardado: só o código e a etapa.
 * Não lança: devolve o resultado para o CLI imprimir.
 *
 * @param array{endereco: string, tls: bool} $alvo
 * @return array{tls: bool, auth: bool, remetente: bool, destinatario: bool, codigo: ?int, etapa: ?string, mecanismos: list<string>}
 */
function d26_correio_conferir(string $priv, array $alvo, bool $envelope = false): array
{
    $resultado = [
        'tls' => false, 'auth' => false, 'remetente' => false, 'destinatario' => false,
        'codigo' => null, 'etapa' => null, 'mecanismos' => [],
    ];
    $sessao = null;
    try {
        $usuario = d26_correio_usuario($priv);
        $senha = d26_correio_senha($priv);
        $login = static fn (): string => $usuario;
        $segredo = static fn (): string => $senha;
        $sessao = d26_correio_abrir($alvo, D26_SMTP_PRAZO_LEITURA_S, D26_SMTP_PRAZO_TOTAL_S);
        $resultado['tls'] = $alvo['tls'];
        $resultado['mecanismos'] = d26_correio_ehlo($sessao);
        d26_correio_autenticar($sessao, $resultado['mecanismos'], $login, $segredo);
        $resultado['auth'] = true;
        if ($envelope) {
            $sessao->escrever('MAIL FROM:<' . D26_REMETENTE . ">\r\n", 'remetente');
            $sessao->esperar('remetente', 250);
            $resultado['remetente'] = true;
            $sessao->escrever('RCPT TO:<' . D26_REMETENTE . ">\r\n", 'destinatario');
            $sessao->esperar('destinatario', 250);
            $resultado['destinatario'] = true;
        }
        $sessao->sair();
    } catch (D26EnvioFalhou $e) {
        $resultado['etapa'] = $e->etapa;
        $resultado['codigo'] = $e->codigo;
    } catch (Throwable) {
        $resultado['etapa'] = 'interno';
    } finally {
        $sessao?->fechar();
    }
    return $resultado;
}

/** Destinatário, assunto e corpo de uma mensagem: é o que d26_correio_enviar recebe. */
function d26_correio_mensagem(string $destinatario, string $assunto, string $corpo): array
{
    return ['destinatario' => $destinatario, 'assunto' => $assunto, 'corpo' => $corpo];
}

/** Assuntos ratificados pelo líder (R14). Cada um cabe numa encoded-word (até 45 bytes de texto). */
const D26_CORREIO_ASSUNTO_CONVITE = 'Crie a sua senha de acesso';
const D26_CORREIO_ASSUNTO_REDEFINICAO = 'Sua senha foi redefinida';
const D26_CORREIO_ASSUNTO_SENHA_CRIADA = 'Sua senha foi criada';
const D26_CORREIO_ASSUNTO_ESQUECI = 'Link para criar uma senha nova';

/**
 * E1, convite do criar (plano-sessao-unica.md 8.1.9, texto ratificado em R14). O link vai sozinho numa linha,
 * logo depois da frase que pede para abri-lo; abaixo dele, a frase de cópia (L2 de 19/11) e o mesmo endereço de novo.
 *
 * @return array{destinatario: string, assunto: string, corpo: string}
 */
function d26_correio_msg_convite(string $destino, string $login, string $link): array
{
    return d26_correio_mensagem($destino, D26_CORREIO_ASSUNTO_CONVITE,
        "Olá.\n\n"
        . "Foi criado um acesso para você, com o usuário {$login}.\n\n"
        . "Para criar a sua senha, abra o link abaixo. Ele vale por 48 horas e só pode ser usado uma vez.\n"
        . "{$link}\n"
        . "Se o link não funcionar, copie este código no campo de URL do seu navegador:\n"
        . "{$link}\n\n"
        . "Se você não esperava esta mensagem, pode ignorá-la.\n\n"
        . "Seu e-mail fica guardado para enviar links de acesso como este e avisos de novidades do site, e é apagado quando a conta é excluída. Se não quiser esses avisos, use o link para parar de receber que vem em cada um. Não responda a este e-mail. Se você responder, a mensagem chega a quem administra o site e é tratada só para atender ao seu pedido.\n\n"
        . "Como o site cuida dos seus dados:\n" . D26_ORIGEM . '/api/privacidade.php');
}

/** Assunto do e-mail de novidades (plano de 14/11, verbatim do líder; 45 bytes, cabe numa encoded-word). */
const D26_CORREIO_ASSUNTO_NOVIDADES = 'Temos novidades no site de resumos de direito';

/**
 * E-mail de novidades (EMN-F3, textos ratificados em /var/tmp/em-b/f0/textos.md). $dados: itens (lista de textos
 * não vazia, cada um um parágrafo), primeiroEnvio (bool), linkSair (link pessoal de descadastro, montado fora) e
 * linkAviso (?string; sem ele o bloco do aviso de privacidade some, e só fora do 1º envio). Com primeiroEnvio, o
 * corpo abre com a frase (d) e exige linkAviso (D2: aviso antes do 1º e-mail). linkSair só passa no formato exato
 * da porta de descadastro, porque entra no List-Unsubscribe. Recusa com D26EnvioFalhou ('aviso' ou 'cabecalho').
 * Todo corpo fecha com o rodapé de descadastro e traz os cabeçalhos List-Unsubscribe (RFC 8058).
 *
 * @param array{destinatario: string, itens: list<string>, primeiroEnvio: bool, linkSair: string, linkAviso: ?string} $dados
 * @return array{destinatario: string, assunto: string, corpo: string, cabecalhos: array<string, string>}
 */
function d26_correio_msg_novidades(array $dados): array
{
    if ($dados['itens'] === []) {
        throw new InvalidArgumentException('novidades sem itens');
    }
    if (!is_string($dados['linkSair'])) {
        throw new D26EnvioFalhou('cabecalho');
    }
    $formatoSair = '#^' . preg_quote(D26_ORIGEM, '#') . '/api/novidades-parar\.php\?uid=[0-9a-f]{32}&token=[0-9a-f]{32}\.[0-9a-f]{64}$#D';
    if (preg_match($formatoSair, $dados['linkSair']) !== 1) {
        throw new D26EnvioFalhou('cabecalho');
    }
    $paragrafos = [];
    if ($dados['primeiroEnvio']) {
        if (!is_string($dados['linkAviso']) || $dados['linkAviso'] === '') {
            throw new D26EnvioFalhou('aviso');
        }
        $frase = 'A partir de agora, o Caderno de Direito avisa por e-mail quando o site ganha novidades. '
            . 'Até aqui, seu e-mail era usado só para links e avisos de acesso. Se não quiser estes avisos, use o link '
            . 'para parar de receber, no fim desta mensagem: eles param na hora, sem precisar entrar no site.';
        $frase .= "\n\nComo o site cuida dos seus dados:\n" . $dados['linkAviso'];
        $paragrafos[] = $frase;
    }
    foreach ($dados['itens'] as $item) {
        $paragrafos[] = $item;
    }
    $paragrafos[] = "Veja as novidades em " . D26_ORIGEM . "/\n\n"
        . "Você recebe este aviso porque tem conta no Caderno de Direito. Para parar de receber estes avisos, abra o link abaixo e confirme. Não precisa entrar no site.\n"
        . $dados['linkSair'] . "\n\n"
        . "E-mail automático, não responda. Se você responder, a mensagem chega a quem administra o site e é tratada só para atender ao seu pedido.";
    // EMN-RODAPE: fora do 1º envio, o link da privacidade vai no fim, como bloco próprio. No 1º envio ele já está na frase (d).
    if (!$dados['primeiroEnvio'] && is_string($dados['linkAviso']) && $dados['linkAviso'] !== '') {
        $paragrafos[] = "Como o site cuida dos seus dados:\n" . $dados['linkAviso'];
    }
    return [
        'destinatario' => $dados['destinatario'],
        'assunto' => D26_CORREIO_ASSUNTO_NOVIDADES,
        'corpo' => implode("\n\n", $paragrafos),
        'cabecalhos' => [
            'List-Unsubscribe' => '<' . $dados['linkSair'] . '>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ],
    ];
}

/**
 * E3, redefinir do painel (8.1.9, texto ratificado em R14).
 *
 * @return array{destinatario: string, assunto: string, corpo: string}
 */
function d26_correio_msg_redefinicao(string $destino, string $login, string $link): array
{
    return d26_correio_mensagem($destino, D26_CORREIO_ASSUNTO_REDEFINICAO,
        "Olá.\n\n"
        . "Quem administra o site redefiniu a senha do usuário {$login}. A senha antiga parou de valer.\n\n"
        . "Para criar a senha nova, abra o link abaixo. Ele vale por 48 horas e só pode ser usado uma vez.\n"
        . "{$link}\n"
        . "Se o link não funcionar, copie este código no campo de URL do seu navegador:\n"
        . "{$link}\n\n"
        . "Não responda a este e-mail. Se você responder, a mensagem chega a quem administra o site e é tratada só para atender ao seu pedido.");
}

/**
 * E4, senha criada pelo link (8.1.9, texto ratificado em R14). Sem link: o aviso só existe depois da senha criada.
 *
 * @return array{destinatario: string, assunto: string, corpo: string}
 */
function d26_correio_msg_senha_criada(string $destino, string $login): array
{
    return d26_correio_mensagem($destino, D26_CORREIO_ASSUNTO_SENHA_CRIADA,
        "Olá.\n\n"
        . "A senha do usuário {$login} acabou de ser criada pelo link enviado a este e-mail.\n\n"
        . "Se não foi você, avise quem administra o site. Não responda a este e-mail. Se você responder, a mensagem chega a quem administra o site e é tratada só para atender ao seu pedido.");
}

/**
 * E2, "Esqueci a senha" (8.1.9, texto ratificado em R14; prazo de 24 h, R18). O link vai sozinho numa linha.
 *
 * @return array{destinatario: string, assunto: string, corpo: string}
 */
function d26_correio_msg_esqueci(string $destino, string $login, string $link): array
{
    return d26_correio_mensagem($destino, D26_CORREIO_ASSUNTO_ESQUECI,
        "Olá.\n\n"
        . "Pediram uma senha nova para o usuário {$login}.\n\n"
        . "Para criar a senha nova, abra o link abaixo. Ele vale por 24 horas e só pode ser usado uma vez. Até lá, a senha atual continua valendo.\n"
        . "{$link}\n"
        . "Se o link não funcionar, copie este código no campo de URL do seu navegador:\n"
        . "{$link}\n\n"
        . "Se não foi você, ignore esta mensagem: nada muda na sua conta. Não responda a este e-mail. Se você responder, a mensagem chega a quem administra o site e é tratada só para atender ao seu pedido.");
}

/**
 * Envia um aviso e devolve true se saiu. Falha vira false: d26_correio_enviar já gravou a etapa e o código no
 * erros.log, e quem chama segue com a operação (a conta existe, ou a senha já foi criada).
 *
 * @param array{destinatario: string, assunto: string, corpo: string} $mensagem
 */
function d26_correio_avisar(string $priv, array $mensagem): bool
{
    try {
        d26_correio_enviar($mensagem, $priv);
        return true;
    } catch (D26EnvioFalhou) {
        return false;
    }
}

/**
 * Termina a resposta HTTP e deixa o PHP seguir com o trabalho que vem depois (o aviso E4). Devolve true se o
 * servidor fez o término (LiteSpeed ou FastCGI). Devolve false se não há como: então o trabalho segue na mesma
 * conexão, e quem chama grava a linha envio-sincrono. Sob php -S nenhuma das duas funções existe.
 */
function d26_terminar_resposta(): bool
{
    d26_teste_sinal('termino-chamado'); // no-op em produção: prova que a chamada real aconteceu (D-1)
    if (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
        return true;
    }
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
        return true;
    }
    return false;
}

/**
 * Sequência de um pedido que responde antes de avisar (D2, EM-B3; o mesmo mecanismo do E30t do "Esqueci a senha"):
 * responde, termina a resposta, só então manda o aviso. As três etapas entram como callables para que o teste prove
 * a ordem por injeção, sem depender de tempo (TE4). Sem término (php -S), o aviso segue na mesma conexão e fica a
 * linha envio-sincrono no erros.log.
 *
 * @param callable(): void $responder monta e envia a resposta sem encerrar o script
 * @param callable(): bool $terminar d26_terminar_resposta, ou o equivalente injetado pelo teste
 * @param callable(): void $avisar envio do aviso (E4)
 */
function d26_responder_e_depois(string $priv, callable $responder, callable $terminar, callable $avisar): void
{
    $responder();
    $terminou = $terminar();
    d26_teste_sinal('termino-fim'); // no-op em produção: o término voltou antes do aviso (D-1)
    if (!$terminou) {
        d26_log_erro_em($priv, 'envio', 'envio-sincrono');
    }
    $avisar();
}

// ---- BL-B2: aviso ao líder por e-mail (plano-sessao-unica.md 9.1.5; textos R22 "Usar como estão") ----

/** Hora dos textos de aviso: dd/mm/aaaa às hh:mm no fuso de Recife (UTC-3, sem horário de verão). Só no texto. */
function d26_correio_hora_recife(int $instante): string
{
    $data = (new DateTimeImmutable('@' . $instante))->setTimezone(new DateTimeZone('America/Recife'));
    return $data->format('d/m/Y') . ' às ' . $data->format('H:i');
}

/**
 * A1 (BL-B2): a conta entrou em outro aparelho enquanto ainda estava em uso no anterior. $instante é a hora do login
 * vigente (preenchimento do BL-B2, L-07). Admin: a última frase vira "Contas de administração não são bloqueadas.".
 *
 * @return array{destinatario: string, assunto: string, corpo: string}
 */
function d26_correio_msg_uso(string $destino, string $login, int $n, bool $admin, int $instante): array
{
    $fecho = $admin ? 'Contas de administração não são bloqueadas.' : 'Na 2ª vez, a conta é bloqueada.';
    $corpo = 'A conta ' . $login . ' entrou em outro aparelho enquanto ainda estava em uso no anterior, em '
        . d26_correio_hora_recife($instante) . ' (horário de Recife). Esta é a ' . $n . 'ª vez. ' . $fecho;
    return d26_correio_mensagem($destino, 'Uso simultâneo na conta ' . $login, $corpo);
}

/**
 * A2 (BL-B2): a conta comum foi bloqueada nesta ocorrência. $instante é o bloqueado em (bloqueada.em).
 *
 * @return array{destinatario: string, assunto: string, corpo: string}
 */
function d26_correio_msg_bloqueio(string $destino, string $login, int $instante): array
{
    $corpo = 'A conta ' . $login . ' foi bloqueada em ' . d26_correio_hora_recife($instante)
        . ' (horário de Recife), na 2ª vez em que foi usada em dois aparelhos ao mesmo tempo. Todas as sessões dela caíram. '
        . 'Para liberar, use Desbloquear no painel. Se a senha pode ter vazado, use também Redefinir senha.';
    return d26_correio_mensagem($destino, 'Conta ' . $login . ' bloqueada por uso simultâneo', $corpo);
}

/** Destino do aviso: arquivo do privado, fora do repositório. Ausente ou vazio devolve null. */
function d26_aviso_destino(string $priv): ?string
{
    $arquivo = $priv . '/' . D26_AVISO_DESTINO_ARQUIVO;
    if (!is_file($arquivo)) {
        return null;
    }
    $lido = trim((string) file_get_contents($arquivo));
    return $lido === '' ? null : $lido;
}

/**
 * Reserva um envio no teto total do site (EM-SMTP-TETO-TOTAL). Quem envia chama antes de abrir o SMTP. Falha fechada:
 * se o contador não lê, não envia, e só a classe da exceção vai ao erros.log.
 */
function d26_correio_reservar_total(string $priv, int $agora): bool
{
    try {
        if (d26_limite_envio_total($priv, $agora)) {
            return true;
        }
        d26_log_erro_em($priv, 'envio', 'envio-teto-total');
        return false;
    } catch (Throwable $e) {
        d26_log_erro_em($priv, 'envio', 'envio-total-' . get_class($e));
        return false;
    }
}

/** Teto dos avisos de primeira ocorrência (A1): D26_AVISO_TETO_DIA em D26_AVISO_JANELA, chave própria (separada do teto do "Esqueci a senha" e do total). */
function d26_aviso_reservar(string $priv, int $agora): bool
{
    return d26_limite_envio_reservar($priv, d26_limite_chave_envio('aviso'), $agora,
        static fn (array $marcas, int $t): bool => d26_limite_envio_recentes($marcas, $t, D26_AVISO_JANELA) < D26_AVISO_TETO_DIA);
}

/**
 * Fila dos avisos desta requisição. 'por' guarda [privado, mensagem]; 'tirar' devolve as mensagens do privado e as
 * tira da fila; 'privs' lista os privados com aviso pendente. Estática: uma requisição, uma fila.
 *
 * @return list<mixed>
 */
function d26_aviso_fila(string $acao, string $priv = '', array $mensagem = []): array
{
    static $fila = [];
    if ($acao === 'por') {
        $fila[] = [$priv, $mensagem];
        return [];
    }
    if ($acao === 'privs') {
        return array_values(array_unique(array_column($fila, 0)));
    }
    $devolver = [];
    $resto = [];
    foreach ($fila as [$privado, $msg]) {
        if ($privado === $priv) {
            $devolver[] = $msg;
        } else {
            $resto[] = [$privado, $msg];
        }
    }
    $fila = $resto;
    return $devolver;
}

/** Termina a resposta, depois de fechar a sessão e descarregar o buffer do preâmbulo (inicio.php:14). */
function d26_aviso_terminar_resposta(): bool
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    return d26_terminar_resposta();
}

/**
 * Envia os avisos do privado depois da resposta (BL-B2; TE4): termina a resposta e só então envia, pela mesma
 * sequência do E4 (d26_responder_e_depois). Fora de lock. Falha ou exceção vai ao erros.log só pela classe (TE3) e
 * nunca muda a resposta.
 *
 * @param callable(): bool $terminar d26_aviso_terminar_resposta, ou o equivalente injetado pelo teste
 * @param callable(array): mixed $enviar envio de uma mensagem
 */
function d26_aviso_despachar(string $priv, callable $terminar, callable $enviar): void
{
    $mensagens = d26_aviso_fila('tirar', $priv);
    if ($mensagens === []) {
        return;
    }
    d26_responder_e_depois($priv, static function (): void {
    }, $terminar, static function () use ($priv, $mensagens, $enviar): void {
        foreach ($mensagens as $mensagem) {
            try {
                $enviar($mensagem);
            } catch (Throwable $e) {
                d26_log_erro_em($priv, 'aviso', get_class($e));
            }
        }
    });
}

/** Põe um aviso na fila da requisição e, na primeira vez, registra o envio para o fim dela (shutdown). */
function d26_aviso_agendar(string $priv, array $mensagem): void
{
    static $registrado = false;
    d26_aviso_fila('por', $priv, $mensagem);
    if (!$registrado) {
        $registrado = true;
        register_shutdown_function(static function (): void {
            foreach (d26_aviso_fila('privs') as $privado) {
                d26_aviso_despachar($privado, 'd26_aviso_terminar_resposta',
                    static fn (array $m): bool => d26_correio_avisar($privado, $m));
            }
        });
    }
}

/**
 * Decide o aviso da ocorrência que a contagem acabou de fazer (BL-B2): 'contou' manda o A1, 'bloqueou' manda o A2.
 * Ordem: destino (ausente grava aviso-sem-destino); só o A1 passa pelo teto (aviso-teto), porque o A2 de bloqueio sai
 * sempre e não conta no teto de 20 (decisão do líder, 10/11/2026); os dois, A1 e A2, passam pelo teto total de 100
 * (EM-SMTP-TETO-TOTAL, 21/11/2026), e o total cheio recusa também o A2. Depois, a fila. $n é o número lido dentro do
 * lock (contas.php). Qualquer falha vira uma linha do erros.log pela classe e não muda a resposta.
 *
 * @param array<string, mixed> $lida
 */
function d26_aviso_ocorrencia(string $priv, array $lida, int $n, bool $bloqueou, int $agora): void
{
    try {
        $destino = d26_aviso_destino($priv);
        if ($destino === null) {
            d26_log_erro_em($priv, 'aviso', 'aviso-sem-destino');
            return;
        }
        $login = (string) $lida['usuario'];
        $mensagem = $bloqueou
            ? d26_correio_msg_bloqueio($destino, $login, $agora)
            : d26_correio_msg_uso($destino, $login, $n, $lida['admin'] === true, (int) ($lida['vigenteDesde'] ?? $agora));
        if (!$bloqueou && !d26_aviso_reservar($priv, $agora)) {
            d26_log_erro_em($priv, 'aviso', 'aviso-teto');
            return;
        }
        if (!d26_correio_reservar_total($priv, $agora)) {
            return;
        }
        d26_aviso_agendar($priv, $mensagem);
    } catch (Throwable $e) {
        d26_log_erro_em($priv, 'aviso', get_class($e));
    }
}
