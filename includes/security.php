<?php
/**
 * Helpers de segurança — mesmo padrão do JurídicoSaaS (includes/security.php).
 */

function startSecureSession(): void {
    if (session_status() === PHP_SESSION_NONE) {
        $lifetime = 60 * 60 * 24 * 14; // 14 dias
        ini_set('session.cookie_httponly', 1);
        ini_set('session.cookie_samesite', 'Lax');
        ini_set('session.use_strict_mode', 1);
        ini_set('session.gc_maxlifetime', (string)$lifetime);
        session_set_cookie_params(['lifetime' => $lifetime, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
        session_start();
    }
}

function generateCSRF(): string {
    startSecureSession();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function validateCSRF(string $token): bool {
    startSecureSession();
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

function csrfField(): string {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(generateCSRF()) . '">';
}

function clean(string $input): string {
    return htmlspecialchars(strip_tags(trim($input)), ENT_QUOTES, 'UTF-8');
}

function e(string $str): string {
    return htmlspecialchars($str, ENT_QUOTES, 'UTF-8');
}

/**
 * Texto de histórico escapado, com "venda #N" e "oportunidade #N"/"mesclado
 * no #N" virando link pra tela certa (04/11/2026, "registrar no histórico
 * com os links").
 */
function historicoComLinks(string $txt): string {
    $h = e($txt);
    $h = preg_replace('/\b([Vv]enda) #(\d+)/u', '<a href="/admin/venda.php?id=$2">$1 #$2</a>', $h);
    $h = preg_replace('/\b([Oo]portunidade|mesclado no) #(\d+)/u', '$1 <a href="/admin/oportunidade.php?id=$2">#$2</a>', $h);
    return $h;
}

// Converte valor digitado em formulário pra float, corrigindo o hábito
// brasileiro de digitar separador de milhar com ponto num campo
// type="number" (que só entende ponto como decimal) — "1.380" digitado pra
// dizer "mil e trezentos e oitenta" vira 1.38 com (float) direto. Ponto
// seguido de EXATAMENTE 3 dígitos e nada depois é quase certamente milhar
// (ninguém digita centavos com 3 casas num campo step="0.01" de verdade);
// vírgula é sempre decimal, cobre reaproveitamento futuro em campo type="text".
function valorMonetario(?string $bruto): ?float {
    if ($bruto === null) return null;
    $s = mb_strtolower(trim($bruto));
    if ($s === '') return null;
    // 30/10/2026, "será que colou 28 mesmo ou 2800": "28 mil"/"28k" virava 28,
    // "R$ 28.000,00" virava 0 e "2,800" virava 2,80.
    $mult = 1;
    if (preg_match('/\d\s*(mil|k)\b/u', $s)) $mult = 1000;
    $s = preg_replace('/[^0-9.,]/', '', $s);
    if ($s === '') return null;
    // 07/11/2026, "na hora que salvo" volta 180,08: teclado de celular que só
    // tem vírgula ("180,080,00") ou só ponto ("180.080.00"). Regra única: o
    // ÚLTIMO separador é decimal se tiver 1-2 dígitos depois; com exatamente
    // 3 dígitos depois, todos os separadores são de milhar ("2,800",
    // "180.080"); os outros separadores sempre são de milhar.
    $ultimo = max((int)strrpos($s, ','), (int)strrpos($s, '.'));
    $temSep = strpbrk($s, ',.') !== false;
    if ($temSep) {
        $depois = substr($s, $ultimo + 1);
        if (strlen($depois) === 3 && preg_match('/^\d{1,3}([.,]\d{3})+$/', $s)) {
            $s = str_replace([',', '.'], '', $s);
        } else {
            $s = str_replace([',', '.'], '', substr($s, 0, $ultimo)) . '.' . $depois;
        }
    }
    return (float)$s * $mult;
}

function requireAdmin(): void {
    startSecureSession();
    if (empty($_SESSION['admin_id'])) {
        header('Location: /admin/login.php');
        exit;
    }
}

// Solta a trava do arquivo de sessão do PHP: sem isso, toda request do mesmo
// navegador (polling do inbox/sino/badge, mídia) roda em fila, uma por vez.
// Só pra endpoint que nunca escreve em $_SESSION depois — leitura continua valendo.
function liberarSessao(): void {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
}

/**
 * Trava de permissão pra área restrita ao super_admin (Jean) — ex:
 * configurações de API, que dão acesso a credenciais sensíveis (Z-API) e
 * não devem ficar visíveis pro consultor. Chamar DEPOIS de
 * requireAdmin() (assume que já tem sessão logada).
 */
function requireSuperAdmin(): void {
    if (($_SESSION['admin_perfil'] ?? '') !== 'super_admin') {
        http_response_code(403);
        exit('Acesso restrito ao super_admin.');
    }
}

/**
 * super_admin e supervisor têm a mesma VISÃO (empresa inteira: todas as
 * oportunidades, conversas do WhatsApp, produtividade, qualidade da IA) —
 * mas só super_admin pode AGIR fora da própria conta (mudar etapa, enviar
 * mensagem, editar cadastro etc). 15/09/2026, pedido José/Jean: "preciso
 * ter perfil de supervisão que vai acompanhar tudo que consultores está
 * fazendo" — supervisor só acompanha, nunca substitui o consultor.
 */
function perfilVeTudo(): bool {
    return in_array($_SESSION['admin_perfil'] ?? '', ['super_admin', 'supervisor'], true);
}

/**
 * Trava de permissão pras telas de acompanhamento geral (produtividade,
 * qualidade da IA, origem de leads) — super_admin E supervisor, nunca
 * consultor. Diferente de requireSuperAdmin(): essas telas são só
 * LEITURA/relatório, não dão acesso a credencial nem ação destrutiva, por
 * isso o supervisor entra aqui mas não em Configurações/Usuários/Backup.
 */
function requireVisaoGeral(): void {
    if (!perfilVeTudo()) {
        http_response_code(403);
        exit('Acesso restrito.');
    }
}

/**
 * Quem pode acessar o módulo de VENDAS (17/09/2026, perfil `vendedor`
 * novo) — super_admin e supervisor continuam vendo tudo (mesmo espírito de
 * perfilVeTudo(), só que essa aqui trava a ÁREA, não decide filtro por
 * responsavel_id dentro dela — isso cada tela de vendas decide sozinha,
 * mesmo padrão "Minhas/Todas" do funil de compra), e o `vendedor` propriamente
 * dito. `consultor` nunca entra aqui — os dois módulos são times separados.
 */
function podeAcessarVendas(): bool {
    // 24/10/2026: avaliador também atende vendas, igual vendedor.
    return in_array($_SESSION['admin_perfil'] ?? '', ['super_admin', 'supervisor', 'vendedor', 'avaliador'], true);
}

function requireAcessoVendas(): void {
    if (!podeAcessarVendas()) {
        http_response_code(403);
        exit('Acesso restrito ao módulo de vendas.');
    }
}

/**
 * Quem pode acessar o módulo FINANCEIRO (17/09/2026, perfil `financeiro`
 * novo — "criar perfil gestão financeira"). Diferente de podeAcessarVendas():
 * dado financeiro é mais sensível (valores pagos a vendedor de veículo,
 * cobrança de cliente) e o pedido não incluiu supervisor acompanhando esse
 * módulo — só super_admin (sempre vê tudo) e o próprio perfil `financeiro`.
 */
function podeAcessarFinanceiro(): bool {
    return in_array($_SESSION['admin_perfil'] ?? '', ['super_admin', 'financeiro'], true);
}

function requireAcessoFinanceiro(): void {
    if (!podeAcessarFinanceiro()) {
        http_response_code(403);
        exit('Acesso restrito ao módulo financeiro.');
    }
}

/**
 * Quem pode acessar o módulo de AVALIAÇÃO/VISTORIA do veículo (21/09/2026,
 * perfil `avaliador` novo) — super_admin/supervisor sempre veem tudo
 * (mesmo espírito de perfilVeTudo()), o `avaliador` propriamente dito, e
 * também consultor/vendedor (podem criar/atribuir avaliação nos próprios
 * negócios — confirmado com o usuário, mesmo padrão "responsável" do
 * resto do projeto). `financeiro` nunca entra aqui.
 */
function podeAcessarAvaliacoes(): bool {
    return in_array($_SESSION['admin_perfil'] ?? '', ['super_admin', 'supervisor', 'avaliador', 'consultor', 'vendedor'], true);
}

function requireAcessoAvaliacoes(): void {
    if (!podeAcessarAvaliacoes()) {
        http_response_code(403);
        exit('Acesso restrito ao módulo de avaliação/vistoria.');
    }
}

/**
 * Quem pode ver/adicionar mídia no CATÁLOGO de revenda do veículo
 * (`veiculo_midias_revenda`, `admin/veiculo_midias.php`/`ver_midia_revenda.php`)
 * — 28/09/2026, achado real: avaliador batendo 403 tentando adicionar foto
 * do veículo em Frota → Fotos/vídeos, logo depois de cadastrar o veículo
 * pela própria vistoria (`admin/avaliacoes.php`). Antes só super_admin
 * acessava essa tela; agora inclui quem já podeAcessarVendas() (super_admin/
 * supervisor/vendedor — mesmo time que já sobe foto direto sem aprovação
 * nenhuma via `admin/venda.php`) e o `avaliador`, pelo mesmo raciocínio: é
 * upload direto e deliberado da própria pessoa, mesmo nível de confiança
 * que o vendedor já tem — não é o mesmo fluxo da galeria de vistoria
 * (`veiculo_avaliacao_fotos`), que segue exigindo aprovação do vendedor
 * antes de entrar aqui.
 */
function podeAcessarCatalogoRevenda(): bool {
    return podeAcessarVendas() || ($_SESSION['admin_perfil'] ?? '') === 'avaliador';
}

function requireAcessoCatalogoRevenda(): void {
    if (!podeAcessarCatalogoRevenda()) {
        http_response_code(403);
        exit('Acesso restrito ao catálogo de fotos/vídeos do veículo.');
    }
}

/**
 * Departamentos de Quitação e de Multas (18/12/2026, mockup aprovado:
 * "departamento de quitação... acesso todos contratos de financiamento
 * procurações" / "departamento de multas... gestão de multas e CNHs").
 * Cada um tem perfil próprio e siloed (ver admin/_bootstrap.php);
 * super_admin e supervisor também abrem (supervisor só acompanha).
 */
function podeAcessarQuitacao(): bool {
    return in_array($_SESSION['admin_perfil'] ?? '', ['super_admin', 'supervisor', 'quitacao'], true);
}

function podeAcessarMultas(): bool {
    return in_array($_SESSION['admin_perfil'] ?? '', ['super_admin', 'supervisor', 'multas'], true);
}

/**
 * Página inicial de cada perfil — vendedor/financeiro/avaliador são
 * siloed (ver guards em admin/_bootstrap.php), nunca caem no dashboard do
 * funil de compra. Movida de admin/login.php (20/09/2026) pra cá em
 * 29/09/2026 — precisa ser chamada também de admin/impersonar.php (pra
 * onde o super_admin cai ao "entrar como" outro usuário), e um arquivo de
 * admin/ não pode ser requerido sem executar o resto do fluxo de login.
 */
function paginaInicialPorPerfil(string $perfil): string {
    return match ($perfil) {
        'vendedor' => '/admin/vendas.php',
        'financeiro' => '/admin/financeiro.php',
        'avaliador' => '/admin/avaliacoes.php',
        'quitacao' => '/admin/quitacao.php',
        'multas' => '/admin/multas.php',
        default => '/admin/index.php',
    };
}

/**
 * Impersonamento (29/09/2026, "colocar inperviosnamento dos usurios pelo
 * super admin") — confirmado via AskUserQuestion: (1) sessão TEMPORÁRIA
 * como o usuário-alvo (nunca precisa saber a senha dele); (2) qualquer
 * perfil, exceto outro super_admin; (3) auditoria registra início/fim,
 * sem expiração automática por tempo — só termina quando o super_admin
 * clica em "Voltar a ser super admin" (ou faz logout, que também encerra).
 *
 * Mecanismo: a sessão original do super_admin é guardada em
 * `$_SESSION['impersonando_de']` (id/nome/perfil de quem começou),
 * `admin_id`/`admin_nome`/`admin_perfil` passam a ser os do ALVO — o resto
 * do sistema (requireAdmin(), podeAcessarX(), guards de POST por perfil)
 * nunca precisa saber que é impersonamento, olha só pra esses 3 campos
 * normais. `estaImpersonando()`/`impersonandoOriginal()` são os únicos
 * pontos que leem `impersonando_de`, usados só pelo banner e pra
 * encerrar. Nunca aninha (impersonando dentro de impersonando) — encerrar
 * sempre volta pro super_admin original, nunca empilha.
 */
function estaImpersonando(): bool {
    return !empty($_SESSION['impersonando_de']['id'] ?? null);
}

function impersonandoOriginal(): ?array {
    return estaImpersonando() ? $_SESSION['impersonando_de'] : null;
}

function iniciarImpersonacao(array $alvo): void {
    $_SESSION['impersonando_de'] = [
        'id' => (int)$_SESSION['admin_id'],
        'nome' => (string)$_SESSION['admin_nome'],
        'perfil' => (string)$_SESSION['admin_perfil'],
    ];
    $_SESSION['admin_id'] = (int)$alvo['id'];
    $_SESSION['admin_nome'] = (string)$alvo['nome'];
    $_SESSION['admin_perfil'] = (string)$alvo['perfil'];
}

/** Restaura a sessão do super_admin original — nunca chamar sem checar estaImpersonando() antes. */
function encerrarImpersonacao(): void {
    $original = $_SESSION['impersonando_de'] ?? null;
    if (!$original) {
        return;
    }
    $_SESSION['admin_id'] = $original['id'];
    $_SESSION['admin_nome'] = $original['nome'];
    $_SESSION['admin_perfil'] = $original['perfil'];
    unset($_SESSION['impersonando_de']);
}

/**
 * Normaliza telefone pro padrão BR com DDI 55 — mesmo helper do
 * JurídicoSaaS (includes/leads.php::normalizarTelefone). O telefone é a
 * chave de identificação da oportunidade (1 cadastro por telefone, regra
 * do Jean), então essa normalização precisa ser idêntica em toda entrada
 * de dado (WhatsApp, CRM manual, importação).
 */
function normalizarTelefone(string $phone): string {
    $phone = preg_replace('/\D/', '', $phone);
    if (!$phone || $phone === '0') return $phone;
    if (strlen($phone) <= 11) {
        $phone = '55' . $phone;
    }
    return $phone;
}
