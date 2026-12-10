<?php
/**
 * Foto/PDF do comprovante de manutenção mandado na Ouvidoria (garantia de
 * motor/câmbio, 10/12/2026). Serve a mídia da mensagem ligada à vistoria,
 * com a mesma trava de documento do negócio (vendedor só a própria venda).
 */
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../includes/acesso_documentos.php';
require_once __DIR__ . '/../includes/whatsapp_inbox.php';
requireAcessoVendas();

$av = buscarAvaliacao((int)($_GET['id'] ?? 0));
if (!$av || empty($av['garantia_comprovante_msg_id'])) {
    http_response_code(404);
    exit('Comprovante não encontrado.');
}
if (!usuarioPodeAbrirDocumentoNegocio((int)$av['oportunidade_id'] ?: null, !empty($av['venda_id']) ? (int)$av['venda_id'] : null)) {
    negarAcessoDocumento('vistoria_garantia', (int)$av['id'], 'Comprovante de manutenção (vistoria #' . (int)$av['id'] . ')');
}
$st = getDB()->prepare("SELECT drive_file_id, arquivo_url FROM whatsapp_mensagens WHERE id = ?");
$st->execute([(int)$av['garantia_comprovante_msg_id']]);
$msg = $st->fetch();
if (!$msg || (!$msg['drive_file_id'] && !$msg['arquivo_url'])) {
    http_response_code(404);
    exit('Arquivo não encontrado.');
}
auditoriaRegistrarDocumentoAberto('vistoria_garantia', (int)$av['id'],
    'Comprovante de manutenção (vistoria #' . (int)$av['id'] . ') — ' . auditoriaContextoNegocio((int)$av['oportunidade_id'] ?: null, !empty($av['venda_id']) ? (int)$av['venda_id'] : null));
liberarSessao();
$arquivo = lerMidiaWhatsappComCache($msg['drive_file_id'] ?: null, $msg['arquivo_url'] ?: null);
if (!$arquivo) {
    http_response_code(502);
    exit('Não foi possível abrir o arquivo agora. Tente de novo.');
}
header('Content-Type: ' . $arquivo['mime']);
header('Content-Disposition: inline; filename="' . rawurlencode($arquivo['name']) . '"');
header('Content-Length: ' . strlen($arquivo['content']));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
echo $arquivo['content'];
