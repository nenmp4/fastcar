<?php
/**
 * Helpers de mensagens do WhatsApp — usados pelo webhook (e por qualquer
 * outra rota que precise ler/gravar o histórico da conversa, ex: admin
 * mandando mensagem manual pro cliente).
 */

require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/security.php';
require_once dirname(__DIR__, 2) . '/includes/oportunidades.php';
require_once dirname(__DIR__, 2) . '/includes/zapi_instancias.php';
require_once dirname(__DIR__, 2) . '/includes/whatsapp_config.php';
require_once dirname(__DIR__, 2) . '/includes/whatsapp_oficial.php'; // oficialBaixarMidiaRecebida() — mídia recebida via canal Meta
require_once dirname(__DIR__, 2) . '/includes/whatsapp_evolution.php'; // evolutionBaixarMidiaRecebida() — mídia recebida via canal Evolution
require_once dirname(__DIR__, 2) . '/includes/ia_qualificacao.php';
require_once dirname(__DIR__, 2) . '/includes/documentos.php'; // salvarArquivoGeradoComoDocumento() — mídia recebida (áudio/imagem/vídeo)
require_once dirname(__DIR__, 2) . '/includes/whatsapp_conformidade.php'; // whatsappTextoEhOptOut()/registrarOptOut()

// Segundos de silêncio esperados antes da IA responder — evita o bot
// respondendo picotado quando o cliente manda várias mensagens curtas em
// sequência (ex: "Oi" / "quero vender meu carro" / "é um Onix 2019" como 3
// mensagens separadas em poucos segundos: sem isso, o bot respondia à
// primeira sozinha, com jeito de robô mal escutando). `0` desliga (usado
// pelo simulador de CLI — não faz sentido esperar segundos numa conversa
// digitada linha a linha ao vivo).
// 12/11/2026 — subiu pra 10-15s e voltou pra 4s no mesmo dia ("antes
// qualificava certinho"); jitter 0 mantém o comportamento original.
if (!defined('WHATSAPP_DEBOUNCE_SEGUNDOS')) define('WHATSAPP_DEBOUNCE_SEGUNDOS', 4);
if (!defined('WHATSAPP_DEBOUNCE_JITTER')) define('WHATSAPP_DEBOUNCE_JITTER', 0);

// Tamanho máximo de mídia (áudio/imagem/vídeo) baixada pra mandar pro
// Gemini — a API só aceita `inlineData` base64 até por volta de 20MB;
// acima disso precisaria da Files API (não implementada). Vídeo de
// WhatsApp é o caso mais provável de estourar isso; corta o download
// cedo em vez de baixar um arquivo grande só pra descartar depois.
if (!defined('WHATSAPP_MIDIA_MAX_BYTES')) define('WHATSAPP_MIDIA_MAX_BYTES', 20 * 1024 * 1024);

/**
 * Já processamos esse messageId antes? Checagem antecipada pra dedup de
 * webhook reenviado (Z-API pode reentregar o mesmo evento em timeout/retry)
 * — evita reprocessar lógica (criar oportunidade, etc) de graça. A gravação
 * em si (registrarMensagem) também é protegida via INSERT OR IGNORE contra
 * corrida entre duas requests concorrentes do mesmo messageId.
 */
function jaProcessado(string $messageId): bool {
    if (!$messageId) return false;
    $db = getDB();
    $stmt = $db->prepare("SELECT 1 FROM whatsapp_mensagens WHERE zapi_message_id = ? LIMIT 1");
    $stmt->execute([$messageId]);
    if ($stmt->fetchColumn()) return true;
    // Mensagem excluída do sistema pela equipe (27/11/2026): reentrega do webhook
    // ou "puxar conversas antigas" nunca trazem ela de volta.
    return getConfig('wpp_msg_excluida_' . sha1($messageId)) === '1';
}

/**
 * Extrai o texto de um payload de webhook Z-API, conforme o tipo de
 * mensagem. Retorna null quando é mídia sem suporte de leitura ainda
 * (áudio/imagem/documento) — quem chama decide o que fazer (salvar
 * marcador, ignorar, etc).
 */
function extrairTexto(array $payload): ?string {
    if (isset($payload['text']['message'])) return (string)$payload['text']['message'];
    if (isset($payload['button']['message'])) return (string)$payload['button']['message'];
    if (isset($payload['listResponseMessage']['message'])) return (string)$payload['listResponseMessage']['message'];
    return null;
}

/**
 * Extrai a atribuição de anúncio (bloco 1 do funil) de um clique em
 * anúncio "Clique para WhatsApp" do Meta — decisão confirmada com o Jean
 * (pendência #5 do CLAUDE.md).
 *
 * 18/09/2026, achado real: `admin/origem_leads.php` mostrando 137/137
 * oportunidades como "(direto / sem anúncio)" mesmo com campanhas reais
 * rodando no Meta Ads Manager (confirmado com o usuário — "sim, tem
 * clique de anúncio real chegando"). Causa raiz: a 1ª versão só checava
 * `referral`/`message.referral` — esse é o formato da WhatsApp **Cloud
 * API oficial** da Meta (BSP registrado, webhook direto do Graph API). A
 * Z-API **não é isso**: ela conecta via protocolo padrão do WhatsApp
 * (WhatsApp Web/multi-device, o mesmo que qualquer app comum usa), nunca
 * recebe o objeto `referral` da Meta. O clique em anúncio chega por um
 * mecanismo diferente, que faz parte do PRÓPRIO protocolo do WhatsApp (é
 * o que desenha aquele card de preview do anúncio em cima da 1ª mensagem,
 * em qualquer WhatsApp comum) — confirmado via busca na documentação
 * real da Z-API: `contextInfo.externalAdReply`
 * (`title`, `body`, `sourceType: "ad"`, `sourceId`, `sourceUrl`,
 * `ctwaClid`, `mediaType`...), não `referral`. Formato só confirmado via
 * busca (o domínio da doc está bloqueado pra leitura direta neste
 * sandbox, mesma limitação de sempre) — nunca contra uma instância real
 * ainda, então mantém tolerância a variação de formato: aceita
 * `contextInfo` tanto na raiz do payload quanto dentro de `message`
 * (mesma cautela já usada nos outros campos incertos deste arquivo), e
 * preserva o `referral` antigo como fallback secundário (nunca faz mal
 * manter, e cobre o caso de a Z-API mudar de mecanismo ou o projeto trocar
 * de provedor no futuro pra um BSP oficial). Nunca lança: sem nenhum dos
 * dois formatos, retorna tudo vazio (contato direto) — nunca inventa
 * atribuição que não veio no evento.
 *
 * 29/09/2026, CPL das campanhas Meta ("registrar de qual anúncio veio cada
 * lead e quanto cada campanha gastou") — `anuncio_origem` deixou de aceitar
 * `ctwaClid`/`ctwa_clid` como fallback quando não vem `sourceId`/`source_id`:
 * pra cruzar com `anuncio_gasto_diario.ad_id` (puxado da Marketing API,
 * sempre o ad_id de verdade) o campo precisa ser SEMPRE o ad_id ou vazio —
 * nunca um ctwa_clid disfarçado de ad_id, que nunca bateria com nada no
 * relatório de custo. `ctwa_clid` agora sai num campo próprio (nunca lido
 * antes desta mudança), junto dos outros campos crus que
 * `registrarLeadOrigemAnuncio()` usa pra alimentar `lead_origem_anuncio`
 * (histórico completo de todo clique, não só o mais recente).
 */
function extrairOrigemAnuncio(array $payload): array {
    $contextInfo = $payload['contextInfo'] ?? $payload['message']['contextInfo'] ?? [];
    $ad = $contextInfo['externalAdReply'] ?? $payload['externalAdReply'] ?? null;

    if (is_array($ad) && (!empty($ad['sourceId']) || ($ad['sourceType'] ?? '') === 'ad')) {
        $adId = (string)($ad['sourceId'] ?? '');
        return [
            'canal_origem' => 'meta_ads',
            // title é o texto do anúncio exibido — mais legível que só um ID
            // pra identificar "de qual campanha" na hora de olhar o relatório.
            'campanha_origem' => (string)($ad['title'] ?? ''),
            'anuncio_origem' => $adId,
            'ad_id' => $adId,
            'ctwa_clid' => (string)($ad['ctwaClid'] ?? ''),
            'source_type' => (string)($ad['sourceType'] ?? ''),
            'headline' => (string)($ad['title'] ?? ''),
            'corpo' => (string)($ad['body'] ?? ''),
            'source_url' => (string)($ad['sourceUrl'] ?? ''),
            'media_type' => (string)($ad['mediaType'] ?? ''),
        ];
    }

    // Formato da WhatsApp Cloud API oficial (referral) — canal PRINCIPAL
    // desde 25/09/2026 (includes/whatsapp_oficial.php), confirmado real em
    // produção; a Z-API não usa isso (ver comentário acima), mantido por
    // segurança/portabilidade entre os 2 provedores.
    $referral = $payload['referral'] ?? $payload['message']['referral'] ?? null;
    if (is_array($referral) && !empty($referral['source_id'])) {
        $adId = (string)($referral['source_id'] ?? '');
        return [
            'canal_origem' => 'meta_ads',
            'campanha_origem' => (string)($referral['headline'] ?? ''),
            'anuncio_origem' => $adId,
            'ad_id' => $adId,
            'ctwa_clid' => (string)($referral['ctwa_clid'] ?? ''),
            'source_type' => (string)($referral['source_type'] ?? ''),
            'headline' => (string)($referral['headline'] ?? ''),
            'corpo' => (string)($referral['body'] ?? ''),
            'source_url' => (string)($referral['source_url'] ?? ''),
            'media_type' => (string)($referral['media_type'] ?? ''),
        ];
    }

    // Sinal parcial (contextInfo indica que a mensagem veio de um clique de
    // anúncio — conversionSource/entryPointConversionSource — mas sem os
    // campos que a gente lê pra title/sourceId) — loga o bloco cru, mesmo
    // padrão de logDiagnosticoMidiaZapi(), pra ajustar o parsing sem
    // chutar de novo na próxima vez que acontecer.
    if (!empty($contextInfo['conversionSource']) || !empty($contextInfo['entryPointConversionSource'])) {
        logDiagnosticoOrigemAnuncio($contextInfo);
        return ['canal_origem' => 'meta_ads', 'campanha_origem' => '', 'anuncio_origem' => ''];
    }

    return ['canal_origem' => '', 'campanha_origem' => '', 'anuncio_origem' => ''];
}

/**
 * Grava 1 linha em lead_origem_anuncio (histórico completo de todo clique
 * de anúncio, não só first/last-touch) e atualiza o last-touch em
 * clientes/vendas — 29/09/2026, CPL. Chamada de dentro de
 * processarMensagemZapi() (compra) e processarMensagemVendasZapi() (venda),
 * logo depois de criarOuAbrirOportunidade()/criarOuAbrirVendaLead(), que já
 * grava o first-touch (nunca mexido aqui).
 *
 * Só grava quando $origem tem sinal de anúncio de verdade (canal_origem
 * === 'meta_ads') — mensagem sem clique de anúncio por trás não tem nada
 * útil pra registrar aqui, mesmo critério do "se existir" do spec original.
 * Idempotente por wamid (UNIQUE) — INSERT OR IGNORE, nunca duplica se a
 * Meta reenviar o mesmo webhook. Nunca lança — best-effort, mesmo padrão
 * de notificarNovoLeadWhatsapp() e afins (nunca pode quebrar o fluxo
 * principal de qualificação por causa de atribuição de anúncio).
 */
function registrarLeadOrigemAnuncio(array $payload, string $telefone, array $origem, ?int $clienteId = null, ?int $vendaId = null): void {
    if (($origem['canal_origem'] ?? '') !== 'meta_ads') return;
    $wamid = (string)($payload['messageId'] ?? '');
    if ($wamid === '') return;

    try {
        $db = getDB();
        $agora = date('Y-m-d H:i:s');
        $db->prepare("
            INSERT OR IGNORE INTO lead_origem_anuncio
                (cliente_id, venda_id, telefone, wamid, source_type, ad_id, ctwa_clid, headline, corpo, source_url, media_type, recebido_em)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $clienteId, $vendaId, $telefone, $wamid,
            (string)($origem['source_type'] ?? ''),
            (string)($origem['ad_id'] ?? ''),
            (string)($origem['ctwa_clid'] ?? ''),
            (string)($origem['headline'] ?? ''),
            (string)($origem['corpo'] ?? ''),
            (string)($origem['source_url'] ?? ''),
            (string)($origem['media_type'] ?? ''),
            $agora,
        ]);

        // Last-touch — sempre sobrescreve, diferente do first-touch já
        // gravado por criarOuAbrirOportunidade()/criarOuAbrirVendaLead().
        $tabela = $clienteId !== null ? 'clientes' : ($vendaId !== null ? 'vendas' : null);
        $id = $clienteId ?? $vendaId;
        if ($tabela !== null && $id !== null) {
            $db->prepare("UPDATE {$tabela} SET origem_ad_id_last = ?, origem_ctwa_clid = ?, origem_atualizada_em = ? WHERE id = ?")
               ->execute([(string)($origem['ad_id'] ?? ''), (string)($origem['ctwa_clid'] ?? ''), $agora, $id]);
        }
    } catch (Throwable $e) {
        // best-effort — atribuição de anúncio nunca pode derrubar o webhook.
    }
}

/** Log de diagnóstico — mesmo padrão de logDiagnosticoMidiaZapi(), pra
 *  descobrir o formato exato quando um sinal parcial de anúncio aparece
 *  sem bater com o parsing atual. Remover depois que o formato real for
 *  confirmado contra um clique de anúncio de verdade. */
function logDiagnosticoOrigemAnuncio($contextInfo): void {
    try {
        $dir = dirname(__DIR__, 2) . '/storage/logs';
        if (!is_dir($dir)) mkdir($dir, 0755, true);
        $linha = '[' . date('Y-m-d H:i:s') . '] contextInfo='
            . json_encode($contextInfo, JSON_UNESCAPED_UNICODE) . "\n";
        file_put_contents($dir . '/whatsapp_origem_anuncio_debug.log', $linha, FILE_APPEND);
    } catch (Throwable $e) {
        // diagnóstico nunca pode quebrar o fluxo principal
    }
}

/** Nome legível do tipo de mídia recebida, pra registrar um marcador no histórico. */
function tipoMidia(array $payload): string {
    foreach (['image', 'audio', 'video', 'document', 'sticker', 'location', 'contact'] as $tipo) {
        if (isset($payload[$tipo])) return $tipo;
    }
    return 'desconhecido';
}

/**
 * URL de download de áudio/imagem no payload — nome exato do campo ainda
 * não confirmado contra uma instância Z-API real (mesma ressalva do resto
 * do payload, CLAUDE.md → "a validar em produção"), por isso tenta as
 * variações mais prováveis em vez de travar num nome só.
 */
function extrairUrlMidia(array $payload, string $tipo): ?string {
    $bloco = $payload[$tipo] ?? null;
    if (!is_array($bloco)) return null;
    foreach (["{$tipo}Url", 'url', 'mediaUrl', 'link'] as $campo) {
        if (!empty($bloco[$campo])) return (string)$bloco[$campo];
    }
    // Nenhum dos nomes prováveis bateu — achado real (15/09/2026, "inbox
    // ainda não está aparecendo as imagens"): loga o bloco cru pra
    // descobrir o nome de verdade na próxima mídia real, em vez de
    // continuar chutando às cegas (ver CLAUDE.md "a validar em produção").
    logDiagnosticoMidiaZapi($tipo, 'campo_url_nao_encontrado', $bloco);
    return null;
}

/**
 * Log de diagnóstico temporário pra descobrir o formato real do payload de
 * mídia da Z-API — nunca confirmado contra uma instância real (ver
 * CLAUDE.md "a validar em produção"). Só grava quando algo no caminho de
 * mídia falha (campo de URL não bate, download falha), pra não poluir o
 * log em uso normal. Remover depois que o formato real for confirmado e
 * extrairUrlMidia()/baixarMidiaZapi() forem travados no campo certo.
 */
function logDiagnosticoMidiaZapi(string $tipo, string $motivo, $detalhe): void {
    try {
        $dir = dirname(__DIR__, 2) . '/storage/logs';
        if (!is_dir($dir)) mkdir($dir, 0755, true);
        $linha = '[' . date('Y-m-d H:i:s') . "] tipo={$tipo} motivo={$motivo} detalhe="
            . json_encode($detalhe, JSON_UNESCAPED_UNICODE) . "\n";
        file_put_contents($dir . '/whatsapp_midia_debug.log', $linha, FILE_APPEND);
    } catch (Throwable $e) {
        // diagnóstico nunca pode quebrar o fluxo principal
    }
}

/** mimeType declarado no payload da mídia, com fallback razoável por tipo. */
function mimeMidia(array $payload, string $tipo, string $default): string {
    $bloco = $payload[$tipo] ?? [];
    return (string)($bloco['mimeType'] ?? $default);
}

/**
 * Baixa áudio/imagem/vídeo do payload da Z-API — bytes crus, ou null se
 * não deu por qualquer motivo (download falhou, arquivo grande demais).
 * Usado tanto pra alimentar o Gemini (descreverMidiaComGemini()) quanto
 * pra SALVAR a mídia de verdade (salvarMidiaWhatsappRecebida()) — reaproveita
 * o mesmo download pros dois em vez de baixar 2x.
 *
 * Vídeo (15/09/2026, pedido do José/Jean — "receber mídias áudio, imagem
 * e vídeo, se cliente mandar, agente olhar") pode passar fácil dos ~20MB
 * que a API do Gemini aceita inline (acima disso precisaria da Files API,
 * não implementada) e o download síncrono dentro do webhook não pode
 * ficar esperando um arquivo enorme. `WHATSAPP_MIDIA_MAX_BYTES` (20MB)
 * corta o download cedo (CURLOPT_RANGE, evita baixar o arquivo inteiro só
 * pra descartar) — arquivo grande demais cai no mesmo caminho de "não deu
 * pra processar" (reconhecimento simples), nunca trava nem estoura memória.
 */
function baixarMidiaZapi(string $url, string $tipo): ?string {
    if (!$url) return null;
    try {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $tipo === 'video' ? 40 : 20,
            CURLOPT_RANGE => '0-' . (WHATSAPP_MIDIA_MAX_BYTES - 1),
        ]);
        $conteudo = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErro = curl_error($ch);
        curl_close($ch);
        // 200 = servidor ignorou o Range e mandou tudo (ainda aceitável se
        // coube no limite); 206 = respeitou o corte parcial.
        if (!in_array($http, [200, 206], true) || !$conteudo) {
            logDiagnosticoMidiaZapi($tipo, 'download_falhou', [
                'url' => $url, 'http' => $http, 'curl_erro' => $curlErro,
            ]);
            return null;
        }
        if (strlen($conteudo) >= WHATSAPP_MIDIA_MAX_BYTES) {
            logDiagnosticoMidiaZapi($tipo, 'arquivo_grande_demais', ['url' => $url]);
            return null;
        }
        return $conteudo;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Pede pro Gemini transcrever (áudio) ou descrever (imagem/vídeo) os bytes
 * já baixados — retorna o texto resultante, ou '' se não deu (sem chave
 * Gemini configurada, ou a chamada falhou). Nunca lança: mídia é sempre
 * melhor esforço, mesmo espírito de enviarEmail()/geminiRegistrarTokens()
 * — se falhar, quem chama trata como mídia não descrita (mas ainda pode
 * ter sido SALVA por baixarMidiaZapi()+salvarMidiaWhatsappRecebida(), os
 * dois são independentes).
 */
function descreverMidiaComGemini(string $bytes, string $mimeType, string $tipo): string {
    try {
        $geminiKey = getConfig('gemini_api_key') ?: '';
        if (!$geminiKey || !$bytes) return '';
        // 23/10/2026, documento recebido do cliente (ver chamador em
        // processarMensagemZapi()) nunca passa por aqui — sem isso, o
        // fallback `$prompts[$tipo] ?? $prompts['image']` mais abaixo
        // mandaria o PDF/doc pro Gemini com o prompt de FOTO (regra #3 do
        // CLAUDE.md: nunca inventar/chutar resultado — "document" não tem
        // prompt próprio de propósito, nunca cai no de imagem por engano).
        if ($tipo === 'document') return '';

        // Identifica o TIPO de veículo explicitamente (carro, moto,
        // caminhonete, van, caminhão etc) em vez de só "o veículo" —
        // achado real (15/09/2026, "ela identificar moto também"): a
        // Fastcar compra carro E moto financiados, então o prompt não pode
        // enviesar a descrição pra um carro por padrão.
        $prompts = [
            'audio' => 'Transcreva literalmente o que a pessoa fala neste áudio, em português do Brasil. Responda só com a transcrição, sem comentário nenhum antes ou depois.',
            'image' => 'Identifique o tipo de veículo nesta foto (carro, moto, caminhonete, van, caminhão etc) e descreva em 1-2 frases curtas: marca/modelo se der pra identificar, cor, estado aparente de conservação. Se for uma moto, identifique como moto explicitamente (não trate como carro). Se a imagem não for de um veículo, diga em poucas palavras o que é. Responda em português, direto, sem introdução tipo "a imagem mostra".',
            'video' => 'Identifique o tipo de veículo neste vídeo (carro, moto, caminhonete, van, caminhão etc) se houver um, e descreva em 2-3 frases curtas: marca/modelo se der pra identificar, cor, estado aparente de conservação, avarias visíveis. Se for uma moto, identifique como moto explicitamente (não trate como carro). Transcreva rapidamente qualquer coisa relevante que a pessoa fale. Responda em português, direto, sem introdução tipo "o vídeo mostra".',
        ];

        return geminiCallComMidia($prompts[$tipo] ?? $prompts['image'], $mimeType, base64_encode($bytes), $geminiKey, getConfig('gemini_model') ?: 'gemini-3.5-flash-lite');
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * Extensão de arquivo razoável a partir do mimeType — pra nome legível E,
 * desde 18/09/2026 (envio de anexo/documento no WhatsApp Box do
 * consultor), pro parâmetro de URL exigido por `zapiEnviarDocumento()`
 * (`/send-document/{extensao}`) — nesse caso não é só cosmético, um mime
 * sem entrada no mapa cai em 'bin' e o envio provavelmente falha (extensão
 * inválida pro endpoint).
 */
function extensaoPorMime(string $mime): string {
    $mapa = [
        'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a',
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
        'video/mp4' => 'mp4', 'video/3gpp' => '3gp', 'video/quicktime' => 'mov',
        'application/pdf' => 'pdf',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'text/plain' => 'txt',
        'text/csv' => 'csv',
    ];
    // 21/10/2026, achado real: nota de voz do WhatsApp/Baileys (Evolution)
    // sempre reporta o mimetype com parâmetro — "audio/ogg; codecs=opus" —
    // nunca "audio/ogg" puro; o lookup exato nunca batia, caía sempre em
    // 'bin'. Mesma classe de bug já corrigida 2x no caminho de ENVIO
    // (_evolutionBase64DeDataUri()/_oficialParseDataUri(), data URI com
    // ";codecs=opus" quebrando o parsing) — aqui no RECEBIMENTO. Tira tudo
    // a partir do primeiro ';' antes de procurar no mapa.
    $tipoLimpo = trim(explode(';', $mime, 2)[0]);
    return $mapa[$tipoLimpo] ?? 'bin';
}

/**
 * Guarda os bytes da mídia recebida no disco assim que ela é baixada,
 * ANTES da IA transcrever/descrever (09/11/2026, achado real: "a IA
 * descreveu a foto/áudio mas a mídia não ficou disponível" — o download
 * funcionava, mas o processo do webhook podia morrer depois (tempo de
 * execução estourado entre Gemini + upload pro Drive) e os bytes se
 * perdiam; o WhatsApp não libera a mídia de novo depois de um tempo).
 * Chave = id da mensagem no WhatsApp. Lido por lerMidiaPendente() e
 * apagado quando a cópia definitiva é salva. Nunca lança.
 */
function _midiaPendenteDir(): string {
    return dirname(__DIR__, 2) . '/storage/cache/whatsapp_midia_pendente';
}
function guardarMidiaPendente(string $messageId, string $bytes, string $mime): void {
    if ($messageId === '' || $bytes === '') return;
    try {
        $dir = _midiaPendenteDir();
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $base = $dir . '/' . sha1($messageId);
        @file_put_contents($base . '.bin', $bytes);
        @file_put_contents($base . '.mime', $mime);
        // Limpeza ocasional: reserva com mais de 7 dias já não serve pra nada.
        if (random_int(1, 50) === 1) {
            foreach ((array)glob($dir . '/*') as $f) {
                if (is_file($f) && filemtime($f) < time() - 7 * 86400) @unlink($f);
            }
        }
    } catch (Throwable $e) {}
}
/** @return array{bytes:string,mime:string}|null */
function lerMidiaPendente(string $messageId): ?array {
    if ($messageId === '') return null;
    $base = _midiaPendenteDir() . '/' . sha1($messageId);
    if (!is_file($base . '.bin')) return null;
    $bytes = @file_get_contents($base . '.bin');
    if ($bytes === false || $bytes === '') return null;
    return ['bytes' => $bytes, 'mime' => (string)@file_get_contents($base . '.mime')];
}
function apagarMidiaPendente(string $messageId): void {
    if ($messageId === '') return;
    $base = _midiaPendenteDir() . '/' . sha1($messageId);
    @unlink($base . '.bin');
    @unlink($base . '.mime');
}

/**
 * Salva de verdade (Drive preferido, storage/uploads/ fallback — mesmo
 * padrão de includes/documentos.php::salvarArquivoGeradoComoDocumento())
 * a mídia recebida no WhatsApp, e atualiza a linha já gravada em
 * whatsapp_mensagens com a referência (drive_file_id/arquivo_url).
 *
 * 15/09/2026, achado real: "mídia não estou visualizado" — antes disso só
 * o TEXTO gerado pelo Gemini (transcrição/descrição) ficava salvo; a mídia
 * em si era baixada só de passagem pra alimentar o Gemini e descartada em
 * seguida, o consultor nunca via a foto/áudio/vídeo de verdade, só a
 * descrição da IA. Nunca lança — falha aqui (Drive fora, disco cheio) não
 * pode derrubar o webhook, a mensagem/texto já foram salvos de qualquer
 * jeito; só fica sem a cópia visível dessa vez.
 */
function salvarMidiaWhatsappRecebida(int $mensagemId, string $bytes, string $mime, string $tipo, int $clienteId, string $nomeCliente): string {
    // 12/11/2026 — devolve o motivo da falha ('' = salvou) pro botão "Tentar de novo" mostrar.
    if ($mensagemId <= 0 || !$bytes) return 'mensagem/arquivo vazio';
    try {
        $nomeArquivo = $tipo . '_' . $mensagemId . '.' . extensaoPorMime($mime);
        if ($clienteId <= 0) {
            // 03/11/2026, achado real: "uma foto abriu, outras a IA descreveu
            // mas não carregou" — mensagem sem cliente cadastrado (ex: lead
            // encaminhado pra vendas, conversa encerrada) nunca salvava a
            // cópia. Sem pasta de cliente no Drive, guarda local.
            $dir = UPLOADS_DIR . '/whatsapp';
            if (!is_dir($dir)) @mkdir($dir, 0755, true);
            $copia = ['drive_file_id' => '', 'arquivo_url' => '', 'erro' => 'falha ao gravar local'];
            if (is_dir($dir) && file_put_contents($dir . '/' . $nomeArquivo, $bytes) !== false) {
                $copia = ['drive_file_id' => '', 'arquivo_url' => 'whatsapp/' . $nomeArquivo, 'erro' => ''];
            }
        } else {
            $tmp = tempnam(sys_get_temp_dir(), 'wpp_midia_');
            if (!$tmp) return 'não conseguiu criar arquivo temporário';
            file_put_contents($tmp, $bytes);
            $copia = salvarArquivoGeradoComoDocumento($clienteId, $nomeCliente, $tmp, $nomeArquivo, $mime, 'whatsapp');
            @unlink($tmp);
        }
        if ($copia['drive_file_id'] || $copia['arquivo_url']) {
            $db = getDB();
            // 23/10/2026, achado real: "as imgens do inbox está dando
            // problema e o audio também" — storage/logs/whatsapp_midia_debug.log
            // mostrou 4 fotos DIFERENTES do mesmo cliente, quase no mesmo
            // segundo, todas caindo no catch abaixo com "database is
            // locked" — burst de mídia quase simultânea, cada uma só
            // chegando nesta escrita DEPOIS de já ter gasto tempo com o
            // próprio upload pro Drive (salvarArquivoGeradoComoDocumento()
            // acima), fazendo vários processos PHP-FPM colidirem bem aqui.
            // UPDATE idempotente (sempre grava o mesmo valor final pra
            // essa mensagemId), seguro reexecutar — ver
            // executarComRetryDeLock() (includes/db.php).
            executarComRetryDeLock(fn() =>
                $db->prepare("UPDATE whatsapp_mensagens SET drive_file_id = ?, arquivo_url = ? WHERE id = ?")
                    ->execute([$copia['drive_file_id'], $copia['arquivo_url'], $mensagemId])
            );
            // Cópia definitiva salva — a reserva temporária não precisa mais.
            $stWa = $db->prepare("SELECT zapi_message_id FROM whatsapp_mensagens WHERE id = ?");
            $stWa->execute([$mensagemId]);
            apagarMidiaPendente((string)$stWa->fetchColumn());
            return '';
        } else {
            // 21/10/2026, achado real: "áudio não carrega" — a cópia
            // visível (não só a descrição do Gemini) ficava sem rastro
            // nenhum quando Drive E o fallback local falhavam juntos (ex:
            // mime com parâmetro rejeitado, disco sem permissão/espaço) —
            // nunca tinha log nenhum pra investigar depois. 'erro' (novo em
            // salvarArquivoGeradoComoDocumento()) carrega o motivo real de
            // cada tentativa — sem isso só dava pra saber "falhou", nunca
            // "por quê" (achado no caso real do Joel: download funcionou
            // certo, só a persistência que falhou nos 2 caminhos).
            logDiagnosticoMidiaZapi($tipo, 'salvar_midia_recebida_sem_copia', [
                'mensagemId' => $mensagemId, 'clienteId' => $clienteId, 'mime' => $mime,
                'erro' => $copia['erro'] ?? '',
            ]);
            return (string)($copia['erro'] ?? '') ?: 'Drive e pasta local falharam';
        }
    } catch (Throwable $e) {
        // best-effort — mensagem/texto já estão salvos independente disso,
        // mas a falha fica registrada em vez de desaparecer em silêncio.
        logDiagnosticoMidiaZapi($tipo, 'salvar_midia_recebida_excecao', [
            'mensagemId' => $mensagemId, 'clienteId' => $clienteId, 'mime' => $mime,
            'erro' => $e->getMessage(),
        ]);
        return $e->getMessage();
    }
}

/**
 * Salva uma mensagem no histórico (regra #2 do CLAUDE.md: salva desde o
 * 1º contato, mesmo sem cliente/oportunidade qualificados ainda).
 * INSERT OR IGNORE porque zapi_message_id tem índice único (parcial) —
 * se a mesma mensagem chegar 2x (retry do Z-API), a 2ª vira no-op.
 */
/**
 * Canal da conversa (29/10/2026, "verificar se inbox da compra/venda está
 * misturando"): compra, venda e financeiro gravam na MESMA tabela; cada
 * mensagem passa a guardar de qual canal veio, e cada WhatsApp Box só mostra
 * o seu. Quem processa venda/financeiro define o canal antes de gravar.
 */
function whatsappCanalRegistro(?string $novo = null): string {
    static $canal = 'compra';
    if ($novo !== null && in_array($novo, ['compra', 'vendas', 'financeiro', 'ouvidoria'], true)) $canal = $novo;
    return $canal;
}

function registrarMensagem(
    string $telefone,
    string $direcao,
    string $mensagem,
    ?string $zapiMessageId = null,
    bool $enviadoPorIa = false,
    string $tipo = 'text',
    ?int $usuarioId = null
): int {
    $db = getDB();
    $telNorm = normalizarTelefone($telefone);

    $stmt = $db->prepare("SELECT id FROM clientes WHERE telefone = ?");
    $stmt->execute([$telNorm]);
    $clienteId = $stmt->fetchColumn();

    // 24/10/2026 — log mostrou "database is locked" aqui em horários de pico;
    // INSERT OR IGNORE é idempotente, então tentar de novo é seguro.
    dbComRetry(fn() => $db->prepare("
        INSERT OR IGNORE INTO whatsapp_mensagens
            (telefone, cliente_id, direcao, mensagem, tipo, enviado_por_ia, zapi_message_id, usuario_id, canal, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, datetime('now','localtime'))
    ")->execute([
        $telNorm,
        $clienteId !== false ? (int)$clienteId : null,
        $direcao,
        $mensagem,
        $tipo,
        $enviadoPorIa ? 1 : 0,
        $zapiMessageId ?: '',
        $usuarioId,
        whatsappCanalRegistro(),
    ]));

    // id da linha inserida — 0 se foi ignorado por dedup de zapi_message_id
    // (não deveria acontecer aqui: quem chama já checou jaProcessado() antes
    // pra mensagem recebida; pra mensagem 'out' não tem dedup, sempre insere).
    return (int)$db->lastInsertId();
}

/**
 * Espera WHATSAPP_DEBOUNCE_SEGUNDOS de silêncio antes de deixar a IA
 * responder. Se chegar uma mensagem MAIS NOVA desse mesmo telefone
 * enquanto essa request está dormindo (cliente mandou outra mensagem
 * separada, um webhook concorrente já está processando), essa request
 * aborta silenciosamente — a request da mensagem mais nova vai fazer sua
 * própria espera e responder pra todas de uma vez, já que
 * iaMontarHistoricoGemini() sempre lê o histórico completo do telefone,
 * não só a última mensagem recebida. Sem isso, um cliente que manda "Oi" /
 * "quero vender meu carro" / "é um Onix 2019" como 3 mensagens separadas
 * recebia 3 respostas picotadas, uma pra cada, em vez de 1 resposta lendo
 * tudo junto.
 *
 * @param int $idMensagem id (whatsapp_mensagens.id) da mensagem que ESSA
 *   request acabou de registrar — geralmente o retorno de registrarMensagem().
 * @return bool true = pode responder agora (essa é a última mensagem do
 *   burst); false = abortar, uma request mais nova vai responder por ela.
 */
/**
 * 30/10/2026, "minha IA não está respondendo" — guarda, por telefone, o que a
 * IA decidiu na última mensagem recebida (respondeu, por que não respondeu),
 * pra aparecer no WhatsApp Box sem precisar de SSH/log. Nunca lança.
 */
function iaRegistrarDecisao(string $telefone, string $codigo, string $detalhe = ''): void {
    try {
        $tel = normalizarTelefone($telefone) ?: $telefone;
        setConfig('ia_decisao_' . $tel, date('Y-m-d H:i:s') . '|' . json_encode(['c' => $codigo, 'd' => $detalhe], JSON_UNESCAPED_UNICODE));
    } catch (Throwable $e) {}
}

function iaUltimaDecisao(string $telefone): ?array {
    $tel = normalizarTelefone($telefone) ?: $telefone;
    $v = (string)(getConfig('ia_decisao_' . $tel) ?? '');
    if ($v === '' || !str_contains($v, '|')) return null;
    [$quando, $json] = explode('|', $v, 2);
    $d = json_decode($json, true);
    return is_array($d) ? ['quando' => $quando, 'codigo' => (string)($d['c'] ?? ''), 'detalhe' => (string)($d['d'] ?? '')] : null;
}

function iaDecisaoTexto(string $codigo): string {
    return [
        'respondeu' => '✅ IA respondeu',
        'encerrado_pela_equipe' => '🔒 Não respondeu: lead encerrado pela equipe nos últimos 60 dias (reabra a oportunidade pra IA voltar)',
        'sem_perfil_pela_ia_recente' => '🚫 Não respondeu: a IA encerrou como sem perfil nos últimos 3 dias (reabra a oportunidade pra IA voltar)',
        'lead_de_vendas' => '🛒 Não respondeu: cliente foi encaminhado pra vendas — responda pelo WhatsApp Vendas',
        'lead_de_vendas_no_numero_compra' => '🛒 Não respondeu: mensagem de quem quer COMPRAR — foi pra vendas (WhatsApp Vendas)',
        'opt_out' => '🚫 Não respondeu: cliente pediu pra sair (SAIR/PARAR)',
        'pedido_exclusao_dados' => '🗑️ Não respondeu: pedido de exclusão de dados (LGPD)',
        'ia_pausada' => '⏸️ Não respondeu: IA pausada nessa conversa',
        'instancia_nao_principal' => 'ℹ️ Não respondeu: mensagem chegou por instância que não é a de compra',
        'sem_oportunidade' => '⚠️ Não respondeu: falhou ao criar/abrir a oportunidade',
        'etapa_humana' => '👤 Não respondeu: lead já está com consultor (etapa fora da qualificação)',
        'fora_horario' => '🌙 Não respondeu: fora do horário da IA (Configurações → Fila)',
        'debounce' => '⏳ Juntou com a mensagem seguinte do cliente (responde na próxima)',
        'adiada_pico' => '⏳ Muitas mensagens ao mesmo tempo — a IA responde em 1–3 min (rotina de resgate)',
        'midia' => '📎 Mídia não interpretada — mandou o aviso pedindo texto/áudio',
        'ia_sem_resposta' => '❌ Não respondeu: a IA (Gemini/OpenAI) não devolveu resposta — confira chave/créditos em Configurações → IA',
        'envio_falhou' => '❌ IA gerou a resposta mas o envio pelo WhatsApp falhou',
        'erro' => '❌ Erro ao processar a IA',
    ][$codigo] ?? $codigo;
}

/**
 * 28/12/2026 — "Adiar IA no pico". Cada mensagem prende um processo do
 * servidor (espera de 4s + IA) e numa rajada de leads os processos acabam e as
 * telas do CRM ficam esperando. Só N mensagens rodam a IA ao mesmo tempo no
 * webhook (vagas = travas de arquivo, liberadas sozinhas quando o processo
 * termina); sem vaga, a mensagem já está salva e a IA responde pela rotina de
 * resgate (cron/ia_resgate.php, a cada 2 min). Só vale no webhook (HTTP).
 * Vagas: config.ia_webhook_max_simultaneos (padrão 6, 0 = sem limite).
 * Devolve o handle da vaga (manter vivo até o fim), true se não há limite, ou
 * null se está tudo ocupado.
 */
function iaOcuparVagaWebhook() {
    if (PHP_SAPI === 'cli') return true;
    $cfg = (string)(getConfig('ia_webhook_max_simultaneos') ?? '');
    $max = $cfg === '' ? 6 : (int)$cfg;
    if ($max <= 0) return true;
    $dir = dirname(__DIR__, 2) . '/storage/cache/ia_vagas';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    for ($i = 1; $i <= $max; $i++) {
        $h = @fopen($dir . '/vaga_' . $i . '.lock', 'c');
        if (!$h) continue;
        if (flock($h, LOCK_EX | LOCK_NB)) return $h;
        fclose($h);
    }
    // Pasta sem permissão de escrita: nunca deixa de responder por isso.
    return is_writable($dir) ? null : true;
}

/**
 * 12/11/2026, achado real: cliente mandou áudio às 18:47, a IA transcreveu
 * mas nunca respondeu (status da conversa parado na decisão das 17:21). O
 * processamento morreu no meio (erro/trava depois de salvar a mensagem) e a
 * reentrega do webhook cai no dedup de messageId — a mensagem ficava sem
 * resposta pra sempre. Rede de segurança: acha conversa em qualificação cuja
 * última mensagem é do cliente (texto/áudio transcrito), entre 3 min e 6 h
 * atrás, sem decisão da IA registrada depois dela, e roda a IA de novo.
 * Cada mensagem é tentada 1x só. Respeita IA pausada e horário da IA.
 */
function iaResgatarMensagensSemResposta(int $limite = 10, ?callable $log = null): int {
    $log ??= fn(string $m) => null;
    if (!iaQualificacaoDentroHorarioComercial()) return 0;
    $db = getDB();
    $rows = $db->query("
        SELECT o.id AS oportunidade_id, c.telefone, m.id AS msg_id, m.created_at
        FROM oportunidades o
        JOIN clientes c ON c.id = o.cliente_id
        JOIN whatsapp_mensagens m ON m.id = (
            SELECT MAX(m2.id) FROM whatsapp_mensagens m2 WHERE m2.telefone = c.telefone AND m2.canal = 'compra'
        )
        WHERE o.etapa IN ('whatsapp', 'qualificacao_ia')
          AND m.direcao = 'in' AND m.tipo = 'text'
          AND m.created_at <= datetime('now', 'localtime', '-1 minutes')
          AND m.created_at >= datetime('now', 'localtime', '-6 hours')
        ORDER BY m.id ASC
        LIMIT 150
    ")->fetchAll();

    $feitos = 0;
    foreach ($rows as $r) {
        if ($feitos >= $limite) break;
        $tel = (string)$r['telefone'];
        $chave = 'ia_resgate_msg_' . (int)$r['msg_id'];
        if (getConfig($chave)) continue;
        if (iaPausada($tel)) continue;
        // Já saiu alguma resposta pra esse telefone depois da mensagem (em
        // qualquer canal)? Então não é mensagem sem resposta — não responde de novo.
        $stOut = $db->prepare("SELECT 1 FROM whatsapp_mensagens WHERE telefone = ? AND direcao = 'out' AND id > ? LIMIT 1");
        $stOut->execute([$tel, (int)$r['msg_id']]);
        if ($stOut->fetchColumn()) continue;
        $dec = iaUltimaDecisao($tel);
        $adiada = $dec && $dec['codigo'] === 'adiada_pico';
        // Adiada no pico: responde já (1 min). Demais: espera 3 min (o webhook
        // ainda pode estar processando).
        if (!$adiada && strtotime((string)$r['created_at']) > time() - 180) continue;
        if (!$adiada && $dec && strtotime($dec['quando']) >= strtotime((string)$r['created_at'])) continue;

        setConfig($chave, date('Y-m-d H:i:s'));
        try {
            $op = buscarOportunidadeAtivaPorTelefone($tel);
            if (!$op || (int)$op['id'] !== (int)$r['oportunidade_id']) continue;
            if ($op['etapa'] === 'whatsapp') {
                mudarEtapa((int)$op['id'], 'qualificacao_ia', null, 'IA iniciou qualificação (resgate de mensagem sem resposta)');
            }
            $res = iaProcessarTurno((int)$op['id'], $tel, null);
            if (($res['resposta'] ?? '') === '') {
                iaRegistrarDecisao($tel, 'ia_sem_resposta');
            } elseif (empty($res['enviada'])) {
                iaRegistrarDecisao($tel, 'envio_falhou', function_exists('whatsappDetalheUltimoErro') ? whatsappDetalheUltimoErro() : '');
            } else {
                iaRegistrarDecisao($tel, 'respondeu', 'resposta atrasada (mensagem tinha ficado sem resposta)');
                $feitos++;
            }
            $log("Resgate: {$tel} (mensagem #{$r['msg_id']}) → " . (($res['resposta'] ?? '') !== '' && !empty($res['enviada']) ? 'respondida' : 'sem resposta'));
        } catch (Throwable $e) {
            iaRegistrarDecisao($tel, 'erro', $e->getMessage());
            $log("Resgate: {$tel} erro — " . $e->getMessage());
        }
    }
    return $feitos;
}

/**
 * Já mandou o aviso "recebi, me conta em texto ou áudio" pra esse telefone
 * nos últimos 30 min? Marca agora quando não mandou (1 aviso por janela).
 */
function avisoMidiaRecente(string $telefone): bool {
    $chave = 'aviso_midia_' . (normalizarTelefone($telefone) ?: $telefone);
    $ultimo = (string)(getConfig($chave) ?? '');
    if ($ultimo !== '' && strtotime($ultimo) > time() - 1800) return true;
    try { setConfig($chave, date('Y-m-d H:i:s')); } catch (Throwable $e) {}
    return false;
}

function aguardarSilencioOuAbortar(string $telefone, int $idMensagem): bool {
    if (WHATSAPP_DEBOUNCE_SEGUNDOS <= 0 || $idMensagem <= 0) return true;

    sleep(WHATSAPP_DEBOUNCE_SEGUNDOS + random_int(0, max(0, (int)WHATSAPP_DEBOUNCE_JITTER)));

    $db = getDB();
    $stmt = $db->prepare("SELECT MAX(id) FROM whatsapp_mensagens WHERE telefone = ? AND direcao = 'in'");
    $stmt->execute([normalizarTelefone($telefone)]);
    $ultimoId = (int)$stmt->fetchColumn();

    return $ultimoId <= $idMensagem;
}

/** IA está pausada pra esse telefone? (regra #4 — consultor assumiu a conversa) */
function iaPausada(string $telefone): bool {
    $db = getDB();
    $stmt = $db->prepare("SELECT ia_pausada FROM whatsapp_sessoes WHERE telefone = ?");
    $stmt->execute([normalizarTelefone($telefone)]);
    $val = $stmt->fetchColumn();
    return $val !== false && (int)$val === 1;
}

/** Consultor assume a conversa — pausa a IA, ela não pode responder por cima. */
function pausarIA(string $telefone): void {
    _gravarIaPausada($telefone, 1);
}

/**
 * 28/10/2026 — "database is locked" (Saúde do sistema) estourava aqui como
 * erro fatal, derrubando o envio inteiro da mensagem. Tenta de novo (até 3x)
 * e, se ainda assim o banco estiver travado, só registra no log — nunca
 * derruba a request por causa dessa marcação.
 */
function _gravarIaPausada(string $telefone, int $valor): void {
    for ($tentativa = 1; $tentativa <= 3; $tentativa++) {
        try {
            getDB()->prepare("
                INSERT INTO whatsapp_sessoes (telefone, ia_pausada, updated_at)
                VALUES (?, ?, datetime('now','localtime'))
                ON CONFLICT(telefone) DO UPDATE SET ia_pausada = excluded.ia_pausada, updated_at = datetime('now','localtime')
            ")->execute([normalizarTelefone($telefone), $valor]);
            return;
        } catch (PDOException $e) {
            if (!str_contains($e->getMessage(), 'locked') || $tentativa === 3) {
                error_log('Aviso: não gravou ia_pausada=' . $valor . ' pra ' . $telefone . ' — ' . $e->getMessage());
                return;
            }
            usleep(500000);
        }
    }
}

/** Devolve a conversa pra IA (ex: consultor encerrou o atendimento manual). */
function retomarIA(string $telefone): void {
    _gravarIaPausada($telefone, 0);
}

/**
 * Núcleo do processamento de uma mensagem recebida via Z-API — dedup,
 * fromMe/grupo, salvar histórico, abrir oportunidade, checar IA pausada.
 * Usada pelo webhook real (chatbot-whatsapp/webhook/whatsapp.php) E pelo
 * simulador de conversa (chatbot-whatsapp/simulate.php), de propósito:
 * assim o que o simulador mostra é garantidamente o que o webhook real
 * faria com o mesmo payload — nenhuma lógica duplicada pra divergir.
 *
 * Não faz nada HTTP-específico (não loga em arquivo, não decide status
 * code) — quem chama decide o que fazer com o retorno.
 *
 * Aceita payload de QUALQUER instância — a principal (funil oficial:
 * entrada, qualificação IA, followup) ou a de um consultor
 * (conversa paralela, capturada só pra visibilidade/produtividade). O
 * telefone do cliente é sempre a chave que junta tudo na mesma conversa;
 * $instancia (se não informado, resolvido a partir de payload.instanceId)
 * só marca QUEM trouxe cada mensagem.
 *
 * Retorno:
 *   ignored: null|'no_phone'|'from_me'|'group'|'duplicate'
 *   telefone, texto, tipo: dados da mensagem processada (null se ignorada)
 *   ia_pausada: bool — true = humano assumiu, nenhuma resposta automática
 *   oportunidade: ['cliente_id','oportunidade_id','nova'] | null
 *   erro_oportunidade: string|null — erro ao criar/abrir oportunidade, se houve
 *   instancia: ['tipo' => 'principal'|'consultor'|'desconhecida', 'usuario_id' => ?int]
 */
function processarMensagemZapi(array $payload, ?array $instancia = null): array {
    whatsappCanalRegistro('compra');
    $instancia ??= zapiIdentificarInstancia((string)($payload['instanceId'] ?? ''));
    $usuarioId = $instancia['usuario_id'] ?? null;

    $vazio = ['ignored' => null, 'telefone' => '', 'texto' => null, 'tipo' => null,
              'ia_pausada' => false, 'oportunidade' => null, 'erro_oportunidade' => null,
              'instancia' => $instancia, 'ia_resultado' => null];

    $messageId = (string)($payload['messageId'] ?? $payload['id'] ?? '');
    $phone     = (string)($payload['phone'] ?? '');
    $fromMe    = !empty($payload['fromMe']);
    $isGroup   = !empty($payload['isGroup']) || str_contains($phone, '-group');

    if (!$phone) {
        return ['ignored' => 'no_phone'] + $vazio;
    }

    if ($fromMe) {
        // Registrado no histórico (consultor pode ter respondido manualmente
        // pelo próprio WhatsApp/app oficial, fora do nosso código), mas não
        // é "entrada" — não roda lógica de bot/oportunidade em cima.
        registrarMensagem($phone, 'out', extrairTexto($payload) ?? '[' . tipoMidia($payload) . ']', $messageId ?: null, false, 'text', $usuarioId);
        return ['ignored' => 'from_me', 'telefone' => $phone, 'ia_pausada' => iaPausada($phone)] + $vazio;
    }

    if ($isGroup) {
        return ['ignored' => 'group', 'telefone' => $phone] + $vazio;
    }

    if ($messageId && jaProcessado($messageId)) {
        return ['ignored' => 'duplicate', 'telefone' => $phone, 'ia_pausada' => iaPausada($phone)] + $vazio;
    }

    $texto = extrairTexto($payload);
    $tipoRegistro = 'text';
    // Declarados fora do bloco de mídia abaixo (não só dentro do if) porque
    // salvarMidiaWhatsappRecebida() mais adiante checa $bytesMidia mesmo
    // quando a mensagem é texto puro — sem isso, PHP dispara "undefined
    // variable" em toda mensagem de texto normal (achado real testando o
    // fluxo de qualificação de ponta a ponta).
    $bytesMidia = null;
    $mime = '';
    if ($texto === null) {
        $tipoBruto = tipoMidia($payload);

        // ⚠️ 15/09/2026 — achado real em produção: payload sem NENHUM campo
        // reconhecido (nem text, nem image/audio/video/document/sticker/
        // location/contact) não é mensagem de verdade — é outro tipo de
        // evento da Z-API (presença, status de entrega, conexão) caindo no
        // mesmo webhook "Ao receber" por engano (aconteceu quando os 6
        // campos de webhook da Z-API foram configurados pra mesma URL).
        // Sem essa checagem, cada evento desses virava "mídia não
        // suportada" e disparava a resposta de reconhecimento — 129
        // respostas repetidas pro mesmo telefone num intervalo de minutos,
        // sem nenhuma mensagem real do cliente por trás. Nunca registra
        // nem responde nesse caso — só ignora silenciosamente.
        if ($tipoBruto === 'desconhecido') {
            return ['ignored' => 'not_a_message', 'telefone' => $phone] + $vazio;
        }

        $textoMidia = '';
        // 23/10/2026, achado real: "veja questão documento para abrir que
        // cliente envia" — 'document' nunca entrava aqui (só audio/image/
        // video), então quando o CLIENTE mandava PDF/doc, o sistema nunca
        // baixava/salvava nada — ficava só o texto cru "[document]" pra
        // sempre, sem link nenhum pra abrir. renderizarMidiaWhatsapp()
        // (includes/whatsapp_inbox.php) já sabia desenhar o link de
        // documento desde sempre (usado pelo lado de ENVIO, consultor
        // anexando pelo WhatsApp Box) — só faltava o RECEBIMENTO acionar o
        // download. Documento nunca passa pelo Gemini (não tem "descrição"
        // útil de um PDF do jeito que tem de foto/áudio/vídeo) — só baixa e
        // salva, $textoMidia fica vazio de propósito, cai no mesmo
        // registro padrão '[document]' no histórico/IA, mas agora COM
        // drive_file_id/arquivo_url preenchidos, então o link realmente
        // abre no WhatsApp Box.
        if (in_array($tipoBruto, ['audio', 'image', 'video', 'document'], true)) {
            $mimeDefault = ['audio' => 'audio/ogg', 'image' => 'image/jpeg', 'video' => 'video/mp4', 'document' => 'application/octet-stream'][$tipoBruto];
            $bloco = $payload[$tipoBruto] ?? [];
            if (!empty($bloco['mediaId'])) {
                // Mídia recebida via Cloud API (Meta oficial, 29/09/2026, "sim,
                // temos deixar funcional igual zpi") — a Cloud API nunca entrega
                // URL direta no payload do webhook (diferente da Z-API), só um
                // id que exige 2 chamadas autenticadas pra resolver.
                $resultadoMeta = oficialBaixarMidiaRecebida((string)$bloco['mediaId'], $tipoBruto);
                if ($resultadoMeta !== null) {
                    $bytesMidia = $resultadoMeta['bytes'];
                    $mime = $resultadoMeta['mime'] !== '' ? $resultadoMeta['mime'] : (string)($bloco['mimeType'] ?: $mimeDefault);
                    guardarMidiaPendente((string)$messageId, $bytesMidia, $mime);
                    $textoMidia = descreverMidiaComGemini($bytesMidia, $mime, $tipoBruto);
                } else {
                    logDiagnosticoMidiaZapi($tipoBruto, 'meta_media_falhou', ['mediaId' => $bloco['mediaId']]);
                }
            } elseif (($instancia['canal'] ?? '') === 'evolution') {
                // Mídia recebida via Evolution API (12/10/2026, achado real:
                // "[image]" aparecendo no lugar da foto) — a Evolution nunca
                // entrega URL/base64 direto no payload do webhook, diferente
                // da Z-API; usa o próprio id da mensagem pra baixar via
                // getBase64FromMediaMessage (ver evolutionBaixarMidiaRecebida(),
                // includes/whatsapp_evolution.php).
                $resultadoEvolution = evolutionBaixarMidiaRecebida($messageId, $tipoBruto);
                if ($resultadoEvolution !== null) {
                    $bytesMidia = $resultadoEvolution['bytes'];
                    $mime = $resultadoEvolution['mime'] !== '' ? $resultadoEvolution['mime'] : (string)($bloco['mimeType'] ?: $mimeDefault);
                    guardarMidiaPendente((string)$messageId, $bytesMidia, $mime);
                    $textoMidia = descreverMidiaComGemini($bytesMidia, $mime, $tipoBruto);
                } else {
                    logDiagnosticoMidiaZapi($tipoBruto, 'evolution_media_falhou', [
                        'messageId' => $messageId, 'erro' => evolutionUltimoErro(),
                    ]);
                }
            } else {
                $url = extrairUrlMidia($payload, $tipoBruto);
                if ($url) {
                    $mime = mimeMidia($payload, $tipoBruto, $mimeDefault);
                    $bytesMidia = baixarMidiaZapi($url, $tipoBruto);
                    if ($bytesMidia !== null) {
                        guardarMidiaPendente((string)$messageId, $bytesMidia, $mime);
                        $textoMidia = descreverMidiaComGemini($bytesMidia, $mime, $tipoBruto);
                    }
                }
            }
        }
        if ($textoMidia !== '') {
            // Processado com sucesso (transcrito/descrito) — entra no histórico
            // já como texto, prefixo só pra quem olhar a conversa saber que
            // veio de mídia. tipoRegistro='text' de propósito: assim
            // iaMontarHistoricoGemini() (que só lê tipo='text') e o gatilho de
            // qualificação abaixo tratam igual a uma mensagem digitada.
            $prefixo = ['audio' => '🎤 ', 'video' => '🎥 '][$tipoBruto] ?? '📷 ';
            $texto = $prefixo . $textoMidia;
        } elseif ($tipoBruto === 'document' && $bytesMidia !== null) {
            // 23/10/2026, "documento para abrir que cliente envia" — documento
            // nunca passa por descreverMidiaComGemini() (ver lá, "não tenta
            // descrever documento como se fosse imagem"), então $textoMidia
            // fica sempre vazio aqui de propósito; quando o download deu
            // certo, usa o nome real do arquivo (se o payload trouxe um —
            // renderizarMidiaWhatsapp() já sabe extrair esse rótulo do
            // prefixo "📎 ") em vez do genérico "[document]" sem nenhuma pista
            // do que é. Sem nome vindo do payload, cai no genérico mesmo —
            // nunca inventa um nome que não veio (regra #3).
            $tipoRegistro = $tipoBruto;
            $nomeDocumento = trim((string)($payload[$tipoBruto]['fileName'] ?? ''));
            $texto = $nomeDocumento !== '' ? '📎 ' . $nomeDocumento : '[document]';
        } else {
            // Sem URL, download falhou, ou sem chave Gemini — marcador comum,
            // mantém a mensagem no histórico mesmo sem interpretar o conteúdo.
            $tipoRegistro = $tipoBruto;
            $texto = '[' . $tipoRegistro . ']';
        }
    }

    $idMensagemRecebida = registrarMensagem($phone, 'in', $texto, $messageId ?: null, false, $tipoRegistro, $usuarioId);

    // 03/11/2026 — salva a mídia já aqui quando o cliente existe (antes, só
    // depois de criarOuAbrirOportunidade(); os desvios logo abaixo —
    // encerrado pela equipe, lead de vendas — retornavam antes e a foto
    // ficava só com a descrição da IA, sem carregar).
    $midiaSalva = false;
    $salvarMidiaSePendente = function (int $clienteId) use (&$midiaSalva, $bytesMidia, $idMensagemRecebida, $mime, &$tipoBruto, $payload) {
        if ($midiaSalva || $bytesMidia === null) return;
        $midiaSalva = true;
        $nome = (string)($payload['senderName'] ?? $payload['chatName'] ?? '');
        salvarMidiaWhatsappRecebida($idMensagemRecebida, $bytesMidia, $mime, (string)$tipoBruto, $clienteId, $nome);
    };
    if ($bytesMidia !== null) {
        $stCliMidia = getDB()->prepare("SELECT id FROM clientes WHERE telefone = ?");
        $stCliMidia->execute([$phone]);
        $cliMidia = (int)$stCliMidia->fetchColumn();
        $stCliMidia->closeCursor();
        if ($cliMidia > 0) $salvarMidiaSePendente($cliMidia);
    }

    // Cria/abre a oportunidade desde o 1º contato (regra #2) — nunca esperar
    // a qualificação terminar pra existir registro. Idempotente: se já
    // existe oportunidade ativa (ex: cliente já em atendimento com um
    // consultor), só reaproveita — vale pra mensagem vinda de qualquer instância.
    // 16/09/2026, achado real: senderName/chatName do payload às vezes traz
    // texto de status/presença do WhatsApp ("online", "disponível") em vez
    // do nome de verdade — nomeWhatsappPareceValido() filtra isso, deixando
    // como se não tivesse vindo nome nenhum (zapiBuscarContato() tenta de
    // novo depois, com o campo `notify` mais confiável).
    $nomeContatoBruto = (string)($payload['senderName'] ?? $payload['chatName'] ?? '');
    $nomeContato = nomeWhatsappPareceValido($nomeContatoBruto) ? $nomeContatoBruto : '';
    $origemAnuncio = extrairOrigemAnuncio($payload);
    $oportunidade = null;
    $erroOportunidade = null;

    // 28/10/2026 — comprador já encaminhado pra vendas (moverOportunidadeParaVendas())
    // escrevendo de novo no número de compra: nunca reabre oportunidade de
    // compra nem roda a IA de compra — a mensagem já ficou salva e aparece
    // no WhatsApp de vendas pro vendedor responder.
    if (telefoneEncerradoPelaEquipeRecente($phone)) {
        $salvarMidiaSePendente(0);
        iaRegistrarDecisao($phone, 'encerrado_pela_equipe');
        return ['ignored' => 'encerrado_pela_equipe', 'telefone' => $phone, 'texto' => $texto, 'tipo' => $tipoRegistro,
                'ia_pausada' => iaPausada($phone)] + $vazio;
    }
    if (telefoneSemPerfilPelaIARecente($phone)) {
        iaRegistrarDecisao($phone, 'sem_perfil_pela_ia_recente');
        return ['ignored' => 'sem_perfil_pela_ia_recente', 'telefone' => $phone, 'texto' => $texto, 'tipo' => $tipoRegistro,
                'ia_pausada' => iaPausada($phone)] + $vazio;
    }
    if (telefoneEhLeadDeVendasSemCompraAtiva($phone)) {
        $salvarMidiaSePendente(0);
        iaRegistrarDecisao($phone, 'lead_de_vendas');
        moverMensagensCompraParaVendas($phone, null, $idMensagemRecebida);
        return ['ignored' => 'lead_de_vendas', 'telefone' => $phone, 'texto' => $texto, 'tipo' => $tipoRegistro,
                'ia_pausada' => iaPausada($phone)] + $vazio;
    }
    // 30/10/2026 — comprador no número de COMPRA: vai direto pra vendas
    // (rodízio de vendedores), nunca vira lead do consultor. Vendedor é
    // avisado 1x por dia por telefone pra responder pelo WhatsApp Vendas.
    $motivoVenda = motivoLeadDeVendaNoNumeroCompra($phone, $texto);
    if ($motivoVenda !== null) {
        $salvarMidiaSePendente(0);
        iaRegistrarDecisao($phone, 'lead_de_vendas_no_numero_compra', $motivoVenda);
        moverMensagensCompraParaVendas($phone, null, $idMensagemRecebida);
        try {
            require_once dirname(__DIR__, 2) . '/includes/vendas.php';
            $vl = criarOuAbrirVendaLead($phone, $nomeContato, $origemAnuncio);
            $chaveAviso = 'venda_no_num_compra_' . $phone;
            if (!empty($vl['venda_id']) && getConfig($chaveAviso) !== date('Y-m-d')) {
                setConfig($chaveAviso, date('Y-m-d'));
                getDB()->prepare("INSERT INTO venda_historico (venda_id, etapa_anterior, etapa_nova, responsavel_id, observacao)
                    SELECT id, etapa, etapa, NULL, ? FROM vendas WHERE id = ?")
                    ->execute(['Cliente escreveu no WhatsApp de COMPRA (' . $motivoVenda . ') — responder pelo WhatsApp Vendas.', (int)$vl['venda_id']]);
                notificarVendedorLeadQualificado((int)$vl['venda_id'], 'cliente escreveu no WhatsApp de COMPRA — responda pelo WhatsApp Vendas');
            }
        } catch (Throwable $e) {
            error_log('[lead venda no número de compra] ' . $e->getMessage());
        }
        return ['ignored' => 'lead_de_vendas_no_numero_compra', 'motivo' => $motivoVenda, 'telefone' => $phone, 'texto' => $texto,
                'tipo' => $tipoRegistro, 'ia_pausada' => iaPausada($phone)] + $vazio;
    }

    try {
        $oportunidade = criarOuAbrirOportunidade($phone, $nomeContato, $origemAnuncio);
    } catch (Throwable $e) {
        $erroOportunidade = $e->getMessage();
    }
    if ($oportunidade) {
        registrarLeadOrigemAnuncio($payload, $phone, $origemAnuncio, (int)$oportunidade['cliente_id']);
    }

    // Salva a mídia de verdade (não só a descrição do Gemini) assim que dá
    // pra vincular a um cliente — achado real (15/09/2026, "mídia não estou
    // visualizado"): antes disso o consultor só via o TEXTO da IA, nunca a
    // foto/áudio/vídeo em si. Precisa do cliente_id (pasta no Drive), por
    // isso só depois de criarOuAbrirOportunidade(); sem oportunidade (falha
    // rara) fica só com a descrição em texto mesmo, nunca trava o webhook.
    $salvarMidiaSePendente($oportunidade ? (int)$oportunidade['cliente_id'] : 0);

    $ia_pausada = iaPausada($phone);
    $iaResultado = null;

    // 30/09/2026 — conformidade WhatsApp (regra 4): opt-out por palavra-chave
    // ("SAIR"/"PARAR"/"STOP"/"não quero"/"cancelar"/"remover"), verificado
    // ANTES de qualquer resposta da IA — nunca continua a qualificação
    // depois de um pedido explícito de parar. Manda a confirmação ÚNICA
    // (mesmo canal de entrada, categoria B — resposta reativa normal, não
    // passa pelo gate de envio ativo) e sai. Nunca bloqueia o PRÓXIMO turno
    // se o cliente escrever de novo — optout_whatsapp só afeta envio ATIVO
    // automático (ver includes/whatsapp_conformidade.php::podeEnviarAtivo()),
    // uma mensagem nova dele é ele reiniciando contato, processa normal.
    if ($oportunidade && $tipoRegistro === 'text' && whatsappTextoEhOptOut($texto)) {
        registrarOptOut((int)$oportunidade['cliente_id']);
        $msgConfirmacao = 'Combinado, você não vai mais receber mensagem por aqui. Se mudar de ideia, é só escrever de novo.';
        if (zapiEnviarTextoPeloCanal($phone, $msgConfirmacao, $instancia['canal'] ?? null)) {
            registrarMensagem($phone, 'out', $msgConfirmacao, null, true);
        }
        iaRegistrarDecisao($phone, 'opt_out');
        return ['ignored' => 'opt_out', 'telefone' => $phone, 'texto' => $texto, 'tipo' => $tipoRegistro,
                'ia_pausada' => $ia_pausada, 'oportunidade' => $oportunidade,
                'erro_oportunidade' => $erroOportunidade, 'instancia' => $instancia, 'ia_resultado' => null];
    }

    // 01/10/2026 — pedido de exclusão de dados (LGPD, art. 18), verificado
    // também ANTES da IA, mesma disciplina do opt-out acima: nunca continua
    // a qualificação depois de um pedido desses. Responde com o processo
    // REAL (e-mail, verificação por telefone, 15 dias — exclusao-dados.php,
    // regra #3 do projeto, nunca promete exclusão automática que não
    // existe), registra na auditoria e avisa a equipe pra garantir o prazo.
    if ($oportunidade && $tipoRegistro === 'text' && whatsappTextoEhPedidoExclusaoDados($texto)) {
        registrarPedidoExclusaoDados($phone, 'cliente', (int)$oportunidade['cliente_id']);
        $msgExclusao = whatsappMsgPedidoExclusaoDados();
        if (zapiEnviarTextoPeloCanal($phone, $msgExclusao, $instancia['canal'] ?? null)) {
            registrarMensagem($phone, 'out', $msgExclusao, null, true);
        }
        iaRegistrarDecisao($phone, 'pedido_exclusao_dados');
        return ['ignored' => 'pedido_exclusao_dados', 'telefone' => $phone, 'texto' => $texto, 'tipo' => $tipoRegistro,
                'ia_pausada' => $ia_pausada, 'oportunidade' => $oportunidade,
                'erro_oportunidade' => $erroOportunidade, 'instancia' => $instancia, 'ia_resultado' => null];
    }

    // Qualificação por IA (bloco 3, pendência #3 resolvida) — só roda pela
    // instância principal (nunca sobre uma conversa que já é de um
    // consultor), só com IA não pausada, e só enquanto a oportunidade ainda
    // está nos blocos 2/3 do funil. iaProcessarTurno() nunca lança — falha
    // de rede/API não pode derrubar o webhook, só significa "IA não
    // respondeu dessa vez", igual quando não tem chave configurada ainda.
    if (!$oportunidade) {
        iaRegistrarDecisao($phone, 'sem_oportunidade', (string)$erroOportunidade);
    } elseif ($ia_pausada) {
        iaRegistrarDecisao($phone, 'ia_pausada');
    } elseif ($instancia['tipo'] !== 'principal') {
        iaRegistrarDecisao($phone, 'instancia_nao_principal', (string)$instancia['tipo']);
    }
    if ($oportunidade && !$ia_pausada && $instancia['tipo'] === 'principal') {
        $db = getDB();
        $stmtEtapa = $db->prepare("SELECT etapa FROM oportunidades WHERE id = ?");
        $stmtEtapa->execute([$oportunidade['oportunidade_id']]);
        $etapaAtual = $stmtEtapa->fetchColumn();
        // Fecha a leitura antes da espera do debounce: consulta aberta segura
        // uma "foto" antiga do banco (WAL) e aí a espera não enxerga as
        // mensagens que chegaram depois — cada foto de uma rajada respondia.
        $stmtEtapa->closeCursor();

        if (!in_array($etapaAtual, ['whatsapp', 'qualificacao_ia'], true)) {
            iaRegistrarDecisao($phone, 'etapa_humana', (string)$etapaAtual);
        }
        if (in_array($etapaAtual, ['whatsapp', 'qualificacao_ia'], true)) {
            if ($tipoRegistro === 'text') {
                // 03/10/2026 — "deixar ia qualificando só no horário comercial"
                // (ver docblock de iaQualificacaoDentroHorarioComercial()).
                // Fora da janela, avisa 1x/dia e NÃO roda a IA — nunca finge
                // qualificar fora do expediente.
                if (!iaQualificacaoDentroHorarioComercial()) {
                    iaRegistrarDecisao($phone, 'fora_horario');
                    if (!iaQualificacaoJaAvisouForaHorarioHoje($phone)) {
                        $msgForaHorario = iaQualificacaoMsgForaHorario();
                        if (zapiEnviarTextoPeloCanal($phone, $msgForaHorario, $instancia['canal'] ?? null)) {
                            registrarMensagem($phone, 'out', $msgForaHorario, null, true);
                            iaQualificacaoRegistrarAvisoForaHorario($phone);
                        }
                    }
                } else {
                    $primeiraMensagem = ($etapaAtual === 'whatsapp');
                    if ($primeiraMensagem) {
                        mudarEtapa($oportunidade['oportunidade_id'], 'qualificacao_ia', null, 'IA iniciou qualificação');
                    }
                    // Pico de mensagens: sem vaga, deixa pra rotina de resgate
                    // (ver iaOcuparVagaWebhook) — mensagem já está salva.
                    $vagaIa = iaOcuparVagaWebhook();
                    // Debounce (ver aguardarSilencioOuAbortar) — se chegar mensagem
                    // mais nova desse telefone enquanto essa dorme, aborta: a mais
                    // nova vai responder pelas duas juntas.
                    if ($vagaIa === null) {
                        iaRegistrarDecisao($phone, 'adiada_pico');
                    } elseif (!aguardarSilencioOuAbortar($phone, $idMensagemRecebida)) {
                        iaRegistrarDecisao($phone, 'debounce');
                    } else {
                        try {
                            // 06/10/2026 — modelo híbrido (menu fixo nas 3
                            // primeiras perguntas, ver iaHibridoProcessarTurno())
                            // configurável em Configurações → IA, padrão
                            // continua 'livre' (iaProcessarTurno() de sempre,
                            // comportamento intocado).
                            if (iaQualificacaoModeloAtivo() === 'hibrido') {
                                $iaResultado = iaHibridoProcessarTurno($oportunidade['oportunidade_id'], $phone, $primeiraMensagem, $instancia['canal'] ?? null);
                            } else {
                                $iaResultado = iaProcessarTurno($oportunidade['oportunidade_id'], $phone, $instancia['canal'] ?? null);
                            }
                            if (is_array($iaResultado) && array_key_exists('resposta', $iaResultado)) {
                                if (($iaResultado['resposta'] ?? '') === '') {
                                    iaRegistrarDecisao($phone, 'ia_sem_resposta');
                                } elseif (empty($iaResultado['enviada'])) {
                                    iaRegistrarDecisao($phone, 'envio_falhou', function_exists('whatsappDetalheUltimoErro') ? whatsappDetalheUltimoErro() : '');
                                } else {
                                    iaRegistrarDecisao($phone, 'respondeu');
                                }
                            } else {
                                iaRegistrarDecisao($phone, 'respondeu');
                            }
                        } catch (Throwable $e) {
                            iaRegistrarDecisao($phone, 'erro', $e->getMessage());
                            // Nunca deixa uma falha da IA quebrar o resto do webhook —
                            // mensagem do cliente já está salva, oportunidade já existe.
                        }
                    }
                }
            } else {
                // Mídia que não deu pra processar (vídeo, figurinha, documento,
                // localização, contato, ou áudio/imagem que falhou) — nunca
                // deixa o lead sem resposta nenhuma (achado real: bot ficava
                // mudo se a 1ª mensagem fosse um áudio), só não roda extração
                // de dados em cima de algo que não conseguimos interpretar.
                // Variações (21/09/2026, mesmo racional documentado em
                // includes/recuperacao_leads.php) — evita repetir texto
                // idêntico em volume ao longo do tempo.
                //
                // 24/11/2026, achado real: cliente mandou várias fotos do carro
                // de uma vez e recebeu 7 avisos seguidos ("Chegou por aqui...").
                // Agora: espera a rajada acabar (só a última mídia responde) e
                // manda no máximo 1 aviso por conversa a cada 30 min.
                if (!aguardarSilencioOuAbortar($phone, $idMensagemRecebida)) {
                    iaRegistrarDecisao($phone, 'debounce');
                } elseif (avisoMidiaRecente($phone)) {
                    iaRegistrarDecisao($phone, 'midia', 'aviso já enviado nos últimos 30 min');
                } else {
                    $textoAck = $tipoRegistro === 'image'
                        ? variarMensagem([
                            'Recebi as fotos, obrigado! 😊 Me conta em texto ou áudio um pouco sobre o veículo?',
                            'Chegou aqui, obrigado pelas fotos! 🙂 Consegue me contar em texto ou áudio sobre o veículo?',
                        ])
                        : variarMensagem([
                            'Recebi por aqui! 😊 Consegue me contar em texto ou áudio?',
                            'Chegou aqui! 🙂 Consegue me explicar em texto ou mandar um áudio?',
                            'Recebi! Pode me contar em texto ou áudio, por favor? 😊',
                        ]);
                    iaRegistrarDecisao($phone, 'midia');
                    if (zapiEnviarTextoPeloCanal($phone, $textoAck, $instancia['canal'] ?? null)) {
                        registrarMensagem($phone, 'out', $textoAck, null, true);
                    }
                }
            }
        }
    }

    return [
        'ignored' => null,
        'telefone' => $phone,
        'texto' => $texto,
        'tipo' => $tipoRegistro,
        'ia_pausada' => $ia_pausada,
        'oportunidade' => $oportunidade,
        'erro_oportunidade' => $erroOportunidade,
        'instancia' => $instancia,
        'ia_resultado' => $iaResultado,
    ];
}
