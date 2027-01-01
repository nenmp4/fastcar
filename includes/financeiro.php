<?php
/**
 * Módulo financeiro — portado do JurídicoSaaS (repo irmão), adaptado pro
 * modelo de negócio do Fastcar (ver nota grande em install/schema.sql).
 * Concentra aqui a lógica que não é só "monta o formulário" (cálculo de
 * status, anexo, geração de plano de parcelamento de venda) — CRUD simples
 * de categoria/fornecedor/colaborador fica inline nas próprias telas
 * admin/financeiro-*.php, mesmo padrão do original.
 */

require_once __DIR__ . '/google_drive.php';
require_once __DIR__ . '/documentos.php';
require_once __DIR__ . '/extracao_documentos.php'; // extrairValorComprovanteComIA()
require_once __DIR__ . '/asaas.php'; // finGerarReceitaVendaAssinatura() chama asaasConfigured()/etc direto

/**
 * Calcula o status automaticamente a partir de data_pagamento/
 * data_vencimento — evita o usuário esquecer de marcar "atrasado" manualmente.
 */
function finCalcularStatus(?string $dataPagamento, ?string $dataVencimento): string {
    if ($dataPagamento) return 'pago';
    if ($dataVencimento && $dataVencimento < date('Y-m-d')) return 'atrasado';
    return 'pendente';
}

/**
 * Recalcula status de pendente→atrasado a cada carregamento de tela (baixo
 * custo, sem precisar de cron) — mesmo padrão do original.
 */
function finRecalcularAtrasados(): void {
    $db = getDB();
    $db->exec("UPDATE fin_lancamentos SET status='atrasado' WHERE status='pendente' AND data_vencimento IS NOT NULL AND data_vencimento < date('now','localtime')");
}

/**
 * Sobe o anexo (comprovante) pra pasta "Financeiro" dedicada no Drive —
 * mesmo padrão Drive-preferido/local-fallback do resto do Fastcar
 * (includes/documentos.php::salvarArquivoGeradoComoDocumento()), mas sem
 * exigir um cliente_id (nem todo lançamento tem cliente vinculado).
 * Retorna ['drive_file_id'=>string,'arquivo_url'=>string], os dois vazios
 * se falhar dos dois jeitos — nunca lança, quem chama decide se bloqueia.
 */
function finSalvarAnexo(array $arquivo): array {
    $ext = strtolower(pathinfo((string)($arquivo['name'] ?? ''), PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'heic', 'heif', 'pdf'], true)) {
        return ['drive_file_id' => '', 'arquivo_url' => ''];
    }

    $driveFileId = '';
    try {
        $drive = new GoogleDrive();
        if ($drive->hasCredentials() && $drive->authenticate()) {
            $pastaId = getConfig('drive_financeiro_folder_id');
            if (!$pastaId) {
                $raizId = garantirPastaRaizFastcar($drive);
                $pastaId = $raizId ? $drive->createFolder('Financeiro', $raizId) : null;
                if ($pastaId) setConfig('drive_financeiro_folder_id', $pastaId);
            }
            if ($pastaId) {
                $nomeArquivo = date('Y-m-d_His') . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', (string)$arquivo['name']);
                $mime = $arquivo['type'] ?: 'application/octet-stream';
                $idDrive = $drive->uploadFile($arquivo['tmp_name'], $nomeArquivo, $mime, $pastaId);
                if ($idDrive) $driveFileId = $idDrive;
            }
        }
    } catch (Throwable $e) {
        error_log('[financeiro] falha ao subir anexo pro Drive, usando fallback local: ' . $e->getMessage());
    }

    if ($driveFileId) return ['drive_file_id' => $driveFileId, 'arquivo_url' => ''];

    $dir = UPLOADS_DIR . '/financeiro';
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        return ['drive_file_id' => '', 'arquivo_url' => ''];
    }
    $fn = 'comprovante_' . time() . '_' . uniqid() . '.' . $ext;
    if (move_uploaded_file($arquivo['tmp_name'], $dir . '/' . $fn)) {
        return ['drive_file_id' => '', 'arquivo_url' => 'financeiro/' . $fn];
    }
    return ['drive_file_id' => '', 'arquivo_url' => ''];
}

/**
 * Despesas operacionais lançadas pelo consultor na oportunidade (27/10/2026,
 * "lançar puxada automática — consultor sobe o comprovante — financeiro vai
 * como pendente, financeiro confere e aprova"). Tipo => nome da categoria.
 */
const FIN_DESPESA_OPERACIONAL_TIPOS = [
    'puxada'      => ['🔎 Consulta de débitos (puxada)', 'Consulta de débitos (puxada)'],
    'despachante' => ['📄 Despachante/documentação',     'Despachante/documentação'],
    'manutencao'  => ['🔧 Manutenção/revisão',           'Manutenção/revisão de veículo'],
    'combustivel' => ['⛽ Combustível',                   'Combustível'],
    'outra'       => ['📦 Outra despesa',                 'Outras Despesas'],
];
const FIN_DESPESA_OPERACIONAL_MARCA = 'Despesa operacional lançada pelo consultor';

/**
 * Lança a despesa como PENDENTE (o financeiro confere o comprovante e marca
 * pago). Valor: o digitado; se vazio, a IA lê do comprovante — sem valor
 * legível, recusa (nunca lança chutado). Retorna ['ok','erro','id','valor','lido_ia'].
 */
function finLancarDespesaOperacional(int $oportunidadeId, string $tipo, array $arquivo, ?float $valorDigitado, int $usuarioId, string $usuarioNome, string $obs = ''): array {
    if (!isset(FIN_DESPESA_OPERACIONAL_TIPOS[$tipo])) return ['ok' => false, 'erro' => 'Escolha o tipo da despesa.'];
    if (($arquivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)($arquivo['tmp_name'] ?? ''))) {
        return ['ok' => false, 'erro' => 'Anexe o comprovante.'];
    }
    $ext = strtolower(pathinfo((string)$arquivo['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'heic', 'heif', 'pdf'], true)) {
        return ['ok' => false, 'erro' => 'Comprovante precisa ser foto (JPG/PNG/WEBP) ou PDF.'];
    }
    $valor = ($valorDigitado !== null && $valorDigitado > 0) ? round($valorDigitado, 2) : null;
    $dataPgto = null;
    $lidoIa = false;
    $descIa = '';
    if ($valor === null) {
        $mime = $ext === 'pdf' ? 'application/pdf' : (mime_content_type($arquivo['tmp_name']) ?: 'image/jpeg');
        $ia = extrairValorComprovanteComIA(['mime' => $mime, 'content' => (string)file_get_contents($arquivo['tmp_name'])]);
        if ($ia && !$ia['parece_comprovante']) {
            return ['ok' => false, 'erro' => 'O arquivo não parece um comprovante de pagamento — confira, ou digite o valor.'];
        }
        if (!$ia || $ia['valor'] === null) {
            return ['ok' => false, 'erro' => 'Não deu pra ler o valor do comprovante — digite o valor e envie de novo.'];
        }
        $valor = $ia['valor'];
        $dataPgto = $ia['data'];
        $descIa = $ia['descricao'];
        $lidoIa = true;
    }
    $anexo = finSalvarAnexo($arquivo);
    if ($anexo['drive_file_id'] === '' && $anexo['arquivo_url'] === '') {
        return ['ok' => false, 'erro' => 'Falha ao salvar o comprovante — tente de novo.'];
    }
    $db = getDB();
    $catNome = FIN_DESPESA_OPERACIONAL_TIPOS[$tipo][1];
    $stCat = $db->prepare("SELECT id FROM fin_categorias WHERE nome = ? AND tipo = 'despesa' LIMIT 1");
    $stCat->execute([$catNome]);
    $catId = $stCat->fetchColumn() ?: null;
    $op = $db->prepare("SELECT o.veiculo_marca, o.veiculo_modelo, o.veiculo_placa, o.cliente_id, c.nome FROM oportunidades o JOIN clientes c ON c.id = o.cliente_id WHERE o.id = ?");
    $op->execute([$oportunidadeId]);
    $o = $op->fetch() ?: [];
    $veic = trim(($o['veiculo_marca'] ?? '') . ' ' . ($o['veiculo_modelo'] ?? '') . (!empty($o['veiculo_placa']) ? ' ' . $o['veiculo_placa'] : ''));
    $descricao = $catNome . ' — oportunidade #' . $oportunidadeId . ($veic !== '' ? ' (' . $veic . ')' : '');
    $observacoes = FIN_DESPESA_OPERACIONAL_MARCA . ': ' . $usuarioNome
        . ($lidoIa ? ' — valor lido do comprovante pela IA' . ($descIa !== '' ? " ({$descIa})" : '') : ' — valor digitado')
        . ($dataPgto ? ' — pago em ' . date('d/m/Y', strtotime($dataPgto)) : '')
        . ($obs !== '' ? ' — ' . $obs : '');
    $db->prepare("INSERT INTO fin_lancamentos (tipo, categoria_id, descricao, valor, natureza, data_vencimento, status,
                    cliente_id, oportunidade_id, drive_file_id, arquivo_url, observacoes, origem, created_by)
                  VALUES ('despesa', ?, ?, ?, 'variavel', ?, 'pendente', ?, ?, ?, ?, ?, 'manual', ?)")
       ->execute([$catId, $descricao, $valor, $dataPgto ?: date('Y-m-d'), $o['cliente_id'] ?? null, $oportunidadeId,
                  $anexo['drive_file_id'], $anexo['arquivo_url'], $observacoes, $usuarioId]);
    return ['ok' => true, 'id' => (int)$db->lastInsertId(), 'valor' => $valor, 'lido_ia' => $lidoIa];
}

/** Despesas operacionais de uma oportunidade (pro card do consultor). */
function finListarDespesasOperacionais(int $oportunidadeId): array {
    $st = getDB()->prepare("SELECT l.*, c.nome AS categoria_nome FROM fin_lancamentos l LEFT JOIN fin_categorias c ON c.id = l.categoria_id
                            WHERE l.oportunidade_id = ? AND l.observacoes LIKE ? ORDER BY l.id DESC");
    $st->execute([$oportunidadeId, FIN_DESPESA_OPERACIONAL_MARCA . '%']);
    return $st->fetchAll();
}

/** Quantos lançamentos (de qualquer origem) já existem pra uma venda. */
function finContarLancamentosVenda(int $vendaId): int {
    $db = getDB();
    $stmt = $db->prepare("SELECT COUNT(*) FROM fin_lancamentos WHERE venda_id = ?");
    $stmt->execute([$vendaId]);
    return (int)$stmt->fetchColumn();
}

/**
 * Igual a finContarLancamentosVenda(), mas ignora lançamento já
 * `status='cancelado'` — 02/10/2026, achado real: "contrato foi gerado mas
 * não assinado, precisa fazer alteração no parcelamento de 36 pra 35" —
 * `finGerarPlanoParcelamentoVenda()`/`asaasGerarCobrancaParceladaVenda()`
 * sempre travavam "já tem lançamento, não dá pra gerar de novo" contando
 * QUALQUER linha, mesmo cancelada; cancelar as 36 parcelas erradas uma a
 * uma (ação já existente em Financeiro → Lançamentos) nunca destravava o
 * formulário de gerar outro plano. Usada só nos 2 guards de geração — o
 * resto do projeto (promissórias, histórico, backfill retroativo) continua
 * usando finContarLancamentosVenda() sem mudança, propositalmente: lá o
 * sentido é "essa venda já teve lançamento em algum momento", não "ainda
 * tem lançamento vivo pra cobrar".
 */
function finContarLancamentosAtivosVenda(int $vendaId): int {
    $db = getDB();
    $stmt = $db->prepare("SELECT COUNT(*) FROM fin_lancamentos WHERE venda_id = ? AND status != 'cancelado'");
    $stmt->execute([$vendaId]);
    return (int)$stmt->fetchColumn();
}

/** Lançamentos (parcelas/entrada) de uma venda, ordenados pela ordem da parcela. */
function finListarLancamentosVenda(int $vendaId): array {
    $db = getDB();
    $stmt = $db->prepare("SELECT * FROM fin_lancamentos WHERE venda_id = ? ORDER BY parcela_numero ASC, id ASC");
    $stmt->execute([$vendaId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Resumo financeiro de uma venda (26/09/2026, `admin/promissorias.php`) —
 * total já pago, total ainda pendente/atrasado e quantos lançamentos tem no
 * total, direto de `fin_lancamentos` (nunca reinventa cálculo, só agrega o
 * que `finListarLancamentosVenda()` já traz). `cancelado` nunca entra em
 * nenhuma soma — mesma disciplina do resto do financeiro.
 */
function finResumoLancamentosVenda(int $vendaId): array {
    $lancamentos = finListarLancamentosVenda($vendaId);
    $resumo = ['qtd' => 0, 'total_pago' => 0.0, 'total_pendente' => 0.0, 'atrasados' => 0];
    foreach ($lancamentos as $l) {
        if ($l['status'] === 'cancelado') continue;
        $resumo['qtd']++;
        if ($l['status'] === 'pago') {
            $resumo['total_pago'] += (float)$l['valor'];
        } else {
            $resumo['total_pendente'] += (float)$l['valor'];
            if ($l['status'] === 'atrasado') $resumo['atrasados']++;
        }
    }
    return $resumo;
}

/**
 * Gera o plano de parcelamento LOCAL (entrada + N parcelas mensais) de uma
 * venda — Fastcar vende veículo da frota financiado (entrada + parcelas)
 * pro comprador, pedido explícito ("fastcar vende veiculo parcelado entrada
 * mais parcelamentos"). "Local" = só fica registrado no financeiro do CRM,
 * sem cobrar de verdade — usado quando o Asaas não está configurado ou o
 * comprador ainda não tem cliente Asaas linkado (ver
 * includes/asaas.php::asaasGerarCobrancaParceladaVenda() pro caminho que
 * cobra de verdade). Nunca gera 2x pra mesma venda — chamador deve checar
 * finContarLancamentosVenda() antes (a tela trava o botão, mas a função
 * também recusa por segurança, nunca confia só em esconder o botão).
 *
 * $valorEntrada pode ser 0 (venda 100% parcelada, sem entrada) — nesse caso
 * não cria a linha de entrada. parcela_numero da entrada é sempre 0, as
 * parcelas em si vão de 1 a $numParcelas.
 *
 * $categoriaEntradaId (novo, 19/09/2026) — categoria SÓ da linha de
 * entrada, separada da categoria das parcelas ($categoriaId); omitido
 * (null) cai no mesmo $categoriaId de sempre — o formulário manual em
 * admin/venda.php nunca passa esse parâmetro, continua se comportando
 * exatamente como antes.
 *
 * $dataEntrada (novo, 24/09/2026) — mesmo racional de $dataCompra em
 * finRegistrarDespesaCompraFechada(): opcional, null cai em date('Y-m-d')
 * (comportamento de sempre, botão manual e gatilho automático em tempo
 * real). Só passado explícito por quem grava venda RETROATIVA
 * (install/gerar_lancamentos_vendas_retroativos.php), pra nunca datar a
 * entrada de uma venda de meses atrás como se fosse hoje.
 *
 * $periodicidade (novo, 22/10/2026, "cliente quer pagar valor semanal
 * como fazemos") — `'mensal'` (padrão, comportamento de sempre, intocado)
 * ou `'semanal'`: vencimentos a cada 7 dias em vez de a cada mês, mesmo
 * raciocínio de "recalcula a partir da parcela 1, nunca composto sobre a
 * anterior" de sempre. Escopo confirmado com o usuário (AskUserQuestion):
 * **só este caminho LOCAL** — `asaasGerarCobrancaParceladaVenda()`
 * (includes/asaas.php) nunca foi tocada, continua assumindo cadência
 * mensal (é o que `installmentCount` da própria API do Asaas garante
 * automaticamente); converter um plano `'semanal'` pra cobrança real do
 * Asaas é bloqueado explicitamente em admin/venda.php (ação
 * `gerar_asaas_pos_assinatura`), nunca gera cobrança semanal de verdade.
 */
/**
 * Partes da entrada (card "Entrada em partes" da venda) — só quando a soma
 * bate com o valor da entrada do plano (senão a pessoa digitou outro valor
 * de propósito e vale o que ela digitou). [] = usar entrada única.
 */
function finPartesEntradaVenda(int $vendaId, float $valorEntrada): array {
    try {
        $st = getDB()->prepare("SELECT valor, data_prevista, forma FROM venda_entrada_partes WHERE venda_id = ? AND valor > 0 ORDER BY parte_numero");
        $st->execute([$vendaId]);
        $partes = $st->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
    if (!$partes) return [];
    $soma = array_sum(array_map(fn($p) => (float)$p['valor'], $partes));
    return abs($soma - $valorEntrada) < 0.01 ? $partes : [];
}

function finGerarPlanoParcelamentoVenda(
    int $vendaId,
    float $valorEntrada,
    int $numParcelas,
    float $valorParcela,
    string $primeiraParcelaData,
    ?int $categoriaId,
    string $nomeCompradorManual,
    int $criadoPor,
    ?int $categoriaEntradaId = null,
    ?string $dataEntrada = null,
    string $periodicidade = 'mensal'
): array {
    if (finContarLancamentosAtivosVenda($vendaId) > 0) {
        return ['ok' => false, 'erro' => 'Esta venda já tem lançamentos financeiros ativos — cancele o plano atual antes de gerar outro.'];
    }
    if ($numParcelas < 1) {
        return ['ok' => false, 'erro' => 'Informe pelo menos 1 parcela.'];
    }
    if ($valorParcela <= 0) {
        return ['ok' => false, 'erro' => 'Valor da parcela precisa ser maior que zero.'];
    }

    $db = getDB();
    $db->beginTransaction();
    try {
        $ins = $db->prepare("
            INSERT INTO fin_lancamentos
                (tipo, categoria_id, descricao, valor, data_vencimento, status, venda_id, parcela_numero, parcela_total, cliente_nome_manual, origem, created_by)
            VALUES ('receita', ?, ?, ?, ?, 'pendente', ?, ?, ?, ?, 'parcelamento_venda', ?)
        ");

        $criadas = 0;
        if ($valorEntrada > 0) {
            // 07/11/2026, venda #196: contrato com entrada em 2 partes (R$ 500
            // em 20/10 + R$ 6.500 em 12/11) e o plano saía com 1 entrada só,
            // valor/data errados. Quando o card "Entrada em partes" bate com o
            // valor da entrada, gera 1 lançamento por parte, cada um na data
            // combinada — sempre 'pendente' (o financeiro confirma contra o
            // extrato, regra de 08/10/2026).
            $partes = finPartesEntradaVenda($vendaId, $valorEntrada);
            if ($partes) {
                $qtdP = count($partes);
                foreach ($partes as $k => $pt) {
                    $desc = "Entrada" . ($qtdP > 1 ? ' (parte ' . ($k + 1) . "/{$qtdP}" . ($pt['forma'] === 'especie' ? ', espécie' : ', PIX') . ')' : '') . " — venda #{$vendaId}";
                    $ins->execute([$categoriaEntradaId ?? $categoriaId, $desc, (float)$pt['valor'], $pt['data_prevista'] ?: ($dataEntrada ?: date('Y-m-d')), $vendaId, 0, $numParcelas, $nomeCompradorManual, $criadoPor]);
                    $criadas++;
                }
            } else {
                $ins->execute([$categoriaEntradaId ?? $categoriaId, "Entrada — venda #{$vendaId}", $valorEntrada, $dataEntrada ?: date('Y-m-d'), $vendaId, 0, $numParcelas, $nomeCompradorManual, $criadoPor]);
                $criadas++;
            }
        }
        // 22/10/2026, "faz jeito para não ficar lista[gem] e nome de
        // parcelas mensal" / "parcela semanal" — a descrição do lançamento
        // é o que aparece em TODA listagem do financeiro (Lançamentos,
        // Promissórias "Todas as parcelas", tabela de parcelas da própria
        // venda), então marcar a periodicidade AQUI propaga sozinho pra
        // todo lugar sem precisar mexer em cada tela separada. Mensal
        // (padrão de sempre) continua sem sufixo nenhum, nunca muda a
        // descrição de nenhum lançamento já existente.
        $sufixoDescricao = $periodicidade === 'semanal' ? ' (semanal)' : '';
        // A 1ª parcela vence na data escolhida; as seguintes seguem o
        // incremento da periodicidade a partir DELA — recalcula com base na
        // parcela 1, não composto sobre a anterior, pra nunca "desalinhar"
        // (dia do mês, ou dia da semana) com o tempo. 'semanal' incrementa
        // em blocos de 7 dias por parcela em vez de meses — mesmo
        // princípio, unidade diferente.
        for ($i = 1; $i <= $numParcelas; $i++) {
            if ($i === 1) {
                $vencimento = $primeiraParcelaData;
            } elseif ($periodicidade === 'semanal') {
                $vencimento = date('Y-m-d', strtotime('+' . (7 * ($i - 1)) . ' days', strtotime($primeiraParcelaData)));
            } else {
                $vencimento = date('Y-m-d', strtotime('+' . ($i - 1) . ' months', strtotime($primeiraParcelaData)));
            }
            $ins->execute([$categoriaId, "Parcela {$i}/{$numParcelas}{$sufixoDescricao} — venda #{$vendaId}", $valorParcela, $vencimento, $vendaId, $i, $numParcelas, $nomeCompradorManual, $criadoPor]);
            $criadas++;
        }

        $db->commit();
        return ['ok' => true, 'criadas' => $criadas];
    } catch (Throwable $e) {
        $db->rollBack();
        return ['ok' => false, 'erro' => $e->getMessage()];
    }
}

/**
 * Despesa AUTOMÁTICA quando uma compra fecha (bloco 8, "sai do caixa") —
 * 19/09/2026, pedido direto do usuário pra conciliar negociação com
 * financeiro ("quando compra veiculo sai do caixa... isso entra e saide
 * de fluxo de negociação"). Chamada de dentro de mudarEtapa()
 * (includes/oportunidades.php), na mesma transição que já preenche
 * valor_final/data_compra/fechado_por — nunca em outro lugar, pra sempre
 * usar o valor final real pago. Nasce direto como 'pago' (confirmado com
 * o usuário via 2 perguntas diretas: gatilho automático, sem passo extra
 * de confirmação — valor_final já É o que foi pago de verdade na hora do
 * fechamento). Best-effort: nunca lança, nunca pode travar o fechamento
 * da oportunidade por causa disso — mesmo espírito de enviarEmail()/
 * notificarAssinaturaContrato(). Idempotente por oportunidade_id+origem —
 * nunca duplica mesmo se `mudarEtapa()` rodar de novo pra 'fechado' na
 * mesma oportunidade.
 *
 * Confirmado também que fechar só é possível DEPOIS do contrato assinado
 * de verdade (regra #7, checklistFechamentoCompleto() já exige a linha
 * `contrato_compra` em oportunidade_documentos, só preenchida por
 * zapsignSincronizarContrato() quando o status vira 'assinado') — então
 * "só depois do contrato assinado" já é garantido pelo ponto de gatilho
 * escolhido, sem checagem extra aqui.
 *
 * `$dataCompra` (novo, 24/09/2026) — a data real do fechamento
 * (`oportunidades.data_compra`), usada como `data_vencimento`/
 * `data_pagamento` do lançamento. Opcional/`null` de propósito: o
 * gatilho real (`mudarEtapa()`) nunca precisa passar nada, já que
 * `data_compra` É "hoje" no exato momento em que essa função é chamada
 * ali — omitir cai no comportamento de sempre (`date('now','localtime')`).
 * Só passa explícito quem grava RETROATIVO
 * (`install/gerar_lancamentos_fechados_retroativos.php`), pra nunca
 * datar um negócio de meses atrás como se tivesse acontecido hoje —
 * achado real, "Despesas do mês"/"Saldo do mês" ficaram distorcidos
 * depois de rodar o backfill sem isso (ver bullet no CLAUDE.md).
 */
function finRegistrarDespesaCompraFechada(int $oportunidadeId, float $valorFinal, ?int $criadoPor, ?string $dataCompra = null): void {
    try {
        if ($valorFinal <= 0) return;
        $db = getDB();

        $existe = $db->prepare("SELECT 1 FROM fin_lancamentos WHERE oportunidade_id = ? AND origem = 'fechamento_compra'");
        $existe->execute([$oportunidadeId]);
        if ($existe->fetchColumn()) return;

        $stmt = $db->prepare("
            SELECT o.veiculo_marca, o.veiculo_modelo, cl.nome AS cliente_nome
            FROM oportunidades o JOIN clientes cl ON cl.id = o.cliente_id
            WHERE o.id = ?
        ");
        $stmt->execute([$oportunidadeId]);
        $op = $stmt->fetch();
        if (!$op) return;

        $categoriaId = $db->query("SELECT id FROM fin_categorias WHERE nome = 'Compra de veículo (pagamento ao vendedor)'")->fetchColumn();
        $veiculo = trim(($op['veiculo_marca'] ?? '') . ' ' . ($op['veiculo_modelo'] ?? '')) ?: 'veículo';
        $descricao = "Compra de {$veiculo} — {$op['cliente_nome']} (oportunidade #{$oportunidadeId})";
        $data = $dataCompra ?: date('Y-m-d');

        $db->prepare("
            INSERT INTO fin_lancamentos
                (tipo, categoria_id, descricao, valor, data_vencimento, data_pagamento, status, oportunidade_id, origem, created_by)
            VALUES ('despesa', ?, ?, ?, ?, ?, 'pago', ?, 'fechamento_compra', ?)
        ")->execute([$categoriaId ?: null, $descricao, $valorFinal, $data, $data, $oportunidadeId, $criadoPor]);
    } catch (Throwable $e) {
        // best-effort — nunca pode travar o fechamento da oportunidade
    }
}

/**
 * Comissão AUTOMÁTICA do consultor ao fechar uma COMPRA — 23/09/2026,
 * pedido direto: "fazer lançamentos da comissões do consultores
 * automaticos no financeiro - após assinatura do contrato de comprar -
 * se consultor fechar ate 20 da fipe 1,5 porcento se ele fechar ate 25
 * ou mais 1 porcento".
 *
 * **Corrigido em 08/10/2026** — achado real do usuário ("parece que
 * comissão está lannçando sobre valor pago pro cliente") confirmando que
 * a 1ª implementação (acima) calculava sobre o VALOR PAGO ao vendedor
 * (`valor_final`), nunca sobre a FIPE de verdade, apesar do pedido
 * original já falar em "% da fipe". Corrigido conforme instrução direta
 * ("calculo tem ser em cima fipe de referencia 1 por cento" / "sempre
 * pela fipe referência, a comissão de 1 por cento"): a comissão agora é
 * **sempre 1% do `valor_fipe_referencia`**, nunca mais a faixa de
 * 1,5%/1% nem calculada sobre `valor_final` — o parâmetro `$valorFinal`
 * continua existindo só como guard ("teve de fato um valor pago,
 * negócio real") e pra exibição no descritivo de outras telas, nunca
 * mais como base de cálculo. O lançamento nasce já `status='pago'`,
 * mesmo espírito de finRegistrarDespesaCompraFechada() logo acima
 * (gatilho automático, sem passo extra de confirmação).
 *
 * Comissão de VENDEDOR (revenda) fica de fora de propósito — o próprio
 * usuário confirmou que ainda não tem percentual definido pra esse lado
 * ("do vendedo eu ainda não porcentagens ainda"); nada implementado
 * ainda pra vendas, só compra.
 *
 * Chamada de dentro de mudarEtapa() (includes/oportunidades.php), junto
 * de finRegistrarDespesaCompraFechada() na mesma transição pra 'fechado'.
 * Best-effort (nunca lança, nunca trava o fechamento) e idempotente por
 * oportunidade_id+origem, mesmo padrão das outras funções deste arquivo.
 *
 * Nunca gera nada (regra #3, nunca chuta valor) quando falta o que
 * precisa pro cálculo: sem valor_fipe_referencia preenchido na
 * oportunidade (nem toda compra passa pela busca de FIPE), ou sem
 * `$fechadoPor` tendo um colaborador ATIVO cadastrado em
 * fin_colaboradores (usuario_id) — sem colaborador não tem em quem
 * lançar a comissão, e criar um colaborador sozinho não é decisão do
 * sistema tomar. Nesses casos fica pra lançamento manual à parte, igual
 * já acontecia antes desta função existir.
 *
 * `$dataCompra` (novo, 24/09/2026) — mesmo racional de
 * `finRegistrarDespesaCompraFechada()` logo acima: opcional, `null` cai
 * em `date('now','localtime')` (gatilho real via `mudarEtapa()`), só
 * passado explícito pelo backfill retroativo pra nunca datar comissão de
 * negócio antigo como se fosse de hoje.
 */
function finRegistrarComissaoCompraFechada(int $oportunidadeId, float $valorFinal, ?int $fechadoPor, ?string $dataCompra = null): void {
    try {
        if ($valorFinal <= 0 || !$fechadoPor) return;
        $db = getDB();

        $existe = $db->prepare("SELECT 1 FROM fin_lancamentos WHERE oportunidade_id = ? AND origem = 'comissao_compra'");
        $existe->execute([$oportunidadeId]);
        if ($existe->fetchColumn()) return;

        $stmt = $db->prepare("
            SELECT o.valor_fipe_referencia, o.veiculo_marca, o.veiculo_modelo, cl.nome AS cliente_nome
            FROM oportunidades o JOIN clientes cl ON cl.id = o.cliente_id
            WHERE o.id = ?
        ");
        $stmt->execute([$oportunidadeId]);
        $op = $stmt->fetch();
        if (!$op || (float)($op['valor_fipe_referencia'] ?? 0) <= 0) return;

        $stmtColab = $db->prepare("SELECT id FROM fin_colaboradores WHERE usuario_id = ? AND status = 'ativo'");
        $stmtColab->execute([$fechadoPor]);
        $colaboradorId = $stmtColab->fetchColumn();
        if (!$colaboradorId) return;

        // 08/10/2026, correção direta do usuário ("calculo tem ser em cima
        // fipe de referencia 1 por cento" / "parece que comissão está
        // lannçando sobre valor pago pro cliente" — bug confirmado: a
        // versão anterior calculava sobre $valorFinal (o que foi pago ao
        // vendedor), nunca sobre a FIPE / "sempre pela fipe referência, a
        // comissão de 1 por cento") — SEMPRE 1% do valor FIPE de
        // referência, nunca mais faixa de 1,5%/1% nem base em valorFinal.
        $valorFipe = (float)$op['valor_fipe_referencia'];
        $taxa = 1.0;
        $valorComissao = round($valorFipe * $taxa / 100, 2);
        if ($valorComissao <= 0) return;

        $categoriaId = $db->query("SELECT id FROM fin_categorias WHERE nome = 'Comissão de consultor/vendedor'")->fetchColumn();
        $veiculo = trim(($op['veiculo_marca'] ?? '') . ' ' . ($op['veiculo_modelo'] ?? '')) ?: 'veículo';
        $descricao = sprintf(
            'Comissão de compra — %s — %s (oportunidade #%d) — %.1f%% do valor FIPE de referência (R$ %s) — aguardando aprovação',
            $veiculo, $op['cliente_nome'], $oportunidadeId, $taxa, number_format($valorFipe, 2, ',', '.')
        );

        $data = $dataCompra ?: date('Y-m-d');
        $db->prepare("
            INSERT INTO fin_lancamentos
                (tipo, categoria_id, descricao, valor, data_vencimento, status, oportunidade_id, funcionario_id, origem, created_by)
            VALUES ('despesa', ?, ?, ?, ?, 'pendente', ?, ?, 'comissao_compra', ?)
        ")->execute([$categoriaId ?: null, $descricao, $valorComissao, $data, $oportunidadeId, $colaboradorId, $fechadoPor]);
        // 20/11/2026, "comissão ganhas clicar para aprovar no financeiro" — nasce
        // pendente (igual à de venda); o financeiro aprova (marca paga) depois.
    } catch (Throwable $e) {
        // best-effort — nunca pode travar o fechamento da oportunidade
    }
}

/**
 * Receita AUTOMÁTICA (entrada + parcelas) quando o contrato de VENDA é
 * assinado — 19/09/2026, pedido direto ("você faz mesma coinsa com venda
 * assinou contrato gera receita"), espelhando o mesmo gatilho automático
 * do lado da compra acima. Calcula os parâmetros a partir do que a
 * negociação já tem (`preco_venda`/`valor_pago_contratacao`/
 * `prazo_quitacao_meses`, já preenchidos pelo vendedor no card de
 * condições antes de gerar o contrato), em vez de exigir digitar tudo de
 * novo no formulário manual — que continua existindo do jeito que está,
 * pra corrigir/gerar na mão quando o cálculo automático não se aplica
 * (ex: negociação sem prazo/preço definidos direito). Chamada de dentro
 * de mudarEtapaVenda(), na transição pra 'vendido' — mesma etapa que já
 * marca `data_venda`, disparada por `zapsignSincronizarContrato()` assim
 * que a assinatura é confirmada. Best-effort: nunca lança, nunca trava a
 * transição de etapa da venda. Nunca duplica (checa
 * `finContarLancamentosVenda()` antes de qualquer escrita) — se o
 * vendedor já tinha gerado manualmente antes da assinatura chegar, essa
 * chamada simplesmente não faz nada. 1ª parcela vence no 1º dia do mês
 * seguinte à assinatura — assunção razoável sem pedido específico de
 * data, sempre corrigível à mão editando o lançamento depois. Nunca gera
 * nada se a venda for inteiramente à vista (saldo restante ≤ 0) ou sem
 * prazo definido — fica pro botão manual nesses casos.
 *
 * Categorias separadas (19/09/2026, "como podemos chamar essas despesa
 * compra de veiculo e venda de veiculos" → confirmado "separar entrada e
 * parcela em categorias diferentes"): entrada vai pra "Venda de veículo —
 * entrada" (existia cadastrada, nunca usada até agora), parcelas locais
 * pra "Venda de veículo — parcela" (mesma que a importação do Asaas já
 * usa).
 *
 * Asaas (19/09/2026, "da para criar o parcelamento direto pelo sistema
 * usando api? [...] do assas") — tenta cobrança REAL primeiro, igual o
 * botão manual do card de parcelamento já faz
 * (`admin/venda.php::gerar_parcelamento`, `$usarAsaas`): se
 * `asaasConfigured()` e o comprador tem CPF/nome suficiente pra
 * `asaasCriarClienteSeNecessario()` achar/criar o cliente no Asaas,
 * `asaasGerarCobrancaParceladaVenda()` cria as parcelas do SALDO como
 * cobrança de verdade (origem='asaas', cliente escolhe boleto/PIX/cartão
 * na hora de pagar) — a ENTRADA nunca passa pelo Asaas (mesma decisão de
 * escopo já documentada em `asaasGerarCobrancaParceladaVenda()`: Asaas só
 * parcela o saldo), sempre gravada como lançamento local separado. Sem
 * Asaas configurado, sem CPF/nome suficiente, ou a chamada à API falhando
 * por qualquer motivo, cai inteiro pro caminho 100% local
 * (`finGerarPlanoParcelamentoVenda()`, entrada+parcelas juntas) — nunca
 * trava a venda por causa da integração externa.
 *
 * $dataVenda (novo, 24/09/2026) — mesmo racional de $dataCompra no lado de
 * compra: opcional, null cai no comportamento de sempre (data de hoje,
 * gatilho em tempo real via mudarEtapaVenda()). Passado explícito só por
 * quem grava venda RETROATIVA (install/gerar_lancamentos_vendas_retroativos.php)
 * — quando presente, NUNCA tenta Asaas (regra #3 aplicada aqui: uma venda
 * histórica de meses atrás nunca deve gerar cobrança real/link de
 * pagamento vivo pro comprador, mesmo risco já evitado do lado de compra
 * não recriar automação "isso está acontecendo agora"), vai direto pro
 * caminho 100% local com a data real da venda na entrada e a 1ª parcela
 * calculada a partir dela (não de "hoje").
 */
/**
 * Cancela os lançamentos FUTUROS (ainda 'pendente') de uma venda que caiu —
 * usado tanto no cancelamento pré-venda (negociação nunca chegou a fechar)
 * quanto na DEVOLUÇÃO pós-venda (19/09/2026, "temos aquele problema de
 * cliente devolver veiculo agente vende para outro aquelas cobrança é
 * cancelada e novo cliente vendido gera nova entrar dinheiro novas
 * parcela"): comprador devolveu o veículo depois de já ter parcelas
 * rodando, e essas cobranças futuras não podem continuar ativas.
 *
 * Nunca mexe em lançamento já 'pago' — confirmado com o usuário via
 * pergunta direta: o que já entrou fica como receita normal, só é
 * registrada a devolução; um eventual estorno do que já foi recebido é
 * decisão contábil separada, lançada manualmente se for o caso, nunca
 * decidida sozinho aqui. Se a parcela já tinha virado cobrança real no
 * Asaas (origem='asaas', asaas_payment_id preenchido), tenta cancelar de
 * verdade lá também (confirmado: "cancelar tudo automaticamente, inclusive
 * no Asaas") — best-effort por parcela: uma falha na API do Asaas nunca
 * impede o cancelamento LOCAL de seguir pras outras parcelas nem de travar
 * a transição de etapa da venda.
 *
 * Chamada de dentro de mudarEtapaVenda() na transição pra 'cancelada' —
 * cobre os dois cenários (cancelamento pré-venda normalmente não tem
 * lançamento nenhum ainda, então isso vira um no-op silencioso pra ele) com
 * o mesmo código, sem precisar diferenciar de onde veio a transição.
 */
function finCancelarLancamentosPendentesVenda(int $vendaId): array {
    // 29/11/2026, "cancelar venda cancelar automaticamente cobranças do
    // Asaas": (1) pega também as ATRASADAS (antes só 'pendente' — parcela
    // vencida continuava viva no Asaas cobrando o cliente que devolveu);
    // (2) cobrança que o Asaas não deixou cancelar NÃO vira 'cancelado' aqui
    // (senão o sistema mostrava cancelado e o cliente seguia recebendo
    // boleto) — fica aberta e a administração é avisada pra cancelar lá.
    $vazio = ['canceladas' => 0, 'asaas_canceladas' => 0, 'asaas_falhas' => 0, 'falhas' => []];
    try {
        $db = getDB();
        $stmt = $db->prepare("SELECT id, origem, asaas_payment_id, valor, data_vencimento FROM fin_lancamentos WHERE venda_id = ? AND status IN ('pendente', 'atrasado')");
        $stmt->execute([$vendaId]);
        $abertos = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$abertos) return $vazio;

        $up = $db->prepare("UPDATE fin_lancamentos SET status = 'cancelado', updated_at = datetime('now','localtime') WHERE id = ? AND status IN ('pendente', 'atrasado')");
        $canc = 0; $asaasOk = 0; $falhas = [];
        foreach ($abertos as $l) {
            if ($l['origem'] === 'asaas' && !empty($l['asaas_payment_id'])) {
                $r = asaasCancelarCobranca((string)$l['asaas_payment_id']);
                if (!$r['ok']) { $falhas[] = $l + ['erro' => (string)($r['erro'] ?? '')]; continue; }
                $asaasOk++;
            }
            $up->execute([(int)$l['id']]);
            $canc++;
        }
        if ($falhas) {
            try {
                require_once __DIR__ . '/notificacoes.php';
                $titulo = '⚠️ Cancelar no Asaas — venda #' . $vendaId;
                $msg = 'As parcelas da venda foram canceladas, mas ' . count($falhas) . ' cobrança(s) não foram canceladas no Asaas (R$ '
                    . number_format(array_sum(array_column($falhas, 'valor')), 2, ',', '.') . '). O cliente ainda pode receber boleto — cancele no painel do Asaas: '
                    . implode(', ', array_column($falhas, 'asaas_payment_id')) . '. Erro: ' . ($falhas[0]['erro'] ?: 'sem resposta');
                foreach ($db->query("SELECT id, perfil FROM usuarios WHERE perfil IN ('super_admin', 'financeiro') AND COALESCE(bloqueado, 0) = 0") as $u) {
                    criarNotificacao((int)$u['id'], 'asaas_cancelar_falhou', $titulo, $msg,
                        $u['perfil'] === 'super_admin' ? '/admin/venda.php?id=' . $vendaId . '#parcelamento' : '/admin/financeiro-lancamentos.php?origem=asaas');
                }
                enviarAvisoInternoWhatsapp(null, "⚠️ *{$titulo}*\n{$msg}");
            } catch (Throwable $e) {}
        }
        require_once __DIR__ . '/auditoria.php';
        if ($asaasOk || $falhas) {
            auditoriaRegistrar('asaas_cobrancas_canceladas', null, 'Sistema', 'venda', $vendaId,
                "Cancelamento das parcelas da venda: {$asaasOk} cobrança(s) cancelada(s) no Asaas" . ($falhas ? ', ' . count($falhas) . ' falharam (cancelar manualmente no Asaas)' : '') . '.');
        }
        return ['canceladas' => $canc, 'asaas_canceladas' => $asaasOk, 'asaas_falhas' => count($falhas), 'falhas' => $falhas];
    } catch (Throwable $e) {
        // best-effort — nunca pode travar a transição de etapa da venda
        return $vazio;
    }
}

/**
 * 30/11/2026, venda #127 ("tem bater com que pagou no Asaas") — o Pix da
 * entrada recebido no Asaas entra como cobrança avulsa (origem 'asaas', sem
 * número de parcela) E a entrada já estava lançada no sistema (parcelamento
 * local) → o mesmo dinheiro aparecia 2x. Para cada cobrança avulsa do Asaas
 * da venda, cancela (nunca apaga) UMA entrada do sistema de MESMO valor e
 * anota o motivo; a do Asaas passa a ser a entrada (parcela_numero = 0).
 * Entrada de valor diferente nunca é tocada (pode ser outra parte paga no
 * C6/espécie). Idempotente. Devolve quantas foram conciliadas.
 */
function finConciliarEntradaComAsaas(int $vendaId): int {
    try {
        $db = getDB();
        $st = $db->prepare("SELECT id, valor, asaas_payment_id FROM fin_lancamentos
            WHERE venda_id = ? AND origem = 'asaas' AND tipo = 'receita' AND COALESCE(parcela_numero, 0) = 0
              AND status != 'cancelado' ORDER BY id");
        $st->execute([$vendaId]);
        $asaas = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$asaas) return 0;
        $n = 0;
        foreach ($asaas as $a) {
            // Já conciliada antes (alguma entrada local cancelada citando esta cobrança)?
            $ja = $db->prepare("SELECT 1 FROM fin_lancamentos WHERE venda_id = ? AND COALESCE(origem,'') != 'asaas' AND parcela_numero = 0
                AND status = 'cancelado' AND observacoes LIKE ? LIMIT 1");
            $ja->execute([$vendaId, '%conciliada com o Asaas (' . $a['asaas_payment_id'] . ')%']);
            if ($ja->fetchColumn()) continue;
            $loc = $db->prepare("SELECT id FROM fin_lancamentos WHERE venda_id = ? AND COALESCE(origem,'') != 'asaas' AND tipo = 'receita'
                AND parcela_numero = 0 AND status != 'cancelado' AND ABS(valor - ?) < 0.01 ORDER BY id LIMIT 1");
            $loc->execute([$vendaId, (float)$a['valor']]);
            $idLocal = (int)$loc->fetchColumn();
            if (!$idLocal) continue;
            $nota = "\n[" . date('d/m/Y H:i') . "] Cancelada: entrada conciliada com o Asaas (" . $a['asaas_payment_id'] . ") — mesmo valor, não conta 2x.";
            $db->prepare("UPDATE fin_lancamentos SET status = 'cancelado', observacoes = COALESCE(observacoes,'') || ?, updated_at = datetime('now','localtime') WHERE id = ?")
               ->execute([$nota, $idLocal]);
            $db->prepare("UPDATE fin_lancamentos SET parcela_numero = 0 WHERE id = ? AND parcela_numero IS NULL")->execute([(int)$a['id']]);
            $db->prepare("INSERT INTO venda_historico (venda_id, etapa_anterior, etapa_nova, responsavel_id, observacao) VALUES (?, 'vendido', 'vendido', NULL, ?)")
               ->execute([$vendaId, 'Entrada de R$ ' . number_format((float)$a['valor'], 2, ',', '.') . ' conciliada com o Pix recebido no Asaas — a entrada repetida do sistema foi cancelada.']);
            $n++;
        }
        return $n;
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Cancela só as PARCELAS pendentes de uma venda (parcela_numero > 0),
 * nunca a entrada (parcela_numero = 0) — 06/10/2026, "aparecer botão de
 * gerar parcelamentos no assas depois que contrato tiver assinado": passo
 * 1 do fluxo novo "💳 Gerar cobrança real no Asaas" em admin/venda.php
 * (etapa já `vendido`, substitui o plano local — que já foi conferido
 * antes de assinar — por cobrança real do Asaas). Diferente de
 * finCancelarLancamentosPendentesVenda() (cancela TUDO, usada na devolução
 * de veículo/correção de parcelamento) — aqui a entrada continua
 * intocada de propósito, porque nunca passa por Asaas (mesmo racional do
 * docblock de asaasGerarCobrancaParceladaVenda()). Só cancela parcela
 * ainda LOCAL (`origem != 'asaas'`) — nunca mexe numa já convertida antes.
 * Parcela já marcada 'pago' manualmente também nunca é tocada (só
 * `status='pendente')`.
 */
function finCancelarParcelasPendentesVenda(int $vendaId): array {
    try {
        $db = getDB();
        $stmt = $db->prepare("
            SELECT id FROM fin_lancamentos
            WHERE venda_id = ? AND status = 'pendente' AND parcela_numero > 0 AND origem != 'asaas'
        ");
        $stmt->execute([$vendaId]);
        $pendentes = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$pendentes) return ['canceladas' => 0, 'ids' => []];

        $db->prepare("
            UPDATE fin_lancamentos SET status = 'cancelado', updated_at = datetime('now','localtime')
            WHERE venda_id = ? AND status = 'pendente' AND parcela_numero > 0 AND origem != 'asaas'
        ")->execute([$vendaId]);

        return ['canceladas' => count($pendentes), 'ids' => array_map('intval', array_column($pendentes, 'id'))];
    } catch (Throwable $e) {
        return ['canceladas' => 0, 'ids' => []];
    }
}

/** Volta pra 'pendente' parcelas canceladas por engano (só por id). */
function finReativarParcelasCanceladas(array $ids): void {
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) return;
    try {
        getDB()->prepare("UPDATE fin_lancamentos SET status = 'pendente', updated_at = datetime('now','localtime')
            WHERE status = 'cancelado' AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")")->execute($ids);
        if (function_exists('finRecalcularAtrasados')) finRecalcularAtrasados();
    } catch (Throwable $e) {}
}

function finGerarReceitaVendaAssinatura(int $vendaId, ?int $criadoPor, ?string $dataVenda = null): void {
    try {
        if (finContarLancamentosVenda($vendaId) > 0) return;
        // Locação (27/10/2026) nunca gera receita/comissão de VENDA — aluguel
        // não é preço de compra, lançamento fica manual em Financeiro.
        $tipoContratoFin = getDB()->prepare("SELECT tipo_contrato FROM vendas WHERE id = ?");
        $tipoContratoFin->execute([$vendaId]);
        if ($tipoContratoFin->fetchColumn() === 'locacao') return;

        $db = getDB();
        $stmt = $db->prepare("
            SELECT v.preco_venda, v.valor_pago_contratacao, v.prazo_quitacao_meses,
                   v.parcelamento_qtd_parcelas, v.parcelamento_valor_parcela,
                   v.parcelamento_primeira_parcela_data, v.parcelamento_periodicidade,
                   v.comprador_nome, v.comprador_cpf, v.comprador_telefone, v.comprador_email,
                   o.veiculo_marca, o.veiculo_modelo
            FROM vendas v
            LEFT JOIN oportunidades o ON o.id = v.oportunidade_id
            WHERE v.id = ?
        ");
        $stmt->execute([$vendaId]);
        $v = $stmt->fetch();
        if (!$v || !$v['preco_venda']) return;

        $valorEntrada = (float)($v['valor_pago_contratacao'] ?? 0);
        // 30/12/2026, "parcelamento não está gerando conforme contrato no
        // Asaas": usa SEMPRE os termos do contrato (qtd, valor da parcela,
        // 1ª data e periodicidade gravados no Quadro-Resumo) quando existem.
        // A conta antiga (preço − entrada ÷ prazo, dia 1º do mês seguinte)
        // só vale pra venda sem parcelamento definido.
        $periodicidade = ($v['parcelamento_periodicidade'] ?? '') ?: 'mensal';
        if ((int)$v['parcelamento_qtd_parcelas'] > 0 && (float)$v['parcelamento_valor_parcela'] > 0
            && !empty($v['parcelamento_primeira_parcela_data'])) {
            $numParcelas = (int)$v['parcelamento_qtd_parcelas'];
            $valorParcela = round((float)$v['parcelamento_valor_parcela'], 2);
            $primeiraParcela = (string)$v['parcelamento_primeira_parcela_data'];
        } else {
            $restante = (float)$v['preco_venda'] - $valorEntrada;
            $numParcelas = (int)($v['prazo_quitacao_meses'] ?? 0);
            if ($restante <= 0 || $numParcelas < 1) return;
            $valorParcela = round($restante / $numParcelas, 2);
            $primeiraParcela = $dataVenda
                ? date('Y-m-d', strtotime('first day of next month', strtotime($dataVenda)))
                : date('Y-m-d', strtotime('first day of next month'));
        }
        $categoriaParcelaId = $db->query("SELECT id FROM fin_categorias WHERE nome = 'Venda de veículo — parcela'")->fetchColumn();
        $categoriaEntradaId = $db->query("SELECT id FROM fin_categorias WHERE nome = 'Venda de veículo — entrada'")->fetchColumn();
        $veiculo = trim(($v['veiculo_marca'] ?? '') . ' ' . ($v['veiculo_modelo'] ?? '')) ?: 'veículo';

        // 01/01/2027, "prévia das cobranças antes de gerar no Asaas" /
        // "Manualmente": nunca gera no Asaas sozinho ao assinar — o plano fica
        // local e alguém confere na prévia (admin/venda.php) antes de lançar lá.
        {
            $r = finGerarPlanoParcelamentoVenda(
                $vendaId, $valorEntrada, $numParcelas, $valorParcela, $primeiraParcela,
                $categoriaParcelaId ?: null, (string)($v['comprador_nome'] ?? ''), (int)$criadoPor,
                $categoriaEntradaId ?: null, $dataVenda, $periodicidade
            );
            // 08/10/2026, REVERTIDO no mesmo dia — ver CLAUDE.md ("Entrada
            // da venda nasce SEMPRE 'pendente'..."). Chegou a ficar
            // 'pago' direto no gatilho em tempo real por algumas horas
            // (commit f40ae6f), mas o usuário confirmou via pergunta
            // direta que quer o INVERSO: entrada sempre 'pendente', como
            // qualquer lançamento, mesmo sabendo que já caiu no C6 — só
            // confirma 'pago' depois, na conciliação manual contra o
            // extrato bancário (sem automação que assuma dinheiro
            // recebido só porque o CRM mudou de etapa). Só o caso
            // RETROATIVO ($dataVenda explícito, scripts de backfill)
            // continua marcando 'pago' — comportamento original, nunca
            // alterado por esse vai-e-volta, porque ali o dinheiro de uma
            // venda já concluída há meses é fato consumado, não uma
            // promessa recém-feita. Nunca afeta o botão MANUAL de preview
            // em admin/venda.php (chama `finGerarPlanoParcelamentoVenda()`
            // direto, sem passar por aqui). Parcelas seguem 'pendente' —
            // vencem no futuro, status individual de cada uma só o
            // financeiro confirma (regra #3, nunca chuta pagamento que
            // ainda não aconteceu).
            if ($dataVenda && $valorEntrada > 0 && ($r['ok'] ?? false)) {
                $db->prepare("
                    UPDATE fin_lancamentos SET status = 'pago', data_pagamento = ?
                    WHERE venda_id = ? AND parcela_numero = 0 AND origem = 'parcelamento_venda'
                ")->execute([$dataVenda, $vendaId]);
            }
        }
    } catch (Throwable $e) {
        // best-effort — nunca pode travar a transição de etapa da venda
    }
}

/**
 * Comissão AUTOMÁTICA do vendedor ao fechar uma VENDA — 24/09/2026,
 * pedido direto: "na venda pagamos 5 por cento do valor da entrada".
 * Espelha finRegistrarComissaoCompraFechada() (compra), mas SEM faixas —
 * taxa fixa de 5% sobre `valor_pago_contratacao` (a "entrada" da venda,
 * mesmo campo que `finGerarReceitaVendaAssinatura()` logo acima já usa) —
 * o pedido só mencionou a entrada, nunca as parcelas do saldo financiado,
 * então a comissão nunca incide sobre elas.
 *
 * Chamada de dentro de `mudarEtapaVenda()` (`includes/vendas.php`), na
 * mesma transição pra `'vendido'` que já chama
 * `finGerarReceitaVendaAssinatura()`. NUNCA confia no parâmetro
 * `$responsavelId` de `mudarEtapaVenda()` pra saber quem é o vendedor —
 * o gatilho real em produção (`zapsignSincronizarContrato()`, quando a
 * ZapSign confirma a assinatura) chama `mudarEtapaVenda(..., null, ...)`
 * — o vendedor de verdade é sempre lido de `vendas.responsavel_id`.
 *
 * Best-effort e idempotente por `venda_id`+`origem`, mesmo padrão de
 * sempre. Nunca gera sem `valor_pago_contratacao > 0`, nem sem o
 * vendedor responsável ter um colaborador ATIVO cadastrado em
 * `fin_colaboradores` — mesmas 2 travas do lado de compra, nunca chuta
 * (regra #3).
 *
 * $dataVenda (novo, 24/09/2026) — mesmo racional de $dataCompra em
 * finRegistrarComissaoCompraFechada(): opcional, null cai em
 * date('now','localtime') (gatilho em tempo real via mudarEtapaVenda()).
 * Passado explícito só por install/gerar_lancamentos_vendas_retroativos.php,
 * pra nunca datar comissão de venda antiga como se fosse de hoje.
 */
/**
 * Entrada recebida NO ATO da venda — base da comissão do vendedor (04/11/2026,
 * "comissão da entrada sempre do valor que recebe no ato — se entra 20 e o
 * cliente só dá 15, os 5 parcelados, comissão sempre dos 15"). Soma só as
 * partes da entrada (venda_entrada_partes) com data até a data da venda
 * (assinatura) ou sem data; parte com data depois disso é entrada
 * parcelada e não entra. Se nenhuma parte cair nessa regra, vale a 1ª parte
 * (a do ato). Venda sem partes cadastradas usa valor_pago_contratacao.
 */
function finEntradaNoAtoVenda(int $vendaId, ?string $dataRef = null): float {
    $db = getDB();
    $st = $db->prepare("SELECT valor_pago_contratacao, data_venda FROM vendas WHERE id = ?");
    $st->execute([$vendaId]);
    $v = $st->fetch();
    if (!$v) return 0.0;
    $st = $db->prepare("SELECT valor, data_prevista FROM venda_entrada_partes WHERE venda_id = ? AND valor > 0 ORDER BY COALESCE(NULLIF(data_prevista,''),'0000-00-00'), parte_numero");
    $st->execute([$vendaId]);
    $partes = $st->fetchAll();
    if (!$partes) return (float)($v['valor_pago_contratacao'] ?? 0);
    $ref = substr((string)($dataRef ?: ($v['data_venda'] ?: date('Y-m-d'))), 0, 10);
    $soma = 0.0;
    foreach ($partes as $pt) {
        $d = (string)($pt['data_prevista'] ?? '');
        if ($d === '' || substr($d, 0, 10) <= $ref) $soma += (float)$pt['valor'];
    }
    return round($soma > 0 ? $soma : (float)$partes[0]['valor'], 2);
}

/**
 * Comissão do vendedor = 5% da ENTRADA QUE ENTRA NO SISTEMA (07/11/2026,
 * "entrada tem que ser lançada no sistema / para aprovação / valor que entra
 * no sistema"). Substitui a regra "entrada no ato" (04/11): a base agora é a
 * soma dos lançamentos de ENTRADA da venda já marcados como PAGOS no
 * Financeiro (origem 'parcelamento_venda', parcela_numero=0) — entrada que
 * ainda não foi lançada/conferida não gera nada. Gera a DIFERENÇA entre o
 * devido (5% do pago) e o que já existe de comissão dessa venda (não
 * cancelada), então cada parte paga vira 1 comissão nova e nada duplica —
 * inclusive com comissão antiga já lançada pela regra anterior. Nasce
 * 'pendente' = AGUARDANDO APROVAÇÃO: quem aprova é o financeiro/super admin
 * marcando como pago em Financeiro → Lançamentos. Idempotente; chamada ao
 * virar 'vendido', ao marcar qualquer lançamento da venda como pago e pelo
 * cron de sincronização. $dataVenda é ignorado (mantido pros callers antigos).
 */
function finRegistrarComissaoVendaFechada(int $vendaId, ?string $dataVenda = null): void {
    try {
        $db = getDB();
        $st = $db->prepare("
            SELECT v.responsavel_id, v.comprador_nome, v.tipo_contrato, v.etapa,
                   o.veiculo_marca, o.veiculo_modelo
            FROM vendas v LEFT JOIN oportunidades o ON o.id = v.oportunidade_id
            WHERE v.id = ?
        ");
        $st->execute([$vendaId]);
        $v = $st->fetch();
        // Locação (27/10/2026) nunca gera comissão de venda; venda cancelada também não.
        if (!$v || ($v['tipo_contrato'] ?? 'venda') === 'locacao' || $v['etapa'] === 'cancelada') return;
        $vendedorId = $v['responsavel_id'] ? (int)$v['responsavel_id'] : null;
        if (!$vendedorId) return;
        $stmtColab = $db->prepare("SELECT id FROM fin_colaboradores WHERE usuario_id = ? AND status = 'ativo'");
        $stmtColab->execute([$vendedorId]);
        $colaboradorId = $stmtColab->fetchColumn();
        if (!$colaboradorId) return;

        $st = $db->prepare("SELECT COALESCE(SUM(valor),0) FROM fin_lancamentos
                            WHERE venda_id = ? AND origem = 'parcelamento_venda' AND parcela_numero = 0 AND status = 'pago'");
        $st->execute([$vendaId]);
        $entradaPaga = (float)$st->fetchColumn();
        if ($entradaPaga <= 0) return;

        $st = $db->prepare("SELECT COALESCE(SUM(valor),0) FROM fin_lancamentos
                            WHERE venda_id = ? AND origem = 'comissao_venda' AND status != 'cancelado'");
        $st->execute([$vendaId]);
        $jaLancada = (float)$st->fetchColumn();

        $devida = round($entradaPaga * 5 / 100, 2);
        $diferenca = round($devida - $jaLancada, 2);
        if ($diferenca < 0.01) return;

        $categoriaId = $db->query("SELECT id FROM fin_categorias WHERE nome = 'Comissão de consultor/vendedor'")->fetchColumn();
        $veiculo = trim(($v['veiculo_marca'] ?? '') . ' ' . ($v['veiculo_modelo'] ?? '')) ?: 'veículo';
        $descricao = sprintf(
            'Comissão de venda — %s — comprador %s (venda #%d) — 5%% da entrada já paga (R$ %s) — aguardando aprovação',
            $veiculo, $v['comprador_nome'] ?: '—', $vendaId, number_format($entradaPaga, 2, ',', '.')
        );
        $hoje = date('Y-m-d');
        $db->prepare("
            INSERT INTO fin_lancamentos
                (tipo, categoria_id, descricao, valor, data_vencimento, status, venda_id, funcionario_id, origem, created_by)
            VALUES ('despesa', ?, ?, ?, ?, 'pendente', ?, ?, 'comissao_venda', ?)
        ")->execute([$categoriaId ?: null, $descricao, $diferenca, $hoje, $vendaId, $colaboradorId, $vendedorId]);
    } catch (Throwable $e) {
        // best-effort — nunca pode travar a transição de etapa nem a baixa do lançamento
    }
}

/** Varredura (cron): vendas recentes com entrada paga e comissão ainda não lançada. */
function finSincronizarComissoesVendas(): int {
    $ids = getDB()->query("
        SELECT DISTINCT venda_id FROM fin_lancamentos
        WHERE venda_id IS NOT NULL AND origem = 'parcelamento_venda' AND parcela_numero = 0
          AND status = 'pago' AND COALESCE(data_pagamento, '') >= '2026-11-01'
    ")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $vid) finRegistrarComissaoVendaFechada((int)$vid);
    return count($ids);
}

/**
 * Despesa automática de "tráfego pago" — 06/10/2026, "Fazer lançamento
 * com tráfego pago custo no financeiro" (confirmado automatizar, não
 * manual): 1 lançamento por CONTA de anúncio por DIA, sincronizado
 * sempre que `metaAdsSincronizarConta()` roda de verdade (cron de 3h
 * `cron/meta_insights.php` OU o botão manual "🔄 Sincronizar agora" de
 * `admin/relatorio_cpl.php` — os dois chamam a mesma função, então os
 * dois disparam isso igual). Até aqui o gasto real do Meta Ads só
 * aparecia no relatório de CPL (`admin/relatorio_cpl.php`), nunca no
 * DRE/Extrato/dashboard do módulo financeiro.
 *
 * UPSERT manual por `(meta_ads_conta_id, meta_ads_data)` — nunca via
 * `ON CONFLICT` contra o índice único PARCIAL (`WHERE meta_ads_conta_id
 * IS NOT NULL`), que exigiria repetir essa mesma cláusula `WHERE` no
 * `ON CONFLICT` pra casar com o índice e nunca foi validado nesse
 * projeto — mesmo padrão de SELECT-então-INSERT/UPDATE já usado no
 * resto deste arquivo (ex: `finRegistrarComissaoVendaFechada()` acima).
 * SEMPRE atualiza pro total mais recente (nunca soma em cima do
 * anterior) — a Meta ajusta gasto retroativamente e o cron sempre
 * reprocessa hoje + últimos 3 dias, então o mesmo dia pode chegar aqui
 * várias vezes com o valor final diferente de antes. Categoria
 * "Marketing" (já seedada, `grupo_dre='marketing'`). Nasce `status='pago'`
 * — é gasto já cobrado pela própria Meta, nunca uma previsão/pendente.
 */
function finRegistrarDespesaTrafegoPago(string $contaId, string $data, float $valor): void {
    if ($contaId === '' || $data === '' || $valor <= 0) return;
    try {
        $db = getDB();
        $categoriaId = $db->query("SELECT id FROM fin_categorias WHERE nome = 'Marketing'")->fetchColumn();
        $descricao = 'Tráfego pago (Meta Ads) — conta ' . $contaId . ' — ' . date('d/m/Y', strtotime($data));

        $existente = $db->prepare("SELECT id FROM fin_lancamentos WHERE meta_ads_conta_id = ? AND meta_ads_data = ?");
        $existente->execute([$contaId, $data]);
        $idExistente = $existente->fetchColumn();

        if ($idExistente) {
            $db->prepare("
                UPDATE fin_lancamentos SET valor = ?, descricao = ?, categoria_id = ?, updated_at = datetime('now','localtime')
                WHERE id = ?
            ")->execute([$valor, $descricao, $categoriaId ?: null, $idExistente]);
        } else {
            $db->prepare("
                INSERT INTO fin_lancamentos
                    (tipo, categoria_id, descricao, valor, natureza, data_vencimento, data_pagamento, status,
                     meta_ads_conta_id, meta_ads_data, origem)
                VALUES ('despesa', ?, ?, ?, 'variavel', ?, ?, 'pago', ?, ?, 'trafego_pago')
            ")->execute([$categoriaId ?: null, $descricao, $valor, $data, $data, $contaId, $data]);
        }
    } catch (Throwable $e) {
        // best-effort — nunca pode travar a sincronização do gasto do Meta Ads
    }
}

/**
 * Gera automaticamente a próxima ocorrência mensal de toda despesa FIXA
 * (`natureza='fixa'`) que ainda não tenha um lançamento pro mês corrente —
 * 19/09/2026, pedido direto: "todas despesas fixas pode lançar todo mês
 * automático". "Fixa" já é o sinal de que a despesa se repete todo mês
 * (aluguel, salário, assinatura — o campo Natureza já distingue isso de
 * "Variável" na tela de lançamentos), então o gatilho é só
 * `natureza='fixa'`, sem precisar também marcar o checkbox "Recorrente"
 * (esse continua existindo pra outros casos — receita recorrente,
 * intervalo quinzenal/anual — mas fica inerte pra este fluxo específico,
 * que é só mensal por definição de "fixa").
 *
 * Cada despesa fixa forma uma CADEIA de lançamentos ligados por
 * `recorrencia_origem_id` (sempre apontando pro id do lançamento ORIGINAL
 * da série, nunca pro anterior — assim qualquer membro da cadeia resolve
 * pra raiz numa consulta só, sem precisar seguir ponteiro por ponteiro).
 * Pra cada cadeia: se já existe algum lançamento com vencimento no mês
 * corrente, não faz nada (idempotente — seguro rodar o cron quantas vezes
 * quiser no mesmo mês, nunca duplica); senão, copia os dados do
 * lançamento MAIS RECENTE da cadeia (categoria, valor, fornecedor, forma
 * de pagamento etc — reflete um reajuste de valor feito à mão na última
 * ocorrência, nunca trava no valor original da 1ª vez) pro mês corrente,
 * no mesmo dia do mês (ajustado se o mês corrente não tiver esse dia, ex:
 * dia 31 vira dia 30 em abril), sempre como 'pendente', sem copiar
 * comprovante/anexo do mês anterior (é de outro pagamento).
 *
 * Escape hatch sem precisar de campo novo: marcar o ÚLTIMO lançamento de
 * uma cadeia como `status='cancelado'` (status já existente, "assinatura
 * cancelada esse mês") interrompe a geração do mês seguinte pra aquela
 * série — sem isso, uma despesa fixa continuaria gerando pra sempre até
 * alguém apagar manualmente todo mês.
 *
 * Nunca lança (best-effort) — quem chama (cron/lancamentos_fixos.php)
 * decide o que fazer com o resultado.
 */
function finGerarDespesasFixasDoMes(): array {
    $db = getDB();

    try {
        $todas = $db->query("
            SELECT * FROM fin_lancamentos WHERE tipo = 'despesa' AND natureza = 'fixa'
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return ['criadas' => 0, 'puladas' => 0, 'erros' => [$e->getMessage()]];
    }

    // Agrupa por cadeia — raiz é recorrencia_origem_id, ou o próprio id
    // quando é a 1ª ocorrência da série (recorrencia_origem_id ainda NULL).
    $cadeias = [];
    foreach ($todas as $l) {
        $raiz = (int)($l['recorrencia_origem_id'] ?: $l['id']);
        $cadeias[$raiz][] = $l;
    }

    $mesAlvo = date('Y-m');
    $ultimoDiaMesAlvo = (int)date('t', strtotime($mesAlvo . '-01'));

    $criadas = 0;
    $puladas = 0;
    $erros = [];

    foreach ($cadeias as $raizId => $membros) {
        $jaTemNoMes = false;
        $maisRecente = null;
        foreach ($membros as $m) {
            if (!$m['data_vencimento']) continue;
            if (substr($m['data_vencimento'], 0, 7) === $mesAlvo) $jaTemNoMes = true;
            if ($maisRecente === null || $m['data_vencimento'] > $maisRecente['data_vencimento']) {
                $maisRecente = $m;
            }
        }

        // Sem vencimento em nenhum membro (nunca deveria acontecer — campo
        // opcional, mas sem ele não dá pra calcular "mês seguinte"), série
        // já cancelada, mês alvo não é estritamente posterior ao último
        // lançamento, ou valor inválido: pula, sem gerar nada.
        if (
            $jaTemNoMes || !$maisRecente
            || $maisRecente['status'] === 'cancelado'
            || substr($maisRecente['data_vencimento'], 0, 7) >= $mesAlvo
            || (float)$maisRecente['valor'] <= 0
        ) {
            $puladas++;
            continue;
        }

        $diaOriginal = (int)date('d', strtotime($maisRecente['data_vencimento']));
        $diaAlvo = min($diaOriginal, $ultimoDiaMesAlvo);
        $novoVencimento = sprintf('%s-%02d', $mesAlvo, $diaAlvo);

        try {
            $db->prepare("
                INSERT INTO fin_lancamentos
                    (tipo, categoria_id, descricao, valor, natureza, data_vencimento, status,
                     cliente_id, cliente_nome_manual, oportunidade_id, venda_id, funcionario_id,
                     fornecedor_id, forma_pagamento, recorrente, recorrencia_intervalo,
                     recorrencia_origem_id, origem)
                VALUES ('despesa', ?, ?, ?, 'fixa', ?, 'pendente', ?, ?, ?, ?, ?, ?, ?, 1, 'mensal', ?, 'recorrencia_fixa')
            ")->execute([
                $maisRecente['categoria_id'], $maisRecente['descricao'], $maisRecente['valor'], $novoVencimento,
                $maisRecente['cliente_id'], $maisRecente['cliente_nome_manual'], $maisRecente['oportunidade_id'],
                $maisRecente['venda_id'], $maisRecente['funcionario_id'], $maisRecente['fornecedor_id'],
                $maisRecente['forma_pagamento'], $raizId,
            ]);
            $criadas++;
        } catch (Throwable $e) {
            $erros[] = "cadeia #{$raizId}: {$e->getMessage()}";
        }
    }

    return ['criadas' => $criadas, 'puladas' => $puladas, 'erros' => $erros];
}

/**
 * 29/11/2026 — vendas já assinadas com parcela ainda só no sistema (o
 * cliente não recebe boleto até "💳 Gerar cobrança real no Asaas" na venda).
 * Fonte única do card no Financeiro, no dashboard de Vendas e no dashboard
 * principal (admin/_card_vendas_sem_asaas.php) e do aviso
 * notificarVendaSemCobrancaAsaas(). $responsavelId = só a carteira dele.
 */
function listarVendasSemCobrancaAsaas(?int $responsavelId = null, ?int $vendaId = null): array {
    // Só quando TODOS assinaram: contrato de venda com status 'assinado' (a
    // ZapSign só fecha o status quando o último signatário assina).
    $where = ["v.etapa = 'vendido'", "COALESCE(v.tipo_contrato, 'venda') != 'locacao'",
        "EXISTS (SELECT 1 FROM contratos cs WHERE cs.venda_id = v.id AND cs.tipo = 'venda' AND cs.status = 'assinado')"];
    $params = [];
    if ($responsavelId !== null) { $where[] = 'v.responsavel_id = ?'; $params[] = $responsavelId; }
    if ($vendaId !== null) { $where[] = 'v.id = ?'; $params[] = $vendaId; }
    $st = getDB()->prepare("
        SELECT v.id, v.comprador_nome, v.data_venda, o.veiculo_marca, o.veiculo_modelo, o.veiculo_placa,
               COUNT(l.id) AS qtd, COALESCE(SUM(l.valor), 0) AS total, MIN(l.data_vencimento) AS prox_venc,
               -- 29/11/2026 (não duplicar): cliente (mesmo CPF) já tem cobrança
               -- importada do Asaas que não é de outra venda → conferir, não gerar.
               EXISTS (
                   SELECT 1 FROM fin_lancamentos la JOIN fin_asaas_clientes ac ON ac.asaas_id = la.asaas_customer_id
                   WHERE la.origem = 'asaas' AND la.status != 'cancelado' AND (la.venda_id IS NULL OR (la.venda_id = v.id AND la.parcela_numero > 0))
                     AND REPLACE(REPLACE(REPLACE(COALESCE(v.comprador_cpf, ''), '.', ''), '-', ''), '/', '') != ''
                     AND REPLACE(REPLACE(REPLACE(REPLACE(ac.cpf_cnpj, '.', ''), '-', ''), '/', ''), ' ', '')
                         = REPLACE(REPLACE(REPLACE(REPLACE(v.comprador_cpf, '.', ''), '-', ''), '/', ''), ' ', '')
               ) AS ja_tem_asaas
        FROM vendas v
        JOIN fin_lancamentos l ON l.venda_id = v.id AND l.parcela_numero > 0
             AND COALESCE(l.origem, '') != 'asaas' AND l.status IN ('pendente', 'atrasado')
        LEFT JOIN oportunidades o ON o.id = v.oportunidade_id
        WHERE " . implode(' AND ', $where) . "
        GROUP BY v.id
        ORDER BY prox_venc ASC, v.id ASC
    ");
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * 01/01/2027 — plano semanal que parou no meio (asaasGerarCobrancasSemanaisVenda):
 * número da próxima parcela a criar no Asaas, quando já existe parte lá E as
 * seguintes ainda estão pendentes só no sistema. 0 = não é continuação.
 */
function asaasSemanalContinuarDe(int $vendaId): int {
    $db = getDB();
    $st = $db->prepare("SELECT MAX(parcela_numero) FROM fin_lancamentos WHERE venda_id = ? AND origem = 'asaas' AND status != 'cancelado' AND parcela_numero > 0");
    $st->execute([$vendaId]);
    $max = (int)$st->fetchColumn();
    if ($max < 1) return 0;
    $st = $db->prepare("SELECT COUNT(*) FROM fin_lancamentos WHERE venda_id = ? AND origem != 'asaas' AND status IN ('pendente','atrasado') AND parcela_numero > ?");
    $st->execute([$vendaId, $max]);
    return (int)$st->fetchColumn() > 0 ? $max + 1 : 0;
}

/**
 * 29/11/2026 — núcleo do "💳 Gerar cobrança real no Asaas" (antes só dentro
 * de admin/venda.php), compartilhado com a geração AUTOMÁTICA quando todos
 * assinam. Cancela só as parcelas locais pendentes (nunca a entrada) e
 * recria no Asaas com os termos já salvos na venda. Travas contra duplicar:
 * lock por venda, venda que já tem parcela no Asaas, e cliente (mesmo CPF)
 * com cobrança no Asaas que não é de outra venda — essa só passa com
 * $forcar. Devolve ['ok','criadas','erro','existentes' (bool)].
 */
function asaasConverterParcelamentoLocalVenda(int $vendaId, bool $forcar = false): array {
    $db = getDB();
    $st = $db->prepare("SELECT v.*, o.veiculo_marca, o.veiculo_modelo FROM vendas v LEFT JOIN oportunidades o ON o.id = v.oportunidade_id WHERE v.id = ?");
    $st->execute([$vendaId]);
    $v = $st->fetch(PDO::FETCH_ASSOC);
    $falha = fn(string $e, bool $ex = false) => ['ok' => false, 'criadas' => 0, 'erro' => $e, 'existentes' => $ex];
    if (!$v) return $falha('Venda não encontrada.');
    if ($v['etapa'] !== 'vendido') return $falha('Só dá pra gerar cobrança real no Asaas depois do contrato assinado.');
    if (!asaasConfigured()) return $falha('Chave da API Asaas não configurada em Configurações.');
    if (!$v['parcelamento_qtd_parcelas'] || !$v['parcelamento_valor_parcela'] || !$v['parcelamento_primeira_parcela_data']) {
        return $falha('Nenhum plano de parcelamento local pra converter — gere um acima primeiro.');
    }
    $semanal = ($v['parcelamento_periodicidade'] ?: 'mensal') === 'semanal';
    $customerId = asaasCriarClienteSeNecessario((string)$v['comprador_nome'], (string)$v['comprador_cpf'], (string)$v['comprador_telefone'], (string)$v['comprador_email']);
    if (!$customerId) return $falha('Não foi possível criar/localizar o cliente no Asaas — confira os dados do comprador (nome/CPF) e a chave da API.');

    // 30/11/2026 (venda #127): se a pasta storage/cache não tem permissão de
    // escrita pro PHP (criada pelo root no deploy), o fopen falhava e a tela
    // dizia "já está sendo gerada" sem ninguém gerando. Agora tenta a pasta
    // temporária do sistema e, se nem ela abrir, segue sem a trava de arquivo
    // (a checagem "venda já tem parcela no Asaas" logo abaixo continua valendo).
    // A mensagem de "já está sendo gerada" só aparece quando há de fato outro
    // pedido em andamento (flock ocupado).
    $lockDir = __DIR__ . '/../storage/cache';
    if (!is_dir($lockDir)) @mkdir($lockDir, 0775, true);
    $lockNome = '/asaas_venda_' . $vendaId . '.lock';
    $lock = @fopen($lockDir . $lockNome, 'c') ?: @fopen(sys_get_temp_dir() . '/fastcar' . ltrim($lockNome, '/'), 'c');
    if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
        @fclose($lock);
        return $falha('Essa cobrança já está sendo gerada (clique duplo ou outra pessoa) — aguarde 1 minuto e recarregue a página.');
    }
    try {
        $inicioSemanal = $semanal ? asaasSemanalContinuarDe($vendaId) : 0;
        $ja = $db->prepare("SELECT COUNT(*) FROM fin_lancamentos WHERE venda_id = ? AND origem = 'asaas' AND status != 'cancelado' AND parcela_numero > 0");
        $ja->execute([$vendaId]);
        if ((int)$ja->fetchColumn() > 0 && $inicioSemanal <= 1) return $falha('Essa venda já tem a cobrança gerada no Asaas — nada foi criado de novo.');
        $existentes = ($forcar || $inicioSemanal > 1) ? [] : asaasCobrancasExistentesDoCliente($customerId, $vendaId);
        if ($existentes) {
            $soma = array_sum(array_column($existentes, 'valor'));
            return $falha('Esse cliente já tem ' . count($existentes) . ' cobrança(s) no Asaas (R$ ' . number_format($soma, 2, ',', '.')
                . ') que não estão ligadas a outra venda — provavelmente já foi gerado direto no Asaas. Nada foi criado. '
                . 'Confira em Financeiro → Asaas; se for mesmo outra cobrança, marque "gerar mesmo assim" e tente de novo.', true);
        }
        if ($inicioSemanal > 1) {
            // Continuar semanal que parou no meio: cancela só as locais que faltam.
            $cs = $db->prepare("SELECT id FROM fin_lancamentos WHERE venda_id = ? AND status = 'pendente' AND parcela_numero >= ? AND origem != 'asaas'");
            $cs->execute([$vendaId, $inicioSemanal]);
            $idsC = array_map('intval', array_column($cs->fetchAll(PDO::FETCH_ASSOC), 'id'));
            if ($idsC) $db->prepare("UPDATE fin_lancamentos SET status = 'cancelado', updated_at = datetime('now','localtime') WHERE id IN (" . implode(',', array_fill(0, count($idsC), '?')) . ")")->execute($idsC);
            $canc = ['canceladas' => count($idsC), 'ids' => $idsC];
        } else {
            $canc = finCancelarParcelasPendentesVenda($vendaId);
        }
        $descVenda = "Venda #{$vendaId} — " . trim((string)$v['veiculo_marca'] . ' ' . $v['veiculo_modelo']);
        if ($semanal) {
            // 01/01/2027 — semanal: 1 cobrança por parcela (asaasGerarCobrancasSemanaisVenda).
            $r = asaasGerarCobrancasSemanaisVenda($vendaId, $customerId, (float)$v['parcelamento_valor_parcela'], (int)$v['parcelamento_qtd_parcelas'],
                (string)$v['parcelamento_primeira_parcela_data'], $descVenda, max(1, $inicioSemanal));
            if (!$r['ok'] && (int)$r['criadas'] > 0) {
                // Parou no meio: as que já saíram ficam no Asaas; volta pra
                // 'pendente' só as parcelas locais que ainda não foram criadas lá.
                $ids = array_map('intval', $canc['ids'] ?? []);
                if ($ids) {
                    $q = $db->prepare("SELECT id FROM fin_lancamentos WHERE parcela_numero > ? AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
                    $q->execute(array_merge([max(1, $inicioSemanal) - 1 + (int)$r['criadas']], $ids));
                    finReativarParcelasCanceladas(array_column($q->fetchAll(PDO::FETCH_ASSOC), 'id'));
                }
                return $falha("Criadas {$r['criadas']} cobrança(s) no Asaas agora. {$r['erro']} — as parcelas que faltaram continuam só no sistema; clique de novo em \"Ver prévia\" pra continuar de onde parou.");
            }
        } else {
            $r = asaasGerarCobrancaParceladaVenda($vendaId, $customerId, (float)$v['parcelamento_valor_parcela'], (int)$v['parcelamento_qtd_parcelas'],
                (string)$v['parcelamento_primeira_parcela_data'], $descVenda);
        }
        if (!$r['ok']) {
            // 30/11/2026 (venda #127): o Asaas recusou depois das parcelas locais
            // já canceladas — a venda ficava sem parcela nenhuma. Devolve as
            // mesmas parcelas pra 'pendente'.
            finReativarParcelasCanceladas($canc['ids'] ?? []);
            return $falha('Falha ao gerar cobrança no Asaas: ' . $r['erro'] . ' — as parcelas do sistema foram mantidas.');
        }
        return ['ok' => true, 'criadas' => (int)$r['criadas'], 'erro' => '', 'existentes' => false];
    } finally {
        if ($lock) { @flock($lock, LOCK_UN); @fclose($lock); }
    }
}

/**
 * 01/01/2027, "prévia das cobranças antes de gerar no Asaas" — monta, SÓ
 * LENDO (nunca cria cliente nem cobrança), o que vai pro Asaas: comprador
 * (nome, CPF válido, se já existe cadastro lá, cobranças soltas desse CPF),
 * termos do contrato (Quadro-Resumo = vendas.parcelamento_*) × o que vai ser
 * enviado × parcelas locais de hoje, e a lista das parcelas. $override
 * (qtd/valor/data) vem do formulário de refazer/nova data. 'bloqueios' não
 * vazio = não deixa confirmar. 'soltas' > 0 = precisa marcar "gerar mesmo assim".
 */
function asaasPreviaCobrancaVenda(int $vendaId, ?array $override = null): array {
    require_once __DIR__ . '/extracao_local.php';
    $db = getDB();
    $st = $db->prepare("SELECT v.*, o.veiculo_marca, o.veiculo_modelo, o.veiculo_placa FROM vendas v LEFT JOIN oportunidades o ON o.id = v.oportunidade_id WHERE v.id = ?");
    $st->execute([$vendaId]);
    $v = $st->fetch(PDO::FETCH_ASSOC);
    if (!$v) return ['ok' => false, 'erro' => 'Venda não encontrada.'];
    $b = []; $a = [];
    $contrato = [
        'qtd' => (int)$v['parcelamento_qtd_parcelas'],
        'valor' => round((float)$v['parcelamento_valor_parcela'], 2),
        'data' => (string)($v['parcelamento_primeira_parcela_data'] ?? ''),
        'periodicidade' => ($v['parcelamento_periodicidade'] ?? '') ?: 'mensal',
    ];
    $envio = $contrato;
    if ($override) {
        $envio['qtd'] = (int)($override['qtd'] ?? 0);
        $envio['valor'] = round((float)($override['valor'] ?? 0), 2);
        $envio['data'] = (string)($override['data'] ?? '');
    }
    if ($v['etapa'] !== 'vendido') $b[] = 'O contrato ainda não foi assinado por todos — só dá pra gerar no Asaas depois.';
    if (!asaasConfigured()) $b[] = 'Chave da API Asaas não configurada em Configurações.';
    if ($envio['qtd'] < 1 || $envio['valor'] <= 0) $b[] = 'Falta o número de parcelas ou o valor de cada uma.';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $envio['data'])) $b[] = 'Falta a data da 1ª parcela.';
    elseif ($envio['data'] < date('Y-m-d') && ($envio['periodicidade'] !== 'semanal' || asaasSemanalContinuarDe($vendaId) <= 1)) $b[] = 'A 1ª parcela (' . date('d/m/Y', strtotime($envio['data'])) . ') já passou — o Asaas não aceita data no passado. Escolha uma data nova.';

    $nome = trim((string)$v['comprador_nome']);
    $doc = preg_replace('/\D/', '', (string)$v['comprador_cpf']);
    $docOk = strlen($doc) === 11 ? extracaoLocalCpfValido($doc) : strlen($doc) === 14;
    if ($nome === '') $b[] = 'Falta o nome do comprador.';
    if ($doc === '') $b[] = 'Falta o CPF do comprador — o Asaas não cobra sem CPF/CNPJ.';
    elseif (!$docOk) $b[] = 'O CPF do comprador parece errado (dígito verificador não bate). Corrija no card do comprador.';

    $continuar = (!$override && $envio['periodicidade'] === 'semanal') ? asaasSemanalContinuarDe($vendaId) : 0;
    $ja = $db->prepare("SELECT COUNT(*) FROM fin_lancamentos WHERE venda_id = ? AND origem = 'asaas' AND status != 'cancelado' AND parcela_numero > 0");
    $ja->execute([$vendaId]);
    if ((int)$ja->fetchColumn() > 0 && $continuar <= 1) $b[] = 'Essa venda já tem parcelas no Asaas — não dá pra gerar de novo.';
    if ($continuar > 1) $a[] = 'As parcelas 1 a ' . ($continuar - 1) . ' já estão no Asaas — vão ser criadas só as que faltam (da ' . $continuar . 'ª em diante).';

    if ($envio['qtd'] !== $contrato['qtd'] || abs($envio['valor'] - $contrato['valor']) > 0.009) {
        $a[] = 'Os números que vão pro Asaas são diferentes do contrato assinado (' . $contrato['qtd'] . 'x de R$ '
            . number_format($contrato['valor'], 2, ',', '.') . ') — confira se foi combinado assim com o cliente.';
    }
    if ($envio['data'] !== '' && $contrato['data'] !== '' && $envio['data'] !== $contrato['data']) {
        $a[] = 'A 1ª parcela no Asaas (' . date('d/m/Y', strtotime($envio['data'])) . ') é diferente da do contrato ('
            . date('d/m/Y', strtotime($contrato['data'])) . ').';
    }
    $loc = $db->prepare("SELECT COUNT(*) AS qtd, MIN(valor) AS vmin, MAX(valor) AS vmax, MIN(data_vencimento) AS d1
        FROM fin_lancamentos WHERE venda_id = ? AND parcela_numero > 0 AND origem != 'asaas' AND status IN ('pendente','atrasado')");
    $loc->execute([$vendaId]);
    $local = $loc->fetch(PDO::FETCH_ASSOC) ?: ['qtd' => 0];
    $local['qtd'] = (int)$local['qtd'];
    $qtdEsperadaLocal = $continuar > 1 ? $envio['qtd'] - $continuar + 1 : $envio['qtd'];
    if ($local['qtd'] > 0 && ($local['qtd'] !== $qtdEsperadaLocal || abs((float)$local['vmax'] - $envio['valor']) > 0.009 || abs((float)$local['vmin'] - $envio['valor']) > 0.009)) {
        $a[] = 'As parcelas que estão hoje no sistema (' . $local['qtd'] . 'x de R$ ' . number_format((float)$local['vmax'], 2, ',', '.')
            . ') não batem com o que vai pro Asaas — elas serão canceladas e trocadas pelas do Asaas.';
    }

    $clienteExiste = false; $soltas = [];
    if (asaasConfigured() && $doc !== '') {
        $ids = _asaasClientesDaVenda($vendaId);
        $clienteExiste = (bool)$ids;
        foreach (array_keys($ids) as $cid) foreach (asaasCobrancasExistentesDoCliente($cid, $vendaId) as $c) $soltas[] = $c;
    }
    if ($soltas) $a[] = 'Esse CPF já tem ' . count($soltas) . ' cobrança(s) no Asaas (R$ ' . number_format(array_sum(array_column($soltas, 'valor')), 2, ',', '.')
        . ') que não estão ligadas a nenhuma venda — pode já ter sido gerado direto lá. Confira antes.';

    $veic = trim((string)$v['veiculo_marca'] . ' ' . $v['veiculo_modelo']) ?: 'veículo';
    $descricao = "Venda #{$vendaId} — {$veic}";
    $parcelas = [];
    if ($envio['qtd'] > 0 && $envio['qtd'] <= 520 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $envio['data'])) {
        for ($i = max(1, $continuar); $i <= $envio['qtd']; $i++) {
            $passo = $envio['periodicidade'] === 'semanal' ? '+' . (7 * ($i - 1)) . ' days' : '+' . ($i - 1) . ' months';
            $parcelas[] = ['n' => $i, 'vencimento' => date('Y-m-d', strtotime($passo, strtotime($envio['data']))), 'valor' => $envio['valor']];
        }
    }
    return ['ok' => true, 'erro' => '', 'bloqueios' => $b, 'avisos' => $a,
        'comprador' => ['nome' => $nome, 'documento' => $doc, 'documento_ok' => $docOk,
            'telefone' => (string)$v['comprador_telefone'], 'email' => (string)$v['comprador_email']],
        'cliente_existe' => $clienteExiste, 'soltas' => $soltas, 'contrato' => $contrato, 'envio' => $envio,
        'local' => $local, 'override' => (bool)$override, 'descricao' => $descricao, 'parcelas' => $parcelas,
        'total' => round(count($parcelas) * $envio['valor'], 2), 'placa' => (string)($v['veiculo_placa'] ?? '')];
}

/**
 * 29/11/2026, "sempre notificações diárias para acessar gerar cobrança
 * quando todos assinarem" — lembrete 1x por dia (cron/asaas_cobranca_lembrete.php)
 * enquanto houver venda com contrato assinado por todos e parcela ainda fora
 * do Asaas: sino de todo super_admin e perfil financeiro + WhatsApp interno
 * (números de notificação de Configurações) com a lista. Sem pendência, não
 * manda nada. Devolve quantas vendas estavam pendentes.
 */
function lembreteDiarioVendasSemAsaas(): int {
    require_once __DIR__ . '/notificacoes.php';
    $lista = listarVendasSemCobrancaAsaas();
    if (!$lista) return 0;
    $n = count($lista);
    $titulo = "💳 {$n} venda(s) assinada(s) esperando cobrança no Asaas";
    $linhas = [];
    foreach (array_slice($lista, 0, 15) as $va) {
        $veic = trim(($va['veiculo_marca'] ?? '') . ' ' . ($va['veiculo_modelo'] ?? '')) ?: 'veículo';
        $linhas[] = "• #{$va['id']} " . ($va['comprador_nome'] ?: 'comprador') . " — {$veic} — " . (int)$va['qtd'] . ' parcela(s)'
            . (!empty($va['ja_tem_asaas']) ? ' ⚠️ já tem cobrança no Asaas, conferir' : '');
    }
    if ($n > 15) $linhas[] = '• … e mais ' . ($n - 15);
    $msg = 'Contrato assinado por todos, mas o cliente ainda não recebe boleto. Abra cada venda, clique em "Ver prévia das cobranças no Asaas", confira e confirme.';
    $db = getDB();
    foreach ($db->query("SELECT id, perfil FROM usuarios WHERE perfil IN ('super_admin', 'financeiro') AND COALESCE(bloqueado, 0) = 0") as $u) {
        $url = $u['perfil'] === 'super_admin' ? '/admin/vendas.php?sem_asaas=1#vendas-sem-asaas' : '/admin/financeiro.php';
        criarNotificacao((int)$u['id'], 'venda_sem_asaas', $titulo, $msg . ' ' . implode(' ', array_map(fn($l) => trim($l, '• '), array_slice($linhas, 0, 5))), $url);
    }
    $base = function_exists('appBaseUrl') ? appBaseUrl() : 'https://sistema.fastcar.solutions';
    enviarAvisoInternoWhatsapp(null, "💳 *{$titulo}*\n{$msg}\n" . implode("\n", $linhas) . "\nLista: {$base}/admin/financeiro.php");
    return $n;
}
