<?php
/**
 * Saúde do sistema — mesmo padrão do JurídicoSaaS (admin/saude.php), mas
 * remapeado pros subsistemas de verdade do Fastcar (nada de AASP/DataJud/
 * Google Calendar/ferramentas jurídicas — ver "O que NÃO reaproveitar" no
 * CLAUDE.md). Cada grupo de checks aqui é um pedaço real do projeto:
 * banco, servidor, Z-API, IA, Drive, ZapSign, e-mail, backup, crons, fila.
 *
 * Restrito ao super_admin — mesma trava de configuracoes.php/backup.php.
 */

set_time_limit(30); // mesma cautela do JurídicoSaaS — todo check HTTP abaixo tem timeout curto
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../includes/backup.php';
requireSuperAdmin();

$db = getDB();
$checks = [];

function check(string $grupo, string $nome, string $status, string $valor, string $detalhe = ''): void {
    global $checks;
    $checks[] = compact('grupo', 'nome', 'status', 'valor', 'detalhe');
}

function tempoAtras(int $timestamp): string {
    $seg = time() - $timestamp;
    if ($seg < 60) return "{$seg}s atrás";
    if ($seg < 3600) return round($seg / 60) . 'min atrás';
    if ($seg < 86400) return round($seg / 3600, 1) . 'h atrás';
    return round($seg / 86400, 1) . 'd atrás';
}

// ── 1. BANCO DE DADOS ────────────────────────────────────────────────────
try {
    $db->query('SELECT 1');
    $dbMB = file_exists(DB_PATH) ? round(filesize(DB_PATH) / 1024 / 1024, 2) : 0;
    check('Banco de Dados', 'Conexão SQLite', 'ok', 'Conectado', "Tamanho: {$dbMB} MB");

    $nClientes = (int)$db->query("SELECT COUNT(*) FROM clientes")->fetchColumn();
    check('Banco de Dados', 'Clientes cadastrados', 'info', number_format($nClientes, 0, ',', '.'), '');

    $phAtivas = implode(',', array_fill(0, count(ETAPAS_ATIVAS), '?'));
    $stmt = $db->prepare("SELECT COUNT(*) FROM oportunidades WHERE etapa IN ({$phAtivas})");
    $stmt->execute(ETAPAS_ATIVAS);
    $nAtivas = (int)$stmt->fetchColumn();
    check('Banco de Dados', 'Oportunidades ativas', 'info', number_format($nAtivas, 0, ',', '.'), '');

    $novasHoje = (int)$db->query("SELECT COUNT(*) FROM oportunidades WHERE date(created_at) = date('now','localtime')")->fetchColumn();
    check('Banco de Dados', 'Oportunidades novas hoje', $novasHoje > 0 ? 'ok' : 'info', (string)$novasHoje, '');
} catch (Throwable $e) {
    check('Banco de Dados', 'Conexão SQLite', 'error', 'FALHOU', $e->getMessage());
}

// 09/11/2026 — erro de SQL ao gerar contrato: compara o banco real com o
// install/schema.sql (montado num SQLite em memória) e lista colunas/tabelas
// que o código usa mas a migração não criou. Corrige com
// `php install/migrar.php` na VPS (o deploy automático já roda).
try {
    $mem = new PDO('sqlite::memory:');
    $mem->exec('PRAGMA busy_timeout=5000');
    $mem->exec((string)file_get_contents(dirname(__DIR__) . '/install/schema.sql'));
    $faltando = [];
    foreach ($mem->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN) as $tab) {
        $reais = array_column($db->query('PRAGMA table_info("' . $tab . '")')->fetchAll(), 'name');
        if (!$reais) { $faltando[] = "tabela {$tab}"; continue; }
        foreach (array_column($mem->query('PRAGMA table_info("' . $tab . '")')->fetchAll(), 'name') as $col) {
            if (!in_array($col, $reais, true)) $faltando[] = "{$tab}.{$col}";
        }
    }
    check('Banco de Dados', 'Estrutura do banco (migrações)', $faltando ? 'error' : 'ok',
        $faltando ? count($faltando) . ' coluna(s) faltando' : 'Completa',
        $faltando ? 'Faltando: ' . implode(', ', array_slice($faltando, 0, 30)) . ' — rodar php install/migrar.php na VPS' : 'Todas as colunas do schema existem no banco');
} catch (Throwable $e) {
    check('Banco de Dados', 'Estrutura do banco (migrações)', 'warn', 'Não verificado', $e->getMessage());
}

// ── 2. SERVIDOR ──────────────────────────────────────────────────────────
$basePath  = dirname(__DIR__);
$diskTotal = disk_total_space($basePath);
$diskFree  = disk_free_space($basePath);
$totalGB   = $diskTotal ? round($diskTotal / 1024 / 1024 / 1024, 1) : 0;
$freeGB    = $diskFree  ? round($diskFree  / 1024 / 1024 / 1024, 1) : 0;
$pct       = $diskTotal ? round((1 - $diskFree / $diskTotal) * 100, 1) : 0;
$logMB     = 0;
foreach (glob($basePath . '/storage/logs/*.log') ?: [] as $lf) $logMB += filesize($lf);
$logMB = round($logMB / 1024 / 1024, 1);

check('Servidor', 'Disco do servidor', $pct > 90 ? 'error' : ($pct > 80 ? 'warn' : 'ok'), "{$pct}% usado", "{$freeGB} GB livres de {$totalGB} GB");
check('Servidor', 'Logs armazenados', $logMB > 50 ? 'warn' : 'ok', "{$logMB} MB", 'storage/logs/');
check('Servidor', 'Versão PHP', 'info', PHP_VERSION, '');
foreach (['pdo_sqlite', 'curl', 'openssl', 'gd', 'zip'] as $ext) {
    check('Servidor', "Extensão {$ext}", extension_loaded($ext) ? 'ok' : 'error', extension_loaded($ext) ? 'Disponível' : 'AUSENTE', '');
}
check('Servidor', 'storage/ gravável', is_writable($basePath . '/storage') ? 'ok' : 'error', is_writable($basePath . '/storage') ? 'Gravável' : 'SEM PERMISSÃO', '');
check('Servidor', 'database/ gravável', is_writable($basePath . '/database') ? 'ok' : 'error', is_writable($basePath . '/database') ? 'Gravável' : 'SEM PERMISSÃO', '');

// ── 3. WHATSAPP Z-API (instância principal) ──────────────────────────────
// 12/10/2026 — "desativa definitivo zpi... desabilitar meta zpi": quando o
// kill switch (whatsappZapiMetaDesativado(), includes/whatsapp_config.php)
// está ligado, Z-API nunca é usada pra enviar/buscar nada — os checks
// deste grupo viram 'info' (nunca 'warn'/'error', não é mais um problema
// real não ter instância conectada) e o ping HTTP ao vivo (seção 11
// abaixo) é pulado por completo, pra não bater numa conta provavelmente
// banida à toa.
$zapiInst = getConfig('zapi_instance_id') ?: '';
$zapiTok  = getConfig('zapi_token') ?: '';
$zapiCli  = getConfig('zapi_client_token') ?: '';
$zapiMetaDesativado = whatsappZapiMetaDesativado();
if ($zapiMetaDesativado) {
    check('WhatsApp (Z-API)', 'Provedor', 'info', '🔌 Desativado', 'Evolution é o único canal usado agora — ver grupo "WhatsApp (Evolution)" abaixo. Configurações → Desativar Z-API e Meta oficial');
} elseif (!$zapiInst || !$zapiTok) {
    check('WhatsApp (Z-API)', 'Instância principal', 'warn', 'Não configurada', 'Configurações → Z-API principal');
} else {
    check('WhatsApp (Z-API)', 'Instância principal', 'ok', 'Configurada', "ID: " . substr($zapiInst, 0, 8) . '...');
}

// Grupo PRÓPRIO (não "Z-API") — whatsapp_mensagens é a mesma tabela
// compartilhada por todo canal (Z-API, Meta oficial, Evolution), reflete
// tráfego real independente de qual provedor está ativo no momento.
try {
    $ultimaMsg = $db->query("SELECT direcao, created_at FROM whatsapp_mensagens ORDER BY created_at DESC LIMIT 1")->fetch();
    if ($ultimaMsg) {
        check('WhatsApp (mensagens)', 'Última mensagem', 'info', tempoAtras(strtotime($ultimaMsg['created_at'])), $ultimaMsg['direcao'] === 'in' ? 'Recebida' : 'Enviada');
    } else {
        check('WhatsApp (mensagens)', 'Última mensagem', 'info', 'Nenhuma ainda', '');
    }
    $in24h  = (int)$db->query("SELECT COUNT(*) FROM whatsapp_mensagens WHERE direcao='in'  AND created_at >= datetime('now','-24 hours','localtime')")->fetchColumn();
    $out24h = (int)$db->query("SELECT COUNT(*) FROM whatsapp_mensagens WHERE direcao='out' AND created_at >= datetime('now','-24 hours','localtime')")->fetchColumn();
    check('WhatsApp (mensagens)', 'Mensagens (24h)', ($in24h + $out24h) > 0 ? 'ok' : 'info', ($in24h + $out24h) . ' mensagens', "↓ recebidas: {$in24h} · ↑ enviadas: {$out24h}");
} catch (Throwable $e) {
    check('WhatsApp (mensagens)', 'Mensagens', 'warn', 'Erro ao consultar', $e->getMessage());
}

if (!$zapiMetaDesativado) {
    try {
        $instancias = $db->query("SELECT COUNT(*) AS total, SUM(ativo) AS ativas FROM zapi_instancias_consultores")->fetch();
        check('WhatsApp (Z-API)', 'Instâncias de consultores', 'info', (int)($instancias['ativas'] ?? 0) . ' ativa(s)', (int)($instancias['total'] ?? 0) . ' cadastrada(s) no total');
    } catch (Throwable $e) {}
}

// ── 3b. WHATSAPP EVOLUTION (self-hosted) ─────────────────────────────────
// 12/10/2026, "coloca ni saude" — mesmo raciocínio do grupo Z-API acima,
// um check por instância configurada (principal/vendas/financeiro), status
// de conexão ao vivo preenchido na seção 11 (curl_multi, mesmo padrão já
// usado pro Z-API).
[$evoBase, $evoInstPrincipal, $evoKeyPrincipal] = evolutionCredenciais();
check('WhatsApp (Evolution)', 'Canal ativo agora',
    evolutionEhProviderPrincipal() ? 'ok' : 'info',
    evolutionEhProviderPrincipal() ? '🟣 Evolution' : 'outro provedor', '');
if (!$evoBase) {
    check('WhatsApp (Evolution)', 'Instância principal', $zapiMetaDesativado ? 'error' : 'warn', 'Não configurada', 'Configurações → Evolution API');
} elseif (!$evoInstPrincipal || !$evoKeyPrincipal) {
    check('WhatsApp (Evolution)', 'Instância principal', $zapiMetaDesativado ? 'error' : 'warn', 'URL preenchida, instância/API key faltando', 'Configurações → Evolution API');
} else {
    check('WhatsApp (Evolution)', 'Instância principal', 'ok', 'Configurada', "Instância: {$evoInstPrincipal}");
}

[, $evoInstVendas, $evoKeyVendas] = evolutionCredenciaisVendas();
if ($evoInstVendas && $evoKeyVendas) {
    check('WhatsApp (Evolution)', 'Instância vendas', 'ok', 'Configurada', "Instância: {$evoInstVendas}");
} else {
    // Sem Z-API/Meta como alternativa (kill switch ligado), vendas sem
    // Evolution dedicada fica sem canal funcional — warn de verdade, não
    // só informativo.
    check('WhatsApp (Evolution)', 'Instância vendas', $zapiMetaDesativado ? 'warn' : 'info', 'Não configurada', $zapiMetaDesativado ? 'Vendas sem canal funcional — Z-API/Meta desativados, Evolution vendas não configurada' : 'Configurações → Evolution API — Vendas');
}

[, $evoInstFinanceiro, $evoKeyFinanceiro] = evolutionCredenciaisFinanceiro();
if ($evoInstFinanceiro && $evoKeyFinanceiro) {
    check('WhatsApp (Evolution)', 'Instância financeiro', 'ok', 'Configurada', "Instância: {$evoInstFinanceiro}");
} else {
    check('WhatsApp (Evolution)', 'Instância financeiro', $zapiMetaDesativado ? 'warn' : 'info', 'Não configurada', $zapiMetaDesativado ? 'Financeiro sem canal funcional — Z-API/Meta desativados, Evolution financeiro não configurada' : 'Configurações → Evolution API — Financeiro');
}

[, $evoInstOuvidoria, $evoKeyOuvidoria] = evolutionCredenciaisOuvidoria();
if ($evoInstOuvidoria && $evoKeyOuvidoria) {
    check('WhatsApp (Evolution)', 'Instância ouvidoria', 'ok', 'Configurada', "Instância: {$evoInstOuvidoria}");
} else {
    check('WhatsApp (Evolution)', 'Instância ouvidoria', 'info', 'Não configurada', 'Configurações → Evolution API — Ouvidoria');
}

// ── 4. IA (Gemini + fallback OpenAI) ─────────────────────────────────────
$geminiKey = getConfig('gemini_api_key') ?: '';
$openaiKey = getConfig('openai_api_key') ?: '';
// 16/09/2026, achado real vendo a própria tela em produção: config.gemini_model
// pode ficar salvo com um valor antigo aposentado (ex: "gemini-2.5-flash-lite")
// pra sempre — geminiModeloValido() remapeia certo NA HORA de cada chamada,
// mas nunca reescreve o valor salvo em `config`, então mostrar o valor cru
// aqui exibia um modelo que já nem responde mais, mesmo as chamadas reais
// estando corretas. Mostra o modelo EFETIVO (já remapeado).
$modeloGeminiEfetivo = geminiModeloValido(getConfig('gemini_model') ?: '');
check('IA (Gemini/OpenAI)', 'Modelo Gemini', 'info', $modeloGeminiEfetivo, 'principal');
check('IA (Gemini/OpenAI)', 'Modelo OpenAI', 'info', getConfig('openai_model') ?: 'gpt-4o-mini', 'fallback');
if (!$geminiKey) check('IA (Gemini/OpenAI)', 'Gemini API Key', 'warn', 'Não configurada', 'Configurações → IA');
if (!$openaiKey) check('IA (Gemini/OpenAI)', 'OpenAI API Key', 'warn', 'Não configurada (fallback ficaria indisponível)', 'Configurações → IA');

// Custo/uso de tokens Gemini — reaproveita o registro que geminiRegistrarTokens()
// já grava em config (gemini_tokens_YYYY-MM-DD), mesmo padrão do JurídicoSaaS.
try {
    $chaveHoje = 'gemini_tokens_' . date('Y-m-d');
    $hoje = json_decode(getConfig($chaveHoje) ?? '{}', true) ?: [];
    $primeiroDia = date('Y-m-01');
    $stmt = $db->query("SELECT chave, valor FROM config WHERE chave LIKE 'gemini_tokens_%' ORDER BY chave DESC LIMIT 31");
    $mesIn = 0; $mesOut = 0; $mesChamadas = 0;
    foreach ($stmt->fetchAll() as $r) {
        $dia = str_replace('gemini_tokens_', '', $r['chave']);
        if ($dia < $primeiroDia) continue;
        $d = json_decode($r['valor'], true) ?: [];
        $mesIn += $d['in'] ?? 0; $mesOut += $d['out'] ?? 0; $mesChamadas += $d['calls'] ?? 0;
    }
    $chamadasHoje = $hoje['calls'] ?? 0;
    $custoHojeBrl = geminiCustoEstimadoBrl($hoje['in'] ?? 0, $hoje['out'] ?? 0);
    $custoMesBrl  = geminiCustoEstimadoBrl($mesIn, $mesOut);
    check('IA (Gemini/OpenAI)', 'Tokens hoje', $chamadasHoje > 0 ? 'ok' : 'info',
        number_format(($hoje['in'] ?? 0) + ($hoje['out'] ?? 0), 0, ',', '.') . ' tokens',
        "{$chamadasHoje} chamada(s) · ≈ R$ " . number_format($custoHojeBrl, 2, ',', '.') . ' (estimado, modelo principal)');
    check('IA (Gemini/OpenAI)', 'Tokens no mês', 'info', number_format($mesIn + $mesOut, 0, ',', '.') . ' tokens',
        "{$mesChamadas} chamada(s) · ≈ R$ " . number_format($custoMesBrl, 2, ',', '.') . ' (estimado, modelo principal)');
} catch (Throwable $e) {
    check('IA (Gemini/OpenAI)', 'Tokens', 'info', 'Sem dados ainda', '');
}

// ── 5. GOOGLE DRIVE ───────────────────────────────────────────────────────
$drive = new GoogleDrive();
if (!$drive->hasCredentials()) {
    check('Google Drive', 'Credenciais', 'warn', 'Ausentes', 'config/google_drive_credentials.json (drop manual via SSH)');
} else {
    check('Google Drive', 'Credenciais', 'ok', $drive->getCredentialEmail(), 'config/google_drive_credentials.json');
    try {
        $auth = $drive->authenticate();
        check('Google Drive', 'Autenticação (JWT)', $auth ? 'ok' : 'error', $auth ? 'Token obtido' : 'Falhou', $auth ? '' : 'Verifique a service account e a API habilitada no Google Cloud');
    } catch (Throwable $e) {
        check('Google Drive', 'Autenticação (JWT)', 'error', 'Erro', $e->getMessage());
    }
}
try {
    $nDocsDrive = (int)$db->query("SELECT COUNT(*) FROM oportunidade_documentos WHERE drive_file_id IS NOT NULL AND drive_file_id != ''")->fetchColumn();
    $nClientesComPasta = (int)$db->query("SELECT COUNT(*) FROM clientes WHERE drive_folder_id IS NOT NULL AND drive_folder_id != ''")->fetchColumn();
    check('Google Drive', 'Documentos no Drive', 'info', "{$nDocsDrive} arquivo(s)", "{$nClientesComPasta} cliente(s) com pasta criada");
} catch (Throwable $e) {}

// ── 6. ZAPSIGN ─────────────────────────────────────────────────────────────
$zapsignToken = getConfig('zapsign_api_token') ?: '';
if (!$zapsignToken) {
    check('ZapSign', 'Configuração', 'warn', 'Não configurada', 'Configurações → ZapSign');
} else {
    check('ZapSign', 'Configuração', 'ok', 'Configurada', '');
    try {
        $r = zapsignRequest('GET', '/docs/?page=1');
        if ($r['code'] === 200) check('ZapSign', 'Conectividade', 'ok', 'Conectado', '');
        elseif (in_array($r['code'], [401, 403], true)) check('ZapSign', 'Conectividade', 'error', 'Token inválido', '');
        else check('ZapSign', 'Conectividade', 'warn', "HTTP {$r['code']}", '');
    } catch (Throwable $e) {
        check('ZapSign', 'Conectividade', 'error', 'Erro de conexão', $e->getMessage());
    }
}
// 30/10/2026, "está entrando leads de venda pro comercial" — oportunidade
// de COMPRA dos últimos 3 dias com cara de lead de venda (telefone com
// negociação de venda, ou 1ª mensagem falando de promissória/formulário).
try {
    $suspeitos = $db->query("
        SELECT o.id, c.nome, c.telefone, u.nome AS consultor
        FROM oportunidades o JOIN clientes c ON c.id = o.cliente_id
        LEFT JOIN usuarios u ON u.id = o.responsavel_id
        WHERE o.created_at >= datetime('now','localtime','-3 days')
          AND (EXISTS (SELECT 1 FROM vendas v WHERE v.comprador_telefone = c.telefone)
               OR EXISTS (SELECT 1 FROM whatsapp_mensagens m WHERE m.telefone = c.telefone AND m.direcao = 'in'
                          AND m.created_at >= o.created_at
                          AND (lower(m.mensagem) LIKE '%promiss%' OR m.mensagem LIKE '%cód. FC%' OR lower(m.mensagem) LIKE '%formul%rio da fastcar%')))
        ORDER BY o.id DESC LIMIT 20
    ")->fetchAll();
    if ($suspeitos) {
        check('Vendas', 'Leads de venda que caíram na compra (3 dias)', 'warn', count($suspeitos) . ' encontrado(s)',
            implode(' | ', array_map(fn($r) => '#' . $r['id'] . ' ' . ($r['nome'] ?: $r['telefone']) . ' → ' . ($r['consultor'] ?: 'sem consultor'), $suspeitos))
            . ' — abra cada um e use "🛒 Mover pra vendas".');
    } else {
        check('Vendas', 'Leads de venda que caíram na compra (3 dias)', 'ok', 'Nenhum', '');
    }
    $numVendasCfg = normalizarTelefone((string)getConfig('vendas_whatsapp_numero'));
    check('Vendas', 'Número do botão do formulário', $numVendasCfg ? 'info' : 'warn',
        $numVendasCfg ?: 'não configurado',
        'Quem preenche o formulário clica e cai NESTE número. Tem que ser o WhatsApp de VENDAS (instância "Vendas"), nunca o de compra — senão o lead cai no comercial. Configurações → Formulário de vendas.');
} catch (Throwable $e) {
}
// Tempo dos últimos envios de áudio pelo WhatsApp Box (29/10/2026, "gravo e
// depois demora 20 segundos") — envio_provedor = Evolution/Z-API convertendo
// e mandando; drive = cópia pro CRM (hoje já roda depois de responder o navegador).
$logAudioTiming = __DIR__ . '/../storage/logs/whatsapp_audio_timing.log';
if (is_file($logAudioTiming)) {
    $linhasAudio = array_slice(@file($logAudioTiming, FILE_IGNORE_NEW_LINES) ?: [], -5);
    if ($linhasAudio) {
        $ultAudio = end($linhasAudio);
        preg_match('/envio_provedor=([\d.]+)s/', $ultAudio, $mEnv);
        $segEnv = isset($mEnv[1]) ? (float)$mEnv[1] : 0;
        check('WhatsApp', 'Envio de áudio (último)', $segEnv > 10 ? 'warn' : 'ok',
            'provedor ' . number_format($segEnv, 1, ',', '') . 's',
            implode(' | ', array_map(fn($l) => preg_replace('/telefone=\d+ /', '', $l), $linhasAudio)));
    }
}
// Tentativas de envio de contrato que falharam nas últimas 24h
// (storage/logs/zapsign_envio.log, gravado por zapsignCriarDocumentoEAssinatura()).
$logZapsignEnvio = __DIR__ . '/../storage/logs/zapsign_envio.log';
if (is_file($logZapsignEnvio)) {
    $linhasZs = array_slice(@file($logZapsignEnvio, FILE_IGNORE_NEW_LINES) ?: [], -300);
    $limiteZs = date('Y-m-d H:i:s', time() - 86400);
    $falhasZs = array_values(array_filter($linhasZs, function ($l) use ($limiteZs) {
        return preg_match('/^\[([^\]]+)\] (falhou|sem_token|nao_registrado) /', $l, $m) && $m[1] >= $limiteZs;
    }));
    if ($falhasZs) {
        check('ZapSign', 'Envios com falha (24h)', 'warn', count($falhasZs) . ' falha(s)', mb_substr(end($falhasZs), 0, 300));
    } else {
        check('ZapSign', 'Envios com falha (24h)', 'ok', 'Nenhuma', '');
    }
}
try {
    $porStatus = $db->query("SELECT status, COUNT(*) AS n FROM contratos GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
    if ($porStatus) {
        $partes = [];
        foreach ($porStatus as $st => $n) $partes[] = "{$st}: {$n}";
        check('ZapSign', 'Contratos', 'info', array_sum($porStatus) . ' no total', implode(' · ', $partes));
    } else {
        check('ZapSign', 'Contratos', 'info', 'Nenhum gerado ainda', '');
    }
} catch (Throwable $e) {}

// ── 7. E-MAIL (GMAIL API) ─────────────────────────────────────────────────
// 15/09/2026: trocado de Brevo pra Gmail API — reaproveita a MESMA
// credencial do Google Drive (ver seção 5 acima), só muda o escopo/sub do
// JWT. Sem chamada em paralelo com as outras (seção 11) de propósito: o
// handshake de domain-wide delegation é 2 passos (JWT assinado + troca por
// token), não dá pra encaixar no mesmo curl_multi de request única.
$emailFrom = getConfig('email_from') ?: '';
if (!$emailFrom) {
    check('E-mail (Gmail)', 'Remetente', 'warn', 'Não configurado', 'Configurações → E-mail');
} elseif (!$drive->hasCredentials()) {
    check('E-mail (Gmail)', 'Credenciais', 'warn', 'Ausentes', 'Mesma credencial do Google Drive — ver seção acima');
} else {
    try {
        $tokenGmail = mailAutenticar($emailFrom);
        check('E-mail (Gmail)', 'Autenticação (delegação de domínio)', $tokenGmail ? 'ok' : 'error',
            $tokenGmail ? "Token obtido pra {$emailFrom}" : 'Falhou',
            $tokenGmail ? '' : 'Verifique a delegação em todo o domínio (Workspace Admin) com o escopo gmail.send pra essa service account');
    } catch (Throwable $e) {
        check('E-mail (Gmail)', 'Autenticação (delegação de domínio)', 'error', 'Erro', $e->getMessage());
    }
}

// ── 8. BACKUP ─────────────────────────────────────────────────────────────
$locaisBanco = glob(BACKUP_DIR . '/backup_db_*.db') ?: [];
if ($locaisBanco) {
    usort($locaisBanco, fn($a, $b) => filemtime($b) - filemtime($a));
    $dias = round((time() - filemtime($locaisBanco[0])) / 86400, 1);
    check('Backup', 'Banco (local)', $dias <= 1 ? 'ok' : ($dias <= 3 ? 'warn' : 'error'), date('d/m/Y H:i', filemtime($locaisBanco[0])), tempoAtras(filemtime($locaisBanco[0])));
} else {
    check('Backup', 'Banco (local)', 'warn', 'Nenhum backup ainda', 'cron/backup_db.php ou botão manual em Backup');
}
$locaisZip = glob(BACKUP_DIR . '/backup_completo_*.zip') ?: [];
if ($locaisZip) {
    usort($locaisZip, fn($a, $b) => filemtime($b) - filemtime($a));
    $dias = round((time() - filemtime($locaisZip[0])) / 86400, 1);
    check('Backup', 'Completo (local)', $dias <= 1 ? 'ok' : ($dias <= 3 ? 'warn' : 'error'), date('d/m/Y H:i', filemtime($locaisZip[0])), tempoAtras(filemtime($locaisZip[0])));
} else {
    check('Backup', 'Completo (local)', 'warn', 'Nenhum backup ainda', 'cron/backup.php ou botão manual em Backup');
}
$driveUltimo = getConfig('drive_backup_ultimo');
if (!$drive->hasCredentials()) {
    check('Backup', 'Envio ao Drive', 'warn', 'Drive não configurado', '');
} elseif (getConfig('drive_backup_ativo') === '0') {
    check('Backup', 'Envio ao Drive', 'warn', 'Desativado', 'Configurações → Backup automático');
} elseif ($driveUltimo) {
    $ts = strtotime($driveUltimo);
    $dias = round((time() - $ts) / 86400, 1);
    check('Backup', 'Envio ao Drive', $dias <= 1 ? 'ok' : ($dias <= 3 ? 'warn' : 'error'), date('d/m/Y H:i', $ts), tempoAtras($ts));
} else {
    check('Backup', 'Envio ao Drive', 'warn', 'Nunca executado', 'cron/backup_drive.php ou botão manual em Backup');
}

// ── 9. CRONS (frescor do log) ─────────────────────────────────────────────
$cronsEsperados = [
    'Follow-up'          => ['storage/logs/followup.log', 40],
    'ZapSign sync'       => ['storage/logs/zapsign_sync.log', 10],
    'Backup do banco'    => ['storage/logs/backup_db.log', 8 * 60],
    'Backup completo'    => ['storage/logs/backup.log', 26 * 60],
    'Backup Drive'       => ['storage/logs/backup_drive.log', 26 * 60],
];
foreach ($cronsEsperados as $nome => [$rel, $maxGapMin]) {
    $caminho = $basePath . '/' . $rel;
    if (!file_exists($caminho)) {
        check('Crons', $nome, 'warn', 'Sem log ainda', "Confirme o crontab: install/setup_crontab.sh — {$rel}");
        continue;
    }
    $gapMin = round((time() - filemtime($caminho)) / 60);
    $st = $gapMin <= $maxGapMin ? 'ok' : ($gapMin <= $maxGapMin * 3 ? 'warn' : 'error');
    check('Crons', $nome, $st, date('d/m H:i', filemtime($caminho)), tempoAtras(filemtime($caminho)));
}
// Cobrança automática (só quando ligada).
if (getConfig('cobranca_auto_ativa') === '1') {
    $cobRun = (int)getConfig('cobranca_auto_ultimo_run');
    $cobSt = $cobRun && (time() - $cobRun) <= 30 * 60 ? 'ok' : 'error';
    $cobLote = explode('|', (string)getConfig('cobranca_auto_ultimo_lote'));
    $cobErro = (string)getConfig('cobranca_auto_ultimo_erro');
    check('Crons', 'Cobrança automática', $cobSt, $cobRun ? date('d/m H:i', $cobRun) : 'nunca rodou',
        ($cobLote[0] !== '' ? "Último lote {$cobLote[0]}: " . ($cobLote[1] ?? 0) . ' enviada(s), ' . ($cobLote[2] ?? 0) . ' falha(s)' : 'Nenhum lote ainda')
        . ($cobErro !== '' ? " — último erro: {$cobErro}" : ''));
}
$deployLog = $basePath . '/storage/logs/deploy_' . date('Y-m') . '.log';
if (file_exists($deployLog)) {
    check('Crons', 'Deploy automático', 'info', date('d/m H:i', filemtime($deployLog)), tempoAtras(filemtime($deployLog)) . ' (último push aplicado)');
} else {
    check('Crons', 'Deploy automático', 'info', 'Sem deploy via webhook ainda', 'Só aparece depois do 1º push com o webhook configurado');
}

// ── 10. FILA DE LEADS ──────────────────────────────────────────────────────
try {
    $disponiveis = (int)$db->query("SELECT COUNT(*) FROM usuarios WHERE disponivel = 1 AND bloqueado = 0")->fetchColumn();
    $plantao = (int)$db->query("SELECT COUNT(*) FROM usuarios WHERE plantao_fim_expediente = 1 AND bloqueado = 0")->fetchColumn();
    if ($disponiveis > 0) {
        check('Fila de leads', 'Consultores disponíveis', 'ok', (string)$disponiveis, 'Recebendo lead normalmente');
    } elseif ($plantao > 0) {
        check('Fila de leads', 'Consultores disponíveis', 'warn', '0 disponíveis', "{$plantao} em plantão — leads caem no plantão");
    } else {
        check('Fila de leads', 'Consultores disponíveis', 'error', '0 disponíveis, 0 em plantão', 'NINGUÉM recebe lead novo agora');
    }
} catch (Throwable $e) {
    check('Fila de leads', 'Consultores disponíveis', 'warn', 'Erro ao consultar', $e->getMessage());
}

// ── 11. CHAMADAS HTTP REAIS EM PARALELO (timeout curto) ───────────────────
$mh = curl_multi_init();
$reqs = [];
$addReq = function (string $key, string $url, array $opts = []) use (&$mh, &$reqs) {
    $ch = curl_init($url);
    curl_setopt_array($ch, array_replace([CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6], $opts));
    curl_multi_add_handle($mh, $ch);
    $reqs[$key] = $ch;
};

if (!$zapiMetaDesativado && $zapiInst && $zapiTok) {
    $headers = ['Content-Type: application/json'];
    if ($zapiCli) $headers[] = 'client-token: ' . $zapiCli;
    $addReq('zapi', zapiBaseUrl() . "/instances/{$zapiInst}/token/{$zapiTok}/status", [CURLOPT_HTTPHEADER => $headers]);
}
if ($evoBase && $evoInstPrincipal && $evoKeyPrincipal) {
    $addReq('evolution_principal', $evoBase . '/instance/connectionState/' . rawurlencode($evoInstPrincipal),
        [CURLOPT_HTTPHEADER => ['apikey: ' . $evoKeyPrincipal]] + _evolutionCurlSslOpts());
}
if ($evoBase && $evoInstVendas && $evoKeyVendas) {
    $addReq('evolution_vendas', $evoBase . '/instance/connectionState/' . rawurlencode($evoInstVendas),
        [CURLOPT_HTTPHEADER => ['apikey: ' . $evoKeyVendas]] + _evolutionCurlSslOpts());
}
if ($evoBase && $evoInstFinanceiro && $evoKeyFinanceiro) {
    $addReq('evolution_financeiro', $evoBase . '/instance/connectionState/' . rawurlencode($evoInstFinanceiro),
        [CURLOPT_HTTPHEADER => ['apikey: ' . $evoKeyFinanceiro]] + _evolutionCurlSslOpts());
}
if ($evoBase && $evoInstOuvidoria && $evoKeyOuvidoria) {
    $addReq('evolution_ouvidoria', $evoBase . '/instance/connectionState/' . rawurlencode($evoInstOuvidoria),
        [CURLOPT_HTTPHEADER => ['apikey: ' . $evoKeyOuvidoria]] + _evolutionCurlSslOpts());
}
if ($geminiKey) {
    $addReq('gemini', geminiBaseUrl() . '/models?key=' . $geminiKey);
}
if ($openaiKey) {
    $addReq('openai', openaiBaseUrl() . '/models', [CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $openaiKey]]);
}

$running = null;
do { curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh, 0.3); } while ($running > 0);
$resultados = [];
foreach ($reqs as $key => $ch) {
    $resultados[$key] = ['resp' => curl_multi_getcontent($ch), 'code' => curl_getinfo($ch, CURLINFO_HTTP_CODE), 'err' => curl_error($ch)];
    curl_multi_remove_handle($mh, $ch);
    curl_close($ch);
}
curl_multi_close($mh);

if (isset($resultados['zapi'])) {
    $r = $resultados['zapi'];
    $d = json_decode($r['resp'] ?: '{}', true);
    if ($r['err']) check('WhatsApp (Z-API)', 'Status da instância', 'error', 'Erro de conexão', $r['err']);
    elseif ($r['code'] === 200 && !empty($d['connected'])) check('WhatsApp (Z-API)', 'Status da instância', 'ok', 'Conectado', !empty($d['smartphoneConnected']) ? 'Smartphone vinculado' : '');
    elseif ($r['code'] === 200) check('WhatsApp (Z-API)', 'Status da instância', 'error', 'Desconectado', 'Reconecte no painel Z-API (QR Code)');
    else check('WhatsApp (Z-API)', 'Status da instância', 'warn', "HTTP {$r['code']}", '');
}
foreach (['evolution_principal' => 'principal', 'evolution_vendas' => 'vendas', 'evolution_financeiro' => 'financeiro', 'evolution_ouvidoria' => 'ouvidoria'] as $evoKey => $evoLabel) {
    if (!isset($resultados[$evoKey])) continue;
    $r = $resultados[$evoKey];
    $d = json_decode($r['resp'] ?: '{}', true);
    $estado = $d['instance']['state'] ?? $d['state'] ?? null;
    if ($r['err']) check('WhatsApp (Evolution)', "Status da instância ({$evoLabel})", 'error', 'Erro de conexão', $r['err']);
    elseif ($estado === 'open') check('WhatsApp (Evolution)', "Status da instância ({$evoLabel})", 'ok', 'Conectado (pareado)', '');
    elseif ($estado === 'connecting') check('WhatsApp (Evolution)', "Status da instância ({$evoLabel})", 'warn', 'Aguardando QR code', '');
    elseif ($r['code'] === 200) check('WhatsApp (Evolution)', "Status da instância ({$evoLabel})", 'error', 'Desconectado', "Estado: " . ($estado ?: 'desconhecido'));
    elseif (in_array($r['code'], [401, 403], true)) check('WhatsApp (Evolution)', "Status da instância ({$evoLabel})", 'error', 'API key inválida', '');
    else check('WhatsApp (Evolution)', "Status da instância ({$evoLabel})", 'warn', "HTTP {$r['code']}", '');
}
if (isset($resultados['gemini'])) {
    $r = $resultados['gemini'];
    if ($r['err']) check('IA (Gemini/OpenAI)', 'Gemini — conectividade', 'error', 'Erro de conexão', $r['err']);
    elseif ($r['code'] === 200) check('IA (Gemini/OpenAI)', 'Gemini — conectividade', 'ok', 'Conectado', '');
    elseif (in_array($r['code'], [401, 403], true)) check('IA (Gemini/OpenAI)', 'Gemini — conectividade', 'error', 'Chave inválida', '');
    elseif ($r['code'] === 429) check('IA (Gemini/OpenAI)', 'Gemini — conectividade', 'warn', 'Cota excedida (429)', '');
    else check('IA (Gemini/OpenAI)', 'Gemini — conectividade', 'warn', "HTTP {$r['code']}", '');
}
// 03/12/2026 — a conectividade acima só lista modelos (passa mesmo sem
// crédito). Leitura de documento/foto grava o último erro real aqui.
if ($geminiKey) {
    $errMidia = (string)(getConfig('gemini_midia_ultimo_erro') ?? '');
    if ($errMidia === '') {
        check('IA (Gemini/OpenAI)', 'Gemini — leitura de documentos/fotos', 'ok', 'Sem erro registrado', '');
    } else {
        [$quandoErr, $msgErr] = array_pad(explode('|', $errMidia, 2), 2, '');
        check('IA (Gemini/OpenAI)', 'Gemini — leitura de documentos/fotos', 'error',
            'Falhou em ' . date('d/m H:i', strtotime($quandoErr) ?: time()),
            $msgErr . ' — se for crédito/cota, confira o pagamento no Google AI Studio. Some sozinho na próxima leitura que funcionar.');
    }
}
if (isset($resultados['openai'])) {
    $r = $resultados['openai'];
    if ($r['err']) check('IA (Gemini/OpenAI)', 'OpenAI — conectividade', 'error', 'Erro de conexão', $r['err']);
    elseif ($r['code'] === 200) check('IA (Gemini/OpenAI)', 'OpenAI — conectividade', 'ok', 'Conectado', '');
    elseif ($r['code'] === 401) check('IA (Gemini/OpenAI)', 'OpenAI — conectividade', 'error', 'Chave inválida', '');
    else check('IA (Gemini/OpenAI)', 'OpenAI — conectividade', 'warn', "HTTP {$r['code']}", '');
}

// ── 12. ERROS RECENTES ────────────────────────────────────────────────────
$errorLogPath = ini_get('error_log');
if ($errorLogPath && file_exists($errorLogPath) && is_readable($errorLogPath)) {
    $tamanho = filesize($errorLogPath);
    $fp = fopen($errorLogPath, 'r');
    fseek($fp, -min($tamanho, 8000), SEEK_END);
    $chunk = fread($fp, 8000);
    fclose($fp);
    $linhas = array_filter(explode("\n", $chunk), fn($l) =>
        str_contains($l, 'Fatal error') || str_contains($l, 'Parse error') ||
        str_contains($l, 'Uncaught Error') || str_contains($l, 'Uncaught Exception'));
    $recentes = array_slice(array_values($linhas), -5);
    if ($recentes) {
        check('Erros', 'Erros recentes', 'warn', count($linhas) . ' encontrado(s) (últimos 5 abaixo)', basename($errorLogPath));
        foreach ($recentes as $linha) {
            // 28/10/2026 — o corte em 140 caracteres escondia ONDE foi o erro
            // (arquivo:linha fica no fim da linha do log). Mensagem + local separados.
            $msgErro = preg_replace('/^\[[^\]]*\]\s*/', '', trim($linha));
            $local = '';
            if (preg_match('/ in (\/\S+?):(\d+)(?: \[([^\]]*)\])?/', $msgErro, $mLoc)) {
                $local = str_replace(dirname(__DIR__) . '/', '', $mLoc[1]) . ':' . $mLoc[2] . (!empty($mLoc[3]) ? ' — ' . $mLoc[3] : '');
            } elseif (preg_match('/called in (\/\S+) on line (\d+)/', $msgErro, $mLoc)) {
                $local = str_replace(dirname(__DIR__) . '/', '', $mLoc[1]) . ':' . $mLoc[2];
            }
            preg_match('/^\[([^\]]*)\]/', trim($linha), $mData);
            $msgErro = preg_replace('/ in \/\S+?:\d+.*$/', '', $msgErro);
            check('Erros', 'Erro' . (!empty($mData[1]) ? ' ' . substr($mData[1], 0, 20) : ''), 'error', mb_strimwidth($msgErro, 0, 220, '…'), $local);
        }
    } else {
        check('Erros', 'Erros recentes', 'ok', 'Nenhum erro fatal', basename($errorLogPath));
    }
} else {
    check('Erros', 'Erros recentes', 'info', 'error_log do PHP não configurado/legível', 'ini_get("error_log")');
}

// 12/11/2026 — mídia que não salva / mensagem que a IA não respondeu: mostra
// as últimas linhas dos logs do WhatsApp aqui (sem SSH não tinha como ver).
$logsWpp = [
    'Mídia (WhatsApp)' => dirname(__DIR__) . '/storage/logs/whatsapp_midia_debug.log',
    'Webhook Evolution' => dirname(__DIR__) . '/storage/logs/whatsapp_evolution_webhook_' . date('Y-m-d') . '.log',
];
foreach ($logsWpp as $rotulo => $arq) {
    if (!is_readable($arq) || filesize($arq) === 0) {
        check('Logs WhatsApp', $rotulo, 'ok', 'Nenhum registro', basename($arq));
        continue;
    }
    $fp = fopen($arq, 'r');
    fseek($fp, -min(filesize($arq), 6000), SEEK_END);
    $linhas = array_values(array_filter(array_map('trim', explode("\n", (string)fread($fp, 6000)))));
    fclose($fp);
    $ultimas = array_slice($linhas, -4);
    check('Logs WhatsApp', $rotulo, 'info', count($ultimas) . ' registro(s) mais recente(s) abaixo', basename($arq) . ' · ' . date('d/m H:i', filemtime($arq)));
    foreach ($ultimas as $l) {
        check('Logs WhatsApp', '↳', 'warn', mb_strimwidth($l, 0, 300, '…'), '');
    }
}

// ── RENDER ─────────────────────────────────────────────────────────────────
$totalOk    = count(array_filter($checks, fn($c) => $c['status'] === 'ok'));
$totalWarn  = count(array_filter($checks, fn($c) => $c['status'] === 'warn'));
$totalError = count(array_filter($checks, fn($c) => $c['status'] === 'error'));
$totalInfo  = count(array_filter($checks, fn($c) => $c['status'] === 'info'));
$globalSt   = $totalError > 0 ? 'error' : ($totalWarn > 0 ? 'warn' : 'ok');
$labelStatus = ['ok' => '✅ OK', 'warn' => '⚠️ Atenção', 'error' => '❌ Erro', 'info' => 'ℹ️ Info'];
$classeStatus = ['ok' => 'badge-ok', 'warn' => 'badge-aviso', 'error' => 'badge-atraso', 'info' => 'badge-info'];
?>
<!doctype html>
<html lang="pt-br">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Saúde do sistema — Fastcar CRM</title>
<link rel="stylesheet" href="/admin/assets/style.css?v=<?= @filemtime(__DIR__ . '/assets/style.css') ?: 1 ?>">
<link rel="stylesheet" href="/admin/assets/mobile.css?v=<?= @filemtime(__DIR__ . '/assets/mobile.css') ?: 1 ?>">
<script src="/admin/assets/mobile.js?v=<?= @filemtime(__DIR__ . '/assets/mobile.js') ?: 1 ?>" defer></script>
<?php include __DIR__ . '/_pwa_head.php'; ?>
</head>
<body>
<?php include __DIR__ . '/_impersonando_banner.php'; ?>
<?php include __DIR__ . '/_topbar.php'; ?>

<main>
<div class="card stat-card <?= $globalSt === 'ok' ? 'sucesso' : ($globalSt === 'warn' ? '' : 'alerta') ?>" style="margin-bottom:16px">
    <div class="valor"><?= $globalSt === 'ok' ? '✅ Sistema saudável' : ($globalSt === 'warn' ? '⚠️ Atenção necessária' : '❌ Problemas detectados') ?></div>
    <div class="rotulo">Verificado em <?= date('d/m/Y \à\s H:i:s') ?> — <?= $totalOk ?> ok · <?= $totalWarn ?> atenção · <?= $totalError ?> erro(s)</div>
    <p style="margin-top:10px"><a href="/admin/saude.php">🔄 Verificar novamente</a></p>
</div>

<div class="stat-grid">
    <div class="stat-card sucesso"><div class="valor"><?= $totalOk ?></div><div class="rotulo">✅ OK</div></div>
    <div class="stat-card <?= $totalWarn > 0 ? '' : 'neutro' ?>"><div class="valor"><?= $totalWarn ?></div><div class="rotulo">⚠️ Atenção</div></div>
    <div class="stat-card <?= $totalError > 0 ? 'alerta' : 'neutro' ?>"><div class="valor"><?= $totalError ?></div><div class="rotulo">❌ Erro</div></div>
    <div class="stat-card neutro"><div class="valor"><?= $totalInfo ?></div><div class="rotulo">ℹ️ Info</div></div>
</div>

<?php
$grupos = [];
foreach ($checks as $c) $grupos[$c['grupo']][] = $c;
foreach ($grupos as $grupo => $itens):
    $temErro = (bool)array_filter($itens, fn($c) => $c['status'] === 'error');
    $temAviso = (bool)array_filter($itens, fn($c) => $c['status'] === 'warn');
    $icone = $temErro ? '❌' : ($temAviso ? '⚠️' : '✅');
?>
<div class="card">
    <h3><?= $icone ?> <?= e($grupo) ?></h3>
    <table class="tabela-oportunidades">
        <tbody>
        <?php foreach ($itens as $item): ?>
            <tr>
                <td style="width:220px"><?= e($item['nome']) ?></td>
                <td style="width:130px"><span class="badge <?= $classeStatus[$item['status']] ?>"><?= $labelStatus[$item['status']] ?></span></td>
                <td style="font-weight:600"><?= e($item['valor']) ?></td>
                <td style="color:#666;font-size:13px"><?= e($item['detalhe']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endforeach; ?>
</main>
<?php include __DIR__ . '/_pwa_register.php'; ?>
<?php include __DIR__ . '/_notify.php'; ?>
<?php include __DIR__ . '/_scroll_restore.php'; ?>
<?php include __DIR__ . '/_acao_popup.php'; ?>
<?php include __DIR__ . '/_confirm_dialog.php'; ?>
<?php include __DIR__ . '/_zapi_status.php'; ?>
</body>
</html>
