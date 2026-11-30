<?php
/**
 * Cobrança pelo número da Ouvidoria (20/11/2026, "Ele ja usam esse número para
 * cobrar — colocar no financeiro botão gerar cobrança"). Botão "💬 Cobrar" em
 * Financeiro → Lançamentos: monta a mensagem com as parcelas em aberto do
 * cliente + link do boleto/Pix do Asaas; o financeiro revisa e envia UMA por
 * vez. Nunca dispara sozinho nem em massa (risco de bloqueio do número).
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/usuarios.php';
require_once __DIR__ . '/auditoria.php';
require_once __DIR__ . '/asaas.php';
require_once dirname(__DIR__) . '/chatbot-whatsapp/includes/mensagens_ouvidoria.php';

/** Não manda 2 cobranças pro mesmo número em menos que isso (sem confirmar). */
const COBRANCA_OUV_INTERVALO_HORAS = 20;

/** Telefone/nome de quem paga o lançamento (venda → cliente → cliente Asaas). */
function cobrancaContatoDoLancamento(array $l): array {
    $db = getDB();
    $tel = '';
    $nome = '';
    if (!empty($l['venda_id'])) {
        $st = $db->prepare('SELECT comprador_telefone, comprador_nome FROM vendas WHERE id = ?');
        $st->execute([(int)$l['venda_id']]);
        if ($r = $st->fetch(PDO::FETCH_ASSOC)) { $tel = (string)$r['comprador_telefone']; $nome = (string)$r['comprador_nome']; }
    }
    if ($tel === '' && !empty($l['cliente_id'])) {
        $st = $db->prepare('SELECT telefone, nome FROM clientes WHERE id = ?');
        $st->execute([(int)$l['cliente_id']]);
        if ($r = $st->fetch(PDO::FETCH_ASSOC)) { $tel = (string)$r['telefone']; $nome = $nome ?: (string)$r['nome']; }
    }
    if ($tel === '' && !empty($l['asaas_customer_id'])) {
        $st = $db->prepare('SELECT telefone, nome FROM fin_asaas_clientes WHERE asaas_id = ?');
        $st->execute([(string)$l['asaas_customer_id']]);
        if ($r = $st->fetch(PDO::FETCH_ASSOC)) { $tel = (string)$r['telefone']; $nome = $nome ?: (string)$r['nome']; }
    }
    if ($nome === '') $nome = (string)($l['cliente_nome_manual'] ?? '');
    return ['telefone' => $tel !== '' ? normalizarTelefone($tel) : '', 'nome' => trim($nome)];
}

/** Receitas em aberto do mesmo pagador (mesma venda / cliente Asaas / cliente). */
function cobrancaItensEmAberto(array $l): array {
    if (!empty($l['venda_id'])) { $campo = 'venda_id'; $valor = (int)$l['venda_id']; }
    elseif (!empty($l['asaas_customer_id'])) { $campo = 'asaas_customer_id'; $valor = (string)$l['asaas_customer_id']; }
    elseif (!empty($l['cliente_id'])) { $campo = 'cliente_id'; $valor = (int)$l['cliente_id']; }
    else return [$l];
    $st = getDB()->prepare("
        SELECT * FROM fin_lancamentos
        WHERE {$campo} = ? AND tipo = 'receita' AND origem = 'asaas'
          AND (status = 'atrasado' OR id = ?)
          AND status NOT IN ('pago','cancelado')
        ORDER BY data_vencimento, id
    ");
    $st->execute([$valor, (int)$l['id']]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [$l];
}

/** Atualiza do Asaas (importa novas + status de todas) — botão da tela de Cobranças. */
function cobrancaAtualizarDoAsaas(): array {
    if (!asaasConfigured()) return ['ok' => false, 'erro' => 'Asaas não configurado.'];
    $antes = (int)getDB()->query("SELECT COUNT(*) FROM fin_lancamentos WHERE origem = 'asaas' AND status = 'atrasado'")->fetchColumn();
    $r = asaasImportarCobrancas();
    if (!$r['ok']) return ['ok' => false, 'erro' => $r['erro']];
    setConfig('asaas_sync_ultimo_run', (string)time());
    $depois = (int)getDB()->query("SELECT COUNT(*) FROM fin_lancamentos WHERE origem = 'asaas' AND status = 'atrasado'")->fetchColumn();
    return ['ok' => true, 'novos' => (int)$r['novos'], 'atualizados' => (int)$r['atualizados'], 'antes' => $antes, 'depois' => $depois];
}

/**
 * Confere no Asaas (GET /payments/{id}) o status de cada lançamento e grava
 * aqui; devolve só os que continuam em aberto. Falha de rede numa parcela =
 * mantém como está (nunca some da cobrança por erro do Asaas).
 */
function cobrancaConferirNoAsaas(array $itens): array {
    if (!asaasConfigured()) return ['abertos' => $itens, 'pagos' => 0];
    $db = getDB();
    $abertos = []; $pagos = 0;
    foreach ($itens as $i) {
        if (empty($i['asaas_payment_id'])) { $abertos[] = $i; continue; }
        $r = asaasRequest('GET', '/payments/' . rawurlencode((string)$i['asaas_payment_id']));
        if (!$r['ok']) { $abertos[] = $i; continue; }
        $status = asaasStatusParaFin((string)($r['dados']['status'] ?? ''));
        if ($status !== $i['status']) {
            $pag = (string)($r['dados']['paymentDate'] ?? $r['dados']['clientPaymentDate'] ?? '') ?: null;
            try {
                $db->prepare("UPDATE fin_lancamentos SET status=?, data_pagamento=COALESCE(?, data_pagamento), updated_at=datetime('now','localtime') WHERE id=?")
                   ->execute([$status, $pag, $i['id']]);
            } catch (Throwable $e) {}
            $i['status'] = $status;
        }
        if (in_array($status, ['pago', 'cancelado'], true)) { if ($status === 'pago') $pagos++; continue; }
        $abertos[] = $i;
    }
    return ['abertos' => $abertos, 'pagos' => $pagos];
}

/** Link do boleto/Pix da cobrança no Asaas (null se não tiver). */
function cobrancaLinkAsaas(array $l): ?string {
    if (empty($l['asaas_payment_id']) || !asaasConfigured()) return null;
    $r = asaasRequest('GET', '/payments/' . rawurlencode((string)$l['asaas_payment_id']));
    if (!$r['ok']) return null;
    $url = (string)($r['dados']['invoiceUrl'] ?? $r['dados']['bankSlipUrl'] ?? '');
    return preg_match('#^https://#', $url) ? $url : null;
}

function _cobrancaChaveUltima(string $tel): string {
    return 'cobranca_ouv_enviada_' . md5($tel);
}

/** Dados pro modal: contato, itens, total, mensagem pronta, última cobrança. */
function cobrancaPreparar(int $lancamentoId): array {
    $st = getDB()->prepare('SELECT * FROM fin_lancamentos WHERE id = ?');
    $st->execute([$lancamentoId]);
    $l = $st->fetch(PDO::FETCH_ASSOC);
    if (!$l) return ['ok' => false, 'erro' => 'Lançamento não encontrado.'];
    if ($l['tipo'] !== 'receita' || in_array($l['status'], ['pago', 'cancelado'], true)) {
        return ['ok' => false, 'erro' => 'Só dá pra cobrar receita em aberto.'];
    }
    // 21/11/2026 ("cobrança tem que vir do Asaas") — lançamento local (plano
    // gerado no CRM) pode já estar pago no Asaas; nunca cobra por ele.
    if ($l['origem'] !== 'asaas') {
        return ['ok' => false, 'erro' => 'Só cobramos parcela que está no Asaas — esse lançamento foi criado no sistema e pode já estar pago lá. Confira no Asaas.'];
    }
    $c = cobrancaContatoDoLancamento($l);
    if ($c['telefone'] === '') return ['ok' => false, 'erro' => 'Esse lançamento não tem telefone do cliente (vincule a venda/cliente ou o cliente Asaas).'];

    // 30/11/2026 ("sincronizar com pagamento do Asaas") — confere ao vivo no
    // Asaas cada parcela antes de montar a cobrança; o que já foi pago lá é
    // baixado aqui e sai da mensagem (nunca cobra quem já pagou entre um
    // sync e outro).
    $conf = cobrancaConferirNoAsaas(cobrancaItensEmAberto($l));
    $itens = $conf['abertos'];
    if (!$itens) {
        return ['ok' => false, 'erro' => 'Esse cliente já pagou no Asaas — status atualizado aqui (' . $conf['pagos'] . ' parcela(s) baixada(s)). Nada a cobrar.', 'ja_pago' => true];
    }
    $total = 0.0;
    $linhas = [];
    $hoje = strtotime(date('Y-m-d'));
    foreach ($itens as $i) {
        $total += (float)$i['valor'];
        $venc = $i['data_vencimento'] ? date('d/m/Y', strtotime($i['data_vencimento'])) : 'sem vencimento';
        $dias = $i['data_vencimento'] ? (int)floor(($hoje - strtotime($i['data_vencimento'])) / 86400) : 0;
        $desc = $i['parcela_numero'] !== null
            ? ((int)$i['parcela_numero'] === 0 ? 'Entrada' : 'Parcela ' . (int)$i['parcela_numero'] . ($i['parcela_total'] ? '/' . (int)$i['parcela_total'] : ''))
            : mb_substr((string)$i['descricao'], 0, 50);
        $linhas[] = "• {$desc} — venc. {$venc} — R$ " . number_format((float)$i['valor'], 2, ',', '.') . ($dias > 0 ? " ({$dias} dia(s) em atraso)" : '');
    }
    $link = cobrancaLinkAsaas($itens[0]);
    $primeiro = $c['nome'] !== '' ? explode(' ', ucwords(mb_strtolower($c['nome'])))[0] : '';
    $msg = 'Olá' . ($primeiro !== '' ? ", {$primeiro}" : '') . "! Tudo bem? Aqui é do financeiro da Fastcar Solutions.\n\n"
         . (count($itens) > 1 ? "Constam em aberto no seu contrato:\n" : "Consta em aberto no seu contrato:\n")
         . implode("\n", $linhas)
         . (count($itens) > 1 ? "\n\n*Total: R$ " . number_format($total, 2, ',', '.') . '*' : '')
         . ($link ? "\n\nPra pagar (boleto ou Pix): {$link}" : '')
         . "\n\nSe já pagou, é só mandar o comprovante aqui que a gente confere. Qualquer dúvida, estamos à disposição. 🙏";

    $ultima = getConfig(_cobrancaChaveUltima($c['telefone']));
    return [
        'ok' => true,
        'nome' => $c['nome'],
        'telefone' => $c['telefone'],
        'itens' => count($itens),
        'total' => $total,
        'mensagem' => $msg,
        'tem_link' => (bool)$link,
        'ultima_cobranca' => $ultima ? date('d/m/Y H:i', (int)$ultima) : null,
        'recente' => $ultima && (time() - (int)$ultima) < COBRANCA_OUV_INTERVALO_HORAS * 3600,
        'ouvidoria_ok' => evolutionConfiguredOuvidoria(),
    ];
}

/** Envia a cobrança (texto revisado pelo financeiro) pelo número da Ouvidoria. */
function cobrancaEnviarPelaOuvidoria(int $lancamentoId, string $texto, int $usuarioId, bool $forcar = false): array {
    $p = cobrancaPreparar($lancamentoId);
    if (!$p['ok']) return $p;
    $texto = trim($texto);
    if ($texto === '') return ['ok' => false, 'erro' => 'Mensagem vazia.'];
    if (!$p['ouvidoria_ok']) return ['ok' => false, 'erro' => 'Instância da ouvidoria não configurada (Configurações → Evolution API — Ouvidoria).'];
    if ($p['recente'] && !$forcar) {
        return ['ok' => false, 'erro' => "Esse cliente já recebeu cobrança em {$p['ultima_cobranca']}. Marque \"enviar mesmo assim\" se for de propósito."];
    }
    $u = buscarUsuario($usuarioId);
    return _cobrancaEnviar($p, $lancamentoId, $texto, $usuarioId, trim((string)($u['nome'] ?? '')), false);
}

/** Núcleo do envio (manual ou automático). */
function _cobrancaEnviar(array $p, int $lancamentoId, string $texto, int $usuarioId, string $nomeUsuario, bool $auto): array {
    $tel = $p['telefone'];
    $assinado = ($nomeUsuario !== '' ? "*{$nomeUsuario} — Financeiro Fastcar:*\n" : "*Financeiro Fastcar:*\n") . $texto;

    whatsappCanalRegistro('ouvidoria');
    if (!evolutionEnviarTexto($tel, $assinado, evolutionCredenciaisOuvidoria())) {
        return ['ok' => false, 'erro' => 'Falha ao enviar pela instância da ouvidoria.' . whatsappDetalheUltimoErro()];
    }
    ouvidoriaRegistrarEnviada($tel, $texto, $auto, $usuarioId ?: null);
    setConfig(_cobrancaChaveUltima($tel), (string)time());

    // Liga a conversa da ouvidoria à venda, pra resposta do cliente já mostrar o contrato.
    try {
        $st = getDB()->prepare('SELECT venda_id FROM fin_lancamentos WHERE id = ?');
        $st->execute([$lancamentoId]);
        $vendaId = (int)$st->fetchColumn();
        $conv = ouvidoriaConversa($tel);
        $campos = [];
        if ($vendaId && empty($conv['venda_id']) && empty($conv['oportunidade_id'])) $campos['venda_id'] = $vendaId;
        if ($p['nome'] !== '' && empty($conv['nome'])) $campos['nome'] = $p['nome'];
        if ($campos) ouvidoriaSalvarConversa($tel, $campos);
    } catch (Throwable $e) {}

    try {
        $st = getDB()->prepare('SELECT venda_id FROM fin_lancamentos WHERE id = ?');
        $st->execute([$lancamentoId]);
        getDB()->prepare("INSERT INTO cobranca_eventos (tipo, origem, telefone, nome, lancamento_id, venda_id, valor, itens, usuario_id) VALUES ('envio', ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$auto ? 'automatica' : 'manual', $tel, $p['nome'], $lancamentoId, ((int)$st->fetchColumn()) ?: null, $p['total'], $p['itens'], $usuarioId ?: null]);
    } catch (Throwable $e) {}

    auditoriaRegistrar($auto ? 'cobranca_automatica' : 'cobranca_enviada', $usuarioId ?: null, $nomeUsuario !== '' ? $nomeUsuario : 'Sistema', 'fin_lancamento', $lancamentoId,
        ($auto ? 'Cobrança automática' : 'Cobrança') . " pelo número da ouvidoria: {$p['itens']} lançamento(s), R$ " . number_format($p['total'], 2, ',', '.'));
    return ['ok' => true, 'nome' => $p['nome']];
}

// ─────────────────────────────────────────────────────────────────────────
// 🤖 Cobrança automática (21/11/2026, "montar cron 5 clientes por vez...
// 5 em um horário, mais 5 em outro, uma vez por dia"). Desligada até alguém
// ligar no card de Lançamentos. Seg–sáb, nos horários configurados, manda pra
// no máximo N clientes por horário (pausa de 20–60s entre um e outro). Cada
// cliente só recebe de novo depois de X dias. Pula: quem pediu SAIR, quem já
// está falando com alguém na ouvidoria, quem não tem telefone.
// ─────────────────────────────────────────────────────────────────────────

function cobrancaAutoAtiva(): bool { return getConfig('cobranca_auto_ativa') === '1'; }

/** Horários HH:MM, ordenados. Padrão 10:30 e 15:30. */
function cobrancaAutoHorarios(): array {
    $raw = (string)(getConfig('cobranca_auto_horarios') ?: '10:30,15:30');
    $hs = [];
    foreach (explode(',', $raw) as $h) {
        $h = trim($h);
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $h)) $hs[$h] = true;
    }
    $hs = array_keys($hs);
    sort($hs);
    return $hs ?: ['10:30', '15:30'];
}

function cobrancaAutoLote(): int {
    $n = (int)(getConfig('cobranca_auto_lote') ?: 5);
    return max(1, min(10, $n));
}

function cobrancaAutoIntervaloDias(): int {
    $n = (int)(getConfig('cobranca_auto_intervalo_dias') ?: 3);
    return max(1, min(30, $n));
}

/** Motivo pra pular esse telefone (null = pode cobrar). */
function _cobrancaAutoMotivoPular(string $tel): ?string {
    $db = getDB();
    $ultima = (int)getConfig(_cobrancaChaveUltima($tel));
    if ($ultima && (time() - $ultima) < cobrancaAutoIntervaloDias() * 86400) return 'cobrado há pouco';
    foreach (["SELECT 1 FROM clientes WHERE telefone = ? AND optout_whatsapp = 1", "SELECT 1 FROM vendas WHERE comprador_telefone = ? AND optout_whatsapp = 1"] as $sql) {
        $st = $db->prepare($sql);
        $st->execute([$tel]);
        if ($st->fetchColumn()) return 'pediu SAIR';
    }
    $conv = ouvidoriaConversa($tel);
    if (!empty($conv['ia_pausada'])) return 'conversando com a equipe';
    $st = $db->prepare("SELECT 1 FROM ouvidoria_tickets WHERE telefone = ? AND status = 'em_atendimento' LIMIT 1");
    $st->execute([$tel]);
    if ($st->fetchColumn()) return 'ticket em atendimento';
    return null;
}

/**
 * Próximos da fila: 1 por cliente (o lançamento atrasado mais antigo dele),
 * do mais atrasado pro menos. $limite = quantos devolver.
 */
function cobrancaAutoFila(int $limite): array {
    $st = getDB()->query("
        SELECT * FROM fin_lancamentos
        WHERE tipo = 'receita' AND status = 'atrasado' AND origem = 'asaas'
        ORDER BY data_vencimento, id
    ");
    $vistos = [];
    $fila = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $c = cobrancaContatoDoLancamento($l);
        if ($c['telefone'] === '' || isset($vistos[$c['telefone']])) continue;
        $vistos[$c['telefone']] = true;
        if (_cobrancaAutoMotivoPular($c['telefone']) !== null) continue;
        $fila[] = ['id' => (int)$l['id'], 'telefone' => $c['telefone'], 'nome' => $c['nome'],
                   'vencimento' => $l['data_vencimento'], 'valor' => (float)$l['valor']];
        if (count($fila) >= $limite) break;
    }
    return $fila;
}

/** Horário da vez (último já passado hoje e ainda não rodado), ou null. */
function cobrancaAutoHorarioDaVez(?int $agora = null): ?string {
    $agora = $agora ?? time();
    if ((int)date('w', $agora) === 0) return null; // domingo
    $hhmm = date('H:i', $agora);
    $daVez = null;
    foreach (cobrancaAutoHorarios() as $h) if ($h <= $hhmm) $daVez = $h;
    if ($daVez === null) return null;
    if (getConfig('cobranca_auto_rodou_' . date('Y-m-d', $agora) . '_' . str_replace(':', '', $daVez))) return null;
    return $daVez;
}

/**
 * Roda 1 lote. $pausa = callable(int segundos) pra esperar entre envios
 * (o cron usa sleep; teste pode passar uma função vazia).
 */
function cobrancaAutoRodarLote(string $horario, ?callable $pausa = null, ?callable $log = null): array {
    $log = $log ?? function ($m) {};
    $pausa = $pausa ?? function ($s) { sleep($s); };
    setConfig('cobranca_auto_rodou_' . date('Y-m-d') . '_' . str_replace(':', '', $horario), (string)time());
    if (!evolutionConfiguredOuvidoria()) {
        setConfig('cobranca_auto_ultimo_erro', date('d/m/Y H:i') . ' — instância da ouvidoria não configurada');
        return ['enviados' => 0, 'falhas' => 0, 'erro' => 'ouvidoria não configurada'];
    }
    $fila = cobrancaAutoFila(cobrancaAutoLote());
    $enviados = 0; $falhas = 0; $seguidas = 0;
    foreach ($fila as $i => $f) {
        if ($i > 0) $pausa(random_int(20, 60));
        $p = cobrancaPreparar($f['id']);
        if (!$p['ok']) { $log("#{$f['id']}: {$p['erro']}"); continue; }
        $r = _cobrancaEnviar($p, $f['id'], $p['mensagem'], 0, '', true);
        if ($r['ok']) {
            $enviados++; $seguidas = 0;
            $log("#{$f['id']}: enviado ({$p['itens']} lançamento(s), R$ " . number_format($p['total'], 2, ',', '.') . ')');
        } else {
            $falhas++; $seguidas++;
            $log("#{$f['id']}: FALHOU — {$r['erro']}");
            setConfig('cobranca_auto_ultimo_erro', date('d/m/Y H:i') . ' — ' . $r['erro']);
            if ($seguidas >= 2) { $log('2 falhas seguidas — para este lote.'); break; }
        }
    }
    setConfig('cobranca_auto_ultimo_lote', date('d/m/Y H:i') . "|{$enviados}|{$falhas}");
    return ['enviados' => $enviados, 'falhas' => $falhas, 'fila' => count($fila)];
}

/**
 * Confirma no Asaas o recebimento por fora (Pix na conta, dinheiro) —
 * POST /payments/{id}/receiveInCash. Sem isso a sincronização
 * (cron/asaas_sync.php) volta a cobrança pra "atrasado". Formato nunca
 * confirmado contra a conta real: o erro devolvido pelo Asaas aparece na tela.
 */
function asaasConfirmarRecebimentoEmDinheiro(string $paymentId, string $data, float $valor): array {
    if ($paymentId === '') return ['ok' => false, 'erro' => 'Cobrança sem id do Asaas.'];
    $r = asaasRequest('POST', '/payments/' . rawurlencode($paymentId) . '/receiveInCash',
        ['paymentDate' => $data, 'value' => round($valor, 2), 'notifyCustomer' => false]);
    if (!$r['ok']) return ['ok' => false, 'erro' => $r['erro'] ?: ('HTTP ' . $r['http'])];
    return ['ok' => true];
}

/**
 * 💰 Dar baixa (21/11/2026, "coloca botão dar baixa na cobrança") — marca
 * receitas pendentes/atrasadas como pagas, com data e forma de pagamento.
 * Lançamento vindo do Asaas: confirma lá antes (receiveInCash); se o Asaas
 * recusar, NÃO baixa aqui (a sincronização desfaria). Entrada de venda paga
 * gera a comissão do vendedor, igual ao ✅ de Lançamentos.
 */
function cobrancaDarBaixa(array $ids, string $data, string $forma, int $usuarioId, string $usuarioNome): array {
    $db = getDB();
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return ['ok' => false, 'erro' => 'Marque pelo menos um lançamento.', 'baixados' => 0, 'erros' => []];
    $dt = DateTime::createFromFormat('Y-m-d', $data);
    if (!$dt || $dt->format('Y-m-d') !== $data || $data > date('Y-m-d')) {
        return ['ok' => false, 'erro' => 'Data de pagamento inválida (não pode ser no futuro).', 'baixados' => 0, 'erros' => []];
    }
    $formas = ['pix' => 'Pix', 'boleto' => 'Boleto', 'cartao' => 'Cartão', 'dinheiro' => 'Dinheiro', 'transferencia' => 'Transferência'];
    if (!isset($formas[$forma])) $forma = 'pix';

    $sel = $db->prepare("SELECT * FROM fin_lancamentos WHERE id = ? AND tipo = 'receita' AND status IN ('pendente','atrasado')");
    $upd = $db->prepare("UPDATE fin_lancamentos SET status = 'pago', data_pagamento = ?, forma_pagamento = ?, updated_at = datetime('now','localtime') WHERE id = ? AND status IN ('pendente','atrasado')");
    $baixados = 0; $total = 0.0; $erros = []; $feitos = [];
    foreach ($ids as $id) {
        $sel->execute([$id]);
        $l = $sel->fetch(PDO::FETCH_ASSOC);
        if (!$l) { $erros[] = "#{$id}: já pago, cancelado ou não encontrado"; continue; }
        if ($l['origem'] === 'asaas' && !empty($l['asaas_payment_id'])) {
            $r = asaasConfirmarRecebimentoEmDinheiro((string)$l['asaas_payment_id'], $data, (float)$l['valor']);
            if (!$r['ok']) { $erros[] = "#{$id} ({$l['descricao']}): o Asaas recusou — {$r['erro']}"; continue; }
        }
        $upd->execute([$data, $forma, $id]);
        if (!$upd->rowCount()) { $erros[] = "#{$id}: não foi possível baixar"; continue; }
        $baixados++; $total += (float)$l['valor']; $feitos[] = "#{$id}";
        if ($l['venda_id']) { try { finRegistrarComissaoVendaFechada((int)$l['venda_id']); } catch (Throwable $e) {} }
    }
    if ($baixados) {
        auditoriaRegistrar('cobranca_baixa', $usuarioId, $usuarioNome, 'fin_lancamento', count($ids) === 1 ? $ids[0] : null,
            "{$baixados} lançamento(s) baixado(s) — R$ " . number_format($total, 2, ',', '.') . " em " . date('d/m/Y', strtotime($data))
            . " via {$formas[$forma]}: " . implode(', ', $feitos));
    }
    return ['ok' => $baixados > 0, 'baixados' => $baixados, 'total' => $total, 'erros' => $erros,
            'erro' => $baixados ? '' : ($erros ? implode(' · ', $erros) : 'Nada foi baixado.')];
}
