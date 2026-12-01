<?php
/**
 * Modo "🧭 Passo a passo" da compra (admin/oportunidade.php) — 01/12/2026,
 * "ficou da hora, coloca nas compras" (mesmo botão da venda). Opcional,
 * escolha salva no navegador (localStorage 'wizard_compra_on', separada da
 * venda). Só mostra/esconde os cards com data-passo — nenhuma ação nova.
 *
 * Espera $op, $id, $compraContratoAssinado (admin/oportunidade.php).
 */
if (empty($op) || empty($id)) return;
$dbWz = getDB();
$wzTiposCliente = array_keys(TIPOS_DOCUMENTOS_CLIENTE);
$phWz = implode(',', array_fill(0, count($wzTiposCliente), '?'));
$stWz = $dbWz->prepare("SELECT COUNT(DISTINCT tipo) FROM oportunidade_documentos
    WHERE oportunidade_id = ? AND tipo IN ($phWz)
      AND (COALESCE(arquivo_url,'') != '' OR COALESCE(drive_file_id,'') != '')");
$stWz->execute(array_merge([$id], $wzTiposCliente));
$wzDocsOk = (int)$stWz->fetchColumn() >= count($wzTiposCliente);
$stWz = $dbWz->prepare("SELECT 1 FROM veiculo_avaliacoes WHERE oportunidade_id = ? AND tipo = 'compra' AND status = 'concluida' LIMIT 1");
$stWz->execute([$id]);
$wzVistoriaOk = (bool)$stWz->fetchColumn();
$wzPassos = [
    1 => ['👤 Cliente', trim((string)($op['cliente_nome'] ?? '')) !== '' && trim((string)($op['cliente_cpf'] ?? '')) !== '' && trim((string)($op['cliente_telefone'] ?? '')) !== ''],
    2 => ['🚗 Veículo', trim((string)$op['veiculo_marca']) !== '' && trim((string)$op['veiculo_modelo']) !== '' && trim((string)$op['veiculo_placa']) !== ''],
    3 => ['📝 Financiamento e contrato', !empty($compraContratoAssinado)],
    4 => ['📎 Documentos', $wzDocsOk],
    5 => ['🔍 Vistoria', $wzVistoriaOk],
    6 => ['📅 Andamento', null],
    7 => ['💬 Conversa', null],
];
$wzJson = [];
foreach ($wzPassos as $n => [$t, $ok]) $wzJson[] = ['n' => $n, 't' => $t, 's' => $ok === null ? 'info' : ($ok ? 'ok' : 'pend')];
$wzNome = 'essa compra';
$wzChaveOn = 'wizard_compra_on';
$wzTituloFab = 'Mostrar a compra um passo de cada vez';
include __DIR__ . '/_wizard_passos.php';
