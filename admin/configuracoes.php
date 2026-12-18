<?php
/**
 * Configurações de API — restrito ao super_admin (Jean). Guarda as
 * credenciais em `config` (chave/valor), mesmo lugar que
 * includes/whatsapp_config.php já lê (zapi_instance_id, zapi_token,
 * zapi_client_token) — pendência #2 do CLAUDE.md.
 */

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../includes/marca.php';
require_once __DIR__ . '/../includes/vendas_formulario.php';
require_once __DIR__ . '/../includes/vendas_followup.php';
require_once __DIR__ . '/../includes/lembrete_visitas.php';
requireSuperAdmin();
// 20/11/2026 — tela pode ficar restrita a alguns super admins (card "🔒 Quem acessa").
if (!podeAcessarConfiguracoes()) {
    http_response_code(403);
    exit('Acesso restrito — Configurações liberada só para alguns super admins.');
}

$campos = [
    'zapi_instance_id'  => 'ID da instância Z-API',
    'zapi_token'        => 'Token da instância Z-API',
    'zapi_client_token' => 'Client-Token (segurança da conta Z-API)',
];

// Instância DEDICADA de vendas (17/09/2026, pedido José/Jean: "vamos
// adcionar instancia só para vendas") — número/webhook PRÓPRIO, separado da
// instância principal acima (sempre a de compra). Convivem lado a lado.
$camposZapiVendas = [
    'zapi_instancia_vendas_id'           => 'ID da instância Z-API (vendas)',
    'zapi_instancia_vendas_token'        => 'Token da instância Z-API (vendas)',
    'zapi_instancia_vendas_client_token' => 'Client-Token (vendas)',
];

// Instância DEDICADA do financeiro (18/09/2026, pedido José/Jean: "vamos
// fazer gestão desses clientes que não paga fazer cobrança pelo sistema
// vai ser instancias só do finceir outro numero") — número/webhook
// PRÓPRIO, separado das instâncias de compra/vendas acima. Convivem lado
// a lado, mesmo padrão.
$camposZapiFinanceiro = [
    'zapi_instancia_financeiro_id'           => 'ID da instância Z-API (financeiro)',
    'zapi_instancia_financeiro_token'        => 'Token da instância Z-API (financeiro)',
    'zapi_instancia_financeiro_client_token' => 'Client-Token (financeiro)',
];

// 30/09/2026 — conformidade WhatsApp, instância DEDICADA só pra envio
// ativo automático (recuperação de leads, reengajamento) — nunca a
// principal (ad-facing, onde chega lead de anúncio pago). Ver
// includes/whatsapp_conformidade.php::credenciaisNotificacaoOptin().
$camposZapiNotificacaoOptin = [
    'zapi_notificacao_optin_instance_id'  => 'ID da instância Z-API (notificação/opt-in)',
    'zapi_notificacao_optin_token'        => 'Token da instância Z-API (notificação/opt-in)',
    'zapi_notificacao_optin_client_token' => 'Client-Token (notificação/opt-in)',
];

// WhatsApp Cloud API (Meta oficial) — 25/09/2026, "os dois vamos usar api
// oficial" (principal E fallback — instância que existiu de 20/09 a
// 28/09/2026, removida por decisão direta, "vamos remover fallback", ver
// includes/whatsapp_config.php::zapiEnviarTexto() — banidos de novo).
// Fase 1: só canal
// PRINCIPAL, ver includes/whatsapp_oficial.php. Nunca troca sozinho — só
// quando `whatsapp_provider_principal` for explicitamente setado pra
// 'oficial' abaixo (testado e confirmado primeiro).
$camposWhatsappOficial = [
    'whatsapp_oficial_phone_number_id' => 'Phone Number ID',
    'whatsapp_oficial_access_token'    => 'Token de acesso (temporário ou permanente)',
    'whatsapp_oficial_verify_token'    => 'Verify Token (você inventa, cola igual no painel da Meta)',
];

// Evolution API (self-hosted) — 09/10/2026, "vamos implementa evolution
// desativa met zpi [por enquanto]": depois de 4 números seguidos banidos
// na mesma conta Z-API (um deles sem nenhuma automação rodando), decisão
// de trocar o canal PRINCIPAL pra uma instância Evolution API self-hosted
// (VPS própria, nunca compartilhada com infraestrutura de terceiro — ver
// includes/whatsapp_evolution.php pro contexto completo). Z-API/Meta
// oficial nunca removidas, só deixam de ser o canal ATIVO "por enquanto".
$camposEvolution = [
    'evolution_base_url'     => 'URL base da instância (ex: https://vpsbr-XXXXX.vpshostgator.com.br:8080)',
    'evolution_instance_name' => 'Nome da instância',
    'evolution_api_key'      => 'API Key (da instância, ou a global)',
];

// Instâncias Evolution DEDICADAS de vendas/financeiro — 12/10/2026,
// "adcona evlotion instancias adccionas vendas e financeiro". Mesmo
// servidor self-hosted da principal (URL base compartilhada, lida de
// evolution_base_url acima — é a mesma VPS, só com outro número pareado
// nela), nome de instância + API key PRÓPRIOS, mesmo padrão das
// instâncias Z-API dedicadas de vendas/financeiro já existentes.
$camposEvolutionVendas = [
    'evolution_vendas_instance_name' => 'Nome da instância (vendas)',
    'evolution_vendas_api_key'       => 'API Key (vendas — da instância, ou a global)',
];
$camposEvolutionFinanceiro = [
    'evolution_financeiro_instance_name' => 'Nome da instância (financeiro)',
    'evolution_financeiro_api_key'       => 'API Key (financeiro — da instância, ou a global)',
];
$camposEvolutionOuvidoria = [
    'evolution_ouvidoria_instance_name' => 'Nome da instância (ouvidoria)',
    'evolution_ouvidoria_api_key'       => 'API Key (ouvidoria — da instância, ou a global)',
    'ouvidoria_numero_publico'          => 'Número da ouvidoria pra informar (ex: (11) 9 1234-5678) — vai na resposta de quitação, pro cliente passar ao banco',
    'ouvidoria_comprovante_whatsapp'    => 'Avisar comprovante recebido nestes WhatsApp (separados por vírgula; vazio = números de notificação de leads)',
];

// 30/09/2026, "zpi vendas zpi financeiro não faz mais sentido" → "meta só
// permite mais um numero no aplicativo aprovado" → confirmado: só VENDAS
// ganha o número Meta oficial extra (financeiro fica de fora, não existe
// 3º número). Compartilha o MESMO webhook/Verify Token do principal acima
// — Meta não separa isso por número, só o phone_number_id no payload
// diferencia (ver includes/whatsapp_oficial.php::oficialIdentificarCanal()).
$camposWhatsappOficialVendas = [
    'whatsapp_oficial_vendas_phone_number_id' => 'Phone Number ID (vendas)',
    'whatsapp_oficial_vendas_access_token'    => 'Token de acesso (vendas — pode ser o mesmo token acima, se o mesmo Usuário do Sistema tiver acesso aos 2 números)',
];

// Meta Marketing API — Custo por Lead (CPL) das campanhas (29/09/2026,
// spec trazida pelo usuário: "registrar de qual anúncio veio cada lead e
// quanto cada campanha/anúncio gastou"). Token precisa do escopo
// `ads_read` além dos escopos do WhatsApp Cloud API — campo PRÓPRIO,
// nunca reaproveita whatsapp_oficial_access_token automaticamente (pode
// ser colado o mesmo valor se o token gerado já tiver os 2 escopos
// juntos, decisão de quem configura, não travada aqui). Contas separadas
// por vírgula (act_XXXXXXXXXX) — a mesma sintaxe simples já usada em
// notificacao_leads_whatsapp/meta_ad_accounts.
$camposMetaAds = [
    'meta_ads_token' => 'Token com permissão ads_read (Usuário do Sistema, portfólio Fastcar Solutions)',
];

$camposIA = [
    'gemini_api_key' => 'Chave da API Gemini (principal)',
    'openai_api_key' => 'Chave da API OpenAI (fallback — só usada se o Gemini falhar)',
];

$camposZapsign = [
    'zapsign_api_token' => 'Token da API ZapSign',
];

$camposFipe = [
    'placafipe_token' => 'Token da API PlacaFIPE (api.placafipe.com.br)',
];

// Consulta veicular ZapCar (22/09/2026, "vamos integrar essa api no
// sistema em oportunidade compras") — proprietário, restrições, gravame,
// leilão e débitos pela placa (ver includes/zapcar.php). Tipo de consulta
// é configurável (mesmo dia, "da para deixar uma chave escolher tipo de
// consulta api mais em configurações") — select abaixo populado ao vivo
// pelo catálogo (GET /v1/servicos), salvo em config.zapcar_servico_slug.
$camposZapcar = [
    'zapcar_api_key' => 'Chave da API ZapCar (Authorization: Bearer — zc_live_... produção, zc_test_... teste)',
];
$zapcarCatalogo = zapcarConfigured() ? zapcarServicos() : null;
$zapcarListaServicos = is_array($zapcarCatalogo) ? ($zapcarCatalogo['servicos'] ?? $zapcarCatalogo) : [];
if (!is_array($zapcarListaServicos)) {
    $zapcarListaServicos = [];
}

// Asaas (17/09/2026, pedido José/Jean: "vamos integrar api do assas pra
// puxar tudo de lá") — cobrança de cliente de venda parcelada (entrada +
// parcelas), já em uso de verdade lá; importa/sincroniza pro financeiro do
// Fastcar. asaas_ambiente decide sandbox x produção (includes/asaas.php::asaasBaseUrl()).
$camposAsaas = [
    'asaas_api_key'       => 'API Key do Asaas (Configurações → Integrações no painel Asaas)',
    'asaas_webhook_token' => 'Token do webhook (opcional — mesmo valor cadastrado no painel Asaas em Configurações → Webhooks, se você optar por autenticar)',
];

// 18/09/2026, "isso que puxamos do assas são receitas de parcela dos
// veiculos temos organizar" — categoria padrão aplicada automaticamente a
// toda cobrança NOVA importada do Asaas (fill-if-empty, nunca sobrescreve
// categoria já escolhida à mão — ver includes/asaas.php::asaasImportarCobrancas()).
$categoriasReceitaAsaas = getDB()->query(
    "SELECT id, nome, icone FROM fin_categorias WHERE tipo='receita' AND ativo=1 ORDER BY nome"
)->fetchAll(PDO::FETCH_ASSOC);

$camposEmail = [
    'email_from'      => 'E-mail remetente — precisa ser uma caixa real do Google Workspace (ex: contato@fastcar.solutions)',
    'email_from_nome' => 'Nome do remetente (ex: Fastcar)',
];

// Representante da FASTCAR que assina o contrato por ela — 02/10/2026,
// "na assinatura da fastcar... isso fica fixo". Antes disso NENHUM
// contrato (compra ou venda) tinha a própria FASTCAR como signatário real
// — só "FASTCAR SOLUTIONS / CNPJ" impresso em branco no PDF, enquanto só a
// contraparte (vendedor/comprador) de fato assinava via ZapSign. Precisa
// de nome + telefone ou e-mail pra virar signatário de verdade
// (signatariosExtrasContrato()); sem isso configurado, o contrato segue
// gerando normal, só sem a FASTCAR assinando eletronicamente (nunca
// bloqueia). CPF novo no mesmo dia — nunca mandado pra ZapSign (o nome do
// signatário lá é sempre "FASTCAR SOLUTIONS LTDA", a razão social), só
// impresso no PDF como "Representante Legal: {nome} — CPF: {cpf}".
//
// As 2 testemunhas (testemunha1_nome/cpf/telefone/email,
// testemunha2_nome/cpf/telefone/email) saíram de uso a partir do mesmo
// dia — viraram dinâmicas (testemunha 1 = responsável da negociação,
// testemunha 2 = escolhida por negociação em admin/oportunidade.php/
// venda.php, CPF vindo do perfil de cada usuário) — ver
// includes/contratos.php::signatariosExtrasContrato(). As chaves antigas
// ficam órfãs em `config`, mesma disciplina de sempre pra config sem
// ganho real em limpar.
$camposFastcarSignatario = [
    'fastcar_signatario_nome'     => 'Nome completo (quem assina pela FASTCAR)',
    'fastcar_signatario_cpf'      => 'CPF (não sai mais impresso no contrato)',
    'fastcar_signatario_telefone' => 'Telefone/WhatsApp',
    'fastcar_signatario_email'    => 'E-mail (opcional, além do telefone)',
];

$erro = '';
$sucesso = '';
$previaDesfazer = null;
$testeResultado = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRF($_POST['csrf_token'] ?? '')) {
        $erro = 'Sessão expirada, recarregue a página e tente de novo.';
    } else {
        $acao = (string)($_POST['acao'] ?? '');

        if ($acao === 'salvar_acesso_configuracoes') {
            $antes = configuracoesAcessoIds();
            $novos = salvarConfiguracoesAcessoIds((array)($_POST['acesso_ids'] ?? []), (int)$_SESSION['admin_id']);
            if ($novos !== $antes) {
                $nomes = [];
                foreach (listarUsuarios() as $u) if (in_array((int)$u['id'], $novos, true)) $nomes[] = $u['nome'];
                auditoriaRegistrar('configuracoes_acesso_alterado', (int)$_SESSION['admin_id'], (string)($_SESSION['admin_nome'] ?? ''),
                    '', null, $novos ? 'Liberados: ' . implode(', ', $nomes) . '.' : 'Todos os super admins liberados.');
            }
            $sucesso = $novos ? 'Acesso à tela salvo — só os marcados entram.' : 'Acesso à tela salvo — todos os super admins entram.';
        } elseif ($acao === 'salvar') {
            foreach (array_keys($campos) as $chave) {
                // Credencial opaca — só trim, sem clean()/strip_tags que
                // poderia mexer em caractere especial do token.
                setConfig($chave, trim((string)($_POST[$chave] ?? '')));
            }
            $sucesso = 'Configurações salvas.';
        } elseif ($acao === 'salvar_zapi_vendas') {
            foreach (array_keys($camposZapiVendas) as $chave) {
                setConfig($chave, trim((string)($_POST[$chave] ?? '')));
            }
            $sucesso = 'Configurações da instância de vendas salvas.';
        } elseif ($acao === 'testar_zapi_vendas') {
            $telefoneTeste = (string)($_POST['telefone_teste_vendas'] ?? '');
            if (!$telefoneTeste) {
                $erro = 'Informe um telefone pra receber a mensagem de teste.';
            } else {
                // 29/09/2026 — chama direto o envio bruto Z-API (nunca
                // zapiEnviarTexto(), que desde este dia cai pro Meta
                // sozinho se a instância dedicada falhar/não estiver
                // configurada): este botão testa ESSA instância
                // especificamente, um fallback escondendo o problema
                // faria o teste "passar" mesmo com a instância quebrada.
                [$instV, $tokV, $ctokV] = zapiCredenciaisVendas();
                if (!$instV || !$tokV) {
                    $erro = 'Instância de vendas ainda não configurada — salve as credenciais antes de testar.';
                } else {
                    $telNorm = normalizarTelefone($telefoneTeste);
                    $ok = strlen($telNorm) >= 12 && _zapiEnviarTextoBruto($telNorm, '✅ Teste de conexão Z-API (vendas) — Fastcar CRM.', $instV, $tokV, $ctokV);
                    if ($ok) {
                        $sucesso = 'Mensagem de teste (vendas) enviada com sucesso.';
                    } else {
                        $erro = 'Falha ao enviar — confira as credenciais da instância de vendas e se ela está conectada.';
                    }
                }
            }
        } elseif ($acao === 'salvar_zapi_financeiro') {
            foreach (array_keys($camposZapiFinanceiro) as $chave) {
                setConfig($chave, trim((string)($_POST[$chave] ?? '')));
            }
            $sucesso = 'Configurações da instância do financeiro salvas.';
        } elseif ($acao === 'testar_zapi_financeiro') {
            $telefoneTeste = (string)($_POST['telefone_teste_financeiro'] ?? '');
            if (!$telefoneTeste) {
                $erro = 'Informe um telefone pra receber a mensagem de teste.';
            } else {
                // Mesmo motivo do teste de vendas acima — nunca passar
                // pelo fallback Meta, senão o teste "passa" mesmo com a
                // instância do financeiro quebrada.
                [$instF, $tokF, $ctokF] = zapiCredenciaisFinanceiro();
                if (!$instF || !$tokF) {
                    $erro = 'Instância do financeiro ainda não configurada — salve as credenciais antes de testar.';
                } else {
                    $telNorm = normalizarTelefone($telefoneTeste);
                    $ok = strlen($telNorm) >= 12 && _zapiEnviarTextoBruto($telNorm, '✅ Teste de conexão Z-API (financeiro) — Fastcar CRM.', $instF, $tokF, $ctokF);
                    if ($ok) {
                        $sucesso = 'Mensagem de teste (financeiro) enviada com sucesso.';
                    } else {
                        $erro = 'Falha ao enviar — confira as credenciais da instância do financeiro e se ela está conectada.';
                    }
                }
            }
        } elseif ($acao === 'salvar_zapi_notificacao_optin') {
            foreach (array_keys($camposZapiNotificacaoOptin) as $chave) {
                setConfig($chave, trim((string)($_POST[$chave] ?? '')));
            }
            $sucesso = 'Configurações da instância de notificação/opt-in salvas.';
        } elseif ($acao === 'testar_zapi_notificacao_optin') {
            $telefoneTeste = (string)($_POST['telefone_teste_notificacao_optin'] ?? '');
            if (!$telefoneTeste) {
                $erro = 'Informe um telefone pra receber a mensagem de teste.';
            } else {
                [$instN, $tokN, $ctokN] = credenciaisNotificacaoOptin();
                if (!$instN || !$tokN) {
                    $erro = 'Instância de notificação/opt-in ainda não configurada — salve as credenciais antes de testar.';
                } else {
                    $telNorm = normalizarTelefone($telefoneTeste);
                    $ok = strlen($telNorm) >= 12 && _zapiEnviarTextoBruto($telNorm, '✅ Teste de conexão Z-API (notificação/opt-in) — Fastcar CRM.', $instN, $tokN, $ctokN);
                    if ($ok) {
                        $sucesso = 'Mensagem de teste (notificação/opt-in) enviada com sucesso.';
                    } else {
                        $erro = 'Falha ao enviar — confira as credenciais da instância de notificação/opt-in e se ela está conectada.';
                    }
                }
            }
        } elseif ($acao === 'salvar_conformidade_whatsapp') {
            setConfig('whatsapp_envio_ativo', isset($_POST['whatsapp_envio_ativo']) ? '1' : '0');
            $limite = (int)($_POST['whatsapp_limite_diario'] ?? 50);
            setConfig('whatsapp_limite_diario', $limite > 0 ? (string)$limite : '50');
            $sucesso = 'Configurações de conformidade WhatsApp salvas.';
        } elseif ($acao === 'salvar_whatsapp_oficial') {
            foreach (array_keys($camposWhatsappOficial) as $chave) {
                setConfig($chave, trim((string)($_POST[$chave] ?? '')));
            }
            $sucesso = 'Configurações da API oficial (Meta) salvas.';
        } elseif ($acao === 'testar_whatsapp_oficial') {
            try {
                $confirmado = oficialTestarConexao();
                $sucesso = "Meta respondeu: {$confirmado} — conexão funcionando.";
            } catch (Throwable $e) {
                $erro = 'Falha ao testar: ' . $e->getMessage();
            }
        } elseif ($acao === 'salvar_provider_principal') {
            $provider = (string)($_POST['whatsapp_provider_principal'] ?? 'zapi');
            setConfig('whatsapp_provider_principal', in_array($provider, ['zapi', 'oficial', 'evolution'], true) ? $provider : 'zapi');
            $providerSalvo = getConfig('whatsapp_provider_principal');
            $sucesso = 'Canal principal agora usa: ' . ($providerSalvo === 'oficial' ? 'API oficial (Meta)' : ($providerSalvo === 'evolution' ? 'Evolution API (self-hosted)' : 'Z-API'));
        } elseif ($acao === 'salvar_evolution') {
            foreach (array_keys($camposEvolution) as $chave) {
                setConfig($chave, trim((string)($_POST[$chave] ?? '')));
            }
            setConfig('evolution_ignorar_ssl', isset($_POST['evolution_ignorar_ssl']) ? '1' : '0');
            $sucesso = 'Configurações da Evolution API salvas.';
        } elseif ($acao === 'testar_evolution') {
            try {
                $confirmado = evolutionTestarConexao();
                $sucesso = "Evolution respondeu: {$confirmado} — conexão funcionando.";
            } catch (Throwable $e) {
                $erro = 'Falha ao testar: ' . $e->getMessage();
            }
        } elseif ($acao === 'listar_instancias_evolution') {
            try {
                $instancias = evolutionListarInstancias();
                $sucesso = 'Resposta de /instance/fetchInstances: ' .
                    substr(json_encode($instancias, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), 0, 1800);
            } catch (Throwable $e) {
                $erro = 'Falha ao listar instâncias: ' . $e->getMessage();
            }
        } elseif ($acao === 'simular_followup_vendas') {
            // 28/10/2026 — follow-up dos leads de vendas sem resposta, sem SSH.
            $simulacaoFollowup = vendasFollowupMontarFila();
            $sucesso = count($simulacaoFollowup['fila']) . ' contato(s) receberiam o link do formulário — confira a lista no card "📣 Follow-up".';
        } elseif ($acao === 'iniciar_followup_vendas') {
            setConfig('vendas_followup_ativo', '1');
            setConfig('vendas_followup_falhas_seguidas', '0');
            $sucesso = 'Follow-up iniciado — 1 mensagem a cada ~5 min, seg–sáb das 10h às 18h, até ' . VENDAS_FU_MAX_DIA . ' por dia.';
        } elseif ($acao === 'enviar_agora_followup_vendas') {
            // Sem depender do crontab (SSH bloqueado): roda 1 rodada na hora.
            $rFu = vendasFollowupRodada();
            if ($rFu['status'] === 'enviado') $sucesso = 'Mensagem enviada pra ' . $rFu['telefone'] . '.';
            else $erro = 'Nada enviado: ' . $rFu['log'];
        } elseif ($acao === 'pausar_followup_vendas') {
            setConfig('vendas_followup_ativo', '0');
            $sucesso = 'Follow-up pausado.';
        } elseif ($acao === 'salvar_formulario_vendas') {
            // 26/10/2026 — formulário de entrada do lead de vendas (quero-carro.php, raiz do site público).
            $numF = normalizarTelefone(trim((string)($_POST['vendas_whatsapp_numero'] ?? '')));
            setConfig('vendas_whatsapp_numero', $numF ?: '');
            setConfig('meta_pixel_id', preg_replace('/\D/', '', (string)($_POST['meta_pixel_id'] ?? '')));
            setConfig('vendas_formulario_obrigatorio', ($_POST['vendas_formulario_obrigatorio'] ?? '') === '1' ? '1' : '0');
            $sucesso = 'Formulário de vendas salvo.';
        } elseif ($acao === 'salvar_evolution_vendas') {
            foreach (array_keys($camposEvolutionVendas) as $chave) {
                setConfig($chave, trim((string)($_POST[$chave] ?? '')));
            }
            $sucesso = 'Configurações da Evolution API (vendas) salvas.';
        } elseif ($acao === 'testar_evolution_vendas') {
            try {
                $confirmado = evolutionTestarConexao(evolutionCredenciaisVendas());
                $sucesso = "Evolution respondeu (vendas): {$confirmado} — conexão funcionando.";
            } catch (Throwable $e) {
                $erro = 'Falha ao testar: ' . $e->getMessage();
            }
        } elseif ($acao === 'salvar_evolution_financeiro') {
            foreach (array_keys($camposEvolutionFinanceiro) as $chave) {
                setConfig($chave, trim((string)($_POST[$chave] ?? '')));
            }
            $sucesso = 'Configurações da Evolution API (financeiro) salvas.';
        } elseif ($acao === 'testar_evolution_financeiro') {
            try {
                $confirmado = evolutionTestarConexao(evolutionCredenciaisFinanceiro());
                $sucesso = "Evolution respondeu (financeiro): {$confirmado} — conexão funcionando.";
            } catch (Throwable $e) {
                $erro = 'Falha ao testar: ' . $e->getMessage();
            }
        } elseif ($acao === 'salvar_evolution_ouvidoria') {
            foreach (array_keys($camposEvolutionOuvidoria) as $chave) {
                setConfig($chave, trim((string)($_POST[$chave] ?? '')));
            }
            $sucesso = 'Configurações da Evolution API (ouvidoria) salvas.';
        } elseif ($acao === 'testar_evolution_ouvidoria') {
            try {
                $confirmado = evolutionTestarConexao(evolutionCredenciaisOuvidoria());
                $sucesso = "Evolution respondeu (ouvidoria): {$confirmado} — conexão funcionando.";
            } catch (Throwable $e) {
                $erro = 'Falha ao testar: ' . $e->getMessage();
            }
        } elseif ($acao === 'salvar_whatsapp_zapi_meta_desativado') {
            // 12/10/2026, "vamos desativar definitivo zpi... desabilitar
            // meta zpi" — kill switch único cobrindo Z-API e Meta oficial
            // em todo o sistema (ver whatsappZapiMetaDesativado(),
            // includes/whatsapp_config.php, desativado por padrão mesmo
            // sem passar por aqui).
            setConfig('whatsapp_zapi_meta_desativado', isset($_POST['whatsapp_zapi_meta_desativado']) ? '1' : '0');
            $sucesso = whatsappZapiMetaDesativado()
                ? 'Z-API e Meta oficial desativados — Evolution é o único canal usado agora.'
                : 'Z-API e Meta oficial reativados como fallback.';
        } elseif ($acao === 'salvar_whatsapp_oficial_vendas') {
            foreach (array_keys($camposWhatsappOficialVendas) as $chave) {
                setConfig($chave, trim((string)($_POST[$chave] ?? '')));
            }
            $sucesso = 'Configurações da API oficial (Meta) — vendas — salvas.';
        } elseif ($acao === 'testar_whatsapp_oficial_vendas') {
            try {
                $confirmado = oficialTestarConexao(oficialCredenciaisVendas());
                $sucesso = "Meta respondeu (vendas): {$confirmado} — conexão funcionando.";
            } catch (Throwable $e) {
                $erro = 'Falha ao testar: ' . $e->getMessage();
            }
        } elseif ($acao === 'salvar_provider_vendas') {
            $provider = (string)($_POST['whatsapp_provider_vendas'] ?? 'zapi');
            setConfig('whatsapp_provider_vendas', in_array($provider, ['zapi', 'oficial'], true) ? $provider : 'zapi');
            $sucesso = 'Canal de vendas agora usa: ' . (getConfig('whatsapp_provider_vendas') === 'oficial' ? 'API oficial (Meta)' : 'Z-API');
        } elseif ($acao === 'salvar_meta_ads') {
            setConfig('meta_ads_token', trim((string)($_POST['meta_ads_token'] ?? '')));
            $contasDigitadas = array_filter(array_map('trim', explode(',', (string)($_POST['meta_ad_accounts'] ?? ''))));
            setConfig('meta_ad_accounts', implode(',', $contasDigitadas));
            $sucesso = 'Configurações da Meta Marketing API (CPL) salvas.';
        } elseif ($acao === 'testar_meta_ads') {
            $r = metaAdsTestarConexao();
            if ($r['ok']) {
                $sucesso = $r['msg'];
            } else {
                $erro = 'Falha no teste: ' . $r['erro'];
            }
        } elseif ($acao === 'salvar_ia') {
            foreach (array_keys($camposIA) as $chave) {
                setConfig($chave, trim((string)($_POST[$chave] ?? '')));
            }
            setConfig('gemini_model', trim((string)($_POST['gemini_model'] ?? '')) ?: 'gemini-3.5-flash-lite');
            setConfig('openai_model', trim((string)($_POST['openai_model'] ?? '')) ?: 'gpt-4o-mini');
            $sucesso = 'Configurações de IA salvas.';
        } elseif ($acao === 'salvar_ia_qualificacao_modelo') {
            $modelo = (string)($_POST['ia_qualificacao_modelo'] ?? 'livre');
            setConfig('ia_qualificacao_modelo', $modelo === 'hibrido' ? 'hibrido' : 'livre');
            $sucesso = 'Modelo de qualificação agora é: ' . (getConfig('ia_qualificacao_modelo') === 'hibrido' ? 'Híbrido (menu + IA)' : 'Livre (IA desde o início)');
        } elseif ($acao === 'testar_ia') {
            $apiKey = getConfig('gemini_api_key') ?: '';
            if (!$apiKey) {
                $erro = 'Configure e salve a chave Gemini antes de testar.';
            } else {
                $resp = geminiCall('Responda só "ok" pra confirmar que a conexão está funcionando.', $apiKey, getConfig('gemini_model') ?: 'gemini-3.5-flash-lite', 20);
                if (is_array($resp)) {
                    $erro = 'Falha no teste: ' . ($resp['erro'] ?? 'erro desconhecido');
                } else {
                    $sucesso = 'Gemini respondeu: "' . $resp . '" — conexão funcionando.';
                }
            }
        } elseif ($acao === 'salvar_zapsign') {
            foreach (array_keys($camposZapsign) as $chave) {
                setConfig($chave, trim((string)($_POST[$chave] ?? '')));
            }
            $sucesso = 'Configurações da ZapSign salvas.';
        } elseif ($acao === 'salvar_fipe') {
            foreach (array_keys($camposFipe) as $chave) {
                setConfig($chave, trim((string)($_POST[$chave] ?? '')));
            }
            $sucesso = 'Configurações da FIPE salvas.';
        } elseif ($acao === 'testar_fipe') {
            // Diferente de testar_ia/testar_zapi, aqui pedimos uma placa de
            // teste em vez de testar sozinho — a PlacaFIPE cobra por
            // requisição (doc "Custos"), não faz sentido gastar cota numa
            // placa aleatória; o admin escolhe uma placa real (ex: a do
            // próprio carro) pra confirmar que token+conexão funcionam.
            $placaTeste = (string)($_POST['placa_teste'] ?? '');
            if (!placafipeToken()) {
                $erro = 'Configure e salve o token da PlacaFIPE antes de testar.';
            } elseif (!$placaTeste) {
                $erro = 'Informe uma placa real pra testar (o teste consome 1 requisição do seu plano).';
            } else {
                $resp = placafipeConsultarPorPlaca($placaTeste);
                if ($resp === null) {
                    $erro = 'Falha no teste: placa em formato inválido, ou a API não respondeu.';
                } elseif ((int)($resp['codigo'] ?? 0) !== 1) {
                    $erro = 'Falha no teste: ' . ($resp['msg'] ?? 'a PlacaFIPE recusou a consulta — confira o token.');
                } else {
                    $sucesso = 'PlacaFIPE respondeu: "' . ($resp['msg'] ?? 'ok') . '" — conexão funcionando.';
                }
            }
        } elseif ($acao === 'salvar_zapcar') {
            foreach (array_keys($camposZapcar) as $chave) {
                setConfig($chave, trim((string)($_POST[$chave] ?? '')));
            }
            // 22/09/2026, "da para deixar uma chave escolher tipo de
            // consulta api mais em configurações" — slug validado só no
            // formato (letras minúsculas/números/hífen), nunca contra o
            // catálogo travado em memória no momento do POST (pode ter
            // mudado desde o carregamento da tela) — um slug que não
            // existir de verdade só vai dar erro claro na hora de criar a
            // consulta, nunca trava o salvamento da config em si.
            $servicoPost = trim((string)($_POST['zapcar_servico_slug'] ?? ''));
            if ($servicoPost !== '' && preg_match('/^[a-z0-9-]+$/', $servicoPost)) {
                setConfig('zapcar_servico_slug', $servicoPost);
            }
            // 08/10/2026, "zapcar deles está puxando valores errados...
            // desabilitar" — checkbox junto do resto da config, nunca
            // apaga a chave salva (ver zapcarDesativadoManualmente(),
            // includes/zapcar.php).
            setConfig('zapcar_desativado', isset($_POST['zapcar_desativado']) ? '1' : '0');
            $sucesso = 'Configurações da ZapCar salvas.';
        } elseif ($acao === 'testar_zapcar') {
            // GET /v1/servicos e /v1/saldo são grátis (não cobram) — testa
            // a chave sem gastar saldo, diferente do teste da PlacaFIPE
            // (que exige placa real porque a busca em si é paga lá).
            if (!zapcarConfigured()) {
                $erro = 'Configure e salve a chave da ZapCar antes de testar.';
            } else {
                $catalogo = zapcarServicos();
                if ($catalogo === null) {
                    $erro = 'Falha no teste: a ZapCar não respondeu, ou a chave é inválida.';
                } else {
                    $saldo = zapcarSaldo();
                    $qtdServicos = count($catalogo['servicos'] ?? (is_array($catalogo) ? $catalogo : []));
                    $sucesso = "ZapCar respondeu: {$qtdServicos} serviço(s) no catálogo"
                        . ($saldo !== null ? ', saldo atual R$ ' . number_format($saldo, 2, ',', '.') : '')
                        . ' — conexão funcionando.';
                }
            }
        } elseif ($acao === 'salvar_asaas') {
            foreach (array_keys($camposAsaas) as $chave) {
                setConfig($chave, trim((string)($_POST[$chave] ?? '')));
            }
            $ambiente = ($_POST['asaas_ambiente'] ?? '') === 'producao' ? 'producao' : 'sandbox';
            setConfig('asaas_ambiente', $ambiente);
            setConfig('asaas_categoria_padrao_id', trim((string)($_POST['asaas_categoria_padrao_id'] ?? '')));
            $sucesso = 'Configurações do Asaas salvas.';
        } elseif ($acao === 'testar_asaas') {
            $r = asaasTestarConexao();
            if ($r['ok']) {
                $sucesso = $r['msg'];
            } else {
                $erro = 'Falha no teste: ' . $r['erro'];
            }
        } elseif ($acao === 'salvar_email') {
            foreach (array_keys($camposEmail) as $chave) {
                // brevo_api_key é opaco (só trim); os outros dois passam por clean()
                $valor = $chave === 'brevo_api_key' ? trim((string)($_POST[$chave] ?? '')) : clean((string)($_POST[$chave] ?? ''));
                setConfig($chave, $valor);
            }
            $sucesso = 'Configurações de e-mail salvas.';
        } elseif ($acao === 'testar_email') {
            $emailTeste = trim((string)($_POST['email_teste'] ?? ''));
            if (!$emailTeste) {
                $erro = 'Informe um e-mail pra receber o teste.';
            } else {
                $resp = enviarEmail($emailTeste, 'Teste de conexão — Fastcar CRM', '<p>✅ Se você recebeu isso, o envio de e-mail está funcionando.</p>');
                if ($resp === true) {
                    $sucesso = 'E-mail de teste enviado com sucesso.';
                } else {
                    $erro = 'Falha no teste: ' . ($resp['erro'] ?? 'erro desconhecido');
                }
            }
        } elseif ($acao === 'testar_zapi') {
            $telefoneTeste = (string)($_POST['telefone_teste'] ?? '');
            if (!$telefoneTeste) {
                $erro = 'Informe um telefone pra receber a mensagem de teste.';
            } else {
                $ok = zapiEnviarTexto($telefoneTeste, '✅ Teste de conexão Z-API — Fastcar CRM.');
                $testeResultado = $ok;
                if ($ok) {
                    $sucesso = 'Mensagem de teste enviada com sucesso.';
                } else {
                    $erro = 'Falha ao enviar — confira as credenciais e se a instância está conectada.';
                }
            }
        } elseif ($acao === 'salvar_notificacao_leads') {
            $numerosDigitados = array_filter(array_map('trim', explode(',', (string)($_POST['notificacao_leads_whatsapp'] ?? ''))));
            setConfig('notificacao_leads_whatsapp', implode(',', $numerosDigitados));
            $sucesso = 'Números de notificação de lead novo salvos.';
        } elseif ($acao === 'definir_plantao') {
            definirPlantaoFimExpediente((int)($_POST['usuario_id'] ?? 0), !empty($_POST['ativo']));
            $sucesso = 'Plantão de fim de expediente atualizado.';
        } elseif ($acao === 'salvar_teto_fila') {
            $novoTeto = (int)($_POST['fila_leads_max_ativas'] ?? 0);
            if ($novoTeto < 1) {
                $erro = 'O teto precisa ser pelo menos 1.';
            } else {
                setConfig('fila_leads_max_ativas', (string)$novoTeto);
                $sucesso = "Teto de leads ativas por consultor atualizado pra {$novoTeto}.";
            }
        } elseif ($acao === 'redistribuir_fila') {
            $movidas = redistribuirFilaLeads((int)($_SESSION['admin_id'] ?? 0));
            if ($movidas) {
                $sucesso = count($movidas) . ' oportunidade(s) redistribuída(s): ';
                $partes = [];
                foreach ($movidas as $m) {
                    $partes[] = "#{$m['oportunidade_id']} ({$m['cliente_nome']}) de {$m['de']} para {$m['para']}";
                }
                $sucesso .= implode('; ', $partes) . '.';
            } else {
                $sucesso = 'Nada pra redistribuir — nenhum consultor está acima do teto de ' . filaLeadsMaxAtivas() . ' leads ativas, ou não há consultor disponível abaixo do teto pra receber.';
            }
        } elseif ($acao === 'equalizar_fila') {
            $movidas = equalizarFilaLeads((int)($_SESSION['admin_id'] ?? 0));
            if ($movidas) {
                $sucesso = count($movidas) . ' oportunidade(s) equalizada(s) entre os disponíveis: ';
                $partes = [];
                foreach ($movidas as $m) {
                    $partes[] = "#{$m['oportunidade_id']} ({$m['cliente_nome']}) de {$m['de']} para {$m['para']}";
                }
                $sucesso .= implode('; ', $partes) . '.';
            } else {
                $sucesso = 'Nada pra equalizar — a carga de leads ainda não tocadas já está parelha entre os consultores disponíveis (ou tem menos de 2 disponível agora).';
            }
        } elseif ($acao === 'desfazer_dist_previa' || $acao === 'desfazer_dist_aplicar') {
            $minDesfazer = (int)($_POST['minutos'] ?? 60);
            $aplicarDesfazer = $acao === 'desfazer_dist_aplicar';
            $resDesfazer = desfazerDistribuicaoFila($minDesfazer, $aplicarDesfazer, (int)($_SESSION['admin_id'] ?? 0));
            $resumoDesfazer = [];
            foreach ($resDesfazer['itens'] as $m) {
                $k = "{$m['de']} → {$m['para']}";
                $resumoDesfazer[$k] = ($resumoDesfazer[$k] ?? 0) + 1;
            }
            $txt = [];
            foreach ($resumoDesfazer as $k => $n) $txt[] = "{$k}: {$n}";
            if ($aplicarDesfazer) {
                if ($resDesfazer['itens']) {
                    try {
                        require_once __DIR__ . '/../includes/auditoria.php';
                        auditoriaRegistrar('fila_distribuicao_desfeita', (int)($_SESSION['admin_id'] ?? 0), $_SESSION['admin_nome'] ?? '',
                            'fila', null, count($resDesfazer['itens']) . " lead(s) devolvidos (últimos {$minDesfazer} min): " . implode('; ', $txt));
                    } catch (Throwable $e) {}
                    $sucesso = '↩️ Distribuição desfeita: ' . count($resDesfazer['itens']) . ' lead(s) voltaram pra quem tinha antes (' . implode('; ', $txt) . ').';
                } else {
                    $sucesso = 'Nada pra desfazer nessa janela.';
                }
            } else {
                $previaDesfazer = ['minutos' => $minDesfazer, 'total' => count($resDesfazer['itens']), 'resumo' => $txt,
                                   'pulados' => count($resDesfazer['pulados'])];
            }
        } elseif ($acao === 'salvar_horario_fila') {
            $abertura = trim((string)($_POST['fila_horario_abertura'] ?? ''));
            $fechamento = trim((string)($_POST['fila_horario_fechamento'] ?? ''));
            if (!preg_match('/^\d{2}:\d{2}$/', $abertura) || !preg_match('/^\d{2}:\d{2}$/', $fechamento)) {
                $erro = 'Horário inválido — use o formato HH:MM.';
            } else {
                setConfig('fila_horario_abertura', $abertura);
                setConfig('fila_horario_fechamento', $fechamento);
                $dias = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['fila_dias'] ?? [])), fn($d) => $d >= 1 && $d <= 7)));
                sort($dias);
                // Vazio = "0" (nenhum dia), nunca cai sozinho no padrão seg–sex.
                setConfig('fila_dias_abertos', $dias ? implode(',', $dias) : '0');
                $sucesso = "Fila salva: " . filaDiasAbertosTexto() . ", liga às {$abertura}, desliga às {$fechamento}. Nos outros dias os leads ficam sem dono e são divididos na abertura do próximo dia aberto.";
            }
        } elseif ($acao === 'salvar_horario_ia_qualificacao') {
            // 03/10/2026 — "deixar ia qualificando só no horário comercial",
            // janela própria (mais larga que a da fila de consultores), ver
            // docblock de iaQualificacaoDentroHorarioComercial().
            $abertura = trim((string)($_POST['ia_qualificacao_horario_abertura'] ?? ''));
            $fechamento = trim((string)($_POST['ia_qualificacao_horario_fechamento'] ?? ''));
            if (!preg_match('/^\d{2}:\d{2}$/', $abertura) || !preg_match('/^\d{2}:\d{2}$/', $fechamento)) {
                $erro = 'Horário inválido — use o formato HH:MM.';
            } else {
                setConfig('ia_qualificacao_horario_abertura', $abertura);
                setConfig('ia_qualificacao_horario_fechamento', $fechamento);
                $sucesso = "Horário da IA de qualificação salvo: responde das {$abertura} às {$fechamento}, todo dia.";
            }
        } elseif ($acao === 'salvar_encerramento_automatico_leads') {
            $ligar = !empty($_POST['leads_encerramento_automatico']);
            setConfig('leads_encerramento_automatico', $ligar ? '1' : '0');
            $sucesso = $ligar
                ? 'Encerramento automático ligado: lead mudo há mais de ' . LEADS_DIAS_SILENCIO_ENCERRAR . ' dias vira "perdido" no cron das 6h.'
                : 'Encerramento automático desligado: nenhum lead é encerrado sozinho por silêncio.';
        } elseif ($acao === 'salvar_reciclar_perdidos_quentes') {
            $ligar = !empty($_POST['leads_reciclar_perdidos_quentes']);
            setConfig('leads_reciclar_perdidos_quentes', $ligar ? '1' : '0');
            $sucesso = $ligar
                ? 'Reciclagem ligada: todo dia às 9h15 até ' . RECICLAR_PERDIDOS_QUENTES_POR_CONSULTOR . ' leads perdidos quentes (+' . RECICLAR_PERDIDOS_QUENTES_DIAS . ' dias) voltam pra cada consultor.'
                : 'Reciclagem de leads perdidos quentes desligada.';
        } elseif ($acao === 'salvar_horario_notificar_crm_preenchido') {
            // 29/09/2026, "ao terminar turno 7:30 enviar todos leads crm
            // preenchido que chegarem para numero de notificação".
            $horaNotificar = trim((string)($_POST['leads_crm_preenchido_notificar_hora'] ?? ''));
            if (!preg_match('/^\d{2}:\d{2}$/', $horaNotificar)) {
                $erro = 'Horário inválido — use o formato HH:MM.';
            } else {
                setConfig('leads_crm_preenchido_notificar_hora', $horaNotificar);
                $sucesso = "Horário do relatório de fim de turno salvo: {$horaNotificar}, todo dia.";
            }
        } elseif ($acao === 'salvar_lembrete_visitas') {
            // 17/11/2026 — lembrete diário de visitas agendadas (cron/lembrete_visitas.php).
            $hora = trim((string)($_POST['lembrete_visitas_hora'] ?? ''));
            if (!preg_match('/^\d{2}:\d{2}$/', $hora)) {
                $erro = 'Horário inválido — use o formato HH:MM.';
            } else {
                setConfig('lembrete_visitas_hora', $hora);
                setConfig('lembrete_visitas_ativo', !empty($_POST['lembrete_visitas_ativo']) ? '1' : '0');
                $nums = array_filter(array_map('trim', explode(',', (string)($_POST['lembrete_visitas_whatsapp'] ?? ''))));
                setConfig('lembrete_visitas_whatsapp', implode(',', $nums));
                $mails = array_filter(array_map('trim', explode(',', (string)($_POST['lembrete_visitas_emails'] ?? ''))), fn($m) => filter_var($m, FILTER_VALIDATE_EMAIL));
                setConfig('lembrete_visitas_emails', implode(',', $mails));
                $sucesso = "Lembrete de visitas salvo: todo dia às {$hora}.";
            }
        } elseif ($acao === 'enviar_lembrete_visitas_agora') {
            $r = enviarLembreteVisitas();
            if ($r['ok']) {
                $sucesso = "Lembrete enviado agora — {$r['hoje']} visita(s) hoje, {$r['amanha']} amanhã (WhatsApp: {$r['whatsapp']}, e-mail: {$r['emails']}).";
            } else {
                $erro = 'Não deu pra enviar o lembrete: ' . ($r['motivo'] ?? 'falha desconhecida') . '.';
            }
        } elseif ($acao === 'marcar_falta') {
            $resultado = marcarConsultorFaltou((int)($_POST['usuario_id'] ?? 0), (int)($_SESSION['admin_id'] ?? 0));
            if (!$resultado['ok']) {
                $erro = $resultado['motivo'];
            } elseif ($resultado['movidas']) {
                $sucesso = "{$resultado['ausente_nome']} marcado como ausente hoje. " . count($resultado['movidas']) . ' lead(s) redistribuída(s): ';
                $partes = [];
                foreach ($resultado['movidas'] as $m) {
                    $partes[] = "#{$m['oportunidade_id']} ({$m['cliente_nome']}) para {$m['para']}";
                }
                $sucesso .= implode('; ', $partes) . '.';
            } else {
                $sucesso = "{$resultado['ausente_nome']} marcado como ausente hoje. Sem leads não-tocadas pra redistribuir (ou nenhum outro consultor disponível agora).";
            }
        } elseif ($acao === 'desmarcar_falta') {
            desmarcarConsultorFaltou((int)($_POST['usuario_id'] ?? 0));
            $sucesso = 'Falta desmarcada — o consultor volta a ser candidato normal na fila.';
        } elseif ($acao === 'salvar_fila_vendas_ativa') {
            // 06/11/2026, "vamos eliminar fila de lead no caso dos vendedores".
            setConfig('fila_vendas_ativa', !empty($_POST['fila_vendas_ativa']) ? '1' : '0');
            $sucesso = filaVendasAtiva()
                ? 'Fila de vendas LIGADA — lead novo volta a ir pro rodízio e cada vendedor vê só a própria carteira.'
                : 'Fila de vendas DESLIGADA — lead novo fica sem dono e todo vendedor vê todos os leads de vendas.';
        } elseif ($acao === 'marcar_falta_vendedor') {
            $resultado = marcarVendedorFaltou((int)($_POST['usuario_id'] ?? 0), (int)($_SESSION['admin_id'] ?? 0));
            if (!$resultado['ok']) {
                $erro = $resultado['motivo'];
            } elseif ($resultado['movidas']) {
                $sucesso = "{$resultado['ausente_nome']} marcado como ausente hoje. " . count($resultado['movidas']) . ' negociação(ões) redistribuída(s): ';
                $partes = [];
                foreach ($resultado['movidas'] as $m) {
                    $partes[] = "#{$m['venda_id']} ({$m['comprador_nome']}) para {$m['para']}";
                }
                $sucesso .= implode('; ', $partes) . '.';
            } else {
                $sucesso = "{$resultado['ausente_nome']} marcado como ausente hoje. Sem negociações não-tocadas pra redistribuir (ou nenhum outro vendedor disponível agora).";
            }
        } elseif ($acao === 'alternar_disponivel_consultor') {
            // 29/10/2026 — "Anderson vai entrar mais cedo hoje": o botão do próprio
            // consultor não liga fora do horário da fila (10:00–19:20); o super_admin
            // liga/desliga daqui a qualquer hora. O fechamento automático do fim do
            // dia continua desligando normalmente.
            $stmtDisp = getDB()->prepare("UPDATE usuarios SET disponivel = CASE disponivel WHEN 1 THEN 0 ELSE 1 END WHERE id = ? AND perfil IN ('consultor','super_admin')");
            $stmtDisp->execute([(int)($_POST['usuario_id'] ?? 0)]);
            $sucesso = 'Disponibilidade na fila de compra atualizada.';
        } elseif ($acao === 'alternar_disponivel_vendedor') {
            // 24/10/2026 — não existia jeito nenhum de ligar vendedor/avaliador
            // na fila de vendas (o botão "Disponível" só fica nas telas de compra).
            $stmtDisp = getDB()->prepare("UPDATE usuarios SET disponivel = CASE disponivel WHEN 1 THEN 0 ELSE 1 END WHERE id = ? AND perfil IN ('vendedor','avaliador')");
            $stmtDisp->execute([(int)($_POST['usuario_id'] ?? 0)]);
            $sucesso = 'Disponibilidade na fila de vendas atualizada.';
        } elseif ($acao === 'desmarcar_falta_vendedor') {
            desmarcarVendedorFaltou((int)($_POST['usuario_id'] ?? 0));
            $sucesso = 'Falta desmarcada — o vendedor volta a ser candidato normal na fila.';
        } elseif ($acao === 'salvar_deploy') {
            $chaveWebhook = trim((string)($_POST['webhook_secret'] ?? ''));
            if ($chaveWebhook !== '') setConfig('webhook_secret', $chaveWebhook);
            $sucesso = 'Configurações de deploy salvas.';
        } elseif ($acao === 'salvar_fastcar_signatario') {
            foreach (array_keys($camposFastcarSignatario) as $chave) {
                setConfig($chave, clean((string)($_POST[$chave] ?? '')));
            }
            $sucesso = 'Representante da FASTCAR pra assinatura salvo.';
        } elseif ($acao === 'salvar_layout_abas') {
            setConfig('layout_abas_detalhe', !empty($_POST['layout_abas_detalhe']) ? '1' : '0');
            $sucesso = getConfig('layout_abas_detalhe') === '1'
                ? 'Telas de oportunidade e venda agora em abas.'
                : 'Telas de oportunidade e venda voltaram pro layout anterior (tudo numa página só).';
        } elseif ($acao === 'salvar_logo') {
            $resultado = processarUploadLogo($_FILES['logo'] ?? []);
            if ($resultado['ok']) {
                $sucesso = 'Logo enviada! Favicon e ícones do PWA atualizados — pode levar alguns segundos pra aparecer se o navegador tinha em cache.';
            } else {
                $erro = $resultado['erro'];
            }
        } elseif ($acao === 'salvar_credencial_google') {
            $resultado = processarUploadCredencialGoogle($_FILES['credencial_google'] ?? []);
            if ($resultado['ok']) {
                $sucesso = 'Credencial do Google salva! Service account: ' . $resultado['email'];
            } else {
                $erro = $resultado['erro'];
            }
        } elseif ($acao === 'testar_drive') {
            $driveTeste = new GoogleDrive();
            if (!$driveTeste->hasCredentials()) {
                $erro = 'Nenhuma credencial encontrada — envie o JSON da service account antes de testar.';
            } elseif ($driveTeste->testarConexao()) {
                $sucesso = 'Conexão com o Google Drive funcionando! Credencial e API respondendo normalmente.';
            } else {
                $erro = 'Falha no teste: ' . ($driveTeste->lastError ?: 'a API do Drive não respondeu como esperado.');
            }
        } elseif ($acao === 'salvar_backup') {
            setConfig('backup_auto_ativo', isset($_POST['backup_auto_ativo']) ? '1' : '0');
            setConfig('drive_backup_ativo', isset($_POST['drive_backup_ativo']) ? '1' : '0');
            $chaveBackup = trim((string)($_POST['backup_cron_key'] ?? ''));
            if ($chaveBackup !== '') setConfig('backup_cron_key', $chaveBackup);
            $sucesso = 'Configurações de backup salvas.';
        }
    }
}

$valores = [];
foreach (array_keys($campos) as $chave) {
    $valores[$chave] = getConfig($chave) ?? '';
}
$configuradoZapi = $valores['zapi_instance_id'] && $valores['zapi_token'];
$valoresVendas = [];
foreach (array_keys($camposZapiVendas) as $chave) {
    $valoresVendas[$chave] = getConfig($chave) ?? '';
}
$configuradoZapiVendas = $valoresVendas['zapi_instancia_vendas_id'] && $valoresVendas['zapi_instancia_vendas_token'];
$valoresFinanceiro = [];
foreach (array_keys($camposZapiFinanceiro) as $chave) {
    $valoresFinanceiro[$chave] = getConfig($chave) ?? '';
}
$configuradoZapiFinanceiro = $valoresFinanceiro['zapi_instancia_financeiro_id'] && $valoresFinanceiro['zapi_instancia_financeiro_token'];
$valoresNotificacaoOptin = [];
foreach (array_keys($camposZapiNotificacaoOptin) as $chave) {
    $valoresNotificacaoOptin[$chave] = getConfig($chave) ?? '';
}
$configuradoZapiNotificacaoOptin = $valoresNotificacaoOptin['zapi_notificacao_optin_instance_id'] && $valoresNotificacaoOptin['zapi_notificacao_optin_token'];
$valoresOficial = [];
foreach (array_keys($camposWhatsappOficial) as $chave) {
    $valoresOficial[$chave] = getConfig($chave) ?? '';
}
$configuradoOficial = $valoresOficial['whatsapp_oficial_phone_number_id'] && $valoresOficial['whatsapp_oficial_access_token'];
$valoresEvolution = [];
foreach (array_keys($camposEvolution) as $chave) {
    $valoresEvolution[$chave] = getConfig($chave) ?? '';
}
$configuradoEvolution = $valoresEvolution['evolution_base_url'] && $valoresEvolution['evolution_instance_name'] && $valoresEvolution['evolution_api_key'];
$evolutionIgnorarSslAtual = getConfig('evolution_ignorar_ssl') === '1';
$providerPrincipalAtual = getConfig('whatsapp_provider_principal') ?: 'zapi';
$valoresEvolutionVendas = [];
foreach (array_keys($camposEvolutionVendas) as $chave) {
    $valoresEvolutionVendas[$chave] = getConfig($chave) ?? '';
}
$configuradoEvolutionVendas = $valoresEvolution['evolution_base_url'] && $valoresEvolutionVendas['evolution_vendas_instance_name'] && $valoresEvolutionVendas['evolution_vendas_api_key'];
$valoresEvolutionFinanceiro = [];
foreach (array_keys($camposEvolutionFinanceiro) as $chave) {
    $valoresEvolutionFinanceiro[$chave] = getConfig($chave) ?? '';
}
$configuradoEvolutionFinanceiro = $valoresEvolution['evolution_base_url'] && $valoresEvolutionFinanceiro['evolution_financeiro_instance_name'] && $valoresEvolutionFinanceiro['evolution_financeiro_api_key'];
$valoresEvolutionOuvidoria = [];
foreach (array_keys($camposEvolutionOuvidoria) as $chave) {
    $valoresEvolutionOuvidoria[$chave] = getConfig($chave) ?? '';
}
$configuradoEvolutionOuvidoria = $valoresEvolution['evolution_base_url'] && $valoresEvolutionOuvidoria['evolution_ouvidoria_instance_name'] && $valoresEvolutionOuvidoria['evolution_ouvidoria_api_key'];
$zapiMetaDesativadoAtual = whatsappZapiMetaDesativado();
// 28/10/2026 — "pode ocultar todos que estão desativados" → "pode ocultar
// mesmo": Z-API, Meta e ZapCar desativados não aparecem. Pra religar/conferir,
// link "Mostrar integrações desativadas" no fim da página (?mostrar_desativados=1).
$mostrarDesativados = isset($_GET['mostrar_desativados']);
$esconderZapiMeta = $zapiMetaDesativadoAtual && !$mostrarDesativados;
$esconderZapcar = zapcarDesativadoManualmente() && !$mostrarDesativados;
$valoresOficialVendas = [];
foreach (array_keys($camposWhatsappOficialVendas) as $chave) {
    $valoresOficialVendas[$chave] = getConfig($chave) ?? '';
}
$configuradoOficialVendas = $valoresOficialVendas['whatsapp_oficial_vendas_phone_number_id'] && $valoresOficialVendas['whatsapp_oficial_vendas_access_token'];
$providerVendasAtual = getConfig('whatsapp_provider_vendas') ?: 'zapi';
$urlWebhookOficial = (($_SERVER['HTTPS'] ?? '') === 'on' ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'sistema.fastcar.solutions') . '/chatbot-whatsapp/webhook/whatsapp_oficial.php';
$urlWebhookEvolution = (($_SERVER['HTTPS'] ?? '') === 'on' ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'sistema.fastcar.solutions') . '/chatbot-whatsapp/webhook/whatsapp_evolution.php';
$fila = listarFilaConsultores();
foreach ($fila as &$f) {
    $f['leads_ativas'] = contarOportunidadesAtivas((int)$f['id']);
}
unset($f);
// 29/09/2026, "permita super admin deixar offline usuario que faltar e
// pegar os lead que chegar" — mesmo padrão da fila de compra, espelhado
// pro lado de vendas (includes/fila_vendas.php).
$filaVendas = listarFilaVendedores();
foreach ($filaVendas as &$fv) {
    $fv['vendas_ativas'] = contarVendasAtivas((int)$fv['id']);
}
unset($fv);
?>
<!doctype html>
<html lang="pt-br">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Configurações — Fastcar CRM</title>
<link rel="stylesheet" href="/admin/assets/style.css?v=<?= @filemtime(__DIR__ . '/assets/style.css') ?: 1 ?>">
<link rel="stylesheet" href="/admin/assets/mobile.css?v=<?= @filemtime(__DIR__ . '/assets/mobile.css') ?: 1 ?>">
<script src="/admin/assets/mobile.js?v=<?= @filemtime(__DIR__ . '/assets/mobile.js') ?: 1 ?>" defer></script>
<?php include __DIR__ . '/_pwa_head.php'; ?>
</head>
<body>
<?php include __DIR__ . '/_impersonando_banner.php'; ?>
<?php include __DIR__ . '/_topbar.php'; ?>

<?php
// 28/10/2026, "arruma ux aonde marca instância conectada" — status REAL de
// conexão de cada instância Evolution (cache de 60s), não só "credenciais preenchidas".
function badgeConexaoEvolution(bool $configurado, string $canal): string {
    if (!$configurado) return '<span class="badge badge-atraso">⏳ ainda não configurado</span>';
    $st = evolutionStatusCache(false, $canal)['estado'] ?? 'erro';
    return match ($st) {
        'conectado' => '<span class="badge badge-ok">🟢 Conectada — recebendo e enviando mensagens</span>',
        'desconectado' => '<span class="badge badge-atraso">🔴 Desconectada — clique em 📲 Conectar por QR code</span>',
        default => '<span class="badge badge-aviso">🟡 Não consegui verificar agora — use "Testar conexão"</span>',
    };
}
// Botão de QR code dentro do card de cada instância (mesmo componente .qr-bloco do card geral).
function blocoQrEvolution(string $canal, bool $configurado): string {
    if (!$configurado) return '<p><small>📲 Depois de salvar URL, instância e API key, aparece aqui o botão pra conectar por QR code.</small></p>';
    return '<div class="qr-bloco" data-canal="' . e($canal) . '"><div class="qr-linha">'
        . '<button type="button" class="qr-btn">📲 Conectar por QR code</button>'
        . '<button type="button" class="btn-secundario qr-status-btn">🔄 Ver status</button></div>'
        . '<p class="qr-msg"></p><div class="qr-area" hidden><img class="qr-img" alt="QR code do WhatsApp" hidden>'
        . '<p class="qr-codigo" hidden></p></div>'
        . '<div class="qr-linha wh-linha"><button type="button" class="btn-secundario wh-ver-btn">🔗 Ver webhook (receber mensagens)</button>'
        . '<button type="button" class="btn-secundario wh-cfg-btn">⚙️ Configurar webhook</button></div>'
        . '<div class="wh-msg"></div></div>';
}
?>
<main>
<?php if ($erro): ?><div class="alerta-erro"><?= e($erro) ?></div><?php endif; ?>
<?php if ($sucesso): ?><div class="alerta-sucesso"><?= e($sucesso) ?></div><?php endif; ?>

<?php // 28/10/2026 — "layout diferente, não precisar rolar até embaixo": cada card vira
      // um item recolhível (só o título aparece), com busca no topo. Ver script no fim. ?>
<div class="cfg-topo">
    <input type="search" id="cfg-busca" placeholder="🔎 Buscar (ex: vendas, IA, backup)" autocomplete="off">
    <button type="button" class="btn-secundario" id="cfg-abrir-tudo">Abrir tudo</button>
</div>

<?php $acessoIds = configuracoesAcessoIds();
      $superAdmins = array_values(array_filter(listarUsuarios(), fn($u) => $u['perfil'] === 'super_admin')); ?>
<div class="card">
    <h2>🔒 Quem acessa esta tela</h2>
    <p><small>Aqui ficam as chaves de API. Marque quais super admins podem abrir Configurações. Todos marcados = qualquer
       super admin entra (como antes). Você nunca se tira da lista, então ninguém fica trancado do lado de fora.</small></p>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_acesso_configuracoes">
        <?php foreach ($superAdmins as $u): $uid = (int)$u['id']; $eu = $uid === (int)$_SESSION['admin_id']; ?>
            <label style="display:flex;align-items:center;gap:8px;font-weight:normal;min-height:44px">
                <input type="checkbox" name="acesso_ids[]" value="<?= $uid ?>"
                       <?= (!$acessoIds || in_array($uid, $acessoIds, true)) ? 'checked' : '' ?> <?= $eu ? 'checked disabled' : '' ?>>
                <?= e($u['nome']) ?><?= $eu ? ' <small>(você — sempre liberado)</small>' : '' ?>
            </label>
        <?php endforeach; ?>
        <button type="submit">Salvar acesso</button>
    </form>
</div>

<?php require_once __DIR__ . '/../includes/contratos_modelos.php'; ?>
<div class="card">
    <h2>📄 Modelos de contrato</h2>
    <p><small>Contratos em branco, com o mesmo texto que o sistema usa hoje — os campos saem como linhas pra preencher.
       Pra gerar um contrato já preenchido, use a tela da oportunidade ou da venda.</small></p>
    <table class="tabela-oportunidades">
        <thead><tr><th>Modelo</th><th>Para que serve</th><th>Ações</th></tr></thead>
        <tbody>
        <?php foreach (CONTRATO_MODELOS as $tipoModelo => [$tituloModelo, $descModelo]): ?>
            <tr>
                <td><strong><?= e($tituloModelo) ?></strong></td>
                <td><small><?= e($descModelo) ?></small></td>
                <td><div class="acoes-linha">
                    <a class="chip-acao" href="/admin/modelo_contrato.php?tipo=<?= e($tipoModelo) ?>" target="_blank" rel="noopener">👁️ Abrir</a>
                    <a class="chip-acao" href="/admin/modelo_contrato.php?tipo=<?= e($tipoModelo) ?>&amp;baixar=1">⬇️ Baixar</a>
                </div></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<div class="card">
    <h2>🗂️ Layout das telas de oportunidade e venda</h2>
    <p><small>Ligado: os cards da oportunidade/venda ficam separados em abas (Cliente, Veículo, Contrato, Documentos,
       Andamento...). Desligado (padrão): layout anterior, tudo numa página só, rolando pra baixo.</small></p>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_layout_abas">
        <label style="display:flex;align-items:center;gap:8px;font-weight:400">
            <input type="checkbox" style="width:auto;margin:0" name="layout_abas_detalhe" value="1" <?= getConfig('layout_abas_detalhe') === '1' ? 'checked' : '' ?>>
            Mostrar oportunidade e venda em abas
        </label>
        <button type="submit" style="width:auto">Salvar</button>
    </form>
</div>

<div class="card">
    <h2>🎨 Identidade visual</h2>
    <p><small>1 upload só atualiza a logo do wizard de documentos (cabeçalho de
       <code>public/documentos.php</code>), o favicon e os ícones do PWA (192px/512px) — nunca mais precisa mexer em
       arquivo direto no servidor pra trocar a marca. Aceita PNG, JPG ou WEBP; o sistema redimensiona sozinho pra cada
       uso.</small></p>
    <?php if (marcaLogoConfigurada()): ?>
        <p>
            <img src="/public/assets/logo.png?v=<?= (int)strtotime(getConfig('marca_logo_atualizada_em') ?: 'now') ?>"
                 alt="Logo atual" style="max-height:64px;background:#151722;padding:10px;border-radius:8px">
        </p>
        <p><small>Enviada em <?= e(getConfig('marca_logo_atualizada_em') ?: '—') ?>.</small></p>
    <?php else: ?>
        <p><span class="badge badge-atraso">⏳ nenhuma logo enviada ainda — usando placeholder "FC"</span></p>
    <?php endif; ?>
    <form method="post" enctype="multipart/form-data">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_logo">
        <label>Arquivo da logo (PNG, JPG ou WEBP)</label>
        <input type="file" name="logo" accept="image/png,image/jpeg,image/webp" required>
        <button type="submit">Enviar e gerar favicon/ícones</button>
    </form>
</div>

<?php if (!$esconderZapiMeta): ?>
<div class="card">
    <h2>⚙️ Instância Z-API (única)</h2>
    <p><small>Restrito ao super_admin. Essas credenciais dão acesso à instância de WhatsApp da Fastcar — não compartilhe.
       Decisão de 15/09/2026 (José/Jean): 1 instância só pra tudo — entrada/IA/follow-up automático (blocos 2-4) E
       o atendimento humano a partir do bloco 5, que agora acontece pelo
       <a href="/admin/whatsapp_inbox.php">WhatsApp Box</a> dentro do CRM, nunca mais por instância própria de
       consultor.</small></p>
    <?php if ($zapiMetaDesativadoAtual): ?>
        <p><span class="badge badge-atraso">🔌 Z-API desativada (ver card "Desativar Z-API e Meta oficial" mais
           abaixo)</span> <small>— credenciais seguem salvas aqui, nunca apagadas, mas não são mais usadas pra
           enviar/buscar nada enquanto o kill switch estiver ligado.</small></p>
    <?php endif; ?>

    <p>
        Status Z-API:
        <span class="badge <?= $configuradoZapi ? 'badge-ok' : 'badge-atraso' ?>">
            <?= $configuradoZapi ? '✅ credenciais preenchidas' : '⏳ ainda não configurado' ?>
        </span>
    </p>

    <form method="post" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar">
        <?php foreach ($campos as $chave => $label): ?>
            <label for="<?= e($chave) ?>"><?= e($label) ?></label>
            <input type="password" id="<?= e($chave) ?>" name="<?= e($chave) ?>"
                   value="<?= e($valores[$chave]) ?>" autocomplete="off" placeholder="<?= $valores[$chave] ? '••••••••' : 'não configurado' ?>">
        <?php endforeach; ?>
        <label><input type="checkbox" id="mostrarSenhas" style="width:auto;display:inline-block"> mostrar valores</label>
        <button type="submit">Salvar configurações</button>
    </form>
</div>

<div class="card">
    <h3>Testar conexão Z-API</h3>
    <p><small>Manda uma mensagem de teste pro número informado, usando as credenciais salvas acima.</small></p>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="testar_zapi">
        <label>Telefone (com DDD)</label>
        <input type="text" name="telefone_teste" placeholder="Ex: 31999998888">
        <button type="submit" <?= $configuradoZapi ? '' : 'disabled' ?>>Enviar mensagem de teste</button>
        <?php if (!$configuradoZapi): ?>
            <p><small>Preencha e salve o ID da instância e o token acima antes de testar.</small></p>
        <?php endif; ?>
    </form>
</div>

<div class="card">
    <h2>🛒 Instância Z-API — Vendas</h2>
    <?php if ($zapiMetaDesativadoAtual): ?>
        <p><span class="badge badge-atraso">🔌 Desativada</span> <small>— enquanto o kill switch (card
           "Desativar Z-API e Meta oficial" mais abaixo) estiver ligado, o canal de vendas usa a instância
           Evolution dedicada (card "🟣 Evolution API — Vendas") quando configurada; esta instância Z-API
           fica guardada, mas não é mais usada.</small></p>
    <?php endif; ?>
    <p><small>Instância DEDICADA do módulo de vendas (17/09/2026) — número/webhook PRÓPRIO, separado da instância
       principal acima (sempre a de compra): comprador entrando pelo WhatsApp cai direto na qualificação por IA de
       vendas (<a href="/admin/vendas_inbox.php">WhatsApp Vendas</a>), sem se misturar com o funil de compra. Mesmo
       webhook (<code>chatbot-whatsapp/webhook/whatsapp.php</code>) — o Z-API manda <code>instanceId</code> no
       payload, e o sistema descobre sozinho qual instância é qual.</small></p>

    <p>
        Status Z-API (vendas):
        <span class="badge <?= $configuradoZapiVendas ? 'badge-ok' : 'badge-atraso' ?>">
            <?= $configuradoZapiVendas ? '✅ credenciais preenchidas' : '⏳ ainda não configurado' ?>
        </span>
    </p>

    <form method="post" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_zapi_vendas">
        <?php foreach ($camposZapiVendas as $chave => $label): ?>
            <label for="<?= e($chave) ?>"><?= e($label) ?></label>
            <input type="password" id="<?= e($chave) ?>" name="<?= e($chave) ?>"
                   value="<?= e($valoresVendas[$chave]) ?>" autocomplete="off" placeholder="<?= $valoresVendas[$chave] ? '••••••••' : 'não configurado' ?>">
        <?php endforeach; ?>
        <button type="submit">Salvar configurações</button>
    </form>

    <hr>
    <p><small>Manda uma mensagem de teste pro número informado, usando as credenciais salvas acima.</small></p>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="testar_zapi_vendas">
        <label>Telefone (com DDD)</label>
        <input type="text" name="telefone_teste_vendas" placeholder="Ex: 31999998888">
        <button type="submit" <?= $configuradoZapiVendas ? '' : 'disabled' ?>>Enviar mensagem de teste</button>
        <?php if (!$configuradoZapiVendas): ?>
            <p><small>Preencha e salve o ID da instância e o token acima antes de testar.</small></p>
        <?php endif; ?>
    </form>
</div>

<div class="card">
    <h2>💳 Instância Z-API — Financeiro</h2>
    <?php if ($zapiMetaDesativadoAtual): ?>
        <p><span class="badge badge-atraso">🔌 Desativada</span> <small>— enquanto o kill switch (card
           "Desativar Z-API e Meta oficial" mais abaixo) estiver ligado, o canal do financeiro usa a
           instância Evolution dedicada (card "🟣 Evolution API — Financeiro") quando configurada; esta
           instância Z-API fica guardada, mas não é mais usada.</small></p>
    <?php endif; ?>
    <p><small>Instância DEDICADA de gestão de cobrança (18/09/2026) — número/webhook PRÓPRIO, separado das instâncias
       de compra e vendas acima: conversa com cliente em atraso acontece pelo
       <a href="/admin/financeiro_inbox.php">WhatsApp Financeiro</a>, sem se misturar com os outros funis. Mesma
       instância nunca dispara mensagem sozinha — só quando alguém do financeiro digita e envia pela caixa. Mesmo
       webhook (<code>chatbot-whatsapp/webhook/whatsapp.php</code>) — o Z-API manda <code>instanceId</code> no
       payload, e o sistema descobre sozinho qual instância é qual.</small></p>

    <p>
        Status Z-API (financeiro):
        <span class="badge <?= $configuradoZapiFinanceiro ? 'badge-ok' : 'badge-atraso' ?>">
            <?= $configuradoZapiFinanceiro ? '✅ credenciais preenchidas' : '⏳ ainda não configurado' ?>
        </span>
    </p>

    <form method="post" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_zapi_financeiro">
        <?php foreach ($camposZapiFinanceiro as $chave => $label): ?>
            <label for="<?= e($chave) ?>"><?= e($label) ?></label>
            <input type="password" id="<?= e($chave) ?>" name="<?= e($chave) ?>"
                   value="<?= e($valoresFinanceiro[$chave]) ?>" autocomplete="off" placeholder="<?= $valoresFinanceiro[$chave] ? '••••••••' : 'não configurado' ?>">
        <?php endforeach; ?>
        <button type="submit">Salvar configurações</button>
    </form>

    <hr>
    <p><small>Manda uma mensagem de teste pro número informado, usando as credenciais salvas acima.</small></p>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="testar_zapi_financeiro">
        <label>Telefone (com DDD)</label>
        <input type="text" name="telefone_teste_financeiro" placeholder="Ex: 31999998888">
        <button type="submit" <?= $configuradoZapiFinanceiro ? '' : 'disabled' ?>>Enviar mensagem de teste</button>
        <?php if (!$configuradoZapiFinanceiro): ?>
            <p><small>Preencha e salve o ID da instância e o token acima antes de testar.</small></p>
        <?php endif; ?>
    </form>
</div>
<?php endif; ?>

<?php if (!$esconderZapiMeta): // Conformidade usa instância Z-API dedicada — some junto com a Z-API ?>
<div class="card">
    <h2>🛡️ Conformidade WhatsApp</h2>
    <p><small>30/09/2026 — a conta WhatsApp Business da Fastcar foi <strong>desativada permanentemente pela
       Meta</strong> por "disparo em massa, sem consentimento, pra qualificar leads". Este card controla o único
       tipo de envio que causou isso: mensagem ATIVA/automática (cron de recuperação de leads e reengajamento de
       lead esfriando) — nunca a resposta normal da IA, nem mensagem manual do WhatsApp Box. Painel completo em
       <a href="/admin/whatsapp_conformidade.php">Conformidade WhatsApp</a>.</small></p>

    <p><small>Instância Z-API DEDICADA — nunca a principal (ad-facing, onde chega lead de anúncio pago): sem essa
       instância configurada, todo envio ativo automático fica bloqueado, mesmo com o interruptor abaixo ligado.</small></p>
    <p>
        Status Z-API (notificação/opt-in):
        <span class="badge <?= $configuradoZapiNotificacaoOptin ? 'badge-ok' : 'badge-atraso' ?>">
            <?= $configuradoZapiNotificacaoOptin ? '✅ credenciais preenchidas' : '⏳ ainda não configurado' ?>
        </span>
    </p>
    <form method="post" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_zapi_notificacao_optin">
        <?php foreach ($camposZapiNotificacaoOptin as $chave => $label): ?>
            <label for="<?= e($chave) ?>"><?= e($label) ?></label>
            <input type="password" id="<?= e($chave) ?>" name="<?= e($chave) ?>"
                   value="<?= e($valoresNotificacaoOptin[$chave]) ?>" autocomplete="off" placeholder="<?= $valoresNotificacaoOptin[$chave] ? '••••••••' : 'não configurado' ?>">
        <?php endforeach; ?>
        <button type="submit">Salvar configurações</button>
    </form>
    <hr>
    <p><small>Manda uma mensagem de teste pro número informado, usando as credenciais salvas acima.</small></p>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="testar_zapi_notificacao_optin">
        <label>Telefone (com DDD)</label>
        <input type="text" name="telefone_teste_notificacao_optin" placeholder="Ex: 31999998888">
        <button type="submit" <?= $configuradoZapiNotificacaoOptin ? '' : 'disabled' ?>>Enviar mensagem de teste</button>
        <?php if (!$configuradoZapiNotificacaoOptin): ?>
            <p><small>Preencha e salve o ID da instância e o token acima antes de testar.</small></p>
        <?php endif; ?>
    </form>

    <hr>
    <p><small><strong>Envio ativo automático</strong> — desligado por padrão, nunca liga sozinho. Mesmo ligado, cada
       envio ainda passa por opt-in (ou histórico de conversa já existente), opt-out, horário comercial, no máximo 1
       mensagem por contato a cada 7 dias, 2 tentativas no total por contato, e o limite diário abaixo.</small></p>
    <form method="post" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_conformidade_whatsapp">
        <label><input type="checkbox" name="whatsapp_envio_ativo" <?= envioAtivoHabilitado() ? 'checked' : '' ?> style="width:auto;display:inline-block"> Envio ativo automático habilitado</label>
        <label for="whatsapp_limite_diario">Limite diário de envios ativos</label>
        <input type="number" id="whatsapp_limite_diario" name="whatsapp_limite_diario" min="1" value="<?= (int)whatsappLimiteDiario() ?>">
        <button type="submit">Salvar</button>
    </form>
</div>
<?php endif; ?>

<?php
// 19/11/2026 — conectar/reconectar o WhatsApp (Evolution) por QR code aqui mesmo.
$qrCanais = [];
foreach (['principal' => ['📥 Compra (principal)', evolutionCredenciais()], 'vendas' => ['🛒 Vendas', evolutionCredenciaisVendas()],
          'financeiro' => ['💳 Financeiro', evolutionCredenciaisFinanceiro()], 'ouvidoria' => ['📣 Ouvidoria', evolutionCredenciaisOuvidoria()]] as $k => [$rot, $c]) {
    if ($c[0] && $c[1] && $c[2]) $qrCanais[$k] = $rot . ' — ' . $c[1];
}
?>
<?php if ($qrCanais): ?>
<div class="card" id="card-qr-whatsapp">
    <h2>📲 Conectar WhatsApp (QR code)</h2>
    <p><small>Caiu a conexão? Escolha o número, clique em <strong>Mostrar QR code</strong> e escaneie no celular:
       WhatsApp → <em>Dispositivos conectados</em> → <em>Conectar um dispositivo</em>. A tela confirma sozinha quando conectar.
       Cada card de instância Evolution abaixo também tem o próprio botão.</small></p>
    <div class="qr-bloco">
        <div class="qr-linha">
            <select class="qr-canal" aria-label="Número do WhatsApp">
                <?php foreach ($qrCanais as $k => $rot): ?><option value="<?= e($k) ?>"><?= e($rot) ?></option><?php endforeach; ?>
            </select>
            <button type="button" class="btn-secundario qr-status-btn">🔄 Ver status</button>
            <button type="button" class="qr-btn">📲 Mostrar QR code</button>
        </div>
        <p class="qr-msg"></p>
        <div class="qr-area" hidden><img class="qr-img" alt="QR code do WhatsApp" hidden><p class="qr-codigo" hidden></p></div>
    </div>
</div>
<?php endif; ?>
<style>
.qr-bloco { margin:10px 0 14px; }
.wh-linha { margin-top:8px; }
.wh-msg p { margin:4px 0; font-size:14px; overflow-wrap:break-word; }
.qr-linha { display:flex; flex-wrap:wrap; gap:8px; align-items:center; }
.qr-linha select { flex:1 1 220px; max-width:100%; }
.qr-linha button { margin-top:0; min-height:44px; }
.qr-msg { margin:10px 0 0; }
.qr-msg:empty { display:none; }
.qr-area { margin-top:12px; text-align:center; }
.qr-area img { width:100%; max-width:280px; height:auto; border:1px solid var(--borda); border-radius:var(--raio); background:#fff; padding:8px; }
.qr-codigo { font-size:22px; font-weight:700; letter-spacing:3px; }
</style>
<script>
// Componente único de QR code: serve o card geral (com seletor) e o bloco de cada instância (data-canal).
document.addEventListener('DOMContentLoaded', function () {
    var csrf = <?= json_encode(generateCSRF()) ?>;
    document.querySelectorAll('.qr-bloco').forEach(function (b) {
        var sel = b.querySelector('.qr-canal'), msg = b.querySelector('.qr-msg'), area = b.querySelector('.qr-area'),
            img = b.querySelector('.qr-img'), cod = b.querySelector('.qr-codigo'), btn = b.querySelector('.qr-btn'),
            stBtn = b.querySelector('.qr-status-btn'), timer = null, tentativas = 0;
        if (!btn) return;
        function canal() { return sel ? sel.value : b.dataset.canal; }
        function post(acao) {
            var fd = new FormData(); fd.append('csrf_token', csrf); fd.append('acao', acao); fd.append('canal', canal());
            return fetch('/admin/evolution_qr.php', { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); });
        }
        function parar() { if (timer) { clearInterval(timer); timer = null; } }
        function conectado() { parar(); area.hidden = true; msg.textContent = '✅ WhatsApp conectado.'; }
        function status(silencioso) {
            return post('status').then(function (d) {
                if (d.conectado) { conectado(); return; }
                if (!silencioso) msg.textContent = d.ok ? ('⚪ ' + (d.estado || 'desconectado')) : ('❌ ' + (d.erro || 'Erro ao consultar.'));
            }).catch(function (e) { console.error(e); if (!silencioso) msg.textContent = '❌ Não deu pra consultar o status.'; });
        }
        if (stBtn) stBtn.addEventListener('click', function () { msg.textContent = '⏳ Consultando...'; status(false); });
        // 18/12/2026 — webhook da instância: receber depende dele (enviar não).
        var whMsg = b.querySelector('.wh-msg'), whVer = b.querySelector('.wh-ver-btn'), whCfg = b.querySelector('.wh-cfg-btn');
        function whLinha(ok, txt) { var p = document.createElement('p'); p.textContent = (ok ? '✅ ' : '⚠️ ') + txt; whMsg.appendChild(p); }
        function whMostrar(d) {
            whMsg.textContent = '';
            if (!d.ok) { whLinha(false, d.erro || 'Não deu pra consultar o webhook.'); return; }
            if (d.configurou) whLinha(true, 'Webhook configurado agora.');
            whLinha(d.ativo, d.ativo ? 'Webhook ligado.' : 'Webhook DESLIGADO nessa instância — mensagens recebidas não chegam no sistema.');
            whLinha(d.url_certa, d.url_certa ? 'Endereço certo.' : ('Endereço errado: "' + (d.url || 'vazio') + '" — o certo é ' + d.url_esperada));
            whLinha(!d.by_events, d.by_events ? '"Webhook por eventos" está LIGADO — precisa ficar desligado.' : '"Webhook por eventos" desligado.');
            whLinha(!d.faltando.length, d.faltando.length ? ('Faltam os eventos: ' + d.faltando.join(', ')) : 'Eventos certos (mensagens, status e digitando).');
            if (d.ultima_recebida) whLinha(true, 'Última mensagem recebida aqui: ' + d.ultima_recebida);
            if (d.recusada) whLinha(false, d.recusada + ' Confira o nome da instância salvo neste card.');
            if (!d.ativo || !d.url_certa || d.by_events || d.faltando.length) whLinha(false, 'Clique em "⚙️ Configurar webhook" pra corrigir.');
        }
        function wh(acao) {
            whMsg.textContent = '⏳ Consultando...';
            post(acao).then(whMostrar).catch(function (e) { console.error(e); whMsg.textContent = '❌ Erro ao consultar o webhook.'; });
        }
        if (whVer) whVer.addEventListener('click', function () { wh('webhook_ver'); });
        if (whCfg) whCfg.addEventListener('click', function () {
            wh('webhook_configurar');
        });
        if (sel) sel.addEventListener('change', function () { parar(); area.hidden = true; msg.textContent = ''; });
        btn.addEventListener('click', function () {
            parar(); btn.disabled = true; msg.textContent = '⏳ Gerando QR code...';
            post('qrcode').then(function (d) {
                btn.disabled = false;
                if (d.conectado) { conectado(); return; }
                if (!d.ok) { msg.textContent = '❌ ' + (d.erro || 'Não deu pra gerar o QR code.'); return; }
                area.hidden = false;
                img.hidden = !d.qr; if (d.qr) img.src = d.qr;
                cod.hidden = !d.codigo; cod.textContent = d.codigo ? ('Código: ' + d.codigo) : '';
                msg.textContent = '📱 Escaneie agora: WhatsApp → Dispositivos conectados → Conectar um dispositivo. O QR vence em ~40s — se vencer, clique de novo.';
                tentativas = 0;
                timer = setInterval(function () { if (++tentativas > 45) { parar(); msg.textContent = 'QR expirou — clique em Conectar por QR code de novo.'; return; } status(true); }, 4000);
            }).catch(function (e) { console.error(e); btn.disabled = false; msg.textContent = '❌ Erro ao gerar o QR code.'; });
        });
    });
});
</script>

<div class="card">
    <h2>🟣 Evolution API (self-hosted) — Canal principal</h2>
    <p><small>09/10/2026, depois de 4 números seguidos banidos na mesma conta Z-API (um deles sem
       nenhuma automação rodando) — instância Evolution API própria, numa VPS dedicada, sem
       compartilhar infraestrutura com outras contas de terceiro. Mesmo risco estrutural de qualquer
       protocolo não-oficial (Baileys/WhatsApp Web, mesma categoria da Z-API — trocar de provedor
       nunca elimina esse risco), mas sem o risco adicional de infraestrutura compartilhada.</small></p>
    <p><small>⚠️ <strong>Nunca confirmado contra a instância real ainda</strong> — construído a partir
       da documentação pública, mesma ressalva "a validar em produção" de todo provedor novo deste
       projeto. Teste a conexão antes de ativar como canal principal.</small></p>

    <p>
        Conexão da instância (compra):
<?= badgeConexaoEvolution($configuradoEvolution, 'principal') ?>
    </p>
<?= blocoQrEvolution('principal', $configuradoEvolution) ?>

    <form method="post" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_evolution">
        <?php foreach ($camposEvolution as $chave => $label): ?>
            <label for="<?= e($chave) ?>"><?= e($label) ?></label>
            <input type="<?= $chave === 'evolution_api_key' ? 'password' : 'text' ?>" id="<?= e($chave) ?>" name="<?= e($chave) ?>"
                   value="<?= e($valoresEvolution[$chave]) ?>" autocomplete="off" placeholder="<?= $valoresEvolution[$chave] ? '••••••••' : 'não configurado' ?>">
        <?php endforeach; ?>
        <label style="display:flex;align-items:center;gap:8px;font-weight:normal">
            <input type="checkbox" name="evolution_ignorar_ssl" value="1" <?= $evolutionIgnorarSslAtual ? 'checked' : '' ?>>
            ⚠️ Ignorar verificação de certificado SSL (só pra VPS própria ainda sem domínio/certificado
            válido — autoassinado — nunca marcar se a URL base não for a sua própria VPS)
        </label>
        <button type="submit">Salvar configurações</button>
    </form>

    <hr>
    <p><small>URL do webhook — cola na configuração de webhook da instância (evento
       <code>MESSAGES_UPSERT</code>, modo simples, nunca "Webhook By Events"):</small></p>
    <p><code style="word-break:break-all"><?= e($urlWebhookEvolution) ?></code></p>

    <hr>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="testar_evolution">
        <button type="submit" <?= $configuradoEvolution ? '' : 'disabled' ?>>Testar conexão</button>
        <?php if (!$configuradoEvolution): ?>
            <p><small>Preencha e salve a URL/instância/API key acima antes de testar.</small></p>
        <?php endif; ?>
    </form>

    <?php $podeListarInstancias = $valoresEvolution['evolution_base_url'] && $valoresEvolution['evolution_api_key']; ?>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="listar_instancias_evolution">
        <button type="submit" <?= $podeListarInstancias ? '' : 'disabled' ?>>🔎 Listar instâncias (diagnóstico)</button>
        <p><small>Pergunta direto pro servidor quais instâncias existem de verdade
           (<code>GET /instance/fetchInstances</code>) — use se "Nome da instância" estiver
           errado e o teste de conexão disser "instance does not exist". Só precisa de
           URL base + API key, não do nome da instância.</small></p>
    </form>
</div>

<div class="card">
    <h2>📝 Formulário de vendas (anúncio → formulário → WhatsApp)</h2>
    <p><small>Página pública onde o cliente preenche nome, carro/moto, uso, entrada e parcela. Quem tem a
       <strong>entrada mínima</strong> (moto R$ 5 mil · passeio/trabalho R$ 10 mil · aplicativo R$ 14 mil · utilitário R$ 20 mil) entra no CRM
       já qualificado (igual ao lead da IA), o vendedor é avisado e o cliente ganha o botão do WhatsApp. Quem não tem
       vira "sem perfil" e nunca chega no vendedor.</small></p>
    <p><strong>Link pro anúncio:</strong><br>
       <code style="word-break:break-all"><?= e(vendaFormularioUrl(['utm_source' => 'meta', 'utm_campaign' => 'NOME_DA_CAMPANHA'])) ?></code><br>
       <small>Troque <code>NOME_DA_CAMPANHA</code> pelo nome da campanha — aparece em "Origem dos leads".</small></p>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_formulario_vendas">
        <p style="margin:0 0 6px">Instância de vendas: <?= badgeConexaoEvolution(evolutionConfiguredVendas(), 'vendas') ?></p>
        <label>Número do WhatsApp de vendas (o botão final abre esse número)</label>
        <input type="tel" inputmode="tel" name="vendas_whatsapp_numero" value="<?= e((string)getConfig('vendas_whatsapp_numero')) ?>" placeholder="5511999999999">
        <label>ID do Pixel da Meta <small>(opcional — marca "Lead" só pra quem tem entrada mínima)</small></label>
        <input type="text" inputmode="numeric" name="meta_pixel_id" value="<?= e((string)getConfig('meta_pixel_id')) ?>" placeholder="ex: 123456789012345">
        <label style="display:flex;gap:8px;align-items:center;margin-top:10px">
            <input type="checkbox" name="vendas_formulario_obrigatorio" value="1" style="width:auto" <?= vendaFormularioObrigatorio() ? 'checked' : '' ?>>
            Só atender no WhatsApp quem passou pelo formulário — quem chamar direto recebe 1 mensagem com o link (a IA não conversa)
        </label>
        <button type="submit">Salvar formulário de vendas</button>
    </form>
</div>

<div class="card" id="followup-vendas">
    <h2>📣 Follow-up dos leads de vendas sem resposta</h2>
    <p><small>Manda o link do formulário pra quem escreveu no WhatsApp de vendas e ficou sem resposta (inclusive quem
       chegou com a instância desconectada e nunca entrou no CRM). Nunca manda pra quem pediu SAIR, quem já está em
       negociação, quem já recebeu, ou conversa em que a última mensagem foi nossa. Devagar pra não queimar o número:
       1 mensagem a cada ~5 min, seg–sáb das 10h às 18h, até <?= VENDAS_FU_MAX_DIA ?> por dia. Para sozinho quando a lista acaba
       ou se der 3 falhas seguidas.</small></p>
    <?php $fuAtivo = vendasFollowupAtivo(); ?>
    <p>
        Status: <?= $fuAtivo ? '<span class="badge badge-ok">▶️ Enviando</span>' : '<span class="badge">⏸️ Parado</span>' ?>
        · enviados hoje: <strong><?= vendasFollowupEnviadosHoje() ?></strong>
        · total já enviados: <strong><?= vendasFollowupTotalEnviados() ?></strong>
        <?php if (!vendasFollowupDentroHorario()): ?> · <small>agora está fora do horário de envio</small><?php endif; ?>
    </p>
    <?php $cronVisto = (string)getConfig('vendas_followup_cron_visto'); ?>
    <p><small>
        <?php if ($cronVisto === ''): ?>
            ℹ️ O agendamento da VPS não rodou ainda — sem problema: com o sistema aberto em qualquer tela, o envio sai sozinho mesmo assim.
        <?php else: $minCron = (int)floor((time() - strtotime($cronVisto)) / 60); ?>
            <?= $minCron <= 10 ? '✅' : 'ℹ️' ?> Agendamento da VPS visto há <?= $minCron ?> min (<?= e(date('d/m H:i', strtotime($cronVisto))) ?>)<?= $minCron > 10 ? ' — o envio continua saindo sozinho enquanto o sistema estiver aberto em qualquer tela' : '' ?>
        <?php endif; ?>
    </small></p>
    <?php if (getConfig('vendas_followup_ultimo_log')): ?>
        <p><small>Última rodada: <?= e((string)getConfig('vendas_followup_ultimo_log')) ?></small></p>
    <?php endif; ?>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
        <form method="post" style="margin:0"><?= csrfField() ?><input type="hidden" name="acao" value="simular_followup_vendas">
            <button type="submit" class="btn-secundario" style="width:auto;margin:0">🔎 Simular (ver quem receberia)</button></form>
        <?php if ($fuAtivo): ?>
            <form method="post" style="margin:0"><?= csrfField() ?><input type="hidden" name="acao" value="pausar_followup_vendas">
                <button type="submit" class="perigo" style="width:auto;margin:0">⏸️ Pausar</button></form>
            <form method="post" style="margin:0"><?= csrfField() ?><input type="hidden" name="acao" value="enviar_agora_followup_vendas">
                <button type="submit" class="btn-secundario" style="width:auto;margin:0">📤 Enviar 1 agora</button></form>
        <?php else: ?>
            <form method="post" style="margin:0" onsubmit="return confirmarAcao(this, 'Começar a mandar o link do formulário pros leads sem resposta? Sai 1 mensagem a cada ~5 min, só em horário comercial, pela instância de vendas.');">
                <?= csrfField() ?><input type="hidden" name="acao" value="iniciar_followup_vendas">
                <button type="submit" style="width:auto;margin:0">▶️ Iniciar envio</button></form>
        <?php endif; ?>
    </div>
    <?php if (!empty($simulacaoFollowup)): $sf = $simulacaoFollowup; ?>
        <div style="margin-top:12px">
            <?php if ($sf['erro']): ?><div class="alerta-erro"><?= e($sf['erro']) ?></div><?php endif; ?>
            <p><small>
                <?= $sf['conversas'] !== null ? 'Conversas lidas na instância de vendas: <strong>' . (int)$sf['conversas'] . '</strong> · ' : '' ?>
                Vão receber: <strong><?= count($sf['fila']) ?></strong> ·
                ficaram de fora — já receberam <?= $sf['pulados']['ja_recebeu'] ?>, pediram SAIR <?= $sf['pulados']['pediu_sair'] ?>,
                negociação já andando <?= $sf['pulados']['negociacao_andando'] ?>, já respondidos <?= $sf['pulados']['ja_respondido'] ?>,
                funcionários <?= $sf['pulados']['funcionario'] ?>.
            </small></p>
            <?php if ($sf['fila']): ?>
                <details><summary style="cursor:pointer">Ver a lista (<?= count($sf['fila']) ?>)</summary>
                    <table class="sem-cards" style="font-size:12.5px">
                        <thead><tr><th>Telefone</th><th>Nome</th><th>De onde</th></tr></thead>
                        <tbody>
                        <?php foreach ($sf['fila'] as $telF => $cF): ?>
                            <tr><td><?= e($telF) ?></td><td><?= e($cF['nome'] ?: '—') ?></td><td><?= e($cF['origem']) ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </details>
            <?php endif; ?>
            <?php if ($sf['exemplo']): ?>
                <details style="margin-top:6px"><summary style="cursor:pointer;font-size:12px">Dado técnico (exemplo de conversa lida)</summary>
                    <code style="font-size:11px;word-break:break-all"><?= e($sf['exemplo']) ?></code></details>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <h2>🟣 Evolution API (self-hosted) — Vendas</h2>
    <p><small>12/10/2026, "adcona evlotion instancias adccionas vendas e financeiro" — mesmo servidor
       self-hosted da instância principal acima (mesma <strong>URL base</strong>, lida do card principal),
       só com um nome de instância + API key PRÓPRIOS (número dedicado de vendas pareado separadamente
       no mesmo servidor).</small></p>

    <p>
        Conexão da instância (vendas):
<?= badgeConexaoEvolution($configuradoEvolutionVendas, 'vendas') ?>
        <?php if (!$valoresEvolution['evolution_base_url']): ?>
            <br><small>Preencha e salve a "URL base" no card da instância principal primeiro.</small>
        <?php endif; ?>
    </p>
<?= blocoQrEvolution('vendas', $configuradoEvolutionVendas) ?>

    <form method="post" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_evolution_vendas">
        <?php foreach ($camposEvolutionVendas as $chave => $label): ?>
            <label for="<?= e($chave) ?>"><?= e($label) ?></label>
            <input type="<?= str_ends_with($chave, '_api_key') ? 'password' : 'text' ?>" id="<?= e($chave) ?>" name="<?= e($chave) ?>"
                   value="<?= e($valoresEvolutionVendas[$chave]) ?>" autocomplete="off" placeholder="<?= $valoresEvolutionVendas[$chave] ? '••••••••' : 'não configurado' ?>">
        <?php endforeach; ?>
        <button type="submit">Salvar configurações</button>
    </form>

    <hr>
    <p><small>Webhook — mesma URL do card principal acima (a Evolution identifica a instância pelo
       próprio nome dentro do payload, nunca precisa de uma 2ª URL cadastrada no servidor).</small></p>

    <hr>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="testar_evolution_vendas">
        <button type="submit" <?= $configuradoEvolutionVendas ? '' : 'disabled' ?>>Testar conexão</button>
        <?php if (!$configuradoEvolutionVendas): ?>
            <p><small>Preencha e salve o nome da instância/API key acima (e a URL base no card
               principal) antes de testar.</small></p>
        <?php endif; ?>
    </form>
</div>

<div class="card">
    <h2>🟣 Evolution API (self-hosted) — Ouvidoria</h2>
    <p><small>Número dedicado da ouvidoria — mesma URL base da instância principal, nome de instância + API key
       PRÓPRIOS. Só responde quem escreve (nunca inicia conversa). A IA identifica o assunto (pagamento, multa,
       contrato, distrato) e responde com o texto padrão; atendimento seg–sex 10h–19h. As mensagens aparecem só em
       <a href="/admin/ouvidoria_inbox.php">Ouvidoria</a> (super admin).</small></p>
    <p>
        Conexão da instância (ouvidoria):
<?= badgeConexaoEvolution($configuradoEvolutionOuvidoria, 'ouvidoria') ?>
        <?php if (!$valoresEvolution['evolution_base_url']): ?>
            <br><small>Preencha e salve a "URL base" no card da instância principal primeiro.</small>
        <?php endif; ?>
    </p>
<?= blocoQrEvolution('ouvidoria', $configuradoEvolutionOuvidoria) ?>
    <form method="post" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_evolution_ouvidoria">
        <?php foreach ($camposEvolutionOuvidoria as $chave => $label): ?>
            <label for="<?= e($chave) ?>"><?= e($label) ?></label>
            <input type="<?= str_ends_with($chave, '_api_key') ? 'password' : 'text' ?>" id="<?= e($chave) ?>" name="<?= e($chave) ?>"
                   value="<?= e($valoresEvolutionOuvidoria[$chave]) ?>" autocomplete="off" placeholder="<?= str_ends_with($chave, '_api_key') && $valoresEvolutionOuvidoria[$chave] ? '••••••••' : 'não configurado' ?>">
        <?php endforeach; ?>
        <button type="submit">Salvar configurações</button>
    </form>
    <hr>
    <p><small>Webhook — mesma URL dos cards acima (evento MESSAGES_UPSERT).</small></p>
    <hr>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="testar_evolution_ouvidoria">
        <button type="submit" <?= $configuradoEvolutionOuvidoria ? '' : 'disabled' ?>>Testar conexão</button>
    </form>
</div>

<?php if ($mostrarDesativados || evolutionConfiguredFinanceiro()): // Evolution financeiro ainda não configurada: fica oculta ?>
<div class="card">
    <h2>🟣 Evolution API (self-hosted) — Financeiro</h2>
    <p><small>Mesmo padrão do card de vendas acima — mesma URL base da instância principal, nome de
       instância + API key PRÓPRIOS do número dedicado de cobrança.</small></p>

    <p>
        Conexão da instância (financeiro):
<?= badgeConexaoEvolution($configuradoEvolutionFinanceiro, 'financeiro') ?>
        <?php if (!$valoresEvolution['evolution_base_url']): ?>
            <br><small>Preencha e salve a "URL base" no card da instância principal primeiro.</small>
        <?php endif; ?>
    </p>
<?= blocoQrEvolution('financeiro', $configuradoEvolutionFinanceiro) ?>

    <form method="post" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_evolution_financeiro">
        <?php foreach ($camposEvolutionFinanceiro as $chave => $label): ?>
            <label for="<?= e($chave) ?>"><?= e($label) ?></label>
            <input type="<?= str_ends_with($chave, '_api_key') ? 'password' : 'text' ?>" id="<?= e($chave) ?>" name="<?= e($chave) ?>"
                   value="<?= e($valoresEvolutionFinanceiro[$chave]) ?>" autocomplete="off" placeholder="<?= $valoresEvolutionFinanceiro[$chave] ? '••••••••' : 'não configurado' ?>">
        <?php endforeach; ?>
        <button type="submit">Salvar configurações</button>
    </form>

    <hr>
    <p><small>Webhook — mesma URL dos cards acima.</small></p>

    <hr>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="testar_evolution_financeiro">
        <button type="submit" <?= $configuradoEvolutionFinanceiro ? '' : 'disabled' ?>>Testar conexão</button>
        <?php if (!$configuradoEvolutionFinanceiro): ?>
            <p><small>Preencha e salve o nome da instância/API key acima (e a URL base no card
               principal) antes de testar.</small></p>
        <?php endif; ?>
    </form>
</div>
<?php endif; ?>

<?php if ($mostrarDesativados): // chave liga/desliga Z-API+Meta só aparece em "Mostrar integrações desativadas" ?>
<div class="card">
    <h2>🔌 Desativar Z-API e Meta oficial (definitivo)</h2>
    <p><small>12/10/2026, "vamos desativar definitivo zpi... coloca evoltion como padrão para todas
       notificações do sistema... desabilitar meta zpi" — depois do histórico real de banimento
       (4 números Z-API seguidos banidos na mesma conta, um deles sem nenhuma automação rodando, e a
       própria conta WhatsApp Business oficial da Meta já tinha sido desabilitada permanentemente antes
       disso, ver CLAUDE.md).</small></p>
    <p><small>Com esta chave <strong>ligada</strong> (padrão desde esta mudança, mesmo sem salvar nada
       aqui — nunca precisa de ação extra pra ficar seguro), Z-API e Meta oficial NUNCA são tentados em
       NENHUM canal (principal, vendas, financeiro, notificação interna, busca de foto/nome de contato)
       — só a Evolution API. Credenciais salvas nos cards acima/abaixo continuam guardadas, nunca
       apagadas — reversível a qualquer momento desmarcando o checkbox.</small></p>

    <p>
        Estado atual:
        <span class="badge <?= $zapiMetaDesativadoAtual ? 'badge-ok' : 'badge-atraso' ?>">
            <?= $zapiMetaDesativadoAtual ? '🔌 Z-API e Meta oficial desativados' : '⚠️ Z-API/Meta ainda habilitados como fallback' ?>
        </span>
    </p>

    <form method="post" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_whatsapp_zapi_meta_desativado">
        <label style="display:flex;align-items:center;gap:8px;font-weight:normal">
            <input type="checkbox" name="whatsapp_zapi_meta_desativado" <?= $zapiMetaDesativadoAtual ? 'checked' : '' ?>>
            Manter Z-API e Meta oficial desativados (recomendado)
        </label>
        <button type="submit">Salvar</button>
    </form>
</div>
<?php endif; ?>

<?php if (!$esconderZapiMeta): ?>
<div class="card">
    <h2>🟢 WhatsApp Cloud API (Meta oficial)</h2>
    <?php if ($zapiMetaDesativadoAtual): ?>
        <p><span class="badge badge-atraso">🔌 Desativada</span> <small>— kill switch ligado (card
           "Desativar Z-API e Meta oficial" acima), Evolution é o único canal usado agora; credenciais
           ficam guardadas aqui, nunca apagadas.</small></p>
    <?php endif; ?>
    <p><small>25/09/2026, depois dos dois números Z-API (principal e fallback) serem bloqueados de novo —
       migração do canal PRINCIPAL de entrada de lead pra API oficial da Meta, que não sofre banimento por
       padrão de mensagem do jeito que a Z-API (protocolo não oficial) sofre.</small></p>
    <p><small>⚠️ <strong>Fase 1</strong>: só texto, só o canal principal (compra/qualificação de lead) —
       vendas/financeiro continuam na Z-API normal. Fora da <strong>janela de 24h</strong> desde a última
       mensagem do cliente, só é permitido mandar modelo pré-aprovado pelo Meta (não implementado ainda) —
       mensagem de texto livre continua funcionando normal dentro da janela, que é o caso da qualificação por
       IA.</small></p>

    <p>
        Status API oficial:
        <span class="badge <?= $configuradoOficial ? 'badge-ok' : 'badge-atraso' ?>">
            <?= $configuradoOficial ? '✅ credenciais preenchidas' : '⏳ ainda não configurado' ?>
        </span>
    </p>

    <form method="post" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_whatsapp_oficial">
        <?php foreach ($camposWhatsappOficial as $chave => $label): ?>
            <label for="<?= e($chave) ?>"><?= e($label) ?></label>
            <input type="<?= $chave === 'whatsapp_oficial_verify_token' ? 'text' : 'password' ?>" id="<?= e($chave) ?>" name="<?= e($chave) ?>"
                   value="<?= e($valoresOficial[$chave]) ?>" autocomplete="off" placeholder="<?= $valoresOficial[$chave] ? '••••••••' : 'não configurado' ?>">
        <?php endforeach; ?>
        <button type="submit">Salvar configurações</button>
    </form>

    <hr>
    <p><small>URL do webhook — cola no painel do Meta (App → WhatsApp → Configuration → Webhook), junto com o
       Verify Token salvo acima:</small></p>
    <p><code style="word-break:break-all"><?= e($urlWebhookOficial) ?></code></p>

    <hr>
    <p><small>Teste só de LEITURA (confirma o número verificado, nunca gasta nada nem manda mensagem).</small></p>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="testar_whatsapp_oficial">
        <button type="submit" <?= $configuradoOficial ? '' : 'disabled' ?>>Testar conexão</button>
        <?php if (!$configuradoOficial): ?>
            <p><small>Preencha e salve o Phone Number ID e o token acima antes de testar.</small></p>
        <?php endif; ?>
    </form>

    <hr>
    <p><small><strong>Canal que o funil de compra usa pra mandar/receber mensagem agora</strong> — só muda
       depois de testar a conexão com sucesso (Evolution acima, ou Meta neste card); nunca troca
       sozinho.
       <?php if ($zapiMetaDesativadoAtual): ?>
           <br>⚠️ Com o kill switch ligado (card "Desativar Z-API e Meta oficial"), a Evolution assume o
           canal principal automaticamente mesmo que o rádio abaixo continue em "Z-API" — nunca deixa o
           sistema sem canal nenhum só por causa deste rádio específico.
       <?php endif; ?></small></p>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_provider_principal">
        <label>
            <input type="radio" name="whatsapp_provider_principal" value="zapi" <?= $providerPrincipalAtual === 'zapi' ? 'checked' : '' ?>>
            Z-API (padrão de sempre)
        </label>
        <label>
            <input type="radio" name="whatsapp_provider_principal" value="oficial" <?= $providerPrincipalAtual === 'oficial' ? 'checked' : '' ?> <?= $configuradoOficial ? '' : 'disabled' ?>>
            API oficial (Meta) — canal principal
        </label>
        <label>
            <input type="radio" name="whatsapp_provider_principal" value="evolution" <?= $providerPrincipalAtual === 'evolution' ? 'checked' : '' ?> <?= $configuradoEvolution ? '' : 'disabled' ?>>
            Evolution API (self-hosted) — canal principal
        </label>
        <button type="submit">Salvar</button>
    </form>
</div>

<div class="card">
    <h2>🛒 WhatsApp Cloud API (Meta oficial) — Vendas</h2>
    <p><small>30/09/2026 — a Meta só libera <strong>1 número extra</strong> além do principal no app aprovado
       (achado real, "meta só permite mais um numero no aplicativo aprovado"), então só vendas ganha canal Meta
       oficial dedicado (comprador de revenda entrando pelo WhatsApp tem o mesmo risco de banimento do canal
       principal). Financeiro segue só na instância Z-API dedicada (card acima), com fallback pro Meta
       PRINCIPAL quando falha.</small></p>
    <p><small>Compartilha a <strong>mesma URL de webhook e o mesmo Verify Token</strong> do card principal acima —
       a Meta não separa isso por número, só o Phone Number ID dentro do payload diferencia de qual número veio
       (o sistema descobre sozinho). Nunca precisa cadastrar uma 2ª URL no painel do Meta, só adicionar este
       número ao MESMO App/webhook já configurado.</small></p>

    <p>
        Status API oficial (vendas):
        <span class="badge <?= $configuradoOficialVendas ? 'badge-ok' : 'badge-atraso' ?>">
            <?= $configuradoOficialVendas ? '✅ credenciais preenchidas' : '⏳ ainda não configurado' ?>
        </span>
    </p>

    <form method="post" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_whatsapp_oficial_vendas">
        <?php foreach ($camposWhatsappOficialVendas as $chave => $label): ?>
            <label for="<?= e($chave) ?>"><?= e($label) ?></label>
            <input type="password" id="<?= e($chave) ?>" name="<?= e($chave) ?>"
                   value="<?= e($valoresOficialVendas[$chave]) ?>" autocomplete="off" placeholder="<?= $valoresOficialVendas[$chave] ? '••••••••' : 'não configurado' ?>">
        <?php endforeach; ?>
        <button type="submit">Salvar configurações</button>
    </form>

    <hr>
    <p><small>Teste só de LEITURA (confirma o número verificado, nunca gasta nada nem manda mensagem).</small></p>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="testar_whatsapp_oficial_vendas">
        <button type="submit" <?= $configuradoOficialVendas ? '' : 'disabled' ?>>Testar conexão</button>
        <?php if (!$configuradoOficialVendas): ?>
            <p><small>Preencha e salve o Phone Number ID e o token acima antes de testar.</small></p>
        <?php endif; ?>
    </form>

    <hr>
    <p><small><strong>Canal que o módulo de vendas usa pra mandar/receber mensagem agora</strong> — só muda
       depois de testar a conexão acima com sucesso; nunca troca sozinho. Enquanto estiver em Z-API, a Meta
       dedicada já salva acima serve de FALLBACK automático se a instância Z-API de vendas falhar/não estiver
       configurada — nenhuma das duas opções trava a outra.</small></p>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_provider_vendas">
        <label>
            <input type="radio" name="whatsapp_provider_vendas" value="zapi" <?= $providerVendasAtual === 'zapi' ? 'checked' : '' ?>>
            Z-API (padrão de sempre)
        </label>
        <label>
            <input type="radio" name="whatsapp_provider_vendas" value="oficial" <?= $providerVendasAtual === 'oficial' ? 'checked' : '' ?> <?= $configuradoOficialVendas ? '' : 'disabled' ?>>
            API oficial (Meta) — canal de vendas
        </label>
        <button type="submit">Salvar</button>
    </form>
</div>
<?php endif; ?>

<div class="card">
    <h3>📣 Meta Marketing API — Custo por Lead (CPL)</h3>
    <p><small>Puxa o gasto diário de cada anúncio (Marketing API) e cruza com os leads que entraram por clique de
       anúncio (<code>lead_origem_anuncio</code>, capturado automaticamente no webhook oficial — ver relatório em
       <a href="/admin/relatorio_cpl.php">📣 Custo por Lead</a>). Token PRECISA da permissão <code>ads_read</code>
       (Configurações do negócio → Usuários do sistema → gerar token), além dos escopos do WhatsApp já usados
       acima — pode ser o mesmo valor se o token já tiver os 2 escopos juntos.</small></p>

    <p>
        Status Meta Ads:
        <span class="badge <?= metaAdsConfigured() ? 'badge-ok' : 'badge-atraso' ?>">
            <?= metaAdsConfigured() ? '✅ configurado' : '⏳ ainda não configurado' ?>
        </span>
    </p>
    <?php if (getConfig('meta_ads_ultimo_erro')): ?>
        <p><span class="badge badge-atraso">⚠️ <?= e(getConfig('meta_ads_ultimo_erro')) ?></span>
           <small> — gravado pelo cron (cron/meta_insights.php); some sozinho na próxima vez que o teste ou o cron rodar com sucesso.</small></p>
    <?php endif; ?>

    <form method="post" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_meta_ads">
        <?php foreach ($camposMetaAds as $chave => $label): ?>
            <label for="<?= e($chave) ?>"><?= e($label) ?></label>
            <input type="password" id="<?= e($chave) ?>" name="<?= e($chave) ?>"
                   value="<?= e(getConfig($chave) ?: '') ?>" autocomplete="off" placeholder="<?= getConfig($chave) ? '••••••••' : 'não configurado' ?>">
        <?php endforeach; ?>
        <label for="meta_ad_accounts">Contas de anúncios (separadas por vírgula)</label>
        <input type="text" id="meta_ad_accounts" name="meta_ad_accounts" value="<?= e(getConfig('meta_ad_accounts') ?: '') ?>"
               placeholder="Ex: act_980951261213150, act_1020819143943433">
        <button type="submit">Salvar configurações</button>
    </form>

    <hr>
    <p><small>Teste só de LEITURA na 1ª conta configurada (confirma o nome/acesso, nunca gasta nada).</small></p>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="testar_meta_ads">
        <button type="submit" <?= metaAdsConfigured() ? '' : 'disabled' ?>>Testar conexão</button>
        <?php if (!metaAdsConfigured()): ?>
            <p><small>Preencha e salve o token e pelo menos 1 conta de anúncios acima antes de testar.</small></p>
        <?php endif; ?>
    </form>
</div>

<div class="card">
    <h3>🔔 Notificação de lead novo (WhatsApp)</h3>
    <p><small>Assim que um lead entra pelo WhatsApp (bloco 2), a instância principal manda um aviso automático
       pros números abaixo — além do sino sonoro que já aparece no admin pra quem estiver com a tela aberta
       (<code>admin/_notify.php</code>), isso alcança quem não está de olho no painel na hora.</small></p>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_notificacao_leads">
        <label>Números (com DDD, separados por vírgula)</label>
        <input type="text" name="notificacao_leads_whatsapp" value="<?= e(getConfig('notificacao_leads_whatsapp') ?: '') ?>" placeholder="Ex: 31999998888, 31988887777">
        <button type="submit">Salvar</button>
        <?php if (!getConfig('notificacao_leads_whatsapp')): ?>
            <p><small>Nenhum número configurado ainda — ninguém recebe aviso de lead novo por WhatsApp.</small></p>
        <?php endif; ?>
    </form>
</div>

<div class="card">
    <h2>🤖 IA de Qualificação (Gemini)</h2>
    <p><small>Resolve a pendência #3 do CLAUDE.md — mesmo provedor do JurídicoSaaS. Sem chave configurada, a IA
       simplesmente não responde (mensagem e oportunidade continuam sendo salvas normalmente).</small></p>

    <p>
        Status:
        <span class="badge <?= getConfig('gemini_api_key') ? 'badge-ok' : 'badge-atraso' ?>">
            <?= getConfig('gemini_api_key') ? '✅ chave configurada' : '⏳ ainda não configurado' ?>
        </span>
    </p>

    <form method="post" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_ia">
        <?php foreach ($camposIA as $chave => $label): ?>
            <label for="<?= e($chave) ?>"><?= e($label) ?></label>
            <input type="password" id="<?= e($chave) ?>" name="<?= e($chave) ?>"
                   value="<?= e(getConfig($chave) ?? '') ?>" autocomplete="off"
                   placeholder="<?= getConfig($chave) ? '••••••••' : 'não configurado' ?>">
        <?php endforeach; ?>
        <label>Modelo Gemini</label>
        <?php // 16/09/2026, achado real vendo admin/saude.php mostrando um
        // modelo já aposentado ("gemini-2.5-flash-lite") mesmo as chamadas
        // reais usando o certo por baixo (geminiModeloValido() remapeia na
        // hora da chamada, mas nunca reescreve o valor salvo) — mostra aqui
        // o valor JÁ remapeado, pra não exibir um modelo que nem responde
        // mais; salvar sem mexer nesse campo já corrige o valor salvo. ?>
        <input type="text" name="gemini_model" value="<?= e(geminiModeloValido(getConfig('gemini_model') ?: '')) ?>">
        <small>Padrão é o mais barato da família (flash-lite) — volume de leads é baixo, não precisa de um modelo mais caro. Se um dia trocar, o gemini-3.6-flash (mais caro e mais capaz) entra como fallback automático se o configurado falhar.</small>
        <label>Modelo OpenAI (fallback)</label>
        <input type="text" name="openai_model" value="<?= e(getConfig('openai_model') ?: 'gpt-4o-mini') ?>">
        <small>Só entra em cena se o Gemini falhar ou não estiver configurado — gpt-4o-mini já é o nível mais barato da OpenAI pra esse uso.</small>
        <button type="submit">Salvar</button>
    </form>

    <form method="post" style="margin-top:12px">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="testar_ia">
        <button type="submit" <?= getConfig('gemini_api_key') ? '' : 'disabled' ?>>Testar conexão</button>
    </form>

    <?php
    // 06/10/2026, "se quisermos voltar modelo 1 qualificação ia modelo 2
    // qualificação hibrido posso selecionar em configurações seria
    // interessante experimentar" — modelo 1 (livre, sempre foi assim) x
    // modelo 2 (híbrido: menu fixo nas 3 primeiras perguntas, reduz texto
    // variado da IA saindo logo no início de toda conversa, hand-off pra
    // IA livre a partir da 4ª troca — ver includes/ia_qualificacao.php::
    // iaHibridoProcessarTurno()). Só o funil de COMPRA.
    $modeloQualificacaoAtual = iaQualificacaoModeloAtivo();
    ?>
    <hr style="margin:16px 0;border:none;border-top:1px solid var(--borda)">
    <h3 style="margin:0 0 6px">🔢 Modelo de qualificação (bloco 3, só funil de compra)</h3>
    <p><small>"Livre" é como sempre funcionou — a IA conduz a conversa inteira do zero. "Híbrido" manda as 3
       primeiras perguntas como menu fixo (texto pronto, nunca gerado pela IA) — reduz o volume de texto variado
       saindo logo na entrada de toda conversa — e a partir da 4ª troca entrega pra IA livre normalmente. Quem
       responder texto livre em vez do número do menu cai direto na IA livre também, nunca trava.</small></p>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_ia_qualificacao_modelo">
        <label>
            <input type="radio" name="ia_qualificacao_modelo" value="livre" <?= $modeloQualificacaoAtual === 'livre' ? 'checked' : '' ?>>
            Modelo 1 — Livre (IA desde o início, padrão de sempre)
        </label>
        <label>
            <input type="radio" name="ia_qualificacao_modelo" value="hibrido" <?= $modeloQualificacaoAtual === 'hibrido' ? 'checked' : '' ?>>
            Modelo 2 — Híbrido (menu fixo nas 3 primeiras perguntas + IA livre depois)
        </label>
        <button type="submit">Salvar</button>
    </form>
</div>

<?php $drive = new GoogleDrive(); ?>
<div class="card">
    <h2>📁 Google Drive</h2>
    <p><small>Mesmo padrão do JurídicoSaaS — pasta "Fastcar" com uma subpasta por cliente, onde ficam os documentos
       enviados (CNH, comprovante de endereço, contrato de financiamento, contratos assinados). A credencial é um
       JSON de service account do Google Cloud, salva em <code>config/google_drive_credentials.json</code> (pasta
       protegida por .htaccess, `chmod 600`) — a MESMA credencial usada pro e-mail transacional
       (Configurações → E-mail). Upload direto por aqui desde 15/09/2026 (antes só dava pra dropar manualmente por
       FTP/SSH); continua restrito ao super_admin, como toda essa tela.</small></p>
    <p>
        Status:
        <span class="badge <?= $drive->hasCredentials() ? 'badge-ok' : 'badge-atraso' ?>">
            <?= $drive->hasCredentials() ? '✅ credencial encontrada' : '⏳ arquivo não encontrado' ?>
        </span>
    </p>
    <?php if ($drive->hasCredentials()): ?>
        <p><small>E-mail da service account: <code><?= e($drive->getCredentialEmail()) ?></code></small></p>
        <p><small>Pasta raiz no Drive: <code><?= e(getConfig('drive_folder_id') ?: '(criada automaticamente no 1º upload)') ?></code></small></p>
    <?php endif; ?>
    <form method="post" enctype="multipart/form-data" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_credencial_google">
        <label>Arquivo JSON da service account (<?= $drive->hasCredentials() ? 'substituir' : 'enviar' ?>)</label>
        <input type="file" name="credencial_google" accept="application/json,.json" required>
        <button type="submit">Enviar credencial</button>
    </form>
    <form method="post" style="margin-top:12px">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="testar_drive">
        <button type="submit" <?= $drive->hasCredentials() ? '' : 'disabled' ?>>Testar conexão</button>
    </form>
</div>

<div class="card">
    <h2>✍️ ZapSign (assinatura eletrônica)</h2>
    <p><small>Substituiu a Assinafy em 13/09/2026 — o contrato de compra gerado em cada oportunidade é enviado por
       aqui pra assinatura eletrônica do vendedor. Token fica em Configurações → Integrações → ZAPSIGN API dentro da
       própria conta ZapSign.</small></p>
    <p>
        Status:
        <span class="badge <?= getConfig('zapsign_api_token') ? 'badge-ok' : 'badge-atraso' ?>">
            <?= getConfig('zapsign_api_token') ? '✅ configurado' : '⏳ ainda não configurado' ?>
        </span>
    </p>
    <form method="post" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_zapsign">
        <?php foreach ($camposZapsign as $chave => $label): ?>
            <label for="<?= e($chave) ?>"><?= e($label) ?></label>
            <input type="password" id="<?= e($chave) ?>" name="<?= e($chave) ?>"
                   value="<?= e(getConfig($chave) ?? '') ?>" autocomplete="off"
                   placeholder="<?= getConfig($chave) ? '••••••••' : 'não configurado' ?>">
        <?php endforeach; ?>
        <button type="submit">Salvar</button>
    </form>
    <?php if (getConfig('zapsign_api_token')): ?>
    <p style="margin-top:1rem">
        <a href="/admin/zapsign_importar.php" class="btn" style="width:auto">📥 Importar contratos antigos da ZapSign</a>
        — puxa documentos já existentes na conta (ex: do CRM anterior) e ajuda a cadastrar como veículo da frota.
    </p>
    <?php endif; ?>
</div>

<div class="card">
    <h2>🚗 FIPE — busca por placa (PlacaFIPE)</h2>
    <p><small>Adicionado 15/09/2026 — busca de valor FIPE pela placa do veículo (api.placafipe.com.br), usada em
       <code>admin/oportunidade.php</code> pra preencher o valor FIPE de referência automaticamente. Separada da
       validação de marca "sozinha" (BrasilAPI, sem token) que já funciona mesmo sem nada configurado aqui. Token
       gerado em <code>placafipe.com.br</code>.</small></p>
    <p>
        Status:
        <span class="badge <?= getConfig('placafipe_token') ? 'badge-ok' : 'badge-atraso' ?>">
            <?= getConfig('placafipe_token') ? '✅ configurado' : '⏳ ainda não configurado' ?>
        </span>
    </p>
    <form method="post" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_fipe">
        <?php foreach ($camposFipe as $chave => $label): ?>
            <label for="<?= e($chave) ?>"><?= e($label) ?></label>
            <input type="password" id="<?= e($chave) ?>" name="<?= e($chave) ?>"
                   value="<?= e(getConfig($chave) ?? '') ?>" autocomplete="off"
                   placeholder="<?= getConfig($chave) ? '••••••••' : 'não configurado' ?>">
        <?php endforeach; ?>
        <button type="submit">Salvar</button>
    </form>
    <form method="post" style="margin-top:12px">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="testar_fipe">
        <label>Placa real pra testar (consome 1 requisição do plano)</label>
        <input type="text" name="placa_teste" placeholder="ABC1D23" style="text-transform:uppercase;max-width:180px">
        <button type="submit" <?= getConfig('placafipe_token') ? '' : 'disabled' ?>>Testar conexão</button>
    </form>
</div>

<?php if (!$esconderZapcar): ?>
<div class="card">
    <h2>🚓 ZapCar — consulta veicular por placa</h2>
    <p><small>Adicionado 22/09/2026 — proprietário, restrições, gravame e leilão pela placa oficial
       (api.zapcarconsulta.com.br), usada no card "🔎 Consulta veicular (ZapCar)" em
       <code>admin/oportunidade.php</code>. Cada consulta é paga (conforme o tipo escolhido abaixo) e desconta
       do saldo da conta ZapCar. Chave gerada no Portal do Cliente ZapCar → API → Chaves.</small></p>
    <p>
        Status:
        <?php if (zapcarDesativadoManualmente()): ?>
            <span class="badge badge-aviso">⏸️ desativado temporariamente</span>
        <?php elseif (getConfig('zapcar_api_key')): ?>
            <span class="badge badge-ok">✅ ativo</span>
        <?php else: ?>
            <span class="badge badge-atraso">⏳ ainda não configurado</span>
        <?php endif; ?>
    </p>
    <form method="post" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_zapcar">
        <?php foreach ($camposZapcar as $chave => $label): ?>
            <label for="<?= e($chave) ?>"><?= e($label) ?></label>
            <input type="password" id="<?= e($chave) ?>" name="<?= e($chave) ?>"
                   value="<?= e(getConfig($chave) ?? '') ?>" autocomplete="off"
                   placeholder="<?= getConfig($chave) ? '••••••••' : 'não configurado' ?>">
        <?php endforeach; ?>
        <label style="display:flex;align-items:center;gap:8px;margin-top:10px">
            <input type="checkbox" name="zapcar_desativado" value="1" style="width:auto"
                   <?= zapcarDesativadoManualmente() ? 'checked' : '' ?>>
            ⏸️ Desativado temporariamente (dados divergentes vindo da ZapCar — reative quando confirmarem a correção)
        </label>
        <label for="zapcar_servico_slug">Tipo de consulta</label>
        <?php if ($zapcarListaServicos): ?>
            <select id="zapcar_servico_slug" name="zapcar_servico_slug">
                <?php foreach ($zapcarListaServicos as $s):
                    if (!is_array($s)) continue;
                    $slug = (string)($s['slug'] ?? $s['servico'] ?? '');
                    if ($slug === '') continue;
                    $nome = (string)($s['nome'] ?? $s['descricao'] ?? $slug);
                    $preco = isset($s['preco']) ? number_format((float)$s['preco'], 2, ',', '.') : null;
                ?>
                    <option value="<?= e($slug) ?>" <?= zapcarServicoAtivo() === $slug ? 'selected' : '' ?>>
                        <?= e($nome) ?><?= $preco !== null ? ' — R$ ' . e($preco) : '' ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <small style="color:var(--texto-fraco)">Lido ao vivo do catálogo da ZapCar (GET /v1/servicos) — preço sempre o vigente na conta.</small>
        <?php else: ?>
            <input type="text" id="zapcar_servico_slug" name="zapcar_servico_slug"
                   value="<?= e(zapcarServicoAtivo()) ?>" placeholder="consulta-veicular">
            <small style="color:var(--texto-fraco)">Catálogo ainda não carregado (salve a chave acima e recarregue a página) — digite o slug do serviço manualmente por enquanto, ex: <code>consulta-veicular</code>.</small>
        <?php endif; ?>
        <button type="submit">Salvar</button>
    </form>
    <form method="post" style="margin-top:12px">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="testar_zapcar">
        <button type="submit" <?= getConfig('zapcar_api_key') ? '' : 'disabled' ?>>Testar conexão</button>
        <small style="color:var(--texto-fraco)">Só lê o catálogo e o saldo — não gasta nada.</small>
    </form>
</div>
<?php endif; ?>

<div class="card">
    <h2>🔄 Asaas</h2>
    <p><small>Adicionado 17/09/2026 — cobrança de cliente de venda parcelada (entrada + parcelas), já em uso de
       verdade no Asaas; importa/sincroniza clientes e cobranças pro financeiro do Fastcar
       (<code>admin/financeiro-asaas.php</code>). Nunca confirmado ainda contra uma conta/credencial real — ver
       CLAUDE.md.</small></p>
    <p>
        Status:
        <span class="badge <?= getConfig('asaas_api_key') ? 'badge-ok' : 'badge-atraso' ?>">
            <?= getConfig('asaas_api_key') ? '✅ configurado' : '⏳ ainda não configurado' ?>
        </span>
    </p>
    <form method="post" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_asaas">
        <label for="asaas_ambiente">Ambiente</label>
        <select id="asaas_ambiente" name="asaas_ambiente">
            <option value="sandbox" <?= getConfig('asaas_ambiente') !== 'producao' ? 'selected' : '' ?>>Sandbox (teste)</option>
            <option value="producao" <?= getConfig('asaas_ambiente') === 'producao' ? 'selected' : '' ?>>Produção</option>
        </select>
        <?php foreach ($camposAsaas as $chave => $label): ?>
            <label for="<?= e($chave) ?>"><?= e($label) ?></label>
            <input type="password" id="<?= e($chave) ?>" name="<?= e($chave) ?>"
                   value="<?= e(getConfig($chave) ?? '') ?>" autocomplete="off"
                   placeholder="<?= getConfig($chave) ? '••••••••' : 'não configurado' ?>">
        <?php endforeach; ?>
        <label for="asaas_categoria_padrao_id">Categoria padrão pra cobrança importada</label>
        <select id="asaas_categoria_padrao_id" name="asaas_categoria_padrao_id">
            <option value="">— nenhuma (fica "—" na tela, como hoje) —</option>
            <?php foreach ($categoriasReceitaAsaas as $cat): ?>
                <option value="<?= (int)$cat['id'] ?>" <?= (string)getConfig('asaas_categoria_padrao_id') === (string)$cat['id'] ? 'selected' : '' ?>>
                    <?= e($cat['icone'] . ' ' . $cat['nome']) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <p><small>Aplicada só em cobrança NOVA a partir de agora (fill-if-empty — nunca sobrescreve categoria já
           escolhida à mão). Pra categorizar retroativamente as cobranças já importadas antes disso existir, rodar
           <code>php install/asaas_categorizar_importados.php --confirmar</code> na VPS.</small></p>
        <label>URL do webhook (cadastre no painel Asaas → Integrações → Webhooks)</label>
        <input type="text" value="https://fastcar.solutions/api/asaas_webhook.php" readonly onclick="this.select()">
        <button type="submit">Salvar</button>
    </form>
    <form method="post" style="margin-top:12px">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="testar_asaas">
        <button type="submit" <?= getConfig('asaas_api_key') ? '' : 'disabled' ?>>Testar conexão</button>
    </form>
</div>

<div class="card">
    <h3>🖊️ Representante da FASTCAR (assina o contrato)</h3>
    <p><small>Quem assina pela FASTCAR de verdade nos contratos de compra e venda — até 02/10/2026 só
       "FASTCAR SOLUTIONS / CNPJ" aparecia impresso no PDF, sem ninguém assinar eletronicamente por ela.
       Preenchendo nome + telefone (ou e-mail), essa pessoa vira signatária real — recebe o link da ZapSign
       igual o cliente/comprador. O NOME enviado pra ZapSign é sempre "FASTCAR SOLUTIONS LTDA" (a razão
       social, nunca o nome de uma pessoa — igual ao contrato antigo real); o nome/CPF daqui não saem
       impressos no PDF (linha "Representante Legal" removida em 12/11/2026). Sem isso configurado, o contrato
       segue sendo gerado normal, só sem a FASTCAR assinando eletronicamente.</small></p>
    <p><small>✍️ As 2 testemunhas do contrato <strong>não são mais fixas aqui</strong> (02/10/2026) — testemunha 1
       é sempre o responsável pela negociação (consultor/vendedor), testemunha 2 é escolhida por negociação em
       <a href="/admin/oportunidade.php">admin/oportunidade.php</a>/<a href="/admin/vendas.php">admin/venda.php</a>.
       O CPF de cada uma vem do próprio perfil (<a href="/admin/usuarios.php">Usuários</a>).</small></p>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_fastcar_signatario">
        <label>Nome completo</label>
        <input type="text" name="fastcar_signatario_nome" value="<?= e(getConfig('fastcar_signatario_nome') ?? '') ?>">
        <label>CPF (não sai mais impresso no contrato)</label>
        <input type="text" name="fastcar_signatario_cpf" value="<?= e(getConfig('fastcar_signatario_cpf') ?? '') ?>" placeholder="000.000.000-00">
        <label>Telefone/WhatsApp</label>
        <input type="tel" name="fastcar_signatario_telefone" value="<?= e(getConfig('fastcar_signatario_telefone') ?? '') ?>" placeholder="11999999999">
        <label>E-mail</label>
        <input type="email" name="fastcar_signatario_email" value="<?= e(getConfig('fastcar_signatario_email') ?? '') ?>">
        <button type="submit">Salvar representante</button>
    </form>
</div>

<div class="card">
    <h2>✉️ E-mail (Gmail API — Google Workspace)</h2>
    <p><small>Trocado da Brevo em 15/09/2026 (pedido do José/Jean) — reaproveita a MESMA credencial de service account
       do Google Drive (<code>config/google_drive_credentials.json</code>, ver card acima pra enviar/trocar), só muda
       o escopo (<code>gmail.send</code>) e a service account passa a "impersonar" a caixa configurada
       abaixo via delegação em todo o domínio (autorizada no Workspace Admin — não dá pra configurar por aqui, é um
       passo manual no painel admin.google.com).</small></p>
    <p>
        Status da credencial:
        <span class="badge <?= $drive->hasCredentials() ? 'badge-ok' : 'badge-atraso' ?>">
            <?= $drive->hasCredentials() ? '✅ credencial encontrada (mesma do Drive)' : '⏳ arquivo não encontrado' ?>
        </span>
    </p>
    <form method="post" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_email">
        <?php foreach ($camposEmail as $chave => $label): ?>
            <label for="<?= e($chave) ?>"><?= e($label) ?></label>
            <input type="text" id="<?= e($chave) ?>" name="<?= e($chave) ?>" value="<?= e(getConfig($chave) ?? '') ?>">
        <?php endforeach; ?>
        <button type="submit">Salvar</button>
    </form>
    <form method="post" style="margin-top:1rem">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="testar_email">
        <label>Enviar teste pra</label>
        <input type="email" name="email_teste" placeholder="seu@email.com">
        <button type="submit" <?= $drive->hasCredentials() ? '' : 'disabled' ?>>Enviar e-mail de teste</button>
    </form>
</div>

<div class="card">
    <h3>📥 Fila de distribuição automática de leads</h3>
    <p><small>Lead novo (bloco 2, na entrada) vai automaticamente pra quem estiver com "Disponível" ligado, em rodízio,
       respeitando o teto de <?= filaLeadsMaxAtivas() ?> leads ativas por consultor (quem já está no teto é pulado no
       rodízio). Se ninguém estiver disponível, cai em quem estiver marcado como plantão de fim de expediente abaixo —
       vira responsável da oportunidade normalmente, nenhum lead fica sem dono fora do horário (plantão não respeita o
       teto — nunca fica sem responsável fora do horário).</small></p>

    <form method="post" class="inline" style="margin-bottom:12px">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_teto_fila">
        <label>Teto de leads ativas por consultor</label>
        <input type="number" name="fila_leads_max_ativas" value="<?= filaLeadsMaxAtivas() ?>" min="1" style="width:80px;display:inline-block">
        <button type="submit" style="margin-top:0">Salvar teto</button>
        <small style="display:block;color:#666">Ajuste temporário pra dar conta de volume acumulado (ex: mais leads ativos
           que "consultores × teto" atual) é normal — não precisa de deploy, só salvar aqui.</small>
    </form>

    <form method="post" class="inline" style="margin-bottom:12px">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_horario_fila">
        <label>Liga às</label>
        <input type="time" name="fila_horario_abertura" value="<?= e(filaHorarioAbertura()) ?>" style="width:110px;display:inline-block">
        <label>Desliga às</label>
        <input type="time" name="fila_horario_fechamento" value="<?= e(filaHorarioFechamento()) ?>" style="width:110px;display:inline-block">
        <span style="display:inline-flex;flex-wrap:wrap;gap:4px 10px;align-items:center;margin:0 6px">
            <?php foreach (FILA_DIAS_NOMES as $num => $nomeDia): ?>
                <label style="display:inline-flex;align-items:center;gap:4px;min-height:44px"><input type="checkbox" name="fila_dias[]" value="<?= $num ?>" <?= filaDiaAberto($num) ? 'checked' : '' ?>> <?= e($nomeDia) ?></label>
            <?php endforeach; ?>
        </span>
        <button type="submit" style="margin-top:0">Salvar horário</button>
        <small style="display:block;color:#666">Só nos dias marcados (padrão seg–sex). Nos dias desmarcados ninguém é ligado e nem o plantão recebe: o lead fica <strong>sem dono</strong>, a IA qualifica normalmente, os números de notificação continuam sendo avisados, e na abertura do próximo dia marcado os leads sem dono são divididos em rodízio. Nesses dias consultor e avaliador também não entram no sistema — só com liberação do supervisor (vendedor entra normal, só com a trava de horário).<br>
           Nos dias marcados, automático: liga "Disponível" de todo consultor na abertura
           (exceto quem foi marcado ausente hoje) e desliga todo mundo no fechamento. Roda via cron a cada poucos
           minutos (<code>cron/fila_horario_expediente.php</code>) — não precisa de ninguém clicando nada.</small>
    </form>

    <form method="post" class="inline" style="margin-bottom:12px">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_horario_ia_qualificacao">
        <label>IA qualifica das</label>
        <input type="time" name="ia_qualificacao_horario_abertura" value="<?= e(getConfig('ia_qualificacao_horario_abertura') ?: '00:00') ?>" style="width:110px;display:inline-block">
        <label>até</label>
        <input type="time" name="ia_qualificacao_horario_fechamento" value="<?= e(getConfig('ia_qualificacao_horario_fechamento') ?: '23:59') ?>" style="width:110px;display:inline-block">
        <button type="submit" style="margin-top:0">Salvar horário</button>
        <small style="display:block;color:#666">03/10/2026 — fora dessa janela, a IA não qualifica (manda 1 aviso curto
           avisando o horário e espera reabrir) — reduz o padrão "bot respondendo 24h" logo depois de um bloqueio real
           do número. Nunca bloqueia resposta de consultor pelo WhatsApp Box, só a qualificação automática. Janela
           própria, de propósito mais larga que a da fila acima.</small>
    </form>

    <form method="post" class="inline" style="margin-bottom:12px">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_horario_notificar_crm_preenchido">
        <label>Notificar leads parados em "CRM preenchido" às</label>
        <input type="time" name="leads_crm_preenchido_notificar_hora" value="<?= e(leadsCrmPreenchidoHorarioNotificar()) ?>" style="width:110px;display:inline-block">
        <button type="submit" style="margin-top:0">Salvar horário</button>
        <small style="display:block;color:#666">Todo dia, automático: manda pro(s) número(s) de notificação genérica
           (card "🔔 Notificações", acima) a lista de leads que chegaram HOJE e ainda estão parados em "CRM
           preenchido" (já qualificados pela IA, esperando o consultor assumir). Roda via cron
           (<code>cron/leads_crm_preenchido_fim_turno.php</code>), 1x por dia, dedup automático.</small>
    </form>

    <?php $lvDest = lembreteVisitasDestinatarios(); ?>
    <form method="post" style="margin-bottom:12px;padding:12px;border:1px solid var(--borda);border-radius:var(--raio)">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_lembrete_visitas">
        <strong>📅 Lembrete diário de visitas agendadas</strong>
        <small style="display:block;color:#666;margin-bottom:8px">Todo dia, no horário abaixo, manda por WhatsApp e e-mail
           os clientes agendados pra vir à Fastcar hoje (com horário, telefone, veículo e vendedor) + prévia de amanhã.
           Roda via cron (<code>cron/lembrete_visitas.php</code>), 1x por dia.</small>
        <label style="display:inline-flex;align-items:center;gap:6px;min-height:44px">
            <input type="checkbox" name="lembrete_visitas_ativo" value="1" <?= lembreteVisitasAtivo() ? 'checked' : '' ?>> Ligado
        </label>
        <label>Horário</label>
        <input type="time" name="lembrete_visitas_hora" value="<?= e(lembreteVisitasHorario()) ?>" style="width:110px">
        <label>WhatsApp (separados por vírgula — vazio = números de notificação de lead)</label>
        <input type="tel" name="lembrete_visitas_whatsapp" value="<?= e(getConfig('lembrete_visitas_whatsapp') ?: '') ?>" placeholder="Ex: 11999998888">
        <label>E-mails (separados por vírgula — vazio = e-mail do usuário Jean)</label>
        <input type="text" name="lembrete_visitas_emails" value="<?= e(getConfig('lembrete_visitas_emails') ?: '') ?>" placeholder="Ex: jean@fastcar.solutions">
        <small style="display:block;color:#666">Vai pra agora: WhatsApp <?= e($lvDest['whatsapp'] ? implode(', ', $lvDest['whatsapp']) : 'nenhum') ?> ·
           e-mail <?= e($lvDest['emails'] ? implode(', ', $lvDest['emails']) : 'nenhum') ?></small>
        <button type="submit">Salvar lembrete</button>
    </form>
    <form method="post" class="inline" style="margin-bottom:12px" onsubmit="return confirmarAcao(this, 'Enviar agora o lembrete de visitas de hoje?')">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="enviar_lembrete_visitas_agora">
        <button type="submit" style="margin-top:0">📨 Enviar lembrete agora (teste)</button>
    </form>

    <form method="post" class="inline" style="margin-bottom:12px">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_encerramento_automatico_leads">
        <label style="display:inline-flex;align-items:center;gap:6px;min-height:44px">
            <input type="checkbox" name="leads_encerramento_automatico" value="1" <?= encerramentoAutomaticoLeadsAtivo() ? 'checked' : '' ?>>
            Encerrar sozinho lead que não responde há mais de <?= LEADS_DIAS_SILENCIO_ENCERRAR ?> dias
        </label>
        <button type="submit" style="margin-top:0">Salvar</button>
        <small style="display:block;color:#666">Status: <strong><?= encerramentoAutomaticoLeadsAtivo() ? '✅ ligado' : '⏸️ desligado' ?></strong>.
           Ligado, o cron das 6h (<code>cron/leads_sem_resposta.php</code>) marca como "perdido" o lead ainda em
           WhatsApp/Qualificação IA sem nenhuma resposta do cliente há mais de <?= LEADS_DIAS_SILENCIO_ENCERRAR ?> dias.
           Desligado, nada é encerrado sozinho — só manualmente.</small>
    </form>

    <form method="post" class="inline" style="margin-bottom:12px">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_reciclar_perdidos_quentes">
        <label style="display:inline-flex;align-items:center;gap:6px;min-height:44px">
            <input type="checkbox" name="leads_reciclar_perdidos_quentes" value="1" <?= reciclagemPerdidosQuentesAtiva() ? 'checked' : '' ?>>
            Reabrir todo dia lead perdido 🔥 quente há mais de <?= RECICLAR_PERDIDOS_QUENTES_DIAS ?> dias (até <?= RECICLAR_PERDIDOS_QUENTES_POR_CONSULTOR ?> por consultor)
        </label>
        <button type="submit" style="margin-top:0">Salvar</button>
        <small style="display:block;color:var(--texto-suave)">Status: <strong><?= reciclagemPerdidosQuentesAtiva() ? '✅ ligado' : '⏸️ desligado' ?></strong>.
           Cron das 9h15 (<code>cron/leads_perdidos_quentes.php</code>): cada lead volta 1 vez só, sempre pra um consultor diferente de quem já cuidou,
           na etapa WhatsApp. Nenhuma mensagem sai pro cliente — o consultor faz o follow-up pelo WhatsApp Box (card roxo).</small>
    </form>

    <?php if (!$fila): ?>
        <p><small>Nenhum consultor cadastrado ainda.</small></p>
    <?php endif; ?>

    <table class="tabela-oportunidades">
        <thead>
            <tr><th>Nome</th><th>Status</th><th>Leads ativas</th><th>Último lead recebido</th><th>Plantão / falta</th></tr>
        </thead>
        <tbody>
        <?php foreach ($fila as $f): ?>
            <?php $faltouHoje = $f['faltou_em'] === date('Y-m-d'); ?>
            <tr>
                <td><?= e($f['nome']) ?> <span class="badge"><?= e($f['perfil']) ?></span></td>
                <td>
                    <?php if ($faltouHoje): ?>
                        <span class="badge badge-atraso">🤒 faltou hoje</span>
                    <?php elseif ($f['disponivel']): ?>
                        <span class="badge badge-ok">🟢 disponível</span>
                    <?php else: ?>
                        <span class="badge badge-atraso">⚪ offline</span>
                    <?php endif; ?>
                    <?php if (!$faltouHoje): ?>
                    <form method="post" class="inline" style="margin-top:4px">
                        <?= csrfField() ?>
                        <input type="hidden" name="acao" value="alternar_disponivel_consultor">
                        <input type="hidden" name="usuario_id" value="<?= (int)$f['id'] ?>">
                        <button type="submit" style="margin-top:0;padding:4px 10px;font-size:12px"><?= $f['disponivel'] ? 'Desligar' : 'Ligar na fila agora' ?></button>
                    </form>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if ($f['leads_ativas'] > filaLeadsMaxAtivas()): ?>
                        <span class="badge badge-atraso"><?= (int)$f['leads_ativas'] ?> ⚠️ acima do teto</span>
                    <?php elseif ($f['leads_ativas'] >= filaLeadsMaxAtivas()): ?>
                        <span class="badge"><?= (int)$f['leads_ativas'] ?> (no teto)</span>
                    <?php else: ?>
                        <?= (int)$f['leads_ativas'] ?>
                    <?php endif; ?>
                </td>
                <td><?= $f['ultimo_lead_recebido_em'] ? date('d/m H:i', strtotime($f['ultimo_lead_recebido_em'])) : '— nunca —' ?></td>
                <td>
                    <?php if ($f['plantao_fim_expediente']): ?><span class="badge">🌙 plantão</span><br><?php endif; ?>
                    <a class="btn-texto" href="/admin/ponto.php#dia">🕒 no Cartão de ponto</a>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <?php if ($fila): ?>
    <form method="post" class="inline" style="margin-top:12px">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="redistribuir_fila">
        <button type="submit">🔄 Redistribuir fila agora</button>
    </form>
    <p><small>Move oportunidades ainda não tocadas pelo consultor (WhatsApp, Qualificação IA ou CRM preenchido —
       blocos 2 a 4, antes do consultor começar a atender de verdade) de quem está acima do teto pra quem está
       disponível e abaixo do teto, e também atribui as que estão sem responsável nenhum (ninguém estava disponível
       quando entraram). Nunca mexe em oportunidade que já está em Atendimento ou depois.</small></p>

    <form method="post" class="inline" style="margin-top:8px">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="equalizar_fila">
        <button type="submit">⚖️ Equalizar entre disponíveis</button>
    </form>
    <p><small>Diferente do botão acima (que só mexe em quem está acima do teto): calcula a média real de leads
       ainda não tocadas entre os consultores <strong>disponíveis agora</strong> e puxa de quem tem mais pra quem
       tem menos até ficar parelho — útil quando entra gente nova no time e ninguém está tecnicamente acima do
       teto pra disparar a redistribuição normal. Só mexe em quem está 🟢 disponível (nunca tira fila de quem
       está offline, nunca dá lead novo pra quem não está disponível), e nunca em oportunidade já em Atendimento
       ou depois.</small></p>

    <div id="desfazer-distribuicao" style="margin-top:16px;padding-top:12px;border-top:1px solid var(--borda)">
        <strong>↩️ Desfazer distribuição</strong>
        <p><small>Clicou em Redistribuir/Equalizar sem querer? Escolha o período e veja antes o que volta. Cada lead
           volta pra quem tinha antes. Não mexe em lead que já foi atendido ou que trocou de dono depois.</small></p>
        <form method="post" class="inline" action="#desfazer-distribuicao">
            <?= csrfField() ?>
            <input type="hidden" name="acao" value="desfazer_dist_previa">
            <select name="minutos">
                <?php foreach ([30 => 'Últimos 30 min', 60 => 'Última 1 hora', 180 => 'Últimas 3 horas', 720 => 'Últimas 12 horas'] as $mv => $ml): ?>
                <option value="<?= $mv ?>" <?= (int)($previaDesfazer['minutos'] ?? 60) === $mv ? 'selected' : '' ?>><?= $ml ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit">👀 Ver o que vai voltar</button>
        </form>
        <?php if (!empty($previaDesfazer)): ?>
            <?php if ($previaDesfazer['total'] > 0): ?>
            <div class="alerta-info" style="margin-top:10px">
                <?= (int)$previaDesfazer['total'] ?> lead(s) vão voltar:<br>
                <?php foreach ($previaDesfazer['resumo'] as $linhaR): ?>• <?= e($linhaR) ?><br><?php endforeach; ?>
                <?php if ($previaDesfazer['pulados']): ?><small><?= (int)$previaDesfazer['pulados'] ?> ficam como estão (já atendidos ou trocaram de dono depois).</small><?php endif; ?>
            </div>
            <form method="post" class="inline" action="#desfazer-distribuicao" onsubmit="return confirmarAcao(this, 'Devolver <?= (int)$previaDesfazer['total'] ?> lead(s) pra quem tinha antes?')">
                <?= csrfField() ?>
                <input type="hidden" name="acao" value="desfazer_dist_aplicar">
                <input type="hidden" name="minutos" value="<?= (int)$previaDesfazer['minutos'] ?>">
                <button type="submit" class="perigo">↩️ Desfazer agora</button>
            </form>
            <?php else: ?>
            <div class="alerta-info" style="margin-top:10px">Nenhuma distribuição pra desfazer nesse período<?= $previaDesfazer['pulados'] ? ' (' . (int)$previaDesfazer['pulados'] . ' lead(s) já atendidos ou com outro dono ficam como estão)' : '' ?>.</div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<div class="card">
    <h3>🛒 Fila de vendas (vendedores)</h3>
    <form method="post" class="inline" style="margin-bottom:10px">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_fila_vendas_ativa">
        <label style="display:flex;gap:8px;align-items:center;font-weight:600">
            <input type="checkbox" name="fila_vendas_ativa" value="1" <?= filaVendasAtiva() ? 'checked' : '' ?> onchange="this.form.submit()" style="width:auto;margin:0">
            Usar fila (rodízio) pros vendedores
        </label>
        <p><small><?= filaVendasAtiva()
            ? '🟢 Ligada: cada lead novo vai pro próximo vendedor disponível e cada um vê só a própria carteira.'
            : '⚪ Desligada (padrão): lead novo de vendas fica sem dono e <b>todo vendedor vê todos os leads</b> e todas as conversas do WhatsApp Vendas. A tabela abaixo só vale com a fila ligada.' ?></small></p>
        <noscript><button type="submit">Salvar</button></noscript>
    </form>

    <?php if (!$filaVendas): ?>
        <p><small>Nenhum vendedor cadastrado ainda.</small></p>
    <?php endif; ?>

    <table class="tabela-oportunidades">
        <thead>
            <tr><th>Nome</th><th>Status</th><th>Negociações ativas</th><th>Último lead recebido</th><th>Plantão / falta</th></tr>
        </thead>
        <tbody>
        <?php foreach ($filaVendas as $fv): ?>
            <?php $faltouHojeVendedor = $fv['faltou_em'] === date('Y-m-d'); ?>
            <tr>
                <td><?= e($fv['nome']) ?> <span class="badge"><?= e($fv['perfil']) ?></span></td>
                <td>
                    <?php if ($faltouHojeVendedor): ?>
                        <span class="badge badge-atraso">🤒 faltou hoje</span>
                    <?php elseif ($fv['plantao_fim_expediente']): ?>
                        <span class="badge">🌙 só plantão</span>
                    <?php elseif ($fv['disponivel']): ?>
                        <span class="badge badge-ok">🟢 disponível</span>
                    <?php else: ?>
                        <span class="badge badge-atraso">⚪ offline</span>
                    <?php endif; ?>
                    <?php if (!$faltouHojeVendedor): ?>
                    <form method="post" class="inline">
                        <?= csrfField() ?>
                        <input type="hidden" name="acao" value="alternar_disponivel_vendedor">
                        <input type="hidden" name="usuario_id" value="<?= (int)$fv['id'] ?>">
                        <button type="submit" style="margin-top:4px;padding:4px 10px;font-size:12px"><?= $fv['disponivel'] ? 'Desligar' : 'Ligar na fila' ?></button>
                    </form>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if ($fv['vendas_ativas'] > filaVendasMaxAtivas()): ?>
                        <span class="badge badge-atraso"><?= (int)$fv['vendas_ativas'] ?> ⚠️ acima do teto</span>
                    <?php elseif ($fv['vendas_ativas'] >= filaVendasMaxAtivas()): ?>
                        <span class="badge"><?= (int)$fv['vendas_ativas'] ?> (no teto)</span>
                    <?php else: ?>
                        <?= (int)$fv['vendas_ativas'] ?>
                    <?php endif; ?>
                </td>
                <td><?= $fv['ultimo_lead_recebido_em'] ? date('d/m H:i', strtotime($fv['ultimo_lead_recebido_em'])) : '— nunca —' ?></td>
                <td>
                    <?php if ($fv['plantao_fim_expediente']): ?><span class="badge">🌙 plantão</span><br><?php endif; ?>
                    <a class="btn-texto" href="/admin/ponto.php#dia">🕒 no Cartão de ponto</a>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<div class="card">
    <h3>🚀 Deploy automático (git push → servidor atualiza sozinho)</h3>
    <p><small>Configura o webhook do GitHub apontando pra
       <code>https://SEU-DOMINIO/api/webhook_deploy.php</code> (evento "push", só a
       branch <code>main</code>) usando esta mesma chave como secret. Ver
       <code>install/SETUP_VPS.md</code> pra configurar o cron que aplica de verdade.</small></p>
    <p>
        Status:
        <span class="badge <?= getConfig('webhook_secret') ? 'badge-ok' : 'badge-atraso' ?>">
            <?= getConfig('webhook_secret') ? '✅ configurado' : '⏳ ainda não configurado' ?>
        </span>
    </p>
    <form method="post" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_deploy">
        <label>Secret do webhook</label>
        <input type="password" name="webhook_secret" value="<?= e(getConfig('webhook_secret') ?? '') ?>" autocomplete="off"
               placeholder="<?= getConfig('webhook_secret') ? '••••••••' : 'não configurado' ?>">
        <button type="submit">Salvar</button>
    </form>
</div>

<div class="card">
    <h3>💾 Backup automático</h3>
    <p><small>Liga/desliga o que roda pelo cron (ver <a href="/admin/backup.php">tela de Backup</a> pra disparo
       manual e listagem). Desativado aqui não apaga backup que já existe, só para de gerar novo.</small></p>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="salvar_backup">
        <label><input type="checkbox" name="backup_auto_ativo" <?= getConfig('backup_auto_ativo') !== '0' ? 'checked' : '' ?> style="width:auto;display:inline-block"> Backup completo automático (1x/dia)</label>
        <label><input type="checkbox" name="drive_backup_ativo" <?= getConfig('drive_backup_ativo') !== '0' ? 'checked' : '' ?> style="width:auto;display:inline-block"> Enviar backup pro Google Drive automaticamente</label>
        <label>Chave pra disparar backup via URL (opcional — só necessário se o cron não puder chamar via CLI)</label>
        <input type="password" name="backup_cron_key" value="<?= e(getConfig('backup_cron_key') ?? '') ?>" autocomplete="off"
               placeholder="<?= getConfig('backup_cron_key') ? '••••••••' : 'não configurado' ?>">
        <button type="submit">Salvar</button>
    </form>
</div>
<p style="text-align:center;margin:18px 0">
    <?php if ($mostrarDesativados): ?>
        <a href="/admin/configuracoes.php">Ocultar integrações desativadas</a>
    <?php else: ?>
        <a href="/admin/configuracoes.php?mostrar_desativados=1">Mostrar integrações desativadas (Z-API, Meta, Conformidade, ZapCar, Evolution financeiro)</a>
    <?php endif; ?>
</p>
</main>

<script>
(function () {
    var CHAVE = 'cfg_abertos';
    var abertos = {};
    try { abertos = JSON.parse(sessionStorage.getItem(CHAVE) || '{}') || {}; } catch (e) {}
    function salvar() { try { sessionStorage.setItem(CHAVE, JSON.stringify(abertos)); } catch (e) {} }
    var cards = Array.prototype.slice.call(document.querySelectorAll('main > .card'));
    cards.forEach(function (card) {
        var tit = card.querySelector(':scope > h2, :scope > h3');
        if (!tit) return;
        var corpo = document.createElement('div');
        corpo.className = 'cfg-corpo';
        while (tit.nextSibling) corpo.appendChild(tit.nextSibling);
        card.appendChild(corpo);
        card.classList.add('cfg-item');
        tit.classList.add('cfg-titulo');
        tit.setAttribute('role', 'button');
        tit.setAttribute('tabindex', '0');
        var chave = tit.textContent.trim();
        // Abre sozinho: o que estava aberto antes de salvar, ou card com resultado/erro dentro.
        var abrir = !!abertos[chave] || !!card.querySelector('.alerta-erro, .alerta-sucesso') || (location.hash && card.id === location.hash.slice(1));
        function aplicar(v) { card.classList.toggle('cfg-aberto', v); tit.setAttribute('aria-expanded', v ? 'true' : 'false'); }
        aplicar(abrir);
        function alternar() { var v = !card.classList.contains('cfg-aberto'); aplicar(v); if (v) abertos[chave] = 1; else delete abertos[chave]; salvar(); }
        tit.addEventListener('click', alternar);
        tit.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); alternar(); } });
    });
    var busca = document.getElementById('cfg-busca');
    busca && busca.addEventListener('input', function () {
        var t = busca.value.trim().toLowerCase();
        cards.forEach(function (c) { c.style.display = !t || c.textContent.toLowerCase().indexOf(t) !== -1 ? '' : 'none'; });
    });
    var btn = document.getElementById('cfg-abrir-tudo');
    btn && btn.addEventListener('click', function () {
        var abrirTodos = btn.textContent === 'Abrir tudo';
        cards.forEach(function (c) { if (c.classList.contains('cfg-item')) c.classList.toggle('cfg-aberto', abrirTodos); });
        btn.textContent = abrirTodos ? 'Fechar tudo' : 'Abrir tudo';
    });
})();
document.getElementById('mostrarSenhas') && document.getElementById('mostrarSenhas').addEventListener('change', function () {
    var tipo = this.checked ? 'text' : 'password';
    ['zapi_instance_id', 'zapi_token', 'zapi_client_token'].forEach(function (id) {
        document.getElementById(id).type = tipo;
    });
});
</script>
<?php include __DIR__ . '/_pwa_register.php'; ?>
<?php include __DIR__ . '/_notify.php'; ?>
<?php include __DIR__ . '/_scroll_restore.php'; ?>
<?php include __DIR__ . '/_acao_popup.php'; ?>
<?php include __DIR__ . '/_confirm_dialog.php'; ?>
<?php include __DIR__ . '/_zapi_status.php'; ?>
</body>
</html>
