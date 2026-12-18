<?php
/**
 * PDF de apoio pra indicação de condutor (multa) — 08/12/2026, "listagem
 * veículos mostrar cnh e indicação de condutor". Botão "🖨️ Formulário" da
 * Frota (admin/veiculos.php). Só leitura: monta a folha com os dados do
 * comprador (condutor) e do veículo, nunca grava nada nem vai pra ZapSign.
 * Ver gerarPdfIndicacaoCondutor() (includes/contratos_pdf.php).
 */

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../includes/acesso_documentos.php';
require_once __DIR__ . '/../includes/contratos_pdf.php';
require_once __DIR__ . '/../includes/pdf_marca.php';
// 18/12/2026 — Departamento de multas também (CNH do comprador / indicação de condutor).
if (!podeAcessarVendas() && !podeAcessarMultas()) {
    http_response_code(403);
    exit('Acesso restrito.');
}

$id = (int)($_GET['venda'] ?? 0);
$db = getDB();
$st = $db->prepare("
    SELECT v.id, v.tipo_contrato, v.etapa, v.data_venda,
           v.comprador_nome, v.comprador_cpf, v.comprador_cnh, v.comprador_rg, v.comprador_endereco, v.comprador_telefone,
           o.veiculo_marca, o.veiculo_modelo, o.veiculo_ano, o.veiculo_placa, o.veiculo_renavam, o.veiculo_chassi,
           (SELECT MAX(ct.assinado_em) FROM contratos ct WHERE ct.venda_id = v.id AND ct.tipo = 'venda' AND ct.status = 'assinado') AS assinado_em
    FROM vendas v JOIN oportunidades o ON o.id = v.oportunidade_id
    WHERE v.id = ?");
$st->execute([$id]);
$v = $st->fetch();
if (!$v) {
    http_response_code(404);
    exit('Negociação não encontrada ou sem veículo vinculado.');
}

if (!usuarioPodeAbrirDocumentoNegocio(null, $id)) {
    negarAcessoDocumento('indicacao_condutor', $id, 'Indicação de condutor — ' . auditoriaContextoNegocio(null, $id));
}
auditoriaRegistrarDocumentoAberto('indicacao_condutor', $id, 'Indicação de condutor (impressão) — ' . auditoriaContextoNegocio(null, $id));

$dados = $v;
$dados['desde'] = $v['assinado_em'] ?: $v['data_venda'];
$dados['contrato_assinado'] = (bool)$v['assinado_em'];
$dados['contrato'] = (($v['tipo_contrato'] ?? 'venda') === 'locacao' ? 'LOC-' : 'VENDA-') . $v['id'];

pdfAtivarMarcaDagua(); // rodapé "gerado por Fulano em..." (rastreio de vazamento)
$caminho = gerarPdfIndicacaoCondutor($dados);
$pdf = (string)file_get_contents($caminho);
@unlink($caminho);

header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="indicacao_condutor_' . $id . '.pdf"');
header('Content-Length: ' . strlen($pdf));
header('Cache-Control: private, no-store');
echo $pdf;
