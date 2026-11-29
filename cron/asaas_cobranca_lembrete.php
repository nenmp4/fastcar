<?php
/**
 * 29/11/2026, "sempre notificações diárias para acessar gerar cobrança
 * quando todos assinarem" — 1x por dia (crontab 09:23, seg–sáb), avisa a
 * administração (sino de super_admin + financeiro e WhatsApp de notificação)
 * enquanto houver venda com contrato assinado por todos e parcela ainda fora
 * do Asaas. Sem pendência, não manda nada. Ver lembreteDiarioVendasSemAsaas()
 * (includes/financeiro.php).
 */
define('ROOT', dirname(__DIR__));
require_once ROOT . '/includes/db.php';
require_once ROOT . '/includes/financeiro.php';

function log_asaas_lembrete(string $msg): void {
    $dir = ROOT . '/storage/logs';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $line = '[' . date('Y-m-d H:i:s') . '] ' . rtrim($msg, "\n") . "\n";
    file_put_contents($dir . '/asaas_cobranca_lembrete_' . date('Y-m') . '.log', $line, FILE_APPEND);
    echo $line;
}

$lock = fopen(ROOT . '/storage/asaas_cobranca_lembrete.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    log_asaas_lembrete('Já existe uma execução em andamento — abortando esta.');
    exit;
}

$dedup = 'asaas_cobranca_lembrete_rodou_' . date('Y-m-d');
if (getConfig($dedup)) {
    log_asaas_lembrete('Já rodou hoje.');
} else {
    $n = lembreteDiarioVendasSemAsaas();
    setConfig($dedup, '1');
    log_asaas_lembrete($n ? "{$n} venda(s) pendente(s) — administração avisada." : 'Nenhuma venda pendente — nada enviado.');
}

flock($lock, LOCK_UN);
fclose($lock);
