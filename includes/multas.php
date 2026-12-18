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
    return (int)getDB()->lastInsertId();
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
