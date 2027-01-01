<?php
/**
 * includes/vendas_fechadas_pdf.php — PDF da aba ✅ Vendidas (admin/vendas.php?etapa=vendido&pdf=1),
 * 01/01/2027, "adiciona gerar PDF — dados compra, nome cliente, parcelas".
 * Lista tudo que bate com o filtro atual (sem paginação), em paisagem, mesmo
 * cabeçalho de includes/dashboard_pdf.php.
 */
require_once __DIR__ . '/contratos_pdf.php';

function _vfMoeda(float $v): string { return 'R$ ' . number_format($v, 2, ',', '.'); }

/**
 * @param string $joinWhere JOIN de contrato assinado + WHERE já prontos (mesmos de admin/vendas.php).
 */
function gerarPdfVendasFechadas(PDO $db, string $joinWhere, array $params, string $titulo): FPDF {
    $stmt = $db->prepare("
        SELECT v.*, o.veiculo_marca, o.veiculo_modelo, o.veiculo_ano, o.veiculo_placa,
               o.valor_fipe_referencia, o.valor_final AS valor_compra, u.nome AS responsavel_nome,
               EXISTS (SELECT 1 FROM contratos cx WHERE cx.venda_id = v.id AND cx.tipo = 'venda' AND cx.status = 'assinado') AS contrato_ok
        FROM vendas v
        LEFT JOIN oportunidades o ON o.id = v.oportunidade_id
        LEFT JOIN usuarios u ON u.id = v.responsavel_id
        {$joinWhere}
        ORDER BY COALESCE(v.data_venda, v.updated_at) DESC, v.id DESC
    ");
    $stmt->execute($params);
    $linhas = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Situação das parcelas (1 query só).
    $parc = []; $lanc = [];
    if ($linhas) {
        $ids = array_map(fn($x) => (int)$x['id'], $linhas);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $sp = $db->prepare("SELECT venda_id,
                SUM(CASE WHEN parcela_numero > 0 THEN 1 ELSE 0 END) AS qtd,
                SUM(CASE WHEN parcela_numero > 0 AND status = 'pago' THEN 1 ELSE 0 END) AS pagas,
                SUM(CASE WHEN parcela_numero > 0 AND status = 'atrasado' THEN 1 ELSE 0 END) AS atrasadas,
                SUM(CASE WHEN parcela_numero > 0 AND status IN ('pendente','atrasado') THEN valor ELSE 0 END) AS em_aberto
            FROM fin_lancamentos WHERE venda_id IN ({$ph}) AND status != 'cancelado' AND parcela_numero IS NOT NULL
            GROUP BY venda_id");
        $sp->execute($ids);
        foreach ($sp->fetchAll(PDO::FETCH_ASSOC) as $r) $parc[(int)$r['venda_id']] = $r;
        // 01/01/2027, "mostra data de pagamento das parcelas, os vencimentos" —
        // cada lançamento (entrada + parcelas) com vencimento e data de pagamento.
        $sl = $db->prepare("SELECT venda_id, parcela_numero, parcela_total, valor, status, data_vencimento, data_pagamento
            FROM fin_lancamentos WHERE venda_id IN ({$ph}) AND status != 'cancelado' AND parcela_numero IS NOT NULL
            ORDER BY venda_id, parcela_numero, data_vencimento");
        $sl->execute($ids);
        foreach ($sl->fetchAll(PDO::FETCH_ASSOC) as $r) $lanc[(int)$r['venda_id']][] = $r;
    }

    $pdf = new FastcarPDF('L', 'mm', 'A4');
    $pdf->SetMargins(12, 15, 12);
    $pdf->SetAutoPageBreak(true, 18);
    $pdf->AddPage();

    $pdf->SetFillColor(21, 23, 34);
    $pdf->Rect(0, 0, 297, 20, 'F');
    $logoPath = dirname(__DIR__) . '/public/assets/logo.png';
    if (is_file($logoPath)) {
        try { if (@getimagesize($logoPath)) $pdf->Image($logoPath, 12, 3, 0, 14); } catch (Throwable $e) {}
    }
    $pdf->SetY(4);
    $pdf->SetTextColor(255, 255, 255);
    $pdf->SetFont('Helvetica', 'B', 12);
    $pdf->Cell(0, 7, _pdfTexto('FASTCAR SOLUTIONS'), 0, 1, 'C');
    $pdf->SetFont('Helvetica', '', 8);
    $pdf->Cell(0, 6, _pdfTexto('RELATÓRIO DE VENDAS FECHADAS'), 0, 1, 'C');
    $pdf->SetFillColor(47, 111, 237);
    $pdf->Rect(0, 20, 297, 1.2, 'F');
    $pdf->SetTextColor(0, 0, 0);
    $pdf->SetY(25);

    $pdf->SetFont('Helvetica', 'B', 12);
    $pdf->MultiCell(0, 7, _pdfTexto($titulo));

    // Totais (só com contrato assinado, mesma regra dos cards da tela)
    $qtdOk = 0; $totVenda = 0; $totEntrada = 0; $totCompra = 0; $totAberto = 0;
    foreach ($linhas as $l) {
        $totAberto += (float)($parc[(int)$l['id']]['em_aberto'] ?? 0);
        if (!$l['contrato_ok']) continue;
        $qtdOk++;
        $totVenda += (float)$l['preco_venda'];
        $totEntrada += (float)$l['valor_pago_contratacao'];
        $totCompra += (float)$l['valor_compra'];
    }
    $pdf->SetFont('Helvetica', '', 9);
    $pdf->SetTextColor(70, 70, 70);
    $pdf->MultiCell(0, 5, _pdfTexto(
        count($linhas) . ' venda(s) listada(s) · ' . $qtdOk . ' com contrato assinado · '
        . 'Vendido: ' . _vfMoeda($totVenda) . ' · Entradas: ' . _vfMoeda($totEntrada)
        . ' · Pago na compra: ' . _vfMoeda($totCompra) . ' · Parcelas em aberto: ' . _vfMoeda($totAberto)
    ));
    $pdf->SetTextColor(0, 0, 0);
    $pdf->Ln(3);

    // Larguras somam 273 (297 - 12 - 12)
    $w = [48, 50, 24, 24, 24, 24, 45, 20, 14];
    $cab = ['Comprador', 'Veículo / placa', 'Pago na compra', 'FIPE', 'Valor venda', 'Entrada', 'Parcelas', 'Data venda', 'Contr.'];
    $desenharCab = function () use ($pdf, $w, $cab) {
        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->SetFillColor(241, 245, 249);
        foreach ($cab as $i => $t) $pdf->Cell($w[$i], 7, _pdfTexto($t), 1, 0, 'C', true);
        $pdf->Ln();
        $pdf->SetFont('Helvetica', '', 7.5);
    };
    $desenharCab();

    foreach ($linhas as $l) {
        $p = $parc[(int)$l['id']] ?? null;
        $veic = trim(($l['veiculo_marca'] ?? '') . ' ' . ($l['veiculo_modelo'] ?? '') . ' ' . ($l['veiculo_ano'] ?? ''));
        $col = [
            ($l['comprador_nome'] ?: '—') . "\n" . ($l['comprador_telefone'] ?: '') . ($l['responsavel_nome'] ? "\nVend.: " . $l['responsavel_nome'] : ''),
            ($veic ?: '—') . ($l['veiculo_placa'] ? "\n" . strtoupper($l['veiculo_placa']) : ''),
            $l['valor_compra'] ? _vfMoeda((float)$l['valor_compra']) : '—',
            $l['valor_fipe_referencia'] ? _vfMoeda((float)$l['valor_fipe_referencia']) : '—',
            $l['preco_venda'] !== null ? _vfMoeda((float)$l['preco_venda']) : '—',
            $l['valor_pago_contratacao'] ? _vfMoeda((float)$l['valor_pago_contratacao']) : '—',
            $l['parcelamento_qtd_parcelas']
                ? (int)$l['parcelamento_qtd_parcelas'] . 'x ' . ($l['parcelamento_valor_parcela'] ? _vfMoeda((float)$l['parcelamento_valor_parcela']) : '')
                    . (($l['parcelamento_periodicidade'] ?? 'mensal') === 'semanal' ? ' (semanal)' : '')
                    . ($l['parcelamento_primeira_parcela_data'] ? "\n1ª em " . date('d/m/Y', strtotime($l['parcelamento_primeira_parcela_data'])) : '')
                    . ($p && (int)$p['qtd'] > 0 ? "\n" . (int)$p['pagas'] . '/' . (int)$p['qtd'] . ' pagas' . ((int)$p['atrasadas'] ? ' · ' . (int)$p['atrasadas'] . ' atras.' : '') : '')
                : 'à vista / sem parcelamento',
            $l['data_venda'] ? date('d/m/Y', strtotime($l['data_venda'])) : '—',
            $l['contrato_ok'] ? 'Sim' : 'NÃO',
        ];
        // altura da linha = maior nº de linhas entre as colunas
        $nl = 1;
        foreach ($col as $i => $t) {
            $linhasCel = 0;
            foreach (explode("\n", $t) as $parte) {
                $larg = $pdf->GetStringWidth(_pdfTexto($parte));
                $linhasCel += max(1, (int)ceil($larg / max(1, $w[$i] - 2)));
            }
            $nl = max($nl, $linhasCel);
        }
        $h = 4 * $nl + 1;
        if ($pdf->GetY() + $h > 192) { $pdf->AddPage(); $desenharCab(); }
        $x = $pdf->GetX(); $y = $pdf->GetY();
        foreach ($col as $i => $t) {
            $pdf->Rect($x, $y, $w[$i], $h);
            $pdf->SetXY($x + 1, $y + 0.5);
            $pdf->MultiCell($w[$i] - 2, 4, _pdfTexto($t), 0, $i >= 2 && $i <= 5 ? 'R' : 'L');
            $x += $w[$i];
        }
        $pdf->SetXY(12, $y + $h);

        // Vencimentos e pagamentos (linha larga embaixo da venda)
        if (!empty($lanc[(int)$l['id']])) {
            $itens = [];
            foreach ($lanc[(int)$l['id']] as $q) {
                $rot = (int)$q['parcela_numero'] === 0 ? 'Entrada' : (int)$q['parcela_numero'] . 'ª';
                $venc = $q['data_vencimento'] ? date('d/m/y', strtotime($q['data_vencimento'])) : '—';
                $sit = $q['status'] === 'pago'
                    ? 'pago ' . ($q['data_pagamento'] ? date('d/m/y', strtotime($q['data_pagamento'])) : '(sem data)')
                    : ($q['status'] === 'atrasado' ? 'ATRASADA' : 'em aberto');
                $itens[] = $rot . ' venc. ' . $venc . ' ' . _vfMoeda((float)$q['valor']) . ' — ' . $sit;
            }
            $texto = 'Vencimentos / pagamentos: ' . implode('  |  ', $itens);
            $pdf->SetFont('Helvetica', '', 6.8);
            $larg = array_sum($w);
            $nLin = max(1, (int)ceil($pdf->GetStringWidth(_pdfTexto($texto)) / ($larg - 4)) + 1);
            $hh = 3.6 * $nLin + 1;
            if ($pdf->GetY() + $hh > 192) { $pdf->AddPage(); $desenharCab(); $pdf->SetFont('Helvetica', '', 6.8); }
            $y2 = $pdf->GetY();
            $pdf->SetFillColor(248, 250, 252);
            $pdf->Rect(12, $y2, $larg, $hh, 'DF');
            $pdf->SetXY(14, $y2 + 0.5);
            $pdf->MultiCell($larg - 4, 3.6, _pdfTexto($texto), 0, 'L');
            $pdf->SetXY(12, $y2 + $hh);
            $pdf->SetFont('Helvetica', '', 7.5);
        }
    }
    if (!$linhas) {
        $pdf->SetFont('Helvetica', 'I', 9);
        $pdf->Cell(0, 8, _pdfTexto('Nenhuma venda fechada com esse filtro.'), 1, 1, 'C');
    }

    $pdf->Ln(5);
    $pdf->SetFont('Helvetica', 'I', 7);
    $pdf->SetTextColor(120, 120, 120);
    $pdf->MultiCell(0, 4, _pdfTexto('Totais consideram só vendas com contrato assinado (mesma regra da tela). "Pago na compra" = valor pago pela Fastcar ao vendedor original. Gerado em ' . date('d/m/Y H:i') . ' — documento confidencial, uso interno.'));
    return $pdf;
}
