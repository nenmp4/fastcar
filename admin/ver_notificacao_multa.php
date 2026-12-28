<?php
/**
 * Serve a foto/PDF da notificação de uma multa (28/12/2026). Só quem acessa o
 * Departamento de multas; o arquivo fica em storage/uploads/multas/ (bloqueado
 * pra acesso direto) e passa sempre por aqui.
 */
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../includes/multas.php';

if (!podeAcessarMultas()) {
    http_response_code(403);
    exit('Acesso restrito ao Departamento de multas.');
}
$m = multasBuscar((int)($_GET['id'] ?? 0));
if (!$m || !multasArquivoNotificacaoValido((string)($m['notificacao_arquivo'] ?? ''))) {
    http_response_code(404);
    exit('Notificação não encontrada.');
}
auditoriaRegistrarDocumentoAberto('notificacao_multa', (int)$m['id'], 'Notificação da multa #' . (int)$m['id'] . ' — placa ' . $m['placa']);
servirArquivoDriveOuLocal(null, (string)$m['notificacao_arquivo']);
