<?php
/**
 * Canal da OUVIDORIA (19/11/2026, "vamos criar ibox da ouvidoria abrir canal
 * só responder cliente ia verificar contexto"). Instância Evolution própria,
 * só super admin vê (admin/ouvidoria_inbox.php), mensagens gravadas com
 * canal='ouvidoria' — nunca misturam com compra/vendas/financeiro.
 *
 * Só RESPONDE quem escreveu — nunca manda mensagem sozinha pra ninguém. A IA
 * só identifica o ASSUNTO; o texto da resposta é fixo por assunto (nunca
 * inventa valor, prazo ou promessa — regra #3):
 *   - pagamento: confirma que recebeu o comprovante (ou pede pra mandar);
 *   - multa: pede pra encaminhar as notificações com as datas das multas;
 *   - contrato (dúvida): informa o horário da ouvidoria;
 *   - distrato: horário + oferece atendimento presencial na sede;
 *   - outro: confirma que recebeu + horário.
 * Ouvidoria atende seg–sex 10h–19h; fora disso (e no fim de semana) avisa
 * que responde no próximo dia útil. Quando alguém da equipe responde pela
 * caixa, a IA para de responder aquela conversa (ia_pausada).
 */

require_once dirname(__DIR__, 2) . '/includes/db.php';
require_once dirname(__DIR__, 2) . '/includes/security.php';
require_once dirname(__DIR__, 2) . '/includes/whatsapp_config.php';
require_once dirname(__DIR__, 2) . '/includes/whatsapp_evolution.php';
require_once dirname(__DIR__, 2) . '/includes/gemini.php';
require_once dirname(__DIR__, 2) . '/includes/openai.php';
require_once dirname(__DIR__, 2) . '/includes/notificacoes.php';
require_once dirname(__DIR__, 2) . '/includes/auditoria.php';
require_once dirname(__DIR__, 2) . '/includes/email_templates.php';
require_once __DIR__ . '/mensagens.php';

/** Assuntos que já entram como URGENTE (🚨 no ticket e aviso automático pro Jean). */
const OUVIDORIA_ASSUNTOS_URGENTES = ['apreensao'];

const OUVIDORIA_ASSUNTOS = [
    'pagamento' => '💰 Pagamento',
    'multa'     => '🚦 Multa de trânsito',
    'contrato'  => '📄 Dúvida sobre contrato',
    'distrato'  => '✂️ Distrato',
    'quitacao'  => '🏦 Quitação do financiamento',
    'apreensao' => '🚨 Veículo apreendido',
    'manutencao' => '🛠️ Comprovante de manutenção',
    'defeito'   => '🔧 Problema no veículo',
    'documentos' => '📑 Documentos / transferência',
    'outro'     => '💬 Outro assunto',
];

/** 10/12/2026 ("nome que manda mensagem tem ser padrão... sempre Vitória /
 *  tanto IA"): toda mensagem da Ouvidoria (resposta automática e caixa) sai
 *  assinada com o mesmo nome, nunca o nome de quem está logado. */
if (!defined('OUVIDORIA_NOME_ATENDENTE')) define('OUVIDORIA_NOME_ATENDENTE', 'Vitória');
function ouvidoriaAssinatura(): string {
    return '*' . OUVIDORIA_NOME_ATENDENTE . ' (Ouvidoria):*';
}

function ouvidoriaDentroHorario(?int $ts = null): bool {
    $ts ??= time();
    if ((int)date('N', $ts) > 5) return false;
    $hm = date('H:i', $ts);
    return $hm >= '10:00' && $hm < '19:00';
}

/** Quando começou o "fora do horário" atual (ex: sexta 19h), andando pra trás de 15 em 15 min (máx. 4 dias). */
function ouvidoriaInicioForaHorario(?int $agora = null): int {
    $t = $agora ?? time();
    if (ouvidoriaDentroHorario($t)) return $t;
    $t -= $t % 900;
    for ($i = 0; $i < 4 * 96; $i++) {
        if (ouvidoriaDentroHorario($t - 900)) return $t;
        $t -= 900;
    }
    return $t;
}

function ouvidoriaConversa(string $telefone): array {
    $st = getDB()->prepare('SELECT * FROM ouvidoria_conversas WHERE telefone = ?');
    $st->execute([normalizarTelefone($telefone) ?: $telefone]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: ['telefone' => $telefone, 'nome' => '', 'assunto' => '', 'ia_pausada' => 0, 'ultima_auto_assunto' => '', 'ultima_auto_em' => null, 'oportunidade_id' => null, 'venda_id' => null];
}

function ouvidoriaSalvarConversa(string $telefone, array $campos): void {
    $tel = normalizarTelefone($telefone) ?: $telefone;
    $db = getDB();
    $db->prepare("INSERT OR IGNORE INTO ouvidoria_conversas (telefone) VALUES (?)")->execute([$tel]);
    $sets = [];
    $vals = [];
    foreach ($campos as $k => $v) {
        if (!in_array($k, ['nome', 'assunto', 'ia_pausada', 'ultima_auto_assunto', 'ultima_auto_em', 'oportunidade_id', 'venda_id'], true)) continue;
        $sets[] = "{$k} = ?";
        $vals[] = $v;
    }
    if (!$sets) return;
    $vals[] = $tel;
    dbComRetry(fn() => $db->prepare('UPDATE ouvidoria_conversas SET ' . implode(', ', $sets) . ", updated_at = datetime('now','localtime') WHERE telefone = ?")->execute($vals));
}

/** Palavras-chave (sem IA) — decide sozinho os casos claros. */
function ouvidoriaClassificarPorPalavra(string $texto): ?string {
    $t = mb_strtolower(strtr($texto, ['á'=>'a','à'=>'a','ã'=>'a','â'=>'a','é'=>'e','ê'=>'e','í'=>'i','ó'=>'o','ô'=>'o','õ'=>'o','ú'=>'u','ç'=>'c','Á'=>'a','É'=>'e','Í'=>'i','Ó'=>'o','Ú'=>'u','Ç'=>'c']));
    // 20/11/2026, "engloba tudo ai para facilitar atendimento nos ticket" —
    // ordem = prioridade quando a mensagem mistura assuntos ("quero desfazer,
    // carro com problema, carro foi preso" → apreensão, o mais urgente).
    if (preg_match('/\b((carro|moto|veiculo|caminhao)( foi| ta| esta| ficou)? (preso|presa|apreendid[oa]|guinchad[oa]|recolhid[oa])|apreend(eram|ido|ida|eu)|guinch(aram|ado|ada)|patio|deposito do detran|blitz|policia (pegou|levou|parou)|roubad[oa]|furtad[oa])/u', $t)) return 'apreensao';
    if (preg_match('/\b(distrato|rescis|rescindir|cancelar (o |meu |a )?(contrato|negocio|compra)|desistir|desisto|desist|desfaz|disfaz|desmanchar (o )?negocio|devolver (o |a )?(carro|moto|veiculo)|quero (meu dinheiro|o dinheiro) de volta|reembolso|estorno)/u', $t)) return 'distrato';
    // Vendedor que passou o carro pra Fastcar e o banco está cobrando/ligando
    // sobre a quitação. Antes de 'pagamento' ("quitar" ≠ "paguei").
    if (preg_match('/\b(banco (esta |ta |fica |vive )?(me )?(ligando|ligou|liga|cobrando|cobra|mandando)|quitar|quitacao|quitam|quitarao|vao quitar|saldo devedor|financiamento (ainda |esta |ta )?(em aberto|no meu nome|nao (foi )?quitado)|nao quitaram|venceu (o )?prazo|prazo (vencido|venceu|ja passou|estourou)|passou (do|o) prazo|notificacao extrajudicial|busca e apreensao|nome (sujo|negativado)|negativad)/u', $t)) return 'quitacao';
    if (preg_match('/\b(multa|multas|infracao|autuacao|notificacao de transito|notificacao de autuacao|notificacao de penalidade|radar|condutor|indicacao|indicar (o )?(motorista|condutor)|pontos na (cnh|carteira)|pontuacao)/u', $t)) return 'multa';
    // 10/12/2026: comprovante da manutenção obrigatória do termo de retirada
    // (valida a garantia de motor/câmbio). Antes de 'defeito' (que pega
    // "motor/câmbio/oficina/garantia") e de 'pagamento' ("comprovante").
    if (preg_match('/\b(troca(r|quei|ei)? (de |do |o )?oleo|troquei (o )?oleo|fiz a troca|filtro de oleo|filtro do oleo|oleo do (motor|cambio)|fluido do cambio|revisao feita|fiz (a )?revisao|nota da oficina|manutencao (feita|obrigatoria)|fiz a manutencao|comprovante da manutencao|validar (a )?garantia)/u', $t)) return 'manutencao';
    if (preg_match('/\b(problema(s)? (no|com o|com a|na) (carro|moto|veiculo|motor|cambio|freio|suspensao)|carro com problema|(carro|moto|veiculo) com problema|defeito|quebr(ou|ado|ada)|nao (liga|pega|anda)|parou de funcionar|barulho|vazamento|vazando|superaquec|luz (de injecao|do painel|acesa)|motor|cambio|embreagem|oficina|mecanico|garantia|vicio oculto)/u', $t)) return 'defeito';
    if (preg_match('/\b(transferencia|transferir (o |pro )?(carro|veiculo|nome|documento)|documento do (carro|veiculo)|crlv|dut|crv|recibo|licenciamento|ipva|vistoria do detran|placa|segunda via|2a via)/u', $t)) return 'documentos';
    if (preg_match('/\b(paguei|pago|pagamento|comprovante|pix|boleto|transferi|depositei|quitei|parcela paga|parcela|atrasad[oa]|segunda via do boleto)/u', $t)) return 'pagamento';
    if (preg_match('/\b(contrato|clausula|assinatura|assinar)/u', $t)) return 'contrato';
    return null;
}

function _ouvidoriaPromptAssunto(): string {
    return "Você classifica mensagens que clientes da Fastcar (empresa que compra e revende veículos) mandam pra OUVIDORIA.\n"
        . "Responda SÓ um JSON: {\"assunto\":\"apreensao|distrato|quitacao|multa|manutencao|defeito|documentos|pagamento|contrato|outro\"}.\n"
        . "Se a mensagem misturar assuntos, escolha o PRIMEIRO desta lista que se aplica (o mais urgente).\n"
        . "- apreensao: o veículo foi preso, apreendido, guinchado, levado pro pátio, roubado ou furtado.\n"
        . "- distrato: quer cancelar/desfazer o negócio, desistir, devolver o veículo, dinheiro de volta.\n"
        . "- quitacao: quem VENDEU o veículo pra Fastcar e o banco do financiamento está ligando/cobrando, pergunta quando a Fastcar vai quitar o financiamento, nome negativado, notificação do banco.\n"
        . "- multa: multa de trânsito, notificação de autuação/penalidade, indicação/identificação de condutor, pontos na CNH.\n"
        . "- manutencao: o cliente avisa que FEZ a manutenção pedida no termo (troca de óleo, filtro, câmbio, revisão) ou manda a nota/comprovante dela pra validar a garantia.\n"
        . "- defeito: problema mecânico/elétrico no veículo, defeito, quebrou, não liga, garantia, oficina.\n"
        . "- documentos: transferência, CRLV/documento do carro, licenciamento, IPVA, placa, recibo.\n"
        . "- pagamento: pagou parcela/entrada, manda comprovante, pergunta de boleto/pix/baixa de pagamento.\n"
        . "- contrato: dúvida sobre cláusulas, condições ou prazos do contrato.\n"
        . "- outro: qualquer outra coisa.\n";
}

function _ouvidoriaExtrairAssuntoJson(string $resposta): ?string {
    if (preg_match('/"assunto"\s*:\s*"([a-z]+)"/', $resposta, $mm) && isset(OUVIDORIA_ASSUNTOS[$mm[1]])) return $mm[1];
    return null;
}

/** IA (Gemini → GPT) pra texto que as palavras não resolveram. */
function ouvidoriaClassificarTextoIA(string $texto): ?string {
    $prompt = _ouvidoriaPromptAssunto() . "\nMensagem do cliente: \"" . mb_substr($texto, 0, 800) . "\"";
    $geminiKey = getConfig('gemini_api_key') ?: '';
    if ($geminiKey) {
        $r = geminiCall($prompt, $geminiKey, getConfig('gemini_model') ?: 'gemini-3.5-flash-lite', 60, 0.0);
        if (is_string($r) && ($a = _ouvidoriaExtrairAssuntoJson($r))) return $a;
    }
    $openaiKey = getConfig('openai_api_key') ?: '';
    if ($openaiKey) {
        $r = openaiCall($prompt, $openaiKey, getConfig('openai_model') ?: 'gpt-4o-mini', 60, 0.0);
        if (is_string($r) && ($a = _ouvidoriaExtrairAssuntoJson($r))) return $a;
    }
    return null;
}

/**
 * Foto/PDF/vídeo: a IA olha o arquivo, diz o assunto e descreve em 1 frase
 * (vai pro histórico da conversa, igual ao inbox de compra). Sem chave Gemini
 * → null (a mídia continua salva e visível, só sem descrição).
 */
function ouvidoriaAnalisarMidiaIA(string $bytes, string $mime): ?array {
    $geminiKey = getConfig('gemini_api_key') ?: '';
    if (!$geminiKey || $bytes === '' || !preg_match('#^(image/|video/|application/pdf)#', $mime)) return null;
    $prompt = "Esse arquivo foi mandado por um cliente pra ouvidoria de uma empresa que compra e revende veículos. "
        . "Diga o assunto: comprovante de pagamento (pix, boleto, transferência) = pagamento; notificação de multa/infração de trânsito = multa; "
        . "contrato ou distrato = contrato/distrato; cobrança/notificação do BANCO do financiamento (saldo devedor, quitação, busca e apreensão) = quitacao; auto/termo de apreensão, remoção ou recolhimento do veículo, boletim de ocorrência de roubo = apreensao; nota fiscal, recibo ou ordem de serviço de oficina/troca de óleo de uma manutenção JÁ FEITA (óleo, filtro, câmbio, revisão) = manutencao; foto/vídeo de defeito, orçamento de oficina = defeito; CRLV, recibo, documento de transferência, IPVA/licenciamento = documentos; qualquer outra coisa = outro. "
        . "E descreva em 1 frase curta o que é (se for comprovante, diga valor, data e quem pagou quando estiver visível; se for multa: placa, data e valor da infração e o prazo pra indicar o condutor, quando estiver escrito). "
        . "Se for manutenção, diga na descrição o que foi feito, a data, o KM e a oficina quando estiver visível. Se for comprovante de pagamento, preencha também \"comprovante\" com o que estiver escrito: valor (número, ex 850.00), data (AAAA-MM-DD), pagador (nome de quem pagou), recebedor (nome de quem recebeu), tipo (pix|boleto|transferencia|deposito|outro); campo que não estiver visível fica null. Se não for comprovante, \"comprovante\": null. "
        . "Nunca invente o que não está visível. Responda SÓ um JSON: {\"assunto\":\"apreensao|distrato|quitacao|multa|manutencao|defeito|documentos|pagamento|contrato|outro\",\"descricao\":\"...\",\"comprovante\":null}.";
    $r = geminiCallComMidia($prompt, $mime, base64_encode($bytes), $geminiKey, getConfig('gemini_model') ?: 'gemini-3.5-flash-lite', 300, 0.0);
    if ($r === '') return null;
    $desc = '';
    if (preg_match('/"descricao"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/u', $r, $mm)) $desc = trim((string)json_decode('"' . $mm[1] . '"'));
    $comprovante = null;
    if (preg_match('/\{.*\}/s', $r, $mj)) {
        $j = json_decode($mj[0], true);
        if (is_array($j) && is_array($j['comprovante'] ?? null)) {
            $c = $j['comprovante'];
            $valor = is_numeric($c['valor'] ?? null) ? round((float)$c['valor'], 2) : (isset($c['valor']) && is_string($c['valor']) ? valorMonetario(preg_replace('/[^\d,.]/', '', $c['valor'])) : null);
            $data = is_string($c['data'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $c['data']) && checkdate((int)substr($c['data'], 5, 2), (int)substr($c['data'], 8, 2), (int)substr($c['data'], 0, 4)) ? $c['data'] : null;
            $comprovante = [
                'valor' => $valor && $valor > 0 ? $valor : null,
                'data' => $data,
                'pagador' => mb_substr(trim((string)($c['pagador'] ?? '')), 0, 80),
                'recebedor' => mb_substr(trim((string)($c['recebedor'] ?? '')), 0, 80),
                'tipo' => in_array($c['tipo'] ?? '', ['pix', 'boleto', 'transferencia', 'deposito', 'outro'], true) ? $c['tipo'] : '',
            ];
        }
    }
    return ['assunto' => _ouvidoriaExtrairAssuntoJson($r), 'descricao' => $desc, 'comprovante' => $comprovante];
}

/** Receitas em aberto (pendente/atrasado) do cliente desse telefone — venda, cliente ou cliente Asaas. */
function ouvidoriaLancamentosEmAbertoDoTelefone(string $tel): array {
    $db = getDB();
    $conds = []; $vals = [];
    $st = $db->prepare('SELECT id FROM vendas WHERE comprador_telefone = ?'); $st->execute([$tel]);
    if ($ids = $st->fetchAll(PDO::FETCH_COLUMN)) { $conds[] = 'venda_id IN (' . implode(',', array_map('intval', $ids)) . ')'; }
    $st = $db->prepare('SELECT id FROM clientes WHERE telefone = ?'); $st->execute([$tel]);
    if ($ids = $st->fetchAll(PDO::FETCH_COLUMN)) { $conds[] = 'cliente_id IN (' . implode(',', array_map('intval', $ids)) . ')'; }
    try {
        $st = $db->prepare('SELECT asaas_id FROM fin_asaas_clientes WHERE telefone = ? OR telefone = ?');
        $st->execute([$tel, preg_replace('/^55/', '', $tel)]);
        if ($ids = $st->fetchAll(PDO::FETCH_COLUMN)) {
            $conds[] = 'asaas_customer_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $vals = array_merge($vals, $ids);
        }
    } catch (Throwable $e) {}
    if (!$conds) return [];
    $st = $db->prepare("SELECT id, descricao, valor, data_vencimento, status, parcela_numero, parcela_total, venda_id FROM fin_lancamentos
        WHERE tipo = 'receita' AND origem = 'asaas' AND status IN ('pendente','atrasado') AND (" . implode(' OR ', $conds) . ")
        ORDER BY data_vencimento, id LIMIT 30");
    $st->execute($vals);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Cliente mandou comprovante na ouvidoria (21/11/2026, "se cliente mandar
 * comprovante ia ler comprovante faz notificação para número do sistema").
 * Avisa o(s) número(s) de Configurações → Ouvidoria ("avisar comprovante")
 * — vazio = notificacao_leads_whatsapp — e o sino do financeiro/super admin.
 * Só AVISA: nunca dá baixa sozinho (o financeiro confere no extrato).
 */
function ouvidoriaAvisarComprovante(string $tel, string $nome, ?array $comp, string $descricao, int $msgId): bool {
    try {
        $comp = $comp ?? [];
        // 2 fotos do mesmo comprovante seguidas = 1 aviso só.
        $chave = 'ouv_comprov_' . md5($tel . '|' . ($comp['valor'] ?? '') . '|' . ($comp['data'] ?? ''));
        if (avisoRepetidoRecente($chave, 900)) return false;

        $abertos = ouvidoriaLancamentosEmAbertoDoTelefone($tel);
        $bate = null;
        if (!empty($comp['valor'])) {
            foreach ($abertos as $l) if (abs((float)$l['valor'] - (float)$comp['valor']) < 0.01) { $bate = $l; break; }
        }
        $fmt = fn($v) => 'R$ ' . number_format((float)$v, 2, ',', '.');
        $rotParcela = function (array $l): string {
            if ($l['parcela_numero'] !== null) return (int)$l['parcela_numero'] === 0 ? 'Entrada' : 'Parcela ' . (int)$l['parcela_numero'] . ($l['parcela_total'] ? '/' . (int)$l['parcela_total'] : '');
            return mb_substr((string)$l['descricao'], 0, 40);
        };
        $base = appBaseUrl();
        $linhas = ["🧾 *Comprovante recebido na ouvidoria*", "Cliente: " . ($nome !== '' ? $nome : 'sem nome') . " ({$tel})"];
        if (!empty($comp['valor'])) $linhas[] = 'Valor: ' . $fmt($comp['valor']);
        if (!empty($comp['data'])) $linhas[] = 'Data: ' . date('d/m/Y', strtotime($comp['data']));
        if (!empty($comp['tipo'])) $linhas[] = 'Tipo: ' . ['pix' => 'Pix', 'boleto' => 'Boleto', 'transferencia' => 'Transferência', 'deposito' => 'Depósito', 'outro' => 'Outro'][$comp['tipo']];
        if (!empty($comp['pagador'])) $linhas[] = 'Pagou: ' . $comp['pagador'];
        if (!empty($comp['recebedor'])) $linhas[] = 'Recebeu: ' . $comp['recebedor'];
        if (empty($comp['valor']) && $descricao !== '') $linhas[] = 'Leitura: ' . mb_substr($descricao, 0, 200);
        if (empty($comp['valor']) && $descricao === '') $linhas[] = 'Não deu pra ler o arquivo — confira na conversa.';
        if ($bate) {
            $linhas[] = "✅ Bate com: {$rotParcela($bate)} — venc. " . ($bate['data_vencimento'] ? date('d/m/Y', strtotime($bate['data_vencimento'])) : '—') . ' — ' . $fmt($bate['valor']) . " ({$bate['status']})";
        } elseif ($abertos) {
            $tot = array_sum(array_column($abertos, 'valor'));
            $linhas[] = '⚠️ Não bate exato com nenhuma parcela. Em aberto: ' . count($abertos) . ' lançamento(s), ' . $fmt($tot) . '.';
        } else {
            $linhas[] = 'Nenhuma parcela em aberto achada pra esse telefone.';
        }
        $linhas[] = '';
        $linhas[] = 'Conferir no extrato antes de dar baixa (o sistema não baixa sozinho).';
        $linhas[] = $base . '/admin/ouvidoria_inbox.php?telefone=' . rawurlencode($tel);
        $msg = implode("\n", $linhas);

        $numeros = array_filter(array_map('trim', explode(',', (string)(getConfig('ouvidoria_comprovante_whatsapp') ?: getConfig('notificacao_leads_whatsapp') ?: ''))));
        $enviou = false;
        foreach (array_unique($numeros) as $n) { if (zapiEnviarTextoInterno($n, $msg)) $enviou = true; }

        // Sino: financeiro (lá abre Lançamentos) e super admin (abre a conversa).
        $titulo = '🧾 Comprovante — ' . ($nome !== '' ? $nome : $tel) . (!empty($comp['valor']) ? ' — ' . $fmt($comp['valor']) : '');
        $resumo = $bate ? 'Bate com ' . $rotParcela($bate) : (!empty($comp['valor']) ? 'Conferir no extrato' : 'Conferir o arquivo');
        foreach (getDB()->query("SELECT id, perfil FROM usuarios WHERE bloqueado = 0 AND perfil IN ('super_admin','financeiro')")->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $url = $u['perfil'] === 'financeiro'
                ? ($bate ? '/admin/financeiro-lancamentos.php?action=edit&id=' . (int)$bate['id'] : '/admin/financeiro-lancamentos.php?status=atrasado&todos_periodos=1')
                : '/admin/ouvidoria_inbox.php?telefone=' . rawurlencode($tel);
            criarNotificacao((int)$u['id'], 'comprovante', $titulo, $resumo, $url);
        }
        try {
            getDB()->prepare("INSERT INTO cobranca_eventos (tipo, origem, telefone, nome, valor, bate_lancamento_id, venda_id, mensagem_id) VALUES ('comprovante', 'ouvidoria', ?, ?, ?, ?, ?, ?)")
                ->execute([$tel, $nome, $comp['valor'] ?? null, $bate ? (int)$bate['id'] : null, $bate && $bate['venda_id'] ? (int)$bate['venda_id'] : null, $msgId ?: null]);
        } catch (Throwable $e) {}
        auditoriaRegistrar('ouvidoria_comprovante', null, 'Sistema', 'whatsapp_mensagem', $msgId ?: null,
            "Comprovante de {$tel}" . (!empty($comp['valor']) ? ' — ' . $fmt($comp['valor']) : '') . ($bate ? " (bate com lançamento #{$bate['id']})" : '') . ($enviou ? ' — aviso no WhatsApp' : ' — WhatsApp de aviso não enviado'));
        return $enviou;
    } catch (Throwable $e) {
        return false; // nunca derruba o webhook
    }
}

/** Texto fixo da resposta (nunca gerado pela IA). */
/**
 * Prazo de quitação do contrato de COMPRA ligado ao telefone (20/11/2026,
 * "banco está me ligando quando vão quitar financiamento"). Só devolve texto
 * quando o contrato tem prazo E data de início — nunca chuta (regra #3).
 */
function ouvidoriaPrazoQuitacaoTexto(string $telefone, ?int $oportunidadeId = null): string {
    $GLOBALS['_ouvidoriaQuitacaoVencida'] = false;
    try {
        $db = getDB();
        if (!$oportunidadeId) {
            $st = $db->prepare("SELECT o.id FROM oportunidades o JOIN clientes c ON c.id = o.cliente_id
                WHERE c.telefone = ? AND o.etapa = 'fechado' ORDER BY o.id DESC LIMIT 1");
            $st->execute([$telefone]);
            $oportunidadeId = (int)($st->fetchColumn() ?: 0) ?: null;
        }
        if (!$oportunidadeId) return '';
        $st = $db->prepare("SELECT o.prazo_quitacao_meses, o.data_entrega_posse, o.data_compra,
                (SELECT MIN(ct.assinado_em) FROM contratos ct WHERE ct.oportunidade_id = o.id AND ct.tipo = 'compra' AND ct.status = 'assinado') AS assinado_em
            FROM oportunidades o WHERE o.id = ? AND o.etapa = 'fechado'");
        $st->execute([$oportunidadeId]);
        $o = $st->fetch();
        if (!$o || (int)$o['prazo_quitacao_meses'] <= 0) return '';
        $inicio = $o['data_entrega_posse'] ?: ($o['assinado_em'] ?: $o['data_compra']);
        if (!$inicio || !strtotime((string)$inicio)) return '';
        $meses = (int)$o['prazo_quitacao_meses'];
        $fim = strtotime(date('Y-m-d', strtotime((string)$inicio)) . " +{$meses} months");
        $iniTxt = date('d/m/Y', strtotime((string)$inicio));
        if ($fim < strtotime(date('Y-m-d'))) {
            // Prazo já passou: nunca dá "previsão" no passado — avisa a equipe com prioridade.
            $GLOBALS['_ouvidoriaQuitacaoVencida'] = true;
            return "O prazo previsto no seu contrato ({$meses} meses a partir de {$iniTxt}, até " . date('m/Y', $fim) . ") já passou — já avisamos nossa equipe pra verificar a situação da quitação com prioridade.";
        }
        return "No seu contrato, o prazo é de até {$meses} meses a partir de {$iniTxt} (previsão: até " . date('m/Y', $fim) . ").";
    } catch (Throwable $e) {
        return '';
    }
}

function ouvidoriaMontarResposta(string $assunto, bool $temArquivo, bool $dentroHorario, string $nome = '', string $extra = ''): string {
    $oi = $nome !== '' ? "Olá, {$nome}! " : 'Olá! ';
    $horario = $dentroHorario
        ? 'Um atendente da ouvidoria te responde por aqui em breve.'
        : 'Nosso horário de atendimento da ouvidoria é de segunda a sexta, das 10h às 19h — respondemos no próximo dia útil.';
    $horarioFixo = 'A ouvidoria atende de segunda a sexta, das 10h às 19h.';
    switch ($assunto) {
        case 'pagamento':
            return $temArquivo
                ? "{$oi}Recebemos seu comprovante de pagamento ✅ Obrigado! Nosso financeiro vai conferir e dar baixa. {$horario}"
                : "{$oi}Sobre pagamento: pode mandar o comprovante por aqui (foto ou PDF) que a gente registra. {$horario}";
        case 'multa':
            // 20/11/2026, "maioria indicação de multas ou condutor" — o foco é
            // indicar o condutor dentro do prazo que vem na notificação.
            return $temArquivo
                ? "{$oi}Recebemos a notificação ✅ Vamos providenciar a indicação do condutor responsável. Se tiver outras notificações, manda todas por aqui (frente e verso). {$horario}"
                : "{$oi}Sobre multa / indicação de condutor: manda por aqui a foto da notificação (frente e verso), a placa do veículo e a data em que você recebeu — com isso a gente providencia a indicação do condutor responsável. Importante: o prazo pra indicar vem escrito na notificação, por isso manda o quanto antes. {$horario}";
        case 'distrato':
            $end = trim((string)(getConfig('empresa_endereco') ?: ''));
            $presencial = $end !== ''
                ? "Se preferir, podemos te atender presencialmente na nossa sede ({$end}) — é só combinar o melhor dia."
                : 'Se preferir, podemos te atender presencialmente na nossa sede — é só combinar o melhor dia.';
            return "{$oi}Recebemos seu pedido sobre distrato. {$horarioFixo} {$presencial}"
                . ($dentroHorario ? ' Um atendente te responde por aqui em breve.' : ' Respondemos no próximo dia útil.');
        case 'apreensao':
            return "{$oi}Sentimos muito pelo transtorno. Já avisamos nossa equipe pra verificar com prioridade. "
                . "Pra agilizar, manda por aqui: a placa, onde o veículo está (pátio/delegacia), o motivo informado e a foto do termo de apreensão/remoção (ou do boletim de ocorrência, se foi roubo/furto). "
                . ($dentroHorario ? 'Um atendente te responde por aqui em breve.' : 'Nosso horário de atendimento da ouvidoria é de segunda a sexta, das 10h às 19h — vamos tratar logo no próximo dia útil.');
        case 'manutencao':
            return $temArquivo
                ? "{$oi}Recebemos o comprovante da manutenção ✅ A equipe confere e confirma a sua garantia de motor e câmbio. {$horario}"
                : "{$oi}Pra validar a sua garantia de motor e câmbio, manda por aqui a foto da nota ou do comprovante da oficina (troca de óleo, filtro, câmbio), com a data e o KM. {$horario}";
        case 'defeito':
            return $temArquivo
                ? "{$oi}Recebemos ✅ Se tiver mais fotos, vídeo ou orçamento da oficina, pode mandar por aqui. {$horario}"
                : "{$oi}Sentimos pelo problema no veículo. Pra gente analisar, manda por aqui: a placa, o que está acontecendo e desde quando, e fotos ou vídeo do problema (se já levou na oficina, o orçamento também ajuda). {$horario}";
        case 'documentos':
            return $temArquivo
                ? "{$oi}Recebemos o documento ✅ {$horario}"
                : "{$oi}Sobre documentos/transferência do veículo: manda por aqui a placa e o que você precisa (ou o que está pendente) que a gente verifica. {$horario}";
        case 'quitacao':
            $num = trim((string)(getConfig('ouvidoria_numero_publico') ?: ''));
            $numTxt = $num !== '' ? "o número da nossa ouvidoria: *{$num}*" : 'este mesmo número da nossa ouvidoria';
            $vencido = !empty($GLOBALS['_ouvidoriaQuitacaoVencida']);
            return ($vencido
                    ? "{$oi}Pelo contrato, a quitação do financiamento junto ao banco é responsabilidade da Fastcar."
                    : "{$oi}Fique tranquilo(a): pelo contrato, a quitação do financiamento junto ao banco é responsabilidade da Fastcar e é feita dentro do prazo combinado no contrato.")
                . ($extra !== '' ? " {$extra}" : '')
                . " Se o banco te ligar, pode passar {$numTxt} — a gente atende e explica a situação pra eles. "
                . "Se chegar alguma notificação por escrito do banco, manda a foto por aqui. {$horario}";
        case 'contrato':
            return "{$oi}Recebemos sua dúvida sobre o contrato. {$horarioFixo} "
                . ($dentroHorario ? 'Um atendente te responde por aqui em breve.' : 'Respondemos no próximo dia útil.');
        default:
            return "{$oi}Recebemos sua mensagem na ouvidoria da Fastcar ✅ {$horario}";
    }
}

/* ---------------------------------------------------------------------------
 * TICKETS (20/11/2026, "será da para salvar esses tiket") — 1 ticket por
 * assunto: assunto novo = ticket novo; mesmo assunto continua no ticket
 * aberto; depois de resolvido, mensagem nova abre outro. Protocolo
 * OUV-AAAA-NNNNN vai pro cliente na 1ª resposta do ticket.
 * ------------------------------------------------------------------------- */

const OUVIDORIA_TICKET_STATUS = [
    'aberto'         => '🆕 Aberto',
    'em_atendimento' => '💬 Em atendimento',
    'resolvido'      => '✅ Resolvido',
];

function ouvidoriaTicketsAtivos(string $telefone): array {
    $st = getDB()->prepare("SELECT * FROM ouvidoria_tickets WHERE telefone = ? AND status != 'resolvido' ORDER BY id DESC");
    $st->execute([$telefone]);
    return $st->fetchAll();
}

function ouvidoriaBuscarTicket(int $id): ?array {
    $st = getDB()->prepare("SELECT * FROM ouvidoria_tickets WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/**
 * Acha o ticket certo pra esta mensagem ou abre um novo.
 * Retorna [ticket, novo(bool)].
 * 20/11/2026, "cada mensagem que cliente manda ele gera protocolo" — enquanto a
 * conversa tiver ticket aberto, TODA mensagem entra nele (1 protocolo por
 * atendimento, não por assunto). O assunto do ticket só muda quando era
 * 'outro' ou quando chega um assunto urgente. Ticket novo só depois de
 * resolvido.
 */
function ouvidoriaTicketParaMensagem(string $telefone, string $assunto, string $nome, array $conv, string $resumo): array {
    $db = getDB();
    $ativos = ouvidoriaTicketsAtivos($telefone);
    if ($ativos) {
        $t = $ativos[0];
        $vira = $assunto !== 'outro' && $t['assunto'] !== $assunto
            && ($t['assunto'] === 'outro'
                || (in_array($assunto, OUVIDORIA_ASSUNTOS_URGENTES, true) && !in_array($t['assunto'], OUVIDORIA_ASSUNTOS_URGENTES, true)));
        if ($vira) {
            $db->prepare("UPDATE ouvidoria_tickets SET assunto = ?, updated_at = datetime('now','localtime') WHERE id = ?")
               ->execute([$assunto, $t['id']]);
            auditoriaRegistrar('ouvidoria_ticket_reclassificado', null, 'Sistema', 'ouvidoria_ticket', (int)$t['id'],
                "Ticket {$t['protocolo']} ({$telefone}): assunto " . (OUVIDORIA_ASSUNTOS[$t['assunto']] ?? $t['assunto'])
                . ' → ' . (OUVIDORIA_ASSUNTOS[$assunto] ?? $assunto) . '.');
            $t['assunto'] = $assunto;
        }
        return [$t, false];
    }
    // 27/11/2026, "se cliente abrir se for mesmo assunto mantém mesmo protocolo":
    // ticket resolvido nos últimos 30 dias com o MESMO assunto reabre (mesmo
    // protocolo); assunto diferente abre ticket novo. Mensagem sem assunto claro
    // ('outro') já chega aqui com o assunto da conversa, então também reabre.
    $st = $db->prepare("SELECT * FROM ouvidoria_tickets WHERE telefone = ? AND status = 'resolvido'
        AND resolvido_em >= datetime('now','localtime','-30 days') ORDER BY id DESC LIMIT 1");
    $st->execute([$telefone]);
    $ultimo = $st->fetch();
    if ($ultimo && ($ultimo['assunto'] === $assunto || $assunto === 'outro')) {
        $db->prepare("UPDATE ouvidoria_tickets SET status = 'aberto', resolvido_em = NULL, resolvido_por = NULL,
                updated_at = datetime('now','localtime') WHERE id = ?")->execute([(int)$ultimo['id']]);
        auditoriaRegistrar('ouvidoria_ticket_reaberto', null, 'Sistema', 'ouvidoria_ticket', (int)$ultimo['id'],
            "Protocolo {$ultimo['protocolo']} reaberto — cliente voltou a escrever sobre " . (OUVIDORIA_ASSUNTOS[$ultimo['assunto']] ?? $ultimo['assunto'])
            . ($resumo !== '' ? ': ' . mb_substr($resumo, 0, 200) : '') . '.');
        return [ouvidoriaBuscarTicket((int)$ultimo['id']), false];
    }
    $db->prepare("INSERT INTO ouvidoria_tickets (telefone, nome, assunto, resumo, venda_id, oportunidade_id) VALUES (?, ?, ?, ?, ?, ?)")
       ->execute([$telefone, $nome, $assunto, mb_substr($resumo, 0, 300),
                  !empty($conv['venda_id']) ? (int)$conv['venda_id'] : null,
                  !empty($conv['oportunidade_id']) ? (int)$conv['oportunidade_id'] : null]);
    $id = (int)$db->lastInsertId();
    $protocolo = 'OUV-' . date('Y') . '-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT);
    $db->prepare("UPDATE ouvidoria_tickets SET protocolo = ? WHERE id = ?")->execute([$protocolo, $id]);
    auditoriaRegistrar('ouvidoria_ticket_aberto', null, 'Sistema', 'ouvidoria_ticket', $id,
        "Protocolo {$protocolo} aberto — " . (OUVIDORIA_ASSUNTOS[$assunto] ?? $assunto) . " — {$telefone}" . ($nome !== '' ? " ({$nome})" : '')
        . ($resumo !== '' ? ': ' . mb_substr($resumo, 0, 200) : ''));
    return [ouvidoriaBuscarTicket($id), true];
}

/** Humano respondeu: tickets abertos da conversa passam pra "em atendimento". */
function ouvidoriaTicketsMarcarAtendimento(string $telefone): void {
    getDB()->prepare("UPDATE ouvidoria_tickets SET status = 'em_atendimento',
            primeira_resposta_em = COALESCE(primeira_resposta_em, datetime('now','localtime')),
            updated_at = datetime('now','localtime')
        WHERE telefone = ? AND status = 'aberto'")->execute([$telefone]);
}

function ouvidoriaTicketMudarStatus(int $id, string $status, int $usuarioId, string $resolucao = ''): array {
    if (!isset(OUVIDORIA_TICKET_STATUS[$status])) return ['ok' => false, 'erro' => 'Status inválido.'];
    $t = ouvidoriaBuscarTicket($id);
    if (!$t) return ['ok' => false, 'erro' => 'Ticket não encontrado.'];
    $resolucao = trim($resolucao);
    if ($status === 'resolvido' && $resolucao === '') return ['ok' => false, 'erro' => 'Escreva como foi resolvido.'];
    $db = getDB();
    if ($status === 'resolvido') {
        $db->prepare("UPDATE ouvidoria_tickets SET status = 'resolvido', resolucao = ?, resolvido_por = ?,
                resolvido_em = datetime('now','localtime'),
                primeira_resposta_em = COALESCE(primeira_resposta_em, datetime('now','localtime')),
                updated_at = datetime('now','localtime') WHERE id = ?")->execute([$resolucao, $usuarioId, $id]);
    } else {
        // Reabrir limpa a resolução anterior.
        $db->prepare("UPDATE ouvidoria_tickets SET status = ?, resolvido_em = NULL, resolvido_por = NULL,
                resolucao = CASE WHEN ? = 'em_atendimento' AND status = 'resolvido' THEN '' ELSE resolucao END,
                updated_at = datetime('now','localtime') WHERE id = ?")->execute([$status, $status, $id]);
    }
    return ['ok' => true, 'ticket' => ouvidoriaBuscarTicket($id)];
}

/** Placa brasileira (antiga ABC1234 ou Mercosul ABC1D23) num texto, normalizada. */
function ouvidoriaExtrairPlaca(string $texto): string {
    if (preg_match('/\b([A-Z]{3})[\s\-]?(\d[A-Z0-9]\d{2})\b/u', mb_strtoupper($texto), $m)) return $m[1] . $m[2];
    return '';
}

/** 1ª data dd/mm/aaaa do texto (ex: descrição da IA da notificação de multa) → Y-m-d. */
function ouvidoriaExtrairData(string $texto): ?string {
    if (preg_match('/\b(\d{1,2})\/(\d{1,2})\/(\d{4})\b/', $texto, $m) && checkdate((int)$m[2], (int)$m[1], (int)$m[3])) {
        return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    }
    return null;
}

/**
 * Com quem está (ou estava) o carro — 20/11/2026, "saber com quem tá carro no
 * tiket" / "maioria indicação de multas ou condutor". Pela placa acha o
 * veículo e, nas vendas/locações dele, quem tinha a posse na data informada
 * (ou hoje, sem data): início = data_venda, fim = quando a venda foi
 * cancelada/devolvida (venda_historico). Sem venda cobrindo a data → com a
 * Fastcar. Nunca chuta: placa que não bate com veículo nenhum → null.
 */
function ouvidoriaComQuemEstaCarro(string $placa, ?string $data = null, ?int $oportunidadeId = null): ?array {
    $placa = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $placa));
    if (!$oportunidadeId && strlen($placa) < 7) return null;
    $db = getDB();
    $st = $db->prepare("SELECT o.id, o.veiculo_marca, o.veiculo_modelo, o.veiculo_ano, o.veiculo_placa, o.data_entrega_posse, o.data_compra,
            c.nome AS vendedor_nome, c.telefone AS vendedor_telefone,
            (SELECT MIN(ct.assinado_em) FROM contratos ct WHERE ct.oportunidade_id = o.id AND ct.tipo = 'compra' AND ct.status = 'assinado') AS compra_assinada_em
        FROM oportunidades o LEFT JOIN clientes c ON c.id = o.cliente_id
        WHERE " . ($oportunidadeId ? "o.id = ?" : "REPLACE(REPLACE(UPPER(COALESCE(o.veiculo_placa,'')),'-',''),' ','') = ?") . "
        ORDER BY (o.etapa = 'fechado') DESC, o.id DESC LIMIT 1");
    // Veículo ligado à mão (14/12/2026): placa da mensagem não bate com o cadastro.
    $st->execute([$oportunidadeId ?: $placa]);
    $o = $st->fetch();
    if (!$o) return null;
    $ref = $data ?: date('Y-m-d');
    $veiculo = trim(($o['veiculo_marca'] ?? '') . ' ' . ($o['veiculo_modelo'] ?? '') . ' ' . ($o['veiculo_ano'] ?? ''));
    // Início da posse do comprador: data da venda; venda lançada à mão sem essa data
    // cai na assinatura do contrato e, por último, em quando virou "vendido".
    $st = $db->prepare("SELECT v.*,
            (SELECT MIN(h.created_at) FROM venda_historico h WHERE h.venda_id = v.id AND h.etapa_nova = 'cancelada') AS cancelada_em,
            COALESCE(NULLIF(v.data_venda, ''),
                (SELECT MIN(ct.assinado_em) FROM contratos ct WHERE ct.venda_id = v.id AND ct.status = 'assinado'),
                (SELECT MIN(h.created_at) FROM venda_historico h WHERE h.venda_id = v.id AND h.etapa_nova = 'vendido')) AS inicio_posse
        FROM vendas v WHERE v.oportunidade_id = ? AND v.etapa IN ('vendido','cancelada')
        ORDER BY inicio_posse DESC, v.id DESC");
    $st->execute([(int)$o['id']]);
    foreach ($st->fetchAll() as $v) {
        if (empty($v['inicio_posse'])) continue;
        $ini = substr((string)$v['inicio_posse'], 0, 10);
        $fim = $v['etapa'] === 'cancelada' ? substr((string)($v['cancelada_em'] ?: $v['updated_at']), 0, 10) : null;
        if ($ini <= $ref && ($fim === null || $fim >= $ref)) {
            return [
                'com' => 'comprador', 'venda_id' => (int)$v['id'], 'oportunidade_id' => (int)$o['id'],
                'tipo_contrato' => (string)($v['tipo_contrato'] ?: 'venda'),
                'nome' => (string)$v['comprador_nome'], 'cpf' => (string)$v['comprador_cpf'], 'cnh' => (string)$v['comprador_cnh'],
                'rg' => (string)$v['comprador_rg'], 'endereco' => (string)$v['comprador_endereco'], 'telefone' => (string)$v['comprador_telefone'],
                'desde' => $ini, 'ate' => $fim, 'veiculo' => $veiculo, 'placa' => (string)$o['veiculo_placa'], 'data_ref' => $data,
            ];
        }
    }
    $entrada = substr((string)($o['data_entrega_posse'] ?: $o['compra_assinada_em'] ?: $o['data_compra']), 0, 10);
    // Veículo cadastrado à mão (sem contrato de compra assinado nem data de entrega):
    // a data que existe é a do cadastro, não a da entrada real — nunca aponta um
    // "vendedor" que pode ser placeholder ("Veículo recuperado...", telefone DDD 00).
    $manual = empty($o['data_entrega_posse']) && empty($o['compra_assinada_em']);
    if ($entrada !== '' && $ref < $entrada && $manual) {
        $semVendedor = str_starts_with(preg_replace('/\D/', '', (string)$o['vendedor_telefone']), '5500')
            || str_starts_with((string)$o['vendedor_nome'], 'Veículo recuperado');
        return ['com' => 'antes_cadastro', 'venda_id' => null, 'oportunidade_id' => (int)$o['id'],
                'nome' => $semVendedor ? '' : (string)$o['vendedor_nome'], 'cpf' => '', 'cnh' => '', 'rg' => '', 'endereco' => '', 'telefone' => '',
                'desde' => null, 'ate' => $entrada, 'veiculo' => $veiculo, 'placa' => (string)$o['veiculo_placa'], 'data_ref' => $data, 'tipo_contrato' => ''];
    }
    if ($entrada !== '' && $ref < $entrada) {
        return ['com' => 'vendedor_original', 'venda_id' => null, 'oportunidade_id' => (int)$o['id'], 'nome' => (string)$o['vendedor_nome'],
                'cpf' => '', 'cnh' => '', 'rg' => '', 'endereco' => '', 'telefone' => '', 'desde' => null, 'ate' => $entrada,
                'veiculo' => $veiculo, 'placa' => (string)$o['veiculo_placa'], 'data_ref' => $data, 'tipo_contrato' => ''];
    }
    return ['com' => 'fastcar', 'venda_id' => null, 'oportunidade_id' => (int)$o['id'], 'nome' => 'Fastcar (frota)', 'cpf' => '', 'cnh' => '',
            'rg' => '', 'endereco' => '', 'telefone' => '', 'desde' => $entrada ?: null, 'ate' => null, 'veiculo' => $veiculo,
            'placa' => (string)$o['veiculo_placa'], 'data_ref' => $data, 'tipo_contrato' => ''];
}

/** Placa do ticket: a gravada nele, senão a do negócio vinculado. */
function ouvidoriaPlacaDoTicket(array $t): string {
    if (!empty($t['placa'])) return (string)$t['placa'];
    $db = getDB();
    if (!empty($t['venda_id'])) {
        $st = $db->prepare("SELECT o.veiculo_placa FROM vendas v JOIN oportunidades o ON o.id = v.oportunidade_id WHERE v.id = ?");
        $st->execute([(int)$t['venda_id']]);
        return (string)($st->fetchColumn() ?: '');
    }
    if (!empty($t['oportunidade_id'])) {
        $st = $db->prepare("SELECT veiculo_placa FROM oportunidades WHERE id = ?");
        $st->execute([(int)$t['oportunidade_id']]);
        return (string)($st->fetchColumn() ?: '');
    }
    return '';
}

/** Avisa os super admins no sino (único perfil que vê este canal). */
function ouvidoriaNotificarSuperAdmins(string $telefone, string $assunto, string $resumo, string $protocolo = ''): void {
    try {
        $ids = getDB()->query("SELECT id FROM usuarios WHERE perfil = 'super_admin' AND bloqueado = 0")->fetchAll(PDO::FETCH_COLUMN);
        $rot = OUVIDORIA_ASSUNTOS[$assunto] ?? OUVIDORIA_ASSUNTOS['outro'];
        foreach ($ids as $id) {
            criarNotificacao((int)$id, 'ouvidoria', "📣 Ouvidoria — {$rot}" . ($protocolo !== '' ? " ({$protocolo})" : ''), mb_substr($resumo, 0, 160), '/admin/ouvidoria_inbox.php?telefone=' . rawurlencode($telefone));
        }
    } catch (Throwable $e) {
        // best-effort: notificação nunca derruba o webhook
    }
}

/**
 * Grava a mensagem que acabamos de mandar JÁ com o id do WhatsApp (21/11/2026,
 * "saudação repetida") — sem o id, o eco da própria mensagem (fromMe) chegava
 * pelo webhook e virava uma 2ª linha igual na conversa. Se o eco chegou antes,
 * completa essa linha em vez de duplicar.
 */
function ouvidoriaRegistrarEnviada(string $tel, string $texto, bool $porIa, ?int $usuarioId = null): int {
    $waId = evolutionConsumirUltimoIdEnviado();
    $id = registrarMensagem($tel, 'out', $texto, $waId ?: null, $porIa, 'text', $usuarioId);
    if (!$id && $waId) {
        $db = getDB();
        $db->prepare("UPDATE whatsapp_mensagens SET mensagem = ?, usuario_id = ?, enviado_por_ia = ?, direcao = 'out' WHERE zapi_message_id = ?")
           ->execute([$texto, $usuarioId, $porIa ? 1 : 0, $waId]);
        $st = $db->prepare("SELECT id FROM whatsapp_mensagens WHERE zapi_message_id = ?");
        $st->execute([$waId]);
        $id = (int)$st->fetchColumn();
    }
    // ✓ enviada (10/12/2026) — entregue/visualizada chegam pelo MESSAGES_UPDATE.
    if ($id && $waId) {
        getDB()->prepare("UPDATE whatsapp_mensagens SET status_entrega = 'enviado' WHERE id = ? AND COALESCE(status_entrega,'') = ''")->execute([$id]);
    }
    return (int)$id;
}

/**
 * Mensagem de cortesia ("Ok", "Obrigado", "Boa noite", 👍) — nunca abre ticket
 * novo nem muda o assunto do ticket aberto (21/11/2026).
 */
function ouvidoriaMensagemCurta(string $texto): bool {
    $t = mb_strtolower(trim($texto));
    $t = strtr($t, ['á'=>'a','à'=>'a','ã'=>'a','â'=>'a','é'=>'e','ê'=>'e','í'=>'i','ó'=>'o','ô'=>'o','õ'=>'o','ú'=>'u','ç'=>'c']);
    $t = trim(preg_replace('/[^a-z0-9 ]+/u', ' ', $t));
    $t = preg_replace('/\s+/', ' ', $t);
    if ($t === '') return true; // só emoji/pontuação
    if (preg_match('/^(ok|okay|okk+|blz|beleza|certo|certinho|ta|ta bom|ta certo|ta otimo|show|top|perfeito|otimo|entendi|entendido|combinado|sim|nao|uhum|aham|valeu|vlw|obg|obrigad[oa]|muito obrigad[oa]|obrigad[oa] mesmo|grat[oa]|agradeco|de nada|oi|ola|opa|e ai|bom dia|boa tarde|boa noite|oi bom dia|oi boa tarde|oi boa noite|ola bom dia|ola boa tarde|ola boa noite|tudo bem|tudo bom|amem|deus abencoe|aguardo|fico no aguardo|ate mais|tchau)( (ok|obrigad[oa]|sim|bom dia|boa tarde|boa noite))?$/', $t)) return true;
    return false;
}

/**
 * Mensagem "fromMe" que não é nossa: resposta automática da IA (qualquer modelo
 * de ouvidoriaMontarResposta), mensagem assinada pela caixa/cobrança ("*Nome:*")
 * ou igual a uma enviada nos últimos 10 min. Tudo o resto = humano no celular.
 */
function ouvidoriaPareceMensagemDoSistema(string $tel, string $texto): bool {
    $t = trim($texto);
    if ($t === '' || str_starts_with($t, '[')) return true; // mídia/evento: não decide nada
    if (preg_match('/^\*[^*\n]{1,80}:\*/u', $t)) return true;
    if (str_contains($t, 'protocolo de atendimento')) return true;
    $st = getDB()->prepare("SELECT 1 FROM whatsapp_mensagens WHERE telefone = ? AND direcao = 'out' AND mensagem = ?
        AND created_at >= datetime('now','localtime','-10 minutes') AND id NOT IN (SELECT MAX(id) FROM whatsapp_mensagens WHERE telefone = ?) LIMIT 1");
    $st->execute([$tel, $t, $tel]);
    if ($st->fetchColumn()) return true;
    $conv = ouvidoriaConversa($tel);
    $inicio = mb_substr($t, 0, 80);
    foreach (array_keys(OUVIDORIA_ASSUNTOS) as $a) {
        foreach ([false, true] as $arq) {
            foreach ([false, true] as $hor) {
                foreach ([(string)$conv['nome'], ''] as $nome) {
                    if (mb_substr(ouvidoriaMontarResposta($a, $arq, $hor, $nome), 0, 80) === $inicio) return true;
                }
            }
        }
    }
    return false;
}

/**
 * 26/11/2026 ("repetição da mesma mensagem — sempre manter contexto", print da
 * conversa SERJEIRA de novo): a trava de repetição dependia só de
 * `ouvidoria_conversas.ultima_auto_em` — se essa gravação falhava (banco
 * ocupado) ou a mensagem do cliente chegava com outro identificador, a mesma
 * resposta saía de novo. Aqui confere o histórico de verdade (o que já foi
 * mandado/ecoado pra esse número): mesma resposta automática nas últimas
 * `$horas` = não manda.
 */
function ouvidoriaJaMandouMesmaResposta(string $tel, string $resposta, int $horas = 12): bool {
    $inicio = mb_substr(trim($resposta), 0, 70);
    if (mb_strlen($inicio) < 20) return false;
    try {
        $st = getDB()->prepare("SELECT 1 FROM whatsapp_mensagens WHERE telefone = ? AND direcao = 'out'
            AND substr(mensagem, 1, ?) = ? AND created_at >= datetime('now','localtime', ?) LIMIT 1");
        $st->execute([$tel, mb_strlen($inicio), $inicio, '-' . $horas . ' hours']);
        return (bool)$st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/** Humano respondeu pelo celular: tickets abertos viram "em atendimento" e a IA para de responder. */
function ouvidoriaHumanoRespondeuPeloCelular(string $tel): void {
    try {
        foreach (ouvidoriaTicketsAtivos($tel) as $t) {
            if (($t['status'] ?? '') !== 'aberto') continue;
            auditoriaRegistrar('ouvidoria_ticket_status', null, 'Sistema', 'ouvidoria_ticket', (int)$t['id'],
                "Ticket {$t['protocolo']}: em atendimento (resposta digitada no celular da ouvidoria) — IA parou de responder.");
        }
        ouvidoriaTicketsMarcarAtendimento($tel);
    } catch (Throwable $e) {
        // best-effort: nunca derruba o webhook
    }
}

/** Trava por conversa: 2 mensagens chegando juntas nunca respondem/abrem ticket em dobro. */
function ouvidoriaTravarConversa(string $tel) {
    $dir = dirname(__DIR__, 2) . '/storage';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $f = @fopen($dir . '/ouvidoria_' . md5($tel) . '.lock', 'c'); // md5: telefone nunca vai pro nome do arquivo
    if (!$f) return null;
    // Espera no máximo ~12s (19/11/2026, "sistema ficou lento caindo"): com espera
    // sem limite, uma rajada de mensagens deixava vários workers do PHP-FPM parados
    // na fila desta trava enquanto o 1º chamava IA/WhatsApp — e o sistema inteiro
    // ficava sem worker livre. Passou do tempo, segue sem a trava (o dedup de
    // saudação por ticket continua valendo).
    $limite = microtime(true) + 12;
    while (!flock($f, LOCK_EX | LOCK_NB)) {
        if (microtime(true) >= $limite) { fclose($f); return null; }
        usleep(200000);
    }
    return $f;
}

function processarMensagemOuvidoria(array $payload, ?array $instancia = null): array {
    whatsappCanalRegistro('ouvidoria');
    $vazio = ['ignored' => null, 'telefone' => '', 'texto' => null, 'tipo' => null, 'ia_pausada' => false, 'instancia' => $instancia];

    $messageId = (string)($payload['messageId'] ?? $payload['id'] ?? '');
    $phone     = (string)($payload['phone'] ?? '');
    $fromMe    = !empty($payload['fromMe']);
    $isGroup   = !empty($payload['isGroup']) || str_contains($phone, '-group');

    if (!$phone) return ['ignored' => 'no_phone'] + $vazio;
    if ($isGroup) return ['ignored' => 'group', 'telefone' => $phone] + $vazio;
    if ($messageId && jaProcessado($messageId)) return ['ignored' => 'duplicate', 'telefone' => $phone] + $vazio;
    if ($fromMe) {
        $textoEu = extrairTexto($payload) ?? '[' . tipoMidia($payload) . ']';
        $telEu = normalizarTelefone($phone) ?: $phone;
        // 24/11/2026: resposta digitada NO CELULAR da ouvidoria ("deu certo")
        // nunca pausava a IA — ela seguia mandando a mesma mensagem por cima.
        // Espera a trava da conversa (quem manda a resposta automática segura
        // ela até gravar o id) pra não confundir o eco da nossa própria mensagem.
        $travaEu = ouvidoriaTravarConversa($telEu);
        try {
            $jaEra = $messageId !== '' && jaProcessado($messageId);
            if (!$jaEra) {
                registrarMensagem($phone, 'out', $textoEu, $messageId ?: null, false, 'text', null);
                if (!ouvidoriaPareceMensagemDoSistema($telEu, $textoEu)) {
                    ouvidoriaHumanoRespondeuPeloCelular($telEu);
                }
            }
        } finally {
            if ($travaEu) { flock($travaEu, LOCK_UN); fclose($travaEu); }
        }
        return ['ignored' => $jaEra ? 'duplicate' : 'from_me', 'telefone' => $phone] + $vazio;
    }

    $telNorm = normalizarTelefone($phone) ?: $phone;
    $nomeContato = trim((string)($payload['senderName'] ?? $payload['chatName'] ?? ''));
    $texto = extrairTexto($payload);
    $tipoRegistro = 'text';
    $bytes = null;
    $mime = '';
    $textoFalado = '';
    $assuntoArquivo = null;
    $analise = null;
    $legenda = '';
    if ($texto === null) {
        $tipoBruto = tipoMidia($payload);
        if ($tipoBruto === 'desconhecido') return ['ignored' => 'not_a_message', 'telefone' => $phone] + $vazio;
        $tipoRegistro = $tipoBruto;
        $legenda = '';
        foreach (['image', 'document', 'video'] as $bk) {
            if (!empty($payload[$bk]['caption'])) $legenda = trim((string)$payload[$bk]['caption']);
        }
        $texto = $legenda !== '' ? $legenda : '[' . $tipoRegistro . ']';
        if (in_array($tipoRegistro, ['image', 'document', 'audio', 'video'], true) && $messageId !== '') {
            $m = evolutionBaixarMidiaRecebida($messageId, $tipoRegistro, evolutionCredenciaisOuvidoria());
            if (is_array($m) && !empty($m['bytes'])) {
                $bytes = (string)$m['bytes'];
                $mime = (string)($m['mime'] ?? '');
            }
        }
        // Ouvir/ver (20/11/2026, "ouvir audio imagen"): áudio vira transcrição;
        // foto/PDF/vídeo ganham assunto + descrição da IA. A mídia em si fica salva.
        if ($bytes !== null && $tipoRegistro === 'audio') {
            $transcricao = trim(descreverMidiaComGemini($bytes, $mime ?: 'audio/ogg', 'audio'));
            if ($transcricao !== '') {
                $texto = '🎤 ' . $transcricao;
                $textoFalado = $transcricao;
            }
        } elseif ($bytes !== null && in_array($tipoRegistro, ['image', 'document', 'video'], true)) {
            $analise = ouvidoriaAnalisarMidiaIA($bytes, $mime);
            if ($analise) {
                $assuntoArquivo = $analise['assunto'];
                if ($analise['descricao'] !== '') {
                    $pref = ['image' => '📷 ', 'document' => '📄 ', 'video' => '🎥 '][$tipoRegistro];
                    $texto = $pref . $analise['descricao'] . ($legenda !== '' ? "\n" . $legenda : '');
                }
            }
        }
    }

    $msgId = registrarMensagem($phone, 'in', $texto, $messageId ?: null, false, $tipoRegistro, null);
    if ($bytes !== null && $msgId > 0) {
        $st = getDB()->prepare('SELECT id, nome FROM clientes WHERE telefone = ?');
        $st->execute([$telNorm]);
        $cli = $st->fetch() ?: ['id' => 0, 'nome' => ''];
        salvarMidiaWhatsappRecebida($msgId, $bytes, $mime ?: 'application/octet-stream', $tipoRegistro, (int)$cli['id'], (string)$cli['nome']);
    }
    // Comprovante de pagamento: avisa o número do sistema + sino do financeiro.
    if (!empty($analise) && $analise['assunto'] !== 'manutencao' && ($analise['assunto'] === 'pagamento' || !empty($analise['comprovante']))) {
        $nomeAviso = (string)($cli['nome'] ?? '');
        if ($nomeAviso === '') {
            $st = getDB()->prepare('SELECT comprador_nome FROM vendas WHERE comprador_telefone = ? ORDER BY id DESC LIMIT 1');
            $st->execute([$telNorm]);
            $nomeAviso = ucwords(mb_strtolower((string)$st->fetchColumn()));
        }
        if ($nomeAviso === '') { $cv = ouvidoriaConversa($telNorm); $nomeAviso = (string)($cv['nome'] ?: $nomeContato); }
        ouvidoriaAvisarComprovante($telNorm, $nomeAviso, $analise['comprovante'] ?? null, (string)$analise['descricao'], (int)$msgId);
    }

    // Assunto: palavra-chave → IA (texto) → IA (arquivo) → assunto já da conversa → outro.
    // A chamada de IA fica FORA da trava (só depende do texto) — dentro dela segurava a fila.
    $temArquivo = in_array($tipoRegistro, ['image', 'document'], true);
    // Texto que o cliente escreveu (ou falou no áudio, ou a legenda) — nunca a descrição da IA.
    $textoUtil = $tipoRegistro === 'text' ? $texto : ($textoFalado !== '' ? $textoFalado : $legenda);
    $curta = $tipoRegistro === 'text' && ouvidoriaMensagemCurta($textoUtil);
    $assunto = $textoUtil !== '' ? ouvidoriaClassificarPorPalavra($textoUtil) : null;
    if (!$assunto && $textoUtil !== '' && !$curta) $assunto = ouvidoriaClassificarTextoIA($textoUtil);

    $trava = ouvidoriaTravarConversa($telNorm);
    try {
    $conv = ouvidoriaConversa($telNorm);
    if ($nomeContato !== '' && nomeWhatsappPareceValido($nomeContato) && $conv['nome'] === '') {
        ouvidoriaSalvarConversa($telNorm, ['nome' => $nomeContato]);
        $conv['nome'] = $nomeContato;
    }

    if ((!$assunto || $assunto === 'outro') && $assuntoArquivo && $assuntoArquivo !== 'outro') $assunto = $assuntoArquivo;
    if ((!$assunto || $assunto === 'outro') && $conv['assunto'] !== '' && $conv['assunto'] !== 'outro') $assunto = $conv['assunto'];
    // Cortesia com ticket aberto: fica no ticket mais recente, nunca muda o assunto.
    if ($curta && !ouvidoriaClassificarPorPalavra($textoUtil) && ($ativosCurta = ouvidoriaTicketsAtivos($telNorm))) $assunto = (string)$ativosCurta[0]['assunto'];
    $assunto = $assunto ?: 'outro';
    if ($assunto !== 'outro' || $conv['assunto'] === '') ouvidoriaSalvarConversa($telNorm, ['assunto' => $assunto]);

    // 10/12/2026: comprovante da manutenção obrigatória (foto/PDF) → liga à
    // vistoria da venda e avisa a equipe pra validar a garantia. Nunca valida sozinho.
    if ($assunto === 'manutencao' && $temArquivo && $msgId > 0) {
        try {
            require_once __DIR__ . '/../../includes/veiculo_avaliacoes.php';
            $avGar = veiculoGarantiaRegistrarComprovante($telNorm, (int)$msgId, !empty($conv['venda_id']) ? (int)$conv['venda_id'] : null);
            if ($avGar) {
                if (empty($conv['venda_id'])) ouvidoriaSalvarConversa($telNorm, ['venda_id' => (int)$avGar['venda_id']]);
                auditoriaRegistrar('garantia_comprovante_recebido', null, 'Sistema', 'venda', (int)$avGar['venda_id'],
                    "Comprovante de manutenção recebido na Ouvidoria ({$telNorm}) — vistoria #{$avGar['id']}.");
            }
        } catch (Throwable $e) {}
    }

    $resumoNotif = ($conv['nome'] ?: $telNorm) . ': ' . ($textoUtil !== '' ? $textoUtil : (str_starts_with($texto, '[') ? 'mandou ' . $tipoRegistro : $texto));
    $ticket = null; $ticketNovo = false;
    // "Ok"/"Obrigado" depois de um ticket resolvido (últimos 30 dias) não abre nem reabre.
    $cortesiaPosResolvido = false;
    if ($curta && !ouvidoriaTicketsAtivos($telNorm)) {
        $st = getDB()->prepare("SELECT 1 FROM ouvidoria_tickets WHERE telefone = ? AND resolvido_em >= datetime('now','localtime','-30 days') LIMIT 1");
        $st->execute([$telNorm]);
        $cortesiaPosResolvido = (bool)$st->fetchColumn();
        // "Ok"/"Obrigado" depois de resolver não traz a conversa de volta pra lista.
        if ($cortesiaPosResolvido) {
            try { getDB()->prepare("UPDATE whatsapp_mensagens SET lida = 1 WHERE telefone = ? AND canal = 'ouvidoria' AND direcao = 'in' AND lida = 0")->execute([$telNorm]); } catch (Throwable $e) {}
        }
    }
    if (!$cortesiaPosResolvido) {
        try {
            [$ticket, $ticketNovo] = ouvidoriaTicketParaMensagem($telNorm, $assunto, (string)$conv['nome'], $conv, $resumoNotif);
        } catch (Throwable $e) {
            // best-effort: ticket nunca derruba o webhook
        }
    }
    // 20/11/2026, "mensagens repetidas tem manter sempre mesmo contexto" — com
    // ticket aberto, toda mensagem segue o assunto do ticket (resposta, aviso e
    // conversa), nunca troca de assunto a cada mensagem nova.
    if ($ticket && !empty($ticket['assunto']) && $ticket['assunto'] !== $assunto) {
        $assunto = (string)$ticket['assunto'];
        ouvidoriaSalvarConversa($telNorm, ['assunto' => $assunto]);
    }
    $extraResposta = $assunto === 'quitacao' ? ouvidoriaPrazoQuitacaoTexto($telNorm, !empty($conv['oportunidade_id']) ? (int)$conv['oportunidade_id'] : null) : '';
    // O relato do cliente nas mensagens seguintes entra no resumo do ticket (até 600 caracteres).
    if ($ticket && !$ticketNovo && $textoUtil !== '' && mb_strlen($textoUtil) >= 15) {
        try {
            $novoResumo = trim((string)$ticket['resumo']);
            $trecho = mb_substr(preg_replace('/\s+/', ' ', $textoUtil), 0, 300);
            if (mb_strlen($novoResumo) < 600 && !str_contains($novoResumo, $trecho)) {
                $novoResumo = mb_substr(($novoResumo !== '' ? $novoResumo . ' | ' : '') . $trecho, 0, 600);
                getDB()->prepare("UPDATE ouvidoria_tickets SET resumo = ? WHERE id = ?")->execute([$novoResumo, (int)$ticket['id']]);
                $ticket['resumo'] = $novoResumo;
            }
        } catch (Throwable $e) {}
    }
    // Placa / data da infração lidas da mensagem (ou da descrição da foto) — "com quem está o carro".
    if ($ticket) {
        try {
            $sets = []; $vals = [];
            if (empty($ticket['placa']) && ($pl = ouvidoriaExtrairPlaca($texto . ' ' . $textoUtil)) !== '') { $sets[] = 'placa = ?'; $vals[] = $pl; $ticket['placa'] = $pl; }
            if (empty($ticket['data_ref']) && $assunto === 'multa' && $tipoRegistro !== 'text' && ($dt = ouvidoriaExtrairData($texto))) { $sets[] = 'data_ref = ?'; $vals[] = $dt; $ticket['data_ref'] = $dt; }
            if ($sets) { $vals[] = (int)$ticket['id']; getDB()->prepare('UPDATE ouvidoria_tickets SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals); }
        } catch (Throwable $e) {}
    }
    $urgente = in_array($assunto, OUVIDORIA_ASSUNTOS_URGENTES, true) || ($assunto === 'quitacao' && !empty($GLOBALS['_ouvidoriaQuitacaoVencida']));
    // Sino: cliente mandando mensagem atrás de mensagem vira 1 aviso a cada 10 min
    // (ticket novo e o 1º aviso de urgência avisam na hora; depois disso o ticket
    // urgente segue a mesma regra de 10 min — senão cada mensagem vira um popup).
    $viraUrgenteAgora = $urgente && $ticket && empty($ticket['urgente']);
    if ($ticketNovo || $viraUrgenteAgora || !avisoRepetidoRecente('ouv_sino_' . $telNorm, 600)) {
        if ($ticketNovo || $viraUrgenteAgora) setConfig('ouv_sino_' . $telNorm, (string)time());
        ouvidoriaNotificarSuperAdmins($telNorm, $assunto, ($urgente ? '🚨 URGENTE — ' : ($ticketNovo ? '🆕 ' : '')) . $resumoNotif, (string)($ticket['protocolo'] ?? ''));
    }
    if ($urgente && $ticket && empty($ticket['urgente'])) {
        try { getDB()->prepare("UPDATE ouvidoria_tickets SET urgente = 1 WHERE id = ?")->execute([(int)$ticket['id']]); } catch (Throwable $e) {}
        auditoriaRegistrar('ouvidoria_ticket_urgente', null, 'Sistema', 'ouvidoria_ticket', (int)$ticket['id'],
            "Ticket {$ticket['protocolo']} marcado URGENTE — " . ($assunto === 'quitacao' ? 'quitação com prazo do contrato vencido.' : (OUVIDORIA_ASSUNTOS[$assunto] ?? $assunto) . '.'));
    }
    // Assunto urgente (veículo apreendido, ou quitação com prazo do contrato vencido): o Jean recebe o resumo na hora, 1x por ticket.
    if ($urgente && $ticket && empty($ticket['notificado_em']) && function_exists('ouvidoriaNotificarJean')) {
        try {
            $rj = ouvidoriaNotificarJean((int)$ticket['id'], $assunto === 'quitacao' ? 'Automático: cliente cobrando quitação e o prazo do contrato JÁ VENCEU.' : 'Automático: assunto urgente (veículo apreendido).', 0);
            if (!empty($rj['ok'])) {
                auditoriaRegistrar('ouvidoria_ticket_jean', null, 'Sistema', 'ouvidoria_ticket', (int)$ticket['id'],
                    "Resumo do ticket {$ticket['protocolo']} enviado automaticamente ao Jean (" . implode(', ', $rj['canais'] ?? []) . ').');
            }
        } catch (Throwable $e) {}
    }

    if (!empty($conv['ia_pausada'])) {
        return ['ignored' => null, 'telefone' => $phone, 'texto' => $texto, 'tipo' => $tipoRegistro, 'ia_pausada' => true, 'instancia' => $instancia];
    }
    // Atendente humano já está no ticket: a IA não responde por cima.
    if ($ticket && ($ticket['status'] ?? '') === 'em_atendimento') {
        return ['ignored' => null, 'telefone' => $phone, 'texto' => $texto, 'tipo' => $tipoRegistro, 'ia_pausada' => false, 'instancia' => $instancia, 'assunto' => $assunto, 'respondeu' => false, 'motivo' => 'humano_atendendo'];
    }
    $saudacaoPendente = $ticket && !empty($ticket['protocolo']) && empty($ticket['saudacao_enviada_em']);

    // Nunca repete a mesma resposta: mesmo assunto em até 12h só responde de
    // novo quando chega um arquivo (comprovante/notificação) — e aí no máximo
    // 1 vez a cada 10 min (o cliente manda várias fotos seguidas).
    $chaveResposta = $assunto . ($temArquivo ? ':arquivo' : '');
    $ultimaEm = $conv['ultima_auto_em'] ? strtotime((string)$conv['ultima_auto_em']) : 0;
    $ultimaChave = (string)$conv['ultima_auto_assunto'];
    if ($temArquivo) {
        $responde = $ultimaChave !== $chaveResposta || (time() - $ultimaEm) > 600;
    } else {
        // Texto do mesmo assunto (inclusive depois de já ter confirmado o arquivo) não repete em 12h.
        $responde = explode(':', $ultimaChave)[0] !== $assunto || (time() - $ultimaEm) > 12 * 3600;
        // 20/11/2026, "se ele ficar mandando mensagem" — fora do horário (noite/
        // fim de semana) o mesmo assunto só recebe 1 resposta até a ouvidoria abrir.
        if ($responde && explode(':', $ultimaChave)[0] === $assunto && !ouvidoriaDentroHorario()
            && $ultimaEm >= ouvidoriaInicioForaHorario()) {
            $responde = false;
        }
    }
    if ($curta || $cortesiaPosResolvido) $responde = false; // "Ok", "Obrigado": nunca repete a resposta
    if ($saudacaoPendente) $responde = true; // ticket sem protocolo enviado ainda: manda (1x por ticket)
    if (!$responde) {
        return ['ignored' => null, 'telefone' => $phone, 'texto' => $texto, 'tipo' => $tipoRegistro, 'ia_pausada' => false, 'instancia' => $instancia, 'assunto' => $assunto, 'respondeu' => false];
    }

    $resposta = ouvidoriaMontarResposta($assunto, $temArquivo, ouvidoriaDentroHorario(), (string)$conv['nome'], $extraResposta);
    if ($saudacaoPendente) {
        // 20/11/2026, "sempre pedir descreva situação, essa pergunta chave
        // pra entendermos o ticket" — toda abertura de ticket pede o relato.
        $resposta .= "\n\n👉 Pra gente entender seu caso: *descreva em poucas palavras a sua situação* (o que aconteceu, desde quando e o que você precisa).";
        $resposta .= "\n\nSeu protocolo de atendimento é *{$ticket['protocolo']}*.";
    }
    // Mesma resposta já saiu pra esse número nas últimas 12h: não repete (só
    // ressincroniza a marcação). Saudação de ticket novo leva protocolo próprio, passa.
    if (!$saudacaoPendente && ouvidoriaJaMandouMesmaResposta($telNorm, $resposta)) {
        ouvidoriaSalvarConversa($telNorm, ['ultima_auto_assunto' => $chaveResposta, 'ultima_auto_em' => date('Y-m-d H:i:s')]);
        return ['ignored' => null, 'telefone' => $phone, 'texto' => $texto, 'tipo' => $tipoRegistro, 'ia_pausada' => false, 'instancia' => $instancia, 'assunto' => $assunto, 'respondeu' => false, 'motivo' => 'ja_respondido'];
    }
    $enviou = evolutionEnviarTexto($telNorm, ouvidoriaAssinatura() . "\n" . $resposta, evolutionCredenciaisOuvidoria());
    // 24/11/2026: a Evolution às vezes demora e o envio "falha" por tempo
    // esgotado mesmo a mensagem chegando — sem marcar, a próxima mensagem/evento
    // mandava a mesma resposta de novo. Tempo esgotado conta como enviada pro
    // anti-repetição; erro HTTP ou conexão recusada (certeza de que não saiu) não.
    if ($enviou || stripos((string)evolutionUltimoErro(), 'timed out') !== false) {
        ouvidoriaSalvarConversa($telNorm, ['ultima_auto_assunto' => $chaveResposta, 'ultima_auto_em' => date('Y-m-d H:i:s')]);
    }
    if ($enviou) {
        ouvidoriaRegistrarEnviada($telNorm, $resposta, true, null);
        if ($saudacaoPendente) {
            try { getDB()->prepare("UPDATE ouvidoria_tickets SET saudacao_enviada_em = datetime('now','localtime') WHERE id = ?")->execute([(int)$ticket['id']]); } catch (Throwable $e) {}
        }
    }

    return [
        'ignored' => null, 'telefone' => $phone, 'texto' => $texto, 'tipo' => $tipoRegistro,
        'ia_pausada' => false, 'instancia' => $instancia, 'assunto' => $assunto, 'respondeu' => $enviou,
        'protocolo' => $ticket['protocolo'] ?? null, 'ticket_novo' => $ticketNovo,
    ];
    } finally {
        if ($trava) { flock($trava, LOCK_UN); fclose($trava); }
    }
}
