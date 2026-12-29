<?php
/**
 * 🏦 Departamento de quitação (18/12/2026, mockup aprovado). Ver
 * includes/quitacao.php. Perfil `quitacao` cai direto aqui (siloed em
 * _bootstrap.php); super_admin também entra; supervisor só acompanha.
 *
 * Lista: cards por situação (clicáveis), filtros, busca, Excel.
 * Detalhe (?id=): dados do financiamento (editáveis), documentos (ver/anexar),
 * marcar quitado (com data e valor pago — vai pro sino do Financeiro).
 */
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../includes/quitacao.php';
require_once __DIR__ . '/../includes/xlsx.php';

if (!podeAcessarQuitacao()) {
    http_response_code(403);
    exit('Acesso restrito ao Departamento de quitação.');
}
$db = getDB();
$podeAgir = in_array($_SESSION['admin_perfil'] ?? '', ['super_admin', 'quitacao'], true);
$meId = (int)$_SESSION['admin_id'];
$meNome = (string)$_SESSION['admin_nome'];
$erro = '';
$sucesso = '';
$id = (int)($_GET['id'] ?? 0);

// ── Ações ────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $opId = (int)($_POST['oportunidade_id'] ?? 0);
    $acao = (string)($_POST['acao'] ?? '');
    $v = $opId ? quitacaoBuscarVeiculo($opId) : null;
    // 29/12/2026, "todas informações já preenchida trava tudo" — a pasta já
    // está fechada: campo já preenchido e documento já enviado não mudam
    // sem a senha do supervisor (mesmo destrave da pasta de compra).
    $qtDestravado = $opId ? edicaoDestravada('oportunidade', $opId) : null;
    if ($podeAgir && $acao === 'destravar_edicao' && $id && validateCSRF($_POST['csrf_token'] ?? '')) {
        $rD = destravarEdicaoComSenhaSupervisor('oportunidade', $id, (int)($_POST['supervisor_id'] ?? 0), (string)($_POST['senha_supervisor'] ?? ''));
        if ($rD['ok']) { header('Location: /admin/quitacao.php?id=' . $id); exit; }
        $erro = $rD['erro'];
    } elseif (!$podeAgir) {
        http_response_code(403);
        exit('Seu perfil só acompanha o Departamento de quitação.');
    } elseif (!validateCSRF($_POST['csrf_token'] ?? '')) {
        $erro = 'Sessão expirada, recarregue a página e tente de novo.';
    } elseif (!$v) {
        $erro = 'Veículo não encontrado (ou sem financiamento registrado).';
    } elseif ($acao === 'salvar_financiamento') {
        $banco = trim(clean((string)($_POST['banco_financiamento'] ?? '')));
        $num = trim(clean((string)($_POST['contrato_financiamento_numero'] ?? '')));
        $saldo = valorMonetario($_POST['saldo_financiamento_atual'] ?? null);
        $parcela = valorMonetario($_POST['valor_parcela'] ?? null);
        $restantes = ($_POST['parcelas_restantes'] ?? '') === '' ? null : max(0, (int)$_POST['parcelas_restantes']);
        $atraso = max(0, (int)($_POST['parcelas_atraso'] ?? 0));
        if (!$qtDestravado) {
            // Sem destrave: só preenche o que está vazio; o que já tem valor fica.
            $vz = fn($x) => $x === null || $x === '' || (is_numeric($x) && (float)$x == 0.0);
            $mudou = [];
            foreach (['banco_financiamento' => $banco, 'contrato_financiamento_numero' => $num, 'saldo_financiamento_atual' => $saldo,
                      'valor_parcela' => $parcela, 'parcelas_restantes' => $restantes, 'parcelas_atraso' => $atraso] as $c => $novo) {
                if (!$vz($v[$c] ?? null) && (string)$v[$c] !== (string)$novo && !(is_numeric($v[$c]) && is_numeric($novo) && (float)$v[$c] == (float)$novo)) $mudou[] = $c;
            }
            if ($mudou) {
                http_response_code(403);
                auditoriaRegistrar('edicao_bloqueada_contrato', $meId, $meNome, 'oportunidade', $opId, 'Quitação — campos travados: ' . implode(', ', $mudou));
                $erro = '🔒 Pasta fechada — dado já preenchido não pode ser alterado. Pra corrigir, destrave com a senha do supervisor.';
            }
        } else {
            auditoriaRegistrar('edicao_contrato_assinado', $meId, $meNome, 'oportunidade', $opId, 'Quitação — financiamento editado (liberado com senha de ' . $qtDestravado['por'] . ')');
        }
        if (empty($erro)) {
        $db->prepare("UPDATE oportunidades SET banco_financiamento = ?, contrato_financiamento_numero = ?, saldo_financiamento_atual = ?,
                valor_parcela = ?, parcelas_restantes = ?, parcelas_atraso = ?, updated_at = datetime('now','localtime') WHERE id = ?")
           ->execute([$banco, $num, $saldo, $parcela, $restantes, $atraso, $opId]);
        $obs = 'Quitação: dados do financiamento atualizados' . ($saldo !== null ? ' — saldo ' . qtMoeda($saldo) : '') . '.';
        $db->prepare("INSERT INTO oportunidade_historico (oportunidade_id, etapa_anterior, etapa_nova, responsavel_id, observacao) VALUES (?, 'fechado', 'fechado', ?, ?)")
           ->execute([$opId, $meId, $obs]);
        auditoriaRegistrar('quitacao_financiamento_editado', $meId, $meNome, 'oportunidade', $opId, $obs);
        $sucesso = 'Dados do financiamento salvos.';
        }
    } elseif ($acao === 'anexar_documento') {
        $tipo = (string)($_POST['tipo'] ?? '');
        $stJa = $db->prepare("SELECT 1 FROM oportunidade_documentos WHERE oportunidade_id = ? AND tipo = ? AND (COALESCE(arquivo_url,'') != '' OR COALESCE(drive_file_id,'') != '')");
        $stJa->execute([$opId, $tipo]);
        $qtJaTinha = (bool)$stJa->fetchColumn();
        if (!in_array($tipo, QUITACAO_DOCUMENTOS_UPLOAD, true)) {
            $erro = 'Tipo de documento inválido.';
        } elseif (!$qtDestravado && !in_array($tipo, ['procuracao', 'boleto_quitacao', 'termo_quitacao'], true) && $qtJaTinha) {
            http_response_code(403);
            auditoriaRegistrar('edicao_bloqueada_contrato', $meId, $meNome, 'oportunidade', $opId, 'Quitação — substituir documento travado: ' . $tipo);
            $erro = '🔒 Esse documento já foi enviado e a pasta está fechada. Pra substituir, destrave com a senha do supervisor.';
        } else {
            garantirLinhasDocumentosObrigatorios($opId);
            $r = salvarUploadDocumento($opId, $tipo, $_FILES['arquivo'] ?? ['error' => UPLOAD_ERR_NO_FILE], false);
            if ($r['ok'] ?? false) {
                auditoriaRegistrar('documento_anexado', $meId, $meNome, 'oportunidade', $opId,
                    'Documento "' . QUITACAO_DOCUMENTOS[$tipo] . '" ' . ($qtJaTinha ? 'substituído' : 'anexado') . ' pelo Departamento de quitação'
                    . ($qtDestravado ? " (liberado com senha de {$qtDestravado['por']})" : '') . '.');
                $sucesso = QUITACAO_DOCUMENTOS[$tipo] . ' anexado.';
            } else {
                $erro = $r['erro'] ?: 'Escolha o arquivo antes de enviar.';
            }
        }
    } elseif ($acao === 'marcar_quitado') {
        $data = (string)($_POST['data'] ?? '');
        $valor = valorMonetario($_POST['valor_quitacao'] ?? null);
        $dt = DateTime::createFromFormat('Y-m-d', $data);
        if (!$dt || $dt->format('Y-m-d') !== $data || $data > date('Y-m-d')) {
            $erro = 'Informe a data da quitação (não pode ser no futuro).';
        } elseif ($v['financiamento_quitado']) {
            $erro = 'Esse financiamento já está marcado como quitado.';
        } else {
            $db->prepare("UPDATE oportunidades SET financiamento_quitado = 1, financiamento_quitado_em = ?,
                    valor_quitacao = COALESCE(?, valor_quitacao), updated_at = datetime('now','localtime') WHERE id = ?")
               ->execute([$data . ' ' . date('H:i:s'), $valor, $opId]);
            $veic = frotaPrazoDescricaoVeiculo($v);
            $obs = '✅ Financiamento quitado em ' . $dt->format('d/m/Y') . ($valor !== null ? ' — valor pago ' . qtMoeda($valor) : '') . ' (Departamento de quitação).';
            $db->prepare("INSERT INTO oportunidade_historico (oportunidade_id, etapa_anterior, etapa_nova, responsavel_id, observacao) VALUES (?, 'fechado', 'fechado', ?, ?)")
               ->execute([$opId, $meId, $obs]);
            auditoriaRegistrar('quitacao_registrada', $meId, $meNome, 'oportunidade', $opId, $veic . ' — ' . $obs);
            // Financeiro e super admin ficam sabendo pra lançar o pagamento (nunca lançado sozinho).
            $dest = $db->query("SELECT id FROM usuarios WHERE bloqueado = 0 AND perfil IN ('super_admin','financeiro')")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($dest as $uid) {
                if ((int)$uid === $meId) continue;
                criarNotificacao((int)$uid, 'quitacao_registrada', '🏦 Financiamento quitado',
                    $veic . ($valor !== null ? ' — ' . qtMoeda($valor) : '') . '. Confira e lance no financeiro.', '/admin/financeiro-lancamentos.php');
            }
            $sucesso = 'Financiamento marcado como quitado. O Financeiro foi avisado pra lançar o pagamento.';
        }
    } elseif ($acao === 'desfazer_quitado') {
        $db->prepare("UPDATE oportunidades SET financiamento_quitado = 0, financiamento_quitado_em = NULL, updated_at = datetime('now','localtime') WHERE id = ?")
           ->execute([$opId]);
        $obs = '↩️ Quitação desfeita (Departamento de quitação) — financiamento volta a constar em aberto.';
        $db->prepare("INSERT INTO oportunidade_historico (oportunidade_id, etapa_anterior, etapa_nova, responsavel_id, observacao) VALUES (?, 'fechado', 'fechado', ?, ?)")
           ->execute([$opId, $meId, $obs]);
        auditoriaRegistrar('quitacao_desfeita', $meId, $meNome, 'oportunidade', $opId, $obs);
        $sucesso = 'Quitação desfeita.';
    } else {
        $erro = 'Ação desconhecida.';
    }
    if ($erro === '' && $sucesso !== '') {
        // Envio rápido feito direto da lista volta pra lista (mesmo filtro), não pro detalhe.
        $voltar = (string)($_POST['voltar'] ?? '');
        if (preg_match('#^/admin/quitacao\.php(\?[^\r\n]*)?$#', $voltar) && !str_contains($voltar, 'id=')) {
            header('Location: ' . $voltar . (str_contains($voltar, '?') ? '&' : '?') . 'ok=' . urlencode($sucesso));
            exit;
        }
        header('Location: /admin/quitacao.php?id=' . $opId . '&ok=' . urlencode($sucesso));
        exit;
    }
    $id = $opId;
}
if (isset($_GET['ok'])) $sucesso = mb_substr(clean((string)$_GET['ok']), 0, 200);

// ── Lista ────────────────────────────────────────────────────────────────
$todos = quitacaoListarVeiculos();
$resumo = quitacaoResumo($todos);
$filtro = array_key_exists($_GET['f'] ?? '', QUITACAO_FILTROS) ? (string)$_GET['f'] : 'abertos';
$bancoFiltro = trim((string)($_GET['banco'] ?? ''));
$q = trim((string)($_GET['q'] ?? ''));
$lista = quitacaoFiltrar($todos, $filtro, $bancoFiltro, $q);
$bancos = quitacaoBancos($todos);
$ordemSit = ['vencido' => 0, 'vencendo' => 1, 'risco' => 2, 'aberto' => 3, 'busca' => 4, 'quitado' => 5];
usort($lista, fn($a, $b) => [$ordemSit[$a['situacao']], -$a['dias']] <=> [$ordemSit[$b['situacao']], -$b['dias']]);

if (isset($_GET['excel'])) {
    $linhas = [[['v' => 'Departamento de quitação — ' . QUITACAO_FILTROS[$filtro], 's' => 'titulo']], [],
        array_map(fn($c) => ['v' => $c, 's' => 'cab'], ['Veículo', 'Placa', 'Vendedor original', 'Telefone', 'Banco', 'Nº contrato',
            'Saldo atual', 'Parcela', 'Parcelas restantes', 'Meses com a Fastcar', 'Prazo de quitação até', 'Situação',
            'Contrato de financiamento', 'Procuração', 'Quitado em', 'Valor pago na quitação'])];
    foreach ($lista as $r) {
        $linhas[] = [trim($r['veiculo_marca'] . ' ' . $r['veiculo_modelo'] . ' ' . $r['veiculo_ano']), (string)$r['veiculo_placa'],
            (string)$r['cliente_nome'], (string)$r['cliente_telefone'], (string)$r['banco_financiamento'], (string)$r['contrato_financiamento_numero'],
            ['v' => $r['saldo_financiamento_atual'] !== null ? (float)$r['saldo_financiamento_atual'] : null, 's' => 'moeda'],
            ['v' => $r['valor_parcela'] !== null ? (float)$r['valor_parcela'] : null, 's' => 'moeda'],
            $r['parcelas_restantes'] !== null ? (int)$r['parcelas_restantes'] : '',
            round($r['dias'] / 30.44, 1), ['v' => $r['prazo_ate'], 's' => 'data'], strip_tags($r['situacao_rotulo']),
            $r['doc_contrato_fin'] ? 'sim' : 'não', $r['doc_procuracao'] ? 'sim' : 'não',
            ['v' => $r['financiamento_quitado_em'] ? substr($r['financiamento_quitado_em'], 0, 10) : null, 's' => 'data'],
            ['v' => $r['valor_quitacao'] !== null ? (float)$r['valor_quitacao'] : null, 's' => 'moeda']];
    }
    $x = new XlsxSimples();
    $x->aba('Quitação', [32, 10, 28, 16, 18, 18, 14, 12, 10, 10, 14, 20, 12, 10, 12, 14], $linhas);
    $bytes = $x->gerar();
    auditoriaRegistrar('quitacao_excel', $meId, $meNome, 'usuario', $meId, 'Excel do Departamento de quitação (' . count($lista) . ' veículo(s)).');
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="quitacao_' . date('Y-m-d') . '.xlsx"');
    header('Content-Length: ' . strlen($bytes));
    header('Cache-Control: private, no-store');
    echo $bytes;
    exit;
}

$det = $id ? quitacaoBuscarVeiculo($id) : null;
$docs = $det ? quitacaoDocumentosVeiculo($id) : [];
$destravarAlvo = ['tipo' => 'oportunidade', 'id' => (int)$id];
$destravarAtivo = $det ? edicaoDestravada('oportunidade', (int)$id) : null;
$qtTravado = $det && !$destravarAtivo;
// Campo já preenchido fica só leitura (pasta fechada); vazio dá pra preencher.
$qtRo = fn($val) => ($qtTravado && $val !== null && $val !== '' && !(is_numeric($val) && (float)$val == 0.0)) ? ' readonly title="🔒 Já preenchido — pasta fechada"' : '';
$historico = [];
if ($det) {
    $st = $db->prepare("SELECT h.created_at, h.observacao, u.nome FROM oportunidade_historico h LEFT JOIN usuarios u ON u.id = h.responsavel_id
        WHERE h.oportunidade_id = ? AND (h.observacao LIKE '%uita%' OR h.observacao LIKE '%busca e apreens%') ORDER BY h.id DESC LIMIT 15");
    $st->execute([$id]);
    $historico = $st->fetchAll();
}

$link = function (array $mudar) use ($filtro, $bancoFiltro, $q): string {
    $p = array_filter(array_merge(['f' => $filtro, 'banco' => $bancoFiltro, 'q' => $q], $mudar), fn($x) => $x !== '' && $x !== null);
    return '/admin/quitacao.php' . ($p ? '?' . http_build_query($p) : '');
};
$classeSit = ['quitado' => 'badge-ok', 'busca' => 'badge-atraso', 'vencido' => 'badge-atraso', 'vencendo' => 'badge-aviso', 'risco' => 'badge-atraso', 'aberto' => 'badge-info'];
$tbTitulo = $det ? 'Veículo #' . $id : null;
$tbPai = $det ? ['Quitação', '/admin/quitacao.php'] : null;
?>
<!doctype html>
<html lang="pt-br">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Departamento de quitação — Fastcar CRM</title>
<link rel="stylesheet" href="/admin/assets/style.css?v=<?= @filemtime(__DIR__ . '/assets/style.css') ?: 1 ?>">
<link rel="stylesheet" href="/admin/assets/mobile.css?v=<?= @filemtime(__DIR__ . '/assets/mobile.css') ?: 1 ?>">
<script src="/admin/assets/mobile.js?v=<?= @filemtime(__DIR__ . '/assets/mobile.js') ?: 1 ?>" defer></script>
<?php include __DIR__ . '/_pwa_head.php'; ?>
<style>
.qt-filtros { display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-end; }
.qt-filtros > * { flex: 1 1 180px; }
.qt-filtros .qt-acoes { flex: 0 0 auto; display: flex; gap: 8px; }
.qt-docs li { padding: 6px 0; border-bottom: 1px solid var(--borda); display: flex; justify-content: space-between; gap: 8px; flex-wrap: wrap; }
.qt-docs { list-style: none; padding: 0; margin: 0; }
.qt-falta { color: var(--vermelho); }
.qt-upload-rapido { margin: 6px 0 0; }
.qt-upload-btn { display: inline-flex; align-items: center; min-height: 36px; padding: 6px 10px; font-size: 13px; cursor: pointer; position: relative; overflow: hidden; }
.qt-upload-btn input[type=file] { position: absolute; inset: 0; opacity: 0; cursor: pointer; width: 100%; font-size: 16px; }
.qt-linha-risco td:first-child { border-left: 4px solid var(--vermelho); }
</style>
</head>
<body>
<?php include __DIR__ . '/_impersonando_banner.php'; ?>
<?php include __DIR__ . '/_topbar.php'; ?>
<main>
<?php if ($erro): ?><div class="alerta-erro"><?= e($erro) ?></div><?php endif; ?>
<?php if ($sucesso): ?><div class="alerta-sucesso"><?= e($sucesso) ?></div><?php endif; ?>

<?php if ($det): ?>
<?php $veicDet = frotaPrazoDescricaoVeiculo($det); ?>
<div class="card">
    <p><a href="<?= e($link([])) ?>">← Voltar pra lista</a></p>
    <h2>🏦 <?= e($veicDet) ?></h2>
    <p>
        <span class="badge <?= $classeSit[$det['situacao']] ?>"><?= e($det['situacao_rotulo']) ?></span>
        <?php if ($det['risco'] && $det['situacao'] !== 'risco'): ?> <span class="badge badge-atraso">🚨 Risco alto</span><?php endif; ?>
    </p>
    <div class="grid-2">
        <div>
            <p><strong>Vendedor original:</strong> <?= e($det['cliente_nome']) ?><br>
               <small><?= e($det['cliente_telefone']) ?><?= $det['cliente_cpf'] ? ' · CPF ' . e($det['cliente_cpf']) : '' ?></small></p>
            <p><strong>Com a Fastcar há:</strong> <?= (int)floor($det['dias'] / 30.44) ?> mês(es) (<?= (int)$det['dias'] ?> dias)</p>
            <p><strong>Prazo de quitação do contrato:</strong>
                <?php if ($det['prazo_ate']): ?>até <?= date('d/m/Y', strtotime($det['prazo_ate'])) ?> (<?= (int)$det['prazo_quitacao_meses'] ?> meses)
                <?php else: ?><span class="qt-falta">não informado no contrato de compra</span><?php endif; ?></p>
            <?php if ($det['comprador_nome']): ?><p><strong>Vendido para:</strong> <?= e($det['comprador_nome']) ?></p><?php endif; ?>
            <?php if ($det['busca_apreensao_em']): ?><p class="qt-falta">🚨 Sofreu busca e apreensão em <?= date('d/m/Y', strtotime($det['busca_apreensao_em'])) ?></p><?php endif; ?>
        </div>
        <div>
            <?php if ($det['financiamento_quitado']): ?>
                <p><strong>✅ Quitado em:</strong> <?= $det['financiamento_quitado_em'] ? date('d/m/Y', strtotime($det['financiamento_quitado_em'])) : '—' ?><br>
                <strong>Valor pago:</strong> <?= $det['valor_quitacao'] !== null ? qtMoeda((float)$det['valor_quitacao']) : '—' ?></p>
                <?php if ($podeAgir): ?>
                <form method="post" onsubmit="return confirmarAcao(this, 'Desfazer a quitação? O financiamento volta a constar em aberto.')">
                    <?= csrfField() ?>
                    <input type="hidden" name="acao" value="desfazer_quitado">
                    <input type="hidden" name="oportunidade_id" value="<?= (int)$id ?>">
                    <button type="submit" class="btn-texto perigo">↩️ Desfazer quitação</button>
                </form>
                <?php endif; ?>
            <?php elseif ($podeAgir): ?>
                <form method="post" onsubmit="return confirmarAcao(this, 'Marcar este financiamento como quitado?')">
                    <?= csrfField() ?>
                    <input type="hidden" name="acao" value="marcar_quitado">
                    <input type="hidden" name="oportunidade_id" value="<?= (int)$id ?>">
                    <label>Data da quitação</label>
                    <input type="date" name="data" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required>
                    <label>Valor pago ao banco (R$)</label>
                    <input type="text" inputmode="decimal" name="valor_quitacao" placeholder="Ex: 12.350,00">
                    <button type="submit">✅ Marcar como quitado</button>
                    <small>Avisa o Financeiro no sino pra lançar o pagamento (nada é lançado sozinho). Anexe o termo de quitação abaixo.</small>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="grid-2">
<div class="card">
    <h3>💳 Financiamento</h3>
    <?php if ($podeAgir && $qtTravado): ?><div class="aviso-travado" style="margin-bottom:10px;padding:10px 12px;border-radius:10px;background:var(--laranja-bg);border-left:4px solid var(--laranja)">🔒 <strong>Pasta fechada</strong> — o que já está preenchido fica travado; dá pra preencher só o que está vazio. Documento já enviado não é substituído.</div><?php endif; ?>
    <?php if ($podeAgir): include __DIR__ . '/_destravar_edicao.php'; endif; ?>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_financiamento">
        <input type="hidden" name="oportunidade_id" value="<?= (int)$id ?>">
        <fieldset <?= $podeAgir ? '' : 'disabled' ?> style="border:0;padding:0;margin:0">
        <label>Banco</label>
        <input type="text" name="banco_financiamento"<?= $qtRo($det['banco_financiamento']) ?> value="<?= e($det['banco_financiamento']) ?>">
        <label>Nº do contrato de financiamento</label>
        <input type="text" name="contrato_financiamento_numero"<?= $qtRo($det['contrato_financiamento_numero']) ?> value="<?= e($det['contrato_financiamento_numero']) ?>">
        <label>Saldo devedor atual (R$)</label>
        <input type="text" inputmode="decimal" name="saldo_financiamento_atual"<?= $qtRo($det['saldo_financiamento_atual']) ?> value="<?= $det['saldo_financiamento_atual'] !== null ? e(number_format((float)$det['saldo_financiamento_atual'], 2, ',', '.')) : '' ?>">
        <div class="grid-2">
            <div><label>Valor da parcela (R$)</label>
                <input type="text" inputmode="decimal" name="valor_parcela"<?= $qtRo($det['valor_parcela']) ?> value="<?= $det['valor_parcela'] !== null ? e(number_format((float)$det['valor_parcela'], 2, ',', '.')) : '' ?>"></div>
            <div><label>Parcelas restantes</label>
                <input type="number" inputmode="numeric" min="0" name="parcelas_restantes"<?= $qtRo($det['parcelas_restantes']) ?> value="<?= $det['parcelas_restantes'] !== null ? (int)$det['parcelas_restantes'] : '' ?>"></div>
        </div>
        <label>Parcelas em atraso</label>
        <input type="number" inputmode="numeric" min="0" name="parcelas_atraso"<?= $qtRo($det['parcelas_atraso']) ?> value="<?= (int)$det['parcelas_atraso'] ?>">
        <?php if ($podeAgir): ?><button type="submit">💾 Salvar</button><?php endif; ?>
        </fieldset>
    </form>
</div>

<div class="card">
    <h3>📎 Documentos</h3>
    <ul class="qt-docs">
    <?php foreach ($docs as $tipo => $d): ?>
        <li><span><?= e($d['rotulo']) ?></span>
            <?php if ($d['doc']): ?><a href="/admin/ver_documento.php?id=<?= (int)$d['doc']['id'] ?>" target="_blank" rel="noopener">✅ ver</a>
            <?php else: ?><span class="qt-falta">— não enviado</span><?php endif; ?></li>
    <?php endforeach; ?>
    </ul>
    <?php if ($podeAgir): ?>
    <form method="post" enctype="multipart/form-data" style="margin-top:12px">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="anexar_documento">
        <input type="hidden" name="oportunidade_id" value="<?= (int)$id ?>">
        <label>Anexar documento</label>
        <select name="tipo">
            <?php foreach (QUITACAO_DOCUMENTOS_UPLOAD as $t): if ($qtTravado && !empty($docs[$t]['doc']) && !in_array($t, ['procuracao', 'boleto_quitacao', 'termo_quitacao'], true)) continue; ?><option value="<?= e($t) ?>"><?= e(QUITACAO_DOCUMENTOS[$t]) ?></option><?php endforeach; ?>
        </select>
        <input type="file" name="arquivo" accept="image/*,application/pdf" required>
        <button type="submit">⬆️ Enviar</button>
        <small><?= $qtTravado ? '🔒 Só aparecem os documentos que ainda faltam.' : 'Enviar de novo um tipo que já existe substitui o arquivo anterior.' ?></small>
    </form>
    <?php endif; ?>
</div>
</div>

<?php if ($historico): ?>
<div class="card">
    <h3>🕘 Histórico da quitação</h3>
    <ul>
    <?php foreach ($historico as $h): ?>
        <li><small><?= date('d/m/Y H:i', strtotime($h['created_at'])) ?><?= $h['nome'] ? ' · ' . e($h['nome']) : '' ?></small><br><?= e($h['observacao']) ?></li>
    <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<?php else: ?>
<div class="card">
    <h2>🏦 Departamento de quitação</h2>
    <p><small>Todo veículo comprado com financiamento: contrato, procuração, prazo de quitação e risco de busca e apreensão num lugar só.
        <?= $podeAgir ? '' : 'Seu perfil só acompanha.' ?></small></p>
</div>
<div class="stat-grid">
    <a class="stat-card azul-forte" href="<?= e($link(['f' => 'abertos'])) ?>"><div class="valor"><?= $resumo['abertos'] ?></div>
        <div class="rotulo">Financiamentos em aberto<?= $resumo['saldo_aberto'] > 0 ? '<br><small>saldo ' . qtMoeda($resumo['saldo_aberto']) . '</small>' : '' ?></div></a>
    <a class="stat-card <?= $resumo['risco'] ? 'alerta' : 'neutro' ?>" href="<?= e($link(['f' => 'risco'])) ?>"><div class="valor"><?= $resumo['risco'] ?></div><div class="rotulo">🚨 Risco alto</div></a>
    <a class="stat-card <?= $resumo['prazo'] ? 'alerta' : 'neutro' ?>" href="<?= e($link(['f' => 'prazo'])) ?>"><div class="valor"><?= $resumo['prazo'] ?></div><div class="rotulo">⏰ Prazo vencendo/vencido</div></a>
    <a class="stat-card neutro" href="<?= e($link(['f' => 'sem_contrato'])) ?>"><div class="valor"><?= $resumo['sem_contrato'] ?></div><div class="rotulo">📄 Sem contrato de financiamento</div></a>
    <a class="stat-card neutro" href="<?= e($link(['f' => 'sem_procuracao'])) ?>"><div class="valor"><?= $resumo['sem_procuracao'] ?></div><div class="rotulo">✍️ Sem procuração</div></a>
    <a class="stat-card sucesso" href="<?= e($link(['f' => 'quitados'])) ?>"><div class="valor"><?= $resumo['quitados_mes'] ?></div><div class="rotulo">✅ Quitados este mês</div></a>
</div>

<div class="card">
    <form method="get" class="qt-filtros">
        <div><label>Buscar</label><input type="text" name="q" value="<?= e($q) ?>" placeholder="Placa, nome, banco, nº do contrato"></div>
        <div><label>Banco</label>
            <select name="banco"><option value="">Todos</option>
                <?php foreach ($bancos as $b): ?><option value="<?= e($b) ?>" <?= mb_strtolower($b) === mb_strtolower($bancoFiltro) ? 'selected' : '' ?>><?= e($b) ?></option><?php endforeach; ?>
            </select></div>
        <div><label>Situação</label>
            <select name="f"><?php foreach (QUITACAO_FILTROS as $k => $r): ?><option value="<?= $k ?>" <?= $k === $filtro ? 'selected' : '' ?>><?= e($r) ?></option><?php endforeach; ?></select></div>
        <div class="qt-acoes">
            <button type="submit">🔎 Filtrar</button>
            <a class="btn" href="<?= e($link(['excel' => '1'])) ?>">📗 Baixar Excel</a>
        </div>
    </form>
    <p><small>Mostrando <?= count($lista) ?> veículo(s) — <?= e(QUITACAO_FILTROS[$filtro]) ?>.</small></p>
    <table class="tabela-oportunidades">
        <thead><tr><th>Veículo</th><th>Vendedor original</th><th>Banco / contrato</th><th>Saldo</th><th>Prazo</th><th>Documentos</th><th>Situação</th><th></th></tr></thead>
        <tbody>
        <?php if (!$lista): ?><tr><td colspan="8">Nenhum veículo nesse filtro.</td></tr><?php endif; ?>
        <?php foreach ($lista as $r): ?>
            <tr class="<?= $r['risco'] ? 'qt-linha-risco' : '' ?>">
                <td><strong><?= e(trim($r['veiculo_marca'] . ' ' . $r['veiculo_modelo'] . ' ' . $r['veiculo_ano'])) ?></strong>
                    <?php if ($r['veiculo_placa']): ?><br><small><?= e(strtoupper($r['veiculo_placa'])) ?></small><?php endif; ?></td>
                <td><?= e($r['cliente_nome']) ?><br><small><?= e($r['cliente_telefone']) ?></small></td>
                <td><?= e($r['banco_financiamento'] ?: '—') ?><?php if ($r['contrato_financiamento_numero']): ?><br><small>nº <?= e($r['contrato_financiamento_numero']) ?></small><?php endif; ?></td>
                <td><?= $r['saldo_financiamento_atual'] !== null ? qtMoeda((float)$r['saldo_financiamento_atual']) : '—' ?>
                    <?php if ($r['valor_parcela'] !== null): ?><br><small><?= $r['parcelas_restantes'] !== null ? (int)$r['parcelas_restantes'] . 'x de ' : 'parcela ' ?><?= qtMoeda((float)$r['valor_parcela']) ?></small><?php endif; ?></td>
                <td><?= (int)floor($r['dias'] / 30.44) ?> mês(es) com a Fastcar
                    <?php if ($r['prazo_ate']): ?><br><small>quitar até <?= date('d/m/Y', strtotime($r['prazo_ate'])) ?></small><?php endif; ?></td>
                <td><small><?= $r['doc_contrato_fin'] ? '✅' : '<span class="qt-falta">❌</span>' ?> contrato<br>
                    <?= $r['doc_procuracao'] ? '✅' : '<span class="qt-falta">❌</span>' ?> procuração</small>
                    <?php if (!$r['doc_procuracao'] && $podeAgir): ?>
                    <form method="post" enctype="multipart/form-data" class="qt-upload-rapido">
                        <?= csrfField() ?>
                        <input type="hidden" name="acao" value="anexar_documento">
                        <input type="hidden" name="tipo" value="procuracao">
                        <input type="hidden" name="oportunidade_id" value="<?= (int)$r['id'] ?>">
                        <input type="hidden" name="voltar" value="<?= e($link([])) ?>">
                        <label class="btn qt-upload-btn"><span>⬆️ Subir procuração</span>
                            <input type="file" name="arquivo" accept="image/*,application/pdf" onchange="if(this.files.length){this.previousElementSibling.textContent='⏳ Enviando...';this.form.submit();}">
                        </label>
                    </form>
                    <?php endif; ?></td>
                <td><span class="badge <?= $classeSit[$r['situacao']] ?>"><?= e($r['situacao_rotulo']) ?></span></td>
                <td><a class="btn" href="<?= e($link(['id' => $r['id']])) ?>">Abrir</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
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
