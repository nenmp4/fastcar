<?php
/**
 * 03/12/2026 — botão "🔄 Sincronizar com o Asaas" do card "💳 Venda assinada
 * sem cobrança no Asaas" (admin/_card_vendas_sem_asaas.php, incluído no
 * Financeiro, Vendas e dashboard principal). Confere cada venda da lista no
 * Asaas (asaasSincronizarVendasSemCobranca()) — nunca cria cobrança — e volta
 * pra mesma tela com o resultado por venda. Supervisor só acompanha.
 */
require_once __DIR__ . '/_bootstrap.php';

$voltar = (string)($_POST['voltar'] ?? '/admin/financeiro.php');
if (!str_starts_with($voltar, '/admin/') || str_contains($voltar, '//') || str_contains($voltar, "\\")) $voltar = '/admin/financeiro.php';
$voltar = preg_replace('/#.*$/', '', $voltar) . '#vendas-sem-asaas';

$perfil = (string)($_SESSION['admin_perfil'] ?? '');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !validateCSRF($_POST['csrf_token'] ?? '')) {
    header('Location: ' . $voltar);
    exit;
}
if ($perfil === 'supervisor') {
    http_response_code(403);
    exit('Supervisor só acompanha.');
}

@set_time_limit(300);
ignore_user_abort(true);
$restrito = function_exists('vendasCarteiraRestrita') && vendasCarteiraRestrita($perfil);
$lista = listarVendasSemCobrancaAsaas($restrito ? (int)$_SESSION['admin_id'] : null);
$ids = array_map(fn($v) => (int)$v['id'], $lista);

if (!asaasConfigured()) {
    $_SESSION['sync_sem_asaas'] = ['quando' => date('d/m/Y H:i'), 'erro' => 'Chave do Asaas não configurada em Configurações.', 'itens' => []];
} else {
    $res = asaasSincronizarVendasSemCobranca($ids);
    $_SESSION['sync_sem_asaas'] = ['quando' => date('d/m/Y H:i'), 'erro' => '', 'itens' => $res];
    if (function_exists('auditoriaRegistrar')) {
        $ok = count(array_filter($res, fn($r) => $r['situacao'] === 'ok'));
        auditoriaRegistrar('asaas_sincronizar_vendas', (int)$_SESSION['admin_id'], (string)($_SESSION['admin_nome'] ?? ''),
            'venda', null, count($ids) . " venda(s) conferidas no Asaas; {$ok} com parcelas achadas lá.");
    }
}
header('Location: ' . $voltar);
exit;
