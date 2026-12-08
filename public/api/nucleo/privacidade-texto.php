<?php
declare(strict_types=1);

if (!defined('D26_API')) {
    http_response_code(404);
    exit;
}

/**
 * Texto da página pública de privacidade (EMN-F8), gerado de /var/tmp/em-b/f0/aviso-privacidade.md, parte
 * "Texto a publicar", com as três mudanças da ordem do main (01/12). Marcadores em chaves são preenchidos em
 * tempo de requisição por d26_privacidade_pagina: {NOME}, {CONTATO}, {DATA}. O país e o prazo do registro de
 * acessos (D10) estão em texto genérico, ratificado pelo líder em 01/12.
 * EMN-TEXTO-PRIV2 (01/12): itens 1, 7, 9, 10, 11, 12 e 14 da revisão de privacidade, ratificados pelo líder em 02/12.
 * EMN-PRIV3 (02/12, decisões do líder): o registro de descadastros e a marca de conta excluída (I-4), conferidos no
 * código de novidades.php (a marca sai na faxina, depois de 7 dias). As medidas de segurança vão sem os números dos
 * limites (sessão, ociosidade, número de aparelhos, erros de senha); os prazos de guarda dos dados ficam. As cópias de
 * segurança são apagadas à mão por quem administra, em até 7 dias (decisão do líder, sem rotina automática). Log do
 * admin (avisos-admin.jsonl): linhas da conta afetada apagadas na exclusão, sem marca (~06:23); da chave geral, depois
 * de 90 dias; quem agiu, se a conta for excluída, vira o código da conta (~06:40). EMN-CISO4-TEXTO (02/12, N-14 da 4ª
 * revisão do CISO, aprovado pelo líder em 02/12, "Aprovo (Recommended)"): 7 e 90 dias são piso (a faxina roda só no
 * login do admin ou num envio), o registro de envios segue publicacao.md:472, e "Seus direitos" cita o que fica na exclusão.
 * A frase do controlador mantém "é {NOME}, que criou e administra o site," byte a byte (d26_privacidade_pagina o troca).
 */

return <<<'HTML'
<p>Versão 1, de {DATA}.</p>
<h2>Em poucas palavras</h2>
<ul>
<li>O site guarda só o necessário para você entrar com segurança e para avisar as novidades.</li>
<li>Seu progresso, suas respostas dos quizzes e suas preferências ficam só no seu navegador.</li>
<li>Nada é vendido. Além de quem administra o site, a hospedagem recebe os seus dados, para guardar o site e enviar os e-mails. Se você ligar o rádio, a emissora recebe o seu endereço IP direto do seu navegador.</li>
<li>Para parar de receber os avisos de novidades, use o link que vem em cada aviso.</li>
</ul>
<h2>Quem cuida dos seus dados</h2>
<p>Quem cuida dos seus dados é {NOME}, que criou e administra o site, e é quem controla esses dados na LGPD.</p>
<p>Contato para qualquer pedido sobre os seus dados: {CONTATO}.</p>
<p>Não há encarregado designado; o canal é o contato acima.</p>
<h2>O que o site guarda, para quê e por quanto tempo</h2>
<p><strong>Sua conta.</strong> Usuário, e-mail, senha, data de criação, data do último login, sua escolha sobre os avisos de novidades e dados de controle da conta, como a falha de um e-mail ou um bloqueio. A senha fica guardada embaralhada, de um jeito que não dá para ler. A conta serve para você entrar e receber os links de acesso e os avisos de novidades. Ela fica até ser excluída, a seu pedido ou por decisão de quem administra.</p>
<p><strong>O que quem administra vê no painel.</strong> Seu usuário, seu e-mail, a data de criação, o último login, se a conta está ativa, se o convite já foi usado, se o último e-mail para você falhou, se há uma sessão sua aberta agora, quantos aparelhos confiáveis você tem, quantas vezes a conta foi usada em dois aparelhos ao mesmo tempo, se ela está bloqueada, se você recebe os avisos de novidades e quando e por qual caminho você saiu ou voltou aos avisos. O painel não mostra a sua senha nem o que você estuda.</p>
<p><strong>Segurança do login.</strong></p>
<ul>
<li>A sessão, que é o login aberto, tem um prazo máximo e cai quando fica parada por um tempo.</li>
<li>O aparelho confiável vale 30 dias, com um número máximo de aparelhos por conta. Ele evita que você tenha de esperar para entrar quando alguém erra a sua senha de outro lugar.</li>
<li>As tentativas de login e os pedidos de "Esqueci a senha" saem em cerca de 24 horas. Enquanto isso, o seu endereço IP e o usuário digitado ficam guardados transformados em código. A senha digitada nunca é guardada.</li>
<li>Se a conta for usada em dois aparelhos ao mesmo tempo, o site conta isso e avisa quem administra por e-mail, com o seu usuário e a hora. Esse e-mail fica na caixa de quem administra. Na 2ª vez, o site bloqueia a conta.</li>
</ul>
<p><strong>Registro de erros do servidor.</strong> Data e descrição técnica de cada erro. Quando alguém erra a senha de uma conta muitas vezes em pouco tempo, o registro anota o usuário dessa conta. Cada linha sai em cerca de 90 dias.</p>
<p><strong>Registro dos envios de novidades.</strong> Para cada envio, o site guarda a versão, a data, uma marca que identifica o texto aprovado e as contagens: quantas contas receberam e quantas ficaram de fora. Enquanto o envio não termina, e por 7 dias depois do último toque dele (ou do fim, se terminou), o site guarda também um código de cada conta que já recebeu, para não mandar o mesmo aviso duas vezes. Esse código é feito a partir do número interno da conta, nunca do e-mail nem do usuário. Passados os 7 dias, os códigos saem na limpeza seguinte, que roda quando quem administra entra no site ou faz um envio. Depois disso, ficam só a versão, a data, a marca do texto e as contagens, que não identificam ninguém.</p>
<p><strong>Registro de descadastros.</strong> Cada vez que você escolhe receber ou não os avisos de novidades, o site anota um código da sua conta, a data, por qual caminho e qual foi a escolha. O código é feito a partir do número interno da conta, nunca do e-mail nem do usuário, e o registro não guarda o seu e-mail. Ele serve para que a sua saída continue valendo mesmo que o site precise voltar a uma cópia de segurança. Essas anotações ficam enquanto a conta existir. Quando a conta é excluída, as anotações dela são apagadas, e fica só uma marca de conta excluída, com o código e a data. Essa marca serve para a conta excluída não voltar com uma cópia de segurança. Passados 7 dias, o mesmo prazo das cópias de quem administra, ela sai na limpeza seguinte.</p>
<p><strong>Registro das ações de quem administra nos avisos.</strong> Quando quem administra liga ou desliga os seus avisos de novidades pelo painel, o site anota quem fez, a ação, o código da sua conta e a data, sem o endereço IP. Essas anotações ficam enquanto a conta existir e são apagadas quando ela é excluída. Quando quem administra liga ou desliga o envio dos avisos para o site inteiro, a anotação não tem conta afetada e, passados 90 dias, sai na limpeza seguinte. Se a conta de quem fez a ação for excluída, o usuário dela é trocado pelo código da conta, e as anotações não são apagadas por isso.</p>
<p><strong>Cópias de segurança.</strong> Antes de algumas atualizações, quem administra faz uma cópia do site e dos dados acima. A cópia fica no servidor da hospedagem e, cifrada, no computador de quem administra. Quem administra o site apaga cada cópia à mão, em até 7 dias. Além dessas cópias, a hospedagem faz toda semana uma cópia automática do site e dos dados acima. Ela guarda cada cópia automática por cerca de 6 semanas e depois a apaga. Por isso, qualquer dado apagado do site, como o e-mail de uma conta excluída, ainda pode existir numa dessas cópias até ela ser apagada: em até 7 dias nas cópias de quem administra e em cerca de 6 semanas nas cópias automáticas da hospedagem.</p>
<p><strong>No seu navegador, sem ir ao servidor.</strong> Progresso e respostas dos quizzes, tema, Leitura ampliada, quadro de provas, escolhas do rádio, o recorde e a escolha de som do jogo Kelsen Jump, e marcas para não repetir avisos que você já viu. O botão "Apagar os dados guardados", no rodapé do site, apaga o progresso, as respostas, o tema, a Leitura ampliada e o que o jogo guarda. Para apagar também o quadro de provas e as escolhas do rádio, limpe os dados do site no seu navegador.</p>
<h2>Por que o site pode usar esses dados</h2>
<p><strong>Sua conta.</strong> Execução do serviço (LGPD, art. 7º, V): a conta é necessária para você entrar no site e receber os links de acesso.</p>
<p><strong>Segurança e avisos de novidades.</strong> Legítimo interesse (LGPD, art. 7º, IX, e art. 10). O site existe para apoiar os estudos da turma e usa só o mínimo para funcionar com segurança e avisar o que mudou. A avaliação que mostra que isso respeita os seus direitos e as suas expectativas está registrada, e você pode pedir uma cópia pelo contato.</p>
<h2>Avisos de novidades por e-mail</h2>
<p>Toda conta recebe os avisos de novidades, até dizer que não quer. Uma conta que ainda não entrou no site só passa a receber depois do primeiro login. Você sai quando quiser, sem justificar e sem custo:</p>
<ul>
<li>pelo link no fim de cada aviso: ele abre uma página, você confirma e pronto, sem entrar no site;</li>
<li>pela opção na página Trocar senha;</li>
<li>ou pedindo a quem administra, por resposta ao e-mail ou pelo contato acima.</li>
</ul>
<p>A saída vale na hora, até para um envio que já começou. Cada aviso vai só para você, em texto simples, sem imagem e sem rastrear se você abriu ou clicou. Quem administra aprova cada envio antes de ele sair.</p>
<h2>Com quem os dados são compartilhados</h2>
<ul>
<li><strong>Hostinger</strong>, a hospedagem do site: guarda os arquivos e os dados e envia os e-mails, seguindo as instruções de quem administra. Os servidores são da empresa de hospedagem, que podem ficar fora do Brasil. Como a maioria das hospedagens, ela também registra os acessos ao servidor (endereço IP, página pedida, data e navegador), e o registro de acessos da hospedagem segue o prazo dela. Esse registro guarda o endereço completo de cada página aberta, inclusive o link de "parar de receber", que leva o número da conta e um código. Quem administra pode baixar esse registro pelo painel da hospedagem e só o usa para conferir a segurança do site.</li>
<li><strong>Rádio:</strong> se você ligar o rádio e confirmar, o seu navegador se conecta direto à emissora, que recebe o seu endereço IP. O site não manda nada a ela.</li>
<li>Mais ninguém. O site não usa estatística de visitas, anúncio nem rastreamento.</li>
</ul>
<h2>Cookies</h2>
<p>O site usa quatro cookies, todos necessários para o login e a segurança: o da sessão (até você sair, fechar o navegador ou a sessão cair), o que protege o formulário de entrada (até você fechar o navegador), o do aparelho confiável (30 dias) e o que explica, na tela de entrada, por que a sua sessão caiu (10 minutos). Nenhum é de estatística ou de propaganda, por isso o site não pede aceite de cookies.</p>
<h2>Bloqueio automático</h2>
<p>O bloqueio por uso em dois aparelhos ao mesmo tempo é decidido pelo próprio site. Você pode pedir que uma pessoa revise a decisão: quem administra confere e pode desbloquear (LGPD, art. 20).</p>
<h2>Seus direitos</h2>
<p>Você pode pedir, sem custo (LGPD, art. 18): saber se o site tem dados seus e receber uma cópia deles; corrigir um dado, como o e-mail; anonimizar, bloquear ou apagar um dado desnecessário, excessivo ou usado em desacordo com a LGPD (art. 18, IV); receber os seus dados num formato que dá para levar a outro serviço (portabilidade, art. 18, V); excluir a conta e os dados; saber com quem eles são compartilhados; e se opor a um uso dos seus dados. Na exclusão, o que estiver no registro de erros e nas cópias de segurança sai nos prazos acima. Também saem nos prazos acima a marca de conta excluída e o código da conta que estiver no registro dos envios de novidades. Se a conta excluída tiver agido no painel, o código dela fica no lugar do usuário nas anotações dessas ações. Peça pelo contato acima. A resposta vem em até 15 dias. Você também pode reclamar à Autoridade Nacional de Proteção de Dados (ANPD), em www.gov.br/anpd.</p>
<h2>Segurança</h2>
<p>A senha é guardada embaralhada, a conexão com o site é cifrada, e os dados ficam numa parte do servidor que não se abre pela internet.</p>
<h2>Mudanças neste aviso</h2>
<p>Quando este aviso mudar em algo importante, a versão e a data no topo mudam, e a mudança aparece na página de Novidades do site.</p>
HTML;
