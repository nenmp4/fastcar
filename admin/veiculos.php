<?php
/**
 * Veículos — frota comprada pela Fastcar (bloco 8, etapa='fechado').
 * Pedido explícito: buscar veículo por placa/chassi e ver de quem foi
 * comprado, quando, por quanto e há quantos meses está com a Fastcar.
 * Restrito ao super_admin, mesma trava das outras telas de relatório.
 *
 * "Vender este veículo" (15/09/2026, módulo de vendas) abre uma negociação
 * nova (includes/vendas.php::criarVenda()) pro veículo clicado e manda
 * direto pro detalhe (admin/venda.php) — busca por placa/chassi já existia
 * de propósito desde antes, pensando exatamente nisso: dar pra relacionar
 * o mesmo veículo físico com uma revenda sem remodelar nada.
 */

require_once __DIR__ . '/_bootstrap.php';
requireSuperAdmin();

$db = getDB();
$busca = trim((string)($_GET['busca'] ?? ''));
$erro = '';

$sucesso = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'iniciar_venda') {
    if (!validateCSRF($_POST['csrf_token'] ?? '')) {
        $erro = 'Sessão expirada, recarregue a página e tente de novo.';
    } else {
        try {
            $vendaId = criarVenda((int)$_POST['oportunidade_id'], (int)$_SESSION['admin_id']);
            header('Location: /admin/venda.php?id=' . $vendaId);
            exit;
        } catch (Throwable $e) {
            $erro = $e->getMessage();
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['acao'] ?? '', ['marcar_quitado', 'desmarcar_quitado'], true)) {
    // 19/09/2026, "ter botão veiculo quitado" — flag manual de que o
    // financiamento do banco (assumido na compra) já foi pago de verdade.
    // Simples toggle, sem formulário — a decisão de quando está quitado é
    // sempre humana (regra #3), o sistema nunca infere isso sozinho.
    if (!validateCSRF($_POST['csrf_token'] ?? '')) {
        $erro = 'Sessão expirada, recarregue a página e tente de novo.';
    } else {
        $quitar = ($_POST['acao'] === 'marcar_quitado');
        $db->prepare("
            UPDATE oportunidades SET financiamento_quitado = ?, financiamento_quitado_em = ? WHERE id = ?
        ")->execute([$quitar ? 1 : 0, $quitar ? date('Y-m-d H:i:s') : null, (int)$_POST['oportunidade_id']]);
        $sucesso = $quitar ? 'Veículo marcado como financiamento quitado.' : 'Veículo voltou a constar como financiamento em aberto.';
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['acao'] ?? '', ['marcar_busca_apreensao', 'desfazer_busca_apreensao'], true)) {
    // 19/11/2026, "🚨 Sofreu busca e apreensão" — registra o dia real em que o
    // banco tomou o carro (nunca inferido), pra medir em quantos meses o banco
    // age por ano de carro (card "📊 Busca e apreensão" abaixo).
    if (!validateCSRF($_POST['csrf_token'] ?? '')) {
        $erro = 'Sessão expirada, recarregue a página e tente de novo.';
    } else {
        $opBa = (int)($_POST['oportunidade_id'] ?? 0);
        $stBa = $db->prepare("SELECT id, etapa, busca_apreensao_em FROM oportunidades WHERE id = ? AND etapa = 'fechado'");
        $stBa->execute([$opBa]);
        $oBa = $stBa->fetch();
        if (!$oBa) {
            $erro = 'Veículo não encontrado na frota.';
        } elseif ($_POST['acao'] === 'marcar_busca_apreensao') {
            $dataBa = (string)($_POST['data'] ?? '');
            $obsBa = trim(clean((string)($_POST['obs'] ?? '')));
            $dt = DateTime::createFromFormat('Y-m-d', $dataBa);
            if (!$dt || $dt->format('Y-m-d') !== $dataBa || $dataBa > date('Y-m-d')) {
                $erro = 'Informe a data da busca e apreensão (não pode ser no futuro).';
            } else {
                $db->prepare("UPDATE oportunidades SET busca_apreensao_em = ?, busca_apreensao_obs = ?, updated_at = datetime('now','localtime') WHERE id = ?")
                   ->execute([$dataBa, $obsBa, $opBa]);
                $obsHist = '🚨 Sofreu busca e apreensão em ' . $dt->format('d/m/Y') . ($obsBa !== '' ? ' — ' . $obsBa : '');
                $db->prepare("INSERT INTO oportunidade_historico (oportunidade_id, etapa_anterior, etapa_nova, responsavel_id, observacao) VALUES (?, 'fechado', 'fechado', ?, ?)")
                   ->execute([$opBa, (int)$_SESSION['admin_id'], $obsHist]);
                auditoriaRegistrar('veiculo_busca_apreensao', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'oportunidade', $opBa, $obsHist);
                $sucesso = 'Busca e apreensão registrada.';
            }
        } elseif ($oBa['busca_apreensao_em']) {
            $db->prepare("UPDATE oportunidades SET busca_apreensao_em = NULL, busca_apreensao_obs = '', updated_at = datetime('now','localtime') WHERE id = ?")->execute([$opBa]);
            $db->prepare("INSERT INTO oportunidade_historico (oportunidade_id, etapa_anterior, etapa_nova, responsavel_id, observacao) VALUES (?, 'fechado', 'fechado', ?, ?)")
               ->execute([$opBa, (int)$_SESSION['admin_id'], '↩️ Registro de busca e apreensão desfeito (era ' . date('d/m/Y', strtotime($oBa['busca_apreensao_em'])) . ')']);
            auditoriaRegistrar('veiculo_busca_apreensao_desfeita', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'oportunidade', $opBa);
            $sucesso = 'Registro de busca e apreensão desfeito.';
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'devolucao_veiculo') {
    // 27/10/2026, "esse carro foi vendido, agora está de volta na Fastcar,
    // vamos vender novamente — gera histórico". Mesma ação de
    // admin/venda.php (venda 'vendido' → 'cancelada' via mudarEtapaVenda(),
    // que grava venda_historico e cancela as parcelas futuras pendentes),
    // + registro no histórico do veículo e na auditoria. O veículo volta a
    // aparecer com o botão "💰 Vender".
    if (!validateCSRF($_POST['csrf_token'] ?? '')) {
        $erro = 'Sessão expirada, recarregue a página e tente de novo.';
    } else {
        $rDev = registrarDevolucaoVeiculo((int)($_POST['venda_id'] ?? 0), clean((string)($_POST['motivo'] ?? '')),
            (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome']);
        if ($rDev['ok']) {
            $sucesso = 'Devolução registrada — o veículo voltou pro estoque e já aparece pra vistoria de entrada (🚘 Estoque → 🔍 Fazer vistoria, ou Vistorias → Nova vistoria). Também está disponível pra vender de novo (botão 💰 Vender). Parcelas futuras pendentes foram canceladas no financeiro; o que já foi pago continua como receita.';
        } else {
            $erro = $rDev['erro'];
        }
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'excluir_veiculo') {
    // 23/09/2026, "permita super admin excuir veiculo veio duas bianca que
    // veio do outro sistema" — ver excluirVeiculoFrota() (includes/oportunidades.php)
    // pros guards (nunca apaga com venda ativa/concluída, dinheiro já pago,
    // contrato assinado ou termo de vistoria já enviado).
    if (!validateCSRF($_POST['csrf_token'] ?? '')) {
        $erro = 'Sessão expirada, recarregue a página e tente de novo.';
    } else {
        $opIdExcluir = (int)$_POST['oportunidade_id'];
        $r = excluirVeiculoFrota($opIdExcluir);
        if ($r['ok']) {
            auditoriaRegistrar('veiculo_excluido', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'oportunidade', $opIdExcluir);
            $sucesso = 'Veículo excluído da frota.';
        } else {
            $erro = $r['erro'];
        }
    }
}


// 19/09/2026, "usa dados da assinatura do contrato" — o "tempo que o
// veículo está com a Fastcar" passou a preferir a data REAL de assinatura
// do contrato de compra (contratos.assinado_em, o momento em que a
// obrigação de quitar o financiamento junto ao banco começa de verdade),
// caindo pra data_compra/updated_at só quando não existe contrato assinado
// (ex: veículo cadastrado manualmente na frota, nunca passou pelo funil
// normal de compra — ver criarVeiculoManualFrota()).
$refPosseExpr = "COALESCE(ctr.assinado_em, o.data_compra, o.updated_at)";
$diasPosseExpr = "CAST((julianday('now','localtime') - julianday({$refPosseExpr})) AS INTEGER)";
$joinContratoAssinado = "
    LEFT JOIN (
        SELECT oportunidade_id, MAX(assinado_em) AS assinado_em
        FROM contratos WHERE tipo = 'compra' AND assinado_em IS NOT NULL
        GROUP BY oportunidade_id
    ) ctr ON ctr.oportunidade_id = o.id
";

// "ter aba veiculos perto de negociar financiamento apartir 12 meses 18 24"
// — 3 faixas (dias aproximados: 12/18/24 meses × 30,44 dias), mesmo padrão
// de badge clicável já usado em admin/financeiro-lancamentos.php pro atraso
// de cobrança. Só entra veículo com financiamento AINDA em aberto — uma vez
// marcado quitado (botão "✅ Marcar quitado"), some do alerta sozinho.
require_once __DIR__ . '/../includes/frota_prazo.php';
$fPrazo = (string)($_GET['prazo'] ?? '');
if (!in_array($fPrazo, ['risco', 'medio', 'busca'], true) && !isset(FROTA_PRAZO_FAIXAS[$fPrazo])) $fPrazo = '';
// 19/11/2026 — faixas 6/12/18+ meses + risco alto (carro recente, 21/11/2026), ver
// includes/frota_prazo.php (mesma fonte do aviso diário).
$faixasPrazo = array_map(fn($f) => [$f[0], $f[1]], FROTA_PRAZO_FAIXAS);

// 19/09/2026, achado direto no import do CRM antigo (Yaqar/IACAR):
// "temos que descobrir clientes não está completo, eliminar ele do
// estoque" — o import (includes/importar_crm_antigo.php) cria a
// oportunidade já em etapa='fechado' sem passar pelo checklist de
// fechamento normal (regra #7, mudarEtapa()), então um cliente que perdeu
// documento no meio de uma rodada com "database is locked" fica na Frota
// como se fosse um veículo comprado normal, mas sem CNH/comprovante/
// contrato — nunca deveria aparecer pra vender/negociar assim. Filtro
// aplica só em quem tem o marcador de histórico do import antigo
// (`Importado do CRM antigo`) — nunca em veículo do funil normal (esse já
// é estruturalmente impossível de chegar em 'fechado' com documento
// faltando, mudarEtapa() trava isso) nem no cadastro manual de frota
// legada (criarVeiculoManualFrota(), que nunca teve esses documentos como
// exigência — usa fotos/vídeos de revenda, coisa diferente). Escondido por
// padrão (nunca apagado — "só esconder da listagem", confirmado com o
// usuário), com um link pra ver também os incompletos quando precisar
// resolver um por um.
$condIncompletoImportAntigo = "(
    EXISTS (SELECT 1 FROM oportunidade_historico oh WHERE oh.oportunidade_id = o.id AND oh.observacao LIKE 'Importado do CRM antigo%')
    AND (
        (SELECT COUNT(*) FROM oportunidade_documentos od WHERE od.oportunidade_id = o.id AND od.obrigatorio = 1) = 0
        OR (SELECT COUNT(*) FROM oportunidade_documentos od WHERE od.oportunidade_id = o.id AND od.obrigatorio = 1
                AND ((od.arquivo_url IS NOT NULL AND od.arquivo_url != '') OR (od.drive_file_id IS NOT NULL AND od.drive_file_id != '')))
           < (SELECT COUNT(*) FROM oportunidade_documentos od WHERE od.oportunidade_id = o.id AND od.obrigatorio = 1)
    )
)";
$mostrarIncompletos = ($_GET['incompletos'] ?? '') === '1';

// 06/10/2026, "no finaceiro da exibir cads carros comprados esses mes" —
// vem do card "🚗 Carros comprados" em admin/financeiro.php. Filtra pela
// MESMA referência já usada em ref_posse/$refPosseExpr (assinatura do
// contrato de compra, caindo pra data_compra/updated_at sem contrato
// assinado) — "valor baseado no contrato assinado", nunca data_compra
// crua, pedido explícito do usuário.
$fDe = (string)($_GET['de'] ?? '');
$fAte = (string)($_GET['ate'] ?? '');
$filtroDataAtivo = (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $fDe) && (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $fAte);

// Cadastro duplicado (mesclado no principal) nunca conta como carro a mais.
$where = "WHERE o.etapa = 'fechado' AND COALESCE(o.oculto_estoque_motivo, '') NOT LIKE 'Cadastro duplicado%'";
$params = [];
if ($busca !== '') {
    // 27/10/2026, "tem carro duplicado, não consigo localizar" — placa/chassi
    // também batem ignorando hífen/espaço/maiúscula ("abc1234" acha "ABC-1234").
    $where .= " AND (o.veiculo_placa LIKE ? OR o.veiculo_chassi LIKE ? OR o.veiculo_marca LIKE ? OR o.veiculo_modelo LIKE ? OR c.nome LIKE ? OR c.cidade LIKE ?
                     OR EXISTS (SELECT 1 FROM vendas vb WHERE vb.oportunidade_id = o.id AND vb.etapa != 'cancelada' AND (vb.comprador_nome LIKE ? OR vb.comprador_telefone LIKE ?))
                     OR UPPER(REPLACE(REPLACE(COALESCE(o.veiculo_placa,''), '-', ''), ' ', '')) LIKE ?
                     OR UPPER(REPLACE(REPLACE(COALESCE(o.veiculo_chassi,''), '-', ''), ' ', '')) LIKE ?)";
    $like = '%' . $busca . '%';
    $buscaNorm = strtoupper(preg_replace('/[\s\-]/', '', $busca));
    $likeNorm = '%' . ($buscaNorm !== '' ? $buscaNorm : $busca) . '%';
    $params = [$like, $like, $like, $like, $like, $like, $like, $like, $likeNorm, $likeNorm];
}
// Placas/chassis repetidos na frota (cadastros já mesclados não contam) —
// cada um vira link que filtra a lista só pros cadastros daquele carro.
$repetidosFrota = $db->query("
    SELECT 'placa' AS tipo, UPPER(REPLACE(REPLACE(veiculo_placa, '-', ''), ' ', '')) AS chave, COUNT(*) AS n
    FROM oportunidades
    WHERE etapa = 'fechado' AND COALESCE(oculto_estoque_motivo, '') NOT LIKE 'Cadastro duplicado%'
      AND LENGTH(REPLACE(REPLACE(COALESCE(veiculo_placa,''), '-', ''), ' ', '')) >= 6
    GROUP BY chave HAVING COUNT(*) > 1
    UNION ALL
    SELECT 'chassi', UPPER(REPLACE(REPLACE(veiculo_chassi, '-', ''), ' ', '')), COUNT(*)
    FROM oportunidades
    WHERE etapa = 'fechado' AND COALESCE(oculto_estoque_motivo, '') NOT LIKE 'Cadastro duplicado%'
      AND LENGTH(REPLACE(REPLACE(COALESCE(veiculo_chassi,''), '-', ''), ' ', '')) >= 10
    GROUP BY 2 HAVING COUNT(*) > 1
")->fetchAll();
if ($fPrazo === 'busca') {
    $where .= " AND o.busca_apreensao_em IS NOT NULL";
} elseif ($fPrazo === 'risco') {
    $where .= " AND o.financiamento_quitado = 0 AND o.busca_apreensao_em IS NULL AND " . frotaPrazoSqlRisco();
} elseif ($fPrazo === 'medio') {
    $where .= " AND o.financiamento_quitado = 0 AND o.busca_apreensao_em IS NULL AND " . frotaPrazoSqlRiscoMedio();
} elseif (isset($faixasPrazo[$fPrazo])) {
    [$diasMin, $diasMax] = $faixasPrazo[$fPrazo];
    $where .= " AND o.financiamento_quitado = 0 AND o.busca_apreensao_em IS NULL AND {$diasPosseExpr} BETWEEN {$diasMin} AND {$diasMax}";
}
if ($filtroDataAtivo) {
    $where .= " AND date({$refPosseExpr}) BETWEEN ? AND ?";
    $params[] = $fDe;
    $params[] = $fAte;
}
if (!$mostrarIncompletos) {
    $where .= " AND NOT {$condIncompletoImportAntigo}";
}
// 08/12/2026, "listagem veículos mostrar cnh e indicação de condutor" —
// carro vendido cujo comprador ainda não tem nº da CNH (sem ela não dá pra
// indicar o condutor numa multa). EXISTS pra valer em toda query da tela.
$condVendidoSemCnh = "EXISTS (SELECT 1 FROM vendas vc WHERE vc.oportunidade_id = o.id AND vc.etapa = 'vendido'
    AND LENGTH(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(vc.comprador_cnh, ''), '.', ''), '-', ''), ' ', ''), '/', '')) < 9)";
$fCnh = ($_GET['cnh'] ?? '') === 'falta';
if ($fCnh) {
    $where .= " AND {$condVendidoSemCnh}";
}
$totalVendidoSemCnh = (int)$db->query("SELECT COUNT(*) FROM oportunidades o WHERE o.etapa = 'fechado'
    AND COALESCE(o.oculto_estoque_motivo, '') NOT LIKE 'Cadastro duplicado%' AND {$condVendidoSemCnh}")->fetchColumn();

// 27/10/2026, "adicionar coluna cidade/estado e mostrar quantos" — cidade/UF
// do vendedor (clientes.cidade/estado). Contagem por UF/cidade respeita os
// outros filtros da tela; ?uf= filtra a tabela por estado.
$whereSemUf = $where;
$paramsSemUf = $params;
$fUf = strtoupper(preg_replace('/[^A-Za-z]/', '', (string)($_GET['uf'] ?? '')));
if ($fUf === 'SEMUF') {
    $where .= " AND TRIM(COALESCE(c.estado, '')) = ''";
} elseif ($fUf !== '') {
    $where .= " AND UPPER(TRIM(c.estado)) = ?";
    $params[] = $fUf;
}
$stUfs = $db->prepare("SELECT UPPER(TRIM(COALESCE(c.estado,''))) AS uf, COUNT(*) AS n FROM oportunidades o JOIN clientes c ON c.id = o.cliente_id {$joinContratoAssinado} {$whereSemUf} GROUP BY uf ORDER BY n DESC");
$stUfs->execute($paramsSemUf);
$contagemUf = $stUfs->fetchAll();
$stCid = $db->prepare("SELECT TRIM(c.cidade) AS cidade, UPPER(TRIM(COALESCE(c.estado,''))) AS uf, COUNT(*) AS n FROM oportunidades o JOIN clientes c ON c.id = o.cliente_id {$joinContratoAssinado} {$where} AND TRIM(COALESCE(c.cidade,'')) != '' GROUP BY LOWER(TRIM(c.cidade)), uf ORDER BY n DESC LIMIT 12");
$stCid->execute($params);
$contagemCidade = $stCid->fetchAll();

// Contagem separada (sem o filtro de incompletos) pro link "ver também
// incompletos" mostrar quantos estão escondidos agora.
$stmtIncompletos = $db->prepare("SELECT COUNT(*) FROM oportunidades o {$joinContratoAssinado} WHERE o.etapa = 'fechado' AND COALESCE(o.oculto_estoque_motivo, '') NOT LIKE 'Cadastro duplicado%' AND {$condIncompletoImportAntigo}");
$stmtIncompletos->execute();
$totalIncompletosImportAntigo = (int)$stmtIncompletos->fetchColumn();

$stmtTotal = $db->prepare("SELECT COUNT(*) FROM oportunidades o JOIN clientes c ON c.id = o.cliente_id {$joinContratoAssinado} {$where}");
$stmtTotal->execute($params);
$totalVeiculos = (int)$stmtTotal->fetchColumn();

$sql = "
    SELECT o.*, c.nome AS cliente_nome, c.telefone AS cliente_telefone, c.cidade AS cliente_cidade, c.estado AS cliente_estado,
           vd.id AS venda_id, vd.etapa AS venda_etapa, vd.tipo_contrato AS venda_tipo_contrato,
           vd.comprador_nome AS venda_comprador_nome, vd.comprador_telefone AS venda_comprador_telefone, vd.data_venda AS venda_data,
           vd.comprador_cpf AS venda_comprador_cpf, vd.comprador_cnh AS venda_comprador_cnh,
           vd.comprador_rg AS venda_comprador_rg, vd.comprador_endereco AS venda_comprador_endereco,
           (SELECT MAX(ct.assinado_em) FROM contratos ct WHERE ct.venda_id = vd.id AND ct.tipo = 'venda' AND ct.status = 'assinado') AS venda_assinada_em,
           -- 09/11/2026 — última venda desfeita por devolução (voltou pra Fastcar).
           (SELECT vx.comprador_nome || '|' || COALESCE(vx.updated_at, '') || '|' || vx.id FROM vendas vx
             WHERE vx.oportunidade_id = o.id AND vx.etapa = 'cancelada' AND vx.data_venda IS NOT NULL
             ORDER BY vx.id DESC LIMIT 1) AS ultima_devolucao,
           {$refPosseExpr} AS ref_posse,
           (SELECT COUNT(*) FROM veiculo_midias_revenda WHERE oportunidade_id = o.id) AS total_midias,
           {$condIncompletoImportAntigo} AS incompleto_import_antigo
    FROM oportunidades o
    JOIN clientes c ON c.id = o.cliente_id
    {$joinContratoAssinado}
    LEFT JOIN vendas vd ON vd.id = (
        SELECT id FROM vendas WHERE oportunidade_id = o.id AND etapa != 'cancelada'
        ORDER BY CASE etapa WHEN 'vendido' THEN 0 WHEN 'contrato_enviado' THEN 1 ELSE 2 END
        LIMIT 1
    )
    {$where}
    ORDER BY CASE WHEN o.financiamento_quitado = 0 AND o.busca_apreensao_em IS NULL AND " . frotaPrazoSqlRisco() . " THEN 0 ELSE 1 END,
             o.data_compra DESC, o.updated_at DESC
    LIMIT " . ITENS_POR_PAGINA_PADRAO . " OFFSET " . paginacaoOffset();

$stmt = $db->prepare($sql);
$stmt->execute($params);
$veiculos = $stmt->fetchAll();

// Soma de TODOS os veículos que batem com a busca, não só os da página
// atual — com paginação, array_sum() em cima de $veiculos somaria só os
// 25 da tela, dando um "total pago" errado assim que passasse de 1 página.
$stmtTotalPago = $db->prepare("SELECT SUM(o.valor_final) FROM oportunidades o JOIN clientes c ON c.id = o.cliente_id {$joinContratoAssinado} {$where}");
$stmtTotalPago->execute($params);
$totalPago = (float)($stmtTotalPago->fetchColumn() ?: 0);

// Contagem por faixa de "perto de negociar financiamento" — sempre global
// (sem filtro de busca/prazo ativo), mesmo espírito dos badges de atraso do
// financeiro: o número do badge sempre reflete o total real da faixa,
// independente do que está sendo visto na tabela no momento.
$bucketsPrazo = array_fill_keys(array_keys(FROTA_PRAZO_FAIXAS), 0);
$totalRiscoBanco = 0;
$totalRiscoMedio = 0;
$somasFaixa = [];
foreach (FROTA_PRAZO_FAIXAS as $k => [$mn, $mx]) {
    $somasFaixa[] = "SUM(CASE WHEN {$diasPosseExpr} BETWEEN {$mn} AND {$mx} THEN 1 ELSE 0 END) AS b{$k}";
}
$somasFaixa[] = "SUM(CASE WHEN " . frotaPrazoSqlRisco() . " THEN 1 ELSE 0 END) AS brisco";
$somasFaixa[] = "SUM(CASE WHEN " . frotaPrazoSqlRiscoMedio() . " THEN 1 ELSE 0 END) AS bmedio";
$rBuckets = $db->query("
    SELECT " . implode(', ', $somasFaixa) . "
    FROM oportunidades o
    {$joinContratoAssinado}
    WHERE o.etapa = 'fechado' AND COALESCE(o.oculto_estoque_motivo, '') NOT LIKE 'Cadastro duplicado%' AND o.financiamento_quitado = 0
      AND o.busca_apreensao_em IS NULL
")->fetch();
$resumoBusca = frotaBuscaApreensaoResumo();
if ($rBuckets) {
    foreach ($bucketsPrazo as $k => $_) $bucketsPrazo[$k] = (int)($rBuckets['b' . $k] ?? 0);
    $totalRiscoBanco = (int)($rBuckets['brisco'] ?? 0);
    $totalRiscoMedio = (int)($rBuckets['bmedio'] ?? 0);
}

/**
 * Meses inteiros desde a referência de posse (`ref_posse` da query — a
 * data de assinatura do contrato de compra, quando existe; senão
 * data_compra/updated_at, ver comentário no SQL acima) até hoje.
 */
function mesesComAFastcar(?string $refPosse): int {
    if (!$refPosse) return 0;
    $inicio = new DateTime($refPosse);
    $agora = new DateTime();
    $diff = $inicio->diff($agora);
    return $diff->y * 12 + $diff->m;
}
?>
<!doctype html>
<html lang="pt-br">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Veículos — Fastcar CRM</title>
<link rel="stylesheet" href="/admin/assets/style.css?v=<?= @filemtime(__DIR__ . '/assets/style.css') ?: 1 ?>">
<link rel="stylesheet" href="/admin/assets/mobile.css?v=<?= @filemtime(__DIR__ . '/assets/mobile.css') ?: 1 ?>">
<script src="/admin/assets/mobile.js?v=<?= @filemtime(__DIR__ . '/assets/mobile.js') ?: 1 ?>" defer></script>
<?php include __DIR__ . '/_pwa_head.php'; ?>
<style>
.tabela-frota td { vertical-align: top; }
.frota-faixas { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: .75rem; }
.frota-fx { display: grid; gap: 2px; padding: .8rem 1rem; border: 1px solid var(--borda); border-left-width: 4px; border-radius: var(--raio); background: var(--superficie); color: inherit; text-decoration: none; min-height: 44px; }
.frota-fx:hover { box-shadow: var(--sombra); }
.frota-fx.ativo { box-shadow: 0 0 0 2px var(--azul); }
.frota-fx .fx-n { font-size: 1.7rem; font-weight: 700; line-height: 1.1; font-variant-numeric: tabular-nums; }
.frota-fx .fx-t { font-weight: 600; }
.frota-fx .fx-d { font-size: .8rem; color: var(--texto-suave); }
.frota-fx.fx6 { border-left-color: var(--azul); } .frota-fx.fx6 .fx-n { color: var(--azul); }
.frota-fx.fx12 { border-left-color: var(--amarelo); } .frota-fx.fx12 .fx-n { color: var(--amarelo); }
.frota-fx.fx18 { border-left-color: var(--laranja); } .frota-fx.fx18 .fx-n { color: var(--laranja); }
.frota-fx.fxrisco { border: 2px solid var(--vermelho); background: var(--vermelho-bg); } .frota-fx.fxrisco .fx-n { color: var(--vermelho); }
.frota-tag { display: inline-block; font-size: .72rem; font-weight: 700; padding: 2px 8px; border-radius: 999px; white-space: nowrap; margin-top: 4px; }
.frota-tag.fx6 { background: var(--azul-claro); color: var(--azul); }
.frota-tag.fx12 { background: var(--amarelo-bg); color: var(--amarelo); }
.frota-tag.fx18 { background: var(--laranja-bg); color: var(--laranja); }
.frota-fx.fxmedio { border: 2px solid var(--amarelo); background: var(--amarelo-bg); } .frota-fx.fxmedio .fx-n { color: var(--amarelo); }
.frota-tag.fxmedio { background: var(--amarelo-bg); color: var(--amarelo); }
.frota-tag.fxrisco { background: var(--vermelho-bg); color: var(--vermelho); }
.tabela-frota tr.linha-risco-banco td { background: var(--vermelho-bg); }
.frota-ba { margin-top: .75rem; padding-top: .75rem; border-top: 1px solid var(--borda); display: flex; flex-wrap: wrap; gap: .5rem 1.25rem; align-items: baseline; font-size: .9rem; }
.frota-ba strong { font-variant-numeric: tabular-nums; }
details.frota-ba-form { margin-top: 6px; }
details.frota-ba-form summary { cursor: pointer; color: var(--vermelho); font-size: 12px; font-weight: 600; list-style: none; min-height: 32px; display: inline-flex; align-items: center; }
details.frota-ba-form summary::-webkit-details-marker { display: none; }
details.frota-ba-form form { display: grid; gap: 6px; margin-top: 6px; max-width: 240px; }
details.frota-ba-form input { width: 100%; }
@media (max-width: 700px) { details.frota-ba-form summary { min-height: 44px; } }
.tabela-frota .frota-veiculo { font-weight: 600; color: var(--texto, inherit); text-decoration: none; }
.tabela-frota .frota-veiculo:hover { color: var(--azul); text-decoration: underline; }
.tabela-frota .frota-placa { font-family: monospace; font-size: 13px; letter-spacing: .5px; background: var(--fundo); padding: 1px 6px; border-radius: 4px; }
.tabela-frota .frota-sub { color: var(--texto-fraco); font-size: 12px; overflow-wrap: anywhere; }
.tabela-frota .frota-nowrap { white-space: nowrap; }
.tabela-frota .badge { white-space: nowrap; }
.frota-chip-cnh { display: inline-flex; align-items: center; min-height: 44px; padding: 0 14px; border-radius: 999px; border: 1px solid var(--laranja); background: var(--laranja-bg); color: var(--laranja); font-weight: 600; font-size: 14px; text-decoration: none; }
.frota-chip-cnh.ativo { box-shadow: 0 0 0 2px var(--laranja); }
.tabela-frota tr.linha-sem-cnh td { background: var(--laranja-bg); }
.tabela-frota tr.linha-sem-cnh td:first-child { box-shadow: inset 4px 0 0 var(--laranja); }
.frota-cnh-falta { padding: 6px 8px; border: 2px solid var(--laranja); border-radius: var(--raio); background: var(--superficie); }
.frota-cnh-falta strong { color: var(--laranja); font-size: 13px; display: block; }
.frota-cnh-falta a { font-size: 13px; font-weight: 600; }
.btn-condutor { display: inline-flex; align-items: center; min-height: 40px; margin: 0; padding: 6px 12px; border-radius: var(--raio); border: 1px solid var(--azul); background: var(--azul); color: #fff; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; white-space: nowrap; box-shadow: none; }
.btn-condutor.sec { background: var(--superficie); color: var(--azul); }
.btn-condutor:disabled { background: var(--fundo); border-color: var(--borda); color: var(--texto-fraco); cursor: not-allowed; }
@media (max-width: 700px) { .btn-condutor { min-height: 44px; } }
</style>
</head>
<body>
<?php include __DIR__ . '/_impersonando_banner.php'; ?>
<?php include __DIR__ . '/_topbar.php'; ?>

<main>
<?php if ($erro): ?><div class="alerta-erro"><?= e($erro) ?></div><?php endif; ?>
<?php if ($sucesso): ?><div class="alerta-sucesso"><?= e($sucesso) ?></div><?php endif; ?>
<?php if ($filtroDataAtivo): ?>
<div class="alerta-info">
    📅 Mostrando compras entre <strong><?= date('d/m/Y', strtotime($fDe)) ?></strong> e
    <strong><?= date('d/m/Y', strtotime($fAte)) ?></strong> (pela data de assinatura do contrato, quando
    assinado; senão a data de fechamento) — <a href="/admin/veiculos.php<?= $busca !== '' ? '?busca=' . urlencode($busca) : '' ?>">ver frota inteira</a>
</div>
<?php endif; ?>
<div class="card">
    <h2>🚗 Veículos comprados</h2>
    <p><small>Frota atual da Fastcar — todo veículo com negócio fechado (bloco 8). Busca por placa, chassi, marca/
       modelo ou nome do vendedor.</small></p>

    <form method="get">
        <input type="text" name="busca" value="<?= e($busca) ?>" placeholder="Placa, chassi, marca/modelo ou vendedor...">
        <button type="submit">Buscar</button>
    </form>
    <div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:10px">
        <?php if ($fCnh): ?>
            <a class="btn" style="width:auto" href="?<?= e(http_build_query(array_diff_key($_GET, ['cnh' => 1, 'pagina' => 1]))) ?>">✖ Tirar filtro "Vendido sem CNH"</a>
        <?php endif; ?>
        <a class="frota-chip-cnh<?= $fCnh ? ' ativo' : '' ?>" href="?<?= e(http_build_query(array_merge(array_diff_key($_GET, ['pagina' => 1]), ['cnh' => 'falta']))) ?>"
           title="Carro vendido cujo comprador ainda não tem o nº da CNH cadastrado — sem ela não dá pra indicar condutor de multa">⚠️ Vendido sem CNH (<?= $totalVendidoSemCnh ?>)</a>
    </div>
    <?php if ($repetidosFrota): ?>
        <div class="alerta-erro" style="margin-top:10px">
            ⚠️ Carro cadastrado mais de uma vez — clique pra ver só os cadastros dele:
            <?php foreach ($repetidosFrota as $rf): ?>
                <a class="chip-acao" style="display:inline-block;margin:4px 4px 0 0"
                   href="?busca=<?= urlencode($rf['chave']) ?>&incompletos=1"><?= $rf['tipo'] === 'placa' ? 'Placa' : 'Chassi' ?> <?= e($rf['chave']) ?> (<?= (int)$rf['n'] ?>x)</a>
            <?php endforeach; ?>
            <br><small>Pra juntar num cadastro só: Compras → aba ✅ Fechadas → "🔀 Mesclar duplicados agora" (nada é apagado). Cadastro sem nada importante pode ser excluído na 🗑️ da linha.</small>
        </div>
    <?php endif; ?>
    <?php if ($mostrarIncompletos): ?>
        <p style="margin-top:10px"><small>⚠️ Mostrando também <?= $totalIncompletosImportAntigo ?> veículo(s) importado(s) do CRM antigo com documento incompleto (marcados abaixo).
            <a href="?busca=<?= urlencode($busca) ?>">Esconder de novo →</a></small></p>
    <?php elseif ($totalIncompletosImportAntigo > 0): ?>
        <div class="aviso" style="margin-top:10px"><span class="aviso-icone" aria-hidden="true">🧩</span><div class="aviso-corpo">
            <strong><?= $totalIncompletosImportAntigo ?> veículo(s) do CRM antigo com documento incompleto</strong> estão fora desta lista (nunca apagados).
            <div class="aviso-acoes"><a class="btn" href="?busca=<?= urlencode($busca) ?>&incompletos=1">Ver incompletos</a></div></div></div>
    <?php endif; ?>
</div>

<div class="stat-grid">
    <div class="stat-card">
        <div class="valor"><?= $totalVeiculos ?></div>
        <div class="rotulo">Veículos<?= $filtroDataAtivo ? ' comprados no período' : ' na frota' ?></div>
    </div>
    <div class="stat-card sucesso">
        <div class="valor">R$ <?= number_format($totalPago, 2, ',', '.') ?></div>
        <div class="rotulo">Total pago aos vendedores</div>
    </div>
</div>

<div class="card">
    <div style="font-size:.8rem;color:var(--muted);font-weight:600;margin-bottom:.5rem">
        ⏰ Prazo de quitação — tempo com a Fastcar desde a assinatura do contrato de compra
        (financiamento ainda em aberto) — clique pra filtrar
    </div>
    <div class="frota-faixas">
        <?php $baseQsPrazo = $busca ? ('busca=' . urlencode($busca)) : ''; ?>
        <?php foreach (FROTA_PRAZO_FAIXAS as $n => $fx): ?>
            <a href="?<?= $baseQsPrazo ?><?= $baseQsPrazo ? '&' : '' ?>prazo=<?= $n ?>" class="frota-fx fx<?= $n ?><?= $fPrazo === (string)$n ? ' ativo' : '' ?>">
                <span class="fx-n"><?= $bucketsPrazo[$n] ?></span>
                <span class="fx-t"><?= e($fx[2]) ?></span>
                <span class="fx-d"><?= e($fx[3]) ?></span>
            </a>
        <?php endforeach; ?>
        <a href="?<?= $baseQsPrazo ?><?= $baseQsPrazo ? '&' : '' ?>prazo=risco" class="frota-fx fxrisco<?= $fPrazo === 'risco' ? ' ativo' : '' ?>">
            <span class="fx-n"><?= $totalRiscoBanco ?></span>
            <span class="fx-t">🚨 Risco alto de busca e apreensão</span>
            <span class="fx-d">Carro <?= frotaPrazoAnoMinimoRisco() ?> pra cá com 6+ meses — prioridade de quitação</span>
        </a>
        <a href="?<?= $baseQsPrazo ?><?= $baseQsPrazo ? '&' : '' ?>prazo=medio" class="frota-fx fxmedio<?= $fPrazo === 'medio' ? ' ativo' : '' ?>">
            <span class="fx-n"><?= $totalRiscoMedio ?></span>
            <span class="fx-t">⚠️ Risco médio</span>
            <span class="fx-d">Carro até <?= frotaPrazoAnoMinimoRisco() - 1 ?> com 6+ meses</span>
        </a>
    </div>
    <div class="frota-ba">
        <a href="?<?= $baseQsPrazo ?><?= $baseQsPrazo ? '&' : '' ?>prazo=busca"<?= $fPrazo === 'busca' ? ' style="font-weight:700"' : '' ?>>📊 Busca e apreensão já sofridas: <strong><?= (int)$resumoBusca['total']['n'] ?></strong></a>
        <?php if ($resumoBusca['total']['n'] > 0): ?>
            <span>Média: <strong><?= number_format($resumoBusca['total']['media_meses'], 1, ',', '') ?> meses</strong> com a Fastcar até o banco tomar</span>
            <?php foreach (['recente' => 'carro ' . frotaPrazoAnoMinimoRisco() . ' pra cá', 'antigo' => 'carro até ' . (frotaPrazoAnoMinimoRisco() - 1)] as $kb => $rotB): if ($resumoBusca[$kb]['n'] > 0): ?>
                <span><?= e($rotB) ?>: <strong><?= number_format($resumoBusca[$kb]['media_meses'], 1, ',', '') ?> meses</strong> (<?= (int)$resumoBusca[$kb]['n'] ?>)</span>
            <?php endif; endforeach; ?>
        <?php else: ?>
            <small class="frota-sub">Quando um carro for tomado pelo banco, registre no botão "🚨 Sofreu busca e apreensão" da linha — aqui aparece a média real.</small>
        <?php endif; ?>
    </div>
    <?php if ($fPrazo): ?><a href="?<?= $baseQsPrazo ?>" style="display:inline-block;margin-top:.5rem">Ver todos os veículos</a><?php endif; ?>
</div>

<div class="card">
    <div style="font-size:.8rem;color:var(--muted);font-weight:600;margin-bottom:.5rem">📍 Veículos por estado (UF do vendedor) — clique pra filtrar</div>
    <div style="display:flex;gap:.5rem;flex-wrap:wrap">
        <?php $qsUf = array_diff_key($_GET, ['uf' => 1, 'pagina' => 1]); ?>
        <?php foreach ($contagemUf as $cu): $ufK = $cu['uf'] === '' ? 'SEMUF' : $cu['uf']; ?>
            <a href="?<?= e(http_build_query(array_merge($qsUf, ['uf' => $ufK]))) ?>" class="btn<?= $fUf === $ufK ? '-primary' : '' ?>" style="width:auto;text-decoration:none">
                <?= $cu['uf'] === '' ? 'Sem UF' : e($cu['uf']) ?> — <strong><?= (int)$cu['n'] ?></strong>
            </a>
        <?php endforeach; ?>
        <?php if ($fUf !== ''): ?><a href="?<?= e(http_build_query($qsUf)) ?>" style="align-self:center">Todos os estados</a><?php endif; ?>
    </div>
    <?php if ($contagemCidade): ?>
        <div style="font-size:.8rem;color:var(--muted);font-weight:600;margin:.75rem 0 .35rem">🏙️ Cidades com mais veículos<?= $fUf !== '' && $fUf !== 'SEMUF' ? ' em ' . e($fUf) : '' ?></div>
        <div style="display:flex;gap:.4rem;flex-wrap:wrap;font-size:.85rem">
            <?php foreach ($contagemCidade as $cc): ?>
                <span class="badge"><?= e($cc['cidade']) ?><?= $cc['uf'] !== '' ? '/' . e($cc['uf']) : '' ?> — <?= (int)$cc['n'] ?></span>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <div class="tabela-scroll">
    <table class="tabela-oportunidades tabela-frota">
        <thead>
            <tr>
                <th>Veículo</th><th>Comprado de</th><th>Compra</th>
                <th>Contrato / Financiamento</th><th>Condição</th><th>Venda</th><th>Vendido para</th><th>🪪 CNH do comprador</th><th>📄 Indicação de condutor</th><th>Ações</th>
            </tr>
        </thead>
        <tbody>
        <?php if (!$veiculos): ?>
            <tr><td colspan="10"><?= $fCnh ? 'Nenhum carro vendido sem CNH. ✅' : ($busca ? 'Nenhum veículo encontrado pra essa busca.' : 'Nenhum veículo comprado ainda.') ?></td></tr>
        <?php endif; ?>
        <?php foreach ($veiculos as $v): ?>
            <?php
            $mesesFastcar = mesesComAFastcar($v['ref_posse']);
            $diasFastcar = $v['ref_posse'] ? (int)((strtotime('now') - strtotime($v['ref_posse'])) / 86400) : 0;
            $sofreuBusca = !empty($v['busca_apreensao_em']);
            $faixaAlerta = ($v['financiamento_quitado'] || $sofreuBusca) ? null : frotaPrazoFaixa($diasFastcar);
            $riscoBanco = !$v['financiamento_quitado'] && !$sofreuBusca && frotaPrazoEhRisco($diasFastcar, $v['veiculo_ano']);
            ?>
            <?php $semCnhLinha = $v['venda_id'] !== null && $v['venda_etapa'] === 'vendido' && !cnhNumeroPreenchido($v['venda_comprador_cnh'] ?? ''); ?>
            <tr<?= $riscoBanco ? ' class="linha-risco-banco"' : ($v['incompleto_import_antigo'] ? ' class="linha-sem-vinculo"' : ($semCnhLinha ? ' class="linha-sem-cnh"' : '')) ?>>
                <td>
                    <a class="frota-veiculo" href="/admin/oportunidade.php?id=<?= (int)$v['id'] ?>"><?= e(trim($v['veiculo_marca'] . ' ' . $v['veiculo_modelo'])) ?: '—' ?> <?= e($v['veiculo_ano']) ?></a>
                    <br><?php if (trim((string)$v['veiculo_placa']) !== ''): ?><span class="placa-mercosul pm-sm" style="margin-top:4px"><span class="pm-faixa">BRASIL</span><span class="pm-num"><?= e(strtoupper((string)$v['veiculo_placa'])) ?></span></span><?php else: ?><small class="frota-sub">— sem placa</small><?php endif; ?>
                    <?php if ($v['veiculo_chassi']): ?><br><small class="frota-sub"><?= e($v['veiculo_chassi']) ?></small><?php endif; ?>
                    <?php if ($v['incompleto_import_antigo']): ?><br><span class="badge badge-aviso" title="Importado do CRM antigo, faltando documento obrigatório">⚠️ doc. incompleto</span><?php endif; ?>
                </td>
                <td>
                    <a href="/admin/cliente_detalhe.php?id=<?= (int)$v['cliente_id'] ?>"><?= e(mb_convert_case(mb_strtolower((string)$v['cliente_nome']), MB_CASE_TITLE)) ?></a>
                    <br><small class="frota-sub"><?= e($v['cliente_telefone']) ?></small>
                    <?php $cidV = trim((string)($v['cliente_cidade'] ?? '')); $ufV = strtoupper(trim((string)($v['cliente_estado'] ?? ''))); ?>
                    <?php if ($cidV !== '' || $ufV !== ''): ?><br><small class="frota-sub">📍 <?= e($cidV . ($cidV !== '' && $ufV !== '' ? '/' : '') . $ufV) ?></small><?php endif; ?>
                </td>
                <td class="frota-nowrap">
                    <strong><?= $v['valor_final'] !== null ? 'R$ ' . number_format((float)$v['valor_final'], 2, ',', '.') : '—' ?></strong>
                    <br><small class="frota-sub"><?= $v['data_compra'] ? date('d/m/Y', strtotime($v['data_compra'])) : '—' ?> · <?= $mesesFastcar ?> mês(es)</small>
                    <?php if ($faixaAlerta): ?><br><span class="frota-tag fx<?= $faixaAlerta ?>">⏰ <?= $faixaAlerta ?>+ meses</span><?php endif; ?>
                    <?php if ($riscoBanco): ?><br><span class="frota-tag fxrisco">🚨 Risco de busca e apreensão</span><?php elseif (!$v['financiamento_quitado'] && !$sofreuBusca && frotaPrazoEhRiscoMedio($diasFastcar, $v['veiculo_ano'])): ?><br><span class="frota-tag fxmedio">⚠️ Risco médio</span><?php endif; ?>
                </td>
                <td>
                    <?php if ($v['contrato_assinado'] ?? false): ?>
                        <span class="badge badge-ok">✅ contrato assinado</span>
                    <?php else: ?>
                        <span class="badge badge-aviso">contrato pendente</span>
                    <?php endif; ?>
                    <br>
                    <?php if ($v['financiamento_quitado']): ?>
                        <span class="badge badge-ok">✅ quitado</span>
                        <?php if ($v['financiamento_quitado_em']): ?><br><small><?= date('d/m/Y', strtotime($v['financiamento_quitado_em'])) ?></small><?php endif; ?><br>
                        <form method="post" class="inline">
                            <?= csrfField() ?>
                            <input type="hidden" name="acao" value="desmarcar_quitado">
                            <input type="hidden" name="oportunidade_id" value="<?= (int)$v['id'] ?>">
                            <button type="submit" style="margin-top:2px;padding:3px 8px;font-size:11px" class="secundario">↩️ Desfazer</button>
                        </form>
                    <?php else: ?>
                        <span class="badge">⏳ financiamento em aberto</span><br>
                        <form method="post" class="inline">
                            <?= csrfField() ?>
                            <input type="hidden" name="acao" value="marcar_quitado">
                            <input type="hidden" name="oportunidade_id" value="<?= (int)$v['id'] ?>">
                            <button type="submit" class="btn-texto" style="font-size:12px;margin-top:4px">✅ Marcar quitado</button>
                        </form>
                    <?php endif; ?>
                    <?php if ($sofreuBusca):
                        $mesesAteBusca = $v['ref_posse'] ? max(0, (int)round((strtotime($v['busca_apreensao_em']) - strtotime($v['ref_posse'])) / 86400 / 30.44)) : null; ?>
                        <br><span class="frota-tag fxrisco" title="<?= e((string)$v['busca_apreensao_obs']) ?>">🚨 Busca e apreensão em <?= date('d/m/Y', strtotime($v['busca_apreensao_em'])) ?></span>
                        <?php if ($mesesAteBusca !== null): ?><br><small class="frota-sub"><?= $mesesAteBusca ?> mês(es) com a Fastcar</small><?php endif; ?>
                        <?php if ((string)$v['busca_apreensao_obs'] !== ''): ?><br><small class="frota-sub"><?= e($v['busca_apreensao_obs']) ?></small><?php endif; ?>
                        <form method="post" class="inline" onsubmit="return confirmarAcao(this, 'Desfazer o registro de busca e apreensão deste veículo?');">
                            <?= csrfField() ?>
                            <input type="hidden" name="acao" value="desfazer_busca_apreensao">
                            <input type="hidden" name="oportunidade_id" value="<?= (int)$v['id'] ?>">
                            <br><button type="submit" class="btn-texto" style="font-size:12px">↩️ Desfazer</button>
                        </form>
                    <?php elseif (!$v['financiamento_quitado']): ?>
                        <details class="frota-ba-form">
                            <summary>🚨 Sofreu busca e apreensão</summary>
                            <form method="post" onsubmit="return confirmarAcao(this, 'Registrar que o banco tomou este veículo?');">
                                <?= csrfField() ?>
                                <input type="hidden" name="acao" value="marcar_busca_apreensao">
                                <input type="hidden" name="oportunidade_id" value="<?= (int)$v['id'] ?>">
                                <label style="font-size:12px">Data em que o banco tomou
                                    <input type="date" name="data" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required></label>
                                <input type="text" name="obs" maxlength="200" placeholder="Observação (opcional): banco, judicial/cartório...">
                                <button type="submit" class="perigo" style="margin-top:0">Registrar</button>
                            </form>
                        </details>
                    <?php endif; ?>
                </td>
                <td>
                    <?php
                        // 08/10/2026, "condiçõs do veliuculos de 0 100 para
                        // revenda" — score da vistoria concluída mais
                        // recente, reaproveitando veiculoAvaliacaoScore()
                        // (único cálculo, nunca duplicado em SQL).
                        $scoreFrota = buscarScoreVistoriaRecente((int)$v['id']);
                    ?>
                    <?php if ($scoreFrota && $scoreFrota['percentual'] !== null): ?>
                        <span class="badge <?= veiculoAvaliacaoClasseBadgeScore($scoreFrota['percentual']) ?>" title="<?= e($scoreFrota['resumo']) ?>"><?= (int)$scoreFrota['percentual'] ?>/100</span>
                        <br><small><?= e(veiculoAvaliacaoSugestaoRevenda($scoreFrota['percentual'])) ?></small>
                    <?php elseif ($scoreFrota): ?>
                        <small title="<?= e($scoreFrota['resumo']) ?>">⚠️ concluída sem item verificado</small>
                    <?php else: ?>
                        <small>— sem vistoria concluída</small>
                    <?php endif; ?>
                    <br><a class="frota-sub frota-nowrap" href="/admin/veiculo_midias.php?id=<?= (int)$v['id'] ?>">📸 <?= (int)$v['total_midias'] ?> mídia(s)</a>
                </td>
                <td>
                    <?php $reservaAtual = carroReservaAtualDoVeiculo((int)$v['id']); ?>
                    <?php if ($reservaAtual): ?>
                        <a href="/admin/carro_reserva.php?venda=<?= (int)$reservaAtual['venda_id'] ?>"><span class="badge badge-aviso" title="Liberado como carro reserva">🔑 reserva<?= $reservaAtual['status'] === 'pendente' ? ' (aguardando assinatura)' : '' ?> — <?= e((string)$reservaAtual['comprador_nome']) ?></span></a>
                    <?php elseif ($v['venda_id'] === null): ?>
                        <form method="post" class="inline">
                            <?= csrfField() ?>
                            <input type="hidden" name="acao" value="iniciar_venda">
                            <input type="hidden" name="oportunidade_id" value="<?= (int)$v['id'] ?>">
                            <button type="submit" style="margin-top:0;padding:5px 10px;font-size:12px;white-space:nowrap">💰 Vender</button>
                        </form>
                    <?php elseif ($v['venda_etapa'] === 'vendido'): ?>
                        <a href="/admin/venda.php?id=<?= (int)$v['venda_id'] ?>"><span class="badge badge-ok"><?= ($v['venda_tipo_contrato'] ?? 'venda') === 'locacao' ? '🔑 locado' : '✅ vendido' ?></span></a>
                        <form method="post" class="inline" style="margin-top:6px" onsubmit="var m = prompt('Motivo da devolução (ex: comprador devolveu, inadimplência):'); if (!m) return false; this.motivo.value = m; return true;">
                            <?= csrfField() ?>
                            <input type="hidden" name="acao" value="devolucao_veiculo">
                            <input type="hidden" name="venda_id" value="<?= (int)$v['venda_id'] ?>">
                            <input type="hidden" name="motivo" value="">
                            <button type="submit" class="btn-texto" style="font-size:12px" title="O carro voltou pra Fastcar — desfaz a venda e libera pra vender de novo">🔙 Voltou pra Fastcar</button>
                        </form>
                        <br><a class="btn-texto frota-nowrap" style="font-size:12px" href="/admin/carro_reserva.php?venda=<?= (int)$v['venda_id'] ?>" title="O banco tomou o carro do cliente — liberar outro carro da frota (termo assinado na tela)">🔑 Carro reserva</a>
                    <?php else: ?>
                        <a href="/admin/venda.php?id=<?= (int)$v['venda_id'] ?>"><span class="badge"><?= e(etapaVendaLabel($v['venda_etapa'], $v['venda_tipo_contrato'] ?? 'venda')) ?></span></a>
                    <?php endif; ?>
                </td>
                <td data-label="Vendido para">
                    <?php // 09/11/2026 — comprador atual, sempre lido da venda ativa: se o carro voltar (devolução), some daqui sozinho. ?>
                    <?php if ($v['venda_id'] !== null && $v['venda_comprador_nome']): ?>
                        <strong><?= e($v['venda_comprador_nome']) ?></strong>
                        <?php if ($v['venda_comprador_telefone']): ?><br><small class="frota-nowrap"><?= e($v['venda_comprador_telefone']) ?></small><?php endif; ?>
                        <?php if ($v['venda_etapa'] === 'vendido' && $v['venda_data']): ?><br><small>em <?= e(date('d/m/Y', strtotime($v['venda_data']))) ?></small>
                        <?php elseif ($v['venda_etapa'] !== 'vendido'): ?><br><small>(em negociação)</small><?php endif; ?>
                    <?php else: ?>
                        <small>—</small>
                    <?php endif; ?>
                    <?php if ($v['ultima_devolucao'] && ($v['venda_id'] === null || $v['venda_etapa'] !== 'vendido')):
                        [$devNome, $devQuando, $devVendaId] = array_pad(explode('|', (string)$v['ultima_devolucao'], 3), 3, ''); ?>
                        <br><small title="Venda desfeita — o carro voltou pra Fastcar">↩️ voltou de <?= e($devNome ?: 'comprador') ?><?= $devQuando ? ' em ' . e(date('d/m/Y', strtotime($devQuando))) : '' ?></small>
                        <?php if ((int)$devVendaId > 0): ?><br><a href="/admin/venda.php?id=<?= (int)$devVendaId ?>" class="btn-texto">📄 Abrir negociação</a><?php endif; ?>
                    <?php endif; ?>
                </td>
                <?php
                    $temVendaAtiva = $v['venda_id'] !== null;
                    $vendidoAgora = $temVendaAtiva && $v['venda_etapa'] === 'vendido';
                    $cnhOk = $temVendaAtiva && cnhNumeroPreenchido($v['venda_comprador_cnh'] ?? '');
                    $desdeCondutor = $v['venda_assinada_em'] ?: ($v['venda_data'] ?? null);
                    $textoCondutor = '';
                    if ($vendidoAgora && $cnhOk) {
                        $linhasCond = [
                            'Condutor: ' . trim((string)$v['venda_comprador_nome']),
                            'CPF: ' . trim((string)$v['venda_comprador_cpf']),
                            'CNH nº: ' . trim((string)$v['venda_comprador_cnh']),
                        ];
                        if (trim((string)$v['venda_comprador_rg']) !== '') $linhasCond[] = 'RG: ' . trim((string)$v['venda_comprador_rg']);
                        if (trim((string)$v['venda_comprador_endereco']) !== '') $linhasCond[] = 'Endereço: ' . trim((string)$v['venda_comprador_endereco']);
                        $linhasCond[] = 'Veículo: ' . trim($v['veiculo_marca'] . ' ' . $v['veiculo_modelo'] . ' ' . (string)($v['veiculo_ano'] ?? '')) . ($v['veiculo_placa'] ? ' — placa ' . $v['veiculo_placa'] : '');
                        if ($desdeCondutor) $linhasCond[] = 'Com o veículo desde: ' . date('d/m/Y', strtotime($desdeCondutor)) . ($v['venda_assinada_em'] ? ' (contrato assinado)' : '');
                        $textoCondutor = implode("\n", $linhasCond);
                    }
                ?>
                <td data-label="CNH do comprador" class="<?= $vendidoAgora && !$cnhOk ? 'frota-cnh-falta-cel' : '' ?>">
                    <?php if (!$temVendaAtiva): ?>
                        <small class="frota-sub">—</small>
                    <?php elseif ($cnhOk): ?>
                        <span class="frota-placa"><?= e((string)$v['venda_comprador_cnh']) ?></span>
                        <br><span class="badge <?= $vendidoAgora ? 'badge-ok' : 'badge-info' ?>"><?= $vendidoAgora ? '✅ CNH ok' : 'preenchida' ?></span>
                    <?php elseif ($vendidoAgora): ?>
                        <div class="frota-cnh-falta">
                            <strong>⚠️ Falta CNH</strong>
                            <a href="/admin/venda.php?id=<?= (int)$v['venda_id'] ?>">Preencher na venda →</a>
                        </div>
                    <?php else: ?>
                        <small class="frota-sub">ainda não informada</small>
                    <?php endif; ?>
                </td>
                <td data-label="Indicação de condutor">
                    <?php if ($vendidoAgora && $cnhOk): ?>
                        <div style="display:flex;flex-wrap:wrap;gap:6px">
                            <button type="button" class="btn-condutor" data-texto="<?= e($textoCondutor) ?>" onclick="copiarCondutor(this)">📋 Copiar dados</button>
                            <a class="btn-condutor sec" href="/admin/indicacao_condutor.php?venda=<?= (int)$v['venda_id'] ?>" target="_blank" rel="noopener">🖨️ Formulário</a>
                        </div>
                        <?php if ($desdeCondutor): ?><small class="frota-sub" style="display:block;margin-top:4px">Com o carro desde <?= e(date('d/m/Y', strtotime($desdeCondutor))) ?></small><?php endif; ?>
                    <?php elseif ($vendidoAgora): ?>
                        <button type="button" class="btn-condutor" disabled>📋 Copiar dados</button>
                        <small style="display:block;margin-top:4px;color:var(--laranja)">Sem CNH não dá pra indicar condutor</small>
                    <?php elseif ($temVendaAtiva): ?>
                        <small class="frota-sub">— só depois de vendido</small>
                    <?php else: ?>
                        <small><strong>FASTCAR</strong> (carro no estoque)</small>
                    <?php endif; ?>
                </td>
                <td class="frota-nowrap">
                    <a href="/admin/oportunidade.php?id=<?= (int)$v['id'] ?>">Abrir →</a>
                    <a href="/admin/veiculo_historico.php?id=<?= (int)$v['id'] ?>" title="Histórico do veículo" style="margin-left:6px">⚙️</a>
                    <form method="post" class="inline" style="margin-left:6px" onsubmit="return confirmarAcao(this, 'Excluir este veículo da frota? Ação sem volta — nunca funciona se já tiver venda/contrato assinado/dinheiro pago vinculado.');">
                        <?= csrfField() ?>
                        <input type="hidden" name="acao" value="excluir_veiculo">
                        <input type="hidden" name="oportunidade_id" value="<?= (int)$v['id'] ?>">
                        <button type="submit" style="margin-top:0;padding:5px 8px;font-size:12px;background:#dc2626" title="Excluir veículo da frota">🗑️</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php renderPaginacao($totalVeiculos); ?>
</div>
</main>
<?php include __DIR__ . '/_pwa_register.php'; ?>
<?php include __DIR__ . '/_notify.php'; ?>
<?php include __DIR__ . '/_scroll_restore.php'; ?>
<?php include __DIR__ . '/_acao_popup.php'; ?>
<?php include __DIR__ . '/_confirm_dialog.php'; ?>
<?php include __DIR__ . '/_historico_modal.php'; ?>
<?php include __DIR__ . '/_zapi_status.php'; ?>
<script>
// Copia os dados do condutor (comprador) pra colar no formulário de indicação de multa.
function copiarCondutor(btn) {
    var texto = btn.getAttribute('data-texto') || '';
    var ok = function () { var t = btn.textContent; btn.textContent = '✅ Copiado!'; setTimeout(function () { btn.textContent = t; }, 2000); };
    if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(texto).then(ok).catch(function () { copiarCondutorFallback(texto); ok(); });
    } else { copiarCondutorFallback(texto); ok(); }
}
function copiarCondutorFallback(texto) {
    var ta = document.createElement('textarea'); ta.value = texto; ta.style.position = 'fixed'; ta.style.opacity = '0';
    document.body.appendChild(ta); ta.select(); try { document.execCommand('copy'); } catch (e) {} document.body.removeChild(ta);
}
</script>
</body>
</html>
