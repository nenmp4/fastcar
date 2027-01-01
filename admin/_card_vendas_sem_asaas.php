<?php
/**
 * Card "💳 Venda assinada sem cobrança no Asaas" (29/11/2026) — incluído no
 * Financeiro (sempre) e no dashboard de Vendas (só ao clicar no card, ?sem_asaas=1). Quem inclui
 * define $vendasSemAsaas (listarVendasSemCobrancaAsaas()). Só aparece com
 * pelo menos 1 venda.
 */
$vendasSemAsaas = $vendasSemAsaas ?? [];
// 03/12/2026 — resultado do "🔄 Sincronizar com o Asaas" (admin/vendas_sem_asaas_sync.php), mostrado 1x.
// A coluna "No Asaas" mostra o resultado até a próxima sincronização; o aviso do topo, 1x só.
$syncSemAsaas = $_SESSION['sync_sem_asaas'] ?? null;
$syncItens = $syncSemAsaas['itens'] ?? [];
$syncMostrarAviso = $syncSemAsaas && empty($syncSemAsaas['mostrado']);
if ($syncSemAsaas) $_SESSION['sync_sem_asaas']['mostrado'] = true;
if ($syncMostrarAviso):
    $resolvidas = array_filter($syncItens, fn($r) => $r['situacao'] === 'ok');
?>
<div class="<?= !empty($syncSemAsaas['erro']) ? 'alerta-erro' : 'alerta-sucesso' ?>" style="padding:12px 16px;border-radius:8px;margin-bottom:1rem">
  <?php if (!empty($syncSemAsaas['erro'])): ?>
    ⚠️ <?= e($syncSemAsaas['erro']) ?>
  <?php else: ?>
    🔄 Conferido no Asaas às <?= e($syncSemAsaas['quando']) ?>: <?= count($syncItens) ?> venda(s) —
    <strong><?= count($resolvidas) ?></strong> com parcelas achadas no Asaas (saíram da lista),
    <?= count($syncItens) - count($resolvidas) ?> ainda sem cobrança lá.
    <?php foreach ($resolvidas as $vidR => $r): ?>
      <br><small>Venda #<?= (int)$vidR ?>: <?= e($r['msg']) ?></small>
    <?php endforeach; ?>
  <?php endif; ?>
</div>
<?php endif;
if ($vendasSemAsaas): $podeAbrirVenda = podeAcessarVendas(); ?>
<div class="card" id="vendas-sem-asaas" style="border-left:4px solid #dc2626;scroll-margin-top:90px">
  <h2 style="margin-bottom:1rem">💳 Venda assinada sem cobrança no Asaas (<?= count($vendasSemAsaas) ?>)</h2>
  <p style="color:var(--muted);font-size:.85rem;margin-top:-.5rem">
    Contrato já assinado, mas as parcelas ainda estão só no sistema — <strong>o cliente não recebe boleto/Pix</strong>
    até alguém abrir a venda e clicar em <strong>"👁️ Ver prévia das cobranças no Asaas"</strong> (card do parcelamento), conferir e confirmar.
    A entrada fica de fora: ela é conferida pelo extrato do C6.
    <?= asaasConfigured() ? '' : ' ⚠️ Chave do Asaas não configurada em Configurações.' ?>
  </p>
  <?php if (($_SESSION['admin_perfil'] ?? '') !== 'supervisor' && asaasConfigured()): ?>
  <form method="post" action="/admin/vendas_sem_asaas_sync.php" style="margin:0 0 1rem"
        onsubmit="var b=this.querySelector('button');b.disabled=true;b.textContent='🔄 Conferindo no Asaas... (pode levar 1-2 min)';">
    <?= csrfField() ?>
    <input type="hidden" name="voltar" value="<?= e((string)($_SERVER['REQUEST_URI'] ?? '/admin/financeiro.php')) ?>">
    <button type="submit" class="btn-primary" style="margin:0">🔄 Sincronizar com o Asaas</button>
    <small style="display:block;margin-top:6px;color:var(--muted)">Confere cada venda no Asaas: se as parcelas já existem lá, traz pro sistema com o status (pago/pendente) e a venda sai da lista. Não cria nenhuma cobrança.</small>
  </form>
  <?php endif; ?>
  <table class="tabela-oportunidades">
    <thead><tr><th>Venda</th><th>Comprador</th><th>Veículo</th><th>Parcelas no sistema</th><th>Próx. vencimento</th><th>No Asaas</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($vendasSemAsaas as $va): $atrasada = $va['prox_venc'] && $va['prox_venc'] < date('Y-m-d'); ?>
      <tr>
        <td>#<?= (int)$va['id'] ?><?= $va['data_venda'] ? '<br><small>assinada ' . date('d/m/Y', strtotime($va['data_venda'])) . '</small>' : '' ?></td>
        <td><?= e($va['comprador_nome'] ?: '—') ?><?= !empty($va['ja_tem_asaas']) ? '<br><span class="badge badge-aviso" title="Esse CPF já tem cobrança no Asaas que não é de outra venda — confira antes, pode já ter sido gerado direto no Asaas">⚠️ já tem cobrança no Asaas — conferir</span>' : '' ?></td>
        <td><?= e(trim(($va['veiculo_marca'] ?? '') . ' ' . ($va['veiculo_modelo'] ?? '')) ?: '—') ?><?= $va['veiculo_placa'] ? '<br><small>' . e($va['veiculo_placa']) . '</small>' : '' ?></td>
        <td><?= (int)$va['qtd'] ?> · R$ <?= number_format((float)$va['total'], 2, ',', '.') ?></td>
        <td><?= $va['prox_venc'] ? date('d/m/Y', strtotime($va['prox_venc'])) : '—' ?><?= $atrasada ? '<br><span class="badge badge-atraso">⚠️ já venceu</span>' : '' ?></td>
        <td><?php $rs = $syncItens[(int)$va['id']] ?? null; ?><?= $rs ? '<small style="color:var(--muted)">' . e($syncSemAsaas['quando']) . '</small><br>' : '' ?><?= $rs ? '<small>' . ($rs['situacao'] === 'conferir' ? '⚠️ ' : ($rs['situacao'] === 'erro' ? '❌ ' : '❔ ')) . e($rs['msg']) . '</small>' : '<small style="color:var(--muted)">—</small>' ?></td>
        <td><?php if ($podeAbrirVenda): ?><a class="btn" href="/admin/venda.php?id=<?= (int)$va['id'] ?>#parcelamento">Abrir venda</a><?php else: ?><small>peça pro vendedor/admin gerar</small><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
