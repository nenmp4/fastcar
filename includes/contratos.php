<?php
/**
 * includes/contratos.php — Orquestra o contrato-mestre de COMPRA: monta os
 * dados da oportunidade, gera o PDF (includes/contratos_pdf.php), manda
 * pra assinatura eletrônica (includes/zapsign.php) e, quando assinado,
 * sobe o PDF final pra pasta do cliente no Drive (includes/google_drive.php)
 * e marca como documento da pasta fechada (bloco 8, regra #7).
 *
 * ZapSign substituiu a Assinafy em 13/09/2026 — colunas `contratos.
 * assinafy_doc_id`/`assinafy_signer_id` foram renomeadas via
 * install/migrar.php pra `zapsign_doc_token`/`zapsign_signer_token`;
 * `assinafy_assignment_id` ficou sem uso (a ZapSign não tem esse conceito
 * separado, cria documento+signatário numa chamada só).
 *
 * Módulo de VENDA fica pra outra etapa (decisão do Jean) — não implementado.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/contratos_pdf.php';
require_once __DIR__ . '/zapsign.php';
require_once __DIR__ . '/fipe.php'; // consultaFipeDoValorAtual() no Quadro-Resumo
require_once __DIR__ . '/google_drive.php';
require_once __DIR__ . '/documentos.php'; // garantirPastaDriveCliente()
require_once __DIR__ . '/vendas.php'; // mudarEtapaVenda() — auto-transição ao gerar/assinar contrato de venda
require_once __DIR__ . '/oportunidades.php'; // mudarEtapa()/checklistFechamentoCompleto() — fecha a compra sozinha ao assinar (19/09/2026)
require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/email_templates.php';
require_once __DIR__ . '/promissoria.php'; // Quadro-Resumo do contrato de promissória (27/10/2026)
require_once __DIR__ . '/posse.php'; // contrato de transferência de posse (09/11/2026)
require_once __DIR__ . '/notificacoes.php'; // criarNotificacao() — contrato assinado no sino (30/10/2026)
require_once __DIR__ . '/usuarios.php'; // buscarUsuario() — testemunha 1/2 dinâmicas, ver signatariosExtrasContrato()

const CONTRATOS_STATUS_ZAPSIGN = [
    'signed'  => 'assinado',
    'refused' => 'recusado',
    'pending' => 'enviado',
];

/**
 * Signatários ALÉM da contraparte (vendedor na compra, comprador na venda)
 * — 02/10/2026, "tou falando que todos precisam assinar... bota as duas
 * testemunhas pra assinar". Até aqui FASTCAR e as 2 testemunhas só
 * apareciam IMPRESSAS no PDF (linha de assinatura em branco), mas
 * zapsignCriarDocumentoEAssinatura() nunca mandava elas pra ZapSign — o
 * "Relatório de Assinaturas" sempre fechava em "1 de 1", nunca os 4/4 que
 * o contrato antigo (sistema legado) de fato capturava.
 *
 * Testemunhas viraram DINÂMICAS no mesmo dia, pedido de acompanhamento
 * direto: "próprio consultor vira testemunha fixa pois eles responsável
 * direto... depois ele pode selecionar outro usuário do sistema pra virar
 * testemunha, que seria a segunda". Testemunha 1 é SEMPRE o responsável
 * atual da negociação (consultor na compra, vendedor na venda —
 * `responsavel_id`, lido ao vivo na hora de gerar, reflete reatribuição);
 * testemunha 2 é quem o responsável escolheu pra aquela negociação
 * específica (`oportunidades`/`vendas.testemunha2_usuario_id`, select em
 * admin/oportunidade.php/venda.php). As 2 testemunhas fixas configuradas
 * globalmente em Configurações (testemunha1_nome/cpf/... e testemunha2_*)
 * saíram de uso — ficam órfãs em `config`, mesma disciplina de sempre pra
 * chave sem ganho real em limpar.
 *
 * FASTCAR continua FIXA ("na assinatura da fastcar... isso fica fixo") —
 * telefone/e-mail de contato seguem configuráveis em Configurações (canal
 * de entrega do link pra quem assina de fato em nome da empresa), mas o
 * NOME mandado pra ZapSign agora é sempre a razão social
 * ('FASTCAR SOLUTIONS LTDA'), nunca o nome de uma pessoa — mesmo padrão do
 * contrato antigo real (print do Relatório de Assinaturas da ZapSign:
 * signatário "FAST CAR SOLUTIONS", não um nome próprio). O nome da pessoa
 * que de fato assina (fastcar_signatario_nome/_cpf) passou a aparecer
 * IMPRESSO no PDF como "Representante Legal" — ver _pdfRodapeAssinaturaFastcar()
 * em includes/contratos_pdf.php.
 *
 * Item sem usuário resolvido nunca entra no array
 * (zapsignCriarDocumentoEAssinatura() ignora sozinho quem não tem nome) —
 * nunca bloqueia a geração do contrato por falta de responsável/testemunha
 * cadastrado, mesma disciplina de sempre.
 */
function signatariosExtrasContrato(?int $testemunha1UsuarioId = null, ?int $testemunha2UsuarioId = null): array {
    $extras = [
        [
            'chave' => 'fastcar',
            'nome' => 'FASTCAR SOLUTIONS LTDA',
            'telefone' => getConfig('fastcar_signatario_telefone') ?: '',
            'email' => getConfig('fastcar_signatario_email') ?: '',
        ],
    ];

    if ($testemunha1UsuarioId) {
        $u = buscarUsuario($testemunha1UsuarioId);
        if ($u) {
            $extras[] = ['chave' => 'testemunha1', 'nome' => (string)$u['nome'], 'telefone' => (string)($u['whatsapp'] ?? ''), 'email' => (string)($u['email'] ?? '')];
        }
    }

    if ($testemunha2UsuarioId) {
        $u = buscarUsuario($testemunha2UsuarioId);
        if ($u) {
            $extras[] = ['chave' => 'testemunha2', 'nome' => (string)$u['nome'], 'telefone' => (string)($u['whatsapp'] ?? ''), 'email' => (string)($u['email'] ?? '')];
        }
    }

    return $extras;
}

/** Rótulo amigável pra chave de signatário extra — admin/oportunidade.php e admin/venda.php usam pra listar o link de cada um. */
function signatarioExtraLabel(string $chave): string {
    return match ($chave) {
        'fastcar' => 'FASTCAR',
        'testemunha1' => 'Testemunha 1',
        'testemunha2' => 'Testemunha 2',
        'cedente' => 'Vendedor/Cedente',
        default => $chave,
    };
}

/**
 * Grava, dentro de `zapsign_signers_extra_json`, o status/data de
 * assinatura de CADA signatário individual (06/10/2026, ver bullet
 * completo em zapsignSincronizarContrato()) — reaproveita a MESMA coluna
 * já usada pra guardar token/sign_url de cada extra (fastcar/testemunha1/
 * testemunha2), só acrescenta `status`/`assinado_em` ao lado do que já
 * tinha, nunca sobrescreve token/sign_url. O signatário PRINCIPAL (sem
 * "chave" própria, token vive em `zapsign_signer_token`) usa a chave
 * reservada `_principal` (nunca colide com fastcar/testemunha1/
 * testemunha2, nomes reais de `signatariosExtrasContrato()`).
 * Casa cada item de `$signersRaw` (array cru de `doc.signers[]`) pelo
 * `token` — nunca por posição/índice, mais seguro contra a ZapSign
 * reordenar a lista. Item cujo token não bate com nenhum conhecido é
 * ignorado (nunca grava lixo). Sempre best-effort, nunca lança — chamada
 * de dentro do loop de sincronização, que não pode travar por causa
 * disso.
 */
function zapsignAtualizarDetalhePorSignatario(int $contratoId, array $c, array $signersRaw): void {
    if (!$signersRaw) return;
    try {
        $extra = json_decode($c['zapsign_signers_extra_json'] ?? '{}', true) ?: [];

        $chavePorToken = [];
        if (!empty($c['zapsign_signer_token'])) {
            $chavePorToken[(string)$c['zapsign_signer_token']] = '_principal';
        }
        foreach ($extra as $chave => $dados) {
            if (!empty($dados['token'])) $chavePorToken[(string)$dados['token']] = $chave;
        }
        if (!$chavePorToken) return;

        $mudou = false;
        foreach ($signersRaw as $s) {
            $token = (string)($s['token'] ?? '');
            if ($token === '' || !isset($chavePorToken[$token])) continue;
            $chave = $chavePorToken[$token];
            $extra[$chave]['status']      = (string)($s['status'] ?? '');
            $extra[$chave]['assinado_em'] = $s['signed_at'] ?? null;
            $mudou = true;
        }
        if ($mudou) {
            getDB()->prepare("UPDATE contratos SET zapsign_signers_extra_json = ? WHERE id = ?")
                ->execute([json_encode($extra), $contratoId]);
        }
    } catch (Throwable $e) {
        // best-effort — nunca derruba a sincronização por causa do detalhe
    }
}

/**
 * Monta, pra exibir na tela, o status de assinatura de CADA signatário
 * configurado do contrato (principal + FASTCAR/testemunha1/testemunha2,
 * só os que de fato entraram como signatário de verdade) — 06/10/2026,
 * "como saber quem já assinou" + achado real "cliente e as testemunhas já
 * assinaram" enquanto a tela ainda mostrava todo mundo em
 * "também precisa assinar" pra sempre: o status AGREGADO do contrato
 * (`contratos.status`) só vira 'assinado' quando TODO mundo termina, e a
 * lista antiga nunca distinguia quem já tinha ido. Lê o que
 * `zapsignAtualizarDetalhePorSignatario()` grava a cada sincronização —
 * reflete progresso PARCIAL em tempo real, não só o momento final.
 * @return array cada item: ['chave','label','assinado'=>bool,'status_raw'=>?string,'assinado_em'=>?string,'sign_url'=>string]
 */
function contratoSignatariosComStatus(array $ct): array {
    $extra = json_decode($ct['zapsign_signers_extra_json'] ?? '{}', true) ?: [];
    $campos = json_decode($ct['campos_json'] ?? '{}', true) ?: [];
    $ehVenda = ($ct['tipo'] ?? '') === 'venda';
    $nomePrincipal = $ehVenda ? ($campos['comprador_nome'] ?? '') : ($campos['vendedor_nome'] ?? '');

    $principal = $extra['_principal'] ?? [];
    $itens = [[
        'chave'       => '_principal',
        'label'       => $nomePrincipal ?: ($ehVenda ? 'Comprador(a)' : 'Vendedor(a)'),
        'assinado'    => ($principal['status'] ?? '') === 'signed',
        'status_raw'  => $principal['status'] ?? null,
        'assinado_em' => $principal['assinado_em'] ?? null,
        'sign_url'    => (string)($ct['sign_url'] ?? ''),
    ]];
    foreach (['fastcar', 'testemunha1', 'testemunha2'] as $chave) {
        if (empty($extra[$chave]['token'])) continue; // nunca configurado, nem entrou como signatário desse contrato
        $itens[] = [
            'chave'       => $chave,
            'label'       => signatarioExtraLabel($chave),
            'assinado'    => ($extra[$chave]['status'] ?? '') === 'signed',
            'status_raw'  => $extra[$chave]['status'] ?? null,
            'assinado_em' => $extra[$chave]['assinado_em'] ?? null,
            'sign_url'    => (string)($extra[$chave]['sign_url'] ?? ''),
        ];
    }
    return $itens;
}

function formatarDataExtensoPtBr(string $dataYmd): string {
    $meses = [1 => 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho',
              'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
    $ts = strtotime($dataYmd) ?: time();
    return date('d', $ts) . ' de ' . $meses[(int)date('n', $ts)] . ' de ' . date('Y', $ts);
}

/** Monta os campos do merge do contrato de compra a partir da oportunidade+cliente. */
function montarCamposContratoCompra(int $oportunidadeId): ?array {
    $db = getDB();
    $stmt = $db->prepare("
        SELECT o.*, c.id AS cliente_id, c.nome AS cliente_nome, c.telefone, c.email, c.cpf, c.rg, c.cnh,
               c.nacionalidade, c.estado_civil, c.profissao, c.endereco
        FROM oportunidades o JOIN clientes c ON c.id = o.cliente_id
        WHERE o.id = ?
    ");
    $stmt->execute([$oportunidadeId]);
    $op = $stmt->fetch();
    if (!$op) return null;

    $percentual = ($op['valor_fipe_referencia'] && $op['valor_ofertado'])
        ? round((float)$op['valor_ofertado'] / (float)$op['valor_fipe_referencia'] * 100, 2)
        : 0.0;

    return [
        'vendedor_nome'                 => $op['cliente_nome'] ?: '',
        'vendedor_nacionalidade'        => $op['nacionalidade'] ?: 'brasileiro(a)',
        'vendedor_estado_civil'         => $op['estado_civil'] ?: '',
        'vendedor_profissao'            => $op['profissao'] ?: '',
        'vendedor_rg'                   => $op['rg'] ?: '',
        'vendedor_cpf'                  => $op['cpf'] ?: '',
        'vendedor_cnh'                  => $op['cnh'] ?: '',
        'vendedor_endereco'             => $op['endereco'] ?: '',
        // 06/10/2026 — "adicionar dados do cliente no contrato de compra, o
        // email do cliente não aparece": o lado de VENDA já inclui
        // telefone/e-mail do COMPRADOR na cláusula de qualificação das
        // partes (comprador_telefone/comprador_email, ver abaixo) desde a
        // criação do módulo, mas o lado de COMPRA nunca expôs os
        // equivalentes do VENDEDOR sob esse nome — só existiam como
        // `_telefone`/`_email` (campos "internos", usados só pra
        // ZapSign/e-mail complementar, nunca interpolados no PDF).
        'vendedor_telefone'             => $op['telefone'] ?: '',
        'vendedor_email'                => $op['email'] ?: '',
        'veiculo_marca'                 => $op['veiculo_marca'] ?: '',
        'veiculo_modelo'                => $op['veiculo_modelo'] ?: '',
        'veiculo_ano'                   => $op['veiculo_ano'] ?: '',
        'veiculo_placa'                 => $op['veiculo_placa'] ?: '',
        'veiculo_renavam'               => $op['veiculo_renavam'] ?: '',
        'veiculo_chassi'                => $op['veiculo_chassi'] ?: '',
        'valor_fipe_referencia'         => $op['valor_fipe_referencia'] !== null ? (float)$op['valor_fipe_referencia'] : null,
        'percentual_fipe'               => $percentual,
        // 27/10/2026 — consulta PlacaFIPE que originou o valor (código,
        // tabela, data); vazio quando o valor foi digitado à mão.
        'fipe_consulta'                 => (function () use ($op, $oportunidadeId) {
            $fc = consultaFipeDoValorAtual($oportunidadeId, $op['valor_fipe_referencia'] !== null ? (float)$op['valor_fipe_referencia'] : null);
            if (!$fc) return '';
            $partes = array_filter([
                $fc['codigo_fipe'] ? 'cód. FIPE ' . $fc['codigo_fipe'] : '',
                $fc['mes_referencia'] ? 'tabela ' . $fc['mes_referencia'] : '',
                'consultada em ' . date('d/m/Y', strtotime($fc['created_at'])),
            ]);
            return implode(', ', $partes);
        })(),
        'valor_pago_vendedor'           => $op['valor_ofertado'] !== null ? (float)$op['valor_ofertado'] : null,
        // 01/10/2026, "adiciona campo de pagamento do cedente para qual
        // pix a empresa está transferido no caso da compra" — chave PIX
        // do vendedor, só informativa (nunca bloqueia geração do
        // contrato), citada no Quadro-Resumo (ver gerarPdfContratoCompra()).
        'pix_pagamento_cedente'         => $op['pix_pagamento_cedente'] ?: '',
        'condicao_pagamento_cedente'    => trim((string)($op['condicao_pagamento_cedente'] ?? '')),
        'parcelas_pagas_fastcar_texto'  => trim((string)($op['parcelas_pagas_fastcar_texto'] ?? '')),
        // 27/10/2026 — declaração de débitos (IPVA/licenciamento/multas) na data.
        'debitos_existem'               => $op['debitos_existem'] === null ? null : (int)$op['debitos_existem'],
        'autoriza_uso_imagem'           => ($op['autoriza_uso_imagem'] ?? null) === null ? null : (int)$op['autoriza_uso_imagem'],
        'debitos_referencias'           => trim((string)($op['debitos_referencias'] ?? '')),
        'banco_financiamento'           => $op['banco_financiamento'] ?: '',
        'contrato_financiamento_numero' => $op['contrato_financiamento_numero'] ?: '',
        'saldo_financiamento_atual'     => $op['saldo_financiamento_atual'] !== null ? (float)$op['saldo_financiamento_atual'] : null,
        'responsavel_registral'         => $op['cliente_nome'] ?: '',
        'terceiro_quitacao'             => $op['terceiro_quitacao'] ?: '',
        'data_entrega_posse'            => $op['data_entrega_posse'] ? date('d/m/Y', strtotime($op['data_entrega_posse'])) : date('d/m/Y'),
        // Prazo pra quitar o financiamento — 17/09/2026, "prazo máximo para
        // quitação do financiamento é de 12 a 18 meses podendo prolongar
        // para 24 meses": antes vinha FIXO em "24 meses" direto no texto das
        // cláusulas (1.3/4.1/5ª/18.3) e no Quadro-Resumo, sem nenhum campo
        // pra negociar por oportunidade. `null` (nunca um número chutado
        // aqui, regra #3) quando a oportunidade ainda não tem o valor —
        // verificarCamposObrigatoriosContrato() bloqueia a geração do
        // contrato sem esse campo preenchido explicitamente.
        'prazo_quitacao_meses'          => $op['prazo_quitacao_meses'] !== null ? (int)$op['prazo_quitacao_meses'] : null,
        'seguro_texto'                  => $op['seguro_texto'] ?: '',
        'encargos_texto'                => $op['encargos_texto'] ?: '',
        // Testemunha 1 = responsável ATUAL da oportunidade (consultor),
        // testemunha 2 = quem ele escolheu pra essa negociação — dinâmico,
        // 02/10/2026, ver signatariosExtrasContrato() acima. 'nunca
        // chuta — sem responsável/sem seleção, linha sai em branco no PDF.
        ...contratoCamposTestemunhas((int)($op['responsavel_id'] ?? 0) ?: null, (int)($op['testemunha2_usuario_id'] ?? 0) ?: null),
        // "Representante Legal" impresso no PDF, abaixo de "FASTCAR
        // SOLUTIONS LTDA" — essa parte CONTINUA fixa em Configurações
        // (02/10/2026, "na assinatura da fastcar... isso fica fixo").
        'fastcar_signatario_nome'       => getConfig('fastcar_signatario_nome') ?: '',
        'fastcar_signatario_cpf'        => getConfig('fastcar_signatario_cpf') ?: '',
        'data_extenso'                  => formatarDataExtensoPtBr(date('Y-m-d')),
        '_telefone'                     => $op['telefone'],
        '_email'                        => $op['email'] ?: '',
        '_cliente_id'                   => (int)$op['cliente_id'],
    ];
}

/**
 * Lookup compartilhado entre compra e venda — monta as 4 chaves
 * testemunha1_nome/cpf, testemunha2_nome/cpf + os 2 ids internos
 * (_testemunha1_usuario_id/_testemunha2_usuario_id, usados só pra
 * repassar pra signatariosExtrasContrato() na hora de enviar pra
 * assinatura). Usuário sem CPF preenchido ainda aparece como testemunha
 * NA ZAPSIGN (o nome já é o suficiente pra assinar eletronicamente), mas
 * a linha IMPRESSA mostra CPF em branco — mesma disciplina de sempre.
 */
function contratoCamposTestemunhas(?int $testemunha1UsuarioId, ?int $testemunha2UsuarioId): array {
    $t1 = $testemunha1UsuarioId ? buscarUsuario($testemunha1UsuarioId) : null;
    $t2 = $testemunha2UsuarioId ? buscarUsuario($testemunha2UsuarioId) : null;
    return [
        'testemunha1_nome'           => $t1['nome'] ?? '',
        'testemunha1_cpf'            => $t1['cpf'] ?? '',
        'testemunha2_nome'           => $t2['nome'] ?? '',
        'testemunha2_cpf'            => $t2['cpf'] ?? '',
        '_testemunha1_usuario_id'    => $testemunha1UsuarioId,
        '_testemunha2_usuario_id'    => $testemunha2UsuarioId,
    ];
}

/**
 * Campos sem os quais o contrato não deveria nem ser gerado — "campos
 * essenciais... não poderão ficar em branco" (cláusula 27.2 do próprio
 * modelo). Retorna a lista de rótulos faltando (vazio = tudo ok).
 */
function verificarCamposObrigatoriosContrato(array $campos): array {
    $obrigatorios = [
        'vendedor_nome' => 'Nome do vendedor', 'vendedor_cpf' => 'CPF do vendedor',
        'vendedor_rg' => 'RG do vendedor', 'veiculo_marca' => 'Marca do veículo',
        'veiculo_modelo' => 'Modelo do veículo', 'valor_pago_vendedor' => 'Valor ofertado ao vendedor (bloco 6)',
        // 17/09/2026 — deixou de ser fixo em 24 meses nas cláusulas, então
        // agora precisa vir preenchido explicitamente antes de gerar
        // (nunca cair num "24" chutado só porque o campo ficou vazio).
        'prazo_quitacao_meses' => 'Prazo pra quitar o financiamento (card "Financiamento e contrato de compra")',
        // 09/11/2026 — "Tabela Fipe tem ser campo obrigatório".
        'valor_fipe_referencia' => 'Valor da Tabela FIPE de referência (card "Financiamento e contrato de compra")',
    ];
    $faltando = [];
    foreach ($obrigatorios as $campo => $label) {
        if (empty($campos[$campo]) && $campos[$campo] !== 0.0) $faltando[] = $label;
    }
    // 27/10/2026 — "Na presente data existem débitos em aberto (IPVA,
    // licenciamento ou multas)?" é obrigatório; se Sim, as referências também.
    if (array_key_exists('debitos_existem', $campos)) {
        if ($campos['debitos_existem'] === null) {
            $faltando[] = 'Débitos em aberto na data — responda Sim ou Não (card "Dados do veículo")';
        } elseif ($campos['debitos_existem'] === 1 && ($campos['debitos_referencias'] ?? '') === '') {
            $faltando[] = 'Referências dos débitos em aberto (IPVA/licenciamento/multas)';
        }
    }
    // 27/10/2026 — autorização de uso de imagem/voz: consultor pergunta e marca Sim ou Não.
    if (array_key_exists('autoriza_uso_imagem', $campos) && $campos['autoriza_uso_imagem'] === null) {
        $faltando[] = 'Autorização de uso de imagem e voz — marque Sim ou Não (card "Financiamento e contrato de compra")';
    }
    return $faltando;
}

/**
 * Gera o PDF do contrato de compra SÓ PRA VISUALIZAR — pedido direto
 * (17/09/2026, "gerar contrato manual só para visualizar antes de enviar
 * para cliente... conferir antes os dados"): antes disso o único botão
 * ("Gerar contrato e enviar pra assinatura") já disparava a ZapSign na
 * hora, sem nenhum jeito de conferir os dados mesclados (nome, veículo,
 * valores, cláusulas) antes do cliente já ter recebido o link de
 * assinatura de verdade. Nunca chama a ZapSign, nunca manda e-mail —
 * só gera o PDF, salva uma cópia (mesmo destino Drive/local de sempre)
 * e registra em `contratos` com `status='gerado'` (o schema/UI já
 * previam esse status — badge "📄 gerado" já existia em
 * admin/oportunidade.php, só faltava um jeito de chegar nele). Gerar de
 * novo depois de corrigir algo na oportunidade SUBSTITUI o rascunho
 * anterior — 30/09/2026, "anderson gerou monte de previa... não deixe
 * ficar gerando monte apenas 1" (antes criava uma linha nova por clique,
 * empilhando sem fim; ver excluirContratoPreview() logo abaixo pra
 * exclusão manual) — nunca toca em `enviado`/`assinado`/etc, o botão de
 * enviar pra assinatura continua independente, gera a própria cópia
 * final na hora de enviar de verdade.
 * Mesma validação de campos obrigatórios de `gerarEEnviarContratoCompra()`
 * (regra: nunca gerar contrato faltando dado essencial da cláusula 27.2).
 */
function gerarContratoCompraPreview(int $oportunidadeId, ?int $usuarioId): array {
    $campos = montarCamposContratoCompra($oportunidadeId);
    if (!$campos) return ['ok' => false, 'erro' => 'Oportunidade não encontrada.'];

    $faltando = verificarCamposObrigatoriosContrato($campos);
    if ($faltando) {
        return ['ok' => false, 'erro' => 'Faltam dados obrigatórios pra gerar o contrato: ' . implode(', ', $faltando) . '.'];
    }

    // 27/10/2026 — o limite de 25% da FIPE saiu do contrato (cláusula 1.2 e
    // Quadro-Resumo), então não existe mais aviso de "excede o limite".
    $avisos = [];
    $aviso = $avisos ? implode(' ', $avisos) : null;

    $pdfPath = gerarPdfContratoCompra($campos);
    $nomeDoc = 'Contrato de Compra (rascunho) - ' . ($campos['vendedor_nome'] ?: "Oportunidade #{$oportunidadeId}");

    $nomeArquivoCopia = 'contrato_compra_preview_' . $oportunidadeId . '_' . time() . '.pdf';
    $copia = salvarArquivoGeradoComoDocumento(
        $campos['_cliente_id'], $campos['vendedor_nome'], $pdfPath, $nomeArquivoCopia,
        'application/pdf', 'contratos/' . $oportunidadeId
    );
    @unlink($pdfPath);

    $db = getDB();
    // 30/09/2026, "anderson gerou monte de previa do contratro... não
    // deixe ficar gerando monte apenas 1" — cada clique em "só
    // visualizar" criava uma linha NOVA, empilhando sem fim; agora nunca
    // acumula mais de 1 rascunho vivo por oportunidade — regenerar
    // sempre substitui o anterior (nunca toca em `enviado`/`assinado`/
    // etc, esses são documento real que já saiu do sistema).
    $db->prepare("DELETE FROM contratos WHERE oportunidade_id = ? AND tipo = 'compra' AND status = 'gerado'")
        ->execute([$oportunidadeId]);
    $db->prepare("
        INSERT INTO contratos
            (oportunidade_id, tipo, nome, campos_json, status, drive_file_id, arquivo_url, created_by)
        VALUES (?, 'compra', ?, ?, 'gerado', ?, ?, ?)
    ")->execute([
        $oportunidadeId, $nomeDoc, json_encode($campos), $copia['drive_file_id'], $copia['arquivo_url'], $usuarioId,
    ]);

    return ['ok' => true, 'contrato_id' => (int)$db->lastInsertId(), 'aviso' => $aviso];
}

/**
 * Exclui um contrato que foi só GERADO pra visualização (nunca mandado
 * pra assinatura) — 30/09/2026, "anderson gerou monte de previa do
 * contratro permita ele exluir". Nunca toca em contrato
 * enviado/visualizado/assinado/recusado/erro — esse já é documento real
 * que saiu do sistema ou tem rastro de assinatura, não é "rascunho" pra
 * apagar. Funciona tanto pra contrato de compra quanto de venda, mesma
 * tabela `contratos`.
 */
function excluirContratoPreview(int $contratoId): array {
    $db = getDB();
    $stmt = $db->prepare("SELECT status FROM contratos WHERE id = ?");
    $stmt->execute([$contratoId]);
    $status = $stmt->fetchColumn();
    if ($status === false) {
        return ['ok' => false, 'erro' => 'Contrato não encontrado.'];
    }
    if ($status !== 'gerado') {
        return ['ok' => false, 'erro' => 'Só dá pra excluir um rascunho (nunca enviado pra assinatura) — esse já foi enviado/assinado.'];
    }
    $db->prepare("DELETE FROM contratos WHERE id = ? AND status = 'gerado'")->execute([$contratoId]);
    return ['ok' => true, 'erro' => null];
}

/**
 * 29/10/2026, "tentativa de envio foi 5 vezes agora foi" — o documento já
 * foi criado na ZapSign (e o link já saiu pro cliente) quando chega aqui;
 * se o INSERT batesse em "database is locked", a exceção subia, a tela
 * mostrava erro e a pessoa clicava de novo — gerando OUTRO documento e
 * outro link. Tenta gravar até 3x; se ainda falhar, loga o doc_token
 * (nunca perde o rastro) e devolve 0 pro caller avisar "não reenvie".
 */
function _contratoGravarEnviado(string $sql, array $params, string $docToken): int {
    $db = getDB();
    for ($tentativa = 1; $tentativa <= 3; $tentativa++) {
        try {
            $db->prepare($sql)->execute($params);
            return (int)$db->lastInsertId();
        } catch (PDOException $e) {
            if ($tentativa < 3 && stripos($e->getMessage(), 'locked') !== false) {
                usleep(800000);
                continue;
            }
            if (function_exists('zapsignLogEnvio')) {
                zapsignLogEnvio('nao_registrado', 'doc_token=' . $docToken, 200, $e->getMessage() . ' | params=' . json_encode($params, JSON_UNESCAPED_UNICODE));
            }
            // 06/11/2026 — guarda o INSERT inteiro pra cron/zapsign_sync.php
            // registrar sozinho daqui a pouco (contratosRecuperarNaoRegistrados()).
            try {
                $dirP = __DIR__ . '/../storage/contratos_pendentes';
                if (!is_dir($dirP)) @mkdir($dirP, 0775, true);
                @file_put_contents($dirP . '/' . preg_replace('/[^a-zA-Z0-9_-]/', '', $docToken) . '.json',
                    json_encode(['doc_token' => $docToken, 'sql' => $sql, 'params' => $params], JSON_UNESCAPED_UNICODE));
            } catch (Throwable $e2) {
            }
            return 0;
        }
    }
    return 0;
}

/**
 * 07/12/2026, "quando envia contrato... lock in mais enviar normal" — o
 * contrato já foi criado na ZapSign e registrado quando chega nos passos
 * seguintes (cancelar o contrato anterior, status do e-mail, etapa da
 * venda). Se um deles batia em "database is locked", a exceção subia e a
 * tela mostrava erro mesmo com o contrato enviado. Tenta até 3x e nunca
 * lança: devolve false pro caller avisar o que ficou pendente.
 */
function _contratoPassoPosEnvio(callable $passo, string $rotulo): bool {
    for ($tentativa = 1; $tentativa <= 3; $tentativa++) {
        try {
            $passo();
            return true;
        } catch (Throwable $e) {
            if ($tentativa < 3 && stripos($e->getMessage(), 'locked') !== false) {
                usleep(800000);
                continue;
            }
            error_log('[contrato pos-envio] ' . $rotulo . ': ' . $e->getMessage());
            return false;
        }
    }
    return false;
}

/**
 * 06/11/2026, log real: "nao_registrado ... database is locked" — o contrato
 * de venda do Jocimar saiu pra ZapSign (cliente recebeu o link) mas não
 * ficou registrado, porque o banco estava ocupado. Chamado pelo
 * cron/zapsign_sync.php (a cada 5 min): registra de novo o que ficou de
 * fora, de 2 fontes —
 *  1) storage/contratos_pendentes/{doc_token}.json (INSERT completo
 *     guardado por _contratoGravarEnviado() daqui pra frente);
 *  2) linhas "nao_registrado" antigas do storage/logs/zapsign_envio.log
 *     (só traz doc_token + oportunidade/venda — refaz os campos a partir
 *     da negociação e pega os links de assinatura direto da ZapSign).
 * Idempotente: doc_token que já está em `contratos` nunca é inserido de
 * novo. Depois de registrar faz o mesmo que o envio normal faz depois do
 * INSERT (cancela contrato anterior da mesma negociação; venda vai pra
 * "contrato enviado"). Devolve quantos registrou.
 */
function contratosRecuperarNaoRegistrados(?callable $log = null): int {
    $db = getDB();
    $log ??= static function (string $m): void {};
    $existe = $db->prepare("SELECT id FROM contratos WHERE zapsign_doc_token = ?");
    $registrados = 0;

    $posInsert = function (int $contratoId) use ($db, $log): void {
        $c = $db->query("SELECT tipo, oportunidade_id, venda_id, created_by FROM contratos WHERE id = " . $contratoId)->fetch();
        if (!$c) return;
        cancelarContratosAnterioresDaNegociacao((string)$c['tipo'], $contratoId, (int)$c['oportunidade_id'], $c['venda_id'] !== null ? (int)$c['venda_id'] : null);
        if ($c['tipo'] === 'venda' && $c['venda_id']) {
            $et = $db->query("SELECT etapa FROM vendas WHERE id = " . (int)$c['venda_id'])->fetchColumn();
            if (in_array($et, ['crm_preenchido', 'negociacao'], true)) {
                mudarEtapaVenda((int)$c['venda_id'], 'contrato_enviado', $c['created_by'] ? (int)$c['created_by'] : null, 'Contrato enviado pra assinatura (registrado depois — o banco estava ocupado na hora do envio)');
            }
        }
    };

    // 1) pendentes completos
    $dirP = __DIR__ . '/../storage/contratos_pendentes';
    foreach (glob($dirP . '/*.json') ?: [] as $arq) {
        $p = json_decode((string)@file_get_contents($arq), true);
        if (!is_array($p) || empty($p['doc_token']) || empty($p['sql'])) { @unlink($arq); continue; }
        $existe->execute([$p['doc_token']]);
        if ($existe->fetchColumn()) { @unlink($arq); continue; }
        try {
            $db->prepare($p['sql'])->execute($p['params']);
            $id = (int)$db->lastInsertId();
            @unlink($arq);
            $posInsert($id);
            $registrados++;
            $log("Contrato #{$id} registrado depois (doc_token {$p['doc_token']}).");
        } catch (Throwable $e) {
            $log("Pendente {$p['doc_token']} ainda não registrou: " . $e->getMessage());
        }
    }

    // 2) linhas antigas do log
    $logArq = __DIR__ . '/../storage/logs/zapsign_envio.log';
    if (!is_file($logArq)) return $registrados;
    $linhas = @file($logArq, FILE_IGNORE_NEW_LINES) ?: [];
    foreach ($linhas as $l) {
        if (!preg_match('/\] nao_registrado .*doc="doc_token=([a-zA-Z0-9-]+)".*\| params=\[(\d+),(?:(\d+|null),)?"/', $l, $m)) continue;
        $docToken = $m[1];
        $opId = (int)$m[2];
        $vendaId = (isset($m[3]) && $m[3] !== '' && $m[3] !== 'null') ? (int)$m[3] : null;
        $existe->execute([$docToken]);
        if ($existe->fetchColumn()) continue;
        if (getConfig('contrato_recuperar_desistiu_' . $docToken) === '1') continue;
        try {
            $st = zapsignStatusDocumento($docToken);
            if (isset($st['error'])) { $log("ZapSign não achou {$docToken}: {$st['error']}"); continue; }
            $signers = $st['signers'];
            if ($vendaId) {
                $campos = montarCamposContratoVenda($vendaId);
                if (!$campos) { setConfig('contrato_recuperar_desistiu_' . $docToken, '1'); continue; }
                $tipo = 'venda';
                $nomeDoc = (($campos['_tipo_contrato'] ?? 'venda') === 'locacao' ? 'Contrato de Locação - ' : 'Contrato de Venda - ') . ($campos['comprador_nome'] ?: "Venda #{$vendaId}");
                $opId = (int)($campos['_oportunidade_id'] ?: $opId);
            } else {
                $campos = montarCamposContratoCompra($opId);
                if (!$campos) { setConfig('contrato_recuperar_desistiu_' . $docToken, '1'); continue; }
                $tipo = 'compra';
                $nomeDoc = 'Contrato de Compra - ' . ($campos['vendedor_nome'] ?: "Oportunidade #{$opId}");
            }
            $extras = [];
            $i = 1;
            foreach (signatariosExtrasContrato($campos['_testemunha1_usuario_id'] ?? null, $campos['_testemunha2_usuario_id'] ?? null) as $x) {
                $sg = $signers[$i++] ?? null;
                if ($sg && !empty($sg['token'])) $extras[$x['chave']] = ['token' => (string)$sg['token'], 'sign_url' => (string)($sg['sign_url'] ?? '')];
            }
            $db->prepare("
                INSERT INTO contratos (oportunidade_id, venda_id, tipo, nome, campos_json, zapsign_doc_token, zapsign_signer_token, sign_url, zapsign_signers_extra_json, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'enviado')
            ")->execute([$opId, $vendaId, $tipo, $nomeDoc, json_encode($campos), $docToken,
                (string)($signers[0]['token'] ?? ''), (string)($signers[0]['sign_url'] ?? ''), json_encode($extras)]);
            $id = (int)$db->lastInsertId();
            $posInsert($id);
            $registrados++;
            $log("Contrato #{$id} recuperado do log (doc_token {$docToken}, " . ($vendaId ? "venda #{$vendaId}" : "oportunidade #{$opId}") . ').');
        } catch (Throwable $e) {
            $log("Recuperar {$docToken}: " . $e->getMessage());
        }
    }
    return $registrados;
}

/**
 * Gera o PDF, sobe pra assinatura eletrônica e registra em `contratos`.
 * Retorna ['ok'=>bool, 'erro'=>?string, 'contrato_id'=>?int, 'sign_url'=>?string, 'aviso'=>?string].
 */
function gerarEEnviarContratoCompra(int $oportunidadeId, ?int $usuarioId): array {
    $campos = montarCamposContratoCompra($oportunidadeId);
    if (!$campos) return ['ok' => false, 'erro' => 'Oportunidade não encontrada.'];

    $faltando = verificarCamposObrigatoriosContrato($campos);
    if ($faltando) {
        return ['ok' => false, 'erro' => 'Faltam dados obrigatórios pra gerar o contrato: ' . implode(', ', $faltando) . '.'];
    }

    // 27/10/2026 — o limite de 25% da FIPE saiu do contrato (cláusula 1.2 e
    // Quadro-Resumo), então não existe mais aviso de "excede o limite".
    $avisos = [];
    // Cliente sem e-mail cadastrado (wizard antigo, ou cliente ainda não
    // confirmou a 1ª etapa) — a ZapSign segue mandando só por
    // telefone/WhatsApp, nunca trava o envio do contrato por causa disso,
    // só avisa pro consultor completar em admin/cliente_detalhe.php.
    if (!$campos['_email']) {
        $avisos[] = 'Cliente sem e-mail cadastrado — o contrato vai só pelo WhatsApp/telefone pra assinatura. Complete o e-mail em Clientes pra também mandar por e-mail.';
    }
    $aviso = $avisos ? implode(' ', $avisos) : null;

    $pdfPath = gerarPdfContratoCompra($campos);
    $nomeDoc = 'Contrato de Compra - ' . ($campos['vendedor_nome'] ?: "Oportunidade #{$oportunidadeId}");

    // Guarda uma cópia própria (Drive preferido, storage/uploads/ como
    // fallback — mesmo padrão de includes/documentos.php) ANTES de mandar
    // pra assinatura, pra dar pra visualizar o contrato no sistema
    // (admin/ver_contrato.php) mesmo enquanto ainda está esperando
    // assinatura — nunca dependeu disso pra decidir se segue com o envio.
    $nomeArquivoCopia = 'contrato_compra_' . $oportunidadeId . '_' . time() . '.pdf';
    $copia = salvarArquivoGeradoComoDocumento(
        $campos['_cliente_id'], $campos['vendedor_nome'], $pdfPath, $nomeArquivoCopia,
        'application/pdf', 'contratos/' . $oportunidadeId
    );

    // ZapSign cria documento + signatário numa chamada só (diferente da
    // Assinafy, que precisava de 3 chamadas separadas) — telefone e e-mail
    // são os canais de verificação/notificação quando existem (pedido do
    // José/Jean, 14/09/2026: "vamos enviar no email dele o contrato").
    $docRes = zapsignCriarDocumentoEAssinatura($pdfPath, $nomeDoc, $campos['vendedor_nome'], $campos['_telefone'], $campos['_email'], signatariosExtrasContrato($campos['_testemunha1_usuario_id'], $campos['_testemunha2_usuario_id']));
    @unlink($pdfPath);
    if (isset($docRes['error'])) {
        return ['ok' => false, 'erro' => 'Falha ao enviar pra assinatura: ' . $docRes['error']];
    }
    _contratoPosicionarAssinaturas($pdfPath, $docRes);

    $contratoId = _contratoGravarEnviado("
        INSERT INTO contratos
            (oportunidade_id, tipo, nome, campos_json, zapsign_doc_token, zapsign_signer_token, sign_url, zapsign_signers_extra_json, status, drive_file_id, arquivo_url, created_by)
        VALUES (?, 'compra', ?, ?, ?, ?, ?, ?, 'enviado', ?, ?, ?)
    ", [
        $oportunidadeId, $nomeDoc, json_encode($campos), $docRes['doc_token'], $docRes['signer_token'],
        $docRes['sign_url'], json_encode($docRes['signers_extra'] ?? []), $copia['drive_file_id'], $copia['arquivo_url'], $usuarioId,
    ], $docRes['doc_token']);
    if ($contratoId === 0) {
        return ['ok' => false, 'erro' => 'O contrato FOI enviado pra assinatura na ZapSign, mas o sistema não conseguiu registrar agora (banco ocupado). NÃO envie de novo — o cliente já recebeu o link. Ele vai aparecer aqui sozinho em até 5 minutos (token ' . $docRes['doc_token'] . ').'];
    }
    $db = getDB();
    $pendentesPos = [];
    if (!_contratoPassoPosEnvio(fn() => cancelarContratosAnterioresDaNegociacao('compra', $contratoId, $oportunidadeId, null), "cancelar anteriores (compra #{$contratoId})")) {
        $pendentesPos[] = 'cancelar o contrato anterior desta negociação (faça pelo botão de cancelar, se houver um antigo pendente)';
    }

    // Aviso complementar por e-mail (16/09/2026, "cria todos os templates")
    // — a ZapSign já manda o link de assinatura de verdade por conta
    // própria (telefone/e-mail, includes/zapsign.php); este é só um
    // "está a caminho" com a cara da Fastcar, nunca compete com o link
    // oficial de assinatura. Best-effort, nunca pode travar a geração do
    // contrato (já foi criado/salvo acima, independente disso).
    //
    // 30/09/2026, "status contrato entregue no email - ou falha email não
    // existe ou ero api" — antes disso o envio era fire-and-forget (nunca
    // checava o retorno de enviarEmail()), sem jeito nenhum de saber se
    // chegou. envio_email_status distingue as 3 causas possíveis de "não
    // entregue" ('sem_email' = cliente sem e-mail cadastrado, nada a
    // tentar; 'falhou' = tentou e a API/credencial deu erro) de 'entregue'
    // (sucesso confirmado) — mostrado junto do botão de reenvio por
    // WhatsApp em admin/oportunidade.php/venda.php.
    if ($campos['_email']) {
        $corpoEmail = "<p>Olá, " . htmlspecialchars($campos['vendedor_nome'] ?: '', ENT_QUOTES) . "!</p>"
            . "<p>O contrato de compra do seu veículo (<strong>" . htmlspecialchars(trim($campos['veiculo_marca'] . ' ' . $campos['veiculo_modelo']), ENT_QUOTES) . "</strong>) "
            . "acaba de ser enviado pra assinatura eletrônica.</p>"
            . "<p>Você vai receber um link de assinatura da ZapSign, nossa plataforma parceira, por WhatsApp"
            . ($campos['_email'] ? ' e/ou e-mail' : '') . ". Basta seguir as instruções por lá pra assinar.</p>"
            . "<p>Qualquer dúvida, é só chamar a gente.</p>";
        $emailOk = enviarEmail($campos['_email'], 'Contrato enviado pra assinatura — Fastcar', emailLayout($corpoEmail), $campos['vendedor_nome'] ?: '') === true;
        $envioEmailStatus = $emailOk ? 'entregue' : 'falhou';
    } else {
        $envioEmailStatus = 'sem_email';
    }
    _contratoPassoPosEnvio(fn() => $db->prepare("
        UPDATE contratos SET envio_email_status = ?, envio_email_em = CASE WHEN ? = 'entregue' THEN datetime('now','localtime') ELSE NULL END WHERE id = ?
    ")->execute([$envioEmailStatus, $envioEmailStatus, $contratoId]), "status do e-mail (contrato #{$contratoId})");

    if ($pendentesPos) {
        $aviso = trim(($aviso ? $aviso . ' ' : '') . 'Contrato enviado normalmente, mas o banco estava ocupado e faltou: ' . implode('; ', $pendentesPos) . '. NÃO envie de novo.');
    }

    return [
        'ok' => true,
        'contrato_id' => $contratoId,
        'sign_url' => $docRes['sign_url'],
        'aviso' => $aviso,
    ];
}

/**
 * Monta os campos do merge do contrato de VENDA a partir da venda +
 * oportunidade (dados do veículo/financiamento — mesma fonte de verdade do
 * contrato de compra, nunca duplicados em `vendas`). Ver includes/vendas.php
 * pro resto da lógica de negócio do módulo de vendas.
 */
function montarCamposContratoVenda(int $vendaId): ?array {
    $db = getDB();
    $stmt = $db->prepare("
        SELECT v.*, o.id AS oportunidade_id, o.cliente_id, o.veiculo_marca, o.veiculo_modelo, o.veiculo_ano,
               o.veiculo_placa, o.veiculo_renavam, o.veiculo_chassi, o.banco_financiamento,
               o.contrato_financiamento_numero, o.saldo_financiamento_atual, o.valor_fipe_referencia,
               cl.nome AS vendedor_original_nome, cl.cpf AS cedente_cpf, cl.rg AS cedente_rg,
               cl.endereco AS cedente_endereco, cl.telefone AS cedente_telefone, cl.email AS cedente_email,
               cl.nacionalidade AS cedente_nacionalidade, cl.estado_civil AS cedente_estado_civil,
               cl.profissao AS cedente_profissao
        FROM vendas v JOIN oportunidades o ON o.id = v.oportunidade_id
        LEFT JOIN clientes cl ON cl.id = o.cliente_id
        WHERE v.id = ?
    ");
    $stmt->execute([$vendaId]);
    $v = $stmt->fetch();
    if (!$v) return null;

    return [
        'comprador_nome'                => $v['comprador_nome'] ?: '',
        'comprador_nacionalidade'       => $v['comprador_nacionalidade'] ?: 'brasileiro(a)',
        'comprador_estado_civil'        => $v['comprador_estado_civil'] ?: '',
        'comprador_profissao'           => $v['comprador_profissao'] ?: '',
        'comprador_rg'                  => $v['comprador_rg'] ?: '',
        'comprador_cpf'                 => $v['comprador_cpf'] ?: '',
        'comprador_cnh'                 => $v['comprador_cnh'] ?: '',
        'comprador_endereco'            => $v['comprador_endereco'] ?: '',
        'comprador_telefone'            => $v['comprador_telefone'] ?: '',
        'comprador_email'               => $v['comprador_email'] ?: '',
        'veiculo_marca'                 => $v['veiculo_marca'] ?: '',
        'veiculo_modelo'                => $v['veiculo_modelo'] ?: '',
        'veiculo_ano'                   => $v['veiculo_ano'] ?: '',
        'veiculo_placa'                 => $v['veiculo_placa'] ?: '',
        'veiculo_renavam'               => $v['veiculo_renavam'] ?: '',
        'veiculo_chassi'                => $v['veiculo_chassi'] ?: '',
        'km_entrega'                    => $v['km_entrega'] !== null ? (int)$v['km_entrega'] : null,
        'valor_fipe_referencia'         => $v['valor_fipe_referencia'] !== null ? (float)$v['valor_fipe_referencia'] : null,
        'preco_venda'                   => $v['preco_venda'] !== null ? (float)$v['preco_venda'] : null,
        'valor_pago_contratacao'        => $v['valor_pago_contratacao'] !== null ? (float)$v['valor_pago_contratacao'] : null,
        'forma_pagamento'               => $v['forma_pagamento'] ?: '',
        'saldo_preco_devido'            => $v['saldo_preco_devido'] !== null ? (float)$v['saldo_preco_devido'] : null,
        'banco_financiamento'           => $v['banco_financiamento'] ?: '',
        'contrato_financiamento_numero' => $v['contrato_financiamento_numero'] ?: '',
        'saldo_financiamento_atual'     => $v['saldo_financiamento_atual'] !== null ? (float)$v['saldo_financiamento_atual'] : null,
        'prazo_quitacao_meses'          => (int)($v['prazo_quitacao_meses'] ?: 24),
        'data_limite_quitacao'          => $v['data_limite_quitacao'] ? date('d/m/Y', strtotime($v['data_limite_quitacao'])) : '',
        'prestacao_contas_texto'        => $v['prestacao_contas_texto'] ?: '',
        'seguro_texto'                  => $v['seguro_texto'] ?: '',
        'ipva_responsavel_texto'        => $v['ipva_responsavel_texto'] ?: '',
        'multas_texto'                  => $v['multas_texto'] ?: '',
        'rastreador_texto'              => $v['rastreador_texto'] ?: '',
        'prazo_transferencia_dias'      => $v['prazo_transferencia_dias'] !== null ? (int)$v['prazo_transferencia_dias'] : null,
        // 06/10/2026 — substitui 'penalidade_atraso_texto' (penalidade
        // imputável à FASTCAR, nunca editado/exibido desde essa data —
        // ver admin/venda.php) pela multa do lado do COMPRADOR.
        'multa_atraso_parcelas_texto'   => $v['multa_atraso_parcelas_texto'] ?: '',
        // Entrada em partes via PIX + bem de troca + termos do
        // parcelamento persistidos (26/09/2026, réplica do sistema antigo
        // — ver includes/vendas.php). '_entrada_partes' nunca substitui
        // valor_pago_contratacao (que já é a soma), só permite o Quadro-
        // Resumo listar cada parte com sua própria data.
        '_entrada_partes'               => listarEntradaPartesVenda((int)$v['id']),
        'bem_troca_recebido'            => (bool)$v['bem_troca_recebido'],
        'bem_troca_tipo'                => $v['bem_troca_tipo'] ?: '',
        'bem_troca_nome'                => $v['bem_troca_nome'] ?: '',
        'bem_troca_valor'               => $v['bem_troca_valor'] !== null ? (float)$v['bem_troca_valor'] : null,
        'bem_troca_modelo_ano'          => $v['bem_troca_modelo_ano'] ?: '',
        'bem_troca_ano_fabricacao'      => $v['bem_troca_ano_fabricacao'] ?: '',
        'bem_troca_cor'                 => $v['bem_troca_cor'] ?: '',
        'bem_troca_placa'               => $v['bem_troca_placa'] ?: '',
        'bem_troca_chassi'              => $v['bem_troca_chassi'] ?: '',
        'bem_troca_renavam'             => $v['bem_troca_renavam'] ?: '',
        'parcelamento_valor_parcela'    => $v['parcelamento_valor_parcela'] !== null ? (float)$v['parcelamento_valor_parcela'] : null,
        'parcelamento_qtd_parcelas'     => $v['parcelamento_qtd_parcelas'] !== null ? (int)$v['parcelamento_qtd_parcelas'] : null,
        'parcelamento_primeira_parcela_data' => $v['parcelamento_primeira_parcela_data'] ? date('d/m/Y', strtotime($v['parcelamento_primeira_parcela_data'])) : '',
        'parcelamento_periodicidade'    => $v['parcelamento_periodicidade'] ?: 'mensal',
        // Testemunha 1 = responsável ATUAL da venda (vendedor), testemunha
        // 2 = quem ele escolheu — mesma mecânica dinâmica do lado de
        // compra, 02/10/2026, ver contratoCamposTestemunhas() acima.
        ...contratoCamposTestemunhas((int)($v['responsavel_id'] ?? 0) ?: null, (int)($v['testemunha2_usuario_id'] ?? 0) ?: null),
        // "Representante Legal" impresso no PDF — continua fixo em
        // Configurações, mesmo racional do lado de compra.
        'fastcar_signatario_nome'       => getConfig('fastcar_signatario_nome') ?: '',
        'fastcar_signatario_cpf'        => getConfig('fastcar_signatario_cpf') ?: '',
        'data_extenso'                  => formatarDataExtensoPtBr(date('Y-m-d')),
        '_venda_id'                     => (int)$v['id'],
        // 27/10/2026 — contrato de locação pura reaproveita a negociação de
        // venda (includes/locacao.php); '_loc' é o Quadro-Resumo da locação.
        '_tipo_contrato'                => $v['tipo_contrato'] ?? 'venda',
        '_loc'                          => lerDadosLocacao($v['locacao_dados_json'] ?? '{}'),
        // 27/10/2026 — Quadro-Resumo do contrato de promissória
        // (includes/promissoria.php); cálculos em promissoriaQuadro().
        '_prom'                         => lerDadosPromissoria($v['promissoria_dados_json'] ?? '{}'),
        // Proprietário registral padrão = vendedor original do veículo
        // (no modelo de negócio, o carro segue no nome dele até a baixa do gravame).
        'vendedor_original_nome'        => $v['vendedor_original_nome'] ?? '',
        // 09/11/2026 — contrato de TRANSFERÊNCIA DE POSSE (includes/posse.php):
        // mesmo tipo_contrato='venda', só o PDF muda. O VENDEDOR/CEDENTE é o
        // dono original (cliente da compra) e assina pela ZapSign.
        '_modelo_contrato'              => ($v['tipo_contrato'] ?? 'venda') === 'venda' ? ($v['modelo_contrato'] ?: 'promissoria') : '',
        'cedente_nome'                  => $v['vendedor_original_nome'] ?? '',
        'cedente_cpf'                   => $v['cedente_cpf'] ?? '',
        'cedente_rg'                    => $v['cedente_rg'] ?? '',
        'cedente_endereco'              => $v['cedente_endereco'] ?? '',
        'cedente_telefone'              => $v['cedente_telefone'] ?? '',
        'cedente_email'                 => $v['cedente_email'] ?? '',
        'cedente_nacionalidade'         => ($v['cedente_nacionalidade'] ?? '') ?: 'brasileiro(a)',
        'cedente_estado_civil'          => $v['cedente_estado_civil'] ?? '',
        'cedente_profissao'             => $v['cedente_profissao'] ?? '',
        '_oportunidade_id'              => (int)$v['oportunidade_id'],
        '_cliente_id'                   => (int)$v['cliente_id'],
        '_telefone'                     => $v['comprador_telefone'] ?: '',
        '_email'                        => $v['comprador_email'] ?: '',
    ];
}

/**
 * Campos sem os quais o contrato de venda não deveria ser gerado — mesmo
 * espírito de verificarCamposObrigatoriosContrato() (compra), adaptado pro
 * lado do COMPRADOR.
 */
function verificarCamposObrigatoriosContratoVenda(array $campos): array {
    if (($campos['_tipo_contrato'] ?? 'venda') === 'locacao') {
        $faltando = [];
        if (empty($campos['comprador_nome'])) $faltando[] = 'Nome do locatário';
        if (empty($campos['comprador_cpf'])) $faltando[] = 'CPF do locatário';
        return array_merge($faltando, locacaoCamposFaltando($campos['_loc'] ?? []));
    }
    $obrigatorios = [
        'comprador_nome' => 'Nome do comprador', 'comprador_cpf' => 'CPF do comprador',
        'comprador_rg' => 'RG do comprador', 'preco_venda' => 'Preço ajustado (bloco de negociação)',
        // 09/11/2026 — "Tabela Fipe tem ser campo obrigatório" (comissão de 15% da FIPE usa esse valor).
        'valor_fipe_referencia' => 'Valor da Tabela FIPE do veículo (card "📊 Valor FIPE do veículo", aba Contrato)',
    ];
    $faltando = [];
    foreach ($obrigatorios as $campo => $label) {
        if (empty($campos[$campo]) && $campos[$campo] !== 0.0) $faltando[] = $label;
    }
    // 08/12/2026 — nº da CNH obrigatório na venda (vendaExigeCnh()).
    if (strlen(preg_replace('/\D/', '', (string)($campos['comprador_cnh'] ?? ''))) < 9) $faltando[] = 'Nº da CNH do comprador (card "👤 Dados do comprador")';
    if (($campos['_modelo_contrato'] ?? '') === 'posse') {
        $faltando = array_merge($faltando, posseCamposFaltando($campos));
    }
    return $faltando;
}

/**
 * Gerador de PDF + rótulo do documento conforme o modelo da negociação
 * (promissória, transferência de posse ou locação).
 * @return array{0:string,1:string,2:string} [caminho do PDF, rótulo, prefixo do arquivo]
 */
function _contratoVendaGerarPdfPorModelo(array $campos): array {
    if (($campos['_tipo_contrato'] ?? 'venda') === 'locacao') return [gerarPdfContratoLocacao($campos), 'Contrato de Locação', 'contrato_locacao_'];
    if (($campos['_modelo_contrato'] ?? '') === 'posse') return [gerarPdfContratoPosse($campos), 'Contrato de Transferência de Posse', 'contrato_posse_'];
    return [gerarPdfContratoVenda($campos), 'Contrato de Venda', 'contrato_venda_'];
}

/**
 * Signatários extras do contrato de venda: FASTCAR + testemunhas (o comprador
 * é o signatário principal). Na transferência de posse o VENDEDOR/CEDENTE
 * (dono original) NÃO assina — a FASTCAR assina por ele com procuração
 * (09/11/2026, "dono original não assina só fastcar pois temos procuração").
 */
function _contratoVendaSignatariosExtras(array $campos): array {
    return signatariosExtrasContrato($campos['_testemunha1_usuario_id'], $campos['_testemunha2_usuario_id']);
}

/**
 * Gera o PDF do contrato de venda, manda pra assinatura eletrônica e
 * registra em `contratos` (tipo='venda', venda_id preenchido — desambigua
 * qual negociação de revenda gerou esse contrato específico). Mesmo padrão
 * de gerarEEnviarContratoCompra(): nunca decide sozinho se segue, só avisa.
 */
/**
 * Assinatura + rubrica dentro do PDF (09/11/2026) — pega o layout anotado na
 * geração (includes/contratos_pdf.php::pdfRubricasZapsign()) e manda pra
 * ZapSign com o token de cada signatário. Best-effort, nunca trava o envio.
 */
function _contratoPosicionarAssinaturas(string $pdfPath, array $docRes): void {
    try {
        $tokens = ['_principal' => (string)($docRes['signer_token'] ?? '')];
        foreach (($docRes['signers_extra'] ?? []) as $chave => $x) $tokens[$chave] = (string)($x['token'] ?? '');
        $rubricas = pdfRubricasZapsign($pdfPath, $tokens);
        if ($rubricas) zapsignPosicionarAssinaturas((string)$docRes['doc_token'], $rubricas);
    } catch (Throwable $e) {
        error_log('posicionar assinaturas: ' . $e->getMessage());
    }
}

function gerarEEnviarContratoVenda(int $vendaId, ?int $usuarioId): array {
    $campos = montarCamposContratoVenda($vendaId);
    if (!$campos) return ['ok' => false, 'erro' => 'Venda não encontrada.'];

    $faltando = verificarCamposObrigatoriosContratoVenda($campos);
    if ($faltando) {
        return ['ok' => false, 'erro' => 'Faltam dados obrigatórios pra gerar o contrato: ' . implode(', ', $faltando) . '.'];
    }

    $aviso = !$campos['_email']
        ? 'Comprador sem e-mail cadastrado — o contrato vai só pelo WhatsApp/telefone pra assinatura.'
        : null;

    $ehLocacao = ($campos['_tipo_contrato'] ?? 'venda') === 'locacao';
    [$pdfPath, $rotuloDoc, $prefixoArquivo] = _contratoVendaGerarPdfPorModelo($campos);
    $nomeDoc = $rotuloDoc . ' - ' . ($campos['comprador_nome'] ?: "Venda #{$vendaId}");

    // Mesmo padrão do contrato de compra: cópia própria salva ANTES de
    // mandar pra assinatura, pra dar pra visualizar no sistema mesmo
    // enquanto espera assinatura (admin/ver_contrato.php, já genérico —
    // funciona pra compra e venda sem mudar nada). Âncora do Drive segue
    // sendo o cliente original (VENDEDOR que trouxe o veículo pra Fastcar)
    // — não existe cadastro em `clientes` pro COMPRADOR da revenda (ver
    // includes/vendas.php), então a pasta do veículo/processo continua
    // sendo a mesma dos documentos de compra desse mesmo carro.
    $nomeArquivoCopia = $prefixoArquivo . $vendaId . '_' . time() . '.pdf';
    $copia = salvarArquivoGeradoComoDocumento(
        $campos['_cliente_id'], $campos['comprador_nome'], $pdfPath, $nomeArquivoCopia,
        'application/pdf', 'contratos/' . $campos['_oportunidade_id']
    );

    $docRes = zapsignCriarDocumentoEAssinatura($pdfPath, $nomeDoc, $campos['comprador_nome'], $campos['_telefone'], $campos['_email'], _contratoVendaSignatariosExtras($campos));
    @unlink($pdfPath);
    if (isset($docRes['error'])) {
        return ['ok' => false, 'erro' => 'Falha ao enviar pra assinatura: ' . $docRes['error']];
    }
    _contratoPosicionarAssinaturas($pdfPath, $docRes);

    $contratoId = _contratoGravarEnviado("
        INSERT INTO contratos
            (oportunidade_id, venda_id, tipo, nome, campos_json, zapsign_doc_token, zapsign_signer_token, sign_url, zapsign_signers_extra_json, status, drive_file_id, arquivo_url, created_by)
        VALUES (?, ?, 'venda', ?, ?, ?, ?, ?, ?, 'enviado', ?, ?, ?)
    ", [
        $campos['_oportunidade_id'], $vendaId, $nomeDoc, json_encode($campos), $docRes['doc_token'], $docRes['signer_token'],
        $docRes['sign_url'], json_encode($docRes['signers_extra'] ?? []), $copia['drive_file_id'], $copia['arquivo_url'], $usuarioId,
    ], $docRes['doc_token']);
    if ($contratoId === 0) {
        return ['ok' => false, 'erro' => 'O contrato FOI enviado pra assinatura na ZapSign, mas o sistema não conseguiu registrar agora (banco ocupado). NÃO envie de novo — o cliente já recebeu o link. Ele vai aparecer aqui sozinho em até 5 minutos (token ' . $docRes['doc_token'] . ').'];
    }
    $db = getDB();
    $pendentesPos = [];
    if (!_contratoPassoPosEnvio(fn() => cancelarContratosAnterioresDaNegociacao('venda', $contratoId, $campos['_oportunidade_id'], $vendaId), "cancelar anteriores (venda #{$contratoId})")) {
        $pendentesPos[] = 'cancelar o contrato anterior desta negociação (faça pelo botão de cancelar, se houver um antigo pendente)';
    }

    // Aviso complementar por e-mail pro COMPRADOR, mesmo padrão do lado de
    // compra (acima) — 30/09/2026, "status contrato entregue no email":
    // venda nunca tinha esse e-mail complementar (só compra), extendido
    // aqui pra ter a mesma paridade e a mesma checagem de status.
    if ($campos['_email']) {
        $corpoEmail = "<p>Olá, " . htmlspecialchars($campos['comprador_nome'] ?: '', ENT_QUOTES) . "!</p>"
            . "<p>O contrato de " . ($ehLocacao ? 'locação do veículo' : 'venda do seu veículo') . " (<strong>" . htmlspecialchars(trim($campos['veiculo_marca'] . ' ' . $campos['veiculo_modelo']), ENT_QUOTES) . "</strong>) "
            . "acaba de ser enviado pra assinatura eletrônica.</p>"
            . "<p>Você vai receber um link de assinatura da ZapSign, nossa plataforma parceira, por WhatsApp e/ou e-mail. "
            . "Basta seguir as instruções por lá pra assinar.</p>"
            . "<p>Qualquer dúvida, é só chamar a gente.</p>";
        $emailOk = enviarEmail($campos['_email'], 'Contrato enviado pra assinatura — Fastcar', emailLayout($corpoEmail), $campos['comprador_nome'] ?: '') === true;
        $envioEmailStatus = $emailOk ? 'entregue' : 'falhou';
    } else {
        $envioEmailStatus = 'sem_email';
    }
    _contratoPassoPosEnvio(fn() => $db->prepare("
        UPDATE contratos SET envio_email_status = ?, envio_email_em = CASE WHEN ? = 'entregue' THEN datetime('now','localtime') ELSE NULL END WHERE id = ?
    ")->execute([$envioEmailStatus, $envioEmailStatus, $contratoId]), "status do e-mail (contrato #{$contratoId})");

    // Diferente da compra, enviar o contrato pra assinatura já move a
    // negociação pra 'contrato_enviado' (só na 1ª vez — reenvio/correção
    // gerando o contrato de novo não regride nem duplica a transição) —
    // não existe um checklist de documentos bloqueando isso (regra #7 é
    // só do funil de compra); fica tudo registrado no histórico de
    // `contratos` de qualquer forma, igual compra.
    $etapaOk = _contratoPassoPosEnvio(function () use ($db, $vendaId, $usuarioId) {
        $etapaAtualVenda = $db->prepare("SELECT etapa FROM vendas WHERE id = ?");
        $etapaAtualVenda->execute([$vendaId]);
        if (in_array($etapaAtualVenda->fetchColumn(), ['crm_preenchido', 'negociacao'], true)) {
            mudarEtapaVenda($vendaId, 'contrato_enviado', $usuarioId, 'Contrato gerado e enviado pra assinatura');
        }
    }, "etapa contrato_enviado (venda #{$vendaId})");
    if (!$etapaOk) {
        $pendentesPos[] = 'mudar a etapa pra "Contrato enviado" (mude na tela)';
    }
    if ($pendentesPos) {
        $aviso = trim(($aviso ? $aviso . ' ' : '') . 'Contrato enviado normalmente, mas o banco estava ocupado e faltou: ' . implode('; ', $pendentesPos) . '. NÃO envie de novo.');
    }

    return [
        'ok' => true,
        'contrato_id' => $contratoId,
        'sign_url' => $docRes['sign_url'],
        'aviso' => $aviso,
    ];
}

/**
 * Gera o PDF do contrato de venda SÓ PRA VISUALIZAR — 19/09/2026,
 * "espelhar compra... analisar contrato antes enviar". Mesmo espírito de
 * gerarContratoCompraPreview(): nunca chama a ZapSign nem manda e-mail, só
 * gera o PDF, salva uma cópia (mesmo destino Drive/local de
 * gerarEEnviarContratoVenda(), o cliente ORIGINAL — vendedor que trouxe o
 * veículo, não existe `clientes` pro comprador de revenda) e registra em
 * `contratos` com `status='gerado'` (mesmo status/badge que o preview de
 * compra já usa, `admin/ver_contrato.php` já é genérico o bastante pros
 * dois tipos). Gerar de novo cria uma NOVA linha, nunca sobrescreve —
 * mesmo espírito de nunca perder histórico do resto do projeto. Nunca
 * move a etapa da negociação (diferente do envio de verdade, que move
 * pra 'contrato_enviado') — é só um rascunho pra conferir antes.
 */
function gerarContratoVendaPreview(int $vendaId, ?int $usuarioId): array {
    $campos = montarCamposContratoVenda($vendaId);
    if (!$campos) return ['ok' => false, 'erro' => 'Venda não encontrada.'];

    $faltando = verificarCamposObrigatoriosContratoVenda($campos);
    if ($faltando) {
        return ['ok' => false, 'erro' => 'Faltam dados obrigatórios pra gerar o contrato: ' . implode(', ', $faltando) . '.'];
    }

    [$pdfPath, $rotuloDoc, $prefixoArquivo] = _contratoVendaGerarPdfPorModelo($campos);
    $nomeDoc = $rotuloDoc . ' (rascunho) - ' . ($campos['comprador_nome'] ?: "Venda #{$vendaId}");

    $nomeArquivoCopia = $prefixoArquivo . 'preview_' . $vendaId . '_' . time() . '.pdf';
    $copia = salvarArquivoGeradoComoDocumento(
        $campos['_cliente_id'], $campos['comprador_nome'], $pdfPath, $nomeArquivoCopia,
        'application/pdf', 'contratos/' . $campos['_oportunidade_id']
    );
    @unlink($pdfPath);

    $db = getDB();
    // 30/09/2026, mesmo fix do lado de compra — nunca acumula mais de 1
    // rascunho vivo por negociação de venda, regenerar sempre substitui.
    $db->prepare("DELETE FROM contratos WHERE venda_id = ? AND tipo = 'venda' AND status = 'gerado'")
        ->execute([$vendaId]);
    $db->prepare("
        INSERT INTO contratos
            (oportunidade_id, venda_id, tipo, nome, campos_json, status, drive_file_id, arquivo_url, created_by)
        VALUES (?, ?, 'venda', ?, ?, 'gerado', ?, ?, ?)
    ")->execute([
        $campos['_oportunidade_id'], $vendaId, $nomeDoc, json_encode($campos), $copia['drive_file_id'], $copia['arquivo_url'], $usuarioId,
    ]);

    return ['ok' => true, 'contrato_id' => (int)$db->lastInsertId(), 'aviso' => null];
}

/**
 * Marca como 'cancelado' qualquer contrato ANTERIOR (ainda
 * 'enviado'/'visualizado') da MESMA negociação — compra: mesma
 * `oportunidade_id`; venda: mesma `venda_id` (nunca `oportunidade_id` sozinho
 * — um mesmo veículo pode ter várias `vendas` ao longo do tempo, numa
 * devolução/revenda, e o contrato antigo de uma venda CANCELADA nunca
 * deveria influenciar a venda nova). Chamada logo depois de criar o
 * contrato NOVO em gerarEEnviarContratoCompra()/gerarEEnviarContratoVenda()
 * — 02/10/2026, achado real: "contrato foi gerado mas não assinado,
 * precisa alterar o parcelamento" — gerar outro contrato corrigido nunca
 * invalidava o antigo, que ficava com dado errado e um link de assinatura
 * ainda vivo/assinável de verdade na ZapSign. Nunca toca em
 * `status='assinado'` (documento legal já fechado, nem faria sentido
 * cancelar) nem em `'gerado'` (rascunho — já tem exclusão própria, ver
 * excluirContratoPreview()). Best-effort (try/catch) — nunca pode travar a
 * geração do contrato novo por causa disso.
 */
function cancelarContratosAnterioresDaNegociacao(string $tipo, int $contratoIdNovo, int $oportunidadeId, ?int $vendaId): void {
    try {
        $db = getDB();
        if ($tipo === 'venda') {
            $db->prepare("
                UPDATE contratos SET status = 'cancelado', updated_at = datetime('now','localtime')
                WHERE tipo = 'venda' AND venda_id = ? AND id != ? AND status IN ('enviado', 'visualizado')
            ")->execute([$vendaId, $contratoIdNovo]);
        } else {
            $db->prepare("
                UPDATE contratos SET status = 'cancelado', updated_at = datetime('now','localtime')
                WHERE tipo = 'compra' AND oportunidade_id = ? AND id != ? AND status IN ('enviado', 'visualizado')
            ")->execute([$oportunidadeId, $contratoIdNovo]);
        }
    } catch (Throwable $e) {
        // best-effort — nunca pode travar a geração do contrato novo
    }
}

/**
 * 16/10/2026, "em vendas permita alterar veículo para gerar novo
 * contrato" — chamada de dentro de vincularVeiculoVenda()
 * (includes/vendas.php) quando o veículo vinculado à negociação MUDA
 * (nunca quando é a 1ª vinculação, ou re-selecionar o mesmo veículo):
 * qualquer contrato já gerado/enviado pra essa venda foi feito pro
 * veículo ANTERIOR (ou errado), nunca pode continuar vivo/assinável
 * depois da troca — mesmo risco já corrigido 1x em
 * cancelarContratosAnterioresDaNegociacao() (02/10/2026, link de
 * assinatura com dado errado continuando vivo). Diferente daquela
 * função (que exclui só o contrato novo recém-criado da marcação),
 * esta roda ANTES de qualquer contrato novo existir — cancela TODOS os
 * ativos da venda. Rascunho ('gerado', nunca foi enviado pra ninguém)
 * é excluído de vez, igual excluirContratoPreview(); 'enviado'/
 * 'visualizado' (já tem link de assinatura circulando) vira
 * 'cancelado', nunca apagado — mantém o rastro. Nunca toca
 * 'assinado' (documento legal já fechado) nem um já 'cancelado'.
 * Best-effort — nunca pode travar a troca de veículo por causa disso.
 */
function cancelarContratosAtivosVenda(int $vendaId): void {
    try {
        $db = getDB();
        $db->prepare("DELETE FROM contratos WHERE tipo = 'venda' AND venda_id = ? AND status = 'gerado'")
           ->execute([$vendaId]);
        $db->prepare("
            UPDATE contratos SET status = 'cancelado', updated_at = datetime('now','localtime')
            WHERE tipo = 'venda' AND venda_id = ? AND status IN ('enviado', 'visualizado')
        ")->execute([$vendaId]);
    } catch (Throwable $e) {
        // best-effort — nunca pode travar a troca de veículo
    }
}

/**
 * Consulta o status do contrato na ZapSign e sincroniza — usado pelo
 * webhook (api/zapsign_webhook.php) e pelo polling de fallback
 * (cron/zapsign_sync.php). Quando assinado, baixa o PDF final e sobe pra
 * pasta do cliente no Drive, marcando como documento da pasta fechada
 * (bloco 8) — o checklist de fechamento (regra #7) passa a contar com ele.
 */
function zapsignSincronizarContrato(int $contratoId): void {
    $db = getDB();
    $stmt = $db->prepare("SELECT * FROM contratos WHERE id = ?");
    $stmt->execute([$contratoId]);
    $c = $stmt->fetch();
    if (!$c || !$c['zapsign_doc_token']) return;
    // 02/10/2026 — contrato CANCELADO (gerou outro corrigido pra mesma
    // negociação) nunca mais processa sincronização, mesmo que a ZapSign
    // reporte ele como assinado (cliente usou o link antigo por engano) —
    // rede de segurança final contra fechar negociação/gerar lançamento
    // financeiro em cima de dado que já foi corrigido. Ver
    // cancelarContratosAnterioresDaNegociacao().
    if ($c['status'] === 'cancelado') return;

    $statusRes = zapsignStatusDocumento($c['zapsign_doc_token']);
    if (isset($statusRes['error'])) return;

    // 06/10/2026 — sempre atualiza o detalhe POR SIGNATÁRIO, mesmo quando
    // o status agregado abaixo não muda (ex: cliente e testemunhas já
    // assinaram, só falta o representante da FASTCAR — o agregado segue
    // 'pending' até ele terminar, mas a tela precisa mostrar o progresso
    // parcial sem esperar o early-return abaixo liberar). Ver bullet
    // completo em zapsignAtualizarDetalhePorSignatario()/
    // contratoSignatariosComStatus().
    zapsignAtualizarDetalhePorSignatario($contratoId, $c, $statusRes['signers'] ?? []);

    $novoStatus = CONTRATOS_STATUS_ZAPSIGN[$statusRes['status']] ?? $c['status'];

    // Só sai cedo se REALMENTE não tem nada pra fazer: status igual E (se já
    // assinado) já garantiu uma cópia de verdade. Sem o segundo checar, um
    // download que falhasse uma vez (link temporário expirado, rede) nunca
    // mais tentaria de novo — status já teria virado 'assinado' e o
    // early-return bloquearia toda tentativa futura, ficando pra sempre sem
    // cópia nenhuma do contrato assinado (bug real, achado testando).
    $jaTemCopiaAssinada = $c['status'] === 'assinado' && ($c['drive_file_id'] || $c['arquivo_url']);
    if ($novoStatus === $c['status'] && $jaTemCopiaAssinada) return;

    $driveFileId = $c['drive_file_id'];
    $arquivoUrl = $c['arquivo_url'];

    // Tenta baixar/guardar a cópia assinada sempre que o status for
    // 'assinado' e ainda não tiver copia — cobre tanto a transição normal
    // quanto o retry de uma tentativa anterior que falhou.
    if ($novoStatus === 'assinado' && !$jaTemCopiaAssinada) {
        $conteudo = zapsignBaixarAssinado($c['zapsign_doc_token']);
        if ($conteudo) {
            $tmp = tempnam(sys_get_temp_dir(), 'contrato_assinado_') . '.pdf';
            file_put_contents($tmp, $conteudo);

            // Âncora do Drive é sempre o cliente original (VENDEDOR que
            // trouxe o veículo) — compra E venda, mesmo veículo/processo,
            // mesma pasta (ver gerarEEnviarContratoVenda() pro motivo: não
            // existe cadastro em `clientes` pro COMPRADOR da revenda).
            $stmtCli = $db->prepare("
                SELECT cl.id, cl.nome FROM oportunidades o JOIN clientes cl ON cl.id = o.cliente_id WHERE o.id = ?
            ");
            $stmtCli->execute([$c['oportunidade_id']]);
            $cli = $stmtCli->fetch();

            $ehVenda = $c['tipo'] === 'venda';
            $nomeArquivo = ($ehVenda ? 'contrato_venda_assinado_' . $c['venda_id'] : 'contrato_compra_assinado_' . $c['oportunidade_id']) . '.pdf';

            if ($cli) {
                $copia = salvarArquivoGeradoComoDocumento(
                    (int)$cli['id'], $cli['nome'] ?: "Cliente #{$cli['id']}", $tmp, $nomeArquivo,
                    'application/pdf', 'contratos/' . $c['oportunidade_id']
                );
                if ($copia['drive_file_id'] || $copia['arquivo_url']) {
                    $driveFileId = $copia['drive_file_id'];
                    $arquivoUrl  = $copia['arquivo_url'];
                }
            }
            @unlink($tmp);

            if ($ehVenda) {
                // Módulo de venda não tem checklist de fechamento (regra #7
                // é só do funil de compra) — assinatura do comprador marca
                // a negociação como concluída direto, só se ainda estava
                // 'contrato_enviado' (nunca força de volta se alguém já
                // cancelou a negociação manualmente nesse meio-tempo).
                if ($driveFileId || $arquivoUrl) {
                    // 21/09/2026, "na lista de documento deveria mostrar
                    // contrato de vendas igual do compras" — mesmo padrão do
                    // INSERT de contrato_compra logo abaixo, só que em
                    // venda_documentos (nunca bloqueia nada, venda não tem
                    // checklist de fechamento — regra #7 é só compra).
                    $db->prepare("
                        INSERT INTO venda_documentos (venda_id, tipo, drive_file_id, arquivo_url, obrigatorio, enviado_pelo_cliente, updated_at)
                        VALUES (?, 'contrato_venda', ?, ?, 0, 0, datetime('now','localtime'))
                        ON CONFLICT(venda_id, tipo) DO UPDATE SET
                            drive_file_id = excluded.drive_file_id, arquivo_url = excluded.arquivo_url,
                            updated_at = datetime('now','localtime')
                    ")->execute([$c['venda_id'], $driveFileId, $arquivoUrl]);

                    // 30/10/2026 (#127): antes só fechava se estivesse em
                    // 'contrato_enviado' — negociação marcada "sem perfil"
                    // depois de mandar o contrato ficava presa e o carro
                    // continuava no estoque. Ver vendaConcluirPorContratoAssinado().
                    vendaConcluirPorContratoAssinado((int)$c['venda_id']);
                    notificarAssinaturaContrato($contratoId, true);
                }
            } elseif ($driveFileId || $arquivoUrl) {
                // A pasta fechada (bloco 8, regra #7) só conta esse
                // documento como presente aqui — na geração (ainda sem
                // assinar) de propósito NÃO grava em oportunidade_documentos,
                // senão o checklist de fechamento passaria mesmo sem
                // assinatura.
                $db->prepare("
                    INSERT INTO oportunidade_documentos (oportunidade_id, tipo, drive_file_id, arquivo_url, obrigatorio, enviado_pelo_cliente, updated_at)
                    VALUES (?, 'contrato_compra', ?, ?, 1, 0, datetime('now','localtime'))
                    ON CONFLICT(oportunidade_id, tipo) DO UPDATE SET
                        drive_file_id = excluded.drive_file_id, arquivo_url = excluded.arquivo_url,
                        updated_at = datetime('now','localtime')
                ")->execute([$c['oportunidade_id'], $driveFileId, $arquivoUrl]);

                $db->prepare("UPDATE oportunidades SET contrato_assinado = 1 WHERE id = ?")->execute([$c['oportunidade_id']]);
                notificarAssinaturaContrato($contratoId, false);

                // 19/09/2026, pedido direto: "recebeu a resposta muda etapa
                // automatico negociação concluida" — fecha a oportunidade
                // sozinha assim que a assinatura chega, SE o checklist de
                // fechamento (regra #7) já estiver completo (os outros
                // documentos obrigatórios já enviados antes da assinatura
                // chegar) — nunca força quando falta algo, o consultor
                // fecha manualmente como sempre nesse caso. Nunca refecha
                // uma oportunidade que já estava 'fechado' (ex: consultor
                // já fechou na mão antes desta sincronização rodar) — evita
                // duplicar entrada em oportunidade_historico com
                // etapa_anterior=etapa_nova='fechado'. Best-effort: nunca
                // pode travar a sincronização do contrato por causa disso
                // (mesmo espírito de notificarAssinaturaContrato() acima).
                try {
                    $etapaAtualStmt = $db->prepare("SELECT etapa FROM oportunidades WHERE id = ?");
                    $etapaAtualStmt->execute([$c['oportunidade_id']]);
                    $etapaAtual = $etapaAtualStmt->fetchColumn();
                    if ($etapaAtual !== 'fechado' && checklistFechamentoCompleto((int)$c['oportunidade_id'])) {
                        mudarEtapa(
                            (int)$c['oportunidade_id'],
                            'fechado',
                            null,
                            'Fechado automaticamente — contrato assinado via ZapSign e checklist já estava completo'
                        );
                    }
                } catch (Throwable $e) {
                    // best-effort — nunca pode travar a sincronização do contrato
                }
            }
        }
    }

    // assinado_em só grava na PRIMEIRA vez que o status vira 'assinado' de
    // verdade (nunca sobrescreve numa sincronização seguinte, ex: retry
    // baixando a cópia) — é "quando o cliente assinou", não "última vez
    // que sincronizamos". Pedido: mostrar "que dia ele assina contrato"
    // no detalhe do cliente (admin/cliente_detalhe.php).
    $assinadoEm = ($novoStatus === 'assinado' && !$c['assinado_em']) ? date('Y-m-d H:i:s') : $c['assinado_em'];

    $db->prepare("
        UPDATE contratos SET status = ?, drive_file_id = ?, arquivo_url = ?, assinado_em = ?, updated_at = datetime('now','localtime') WHERE id = ?
    ")->execute([$novoStatus, $driveFileId, $arquivoUrl, $assinadoEm, $contratoId]);
}

/**
 * Monta contato/mensagem do aviso de assinatura pra um contrato — extraído
 * de notificarAssinaturaContrato() em 30/09/2026 pra ser reaproveitado
 * também por reenviarAvisoAssinaturaContratoMeta() (botão manual de
 * reenvio, "jean não recebeu caso isso aconteça") sem duplicar as 2
 * ramificações compra/venda. `$ehVenda` é sempre derivado de
 * contratos.tipo, nunca precisa ser passado por quem chama.
 */
function _dadosAvisoAssinaturaContrato(int $contratoId): ?array {
    $db = getDB();
    $stmtTipo = $db->prepare("SELECT tipo FROM contratos WHERE id = ?");
    $stmtTipo->execute([$contratoId]);
    $tipo = $stmtTipo->fetchColumn();
    if ($tipo === false) return null;
    $ehVenda = $tipo === 'venda';
    $baseUrl = getConfig('app_base_url') ?: '';

    if ($ehVenda) {
        $stmt = $db->prepare("
            SELECT v.id AS ref_id, v.comprador_nome, o.veiculo_marca, o.veiculo_modelo, v.responsavel_id, v.tipo_contrato,
                   u.whatsapp AS responsavel_whatsapp, u.email AS responsavel_email
            FROM contratos c
            JOIN vendas v ON v.id = c.venda_id
            LEFT JOIN oportunidades o ON o.id = v.oportunidade_id
            LEFT JOIN usuarios u ON u.id = v.responsavel_id
            WHERE c.id = ?
        ");
        $stmt->execute([$contratoId]);
        $d = $stmt->fetch();
        if (!$d) return null;

        $nomeContato = $d['comprador_nome'] ?: '(sem nome)';
        $link = $baseUrl ? rtrim($baseUrl, '/') . "/admin/venda.php?id={$d['ref_id']}" : '';
        $rotuloContato = 'Comprador';
    } else {
        $stmt = $db->prepare("
            SELECT o.id AS ref_id, cl.nome AS cliente_nome, o.veiculo_marca, o.veiculo_modelo, o.responsavel_id,
                   u.whatsapp AS responsavel_whatsapp, u.email AS responsavel_email
            FROM contratos c
            JOIN oportunidades o ON o.id = c.oportunidade_id
            JOIN clientes cl ON cl.id = o.cliente_id
            LEFT JOIN usuarios u ON u.id = o.responsavel_id
            WHERE c.id = ?
        ");
        $stmt->execute([$contratoId]);
        $d = $stmt->fetch();
        if (!$d) return null;

        $nomeContato = $d['cliente_nome'] ?: '(sem nome)';
        $link = $baseUrl ? rtrim($baseUrl, '/') . "/admin/oportunidade.php?id={$d['ref_id']}" : '';
        $rotuloContato = 'Cliente';
    }

    $veiculo = trim(($d['veiculo_marca'] ?? '') . ' ' . ($d['veiculo_modelo'] ?? '')) ?: 'veículo';
    $msg = "✅ Contrato assinado!\n{$rotuloContato}: {$nomeContato}\nVeículo: {$veiculo}"
         . ($link ? "\n{$link}" : '');

    return [
        'msg' => $msg,
        'rotuloContato' => $rotuloContato,
        'nomeContato' => $nomeContato,
        'veiculo' => $veiculo,
        'link' => $link,
        'responsavelWhatsapp' => $d['responsavel_whatsapp'] ?: null,
        'responsavelId' => $d['responsavel_id'] ? (int)$d['responsavel_id'] : null,
        'ehVenda' => $ehVenda,
        'ehLocacao' => ($d['tipo_contrato'] ?? '') === 'locacao',
        'urlRelativa' => $ehVenda ? '/admin/venda.php?id=' . (int)$d['ref_id'] : '/admin/oportunidade.php?id=' . (int)$d['ref_id'],
        'responsavelEmail' => $d['responsavel_email'] ?: null,
    ];
}

/** E-mails de fallback pro aviso interno quando não há responsável cadastrado (ou ele não tem e-mail) — todo super_admin/supervisor, mesmo raciocínio de "acompanha tudo" já usado em includes/notificacoes.php::destinatariosNotificacao(). */
function _emailsFallbackAvisoInterno(): array {
    $db = getDB();
    $emails = [];
    foreach ($db->query("SELECT email FROM usuarios WHERE bloqueado = 0 AND perfil IN ('super_admin','supervisor') AND email != ''")->fetchAll() as $row) {
        $emails[] = $row['email'];
    }
    return array_values(array_unique($emails));
}

/** Grava aviso_whatsapp_enviado_em/aviso_email_enviado_em só quando o canal correspondente confirmou sucesso — nunca sobrescreve com NULL de volta (SET condicional por canal). */
function _marcarAvisoAssinaturaEnviado(int $contratoId, bool $whatsappOk, bool $emailOk): void {
    $sets = [];
    if ($whatsappOk) $sets[] = "aviso_whatsapp_enviado_em = datetime('now','localtime')";
    if ($emailOk) $sets[] = "aviso_email_enviado_em = datetime('now','localtime')";
    if (!$sets) return;
    getDB()->prepare("UPDATE contratos SET " . implode(', ', $sets) . " WHERE id = ?")->execute([$contratoId]);
}

/**
 * Avisa o RESPONSÁVEL (consultor de compra, ou vendedor de venda), por
 * WhatsApp E E-MAIL, assim que a assinatura eletrônica é confirmada de
 * verdade — 18/09/2026, respondendo a "quando cliente assina o contrato
 * tem como saber assinatura ok?": até então era 100% "puxar" (só
 * descobria abrindo a oportunidade/venda na tela), nenhum aviso automático
 * saía. Mesmo padrão de notificarConsultorLeadQualificado()/
 * notificarVendedorLeadQualificado() — sem responsável definido (ou sem
 * WhatsApp/e-mail cadastrado pra ele), cai no fallback genérico em cada
 * canal (WhatsApp: `notificacao_leads_whatsapp`; e-mail: todo super_admin/
 * supervisor), nunca deixa passar batido. Chamada só de dentro de
 * zapsignSincronizarContrato(), e só quando a cópia assinada foi salva de
 * verdade (mesma condição que já grava assinado_em pela 1ª vez) — nunca
 * dispara de novo numa resincronização seguinte. Best-effort, nunca lança,
 * nunca trava a sincronização do contrato por causa disso.
 *
 * 30/09/2026, "coloca status entregue no email, entregue no whatsapp" —
 * grava aviso_whatsapp_enviado_em/aviso_email_enviado_em SÓ quando o envio
 * daquele canal específico confirma sucesso (nunca "tentei", sempre
 * "confirmei") — admin/oportunidade.php e admin/venda.php mostram esse
 * status junto do contrato, e é o mesmo dado que decide se o botão manual
 * "Reenviar por WhatsApp (Meta oficial)" precisa aparecer.
 *
 * 30/09/2026, achado real ("contrato assinado, mas sem notificação, e-mail
 * chegou certinho") — o canal WhatsApp usa `zapiEnviarTextoInterno()`
 * (sempre Z-API principal primeiro, nunca o toggle/Meta oficial), não
 * `zapiEnviarTexto()`: o número PESSOAL do responsável nunca escreveu pro
 * WhatsApp oficial da empresa como cliente escreveria, então cair no
 * toggle global (que migrou pra Meta em 29/09/2026) fazia a Meta rejeitar
 * como mensagem proativa fora da janela de 24h (código 131047),
 * silenciosamente — só o e-mail (canal independente) chegava.
 */
function notificarAssinaturaContrato(int $contratoId, bool $ehVenda): void {
    // 12/11/2026 — aviso de assinatura saía 2x pro mesmo contrato (webhook e
    // cron processando juntos, ou nova sincronização antes do status gravar).
    // Trava atômica: só a 1ª chamada por contrato avisa, pra sempre.
    try {
        $claim = getDB()->prepare("INSERT OR IGNORE INTO config (chave, valor) VALUES (?, ?)");
        $claim->execute(['aviso_assinatura_contrato_' . $contratoId, date('Y-m-d H:i:s')]);
        if ($claim->rowCount() === 0) return;
    } catch (Throwable $e) {
    }
    try {
        $d = _dadosAvisoAssinaturaContrato($contratoId);
        if (!$d) return;

        // 30/10/2026, "notificação de contrato assinado — esse importante":
        // além de WhatsApp/e-mail, entra no SINO (popup clicável + histórico)
        // pro responsável e pra todo super_admin/supervisor.
        try {
            $tituloSino = $d['ehLocacao'] ? '✅ Contrato de LOCAÇÃO assinado' : ($d['ehVenda'] ? '✅ Contrato de VENDA assinado' : '✅ Contrato de COMPRA assinado');
            foreach (destinatariosNotificacao($d['responsavelId']) as $uid) {
                criarNotificacao($uid, $d['ehVenda'] ? 'contrato_assinado_venda' : 'contrato_assinado', $tituloSino,
                    ($d['ehLocacao'] ? 'Locatário' : $d['rotuloContato']) . ': ' . $d['nomeContato'] . ' — ' . $d['veiculo'], $d['urlRelativa']);
            }
        } catch (Throwable $e) {
        }

        $whatsappOk = false;
        if (!empty($d['responsavelWhatsapp'])) {
            $whatsappOk = zapiEnviarTextoInterno($d['responsavelWhatsapp'], $d['msg']);
        } else {
            $lista = getConfig('notificacao_leads_whatsapp') ?: '';
            foreach (array_filter(array_map('trim', explode(',', $lista))) as $numero) {
                if (zapiEnviarTextoInterno($numero, $d['msg'])) $whatsappOk = true;
            }
        }

        $corpoEmail = "<p>✅ <strong>Contrato assinado!</strong></p>"
            . "<p>{$d['rotuloContato']}: " . htmlspecialchars($d['nomeContato'], ENT_QUOTES) . "<br>"
            . "Veículo: " . htmlspecialchars($d['veiculo'], ENT_QUOTES) . "</p>"
            . ($d['link'] ? emailBotao('Abrir no sistema', $d['link']) : '');

        $emailOk = false;
        if (!empty($d['responsavelEmail'])) {
            $emailOk = enviarEmail($d['responsavelEmail'], 'Contrato assinado — Fastcar', emailLayout($corpoEmail)) === true;
        } else {
            foreach (_emailsFallbackAvisoInterno() as $email) {
                if (enviarEmail($email, 'Contrato assinado — Fastcar', emailLayout($corpoEmail)) === true) $emailOk = true;
            }
        }

        _marcarAvisoAssinaturaEnviado($contratoId, $whatsappOk, $emailOk);
    } catch (Throwable $e) {
        // best-effort — nunca pode travar a sincronização do contrato.
    }
}

/**
 * Reenvio MANUAL do aviso de assinatura — 30/09/2026, "coloca botão para
 * reenviar contrato pelo zap usando instancia meta pois jean não recebeu
 * caso isso aconteça": 1ª versão forçava sempre o WhatsApp Cloud API
 * OFICIAL da Meta, direto via oficialEnviarTexto(), nunca passando pelo
 * zapiEnviarTextoInterno()/toggle de sempre.
 *
 * 01/10/2026, achado real ("e enviar contrato ele tá chamando api do
 * meta não zpi") — a conta WhatsApp Business da Meta foi desabilitada
 * PERMANENTEMENTE no mesmo dia 30/09/2026 (ver CLAUDE.md), e
 * `whatsapp_provider_principal` já tinha sido revertido pra 'zapi' em
 * Configurações — mas essa função continuava hardcoded em Meta, que
 * nunca mais vai responder, então o botão "Reenviar" ficou
 * estruturalmente quebrado pra sempre (sempre falha com "WhatsApp Cloud
 * API não está configurado"/erro de janela de 24h, mesmo com a Z-API
 * funcionando normal). Isso é AVISO INTERNO (vai pro WhatsApp pessoal do
 * responsável/lista de fallback, nunca pro cliente) — corrigido trocando
 * pra zapiEnviarTextoInterno(), a mesma função que toda outra notificação
 * interna deste arquivo já usa desde 29/09/2026 (sempre tenta a Z-API
 * principal primeiro, cai pro Meta só se ela não estiver configurada —
 * nunca força um provedor morto nem depende do toggle global).
 */
function reenviarAvisoAssinaturaContratoMeta(int $contratoId): array {
    $d = _dadosAvisoAssinaturaContrato($contratoId);
    if (!$d) return ['ok' => false, 'erro' => 'Contrato não encontrado.'];

    $enviouAlgum = false;
    if (!empty($d['responsavelWhatsapp'])) {
        $enviouAlgum = zapiEnviarTextoInterno($d['responsavelWhatsapp'], $d['msg']);
    } else {
        $lista = getConfig('notificacao_leads_whatsapp') ?: '';
        foreach (array_filter(array_map('trim', explode(',', $lista))) as $numero) {
            if (zapiEnviarTextoInterno($numero, $d['msg'])) {
                $enviouAlgum = true;
            }
        }
    }

    if (!$enviouAlgum) {
        // 21/10/2026, mesma correção aplicada em admin/oportunidade.php/
        // venda.php — whatsappDetalheUltimoErro() dá o motivo real em vez
        // de só "confira as credenciais".
        return ['ok' => false, 'erro' => 'Não deu pra enviar por WhatsApp — confira as credenciais em Configurações (Z-API ou WhatsApp Cloud API, conforme o canal ativo).' . whatsappDetalheUltimoErro()];
    }

    _marcarAvisoAssinaturaEnviado($contratoId, true, false);
    return ['ok' => true, 'erro' => null];
}

/**
 * Reenvio MANUAL do LINK DE ASSINATURA (sign_url) pro CLIENTE/COMPRADOR —
 * 30/09/2026, achado real (venda #27, contrato "enviado" há dias,
 * comprador nunca assinou): `zapsignCriarDocumentoEAssinatura()` já manda
 * o sign_url por conta própria na hora de criar o documento (telefone/
 * e-mail informados na criação), mas isso é 100% "puxar" — sem
 * confirmação de entrega nenhuma do lado da ZapSign, e sem NENHUM jeito
 * de reenviar pelo próprio WhatsApp da Fastcar se o comprador nunca
 * recebeu (canal da ZapSign pode falhar por motivo nenhum a ver com a
 * gente). Diferente de reenviarAvisoAssinaturaContratoMeta() acima
 * (reavisa STAFF que o contrato JÁ foi assinado) — esta é pro CLIENTE,
 * contrato AINDA pendente de assinatura, manda o link de novo.
 *
 * 01/10/2026, mesmo achado/correção da função acima ("ele tá chamando
 * api do meta não zpi") — 1ª versão forçava sempre o WhatsApp Cloud API
 * oficial da Meta, hoje desabilitada permanentemente; trocado pra
 * zapiEnviarTexto()/zapiEnviarImagem() de sempre, que já decide sozinho
 * Z-API × Meta pelo toggle global (hoje Z-API).
 *
 * Reaproveita montarCamposContratoCompra()/montarCamposContratoVenda()
 * (mesmos dados já usados na geração original) só pra ler telefone/nome/
 * veículo — nunca gera um contrato novo nem toca no já existente, só
 * reenvia o MESMO sign_url já salvo.
 */
function reenviarLinkAssinaturaContratoMeta(int $contratoId): array {
    $db = getDB();
    $stmt = $db->prepare("SELECT * FROM contratos WHERE id = ?");
    $stmt->execute([$contratoId]);
    $ct = $stmt->fetch();
    if (!$ct) return ['ok' => false, 'erro' => 'Contrato não encontrado.'];
    if (!$ct['sign_url']) return ['ok' => false, 'erro' => 'Esse contrato ainda não tem link de assinatura gerado.'];
    if ($ct['status'] === 'assinado') return ['ok' => false, 'erro' => 'Esse contrato já foi assinado, não faz sentido reenviar o link.'];
    // 02/10/2026 — defesa em profundidade: nunca confia só em esconder o
    // chip na tela (admin/oportunidade.php/venda.php já escondem), POST
    // forjado pro contrato cancelado também é recusado aqui.
    if ($ct['status'] === 'cancelado') return ['ok' => false, 'erro' => 'Esse contrato foi superado por outro mais recente — não reenviar, o link não vale mais.'];

    if ($ct['tipo'] === 'venda') {
        $campos = montarCamposContratoVenda((int)$ct['venda_id']);
        if (!$campos) return ['ok' => false, 'erro' => 'Venda não encontrada.'];
        $nome = $campos['comprador_nome'] ?: '(sem nome)';
    } else {
        $campos = montarCamposContratoCompra((int)$ct['oportunidade_id']);
        if (!$campos) return ['ok' => false, 'erro' => 'Oportunidade não encontrada.'];
        $nome = $campos['vendedor_nome'] ?: '(sem nome)';
    }
    $telefone = $campos['_telefone'] ?? '';
    if (!$telefone) {
        return ['ok' => false, 'erro' => 'Sem telefone cadastrado pra essa pessoa — não dá pra mandar por WhatsApp.'];
    }
    $veiculo = trim(($campos['veiculo_marca'] ?? '') . ' ' . ($campos['veiculo_modelo'] ?? '')) ?: 'veículo';

    $msg = "Olá, {$nome}! Segue o link pra assinar o contrato do seu {$veiculo}:\n{$ct['sign_url']}";

    // 30/09/2026, "meta tags igual contrato"/"subir tag legal" — o link do
    // wizard de documentos (enviar_link_documentos_venda/enviar_link_documentos)
    // já sai como IMAGEM (logo da Fastcar) + legenda, gerando um card
    // bonito no WhatsApp em vez de link cru sem preview (a ZapSign é
    // domínio de terceiro, sem nenhuma meta tag nossa pra melhorar —
    // mandar como imagem é o único jeito de dar uma cara bonita à
    // mensagem que É nossa). Mesmo padrão aplicado aqui.
    $baseUrl = getConfig('app_base_url') ?: '';
    $enviado = marcaLogoConfigurada() && $baseUrl
        ? zapiEnviarImagem($telefone, rtrim($baseUrl, '/') . '/public/assets/logo.png', $msg)
        : zapiEnviarTexto($telefone, $msg);

    if (!$enviado) {
        // 21/10/2026, mesma correção aplicada em admin/oportunidade.php/
        // venda.php — whatsappDetalheUltimoErro() dá o motivo real em vez
        // de só "confira as credenciais".
        return ['ok' => false, 'erro' => 'Não deu pra enviar por WhatsApp — confira as credenciais em Configurações (Z-API ou WhatsApp Cloud API, conforme o canal ativo).' . whatsappDetalheUltimoErro()];
    }

    return ['ok' => true, 'erro' => null];
}


/**
 * Contrato de venda assinado por todo mundo = venda concluída (30/10/2026,
 * #127 "porque não virou venda e saiu do estoque"). Fecha como 'vendido'
 * qualquer negociação que ainda não está vendida nem cancelada — inclusive
 * 'sem_perfil' (marcada "não qualificado" depois do contrato ir) — e usa a
 * data real da assinatura como data da venda. Idempotente; nunca mexe em
 * negociação cancelada (devolução/cancelamento é decisão humana).
 * Chamada pelo sync da ZapSign, pelo cron e pelo botão em admin/venda.php.
 */
/**
 * Contrato de venda assinado FORA do sistema (papel, outra plataforma) —
 * 31/10/2026, "vendas que ficaram sem contrato assinado: só subir contrato
 * que ela fecha venda?". Sobe o PDF/foto, registra em `contratos` como
 * 'assinado' na data informada e fecha a venda pelo mesmo caminho da
 * ZapSign. Venda que já estava Vendida ganha receita/comissão com a DATA
 * DO CONTRATO (retroativo — nunca cria cobrança no Asaas). Só super admin
 * chama isto (admin/venda.php).
 */
function registrarContratoVendaAssinadoManual(int $vendaId, array $arquivo, string $dataAssinatura, int $usuarioId): array {
    $db = getDB();
    $st = $db->prepare("SELECT id, etapa, oportunidade_id, comprador_nome FROM vendas WHERE id = ?");
    $st->execute([$vendaId]);
    $v = $st->fetch();
    if (!$v) return ['ok' => false, 'erro' => 'Negociação não encontrada.'];
    if ($v['etapa'] === 'cancelada') return ['ok' => false, 'erro' => 'Negociação cancelada — não dá pra subir contrato nela.'];
    if (!$v['oportunidade_id']) return ['ok' => false, 'erro' => 'Vincule o veículo da frota antes de subir o contrato.'];
    $dt = DateTime::createFromFormat('Y-m-d', $dataAssinatura);
    if (!$dt || $dt->format('Y-m-d') !== $dataAssinatura || $dataAssinatura > date('Y-m-d')) {
        return ['ok' => false, 'erro' => 'Informe a data em que o contrato foi assinado (não pode ser no futuro).'];
    }
    $ja = $db->prepare("SELECT 1 FROM contratos WHERE venda_id = ? AND tipo = 'venda' AND status = 'assinado'");
    $ja->execute([$vendaId]);
    if ($ja->fetchColumn()) return ['ok' => false, 'erro' => 'Essa venda já tem contrato assinado.'];

    require_once __DIR__ . '/venda_documentos.php';
    $up = salvarUploadDocumentoVenda($vendaId, 'contrato_venda', $arquivo, false);
    if (!$up['ok']) return ['ok' => false, 'erro' => $up['erro'] ?: 'Selecione o arquivo do contrato assinado.'];
    $doc = $db->prepare("SELECT drive_file_id, arquivo_url FROM venda_documentos WHERE venda_id = ? AND tipo = 'contrato_venda'");
    $doc->execute([$vendaId]);
    $d = $doc->fetch() ?: ['drive_file_id' => '', 'arquivo_url' => ''];

    $db->prepare("
        INSERT INTO contratos (oportunidade_id, venda_id, tipo, nome, campos_json, status, assinado_em, drive_file_id, arquivo_url, created_by)
        VALUES (?, ?, 'venda', ?, ?, 'assinado', ?, ?, ?, ?)
    ")->execute([
        $v['oportunidade_id'], $vendaId, 'Contrato de venda assinado fora do sistema — ' . ($v['comprador_nome'] ?: "venda #{$vendaId}"),
        json_encode(['origem' => 'upload_manual']), $dataAssinatura . ' 12:00:00', $d['drive_file_id'] ?? '', $d['arquivo_url'] ?? '', $usuarioId,
    ]);

    if ($v['etapa'] === 'vendido') {
        // Já estava Vendida: financeiro com a data do contrato (retroativo).
        finGerarReceitaVendaAssinatura($vendaId, $usuarioId, $dataAssinatura);
        finRegistrarComissaoVendaFechada($vendaId, $dataAssinatura);
        notificarVendaSemCobrancaAsaas($vendaId);
        $db->prepare("UPDATE vendas SET data_venda = COALESCE(data_venda, ?) WHERE id = ?")->execute([$dataAssinatura, $vendaId]);
    } else {
        mudarEtapaVenda($vendaId, 'vendido', $usuarioId, 'Contrato assinado fora do sistema (arquivo enviado pela equipe)');
        $db->prepare("UPDATE vendas SET data_venda = ? WHERE id = ?")->execute([$dataAssinatura, $vendaId]);
    }
    return ['ok' => true];
}

function vendaConcluirPorContratoAssinado(int $vendaId): bool {
    $db = getDB();
    $st = $db->prepare("SELECT etapa FROM vendas WHERE id = ?");
    $st->execute([$vendaId]);
    $etapa = $st->fetchColumn();
    if ($etapa === false || $etapa === 'cancelada') return false;

    $st = $db->prepare("SELECT assinado_em FROM contratos WHERE venda_id = ? AND tipo = 'venda' AND status = 'assinado' ORDER BY id DESC LIMIT 1");
    $st->execute([$vendaId]);
    $assinadoEm = $st->fetchColumn();
    if ($assinadoEm === false) return false;

    // Já estava Vendido sem contrato (financeiro não tinha sido lançado):
    // lança agora — as duas funções nunca duplicam.
    if ($etapa === 'vendido') {
        finGerarReceitaVendaAssinatura($vendaId, null);
        finRegistrarComissaoVendaFechada($vendaId);
        notificarVendaSemCobrancaAsaas($vendaId);
        return false;
    }

    $obs = 'Contrato assinado pelo comprador (ZapSign)' . ($etapa === 'contrato_enviado' ? '' : " — estava em {$etapa}, concluída pela assinatura");
    mudarEtapaVenda($vendaId, 'vendido', null, $obs);
    if ($assinadoEm) {
        $db->prepare("UPDATE vendas SET data_venda = date(?) WHERE id = ?")->execute([$assinadoEm, $vendaId]);
    }
    return true;
}


/**
 * Lê o CONTRATO DE COMPRA de um veículo com IA e devolve FIPE, valor pago ao
 * vendedor e saldo do financiamento (05/11/2026, "FIPE: coloca botão IA ler
 * informações do contrato ZapSign" — relatório de lucro por veículo).
 * Procura o PDF nesta ordem: contrato de compra assinado salvo
 * (contratos.drive_file_id/arquivo_url), documento "contrato_compra" anexado
 * na pasta, e por fim o PDF assinado direto na ZapSign. Nunca inventa:
 * campo que não estiver escrito no contrato volta null (regra #3).
 *
 * @return array{ok: bool, erro?: string, fipe?: ?float, valor_pago?: ?float, saldo_financiamento?: ?float}
 */
function lerContratoCompraValoresIA(int $oportunidadeId): array {
    $db = getDB();
    $geminiKey = getConfig('gemini_api_key') ?: '';
    if (!$geminiKey) return ['ok' => false, 'erro' => 'Chave da IA (Gemini) não configurada.'];

    $arquivo = null;
    $baixadoZapsign = null; // [contrato_id, tipo] quando o PDF veio direto da ZapSign
    $st = $db->prepare("SELECT id, drive_file_id, arquivo_url, zapsign_doc_token FROM contratos
        WHERE oportunidade_id = ? AND tipo = 'compra' AND status = 'assinado' ORDER BY id DESC");
    $st->execute([$oportunidadeId]);
    $contratos = $st->fetchAll();
    foreach ($contratos as $c) {
        if ($c['drive_file_id'] || $c['arquivo_url']) {
            $arquivo = lerConteudoArquivoDocumento($c['drive_file_id'] ?: null, $c['arquivo_url'] ?: null);
            if ($arquivo) break;
        }
    }
    if (!$arquivo) {
        $st = $db->prepare("SELECT drive_file_id, arquivo_url FROM oportunidade_documentos WHERE oportunidade_id = ? AND tipo = 'contrato_compra'");
        $st->execute([$oportunidadeId]);
        if ($d = $st->fetch()) {
            if ($d['drive_file_id'] || $d['arquivo_url']) $arquivo = lerConteudoArquivoDocumento($d['drive_file_id'] ?: null, $d['arquivo_url'] ?: null);
        }
    }
    if (!$arquivo) {
        foreach ($contratos as $c) {
            if (!$c['zapsign_doc_token']) continue;
            $bytes = zapsignBaixarAssinado($c['zapsign_doc_token']);
            if ($bytes) { $arquivo = ['content' => $bytes, 'mime' => 'application/pdf']; $baixadoZapsign = [(int)$c['id'], 'compra']; break; }
        }
    }
    // Sem contrato de compra (ex: carro migrado do CRM antigo): tenta o de
    // VENDA do mesmo veículo — também traz a FIPE no Quadro-Resumo; dele só
    // a FIPE é aproveitada (o "valor pago" lá é o do comprador, não o nosso).
    $fonte = 'compra';
    if (!$arquivo) {
        $st = $db->prepare("SELECT id, drive_file_id, arquivo_url, zapsign_doc_token FROM contratos
            WHERE oportunidade_id = ? AND tipo = 'venda' AND status = 'assinado' ORDER BY id DESC");
        $st->execute([$oportunidadeId]);
        foreach ($st->fetchAll() as $c) {
            if ($c['drive_file_id'] || $c['arquivo_url']) $arquivo = lerConteudoArquivoDocumento($c['drive_file_id'] ?: null, $c['arquivo_url'] ?: null);
            if (!$arquivo && $c['zapsign_doc_token']) {
                $bytes = zapsignBaixarAssinado($c['zapsign_doc_token']);
                if ($bytes) { $arquivo = ['content' => $bytes, 'mime' => 'application/pdf']; $baixadoZapsign = [(int)$c['id'], 'venda']; }
            }
            if ($arquivo) { $fonte = 'venda'; break; }
        }
    }
    if (!$arquivo) return ['ok' => false, 'erro' => 'Nenhum contrato assinado (compra ou venda) encontrado pra esse veículo.'];

    // "muitos do ZapSign vieram sem documentação" — o PDF veio direto da
    // ZapSign porque o carro não tinha cópia salva: guarda a cópia agora
    // (Drive/local, mesma pasta do cliente) e vincula no contrato, pra ele
    // aparecer nos documentos do veículo. Best-effort.
    if ($baixadoZapsign) {
        try { _contratoSalvarCopiaBaixada($baixadoZapsign[0], $oportunidadeId, $arquivo['content'], $baixadoZapsign[1]); } catch (Throwable $e) {}
    }

    $mime = (string)($arquivo['mime'] ?? 'application/pdf');
    if (!str_starts_with($mime, 'image/') && $mime !== 'application/pdf') $mime = 'application/pdf';

    $prompt = <<<PROMPT
Você vai ler um contrato de veículo da FASTCAR (compra, venda ou promissória). Extraia SOMENTE valores escritos claramente no documento (em geral no Quadro-Resumo). NUNCA invente, calcule ou deduza. Se não estiver escrito, use null.

Responda SOMENTE em JSON, neste formato exato:
{"fipe": null, "valor_pago": null, "saldo_financiamento": null}

- "fipe": o valor FIPE de referência do veículo (ex: "Valor FIPE de referência na contratação").
- "valor_pago": o valor que a FASTCAR paga ao VENDEDOR pelo veículo (ex: "Valor pago ao VENDEDOR"); null se o contrato for de venda.
- "saldo_financiamento": o saldo devedor do financiamento em aberto que a FASTCAR assume/quita.
Números sem "R$" e sem pontuação de milhar, com ponto decimal (ex: 45230.50).
PROMPT;

    $resposta = geminiCallComMidia(
        $prompt, $mime, base64_encode($arquivo['content']),
        $geminiKey, getConfig('gemini_model') ?: 'gemini-3.5-flash-lite', 300, 0.1, 60
    );
    if ($resposta === '') return ['ok' => false, 'erro' => 'A IA não conseguiu ler o contrato agora — tente de novo.'];
    $limpo = preg_replace('/```(?:json)?/i', '', $resposta);
    preg_match('/\{[\s\S]*\}/', $limpo, $m);
    $dados = json_decode(trim($m[0] ?? ''), true);
    if (!is_array($dados)) return ['ok' => false, 'erro' => 'Resposta da IA em formato inesperado.'];

    $num = static function ($v): ?float {
        if ($v === null || $v === '') return null;
        if (is_numeric($v)) return (float)$v > 0 ? round((float)$v, 2) : null;
        $f = valorMonetario((string)$v);
        return ($f !== null && $f > 0) ? $f : null;
    };
    return [
        'ok' => true,
        'fonte' => $fonte,
        'fipe' => $num($dados['fipe'] ?? null),
        'valor_pago' => $fonte === 'compra' ? $num($dados['valor_pago'] ?? null) : null,
        'saldo_financiamento' => $fonte === 'compra' ? $num($dados['saldo_financiamento'] ?? null) : null,
    ];
}

/**
 * Lê o contrato (lerContratoCompraValoresIA) e grava na oportunidade só o que
 * estiver VAZIO (fill-if-empty — nunca sobrescreve valor já conferido).
 * @return array{ok: bool, erro?: string, preenchidos?: string[], lidos?: array}
 */
function preencherValoresPeloContratoCompra(int $oportunidadeId): array {
    $r = lerContratoCompraValoresIA($oportunidadeId);
    if (!$r['ok']) return $r;
    $db = getDB();
    $st = $db->prepare("SELECT valor_fipe_referencia, valor_final, saldo_financiamento_atual FROM oportunidades WHERE id = ?");
    $st->execute([$oportunidadeId]);
    $o = $st->fetch();
    if (!$o) return ['ok' => false, 'erro' => 'Veículo não encontrado.'];
    $mapa = ['valor_fipe_referencia' => ['fipe', 'FIPE'], 'valor_final' => ['valor_pago', 'valor pago'], 'saldo_financiamento_atual' => ['saldo_financiamento', 'saldo do financiamento']];
    $preenchidos = [];
    foreach ($mapa as $col => [$chave, $rotulo]) {
        if (!((float)($o[$col] ?? 0) > 0) && $r[$chave] !== null) {
            $db->prepare("UPDATE oportunidades SET {$col} = ?, updated_at = datetime('now','localtime') WHERE id = ?")->execute([$r[$chave], $oportunidadeId]);
            $preenchidos[] = $rotulo;
        }
    }
    if ($preenchidos) {
        $db->prepare("INSERT INTO oportunidade_historico (oportunidade_id, etapa_anterior, etapa_nova, responsavel_id, observacao) VALUES (?, 'fechado', 'fechado', ?, ?)")
           ->execute([$oportunidadeId, $_SESSION['admin_id'] ?? null, 'Lido do contrato de ' . $r['fonte'] . ' pela IA: ' . implode(', ', $preenchidos) . '.']);
    }
    return ['ok' => true, 'preenchidos' => $preenchidos, 'lidos' => $r];
}

/** Salva a cópia do contrato baixada da ZapSign e grava no contrato (e, se for
 *  de compra, no documento "contrato_compra" da pasta, fill-if-empty). */
function _contratoSalvarCopiaBaixada(int $contratoId, int $oportunidadeId, string $bytes, string $tipo): void {
    $db = getDB();
    $st = $db->prepare("SELECT o.cliente_id, c.nome FROM oportunidades o JOIN clientes c ON c.id = o.cliente_id WHERE o.id = ?");
    $st->execute([$oportunidadeId]);
    $cli = $st->fetch();
    if (!$cli) return;
    $tmp = tempnam(sys_get_temp_dir(), 'ctz');
    file_put_contents($tmp, $bytes);
    $copia = salvarArquivoGeradoComoDocumento((int)$cli['cliente_id'], (string)$cli['nome'], $tmp,
        "contrato_{$tipo}_zapsign_{$contratoId}.pdf", 'application/pdf', 'contratos');
    @unlink($tmp);
    $drive = (string)($copia['drive_file_id'] ?? '');
    $local = (string)($copia['arquivo_url'] ?? '');
    if ($drive === '' && $local === '') return;
    $db->prepare("UPDATE contratos SET drive_file_id = ?, arquivo_url = ? WHERE id = ? AND COALESCE(drive_file_id,'') = '' AND COALESCE(arquivo_url,'') = ''")
       ->execute([$drive, $local, $contratoId]);
    if ($tipo === 'compra') {
        $db->prepare("INSERT INTO oportunidade_documentos (oportunidade_id, tipo, obrigatorio, drive_file_id, arquivo_url)
            VALUES (?, 'contrato_compra', 1, ?, ?)
            ON CONFLICT(oportunidade_id, tipo) DO UPDATE SET drive_file_id = excluded.drive_file_id, arquivo_url = excluded.arquivo_url
            WHERE COALESCE(oportunidade_documentos.drive_file_id,'') = '' AND COALESCE(oportunidade_documentos.arquivo_url,'') = ''")
           ->execute([$oportunidadeId, $drive, $local]);
    }
}

/**
 * 05/11/2026 — "Dados do comprador" vazio em venda migrada da ZapSign +
 * "dá pra ler informações da negociação". Lê com IA o contrato anexado à
 * venda e devolve: tipo real do contrato (compra x venda — importação
 * antiga às vezes pendurou contrato de COMPRA numa venda), os dados da
 * parte que NÃO é a FASTCAR (seja qual for o rótulo: COMPRADOR, CEDENTE,
 * CESSIONÁRIO...) e os valores da negociação. Nunca grava nada — quem
 * aplica é aplicarLeituraContratoNaVenda()/moverContratoVendaParaCompra().
 */
function lerContratoImportadoVendaIA(int $vendaId): array {
    $db = getDB();
    $geminiKey = getConfig('gemini_api_key') ?: '';
    if (!$geminiKey) return ['ok' => false, 'erro' => 'Chave da IA (Gemini) não configurada.'];
    $st = $db->prepare("SELECT id, oportunidade_id, drive_file_id, arquivo_url, zapsign_doc_token FROM contratos
        WHERE venda_id = ? AND status != 'cancelado'
        ORDER BY CASE WHEN status = 'assinado' THEN 0 ELSE 1 END, id DESC");
    $st->execute([$vendaId]);
    $arquivo = null; $contratoId = null;
    foreach ($st->fetchAll() as $c) {
        if ($c['drive_file_id'] || $c['arquivo_url']) {
            $arquivo = lerConteudoArquivoDocumento($c['drive_file_id'] ?: null, $c['arquivo_url'] ?: null);
        }
        if (!$arquivo && $c['zapsign_doc_token']) {
            $bytes = zapsignBaixarAssinado($c['zapsign_doc_token']);
            if ($bytes) {
                $arquivo = ['content' => $bytes, 'mime' => 'application/pdf'];
                if ($c['oportunidade_id']) {
                    try { _contratoSalvarCopiaBaixada((int)$c['id'], (int)$c['oportunidade_id'], $bytes, 'venda'); } catch (Throwable $e) {}
                }
            }
        }
        if ($arquivo) { $contratoId = (int)$c['id']; break; }
    }
    if (!$arquivo) return ['ok' => false, 'erro' => 'Nenhum contrato com arquivo encontrado nesta venda.'];
    $mime = (string)($arquivo['mime'] ?? 'application/pdf');
    if (!str_starts_with($mime, 'image/') && $mime !== 'application/pdf') $mime = 'application/pdf';

    $prompt = <<<PROMPT
Você vai ler um contrato de veículo em que uma das partes é a FASTCAR (FASTCAR SOLUTIONS). Extraia SOMENTE o que está escrito claramente. NUNCA invente, calcule ou deduza. O que não estiver escrito fica null.

1) "tipo_contrato": "compra" se a FASTCAR RECEBE/ADQUIRE o veículo (ex: outra parte é VENDEDOR ou CEDENTE e a FASTCAR é COMPRADORA ou CESSIONÁRIA); "venda" se a FASTCAR ENTREGA/VENDE o veículo pra outra pessoa (outra parte é COMPRADOR/ADQUIRENTE/LOCATÁRIO). Se não der pra saber, null.
2) "parte": os dados da pessoa que NÃO é a FASTCAR (seja qual for o rótulo no contrato). Nunca os dados da FASTCAR, de testemunha ou de representante.
3) "negociacao": valores combinados.

Responda SOMENTE em JSON, neste formato exato:
{"tipo_contrato": null,
 "parte": {"nome": null, "cpf": null, "rg": null, "nacionalidade": null, "estado_civil": null, "profissao": null, "endereco": null, "email": null, "telefone": null},
 "negociacao": {"valor_total": null, "entrada": null, "qtd_parcelas": null, "valor_parcela": null, "primeira_parcela": null, "forma_pagamento": null, "fipe": null, "saldo_financiamento": null, "banco_financiamento": null, "parcelas_financiamento_restantes": null, "valor_parcela_financiamento": null}}

- "valor_total": preço total do veículo combinado entre as partes; "entrada": valor pago na assinatura/sinal.
- "qtd_parcelas"/"valor_parcela"/"primeira_parcela": parcelamento do preço entre as partes (data em AAAA-MM-DD).
- "saldo_financiamento"/"banco_financiamento"/"parcelas_financiamento_restantes"/"valor_parcela_financiamento": financiamento bancário em aberto do veículo, se houver.
- "endereco": endereço completo numa linha só (rua, número, complemento, bairro, cidade/UF, CEP).
- Números sem "R$" e sem pontuação de milhar, com ponto decimal (ex: 45230.50).
PROMPT;

    $resposta = geminiCallComMidia($prompt, $mime, base64_encode($arquivo['content']),
        $geminiKey, getConfig('gemini_model') ?: 'gemini-3.5-flash-lite', 900, 0.1, 90);
    if ($resposta === '') return ['ok' => false, 'erro' => 'A IA não conseguiu ler o contrato agora — tente de novo.'];
    $limpo = preg_replace('/```(?:json)?/i', '', $resposta);
    preg_match('/\{[\s\S]*\}/', $limpo, $m);
    $dados = json_decode(trim($m[0] ?? ''), true);
    if (!is_array($dados)) return ['ok' => false, 'erro' => 'Resposta da IA em formato inesperado.'];

    $txt = static fn($v) => is_scalar($v) ? trim((string)$v) : '';
    $num = static function ($v): ?float {
        if ($v === null || $v === '') return null;
        if (is_numeric($v)) return (float)$v > 0 ? round((float)$v, 2) : null;
        $f = valorMonetario((string)$v);
        return ($f !== null && $f > 0) ? $f : null;
    };
    $tipo = in_array($dados['tipo_contrato'] ?? null, ['compra', 'venda'], true) ? $dados['tipo_contrato'] : null;
    $p = is_array($dados['parte'] ?? null) ? $dados['parte'] : [];
    $n = is_array($dados['negociacao'] ?? null) ? $dados['negociacao'] : [];
    $parte = [];
    foreach (['nome', 'cpf', 'rg', 'nacionalidade', 'estado_civil', 'profissao', 'endereco', 'email', 'telefone'] as $k) $parte[$k] = $txt($p[$k] ?? '');
    // CPF só com 11 dígitos (mesma trava da extração de CNH); telefone só se parecer real.
    if ($parte['cpf'] !== '' && strlen(preg_replace('/\D/', '', $parte['cpf'])) !== 11) $parte['cpf'] = '';
    if ($parte['telefone'] !== '' && !normalizarTelefone($parte['telefone'])) $parte['telefone'] = '';
    if ($parte['email'] !== '' && !filter_var($parte['email'], FILTER_VALIDATE_EMAIL)) $parte['email'] = '';
    $prim = $txt($n['primeira_parcela'] ?? '');
    $negoc = [
        'valor_total' => $num($n['valor_total'] ?? null),
        'entrada' => $num($n['entrada'] ?? null),
        'qtd_parcelas' => (isset($n['qtd_parcelas']) && (int)$n['qtd_parcelas'] > 0) ? (int)$n['qtd_parcelas'] : null,
        'valor_parcela' => $num($n['valor_parcela'] ?? null),
        'primeira_parcela' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $prim) ? $prim : null,
        'forma_pagamento' => $txt($n['forma_pagamento'] ?? ''),
        'fipe' => $num($n['fipe'] ?? null),
        'saldo_financiamento' => $num($n['saldo_financiamento'] ?? null),
        'banco_financiamento' => $txt($n['banco_financiamento'] ?? ''),
        'parcelas_financiamento_restantes' => (isset($n['parcelas_financiamento_restantes']) && (int)$n['parcelas_financiamento_restantes'] > 0) ? (int)$n['parcelas_financiamento_restantes'] : null,
        'valor_parcela_financiamento' => $num($n['valor_parcela_financiamento'] ?? null),
    ];
    $res = ['ok' => true, 'contrato_id' => $contratoId, 'tipo_contrato' => $tipo, 'parte' => $parte, 'negociacao' => $negoc];
    // Grava o que a IA achou no próprio contrato — a marca "é compra" aparece
    // no relatório de lucro e na venda sem precisar ler de novo.
    if ($contratoId && $tipo) {
        try {
            $cj = json_decode((string)$db->query("SELECT campos_json FROM contratos WHERE id = " . (int)$contratoId)->fetchColumn(), true);
            if (!is_array($cj)) $cj = [];
            $cj['ia_tipo_detectado'] = $tipo;
            $cj['ia_leitura'] = ['parte' => $parte, 'negociacao' => $negoc];
            $db->prepare("UPDATE contratos SET campos_json = ? WHERE id = ?")->execute([json_encode($cj, JSON_UNESCAPED_UNICODE), $contratoId]);
        } catch (Throwable $e) {}
    }
    return $res;
}

/** Leitura da IA já gravada num contrato da venda que foi marcado como COMPRA (ou null). */
function contratoCompraDetectadoNaVenda(int $vendaId): ?array {
    $st = getDB()->prepare("SELECT id, campos_json FROM contratos WHERE venda_id = ? AND tipo = 'venda' AND status != 'cancelado'
        AND campos_json LIKE '%\"ia_tipo_detectado\":\"compra\"%' ORDER BY id DESC LIMIT 1");
    $st->execute([$vendaId]);
    $c = $st->fetch();
    if (!$c) return null;
    $cj = json_decode((string)$c['campos_json'], true) ?: [];
    $l = $cj['ia_leitura'] ?? [];
    return ['ok' => true, 'contrato_id' => (int)$c['id'], 'tipo_contrato' => 'compra',
        'parte' => (array)($l['parte'] ?? []), 'negociacao' => (array)($l['negociacao'] ?? [])];
}

/** Nome de comprador que é só placeholder de importação ("Comprador (ZapSign)" etc). */
function compradorNomeEhPlaceholder(string $nome): bool {
    $n = trim($nome);
    return $n === '' || stripos($n, '(zapsign)') !== false || preg_match('/^comprador\b/i', $n) === 1;
}

/** Aplica a leitura (contrato de VENDA) na venda — fill-if-empty, nunca sobrescreve. */
function aplicarLeituraContratoNaVenda(int $vendaId, array $leitura, ?int $usuarioId): array {
    $db = getDB();
    $st = $db->prepare("SELECT * FROM vendas WHERE id = ?");
    $st->execute([$vendaId]);
    $v = $st->fetch();
    if (!$v) return [];
    $p = $leitura['parte'] ?? []; $n = $leitura['negociacao'] ?? [];
    $set = []; $par = []; $nomes = [];
    $campo = function (string $col, $valor, string $rotulo, bool $vazio) use (&$set, &$par, &$nomes) {
        if ($valor === null || $valor === '' || !$vazio) return;
        $set[] = "$col = ?"; $par[] = $valor; $nomes[] = $rotulo;
    };
    $vz = static fn($x) => trim((string)($x ?? '')) === '';
    $campo('comprador_nome', $p['nome'] ?? '', 'nome', compradorNomeEhPlaceholder((string)$v['comprador_nome']));
    $campo('comprador_cpf', $p['cpf'] ?? '', 'CPF', $vz($v['comprador_cpf']));
    $campo('comprador_rg', $p['rg'] ?? '', 'RG', $vz($v['comprador_rg']));
    $nac = trim((string)$v['comprador_nacionalidade']);
    $campo('comprador_nacionalidade', $p['nacionalidade'] ?? '', 'nacionalidade', $nac === '' || $nac === 'brasileiro(a)');
    $campo('comprador_estado_civil', $p['estado_civil'] ?? '', 'estado civil', $vz($v['comprador_estado_civil']));
    $campo('comprador_profissao', $p['profissao'] ?? '', 'profissão', $vz($v['comprador_profissao']));
    $campo('comprador_endereco', $p['endereco'] ?? '', 'endereço', $vz($v['comprador_endereco']));
    $campo('comprador_email', $p['email'] ?? '', 'e-mail', $vz($v['comprador_email']));
    $tel = ($p['telefone'] ?? '') !== '' ? (normalizarTelefone($p['telefone']) ?: '') : '';
    $campo('comprador_telefone', $tel, 'telefone', $vz($v['comprador_telefone']));
    $campo('preco_venda', $n['valor_total'] ?? null, 'preço', !((float)$v['preco_venda'] > 0));
    $campo('valor_pago_contratacao', $n['entrada'] ?? null, 'entrada', !((float)$v['valor_pago_contratacao'] > 0));
    $campo('parcelamento_qtd_parcelas', $n['qtd_parcelas'] ?? null, 'nº de parcelas', !((int)($v['parcelamento_qtd_parcelas'] ?? 0) > 0));
    $campo('parcelamento_valor_parcela', $n['valor_parcela'] ?? null, 'valor da parcela', !((float)($v['parcelamento_valor_parcela'] ?? 0) > 0));
    $campo('parcelamento_primeira_parcela_data', $n['primeira_parcela'] ?? null, '1ª parcela', $vz($v['parcelamento_primeira_parcela_data'] ?? ''));
    $campo('forma_pagamento', $n['forma_pagamento'] ?? '', 'forma de pagamento', $vz($v['forma_pagamento']));
    if ($set) {
        $par[] = $vendaId;
        $db->prepare("UPDATE vendas SET " . implode(', ', $set) . ", updated_at = datetime('now','localtime') WHERE id = ?")->execute($par);
        $db->prepare("INSERT INTO venda_historico (venda_id, etapa_anterior, etapa_nova, responsavel_id, observacao) VALUES (?, ?, ?, ?, ?)")
           ->execute([$vendaId, $v['etapa'], $v['etapa'], $usuarioId, 'Preenchido lendo o contrato com IA: ' . implode(', ', $nomes) . '.']);
    }
    // FIPE do veículo, se ainda faltar (mesma oportunidade).
    if (!empty($n['fipe']) && $v['oportunidade_id']) {
        $db->prepare("UPDATE oportunidades SET valor_fipe_referencia = ? WHERE id = ? AND (valor_fipe_referencia IS NULL OR valor_fipe_referencia <= 0)")
           ->execute([$n['fipe'], $v['oportunidade_id']]);
    }
    return $nomes;
}

/**
 * Contrato pendurado na venda é, na verdade, a COMPRA do veículo (importação
 * antiga). Move pro lado da compra: contrato vira tipo 'compra' (sem
 * venda_id), entra como documento contrato_compra, e os dados do vendedor
 * original/valores completam cliente e oportunidade (fill-if-empty).
 * Opcionalmente cancela a venda importada por engano.
 */
function moverContratoVendaParaCompra(int $vendaId, int $contratoId, array $leitura, bool $cancelarVenda, ?int $usuarioId): array {
    $db = getDB();
    $st = $db->prepare("SELECT c.*, v.etapa AS venda_etapa FROM contratos c JOIN vendas v ON v.id = c.venda_id WHERE c.id = ? AND c.venda_id = ?");
    $st->execute([$contratoId, $vendaId]);
    $c = $st->fetch();
    if (!$c) return ['ok' => false, 'erro' => 'Contrato não encontrado nesta venda.'];
    $opId = (int)$c['oportunidade_id'];
    if (!$opId) return ['ok' => false, 'erro' => 'A venda não tem veículo vinculado.'];
    $nomes = [];
    $db->beginTransaction();
    try {
        $db->prepare("UPDATE contratos SET tipo = 'compra', venda_id = NULL WHERE id = ?")->execute([$contratoId]);
        if ($c['drive_file_id'] || $c['arquivo_url']) {
            $db->prepare("INSERT INTO oportunidade_documentos (oportunidade_id, tipo, obrigatorio, drive_file_id, arquivo_url)
                VALUES (?, 'contrato_compra', 1, ?, ?)
                ON CONFLICT(oportunidade_id, tipo) DO UPDATE SET drive_file_id = excluded.drive_file_id, arquivo_url = excluded.arquivo_url
                WHERE COALESCE(oportunidade_documentos.drive_file_id,'') = '' AND COALESCE(oportunidade_documentos.arquivo_url,'') = ''")
               ->execute([$opId, (string)$c['drive_file_id'], (string)$c['arquivo_url']]);
        }
        $p = $leitura['parte'] ?? []; $n = $leitura['negociacao'] ?? [];
        $op = $db->query("SELECT o.*, cl.nome AS cli_nome, cl.cpf AS cli_cpf, cl.rg AS cli_rg, cl.email AS cli_email, cl.endereco AS cli_endereco,
            cl.nacionalidade AS cli_nac, cl.estado_civil AS cli_ec, cl.profissao AS cli_prof
            FROM oportunidades o JOIN clientes cl ON cl.id = o.cliente_id WHERE o.id = " . $opId)->fetch();
        if ($op) {
            $vz = static fn($x) => trim((string)($x ?? '')) === '';
            $cset = []; $cpar = [];
            foreach ([['nome', 'cli_nome', 'nome'], ['cpf', 'cli_cpf', 'CPF'], ['rg', 'cli_rg', 'RG'], ['email', 'cli_email', 'e-mail'],
                      ['endereco', 'cli_endereco', 'endereço'], ['nacionalidade', 'cli_nac', 'nacionalidade'],
                      ['estado_civil', 'cli_ec', 'estado civil'], ['profissao', 'cli_prof', 'profissão']] as [$col, $atual, $rot]) {
                $novo = (string)($p[$col] ?? '');
                $vazio = $col === 'nome' ? ($vz($op[$atual]) || compradorNomeEhPlaceholder((string)$op[$atual])) : $vz($op[$atual]);
                if ($novo !== '' && $vazio) { $cset[] = "$col = ?"; $cpar[] = $novo; $nomes[] = $rot; }
            }
            if ($cset) { $cpar[] = $op['cliente_id']; $db->prepare("UPDATE clientes SET " . implode(', ', $cset) . " WHERE id = ?")->execute($cpar); }
            $oset = []; $opar = [];
            foreach ([['valor_final', 'valor_total', 'valor pago'], ['valor_fipe_referencia', 'fipe', 'FIPE'],
                      ['saldo_financiamento_atual', 'saldo_financiamento', 'saldo do financiamento'],
                      ['valor_parcela', 'valor_parcela_financiamento', 'parcela do financiamento'],
                      ['parcelas_restantes', 'parcelas_financiamento_restantes', 'parcelas restantes']] as [$col, $k, $rot]) {
                if (!empty($n[$k]) && !((float)($op[$col] ?? 0) > 0)) { $oset[] = "$col = ?"; $opar[] = $n[$k]; $nomes[] = $rot; }
            }
            if (($n['banco_financiamento'] ?? '') !== '' && $vz($op['banco_financiamento'])) { $oset[] = 'banco_financiamento = ?'; $opar[] = $n['banco_financiamento']; $nomes[] = 'banco'; }
            if ($oset) { $opar[] = $opId; $db->prepare("UPDATE oportunidades SET " . implode(', ', $oset) . " WHERE id = ?")->execute($opar); }
            $db->prepare("INSERT INTO oportunidade_historico (oportunidade_id, etapa_anterior, etapa_nova, responsavel_id, observacao) VALUES (?, ?, ?, ?, ?)")
               ->execute([$opId, $op['etapa'], $op['etapa'], $usuarioId, "Contrato #{$contratoId} estava na venda #{$vendaId} mas é a COMPRA do veículo — movido pra compra"
                   . ($nomes ? '; preenchido pelo contrato: ' . implode(', ', $nomes) : '') . '.']);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'erro' => 'Falha ao mover o contrato: ' . $e->getMessage()];
    }
    $cancelou = false;
    if ($cancelarVenda && !in_array($c['venda_etapa'], ['cancelada', 'sem_perfil'], true)) {
        try {
            mudarEtapaVenda($vendaId, 'cancelada', $usuarioId, 'Venda importada por engano — o contrato era a compra do veículo (movido pra compra).');
            $db->prepare("UPDATE vendas SET motivo_cancelamento = ? WHERE id = ?")->execute(['Importada por engano: contrato era de compra.', $vendaId]);
            $cancelou = true;
        } catch (Throwable $e) {}
    }
    return ['ok' => true, 'preenchidos' => $nomes, 'oportunidade_id' => $opId, 'cancelou' => $cancelou];
}
