<?php
/**
 * Migração de colunas novas em banco já existente — install/schema.sql só
 * roda inteiro na 1ª conexão (banco não existe ainda); depois disso, uma
 * coluna nova adicionada ao schema.sql precisa ser aplicada aqui também
 * pra bater com um banco já em produção. Idempotente: rodar de novo não dá
 * erro, só pula o que já existe.
 *
 * Uso (CLI, na raiz do projeto):
 *   php install/migrar.php
 *
 * Toda vez que uma coluna nova entrar no schema.sql, adiciona a mesma
 * ALTER TABLE aqui na lista $migracoes — não deixa o schema.sql e o banco
 * real divergirem silenciosamente.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die("Este script só roda via linha de comando (CLI).\n");
}

require_once __DIR__ . '/../includes/db.php';

$db = getDB();

/** Checa se uma coluna existe numa tabela (pra migração condicional, ex: RENAME COLUMN). */
function colunaExiste(PDO $db, string $tabela, string $coluna): bool {
    foreach ($db->query("PRAGMA table_info({$tabela})")->fetchAll() as $col) {
        if ($col['name'] === $coluna) return true;
    }
    return false;
}

// 15/09/2026 — módulo de vendas ("você colocar galera para fazer o fluxo e
// fechar pontas soltas"). Tabelas NOVAS (não coluna em tabela existente)
// não entram no loop de ALTER TABLE abaixo — CREATE TABLE IF NOT EXISTS é
// idempotente por si só, mas só roda de verdade num banco já existente se
// chamado explicitamente aqui: criarSchema() (includes/db.php) só roda o
// schema.sql inteiro na 1ª conexão de um banco que ainda não existe, então
// um banco de produção já criado antes de hoje nunca veria `vendas`/
// `venda_historico` sem isso. Texto idêntico ao de install/schema.sql —
// se um dia divergir, o schema.sql é a fonte de verdade.
$tabelasVendas = "
    CREATE TABLE IF NOT EXISTS vendas (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        oportunidade_id INTEGER NOT NULL REFERENCES oportunidades(id),
        etapa TEXT NOT NULL DEFAULT 'negociacao'
            CHECK (etapa IN ('negociacao', 'contrato_enviado', 'vendido', 'cancelada')),
        responsavel_id INTEGER REFERENCES usuarios(id),
        proxima_acao TEXT DEFAULT '',
        proxima_acao_em DATETIME,
        motivo_cancelamento TEXT DEFAULT '',
        comprador_nome TEXT DEFAULT '',
        comprador_nacionalidade TEXT DEFAULT 'brasileiro(a)',
        comprador_estado_civil TEXT DEFAULT '',
        comprador_profissao TEXT DEFAULT '',
        comprador_rg TEXT DEFAULT '',
        comprador_cpf TEXT DEFAULT '',
        comprador_cnh TEXT DEFAULT '',
        comprador_endereco TEXT DEFAULT '',
        comprador_telefone TEXT DEFAULT '',
        comprador_email TEXT DEFAULT '',
        km_entrega INTEGER,
        preco_venda REAL,
        valor_pago_contratacao REAL,
        forma_pagamento TEXT DEFAULT '',
        saldo_preco_devido REAL,
        prazo_quitacao_meses INTEGER DEFAULT 24,
        data_limite_quitacao DATE,
        prestacao_contas_texto TEXT DEFAULT '',
        seguro_texto TEXT DEFAULT '',
        ipva_responsavel_texto TEXT DEFAULT '',
        multas_texto TEXT DEFAULT 'COMPRADOR, na extensão legal aplicável',
        rastreador_texto TEXT DEFAULT '',
        prazo_transferencia_dias INTEGER,
        penalidade_atraso_texto TEXT DEFAULT '',
        data_venda DATE,
        created_at DATETIME DEFAULT (datetime('now','localtime')),
        updated_at DATETIME DEFAULT (datetime('now','localtime'))
    );
    CREATE INDEX IF NOT EXISTS idx_vendas_oportunidade ON vendas(oportunidade_id);
    CREATE INDEX IF NOT EXISTS idx_vendas_etapa ON vendas(etapa);
    CREATE INDEX IF NOT EXISTS idx_vendas_proxima_acao ON vendas(proxima_acao_em);
    CREATE UNIQUE INDEX IF NOT EXISTS idx_vendas_ativa_por_veiculo
        ON vendas(oportunidade_id) WHERE etapa IN ('negociacao', 'contrato_enviado');

    CREATE TABLE IF NOT EXISTS venda_historico (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        venda_id INTEGER NOT NULL REFERENCES vendas(id),
        etapa_anterior TEXT DEFAULT '',
        etapa_nova TEXT NOT NULL,
        responsavel_id INTEGER REFERENCES usuarios(id),
        observacao TEXT DEFAULT '',
        created_at DATETIME DEFAULT (datetime('now','localtime'))
    );
    CREATE INDEX IF NOT EXISTS idx_venda_historico_venda ON venda_historico(venda_id);
";
try {
    $db->exec($tabelasVendas);
    echo "✅ vendas/venda_historico: tabelas ok\n";
} catch (Throwable $e) {
    echo "❌ vendas/venda_historico: {$e->getMessage()}\n";
}

$migracoes = [
    // 09/2026 — testemunhas do contrato-mestre de compra
    'oportunidades.testemunha1_nome' => "ALTER TABLE oportunidades ADD COLUMN testemunha1_nome TEXT DEFAULT ''",
    'oportunidades.testemunha1_cpf'  => "ALTER TABLE oportunidades ADD COLUMN testemunha1_cpf TEXT DEFAULT ''",
    'oportunidades.testemunha2_nome' => "ALTER TABLE oportunidades ADD COLUMN testemunha2_nome TEXT DEFAULT ''",
    'oportunidades.testemunha2_cpf'  => "ALTER TABLE oportunidades ADD COLUMN testemunha2_cpf TEXT DEFAULT ''",

    // 09/2026 — qualificação por IA mais completa (urgência, temperatura do
    // lead, confirmação de ligação, e o contador de turnos sem avanço que
    // decide quando escalar pro consultor humano)
    'oportunidades.urgencia'                  => "ALTER TABLE oportunidades ADD COLUMN urgencia TEXT DEFAULT ''",
    'oportunidades.temperatura_lead'          => "ALTER TABLE oportunidades ADD COLUMN temperatura_lead TEXT DEFAULT ''",
    'oportunidades.aceita_ligacao_consultor'  => "ALTER TABLE oportunidades ADD COLUMN aceita_ligacao_consultor INTEGER",
    'whatsapp_sessoes.turnos_sem_avanco'      => "ALTER TABLE whatsapp_sessoes ADD COLUMN turnos_sem_avanco INTEGER DEFAULT 0",

    // 13/09/2026 — dá pra visualizar o PDF do contrato no próprio sistema
    // (admin/ver_contrato.php) desde a geração, não só depois de assinado
    'contratos.arquivo_url' => "ALTER TABLE contratos ADD COLUMN arquivo_url TEXT DEFAULT ''",

    // 13/09/2026 — wizard de documentos com extração por IA
    // (public/documentos.php, includes/extracao_documentos.php)
    'oportunidade_documentos.dados_confirmados' => "ALTER TABLE oportunidade_documentos ADD COLUMN dados_confirmados INTEGER DEFAULT 0",
    'oportunidades.documentos_confirmados_em'   => "ALTER TABLE oportunidades ADD COLUMN documentos_confirmados_em DATETIME",

    // 13/09/2026 — data real de assinatura do contrato, pro detalhe do
    // cliente mostrar "que dia ele assina contrato"
    'contratos.assinado_em' => "ALTER TABLE contratos ADD COLUMN assinado_em DATETIME",

    // 14/09/2026 — e-mail do cliente, faltava na 1ª etapa do wizard de
    // documentos (pedido direto do José/Jean, "faltou esse dado")
    'clientes.email' => "ALTER TABLE clientes ADD COLUMN email TEXT DEFAULT ''",

    // 15/09/2026 — módulo de vendas: contratos.venda_id desambigua qual
    // negociação de revenda gerou o contrato quando tipo='venda' (NULL pra
    // contrato de compra) — coluna nova numa tabela já existente
    // (`contratos`), as tabelas `vendas`/`venda_historico` em si já foram
    // criadas acima.
    'contratos.venda_id' => "ALTER TABLE contratos ADD COLUMN venda_id INTEGER REFERENCES vendas(id)",

    // 15/09/2026 — mídia recebida no WhatsApp (áudio/imagem/vídeo) agora é
    // salva de verdade (Drive/local), não só descrita em texto pelo Gemini
    // e descartada — achado real: "mídia não estou visualizado".
    'whatsapp_mensagens.drive_file_id' => "ALTER TABLE whatsapp_mensagens ADD COLUMN drive_file_id TEXT DEFAULT ''",
    'whatsapp_mensagens.status_entrega' => "ALTER TABLE whatsapp_mensagens ADD COLUMN status_entrega TEXT DEFAULT ''",
    'whatsapp_mensagens.apagada_em' => "ALTER TABLE whatsapp_mensagens ADD COLUMN apagada_em DATETIME",

    // 16/09/2026 — nome/foto de perfil do WhatsApp cacheados no cliente
    // ("puxa foto do zap e nome"), via zapiBuscarContato()
    'clientes.foto_perfil_url' => "ALTER TABLE clientes ADD COLUMN foto_perfil_url TEXT DEFAULT NULL",

    // 16/09/2026 — tela de pendências pós-venda (regra #8 do CLAUDE.md),
    // achado real: cliente reclamando de financiamento não quitado de um
    // carro JÁ vendido pra Fastcar, tratado por engano como lead novo
    'oportunidade_pendencias_pos_venda.responsavel_id' => "ALTER TABLE oportunidade_pendencias_pos_venda ADD COLUMN responsavel_id INTEGER REFERENCES usuarios(id)",

    // 17/09/2026 — prazo pra quitar o financiamento vira negociável por
    // oportunidade (normal 12-18 meses, nunca mais que 24) em vez de fixo
    // em 24 meses direto nas cláusulas do contrato-mestre de compra
    'oportunidades.prazo_quitacao_meses' => "ALTER TABLE oportunidades ADD COLUMN prazo_quitacao_meses INTEGER",

    // 19/09/2026 — "ter botão veiculo quitado": flag manual de que o
    // financiamento do banco que a Fastcar assumiu na compra já foi
    // quitado de verdade — separado de oportunidades.etapa='fechado'
    // (que só marca o NEGÓCIO de compra concluído) e separado também de
    // oportunidade_pendencias_pos_venda (genérico pra qualquer pendência
    // pós-venda; este aqui é um flag simples e específico, pensado só pra
    // alimentar/desligar o alerta de "perto de negociar financiamento"
    // em admin/veiculos.php, um clique só, sem precisar abrir formulário).
    'oportunidades.financiamento_quitado' => "ALTER TABLE oportunidades ADD COLUMN financiamento_quitado INTEGER NOT NULL DEFAULT 0",
    'oportunidades.financiamento_quitado_em' => "ALTER TABLE oportunidades ADD COLUMN financiamento_quitado_em DATETIME",
    // 19/11/2026 — "🚨 Sofreu busca e apreensão" na Frota (data real em que o
    // banco tomou o carro), pra medir em quantos meses o banco age por ano de carro.
    'oportunidades.busca_apreensao_em' => "ALTER TABLE oportunidades ADD COLUMN busca_apreensao_em DATE",
    'oportunidades.busca_apreensao_obs' => "ALTER TABLE oportunidades ADD COLUMN busca_apreensao_obs TEXT DEFAULT ''",
    // 28/12/2026 — km e opcionais mostrados no catálogo/link público do veículo
    'oportunidades.revenda_km' => "ALTER TABLE oportunidades ADD COLUMN revenda_km INTEGER",
    'oportunidades.revenda_opcionais' => "ALTER TABLE oportunidades ADD COLUMN revenda_opcionais TEXT DEFAULT ''",

    // 19/09/2026 — "espelhar compra" no módulo de vendas: link de
    // documentos do comprador (mesmo mecanismo de
    // oportunidades.documentos_token) e temperatura do lead comprador
    // (mesmo conceito de oportunidades.temperatura_lead, "crm tem tá
    // preechido igual na compra lead quente frio e mornos").
    'vendas.documentos_token' => "ALTER TABLE vendas ADD COLUMN documentos_token TEXT",
    'vendas.temperatura_lead' => "ALTER TABLE vendas ADD COLUMN temperatura_lead TEXT DEFAULT ''",

    // 19/09/2026, "sistema registrar campanhas de vendas também" — mesma
    // atribuição de clique em anúncio já usada em oportunidades
    // (canal_origem/campanha_origem/anuncio_origem), portada pra vendas.
    'vendas.canal_origem' => "ALTER TABLE vendas ADD COLUMN canal_origem TEXT DEFAULT ''",
    'vendas.campanha_origem' => "ALTER TABLE vendas ADD COLUMN campanha_origem TEXT DEFAULT ''",
    'vendas.anuncio_origem' => "ALTER TABLE vendas ADD COLUMN anuncio_origem TEXT DEFAULT ''",

    // 19/09/2026, wizard de documentos do comprador ("segue mesmo rito do
    // compras") — mesmo mecanismo de oportunidades.documentos_confirmados_em.
    'vendas.documentos_confirmados_em' => "ALTER TABLE vendas ADD COLUMN documentos_confirmados_em DATETIME",

    // 22/09/2026, "coloca opção para marca faltou redistribuir leads que
    // fatou" — marca o consultor ausente HOJE (data, some sozinho no dia
    // seguinte por comparação, sem precisar desmarcar manualmente).
    'usuarios.faltou_em' => "ALTER TABLE usuarios ADD COLUMN faltou_em DATE DEFAULT NULL",
    'usuarios.acesso_liberado_ate' => "ALTER TABLE usuarios ADD COLUMN acesso_liberado_ate DATETIME DEFAULT NULL",
    // 04/11/2026, "coloque no usuarios de consultores opção para eles realizarem também avaliação".
    'usuarios.pode_avaliar' => "ALTER TABLE usuarios ADD COLUMN pode_avaliar INTEGER NOT NULL DEFAULT 0",

    // 22/09/2026, "campo de preencher - debitos do veilucos como ipva
    // linciamento e multoas" — 3 campos numéricos separados no card
    // "Dados do veículo" da oportunidade de compra, sem DEFAULT de
    // propósito (regra #3, nunca chutado).
    // 04/11/2026 — relatório de lucro por veículo: valor pago pra quitar o
    // financiamento junto ao banco (custo), digitado à mão no relatório.
    'oportunidades.valor_quitacao' => "ALTER TABLE oportunidades ADD COLUMN valor_quitacao REAL",
    'oportunidades.debito_ipva' => "ALTER TABLE oportunidades ADD COLUMN debito_ipva REAL",
    'oportunidades.debito_licenciamento' => "ALTER TABLE oportunidades ADD COLUMN debito_licenciamento REAL",
    'oportunidades.debito_multas' => "ALTER TABLE oportunidades ADD COLUMN debito_multas REAL",

    // 28/09/2026 — a IA de qualificação passou a perguntar multa/IPVA/
    // licenciamento pelo WhatsApp; os 3 valores numéricos acima cobrem o
    // valor aproximado, mas "há quanto tempo está atrasado"/contexto
    // qualitativo não cabe em número — texto livre à parte.
    'oportunidades.debitos_veiculo_obs' => "ALTER TABLE oportunidades ADD COLUMN debitos_veiculo_obs TEXT DEFAULT ''",
    'oportunidades.debitos_existem' => "ALTER TABLE oportunidades ADD COLUMN debitos_existem INTEGER",
    'oportunidades.debitos_referencias' => "ALTER TABLE oportunidades ADD COLUMN debitos_referencias TEXT DEFAULT ''",
    'oportunidades.autoriza_uso_imagem' => "ALTER TABLE oportunidades ADD COLUMN autoriza_uso_imagem INTEGER", // 27/10/2026 — NULL = não perguntado, 1 sim, 0 não

    // 28/09/2026, "preciso de um filtro para separar se carro moto
    // caminhão ou outros" (funil de compra) — sempre escolhido
    // manualmente pelo consultor, sem DEFAULT de propósito (regra #3,
    // nunca chutado a partir de marca/modelo).
    'oportunidades.tipo_veiculo' => "ALTER TABLE oportunidades ADD COLUMN tipo_veiculo TEXT",

    // 24/10/2026, "ocultar todos carros no estoque que vieram migrados do
    // ZapSign — esses carros já foram vendidos" — tira do 🚘 Estoque, da
    // vitrine, da IA de vendas e do link público, sem apagar nada.
    'oportunidades.oculto_estoque' => "ALTER TABLE oportunidades ADD COLUMN oculto_estoque INTEGER NOT NULL DEFAULT 0",
    'oportunidades.oculto_estoque_motivo' => "ALTER TABLE oportunidades ADD COLUMN oculto_estoque_motivo TEXT DEFAULT ''",

    // 22/09/2026, "está aparecendo mesma oportunidade para outros
    // consultores" / "da para corrigir que duplicou" — trava a fila
    // (equalizarFilaLeads/redistribuirFilaLeads/marcarConsultorFaltou)
    // contra reatribuir em silêncio uma oportunidade cujo cliente já
    // recebeu o nome+WhatsApp do consultor anterior. Ver includes/fila_leads.php.
    'oportunidades.consultor_tel_enviado_em' => "ALTER TABLE oportunidades ADD COLUMN consultor_tel_enviado_em DATETIME",

    // 22/09/2026, "vamos preencher tudo... oportunidade para consultor ter
    // poder negociação" — resumo automático da Consulta Simples ZapCar
    // (situação/recall/sinistro/leilão/restrições/proprietário/débitos),
    // gravado sozinho toda vez que uma consulta conclui — ver
    // includes/zapcar.php::zapcarAplicarNaOportunidade().
    'oportunidades.zapcar_resumo_texto' => "ALTER TABLE oportunidades ADD COLUMN zapcar_resumo_texto TEXT DEFAULT ''",
    'oportunidades.zapcar_consultado_em' => "ALTER TABLE oportunidades ADD COLUMN zapcar_consultado_em DATETIME",

    // 30/09/2026, "coloca status entregue no email, entregue no whatsapp" —
    // status de entrega do aviso de assinatura de contrato
    // (notificarAssinaturaContrato(), includes/contratos.php), por canal.
    // NULL = nunca confirmado entregue nesse canal (nem tentou, ou tentou e
    // falhou); preenchido = pelo menos 1 envio confirmado com sucesso nesse
    // canal, nunca sobrescrito com NULL de volta.
    'contratos.aviso_whatsapp_enviado_em' => "ALTER TABLE contratos ADD COLUMN aviso_whatsapp_enviado_em DATETIME",
    'contratos.aviso_email_enviado_em' => "ALTER TABLE contratos ADD COLUMN aviso_email_enviado_em DATETIME",

    // 30/09/2026, "status contrato entregue no email - ou falha email não
    // existe ou erro api" — status do e-mail complementar mandado na
    // GERAÇÃO do contrato (diferente de aviso_email_enviado_em acima, que
    // é do aviso de ASSINATURA confirmada). SQLite não valida CHECK em
    // ALTER TABLE ADD COLUMN da mesma forma que no CREATE — a validação
    // real fica a cargo da aplicação (só grava 'entregue'/'sem_email'/'falhou').
    'contratos.envio_email_status' => "ALTER TABLE contratos ADD COLUMN envio_email_status TEXT",
    'contratos.envio_email_em' => "ALTER TABLE contratos ADD COLUMN envio_email_em DATETIME",

    // 02/10/2026 — "todos precisam assinar... bota as duas testemunhas pra
    // assinar": FASTCAR + as 2 testemunhas viram signatários REAIS na
    // ZapSign (não só nome impresso no PDF). Ver zapsignCriarDocumentoEAssinatura().
    'contratos.zapsign_signers_extra_json' => "ALTER TABLE contratos ADD COLUMN zapsign_signers_extra_json TEXT DEFAULT '{}'",
];

foreach ($migracoes as $nome => $sql) {
    try {
        $db->exec($sql);
        echo "✅ {$nome}: adicionada\n";
    } catch (Throwable $e) {
        if (str_contains($e->getMessage(), 'duplicate column name')) {
            echo "⏭️  {$nome}: já existia\n";
        } else {
            echo "❌ {$nome}: {$e->getMessage()}\n";
        }
    }
}

try {
    $db->exec("CREATE INDEX IF NOT EXISTS idx_pendencias_oportunidade ON oportunidade_pendencias_pos_venda(oportunidade_id)");
    echo "✅ idx_pendencias_oportunidade: ok\n";
} catch (Throwable $e) {
    echo "❌ idx_pendencias_oportunidade: {$e->getMessage()}\n";
}

// 19/09/2026 — "espelhar compra" no módulo de vendas: documentos que o
// COMPRADOR sobe sozinho no wizard público (public/documentos_venda.php) —
// tabela PRÓPRIA, nunca reaproveita oportunidade_documentos (que é sobre o
// vendedor original). Texto idêntico ao de install/schema.sql.
try {
    $db->exec("
        CREATE TABLE IF NOT EXISTS venda_documentos (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            venda_id INTEGER NOT NULL REFERENCES vendas(id),
            tipo TEXT NOT NULL,
            arquivo_url TEXT DEFAULT '',
            drive_file_id TEXT DEFAULT '',
            obrigatorio INTEGER DEFAULT 1,
            enviado_pelo_cliente INTEGER DEFAULT 0,
            dados_confirmados INTEGER DEFAULT 0,
            created_at DATETIME DEFAULT (datetime('now','localtime')),
            updated_at DATETIME DEFAULT (datetime('now','localtime')),
            UNIQUE(venda_id, tipo)
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_venda_documentos_venda ON venda_documentos(venda_id)");
    $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_vendas_documentos_token ON vendas(documentos_token) WHERE documentos_token IS NOT NULL");
    echo "✅ venda_documentos: tabela + índices ok\n";
} catch (Throwable $e) {
    echo "❌ venda_documentos: {$e->getMessage()}\n";
}

// 17/09/2026 — "vamos deixar opcional o laudo e comprovante de pagamento
// opcional para fechar pasta": comprovante_pagamento/laudo_avaliacao
// deixaram de ser obrigatórios pro checklist de fechamento (regra #7),
// mas linhas de oportunidade_documentos JÁ CRIADAS antes dessa mudança
// (garantirLinhasDocumentosObrigatorios() só roda INSERT OR IGNORE, nunca
// atualiza linha existente) continuariam travando o fechamento com
// obrigatorio=1 do jeito antigo se não forem corrigidas aqui — idempotente,
// só afeta linhas que ainda estejam com o valor antigo.
try {
    $afetadas = $db->exec("
        UPDATE oportunidade_documentos SET obrigatorio = 0
        WHERE tipo IN ('comprovante_pagamento', 'laudo_avaliacao') AND obrigatorio = 1
    ");
    echo ($afetadas > 0 ? "✅" : "⏭️ ") . " oportunidade_documentos (comprovante_pagamento/laudo_avaliacao → opcional): {$afetadas} linha(s)\n";
} catch (Throwable $e) {
    echo "❌ oportunidade_documentos (comprovante_pagamento/laudo_avaliacao → opcional): {$e->getMessage()}\n";
}

// 17/09/2026, achado real: "fechamos cliente mais não mostra tipo negocio
// fechado esse mes" — valor_final/data_compra/fechado_por (colunas do
// bloco 8) existiam desde o schema original mas mudarEtapa()
// (includes/oportunidades.php) nunca as preenchia ao fechar uma
// oportunidade; corrigido no código, mas oportunidade que JÁ tinha
// fechado antes desse fix (ex: cliente Bianca) continua com essas 3
// colunas NULL pra sempre sem esse backfill — nunca apareceria em
// "fechadas/valor fechado este mês" nem na frota (admin/veiculos.php)
// só por causa disso, mesmo sendo um negócio genuinamente fechado.
// Idempotente — só toca oportunidade já 'fechado' com alguma das 3
// colunas ainda vazia; data_compra/fechado_por vêm do histórico (data e
// responsável de quando a etapa virou 'fechado' de verdade), fallback pro
// responsavel_id atual da oportunidade se não achar linha de histórico.
try {
    $afetadas = $db->exec("
        UPDATE oportunidades SET
            valor_final = COALESCE(valor_final, valor_ofertado),
            data_compra = COALESCE(data_compra, (
                SELECT date(h.created_at) FROM oportunidade_historico h
                WHERE h.oportunidade_id = oportunidades.id AND h.etapa_nova = 'fechado'
                ORDER BY h.id DESC LIMIT 1
            )),
            fechado_por = COALESCE(fechado_por, (
                SELECT h.responsavel_id FROM oportunidade_historico h
                WHERE h.oportunidade_id = oportunidades.id AND h.etapa_nova = 'fechado'
                ORDER BY h.id DESC LIMIT 1
            ), responsavel_id)
        WHERE etapa = 'fechado' AND (data_compra IS NULL OR fechado_por IS NULL OR valor_final IS NULL)
    ");
    echo ($afetadas > 0 ? "✅" : "⏭️ ") . " oportunidades (backfill valor_final/data_compra/fechado_por de fechamentos antigos): {$afetadas} linha(s)\n";
} catch (Throwable $e) {
    echo "❌ oportunidades (backfill valor_final/data_compra/fechado_por): {$e->getMessage()}\n";
}

// 13/09/2026 — perfis 'consultor' e 'closer' mesclados (pedido do José): a
// mesma pessoa atende (bloco 5) e negocia/fecha (bloco 6). Não dá pra tirar
// 'closer' da CHECK sem reconstruir a tabela no SQLite, mas dá pra garantir
// que nenhuma linha existente continue com esse valor — idempotente, rodar
// de novo só afeta 0 linhas depois da 1ª vez.
try {
    $afetadas = $db->exec("UPDATE usuarios SET perfil = 'consultor' WHERE perfil = 'closer'");
    echo ($afetadas > 0 ? "✅" : "⏭️ ") . " usuarios.perfil (closer→consultor): {$afetadas} linha(s) convertida(s)\n";
} catch (Throwable $e) {
    echo "❌ usuarios.perfil (closer→consultor): {$e->getMessage()}\n";
}

// 13/09/2026 — ZapSign substitui a Assinafy (pedido do José/Jean). Renomeia
// as colunas de identificador em vez de só adicionar novas — preserva o
// dado se algum contrato já tivesse sido enviado pra Assinafy antes da
// troca (nunca aconteceu de verdade neste projeto até aqui, ver CLAUDE.md,
// mas não custa não perder o histórico). RENAME COLUMN existe desde SQLite
// 3.25 (2018), bem antes de qualquer PHP/SQLite que rode este projeto.
foreach ([['assinafy_doc_id', 'zapsign_doc_token'], ['assinafy_signer_id', 'zapsign_signer_token']] as [$antiga, $nova]) {
    if (colunaExiste($db, 'contratos', $nova)) {
        echo "⏭️  contratos.{$nova}: já existia\n";
    } elseif (colunaExiste($db, 'contratos', $antiga)) {
        try {
            $db->exec("ALTER TABLE contratos RENAME COLUMN {$antiga} TO {$nova}");
            echo "✅ contratos.{$nova}: renomeada de {$antiga}\n";
        } catch (Throwable $e) {
            echo "❌ contratos.{$nova}: {$e->getMessage()}\n";
        }
    } else {
        try {
            $db->exec("ALTER TABLE contratos ADD COLUMN {$nova} TEXT DEFAULT ''");
            echo "✅ contratos.{$nova}: adicionada\n";
        } catch (Throwable $e) {
            echo "❌ contratos.{$nova}: {$e->getMessage()}\n";
        }
    }
}

// 15/09/2026 — WhatsApp Box (admin/whatsapp_inbox.php): "não lida" por
// mensagem, pro badge de conversa pendente. Checa ANTES de adicionar a
// coluna pra só rodar o backfill na 1ª vez: sem isso, um SQLite ALTER TABLE
// ADD COLUMN aplica o DEFAULT 0 em toda linha já existente (mensagem
// antiga viraria "não lida" do nada); e se o backfill rodasse de novo em
// deploys futuros, marcaria como lida uma mensagem de verdade ainda não
// vista (teto de "created_at < agora" pegaria qualquer uma com mais de
// alguns segundos). Rodar só 1x, condicionado à coluna não existir ainda,
// resolve os dois problemas.
if (!colunaExiste($db, 'whatsapp_mensagens', 'lida')) {
    try {
        $db->exec("ALTER TABLE whatsapp_mensagens ADD COLUMN lida INTEGER DEFAULT 0");
        $afetadas = $db->exec("UPDATE whatsapp_mensagens SET lida = 1 WHERE direcao = 'in'");
        echo "✅ whatsapp_mensagens.lida: adicionada, {$afetadas} mensagem(ns) antiga(s) marcada(s) como já lida(s)\n";
    } catch (Throwable $e) {
        echo "❌ whatsapp_mensagens.lida: {$e->getMessage()}\n";
    }
} else {
    echo "⏭️  whatsapp_mensagens.lida: já existia\n";
}

// 15/09/2026 — perfil 'supervisor' novo (pedido José/Jean: "preciso ter
// perfil de supervisão que vai acompanhar tudo que consultores está
// fazendo"). A CHECK de usuarios.perfil precisa aceitar esse valor —
// SQLite não tem ALTER TABLE pra mudar CHECK constraint, só reconstruindo
// a tabela (mesmo caso já documentado no CHECK original: "recriar a CHECK
// sem ele exigiria reconstruir a tabela toda"). Idempotente: só reconstrói
// se a CHECK atual ainda não aceitar 'supervisor' — checa o SQL da própria
// tabela em sqlite_master antes de fazer qualquer coisa.
try {
    $sqlAtual = (string)$db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='usuarios'")->fetchColumn();
    if ($sqlAtual && !str_contains($sqlAtual, "'supervisor'")) {
        $db->exec('BEGIN');
        $db->exec("
            CREATE TABLE usuarios_novo (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                nome TEXT NOT NULL,
                email TEXT UNIQUE,
                whatsapp TEXT DEFAULT '',
                senha_hash TEXT NOT NULL,
                perfil TEXT DEFAULT 'consultor' CHECK (perfil IN ('super_admin','closer','consultor','supervisor')),
                bloqueado INTEGER DEFAULT 0,
                disponivel INTEGER DEFAULT 0,
                plantao_fim_expediente INTEGER DEFAULT 0,
                ultimo_lead_recebido_em DATETIME,
                posicao_fila INTEGER DEFAULT 0,
                created_at DATETIME DEFAULT (datetime('now','localtime'))
            )
        ");
        $db->exec("
            INSERT INTO usuarios_novo (id, nome, email, whatsapp, senha_hash, perfil, bloqueado, disponivel, plantao_fim_expediente, ultimo_lead_recebido_em, posicao_fila, created_at)
            SELECT id, nome, email, whatsapp, senha_hash, perfil, bloqueado, disponivel, plantao_fim_expediente, ultimo_lead_recebido_em, posicao_fila, created_at FROM usuarios
        ");
        $db->exec('DROP TABLE usuarios');
        $db->exec('ALTER TABLE usuarios_novo RENAME TO usuarios');
        $db->exec('COMMIT');
        echo "✅ usuarios.perfil: CHECK reconstruída pra aceitar 'supervisor'\n";
    } else {
        echo "⏭️  usuarios.perfil (CHECK supervisor): já existia\n";
    }
} catch (Throwable $e) {
    try { $db->exec('ROLLBACK'); } catch (Throwable $e2) { /* nada em aberto pra desfazer */ }
    echo "❌ usuarios.perfil (CHECK supervisor): {$e->getMessage()}\n";
}

// 15/09/2026 — a integração de FIPE completa trocou de provedor no meio
// do processo (Parallelum FIPE v2, nunca chegou a ir pro ar → PlacaFIPE,
// depois que o usuário mandou a doc real). Se alguém já tinha salvo um
// token em `fipe_v2_token` (nome antigo) antes da troca, copia pro nome
// novo `placafipe_token` — idempotente, só copia se o destino ainda
// estiver vazio, nunca sobrescreve um token novo já configurado.
try {
    $tokenAntigo = getConfig('fipe_v2_token');
    $tokenNovo = getConfig('placafipe_token');
    if ($tokenAntigo && !$tokenNovo) {
        setConfig('placafipe_token', $tokenAntigo);
        echo "✅ config.placafipe_token: copiado de fipe_v2_token (troca de provedor FIPE)\n";
    } else {
        echo "⏭️  config.placafipe_token: nada a copiar\n";
    }
} catch (Throwable $e) {
    echo "❌ config.placafipe_token: {$e->getMessage()}\n";
}

// 17/09/2026 — perfil 'vendedor' novo (módulo de vendas ganhou funil de
// entrada de lead pelo WhatsApp, "igual de compra" — pedido José/Jean).
// Mesma técnica da migração 'supervisor' acima: SQLite não tem ALTER TABLE
// pra CHECK constraint, só reconstruindo a tabela. Idempotente — só
// reconstrói se a CHECK atual ainda não aceitar 'vendedor'.
try {
    $sqlAtual = (string)$db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='usuarios'")->fetchColumn();
    if ($sqlAtual && !str_contains($sqlAtual, "'vendedor'")) {
        $db->exec('BEGIN');
        $db->exec("
            CREATE TABLE usuarios_novo (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                nome TEXT NOT NULL,
                email TEXT UNIQUE,
                whatsapp TEXT DEFAULT '',
                senha_hash TEXT NOT NULL,
                perfil TEXT DEFAULT 'consultor' CHECK (perfil IN ('super_admin','closer','consultor','supervisor','vendedor')),
                bloqueado INTEGER DEFAULT 0,
                disponivel INTEGER DEFAULT 0,
                plantao_fim_expediente INTEGER DEFAULT 0,
                ultimo_lead_recebido_em DATETIME,
                posicao_fila INTEGER DEFAULT 0,
                created_at DATETIME DEFAULT (datetime('now','localtime'))
            )
        ");
        $db->exec("
            INSERT INTO usuarios_novo (id, nome, email, whatsapp, senha_hash, perfil, bloqueado, disponivel, plantao_fim_expediente, ultimo_lead_recebido_em, posicao_fila, created_at)
            SELECT id, nome, email, whatsapp, senha_hash, perfil, bloqueado, disponivel, plantao_fim_expediente, ultimo_lead_recebido_em, posicao_fila, created_at FROM usuarios
        ");
        $db->exec('DROP TABLE usuarios');
        $db->exec('ALTER TABLE usuarios_novo RENAME TO usuarios');
        $db->exec('COMMIT');
        echo "✅ usuarios.perfil: CHECK reconstruída pra aceitar 'vendedor'\n";
    } else {
        echo "⏭️  usuarios.perfil (CHECK vendedor): já existia\n";
    }
} catch (Throwable $e) {
    try { $db->exec('ROLLBACK'); } catch (Throwable $e2) { /* nada em aberto pra desfazer */ }
    echo "❌ usuarios.perfil (CHECK vendedor): {$e->getMessage()}\n";
}

// 17/09/2026 — vendas ganhou funil de entrada pelo WhatsApp (lead do
// comprador, "igual de compra"): oportunidade_id precisa virar nullable
// (lead pode chegar antes de saber qual veículo específico quer), etapa
// ganha 'whatsapp'/'qualificacao_ia'/'sem_perfil', e colunas novas de
// qualificação (origem, resumo_ia, veiculo_interesse_texto,
// forma_pagamento_pretendida, urgencia, motivo_perda). SQLite não tem
// ALTER COLUMN pra tirar NOT NULL nem mudar CHECK — reconstrói a tabela,
// mesma técnica de sempre. Idempotente — só reconstrói se a CHECK atual
// ainda não aceitar 'whatsapp' como etapa de venda.
try {
    $sqlAtual = (string)$db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='vendas'")->fetchColumn();
    if ($sqlAtual && !str_contains($sqlAtual, "'whatsapp', 'qualificacao_ia'")) {
        $db->exec('BEGIN');
        $db->exec("
            CREATE TABLE vendas_novo (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                oportunidade_id INTEGER REFERENCES oportunidades(id),
                etapa TEXT NOT NULL DEFAULT 'negociacao'
                    CHECK (etapa IN ('whatsapp', 'qualificacao_ia', 'negociacao', 'contrato_enviado', 'vendido', 'cancelada', 'sem_perfil')),
                origem TEXT NOT NULL DEFAULT 'manual' CHECK (origem IN ('manual', 'whatsapp')),
                responsavel_id INTEGER REFERENCES usuarios(id),
                proxima_acao TEXT DEFAULT '',
                proxima_acao_em DATETIME,
                motivo_cancelamento TEXT DEFAULT '',
                motivo_perda TEXT DEFAULT '',
                resumo_ia TEXT DEFAULT '',
                veiculo_interesse_texto TEXT DEFAULT '',
                forma_pagamento_pretendida TEXT DEFAULT '',
                urgencia TEXT DEFAULT '',
                comprador_nome TEXT DEFAULT '',
                comprador_nacionalidade TEXT DEFAULT 'brasileiro(a)',
                comprador_estado_civil TEXT DEFAULT '',
                comprador_profissao TEXT DEFAULT '',
                comprador_rg TEXT DEFAULT '',
                comprador_cpf TEXT DEFAULT '',
                comprador_cnh TEXT DEFAULT '',
                comprador_endereco TEXT DEFAULT '',
                comprador_telefone TEXT DEFAULT '',
                comprador_email TEXT DEFAULT '',
                km_entrega INTEGER,
                preco_venda REAL,
                valor_pago_contratacao REAL,
                forma_pagamento TEXT DEFAULT '',
                saldo_preco_devido REAL,
                prazo_quitacao_meses INTEGER DEFAULT 24,
                data_limite_quitacao DATE,
                prestacao_contas_texto TEXT DEFAULT '',
                seguro_texto TEXT DEFAULT '',
                ipva_responsavel_texto TEXT DEFAULT '',
                multas_texto TEXT DEFAULT 'COMPRADOR, na extensão legal aplicável',
                rastreador_texto TEXT DEFAULT '',
                prazo_transferencia_dias INTEGER,
                penalidade_atraso_texto TEXT DEFAULT '',
                data_venda DATE,
                created_at DATETIME DEFAULT (datetime('now','localtime')),
                updated_at DATETIME DEFAULT (datetime('now','localtime'))
            )
        ");
        $db->exec("
            INSERT INTO vendas_novo (
                id, oportunidade_id, etapa, responsavel_id, proxima_acao, proxima_acao_em, motivo_cancelamento,
                comprador_nome, comprador_nacionalidade, comprador_estado_civil, comprador_profissao, comprador_rg,
                comprador_cpf, comprador_cnh, comprador_endereco, comprador_telefone, comprador_email,
                km_entrega, preco_venda, valor_pago_contratacao, forma_pagamento, saldo_preco_devido,
                prazo_quitacao_meses, data_limite_quitacao, prestacao_contas_texto, seguro_texto,
                ipva_responsavel_texto, multas_texto, rastreador_texto, prazo_transferencia_dias,
                penalidade_atraso_texto, data_venda, created_at, updated_at
            )
            SELECT
                id, oportunidade_id, etapa, responsavel_id, proxima_acao, proxima_acao_em, motivo_cancelamento,
                comprador_nome, comprador_nacionalidade, comprador_estado_civil, comprador_profissao, comprador_rg,
                comprador_cpf, comprador_cnh, comprador_endereco, comprador_telefone, comprador_email,
                km_entrega, preco_venda, valor_pago_contratacao, forma_pagamento, saldo_preco_devido,
                prazo_quitacao_meses, data_limite_quitacao, prestacao_contas_texto, seguro_texto,
                ipva_responsavel_texto, multas_texto, rastreador_texto, prazo_transferencia_dias,
                penalidade_atraso_texto, data_venda, created_at, updated_at
            FROM vendas
        ");
        $db->exec('DROP TABLE vendas');
        $db->exec('ALTER TABLE vendas_novo RENAME TO vendas');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_vendas_oportunidade ON vendas(oportunidade_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_vendas_etapa ON vendas(etapa)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_vendas_proxima_acao ON vendas(proxima_acao_em)');
        $db->exec("
            CREATE UNIQUE INDEX IF NOT EXISTS idx_vendas_ativa_por_veiculo
                ON vendas(oportunidade_id) WHERE etapa IN ('negociacao', 'contrato_enviado')
        ");
        $db->exec('COMMIT');
        echo "✅ vendas: oportunidade_id agora nullable, etapa aceita whatsapp/qualificacao_ia/sem_perfil, colunas novas de qualificação por IA adicionadas\n";
    } else {
        echo "⏭️  vendas (funil de entrada por WhatsApp): já existia\n";
    }
} catch (Throwable $e) {
    try { $db->exec('ROLLBACK'); } catch (Throwable $e2) { /* nada em aberto pra desfazer */ }
    echo "❌ vendas (funil de entrada por WhatsApp): {$e->getMessage()}\n";
}

// 17/09/2026 — catálogo de fotos/vídeos de veículo da frota pra revenda
// ("ela precisa enviar fotos do veículos - vídeo") + coluna de controle
// pra não reenviar a mesma mídia a cada turno da conversa.
try {
    $db->exec("
        CREATE TABLE IF NOT EXISTS veiculo_midias_revenda (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            oportunidade_id INTEGER NOT NULL REFERENCES oportunidades(id),
            tipo TEXT NOT NULL CHECK (tipo IN ('foto', 'video')),
            mime TEXT NOT NULL DEFAULT '',
            drive_file_id TEXT DEFAULT '',
            arquivo_url TEXT DEFAULT '',
            legenda TEXT DEFAULT '',
            created_at DATETIME DEFAULT (datetime('now','localtime'))
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_veiculo_midias_oportunidade ON veiculo_midias_revenda(oportunidade_id)");
    echo "✅ veiculo_midias_revenda: tabela pronta\n";
} catch (Throwable $e) {
    echo "❌ veiculo_midias_revenda: {$e->getMessage()}\n";
}
if (!colunaExiste($db, 'vendas', 'midia_sugerida_enviada_para')) {
    try {
        $db->exec("ALTER TABLE vendas ADD COLUMN midia_sugerida_enviada_para INTEGER REFERENCES oportunidades(id)");
        echo "✅ vendas.midia_sugerida_enviada_para: adicionada\n";
    } catch (Throwable $e) {
        echo "❌ vendas.midia_sugerida_enviada_para: {$e->getMessage()}\n";
    }
} else {
    echo "⏭️  vendas.midia_sugerida_enviada_para: já existia\n";
}

// 17/09/2026 — perfil 'financeiro' novo (pedido José/Jean: "criar perfil
// gestão financeira") — mesma técnica de reconstrução de tabela das
// migrações 'supervisor'/'vendedor' acima (SQLite não tem ALTER TABLE pra
// CHECK constraint). Idempotente — só reconstrói se a CHECK atual ainda
// não aceitar 'financeiro'.
try {
    $sqlAtual = (string)$db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='usuarios'")->fetchColumn();
    if ($sqlAtual && !str_contains($sqlAtual, "'financeiro'")) {
        $db->exec('BEGIN');
        $db->exec("
            CREATE TABLE usuarios_novo (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                nome TEXT NOT NULL,
                email TEXT UNIQUE,
                whatsapp TEXT DEFAULT '',
                senha_hash TEXT NOT NULL,
                perfil TEXT DEFAULT 'consultor' CHECK (perfil IN ('super_admin','closer','consultor','supervisor','vendedor','financeiro')),
                bloqueado INTEGER DEFAULT 0,
                disponivel INTEGER DEFAULT 0,
                plantao_fim_expediente INTEGER DEFAULT 0,
                ultimo_lead_recebido_em DATETIME,
                posicao_fila INTEGER DEFAULT 0,
                created_at DATETIME DEFAULT (datetime('now','localtime'))
            )
        ");
        $db->exec("
            INSERT INTO usuarios_novo (id, nome, email, whatsapp, senha_hash, perfil, bloqueado, disponivel, plantao_fim_expediente, ultimo_lead_recebido_em, posicao_fila, created_at)
            SELECT id, nome, email, whatsapp, senha_hash, perfil, bloqueado, disponivel, plantao_fim_expediente, ultimo_lead_recebido_em, posicao_fila, created_at FROM usuarios
        ");
        $db->exec('DROP TABLE usuarios');
        $db->exec('ALTER TABLE usuarios_novo RENAME TO usuarios');
        $db->exec('COMMIT');
        echo "✅ usuarios.perfil: CHECK reconstruída pra aceitar 'financeiro'\n";
    } else {
        echo "⏭️  usuarios.perfil (CHECK financeiro): já existia\n";
    }
} catch (Throwable $e) {
    try { $db->exec('ROLLBACK'); } catch (Throwable $e2) { /* nada em aberto pra desfazer */ }
    echo "❌ usuarios.perfil (CHECK financeiro): {$e->getMessage()}\n";
}

// 17/09/2026 — módulo financeiro (portado do JurídicoSaaS, adaptado — ver
// nota grande em install/schema.sql). CREATE TABLE IF NOT EXISTS é
// idempotente por natureza, sem precisar checar antes.
try {
    $db->exec("
        CREATE TABLE IF NOT EXISTS fin_categorias (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nome TEXT NOT NULL,
            tipo TEXT NOT NULL DEFAULT 'despesa' CHECK (tipo IN ('receita','despesa')),
            natureza_sugerida TEXT DEFAULT '',
            icone TEXT DEFAULT '💰',
            grupo_dre TEXT DEFAULT '',
            ativo INTEGER DEFAULT 1,
            created_at DATETIME DEFAULT (datetime('now','localtime'))
        )
    ");
    $db->exec("
        CREATE TABLE IF NOT EXISTS fin_fornecedores (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nome TEXT NOT NULL,
            cnpj_cpf TEXT DEFAULT '',
            contato TEXT DEFAULT '',
            observacoes TEXT DEFAULT '',
            status TEXT DEFAULT 'ativo' CHECK (status IN ('ativo','inativo')),
            created_at DATETIME DEFAULT (datetime('now','localtime')),
            updated_at DATETIME DEFAULT (datetime('now','localtime'))
        )
    ");
    $db->exec("
        CREATE TABLE IF NOT EXISTS fin_colaboradores (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nome TEXT NOT NULL,
            cargo TEXT DEFAULT '',
            tipo_vinculo TEXT DEFAULT 'clt',
            salario_base REAL DEFAULT NULL,
            usuario_id INTEGER DEFAULT NULL REFERENCES usuarios(id),
            status TEXT DEFAULT 'ativo' CHECK (status IN ('ativo','inativo')),
            data_admissao TEXT DEFAULT NULL,
            observacoes TEXT DEFAULT '',
            created_at DATETIME DEFAULT (datetime('now','localtime')),
            updated_at DATETIME DEFAULT (datetime('now','localtime'))
        )
    ");
    $db->exec("
        CREATE TABLE IF NOT EXISTS fin_lancamentos (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tipo TEXT NOT NULL DEFAULT 'despesa' CHECK (tipo IN ('receita','despesa')),
            categoria_id INTEGER DEFAULT NULL REFERENCES fin_categorias(id),
            descricao TEXT NOT NULL,
            valor REAL NOT NULL DEFAULT 0,
            natureza TEXT DEFAULT '',
            data_vencimento TEXT DEFAULT NULL,
            data_pagamento TEXT DEFAULT NULL,
            status TEXT NOT NULL DEFAULT 'pendente' CHECK (status IN ('pendente','pago','atrasado','cancelado')),
            cliente_id INTEGER DEFAULT NULL REFERENCES clientes(id),
            cliente_nome_manual TEXT DEFAULT '',
            oportunidade_id INTEGER DEFAULT NULL REFERENCES oportunidades(id),
            venda_id INTEGER DEFAULT NULL REFERENCES vendas(id),
            parcela_numero INTEGER DEFAULT NULL,
            parcela_total INTEGER DEFAULT NULL,
            funcionario_id INTEGER DEFAULT NULL REFERENCES fin_colaboradores(id),
            fornecedor_id INTEGER DEFAULT NULL REFERENCES fin_fornecedores(id),
            forma_pagamento TEXT DEFAULT '',
            recorrente INTEGER DEFAULT 0,
            recorrencia_intervalo TEXT DEFAULT '',
            recorrencia_origem_id INTEGER DEFAULT NULL,
            drive_file_id TEXT DEFAULT '',
            arquivo_url TEXT DEFAULT '',
            observacoes TEXT DEFAULT '',
            origem TEXT NOT NULL DEFAULT 'manual' CHECK (origem IN ('manual','parcelamento_venda','asaas')),
            asaas_payment_id TEXT DEFAULT NULL,
            asaas_customer_id TEXT DEFAULT NULL,
            created_by INTEGER DEFAULT NULL REFERENCES usuarios(id),
            created_at DATETIME DEFAULT (datetime('now','localtime')),
            updated_at DATETIME DEFAULT (datetime('now','localtime'))
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_venda ON fin_lancamentos(venda_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_oportunidade ON fin_lancamentos(oportunidade_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_status ON fin_lancamentos(status)");
    $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_fin_lancamentos_asaas_payment ON fin_lancamentos(asaas_payment_id) WHERE asaas_payment_id IS NOT NULL");
    $db->exec("
        CREATE TABLE IF NOT EXISTS fin_asaas_clientes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            asaas_id TEXT NOT NULL UNIQUE,
            nome TEXT DEFAULT '',
            cpf_cnpj TEXT DEFAULT '',
            email TEXT DEFAULT '',
            telefone TEXT DEFAULT '',
            cliente_id INTEGER DEFAULT NULL REFERENCES clientes(id),
            venda_id INTEGER DEFAULT NULL REFERENCES vendas(id),
            created_at DATETIME DEFAULT (datetime('now','localtime')),
            updated_at DATETIME DEFAULT (datetime('now','localtime'))
        )
    ");
    echo "✅ módulo financeiro: fin_categorias/fin_fornecedores/fin_colaboradores/fin_lancamentos/fin_asaas_clientes prontas\n";
} catch (Throwable $e) {
    echo "❌ módulo financeiro (tabelas): {$e->getMessage()}\n";
}

// 19/09/2026 — despesa automática ao fechar compra ("sai do caixa quando
// compra veiculo"), pedido direto do usuário pra conciliar negociação com
// financeiro. fin_lancamentos.origem ganhou o valor 'fechamento_compra'
// (finRegistrarDespesaCompraFechada(), includes/financeiro.php, chamada
// de dentro de mudarEtapa() na transição pra 'fechado') — mesma técnica de
// reconstrução de CHECK das migrações de usuarios.perfil acima (SQLite não
// tem ALTER TABLE pra CHECK). Idempotente — só reconstrói se a CHECK atual
// ainda não aceitar 'fechamento_compra'.
try {
    $sqlAtual = (string)$db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='fin_lancamentos'")->fetchColumn();
    if ($sqlAtual && !str_contains($sqlAtual, "'fechamento_compra'")) {
        $db->exec('BEGIN');
        $db->exec("
            CREATE TABLE fin_lancamentos_novo (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tipo TEXT NOT NULL DEFAULT 'despesa' CHECK (tipo IN ('receita','despesa')),
                categoria_id INTEGER DEFAULT NULL REFERENCES fin_categorias(id),
                descricao TEXT NOT NULL,
                valor REAL NOT NULL DEFAULT 0,
                natureza TEXT DEFAULT '',
                data_vencimento TEXT DEFAULT NULL,
                data_pagamento TEXT DEFAULT NULL,
                status TEXT NOT NULL DEFAULT 'pendente' CHECK (status IN ('pendente','pago','atrasado','cancelado')),
                cliente_id INTEGER DEFAULT NULL REFERENCES clientes(id),
                cliente_nome_manual TEXT DEFAULT '',
                oportunidade_id INTEGER DEFAULT NULL REFERENCES oportunidades(id),
                venda_id INTEGER DEFAULT NULL REFERENCES vendas(id),
                parcela_numero INTEGER DEFAULT NULL,
                parcela_total INTEGER DEFAULT NULL,
                funcionario_id INTEGER DEFAULT NULL REFERENCES fin_colaboradores(id),
                fornecedor_id INTEGER DEFAULT NULL REFERENCES fin_fornecedores(id),
                forma_pagamento TEXT DEFAULT '',
                recorrente INTEGER DEFAULT 0,
                recorrencia_intervalo TEXT DEFAULT '',
                recorrencia_origem_id INTEGER DEFAULT NULL,
                drive_file_id TEXT DEFAULT '',
                arquivo_url TEXT DEFAULT '',
                observacoes TEXT DEFAULT '',
                origem TEXT NOT NULL DEFAULT 'manual' CHECK (origem IN ('manual','parcelamento_venda','asaas','fechamento_compra')),
                asaas_payment_id TEXT DEFAULT NULL,
                asaas_customer_id TEXT DEFAULT NULL,
                created_by INTEGER DEFAULT NULL REFERENCES usuarios(id),
                created_at DATETIME DEFAULT (datetime('now','localtime')),
                updated_at DATETIME DEFAULT (datetime('now','localtime'))
            )
        ");
        $db->exec("
            INSERT INTO fin_lancamentos_novo
            SELECT id, tipo, categoria_id, descricao, valor, natureza, data_vencimento, data_pagamento, status,
                   cliente_id, cliente_nome_manual, oportunidade_id, venda_id, parcela_numero, parcela_total,
                   funcionario_id, fornecedor_id, forma_pagamento, recorrente, recorrencia_intervalo, recorrencia_origem_id,
                   drive_file_id, arquivo_url, observacoes, origem, asaas_payment_id, asaas_customer_id, created_by,
                   created_at, updated_at
            FROM fin_lancamentos
        ");
        $db->exec('DROP TABLE fin_lancamentos');
        $db->exec('ALTER TABLE fin_lancamentos_novo RENAME TO fin_lancamentos');
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_venda ON fin_lancamentos(venda_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_oportunidade ON fin_lancamentos(oportunidade_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_status ON fin_lancamentos(status)");
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_fin_lancamentos_asaas_payment ON fin_lancamentos(asaas_payment_id) WHERE asaas_payment_id IS NOT NULL");
        $db->exec('COMMIT');
        echo "✅ fin_lancamentos.origem: CHECK reconstruída pra aceitar 'fechamento_compra'\n";
    } else {
        echo "⏭️  fin_lancamentos.origem (CHECK fechamento_compra): já existia\n";
    }
} catch (Throwable $e) {
    try { $db->exec('ROLLBACK'); } catch (Throwable $e2) { /* nada em aberto pra desfazer */ }
    echo "❌ fin_lancamentos.origem (CHECK fechamento_compra): {$e->getMessage()}\n";
}

// 19/09/2026 — despesa fixa gerada automaticamente todo mês, pedido direto
// ("todas despesas fixas pode lançar todo mês automático").
// fin_lancamentos.origem ganhou o valor 'recorrencia_fixa'
// (finGerarDespesasFixasDoMes(), includes/financeiro.php, chamada por
// cron/lancamentos_fixos.php) — mesma técnica de reconstrução de CHECK da
// migração 'fechamento_compra' logo acima. Idempotente — só reconstrói se
// a CHECK atual ainda não aceitar 'recorrencia_fixa'.
try {
    $sqlAtual = (string)$db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='fin_lancamentos'")->fetchColumn();
    if ($sqlAtual && !str_contains($sqlAtual, "'recorrencia_fixa'")) {
        $db->exec('BEGIN');
        $db->exec("
            CREATE TABLE fin_lancamentos_novo (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tipo TEXT NOT NULL DEFAULT 'despesa' CHECK (tipo IN ('receita','despesa')),
                categoria_id INTEGER DEFAULT NULL REFERENCES fin_categorias(id),
                descricao TEXT NOT NULL,
                valor REAL NOT NULL DEFAULT 0,
                natureza TEXT DEFAULT '',
                data_vencimento TEXT DEFAULT NULL,
                data_pagamento TEXT DEFAULT NULL,
                status TEXT NOT NULL DEFAULT 'pendente' CHECK (status IN ('pendente','pago','atrasado','cancelado')),
                cliente_id INTEGER DEFAULT NULL REFERENCES clientes(id),
                cliente_nome_manual TEXT DEFAULT '',
                oportunidade_id INTEGER DEFAULT NULL REFERENCES oportunidades(id),
                venda_id INTEGER DEFAULT NULL REFERENCES vendas(id),
                parcela_numero INTEGER DEFAULT NULL,
                parcela_total INTEGER DEFAULT NULL,
                funcionario_id INTEGER DEFAULT NULL REFERENCES fin_colaboradores(id),
                fornecedor_id INTEGER DEFAULT NULL REFERENCES fin_fornecedores(id),
                forma_pagamento TEXT DEFAULT '',
                recorrente INTEGER DEFAULT 0,
                recorrencia_intervalo TEXT DEFAULT '',
                recorrencia_origem_id INTEGER DEFAULT NULL,
                drive_file_id TEXT DEFAULT '',
                arquivo_url TEXT DEFAULT '',
                observacoes TEXT DEFAULT '',
                origem TEXT NOT NULL DEFAULT 'manual' CHECK (origem IN ('manual','parcelamento_venda','asaas','fechamento_compra','recorrencia_fixa')),
                asaas_payment_id TEXT DEFAULT NULL,
                asaas_customer_id TEXT DEFAULT NULL,
                created_by INTEGER DEFAULT NULL REFERENCES usuarios(id),
                created_at DATETIME DEFAULT (datetime('now','localtime')),
                updated_at DATETIME DEFAULT (datetime('now','localtime'))
            )
        ");
        $db->exec("
            INSERT INTO fin_lancamentos_novo
            SELECT id, tipo, categoria_id, descricao, valor, natureza, data_vencimento, data_pagamento, status,
                   cliente_id, cliente_nome_manual, oportunidade_id, venda_id, parcela_numero, parcela_total,
                   funcionario_id, fornecedor_id, forma_pagamento, recorrente, recorrencia_intervalo, recorrencia_origem_id,
                   drive_file_id, arquivo_url, observacoes, origem, asaas_payment_id, asaas_customer_id, created_by,
                   created_at, updated_at
            FROM fin_lancamentos
        ");
        $db->exec('DROP TABLE fin_lancamentos');
        $db->exec('ALTER TABLE fin_lancamentos_novo RENAME TO fin_lancamentos');
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_venda ON fin_lancamentos(venda_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_oportunidade ON fin_lancamentos(oportunidade_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_status ON fin_lancamentos(status)");
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_fin_lancamentos_asaas_payment ON fin_lancamentos(asaas_payment_id) WHERE asaas_payment_id IS NOT NULL");
        $db->exec('COMMIT');
        echo "✅ fin_lancamentos.origem: CHECK reconstruída pra aceitar 'recorrencia_fixa'\n";
    } else {
        echo "⏭️  fin_lancamentos.origem (CHECK recorrencia_fixa): já existia\n";
    }
} catch (Throwable $e) {
    try { $db->exec('ROLLBACK'); } catch (Throwable $e2) { /* nada em aberto pra desfazer */ }
    echo "❌ fin_lancamentos.origem (CHECK recorrencia_fixa): {$e->getMessage()}\n";
}

// 23/09/2026 — comissão automática do consultor ao fechar uma COMPRA,
// pedido direto ("fazer lançamentos da comissões do consultores
// automaticos no financeiro"). fin_lancamentos.origem ganhou o valor
// 'comissao_compra' (finRegistrarComissaoCompraFechada(),
// includes/financeiro.php) — mesma técnica de reconstrução de CHECK das
// migrações acima. Idempotente — só reconstrói se a CHECK atual ainda
// não aceitar 'comissao_compra'.
try {
    $sqlAtual = (string)$db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='fin_lancamentos'")->fetchColumn();
    if ($sqlAtual && !str_contains($sqlAtual, "'comissao_compra'")) {
        $db->exec('BEGIN');
        $db->exec("
            CREATE TABLE fin_lancamentos_novo (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tipo TEXT NOT NULL DEFAULT 'despesa' CHECK (tipo IN ('receita','despesa')),
                categoria_id INTEGER DEFAULT NULL REFERENCES fin_categorias(id),
                descricao TEXT NOT NULL,
                valor REAL NOT NULL DEFAULT 0,
                natureza TEXT DEFAULT '',
                data_vencimento TEXT DEFAULT NULL,
                data_pagamento TEXT DEFAULT NULL,
                status TEXT NOT NULL DEFAULT 'pendente' CHECK (status IN ('pendente','pago','atrasado','cancelado')),
                cliente_id INTEGER DEFAULT NULL REFERENCES clientes(id),
                cliente_nome_manual TEXT DEFAULT '',
                oportunidade_id INTEGER DEFAULT NULL REFERENCES oportunidades(id),
                venda_id INTEGER DEFAULT NULL REFERENCES vendas(id),
                parcela_numero INTEGER DEFAULT NULL,
                parcela_total INTEGER DEFAULT NULL,
                funcionario_id INTEGER DEFAULT NULL REFERENCES fin_colaboradores(id),
                fornecedor_id INTEGER DEFAULT NULL REFERENCES fin_fornecedores(id),
                forma_pagamento TEXT DEFAULT '',
                recorrente INTEGER DEFAULT 0,
                recorrencia_intervalo TEXT DEFAULT '',
                recorrencia_origem_id INTEGER DEFAULT NULL,
                drive_file_id TEXT DEFAULT '',
                arquivo_url TEXT DEFAULT '',
                observacoes TEXT DEFAULT '',
                origem TEXT NOT NULL DEFAULT 'manual' CHECK (origem IN ('manual','parcelamento_venda','asaas','fechamento_compra','recorrencia_fixa','comissao_compra')),
                asaas_payment_id TEXT DEFAULT NULL,
                asaas_customer_id TEXT DEFAULT NULL,
                created_by INTEGER DEFAULT NULL REFERENCES usuarios(id),
                created_at DATETIME DEFAULT (datetime('now','localtime')),
                updated_at DATETIME DEFAULT (datetime('now','localtime'))
            )
        ");
        $db->exec("
            INSERT INTO fin_lancamentos_novo
            SELECT id, tipo, categoria_id, descricao, valor, natureza, data_vencimento, data_pagamento, status,
                   cliente_id, cliente_nome_manual, oportunidade_id, venda_id, parcela_numero, parcela_total,
                   funcionario_id, fornecedor_id, forma_pagamento, recorrente, recorrencia_intervalo, recorrencia_origem_id,
                   drive_file_id, arquivo_url, observacoes, origem, asaas_payment_id, asaas_customer_id, created_by,
                   created_at, updated_at
            FROM fin_lancamentos
        ");
        $db->exec('DROP TABLE fin_lancamentos');
        $db->exec('ALTER TABLE fin_lancamentos_novo RENAME TO fin_lancamentos');
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_venda ON fin_lancamentos(venda_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_oportunidade ON fin_lancamentos(oportunidade_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_status ON fin_lancamentos(status)");
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_fin_lancamentos_asaas_payment ON fin_lancamentos(asaas_payment_id) WHERE asaas_payment_id IS NOT NULL");
        $db->exec('COMMIT');
        echo "✅ fin_lancamentos.origem: CHECK reconstruída pra aceitar 'comissao_compra'\n";
    } else {
        echo "⏭️  fin_lancamentos.origem (CHECK comissao_compra): já existia\n";
    }
} catch (Throwable $e) {
    try { $db->exec('ROLLBACK'); } catch (Throwable $e2) { /* nada em aberto pra desfazer */ }
    echo "❌ fin_lancamentos.origem (CHECK comissao_compra): {$e->getMessage()}\n";
}

// 24/09/2026 — comissão automática do vendedor ao fechar uma VENDA
// (revenda), pedido direto ("na venda pagamos 5 por cento do valor da
// entrada"). fin_lancamentos.origem ganhou o valor 'comissao_venda'
// (finRegistrarComissaoVendaFechada(), includes/financeiro.php) — mesma
// técnica de reconstrução de CHECK das migrações acima. Idempotente — só
// reconstrói se a CHECK atual ainda não aceitar 'comissao_venda'.
try {
    $sqlAtual = (string)$db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='fin_lancamentos'")->fetchColumn();
    if ($sqlAtual && !str_contains($sqlAtual, "'comissao_venda'")) {
        $db->exec('BEGIN');
        $db->exec("
            CREATE TABLE fin_lancamentos_novo (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tipo TEXT NOT NULL DEFAULT 'despesa' CHECK (tipo IN ('receita','despesa')),
                categoria_id INTEGER DEFAULT NULL REFERENCES fin_categorias(id),
                descricao TEXT NOT NULL,
                valor REAL NOT NULL DEFAULT 0,
                natureza TEXT DEFAULT '',
                data_vencimento TEXT DEFAULT NULL,
                data_pagamento TEXT DEFAULT NULL,
                status TEXT NOT NULL DEFAULT 'pendente' CHECK (status IN ('pendente','pago','atrasado','cancelado')),
                cliente_id INTEGER DEFAULT NULL REFERENCES clientes(id),
                cliente_nome_manual TEXT DEFAULT '',
                oportunidade_id INTEGER DEFAULT NULL REFERENCES oportunidades(id),
                venda_id INTEGER DEFAULT NULL REFERENCES vendas(id),
                parcela_numero INTEGER DEFAULT NULL,
                parcela_total INTEGER DEFAULT NULL,
                funcionario_id INTEGER DEFAULT NULL REFERENCES fin_colaboradores(id),
                fornecedor_id INTEGER DEFAULT NULL REFERENCES fin_fornecedores(id),
                forma_pagamento TEXT DEFAULT '',
                recorrente INTEGER DEFAULT 0,
                recorrencia_intervalo TEXT DEFAULT '',
                recorrencia_origem_id INTEGER DEFAULT NULL,
                drive_file_id TEXT DEFAULT '',
                arquivo_url TEXT DEFAULT '',
                observacoes TEXT DEFAULT '',
                origem TEXT NOT NULL DEFAULT 'manual' CHECK (origem IN ('manual','parcelamento_venda','asaas','fechamento_compra','recorrencia_fixa','comissao_compra','comissao_venda')),
                asaas_payment_id TEXT DEFAULT NULL,
                asaas_customer_id TEXT DEFAULT NULL,
                created_by INTEGER DEFAULT NULL REFERENCES usuarios(id),
                created_at DATETIME DEFAULT (datetime('now','localtime')),
                updated_at DATETIME DEFAULT (datetime('now','localtime'))
            )
        ");
        $db->exec("
            INSERT INTO fin_lancamentos_novo
            SELECT id, tipo, categoria_id, descricao, valor, natureza, data_vencimento, data_pagamento, status,
                   cliente_id, cliente_nome_manual, oportunidade_id, venda_id, parcela_numero, parcela_total,
                   funcionario_id, fornecedor_id, forma_pagamento, recorrente, recorrencia_intervalo, recorrencia_origem_id,
                   drive_file_id, arquivo_url, observacoes, origem, asaas_payment_id, asaas_customer_id, created_by,
                   created_at, updated_at
            FROM fin_lancamentos
        ");
        $db->exec('DROP TABLE fin_lancamentos');
        $db->exec('ALTER TABLE fin_lancamentos_novo RENAME TO fin_lancamentos');
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_venda ON fin_lancamentos(venda_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_oportunidade ON fin_lancamentos(oportunidade_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_status ON fin_lancamentos(status)");
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_fin_lancamentos_asaas_payment ON fin_lancamentos(asaas_payment_id) WHERE asaas_payment_id IS NOT NULL");
        $db->exec('COMMIT');
        echo "✅ fin_lancamentos.origem: CHECK reconstruída pra aceitar 'comissao_venda'\n";
    } else {
        echo "⏭️  fin_lancamentos.origem (CHECK comissao_venda): já existia\n";
    }
} catch (Throwable $e) {
    try { $db->exec('ROLLBACK'); } catch (Throwable $e2) { /* nada em aberto pra desfazer */ }
    echo "❌ fin_lancamentos.origem (CHECK comissao_venda): {$e->getMessage()}\n";
}

// 06/10/2026, "Fazer lançamento com tráfego pago custo no financeiro" —
// confirmado automatizar (não manual): sempre que cron/meta_insights.php
// sincroniza o gasto diário de anúncio (anuncio_gasto_diario), também
// registra/atualiza sozinho 1 DESPESA por (conta de anúncio, dia) em
// Financeiro → Lançamentos, categoria "Marketing" — ver
// finRegistrarDespesaTrafegoPago() (includes/financeiro.php). Até aqui o
// gasto real só aparecia no relatório de CPL (admin/relatorio_cpl.php),
// nunca no DRE/Extrato/dashboard financeiro. `origem` ganha o valor
// 'trafego_pago' — mesma técnica de reconstrução de CHECK das migrações
// acima, idempotente — e a tabela ganha 2 colunas novas
// (`meta_ads_conta_id`/`meta_ads_data`) que formam a chave natural do
// UPSERT (nunca duplica reprocessando o mesmo dia — a Meta ajusta gasto
// retroativamente e o cron sempre reprocessa hoje + últimos 3 dias).
//
// Conexão PRÓPRIA (`$dbFresh`), mesmo motivo já documentado nas
// reconstruções mais recentes (`contratos`/`veiculo_avaliacoes`):
// reconstruir usando o `$db` compartilhado — que a essa altura do script
// já rodou dezenas de outras migrações — arriscava "database table is
// locked"; isolada num processo/conexão próprio sempre funciona (WAL
// permite as duas conexões ao mesmo arquivo sem problema). As 4
// reconstruções ANTERIORES de `fin_lancamentos` acima usaram `$db` direto
// (escritas antes dessa lição real) — nunca precisaram mudar, só a
// reconstrução NOVA segue o padrão mais seguro.
try {
    $dbFresh = new PDO('sqlite:' . DB_PATH);
    $dbFresh->exec('PRAGMA busy_timeout=15000');
    $sqlAtual = (string)$dbFresh->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='fin_lancamentos'")->fetchColumn();
    if ($sqlAtual && !str_contains($sqlAtual, "'trafego_pago'")) {
        $dbFresh->exec('BEGIN');
        $dbFresh->exec("
            CREATE TABLE fin_lancamentos_novo (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tipo TEXT NOT NULL DEFAULT 'despesa' CHECK (tipo IN ('receita','despesa')),
                categoria_id INTEGER DEFAULT NULL REFERENCES fin_categorias(id),
                descricao TEXT NOT NULL,
                valor REAL NOT NULL DEFAULT 0,
                natureza TEXT DEFAULT '',
                data_vencimento TEXT DEFAULT NULL,
                data_pagamento TEXT DEFAULT NULL,
                status TEXT NOT NULL DEFAULT 'pendente' CHECK (status IN ('pendente','pago','atrasado','cancelado')),
                cliente_id INTEGER DEFAULT NULL REFERENCES clientes(id),
                cliente_nome_manual TEXT DEFAULT '',
                oportunidade_id INTEGER DEFAULT NULL REFERENCES oportunidades(id),
                venda_id INTEGER DEFAULT NULL REFERENCES vendas(id),
                parcela_numero INTEGER DEFAULT NULL,
                parcela_total INTEGER DEFAULT NULL,
                funcionario_id INTEGER DEFAULT NULL REFERENCES fin_colaboradores(id),
                fornecedor_id INTEGER DEFAULT NULL REFERENCES fin_fornecedores(id),
                forma_pagamento TEXT DEFAULT '',
                recorrente INTEGER DEFAULT 0,
                recorrencia_intervalo TEXT DEFAULT '',
                recorrencia_origem_id INTEGER DEFAULT NULL,
                drive_file_id TEXT DEFAULT '',
                arquivo_url TEXT DEFAULT '',
                observacoes TEXT DEFAULT '',
                origem TEXT NOT NULL DEFAULT 'manual' CHECK (origem IN ('manual','parcelamento_venda','asaas','fechamento_compra','recorrencia_fixa','comissao_compra','comissao_venda','trafego_pago')),
                asaas_payment_id TEXT DEFAULT NULL,
                asaas_customer_id TEXT DEFAULT NULL,
                meta_ads_conta_id TEXT DEFAULT NULL,
                meta_ads_data TEXT DEFAULT NULL,
                created_by INTEGER DEFAULT NULL REFERENCES usuarios(id),
                created_at DATETIME DEFAULT (datetime('now','localtime')),
                updated_at DATETIME DEFAULT (datetime('now','localtime'))
            )
        ");
        $dbFresh->exec("
            INSERT INTO fin_lancamentos_novo (id, tipo, categoria_id, descricao, valor, natureza, data_vencimento, data_pagamento, status,
                   cliente_id, cliente_nome_manual, oportunidade_id, venda_id, parcela_numero, parcela_total,
                   funcionario_id, fornecedor_id, forma_pagamento, recorrente, recorrencia_intervalo, recorrencia_origem_id,
                   drive_file_id, arquivo_url, observacoes, origem, asaas_payment_id, asaas_customer_id, created_by,
                   created_at, updated_at)
            SELECT id, tipo, categoria_id, descricao, valor, natureza, data_vencimento, data_pagamento, status,
                   cliente_id, cliente_nome_manual, oportunidade_id, venda_id, parcela_numero, parcela_total,
                   funcionario_id, fornecedor_id, forma_pagamento, recorrente, recorrencia_intervalo, recorrencia_origem_id,
                   drive_file_id, arquivo_url, observacoes, origem, asaas_payment_id, asaas_customer_id, created_by,
                   created_at, updated_at
            FROM fin_lancamentos
        ");
        $dbFresh->exec('DROP TABLE fin_lancamentos');
        $dbFresh->exec('ALTER TABLE fin_lancamentos_novo RENAME TO fin_lancamentos');
        $dbFresh->exec("CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_venda ON fin_lancamentos(venda_id)");
        $dbFresh->exec("CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_oportunidade ON fin_lancamentos(oportunidade_id)");
        $dbFresh->exec("CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_status ON fin_lancamentos(status)");
        $dbFresh->exec("CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_vencimento ON fin_lancamentos(status, data_vencimento)");
        $dbFresh->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_fin_lancamentos_asaas_payment ON fin_lancamentos(asaas_payment_id) WHERE asaas_payment_id IS NOT NULL");
        $dbFresh->exec("CREATE INDEX IF NOT EXISTS idx_fin_lanc_data_efetiva ON fin_lancamentos(COALESCE(data_pagamento, data_vencimento, created_at))");
        $dbFresh->exec("CREATE INDEX IF NOT EXISTS idx_fin_lanc_data_pgto_venc ON fin_lancamentos(COALESCE(data_pagamento, data_vencimento))");
        $dbFresh->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_fin_lancamentos_meta_ads ON fin_lancamentos(meta_ads_conta_id, meta_ads_data) WHERE meta_ads_conta_id IS NOT NULL");
        $dbFresh->exec('COMMIT');
        echo "✅ fin_lancamentos: CHECK reconstruída ('trafego_pago') + colunas meta_ads_conta_id/meta_ads_data\n";
    } else {
        echo "⏭️  fin_lancamentos: já tinha 'trafego_pago'\n";
    }
} catch (Throwable $e) {
    try { $dbFresh->exec('ROLLBACK'); } catch (Throwable $e2) { /* nada em aberto pra desfazer */ }
    echo "❌ fin_lancamentos.origem (CHECK trafego_pago): {$e->getMessage()}\n";
} finally {
    $dbFresh = null;
}

// Categorias padrão do financeiro Fastcar — só insere as que ainda não
// existem (por nome), mesmo padrão idempotente do JurídicoSaaS original.
try {
    $existentes = $db->query("SELECT nome FROM fin_categorias")->fetchAll(PDO::FETCH_COLUMN);
    $padroesFin = [
        ['Venda de veículo — entrada',        'receita', 'variavel', '🚗', 'receita'],
        ['Venda de veículo — parcela',        'receita', 'variavel', '💳', 'receita'],
        ['Venda de veículo — à vista',        'receita', 'variavel', '💵', 'receita'],
        ['Outras receitas',                   'receita', 'variavel', '💰', 'receita'],
        ['Compra de veículo (pagamento ao vendedor)', 'despesa', 'variavel', '🚙', 'operacional'],
        ['Comissão de consultor/vendedor',    'despesa', 'variavel', '🤝', 'operacional'],
        ['Manutenção/revisão de veículo',     'despesa', 'variavel', '🔧', 'operacional'],
        ['Despachante/documentação',          'despesa', 'variavel', '📄', 'operacional'],
        ['Consulta de débitos (puxada)',      'despesa', 'variavel', '🔎', 'operacional'],
        ['Combustível',                       'despesa', 'variavel', '⛽', 'operacional'],
        ['Salários',                          'despesa', 'fixa',     '👥', 'pessoal'],
        ['Pró-labore',                        'despesa', 'fixa',     '👔', 'pessoal'],
        ['FGTS',                              'despesa', 'fixa',     '📄', 'pessoal'],
        ['INSS',                              'despesa', 'fixa',     '📄', 'pessoal'],
        ['Aluguel',                           'despesa', 'fixa',     '🏢', 'administrativas'],
        ['Assinaturas de Software',           'despesa', 'fixa',     '💻', 'administrativas'],
        ['Material de Escritório',            'despesa', 'variavel', '🖇️', 'administrativas'],
        ['Impostos e Tributos',               'despesa', 'fixa',     '🧾', 'impostos_contabilidade'],
        ['Contabilidade',                     'despesa', 'fixa',     '📊', 'impostos_contabilidade'],
        ['Marketing',                         'despesa', 'variavel', '📣', 'marketing'],
        ['Outras Despesas',                   'despesa', 'variavel', '📦', 'outras'],
    ];
    $ins = $db->prepare("INSERT INTO fin_categorias (nome, tipo, natureza_sugerida, icone, grupo_dre) VALUES (?,?,?,?,?)");
    $novasInseridas = 0;
    foreach ($padroesFin as $p) {
        if (in_array($p[0], $existentes, true)) continue;
        $ins->execute($p);
        $novasInseridas++;
    }
    echo $novasInseridas > 0 ? "✅ {$novasInseridas} categoria(s) financeira(s) padrão nova(s) inserida(s)\n" : "⏭️  categorias financeiras padrão (já cadastradas)\n";
} catch (Throwable $e) {
    echo "❌ categorias financeiras padrão: {$e->getMessage()}\n";
}

// 17/09/2026 — qualificação por IA do comprador (vendas) ganhou parâmetros
// novos de orçamento e uso pretendido, pedido José/Jean: "qual a entrada
// valor da entrada que você tem, valor da parcela em seu orçamento, tipo
// de carro para passeio o aplicativo utilitário".
foreach ([
    ['tipo_uso_veiculo', "ALTER TABLE vendas ADD COLUMN tipo_uso_veiculo TEXT DEFAULT ''"],
    ['valor_entrada_disponivel', 'ALTER TABLE vendas ADD COLUMN valor_entrada_disponivel REAL'],
    ['valor_parcela_orcamento', 'ALTER TABLE vendas ADD COLUMN valor_parcela_orcamento REAL'],
] as [$coluna, $sql]) {
    if (!colunaExiste($db, 'vendas', $coluna)) {
        try {
            $db->exec($sql);
            echo "✅ vendas.{$coluna}: adicionada\n";
        } catch (Throwable $e) {
            echo "❌ vendas.{$coluna}: {$e->getMessage()}\n";
        }
    } else {
        echo "⏭️  vendas.{$coluna}: já existia\n";
    }
}

// 17/09/2026 — "Os consultores eles ganha o fixo cada 15 dias mais
// comição": periodicidade do salário/fixo do colaborador (mensal/
// quinzenal) — comissão em si é sempre lançamento manual avulso
// (confirmado com o usuário), nunca gerada daqui; geração automática do
// lançamento quinzenal via cron fica pra configurar depois (confirmado:
// "podemos configurar depois isso"), este campo só guarda o dado.
if (!colunaExiste($db, 'fin_colaboradores', 'periodicidade_pagamento')) {
    try {
        $db->exec("ALTER TABLE fin_colaboradores ADD COLUMN periodicidade_pagamento TEXT DEFAULT 'mensal'");
        echo "✅ fin_colaboradores.periodicidade_pagamento: adicionada\n";
    } catch (Throwable $e) {
        echo "❌ fin_colaboradores.periodicidade_pagamento: {$e->getMessage()}\n";
    }
} else {
    echo "⏭️  fin_colaboradores.periodicidade_pagamento: já existia\n";
}

// 18/09/2026, "isso que puxamos do assas são receitas de parcela dos
// veiculos temos organizar" — fill-if-empty da categoria padrão do Asaas
// (config.asaas_categoria_padrao_id): se ainda não foi configurada à mão,
// aponta sozinho pra "Venda de veículo — parcela" (já seedada acima, mesmo
// bloco desta migração) — nunca sobrescreve se o super_admin já tiver
// escolhido outra em Configurações → Asaas.
try {
    if (getConfig('asaas_categoria_padrao_id') === null) {
        $stmt = $db->prepare("SELECT id FROM fin_categorias WHERE nome = ?");
        $stmt->execute(['Venda de veículo — parcela']);
        $catId = $stmt->fetchColumn();
        // 09/11/2026 — sem fechar o cursor, a conexão principal ficava com
        // uma leitura aberta; depois que uma reconstrução de tabela (conexão
        // $dbFresh) mudava o banco, TODA escrita seguinte por getDB() caía em
        // "database is locked" e as migrações dali pra frente não rodavam.
        $stmt->closeCursor();
        if ($catId) {
            setConfig('asaas_categoria_padrao_id', (string)$catId);
            echo "✅ asaas_categoria_padrao_id: apontada pra 'Venda de veículo — parcela' (id {$catId})\n";
        } else {
            echo "⏭️  asaas_categoria_padrao_id: categoria 'Venda de veículo — parcela' não encontrada, pulando\n";
        }
    } else {
        echo "⏭️  asaas_categoria_padrao_id: já configurada\n";
    }
} catch (Throwable $e) {
    echo "❌ asaas_categoria_padrao_id: {$e->getMessage()}\n";
}

// 19/09/2026, "tem parta cadastrar os dados da empresa com logo para
// ficar bacana dre" — semeia os dados da empresa (config.empresa_*, usados
// só no cabeçalho do DRE Gerencial, admin/financeiro-empresa.php) com os
// MESMOS dados legais reais já usados no contrato de compra/venda
// (includes/contratos_pdf.php, confirmados pelo José em 13/09/2026) — fill-
// if-empty, nunca sobrescreve se alguém já tiver editado pela tela.
try {
    if (getConfig('empresa_razao_social') === null) {
        setConfig('empresa_razao_social', 'FASTCAR SOLUTIONS');
        setConfig('empresa_cnpj', '66.934.500/0001-09');
        setConfig('empresa_endereco', 'Av. Sagitário, 138 — Sala 1003, 10º andar, Torre City (Torre 2), Complexo Alpha Square Offices, Alphaville Conde II, Barueri/SP — CEP 06473-073');
        echo "✅ Dados da empresa (config.empresa_*): semeados com os dados reais do contrato\n";
    } else {
        echo "⏭️  Dados da empresa: já configurados\n";
    }
} catch (Throwable $e) {
    echo "❌ Dados da empresa (seed): {$e->getMessage()}\n";
}

// 20/09/2026, "dois fatores usando código enviado pelo WhatsApp e ou
// e-mail... tentativa de login" — bloqueio automático e temporário por
// senha errada repetida (distinto de usuarios.bloqueado, manual). Ver
// includes/usuarios.php::autenticar()/registrarTentativaLoginFalha() e
// includes/login_2fa.php (2º fator em si, sem coluna nova — estado
// pendente fica só em $_SESSION, curta duração, não precisa de tabela).
foreach ([
    ['tentativas_falhas', "ALTER TABLE usuarios ADD COLUMN tentativas_falhas INTEGER NOT NULL DEFAULT 0"],
    ['bloqueado_ate', "ALTER TABLE usuarios ADD COLUMN bloqueado_ate DATETIME"],
] as [$coluna, $sql]) {
    if (!colunaExiste($db, 'usuarios', $coluna)) {
        try {
            $db->exec($sql);
            echo "✅ usuarios.{$coluna}: adicionada\n";
        } catch (Throwable $e) {
            echo "❌ usuarios.{$coluna}: {$e->getMessage()}\n";
        }
    } else {
        echo "⏭️  usuarios.{$coluna}: já existia\n";
    }
}

// 20/09/2026, "colocar para confiar no dispositivo por 15 dias sem pedir
// novamente" — "lembrar deste navegador" do 2FA, ver
// includes/login_2fa.php::login2faGerarTokenDispositivo()/
// login2faDispositivoConfiavel().
try {
    $db->exec("
        CREATE TABLE IF NOT EXISTS usuarios_dispositivos_confiaveis (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            usuario_id INTEGER NOT NULL REFERENCES usuarios(id),
            token_hash TEXT NOT NULL UNIQUE,
            expira_em DATETIME NOT NULL,
            criado_em DATETIME DEFAULT (datetime('now','localtime')),
            ultimo_uso_em DATETIME
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_dispositivos_confiaveis_usuario ON usuarios_dispositivos_confiaveis(usuario_id)");
    echo "✅ usuarios_dispositivos_confiaveis: tabela pronta\n";
} catch (Throwable $e) {
    echo "❌ usuarios_dispositivos_confiaveis: {$e->getMessage()}\n";
}

// 20/09/2026, "temos ter modulo auditoria igual do jutidicosass" — versão
// enxuta confirmada ("vai atrapalhar a operação?" → "sim" pra ir com essa
// versão em vez do módulo completo). Ver includes/auditoria.php.
try {
    $db->exec("
        CREATE TABLE IF NOT EXISTS auditoria (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            usuario_id INTEGER,
            usuario_nome TEXT NOT NULL DEFAULT '',
            evento TEXT NOT NULL,
            alvo_tipo TEXT DEFAULT '',
            alvo_id INTEGER,
            detalhe TEXT DEFAULT '',
            ip TEXT DEFAULT '',
            created_at DATETIME DEFAULT (datetime('now','localtime'))
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_auditoria_created ON auditoria(created_at)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_auditoria_usuario ON auditoria(usuario_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_auditoria_evento ON auditoria(evento)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_auditoria_usuario_evento ON auditoria(usuario_id, evento, created_at)");
    echo "✅ auditoria: tabela pronta\n";
} catch (Throwable $e) {
    echo "❌ auditoria: {$e->getMessage()}\n";
}

// 21/09/2026 — perfil 'avaliador' novo (módulo de checklist de vistoria
// do veículo, compra e venda) — mesma técnica de reconstrução de tabela
// das migrações 'supervisor'/'vendedor'/'financeiro' acima. Idempotente —
// só reconstrói se a CHECK atual ainda não aceitar 'avaliador'. Inclui
// TODAS as colunas atuais de usuarios (tentativas_falhas/bloqueado_ate do
// 2FA, 20/09/2026 — as migrações anteriores de CHECK rodaram ANTES dessas
// colunas existirem, então copiá-las cegamente perderia esse dado).
try {
    $sqlAtual = (string)$db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='usuarios'")->fetchColumn();
    if ($sqlAtual && !str_contains($sqlAtual, "'avaliador'")) {
        $db->exec('BEGIN');
        $db->exec("
            CREATE TABLE usuarios_novo (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                nome TEXT NOT NULL,
                email TEXT UNIQUE,
                whatsapp TEXT DEFAULT '',
                senha_hash TEXT NOT NULL,
                perfil TEXT DEFAULT 'consultor' CHECK (perfil IN ('super_admin','closer','consultor','supervisor','vendedor','financeiro','avaliador')),
                bloqueado INTEGER DEFAULT 0,
                tentativas_falhas INTEGER NOT NULL DEFAULT 0,
                bloqueado_ate DATETIME,
                disponivel INTEGER DEFAULT 0,
                plantao_fim_expediente INTEGER DEFAULT 0,
                ultimo_lead_recebido_em DATETIME,
                posicao_fila INTEGER DEFAULT 0,
                created_at DATETIME DEFAULT (datetime('now','localtime'))
            )
        ");
        $db->exec("
            INSERT INTO usuarios_novo (id, nome, email, whatsapp, senha_hash, perfil, bloqueado, tentativas_falhas, bloqueado_ate, disponivel, plantao_fim_expediente, ultimo_lead_recebido_em, posicao_fila, created_at)
            SELECT id, nome, email, whatsapp, senha_hash, perfil, bloqueado, tentativas_falhas, bloqueado_ate, disponivel, plantao_fim_expediente, ultimo_lead_recebido_em, posicao_fila, created_at FROM usuarios
        ");
        $db->exec('DROP TABLE usuarios');
        $db->exec('ALTER TABLE usuarios_novo RENAME TO usuarios');
        $db->exec('COMMIT');
        echo "✅ usuarios.perfil: CHECK reconstruída pra aceitar 'avaliador'\n";
    } else {
        echo "⏭️  usuarios.perfil (CHECK avaliador): já existia\n";
    }
} catch (Throwable $e) {
    try { $db->exec('ROLLBACK'); } catch (Throwable $e2) { /* nada em aberto pra desfazer */ }
    echo "❌ usuarios.perfil (CHECK avaliador): {$e->getMessage()}\n";
}

// 21/09/2026 — módulo de checklist de vistoria/avaliação do veículo
// (compra e venda, ver includes/veiculo_avaliacoes.php).
try {
    $db->exec("
        CREATE TABLE IF NOT EXISTS veiculo_avaliacoes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            oportunidade_id INTEGER NOT NULL REFERENCES oportunidades(id),
            venda_id INTEGER REFERENCES vendas(id),
            tipo TEXT NOT NULL CHECK (tipo IN ('compra', 'venda')),
            avaliador_id INTEGER REFERENCES usuarios(id),
            km_atual INTEGER,
            status TEXT NOT NULL DEFAULT 'pendente' CHECK (status IN ('pendente', 'em_andamento', 'concluida')),
            observacoes_gerais TEXT DEFAULT '',
            concluida_em DATETIME,
            zapsign_doc_token TEXT DEFAULT '',
            zapsign_signer_token TEXT DEFAULT '',
            sign_url TEXT DEFAULT '',
            termo_status TEXT NOT NULL DEFAULT '' CHECK (termo_status IN ('', 'gerado', 'enviado', 'assinado', 'recusado')),
            termo_assinado_em DATETIME,
            drive_file_id TEXT DEFAULT '',
            arquivo_url TEXT DEFAULT '',
            created_by INTEGER REFERENCES usuarios(id),
            created_at DATETIME DEFAULT (datetime('now','localtime')),
            updated_at DATETIME DEFAULT (datetime('now','localtime'))
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_veiculo_avaliacoes_oportunidade ON veiculo_avaliacoes(oportunidade_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_veiculo_avaliacoes_venda ON veiculo_avaliacoes(venda_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_veiculo_avaliacoes_avaliador ON veiculo_avaliacoes(avaliador_id)");

    $db->exec("
        CREATE TABLE IF NOT EXISTS veiculo_avaliacao_itens (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            avaliacao_id INTEGER NOT NULL REFERENCES veiculo_avaliacoes(id),
            item TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'nao_verificado' CHECK (status IN ('ok', 'problema', 'nao_verificado')),
            observacao TEXT DEFAULT '',
            UNIQUE(avaliacao_id, item)
        )
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS veiculo_avaliacao_fotos (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            avaliacao_id INTEGER NOT NULL REFERENCES veiculo_avaliacoes(id),
            tipo TEXT NOT NULL DEFAULT 'foto' CHECK (tipo IN ('foto', 'video')),
            mime TEXT NOT NULL DEFAULT '',
            drive_file_id TEXT DEFAULT '',
            arquivo_url TEXT DEFAULT '',
            legenda TEXT DEFAULT '',
            aprovado_para_catalogo INTEGER NOT NULL DEFAULT 0,
            aprovado_por INTEGER REFERENCES usuarios(id),
            aprovado_em DATETIME,
            created_at DATETIME DEFAULT (datetime('now','localtime'))
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_veiculo_avaliacao_fotos_avaliacao ON veiculo_avaliacao_fotos(avaliacao_id)");

    echo "✅ veiculo_avaliacoes/itens/fotos: tabelas prontas\n";
} catch (Throwable $e) {
    echo "❌ veiculo_avaliacoes: {$e->getMessage()}\n";
}

// 22/09/2026, "avaliação tem ter opção de moto carro" — checklist
// diferente de verdade por tipo de veículo (ver includes/veiculo_avaliacoes.php).
// Fica FORA de $migracoes de propósito (não antes do bloco acima, que cria
// a própria tabela veiculo_avaliacoes) — numa instalação bem antiga, ainda
// sem esse módulo, rodar o ALTER antes da tabela existir quebraria com
// "no such table". Vistoria já criada antes desta mudança vira 'carro'
// (mesmo default da coluna) — nunca reclassifica sozinho pra moto sem
// confirmação humana.
try {
    $db->exec("ALTER TABLE veiculo_avaliacoes ADD COLUMN tipo_veiculo TEXT NOT NULL DEFAULT 'carro' CHECK (tipo_veiculo IN ('carro', 'moto'))");
    echo "✅ veiculo_avaliacoes.tipo_veiculo: adicionada\n";
} catch (Throwable $e) {
    if (str_contains($e->getMessage(), 'duplicate column name')) {
        echo "⏭️  veiculo_avaliacoes.tipo_veiculo: já existia\n";
    } else {
        echo "❌ veiculo_avaliacoes.tipo_veiculo: {$e->getMessage()}\n";
    }
}

// Consulta veicular ZapCar — 22/09/2026, "vamos integrar essa api no
// sistema em oportunidade compras" (ver includes/zapcar.php). Fica fora
// de $migracoes de propósito, mesmo padrão do bloco de
// veiculo_avaliacoes.tipo_veiculo logo acima — só CREATE TABLE IF NOT
// EXISTS, idempotente, nenhum ALTER que precise de tabela pré-existente.
try {
    $db->exec("
        CREATE TABLE IF NOT EXISTS zapcar_consultas (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            oportunidade_id INTEGER NOT NULL REFERENCES oportunidades(id),
            zapcar_id TEXT DEFAULT NULL,
            servico TEXT NOT NULL DEFAULT 'consulta-veicular',
            placa TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'processando' CHECK (status IN ('processando', 'concluido', 'erro')),
            tentativa INTEGER NOT NULL DEFAULT 1,
            idempotency_key TEXT DEFAULT '',
            valor_cobrado REAL,
            erro_codigo TEXT DEFAULT '',
            erro_mensagem TEXT DEFAULT '',
            retryable INTEGER,
            veiculo_json TEXT,
            dados_json TEXT,
            nao_verificado_json TEXT,
            pdf_url TEXT DEFAULT '',
            usuario_id INTEGER REFERENCES usuarios(id),
            criado_em DATETIME DEFAULT (datetime('now','localtime')),
            atualizado_em DATETIME DEFAULT (datetime('now','localtime')),
            concluido_em DATETIME
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_zapcar_consultas_oportunidade ON zapcar_consultas(oportunidade_id)");
    $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_zapcar_consultas_zapcar_id ON zapcar_consultas(zapcar_id) WHERE zapcar_id IS NOT NULL");
    echo "✅ zapcar_consultas: tabela pronta\n";
} catch (Throwable $e) {
    echo "❌ zapcar_consultas: {$e->getMessage()}\n";
}

// 24/09/2026, "Coloca recuperar a senha e enviar link para e-mail" —
// includes/recuperar_senha.php.
try {
    $db->exec("
        CREATE TABLE IF NOT EXISTS usuarios_reset_senha (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            usuario_id INTEGER NOT NULL REFERENCES usuarios(id),
            token_hash TEXT NOT NULL UNIQUE,
            expira_em DATETIME NOT NULL,
            usado_em DATETIME,
            criado_em DATETIME DEFAULT (datetime('now','localtime'))
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_reset_senha_usuario ON usuarios_reset_senha(usuario_id)");
    echo "✅ usuarios_reset_senha: tabela pronta\n";
} catch (Throwable $e) {
    echo "❌ usuarios_reset_senha: {$e->getMessage()}\n";
}

// 24/09/2026, "Coloção empresa para cadastrar patrimônio da empresa
// imobiliária informática e outros" — includes/patrimonio.php.
try {
    $db->exec("
        CREATE TABLE IF NOT EXISTS patrimonio_itens (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            categoria TEXT NOT NULL DEFAULT 'outros' CHECK (categoria IN ('imovel','informatica','mobiliario','outros')),
            nome TEXT NOT NULL,
            valor_aquisicao REAL DEFAULT NULL,
            data_aquisicao TEXT DEFAULT NULL,
            local_responsavel TEXT DEFAULT '',
            status TEXT NOT NULL DEFAULT 'ativo' CHECK (status IN ('ativo','vendido','baixado')),
            observacoes TEXT DEFAULT '',
            created_by INTEGER DEFAULT NULL REFERENCES usuarios(id),
            created_at DATETIME DEFAULT (datetime('now','localtime')),
            updated_at DATETIME DEFAULT (datetime('now','localtime'))
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_patrimonio_categoria ON patrimonio_itens(categoria)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_patrimonio_status ON patrimonio_itens(status)");
    echo "✅ patrimonio_itens: tabela pronta\n";
} catch (Throwable $e) {
    echo "❌ patrimonio_itens: {$e->getMessage()}\n";
}

// 26/09/2026, "Jean quer em módulos promissórias vendas" — réplica do
// fluxo de venda do sistema antigo (fastcar.site): bem recebido como
// parte da entrada (veículo ou outro bem) + termos do parcelamento do
// saldo persistidos na própria venda, pra citar no Quadro-Resumo do
// contrato. Ver includes/vendas.php.
foreach ([
    ['bem_troca_recebido', "ALTER TABLE vendas ADD COLUMN bem_troca_recebido INTEGER NOT NULL DEFAULT 0"],
    ['bem_troca_tipo', "ALTER TABLE vendas ADD COLUMN bem_troca_tipo TEXT DEFAULT ''"],
    ['bem_troca_nome', "ALTER TABLE vendas ADD COLUMN bem_troca_nome TEXT DEFAULT ''"],
    ['bem_troca_valor', 'ALTER TABLE vendas ADD COLUMN bem_troca_valor REAL'],
    ['bem_troca_modelo_ano', "ALTER TABLE vendas ADD COLUMN bem_troca_modelo_ano TEXT DEFAULT ''"],
    ['bem_troca_ano_fabricacao', "ALTER TABLE vendas ADD COLUMN bem_troca_ano_fabricacao TEXT DEFAULT ''"],
    ['bem_troca_cor', "ALTER TABLE vendas ADD COLUMN bem_troca_cor TEXT DEFAULT ''"],
    ['bem_troca_placa', "ALTER TABLE vendas ADD COLUMN bem_troca_placa TEXT DEFAULT ''"],
    ['bem_troca_chassi', "ALTER TABLE vendas ADD COLUMN bem_troca_chassi TEXT DEFAULT ''"],
    ['bem_troca_renavam', "ALTER TABLE vendas ADD COLUMN bem_troca_renavam TEXT DEFAULT ''"],
    ['parcelamento_valor_parcela', 'ALTER TABLE vendas ADD COLUMN parcelamento_valor_parcela REAL'],
    ['parcelamento_qtd_parcelas', 'ALTER TABLE vendas ADD COLUMN parcelamento_qtd_parcelas INTEGER'],
    ['parcelamento_primeira_parcela_data', 'ALTER TABLE vendas ADD COLUMN parcelamento_primeira_parcela_data DATE'],
    ['parcelamento_periodicidade', "ALTER TABLE vendas ADD COLUMN parcelamento_periodicidade TEXT NOT NULL DEFAULT 'mensal' CHECK (parcelamento_periodicidade IN ('mensal', 'semanal'))"],
] as [$coluna, $sql]) {
    if (!colunaExiste($db, 'vendas', $coluna)) {
        try {
            $db->exec($sql);
            echo "✅ vendas.{$coluna}: adicionada\n";
        } catch (Throwable $e) {
            echo "❌ vendas.{$coluna}: {$e->getMessage()}\n";
        }
    } else {
        echo "⏭️  vendas.{$coluna}: já existia\n";
    }
}

try {
    $db->exec("
        CREATE TABLE IF NOT EXISTS venda_entrada_partes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            venda_id INTEGER NOT NULL REFERENCES vendas(id),
            parte_numero INTEGER NOT NULL,
            valor REAL NOT NULL,
            data_prevista DATE,
            created_at DATETIME DEFAULT (datetime('now','localtime')),
            UNIQUE(venda_id, parte_numero)
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_venda_entrada_partes_venda ON venda_entrada_partes(venda_id)");
    echo "✅ venda_entrada_partes: tabela pronta\n";
    // 31/10/2026 — "colocar uma opção de recebido em espécie": cada parte da
    // entrada passa a dizer se veio por PIX ou em dinheiro.
    if (!colunaExiste($db, 'venda_entrada_partes', 'forma')) {
        $db->exec("ALTER TABLE venda_entrada_partes ADD COLUMN forma TEXT NOT NULL DEFAULT 'pix' CHECK (forma IN ('pix','especie'))");
        echo "✅ venda_entrada_partes.forma: coluna criada\n";
    } else {
        echo "ℹ️  venda_entrada_partes.forma: já existia\n";
    }
} catch (Throwable $e) {
    echo "❌ venda_entrada_partes: {$e->getMessage()}\n";
}

// 29/09/2026, "campo de observação manual para digitar consultor" —
// anotação livre editável direto na linha do funil (admin/index.php).
if (!colunaExiste($db, 'oportunidades', 'observacao_manual')) {
    try {
        $db->exec("ALTER TABLE oportunidades ADD COLUMN observacao_manual TEXT DEFAULT ''");
        echo "✅ oportunidades.observacao_manual: adicionada\n";
    } catch (Throwable $e) {
        echo "❌ oportunidades.observacao_manual: {$e->getMessage()}\n";
    }
} else {
    echo "⏭️  oportunidades.observacao_manual: já existia\n";
}

// 29/09/2026, "melhora desempenho velocidade do sistema" — índices que
// faltavam nas queries mais repetidas do sistema (ver comentários junto
// das mesmas definições em install/schema.sql, pra ficarem em sync).
// CREATE INDEX IF NOT EXISTS já é idempotente por natureza, sem precisar
// de colunaExiste()/checagem prévia.
try {
    $db->exec("CREATE INDEX IF NOT EXISTS idx_oportunidades_responsavel ON oportunidades(responsavel_id, etapa)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_oportunidades_created ON oportunidades(created_at)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_oportunidades_tipo_veiculo ON oportunidades(tipo_veiculo)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_vendas_responsavel ON vendas(responsavel_id, etapa)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_vencimento ON fin_lancamentos(status, data_vencimento)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_historico_created ON oportunidade_historico(created_at)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_venda_historico_created ON venda_historico(created_at)");
    echo "✅ índices de performance (oportunidades/vendas/fin_lancamentos): prontos\n";
} catch (Throwable $e) {
    echo "❌ índices de performance: {$e->getMessage()}\n";
}

// 29/09/2026, CPL das campanhas Meta ("registrar de qual anúncio veio
// cada lead e quanto cada campanha gastou") — last-touch em clientes/vendas
// (first-touch já existia: canal_origem/campanha_origem/anuncio_origem).
foreach (['clientes', 'vendas'] as $tabelaOrigem) {
    foreach ([
        'origem_ad_id_last'     => "ALTER TABLE {$tabelaOrigem} ADD COLUMN origem_ad_id_last TEXT DEFAULT ''",
        'origem_ctwa_clid'      => "ALTER TABLE {$tabelaOrigem} ADD COLUMN origem_ctwa_clid TEXT DEFAULT ''",
        'origem_atualizada_em'  => "ALTER TABLE {$tabelaOrigem} ADD COLUMN origem_atualizada_em DATETIME",
    ] as $colunaOrigem => $sqlOrigem) {
        if (!colunaExiste($db, $tabelaOrigem, $colunaOrigem)) {
            try {
                $db->exec($sqlOrigem);
                echo "✅ {$tabelaOrigem}.{$colunaOrigem}: adicionada\n";
            } catch (Throwable $e) {
                echo "❌ {$tabelaOrigem}.{$colunaOrigem}: {$e->getMessage()}\n";
            }
        } else {
            echo "⏭️  {$tabelaOrigem}.{$colunaOrigem}: já existia\n";
        }
    }
}

try {
    $db->exec("
        CREATE TABLE IF NOT EXISTS lead_origem_anuncio (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            cliente_id INTEGER REFERENCES clientes(id),
            venda_id INTEGER REFERENCES vendas(id),
            telefone TEXT NOT NULL,
            wamid TEXT NOT NULL,
            source_type TEXT DEFAULT '',
            ad_id TEXT DEFAULT '',
            ctwa_clid TEXT DEFAULT '',
            headline TEXT DEFAULT '',
            corpo TEXT DEFAULT '',
            source_url TEXT DEFAULT '',
            media_type TEXT DEFAULT '',
            recebido_em DATETIME NOT NULL,
            created_at DATETIME DEFAULT (datetime('now','localtime'))
        )
    ");
    $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_lead_origem_anuncio_wamid ON lead_origem_anuncio(wamid)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_lead_origem_anuncio_ad ON lead_origem_anuncio(ad_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_lead_origem_anuncio_cliente ON lead_origem_anuncio(cliente_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_lead_origem_anuncio_venda ON lead_origem_anuncio(venda_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_lead_origem_anuncio_recebido ON lead_origem_anuncio(recebido_em)");
    echo "✅ lead_origem_anuncio: tabela pronta\n";
} catch (Throwable $e) {
    echo "❌ lead_origem_anuncio: {$e->getMessage()}\n";
}

try {
    $db->exec("
        CREATE TABLE IF NOT EXISTS anuncio_gasto_diario (
            data TEXT NOT NULL,
            ad_account_id TEXT NOT NULL,
            campaign_id TEXT DEFAULT '',
            campaign_name TEXT DEFAULT '',
            adset_id TEXT DEFAULT '',
            adset_name TEXT DEFAULT '',
            ad_id TEXT NOT NULL,
            ad_name TEXT DEFAULT '',
            spend REAL NOT NULL DEFAULT 0,
            impressions INTEGER DEFAULT 0,
            clicks INTEGER DEFAULT 0,
            conversas_meta INTEGER DEFAULT 0,
            atualizado_em DATETIME NOT NULL,
            PRIMARY KEY (data, ad_id)
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_anuncio_gasto_campanha ON anuncio_gasto_diario(campaign_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_anuncio_gasto_conta ON anuncio_gasto_diario(ad_account_id)");
    echo "✅ anuncio_gasto_diario: tabela pronta\n";
} catch (Throwable $e) {
    echo "❌ anuncio_gasto_diario: {$e->getMessage()}\n";
}

// 29/09/2026, mesma rodada — vendas.comprador_telefone nunca teve índice
// (JOIN/correlated subquery direto em includes/vendas_inbox.php, polling
// a cada 5s — SCAN vendas confirmado via EXPLAIN QUERY PLAN).
try {
    $db->exec("CREATE INDEX IF NOT EXISTS idx_vendas_comprador_telefone ON vendas(comprador_telefone)");
    echo "✅ índice vendas.comprador_telefone: pronto\n";
} catch (Throwable $e) {
    echo "❌ índice vendas.comprador_telefone: {$e->getMessage()}\n";
}

// 29/09/2026, mesma rodada — 2 índices de EXPRESSÃO em fin_lancamentos.
// admin/financeiro-lancamentos.php (carregamento padrão, sem filtro na
// URL) e admin/financeiro.php::finSoma() (4x por visita ao dashboard,
// mais includes/financeiro_extrato.php/financeiro_dre.php) filtram por
// COALESCE(...) — nenhum índice de coluna simples ajuda expressão
// computada; confirmado via EXPLAIN QUERY PLAN (SCAN -> SEARCH) contra
// banco de teste com 3000 linhas simuladas antes de aplicar aqui.
try {
    $db->exec("CREATE INDEX IF NOT EXISTS idx_fin_lanc_data_efetiva ON fin_lancamentos(COALESCE(data_pagamento, data_vencimento, created_at))");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_fin_lanc_data_pgto_venc ON fin_lancamentos(COALESCE(data_pagamento, data_vencimento))");
    echo "✅ índices de expressão fin_lancamentos (data efetiva): prontos\n";
} catch (Throwable $e) {
    echo "❌ índices de expressão fin_lancamentos: {$e->getMessage()}\n";
}

// 14/10/2026, "melhore velocidade dos sistema" — listarAvaliacoesConcluidas()
// sem filtro de avaliador (aba "Concluídas" pra super_admin/supervisor,
// admin/avaliacoes.php) fazia SCAN completo de veiculo_avaliacoes + sort
// em disco (idx_veiculo_avaliacoes_avaliador só ajuda quem filtra por
// avaliador). Confirmado via EXPLAIN QUERY PLAN + medição real contra
// 20.000 linhas simuladas: SCAN+sort em 66ms pra 20 chamadas, índice
// composto (status, concluida_em) em 1.8ms — cobre filtro E ordenação de
// uma vez, sem regressão no caso já filtrado por avaliador.
try {
    $db->exec("CREATE INDEX IF NOT EXISTS idx_veiculo_avaliacoes_status_concluida ON veiculo_avaliacoes(status, concluida_em)");
    echo "✅ índice veiculo_avaliacoes(status, concluida_em): pronto\n";
} catch (Throwable $e) {
    echo "❌ índice veiculo_avaliacoes(status, concluida_em): {$e->getMessage()}\n";
}

// 30/09/2026, "como sabemos cliente preencheu... notificação clicável...
// rola pra cima pra ver status das ações" — tabela nova, persistente, só
// pra evento que precisa ficar clicável + com histórico (ex: cliente
// confirmou tudo no wizard de documentos), sem misturar com a detecção de
// lead novo (computada ao vivo, sem tabela, já validada em produção).
try {
    $db->exec("
        CREATE TABLE IF NOT EXISTS notificacoes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            usuario_id INTEGER NOT NULL REFERENCES usuarios(id),
            tipo TEXT NOT NULL,
            titulo TEXT NOT NULL,
            mensagem TEXT NOT NULL DEFAULT '',
            url TEXT NOT NULL DEFAULT '',
            lida INTEGER NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_notificacoes_usuario ON notificacoes(usuario_id, lida, id)");
    echo "✅ notificacoes: tabela pronta\n";
} catch (Throwable $e) {
    echo "❌ notificacoes: {$e->getMessage()}\n";
}

// 30/09/2026 — conformidade WhatsApp (conta Meta desativada
// permanentemente por "disparo em massa sem consentimento"). 6 colunas de
// opt-in/opt-out em clientes + tabela nova de log de envio ativo. Ver
// includes/whatsapp_conformidade.php.
foreach ([
    ['optin_whatsapp', "ALTER TABLE clientes ADD COLUMN optin_whatsapp INTEGER DEFAULT NULL"],
    ['optin_em', "ALTER TABLE clientes ADD COLUMN optin_em DATETIME"],
    ['optin_origem', "ALTER TABLE clientes ADD COLUMN optin_origem TEXT DEFAULT ''"],
    ['optin_texto', "ALTER TABLE clientes ADD COLUMN optin_texto TEXT DEFAULT ''"],
    ['optout_whatsapp', "ALTER TABLE clientes ADD COLUMN optout_whatsapp INTEGER NOT NULL DEFAULT 0"],
    ['optout_em', "ALTER TABLE clientes ADD COLUMN optout_em DATETIME"],
] as [$coluna, $sql]) {
    if (!colunaExiste($db, 'clientes', $coluna)) {
        try {
            $db->exec($sql);
            echo "✅ clientes.{$coluna}: adicionada\n";
        } catch (Throwable $e) {
            echo "❌ clientes.{$coluna}: {$e->getMessage()}\n";
        }
    } else {
        echo "⏭️  clientes.{$coluna}: já existia\n";
    }
}

foreach ([
    ['optout_whatsapp', "ALTER TABLE vendas ADD COLUMN optout_whatsapp INTEGER NOT NULL DEFAULT 0"],
    ['optout_em', "ALTER TABLE vendas ADD COLUMN optout_em DATETIME"],
] as [$coluna, $sql]) {
    if (!colunaExiste($db, 'vendas', $coluna)) {
        try {
            $db->exec($sql);
            echo "✅ vendas.{$coluna}: adicionada\n";
        } catch (Throwable $e) {
            echo "❌ vendas.{$coluna}: {$e->getMessage()}\n";
        }
    } else {
        echo "⏭️  vendas.{$coluna}: já existia\n";
    }
}

try {
    $db->exec("
        CREATE TABLE IF NOT EXISTS whatsapp_envios_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            cliente_id INTEGER REFERENCES clientes(id),
            telefone TEXT NOT NULL,
            canal TEXT NOT NULL DEFAULT '',
            numero_origem TEXT NOT NULL DEFAULT '',
            funcao_origem TEXT NOT NULL DEFAULT '',
            status TEXT NOT NULL CHECK (status IN ('enviado', 'bloqueado', 'falhou')),
            motivo_bloqueio TEXT DEFAULT '',
            created_at DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_envios_log_cliente ON whatsapp_envios_log(cliente_id, created_at)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_envios_log_created ON whatsapp_envios_log(created_at)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_envios_log_telefone ON whatsapp_envios_log(telefone, status, created_at)");
    echo "✅ whatsapp_envios_log: tabela pronta\n";
} catch (Throwable $e) {
    echo "❌ whatsapp_envios_log: {$e->getMessage()}\n";
}

// 27/10/2026 — contrato de locação pura (includes/locacao.php) reaproveita
// a tabela vendas, marcando o tipo de contrato.
foreach ([
    'tipo_contrato' => "TEXT NOT NULL DEFAULT 'venda' CHECK (tipo_contrato IN ('venda', 'locacao'))",
    'locacao_dados_json' => "TEXT DEFAULT '{}'",
    // 27/10/2026 — Quadro-Resumo da promissória (includes/promissoria.php).
    'promissoria_dados_json' => "TEXT DEFAULT '{}'",
    // 09/11/2026 — contrato de TRANSFERÊNCIA DE POSSE (includes/posse.php):
    // continua tipo_contrato='venda' (mesmo financeiro/relatórios), só muda
    // o modelo do PDF. Quadro-Resumo dele mora no mesmo promissoria_dados_json.
    'modelo_contrato' => "TEXT NOT NULL DEFAULT 'promissoria'",
] as $colLoc => $defLoc) {
    if (!colunaExiste($db, 'vendas', $colLoc)) {
        try {
            $db->exec("ALTER TABLE vendas ADD COLUMN {$colLoc} {$defLoc}");
            echo "✅ vendas.{$colLoc}: adicionada\n";
        } catch (Throwable $e) {
            echo "❌ vendas.{$colLoc}: {$e->getMessage()}\n";
        }
    } else {
        echo "⏭️  vendas.{$colLoc}: já existia\n";
    }
}

// 01/10/2026, "adicionar campo para recado tanto na compra e revenda" —
// compra já tinha observacao_manual desde 29/09/2026; aqui espelha pro
// lado de vendas (admin/vendas.php), mesma mecânica.
if (!colunaExiste($db, 'vendas', 'observacao_manual')) {
    try {
        $db->exec("ALTER TABLE vendas ADD COLUMN observacao_manual TEXT DEFAULT ''");
        echo "✅ vendas.observacao_manual: adicionada\n";
    } catch (Throwable $e) {
        echo "❌ vendas.observacao_manual: {$e->getMessage()}\n";
    }
} else {
    echo "⏭️  vendas.observacao_manual: já existia\n";
}

// 01/10/2026, "adiciona campo de pagamento do cedente para qual pix a
// empresa está transferido no caso da compra" — entra no Quadro-Resumo
// do contrato de compra (gerarPdfContratoCompra()).
if (!colunaExiste($db, 'oportunidades', 'pix_pagamento_cedente')) {
    try {
        $db->exec("ALTER TABLE oportunidades ADD COLUMN pix_pagamento_cedente TEXT DEFAULT ''");
        echo "✅ oportunidades.pix_pagamento_cedente: adicionada\n";
    } catch (Throwable $e) {
        echo "❌ oportunidades.pix_pagamento_cedente: {$e->getMessage()}\n";
    }
} else {
    echo "⏭️  oportunidades.pix_pagamento_cedente: já existia\n";
}

// 27/10/2026, "às vezes Fastcar manda 50 depois manda 50 devido alguma
// pendência" — condição de pagamento ao vendedor no Quadro-Resumo.
if (!colunaExiste($db, 'oportunidades', 'condicao_pagamento_cedente')) {
    try {
        $db->exec("ALTER TABLE oportunidades ADD COLUMN condicao_pagamento_cedente TEXT DEFAULT ''");
        echo "✅ oportunidades.condicao_pagamento_cedente: adicionada\n";
    } catch (Throwable $e) {
        echo "❌ oportunidades.condicao_pagamento_cedente: {$e->getMessage()}\n";
    }
} else {
    echo "⏭️  oportunidades.condicao_pagamento_cedente: já existia\n";
}
if (!colunaExiste($db, 'oportunidades', 'parcelas_pagas_fastcar_texto')) {
    try {
        $db->exec("ALTER TABLE oportunidades ADD COLUMN parcelas_pagas_fastcar_texto TEXT DEFAULT ''");
        echo "✅ oportunidades.parcelas_pagas_fastcar_texto: adicionada\n";
    } catch (Throwable $e) {
        echo "❌ oportunidades.parcelas_pagas_fastcar_texto: {$e->getMessage()}\n";
    }
} else {
    echo "⏭️  oportunidades.parcelas_pagas_fastcar_texto: já existia\n";
}

// 02/10/2026 — CHECK de contratos.status ganha 'cancelado' (nunca vem da
// ZapSign, só a própria aplicação marca ao gerar outro contrato pra mesma
// negociação — ver cancelarContratosAnterioresDaNegociacao(),
// includes/contratos.php). SQLite não tem ALTER TABLE pra CHECK constraint
// — mesma técnica de reconstrução das migrações acima. Idempotente — só
// reconstrói se a CHECK atual ainda não aceitar 'cancelado'.
//
// Conexão PRÓPRIA (`$dbFresh`), não o `$db` compartilhado do resto do
// arquivo — achado real testando a migração contra um banco simulando
// produção: reconstruir `contratos` usando `$db` (a mesma conexão que já
// rodou DEZENAS de outras migrações/`PRAGMA table_info()` antes dela neste
// mesmo script) sempre falhava com `SQLITE_LOCKED: database table is
// locked`, mesmo sem nenhuma transação aberta (`$db->inTransaction()`
// confirmado `false`) — a mesma reconstrução, isolada num processo PHP
// próprio, sempre funcionava. Abrir uma conexão nova só pra esta migração
// (WAL mode já permite múltiplas conexões ao mesmo arquivo sem problema,
// mesmo padrão de sempre deste projeto) contorna de vez, sem precisar
// migrar o `$db` de todas as outras migrações do arquivo pra esse padrão.
try {
    $dbFresh = new PDO('sqlite:' . DB_PATH);
    $dbFresh->exec('PRAGMA busy_timeout=15000');
    $sqlAtual = (string)$dbFresh->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='contratos'")->fetchColumn();
    if ($sqlAtual && !str_contains($sqlAtual, "'cancelado'")) {
        $dbFresh->exec('BEGIN');
        $dbFresh->exec("
            CREATE TABLE contratos_novo (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                oportunidade_id INTEGER NOT NULL REFERENCES oportunidades(id),
                venda_id INTEGER REFERENCES vendas(id),
                tipo TEXT NOT NULL DEFAULT 'compra' CHECK (tipo IN ('compra', 'venda')),
                nome TEXT DEFAULT '',
                campos_json TEXT DEFAULT '{}',
                zapsign_doc_token TEXT DEFAULT '',
                zapsign_signer_token TEXT DEFAULT '',
                assinafy_assignment_id TEXT DEFAULT '',
                sign_url TEXT DEFAULT '',
                status TEXT NOT NULL DEFAULT 'gerado'
                    CHECK (status IN ('gerado', 'enviado', 'visualizado', 'assinado', 'recusado', 'erro', 'cancelado')),
                motivo_recusa TEXT DEFAULT '',
                assinado_em DATETIME,
                drive_file_id TEXT DEFAULT '',
                arquivo_url TEXT DEFAULT '',
                pdf_assinado_url TEXT DEFAULT '',
                aviso_whatsapp_enviado_em DATETIME,
                aviso_email_enviado_em DATETIME,
                envio_email_status TEXT CHECK (envio_email_status IS NULL OR envio_email_status IN ('entregue', 'sem_email', 'falhou')),
                envio_email_em DATETIME,
                zapsign_signers_extra_json TEXT DEFAULT '{}',
                created_by INTEGER REFERENCES usuarios(id),
                created_at DATETIME DEFAULT (datetime('now','localtime')),
                updated_at DATETIME DEFAULT (datetime('now','localtime'))
            )
        ");
        $dbFresh->exec("
            INSERT INTO contratos_novo (id, oportunidade_id, venda_id, tipo, nome, campos_json, zapsign_doc_token,
                zapsign_signer_token, assinafy_assignment_id, sign_url, status, motivo_recusa, assinado_em,
                drive_file_id, arquivo_url, pdf_assinado_url, aviso_whatsapp_enviado_em, aviso_email_enviado_em,
                envio_email_status, envio_email_em, zapsign_signers_extra_json, created_by, created_at, updated_at)
            SELECT id, oportunidade_id, venda_id, tipo, nome, campos_json, zapsign_doc_token,
                zapsign_signer_token, assinafy_assignment_id, sign_url, status, motivo_recusa, assinado_em,
                drive_file_id, arquivo_url, pdf_assinado_url, aviso_whatsapp_enviado_em, aviso_email_enviado_em,
                envio_email_status, envio_email_em, zapsign_signers_extra_json, created_by, created_at, updated_at
            FROM contratos
        ");
        $dbFresh->exec('DROP TABLE contratos');
        $dbFresh->exec('ALTER TABLE contratos_novo RENAME TO contratos');
        $dbFresh->exec('CREATE INDEX IF NOT EXISTS idx_contratos_oportunidade ON contratos(oportunidade_id)');
        $dbFresh->exec('CREATE INDEX IF NOT EXISTS idx_contratos_zapsign_doc ON contratos(zapsign_doc_token)');
        $dbFresh->exec('COMMIT');
        echo "✅ contratos.status: CHECK reconstruída pra aceitar 'cancelado'\n";
    } else {
        echo "⏭️  contratos.status: CHECK já aceitava 'cancelado'\n";
    }
} catch (Throwable $e) {
    try { $dbFresh->exec('ROLLBACK'); } catch (Throwable $e2) { /* nada em aberto pra desfazer */ }
    echo "❌ contratos.status CHECK: {$e->getMessage()}\n";
} finally {
    $dbFresh = null;
}

// 02/10/2026, "teria que adicionar o CPF do usuário, preencheria CPF no
// perfil do usuário para fazer automaticamente na assinatura" — testemunha
// 1/2 do contrato passaram a ser usuários de verdade do sistema (ver
// includes/contratos.php::signatariosExtrasContrato()), precisam de CPF
// próprio pra entrar como signatário/aparecer impresso no PDF. Opcional,
// sem DEFAULT que force preenchimento — fica vazio até o usuário preencher
// no próprio perfil (admin/meu_perfil.php) ou o super_admin corrigir
// (admin/usuarios.php).
if (!colunaExiste($db, 'usuarios', 'cpf')) {
    try {
        $db->exec("ALTER TABLE usuarios ADD COLUMN cpf TEXT DEFAULT ''");
        echo "✅ usuarios.cpf: adicionada\n";
    } catch (Throwable $e) {
        echo "❌ usuarios.cpf: {$e->getMessage()}\n";
    }
} else {
    echo "⏭️  usuarios.cpf: já existia\n";
}

// Testemunha 2 do contrato — escolhida pelo responsável da negociação por
// vez (select em admin/oportunidade.php/venda.php), nunca mais um nome
// fixo configurado 1x em Configurações. Testemunha 1 NÃO precisa de coluna
// nova — é sempre o responsavel_id já existente da própria oportunidade/
// venda, lido ao vivo na hora de gerar o contrato.
if (!colunaExiste($db, 'oportunidades', 'testemunha2_usuario_id')) {
    try {
        $db->exec("ALTER TABLE oportunidades ADD COLUMN testemunha2_usuario_id INTEGER REFERENCES usuarios(id)");
        echo "✅ oportunidades.testemunha2_usuario_id: adicionada\n";
    } catch (Throwable $e) {
        echo "❌ oportunidades.testemunha2_usuario_id: {$e->getMessage()}\n";
    }
} else {
    echo "⏭️  oportunidades.testemunha2_usuario_id: já existia\n";
}

if (!colunaExiste($db, 'vendas', 'testemunha2_usuario_id')) {
    try {
        $db->exec("ALTER TABLE vendas ADD COLUMN testemunha2_usuario_id INTEGER REFERENCES usuarios(id)");
        echo "✅ vendas.testemunha2_usuario_id: adicionada\n";
    } catch (Throwable $e) {
        echo "❌ vendas.testemunha2_usuario_id: {$e->getMessage()}\n";
    }
} else {
    echo "⏭️  vendas.testemunha2_usuario_id: já existia\n";
}

// 06/10/2026 — "remover esse campo pois não [é a] favor da fastcar...
// multa por atraso nas parcelas acho fica melhor": substitui
// penalidade_atraso_texto (multa que protegia o COMPRADOR, caso a
// FASTCAR atrasasse a quitação — cláusula 13.4) por um campo NOVO, do
// lado oposto (protege a FASTCAR do atraso do COMPRADOR nas próprias
// parcelas — cláusula 12.5, ver includes/contratos_pdf.php). Coluna
// antiga nunca removida (nunca apaga dado já gravado), só parou de ser
// editada/exibida.
if (!colunaExiste($db, 'vendas', 'multa_atraso_parcelas_texto')) {
    try {
        $db->exec("ALTER TABLE vendas ADD COLUMN multa_atraso_parcelas_texto TEXT DEFAULT ''");
        echo "✅ vendas.multa_atraso_parcelas_texto: adicionada\n";
    } catch (Throwable $e) {
        echo "❌ vendas.multa_atraso_parcelas_texto: {$e->getMessage()}\n";
    }
} else {
    echo "⏭️  vendas.multa_atraso_parcelas_texto: já existia\n";
}

// 06/10/2026, "Não enviar checlist de retirada do veiculo pelo zapsiner -
// vamos fazer documento interno cliente só da uma aceite ao receber no
// email o link - termo ciente": o termo de entrega/vistoria PARA de ir
// pra assinatura eletrônica via ZapSign — nenhum código novo escreve
// mais em zapsign_doc_token/sign_url desta tabela a partir de agora, eles
// ficam só como histórico de termo já enviado assim antes dessa mudança.
// termo_status ganha o valor 'confirmado' (cliente clicou "estou ciente"
// no link recebido por e-mail) ao lado dos antigos 'assinado'/'recusado'
// (nunca removidos — histórico ZapSign continua válido). SQLite não tem
// ALTER TABLE pra CHECK constraint — mesma técnica de reconstrução já
// usada em `contratos`/`usuarios` acima; a reconstrução já introduz de
// uma vez as colunas novas do Termo Ciente (token do link público, data
// de envio, IP/navegador de quem confirmou, ressalva opcional que o
// cliente pode escrever ao aceitar). Idempotente — só reconstrói se a
// CHECK atual ainda não aceitar 'confirmado'.
//
// Conexão PRÓPRIA (`$dbFresh`), mesmo motivo já documentado na
// reconstrução de `contratos`: reconstruir usando o `$db` compartilhado
// (que já rodou dezenas de outras migrações antes dele neste mesmo
// script) falha com "database table is locked" mesmo sem transação
// aberta; isolada num processo/conexão próprio sempre funciona (WAL
// permite as duas conexões ao mesmo arquivo sem problema).
try {
    $dbFresh = new PDO('sqlite:' . DB_PATH);
    $dbFresh->exec('PRAGMA busy_timeout=15000');
    $sqlAtual = (string)$dbFresh->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='veiculo_avaliacoes'")->fetchColumn();
    if ($sqlAtual && !str_contains($sqlAtual, "'confirmado'")) {
        $dbFresh->exec('BEGIN');
        $dbFresh->exec("
            CREATE TABLE veiculo_avaliacoes_novo (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                oportunidade_id INTEGER NOT NULL REFERENCES oportunidades(id),
                venda_id INTEGER REFERENCES vendas(id),
                tipo TEXT NOT NULL CHECK (tipo IN ('compra', 'venda')),
                tipo_veiculo TEXT NOT NULL DEFAULT 'carro' CHECK (tipo_veiculo IN ('carro', 'moto')),
                avaliador_id INTEGER REFERENCES usuarios(id),
                km_atual INTEGER,
                status TEXT NOT NULL DEFAULT 'pendente' CHECK (status IN ('pendente', 'em_andamento', 'concluida')),
                observacoes_gerais TEXT DEFAULT '',
                concluida_em DATETIME,
                zapsign_doc_token TEXT DEFAULT '',
                zapsign_signer_token TEXT DEFAULT '',
                sign_url TEXT DEFAULT '',
                termo_status TEXT NOT NULL DEFAULT '' CHECK (termo_status IN ('', 'gerado', 'enviado', 'confirmado', 'assinado', 'recusado')),
                termo_assinado_em DATETIME,
                termo_ciente_token TEXT DEFAULT '',
                termo_ciente_enviado_em DATETIME,
                termo_ciente_ip TEXT DEFAULT '',
                termo_ciente_user_agent TEXT DEFAULT '',
                termo_ciente_ressalva TEXT DEFAULT '',
                drive_file_id TEXT DEFAULT '',
                arquivo_url TEXT DEFAULT '',
                created_by INTEGER REFERENCES usuarios(id),
                created_at DATETIME DEFAULT (datetime('now','localtime')),
                updated_at DATETIME DEFAULT (datetime('now','localtime'))
            )
        ");
        $dbFresh->exec("
            INSERT INTO veiculo_avaliacoes_novo (id, oportunidade_id, venda_id, tipo, tipo_veiculo, avaliador_id,
                km_atual, status, observacoes_gerais, concluida_em, zapsign_doc_token, zapsign_signer_token,
                sign_url, termo_status, termo_assinado_em, drive_file_id, arquivo_url, created_by, created_at, updated_at)
            SELECT id, oportunidade_id, venda_id, tipo, tipo_veiculo, avaliador_id,
                km_atual, status, observacoes_gerais, concluida_em, zapsign_doc_token, zapsign_signer_token,
                sign_url, termo_status, termo_assinado_em, drive_file_id, arquivo_url, created_by, created_at, updated_at
            FROM veiculo_avaliacoes
        ");
        $dbFresh->exec('DROP TABLE veiculo_avaliacoes');
        $dbFresh->exec('ALTER TABLE veiculo_avaliacoes_novo RENAME TO veiculo_avaliacoes');
        $dbFresh->exec('CREATE INDEX IF NOT EXISTS idx_veiculo_avaliacoes_oportunidade ON veiculo_avaliacoes(oportunidade_id)');
        $dbFresh->exec('CREATE INDEX IF NOT EXISTS idx_veiculo_avaliacoes_venda ON veiculo_avaliacoes(venda_id)');
        $dbFresh->exec('CREATE INDEX IF NOT EXISTS idx_veiculo_avaliacoes_avaliador ON veiculo_avaliacoes(avaliador_id)');
        $dbFresh->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_veiculo_avaliacoes_termo_ciente_token ON veiculo_avaliacoes(termo_ciente_token) WHERE termo_ciente_token != ''");
        $dbFresh->exec('COMMIT');
        echo "✅ veiculo_avaliacoes: CHECK reconstruída ('confirmado') + colunas do Termo Ciente adicionadas\n";
    } else {
        echo "⏭️  veiculo_avaliacoes: já tinha o Termo Ciente\n";
    }
} catch (Throwable $e) {
    try { $dbFresh->exec('ROLLBACK'); } catch (Throwable $e2) { /* nada em aberto pra desfazer */ }
    echo "❌ veiculo_avaliacoes CHECK/Termo Ciente: {$e->getMessage()}\n";
} finally {
    $dbFresh = null;
}

// 08/10/2026, assinatura presencial na retirada do veículo — "possivel
// cleinte assinar retirada do veiculo no celular mesmo campo assinar
// tela... o avalista mostra abre campo ele assina". Complementa o Termo
// Ciente por link (ver includes/veiculo_avaliacoes.php::confirmarTermoCientePresencial()):
// o avaliador mostra a tela e o comprador desenha a assinatura com o
// dedo direto em admin/avaliacao.php, sem precisar de e-mail.
foreach ([
    ['termo_ciente_canal', "ALTER TABLE veiculo_avaliacoes ADD COLUMN termo_ciente_canal TEXT DEFAULT '' CHECK (termo_ciente_canal IN ('', 'link', 'presencial'))"],
    ['termo_ciente_assinatura_drive_file_id', "ALTER TABLE veiculo_avaliacoes ADD COLUMN termo_ciente_assinatura_drive_file_id TEXT DEFAULT ''"],
    ['termo_ciente_assinatura_arquivo_url', "ALTER TABLE veiculo_avaliacoes ADD COLUMN termo_ciente_assinatura_arquivo_url TEXT DEFAULT ''"],
    // 28/11/2026, cláusula opcional de responsabilidade do comprador no termo.
    ['termo_clausula_responsabilidade', "ALTER TABLE veiculo_avaliacoes ADD COLUMN termo_clausula_responsabilidade INTEGER DEFAULT 1"],
    // 10/12/2026, manutenção obrigatória (óleo/filtro/câmbio) + garantia de
    // motor e câmbio validada pelo comprovante mandado na Ouvidoria.
    ['termo_manutencao_json', "ALTER TABLE veiculo_avaliacoes ADD COLUMN termo_manutencao_json TEXT DEFAULT ''"],
    ['garantia_status', "ALTER TABLE veiculo_avaliacoes ADD COLUMN garantia_status TEXT DEFAULT ''"],
    ['garantia_comprovante_msg_id', "ALTER TABLE veiculo_avaliacoes ADD COLUMN garantia_comprovante_msg_id INTEGER"],
    ['garantia_comprovante_em', "ALTER TABLE veiculo_avaliacoes ADD COLUMN garantia_comprovante_em DATETIME"],
    ['garantia_validada_em', "ALTER TABLE veiculo_avaliacoes ADD COLUMN garantia_validada_em DATETIME"],
    ['garantia_validada_por', "ALTER TABLE veiculo_avaliacoes ADD COLUMN garantia_validada_por INTEGER"],
    ['garantia_obs', "ALTER TABLE veiculo_avaliacoes ADD COLUMN garantia_obs TEXT DEFAULT ''"],
] as [$coluna, $sql]) {
    if (!colunaExiste($db, 'veiculo_avaliacoes', $coluna)) {
        try {
            $db->exec($sql);
            echo "✅ veiculo_avaliacoes.{$coluna}: adicionada\n";
        } catch (Throwable $e) {
            echo "❌ veiculo_avaliacoes.{$coluna}: {$e->getMessage()}\n";
        }
    } else {
        echo "⏭️  veiculo_avaliacoes.{$coluna}: já existia\n";
    }
}

// 15/10/2026, "ajuda construir qualificação da ia para venda fazer
// cliente agentdar visita na fastcar" — nova meta explícita da
// qualificação de vendas: confirmar que o comprador vem presencialmente
// à Fastcar ver os veículos. Mesmo tri-state de aceita_ligacao_consultor
// (ver includes/ia_qualificacao_vendas.php), nunca CHECK constraint
// (aceita valor NULL/0/1 cru, igual o original em oportunidades).
foreach ([
    ['aceita_visitar_fastcar', 'ALTER TABLE vendas ADD COLUMN aceita_visitar_fastcar INTEGER'],
    ['visita_dia_horario_texto', "ALTER TABLE vendas ADD COLUMN visita_dia_horario_texto TEXT DEFAULT ''"],
    ['visita_confirmada_em', 'ALTER TABLE vendas ADD COLUMN visita_confirmada_em DATETIME'],
] as [$coluna, $sql]) {
    if (!colunaExiste($db, 'vendas', $coluna)) {
        try {
            $db->exec($sql);
            echo "✅ vendas.{$coluna}: adicionada\n";
        } catch (Throwable $e) {
            echo "❌ vendas.{$coluna}: {$e->getMessage()}\n";
        }
    } else {
        echo "⏭️  vendas.{$coluna}: já existia\n";
    }
}

// 22/10/2026, "ideia que ia qualifique faça o agendamento aqui na
// fastcar" + "vim até local e cliente confirmar" — 2 campos novos e
// independentes sobre a visita presencial: visita_data_resolvida (data
// real calculada pela IA a partir de visita_dia_horario_texto, nunca
// substitui o texto livre, ver includes/ia_qualificacao_vendas.php) e
// visita_compareceu_em (marcação manual do vendedor quando o cliente
// chega de verdade, confirmado via AskUserQuestion como botão manual).
foreach ([
    ['visita_data_resolvida', "ALTER TABLE vendas ADD COLUMN visita_data_resolvida TEXT DEFAULT ''"],
    ['visita_compareceu_em', 'ALTER TABLE vendas ADD COLUMN visita_compareceu_em DATETIME'],
    ['tipo_veiculo_interesse', 'ALTER TABLE vendas ADD COLUMN tipo_veiculo_interesse TEXT'],
    ['categoria_veiculo_interesse', 'ALTER TABLE vendas ADD COLUMN categoria_veiculo_interesse TEXT'],
    ['ano_veiculo_interesse', 'ALTER TABLE vendas ADD COLUMN ano_veiculo_interesse INTEGER'],
    // 17/11/2026 — lembrete da visita pedido pelo cliente (includes/lembrete_visitas.php)
    ['lembrete_visita_pedido_em', 'ALTER TABLE vendas ADD COLUMN lembrete_visita_pedido_em DATETIME'],
    ['lembrete_visita_telefone', "ALTER TABLE vendas ADD COLUMN lembrete_visita_telefone TEXT DEFAULT ''"],
    ['lembrete_visita_enviado_para', "ALTER TABLE vendas ADD COLUMN lembrete_visita_enviado_para TEXT DEFAULT ''"],
    ['lembrete_visita_resposta', "ALTER TABLE vendas ADD COLUMN lembrete_visita_resposta TEXT DEFAULT ''"],
] as [$coluna, $sql]) {
    if (!colunaExiste($db, 'vendas', $coluna)) {
        try {
            $db->exec($sql);
            echo "✅ vendas.{$coluna}: adicionada\n";
        } catch (Throwable $e) {
            echo "❌ vendas.{$coluna}: {$e->getMessage()}\n";
        }
    } else {
        echo "⏭️  vendas.{$coluna}: já existia\n";
    }
}

// 24/10/2026, "ta faltando o crm preenchido" — vendas.etapa ganha
// 'crm_preenchido' (IA qualificou, esperando o vendedor assumir), igual
// compra. SQLite não muda CHECK com ALTER: reconstrói a tabela a partir do
// SQL ATUAL dela (sqlite_master), só trocando a lista da CHECK — preserva
// toda coluna adicionada ao longo do tempo sem precisar listar uma por uma,
// e recria os índices exatamente como estavam. Conexão própria
// ($dbFresh), mesma lição das outras reconstruções deste arquivo.
try {
    $sqlAtual = (string)$db->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='vendas'")->fetchColumn();
    $checkAntigo = "'qualificacao_ia', 'negociacao'";
    if ($sqlAtual && !str_contains($sqlAtual, "'crm_preenchido'") && str_contains($sqlAtual, $checkAntigo)) {
        $dbFresh = new PDO('sqlite:' . DB_PATH);
        $dbFresh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $dbFresh->exec('PRAGMA busy_timeout=15000');
        $indices = $dbFresh->query("SELECT sql FROM sqlite_master WHERE type='index' AND tbl_name='vendas' AND sql IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
        $sqlNovo = str_replace($checkAntigo, "'qualificacao_ia', 'crm_preenchido', 'negociacao'", $sqlAtual);
        $sqlNovo = preg_replace('/^CREATE TABLE\s+"?vendas"?/i', 'CREATE TABLE vendas_novo', $sqlNovo, 1);
        $dbFresh->exec('BEGIN');
        $dbFresh->exec($sqlNovo);
        $dbFresh->exec('INSERT INTO vendas_novo SELECT * FROM vendas');
        $dbFresh->exec('DROP TABLE vendas');
        $dbFresh->exec('ALTER TABLE vendas_novo RENAME TO vendas');
        foreach ($indices as $idx) $dbFresh->exec($idx);
        $dbFresh->exec('COMMIT');
        echo "✅ vendas.etapa: CHECK reconstruída pra aceitar 'crm_preenchido'\n";
    } else {
        echo "⏭️  vendas.etapa (crm_preenchido): já existia\n";
    }
} catch (Throwable $e) {
    try { if (isset($dbFresh)) $dbFresh->exec('ROLLBACK'); } catch (Throwable $e2) {}
    echo "❌ vendas.etapa (crm_preenchido): {$e->getMessage()}\n";
}

// 24/10/2026, "esses pelo ZapSign fica oculto" — 1x só: oculta do estoque
// todo carro migrado do ZapSign (CRM antigo, já vendido). Roda uma vez
// (flag em config) — se alguém mostrar de novo depois, não re-oculta.
try {
    if (getConfig('migracao_ocultar_zapsign_feita') !== '1') {
        $dbOz = getDB();
        $stOz = $dbOz->prepare("
            UPDATE oportunidades SET oculto_estoque = 1,
                   oculto_estoque_motivo = 'Migrado do ZapSign (CRM antigo) — já vendido'
            WHERE etapa = 'fechado' AND COALESCE(oculto_estoque, 0) = 0
              AND id IN (SELECT oportunidade_id FROM contratos WHERE tipo = 'compra'
                         AND (campos_json LIKE '%importado_zapsign%' OR nome LIKE 'Contrato importado da ZapSign%'))
        ");
        $stOz->execute();
        setConfig('migracao_ocultar_zapsign_feita', '1');
        echo "✅ estoque: {$stOz->rowCount()} carro(s) migrado(s) do ZapSign ocultado(s)\n";
    } else {
        echo "⏭️  estoque: ocultar migrados do ZapSign já foi feito\n";
    }
} catch (Throwable $e) {
    echo "❌ estoque (ocultar migrados ZapSign): {$e->getMessage()}\n";
}

// 27/10/2026, "campo tabela FIPE usando a API PlacaFIPE... no contrato de
// compra vai ser ref. Serve mostrando histórico do veículo".
try {
    $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS fipe_consultas (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    oportunidade_id INTEGER NOT NULL REFERENCES oportunidades(id),
    placa TEXT DEFAULT '',
    valor REAL NOT NULL,
    codigo_fipe TEXT DEFAULT '',
    descricao TEXT DEFAULT '',
    mes_referencia TEXT DEFAULT '',
    usuario_id INTEGER REFERENCES usuarios(id),
    created_at DATETIME DEFAULT (datetime('now','localtime'))
);
CREATE INDEX IF NOT EXISTS idx_fipe_consultas_oportunidade ON fipe_consultas(oportunidade_id);
CREATE INDEX IF NOT EXISTS idx_fipe_consultas_placa ON fipe_consultas(placa);
SQL);
    echo "✅ fipe_consultas: tabela pronta\n";
} catch (Throwable $e) {
    echo "❌ fipe_consultas: {$e->getMessage()}\n";
}

// 30/10/2026, "quando fazemos contrato de venda registra como lead — na
// compra também": oportunidade criada à mão não conta como lead novo.
if (!colunaExiste($db, 'oportunidades', 'origem')) {
    try {
        $db->exec("ALTER TABLE oportunidades ADD COLUMN origem TEXT NOT NULL DEFAULT 'whatsapp'");
        // Backfill: criada à mão (histórico) ou cliente que nunca escreveu no WhatsApp.
        $n = $db->exec("UPDATE oportunidades SET origem = 'manual' WHERE
            EXISTS (SELECT 1 FROM oportunidade_historico h WHERE h.oportunidade_id = oportunidades.id
                    AND (h.observacao LIKE 'Oportunidade criada manualmente%' OR h.observacao LIKE 'Veículo cadastrado manualmente%' OR h.observacao LIKE 'Importad%'))
            OR NOT EXISTS (SELECT 1 FROM clientes c JOIN whatsapp_mensagens m ON m.telefone = c.telefone AND m.direcao = 'in'
                           WHERE c.id = oportunidades.cliente_id)");
        echo "✅ oportunidades.origem: adicionada ({$n} marcadas como manual)\n";
    } catch (Throwable $e) {
        echo "❌ oportunidades.origem: {$e->getMessage()}\n";
    }
} else {
    echo "⏭️  oportunidades.origem: já existia\n";
}

// 29/10/2026, "verificar se inbox da compra/venda está misturando": cada
// mensagem guarda o canal. Backfill: telefone que só existe como comprador
// de venda → 'vendas'; telefone que é cliente de compra E comprador → cada
// mensagem vai pro negócio (oportunidade ou venda) mais recente aberto antes
// dela. O resto continua 'compra' (inclui financeiro antigo, sem como saber).
if (!colunaExiste($db, 'whatsapp_mensagens', 'canal')) {
    try {
        $db->exec("ALTER TABLE whatsapp_mensagens ADD COLUMN canal TEXT NOT NULL DEFAULT 'compra'");
        $n1 = $db->exec("UPDATE whatsapp_mensagens SET canal = 'vendas'
            WHERE telefone IN (SELECT comprador_telefone FROM vendas WHERE COALESCE(comprador_telefone,'') != '')
              AND telefone NOT IN (SELECT telefone FROM clientes)");
        $n2 = $db->exec("UPDATE whatsapp_mensagens SET canal = 'vendas'
            WHERE telefone IN (SELECT comprador_telefone FROM vendas WHERE COALESCE(comprador_telefone,'') != '')
              AND telefone IN (SELECT telefone FROM clientes)
              AND COALESCE((SELECT MAX(v.created_at) FROM vendas v WHERE v.comprador_telefone = whatsapp_mensagens.telefone AND v.created_at <= whatsapp_mensagens.created_at), '')
                > COALESCE((SELECT MAX(o.created_at) FROM oportunidades o JOIN clientes c ON c.id = o.cliente_id
                            WHERE c.telefone = whatsapp_mensagens.telefone AND o.created_at <= whatsapp_mensagens.created_at), '')");
        echo "✅ whatsapp_mensagens.canal: adicionada ({$n1} só-venda + {$n2} de quem está nos dois funis marcadas como vendas)\n";
    } catch (Throwable $e) {
        echo "❌ whatsapp_mensagens.canal: {$e->getMessage()}\n";
    }
} else {
    echo "⏭️  whatsapp_mensagens.canal: já existia\n";
}
try { $db->exec("CREATE INDEX IF NOT EXISTS idx_wpp_canal_tel ON whatsapp_mensagens(canal, telefone, id)"); } catch (Throwable $e) {}

echo "\n🎉 Migração concluída.\n";

// 04/11/2026, "quando cancela contrato carro tem voltar para estoque" —
// 1x só: carro cuja(s) venda(s) foram TODAS canceladas mas continuou
// oculto do estoque volta a aparecer (daqui pra frente mudarEtapaVenda()
// já faz isso sozinho). Cadastro duplicado nunca reaparece.
try {
    if (getConfig('migracao_estoque_vendas_canceladas_feita') !== '1') {
        $dbEc = getDB();
        $idsEc = $dbEc->query("
            SELECT id FROM oportunidades
            WHERE etapa = 'fechado' AND COALESCE(oculto_estoque, 0) = 1
              AND COALESCE(oculto_estoque_motivo, '') NOT LIKE 'Cadastro duplicado%'
              AND EXISTS (SELECT 1 FROM vendas v WHERE v.oportunidade_id = oportunidades.id)
              AND NOT EXISTS (SELECT 1 FROM vendas v WHERE v.oportunidade_id = oportunidades.id AND v.etapa != 'cancelada')
        ")->fetchAll(PDO::FETCH_COLUMN);
        $insEc = $dbEc->prepare("INSERT INTO oportunidade_historico (oportunidade_id, etapa_anterior, etapa_nova, observacao) VALUES (?, 'fechado', 'fechado', 'Venda cancelada — veículo voltou pro estoque (correção automática)')");
        foreach ($idsEc as $idEc) $insEc->execute([(int)$idEc]);
        $stEc = $dbEc->prepare("
            UPDATE oportunidades SET oculto_estoque = 0, oculto_estoque_motivo = '', updated_at = datetime('now','localtime')
            WHERE etapa = 'fechado' AND COALESCE(oculto_estoque, 0) = 1
              AND COALESCE(oculto_estoque_motivo, '') NOT LIKE 'Cadastro duplicado%'
              AND EXISTS (SELECT 1 FROM vendas v WHERE v.oportunidade_id = oportunidades.id)
              AND NOT EXISTS (SELECT 1 FROM vendas v WHERE v.oportunidade_id = oportunidades.id AND v.etapa != 'cancelada')
        ");
        $stEc->execute();
        setConfig('migracao_estoque_vendas_canceladas_feita', '1');
        echo "✅ estoque: {$stEc->rowCount()} carro(s) com venda cancelada voltaram pro estoque\n";
    }
} catch (Throwable $e) {
    echo "❌ estoque (vendas canceladas): {$e->getMessage()}\n";
}

// 06/11/2026, "porque lead de venda chega no inbox consultores" — 1x só:
// conversas de quem foi encaminhado pra vendas (ou já é lead de vendas sem
// compra ativa) saem do WhatsApp Box dos consultores e vão pro WhatsApp
// Vendas. Daqui pra frente moverMensagensCompraParaVendas() faz sozinho.
try {
    if (getConfig('migracao_msgs_lead_venda_canal_feita') !== '1') {
        require_once __DIR__ . '/../includes/oportunidades.php';
        $dbMv = getDB();
        $totalMv = 0;
        $ops = $dbMv->query("SELECT o.created_at, c.telefone FROM oportunidades o JOIN clientes c ON c.id = o.cliente_id
            WHERE o.etapa IN ('perdido','sem_perfil') AND o.motivo_perda LIKE 'Quer comprar ve%'")->fetchAll();
        foreach ($ops as $r) $totalMv += moverMensagensCompraParaVendas((string)$r['telefone'], (string)$r['created_at']);
        $ph = implode(',', array_fill(0, count(ETAPAS_ATIVAS), '?'));
        $stV = $dbMv->prepare("SELECT v.comprador_telefone AS telefone, MIN(v.created_at) AS desde FROM vendas v
            WHERE v.origem = 'whatsapp' AND COALESCE(v.comprador_telefone, '') != ''
              AND NOT EXISTS (SELECT 1 FROM oportunidades o JOIN clientes c ON c.id = o.cliente_id
                              WHERE c.telefone = v.comprador_telefone AND o.etapa IN ({$ph}))
              AND NOT EXISTS (SELECT 1 FROM oportunidades o JOIN clientes c ON c.id = o.cliente_id
                              WHERE c.telefone = v.comprador_telefone AND o.created_at >= v.created_at
                                AND COALESCE(o.motivo_perda, '') NOT LIKE 'Quer comprar ve%')
            GROUP BY v.comprador_telefone");
        $stV->execute(ETAPAS_ATIVAS);
        foreach ($stV->fetchAll() as $r) $totalMv += moverMensagensCompraParaVendas((string)$r['telefone'], (string)$r['desde']);
        setConfig('migracao_msgs_lead_venda_canal_feita', '1');
        echo "✅ WhatsApp: {$totalMv} mensagem(ns) de lead de venda saíram do inbox de compra pro de vendas\n";
    }
} catch (Throwable $e) {
    echo "❌ WhatsApp (mensagens de lead de venda): {$e->getMessage()}\n";
}

// 07/11/2026, "deixa uma opção para foto de destaque do veículo".
try {
    if (!colunaExiste($db, 'veiculo_midias_revenda', 'destaque')) {
        $db->exec("ALTER TABLE veiculo_midias_revenda ADD COLUMN destaque INTEGER NOT NULL DEFAULT 0");
        echo "✅ veiculo_midias_revenda.destaque\n";
    } else {
        echo "⏭️  veiculo_midias_revenda.destaque: já existia\n";
    }
} catch (Throwable $e) {
    echo "❌ veiculo_midias_revenda.destaque: {$e->getMessage()}\n";
}

// 10/11/2026 — registro de entrega dos avisos de lead quente (admin/avisos_lead_quente.php).
try {
    $db->exec("CREATE TABLE IF NOT EXISTS aviso_lead_quente_envios (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        ref_tipo TEXT NOT NULL,
        ref_id INTEGER NOT NULL,
        motivo TEXT NOT NULL DEFAULT 'quente',
        destinatario TEXT NOT NULL DEFAULT '',
        telefone TEXT NOT NULL DEFAULT '',
        status TEXT NOT NULL DEFAULT 'enviado',
        erro TEXT NOT NULL DEFAULT '',
        wa_message_id TEXT NOT NULL DEFAULT '',
        enviado_em DATETIME DEFAULT (datetime('now','localtime')),
        entregue_em DATETIME,
        lido_em DATETIME
    )");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_aviso_quente_ref ON aviso_lead_quente_envios(ref_tipo, ref_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_aviso_quente_enviado ON aviso_lead_quente_envios(enviado_em)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_aviso_quente_wa ON aviso_lead_quente_envios(wa_message_id)");
    echo "✅ aviso_lead_quente_envios: tabela pronta\n";
} catch (Throwable $e) {
    echo "❌ aviso_lead_quente_envios: {$e->getMessage()}\n";
}

// 19/11/2026 — canal da Ouvidoria (assunto por conversa + IA pausada).
try {
    $db->exec("
        CREATE TABLE IF NOT EXISTS ouvidoria_conversas (
            telefone TEXT PRIMARY KEY,
            nome TEXT NOT NULL DEFAULT '',
            assunto TEXT NOT NULL DEFAULT '',
            ia_pausada INTEGER NOT NULL DEFAULT 0,
            ultima_auto_assunto TEXT NOT NULL DEFAULT '',
            ultima_auto_em DATETIME,
            updated_at DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
        )
    ");
    foreach (['oportunidade_id', 'venda_id'] as $colOuv) {
        try { $db->exec("ALTER TABLE ouvidoria_conversas ADD COLUMN {$colOuv} INTEGER"); } catch (Throwable $e) {
            if (!str_contains($e->getMessage(), 'duplicate column name')) throw $e;
        }
    }
    echo "✅ ouvidoria_conversas: tabela pronta\n";
} catch (Throwable $e) {
    echo "❌ ouvidoria_conversas: {$e->getMessage()}\n";
}

// 21/11/2026 — tela de Cobranças (eventos de envio e comprovante).
try {
    $db->exec("CREATE TABLE IF NOT EXISTS cobranca_eventos (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    tipo TEXT NOT NULL CHECK (tipo IN ('envio','comprovante')),
    origem TEXT NOT NULL DEFAULT '',
    telefone TEXT NOT NULL,
    nome TEXT NOT NULL DEFAULT '',
    lancamento_id INTEGER,
    venda_id INTEGER,
    valor REAL,
    itens INTEGER,
    bate_lancamento_id INTEGER,
    mensagem_id INTEGER,
    usuario_id INTEGER,
    created_at DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_cobranca_eventos_tel ON cobranca_eventos(telefone, created_at)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_cobranca_eventos_data ON cobranca_eventos(created_at)");
    echo "✅ cobranca_eventos: tabela pronta\n";
} catch (Throwable $e) {
    echo "❌ cobranca_eventos: {$e->getMessage()}\n";
}

// 20/11/2026 — tickets da Ouvidoria.
try {
    $db->exec("
        CREATE TABLE IF NOT EXISTS ouvidoria_tickets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            protocolo TEXT NOT NULL DEFAULT '',
            telefone TEXT NOT NULL,
            nome TEXT NOT NULL DEFAULT '',
            assunto TEXT NOT NULL DEFAULT 'outro',
            status TEXT NOT NULL DEFAULT 'aberto' CHECK (status IN ('aberto','em_atendimento','resolvido')),
            resumo TEXT NOT NULL DEFAULT '',
            venda_id INTEGER,
            oportunidade_id INTEGER,
            aberto_em DATETIME NOT NULL DEFAULT (datetime('now','localtime')),
            primeira_resposta_em DATETIME,
            resolvido_em DATETIME,
            resolvido_por INTEGER REFERENCES usuarios(id),
            resolucao TEXT NOT NULL DEFAULT '',
            notificado_em DATETIME,
            notificado_por INTEGER REFERENCES usuarios(id),
            updated_at DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
        )
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_ouv_tickets_tel ON ouvidoria_tickets(telefone, status)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_ouv_tickets_status ON ouvidoria_tickets(status, aberto_em)");
    foreach (["urgente INTEGER NOT NULL DEFAULT 0", "placa TEXT NOT NULL DEFAULT ''", "data_ref DATE", "saudacao_enviada_em DATETIME", "veiculo_oportunidade_id INTEGER"] as $colDef) {
        try { $db->exec("ALTER TABLE ouvidoria_tickets ADD COLUMN {$colDef}"); } catch (Throwable $e) { /* já existe */ }
    }
    // 21/11/2026 — protocolo já mandado antes desta coluna existir: marca, pra nunca repetir.
    $db->exec("UPDATE ouvidoria_tickets SET saudacao_enviada_em = aberto_em WHERE saudacao_enviada_em IS NULL
        AND EXISTS (SELECT 1 FROM whatsapp_mensagens m WHERE m.telefone = ouvidoria_tickets.telefone AND m.canal = 'ouvidoria'
                    AND m.direcao = 'out' AND m.mensagem LIKE '%' || ouvidoria_tickets.protocolo || '%')");
    // 21/11/2026 — "Você" veio do pushName de mensagem NOSSA (histórico importado): nunca é o nome do cliente.
    foreach (['ouvidoria_conversas', 'ouvidoria_tickets'] as $tb) {
        $db->exec("UPDATE {$tb} SET nome = '' WHERE TRIM(nome) IN ('Você','você','Voce','voce','VOCÊ','VOCE','You','you','Eu','eu')");
    }
    // 20/11/2026 — "cada mensagem gera protocolo": junta os tickets abertos
    // repetidos da mesma conversa no mais antigo (o 1º protocolo que o cliente
    // recebeu). Os outros viram resolvidos com a nota; nada é apagado.
    $repet = $db->query("SELECT telefone FROM ouvidoria_tickets WHERE status != 'resolvido' GROUP BY telefone HAVING COUNT(*) > 1")->fetchAll(PDO::FETCH_COLUMN);
    $juntados = 0;
    foreach ($repet as $telRep) {
        $stT = $db->prepare("SELECT * FROM ouvidoria_tickets WHERE telefone = ? AND status != 'resolvido' ORDER BY id");
        $stT->execute([$telRep]);
        $ts = $stT->fetchAll();
        $manter = array_shift($ts);
        $resumo = (string)$manter['resumo'];
        $urg = (int)$manter['urgente'];
        $assuntoM = (string)$manter['assunto'];
        foreach ($ts as $tx) {
            $urg = max($urg, (int)$tx['urgente']);
            if ($assuntoM === 'outro' && $tx['assunto'] !== 'outro') $assuntoM = (string)$tx['assunto'];
            if ($tx['resumo'] !== '' && !str_contains($resumo, (string)$tx['resumo'])) $resumo = mb_substr(($resumo !== '' ? $resumo . ' | ' : '') . $tx['resumo'], 0, 600);
            $db->prepare("UPDATE ouvidoria_tickets SET status = 'resolvido', resolvido_em = datetime('now','localtime'), resolucao = ?, updated_at = datetime('now','localtime') WHERE id = ?")
               ->execute(['Juntado ao protocolo ' . $manter['protocolo'] . ' (mesma conversa).', $tx['id']]);
            $juntados++;
        }
        $db->prepare("UPDATE ouvidoria_tickets SET resumo = ?, urgente = ?, assunto = ?, updated_at = datetime('now','localtime') WHERE id = ?")
           ->execute([$resumo, $urg, $assuntoM, $manter['id']]);
    }
    if ($juntados) echo "✅ ouvidoria_tickets: {$juntados} ticket(s) repetido(s) juntado(s) no protocolo mais antigo da conversa\n";
    echo "✅ ouvidoria_tickets: tabela pronta\n";
} catch (Throwable $e) {
    echo "❌ ouvidoria_tickets: {$e->getMessage()}\n";
}

// 20/11/2026 — cartão de ponto.
try {
    $db->exec("CREATE TABLE IF NOT EXISTS ponto_registros (
        id INTEGER PRIMARY KEY AUTOINCREMENT, usuario_id INTEGER NOT NULL, data DATE NOT NULL,
        entrada DATETIME, ultima_atividade DATETIME, saida DATETIME, ip_entrada TEXT DEFAULT '',
        falta INTEGER DEFAULT 0, falta_motivo TEXT DEFAULT '', falta_por INTEGER, falta_em DATETIME,
        created_at DATETIME DEFAULT (datetime('now','localtime')), updated_at DATETIME DEFAULT (datetime('now','localtime')),
        UNIQUE (usuario_id, data))");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_ponto_data ON ponto_registros(data)");
    echo "✅ ponto_registros: tabela ok\n";
} catch (Throwable $e) {
    echo "❌ ponto_registros: {$e->getMessage()}\n";
}

// 20/11/2026, "ele da categoria venda pasta venda não pasta compra" — veículo
// cadastrado à mão (Estoque/Vendas/Vistoria) vai pra Frota mas não é compra de
// consultor. Marca os já cadastrados: histórico "cadastrado manualmente direto
// na frota", fora das importações (CRM antigo / contrato de compra da ZapSign).
try {
    if (!colunaExiste($db, 'oportunidades', 'sem_compra')) {
        $db->exec("ALTER TABLE oportunidades ADD COLUMN sem_compra INTEGER DEFAULT 0");
        $n = $db->exec("UPDATE oportunidades SET sem_compra = 1
            WHERE EXISTS (SELECT 1 FROM oportunidade_historico h WHERE h.oportunidade_id = oportunidades.id AND h.observacao LIKE 'Veículo cadastrado manualmente direto na frota%')
              AND NOT EXISTS (SELECT 1 FROM oportunidade_historico h WHERE h.oportunidade_id = oportunidades.id
                              AND (h.observacao LIKE 'Importado do CRM antigo%' OR h.observacao LIKE 'Cadastrado manualmente — cliente fechou%'))
              AND NOT EXISTS (SELECT 1 FROM contratos c WHERE c.oportunidade_id = oportunidades.id AND c.tipo = 'compra')");
        echo "✅ oportunidades.sem_compra: criada ({$n} veículo(s) de cadastro manual marcados)\n";
    } else {
        echo "⏭️  oportunidades.sem_compra: já existia\n";
    }
} catch (Throwable $e) {
    echo "❌ oportunidades.sem_compra: {$e->getMessage()}\n";
}

// 19/11/2026 — carro reserva (includes/carro_reserva.php).
try {
    $db->exec("CREATE TABLE IF NOT EXISTS veiculo_reservas (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    venda_id INTEGER NOT NULL REFERENCES vendas(id),
    oportunidade_original_id INTEGER NOT NULL REFERENCES oportunidades(id),
    oportunidade_reserva_id INTEGER NOT NULL REFERENCES oportunidades(id),
    tipo TEXT NOT NULL CHECK (tipo IN ('temporario', 'definitivo')),
    motivo TEXT DEFAULT '',
    prazo_devolucao DATE,
    km_entrega INTEGER,
    combustivel_entrega TEXT DEFAULT '',
    obs_entrega TEXT DEFAULT '',
    status TEXT NOT NULL DEFAULT 'pendente' CHECK (status IN ('pendente', 'ativa', 'concluida', 'devolvida', 'cancelada')),
    assinado_em DATETIME,
    assinatura_ip TEXT DEFAULT '',
    assinatura_user_agent TEXT DEFAULT '',
    termo_drive_file_id TEXT DEFAULT '',
    termo_arquivo_url TEXT DEFAULT '',
    assinatura_drive_file_id TEXT DEFAULT '',
    assinatura_arquivo_url TEXT DEFAULT '',
    assinado_registrado_por INTEGER REFERENCES usuarios(id),
    devolvido_em DATE,
    km_devolucao INTEGER,
    combustivel_devolucao TEXT DEFAULT '',
    obs_devolucao TEXT DEFAULT '',
    devolvido_registrado_por INTEGER REFERENCES usuarios(id),
    criado_por INTEGER REFERENCES usuarios(id),
    created_at DATETIME DEFAULT (datetime('now','localtime')),
    updated_at DATETIME DEFAULT (datetime('now','localtime'))
);");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_veiculo_reservas_venda ON veiculo_reservas(venda_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_veiculo_reservas_reserva ON veiculo_reservas(oportunidade_reserva_id, status)");
    echo "✅ veiculo_reservas: tabela ok\n";
} catch (Throwable $e) {
    echo "❌ veiculo_reservas: {$e->getMessage()}\n";
}

// 09/11/2026 — rede de segurança: as reconstruções antigas de tabela (CHECK de
// usuarios.perfil etc.) copiam uma lista FIXA de colunas e, num banco bem
// antigo (backup restaurado), apagavam colunas que o loop $migracoes do topo
// tinha acabado de criar (achado: usuarios.faltou_em/acesso_liberado_ate/
// pode_avaliar). Repassa o loop no final — "duplicate column name" = já existe.
foreach ($migracoes as $nome => $sql) {
    try {
        $db->exec($sql);
        echo "✅ {$nome}: recriada (tinha sumido numa reconstrução de tabela)\n";
    } catch (Throwable $e) {
        if (!str_contains($e->getMessage(), 'duplicate column name')) {
            echo "❌ {$nome} (repasse): {$e->getMessage()}\n";
        }
    }
}

// 30/11/2026, venda #127 — o vínculo automático com o Asaas cancelava as
// parcelas locais quando o cliente só tinha a cobrança avulsa do Pix da
// entrada (não uma parcela). A venda ficava sem parcela nenhuma. Devolve
// pra 'pendente' o último lote de parcelas locais canceladas das vendas
// fechadas que ficaram sem parcela ativa e foram vinculadas assim.
try {
    $afetadas = $db->query("
        SELECT v.id, v.parcelamento_qtd_parcelas AS qtd FROM vendas v
        WHERE v.etapa = 'vendido'
          AND EXISTS (SELECT 1 FROM venda_historico h WHERE h.venda_id = v.id AND h.observacao LIKE '%vinculado automaticamente%')
          AND NOT EXISTS (SELECT 1 FROM fin_lancamentos l WHERE l.venda_id = v.id AND l.parcela_numero > 0 AND l.status != 'cancelado')
          AND NOT EXISTS (SELECT 1 FROM fin_lancamentos l WHERE l.venda_id = v.id AND l.origem = 'asaas' AND l.parcela_numero > 0)
          AND EXISTS (SELECT 1 FROM fin_lancamentos l WHERE l.venda_id = v.id AND l.parcela_numero > 0 AND l.status = 'cancelado' AND COALESCE(l.origem,'') != 'asaas')
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($afetadas as $af) {
        $ult = $db->prepare("SELECT MAX(updated_at) FROM fin_lancamentos WHERE venda_id = ? AND parcela_numero > 0 AND status = 'cancelado' AND COALESCE(origem,'') != 'asaas'");
        $ult->execute([$af['id']]);
        $quando = $ult->fetchColumn();
        $up = $db->prepare("UPDATE fin_lancamentos SET status = 'pendente', updated_at = datetime('now','localtime')
            WHERE venda_id = ? AND parcela_numero > 0 AND status = 'cancelado' AND COALESCE(origem,'') != 'asaas' AND updated_at = ?
              AND (? IS NULL OR parcela_total = ?)");
        $up->execute([$af['id'], $quando, $af['qtd'], $af['qtd']]);
        if ($up->rowCount()) {
            $db->prepare("INSERT INTO venda_historico (venda_id, etapa_anterior, etapa_nova, responsavel_id, observacao) VALUES (?, 'vendido', 'vendido', NULL, ?)")
               ->execute([$af['id'], $up->rowCount() . " parcela(s) do sistema reativada(s) — tinham sido canceladas por engano ao vincular o cliente do Asaas (só o Pix da entrada estava lá)."]);
            echo "✅ venda #{$af['id']}: {$up->rowCount()} parcela(s) reativada(s)\n";
        }
    }
} catch (Throwable $e) {
    echo "❌ reativar parcelas canceladas no vínculo Asaas: {$e->getMessage()}\n";
}

// 09/12/2026, "pasta dela está fechada" (Jéssica fora do ranking de
// fechamentos, comissão no nome de quem clicou em fechar): o fechamento é
// do dono do lead. Corrige pastas já fechadas por outra pessoa — só quando
// o responsável é consultor. Comissão ainda NÃO paga muda pro colaborador
// do responsável (se ele tiver um ativo); paga nunca é tocada.
try {
    $ops = $db->query("
        SELECT o.id, o.responsavel_id, o.fechado_por, u.nome AS resp_nome, uf.nome AS fech_nome
        FROM oportunidades o
        JOIN usuarios u ON u.id = o.responsavel_id AND u.perfil = 'consultor'
        LEFT JOIN usuarios uf ON uf.id = o.fechado_por
        WHERE o.etapa = 'fechado' AND o.fechado_por IS NOT NULL AND o.fechado_por != o.responsavel_id
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($ops as $o) {
        $db->prepare("UPDATE oportunidades SET fechado_por = ? WHERE id = ?")->execute([$o['responsavel_id'], $o['id']]);
        $col = $db->prepare("SELECT id FROM fin_colaboradores WHERE usuario_id = ? AND status = 'ativo' ORDER BY id LIMIT 1");
        $col->execute([$o['responsavel_id']]);
        $colId = $col->fetchColumn();
        $movida = 0;
        if ($colId) {
            $up = $db->prepare("UPDATE fin_lancamentos SET funcionario_id = ? WHERE oportunidade_id = ? AND origem = 'comissao_compra'
                AND status IN ('pendente','atrasado') AND COALESCE(funcionario_id, 0) != ?");
            $up->execute([$colId, $o['id'], $colId]);
            $movida = $up->rowCount();
        }
        $db->prepare("INSERT INTO oportunidade_historico (oportunidade_id, etapa_anterior, etapa_nova, responsavel_id, observacao) VALUES (?, 'fechado', 'fechado', NULL, ?)")
           ->execute([$o['id'], "Fechamento creditado ao dono do lead ({$o['resp_nome']}) — antes estava com " . ($o['fech_nome'] ?: 'outro usuário') . ($movida ? '; comissão não paga passou pro nome dele(a).' : '.')]);
        echo "✅ oportunidade #{$o['id']}: fechamento → {$o['resp_nome']}" . ($movida ? ' (comissão movida)' : '') . "\n";
    }
} catch (Throwable $e) {
    echo "❌ creditar fechamento ao dono do lead: {$e->getMessage()}\n";
}

// 18/12/2026 — perfis 'quitacao' e 'multas' (Departamentos de Quitação e de
// Multas). Mesma técnica de reconstrução das migrações de perfil acima, só
// que montando a tabela nova A PARTIR DO SQL ATUAL (sqlite_master): assim
// toda coluna que entrou depois por ALTER TABLE (cpf, pode_avaliar,
// faltou_em...) vem junto, na mesma ordem — copiar uma lista fixa perderia
// dado. Conexão própria (lição da reconstrução de contratos: a conexão
// compartilhada pode dar "database table is locked"). Idempotente.
try {
    $dbFresh = new PDO('sqlite:' . DB_PATH);
    $dbFresh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $dbFresh->exec('PRAGMA busy_timeout=15000');
    $sqlAtual = (string)$dbFresh->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='usuarios'")->fetchColumn();
    if ($sqlAtual && !str_contains($sqlAtual, "'quitacao'")) {
        $sqlNovo = preg_replace("/'avaliador'\s*\)/", "'avaliador','quitacao','multas')", $sqlAtual, 1, $trocas);
        $sqlNovo = preg_replace('/^CREATE TABLE\s+"?usuarios"?/i', 'CREATE TABLE usuarios_novo', (string)$sqlNovo, 1, $trocas2);
        if ($trocas !== 1 || $trocas2 !== 1) throw new RuntimeException('CHECK de perfil em formato inesperado — nada alterado.');
        $dbFresh->exec('BEGIN');
        $dbFresh->exec($sqlNovo);
        $dbFresh->exec('INSERT INTO usuarios_novo SELECT * FROM usuarios');
        $dbFresh->exec('DROP TABLE usuarios');
        $dbFresh->exec('ALTER TABLE usuarios_novo RENAME TO usuarios');
        $dbFresh->exec('COMMIT');
        echo "✅ usuarios.perfil: CHECK reconstruída pra aceitar 'quitacao'/'multas'\n";
    } else {
        echo "⏭️  usuarios.perfil (CHECK quitacao/multas): já existia\n";
    }
    $dbFresh = null;
} catch (Throwable $e) {
    try { if (isset($dbFresh) && $dbFresh) $dbFresh->exec('ROLLBACK'); } catch (Throwable $e2) { /* nada em aberto */ }
    echo "❌ usuarios.perfil (CHECK quitacao/multas): {$e->getMessage()}\n";
}

// 18/12/2026 — Departamento de multas.
try {
    $db->exec("
        CREATE TABLE IF NOT EXISTS multas (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            placa TEXT NOT NULL,
            oportunidade_id INTEGER REFERENCES oportunidades(id),
            venda_id INTEGER REFERENCES vendas(id),
            data_infracao DATE,
            auto_infracao TEXT DEFAULT '',
            orgao TEXT DEFAULT '',
            descricao TEXT DEFAULT '',
            valor REAL,
            prazo_indicacao DATE,
            condutor_tipo TEXT DEFAULT '',
            condutor_nome TEXT DEFAULT '',
            status TEXT NOT NULL DEFAULT 'aberta' CHECK (status IN ('aberta','indicada','paga','fastcar_paga','recurso','cancelada')),
            observacao TEXT DEFAULT '',
            criado_por INTEGER REFERENCES usuarios(id),
            resolvida_em DATETIME,
            created_at DATETIME DEFAULT (datetime('now','localtime')),
            updated_at DATETIME DEFAULT (datetime('now','localtime'))
        )
    ");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_multas_status ON multas(status, prazo_indicacao)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_multas_placa ON multas(placa)');
    echo "✅ multas: tabela ok\n";
} catch (Throwable $e) {
    echo "❌ multas: {$e->getMessage()}\n";
}
// 28/12/2026 — foto/PDF da notificação (lida pela IA no "Registrar multa").
try {
    if (!colunaExiste($db, 'multas', 'notificacao_arquivo')) {
        $db->exec("ALTER TABLE multas ADD COLUMN notificacao_arquivo TEXT DEFAULT ''");
        echo "✅ multas.notificacao_arquivo: adicionada\n";
    } else echo "ℹ️  multas.notificacao_arquivo: já existia\n";
} catch (Throwable $e) {
    echo "❌ multas.notificacao_arquivo: {$e->getMessage()}\n";
}

// 28/12/2026 — consultor de compra não tem mais plantão (lead fora do horário
// fica sem dono e é dividido na abertura). Limpa a marcação antiga.
try {
    $n = $db->exec("UPDATE usuarios SET plantao_fim_expediente = 0 WHERE perfil = 'consultor' AND plantao_fim_expediente = 1");
    echo "✅ plantão de consultor removido ({$n})\n";
} catch (Throwable $e) {
    echo "❌ plantão consultor: {$e->getMessage()}\n";
}
