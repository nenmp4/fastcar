<?php
/**
 * Detalhe da oportunidade — histórico de etapas, conversa do WhatsApp,
 * resumo da IA e ações do consultor (próxima ação, mudar etapa,
 * marcar perdida). Toda mudança de etapa passa por mudarEtapa()/
 * marcarPerdida() (includes/oportunidades.php) — nunca UPDATE direto.
 */

require_once __DIR__ . '/_bootstrap.php';

$db = getDB();
$id = (int)($_GET['id'] ?? 0);

$stmtOp = $db->prepare("
    SELECT o.*, c.nome AS cliente_nome, c.telefone AS cliente_telefone, c.email AS cliente_email, c.cpf AS cliente_cpf,
           c.cidade, c.estado, c.canal_origem, c.campanha_origem, c.anuncio_origem,
           c.origem_ad_id_last, c.origem_atualizada_em
    FROM oportunidades o
    JOIN clientes c ON c.id = o.cliente_id
    WHERE o.id = ?
");
$stmtOp->execute([$id]);
$op = $stmtOp->fetch();

if (!$op) {
    http_response_code(404);
    exit('Oportunidade não encontrada.');
}

$erro = '';
$sucesso = '';
$marcaFeedback = null; // resultado de fipeValidarMarca() após salvar dados do veículo
$avisoDuplicidadeVeiculo = null; // buscarVeiculoAtivoPorPlaca() — 06/10/2026, ver bullet "evitar duplicar veiculo"
$formularioVeiculoRepetir = null; // preserva o que foi digitado enquanto espera confirmação

// Tipo de consulta ZapCar é configurável (22/09/2026, "da para deixar uma
// chave escolher tipo de consulta api mais em configurações") — nome/preço
// exibidos no card sempre refletem o que está escolhido em Configurações,
// nunca hardcoded "Consulta Veicular".
$zapcarServicoNomeAtivo = zapcarAtivo() ? zapcarNomeServico(zapcarServicoAtivo()) : '';
$zapcarPrecoAtivo = zapcarAtivo() ? zapcarPrecoServico(zapcarServicoAtivo()) : null;

const CONDICAO_PAGAMENTO_5050 = '50% na assinatura e 50% após a regularização dos documentos pendentes';
const COMPRA_ACOES_TRAVADAS = ['atualizar_veiculo', 'atualizar_contrato', 'gerar_contrato', 'gerar_contrato_preview',
    'excluir_contrato_preview', 'mudar_etapa', 'marcar_perdida', 'atualizar_nome_cliente', 'excluir_documento_staff',
    'confirmar_documento_staff', 'enviar_link_documentos', 'atualizar_proxima_acao', 'salvar_testemunha2', 'ler_consulta_debitos', 'salvar_valor_pago'];
// 30/10/2026, "todos contratos assinados não permitir editar as informações
// somente super admin" — trava também quando o contrato de compra já está
// assinado, mesmo antes da pasta fechar. Nesse caso ainda dá pra mudar a
// etapa só pra 'fechado' (completar documentos e fechar a pasta).
$compraContratoAssinado = (bool)getDB()->query("SELECT 1 FROM contratos WHERE oportunidade_id = " . (int)$id . " AND tipo = 'compra' AND status = 'assinado'")->fetchColumn();
$destravarAlvo = ['tipo' => 'oportunidade', 'id' => (int)$id];
$destravarAtivo = edicaoDestravada('oportunidade', (int)$id); // 20/11/2026 — liberado com senha do supervisor
// 29/12/2026, "cliente pasta fecha travar todos dados só senha" — vale pra
// todo perfil, super admin inclusive: pra corrigir, destrava com a senha
// (o super admin pode usar a própria).
$compraTravada = ($op['etapa'] === 'fechado' || $compraContratoAssinado) && !$destravarAtivo;
$compraAcoesTravadas = COMPRA_ACOES_TRAVADAS;
if ($compraTravada && $op['etapa'] !== 'fechado' && ($_POST['acao'] ?? '') === 'mudar_etapa' && ($_POST['etapa_nova'] ?? '') === 'fechado') {
    $compraAcoesTravadas = array_values(array_diff($compraAcoesTravadas, ['mudar_etapa']));
}
// Encerrar com contrato assinado continua possível pra qualquer um, mas pede
// a senha (checada no handler de marcar_perdida) e vai pra auditoria.
if ($compraTravada && $op['etapa'] !== 'fechado') {
    $compraAcoesTravadas = array_values(array_diff($compraAcoesTravadas, ['marcar_perdida']));
}
/**
 * Compra já fechada: grava o valor pago ao vendedor (valor_final + valor_ofertado)
 * e lança/atualiza a despesa no financeiro e a comissão (29/10/2026).
 */
function salvarValorPagoCompraFechada(int $opId, float $valor): void {
    $db = getDB();
    $db->prepare("UPDATE oportunidades SET valor_final = ?, valor_ofertado = ?, data_compra = COALESCE(data_compra, date(updated_at)), updated_at = datetime('now','localtime') WHERE id = ?")
       ->execute([$valor, $valor, $opId]);
    $st = $db->prepare("SELECT data_compra, fechado_por, responsavel_id FROM oportunidades WHERE id = ?");
    $st->execute([$opId]);
    $o = $st->fetch();
    $db->prepare("UPDATE fin_lancamentos SET valor = ? WHERE oportunidade_id = ? AND origem = 'fechamento_compra' AND status != 'cancelado'")
       ->execute([$valor, $opId]);
    finRegistrarDespesaCompraFechada($opId, $valor, (int)$_SESSION['admin_id'], $o['data_compra'] ?: null);
    finRegistrarComissaoCompraFechada($opId, $valor, (int)($o['responsavel_id'] ?: $o['fechado_por'] ?: 0) ?: null, $o['data_compra'] ?: null);
}
function documentoCompraJaEnviado(int $opId, string $tipo): bool {
    $st = getDB()->prepare("SELECT 1 FROM oportunidade_documentos WHERE oportunidade_id = ? AND tipo = ?
                            AND (COALESCE(arquivo_url,'') != '' OR COALESCE(drive_file_id,'') != '')");
    $st->execute([$opId, $tipo]);
    return (bool)$st->fetchColumn();
}

// 29/12/2026, "travar todos documentos depois de pasta fechada" + "subir
// procurações, tem deixar livre": pasta fechada só aceita os documentos
// pós-venda que ainda faltam (procuração, boleto e termo de quitação).
const COMPRA_DOCS_LIVRES_FECHADA = ['procuracao', 'boleto_quitacao', 'termo_quitacao'];
function documentoCompraUploadTravado(array $op, int $opId, string $tipo): bool {
    if (in_array($tipo, COMPRA_DOCS_LIVRES_FECHADA, true)) return false; // "deixar troca livre"
    if (documentoCompraJaEnviado($opId, $tipo)) return true;
    return $op['etapa'] === 'fechado' && !in_array($tipo, COMPRA_DOCS_LIVRES_FECHADA, true);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRF($_POST['csrf_token'] ?? '')) {
        $erro = 'Sessão expirada, recarregue a página e tente de novo.';
    } elseif (($_POST['acao'] ?? '') === 'destravar_edicao' && $_SESSION['admin_perfil'] !== 'supervisor') {
        $rD = destravarEdicaoComSenhaSupervisor('oportunidade', (int)$id, (int)($_POST['supervisor_id'] ?? 0), (string)($_POST['senha_supervisor'] ?? ''));
        if ($rD['ok']) { header('Location: /admin/oportunidade.php?id=' . (int)$id); exit; }
        $erro = $rD['erro'];
    } elseif ($_SESSION['admin_perfil'] === 'supervisor') {
        // Perfil de acompanhamento (15/09/2026, pedido José/Jean: "preciso
        // ter perfil de supervisão que vai acompanhar tudo que consultores
        // está fazendo") — vê tudo, mas não age em nome de ninguém.
        http_response_code(403);
        $erro = 'Perfil de supervisão só acompanha, não altera oportunidades.';
    } elseif ($compraTravada && in_array((string)($_POST['acao'] ?? ''), $compraAcoesTravadas, true)
              || ($compraTravada && ($_POST['acao'] ?? '') === 'upload_documento_staff' && documentoCompraUploadTravado($op, $id, (string)($_POST['tipo_documento'] ?? '')))) {
        // 27/10/2026, "todos contratos fechados não ter possibilidade de
        // alterar as informações" — compra fechada (contrato assinado) fica
        // travada; só com a senha de supervisor/super admin. Pendência pós-venda, vistoria,
        // anexar documento que ainda falta e reenviar/sincronizar continuam.
        http_response_code(403);
        $erro = '🔒 Contrato assinado — os dados não podem mais ser alterados. Pra corrigir, destrave com a senha do supervisor.';
        auditoriaRegistrar('edicao_bloqueada_contrato', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'oportunidade', $id,
            'Ação bloqueada: ' . (string)($_POST['acao'] ?? ''));
    } else {
        $acao = (string)($_POST['acao'] ?? '');
        if ($destravarAtivo && ($op['etapa'] === 'fechado' || $compraContratoAssinado)
            && in_array($acao, COMPRA_ACOES_TRAVADAS, true) && $acao !== 'marcar_perdida') {
            auditoriaRegistrar('edicao_contrato_assinado', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'oportunidade', $id,
                'Ação: ' . $acao . ($destravarAtivo ? " (liberado com senha de {$destravarAtivo['por']})" : ''));
        }
        try {
            if ($acao === 'atualizar_veiculo') {
                // 06/10/2026, achado real (screenshot) — oportunidade #272
                // ativa com a MESMA placa de um veículo já fechado/revendido
                // (Venda #31) — nenhum dos 3 pontos de CRIAR veículo cobria
                // isso, porque aqui a oportunidade já existe (veio por
                // telefone) e só a PLACA está sendo preenchida/salva depois.
                // Mesmo padrão warn-then-confirm de admin/veiculos.php —
                // nunca bloqueia (regra #3), só avisa; excluirOportunidadeId=$id
                // evita falso positivo contra a própria oportunidade.
                $placaPostVerificar = (string)($_POST['veiculo_placa'] ?? '');
                $duplicidadeVeiculoAchada = buscarVeiculoAtivoPorPlaca($placaPostVerificar, $id);
                if ($duplicidadeVeiculoAchada && empty($_POST['confirmar_duplicidade_veiculo'])) {
                    $avisoDuplicidadeVeiculo = $duplicidadeVeiculoAchada;
                    $formularioVeiculoRepetir = $_POST;
                } else {
                    $marca = clean((string)($_POST['veiculo_marca'] ?? ''));
                    $tiposVeiculoValidos = ['carro', 'moto', 'caminhao', 'outro'];
                    $tipoVeiculoPost = (string)($_POST['tipo_veiculo'] ?? '');
                    $tipoVeiculo = in_array($tipoVeiculoPost, $tiposVeiculoValidos, true) ? $tipoVeiculoPost : null;
                    $db->prepare("
                        UPDATE oportunidades
                        SET veiculo_marca = ?, veiculo_modelo = ?, veiculo_ano = ?, veiculo_placa = ?,
                            veiculo_renavam = ?, veiculo_chassi = ?, tipo_veiculo = ?, banco_financiamento = ?,
                            valor_parcela = ?, parcelas_restantes = ?, parcelas_atraso = ?, valor_pretendido = ?,
                            debito_ipva = ?, debito_licenciamento = ?, debito_multas = ?, debitos_veiculo_obs = ?,
                            debitos_existem = ?, debitos_referencias = ?,
                            updated_at = datetime('now','localtime')
                        WHERE id = ?
                    ")->execute([
                        $marca,
                        clean((string)($_POST['veiculo_modelo'] ?? '')),
                        clean((string)($_POST['veiculo_ano'] ?? '')),
                        clean((string)($_POST['veiculo_placa'] ?? '')),
                        clean((string)($_POST['veiculo_renavam'] ?? '')),
                        clean((string)($_POST['veiculo_chassi'] ?? '')),
                        $tipoVeiculo,
                        clean((string)($_POST['banco_financiamento'] ?? '')),
                        valorMonetario($_POST['valor_parcela'] ?? null),
                        $_POST['parcelas_restantes'] !== '' ? (int)$_POST['parcelas_restantes'] : null,
                        $_POST['parcelas_atraso'] !== '' ? (int)$_POST['parcelas_atraso'] : 0,
                        valorMonetario($_POST['valor_pretendido'] ?? null),
                        valorMonetario($_POST['debito_ipva'] ?? null),
                        valorMonetario($_POST['debito_licenciamento'] ?? null),
                        valorMonetario($_POST['debito_multas'] ?? null),
                        clean((string)($_POST['debitos_veiculo_obs'] ?? '')),
                        in_array($_POST['debitos_existem'] ?? '', ['0', '1'], true) ? (int)$_POST['debitos_existem'] : null,
                        ($_POST['debitos_existem'] ?? '') === '1' ? clean((string)($_POST['debitos_referencias'] ?? '')) : '',
                        $id,
                    ]);
                    // Só um sinal visual pro consultor — nunca sobrescreve o que
                    // foi digitado (regra do Jean: não inventar/corrigir por
                    // conta própria), a marca salva acima é sempre a literal.
                    if ($marca !== '') {
                        $marcaFeedback = fipeValidarMarca($marca);
                    }
                    $sucesso = 'Dados do veículo atualizados.';
                }
            } elseif ($acao === 'atualizar_contrato') {
                $db->prepare("
                    UPDATE oportunidades
                    SET valor_fipe_referencia = ?, valor_ofertado = ?, contrato_financiamento_numero = ?,
                        saldo_financiamento_atual = ?, terceiro_quitacao = ?, encargos_texto = ?,
                        pix_pagamento_cedente = ?, condicao_pagamento_cedente = ?, parcelas_pagas_fastcar_texto = ?, autoriza_uso_imagem = ?,
                        data_entrega_posse = ?, prazo_quitacao_meses = ?, updated_at = datetime('now','localtime')
                    WHERE id = ?
                ")->execute([
                    valorMonetario($_POST['valor_fipe_referencia'] ?? null),
                    valorMonetario($_POST['valor_ofertado'] ?? null),
                    clean((string)($_POST['contrato_financiamento_numero'] ?? '')),
                    valorMonetario($_POST['saldo_financiamento_atual'] ?? null),
                    clean((string)($_POST['terceiro_quitacao'] ?? '')),
                    clean((string)($_POST['encargos_texto'] ?? '')),
                    clean((string)($_POST['pix_pagamento_cedente'] ?? '')),
                    // 27/10/2026, "50% na assinatura e 50% após... ficar sempre documentos
                    // pendentes" — texto padrão fixo; "outra" mantém o texto livre.
                    (function () {
                        $opc = (string)($_POST['condicao_pagamento_opcao'] ?? '');
                        if ($opc === '5050') return CONDICAO_PAGAMENTO_5050;
                        if ($opc === '') return '';
                        return clean((string)($_POST['condicao_pagamento_cedente'] ?? ''));
                    })(),
                    clean((string)($_POST['parcelas_pagas_fastcar_texto'] ?? '')),
                    in_array($_POST['autoriza_uso_imagem'] ?? '', ['0', '1'], true) ? (int)$_POST['autoriza_uso_imagem'] : null,
                    $_POST['data_entrega_posse'] !== '' ? (string)$_POST['data_entrega_posse'] : null,
                    // Nunca mais que 24 meses (limite contratual, cláusula
                    // 5ª/1.3) — travado no servidor, não só no max="24" do
                    // input, mesmo padrão já usado pro prazo do contrato de
                    // venda (admin/venda.php).
                    $_POST['prazo_quitacao_meses'] !== '' ? min(240, max(1, (int)$_POST['prazo_quitacao_meses'])) : null, // 27/10/2026: sem teto de 24 — depende da financeira
                    $id,
                ]);
                // Valor escolhido na busca PlacaFIPE (e não editado à mão
                // depois) → entra no histórico FIPE do veículo.
                $fipeEscolhido = valorMonetario($_POST['fipe_valor_escolhido'] ?? null);
                $fipeSalvo = valorMonetario($_POST['valor_fipe_referencia'] ?? null);
                if ($fipeEscolhido && $fipeSalvo && abs($fipeEscolhido - $fipeSalvo) < 0.01) {
                    registrarConsultaFipe($id, (string)($_POST['fipe_placa'] ?? $op['veiculo_placa'] ?? ''), $fipeSalvo,
                        clean((string)($_POST['fipe_codigo'] ?? '')), clean((string)($_POST['fipe_descricao'] ?? '')),
                        clean((string)($_POST['fipe_mes_ref'] ?? '')), (int)$_SESSION['admin_id']);
                }
                $sucesso = 'Dados do contrato atualizados.';
                // 29/10/2026, "estou tentando colocar valor pago pra essa
                // compra, salvo e não vai": em compra JÁ fechada, o "Valor pago"
                // (valor_final) só era gravado no momento do fechamento — salvar
                // o valor ofertado depois não mexia nele. Agora sincroniza e
                // lança/atualiza a despesa no financeiro (e a comissão, se der).
                $valorPagoNovo = valorMonetario($_POST['valor_ofertado'] ?? null);
                if ($op['etapa'] === 'fechado' && $valorPagoNovo && $valorPagoNovo > 0) {
                    salvarValorPagoCompraFechada($id, $valorPagoNovo);
                    $sucesso = 'Dados do contrato atualizados — valor pago ao vendedor: R$ ' . number_format($valorPagoNovo, 2, ',', '.') . ' (lançado no financeiro).';
                }
            } elseif ($acao === 'salvar_valor_pago') {
                $valorPagoNovo = valorMonetario($_POST['valor_pago'] ?? null);
                if ($op['etapa'] !== 'fechado') {
                    $erro = 'Só dá pra lançar valor pago em compra já fechada.';
                } elseif (!$valorPagoNovo || $valorPagoNovo <= 0) {
                    $erro = 'Digite o valor pago ao vendedor.';
                } else {
                    salvarValorPagoCompraFechada($id, $valorPagoNovo);
                    $sucesso = 'Valor pago ao vendedor salvo: R$ ' . number_format($valorPagoNovo, 2, ',', '.') . ' — lançado no financeiro.';
                }
            } elseif ($acao === 'salvar_testemunha2') {
                // 02/10/2026, achado de acompanhamento: "ao pedir para gerar
                // contrato, selecione a 2ª testemunha" — mudou de lugar (do
                // card de financiamento pra junto do botão de gerar
                // contrato), então virou ação PRÓPRIA (nunca reaproveita
                // 'atualizar_contrato' — um form minúsculo só com esse select
                // não devia nunca escrever um UPDATE que toca valor_fipe/
                // valor_ofertado/pix/etc com string vazia e apagar o que já
                // tinha sido salvo). Só um id real de usuarios.id entra
                // (whitelist via listarUsuariosParaTestemunha() no HTML).
                $testemunha2Id = $_POST['testemunha2_usuario_id'] !== '' ? (int)$_POST['testemunha2_usuario_id'] : null;
                if ($testemunha2Id !== null && !buscarUsuario($testemunha2Id)) {
                    $testemunha2Id = null;
                }
                $db->prepare("UPDATE oportunidades SET testemunha2_usuario_id = ?, updated_at = datetime('now','localtime') WHERE id = ?")
                   ->execute([$testemunha2Id, $id]);
                $sucesso = 'Testemunha 2 atualizada.';
            } elseif ($acao === 'gerar_contrato') {
                $resultadoContrato = gerarEEnviarContratoCompra($id, (int)$_SESSION['admin_id']);
                if ($resultadoContrato['ok']) {
                    $sucesso = 'Contrato gerado e enviado pra assinatura.' . ($resultadoContrato['aviso'] ? ' ⚠️ ' . $resultadoContrato['aviso'] : '');
                } else {
                    $erro = $resultadoContrato['erro'];
                }
            } elseif ($acao === 'gerar_contrato_preview') {
                $resultadoContrato = gerarContratoCompraPreview($id, (int)$_SESSION['admin_id']);
                if ($resultadoContrato['ok']) {
                    $sucesso = 'Rascunho do contrato gerado — confira os dados antes de enviar pra assinatura.'
                        . ($resultadoContrato['aviso'] ? ' ⚠️ ' . $resultadoContrato['aviso'] : '');
                } else {
                    $erro = $resultadoContrato['erro'];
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
                // 06/10/2026 — achado real: cliente/testemunhas já assinaram de
                // verdade (ZapSign confirma), mas a tela continuava mostrando
                // "ainda não assinou" porque só o webhook ou o cron de 30min
                // (cron/zapsign_sync.php) atualizavam o status — nunca a própria
                // tela, que só lê o que já está salvo no banco. Botão "🔄
                // Atualizar status" chama a MESMA função do webhook/cron, sob
                // demanda, pra não precisar esperar.
                zapsignSincronizarContrato((int)($_POST['contrato_id'] ?? 0));
                $sucesso = 'Status do contrato atualizado com a ZapSign.';
            } elseif ($acao === 'atualizar_proxima_acao') {
                // 05/11/2026, "leads estão sumindo" — este form regravava o
                // responsável junto com a próxima ação, sem histórico: dono
                // bloqueado/inativo não aparecia no select, o campo vinha
                // "sem responsável" e salvar só a próxima ação tirava o lead
                // da carteira. Agora: sem o campo, ou vazio vindo de quem não
                // vê tudo, mantém o dono atual; toda troca grava histórico.
                $respAtual = $op['responsavel_id'] !== null ? (int)$op['responsavel_id'] : null;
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
                    UPDATE oportunidades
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
                    $db->prepare("INSERT INTO oportunidade_historico (oportunidade_id, etapa_anterior, etapa_nova, responsavel_id, observacao) VALUES (?, ?, ?, ?, ?)")
                       ->execute([$id, $op['etapa'], $op['etapa'], (int)$_SESSION['admin_id'],
                           'Responsável alterado no card "Próxima ação" por ' . (string)$_SESSION['admin_nome'] . ': de ' . $nomeResp($respAtual) . ' pra ' . $nomeResp($respNovo) . '.']);
                }
                $sucesso = 'Próxima ação atualizada.';
            } elseif ($acao === 'mudar_etapa') {
                mudarEtapa($id, (string)$_POST['etapa_nova'], (int)$_SESSION['admin_id'], clean((string)($_POST['observacao'] ?? '')));
                $sucesso = 'Etapa atualizada.';
            } elseif ($acao === 'marcar_perdida' && $compraContratoAssinado && !confirmarSenhaUsuarioLogado((string)($_POST['senha_confirmacao'] ?? ''))) {
                $erro = 'Senha incorreta — essa oportunidade tem contrato assinado, confirme com a sua senha pra encerrar.';
                auditoriaRegistrar('senha_confirmacao_falhou', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'oportunidade', $id,
                    'Encerrar oportunidade com contrato de compra assinado');
            } elseif ($acao === 'marcar_perdida') {
                if ($compraContratoAssinado) {
                    auditoriaRegistrar('contrato_assinado_cancelado', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'oportunidade', $id,
                        'Compra com contrato assinado encerrada. Motivo: ' . clean((string)($_POST['motivo'] ?? '')));
                }
                marcarPerdida($id, clean((string)($_POST['motivo'] ?? '')), (int)$_SESSION['admin_id'], !empty($_POST['sem_perfil']));
                $sucesso = 'Oportunidade encerrada.';
            } elseif ($acao === 'estoque_mostrar' || $acao === 'estoque_devolucao') {
                // 08/12/2026, "preciso desse veiculo para vender" — libera o carro pro
                // estoque direto da pasta (card "🚘 Este carro no estoque").
                if (($_SESSION['admin_perfil'] ?? '') !== 'super_admin') {
                    http_response_code(403);
                    $erro = 'Só o super admin libera carro pro estoque.';
                } elseif ($op['etapa'] !== 'fechado') {
                    $erro = 'Só carro com pasta fechada vai pro estoque.';
                } elseif ($acao === 'estoque_mostrar') {
                    $sitM = veiculoSituacaoEstoque($id);
                    if ($sitM['estado'] !== 'oculto') {
                        $erro = 'Esse carro não está oculto do estoque.';
                    } else {
                        ocultarVeiculosEstoque([$id], '', false);
                        getDB()->prepare("INSERT INTO oportunidade_historico (oportunidade_id, etapa_anterior, etapa_nova, responsavel_id, observacao) VALUES (?, 'fechado', 'fechado', ?, ?)")
                            ->execute([$id, (int)$_SESSION['admin_id'], 'Carro voltou pro estoque (estava oculto: ' . $sitM['motivo'] . ')']);
                        auditoriaRegistrar('veiculo_estoque_reexibido', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'oportunidade', $id, 'Motivo anterior: ' . $sitM['motivo']);
                        $sucesso = 'Carro de volta no estoque — já dá pra vender (botão "💰 Vender este carro").';
                    }
                } else {
                    $sitD = veiculoSituacaoEstoque($id);
                    if ($sitD['estado'] !== 'vendido') {
                        $erro = 'Esse carro não está vendido — nada a devolver.';
                    } else {
                        $rDev = registrarDevolucaoVeiculo((int)$sitD['venda']['id'], clean((string)($_POST['motivo'] ?? '')),
                            (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome']);
                        if ($rDev['ok']) $sucesso = 'Venda desfeita — o carro voltou pro estoque. Parcelas futuras foram canceladas; o que já foi pago continua.';
                        else $erro = $rDev['erro'];
                    }
                }
            } elseif ($acao === 'mover_para_vendas') {
                // 28/10/2026 — cliente quer COMPRAR um veículo: sai da compra, vira negociação de vendas.
                $rMov = moverOportunidadeParaVendas($id, (int)$_SESSION['admin_id'], 'Movido manualmente do funil de compra');
                if (!empty($rMov['ok'])) $sucesso = 'Movido pra vendas — negociação #' . $rMov['venda_id'] . ' (já foi pro rodízio dos vendedores).';
                else $erro = 'Não deu pra mover pra vendas: ' . ($rMov['erro'] ?? 'erro desconhecido');
            } elseif ($acao === 'enviar_link_documentos') {
                $token = getOuCriarTokenDocumentos($id);
                $baseUrl = getConfig('app_base_url') ?: (($_SERVER['HTTPS'] ?? '') === 'on' ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'];
                $link = rtrim($baseUrl, '/') . '/public/documentos.php?token=' . $token;
                $msg = "Olá! Pra continuar a avaliação do seu veículo, preencha seus dados e envie os documentos por aqui:\n{$link}";

                // Manda com a logo como capa (mais confiança/profissional do
                // que texto puro, pedido do José/Jean, 13/09/2026 — mesma
                // preocupação de "isso não é golpe?" do rodapé com endereço
                // real) sempre que já tiver logo enviada em Configurações;
                // sem logo ainda, cai no texto puro de sempre.
                $enviado = marcaLogoConfigurada()
                    ? zapiEnviarImagem($op['cliente_telefone'], rtrim($baseUrl, '/') . '/public/assets/logo.png', $msg)
                    : zapiEnviarTexto($op['cliente_telefone'], $msg);

                if ($enviado) {
                    $sucesso = 'Link enviado por WhatsApp.';
                } else {
                    // 21/10/2026, achado real: mensagem genérica nunca dizia
                    // POR QUE falhou (Evolution fora do ar? credencial
                    // errada? Z-API/Meta desativados pelo kill switch?) —
                    // whatsappDetalheUltimoErro() já existe desde a correção
                    // do envio de áudio, só não tinha sido aplicada aqui.
                    $erro = "Não deu pra enviar por WhatsApp (confira as credenciais em Configurações). Link: {$link}" . whatsappDetalheUltimoErro();
                }

                // Cópia por e-mail (16/09/2026, "cria todos os templates")
                // — só se o cliente já tiver e-mail cadastrado; nunca troca
                // nem depende do resultado do envio por WhatsApp acima,
                // são canais independentes.
                if (!empty($op['cliente_email'])) {
                    $corpoEmail = "<p>Olá, " . e($op['cliente_nome'] ?: '') . "!</p>"
                        . "<p>Pra continuar a avaliação do seu veículo, preencha seus dados e envie os documentos pelo link abaixo:</p>"
                        . emailBotao('Enviar documentos', $link)
                        . "<p style=\"font-size:12.5px;color:#6b7280\">Se o botão não funcionar, copie e cole este link no navegador:<br>"
                        . "<a href=\"" . e($link) . "\" style=\"color:#2f6fed\">" . e($link) . "</a></p>";
                    enviarEmail($op['cliente_email'], 'Fastcar — envio de documentos', emailLayout($corpoEmail), $op['cliente_nome'] ?: '');
                }
            } elseif ($acao === 'lancar_despesa_operacional') {
                // 27/10/2026 — consultor sobe o comprovante (puxada, despachante...),
                // a IA lê o valor e a despesa vai PENDENTE pro financeiro conferir.
                $rDesp = finLancarDespesaOperacional($id, (string)($_POST['tipo_despesa'] ?? ''), $_FILES['comprovante'] ?? [],
                    valorMonetario($_POST['valor_despesa'] ?? null), (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'],
                    clean((string)($_POST['obs_despesa'] ?? '')));
                if (!$rDesp['ok']) {
                    $erro = $rDesp['erro'];
                } else {
                    auditoriaRegistrar('despesa_operacional_lancada', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'oportunidade', $id,
                        'Despesa operacional R$ ' . number_format($rDesp['valor'], 2, ',', '.') . ' lançada (pendente) — lançamento #' . $rDesp['id']);
                    $sucesso = 'Despesa de R$ ' . number_format($rDesp['valor'], 2, ',', '.') . ($rDesp['lido_ia'] ? ' (valor lido do comprovante)' : '')
                        . ' enviada pro financeiro conferir.';
                }
            } elseif ($acao === 'ler_consulta_debitos') {
                // 27/10/2026 — sobe a "puxada" de débitos e a IA preenche
                // sozinha: existe débito? valores de IPVA/licenciamento/
                // multas e as referências que vão pro contrato de compra.
                if (empty($_FILES['arquivo']) || ($_FILES['arquivo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                    $erro = 'Selecione o documento da consulta de débitos.';
                } else {
                    $resultado = salvarUploadDocumento($id, 'consulta_debitos', $_FILES['arquivo'], false);
                    if (!$resultado['ok']) {
                        $erro = $resultado['erro'] ?: 'Falha ao salvar o documento.';
                    } else {
                        auditoriaRegistrar('documento_anexado', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'oportunidade', $id, 'Documento "Consulta de débitos do veículo" anexado.');
                        $docDeb = listarDocumentos($id)['consulta_debitos'] ?? null;
                        $arqDeb = $docDeb ? lerConteudoArquivoDocumento($docDeb['drive_file_id'] ?: null, $docDeb['arquivo_url'] ?: null) : null;
                        $deb = $arqDeb ? extrairDebitosVeiculoComIA($arqDeb) : null;
                        if (!$deb) {
                            $sucesso = 'Documento anexado, mas não deu pra ler automaticamente — preencha os débitos à mão.';
                        } elseif (!$deb['parece_debitos']) {
                            $erro = 'Documento anexado, mas não parece uma consulta de débitos do veículo — confira o arquivo. Nada foi preenchido.';
                        } else {
                            $sets = []; $vals = [];
                            foreach (['ipva' => 'debito_ipva', 'licenciamento' => 'debito_licenciamento', 'multas' => 'debito_multas'] as $k => $col) {
                                if ($deb[$k] !== null) { $sets[] = "{$col} = ?"; $vals[] = $deb[$k]; }
                            }
                            $existem = $deb['existem'];
                            if ($existem === null && ($deb['ipva'] !== null || $deb['licenciamento'] !== null || $deb['multas'] !== null)) {
                                $existem = ($deb['ipva'] + $deb['licenciamento'] + $deb['multas']) > 0;
                            }
                            if ($existem !== null) {
                                $sets[] = 'debitos_existem = ?'; $vals[] = $existem ? 1 : 0;
                                $sets[] = 'debitos_referencias = ?'; $vals[] = $existem ? clean($deb['referencias']) : '';
                            }
                            if ($sets) {
                                $vals[] = $id;
                                $db->prepare('UPDATE oportunidades SET ' . implode(', ', $sets) . ", updated_at = datetime('now','localtime') WHERE id = ?")->execute($vals);
                            }
                            $sucesso = $existem === null
                                ? 'Documento lido, mas não deu pra saber se há débitos — responda a pergunta à mão.'
                                : ($existem ? 'Documento lido: há débitos em aberto — valores e referências preenchidos. Confira antes de gerar o contrato.'
                                            : 'Documento lido: sem débitos em aberto. Confira antes de gerar o contrato.');
                        }
                        $stmtOp->execute([$id]);
                        $op = $stmtOp->fetch();
                    }
                }
            } elseif ($acao === 'upload_documento_staff') {
                $tipoDoc = (string)($_POST['tipo_documento'] ?? '');
                $tiposValidos = array_keys(TIPOS_DOCUMENTOS_CLIENTE + TIPOS_DOCUMENTOS_FECHAMENTO);
                if (!in_array($tipoDoc, $tiposValidos, true)) {
                    $erro = 'Tipo de documento inválido.';
                } elseif (empty($_FILES['arquivo']) || ($_FILES['arquivo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                    $erro = 'Selecione um arquivo pra enviar.';
                } else {
                    $docJaTinha = documentoCompraJaEnviado($id, $tipoDoc);
                    $resultado = salvarUploadDocumento($id, $tipoDoc, $_FILES['arquivo'], false);
                    if ($resultado['ok']) {
                        $sucesso = $docJaTinha ? 'Documento substituído.' : 'Documento anexado.';
                        // 01/10/2026, pedido direto logo depois de
                        // implementar a exclusão de documento errado
                        // ("Registrar esse documento em auditoria") —
                        // rastreabilidade completa: antes só a EXCLUSÃO
                        // ficava registrada, o upload que gerou o arquivo
                        // errado em 1º lugar nunca tinha registro nenhum
                        // de quem anexou. Grava sempre que o arquivo é
                        // salvo com sucesso, mesmo quando a IA depois
                        // aponta que o tipo está errado (esse aviso já é
                        // mostrado na tela — a auditoria registra o FATO
                        // "fulano anexou X", nunca decide se estava certo).
                        $labelDocAnexado = (TIPOS_DOCUMENTOS_CLIENTE + TIPOS_DOCUMENTOS_FECHAMENTO)[$tipoDoc] ?? $tipoDoc;
                        auditoriaRegistrar('documento_anexado', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'oportunidade', $id, "Documento \"{$labelDocAnexado}\" " . ($docJaTinha ? 'substituído' : 'anexado') . ' manualmente'
                            . ($op['etapa'] === 'fechado' ? ' (pasta fechada)' : '') . ($destravarAtivo ? " (liberado com senha de {$destravarAtivo['por']})" : '') . '.');
                        // Mesma extração por IA do wizard público (includes/extracao_documentos.php)
                        // — anexado pelo consultor (ex: foto que o cliente mandou no
                        // WhatsApp) já sai pré-preenchido, o cliente só confirma
                        // depois pelo link. Só se aplica aos 3 tipos que o cliente
                        // preenche — docs da pasta fechada não têm dado pra extrair.
                        if (isset(TIPOS_DOCUMENTOS_CLIENTE[$tipoDoc])) {
                            $docSalvo = listarDocumentos($id)[$tipoDoc] ?? null;
                            $arquivoLido = $docSalvo ? lerConteudoArquivoDocumento($docSalvo['drive_file_id'] ?: null, $docSalvo['arquivo_url'] ?: null) : null;
                            if ($arquivoLido) {
                                $dadosExtraidos = extrairDadosDocumentoComIA($tipoDoc, $arquivoLido);
                                // 17/09/2026, achado real ("consultor subiu
                                // documento do carro no lugar da cnh"): se a
                                // IA identificou que o arquivo NÃO é o tipo
                                // esperado pro slot (ex: CRLV no lugar da
                                // CNH), nunca aplica os campos extraídos —
                                // um documento errado podia "achar" um nome
                                // de pessoa (ex: dono anterior do carro no
                                // CRLV) e preencher o cadastro errado via
                                // fill-if-empty, sem ninguém perceber. O
                                // arquivo já foi salvo (dá pra ver/substituir
                                // reenviando o mesmo tipo), só os dados não
                                // são aplicados — vira aviso forte em vez do
                                // sucesso mudo de sempre.
                                if ($dadosExtraidos && !$dadosExtraidos['_documento_correto']) {
                                    $tipoPercebido = $dadosExtraidos['_tipo_real_se_diferente'] ?: 'outro tipo de documento';
                                    $sucesso = '';
                                    $erro = 'Anexado, mas esse arquivo não parece ser ' . (TIPOS_DOCUMENTOS_CLIENTE[$tipoDoc] ?? $tipoDoc)
                                        . ' — parece ser ' . $tipoPercebido . '. Confira e anexe o arquivo certo (os dados não foram preenchidos automaticamente).';
                                } elseif ($dadosExtraidos) {
                                    aplicarDadosExtraidosDocumento((int)$op['cliente_id'], $id, $tipoDoc, $dadosExtraidos);
                                }
                            }
                        }
                    } else {
                        $erro = $resultado['erro'] ?? 'Falha ao anexar documento.';
                    }
                }
            } elseif ($acao === 'confirmar_documento_staff') {
                // "Aceite em nome do cliente" (17/09/2026, achado real —
                // José: "tem cliente tem dificuldade de preencher o
                // wirzad - proprio consultor sobe os documentos ja da
                // aceite... maioria das vezes consultor sobe a
                // documentação"): quando o cliente não consegue/não usa o
                // wizard, o documento fica preso pra sempre em "📝 enviado,
                // aguardando cliente confirmar dados" — só o wizard
                // (public/documentos.php::confirmar_etapa) escrevia
                // dados_confirmados=1, e só o CLIENTE tinha acesso a essa
                // ação. Isso nunca bloqueava o fechamento de verdade
                // (checklistFechamentoCompleto() só olha se o arquivo
                // existe, não dados_confirmados — conferido antes de
                // implementar), mas deixava a tela mostrando um alarme
                // permanente e enganoso pra um documento que o consultor já
                // conferiu de verdade lendo a foto que o cliente mandou no
                // WhatsApp. Os DADOS extraídos (marca/modelo/banco/etc) já
                // são editáveis direto pelos cards "Dados do veículo"/
                // "Financiamento" desta mesma tela — esta ação só marca
                // "revisei, tá certo", nunca reescreve nenhum campo sozinha.
                $tipoDocConfirmar = (string)($_POST['tipo_documento'] ?? '');
                if (!isset(TIPOS_DOCUMENTOS_CLIENTE[$tipoDocConfirmar])) {
                    $erro = 'Tipo de documento inválido.';
                } else {
                    $db->prepare("
                        UPDATE oportunidade_documentos SET dados_confirmados = 1, updated_at = datetime('now','localtime')
                        WHERE oportunidade_id = ? AND tipo = ?
                    ")->execute([$id, $tipoDocConfirmar]);

                    // Mesmo sinal "tudo revisado" que o wizard grava ao
                    // finalizar (confirmar_final) — só quando TODOS os tipos
                    // de documento do cliente já estão com dados_confirmados=1,
                    // pra não marcar concluído cedo demais.
                    $tiposCliente = array_keys(TIPOS_DOCUMENTOS_CLIENTE);
                    $ph = implode(',', array_fill(0, count($tiposCliente), '?'));
                    $stmtPendentes = $db->prepare("
                        SELECT COUNT(*) FROM oportunidade_documentos
                        WHERE oportunidade_id = ? AND tipo IN ({$ph}) AND dados_confirmados = 0
                    ");
                    $stmtPendentes->execute([$id, ...$tiposCliente]);
                    if ((int)$stmtPendentes->fetchColumn() === 0) {
                        $db->prepare("UPDATE oportunidades SET documentos_confirmados_em = datetime('now','localtime') WHERE id = ?")->execute([$id]);
                    }

                    $sucesso = 'Documento confirmado em nome do cliente.';
                }
            } elseif ($acao === 'excluir_documento_staff') {
                // 01/10/2026, achado real: "Anderson subiu contrato
                // errado, tem como ele remover" — até aqui só dava pra
                // reenviar o tipo certo por cima (sobrescreve), nunca só
                // limpar o anexo errado. Mesmo padrão de confirmação do
                // resto do sistema (confirmarAcao() na tela, sem pedir
                // senha de novo — não existe esse padrão em nenhuma outra
                // ação destrutiva daqui), com rastro em auditoria.
                $tipoDocExcluir = (string)($_POST['tipo_documento'] ?? '');
                $tiposValidosExcluir = array_keys(TIPOS_DOCUMENTOS_CLIENTE + TIPOS_DOCUMENTOS_FECHAMENTO);
                if (!in_array($tipoDocExcluir, $tiposValidosExcluir, true)) {
                    $erro = 'Tipo de documento inválido.';
                } else {
                    $resultadoExclusaoDoc = excluirUploadDocumento($id, $tipoDocExcluir);
                    if ($resultadoExclusaoDoc['ok']) {
                        $labelDocExcluido = (TIPOS_DOCUMENTOS_CLIENTE + TIPOS_DOCUMENTOS_FECHAMENTO)[$tipoDocExcluir] ?? $tipoDocExcluir;
                        auditoriaRegistrar('documento_excluido', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'oportunidade', $id, "Documento \"{$labelDocExcluido}\" removido (anexo errado).");
                        $sucesso = 'Documento removido — pode anexar o arquivo certo agora.';
                    } else {
                        $erro = $resultadoExclusaoDoc['erro'];
                    }
                }
            } elseif ($acao === 'atualizar_nome_cliente') {
                $novoNome = trim((string)($_POST['nome_cliente'] ?? ''));
                if ($novoNome === '') {
                    $erro = 'Nome não pode ficar vazio.';
                } else {
                    $db->prepare("UPDATE clientes SET nome = ? WHERE id = ?")->execute([clean($novoNome), $op['cliente_id']]);
                    $sucesso = 'Nome do cliente atualizado.';
                }
            } elseif ($acao === 'criar_pendencia_pos_venda') {
                $descricaoPendencia = trim((string)($_POST['descricao'] ?? ''));
                if ($op['etapa'] !== 'fechado') {
                    $erro = 'Pendência pós-venda só pode ser criada numa pasta já fechada.';
                } elseif ($descricaoPendencia === '') {
                    $erro = 'Descreva a pendência.';
                } else {
                    $respPendencia = (int)($_POST['responsavel_id'] ?? 0) ?: null;
                    criarPendenciaPosVenda($id, clean($descricaoPendencia), (string)($_POST['prazo_estimado'] ?? '') ?: null, $respPendencia);
                    $sucesso = 'Pendência pós-venda registrada.';
                }
            } elseif ($acao === 'concluir_pendencia_pos_venda') {
                concluirPendenciaPosVenda((int)($_POST['pendencia_id'] ?? 0));
                $sucesso = 'Pendência marcada como concluída.';
            } elseif ($acao === 'reabrir_pendencia_pos_venda') {
                reabrirPendenciaPosVenda((int)($_POST['pendencia_id'] ?? 0));
                $sucesso = 'Pendência reaberta.';
            } elseif ($acao === 'criar_avaliacao') {
                // 24/10/2026, "consultores não podem fazer vistoria, somente
                // atribuir — evitar duplicar": quem cria é o avaliador (Nova
                // vistoria manual) ou o super admin; consultor só atribui
                // avaliador numa vistoria que já existe.
                // 27/10/2026, "permita que consultores indique o avaliador" —
                // com o botão manual do avaliador removido, o consultor volta a
                // criar a vistoria indicando o avaliador. Duplicata continua
                // barrada por criarAvaliacao() (reaproveita a vistoria ativa).
                // Checklist de vistoria (compra) — includes/veiculo_avaliacoes.php.
                // 22/09/2026, "avaliação tem ter opção de moto carro" —
                // tipo de veículo escolhido aqui, checklist muda de verdade
                // conforme a escolha; nunca derivado sozinho (oportunidades
                // não guarda tipo de veículo hoje).
                // 08/10/2026, "só aparecer quando atribuir" — avaliador_id
                // virou OBRIGATÓRIO (nunca mais nasce "não atribuído ainda");
                // consultor é sempre quem escolhe o avaliador na hora de
                // criar, nunca confia só no `required` do HTML.
                $novoAvaliadorId = (int)($_POST['avaliador_id'] ?? 0) ?: null;
                if (!$novoAvaliadorId) {
                    throw new RuntimeException('Escolha um avaliador antes de criar a vistoria.');
                }
                $tipoVeiculoAvaliacao = ($_POST['tipo_veiculo'] ?? 'carro') === 'moto' ? 'moto' : 'carro';
                $novaAvaliacaoId = criarAvaliacao($id, 'compra', null, $novoAvaliadorId, (int)$_SESSION['admin_id'], $tipoVeiculoAvaliacao);
                header('Location: /admin/avaliacao.php?id=' . $novaAvaliacaoId);
                exit;
            }
        } catch (Throwable $e) {
            $erro = $e->getMessage();
        }
        // Recarrega os dados após a ação, sucesso ou erro.
        $stmtOp->execute([$id]);
        $op = $stmtOp->fetch();
    }
}

$stmtHist = $db->prepare("
    SELECT h.*, u.nome AS responsavel_nome
    FROM oportunidade_historico h
    LEFT JOIN usuarios u ON u.id = h.responsavel_id
    WHERE h.oportunidade_id = ?
    ORDER BY h.id DESC
");
$stmtHist->execute([$id]);
$historico = $stmtHist->fetchAll();

// LEFT JOIN usuarios pra mostrar por qual canal cada mensagem passou —
// NULL = instância principal (bot/IA/followup), preenchido = instância
// própria de um consultor (atendimento, sempre a partir do bloco 5).
$stmtMsg = $db->prepare("
    SELECT m.*, u.nome AS usuario_nome
    FROM whatsapp_mensagens m
    LEFT JOIN usuarios u ON u.id = m.usuario_id
    WHERE m.telefone = ? ORDER BY m.id DESC LIMIT 50
");
$stmtMsg->execute([$op['cliente_telefone']]);
$mensagens = array_reverse($stmtMsg->fetchAll());

$usuarios = listarUsuarios();
$avaliadoresDisponiveis = array_values(array_filter($usuarios, 'usuarioEhAvaliador'));
// 02/10/2026, "próprio consultor vira testemunha fixa pois eles
// responsável direto" — testemunha 1 do contrato é sempre o responsável
// ATUAL desta oportunidade (nunca precisa ser escolhido aqui, só exibido).
$respIdAtual = $op['responsavel_id'] ? (int)$op['responsavel_id'] : null;
$responsavelAtual = $respIdAtual ? buscarUsuario($respIdAtual) : null;
$testemunha2Candidatos = listarUsuariosParaTestemunha($respIdAtual);
$avaliacoesVeiculo = listarAvaliacoesDoVeiculo($id);
$etapasFechaveis = array_merge(ETAPAS_ATIVAS, ['fechado']);
$pendenciasPosVenda = $op['etapa'] === 'fechado' ? listarPendenciasDaOportunidade($id) : [];
$checklistOk = checklistFechamentoCompleto($id);
$atrasada = $op['proxima_acao_em'] && $op['proxima_acao_em'] < date('Y-m-d H:i:s');
// Garante que os 6 tipos obrigatórios existem como linha assim que a tela
// é aberta — não só quando o link é mandado — pra checklistFechamentoCompleto()
// nunca dar falso-positivo por causa de tipo que ainda nem virou linha.
garantirLinhasDocumentosObrigatorios($id);
$documentos = listarDocumentos($id);

$stmtContratos = $db->prepare("SELECT * FROM contratos WHERE oportunidade_id = ? ORDER BY id DESC");
$stmtContratos->execute([$id]);
$contratos = $stmtContratos->fetchAll();
// 26/09/2026, "permita copia link para enviar sem depender da instância" —
// token gerado JÁ no carregamento da página (getOuCriarTokenDocumentos() é
// idempotente, sempre retorna o mesmo token depois da 1ª vez), pra o link
// nunca ficar bloqueado atrás de um clique em "enviar por WhatsApp" — sem
// isso, copiar o link antes de clicar em enviar copiava um placeholder de
// texto ("(gerado ao clicar em enviar)"), não uma URL de verdade.
$linkDocumentos = rtrim(getConfig('app_base_url') ?: (($_SERVER['HTTPS'] ?? '') === 'on' ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'], '/')
    . '/public/documentos.php?token=' . getOuCriarTokenDocumentos($id);
?>
<!doctype html>
<html lang="pt-br">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Oportunidade #<?= (int)$op['id'] ?> — Fastcar CRM</title>
<link rel="stylesheet" href="/admin/assets/style.css?v=<?= @filemtime(__DIR__ . '/assets/style.css') ?: 1 ?>">
<link rel="stylesheet" href="/admin/assets/mobile.css?v=<?= @filemtime(__DIR__ . '/assets/mobile.css') ?: 1 ?>">
<script src="/admin/assets/mobile.js?v=<?= @filemtime(__DIR__ . '/assets/mobile.js') ?: 1 ?>" defer></script>
<?php include __DIR__ . '/_pwa_head.php'; ?>
</head>
<body>
<?php include __DIR__ . '/_impersonando_banner.php'; ?>
<?php $tbTitulo = 'Oportunidade #' . (int)$op['id'] . (!empty($op['cliente_nome']) ? ' — ' . $op['cliente_nome'] : ''); include __DIR__ . '/_topbar.php'; ?>

<main data-abas-ordem="👤 Cliente|🚗 Veículo|📝 Contrato|📎 Documentos|📅 Andamento|💬 Conversa">
<?php if ($compraTravada): ?><div class="aviso-travado" style="margin-bottom:12px;padding:12px 14px;border-radius:10px;background:var(--laranja-bg);border-left:4px solid var(--laranja)">🔒 <strong><?= $op['etapa'] === 'fechado' ? 'Compra fechada' : 'Contrato assinado' ?></strong><?= $op['etapa'] !== 'fechado' ? ' — dá pra completar os documentos e fechar a pasta, mas' : ' —' ?> os dados do contrato estão travados e não podem mais ser alterados. Ainda dá pra registrar pendência pós-venda, fazer vistoria e anexar documento que falta. Pra corrigir, peça a senha do supervisor.</div><?php endif; ?>
<?php if ($compraTravada || $destravarAtivo): include __DIR__ . '/_destravar_edicao.php'; endif; ?>
<?php if ($erro): ?><div class="alerta-erro"><?= e($erro) ?></div><?php endif; ?>
<?php if ($sucesso): ?><div class="alerta-sucesso"><?= e($sucesso) ?></div><?php endif; ?>
<?php if ($marcaFeedback): ?>
    <?php if ($marcaFeedback['status'] === 'ok'): ?>
        <div class="alerta-sucesso">✅ Marca "<?= e($marcaFeedback['sugestao']) ?>" reconhecida na FIPE.</div>
    <?php elseif ($marcaFeedback['status'] === 'corrigida'): ?>
        <div class="alerta-erro">⚠️ Marca não bateu exatamente — você quis dizer "<?= e($marcaFeedback['sugestao']) ?>"? (o que foi digitado ficou salvo do jeito que está)</div>
    <?php elseif ($marcaFeedback['status'] === 'nao_encontrada'): ?>
        <div class="alerta-erro">⚠️ Marca não encontrada na lista da FIPE — confira a digitação.</div>
    <?php else: ?>
        <div class="alerta-erro">ℹ️ FIPE indisponível agora, não deu pra validar a marca.</div>
    <?php endif; ?>
<?php endif; ?>

<div class="card">
    <h2>#<?= (int)$op['id'] ?> — <?= e($op['cliente_nome'] ?: '(sem nome)') ?>
        <span class="badge"><?= e(etapaLabel($op['etapa'])) ?></span>
        <?php if ($atrasada): ?><span class="badge badge-atraso">⚠️ ação atrasada</span><?php endif; ?>
        <?php if ($op['temperatura_lead']): ?>
            <span class="badge" title="Leitura da IA sobre a urgência do lead">
                <?= ['quente' => '🔥 Quente', 'morno' => '🌤️ Morno', 'frio' => '❄️ Frio'][$op['temperatura_lead']] ?? '' ?>
            </span>
        <?php endif; ?>
    </h2>
    <?php if ($_SESSION['admin_perfil'] !== 'supervisor'): ?>
        <form method="post" class="inline" style="margin-bottom:10px;display:inline-flex;gap:8px;flex-wrap:wrap;align-items:center">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="atualizar_nome_cliente">
            <input type="text" name="nome_cliente" value="<?= e($op['cliente_nome']) ?>" placeholder="Nome do cliente" style="width:240px;display:inline-block">
            <button type="submit" style="margin-top:0;padding:5px 12px;font-size:13px">Salvar nome</button>
            <a class="btn" href="/admin/cliente_detalhe.php?id=<?= (int)$op['cliente_id'] ?>" style="padding:5px 12px;font-size:13px">✏️ Editar cadastro do cliente</a>
        </form>
    <?php endif; ?>
</div>

<div class="card" data-passo="1" data-aba="👤 Cliente">
    <h3>👤 Dados do cliente</h3>
    <div class="grid-2">
        <div>
            <p><strong>Telefone:</strong> <?= e($op['cliente_telefone']) ?></p>
            <p><strong>E-mail:</strong>
               <?php if ($op['cliente_email']): ?>
                   <?= e($op['cliente_email']) ?>
               <?php else: ?>
                   <span class="badge badge-aviso">não informado</span>
                   — <a href="/admin/cliente_detalhe.php?id=<?= (int)$op['cliente_id'] ?>">completar</a>
               <?php endif; ?>
            </p>
            <p><strong>Cidade/UF:</strong> <?= e($op['cidade'] ?: '—') ?> / <?= e($op['estado'] ?: '—') ?></p>
            <?php
                // 29/09/2026, CPL — enriquece o first-touch (canal_origem/
                // campanha_origem/anuncio_origem, gravado na criação) com
                // nome de campanha/anúncio de verdade quando já tem gasto
                // sincronizado pra esse ad_id (anuncio_gasto_diario,
                // cron/meta_insights.php); sem isso, cai no texto cru já
                // salvo (headline do clique). Last-touch só aparece quando
                // difere do first-touch — a pessoa clicou noutro anúncio
                // depois do 1º contato.
                $origemNomes = null;
                if ($op['anuncio_origem']) {
                    $stmtOrigemNomes = $db->prepare("SELECT campaign_name, ad_name FROM anuncio_gasto_diario WHERE ad_id = ? ORDER BY data DESC LIMIT 1");
                    $stmtOrigemNomes->execute([$op['anuncio_origem']]);
                    $origemNomes = $stmtOrigemNomes->fetch();
                }
            ?>
            <p><strong>Origem:</strong> <?= e($op['canal_origem'] ?: '—') ?>
               <?php if ($origemNomes): ?>
                   · <?= e($origemNomes['campaign_name']) ?> › <?= e($origemNomes['ad_name']) ?>
               <?php else: ?>
                   <?= $op['campanha_origem'] ? ' · ' . e($op['campanha_origem']) : '' ?>
                   <?= $op['anuncio_origem'] ? ' · anúncio ' . e($op['anuncio_origem']) : '' ?>
               <?php endif; ?>
               <?php if ($op['origem_ad_id_last'] && $op['origem_ad_id_last'] !== $op['anuncio_origem']): ?>
                   <br><small>Último clique: anúncio <?= e($op['origem_ad_id_last']) ?>
                   <?php if ($op['origem_atualizada_em']): ?> em <?= date('d/m/Y', strtotime($op['origem_atualizada_em'])) ?><?php endif; ?></small>
               <?php endif; ?>
            </p>
        </div>
        <div>
            <?php
                $tipoVeiculoIcones = ['carro' => '🚗', 'moto' => '🏍️', 'caminhao' => '🚚', 'outro' => '🚙'];
            ?>
            <p><strong>Veículo:</strong>
               <?= $tipoVeiculoIcones[$op['tipo_veiculo'] ?? ''] ?? '' ?>
               <?= e(trim(($op['veiculo_marca'] ?? '') . ' ' . $op['veiculo_modelo']) ?: 'não identificado ainda') ?>
               <?= e($op['veiculo_ano']) ?></p>
            <p><strong>Financiamento:</strong> <?= e($op['banco_financiamento'] ?: '—') ?>
               <?= $op['valor_parcela'] !== null ? ' · parcela R$ ' . number_format((float)$op['valor_parcela'], 2, ',', '.') : '' ?>
               <?= $op['parcelas_restantes'] !== null ? ' · ' . (int)$op['parcelas_restantes'] . ' restantes' : '' ?></p>
            <p><strong>Valor pretendido:</strong>
               <?= $op['valor_pretendido'] !== null ? 'R$ ' . number_format((float)$op['valor_pretendido'], 2, ',', '.') : 'não informado' ?></p>
        </div>
    </div>
    <?php if ($op['resumo_ia']): ?>
        <p><strong>Resumo da IA:</strong><br><?= nl2br(e($op['resumo_ia'])) ?></p>
    <?php endif; ?>
</div>

<div class="card" data-passo="2" data-aba="🚗 Veículo">
    <h3>Dados do veículo <small>(marca é conferida contra a lista oficial da FIPE ao salvar)</small>
        <?php if (($_SESSION['admin_perfil'] ?? '') === 'super_admin'): ?><a class="btn" style="float:right;margin:0;font-size:13px" href="/admin/veiculo_historico.php?id=<?= (int)$op['id'] ?>" title="Tudo que aconteceu com este carro (compra, vistorias, vendas, contratos)">⚙️ Histórico do veículo</a><?php endif; ?></h3>
    <?php if ($op['etapa'] === 'fechado' && !$compraTravada && ($_SESSION['admin_perfil'] ?? '') !== 'supervisor'): ?>
        <form method="post" class="valor-pago-box" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;background:var(--fundo);border-radius:var(--raio-sm);padding:12px;margin:8px 0 14px">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="salvar_valor_pago">
            <div style="flex:1;min-width:200px">
                <label style="margin-top:0">💰 Valor pago ao vendedor (R$)</label>
                <input type="text" inputmode="decimal" name="valor_pago" value="<?= $op['valor_final'] !== null && (float)$op['valor_final'] > 0 ? e(number_format((float)$op['valor_final'], 2, ',', '.')) : '' ?>" placeholder="Ex: 32.000,00" required>
            </div>
            <button type="submit" style="margin:0">Salvar valor pago</button>
            <small style="flex-basis:100%;color:var(--texto-fraco)">Aparece na coluna "Valor pago" e entra no Financeiro como despesa da compra.</small>
        </form>
    <?php endif; ?>
    <?php if ($avisoDuplicidadeVeiculo): ?>
        <div class="alerta-erro">
            ⚠️ Essa placa já está cadastrada na frota (<strong>já fechado</strong>, veículo diferente desta
            oportunidade) — #<?= (int)$avisoDuplicidadeVeiculo['id'] ?>
            (<?= e(trim($avisoDuplicidadeVeiculo['veiculo_marca'] . ' ' . $avisoDuplicidadeVeiculo['veiculo_modelo'])) ?: 'sem marca/modelo' ?>,
            vendedor <?= e($avisoDuplicidadeVeiculo['nome'] ?: '(sem nome)') ?>).
            <a href="/admin/oportunidade.php?id=<?= (int)$avisoDuplicidadeVeiculo['id'] ?>" target="_blank">Abrir essa oportunidade →</a><br>
            Quase certamente é o MESMO carro — confere antes de salvar. Se for mesmo um carro diferente
            (placa digitada errada antes em algum dos dois), pode salvar normalmente.
        </div>
    <?php endif; ?>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="atualizar_veiculo">
        <?php if ($avisoDuplicidadeVeiculo): ?><input type="hidden" name="confirmar_duplicidade_veiculo" value="1"><?php endif; ?>
        <div class="grid-2">
            <div>
                <label>Tipo de veículo</label>
                <select name="tipo_veiculo">
                    <option value="">— pendente —</option>
                    <option value="carro" <?= ($formularioVeiculoRepetir['tipo_veiculo'] ?? $op['tipo_veiculo'] ?? '') === 'carro' ? 'selected' : '' ?>>🚗 Carro</option>
                    <option value="moto" <?= ($formularioVeiculoRepetir['tipo_veiculo'] ?? $op['tipo_veiculo'] ?? '') === 'moto' ? 'selected' : '' ?>>🏍️ Moto</option>
                    <option value="caminhao" <?= ($formularioVeiculoRepetir['tipo_veiculo'] ?? $op['tipo_veiculo'] ?? '') === 'caminhao' ? 'selected' : '' ?>>🚚 Caminhão</option>
                    <option value="outro" <?= ($formularioVeiculoRepetir['tipo_veiculo'] ?? $op['tipo_veiculo'] ?? '') === 'outro' ? 'selected' : '' ?>>🚙 Outro</option>
                </select>
                <label>Marca</label>
                <input type="text" id="veiculo_marca" name="veiculo_marca" value="<?= e($formularioVeiculoRepetir['veiculo_marca'] ?? $op['veiculo_marca'] ?? '') ?>" placeholder="Ex: Toyota">
                <label>Modelo</label>
                <input type="text" id="veiculo_modelo" name="veiculo_modelo" value="<?= e($formularioVeiculoRepetir['veiculo_modelo'] ?? $op['veiculo_modelo'] ?? '') ?>" placeholder="Ex: Corolla">
                <label>Ano</label>
                <input type="text" id="veiculo_ano" name="veiculo_ano" value="<?= e($formularioVeiculoRepetir['veiculo_ano'] ?? $op['veiculo_ano'] ?? '') ?>" placeholder="Ex: 2019">
                <label>Placa</label>
                <input type="text" name="veiculo_placa" value="<?= e($formularioVeiculoRepetir['veiculo_placa'] ?? $op['veiculo_placa'] ?? '') ?>">
                <label>RENAVAM</label>
                <input type="text" name="veiculo_renavam" value="<?= e($op['veiculo_renavam'] ?? '') ?>">
                <label>Chassi</label>
                <input type="text" name="veiculo_chassi" value="<?= e($op['veiculo_chassi'] ?? '') ?>">
            </div>
            <div>
                <label>Banco do financiamento</label>
                <input type="text" name="banco_financiamento" value="<?= e($op['banco_financiamento'] ?? '') ?>">
                <small class="campo-exemplo">💡 ex.: Banco PAN, Santander, BV</small>
                <label>Valor da parcela (R$)</label>
                <input type="number" step="0.01" name="valor_parcela" id="valor_parcela" value="<?= e((string)($op['valor_parcela'] ?? '')) ?>">
                <small class="campo-exemplo">💡 ex.: 872,67</small>
                <small id="parcela-auto-hint" style="display:none;color:var(--texto-fraco)">🧮 calculado automaticamente (saldo ÷ parcelas restantes) — edite se for diferente</small>
                <label>Parcelas restantes</label>
                <input type="number" name="parcelas_restantes" id="parcelas_restantes" value="<?= e((string)($op['parcelas_restantes'] ?? '')) ?>">
                <small class="campo-exemplo">💡 quantas faltam pagar — ex.: 42</small>
                <small id="parcelas-restantes-auto-hint" style="display:none;color:var(--texto-fraco)">🧮 calculado automaticamente (saldo ÷ parcela) — edite se for diferente</small>
                <label>Parcelas em atraso</label>
                <input type="number" name="parcelas_atraso" value="<?= e((string)($op['parcelas_atraso'] ?? 0)) ?>">
                <label>Valor pretendido pelo cliente (R$)</label>
                <input type="number" step="0.01" name="valor_pretendido" value="<?= e((string)($op['valor_pretendido'] ?? '')) ?>">
            </div>
        </div>

        <h4 style="margin-top:16px">💰 Débitos do veículo</h4>
        <p><small>Preenche o consultor, confirmado com o vendedor — ajuda a avaliar o valor a oferecer. Deixe em
           branco enquanto não confirmado, nunca chuta um valor.</small></p>
        <div class="grid-2">
            <div>
                <label>IPVA em aberto (R$)</label>
                <input type="number" step="0.01" name="debito_ipva" id="debito_ipva" value="<?= e((string)($op['debito_ipva'] ?? '')) ?>">
                <label>Licenciamento em aberto (R$)</label>
                <input type="number" step="0.01" name="debito_licenciamento" id="debito_licenciamento" value="<?= e((string)($op['debito_licenciamento'] ?? '')) ?>">
            </div>
            <div>
                <label>Multas em aberto (R$)</label>
                <input type="number" step="0.01" name="debito_multas" id="debito_multas" value="<?= e((string)($op['debito_multas'] ?? '')) ?>">
                <p id="debitos-total" style="font-size:13px;color:var(--texto-fraco);margin-top:8px"></p>
            </div>
        </div>
        <label>Observação sobre os débitos (atraso, contexto — a IA já pode ter preenchido isso pelo WhatsApp)</label>
        <textarea name="debitos_veiculo_obs" rows="2" style="width:100%"><?= e($op['debitos_veiculo_obs'] ?? '') ?></textarea>

        <?php $debExistem = $op['debitos_existem'] === null ? '' : (string)(int)$op['debitos_existem']; ?>
        <div style="margin-top:14px;padding:12px;border:1px solid var(--borda);border-radius:var(--raio)">
            <label style="margin-top:0"><strong>Na presente data existem débitos em aberto decorrentes de IPVA, Licenciamento ou multas?</strong> <span style="color:var(--vermelho)">* obrigatório pro contrato</span></label>
            <div style="display:flex;gap:16px;flex-wrap:wrap">
                <label style="display:flex;gap:6px;align-items:center;margin:0"><input type="radio" name="debitos_existem" value="1" style="width:auto" <?= $debExistem === '1' ? 'checked' : '' ?> onchange="document.getElementById('deb-refs').style.display=''"> Sim</label>
                <label style="display:flex;gap:6px;align-items:center;margin:0"><input type="radio" name="debitos_existem" value="0" style="width:auto" <?= $debExistem === '0' ? 'checked' : '' ?> onchange="document.getElementById('deb-refs').style.display='none'"> Não</label>
            </div>
            <div id="deb-refs" style="<?= $debExistem === '1' ? '' : 'display:none' ?>">
                <label>Especifique as referências (vai no contrato)</label>
                <textarea name="debitos_referencias" rows="3" style="width:100%" placeholder="Ex: IPVA 2025 — R$ 1.230,00&#10;Multa AIT 123456 — R$ 195,23"><?= e($op['debitos_referencias'] ?? '') ?></textarea>
            </div>
        </div>
        <button type="submit">Salvar dados do veículo</button>
    </form>

    <?php if ($_SESSION['admin_perfil'] !== 'supervisor'): ?>
    <form method="post" enctype="multipart/form-data" style="margin-top:12px;padding:12px;background:var(--fundo);border:1px dashed var(--borda);border-radius:var(--raio)">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="ler_consulta_debitos">
        <label style="margin-top:0"><strong>📄 Documento da consulta de débitos</strong> <small>(a "puxada" — a IA lê e preenche sozinha a pergunta, os valores e as referências)</small></label>
        <?php $docDebAtual = listarDocumentos($id)['consulta_debitos'] ?? null; ?>
        <?php if ($docDebAtual && ($docDebAtual['arquivo_url'] || $docDebAtual['drive_file_id'])): ?>
            <p style="margin:4px 0"><small>✅ Já anexado — <a href="/admin/ver_documento.php?id=<?= (int)$docDebAtual['id'] ?>" target="_blank">ver</a>. Enviar outro substitui.</small></p>
        <?php endif; ?>
        <input type="file" name="arquivo" accept="image/*,application/pdf" required>
        <button type="submit" style="width:auto">Ler documento e preencher</button>
    </form>
    <?php endif; ?>

    <?php if (!empty($op['zapcar_resumo_texto'])): ?>
        <div style="margin-top:16px;background:var(--fundo);border:1px solid var(--borda);border-radius:8px;padding:12px">
            <strong style="font-size:13px">🚓 Resumo da consulta ZapCar</strong>
            <?php if (!empty($op['zapcar_consultado_em'])): ?>
                <span style="font-size:12px;color:var(--texto-fraco)"> — consultado em <?= e(date('d/m/Y H:i', strtotime($op['zapcar_consultado_em']))) ?></span>
            <?php endif; ?>
            <pre style="white-space:pre-wrap;font-family:inherit;font-size:12.5px;margin:8px 0 0"><?= e($op['zapcar_resumo_texto']) ?></pre>
        </div>
    <?php endif; ?>
</div>

<?php if (zapcarAtivo()): ?>
<div class="card" data-passo="2" data-aba="🚗 Veículo" id="zapcar-card">
    <h3>🔎 Consulta veicular (ZapCar) — <?= e($zapcarServicoNomeAtivo) ?></h3>
    <p><small>22/09/2026 — consulta paga (desconta do saldo da conta ZapCar): restrições, débitos, sinistro, leilão
       e gravame pela placa oficial, direto na base. Ajuda a avaliar o veículo antes de fechar a compra — nunca
       preenche valor/decisão de compra sozinho, é só informação pra você revisar. Tipo de consulta configurável
       em Configurações → ZapCar.</small></p>
    <div style="display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap">
        <div>
            <label style="font-size:12px">Placa</label>
            <input type="text" id="zapcar-placa" style="width:120px;text-transform:uppercase" maxlength="8"
                   value="<?= e($op['veiculo_placa'] ?? '') ?>" placeholder="ABC1D23">
        </div>
        <button type="button" id="zapcar-consultar-btn" style="margin:0;padding:8px 14px;font-size:13px;white-space:nowrap">Consultar<?= $zapcarPrecoAtivo !== null ? ' (R$ ' . e(number_format($zapcarPrecoAtivo, 2, ',', '.')) . ')' : ' (paga)' ?></button>
    </div>
    <div id="zapcar-resultado" style="margin-top:10px;font-size:13px"></div>
</div>
<?php endif; ?>

<div class="card" data-passo="3" data-aba="📝 Contrato">
    <h3>📝 Financiamento e contrato de compra</h3>
    <p><small>Esses dados alimentam o Quadro-Resumo do contrato-mestre de compra (includes/contratos_pdf.php) — o
       consultor confirma com o cliente antes de gerar, a IA/sistema nunca preenche isso sozinho.</small></p>
    <?php if (getConfig('placafipe_token')): ?>
        <div id="fipe-busca" style="background:var(--fundo);border:1px solid var(--borda);border-radius:8px;padding:12px;margin-bottom:14px">
            <strong style="font-size:13px">🔍 Buscar valor FIPE pela placa</strong>
            <div style="display:flex;gap:8px;margin-top:8px;align-items:flex-end">
                <div style="flex:1">
                    <label style="font-size:12px">Placa do veículo</label>
                    <input type="text" id="fipe-placa" style="width:100%;text-transform:uppercase" maxlength="8"
                           value="<?= e($op['veiculo_placa'] ?? '') ?>" placeholder="ABC1D23">
                </div>
                <button type="button" id="fipe-buscar-btn" style="margin:0;padding:8px 14px;font-size:13px;white-space:nowrap">Buscar</button>
            </div>
            <p id="fipe-resultado" style="font-size:12.5px;color:var(--texto-fraco);margin-top:8px"></p>
            <div id="fipe-candidatos"></div>
        </div>
    <?php else: ?>
        <div class="alerta-info" style="margin-bottom:14px">🔍 Busca do valor FIPE pela placa (PlacaFIPE) desligada — falta o token em
            <?= ($_SESSION['admin_perfil'] ?? '') === 'super_admin' ? '<a href="/admin/configuracoes.php">Configurações → FIPE</a>' : 'Configurações → FIPE (peça ao administrador)' ?>.
            Enquanto isso, digite o valor FIPE à mão abaixo.</div>
    <?php endif; ?>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="atualizar_contrato">
        <!-- Preenchidos pelo "Usar este valor" da busca PlacaFIPE — viram uma
             linha do histórico FIPE do veículo ao salvar. -->
        <input type="hidden" name="fipe_codigo" id="fipe-h-codigo">
        <input type="hidden" name="fipe_descricao" id="fipe-h-descricao">
        <input type="hidden" name="fipe_mes_ref" id="fipe-h-mes">
        <input type="hidden" name="fipe_valor_escolhido" id="fipe-h-valor">
        <input type="hidden" name="fipe_placa" id="fipe-h-placa">
        <div class="grid-2">
            <div>
                <label>Valor FIPE de referência (R$) *</label>
                <input type="number" step="0.01" name="valor_fipe_referencia" id="valor_fipe_referencia" value="<?= e((string)($op['valor_fipe_referencia'] ?? '')) ?>">
                <small class="campo-exemplo">💡 valor da tabela FIPE do mês — ex.: 52.000,00</small>
                <label><?= $op['etapa'] === 'fechado' ? 'Valor pago ao vendedor (R$)' : 'Valor ofertado ao vendedor (R$)' ?></label>
                <input type="number" step="0.01" name="valor_ofertado" value="<?= e((string)(($op['valor_ofertado'] ?? '') !== '' && $op['valor_ofertado'] !== null ? $op['valor_ofertado'] : ($op['etapa'] === 'fechado' ? ($op['valor_final'] ?? '') : ''))) ?>">
                <small class="campo-exemplo">💡 quanto a FASTCAR paga pro vendedor — ex.: 8.000,00</small>
                <label>Chave PIX do vendedor/cedente (pra onde a Fastcar transfere o pagamento)</label>
                <input type="text" name="pix_pagamento_cedente" value="<?= e($op['pix_pagamento_cedente'] ?? '') ?>" placeholder="CPF, e-mail, telefone ou chave aleatória">
                <small class="campo-exemplo">💡 ex.: 123.456.789-00 (CPF do vendedor) ou e-mail</small>
                <label>Condição de pagamento ao vendedor (opcional)</label>
                <?php $condAtual = (string)($op['condicao_pagamento_cedente'] ?? '');
                      $condOpc = $condAtual === '' ? '' : ($condAtual === CONDICAO_PAGAMENTO_5050 ? '5050' : 'outra'); ?>
                <select name="condicao_pagamento_opcao" id="cond-pgto-opcao" onchange="document.getElementById('cond-pgto-outra').style.display = this.value === 'outra' ? '' : 'none'">
                    <option value="" <?= $condOpc === '' ? 'selected' : '' ?>>Integral (não aparece no contrato)</option>
                    <option value="5050" <?= $condOpc === '5050' ? 'selected' : '' ?>><?= e(CONDICAO_PAGAMENTO_5050) ?></option>
                    <option value="outra" <?= $condOpc === 'outra' ? 'selected' : '' ?>>Outra condição (escrever)</option>
                </select>
                <textarea name="condicao_pagamento_cedente" id="cond-pgto-outra" rows="2" style="<?= $condOpc === 'outra' ? '' : 'display:none' ?>" placeholder="Descreva a condição de pagamento"><?= e($condOpc === 'outra' ? $condAtual : '') ?></textarea>
                <small style="color:var(--texto-fraco)">Use quando o pagamento for em partes (ex: metade agora, metade depois de resolver alguma pendência). Em branco, não aparece no contrato.</small>
                <?php $autImgAtual = ($op['autoriza_uso_imagem'] ?? null) === null ? '' : (string)(int)$op['autoriza_uso_imagem']; ?>
                <label>📸 Autorização de uso de imagem e voz — pergunte ao cliente (obrigatório pro contrato)</label>
                <small style="color:var(--texto-fraco);display:block;margin-bottom:4px">Autorizo, de forma gratuita e definitiva, o uso de minha imagem e voz gravadas em vídeo para veiculação em redes sociais, internet e demais mídias pela FastCar, sem qualquer direito a indenização ou remuneração, por prazo indeterminado, podendo ser revogado mediante notificação extrajudicial via ouvidoria (11) 97816-4525.</small>
                <div style="display:flex;gap:18px;margin-bottom:8px">
                    <label style="display:flex;gap:6px;align-items:center;margin:0"><input type="radio" name="autoriza_uso_imagem" value="1" style="width:auto" <?= $autImgAtual === '1' ? 'checked' : '' ?>> Sim</label>
                    <label style="display:flex;gap:6px;align-items:center;margin:0"><input type="radio" name="autoriza_uso_imagem" value="0" style="width:auto" <?= $autImgAtual === '0' ? 'checked' : '' ?>> Não</label>
                </div>
                <label>Parcelas do financiamento pagas pela FASTCAR — cláusula 10.1 (opcional)</label>
                <textarea name="parcelas_pagas_fastcar_texto" rows="2" placeholder="Ex: FASTCAR paga as parcelas de 11/2026 a 04/2027"><?= e($op['parcelas_pagas_fastcar_texto'] ?? '') ?></textarea>
                <small style="color:var(--texto-fraco)">Só quando foi combinado com o vendedor que a FASTCAR continua pagando as parcelas. Em branco, não aparece no Quadro-Resumo.</small>
                <label>Nº do contrato de financiamento</label>
                <input type="text" name="contrato_financiamento_numero" value="<?= e($op['contrato_financiamento_numero'] ?? '') ?>">
                <small class="campo-exemplo">💡 está no contrato/boleto do banco — ex.: 0123456789</small>
                <label>Saldo do financiamento atual (R$)</label>
                <input type="number" step="0.01" name="saldo_financiamento_atual" id="saldo_financiamento_atual" value="<?= e((string)($op['saldo_financiamento_atual'] ?? '')) ?>">
                <small class="campo-exemplo">💡 quanto falta pro banco hoje — ex.: 36.652,14</small>
                <small id="saldo-auto-hint" style="display:none;color:var(--texto-fraco)">🧮 calculado automaticamente (parcela × parcelas restantes) — edite se for diferente</small>
            </div>
            <div>
                <label>Terceiro indicado pra quitação</label>
                <input type="text" name="terceiro_quitacao" value="<?= e($op['terceiro_quitacao'] ?? '') ?>" placeholder="a indicar, se ainda não tiver">
                <small class="campo-exemplo">💡 quem vai quitar o banco, se já souber — ex.: João da Silva. Senão deixe "a indicar"</small>
                <label>Data de entrega da posse</label>
                <input type="date" name="data_entrega_posse" value="<?= e($op['data_entrega_posse'] ?? '') ?>">
                <small class="campo-exemplo">💡 dia em que o vendedor entrega o carro — ex.: 12/11/2026</small>
                <label>Prazo pra quitar o financiamento (meses)</label>
                <input type="number" min="1" max="240" name="prazo_quitacao_meses" value="<?= e((string)($op['prazo_quitacao_meses'] ?? '')) ?>" placeholder="normal: 12 a 18">
                <small style="color:var(--texto-fraco)">Normal fica entre 12 e 18 meses, mas pode ser outro prazo conforme a financeira (até 240). Abaixo de 24 o contrato cita prorrogação excepcional até 24 meses; a partir de 24 cita só o prazo digitado.</small>
                <?php // Seguro/proteção saiu em 27/10/2026 — nova cláusula 12.1: seguro é responsabilidade do VENDEDOR. ?>
                <label>IPVA/licenciamento/multas após a entrega</label>
                <input type="text" name="encargos_texto" value="<?= e($op['encargos_texto'] ?? '') ?>">
                <small class="campo-exemplo">💡 ex.: por conta da FASTCAR a partir da entrega</small>
            </div>
        </div>

        <button type="submit">Salvar dados do contrato</button>
    </form>

    <?php if ($op['valor_fipe_referencia'] && $op['valor_ofertado']): ?>
        <?php $percentualAtual = round((float)$op['valor_ofertado'] / (float)$op['valor_fipe_referencia'] * 100, 2); ?>
        <p><small>Percentual atual: <strong><?= $percentualAtual ?>%</strong> da FIPE
            <?php if ($percentualAtual > 25): ?><span class="badge badge-atraso">⚠️ acima do limite de 25%</span><?php endif; ?>
        </small></p>
    <?php endif; ?>
    <?php $historicoFipe = listarHistoricoFipe((int)$op['id'], (string)($op['veiculo_placa'] ?? '')); ?>
    <details style="margin:8px 0 12px" <?= $historicoFipe ? '' : '' ?>>
        <summary style="cursor:pointer;font-weight:600;font-size:13.5px">📜 Histórico FIPE do veículo (<?= count($historicoFipe) ?>)</summary>
        <?php if (!$historicoFipe): ?>
            <p><small>Nenhuma consulta registrada ainda — use "🔍 Buscar valor FIPE pela placa", clique em "Usar este valor" e salve.</small></p>
        <?php else: ?>
            <table class="sem-cards" style="font-size:12.5px;margin-top:6px">
                <thead><tr><th>Data</th><th>Valor FIPE</th><th>Veículo (FIPE)</th><th>Cód. / tabela</th><th>Por</th></tr></thead>
                <tbody>
                <?php foreach ($historicoFipe as $hf): ?>
                    <tr>
                        <td><?= date('d/m/Y H:i', strtotime($hf['created_at'])) ?><?php if ((int)$hf['oportunidade_id'] !== (int)$op['id']): ?><br><small>🔗 <a href="/admin/oportunidade.php?id=<?= (int)$hf['oportunidade_id'] ?>">cadastro #<?= (int)$hf['oportunidade_id'] ?></a></small><?php endif; ?></td>
                        <td><strong>R$ <?= number_format((float)$hf['valor'], 2, ',', '.') ?></strong></td>
                        <td><?= e($hf['descricao'] ?: '—') ?></td>
                        <td><?= e($hf['codigo_fipe'] ?: '—') ?><?= $hf['mes_referencia'] ? '<br><small>' . e($hf['mes_referencia']) . '</small>' : '' ?></td>
                        <td><?= e($hf['usuario_nome'] ?? '—') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </details>

    <hr>
    <div class="card" style="background:var(--fundo);margin-bottom:14px">
        <strong style="font-size:13px">✍️ Testemunhas do contrato</strong>
        <p style="margin-top:6px"><small>Testemunha 1: <strong><?= $responsavelAtual ? e($responsavelAtual['nome']) : '— ainda sem responsável atribuído —' ?></strong>
           (responsável pela negociação, automático<?php if ($responsavelAtual && !($responsavelAtual['cpf'] ?? '')): ?> — ⚠️ sem CPF cadastrado ainda, a linha sai em branco no PDF até <a href="/admin/meu_perfil.php">ele preencher o próprio perfil</a><?php endif; ?>)</small></p>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="salvar_testemunha2">
            <label>Testemunha 2 — selecione antes de gerar o contrato (usuário com CPF já cadastrado)</label>
            <select name="testemunha2_usuario_id">
                <option value="">— nenhuma escolhida —</option>
                <?php foreach ($testemunha2Candidatos as $cand): ?>
                    <option value="<?= (int)$cand['id'] ?>" <?= (int)($op['testemunha2_usuario_id'] ?? 0) === (int)$cand['id'] ? 'selected' : '' ?>><?= e($cand['nome']) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if (!$testemunha2Candidatos): ?>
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
    <form method="post" class="envio-unico" data-carregando="Gerando o contrato e enviando pra assinatura…" style="display:inline-block" onsubmit="return confirmarAcao(this, 'Gerar o contrato e enviar pra assinatura eletrônica?');">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="gerar_contrato">
        <button type="submit">📄 Gerar contrato e enviar pra assinatura</button>
    </form>
    <p><small>Confere os dados mesclados no PDF (nome, veículo, valores, cláusulas) antes de mandar pro
       cliente — "👁️ Gerar contrato" salva um rascunho só pra você ver, sem disparar assinatura nem
       avisar o cliente. Quando estiver tudo certo, use "📄 ... e enviar pra assinatura". Gerar de novo
       substitui o rascunho anterior (nunca empilha) — dá pra excluir manualmente também, na tabela abaixo.</small></p>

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

<div class="card" data-passo="4" data-aba="📎 Documentos">
    <h3>📎 Documentos</h3>
    <p><small>O cliente sobe CNH, comprovante de endereço e contrato de financiamento sozinho, sem login, num wizard
       passo a passo pelo link abaixo — a cada envio a IA lê o documento e pré-preenche nome/CPF/endereço/dados do
       veículo, e o cliente só confirma. Documentos da pasta fechada (bloco 8) o consultor/Jean anexa manualmente
       aqui mesmo.</small></p>

    <?php if ($op['documentos_confirmados_em']): ?>
        <div class="alerta-sucesso" style="padding:8px 12px;border-radius:6px;background:#e3f3e6;color:#2a7a3b;margin-bottom:10px">
            ✅ Dados e documentos confirmados em <?= date('d/m/Y H:i', strtotime($op['documentos_confirmados_em'])) ?>
            (pelo cliente via wizard, ou pela equipe em nome dele quando ele não conseguiu usar o link).
        </div>
    <?php elseif (array_filter($documentos, fn($d) => $d['arquivo_url'] || $d['drive_file_id'])): ?>
        <div class="alerta-erro" style="padding:8px 12px;border-radius:6px;background:#fbe4e1;color:#a33;margin-bottom:10px">
            ⏳ Cliente ainda está no meio do wizard de documentos (não confirmou o resumo final ainda).
        </div>
    <?php endif; ?>

    <p>
        <code style="font-size:12px;word-break:break-all"><?= e($linkDocumentos) ?></code>
        <button type="button" class="btn-texto" onclick='copiarTexto(<?= json_encode($linkDocumentos) ?>, this)'>📋 Copiar link</button>
        <br>
        <form method="post" class="inline" style="display:inline-block;margin-top:8px">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="enviar_link_documentos">
            <button type="submit" style="margin-top:0">Enviar link por WhatsApp</button>
        </form>
        <small style="display:block;color:var(--texto-fraco);margin-top:4px">Sem depender do WhatsApp automático — copie o link e mande manualmente se a instância estiver com problema.</small>
    </p>

    <table class="tabela-oportunidades">
        <thead><tr><th>Documento</th><th>Status</th><th>Enviado por</th><th></th></tr></thead>
        <tbody>
        <?php foreach (TIPOS_DOCUMENTOS_CLIENTE + TIPOS_DOCUMENTOS_FECHAMENTO as $tipo => $label): ?>
            <?php
                $doc = $documentos[$tipo] ?? null;
                // Documento pode estar em arquivo_url (fallback local) OU
                // drive_file_id (Drive, preferido) — checar só um dos dois
                // já causou "pendente" falso pra doc que tava no Drive.
                $temArquivo = $doc && ($doc['arquivo_url'] || $doc['drive_file_id']);
                $ehDocCliente = isset(TIPOS_DOCUMENTOS_CLIENTE[$tipo]);
                // 17/09/2026, "vamos deixar opcional o laudo e comprovante
                // de pagamento opcional para fechar pasta" — nunca bloqueia
                // o checklist (regra #7), badge neutro em vez do alarme
                // vermelho de "pendente" pros outros documentos de verdade
                // obrigatórios.
                $ehOpcional = in_array($tipo, TIPOS_DOCUMENTOS_FECHAMENTO_OPCIONAIS, true);
            ?>
            <tr>
                <td><?= e($label) ?><?= $ehOpcional ? ' <small style="color:var(--texto-fraco)">(opcional)</small>' : '' ?></td>
                <td>
                    <?php if (!$temArquivo && $ehOpcional): ?>
                        <span class="badge">— opcional, não enviado</span>
                    <?php elseif (!$temArquivo): ?>
                        <span class="badge badge-atraso">⏳ pendente</span>
                    <?php elseif ($ehDocCliente && !$doc['dados_confirmados']): ?>
                        <span class="badge badge-atraso">📝 enviado, aguardando cliente confirmar dados</span>
                        <?php if ($_SESSION['admin_perfil'] !== 'supervisor'): ?>
                            <form method="post" class="inline" style="margin-top:4px" onsubmit="return confirmarAcao(this, 'Confirmar que já revisou os dados desse documento (marca/modelo/banco etc já editados nos cards acima) em nome do cliente?');">
                                <?= csrfField() ?>
                                <input type="hidden" name="acao" value="confirmar_documento_staff">
                                <input type="hidden" name="tipo_documento" value="<?= e($tipo) ?>">
                                <button type="submit" style="margin-top:2px;padding:3px 8px;font-size:11.5px">✅ Confirmar em nome do cliente</button>
                            </form>
                        <?php endif; ?>
                    <?php else: ?>
                        <span class="badge badge-ok">✅ enviado <?= date('d/m', strtotime($doc['updated_at'])) ?></span>
                    <?php endif; ?>
                </td>
                <td><?= $doc ? ($doc['enviado_pelo_cliente'] ? 'cliente' : 'equipe') : '—' ?></td>
                <td>
                    <?php if ($temArquivo): ?>
                        <a href="/admin/ver_documento.php?id=<?= (int)$doc['id'] ?>" target="_blank">ver</a>
                        <?php if ($_SESSION['admin_perfil'] !== 'supervisor'): ?>
                        <form method="post" class="inline" style="display:inline-block;margin-left:6px" onsubmit="return confirmarAcao(this, 'Remover o arquivo enviado em \'<?= e(addslashes($label)) ?>\'? Isso só limpa o anexo errado — volta pra pendente, pra anexar o arquivo certo depois.');">
                            <?= csrfField() ?>
                            <input type="hidden" name="acao" value="excluir_documento_staff">
                            <input type="hidden" name="tipo_documento" value="<?= e($tipo) ?>">
                            <button type="submit" class="btn-texto perigo" style="font-size:11.5px">🗑️ excluir</button>
                        </form>
                        <?php endif; ?>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <?php $docsLivresFaltando = $compraTravada && $op['etapa'] === 'fechado' ? COMPRA_DOCS_LIVRES_FECHADA : []; ?>
    <?php if ($compraTravada && $op['etapa'] === 'fechado'): ?>
    <p style="margin-top:12px"><small>🔒 Pasta fechada — documentos já enviados ficam travados (não dá pra trocar nem excluir) e procuração, boleto e termo de quitação continuam livres (anexar ou trocar). Pra corrigir, destrave com a senha do supervisor.</small></p>
    <?php endif; ?>
    <?php if (!($compraTravada && $op['etapa'] === 'fechado') || $docsLivresFaltando): ?>
    <form method="post" enctype="multipart/form-data" style="margin-top:12px">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="upload_documento_staff">
        <label>Anexar documento manualmente</label>
        <select name="tipo_documento">
            <?php foreach (TIPOS_DOCUMENTOS_CLIENTE + TIPOS_DOCUMENTOS_FECHAMENTO as $tipo => $label): if ($compraTravada && documentoCompraUploadTravado($op, $id, $tipo)) continue; ?>
                <option value="<?= e($tipo) ?>"><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <input type="file" name="arquivo" accept="image/jpeg,image/png,image/webp,application/pdf" style="margin-top:8px">
        <button type="submit">Anexar</button>
    </form>
    <?php endif; ?>
</div>

<div class="grid-2" data-passo="6" data-aba="📅 Andamento">
    <div class="card">
        <h3>Próxima ação</h3>
        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="atualizar_proxima_acao">
            <label>Responsável</label>
            <select name="responsavel_id">
                <?php if (perfilVeTudo() || !$op['responsavel_id']): ?><option value="">— sem responsável —</option><?php endif; ?>
                <?php $respNaLista = false; foreach ($usuarios as $u): if ((int)$op['responsavel_id'] === (int)$u['id']) $respNaLista = true; ?>
                    <option value="<?= (int)$u['id'] ?>" <?= (int)$op['responsavel_id'] === (int)$u['id'] ? 'selected' : '' ?>>
                        <?= e($u['nome']) ?> (<?= e($u['perfil']) ?>)
                    </option>
                <?php endforeach; ?>
                <?php if ($op['responsavel_id'] && !$respNaLista):
                    $stRespAt = $db->prepare("SELECT nome FROM usuarios WHERE id = ?"); $stRespAt->execute([(int)$op['responsavel_id']]); ?>
                    <option value="<?= (int)$op['responsavel_id'] ?>" selected><?= e((string)($stRespAt->fetchColumn() ?: 'usuário #' . (int)$op['responsavel_id'])) ?> (inativo)</option>
                <?php endif; ?>
            </select>
            <label>Descrição da próxima ação</label>
            <input type="text" name="proxima_acao" value="<?= e($op['proxima_acao'] ?? '') ?>" placeholder="Ex: ligar às 15h">
            <label>Data/hora</label>
            <input type="datetime-local" name="proxima_acao_em"
                   value="<?= $op['proxima_acao_em'] ? str_replace(' ', 'T', substr($op['proxima_acao_em'], 0, 16)) : '' ?>">
            <button type="submit">Salvar</button>
        </form>
    </div>

    <div class="card">
        <h3>Mudar etapa</h3>
        <?php if (!in_array($op['etapa'], ['fechado', 'perdido', 'sem_perfil'], true)): ?>
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="acao" value="mudar_etapa">
                <label>Nova etapa</label>
                <select name="etapa_nova" required>
                    <?php foreach ($etapasFechaveis as $et): ?>
                        <option value="<?= e($et) ?>" <?= $op['etapa'] === $et ? 'selected' : '' ?>><?= e(etapaLabel($et)) ?></option>
                    <?php endforeach; ?>
                </select>
                <label>Observação</label>
                <input type="text" name="observacao" placeholder="Opcional">
                <button type="submit">Confirmar</button>
            </form>
            <p><small>
                Checklist de fechamento:
                <span class="badge <?= $checklistOk ? 'badge-ok' : 'badge-atraso' ?>">
                    <?= $checklistOk ? '✅ completo' : '⏳ pendente' ?>
                </span> — obrigatório pra mudar pra "Pasta fechada".
            </small></p>

            <hr>
            <form method="post" onsubmit="return confirmarAcao(this, 'Encerrar esta oportunidade?');">
                <?= csrfField() ?>
                <input type="hidden" name="acao" value="marcar_perdida">
                <label>Motivo (obrigatório)</label>
                <input type="text" name="motivo" required placeholder="Ex: desistiu, achou proposta baixa, sem perfil...">
                <?php if ($compraContratoAssinado): ?>
                    <label>🔑 Sua senha (contrato já assinado — fica registrado na auditoria)</label>
                    <input type="password" name="senha_confirmacao" required autocomplete="current-password">
                <?php endif; ?>
                <label><input type="checkbox" name="sem_perfil" value="1" style="width:auto;display:inline-block"> Marcar como "sem perfil de compra" (em vez de "perdido")</label>
                <button type="submit" class="perigo">Encerrar oportunidade</button>
            </form>
            <form method="post" onsubmit="return confirmarAcao(this, 'Esse cliente quer COMPRAR um veículo? Ele sai do funil de compra e vira negociação de vendas (vai pro rodízio dos vendedores).');">
                <?= csrfField() ?>
                <input type="hidden" name="acao" value="mover_para_vendas">
                <button type="submit" class="btn-secundario">🛒 Cliente quer comprar — mover pra vendas</button>
            </form>
        <?php else: ?>
            <p>Oportunidade encerrada — <?= e(etapaLabel($op['etapa'])) ?><?= $op['motivo_perda'] ? ': ' . e($op['motivo_perda']) : '' ?>.</p>
        <?php endif; ?>
    </div>
</div>

<?php if ($op['etapa'] === 'fechado'): $sitEst = veiculoSituacaoEstoque($id); $souSuperEst = ($_SESSION['admin_perfil'] ?? '') === 'super_admin'; ?>
<div class="card" data-passo="6" data-aba="📅 Andamento" id="estoque-carro">
    <h3>🚘 Este carro no estoque</h3>
    <?php if ($sitEst['estado'] === 'disponivel'): ?>
        <p>✅ <strong>Disponível pra vender.</strong></p>
        <?php if ($_SESSION['admin_perfil'] !== 'supervisor'): ?><a class="btn btn-primary" href="/admin/vendas.php?vender_op=<?= (int)$id ?>">💰 Vender este carro</a><?php endif; ?>
    <?php elseif ($sitEst['estado'] === 'oculto'): ?>
        <p>🙈 <strong>Escondido do estoque</strong> — por isso não aparece pra vender.<br><small>Motivo: <?= e($sitEst['motivo'] ?: '—') ?></small></p>
        <?php if ($souSuperEst): ?>
        <form method="post" onsubmit="return confirmarAcao(this, 'Colocar esse carro de volta no estoque pra vender?');">
            <?= csrfField() ?><input type="hidden" name="acao" value="estoque_mostrar">
            <button type="submit">👁️ Voltar pro estoque</button>
        </form>
        <?php else: ?><p><small>Peça pro super admin liberar.</small></p><?php endif; ?>
    <?php elseif ($sitEst['estado'] === 'vendido'): $vEst = $sitEst['venda']; ?>
        <p>✅ <strong>Vendido</strong> pra <?= e($vEst['comprador_nome'] ?: '—') ?> — <a href="/admin/venda.php?id=<?= (int)$vEst['id'] ?>">abrir venda #<?= (int)$vEst['id'] ?></a>.
           <br><small>Se o carro voltou pra Fastcar (troca, devolução), desfaça a venda pra ele voltar pro estoque.</small></p>
        <?php if ($souSuperEst): ?>
        <form method="post" onsubmit="var m = prompt('Motivo (ex: troca de veículo, cliente devolveu):'); if (!m) return false; this.motivo.value = m; return true;">
            <?= csrfField() ?><input type="hidden" name="acao" value="estoque_devolucao"><input type="hidden" name="motivo" value="">
            <button type="submit" class="perigo">🔙 Voltou pra Fastcar (desfazer venda)</button>
        </form>
        <?php endif; ?>
    <?php elseif ($sitEst['estado'] === 'em_negociacao'): $vEst = $sitEst['venda']; ?>
        <p>🤝 <strong>Em negociação</strong> com <?= e($vEst['comprador_nome'] ?: '—') ?> (<?= e(etapaVendaLabel($vEst['etapa'], (string)($vEst['tipo_contrato'] ?? 'venda'))) ?>) — <a href="/admin/venda.php?id=<?= (int)$vEst['id'] ?>">abrir venda #<?= (int)$vEst['id'] ?></a>.
           <br><small>Pra vender pra outra pessoa, cancele essa negociação na tela da venda.</small></p>
    <?php elseif ($sitEst['estado'] === 'reserva'): ?>
        <p>🔑 <strong>Liberado como carro reserva</strong><?= !empty($sitEst['reserva']['comprador_nome']) ? ' pra ' . e($sitEst['reserva']['comprador_nome']) : '' ?>.
           <?php if (!empty($sitEst['reserva']['venda_id'])): ?><a href="/admin/carro_reserva.php?venda=<?= (int)$sitEst['reserva']['venda_id'] ?>">abrir</a><?php endif; ?></p>
    <?php else: ?>
        <p>🔀 <strong>Cadastro duplicado</strong> — tem outra pasta com a mesma placa, e a venda sai por ela.
           <?php if (!empty($sitEst['principal_id'])): ?><a href="/admin/oportunidade.php?id=<?= (int)$sitEst['principal_id'] ?>#estoque-carro">Abrir a pasta principal #<?= (int)$sitEst['principal_id'] ?></a><?php endif; ?></p>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($op['etapa'] === 'fechado'): ?>
<div class="card" data-passo="6" data-aba="📅 Andamento">
    <h3>📋 Pendências pós-venda</h3>
    <p><small>Pasta fechada, mas pode sobrar pendência operacional (ex: quitação de financiamento junto ao banco,
       transferência do veículo) — fica registrada aqui, separada do funil comercial que já encerrou.</small></p>

    <?php if (!$pendenciasPosVenda): ?>
        <p><small>Nenhuma pendência registrada.</small></p>
    <?php endif; ?>
    <?php foreach ($pendenciasPosVenda as $p): ?>
        <div class="historico-item" style="<?= $p['status'] === 'concluido' ? 'opacity:.6' : '' ?>">
            <div class="quando">
                <?= $p['status'] === 'concluido' ? '✅ Concluído em ' . date('d/m/Y', strtotime($p['concluido_em'])) : '⏳ Pendente' ?>
                <?= $p['prazo_estimado'] ? ' · prazo estimado ' . date('d/m/Y', strtotime($p['prazo_estimado'])) : '' ?>
                <?= $p['responsavel_nome'] ? ' · responsável: ' . e($p['responsavel_nome']) : '' ?>
            </div>
            <?= e($p['descricao']) ?>
            <?php if ($_SESSION['admin_perfil'] !== 'supervisor'): ?>
                <form method="post" class="inline" style="margin-top:6px">
                    <?= csrfField() ?>
                    <input type="hidden" name="pendencia_id" value="<?= (int)$p['id'] ?>">
                    <?php if ($p['status'] === 'pendente'): ?>
                        <input type="hidden" name="acao" value="concluir_pendencia_pos_venda">
                        <button type="submit" style="margin-top:0;padding:4px 10px;font-size:12px">Marcar concluída</button>
                    <?php else: ?>
                        <input type="hidden" name="acao" value="reabrir_pendencia_pos_venda">
                        <button type="submit" style="margin-top:0;padding:4px 10px;font-size:12px">Reabrir</button>
                    <?php endif; ?>
                </form>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>

    <?php if ($_SESSION['admin_perfil'] !== 'supervisor'): ?>
        <form method="post" style="margin-top:14px">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="criar_pendencia_pos_venda">
            <label>Nova pendência</label>
            <input type="text" name="descricao" placeholder="Ex: quitação do financiamento junto ao banco X" required>
            <div class="grid-2">
                <div>
                    <label>Prazo estimado (opcional)</label>
                    <input type="date" name="prazo_estimado">
                </div>
                <div>
                    <label>Responsável</label>
                    <select name="responsavel_id">
                        <option value="">— sem responsável definido —</option>
                        <?php foreach ($usuarios as $u): ?>
                            <option value="<?= (int)$u['id'] ?>"<?= (int)$u['id'] === (int)$_SESSION['admin_id'] ? ' selected' : '' ?>><?= e($u['nome']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <button type="submit">Registrar pendência</button>
        </form>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="card" data-passo="6" data-aba="📅 Andamento">
    <h3>Histórico de etapas</h3>
    <?php if (!$historico): ?>
        <p><small>Sem histórico ainda.</small></p>
    <?php endif; ?>
    <?php foreach ($historico as $h): ?>
        <div class="historico-item">
            <div class="quando"><?= date('d/m/Y H:i', strtotime($h['created_at'])) ?> — <?= e($h['responsavel_nome'] ?? 'sistema') ?></div>
            <?= e($h['etapa_anterior'] ?: '(criação)') ?> → <strong><?= e(etapaLabel($h['etapa_nova'])) ?></strong>
            <?= $h['observacao'] ? '— ' . historicoComLinks($h['observacao']) : '' ?>
        </div>
    <?php endforeach; ?>
</div>

<div class="card" data-passo="7" data-aba="💬 Conversa">
    <h3>Conversa (últimas <?= count($mensagens) ?> mensagens)
        <a href="/admin/whatsapp_inbox.php?telefone=<?= e($op['cliente_telefone']) ?>" style="font-size:13px;font-weight:600">💬 Abrir no WhatsApp Box →</a>
    </h3>
    <p><small>Pra responder o cliente, usa o WhatsApp Box (link acima) — essa lista aqui é só pra contexto rápido.</small></p>
    <div class="msg-thread">
        <?php if (!$mensagens): ?>
            <p><small>Nenhuma mensagem registrada ainda.</small></p>
        <?php endif; ?>
        <?php foreach ($mensagens as $m): ?>
            <div class="msg <?= $m['direcao'] === 'in' ? 'msg-in' : 'msg-out' ?>">
                <?= e($m['mensagem']) ?>
                <br><small>
                    <?= date('d/m H:i', strtotime($m['created_at'])) ?>
                    <?= $m['enviado_por_ia'] ? ' · 🤖 IA' : '' ?>
                    · <?= $m['usuario_nome'] ? '👤 ' . e($m['usuario_nome']) : 'canal principal' ?>
                </small>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<?php if (getConfig('placafipe_token')): ?>
<script>
(function () {
    // Busca de valor FIPE pela placa (PlacaFIPE) — 15/09/2026, "vamos
    // integrar" (troca de provedor: a Parallelum original nunca foi pro
    // ar, substituída pela PlacaFIPE depois do usuário mandar a doc real).
    // A resposta pode trazer MAIS DE UMA correspondência (campo
    // `correspondencia`, % de match) — nunca aplica sozinho, sempre mostra
    // a lista pro consultor escolher qual bate certo e clicar "Usar este
    // valor"; mesmo espírito de "IA/sistema nunca preenche sozinho" já
    // documentado nesta tela. Clicar só preenche o campo, nunca submete o
    // formulário — o consultor ainda revisa e clica "Salvar dados do
    // contrato" pra persistir.
    var inputPlaca = document.getElementById('fipe-placa');
    var btnBuscar = document.getElementById('fipe-buscar-btn');
    var resultado = document.getElementById('fipe-resultado');
    var listaCandidatos = document.getElementById('fipe-candidatos');
    var campoValor = document.getElementById('valor_fipe_referencia');
    var campoMarca = document.getElementById('veiculo_marca');
    var campoModelo = document.getElementById('veiculo_modelo');
    var campoAno = document.getElementById('veiculo_ano');
    if (!inputPlaca) return;

    function escapeHtml(s) {
        var d = document.createElement('div');
        d.textContent = s;
        return d.innerHTML;
    }

    btnBuscar.addEventListener('click', function () {
        var placa = inputPlaca.value.trim();
        if (!placa) { resultado.textContent = '⚠️ Digite a placa primeiro.'; return; }
        listaCandidatos.innerHTML = '';
        btnBuscar.disabled = true;
        resultado.textContent = 'Buscando…';
        fetch('/admin/fipe_ajax.php?acao=buscar_placa&placa=' + encodeURIComponent(placa))
            .then(function (r) { return r.json(); })
            .then(function (data) {
                btnBuscar.disabled = false;
                if (!data.ok) {
                    resultado.textContent = '⚠️ ' + (data.msg || 'Não consegui buscar essa placa.');
                    return;
                }
                var v = data.veiculo;
                var preenchidoAgora = false;
                // Fill-if-empty nos campos de "Dados do veículo" — nunca
                // sobrescreve o que o consultor já tinha digitado ali,
                // mesma regra de "sistema nunca decide sozinho por cima de
                // dado já confirmado" usada no resto do projeto. Diferente
                // do valor FIPE (múltiplos candidatos, precisa escolha
                // humana), marca/modelo/ano vêm da placa como 1 resposta só.
                if (v) {
                    if (campoMarca && !campoMarca.value && v.marca) { campoMarca.value = v.marca; preenchidoAgora = true; }
                    if (campoModelo && !campoModelo.value && v.modelo) { campoModelo.value = v.modelo; preenchidoAgora = true; }
                    if (campoAno && !campoAno.value && v.ano_modelo) { campoAno.value = v.ano_modelo; preenchidoAgora = true; }
                }
                resultado.innerHTML = (v ? ('Veículo encontrado: ' + escapeHtml(v.marca || '') + ' ' + escapeHtml(v.modelo || '')
                    + ' (' + escapeHtml(v.ano_modelo || '') + ', ' + escapeHtml(v.cor || '') + ', ' + escapeHtml(v.uf || '') + '). ') : '')
                    + (preenchidoAgora ? 'Marca/modelo/ano preenchidos no card "Dados do veículo" (confira antes de salvar). ' : '')
                    + 'Escolha abaixo qual valor FIPE bate certo:';

                if (!data.candidatos || !data.candidatos.length) {
                    listaCandidatos.innerHTML = '<p style="font-size:12.5px;color:var(--texto-fraco)">Nenhuma correspondência de valor FIPE encontrada pra essa placa.</p>';
                    return;
                }
                data.candidatos.forEach(function (c) {
                    var div = document.createElement('div');
                    div.style.cssText = 'display:flex;justify-content:space-between;align-items:center;gap:8px;padding:8px;border:1px solid var(--borda);border-radius:6px;margin-top:6px;font-size:12.5px;background:var(--superficie)';
                    div.innerHTML = '<span>' + escapeHtml(c.marca) + ' ' + escapeHtml(c.modelo)
                        + ' (' + escapeHtml(String(c.ano_modelo)) + ', ' + escapeHtml(c.combustivel) + ')'
                        + '<br><small style="color:var(--texto-fraco)">Correspondência ' + escapeHtml(c.correspondencia) + '% · referência ' + escapeHtml(c.mes_referencia) + '</small></span>'
                        + '<span style="white-space:nowrap"><strong>' + escapeHtml(c.valor_texto) + '</strong></span>';
                    var btn = document.createElement('button');
                    btn.type = 'button';
                    btn.textContent = 'Usar este valor';
                    btn.style.cssText = 'margin:0;padding:5px 10px;font-size:12px;white-space:nowrap';
                    btn.addEventListener('click', function () {
                        if (campoValor && c.valor_numero !== null) campoValor.value = formatarValorBR(Number(c.valor_numero));
                        document.getElementById('fipe-h-codigo').value = c.codigo_fipe || '';
                        document.getElementById('fipe-h-descricao').value = (c.marca + ' ' + c.modelo + ' ' + c.ano_modelo + ' ' + c.combustivel).trim();
                        document.getElementById('fipe-h-mes').value = c.mes_referencia || '';
                        document.getElementById('fipe-h-valor').value = c.valor_numero;
                        document.getElementById('fipe-h-placa').value = inputPlaca.value;
                        resultado.textContent = '✅ ' + c.valor_texto + ' preenchido no campo abaixo — clique em salvar pra gravar (fica no histórico FIPE do veículo).';
                    });
                    div.appendChild(btn);
                    listaCandidatos.appendChild(div);
                });
            })
            .catch(function () {
                btnBuscar.disabled = false;
                resultado.textContent = '⚠️ Falha ao buscar — tente de novo.';
            });
    });
})();
</script>
<?php endif; ?>

<?php if (zapcarAtivo()): ?>
<script>
(function () {
    // Consulta veicular ZapCar — proprietário, restrições, gravame e
    // leilão pela placa. Tipo de consulta configurável em Configurações →
    // ZapCar (zapcarServicoAtivo(), includes/zapcar.php), então o texto do
    // cabeçalho/botão já vem certo do PHP acima — esse JS nunca hardcoda
    // qual serviço está ativo. Cria (POST, cobra) via admin/zapcar_ajax.php
    // e o navegador repolla o status (GET, grátis) a cada 4s até concluir/
    // errar — nunca um cron/webhook nesta 1ª versão. Ao abrir a tela,
    // busca a última consulta já feita pra essa oportunidade (nunca cobra
    // de novo só por recarregar a página) e retoma o polling se ainda
    // estiver 'processando'.
    var oportunidadeId = <?= (int)$op['id'] ?>;
    var inputPlaca = document.getElementById('zapcar-placa');
    var btnConsultar = document.getElementById('zapcar-consultar-btn');
    var resultado = document.getElementById('zapcar-resultado');
    var csrf = document.querySelector('input[name="csrf_token"]');
    if (!inputPlaca || !csrf) return;

    var pollTimer = null;
    var pollTentativas = 0;
    var POLL_INTERVALO_MS = 4000;
    var POLL_MAX_TENTATIVAS = 90; // ~6min, teto da doc é 5min de polling — folga pra latência de rede

    function escapeHtml(s) {
        var d = document.createElement('div');
        d.textContent = (s === null || s === undefined) ? '' : String(s);
        return d.innerHTML;
    }

    // Tri-estado (regra #7 da doc ZapCar): true = alerta (vermelho),
    // false = verificado e limpo (verde), null/ausente = NÃO VERIFICADO
    // (azul/neutro) — nunca mostrar "nada consta" pra falta de informação.
    function badgeTriEstado(valor, textoTrue, textoFalse) {
        if (valor === true) return '<span class="badge badge-atraso">⚠️ ' + escapeHtml(textoTrue) + '</span>';
        if (valor === false) return '<span class="badge badge-ok">✅ ' + escapeHtml(textoFalse) + '</span>';
        return '<span class="badge badge-info">❔ não verificado</span>';
    }

    function formatarMoeda(centavos) {
        return 'R$ ' + (centavos / 100).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function pararPolling() {
        if (pollTimer) { clearTimeout(pollTimer); pollTimer = null; }
    }

    function renderizar(data) {
        if (!data || !data.ok) {
            resultado.innerHTML = '<div class="alerta-erro">⚠️ ' + escapeHtml((data && data.erro) || 'Falha ao consultar.') + '</div>';
            return;
        }
        if (data.status === 'processando') {
            resultado.innerHTML = '<p style="color:var(--texto-fraco)">⏳ Consultando na base oficial… pode levar até alguns minutos '
                + '(placa "fria" demora mais). Pode continuar usando a tela normalmente, o resultado aparece sozinho aqui.</p>';
            return;
        }
        if (data.status === 'erro') {
            resultado.innerHTML = '<div class="alerta-erro">⚠️ Consulta não concluiu: '
                + escapeHtml(data.erro_mensagem || data.erro_codigo || 'erro desconhecido')
                + (data.erro_codigo ? ' <small>(' + escapeHtml(data.erro_codigo) + ')</small>' : '')
                + '<br><small>Nada foi cobrado por essa falha (consultas com erro são estornadas automaticamente).'
                + ' Clique em "Consultar" de novo pra tentar outra vez.</small></div>';
            return;
        }
        // concluido
        var v = data.veiculo || {};
        var naoVerificado = data.nao_verificado || [];
        var html = '';
        html += '<p><strong>' + escapeHtml(v.placa || data.placa) + '</strong> — '
            + escapeHtml((v.marca || '') + ' ' + (v.modelo || '')) + ' '
            + (v.ano_modelo ? '(' + escapeHtml(v.ano_modelo) + ')' : '')
            + (v.cor ? ' · ' + escapeHtml(v.cor) : '')
            + (v.situacao ? ' · ' + escapeHtml(v.situacao) : '')
            + (data.valor_cobrado !== null ? ' <small style="color:var(--texto-fraco)">(consulta R$ '
                + Number(data.valor_cobrado).toFixed(2).replace('.', ',') + ')</small>' : '')
            + '</p>';

        if (v.baixado === true) {
            html += '<div class="alerta-erro">🚫 Veículo com registro de BAIXA — confirme com o vendedor antes de seguir.</div>';
        }

        html += '<p>' + badgeTriEstado(v.recall, 'recall', 'sem recall')
            + ' ' + badgeTriEstado(v.sinistro, 'sinistro', 'sem sinistro');
        if (v.leilao && typeof v.leilao === 'object') {
            html += ' ' + badgeTriEstado(v.leilao.consta, 'passou por leilão (' + (v.leilao.fotos || 0) + ' foto(s))', 'sem leilão');
        } else {
            html += ' ' + badgeTriEstado(null, '', '');
        }
        html += '</p>';

        var restricoes = Array.isArray(v.restricoes) ? v.restricoes : [];
        var restricoesAtivas = restricoes.filter(function (r) { return r && r.ativa === true; });
        if (restricoesAtivas.length) {
            html += '<p><strong>⚠️ Restrições ativas:</strong></p><ul style="margin:4px 0 8px 18px">';
            restricoesAtivas.forEach(function (r) {
                html += '<li>' + escapeHtml(r.tipo || 'RESTRIÇÃO') + (r.descricao ? ' — ' + escapeHtml(r.descricao) : '') + '</li>';
            });
            html += '</ul>';
        } else if (restricoes.length) {
            html += '<p><span class="badge badge-ok">✅ nenhuma restrição ativa</span> <small style="color:var(--texto-fraco)">(entre as verificadas)</small></p>';
        }

        var debitos = Array.isArray(v.debitos) ? v.debitos : [];
        if (debitos.length) {
            html += '<p><strong>💰 Débitos encontrados:</strong></p><ul style="margin:4px 0 8px 18px">';
            debitos.forEach(function (d) {
                var valorTxt = (d.valor_informado === false)
                    ? 'valor não informado'
                    : formatarMoeda(d.valor_centavos || 0);
                html += '<li>' + escapeHtml(d.tipo || 'OUTRO') + (d.descricao ? ' (' + escapeHtml(d.descricao) + ')' : '') + ': <strong>' + valorTxt + '</strong></li>';
            });
            var totalPrefixo = debitos.some(function (d) { return d.valor_informado === false; }) ? 'a partir de ' : '';
            html += '</ul><p><small>Total ' + totalPrefixo + '<strong>' + formatarMoeda(v.debitos_total_centavos || 0) + '</strong></small></p>';
        } else {
            html += '<p><span class="badge badge-ok">✅ sem débitos encontrados</span></p>';
        }

        if (v.proprietario && v.proprietario.nome) {
            html += '<p><small>Proprietário no CRLV: ' + escapeHtml(v.proprietario.nome)
                + (v.proprietario.documento ? ' — ' + escapeHtml(v.proprietario.documento) : '') + '</small></p>';
        }

        if (naoVerificado.length) {
            html += '<p><small style="color:var(--texto-fraco)">❔ Não verificado nesta consulta: '
                + escapeHtml(naoVerificado.join(', ')) + '</small></p>';
        }

        if (data.pdf_url) {
            // 22/09/2026: nunca linka o pdf_url cru da API (deu 404 real no
            // navegador — provável URL que exige o header Authorization, que
            // um <a href> comum não manda) — sempre passa pelo proxy
            // autenticado do backend (admin/zapcar_pdf.php).
            html += '<p><a href="/admin/zapcar_pdf.php?id_local=' + encodeURIComponent(data.id_local)
                + '" target="_blank" rel="noopener">📄 Ver documento da consulta</a></p>';
        }

        html += '<p><small style="color:var(--texto-fraco)">✅ Marca/modelo/placa/débitos (quando ainda vazios) e o resumo '
            + 'no card "Dados do veículo" foram atualizados automaticamente — '
            + '<a href="javascript:location.reload()">recarregue a página</a> pra ver refletido nos campos.</small></p>';

        resultado.innerHTML = html;
    }

    function poll(idLocal) {
        pararPolling();
        fetch('/admin/zapcar_ajax.php?acao=status&id_local=' + encodeURIComponent(idLocal))
            .then(function (r) { return r.json(); })
            .then(function (data) {
                renderizar(data);
                pollTentativas++;
                if (data && data.ok && data.status === 'processando' && pollTentativas < POLL_MAX_TENTATIVAS) {
                    pollTimer = setTimeout(function () { poll(idLocal); }, POLL_INTERVALO_MS);
                } else if (data && data.status === 'processando') {
                    resultado.innerHTML += '<p><small>Ainda processando depois de alguns minutos — recarregue a página '
                        + 'mais tarde pra conferir, o resultado fica salvo assim que a ZapCar concluir.</small></p>';
                }
            })
            .catch(function () {
                // Falha de rede no polling em si — tenta de novo no próximo
                // ciclo, nunca desiste silenciosamente enquanto não bater o teto.
                pollTentativas++;
                if (pollTentativas < POLL_MAX_TENTATIVAS) {
                    pollTimer = setTimeout(function () { poll(idLocal); }, POLL_INTERVALO_MS);
                }
            });
    }

    btnConsultar.addEventListener('click', function () {
        var placa = inputPlaca.value.trim();
        if (!placa) { resultado.innerHTML = '<p>⚠️ Digite a placa primeiro.</p>'; return; }
        if (!confirm('Consultar essa placa na ZapCar? Isso desconta do saldo da conta ZapCar (consulta paga).')) return;

        btnConsultar.disabled = true;
        resultado.innerHTML = '<p>Enviando…</p>';
        var body = new URLSearchParams();
        body.set('csrf_token', csrf.value);
        body.set('oportunidade_id', String(oportunidadeId));
        body.set('placa', placa);

        fetch('/admin/zapcar_ajax.php?acao=consultar', { method: 'POST', body: body })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                btnConsultar.disabled = false;
                if (!data.ok) {
                    resultado.innerHTML = '<div class="alerta-erro">⚠️ ' + escapeHtml(data.erro || 'Falha ao consultar.') + '</div>';
                    return;
                }
                pollTentativas = 0;
                poll(data.id_local);
            })
            .catch(function () {
                btnConsultar.disabled = false;
                resultado.innerHTML = '<div class="alerta-erro">⚠️ Falha ao consultar — tente de novo.</div>';
            });
    });

    // Ao abrir a tela: mostra a última consulta já feita (sem cobrar de
    // novo) e retoma o polling se ainda estava 'processando'.
    fetch('/admin/zapcar_ajax.php?acao=ultima&oportunidade_id=' + encodeURIComponent(oportunidadeId))
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data || data.vazio) return;
            renderizar(data);
            if (data.ok && data.status === 'processando') {
                pollTentativas = 0;
                poll(data.id_local);
            }
        })
        .catch(function () {});
})();
</script>
<?php endif; ?>

<script>
(function () {
    // Calculadora de financiamento (parcela × parcelas restantes = saldo)
    // — 17/09/2026, "pode calcular saldo do financiamento automático ao
    // preencher o valor da parcela", ampliada no mesmo dia pra funcionar
    // nos 3 sentidos ("ao digitar valor da parcela calcular parcelas
    // restante[s] ... preencher campo parcela restantes" — o pedido original
    // só calculava o saldo a partir de parcela+parcelas; faltava o caminho
    // inverso, útil quando o saldo já é conhecido — ex: extraído do
    // contrato de financiamento ou digitado pelo consultor primeiro — e só
    // falta a parcela OU as parcelas restantes). Estimativa simples (não
    // desconta juros/amortização), por isso sempre editável: os 3 campos
    // (`valor_parcela`, `parcelas_restantes`, `saldo_financiamento_atual`)
    // vivem em 2 forms diferentes ("Dados do veículo" e "Financiamento e
    // contrato de compra"), mas como estão na MESMA página, o JS enxerga
    // os 3 juntos — só o `<form>` que o consultor clicar "Salvar" persiste
    // de fato.
    //
    // Regra: sempre que exatamente 1 dos 3 campos estiver vazio e os
    // outros 2 tiverem valor válido, calcula e preenche o vazio — nunca
    // mexe num campo que já tem valor (nem quando só 1 dos outros dois
    // muda depois), porque nesse caso os 3 já estão preenchidos e não há
    // "vazio" pra calcular; é assim, sem precisar de flag de "editado
    // manualmente" separada, que um saldo já salvo (ex: 9999.99, diferente
    // de parcela×parcelas) nunca é sobrescrito só porque a parcela mudou
    // depois. Roda 1x já no carregamento da página (além de a cada
    // digitação) — bug real achado em produção: parcela+parcelas salvos
    // numa visita anterior (ex: via "Salvar dados do veículo") só
    // apareciam pré-preenchidos vindos do servidor no reload, sem disparar
    // nenhum evento "input" (isso só acontece em digitação de verdade) —
    // o saldo continuava vazio pra sempre até o consultor digitar de novo
    // manualmente num dos dois campos, mesmo com tudo que precisava pro
    // cálculo já ali na tela.
    var campoParcela = document.getElementById('valor_parcela');
    var campoParcelasRestantes = document.getElementById('parcelas_restantes');
    var campoSaldo = document.getElementById('saldo_financiamento_atual');
    if (!campoParcela || !campoParcelasRestantes || !campoSaldo) return;

    var dicaParcela = document.getElementById('parcela-auto-hint');
    var dicaParcelasRestantes = document.getElementById('parcelas-restantes-auto-hint');
    var dicaSaldo = document.getElementById('saldo-auto-hint');

    function esconder(dica) { if (dica) dica.style.display = 'none'; }
    function mostrar(dica) { if (dica) dica.style.display = 'block'; }

    function recalcularTudo() {
        var p = lerValorBR(campoParcela.value);
        var n = parseInt(campoParcelasRestantes.value, 10);
        var s = lerValorBR(campoSaldo.value);
        var pOk = campoParcela.value !== '' && p > 0;
        var nOk = campoParcelasRestantes.value !== '' && n > 0;
        var sOk = campoSaldo.value !== '' && s > 0;
        var vazios = (pOk ? 0 : 1) + (nOk ? 0 : 1) + (sOk ? 0 : 1);
        if (vazios !== 1) return; // só dá pra calcular com exatamente 1 incógnita

        if (!sOk) { campoSaldo.value = campoSaldo.dataset.moeda ? formatarValorBR(p * n) : (p * n).toFixed(2); mostrar(dicaSaldo); }
        else if (!nOk) { campoParcelasRestantes.value = String(Math.round(s / p)); mostrar(dicaParcelasRestantes); }
        else if (!pOk) { campoParcela.value = campoParcela.dataset.moeda ? formatarValorBR(s / n) : (s / n).toFixed(2); mostrar(dicaParcela); }
    }

    campoParcela.addEventListener('input', function () { esconder(dicaParcela); recalcularTudo(); });
    campoParcelasRestantes.addEventListener('input', function () { esconder(dicaParcelasRestantes); recalcularTudo(); });
    campoSaldo.addEventListener('input', function () { esconder(dicaSaldo); recalcularTudo(); });

    recalcularTudo(); // cobre os 2 campos já vindos preenchidos do servidor
})();
</script>
<script>
(function () {
    // Total dos débitos do veículo (22/09/2026, "campo de preencher -
    // debitos do veilucos como ipva linciamento e multoas") — só um
    // somatório informativo pro consultor ver o total de cara, sem
    // precisar somar na cabeça; nunca grava nada sozinho, os 3 campos
    // continuam salvos separados.
    var campoIpva = document.getElementById('debito_ipva');
    var campoLicenciamento = document.getElementById('debito_licenciamento');
    var campoMultas = document.getElementById('debito_multas');
    var totalEl = document.getElementById('debitos-total');
    if (!campoIpva || !campoLicenciamento || !campoMultas || !totalEl) return;

    function recalcularTotal() {
        var soma = [campoIpva, campoLicenciamento, campoMultas].reduce(function (acc, campo) {
            var v = lerValorBR(campo.value);
            return acc + (isNaN(v) ? 0 : v);
        }, 0);
        if (soma > 0) {
            totalEl.textContent = 'Total: R$ ' + formatarValorBR(soma);
        } else {
            totalEl.textContent = '';
        }
    }

    [campoIpva, campoLicenciamento, campoMultas].forEach(function (campo) {
        campo.addEventListener('input', recalcularTotal);
    });
    recalcularTotal();
})();
</script>

<?php $despesasOp = finListarDespesasOperacionais($id); ?>
<div class="card" data-passo="3" data-aba="📝 Contrato">
    <h3>💸 Despesas operacionais</h3>
    <p><small>Pagou a puxada, despachante ou outra despesa deste veículo? Suba o comprovante — o valor é lido automaticamente e vai <strong>pendente</strong> pro financeiro conferir e aprovar.</small></p>
    <?php if ($despesasOp): ?>
    <table class="tabela-oportunidades">
        <thead><tr><th>Despesa</th><th>Valor</th><th>Lançada em</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($despesasOp as $dp):
            $stLbl = ['pendente' => ['⏳ aguardando financeiro', 'badge-aviso'], 'atrasado' => ['⏳ aguardando financeiro', 'badge-aviso'],
                      'pago' => ['✅ aprovada', 'badge-ok'], 'cancelado' => ['🚫 recusada/cancelada', 'badge-atraso']][$dp['status']] ?? [$dp['status'], 'badge-info']; ?>
            <tr>
                <td><?= e($dp['categoria_nome'] ?: $dp['descricao']) ?></td>
                <td>R$ <?= number_format((float)$dp['valor'], 2, ',', '.') ?></td>
                <td><?= date('d/m/Y H:i', strtotime($dp['created_at'])) ?></td>
                <td><span class="badge <?= $stLbl[1] ?>"><?= e($stLbl[0]) ?></span></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
    <?php if ($_SESSION['admin_perfil'] !== 'supervisor'): ?>
    <form method="post" enctype="multipart/form-data" style="margin-top:10px">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="lancar_despesa_operacional">
        <label>Tipo</label>
        <select name="tipo_despesa" required>
            <?php foreach (FIN_DESPESA_OPERACIONAL_TIPOS as $k => $t): ?>
                <option value="<?= e($k) ?>"><?= e($t[0]) ?></option>
            <?php endforeach; ?>
        </select>
        <label>Comprovante (foto ou PDF)</label>
        <input type="file" name="comprovante" accept="image/*,application/pdf" required>
        <label>Valor (R$) — opcional</label>
        <input type="text" inputmode="decimal" name="valor_despesa" placeholder="em branco = lido do comprovante">
        <label>Observação (opcional)</label>
        <input type="text" name="obs_despesa" maxlength="200">
        <button type="submit">📤 Enviar pro financeiro</button>
    </form>
    <?php endif; ?>
</div>

<div class="card" data-passo="5" data-aba="🚗 Veículo">
    <h3>🔍 Checklist de vistoria do veículo</h3>
    <?php if ($op['etapa'] === 'presencial' && !array_filter($avaliacoesVeiculo, fn($a) => $a['tipo'] === 'compra')): ?>
        <div class="alerta-info">📢 Cliente já trouxe o veículo pra avaliação? Registre uma vistoria de recebimento abaixo antes de fechar o negócio.</div>
    <?php endif; ?>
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
            <button type="submit">+ Nova vistoria de recebimento</button>
            <?php else: ?>
            <p><small>⚠️ Nenhum avaliador cadastrado ainda — cadastre um usuário com perfil Avaliador em Usuários antes de criar a vistoria.</small></p>
            <?php endif; ?>
        </form>
    <?php endif; ?>
</div>

</main>
<?php include __DIR__ . '/_abas.php'; ?>
<?php include __DIR__ . '/_wizard_compra.php'; ?>
<script>
// 26/09/2026, "permita copia link para enviar sem depender da instância
// pois estamos com problemas" — botão "📋 Copiar link" ao lado de todo
// link que hoje só sai automático pelo Z-API (wizard de documentos,
// assinatura do contrato): nunca depende de nenhuma instância, sempre
// funciona mesmo com a Z-API fora do ar, pro consultor mandar manualmente
// pelo próprio WhatsApp. Mesmo padrão em admin/venda.php.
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
<?php include __DIR__ . '/_notify.php'; ?>
<?php include __DIR__ . '/_scroll_restore.php'; ?>
<?php include __DIR__ . '/_acao_popup.php'; ?>
<?php include __DIR__ . '/_confirm_dialog.php'; ?>
<?php include __DIR__ . '/_historico_modal.php'; ?>
<?php include __DIR__ . '/_zapi_status.php'; ?>
<?php if ($compraTravada): ?>
<script>
// Trava visual (o servidor já bloqueia): desabilita os formulários das ações travadas.
(function () {
    var travadas = <?= json_encode($op['etapa'] === 'fechado' ? COMPRA_ACOES_TRAVADAS : array_values(array_diff(COMPRA_ACOES_TRAVADAS, ['mudar_etapa', 'marcar_perdida']))) ?>;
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
