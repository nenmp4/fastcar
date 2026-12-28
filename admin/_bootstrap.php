<?php
/**
 * Bootstrap comum das páginas do admin. Toda página protegida faz
 * `require __DIR__ . '/_bootstrap.php';` como primeira linha — garante
 * libs carregadas e sessão autenticada antes de qualquer lógica de página.
 * admin/login.php NÃO usa este arquivo (senão vira loop de redirect).
 */

// Sistema interno com dados pessoais/financeiros de cliente — nunca pode ser
// indexado. Header (funciona em qualquer servidor) + robots.txt/.htaccess na
// raiz cobrem o resto, mas login.php não passa por este bootstrap (viraria
// loop de redirect), então repete a mesma linha lá.
header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet', true);

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/usuarios.php';
require_once __DIR__ . '/../includes/oportunidades.php';
require_once __DIR__ . '/../includes/vendas.php';
require_once __DIR__ . '/../includes/whatsapp_inbox.php';
require_once __DIR__ . '/../includes/fipe.php';
require_once __DIR__ . '/../includes/whatsapp_config.php';
require_once __DIR__ . '/../includes/zapi_instancias.php';
require_once __DIR__ . '/../includes/fila_leads.php';
require_once __DIR__ . '/../includes/documentos.php';
require_once __DIR__ . '/../includes/extracao_documentos.php';
require_once __DIR__ . '/../includes/venda_documentos.php';
require_once __DIR__ . '/../includes/marca.php';
require_once __DIR__ . '/../includes/paginacao.php';
require_once __DIR__ . '/../includes/gemini.php';
require_once __DIR__ . '/../includes/openai.php';
require_once __DIR__ . '/../includes/contratos.php';
require_once __DIR__ . '/../includes/zapsign_importar.php';
require_once __DIR__ . '/../includes/pendencias_pos_venda.php';
require_once __DIR__ . '/../includes/mail.php';
require_once __DIR__ . '/../includes/email_templates.php';
require_once __DIR__ . '/../includes/financeiro.php';
require_once __DIR__ . '/../includes/asaas.php';
require_once __DIR__ . '/../includes/cnpj.php';
require_once __DIR__ . '/../includes/auditoria.php';
require_once __DIR__ . '/../includes/avatar.php';
require_once __DIR__ . '/../includes/veiculo_avaliacoes.php';
require_once __DIR__ . '/../includes/zapcar.php';
require_once __DIR__ . '/../includes/patrimonio.php';
require_once __DIR__ . '/../includes/meta_ads.php';
require_once __DIR__ . '/../includes/notificacoes.php';
require_once __DIR__ . '/../includes/whatsapp_conformidade.php';
require_once __DIR__ . '/../includes/ia_qualificacao.php';
require_once __DIR__ . '/../includes/expediente_acesso.php';
require_once __DIR__ . '/../includes/ponto.php';

requireAdmin();

// 29/10/2026 — fora do expediente, consultor/vendedor/avaliador é
// derrubado (inclusive quem já estava logado no celular). Impersonação do
// super admin nunca é derrubada. Ver includes/expediente_acesso.php.
if (!estaImpersonando() && !expedienteAcessoPermitido((int)$_SESSION['admin_id'], (string)($_SESSION['admin_perfil'] ?? ''))) {
    auditoriaRegistrar('logout_fora_expediente', (int)$_SESSION['admin_id'], (string)($_SESSION['admin_nome'] ?? ''), 'usuario', (int)$_SESSION['admin_id'], 'Sessão encerrada: fora do horário de expediente.');
    pontoRegistrarSaida((int)$_SESSION['admin_id']);
    $_SESSION = [];
    session_destroy();
    if (isset($_GET['ajax']) || str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['erro' => 'fora_expediente']);
        exit;
    }
    header('Location: /admin/login.php?fora_expediente=1');
    exit;
}

// 20/11/2026 — falta marcada hoje no Cartão de ponto: desconecta (casa, celular, qualquer aparelho).
if (!estaImpersonando() && pontoFaltaHojeBloqueia((int)$_SESSION['admin_id'], (string)($_SESSION['admin_perfil'] ?? ''))) {
    auditoriaRegistrar('logout_falta_ponto', (int)$_SESSION['admin_id'], (string)($_SESSION['admin_nome'] ?? ''), 'usuario', (int)$_SESSION['admin_id'], 'Sessão encerrada: falta marcada hoje no Cartão de ponto.');
    $_SESSION = [];
    session_destroy();
    if (isset($_GET['ajax']) || str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['erro' => 'falta']);
        exit;
    }
    header('Location: /admin/login.php?falta=1');
    exit;
}

// 20/11/2026 — cartão de ponto: 1º acesso do dia = entrada; depois "última atividade" a cada 10 min.
if (!estaImpersonando()) pontoBaterAcesso((int)$_SESSION['admin_id']);

// 17/09/2026 — perfil `vendedor` (módulo de vendas) nunca acessa o funil
// de COMPRA (dados de outro negócio/cliente) — checagem central aqui, que
// toda página admin passa por _bootstrap.php, evita repetir essa trava
// arquivo por arquivo em cada tela de compra já existente.
if (($_SESSION['admin_perfil'] ?? '') === 'vendedor') {
    $paginaAtualVendedor = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    // 21/09/2026 — módulo de checklist de vistoria liberado aqui também: o
    // vendedor precisa acompanhar/atribuir a vistoria de entrega da PRÓPRIA
    // venda e aprovar foto pro catálogo, mesmo em vistoria de COMPRA de um
    // veículo que ele ainda vai revender (a aprovação de foto não é presa a
    // uma negociação específica).
    $permitidasVendedor = ['ponto.php', 'vendas.php', 'venda.php', 'clientes.php', 'vendas_inbox.php', 'ver_midia_revenda.php',
        'avaliacoes.php', 'avaliacao.php', 'ver_avaliacao_foto.php', 'ver_avaliacao_termo.php',
        // 08/10/2026 — assinatura presencial na retirada do veículo,
        // serve a imagem desenhada na tela (mesma trava de
        // ver_avaliacao_foto.php, acima).
        'ver_assinatura_retirada.php', 'ver_comprovante_garantia.php',
        'promissorias.php', 'meu_perfil.php', 'logout.php',
        // 27/10/2026 — busca FIPE pela placa no card "📊 Valor FIPE do veículo" da venda.
        'fipe_ajax.php',
        // 27/10/2026 — PDF do termo de retirada amigável (admin/venda.php).
        'termo_retirada.php', 'termo_debitos.php', 'indicacao_condutor.php',
        // 26/09/2026 — leitura de CRLV por IA no modal "Vender na
        // Promissória" (admin/vendas.php, "cadastrar veículo novo").
        'veiculo_crlv_ajax.php',
        // 29/09/2026 — impersonamento: super_admin impersonando um
        // vendedor precisa conseguir voltar (ver admin/parar_impersonar.php).
        'parar_impersonar.php',
        // 08/10/2026 — achado real: o sino de notificação e o badge de
        // status da Z-API (includes em TODA página cheia, _notify.php/
        // _zapi_status.php) chamam esses 2 endpoints via fetch() — sem
        // estar no allowlist, o guard deste bloco redirecionava (302) a
        // chamada pra vendas.php, o navegador seguia o redirect e tentava
        // fazer JSON.parse() do HTML da página — daí o sino sempre
        // mostrando "Falha ao carregar." e o badge nunca atualizando pra
        // esse perfil. Mesma classe de bug já documentada aqui outras
        // vezes ("relaxar o guard dentro do arquivo não basta sem
        // atualizar o allowlist central") — ver mesma correção nos guards
        // de avaliador/financeiro abaixo.
        'notificacoes.php', 'zapi_status_ajax.php',
        // 22/10/2026 — badge dedicado do canal de vendas (ver
        // admin/_zapi_status_vendas.php), mesma classe de bug do
        // comentário acima — precisa estar no allowlist senão o fetch()
        // leva 302 pra vendas.php.
        'zapi_status_vendas_ajax.php',
        // 24/10/2026 — catálogo/estoque de veículos disponíveis + fotos.
        'estoque.php', 'veiculo_midias.php',
        // 06/11/2026 — botão 🟢 Disponível (fila de vendas) na topbar.
        'toggle_disponivel.php',
        // 06/11/2026 — foto enviada pelo 📷/🚘 Estoque no WhatsApp Vendas.
        'ver_midia_vendas.php',
        // 11/11/2026 — conferir a documentação/contrato da venda pra fechar
        // ("não consegue conferir a documentação fechar venda"): os links
        // "ver" dos documentos do comprador e "📄 Ver PDF" do contrato
        // redirecionavam pra vendas.php.
        'ver_documento_venda.php', 'ver_contrato.php',
        // 19/11/2026 — carro reserva (busca e apreensão) + PDF do termo.
        'carro_reserva.php', 'carro_reserva_termo.php',
        // 03/12/2026 — "🔄 Sincronizar com o Asaas" do card de vendas sem cobrança.
        'vendas_sem_asaas_sync.php'];
    if (!in_array($paginaAtualVendedor, $permitidasVendedor, true)) {
        header('Location: /admin/vendas.php');
        exit;
    }
}

// 17/09/2026 — perfil `financeiro` (módulo financeiro, "criar perfil
// gestão financeira") nunca acessa funil de compra/vendas/WhatsApp — mesma
// técnica de allowlist central do guard do `vendedor` acima.
// 18/09/2026, "financeiro tem ter acesso ao clientes" — liberado
// `clientes.php`/`cliente_detalhe.php` (consulta de cadastro, ex: conferir
// contato de quem está com conta atrasada no Asaas) — nunca EDITA cliente
// por aqui, mesma trava de só-acompanha do supervisor (ver guard de POST
// em admin/cliente_detalhe.php).
if (($_SESSION['admin_perfil'] ?? '') === 'financeiro') {
    $paginaAtualFin = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $permitidasFin = ['ponto.php', 
        'financeiro.php', 'financeiro-lancamentos.php', 'financeiro-categorias.php',
        'financeiro-fornecedores.php', 'financeiro-colaboradores.php', 'financeiro-asaas.php',
        'ver_anexo_financeiro.php', 'fornecedor_cnpj_ajax.php', 'clientes.php',
        'cliente_detalhe.php', 'financeiro_inbox.php', 'financeiro-relatorio-dre.php',
        'financeiro-relatorio-extrato.php', 'financeiro-relatorios.php', 'financeiro-relatorio-excel.php',
        'financeiro-empresa.php', 'financeiro-cobrancas.php', 'meu_perfil.php', 'logout.php',
        // 29/09/2026 — impersonamento (ver nota equivalente no guard do vendedor acima).
        'parar_impersonar.php',
        // 08/10/2026 — sino de notificação + badge de status Z-API (ver
        // nota completa no guard do vendedor acima, mesmo bug/mesma correção).
        'notificacoes.php', 'zapi_status_ajax.php',
        // 03/12/2026 — "🔄 Sincronizar com o Asaas" do card de vendas sem cobrança.
        'vendas_sem_asaas_sync.php',
    ];
    if (!in_array($paginaAtualFin, $permitidasFin, true)) {
        header('Location: /admin/financeiro.php');
        exit;
    }
}

// 21/09/2026 — perfil `avaliador` (módulo de checklist de vistoria do
// veículo) nunca acessa funil de compra/vendas/WhatsApp/financeiro — mesma
// técnica de allowlist central dos guards de `vendedor`/`financeiro` acima.
if (($_SESSION['admin_perfil'] ?? '') === 'avaliador') {
    $paginaAtualAval = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $permitidasAval = ['ponto.php', 'avaliacoes.php', 'avaliacao.php', 'ver_avaliacao_foto.php', 'ver_avaliacao_termo.php',
        // 08/10/2026 — assinatura presencial na retirada do veículo,
        // serve a imagem desenhada na tela (mesma trava de
        // ver_avaliacao_foto.php, acima).
        'ver_assinatura_retirada.php',
        'meu_perfil.php', 'logout.php',
        // 'veiculo_crlv_ajax.php' tirado em 08/10/2026 — só era usado pelo
        // modal "Nova vistoria" (self-atribuída), removido junto; avaliador
        // não tem mais nenhum caminho que precise ler CRLV por IA.
        // 28/09/2026 — catálogo de fotos/vídeos de revenda do veículo
        // (admin/veiculo_midias.php), achado real: avaliador batendo 403
        // tentando adicionar foto do veículo que acabou de cadastrar pela
        // vistoria. Ver requireAcessoCatalogoRevenda() (includes/security.php)
        // pro racional completo.
        'veiculo_midias.php', 'ver_midia_revenda.php',
        // 29/09/2026 — impersonamento (ver nota equivalente no guard do vendedor acima).
        'parar_impersonar.php',
        // 08/10/2026 — sino de notificação + badge de status Z-API (ver
        // nota completa no guard do vendedor acima, mesmo bug/mesma correção).
        'notificacoes.php', 'zapi_status_ajax.php',
        // 24/10/2026 — avaliador também atende vendas, igual vendedor
        // ("perfil de vistoria vai ter acesso aos carros pra vender/leads").
        'vendas.php', 'venda.php', 'vendas_inbox.php', 'promissorias.php',
        'veiculo_crlv_ajax.php', 'zapi_status_vendas_ajax.php', 'estoque.php',
        // 06/11/2026 — botão 🟢 Disponível (fila de vendas) na topbar.
        'toggle_disponivel.php',
        // 06/11/2026 — foto enviada pelo 📷/🚘 Estoque no WhatsApp Vendas.
        'ver_midia_vendas.php',
        // 11/11/2026 — avaliador que também vende confere a documentação e o
        // contrato pra fechar a venda (mesma lista do vendedor).
        'ver_documento_venda.php', 'ver_contrato.php',
        'clientes.php', 'fipe_ajax.php', 'termo_retirada.php', 'termo_debitos.php'];
    if (!in_array($paginaAtualAval, $permitidasAval, true)) {
        header('Location: /admin/avaliacoes.php');
        exit;
    }
}

// 18/12/2026 — Departamentos de Quitação e de Multas: perfis siloed, mesma
// técnica de allowlist central dos guards acima. Quitação abre os documentos
// de compra (ver_documento.php/ver_contrato.php); Multas imprime o
// formulário de indicação de condutor (indicacao_condutor.php).
foreach (['quitacao' => ['quitacao.php', 'ver_documento.php', 'ver_contrato.php'],
          'multas'   => ['multas.php', 'indicacao_condutor.php', 'ver_documento_venda.php', 'ver_notificacao_multa.php']] as $perfilDep => $paginasDep) {
    if (($_SESSION['admin_perfil'] ?? '') !== $perfilDep) continue;
    $permitidasDep = array_merge($paginasDep, ['ponto.php', 'meu_perfil.php', 'logout.php', 'parar_impersonar.php',
        'notificacoes.php', 'zapi_status_ajax.php']);
    if (!in_array(basename((string)($_SERVER['SCRIPT_NAME'] ?? '')), $permitidasDep, true)) {
        header('Location: ' . paginaInicialPorPerfil($perfilDep));
        exit;
    }
}
