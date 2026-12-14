<?php
/**
 * Polling do badge da instância Evolution da Ouvidoria
 * (admin/_zapi_status_ouvidoria.php). Só super admin (mesma trava da Ouvidoria).
 */
require_once __DIR__ . '/_bootstrap.php';
requireSuperAdmin();
liberarSessao();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode(evolutionStatusCache(false, 'ouvidoria'));
