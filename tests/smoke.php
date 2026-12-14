<?php
/**
 * Smoke test — roda ANTES de todo commit e pode rodar em produção.
 * Uso: php tests/smoke.php
 *
 * Mesmo padrão do JurídicoSaaS (.claude/skills/debug-php-legado): o smoke
 * é a memória imunológica do projeto. Achou um bug de padrão? Corrige em
 * TODO o repo e adiciona um guard aqui — nunca só no ponto onde apareceu.
 *
 * 3 camadas:
 *  1. LINT — php -l em todos os .php do repo (parse error nunca chega em produção)
 *  2. GUARDS — greps que codificam bugs JÁ COMETIDOS pra eles nunca voltarem
 *  3. SCHEMA — colunas/tabelas que o código usa existem no banco (se houver banco real)
 */

$root = dirname(__DIR__);
$falhas = 0;
$avisos = 0;

function ok(string $msg): void    { echo "  ✅ {$msg}\n"; }
function falha(string $msg): void { global $falhas; $falhas++; echo "  ❌ {$msg}\n"; }
function aviso(string $msg): void { global $avisos; $avisos++; echo "  ⚠️  {$msg}\n"; }

function arquivosPhp(string $root): RecursiveIteratorIterator {
    return new RecursiveIteratorIterator(
        new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            fn($f) => !in_array($f->getFilename(), ['storage', 'database', '.git', 'node_modules', 'vendor', 'config'], true)
        )
    );
}

// ─────────────────────────────────────────────────────────────
// 1. LINT — todos os .php (fora storage, database, .git, config, vendor)
// ─────────────────────────────────────────────────────────────
echo "== 1. Lint PHP ==\n";
$phpBin = PHP_BINARY;
$totalPhp = 0; $errosLint = 0;
foreach (arquivosPhp($root) as $f) {
    if ($f->getExtension() !== 'php') continue;
    $totalPhp++;
    $out = shell_exec(escapeshellarg($phpBin) . ' -l ' . escapeshellarg($f->getPathname()) . ' 2>&1');
    if (strpos((string)$out, 'No syntax errors') === false) {
        $errosLint++;
        falha("Parse error: " . str_replace($root . '/', '', $f->getPathname()) . " — " . trim((string)$out));
    }
}
if (!$errosLint) ok("{$totalPhp} arquivos PHP sem parse error");

// ─────────────────────────────────────────────────────────────
// 2. GUARDS — bugs já cometidos, codificados como grep
// ─────────────────────────────────────────────────────────────
echo "\n== 2. Guards de regressão ==\n";

/** Varre .php procurando padrão proibido; $permitidos são caminhos (substring) liberados. */
function guard(string $nome, string $regex, array $permitidos, string $porque): void {
    global $root;
    $violacoes = [];
    foreach (arquivosPhp($root) as $f) {
        if ($f->getExtension() !== 'php') continue;
        $rel = str_replace($root . '/', '', $f->getPathname());
        foreach ($permitidos as $p) { if (str_contains($rel, $p)) continue 2; }
        $conteudo = (string)file_get_contents($f->getPathname());
        if (preg_match($regex, $conteudo)) $violacoes[] = $rel;
    }
    if ($violacoes) {
        falha("[{$nome}] {$porque} — em: " . implode(', ', $violacoes));
    } else {
        ok("[{$nome}] limpo");
    }
}

// Bug 09/2026: chamada direta à API Gemini fora do helper quebra fallback
// de modelo aposentado e o registro de tokens — sempre usar geminiCall()/
// geminiCallChat() (includes/gemini.php).
guard(
    'gemini-chamada-direta',
    '/generativelanguage\.googleapis\.com/',
    ['includes/gemini.php', 'tests/'],
    'Chamada direta à API Gemini fora do helper (use geminiCall()/geminiCallChat())'
);

// Bug 14/12/2026: foto da vistoria vazava pro link público do veículo
// (public/veiculo.php/catalogo.php/veiculo_foto.php). Páginas públicas só
// podem usar o catálogo de revenda (veiculo_midias_revenda).
$vazaVistoria = [];
foreach (glob($root . '/public/*.php') as $f) {
    if (preg_match('/listarMidiasVistoriaVeiculo|veiculo_avaliacao_fotos/', (string)file_get_contents($f))) $vazaVistoria[] = 'public/' . basename($f);
}
if (preg_match('/function veiculoCapaPublica\([^{]*\{[^}]*Vistoria/s', (string)file_get_contents($root . '/includes/vendas.php'))) $vazaVistoria[] = 'includes/vendas.php::veiculoCapaPublica()';
if ($vazaVistoria) falha('[foto-vistoria-em-link-publico] foto de vistoria exposta no link público — em: ' . implode(', ', $vazaVistoria));
else ok('[foto-vistoria-em-link-publico] limpo');

// Mesma lógica pro fallback OpenAI (includes/openai.php) — introduzido
// junto com o fallback duplo Gemini→GPT.
guard(
    'openai-chamada-direta',
    '/api\.openai\.com/',
    ['includes/openai.php', 'tests/'],
    'Chamada direta à API OpenAI fora do helper (use openaiCall()/openaiCallChat())'
);

// Mesma lógica pra Z-API — introduzido junto com admin/saude.php, que
// precisou do override ZAPI_BASE_URL pra ser testável contra fake server.
guard(
    'zapi-chamada-direta',
    '/api\.z-api\.io/',
    ['includes/whatsapp_config.php', 'tests/'],
    'Chamada direta à API Z-API fora do helper (use zapiBaseUrl() de includes/whatsapp_config.php)'
);

// Mesma lógica pra ZapSign — introduzido na troca de provedor de assinatura
// (13/09/2026, substituiu a Assinafy). zapsignBaseUrl() já suporta override
// via define() pra teste contra fake server local.
guard(
    'zapsign-chamada-direta',
    '/api\.zapsign\.com\.br/',
    ['includes/zapsign.php', 'tests/'],
    'Chamada direta à API ZapSign fora do helper (use zapsignBaseUrl() de includes/zapsign.php)'
);

// Bug real 09/2026: includes/mail.php usava `: true|array` como tipo de
// retorno — `true`/`false` como tipo standalone (union ou sozinho) só
// existe a partir do PHP 8.2. `php -l` nunca pegou isso no dev (roda PHP
// 8.4 aqui), só quebrou de verdade rodando na VPS de produção (Ubuntu
// 22.04 só tem PHP 8.1 no repositório padrão) — "Cannot use 'true' as
// class name as it is reserved". Trocar sempre por `bool|array` (ou só
// `bool`) em vez do tipo standalone.
guard(
    'tipo-standalone-true-false-php82',
    '/function\s+\w+\([^)]*\)\s*:\s*\??[\w|]*\b(?:true|false)\b[\w|]*\s*\{/',
    ['tests/'],
    'Tipo standalone true/false em assinatura de função exige PHP 8.2+ — produção roda PHP 8.1, use bool|... no lugar'
);

// Bug 09/2026 (achado neste projeto, mesmo padrão do JurídicoSaaS): 41
// conexões SQLite avulsas lá; aqui a regra é a mesma desde o primeiro
// commit — só includes/db.php::getDB() pode abrir conexão direta, com
// PRAGMA busy_timeout=5000 logo em seguida. O webhook do WhatsApp é o
// processo mais concorrente do sistema (dispara a cada mensagem).
$semBusyTimeout = [];
$permitidosPdo = ['includes/db.php', 'tests/', 'install/'];
foreach (arquivosPhp($root) as $f) {
    if ($f->getExtension() !== 'php') continue;
    $rel = str_replace($root . '/', '', $f->getPathname());
    foreach ($permitidosPdo as $p) { if (str_contains($rel, $p)) continue 2; }
    $conteudo = (string)file_get_contents($f->getPathname());
    if (preg_match_all("/new PDO\('sqlite:/", $conteudo, $mAll, PREG_OFFSET_CAPTURE)) {
        foreach ($mAll[0] as [, $offset]) {
            $trecho = substr($conteudo, $offset, 350);
            if (!str_contains($trecho, 'busy_timeout')) {
                $semBusyTimeout[] = $rel . ':' . (substr_count(substr($conteudo, 0, $offset), "\n") + 1);
            }
        }
    }
}
if ($semBusyTimeout) {
    falha('[sqlite-sem-busy-timeout] new PDO(sqlite:...) sem PRAGMA busy_timeout logo em seguida — em: ' . implode(', ', $semBusyTimeout));
} else {
    ok('[sqlite-sem-busy-timeout] limpo');
}

// Bug real 12/09/2026: chatbot-whatsapp/includes/mensagens.php passou a
// chamar zapiEnviarTexto() (via IA) sem declarar o require de
// includes/whatsapp_config.php — funcionava só por acidente de quem
// incluía antes (webhook.php/simulate.php já tinham incluído). Fatal
// error silencioso se algum dia mensagens.php for incluído sozinho.
$mensagensPath = $root . '/chatbot-whatsapp/includes/mensagens.php';
if (file_exists($mensagensPath)) {
    $conteudo = (string)file_get_contents($mensagensPath);
    if (str_contains($conteudo, 'zapiEnviarTexto(') && !str_contains($conteudo, "require_once dirname(__DIR__, 2) . '/includes/whatsapp_config.php'")) {
        falha('[mensagens-sem-require-zapi] mensagens.php chama zapiEnviarTexto() sem declarar require de includes/whatsapp_config.php');
    } else {
        ok('[mensagens-sem-require-zapi] limpo');
    }
} else {
    aviso('chatbot-whatsapp/includes/mensagens.php não encontrado — guard pulado');
}

// 29/09/2026, CPL das campanhas Meta — achado real relendo
// oficialAdaptarPayloadParaZapi() (includes/whatsapp_oficial.php): o
// objeto `referral` que a Cloud API entrega na 1ª mensagem de uma
// conversa iniciada por clique em anúncio nunca era propagado pro
// payload adaptado, então extrairOrigemAnuncio() (que já tinha um
// fallback pra esse formato desde 18/09/2026) NUNCA disparava de
// verdade pra mensagem chegando pelo canal oficial — todo lead via
// Cloud API caía em "(direto / sem anúncio)" mesmo vindo de anúncio,
// silenciosamente (sem erro nenhum, só o dado de atribuição nunca saía).
// Guard evita que um refactor futuro remova essa propagação de novo sem
// ninguém perceber, já que não dá erro nenhum quando falta.
$oficialPath = $root . '/includes/whatsapp_oficial.php';
if (file_exists($oficialPath)) {
    $conteudo = (string)file_get_contents($oficialPath);
    if (!str_contains($conteudo, "\$adaptado['referral'] = \$msg['referral']")) {
        falha('[whatsapp-oficial-referral-nao-propagado] oficialAdaptarPayloadParaZapi() não propaga msg[\'referral\'] — CPL/atribuição de anúncio via Cloud API quebra silenciosamente');
    } else {
        ok('[whatsapp-oficial-referral-nao-propagado] limpo (referral propagado pro payload adaptado)');
    }
} else {
    aviso('includes/whatsapp_oficial.php não encontrado — guard de referral pulado');
}

// CPL — lead_origem_anuncio precisa existir nos 2 lugares (fresh install
// E migração de produção já rodando), mesmo padrão de índice crítico já
// usado na seção 4.
foreach (['install/schema.sql', 'install/migrar.php'] as $arquivoCpl) {
    $caminhoCpl = $root . '/' . $arquivoCpl;
    if (!file_exists($caminhoCpl)) { aviso("{$arquivoCpl} não encontrado — guard de lead_origem_anuncio pulado"); continue; }
    if (!str_contains((string)file_get_contents($caminhoCpl), 'lead_origem_anuncio')) {
        falha("[lead-origem-anuncio-ausente] {$arquivoCpl} sem a tabela lead_origem_anuncio (CPL das campanhas Meta)");
    } else {
        ok("[lead-origem-anuncio-ausente] {$arquivoCpl} limpo");
    }
}

// Bug real 12/10/2026: "[image]" aparecendo no lugar da foto no WhatsApp
// Box pra quem conversa via Evolution API — evolutionAdaptarPayloadParaZapi()
// nunca preenche URL/mediaId no bloco de mídia (a Evolution não entrega
// isso no payload do webhook), então sem esse branch explícito o download
// nunca acontece de verdade, silenciosamente — cai sempre no placeholder.
// Guard evita que um refactor futuro remova a chamada sem ninguém perceber
// (mesmo espírito do guard de referral/Meta acima, nenhum erro aparente).
if (file_exists($mensagensPath)) {
    $conteudoMensagens = (string)file_get_contents($mensagensPath);
    if (!str_contains($conteudoMensagens, 'evolutionBaixarMidiaRecebida(')) {
        falha('[evolution-media-recebida-nao-wired] mensagens.php não chama evolutionBaixarMidiaRecebida() — mídia do canal Evolution cai sempre no placeholder "[tipo]"');
    } else {
        ok('[evolution-media-recebida-nao-wired] limpo');
    }
} else {
    aviso('chatbot-whatsapp/includes/mensagens.php não encontrado — guard de mídia Evolution pulado');
}

// Bug real 14/10/2026: "pessoal está com dificuldade de gravar enviar
// áudio" — _evolutionBase64DeDataUri()/_oficialParseDataUri() usavam uma
// classe de caractere restrita (`[a-zA-Z0-9/+.\-]+`) pro mime do data URI,
// que falha pra QUALQUER áudio gravado pelo MediaRecorder do WhatsApp Box
// (mime sempre vem como "audio/webm;codecs=opus"/"audio/ogg;codecs=opus"
// — o ";codecs=" corta o match antes de achar o ";base64," literal) — o
// código caía no fallback "não é data URI" e mandava a string crua
// (prefixo + payload juntos) pro campo audio/media, que a Evolution
// rejeitava com 400 "Owned media must be a url, base64, or valid file
// with buffer" (reproduzido byte a byte contra o código antigo antes de
// corrigir). Corrigido pra `[^,]*` (aceita qualquer parâmetro extra no
// mime, ancora só no `;base64,` literal antes da única vírgula do data
// URI). Guard evita um refactor futuro reintroduzir a classe restrita sem
// ninguém perceber — sem o guard, a regressão nunca gera erro nenhum, só
// volta a quebrar silenciosamente todo áudio gravado de novo.
foreach (['includes/whatsapp_evolution.php', 'includes/whatsapp_oficial.php'] as $arquivoDataUri) {
    $caminhoDataUri = $root . '/' . $arquivoDataUri;
    if (!file_exists($caminhoDataUri)) { aviso("{$arquivoDataUri} não encontrado — guard de data URI pulado"); continue; }
    $conteudoDataUri = (string)file_get_contents($caminhoDataUri);
    if (preg_match('/preg_match\(\'#\^data:\(\[a-zA-Z0-9/', $conteudoDataUri)) {
        falha("[data-uri-mime-classe-restrita] {$arquivoDataUri} voltou a usar a classe de caractere restrita no parsing do data URI — quebra áudio gravado com ';codecs=opus' no mime");
    } else {
        ok("[data-uri-mime-classe-restrita] {$arquivoDataUri} limpo");
    }
}

// Bug real 21/10/2026 — "áudios não está carregando" (print mostrando
// nota de voz só com o texto transcrito, sem nenhum player <audio>
// embaixo). 3ª ocorrência da MESMA classe de bug acima (mime com
// parâmetro quebrando lookup exato), agora no RECEBIMENTO:
// extensaoPorMime() (chatbot-whatsapp/includes/mensagens.php) fazia
// `$mapa[$mime] ?? 'bin'` direto — nota de voz via WhatsApp/Baileys
// (Evolution) sempre reporta "audio/ogg; codecs=opus"/"audio/webm;
// codecs=opus", nunca o mime puro, então o lookup nunca batia e sempre
// caía em 'bin'; salvarMidiaWhatsappRecebida() grava com essa extensão,
// e sem o rastro certo o player nunca é renderizado. Corrigido tirando
// tudo a partir do primeiro ';' antes de procurar no mapa. Guard evita
// um refactor futuro voltar ao lookup exato sem ninguém perceber — sem
// ele, a regressão nunca gera erro nenhum, só volta a quebrar o player
// de áudio/vídeo/imagem silenciosamente de novo.
if (file_exists($mensagensPath)) {
    $corpoExtensaoMime = _smokeExtrairCorpoFuncao((string)file_get_contents($mensagensPath), 'extensaoPorMime');
    if ($corpoExtensaoMime === null || !str_contains($corpoExtensaoMime, "explode(';'")) {
        falha('[extensao-por-mime-sem-strip-parametro] extensaoPorMime() voltou a fazer lookup exato sem tirar parâmetro do mime — nota de voz (sempre "audio/ogg; codecs=opus") cai em \'bin\' de novo');
    } else {
        ok('[extensao-por-mime-sem-strip-parametro] limpo');
    }
} else {
    aviso('chatbot-whatsapp/includes/mensagens.php não encontrado — guard de extensaoPorMime() pulado');
}

// 21/10/2026, achado real seguindo o anterior: nota de voz do Joel baixou
// os bytes certo (confirma o fix do MIME acima) mas
// salvarArquivoGeradoComoDocumento() falhou nos 2 caminhos (Drive E
// local), e o log antigo só dizia "falhou", nunca "por quê" — sem jeito
// de diagnosticar à distância (sandbox de dev sem acesso à produção).
// salvarArquivoGeradoComoDocumento() passou a devolver 'erro' com o
// motivo real de cada tentativa (GoogleDrive::$lastError + o motivo do
// fallback local), e salvarMidiaWhatsappRecebida() passou a logar isso.
// Guard evita um refactor futuro voltar a devolver só drive_file_id/
// arquivo_url sem o 'erro', apagando essa visibilidade sem ninguém notar.
$documentosPath = $root . '/includes/documentos.php';
if (!file_exists($documentosPath)) {
    falha('[salvar-arquivo-documento-sem-erro-detalhado] includes/documentos.php não existe mais');
} else {
    $corpoSalvarArquivo = _smokeExtrairCorpoFuncao((string)file_get_contents($documentosPath), 'salvarArquivoGeradoComoDocumento');
    if ($corpoSalvarArquivo === null || !str_contains($corpoSalvarArquivo, "'erro' =>") || !str_contains($corpoSalvarArquivo, 'lastError')) {
        falha('[salvar-arquivo-documento-sem-erro-detalhado] salvarArquivoGeradoComoDocumento() não devolve mais o motivo real da falha (lastError do Drive + motivo do fallback local)');
    } else {
        ok('[salvar-arquivo-documento-sem-erro-detalhado] limpo');
    }
}
if (file_exists($mensagensPath)) {
    $corpoSalvarMidia = _smokeExtrairCorpoFuncao((string)file_get_contents($mensagensPath), 'salvarMidiaWhatsappRecebida');
    if ($corpoSalvarMidia === null || !str_contains($corpoSalvarMidia, "'erro' => \$copia['erro']")) {
        falha('[salvar-midia-recebida-sem-erro-no-log] salvarMidiaWhatsappRecebida() não loga mais o erro real de salvarArquivoGeradoComoDocumento()');
    } else {
        ok('[salvar-midia-recebida-sem-erro-no-log] limpo');
    }
}

// 21/10/2026, achado real: "clientes todos aparece para todos... temos
// cada consultor tenha seus clientes" — admin/clientes.php e
// admin/cliente_detalhe.php nunca tiveram nenhum filtro de responsável,
// qualquer consultor via (e cliente_detalhe.php, editava CPF/RG/endereço
// de) QUALQUER outro consultor. Corrigido com usuarioPodeVerCliente()
// (includes/oportunidades.php) — financeiro mantém acesso irrestrito de
// propósito (confirmado com o usuário). Guard evita um refactor futuro
// remover a checagem sem ninguém perceber — sem ele, a regressão nunca
// gera erro nenhum, só volta a vazar dado sensível de cliente entre
// consultores silenciosamente.
$oportunidadesPathFiltroCliente = $root . '/includes/oportunidades.php';
if (!file_exists($oportunidadesPathFiltroCliente)) {
    falha('[filtro-cliente-por-consultor] includes/oportunidades.php não existe mais');
} else {
    $corpoOportunidades = (string)file_get_contents($oportunidadesPathFiltroCliente);
    if (!str_contains($corpoOportunidades, 'function usuarioPodeVerCliente(')) {
        falha('[filtro-cliente-por-consultor] usuarioPodeVerCliente() foi removida de includes/oportunidades.php');
    } else {
        ok('[filtro-cliente-por-consultor] usuarioPodeVerCliente() presente em includes/oportunidades.php');
    }
}
foreach (['admin/clientes.php', 'admin/cliente_detalhe.php'] as $arquivoFiltroCliente) {
    $caminhoFiltroCliente = $root . '/' . $arquivoFiltroCliente;
    if (!file_exists($caminhoFiltroCliente)) { aviso("{$arquivoFiltroCliente} não encontrado — guard de filtro de cliente pulado"); continue; }
    $conteudoFiltroCliente = (string)file_get_contents($caminhoFiltroCliente);
    if (!str_contains($conteudoFiltroCliente, '$responsavelFiltro')) {
        falha("[filtro-cliente-por-consultor] {$arquivoFiltroCliente} não calcula mais \$responsavelFiltro — voltaria a mostrar/abrir cliente de qualquer consultor pra qualquer um");
    } else {
        ok("[filtro-cliente-por-consultor] {$arquivoFiltroCliente} limpo");
    }
}

// 21/10/2026, achado real: "venda registrada com sucesso" mas "não deu pra
// enviar por WhatsApp (confira as credenciais da instância de vendas)" —
// mesmo DEPOIS do usuário já ter configurado a Evolution dedicada de
// vendas de verdade. A mensagem de erro nunca dizia POR QUE (Evolution
// fora do ar? credencial errada? Z-API/Meta desativados pelo kill
// switch?) — whatsappDetalheUltimoErro() (includes/whatsapp_config.php,
// já existia desde a correção do envio de áudio) só tinha sido aplicada
// em enviarAudioManualWhatsapp(), nunca nos outros 4 pontos que mostram
// "não deu pra enviar por WhatsApp" direto pro usuário. Guard evita um
// refactor futuro perder essa visibilidade de novo sem ninguém perceber.
foreach ([
    'admin/oportunidade.php',
    'admin/venda.php',
    'includes/contratos.php',
] as $arquivoDetalheWpp) {
    $caminhoDetalheWpp = $root . '/' . $arquivoDetalheWpp;
    if (!file_exists($caminhoDetalheWpp)) { aviso("{$arquivoDetalheWpp} não encontrado — guard de detalhe de erro WhatsApp pulado"); continue; }
    $conteudoDetalheWpp = (string)file_get_contents($caminhoDetalheWpp);
    $ocorrencias = substr_count($conteudoDetalheWpp, "Não deu pra enviar por WhatsApp");
    $comDetalhe = substr_count($conteudoDetalheWpp, '. whatsappDetalheUltimoErro()');
    if ($ocorrencias > 0 && $comDetalhe < $ocorrencias) {
        falha("[erro-whatsapp-sem-detalhe] {$arquivoDetalheWpp} tem {$ocorrencias} mensagem(ns) \"Não deu pra enviar por WhatsApp\" mas só {$comDetalhe} com whatsappDetalheUltimoErro() — volta a esconder o motivo real da falha");
    } else {
        ok("[erro-whatsapp-sem-detalhe] {$arquivoDetalheWpp} limpo");
    }
}

// Timing do envio de áudio, 14/10/2026 ("ao gravar um áudio de 10
// segundos demora 18 segundos para enviar") — enviarAudioManualWhatsapp()
// (includes/whatsapp_inbox.php) grava sempre (sucesso ou falha) a duração
// da chamada ao provedor de WhatsApp separada da duração do upload pro
// Drive, em storage/logs/whatsapp_audio_timing.log — sem isso, qualquer
// reclamação futura de lentidão volta a ser 100% adivinhação, sem dado
// real pra confirmar onde o tempo está indo. Guard evita um refactor
// futuro remover a instrumentação sem ninguém perceber.
$whatsappInboxPath = $root . '/includes/whatsapp_inbox.php';
if (!file_exists($whatsappInboxPath)) {
    falha('[audio-sem-timing-log] includes/whatsapp_inbox.php não existe mais');
} else {
    $corpoEnviarAudio = _smokeExtrairCorpoFuncao((string)file_get_contents($whatsappInboxPath), 'enviarAudioManualWhatsapp');
    if ($corpoEnviarAudio === null || !str_contains($corpoEnviarAudio, '_logTimingAudioWhatsapp(')) {
        falha('[audio-sem-timing-log] enviarAudioManualWhatsapp() não registra mais o timing do envio');
    } else {
        ok('[audio-sem-timing-log] enviarAudioManualWhatsapp() continua registrando o timing do envio');
    }

    // 23/10/2026, "está tendo demora para ouvir o audio" — mesmo espírito
    // do guard acima, agora pro lado de LEITURA (lerMidiaWhatsappComCache()),
    // pra nunca perder de novo o dado de hit/miss de cache + tempo de
    // download sem ninguém perceber.
    $corpoLerMidia = _smokeExtrairCorpoFuncao((string)file_get_contents($whatsappInboxPath), 'lerMidiaWhatsappComCache');
    if ($corpoLerMidia === null || !str_contains($corpoLerMidia, '_logTimingLeituraMidiaWhatsapp(')) {
        falha('[midia-leitura-sem-timing-log] lerMidiaWhatsappComCache() não registra mais o timing da leitura');
    } else {
        ok('[midia-leitura-sem-timing-log] lerMidiaWhatsappComCache() continua registrando o timing da leitura');
    }

    // Polling/mídia sem liberarSessao() volta a enfileirar toda request do mesmo navegador.
    $semLiberar = [];
    foreach (['notificacoes', 'zapi_status_ajax', 'zapi_status_vendas_ajax', 'ver_midia_whatsapp', 'ver_documento',
              'ver_contrato', 'ver_midia_revenda', 'ver_avaliacao_foto', 'whatsapp_inbox', 'vendas_inbox', 'financeiro_inbox'] as $ep) {
        if (!str_contains((string)@file_get_contents(__DIR__ . "/../admin/{$ep}.php"), 'liberarSessao()')) $semLiberar[] = $ep;
    }
    if ($semLiberar) {
        falha('[polling-sem-liberar-sessao] sem liberarSessao(): ' . implode(', ', $semLiberar));
    } else {
        ok('[polling-sem-liberar-sessao] endpoints de polling/mídia liberam a trava da sessão');
    }
}

// 30/09/2026, achado real: "contrato foi assinado mais não teve mensagem
// de notificação sistema... no e-mail do consultor chegou certinho" —
// notificações INTERNAS (aviso de contrato assinado, 2FA por WhatsApp,
// aviso de doc confirmado, lead novo/qualificado, alerta de atraso/lead
// quente, resumo diário de produtividade) iam todas por zapiEnviarTexto()
// sem override — com o toggle whatsapp_provider_principal='oficial'
// (migração de 29/09/2026), isso manda direto pela Meta Cloud API, que
// rejeita mensagem proativa pra número que nunca escreveu como cliente
// (código 131047, janela de 24h) — o número PESSOAL de um consultor/
// supervisor nunca escreve pro WhatsApp oficial da empresa como cliente
// escreveria, então TODA notificação interna por esse caminho falhava
// silenciosamente assim que o toggle virou 'oficial', enquanto o e-mail
// (canal independente) continuava chegando — exatamente o sintoma
// relatado. Fix: zapiEnviarTextoInterno() (includes/whatsapp_config.php)
// — sempre tenta a Z-API principal primeiro (ignora o toggle de propósito,
// Z-API segue conectada/configurada só pra esse tipo de uso desde a
// migração), só cai pro Meta se a Z-API não estiver configurada ou falhar.
// Guard: nenhum dos 6 arquivos com notificação interna pode voltar a ter
// uma chamada BARE a zapiEnviarTexto() em código real (só comentário/doc é
// aceito) — a única exceção legítima é cron/followup.php linha do bloco 3
// (reengajamento — mensagem PROATIVA pro CLIENTE, que deve mesmo respeitar
// o toggle/canal principal).
$arquivosNotifInterna = [
    'includes/contratos.php',
    'includes/login_2fa.php',
    'includes/notificacoes.php',
    'includes/oportunidades.php',
    'includes/vendas.php',
    'cron/followup.php',
    'cron/resumo_produtividade.php',
];
$regressaoNotifInterna = [];
foreach ($arquivosNotifInterna as $arqNotif) {
    $caminhoNotif = $root . '/' . $arqNotif;
    if (!file_exists($caminhoNotif)) continue;
    $linhas = file($caminhoNotif);
    foreach ($linhas as $numLinha => $linha) {
        if (!preg_match('/zapiEnviarTexto\(/', $linha)) continue;
        if (preg_match('/zapiEnviarTextoInterno\(|zapiEnviarTextoPeloCanal\(/', $linha)) continue;
        $trim = ltrim($linha);
        // linha de comentário/docblock (* ..., // ..., /** ...) mencionando
        // o nome da função em prosa — não é chamada de código real.
        if ($trim === '' || $trim[0] === '*' || str_starts_with($trim, '//') || str_starts_with($trim, '/*')) continue;
        // única exceção legítima: reengajamento proativo pro CLIENTE.
        if ($arqNotif === 'cron/followup.php' && str_contains($linha, "\$op['telefone']")) continue;
        // 01/10/2026, outra exceção legítima: reenviarLinkAssinaturaContratoMeta()
        // (includes/contratos.php) manda o LINK DE ASSINATURA pro
        // CLIENTE/COMPRADOR ($telefone, nunca o WhatsApp pessoal de
        // staff) — mensagem proativa que deve respeitar o toggle/canal
        // principal igual o resto dos envios ao cliente, não é
        // notificação interna.
        if ($arqNotif === 'includes/contratos.php' && str_contains($linha, '$telefone, $msg')) continue;
        $regressaoNotifInterna[] = $arqNotif . ':' . ($numLinha + 1);
    }
}
if ($regressaoNotifInterna) {
    falha('[notificacao-interna-sem-fallback-zapi] chamada bare a zapiEnviarTexto() voltou pra notificação interna (deveria ser zapiEnviarTextoInterno) em: ' . implode(', ', $regressaoNotifInterna));
} else {
    ok('[notificacao-interna-sem-fallback-zapi] limpo (todas as notificações internas usam zapiEnviarTextoInterno())');
}
if (!str_contains((string)file_get_contents($root . '/includes/whatsapp_config.php'), 'function zapiEnviarTextoInterno(')) {
    falha('[notificacao-interna-sem-fallback-zapi] zapiEnviarTextoInterno() não existe mais em includes/whatsapp_config.php');
} else {
    ok('[notificacao-interna-sem-fallback-zapi] zapiEnviarTextoInterno() presente em includes/whatsapp_config.php');
}

// Bug real 12/09/2026: rodízio de leads (includes/fila_leads.php) ordenado
// só por timestamp (ultimo_lead_recebido_em) empatava quando 2 leads
// chegavam no mesmo segundo (granularidade do SQLite) e caía sempre na
// mesma pessoa. Fix: contador monotônico (posicao_fila). Guard: a query
// de proximoDaFila() precisa ordenar por posicao_fila, não só timestamp.
$filaPath = $root . '/includes/fila_leads.php';
if (file_exists($filaPath)) {
    $conteudo = (string)file_get_contents($filaPath);
    if (!preg_match('/ORDER BY\s+posicao_fila/i', $conteudo)) {
        falha('[fila-leads-sem-posicao-fila] proximoDaFila() não ordena por posicao_fila — volta o empate de timestamp em rajada (bug real já corrigido uma vez)');
    } else {
        ok('[fila-leads-sem-posicao-fila] limpo');
    }
} else {
    aviso('includes/fila_leads.php não encontrado — guard pulado');
}

// Bug real 12/09/2026: depois da integração com Google Drive, um documento
// pode estar em arquivo_url (fallback local) OU drive_file_id (Drive,
// preferido). checklistFechamentoCompleto() só checava arquivo_url e
// bloqueava TODO fechamento em produção assim que o Drive fosse
// configurado. Mesmo bug apareceu em admin/oportunidade.php e
// public/documentos.php (badges de status) — corrigido nos 3 juntos.
// Guard: nenhum arquivo pode checar "arquivo_url" (truthy/vazio) sem
// também checar "drive_file_id" na mesma expressão/bloco próximo.
foreach (['includes/oportunidades.php', 'admin/oportunidade.php', 'public/documentos.php'] as $arquivoDoc) {
    $caminho = $root . '/' . $arquivoDoc;
    if (!file_exists($caminho)) { aviso("{$arquivoDoc} não encontrado — guard pulado"); continue; }
    $conteudo = (string)file_get_contents($caminho);
    // Acha cada ocorrência de "arquivo_url" e confere se "drive_file_id"
    // aparece nos 150 caracteres ao redor (mesma condição/bloco).
    preg_match_all("/arquivo_url/", $conteudo, $mAll, PREG_OFFSET_CAPTURE);
    $semDrive = [];
    foreach ($mAll[0] as [, $offset]) {
        $inicio = max(0, $offset - 150);
        $trecho = substr($conteudo, $inicio, 300);
        if (!str_contains($trecho, 'drive_file_id')) {
            $semDrive[] = (substr_count(substr($conteudo, 0, $offset), "\n") + 1);
        }
    }
    if ($semDrive) {
        falha("[documento-status-so-arquivo-url] {$arquivoDoc} checa arquivo_url sem drive_file_id por perto — linha(s): " . implode(', ', $semDrive));
    } else {
        ok("[documento-status-so-arquivo-url] {$arquivoDoc} limpo");
    }
}

// admin-pagina-sem-pwa guard — toda página cheia do admin (tem <html>, não é
// _bootstrap/_pwa_*/_notify.php/_scroll_restore.php/_acao_popup.php/
// _confirm_dialog.php/login) precisa incluir os partials de PWA,
// notificações, restauração de scroll, popup de ação E confirmação
// estilizada, senão a instalação como app, o sino de aviso de lead, o
// "preenchi algo e a página volta pro topo sozinha" (achado real 30/09/2026,
// ver admin/_scroll_restore.php), o "status da ação só aparece lá em
// cima, fora da tela" (achado real 30/09/2026, ver admin/_acao_popup.php),
// ou um `onsubmit="return confirmarAcao(...)"` numa página sem o <dialog>
// correspondente (mostraria erro de JS silencioso e o form nunca
// submeteria — ver admin/_confirm_dialog.php) quebram silenciosamente numa
// tela específica (mesmo tipo de bug do head_scripts nas landing pages do
// JurídicoSaaS: página com <head> próprio que não passa pelo snippet
// compartilhado).
$semPwa = [];
$parciais = ['_bootstrap.php', '_pwa_head.php', '_pwa_register.php', '_notify.php', '_scroll_restore.php', '_acao_popup.php', '_confirm_dialog.php', 'login.php', 'esqueci_senha.php', 'redefinir_senha.php'];
foreach (glob($root . '/admin/*.php') as $f) {
    $rel = str_replace($root . '/', '', $f);
    $base = basename($f);
    if (in_array($base, $parciais, true)) continue;
    $conteudo = (string)file_get_contents($f);
    if (!str_contains($conteudo, '<html')) continue; // não é página cheia (endpoint/ajax)
    $faltando = [];
    if (!str_contains($conteudo, '_pwa_head.php')) $faltando[] = 'pwa-head';
    if (!str_contains($conteudo, '_pwa_register.php')) $faltando[] = 'pwa-register';
    if (!str_contains($conteudo, '_notify.php')) $faltando[] = 'notify';
    if (!str_contains($conteudo, '_scroll_restore.php')) $faltando[] = 'scroll-restore';
    if (!str_contains($conteudo, '_acao_popup.php')) $faltando[] = 'acao-popup';
    if (!str_contains($conteudo, '_confirm_dialog.php')) $faltando[] = 'confirm-dialog';
    // 05/11/2026 — topbar única (admin/_topbar.php, CLAUDE_2.md A1): nunca
    // mais uma topbar copiada à mão numa página (links divergentes por tela).
    if (!str_contains($conteudo, '_topbar.php') || str_contains($conteudo, '<header class="topbar"')) $faltando[] = 'topbar-unica';
    if ($faltando) $semPwa[] = "{$rel} (falta " . implode('+', $faltando) . ')';
}
if ($semPwa) {
    falha('[admin-pagina-sem-pwa] página cheia do admin sem include de PWA/notificação — em: ' . implode(', ', $semPwa));
} else {
    ok('[admin-pagina-sem-pwa] limpo');
}

// topbar-vaza-variavel guard — 06/11/2026, achado real: admin/_topbar.php
// rodava no escopo da página e o foreach dele sobrescrevia $itens do
// checklist (admin/avaliacao.php → "Erro interno" em toda vistoria). O
// partial tem que rodar inteiro dentro de uma função.
$tbSrc = (string)@file_get_contents($root . '/admin/_topbar.php');
if (!preg_match('/^\(static function \(/m', $tbSrc) || !preg_match('/\}\)\(isset\(\$tbTitulo\)/', $tbSrc)) {
    falha('[topbar-vaza-variavel] admin/_topbar.php precisa rodar dentro de (static function (...) {...})(...) — senão sobrescreve variáveis da página');
} else {
    ok('[topbar-vaza-variavel] limpo');
}

// confirm-nativo-nao-substituido guard — 30/09/2026, "essa ações da para
// deixar ux bonito... acho feio" + "faz todo sistema": todo
// `onsubmit="return confirm(...)"` do admin/public foi trocado por
// `confirmarAcao(this, ...)` (admin/_confirm_dialog.php, dialog estilizado
// em vez da caixa cinza padrão do navegador) — nunca deveria voltar a
// aparecer um confirm() nativo cru num form novo/editado depois disso.
$confirmNativo = [];
foreach (array_merge(glob($root . '/admin/*.php'), glob($root . '/public/*.php')) as $f) {
    if (basename($f) === '_confirm_dialog.php') continue; // docblock cita o padrão antigo só de exemplo
    $conteudo = (string)file_get_contents($f);
    if (str_contains($conteudo, 'return confirm(')) {
        $confirmNativo[] = str_replace($root . '/', '', $f);
    }
}
if ($confirmNativo) {
    falha('[confirm-nativo-nao-substituido] use confirmarAcao(this, ...) em vez de confirm() nativo — em: ' . implode(', ', $confirmNativo));
} else {
    ok('[confirm-nativo-nao-substituido] limpo (todo confirm() nativo já foi trocado por confirmarAcao())');
}

// 30/09/2026 — conta WhatsApp Business da Fastcar foi desativada
// permanentemente pela Meta por "disparo em massa sem consentimento".
// Os 2 únicos pontos do projeto que mandavam mensagem PROATIVA automática
// pro cliente/lead sem ele ter escrito primeiro (cron/recuperacao_leads.php
// via includes/recuperacao_leads.php, e o bloco 3 de reengajamento em
// cron/followup.php) passaram a rotear TUDO por
// includes/whatsapp_conformidade.php::enviarAtivoComGate() — o gate central
// (flag global desligada por padrão, opt-in, opt-out, rate-limit, horário
// comercial, circuit breaker). Guard: nenhum dos 2 arquivos pode voltar a
// chamar zapiEnviarTexto()/zapiEnviarImagem() direto pro cliente, nem
// existir sem referenciar o gate — regressão aqui reabriria exatamente o
// padrão que causou o banimento.
// 09/11/2026: cron/followup.php saiu da lista — o follow-up da qualificação
// passou a sair pelo mesmo número da conversa (decisão do usuário), com as
// travas próprias em includes/followup_qualificacao.php (guard abaixo).
$arquivosEnvioAtivo = [
    $root . '/includes/recuperacao_leads.php',
];
$regressaoEnvioAtivo = [];
foreach ($arquivosEnvioAtivo as $arqEnvio) {
    if (!file_exists($arqEnvio)) continue;
    $conteudoEnvio = (string)file_get_contents($arqEnvio);
    $nomeCurtoEnvio = str_replace($root . '/', '', $arqEnvio);
    if (preg_match('/zapiEnviarTexto\(|zapiEnviarImagem\(/', $conteudoEnvio)) {
        $regressaoEnvioAtivo[] = "{$nomeCurtoEnvio} chama zapiEnviarTexto()/zapiEnviarImagem() direto (deveria ser enviarAtivoComGate())";
    }
    if (!str_contains($conteudoEnvio, 'enviarAtivoComGate(')) {
        $regressaoEnvioAtivo[] = "{$nomeCurtoEnvio} não referencia enviarAtivoComGate() — envio ativo sem gate de conformidade?";
    }
}
if ($regressaoEnvioAtivo) {
    falha('[envio-ativo-sem-gate-conformidade] ' . implode('; ', $regressaoEnvioAtivo));
} else {
    ok('[envio-ativo-sem-gate-conformidade] recuperação de leads passa pelo gate de conformidade');
}
$fuq = (string)@file_get_contents($root . '/includes/followup_qualificacao.php');
$faltaFuq = [];
foreach (['optout' => 'opt-out (SAIR)', 'iaPausada(' => 'IA pausada', 'automacaoDentroHorarioComercial(' => 'horário comercial',
          'FOLLOWUP_QUALIF_MAX_TENTATIVAS' => 'máximo de tentativas', 'FOLLOWUP_QUALIF_LIMITE_DIA' => 'limite diário'] as $marca => $rotulo) {
    if (!str_contains($fuq, $marca)) $faltaFuq[] = $rotulo;
}
$faltaFuq ? falha('[followup-qualificacao-sem-trava] includes/followup_qualificacao.php perdeu trava: ' . implode(', ', $faltaFuq))
          : ok('[followup-qualificacao-sem-trava] follow-up da qualificação mantém opt-out, IA pausada, horário, tentativas e limite diário');
if (!str_contains((string)file_get_contents($root . '/includes/whatsapp_conformidade.php'), 'function podeEnviarAtivo(')) {
    falha('[envio-ativo-sem-gate-conformidade] podeEnviarAtivo() não existe mais em includes/whatsapp_conformidade.php');
} else {
    ok('[envio-ativo-sem-gate-conformidade] podeEnviarAtivo() presente em includes/whatsapp_conformidade.php');
}

// install-sem-guard-cli — 28/10/2026: install/classificar_tipo_veiculo_ia.php foi
// aberto pela URL e estourou erro fatal (só faz sentido no terminal). Todo script
// de install/ precisa recusar execução via web.
$semCli = [];
foreach (glob($root . '/install/*.php') as $arqInst) {
    $cab = (string)file_get_contents($arqInst, false, null, 0, 6000);
    if (!str_contains($cab, 'PHP_SAPI') && !str_contains($cab, 'php_sapi_name')) $semCli[] = basename($arqInst);
}
$semCli ? falha('[install-sem-guard-cli] script de install/ roda pela URL — falta checar PHP_SAPI: ' . implode(', ', $semCli))
        : ok('[install-sem-guard-cli] todo install/*.php recusa execução via web');

// allowlist-silo-sem-notificacoes guard — 08/10/2026, achado real: o sino
// (admin/_notify.php) e o badge de status Z-API (admin/_zapi_status.php)
// são incluídos em TODA página cheia do admin e fazem fetch() pra
// admin/notificacoes.php/zapi_status_ajax.php — mas os 3 perfis siloed
// (avaliador/vendedor/financeiro, cada um com allowlist central própria
// em admin/_bootstrap.php) nunca tinham esses 2 arquivos na lista; o
// guard de página redirecionava (302) a chamada AJAX pra home do perfil,
// o fetch seguia o redirect, e JSON.parse() do HTML devolvido estourava —
// sino sempre mostrando "Falha ao carregar.", badge nunca atualizando.
// Mesma classe de bug já documentada aqui outras vezes ("relaxar o guard
// dentro do arquivo não basta sem atualizar o allowlist central").
$bootstrapSrc = (string)file_get_contents($root . '/admin/_bootstrap.php');
if (preg_match_all('/\$(permitidasVendedor|permitidasFin|permitidasAval)\s*=\s*\[(.*?)\];/s', $bootstrapSrc, $mArrays, PREG_SET_ORDER)) {
    $siloFaltando = [];
    foreach ($mArrays as $match) {
        [, $nomeVar, $corpo] = $match;
        foreach (['notificacoes.php', 'zapi_status_ajax.php'] as $endpoint) {
            if (!str_contains($corpo, "'{$endpoint}'")) {
                $siloFaltando[] = "\${$nomeVar} sem '{$endpoint}'";
            }
        }
    }
    if ($siloFaltando) {
        falha('[allowlist-silo-sem-notificacoes] sino/badge vão quebrar pra esse perfil — ' . implode(', ', $siloFaltando));
    } else {
        ok('[allowlist-silo-sem-notificacoes] limpo (notificacoes.php + zapi_status_ajax.php nos 3 allowlists siloed)');
    }
} else {
    falha('[allowlist-silo-sem-notificacoes] não achou os 3 arrays $permitidasVendedor/$permitidasFin/$permitidasAval em admin/_bootstrap.php — guard desatualizado?');
}

// Bug real 08/10/2026 ("Arrumar formato em reais dos fomularios"): vários
// formulários parseavam valor monetário digitado à mão com
// `(float)str_replace(',', '.', preg_replace('/[^\d,.-]/', '', $x))` —
// pra um valor BR típico com separador de milhar ("1.380,50") isso vira
// "1.380.50" (2 pontos), e o cast (float) para no 1º ponto extra, dando
// 1.38 em vez de 1380.50 — mesmo bug já documentado e corrigido em
// admin/oportunidade.php (01/10/2026). Sempre usar valorMonetario()
// (includes/security.php), que trata vírgula como decimal de verdade e
// ponto seguido de 3 dígitos como separador de milhar.
guard(
    'parse-monetario-manual-sem-valorMonetario',
    '/\(float\)\s*str_replace\(\s*\',\'\s*,\s*\'\.\'\s*,\s*preg_replace/',
    ['includes/security.php', 'tests/'],
    'Parse manual de valor monetário fora de valorMonetario() — quebra com separador de milhar BR (ex: "1.380,50" vira 1.38)'
);

// version.json precisa ser JSON válido e semver
$vj = json_decode((string)@file_get_contents($root . '/version.json'), true);
if (!$vj || empty($vj['version']) || !preg_match('/^\d+\.\d+\.\d+$/', $vj['version'])) {
    falha('[version.json] inválido, ausente ou versão fora do semver');
} else {
    ok("[version.json] válido (v{$vj['version']})");
}

// ─────────────────────────────────────────────────────────────
// 3. SCHEMA — colunas que o código usa existem no banco real
// ─────────────────────────────────────────────────────────────
echo "\n== 3. Schema do banco ==\n";
$dbPath = $root . '/database/fastcar.db';
if (!file_exists($dbPath)) {
    aviso('banco não encontrado — checks de schema pulados (normal em dev sem banco criado ainda)');
} else {
    try {
        $db = new PDO('sqlite:' . $dbPath);
        $temConfig = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='config'")->fetchColumn();
        if (!$temConfig) {
            aviso('banco vazio/de teste (sem tabela config) — checks de schema pulados');
        } else {
            // Colunas que já causaram (ou causariam) erro fatal se sumissem,
            // ou que código novo depende. Formato: tabela => [colunas obrigatórias]
            $esperado = [
                'clientes'                => ['cpf', 'rg', 'cnh', 'drive_folder_id', 'canal_origem'],
                'oportunidades'           => ['documentos_token', 'veiculo_placa', 'valor_fipe_referencia', 'contrato_assinado'],
                'oportunidade_documentos' => ['drive_file_id', 'arquivo_url', 'enviado_pelo_cliente'],
                'usuarios'                => ['disponivel', 'plantao_fim_expediente', 'posicao_fila'],
                'whatsapp_mensagens'      => ['usuario_id', 'zapi_message_id'],
                'contratos'               => ['zapsign_doc_token', 'drive_file_id', 'arquivo_url', 'status'],
                'zapi_instancias_consultores' => ['usuario_id', 'instance_id'],
            ];
            foreach ($esperado as $tabela => $colunas) {
                $existe = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='{$tabela}'")->fetchColumn();
                if (!$existe) { falha("tabela ausente: {$tabela}"); continue; }
                $cols = array_column($db->query("PRAGMA table_info({$tabela})")->fetchAll(PDO::FETCH_ASSOC), 'name');
                $faltam = array_diff($colunas, $cols);
                if ($faltam) falha("colunas ausentes em {$tabela}: " . implode(', ', $faltam));
                else ok("{$tabela}: colunas críticas ok");
            }
        }
    } catch (Throwable $e) {
        aviso('erro ao abrir banco: ' . $e->getMessage());
    }
}

// ─────────────────────────────────────────────────────────────
// 4. PERFORMANCE (velocidade) — PRAGMAs de leitura + índices críticos
// ─────────────────────────────────────────────────────────────
echo "\n== 4. Performance (velocidade) ==\n";

// PRAGMAs de leitura (includes/db.php::getDB()) — 29/09/2026, "melhora
// desempenho velocidade do sistema". synchronous=NORMAL/cache_size/
// temp_store=MEMORY nunca persistem no arquivo do banco (diferente de
// journal_mode=WAL) — precisam ser reaplicados em TODA conexão. Se
// sumirem daqui num refactor futuro, o banco volta a fazer fsync a cada
// commit e ordenar em disco em vez de RAM, sem nenhum erro visível, só
// mais lento — exatamente o tipo de regressão silenciosa que esse guard
// existe pra pegar.
$dbPhpPath = $root . '/includes/db.php';
if (file_exists($dbPhpPath)) {
    $conteudo = (string)file_get_contents($dbPhpPath);
    $pragmasEsperados = [
        'synchronous=NORMAL' => 'PRAGMA synchronous=NORMAL',
        'cache_size'         => 'PRAGMA cache_size=',
        'temp_store=MEMORY'  => 'PRAGMA temp_store=MEMORY',
    ];
    $faltandoPragma = [];
    foreach ($pragmasEsperados as $nome => $trecho) {
        if (!str_contains($conteudo, $trecho)) $faltandoPragma[] = $nome;
    }
    if ($faltandoPragma) {
        falha('[db-sem-pragma-performance] includes/db.php sem PRAGMA de performance: ' . implode(', ', $faltandoPragma) . ' (getDB() precisa reaplicar em toda conexão, nunca persistem no arquivo do banco)');
    } else {
        ok('[db-sem-pragma-performance] limpo (synchronous/cache_size/temp_store presentes)');
    }
} else {
    aviso('includes/db.php não encontrado — guard de PRAGMA pulado');
}

// Índices críticos que já causaram lenteza real (queries mais repetidas
// do sistema) — 29/09/2026, "vamos melhora desempenho velocidade do
// sistema". Cada índice precisa existir nos DOIS lugares: install/schema.sql
// (fresh install) E install/migrar.php (produção já rodando, idempotente
// via CREATE INDEX IF NOT EXISTS) — nunca só um dos dois, senão instalação
// nova e banco de produção já existente divergem silenciosamente.
$indicesEsperados = [
    'idx_oportunidades_responsavel'  => 'carteira do consultor (WHERE responsavel_id=? AND etapa IN(...)), rodada em toda carga de admin/index.php pra quem não é super_admin/supervisor',
    'idx_oportunidades_created'      => 'ordenação/filtro por data de entrada do lead (?filtro=hoje/ontem/semana, desempate de ORDER BY)',
    'idx_oportunidades_tipo_veiculo' => 'aba de filtro por tipo de veículo em admin/index.php',
    'idx_vendas_responsavel'         => 'mesma query de carteira, lado do pipeline de vendas',
    'idx_fin_lancamentos_vencimento' => 'finRecalcularAtrasados() — roda em toda carga de admin/financeiro.php/financeiro-lancamentos.php/promissorias.php, full table scan sem esse índice',
    'idx_vendas_comprador_telefone'  => 'listarConversasVendas() (WhatsApp Box de vendas, polling 5s) — sem esse índice, SCAN vendas inteira a cada poll',
    'idx_fin_lanc_data_efetiva'      => 'índice de expressão — carregamento padrão de admin/financeiro-lancamentos.php filtra por COALESCE(data_pagamento,data_vencimento,created_at), nenhum índice de coluna simples ajuda expressão computada',
    'idx_fin_lanc_data_pgto_venc'    => 'índice de expressão — finSoma() do dashboard financeiro (4x por visita) + financeiro_extrato.php/financeiro_dre.php filtram por COALESCE(data_pagamento,data_vencimento)',
    'idx_veiculo_avaliacoes_status_concluida' => 'listarAvaliacoesConcluidas() sem filtro de avaliador (super_admin/supervisor em admin/avaliacoes.php) — SCAN completo + sort em disco sem esse índice, medido 37x mais lento que com ele',
];
foreach (['install/schema.sql', 'install/migrar.php'] as $arquivoIdx) {
    $caminhoIdx = $root . '/' . $arquivoIdx;
    if (!file_exists($caminhoIdx)) { aviso("{$arquivoIdx} não encontrado — guard de índices pulado"); continue; }
    $conteudo = (string)file_get_contents($caminhoIdx);
    $faltandoIdx = [];
    foreach (array_keys($indicesEsperados) as $nomeIdx) {
        if (!str_contains($conteudo, $nomeIdx)) $faltandoIdx[] = $nomeIdx;
    }
    if ($faltandoIdx) {
        falha("[indices-criticos-ausentes] {$arquivoIdx} sem: " . implode(', ', $faltandoIdx));
    } else {
        ok("[indices-criticos-ausentes] {$arquivoIdx} limpo");
    }
}

// Confirma que os índices existem de verdade no banco (não só no SQL) —
// mesmo racional da seção 3 (colunas): útil se algum dia schema.sql for
// editado sem rodar migrar.php contra um banco já existente. Reaproveita
// a conexão $db já aberta na seção 3, se disponível.
if (isset($db) && $db instanceof PDO) {
    $idxReais = array_column($db->query("SELECT name FROM sqlite_master WHERE type='index'")->fetchAll(PDO::FETCH_ASSOC), 'name');
    $faltandoNoBanco = array_diff(array_keys($indicesEsperados), $idxReais);
    if ($faltandoNoBanco) {
        falha('[indices-criticos-ausentes-no-banco] existem no SQL mas não no banco real (rodar php install/migrar.php): ' . implode(', ', $faltandoNoBanco));
    } else {
        ok('[indices-criticos-ausentes-no-banco] todos presentes no banco real');
    }
}

// Anti-padrão "última mensagem por telefone" via subquery correlacionada
// (WHERE m.id = (SELECT MAX(id) FROM whatsapp_mensagens WHERE telefone=m.telefone))
// — 29/09/2026, achado via EXPLAIN QUERY PLAN nos 3 WhatsApp Box (compra/
// vendas/financeiro, todos com polling de 5s): forçava SCAN da tabela
// inteira a cada linha, mesmo com índice em telefone. Reescrito pro
// padrão JOIN (SELECT telefone, MAX(id)... GROUP BY telefone) — vira
// SCAN ... USING COVERING INDEX, sem tocar a tabela. Guard evita alguém
// reintroduzir o padrão lento copiando um dos 3 arquivos de novo.
$arquivosInbox = ['includes/whatsapp_inbox.php', 'includes/vendas_inbox.php', 'includes/financeiro_inbox.php'];
$comAntiPadrao = [];
foreach ($arquivosInbox as $arqInbox) {
    $caminhoInbox = $root . '/' . $arqInbox;
    if (!file_exists($caminhoInbox)) continue;
    if (preg_match('/WHERE\s+m\.id\s*=\s*\(SELECT MAX\(id\)/i', (string)file_get_contents($caminhoInbox))) {
        $comAntiPadrao[] = $arqInbox;
    }
}
if ($comAntiPadrao) {
    falha('[whatsapp-inbox-subquery-correlacionada] voltou o padrão lento (SCAN full table por poll): ' . implode(', ', $comAntiPadrao));
} else {
    ok('[whatsapp-inbox-subquery-correlacionada] limpo (os 3 inboxes usam JOIN por índice, não subquery correlacionada)');
}

// Kill switch Z-API/Meta desativados, 12/10/2026 ("desativar definitivo
// zpi... desabilitar meta zpi") — whatsappZapiMetaDesativado()
// (includes/whatsapp_config.php) é o portão único que bloqueia QUALQUER
// chamada real a Z-API/Meta oficial (principal, vendas, financeiro,
// notificação interna, resposta do mesmo turno, busca de contato) assim
// que ligado — default 'true' quando a config nunca foi salva, mesmo
// padrão já usado por zapcarDesativadoManualmente(). Guard garante que
// nenhum refactor futuro remova a checagem de dentro de uma dessas
// funções sem ninguém perceber — sem o guard, a regressão nunca gera
// erro nenhum, só volta a bater silenciosamente em Z-API/Meta.
function _smokeExtrairCorpoFuncao(string $conteudo, string $nomeFuncao): ?string {
    if (!preg_match('/function\s+' . preg_quote($nomeFuncao, '/') . '\s*\([^)]*\)[^{]*\{/', $conteudo, $m, PREG_OFFSET_CAPTURE)) {
        return null;
    }
    $inicioCorpo = $m[0][1] + strlen($m[0][0]);
    $profundidade = 1;
    $len = strlen($conteudo);
    for ($i = $inicioCorpo; $i < $len; $i++) {
        if ($conteudo[$i] === '{') $profundidade++;
        elseif ($conteudo[$i] === '}') {
            $profundidade--;
            if ($profundidade === 0) {
                return substr($conteudo, $inicioCorpo, $i - $inicioCorpo);
            }
        }
    }
    return null;
}
$whatsappConfigPath = $root . '/includes/whatsapp_config.php';
$whatsappEvolutionPath = $root . '/includes/whatsapp_evolution.php';
if (!file_exists($whatsappConfigPath) || !str_contains((string)file_get_contents($whatsappConfigPath), 'function whatsappZapiMetaDesativado(')) {
    falha('[kill-switch-zapi-meta-ausente] whatsappZapiMetaDesativado() não existe mais em includes/whatsapp_config.php');
} else {
    ok('[kill-switch-zapi-meta-ausente] whatsappZapiMetaDesativado() presente');
}
if (file_exists($whatsappConfigPath)) {
    $conteudoWhatsappConfig = (string)file_get_contents($whatsappConfigPath);
    $funcoesComGate = [
        'zapiEnviarTexto', 'zapiEnviarImagem', 'zapiEnviarVideo', 'zapiEnviarAudio',
        'zapiEnviarDocumento', 'zapiEnviarTextoInterno', 'zapiBuscarContato', 'zapiEnviarTextoPeloCanal',
    ];
    $semGate = [];
    foreach ($funcoesComGate as $nomeFuncaoGate) {
        $corpo = _smokeExtrairCorpoFuncao($conteudoWhatsappConfig, $nomeFuncaoGate);
        if ($corpo === null) {
            $semGate[] = $nomeFuncaoGate . ' (função não encontrada)';
        } elseif (!str_contains($corpo, 'whatsappZapiMetaDesativado(') && !str_contains($corpo, 'evolutionEhProviderPrincipal(') && !str_contains($corpo, 'evolutionConfigured')) {
            $semGate[] = $nomeFuncaoGate;
        }
    }
    if ($semGate) {
        falha('[kill-switch-zapi-meta-sem-gate] função(ões) sem checagem do kill switch/Evolution: ' . implode(', ', $semGate));
    } else {
        ok('[kill-switch-zapi-meta-sem-gate] todas as 8 funções de envio/busca respeitam o kill switch ou já desviam pra Evolution');
    }
}
if (!file_exists($whatsappEvolutionPath) || !str_contains((string)file_get_contents($whatsappEvolutionPath), 'whatsappZapiMetaDesativado()')) {
    falha('[kill-switch-evolution-principal-sem-gate] evolutionEhProviderPrincipal() não referencia mais whatsappZapiMetaDesativado() em includes/whatsapp_evolution.php');
} else {
    ok('[kill-switch-evolution-principal-sem-gate] evolutionEhProviderPrincipal() continua checando o kill switch');
}

// Cache do access_token do Google Drive, 12/10/2026 ("pessoal está com
// dificuldade de gravar enviar áudio - está demorando enviar") —
// GoogleDrive::authenticate() roda em TODA operação de Drive (upload de
// áudio/foto/documento no WhatsApp Box, download, criar pasta...); sem
// cache, cada chamada paga um round-trip inteiro novo pro OAuth do Google
// mesmo o token anterior ainda valendo por até 1h. Guard garante que um
// refactor futuro não remova a checagem de cache de dentro do corpo de
// authenticate() sem ninguém perceber — sem o guard, a regressão nunca
// gera erro nenhum, só volta a deixar todo envio de mídia mais lento.
$googleDrivePath = $root . '/includes/google_drive.php';
if (!file_exists($googleDrivePath)) {
    falha('[google-drive-token-sem-cache] includes/google_drive.php não existe mais');
} else {
    $conteudoGoogleDrive = (string)file_get_contents($googleDrivePath);
    $corpoAuthenticate = _smokeExtrairCorpoFuncao($conteudoGoogleDrive, 'authenticate');
    if ($corpoAuthenticate === null) {
        falha('[google-drive-token-sem-cache] GoogleDrive::authenticate() não encontrada');
    } elseif (!str_contains($corpoAuthenticate, 'tokenCacheKey') || !str_contains($corpoAuthenticate, 'getConfig($chaveCache)')) {
        falha('[google-drive-token-sem-cache] authenticate() voltou a bater no OAuth do Google sem checar o cache de token primeiro');
    } else {
        ok('[google-drive-token-sem-cache] GoogleDrive::authenticate() continua checando o cache antes de gerar token novo');
    }
}

// ─────────────────────────────────────────────────────────────
echo "\n══════════════════════════════════\n";
if ($falhas) {
    echo "❌ SMOKE FALHOU: {$falhas} falha(s), {$avisos} aviso(s) — NÃO commitar/deployar\n";
    exit(1);
}
echo "✅ SMOKE OK ({$avisos} aviso(s)) — seguro pra commit\n";
exit(0);
