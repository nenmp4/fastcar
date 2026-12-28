<?php
/**
 * Departamento de multas (18/12/2026, mockup aprovado: "quero departamento
 * de multas pois usuário achar de forma rápida fazer essa gestão de multas,
 * CNHs"). Tela: admin/multas.php.
 *
 * Fluxo: chega a notificação → digita placa + data da infração → o sistema
 * diz com quem o carro estava naquele dia (ouvidoriaComQuemEstaCarro(), a
 * mesma regra da Ouvidoria) → registra a multa → indica o condutor
 * (formulário já preenchido), pede a CNH ou marca "Fastcar paga".
 * Nunca manda mensagem sozinho pro cliente: "Pedir CNH" só abre o WhatsApp
 * com o texto pronto pra pessoa mandar.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/venda_documentos.php';
require_once dirname(__DIR__) . '/chatbot-whatsapp/includes/mensagens_ouvidoria.php';
require_once __DIR__ . '/ouvidoria_inbox.php'; // enviar texto/anexo pela Ouvidoria (OUVIDORIA_ANEXO_MIMES)

const MULTAS_STATUS = [
    'aberta'       => '🔴 Em aberto',
    'indicada'     => '🪪 Condutor indicado',
    'paga'         => '✅ Paga pelo condutor',
    'fastcar_paga' => '🏢 Fastcar pagou',
    'recurso'      => '⚖️ Em recurso',
    'cancelada'    => '🚫 Cancelada',
];

const MULTAS_STATUS_RESOLVIDA = ['indicada', 'paga', 'fastcar_paga', 'cancelada'];

const MULTAS_CONDUTOR_ROTULO = [
    'comprador'         => 'Comprador',
    'fastcar'           => 'Fastcar (estoque)',
    'vendedor_original' => 'Vendedor original (antes da compra)',
    'antes_cadastro'    => 'Antes do cadastro na Fastcar',
    ''                  => 'Não identificado',
];

function multasMoeda(float $v): string { return 'R$ ' . number_format($v, 2, ',', '.'); }

function multasNormalizarPlaca(string $placa): string {
    return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $placa));
}

/**
 * Consulta rápida: com quem o carro estava na data. Devolve o retorno de
 * ouvidoriaComQuemEstaCarro() (null = placa não está no sistema) + se o
 * comprador tem CNH preenchida.
 */
function multasConsultarCondutor(string $placa, string $data): ?array {
    $placa = multasNormalizarPlaca($placa);
    if (strlen($placa) < 7) return null;
    $r = ouvidoriaComQuemEstaCarro($placa, $data ?: null);
    if (!$r) return null;
    $r['cnh_ok'] = ($r['com'] ?? '') === 'comprador' && cnhNumeroPreenchido($r['cnh'] ?? '');
    return $r;
}

/** Registra a multa já com o condutor calculado. Devolve o id. */
function multasRegistrar(array $d, int $usuarioId): int {
    $placa = multasNormalizarPlaca((string)($d['placa'] ?? ''));
    if (strlen($placa) < 7) throw new RuntimeException('Informe a placa (7 caracteres).');
    $data = (string)($d['data_infracao'] ?? '');
    $dt = DateTime::createFromFormat('Y-m-d', $data);
    if (!$dt || $dt->format('Y-m-d') !== $data || $data > date('Y-m-d')) {
        throw new RuntimeException('Informe a data da infração (não pode ser no futuro).');
    }
    $prazo = (string)($d['prazo_indicacao'] ?? '');
    $dtPrazo = $prazo !== '' ? DateTime::createFromFormat('Y-m-d', $prazo) : null;
    if ($prazo !== '' && (!$dtPrazo || $dtPrazo->format('Y-m-d') !== $prazo)) throw new RuntimeException('Prazo de indicação inválido.');

    $auto = trim(clean((string)($d['auto_infracao'] ?? '')));
    if ($auto !== '') {
        $st = getDB()->prepare("SELECT id FROM multas WHERE auto_infracao = ? AND status != 'cancelada' LIMIT 1");
        $st->execute([$auto]);
        if ($ja = (int)$st->fetchColumn()) throw new RuntimeException("A multa do auto {$auto} já está registrada (#{$ja}).");
    }
    $c = ouvidoriaComQuemEstaCarro($placa, $data);
    getDB()->prepare("INSERT INTO multas (placa, oportunidade_id, venda_id, data_infracao, auto_infracao, orgao, descricao, valor,
            prazo_indicacao, condutor_tipo, condutor_nome, status, observacao, criado_por)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'aberta', ?, ?)")
        ->execute([
            $placa, $c['oportunidade_id'] ?? null, $c['venda_id'] ?? null, $data,
            trim(clean((string)($d['auto_infracao'] ?? ''))), trim(clean((string)($d['orgao'] ?? ''))),
            trim(clean((string)($d['descricao'] ?? ''))), $d['valor'] ?? null, $prazo !== '' ? $prazo : null,
            (string)($c['com'] ?? ''), (string)($c['nome'] ?? ''), trim(clean((string)($d['observacao'] ?? ''))), $usuarioId ?: null,
        ]);
    $id = (int)getDB()->lastInsertId();
    $arq = (string)($d['notificacao_arquivo'] ?? '');
    if ($arq !== '' && multasArquivoNotificacaoValido($arq)) {
        getDB()->prepare("UPDATE multas SET notificacao_arquivo = ? WHERE id = ?")->execute([$arq, $id]);
    }
    return $id;
}

function multasBuscar(int $id): ?array {
    $st = getDB()->prepare("
        SELECT m.*, o.veiculo_marca, o.veiculo_modelo, o.veiculo_ano,
               v.comprador_nome, v.comprador_telefone, v.comprador_cnh, v.comprador_cpf, v.tipo_contrato, v.etapa AS venda_etapa,
               u.nome AS criado_por_nome
        FROM multas m
        LEFT JOIN oportunidades o ON o.id = m.oportunidade_id
        LEFT JOIN vendas v ON v.id = m.venda_id
        LEFT JOIN usuarios u ON u.id = m.criado_por
        WHERE m.id = ?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** Muda o andamento; resolvida grava a data (reabrir limpa). */
function multasMudarStatus(int $id, string $status, string $obs = ''): bool {
    if (!isset(MULTAS_STATUS[$status])) return false;
    $m = multasBuscar($id);
    if (!$m) return false;
    $nota = trim($obs) !== '' ? trim((string)$m['observacao'] . "\n" . date('d/m/Y') . ': ' . trim(clean($obs))) : (string)$m['observacao'];
    getDB()->prepare("UPDATE multas SET status = ?, observacao = ?,
            resolvida_em = CASE WHEN ? IN ('indicada','paga','fastcar_paga','cancelada') THEN COALESCE(resolvida_em, datetime('now','localtime')) ELSE NULL END,
            updated_at = datetime('now','localtime') WHERE id = ?")
        ->execute([$status, $nota, $status, $id]);
    return true;
}

/** Lista com filtro: 'abertas' (padrão: aberta+recurso), 'prazo7', 'fastcar', 'resolvidas', 'todas', ou um status. */
function multasListar(string $filtro = 'abertas', string $q = ''): array {
    $where = [];
    $p = [];
    switch ($filtro) {
        case 'prazo7':
            $where[] = "m.status = 'aberta' AND m.prazo_indicacao IS NOT NULL AND m.prazo_indicacao <= date('now','localtime','+7 days')";
            break;
        case 'fastcar':
            $where[] = "m.status IN ('aberta','recurso') AND m.condutor_tipo IN ('fastcar','antes_cadastro','')";
            break;
        case 'resolvidas':
            $where[] = "m.status IN ('indicada','paga','fastcar_paga','cancelada')";
            break;
        case 'todas':
            break;
        default:
            if (isset(MULTAS_STATUS[$filtro])) { $where[] = 'm.status = ?'; $p[] = $filtro; }
            else $where[] = "m.status IN ('aberta','recurso')";
    }
    $q = trim($q);
    if ($q !== '') {
        $where[] = "(m.placa LIKE ? OR m.auto_infracao LIKE ? OR m.condutor_nome LIKE ? OR m.descricao LIKE ?)";
        $like = '%' . $q . '%';
        array_push($p, '%' . multasNormalizarPlaca($q) . '%', $like, $like, $like);
    }
    $st = getDB()->prepare("
        SELECT m.*, o.veiculo_marca, o.veiculo_modelo, o.veiculo_ano,
               v.comprador_telefone, v.comprador_cnh, v.tipo_contrato
        FROM multas m
        LEFT JOIN oportunidades o ON o.id = m.oportunidade_id
        LEFT JOIN vendas v ON v.id = m.venda_id
        " . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . "
        ORDER BY CASE WHEN m.status IN ('aberta','recurso') THEN 0 ELSE 1 END,
                 COALESCE(m.prazo_indicacao, '9999-12-31'), m.id DESC
        LIMIT 300");
    $st->execute($p);
    return $st->fetchAll();
}

function multasResumo(): array {
    $db = getDB();
    $n = fn(string $sql) => (int)$db->query($sql)->fetchColumn();
    return [
        'abertas' => $n("SELECT COUNT(*) FROM multas WHERE status IN ('aberta','recurso')"),
        'valor_aberto' => (float)$db->query("SELECT COALESCE(SUM(valor),0) FROM multas WHERE status IN ('aberta','recurso')")->fetchColumn(),
        'prazo7' => $n("SELECT COUNT(*) FROM multas WHERE status = 'aberta' AND prazo_indicacao IS NOT NULL AND prazo_indicacao <= date('now','localtime','+7 days')"),
        'fastcar' => $n("SELECT COUNT(*) FROM multas WHERE status IN ('aberta','recurso') AND condutor_tipo IN ('fastcar','antes_cadastro','')"),
        'resolvidas_mes' => $n("SELECT COUNT(*) FROM multas WHERE status IN ('indicada','paga','fastcar_paga','cancelada') AND resolvida_em >= date('now','localtime','start of month')"),
        'sem_cnh' => count(multasCnhCompradores(true)),
    ];
}

/**
 * Quem está com cada carro hoje (venda Vendida/Locada). $soSem = só quem
 * ainda não tem nº de CNH válido no cadastro.
 */
function multasCnhCompradores(bool $soSem = false): array {
    $rows = getDB()->query("
        SELECT v.id AS venda_id, v.comprador_nome, v.comprador_telefone, v.comprador_cnh, v.comprador_cpf, v.tipo_contrato, v.data_venda,
               o.veiculo_marca, o.veiculo_modelo, o.veiculo_ano, o.veiculo_placa
        FROM vendas v JOIN oportunidades o ON o.id = v.oportunidade_id
        WHERE v.etapa = 'vendido'
        ORDER BY v.comprador_nome COLLATE NOCASE
    ")->fetchAll();
    foreach ($rows as &$r) $r['cnh_ok'] = cnhNumeroPreenchido($r['comprador_cnh']);
    unset($r);
    return $soSem ? array_values(array_filter($rows, fn($r) => !$r['cnh_ok'])) : $rows;
}

/** Grava o nº da CNH do comprador (só dígitos, 9+). */
function multasSalvarCnh(int $vendaId, string $cnh): bool {
    $digitos = preg_replace('/\D/', '', $cnh);
    if (strlen($digitos) < 9) return false;
    $st = getDB()->prepare("UPDATE vendas SET comprador_cnh = ?, updated_at = datetime('now','localtime') WHERE id = ? AND etapa = 'vendido'");
    $st->execute([$digitos, $vendaId]);
    return $st->rowCount() > 0;
}

/** Link wa.me com o pedido de CNH pronto (a pessoa manda do próprio WhatsApp). */
function multasLinkPedirCnh(array $r): string {
    $tel = preg_replace('/\D/', '', (string)$r['comprador_telefone']);
    if ($tel === '') return '';
    if (strlen($tel) <= 11) $tel = '55' . $tel;
    $nome = trim(explode(' ', trim((string)$r['comprador_nome']))[0] ?? '');
    $veic = trim(($r['veiculo_marca'] ?? '') . ' ' . ($r['veiculo_modelo'] ?? ''));
    $msg = 'Olá' . ($nome !== '' ? ", {$nome}" : '') . '! Aqui é da Fastcar. Pra deixarmos o cadastro do ' . ($veic ?: 'seu veículo')
        . ' completo (indicação de condutor em caso de multa), pode nos mandar uma foto da sua CNH? Obrigado!';
    return 'https://wa.me/' . $tel . '?text=' . rawurlencode($msg);
}

/**
 * 💬 Mensagem pro condutor pelo WhatsApp da Ouvidoria (28/12/2026, "usar
 * ouvidoria adicionar botão para enviar mensagem para condutor"). Texto
 * pronto conforme o caso; a pessoa confere/edita e envia, 1 por vez.
 * $m = linha de multasListar()/multasBuscar() OU dados da consulta rápida
 * (placa/data_infracao/valor/auto_infracao/prazo_indicacao, todos opcionais).
 */
function multasTextoMensagemCondutor(string $nome, string $veiculo, string $placa, bool $cnhOk, ?array $m = null): string {
    $primeiro = trim(explode(' ', trim($nome))[0] ?? '');
    $primeiro = $primeiro !== '' ? mb_convert_case(mb_strtolower($primeiro), MB_CASE_TITLE) : '';
    $oi = 'Olá' . ($primeiro !== '' ? ", {$primeiro}" : '') . '! Aqui é da Fastcar.';
    $veic = trim($veiculo) !== '' ? trim($veiculo) : 'veículo';
    $placa = strtoupper(trim($placa));
    if ($m === null) {
        return $oi . ' Pra deixarmos o cadastro do ' . $veic . ($placa ? " (placa {$placa})" : '')
            . ' completo — indicação de condutor em caso de multa — pode nos mandar uma foto da sua CNH (frente e verso)? Obrigado!';
    }
    $data = !empty($m['data_infracao']) ? date('d/m/Y', strtotime((string)$m['data_infracao'])) : '';
    $txt = $oi . ' Chegou uma notificação de multa do ' . $veic . ($placa ? " placa {$placa}" : '')
        . ($data ? ", infração do dia {$data}" : '')
        . (isset($m['valor']) && $m['valor'] !== null && $m['valor'] !== '' ? ', valor ' . multasMoeda((float)$m['valor']) : '')
        . (!empty($m['auto_infracao']) ? ' (auto nº ' . $m['auto_infracao'] . ')' : '') . '.';
    $txt .= ' Nessa data o veículo estava com você, então vamos fazer a indicação de condutor no seu nome'
        . (!empty($m['prazo_indicacao']) ? ' (prazo até ' . date('d/m/Y', strtotime((string)$m['prazo_indicacao'])) . ')' : '') . '.';
    $txt .= $cnhOk ? ' Qualquer dúvida é só responder aqui.'
        : ' Pra isso precisamos de uma foto da sua CNH (frente e verso) — pode nos mandar por aqui?';
    return $txt;
}

/**
 * Envia pela instância da Ouvidoria pro comprador da venda (telefone sempre
 * lido do cadastro da venda, nunca do formulário). A conversa fica na caixa
 * da Ouvidoria, ligada à venda.
 */
/** Máx. de notificações anexadas numa mensagem (várias multas do mesmo condutor). */
const MULTAS_ANEXOS_MAX = 10;

/**
 * Lê $_FILES[campo] (input multiple) e valida antes de mandar qualquer coisa:
 * devolve [lista de ['nome','base64'], erro]. Tipos/limite iguais aos do anexo da Ouvidoria.
 */
function multasLerAnexos(array $files): array {
    $lista = [];
    $names = (array)($files['name'] ?? []);
    foreach ($names as $i => $nome) {
        $err = (int)($files['error'][$i] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) continue;
        if ($err !== UPLOAD_ERR_OK) return [[], 'Não deu pra receber o arquivo "' . $nome . '" (muito grande?).'];
        $tmp = (string)($files['tmp_name'][$i] ?? '');
        if (!is_uploaded_file($tmp)) return [[], 'Arquivo inválido.'];
        $bytes = (string)file_get_contents($tmp);
        if ($bytes === '' || strlen($bytes) > WHATSAPP_MIDIA_MAX_BYTES) return [[], 'O arquivo "' . $nome . '" está vazio ou maior que ' . (int)(WHATSAPP_MIDIA_MAX_BYTES / 1048576) . 'MB.'];
        $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $ext = strtolower(pathinfo((string)$nome, PATHINFO_EXTENSION));
        if (!isset(OUVIDORIA_ANEXO_MIMES[$mime]) && !($mime === 'application/zip' && in_array($ext, ['docx', 'xlsx'], true))) {
            return [[], 'O arquivo "' . $nome . '" não é foto, PDF ou documento aceito.'];
        }
        $lista[] = ['nome' => (string)$nome, 'base64' => base64_encode($bytes)];
    }
    if (count($lista) > MULTAS_ANEXOS_MAX) return [[], 'No máximo ' . MULTAS_ANEXOS_MAX . ' arquivos por mensagem.'];
    return [$lista, ''];
}

function multasEnviarPelaOuvidoria(int $vendaId, ?int $multaId, string $texto, int $usuarioId, string $placa = '', string $data = '', array $anexos = []): array {
    require_once __DIR__ . '/ouvidoria_inbox.php';
    $st = getDB()->prepare("SELECT id, comprador_nome, comprador_telefone FROM vendas WHERE id = ?");
    $st->execute([$vendaId]);
    $v = $st->fetch();
    if (!$v) return ['ok' => false, 'erro' => 'Venda não encontrada.'];
    $tel = normalizarTelefone((string)$v['comprador_telefone']);
    if (strlen($tel) < 12) return ['ok' => false, 'erro' => 'Esse comprador está sem telefone válido no cadastro da venda.'];
    $texto = trim(strip_tags($texto));
    if ($texto === '') return ['ok' => false, 'erro' => 'Escreva a mensagem.'];
    if (mb_strlen($texto) > 2000) return ['ok' => false, 'erro' => 'Mensagem muito longa (máx. 2.000 caracteres).'];

    $conv = ouvidoriaConversa($tel);
    $campos = [];
    if (trim((string)($conv['nome'] ?? '')) === '' && trim((string)$v['comprador_nome']) !== '') $campos['nome'] = mb_substr(trim((string)$v['comprador_nome']), 0, 80);
    if (empty($conv['venda_id'])) $campos['venda_id'] = $vendaId;
    if ($campos) ouvidoriaSalvarConversa($tel, $campos);

    $r = enviarMensagemManualOuvidoria($tel, $texto, $usuarioId);
    if (!$r['ok']) return $r;
    $u = buscarUsuario($usuarioId);
    // Notificações anexadas (foto/PDF), uma por vez, logo depois do texto.
    $anexosOk = 0;
    $anexosFalha = [];
    foreach ($anexos as $a) {
        $ra = enviarAnexoManualOuvidoria($tel, $a['base64'], $a['nome'], '', $usuarioId);
        if ($ra['ok']) $anexosOk++; else $anexosFalha[] = $a['nome'] . ' (' . ($ra['erro'] ?? 'falhou') . ')';
    }

    // 28/12/2026 ("depois cliente aceitar agente marca como resolvido"): o aviso
    // deixa a multa registrada como 🔴 Em aberto até alguém marcar a resposta.
    // Pela consulta rápida (sem multa ainda): reaproveita a multa aberta da mesma
    // placa/data, senão registra uma nova.
    $nota = date('d/m/Y H:i') . ': 💬 condutor avisado pela Ouvidoria' . ($anexosOk ? " ({$anexosOk} notificação(ões) anexada(s))" : '') . ' — aguardando resposta.';
    $db = getDB();
    try {
        if (!$multaId && $placa !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $data)) {
            $st = $db->prepare("SELECT id FROM multas WHERE placa = ? AND data_infracao = ? AND status IN ('aberta','recurso') ORDER BY id DESC LIMIT 1");
            $st->execute([multasNormalizarPlaca($placa), $data]);
            $multaId = (int)$st->fetchColumn() ?: multasRegistrar(['placa' => $placa, 'data_infracao' => $data], $usuarioId);
        }
        if ($multaId) {
            $db->prepare("UPDATE multas SET observacao = TRIM(COALESCE(observacao,'') || char(10) || ?, char(10) || ' '), updated_at = datetime('now','localtime') WHERE id = ?")
                ->execute([$nota, $multaId]);
        }
    } catch (Throwable $e) {
        // A mensagem já saiu; não registrar a multa nunca desfaz o envio.
        $multaId = null;
    }
    auditoriaRegistrar('multa_msg_ouvidoria', $usuarioId, (string)($u['nome'] ?? ''), 'venda', $vendaId,
        'Mensagem pro condutor pela Ouvidoria (' . $tel . ')' . ($multaId ? " — multa #{$multaId}" : '')
        . ($anexos ? " — anexos: {$anexosOk}/" . count($anexos) : '') . ': ' . mb_substr($texto, 0, 300));
    return ['ok' => true, 'telefone' => $tel, 'multa_id' => $multaId, 'anexos_ok' => $anexosOk, 'anexos_falha' => $anexosFalha];
}


/* ---------------------------------------------------------------------------
 * 📄 Notificação da multa lida pela IA (28/12/2026, "aqui surge botão para
 * subir" / "IA ler imagem" — print do app do Detran com 2 multas). Foto ou PDF
 * sobe no "Registrar multa", a IA devolve a lista de multas que achou e preenche
 * o formulário (uma) ou oferece registrar todas. Nunca registra sozinha: quem
 * confere e clica é a pessoa. Arquivo fica em UPLOADS_DIR/multas/ e só abre por
 * admin/ver_notificacao_multa.php (login + perfil).
 * ------------------------------------------------------------------------- */
const MULTAS_NOTIF_MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];
const MULTAS_NOTIF_MAX_BYTES = 15 * 1024 * 1024;

function multasArquivoNotificacaoValido(string $rel): bool {
    return (bool)preg_match('~^multas/[a-f0-9]{32}\.(jpg|png|webp|pdf)$~', $rel) && is_file(UPLOADS_DIR . '/' . $rel);
}

/** Salva o upload ($_FILES['x']). Devolve ['ok', 'arquivo' (relativo), 'mime', 'erro']. */
function multasSalvarNotificacao(array $f): array {
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)($f['tmp_name'] ?? ''))) {
        return ['ok' => false, 'erro' => 'Não recebi o arquivo (escolha uma foto ou PDF de até 15MB).'];
    }
    if ((int)$f['size'] > MULTAS_NOTIF_MAX_BYTES) return ['ok' => false, 'erro' => 'Arquivo maior que 15MB.'];
    $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file((string)$f['tmp_name']);
    if (!isset(MULTAS_NOTIF_MIMES[$mime])) return ['ok' => false, 'erro' => 'Envie foto (JPG/PNG/WEBP) ou PDF.'];
    $dir = UPLOADS_DIR . '/multas';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $rel = 'multas/' . bin2hex(random_bytes(16)) . '.' . MULTAS_NOTIF_MIMES[$mime];
    if (!move_uploaded_file((string)$f['tmp_name'], UPLOADS_DIR . '/' . $rel)) return ['ok' => false, 'erro' => 'Não deu pra salvar o arquivo.'];
    return ['ok' => true, 'arquivo' => $rel, 'mime' => $mime];
}

function multasNotificacaoPrompt(): string {
    return "Esta é uma foto/print ou PDF de notificação ou lista de multas de trânsito do Brasil (Detran, Senatran, PRF, prefeitura). "
        . "Liste TODAS as multas que aparecem. Responda SÓ com JSON, sem texto fora: "
        . "{\"multas\":[{\"data_infracao\":\"AAAA-MM-DD\" ou null,\"hora\":\"HH:MM\" ou null,\"auto_infracao\":\"texto\" ou null,"
        . "\"descricao\":\"infração em poucas palavras\" ou null,\"valor\":número ou null,\"orgao\":\"órgão autuador\" ou null,"
        . "\"placa\":\"ABC1D23\" ou null,\"prazo_indicacao\":\"AAAA-MM-DD\" ou null}]}. "
        . "Regras: nunca invente — campo que não está legível fica null. \"valor\" em reais como número (ex: 130.16). "
        . "\"prazo_indicacao\" só se aparecer a data limite pra indicar o condutor (não confunda com vencimento do boleto). "
        . "Se não for notificação de multa, responda {\"multas\":[]}.";
}

/** IA lê a notificação salva. Devolve ['ok', 'multas' => [...], 'erro']. */
function multasLerNotificacaoIA(string $rel): array {
    if (!multasArquivoNotificacaoValido($rel)) return ['ok' => false, 'erro' => 'Arquivo inválido.', 'multas' => []];
    require_once __DIR__ . '/extracao_documentos.php'; // gemini + fallback GPT pra foto
    $conteudo = (string)file_get_contents(UPLOADS_DIR . '/' . $rel);
    $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->buffer($conteudo);
    $prompt = multasNotificacaoPrompt();
    $resp = '';
    $key = getConfig('gemini_api_key') ?: '';
    if ($key && function_exists('geminiCallComMidia')) {
        $resp = geminiCallComMidia($prompt, $mime, base64_encode($conteudo), $key, getConfig('gemini_model') ?: 'gemini-3.5-flash-lite', 1500, 0.1, 45);
    }
    if ($resp === '' && function_exists('_extrairDocumentoOpenAIImagem')) {
        $resp = _extrairDocumentoOpenAIImagem($prompt, ['mime' => $mime, 'content' => $conteudo]);
    }
    if ($resp === '') return ['ok' => false, 'erro' => 'A IA não respondeu agora — preencha à mão (o arquivo fica salvo junto da multa).', 'multas' => []];
    $limpo = preg_replace('/```(?:json)?/i', '', $resp);
    preg_match('/\{[\s\S]*\}/', $limpo, $mm);
    $dados = json_decode(preg_replace('/,(\s*[}\]])/', '$1', trim($mm[0] ?? '')), true);
    $lista = [];
    foreach ((array)($dados['multas'] ?? []) as $x) {
        if (!is_array($x)) continue;
        $dt = fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4)) ? $v : '';
        $txt = fn($v, $n) => is_scalar($v) ? mb_substr(trim(strip_tags((string)$v)), 0, $n) : '';
        $valor = is_numeric($x['valor'] ?? null) ? round((float)$x['valor'], 2) : null;
        $item = [
            'data_infracao' => $dt($x['data_infracao'] ?? null), 'hora' => preg_match('/^\d{1,2}:\d{2}$/', (string)($x['hora'] ?? '')) ? (string)$x['hora'] : '',
            'auto_infracao' => $txt($x['auto_infracao'] ?? '', 40), 'descricao' => $txt($x['descricao'] ?? '', 200),
            'valor' => $valor !== null && $valor > 0 && $valor < 100000 ? $valor : null, 'orgao' => $txt($x['orgao'] ?? '', 80),
            'placa' => multasNormalizarPlaca($txt($x['placa'] ?? '', 10)), 'prazo_indicacao' => $dt($x['prazo_indicacao'] ?? null),
        ];
        if ($item['data_infracao'] > date('Y-m-d')) $item['data_infracao'] = '';
        if ($item['data_infracao'] || $item['auto_infracao'] || $item['valor'] !== null) $lista[] = $item;
    }
    return ['ok' => true, 'multas' => array_slice($lista, 0, 20), 'erro' => $lista ? '' : 'A IA não achou multa nesse arquivo — confira ou preencha à mão.'];
}
