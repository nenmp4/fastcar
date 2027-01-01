<?php
/**
 * Detalhe de uma negociação de venda (revenda de veículo da frota) —
 * dados do comprador, condições da venda, geração de contrato e histórico
 * de etapas. Mesmo padrão de admin/oportunidade.php pro funil de compra,
 * mas sem WhatsApp/qualificação por IA — o comprador de uma revenda entra
 * por outro canal (indicação, anúncio, presencial), não pelo bot
 * (ver includes/vendas.php pro racional completo). Toda mudança de etapa
 * passa por mudarEtapaVenda() (includes/vendas.php) — nunca UPDATE direto.
 */

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../includes/vendas_formulario.php';
require_once __DIR__ . '/../includes/importar_crm_antigo.php';
require_once __DIR__ . '/../includes/posse.php'; // Transferência de posse (09/11/2026)
requireAcessoVendas();

$db = getDB();
$id = (int)($_GET['id'] ?? 0);

// LEFT JOIN (17/09/2026) — negociação pode não ter veículo vinculado ainda
// (lead recém-entrado pelo WhatsApp, oportunidade_id NULL até o vendedor
// confirmar o match com vincularVeiculoVenda()).
$stmtVenda = $db->prepare("
    SELECT v.*, o.veiculo_marca, o.veiculo_modelo, o.veiculo_ano, o.veiculo_placa, o.veiculo_renavam,
           o.veiculo_chassi, o.banco_financiamento, o.contrato_financiamento_numero, o.saldo_financiamento_atual,
           o.valor_fipe_referencia, o.debito_ipva, o.debito_licenciamento, o.debito_multas,
           c.nome AS vendedor_original_nome, c.telefone AS vendedor_original_telefone
    FROM vendas v
    LEFT JOIN oportunidades o ON o.id = v.oportunidade_id
    LEFT JOIN clientes c ON c.id = o.cliente_id
    WHERE v.id = ?
");
$stmtVenda->execute([$id]);
$v = $stmtVenda->fetch();
$ehLocacao = $v && ($v['tipo_contrato'] ?? 'venda') === 'locacao';
// Tem contrato de venda assinado (ZapSign)? Sem isso, "Vendido" à mão é engano (30/10/2026).
$contratoVendaAssinado = $v && (bool)$db->query("SELECT 1 FROM contratos WHERE venda_id = " . (int)$id . " AND tipo = 'venda' AND status = 'assinado'")->fetchColumn();

if (!$v) {
    http_response_code(404);
    exit('Venda não encontrada.');
}

$erro = '';
$sucesso = ($_GET['termo_debitos'] ?? '') === 'assinado' ? '✍️ Termo de débitos assinado — salvo nos documentos da negociação.' : '';
$promRepetir = null; // Quadro-Resumo reexibido aguardando confirmação da comissão

const VENDA_ACOES_TRAVADAS = ['vincular_veiculo', 'atualizar_comprador', 'atualizar_condicoes', 'salvar_entrada_partes',
    'salvar_bem_troca', 'gerar_parcelamento', 'cancelar_parcelamento', 'gerar_contrato', 'gerar_contrato_preview',
    'excluir_contrato_preview', 'enviar_link_documentos_venda', 'confirmar_documento_staff_venda', 'aproveitar_docs_venda_anterior', 'mudar_etapa',
    'nao_qualificado', 'atualizar_proxima_acao', 'preencher_pelos_documentos', 'salvar_testemunha2', 'salvar_locacao', 'salvar_promissoria', 'salvar_fipe_venda',
    'salvar_posse', 'trocar_modelo_contrato', 'excluir_documento_staff_venda'];
// 30/10/2026 — trava também com contrato de venda assinado, mesmo antes de
// virar 'vendido' (concluir/devolução continuam liberados).
$destravarAlvo = ['tipo' => 'venda', 'id' => (int)$id];
$destravarAtivo = edicaoDestravada('venda', (int)$id); // 20/11/2026 — liberado com senha do supervisor
// 29/12/2026, "todas informações vendas compras tudo travado" — super admin também precisa da senha.
$vendaTravada = ($v['etapa'] === 'vendido' || ($contratoVendaAssinado && $v['etapa'] !== 'cancelada')) && !$destravarAtivo;
function documentoVendaJaEnviado(int $vendaId, string $tipo): bool {
    $st = getDB()->prepare("SELECT 1 FROM venda_documentos WHERE venda_id = ? AND tipo = ?
                            AND (COALESCE(arquivo_url,'') != '' OR COALESCE(drive_file_id,'') != '')");
    $st->execute([$vendaId, $tipo]);
    return (bool)$st->fetchColumn();
}

// 29/12/2026, "travar todos documentos depois de pasta fechada": venda
// Vendida não aceita mais nenhum documento do comprador (nem os que faltam);
// termos extras (retirada amigável, responsabilidade, débitos) que ainda não
// existem continuam — são usados depois da venda (devolução, garantia).
function documentoVendaUploadTravado(array $v, int $vendaId, string $tipo): bool {
    if (documentoVendaJaEnviado($vendaId, $tipo)) return true;
    return $v['etapa'] === 'vendido' && !isset(TIPOS_DOCUMENTOS_VENDA_EXTRA[$tipo]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRF($_POST['csrf_token'] ?? '')) {
        $erro = 'Sessão expirada, recarregue a página e tente de novo.';
    } elseif (($_POST['acao'] ?? '') === 'destravar_edicao' && $_SESSION['admin_perfil'] !== 'supervisor') {
        $rD = destravarEdicaoComSenhaSupervisor('venda', (int)$id, (int)($_POST['supervisor_id'] ?? 0), (string)($_POST['senha_supervisor'] ?? ''));
        if ($rD['ok']) { header('Location: /admin/venda.php?id=' . (int)$id); exit; }
        $erro = $rD['erro'];
    } elseif ($_SESSION['admin_perfil'] === 'supervisor') {
        // Perfil de acompanhamento (mesmo padrão de admin/oportunidade.php)
        // — vê tudo, nunca age.
        http_response_code(403);
        $erro = 'Perfil de supervisão só acompanha, não altera negociações.';
    } elseif ($vendaTravada && in_array((string)($_POST['acao'] ?? ''), VENDA_ACOES_TRAVADAS, true)
              || ($vendaTravada && ($_POST['acao'] ?? '') === 'upload_documento_staff_venda' && documentoVendaUploadTravado($v, $id, (string)($_POST['tipo_documento'] ?? '')))) {
        // 27/10/2026, "todos contratos fechados não ter possibilidade de
        // alterar as informações" — venda concluída fica travada; só o
        // super admin corrige. Devolução do veículo, cobrança Asaas pós-
        // assinatura, fotos, vistoria e anexar documento que falta seguem.
        http_response_code(403);
        $erro = '🔒 Contrato assinado — os dados não podem mais ser alterados. Pra corrigir, destrave com a senha do supervisor.';
        auditoriaRegistrar('edicao_bloqueada_contrato', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'venda', $id,
            'Ação bloqueada: ' . (string)($_POST['acao'] ?? ''));
    } else {
        $acao = (string)($_POST['acao'] ?? '');
        if ($destravarAtivo && ($v['etapa'] === 'vendido' || $contratoVendaAssinado)
            && in_array($acao, VENDA_ACOES_TRAVADAS, true)) {
            auditoriaRegistrar('edicao_contrato_assinado', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'venda', $id,
                'Ação: ' . $acao . ($destravarAtivo ? " (liberado com senha de {$destravarAtivo['por']})" : ''));
        }
        try {
            if ($acao === 'upload_midia_revenda') {
                if (!$v['oportunidade_id']) {
                    $erro = 'Vincule um veículo da frota antes de adicionar fotos/vídeos.';
                } else {
                    // 28/09/2026 — múltiplas fotos de uma vez + 1 legenda
                    // compartilhada, mesma mudança de admin/veiculo_midias.php.
                    $resultadoMidia = salvarMidiasRevendaEmLote((int)$v['oportunidade_id'], $_FILES['midias'] ?? [], (string)($_POST['legenda'] ?? ''));
                    if ($resultadoMidia['ok_count'] > 0) {
                        $sucesso = $resultadoMidia['ok_count'] . ' de ' . $resultadoMidia['total'] . ' arquivo(s) adicionado(s) ao catálogo.';
                        if ($resultadoMidia['erros']) {
                            $sucesso .= ' Falhou: ' . implode(' | ', $resultadoMidia['erros']);
                        }
                    } else {
                        $erro = $resultadoMidia['erros'] ? implode(' | ', $resultadoMidia['erros']) : 'Nenhum arquivo enviado.';
                    }
                }
            } elseif ($acao === 'destaque_midia_revenda') {
                if ($v['oportunidade_id'] && marcarFotoDestaqueRevenda((int)$v['oportunidade_id'], (int)($_POST['midia_id'] ?? 0))) $sucesso = '⭐ Foto de destaque definida — ela vira a capa do carro no catálogo e no link.';
                else $erro = 'Não deu pra marcar essa foto como destaque.';
            } elseif ($acao === 'excluir_midia_revenda') {
                excluirMidiaRevenda((int)($_POST['midia_id'] ?? 0));
                $sucesso = 'Mídia removida do catálogo.';
            } elseif ($acao === 'vincular_veiculo') {
                // Confirma o match entre um lead qualificado pela IA (sem
                // veículo ainda) e um veículo real da frota — sempre ação
                // humana, nunca a IA decide sozinha (ver includes/vendas.php).
                // 16/10/2026: a mesma ação também TROCA um veículo já
                // vinculado (card vira "Alterar veículo" nesse caso) — nunca
                // em negociação já encerrada (vendido/cancelada/sem_perfil),
                // mesma trava da UI, nunca confia só em esconder o formulário.
                if (in_array($v['etapa'], ['vendido', 'cancelada', 'sem_perfil'], true)) {
                    $erro = 'Essa negociação já está encerrada — não dá pra trocar o veículo.';
                } else {
                    $oportunidadeEscolhida = (int)($_POST['oportunidade_id'] ?? 0);
                    if (!$oportunidadeEscolhida) {
                        $erro = 'Escolha um veículo da lista.';
                    } else {
                        vincularVeiculoVenda($id, $oportunidadeEscolhida);
                        $sucesso = $v['oportunidade_id']
                            ? 'Veículo trocado — gere um novo contrato abaixo (o anterior foi cancelado).'
                            : 'Veículo vinculado a esta negociação.';
                    }
                }
            } elseif ($acao === 'atualizar_comprador') {
                $db->prepare("
                    UPDATE vendas
                    SET comprador_nome = ?, comprador_nacionalidade = ?, comprador_estado_civil = ?, comprador_profissao = ?,
                        comprador_rg = ?, comprador_cpf = ?, comprador_cnh = ?, comprador_endereco = ?,
                        comprador_telefone = ?, comprador_email = ?, updated_at = datetime('now','localtime')
                    WHERE id = ?
                ")->execute([
                    clean((string)($_POST['comprador_nome'] ?? '')),
                    clean((string)($_POST['comprador_nacionalidade'] ?? '')),
                    clean((string)($_POST['comprador_estado_civil'] ?? '')),
                    clean((string)($_POST['comprador_profissao'] ?? '')),
                    clean((string)($_POST['comprador_rg'] ?? '')),
                    clean((string)($_POST['comprador_cpf'] ?? '')),
                    clean((string)($_POST['comprador_cnh'] ?? '')),
                    clean((string)($_POST['comprador_endereco'] ?? '')),
                    clean((string)($_POST['comprador_telefone'] ?? '')),
                    clean((string)($_POST['comprador_email'] ?? '')),
                    $id,
                ]);
                $sucesso = 'Dados do comprador atualizados.';
            } elseif ($acao === 'salvar_locacao') {
                // 27/10/2026 — Quadro-Resumo do contrato de locação (includes/locacao.php).
                salvarDadosLocacao($id, parseCamposLocacaoPost((array)($_POST['loc'] ?? [])));
                $sucesso = 'Condições da locação salvas.';
            } elseif ($acao === 'salvar_promissoria') {
                // 27/10/2026 — campos do Quadro-Resumo do contrato de promissória
                // que não são derivados da negociação (includes/promissoria.php).
                // 07/11/2026 — VENDA-196 saiu com comissão de 15% sem ter
                // intermediário e não dava pra saber quem marcou: agora toda
                // alteração vai pra auditoria, e marcar comissão num veículo
                // sem vendedor identificado pede confirmação antes de salvar.
                $promNovo = parseCamposPromissoriaPost((array)($_POST['prom'] ?? []));
                $promAntigo = lerDadosPromissoria($v['promissoria_dados_json'] ?? '{}');
                if (($promNovo['comissao_aplicavel'] ?? '') === 'sim' && ($promAntigo['comissao_aplicavel'] ?? '') !== 'sim'
                    && vendaSemVendedorIdentificado($v) && empty($_POST['confirmar_comissao'])) {
                    $promRepetir = $promNovo;
                    $erro = 'Esse veículo não tem vendedor identificado. A comissão de ' . PROMISSORIA_COMISSAO_PCT
                          . '% da FIPE só vale quando um TERCEIRO trouxe o negócio — ela é cobrada a mais do comprador e sai no contrato. '
                          . 'Confira e clique em "Salvar mesmo assim" se houve mesmo intermediação.';
                } else {
                    salvarDadosPromissoria($id, $promNovo);
                    $mudou = [];
                    foreach (PROMISSORIA_CAMPOS as $k => $def) {
                        $a = (string)($promAntigo[$k] ?? ''); $n = (string)($promNovo[$k] ?? '');
                        if ($a === $n) continue;
                        $fmt = fn($x) => $x === '' ? '(vazio)' : (($def['opcoes'][$x] ?? null) ?: $x);
                        $mudou[] = $def['label'] . ': ' . $fmt($a) . ' → ' . $fmt($n);
                    }
                    if ($mudou) {
                        auditoriaRegistrar('quadro_promissoria_alterado', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'],
                            'venda', $id, implode(' | ', $mudou));
                    }
                    $sucesso = 'Quadro-Resumo da promissória salvo.';
                }
            } elseif ($acao === 'salvar_posse') {
                // 09/11/2026 — Quadro-Resumo da Transferência de Posse (includes/posse.php).
                $posseAntigo = lerDadosPromissoria($v['promissoria_dados_json'] ?? '{}');
                $posseNovo = parseCamposPossePost((array)($_POST['posse'] ?? []));
                salvarDadosPosse($id, $posseNovo);
                $mudou = [];
                foreach (POSSE_CAMPOS as $k => $def) {
                    $a = (string)($posseAntigo[$k] ?? ''); $n = (string)($posseNovo[$k] ?? '');
                    if ($a === $n) continue;
                    $fmt = fn($x) => $x === '' ? '(vazio)' : (($def['opcoes'][$x] ?? null) ?: $x);
                    $mudou[] = $def['label'] . ': ' . $fmt($a) . ' → ' . $fmt($n);
                }
                if ($mudou) {
                    auditoriaRegistrar('quadro_promissoria_alterado', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'],
                        'venda', $id, 'Transferência de posse — ' . implode(' | ', $mudou));
                }
                $sucesso = 'Quadro-Resumo da transferência de posse salvo.';
            } elseif ($acao === 'trocar_modelo_contrato') {
                // 09/11/2026 — Promissória <-> Transferência de Posse antes de
                // assinar (mesmo financeiro; só muda o PDF e o Quadro-Resumo).
                $novoModelo = ($_POST['modelo_contrato'] ?? '') === 'posse' ? 'posse' : 'promissoria';
                if (($v['tipo_contrato'] ?? 'venda') !== 'venda') {
                    $erro = 'Locação não troca de modelo.';
                } else {
                    $db->prepare("UPDATE vendas SET modelo_contrato = ?, updated_at = datetime('now','localtime') WHERE id = ?")->execute([$novoModelo, $id]);
                    auditoriaRegistrar('quadro_promissoria_alterado', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'],
                        'venda', $id, 'Modelo do contrato: ' . ($novoModelo === 'posse' ? 'Transferência de Posse' : 'Promissória'));
                    $sucesso = 'Modelo do contrato: ' . ($novoModelo === 'posse' ? '🤝 Transferência de Posse' : '💳 Promissória')
                        . '. Se já tinha um contrato gerado, gere de novo pra sair no modelo certo.';
                }
            } elseif ($acao === 'salvar_fipe_venda') {
                // 27/10/2026, "campo da FIPE no contrato de venda, caso
                // esqueceram de pôr na compra" — o valor FIPE é do VEÍCULO
                // (oportunidades.valor_fipe_referencia), o mesmo que a compra
                // usa; preencher aqui completa os dois lados.
                if (!$v['oportunidade_id']) {
                    $erro = 'Vincule o veículo da frota antes de informar a FIPE.';
                } else {
                    $fipeNovo = valorMonetario($_POST['valor_fipe_referencia'] ?? null);
                    $db->prepare("UPDATE oportunidades SET valor_fipe_referencia = ?, updated_at = datetime('now','localtime') WHERE id = ?")
                       ->execute([$fipeNovo, (int)$v['oportunidade_id']]);
                    $fipeEscolhido = valorMonetario($_POST['fipe_valor_escolhido'] ?? null);
                    if ($fipeEscolhido && $fipeNovo && abs($fipeEscolhido - $fipeNovo) < 0.01) {
                        registrarConsultaFipe((int)$v['oportunidade_id'], (string)($_POST['fipe_placa'] ?? $v['veiculo_placa'] ?? ''), $fipeNovo,
                            clean((string)($_POST['fipe_codigo'] ?? '')), clean((string)($_POST['fipe_descricao'] ?? '')),
                            clean((string)($_POST['fipe_mes_ref'] ?? '')), (int)$_SESSION['admin_id']);
                        // Data da consulta do Quadro da promissória: preenche se ainda vazia.
                        if (($v['tipo_contrato'] ?? 'venda') === 'venda') {
                            $promAtual = lerDadosPromissoria($v['promissoria_dados_json'] ?? '{}');
                            if (empty($promAtual['fipe_data_consulta'])) {
                                $promAtual['fipe_data_consulta'] = date('Y-m-d');
                                salvarDadosPromissoria($id, $promAtual);
                            }
                        }
                    }
                    $sucesso = $fipeNovo ? 'Valor FIPE do veículo salvo (vale pro contrato de venda e de compra).' : 'Valor FIPE apagado.';
                }
            } elseif ($acao === 'atualizar_condicoes') {
                // valor_pago_contratacao NUNCA é escrito aqui — desde
                // 26/09/2026 é sempre a soma das partes da entrada
                // (ação salvar_entrada_partes, ver includes/vendas.php),
                // pra não ter 2 formulários competindo pelo mesmo campo.
                //
                // 06/10/2026, achado real via screenshot (venda #31) — "remover
                // campos onde esta seta... não sabemos": 6 campos removidos do
                // formulário (data_limite_quitacao/prestacao_contas_texto/
                // seguro_texto/ipva_responsavel_texto/multas_texto/
                // rastreador_texto/prazo_transferencia_dias — 7 no total,
                // confirmado via mensagem de acompanhamento "Penalidade por
                // atrazo essa fica" que excluiu só esse 1 da lista) — o
                // consultor nunca sabe esses dados na hora de registrar a
                // venda. Tirados também desta UPDATE (nunca mais sobrescritos
                // com string vazia a cada salvamento — preserva o que já
                // estava, mesma disciplina de nunca apagar dado existente só
                // porque o campo saiu da tela) — as colunas continuam no
                // schema, só sem jeito de editar por aqui.
                //
                // Mesmo dia, pedido de acompanhamento — "Penalidade por
                // atraso imputável à Fastcar" (que tinha ficado de fora da
                // remoção acima) saiu também: "remover esse campo pois não
                // [é a] favor da fastcar... multa por atraso nas parcelas
                // acho fica melhor" — esse campo protegia o COMPRADOR de a
                // FASTCAR atrasar a quitação (Cláusula 13.4), nunca a
                // empresa. Substituído por `multa_atraso_parcelas_texto`,
                // do lado oposto — multa sobre a parcela do COMPRADOR em
                // atraso (Cláusula 12.5, includes/contratos_pdf.php), mesma
                // disciplina de texto livre/nunca preenchido sozinho.
                // `penalidade_atraso_texto` nunca saiu do schema (dado já
                // gravado preservado), só parou de ser editado/exibido —
                // `montarCamposContratoVenda()`/`gerarPdfContratoVenda()`
                // (includes/contratos.php/contratos_pdf.php) refletem os 2
                // campos removidos do formulário: linha some do Quadro-
                // Resumo quando vazia, em vez do fallback de sempre.
                $db->prepare("
                    UPDATE vendas
                    SET km_entrega = ?, preco_venda = ?, forma_pagamento = ?,
                        saldo_preco_devido = ?, prazo_quitacao_meses = ?, multa_atraso_parcelas_texto = ?,
                        updated_at = datetime('now','localtime')
                    WHERE id = ?
                ")->execute([
                    $_POST['km_entrega'] !== '' ? (int)$_POST['km_entrega'] : null,
                    valorMonetario((string)($_POST['preco_venda'] ?? '')),
                    clean((string)($_POST['forma_pagamento'] ?? '')),
                    valorMonetario((string)($_POST['saldo_preco_devido'] ?? '')),
                    (isset($_POST['prazo_quitacao_meses']) && $_POST['prazo_quitacao_meses'] !== '') ? max(1, (int)$_POST['prazo_quitacao_meses']) : (int)($v['prazo_quitacao_meses'] ?? 24),
                    clean((string)($_POST['multa_atraso_parcelas_texto'] ?? '')),
                    $id,
                ]);
                $sucesso = 'Condições da venda atualizadas.';
            } elseif ($acao === 'salvar_testemunha2') {
                // 02/10/2026, achado de acompanhamento: "ao pedir para gerar
                // contrato, selecione a 2ª testemunha" — mudou de lugar (do
                // card de condições pra junto do botão de gerar contrato),
                // virou ação PRÓPRIA pelo mesmo motivo do lado de compra (ver
                // admin/oportunidade.php): nunca reaproveitar
                // 'atualizar_condicoes' pra não apagar os outros campos com
                // string vazia num form minúsculo só com esse select.
                $testemunha2Id = $_POST['testemunha2_usuario_id'] !== '' ? (int)$_POST['testemunha2_usuario_id'] : null;
                if ($testemunha2Id !== null && !buscarUsuario($testemunha2Id)) {
                    $testemunha2Id = null;
                }
                $db->prepare("UPDATE vendas SET testemunha2_usuario_id = ?, updated_at = datetime('now','localtime') WHERE id = ?")
                   ->execute([$testemunha2Id, $id]);
                $sucesso = 'Testemunha 2 atualizada.';
            } elseif ($acao === 'salvar_entrada_partes') {
                // Réplica do sistema antigo (26/09/2026, "Jean quer em
                // módulos promissórias vendas") — entrada paga em várias
                // partes via PIX, cada uma com valor/data próprios. Sempre
                // recalcula vendas.valor_pago_contratacao como a soma —
                // ver includes/vendas.php::salvarEntradaPartesVenda().
                $partesPost = [];
                $valoresPost = $_POST['parte_valor'] ?? [];
                $datasPost = $_POST['parte_data'] ?? [];
                $formasPost = $_POST['parte_forma'] ?? [];
                foreach ((array)$valoresPost as $i => $valorBruto) {
                    $valor = valorMonetario((string)$valorBruto);
                    if ($valor === null || $valor <= 0) continue;
                    $partesPost[] = ['valor' => $valor, 'data_prevista' => (string)($datasPost[$i] ?? '') ?: null,
                                     'forma' => ($formasPost[$i] ?? '') === 'especie' ? 'especie' : 'pix'];
                }
                $totalPartes = salvarEntradaPartesVenda($id, $partesPost);
                $sucesso = 'Entrada atualizada — total de ' . count($partesPost) . ' parte(s), somando ' . number_format($totalPartes, 2, ',', '.') . '.';
            } elseif ($acao === 'salvar_bem_troca') {
                salvarBemTrocaVenda($id, [
                    'recebido' => !empty($_POST['bem_troca_recebido']),
                    'tipo' => (string)($_POST['bem_troca_tipo'] ?? ''),
                    'nome' => (string)($_POST['bem_troca_nome'] ?? ''),
                    'valor' => valorMonetario((string)($_POST['bem_troca_valor'] ?? '')),
                    'modelo_ano' => (string)($_POST['bem_troca_modelo_ano'] ?? ''),
                    'ano_fabricacao' => (string)($_POST['bem_troca_ano_fabricacao'] ?? ''),
                    'cor' => (string)($_POST['bem_troca_cor'] ?? ''),
                    'placa' => (string)($_POST['bem_troca_placa'] ?? ''),
                    'chassi' => (string)($_POST['bem_troca_chassi'] ?? ''),
                    'renavam' => (string)($_POST['bem_troca_renavam'] ?? ''),
                ]);
                $sucesso = 'Bem recebido como parte da entrada atualizado.';
            } elseif ($acao === 'gerar_parcelamento') {
                // Fastcar vende veículo da frota financiado pro comprador —
                // entrada + parcelas (pedido José/Jean, 17/09/2026). Até
                // 06/10/2026 tinha um checkbox aqui pra já cobrar de verdade
                // via Asaas — removido ("aparecer botão de gerar
                // parcelamentos no assas depois que contrato tiver
                // assinado... não faz sentindo ele aparecer antes"): esta
                // ação agora é SEMPRE o registro LOCAL (pra conferir os
                // números antes de assinar o contrato) — o botão de Asaas
                // de verdade só aparece DEPOIS do contrato assinado, ação
                // 'gerar_asaas_pos_assinatura' logo abaixo.
                // 08/10/2026, "Arrumar formato em reais dos fomularios" — regex
                // antiga quebrava valor com separador de milhar BR ("1.380,50"
                // virava 1.38), trocado por valorMonetario() (includes/security.php).
                $valorEntrada = valorMonetario((string)($_POST['valor_entrada'] ?? '0')) ?? 0.0;
                $numParcelas = (int)($_POST['num_parcelas'] ?? 0);
                $valorParcela = valorMonetario((string)($_POST['valor_parcela'] ?? '0')) ?? 0.0;
                $primeiraParcela = (string)($_POST['primeira_parcela_data'] ?? '');
                // 22/10/2026, "cliente quer pagar valor semanal mais opção e
                // condição de venda" — whitelist explícita, nunca confia no
                // valor cru do POST; qualquer coisa fora disso cai no padrão
                // seguro 'mensal' (comportamento de sempre).
                $periodicidadePost = in_array($_POST['periodicidade'] ?? '', ['mensal', 'semanal'], true) ? $_POST['periodicidade'] : 'mensal';

                if (!$primeiraParcela) {
                    $erro = 'Informe a data de vencimento da 1ª parcela.';
                } else {
                    $r = finGerarPlanoParcelamentoVenda($id, $valorEntrada, $numParcelas, $valorParcela, $primeiraParcela, null, (string)$v['comprador_nome'], (int)$_SESSION['admin_id'], null, null, $periodicidadePost);
                    if ($r['ok']) {
                        salvarParcelamentoTermosVenda($id, $valorParcela, $numParcelas, $primeiraParcela, $periodicidadePost);
                        $sucesso = "Plano de parcelamento ({$periodicidadePost}) gerado no financeiro — {$r['criadas']} lançamento(s).";
                    } else {
                        $erro = $r['erro'];
                    }
                }
            } elseif ($acao === 'gerar_asaas_pos_assinatura') {
                // 06/10/2026, "adicionar gerar parcelamentos no assas botão
                // depois que gerar no sistema poi confere assina contrato
                // depois aparece botão gerar no assas" — confirmado
                // ("não faz sentindo ele aparecer antes"): o botão só
                // aparece com o contrato JÁ assinado (etapa='vendido'),
                // nunca antes — checado aqui no servidor também, nunca só
                // escondendo o botão na tela. Converte o plano LOCAL já
                // gerado/conferido (ação 'gerar_parcelamento' acima) em
                // cobrança real: cancela só as PARCELAS pendentes locais
                // (finCancelarParcelasPendentesVenda() — nunca mexe na
                // entrada, que nunca passa por Asaas) e recria via
                // asaasGerarCobrancaParceladaVenda() com os MESMOS termos já
                // salvos (vendas.parcelamento_*, gravados quando o plano
                // local foi gerado) — nunca pede pra digitar os números de
                // novo. finGerarReceitaVendaAssinatura() (gatilho automático
                // de quando a venda assina) nunca roda nesse caso — seu
                // próprio guard já desiste assim que vê o plano local já
                // existente, é exatamente essa lacuna que este botão cobre.
                // 29/11/2026 — núcleo único em asaasConverterParcelamentoLocalVenda()
                // (includes/financeiro.php), também usado na geração automática.
                // 30/11/2026, venda #127 — "recriar parcelamento e criar no Asaas":
                // quando a venda ficou sem parcela nenhuma, o formulário manda
                // qtd/valor/1ª data (pra ajustar antes de gerar de novo).
                // 01/01/2027, "prévia das cobranças antes de gerar no Asaas" —
                // só gera depois de abrir a prévia e marcar "conferi".
                $erroRefazer = '';
                $overrideAsaas = isset($_POST['refazer_qtd']) ? ['qtd' => (int)$_POST['refazer_qtd'],
                    'valor' => valorMonetario((string)($_POST['refazer_valor'] ?? '')) ?? 0.0, 'data' => (string)($_POST['refazer_data'] ?? '')] : null;
                if (($_POST['previa_conferida'] ?? '') !== '1') {
                    $erroRefazer = 'Abra a prévia, confira as cobranças e marque "Conferi" antes de gerar no Asaas.';
                } else {
                    $prevCheck = asaasPreviaCobrancaVenda((int)$id, $overrideAsaas);
                    if (!$prevCheck['ok']) $erroRefazer = $prevCheck['erro'];
                    elseif ($prevCheck['bloqueios']) $erroRefazer = 'Não gerado: ' . implode(' ', $prevCheck['bloqueios']);
                }
                if ($erroRefazer === '' && isset($_POST['refazer_qtd'])) {
                    $rqQtd = (int)$_POST['refazer_qtd'];
                    $rqValor = valorMonetario((string)($_POST['refazer_valor'] ?? '')) ?? 0.0;
                    $rqData = (string)($_POST['refazer_data'] ?? '');
                    if ($rqQtd < 1 || $rqValor <= 0) $erroRefazer = 'Informe o número de parcelas e o valor de cada uma.';
                    elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $rqData) || $rqData < date('Y-m-d')) $erroRefazer = 'O vencimento da 1ª parcela precisa ser hoje ou depois — o Asaas não aceita data no passado.';
                    else salvarParcelamentoTermosVenda((int)$id, $rqValor, $rqQtd, $rqData, 'mensal');
                }
                $rConv = $erroRefazer !== '' ? ['ok' => false, 'erro' => $erroRefazer, 'existentes' => false]
                    : asaasConverterParcelamentoLocalVenda((int)$id, ($_POST['forcar_asaas'] ?? '') === '1');
                if ($rConv['ok']) {
                    $sucesso = "Cobrança parcelada criada no Asaas — {$rConv['criadas']} parcela(s). A entrada continua como lançamento local, intocada.";
                } else {
                    $erro = $rConv['erro'];
                    if ($rConv['existentes']) $avisoAsaasExistente = true;
                }
                // 30/11/2026, "como podemos verificar se gerou" — todo clique
                // fica na Auditoria, com o resultado ou o erro do Asaas.
                auditoriaRegistrar($rConv['ok'] ? 'asaas_cobranca_manual' : 'asaas_cobranca_manual_falhou',
                    (int)$_SESSION['admin_id'], (string)($_SESSION['admin_nome'] ?? ''), 'venda', (int)$id,
                    $rConv['ok'] ? "{$rConv['criadas']} parcela(s) criada(s) no Asaas." : mb_substr((string)$rConv['erro'], 0, 400));
            } elseif ($acao === 'previa_asaas') {
                // 01/01/2027 — só leitura: monta a prévia (modal) do que vai pro Asaas.
                $overrideAsaas = isset($_POST['refazer_qtd']) ? ['qtd' => (int)$_POST['refazer_qtd'],
                    'valor' => valorMonetario((string)($_POST['refazer_valor'] ?? '')) ?? 0.0, 'data' => (string)($_POST['refazer_data'] ?? '')] : null;
                $previaAsaas = asaasPreviaCobrancaVenda((int)$id, $overrideAsaas);
                $previaAsaasOverride = $overrideAsaas;
                if (!$previaAsaas['ok']) { $erro = $previaAsaas['erro']; $previaAsaas = null; }
            } elseif ($acao === 'conferir_asaas') {
                // 30/11/2026, "como podemos verificar se gerou" — só leitura
                // no Asaas: mostra as cobranças que existem lá pro comprador.
                $conferenciaAsaas = asaasConferirCobrancasVenda((int)$id);
                if (!$conferenciaAsaas['ok']) $erro = $conferenciaAsaas['erro'];
            } elseif ($acao === 'sincronizar_parcelas_asaas') {
                // 29/11/2026, "sincronizar as parcelas" — puxa na hora o status
                // (pago/atrasado) das parcelas desta venda no Asaas; o cron
                // faz o mesmo sozinho a cada 30 min. Só leitura do Asaas.
                $faltavam = asaasCompletarParcelasVenda((int)$id);
                $rs = asaasSincronizarPendentes(100, (int)$id);
                $conciliadas = finConciliarEntradaComAsaas((int)$id);
                $duplicadasSumiram = asaasTirarParcelasLocaisDuplicadas((int)$id);
                if ($rs['ok']) $sucesso = "Parcelas sincronizadas com o Asaas — {$rs['atualizados']} conferida(s)."
                    . ($faltavam ? " {$faltavam} parcela(s) que estavam no Asaas e faltavam aqui foram trazidas." : '')
                    . ($conciliadas ? " {$conciliadas} entrada(s) repetida(s) conciliada(s) com o Pix do Asaas." : '')
                    . ($duplicadasSumiram ? " {$duplicadasSumiram} parcela(s) repetida(s) que estavam só no sistema foram canceladas." : '');
                else $erro = $rs['erro'];
            } elseif ($acao === 'cancelar_parcelamento') {
                // 02/10/2026, achado real: "contrato foi gerado mas não
                // assinado, precisa fazer alteração no parcelamento de 36
                // pra 35" — até aqui não existia jeito de corrigir: cancelar
                // lançamento um a um em Financeiro nunca destravava o
                // formulário de gerar outro plano (finGerarPlanoParcelamentoVenda()
                // contava QUALQUER linha, até cancelada). Este botão cancela
                // de uma vez os lançamentos PENDENTES da venda (nunca mexe em
                // já pago — finCancelarLancamentosPendentesVenda() já é essa
                // mesma função usada na devolução de veículo vendido) e, com
                // finContarLancamentosAtivosVenda() agora ignorando cancelado,
                // o formulário de "Gerar plano de parcelamento" reaparece
                // sozinho na recarga — sem mexer na etapa da venda, que
                // continua intacta (nunca dispara mudarEtapaVenda()).
                $rCancel = finCancelarLancamentosPendentesVenda($id);
                if ($rCancel['canceladas'] > 0) {
                    $sucesso = "Parcelamento atual cancelado ({$rCancel['canceladas']} lançamento(s)) — já pode gerar outro abaixo.";
                    if ($rCancel['asaas_falhas'] > 0) {
                        $sucesso .= " ⚠️ {$rCancel['asaas_falhas']} cobrança(s) o Asaas não deixou cancelar — continuam abertas, cancele no painel do Asaas (a administração foi avisada).";
                    }
                } else {
                    $erro = 'Nenhum lançamento pendente pra cancelar (já pago fica intocado).';
                }
            } elseif ($acao === 'gerar_contrato') {
                if (!$v['oportunidade_id']) {
                    $erro = 'Vincule um veículo da frota a esta negociação antes de gerar o contrato.';
                } else {
                    $resultadoContrato = gerarEEnviarContratoVenda($id, (int)$_SESSION['admin_id']);
                    if ($resultadoContrato['ok']) {
                        $sucesso = 'Contrato gerado e enviado pra assinatura.' . ($resultadoContrato['aviso'] ? ' ⚠️ ' . $resultadoContrato['aviso'] : '');
                    } else {
                        $erro = $resultadoContrato['erro'];
                    }
                }
            } elseif ($acao === 'gerar_contrato_preview') {
                // 19/09/2026, "espelhar compra... analisar contrato antes
                // enviar" — mesmo espírito de gerarContratoCompraPreview():
                // gera o PDF SÓ pra conferir os dados mesclados antes do
                // comprador já ter recebido o link de assinatura de verdade.
                if (!$v['oportunidade_id']) {
                    $erro = 'Vincule um veículo da frota a esta negociação antes de gerar o contrato.';
                } else {
                    $resultadoPreview = gerarContratoVendaPreview($id, (int)$_SESSION['admin_id']);
                    if ($resultadoPreview['ok']) {
                        $sucesso = 'Rascunho do contrato gerado — confira os dados antes de enviar pra assinatura.';
                    } else {
                        $erro = $resultadoPreview['erro'];
                    }
                }
            } elseif ($acao === 'excluir_contrato_preview') {
                $resultadoExclusao = excluirContratoPreview((int)($_POST['contrato_id'] ?? 0));
                if ($resultadoExclusao['ok']) {
                    $sucesso = 'Rascunho do contrato excluído.';
                } else {
                    $erro = $resultadoExclusao['erro'];
                }
            } elseif ($acao === 'reenviar_link_assinatura_meta') {
                $resultadoReenvioLink = reenviarLinkAssinaturaContratoMeta((int)($_POST['contrato_id'] ?? 0));
                if ($resultadoReenvioLink['ok']) {
                    $sucesso = 'Link de assinatura reenviado pelo WhatsApp oficial da Meta.';
                } else {
                    $erro = $resultadoReenvioLink['erro'];
                }
            } elseif ($acao === 'reenviar_aviso_contrato_meta') {
                $resultadoReenvio = reenviarAvisoAssinaturaContratoMeta((int)($_POST['contrato_id'] ?? 0));
                if ($resultadoReenvio['ok']) {
                    $sucesso = 'Aviso reenviado pelo WhatsApp oficial da Meta.';
                } else {
                    $erro = $resultadoReenvio['erro'];
                }
            } elseif ($acao === 'sincronizar_contrato_zapsign') {
                // 06/10/2026 — achado real: consultor assinou de verdade
                // (ZapSign mostrando "2/4"), mas a tela continuava "0/4"
                // porque só a ZapSign (webhook) ou o cron de 30min
                // (cron/zapsign_sync.php) atualizavam o status — nunca a
                // própria tela, que só lê o que já está no banco. Botão
                // "🔄 Atualizar status" chama a MESMA função do webhook/
                // cron, sob demanda, pra não precisar esperar.
                zapsignSincronizarContrato((int)($_POST['contrato_id'] ?? 0));
                $sucesso = 'Status do contrato atualizado com a ZapSign.';
            } elseif ($acao === 'enviar_link_documentos_venda') {
                // 19/09/2026, "espelhar compra - subir os documentos
                // preencher tudo ter link igual de compra" — mesmo padrão
                // de admin/oportunidade.php (ação enviar_link_documentos),
                // mas pela instância DEDICADA de vendas (zapiCredenciaisVendas()),
                // nunca pela principal, e link pro wizard próprio do
                // comprador (public/documentos_venda.php).
                if (!$v['oportunidade_id']) {
                    $erro = 'Vincule um veículo da frota antes de mandar o link de documentos.';
                } else {
                    $tokenDoc = getOuCriarTokenDocumentosVenda($id);
                    if (!$tokenDoc) {
                        $erro = 'Não foi possível gerar o link — vincule um veículo da frota primeiro.';
                    } else {
                        $baseUrl = getConfig('app_base_url') ?: (($_SERVER['HTTPS'] ?? '') === 'on' ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'];
                        $link = rtrim($baseUrl, '/') . '/public/documentos_venda.php?token=' . $tokenDoc;
                        $msg = "Olá! Pra continuar a " . ($ehLocacao ? "locação" : "compra") . " do veículo, preencha seus dados e envie os documentos por aqui:\n{$link}";

                        $enviado = marcaLogoConfigurada()
                            ? zapiEnviarImagem($v['comprador_telefone'], rtrim($baseUrl, '/') . '/public/assets/logo.png', $msg, zapiCredenciaisVendas())
                            : zapiEnviarTexto($v['comprador_telefone'], $msg, zapiCredenciaisVendas());

                        if ($enviado) {
                            $sucesso = 'Link enviado por WhatsApp.';
                        } else {
                            // 21/10/2026, achado real: mensagem genérica
                            // nunca dizia POR QUE falhou — achado real do
                            // usuário já com a Evolution de vendas
                            // configurada e o envio ainda assim falhando,
                            // sem nenhuma pista do motivo real.
                            // whatsappDetalheUltimoErro() já existe desde a
                            // correção do envio de áudio, só não tinha sido
                            // aplicada aqui.
                            $erro = "Não deu pra enviar por WhatsApp (confira as credenciais da instância de vendas em Configurações). Link: {$link}" . whatsappDetalheUltimoErro();
                        }

                        // Cópia por e-mail, mesmo padrão do lado de compra —
                        // canal independente, nunca troca com o WhatsApp acima.
                        if (!empty($v['comprador_email'])) {
                            $corpoEmail = "<p>Olá, " . e($v['comprador_nome'] ?: '') . "!</p>"
                                . "<p>Pra continuar a " . ($ehLocacao ? "locação" : "compra") . " do veículo, preencha seus dados e envie os documentos pelo link abaixo:</p>"
                                . emailBotao('Enviar documentos', $link)
                                . "<p style=\"font-size:12.5px;color:#6b7280\">Se o botão não funcionar, copie e cole este link no navegador:<br>"
                                . "<a href=\"" . e($link) . "\" style=\"color:#2f6fed\">" . e($link) . "</a></p>";
                            enviarEmail($v['comprador_email'], 'Fastcar — envio de documentos', emailLayout($corpoEmail), $v['comprador_nome'] ?: '');
                        }
                    }
                }
            } elseif ($acao === 'upload_documento_staff_venda') {
                $tipoDoc = (string)($_POST['tipo_documento'] ?? '');
                if (!isset(TIPOS_DOCUMENTOS_COMPRADOR[$tipoDoc]) && !isset(TIPOS_DOCUMENTOS_VENDA_EXTRA[$tipoDoc])) {
                    $erro = 'Tipo de documento inválido.';
                } elseif (empty($_FILES['arquivo']) || ($_FILES['arquivo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                    $erro = 'Selecione um arquivo pra enviar.';
                } elseif (!$v['oportunidade_id']) {
                    $erro = 'Vincule um veículo da frota antes de anexar documentos.';
                } else {
                    $docJaTinha = documentoVendaJaEnviado($id, $tipoDoc);
                    $resultado = salvarUploadDocumentoVenda($id, $tipoDoc, $_FILES['arquivo'], false);
                    if ($resultado['ok']) {
                        $sucesso = $docJaTinha ? 'Documento substituído.' : 'Documento anexado.';
                        $labelDocAnexado = (TIPOS_DOCUMENTOS_COMPRADOR + TIPOS_DOCUMENTOS_VENDA_EXTRA)[$tipoDoc] ?? $tipoDoc;
                        auditoriaRegistrar('documento_anexado', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'venda', $id,
                            "Documento \"{$labelDocAnexado}\" " . ($docJaTinha ? 'substituído' : 'anexado') . ' manualmente'
                            . ($v['etapa'] === 'vendido' ? ' (venda concluída)' : '') . ($destravarAtivo ? " (liberado com senha de {$destravarAtivo['por']})" : '') . '.');
                        // Mesma extração por IA e mesma proteção contra
                        // documento no slot errado do lado de compra (ver
                        // admin/oportunidade.php, ação upload_documento_staff).
                        $docSalvo = listarDocumentosVenda($id)[$tipoDoc] ?? null;
                        // Termo de retirada é assinado à mão — sem extração por IA.
                        $arquivoLido = ($docSalvo && isset(TIPOS_DOCUMENTOS_COMPRADOR[$tipoDoc])) ? lerConteudoArquivoDocumento($docSalvo['drive_file_id'] ?: null, $docSalvo['arquivo_url'] ?: null) : null;
                        if ($arquivoLido) {
                            $dadosExtraidos = extrairDadosDocumentoComIA($tipoDoc, $arquivoLido);
                            if ($dadosExtraidos && !$dadosExtraidos['_documento_correto']) {
                                $tipoPercebido = $dadosExtraidos['_tipo_real_se_diferente'] ?: 'outro tipo de documento';
                                $sucesso = '';
                                $erro = 'Anexado, mas esse arquivo não parece ser ' . (TIPOS_DOCUMENTOS_COMPRADOR[$tipoDoc] ?? $tipoDoc)
                                    . ' — parece ser ' . $tipoPercebido . '. Confira e anexe o arquivo certo (os dados não foram preenchidos automaticamente).';
                            } elseif ($dadosExtraidos) {
                                aplicarDadosExtraidosDocumentoVenda($id, $dadosExtraidos);
                            }
                        }
                    } else {
                        $erro = $resultado['erro'] ?? 'Falha ao anexar documento.';
                    }
                }
            } elseif ($acao === 'excluir_documento_staff_venda') {
                $tipoDocExcluir = (string)($_POST['tipo_documento'] ?? '');
                $rEx = excluirUploadDocumentoVenda($id, $tipoDocExcluir);
                if ($rEx['ok']) {
                    $labelEx = (TIPOS_DOCUMENTOS_COMPRADOR + TIPOS_DOCUMENTOS_VENDA_EXTRA)[$tipoDocExcluir] ?? $tipoDocExcluir;
                    auditoriaRegistrar('documento_excluido', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'venda', $id, "Documento \"{$labelEx}\" removido (anexo errado).");
                    $sucesso = 'Documento removido — pode anexar o arquivo certo agora.';
                } else {
                    $erro = $rEx['erro'];
                }
            } elseif ($acao === 'preencher_pelos_documentos') {
                $rp = preencherCompradorPelosDocumentos($id);
                if (!$rp['ok']) {
                    $erro = $rp['erro'];
                } else {
                    $sucesso = $rp['preenchidos']
                        ? '✅ Preenchido a partir dos documentos: ' . implode(', ', $rp['preenchidos']) . '. Confira no card "Dados do comprador".'
                        : 'Documentos lidos — nada novo pra preencher (os campos já estavam preenchidos ou o documento não trazia o dado).';
                    if ($rp['avisos']) $sucesso .= ' ⚠️ ' . implode('; ', $rp['avisos']) . '.';
                }
            } elseif ($acao === 'ler_contrato_importado') {
                // 05/11/2026 — venda migrada da ZapSign sem dados do comprador:
                // lê o contrato com IA (pessoa + negociação), fill-if-empty.
                @set_time_limit(120);
                $lc = lerContratoImportadoVendaIA($id);
                if (!$lc['ok']) {
                    $erro = $lc['erro'];
                } elseif ($lc['tipo_contrato'] === 'compra') {
                    $_SESSION['venda_leitura_contrato'][$id] = $lc;
                    $erro = '⚠️ Esse contrato é a COMPRA do veículo (' . ($lc['parte']['nome'] ?: 'vendedor') . ' vendeu pra Fastcar), não uma venda — '
                        . 'por isso não tem comprador. Veja a opção "Mover pra compra" no card "Dados do comprador".';
                } else {
                    $pre = aplicarLeituraContratoNaVenda($id, $lc, (int)$_SESSION['admin_id']);
                    auditoriaRegistrar('venda_lida_contrato_ia', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'venda', $id,
                        $pre ? 'Preenchido: ' . implode(', ', $pre) : 'Nada novo.');
                    $sucesso = $pre
                        ? '✅ Lido do contrato: ' . implode(', ', $pre) . '. Confira os dados abaixo.'
                        : 'Contrato lido — nada novo pra preencher (campos já preenchidos ou o contrato não trazia o dado).';
                }
            } elseif ($acao === 'mover_contrato_compra') {
                $lc = $_SESSION['venda_leitura_contrato'][$id] ?? contratoCompraDetectadoNaVenda($id);
                if (($_SESSION['admin_perfil'] ?? '') !== 'super_admin') {
                    http_response_code(403);
                    $erro = 'Só o super admin pode mover o contrato.';
                } elseif (!$lc || empty($lc['contrato_id'])) {
                    $erro = 'Leia o contrato de novo antes de mover.';
                } else {
                    $rm = moverContratoVendaParaCompra($id, (int)$lc['contrato_id'], $lc, !empty($_POST['cancelar_venda']), (int)$_SESSION['admin_id']);
                    if (!$rm['ok']) {
                        $erro = $rm['erro'];
                    } else {
                        unset($_SESSION['venda_leitura_contrato'][$id]);
                        auditoriaRegistrar('contrato_movido_para_compra', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'venda', $id,
                            'Contrato #' . (int)$lc['contrato_id'] . ' → compra (oportunidade #' . $rm['oportunidade_id'] . ')' . ($rm['cancelou'] ? '; venda cancelada' : ''));
                        $sucesso = '✅ Contrato movido pra compra do veículo (oportunidade #' . $rm['oportunidade_id'] . ')'
                            . ($rm['preenchidos'] ? ' — preenchido: ' . implode(', ', $rm['preenchidos']) : '')
                            . ($rm['cancelou'] ? '. Esta venda foi cancelada (importada por engano).'
                                : '. Agora suba o contrato de VENDA e preencha o comprador (pra quem o carro foi vendido) logo abaixo.');
                    }
                }
            } elseif ($acao === 'aproveitar_docs_venda_anterior') {
                // 08/12/2026, troca de veículo: aproveita CNH/RG e comprovante
                // da venda anterior do mesmo cliente (mesmo arquivo, sem re-upload).
                $ra = aproveitarDocumentosVendaAnterior($id, (int)($_POST['origem_venda_id'] ?? 0));
                if (!$ra['ok']) {
                    $erro = '♻️ ' . $ra['erro'];
                } elseif (!$ra['copiados'] && !$ra['dados']) {
                    $sucesso = '♻️ Nada a aproveitar — os documentos e dados desta venda já estão preenchidos.';
                } else {
                    $sucesso = '♻️ Aproveitado da venda #' . (int)$_POST['origem_venda_id'] . ': '
                        . ($ra['copiados'] ? implode(' e ', array_map(fn($r) => trim(strtok($r, '(')), $ra['copiados'])) : 'nenhum documento novo')
                        . ($ra['dados'] ? ' — dados do comprador completados (' . implode(', ', $ra['dados']) . ')' : '') . '.';
                    try {
                        $db->prepare("INSERT INTO venda_historico (venda_id, etapa_anterior, etapa_nova, responsavel_id, observacao) VALUES (?, ?, ?, ?, ?)")
                           ->execute([$id, $v['etapa'], $v['etapa'], $_SESSION['admin_id'] ?? null,
                               'Documentos/dados do comprador aproveitados da venda #' . (int)$_POST['origem_venda_id'] . '.']);
                    } catch (Throwable $e) {}
                }
            } elseif ($acao === 'puxar_docs_crm_antigo') {
                // 05/11/2026, "botão pra puxar documentos da venda do antigo CRM".
                @set_time_limit(180);
                $rc = crmAntigoPuxarDocumentosVenda($id);
                if (!$rc['ok']) {
                    $erro = '📥 ' . $rc['erro'];
                } elseif ($rc['baixados']) {
                    $nomesDoc = array_map(fn($t) => TIPOS_DOCUMENTOS_COMPRADOR[$t] ?? TIPOS_DOCUMENTOS_VENDA_CONTRATO[$t] ?? crmAntigoRotuloDocumento($t), $rc['baixados']);
                    $sucesso = '📥 ' . count($rc['baixados']) . ' documento(s) trazido(s) do CRM antigo (venda de ' . $rc['venda_antiga'] . '): '
                        . implode('; ', array_map(fn($n) => preg_replace('/ \(.*$/', '', $n), $nomesDoc)) . '.'
                        . ($rc['pulados'] ? ' Já existiam/pulados: ' . count($rc['pulados']) . '.' : '');
                } else {
                    $sucesso = '📥 Achei a venda no CRM antigo (' . $rc['venda_antiga'] . '), mas não tinha documento novo — os que existem lá já estão aqui.';
                }
            } elseif ($acao === 'confirmar_documento_staff_venda') {
                // "Aceite em nome do comprador" — mesmo espírito de
                // admin/oportunidade.php (ação confirmar_documento_staff):
                // quando o comprador não usa o wizard, o vendedor confirma
                // por ele; nunca reescreve os campos, só marca "já revisei".
                $tipoDocConfirmar = (string)($_POST['tipo_documento'] ?? '');
                if (!isset(TIPOS_DOCUMENTOS_COMPRADOR[$tipoDocConfirmar])) {
                    $erro = 'Tipo de documento inválido.';
                } else {
                    $db->prepare("
                        UPDATE venda_documentos SET dados_confirmados = 1, updated_at = datetime('now','localtime')
                        WHERE venda_id = ? AND tipo = ?
                    ")->execute([$id, $tipoDocConfirmar]);

                    $tiposComprador = array_keys(TIPOS_DOCUMENTOS_COMPRADOR);
                    $ph = implode(',', array_fill(0, count($tiposComprador), '?'));
                    $stmtPendentes = $db->prepare("
                        SELECT COUNT(*) FROM venda_documentos
                        WHERE venda_id = ? AND tipo IN ({$ph}) AND dados_confirmados = 0
                    ");
                    $stmtPendentes->execute([$id, ...$tiposComprador]);
                    if ((int)$stmtPendentes->fetchColumn() === 0) {
                        $db->prepare("UPDATE vendas SET documentos_confirmados_em = datetime('now','localtime') WHERE id = ?")->execute([$id]);
                    }

                    $sucesso = 'Documento confirmado em nome do comprador.';
                }
            } elseif ($acao === 'atualizar_proxima_acao') {
                // 05/11/2026, "leads estão sumindo" — este form regravava o
                // responsável junto com a próxima ação, sem histórico: dono
                // bloqueado/inativo não aparecia no select, o campo vinha
                // "sem responsável" e salvar só a próxima ação tirava o lead
                // da carteira. Agora: sem o campo, ou vazio vindo de quem não
                // vê tudo, mantém o dono atual; toda troca grava histórico.
                $respAtual = $v['responsavel_id'] !== null ? (int)$v['responsavel_id'] : null;
                $respPost = (string)($_POST['responsavel_id'] ?? '__ausente__');
                if ($respPost === '__ausente__') {
                    $respNovo = $respAtual;
                } elseif ($respPost === '') {
                    $respNovo = perfilVeTudo() ? null : $respAtual;
                } else {
                    $respNovo = (int)$respPost;
                    $existe = $db->prepare("SELECT 1 FROM usuarios WHERE id = ?");
                    $existe->execute([$respNovo]);
                    if (!$existe->fetchColumn()) $respNovo = $respAtual;
                }
                $db->prepare("
                    UPDATE vendas
                    SET responsavel_id = ?, proxima_acao = ?, proxima_acao_em = ?, updated_at = datetime('now','localtime')
                    WHERE id = ?
                ")->execute([
                    $respNovo,
                    clean((string)($_POST['proxima_acao'] ?? '')),
                    $_POST['proxima_acao_em'] !== '' ? str_replace('T', ' ', (string)$_POST['proxima_acao_em']) . ':00' : null,
                    $id,
                ]);
                if ($respNovo !== $respAtual) {
                    $nomeResp = static function (?int $uid) use ($db): string {
                        if (!$uid) return 'sem responsável';
                        $st = $db->prepare("SELECT nome FROM usuarios WHERE id = ?");
                        $st->execute([$uid]);
                        return (string)($st->fetchColumn() ?: "usuário #{$uid}");
                    };
                    $db->prepare("INSERT INTO venda_historico (venda_id, etapa_anterior, etapa_nova, responsavel_id, observacao) VALUES (?, ?, ?, ?, ?)")
                       ->execute([$id, $v['etapa'], $v['etapa'], (int)$_SESSION['admin_id'],
                           'Responsável alterado no card "Próxima ação" por ' . (string)$_SESSION['admin_nome'] . ': de ' . $nomeResp($respAtual) . ' pra ' . $nomeResp($respNovo) . '.']);
                }
                $sucesso = 'Próxima ação atualizada.';
            } elseif ($acao === 'garantia_decidir') {
                // 10/12/2026 — comprovante da manutenção obrigatória (mandado na
                // Ouvidoria): a equipe valida ou recusa a garantia de motor/câmbio.
                $avGarId = (int)($_POST['avaliacao_id'] ?? 0);
                $avGarChk = buscarAvaliacao($avGarId);
                $validarGar = ($_POST['decisao'] ?? '') === 'validar';
                if (!$avGarChk || (int)$avGarChk['venda_id'] !== (int)$id) {
                    $erro = 'Vistoria não encontrada nessa venda.';
                } else {
                    $rGar = veiculoGarantiaDecidir($avGarId, $validarGar, (int)$_SESSION['admin_id'], (string)($_POST['obs'] ?? ''));
                    if ($rGar['ok']) {
                        auditoriaRegistrar($validarGar ? 'garantia_validada' : 'garantia_recusada', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'venda', (int)$id,
                            'Vistoria #' . $avGarId . ($validarGar ? ' — garantia de motor/câmbio validada.' : ' — comprovante recusado: ' . trim((string)($_POST['obs'] ?? ''))));
                        $sucesso = $validarGar ? '✅ Garantia de motor e câmbio validada.' : '❌ Comprovante recusado — o cliente pode mandar outro pela Ouvidoria.';
                    } else {
                        $erro = $rGar['erro'];
                    }
                }
            } elseif ($acao === 'marcar_compareceu') {
                // 22/10/2026, "vim até local e cliente confirmar" —
                // confirmado via AskUserQuestion: botão manual do
                // vendedor, nunca inferido automaticamente de nenhum
                // sinal (WhatsApp, data resolvida pela IA etc). Sempre
                // disponível, independente de etapa/origem da negociação.
                $jaCompareceu = !empty($v['visita_compareceu_em']);
                $db->prepare("UPDATE vendas SET visita_compareceu_em = datetime('now','localtime'), updated_at = datetime('now','localtime') WHERE id = ?")->execute([$id]);
                if (!$jaCompareceu) notificarComparecimentoVenda($id, $_SESSION['admin_nome'] ?? null);
                $sucesso = 'Comparecimento registrado.';
            } elseif ($acao === 'desfazer_compareceu') {
                $db->prepare("UPDATE vendas SET visita_compareceu_em = NULL, updated_at = datetime('now','localtime') WHERE id = ?")->execute([$id]);
                $sucesso = 'Comparecimento desfeito.';
            } elseif ($acao === 'mudar_etapa') {
                $etapaNovaPost = (string)($_POST['etapa_nova'] ?? '');
                if (in_array($etapaNovaPost, ['contrato_enviado', 'vendido'], true) && !$v['oportunidade_id']) {
                    $erro = 'Vincule um veículo da frota a esta negociação antes de avançar pra essa etapa.';
                } elseif ($etapaNovaPost === 'vendido' && !$contratoVendaAssinado
                          && !(($_SESSION['admin_perfil'] ?? '') === 'super_admin' && !empty($_POST['confirmar_sem_contrato']))) {
                    // 30/10/2026, "Jean gerou venda sem contrato sem querer" — "Vendido"
                    // gera comissão e trava a negociação; só vira Vendido sozinho quando
                    // o contrato é assinado. À mão, só super admin confirmando contrato
                    // assinado fora do sistema (papel).
                    $erro = 'Só vira "Vendido" depois do contrato assinado (ZapSign marca sozinho). Contrato assinado em papel? Só o super admin, marcando a confirmação.';
                } else {
                    mudarEtapaVenda($id, $etapaNovaPost, (int)$_SESSION['admin_id'], clean((string)($_POST['observacao'] ?? '')));
                    $sucesso = 'Etapa atualizada.';
                }
            } elseif ($acao === 'requalificar_venda') {
                $rq = requalificarVendaPorValores($id, valorMonetario($_POST['entrada'] ?? null), valorMonetario($_POST['parcela'] ?? null), (int)$_SESSION['admin_id']);
                if (!$rq['ok']) {
                    $erro = $rq['erro'];
                } else {
                    $sucesso = 'Requalificado: ' . ($rq['qualificado'] ? ($rq['temperatura'] === 'quente' ? '🔥 lead QUENTE' : '🌱 qualificado (' . $rq['temperatura'] . ')') : '❌ abaixo da entrada mínima')
                        . ($rq['etapa_nova'] ? ' — etapa: ' . etapaVendaLabel($rq['etapa_nova']) : '') . '.';
                }
            } elseif ($acao === 'desfazer_vendido') {
                // 30/10/2026 — desfaz "Vendido" marcado por engano (sem contrato
                // assinado): volta pra negociação, apaga a data da venda e cancela
                // a comissão automática que nasceu nessa hora. Parcelas/entrada
                // continuam como estão. Só super admin.
                if (($_SESSION['admin_perfil'] ?? '') !== 'super_admin') {
                    $erro = 'Só o super admin pode desfazer uma venda.';
                } elseif ($v['etapa'] !== 'vendido') {
                    $erro = 'Essa negociação não está como Vendido.';
                } elseif ($contratoVendaAssinado) {
                    $erro = 'Essa venda tem contrato assinado — use "Registrar devolução do veículo".';
                } else {
                    $temEnviado = (bool)$db->query("SELECT 1 FROM contratos WHERE venda_id = " . (int)$id . " AND status IN ('enviado','visualizado')")->fetchColumn();
                    $voltaPara = $temEnviado ? 'contrato_enviado' : 'negociacao';
                    mudarEtapaVenda($id, $voltaPara, (int)$_SESSION['admin_id'], 'Desfeito: estava como Vendido por engano, sem contrato assinado.');
                    $db->prepare("UPDATE vendas SET data_venda = NULL WHERE id = ?")->execute([$id]);
                    $nCom = $db->prepare("UPDATE fin_lancamentos SET status = 'cancelado', observacoes = TRIM(COALESCE(observacoes,'') || ' [cancelado: venda desfeita, marcada como Vendido por engano]') WHERE venda_id = ? AND origem = 'comissao_venda' AND status != 'cancelado'");
                    $nCom->execute([$id]);
                    auditoriaRegistrar('venda_desfeita', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'venda', $id, 'Vendido desfeito (sem contrato assinado) → ' . $voltaPara);
                    $sucesso = 'Venda desfeita — voltou pra ' . etapaVendaLabel($voltaPara) . '.' . ($nCom->rowCount() ? ' A comissão automática foi cancelada no financeiro.' : '');
                }
            } elseif ($acao === 'reabrir_venda') {
                // 25/11/2026, "tem como reativar negociação" — ver reabrirVenda().
                $rR = reabrirVenda($id, (int)$_SESSION['admin_id']);
                if ($rR['ok']) {
                    auditoriaRegistrar('venda_reativada', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'venda', $id, 'Negociação reativada → ' . $rR['etapa']);
                    $sucesso = 'Negociação reativada — voltou pra ' . etapaVendaLabel($rR['etapa'], $v['tipo_contrato'] ?? 'venda') . '.'
                        . ($rR['parcelas_restauradas'] ? ' ' . $rR['parcelas_restauradas'] . ' lançamento(s) do financeiro voltaram pra pendente.' : '')
                        . ($rR['asaas_perdidas'] ? ' ' . $rR['asaas_perdidas'] . ' cobrança(s) do Asaas foram canceladas lá e precisam ser geradas de novo.' : '');
                } else {
                    $erro = $rR['erro'];
                }
            } elseif ($acao === 'subir_contrato_assinado') {
                // 31/10/2026 — contrato assinado fora do sistema (papel):
                // super admin sobe o arquivo e a venda passa a contar.
                if (($_SESSION['admin_perfil'] ?? '') !== 'super_admin') {
                    http_response_code(403);
                    $erro = 'Só o super admin pode subir contrato assinado fora do sistema.';
                } else {
                    $resCt = registrarContratoVendaAssinadoManual($id, $_FILES['arquivo_contrato'] ?? ['error' => UPLOAD_ERR_NO_FILE],
                        (string)($_POST['data_assinatura'] ?? ''), (int)$_SESSION['admin_id']);
                    if ($resCt['ok']) {
                        auditoriaRegistrar('contrato_venda_subido_manual', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'venda', $id,
                            'Contrato assinado fora do sistema enviado — assinado em ' . date('d/m/Y', strtotime((string)$_POST['data_assinatura'])));
                        $sucesso = '✅ Contrato assinado registrado — a venda agora conta como fechada (data do contrato: ' . date('d/m/Y', strtotime((string)$_POST['data_assinatura'])) . ').';
                    } else {
                        $erro = $resCt['erro'];
                    }
                }
            } elseif ($acao === 'concluir_por_contrato') {
                // 30/10/2026 (#127): contrato assinado mas negociação presa
                // fora de 'vendido' (ex: marcada sem perfil depois do envio).
                if (vendaConcluirPorContratoAssinado($id)) {
                    $sucesso = 'Venda concluída pelo contrato assinado — o veículo saiu do estoque.';
                } else {
                    $erro = 'Nada a concluir (sem contrato assinado, ou a negociação já está vendida/cancelada).';
                }
            } elseif ($acao === 'nao_qualificado') {
                // 24/10/2026 — "marcar cliente não qualificado rápido".
                $motivoNq = trim((string)($_POST['motivo'] ?? ''));
                $temContratoVivo = (bool)$db->query("SELECT 1 FROM contratos WHERE venda_id = " . (int)$id . " AND tipo = 'venda' AND status IN ('enviado','visualizado','assinado')")->fetchColumn();
                if ($motivoNq === '') {
                    $erro = 'Informe o motivo de não qualificado.';
                } elseif ($temContratoVivo) {
                    $erro = 'Essa negociação já tem contrato enviado/assinado — não dá pra marcar como não qualificado. Se desistiu, cancele a negociação.';
                } elseif (!in_array($v['etapa'], ETAPAS_VENDA_ATIVAS, true)) {
                    $erro = 'Essa negociação já está encerrada.';
                } else {
                    mudarEtapaVenda($id, 'sem_perfil', (int)$_SESSION['admin_id'], 'Não qualificado: ' . clean($motivoNq));
                    $sucesso = 'Lead marcado como não qualificado.';
                }
            } elseif ($acao === 'cancelar_venda' && $contratoVendaAssinado && !confirmarSenhaUsuarioLogado((string)($_POST['senha_confirmacao'] ?? ''))) {
                $erro = 'Senha incorreta — essa negociação tem contrato assinado, confirme com a sua senha pra cancelar.';
                auditoriaRegistrar('senha_confirmacao_falhou', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'venda', $id,
                    'Cancelar/devolver venda com contrato assinado');
            } elseif ($acao === 'cancelar_venda') {
                if ($contratoVendaAssinado) {
                    auditoriaRegistrar('contrato_assinado_cancelado', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'venda', $id,
                        ($v['etapa'] === 'vendido' ? 'Devolução' : 'Cancelamento') . ' com contrato assinado. Motivo: ' . clean((string)($_POST['motivo'] ?? '')));
                }
                // 19/09/2026, "cliente devolver veiculo agente vende para
                // outro" — a mesma ação/etapa ('cancelada') cobre cancelar
                // ANTES de vender e devolução DEPOIS de já vendido; captura
                // a etapa de origem antes da chamada só pra escolher a
                // mensagem certa (mudarEtapaVenda() já cancela os
                // lançamentos futuros nos dois casos, ver includes/vendas.php).
                $eraVendido = $v['etapa'] === 'vendido';
                mudarEtapaVenda($id, 'cancelada', (int)$_SESSION['admin_id'], clean((string)($_POST['motivo'] ?? '')));
                $sucesso = $eraVendido
                    ? 'Devolução registrada — veículo liberado pra uma nova venda. Parcelas futuras ainda pendentes foram canceladas no financeiro (o que já tinha sido pago continua como receita).'
                    : 'Negociação cancelada — veículo liberado pra uma nova tentativa de venda.';
                $rfc = $GLOBALS['venda_cancelamento_fin'] ?? null;
                if ($rfc && $rfc['asaas_canceladas'] > 0) $sucesso .= " {$rfc['asaas_canceladas']} cobrança(s) canceladas também no Asaas.";
                if ($rfc && $rfc['asaas_falhas'] > 0) $sucesso .= " ⚠️ {$rfc['asaas_falhas']} cobrança(s) o Asaas não deixou cancelar — continuam abertas, cancele no painel do Asaas (a administração foi avisada).";
            } elseif ($acao === 'criar_avaliacao') {
                // Checklist de vistoria (entrega ao comprador) — só faz
                // sentido depois do veículo vinculado (é o que dá
                // oportunidade_id, sempre obrigatório em veiculo_avaliacoes).
                // 08/10/2026, "só aparecer quando atribuir" — avaliador_id
                // virou OBRIGATÓRIO (nunca mais nasce "não atribuído
                // ainda"); nunca confia só no `required` do HTML.
                if (!$v['oportunidade_id']) {
                    $erro = 'Vincule um veículo da frota a esta negociação antes de criar a vistoria de entrega.';
                } else {
                    $novoAvaliadorId = (int)($_POST['avaliador_id'] ?? 0) ?: null;
                    if (!$novoAvaliadorId) {
                        $erro = 'Escolha um avaliador antes de criar a vistoria.';
                    } else {
                        $tipoVeiculoAvaliacao = ($_POST['tipo_veiculo'] ?? 'carro') === 'moto' ? 'moto' : 'carro';
                        $novaAvaliacaoId = criarAvaliacao((int)$v['oportunidade_id'], 'venda', $id, $novoAvaliadorId, (int)$_SESSION['admin_id'], $tipoVeiculoAvaliacao);
                        header('Location: /admin/avaliacao.php?id=' . $novaAvaliacaoId);
                        exit;
                    }
                }
            }
        } catch (Throwable $e) {
            $erro = $e->getMessage();
        }
        $stmtVenda->execute([$id]);
        $v = $stmtVenda->fetch();
    }
}

$stmtHist = $db->prepare("
    SELECT h.*, u.nome AS responsavel_nome
    FROM venda_historico h
    LEFT JOIN usuarios u ON u.id = h.responsavel_id
    WHERE h.venda_id = ?
    ORDER BY h.id DESC
");
$stmtHist->execute([$id]);
$historico = $stmtHist->fetchAll();

$stmtContratos = $db->prepare("SELECT * FROM contratos WHERE venda_id = ? ORDER BY id DESC");
$stmtContratos->execute([$id]);
$contratos = $stmtContratos->fetchAll();

$usuarios = listarUsuarios();
$avaliadoresDisponiveis = array_values(array_filter($usuarios, 'usuarioEhAvaliador'));
// 02/10/2026 — mesma mecânica do lado de compra: testemunha 1 é sempre o
// vendedor responsável atual, testemunha 2 é escolhida por negociação.
$respIdAtualVenda = $v['responsavel_id'] ? (int)$v['responsavel_id'] : null;
$responsavelAtualVenda = $respIdAtualVenda ? buscarUsuario($respIdAtualVenda) : null;
$testemunha2CandidatosVenda = listarUsuariosParaTestemunha($respIdAtualVenda);
$avaliacoesVeiculo = $v['oportunidade_id'] ? listarAvaliacoesDoVeiculo((int)$v['oportunidade_id']) : [];
$entradaPartes = listarEntradaPartesVenda($id);
$atrasada = $v['proxima_acao_em'] && $v['proxima_acao_em'] < date('Y-m-d H:i:s');
$percentualFipe = ($v['valor_fipe_referencia'] && $v['preco_venda'])
    ? round((float)$v['preco_venda'] / (float)$v['valor_fipe_referencia'] * 100, 2) : null;
?>
<!doctype html>
<html lang="pt-br">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Venda #<?= (int)$v['id'] ?> — Fastcar CRM</title>
<link rel="stylesheet" href="/admin/assets/style.css?v=<?= @filemtime(__DIR__ . '/assets/style.css') ?: 1 ?>">
<link rel="stylesheet" href="/admin/assets/mobile.css?v=<?= @filemtime(__DIR__ . '/assets/mobile.css') ?: 1 ?>">
<script src="/admin/assets/mobile.js?v=<?= @filemtime(__DIR__ . '/assets/mobile.js') ?: 1 ?>" defer></script>
<?php include __DIR__ . '/_pwa_head.php'; ?>
</head>
<body>
<?php include __DIR__ . '/_impersonando_banner.php'; ?>
<?php $tbTitulo = 'Venda #' . (int)$v['id'] . (!empty($v['comprador_nome']) ? ' — ' . $v['comprador_nome'] : ''); include __DIR__ . '/_topbar.php'; ?>

<main data-abas-ordem="👤 Comprador|🚗 Veículo|📝 Contrato|💳 Financeiro|📎 Documentos|📅 Andamento">
<?php if ($vendaTravada): ?><div class="aviso-travado" style="margin-bottom:12px;padding:12px 14px;border-radius:10px;background:var(--laranja-bg);border-left:4px solid var(--laranja)">🔒 <strong><?= $v['etapa'] === 'vendido' ? 'Venda concluída' : 'Contrato assinado' ?></strong> — os dados do contrato estão travados e não podem mais ser alterados. Ainda dá pra registrar devolução, gerar a cobrança no Asaas, subir fotos e anexar documento que falta. Pra corrigir, peça a senha do supervisor.</div><?php endif; ?>
<?php if ($vendaTravada || $destravarAtivo): include __DIR__ . '/_destravar_edicao.php'; endif; ?>
<?php if ($erro): ?><div class="alerta-erro"><?= e($erro) ?></div><?php endif; ?>
<?php if ($sucesso): ?><div class="alerta-sucesso"><?= e($sucesso) ?></div><?php endif; ?>

<?php if ($contratoVendaAssinado && !in_array($v['etapa'], ['vendido', 'cancelada'], true)): ?>
<div class="card" style="border-left:4px solid var(--laranja);background:var(--laranja-bg)">
    <strong>⚠️ Contrato assinado, mas a negociação não está como Vendida</strong>
    <p style="margin:6px 0"><small>Etapa atual: <?= e(etapaVendaLabel($v['etapa'])) ?>. Por isso o veículo continua no estoque. O sistema conclui sozinho em até 5 minutos — ou clique abaixo.</small></p>
    <?php if (($_SESSION['admin_perfil'] ?? '') !== 'supervisor'): ?>
    <form method="post" onsubmit="return confirmarAcao(this, 'Concluir a venda pelo contrato assinado? O veículo sai do estoque e o financeiro é lançado.');">
        <?= csrfField() ?><input type="hidden" name="acao" value="concluir_por_contrato">
        <button type="submit" style="margin:0">✅ Concluir venda (contrato assinado)</button>
    </form>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if (!$contratoVendaAssinado && $v['etapa'] !== 'cancelada' && $v['oportunidade_id'] && ($_SESSION['admin_perfil'] ?? '') === 'super_admin'): ?>
<div class="card" id="subir-contrato-venda" style="<?= $v['etapa'] === 'vendido' ? 'border-left:4px solid var(--vermelho);background:var(--vermelho-bg)' : '' ?>">
    <strong>📄 <?= $v['etapa'] === 'vendido' ? 'Vendida sem contrato assinado — não conta como venda' : 'Contrato assinado fora do sistema?' ?></strong>
    <p style="margin:6px 0"><small>Se o contrato foi assinado em papel (ou fora da ZapSign), suba o arquivo assinado aqui.
       A venda passa a contar como fechada na data da assinatura<?= $v['etapa'] === 'vendido' ? ', e o financeiro (entrada, parcelas e comissão) é lançado com essa data' : ', o veículo sai do estoque e o financeiro é lançado' ?>.</small></p>
    <form method="post" enctype="multipart/form-data" onsubmit="return confirmarAcao(this, 'Registrar este contrato como assinado? A venda passa a contar como fechada.');">
        <?= csrfField() ?><input type="hidden" name="acao" value="subir_contrato_assinado">
        <div class="grid-2">
            <div><label>Contrato assinado (PDF ou foto)</label><input type="file" name="arquivo_contrato" accept="application/pdf,image/*" required></div>
            <div><label>Data da assinatura</label><input type="date" name="data_assinatura" max="<?= date('Y-m-d') ?>" value="<?= e($v['data_venda'] ?: '') ?>" required></div>
        </div>
        <button type="submit" style="width:auto">📄 Subir contrato assinado</button>
    </form>
</div>
<?php endif; ?>

<?php if (($_GET['criado'] ?? '') === '1'): ?>
<?php
    // Resumo pós-cadastro do modal "Vender na Promissória"
    // (admin/vendas.php, 26/09/2026) — "gera resumo... já vem link pro
    // cliente conferir dados, mesma coisa do antigo": mesma disciplina de
    // sempre, nunca dispara o link sozinho, só deixa pronto pra copiar.
    $tokenDocResumoPromissoria = $v['oportunidade_id'] ? getOuCriarTokenDocumentosVenda($id) : null;
    $linkResumoPromissoria = $tokenDocResumoPromissoria
        ? rtrim(getConfig('app_base_url') ?: (($_SERVER['HTTPS'] ?? '') === 'on' ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'], '/')
            . '/public/documentos_venda.php?token=' . $tokenDocResumoPromissoria
        : null;
?>
<div class="alerta-sucesso" style="padding:16px;border-radius:8px;margin-bottom:1rem">
    <h3 style="margin:0 0 8px">✅ <?= $ehLocacao ? 'Locação registrada com sucesso!' : 'Venda registrada com sucesso!' ?></h3>
    <p style="margin:0 0 6px"><strong><?= $ehLocacao ? 'Locatário' : 'Comprador' ?>:</strong> <?= e($v['comprador_nome'] ?: '—') ?> · <?= e($v['comprador_telefone'] ?: '—') ?></p>
    <p style="margin:0 0 6px"><strong>Veículo:</strong> <?= e(trim($v['veiculo_marca'] . ' ' . $v['veiculo_modelo'] . ' ' . $v['veiculo_ano'])) ?: '—' ?></p>
    <?php if ($v['preco_venda']): ?>
        <p style="margin:0 0 6px"><strong>Preço de venda:</strong> R$ <?= number_format((float)$v['preco_venda'], 2, ',', '.') ?></p>
    <?php endif; ?>
    <?php if ($entradaPartes): ?>
        <p style="margin:0 0 6px"><strong>Entrada:</strong> R$ <?= number_format((float)($v['valor_pago_contratacao'] ?? 0), 2, ',', '.') ?>
           em <?= count($entradaPartes) ?> parte(s)
           (<?= e(implode(', ', array_map(fn($p) => 'R$ ' . number_format((float)$p['valor'], 2, ',', '.') . ' ' . (($p['forma'] ?? 'pix') === 'especie' ? 'em espécie' : 'no PIX'), $entradaPartes))) ?>)</p>
    <?php endif; ?>
    <?php if ($v['bem_troca_recebido']): ?>
        <p style="margin:0 0 6px"><strong>Bem recebido como parte da entrada:</strong> <?= e($v['bem_troca_nome'] ?: '—') ?><?= $v['bem_troca_valor'] ? ' (R$ ' . number_format((float)$v['bem_troca_valor'], 2, ',', '.') . ')' : '' ?></p>
    <?php endif; ?>
    <?php if ($linkResumoPromissoria): ?>
        <p style="margin:10px 0 0">
            <strong>Link pro comprador conferir os dados/documentos:</strong><br>
            <code style="font-size:12px;word-break:break-all"><?= e($linkResumoPromissoria) ?></code>
            <button type="button" class="btn-texto" onclick='copiarTexto(<?= json_encode($linkResumoPromissoria) ?>, this)'>📋 Copiar link</button>
        </p>
        <p style="margin:6px 0 0"><small>Ainda não foi enviado — copie e mande manualmente, ou use o botão "Enviar link por WhatsApp" no card "📎 Documentos do comprador" abaixo.</small></p>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="card">
    <h2>#<?= (int)$v['id'] ?> — <?= e(trim($v['veiculo_marca'] . ' ' . $v['veiculo_modelo'])) ?: '—' ?> <?= e((string)($v['veiculo_ano'] ?? '')) ?>
        <span class="badge"><?= e(etapaVendaLabel($v['etapa'], $v['tipo_contrato'] ?? 'venda')) ?></span>
        <?php if (($v['tipo_contrato'] ?? 'venda') === 'locacao'): ?><span class="badge badge-info">🔑 Locação</span><?php endif; ?>
        <?php if (vendaEhPosse($v)): ?><span class="badge badge-info">🤝 Transferência de Posse</span><?php endif; ?>
        <?php if ($atrasada): ?><span class="badge badge-atraso">⚠️ ação atrasada</span><?php endif; ?>
        <?php if ($v['temperatura_lead']): ?>
            <span class="badge" title="Leitura da IA sobre a prontidão de compra do lead">
                <?= ['quente' => '🔥 Quente', 'morno' => '🌤️ Morno', 'frio' => '❄️ Frio'][$v['temperatura_lead']] ?? '' ?>
            </span>
        <?php endif; ?>
    </h2>
    <div class="grid-2">
        <div>
            <p><strong>Placa / RENAVAM / Chassi:</strong> <?= e($v['veiculo_placa'] ?: '—') ?> / <?= e($v['veiculo_renavam'] ?: '—') ?> / <?= e($v['veiculo_chassi'] ?: '—') ?></p>
            <p><strong>Comprado originalmente de:</strong> <?= e($v['vendedor_original_nome'] ?: '—') ?></p>
            <p><strong>Financiamento em aberto:</strong> <?= e($v['banco_financiamento'] ?: '—') ?>
               <?= $v['saldo_financiamento_atual'] !== null ? ' · saldo R$ ' . number_format((float)$v['saldo_financiamento_atual'], 2, ',', '.') : '' ?></p>
        </div>
        <div>
            <p><strong>Comprador:</strong> <?= e($v['comprador_nome'] ?: 'ainda não preenchido') ?></p>
            <p><strong>Preço de venda:</strong> <?= $v['preco_venda'] !== null ? 'R$ ' . number_format((float)$v['preco_venda'], 2, ',', '.') : 'não definido' ?>
               <?php if ($percentualFipe !== null): ?> (<?= $percentualFipe ?>% da FIPE)<?php endif; ?></p>
            <p><strong>Data da venda:</strong> <?= $v['data_venda'] ? date('d/m/Y', strtotime($v['data_venda'])) : '—' ?></p>
            <?php if ($v['canal_origem']): ?>
                <?php
                    // 29/09/2026, CPL — mesmo enriquecimento de admin/oportunidade.php
                    // (campaign_name/ad_name de verdade quando já tem gasto sincronizado
                    // pra esse ad_id, senão cai no texto cru já salvo).
                    $origemNomesVenda = null;
                    if ($v['anuncio_origem']) {
                        $stmtOrigemNomesVenda = $db->prepare("SELECT campaign_name, ad_name FROM anuncio_gasto_diario WHERE ad_id = ? ORDER BY data DESC LIMIT 1");
                        $stmtOrigemNomesVenda->execute([$v['anuncio_origem']]);
                        $origemNomesVenda = $stmtOrigemNomesVenda->fetch();
                    }
                ?>
                <p><strong>Origem:</strong> <?= e($v['canal_origem']) ?>
                   <?php if ($origemNomesVenda): ?>
                       · <?= e($origemNomesVenda['campaign_name']) ?> › <?= e($origemNomesVenda['ad_name']) ?>
                   <?php else: ?>
                       <?= $v['campanha_origem'] ? ' · ' . e($v['campanha_origem']) : '' ?>
                   <?php endif; ?>
                </p>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if ($v['origem'] === 'whatsapp'): ?>
<div class="card" data-passo="1" data-aba="👤 Comprador">
    <h3>🤖 Lead qualificado por IA</h3>
    <p><small>Entrou sozinho pela instância de WhatsApp de vendas.
       <a href="/admin/vendas_inbox.php?telefone=<?= e($v['comprador_telefone']) ?>">Ver conversa no WhatsApp Vendas →</a></small></p>
    <?php if ($v['veiculo_interesse_texto']): ?><p><strong>O que procura:</strong> <?= e($v['veiculo_interesse_texto']) ?></p><?php endif; ?>
    <?php $labelUso = ['passeio' => 'Passeio', 'aplicativo' => 'Aplicativo (Uber/99/entrega)', 'utilitario' => 'Utilitário'][$v['tipo_uso_veiculo']] ?? null; ?>
    <?php if ($labelUso): ?><p><strong>Uso pretendido:</strong> <?= e($labelUso) ?></p><?php endif; ?>
    <?php if ($v['forma_pagamento_pretendida']): ?><p><strong>Forma de pagamento pretendida:</strong> <?= e($v['forma_pagamento_pretendida']) ?></p><?php endif; ?>
    <?php if ($v['valor_entrada_disponivel'] !== null || $v['valor_parcela_orcamento'] !== null): ?>
        <p><strong>Orçamento:</strong>
           <?= $v['valor_entrada_disponivel'] !== null ? 'entrada R$ ' . number_format((float)$v['valor_entrada_disponivel'], 2, ',', '.') : 'entrada não informada' ?>
           · <?= $v['valor_parcela_orcamento'] !== null ? 'parcela até R$ ' . number_format((float)$v['valor_parcela_orcamento'], 2, ',', '.') : 'parcela não informada' ?>
        </p>
    <?php endif; ?>
    <?php if ($v['urgencia']): ?><p><strong>Urgência:</strong> <?= e($v['urgencia']) ?></p><?php endif; ?>
    <?php if ($v['aceita_visitar_fastcar'] !== null): ?>
        <p><strong>Visita presencial:</strong>
           <?php if ((int)$v['aceita_visitar_fastcar'] === 1): ?>
               <span class="badge badge-ok">✅ Confirmou vir<?= $v['visita_dia_horario_texto'] ? ' — ' . e($v['visita_dia_horario_texto']) : '' ?><?= $v['visita_data_resolvida'] ? ' (' . date('d/m/Y', strtotime($v['visita_data_resolvida'])) . ')' : '' ?></span>
           <?php else: ?>
               <span class="badge badge-atraso">🚫 Recusou vir — fechar por telefone</span>
           <?php endif; ?>
        </p>
    <?php endif; ?>
    <?php if ($v['resumo_ia']): ?><p><strong>Resumo da IA:</strong><br><?= nl2br(e($v['resumo_ia'])) ?></p><?php endif; ?>
    <?php if ($v['etapa'] === 'sem_perfil'): ?>
        <p><span class="badge badge-atraso">⚪ Sem perfil de compra<?= $v['motivo_perda'] ? ': ' . e($v['motivo_perda']) : '' ?></span></p>
    <?php endif; ?>
    <?php if (!in_array($v['etapa'], ['vendido', 'cancelada'], true) && $_SESSION['admin_perfil'] !== 'supervisor'): ?>
    <details style="margin-top:10px"<?= $v['etapa'] === 'sem_perfil' ? ' open' : '' ?>>
        <summary class="btn" style="list-style:none;cursor:pointer;display:inline-block">🔄 Requalificar (corrigir entrada/parcela)</summary>
        <form method="post" style="margin-top:8px;max-width:520px">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="requalificar_venda">
            <p><small>Confirmou com o cliente os valores certos? Corrija aqui — o sistema refaz a conta do formulário
               (entrada mínima, 🔥 quente a partir de R$ 15 mil) e muda a etapa sozinho.</small></p>
            <div class="grid-2">
                <div><label>Entrada (R$)</label><input type="text" inputmode="decimal" name="entrada" required placeholder="Ex: 28.000" value="<?= $v['valor_entrada_disponivel'] !== null ? e(number_format((float)$v['valor_entrada_disponivel'], 2, ',', '.')) : '' ?>"></div>
                <div><label>Parcela que cabe (R$)</label><input type="text" inputmode="decimal" name="parcela" placeholder="Ex: 1.200" value="<?= $v['valor_parcela_orcamento'] !== null ? e(number_format((float)$v['valor_parcela_orcamento'], 2, ',', '.')) : '' ?>"></div>
            </div>
            <button type="submit">🔄 Requalificar</button>
        </form>
    </details>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="card" data-passo="1" data-aba="👤 Comprador">
    <h3>📍 Visita presencial</h3>
    <?php if ((int)$v['aceita_visitar_fastcar'] === 1 && $v['visita_dia_horario_texto']): ?>
        <p><span class="badge badge-info">📅 Agendada: <?= e($v['visita_dia_horario_texto']) ?><?= $v['visita_data_resolvida'] ? ' (' . date('d/m/Y', strtotime($v['visita_data_resolvida'])) . ')' : '' ?></span></p>
    <?php endif; ?>
    <?php if (!empty($v['lembrete_visita_pedido_em'])):
        $lvResp = (string)($v['lembrete_visita_resposta'] ?? ''); ?>
        <p><small>📲 Cliente pediu lembrete no WhatsApp (<?= e(date('d/m H:i', strtotime($v['lembrete_visita_pedido_em']))) ?>)
        <?php if (!empty($v['lembrete_visita_enviado_para'])): ?> · lembrete enviado pra visita de <?= e(date('d/m', strtotime($v['lembrete_visita_enviado_para']))) ?><?php endif; ?></small>
        <?php if ($lvResp === 'confirmou'): ?> <span class="badge badge-ok">✅ Confirmou pelo lembrete</span>
        <?php elseif ($lvResp === 'reagendar'): ?> <span class="badge badge-atraso">🔄 Pediu pra reagendar</span><?php endif; ?></p>
    <?php endif; ?>
    <?php if ($v['visita_compareceu_em']): ?>
        <p><span class="badge badge-ok">✅ Cliente compareceu em <?= date('d/m/Y H:i', strtotime($v['visita_compareceu_em'])) ?></span></p>
        <?php if ($_SESSION['admin_perfil'] !== 'supervisor'): ?>
        <form method="post" onsubmit="return confirmarAcao(this, 'Desfazer o registro de comparecimento?');">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="desfazer_compareceu">
            <button type="submit" class="secundario">↩️ Desfazer</button>
        </form>
        <?php endif; ?>
    <?php else: ?>
        <p><small>Marque assim que o cliente chegar de verdade na Fastcar — independente de ter confirmado
           antes por WhatsApp (nunca marcado automaticamente, sempre um clique deliberado seu).</small></p>
        <?php if ($_SESSION['admin_perfil'] !== 'supervisor'): ?>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="marcar_compareceu">
            <button type="submit">✅ Cliente compareceu</button>
        </form>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php if (!in_array($v['etapa'], ['vendido', 'cancelada', 'sem_perfil'], true)): ?>
<div class="card" data-passo="2" data-aba="🚗 Veículo">
    <?php if ($v['oportunidade_id'] && ($_SESSION['admin_perfil'] ?? '') === 'super_admin'): ?>
        <p style="margin:0 0 10px"><a class="btn" href="/admin/veiculo_historico.php?id=<?= (int)$v['oportunidade_id'] ?>">⚙️ Histórico do veículo</a>
           <small>— compra, vistorias, vendas anteriores e contratos deste carro</small></p>
    <?php endif; ?>
    <?php if (!$v['oportunidade_id']): ?>
        <h3>🔗 Vincular veículo da frota</h3>
        <p><small>Essa negociação ainda não tem um veículo confirmado — o sistema NUNCA vincula sozinho
           (mesma regra de "decisão crítica sempre humana" do resto do projeto), escolha manualmente entre os
           disponíveis agora.</small></p>
    <?php else: ?>
        <h3>🔄 Alterar veículo vinculado</h3>
        <p><small>Veículo atual: <strong><?= e(trim(($v['veiculo_marca'] ?? '') . ' ' . ($v['veiculo_modelo'] ?? ''))) ?> <?= e((string)($v['veiculo_ano'] ?? '')) ?></strong>.
           Trocar aqui cancela qualquer contrato já gerado/enviado pro veículo atual (nunca um já assinado) —
           gere um contrato novo abaixo depois de trocar.</small></p>
    <?php endif; ?>
    <?php $frotaDisponivel = listarFrotaDisponivelParaVenda(); ?>
    <?php if (!$frotaDisponivel): ?>
        <p>Nenhum <?= $v['oportunidade_id'] ? 'outro' : '' ?> veículo disponível na frota no momento.</p>
    <?php else: ?>
        <form method="post" <?= $v['oportunidade_id'] ? 'onsubmit="return confirmarAcao(this, \'Trocar o veículo desta negociação? Qualquer contrato já gerado/enviado pro veículo atual será cancelado.\');"' : '' ?>>
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="vincular_veiculo">
            <select name="oportunidade_id" required>
                <option value="">— escolha um veículo —</option>
                <?php foreach ($frotaDisponivel as $fv): ?>
                    <option value="<?= (int)$fv['oportunidade_id'] ?>">
                        <?= e(trim($fv['veiculo_marca'] . ' ' . $fv['veiculo_modelo'])) ?> <?= e((string)($fv['veiculo_ano'] ?? '')) ?>
                        <?= $fv['valor_referencia'] !== null ? ' — R$ ' . number_format((float)$fv['valor_referencia'], 2, ',', '.') : '' ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <button type="submit"<?= $v['oportunidade_id'] ? ' class="secundario"' : '' ?>><?= $v['oportunidade_id'] ? 'Selecionar outro veículo' : 'Vincular' ?></button>
        </form>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($v['oportunidade_id']): ?>
<div class="card" data-passo="2" data-aba="🚗 Veículo">
    <h3>📸 Fotos e vídeos pra revenda</h3>
    <p><small>Fica ligado ao VEÍCULO (não a esta negociação específica) — some depois de qualquer nova tentativa de
       venda do mesmo carro. A IA de vendas manda essas mídias sozinha pro comprador quando identifica interesse
       forte nesse veículo, antes mesmo do vínculo ser confirmado aqui.</small></p>
    <?php $midiasRevenda = listarMidiasRevenda((int)$v['oportunidade_id']); ?>
    <?php if ($midiasRevenda): ?>
        <div style="display:flex;flex-wrap:wrap;gap:12px;margin-bottom:14px">
            <?php foreach ($midiasRevenda as $m): ?>
                <div style="width:160px">
                    <?php if ($m['tipo'] === 'foto'): ?>
                        <a href="/admin/ver_midia_revenda.php?id=<?= (int)$m['id'] ?>" target="_blank">
                            <img src="/admin/ver_midia_revenda.php?id=<?= (int)$m['id'] ?>" loading="lazy" style="width:100%;height:120px;object-fit:cover;border-radius:8px">
                        </a>
                    <?php else: ?>
                        <video src="/admin/ver_midia_revenda.php?id=<?= (int)$m['id'] ?>" controls preload="metadata" style="width:100%;border-radius:8px"></video>
                    <?php endif; ?>
                    <?php if ($m['legenda']): ?><small><?= e($m['legenda']) ?></small><?php endif; ?>
                    <?php if ($_SESSION['admin_perfil'] !== 'supervisor'): ?>
                    <?php if ($m['tipo'] === 'foto'): ?>
                        <?php if (!empty($m['destaque'])): ?>
                            <span class="badge badge-ok" style="display:inline-block;margin-top:4px">⭐ Destaque (capa)</span>
                        <?php else: ?>
                            <form method="post" style="margin-top:4px">
                                <?= csrfField() ?>
                                <input type="hidden" name="acao" value="destaque_midia_revenda">
                                <input type="hidden" name="midia_id" value="<?= (int)$m['id'] ?>">
                                <button type="submit" class="secundario" style="margin-top:0;padding:3px 8px;font-size:11.5px">⭐ Usar como destaque</button>
                            </form>
                        <?php endif; ?>
                    <?php endif; ?>
                        <form method="post" onsubmit="return confirmarAcao(this, 'Remover essa mídia do catálogo?');" style="margin-top:4px">
                            <?= csrfField() ?>
                            <input type="hidden" name="acao" value="excluir_midia_revenda">
                            <input type="hidden" name="midia_id" value="<?= (int)$m['id'] ?>">
                            <button type="submit" class="perigo" style="margin-top:0;padding:3px 8px;font-size:11.5px">🗑️ Remover</button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <p><small>Nenhuma foto/vídeo cadastrado ainda pra esse veículo.</small></p>
    <?php endif; ?>
    <?php if ($_SESSION['admin_perfil'] !== 'supervisor'): ?>
        <form method="post" enctype="multipart/form-data" id="vd-form-upload-midias">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="upload_midia_revenda">
            <label>Fotos/vídeos (pode selecionar vários de uma vez — foto até 10MB, vídeo até 50MB cada, 80MB no total do envio)</label>
            <input type="file" id="vd-input-midias" name="midias[]" accept="image/*,video/*" multiple required>
            <small id="vd-tamanho-selecionado"></small>
            <label>Legenda (opcional — aplicada a todas as fotos/vídeos selecionados acima)</label>
            <input type="text" name="legenda" placeholder="Ex: Lateral direita, km atual 42.000">
            <button type="submit">Adicionar ao catálogo</button>
        </form>
        <script>
        // 28/09/2026 — mesmo aviso pré-envio de admin/veiculo_midias.php,
        // ver comentário lá pro racional completo (VEICULO_MIDIA_MAX_BYTES_LOTE).
        (function () {
            var TETO_MB = 80;
            var input = document.getElementById('vd-input-midias');
            var status = document.getElementById('vd-tamanho-selecionado');
            var form = document.getElementById('vd-form-upload-midias');
            if (!input || !status || !form) return;

            function somaMb() {
                var total = 0;
                for (var i = 0; i < input.files.length; i++) total += input.files[i].size;
                return total / 1024 / 1024;
            }

            input.addEventListener('change', function () {
                if (!input.files.length) { status.textContent = ''; return; }
                var mb = somaMb();
                status.textContent = input.files.length + ' arquivo(s) selecionado(s) — ' + mb.toFixed(1) + 'MB no total';
                status.style.color = mb > TETO_MB ? '#c2410c' : '';
                if (mb > TETO_MB) {
                    status.textContent += ' — passou do limite de ' + TETO_MB + 'MB, selecione menos arquivos';
                }
            });

            form.addEventListener('submit', function (e) {
                if (input.files.length && somaMb() > TETO_MB) {
                    e.preventDefault();
                    alert('Esse lote passa de ' + TETO_MB + 'MB no total. Selecione menos fotos/vídeos de uma vez (pode mandar em mais de um envio).');
                }
            });
        })();
        </script>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="card" data-passo="1" data-aba="👤 Comprador">
    <h3>👤 Dados do <?= $ehLocacao ? "locatário" : "comprador" ?></h3>
    <p><small>Alimenta a qualificação do COMPRADOR no contrato-mestre de venda (includes/contratos_pdf.php).</small></p>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="atualizar_comprador">
        <div class="grid-2">
            <div>
                <label>Nome completo</label>
                <input type="text" name="comprador_nome" value="<?= e($v['comprador_nome'] ?? '') ?>">
                <label>CPF/CNPJ</label>
                <input type="text" name="comprador_cpf" value="<?= e($v['comprador_cpf'] ?? '') ?>" placeholder="000.000.000-00">
                <label>RG</label>
                <input type="text" name="comprador_rg" value="<?= e($v['comprador_rg'] ?? '') ?>">
                <?php if (vendaExigeCnh($v)): $cnhOk = cnhNumeroPreenchido($v['comprador_cnh'] ?? ''); ?>
                <div style="margin:10px 0;padding:10px 12px;border:2px solid <?= $cnhOk ? 'var(--verde)' : 'var(--laranja)' ?>;border-radius:var(--raio);background:<?= $cnhOk ? 'var(--verde-bg)' : 'var(--laranja-bg)' ?>">
                    <label style="margin-top:0"><strong>🪪 Nº da CNH — obrigatório</strong> <?= $cnhOk ? '✅' : '⚠️ falta preencher' ?></label>
                    <input type="text" name="comprador_cnh" inputmode="numeric" value="<?= e($v['comprador_cnh'] ?? '') ?>" placeholder="Nº registro (11 números)">
                    <small style="display:block;margin-top:4px">Sem o número da CNH o contrato de venda não é gerado.</small>
                </div>
                <?php else: ?>
                <label>Nº da CNH (se tiver)</label>
                <input type="text" name="comprador_cnh" value="<?= e($v['comprador_cnh'] ?? '') ?>">
                <?php endif; ?>
                <label>Nacionalidade</label>
                <input type="text" name="comprador_nacionalidade" value="<?= e($v['comprador_nacionalidade'] ?: 'brasileiro(a)') ?>">
            </div>
            <div>
                <label>Estado civil</label>
                <input type="text" name="comprador_estado_civil" value="<?= e($v['comprador_estado_civil'] ?? '') ?>">
                <label>Profissão</label>
                <input type="text" name="comprador_profissao" value="<?= e($v['comprador_profissao'] ?? '') ?>">
                <label>Endereço completo</label>
                <input type="text" name="comprador_endereco" value="<?= e($v['comprador_endereco'] ?? '') ?>">
                <label>Telefone/WhatsApp</label>
                <input type="text" name="comprador_telefone" value="<?= e($v['comprador_telefone'] ?? '') ?>">
                <label>E-mail</label>
                <input type="email" name="comprador_email" value="<?= e($v['comprador_email'] ?? '') ?>">
            </div>
        </div>
        <button type="submit">Salvar dados do comprador</button>
    </form>
    <?php
        $temContratoArquivo = (bool)$db->query("SELECT 1 FROM contratos WHERE venda_id = " . (int)$id . " AND status != 'cancelado'
            AND (COALESCE(drive_file_id,'') != '' OR COALESCE(arquivo_url,'') != '' OR COALESCE(zapsign_doc_token,'') != '')")->fetchColumn();
        $leituraCompra = $_SESSION['venda_leitura_contrato'][$id] ?? contratoCompraDetectadoNaVenda($id);
    ?>
    <?php if ($temContratoArquivo && ($_SESSION['admin_perfil'] ?? '') !== 'supervisor'): ?>
        <form method="post" style="margin-top:12px" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='🤖 Lendo o contrato...';">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="ler_contrato_importado">
            <button type="submit" class="btn" style="width:auto">🤖 Ler contrato (comprador + negociação)</button>
            <small style="display:block;color:var(--texto-fraco)">A IA lê o contrato desta venda e completa só o que estiver vazio: dados do comprador, preço, entrada, parcelas e FIPE.</small>
        </form>
    <?php endif; ?>
    <?php if ($leituraCompra && !empty($leituraCompra['contrato_id'])): $lp = $leituraCompra['parte']; $ln = $leituraCompra['negociacao']; ?>
        <div class="alerta-info" style="margin-top:12px">
            <strong>Esse contrato é a COMPRA do veículo</strong> — <?= e(($lp['nome'] ?? '') ?: 'vendedor') ?><?= !empty($lp['cpf']) ? ' (CPF ' . e($lp['cpf']) . ')' : '' ?> vendeu pra Fastcar.
            <?php if (!empty($ln['valor_total'])): ?> Valor: R$ <?= number_format((float)$ln['valor_total'], 2, ',', '.') ?>.<?php endif; ?>
            <?php if (!empty($ln['saldo_financiamento'])): ?> Saldo do financiamento: R$ <?= number_format((float)$ln['saldo_financiamento'], 2, ',', '.') ?><?= !empty($ln['banco_financiamento']) ? ' (' . e($ln['banco_financiamento']) . ')' : '' ?>.<?php endif; ?>
            <?php if (($_SESSION['admin_perfil'] ?? '') === 'super_admin'): ?>
                <form method="post" style="margin-top:8px" onsubmit="return confirmarAcao(this, 'Mover este contrato pra compra do veículo?')">
                    <?= csrfField() ?>
                    <input type="hidden" name="acao" value="mover_contrato_compra">
                    <label style="display:flex;gap:6px;align-items:center;font-weight:normal"><input type="checkbox" name="cancelar_venda" value="1" style="width:auto"> Cancelar esta venda (o carro NÃO foi vendido — foi importada por engano)</label>
                    <button type="submit" class="btn" style="width:auto">🔁 Mover pra compra do veículo</button>
                    <small style="display:block">O contrato passa pra compra, os dados do vendedor e os valores completam o cadastro do carro (só o que estiver vazio).
                        Se o carro foi vendido de verdade, deixe a venda aberta e depois suba o contrato de venda em <a href="#subir-contrato-venda">📄 Contrato de venda</a> e preencha o comprador.</small>
                </form>
            <?php else: ?>
                <small style="display:block">Peça ao super admin pra mover o contrato pra compra.</small>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<?php if ($v['oportunidade_id']): ?>
<div class="card" data-passo="4" data-aba="📎 Documentos">
    <h3>📎 Documentos do comprador</h3>
    <p><small>Espelha o wizard de compra — mesmo rito (1 documento por vez, IA lê e pré-preenche, comprador revisa e
       confirma), mas só 2 etapas: CNH/RG e comprovante de endereço (comprador de revenda não tem financiamento
       ativo nem CRLV pra entregar).</small></p>

    <?php
        $tokenDocVendaAtual = getOuCriarTokenDocumentosVenda($id);
        $linkDocumentosVenda = $tokenDocVendaAtual
            ? rtrim(getConfig('app_base_url') ?: (($_SERVER['HTTPS'] ?? '') === 'on' ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'], '/')
                . '/public/documentos_venda.php?token=' . $tokenDocVendaAtual
            : null;
        $documentosVenda = listarDocumentosVenda($id);
    ?>

    <?php
        $temDocComprador = documentoVendaJaEnviado($id, 'cnh') || documentoVendaJaEnviado($id, 'comprovante_endereco');
    ?>
    <?php if ($temDocComprador && !$vendaTravada && ($_SESSION['admin_perfil'] ?? '') !== 'supervisor'): ?>
        <form method="post" style="margin:0 0 10px">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="preencher_pelos_documentos">
            <button type="submit" class="btn" style="width:auto">🤖 Preencher dados do comprador pelos documentos</button>
            <small style="display:block;color:var(--texto-fraco)">Lê a CNH/RG e o comprovante já enviados e completa nome, CPF, RG, CNH e endereço que estiverem vazios.</small>
        </form>
    <?php endif; ?>

    <?php
        $vendaAnteriorDocs = (!$vendaTravada && ($_SESSION['admin_perfil'] ?? '') !== 'supervisor')
            ? buscarVendaAnteriorComDocumentos($id) : null;
        $faltaDocComprador = !documentoVendaJaEnviado($id, 'cnh') || !documentoVendaJaEnviado($id, 'comprovante_endereco');
        $faltaDadoComprador = trim((string)$v['comprador_cpf']) === '' || trim((string)$v['comprador_endereco']) === ''
            || trim((string)$v['comprador_rg']) === '' || count(preg_split('/\s+/', trim((string)$v['comprador_nome']), -1, PREG_SPLIT_NO_EMPTY)) < 2;
        $anteriorTemDocs = $vendaAnteriorDocs && (int)$vendaAnteriorDocs['qtd_docs'] > 0;
    ?>
    <?php if ($vendaAnteriorDocs && (($faltaDocComprador && $anteriorTemDocs) || $faltaDadoComprador)): ?>
        <form method="post" style="margin:0 0 10px;padding:10px 12px;border:1px solid var(--borda);border-radius:var(--raio);background:var(--azul-claro)">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="aproveitar_docs_venda_anterior">
            <input type="hidden" name="origem_venda_id" value="<?= (int)$vendaAnteriorDocs['id'] ?>">
            <strong>♻️ Esse cliente já tem <?= $anteriorTemDocs ? 'documentos' : 'dados' ?> na venda #<?= (int)$vendaAnteriorDocs['id'] ?></strong>
            <small style="display:block;color:var(--texto-fraco);margin:2px 0 6px">
                <?= e(trim(($vendaAnteriorDocs['veiculo_marca'] ?? '') . ' ' . ($vendaAnteriorDocs['veiculo_modelo'] ?? '') . ' ' . ($vendaAnteriorDocs['veiculo_placa'] ?? ''))) ?>
                — <?= e(etapaVendaLabel($vendaAnteriorDocs['etapa'])) ?>.
                <?= $anteriorTemDocs ? 'Usa a mesma CNH/RG e comprovante de endereço (sem o cliente mandar de novo) e completa os dados vazios do comprador. Nunca substitui documento já anexado aqui.' : 'Completa os dados vazios do comprador (CPF, RG, CNH, endereço, e-mail, profissão…). Os documentos ele manda de novo pelo link, ou use "📥 Puxar documentos do CRM antigo".' ?>
            </small>
            <button type="submit" class="btn" style="width:auto;margin-top:0">♻️ Puxar <?= $anteriorTemDocs ? 'documentos e dados' : 'dados do cliente' ?> da venda #<?= (int)$vendaAnteriorDocs['id'] ?></button>
        </form>
    <?php endif; ?>

    <?php if (($_SESSION['admin_perfil'] ?? '') !== 'supervisor'): ?>
        <form method="post" style="margin:0 0 10px" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='📥 Buscando no CRM antigo...';">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="puxar_docs_crm_antigo">
            <button type="submit" class="btn" style="width:auto">📥 Puxar documentos do CRM antigo</button>
            <small style="display:block;color:var(--texto-fraco)">Acha essa venda no export do CRM antigo (pelo CPF/telefone/nome do comprador ou pela placa) e traz os documentos que faltam aqui. Nunca substitui documento já anexado.</small>
        </form>
    <?php endif; ?>

    <?php if ($v['documentos_confirmados_em']): ?>
        <div class="alerta-sucesso" style="padding:8px 12px;border-radius:6px;background:#e3f3e6;color:#2a7a3b;margin-bottom:10px">
            ✅ Dados e documentos confirmados em <?= date('d/m/Y H:i', strtotime($v['documentos_confirmados_em'])) ?>
            (pelo comprador via wizard, ou pelo vendedor em nome dele quando ele não conseguiu usar o link).
        </div>
    <?php elseif (array_filter($documentosVenda, fn($d) => $d['arquivo_url'] || $d['drive_file_id'])): ?>
        <div class="alerta-erro" style="padding:8px 12px;border-radius:6px;background:#fbe4e1;color:#a33;margin-bottom:10px">
            ⏳ Comprador ainda está no meio do wizard de documentos (não confirmou o resumo final ainda).
        </div>
    <?php endif; ?>

    <p>
        <code style="font-size:12px;word-break:break-all"><?= e($linkDocumentosVenda ?: '(gerado ao clicar em enviar)') ?></code>
        <?php if ($linkDocumentosVenda): ?>
            <button type="button" class="btn-texto" onclick='copiarTexto(<?= json_encode($linkDocumentosVenda) ?>, this)'>📋 Copiar link</button>
        <?php endif; ?>
        <br>
        <form method="post" class="inline" style="display:inline-block;margin-top:8px">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="enviar_link_documentos_venda">
            <button type="submit" style="margin-top:0">Enviar link por WhatsApp</button>
        </form>
        <small style="display:block;color:var(--texto-fraco);margin-top:4px">Sem depender do WhatsApp automático — copie o link e mande manualmente se a instância estiver com problema.</small>
    </p>

    <table class="tabela-oportunidades">
        <thead><tr><th>Documento</th><th>Status</th><th>Enviado por</th><th></th></tr></thead>
        <tbody>
        <?php foreach (TIPOS_DOCUMENTOS_COMPRADOR as $tipo => $label): ?>
            <?php
                $doc = $documentosVenda[$tipo] ?? null;
                $temArquivo = $doc && ($doc['arquivo_url'] || $doc['drive_file_id']);
            ?>
            <tr>
                <td><?= e($label) ?></td>
                <td>
                    <?php if (!$temArquivo): ?>
                        <span class="badge badge-atraso">⏳ pendente</span>
                    <?php elseif (!$doc['dados_confirmados']): ?>
                        <span class="badge badge-atraso">📝 enviado, aguardando comprador confirmar dados</span>
                        <?php if ($_SESSION['admin_perfil'] !== 'supervisor'): ?>
                            <form method="post" class="inline" style="margin-top:4px" onsubmit="return confirmarAcao(this, 'Confirmar que já revisou os dados desse documento em nome do comprador?');">
                                <?= csrfField() ?>
                                <input type="hidden" name="acao" value="confirmar_documento_staff_venda">
                                <input type="hidden" name="tipo_documento" value="<?= e($tipo) ?>">
                                <button type="submit" style="margin-top:2px;padding:3px 8px;font-size:11.5px">✅ Confirmar em nome do comprador</button>
                            </form>
                        <?php endif; ?>
                    <?php else: ?>
                        <span class="badge badge-ok">✅ enviado <?= date('d/m', strtotime($doc['updated_at'])) ?></span>
                    <?php endif; ?>
                </td>
                <td><?= $doc ? ($doc['enviado_pelo_cliente'] ? 'comprador' : 'equipe') : '—' ?></td>
                <td><?= $temArquivo ? '<a href="/admin/ver_documento_venda.php?id=' . (int)$doc['id'] . '" target="_blank">ver</a>' : '' ?>
                    <?php if ($temArquivo && $_SESSION['admin_perfil'] !== 'supervisor'): ?>
                        <form method="post" class="inline" style="display:inline-block;margin-left:6px" onsubmit="return confirmarAcao(this, 'Remover o arquivo enviado em \'<?= e(addslashes($label)) ?>\'? Volta pra pendente, pra anexar o arquivo certo depois.');">
                            <?= csrfField() ?>
                            <input type="hidden" name="acao" value="excluir_documento_staff_venda">
                            <input type="hidden" name="tipo_documento" value="<?= e($tipo) ?>">
                            <button type="submit" class="btn-texto perigo" style="font-size:11.5px">🗑️ excluir</button>
                        </form>
                    <?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        <?php foreach (TIPOS_DOCUMENTOS_VENDA_CONTRATO as $tipo => $label): ?>
            <?php
                $doc = $documentosVenda[$tipo] ?? null;
                $temArquivo = $doc && ($doc['arquivo_url'] || $doc['drive_file_id']);
            ?>
            <tr>
                <td><?= e($label) ?></td>
                <td>
                    <?php if ($temArquivo): ?>
                        <span class="badge badge-ok">✅ assinado <?= date('d/m', strtotime($doc['updated_at'])) ?></span>
                    <?php else: ?>
                        <span class="badge badge-atraso">⏳ pendente</span>
                    <?php endif; ?>
                </td>
                <td>equipe</td>
                <td><?= $temArquivo ? '<a href="/admin/ver_documento_venda.php?id=' . (int)$doc['id'] . '" target="_blank">ver</a>' : '' ?></td>
            </tr>
        <?php endforeach; ?>
        <?php foreach ($documentosVenda as $tipo => $doc): if (!str_starts_with($tipo, 'crm_antigo_') || !($doc['arquivo_url'] || $doc['drive_file_id'])) continue; ?>
            <tr>
                <td><?= e(crmAntigoRotuloDocumento($tipo)) ?></td>
                <td><span class="badge badge-ok">📥 trazido <?= date('d/m', strtotime($doc['updated_at'])) ?></span></td>
                <td>CRM antigo</td>
                <td><a href="/admin/ver_documento_venda.php?id=<?= (int)$doc['id'] ?>" target="_blank">ver</a></td>
            </tr>
        <?php endforeach; ?>
        <?php foreach (TIPOS_DOCUMENTOS_VENDA_EXTRA as $tipo => $label): ?>
            <?php
                $doc = $documentosVenda[$tipo] ?? null;
                $temArquivo = $doc && ($doc['arquivo_url'] || $doc['drive_file_id']);
            ?>
            <tr>
                <td><?= e($label) ?> <small>(opcional)</small></td>
                <td>
                    <?php if ($temArquivo): ?>
                        <span class="badge badge-ok">✅ anexado <?= date('d/m', strtotime($doc['updated_at'])) ?></span>
                    <?php else: ?>
                        <span class="badge"><?= $tipo === 'termo_debitos_veiculo' ? '— só se o carro tem multa/IPVA em aberto' : ($tipo === 'termo_responsabilidade' ? '— quando houver (ex.: moto reserva, garantia)' : '— só quando o veículo volta') ?></span>
                    <?php endif; ?>
                </td>
                <td><?= $temArquivo ? 'equipe' : '—' ?></td>
                <td>
                    <?= $temArquivo ? '<a href="/admin/ver_documento_venda.php?id=' . (int)$doc['id'] . '" target="_blank">ver</a>' : '' ?>
                    <?php if ($temArquivo && $_SESSION['admin_perfil'] !== 'supervisor'): ?>
                        <form method="post" class="inline" style="display:inline-block;margin-left:6px" onsubmit="return confirmarAcao(this, 'Remover o arquivo enviado em \'<?= e(addslashes($label)) ?>\'? Volta pra pendente, pra anexar o arquivo certo depois.');">
                            <?= csrfField() ?>
                            <input type="hidden" name="acao" value="excluir_documento_staff_venda">
                            <input type="hidden" name="tipo_documento" value="<?= e($tipo) ?>">
                            <button type="submit" class="btn-texto perigo" style="font-size:11.5px">🗑️ excluir</button>
                        </form>
                    <?php endif; ?>
                    <?php if ($tipo === 'termo_debitos_veiculo'): ?>
                        <?php $debitosSugeridos = (float)($v['debito_ipva'] ?? 0) + (float)($v['debito_licenciamento'] ?? 0) + (float)($v['debito_multas'] ?? 0); ?>
                        <details style="display:inline-block;margin-left:6px">
                            <summary class="btn">✍️ Gerar e assinar</summary>
                            <form method="get" action="/admin/termo_debitos.php" style="margin-top:8px;max-width:420px">
                                <input type="hidden" name="id" value="<?= (int)$id ?>">
                                <label>Valor dos débitos (R$)
                                    <input type="text" name="valor" inputmode="decimal" required placeholder="5.200,00" value="<?= $debitosSugeridos > 0 ? e(number_format($debitosSugeridos, 2, ',', '.')) : '' ?>">
                                </label>
                                <label>Quais débitos
                                    <input type="text" name="descricao" maxlength="300" placeholder="Multas e IPVA" value="Multas e IPVA">
                                </label>
                                <label>Prazo pra regularizar (dias)
                                    <input type="number" name="prazo" min="1" max="365" value="30" required>
                                </label>
                                <button type="submit">Continuar → assinatura na tela</button>
                            </form>
                        </details>
                    <?php elseif ($tipo === 'termo_retirada_amigavel'): ?>
                        <a class="btn" href="/admin/termo_retirada.php?id=<?= (int)$id ?>" target="_blank" style="margin-left:6px">🖨️ Imprimir termo</a>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <p><small>🖨️ <strong>Termo de retirada amigável:</strong> imprima, o cliente preenche local/data e assina à mão — depois anexe a cópia assinada aqui embaixo escolhendo "Termo de devolução amigável".</small></p>
    <p><small>📄 <strong>Termo de responsabilidade / outro documento:</strong> pra termo feito fora do sistema (ex.: moto reserva durante garantia). Imprima, o cliente assina e anexe aqui embaixo escolhendo "Termo de responsabilidade". Cabe 1 arquivo — anexar de novo substitui.</small></p>
    <p><small>🖨️ <strong>Termo de débitos (opcional):</strong> use quando o carro sai com multa/IPVA em aberto — o comprador assume pagar no prazo e os custos se o carro for apreendido. Informe o valor e o comprador assina na tela — o termo assinado fica salvo aqui sozinho.</small></p>

    <?php if ($_SESSION['admin_perfil'] !== 'supervisor'): ?>
        <form method="post" enctype="multipart/form-data" style="margin-top:12px">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="upload_documento_staff_venda">
            <label>Anexar documento manualmente</label>
            <select name="tipo_documento">
                <?php foreach (TIPOS_DOCUMENTOS_COMPRADOR + TIPOS_DOCUMENTOS_VENDA_EXTRA as $tipo => $label): if ($vendaTravada && documentoVendaUploadTravado($v, $id, $tipo)) continue; ?>
                    <option value="<?= e($tipo) ?>"><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="file" name="arquivo" accept="image/jpeg,image/png,image/webp,application/pdf" style="margin-top:8px">
            <button type="submit">Anexar</button>
        </form>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if (!$ehLocacao): // locação não tem entrada/bem de troca ?>
<div class="card" data-passo="3" data-aba="📝 Contrato">
    <h3>💰 Entrada — PIX ou espécie (em partes)</h3>
    <p><small>Réplica do fluxo do sistema antigo: a entrada pode ser paga em mais de uma parte, cada uma com valor e
       data próprios. O total das partes abaixo é sempre o "Valor pago pelo comprador na contratação" do Quadro-Resumo
       — nunca digitado direto, sempre a soma daqui.</small></p>
    <form method="post" id="form-entrada-partes">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_entrada_partes">
        <div id="entrada-partes-linhas">
            <?php if (!$entradaPartes): $entradaPartes = [['valor' => '', 'data_prevista' => '', 'forma' => 'pix']]; endif; ?>
            <?php foreach ($entradaPartes as $i => $parte): ?>
                <div class="grid-2 entrada-parte-linha" style="align-items:end">
                    <div>
                        <label>Valor da <?= $i + 1 ?>ª parte (R$)</label>
                        <input type="number" step="0.01" inputmode="decimal" name="parte_valor[]" value="<?= e((string)($parte['valor'] ?? '')) ?>">
                    </div>
                    <div style="display:flex;gap:8px;align-items:end;flex-wrap:wrap">
                        <div style="flex:1;min-width:120px">
                            <label>Como recebeu</label>
                            <select name="parte_forma[]">
                                <option value="pix" <?= ($parte['forma'] ?? 'pix') !== 'especie' ? 'selected' : '' ?>>PIX</option>
                                <option value="especie" <?= ($parte['forma'] ?? '') === 'especie' ? 'selected' : '' ?>>Espécie (dinheiro)</option>
                            </select>
                        </div>
                        <div style="flex:1;min-width:140px">
                            <label>Data da <?= $i + 1 ?>ª parte</label>
                            <input type="date" name="parte_data[]" value="<?= e($parte['data_prevista'] ?? '') ?>">
                        </div>
                        <button type="button" class="btn-texto perigo" onclick="this.closest('.entrada-parte-linha').remove()" style="margin-bottom:2px">🗑️ remover</button>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <button type="button" class="secundario" onclick="adicionarParteEntrada()">➕ Adicionar outra parte</button>
        <button type="submit">Salvar entrada</button>
    </form>
    <p><strong>Total da entrada: R$ <?= number_format((float)($v['valor_pago_contratacao'] ?? 0), 2, ',', '.') ?></strong></p>
</div>
<script>
function adicionarParteEntrada() {
    const wrap = document.getElementById('entrada-partes-linhas');
    const n = wrap.querySelectorAll('.entrada-parte-linha').length + 1;
    const div = document.createElement('div');
    div.className = 'grid-2 entrada-parte-linha';
    div.style.alignItems = 'end';
    div.innerHTML = `
        <div>
            <label>Valor da ${n}ª parte (R$)</label>
            <input type="number" step="0.01" inputmode="decimal" name="parte_valor[]" value="">
        </div>
        <div style="display:flex;gap:8px;align-items:end;flex-wrap:wrap">
            <div style="flex:1;min-width:120px">
                <label>Como recebeu</label>
                <select name="parte_forma[]"><option value="pix">PIX</option><option value="especie">Espécie (dinheiro)</option></select>
            </div>
            <div style="flex:1;min-width:140px">
                <label>Data da ${n}ª parte</label>
                <input type="date" name="parte_data[]" value="">
            </div>
            <button type="button" class="btn-texto perigo" onclick="this.closest('.entrada-parte-linha').remove()" style="margin-bottom:2px">🗑️ remover</button>
        </div>`;
    wrap.appendChild(div);
}
</script>

<div class="card" data-passo="3" data-aba="📝 Contrato">
    <h3>🔁 Bem recebido como parte da entrada</h3>
    <p><small>Veículo ou outro bem que o comprador entregou como parte do pagamento — entra no Quadro-Resumo do
       contrato, mas nunca soma na entrada em dinheiro acima (o valor do bem não gera receita/lançamento financeiro,
       é um ativo, não caixa; registrar no <a href="/admin/patrimonio.php">Patrimônio</a> continua sempre manual).</small></p>
    <form method="post" id="form-bem-troca">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_bem_troca">
        <label><input type="checkbox" name="bem_troca_recebido" value="1" id="bem-troca-check" <?= $v['bem_troca_recebido'] ? 'checked' : '' ?> onchange="document.getElementById('bem-troca-campos').style.display = this.checked ? '' : 'none'"> Recebemos um bem como parte da entrada</label>
        <div id="bem-troca-campos" style="<?= $v['bem_troca_recebido'] ? '' : 'display:none' ?>;margin-top:10px">
            <label>Tipo</label>
            <select name="bem_troca_tipo" id="bem-troca-tipo" onchange="document.getElementById('bem-troca-veiculo').style.display = this.value === 'veiculo' ? '' : 'none'">
                <option value="outro" <?= $v['bem_troca_tipo'] === 'outro' ? 'selected' : '' ?>>Outro bem</option>
                <option value="veiculo" <?= $v['bem_troca_tipo'] === 'veiculo' ? 'selected' : '' ?>>Veículo</option>
            </select>
            <label>Descrição do bem</label>
            <input type="text" name="bem_troca_nome" value="<?= e($v['bem_troca_nome'] ?? '') ?>" placeholder="Ex: Moto Honda CG 160, ou nome do bem">
            <label>Valor atribuído ao bem (R$)</label>
            <input type="number" step="0.01" inputmode="decimal" name="bem_troca_valor" value="<?= e((string)($v['bem_troca_valor'] ?? '')) ?>">
            <div id="bem-troca-veiculo" class="grid-2" style="<?= $v['bem_troca_tipo'] === 'veiculo' ? '' : 'display:none' ?>">
                <div>
                    <label>Modelo/ano</label>
                    <input type="text" name="bem_troca_modelo_ano" value="<?= e($v['bem_troca_modelo_ano'] ?? '') ?>">
                    <label>Ano de fabricação</label>
                    <input type="text" name="bem_troca_ano_fabricacao" value="<?= e($v['bem_troca_ano_fabricacao'] ?? '') ?>">
                    <label>Cor</label>
                    <input type="text" name="bem_troca_cor" value="<?= e($v['bem_troca_cor'] ?? '') ?>">
                </div>
                <div>
                    <label>Placa</label>
                    <input type="text" name="bem_troca_placa" value="<?= e($v['bem_troca_placa'] ?? '') ?>">
                    <label>Chassi</label>
                    <input type="text" name="bem_troca_chassi" value="<?= e($v['bem_troca_chassi'] ?? '') ?>">
                    <label>Renavam</label>
                    <input type="text" name="bem_troca_renavam" value="<?= e($v['bem_troca_renavam'] ?? '') ?>">
                </div>
            </div>
        </div>
        <button type="submit">Salvar bem recebido</button>
    </form>
</div>

<?php endif; ?>

<div class="card" data-passo="5" data-aba="📝 Contrato">
<?php if ($v['oportunidade_id']): ?>
    <h3>📊 Valor FIPE do veículo</h3>
    <p><small>Usado no contrato de venda (comissão de <?= PROMISSORIA_COMISSAO_PCT ?>% da FIPE, % da FIPE) — é o mesmo valor do
       contrato de compra deste carro. <?= $v['valor_fipe_referencia'] ? 'Já preenchido.' : '⚠️ Não foi preenchido na compra — informe aqui.' ?></small></p>
    <?php if (getConfig('placafipe_token')): ?>
        <div style="display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap">
            <div style="flex:1;min-width:160px"><label>Placa</label>
                <input type="text" id="vfipe-placa" value="<?= e($v['veiculo_placa'] ?? '') ?>" style="text-transform:uppercase" maxlength="8"></div>
            <button type="button" id="vfipe-buscar" style="width:auto;margin:0">🔍 Buscar FIPE pela placa</button>
        </div>
        <p id="vfipe-resultado" style="font-size:12.5px;margin-top:8px"></p>
        <div id="vfipe-candidatos"></div>
    <?php endif; ?>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_fipe_venda">
        <input type="hidden" name="fipe_codigo" id="vfipe-h-codigo">
        <input type="hidden" name="fipe_descricao" id="vfipe-h-descricao">
        <input type="hidden" name="fipe_mes_ref" id="vfipe-h-mes">
        <input type="hidden" name="fipe_valor_escolhido" id="vfipe-h-valor">
        <input type="hidden" name="fipe_placa" id="vfipe-h-placa">
        <label>Valor FIPE de referência (R$)</label>
        <input type="number" step="0.01" inputmode="decimal" name="valor_fipe_referencia" id="vfipe-valor" value="<?= e((string)($v['valor_fipe_referencia'] ?? '')) ?>">
        <small class="campo-exemplo">💡 valor da tabela FIPE do mês — ex.: 52.000,00</small>
        <button type="submit">Salvar valor FIPE</button>
    </form>
    <?php $histFipeVenda = listarHistoricoFipe((int)$v['oportunidade_id'], (string)($v['veiculo_placa'] ?? '')); ?>
    <?php if ($histFipeVenda): ?>
        <details style="margin-top:8px"><summary style="cursor:pointer;font-size:13px">📜 Histórico FIPE do veículo (<?= count($histFipeVenda) ?>)</summary>
            <?php foreach ($histFipeVenda as $hf): ?>
                <p style="margin:4px 0;font-size:12.5px"><?= date('d/m/Y', strtotime($hf['created_at'])) ?> — <strong>R$ <?= number_format((float)$hf['valor'], 2, ',', '.') ?></strong>
                   <?= e($hf['descricao']) ?><?= $hf['codigo_fipe'] ? ' · cód. ' . e($hf['codigo_fipe']) : '' ?><?= $hf['mes_referencia'] ? ' · ' . e($hf['mes_referencia']) : '' ?></p>
            <?php endforeach; ?>
        </details>
    <?php endif; ?>
    <?php if (getConfig('placafipe_token')): ?>
    <script>
    (function () {
        var btn = document.getElementById('vfipe-buscar'), placa = document.getElementById('vfipe-placa');
        var res = document.getElementById('vfipe-resultado'), lista = document.getElementById('vfipe-candidatos');
        function esc(t) { return String(t == null ? '' : t).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
        btn.addEventListener('click', function () {
            var p = placa.value.trim();
            if (p.length < 7) { res.textContent = 'Digite a placa completa.'; return; }
            btn.disabled = true; res.textContent = 'Buscando...'; lista.innerHTML = '';
            fetch('/admin/fipe_ajax.php?acao=buscar_placa&placa=' + encodeURIComponent(p), { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    btn.disabled = false;
                    if (!d.ok) { res.textContent = '⚠️ ' + (d.msg || 'Não consegui buscar essa placa.'); return; }
                    if (!d.candidatos || !d.candidatos.length) { res.textContent = 'Nenhum valor FIPE encontrado pra essa placa.'; return; }
                    res.textContent = 'Escolha qual valor FIPE bate com o veículo:';
                    d.candidatos.forEach(function (c) {
                        var div = document.createElement('div');
                        div.style.cssText = 'display:flex;justify-content:space-between;align-items:center;gap:8px;padding:8px;border:1px solid var(--borda);border-radius:6px;margin-top:6px;font-size:12.5px';
                        div.innerHTML = '<span>' + esc(c.marca) + ' ' + esc(c.modelo) + ' (' + esc(c.ano_modelo) + ', ' + esc(c.combustivel) + ')<br><small>Correspondência ' + esc(c.correspondencia) + '% · ' + esc(c.mes_referencia) + '</small></span><strong>' + esc(c.valor_texto) + '</strong>';
                        var b = document.createElement('button');
                        b.type = 'button'; b.textContent = 'Usar este valor'; b.style.cssText = 'width:auto;margin:0;padding:5px 10px;font-size:12px';
                        b.addEventListener('click', function () {
                            document.getElementById('vfipe-valor').value = c.valor_numero;
                            document.getElementById('vfipe-h-codigo').value = c.codigo_fipe || '';
                            document.getElementById('vfipe-h-descricao').value = (c.marca + ' ' + c.modelo + ' ' + c.ano_modelo + ' ' + c.combustivel).trim();
                            document.getElementById('vfipe-h-mes').value = c.mes_referencia || '';
                            document.getElementById('vfipe-h-valor').value = c.valor_numero;
                            document.getElementById('vfipe-h-placa').value = p;
                            res.textContent = '✅ ' + c.valor_texto + ' preenchido — clique em "Salvar valor FIPE".';
                        });
                        div.appendChild(b); lista.appendChild(div);
                    });
                })
                .catch(function () { btn.disabled = false; res.textContent = '⚠️ Falha ao buscar — tente de novo.'; });
        });
    })();
    </script>
    <?php endif; ?>
    <hr>
<?php endif; ?>
<?php if ($ehLocacao): ?>
    <h3>🔑 Condições da locação (Quadro-Resumo)</h3>
    <p><small>Alimentam o Quadro-Resumo do contrato de locação de veículo — confirme com o locatário antes de gerar.
       Os campos com * são obrigatórios pra gerar o contrato.</small></p>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_locacao">
        <?= renderCamposLocacao(lerDadosLocacao($v['locacao_dados_json'] ?? '{}')) ?>
        <button type="submit">Salvar condições da locação</button>
    </form>
<?php else: ?>
    <h3>📝 Condições da venda</h3>
    <p><small>Alimentam o Quadro-Resumo do contrato-mestre de venda — mesma disciplina do lado de compra: o consultor
       confirma com o comprador antes de gerar, nunca preenchido sozinho pelo sistema.</small></p>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="atualizar_condicoes">
        <div class="grid-2">
            <div>
                <label>Quilometragem na entrega</label>
                <input type="number" name="km_entrega" value="<?= e((string)($v['km_entrega'] ?? '')) ?>">
                <label>Preço ajustado (R$)</label>
                <input type="number" step="0.01" name="preco_venda" value="<?= e((string)($v['preco_venda'] ?? '')) ?>">
                <small class="campo-exemplo">💡 valor TOTAL combinado com o comprador — ex.: 48.000,00</small>
                <label>Valor pago pelo comprador na contratação (R$) — soma das partes da entrada acima (PIX ou espécie), somente leitura</label>
                <input type="number" step="0.01" value="<?= e((string)($v['valor_pago_contratacao'] ?? '')) ?>" disabled>
                <label>Forma de pagamento</label>
                <input type="text" name="forma_pagamento" value="<?= e($v['forma_pagamento'] ?? '') ?>" placeholder="À vista, financiado, entrada + parcelas...">
                <small class="campo-exemplo">💡 ex.: entrada de 8.000,00 + 36x de 1.250,00 na promissória</small>
                <label>Saldo de preço devido pelo comprador (R$) — deixe em branco se inexistente</label>
                <input type="number" step="0.01" name="saldo_preco_devido" value="<?= e((string)($v['saldo_preco_devido'] ?? '')) ?>">
                <small class="campo-exemplo">💡 preço menos a entrada — ex.: 48.000 − 8.000 = 40.000,00</small>
                <?php if (vendaEhPosse($v)): ?>
                    <?php /* Transferência de posse: o prazo de quitação (padrão 15) fica no Quadro-Resumo da posse, abaixo. */ ?>
                    <input type="hidden" name="prazo_quitacao_meses" value="<?= e((string)($v['prazo_quitacao_meses'] ?? 24)) ?>">
                <?php else: ?>
                <label>Prazo máximo pra quitação do financiamento (meses)</label>
                <input type="number" min="1" name="prazo_quitacao_meses" value="<?= e((string)($v['prazo_quitacao_meses'] ?? 24)) ?>">
                <?php endif; ?>
            </div>
            <div>
                <label>Multa por atraso nas parcelas do comprador</label>
                <input type="text" name="multa_atraso_parcelas_texto" value="<?= e($v['multa_atraso_parcelas_texto'] ?? '') ?>" placeholder="ex: 2% + 1% ao mês de mora sobre a parcela em atraso">
            </div>
        </div>

        <button type="submit">Salvar condições da venda</button>
    </form>

    <hr>
    <?php $ehPosse = vendaEhPosse($v); ?>
    <div class="card" style="background:var(--fundo);margin-bottom:14px">
        <strong style="font-size:13px">📄 Modelo do contrato:</strong>
        <?= $ehPosse ? '🤝 <strong>Transferência de Posse</strong> — o comprador quita o financiamento; a FASTCAR assina pelo dono original (procuração)'
                     : '💳 <strong>Venda na Promissória</strong> — a Fastcar quita o financiamento depois' ?>
        <form method="post" style="display:inline" onsubmit="return confirmarAcao(this, 'Trocar o modelo do contrato? Se já gerou o contrato, vai precisar gerar de novo.')">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="trocar_modelo_contrato">
            <input type="hidden" name="modelo_contrato" value="<?= $ehPosse ? 'promissoria' : 'posse' ?>">
            <button type="submit" class="btn-texto" style="margin-left:8px">🔁 Trocar pra <?= $ehPosse ? 'Promissória' : 'Transferência de Posse' ?></button>
        </form>
    </div>
    <?php if ($ehPosse): ?>
    <h3>🧾 Quadro-Resumo da Transferência de Posse</h3>
    <p><small>Preço, entrada, parcelas, FIPE e banco já vêm dos cards acima; comissão de <?= PROMISSORIA_COMISSAO_PCT ?>% da FIPE,
       abatimento na entrada e total a pagar são calculados. O <strong>vendedor/cedente</strong> é o dono original do veículo — não assina: a FASTCAR assina por ele (procuração). Assinam o comprador, a FASTCAR e as testemunhas.</small></p>
    <?php
    $posseDados = lerDadosPromissoria($v['promissoria_dados_json'] ?? '{}');
    $posseCampos = $v['oportunidade_id'] ? montarCamposContratoVenda($id) : null;
    $posseQ = $posseCampos ? posseQuadro($posseCampos) : null;
    $posseFalta = $posseCampos ? posseCamposFaltando($posseCampos) : [];
    ?>
    <?php if ($posseCampos): ?>
        <div class="alerta-info" style="margin-bottom:10px">
            🤝 Vendedor/cedente (dono original): <strong>não é nomeado no contrato</strong> — a FASTCAR o representa por procuração.
        </div>
    <?php endif; ?>
    <?php if ($posseQ): ?>
    <div style="background:var(--fundo);border-radius:10px;padding:10px 14px;margin-bottom:12px;font-size:13px">
        <strong>Prévia do cálculo:</strong>
        comissão <?= $posseQ['comissao'] !== null ? _fmtMoeda($posseQ['comissao']) : '—' ?> ·
        abatida da entrada <?= $posseQ['comissao_abatida'] !== null ? _fmtMoeda($posseQ['comissao_abatida']) : '—' ?> ·
        saldo líquido da entrada <?= _fmtMoeda($posseQ['saldo_liquido_entrada']) ?> ·
        comissão a pagar <?= $posseQ['comissao_a_pagar'] ? _fmtMoeda($posseQ['comissao_a_pagar']) : '—' ?><br>
        <?= $posseQ['tem_parcelas'] ? 'total das parcelas ' . _fmtMoeda($posseQ['total_parcelas']) . ' · ' : 'parcelamento ainda não gerado · ' ?>
        quitação do financiamento pelo comprador em até <strong><?= (int)$posseQ['prazo_quitacao_meses'] ?> meses</strong>
        <?= $posseQ['servico_quitacao'] ? ' · serviço de negociação +R$ 1.000,00' : '' ?> ·
        <strong>total a pagar <?= _fmtMoeda($posseQ['total_a_pagar']) ?></strong>
    </div>
    <?php endif; ?>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_posse">
        <?= renderCamposPosse($posseDados) ?>
        <button type="submit">Salvar Quadro-Resumo</button>
    </form>
    <?php else: ?>
    <h3>🧾 Quadro-Resumo do contrato de promissória</h3>
    <p><small>Só o que não sai sozinho da negociação. Preço, entrada, parcelas, FIPE e banco já vêm dos cards acima;
       comissão de <?= PROMISSORIA_COMISSAO_PCT ?>% da FIPE, abatimento na entrada, composição <?= PROMISSORIA_PCT_LOCACAO ?>/<?= 100 - PROMISSORIA_PCT_LOCACAO ?> da parcela e total a pagar são calculados.</small></p>
    <?php
    $promDados = $promRepetir ?? lerDadosPromissoria($v['promissoria_dados_json'] ?? '{}');
    $promCampos = $v['oportunidade_id'] ? montarCamposContratoVenda($id) : null;
    $promQ = $promCampos ? promissoriaQuadro($promCampos) : null;
    ?>
    <?php if ($promQ): ?>
    <div style="background:var(--fundo);border-radius:10px;padding:10px 14px;margin-bottom:12px;font-size:13px">
        <strong>Prévia do cálculo:</strong>
        comissão <?= $promQ['comissao'] !== null ? _fmtMoeda($promQ['comissao']) : '—' ?> ·
        abatida da entrada <?= $promQ['comissao_abatida'] !== null ? _fmtMoeda($promQ['comissao_abatida']) : '—' ?> ·
        saldo líquido da entrada <?= _fmtMoeda($promQ['saldo_liquido_entrada']) ?> ·
        comissão a pagar <?= $promQ['comissao_a_pagar'] ? _fmtMoeda($promQ['comissao_a_pagar']) : '—' ?><br>
        <?php if ($promQ['tem_parcelas']): ?>
            parcela = locação <?= _fmtMoeda($promQ['parte_locacao']) ?> + residual <?= _fmtMoeda($promQ['parte_residual']) ?> ·
            total das parcelas <?= _fmtMoeda($promQ['total_parcelas']) ?> ·
        <?php else: ?>
            parcelamento ainda não gerado ·
        <?php endif; ?>
        <strong>total a pagar <?= _fmtMoeda($promQ['total_a_pagar']) ?></strong>
    </div>
    <?php endif; ?>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_promissoria">
        <?= renderCamposPromissoria($promDados) ?>
        <?php if (vendaSemVendedorIdentificado($v)): ?>
            <p><small>⚠️ Veículo sem vendedor identificado — normalmente <b>não</b> há comissão de intermediação.</small></p>
        <?php endif; ?>
        <?php if ($promRepetir !== null): ?>
            <input type="hidden" name="confirmar_comissao" value="1">
            <button type="submit" class="perigo">⚠️ Salvar mesmo assim (com comissão)</button>
        <?php else: ?>
            <button type="submit">Salvar Quadro-Resumo</button>
        <?php endif; ?>
    </form>
    <?php endif; /* fim promissória x posse */ ?>
<?php endif; ?>

    <?php if (in_array($v['etapa'], ['crm_preenchido', 'negociacao', 'contrato_enviado'], true) && $v['oportunidade_id']): ?>
        <hr>
        <div class="card" style="background:var(--fundo);margin-bottom:14px">
            <strong style="font-size:13px">✍️ Testemunhas do contrato</strong>
            <p style="margin-top:6px"><small>Testemunha 1: <strong><?= $responsavelAtualVenda ? e($responsavelAtualVenda['nome']) : '— ainda sem responsável atribuído —' ?></strong>
               (vendedor responsável pela negociação, automático<?php if ($responsavelAtualVenda && !($responsavelAtualVenda['cpf'] ?? '')): ?> — ⚠️ sem CPF cadastrado ainda, a linha sai em branco no PDF até <a href="/admin/meu_perfil.php">ele preencher o próprio perfil</a><?php endif; ?>)</small></p>
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="acao" value="salvar_testemunha2">
                <label>Testemunha 2 — selecione antes de gerar o contrato (usuário com CPF já cadastrado)</label>
                <select name="testemunha2_usuario_id">
                    <option value="">— nenhuma escolhida —</option>
                    <?php foreach ($testemunha2CandidatosVenda as $cand): ?>
                        <option value="<?= (int)$cand['id'] ?>" <?= (int)($v['testemunha2_usuario_id'] ?? 0) === (int)$cand['id'] ? 'selected' : '' ?>><?= e($cand['nome']) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if (!$testemunha2CandidatosVenda): ?>
                    <p><small>⚠️ Nenhum usuário com CPF cadastrado ainda — peça pra quem vai ser testemunha 2 preencher o próprio CPF em <a href="/admin/meu_perfil.php">Meu perfil</a>.</small></p>
                <?php endif; ?>
                <button type="submit" class="secundario">Salvar testemunha 2</button>
            </form>
        </div>
        <form method="post" class="envio-unico" data-carregando="Gerando o contrato pra você conferir…" style="display:inline-block;margin-right:8px">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="gerar_contrato_preview">
            <button type="submit" class="secundario">👁️ Gerar contrato (só visualizar)</button>
        </form>
        <form method="post" class="envio-unico" data-carregando="Gerando o contrato e enviando pra assinatura…" style="display:inline-block" onsubmit="return confirmarAcao(this, 'Gerar o contrato de venda e enviar pra assinatura eletrônica?');">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="gerar_contrato">
            <button type="submit">📄 Gerar contrato e enviar pra assinatura</button>
        </form>
        <p><small>"👁️ Gerar contrato" salva um rascunho só pra conferir, sem disparar assinatura nem
           avisar o comprador. Gerar de novo substitui o rascunho anterior (nunca empilha) — dá pra
           excluir manualmente também, na tabela abaixo.</small></p>
    <?php elseif (in_array($v['etapa'], ['crm_preenchido', 'negociacao', 'contrato_enviado'], true)): ?>
        <p><small>⏳ Vincule um veículo da frota (card acima) antes de gerar o contrato.</small></p>
    <?php endif; ?>

    <?php if ($contratos): ?>
        <table class="tabela-oportunidades" style="margin-top:12px">
            <thead><tr><th>Documento</th><th>Status</th><th>Gerado em</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($contratos as $ct): ?>
                <tr>
                    <td><?= e($ct['nome']) ?></td>
                    <td>
                        <?php
                            $badgeClasse = ['assinado' => 'badge-ok', 'recusado' => 'badge-atraso', 'erro' => 'badge-atraso', 'cancelado' => 'badge-atraso'][$ct['status']] ?? '';
                            $badgeIcone = ['gerado' => '📄', 'enviado' => '📤', 'visualizado' => '👀', 'assinado' => '✅', 'recusado' => '❌', 'erro' => '⚠️', 'cancelado' => '🚫'][$ct['status']] ?? '';
                        ?>
                        <span class="badge <?= $badgeClasse ?>"><?= $badgeIcone ?> <?= e($ct['status']) ?></span>
                    </td>
                    <td><?= date('d/m/Y H:i', strtotime($ct['created_at'])) ?></td>
                    <td>
                        <div class="acoes-linha">
                            <?php if ($ct['drive_file_id'] || $ct['arquivo_url']): ?>
                                <a class="chip-acao" href="/admin/ver_contrato.php?id=<?= (int)$ct['id'] ?>" target="_blank">📄 Ver PDF</a>
                            <?php endif; ?>
                            <?php if ($ct['status'] === 'gerado' && $_SESSION['admin_perfil'] !== 'supervisor'): ?>
                                <form method="post" onsubmit="return confirmarAcao(this, 'Excluir este rascunho de contrato? Ação sem volta.');">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="acao" value="excluir_contrato_preview">
                                    <input type="hidden" name="contrato_id" value="<?= (int)$ct['id'] ?>">
                                    <button type="submit" class="chip-acao perigo">🗑️ Excluir rascunho</button>
                                </form>
                            <?php endif; ?>
                            <?php // 02/10/2026 — contrato 'cancelado' (superado por outro mais
                                  // recente da mesma negociação) nunca mostra link de assinatura/
                                  // reenviar — evitar que alguém reenvie por engano o link antigo,
                                  // com dado errado, pro cliente. Ver cancelarContratosAnterioresDaNegociacao().
                            ?>
                            <?php if ($ct['sign_url'] && $ct['status'] !== 'assinado' && $ct['status'] !== 'cancelado'): ?>
                                <a class="chip-acao" href="<?= e($ct['sign_url']) ?>" target="_blank">🔗 Link de assinatura</a>
                                <button type="button" class="chip-acao" onclick='copiarTexto(<?= json_encode($ct['sign_url']) ?>, this)'>📋 Copiar</button>
                                <?php if ($_SESSION['admin_perfil'] !== 'supervisor'): ?>
                                    <form method="post" onsubmit="return confirmarAcao(this, 'Reenviar o link de assinatura por WhatsApp?');">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="acao" value="reenviar_link_assinatura_meta">
                                        <input type="hidden" name="contrato_id" value="<?= (int)$ct['id'] ?>">
                                        <button type="submit" class="chip-acao">📲 Reenviar (WhatsApp)</button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($_SESSION['admin_perfil'] === 'super_admin' && !empty($v['comprador_telefone'])): ?>
                                    <a class="chip-acao" href="/admin/ouvidoria_inbox.php?nova=1&amp;nova_tel=<?= e(rawurlencode((string)$v['comprador_telefone'])) ?>&amp;nova_nome=<?= e(rawurlencode((string)$v['comprador_nome'])) ?>&amp;nova_venda=<?= (int)$v['id'] ?>">📣 Chamar pela Ouvidoria</a>
                                <?php endif; ?>
                                <?php if ($ct['envio_email_status'] === 'entregue'): ?>
                                    <span class="status-linha" style="color:#2a7a3b">📧 e-mail entregue <?= $ct['envio_email_em'] ? date('d/m H:i', strtotime($ct['envio_email_em'])) : '' ?></span>
                                <?php elseif ($ct['envio_email_status'] === 'sem_email'): ?>
                                    <span class="status-linha" style="color:#a3701a">📧 e-mail: sem cadastro</span>
                                <?php elseif ($ct['envio_email_status'] === 'falhou'): ?>
                                    <span class="status-linha" style="color:#a33">📧 e-mail: falha na API</span>
                                <?php endif; ?>
                            <?php endif; ?>

                            <?php
                                // 06/10/2026 — "como saber quem já assinou" + achado real
                                // "cliente e as testemunhas já assinaram" enquanto a tela
                                // continuava mostrando todo mundo em "também precisa assinar"
                                // pra sempre: o status AGREGADO (contratos.status) só vira
                                // 'assinado' quando TODO signatário termina, mas nunca
                                // distinguia quem especificamente já tinha ido. Ver
                                // contratoSignatariosComStatus()/zapsignAtualizarDetalhePorSignatario()
                                // em includes/contratos.php — reflete progresso PARCIAL em
                                // tempo real, atualizado a cada sincronização (webhook ou
                                // cron/zapsign_sync.php), não só no momento final.
                                $signatariosStatus = contratoSignatariosComStatus($ct);
                            ?>
                            <?php if ($ct['status'] === 'gerado'): ?>
                                <div class="status-linha" style="display:block;margin-top:4px;color:var(--texto-fraco)">
                                    📝 Rascunho só pra conferir — não foi enviado pra assinatura.
                                </div>
                            <?php elseif ($ct['status'] !== 'cancelado'): ?>
                                <div class="status-linha" style="display:block;margin-top:4px">
                                    <strong>Assinaturas:</strong>
                                    <?php foreach ($signatariosStatus as $sig): ?>
                                        <?php if ($sig['assinado']): ?>
                                            <span style="display:inline-block;margin:2px 6px 2px 0;color:#2a7a3b">✅ <?= e($sig['label']) ?> assinou<?= $sig['assinado_em'] ? ' ' . date('d/m H:i', strtotime((string)$sig['assinado_em'])) : '' ?></span>
                                        <?php elseif ($ct['status'] !== 'assinado'): ?>
                                            <span style="display:inline-block;margin:2px 6px 2px 0;color:#a3701a">⏳ <?= e($sig['label']) ?> ainda não assinou<?php if ($sig['sign_url']): ?> <a href="<?= e($sig['sign_url']) ?>" target="_blank">🔗</a><?php endif; ?></span>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </div>
                                <?php if ($ct['zapsign_doc_token'] && $ct['status'] !== 'assinado' && $_SESSION['admin_perfil'] !== 'supervisor'): ?>
                                    <form method="post" style="display:inline-block;margin-top:4px">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="acao" value="sincronizar_contrato_zapsign">
                                        <input type="hidden" name="contrato_id" value="<?= (int)$ct['id'] ?>">
                                        <button type="submit" class="chip-acao">🔄 Atualizar status</button>
                                    </form>
                                <?php endif; ?>
                            <?php endif; ?>

                            <?php if ($ct['status'] === 'assinado'): ?>
                                <span class="status-linha">
                                    📱 WhatsApp:
                                    <?php if ($ct['aviso_whatsapp_enviado_em']): ?>
                                        <span style="color:#2a7a3b">✅ entregue <?= date('d/m H:i', strtotime($ct['aviso_whatsapp_enviado_em'])) ?></span>
                                    <?php else: ?>
                                        <span style="color:#a33">⏳ não confirmado</span>
                                    <?php endif; ?>
                                    &nbsp;·&nbsp;
                                    📧 E-mail:
                                    <?php if ($ct['aviso_email_enviado_em']): ?>
                                        <span style="color:#2a7a3b">✅ entregue <?= date('d/m H:i', strtotime($ct['aviso_email_enviado_em'])) ?></span>
                                    <?php else: ?>
                                        <span style="color:#a33">⏳ não confirmado</span>
                                    <?php endif; ?>
                                </span>
                                <?php if ($_SESSION['admin_perfil'] !== 'supervisor'): ?>
                                    <form method="post">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="acao" value="reenviar_aviso_contrato_meta">
                                        <input type="hidden" name="contrato_id" value="<?= (int)$ct['id'] ?>">
                                        <button type="submit" class="chip-acao">🔁 Reenviar aviso (WhatsApp)</button>
                                    </form>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<?php if (!$ehLocacao): // aluguel é lançado manualmente no Financeiro ?>
<div class="card" id="parcelamento" data-passo="6" data-aba="💳 Financeiro">
    <h3>💳 Financeiro — plano de parcelamento</h3>
    <p><small>Fastcar vende o veículo financiado pro comprador — entrada + parcelas. Gera 1x só; depois disso os
       lançamentos são acompanhados em <a href="/admin/financeiro.php">Financeiro</a>.</small></p>
    <?php
        $lancamentosVenda = finListarLancamentosVenda($id);
        // 02/10/2026 — "ativo" = ainda pendente/pago/atrasado; cancelado
        // nunca conta aqui (mesmo critério de finContarLancamentosAtivosVenda(),
        // calculado em PHP pra não bater no banco de novo com o que já veio).
        $lancamentosAtivosVenda = array_filter($lancamentosVenda, fn($l) => $l['status'] !== 'cancelado');
        // 06/10/2026 — parcela local (parcela_numero>0, nunca a entrada)
        // ainda não convertida pro Asaas (origem != 'asaas'), ainda ativa —
        // existir isso + contrato já assinado é o gatilho do botão "Gerar
        // cobrança real no Asaas" mais abaixo.
        $temParcelaLocalParaConverter = (bool)array_filter($lancamentosAtivosVenda, fn($l) => (int)$l['parcela_numero'] > 0 && $l['origem'] !== 'asaas');
        // 22/10/2026, "cliente quer pagar valor semanal" — Asaas
        // (installmentCount) só sabe cobrar com cadência mensal, então um
        // plano 'semanal' nunca pode virar cobrança real por lá (ver
        // includes/financeiro.php::finGerarPlanoParcelamentoVenda()).
        $planoPeriodicidade = $v['parcelamento_periodicidade'] ?: 'mensal';
        $podeGerarAsaasPosAssinatura = $v['etapa'] === 'vendido' && asaasConfigured() && $temParcelaLocalParaConverter && $planoPeriodicidade !== 'semanal';
        // 30/11/2026, venda #127 — sobrou só a entrada (parcelas todas
        // canceladas): deixa refazer as parcelas direto no Asaas.
        $semParcelaAtiva = !array_filter($lancamentosAtivosVenda, fn($l) => (int)$l['parcela_numero'] > 0);
        $podeRefazerAsaas = $v['etapa'] === 'vendido' && asaasConfigured() && $semParcelaAtiva && $lancamentosAtivosVenda
            && ($v['tipo_contrato'] ?? 'venda') !== 'locacao';
    ?>
    <?php if ($lancamentosVenda): ?>
        <?php if ($planoPeriodicidade === 'semanal'): ?>
            <p><span class="badge">📅 Parcela semanal</span></p>
        <?php endif; ?>
        <?php
            // 30/11/2026, "como podemos verificar se gerou" — quantas parcelas
            // ativas estão de verdade no Asaas e quantas só no sistema.
            $qtdNoAsaas = count(array_filter($lancamentosAtivosVenda, fn($l) => (int)$l['parcela_numero'] > 0 && $l['origem'] === 'asaas'));
            $qtdSoSistema = count(array_filter($lancamentosAtivosVenda, fn($l) => (int)$l['parcela_numero'] > 0 && $l['origem'] !== 'asaas'));
        ?>
        <p>
            <span class="badge <?= $qtdNoAsaas ? 'badge-ok' : '' ?>">🏦 No Asaas: <?= $qtdNoAsaas ?> parcela(s)</span>
            <span class="badge <?= $qtdSoSistema ? 'badge-aviso' : '' ?>">📒 Só no sistema: <?= $qtdSoSistema ?> parcela(s)</span>
        </p>
        <table class="tabela-oportunidades">
            <thead><tr><th>Parcela</th><th>Vencimento</th><th>Valor</th><th>Status</th><th>Onde</th></tr></thead>
            <tbody>
            <?php foreach ($lancamentosVenda as $l): ?>
                <tr>
                    <td><?= (int)$l['parcela_numero'] === 0 ? 'Entrada' : "{$l['parcela_numero']}/{$l['parcela_total']}" ?></td>
                    <td><?= $l['data_vencimento'] ? date('d/m/Y', strtotime($l['data_vencimento'])) : '—' ?></td>
                    <td>R$ <?= number_format((float)$l['valor'], 2, ',', '.') ?></td>
                    <td><span class="badge"><?= e($l['status']) ?></span></td>
                    <td data-label="Onde"><?= $l['origem'] === 'asaas' ? '🏦 Asaas' : '📒 Só no sistema' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
    <?php if ($lancamentosAtivosVenda): ?>
        <p>
            <small>Plano já gerado e lançado no financeiro. Precisa corrigir número de parcelas/valor antes de
               assinar o contrato? Cancele o plano atual (nunca apaga o histórico acima, só marca como cancelado —
               e pede confirmação no Asaas também, se for o caso) e gere outro embaixo.</small>
        </p>
        <form method="post" onsubmit="return confirmarAcao(this, 'Cancelar o parcelamento atual? Os lançamentos pendentes (entrada/parcelas) viram \'cancelado\' — nunca apagados, só saem do fluxo de cobrança. Lançamento já PAGO não é afetado.')">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="cancelar_parcelamento">
            <button type="submit" class="chip-acao perigo">🚫 Cancelar parcelamento atual (pra gerar outro)</button>
        </form>
        <?php if (asaasConfigured() && array_filter($lancamentosAtivosVenda, fn($l) => $l['origem'] === 'asaas')): ?>
            <form method="post" style="margin-top:10px">
                <?= csrfField() ?>
                <input type="hidden" name="acao" value="sincronizar_parcelas_asaas">
                <button type="submit" class="chip-acao">🔄 Sincronizar parcelas com o Asaas</button>
                <small style="display:block;margin-top:4px">Puxa agora quais parcelas já foram pagas no Asaas (o sistema também faz isso sozinho a cada 30 min).</small>
            </form>
        <?php endif; ?>
        <?php if ($v['etapa'] === 'vendido' && asaasConfigured()): ?>
            <form method="post" style="margin-top:10px">
                <?= csrfField() ?>
                <input type="hidden" name="acao" value="conferir_asaas">
                <button type="submit" class="chip-acao">🔎 Conferir no Asaas</button>
                <small style="display:block;margin-top:4px">Pergunta agora ao Asaas quais cobranças existem pra esse comprador (só consulta, não muda nada).</small>
            </form>
        <?php endif; ?>
        <?php if (!empty($conferenciaAsaas) && $conferenciaAsaas['ok']): ?>
            <?php
                $cobAtivas = array_filter($conferenciaAsaas['cobrancas'], fn($c) => !in_array($c['status'], ['REFUNDED', 'DELETED'], true));
                $cobParcel = array_filter($cobAtivas, fn($c) => $c['parcelamento']);
            ?>
            <div class="alerta-info" style="margin-top:12px" id="conferencia-asaas">
                <?php if (!$conferenciaAsaas['clientes']): ?>
                    <b>🔎 O comprador não foi achado no Asaas</b> (pelo CPF ou pelos lançamentos) — nenhuma cobrança gerada lá.
                <?php elseif (!$cobAtivas): ?>
                    <b>🔎 O comprador existe no Asaas, mas não tem nenhuma cobrança</b> — nada foi gerado.
                <?php else: ?>
                    <b>🔎 No Asaas hoje:</b> <?= count($cobAtivas) ?> cobrança(s), <?= count($cobParcel) ?> delas de parcelamento.
                    <?php if (!$cobParcel): ?> <b>Nenhuma parcela foi gerada lá.</b><?php endif; ?>
                <?php endif; ?>
            </div>
            <?php if ($cobAtivas): ?>
                <table class="tabela-oportunidades">
                    <thead><tr><th>Cobrança</th><th>Vencimento</th><th>Valor</th><th>Status no Asaas</th><th>No sistema</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($cobAtivas as $c): ?>
                        <tr>
                            <td><?= $c['parcelamento'] ? 'Parcela ' . ($c['parcela'] ?: '?') : 'Avulsa' ?><br><small><?= e(mb_substr($c['descricao'], 0, 60)) ?></small></td>
                            <td><?= $c['vencimento'] ? date('d/m/Y', strtotime($c['vencimento'])) : '—' ?></td>
                            <td>R$ <?= number_format($c['valor'], 2, ',', '.') ?></td>
                            <td><?= e($c['status']) ?></td>
                            <td><?= $c['nesta_venda'] ? '✅ ligada a esta venda' : '⚠️ não ligada' ?></td>
                            <td><?php if ($c['link']): ?><a class="btn" href="<?= e($c['link']) ?>" target="_blank" rel="noopener">Ver no Asaas</a><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($podeRefazerAsaas): ?>
            <div class="alerta-info" id="refazer-asaas" style="margin-top:14px">
                <b>⚠️ Essa venda está sem parcelas</b> — só a entrada continua ativa. Confira os números e gere as parcelas direto no Asaas
                (o comprador paga por boleto mensal, com QR Pix no próprio boleto). A entrada não é mexida.
            </div>
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="acao" value="previa_asaas">
                <div class="grid-2">
                    <div>
                        <label>Número de parcelas</label>
                        <input type="number" name="refazer_qtd" min="1" required value="<?= e((string)($v['parcelamento_qtd_parcelas'] ?: '')) ?>">
                        <label>Valor de cada parcela (R$)</label>
                        <input type="text" name="refazer_valor" inputmode="decimal" required value="<?= e($v['parcelamento_valor_parcela'] ? number_format((float)$v['parcelamento_valor_parcela'], 2, ',', '.') : '') ?>">
                    </div>
                    <div>
                        <label>Vencimento da 1ª parcela</label>
                        <?php $rqData = (string)($v['parcelamento_primeira_parcela_data'] ?? ''); if ($rqData < date('Y-m-d')) $rqData = ''; ?>
                        <input type="date" name="refazer_data" required min="<?= date('Y-m-d') ?>" value="<?= e($rqData) ?>">
                        <small>Hoje ou depois — o Asaas não aceita data no passado.</small>
                    </div>
                </div>
                <button type="submit">👁️ Ver prévia das cobranças no Asaas</button>
            </form>
        <?php elseif ($v['etapa'] === 'vendido' && asaasConfigured() && $temParcelaLocalParaConverter && $planoPeriodicidade === 'semanal'): ?>
            <p style="margin-top:14px">
                <small>⚠️ Esse plano é semanal — o Asaas só sabe cobrar com cadência mensal
                   (`installmentCount`), então essa conversão fica indisponível. O plano continua
                   só como registro local no financeiro.</small>
            </p>
        <?php elseif ($podeGerarAsaasPosAssinatura): ?>
            <p style="margin-top:14px">
                <small>Contrato já assinado — agora dá pra transformar as parcelas acima em cobrança real,
                   que o comprador paga por boleto mensal (com QR Pix). A entrada continua como está, nunca passa por
                   aqui.</small>
            </p>
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="acao" value="previa_asaas">
                <?php if ((string)($v['parcelamento_primeira_parcela_data'] ?? '') < date('Y-m-d')): ?>
                    <p class="alerta-info" style="margin:8px 0">A 1ª parcela do plano (<?= $v['parcelamento_primeira_parcela_data'] ? date('d/m/Y', strtotime($v['parcelamento_primeira_parcela_data'])) : '—' ?>) já passou — o Asaas não aceita data no passado. Escolha a nova data:</p>
                    <input type="hidden" name="refazer_qtd" value="<?= e((string)($v['parcelamento_qtd_parcelas'] ?: '')) ?>">
                    <input type="hidden" name="refazer_valor" value="<?= e($v['parcelamento_valor_parcela'] ? number_format((float)$v['parcelamento_valor_parcela'], 2, ',', '.') : '') ?>">
                    <label>Vencimento da 1ª parcela no Asaas</label>
                    <input type="date" name="refazer_data" required min="<?= date('Y-m-d') ?>" style="max-width:240px">
                <?php endif; ?>
                <button type="submit">👁️ Ver prévia das cobranças no Asaas</button>
                <small style="display:block;margin-top:6px">Nada vai pro Asaas até você conferir e confirmar na prévia.</small>
            </form>
        <?php endif; ?>
        <?php if (!empty($previaAsaas)) include __DIR__ . '/_previa_asaas.php'; ?>
    <?php elseif (!$v['oportunidade_id']): ?>
        <p><small>⏳ Vincule um veículo da frota antes de gerar o parcelamento.</small></p>
    <?php else: ?>
        <?php if ($lancamentosVenda): ?>
            <p><small>✅ Parcelamento anterior cancelado — pode gerar um novo abaixo.</small></p>
        <?php endif; ?>
        <?php
            // 07/11/2026, venda #196 — o formulário vinha vazio e a entrada
            // podia sair diferente do contrato. Já vem com a soma do card
            // "Entrada em partes" e os termos do parcelamento salvos.
            $partesPlano = listarEntradaPartesVenda($id);
            $somaPartesPlano = array_sum(array_map(fn($p) => (float)$p['valor'], $partesPlano));
            $fmtPlano = fn($n) => $n > 0 ? number_format((float)$n, 2, ',', '.') : '';
        ?>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="gerar_parcelamento">
            <?php if ($partesPlano): ?>
                <p class="alerta-info" style="margin:0 0 10px">A entrada sai igual ao card "Entrada em partes": 1 lançamento por parte, na data combinada, como <b>pendente</b>
                    (<?= implode(' + ', array_map(fn($p) => 'R$ ' . number_format((float)$p['valor'], 2, ',', '.') . ($p['data_prevista'] ? ' em ' . date('d/m/Y', strtotime($p['data_prevista'])) : ''), $partesPlano)) ?>).
                    O financeiro marca como pago quando o dinheiro cair.</p>
            <?php endif; ?>
            <div class="grid-2">
                <div>
                    <label>Valor de entrada (R$) — deixe 0 se não houver</label>
                    <input type="text" name="valor_entrada" inputmode="decimal" placeholder="0,00" value="<?= e($fmtPlano($somaPartesPlano ?: (float)($v['valor_pago_contratacao'] ?? 0))) ?>">
                    <label>Número de parcelas</label>
                    <input type="number" name="num_parcelas" min="1" required value="<?= e((string)($v['parcelamento_qtd_parcelas'] ?: '')) ?>">
                </div>
                <div>
                    <label>Valor de cada parcela (R$)</label>
                    <input type="text" name="valor_parcela" inputmode="decimal" required placeholder="0,00" value="<?= e($fmtPlano((float)($v['parcelamento_valor_parcela'] ?? 0))) ?>">
                    <label>Vencimento da 1ª parcela</label>
                    <input type="date" name="primeira_parcela_data" required value="<?= e((string)($v['parcelamento_primeira_parcela_data'] ?? '')) ?>">
                </div>
            </div>
            <label>Periodicidade das parcelas</label>
            <label style="font-weight:normal;display:inline-flex;align-items:center;gap:4px;margin-right:16px">
                <input type="radio" name="periodicidade" value="mensal" checked> Mensal
            </label>
            <label style="font-weight:normal;display:inline-flex;align-items:center;gap:4px">
                <input type="radio" name="periodicidade" value="semanal"> Semanal
            </label>
            <p><small>Isso gera só o registro local, pra conferir os números antes de assinar o contrato.
               <?= asaasConfigured() ? 'A cobrança real pelo Asaas (boleto mensal) fica disponível depois que o contrato for assinado — só pra plano mensal, o Asaas não cobra em cadência semanal.' : 'Asaas não configurado — fica só registrado no financeiro do CRM.' ?></small></p>
            <button type="submit">Gerar plano de parcelamento</button>
        </form>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="grid-2" data-passo="8" data-aba="📅 Andamento">
    <div class="card">
        <h3>Próxima ação</h3>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="atualizar_proxima_acao">
            <label>Responsável</label>
            <select name="responsavel_id">
                <?php if (perfilVeTudo() || !$v['responsavel_id']): ?><option value="">— sem responsável —</option><?php endif; ?>
                <?php $respNaLista = false; foreach ($usuarios as $u): if ((int)$v['responsavel_id'] === (int)$u['id']) $respNaLista = true; ?>
                    <option value="<?= (int)$u['id'] ?>" <?= (int)$v['responsavel_id'] === (int)$u['id'] ? 'selected' : '' ?>>
                        <?= e($u['nome']) ?> (<?= e($u['perfil']) ?>)
                    </option>
                <?php endforeach; ?>
                <?php if ($v['responsavel_id'] && !$respNaLista):
                    $stRespAt = $db->prepare("SELECT nome FROM usuarios WHERE id = ?"); $stRespAt->execute([(int)$v['responsavel_id']]); ?>
                    <option value="<?= (int)$v['responsavel_id'] ?>" selected><?= e((string)($stRespAt->fetchColumn() ?: 'usuário #' . (int)$v['responsavel_id'])) ?> (inativo)</option>
                <?php endif; ?>
            </select>
            <label>Descrição da próxima ação</label>
            <input type="text" name="proxima_acao" value="<?= e($v['proxima_acao'] ?? '') ?>" placeholder="Ex: ligar às 15h">
            <label>Data/hora</label>
            <input type="datetime-local" name="proxima_acao_em"
                   value="<?= $v['proxima_acao_em'] ? str_replace(' ', 'T', substr($v['proxima_acao_em'], 0, 16)) : '' ?>">
            <button type="submit">Salvar</button>
        </form>
    </div>

    <div class="card">
        <h3>Mudar etapa</h3>
        <?php if (in_array($v['etapa'], ETAPAS_VENDA_ATIVAS, true)): ?>
            <form method="post" onsubmit="return confirmarAcao(this, 'Marcar este lead como NÃO QUALIFICADO? Ele sai do funil (dá pra ver depois em ❌ Encerradas).');" style="margin-bottom:12px">
                <?= csrfField() ?>
                <input type="hidden" name="acao" value="nao_qualificado">
                <label>⚪ Cliente não qualificado — motivo</label>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                    <input type="text" name="motivo" required list="motivos-nq" placeholder="Ex: sem entrada, só pesquisando..." style="flex:1;min-width:180px;margin:0">
                    <datalist id="motivos-nq">
                        <option value="Sem entrada">
                        <option value="Entrada abaixo do mínimo">
                        <option value="Só pesquisando, sem intenção de compra">
                        <option value="Não responde mais">
                        <option value="Fora da região">
                    </datalist>
                    <button type="submit" class="perigo" style="margin:0;width:auto">⚪ Não qualificado</button>
                </div>
            </form>
            <hr>
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="acao" value="mudar_etapa">
                <label>Nova etapa</label>
                <select name="etapa_nova" required>
                    <?php foreach (['qualificacao_ia', 'crm_preenchido', 'negociacao', 'contrato_enviado', 'vendido'] as $et): ?>
                        <option value="<?= e($et) ?>" <?= $v['etapa'] === $et ? 'selected' : '' ?>><?= e(etapaVendaLabel($et)) ?></option>
                    <?php endforeach; ?>
                </select>
                <label>Observação</label>
                <input type="text" name="observacao" placeholder="Opcional">
                <?php if (!$contratoVendaAssinado): ?>
                    <small style="display:block;color:var(--texto-fraco)">"Vendido" é marcado sozinho quando o contrato é assinado.</small>
                    <?php if (($_SESSION['admin_perfil'] ?? '') === 'super_admin'): ?>
                    <label style="display:flex;gap:6px;align-items:center;font-weight:400"><input type="checkbox" name="confirmar_sem_contrato" value="1" style="width:auto"> Contrato assinado fora do sistema (papel) — permitir marcar Vendido</label>
                    <?php endif; ?>
                <?php endif; ?>
                <button type="submit">Confirmar</button>
            </form>

            <hr>
            <form method="post" onsubmit="return confirmarAcao(this, 'Cancelar esta negociação? O veículo volta a ficar disponível pra uma nova venda.');">
                <?= csrfField() ?>
                <input type="hidden" name="acao" value="cancelar_venda">
                <label>Motivo do cancelamento (obrigatório)</label>
                <input type="text" name="motivo" required placeholder="Ex: comprador desistiu, não fechou preço...">
                <?php if ($contratoVendaAssinado): ?>
                    <label>🔑 Sua senha (contrato já assinado — fica registrado na auditoria)</label>
                    <input type="password" name="senha_confirmacao" required autocomplete="current-password">
                <?php endif; ?>
                <button type="submit" class="perigo">Cancelar negociação</button>
            </form>
        <?php elseif ($v['etapa'] === 'vendido'): ?>
            <p>✅ Vendido<?= $v['data_venda'] ? ' em ' . date('d/m/Y', strtotime($v['data_venda'])) : '' ?>.</p>
            <?php if (!$contratoVendaAssinado && ($_SESSION['admin_perfil'] ?? '') === 'super_admin'): ?>
                <div class="alerta-erro" style="margin:8px 0">⚠️ Marcado como Vendido <strong>sem contrato assinado</strong>.</div>
                <form method="post" onsubmit="return confirmarAcao(this, 'Desfazer o Vendido? A negociação volta pra etapa anterior e a comissão automática é cancelada. As parcelas continuam como estão.');">
                    <?= csrfField() ?>
                    <input type="hidden" name="acao" value="desfazer_vendido">
                    <button type="submit">↩️ Desfazer "Vendido" (marcado por engano)</button>
                </form>
            <?php endif; ?>
            <hr>
            <?php $reservasVenda = carroReservaListarDaVenda((int)$id);
                  $reservaAndamento = array_values(array_filter($reservasVenda, fn($rv) => in_array($rv['status'], ['pendente', 'ativa'], true))); ?>
            <p style="margin:0 0 6px"><strong>🔑 Carro reserva</strong> — o banco tomou o carro do cliente (busca e apreensão)? Libere outro da frota, temporário ou troca definitiva, com termo assinado na tela.
                <?php if ($reservaAndamento): ?><br><span class="badge badge-aviso"><?= e(CARRO_RESERVA_STATUS[$reservaAndamento[0]['status']]) ?>: <?= e(trim($reservaAndamento[0]['res_marca'] . ' ' . $reservaAndamento[0]['res_modelo'] . ' ' . strtoupper((string)$reservaAndamento[0]['res_placa']))) ?></span><?php endif; ?></p>
            <a class="btn" href="/admin/carro_reserva.php?venda=<?= (int)$id ?>">🔑 <?= $reservaAndamento ? 'Abrir carro reserva' : 'Carro reserva' ?><?= $reservasVenda && !$reservaAndamento ? ' (' . count($reservasVenda) . ' no histórico)' : '' ?></a>
            <hr>
            <!-- 19/09/2026, "temos aquele problema de cliente devolver
                 veiculo agente vende para outro" — antes disso não existia
                 NENHUM jeito de reabrir um veículo já 'vendido' pra uma
                 nova venda: listarFrotaDisponivelParaVenda()/
                 veiculoDisponivelParaVenda() (includes/vendas.php) sempre
                 excluíam qualquer veículo com venda em etapa='vendido', e
                 esta tela só mostrava o botão de cancelar quando a etapa
                 ainda era negociacao/contrato_enviado. Reusa a MESMA ação
                 'cancelar_venda'/etapa 'cancelada' de sempre (nunca inventa
                 uma etapa nova só pra isso) — mudarEtapaVenda() já cancela
                 as parcelas futuras pendentes (includes/financeiro.php::
                 finCancelarLancamentosPendentesVenda()) e, uma vez
                 'cancelada', o veículo passa a bater de novo no critério de
                 "disponível" das duas funções acima, sem precisar de
                 nenhuma mudança nelas. -->
            <form method="post" onsubmit="return confirmarAcao(this, 'Registrar devolução deste veículo? O comprador devolveu o carro — as parcelas futuras ainda pendentes serão canceladas no financeiro (o que já foi pago continua como receita), e o veículo volta a ficar disponível pra uma nova venda.');">
                <?= csrfField() ?>
                <input type="hidden" name="acao" value="cancelar_venda">
                <label>Motivo da devolução (obrigatório)</label>
                <input type="text" name="motivo" required placeholder="Ex: comprador devolveu o veículo, inadimplência...">
                <?php if ($contratoVendaAssinado): ?>
                    <label>🔑 Sua senha (contrato já assinado — fica registrado na auditoria)</label>
                    <input type="password" name="senha_confirmacao" required autocomplete="current-password">
                <?php endif; ?>
                <button type="submit" class="perigo">🔙 Registrar devolução do veículo</button>
            </form>
        <?php elseif (in_array($v['etapa'], ['whatsapp', 'qualificacao_ia'], true)): ?>
            <p>🤖 Ainda em qualificação pela IA (<?= e(etapaVendaLabel($v['etapa'])) ?>) — assim que terminar, vira negociação
               automaticamente e aparece aqui pra mudar de etapa.</p>
        <?php else: ?>
            <p>Negociação encerrada — <?= e(etapaVendaLabel($v['etapa'])) ?><?= $v['motivo_cancelamento'] ? ': ' . e($v['motivo_cancelamento']) : ($v['motivo_perda'] ? ': ' . e($v['motivo_perda']) : '') ?>.</p>
            <?php if ($v['etapa'] === 'cancelada' && ($_SESSION['admin_perfil'] ?? '') !== 'supervisor'): ?>
                <form method="post" onsubmit="return confirmarAcao(this, 'Reativar esta negociação? Ela volta pra etapa em que estava antes do cancelamento.');">
                    <?= csrfField() ?>
                    <input type="hidden" name="acao" value="reabrir_venda">
                    <button type="submit">↩️ Reativar negociação</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<div class="card" data-passo="8" data-aba="📅 Andamento">
    <h3>Histórico de etapas</h3>
    <?php if (!$historico): ?>
        <p><small>Sem histórico ainda.</small></p>
    <?php endif; ?>
    <?php foreach ($historico as $h): ?>
        <div class="historico-item">
            <div class="quando"><?= date('d/m/Y H:i', strtotime($h['created_at'])) ?> — <?= e($h['responsavel_nome'] ?? 'sistema') ?></div>
            <?= e($h['etapa_anterior'] ?: '(criação)') ?> → <strong><?= e(etapaVendaLabel($h['etapa_nova'])) ?></strong>
            <?= $h['observacao'] ? '— ' . historicoComLinks($h['observacao']) : '' ?>
        </div>
    <?php endforeach; ?>
</div>

<?php
// 04/11/2026, "cancela pode aparecer outro comprador mais sempre manter
// histórico" — outras negociações (anteriores ou não) do MESMO veículo,
// nunca apagadas: cada comprador continua com a sua venda/histórico.
$outrasNegociacoes = [];
if ($v['oportunidade_id']) {
    $stON = $db->prepare("SELECT id, etapa, comprador_nome, comprador_telefone, motivo_cancelamento, preco_venda, created_at, tipo_contrato
                          FROM vendas WHERE oportunidade_id = ? AND id != ? ORDER BY id DESC");
    $stON->execute([(int)$v['oportunidade_id'], $id]);
    $outrasNegociacoes = $stON->fetchAll();
}
?>
<?php if ($outrasNegociacoes): ?>
<div class="card" data-passo="8" data-aba="📅 Andamento">
    <h3>📜 Outros compradores deste veículo (<?= count($outrasNegociacoes) ?>)</h3>
    <table class="tabela-oportunidades">
        <thead><tr><th>Comprador</th><th>Situação</th><th>Preço</th><th>Aberta em</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($outrasNegociacoes as $on): ?>
            <tr>
                <td><?= e($on['comprador_nome'] ?: ($on['comprador_telefone'] ?: '— sem comprador')) ?></td>
                <td><?= e(etapaVendaLabel($on['etapa'], $on['tipo_contrato'] ?? 'venda')) ?><?= ($on['etapa'] === 'cancelada' && $on['motivo_cancelamento']) ? '<br><small>' . e($on['motivo_cancelamento']) . '</small>' : '' ?></td>
                <td><?= $on['preco_venda'] ? 'R$ ' . number_format((float)$on['preco_venda'], 2, ',', '.') : '—' ?></td>
                <td><?= e(date('d/m/Y', strtotime($on['created_at']))) ?></td>
                <td><a class="btn" href="/admin/venda.php?id=<?= (int)$on['id'] ?>">Abrir venda #<?= (int)$on['id'] ?></a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<?php
// 10/12/2026 — garantia de motor/câmbio (manutenção obrigatória do termo).
$avGarantia = veiculoGarantiaDaVenda((int)$id);
$mntGar = $avGarantia ? veiculoManutencao($avGarantia) : null;
$sitGar = $avGarantia ? veiculoGarantiaSituacao($avGarantia) : null;
if ($avGarantia && $mntGar && $sitGar): $prazoGar = veiculoGarantiaPrazoAte($avGarantia, $mntGar); ?>
<div class="card" id="garantia" data-passo="7" data-aba="🚗 Veículo">
    <h3>🛡️ Garantia de motor e câmbio</h3>
    <table class="sem-cards">
        <tr><td>Manutenção exigida</td><td style="color:var(--vermelho);font-weight:600"><?= e(implode(' · ', veiculoManutencaoRotulos($mntGar))) ?></td></tr>
        <tr><td>Prazo</td><td><?= $prazoGar ? 'até ' . date('d/m/Y', strtotime($prazoGar)) : '—' ?><?= !empty($mntGar['prazo_km']) ? ' ou ' . number_format((int)$mntGar['prazo_km'], 0, ',', '.') . ' km' : '' ?></td></tr>
        <?php if (!empty($mntGar['garantia_dias'])): ?><tr><td>Garantia</td><td><?= (int)$mntGar['garantia_dias'] ?> dias a partir da retirada (<?= date('d/m/Y', strtotime((string)$avGarantia['termo_assinado_em'])) ?>)</td></tr><?php endif; ?>
        <tr><td>Comprovante</td><td>
            <?php if (!empty($avGarantia['garantia_comprovante_msg_id'])): ?>
                📷 recebido na Ouvidoria em <?= date('d/m/Y H:i', strtotime((string)$avGarantia['garantia_comprovante_em'])) ?>
                · <a href="/admin/ver_comprovante_garantia.php?id=<?= (int)$avGarantia['id'] ?>" target="_blank">ver arquivo</a>
                <?php if (($_SESSION['admin_perfil'] ?? '') === 'super_admin' && !empty($v['comprador_telefone'])): ?> · <a href="/admin/ouvidoria_inbox.php?telefone=<?= e(rawurlencode((string)$v['comprador_telefone'])) ?>">ver conversa</a><?php endif; ?>
            <?php else: ?>
                ainda não recebido — o cliente manda pelo WhatsApp da Ouvidoria: <?= e(veiculoNumeroOuvidoria()) ?>
            <?php endif; ?>
        </td></tr>
        <tr><td>Situação</td><td><span class="badge badge-<?= e($sitGar['classe']) ?>"><?= e($sitGar['rotulo']) ?></span>
            <?php if (($avGarantia['garantia_obs'] ?? '') !== '' && $sitGar['codigo'] === 'recusada'): ?><br><small>Motivo: <?= e($avGarantia['garantia_obs']) ?></small><?php endif; ?></td></tr>
    </table>
    <?php if (($_SESSION['admin_perfil'] ?? '') !== 'supervisor' && !empty($avGarantia['garantia_comprovante_msg_id']) && $sitGar['codigo'] !== 'validada'): ?>
        <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:10px;align-items:flex-end">
            <form method="post" onsubmit="return confirmarAcao(this, 'Validar a garantia de motor e câmbio desse cliente?');">
                <?= csrfField() ?><input type="hidden" name="acao" value="garantia_decidir"><input type="hidden" name="decisao" value="validar">
                <input type="hidden" name="avaliacao_id" value="<?= (int)$avGarantia['id'] ?>">
                <button type="submit" style="min-height:44px;background:var(--verde)">✅ Validar garantia</button>
            </form>
            <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;flex:1;min-width:240px">
                <?= csrfField() ?><input type="hidden" name="acao" value="garantia_decidir"><input type="hidden" name="decisao" value="recusar">
                <input type="hidden" name="avaliacao_id" value="<?= (int)$avGarantia['id'] ?>">
                <input type="text" name="obs" required maxlength="300" placeholder="Motivo da recusa (ex: nota sem troca do câmbio)" style="flex:1;min-width:180px;margin:0">
                <button type="submit" class="perigo" style="min-height:44px">❌ Recusar</button>
            </form>
        </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($v['oportunidade_id']): ?>
<div class="card" data-passo="7" data-aba="🚗 Veículo">
    <h3>🔍 Checklist de vistoria do veículo</h3>
    <?php if ($avaliacoesVeiculo): ?>
        <table>
            <thead><tr><th>Tipo</th><th>Status</th><th>Condição</th><th>Avaliador</th><th>Criada em</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($avaliacoesVeiculo as $a):
                $scoreLinha = veiculoAvaliacaoScore(listarItensAvaliacao((int)$a['id']));
            ?>
                <tr>
                    <td><?= $a['tipo'] === 'venda' ? '🛒 Venda' : '🚗 Compra' ?><?php if (!empty($a['outro_cadastro_id'])): ?><br><small title="Mesma placa, outro cadastro do mesmo carro">🔗 feita no <a href="/admin/oportunidade.php?id=<?= (int)$a['outro_cadastro_id'] ?>">cadastro #<?= (int)$a['outro_cadastro_id'] ?></a></small><?php endif; ?></td>
                    <td><?= match ($a['status']) { 'concluida' => '✅ Concluída', 'em_andamento' => '🔧 Em andamento', default => '⏳ Pendente' } ?></td>
                    <td>
                        <?php if ($scoreLinha['percentual'] !== null): ?>
                            <span class="badge <?= veiculoAvaliacaoClasseBadgeScore($scoreLinha['percentual']) ?>" title="<?= e($scoreLinha['resumo']) ?>"><?= (int)$scoreLinha['percentual'] ?>/100</span>
                            <br><small><?= e(veiculoAvaliacaoSugestaoRevenda($scoreLinha['percentual'])) ?></small>
                            <?php if ($scoreLinha['problema'] > 0): ?><br><small>⚠️ <?= (int)$scoreLinha['problema'] ?> item(ns) com ressalva</small><?php endif; ?>
                        <?php elseif ($a['status'] === 'concluida'): ?>
                            <small title="<?= e($scoreLinha['resumo']) ?>">⚠️ concluída sem item verificado</small>
                        <?php else: ?>
                            <small>—</small>
                        <?php endif; ?>
                    </td>
                    <td><?= $a['avaliador_nome'] ? e($a['avaliador_nome']) : '<em>não atribuído</em>' ?></td>
                    <td><?= date('d/m/Y H:i', strtotime($a['created_at'])) ?></td>
                    <td><a href="/admin/avaliacao.php?id=<?= (int)$a['id'] ?>">Abrir →</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php else: ?>
        <p><small>Nenhuma vistoria registrada ainda pra este veículo.</small></p>
    <?php endif; ?>
    <?php if ($_SESSION['admin_perfil'] !== 'supervisor'): ?>
        <form method="post" style="margin-top:10px">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="criar_avaliacao">
            <label>Tipo de veículo</label>
            <select name="tipo_veiculo" required>
                <option value="carro">🚗 Carro</option>
                <option value="moto">🏍️ Moto</option>
            </select>
            <?php if ($avaliadoresDisponiveis): ?>
            <label>Atribuir a</label>
            <select name="avaliador_id" required>
                <option value="">— escolha um avaliador —</option>
                <?php foreach ($avaliadoresDisponiveis as $u): ?>
                    <option value="<?= (int)$u['id'] ?>"><?= e($u['nome']) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit">+ Nova vistoria de entrega ao comprador</button>
            <?php else: ?>
            <p><small>⚠️ Nenhum avaliador cadastrado ainda — cadastre um usuário com perfil Avaliador em Usuários antes de criar a vistoria.</small></p>
            <?php endif; ?>
        </form>
    <?php endif; ?>
</div>
<?php endif; ?>

</main>
<?php include __DIR__ . '/_abas.php'; ?>
<?php include __DIR__ . '/_wizard_venda.php'; ?>
<script>
// 26/09/2026, "permita copia link para enviar sem depender da instância
// pois estamos com problemas" — mesmo padrão de admin/oportunidade.php:
// botão "📋 Copiar link" ao lado de todo link que hoje só sai automático
// pelo Z-API (wizard de documentos, assinatura do contrato), nunca depende
// de nenhuma instância, sempre funciona pro consultor/vendedor mandar
// manualmente pelo próprio WhatsApp se a instância estiver fora do ar.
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
</script>
<?php include __DIR__ . '/_pwa_register.php'; ?>
<?php $notifModulo = 'vendas'; include __DIR__ . '/_notify.php'; ?>
<?php include __DIR__ . '/_scroll_restore.php'; ?>
<?php include __DIR__ . '/_acao_popup.php'; ?>
<?php include __DIR__ . '/_confirm_dialog.php'; ?>
<?php include __DIR__ . '/_historico_modal.php'; ?>
<?php include __DIR__ . '/_zapi_status_vendas.php'; ?>
<?php if ($vendaTravada): ?>
<script>
// Trava visual (o servidor já bloqueia): desabilita os formulários das ações travadas.
(function () {
    var travadas = <?= json_encode(VENDA_ACOES_TRAVADAS) ?>;
    document.querySelectorAll('main form').forEach(function (f) {
        var a = f.querySelector('input[name=acao]');
        if (!a || travadas.indexOf(a.value) === -1) return;
        f.querySelectorAll('input:not([type=hidden]),select,textarea,button').forEach(function (el) { el.disabled = true; });
        f.style.opacity = '.55';
        f.title = 'Contrato fechado — dados travados';
    });
})();
</script>
<?php endif; ?>
</body>
</html>
