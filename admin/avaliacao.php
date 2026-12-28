<?php
/**
 * Detalhe de uma avaliação/vistoria do veículo — checklist, km, fotos,
 * geração/envio do termo de entrega assinado. Ver includes/veiculo_avaliacoes.php
 * pro desenho completo do módulo.
 *
 * Permissões (dentro do módulo, já filtrado por requireAcessoAvaliacoes()):
 * - EDITAR o checklist (itens/km/observações/concluir/reabrir/gerar termo/
 *   fotos): o avaliador ATRIBUÍDO a esta avaliação, ou super_admin. Nunca
 *   supervisor (mesma regra geral do projeto: supervisor só acompanha) nem
 *   outro avaliador que não seja o atribuído.
 * - ATRIBUIR avaliador: super_admin/supervisor sempre; do lado da COMPRA,
 *   QUALQUER consultor (não só o responsável daquela oportunidade —
 *   23/09/2026, "permita qualquer consultor atribuir uma avaliação até
 *   super admin", confirmado direto que é só pro lado de compra); do lado
 *   da VENDA continua só o vendedor responsável daquela negociação
 *   específica (usuário confirmou manter como estava, "lado da compra").
 * - APROVAR foto pro catálogo de vendas: super_admin ou vendedor (é uma
 *   decisão de vendas, não de vistoria em si) — "as fotos que colher tem
 *   que vendedor aprovar para ia usar".
 */

require_once __DIR__ . '/_bootstrap.php';
requireAcessoAvaliacoes();

$perfil = $_SESSION['admin_perfil'];
$meuId = (int)$_SESSION['admin_id'];
$id = (int)($_GET['id'] ?? 0);

$av = buscarAvaliacao($id);
if (!$av) {
    http_response_code(404);
    exit('Avaliação não encontrada.');
}

$souAvaliadorAtribuido = souAvaliadorHabilitado() && (int)$av['avaliador_id'] === $meuId;
$podeEditarChecklist = $perfil === 'super_admin' || $souAvaliadorAtribuido;
// 16/11/2026, "toda vistoria bloquear campos depois de feita": concluída =
// checklist/KM/observações/mídia travados pra todo mundo. Só o super_admin
// reabre (fica na auditoria). Termo/assinatura continuam liberados.
$vistoriaTravada = $av['status'] === 'concluida';
$podeAlterarVistoria = $podeEditarChecklist && !$vistoriaTravada;

// Compra: QUALQUER consultor atribui (não só o responsável daquela
// oportunidade). Venda: continua só o vendedor responsável daquela
// negociação específica — usuário confirmou manter como estava.
$souConsultorNaCompra = $av['tipo'] === 'compra' && $perfil === 'consultor';
$souResponsavelDaVenda = $av['tipo'] === 'venda' && $perfil === 'vendedor' && (int)$av['venda_responsavel_id'] === $meuId;
$podeAtribuir = perfilVeTudo() || $souConsultorNaCompra || $souResponsavelDaVenda;

$podeAprovarFoto = $perfil === 'super_admin' || $perfil === 'vendedor';

$erro = '';
$sucesso = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    // Corpo maior que o limite do servidor — o PHP descarta tudo (sem POST nem FILES).
    $erro = 'Envio grande demais pro servidor — mande menos fotos/vídeos por vez.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRF($_POST['csrf_token'] ?? '')) {
        $erro = 'Sessão expirada, recarregue a página e tente de novo.';
    } else {
        $acao = (string)($_POST['acao'] ?? '');

        if ($acao === 'atribuir' && $podeAtribuir) {
            $novoAvaliadorId = (int)($_POST['avaliador_id'] ?? 0) ?: null;
            atribuirAvaliador($id, $novoAvaliadorId);
            $sucesso = $novoAvaliadorId ? 'Avaliador atribuído.' : 'Avaliador removido — vistoria voltou pra fila.';
        } elseif ($acao === 'atualizar_item' && $podeAlterarVistoria) {
            atualizarItemAvaliacao($id, (string)($_POST['item'] ?? ''), (string)($_POST['status'] ?? ''), (string)($_POST['observacao'] ?? ''));
            $sucesso = 'Item atualizado.';
        } elseif ($acao === 'salvar_km' && $podeAlterarVistoria) {
            $km = trim((string)($_POST['km_atual'] ?? ''));
            atualizarKmAvaliacao($id, $km === '' ? null : (int)preg_replace('/\D/', '', $km));
            $sucesso = 'Quilometragem salva.';
        } elseif ($acao === 'salvar_opcionais' && $podeAlterarVistoria && $av['tipo'] === 'compra') {
            // 28/12/2026, "nos opcionais la vistoria de entrada adicione
            // selecionar opcionais ir automático": o avaliador marca aqui e
            // vai direto pros opcionais do catálogo (mesmo campo do botão
            // "📝 Km e opcionais do catálogo" do Estoque).
            $tipoOpc = $av['tipo_veiculo'] === 'moto' ? 'moto' : 'carro';
            $itensO = array_values(array_intersect(array_keys(veiculoOpcionaisDoTipo($tipoOpc)), (array)($_POST['opcionais'] ?? [])));
            $dirO = $tipoOpc !== 'moto' && isset(VEICULO_DIRECAO[$_POST['direcao'] ?? '']) ? $_POST['direcao'] : '';
            $outrosO = mb_substr(trim(strip_tags((string)($_POST['opcionais_outros'] ?? ''))), 0, 200);
            $jsonO = ($itensO || $dirO !== '' || $outrosO !== '') ? json_encode(['itens' => $itensO, 'direcao' => $dirO, 'outros' => $outrosO], JSON_UNESCAPED_UNICODE) : '';
            getDB()->prepare("UPDATE oportunidades SET revenda_opcionais = ?, updated_at = datetime('now','localtime') WHERE id = ?")
                ->execute([$jsonO, (int)$av['oportunidade_id']]);
            $rotO = veiculoOpcionaisRotulos($jsonO);
            registrarHistoricoVistoria($id, $meuId, '✨ Opcionais marcados na vistoria #' . $id . ': ' . ($rotO ? implode(', ', $rotO) : 'nenhum') . ' (já valem no catálogo).');
            $sucesso = 'Opcionais salvos — já aparecem no catálogo e no link desse carro.';
        } elseif ($acao === 'salvar_observacoes' && $podeAlterarVistoria) {
            atualizarObservacoesGeraisAvaliacao($id, (string)($_POST['observacoes_gerais'] ?? ''));
            $sucesso = 'Observações salvas.';
        } elseif ($acao === 'concluir' && $podeAlterarVistoria) {
            concluirAvaliacao($id);
            $scoreConcl = veiculoAvaliacaoScore(listarItensAvaliacao($id));
            $partesHist = ['✅ Vistoria #' . $id . ' (' . ($av['tipo'] === 'venda' ? 'saída/venda' : 'entrada/compra') . ') concluída e travada'];
            if ($scoreConcl['percentual'] !== null) $partesHist[] = 'score ' . (int)$scoreConcl['percentual'] . '%';
            $kmHist = (string)($av['km_atual'] ?? '');
            if ($kmHist !== '') $partesHist[] = 'KM ' . number_format((int)$kmHist, 0, ',', '.');
            $histTexto = implode(' — ', $partesHist) . '. ' . $scoreConcl['resumo'];
            if (!empty($scoreConcl['problemas'])) {
                $histTexto .= ' Ressalvas: ' . implode('; ', $scoreConcl['problemas']) . '.';
            }
            registrarHistoricoVistoria($id, $meuId, $histTexto);
            $sucesso = 'Vistoria marcada como concluída — campos travados.';
        } elseif ($acao === 'reabrir' && $perfil === 'super_admin' && $vistoriaTravada) {
            reabrirAvaliacao($id);
            registrarHistoricoVistoria($id, $meuId, '↩️ Vistoria #' . $id . ' reaberta pra edição pelo super admin.');
            auditoriaRegistrar('vistoria_reaberta', $meuId, (string)($_SESSION['admin_nome'] ?? ''), 'avaliacao', $id, 'Vistoria #' . $id . ' reaberta pra edição.');
            $sucesso = 'Vistoria reaberta pra edição.';
        } elseif ($acao === 'upload_foto' && $podeAlterarVistoria) {
            // 24/10/2026, "no iPhone só consigo selecionar uma foto por vez" —
            // aceita várias de uma vez (midias[]), salvando 1 a 1 com a mesma
            // função; 1 arquivo com erro nunca impede os outros.
            $lote = $_FILES['midias'] ?? null;
            $arquivos = [];
            if ($lote && is_array($lote['name'] ?? null)) {
                foreach ($lote['name'] as $i => $nomeArq) {
                    if (($lote['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
                    $arquivos[] = ['name' => $nomeArq, 'type' => $lote['type'][$i], 'tmp_name' => $lote['tmp_name'][$i], 'error' => $lote['error'][$i], 'size' => $lote['size'][$i]];
                }
            } elseif (!empty($_FILES['midia'])) {
                $arquivos[] = $_FILES['midia'];
            }
            $somaBytes = array_sum(array_map(fn($a) => (int)($a['size'] ?? 0), $arquivos));
            if (!$arquivos) {
                $erro = 'Selecione pelo menos uma foto ou vídeo.';
            } elseif ($somaBytes > 80 * 1024 * 1024) {
                $erro = 'Lote muito grande (' . round($somaBytes / 1048576) . 'MB) — envie até 80MB por vez.';
            } else {
                $okQtd = 0; $errosLote = [];
                foreach ($arquivos as $arq) {
                    $r = salvarFotoAvaliacao($id, $arq, (string)($_POST['legenda'] ?? ''));
                    if ($r['ok']) { $okQtd++; } else { $errosLote[] = ($arq['name'] ?? 'arquivo') . ': ' . $r['erro']; }
                }
                if ($okQtd > 0) $sucesso = "{$okQtd} de " . count($arquivos) . ' foto(s)/vídeo(s) adicionado(s) à vistoria.';
                if ($errosLote) $erro = implode(' · ', $errosLote);
            }
            if (!empty($_POST['ajax'])) {
                header('Content-Type: application/json');
                echo json_encode(['ok' => $erro === '', 'erro' => $erro]);
                exit;
            }
        } elseif ($acao === 'excluir_foto' && $podeAlterarVistoria) {
            excluirFotoAvaliacao((int)($_POST['foto_id'] ?? 0));
            $sucesso = 'Mídia removida da vistoria.';
        } elseif ($acao === 'aprovar_foto' && $podeAprovarFoto) {
            $resultado = aprovarFotoParaCatalogo((int)($_POST['foto_id'] ?? 0), $meuId);
            if ($resultado['ok']) { $sucesso = 'Foto aprovada — já disponível no catálogo de vendas.'; } else { $erro = $resultado['erro']; }
        } elseif ($acao === 'confirmar_assinatura_presencial' && $podeEditarChecklist) {
            definirClausulaResponsabilidadeTermo($id, ($_POST['clausula_responsabilidade'] ?? '1') === '1');
            definirManutencaoTermo($id, (array)(json_decode((string)($_POST['manutencao_json'] ?? ''), true) ?: ['incluir' => 0]));
            $resultado = confirmarTermoCientePresencial($id, (string)($_POST['assinatura_dados'] ?? ''), $meuId);
            if ($resultado['ok']) {
                $sucesso = '✍️ Assinatura registrada — retirada confirmada.';
            } else {
                $erro = $resultado['erro'];
            }
        } elseif ($acao === 'gerar_termo' && $podeEditarChecklist) {
            definirClausulaResponsabilidadeTermo($id, ($_POST['clausula_responsabilidade'] ?? '1') === '1');
            definirManutencaoTermo($id, (array)(json_decode((string)($_POST['manutencao_json'] ?? ''), true) ?: ['incluir' => 0]));
            $resultado = gerarEEnviarTermoAvaliacao($id);
            if ($resultado['ok']) {
                $sucesso = $resultado['aviso'] ?: 'Termo gerado e link mandado por e-mail pro comprador.';
                $linkTermoGerado = $resultado['link'] ?? null;
            } else {
                $erro = $resultado['erro'];
            }
        } elseif ($acao === 'excluir_avaliacao' && $perfil === 'super_admin') {
            $resultado = excluirAvaliacao($id);
            if ($resultado['ok']) {
                header('Location: /admin/avaliacoes.php');
                exit;
            }
            $erro = $resultado['erro'];
        } else {
            $erro = 'Ação não permitida.';
        }

        $av = buscarAvaliacao($id); // recarrega após qualquer mudança
        $vistoriaTravada = $av['status'] === 'concluida';
        $podeAlterarVistoria = $podeEditarChecklist && !$vistoriaTravada;
    }
}

$itens = listarItensAvaliacao($id);
$score = veiculoAvaliacaoScore($itens);
$fotos = listarFotosAvaliacao($id);
$avaliadores = array_values(array_filter(listarUsuarios(), 'usuarioEhAvaliador'));

// Link do Termo Ciente — sempre reconstruído a partir do token já salvo
// (nunca gera um novo aqui, só exibe), pra "Copiar link" funcionar mesmo
// depois de recarregar a página, não só no instante do envio.
$linkTermoAtual = (!empty($linkTermoGerado))
    ? $linkTermoGerado
    : (($av['termo_ciente_token'] ?? '') !== '' ? appBaseUrl() . '/public/termo_ciente.php?token=' . $av['termo_ciente_token'] : null);

function avStatusLabel(string $status): string {
    return match ($status) {
        'concluida'    => '✅ Concluída',
        'em_andamento' => '🔧 Em andamento',
        default        => '⏳ Pendente',
    };
}
function avItemStatusLabel(string $status): string {
    return match ($status) {
        'ok'       => '✅ OK',
        'problema' => '⚠️ Problema',
        default    => '❔ Não verificado',
    };
}
function avTermoStatusLabel(string $status): string {
    // 06/10/2026, Termo Ciente: 'confirmado' é o estado novo (cliente
    // clicou "estou ciente" no link recebido por e-mail); 'assinado'/
    // 'recusado' só aparecem em termo já enviado via ZapSign ANTES dessa
    // mudança (histórico, nenhum código novo escreve mais nesses 2).
    return match ($status) {
        'enviado'   => '📧 Link enviado — aguardando confirmação do cliente',
        'confirmado'=> '✅ Cliente confirmou o recebimento',
        'assinado'  => '✅ Assinado (via ZapSign, antes do Termo Ciente)',
        'recusado'  => '❌ Recusado',
        'gerado'    => '📄 Gerado (ainda não enviado)',
        default     => '',
    };
}
?>
<!doctype html>
<html lang="pt-br">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Vistoria #<?= (int)$av['id'] ?> — Fastcar CRM</title>
<link rel="stylesheet" href="/admin/assets/style.css?v=<?= @filemtime(__DIR__ . '/assets/style.css') ?: 1 ?>">
<link rel="stylesheet" href="/admin/assets/mobile.css?v=<?= @filemtime(__DIR__ . '/assets/mobile.css') ?: 1 ?>">
<script src="/admin/assets/mobile.js?v=<?= @filemtime(__DIR__ . '/assets/mobile.js') ?: 1 ?>" defer></script>
<?php include __DIR__ . '/_pwa_head.php'; ?>
</head>
<body>
<?php include __DIR__ . '/_impersonando_banner.php'; ?>
<?php $tbTitulo = 'Vistoria #' . (int)$av['id']; include __DIR__ . '/_topbar.php'; ?>
<main>
<?php if ($erro): ?><div class="alerta-erro"><?= e($erro) ?></div><?php endif; ?>
<?php if ($sucesso): ?><div class="alerta-sucesso"><?= e($sucesso) ?></div><?php endif; ?>

<div class="card">
    <h2>#<?= (int)$av['id'] ?> — <?= e(trim($av['veiculo_marca'] . ' ' . $av['veiculo_modelo'])) ?: '—' ?> <?= e((string)($av['veiculo_ano'] ?? '')) ?></h2>
    <p><strong>Placa:</strong> <?= e($av['veiculo_placa'] ?: '—') ?></p>

    <?php
        $nomeParte = $av['tipo'] === 'venda' ? ($av['comprador_nome'] ?: '—') : $av['cliente_nome'];
        $papelParte = $av['tipo'] === 'venda' ? 'Comprador (vai receber o carro)' : 'Vendedor original (vai entregar o carro)';
    ?>
    <div class="av-tipo-banner tipo-<?= $av['tipo'] ?>">
        <span class="av-tipo-titulo"><?= $av['tipo'] === 'venda' ? '🛒 VISTORIA DE VENDA — entrega ao comprador' : '🚗 VISTORIA DE COMPRA — recebimento do vendedor' ?></span>
        &nbsp;&nbsp;<span class="badge badge-info"><?= $av['tipo_veiculo'] === 'moto' ? '🏍️ MOTO' : '🚗 CARRO' ?></span><br>
        <?= e($papelParte) ?>: <strong><?= e($nomeParte) ?></strong><br>
        <?php if ($av['tipo'] === 'venda'): ?>
            📄 O termo de entrega vai ser assinado por: <strong><?= e($nomeParte) ?></strong>
        <?php else: ?>
            📋 Registro interno — sem assinatura, só pra documentar como o veículo entrou.
        <?php endif; ?>
    </div>

    <p><strong>Status:</strong> <?= avStatusLabel($av['status']) ?>
        <?php if ($av['concluida_em']): ?><small>— concluída em <?= date('d/m/Y H:i', strtotime($av['concluida_em'])) ?></small><?php endif; ?></p>
    <?php if ($perfil === 'super_admin' && empty($av['termo_status'])): ?>
        <form method="post" onsubmit="return confirmarAcao(this, 'Excluir esta vistoria inteira (itens e fotos)? Ação sem volta — use só pra limpar duplicata criada por engano.');" style="margin-top:10px">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="excluir_avaliacao">
            <button type="submit" class="perigo">🗑️ Excluir esta vistoria (duplicata)</button>
        </form>
    <?php endif; ?>
</div>

<div class="card">
    <h3>Avaliador responsável</h3>
    <?php if ($podeAtribuir): ?>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="atribuir">
            <select name="avaliador_id">
                <option value="">— não atribuído —</option>
                <?php foreach ($avaliadores as $u): ?>
                    <option value="<?= (int)$u['id'] ?>" <?= (int)$av['avaliador_id'] === (int)$u['id'] ? 'selected' : '' ?>><?= e($u['nome']) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit">Salvar</button>
        </form>
        <?php if (!$avaliadores): ?><p><small>Nenhum usuário com perfil "avaliador" cadastrado ainda — crie um em Usuários.</small></p><?php endif; ?>
    <?php else: ?>
        <p><?= $av['avaliador_nome'] ? e($av['avaliador_nome']) : '<em>não atribuído</em>' ?></p>
    <?php endif; ?>
</div>

<?php if (!$podeEditarChecklist): ?>
    <div class="card"><p><small>Você pode acompanhar esta vistoria, mas só o avaliador atribuído (ou o super_admin) preenche o checklist.</small></p></div>
<?php endif; ?>

<div class="card">
    <h3>📋 Checklist de vistoria</h3>
    <p><small>
        <?= e($score['resumo']) ?>
        <?php if ($score['percentual'] !== null): ?> — <strong>Score: <?= (int)$score['percentual'] ?>%</strong><?php endif; ?>
    </small></p>
    <?php foreach ($itens as $item):
        $obsAtual = $item['observacao'] ?? '';
    ?>
        <div class="av-item">
            <div class="av-item-nome"><?= e(veiculoAvaliacaoRotuloItem($item['item'])) ?></div>
            <?php if ($podeAlterarVistoria): ?>
                <div class="av-status-btns">
                    <?php foreach (['ok' => '✅ OK', 'problema' => '⚠️ Problema', 'nao_verificado' => '❔ Não verificado'] as $statusOpcao => $rotulo): ?>
                        <form method="post" style="display:contents">
                            <?= csrfField() ?>
                            <input type="hidden" name="acao" value="atualizar_item">
                            <input type="hidden" name="item" value="<?= e($item['item']) ?>">
                            <input type="hidden" name="status" value="<?= $statusOpcao ?>">
                            <input type="hidden" name="observacao" value="<?= e($obsAtual) ?>">
                            <button type="submit" class="av-btn-status <?= $item['status'] === $statusOpcao ? 'ativo-' . $statusOpcao : '' ?>"><?= $rotulo ?></button>
                        </form>
                    <?php endforeach; ?>
                </div>
                <?php if ($obsAtual !== ''): ?><div class="av-item-obs-existente"><?= nl2br(e($obsAtual)) ?></div><?php endif; ?>
                <form method="post" class="av-item-obs-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="acao" value="atualizar_item">
                    <input type="hidden" name="item" value="<?= e($item['item']) ?>">
                    <input type="hidden" name="status" value="<?= e($item['status']) ?>">
                    <input type="text" name="observacao" value="<?= e($obsAtual) ?>" placeholder="Observação (opcional) — ex: amassado leve na porta traseira">
                    <button type="submit">Salvar observação</button>
                </form>
            <?php else: ?>
                <p>— <?= avItemStatusLabel($item['status']) ?></p>
                <?php if ($obsAtual !== ''): ?><div class="av-item-obs-existente"><?= nl2br(e($obsAtual)) ?></div><?php endif; ?>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>

    <?php if ($av['tipo'] === 'compra'):
        $stOpc = getDB()->prepare("SELECT revenda_opcionais FROM oportunidades WHERE id = ?");
        $stOpc->execute([(int)$av['oportunidade_id']]);
        $jsonOpc = (string)$stOpc->fetchColumn();
        $opcAv = veiculoOpcionaisLer($jsonOpc);
        $tipoOpcAv = $av['tipo_veiculo'] === 'moto' ? 'moto' : 'carro'; ?>
    <div class="av-opcionais" style="margin-top:14px">
        <h4 style="margin:0 0 4px">✨ Opcionais do veículo</h4>
        <?php if ($podeAlterarVistoria): ?>
        <p style="margin:0 0 8px"><small>Marque o que o veículo tem — vai direto pro catálogo e pro link do carro.</small></p>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="salvar_opcionais">
            <?php if ($tipoOpcAv !== 'moto'): ?>
            <label>Direção</label>
            <div class="opc-lista">
                <label class="opc-item"><input type="radio" name="direcao" value=""<?= $opcAv['direcao'] === '' ? ' checked' : '' ?>> Não informar</label>
                <?php foreach (VEICULO_DIRECAO as $k => $rot): ?>
                <label class="opc-item"><input type="radio" name="direcao" value="<?= e($k) ?>"<?= $opcAv['direcao'] === $k ? ' checked' : '' ?>> <?= e(ucfirst(str_replace('Direção ', '', $rot))) ?></label>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <label style="margin-top:8px">Opcionais</label>
            <div class="opc-lista">
                <?php foreach (veiculoOpcionaisDoTipo($tipoOpcAv) as $k => $rot): ?>
                <label class="opc-item"><input type="checkbox" name="opcionais[]" value="<?= e($k) ?>"<?= in_array($k, $opcAv['itens'], true) ? ' checked' : '' ?>> <?= e($rot) ?></label>
                <?php endforeach; ?>
            </div>
            <label style="margin-top:8px">Outros (separe por vírgula)</label>
            <input type="text" name="opcionais_outros" maxlength="200" placeholder="<?= $tipoOpcAv === 'moto' ? 'Ex: escapamento esportivo, manopla aquecida' : 'Ex: bancos de couro, teto solar' ?>" value="<?= e($opcAv['outros']) ?>">
            <button type="submit">Salvar opcionais</button>
        </form>
        <?php else: $rotAv = veiculoOpcionaisRotulos($jsonOpc); ?>
        <p style="margin:0"><?= $rotAv ? e(implode(' · ', $rotAv)) : '<small>Nenhum opcional marcado.</small>' ?></p>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($vistoriaTravada): ?>
        <div class="alerta-info" style="margin-top:14px">🔒 Vistoria concluída — checklist, KM, observações e fotos estão travados.
            <?php if ($av['km_atual'] !== null && $av['km_atual'] !== ''): ?><br><strong>KM:</strong> <?= e(number_format((int)$av['km_atual'], 0, ',', '.')) ?><?php endif; ?>
            <?php if (trim((string)($av['observacoes_gerais'] ?? '')) !== ''): ?><br><strong>Observações:</strong> <?= nl2br(e($av['observacoes_gerais'])) ?><?php endif; ?>
        </div>
        <?php if ($perfil === 'super_admin'): ?>
            <form method="post" style="margin-top:10px" onsubmit="return confirmarAcao(this, 'Reabrir esta vistoria pra edição? Fica registrado na auditoria.');"><?= csrfField() ?><input type="hidden" name="acao" value="reabrir"><button type="submit" style="min-height:48px;font-size:15px">↩️ Reabrir vistoria (super admin)</button></form>
        <?php endif; ?>
    <?php elseif ($podeAlterarVistoria): ?>
        <div class="grid-2" style="margin-top:14px">
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="acao" value="salvar_km">
                <label>Quilometragem atual</label>
                <input type="text" inputmode="numeric" name="km_atual" value="<?= e((string)($av['km_atual'] ?? '')) ?>" placeholder="Ex: 45000">
                <button type="submit">Salvar KM</button>
            </form>
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="acao" value="salvar_observacoes">
                <label>Observações gerais</label>
                <textarea name="observacoes_gerais" rows="3"><?= e($av['observacoes_gerais'] ?? '') ?></textarea>
                <button type="submit">Salvar observações</button>
            </form>
        </div>

        <div style="margin-top:14px">
            <form method="post" style="display:inline" onsubmit="return confirmarAcao(this, 'Concluir a vistoria? Depois disso o checklist, KM, observações e fotos ficam travados.');"><?= csrfField() ?><input type="hidden" name="acao" value="concluir"><button type="submit" style="min-height:48px;font-size:15px">✅ Marcar vistoria como concluída</button></form>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <h3>📸 Fotos e vídeos da vistoria</h3>
    <p><small>Galeria própria da vistoria — uma foto só entra no catálogo de vendas (o que a IA usa pra mandar mídia
       pro comprador) depois de aprovada explicitamente abaixo.</small></p>
    <?php if ($fotos): ?>
        <div class="av-foto-grid">
            <?php foreach ($fotos as $f): ?>
                <div>
                    <?php if ($f['tipo'] === 'foto'): ?>
                        <a href="/admin/ver_avaliacao_foto.php?id=<?= (int)$f['id'] ?>" target="_blank">
                            <img src="/admin/ver_avaliacao_foto.php?id=<?= (int)$f['id'] ?>" loading="lazy">
                        </a>
                    <?php else: ?>
                        <video src="/admin/ver_avaliacao_foto.php?id=<?= (int)$f['id'] ?>" controls preload="metadata"></video>
                    <?php endif; ?>
                    <?php if ($f['legenda']): ?><small><?= e($f['legenda']) ?></small><?php endif; ?>
                    <div style="margin-top:4px">
                        <?php if ((int)$f['aprovado_para_catalogo'] === 1): ?>
                            <span class="badge badge-ok">✅ no catálogo de vendas</span>
                        <?php elseif ($podeAprovarFoto): ?>
                            <form method="post">
                                <?= csrfField() ?>
                                <input type="hidden" name="acao" value="aprovar_foto">
                                <input type="hidden" name="foto_id" value="<?= (int)$f['id'] ?>">
                                <button type="submit">✅ Aprovar pro catálogo</button>
                            </form>
                        <?php else: ?>
                            <span class="badge badge-aviso">aguardando aprovação do vendedor</span>
                        <?php endif; ?>
                        <?php if ($podeAlterarVistoria): ?>
                            <form method="post" onsubmit="return confirmarAcao(this, 'Remover essa mídia da vistoria?');">
                                <?= csrfField() ?>
                                <input type="hidden" name="acao" value="excluir_foto">
                                <input type="hidden" name="foto_id" value="<?= (int)$f['id'] ?>">
                                <button type="submit" class="perigo">🗑️ Remover</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <p><small>Nenhuma foto/vídeo adicionado ainda.</small></p>
    <?php endif; ?>
    <?php if ($podeAlterarVistoria): ?>
        <form method="post" enctype="multipart/form-data">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="upload_foto">
            <label>Fotos ou vídeos (pode selecionar várias de uma vez — JPG/PNG/WEBP até 10MB cada, vídeo até 50MB)</label>
            <input type="file" id="av-input-midias" name="midias[]" accept="image/*,video/*" multiple required>
            <small>No celular: toque e escolha "Fototeca" pra marcar várias fotos, ou "Tirar Foto" pra usar a câmera. Até 80MB por envio.</small>
            <label>Legenda (opcional)</label>
            <input type="text" name="legenda" placeholder="Ex: Avaria no para-choque traseiro">
            <button type="submit" style="min-height:48px">📷 Adicionar</button>
        </form>
        <div id="av-upload-status" style="display:none;margin-top:8px;padding:10px 12px;border-radius:8px;background:#eef3ff;border:1px solid var(--azul);font-weight:600"></div>
        <script>
        // 24/10/2026, "ao selecionar multi fotos quebrou" — foto de iPhone
        // tem 3-5MB; várias juntas estouravam o limite de envio do servidor.
        // Agora: cada foto é reduzida no próprio celular (máx 1920px, JPEG)
        // e enviada UMA POR VEZ, com progresso. Vídeo vai como está.
        (function () {
            var inp = document.getElementById('av-input-midias');
            if (!inp) return;
            var form = inp.form;
            var status = document.getElementById('av-upload-status');
            function reduzir(file) {
                return new Promise(function (resolve) {
                    if (!/^image\//.test(file.type) || file.size < 900 * 1024) { resolve(file); return; }
                    var url = URL.createObjectURL(file);
                    var img = new Image();
                    img.onload = function () {
                        var max = 1920, w = img.naturalWidth, h = img.naturalHeight;
                        var esc = Math.min(1, max / Math.max(w, h));
                        var c = document.createElement('canvas');
                        c.width = Math.round(w * esc); c.height = Math.round(h * esc);
                        c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
                        URL.revokeObjectURL(url);
                        c.toBlob(function (blob) {
                            resolve(blob ? new File([blob], (file.name || 'foto').replace(/\.[^.]+$/, '') + '.jpg', {type: 'image/jpeg'}) : file);
                        }, 'image/jpeg', 0.82);
                    };
                    img.onerror = function () { URL.revokeObjectURL(url); resolve(file); };
                    img.src = url;
                });
            }
            form.addEventListener('submit', function (ev) {
                if (!window.fetch || !inp.files.length) return; // sem fetch: envio normal
                ev.preventDefault();
                var arquivos = Array.prototype.slice.call(inp.files);
                var legenda = (form.querySelector('[name="legenda"]') || {}).value || '';
                var csrf = form.querySelector('[name="csrf_token"]').value;
                var btn = form.querySelector('button[type="submit"]');
                btn.disabled = true;
                status.style.display = '';
                var ok = 0, erros = [], i = 0;
                function proximo() {
                    if (i >= arquivos.length) {
                        status.textContent = '✅ ' + ok + ' de ' + arquivos.length + ' enviado(s).' + (erros.length ? ' Erros: ' + erros.join(' · ') : '');
                        setTimeout(function () { location.href = location.pathname + location.search; }, erros.length ? 3500 : 800);
                        return;
                    }
                    var f = arquivos[i];
                    status.textContent = '⏳ Enviando ' + (i + 1) + ' de ' + arquivos.length + '...';
                    reduzir(f).then(function (pronto) {
                        if (pronto.size > 50 * 1024 * 1024) throw new Error('maior que 50MB');
                        var fd = new FormData();
                        fd.append('csrf_token', csrf);
                        fd.append('acao', 'upload_foto');
                        fd.append('ajax', '1');
                        fd.append('legenda', legenda);
                        fd.append('midias[]', pronto, pronto.name || 'arquivo');
                        return fetch(location.pathname + location.search, {method: 'POST', body: fd, credentials: 'same-origin'});
                    }).then(function (r) {
                        if (r.status === 413) throw new Error('arquivo grande demais pro servidor');
                        return r.json().catch(function () { throw new Error('resposta inválida (HTTP ' + r.status + ')'); });
                    }).then(function (j) {
                        if (j.ok) ok++; else erros.push((f.name || 'arquivo') + ': ' + j.erro);
                    }).catch(function (e) {
                        erros.push((f.name || 'arquivo') + ': ' + e.message);
                    }).then(function () { i++; proximo(); });
                }
                proximo();
            });
        })();
        </script>
    <?php endif; ?>
</div>

<?php if (podeAcessarCatalogoRevenda()): ?>
<div class="card">
    <h3>🛒 Catálogo de fotos pra revenda</h3>
    <p><small>Fotos/vídeos gerais do veículo pra IA de vendas usar — diferente da galeria da vistoria acima
       (que é sempre técnica/checklist e passa por aprovação). Útil pra já aproveitar a visita e fotografar o carro
       pronto pra vender, sem precisar esperar um vendedor.</small></p>
    <a href="/admin/veiculo_midias.php?id=<?= (int)$av['oportunidade_id'] ?>" class="btn btn-primary">📸 Adicionar fotos ao catálogo →</a>
</div>
<?php endif; ?>

<?php if ($av['tipo'] === 'venda'): ?>
<div class="card">
    <h3>📄 Confirmação de entrega — Termo Ciente</h3>
    <p><small>Registro interno, sem assinatura eletrônica — o comprador confirma que está de acordo com o estado
       do veículo na entrega, assinando direto na tela (presencial) ou confirmando por um link recebido por
       e-mail.</small></p>
    <?php if ($av['termo_status']): ?>
        <p><?= avTermoStatusLabel($av['termo_status']) ?>
            <?php if ($av['termo_status'] === 'confirmado' && $av['termo_assinado_em']): ?>
                <small>— <?= date('d/m/Y H:i', strtotime($av['termo_assinado_em'])) ?><?= $av['termo_ciente_canal'] === 'presencial' ? ' · assinado presencialmente na tela' : (($av['termo_ciente_canal'] ?? '') === 'link' ? ' · confirmado pelo link enviado por e-mail' : '') ?></small>
            <?php elseif ($av['termo_ciente_enviado_em']): ?>
                <small>— link enviado em <?= date('d/m/Y H:i', strtotime($av['termo_ciente_enviado_em'])) ?></small>
            <?php endif; ?>
        </p>
        <?php if ($av['termo_status'] === 'confirmado' && $av['termo_ciente_canal'] === 'presencial' && ($av['termo_ciente_assinatura_drive_file_id'] || $av['termo_ciente_assinatura_arquivo_url'])): ?>
            <p><img src="/admin/ver_assinatura_retirada.php?id=<?= (int)$av['id'] ?>" alt="Assinatura do comprador" style="max-width:280px;border:1px solid #e2e4ea;border-radius:10px;background:#fff;padding:8px"></p>
        <?php endif; ?>
        <?php if (($av['termo_ciente_ressalva'] ?? '') !== ''): ?>
            <p class="alerta-info">💬 Observação do comprador: <?= e($av['termo_ciente_ressalva']) ?></p>
        <?php endif; ?>
        <?php if ($av['drive_file_id'] || $av['arquivo_url']): ?>
            <p><a href="/admin/ver_avaliacao_termo.php?id=<?= (int)$av['id'] ?>" target="_blank">👁️ Ver PDF</a></p>
        <?php endif; ?>
        <?php if ($linkTermoAtual && $av['termo_status'] !== 'confirmado'): ?>
            <p>
                <a href="<?= e($linkTermoAtual) ?>" target="_blank">🔗 Link do Termo Ciente</a>
                &nbsp;
                <button type="button" onclick='copiarTexto(<?= json_encode($linkTermoAtual) ?>, this)'>📋 Copiar</button>
            </p>
        <?php endif; ?>
    <?php else: ?>
        <p><small>Nenhum termo confirmado ainda.</small></p>
    <?php endif; ?>

    <?php if ($av['termo_status'] === 'confirmado'): ?>
        <p><small><?= (int)($av['termo_clausula_responsabilidade'] ?? 1) === 1 ? '📌 Com a cláusula de responsabilidade do comprador.' : 'Sem a cláusula de responsabilidade do comprador.' ?></small></p>
        <?php $mntConf = veiculoManutencao($av); $garSit = veiculoGarantiaSituacao($av); ?>
        <?php if ($mntConf): ?>
            <p><small style="color:var(--vermelho)"><strong>🔴 Manutenção obrigatória:</strong> <?= e(implode(' · ', veiculoManutencaoRotulos($mntConf))) ?> — <?= e(veiculoManutencaoPrazoTexto($mntConf)) ?>.</small>
            <?php if ($garSit): ?><br><span class="badge badge-<?= e($garSit['classe']) ?>"><?= e($garSit['rotulo']) ?></span><?php endif; ?></p>
        <?php else: ?>
            <p><small>Sem manutenção obrigatória no termo.</small></p>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($podeEditarChecklist && $av['termo_status'] !== 'confirmado'): ?>
        <label class="av-clausula-resp" for="ck-clausula-resp">
            <input type="checkbox" id="ck-clausula-resp" <?= (int)($av['termo_clausula_responsabilidade'] ?? 1) === 1 ? 'checked' : '' ?>>
            <span><strong>Incluir cláusula de responsabilidade do comprador</strong><br>
            <small>O comprador declara que retira o veículo nas condições do checklist e que, a partir da retirada, assume toda a responsabilidade por ele. A FASTCAR não arca com manutenção e outros custos.</small></span>
        </label>
        <?php $mntForm = veiculoManutencaoParaForm($av); ?>
        <div class="av-mnt<?= !empty($mntForm['incluir']) ? ' on' : '' ?>" id="av-mnt">
            <label class="av-mnt-tit" for="mnt-incluir">
                <input type="checkbox" id="mnt-incluir" <?= !empty($mntForm['incluir']) ? 'checked' : '' ?>>
                <span><strong>🔴 Incluir manutenção obrigatória</strong><br>
                <small>Sai em vermelho no termo. A garantia de motor e câmbio só vale se o comprador mandar o comprovante pela Ouvidoria: <?= e(veiculoNumeroOuvidoria()) ?>.</small></span>
            </label>
            <div class="av-mnt-corpo">
                <div class="av-mnt-itens">
                    <?php foreach (VEICULO_MANUTENCAO_ITENS as $k => $rot): ?>
                        <label><input type="checkbox" class="mnt-item" value="<?= e($k) ?>" <?= in_array($k, $mntForm['itens'] ?? [], true) ? 'checked' : '' ?>> <?= e($rot) ?></label>
                    <?php endforeach; ?>
                </div>
                <div class="av-mnt-campos">
                    <label>Outro item (opcional)<input type="text" id="mnt-outro" maxlength="80" value="<?= e($mntForm['outro'] ?? '') ?>" placeholder="Ex: correia dentada"></label>
                    <label>Prazo (dias)<input type="number" inputmode="numeric" min="0" id="mnt-prazo-dias" value="<?= (int)($mntForm['prazo_dias'] ?? 0) ?>"></label>
                    <label>ou até rodar (km)<input type="number" inputmode="numeric" min="0" id="mnt-prazo-km" value="<?= (int)($mntForm['prazo_km'] ?? 0) ?>"></label>
                    <label>Garantia de motor/câmbio (dias)<input type="number" inputmode="numeric" min="0" id="mnt-garantia" value="<?= (int)($mntForm['garantia_dias'] ?? 0) ?>"></label>
                </div>
            </div>
        </div>
        <div class="av-assinatura-presencial" style="margin-top:14px;padding-top:14px;border-top:1px solid #e2e4ea">
            <h4 style="margin:0 0 6px">✍️ Assinar na tela agora (presencial)</h4>
            <p><small>Mostre esta tela pro comprador e peça pra assinar com o dedo — mais rápido que esperar o
               link por e-mail, útil quando ele já está na sua frente.</small></p>
            <div style="position:relative;max-width:360px">
                <canvas id="assinatura-pad" style="display:block;width:100%;height:180px;background:#fff;border:2px dashed #d7dae2;border-radius:12px;touch-action:none"></canvas>
                <div id="assinatura-placeholder" style="position:absolute;inset:0;display:flex;align-items:center;justify-content:center;color:#8891a3;font-size:14px;pointer-events:none">✍️ Toque e assine aqui</div>
            </div>
            <div style="display:flex;gap:10px;margin-top:10px;max-width:360px">
                <button type="button" id="assinatura-limpar" style="flex:1;min-height:44px">🗑️ Limpar</button>
                <button type="button" id="assinatura-confirmar" disabled style="flex:1.4;min-height:44px">✅ Confirmar assinatura</button>
            </div>
            <form method="post" id="form-assinatura-presencial">
                <?= csrfField() ?>
                <input type="hidden" name="acao" value="confirmar_assinatura_presencial">
                <input type="hidden" name="assinatura_dados" id="assinatura-dados">
                <input type="hidden" name="clausula_responsabilidade" class="inp-clausula-resp" value="<?= (int)($av['termo_clausula_responsabilidade'] ?? 1) === 1 ? '1' : '0' ?>">
                <input type="hidden" name="manutencao_json" class="inp-manutencao" value="">
            </form>
        </div>

        <div style="margin-top:16px;padding-top:14px;border-top:1px solid #e2e4ea">
            <p style="margin:0 0 6px"><strong>Ou envie por e-mail (comprador remoto):</strong></p>
            <form method="post" onsubmit="return confirmarAcao(this, 'Gerar o termo e mandar o link de ciência pro comprador agora?');">
                <?= csrfField() ?>
                <input type="hidden" name="acao" value="gerar_termo">
                <input type="hidden" name="clausula_responsabilidade" class="inp-clausula-resp" value="<?= (int)($av['termo_clausula_responsabilidade'] ?? 1) === 1 ? '1' : '0' ?>">
                <input type="hidden" name="manutencao_json" class="inp-manutencao" value="">
                <button type="submit" style="min-height:48px;font-size:15px">
                    <?= $av['termo_status'] ? '📧 Gerar de novo e reenviar o link' : '📧 Gerar e enviar o link por e-mail' ?>
                </button>
            </form>
            <p><small>Manda pro e-mail do comprador (dados da negociação) — sem e-mail cadastrado, o link ainda é
               gerado pra copiar e mandar manualmente.</small></p>
        </div>
    <?php endif; ?>
</div>
<?php else: ?>
<div class="card">
    <p><small>📋 Esta vistoria de <strong>compra</strong> é um registro interno — documenta a situação de como o
       veículo entrou, sem precisar de assinatura de ninguém. O vendedor já assina o contrato de compra
       principal separadamente.</small></p>
</div>
<?php endif; ?>
</main>
<script>
// 28/11/2026, cláusula opcional de responsabilidade — 1 checkbox alimenta
// os 2 forms (assinatura presencial e envio por e-mail).
(function () {
    var ck = document.getElementById('ck-clausula-resp');
    if (!ck) return;
    ck.addEventListener('change', function () {
        document.querySelectorAll('.inp-clausula-resp').forEach(function (i) { i.value = ck.checked ? '1' : '0'; });
    });
})();
// 10/12/2026, manutenção obrigatória — os campos (sem name) viram 1 JSON
// copiado pros 2 forms (assinatura presencial e e-mail).
(function () {
    var box = document.getElementById('av-mnt');
    if (!box) return;
    var ck = document.getElementById('mnt-incluir');
    function sync() {
        box.classList.toggle('on', ck.checked);
        var itens = [];
        box.querySelectorAll('.mnt-item').forEach(function (i) { if (i.checked) itens.push(i.value); });
        var dados = {
            incluir: ck.checked ? 1 : 0, itens: itens,
            outro: document.getElementById('mnt-outro').value,
            prazo_dias: document.getElementById('mnt-prazo-dias').value,
            prazo_km: document.getElementById('mnt-prazo-km').value,
            garantia_dias: document.getElementById('mnt-garantia').value
        };
        document.querySelectorAll('.inp-manutencao').forEach(function (i) { i.value = JSON.stringify(dados); });
    }
    box.addEventListener('change', sync);
    box.addEventListener('input', sync);
    sync();
})();
// Botão "📋 Copiar" do link do Termo Ciente — mesmo padrão já usado em
// admin/oportunidade.php/admin/venda.php pro link de documentos/contrato.
function copiarTexto(texto, btn) {
    var original = btn.textContent;
    function marcarCopiado() {
        btn.textContent = '✅ Copiado!';
        setTimeout(function () { btn.textContent = original; }, 2000);
    }
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(texto).then(marcarCopiado).catch(function () { copiarTextoFallback(texto, marcarCopiado); });
    } else {
        copiarTextoFallback(texto, marcarCopiado);
    }
}
function copiarTextoFallback(texto, callback) {
    var ta = document.createElement('textarea');
    ta.value = texto;
    ta.style.position = 'fixed';
    ta.style.left = '-9999px';
    document.body.appendChild(ta);
    ta.select();
    try { document.execCommand('copy'); callback(); } catch (e) {}
    document.body.removeChild(ta);
}

// 08/10/2026, assinatura presencial na retirada do veículo — o
// avaliador mostra esta tela pro comprador, que desenha a assinatura
// com o dedo direto no <canvas>; "Confirmar" joga o PNG (base64) num
// campo oculto e submete o form normal (mesmo padrão do resto da tela,
// sem AJAX/SPA). Dimensão do canvas é sempre medida do tamanho real
// renderizado (nunca um px fixo) — o mesmo card roda em telas bem
// diferentes (celular do avaliador, tablet, desktop de teste).
(function () {
    var canvas = document.getElementById('assinatura-pad');
    if (!canvas) return;
    var placeholder = document.getElementById('assinatura-placeholder');
    var btnLimpar = document.getElementById('assinatura-limpar');
    var btnConfirmar = document.getElementById('assinatura-confirmar');
    var inputDados = document.getElementById('assinatura-dados');
    var form = document.getElementById('form-assinatura-presencial');

    var rect = canvas.getBoundingClientRect();
    canvas.width = rect.width;
    canvas.height = rect.height;
    var ctx = canvas.getContext('2d');
    ctx.strokeStyle = '#151722';
    ctx.lineWidth = 2.6;
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';

    var desenhando = false;
    var temTraco = false;

    function posicao(e) {
        var r = canvas.getBoundingClientRect();
        var t = (e.touches && e.touches.length) ? e.touches[0] : e;
        return { x: t.clientX - r.left, y: t.clientY - r.top };
    }
    function iniciar(e) {
        e.preventDefault();
        desenhando = true;
        var p = posicao(e);
        ctx.beginPath();
        ctx.moveTo(p.x, p.y);
        if (!temTraco) {
            temTraco = true;
            placeholder.style.display = 'none';
            btnConfirmar.disabled = false;
        }
    }
    function mover(e) {
        if (!desenhando) return;
        e.preventDefault();
        var p = posicao(e);
        ctx.lineTo(p.x, p.y);
        ctx.stroke();
    }
    function parar() { desenhando = false; }

    canvas.addEventListener('mousedown', iniciar);
    canvas.addEventListener('mousemove', mover);
    window.addEventListener('mouseup', parar);
    canvas.addEventListener('touchstart', iniciar, { passive: false });
    canvas.addEventListener('touchmove', mover, { passive: false });
    canvas.addEventListener('touchend', parar);

    btnLimpar.addEventListener('click', function () {
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        temTraco = false;
        placeholder.style.display = 'flex';
        btnConfirmar.disabled = true;
    });

    btnConfirmar.addEventListener('click', function () {
        if (!temTraco) return;
        inputDados.value = canvas.toDataURL('image/png');
        if (form.requestSubmit) { form.requestSubmit(); } else { form.submit(); }
    });
})();
</script>
<?php include __DIR__ . '/_pwa_register.php'; ?>
<?php include __DIR__ . '/_notify.php'; ?>
<?php include __DIR__ . '/_scroll_restore.php'; ?>
<?php include __DIR__ . '/_acao_popup.php'; ?>
<?php include __DIR__ . '/_confirm_dialog.php'; ?>
<?php include __DIR__ . '/_zapi_status.php'; ?>
</body>
</html>
