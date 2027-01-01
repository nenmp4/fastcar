<?php
/**
 * Integração com a API do Asaas (17/09/2026, pedido José/Jean: "vamos
 * integrar api do assas pra puxar tudo de lá") — o Asaas já está em uso de
 * verdade pra cobrar cliente de venda parcelada (entrada + parcelas);
 * "puxar tudo de lá" = importar clientes + cobranças já existentes lá pro
 * financeiro do Fastcar, mantendo sincronizado depois (webhook + polling,
 * mesmo padrão já usado com a ZapSign pro contrato — ver
 * includes/zapsign.php/api/zapsign_webhook.php/cron/zapsign_sync.php).
 *
 * ⚠️ Construído a partir da documentação pública da API v3 (docs.asaas.com),
 * nunca confirmado contra uma conta/credencial real (mesma ressalva de todo
 * endpoint externo do projeto que ainda não foi testado em produção — ver
 * CLAUDE.md, seção "A validar assim que subir em produção"). Testado só
 * contra servidor fake local simulando os formatos documentados. Pontos
 * específicos a confirmar quando a API key chegar: nome exato dos campos
 * de status/parcela no payload de /payments, e se o cabeçalho de
 * autenticação do webhook (`asaas-access-token`) é mesmo esse nome.
 */

require_once __DIR__ . '/google_drive.php'; // só pelo padrão de erro/lastError, não usa Drive aqui

/** Base URL override via define() só em teste (fake server local) — mesmo padrão do resto do projeto. */
function asaasBaseUrl(): string {
    if (defined('ASAAS_BASE_URL')) return ASAAS_BASE_URL;
    return (getConfig('asaas_ambiente') === 'producao')
        ? 'https://api.asaas.com/v3'
        : 'https://api-sandbox.asaas.com/v3';
}

function asaasApiKey(): string {
    return getConfig('asaas_api_key') ?: '';
}

function asaasConfigured(): bool {
    return asaasApiKey() !== '';
}

/**
 * Faz uma chamada HTTP crua pra API do Asaas. Retorna sempre um array
 * ['ok'=>bool,'http'=>int,'dados'=>array,'erro'=>string] — nunca lança,
 * quem chama decide o que fazer com a falha (mesmo contrato de erro do
 * resto do projeto, ex: GoogleDrive::lastError).
 */
function asaasRequest(string $method, string $path, ?array $body = null, int $timeout = 20): array {
    if (!asaasConfigured()) {
        return ['ok' => false, 'http' => 0, 'dados' => [], 'erro' => 'Chave da API Asaas não configurada.'];
    }

    $ch = curl_init(asaasBaseUrl() . $path);
    $headers = [
        'Content-Type: application/json',
        'access_token: ' . asaasApiKey(),
        'User-Agent: FastcarCRM/1.0',
    ];
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => $timeout,
    ];
    if ($body !== null) $opts[CURLOPT_POSTFIELDS] = json_encode($body);
    curl_setopt_array($ch, $opts);

    $resposta = curl_exec($ch);
    $erroCurl = curl_error($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resposta === false) {
        return ['ok' => false, 'http' => 0, 'dados' => [], 'erro' => $erroCurl ?: 'Falha de conexão com o Asaas.'];
    }

    $dados = json_decode($resposta, true);
    if (!is_array($dados)) $dados = [];

    if ($http < 200 || $http >= 300) {
        $msgErro = $dados['errors'][0]['description'] ?? ($dados['message'] ?? "HTTP {$http}");
        return ['ok' => false, 'http' => $http, 'dados' => $dados, 'erro' => $msgErro];
    }

    return ['ok' => true, 'http' => $http, 'dados' => $dados, 'erro' => ''];
}

/**
 * Testa a conexão (leitura simples, não gasta nada) — botão "Testar
 * conexão" em Configurações, mesmo padrão dos outros provedores.
 */
function asaasTestarConexao(): array {
    $r = asaasRequest('GET', '/customers?limit=1');
    if (!$r['ok']) return ['ok' => false, 'erro' => $r['erro']];
    $total = $r['dados']['totalCount'] ?? '?';
    return ['ok' => true, 'msg' => "Conexão ok — {$total} cliente(s) cadastrado(s) no Asaas."];
}

/**
 * Cancela (deleta) uma cobrança ainda pendente no Asaas — usado quando uma
 * venda é devolvida e uma parcela futura que já tinha virado cobrança real
 * precisa parar de cobrar o comprador que devolveu o veículo (19/09/2026,
 * "cliente devolver veiculo... aquelas cobrança é cancelada", confirmado
 * via pergunta direta: "cancelar tudo automaticamente, inclusive no
 * Asaas"). `DELETE /payments/{id}` — a API só permite deletar cobrança
 * ainda não recebida; cobrança já paga (RECEIVED/CONFIRMED) o Asaas
 * rejeita, o que é o comportamento certo aqui (nunca mexemos em pago,
 * mesma decisão confirmada pro lado local). Nunca confirmado contra a API
 * real ainda — mesma ressalva de todo endpoint Asaas além do já validado
 * em produção (ver CLAUDE.md → "a validar em produção").
 */
function asaasCancelarCobranca(string $paymentId): array {
    if (!$paymentId) return ['ok' => false, 'erro' => 'Sem asaas_payment_id.'];
    $r = asaasRequest('DELETE', '/payments/' . rawurlencode($paymentId));
    if (!$r['ok']) return ['ok' => false, 'erro' => $r['erro']];
    return ['ok' => true];
}

/** Mapeia o status de cobrança do Asaas pro conjunto de status do Fastcar (pendente/pago/atrasado/cancelado). */
function asaasStatusParaFin(string $statusAsaas): string {
    return match ($statusAsaas) {
        'RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH' => 'pago',
        'OVERDUE' => 'atrasado',
        'REFUNDED', 'REFUND_REQUESTED', 'CHARGEBACK_REQUESTED', 'CHARGEBACK_DISPUTE', 'AWAITING_CHARGEBACK_REVERSAL' => 'cancelado',
        default => 'pendente', // PENDING, AWAITING_RISK_ANALYSIS, DUNNING_REQUESTED etc — ainda em aberto
    };
}

/**
 * Importa (INSERT OR UPDATE, cache) todos os clientes já cadastrados no
 * Asaas pra fin_asaas_clientes — nunca cria/edita cliente_id/venda_id
 * (vínculo com o CRM é sempre manual, ver nota no schema). Pagina em lotes
 * de 100 até acabar. Retorna contagem — nunca lança.
 */
function asaasImportarClientes(): array {
    if (!asaasConfigured()) return ['ok' => false, 'erro' => 'Chave da API Asaas não configurada.'];

    $db = getDB();
    $upsert = $db->prepare("
        INSERT INTO fin_asaas_clientes (asaas_id, nome, cpf_cnpj, email, telefone, updated_at)
        VALUES (?,?,?,?,?, datetime('now','localtime'))
        ON CONFLICT(asaas_id) DO UPDATE SET nome=excluded.nome, cpf_cnpj=excluded.cpf_cnpj, email=excluded.email, telefone=excluded.telefone, updated_at=excluded.updated_at
    ");

    $offset = 0;
    $total = 0;
    do {
        $r = asaasRequest('GET', "/customers?limit=100&offset={$offset}");
        if (!$r['ok']) return ['ok' => false, 'erro' => $r['erro'], 'importados' => $total];
        $lista = $r['dados']['data'] ?? [];
        foreach ($lista as $c) {
            $upsert->execute([
                (string)($c['id'] ?? ''),
                (string)($c['name'] ?? ''),
                (string)($c['cpfCnpj'] ?? ''),
                (string)($c['email'] ?? ''),
                (string)($c['mobilePhone'] ?? $c['phone'] ?? ''),
            ]);
            $total++;
        }
        $hasMore = !empty($r['dados']['hasMore']);
        $offset += 100;
    } while ($hasMore);

    return ['ok' => true, 'importados' => $total];
}

/**
 * Importa (dedup por asaas_payment_id) as cobranças do Asaas pra
 * fin_lancamentos — sempre tipo='receita' (dinheiro entrando, cobrança de
 * cliente), origem='asaas'. cliente_nome_manual sai preenchido com o nome
 * cacheado em fin_asaas_clientes (se já foi importado antes — senão fica
 * vazio, próxima importação de clientes preenche pra trás); cliente_id/
 * venda_id nunca são setados automaticamente aqui (vínculo é manual, ver
 * admin/financeiro-asaas.php).
 */
function asaasImportarCobrancas(): array {
    if (!asaasConfigured()) return ['ok' => false, 'erro' => 'Chave da API Asaas não configurada.'];

    $db = getDB();
    $buscarNomeCliente = $db->prepare("SELECT nome, cliente_id, venda_id FROM fin_asaas_clientes WHERE asaas_id = ?");

    // 18/09/2026, "isso que puxamos do assas são receitas de parcela dos
    // veiculos temos organizar" — cobrança nova importada já entra com a
    // categoria padrão configurada (Configurações → Asaas, config
    // `asaas_categoria_padrao_id`), fill-if-empty por natureza (só afeta o
    // INSERT de linha nova — o UPDATE abaixo nunca mexe em categoria_id,
    // então uma categoria trocada à mão depois nunca é sobrescrita).
    $categoriaPadraoId = (int)(getConfig('asaas_categoria_padrao_id') ?: 0) ?: null;

    $insert = $db->prepare("
        INSERT INTO fin_lancamentos
            (tipo, descricao, valor, data_vencimento, data_pagamento, status, forma_pagamento, cliente_nome_manual, cliente_id, venda_id, origem, asaas_payment_id, asaas_customer_id, parcela_numero, parcela_total, categoria_id)
        VALUES ('receita', ?, ?, ?, ?, ?, ?, ?, ?, ?, 'asaas', ?, ?, ?, ?, ?)
    ");
    $update = $db->prepare("
        UPDATE fin_lancamentos SET
            descricao=?, valor=?, data_vencimento=?, data_pagamento=?, status=?, forma_pagamento=?,
            parcela_numero=?, parcela_total=?, updated_at=datetime('now','localtime')
        WHERE asaas_payment_id=?
    ");
    $existe = $db->prepare("SELECT id FROM fin_lancamentos WHERE asaas_payment_id = ?");

    $offset = 0;
    $novos = 0;
    $atualizados = 0;
    do {
        $r = asaasRequest('GET', "/payments?limit=100&offset={$offset}");
        if (!$r['ok']) return ['ok' => false, 'erro' => $r['erro'], 'novos' => $novos, 'atualizados' => $atualizados];
        $lista = $r['dados']['data'] ?? [];

        // 28/09/2026, achado real de produção (Gateway timeout + PHP Fatal
        // error "database is locked" recorrente, sempre batendo com o
        // horário do cron/asaas_sync.php, a cada 30min): até então cada
        // página de até 100 cobranças fazia até 100 escritas INDIVIDUAIS
        // (cada INSERT/UPDATE auto-commitando sozinho = 1 disputa pelo lock
        // de escrita do SQLite por linha), concorrendo direto com
        // webhook/admin gravando ao mesmo tempo numa VPS pequena — e sem
        // try/catch, uma trava virava PHP Fatal Error cru matando o cron no
        // meio do lote. Agrupar a página inteira numa ÚNICA transação
        // reduz de ~100 disputas de lock pra 1 por página (muito mais
        // rápido e muito menos chance de bater em contenção real), e o
        // try/catch garante que, se AINDA ASSIM travar, o cron desiste
        // dessa página com rollback (nunca fica escrita pela metade) e
        // devolve erro gracioso — nunca mais crash cru; próxima rodada do
        // cron (idempotente, dedup por asaas_payment_id) reprocessa do
        // zero sem duplicar nada.
        try {
            $db->beginTransaction();
            foreach ($lista as $p) {
                $asaasId = (string)($p['id'] ?? '');
                if (!$asaasId) continue;
                $valor = (float)($p['value'] ?? 0);
                $vencimento = (string)($p['dueDate'] ?? '') ?: null;
                $pagamento = (string)($p['paymentDate'] ?? $p['clientPaymentDate'] ?? '') ?: null;
                $status = asaasStatusParaFin((string)($p['status'] ?? ''));
                $descricao = (string)($p['description'] ?? '') ?: "Cobrança Asaas #{$asaasId}";
                $forma = (string)($p['billingType'] ?? '');
                $parcelaNum = isset($p['installmentNumber']) ? (int)$p['installmentNumber'] : null;
                $parcelaTotal = isset($p['installmentCount']) ? (int)$p['installmentCount'] : null;

                $custId = (string)($p['customer'] ?? '');
                $buscarNomeCliente->execute([$custId]);
                $cliCache = $buscarNomeCliente->fetch(PDO::FETCH_ASSOC) ?: [];
                $nomeManual = (string)($cliCache['nome'] ?? '');
                $clienteId = $cliCache['cliente_id'] ?? null;
                $vendaId = $cliCache['venda_id'] ?? null;

                $existe->execute([$asaasId]);
                if ($existe->fetch()) {
                    $update->execute([$descricao, $valor, $vencimento, $pagamento, $status, $forma, $parcelaNum, $parcelaTotal, $asaasId]);
                    $atualizados++;
                } else {
                    $insert->execute([$descricao, $valor, $vencimento, $pagamento, $status, $forma, $nomeManual, $clienteId, $vendaId, $asaasId, $custId ?: null, $parcelaNum, $parcelaTotal, $categoriaPadraoId]);
                    $novos++;
                }
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            return ['ok' => false, 'erro' => 'Contenção no banco ao gravar: ' . $e->getMessage(), 'novos' => $novos, 'atualizados' => $atualizados];
        }

        $hasMore = !empty($r['dados']['hasMore']);
        $offset += 100;
    } while ($hasMore);

    return ['ok' => true, 'novos' => $novos, 'atualizados' => $atualizados];
}

/**
 * Sincroniza (só releitura de status, nunca cria) as cobranças já
 * importadas que ainda não estão num status final — usado pelo cron de
 * polling (fallback caso o webhook não chegue, mesmo espírito do
 * cron/zapsign_sync.php). Reconsulta cada payment individualmente pelo id
 * (mais barato que reimportar tudo de novo quando só um punhado ainda está
 * em aberto).
 */
function asaasSincronizarPendentes(int $limite = 50, ?int $vendaId = null): array {
    if (!asaasConfigured()) return ['ok' => false, 'erro' => 'Chave da API Asaas não configurada.'];

    $db = getDB();
    // 29/11/2026, "sincronizar as parcelas" — $vendaId: só as parcelas dessa
    // venda (botão "🔄 Sincronizar parcelas" em admin/venda.php), na hora.
    $stP = $db->prepare("
        SELECT id, asaas_payment_id FROM fin_lancamentos
        WHERE origem='asaas' AND status IN ('pendente','atrasado') AND asaas_payment_id IS NOT NULL
          AND (? IS NULL OR venda_id = ?)
        LIMIT " . (int)$limite);
    $stP->execute([$vendaId, $vendaId]);
    $pendentes = $stP->fetchAll(PDO::FETCH_ASSOC);

    $atualizados = 0;
    foreach ($pendentes as $l) {
        $r = asaasRequest('GET', '/payments/' . rawurlencode((string)$l['asaas_payment_id']));
        if (!$r['ok']) continue;
        $p = $r['dados'];
        $status = asaasStatusParaFin((string)($p['status'] ?? ''));
        $pagamento = (string)($p['paymentDate'] ?? $p['clientPaymentDate'] ?? '') ?: null;
        // 28/09/2026 — mesmo achado do bullet de asaasImportarCobrancas():
        // try/catch por registro (nunca uma transação envolvendo a chamada
        // de rede acima, que só prenderia o lock de escrita por mais tempo
        // ainda enquanto espera o round-trip da API) — uma trava pontual
        // num registro nunca mais derruba o loop inteiro de até 100
        // pendências com um Fatal Error cru; só pula esse registro (a
        // próxima rodada do cron, 30min depois, tenta de novo) e segue pros
        // outros.
        try {
            $db->prepare("UPDATE fin_lancamentos SET status=?, data_pagamento=?, updated_at=datetime('now','localtime') WHERE id=?")
               ->execute([$status, $pagamento, $l['id']]);
            $atualizados++;
        } catch (Throwable $e) {
            continue;
        }
    }
    return ['ok' => true, 'atualizados' => $atualizados];
}

/**
 * Atualiza um lançamento a partir de um payload de webhook do Asaas
 * (evento payment.* — {event, payment: {id, status, ...}}). Só mexe em
 * lançamentos que JÁ existem com esse asaas_payment_id (importados antes)
 * — um webhook de uma cobrança nunca vista antes é ignorado silenciosamente
 * aqui (próxima importação manual/cron traz ela pra dentro).
 */
function asaasProcessarWebhook(array $payload): array {
    $p = $payload['payment'] ?? null;
    if (!is_array($p) || empty($p['id'])) {
        return ['ok' => false, 'erro' => 'Payload sem payment.id'];
    }
    $db = getDB();
    $stmt = $db->prepare("SELECT id FROM fin_lancamentos WHERE asaas_payment_id = ?");
    $stmt->execute([(string)$p['id']]);
    if (!$stmt->fetch()) {
        return ['ok' => true, 'ignorado' => 'cobrança não importada ainda'];
    }
    $status = asaasStatusParaFin((string)($p['status'] ?? ''));
    $pagamento = (string)($p['paymentDate'] ?? $p['clientPaymentDate'] ?? '') ?: null;
    $db->prepare("UPDATE fin_lancamentos SET status=?, data_pagamento=?, updated_at=datetime('now','localtime') WHERE asaas_payment_id=?")
       ->execute([$status, $pagamento, (string)$p['id']]);
    return ['ok' => true, 'atualizado' => true];
}

/**
 * Cria (ou reaproveita, se já tem cache com esse CPF/CNPJ) o cliente no
 * Asaas — usado antes de gerar uma cobrança parcelada de verdade.
 */
function asaasCriarClienteSeNecessario(string $nome, string $cpfCnpj, string $telefone, string $email): ?string {
    $db = getDB();
    // 29/11/2026, "clientes que já gerou no Asaas não duplicar" — compara só
    // os dígitos (CPF com ou sem ponto/traço é o mesmo cliente) e, antes de
    // criar, pergunta ao próprio Asaas se o CPF já existe lá (cliente criado
    // direto no painel e ainda não importado). Só cria se não achar nada.
    $digitos = preg_replace('/\D/', '', $cpfCnpj);
    if ($digitos !== '') {
        $stmt = $db->prepare("SELECT asaas_id FROM fin_asaas_clientes
            WHERE REPLACE(REPLACE(REPLACE(REPLACE(cpf_cnpj, '.', ''), '-', ''), '/', ''), ' ', '') = ? ORDER BY id LIMIT 1");
        $stmt->execute([$digitos]);
        $existente = $stmt->fetchColumn();
        if ($existente) return (string)$existente;

        $busca = asaasRequest('GET', '/customers?cpfCnpj=' . rawurlencode($digitos));
        foreach (($busca['ok'] ? ($busca['dados']['data'] ?? []) : []) as $c) {
            if (!empty($c['deleted']) || empty($c['id'])) continue;
            $db->prepare("
                INSERT INTO fin_asaas_clientes (asaas_id, nome, cpf_cnpj, email, telefone)
                VALUES (?,?,?,?,?)
                ON CONFLICT(asaas_id) DO NOTHING
            ")->execute([(string)$c['id'], (string)($c['name'] ?? $nome), $digitos, (string)($c['email'] ?? $email), (string)($c['mobilePhone'] ?? $telefone)]);
            return (string)$c['id'];
        }
    }

    $body = array_filter([
        'name' => $nome,
        'cpfCnpj' => $digitos ?: null,
        'mobilePhone' => $telefone ?: null,
        'email' => $email ?: null,
    ]);
    $r = asaasRequest('POST', '/customers', $body);
    if (!$r['ok'] || empty($r['dados']['id'])) return null;

    $asaasId = (string)$r['dados']['id'];
    $db->prepare("
        INSERT INTO fin_asaas_clientes (asaas_id, nome, cpf_cnpj, email, telefone)
        VALUES (?,?,?,?,?)
        ON CONFLICT(asaas_id) DO UPDATE SET nome=excluded.nome
    ")->execute([$asaasId, $nome, $digitos, $email, $telefone]);

    return $asaasId;
}

/**
 * 29/11/2026, "clientes que já gerou no Asaas não duplicar" — cobranças que
 * esse cliente JÁ tem no Asaas e que não são de outra venda do sistema
 * (Ingrid gerou direto no painel, ou o vínculo automático ainda não rodou).
 * Cobrança já ligada a QUALQUER venda do sistema (esta inclusive) não conta —
 * a desta venda é barrada antes, com mensagem própria.
 * Antes de criar o parcelamento, se houver alguma, a tela para e pede
 * conferência. Pergunta ao Asaas; se a consulta falhar, usa o que já foi
 * importado. Ignora cobrança apagada, estornada ou de outra venda.
 */
/**
 * 30/11/2026 — ids de cliente Asaas de uma venda: pelos lançamentos da venda,
 * pelo vínculo em fin_asaas_clientes ou pelo CPF do comprador (busca no
 * Asaas só se nada achar aqui). Nunca cria cliente. Devolve [id => true].
 */
function _asaasClientesDaVenda(int $vendaId): array {
    $db = getDB();
    $ids = [];
    $st = $db->prepare("SELECT DISTINCT asaas_customer_id FROM fin_lancamentos WHERE venda_id = ? AND asaas_customer_id != '' AND asaas_customer_id IS NOT NULL");
    $st->execute([$vendaId]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $c) $ids[(string)$c] = true;
    $st = $db->prepare("SELECT asaas_id FROM fin_asaas_clientes WHERE venda_id = ?");
    $st->execute([$vendaId]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $c) $ids[(string)$c] = true;
    $st = $db->prepare("SELECT comprador_cpf FROM vendas WHERE id = ?");
    $st->execute([$vendaId]);
    $cpf = preg_replace('/\D/', '', (string)$st->fetchColumn());
    if ($cpf !== '') {
        $st = $db->prepare("SELECT asaas_id FROM fin_asaas_clientes
            WHERE REPLACE(REPLACE(REPLACE(REPLACE(cpf_cnpj, '.', ''), '-', ''), '/', ''), ' ', '') = ?");
        $st->execute([$cpf]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $c) $ids[(string)$c] = true;
        if (!$ids) {
            $busca = asaasRequest('GET', '/customers?cpfCnpj=' . rawurlencode($cpf));
            foreach (($busca['ok'] ? ($busca['dados']['data'] ?? []) : []) as $c) {
                if (empty($c['deleted']) && !empty($c['id'])) $ids[(string)$c['id']] = true;
            }
        }
    }
    return $ids;
}

/**
 * 30/11/2026, "como podemos verificar se gerou" — consulta AO VIVO no Asaas
 * (só leitura) as cobranças do comprador desta venda. Acha o cliente Asaas
 * pelos lançamentos da venda, pelo vínculo em fin_asaas_clientes ou pelo CPF
 * do comprador — nunca cria cliente. Devolve ['ok','erro','clientes'=>n,
 * 'cobrancas'=>[...]], cada cobrança com id/valor/vencimento/status/
 * parcelamento/link e se já está ligada a esta venda no sistema.
 */
function asaasConferirCobrancasVenda(int $vendaId): array {
    $db = getDB();
    if (!asaasConfigured()) return ['ok' => false, 'erro' => 'Chave da API Asaas não configurada em Configurações.', 'clientes' => 0, 'cobrancas' => []];
    $ids = _asaasClientesDaVenda($vendaId);
    if (!$ids) return ['ok' => true, 'erro' => '', 'clientes' => 0, 'cobrancas' => []];

    $nesta = $db->prepare("SELECT 1 FROM fin_lancamentos WHERE asaas_payment_id = ? AND venda_id = ? LIMIT 1");
    $cobrancas = [];
    foreach (array_keys($ids) as $cid) {
        for ($offset = 0; $offset < 500; $offset += 100) {
            $r = asaasRequest('GET', '/payments?customer=' . rawurlencode($cid) . '&limit=100&offset=' . $offset);
            if (!$r['ok']) return ['ok' => false, 'erro' => 'O Asaas não respondeu: ' . ($r['erro'] ?? 'erro desconhecido'), 'clientes' => count($ids), 'cobrancas' => $cobrancas];
            foreach ($r['dados']['data'] ?? [] as $p) {
                if (!empty($p['deleted'])) continue;
                $pid = (string)($p['id'] ?? '');
                $nesta->execute([$pid, $vendaId]);
                $cobrancas[] = [
                    'id' => $pid,
                    'valor' => (float)($p['value'] ?? 0),
                    'vencimento' => (string)($p['dueDate'] ?? ''),
                    'status' => (string)($p['status'] ?? ''),
                    'parcelamento' => !empty($p['installment']),
                    'grupo' => (string)($p['installment'] ?? ''),
                    'cliente' => (string)($p['customer'] ?? $cid),
                    'parcela' => (int)($p['installmentNumber'] ?? 0),
                    'link' => (string)($p['invoiceUrl'] ?? ''),
                    'descricao' => (string)($p['description'] ?? ''),
                    'nesta_venda' => (bool)$nesta->fetchColumn(),
                ];
            }
            if (empty($r['dados']['hasMore'])) break;
        }
    }
    usort($cobrancas, fn($a, $b) => strcmp($a['vencimento'], $b['vencimento']));
    return ['ok' => true, 'erro' => '', 'clientes' => count($ids), 'cobrancas' => $cobrancas];
}

function asaasCobrancasExistentesDoCliente(string $asaasCustomerId, int $vendaId): array {
    $db = getDB();
    $deOutraVenda = $db->prepare("SELECT 1 FROM fin_lancamentos WHERE asaas_payment_id = ? AND venda_id IS NOT NULL LIMIT 1");
    $ativos = ['PENDING', 'OVERDUE', 'RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH', 'AWAITING_RISK_ANALYSIS'];
    $achadas = [];
    // 30/11/2026: paginado (100 por página, até 500) — antes só lia a 1ª página.
    $leuAlgo = false;
    for ($offset = 0; $offset < 500; $offset += 100) {
        $r = asaasRequest('GET', '/payments?customer=' . rawurlencode($asaasCustomerId) . '&limit=100&offset=' . $offset);
        if (!$r['ok']) break;
        $leuAlgo = true;
        foreach ($r['dados']['data'] ?? [] as $p) {
            if (!empty($p['deleted']) || !in_array((string)($p['status'] ?? ''), $ativos, true)) continue;
            $deOutraVenda->execute([(string)($p['id'] ?? '')]);
            if ($deOutraVenda->fetchColumn()) continue;
            $achadas[] = ['id' => (string)($p['id'] ?? ''), 'valor' => (float)($p['value'] ?? 0), 'vencimento' => (string)($p['dueDate'] ?? '')];
        }
        if (empty($r['dados']['hasMore'])) break;
    }
    if ($leuAlgo) return $achadas;
    $st = $db->prepare("SELECT asaas_payment_id AS id, valor, data_vencimento AS vencimento FROM fin_lancamentos
        WHERE asaas_customer_id = ? AND origem = 'asaas' AND status != 'cancelado' AND venda_id IS NULL");
    $st->execute([$asaasCustomerId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Cria a cobrança parcelada de verdade no Asaas (entrada NÃO entra aqui —
 * Asaas parcela o SALDO; a entrada, se houver, é cobrada à parte ou
 * recebida por fora, e registrada como lançamento local 'manual'/
 * 'parcelamento_venda' — decisão de escopo pra não misturar os dois
 * conceitos). Cria 1 cobrança com installmentCount>1; o Asaas retorna a
 * 1ª parcela com um id de grupo em `installment` — busca as demais em
 * seguida. Cada parcela retornada vira 1 linha fin_lancamentos
 * (origem='asaas'), vinculada à venda.
 *
 * 06/10/2026, "aparecer botão de gerar parcelamentos no assas depois que
 * contrato tiver assinado" — o caminho real agora (admin/venda.php, botão
 * "💳 Gerar cobrança real no Asaas") chama esta função DEPOIS que o plano
 * LOCAL (entrada + parcelas, `finGerarPlanoParcelamentoVenda()`) já existe
 * há um tempo — a entrada (parcela_numero=0) continua ativa de propósito
 * (nunca passa por Asaas, mesmo docblock acima), só as parcelas pendentes
 * são canceladas antes de chamar esta função
 * (`finCancelarParcelasPendentesVenda()`). Por isso o guard aqui olha só
 * PARCELA ativa (`parcela_numero > 0`), nunca a entrada — checar "qualquer
 * lançamento ativo" bloquearia sempre nesse fluxo, já que a entrada é
 * sempre ativa. Pro outro caller (`finGerarReceitaVendaAssinatura()`),
 * que só chama isto quando NENHUM lançamento existe ainda pra venda
 * — guard próprio dela, antes desta função — o comportamento não muda:
 * zero lançamentos de qualquer tipo, logo zero parcela ativa também.
 */
/**
 * 30/11/2026 — todas as parcelas de um parcelamento do Asaas. A listagem do
 * Asaas devolve 10 por página por padrão: com 50 parcelas, só as 10 primeiras
 * entravam no sistema. Pagina de 100 em 100.
 */
function asaasListarParcelasDoGrupo(string $installmentId): array {
    $todas = [];
    for ($offset = 0; $offset < 1000; $offset += 100) {
        $r = asaasRequest('GET', '/payments?installment=' . rawurlencode($installmentId) . '&limit=100&offset=' . $offset, null, 60);
        if (!$r['ok']) break;
        $pag = $r['dados']['data'] ?? [];
        foreach ($pag as $p) $todas[] = $p;
        if (empty($r['dados']['hasMore']) || !$pag) break;
    }
    return $todas;
}

/**
 * 30/11/2026, venda #127 ("sistema tem sumir") — venda com parcelas já no
 * Asaas E as mesmas parcelas ainda pendentes "só no sistema" (pedido cortado
 * reativou as locais) → cancela as locais PENDENTES (nunca pago/atrasado,
 * nunca entrada) com histórico. Só age quando o Asaas tem pelo menos tantas
 * parcelas ativas quanto as locais pendentes. Devolve quantas cancelou.
 */
function asaasTirarParcelasLocaisDuplicadas(int $vendaId): int {
    try {
        require_once __DIR__ . '/financeiro.php';
        $db = getDB();
        $st = $db->prepare("SELECT
            SUM(CASE WHEN origem = 'asaas' AND status != 'cancelado' THEN 1 ELSE 0 END),
            SUM(CASE WHEN COALESCE(origem,'') != 'asaas' AND status = 'pendente' THEN 1 ELSE 0 END)
            FROM fin_lancamentos WHERE venda_id = ? AND parcela_numero > 0");
        $st->execute([$vendaId]);
        [$noAsaas, $locais] = array_map('intval', $st->fetch(PDO::FETCH_NUM));
        if ($noAsaas === 0 || $locais === 0 || $noAsaas < $locais) return 0;
        $r = finCancelarParcelasPendentesVenda($vendaId);
        $n = (int)($r['canceladas'] ?? 0);
        if ($n) {
            $db->prepare("INSERT INTO venda_historico (venda_id, etapa_anterior, etapa_nova, responsavel_id, observacao) VALUES (?, 'vendido', 'vendido', NULL, ?)")
               ->execute([$vendaId, "{$n} parcela(s) que estavam só no sistema foram canceladas — as mesmas já estão no Asaas (não conta 2x)."]);
        }
        return $n;
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * 30/11/2026 — acha no Asaas o parcelamento criado pra esta venda (cobrança
 * com installment e "Venda #N" na descrição, de um cliente da venda).
 * Devolve [grupo, cliente] ou ['', ''].
 */
function _asaasAcharParcelamentoDaVenda(int $vendaId): array {
    $padrao = '/Venda #' . $vendaId . '(?!\d)/';
    foreach (array_keys(_asaasClientesDaVenda($vendaId)) as $cid) {
        for ($offset = 0; $offset < 500; $offset += 100) {
            $r = asaasRequest('GET', '/payments?customer=' . rawurlencode((string)$cid) . '&limit=100&offset=' . $offset);
            if (!$r['ok']) break;
            foreach ($r['dados']['data'] ?? [] as $p) {
                if (!empty($p['deleted']) || empty($p['installment'])) continue;
                if (!preg_match($padrao, (string)($p['description'] ?? ''))) continue;
                return [(string)$p['installment'], (string)$cid];
            }
            if (empty($r['dados']['hasMore'])) break;
        }
    }
    return ['', ''];
}

/**
 * 30/11/2026 — completa no sistema as parcelas do Asaas que ficaram de fora
 * (bug das 10 por página). Acha o grupo pela 1ª parcela já gravada e insere
 * só as que ainda não existem (dedup por asaas_payment_id). Devolve quantas.
 */
function asaasCompletarParcelasVenda(int $vendaId): int {
    if (!asaasConfigured()) return 0;
    $db = getDB();
    $st = $db->prepare("SELECT asaas_payment_id, asaas_customer_id, parcela_total FROM fin_lancamentos
        WHERE venda_id = ? AND origem = 'asaas' AND parcela_numero > 0 AND status != 'cancelado' AND asaas_payment_id != ''
        ORDER BY parcela_numero LIMIT 1");
    $st->execute([$vendaId]);
    $um = $st->fetch(PDO::FETCH_ASSOC);
    if ($um) {
        $r = asaasRequest('GET', '/payments/' . rawurlencode((string)$um['asaas_payment_id']));
        $grupo = $r['ok'] ? (string)($r['dados']['installment'] ?? '') : '';
    } else {
        // 30/11/2026, venda #127: o parcelamento foi criado no Asaas mas o
        // pedido caiu antes de gravar aqui (parcelas locais já canceladas,
        // as do Asaas "não ligadas"). Procura no Asaas, entre as cobranças do
        // comprador, um parcelamento com "Venda #N" na descrição.
        [$grupo, $cliente] = _asaasAcharParcelamentoDaVenda($vendaId);
        if ($grupo === '') return 0;
        $um = ['asaas_customer_id' => $cliente, 'parcela_total' => 0];
    }
    if ($grupo === '') return 0;
    $lista = asaasListarParcelasDoGrupo($grupo);
    if (!$lista) return 0;
    $existe = $db->prepare("SELECT id, venda_id FROM fin_lancamentos WHERE asaas_payment_id = ?");
    $ligar = $db->prepare("UPDATE fin_lancamentos SET venda_id = ?, parcela_numero = ?, parcela_total = ? WHERE id = ? AND venda_id IS NULL");
    $ins = $db->prepare("INSERT INTO fin_lancamentos
        (tipo, descricao, valor, data_vencimento, status, venda_id, parcela_numero, parcela_total, origem, asaas_payment_id, asaas_customer_id)
        VALUES ('receita', ?, ?, ?, ?, ?, ?, ?, 'asaas', ?, ?)");
    $total = (int)($um['parcela_total'] ?: count($lista));
    $novas = 0;
    foreach ($lista as $idx => $p) {
        $pid = (string)($p['id'] ?? '');
        if ($pid === '') continue;
        $existe->execute([$pid]);
        $ja = $existe->fetch(PDO::FETCH_ASSOC);
        if ($ja) {
            // Importada pelo cron sem a venda: só liga (nunca duplica).
            if ($ja['venda_id'] === null) {
                $ligar->execute([$vendaId, (int)($p['installmentNumber'] ?? ($idx + 1)), $total, (int)$ja['id']]);
                $novas += $ligar->rowCount();
            }
            continue;
        }
        $ins->execute([
            (string)($p['description'] ?? ''), (float)($p['value'] ?? 0), (string)($p['dueDate'] ?? ''),
            asaasStatusParaFin((string)($p['status'] ?? 'PENDING')), $vendaId,
            (int)($p['installmentNumber'] ?? ($idx + 1)), $total, $pid, (string)$um['asaas_customer_id'],
        ]);
        $novas++;
    }
    return $novas;
}

/**
 * 03/12/2026, "precisa sincronizar, verificar status pendente ou pago dessa
 * lista de parcelas" (card "💳 Venda assinada sem cobrança no Asaas") —
 * confere cada venda no Asaas e devolve o que achou:
 *   1. parcelamento criado pelo sistema ("Venda #N") → traz pra venda;
 *   2. senão, se o comprador (CPF) tem EXATAMENTE 1 parcelamento no Asaas que
 *      não é de outra venda (gerado direto no painel) → liga a esta venda.
 *      2+ parcelamentos soltos nunca ligam sozinho (regra #3) — só avisa;
 *   3. status pago/pendente das parcelas do Asaas atualizado na hora;
 *   4. parcelas que estavam só no sistema e agora existem no Asaas são
 *      canceladas (asaasTirarParcelasLocaisDuplicadas, nunca entrada/pago).
 * Nunca cria cobrança. Devolve ['venda_id' => ['situacao','msg']].
 */
function asaasSincronizarVendasSemCobranca(array $vendaIds): array {
    $out = [];
    if (!asaasConfigured()) return $out;
    $db = getDB();
    $temAsaas = $db->prepare("SELECT COUNT(*), SUM(CASE WHEN status = 'pago' THEN 1 ELSE 0 END) FROM fin_lancamentos
        WHERE venda_id = ? AND origem = 'asaas' AND parcela_numero > 0 AND status != 'cancelado'");
    $deOutra = $db->prepare("SELECT 1 FROM fin_lancamentos WHERE asaas_payment_id = ? AND venda_id IS NOT NULL AND venda_id != ? LIMIT 1");
    foreach ($vendaIds as $vid) {
        $vid = (int)$vid;
        try {
            asaasCompletarParcelasVenda($vid);
            $temAsaas->execute([$vid]);
            [$qtd] = $temAsaas->fetch(PDO::FETCH_NUM);
            $aviso = '';
            if (!(int)$qtd) {
                $conf = asaasConferirCobrancasVenda($vid);
                if (!$conf['ok']) { $out[$vid] = ['situacao' => 'erro', 'msg' => $conf['erro']]; continue; }
                $grupos = [];
                $deOutraVenda = [];
                foreach ($conf['cobrancas'] as $c) {
                    if (!$c['parcelamento'] || $c['id'] === '' || $c['grupo'] === '') continue;
                    $deOutra->execute([$c['id'], $vid]);
                    if ($deOutra->fetchColumn()) { $deOutraVenda[$c['grupo']] = true; continue; }
                    $grupos[$c['grupo']] = $c['cliente'];
                }
                $grupos = array_diff_key($grupos, $deOutraVenda);
                if (count($grupos) === 1) {
                    $grupo = (string)array_key_first($grupos);
                    _asaasGravarGrupoNaVenda($vid, $grupo, $grupos[$grupo], 0);
                } elseif (count($grupos) > 1) {
                    $aviso = count($grupos) . ' parcelamentos desse cliente no Asaas — abra a venda e confira qual é o certo';
                }
            }
            asaasSincronizarPendentes(200, $vid);
            asaasTirarParcelasLocaisDuplicadas($vid);
            // Parcela só do sistema que já "venceu" vira 'atrasado' aqui (ninguém
            // cobra ela de verdade) — se o Asaas já tem as parcelas da venda, ela
            // também sai (a limpeza acima só pega 'pendente'). Nunca entrada/pago.
            $cnt = $db->prepare("SELECT
                SUM(CASE WHEN origem = 'asaas' AND status != 'cancelado' THEN 1 ELSE 0 END),
                SUM(CASE WHEN COALESCE(origem,'') != 'asaas' AND status IN ('pendente','atrasado') THEN 1 ELSE 0 END)
                FROM fin_lancamentos WHERE venda_id = ? AND parcela_numero > 0");
            $cnt->execute([$vid]);
            [$noAsaas, $locais] = array_map('intval', $cnt->fetch(PDO::FETCH_NUM));
            if ($noAsaas > 0 && $locais > 0 && $noAsaas >= $locais) {
                $up = $db->prepare("UPDATE fin_lancamentos SET status = 'cancelado',
                        observacoes = TRIM(COALESCE(observacoes,'') || ' [cancelada ' || strftime('%d/%m/%Y', 'now', 'localtime') || ': a parcela já existe no Asaas]'),
                        updated_at = datetime('now','localtime')
                    WHERE venda_id = ? AND parcela_numero > 0 AND COALESCE(origem,'') != 'asaas' AND status = 'atrasado'");
                $up->execute([$vid]);
                if ($up->rowCount()) {
                    $db->prepare("INSERT INTO venda_historico (venda_id, etapa_anterior, etapa_nova, responsavel_id, observacao) VALUES (?, 'vendido', 'vendido', NULL, ?)")
                       ->execute([$vid, $up->rowCount() . " parcela(s) vencidas que estavam só no sistema foram canceladas — as mesmas já estão no Asaas (não conta 2x)."]);
                }
            }
            $temAsaas->execute([$vid]);
            [$qtd, $pagas] = array_map('intval', $temAsaas->fetch(PDO::FETCH_NUM));
            if ($qtd) {
                $out[$vid] = ['situacao' => 'ok', 'msg' => "{$qtd} parcela(s) achadas no Asaas — {$pagas} paga(s), " . ($qtd - $pagas) . ' em aberto'];
            } elseif ($aviso !== '') {
                $out[$vid] = ['situacao' => 'conferir', 'msg' => $aviso];
            } else {
                $out[$vid] = ['situacao' => 'nada', 'msg' => 'Nenhuma parcela desse cliente no Asaas — precisa gerar a cobrança'];
            }
        } catch (Throwable $e) {
            $out[$vid] = ['situacao' => 'erro', 'msg' => 'Erro ao conferir: ' . $e->getMessage()];
        }
    }
    return $out;
}

/** Grava/liga no sistema as parcelas de um parcelamento do Asaas (dedup por asaas_payment_id). */
function _asaasGravarGrupoNaVenda(int $vendaId, string $grupo, string $cliente, int $total): int {
    $lista = asaasListarParcelasDoGrupo($grupo);
    if (!$lista) return 0;
    $db = getDB();
    $existe = $db->prepare("SELECT id, venda_id FROM fin_lancamentos WHERE asaas_payment_id = ?");
    $ligar = $db->prepare("UPDATE fin_lancamentos SET venda_id = ?, parcela_numero = ?, parcela_total = ? WHERE id = ? AND venda_id IS NULL");
    $ins = $db->prepare("INSERT INTO fin_lancamentos
        (tipo, descricao, valor, data_vencimento, status, venda_id, parcela_numero, parcela_total, origem, asaas_payment_id, asaas_customer_id)
        VALUES ('receita', ?, ?, ?, ?, ?, ?, ?, 'asaas', ?, ?)");
    $total = $total ?: count($lista);
    $novas = 0;
    foreach ($lista as $idx => $p) {
        $pid = (string)($p['id'] ?? '');
        if ($pid === '' || !empty($p['deleted'])) continue;
        $existe->execute([$pid]);
        $ja = $existe->fetch(PDO::FETCH_ASSOC);
        if ($ja) {
            if ($ja['venda_id'] === null) {
                $ligar->execute([$vendaId, (int)($p['installmentNumber'] ?? ($idx + 1)), $total, (int)$ja['id']]);
                $novas += $ligar->rowCount();
            }
            continue;
        }
        $ins->execute([
            (string)($p['description'] ?? ''), (float)($p['value'] ?? 0), (string)($p['dueDate'] ?? ''),
            asaasStatusParaFin((string)($p['status'] ?? 'PENDING')), $vendaId,
            (int)($p['installmentNumber'] ?? ($idx + 1)), $total, $pid, $cliente !== '' ? $cliente : (string)($p['customer'] ?? ''),
        ]);
        $novas++;
    }
    if ($novas) {
        $db->prepare("INSERT INTO venda_historico (venda_id, etapa_anterior, etapa_nova, responsavel_id, observacao) VALUES (?, 'vendido', 'vendido', NULL, ?)")
           ->execute([$vendaId, "{$novas} parcela(s) do Asaas ligadas a esta venda pela sincronização (parcelamento do mesmo CPF)."]);
    }
    return $novas;
}

function asaasGerarCobrancaParceladaVenda(int $vendaId, string $asaasCustomerId, float $valorParcela, int $numParcelas, string $primeiraParcelaData, string $descricao): array {
    if (!asaasConfigured()) return ['ok' => false, 'erro' => 'Chave da API Asaas não configurada.'];
    $db = getDB();
    $stmtParcelasAtivas = $db->prepare("
        SELECT COUNT(*) FROM fin_lancamentos
        WHERE venda_id = ? AND status != 'cancelado' AND parcela_numero > 0
    ");
    $stmtParcelasAtivas->execute([$vendaId]);
    if ((int)$stmtParcelasAtivas->fetchColumn() > 0) {
        return ['ok' => false, 'erro' => 'Esta venda já tem parcela(s) ativa(s) — cancele o plano atual antes de gerar outro.'];
    }

    // 30/11/2026, venda #127: com 50 parcelas o pedido demorou, foi cortado
    // depois do Asaas criar e antes de gravar aqui. Nunca para no meio.
    @ignore_user_abort(true);
    @set_time_limit(300);
    // 30/12/2026, "parcelamento não está gerando conforme contrato no Asaas":
    // pela documentação do Asaas, cobrança parcelada vai SÓ com
    // installmentCount + installmentValue — 'value' junto é erro/ambíguo.
    // 1 parcela só não é parcelamento (installmentCount < 2 é recusado):
    // vira cobrança simples com 'value'.
    $corpo = [
        'customer' => $asaasCustomerId,
        'billingType' => 'BOLETO', // 30/11/2026, "parcelar sempre gerar em boleto" — boleto mensal (o boleto do Asaas também traz QR Pix)
        'dueDate' => $primeiraParcelaData,
        'description' => $descricao,
    ];
    if ($numParcelas >= 2) {
        $corpo['installmentCount'] = $numParcelas;
        $corpo['installmentValue'] = round($valorParcela, 2);
    } else {
        $corpo['value'] = round($valorParcela, 2);
    }
    $r = asaasRequest('POST', '/payments', $corpo, 120); // 30/11/2026: criar 50 parcelas passava dos 20s ("timed out after 20000 milliseconds") — e o Asaas criava mesmo assim
    if (!$r['ok']) {
        // Tempo esgotado não quer dizer que falhou: o Asaas costuma terminar de
        // criar. Antes de desistir, procura o parcelamento desta venda lá.
        [$grupoAchado] = _asaasAcharParcelamentoDaVenda($vendaId);
        if ($grupoAchado === '') return ['ok' => false, 'erro' => $r['erro']];
        $r = ['ok' => true, 'dados' => ['installment' => $grupoAchado]];
    }

    $installmentGroupId = $r['dados']['installment'] ?? null;
    $pagamentos = [$r['dados']];
    if ($installmentGroupId) {
        $lista = asaasListarParcelasDoGrupo((string)$installmentGroupId);
        if ($lista) $pagamentos = $lista;
    }

    $db = getDB();
    $ins = $db->prepare("
        INSERT INTO fin_lancamentos
            (tipo, descricao, valor, data_vencimento, status, venda_id, parcela_numero, parcela_total, origem, asaas_payment_id, asaas_customer_id)
        VALUES ('receita', ?, ?, ?, 'pendente', ?, ?, ?, 'asaas', ?, ?)
    ");
    $existe = $db->prepare("SELECT id, venda_id FROM fin_lancamentos WHERE asaas_payment_id = ?");
    $ligar = $db->prepare("UPDATE fin_lancamentos SET venda_id = ?, parcela_numero = ?, parcela_total = ? WHERE id = ? AND venda_id IS NULL");
    $criadas = 0;
    foreach ($pagamentos as $idx => $p) {
        $num = (int)($p['installmentNumber'] ?? ($idx + 1));
        $pid = (string)($p['id'] ?? '');
        if ($pid === '') continue; // resposta incompleta (só o grupo) — o "Sincronizar" completa depois
        $existe->execute([$pid]);
        if ($ja = $existe->fetch(PDO::FETCH_ASSOC)) {
            if ($ja['venda_id'] === null) { $ligar->execute([$vendaId, $num, $numParcelas, (int)$ja['id']]); $criadas += $ligar->rowCount(); }
            continue;
        }
        $ins->execute([
            (string)($p['description'] ?? $descricao),
            (float)($p['value'] ?? $valorParcela),
            (string)($p['dueDate'] ?? ''),
            $vendaId,
            $num,
            $numParcelas,
            (string)($p['id'] ?? ''),
            $asaasCustomerId,
        ]);
        $criadas++;
    }

    return ['ok' => true, 'criadas' => $criadas];
}

/**
 * 01/01/2027, "lá no Asaas aceita pagamento semanal, temos gerar nesse caso
 * também" — o parcelamento do Asaas (installmentCount) só espaça por mês, então
 * plano semanal vira 1 cobrança avulsa por parcela (boleto com QR Pix), cada
 * uma com o vencimento do contrato (1ª + 7 dias × (n−1)). Cada cobrança é
 * gravada aqui logo depois de criada: se parar no meio, o que já saiu fica
 * ligado à venda. externalReference "venda{ID}-p{N}" identifica cada parcela —
 * tempo esgotado procura por ela antes de desistir (nunca cria 2x).
 * Devolve ['ok','criadas','erro'].
 */
function asaasGerarCobrancasSemanaisVenda(int $vendaId, string $asaasCustomerId, float $valorParcela, int $numParcelas, string $primeiraParcelaData, string $descricao, int $inicio = 1): array {
    if (!asaasConfigured()) return ['ok' => false, 'criadas' => 0, 'erro' => 'Chave da API Asaas não configurada.'];
    if ($numParcelas < 1 || $valorParcela <= 0) return ['ok' => false, 'criadas' => 0, 'erro' => 'Número de parcelas ou valor inválido.'];
    $db = getDB();
    // $inicio > 1 = continuar de onde parou (as anteriores já estão no Asaas).
    $st = $db->prepare("SELECT COUNT(*) FROM fin_lancamentos WHERE venda_id = ? AND status != 'cancelado' AND parcela_numero >= ?");
    $st->execute([$vendaId, max(1, $inicio)]);
    if ((int)$st->fetchColumn() > 0) {
        return ['ok' => false, 'criadas' => 0, 'erro' => 'Esta venda já tem parcela(s) ativa(s) — cancele o plano atual antes de gerar outro.'];
    }
    @ignore_user_abort(true);
    @set_time_limit(600);
    $base = strtotime($primeiraParcelaData);
    $ins = $db->prepare("INSERT INTO fin_lancamentos
        (tipo, descricao, valor, data_vencimento, status, venda_id, parcela_numero, parcela_total, origem, asaas_payment_id, asaas_customer_id)
        VALUES ('receita', ?, ?, ?, 'pendente', ?, ?, ?, 'asaas', ?, ?)");
    $criadas = 0;
    for ($i = max(1, $inicio); $i <= $numParcelas; $i++) {
        $venc = date('Y-m-d', strtotime('+' . (7 * ($i - 1)) . ' days', $base));
        $ref = "venda{$vendaId}-p{$i}";
        $desc = "{$descricao} — parcela {$i}/{$numParcelas} (semanal)";
        $r = asaasRequest('POST', '/payments', [
            'customer' => $asaasCustomerId, 'billingType' => 'BOLETO', 'value' => round($valorParcela, 2),
            'dueDate' => $venc, 'description' => $desc, 'externalReference' => $ref,
        ], 60);
        if (!$r['ok'] || empty($r['dados']['id'])) {
            $busca = asaasRequest('GET', '/payments?externalReference=' . rawurlencode($ref) . '&limit=5');
            $achada = null;
            foreach ($busca['ok'] ? ($busca['dados']['data'] ?? []) : [] as $p) {
                if (empty($p['deleted']) && ($p['externalReference'] ?? '') === $ref) { $achada = $p; break; }
            }
            if (!$achada) {
                return ['ok' => false, 'criadas' => $criadas, 'erro' => "Parou na parcela {$i} de {$numParcelas}: " . ($r['erro'] ?: 'resposta sem id')];
            }
            $r = ['ok' => true, 'dados' => $achada];
        }
        $ins->execute([$desc, (float)($r['dados']['value'] ?? $valorParcela), (string)($r['dados']['dueDate'] ?? $venc), $vendaId, $i, $numParcelas,
            (string)$r['dados']['id'], $asaasCustomerId]);
        $criadas++;
    }
    return ['ok' => true, 'criadas' => $criadas, 'erro' => ''];
}

/**
 * 04/11/2026, "Ingrid gera as parcelas lá no Asaas... como vamos
 * sincronizar" → confirmado "vincular automático": liga sozinho o cliente
 * do Asaas (ainda sem vínculo) à venda FECHADA cujo comprador tem o mesmo
 * CPF/CNPJ — ou, sem CPF, o mesmo telefone. Só vincula quando bate com
 * EXATAMENTE 1 venda (cliente que comprou 2 carros fica pra escolher na
 * mão em Financeiro → Asaas, nunca chuta). Ao vincular:
 *   - as cobranças já importadas desse cliente ganham o venda_id;
 *   - se o Asaas já tem parcela desse cliente, as parcelas LOCAIS ainda
 *     pendentes da venda são canceladas (mesmo que o botão "Gerar cobrança
 *     real no Asaas" faz) — nunca conta a mesma parcela 2x; entrada e o que
 *     já foi pago nunca são tocados;
 *   - grava no histórico da venda.
 */
function asaasVincularClientesAutomatico(): array {
    require_once __DIR__ . '/financeiro.php';
    $db = getDB();
    $digitos = fn($s) => preg_replace('/\D/', '', (string)$s);

    $porCpf = [];
    $porTel = [];
    foreach ($db->query("SELECT id, comprador_cpf, comprador_telefone FROM vendas WHERE etapa = 'vendido'")->fetchAll(PDO::FETCH_ASSOC) as $v) {
        $cpf = $digitos($v['comprador_cpf']);
        if (strlen($cpf) === 11 || strlen($cpf) === 14) $porCpf[$cpf][] = (int)$v['id'];
        $tel = $v['comprador_telefone'] ? normalizarTelefone((string)$v['comprador_telefone']) : '';
        if (strlen($tel) >= 12) $porTel[$tel][] = (int)$v['id'];
    }

    $vinculados = [];
    $ambiguos = 0;
    $clientes = $db->query("SELECT id, asaas_id, nome, cpf_cnpj, telefone FROM fin_asaas_clientes WHERE venda_id IS NULL")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($clientes as $c) {
        $vendaId = null;
        $via = '';
        $cpf = $digitos($c['cpf_cnpj']);
        if (isset($porCpf[$cpf])) {
            if (count($porCpf[$cpf]) === 1) { $vendaId = $porCpf[$cpf][0]; $via = 'CPF'; } else { $ambiguos++; continue; }
        } else {
            $tel = $c['telefone'] ? normalizarTelefone((string)$c['telefone']) : '';
            if ($tel !== '' && isset($porTel[$tel])) {
                if (count($porTel[$tel]) === 1) { $vendaId = $porTel[$tel][0]; $via = 'telefone'; } else { $ambiguos++; continue; }
            }
        }
        if (!$vendaId) continue;

        try {
            $db->beginTransaction();
            $db->prepare("UPDATE fin_asaas_clientes SET venda_id = ?, updated_at = datetime('now','localtime') WHERE id = ? AND venda_id IS NULL")
               ->execute([$vendaId, (int)$c['id']]);
            $db->prepare("UPDATE fin_lancamentos SET venda_id = ? WHERE asaas_customer_id = ? AND venda_id IS NULL")
               ->execute([$vendaId, $c['asaas_id']]);
            $db->prepare("INSERT INTO venda_historico (venda_id, etapa_anterior, etapa_nova, responsavel_id, observacao) VALUES (?, 'vendido', 'vendido', NULL, ?)")
               ->execute([$vendaId, "Cliente do Asaas \"" . ($c['nome'] ?: $c['asaas_id']) . "\" vinculado automaticamente (mesmo {$via}) — parcelas do Asaas sincronizadas."]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            continue;
        }

        $temParcelaAsaas = (bool)$db->query("SELECT 1 FROM fin_lancamentos WHERE venda_id = " . (int)$vendaId . " AND origem = 'asaas' AND status != 'cancelado' AND parcela_numero > 0 LIMIT 1")->fetchColumn();
        // 30/11/2026, venda #127 — só PARCELA de verdade do Asaas (parcela_numero > 0)
        // substitui as locais. Cobrança avulsa (ex.: Pix da entrada recebido) não
        // conta: antes ela cancelava as 50 parcelas locais e nada ficava no lugar.
        if ($temParcelaAsaas) finCancelarParcelasPendentesVenda($vendaId);
        $vinculados[] = ['venda_id' => $vendaId, 'cliente' => $c['nome'], 'via' => $via];
    }
    return ['vinculados' => $vinculados, 'ambiguos' => $ambiguos];
}
