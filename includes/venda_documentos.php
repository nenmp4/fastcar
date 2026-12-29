<?php
/**
 * Wizard público de documentos do COMPRADOR (módulo de vendas/revenda) —
 * 19/09/2026, "lá no modulo vendas tem espelhar compra - subir os
 * documentos preencher tudo ter link igual de compra". Espelha
 * includes/documentos.php (funil de COMPRA), mas escopo bem mais enxuto:
 * só CNH/RG + comprovante de endereço — comprador de revenda não tem
 * financiamento ativo nem CRLV pra entregar (escopo confirmado com o
 * usuário na sessão anterior).
 *
 * Arquivo PRÓPRIO de propósito (mesmo raciocínio já documentado no
 * CLAUDE.md pro WhatsApp Box/instância de vendas) — nunca ramifica em cima
 * de includes/documentos.php, já validado em produção pro funil de compra:
 * modelo de dado diferente (`vendas.comprador_*` em vez de `clientes`,
 * `venda_documentos` em vez de `oportunidade_documentos`), sem checklist de
 * fechamento (regra #7 é só de compra — venda não tem esse conceito).
 *
 * Reaproveita o que já é 100% genérico sem nenhuma mudança:
 * `extrairDadosDocumentoComIA()`/`extracaoDocumentoPrompt()`
 * (includes/extracao_documentos.php, os tipos 'cnh'/'comprovante_endereco'
 * já existem lá e não dependem de nada específico de compra) e
 * `compararDivergenciasDocumento()` (só compara arrays associativos por
 * nome de campo, nunca toca em tabela nenhuma). Só a APLICAÇÃO dos dados
 * extraídos precisa ser própria (`aplicarDadosExtraidosDocumentoVenda()`
 * abaixo) — o destino são colunas `vendas.comprador_*`, não `clientes`.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/google_drive.php';
// garantirPastaDriveCliente()/UPLOADS_DIR/UPLOAD_MAX_BYTES/
// UPLOAD_MIME_PERMITIDOS/lerConteudoArquivoDocumento()/
// servirArquivoDriveOuLocal() — todos já genéricos, reaproveitados sem
// nenhuma mudança.
require_once __DIR__ . '/documentos.php';

/** Só 2 tipos — comprador de revenda não tem financiamento nem CRLV pra entregar. */
const TIPOS_DOCUMENTOS_COMPRADOR = [
    'cnh'                  => 'CNH ou RG (documento de identidade com foto, frente e verso)',
    'comprovante_endereco' => 'Comprovante de endereço (conta ou boleto de luz, água, internet, condomínio etc. — últimos 3 meses)',
];

/**
 * Contrato de venda em si, igual o lado de compra já mostra "Contrato de
 * compra (Fastcar)" na mesma lista de documentos (TIPOS_DOCUMENTOS_FECHAMENTO,
 * includes/documentos.php) — 21/09/2026, "na lista de documento deveria
 * mostrar contrato de vendas igual do compras". Diferente de
 * TIPOS_DOCUMENTOS_COMPRADOR (o comprador sobe pelo wizard), esse é
 * preenchido sozinho quando a ZapSign confirma a assinatura
 * (includes/contratos.php::zapsignSincronizarContrato()) — nunca sobe pelo
 * wizard público, por isso fica em constante separada.
 */
const TIPOS_DOCUMENTOS_VENDA_CONTRATO = [
    'contrato_venda' => 'Contrato de venda (Fastcar)',
];

/**
 * Termo de devolução amigável / autorização de retirada (27/10/2026) —
 * impresso em admin/termo_retirada.php, assinado à mão pelo cliente e
 * anexado aqui pela equipe. Opcional (só existe quando o carro volta),
 * nunca entra no wizard nem na extração por IA.
 */
const TIPOS_DOCUMENTOS_VENDA_EXTRA = [
    'termo_retirada_amigavel' => 'Termo de devolução amigável / autorização de retirada (assinado)',
    // 26/11/2026 — opcional, só quando o veículo sai com multa/IPVA em aberto (admin/termo_debitos.php).
    'termo_debitos_veiculo'   => 'Termo de ciência e confissão de débitos do veículo (assinado)',
    // 22/12/2026 — "tem local para subir esse tipo de documento" (termo de moto reserva/garantia
    // feito fora do sistema). Impresso, assinado à mão e anexado aqui. 1 arquivo por venda.
    'termo_responsabilidade'  => 'Termo de responsabilidade / outro documento assinado',
];

/**
 * Token do link público — só faz sentido gerar depois que a venda já tem
 * veículo vinculado (`oportunidade_id` preenchido, `vincularVeiculoVenda()`
 * já rodou), já que o destino Drive da cópia dos documentos depende do
 * cliente ORIGINAL daquele veículo (mesma âncora que
 * `gerarEEnviarContratoVenda()` já usa) — sem veículo vinculado ainda não
 * tem pasta pra salvar nada. Retorna `null` nesse caso (chamador decide
 * como avisar).
 */
function getOuCriarTokenDocumentosVenda(int $vendaId): ?string {
    $db = getDB();
    $stmt = $db->prepare("SELECT documentos_token, oportunidade_id FROM vendas WHERE id = ?");
    $stmt->execute([$vendaId]);
    $row = $stmt->fetch();
    if (!$row || !$row['oportunidade_id']) return null;

    $token = $row['documentos_token'];
    if (!$token) {
        $token = bin2hex(random_bytes(20));
        $db->prepare("UPDATE vendas SET documentos_token = ? WHERE id = ?")->execute([$token, $vendaId]);
    }

    garantirLinhasDocumentosVenda($vendaId);

    return $token;
}

/**
 * Mesmo raciocínio de garantirLinhasDocumentosObrigatorios() (compra) —
 * pré-cria as 2 linhas obrigatórias, nunca sobrescreve upload já feito
 * (INSERT OR IGNORE respeita a UNIQUE venda_id+tipo).
 */
function garantirLinhasDocumentosVenda(int $vendaId): void {
    $db = getDB();
    $stmt = $db->prepare("INSERT OR IGNORE INTO venda_documentos (venda_id, tipo, obrigatorio) VALUES (?, ?, 1)");
    foreach (array_keys(TIPOS_DOCUMENTOS_COMPRADOR) as $tipo) {
        $stmt->execute([$vendaId, $tipo]);
    }
}

/** Busca a venda + veículo (se já vinculado) por token — usado pelo wizard público. */
function buscarVendaPorToken(string $token): ?array {
    if (!$token) return null;
    $db = getDB();
    $stmt = $db->prepare("
        SELECT v.*, o.veiculo_marca, o.veiculo_modelo, o.veiculo_ano, o.veiculo_placa
        FROM vendas v
        LEFT JOIN oportunidades o ON o.id = v.oportunidade_id
        WHERE v.documentos_token = ?
    ");
    $stmt->execute([$token]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Atualiza os dados pessoais do COMPRADOR — mesmo espírito de
 * atualizarDadosPessoaisCliente() (compra), mas grava em `vendas.comprador_*`.
 */
function atualizarDadosPessoaisComprador(
    int $vendaId, string $nome, string $cpf, string $endereco,
    string $rg = '', string $cnh = '', string $nacionalidade = '', string $estadoCivil = '', string $profissao = '',
    string $email = ''
): void {
    $db = getDB();
    $db->prepare("
        UPDATE vendas SET comprador_nome = ?, comprador_cpf = ?, comprador_endereco = ?, comprador_rg = ?,
            comprador_cnh = ?, comprador_nacionalidade = ?, comprador_estado_civil = ?, comprador_profissao = ?, comprador_email = ?
        WHERE id = ?
    ")->execute([
        clean($nome), clean($cpf), clean($endereco), clean($rg), clean($cnh),
        clean($nacionalidade), clean($estadoCivil), clean($profissao), clean($email), $vendaId,
    ]);
}

/** Lista os documentos já registrados de uma venda, indexado por tipo. */
function listarDocumentosVenda(int $vendaId): array {
    $db = getDB();
    $stmt = $db->prepare("SELECT * FROM venda_documentos WHERE venda_id = ?");
    $stmt->execute([$vendaId]);
    $porTipo = [];
    foreach ($stmt->fetchAll() as $row) {
        $porTipo[$row['tipo']] = $row;
    }
    return $porTipo;
}

/**
 * Mesmo espírito de salvarUploadDocumento() (compra), mas grava em
 * `venda_documentos` e ancora a pasta do Drive no cliente ORIGINAL do
 * veículo — mesmo destino que `gerarEEnviarContratoVenda()` já usa, já que
 * não existe cadastro em `clientes` pro comprador da revenda. Fallback
 * local sob `storage/uploads/vendas/{venda_id}/` — subpasta própria, nunca
 * colide com `storage/uploads/{oportunidade_id}/` do lado de compra.
 */
function salvarUploadDocumentoVenda(int $vendaId, string $tipo, array $arquivo, bool $enviadoPeloCliente): array {
    if (($arquivo['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['ok' => false, 'erro' => null]; // campo vazio, não é erro
    }
    if ($arquivo['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'erro' => 'Falha no envio do arquivo (tente novamente).'];
    }
    if ($arquivo['size'] > UPLOAD_MAX_BYTES) {
        return ['ok' => false, 'erro' => 'Arquivo maior que ' . (int)(UPLOAD_MAX_BYTES / 1024 / 1024) . 'MB.'];
    }

    // Nunca confiar no Content-Type que o navegador manda.
    $mime = mime_content_type($arquivo['tmp_name']);
    if (!isset(UPLOAD_MIME_PERMITIDOS[$mime])) {
        return ['ok' => false, 'erro' => 'Formato não aceito — envie foto (JPG/PNG/WEBP) ou PDF.'];
    }

    $ext = UPLOAD_MIME_PERMITIDOS[$mime];
    $nomeArquivo = $tipo . '_' . time() . '.' . $ext; // nome fixo, nunca o original

    $db = getDB();
    $driveFileId = '';
    $relativoLocal = '';

    $stmtCli = $db->prepare("
        SELECT c.id AS cliente_id, c.nome FROM vendas v
        JOIN oportunidades o ON o.id = v.oportunidade_id
        JOIN clientes c ON c.id = o.cliente_id
        WHERE v.id = ?
    ");
    $stmtCli->execute([$vendaId]);
    $cli = $stmtCli->fetch();

    if ($cli) {
        $drive = new GoogleDrive();
        if ($drive->hasCredentials() && $drive->authenticate()) {
            $pastaId = garantirPastaDriveCliente($drive, (int)$cli['cliente_id'], $cli['nome'] ?: "Cliente #{$cli['cliente_id']}");
            if ($pastaId) {
                $idDrive = $drive->uploadFile($arquivo['tmp_name'], $nomeArquivo, $mime, $pastaId);
                if ($idDrive) $driveFileId = $idDrive;
            }
        }
    }

    if (!$driveFileId) {
        $dir = UPLOADS_DIR . '/vendas/' . $vendaId;
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            return ['ok' => false, 'erro' => 'Não foi possível salvar o arquivo no servidor.'];
        }
        $caminhoFinal = $dir . '/' . $nomeArquivo;
        if (!move_uploaded_file($arquivo['tmp_name'], $caminhoFinal)) {
            return ['ok' => false, 'erro' => 'Falha ao gravar o arquivo no servidor.'];
        }
        $relativoLocal = 'vendas/' . $vendaId . '/' . $nomeArquivo;
    }

    // Reenvio substitui o arquivo — se já tinha sido confirmado antes, volta
    // pra 0 (força revisão de novo), mesma regra do lado de compra.
    //
    // 08/10/2026, achado real em produção (grep em
    // storage/logs/php_errors.log — "database is locked" em
    // includes/venda_documentos.php:219): esta escrita roda SEM try/catch
    // em public/documentos_venda.php (wizard público do COMPRADOR, sem o
    // try/catch global que o webhook já tem) — uma contenção real de
    // escrita aqui crashava o wizard inteiro com "Erro interno" bem depois
    // do arquivo já ter sido salvo no Drive/disco. Mesmo fix do lado de
    // compra (includes/documentos.php::salvarUploadDocumento()): devolve o
    // mesmo formato de erro que o caller já trata, nunca um crash cru.
    // Até 3 tentativas: contenção passageira de escrita no banco não deve
    // derrubar o envio do cliente (27/10/2026).
    for ($tentativaDoc = 1; $tentativaDoc <= 3; $tentativaDoc++) {
    try {
        $db->prepare("
            INSERT INTO venda_documentos (venda_id, tipo, arquivo_url, drive_file_id, enviado_pelo_cliente, dados_confirmados, updated_at)
            VALUES (?, ?, ?, ?, ?, 0, datetime('now','localtime'))
            ON CONFLICT(venda_id, tipo) DO UPDATE SET
                arquivo_url = excluded.arquivo_url,
                drive_file_id = excluded.drive_file_id,
                enviado_pelo_cliente = excluded.enviado_pelo_cliente,
                dados_confirmados = 0,
                updated_at = datetime('now','localtime')
        ")->execute([$vendaId, $tipo, $relativoLocal, $driveFileId, $enviadoPeloCliente ? 1 : 0]);

        $stmtId = $db->prepare("SELECT id FROM venda_documentos WHERE venda_id = ? AND tipo = ?");
        $stmtId->execute([$vendaId, $tipo]);
        $docId = (int)$stmtId->fetchColumn();
        break;
    } catch (Throwable $e) {
        // 27/10/2026, achado real (comprador mandando PDF no wizard): o erro
        // ficava engolido sem rastro — agora sempre registra o motivo real
        // em storage/logs/php_errors.log pra dar pra investigar.
        error_log('[documentos-venda] falha ao gravar documento (tipo ' . $tipo . ', tentativa ' . $tentativaDoc . '): ' . get_class($e) . ': ' . $e->getMessage());
        if ($tentativaDoc >= 3) {
            return ['ok' => false, 'erro' => 'Erro temporário ao salvar — tente enviar o arquivo de novo em alguns segundos.'];
        }
        sleep(1);
    }
    }

    return ['ok' => true, 'erro' => null, 'documento_id' => $docId];
}

/**
 * Aplica os dados extraídos (fill-if-empty) nas colunas `vendas.comprador_*`
 * — mesmo espírito de aplicarDadosExtraidosDocumento() (compra), mas nunca
 * toca em `clientes` (comprador de revenda não tem cadastro lá). Chaves
 * genéricas ('nome'/'cpf'/'rg'/'cnh'/'endereco', as mesmas que
 * extrairDadosDocumentoComIA() já devolve pros tipos 'cnh'/
 * 'comprovante_endereco') mapeadas pra `comprador_*`.
 */
function aplicarDadosExtraidosDocumentoVenda(int $vendaId, array $dados): void {
    if (!$dados) return;
    $db = getDB();

    $mapa = [
        'nome' => 'comprador_nome', 'cpf' => 'comprador_cpf', 'rg' => 'comprador_rg',
        'cnh' => 'comprador_cnh', 'endereco' => 'comprador_endereco',
    ];

    $sets = []; $params = [];
    foreach ($dados as $campo => $valorBruto) {
        $valor = trim((string)$valorBruto);
        if ($valor === '' || !isset($mapa[$campo])) continue;
        // Mesmo guard da compra: CPF sempre 11 dígitos — truncado nunca entra.
        if ($campo === 'cpf' && strlen(preg_replace('/\D/', '', $valor)) !== 11) continue;
        $coluna = $mapa[$campo];
        $sets[] = "{$coluna} = CASE WHEN {$coluna} IS NULL OR {$coluna} = '' THEN ? ELSE {$coluna} END";
        $params[] = $valor;
    }

    if ($sets) {
        $params[] = $vendaId;
        $db->prepare("UPDATE vendas SET " . implode(', ', $sets) . " WHERE id = ?")->execute($params);
    }
}

/**
 * 04/11/2026, "enviamos link pro cliente subir documentos, não preencheu
 * as informações do cliente" — relê com a IA a CNH/RG e o comprovante de
 * endereço JÁ enviados e preenche o card do comprador. Mesma regra de
 * sempre (fill-if-empty: nunca apaga o que já foi digitado), com uma
 * exceção: o nome que veio do WhatsApp (1 palavra só, apelido) é trocado
 * pelo nome completo do documento. Nunca aplica dado de documento que a IA
 * achou que não é do tipo certo.
 */
function preencherCompradorPelosDocumentos(int $vendaId): array {
    require_once __DIR__ . '/extracao_documentos.php';
    // Sem chave da IA ainda lê CPF/registro de PDF com texto (fallback sem IA).
    $db = getDB();
    $docs = listarDocumentosVenda($vendaId);
    $antes = $db->prepare("SELECT comprador_nome, comprador_cpf, comprador_rg, comprador_cnh, comprador_endereco FROM vendas WHERE id = ?");
    $antes->execute([$vendaId]);
    $a = $antes->fetch(PDO::FETCH_ASSOC) ?: [];
    $lidos = 0;
    $avisos = [];
    foreach (['cnh', 'comprovante_endereco'] as $tipo) {
        $d = $docs[$tipo] ?? null;
        if (!$d || (($d['arquivo_url'] ?? '') === '' && ($d['drive_file_id'] ?? '') === '')) continue;
        $arq = lerConteudoArquivoDocumento($d['drive_file_id'] ?: null, $d['arquivo_url'] ?: null);
        if (!$arq) { $avisos[] = 'não consegui abrir o arquivo de ' . (TIPOS_DOCUMENTOS_COMPRADOR[$tipo] ?? $tipo); continue; }
        $dados = extrairDadosDocumentoComIA($tipo, $arq);
        if (!$dados) { $avisos[] = 'a IA não conseguiu ler ' . (TIPOS_DOCUMENTOS_COMPRADOR[$tipo] ?? $tipo); continue; }
        if (empty($dados['_documento_correto'])) {
            $avisos[] = 'o arquivo enviado como ' . (TIPOS_DOCUMENTOS_COMPRADOR[$tipo] ?? $tipo) . ' parece ser ' . ($dados['_tipo_real_se_diferente'] ?: 'outro documento');
            continue;
        }
        $lidos++;
        $nomeAtual = trim((string)($a['comprador_nome'] ?? ''));
        $nomeDoc = trim((string)($dados['nome'] ?? ''));
        if ($nomeDoc !== '' && count(preg_split('/\s+/', $nomeAtual, -1, PREG_SPLIT_NO_EMPTY)) < 2) {
            $db->prepare("UPDATE vendas SET comprador_nome = ? WHERE id = ?")->execute([clean($nomeDoc), $vendaId]);
        }
        aplicarDadosExtraidosDocumentoVenda($vendaId, $dados);
    }
    $depois = $db->prepare("SELECT comprador_nome, comprador_cpf, comprador_rg, comprador_cnh, comprador_endereco FROM vendas WHERE id = ?");
    $depois->execute([$vendaId]);
    $b = $depois->fetch(PDO::FETCH_ASSOC) ?: [];
    $rot = ['comprador_nome' => 'nome', 'comprador_cpf' => 'CPF', 'comprador_rg' => 'RG', 'comprador_cnh' => 'CNH', 'comprador_endereco' => 'endereço'];
    $preenchidos = [];
    foreach ($rot as $col => $r) if ((string)($a[$col] ?? '') !== (string)($b[$col] ?? '')) $preenchidos[] = $r;
    if (!$lidos && !$avisos) return ['ok' => false, 'erro' => 'Nenhum documento do comprador (CNH/RG ou comprovante) foi enviado ainda.'];
    return ['ok' => true, 'preenchidos' => $preenchidos, 'avisos' => $avisos];
}

/**
 * 08/12/2026, "cliente vai trocar de veículo, refaz o contrato — dá pra
 * aproveitar documentação do cliente". Acha a venda MAIS RECENTE do mesmo
 * comprador (CPF, senão telefone) que já tenha CNH/RG ou comprovante de
 * endereço anexado. Nunca a própria venda.
 */
function buscarVendaAnteriorComDocumentos(int $vendaId): ?array {
    $db = getDB();
    $st = $db->prepare("SELECT comprador_cpf, comprador_telefone FROM vendas WHERE id = ?");
    $st->execute([$vendaId]);
    $v = $st->fetch(PDO::FETCH_ASSOC);
    if (!$v) return null;
    $cpf = preg_replace('/\D/', '', (string)$v['comprador_cpf']);
    $tel = preg_replace('/\D/', '', (string)$v['comprador_telefone']);
    $conds = [];
    $params = [];
    if (strlen($cpf) === 11 || strlen($cpf) === 14) {
        $conds[] = "REPLACE(REPLACE(REPLACE(v.comprador_cpf,'.',''),'-',''),'/','') = ?";
        $params[] = $cpf;
    }
    if (strlen($tel) >= 10) {
        $conds[] = "v.comprador_telefone = ?";
        $params[] = $tel;
    }
    if (!$conds) return null;
    $tipos = array_keys(TIPOS_DOCUMENTOS_COMPRADOR);
    $ph = implode(',', array_fill(0, count($tipos), '?'));
    $sql = "
        SELECT v.id, v.etapa, v.comprador_nome, o.veiculo_marca, o.veiculo_modelo, o.veiculo_placa,
               COUNT(d.id) AS qtd_docs
        FROM vendas v
        LEFT JOIN venda_documentos d ON d.venda_id = v.id AND d.tipo IN ({$ph})
             AND (d.arquivo_url != '' OR d.drive_file_id != '')
        LEFT JOIN oportunidades o ON o.id = v.oportunidade_id
        WHERE v.id != ? AND (" . implode(' OR ', $conds) . ")
        GROUP BY v.id
        -- 08/12/2026: venda antiga sem documento (CRM antigo) também serve, se tiver dados do comprador.
        HAVING COUNT(d.id) > 0 OR TRIM(COALESCE(v.comprador_cpf,'')) != '' OR TRIM(COALESCE(v.comprador_endereco,'')) != ''
            OR TRIM(COALESCE(v.comprador_rg,'')) != ''
        ORDER BY (COUNT(d.id) > 0) DESC, v.id DESC
        LIMIT 1
    ";
    $st = $db->prepare($sql);
    $st->execute(array_merge($tipos, [$vendaId], $params));
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/**
 * Copia pra $vendaId os documentos do comprador (CNH/RG, comprovante) da venda
 * $origemId — mesma referência de arquivo (drive_file_id/arquivo_url), sem
 * re-upload. Nunca substitui documento já anexado na venda nova. Também
 * completa os dados pessoais vazios do comprador (fill-if-empty). Só copia de
 * uma venda do MESMO comprador (CPF ou telefone confere) — nunca confia no id
 * vindo do formulário sozinho.
 */
function aproveitarDocumentosVendaAnterior(int $vendaId, int $origemId): array {
    $anterior = buscarVendaAnteriorComDocumentos($vendaId);
    if (!$anterior || (int)$anterior['id'] !== $origemId) {
        return ['ok' => false, 'erro' => 'Não achei outra venda desse mesmo cliente (CPF/telefone) com documentos ou dados.'];
    }
    $db = getDB();
    garantirLinhasDocumentosVenda($vendaId);
    $origemDocs = listarDocumentosVenda($origemId);
    $destDocs = listarDocumentosVenda($vendaId);
    $copiados = [];
    $pulados = [];
    $up = $db->prepare("
        UPDATE venda_documentos SET arquivo_url = ?, drive_file_id = ?, enviado_pelo_cliente = ?,
            dados_confirmados = ?, updated_at = datetime('now','localtime')
        WHERE venda_id = ? AND tipo = ?
    ");
    foreach (TIPOS_DOCUMENTOS_COMPRADOR as $tipo => $rotulo) {
        $o = $origemDocs[$tipo] ?? null;
        if (!$o || ($o['arquivo_url'] === '' && $o['drive_file_id'] === '')) continue;
        $d = $destDocs[$tipo] ?? null;
        if ($d && ($d['arquivo_url'] !== '' || $d['drive_file_id'] !== '')) { $pulados[] = $rotulo; continue; }
        $up->execute([$o['arquivo_url'], $o['drive_file_id'], (int)$o['enviado_pelo_cliente'],
            (int)$o['dados_confirmados'], $vendaId, $tipo]);
        $copiados[] = $rotulo;
    }

    // Dados pessoais vazios na venda nova ← venda anterior.
    $cols = ['comprador_nome', 'comprador_cpf', 'comprador_rg', 'comprador_cnh', 'comprador_endereco',
             'comprador_email', 'comprador_nacionalidade', 'comprador_estado_civil', 'comprador_profissao'];
    $sel = implode(', ', $cols);
    $st = $db->prepare("SELECT {$sel} FROM vendas WHERE id = ?");
    $st->execute([$origemId]); $src = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $st->execute([$vendaId]);  $dst = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $dadosPreenchidos = [];
    foreach ($cols as $c) {
        $vDst = trim((string)($dst[$c] ?? ''));
        $vSrc = trim((string)($src[$c] ?? ''));
        // Nacionalidade nasce com o padrão "brasileiro(a)" — conta como vazio.
        $vazio = $vDst === '' || ($c === 'comprador_nacionalidade' && $vDst === 'brasileiro(a)')
            // Nome de 1 palavra (apelido do WhatsApp) vira o nome completo — mesma regra de preencherCompradorPelosDocumentos().
            || ($c === 'comprador_nome' && count(preg_split('/\s+/', $vDst, -1, PREG_SPLIT_NO_EMPTY)) < 2);
        if ($vazio && $vSrc !== '' && $vSrc !== $vDst) {
            $db->prepare("UPDATE vendas SET {$c} = ? WHERE id = ?")->execute([$vSrc, $vendaId]);
            $dadosPreenchidos[] = str_replace('comprador_', '', $c);
        }
    }

    // Os 2 documentos confirmados → mesma marca que o wizard grava no fim.
    $tipos = array_keys(TIPOS_DOCUMENTOS_COMPRADOR);
    $ph = implode(',', array_fill(0, count($tipos), '?'));
    $pend = $db->prepare("SELECT COUNT(*) FROM venda_documentos WHERE venda_id = ? AND tipo IN ({$ph})
        AND (dados_confirmados = 0 OR (arquivo_url = '' AND drive_file_id = ''))");
    $pend->execute(array_merge([$vendaId], $tipos));
    if ($copiados && (int)$pend->fetchColumn() === 0) {
        $db->prepare("UPDATE vendas SET documentos_confirmados_em = COALESCE(documentos_confirmados_em, datetime('now','localtime')) WHERE id = ?")
           ->execute([$vendaId]);
    }

    return ['ok' => true, 'copiados' => $copiados, 'pulados' => $pulados, 'dados' => $dadosPreenchidos];
}

/**
 * 08/12/2026, "campo de destaque da cnh... obrigatório cnh venda" — na venda
 * (promissória/posse) o comprador vai dirigir: nº da CNH é obrigatório (tela do
 * vendedor, link do cliente e geração do contrato). Locação fica como estava.
 */
function vendaExigeCnh(array $v): bool {
    return ($v['tipo_contrato'] ?? 'venda') !== 'locacao';
}
function cnhNumeroPreenchido(?string $cnh): bool {
    return strlen(preg_replace('/\D/', '', (string)$cnh)) >= 9;
}


/**
 * Remove o arquivo anexado errado de um documento da venda (29/12/2026,
 * "tem como excluir") — volta pra pendente. Não apaga o arquivo no Drive:
 * "♻️ Aproveitar documentos" pode ter copiado a mesma referência pra outra
 * venda do mesmo cliente. Contrato de venda e documentos do CRM antigo não.
 */
function excluirUploadDocumentoVenda(int $vendaId, string $tipo): array {
    if (!isset(TIPOS_DOCUMENTOS_COMPRADOR[$tipo]) && !isset(TIPOS_DOCUMENTOS_VENDA_EXTRA[$tipo])) {
        return ['ok' => false, 'erro' => 'Esse documento não pode ser removido por aqui.'];
    }
    $db = getDB();
    $st = $db->prepare("SELECT arquivo_url, drive_file_id FROM venda_documentos WHERE venda_id = ? AND tipo = ?");
    $st->execute([$vendaId, $tipo]);
    $doc = $st->fetch();
    if (!$doc || (!$doc['arquivo_url'] && !$doc['drive_file_id'])) {
        return ['ok' => false, 'erro' => 'Esse documento ainda não tem nenhum arquivo enviado.'];
    }
    $db->prepare("UPDATE venda_documentos SET arquivo_url = '', drive_file_id = '', enviado_pelo_cliente = 0, dados_confirmados = 0,
                  updated_at = datetime('now','localtime') WHERE venda_id = ? AND tipo = ?")->execute([$vendaId, $tipo]);
    if (isset(TIPOS_DOCUMENTOS_COMPRADOR[$tipo])) {
        $db->prepare("UPDATE vendas SET documentos_confirmados_em = NULL WHERE id = ?")->execute([$vendaId]);
    }
    return ['ok' => true, 'erro' => null];
}
