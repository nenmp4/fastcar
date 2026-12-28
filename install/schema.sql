-- Schema Fastcar CRM — funil de compra de veículo financiado
-- Baseado no fluxo definido por Jean Susej (8 blocos) em 12/09/2026.
-- Convenção: tabela config no padrão chave/valor do JurídicoSaaS (sem
-- updated_at) — TTL de cache, se precisar, usa o padrão "timestamp|json".

CREATE TABLE IF NOT EXISTS config (
    chave TEXT PRIMARY KEY,
    valor TEXT
);

-- Log de auditoria (20/09/2026, "temos ter modulo auditoria igual do
-- jutidicosass" — versão enxuta confirmada: só login/logout, bloqueio de
-- conta, mudança de perfil/senha/bloqueio de usuário, exclusão de
-- conversa e edição de dado sensível de cliente. Nunca "toda escrita do
-- sistema" — ver includes/auditoria.php. usuario_nome fica denormalizado
-- de propósito (snapshot legível mesmo que o usuário mude de nome ou seja
-- desativado depois).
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
);
CREATE INDEX IF NOT EXISTS idx_auditoria_created ON auditoria(created_at);
CREATE INDEX IF NOT EXISTS idx_auditoria_usuario ON auditoria(usuario_id);
CREATE INDEX IF NOT EXISTS idx_auditoria_evento ON auditoria(evento);
-- 18/11/2026: dedup de documento aberto + alerta de volume (usuário + evento + janela de tempo)
CREATE INDEX IF NOT EXISTS idx_auditoria_usuario_evento ON auditoria(usuario_id, evento, created_at);

-- Um cadastro por telefone (regra do Jean) — a oportunidade é o cliente;
-- o veículo mora em `veiculos`, um cliente pode ter mais de um veículo em
-- negociação ao mesmo tempo (também regra do Jean).
CREATE TABLE IF NOT EXISTS clientes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    nome TEXT DEFAULT '',
    telefone TEXT NOT NULL UNIQUE,
    cidade TEXT DEFAULT '',
    estado TEXT DEFAULT '',
    cpf TEXT DEFAULT '',
    endereco TEXT DEFAULT '',
    -- E-mail do cliente — coletado na 1ª etapa do wizard público de
    -- documentos (public/documentos.php, junto com CNH/qualificação civil),
    -- pedido explícito do José/Jean 14/09/2026 ("faltou esse dado"). Usado
    -- também como canal alternativo de notificação da ZapSign na hora de
    -- assinar o contrato (includes/zapsign.php), além do telefone.
    email TEXT DEFAULT '',
    -- Qualificação civil — exigida pelo contrato-mestre de compra
    -- (includes/contratos.php) pra identificar o VENDEDOR no instrumento.
    -- Coletado no mesmo formulário público de documentos (public/documentos.php).
    rg TEXT DEFAULT '',
    cnh TEXT DEFAULT '',
    nacionalidade TEXT DEFAULT '',
    estado_civil TEXT DEFAULT '',
    profissao TEXT DEFAULT '',
    canal_origem TEXT DEFAULT '',      -- facebook_ads, google_ads, whatsapp_direto, etc
    campanha_origem TEXT DEFAULT '',   -- headline do anúncio (first-touch, nunca sobrescrito)
    anuncio_origem TEXT DEFAULT '',    -- ad_id (first-touch) — 29/09/2026: agora SEMPRE o
                                        -- ad_id de verdade (nunca mais cai pro ctwa_clid, ver
                                        -- extrairOrigemAnuncio()) pra poder cruzar com
                                        -- anuncio_gasto_diario.ad_id no relatório de CPL.
    -- 29/09/2026, CPL das campanhas Meta ("registrar de qual anúncio veio
    -- cada lead e quanto cada campanha gastou") — last-touch, sempre
    -- SOBRESCRITO a cada novo clique de anúncio da mesma pessoa (diferente
    -- dos 3 campos acima, que são first-touch e nunca mudam). Histórico
    -- completo de TODO clique (não só o mais recente) fica em
    -- lead_origem_anuncio.
    origem_ad_id_last TEXT DEFAULT '',
    origem_ctwa_clid TEXT DEFAULT '',
    origem_atualizada_em DATETIME,
    -- Pasta do cliente no Google Drive (includes/google_drive.php), criada sob
    -- demanda dentro da pasta raiz "Fastcar" — mesmo padrão do JurídicoSaaS.
    drive_folder_id TEXT DEFAULT NULL,
    -- Foto de perfil do WhatsApp (16/09/2026, "puxa foto do zap e nome") —
    -- cacheada via zapiBuscarContato() (includes/whatsapp_config.php) na
    -- criação do cliente, pra não bater na Z-API toda hora. URL pode
    -- expirar/mudar com o tempo (é a foto atual do WhatsApp da pessoa, não
    -- um arquivo nosso) — sem garantia de validade eterna, só um cache.
    foto_perfil_url TEXT DEFAULT NULL,
    -- 30/09/2026 — conformidade WhatsApp (conta Meta desativada
    -- permanentemente por "disparo em massa sem consentimento"): tri-state
    -- igual oportunidades.aceita_ligacao_consultor — NULL=nunca perguntado,
    -- 1=aceitou, 0=recusou. optin_texto guarda a resposta literal do
    -- cliente (nunca paráfrase), optin_origem sempre 'conversa' por ora
    -- (não existe formulário de captura no site público ainda).
    optin_whatsapp INTEGER DEFAULT NULL,
    optin_em DATETIME,
    optin_origem TEXT DEFAULT '',
    optin_texto TEXT DEFAULT '',
    -- "SAIR"/"PARAR"/etc detectado no webhook (ver
    -- includes/whatsapp_conformidade.php::podeEnviarAtivo()) — contato com
    -- opt-out nunca mais recebe envio ATIVO automático, em nenhum canal.
    optout_whatsapp INTEGER NOT NULL DEFAULT 0,
    optout_em DATETIME,
    created_at DATETIME DEFAULT (datetime('now','localtime'))
);
CREATE INDEX IF NOT EXISTS idx_clientes_telefone ON clientes(telefone);

-- Cada linha é 1 veículo/oportunidade em negociação — é o que percorre o
-- funil (bloco 1 a 8), não o cliente. Campo de cada bloco fica aqui,
-- nullable (pendência) até ser preenchido — "IA não inventa informação".
CREATE TABLE IF NOT EXISTS oportunidades (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    cliente_id INTEGER NOT NULL REFERENCES clientes(id),

    -- Etapa atual do funil (bloco 1-8) — nomes curtos, sem acento, pra
    -- facilitar filtro/index; label bonito fica só na camada de exibição
    etapa TEXT NOT NULL DEFAULT 'whatsapp'
        CHECK (etapa IN (
            'whatsapp',            -- 2. entrou pelo WhatsApp, ainda sem qualificação
            'qualificacao_ia',     -- 3. IA conversando
            'crm_preenchido',      -- 4. dados organizados, aguardando consultor
            'atendimento',         -- 5. consultor em contato
            'negociacao',          -- 6. Jean/closer negociando
            'presencial',          -- 7. reunião marcada / em andamento
            'fechado',             -- 8. pasta fechada, compra concluída
            'sem_perfil',          -- IA descartou — sem perfil de compra
            'perdido'              -- perdido em qualquer etapa (motivo em oportunidades.motivo_perda)
        )),

    responsavel_id INTEGER REFERENCES usuarios(id),   -- quem é dono da oportunidade agora
    proxima_acao TEXT DEFAULT '',                     -- texto livre: "ligar às 15h", etc
    proxima_acao_em DATETIME,                         -- pra alerta de atraso

    -- Token do formulário público de upload de documentos (includes/documentos.php)
    -- — gerado sob demanda (lazy) na 1ª vez que o consultor manda o link;
    -- é a "senha" do link, cliente nunca faz login de verdade.
    documentos_token TEXT,
    -- Quando o cliente concluiu a revisão final do wizard de documentos
    -- (confirmou os 3 documentos + dados extraídos) — NULL enquanto ainda
    -- não terminou. Zerado de novo se ele voltar e editar algo depois de já
    -- ter confirmado (força o consultor a olhar de novo antes do contrato).
    documentos_confirmados_em DATETIME,

    -- Bloco 3 — Qualificação IA (dados do veículo/financiamento)
    -- Marca separada do modelo pra dar pra validar contra a lista oficial
    -- da FIPE (includes/fipe.php::fipeValidarMarca()) sem heurística de
    -- "primeira palavra do texto" — nunca 100% confiável.
    veiculo_marca TEXT DEFAULT '',
    veiculo_modelo TEXT DEFAULT '',
    veiculo_ano TEXT DEFAULT '',
    veiculo_placa TEXT DEFAULT '',
    veiculo_renavam TEXT DEFAULT '',
    veiculo_chassi TEXT DEFAULT '',
    -- Tipo do veículo (28/09/2026, "preciso de um filtro para separar se
    -- carro moto caminhão ou outros") — sempre escolhido manualmente pelo
    -- consultor, nunca inferido de marca/modelo (regra #3, nunca chutar):
    -- sem DEFAULT de propósito, fica NULL/pendente até alguém escolher.
    tipo_veiculo TEXT CHECK (tipo_veiculo IS NULL OR tipo_veiculo IN ('carro','moto','caminhao','outro')),
    oculto_estoque INTEGER NOT NULL DEFAULT 0,
    oculto_estoque_motivo TEXT DEFAULT '',
    -- Débitos do veículo no momento da negociação de compra (22/09/2026,
    -- "campo de preencher - debitos do veilucos como ipva linciamento e
    -- multoas") — 3 campos numéricos separados (não 1 texto livre,
    -- confirmado com o usuário) pra dar pra somar/mostrar total. Sem
    -- DEFAULT de propósito (regra #3) — NULL até o consultor confirmar
    -- com o vendedor, nunca chutado.
    debito_ipva REAL,
    debito_licenciamento REAL,
    debito_multas REAL,
    -- Observação livre sobre esses 3 débitos (28/09/2026, "temos aquele
    -- problema... registrar no crm preenchido as informações... ou atraso e
    -- valor mais ou menos") — a IA de qualificação agora pergunta isso pelo
    -- WhatsApp; os 3 valores numéricos acima cobrem o valor aproximado, mas
    -- "há quanto tempo está atrasado" ou qualquer contexto qualitativo
    -- ("vai mandar foto do documento") não cabe em número, por isso um
    -- campo de texto livre à parte — mesmo fill-if-empty dos outros, nunca
    -- sobrescreve o que o consultor já anotou.
    debitos_veiculo_obs TEXT DEFAULT '',
    -- 27/10/2026 — declaração obrigatória no contrato de compra: "Na presente
    -- data existem débitos em aberto (IPVA, licenciamento ou multas)?"
    -- NULL = não respondido (bloqueia gerar contrato), 1 = sim, 0 = não.
    debitos_existem INTEGER,
    autoriza_uso_imagem INTEGER, -- 27/10/2026: autorização de uso de imagem/voz (Quadro-Resumo da compra) — NULL não perguntado, 1 sim, 0 não
    debitos_referencias TEXT DEFAULT '',
    -- Resumo automático da consulta ZapCar (22/09/2026, "vamos preencher
    -- tudo... oportunidade para consultor ter poder negociação") — texto
    -- legível com situação/recall/sinistro/leilão/restrições/proprietário/
    -- débitos, gravado sozinho por zapcarAplicarNaOportunidade()
    -- (includes/zapcar.php) toda vez que uma Consulta Simples CONCLUI —
    -- sempre SOBRESCREVE (nunca fill-if-empty, é sempre o retrato mais
    -- recente da fonte oficial, diferente dos campos de identificação/
    -- débito abaixo, que são fill-if-empty pra nunca sobrescrever o que o
    -- consultor já confirmou com o vendedor). Histórico completo de toda
    -- consulta já feita continua em zapcar_consultas, nunca perdido.
    zapcar_resumo_texto TEXT DEFAULT '',
    zapcar_consultado_em DATETIME,
    banco_financiamento TEXT DEFAULT '',
    valor_parcela REAL,
    parcelas_restantes INTEGER,
    parcelas_atraso INTEGER DEFAULT 0,
    valor_pretendido REAL,             -- quanto o cliente quer pelo veículo
    resumo_ia TEXT DEFAULT '',         -- resumo da conversa gerado pela IA pro consultor
    urgencia TEXT DEFAULT '',          -- percepção da IA: precisa vender rápido ou pode esperar (texto livre, nunca inventado)
    temperatura_lead TEXT DEFAULT '' CHECK (temperatura_lead IN ('', 'frio', 'morno', 'quente')),
    aceita_ligacao_consultor INTEGER,  -- NULL = ainda não perguntado; 1/0 = cliente topou/recusou receber ligação
    -- 22/09/2026, "está aparecendo mesma oportunidade para outros
    -- consultores" / "da para corrigir que duplicou" — achado real: a fila
    -- (equalizarFilaLeads/redistribuirFilaLeads/marcarConsultorFaltou)
    -- reatribuía responsavel_id em silêncio mesmo numa oportunidade cujo
    -- cliente já tinha recebido o nome+WhatsApp do consultor ANTERIOR via
    -- enviarTelefoneConsultorAoCliente() — cliente ficava com o contato de
    -- 1 consultor enquanto o sistema já tinha passado o lead pra outro.
    -- NULL = nunca enviado; preenchido = trava essa oportunidade contra
    -- reatribuição automática silenciosa (ver includes/fila_leads.php).
    consultor_tel_enviado_em DATETIME,

    -- Dados do financiamento pro contrato-mestre de compra
    -- (includes/contratos.php) — nunca preenchidos automaticamente, o
    -- closer confirma com o cliente antes de gerar o contrato.
    valor_fipe_referencia REAL,           -- valor FIPE na data da negociação (% pago ao vendedor é limitado a 25% disso)
    contrato_financiamento_numero TEXT DEFAULT '',
    saldo_financiamento_atual REAL,

    -- Bloco 6 — Negociação (Jean/closer)
    valor_ofertado REAL,
    valor_contraproposta REAL,
    condicoes_negociacao TEXT DEFAULT '',
    aprovado_por INTEGER REFERENCES usuarios(id),
    motivo_perda TEXT DEFAULT '',
    terceiro_quitacao TEXT DEFAULT '', -- quem a FASTCAR indica pra quitar o financiamento (Quadro-Resumo do contrato)
    seguro_texto TEXT DEFAULT '',      -- condição de seguro/proteção durante a posse da FASTCAR (Quadro-Resumo do contrato)
    encargos_texto TEXT DEFAULT '',    -- responsável por IPVA/licenciamento/multas após a entrega (Quadro-Resumo do contrato)
    -- Chave PIX do vendedor/cedente (quem vende o veículo pra Fastcar) pra
    -- onde o valor_ofertado é transferido — 01/10/2026, "adiciona campo de
    -- pagamento do cedente para qual pix a empresa está transferido no
    -- caso da compra". Texto livre (CPF/e-mail/telefone/chave aleatória,
    -- sem formato fixo) — entra no Quadro-Resumo do contrato de compra
    -- (ver gerarPdfContratoCompra(), includes/contratos_pdf.php).
    pix_pagamento_cedente TEXT DEFAULT '',
    condicao_pagamento_cedente TEXT DEFAULT '',
    parcelas_pagas_fastcar_texto TEXT DEFAULT '', -- 27/10/2026: período em que a FASTCAR paga as parcelas (cláusula 10.1) — Quadro-Resumo, opcional -- 27/10/2026: pagamento em partes (ex: 50% agora, 50% após pendência) — Quadro-Resumo da compra
    prazo_quitacao_meses INTEGER,      -- prazo negociado pra quitar o financiamento (normal: 12-18, nunca > 24 meses — cláusulas 1.3/4.1/5ª/18.3 do contrato-mestre de compra); sem DEFAULT de propósito, sempre confirmado com o cliente por oportunidade, nunca fixo em 24
    -- 02/10/2026, "próprio consultor vira testemunha fixa pois eles
    -- responsável direto... ele pode selecionar outro usuário do sistema
    -- pra virar testemunha, que seria a segunda" — testemunha 1 nunca
    -- precisa de coluna (é sempre responsavel_id, lido ao vivo na hora de
    -- gerar o contrato); testemunha 2 é escolhida por negociação, nesse
    -- select (admin/oportunidade.php) — ver
    -- includes/contratos.php::signatariosExtrasContrato(). NULL = ninguém
    -- escolhido ainda, linha sai em branco no PDF (nunca bloqueia gerar).
    testemunha2_usuario_id INTEGER REFERENCES usuarios(id),
    -- Flag manual (19/09/2026, "ter botão veiculo quitado") de que o
    -- financiamento do banco que a FASTCAR assumiu na compra já foi
    -- quitado de verdade — separado de etapa='fechado' (só marca o
    -- NEGÓCIO de compra concluído) e de oportunidade_pendencias_pos_venda
    -- (genérico pra qualquer pendência pós-venda); este flag é específico,
    -- pensado só pra alimentar/desligar o alerta de "perto de negociar
    -- financiamento" em admin/veiculos.php.
    financiamento_quitado INTEGER NOT NULL DEFAULT 0,
    financiamento_quitado_em DATETIME,
    busca_apreensao_em DATE,           -- 19/11/2026: dia em que o banco tomou o carro (botão na Frota)
    busca_apreensao_obs TEXT DEFAULT '',
    revenda_km INTEGER,                   -- km mostrado no catálogo (vazio = km da última vistoria)
    revenda_opcionais TEXT DEFAULT '',    -- JSON {itens:[...], direcao:'', outros:''} do catálogo
    valor_quitacao REAL,               -- 04/11/2026: quanto a Fastcar pagou pra quitar o financiamento (custo; relatório de lucro por veículo)

    -- Bloco 7 — Presencial/fechamento
    reuniao_agendada_em DATETIME,
    data_entrega_posse DATE,           -- quando o veículo/posse física passa pra FASTCAR (Quadro-Resumo do contrato)
    avaliacao_veiculo TEXT DEFAULT '',
    documentos_ok INTEGER DEFAULT 0,   -- checklist obrigatório antes de liberar "fechado"
    contrato_assinado INTEGER DEFAULT 0,
    contrato_gerado_em DATETIME,       -- última vez que o contrato foi gerado (includes/contratos.php)
    -- Testemunhas do contrato-mestre de compra (assinatura, includes/contratos_pdf.php)
    -- — não são obrigatórias pra gerar o contrato: quando não preenchidas,
    -- o PDF sai com a linha em branco pra assinatura física na hora do
    -- presencial, igual já era antes dessas colunas existirem.
    testemunha1_nome TEXT DEFAULT '',
    testemunha1_cpf TEXT DEFAULT '',
    testemunha2_nome TEXT DEFAULT '',
    testemunha2_cpf TEXT DEFAULT '',

    -- Bloco 8 — Pasta fechada
    valor_final REAL,
    data_compra DATE,
    fechado_por INTEGER REFERENCES usuarios(id),

    -- Anotação livre do consultor, editável direto na linha do funil
    -- (admin/index.php) — 29/09/2026, "campo de observação manual para
    -- digitar consultor". Enquanto a oportunidade tá ativa, é texto livre
    -- digitado por quem quiser; quando já encerrada (perdido/sem_perfil),
    -- a tela reaproveita motivo_perda em vez desse campo (mesma
    -- informação, não duplica edição) — ver atualizarObservacaoManual()
    -- em includes/oportunidades.php.
    observacao_manual TEXT DEFAULT '',
    sem_compra INTEGER DEFAULT 0, -- 1 = veículo cadastrado à mão (Estoque/Vendas/Vistoria) sem compra no funil — vai pra Frota, nunca conta como compra de consultor nem pasta de compra (20/11/2026)
    origem TEXT NOT NULL DEFAULT 'whatsapp', -- 'whatsapp' (lead que chegou sozinho) | 'manual' (criada à mão: Nova oportunidade, Frota, importação) — 30/10/2026

    created_at DATETIME DEFAULT (datetime('now','localtime')),
    updated_at DATETIME DEFAULT (datetime('now','localtime'))
);
CREATE INDEX IF NOT EXISTS idx_oportunidades_cliente ON oportunidades(cliente_id);
CREATE INDEX IF NOT EXISTS idx_oportunidades_etapa ON oportunidades(etapa);
CREATE INDEX IF NOT EXISTS idx_oportunidades_proxima_acao ON oportunidades(proxima_acao_em);
-- 29/09/2026, "melhora desempenho velocidade do sistema" — (responsavel_id,
-- etapa) cobre a query mais repetida do sistema: "minha carteira" do
-- consultor (WHERE etapa IN (...) AND responsavel_id=?), rodada em toda
-- carga de admin/index.php pra quem não é super_admin/supervisor.
CREATE INDEX IF NOT EXISTS idx_oportunidades_responsavel ON oportunidades(responsavel_id, etapa);
CREATE INDEX IF NOT EXISTS idx_oportunidades_created ON oportunidades(created_at);
CREATE INDEX IF NOT EXISTS idx_oportunidades_tipo_veiculo ON oportunidades(tipo_veiculo);
CREATE UNIQUE INDEX IF NOT EXISTS idx_oportunidades_documentos_token
    ON oportunidades(documentos_token) WHERE documentos_token IS NOT NULL;

-- "Mudanças de etapa ficam no histórico, com data e responsável" — regra
-- explícita do Jean. Nunca fazer UPDATE direto em oportunidades.etapa sem
-- também inserir aqui (ver includes/oportunidades.php::mudarEtapa()).
CREATE TABLE IF NOT EXISTS oportunidade_historico (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    oportunidade_id INTEGER NOT NULL REFERENCES oportunidades(id),
    etapa_anterior TEXT DEFAULT '',
    etapa_nova TEXT NOT NULL,
    responsavel_id INTEGER REFERENCES usuarios(id),
    observacao TEXT DEFAULT '',
    created_at DATETIME DEFAULT (datetime('now','localtime'))
);
CREATE INDEX IF NOT EXISTS idx_historico_oportunidade ON oportunidade_historico(oportunidade_id);
CREATE INDEX IF NOT EXISTS idx_historico_created ON oportunidade_historico(created_at); -- sino (03/11/2026)

-- Inbox unificado do WhatsApp — mesmo padrão do JurídicoSaaS
-- (whatsapp_mensagens). "Salvar desde o primeiro contato": toda mensagem
-- 'in' entra aqui, mesmo antes de existir cliente/oportunidade formal.
CREATE TABLE IF NOT EXISTS whatsapp_mensagens (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    telefone TEXT NOT NULL,
    cliente_id INTEGER REFERENCES clientes(id),
    direcao TEXT NOT NULL CHECK (direcao IN ('in','out')),
    mensagem TEXT NOT NULL,
    tipo TEXT DEFAULT 'text',
    arquivo_url TEXT DEFAULT '',
    -- Cópia da mídia original (áudio/imagem/vídeo) salva no Drive
    -- (preferido) ou em arquivo_url (fallback local) — mesmo par
    -- drive_file_id/arquivo_url de oportunidade_documentos/contratos.
    -- Antes disso (15/09/2026, achado real: "mídia não estou visualizado")
    -- só o TEXTO gerado pelo Gemini (transcrição/descrição) ficava salvo —
    -- a mídia em si nunca era persistida, só baixada de passagem pra
    -- alimentar o Gemini e descartada; o consultor via a descrição mas
    -- nunca a foto/áudio/vídeo de verdade.
    drive_file_id TEXT DEFAULT '',
    enviado_por_ia INTEGER DEFAULT 0,   -- 1 = resposta automática da IA, 0 = humano
    zapi_message_id TEXT DEFAULT '',    -- messageId do Z-API — dedup de webhook reenviado
    -- Decisão de 15/09/2026 (José/Jean): 1 instância Z-API só, WhatsApp Box
    -- (admin/whatsapp_inbox.php) é o jeito de todo mundo atender pelo mesmo
    -- número — usuario_id aqui passou a marcar QUEM enviou pela caixa
    -- (não mais "qual instância própria"; zapi_instancias_consultores ficou
    -- sem uso novo, ver CLAUDE.md), alimentando admin/produtividade.php.
    usuario_id INTEGER REFERENCES usuarios(id),
    -- "Não lida" pro WhatsApp Box (só é relevante pra direcao='in' — mensagem
    -- do cliente ainda não vista por ninguém da equipe; marcada 1 quando
    -- alguém abre a conversa, includes/whatsapp_inbox.php::marcarConversaLida()).
    lida INTEGER DEFAULT 0,
    -- De qual canal veio: 'compra' (instância principal), 'vendas',
    -- 'financeiro' — cada WhatsApp Box só mostra o seu (29/10/2026).
    canal TEXT NOT NULL DEFAULT 'compra',
    -- 09/11/2026 — mensagem enviada pelo inbox: '' (sem rastreio), 'enviado',
    -- 'entregue', 'lido' (✓/✓✓/✓✓ azul, via evento MESSAGES_UPDATE da Evolution).
    status_entrega TEXT DEFAULT '',
    -- Apagada pra todos pelo inbox (mensagem continua no CRM marcada como apagada).
    apagada_em DATETIME,
    created_at DATETIME DEFAULT (datetime('now','localtime'))
);
CREATE INDEX IF NOT EXISTS idx_wpp_canal_tel ON whatsapp_mensagens(canal, telefone, id);
CREATE INDEX IF NOT EXISTS idx_wpp_telefone ON whatsapp_mensagens(telefone, id DESC);
CREATE INDEX IF NOT EXISTS idx_wpp_usuario ON whatsapp_mensagens(usuario_id, created_at);
-- Índice parcial: contagem de "não lidas" (WhatsApp Box) só olha direcao='in'
-- AND lida=0 — índice pequeno, só cresce com mensagem de verdade não vista.
CREATE INDEX IF NOT EXISTS idx_wpp_nao_lidas ON whatsapp_mensagens(telefone) WHERE direcao = 'in' AND lida = 0;
-- Índice parcial: só exige unicidade quando zapi_message_id foi informado.
-- Mensagens digitadas manualmente no CRM (sem messageId) não competem entre si.
CREATE UNIQUE INDEX IF NOT EXISTS idx_wpp_zapi_message_id
    ON whatsapp_mensagens(zapi_message_id) WHERE zapi_message_id != '';

-- 30/09/2026 — conformidade WhatsApp: log só de ENVIO ATIVO/PROATIVO
-- (categoria A — automação sem cliente ter escrito antes, ex:
-- cron/recuperacao_leads.php, bloco 3 de cron/followup.php), nunca de
-- toda mensagem (isso já é whatsapp_mensagens) — mesma disciplina
-- "auditoria enxuta" de includes/auditoria.php. Ver
-- includes/whatsapp_conformidade.php::podeEnviarAtivo()/enviarAtivoComGate().
CREATE TABLE IF NOT EXISTS whatsapp_envios_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    cliente_id INTEGER REFERENCES clientes(id),
    telefone TEXT NOT NULL,
    canal TEXT NOT NULL DEFAULT '',          -- 'zapi' | 'oficial'
    numero_origem TEXT NOT NULL DEFAULT '',  -- 'notificacao_optin' (nunca a instância principal/ad-facing)
    funcao_origem TEXT NOT NULL DEFAULT '',  -- 'recuperacao_leads' | 'followup_reengajamento'
    status TEXT NOT NULL CHECK (status IN ('enviado', 'bloqueado', 'falhou')),
    motivo_bloqueio TEXT DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
);
CREATE INDEX IF NOT EXISTS idx_envios_log_cliente ON whatsapp_envios_log(cliente_id, created_at);
CREATE INDEX IF NOT EXISTS idx_envios_log_created ON whatsapp_envios_log(created_at);
CREATE INDEX IF NOT EXISTS idx_envios_log_telefone ON whatsapp_envios_log(telefone, status, created_at);

-- Instância Z-API própria de cada consultor/closer — canal PARALELO ao
-- funil oficial (que roda todo na instância principal, config.zapi_*):
-- serve pra capturar o que o consultor conversa com o cliente por fora,
-- pra dar visibilidade (compliance) e medir volume/produtividade por
-- pessoa. 1 instância por usuário — normalizar o dado do cliente/telefone
-- não muda, é o mesmo pipeline de sempre (processarMensagemZapi()).
CREATE TABLE IF NOT EXISTS zapi_instancias_consultores (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    usuario_id INTEGER NOT NULL UNIQUE REFERENCES usuarios(id),
    instance_id TEXT NOT NULL UNIQUE,
    token TEXT NOT NULL,
    client_token TEXT DEFAULT '',
    ativo INTEGER DEFAULT 1,
    created_at DATETIME DEFAULT (datetime('now','localtime'))
);

-- "IA deve pausar as respostas automáticas" quando o consultor assume —
-- esse flag por telefone é o kill-switch, checado no webhook antes de
-- responder automaticamente. Mesmo padrão do bot_pausado_global do
-- JurídicoSaaS, só que por conversa em vez de global.
CREATE TABLE IF NOT EXISTS whatsapp_sessoes (
    telefone TEXT PRIMARY KEY,
    etapa_bot TEXT DEFAULT 'inicio',
    ia_pausada INTEGER DEFAULT 0,
    extras TEXT DEFAULT '{}',           -- JSON — estado efêmero da conversa
    -- Turnos seguidos de qualificação sem NENHUM dado novo extraído — reseta
    -- a cada turno que avança algo; ao bater o limite (includes/ia_qualificacao.php),
    -- passa pro consultor humano em vez de ficar girando a conversa à toa
    -- (lead "só de bate-papo" ou que esfriou por desconfiar que é bot).
    turnos_sem_avanco INTEGER DEFAULT 0,
    updated_at DATETIME DEFAULT (datetime('now','localtime'))
);

-- Documentos vinculados à oportunidade — tanto os que o CLIENTE sobe
-- sozinho no formulário público (CNH, comprovante de endereço, contrato de
-- financiamento do banco — includes/documentos.php) quanto os da pasta
-- fechada (bloco 8: contrato da Fastcar, comprovante de pagamento, laudo
-- de avaliação), que o consultor/Jean anexa depois da reunião presencial.
-- "Compra concluída exige checklist" — cada tipo obrigatório precisa ter
-- arquivo_url preenchido antes de liberar etapa='fechado' na aplicação.
CREATE TABLE IF NOT EXISTS oportunidade_documentos (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    oportunidade_id INTEGER NOT NULL REFERENCES oportunidades(id),
    tipo TEXT NOT NULL,                 -- cnh, comprovante_endereco, contrato_financiamento, contrato_compra, comprovante_pagamento, laudo_avaliacao, etc
    arquivo_url TEXT DEFAULT '',        -- caminho relativo em storage/uploads/ — só usado quando NÃO subiu pro Drive (fallback)
    drive_file_id TEXT DEFAULT '',      -- preenchido quando o arquivo foi pro Google Drive (includes/google_drive.php) — mesmo padrão do JurídicoSaaS
    obrigatorio INTEGER DEFAULT 1,
    enviado_pelo_cliente INTEGER DEFAULT 0, -- 1 = veio do formulário público, 0 = staff anexou
    -- Wizard de documentos (public/documentos.php, 13/09/2026): pro cliente,
    -- upload de cnh/comprovante_endereco/contrato_financiamento dispara
    -- extração por IA (includes/extracao_documentos.php) que pré-preenche
    -- clientes/oportunidades — dados_confirmados=1 só depois que o cliente
    -- revisa/corrige e clica "avançar" pra essa etapa específica. Decide qual
    -- etapa do wizard mostrar (arquivo ausente → upload; arquivo presente e
    -- não confirmado → revisão; todos confirmados → resumo final).
    dados_confirmados INTEGER DEFAULT 0,
    created_at DATETIME DEFAULT (datetime('now','localtime')),
    updated_at DATETIME DEFAULT (datetime('now','localtime')),
    UNIQUE(oportunidade_id, tipo)       -- upsert por tipo — reenvio substitui, nunca duplica linha
);
CREATE INDEX IF NOT EXISTS idx_docs_oportunidade ON oportunidade_documentos(oportunidade_id);

-- Controle operacional pós-fechamento (ex: quitação de financiamento) —
-- "se ainda houver obrigações futuras, continuam vinculadas à mesma pasta",
-- separado do funil comercial que já foi encerrado em oportunidades.etapa.
CREATE TABLE IF NOT EXISTS oportunidade_pendencias_pos_venda (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    oportunidade_id INTEGER NOT NULL REFERENCES oportunidades(id),
    descricao TEXT NOT NULL,            -- ex: "Quitação do financiamento junto ao banco X"
    prazo_estimado DATE,
    status TEXT DEFAULT 'pendente' CHECK (status IN ('pendente','concluido')),
    -- Responsável por resolver (regra #5 do CLAUDE.md — mesmo espírito de
    -- "toda oportunidade aberta precisa de responsável", aplicado aqui pra
    -- pendência não ficar largada sem dono depois da pasta já fechada).
    responsavel_id INTEGER REFERENCES usuarios(id),
    concluido_em DATETIME,
    created_at DATETIME DEFAULT (datetime('now','localtime'))
);
CREATE INDEX IF NOT EXISTS idx_pendencias_oportunidade ON oportunidade_pendencias_pos_venda(oportunidade_id);

CREATE TABLE IF NOT EXISTS usuarios (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    nome TEXT NOT NULL,
    email TEXT UNIQUE,
    whatsapp TEXT DEFAULT '',
    senha_hash TEXT NOT NULL,
    -- Perfis 'consultor' e 'closer' foram mesclados em 13/09/2026 (pedido
    -- do José): na prática é a mesma pessoa que atende (bloco 5) E negocia/
    -- fecha (bloco 6), não faz sentido dois perfis. 'closer' fica aceito
    -- aqui só por segurança histórica (nunca mais escrito pela aplicação —
    -- install/migrar.php converte qualquer linha antiga pra 'consultor');
    -- recriar a CHECK sem ele exigiria reconstruir a tabela toda no SQLite,
    -- sem ganho real.
    -- 'supervisor' adicionado em 15/09/2026 (pedido José/Jean: "preciso ter
    -- perfil de supervisão que vai acompanhar tudo que consultores está
    -- fazendo") — mesma VISÃO do super_admin (todas as oportunidades,
    -- WhatsApp Box inteiro, produtividade, qualidade da IA), mas só
    -- ACOMPANHA: nunca muda etapa, envia mensagem ou edita cadastro, e não
    -- vê Configurações/Frota/Vendas/Usuários/Saúde (ver
    -- includes/security.php::perfilVeTudo()/requireVisaoGeral()).
    -- 'vendedor' adicionado em 17/09/2026 (pedido José/Jean: módulo de
    -- vendas ganhando funil de entrada de lead pelo WhatsApp próprio,
    -- "igual de compra") — equipe dedicada à revenda de veículos da frota,
    -- só vê/atua no módulo de vendas (admin/vendas.php, admin/venda.php,
    -- admin/vendas_inbox.php), nunca no funil de compra — ver
    -- includes/security.php::podeAcessarVendas().
    -- 'financeiro' adicionado em 17/09/2026 (pedido José/Jean: "criar
    -- perfil gestão financeira") — módulo financeiro próprio
    -- (admin/financeiro*.php), lançamentos/categorias/fornecedores/
    -- colaboradores + integração Asaas — ver includes/security.php::
    -- podeAcessarFinanceiro().
    -- 'avaliador' adicionado em 21/09/2026 (módulo de checklist de
    -- vistoria/avaliação do veículo, compra e venda) — perfil dedicado, só
    -- acessa admin/avaliacoes.php/admin/avaliacao.php, nunca o funil de
    -- compra/vendas/WhatsApp — ver includes/security.php::podeAcessarAvaliacoes().
    -- 'quitacao'/'multas' adicionados em 18/12/2026 (Departamentos de
    -- Quitação e de Multas, admin/quitacao.php e admin/multas.php — perfis
    -- siloed, ver admin/_bootstrap.php).
    perfil TEXT DEFAULT 'consultor' CHECK (perfil IN ('super_admin','closer','consultor','supervisor','vendedor','financeiro','avaliador','quitacao','multas')),
    bloqueado INTEGER DEFAULT 0,
    -- 20/09/2026, "dois fatores... tentativa de login" — bloqueio
    -- AUTOMÁTICO e temporário por senha errada repetida (distinto de
    -- `bloqueado` acima, que é manual/permanente). tentativas_falhas zera
    -- a cada senha certa; bloqueado_ate fica NULL até bater
    -- LOGIN_MAX_TENTATIVAS (includes/usuarios.php::autenticar()).
    tentativas_falhas INTEGER NOT NULL DEFAULT 0,
    bloqueado_ate DATETIME,

    -- Fila de distribuição automática de leads (decisão do Jean,
    -- includes/fila_leads.php): toggle manual que o próprio consultor liga/
    -- desliga no admin ao começar/terminar o expediente.
    disponivel INTEGER DEFAULT 0,
    -- Marca o(s) usuário(s) de plantão de fim de expediente — só entram na
    -- distribuição quando NINGUÉM normal está com disponivel=1, nunca
    -- competem pelo rodízio normal mesmo que também estejam "disponível".
    plantao_fim_expediente INTEGER DEFAULT 0,
    -- Round-robin: quem recebeu lead há mais tempo (ou nunca recebeu, NULL
    -- primeiro) é o próximo da fila — evita sempre sobrecarregar o mesmo.
    -- ultimo_lead_recebido_em é só informativo (mostrado no admin); a ordem
    -- de verdade usa posicao_fila (contador monotônico) — timestamp sozinho
    -- empata quando 2 leads chegam no mesmo segundo (granularidade do SQLite),
    -- e o contador nunca empata depois da 1ª atribuição de cada pessoa.
    ultimo_lead_recebido_em DATETIME,
    posicao_fila INTEGER DEFAULT 0,

    -- 22/09/2026, "coloca opção para marca faltou redistribuir leads que
    -- fatou" — marca o consultor ausente HOJE (data, não booleano — some
    -- sozinho no dia seguinte por comparação de data, sem precisar de ação
    -- manual pra "desmarcar" amanhã). Marcar falta força disponivel=0 na
    -- hora e redistribui as oportunidades ainda não tocadas dele pros
    -- outros disponíveis (marcarConsultorFaltou(),
    -- includes/fila_leads.php); o cron diário de horário de expediente
    -- (aplicarHorarioExpedienteFila()) também nunca liga de volta quem
    -- está marcado faltou_em = hoje no horário de abertura.
    faltou_em DATE DEFAULT NULL,
    -- Liberação do supervisor pra usar o sistema fora do expediente (29/10/2026).
    acesso_liberado_ate DATETIME DEFAULT NULL,
    -- 04/11/2026: consultor que também faz avaliação/vistoria (checkbox em Usuários).
    pode_avaliar INTEGER NOT NULL DEFAULT 0,

    -- 02/10/2026, "teria que adicionar o CPF do usuário, preencheria CPF
    -- no perfil do usuário" — testemunha 1/2 do contrato passaram a ser
    -- usuários de verdade do sistema (ver
    -- includes/contratos.php::signatariosExtrasContrato()), precisam do
    -- próprio CPF pra entrar como signatário/aparecer impresso no PDF.
    -- Opcional, sem obrigar preenchimento na criação — fica vazio até o
    -- próprio usuário preencher (admin/meu_perfil.php) ou o super_admin
    -- corrigir (admin/usuarios.php).
    cpf TEXT DEFAULT '',

    created_at DATETIME DEFAULT (datetime('now','localtime'))
);

-- "Confiar neste dispositivo" do 2FA (20/09/2026, "colocar para confiar
-- no dispositivo por 15 dias sem pedir novamente") — includes/login_2fa.php.
-- 1 linha por navegador que marcou "confiar", nunca por usuário (a mesma
-- pessoa logando em 2 aparelhos diferentes gera 2 linhas). token_hash
-- nunca guarda o token cru (mesma disciplina de senha/código) — o valor
-- cru só existe no cookie do navegador; se vazasse o banco sozinho, não
-- daria pra reconstituir nenhum token válido. expira_em é sempre
-- estendido de novo (mais 15 dias) toda vez que o dispositivo é
-- reconhecido — sliding window, não janela fixa desde o 1º "confiar".
CREATE TABLE IF NOT EXISTS usuarios_dispositivos_confiaveis (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    usuario_id INTEGER NOT NULL REFERENCES usuarios(id),
    token_hash TEXT NOT NULL UNIQUE,
    expira_em DATETIME NOT NULL,
    criado_em DATETIME DEFAULT (datetime('now','localtime')),
    ultimo_uso_em DATETIME
);
CREATE INDEX IF NOT EXISTS idx_dispositivos_confiaveis_usuario ON usuarios_dispositivos_confiaveis(usuario_id);

-- "Esqueci minha senha" (24/09/2026, "Coloca recuperar a senha e enviar
-- link para e-mail") — link de recuperação por e-mail, sempre por e-mail
-- (nunca WhatsApp — número pessoal do consultor não é canal de recuperação
-- de conta, diferente do 2FA que já tem WhatsApp cadastrado como 2º
-- fator). token_hash nunca guarda o token cru (mesma disciplina de
-- usuarios_dispositivos_confiaveis/2FA) — o valor cru só existe no link
-- mandado por e-mail. usado_em marca uso único: token já consumido nunca
-- funciona de novo, mesmo dentro da validade. expira_em fixo em 1h desde a
-- criação (includes/recuperar_senha.php), sem sliding window — link de
-- e-mail é bem mais curto-lived que "confiar no dispositivo".
CREATE TABLE IF NOT EXISTS usuarios_reset_senha (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    usuario_id INTEGER NOT NULL REFERENCES usuarios(id),
    token_hash TEXT NOT NULL UNIQUE,
    expira_em DATETIME NOT NULL,
    usado_em DATETIME,
    criado_em DATETIME DEFAULT (datetime('now','localtime'))
);
CREATE INDEX IF NOT EXISTS idx_reset_senha_usuario ON usuarios_reset_senha(usuario_id);

-- Contratos gerados e enviados pra assinatura eletrônica (Assinafy) — mesmo
-- padrão do JurídicoSaaS (includes/assinafy.php). 1:N com oportunidades
-- porque pode gerar de novo (reenvio, correção) — histórico fica todo aqui.
CREATE TABLE IF NOT EXISTS contratos (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    oportunidade_id INTEGER NOT NULL REFERENCES oportunidades(id),
    -- Preenchido só quando tipo='venda' — desambigua QUAL negociação de
    -- revenda gerou esse contrato (um mesmo veículo/oportunidade pode ter
    -- mais de uma linha em `vendas` ao longo do tempo, se uma negociação
    -- cair e outro comprador aparecer depois). NULL pra contrato de compra.
    venda_id INTEGER REFERENCES vendas(id),
    tipo TEXT NOT NULL DEFAULT 'compra' CHECK (tipo IN ('compra', 'venda')),
    nome TEXT DEFAULT '',              -- nome do documento (ex: "Contrato de Compra - João Silva")
    campos_json TEXT DEFAULT '{}',     -- snapshot dos dados usados no merge, pra auditoria
    -- ZapSign substituiu a Assinafy em 13/09/2026 (includes/zapsign.php).
    -- assinafy_assignment_id não tem equivalente na ZapSign (cria
    -- documento+signatário numa chamada só) — mantido só por histórico de
    -- contrato antigo, nunca mais escrito.
    zapsign_doc_token TEXT DEFAULT '',
    zapsign_signer_token TEXT DEFAULT '',
    assinafy_assignment_id TEXT DEFAULT '',
    sign_url TEXT DEFAULT '',
    -- 'cancelado' (02/10/2026) — nunca vem da ZapSign, só a própria
    -- aplicação marca: quando um NOVO contrato é gerado pra mesma
    -- negociação (mesma oportunidade na compra, mesma venda_id na venda),
    -- qualquer contrato ANTERIOR ainda 'enviado'/'visualizado' pra essa
    -- negociação vira 'cancelado' sozinho — ver
    -- cancelarContratosAnterioresDaNegociacao() (includes/contratos.php).
    -- Existe pra nunca deixar um link de assinatura antigo, com dado
    -- errado, vivo e esquecido: achado real, "contrato foi gerado mas não
    -- assinado, precisa alterar o parcelamento" — gerar outro contrato
    -- certo nunca invalidava o antigo, que continuava assinável de
    -- verdade. zapsignSincronizarContrato() recusa processar/fechar
    -- negociação em cima de um contrato já 'cancelado', mesmo que a
    -- ZapSign reporte ele como assinado (cliente usou o link antigo por
    -- engano) — rede de segurança final, nunca confia só em "ninguém vai
    -- usar o link errado".
    status TEXT NOT NULL DEFAULT 'gerado'
        CHECK (status IN ('gerado', 'enviado', 'visualizado', 'assinado', 'recusado', 'erro', 'cancelado')),
    motivo_recusa TEXT DEFAULT '',
    -- Quando o status virou 'assinado' de verdade (não confundir com
    -- updated_at, que muda em qualquer sincronização) — pedido pra mostrar
    -- "que dia ele assina contrato" no detalhe do cliente.
    assinado_em DATETIME,
    -- PDF do contrato — Drive é preferido, arquivo_url é fallback local
    -- (storage/uploads/, mesmo padrão de oportunidade_documentos); começa a
    -- existir já na geração (ainda sem assinar) e é sobrescrito pela versão
    -- assinada quando ela chega — sempre é "a versão mais atual", pra dar
    -- pra visualizar em admin/ver_contrato.php a qualquer momento.
    drive_file_id TEXT DEFAULT '',
    arquivo_url TEXT DEFAULT '',
    pdf_assinado_url TEXT DEFAULT '',  -- não usado (nunca escrito) — mantido só por compat com bancos já criados
    -- Status de entrega do aviso automático de "contrato assinado"
    -- (notificarAssinaturaContrato()) por canal — 30/09/2026. NULL = nunca
    -- confirmado entregue (nem tentou, ou tentou e falhou); preenchido =
    -- pelo menos 1 envio com sucesso confirmado, nunca volta a NULL depois.
    aviso_whatsapp_enviado_em DATETIME,
    aviso_email_enviado_em DATETIME,
    -- Status do e-mail complementar mandado na GERAÇÃO do contrato (não
    -- confundir com aviso_email_enviado_em acima, que é do aviso de
    -- ASSINATURA confirmada — momento e público diferentes) — 30/09/2026,
    -- "status contrato entregue no email - ou falha email não existe ou
    -- erro api". NULL = contrato gerado antes desta coluna existir (nunca
    -- checado). 'sem_email' = cliente/comprador sem e-mail cadastrado,
    -- nada a tentar. 'falhou' = tentou e a API/credencial deu erro.
    -- 'entregue' = sucesso confirmado (só aí envio_email_em é preenchido).
    envio_email_status TEXT CHECK (envio_email_status IS NULL OR envio_email_status IN ('entregue', 'sem_email', 'falhou')),
    envio_email_em DATETIME,
    -- Signatários ALÉM da contraparte (vendedor/comprador) — 02/10/2026,
    -- "tou falando que todos precisam assinar... bota as duas testemunhas
    -- para assinar". Até aqui FASTCAR e as 2 testemunhas só apareciam
    -- IMPRESSAS no PDF (linha em branco, nunca uma assinatura eletrônica
    -- de verdade) — zapsignCriarDocumentoEAssinatura() sempre mandava só
    -- 1 signatário pra ZapSign. JSON {"fastcar":{"token":...,"sign_url":...},
    -- "testemunha1":{...},"testemunha2":{...}} — só as chaves configuradas
    -- em Configurações (nome preenchido) entram aqui; sem config nenhuma,
    -- fica '{}' e o contrato segue só com a contraparte assinando (nunca
    -- bloqueia a geração por falta de testemunha/representante cadastrado).
    zapsign_signers_extra_json TEXT DEFAULT '{}',
    created_by INTEGER REFERENCES usuarios(id),
    created_at DATETIME DEFAULT (datetime('now','localtime')),
    updated_at DATETIME DEFAULT (datetime('now','localtime'))
);
CREATE INDEX IF NOT EXISTS idx_contratos_oportunidade ON contratos(oportunidade_id);
CREATE INDEX IF NOT EXISTS idx_contratos_zapsign_doc ON contratos(zapsign_doc_token);

-- Módulo de VENDAS (14/09/2026) — Fastcar revende um veículo já comprado
-- (frota = oportunidades com etapa='fechado'). Cada linha aqui é UMA
-- negociação de revenda pra um veículo específico; pode ter mais de uma ao
-- longo do tempo se uma cair (etapa='cancelada') e outro comprador
-- aparecer depois — por isso 1:N com oportunidades, nunca 1:1. Dados do
-- veículo em si (marca/modelo/placa/renavam/chassi/banco_financiamento/
-- saldo_financiamento_atual) NÃO são duplicados aqui — vêm sempre de
-- oportunidades (mesma fonte de verdade); só o que é específico da REVENDA
-- (comprador, condições da venda) mora aqui. Segue o mesmo padrão de
-- disciplina de etapa do funil de compra (mudarEtapaVenda(), nunca UPDATE
-- direto — includes/vendas.php).
CREATE TABLE IF NOT EXISTS vendas (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    -- Nullable desde 17/09/2026 (lead por WhatsApp, ver includes/vendas.php
    -- ::criarOuAbrirVendaLead()) — um comprador pode entrar em contato ANTES
    -- de saber qual veículo específico da frota quer; só vira NOT NULL de
    -- fato quando o vendedor confirma o match. Negociação criada manualmente
    -- (botão "Vender" em admin/veiculos.php, fluxo original) continua
    -- nascendo com oportunidade_id já preenchido, etapa='negociacao' direto.
    oportunidade_id INTEGER REFERENCES oportunidades(id),

    -- 'whatsapp'/'qualificacao_ia'/'sem_perfil' (17/09/2026) — espelham as
    -- etapas de entrada do funil de COMPRA (includes/oportunidades.php),
    -- só usadas quando origem='whatsapp': lead ainda conversando com a IA,
    -- antes de virar negociação de verdade com veículo confirmado.
    -- Negociação criada manualmente nunca passa por elas, vai direto pra
    -- 'negociacao'.
    etapa TEXT NOT NULL DEFAULT 'negociacao'
        CHECK (etapa IN ('whatsapp', 'qualificacao_ia', 'crm_preenchido', 'negociacao', 'contrato_enviado', 'vendido', 'cancelada', 'sem_perfil')),
    -- 'manual' (padrão, fluxo original — vendedor/admin abre a partir de um
    -- veículo já na frota) ou 'whatsapp' (lead entrou sozinho pela instância
    -- Z-API dedicada de vendas, qualificado por IA antes de virar negociação).
    origem TEXT NOT NULL DEFAULT 'manual' CHECK (origem IN ('manual', 'whatsapp')),
    -- Atribuição de clique em anúncio (19/09/2026, "sistema registrar
    -- campanhas de vendas também") — mesmo mecanismo de
    -- oportunidades.canal_origem/campanha_origem/anuncio_origem
    -- (extrairOrigemAnuncio(), chatbot-whatsapp/includes/mensagens.php,
    -- já genérica), só que só é preenchido quando origem='whatsapp'; lead
    -- criado manualmente (botão "Vender" na frota) nunca tem clique de
    -- anúncio nenhum por trás, fica vazio mesmo.
    canal_origem TEXT DEFAULT '',
    campanha_origem TEXT DEFAULT '',
    anuncio_origem TEXT DEFAULT '',
    -- 29/09/2026, CPL — mesmo par last-touch de clientes.*, ver comentário lá.
    origem_ad_id_last TEXT DEFAULT '',
    origem_ctwa_clid TEXT DEFAULT '',
    origem_atualizada_em DATETIME,
    responsavel_id INTEGER REFERENCES usuarios(id),
    proxima_acao TEXT DEFAULT '',
    proxima_acao_em DATETIME,
    motivo_cancelamento TEXT DEFAULT '',
    -- Motivo de 'sem_perfil' (mesmo espírito de oportunidades.motivo_perda).
    motivo_perda TEXT DEFAULT '',
    -- Resumo gerado pela IA ao concluir a qualificação (bloco equivalente ao
    -- resumo_ia de oportunidades) — o vendedor que assumir vê isso, não só
    -- o card vazio (mesma regra #4 do CLAUDE.md aplicada aqui).
    resumo_ia TEXT DEFAULT '',
    -- O que o comprador disse que procura, em texto livre, ANTES de
    -- confirmar/vincular um veículo específico da frota (oportunidade_id) —
    -- nunca inventado, só o que a IA extraiu da conversa.
    veiculo_interesse_texto TEXT DEFAULT '',
    -- Uso pretendido do veículo — "passeio"/"aplicativo"/"utilitario" (sem
    -- CHECK de propósito: extraído por IA, texto livre em vez de enum
    -- travado, pra nunca bloquear um valor que não bata 100% com as 3
    -- opções sugeridas) — 17/09/2026, pedido José/Jean: "tipo de carro
    -- para passeio o aplicativo utilitário".
    tipo_uso_veiculo TEXT DEFAULT '',
    forma_pagamento_pretendida TEXT DEFAULT '',
    -- Orçamento do comprador (17/09/2026, "qual a entrada valor da entrada
    -- que você tem, valor da parcela em seu orçamento") — nunca inventado,
    -- só o que a pessoa disse; nullable de propósito (regra #3, não é
    -- "0" quando não informado, é "não sabemos ainda").
    tipo_veiculo_interesse TEXT, -- 'carro'/'moto'/'outro' (24/10/2026, entrada mínima por tipo)
    categoria_veiculo_interesse TEXT, -- 'hibrido'/'suv'/'utilitario'/'comum' (24/10/2026, entrada mínima)
    ano_veiculo_interesse INTEGER, -- ano mínimo procurado (aplicativo 2020+ = entrada maior)
    valor_entrada_disponivel REAL,
    valor_parcela_orcamento REAL,
    urgencia TEXT DEFAULT '',
    -- Leitura viva da IA sobre a prontidão de compra do lead (19/09/2026,
    -- "crm tem tá preechido igual na compra lead quente frio e mornos") —
    -- mesmo conceito de oportunidades.temperatura_lead, mas critério
    -- adaptado ao COMPRADOR: sinal principal é ter orçamento definido
    -- (entrada/parcela) + veículo específico já identificado + urgência
    -- real pra decidir = "quente"; ainda pesquisando, sem orçamento nem
    -- veículo confirmado, sem pressa = "frio"; "morno" no meio.
    temperatura_lead TEXT DEFAULT '' CHECK (temperatura_lead IN ('', 'frio', 'morno', 'quente')),
    -- Último oportunidade_id (frota) pra quem a IA já mandou foto/vídeo
    -- do catálogo NESTA conversa (17/09/2026, "ela precisa enviar fotos
    -- do veículos - vídeo") — evita mandar a mesma mídia de novo a cada
    -- turno enquanto o comprador ainda não confirmou o vínculo de verdade
    -- (vincularVeiculoVenda(), sempre humano). NULL = nunca mandou nada
    -- ainda nesta conversa.
    midia_sugerida_enviada_para INTEGER REFERENCES oportunidades(id),

    -- Confirmação de visita presencial à Fastcar (15/10/2026, "ajuda
    -- construir qualificação da ia para venda fazer cliente agentdar
    -- visita na fastcar") — tri-state igual
    -- oportunidades.aceita_ligacao_consultor: NULL = ainda não perguntado;
    -- 1/0 = cliente confirmou/recusou vir ver os veículos pessoalmente.
    -- Confirmado com o usuário: essa resposta (sim OU não, nunca "ainda
    -- não respondida") passa a ser EXIGIDA pra qualificacao_completa=true
    -- — recusar vir não trava nada (o vendedor fecha por telefone, mesmo
    -- fallback de sempre), só a pergunta nunca feita/respondida trava.
    aceita_visitar_fastcar INTEGER,
    -- Dia/horário que o cliente comprometeu, em TEXTO LIVRE exatamente
    -- como foi dito (ex: "sábado de manhã", "quinta às 15h") — nunca um
    -- DATE calculado pela própria IA (regra #3: "sábado que vem" resolvido
    -- errado contra a data de hoje seria pior que deixar em texto livre
    -- pro vendedor confirmar o dia exato por telefone).
    visita_dia_horario_texto TEXT DEFAULT '',
    -- Quando aceita_visitar_fastcar virou 1 de verdade a 1ª vez (nunca
    -- retroage se a pessoa mudar de ideia depois) — útil pra
    -- dashboard/métrica futura de taxa de confirmação de visita.
    visita_confirmada_em DATETIME,
    -- Data real (AAAA-MM-DD) que a IA resolveu a partir do texto livre
    -- acima, usando a data de hoje como contexto (22/10/2026, "ideia que
    -- ia qualifique faça o agendamento aqui na fastcar" — reverte, só pra
    -- este campo, a regra #3 original documentada em
    -- visita_dia_horario_texto: aqui a IA GERA a data de verdade, em vez
    -- de deixar só o texto literal). Sempre sobrescreve quando muda
    -- (igual o texto livre — remarcação), mas só grava quando a IA
    -- devolve uma data válida e plausível
    -- (iaVendasDataResolvidaValida(), includes/ia_qualificacao_vendas.php)
    -- — nunca grava data inválida/no passado/longe demais, pra nunca
    -- confiar cegamente em matemática de data feita por LLM. NUNCA
    -- substitui visita_dia_horario_texto, que continua a fonte de
    -- verdade do que o cliente disse literalmente — esta é só
    -- auxiliar/derivada, pra relatório/filtro/lembrete futuro.
    visita_data_resolvida TEXT DEFAULT '',
    -- Marcado manualmente pelo VENDEDOR quando o cliente chega de
    -- verdade na Fastcar (22/10/2026, "vim até local e cliente
    -- confirmar" — confirmado via AskUserQuestion: botão manual, nunca
    -- inferido automaticamente de nenhum sinal). Conceito independente
    -- da confirmação por WhatsApp acima (aceita_visitar_fastcar/
    -- visita_confirmada_em) — pode haver comparecimento sem confirmação
    -- prévia (cliente apareceu sem combinar antes) ou confirmação sem
    -- comparecimento (combinou e não veio). NULL = ainda não compareceu.
    visita_compareceu_em DATETIME,

    -- Lembrete da visita PEDIDO pelo cliente (17/11/2026, "opção 3"): o
    -- cliente toca "📲 Quero o lembrete no WhatsApp" no formulário e manda a
    -- mensagem — só aí o sistema pode mandar o lembrete no dia (nunca envio
    -- não pedido). Telefone = o número que pediu (pode diferir do cadastro).
    lembrete_visita_pedido_em DATETIME,
    lembrete_visita_telefone TEXT DEFAULT '',
    lembrete_visita_enviado_para TEXT DEFAULT '',  -- data (Y-m-d) da visita cujo lembrete já saiu
    lembrete_visita_resposta TEXT DEFAULT '',      -- '' | 'confirmou' | 'reagendar'

    -- Qualificação civil do COMPRADOR — colunas próprias aqui, não
    -- `clientes`: comprador de revenda é um contato diferente do vendedor
    -- original que trouxe o veículo pra Fastcar, e o mesmo telefone
    -- poderia em tese aparecer nos dois papéis em momentos diferentes —
    -- clientes.telefone é UNIQUE pro funil de COMPRA, não serviria aqui.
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
    -- Token do wizard público de documentos do COMPRADOR (19/09/2026,
    -- "espelhar compra - subir os documentos... ter link igual de compra"),
    -- mesmo mecanismo de oportunidades.documentos_token — link mandado via
    -- WhatsApp, sem login (public/documentos_venda.php).
    documentos_token TEXT,
    -- Mesmo mecanismo de oportunidades.documentos_confirmados_em — marca
    -- que o comprador já revisou o resumo final e confirmou; editar um
    -- documento depois disso zera de novo, forçando revisão (mesmo rito
    -- do wizard de compra).
    documentos_confirmados_em DATETIME,

    -- Condições da venda — Quadro-Resumo do contrato-mestre de venda
    -- (includes/contratos_pdf.php::gerarPdfContratoVenda(), transcrito de
    -- 01_Contrato_Mestre_FASTCAR_Venda_Quitacao_Futura.docx)
    -- 27/10/2026 — contrato de LOCAÇÃO pura reaproveita esta tabela
    -- (includes/locacao.php): 'venda' (padrão) ou 'locacao'; o Quadro-Resumo
    -- da locação mora em locacao_dados_json (chaves de LOCACAO_CAMPOS).
    tipo_contrato TEXT NOT NULL DEFAULT 'venda' CHECK (tipo_contrato IN ('venda', 'locacao')),
    locacao_dados_json TEXT DEFAULT '{}',
    -- 27/10/2026 — campos do Quadro-Resumo da promissória que não são
    -- derivados da negociação (chaves de PROMISSORIA_CAMPOS, includes/promissoria.php).
    promissoria_dados_json TEXT DEFAULT '{}',
    modelo_contrato TEXT NOT NULL DEFAULT 'promissoria', -- 'promissoria' | 'posse' (só tipo_contrato='venda')
    km_entrega INTEGER,
    preco_venda REAL,                  -- "Preço ajustado entre FASTCAR e COMPRADOR"
    valor_pago_contratacao REAL,       -- valor pago pelo comprador na contratação
    forma_pagamento TEXT DEFAULT '',
    saldo_preco_devido REAL,           -- NULL/0 = "inexistente" no Quadro-Resumo
    prazo_quitacao_meses INTEGER DEFAULT 24,  -- nunca > 24 (mesmo limite da cláusula 3.1 do modelo)
    -- Testemunha 2 do contrato de venda — mesmo mecanismo do lado de
    -- compra (ver oportunidades.testemunha2_usuario_id); testemunha 1 é
    -- sempre responsavel_id (o vendedor daquela negociação), sem coluna
    -- própria.
    testemunha2_usuario_id INTEGER REFERENCES usuarios(id),
    data_limite_quitacao DATE,
    prestacao_contas_texto TEXT DEFAULT '',
    seguro_texto TEXT DEFAULT '',
    ipva_responsavel_texto TEXT DEFAULT '',
    multas_texto TEXT DEFAULT 'COMPRADOR, na extensão legal aplicável',
    rastreador_texto TEXT DEFAULT '',
    prazo_transferencia_dias INTEGER,
    penalidade_atraso_texto TEXT DEFAULT '',    -- coluna legada, sem edição/exibição nova desde 06/10/2026 — ver multa_atraso_parcelas_texto
    -- 06/10/2026 — substitui penalidade_atraso_texto (multa que protegia o
    -- COMPRADOR de atraso da FASTCAR) por uma multa do lado oposto
    -- (protege a FASTCAR de atraso do COMPRADOR nas próprias parcelas,
    -- Cláusula 12.5 em includes/contratos_pdf.php) — texto livre, nunca
    -- vem preenchido sozinho (regra #3, "consultor decide caso a caso").
    multa_atraso_parcelas_texto TEXT DEFAULT '',

    -- Bem recebido como parte do pagamento da entrada (26/09/2026, "Jean
    -- quer em módulos promissórias vendas" — réplica do fluxo do sistema
    -- antigo, fastcar.site: "Receber bem como parte do pagamento da
    -- entrada", veículo OU outro bem). bem_troca_valor entra no Quadro-
    -- Resumo/contrato, mas NUNCA em valor_pago_contratacao (que só soma
    -- dinheiro de verdade recebido via PIX — venda_entrada_partes abaixo
    -- — pra não inflar a receita automática de finGerarReceitaVendaAssinatura()
    -- com um ativo não-monetário; registrar o bem no patrimônio da empresa
    -- continua manual, decisão separada, nunca automática).
    bem_troca_recebido INTEGER NOT NULL DEFAULT 0,
    bem_troca_tipo TEXT DEFAULT '' CHECK (bem_troca_tipo IN ('', 'veiculo', 'outro')),
    bem_troca_nome TEXT DEFAULT '',        -- "usado como Marca no contrato"
    bem_troca_valor REAL,
    bem_troca_modelo_ano TEXT DEFAULT '',
    bem_troca_ano_fabricacao TEXT DEFAULT '',
    bem_troca_cor TEXT DEFAULT '',
    bem_troca_placa TEXT DEFAULT '',
    bem_troca_chassi TEXT DEFAULT '',
    bem_troca_renavam TEXT DEFAULT '',

    -- Termos do parcelamento do saldo remanescente, persistidos quando o
    -- card "Financeiro — plano de parcelamento" gera de verdade (só pra
    -- poder citar no Quadro-Resumo do contrato — "Saldo Remanescente:
    -- financiado em Nx de R$Y, vencendo todo dia Z" — antes esses valores
    -- só existiam de passagem no POST, nunca ficavam gravados na venda).
    parcelamento_valor_parcela REAL,
    parcelamento_qtd_parcelas INTEGER,
    parcelamento_primeira_parcela_data DATE,
    -- 22/10/2026, "cliente quer pagar valor semanal como fazemos" —
    -- 'mensal' (padrão, sempre foi o único caso até aqui) ou 'semanal'.
    -- Só afeta o plano LOCAL (finGerarPlanoParcelamentoVenda()); converter
    -- pra cobrança real do Asaas continua travado quando for 'semanal' —
    -- o Asaas (installmentCount) só sabe cobrar com cadência mensal.
    parcelamento_periodicidade TEXT NOT NULL DEFAULT 'mensal' CHECK (parcelamento_periodicidade IN ('mensal', 'semanal')),

    data_venda DATE,                   -- quando etapa vira 'vendido'

    -- 30/09/2026 — conformidade WhatsApp: mesmo par de `clientes.optout_*`,
    -- espelhado aqui porque o comprador de revenda não vira `clientes`
    -- (ver comentário acima). Não há automação proativa do lado de vendas
    -- hoje (categoria A só existe no funil de compra), mas o gatilho de
    -- opt-out por palavra-chave é checado nos 2 webhooks por igual ("em
    -- qualquer canal", regra 4 da spec) — fica pronto pro dia em que um
    -- envio ativo automático de vendas existir.
    optout_whatsapp INTEGER NOT NULL DEFAULT 0,
    optout_em DATETIME,

    -- Anotação livre do vendedor, editável direto na linha da tabela de
    -- admin/vendas.php — 01/10/2026, "adicionar campo para recado tanto na
    -- compra e revenda" (compra já tinha desde 29/09/2026, ver
    -- oportunidades.observacao_manual acima; aqui é a mesma mecânica
    -- espelhada pro lado de vendas). Enquanto a negociação tá ativa, texto
    -- livre digitado por quem quiser; quando já encerrada
    -- (cancelada/sem_perfil), a tela reaproveita
    -- motivo_cancelamento/motivo_perda em vez desse campo — ver
    -- atualizarObservacaoManualVenda() em includes/vendas.php.
    observacao_manual TEXT DEFAULT '',

    created_at DATETIME DEFAULT (datetime('now','localtime')),
    updated_at DATETIME DEFAULT (datetime('now','localtime'))
);
CREATE INDEX IF NOT EXISTS idx_vendas_oportunidade ON vendas(oportunidade_id);
CREATE INDEX IF NOT EXISTS idx_vendas_etapa ON vendas(etapa);
CREATE INDEX IF NOT EXISTS idx_vendas_proxima_acao ON vendas(proxima_acao_em);
CREATE INDEX IF NOT EXISTS idx_vendas_responsavel ON vendas(responsavel_id, etapa);
-- 29/09/2026, "melhora velocidade" — usado em toda leitura por telefone do
-- comprador (WhatsApp Box de vendas, polling a cada 5s; dedup/round-robin
-- em includes/vendas.php) — sem índice, cada uma varria a tabela inteira.
CREATE INDEX IF NOT EXISTS idx_vendas_comprador_telefone ON vendas(comprador_telefone);
-- Só 1 negociação ATIVA por veículo por vez (negociacao/contrato_enviado)
-- — trava também no banco (índice único parcial), não só na aplicação;
-- uma negociação cancelada libera o veículo pra uma nova tentativa.
CREATE UNIQUE INDEX IF NOT EXISTS idx_vendas_ativa_por_veiculo
    ON vendas(oportunidade_id) WHERE etapa IN ('negociacao', 'contrato_enviado');

-- Partes da entrada, pagas via PIX em datas diferentes (26/09/2026, réplica
-- do sistema antigo — "Valor 1ª parte no PIX"/"Data 1ª parte no PIX" etc,
-- quantas partes o vendedor precisar) — cada linha é 1 pagamento previsto;
-- a soma delas é o que vendas.valor_pago_contratacao guarda (sempre
-- recalculada junto, includes/vendas.php::salvarEntradaPartesVenda()).
CREATE TABLE IF NOT EXISTS venda_entrada_partes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    venda_id INTEGER NOT NULL REFERENCES vendas(id),
    parte_numero INTEGER NOT NULL,
    valor REAL NOT NULL,
    data_prevista DATE,
    forma TEXT NOT NULL DEFAULT 'pix' CHECK (forma IN ('pix','especie')), -- 31/10/2026: PIX ou dinheiro em espécie
    created_at DATETIME DEFAULT (datetime('now','localtime')),
    UNIQUE(venda_id, parte_numero)
);
CREATE INDEX IF NOT EXISTS idx_venda_entrada_partes_venda ON venda_entrada_partes(venda_id);

-- Catálogo de fotos/vídeos de um veículo da frota, pra revenda (17/09/2026,
-- pedido José/Jean: "ela precisa enviar fotos do veículos - vídeo") — vive
-- ligado à OPORTUNIDADE (o veículo em si), não a uma negociação de venda
-- específica: uma vez cadastrado, fica disponível pra qualquer tentativa de
-- venda futura desse mesmo veículo (negociação cancelada + reaberta com
-- outro comprador reaproveita o mesmo catálogo, sem reupload). Mesmo padrão
-- Drive-preferido/local-fallback de oportunidade_documentos/whatsapp_mensagens
-- (includes/vendas.php::salvarMidiaRevenda()) — arquivo entra na MESMA pasta
-- do Drive do cliente original (que já tem os documentos de compra desse
-- veículo), sem precisar de pasta nova.
CREATE TABLE IF NOT EXISTS veiculo_midias_revenda (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    oportunidade_id INTEGER NOT NULL REFERENCES oportunidades(id),
    tipo TEXT NOT NULL CHECK (tipo IN ('foto', 'video')),
    mime TEXT NOT NULL DEFAULT '',
    drive_file_id TEXT DEFAULT '',
    arquivo_url TEXT DEFAULT '',
    legenda TEXT DEFAULT '',
    destaque INTEGER NOT NULL DEFAULT 0, -- 07/11/2026: foto de capa do carro (1 por veículo)
    created_at DATETIME DEFAULT (datetime('now','localtime'))
);
CREATE INDEX IF NOT EXISTS idx_veiculo_midias_oportunidade ON veiculo_midias_revenda(oportunidade_id);

-- Módulo de checklist de vistoria/avaliação do veículo (21/09/2026,
-- "temos montar modulo de chelist de verificação do veiculo na venda
-- compra acho ser global"), includes/veiculo_avaliacoes.php. GLOBAL de
-- propósito — mesma tabela serve tanto a vistoria de ENTRADA (compra, o
-- vendedor original entrega o carro pra Fastcar) quanto a de SAÍDA (venda,
-- o comprador novo recebe o carro da Fastcar); `tipo` distingue as duas.
-- oportunidade_id é sempre o veículo (nunca nulo — toda avaliação é sobre
-- um carro específico da frota/funil); venda_id só é preenchido quando
-- tipo='venda' (qual negociação/comprador está recebendo o carro agora —
-- mesmo padrão dual-FK já usado em `contratos`/`fin_lancamentos`).
CREATE TABLE IF NOT EXISTS veiculo_avaliacoes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    oportunidade_id INTEGER NOT NULL REFERENCES oportunidades(id),
    venda_id INTEGER REFERENCES vendas(id),
    tipo TEXT NOT NULL CHECK (tipo IN ('compra', 'venda')),
    -- 22/09/2026, "avaliação tem ter opção de moto carro" — checklist
    -- diferente de verdade por tipo de veículo (não só rótulo, que já
    -- tinha sido generalizado em 21/09 pra cobrir os dois sem esse
    -- campo). Escolhido pelo avaliador/consultor na hora de criar a
    -- vistoria (não dá pra derivar sozinho, oportunidades/vendas não
    -- guardam tipo de veículo hoje) — default 'carro' só pra instalação
    -- nova (nunca chutado numa vistoria já criada, ver migração).
    tipo_veiculo TEXT NOT NULL DEFAULT 'carro' CHECK (tipo_veiculo IN ('carro', 'moto')),
    -- Quem vai fazer a vistoria — atribuído por super_admin/supervisor ou
    -- pelo responsável do próprio negócio (consultor na compra, vendedor na
    -- venda); NULL até alguém atribuir. Perfil dedicado 'avaliador'
    -- (usuarios.perfil), mas super_admin também pode assumir uma avaliação.
    avaliador_id INTEGER REFERENCES usuarios(id),
    km_atual INTEGER,
    status TEXT NOT NULL DEFAULT 'pendente' CHECK (status IN ('pendente', 'em_andamento', 'concluida')),
    observacoes_gerais TEXT DEFAULT '',
    concluida_em DATETIME,
    -- Termo de entrega/vistoria (PDF) + assinatura eletrônica via ZapSign —
    -- mesmos campos de `contratos`, guardados aqui direto (arquivo próprio
    -- de sincronização, includes/veiculo_avaliacoes.php::sincronizarTermoAvaliacao(),
    -- nunca reaproveitando zapsignSincronizarContrato() — essa função já é
    -- complexa o bastante amarrada a mudarEtapa()/mudarEtapaVenda(), que não
    -- fazem sentido pra um termo de vistoria).
    zapsign_doc_token TEXT DEFAULT '',
    zapsign_signer_token TEXT DEFAULT '',
    sign_url TEXT DEFAULT '',
    -- 06/10/2026, "Não enviar checlist de retirada do veiculo pelo
    -- zapsiner - vamos fazer documento interno cliente só da uma aceite
    -- ao receber no email o link - termo ciente": o termo de entrega
    -- PAROU de ir pra assinatura eletrônica via ZapSign (os 3 campos
    -- zapsign_*/sign_url acima ficam só pra registro de venda já
    -- enviada antes dessa mudança, nenhuma linha NOVA preenche eles
    -- mais) — 'confirmado' é o estado novo (cliente clicou "estou
    -- ciente" no link recebido por e-mail), 'assinado'/'recusado'
    -- continuam aceitos só pra não quebrar histórico antigo.
    termo_status TEXT NOT NULL DEFAULT '' CHECK (termo_status IN ('', 'gerado', 'enviado', 'confirmado', 'assinado', 'recusado')),
    -- Reaproveitado pros dois fluxos: data em que a ZapSign confirmou a
    -- assinatura (histórico antigo) OU data em que o cliente confirmou
    -- o Termo Ciente pelo link (fluxo atual) — é sempre "quando o
    -- destinatário deu o aceite final", só muda COMO isso aconteceu.
    termo_assinado_em DATETIME,
    -- Token do link público (public/termo_ciente.php?token=...), mesmo
    -- padrão bin2hex(random_bytes(20)) de getOuCriarTokenDocumentos() —
    -- gerado 1x, nunca muda depois (reenviar usa o mesmo link).
    termo_ciente_token TEXT DEFAULT '',
    termo_ciente_enviado_em DATETIME,
    -- Prova leve do aceite — IP/navegador de quem clicou, gravados só na
    -- hora da confirmação (nunca antes). Nunca é assinatura eletrônica
    -- de verdade, só contexto de auditoria de um clique num link único.
    termo_ciente_ip TEXT DEFAULT '',
    termo_ciente_user_agent TEXT DEFAULT '',
    -- Ressalva opcional que o cliente pode escrever ao confirmar (ex:
    -- "recebi, mas o retrovisor direito está trincado") — nunca some o
    -- checklist original, só acrescenta o que o destinatário quis
    -- registrar na hora do aceite.
    termo_ciente_ressalva TEXT DEFAULT '',
    -- 08/10/2026, assinatura presencial na retirada do veículo —
    -- "possivel cleinte assinar retirada do veiculo no celular mesmo
    -- campo assinar tela... o avalista mostra abre campo ele assina".
    -- Canal COMPLEMENTAR ao link por e-mail (confirmarTermoCiente()):
    -- o avaliador mostra a tela e o comprador desenha a assinatura com
    -- o dedo direto em admin/avaliacao.php, sem precisar de e-mail.
    -- Mesmo resultado final (termo_status='confirmado'), só o canal e a
    -- prova mudam — 'link' = IP/navegador de quem clicou, 'presencial'
    -- = a imagem da assinatura em si, abaixo.
    termo_ciente_canal TEXT DEFAULT '' CHECK (termo_ciente_canal IN ('', 'link', 'presencial')),
    termo_ciente_assinatura_drive_file_id TEXT DEFAULT '',
    termo_ciente_assinatura_arquivo_url TEXT DEFAULT '',
    -- 28/11/2026, cláusula opcional no termo da venda: comprador assume toda a
    -- responsabilidade pelo veículo após a retirada (1 = inclui, padrão).
    termo_clausula_responsabilidade INTEGER DEFAULT 1,
    termo_manutencao_json TEXT DEFAULT '',
    garantia_status TEXT DEFAULT '',
    garantia_comprovante_msg_id INTEGER,
    garantia_comprovante_em DATETIME,
    garantia_validada_em DATETIME,
    garantia_validada_por INTEGER,
    garantia_obs TEXT DEFAULT '',
    drive_file_id TEXT DEFAULT '',
    arquivo_url TEXT DEFAULT '',
    created_by INTEGER REFERENCES usuarios(id),
    created_at DATETIME DEFAULT (datetime('now','localtime')),
    updated_at DATETIME DEFAULT (datetime('now','localtime'))
);
CREATE INDEX IF NOT EXISTS idx_veiculo_avaliacoes_oportunidade ON veiculo_avaliacoes(oportunidade_id);
CREATE INDEX IF NOT EXISTS idx_veiculo_avaliacoes_venda ON veiculo_avaliacoes(venda_id);
CREATE INDEX IF NOT EXISTS idx_veiculo_avaliacoes_avaliador ON veiculo_avaliacoes(avaliador_id);
-- 14/10/2026, "melhore velocidade dos sistema" — listarAvaliacoesConcluidas()
-- sem filtro de avaliador (aba "Concluídas" pra super_admin/supervisor,
-- admin/avaliacoes.php) fazia SCAN completo da tabela + sort em disco;
-- medido contra 20.000 linhas simuladas, esse índice cobre o filtro
-- (status='concluida') E a ordenação (concluida_em DESC) de uma vez só —
-- confirmado 37x mais rápido nesse caso, sem regressão no caso filtrado
-- por avaliador (que já tinha o próprio índice, mesma velocidade com ou
-- sem este).
CREATE INDEX IF NOT EXISTS idx_veiculo_avaliacoes_status_concluida ON veiculo_avaliacoes(status, concluida_em);
-- Parcial — só exige unicidade entre tokens de fato gerados, nunca entre
-- as várias linhas que ainda têm '' (default antes do 1º envio).
CREATE UNIQUE INDEX IF NOT EXISTS idx_veiculo_avaliacoes_termo_ciente_token ON veiculo_avaliacoes(termo_ciente_token) WHERE termo_ciente_token != '';

-- Itens fixos do checklist (avarias/motor/suspensão/vazamentos/estofado —
-- includes/veiculo_avaliacoes.php::VEICULO_AVALIACAO_ITENS_PADRAO), 1 linha
-- por item já criada junto da avaliação (nunca "aparece" um item novo sem
-- ter sido semeado — mesmo espírito de garantirLinhasDocumentosObrigatorios()).
CREATE TABLE IF NOT EXISTS veiculo_avaliacao_itens (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    avaliacao_id INTEGER NOT NULL REFERENCES veiculo_avaliacoes(id),
    item TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'nao_verificado' CHECK (status IN ('ok', 'problema', 'nao_verificado')),
    observacao TEXT DEFAULT '',
    UNIQUE(avaliacao_id, item)
);

-- Galeria PRÓPRIA da vistoria — separada de propósito de
-- `veiculo_midias_revenda` (catálogo de vendas que a IA usa sozinha pra
-- mandar foto pro comprador): uma foto de vistoria só entra nesse catálogo
-- depois de aprovação EXPLÍCITA do vendedor (aprovado_por/aprovado_em),
-- nunca automática — evita a IA usar foto ruim/desnecessária colhida
-- durante a inspeção (ex: foto de um defeito, ângulo estranho).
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
);
CREATE INDEX IF NOT EXISTS idx_veiculo_avaliacao_fotos_avaliacao ON veiculo_avaliacao_fotos(avaliacao_id);

-- Mesma disciplina de histórico do funil de compra (regra #6) — nunca
-- UPDATE direto em vendas.etapa, sempre por mudarEtapaVenda()
-- (includes/vendas.php), que grava aqui junto.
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
CREATE INDEX IF NOT EXISTS idx_venda_historico_created ON venda_historico(created_at); -- sino (03/11/2026)

CREATE UNIQUE INDEX IF NOT EXISTS idx_vendas_documentos_token
    ON vendas(documentos_token) WHERE documentos_token IS NOT NULL;

-- Documentos que o COMPRADOR sobe sozinho no wizard público, espelhando
-- oportunidade_documentos do lado da compra (19/09/2026, "espelhar compra -
-- subir os documentos preencher tudo ter link igual de compra... analisar
-- contrato antes enviar"), mas tabela PRÓPRIA — nunca reaproveita
-- oportunidade_documentos, que é sobre o VENDEDOR original (dono anterior
-- do carro), um contato diferente do comprador da revenda. Escopo de
-- documento bem mais enxuto que o de compra: só CNH/RG + comprovante de
-- endereço (comprador de revenda não tem financiamento ativo nem CRLV pra
-- entregar — os outros 2 tipos que o wizard de compra pede não fazem
-- sentido aqui, decisão confirmada com o usuário).
CREATE TABLE IF NOT EXISTS venda_documentos (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    venda_id INTEGER NOT NULL REFERENCES vendas(id),
    tipo TEXT NOT NULL,                 -- cnh, comprovante_endereco
    arquivo_url TEXT DEFAULT '',        -- caminho relativo em storage/uploads/ — só quando NÃO subiu pro Drive (fallback)
    drive_file_id TEXT DEFAULT '',      -- preenchido quando o arquivo foi pro Google Drive
    obrigatorio INTEGER DEFAULT 1,
    enviado_pelo_cliente INTEGER DEFAULT 0, -- 1 = veio do wizard público, 0 = vendedor anexou manualmente
    dados_confirmados INTEGER DEFAULT 0,    -- mesmo mecanismo do wizard de compra: decide qual etapa mostrar
    created_at DATETIME DEFAULT (datetime('now','localtime')),
    updated_at DATETIME DEFAULT (datetime('now','localtime')),
    UNIQUE(venda_id, tipo)
);
CREATE INDEX IF NOT EXISTS idx_venda_documentos_venda ON venda_documentos(venda_id);

-- ── Módulo financeiro (17/09/2026, pedido José/Jean: "tem modulo
-- financeiro no iab boutique - precisamos copia de la para colocar aqui") —
-- portado do repo irmão JurídicoSaaS (includes/financeiro_dre.php,
-- admin/financeiro-*.php), mas adaptado: nunca copy-paste direto (modelo de
-- dado diferente demais — lá é honorário de processo jurídico, aqui é
-- compra/revenda de veículo financiado), mesmo espírito já documentado no
-- CLAUDE.md pra WhatsApp Box/etc. Diferenças da versão original:
-- (1) fin_lancamentos ganha oportunidade_id/venda_id — liga um lançamento
--     ao negócio de COMPRA ou de VENDA (revenda) que o originou, sem
--     duplicar dado nenhum dos dois módulos;
-- (2) cliente_nome_manual (TEXT livre) cobre "relacionamento de clientes
--     pode ser manual" (pedido explícito) — nem todo lançamento tem um
--     cliente_id de verdade pra linkar (ex: comprador de revenda não vira
--     linha em `clientes`, só existe em vendas.comprador_*; e cobrança
--     importada do Asaas pode não ter NENHUM match ainda) — o nome fica
--     sempre visível mesmo sem link nenhum, e o vínculo com cliente_id/
--     venda_id/oportunidade_id é sempre uma ação humana explícita (nunca a
--     IA/sistema decide/chuta o match sozinho, mesma regra #3 do projeto);
-- (3) anexo vira drive_file_id/arquivo_url (não uma URL pública do Drive
--     tornada pública com makePublic()) — mesmo padrão Drive-preferido/
--     local-fallback + servido por proxy (admin/ver_anexo_financeiro.php)
--     já usado em toda parte do Fastcar, nunca link público direto;
-- (4) parcela_numero/parcela_total + origem ('manual'/'asaas'/
--     'parcelamento_venda') — Fastcar vende veículo da frota financiado
--     (entrada + parcelas) pro comprador, o JurídicoSaaS original não tinha
--     esse conceito (lançamento de lá é sempre avulso, 1 vencimento só);
-- (5) asaas_payment_id/asaas_customer_id — pedido junto no mesmo dia
--     ("vamos integrar api do assas pra puxar tudo de lá"): cobrança já
--     em uso no Asaas pra cobrar cliente de venda parcelada, importada e
--     sincronizada (includes/asaas.php) — dedup por asaas_payment_id.
CREATE TABLE IF NOT EXISTS fin_categorias (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    nome TEXT NOT NULL,
    tipo TEXT NOT NULL DEFAULT 'despesa' CHECK (tipo IN ('receita','despesa')),
    natureza_sugerida TEXT DEFAULT '',
    icone TEXT DEFAULT '💰',
    grupo_dre TEXT DEFAULT '',
    ativo INTEGER DEFAULT 1,
    created_at DATETIME DEFAULT (datetime('now','localtime'))
);

CREATE TABLE IF NOT EXISTS fin_fornecedores (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    nome TEXT NOT NULL,
    cnpj_cpf TEXT DEFAULT '',
    contato TEXT DEFAULT '',
    observacoes TEXT DEFAULT '',
    status TEXT DEFAULT 'ativo' CHECK (status IN ('ativo','inativo')),
    created_at DATETIME DEFAULT (datetime('now','localtime')),
    updated_at DATETIME DEFAULT (datetime('now','localtime'))
);

CREATE TABLE IF NOT EXISTS fin_colaboradores (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    nome TEXT NOT NULL,
    cargo TEXT DEFAULT '',
    tipo_vinculo TEXT DEFAULT 'clt',
    salario_base REAL DEFAULT NULL,
    -- 'mensal'/'quinzenal' — 17/09/2026, "Os consultores eles ganha o fixo
    -- cada 15 dias mais comissão". Na época, comissão nunca era gerada
    -- daqui (sempre lançamento manual avulso, "comissão é lançado
    -- manual") — isso mudou em 23/09/2026 SÓ pro lado de COMPRA: ver
    -- finRegistrarComissaoCompraFechada() (includes/financeiro.php),
    -- automática por faixa de % da FIPE ao fechar uma compra, exige um
    -- colaborador ATIVO aqui vinculado ao usuário (usuario_id) pra
    -- lançar. Comissão de VENDEDOR (revenda) continua manual — usuário
    -- confirmou que ainda não tem percentual definido pra esse lado. Este
    -- campo (`periodicidade_pagamento`) é só o fixo/salário_base, nunca a
    -- comissão em si. Ainda não existe cron gerando o lançamento
    -- quinzenal do FIXO sozinho — o usuário confirmou que isso fica pra
    -- configurar depois ("pagamento vai rodar no cron cada 15 dias
    -- podemos configurar depois isso"); por enquanto é só um dado do
    -- colaborador, usado pra saber a periodicidade na hora de lançar
    -- manualmente.
    periodicidade_pagamento TEXT DEFAULT 'mensal',
    usuario_id INTEGER DEFAULT NULL REFERENCES usuarios(id),
    status TEXT DEFAULT 'ativo' CHECK (status IN ('ativo','inativo')),
    data_admissao TEXT DEFAULT NULL,
    observacoes TEXT DEFAULT '',
    created_at DATETIME DEFAULT (datetime('now','localtime')),
    updated_at DATETIME DEFAULT (datetime('now','localtime'))
);

CREATE TABLE IF NOT EXISTS fin_lancamentos (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    tipo TEXT NOT NULL DEFAULT 'despesa' CHECK (tipo IN ('receita','despesa')),
    categoria_id INTEGER DEFAULT NULL REFERENCES fin_categorias(id),
    descricao TEXT NOT NULL,
    valor REAL NOT NULL DEFAULT 0,
    natureza TEXT DEFAULT '', -- 'fixa'/'variavel', só despesa
    data_vencimento TEXT DEFAULT NULL,
    data_pagamento TEXT DEFAULT NULL,
    status TEXT NOT NULL DEFAULT 'pendente' CHECK (status IN ('pendente','pago','atrasado','cancelado')),
    -- Vínculo com cliente: sempre um dos 2, nunca obrigatório — ver nota
    -- (2) acima ("relacionamento de clientes pode ser manual").
    cliente_id INTEGER DEFAULT NULL REFERENCES clientes(id),
    cliente_nome_manual TEXT DEFAULT '',
    -- Vínculo com o negócio que originou o lançamento — nunca os dois ao
    -- mesmo tempo na prática (um lançamento é de COMPRA ou de VENDA), mas
    -- nada no schema força isso, decisão de quem lança.
    oportunidade_id INTEGER DEFAULT NULL REFERENCES oportunidades(id),
    venda_id INTEGER DEFAULT NULL REFERENCES vendas(id),
    -- Preenchidos só quando faz parte de um plano de parcelamento (entrada
    -- conta como parcela_numero=0) — ver nota (4) acima.
    parcela_numero INTEGER DEFAULT NULL,
    parcela_total INTEGER DEFAULT NULL,
    funcionario_id INTEGER DEFAULT NULL REFERENCES fin_colaboradores(id),
    fornecedor_id INTEGER DEFAULT NULL REFERENCES fin_fornecedores(id),
    forma_pagamento TEXT DEFAULT '',
    recorrente INTEGER DEFAULT 0,
    recorrencia_intervalo TEXT DEFAULT '', -- 'mensal'/'quinzenal'/'anual'
    recorrencia_origem_id INTEGER DEFAULT NULL,
    drive_file_id TEXT DEFAULT '',
    arquivo_url TEXT DEFAULT '',
    observacoes TEXT DEFAULT '',
    -- 'manual' (digitado na tela) / 'parcelamento_venda' (gerado ao fechar
    -- uma venda parcelada, sem Asaas) / 'asaas' (importado/criado via API
    -- Asaas) / 'fechamento_compra' (despesa automática ao fechar uma
    -- compra, 19/09/2026) / 'recorrencia_fixa' (despesa fixa gerada
    -- automaticamente pro mês seguinte por cron/lancamentos_fixos.php,
    -- 19/09/2026, "todas despesas fixas pode lançar todo mês automático")
    -- / 'comissao_compra' (comissão automática do consultor ao fechar uma
    -- compra, 23/09/2026, faixa por % da FIPE — ver
    -- finRegistrarComissaoCompraFechada(), includes/financeiro.php) /
    -- 'comissao_venda' (comissão automática do vendedor ao fechar uma
    -- venda, 24/09/2026, 5% fixo do valor da entrada — ver
    -- finRegistrarComissaoVendaFechada(), includes/financeiro.php) /
    -- 'trafego_pago' (despesa automática por conta de anúncio/dia,
    -- 06/10/2026, sincronizada junto do gasto do Meta Ads — ver
    -- finRegistrarDespesaTrafegoPago(), includes/financeiro.php)
    -- — ver nota (5) acima.
    origem TEXT NOT NULL DEFAULT 'manual' CHECK (origem IN ('manual','parcelamento_venda','asaas','fechamento_compra','recorrencia_fixa','comissao_compra','comissao_venda','trafego_pago')),
    asaas_payment_id TEXT DEFAULT NULL,
    asaas_customer_id TEXT DEFAULT NULL,
    -- Chave natural do UPSERT de tráfego pago — 1 lançamento por conta de
    -- anúncio por dia, nunca duplica quando cron/meta_insights.php
    -- reprocessa o mesmo dia (a Meta ajusta gasto retroativamente).
    meta_ads_conta_id TEXT DEFAULT NULL,
    meta_ads_data TEXT DEFAULT NULL,
    created_by INTEGER DEFAULT NULL REFERENCES usuarios(id),
    created_at DATETIME DEFAULT (datetime('now','localtime')),
    updated_at DATETIME DEFAULT (datetime('now','localtime'))
);
CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_venda ON fin_lancamentos(venda_id);
CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_oportunidade ON fin_lancamentos(oportunidade_id);
CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_status ON fin_lancamentos(status);
-- finRecalcularAtrasados() (includes/financeiro.php) roda em TODA carga de
-- admin/financeiro.php/financeiro-lancamentos.php/promissorias.php
-- (UPDATE ... WHERE status='pendente' AND data_vencimento < hoje) — sem
-- índice, full table scan a cada visita dessas 3 telas.
CREATE INDEX IF NOT EXISTS idx_fin_lancamentos_vencimento ON fin_lancamentos(status, data_vencimento);
CREATE UNIQUE INDEX IF NOT EXISTS idx_fin_lancamentos_asaas_payment ON fin_lancamentos(asaas_payment_id) WHERE asaas_payment_id IS NOT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS idx_fin_lancamentos_meta_ads ON fin_lancamentos(meta_ads_conta_id, meta_ads_data) WHERE meta_ads_conta_id IS NOT NULL;
-- 29/09/2026, 2ª rodada de performance ("melhore o carregamento das
-- páginas") — 2 índices de EXPRESSÃO (SQLite suporta index em expressão
-- exata desde 3.9+), confirmados via EXPLAIN QUERY PLAN virando SCAN de
-- tabela inteira em SEARCH indexado, contra um banco de teste com 3000
-- linhas simuladas: a listagem padrão de admin/financeiro-lancamentos.php
-- (sem nenhum filtro na URL, o carregamento normal da tela) filtra por
-- COALESCE(data_pagamento, data_vencimento, created_at) — sem índice
-- casando essa expressão exata, SQLite nunca aproveita nenhum dos índices
-- de coluna simples acima, sempre SCAN.
CREATE INDEX IF NOT EXISTS idx_fin_lanc_data_efetiva ON fin_lancamentos(COALESCE(data_pagamento, data_vencimento, created_at));
-- Mesma classe de SCAN, expressão de 2 argumentos (sem created_at) —
-- finSoma() do dashboard financeiro (admin/financeiro.php, chamada 4x por
-- carregamento) e includes/financeiro_extrato.php/financeiro_dre.php
-- (relatórios) usam essa variante; 1 índice só cobre os 3 arquivos porque
-- o texto da expressão bate exatamente nos 3.
CREATE INDEX IF NOT EXISTS idx_fin_lanc_data_pgto_venc ON fin_lancamentos(COALESCE(data_pagamento, data_vencimento));

-- Cache/mapeamento dos clientes já cadastrados no Asaas (17/09/2026,
-- "puxar tudo de lá") — existe independente de fin_lancamentos porque um
-- cliente pode estar cadastrado no Asaas sem nenhuma cobrança ainda (ou já
-- ter sido importado, mas a cobrança em si falhar de importar). cliente_id/
-- venda_id ficam NULL até alguém da equipe linkar manualmente (nunca
-- automático — nome/CPF batendo por acaso não é garantia suficiente).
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
);

-- Consulta veicular via ZapCar (api.zapcarconsulta.com.br) — 22/09/2026,
-- "vamos integrar essa api no sistema em oportunidade compras", 1ª versão
-- só com a "Consulta Simples" (ver includes/zapcar.php). Cada linha é 1
-- chamada paga (ou tentativa) — histórico de verdade, nunca sobrescrito;
-- tentativa fica sempre 1 nesta versão (retry manual = novo clique = nova
-- linha = nova Idempotency-Key, nunca reaproveita id local antigo).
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
);
CREATE INDEX IF NOT EXISTS idx_zapcar_consultas_oportunidade ON zapcar_consultas(oportunidade_id);
CREATE UNIQUE INDEX IF NOT EXISTS idx_zapcar_consultas_zapcar_id ON zapcar_consultas(zapcar_id) WHERE zapcar_id IS NOT NULL;

-- Patrimônio da empresa (24/09/2026, "Coloção empresa para cadastrar
-- patrimônio da empresa imobiliária informática e outros") — bens fixos
-- (imóvel, informática, mobiliário, outros), NUNCA confundir com a Frota
-- (`oportunidades`, veículo pra revenda) nem com `fin_lancamentos`
-- (fluxo de caixa do período) — ver includes/patrimonio.php. Cadastrar um
-- item nunca gera lançamento financeiro sozinho (decisão confirmada com o
-- usuário, 1ª versão). valor_aquisicao/data_aquisicao nullable de
-- propósito (regra #3, nunca chuta valor de item sem nota/valor conhecido).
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
);
CREATE INDEX IF NOT EXISTS idx_patrimonio_categoria ON patrimonio_itens(categoria);
CREATE INDEX IF NOT EXISTS idx_patrimonio_status ON patrimonio_itens(status);

-- ── Custo por Lead (CPL) das campanhas Meta (29/09/2026) ──────────────
-- Registra de qual anúncio veio CADA mensagem com clique de anúncio por
-- trás (histórico completo, não só first/last-touch resumido em
-- clientes/vendas) e quanto cada anúncio gastou por dia, pra calcular
-- CPL = gasto / leads e custo por venda = gasto / leads que fecharam.
--
-- Idempotência: wamid é o messageId da própria mensagem que carregava o
-- referral — a Meta reenvia webhook, então UNIQUE aqui evita registrar o
-- mesmo clique 2x (defesa em profundidade além do dedup de
-- whatsapp_mensagens.zapi_message_id, que já impede reprocessar a
-- mensagem inteira — esta tabela tem a própria garantia, independente).
--
-- cliente_id/venda_id nullable e mutuamente exclusivos na prática — um
-- clique do lado de COMPRA vira cliente_id, um do lado de VENDA
-- (comprador de revenda) vira venda_id; nunca os dois juntos.
CREATE TABLE IF NOT EXISTS lead_origem_anuncio (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    cliente_id INTEGER REFERENCES clientes(id),
    venda_id INTEGER REFERENCES vendas(id),
    telefone TEXT NOT NULL,
    wamid TEXT NOT NULL,
    source_type TEXT DEFAULT '',   -- 'ad' ou 'post'
    ad_id TEXT DEFAULT '',         -- source_id/sourceId — chave pra cruzar com anuncio_gasto_diario.ad_id
    ctwa_clid TEXT DEFAULT '',     -- id de clique, não usável pra cruzar com o gasto (só ad_id é)
    headline TEXT DEFAULT '',
    corpo TEXT DEFAULT '',
    source_url TEXT DEFAULT '',
    media_type TEXT DEFAULT '',
    recebido_em DATETIME NOT NULL,
    created_at DATETIME DEFAULT (datetime('now','localtime'))
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_lead_origem_anuncio_wamid ON lead_origem_anuncio(wamid);
CREATE INDEX IF NOT EXISTS idx_lead_origem_anuncio_ad ON lead_origem_anuncio(ad_id);
CREATE INDEX IF NOT EXISTS idx_lead_origem_anuncio_cliente ON lead_origem_anuncio(cliente_id);
CREATE INDEX IF NOT EXISTS idx_lead_origem_anuncio_venda ON lead_origem_anuncio(venda_id);
CREATE INDEX IF NOT EXISTS idx_lead_origem_anuncio_recebido ON lead_origem_anuncio(recebido_em);

-- Gasto diário por anúncio, puxado da Marketing API (cron/meta_insights.php,
-- level=ad, UPSERT por (data, ad_id) — a Meta ajusta o número dela
-- retroativamente, por isso o cron reprocessa hoje + últimos 3 dias
-- sempre, nunca só o dia corrente). spend em REAL (BRL) — mesma unidade
-- que a API já devolve, sem conversão de centavos (diferente de outras
-- integrações do projeto que usam centavos, aqui segue o formato nativo
-- da API pra nunca arredondar 2x).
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
);
CREATE INDEX IF NOT EXISTS idx_anuncio_gasto_campanha ON anuncio_gasto_diario(campaign_id);
CREATE INDEX IF NOT EXISTS idx_anuncio_gasto_conta ON anuncio_gasto_diario(ad_account_id);

-- 30/09/2026, "como sabemos cliente preencheu... temos ter notificação
-- clicável... rola pra cima pra ver status das ações" — o sino original
-- (admin/_notify.php) só detecta "lead novo" computando created_at/
-- updated_at ao vivo, sem guardar nada — nunca dava pra saber quando um
-- cliente TERMINOU de preencher o wizard de documentos (compra ou venda),
-- nem tinha histórico pra rolar/revisar depois que o toast sumia (7s).
-- Tabela nova, persistente, só pra esse tipo de evento — nunca substitui
-- a detecção de lead novo já validada em produção, os dois convivem e são
-- mesclados na resposta de admin/notificacoes.php.
CREATE TABLE IF NOT EXISTS notificacoes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    usuario_id INTEGER NOT NULL REFERENCES usuarios(id),
    tipo TEXT NOT NULL,
    titulo TEXT NOT NULL,
    mensagem TEXT NOT NULL DEFAULT '',
    url TEXT NOT NULL DEFAULT '',
    lida INTEGER NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
);
CREATE INDEX IF NOT EXISTS idx_notificacoes_usuario ON notificacoes(usuario_id, lida, id);

-- 27/10/2026 — histórico do valor FIPE escolhido (PlacaFIPE) por veículo;
-- o mais recente é citado no Quadro-Resumo do contrato de compra.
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

-- 10/11/2026 — "tela que saiba que notificações de lead quente foi entregue":
-- 1 linha por aviso de lead quente mandado pelo WhatsApp, por destinatário
-- (consultor/vendedor + números de notificação, ex.: Jean). wa_message_id
-- liga com o status do WhatsApp (MESSAGES_UPDATE) → entregue_em / lido_em.
CREATE TABLE IF NOT EXISTS aviso_lead_quente_envios (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ref_tipo TEXT NOT NULL,              -- 'compra' (oportunidades) | 'venda' (vendas)
    ref_id INTEGER NOT NULL,
    motivo TEXT NOT NULL DEFAULT 'quente', -- 'quente' | 'lembrete'
    destinatario TEXT NOT NULL DEFAULT '',
    telefone TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'enviado', -- 'enviado' | 'falhou' | 'sem_whatsapp'
    erro TEXT NOT NULL DEFAULT '',
    wa_message_id TEXT NOT NULL DEFAULT '',
    enviado_em DATETIME DEFAULT (datetime('now','localtime')),
    entregue_em DATETIME,
    lido_em DATETIME
);
CREATE INDEX IF NOT EXISTS idx_aviso_quente_ref ON aviso_lead_quente_envios(ref_tipo, ref_id);
CREATE INDEX IF NOT EXISTS idx_aviso_quente_enviado ON aviso_lead_quente_envios(enviado_em);
CREATE INDEX IF NOT EXISTS idx_aviso_quente_wa ON aviso_lead_quente_envios(wa_message_id);

-- 19/11/2026 — canal da Ouvidoria (só super admin): assunto que a IA identificou por conversa.
CREATE TABLE IF NOT EXISTS ouvidoria_conversas (
    telefone TEXT PRIMARY KEY,
    nome TEXT NOT NULL DEFAULT '',
    assunto TEXT NOT NULL DEFAULT '',
    ia_pausada INTEGER NOT NULL DEFAULT 0,
    ultima_auto_assunto TEXT NOT NULL DEFAULT '',
    ultima_auto_em DATETIME,
    oportunidade_id INTEGER,
    venda_id INTEGER,
    updated_at DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
);

-- 20/11/2026 — tickets da Ouvidoria (1 por assunto, protocolo OUV-AAAA-NNNNN).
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
    urgente INTEGER NOT NULL DEFAULT 0, -- veículo apreendido / quitação com prazo vencido
    placa TEXT NOT NULL DEFAULT '',     -- lida da mensagem/foto ou digitada (pra achar com quem está o carro)
    data_ref DATE,                      -- data da infração (multa) — quem tinha a posse nesse dia
    veiculo_oportunidade_id INTEGER,    -- placa ligada à mão a um veículo do sistema (placa não bate com cadastro)
    saudacao_enviada_em DATETIME,       -- protocolo já mandado pro cliente (1x por ticket)
    notificado_em DATETIME,
    notificado_por INTEGER REFERENCES usuarios(id),
    updated_at DATETIME NOT NULL DEFAULT (datetime('now','localtime'))
);
CREATE INDEX IF NOT EXISTS idx_ouv_tickets_tel ON ouvidoria_tickets(telefone, status);
CREATE INDEX IF NOT EXISTS idx_ouv_tickets_status ON ouvidoria_tickets(status, aberto_em);

-- 20/11/2026 — cartão de ponto (includes/ponto.php): 1 linha por pessoa/dia.
CREATE TABLE IF NOT EXISTS ponto_registros (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    usuario_id INTEGER NOT NULL,
    data DATE NOT NULL,
    entrada DATETIME,
    ultima_atividade DATETIME,
    saida DATETIME,
    ip_entrada TEXT DEFAULT '',
    falta INTEGER DEFAULT 0,
    falta_motivo TEXT DEFAULT '',
    falta_por INTEGER,
    falta_em DATETIME,
    created_at DATETIME DEFAULT (datetime('now','localtime')),
    updated_at DATETIME DEFAULT (datetime('now','localtime')),
    UNIQUE (usuario_id, data)
);
CREATE INDEX IF NOT EXISTS idx_ponto_data ON ponto_registros(data);

-- Carro reserva (19/11/2026): o banco tomou o carro do cliente (busca e
-- apreensão) e a Fastcar libera outro da frota — temporário ou troca
-- definitiva; termo assinado na tela. Ver includes/carro_reserva.php.
CREATE TABLE IF NOT EXISTS veiculo_reservas (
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
);
CREATE INDEX IF NOT EXISTS idx_veiculo_reservas_venda ON veiculo_reservas(venda_id);
CREATE INDEX IF NOT EXISTS idx_veiculo_reservas_reserva ON veiculo_reservas(oportunidade_reserva_id, status);

-- 21/11/2026 — tela de Cobranças: cada cobrança enviada (manual/automática) e cada comprovante recebido na ouvidoria.
CREATE TABLE IF NOT EXISTS cobranca_eventos (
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
);
CREATE INDEX IF NOT EXISTS idx_cobranca_eventos_tel ON cobranca_eventos(telefone, created_at);
CREATE INDEX IF NOT EXISTS idx_cobranca_eventos_data ON cobranca_eventos(created_at);

-- 18/12/2026 — Departamento de multas (admin/multas.php, includes/multas.php).
-- Cada notificação de multa de trânsito que chega: placa + data da infração,
-- com quem estava o carro naquele dia (calculado na hora do registro por
-- ouvidoriaComQuemEstaCarro() e guardado aqui como foto do momento) e o
-- andamento (aberta → condutor indicado / paga / Fastcar paga / recurso).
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
    condutor_tipo TEXT DEFAULT '',   -- comprador / fastcar / vendedor_original / antes_cadastro / '' (não achou)
    condutor_nome TEXT DEFAULT '',
    status TEXT NOT NULL DEFAULT 'aberta' CHECK (status IN ('aberta','indicada','paga','fastcar_paga','recurso','cancelada')),
    observacao TEXT DEFAULT '',
    criado_por INTEGER REFERENCES usuarios(id),
    resolvida_em DATETIME,
    notificacao_arquivo TEXT DEFAULT '',  -- foto/PDF da notificação, relativo a UPLOADS_DIR (multas/...)
    created_at DATETIME DEFAULT (datetime('now','localtime')),
    updated_at DATETIME DEFAULT (datetime('now','localtime'))
);
CREATE INDEX IF NOT EXISTS idx_multas_status ON multas(status, prazo_indicacao);
CREATE INDEX IF NOT EXISTS idx_multas_placa ON multas(placa);
