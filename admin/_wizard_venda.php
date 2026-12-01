<?php
/**
 * Modo "🧭 Passo a passo" da venda (admin/venda.php) — 30/11/2026, "qualquer
 * venda alterar layout wizard... não tenho rolar até embaixo" (mockup
 * aprovado). Opcional: botão flutuante liga/desliga, escolha salva no
 * navegador de cada usuário (localStorage). Desligado, a página é a de
 * sempre (inteira ou em abas, conforme Configurações).
 *
 * Todo filho direto de <main> com data-passo="N" é conteúdo do passo N; o
 * resto (cabeçalho, avisos, alertas) fica sempre visível. Passo sem nenhum
 * card na tela (ex.: locação não tem parcelas) não aparece. Abre no 1º passo
 * pendente; depois de salvar um formulário volta no mesmo passo
 * (sessionStorage). Só mostra/esconde — nenhuma ação nova.
 *
 * Espera $v, $id, $ehLocacao, $contratoVendaAssinado (admin/venda.php).
 */
if (empty($v) || empty($id)) return;
$dbWz = getDB();
$wzEntradaOk = $ehLocacao || (float)($v['valor_pago_contratacao'] ?? 0) > 0;
$wzDocsOk = documentoVendaJaEnviado($id, 'cnh') && documentoVendaJaEnviado($id, 'comprovante_endereco');
$stWz = $dbWz->prepare("SELECT
        SUM(CASE WHEN COALESCE(parcela_numero,0) > 0 AND origem != 'asaas' AND status IN ('pendente','atrasado') THEN 1 ELSE 0 END) AS locais,
        SUM(CASE WHEN COALESCE(parcela_numero,0) > 0 AND origem = 'asaas' AND status != 'cancelado' THEN 1 ELSE 0 END) AS asaas
    FROM fin_lancamentos WHERE venda_id = ?");
$stWz->execute([$id]);
$wzParc = $stWz->fetch(PDO::FETCH_ASSOC) ?: [];
$wzTemPlano = (int)($v['parcelamento_qtd_parcelas'] ?? 0) > 0;
$wzParcOk = (int)($wzParc['locais'] ?? 0) === 0 && ((int)($wzParc['asaas'] ?? 0) > 0 || !$wzTemPlano);
$stWz = $dbWz->prepare("SELECT 1 FROM veiculo_avaliacoes WHERE venda_id = ? AND tipo = 'venda' AND status = 'concluida' LIMIT 1");
$stWz->execute([$id]);
$wzVistoriaOk = (bool)$stWz->fetchColumn();
$pessoa = $ehLocacao ? 'Locatário' : 'Comprador';
$wzPassos = [
    1 => ['👤 ' . $pessoa, trim((string)$v['comprador_nome']) !== '' && trim((string)$v['comprador_cpf']) !== '' && trim((string)$v['comprador_telefone']) !== ''],
    2 => ['🚗 Veículo', !empty($v['oportunidade_id'])],
    3 => ['💰 Entrada', $wzEntradaOk],
    4 => ['📎 Documentos', $wzDocsOk],
    5 => ['📝 Condições e contrato', $contratoVendaAssinado],
    6 => ['💳 Parcelas no Asaas', $wzParcOk],
    7 => ['🔍 Vistoria de entrega', $wzVistoriaOk],
    8 => ['📅 Andamento', null],
];
$wzJson = [];
foreach ($wzPassos as $n => [$t, $ok]) $wzJson[] = ['n' => $n, 't' => $t, 's' => $ok === null ? 'info' : ($ok ? 'ok' : 'pend')];
$wzChaveOn = 'wizard_venda_on';
$wzTituloFab = 'Mostrar a venda um passo de cada vez';
include __DIR__ . '/_wizard_passos.php';
