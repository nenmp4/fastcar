<?php
/**
 * 🚦 Departamento de multas (18/12/2026, mockup aprovado). Ver
 * includes/multas.php. Perfil `multas` cai direto aqui (siloed em
 * _bootstrap.php); super_admin também entra; supervisor só acompanha.
 */
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../includes/multas.php';

if (!podeAcessarMultas()) {
    http_response_code(403);
    exit('Acesso restrito ao Departamento de multas.');
}
$podeAgir = in_array($_SESSION['admin_perfil'] ?? '', ['super_admin', 'multas'], true);
$meId = (int)$_SESSION['admin_id'];
$meNome = (string)$_SESSION['admin_nome'];
$erro = '';
$sucesso = '';
$filtrosMultas = ['abertas' => 'Em aberto', 'prazo7' => '⏳ Indicar até 7 dias', 'fastcar' => '🏢 Fastcar paga',
    'resolvidas' => '✅ Resolvidas', 'todas' => 'Todas'];

// 📄 IA lê a notificação (AJAX, 28/12/2026). Só lê e preenche — nunca registra sozinha.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'ler_notificacao') {
    header('Content-Type: application/json');
    if (!$podeAgir) { http_response_code(403); echo json_encode(['ok' => false, 'erro' => 'Seu perfil só acompanha.']); exit; }
    if (!validateCSRF($_POST['csrf_token'] ?? '')) { echo json_encode(['ok' => false, 'erro' => 'Sessão expirada, recarregue a página.']); exit; }
    $up = multasSalvarNotificacao($_FILES['notificacao'] ?? []);
    if (!$up['ok']) { echo json_encode($up); exit; }
    liberarSessao();
    $r = multasLerNotificacaoIA($up['arquivo']);
    echo json_encode(['ok' => true, 'arquivo' => $up['arquivo'], 'multas' => $r['multas'], 'aviso' => $r['erro'] ?? '']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = (string)($_POST['acao'] ?? '');
    if (!$podeAgir) {
        http_response_code(403);
        exit('Seu perfil só acompanha o Departamento de multas.');
    } elseif (!validateCSRF($_POST['csrf_token'] ?? '')) {
        $erro = 'Sessão expirada, recarregue a página e tente de novo.';
    } elseif ($acao === 'registrar') {
        try {
            $idNova = multasRegistrar([
                'placa' => $_POST['placa'] ?? '', 'data_infracao' => $_POST['data_infracao'] ?? '',
                'prazo_indicacao' => $_POST['prazo_indicacao'] ?? '', 'auto_infracao' => $_POST['auto_infracao'] ?? '',
                'orgao' => $_POST['orgao'] ?? '', 'descricao' => $_POST['descricao'] ?? '',
                'valor' => valorMonetario($_POST['valor'] ?? null), 'observacao' => $_POST['observacao'] ?? '',
                'notificacao_arquivo' => $_POST['notificacao_arquivo'] ?? '',
            ], $meId);
            $m = multasBuscar($idNova);
            auditoriaRegistrar('multa_registrada', $meId, $meNome, 'multa', $idNova,
                'Multa ' . $m['placa'] . ' de ' . date('d/m/Y', strtotime($m['data_infracao'])) . ' — condutor: '
                . (MULTAS_CONDUTOR_ROTULO[$m['condutor_tipo']] ?? '') . ($m['condutor_nome'] ? ' (' . $m['condutor_nome'] . ')' : ''));
            header('Location: /admin/multas.php?ok=' . urlencode('Multa registrada.') . '#multa-' . $idNova);
            exit;
        } catch (RuntimeException $e) {
            $erro = $e->getMessage();
        }
    } elseif ($acao === 'registrar_lote') {
        // Várias multas lidas da mesma notificação: registra todas com a mesma placa e o mesmo arquivo.
        $itens = json_decode((string)($_POST['itens'] ?? ''), true);
        $placaLote = (string)($_POST['placa'] ?? '');
        $criadas = [];
        $falhas = [];
        foreach (is_array($itens) ? array_slice($itens, 0, 20) : [] as $it) {
            if (!is_array($it)) continue;
            try {
                $idL = multasRegistrar([
                    'placa' => ($it['placa'] ?? '') !== '' ? $it['placa'] : $placaLote, 'data_infracao' => $it['data_infracao'] ?? '',
                    'prazo_indicacao' => $it['prazo_indicacao'] ?? '', 'auto_infracao' => $it['auto_infracao'] ?? '',
                    'orgao' => $it['orgao'] ?? '', 'descricao' => $it['descricao'] ?? '',
                    'valor' => is_numeric($it['valor'] ?? null) ? (float)$it['valor'] : null,
                    'notificacao_arquivo' => $_POST['notificacao_arquivo'] ?? '',
                ], $meId);
                $criadas[] = $idL;
                $mL = multasBuscar($idL);
                auditoriaRegistrar('multa_registrada', $meId, $meNome, 'multa', $idL,
                    'Multa ' . $mL['placa'] . ' de ' . date('d/m/Y', strtotime($mL['data_infracao'])) . ' (lida da notificação pela IA) — condutor: '
                    . (MULTAS_CONDUTOR_ROTULO[$mL['condutor_tipo']] ?? '') . ($mL['condutor_nome'] ? ' (' . $mL['condutor_nome'] . ')' : ''));
            } catch (RuntimeException $e) {
                $falhas[] = $e->getMessage();
            }
        }
        if ($criadas) {
            header('Location: /admin/multas.php?' . http_build_query(['f' => 'abertas', 'ok' => count($criadas) . ' multa(s) registrada(s).'
                . ($falhas ? ' Não registrei: ' . implode(' ', $falhas) : '')]) . '#multa-' . $criadas[0]);
            exit;
        }
        $erro = 'Nenhuma multa registrada. ' . implode(' ', $falhas);
    } elseif ($acao === 'status') {
        $idM = (int)($_POST['multa_id'] ?? 0);
        $status = (string)($_POST['status'] ?? '');
        if (multasMudarStatus($idM, $status, (string)($_POST['obs'] ?? ''))) {
            auditoriaRegistrar('multa_status', $meId, $meNome, 'multa', $idM, 'Multa #' . $idM . ' → ' . MULTAS_STATUS[$status]);
            header('Location: /admin/multas.php?' . http_build_query(['f' => $_POST['f'] ?? 'abertas', 'ok' => 'Multa atualizada: ' . MULTAS_STATUS[$status]]) . '#multa-' . $idM);
            exit;
        }
        $erro = 'Não deu pra atualizar essa multa.';
    } elseif ($acao === 'salvar_cnh') {
        $vendaId = (int)($_POST['venda_id'] ?? 0);
        if (multasSalvarCnh($vendaId, (string)($_POST['cnh'] ?? ''))) {
            auditoriaRegistrar('multa_cnh_preenchida', $meId, $meNome, 'venda', $vendaId, 'Nº da CNH do comprador preenchido pelo Departamento de multas.');
            header('Location: /admin/multas.php?' . http_build_query(['cnh' => $_POST['cnh_f'] ?? '', 'ok' => 'CNH salva.']) . '#cnhs');
            exit;
        }
        $erro = 'CNH inválida — o número tem pelo menos 9 dígitos.';
    } elseif ($acao === 'enviar_ouvidoria') {
        $vendaId = (int)($_POST['venda_id'] ?? 0);
        $multaId = (int)($_POST['multa_id'] ?? 0) ?: null;
        [$anexos, $erroAnexo] = multasLerAnexos($_FILES['anexos'] ?? []);
        // Notificação já salva na multa vai junto (marcado por padrão no modal).
        if ($erroAnexo === '' && $multaId && !empty($_POST['incluir_notificacao'])) {
            $mN = multasBuscar($multaId);
            if ($mN && multasArquivoNotificacaoValido((string)$mN['notificacao_arquivo'])) {
                $anexos[] = ['nome' => 'notificacao_multa_' . $multaId . '.' . pathinfo((string)$mN['notificacao_arquivo'], PATHINFO_EXTENSION),
                    'base64' => base64_encode((string)file_get_contents(UPLOADS_DIR . '/' . $mN['notificacao_arquivo']))];
            }
        }
        $r = $erroAnexo !== '' ? ['ok' => false, 'erro' => $erroAnexo]
            : multasEnviarPelaOuvidoria($vendaId, $multaId, (string)($_POST['texto'] ?? ''), $meId,
                $multaId ? '' : (string)($_POST['placa'] ?? ''), $multaId ? '' : (string)($_POST['data'] ?? ''), $anexos);
        if ($r['ok']) {
            $voltar = (string)($_POST['voltar'] ?? '');
            if (!preg_match('~^/admin/multas\.php(\?[^#]*)?(#[\w-]+)?$~', $voltar)) $voltar = '/admin/multas.php';
            [$base, $ancora] = array_pad(explode('#', $voltar, 2), 2, '');
            $msgOk = 'Mensagem enviada pelo WhatsApp da Ouvidoria'
                . (!empty($r['anexos_ok']) ? ' com ' . (int)$r['anexos_ok'] . ' anexo(s)' : '') . '.'
                . (!empty($r['anexos_falha']) ? ' ⚠️ Não foi: ' . implode(', ', $r['anexos_falha']) . '.' : '');
            if (!empty($r['multa_id'])) {
                $msgOk .= ' Multa #' . (int)$r['multa_id'] . ' em aberto até o cliente responder.';
                if (!$multaId) { $base = '/admin/multas.php?f=abertas'; $ancora = 'multa-' . (int)$r['multa_id']; }
            }
            $base .= (str_contains($base, '?') ? '&' : '?') . 'ok=' . urlencode($msgOk) . '&ouv=' . rawurlencode($r['telefone']);
            header('Location: ' . $base . ($ancora !== '' ? '#' . $ancora : ''));
            exit;
        }
        $erro = $r['erro'];
    } else {
        $erro = 'Ação desconhecida.';
    }
}
if (isset($_GET['ok'])) $sucesso = mb_substr(clean((string)$_GET['ok']), 0, 200);
$ouvTel = preg_replace('/\D/', '', (string)($_GET['ouv'] ?? ''));
$ouvAtiva = function_exists('evolutionConfiguredOuvidoria') && evolutionConfiguredOuvidoria();
/** Botão que abre o modal de mensagem pela Ouvidoria (só quem pode agir, com venda e telefone). */
$btnOuvidoria = function (int $vendaId, ?int $multaId, string $nome, string $telefone, string $texto, string $ancora, string $placa = '', string $data = '', bool $temNotif = false) use ($podeAgir, $ouvAtiva): string {
    if (!$podeAgir || $vendaId <= 0 || strlen(preg_replace('/\D/', '', $telefone)) < 10) return '';
    return '<button type="button" class="btn mt-ouv-btn"' . ($ouvAtiva ? '' : ' disabled title="Instância da Ouvidoria não configurada"')
        . ' data-venda="' . $vendaId . '" data-multa="' . (int)$multaId . '" data-nome="' . e($nome) . '" data-tel="' . e($telefone)
        . '" data-texto="' . e($texto) . '" data-ancora="' . e($ancora) . '" data-placa="' . e($placa) . '" data-data="' . e($data) . '" data-notif="' . ($temNotif ? '1' : '') . '">💬 Enviar pela Ouvidoria</button>';
};

// Consulta rápida (GET, só leitura).
$cPlaca = trim((string)($_GET['placa'] ?? ''));
$cData = (string)($_GET['data'] ?? date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $cData)) $cData = date('Y-m-d');
$consulta = null;
$consultou = $cPlaca !== '';
if ($consultou) $consulta = multasConsultarCondutor($cPlaca, $cData);

$filtro = array_key_exists($_GET['f'] ?? '', $filtrosMultas) ? (string)$_GET['f'] : 'abertas';
$q = trim((string)($_GET['q'] ?? ''));
$lista = multasListar($filtro, $q);
$resumo = multasResumo();
$soSemCnh = ($_GET['cnh'] ?? '') !== 'todos';
$cnhs = multasCnhCompradores($soSemCnh);
$classeStatus = ['aberta' => 'badge-atraso', 'recurso' => 'badge-aviso', 'indicada' => 'badge-info', 'paga' => 'badge-ok', 'fastcar_paga' => 'badge-ok', 'cancelada' => ''];
?>
<!doctype html>
<html lang="pt-br">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Departamento de multas — Fastcar CRM</title>
<link rel="stylesheet" href="/admin/assets/style.css?v=<?= @filemtime(__DIR__ . '/assets/style.css') ?: 1 ?>">
<link rel="stylesheet" href="/admin/assets/mobile.css?v=<?= @filemtime(__DIR__ . '/assets/mobile.css') ?: 1 ?>">
<script src="/admin/assets/mobile.js?v=<?= @filemtime(__DIR__ . '/assets/mobile.js') ?: 1 ?>" defer></script>
<?php include __DIR__ . '/_pwa_head.php'; ?>
<style>
.mt-consulta { background: var(--navy); color: #fff; }
.mt-consulta h2, .mt-consulta label { color: #fff; }
.mt-linha { display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-end; }
.mt-linha > div { flex: 1 1 160px; }
.mt-linha > .mt-btn { flex: 0 0 auto; }
.mt-res { background: #fff; color: var(--texto, #1f2937); border-radius: var(--raio); padding: 14px; margin-top: 12px; }
.mt-res.fastcar { border-left: 5px solid var(--laranja); }
.mt-res.comprador { border-left: 5px solid var(--verde); }
.mt-res.nao { border-left: 5px solid var(--vermelho); }
.mt-acoes { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
.mt-acoes form { margin: 0; }
.mt-acoes button, .mt-acoes .btn { margin-top: 0; }
.mt-falta { color: var(--vermelho); font-weight: 600; }
details.mt-mais summary { cursor: pointer; color: var(--azul); }
.mt-notif { margin-top: 10px; padding: 12px; border: 2px dashed var(--borda); border-radius: var(--raio); }
.mt-notif-item { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; padding: 8px 0; border-top: 1px solid var(--borda); }
.mt-notif-item div { min-width: 0; overflow-wrap: break-word; flex: 1 1 220px; }
.mt-notif-item button { margin-top: 0; }
</style>
</head>
<body>
<?php include __DIR__ . '/_impersonando_banner.php'; ?>
<?php include __DIR__ . '/_topbar.php'; ?>
<main>
<?php if ($erro): ?><div class="alerta-erro"><?= e($erro) ?></div><?php endif; ?>
<?php if ($sucesso): ?><div class="alerta-sucesso"><?= e($sucesso) ?><?php if ($ouvTel !== '' && ($_SESSION['admin_perfil'] ?? '') === 'super_admin'): ?> <a href="/admin/ouvidoria_inbox.php?telefone=<?= e($ouvTel) ?>">Abrir conversa →</a><?php endif; ?></div><?php endif; ?>

<div class="card mt-consulta">
    <h2>⚡ Consulta rápida — com quem estava o carro?</h2>
    <form method="get" class="mt-linha">
        <div><label>Placa</label><input type="text" id="mt-f-placa" name="placa" value="<?= e($cPlaca) ?>" placeholder="ABC1D23" required autocapitalize="characters"></div>
        <div><label>Data da infração</label><input type="date" name="data" value="<?= e($cData) ?>" max="<?= date('Y-m-d') ?>"></div>
        <div class="mt-btn"><button type="submit">🔎 Consultar</button></div>
    </form>
    <?php if ($consultou): ?>
        <?php if (!$consulta): ?>
            <div class="mt-res nao">❌ Placa <strong><?= e(multasNormalizarPlaca($cPlaca)) ?></strong> não está no sistema. Confira a placa da notificação.</div>
        <?php else: ?>
            <?php $tipoC = (string)$consulta['com']; ?>
            <div class="mt-res <?= $tipoC === 'comprador' ? 'comprador' : 'fastcar' ?>">
                <strong><?= e($consulta['veiculo']) ?> · <?= e(strtoupper((string)$consulta['placa'])) ?></strong><br>
                Em <?= date('d/m/Y', strtotime($cData)) ?> estava com:
                <strong><?= e($consulta['nome'] ?: MULTAS_CONDUTOR_ROTULO[$tipoC] ?? '—') ?></strong>
                <small>(<?= e(MULTAS_CONDUTOR_ROTULO[$tipoC] ?? $tipoC) ?><?= $consulta['desde'] ? ' desde ' . date('d/m/Y', strtotime($consulta['desde'])) : '' ?><?= $consulta['ate'] ? ' até ' . date('d/m/Y', strtotime($consulta['ate'])) : '' ?>)</small>
                <?php if ($tipoC === 'comprador'): ?>
                    <br>CPF <?= e($consulta['cpf'] ?: '—') ?> · CNH
                    <?= $consulta['cnh_ok'] ? '✅ ' . e($consulta['cnh']) : '<span class="mt-falta">⚠️ falta no cadastro</span>' ?>
                    · <?= e($consulta['telefone'] ?: 'sem telefone') ?>
                <?php elseif ($tipoC === 'fastcar'): ?>
                    <br>O carro estava no estoque — <strong>a Fastcar paga</strong> (ou indica quem estava usando).
                <?php else: ?>
                    <br>Antes de o carro ser da Fastcar — confira com o vendedor original.
                <?php endif; ?>
                <div class="mt-acoes">
                    <?php if ($tipoC === 'comprador' && $consulta['venda_id']): ?>
                        <a class="btn" href="/admin/indicacao_condutor.php?venda=<?= (int)$consulta['venda_id'] ?>" target="_blank" rel="noopener">🖨️ Formulário de indicação</a>
                        <?php if (!$consulta['cnh_ok'] && ($wa = multasLinkPedirCnh(['comprador_telefone' => $consulta['telefone'], 'comprador_nome' => $consulta['nome'], 'veiculo_marca' => $consulta['veiculo']]))): ?>
                            <a class="btn" href="<?= e($wa) ?>" target="_blank" rel="noopener">💬 Pedir CNH no WhatsApp</a>
                        <?php endif; ?>
                        <?= $btnOuvidoria((int)$consulta['venda_id'], null, (string)$consulta['nome'], (string)$consulta['telefone'],
                            multasTextoMensagemCondutor((string)$consulta['nome'], (string)$consulta['veiculo'], (string)$consulta['placa'], (bool)$consulta['cnh_ok'], ['data_infracao' => $cData]),
                            '/admin/multas.php?' . http_build_query(['placa' => $cPlaca, 'data' => $cData]), (string)$consulta['placa'], $cData) ?>
                    <?php endif; ?>
                    <?php if ($podeAgir): ?><a class="btn btn-primary" href="#registrar" onclick="document.getElementById('mt-registrar').open=true">➕ Registrar multa</a><?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<div class="stat-grid">
    <a class="stat-card <?= $resumo['abertas'] ? 'alerta' : 'neutro' ?>" href="?f=abertas"><div class="valor"><?= $resumo['abertas'] ?></div>
        <div class="rotulo">Multas em aberto<?= $resumo['valor_aberto'] > 0 ? '<br><small>' . multasMoeda($resumo['valor_aberto']) . '</small>' : '' ?></div></a>
    <a class="stat-card <?= $resumo['prazo7'] ? 'alerta' : 'neutro' ?>" href="?f=prazo7"><div class="valor"><?= $resumo['prazo7'] ?></div><div class="rotulo">⏳ Indicar condutor até 7 dias</div></a>
    <a class="stat-card <?= $resumo['sem_cnh'] ? 'alerta' : 'sucesso' ?>" href="#cnhs"><div class="valor"><?= $resumo['sem_cnh'] ?></div><div class="rotulo">🪪 Vendidos sem CNH</div></a>
    <a class="stat-card neutro" href="?f=fastcar"><div class="valor"><?= $resumo['fastcar'] ?></div><div class="rotulo">🏢 Fastcar paga</div></a>
    <a class="stat-card sucesso" href="?f=resolvidas"><div class="valor"><?= $resumo['resolvidas_mes'] ?></div><div class="rotulo">✅ Resolvidas no mês</div></a>
</div>

<?php if ($podeAgir): ?>
<div class="card" id="registrar">
    <details id="mt-registrar" <?= ($erro && ($_POST['acao'] ?? '') === 'registrar') || ($consulta && $podeAgir && isset($_GET['registrar'])) ? 'open' : '' ?>>
        <summary><strong>➕ Registrar multa</strong></summary>
        <div class="mt-notif">
            <label for="mt-notif-arq">📄 Subir notificação (foto, print ou PDF) — a IA lê e preenche</label>
            <input type="file" id="mt-notif-arq" accept="image/*,application/pdf">
            <div id="mt-notif-status"></div>
            <div id="mt-notif-lista"></div>
        </div>
        <form method="post" id="mt-form-registrar" style="margin-top:10px">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="registrar">
            <input type="hidden" name="notificacao_arquivo" id="mt-notif-rel" value="<?= e(multasArquivoNotificacaoValido((string)($_POST['notificacao_arquivo'] ?? '')) ? $_POST['notificacao_arquivo'] : '') ?>">
            <div class="grid-2">
                <div><label>Placa *</label><input type="text" name="placa" required value="<?= e($_POST['placa'] ?? ($consulta ? strtoupper((string)$consulta['placa']) : $cPlaca)) ?>"></div>
                <div><label>Data da infração *</label><input type="date" id="mt-f-data_infracao" name="data_infracao" required max="<?= date('Y-m-d') ?>" value="<?= e($_POST['data_infracao'] ?? ($consultou ? $cData : '')) ?>"></div>
                <div><label>Prazo pra indicar condutor</label><input type="date" id="mt-f-prazo_indicacao" name="prazo_indicacao" value="<?= e($_POST['prazo_indicacao'] ?? '') ?>"></div>
                <div><label>Valor (R$)</label><input type="text" inputmode="decimal" id="mt-f-valor" name="valor" placeholder="195,23" value="<?= e($_POST['valor'] ?? '') ?>"></div>
                <div><label>Nº do auto de infração</label><input type="text" id="mt-f-auto_infracao" name="auto_infracao" value="<?= e($_POST['auto_infracao'] ?? '') ?>"></div>
                <div><label>Órgão autuador</label><input type="text" id="mt-f-orgao" name="orgao" placeholder="DETRAN-SP, PRF, Prefeitura..." value="<?= e($_POST['orgao'] ?? '') ?>"></div>
            </div>
            <label>Infração</label><input type="text" id="mt-f-descricao" name="descricao" placeholder="Ex: excesso de velocidade até 20%" value="<?= e($_POST['descricao'] ?? '') ?>">
            <label>Observação</label><input type="text" name="observacao" value="<?= e($_POST['observacao'] ?? '') ?>">
            <button type="submit">💾 Registrar</button>
            <small>O condutor (com quem o carro estava no dia) é calculado na hora de registrar.</small>
        </form>
        <form method="post" id="mt-form-lote" style="display:none">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="registrar_lote">
            <input type="hidden" name="itens" id="mt-lote-itens">
            <input type="hidden" name="placa" id="mt-lote-placa">
            <input type="hidden" name="notificacao_arquivo" id="mt-lote-rel">
        </form>
    </details>
</div>
<?php endif; ?>

<div class="card">
    <h3>📋 Multas</h3>
    <nav class="etapas-nav">
        <?php foreach ($filtrosMultas as $k => $r): ?>
            <a href="?<?= e(http_build_query(['f' => $k, 'q' => $q])) ?>" class="<?= $k === $filtro ? 'ativo' : '' ?>"><?= e($r) ?></a>
        <?php endforeach; ?>
    </nav>
    <form method="get" class="mt-linha" style="margin:10px 0">
        <input type="hidden" name="f" value="<?= e($filtro) ?>">
        <div><input type="text" name="q" value="<?= e($q) ?>" placeholder="Buscar por placa, nº do auto ou condutor"></div>
        <div class="mt-btn"><button type="submit">🔎</button></div>
    </form>
    <table class="tabela-oportunidades">
        <thead><tr><th>Veículo</th><th>Infração</th><th>Condutor no dia</th><th>Prazo indicação</th><th>Situação</th><th>Ações</th></tr></thead>
        <tbody>
        <?php if (!$lista): ?><tr><td colspan="6">Nenhuma multa nesse filtro.</td></tr><?php endif; ?>
        <?php foreach ($lista as $m): ?>
            <?php $vencida = $m['status'] === 'aberta' && $m['prazo_indicacao'] && $m['prazo_indicacao'] < date('Y-m-d');
                  $perto = $m['status'] === 'aberta' && $m['prazo_indicacao'] && !$vencida && $m['prazo_indicacao'] <= date('Y-m-d', strtotime('+7 days'));
                  $cnhOkM = cnhNumeroPreenchido($m['comprador_cnh'] ?? ''); ?>
            <tr id="multa-<?= (int)$m['id'] ?>">
                <td><strong><?= e(trim(($m['veiculo_marca'] ?? '') . ' ' . ($m['veiculo_modelo'] ?? '')) ?: 'Placa fora do sistema') ?></strong><br><small><?= e($m['placa']) ?></small></td>
                <td><?= date('d/m/Y', strtotime($m['data_infracao'])) ?><?= $m['valor'] !== null ? ' · ' . multasMoeda((float)$m['valor']) : '' ?>
                    <?php if ($m['descricao']): ?><br><small><?= e($m['descricao']) ?></small><?php endif; ?>
                    <?php if ($m['auto_infracao']): ?><br><small>Auto <?= e($m['auto_infracao']) ?><?= $m['orgao'] ? ' · ' . e($m['orgao']) : '' ?></small><?php endif; ?>
                    <?php if (!empty($m['notificacao_arquivo'])): ?><br><a href="/admin/ver_notificacao_multa.php?id=<?= (int)$m['id'] ?>" target="_blank" rel="noopener">📄 Notificação</a><?php endif; ?></td>
                <td><?= e($m['condutor_nome'] ?: '—') ?><br><small><?= e(MULTAS_CONDUTOR_ROTULO[$m['condutor_tipo']] ?? $m['condutor_tipo']) ?>
                    <?php if ($m['condutor_tipo'] === 'comprador'): ?> · CNH <?= $cnhOkM ? '✅' : '<span class="mt-falta">⚠️ falta</span>' ?><?php endif; ?></small></td>
                <td><?= $m['prazo_indicacao'] ? date('d/m/Y', strtotime($m['prazo_indicacao'])) : '—' ?>
                    <?php if ($vencida): ?><br><span class="badge badge-atraso">prazo passou</span><?php elseif ($perto): ?><br><span class="badge badge-aviso">vence logo</span><?php endif; ?></td>
                <td><span class="badge <?= $classeStatus[$m['status']] ?? '' ?>"><?= e(MULTAS_STATUS[$m['status']] ?? $m['status']) ?></span>
                    <?php if ($m['observacao']): ?><br><small><?= nl2br(e($m['observacao'])) ?></small><?php endif; ?></td>
                <td>
                    <div class="mt-acoes">
                    <?php if ($m['condutor_tipo'] === 'comprador' && $m['venda_id']): ?>
                        <a class="btn" href="/admin/indicacao_condutor.php?venda=<?= (int)$m['venda_id'] ?>" target="_blank" rel="noopener">🖨️ Formulário</a>
                        <?php if (!$cnhOkM && ($wa = multasLinkPedirCnh($m + ['comprador_nome' => $m['condutor_nome']]))): ?><a class="btn" href="<?= e($wa) ?>" target="_blank" rel="noopener">💬 Pedir CNH</a><?php endif; ?>
                        <?= $btnOuvidoria((int)$m['venda_id'], (int)$m['id'], (string)$m['condutor_nome'], (string)$m['comprador_telefone'],
                            multasTextoMensagemCondutor((string)$m['condutor_nome'], trim(($m['veiculo_marca'] ?? '') . ' ' . ($m['veiculo_modelo'] ?? '')), (string)$m['placa'], $cnhOkM, $m),
                            '/admin/multas.php?' . http_build_query(['f' => $filtro, 'q' => $q]) . '#multa-' . (int)$m['id'], '', '', !empty($m['notificacao_arquivo'])) ?>
                    <?php endif; ?>
                    <?php if ($podeAgir && $m['status'] === 'aberta' && $m['condutor_tipo'] === 'comprador'): ?>
                        <form method="post" onsubmit="return confirmarAcao(this, 'O cliente aceitou a indicação de condutor? A multa vai pra Resolvidas.')">
                            <?= csrfField() ?>
                            <input type="hidden" name="acao" value="status">
                            <input type="hidden" name="multa_id" value="<?= (int)$m['id'] ?>">
                            <input type="hidden" name="f" value="<?= e($filtro) ?>">
                            <input type="hidden" name="status" value="indicada">
                            <input type="hidden" name="obs" value="✅ cliente aceitou a indicação de condutor.">
                            <button type="submit">✅ Cliente aceitou</button>
                        </form>
                    <?php endif; ?>
                    <?php if ($podeAgir): ?>
                        <details class="mt-mais"><summary>Mudar situação</summary>
                            <form method="post">
                                <?= csrfField() ?>
                                <input type="hidden" name="acao" value="status">
                                <input type="hidden" name="multa_id" value="<?= (int)$m['id'] ?>">
                                <input type="hidden" name="f" value="<?= e($filtro) ?>">
                                <select name="status"><?php foreach (MULTAS_STATUS as $k => $r): ?><option value="<?= $k ?>" <?= $k === $m['status'] ? 'selected' : '' ?>><?= e($r) ?></option><?php endforeach; ?></select>
                                <input type="text" name="obs" placeholder="Observação (opcional)">
                                <button type="submit">Salvar</button>
                            </form>
                        </details>
                    <?php endif; ?>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<div class="card" id="cnhs">
    <h3>🪪 CNHs dos compradores</h3>
    <p><small>Quem está com cada carro hoje. Corra atrás da CNH antes de chegar uma multa.</small></p>
    <nav class="etapas-nav">
        <a href="?cnh=#cnhs" class="<?= $soSemCnh ? 'ativo' : '' ?>">⚠️ Só sem CNH (<?= $resumo['sem_cnh'] ?>)</a>
        <a href="?cnh=todos#cnhs" class="<?= !$soSemCnh ? 'ativo' : '' ?>">Todos</a>
    </nav>
    <table class="tabela-oportunidades">
        <thead><tr><th>Comprador</th><th>Veículo</th><th>CNH</th><th>Ações</th></tr></thead>
        <tbody>
        <?php if (!$cnhs): ?><tr><td colspan="4"><?= $soSemCnh ? '🎉 Todo comprador já tem CNH no cadastro.' : 'Nenhum carro vendido/locado.' ?></td></tr><?php endif; ?>
        <?php foreach ($cnhs as $c): ?>
            <tr>
                <td><?= e($c['comprador_nome'] ?: '—') ?><br><small><?= e($c['comprador_telefone']) ?><?= ($c['tipo_contrato'] ?? '') === 'locacao' ? ' · 🔑 locação' : '' ?></small></td>
                <td><?= e(trim($c['veiculo_marca'] . ' ' . $c['veiculo_modelo'] . ' ' . $c['veiculo_ano'])) ?><br><small><?= e(strtoupper((string)$c['veiculo_placa'])) ?></small></td>
                <td><?= $c['cnh_ok'] ? '✅ ' . e($c['comprador_cnh']) : '<span class="mt-falta">⚠️ falta</span>' ?></td>
                <td><div class="mt-acoes">
                    <?php if (!$c['cnh_ok'] && $podeAgir): ?>
                        <form method="post" class="mt-linha">
                            <?= csrfField() ?>
                            <input type="hidden" name="acao" value="salvar_cnh">
                            <input type="hidden" name="venda_id" value="<?= (int)$c['venda_id'] ?>">
                            <input type="hidden" name="cnh_f" value="<?= $soSemCnh ? '' : 'todos' ?>">
                            <div><input type="text" inputmode="numeric" name="cnh" placeholder="Nº da CNH" required></div>
                            <div class="mt-btn"><button type="submit">💾</button></div>
                        </form>
                    <?php endif; ?>
                    <?php if (!$c['cnh_ok'] && ($wa = multasLinkPedirCnh($c))): ?><a class="btn" href="<?= e($wa) ?>" target="_blank" rel="noopener">💬 Pedir</a><?php endif; ?>
                    <?php if (!$c['cnh_ok']): ?><?= $btnOuvidoria((int)$c['venda_id'], null, (string)$c['comprador_nome'], (string)$c['comprador_telefone'],
                        multasTextoMensagemCondutor((string)$c['comprador_nome'], trim($c['veiculo_marca'] . ' ' . $c['veiculo_modelo']), (string)$c['veiculo_placa'], false, null),
                        '/admin/multas.php?' . http_build_query(['cnh' => $soSemCnh ? '' : 'todos']) . '#cnhs') ?><?php endif; ?>
                    <a class="btn" href="/admin/indicacao_condutor.php?venda=<?= (int)$c['venda_id'] ?>" target="_blank" rel="noopener">🖨️ Formulário</a>
                </div></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php if ($podeAgir): ?>
<script>
(function () {
    var arq = document.getElementById('mt-notif-arq');
    if (!arq) return;
    var st = document.getElementById('mt-notif-status'), lista = document.getElementById('mt-notif-lista');
    var csrf = document.querySelector('#mt-form-registrar input[name=csrf_token]').value;
    function esc(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }
    function br(d) { return d ? d.split('-').reverse().join('/') : ''; }
    function moeda(v) { return v == null ? '' : v.toFixed(2).replace('.', ','); }
    function preencher(m) {
        var set = function (n, v) { var el = document.getElementById('mt-f-' + n); if (el && v) el.value = v; };
        set('placa', m.placa); set('data_infracao', m.data_infracao); set('prazo_indicacao', m.prazo_indicacao);
        set('valor', moeda(m.valor)); set('auto_infracao', m.auto_infracao); set('orgao', m.orgao);
        set('descricao', m.descricao + (m.hora ? ' (' + m.hora + ')' : ''));
        document.getElementById('mt-f-descricao').scrollIntoView({behavior: 'smooth', block: 'center'});
    }
    arq.addEventListener('change', function () {
        if (!arq.files.length) return;
        var fd = new FormData();
        fd.append('acao', 'ler_notificacao'); fd.append('csrf_token', csrf); fd.append('notificacao', arq.files[0]);
        st.textContent = '⏳ A IA está lendo a notificação...'; lista.innerHTML = '';
        fetch('/admin/multas.php', {method: 'POST', body: fd, credentials: 'same-origin'})
            .then(function (r) { return r.json(); })
            .then(function (j) {
                if (!j.ok) { st.textContent = '❌ ' + (j.erro || 'Não deu pra ler.'); return; }
                document.getElementById('mt-notif-rel').value = j.arquivo;
                document.getElementById('mt-lote-rel').value = j.arquivo;
                var ms = j.multas || [];
                if (!ms.length) { st.textContent = '⚠️ ' + (j.aviso || 'Nada encontrado.') + ' O arquivo fica salvo junto da multa.'; return; }
                if (ms.length === 1) { preencher(ms[0]); st.textContent = '✅ A IA preencheu os campos — confira e clique em Registrar.'; return; }
                st.textContent = '✅ A IA achou ' + ms.length + ' multas. Registre todas de uma vez ou preencha uma por uma.';
                var h = '';
                ms.forEach(function (m, i) {
                    h += '<div class="mt-notif-item"><div><strong>' + esc(m.descricao || 'Multa') + '</strong><br><small>'
                        + esc(br(m.data_infracao) || 'sem data') + (m.hora ? ' ' + esc(m.hora) : '') + (m.auto_infracao ? ' · Auto ' + esc(m.auto_infracao) : '')
                        + (m.valor != null ? ' · R$ ' + esc(moeda(m.valor)) : '') + (m.placa ? ' · ' + esc(m.placa) : '') + '</small></div>'
                        + '<button type="button" class="btn" data-i="' + i + '">✏️ Preencher</button></div>';
                });
                h += '<button type="button" id="mt-lote-btn">➕ Registrar as ' + ms.length + ' multas</button>';
                lista.innerHTML = h;
                lista.querySelectorAll('button[data-i]').forEach(function (b) { b.addEventListener('click', function () { preencher(ms[+b.dataset.i]); }); });
                document.getElementById('mt-lote-btn').addEventListener('click', function () {
                    var placa = document.getElementById('mt-f-placa').value.trim();
                    var semPlaca = ms.some(function (m) { return !m.placa; });
                    if (semPlaca && placa.replace(/[^A-Za-z0-9]/g, '').length < 7) { alert('Preencha a placa no formulário (a notificação não mostra a placa de todas).'); return; }
                    document.getElementById('mt-lote-itens').value = JSON.stringify(ms);
                    document.getElementById('mt-lote-placa').value = placa;
                    var f = document.getElementById('mt-form-lote'), msg = 'Registrar as ' + ms.length + ' multas na placa ' + (placa || 'da notificação') + '?';
                    f.onsubmit = function () { return confirmarAcao(f, msg); };
                    f.requestSubmit();
                });
            })
            .catch(function (e) { console.error(e); st.textContent = '❌ Falha ao enviar o arquivo. Tente de novo.'; });
    });
})();
</script>
<?php endif; ?>
<?php if ($podeAgir): ?>
<dialog id="mt-ouv-modal" class="modal-lancamento">
    <form method="post" enctype="multipart/form-data">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.5rem">
            <h2 style="margin:0">💬 Mensagem pela Ouvidoria</h2>
            <button type="button" onclick="this.closest('dialog').close()" style="background:none;border:none;font-size:1.6rem;font-weight:700;cursor:pointer;line-height:1;padding:0 .25rem;color:var(--texto-suave)" aria-label="Fechar">&times;</button>
        </div>
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="enviar_ouvidoria">
        <input type="hidden" name="venda_id" id="mt-ouv-venda">
        <input type="hidden" name="multa_id" id="mt-ouv-multa">
        <input type="hidden" name="voltar" id="mt-ouv-voltar">
        <input type="hidden" name="placa" id="mt-ouv-placa">
        <input type="hidden" name="data" id="mt-ouv-data">
        <p>Para: <strong id="mt-ouv-para"></strong></p>
        <label>Mensagem (confira antes de enviar)</label>
        <textarea name="texto" id="mt-ouv-texto" rows="7" maxlength="2000" required style="width:100%"></textarea>
        <label>📎 Notificação da multa (foto ou PDF — pode escolher várias)</label>
        <label id="mt-ouv-notif-box" style="display:none;font-weight:400"><input type="checkbox" name="incluir_notificacao" id="mt-ouv-notif" value="1" checked> 📄 Mandar a notificação já salva nessa multa</label>
        <input type="file" name="anexos[]" id="mt-ouv-anexos" multiple accept="image/*,.pdf,.doc,.docx">
        <p><small id="mt-ouv-anexos-info">Opcional. Até <?= MULTAS_ANEXOS_MAX ?> arquivos, cada um vai numa mensagem depois do texto.</small></p>
        <p><small>Sai pelo número da Ouvidoria, assinada "Vitória (Ouvidoria)". A resposta do cliente cai na caixa da Ouvidoria.</small></p>
        <p id="mt-ouv-aviso"><small>📋 Ao enviar, a multa fica registrada como <strong>🔴 Em aberto</strong> (placa e data da consulta). Quando o cliente aceitar, clique em "✅ Cliente aceitou" na lista.</small></p>
        <button type="submit">📤 Enviar</button>
        <button type="button" class="btn-texto" onclick="this.closest('dialog').close()">Cancelar</button>
    </form>
</dialog>
<script>
(function () {
    var dlg = document.getElementById('mt-ouv-modal');
    if (!dlg) return;
    document.addEventListener('click', function (ev) {
        var b = ev.target.closest('.mt-ouv-btn');
        if (!b || b.disabled) return;
        document.getElementById('mt-ouv-venda').value = b.dataset.venda;
        document.getElementById('mt-ouv-multa').value = b.dataset.multa || '';
        document.getElementById('mt-ouv-voltar').value = b.dataset.ancora || '';
        document.getElementById('mt-ouv-placa').value = b.dataset.placa || '';
        document.getElementById('mt-ouv-data').value = b.dataset.data || '';
        document.getElementById('mt-ouv-notif-box').style.display = b.dataset.notif ? '' : 'none';
        document.getElementById('mt-ouv-notif').checked = !!b.dataset.notif;
        document.getElementById('mt-ouv-aviso').style.display = (b.dataset.multa && b.dataset.multa !== '0') ? 'none' : '';
        document.getElementById('mt-ouv-para').textContent = (b.dataset.nome || 'Condutor') + ' · ' + b.dataset.tel;
        document.getElementById('mt-ouv-texto').value = b.dataset.texto || '';
        document.getElementById('mt-ouv-anexos').value = '';
        document.getElementById('mt-ouv-anexos-info').textContent = 'Opcional. Até <?= MULTAS_ANEXOS_MAX ?> arquivos, cada um vai numa mensagem depois do texto.';
        dlg.showModal();
    });
    var LINHA = '\n\n📎 Segue em anexo a notificação.', LINHAS = '\n\n📎 Seguem em anexo as notificações.';
    document.getElementById('mt-ouv-anexos').addEventListener('change', function () {
        var t = document.getElementById('mt-ouv-texto'), n = this.files.length, total = 0;
        for (var i = 0; i < n; i++) total += this.files[i].size;
        t.value = t.value.replace(LINHA, '').replace(LINHAS, '') + (n === 1 ? LINHA : n > 1 ? LINHAS : '');
        document.getElementById('mt-ouv-anexos-info').textContent = n ? n + ' arquivo(s) · ' + (total / 1048576).toFixed(1) + ' MB' : 'Opcional.';
        if (n > <?= MULTAS_ANEXOS_MAX ?> || total > 80 * 1048576) { alert('Máximo <?= MULTAS_ANEXOS_MAX ?> arquivos e 80 MB por envio.'); this.value = ''; }
    });
    dlg.querySelector('form').addEventListener('submit', function () {
        var btn = this.querySelector('button[type=submit]');
        setTimeout(function () { btn.disabled = true; btn.textContent = 'Enviando...'; }, 0);
    });
})();
</script>
<?php endif; ?>
</main>
<?php include __DIR__ . '/_pwa_register.php'; ?>
<?php include __DIR__ . '/_notify.php'; ?>
<?php include __DIR__ . '/_scroll_restore.php'; ?>
<?php include __DIR__ . '/_acao_popup.php'; ?>
<?php include __DIR__ . '/_confirm_dialog.php'; ?>
<?php include __DIR__ . '/_zapi_status.php'; ?>
</body>
</html>
