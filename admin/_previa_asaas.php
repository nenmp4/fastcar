<?php
/**
 * 01/01/2027, "prévia das cobranças antes de gerar no Asaas" — modal incluído
 * em admin/venda.php quando $previaAsaas (asaasPreviaCobrancaVenda()) existe.
 * Só mostra; o botão de confirmar posta 'gerar_asaas_pos_assinatura' com
 * previa_conferida=1, e o servidor refaz a prévia antes de gerar.
 */
if (!isset($previaAsaas) || empty($previaAsaas['ok'])) return;
$pa = $previaAsaas;
$paOv = $previaAsaasOverride ?? null;
$paData = fn($d) => $d ? date('d/m/Y', strtotime($d)) : '—';
$paMoeda = fn($x) => 'R$ ' . number_format((float)$x, 2, ',', '.');
$paBate = fn($a, $b) => $a === $b ? '<span class="pa-ok">✔</span>' : '<span class="pa-dif">≠</span>';
$paDoc = $pa['comprador']['documento'];
$paDocFmt = strlen($paDoc) === 11 ? preg_replace('/(\d{3})(\d{3})(\d{3})(\d{2})/', '$1.$2.$3-$4', $paDoc)
    : (strlen($paDoc) === 14 ? preg_replace('/(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})/', '$1.$2.$3/$4-$5', $paDoc) : $paDoc);
?>
<style>
.pa-ok{color:var(--verde);font-weight:700}.pa-dif{color:var(--vermelho);font-weight:700}
.pa-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px;margin-bottom:14px}
.pa-grid > div{min-width:0}
.pa-tab{overflow-x:auto}
.pa-box{border:1px solid var(--borda);border-radius:var(--raio);padding:10px 12px;margin-bottom:8px}
.pa-box small{display:block;color:var(--texto-suave);font-size:12px;text-transform:uppercase}
.pa-rolar{max-height:260px;overflow:auto;border:1px solid var(--borda);border-radius:var(--raio)}
.pa-erro{background:var(--vermelho-bg);color:var(--vermelho);border-radius:10px;padding:10px 12px;margin-bottom:8px}
.pa-aviso{background:var(--laranja-bg);color:var(--laranja);border-radius:10px;padding:10px 12px;margin-bottom:8px}
.pa-tudo-ok{background:var(--verde-bg);color:var(--verde);border-radius:10px;padding:10px 12px;margin-bottom:8px}
.pa-check{display:flex;gap:8px;align-items:flex-start;margin:10px 0}
.pa-check input{width:auto;min-width:22px;min-height:22px}
</style>
<dialog class="modal-lancamento" id="previa-asaas" style="width:min(980px, 96vw)">
  <div style="display:flex;justify-content:space-between;align-items:center;gap:10px">
    <h2 style="margin:0">👁️ Prévia das cobranças — confira antes de lançar no Asaas</h2>
    <button type="button" class="btn-texto" onclick="document.getElementById('previa-asaas').close()" aria-label="Fechar" style="font-size:22px;min-width:44px;min-height:44px">✕</button>
  </div>
  <p><small>Nada foi enviado ao Asaas ainda. Só vai quando você confirmar lá embaixo.</small></p>

  <?php foreach ($pa['bloqueios'] as $m): ?><div class="pa-erro">❌ <?= e($m) ?></div><?php endforeach; ?>
  <?php foreach ($pa['avisos'] as $m): ?><div class="pa-aviso">⚠️ <?= e($m) ?></div><?php endforeach; ?>
  <?php if (!$pa['bloqueios'] && !$pa['avisos']): ?><div class="pa-tudo-ok">✅ Tudo bate com o contrato assinado (Quadro-Resumo).</div><?php endif; ?>

  <div class="pa-grid" style="grid-template-columns:repeat(auto-fit,minmax(min(300px,100%),1fr))">
    <div>
      <h3 style="margin:6px 0 8px">👤 Quem vai receber a cobrança</h3>
      <div class="pa-box"><small>Nome no Asaas</small><b><?= e($pa['comprador']['nome'] ?: '—') ?></b></div>
      <div class="pa-box"><small>CPF/CNPJ</small><b><?= e($paDocFmt ?: '—') ?></b>
        <?= $paDoc === '' ? '' : ($pa['comprador']['documento_ok'] ? '<span class="pa-ok">válido</span>' : '<span class="pa-dif">inválido</span>') ?></div>
      <div class="pa-box"><small>Cadastro no Asaas</small><b><?= $pa['cliente_existe'] ? 'Já existe — reaproveitado, não duplica' : 'Será criado agora' ?></b></div>
      <div class="pa-box"><small>Cobranças soltas desse CPF no Asaas</small><b><?= $pa['soltas'] ? count($pa['soltas']) . ' (' . $paMoeda(array_sum(array_column($pa['soltas'], 'valor'))) . ')' : 'Nenhuma' ?></b></div>
    </div>
    <div>
      <h3 style="margin:6px 0 8px">📄 Contrato × o que vai pro Asaas</h3>
      <div class="pa-tab"><table class="tabela-oportunidades sem-cards">
        <thead><tr><th>Item</th><th>Contrato</th><th>Asaas</th><th></th></tr></thead>
        <tbody>
          <tr><td>Parcelas</td><td><?= (int)$pa['contrato']['qtd'] ?>x</td><td><?= (int)$pa['envio']['qtd'] ?>x</td><td><?= $paBate($pa['contrato']['qtd'], $pa['envio']['qtd']) ?></td></tr>
          <tr><td>Valor da parcela</td><td><?= $paMoeda($pa['contrato']['valor']) ?></td><td><?= $paMoeda($pa['envio']['valor']) ?></td><td><?= $paBate(round($pa['contrato']['valor'], 2), round($pa['envio']['valor'], 2)) ?></td></tr>
          <tr><td>1ª parcela</td><td><?= $paData($pa['contrato']['data']) ?></td><td><?= $paData($pa['envio']['data']) ?></td><td><?= $paBate($pa['contrato']['data'], $pa['envio']['data']) ?></td></tr>
          <tr><td>Periodicidade</td><td><?= e(ucfirst($pa['contrato']['periodicidade'])) ?></td><td><?= e(ucfirst($pa['envio']['periodicidade'])) ?><?= $pa['envio']['periodicidade'] === 'semanal' ? ' (1 boleto por semana)' : '' ?></td><td><?= $paBate($pa['contrato']['periodicidade'], $pa['envio']['periodicidade']) ?></td></tr>
          <tr><td>Forma</td><td>—</td><td>Boleto (com Pix no boleto)</td><td></td></tr>
          <tr><td><b>Total</b></td><td><b><?= $paMoeda($pa['contrato']['qtd'] * $pa['contrato']['valor']) ?></b></td><td><b><?= $paMoeda($pa['total']) ?></b></td><td></td></tr>
        </tbody>
      </table></div>
      <p><small>Hoje no sistema: <?= (int)$pa['local']['qtd'] ?> parcela(s) só no sistema<?= $pa['local']['qtd'] ? ', que serão canceladas e trocadas pelas do Asaas' : '' ?>.
        A entrada não vai pro Asaas — continua no sistema pra conferir no extrato do C6.</small></p>
    </div>
  </div>

  <?php if ($pa['parcelas']): ?>
    <h3 style="margin:6px 0 8px">📆 Parcelas que serão criadas (<?= count($pa['parcelas']) ?>)</h3>
    <div class="pa-rolar">
      <table class="tabela-oportunidades sem-cards">
        <thead><tr><th>Nº</th><th>Vencimento</th><th>Valor</th><th>Descrição no boleto</th></tr></thead>
        <tbody>
        <?php foreach ($pa['parcelas'] as $p): ?>
          <tr><td><?= $p['n'] ?>/<?= (int)$pa['envio']['qtd'] ?></td><td><?= $paData($p['vencimento']) ?></td><td><?= $paMoeda($p['valor']) ?></td><td><?= e($pa['descricao'] . ($pa['envio']['periodicidade'] === 'semanal' ? " — parcela {$p['n']}/" . (int)$pa['envio']['qtd'] . ' (semanal)' : '')) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p><small>Datas de previsão — o Asaas gera uma por mês a partir da 1ª.</small></p>
  <?php endif; ?>

  <?php if (!$pa['bloqueios']): ?>
    <form method="post" onsubmit="return confirmarAcao(this, 'Gerar agora no Asaas? O comprador passa a receber os boletos.')">
      <?= csrfField() ?>
      <input type="hidden" name="acao" value="gerar_asaas_pos_assinatura">
      <?php if ($paOv): ?>
        <input type="hidden" name="refazer_qtd" value="<?= (int)$paOv['qtd'] ?>">
        <input type="hidden" name="refazer_valor" value="<?= e(number_format((float)$paOv['valor'], 2, ',', '.')) ?>">
        <input type="hidden" name="refazer_data" value="<?= e((string)$paOv['data']) ?>">
      <?php endif; ?>
      <?php if ($pa['soltas']): ?>
        <label class="pa-check"><input type="checkbox" name="forcar_asaas" value="1" required>
          <span>Conferi no Asaas: as cobranças que já existem são de outra coisa — <b>gerar mesmo assim</b>.</span></label>
      <?php endif; ?>
      <label class="pa-check"><input type="checkbox" name="previa_conferida" value="1" required>
        <span>Conferi o nome, o CPF, as datas e os valores com o contrato assinado.</span></label>
      <div style="display:flex;gap:10px;flex-wrap:wrap;justify-content:flex-end">
        <button type="button" class="btn-texto" onclick="document.getElementById('previa-asaas').close()" style="margin-top:14px;min-height:44px;padding:0 14px">Cancelar</button>
        <button type="submit">✅ Confirmar e gerar no Asaas</button>
      </div>
    </form>
  <?php else: ?>
    <p><b>Corrija o que está em vermelho antes de gerar.</b></p>
    <button type="button" onclick="document.getElementById('previa-asaas').close()">Fechar</button>
  <?php endif; ?>
</dialog>
<script>document.addEventListener('DOMContentLoaded', function () { var d = document.getElementById('previa-asaas'); if (d && d.showModal) d.showModal(); });</script>
