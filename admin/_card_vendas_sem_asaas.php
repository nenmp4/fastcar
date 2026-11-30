<?php
/**
 * Card "💳 Venda assinada sem cobrança no Asaas" (29/11/2026) — incluído no
 * Financeiro, no dashboard de Vendas e no dashboard principal. Quem inclui
 * define $vendasSemAsaas (listarVendasSemCobrancaAsaas()). Só aparece com
 * pelo menos 1 venda.
 */
$vendasSemAsaas = $vendasSemAsaas ?? [];
if ($vendasSemAsaas): $podeAbrirVenda = podeAcessarVendas(); ?>
<div class="card" id="vendas-sem-asaas" style="border-left:4px solid #dc2626;scroll-margin-top:90px">
  <h2 style="margin-bottom:1rem">💳 Venda assinada sem cobrança no Asaas (<?= count($vendasSemAsaas) ?>)</h2>
  <p style="color:var(--muted);font-size:.85rem;margin-top:-.5rem">
    Contrato já assinado, mas as parcelas ainda estão só no sistema — <strong>o cliente não recebe boleto/Pix</strong>
    até alguém abrir a venda e clicar em <strong>"💳 Gerar cobrança real no Asaas"</strong> (card do parcelamento).
    A entrada fica de fora: ela é conferida pelo extrato do C6.
    <?= asaasConfigured() ? '' : ' ⚠️ Chave do Asaas não configurada em Configurações.' ?>
  </p>
  <table class="tabela-oportunidades">
    <thead><tr><th>Venda</th><th>Comprador</th><th>Veículo</th><th>Parcelas no sistema</th><th>Próx. vencimento</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($vendasSemAsaas as $va): $atrasada = $va['prox_venc'] && $va['prox_venc'] < date('Y-m-d'); ?>
      <tr>
        <td>#<?= (int)$va['id'] ?><?= $va['data_venda'] ? '<br><small>assinada ' . date('d/m/Y', strtotime($va['data_venda'])) . '</small>' : '' ?></td>
        <td><?= e($va['comprador_nome'] ?: '—') ?><?= !empty($va['ja_tem_asaas']) ? '<br><span class="badge badge-aviso" title="Esse CPF já tem cobrança no Asaas que não é de outra venda — confira antes, pode já ter sido gerado direto no Asaas">⚠️ já tem cobrança no Asaas — conferir</span>' : '' ?></td>
        <td><?= e(trim(($va['veiculo_marca'] ?? '') . ' ' . ($va['veiculo_modelo'] ?? '')) ?: '—') ?><?= $va['veiculo_placa'] ? '<br><small>' . e($va['veiculo_placa']) . '</small>' : '' ?></td>
        <td><?= (int)$va['qtd'] ?> · R$ <?= number_format((float)$va['total'], 2, ',', '.') ?></td>
        <td><?= $va['prox_venc'] ? date('d/m/Y', strtotime($va['prox_venc'])) : '—' ?><?= $atrasada ? '<br><span class="badge badge-atraso">⚠️ já venceu</span>' : '' ?></td>
        <td><?php if ($podeAbrirVenda): ?><a class="btn" href="/admin/venda.php?id=<?= (int)$va['id'] ?>#parcelamento">Abrir venda</a><?php else: ?><small>peça pro vendedor/admin gerar</small><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
