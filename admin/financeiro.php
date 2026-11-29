<?php
/**
 * Financeiro — dashboard (17/09/2026, pedido José/Jean: "tem modulo
 * financeiro no iab boutique - precisamos copia de la para colocar aqui
 * criar perfil gestão financeira subir os lançamentos"). Portado do repo
 * irmão JurídicoSaaS, adaptado pro modelo de negócio Fastcar — ver nota
 * grande em install/schema.sql pras diferenças de propósito.
 */

require_once __DIR__ . '/_bootstrap.php';
requireAcessoFinanceiro();

$db = getDB();
finRecalcularAtrasados();

// 24/09/2026, "teria que ter fitro 30 60 90 no financeiro dabord" — atalhos
// pros últimos N dias (hoje pra trás), em vez de só o mês fechado do
// seletor de mês. `?periodo=30|60|90` tem prioridade sobre `?mes=` quando
// os dois vierem juntos (nunca deveria acontecer na prática, os links são
// mutuamente exclusivos, mas evita ambiguidade se alguém montar a URL na
// mão). Sem nenhum dos dois, cai no mês corrente de sempre.
$fPeriodo = in_array((int)($_GET['periodo'] ?? 0), [30, 60, 90], true) ? (int)$_GET['periodo'] : 0;
if ($fPeriodo) {
    $mesRef = '';
    $fimMes = date('Y-m-d');
    $inicioMes = date('Y-m-d', strtotime("-{$fPeriodo} days"));
} else {
    $mesRef = (string)($_GET['mes'] ?? date('Y-m'));
    if (!preg_match('/^\d{4}-\d{2}$/', $mesRef)) $mesRef = date('Y-m');
    $inicioMes = $mesRef . '-01';
    $fimMes = date('Y-m-t', strtotime($inicioMes));
}

/**
 * 01/10/2026, achado real: "os lançamentos que vem do assas como pendente
 * ele conta com receita já... certo contar como receita lançada com status
 * pago" — confirmado com o usuário ("neste seria receita prevista / com
 * pendente"). Até aqui `finSoma()` somava `status != 'cancelado'`, ou seja,
 * `pendente`/`atrasado`/`pago` entravam TODOS juntos em "Receitas do mês" —
 * uma cobrança do Asaas ainda não paga inflava o total como se o dinheiro
 * já tivesse entrado. `$situacao` separa os 2 conceitos, nunca mais
 * mistura: `'pago'` (padrão — dinheiro que REALMENTE já entrou/saiu,
 * `status='pago'`, é o que "Receitas/Despesas do mês" deveria sempre ter
 * significado) e `'previsto'` (ainda não realizado, `status='pendente'` —
 * é exatamente o caso de uma cobrança Asaas aguardando pagamento).
 * `atrasado` fica de fora dos dois de propósito: já tem card/métrica
 * própria no dashboard ("⏰ Contas atrasadas") — somar junto aqui faria o
 * valor do card "previsto" não bater com o link de `?status=pendente`
 * que ele aponta. `'todos'` fica disponível só pra quem precisar do
 * comportamento antigo de propósito (nenhum call site usa hoje). Mesma
 * correção aplicada em `includes/financeiro_dre.php` e
 * `includes/financeiro_extrato.php`, que tinham o MESMO padrão — e nas
 * queries de comissão logo abaixo (já rotuladas "Comissões PAGAS", mas
 * somando qualquer coisa não cancelada).
 */
function finSoma(PDO $db, string $tipo, string $inicio, string $fim, ?string $natureza = null, string $situacao = 'pago'): float {
    $sql = "SELECT COALESCE(SUM(valor),0) FROM fin_lancamentos
            WHERE tipo=?
              AND COALESCE(data_pagamento, data_vencimento) BETWEEN ? AND ?";
    $params = [$tipo, $inicio, $fim];
    if ($situacao === 'pago') {
        $sql .= " AND status='pago'";
    } elseif ($situacao === 'previsto') {
        $sql .= " AND status='pendente'";
    } else {
        $sql .= " AND status != 'cancelado'";
    }
    if ($natureza) { $sql .= " AND natureza=?"; $params[] = $natureza; }
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return (float)$stmt->fetchColumn();
}

$totalReceitas = finSoma($db, 'receita', $inicioMes, $fimMes, null, 'pago');
$totalReceitasPrevistas = finSoma($db, 'receita', $inicioMes, $fimMes, null, 'previsto');
$totalDespesas = finSoma($db, 'despesa', $inicioMes, $fimMes, null, 'pago');
$totalDespesasPrevistas = finSoma($db, 'despesa', $inicioMes, $fimMes, null, 'previsto');
$totalDespesasFixas = finSoma($db, 'despesa', $inicioMes, $fimMes, 'fixa', 'pago');
$totalDespesasVariaveis = finSoma($db, 'despesa', $inicioMes, $fimMes, 'variavel', 'pago');
$saldo = $totalReceitas - $totalDespesas;

// 23/09/2026, "joga la dasbord comições pagas oas consutores" — total das
// comissões automáticas de compra (finRegistrarComissaoCompraFechada())
// pagas dentro do período selecionado, mesmo critério de data
// (data_pagamento/vencimento) de finSoma().
// 01/10/2026 — mesma correção do bullet acima: o card diz "PAGAS", então
// só pode somar o que de fato já foi pago (status='pago'), nunca comissão
// ainda pendente.
$stmtComissoes = $db->prepare("
    SELECT COALESCE(SUM(valor),0) FROM fin_lancamentos
    WHERE origem = 'comissao_compra' AND status = 'pago'
      AND COALESCE(data_pagamento, data_vencimento) BETWEEN ? AND ?
");
$stmtComissoes->execute([$inicioMes, $fimMes]);
$totalComissoesConsultores = (float)$stmtComissoes->fetchColumn();

// 23/09/2026, "mostrar listagem de consultores valores recebido" — quebra
// do total acima por consultor (fin_colaboradores.funcionario_id), mais
// recebido primeiro. LEFT JOIN pra nunca esconder uma comissão cujo
// colaborador tenha sido excluído/desvinculado depois de gerada.
$comissoesPorConsultor = $db->prepare("
    SELECT fc.nome AS consultor_nome, COUNT(*) AS qtd, SUM(l.valor) AS total
    FROM fin_lancamentos l
    LEFT JOIN fin_colaboradores fc ON fc.id = l.funcionario_id
    WHERE l.origem = 'comissao_compra' AND l.status = 'pago'
      AND COALESCE(l.data_pagamento, l.data_vencimento) BETWEEN ? AND ?
    GROUP BY l.funcionario_id
    ORDER BY total DESC
");
$comissoesPorConsultor->execute([$inicioMes, $fimMes]);
$comissoesPorConsultor = $comissoesPorConsultor->fetchAll(PDO::FETCH_ASSOC);

// 24/09/2026, "na venda pagamos 5 por cento do valor da entrada" — mesmo
// par de queries acima, espelhado pro lado de VENDA
// (finRegistrarComissaoVendaFechada()).
$stmtComissoesVenda = $db->prepare("
    SELECT COALESCE(SUM(valor),0) FROM fin_lancamentos
    WHERE origem = 'comissao_venda' AND status = 'pago'
      AND COALESCE(data_pagamento, data_vencimento) BETWEEN ? AND ?
");
$stmtComissoesVenda->execute([$inicioMes, $fimMes]);
$totalComissoesVendedores = (float)$stmtComissoesVenda->fetchColumn();

$comissoesPorVendedor = $db->prepare("
    SELECT fc.nome AS vendedor_nome, COUNT(*) AS qtd, SUM(l.valor) AS total
    FROM fin_lancamentos l
    LEFT JOIN fin_colaboradores fc ON fc.id = l.funcionario_id
    WHERE l.origem = 'comissao_venda' AND l.status = 'pago'
      AND COALESCE(l.data_pagamento, l.data_vencimento) BETWEEN ? AND ?
    GROUP BY l.funcionario_id
    ORDER BY total DESC
");
$comissoesPorVendedor->execute([$inicioMes, $fimMes]);
$comissoesPorVendedor = $comissoesPorVendedor->fetchAll(PDO::FETCH_ASSOC);

$hoje = date('Y-m-d');
$contasVencer7 = $db->prepare("
    SELECT l.*, c.nome as categoria_nome, c.icone
    FROM fin_lancamentos l LEFT JOIN fin_categorias c ON c.id=l.categoria_id
    WHERE l.status='pendente' AND l.data_vencimento BETWEEN ? AND ?
    ORDER BY l.data_vencimento ASC LIMIT 20
");
$contasVencer7->execute([$hoje, date('Y-m-d', strtotime('+7 days'))]);
$contasVencer7 = $contasVencer7->fetchAll(PDO::FETCH_ASSOC);

$contasAtrasadas = (int)$db->query("SELECT COUNT(*) FROM fin_lancamentos WHERE status='atrasado'")->fetchColumn();
$asaasPendenteImportar = asaasConfigured();

/**
 * 08/10/2026, "criar card para essa finalidade receitas de pagamento de
 * entra de veicluos nele listar" — card dedicado pra ENTRADA de venda de
 * veículo (a parcela_numero=0 de uma venda, `origem='parcelamento_venda'`
 * — critério fixo, igual ao que finGerarReceitaVendaAssinatura()/
 * finGerarPlanoParcelamentoVenda() sempre gravam pra entrada, nos 2
 * caminhos — Asaas ou local — nunca depende do nome da categoria).
 * Direto ligado ao bullet de hoje (entrada sempre nasce 'pendente',
 * confirmação é manual contra o extrato do C6) — aqui é exatamente a FILA
 * de conciliação: lista toda entrada ainda pendente, com ação "✅ Marcar
 * pago" na própria linha. Sem filtro de período de propósito (diferente
 * dos cards do grid acima) — uma entrada de 2 meses atrás que ainda não
 * foi conciliada não pode sumir da lista só porque o mês mudou, mesmo
 * raciocínio do card "⏰ Contas atrasadas" (todos_periodos).
 */
$entradasVendaPendentes = $db->query("
    SELECT l.id, l.valor, l.data_vencimento, l.cliente_nome_manual, l.venda_id, l.status,
           v.comprador_nome, o.veiculo_marca, o.veiculo_modelo
    FROM fin_lancamentos l
    LEFT JOIN vendas v ON v.id = l.venda_id
    LEFT JOIN oportunidades o ON o.id = v.oportunidade_id
    -- 30/10/2026: entrada que passou do vencimento vira 'atrasado' sozinha
    -- e sumia daqui — continua na fila até alguém dar baixa.
    WHERE l.origem = 'parcelamento_venda' AND l.parcela_numero = 0 AND l.status IN ('pendente', 'atrasado')
    ORDER BY l.data_vencimento ASC, l.id ASC
")->fetchAll(PDO::FETCH_ASSOC);
$totalEntradasVendaPendentes = array_sum(array_column($entradasVendaPendentes, 'valor'));

// 29/11/2026, "ao gerar parcelamento já gera no Asaas?" → não: o plano nasce
// local e só vira cobrança real pelo botão "💳 Gerar cobrança real no Asaas"
// da venda, depois do contrato assinado. Lista as vendas já assinadas que
// ainda têm parcela LOCAL pendente (nunca convertida) — o cliente não recebe
// boleto até alguém clicar. Mesmo critério do botão em admin/venda.php
// (etapa vendido, plano mensal, parcela > 0 fora do Asaas); locação fora.
$vendasSemAsaas = $db->query("
    SELECT v.id, v.comprador_nome, v.data_venda, o.veiculo_marca, o.veiculo_modelo, o.veiculo_placa,
           COUNT(l.id) AS qtd, COALESCE(SUM(l.valor), 0) AS total, MIN(l.data_vencimento) AS prox_venc
    FROM vendas v
    JOIN fin_lancamentos l ON l.venda_id = v.id AND l.parcela_numero > 0
         AND COALESCE(l.origem, '') != 'asaas' AND l.status IN ('pendente', 'atrasado')
    LEFT JOIN oportunidades o ON o.id = v.oportunidade_id
    WHERE v.etapa = 'vendido' AND COALESCE(v.tipo_contrato, 'venda') != 'locacao'
      AND COALESCE(v.parcelamento_periodicidade, 'mensal') != 'semanal'
    GROUP BY v.id
    ORDER BY prox_venc ASC, v.id ASC
")->fetchAll(PDO::FETCH_ASSOC);

// 27/10/2026 — despesas operacionais (puxada, despachante...) lançadas pelo
// consultor com comprovante; o financeiro confere e aprova (marca pago) ou recusa.
$stDespOp = $db->prepare("
    SELECT l.id, l.valor, l.descricao, l.observacoes, l.created_at, l.oportunidade_id,
           (COALESCE(l.drive_file_id,'') != '' OR COALESCE(l.arquivo_url,'') != '') AS tem_anexo,
           c.nome AS categoria_nome, c.icone
    FROM fin_lancamentos l
    LEFT JOIN fin_categorias c ON c.id = l.categoria_id
    WHERE l.observacoes LIKE ? AND l.status IN ('pendente','atrasado')
    ORDER BY l.created_at ASC, l.id ASC
");
$stDespOp->execute([FIN_DESPESA_OPERACIONAL_MARCA . '%']);
$despesasOperacionaisPendentes = $stDespOp->fetchAll(PDO::FETCH_ASSOC);
$totalDespesasOperacionaisPendentes = array_sum(array_column($despesasOperacionaisPendentes, 'valor'));

/**
 * 06/10/2026, "no finaceiro da exibir cads carros comprados esses mes
 * carros vendidos clica neles exibi a lista" — "valor basedo no contrato
 * assinado". Mesma referência de data já usada em admin/veiculos.php
 * (compra, ref_posse) e agora espelhada em admin/vendas.php (venda,
 * refVendaExpr): prioriza a data de ASSINATURA do contrato — quando já
 * assinado — em vez de data_compra/data_venda crua, porque é o momento
 * real em que o negócio se tornou definitivo (contrato ainda sem
 * assinatura pode cair, mesmo já marcado fechado/vendido no sistema).
 * Cai pra data_compra/data_venda só quando não existe contrato assinado
 * ainda (ex: veículo cadastrado manualmente na frota, cf.
 * criarVeiculoManualFrota()). Clicar no card manda pros mesmos
 * admin/veiculos.php / admin/vendas.php com `?de=&ate=` — a mesma janela
 * do período selecionado aqui (mês fechado OU últimos 30/60/90 dias),
 * não um filtro próprio novo; os dois já aplicam esse filtro na mesma
 * referência de data (ver $refPosseExpr/$refVendaExpr nesses arquivos).
 */
$stmtCarrosComprados = $db->prepare("
    SELECT COUNT(*) AS qtd, COALESCE(SUM(o.valor_final),0) AS total
    FROM oportunidades o
    LEFT JOIN (
        SELECT oportunidade_id, MAX(assinado_em) AS assinado_em
        FROM contratos WHERE tipo = 'compra' AND assinado_em IS NOT NULL
        GROUP BY oportunidade_id
    ) ctr ON ctr.oportunidade_id = o.id
    WHERE o.etapa = 'fechado' AND COALESCE(o.sem_compra, 0) = 0 AND COALESCE(o.oculto_estoque_motivo, '') NOT LIKE 'Cadastro duplicado%'
      AND date(COALESCE(ctr.assinado_em, o.data_compra, o.updated_at)) BETWEEN ? AND ?
");
$stmtCarrosComprados->execute([$inicioMes, $fimMes]);
$carrosComprados = $stmtCarrosComprados->fetch(PDO::FETCH_ASSOC) ?: ['qtd' => 0, 'total' => 0];

// 29/11/2026, "coloca card carros comprados últimos 3 meses" — mesma query e
// mesma referência de data (contrato assinado), janela fixa de 3 meses até
// hoje, independente do período escolhido no filtro da tela.
$inicio3m = date('Y-m-d', strtotime('-3 months'));
$hoje3m = date('Y-m-d');
$stmtCarrosComprados->execute([$inicio3m, $hoje3m]);
$carrosComprados3m = $stmtCarrosComprados->fetch(PDO::FETCH_ASSOC) ?: ['qtd' => 0, 'total' => 0];

$stmtCarrosVendidos = $db->prepare("
    SELECT COUNT(*) AS qtd, COALESCE(SUM(v.preco_venda),0) AS total
    FROM vendas v
    LEFT JOIN (
        SELECT venda_id, MAX(assinado_em) AS assinado_em
        FROM contratos WHERE tipo = 'venda' AND venda_id IS NOT NULL AND assinado_em IS NOT NULL
        GROUP BY venda_id
    ) ctrv ON ctrv.venda_id = v.id
    WHERE v.etapa = 'vendido'
      AND EXISTS (SELECT 1 FROM contratos csc WHERE csc.venda_id = v.id AND csc.tipo = 'venda' AND csc.status = 'assinado')
      AND date(COALESCE(ctrv.assinado_em, v.data_venda)) BETWEEN ? AND ?
");
$stmtCarrosVendidos->execute([$inicioMes, $fimMes]);
$carrosVendidos = $stmtCarrosVendidos->fetch(PDO::FETCH_ASSOC) ?: ['qtd' => 0, 'total' => 0];
?>
<!doctype html>
<html lang="pt-br">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Financeiro — Fastcar CRM</title>
<link rel="stylesheet" href="/admin/assets/style.css?v=<?= @filemtime(__DIR__ . '/assets/style.css') ?: 1 ?>">
<link rel="stylesheet" href="/admin/assets/mobile.css?v=<?= @filemtime(__DIR__ . '/assets/mobile.css') ?: 1 ?>">
<script src="/admin/assets/mobile.js?v=<?= @filemtime(__DIR__ . '/assets/mobile.js') ?: 1 ?>" defer></script>
<?php include __DIR__ . '/_pwa_head.php'; ?>
</head>
<body>
<?php include __DIR__ . '/_impersonando_banner.php'; ?>
<?php include __DIR__ . '/_topbar.php'; ?>
<main>
<?php include __DIR__ . '/_ponto_card.php'; ?>

<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:1rem;margin-bottom:1.5rem">
  <h1 style="margin:0">🧾 Financeiro</h1>
  <div style="display:flex;gap:.5rem;flex-wrap:wrap">
    <a href="/admin/financeiro-lancamentos.php" class="btn-primary" style="width:auto">➕ Novo lançamento</a>
    <a href="/admin/financeiro-relatorios.php" class="btn" style="width:auto;background:#6d28d9;color:#fff;border:none">📊 Relatórios / DRE</a>
    <?php if (($_SESSION['admin_perfil'] ?? '') === 'super_admin'): ?><a href="/admin/relatorio_mes.php" class="btn" style="width:auto">📈 Resumo do mês</a><?php endif; ?>
    <a href="/admin/financeiro-categorias.php" class="btn" style="width:auto">🏷️ Categorias</a>
    <a href="/admin/financeiro-fornecedores.php" class="btn" style="width:auto">🏭 Fornecedores</a>
    <a href="/admin/financeiro-colaboradores.php" class="btn" style="width:auto">👥 Colaboradores</a>
    <a href="/admin/financeiro-asaas.php" class="btn" style="width:auto">🔄 Asaas</a>
    <a href="/admin/clientes.php" class="btn" style="width:auto">🙋 Clientes</a>
    <a href="/admin/financeiro-cobrancas.php" class="btn" style="width:auto">📞 Cobranças</a>
    <a href="/admin/financeiro_inbox.php" class="btn" style="width:auto">💬 WhatsApp Cobrança</a>
  </div>
</div>

<?php if (!$asaasPendenteImportar): ?>
<div class="alerta-info">ℹ️ Integração com Asaas ainda não configurada — <a href="/admin/configuracoes.php">configure a chave da API</a> pra importar clientes/cobranças de lá.</div>
<?php endif; ?>

<div class="card" style="margin-bottom:1.5rem;display:flex;gap:1rem;flex-wrap:wrap;align-items:center">
  <form method="GET" style="display:flex;align-items:center;gap:.5rem">
    <label style="font-weight:600">Período:</label>
    <input type="month" name="mes" value="<?= e($mesRef) ?>" onchange="this.form.submit()">
  </form>
  <div style="display:flex;gap:.5rem">
    <?php foreach ([30, 60, 90] as $dias): ?>
      <a class="btn<?= $fPeriodo === $dias ? '-primary' : '' ?>" style="width:auto"
         href="/admin/financeiro.php?periodo=<?= $dias ?>">Últimos <?= $dias ?> dias</a>
    <?php endforeach; ?>
  </div>
  <span style="color:var(--muted);font-size:.85rem">
    Mostrando: <?= date('d/m/Y', strtotime($inicioMes)) ?> até <?= date('d/m/Y', strtotime($fimMes)) ?>
    <?php if ($fPeriodo): ?> — <a href="/admin/financeiro.php">voltar pro mês corrente</a><?php endif; ?>
  </span>
</div>

<div class="grid-cards" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:1rem;margin-bottom:1.5rem">
  <a class="card" href="/admin/financeiro-lancamentos.php?tipo=receita&status=pago&de=<?= e($inicioMes) ?>&ate=<?= e($fimMes) ?>" style="display:block;color:inherit;text-decoration:none;border-top:4px solid #16a34a">
    <div style="font-size:.8rem;color:var(--muted);font-weight:600">💰 Receita realizada do mês</div>
    <div style="font-size:1.6rem;font-weight:800;color:#16a34a">R$ <?= number_format($totalReceitas, 2, ',', '.') ?></div>
    <div style="font-size:.7rem;color:var(--muted)">só o que já foi pago de verdade</div>
  </a>
  <a class="card" href="/admin/financeiro-lancamentos.php?tipo=receita&status=pendente&de=<?= e($inicioMes) ?>&ate=<?= e($fimMes) ?>" style="display:block;color:inherit;text-decoration:none;border-top:4px solid #0ea5e9">
    <div style="font-size:.8rem;color:var(--muted);font-weight:600">📅 Receita prevista (pendente)</div>
    <div style="font-size:1.6rem;font-weight:800;color:#0ea5e9">R$ <?= number_format($totalReceitasPrevistas, 2, ',', '.') ?></div>
    <div style="font-size:.7rem;color:var(--muted)">ainda não entrou — ex: cobrança Asaas aguardando pagamento</div>
  </a>
  <a class="card" href="/admin/financeiro-lancamentos.php?tipo=despesa&status=pago&de=<?= e($inicioMes) ?>&ate=<?= e($fimMes) ?>" style="display:block;color:inherit;text-decoration:none;border-top:4px solid #dc2626">
    <div style="font-size:.8rem;color:var(--muted);font-weight:600">💸 Despesa realizada do mês</div>
    <div style="font-size:1.6rem;font-weight:800;color:#dc2626">R$ <?= number_format($totalDespesas, 2, ',', '.') ?></div>
    <div style="font-size:.7rem;color:var(--muted)">só o que já foi pago de verdade</div>
  </a>
  <a class="card" href="/admin/financeiro-lancamentos.php?tipo=despesa&status=pendente&de=<?= e($inicioMes) ?>&ate=<?= e($fimMes) ?>" style="display:block;color:inherit;text-decoration:none;border-top:4px solid #f97316">
    <div style="font-size:.8rem;color:var(--muted);font-weight:600">📅 Despesa prevista (pendente)</div>
    <div style="font-size:1.6rem;font-weight:800;color:#f97316">R$ <?= number_format($totalDespesasPrevistas, 2, ',', '.') ?></div>
    <div style="font-size:.7rem;color:var(--muted)">ainda não foi paga</div>
  </a>
  <a class="card" href="/admin/financeiro-lancamentos.php?tipo=despesa&natureza=fixa&de=<?= e($inicioMes) ?>&ate=<?= e($fimMes) ?>" style="display:block;color:inherit;text-decoration:none;border-top:4px solid #b45309">
    <div style="font-size:.8rem;color:var(--muted);font-weight:600">📌 Despesas fixas do mês</div>
    <div style="font-size:1.6rem;font-weight:800;color:#b45309">R$ <?= number_format($totalDespesasFixas, 2, ',', '.') ?></div>
  </a>
  <a class="card" href="/admin/financeiro-lancamentos.php?tipo=despesa&natureza=variavel&de=<?= e($inicioMes) ?>&ate=<?= e($fimMes) ?>" style="display:block;color:inherit;text-decoration:none;border-top:4px solid #7c3aed">
    <div style="font-size:.8rem;color:var(--muted);font-weight:600">📊 Despesas variáveis do mês</div>
    <div style="font-size:1.6rem;font-weight:800;color:#7c3aed">R$ <?= number_format($totalDespesasVariaveis, 2, ',', '.') ?></div>
  </a>
  <div class="card" style="border-top:4px solid <?= $saldo >= 0 ? '#16a34a' : '#dc2626' ?>">
    <div style="font-size:.8rem;color:var(--muted);font-weight:600">Saldo do mês (realizado)</div>
    <div style="font-size:1.6rem;font-weight:800;color:<?= $saldo >= 0 ? '#16a34a' : '#dc2626' ?>">R$ <?= number_format($saldo, 2, ',', '.') ?></div>
    <div style="font-size:.7rem;color:var(--muted)">receita paga − despesa paga, nunca mistura previsto</div>
  </div>
  <a class="card" href="/admin/financeiro-lancamentos.php?status=atrasado&todos_periodos=1" style="display:block;color:inherit;text-decoration:none;border-top:4px solid <?= $contasAtrasadas > 0 ? '#dc2626' : '#94a3b8' ?>">
    <div style="font-size:.8rem;color:var(--muted);font-weight:600">⏰ Contas atrasadas</div>
    <div style="font-size:1.6rem;font-weight:800"><?= $contasAtrasadas ?></div>
  </a>
  <a class="card" href="/admin/financeiro-lancamentos.php?origem=comissao_compra&de=<?= e($inicioMes) ?>&ate=<?= e($fimMes) ?>" style="display:block;color:inherit;text-decoration:none;border-top:4px solid #0891b2">
    <div style="font-size:.8rem;color:var(--muted);font-weight:600">🤝 Comissões pagas aos consultores</div>
    <div style="font-size:1.6rem;font-weight:800;color:#0891b2">R$ <?= number_format($totalComissoesConsultores, 2, ',', '.') ?></div>
  </a>
  <a class="card" href="/admin/financeiro-lancamentos.php?origem=comissao_venda&de=<?= e($inicioMes) ?>&ate=<?= e($fimMes) ?>" style="display:block;color:inherit;text-decoration:none;border-top:4px solid #ea580c">
    <div style="font-size:.8rem;color:var(--muted);font-weight:600">🤝 Comissões pagas aos vendedores</div>
    <div style="font-size:1.6rem;font-weight:800;color:#ea580c">R$ <?= number_format($totalComissoesVendedores, 2, ',', '.') ?></div>
  </a>
  <a class="card" href="/admin/veiculos.php?de=<?= e($inicioMes) ?>&ate=<?= e($fimMes) ?>" style="display:block;color:inherit;text-decoration:none;border-top:4px solid #16a34a">
    <div style="font-size:.8rem;color:var(--muted);font-weight:600">🚗 Carros comprados <?= $fPeriodo ? "(últimos {$fPeriodo} dias)" : 'este mês' ?></div>
    <div style="font-size:1.6rem;font-weight:800;color:#16a34a"><?= (int)$carrosComprados['qtd'] ?></div>
    <div style="font-size:.7rem;color:var(--muted)">R$ <?= number_format((float)$carrosComprados['total'], 2, ',', '.') ?> — valor baseado no contrato assinado</div>
  </a>
  <a class="card" href="/admin/relatorio_lucro_veiculos.php?filtro=todos&compra_de=<?= e($inicio3m) ?>&compra_ate=<?= e($hoje3m) ?>" title="Ver esses carros no relatório de lucro por carro" style="display:block;color:inherit;text-decoration:none;border-top:4px solid #15803d">
    <div style="font-size:.8rem;color:var(--muted);font-weight:600">🚗 Carros comprados (últimos 3 meses)</div>
    <div style="font-size:1.6rem;font-weight:800;color:#15803d"><?= (int)$carrosComprados3m['qtd'] ?></div>
    <div style="font-size:.7rem;color:var(--muted)">R$ <?= number_format((float)$carrosComprados3m['total'], 2, ',', '.') ?> — de <?= date('d/m/Y', strtotime($inicio3m)) ?> até hoje · ver lucro por carro →</div>
  </a>
  <a class="card" href="/admin/vendas.php?etapa=vendido&de=<?= e($inicioMes) ?>&ate=<?= e($fimMes) ?>" style="display:block;color:inherit;text-decoration:none;border-top:4px solid #ea580c">
    <div style="font-size:.8rem;color:var(--muted);font-weight:600">🚙 Carros vendidos <?= $fPeriodo ? "(últimos {$fPeriodo} dias)" : 'este mês' ?></div>
    <div style="font-size:1.6rem;font-weight:800;color:#ea580c"><?= (int)$carrosVendidos['qtd'] ?></div>
    <div style="font-size:.7rem;color:var(--muted)">R$ <?= number_format((float)$carrosVendidos['total'], 2, ',', '.') ?> — valor baseado no contrato assinado</div>
  </a>
  <a class="card" href="#despesas-operacionais" style="display:block;color:inherit;text-decoration:none;border-top:4px solid #db2777">
    <div style="font-size:.8rem;color:var(--muted);font-weight:600">💸 Despesas operacionais a aprovar</div>
    <div style="font-size:1.6rem;font-weight:800;color:#db2777"><?= count($despesasOperacionaisPendentes) ?></div>
    <div style="font-size:.7rem;color:var(--muted)">R$ <?= number_format($totalDespesasOperacionaisPendentes, 2, ',', '.') ?> — puxada, despachante... lançadas pelo consultor</div>
  </a>
</div>

<div class="card">
  <h2 style="margin-bottom:1rem">⏰ Contas a vencer nos próximos 7 dias</h2>
  <?php if (!$contasVencer7): ?>
    <p style="color:var(--muted);font-size:.85rem">Nenhuma conta a vencer nos próximos 7 dias.</p>
  <?php else: ?>
    <table class="tabela-oportunidades">
      <thead><tr><th>Vencimento</th><th>Descrição</th><th>Categoria</th><th>Valor</th></tr></thead>
      <tbody>
      <?php foreach ($contasVencer7 as $c): ?>
        <tr>
          <td><?= date('d/m', strtotime($c['data_vencimento'])) ?></td>
          <td><a href="/admin/financeiro-lancamentos.php?action=edit&id=<?= (int)$c['id'] ?>"><?= e($c['descricao']) ?></a></td>
          <td><?= e(($c['icone'] ?? '') . ' ' . ($c['categoria_nome'] ?? '—')) ?></td>
          <td style="font-weight:600"><?= $c['tipo'] === 'receita' ? '+' : '-' ?> R$ <?= number_format((float)$c['valor'], 2, ',', '.') ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<div class="card" id="despesas-operacionais">
  <h2 style="margin-bottom:1rem">💸 Despesas operacionais — conferir e aprovar</h2>
  <p style="color:var(--muted);font-size:.85rem;margin-top:-.5rem">
    Lançadas pelo consultor com comprovante (puxada, despachante...). Confira o comprovante e aprove (vira <strong>pago</strong>) ou recuse.
    Total pendente: <strong>R$ <?= number_format($totalDespesasOperacionaisPendentes, 2, ',', '.') ?></strong>
    (<?= count($despesasOperacionaisPendentes) ?>).
  </p>
  <?php if (!$despesasOperacionaisPendentes): ?>
    <p style="color:var(--muted);font-size:.85rem">Nenhuma despesa operacional esperando conferência. 🎉</p>
  <?php else: ?>
    <table class="tabela-oportunidades">
      <thead><tr><th>Despesa</th><th>Oportunidade</th><th>Valor</th><th>Lançada por</th><th>Comprovante</th><th>Ações</th></tr></thead>
      <tbody>
      <?php foreach ($despesasOperacionaisPendentes as $dp): ?>
        <tr>
          <td><?= e(($dp['icone'] ?? '') . ' ' . ($dp['categoria_nome'] ?: $dp['descricao'])) ?></td>
          <td><?= $dp['oportunidade_id'] ? '#' . (int)$dp['oportunidade_id'] : '—' ?></td>
          <td style="font-weight:700;color:var(--vermelho, #dc2626)">R$ <?= number_format((float)$dp['valor'], 2, ',', '.') ?></td>
          <td><small><?= e(preg_replace('/^' . preg_quote(FIN_DESPESA_OPERACIONAL_MARCA, '/') . ':\s*/', '', (string)$dp['observacoes'])) ?></small></td>
          <td><?= $dp['tem_anexo'] ? '<a href="/admin/ver_anexo_financeiro.php?id=' . (int)$dp['id'] . '" target="_blank">📄 ver</a>' : '—' ?></td>
          <td>
            <form method="POST" action="/admin/financeiro-lancamentos.php" style="display:inline">
              <?= csrfField() ?>
              <input type="hidden" name="acao" value="marcar_pago">
              <input type="hidden" name="id" value="<?= (int)$dp['id'] ?>">
              <button type="submit" class="btn-texto" title="Conferido — aprovar (marca pago)">✅ Aprovar</button>
            </form>
            <form method="POST" action="/admin/financeiro-lancamentos.php" style="display:inline" onsubmit="return confirmarAcao(this, 'Recusar esta despesa? Ela fica cancelada (o registro continua no histórico).');">
              <?= csrfField() ?>
              <input type="hidden" name="acao" value="cancelar">
              <input type="hidden" name="id" value="<?= (int)$dp['id'] ?>">
              <input type="hidden" name="motivo_cancelamento" value="Recusada na conferência do financeiro">
              <button type="submit" class="btn-texto perigo">🚫 Recusar</button>
            </form>
            <a class="btn-texto" href="/admin/financeiro-lancamentos.php?action=edit&id=<?= (int)$dp['id'] ?>">✏️ Corrigir</a>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<?php if ($vendasSemAsaas): $podeAbrirVenda = podeAcessarVendas(); ?>
<div class="card" style="border-left:4px solid #dc2626">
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
        <td><?= e($va['comprador_nome'] ?: '—') ?></td>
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

<div class="card">
  <h2 style="margin-bottom:1rem">💰 Entrada de venda de veículo — a conciliar</h2>
  <p style="color:var(--muted);font-size:.85rem;margin-top:-.5rem">
    Entrada nasce sempre <strong>pendente</strong> (dinheiro cai direto no C6, nunca passa pelo Asaas) —
    confirme aqui depois de bater com o extrato do banco. Total pendente: <strong>R$ <?= number_format($totalEntradasVendaPendentes, 2, ',', '.') ?></strong>
    (<?= count($entradasVendaPendentes) ?> entrada<?= count($entradasVendaPendentes) === 1 ? '' : 's' ?>).
  </p>
  <?php if (!$entradasVendaPendentes): ?>
    <p style="color:var(--muted);font-size:.85rem">Nenhuma entrada de venda pendente de conciliação. 🎉</p>
  <?php else: ?>
    <table class="tabela-oportunidades">
      <thead><tr><th>Vencimento</th><th>Venda</th><th>Comprador</th><th>Veículo</th><th>Valor</th><th>Ações</th></tr></thead>
      <tbody>
      <?php foreach ($entradasVendaPendentes as $e): ?>
        <tr>
          <td><?= $e['data_vencimento'] ? date('d/m/Y', strtotime($e['data_vencimento'])) : '—' ?><?= $e['status'] === 'atrasado' ? '<br><span class="badge badge-atraso">⚠️ atrasada</span>' : '' ?></td>
          <td><?= $e['venda_id'] ? '<a href="/admin/venda.php?id=' . (int)$e['venda_id'] . '">#' . (int)$e['venda_id'] . '</a>' : '—' ?></td>
          <td><?= e($e['comprador_nome'] ?: $e['cliente_nome_manual'] ?: '—') ?></td>
          <td><?= e(trim(($e['veiculo_marca'] ?? '') . ' ' . ($e['veiculo_modelo'] ?? '')) ?: '—') ?></td>
          <td style="font-weight:700;color:#0ea5e9">R$ <?= number_format((float)$e['valor'], 2, ',', '.') ?></td>
          <td>
            <form method="POST" action="/admin/financeiro-lancamentos.php" style="display:inline">
              <?= csrfField() ?>
              <input type="hidden" name="acao" value="marcar_pago">
              <input type="hidden" name="id" value="<?= (int)$e['id'] ?>">
              <button type="submit" class="btn-texto" title="Marcar pago (confirmado no extrato do C6)">✅ Marcar pago</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<div class="card">
  <h2 style="margin-bottom:1rem">🤝 Comissões por consultor (compra) — <?= $fPeriodo ? "últimos {$fPeriodo} dias" : date('m/Y', strtotime($inicioMes)) ?></h2>
  <?php if (!$comissoesPorConsultor): ?>
    <p style="color:var(--muted);font-size:.85rem">Nenhuma comissão automática de compra neste período.</p>
  <?php else: ?>
    <table class="tabela-oportunidades">
      <thead><tr><th>Consultor</th><th>Compras fechadas</th><th>Total recebido</th></tr></thead>
      <tbody>
      <?php foreach ($comissoesPorConsultor as $c): ?>
        <tr>
          <td><?= e($c['consultor_nome'] ?: '(colaborador removido)') ?></td>
          <td><?= (int)$c['qtd'] ?></td>
          <td style="font-weight:700;color:#0891b2">R$ <?= number_format((float)$c['total'], 2, ',', '.') ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p style="margin-top:.75rem"><a href="/admin/financeiro-lancamentos.php?origem=comissao_compra&de=<?= e($inicioMes) ?>&ate=<?= e($fimMes) ?>">Ver todos os lançamentos de comissão →</a></p>
  <?php endif; ?>
</div>

<div class="card">
  <h2 style="margin-bottom:1rem">🤝 Comissões por vendedor (venda) — <?= $fPeriodo ? "últimos {$fPeriodo} dias" : date('m/Y', strtotime($inicioMes)) ?></h2>
  <?php if (!$comissoesPorVendedor): ?>
    <p style="color:var(--muted);font-size:.85rem">Nenhuma comissão automática de venda neste período.</p>
  <?php else: ?>
    <table class="tabela-oportunidades">
      <thead><tr><th>Vendedor</th><th>Vendas fechadas</th><th>Total recebido</th></tr></thead>
      <tbody>
      <?php foreach ($comissoesPorVendedor as $c): ?>
        <tr>
          <td><?= e($c['vendedor_nome'] ?: '(colaborador removido)') ?></td>
          <td><?= (int)$c['qtd'] ?></td>
          <td style="font-weight:700;color:#ea580c">R$ <?= number_format((float)$c['total'], 2, ',', '.') ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p style="margin-top:.75rem"><a href="/admin/financeiro-lancamentos.php?origem=comissao_venda&de=<?= e($inicioMes) ?>&ate=<?= e($fimMes) ?>">Ver todos os lançamentos de comissão →</a></p>
  <?php endif; ?>
</div>

</main>
<?php include __DIR__ . '/_pwa_register.php'; ?>
<?php include __DIR__ . '/_notify.php'; ?>
<?php include __DIR__ . '/_scroll_restore.php'; ?>
<?php include __DIR__ . '/_acao_popup.php'; ?>
<?php include __DIR__ . '/_confirm_dialog.php'; ?>
<?php include __DIR__ . '/_zapi_status.php'; ?>
</body>
</html>
