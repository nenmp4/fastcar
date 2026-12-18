<?php
/**
 * Departamento de quitação (18/12/2026, mockup aprovado: "departamento de
 * quitação no sistema, usuário entra, tem acesso a todos os contratos de
 * financiamento e procurações" / "quitação só quitação").
 *
 * Lista todo veículo da frota comprado COM financiamento (banco informado,
 * parcela/saldo preenchido ou contrato de financiamento anexado), com o
 * tempo com a Fastcar, o prazo de quitação do contrato de compra, o risco
 * de busca e apreensão (mesma regra da Frota, includes/frota_prazo.php) e
 * quais documentos já estão no sistema. Tela: admin/quitacao.php.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/frota_prazo.php';

function qtMoeda(float $v): string { return 'R$ ' . number_format($v, 2, ',', '.'); }

/** Documentos que o departamento acompanha, na ordem da tela. */
const QUITACAO_DOCUMENTOS = [
    'contrato_financiamento' => 'Contrato de financiamento',
    'procuracao'             => 'Procuração',
    'contrato_compra'        => 'Contrato de compra (Fastcar)',
    'crlv'                   => 'CRLV',
    'cnh'                    => 'CNH/RG do vendedor',
    'comprovante_endereco'   => 'Comprovante de endereço do vendedor',
    'boleto_quitacao'        => 'Boleto de quitação',
    'termo_quitacao'         => 'Termo/comprovante de quitação',
];

/** Tipos que o departamento pode anexar pela própria tela. */
const QUITACAO_DOCUMENTOS_UPLOAD = ['contrato_financiamento', 'procuracao', 'boleto_quitacao', 'termo_quitacao'];

const QUITACAO_FILTROS = [
    'abertos'       => 'Financiamentos em aberto',
    'risco'         => '🚨 Risco alto',
    'prazo'         => '⏰ Prazo vencendo',
    'sem_contrato'  => '📄 Sem contrato de financiamento',
    'sem_procuracao'=> '✍️ Sem procuração',
    'quitados'      => '✅ Quitados',
    'busca'         => '🚨 Sofreu busca e apreensão',
    'todos'         => 'Todos',
];

/**
 * Todos os veículos com financiamento, já calculados. Volume pequeno
 * (centenas), então o filtro de situação é feito em PHP em cima disto.
 */
function quitacaoListarVeiculos(): array {
    $docTem = fn(string $tipo) => "(SELECT d.id FROM oportunidade_documentos d WHERE d.oportunidade_id = o.id AND d.tipo = '{$tipo}'
        AND (COALESCE(d.arquivo_url,'') != '' OR COALESCE(d.drive_file_id,'') != '') LIMIT 1)";
    $rows = getDB()->query("
        SELECT o.id, o.veiculo_marca, o.veiculo_modelo, o.veiculo_ano, o.veiculo_placa, o.veiculo_renavam, o.veiculo_chassi,
               o.banco_financiamento, o.contrato_financiamento_numero, o.saldo_financiamento_atual, o.valor_parcela,
               o.parcelas_restantes, o.parcelas_atraso, o.prazo_quitacao_meses, o.data_entrega_posse, o.data_compra,
               o.financiamento_quitado, o.financiamento_quitado_em, o.valor_quitacao, o.busca_apreensao_em,
               c.id AS cliente_id, c.nome AS cliente_nome, c.telefone AS cliente_telefone, c.cpf AS cliente_cpf,
               ctr.assinado_em AS compra_assinada_em,
               " . FROTA_PRAZO_DIAS_EXPR . " AS dias,
               {$docTem('contrato_financiamento')} AS doc_contrato_fin,
               {$docTem('procuracao')} AS doc_procuracao,
               {$docTem('termo_quitacao')} AS doc_termo,
               (SELECT v.comprador_nome FROM vendas v WHERE v.oportunidade_id = o.id AND v.etapa = 'vendido' ORDER BY v.id DESC LIMIT 1) AS comprador_nome
        FROM oportunidades o
        JOIN clientes c ON c.id = o.cliente_id
        " . FROTA_PRAZO_JOIN_CONTRATO . "
        WHERE o.etapa = 'fechado'
          AND COALESCE(o.sem_compra, 0) = 0
          AND COALESCE(o.oculto_estoque_motivo, '') NOT LIKE 'Cadastro duplicado%'
          AND (TRIM(COALESCE(o.banco_financiamento, '')) != '' OR COALESCE(o.valor_parcela, 0) > 0
               OR COALESCE(o.saldo_financiamento_atual, 0) > 0 OR o.financiamento_quitado = 1
               OR EXISTS (SELECT 1 FROM oportunidade_documentos d WHERE d.oportunidade_id = o.id AND d.tipo = 'contrato_financiamento'
                          AND (COALESCE(d.arquivo_url,'') != '' OR COALESCE(d.drive_file_id,'') != '')))
        ORDER BY o.id DESC
    ")->fetchAll();
    foreach ($rows as &$r) quitacaoCalcular($r);
    unset($r);
    return $rows;
}

/** Acrescenta à linha: dias, prazo final, situação (código + rótulo), risco. */
function quitacaoCalcular(array &$r): void {
    $r['dias'] = (int)$r['dias'];
    $quitado = (int)$r['financiamento_quitado'] === 1;
    $busca = !empty($r['busca_apreensao_em']);
    $r['risco'] = !$quitado && !$busca && frotaPrazoEhRisco($r['dias'], $r['veiculo_ano']);

    // Prazo de quitação: N meses a partir da entrega da posse (senão assinatura
    // do contrato de compra, senão data da compra) — mesma referência da
    // resposta automática da Ouvidoria. Sem prazo/data nunca chuta.
    $r['prazo_ate'] = null;
    $base = substr((string)($r['data_entrega_posse'] ?: $r['compra_assinada_em'] ?: $r['data_compra']), 0, 10);
    $meses = (int)$r['prazo_quitacao_meses'];
    if ($meses > 0 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $base)) {
        $r['prazo_ate'] = date('Y-m-d', strtotime($base . " +{$meses} months"));
    }
    $r['dias_prazo'] = $r['prazo_ate'] ? (int)floor((strtotime($r['prazo_ate']) - strtotime(date('Y-m-d'))) / 86400) : null;

    if ($quitado) {
        $r['situacao'] = 'quitado';
        $r['situacao_rotulo'] = '✅ Quitado';
    } elseif ($busca) {
        $r['situacao'] = 'busca';
        $r['situacao_rotulo'] = '🚨 Busca e apreensão';
    } elseif ($r['dias_prazo'] !== null && $r['dias_prazo'] < 0) {
        $r['situacao'] = 'vencido';
        $r['situacao_rotulo'] = '⏰ Prazo vencido';
    } elseif ($r['dias_prazo'] !== null && $r['dias_prazo'] <= 30) {
        $r['situacao'] = 'vencendo';
        $r['situacao_rotulo'] = '⏰ Vence em ' . $r['dias_prazo'] . ' dia(s)';
    } elseif ($r['risco']) {
        $r['situacao'] = 'risco';
        $r['situacao_rotulo'] = '🚨 Risco alto';
    } else {
        $r['situacao'] = 'aberto';
        $r['situacao_rotulo'] = 'Em aberto';
    }
}

/** Aplica o filtro de situação + banco + busca livre em cima da lista. */
function quitacaoFiltrar(array $rows, string $filtro, string $banco = '', string $q = ''): array {
    $q = mb_strtolower(trim($q));
    $qPlaca = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $q));
    return array_values(array_filter($rows, function ($r) use ($filtro, $banco, $q, $qPlaca) {
        $aberto = !in_array($r['situacao'], ['quitado', 'busca'], true);
        $ok = match ($filtro) {
            'risco' => $r['risco'],
            'prazo' => in_array($r['situacao'], ['vencido', 'vencendo'], true),
            'sem_contrato' => $aberto && !$r['doc_contrato_fin'],
            'sem_procuracao' => $aberto && !$r['doc_procuracao'],
            'quitados' => $r['situacao'] === 'quitado',
            'busca' => $r['situacao'] === 'busca',
            'todos' => true,
            default => $aberto,
        };
        if (!$ok) return false;
        if ($banco !== '' && mb_strtolower(trim((string)$r['banco_financiamento'])) !== mb_strtolower($banco)) return false;
        if ($q !== '') {
            $texto = mb_strtolower(implode(' ', [$r['cliente_nome'], $r['cliente_telefone'], $r['cliente_cpf'], $r['veiculo_marca'],
                $r['veiculo_modelo'], $r['banco_financiamento'], $r['contrato_financiamento_numero'], $r['comprador_nome']]));
            $placa = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$r['veiculo_placa']));
            if (!str_contains($texto, $q) && !($qPlaca !== '' && str_contains($placa, $qPlaca))) return false;
        }
        return true;
    }));
}

/** Números dos cards do topo. */
function quitacaoResumo(array $rows): array {
    $abertos = array_filter($rows, fn($r) => !in_array($r['situacao'], ['quitado', 'busca'], true));
    $mesAtual = date('Y-m');
    return [
        'abertos' => count($abertos),
        'saldo_aberto' => array_sum(array_map(fn($r) => (float)$r['saldo_financiamento_atual'], $abertos)),
        'risco' => count(array_filter($rows, fn($r) => $r['risco'])),
        'prazo' => count(array_filter($rows, fn($r) => in_array($r['situacao'], ['vencido', 'vencendo'], true))),
        'sem_contrato' => count(array_filter($abertos, fn($r) => !$r['doc_contrato_fin'])),
        'sem_procuracao' => count(array_filter($abertos, fn($r) => !$r['doc_procuracao'])),
        'quitados_mes' => count(array_filter($rows, fn($r) => $r['situacao'] === 'quitado'
            && substr((string)$r['financiamento_quitado_em'], 0, 7) === $mesAtual)),
    ];
}

/** Um veículo da lista (ou null se não é financiado / não existe). */
function quitacaoBuscarVeiculo(int $oportunidadeId): ?array {
    foreach (quitacaoListarVeiculos() as $r) {
        if ((int)$r['id'] === $oportunidadeId) return $r;
    }
    return null;
}

/** Documentos do veículo por tipo (linha de oportunidade_documentos ou null). */
function quitacaoDocumentosVeiculo(int $oportunidadeId): array {
    $st = getDB()->prepare("SELECT * FROM oportunidade_documentos WHERE oportunidade_id = ?
        AND (COALESCE(arquivo_url,'') != '' OR COALESCE(drive_file_id,'') != '')");
    $st->execute([$oportunidadeId]);
    $porTipo = [];
    foreach ($st->fetchAll() as $d) $porTipo[$d['tipo']] = $d;
    $out = [];
    foreach (QUITACAO_DOCUMENTOS as $tipo => $rotulo) $out[$tipo] = ['rotulo' => $rotulo, 'doc' => $porTipo[$tipo] ?? null];
    return $out;
}

/** Bancos distintos (filtro da tela). */
function quitacaoBancos(array $rows): array {
    $b = [];
    foreach ($rows as $r) {
        $n = trim((string)$r['banco_financiamento']);
        if ($n !== '') $b[mb_strtolower($n)] = $n;
    }
    natcasesort($b);
    return array_values($b);
}
