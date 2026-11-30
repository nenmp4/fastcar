<?php
/**
 * cron/asaas_sync.php — mantém o financeiro sincronizado com o Asaas sem
 * precisar de clique manual (18/09/2026, achado real: "tenho que
 * sicornizar assas manual as cobranças de parcela dos carros" — o cron já
 * existia no código desde 17/09/2026, mas nunca tinha sido cadastrado em
 * install/setup_crontab.sh, então nunca rodou sozinho na VPS; e mesmo
 * rodando, só resincronizava STATUS de cobrança JÁ importada — uma
 * cobrança nova criada direto no painel do Asaas continuava exigindo o
 * clique manual em "Importar cobranças" pra aparecer no CRM). Agora faz 2
 * coisas por rodada: (1) `asaasImportarCobrancas()` — mesma função do
 * botão manual (`admin/financeiro-asaas.php`), dedup por
 * `asaas_payment_id`, importa cobrança nova E atualiza status de toda
 * cobrança já existente numa passada só; (2) `asaasSincronizarPendentes()`
 * — fallback do webhook (`api/asaas_webhook.php`) pra cobrança já
 * importada ainda pendente/atrasada, mesmo padrão do zapsign_sync.php,
 * mantido por ser mais barato (reconsulta só quem ainda não fechou,
 * individualmente) pro caso comum de só status mudando, sem cobrança nova.
 *
 * Cron sugerido: a cada 30-60 min, mesma frequência do zapsign_sync.php.
 */

define('ROOT', dirname(__DIR__));
require_once ROOT . '/includes/db.php';
require_once ROOT . '/includes/asaas.php';

function log_asaas_sync(string $msg): void {
    $dir = ROOT . '/storage/logs';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $line = '[' . date('H:i:s') . '] ' . rtrim($msg, "\n") . "\n";
    file_put_contents($dir . '/asaas_sync_' . date('Y-m-d') . '.log', $line, FILE_APPEND);
    echo $line;
}

log_asaas_sync('Iniciando em ' . date('d/m/Y H:i'));

if (!asaasConfigured()) {
    log_asaas_sync('Asaas não configurado, nada a fazer.');
    exit;
}

// 04/11/2026 — clientes primeiro (cliente novo criado no Asaas entra
// no cache), depois cobranças, depois o vínculo automático com a venda.
$rc = asaasImportarClientes();
log_asaas_sync($rc['ok'] ? "Clientes: {$rc['importados']} lido(s)." : 'Erro ao importar clientes: ' . $rc['erro']);

$ri = asaasImportarCobrancas();
if (!$ri['ok']) {
    log_asaas_sync('Erro ao importar cobranças: ' . $ri['erro']);
} else {
    log_asaas_sync("Importação: {$ri['novos']} nova(s), {$ri['atualizados']} atualizada(s).");
    setConfig('asaas_sync_ultimo_run', (string)time());
}

$rv = asaasVincularClientesAutomatico();
foreach ($rv['vinculados'] as $vv) log_asaas_sync("Vinculado: {$vv['cliente']} → venda #{$vv['venda_id']} (por {$vv['via']}).");
if ($rv['ambiguos']) log_asaas_sync("{$rv['ambiguos']} cliente(s) batem com mais de uma venda — vincular na mão em Financeiro → Asaas.");

// 30/11/2026 — parcelamento com mais de 10 parcelas só tinha as 10 primeiras
// gravadas (listagem do Asaas é paginada). Completa as que faltam.
try {
    $stF = getDB()->query("SELECT venda_id FROM fin_lancamentos WHERE origem = 'asaas' AND venda_id IS NOT NULL AND parcela_numero > 0
        AND status != 'cancelado' GROUP BY venda_id HAVING COUNT(*) < MAX(parcela_total)");
    foreach ($stF->fetchAll(PDO::FETCH_COLUMN) as $vid) {
        $n = asaasCompletarParcelasVenda((int)$vid);
        if ($n) log_asaas_sync("Venda #{$vid}: {$n} parcela(s) do Asaas que faltavam foram trazidas.");
    }
} catch (Throwable $e) { log_asaas_sync('Erro ao completar parcelas: ' . $e->getMessage()); }

// 30/11/2026, venda #127 — parcelamento criado no Asaas mas não gravado aqui
// (pedido cortado por tempo): venda vendida, plano mensal, sem nenhuma parcela
// ativa no sistema → procura no Asaas pelo "Venda #N" e traz.
try {
    $stR = getDB()->query("SELECT v.id FROM vendas v WHERE v.etapa = 'vendido' AND COALESCE(v.parcelamento_qtd_parcelas, 0) > 0
        AND NOT EXISTS (SELECT 1 FROM fin_lancamentos l WHERE l.venda_id = v.id AND l.parcela_numero > 0 AND l.status != 'cancelado')
        AND EXISTS (SELECT 1 FROM fin_lancamentos l WHERE l.venda_id = v.id AND l.parcela_numero > 0 AND l.status = 'cancelado')");
    foreach ($stR->fetchAll(PDO::FETCH_COLUMN) as $vid) {
        $n = asaasCompletarParcelasVenda((int)$vid);
        if ($n) log_asaas_sync("Venda #{$vid}: {$n} parcela(s) criadas no Asaas e que não tinham sido gravadas foram trazidas.");
    }
} catch (Throwable $e) { log_asaas_sync('Erro ao recuperar parcelamento: ' . $e->getMessage()); }

$r = asaasSincronizarPendentes(100);
if (!$r['ok']) {
    log_asaas_sync('Erro: ' . $r['erro']);
} else {
    log_asaas_sync("{$r['atualizados']} cobrança(s) resincronizada(s).");
}

// 30/11/2026 — parcela já no Asaas + a mesma pendente "só no sistema": some a do sistema.
try {
    foreach (getDB()->query("SELECT DISTINCT venda_id FROM fin_lancamentos WHERE origem = 'asaas' AND venda_id IS NOT NULL AND parcela_numero > 0 AND status != 'cancelado'")->fetchAll(PDO::FETCH_COLUMN) as $vid) {
        $n = asaasTirarParcelasLocaisDuplicadas((int)$vid);
        if ($n) log_asaas_sync("Venda #{$vid}: {$n} parcela(s) repetida(s) do sistema canceladas (já estão no Asaas).");
    }
} catch (Throwable $e) { log_asaas_sync('Erro ao tirar parcelas repetidas: ' . $e->getMessage()); }

// 30/11/2026 — Pix da entrada recebido no Asaas x entrada lançada no sistema (não contar 2x).
require_once ROOT . '/includes/financeiro.php';
try {
    foreach (getDB()->query("SELECT DISTINCT venda_id FROM fin_lancamentos WHERE origem = 'asaas' AND venda_id IS NOT NULL AND COALESCE(parcela_numero,0) = 0 AND status != 'cancelado'")->fetchAll(PDO::FETCH_COLUMN) as $vid) {
        $n = finConciliarEntradaComAsaas((int)$vid);
        if ($n) log_asaas_sync("Venda #{$vid}: {$n} entrada(s) conciliada(s) com o Pix do Asaas.");
    }
} catch (Throwable $e) { log_asaas_sync('Erro ao conciliar entrada: ' . $e->getMessage()); }

// 07/11/2026 — comissão do vendedor sobre a entrada já paga (aguardando aprovação).
require_once ROOT . '/includes/financeiro.php';
finSincronizarComissoesVendas();

log_asaas_sync('Concluído.');
