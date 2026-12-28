<?php
/**
 * Dashboard — lista de oportunidades abertas, agrupável por etapa.
 * "Toda oportunidade aberta precisa de responsável e próxima ação, com
 * alerta de atraso" (regra #5 do CLAUDE.md) — linha atrasada fica
 * destacada aqui mesmo, sem esperar o cron avisar por WhatsApp.
 */

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../includes/dashboard.php';

$db = getDB();
$perfil = $_SESSION['admin_perfil'];
$meuId = (int)$_SESSION['admin_id'];
// Consultor só vê as próprias oportunidades no funil — cuida da carteira
// dele (atendimento + negociação, blocos 5-6 mesclados); super_admin vê a
// empresa inteira (visão geral).
$souDono = $perfil === 'consultor';

// Lista pro seletor "Consultor responsável" do modal de nova oportunidade
// manual (05/10/2026, ver handler mais abaixo) — só quem vê a empresa
// inteira escolhe; consultor sempre cria pra própria carteira, sem
// seletor. Mesmo filtro já usado em admin/veiculos.php::$consultoresParaCompra.
$consultoresParaOportunidadeManual = $souDono ? [] : array_values(array_filter(
    listarUsuarios(true),
    fn($u) => in_array($u['perfil'], ['consultor', 'super_admin'], true)
));

// 28/09/2026, "separa eses leads" — botão rápido de classificar tipo de
// veículo direto na linha da tabela (ver mais abaixo), pra não precisar
// abrir cada oportunidade uma por uma só pra marcar carro/moto/etc.
// Consultor só classifica lead da própria carteira (mesma trava de
// $souDono do resto da página); supervisor nunca chega aqui (bloqueado
// antes de qualquer form aparecer na tela, mas o guard do servidor é o
// que importa de verdade, nunca só esconder o botão).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'classificar_tipo_veiculo') {
    if (!validateCSRF($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit('Sessão expirada, recarregue a página.');
    }
    if ($perfil === 'supervisor') {
        http_response_code(403);
        exit('Perfil de supervisão só acompanha, não altera oportunidades.');
    }
    $idPost = (int)($_POST['id'] ?? 0);
    $tipoPost = (string)($_POST['tipo'] ?? '');
    try {
        // 30/10/2026, "permita escolher" — tipo do veículo é só classificação,
        // qualquer um (menos supervisor) pode marcar/trocar, mesmo lead de
        // outra carteira ou sem responsável.
        classificarTipoVeiculo($idPost, $tipoPost);
    } catch (Throwable $e) {
        // 30/10/2026 — antes falhava calado; agora avisa o motivo no banner.
        $qsErr = $_GET; unset($qsErr['bulk_sucesso'], $qsErr['bulk_ignorados'], $qsErr['bulk_erro']);
        header('Location: /admin/index.php?' . http_build_query($qsErr + ['bulk_erro' => 'Não deu pra mudar o tipo: ' . $e->getMessage()]));
        exit;
    }
    header('Location: /admin/index.php?' . http_build_query($_GET));
    exit;
}

// 29/09/2026, pedido direto: "permitir que selecione em massa os leads pra
// marcar... desistiu... negocio [pode] retornar" — seleção em massa na
// tabela, pra marcar várias oportunidades como perdidas de uma vez.
// Reaproveita marcarPerdidaEmMassa() (includes/oportunidades.php) — nunca
// apaga nada, só encerra o funil com motivo/histórico, mesma disciplina de
// marcarPerdida() de sempre; reabrir depois continua manual normal.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'marcar_perdida_massa') {
    if (!validateCSRF($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit('Sessão expirada, recarregue a página.');
    }
    if ($perfil === 'supervisor') {
        http_response_code(403);
        exit('Perfil de supervisão só acompanha, não altera oportunidades.');
    }
    $idsPost = array_map('intval', (array)($_POST['ids'] ?? []));
    $motivoPost = clean((string)($_POST['motivo'] ?? ''));
    $bulkQs = [];
    if (!$idsPost) {
        $bulkQs = ['bulk_erro' => 'Nenhuma oportunidade selecionada.'];
    } elseif ($motivoPost === '') {
        $bulkQs = ['bulk_erro' => 'Motivo é obrigatório.'];
    } else {
        try {
            $r = marcarPerdidaEmMassa($idsPost, $motivoPost, $meuId, false, $souDono ? $meuId : null);
            $bulkQs = ['bulk_sucesso' => $r['sucesso'], 'bulk_ignorados' => $r['ignorados']];
        } catch (Throwable $e) {
            $bulkQs = ['bulk_erro' => $e->getMessage()];
        }
    }
    $qs = $_GET;
    unset($qs['bulk_sucesso'], $qs['bulk_ignorados'], $qs['bulk_erro']);
    header('Location: /admin/index.php?' . http_build_query(array_merge($qs, $bulkQs)));
    exit;
}

// 28/10/2026 — "ta caindo leads de venda para os consultores" → mover pra
// vendas quem quer COMPRAR um veículo (moverOportunidadeParaVendas()).
// Consultor só move a própria carteira.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'mover_vendas_massa') {
    if (!validateCSRF($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit('Sessão expirada, recarregue a página.');
    }
    if ($perfil === 'supervisor') {
        http_response_code(403);
        exit('Perfil de supervisão só acompanha, não altera oportunidades.');
    }
    $idsPost = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))));
    $movidas = 0; $ignoradas = 0;
    foreach ($idsPost as $idMov) {
        if ($souDono) {
            $stDono = $db->prepare('SELECT responsavel_id FROM oportunidades WHERE id = ?');
            $stDono->execute([$idMov]);
            if ((int)$stDono->fetchColumn() !== $meuId) { $ignoradas++; continue; }
        }
        $rMov = moverOportunidadeParaVendas($idMov, $meuId, 'Movido manualmente do funil de compra');
        !empty($rMov['ok']) ? $movidas++ : $ignoradas++;
    }
    $qs = $_GET;
    unset($qs['bulk_sucesso'], $qs['bulk_ignorados'], $qs['bulk_erro'], $qs['bulk_destino'], $qs['bulk_vendas']);
    $bulkQs = $idsPost ? ['bulk_vendas' => $movidas, 'bulk_ignorados' => $ignoradas] : ['bulk_erro' => 'Nenhuma oportunidade selecionada.'];
    header('Location: /admin/index.php?' . http_build_query(array_merge($qs, $bulkQs)));
    exit;
}

// 29/09/2026, "coloca fitro por super admin - puxar leads dos consultores"
// — reatribuição em massa dos leads selecionados pra outro consultor.
// Reaproveita reatribuirEmMassa() (includes/oportunidades.php) — sempre
// grava histórico por oportunidade, nunca UPDATE em lote direto (regra
// #6). Só quem vê a empresa inteira pode "puxar" (nunca consultor
// reatribuindo em massa pra si mesmo — o servidor nunca confia só em
// esconder o botão na tela).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'reatribuir_massa') {
    if (!validateCSRF($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit('Sessão expirada, recarregue a página.');
    }
    if ($perfil === 'supervisor') {
        http_response_code(403);
        exit('Perfil de supervisão só acompanha, não altera oportunidades.');
    }
    if ($souDono) {
        http_response_code(403);
        exit('Reatribuição em massa só disponível pra quem vê a empresa inteira.');
    }
    $idsPost = array_map('intval', (array)($_POST['ids'] ?? []));
    $novoResponsavelPost = (int)($_POST['novo_responsavel_id'] ?? 0);
    $bulkQs = [];
    if (!$idsPost) {
        $bulkQs = ['bulk_erro' => 'Nenhuma oportunidade selecionada.'];
    } elseif ($novoResponsavelPost <= 0) {
        $bulkQs = ['bulk_erro' => 'Escolha um consultor de destino.'];
    } else {
        try {
            $r = reatribuirEmMassa($idsPost, $novoResponsavelPost, $meuId);
            $bulkQs = ['bulk_sucesso' => $r['sucesso'], 'bulk_ignorados' => $r['ignorados'], 'bulk_destino' => $r['destino_nome']];
        } catch (Throwable $e) {
            $bulkQs = ['bulk_erro' => $e->getMessage()];
        }
    }
    $qs = $_GET;
    unset($qs['bulk_sucesso'], $qs['bulk_ignorados'], $qs['bulk_erro'], $qs['bulk_destino']);
    header('Location: /admin/index.php?' . http_build_query(array_merge($qs, $bulkQs)));
    exit;
}

// 29/09/2026, "campo de observação manual para digitar consultor" —
// anotação livre editável direto na linha da tabela, só enquanto a
// oportunidade ainda está ativa (quando encerrada, a tela reaproveita
// motivo_perda em vez de aceitar edição aqui — confirmado com o usuário).
// Mesmo padrão de guard/dono/best-effort do classificar_tipo_veiculo acima.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'atualizar_observacao_manual') {
    if (!validateCSRF($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit('Sessão expirada, recarregue a página.');
    }
    if ($perfil === 'supervisor') {
        http_response_code(403);
        exit('Perfil de supervisão só acompanha, não altera oportunidades.');
    }
    $idObsPost = (int)($_POST['id'] ?? 0);
    $obsPost = (string)($_POST['observacao'] ?? '');
    try {
        if ($souDono) {
            $stmtDonoObs = $db->prepare('SELECT responsavel_id, etapa FROM oportunidades WHERE id = ?');
            $stmtDonoObs->execute([$idObsPost]);
            $opDonoObs = $stmtDonoObs->fetch();
            if (!$opDonoObs || (int)$opDonoObs['responsavel_id'] !== $meuId) {
                throw new RuntimeException('Essa oportunidade não é da sua carteira.');
            }
        }
        atualizarObservacaoManual($idObsPost, $obsPost);
    } catch (Throwable $e) {
        // best-effort — se falhar (id inválido, não é dono), só não salva;
        // a lista recarrega igual, sem quebrar a página.
    }
    header('Location: /admin/index.php?' . http_build_query($_GET));
    exit;
}

// 16/11/2026 — "todos leads encerrados por falta de resposta criar uma fila
// redistribuir": reabre TODOS da aba "🤖 Encerrados sem resposta" e divide
// por igual entre os consultores, nunca pro mesmo de antes. Só super_admin.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'reabrir_distribuir_encerrados_auto') {
    if (!validateCSRF($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit('Sessão expirada, recarregue a página.');
    }
    if ($perfil !== 'super_admin') {
        http_response_code(403);
        exit('Só o super admin pode redistribuir a fila de encerrados.');
    }
    $rDist = reabrirEDistribuirEncerradosSemResposta($meuId);
    $partesDist = [];
    foreach ($rDist['por_consultor'] as $nomeDist => $qtdDist) $partesDist[] = "{$nomeDist}: {$qtdDist}";
    $_SESSION['flash_redistrib_encerrados'] = "{$rDist['reabertos']} lead(s) reaberto(s) e redistribuído(s)" . ($partesDist ? ' — ' . implode(', ', $partesDist) : '') . '.';
    header('Location: /admin/index.php');
    exit;
}

// 22/10/2026, "temos adcionar uma opção de clientes encerrado para voltar
// pois ancerram cliente por engano" — botão "↩️ Reabrir" na aba "❌
// Encerradas", chamando reabrirOportunidade() (includes/oportunidades.php).
// Até aqui só existia via CLI (install/reabrir_lead.php); mesmo guard de
// supervisor/dono dos outros handlers desta página.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'reabrir_oportunidade') {
    if (!validateCSRF($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit('Sessão expirada, recarregue a página.');
    }
    if ($perfil === 'supervisor') {
        http_response_code(403);
        exit('Perfil de supervisão só acompanha, não altera oportunidades.');
    }
    $idReabrirPost = (int)($_POST['id'] ?? 0);
    try {
        if ($souDono) {
            $stmtDonoReabrir = $db->prepare('SELECT responsavel_id FROM oportunidades WHERE id = ?');
            $stmtDonoReabrir->execute([$idReabrirPost]);
            if ((int)$stmtDonoReabrir->fetchColumn() !== $meuId) {
                throw new RuntimeException('Essa oportunidade não é da sua carteira.');
            }
        }
        reabrirOportunidade($idReabrirPost, $meuId);
    } catch (Throwable $e) {
        // best-effort — se falhar (id inválido, não é dono, já estava ativa),
        // só não reabre; a lista recarrega igual, sem quebrar a página.
    }
    header('Location: /admin/index.php?' . http_build_query($_GET));
    exit;
}

// 05/10/2026, "opçao adcionar uma opotunidade manual" — pedido pra cobrir o
// lead que chegou por ligação, indicação ou presencial, sem nenhuma
// mensagem no WhatsApp pra disparar a entrada normal do funil. Reaproveita
// criarOportunidadeManual() (includes/oportunidades.php) — entra direto em
// crm_preenchido, com histórico gravado via mudarEtapa() (regra #6).
// Mesmo padrão de aviso de duplicidade (nunca bloqueia) já usado em
// admin/veiculos.php::cadastrar_manual — avisa antes de criar se o telefone
// já tiver oportunidade ativa, exige confirmação explícita pra prosseguir.
$erroOportunidadeManual = '';
$avisoDuplicidadeManual = null;
$formularioOportunidadeManualRepetir = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'criar_oportunidade_manual') {
    if (!validateCSRF($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        exit('Sessão expirada, recarregue a página.');
    }
    if ($perfil === 'supervisor') {
        http_response_code(403);
        exit('Perfil de supervisão só acompanha, não cria oportunidade.');
    }
    $telefonePost = (string)($_POST['telefone'] ?? '');
    $duplicidadeManual = buscarOportunidadeAtivaPorTelefone($telefonePost);
    if ($duplicidadeManual && empty($_POST['confirmar_duplicidade'])) {
        $avisoDuplicidadeManual = $duplicidadeManual;
        $formularioOportunidadeManualRepetir = $_POST;
    } else {
        try {
            // Consultor sempre cria pra própria carteira (regra do dashboard,
            // $souDono) — nunca aceita um responsavel_id forjado de outro
            // consultor; quem vê a empresa inteira pode escolher (ou deixar
            // em branco = pra si mesmo), mesmo padrão de criarVeiculoManualFrota().
            $responsavelManualPost = $souDono ? $meuId : (!empty($_POST['responsavel_id']) ? (int)$_POST['responsavel_id'] : null);
            $r = criarOportunidadeManual(
                (string)($_POST['nome'] ?? ''),
                $telefonePost,
                $meuId,
                $responsavelManualPost,
                (string)($_POST['veiculo_marca'] ?? ''),
                (string)($_POST['veiculo_modelo'] ?? ''),
                (string)($_POST['veiculo_ano'] ?? ''),
                (string)($_POST['veiculo_placa'] ?? ''),
                valorMonetario((string)($_POST['valor_pretendido'] ?? '')),
                (string)($_POST['observacao'] ?? '')
            );
            header('Location: /admin/oportunidade.php?id=' . $r['oportunidade_id']);
            exit;
        } catch (Throwable $e) {
            $erroOportunidadeManual = $e->getMessage();
            $formularioOportunidadeManualRepetir = $_POST;
        }
    }
}

$etapaFiltro = (string)($_GET['etapa'] ?? '');
$busca = trim((string)($_GET['q'] ?? ''));
// 28/09/2026, "preciso de um filtro para separar se carro moto caminhão ou
// outros" — filtro por tipo de veículo (oportunidades.tipo_veiculo, campo
// manual escolhido pelo consultor, ver admin/oportunidade.php). Mesmo
// padrão de $busca: combina com etapa/filtro especial, entra em todas as
// queries de contagem da nav pra não desalinhar os números mostrados.
// 'sem_tipo' é valor especial (não existe de verdade em oportunidades.tipo_veiculo)
// — filtra IS NULL em vez de comparar igual, pra achar quem ainda falta
// classificar (ver bullet "separa eses leads", 28/09/2026).
$tiposVeiculoValidos = ['carro', 'moto', 'caminhao', 'outro', 'sem_tipo'];
$tipoVeiculoFiltro = (string)($_GET['tipo_veiculo'] ?? '');
if (!in_array($tipoVeiculoFiltro, $tiposVeiculoValidos, true)) {
    $tipoVeiculoFiltro = '';
}

// 29/09/2026, "coloca fitro por super admin - puxar leads dos consultores"
// — filtro por consultor específico, só faz sentido pra quem vê a empresa
// inteira (super_admin/supervisor); consultor já vê só a própria carteira
// via $souDono, nunca precisa desse filtro. Validado contra um usuário
// de verdade (nunca aceita id forjado). 29/09/2026, "Dayane era consultora
// e virou super admin - so que ela quer no fitro os leads que era dela
// antes" — o filtro é sobre oportunidades.responsavel_id, que não muda
// quando o PERFIL do usuário muda depois; travar a validação em
// perfil='consultor' escondia justamente quem mais precisava do filtro
// (usuário promovido, com carteira antiga). Valida só que o id existe.
$consultorFiltro = 0;
if (!$souDono) {
    $consultorFiltroBruto = (int)($_GET['consultor'] ?? 0);
    if ($consultorFiltroBruto > 0) {
        $stmtConsultorValido = $db->prepare('SELECT id FROM usuarios WHERE id = ?');
        $stmtConsultorValido->execute([$consultorFiltroBruto]);
        if ($stmtConsultorValido->fetchColumn()) {
            $consultorFiltro = $consultorFiltroBruto;
        }
    }
}

// 26/10/2026, "filtro no dashboard dos consultores/vendedores pra fazer
// gestão dos leads — filtro por data, tipo de lead quente etc" — temperatura
// do lead + período de ENTRADA do lead (created_at). Combina com etapa/
// busca/tipo/consultor e entra em todas as contagens da nav.
[$gestaoSql, $gestaoParams, $gestaoQsPartes, $tempFiltro, $periodoEntrada, $entradaDe, $entradaAte, $ordemLista, $ufFiltro] = filtroGestaoLeads($_GET, 'o.temperatura_lead', 'o.created_at', "(SELECT telefone FROM clientes WHERE id = o.cliente_id)");
$qsGestao = $gestaoQsPartes ? '&' . implode('&', $gestaoQsPartes) : '';

// 18/09/2026, "coloca clicavil os cads tipo leads de hoje clicar em cima
// abri os leads" — os cards de KPI (Atrasadas/Leads novos hoje/na semana/
// Em negociação/Fechadas este mês) viraram link pra essa mesma tela com
// `?filtro=...`, listando exatamente o que o card está contando. Nunca se
// combina com `?etapa=` (filtro especial sempre vence — evita o usuário
// cair numa combinação impossível tipo "atrasadas" + "fechado").
$filtroEspecial = (string)($_GET['filtro'] ?? '');
$extraWhere = '';

// 18/09/2026, achado real do usuário: "em dasbord clientes que conluiio
// toda etapa ate pasta como consultor pode localizar nçao tem essa opção"
// — o dashboard inteiro (nav de etapas, busca, tabela) sempre foi
// hard-limitado a ETAPAS_ATIVAS; um cliente que chegou até 'fechado'
// (pasta fechada, bloco 8) literalmente não aparecia em lugar nenhum
// daqui, nem pela busca — a única tela que lista `etapa='fechado'` é a
// Frota (admin/veiculos.php), restrita ao super_admin, então consultor
// (e supervisor, mesmo gap) não tinha NENHUM jeito de achar um cliente já
// fechado a partir do dashboard. "✅ Fechadas" na nav abaixo busca fora do
// conjunto de etapas ativas — monta sua própria lista de etapas pro WHERE
// em vez de sempre usar ETAPAS_ATIVAS.
// 28/12/2026, Jean: "Leads que entrou hoje / ontem / antes de ontem / a 3,4,5,6,7
// dias atrás… Preciso disso no Dashboard" — ?filtro=dia2…dia7 (hoje/ontem
// continuam com o nome de sempre). Mesmo critério dos cards da faixa
// "Leads por dia" abaixo: lead de WhatsApp, ainda em etapa ativa.
if (preg_match('/^dia([2-7])$/', $filtroEspecial, $mDia)) {
    $etapasEscopo = ETAPAS_ATIVAS;
    $extraWhere = " AND o.origem = 'whatsapp' AND date(o.created_at) = date('now','localtime','-" . (int)$mDia[1] . " day')";
} else
switch ($filtroEspecial) {
    case 'hoje':
        $etapasEscopo = ETAPAS_ATIVAS;
        $extraWhere = " AND o.origem = 'whatsapp' AND date(o.created_at) = date('now','localtime')";
        break;
    case 'ontem':
        // 21/09/2026, "pode colocar fitro por dia ontem hoje para saber
        // lista por data dos leads" — mesmo padrão de 'hoje', só um dia
        // antes; permite conferir o que chegou no dia anterior, não só hoje.
        $etapasEscopo = ETAPAS_ATIVAS;
        $extraWhere = " AND o.origem = 'whatsapp' AND date(o.created_at) = date('now','localtime','-1 day')";
        break;
    case 'semana':
        $etapasEscopo = ETAPAS_ATIVAS;
        $extraWhere = " AND o.origem = 'whatsapp' AND o.created_at >= datetime('now','localtime','-7 days')";
        break;
    case 'atrasadas':
        $etapasEscopo = ETAPAS_ATIVAS;
        $extraWhere = " AND o.proxima_acao_em IS NOT NULL AND o.proxima_acao_em < datetime('now','localtime')";
        break;
    case 'negociacao':
        $etapasEscopo = ['negociacao', 'presencial'];
        break;
    case 'encerrados_auto':
        // 09/11/2026, "filtro para leads encerrados automaticamente — pros
        // consultores fazerem follow-up": só os que o sistema encerrou
        // sozinho por silêncio (cron/leads_sem_resposta.php). Mantém o
        // escopo de Encerradas (motivo + botão ↩️ Reabrir na linha).
        $etapasEscopo = ['perdido', 'sem_perfil'];
        $extraWhere = " AND o.motivo_perda LIKE '%encerrado automaticamente%'";
        break;
    case 'reabertos':
        // 16/11/2026, "card roxo nos consultores de leads reabertos do modo
        // encerrados — follow-up": leads que voltaram da fila de encerrados
        // sem resposta (reabrirEDistribuirEncerradosSemResposta) e seguem
        // ativos — o consultor faz o follow-up MANUAL pelo WhatsApp Box
        // (nunca automático, decisão de 16/11/2026).
        $etapasEscopo = ETAPAS_ATIVAS;
        $extraWhere = " AND EXISTS (SELECT 1 FROM oportunidade_historico h WHERE h.oportunidade_id = o.id AND h.observacao LIKE 'Reaberto da fila de encerrados%')";
        break;
    case 'fechado_mes':
        $etapasEscopo = ['fechado'];
        $extraWhere = " AND o.data_compra >= date('now','localtime','start of month')";
        break;
    default:
        $etapasEscopo = match ($etapaFiltro) {
            'fechado' => ['fechado'],
            // 18/09/2026, "colocar os leads de encerrar oportunidade em aba
            // para futuras consultas" — perdido/sem_perfil nunca estavam em
            // ETAPAS_ATIVAS nem na aba Fechadas (só etapa='fechado'), então
            // um lead encerrado sem virar compra literalmente sumia do
            // dashboard pra sempre, sem nenhum jeito de consultar depois
            // (ex: cliente que recusou desta vez pode voltar meses depois).
            'encerradas' => ['perdido', 'sem_perfil'],
            default => ETAPAS_ATIVAS,
        };
}
// "Escopo fechado" (fechado_por em vez de responsavel_id, coluna extra de
// data de fechamento na tabela) vale tanto pra aba "✅ Fechadas" quanto pro
// card "Fechadas este mês" (?filtro=fechado_mes) — os dois terminam no
// mesmo conjunto de etapa ('fechado').
$etapaBuscandoFechadas = $etapasEscopo === ['fechado'];
// 20/11/2026 — veículo cadastrado à mão (sem_compra) é Frota/pasta de venda, nunca pasta de compra.
if ($etapaBuscandoFechadas) $extraWhere .= " AND COALESCE(o.sem_compra, 0) = 0";
// "Escopo encerradas" filtra por responsavel_id igual às etapas ativas
// (nunca teve um "fechado_por" próprio — só a transição pra 'fechado' grava
// isso) — quem estava com a oportunidade quando ela foi perdida/desqualificada.
$etapaBuscandoEncerradas = $etapasEscopo === ['perdido', 'sem_perfil'];
$placeholders = implode(',', array_fill(0, count($etapasEscopo), '?'));

// WHERE construído uma vez só e reaproveitado pra contar o total ANTES de
// paginar (precisa ser o total que bate com ESSE filtro específico —
// etapa + dono + busca — não $totalAtivas mais abaixo, que é sempre a soma
// de TODAS as etapas ativas, serve só pro contador "Todas (N)" da nav).
$where = "WHERE o.etapa IN ({$placeholders}){$extraWhere}";
$params = $etapasEscopo;
if ($souDono) {
    // "Fechadas" filtra por fechado_por (quem executou o fechamento —
    // mesmo campo que dashboardConsultor() já usa pro card "Fechadas este
    // mês", ver includes/dashboard.php) — as etapas ativas continuam
    // filtrando por responsavel_id (quem está cuidando da carteira em
    // aberto agora), que é um conceito diferente.
    // 27/10/2026, "consultor fechou pasta sumiu cliente dele" — fechamento
    // automático (contrato assinado na ZapSign) gravava fechado_por vazio, e a
    // aba Fechadas sumia com o cliente. Agora conta quem fechou OU quem é o
    // responsável — o consultor sempre vê todos os clientes dele.
    if ($etapaBuscandoFechadas) {
        $where .= " AND (o.fechado_por = ? OR o.responsavel_id = ?)";
        $params[] = $meuId;
    } else {
        $where .= " AND o.responsavel_id = ?";
    }
    $params[] = $meuId;
}
if ($filtroEspecial === '' && $etapaFiltro && !$etapaBuscandoFechadas && in_array($etapaFiltro, ETAPAS_ATIVAS, true)) {
    $where .= " AND o.etapa = ?";
    $params[] = $etapaFiltro;
}
if ($busca !== '') {
    // Filtro de busca no dashboard (pedido direto) — nome/telefone do
    // cliente ou marca/modelo/placa do veículo, mesmo padrão de
    // admin/clientes.php e admin/veiculos.php. Precisa do JOIN de
    // clientes, que já existe no $sql abaixo (c.nome/c.telefone) — a
    // query de contagem por etapa também usa esse JOIN, ver mais abaixo.
    $where .= " AND (c.nome LIKE ? OR c.telefone LIKE ? OR o.veiculo_marca LIKE ? OR o.veiculo_modelo LIKE ? OR o.veiculo_placa LIKE ?)";
    $like = '%' . $busca . '%';
    array_push($params, $like, $like, $like, $like, $like);
}
if ($consultorFiltro > 0) {
    if ($etapaBuscandoFechadas) {
        $where .= " AND (o.fechado_por = ? OR o.responsavel_id = ?)";
        $params[] = $consultorFiltro;
    } else {
        $where .= " AND o.responsavel_id = ?";
    }
    $params[] = $consultorFiltro;
}
$where .= $gestaoSql;
array_push($params, ...$gestaoParams);
// 25/10/2026, Jean: "filtro por período nas compras já fechadas — hoje,
// ontem, últimos 7/15/30 dias e definir o período". Data de referência =
// data da compra (data_compra, gravada no fechamento); sem ela, a última
// atualização da oportunidade.
$periodoFechadas = '';
$fechDe = '';
$fechAte = '';
// 25/10/2026, "tem duplicidade em alguns veículos" — cadastro repetido já
// mesclado (mesclarVeiculosDuplicadosPorPlaca()) não aparece nem soma mais.
$placasRepetidasFech = [];
// 27/10/2026, "antes tinha 24, precisamos voltar os outros para conferir" —
// ?ver_mesclados=1 mostra SÓ os cadastros escondidos como duplicado, pra
// conferir se a mesclagem acertou (super admin/supervisor).
$verMescladosFech = $etapaBuscandoFechadas && perfilVeTudo() && ($_GET['ver_mesclados'] ?? '') === '1';
if ($etapaBuscandoFechadas) {
    $where .= $verMescladosFech
        ? " AND COALESCE(o.oculto_estoque_motivo, '') LIKE 'Cadastro duplicado%'"
        : " AND COALESCE(o.oculto_estoque_motivo, '') NOT LIKE 'Cadastro duplicado%'";
    if ($perfil === 'super_admin' && ($_POST['acao'] ?? '') === 'mesclar_duplicados_fechadas' && validateCSRF($_POST['csrf_token'] ?? '')) {
        $mFech = mesclarVeiculosDuplicadosPorPlaca(true);
        $okFech = count(array_filter($mFech, fn($m) => !$m['conflito']));
        header('Location: /admin/index.php?' . http_build_query(array_merge($_GET, ['mesclados' => $okFech])));
        exit;
    }
    if ($perfil === 'super_admin' && ($_POST['acao'] ?? '') === 'juntar_documentos_mesclados' && validateCSRF($_POST['csrf_token'] ?? '')) {
        $nJunt = juntarDocumentosDeMesclagensExistentes();
        header('Location: /admin/index.php?' . http_build_query(array_merge($_GET, ['juntados' => $nJunt])));
        exit;
    }
    if ($perfil === 'super_admin' && ($_POST['acao'] ?? '') === 'desfazer_mesclagem_fechadas' && validateCSRF($_POST['csrf_token'] ?? '')) {
        $nDesf = desfazerMesclagemVeiculos();
        header('Location: /admin/index.php?' . http_build_query(array_merge(array_diff_key($_GET, ['mesclados' => 1]), ['desmesclados' => $nDesf])));
        exit;
    }
    $totalMescladosFech = (int)$db->query("SELECT COUNT(*) FROM oportunidades WHERE COALESCE(oculto_estoque_motivo, '') LIKE 'Cadastro duplicado%'")->fetchColumn();
    // Sem placa o sistema não consegue achar duplicado — lista à parte pra completar.
    $semPlacaFech = (int)$db->query("SELECT COUNT(*) FROM oportunidades WHERE etapa = 'fechado'
        AND COALESCE(oculto_estoque_motivo, '') NOT LIKE 'Cadastro duplicado%'
        AND LENGTH(REPLACE(REPLACE(COALESCE(veiculo_placa,''), '-', ''), ' ', '')) < 6")->fetchColumn();
    // 27/10/2026, "tem carro duplicado, não consigo localizar" — clicar numa
    // placa repetida do aviso mostra só os cadastros dela (ignora hífen/espaço).
    $placaDupFech = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($_GET['placa_dup'] ?? '')));
    if ($placaDupFech !== '') {
        $where .= " AND UPPER(REPLACE(REPLACE(COALESCE(o.veiculo_placa,''), '-', ''), ' ', '')) = ?";
        $params[] = $placaDupFech;
    }
    if (($_GET['sem_placa'] ?? '') === '1') {
        $where .= " AND LENGTH(REPLACE(REPLACE(COALESCE(o.veiculo_placa,''), '-', ''), ' ', '')) < 6";
    }
    foreach ($db->query("SELECT UPPER(REPLACE(REPLACE(veiculo_placa, '-', ''), ' ', '')) AS p, COUNT(*) AS n FROM oportunidades
                         WHERE etapa = 'fechado' AND COALESCE(oculto_estoque_motivo, '') NOT LIKE 'Cadastro duplicado%'
                           AND LENGTH(REPLACE(REPLACE(COALESCE(veiculo_placa,''), '-', ''), ' ', '')) >= 6
                         GROUP BY p HAVING COUNT(*) > 1")->fetchAll() as $rp) {
        $placasRepetidasFech[$rp['p']] = (int)$rp['n'];
    }
    $periodoFechadas = in_array($_GET['periodo'] ?? '', ['hoje', 'ontem', '7', '15', '30', 'personalizado'], true) ? $_GET['periodo'] : '';
    $hojeF = date('Y-m-d');
    switch ($periodoFechadas) {
        case 'hoje':  $fechDe = $fechAte = $hojeF; break;
        case 'ontem': $fechDe = $fechAte = date('Y-m-d', strtotime('-1 day')); break;
        case '7': case '15': case '30':
            $fechDe = date('Y-m-d', strtotime('-' . ((int)$periodoFechadas - 1) . ' days'));
            $fechAte = $hojeF;
            break;
        case 'personalizado':
            $okDe = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['de'] ?? ''));
            $okAte = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['ate'] ?? ''));
            $fechDe = $okDe ? $_GET['de'] : '0000-01-01';
            $fechAte = $okAte ? $_GET['ate'] : '9999-12-31';
            if (!$okDe && !$okAte) $periodoFechadas = '';
            break;
    }
    if ($periodoFechadas !== '') {
        $where .= " AND COALESCE(o.data_compra, date(o.updated_at)) BETWEEN ? AND ?";
        array_push($params, $fechDe, $fechAte);
    }
}
// 28/09/2026, "queria que ficasse separado uma aba de carro e outra de
// moto" — captura o WHERE/params ANTES de aplicar o filtro de tipo, pra
// contar quantas oportunidades de CADA tipo existem dentro do mesmo
// escopo (etapa/dono/busca) já selecionado — usado pra montar a 2ª nav de
// abas (tipo de veículo) mais abaixo, com contador por aba tipo
// "🏍️ Moto (12)". $where/$params seguem sendo usados normalmente daqui
// pra baixo com o filtro de tipo aplicado, pra listagem/paginação de
// verdade.
$whereBase = $where;
$paramsBase = $params;
if ($tipoVeiculoFiltro === 'sem_tipo') {
    $where .= " AND o.tipo_veiculo IS NULL";
} elseif ($tipoVeiculoFiltro !== '') {
    $where .= " AND o.tipo_veiculo = ?";
    $params[] = $tipoVeiculoFiltro;
}

$stmtTotalFiltrado = $db->prepare("SELECT COUNT(*) FROM oportunidades o JOIN clientes c ON c.id = o.cliente_id {$where}");
$stmtTotalFiltrado->execute($params);
$totalFiltrado = (int)$stmtTotalFiltrado->fetchColumn();

// Contagem por tipo de veículo (nav de abas Carro/Moto/Caminhão/Outro/Sem
// tipo, mais abaixo) — usa $whereBase (etapa/dono/busca do escopo atual,
// SEM o filtro de tipo) pra sempre mostrar o total de CADA tipo dentro do
// que já está selecionado, não só do tipo escolhido no momento.
// COALESCE(...,'_sem_tipo') evita chave NULL no array_column (PHP não usa
// NULL como chave de array).
$stmtTipoContagem = $db->prepare("
    SELECT COALESCE(o.tipo_veiculo, '_sem_tipo') AS tipo, COUNT(*) AS total
    FROM oportunidades o JOIN clientes c ON c.id = o.cliente_id
    {$whereBase} GROUP BY tipo
");
$stmtTipoContagem->execute($paramsBase);
$contagemPorTipo = array_column($stmtTipoContagem->fetchAll(), 'total', 'tipo');

// 18/09/2026, pedido direto: "classifica os ledas quentes bem destacados
// prioriza em com os primeiros" — lead quente (dor financeira real, urgência
// de vender, ver critério em includes/ia_qualificacao.php) sobe pro topo de
// QUALQUER view (Minhas/Todas ou dentro de uma etapa específica), na frente
// de morno/frio/sem classificação — só depois disso entra o critério de
// sempre (próxima ação atrasada/mais próxima primeiro, depois mais recente).
// 21/09/2026, "sempre classificar mais recentes" — achado real (screenshot
// de vários leads quentes SEM próxima ação marcada, aparecendo fora de ordem
// de data): o desempate final usava updated_at (última vez que QUALQUER
// coisa mudou na oportunidade — inclusive um toque automático que não é
// "chegada" nenhuma), não created_at (a coluna "Recebido em" já mostrada na
// própria tabela) — pra quem não tem próxima ação, a ordem não batia com a
// data visível na tela. Trocado pra created_at DESC: mais recente primeiro,
// de verdade, consistente com o que a coluna "Recebido em" mostra.
$sql = "
    SELECT o.*, c.nome AS cliente_nome, c.telefone AS cliente_telefone,
           u.nome AS responsavel_nome,
           EXISTS (SELECT 1 FROM oportunidade_historico hr WHERE hr.oportunidade_id = o.id
                   AND hr.observacao LIKE 'Reaberto da fila de encerrados%') AS foi_reaberto
    FROM oportunidades o
    JOIN clientes c ON c.id = o.cliente_id
    LEFT JOIN usuarios u ON u.id = o.responsavel_id
    {$where}
    ORDER BY " . (filtroGestaoOrdemSql($ordemLista, 'o') ?? "CASE o.temperatura_lead WHEN 'quente' THEN (CASE WHEN " . sqlLeadSumido('c.telefone') . " THEN 1 ELSE 0 END) WHEN 'morno' THEN 2 WHEN 'frio' THEN 3 ELSE 4 END,
             (o.proxima_acao_em IS NULL), o.proxima_acao_em ASC, o.created_at DESC") . "
    LIMIT " . ITENS_POR_PAGINA_PADRAO . " OFFSET " . paginacaoOffset();

$stmt = $db->prepare($sql);
$stmt->execute($params);
$oportunidades = $stmt->fetchAll();
// 10/11/2026 — selo "💤 sem resposta há X dias" (consultor respondeu, cliente sumiu).
$sumidos = leadsSumidosPorTelefone(array_column(array_filter($oportunidades, fn($o) => in_array($o['etapa'], ETAPAS_ATIVAS, true)), 'cliente_telefone'));

// 27/10/2026, "mostrar igual de vendas se as comissões dos carros comprados
// foram lançadas" — comissão automática do consultor (1% da FIPE de
// referência, includes/financeiro.php::finRegistrarComissaoCompraFechada())
// por compra fechada, e o motivo quando não foi lançada (sem FIPE / sem
// colaborador ativo vinculado ao consultor que fechou).
$comissaoFech = [];
$colabAtivoFech = [];
if ($etapaBuscandoFechadas && $oportunidades) {
    if ($perfil === 'super_admin' && ($_POST['acao'] ?? '') === 'gerar_comissao_compra' && validateCSRF($_POST['csrf_token'] ?? '')) {
        $idC = (int)($_POST['oportunidade_id'] ?? 0);
        $stC = $db->prepare("SELECT valor_final, COALESCE(responsavel_id, fechado_por) AS fechado_por, data_compra FROM oportunidades WHERE id = ? AND etapa = 'fechado'");
        $stC->execute([$idC]);
        if ($oc = $stC->fetch()) {
            finRegistrarComissaoCompraFechada($idC, (float)$oc['valor_final'], $oc['fechado_por'] ? (int)$oc['fechado_por'] : null, $oc['data_compra'] ?: null);
        }
        header('Location: /admin/index.php?' . http_build_query($_GET));
        exit;
    }
    $idsF = array_map(fn($x) => (int)$x['id'], $oportunidades);
    $phF = implode(',', array_fill(0, count($idsF), '?'));
    $stmtCF = $db->prepare("SELECT oportunidade_id, SUM(valor) AS valor, MAX(status) AS status FROM fin_lancamentos
                            WHERE oportunidade_id IN ({$phF}) AND origem = 'comissao_compra' AND status != 'cancelado' GROUP BY oportunidade_id");
    $stmtCF->execute($idsF);
    foreach ($stmtCF->fetchAll() as $r) $comissaoFech[(int)$r['oportunidade_id']] = $r;
    foreach ($db->query("SELECT usuario_id FROM fin_colaboradores WHERE status = 'ativo' AND usuario_id IS NOT NULL") as $r) $colabAtivoFech[(int)$r['usuario_id']] = true;
}

// Contadores da nav das etapas ATIVAS — sempre contra ETAPAS_ATIVAS
// (nunca $placeholders/$etapasEscopo, que agora podem estar reduzidos a
// só 'fechado' quando esse filtro está selecionado, ver acima) — a nav
// precisa mostrar as 6 etapas ativas + seus contadores independente de
// qual filtro está ativo no momento.
$placeholdersAtivas = implode(',', array_fill(0, count(ETAPAS_ATIVAS), '?'));
$sqlContagem = "SELECT o.etapa, COUNT(*) AS total FROM oportunidades o
                JOIN clientes c ON c.id = o.cliente_id
                WHERE o.etapa IN ({$placeholdersAtivas})";
$paramsContagem = ETAPAS_ATIVAS;
if ($souDono) {
    $sqlContagem .= " AND o.responsavel_id = ?";
    $paramsContagem[] = $meuId;
}
if ($busca !== '') {
    // Contadores da nav (Todas/etapa) também refletem a busca — senão o
    // clique numa etapa some com o filtro de busca (renderPaginacao já
    // preserva ?q= nos links de página, mas os links da nav de etapa são
    // montados à parte, ver mais abaixo).
    $sqlContagem .= " AND (c.nome LIKE ? OR c.telefone LIKE ? OR o.veiculo_marca LIKE ? OR o.veiculo_modelo LIKE ? OR o.veiculo_placa LIKE ?)";
    array_push($paramsContagem, $like, $like, $like, $like, $like);
}
if ($consultorFiltro > 0) {
    $sqlContagem .= " AND o.responsavel_id = ?";
    $paramsContagem[] = $consultorFiltro;
}
$sqlContagem .= $gestaoSql;
array_push($paramsContagem, ...$gestaoParams);
if ($tipoVeiculoFiltro === 'sem_tipo') {
    $sqlContagem .= " AND o.tipo_veiculo IS NULL";
} elseif ($tipoVeiculoFiltro !== '') {
    $sqlContagem .= " AND o.tipo_veiculo = ?";
    $paramsContagem[] = $tipoVeiculoFiltro;
}
$sqlContagem .= " GROUP BY o.etapa";
$stmtContagem = $db->prepare($sqlContagem);
$stmtContagem->execute($paramsContagem);
$contagemPorEtapa = array_column($stmtContagem->fetchAll(), 'total', 'etapa');
$totalAtivas = array_sum($contagemPorEtapa);

// Contador do badge "✅ Fechadas" — mesmo filtro por dono (fechado_por)/
// busca do bloco "Fechadas" acima, independente do filtro atual.
$sqlFechadas = "SELECT COUNT(*) FROM oportunidades o
                JOIN clientes c ON c.id = o.cliente_id
                WHERE o.etapa = 'fechado' AND COALESCE(o.sem_compra, 0) = 0 AND COALESCE(o.oculto_estoque_motivo, '') NOT LIKE 'Cadastro duplicado%'";
$paramsFechadas = [];
if ($souDono) {
    $sqlFechadas .= " AND (o.fechado_por = ? OR o.responsavel_id = ?)";
    array_push($paramsFechadas, $meuId, $meuId);
}
if ($busca !== '') {
    $sqlFechadas .= " AND (c.nome LIKE ? OR c.telefone LIKE ? OR o.veiculo_marca LIKE ? OR o.veiculo_modelo LIKE ? OR o.veiculo_placa LIKE ?)";
    array_push($paramsFechadas, $like, $like, $like, $like, $like);
}
if ($consultorFiltro > 0) {
    $sqlFechadas .= " AND (o.fechado_por = ? OR o.responsavel_id = ?)";
    array_push($paramsFechadas, $consultorFiltro, $consultorFiltro);
}
$sqlFechadas .= $gestaoSql;
array_push($paramsFechadas, ...$gestaoParams);
if ($tipoVeiculoFiltro === 'sem_tipo') {
    $sqlFechadas .= " AND o.tipo_veiculo IS NULL";
} elseif ($tipoVeiculoFiltro !== '') {
    $sqlFechadas .= " AND o.tipo_veiculo = ?";
    $paramsFechadas[] = $tipoVeiculoFiltro;
}
$stmtFechadas = $db->prepare($sqlFechadas);
$stmtFechadas->execute($paramsFechadas);
$totalFechadas = (int)$stmtFechadas->fetchColumn();

// Contador do badge "❌ Encerradas" — mesmo padrão do de Fechadas acima,
// mas filtrado por responsavel_id (não fechado_por, que só existe pro
// fechamento de verdade).
$sqlEncerradas = "SELECT COUNT(*) FROM oportunidades o
                JOIN clientes c ON c.id = o.cliente_id
                WHERE o.etapa IN ('perdido', 'sem_perfil')";
$paramsEncerradas = [];
if ($souDono) {
    $sqlEncerradas .= " AND o.responsavel_id = ?";
    $paramsEncerradas[] = $meuId;
}
if ($busca !== '') {
    $sqlEncerradas .= " AND (c.nome LIKE ? OR c.telefone LIKE ? OR o.veiculo_marca LIKE ? OR o.veiculo_modelo LIKE ? OR o.veiculo_placa LIKE ?)";
    array_push($paramsEncerradas, $like, $like, $like, $like, $like);
}
if ($consultorFiltro > 0) {
    $sqlEncerradas .= " AND o.responsavel_id = ?";
    $paramsEncerradas[] = $consultorFiltro;
}
$sqlEncerradas .= $gestaoSql;
array_push($paramsEncerradas, ...$gestaoParams);
if ($tipoVeiculoFiltro === 'sem_tipo') {
    $sqlEncerradas .= " AND o.tipo_veiculo IS NULL";
} elseif ($tipoVeiculoFiltro !== '') {
    $sqlEncerradas .= " AND o.tipo_veiculo = ?";
    $paramsEncerradas[] = $tipoVeiculoFiltro;
}
$stmtEncerradas = $db->prepare($sqlEncerradas);
$stmtEncerradas->execute($paramsEncerradas);
$totalEncerradas = (int)$stmtEncerradas->fetchColumn();
$stmtEncAuto = $db->prepare($sqlEncerradas . " AND o.motivo_perda LIKE '%encerrado automaticamente%'");
$stmtEncAuto->execute($paramsEncerradas);
$totalEncerradasAuto = (int)$stmtEncAuto->fetchColumn();

$stats = match ($perfil) {
    'consultor' => dashboardConsultor($meuId),
    // supervisor vê a mesma visão geral do super_admin (regra do
    // perfilVeTudo() em includes/security.php), só não age.
    'super_admin', 'supervisor' => dashboardSuperAdmin(),
    default => [],
};

$agora = date('Y-m-d H:i:s');

function moeda(float $v): string { return 'R$ ' . number_format($v, 2, ',', '.'); }
?>
<!doctype html>
<html lang="pt-br">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Fastcar CRM</title>
<link rel="stylesheet" href="/admin/assets/style.css?v=<?= @filemtime(__DIR__ . '/assets/style.css') ?: 1 ?>">
<link rel="stylesheet" href="/admin/assets/mobile.css?v=<?= @filemtime(__DIR__ . '/assets/mobile.css') ?: 1 ?>">
<script src="/admin/assets/mobile.js?v=<?= @filemtime(__DIR__ . '/assets/mobile.js') ?: 1 ?>" defer></script>
<?php include __DIR__ . '/_pwa_head.php'; ?>
</head>
<body>
<?php include __DIR__ . '/_impersonando_banner.php'; ?>
<?php include __DIR__ . '/_topbar.php'; ?>

<?php
    $qsBusca = $busca !== '' ? '&q=' . urlencode($busca) : '';
    $qsBusca .= $tipoVeiculoFiltro !== '' ? '&tipo_veiculo=' . urlencode($tipoVeiculoFiltro) : '';
    $qsBusca .= $consultorFiltro > 0 ? '&consultor=' . $consultorFiltro : '';
    $qsBusca .= $qsGestao;
    // Mesma combinação (busca + tipo de veículo), sem o "?etapa=" na frente
    // — usada nos links "Todas/Minhas" e "Limpar filtro" abaixo, que nunca
    // têm etapa nenhuma selecionada.
    $qsBuscaSemEtapa = ltrim($qsBusca, '&');
?>
<nav class="etapas-nav">
    <a href="/admin/index.php<?= $qsBuscaSemEtapa !== '' ? '?' . $qsBuscaSemEtapa : '' ?>" class="<?= $etapaFiltro === '' && $filtroEspecial === '' ? 'ativo' : '' ?>"><?= $souDono ? 'Minhas' : 'Todas' ?> (<?= (int)$totalAtivas ?>)</a>
    <?php foreach (ETAPAS_ATIVAS as $et): ?>
        <a href="/admin/index.php?etapa=<?= urlencode($et) . $qsBusca ?>" class="<?= $etapaFiltro === $et && $filtroEspecial === '' ? 'ativo' : '' ?>">
            <?= e(etapaLabel($et)) ?> (<?= (int)($contagemPorEtapa[$et] ?? 0) ?>)
        </a>
    <?php endforeach; ?>
    <a href="/admin/index.php?etapa=fechado<?= $qsBusca ?>" class="<?= $etapaFiltro === 'fechado' && $filtroEspecial === '' ? 'ativo' : '' ?>">
        ✅ Fechadas (<?= $totalFechadas ?>)
    </a>
    <a href="/admin/index.php?etapa=encerradas<?= $qsBusca ?>" class="<?= $etapaFiltro === 'encerradas' && $filtroEspecial === '' ? 'ativo' : '' ?>">
        ❌ Encerradas (<?= $totalEncerradas ?>)
    </a>
    <a href="/admin/index.php?filtro=encerrados_auto<?= $qsBusca ?>" class="<?= $filtroEspecial === 'encerrados_auto' ? 'ativo' : '' ?>" title="Encerrados sozinhos pelo sistema por silêncio do cliente — bons pra follow-up">
        🤖 Encerrados sem resposta (<?= $totalEncerradasAuto ?>)
    </a>
</nav>

<?php
    // 28/09/2026, "queria que ficasse separado uma aba de carro e outra de
    // moto" — 2ª nav de abas, mesmo padrão visual/scroll horizontal da nav
    // de etapa acima, só que pro tipo de veículo. Trocar de aba de tipo
    // NUNCA reseta a etapa/busca já selecionada, e vice-versa — as duas
    // dimensões combinam livremente (ex: "Fechadas" + "Moto" mostra só
    // moto já fechada). $qsSemTipo carrega etapa/filtro/busca, sem o
    // próprio tipo_veiculo (cada link da nav já define o seu).
    $qsSemTipoPartes = [];
    if ($filtroEspecial !== '') $qsSemTipoPartes[] = 'filtro=' . urlencode($filtroEspecial);
    elseif ($etapaFiltro !== '') $qsSemTipoPartes[] = 'etapa=' . urlencode($etapaFiltro);
    if ($busca !== '') $qsSemTipoPartes[] = 'q=' . urlencode($busca);
    if ($consultorFiltro > 0) $qsSemTipoPartes[] = 'consultor=' . $consultorFiltro;
    array_push($qsSemTipoPartes, ...$gestaoQsPartes);
    $qsSemTipo = implode('&', $qsSemTipoPartes);
    $tiposVeiculoRotulos = ['carro' => '🚗 Carro', 'moto' => '🏍️ Moto', 'caminhao' => '🚚 Caminhão', 'outro' => '🚙 Outro'];
?>
<nav class="etapas-nav">
    <a href="/admin/index.php<?= $qsSemTipo !== '' ? '?' . $qsSemTipo : '' ?>" class="<?= $tipoVeiculoFiltro === '' ? 'ativo' : '' ?>">
        Todos os tipos (<?= (int)array_sum($contagemPorTipo) ?>)
    </a>
    <?php foreach ($tiposVeiculoRotulos as $tv => $rotulo): ?>
        <a href="/admin/index.php?tipo_veiculo=<?= $tv ?><?= $qsSemTipo !== '' ? '&' . $qsSemTipo : '' ?>" class="<?= $tipoVeiculoFiltro === $tv ? 'ativo' : '' ?>">
            <?= $rotulo ?> (<?= (int)($contagemPorTipo[$tv] ?? 0) ?>)
        </a>
    <?php endforeach; ?>
    <a href="/admin/index.php?tipo_veiculo=sem_tipo<?= $qsSemTipo !== '' ? '&' . $qsSemTipo : '' ?>" class="<?= $tipoVeiculoFiltro === 'sem_tipo' ? 'ativo' : '' ?>">
        ❔ Sem tipo (<?= (int)($contagemPorTipo['_sem_tipo'] ?? 0) ?>)
    </a>
</nav>

<main>

<?php if (isset($_GET['bulk_vendas'])): ?>
    <div class="alerta-sucesso">🛒 <?= (int)$_GET['bulk_vendas'] ?> lead(s) movido(s) pra vendas (já foram pro rodízio dos vendedores)<?= isset($_GET['bulk_ignorados']) && (int)$_GET['bulk_ignorados'] > 0 ? ' — ' . (int)$_GET['bulk_ignorados'] . ' ignorado(s) (fora da carteira ou já encerrado)' : '' ?>.</div>
<?php elseif (isset($_GET['bulk_sucesso']) && isset($_GET['bulk_destino'])): ?>
    <div class="alerta-sucesso">✅ <?= (int)$_GET['bulk_sucesso'] ?> oportunidade(s) puxada(s) pra <strong><?= e((string)$_GET['bulk_destino']) ?></strong><?= isset($_GET['bulk_ignorados']) && (int)$_GET['bulk_ignorados'] > 0 ? ' — ' . (int)$_GET['bulk_ignorados'] . ' ignorada(s) (já era desse consultor ou já encerrada)' : '' ?>.</div>
<?php elseif (isset($_GET['bulk_sucesso'])): ?>
    <div class="alerta-sucesso">✅ <?= (int)$_GET['bulk_sucesso'] ?> oportunidade(s) marcada(s) como perdida(s)<?= isset($_GET['bulk_ignorados']) && (int)$_GET['bulk_ignorados'] > 0 ? ' — ' . (int)$_GET['bulk_ignorados'] . ' ignorada(s) (fora da carteira ou já encerrada)' : '' ?>.</div>
<?php elseif (isset($_GET['bulk_erro'])): ?>
    <div class="alerta-erro">⚠️ <?= e((string)$_GET['bulk_erro']) ?></div>
<?php elseif (($_GET['disponivel_bloqueado'] ?? '') === 'falta'): ?>
    <div class="alerta-erro">🤒 Você está com <strong>falta marcada hoje</strong> no Cartão de ponto — não dá pra entrar na fila. Se chegou, peça pra supervisão desfazer a falta.</div>
<?php elseif (isset($_GET['disponivel_bloqueado'])): ?>
    <div class="alerta-erro">⚠️ Fora do horário de expediente (<?= e(filaDiasAbertosTexto()) ?>, <?= e(filaHorarioAbertura()) ?>–<?= e(filaHorarioFechamento()) ?>) — não dá pra ficar disponível agora. A IA continua respondendo o cliente normalmente, só não entra na fila de novo lead fora desse horário.</div>
<?php endif; ?>

<?php include __DIR__ . '/_ponto_card.php'; ?>

<?php
// Rótulo de cada ?filtro= especial, pro banner "filtro ativo" abaixo —
// mesmo texto usado no rótulo do card que originou o clique.
$filtroEspecialLabel = [
    'hoje' => 'Leads novos hoje', 'ontem' => 'Leads novos ontem',
    'semana' => 'Recebidos nos últimos 7 dias',
    'atrasadas' => 'Atrasadas', 'negociacao' => 'Em negociação/presencial',
    'fechado_mes' => 'Fechadas este mês',
    'reabertos' => 'Leads reabertos da fila de encerrados — chame pelo WhatsApp Box (follow-up manual)',
    'encerrados_auto' => 'Encerrados automaticamente por falta de resposta — reabra (↩️) quem vale um follow-up',
][$filtroEspecial] ?? '';
if ($filtroEspecialLabel === '' && preg_match('/^dia([2-7])$/', $filtroEspecial, $mDiaL)) {
    $filtroEspecialLabel = ((int)$mDiaL[1] === 2 ? 'Leads de antes de ontem' : 'Leads de ' . (int)$mDiaL[1] . ' dias atrás')
        . ' (' . date('d/m', strtotime('-' . (int)$mDiaL[1] . ' days')) . ')';
}
// Faixa "Leads por dia" (hoje até 7 dias atrás) — contagem com o mesmo
// critério do filtro e o mesmo escopo da lista (consultor = carteira dele;
// quem vê tudo respeita o filtro por consultor).
$leadsPorDia = array_fill(0, 8, 0);
if ($souDono || perfilVeTudo()) {
    $phDia = implode(',', array_fill(0, count(ETAPAS_ATIVAS), '?'));
    $sqlDia = "SELECT CAST(julianday(date('now','localtime')) - julianday(date(o.created_at)) AS INTEGER) AS d, COUNT(*) AS n
               FROM oportunidades o
               WHERE o.etapa IN ({$phDia}) AND o.origem = 'whatsapp'
                 AND date(o.created_at) >= date('now','localtime','-7 day')";
    $paramsDia = ETAPAS_ATIVAS;
    if ($souDono) { $sqlDia .= ' AND o.responsavel_id = ?'; $paramsDia[] = $meuId; }
    elseif ($consultorFiltro > 0) { $sqlDia .= ' AND o.responsavel_id = ?'; $paramsDia[] = $consultorFiltro; }
    $stmtDia = $db->prepare($sqlDia . ' GROUP BY d');
    $stmtDia->execute($paramsDia);
    foreach ($stmtDia->fetchAll() as $rd) {
        $dd = (int)$rd['d'];
        if ($dd >= 0 && $dd <= 7) $leadsPorDia[$dd] = (int)$rd['n'];
    }
}
$qsConsultorDia = (!$souDono && $consultorFiltro > 0) ? '&consultor=' . $consultorFiltro : '';
$renderLeadsPorDia = function () use ($leadsPorDia, $filtroEspecial, $souDono, $qsConsultorDia) {
    $nomes = ['Hoje', 'Ontem', 'Antes de ontem', '3 dias atrás', '4 dias atrás', '5 dias atrás', '6 dias atrás', '7 dias atrás'];
    $total = array_sum($leadsPorDia);
    echo '<div class="leads-dia-titulo">📥 ' . ($souDono ? 'Meus leads por dia' : 'Leads por dia') . ' <span>— ' . $total . ' nos últimos 8 dias</span></div>';
    echo '<div class="leads-dia-grid">';
    foreach ($nomes as $i => $nome) {
        $f = $i === 0 ? 'hoje' : ($i === 1 ? 'ontem' : 'dia' . $i);
        $cls = ($i === 0 ? 'alerta' : 'neutro') . ($filtroEspecial === $f ? ' ativo' : '');
        echo '<a class="stat-card ' . $cls . '" href="/admin/index.php?filtro=' . $f . $qsConsultorDia . '">'
           . '<div class="valor">' . (int)$leadsPorDia[$i] . '</div>'
           . '<div class="rotulo">' . e($nome) . '</div>'
           . '<div class="leads-dia-data">' . date('d/m', strtotime('-' . $i . ' days')) . '</div></a>';
    }
    echo '</div>';
};
if ($filtroEspecialLabel !== ''): ?>
<div class="card" style="display:flex;align-items:center;justify-content:space-between;padding:12px 20px;margin-bottom:14px">
    <span>🔎 Mostrando: <strong><?= e($filtroEspecialLabel) ?></strong></span>
    <a href="/admin/index.php<?= $qsBuscaSemEtapa !== '' ? '?' . $qsBuscaSemEtapa : '' ?>">Limpar filtro</a>
</div>
<?php if ($filtroEspecial === 'encerrados_auto' && $perfil === 'super_admin' && $totalEncerradasAuto > 0): ?>
<div class="card" style="padding:12px 20px;margin-bottom:14px">
    <form method="post" onsubmit="return confirmarAcao(this, 'Reabrir TODOS os <?= (int)$totalEncerradasAuto ?> lead(s) encerrados sem resposta e dividir por igual entre os consultores (nunca pro mesmo de antes)? Nenhuma mensagem é enviada ao cliente.')">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="reabrir_distribuir_encerrados_auto">
        <button type="submit" style="margin-top:0">🔁 Reabrir todos e redistribuir entre os consultores</button>
        <small style="display:block;color:var(--texto-suave)">Voltam pro funil ativo (etapa WhatsApp), divididos por igual entre os consultores ativos, cada lead pra um consultor diferente de quem já cuidou dele. Nenhuma mensagem sai pro cliente.</small>
    </form>
</div>
<?php endif; ?>
<?php endif; ?>
<?php if (!empty($_SESSION['flash_redistrib_encerrados'])): ?>
<div class="alerta-sucesso"><?= e($_SESSION['flash_redistrib_encerrados']) ?></div>
<?php unset($_SESSION['flash_redistrib_encerrados']); endif; ?>

<?php if ($perfil === 'consultor'):
    $stmtReab = $db->prepare("
        SELECT COUNT(*) FROM oportunidades o
        WHERE o.responsavel_id = ?
          AND o.etapa IN (" . implode(',', array_fill(0, count(ETAPAS_ATIVAS), '?')) . ")
          AND EXISTS (SELECT 1 FROM oportunidade_historico h WHERE h.oportunidade_id = o.id AND h.observacao LIKE 'Reaberto da fila de encerrados%')
    ");
    $stmtReab->execute(array_merge([$meuId], ETAPAS_ATIVAS));
    $totalReabertosMeus = (int)$stmtReab->fetchColumn();
?>
    <?php if ($totalReabertosMeus > 0): ?>
    <a class="stat-card roxo" href="/admin/index.php?filtro=reabertos" style="margin-bottom:14px">
        <div class="valor">🔁 <?= $totalReabertosMeus ?></div>
        <div class="rotulo">Leads reabertos pra você — fazer follow-up pelo WhatsApp Box</div>
    </a>
    <?php endif; ?>
    <?php $renderLeadsPorDia(); ?>
    <div class="stat-grid">
        <a class="stat-card" href="/admin/index.php">
            <div class="valor"><?= (int)$stats['ativas'] ?></div>
            <div class="rotulo">Minhas oportunidades ativas</div>
        </a>
        <a class="stat-card <?= $stats['atrasadas'] > 0 ? 'alerta' : '' ?>" href="/admin/index.php?filtro=atrasadas">
            <div class="valor"><?= (int)$stats['atrasadas'] ?></div>
            <div class="rotulo">Atrasadas</div>
        </a>
        <a class="stat-card neutro" href="/admin/index.php?filtro=semana">
            <div class="valor"><?= (int)$stats['recebidas_semana'] ?></div>
            <div class="rotulo">Recebidas nos últimos 7 dias</div>
        </a>
        <div class="stat-card <?= $stats['disponivel'] ? 'sucesso' : 'neutro' ?>">
            <div class="valor"><?= $stats['disponivel'] ? '🟢' : '⚪' ?></div>
            <div class="rotulo"><?= $stats['disponivel'] ? 'Disponível pra fila' : ($stats['plantao'] ? 'Offline (plantão)' : 'Offline') ?></div>
        </div>
        <a class="stat-card" href="/admin/index.php?filtro=negociacao">
            <div class="valor"><?= (int)$stats['em_negociacao'] ?></div>
            <div class="rotulo">Em negociação/presencial</div>
        </a>
        <a class="stat-card neutro" href="/admin/index.php?filtro=negociacao">
            <div class="valor"><?= moeda($stats['valor_em_negociacao']) ?></div>
            <div class="rotulo">Valor em negociação</div>
        </a>
        <a class="stat-card sucesso" href="/admin/index.php?filtro=fechado_mes">
            <div class="valor"><?= (int)$stats['fechadas_mes'] ?></div>
            <div class="rotulo">Fechadas este mês</div>
        </a>
        <a class="stat-card sucesso" href="/admin/index.php?filtro=fechado_mes">
            <div class="valor"><?= moeda($stats['valor_fechado_mes']) ?></div>
            <div class="rotulo">Valor fechado este mês</div>
        </a>
        <div class="stat-card neutro">
            <div class="valor"><?= $stats['taxa_conversao'] === null ? '—' : $stats['taxa_conversao'] . '%' ?></div>
            <div class="rotulo">Taxa de conversão</div>
        </div>
    </div>
<?php elseif (perfilVeTudo()): ?>
    <?php $renderLeadsPorDia(); ?>
    <div class="stat-grid">
        <a class="stat-card" href="/admin/index.php">
            <div class="valor"><?= (int)$stats['ativas'] ?></div>
            <div class="rotulo">Oportunidades ativas</div>
        </a>
        <a class="stat-card <?= $stats['atrasadas'] > 0 ? 'alerta' : '' ?>" href="/admin/index.php?filtro=atrasadas">
            <div class="valor"><?= (int)$stats['atrasadas'] ?></div>
            <div class="rotulo">Atrasadas</div>
        </a>
        <a class="stat-card neutro" href="/admin/index.php?filtro=semana">
            <div class="valor"><?= (int)$stats['novas_semana'] ?></div>
            <div class="rotulo">Leads novos (7 dias)</div>
        </a>
        <a class="stat-card sucesso" href="/admin/index.php?filtro=fechado_mes">
            <div class="valor"><?= (int)$stats['fechadas_mes'] ?></div>
            <div class="rotulo">Fechadas este mês</div>
        </a>
        <a class="stat-card sucesso" href="/admin/index.php?filtro=fechado_mes">
            <div class="valor"><?= moeda($stats['valor_fechado_mes']) ?></div>
            <div class="rotulo">Valor fechado este mês</div>
        </a>
        <div class="stat-card neutro">
            <div class="valor"><?= $stats['taxa_conversao'] === null ? '—' : $stats['taxa_conversao'] . '%' ?></div>
            <div class="rotulo">Taxa de conversão geral</div>
        </div>
    </div>

    <?php if ($perfil === 'super_admin'): ?>
        <?php
        // Filtro de mês do ranking (09/11/2026) — ?ranking_mes=AAAA-MM, padrão o mês atual.
        $rankingMes = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['ranking_mes'] ?? '')) ? $_GET['ranking_mes'] : date('Y-m');
        if ($rankingMes > date('Y-m')) $rankingMes = date('Y-m');
        $rankingIni = $rankingMes . '-01'; $rankingFim = date('Y-m-t', strtotime($rankingIni));
        $mesesPt = ['', 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
        $fechPorConsultor = dashboardFechadasPorConsultorMes($rankingMes);
        $maxFech = max(1, ...array_map(fn($x) => (int)$x['qtd'], $fechPorConsultor ?: [['qtd' => 1]]));
        $qsRanking = $_GET; unset($qsRanking['ranking_mes']);
        ?>
        <div class="card" id="ranking-consultores">
            <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between">
                <h3 style="margin:0">🏆 Fechamentos por consultor — <?= e($mesesPt[(int)substr($rankingMes, 5, 2)] . ' de ' . substr($rankingMes, 0, 4)) ?></h3>
                <form method="get" action="#ranking-consultores" style="display:flex;gap:6px;align-items:center;margin:0">
                    <?php foreach ($qsRanking as $k => $val): if (is_array($val)) continue; ?>
                        <input type="hidden" name="<?= e($k) ?>" value="<?= e((string)$val) ?>">
                    <?php endforeach; ?>
                    <label for="ranking-mes" style="margin:0">Mês:</label>
                    <select id="ranking-mes" name="ranking_mes" onchange="this.form.submit()" style="width:auto;margin:0">
                        <?php for ($i = 0; $i < 12; $i++): $mOpt = date('Y-m', strtotime(date('Y-m-01') . " -{$i} months")); ?>
                            <option value="<?= $mOpt ?>" <?= $mOpt === $rankingMes ? 'selected' : '' ?>><?= e(ucfirst($mesesPt[(int)substr($mOpt, 5, 2)]) . '/' . substr($mOpt, 0, 4)) ?></option>
                        <?php endfor; ?>
                    </select>
                    <noscript><button type="submit" class="btn">Filtrar</button></noscript>
                </form>
            </div>
            <?php if (!$fechPorConsultor): ?>
                <p style="color:var(--texto-suave);margin:10px 0 0">Nenhuma compra fechada por consultor nesse mês.</p>
            <?php else: ?>
                <table class="tabela-oportunidades">
                    <thead><tr><th>Consultor</th><th>Fechadas</th><th>Valor fechado</th><th>Comissão ganha (após baixa)</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($fechPorConsultor as $i => $fc): ?>
                        <tr>
                            <td><strong><?= $i === 0 ? '🥇 ' : ($i === 1 ? '🥈 ' : ($i === 2 ? '🥉 ' : '')) ?><?= e($fc['nome']) ?></strong>
                                <div class="fech-barra"><span style="width:<?= round((int)$fc['qtd'] / $maxFech * 100) ?>%"></span></div></td>
                            <td data-label="Fechadas"><strong><?= (int)$fc['qtd'] ?></strong></td>
                            <td data-label="Valor fechado"><?= moeda((float)$fc['total']) ?></td>
                            <td data-label="Comissão ganha">
                                <strong><?= moeda((float)$fc['comissao_total']) ?></strong>
                                <?php if ((float)$fc['comissao_pendente'] > 0): ?>
                                    <br><span class="badge badge-aviso">⏳ <?= moeda((float)$fc['comissao_pendente']) ?> a aprovar</span>
                                    <br><a class="btn" style="margin-top:4px" href="/admin/financeiro-lancamentos.php?origem=comissao_compra&amp;status=pendente&amp;todos_periodos=1<?= $fc['colaborador_id'] ? '&amp;funcionario=' . (int)$fc['colaborador_id'] : '' ?>">✅ Aprovar no financeiro (<?= (int)$fc['comissao_pendente_qtd'] ?>)</a>
                                <?php elseif ((float)$fc['comissao_total'] > 0): ?>
                                    <br><span class="badge badge-ok">✅ tudo baixado</span>
                                <?php endif; ?>
                                <?php if ((int)$fc['sem_comissao'] > 0): ?>
                                    <br><small style="color:var(--texto-suave)"><?= (int)$fc['sem_comissao'] ?> sem comissão lançada (sem FIPE ou sem colaborador) — gere na aba Fechadas</small>
                                <?php endif; ?>
                            </td>
                            <td><a class="btn" href="/admin/index.php?etapa=fechado&amp;periodo=personalizado&amp;de=<?= $rankingIni ?>&amp;ate=<?= $rankingFim ?>&amp;consultor=<?= (int)$fc['id'] ?>">Ver</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="card">
        <h3>Funil (oportunidades ativas)</h3>
        <div class="funil-barra">
            <?php $maxFunil = max(1, max(array_map(fn($x) => (int)($contagemPorEtapa[$x] ?? 0), ETAPAS_ATIVAS))); ?>
            <?php foreach (ETAPAS_ATIVAS as $et): ?>
                <?php $qtd = (int)($contagemPorEtapa[$et] ?? 0); $pct = round($qtd / $maxFunil * 100); /* 05/11/2026 (A5): proporcional ao maior */ ?>
                <div class="funil-linha">
                    <span class="etapa-nome"><?= e(etapaLabel($et)) ?></span>
                    <span class="barra-fundo"><span class="barra-preenchida" style="width:<?= $pct ?>%"></span></span>
                    <span class="qtd"><?= $qtd ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

<?php if ($perfil !== 'supervisor'): ?>
<div style="display:flex;justify-content:flex-end;margin-bottom:10px">
    <button type="button" class="btn-primary" style="width:auto" onclick="document.getElementById('modal-nova-oportunidade').showModal()">➕ Nova oportunidade</button>
</div>
<?php endif; ?>

<div class="card">
    <form method="get">
        <?php if ($filtroEspecial !== ''): ?>
            <input type="hidden" name="filtro" value="<?= e($filtroEspecial) ?>">
        <?php elseif ($etapaFiltro !== ''): ?>
            <input type="hidden" name="etapa" value="<?= e($etapaFiltro) ?>">
        <?php endif; ?>
        <?php // 28/09/2026, "queria que ficasse separado uma aba de carro e outra
              // de moto" — o dropdown virou a nav de abas acima; aqui fica só
              // um hidden pra buscar dentro da aba de tipo já selecionada
              // sem perdê-la (senão submeter a busca resetaria pra "todos
              // os tipos" sozinho). ?>
        <?php if ($tipoVeiculoFiltro !== ''): ?>
            <input type="hidden" name="tipo_veiculo" value="<?= e($tipoVeiculoFiltro) ?>">
        <?php endif; ?>
        <?php if ($consultorFiltro > 0): ?>
            <input type="hidden" name="consultor" value="<?= (int)$consultorFiltro ?>">
        <?php endif; ?>
        <?= filtroGestaoHiddens($gestaoQsPartes) ?>
        <input type="text" name="q" value="<?= e($busca) ?>" placeholder="Buscar por nome, telefone, marca, modelo ou placa...">
        <button type="submit">Buscar</button>
        <?php if ($busca !== ''):
            $voltarQsPartes = [];
            if ($filtroEspecial !== '') $voltarQsPartes[] = 'filtro=' . urlencode($filtroEspecial);
            elseif ($etapaFiltro !== '') $voltarQsPartes[] = 'etapa=' . urlencode($etapaFiltro);
            if ($tipoVeiculoFiltro !== '') $voltarQsPartes[] = 'tipo_veiculo=' . urlencode($tipoVeiculoFiltro);
            if ($consultorFiltro > 0) $voltarQsPartes[] = 'consultor=' . $consultorFiltro;
            array_push($voltarQsPartes, ...$gestaoQsPartes);
            $voltarQs = $voltarQsPartes ? '?' . implode('&', $voltarQsPartes) : '';
        ?><a href="/admin/index.php<?= $voltarQs ?>">Limpar busca</a><?php endif; ?>
    </form>
    <?php if (!$souDono):
        // 29/09/2026, "coloca fitro por super admin - puxar leads dos
        // consultores" — filtro por consultor, só pra quem vê a empresa
        // inteira. Formulário GET próprio (preserva etapa/busca/tipo já
        // selecionados via hidden), sempre visível acima da barra de ação
        // em massa — trocar de consultor nunca reseta os outros filtros.
        //
        // "Dayane era consultora e virou super admin - so que ela quer no
        // fitro os leads que era dela antes" — este dropdown é sobre
        // FILTRAR (oportunidades.responsavel_id), não sobre atribuir; inclui
        // todo consultor atual (mesmo sem nenhum lead ainda) MAIS qualquer
        // usuário que já teve oportunidade sob responsabilidade dele algum
        // dia, seja qual for o perfil ATUAL — nunca escondido só porque foi
        // promovido depois. Consulta própria (não listarUsuarios(), que só
        // devolve o perfil de hoje).
        $consultoresFiltro = $db->query(
            "SELECT DISTINCT u.id, u.nome FROM usuarios u
             WHERE u.perfil = 'consultor'
                OR u.id IN (SELECT DISTINCT responsavel_id FROM oportunidades WHERE responsavel_id IS NOT NULL)
             ORDER BY u.nome"
        )->fetchAll();
    ?>
    <form method="get" style="margin-top:10px;display:flex;gap:8px;align-items:center;flex-wrap:wrap">
        <?php if ($filtroEspecial !== ''): ?><input type="hidden" name="filtro" value="<?= e($filtroEspecial) ?>"><?php elseif ($etapaFiltro !== ''): ?><input type="hidden" name="etapa" value="<?= e($etapaFiltro) ?>"><?php endif; ?>
        <?php if ($busca !== ''): ?><input type="hidden" name="q" value="<?= e($busca) ?>"><?php endif; ?>
        <?php if ($tipoVeiculoFiltro !== ''): ?><input type="hidden" name="tipo_veiculo" value="<?= e($tipoVeiculoFiltro) ?>"><?php endif; ?>
        <?= filtroGestaoHiddens($gestaoQsPartes) ?>
        <label for="filtro-consultor" style="margin:0">Filtrar por consultor:</label>
        <select name="consultor" id="filtro-consultor" onchange="this.form.submit()">
            <option value="0">— Todos —</option>
            <?php foreach ($consultoresFiltro as $c): ?>
                <option value="<?= (int)$c['id'] ?>" <?= $consultorFiltro === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['nome']) ?></option>
            <?php endforeach; ?>
        </select>
        <?php if ($consultorFiltro > 0):
            $qsSemConsultorPartes = [];
            if ($filtroEspecial !== '') $qsSemConsultorPartes[] = 'filtro=' . urlencode($filtroEspecial);
            elseif ($etapaFiltro !== '') $qsSemConsultorPartes[] = 'etapa=' . urlencode($etapaFiltro);
            if ($busca !== '') $qsSemConsultorPartes[] = 'q=' . urlencode($busca);
            if ($tipoVeiculoFiltro !== '') $qsSemConsultorPartes[] = 'tipo_veiculo=' . urlencode($tipoVeiculoFiltro);
            array_push($qsSemConsultorPartes, ...$gestaoQsPartes);
            $qsSemConsultor = $qsSemConsultorPartes ? '?' . implode('&', $qsSemConsultorPartes) : '';
        ?>
            <a href="/admin/index.php<?= $qsSemConsultor ?>">Limpar filtro de consultor</a>
        <?php endif; ?>
    </form>
    <?php endif; ?>
    <?php
        $gestaoHiddensBase = [];
        if ($filtroEspecial !== '') $gestaoHiddensBase['filtro'] = $filtroEspecial;
        elseif ($etapaFiltro !== '') $gestaoHiddensBase['etapa'] = $etapaFiltro;
        if ($busca !== '') $gestaoHiddensBase['q'] = $busca;
        if ($tipoVeiculoFiltro !== '') $gestaoHiddensBase['tipo_veiculo'] = $tipoVeiculoFiltro;
        if ($consultorFiltro > 0) $gestaoHiddensBase['consultor'] = $consultorFiltro;
        echo filtroGestaoForm('/admin/index.php', $gestaoHiddensBase, $tempFiltro, $periodoEntrada, $entradaDe, $entradaAte, $ordemLista, $ufFiltro);
    ?>
    <?php
        // 21/09/2026, "coloca botão para gerar pdf relatório" — PDF lista
        // exatamente o que a tabela abaixo está mostrando (mesmo filtro/
        // etapa/busca/tipo de veículo), não só a página atual (sem
        // LIMIT/OFFSET no PDF).
        $pdfQsPartes = [];
        if ($filtroEspecial !== '') $pdfQsPartes[] = 'filtro=' . urlencode($filtroEspecial);
        elseif ($etapaFiltro !== '') $pdfQsPartes[] = 'etapa=' . urlencode($etapaFiltro);
        if ($busca !== '') $pdfQsPartes[] = 'q=' . urlencode($busca);
        if ($tipoVeiculoFiltro !== '') $pdfQsPartes[] = 'tipo_veiculo=' . urlencode($tipoVeiculoFiltro);
        if ($consultorFiltro > 0) $pdfQsPartes[] = 'consultor=' . $consultorFiltro;
        array_push($pdfQsPartes, ...$gestaoQsPartes);
        $pdfQs = $pdfQsPartes ? '?' . implode('&', $pdfQsPartes) : '';
    ?>
    <a class="btn" style="margin-top:10px;display:inline-block" href="/admin/dashboard_relatorio_pdf.php<?= $pdfQs ?>" target="_blank">📄 Gerar PDF do relatório</a>
    <?php
        // 21/09/2026, "ideal gerar com detalhe trazer resumos das convesas"
        // — 2º link opt-in, nunca o padrão (relatório detalhado com o
        // resumo_ia de cada lead quebra a visão rápida de tabela pra
        // listas grandes — ver includes/dashboard_pdf.php).
        $pdfQsDetalhado = $pdfQs !== '' ? $pdfQs . '&detalhado=1' : '?detalhado=1';
    ?>
    <a class="btn" style="margin-top:10px;margin-left:8px;display:inline-block" href="/admin/dashboard_relatorio_pdf.php<?= $pdfQsDetalhado ?>" target="_blank">📄💬 PDF detalhado (com resumo da IA)</a>
</div>

<?php if ($perfil !== 'supervisor'): ?>
<dialog id="modal-nova-oportunidade" class="modal-lancamento">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.5rem">
        <h2 style="margin:0">➕ Nova oportunidade manual</h2>
        <button type="button" onclick="document.getElementById('modal-nova-oportunidade').close()" style="background:none;border:none;font-size:1.6rem;font-weight:700;cursor:pointer;line-height:1;padding:0 .25rem;color:var(--texto-suave)" aria-label="Fechar">&times;</button>
    </div>
    <p><small>Pra lead que chegou por ligação, indicação ou presencial — sem nenhuma mensagem no WhatsApp pra
       entrar no funil sozinho. Entra direto em "CRM preenchido" (bloco 4), pronto pra atendimento.</small></p>

    <?php if ($avisoDuplicidadeManual): ?>
        <div class="alerta-erro">
            ⚠️ Esse telefone já tem uma oportunidade <strong>ativa</strong> —
            #<?= (int)$avisoDuplicidadeManual['id'] ?> (<?= e($avisoDuplicidadeManual['nome'] ?: '(sem nome)') ?>,
            etapa <?= e($avisoDuplicidadeManual['etapa']) ?><?php if ($avisoDuplicidadeManual['veiculo_marca'] || $avisoDuplicidadeManual['veiculo_modelo']): ?>,
            <?= e(trim($avisoDuplicidadeManual['veiculo_marca'] . ' ' . $avisoDuplicidadeManual['veiculo_modelo'])) ?><?php endif; ?>).
            <a href="/admin/oportunidade.php?id=<?= (int)$avisoDuplicidadeManual['id'] ?>" target="_blank">Abrir essa oportunidade →</a><br>
            Confere se não é o mesmo negócio duplicado antes de continuar. Se for mesmo um 2º veículo diferente
            desse cliente, pode cadastrar normalmente.
        </div>
    <?php elseif ($erroOportunidadeManual): ?>
        <div class="alerta-erro">⚠️ <?= e($erroOportunidadeManual) ?></div>
    <?php endif; ?>

    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="criar_oportunidade_manual">
        <?php if ($avisoDuplicidadeManual): ?><input type="hidden" name="confirmar_duplicidade" value="1"><?php endif; ?>
        <div class="grid-2">
            <div>
                <label>Nome do cliente *</label>
                <input type="text" name="nome" required value="<?= e((string)($formularioOportunidadeManualRepetir['nome'] ?? '')) ?>">
                <label>Telefone *</label>
                <input type="text" name="telefone" required placeholder="Ex: 31999998888" value="<?= e((string)($formularioOportunidadeManualRepetir['telefone'] ?? '')) ?>">
                <label>Valor pretendido pelo veículo (R$)</label>
                <input type="text" name="valor_pretendido" placeholder="0,00" value="<?= e((string)($formularioOportunidadeManualRepetir['valor_pretendido'] ?? '')) ?>">
                <?php if (!$souDono): ?>
                <label>Consultor responsável</label>
                <select name="responsavel_id">
                    <option value="">— Eu mesmo (<?= e($_SESSION['admin_nome'] ?? '') ?>) —</option>
                    <?php foreach ($consultoresParaOportunidadeManual as $u): ?>
                        <option value="<?= (int)$u['id'] ?>" <?= (string)($formularioOportunidadeManualRepetir['responsavel_id'] ?? '') === (string)$u['id'] ? 'selected' : '' ?>><?= e($u['nome']) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php endif; ?>
            </div>
            <div>
                <label>Marca do veículo</label>
                <input type="text" name="veiculo_marca" value="<?= e((string)($formularioOportunidadeManualRepetir['veiculo_marca'] ?? '')) ?>">
                <label>Modelo</label>
                <input type="text" name="veiculo_modelo" value="<?= e((string)($formularioOportunidadeManualRepetir['veiculo_modelo'] ?? '')) ?>">
                <label>Ano</label>
                <input type="text" name="veiculo_ano" style="max-width:120px" value="<?= e((string)($formularioOportunidadeManualRepetir['veiculo_ano'] ?? '')) ?>">
                <label>Placa</label>
                <input type="text" name="veiculo_placa" style="max-width:160px" value="<?= e((string)($formularioOportunidadeManualRepetir['veiculo_placa'] ?? '')) ?>">
                <label>Observação</label>
                <textarea name="observacao" rows="2"><?= e((string)($formularioOportunidadeManualRepetir['observacao'] ?? '')) ?></textarea>
            </div>
        </div>
        <button type="submit" class="btn-primary"><?= $avisoDuplicidadeManual ? '⚠️ Cadastrar mesmo assim' : 'Criar oportunidade →' ?></button>
    </form>
</dialog>
<?php if ($avisoDuplicidadeManual || $erroOportunidadeManual): ?>
<script>document.getElementById('modal-nova-oportunidade').showModal();</script>
<?php endif; ?>
<?php endif; ?>

<?php
// 29/09/2026, "permitir que selecione em massa os leads pra marcar... tudo
// de uma vez" — seleção em massa via checkbox por linha; motivo/botão ficam
// numa barra própria fora da <table> (nunca aninhando <form> dentro da
// <table>, que já tem os <form> de classificar tipo de veículo por linha —
// os controles do form-bulk-marcar se associam por atributo form="", sem
// precisar estar dentro dele no HTML). Nunca aparece pro supervisor (só
// acompanha, mesma trava do resto da tela).
$podeSelecionarEmMassa = $perfil !== 'supervisor';
if ($podeSelecionarEmMassa):
?>
<form id="form-bulk-marcar" method="post">
    <?= csrfField() ?>
</form>
<div id="barra-bulk-marcar" class="card" style="display:none;margin-bottom:14px;background:var(--laranja-bg,#fff4ec);border:1px solid var(--laranja,#ea580c);flex-wrap:wrap;align-items:center;gap:10px;padding:12px 16px">
    <strong><span id="bulk-contagem">0</span> selecionada(s)</strong>
    <input type="text" name="motivo" form="form-bulk-marcar" id="bulk-motivo"
           placeholder="Motivo (obrigatório pra marcar perdido) — ex: desistiu, achou proposta baixa..."
           style="flex:1;min-width:220px;margin:0">
    <button type="submit" form="form-bulk-marcar" name="acao" value="marcar_perdida_massa" class="perigo" style="margin:0"
            onclick="return document.getElementById('bulk-motivo').value.trim() !== '' ? confirm('Marcar as oportunidades selecionadas como perdidas? Motivo fica gravado no histórico de cada uma, e dá pra reabrir depois se o negócio voltar.') : (alert('Motivo é obrigatório pra marcar como perdido.'), false)">🚫 Marcar como perdido</button>
    <button type="submit" form="form-bulk-marcar" name="acao" value="mover_vendas_massa" style="margin:0"
            onclick="return window.confirm('Mover os selecionados pra VENDAS? Use pra quem quer COMPRAR um veículo. Saem do funil de compra e vão pro rodízio dos vendedores.')">🛒 Mover pra vendas (quer comprar)</button>
    <?php if (!$souDono):
        // 29/09/2026, "coloca fitro por super admin - puxar leads dos
        // consultores" — "puxar" (reatribuir em massa) só faz sentido pra
        // quem vê a empresa inteira; consultor já só marcaria a própria
        // carteira como perdida, nunca reatribuiria pra si mesmo em massa.
        // Destino tem que ser um responsável VÁLIDO de verdade (mesma
        // whitelist de reatribuirEmMassa(), includes/oportunidades.php:
        // perfil IN ('consultor','super_admin') AND bloqueado=0) — lista
        // DIFERENTE de $consultoresFiltro acima (aquela é sobre quem JÁ
        // teve lead no passado, essa é sobre quem PODE receber um agora).
        $consultoresDestino = $db->query(
            "SELECT id, nome FROM usuarios WHERE perfil IN ('consultor', 'super_admin') AND bloqueado = 0 ORDER BY nome"
        )->fetchAll();
    ?>
    <select name="novo_responsavel_id" form="form-bulk-marcar" id="bulk-novo-responsavel" style="margin:0">
        <option value="">— pra qual consultor? —</option>
        <?php foreach ($consultoresDestino as $c): ?>
            <option value="<?= (int)$c['id'] ?>"><?= e($c['nome']) ?></option>
        <?php endforeach; ?>
    </select>
    <button type="submit" form="form-bulk-marcar" name="acao" value="reatribuir_massa" style="margin:0"
            onclick="return document.getElementById('bulk-novo-responsavel').value !== '' ? confirm('Puxar as oportunidades selecionadas pra esse consultor? Fica registrado no histórico de cada uma.') : (alert('Escolha um consultor de destino.'), false)">🔀 Puxar leads selecionados</button>
    <?php endif; ?>
    <button type="button" class="btn-texto" onclick="bulkLimparSelecao()">Limpar seleção</button>
</div>
<?php endif; ?>

<?php if ($etapaBuscandoFechadas): ?>
<?php
    $stmtResF = $db->prepare("SELECT COUNT(*) AS qtd, COALESCE(SUM(o.valor_final), 0) AS total FROM oportunidades o JOIN clientes c ON c.id = o.cliente_id {$where}");
    $stmtResF->execute($params);
    $resF = $stmtResF->fetch();
    $qsBaseF = array_diff_key($_GET, ['periodo' => 1, 'de' => 1, 'ate' => 1, 'pagina' => 1]);
    $linkPeriodo = fn(string $pp) => '/admin/index.php?' . http_build_query(array_merge($qsBaseF, $pp !== '' ? ['periodo' => $pp] : []));
    $rotulosPeriodo = ['' => 'Tudo', 'hoje' => 'Hoje', 'ontem' => 'Ontem', '7' => 'Últimos 7 dias', '15' => 'Últimos 15 dias', '30' => 'Últimos 30 dias'];
?>
<div class="card" style="margin-bottom:12px">
    <strong>📅 Período da compra</strong>
    <nav class="etapas-nav" style="margin:8px 0">
        <?php foreach ($rotulosPeriodo as $pp => $rot): ?>
            <a href="<?= e($linkPeriodo($pp)) ?>" class="<?= $periodoFechadas === $pp ? 'ativo' : '' ?>"><?= e($rot) ?></a>
        <?php endforeach; ?>
    </nav>
    <form method="get" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end">
        <?php foreach ($qsBaseF as $k => $val): if (is_array($val)) continue; ?>
            <input type="hidden" name="<?= e($k) ?>" value="<?= e((string)$val) ?>">
        <?php endforeach; ?>
        <input type="hidden" name="periodo" value="personalizado">
        <div><label>De</label><input type="date" name="de" value="<?= e($periodoFechadas === 'personalizado' && $fechDe !== '0000-01-01' ? $fechDe : '') ?>"></div>
        <div><label>Até</label><input type="date" name="ate" value="<?= e($periodoFechadas === 'personalizado' && $fechAte !== '9999-12-31' ? $fechAte : '') ?>"></div>
        <button type="submit" style="width:auto;margin:0">Definir período</button>
    </form>
    <p style="margin:10px 0 0">
        <?php if ($periodoFechadas !== ''): ?>
            <small>Mostrando compras fechadas de <strong><?= $fechDe === '0000-01-01' ? 'o início' : date('d/m/Y', strtotime($fechDe)) ?></strong> até <strong><?= $fechAte === '9999-12-31' ? 'hoje' : date('d/m/Y', strtotime($fechAte)) ?></strong> — </small>
        <?php endif; ?>
        <strong><?= (int)$resF['qtd'] ?> compra(s)</strong> · total pago <strong>R$ <?= number_format((float)$resF['total'], 2, ',', '.') ?></strong>
    </p>
    <?php if (!empty($semPlacaFech)): ?>
        <div class="alerta-erro" style="margin-top:8px">
            ⚠️ <?= $semPlacaFech ?> compra(s) fechada(s) <strong>sem placa</strong> — sem placa o sistema não consegue saber se é carro repetido.
            <?php if (($_GET['sem_placa'] ?? '') === '1'): ?>
                <a href="<?= e('/admin/index.php?' . http_build_query(array_diff_key($_GET, ['sem_placa' => 1]))) ?>">Mostrar todas</a>
            <?php else: ?>
                <a href="<?= e('/admin/index.php?' . http_build_query(array_merge($_GET, ['sem_placa' => '1']))) ?>">Ver só essas e completar a placa →</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if (isset($_GET['mesclados'])): ?>
        <div class="alerta-sucesso" style="margin-top:8px">✅ <?= (int)$_GET['mesclados'] ?> placa(s) duplicada(s) mesclada(s) — cada carro aparece 1 vez só agora.</div>
    <?php endif; ?>
    <?php if (isset($_GET['desmesclados'])): ?>
        <div class="alerta-sucesso" style="margin-top:8px">↩️ Mesclagem desfeita — <?= (int)$_GET['desmesclados'] ?> cadastro(s) voltaram pra lista.</div>
    <?php endif; ?>
    <?php if (perfilVeTudo() && !empty($totalMescladosFech)): ?>
        <p style="margin:8px 0 0">
        <?php if ($verMescladosFech): ?>
            🔍 Mostrando só os <strong><?= (int)$totalMescladosFech ?> cadastro(s) escondido(s) como duplicado</strong> (não somam no total).
            <a href="<?= e('/admin/index.php?' . http_build_query(array_diff_key($_GET, ['ver_mesclados' => 1, 'juntados' => 1]))) ?>">Voltar pra lista normal</a>
            <br><small>Em cada linha aparece o que <strong>iria</strong> pro cadastro principal (documentos que o principal ainda não tem + contratos). Nada é movido até clicar no botão abaixo.</small>
            <?php if (isset($_GET['juntados'])): ?>
                <br><span class="badge badge-ok">✅ Documentos/contratos juntados no principal (<?= (int)$_GET['juntados'] ?> cadastro(s) conferido(s))</span>
            <?php elseif ($perfil === 'super_admin'): ?>
            </p>
            <form method="post" style="margin:8px 0 0" onsubmit="return confirmarAcao(this, 'Levar pro cadastro principal os documentos e contratos listados em cada linha? Documento que o principal já tem nunca é substituído. Dá pra desfazer pelo botão Desfazer mesclagem.');">
                <?= csrfField() ?>
                <input type="hidden" name="acao" value="juntar_documentos_mesclados">
                <button type="submit" class="btn-secundario" style="width:auto;margin:0">📎 Juntar documentos e contratos no cadastro principal</button>
            </form>
            <p style="margin:0">
            <?php endif; ?>
        <?php else: ?>
            <a href="<?= e('/admin/index.php?' . http_build_query(array_merge($_GET, ['ver_mesclados' => '1']))) ?>">👁️ Ver os <?= (int)$totalMescladosFech ?> cadastro(s) escondido(s) como duplicado →</a>
        <?php endif; ?>
        </p>
    <?php endif; ?>
    <?php if ($perfil === 'super_admin' && !empty($totalMescladosFech)): ?>
        <form method="post" style="margin:8px 0 0" onsubmit="return confirmarAcao(this, 'Desfazer a mesclagem? Os <?= (int)$totalMescladosFech ?> cadastro(s) escondidos como duplicado voltam pra lista e pro total, do jeito que estavam antes.');">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="desfazer_mesclagem_fechadas">
            <button type="submit" class="btn-secundario" style="width:auto;margin:0">↩️ Desfazer mesclagem (<?= (int)$totalMescladosFech ?> escondido(s))</button>
        </form>
    <?php endif; ?>
    <?php if (!empty($placaDupFech)): ?>
        <div class="alerta-info" style="margin-top:8px">🔎 Mostrando só os cadastros da placa <strong><?= e($placaDupFech) ?></strong>.
            <a href="<?= e('/admin/index.php?' . http_build_query(array_diff_key($_GET, ['placa_dup' => 1]))) ?>">Mostrar todas</a></div>
    <?php endif; ?>
    <?php if ($placasRepetidasFech): ?>
        <div class="alerta-erro" style="margin-top:8px">
            ⚠️ <?= count($placasRepetidasFech) ?> placa(s) cadastrada(s) mais de uma vez — aparecem repetidas aqui e somam 2x no total. Clique pra ver só os cadastros dela:
            <?php foreach ($placasRepetidasFech as $pRep => $nRep): ?>
                <a class="chip-acao" style="display:inline-block;margin:4px 4px 0 0" href="<?= e('/admin/index.php?' . http_build_query(array_merge(array_diff_key($_GET, ['pagina' => 1]), ['placa_dup' => $pRep]))) ?>"><?= e($pRep) ?> (<?= (int)$nRep ?>x)</a>
            <?php endforeach; ?>
            <?php if ($perfil === 'super_admin'): ?>
            <form method="post" style="margin:8px 0 0" onsubmit="return confirmarAcao(this, 'Mesclar os cadastros repetidos? Fica 1 cadastro por placa (o principal); vistorias e fotos vão pra ele e os repetidos saem da lista e do estoque. Nada é apagado.');">
                <?= csrfField() ?>
                <input type="hidden" name="acao" value="mesclar_duplicados_fechadas">
                <button type="submit" style="width:auto;margin:0">🔀 Mesclar duplicados agora</button>
            </form>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>
<?php endif; ?>
<table class="tabela-oportunidades">
    <thead>
        <tr>
            <?php if ($podeSelecionarEmMassa): ?>
            <th><input type="checkbox" id="bulk-chk-todos" onchange="bulkToggleTodos(this)" title="Selecionar todas as visíveis"></th>
            <?php endif; ?>
            <th>Cliente</th><th>Recebido em</th><th>Veículo</th>
            <?php if ($etapaBuscandoFechadas): ?>
            <th>Valor pago</th><th>FIPE</th><th>Comissão</th>
            <?php endif; ?>
            <th>Etapa</th><th>Responsável</th><th>Próxima ação</th><th>Observação</th><th></th>
        </tr>
    </thead>
    <tbody>
    <?php if (!$oportunidades): ?>
        <tr><td colspan="<?= ($podeSelecionarEmMassa ? 9 : 8) + ($etapaBuscandoFechadas ? 3 : 0) ?>"><?= $busca !== '' ? 'Nenhuma oportunidade encontrada pra essa busca.' : 'Nenhuma oportunidade nessa etapa.' ?></td></tr>
    <?php endif; ?>
    <?php foreach ($oportunidades as $op): ?>
        <?php // "Atrasada" só faz sentido pra oportunidade ainda em aberto —
              // 'próxima ação' de um lead já fechado/perdido/sem_perfil é
              // resto de quando a etapa ainda estava ativa, não uma
              // pendência de verdade pra destacar em vermelho aqui. ?>
        <?php $atrasada = in_array($op['etapa'], ETAPAS_ATIVAS, true) && $op['proxima_acao_em'] && $op['proxima_acao_em'] < $agora; ?>
        <?php $quente = $op['temperatura_lead'] === 'quente'; ?>
        <?php $ativaParaSelecao = in_array($op['etapa'], ETAPAS_ATIVAS, true); ?>
        <?php // 16/11/2026, "cor lead diferente do normal": lead que voltou da
              // fila de encerrados (reabertura manual em massa ou reciclagem
              // diária de perdido quente) e segue ativo ganha linha roxa. ?>
        <?php $reaberto = $ativaParaSelecao && !empty($op['foi_reaberto']); ?>
        <tr class="<?= trim(($atrasada ? 'linha-atrasada ' : '') . ($quente ? 'linha-quente ' : '') . ($reaberto ? 'linha-reaberta' : '')) ?>">
            <?php if ($podeSelecionarEmMassa): ?>
            <td data-label="" class="col-chk">
                <?php if ($ativaParaSelecao): ?>
                <input type="checkbox" class="bulk-chk-lead" name="ids[]" value="<?= (int)$op['id'] ?>" form="form-bulk-marcar" onchange="bulkAtualizar()">
                <?php endif; ?>
            </td>
            <?php endif; ?>
            <td>
                <a href="/admin/oportunidade.php?id=<?= (int)$op['id'] ?>"><?= e($op['cliente_nome'] ?: '(sem nome)') ?></a>
                <?php if ($reaberto): ?>
                    <span class="badge badge-reaberto">🔁 Reaberto</span>
                <?php endif; ?>
                <?php if ($quente): ?>
                    <span class="badge badge-quente">🔥 Quente</span>
                <?php elseif ($op['temperatura_lead'] === 'morno'): ?>
                    <span class="badge">🌤️ Morno</span>
                <?php elseif ($op['temperatura_lead'] === 'frio'): ?>
                    <span class="badge">❄️ Frio</span>
                <?php endif; ?>
                <?php if ($ativaParaSelecao && isset($sumidos[$op['cliente_telefone']])): ?>
                    <span class="badge badge-aviso" title="O consultor já respondeu e o cliente não fala há <?= (int)$sumidos[$op['cliente_telefone']] ?> dia(s). A temperatura continua — é sobre o quanto ele precisa vender.">💤 sem resposta há <?= (int)$sumidos[$op['cliente_telefone']] ?> dia<?= (int)$sumidos[$op['cliente_telefone']] === 1 ? '' : 's' ?></span>
                <?php endif; ?>
                <br><small><?= e($op['cliente_telefone']) ?></small><?php if ($ufTel = ufPorTelefone($op['cliente_telefone'])): ?> <span class="badge badge-info" title="Estado pelo DDD">📍 <?= $ufTel ?></span><?php endif; ?>
                <?php $plNormRow = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($op['veiculo_placa'] ?? ''))); ?>
                <?php if ($etapaBuscandoFechadas && $plNormRow !== '' && isset($placasRepetidasFech[$plNormRow])): ?>
                    <br><span class="badge badge-atraso">⚠️ placa repetida (<?= $placasRepetidasFech[$plNormRow] ?>x)</span>
                <?php endif; ?>
            </td>
            <td>
                <?= $op['created_at'] ? date('d/m/Y H:i', strtotime($op['created_at'])) : '—' ?>
                <?php if ($etapaBuscandoFechadas && $op['data_compra']): ?>
                    <br><small>fechado <?= date('d/m/Y', strtotime($op['data_compra'])) ?></small>
                <?php elseif ($etapaBuscandoEncerradas && $op['updated_at']): ?>
                    <br><small>encerrado <?= date('d/m/Y', strtotime($op['updated_at'])) ?></small>
                <?php endif; ?>
            </td>
            <td>
                <?php
                    $iconesTipo = ['carro' => '🚗', 'moto' => '🏍️', 'caminhao' => '🚚', 'outro' => '🚙'];
                    $tipoAtual = (string)($op['tipo_veiculo'] ?? '');
                    $podeTrocarTipo = $perfil !== 'supervisor';
                ?>
                <?php if ($tipoAtual !== '' && $podeTrocarTipo): ?>
                    <?php // 30/10/2026, "não consegue alterar ícone" — com tipo já marcado, clicar no ícone abre as opções pra trocar. ?>
                    <details class="tipo-veic-troca" style="display:inline">
                        <summary style="display:inline;cursor:pointer;list-style:none" title="Trocar tipo do veículo"><?= $iconesTipo[$tipoAtual] ?? '' ?></summary>
                        <span style="display:inline-flex;gap:2px;vertical-align:middle">
                        <?php foreach ($iconesTipo as $tv => $icone): ?>
                        <form method="post" style="display:inline">
                            <?= csrfField() ?>
                            <input type="hidden" name="acao" value="classificar_tipo_veiculo">
                            <input type="hidden" name="id" value="<?= (int)$op['id'] ?>">
                            <input type="hidden" name="tipo" value="<?= $tv ?>">
                            <button type="submit" class="btn-texto" style="padding:6px;font-size:18px;min-width:40px;min-height:40px<?= $tipoAtual === $tv ? ';border:2px solid var(--azul);border-radius:8px;background:var(--azul-claro)' : '' ?>" title="Marcar tipo: <?= $tv ?>"><?= $icone ?></button>
                        </form>
                        <?php endforeach; ?>
                        </span>
                    </details>
                <?php else: ?>
                    <?= $iconesTipo[$tipoAtual] ?? '' ?>
                <?php endif; ?>
                <?= e($op['veiculo_modelo'] ?: '—') ?> <?= e($op['veiculo_ano']) ?>
                <?php if ($tipoAtual === '' && $podeTrocarTipo): ?>
                    <?php $sugestao = sugerirTipoVeiculo($op['veiculo_marca'] ?? '', $op['veiculo_modelo'] ?? ''); ?>
                    <?php if ($sugestao): ?>
                        <br><small style="color:var(--azul)">🔮 sugestão: <?= ['carro' => 'Carro', 'moto' => 'Moto', 'caminhao' => 'Caminhão'][$sugestao] ?></small>
                    <?php endif; ?>
                    <br>
                    <?php foreach ($iconesTipo as $tv => $icone): ?>
                    <form method="post" style="display:inline">
                        <?= csrfField() ?>
                        <input type="hidden" name="acao" value="classificar_tipo_veiculo">
                        <input type="hidden" name="id" value="<?= (int)$op['id'] ?>">
                        <input type="hidden" name="tipo" value="<?= $tv ?>">
                        <button type="submit" class="btn-texto" style="padding:8px;font-size:18px;min-width:40px;min-height:40px<?= $sugestao === $tv ? ';border:2px solid var(--azul);border-radius:8px;background:var(--azul-claro)' : '' ?>" title="Marcar tipo: <?= $tv ?><?= $sugestao === $tv ? ' (sugerido)' : '' ?>"><?= $icone ?></button>
                    </form>
                    <?php endforeach; ?>
                <?php endif; ?>
            </td>
            <?php if ($etapaBuscandoFechadas): ?>
            <td data-label="Valor pago">
                <?= $op['valor_final'] ? moeda((float)$op['valor_final']) : '—' ?>
            </td>
            <td data-label="FIPE">
                <?php if ((float)($op['valor_fipe_referencia'] ?? 0) > 0): ?>
                    <?= moeda((float)$op['valor_fipe_referencia']) ?>
                    <?php if ((float)$op['valor_final'] > 0): ?><br><small><?= round((float)$op['valor_final'] / (float)$op['valor_fipe_referencia'] * 100) ?>% da FIPE</small><?php endif; ?>
                <?php else: ?><small>— sem FIPE</small><?php endif; ?>
            </td>
            <td data-label="Comissão">
                <?php $cf = $comissaoFech[(int)$op['id']] ?? null; $fipeOp = (float)($op['valor_fipe_referencia'] ?? 0); ?>
                <?php if ($cf): ?>
                    <?= moeda((float)$cf['valor']) ?>
                    <br><span class="badge <?= $cf['status'] === 'pago' ? 'badge-ok' : 'badge-aviso' ?>"><?= $cf['status'] === 'pago' ? '✅ paga (baixa feita)' : '⏳ aguardando aprovação' ?></span>
                    <?php if ($cf['status'] !== 'pago' && in_array($perfil, ['super_admin', 'financeiro'], true)): ?>
                        <br><a class="btn-texto" href="/admin/financeiro-lancamentos.php?origem=comissao_compra&amp;status=pendente&amp;todos_periodos=1">✅ Aprovar no financeiro</a>
                    <?php endif; ?>
                <?php elseif ($fipeOp <= 0): ?>
                    <span class="badge badge-aviso">não lançada</span><br><small>falta FIPE de referência</small>
                <?php elseif (!($credOp = (int)($op['responsavel_id'] ?: $op['fechado_por'] ?: 0)) || empty($colabAtivoFech[$credOp])): ?>
                    <span class="badge badge-aviso">não lançada</span><br><small>consultor sem colaborador ativo no Financeiro</small>
                <?php else: ?>
                    <span class="badge badge-aviso">não lançada</span><br><small>1% = <?= moeda($fipeOp * 0.01) ?></small>
                    <?php if ($perfil === 'super_admin'): ?>
                    <form method="post" style="margin:4px 0 0" onsubmit="return confirmarAcao(this, 'Lançar a comissão de <?= e(moeda($fipeOp * 0.01)) ?> no Financeiro, com a data da compra?');">
                        <?= csrfField() ?><input type="hidden" name="acao" value="gerar_comissao_compra"><input type="hidden" name="oportunidade_id" value="<?= (int)$op['id'] ?>">
                        <button type="submit" class="btn-texto">💰 Lançar agora</button>
                    </form>
                    <?php endif; ?>
                <?php endif; ?>
            </td>
            <?php endif; ?>
            <td>
                <span class="badge <?= e(etapaBadgeClasse($op['etapa'])) ?>"><?= e(etapaLabel($op['etapa'])) ?></span>
                <?php if ($etapaBuscandoEncerradas && $op['motivo_perda']): ?>
                    <br><small><?= e($op['motivo_perda']) ?></small>
                <?php endif; ?>
                <?php if (!empty($verMescladosFech) && !empty($op['oculto_estoque_motivo'])): ?>
                    <br><small>🔀 <?= e($op['oculto_estoque_motivo']) ?></small>
                    <?php $pv = previaJuntarDocumentosDoDuplicado((int)$op['id'], (string)$op['oculto_estoque_motivo']);
                          $pvDocs = array_map(fn($t) => (TIPOS_DOCUMENTOS_CLIENTE + TIPOS_DOCUMENTOS_FECHAMENTO)[$t] ?? $t, $pv['docs']); ?>
                    <br><small>📎 <?= ($pvDocs || $pv['contratos'])
                        ? 'Iria pro #' . (int)$pv['principal'] . ': ' . e(implode(', ', $pvDocs)) . ($pv['contratos'] ? ($pvDocs ? ' + ' : '') . (int)$pv['contratos'] . ' contrato(s)' : '')
                        : 'Nada a levar — o principal já tem tudo que este cadastro tem.' ?></small>
                <?php endif; ?>
            </td>
            <td><?= e($op['responsavel_nome'] ?? '—') ?></td>
            <td>
                <?php if ($op['proxima_acao_em']): ?>
                    <span class="badge <?= $atrasada ? 'badge-atraso' : '' ?>">
                        <?= $atrasada ? '⚠️ ' : '' ?><?= date('d/m H:i', strtotime($op['proxima_acao_em'])) ?>
                    </span>
                    <br><small><?= e($op['proxima_acao']) ?></small>
                <?php else: ?>
                    <span class="sem-proxima-acao">sem próxima ação</span>
                <?php endif; ?>
            </td>
            <td data-label="Observação">
                <?php if ($ativaParaSelecao && $perfil !== 'supervisor'): ?>
                    <?php // 29/09/2026, "campo de observação manual para digitar
                          // consultor" — texto livre editável direto na linha,
                          // só enquanto a oportunidade ainda está ativa. ?>
                    <form method="post" class="obs-form" style="display:flex;gap:4px;min-width:160px">
                        <?= csrfField() ?>
                        <input type="hidden" name="acao" value="atualizar_observacao_manual">
                        <input type="hidden" name="id" value="<?= (int)$op['id'] ?>">
                        <input type="text" name="observacao" value="<?= e($op['observacao_manual'] ?? '') ?>" placeholder="anotação..." style="flex:1;min-width:0;font-size:13px;padding:4px 6px">
                        <button type="submit" class="btn-texto" style="padding:4px 8px" title="Salvar observação">💾</button>
                    </form>
                <?php else: ?>
                    <?php // Encerrada (perdido/sem_perfil) — reaproveita motivo_perda
                          // em vez de aceitar edição aqui, "são a mesma coisa"
                          // (confirmado com o usuário). ?>
                    <small><?= e($op['motivo_perda'] ?: ($op['observacao_manual'] ?? '') ?: '—') ?></small>
                <?php endif; ?>
            </td>
            <td>
                <a class="link-abrir" href="/admin/oportunidade.php?id=<?= (int)$op['id'] ?>">Abrir →</a>
                <?php if ($etapaBuscandoEncerradas && $perfil !== 'supervisor'): ?>
                    <?php // 22/10/2026, "clientes encerrado para voltar pois
                          // ancerram cliente por engano" — botão de reabrir
                          // direto na aba Encerradas, antes só via CLI. ?>
                    <form method="post" style="display:inline" onsubmit="return confirmarAcao(this, 'Reabrir essa oportunidade? Volta pra etapa WhatsApp, pronta pra atender de novo.');">
                        <?= csrfField() ?>
                        <input type="hidden" name="acao" value="reabrir_oportunidade">
                        <input type="hidden" name="id" value="<?= (int)$op['id'] ?>">
                        <button type="submit" class="btn-texto" title="Reabrir oportunidade">↩️ Reabrir</button>
                    </form>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php renderPaginacao($totalFiltrado); ?>
</main>
<?php if ($podeSelecionarEmMassa): ?>
<script>
function bulkAtualizar() {
    var checks = document.querySelectorAll('.bulk-chk-lead:checked');
    document.getElementById('bulk-contagem').textContent = checks.length;
    document.getElementById('barra-bulk-marcar').style.display = checks.length > 0 ? 'flex' : 'none';
}
function bulkToggleTodos(master) {
    document.querySelectorAll('.bulk-chk-lead').forEach(function (c) { c.checked = master.checked; });
    bulkAtualizar();
}
function bulkLimparSelecao() {
    document.querySelectorAll('.bulk-chk-lead').forEach(function (c) { c.checked = false; });
    document.getElementById('bulk-chk-todos').checked = false;
    document.getElementById('bulk-motivo').value = '';
    bulkAtualizar();
}
</script>
<?php endif; ?>
<?php include __DIR__ . '/_pwa_register.php'; ?>
<?php include __DIR__ . '/_notify.php'; ?>
<?php include __DIR__ . '/_scroll_restore.php'; ?>
<?php include __DIR__ . '/_acao_popup.php'; ?>
<?php include __DIR__ . '/_confirm_dialog.php'; ?>
<?php include __DIR__ . '/_zapi_status.php'; ?>
</body>
</html>
