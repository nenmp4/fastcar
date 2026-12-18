<?php
/**
 * Gestão de usuários (consultor) — restrito ao super_admin, mesma trava de
 * admin/configuracoes.php.
 *
 * 'super_admin' como opção de criação/promoção (17/09/2026, pedido José/Jean:
 * "coloca no usuarios para adicionar mais super admin") — REVERTE a decisão
 * original ("NUNCA cria/promove pra super_admin por aqui, só o CLI
 * install/create_admin.php, decisão de segurança de propósito"), por pedido
 * explícito, não por eu ter sugerido de volta. Só quem JÁ é super_admin
 * acessa esta tela (requireSuperAdmin() logo abaixo), então criar/promover
 * outro continua restrito a quem já tem esse nível de acesso — nunca um
 * consultor/supervisor se auto-promovendo. Editar um usuário que JÁ é
 * super_admin continua com o perfil travado (só mostrado, nunca editável
 * por aqui) — evita rebaixar/demover um super_admin existente por engano
 * nesta tela; `install/create_admin.php` (CLI) segue sendo o único jeito de
 * rebaixar ou recuperar acesso se todos os super_admin ficarem bloqueados.
 *
 * Perfis 'consultor' e 'closer' foram mesclados em 13/09/2026 (pedido do
 * José) — na prática é a mesma pessoa que atende (bloco 5) e negocia/fecha
 * (bloco 6), então não existe escolha de perfil "closer" aqui.
 *
 * 'supervisor' (15/09/2026, pedido José/Jean: "preciso ter perfil de
 * supervisão que vai acompanhar tudo que consultores está fazendo") volta
 * a dar 2 opções nessa tela — mesma visão do super_admin (todas as
 * oportunidades, WhatsApp Box inteiro, produtividade, qualidade da IA),
 * mas só acompanha, nunca age (ver includes/security.php::perfilVeTudo()).
 *
 * Instância Z-API própria por consultor foi RETIRADA daqui em 15/09/2026
 * (decisão do José/Jean: "manter só uma instância"). Atendimento agora é
 * todo pelo WhatsApp Box (admin/whatsapp_inbox.php), na instância
 * principal — usuarios.whatsapp virou só o número pessoal pra receber
 * notificação de lead novo (notificarConsultorLeadQualificado(),
 * includes/oportunidades.php), nunca mais canal de atendimento.
 * includes/zapi_instancias.php e a tabela zapi_instancias_consultores
 * continuam existindo (não removidas do schema — sem ganho real em
 * reconstruir a tabela no SQLite só por isso), só sem UI nova pra criar
 * instância — ver CLAUDE.md.
 */

require_once __DIR__ . '/_bootstrap.php';
requireSuperAdmin();

$db = getDB();
$erro = '';
$sucesso = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRF($_POST['csrf_token'] ?? '')) {
        $erro = 'Sessão expirada, recarregue a página e tente de novo.';
    } else {
        $acao = (string)($_POST['acao'] ?? '');

        if ($acao === 'criar') {
            $nome  = trim((string)($_POST['nome'] ?? ''));
            $email = trim((string)($_POST['email'] ?? ''));
            $senha = (string)($_POST['senha'] ?? '');
            // 'super_admin' incluído aqui desde 17/09/2026 (ver nota no topo
            // do arquivo) — só chega até aqui quem já passou por
            // requireSuperAdmin(), então só outro super_admin consegue criar
            // mais um. Qualquer valor fora da lista cai pro padrão seguro.
            $perfilPost = (string)($_POST['perfil'] ?? '');
            $perfil = in_array($perfilPost, ['consultor', 'supervisor', 'vendedor', 'financeiro', 'avaliador', 'quitacao', 'multas', 'super_admin'], true) ? $perfilPost : 'consultor';
            $whatsapp = trim((string)($_POST['whatsapp'] ?? ''));
            $cpf = trim((string)($_POST['cpf'] ?? ''));

            if (!$nome || !$email || strlen($senha) < 8) {
                $erro = 'Preencha nome, e-mail e uma senha com pelo menos 8 caracteres.';
            } elseif (buscarUsuarioPorEmail($email)) {
                $erro = 'Já existe um usuário ativo com esse e-mail.';
            } else {
                try {
                    $novoId = criarUsuario($nome, $email, $senha, $perfil, $whatsapp, $cpf);
                    definirPodeAvaliar($novoId, $perfil === 'consultor' && !empty($_POST['pode_avaliar']));
                    auditoriaRegistrar('usuario_criado', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'usuario', $novoId, "Criou {$nome} ({$email}) como {$perfil}.");
                    $sucesso = "Usuário {$nome} criado.";
                } catch (Throwable $e) {
                    $erro = 'Falha ao criar: ' . $e->getMessage();
                }
            }
        } elseif ($acao === 'editar') {
            $id = (int)($_POST['id'] ?? 0);
            $alvo = buscarUsuario($id);
            if (!$alvo) {
                $erro = 'Usuário não encontrado.';
            } else {
                $nome  = trim((string)($_POST['nome'] ?? ''));
                $email = trim((string)($_POST['email'] ?? ''));
                $whatsapp = trim((string)($_POST['whatsapp'] ?? ''));
                $cpf = trim((string)($_POST['cpf'] ?? ''));
                // Nunca REBAIXA um super_admin já existente por aqui (perfil
                // fica travado pra esse caso — mesma trava de sempre, só
                // criar/promover foi liberado, não editar quem já é). Pra
                // qualquer outro usuário, 'super_admin' agora é um destino
                // válido (promoção), junto dos outros perfis.
                if ($alvo['perfil'] === 'super_admin') {
                    $perfil = 'super_admin';
                } else {
                    $perfilPost = (string)($_POST['perfil'] ?? '');
                    $perfil = in_array($perfilPost, ['consultor', 'supervisor', 'vendedor', 'financeiro', 'avaliador', 'quitacao', 'multas', 'super_admin'], true) ? $perfilPost : 'consultor';
                }
                $bloqueado = !empty($_POST['bloqueado']);

                if ($id === (int)$_SESSION['admin_id'] && $bloqueado) {
                    $erro = 'Você não pode bloquear a própria conta.';
                } elseif (!$nome || !$email) {
                    $erro = 'Nome e e-mail são obrigatórios.';
                } else {
                    try {
                        $quemFez = (int)$_SESSION['admin_id'];
                        $nomeQuemFez = (string)$_SESSION['admin_nome'];
                        atualizarUsuario($id, $nome, $email, $whatsapp, $perfil, $bloqueado, $cpf);
                        $podeAvaliarNovo = $perfil === 'consultor' && !empty($_POST['pode_avaliar']);
                        definirPodeAvaliar($id, $podeAvaliarNovo);
                        if ((bool)($alvo['pode_avaliar'] ?? 0) !== $podeAvaliarNovo) {
                            auditoriaRegistrar('usuario_perfil_alterado', $quemFez, $nomeQuemFez, 'usuario', $id, "{$nome}: " . ($podeAvaliarNovo ? 'passou a fazer avaliação/vistoria' : 'deixou de fazer avaliação/vistoria') . '.');
                        }

                        if ($alvo['perfil'] !== $perfil) {
                            auditoriaRegistrar('usuario_perfil_alterado', $quemFez, $nomeQuemFez, 'usuario', $id, "{$nome}: {$alvo['perfil']} → {$perfil}.");
                        }
                        if ((bool)$alvo['bloqueado'] !== $bloqueado) {
                            auditoriaRegistrar($bloqueado ? 'usuario_bloqueado' : 'usuario_desbloqueado', $quemFez, $nomeQuemFez, 'usuario', $id, "{$nome} ({$email}).");
                        }
                        // 16/11/2026, "usuario desistiu" — consultor bloqueado:
                        // leads ativos dele vão por igual pros outros consultores.
                        $msgRedistrib = '';
                        if ($bloqueado && !(bool)$alvo['bloqueado'] && $alvo['perfil'] === 'consultor') {
                            $rRed = redistribuirLeadsConsultorSaiu($id, $quemFez);
                            $msgRedistrib = textoRedistribuicaoConsultorSaiu($rRed);
                        }

                        $novaSenha = (string)($_POST['nova_senha'] ?? '');
                        if ($novaSenha !== '') {
                            if (strlen($novaSenha) < 8) {
                                $erro = 'Dados salvos, mas a nova senha precisa de pelo menos 8 caracteres — não foi alterada.';
                            } else {
                                redefinirSenhaUsuario($id, $novaSenha);
                                auditoriaRegistrar('usuario_senha_redefinida', $quemFez, $nomeQuemFez, 'usuario', $id, "Senha de {$nome} redefinida pelo super_admin.");
                            }
                        }
                        if (!$erro) $sucesso = "Usuário {$nome} atualizado." . $msgRedistrib;
                    } catch (Throwable $e) {
                        $erro = 'Falha ao salvar: ' . $e->getMessage();
                    }
                }
            }
        } elseif ($acao === 'redistribuir_leads_consultor') {
            $idRed = (int)($_POST['id'] ?? 0);
            $stRed = $db->prepare("SELECT nome, perfil, bloqueado FROM usuarios WHERE id = ?");
            $stRed->execute([$idRed]);
            $alvoRed = $stRed->fetch();
            if (!$alvoRed || $alvoRed['perfil'] !== 'consultor' || !(int)$alvoRed['bloqueado']) {
                $erro = 'Só dá pra redistribuir os leads de um consultor bloqueado.';
            } else {
                $rRed = redistribuirLeadsConsultorSaiu($idRed, (int)$_SESSION['admin_id']);
                if (!empty($rRed['erro'])) $erro = $rRed['erro'];
                else $sucesso = "Leads de {$alvoRed['nome']}:" . textoRedistribuicaoConsultorSaiu($rRed);
            }
        } elseif ($acao === 'liberar_tentativas') {
            // 08/10/2026, pedido direto: "usuario digitou errada senha
            // bloqueio 15 minutos consiso liberar ele antes" — até aqui não
            // existia NENHUM jeito de liberar esse bloqueio TEMPORÁRIO
            // (5 senhas erradas seguidas, usuarios.tentativas_falhas/
            // bloqueado_ate, ver includes/usuarios.php::registrarTentativaLoginFalha())
            // antes dos 15 minutos passarem sozinhos — só existia o botão pro
            // bloqueio MANUAL/permanente (usuarios.bloqueado). Chama a MESMA
            // resetarTentativasLogin() que já roda sozinha quando a senha
            // certa é digitada, só que disparada manualmente pelo super_admin.
            $id = (int)($_POST['id'] ?? 0);
            $alvo = buscarUsuario($id);
            if (!$alvo) {
                $erro = 'Usuário não encontrado.';
            } else {
                resetarTentativasLogin($id);
                auditoriaRegistrar('usuario_tentativas_liberadas', (int)$_SESSION['admin_id'], (string)$_SESSION['admin_nome'], 'usuario', $id, "{$alvo['nome']} ({$alvo['email']}).");
                $sucesso = "Bloqueio temporário de {$alvo['nome']} liberado — já pode tentar logar de novo.";
            }
        }
    }
}

$usuarios = $db->query("SELECT id, nome, email, whatsapp, perfil, bloqueado, disponivel, tentativas_falhas, bloqueado_ate, pode_avaliar FROM usuarios ORDER BY (perfil = 'super_admin') DESC, perfil, nome")->fetchAll();
$phAtivosU = implode(',', array_fill(0, count(ETAPAS_ATIVAS), '?'));
$stAtivosU = $db->prepare("SELECT responsavel_id, COUNT(*) FROM oportunidades WHERE responsavel_id IS NOT NULL AND etapa IN ({$phAtivosU}) GROUP BY responsavel_id");
$stAtivosU->execute(ETAPAS_ATIVAS);
$leadsAtivosPorUsuario = $stAtivosU->fetchAll(PDO::FETCH_KEY_PAIR);
$editandoId = (int)($_GET['editar'] ?? 0);
$editando = $editandoId ? buscarUsuario($editandoId) : null;

$labelPerfil = ['super_admin' => 'Super admin', 'consultor' => 'Consultor', 'supervisor' => 'Supervisor (acompanhamento)', 'vendedor' => 'Vendedor (módulo de vendas)', 'financeiro' => 'Gestão financeira', 'avaliador' => 'Avaliador', 'quitacao' => '🏦 Quitação', 'multas' => '🚦 Multas'];
?>
<!doctype html>
<html lang="pt-br">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Usuários — Fastcar CRM</title>
<link rel="stylesheet" href="/admin/assets/style.css?v=<?= @filemtime(__DIR__ . '/assets/style.css') ?: 1 ?>">
<link rel="stylesheet" href="/admin/assets/mobile.css?v=<?= @filemtime(__DIR__ . '/assets/mobile.css') ?: 1 ?>">
<script src="/admin/assets/mobile.js?v=<?= @filemtime(__DIR__ . '/assets/mobile.js') ?: 1 ?>" defer></script>
<?php include __DIR__ . '/_pwa_head.php'; ?>
</head>
<body>
<?php include __DIR__ . '/_impersonando_banner.php'; ?>
<?php include __DIR__ . '/_topbar.php'; ?>

<main>
<?php if ($erro): ?><div class="alerta-erro"><?= e($erro) ?></div><?php endif; ?>
<?php if ($sucesso): ?><div class="alerta-sucesso"><?= e($sucesso) ?></div><?php endif; ?>

<div class="card">
    <h2><?= $editando ? '✏️ Editar usuário' : '➕ Novo usuário' ?></h2>
    <?php if ($editando && $editando['perfil'] === 'super_admin'): ?>
        <p><small>Este usuário é <strong>super_admin</strong> — perfil não pode ser alterado por aqui (só via CLI,
           <code>install/create_admin.php</code>), nem esta conta pode ser bloqueada nesta tela se for a sua própria.</small></p>
    <?php endif; ?>
    <form method="post" autocomplete="off">
        <?= csrfField() ?>
        <input type="hidden" name="acao" value="<?= $editando ? 'editar' : 'criar' ?>">
        <?php if ($editando): ?><input type="hidden" name="id" value="<?= (int)$editando['id'] ?>"><?php endif; ?>
        <div class="grid-2">
            <div>
                <label>Nome completo</label>
                <input type="text" name="nome" value="<?= e($editando['nome'] ?? '') ?>" required>
                <label>E-mail (login)</label>
                <input type="email" name="email" value="<?= e($editando['email'] ?? '') ?>" required>
                <label>WhatsApp (só recebe notificação de lead novo — 1 instância Z-API só, não é um canal de atendimento)</label>
                <input type="text" name="whatsapp" value="<?= e($editando['whatsapp'] ?? '') ?>" placeholder="Ex: 31999998888">
                <label>CPF (02/10/2026 — libera esse usuário a virar testemunha de contrato de compra/venda)</label>
                <input type="text" name="cpf" value="<?= e($editando['cpf'] ?? '') ?>" placeholder="Ex: 000.000.000-00">
            </div>
            <div>
                <label>Perfil</label>
                <?php if ($editando && $editando['perfil'] === 'super_admin'): ?>
                    <input type="text" value="Super admin" disabled>
                <?php else: ?>
                    <?php $perfilAtual = $editando['perfil'] ?? 'consultor'; ?>
                    <select name="perfil">
                        <option value="consultor" <?= $perfilAtual === 'consultor' ? 'selected' : '' ?>>Consultor (atende e negocia/fecha — funil de compra)</option>
                        <option value="supervisor" <?= $perfilAtual === 'supervisor' ? 'selected' : '' ?>>Supervisor (só acompanha, não age)</option>
                        <option value="vendedor" <?= $perfilAtual === 'vendedor' ? 'selected' : '' ?>>Vendedor (módulo de vendas/revenda)</option>
                        <option value="financeiro" <?= $perfilAtual === 'financeiro' ? 'selected' : '' ?>>Gestão financeira (módulo financeiro)</option>
                        <option value="avaliador" <?= $perfilAtual === 'avaliador' ? 'selected' : '' ?>>Avaliador (checklist de vistoria do veículo)</option>
                        <option value="quitacao" <?= $perfilAtual === 'quitacao' ? 'selected' : '' ?>>🏦 Quitação (contratos de financiamento e procurações)</option>
                        <option value="multas" <?= $perfilAtual === 'multas' ? 'selected' : '' ?>>🚦 Multas (multas de trânsito e CNHs dos compradores)</option>
                        <option value="super_admin" <?= $perfilAtual === 'super_admin' ? 'selected' : '' ?>>⚠️ Super admin (acesso total ao sistema)</option>
                    </select>
                    <label style="font-weight:normal">
                        <input type="checkbox" name="pode_avaliar" value="1" <?= !empty($editando['pode_avaliar']) ? 'checked' : '' ?> style="width:auto;display:inline-block">
                        🔍 Também faz avaliação/vistoria de veículo <small>(vale só pro perfil Consultor — ele aparece na lista de avaliadores e pode preencher o checklist)</small>
                    </label>
                    <?php if (($_POST['perfil'] ?? $perfilAtual) === 'super_admin' || $perfilAtual === 'super_admin'): ?>
                        <small style="color:#991b1b">⚠️ Super admin tem acesso total — inclusive Configurações, credenciais de API e outros usuários.</small>
                    <?php endif; ?>
                <?php endif; ?>
                <label><?= $editando ? 'Nova senha (deixe em branco pra manter a atual)' : 'Senha (mínimo 8 caracteres)' ?></label>
                <input type="password" name="<?= $editando ? 'nova_senha' : 'senha' ?>" autocomplete="new-password" <?= $editando ? '' : 'required minlength="8"' ?>>
                <?php if ($editando): ?>
                    <label>
                        <input type="checkbox" name="bloqueado" <?= $editando['bloqueado'] ? 'checked' : '' ?>
                               <?= (int)$editando['id'] === (int)$_SESSION['admin_id'] ? 'disabled' : '' ?>
                               style="width:auto;display:inline-block">
                        Bloqueado (não consegue logar)
                        <?php if ((int)$editando['id'] === (int)$_SESSION['admin_id']): ?><small>— não dá pra bloquear a própria conta</small><?php endif; ?>
                    </label>
                <?php endif; ?>
            </div>
        </div>
        <button type="submit"><?= $editando ? 'Salvar' : 'Criar usuário' ?></button>
        <?php if ($editando): ?><a href="/admin/usuarios.php">Cancelar edição</a><?php endif; ?>
    </form>
</div>

<div class="card">
    <h3>👥 Usuários (<?= count($usuarios) ?>)</h3>
    <table class="tabela-oportunidades">
        <thead><tr><th>Nome</th><th>E-mail</th><th>Perfil</th><th>Status</th><th>Fila</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($usuarios as $u): ?>
            <tr>
                <td><?= e($u['nome']) ?></td>
                <td><?= e($u['email']) ?></td>
                <td><?= e($labelPerfil[$u['perfil']] ?? $u['perfil']) ?><?php if ($u['perfil'] === 'consultor' && !empty($u['pode_avaliar'])): ?> <span class="badge" title="Também faz avaliação/vistoria">🔍 avalia</span><?php endif; ?></td>
                <td>
                    <?php if ($u['bloqueado']): ?>
                        <span class="badge badge-atraso">🚫 bloqueado</span>
                    <?php else: ?>
                        <span class="badge badge-ok">✅ ativo</span>
                    <?php endif; ?>
                    <?php
                        // Bloqueio TEMPORÁRIO por senha errada repetida (5x,
                        // 15min — distinto do bloqueio manual acima) — só
                        // mostra enquanto bloqueado_ate ainda está no futuro
                        // (passado o prazo, o próprio login já libera sozinho
                        // na próxima tentativa, sem precisar de botão).
                        $aindaBloqueadoPorTentativas = !empty($u['bloqueado_ate']) && strtotime($u['bloqueado_ate']) > time();
                    ?>
                    <?php if ($aindaBloqueadoPorTentativas): ?>
                        <br>
                        <span class="badge badge-aviso" title="<?= (int)$u['tentativas_falhas'] ?> senha(s) errada(s) seguida(s)">🔒 login bloqueado até <?= date('H:i', strtotime($u['bloqueado_ate'])) ?></span>
                        <form method="post" style="display:inline-block;margin-top:4px"
                              onsubmit="return confirmarAcao(this, 'Liberar o bloqueio de senha de <?= e(addslashes($u['nome'])) ?> antes do prazo? A pessoa já pode tentar logar de novo na hora.');">
                            <?= csrfField() ?>
                            <input type="hidden" name="acao" value="liberar_tentativas">
                            <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                            <button type="submit" class="btn-texto">🔓 Liberar agora</button>
                        </form>
                    <?php endif; ?>
                </td>
                <td><?= $u['disponivel'] ? '🟢 disponível' : '⚪ offline' ?></td>
                <td>
                    <a href="/admin/usuarios.php?editar=<?= (int)$u['id'] ?>">Editar →</a>
                    <?php $ativosSaiu = (int)($leadsAtivosPorUsuario[(int)$u['id']] ?? 0); ?>
                    <?php if ($u['perfil'] === 'consultor' && $u['bloqueado'] && $ativosSaiu > 0): ?>
                        <form method="post" style="display:inline-block;margin-left:8px"
                              onsubmit="return confirmarAcao(this, 'Redistribuir os <?= $ativosSaiu ?> lead(s) ativo(s) de <?= e(addslashes($u['nome'])) ?> por igual entre os outros consultores?');">
                            <?= csrfField() ?>
                            <input type="hidden" name="acao" value="redistribuir_leads_consultor">
                            <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                            <button type="submit" class="btn-texto">🔁 Redistribuir <?= $ativosSaiu ?> lead(s)</button>
                        </form>
                    <?php endif; ?>
                    <?php if ($u['perfil'] !== 'super_admin' && !$u['bloqueado']): ?>
                        <form method="post" action="/admin/impersonar.php" style="display:inline-block;margin-left:8px"
                              onsubmit="return confirmarAcao(this, 'Entrar como <?= e(addslashes($u['nome'])) ?>? Você vai navegar com as permissões dela até clicar em \'Voltar a ser super admin\'.');">
                            <?= csrfField() ?>
                            <input type="hidden" name="usuario_id" value="<?= (int)$u['id'] ?>">
                            <button type="submit" class="btn-texto" style="padding:0">🎭 Entrar como</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
</main>
<?php include __DIR__ . '/_pwa_register.php'; ?>
<?php include __DIR__ . '/_notify.php'; ?>
<?php include __DIR__ . '/_scroll_restore.php'; ?>
<?php include __DIR__ . '/_acao_popup.php'; ?>
<?php include __DIR__ . '/_confirm_dialog.php'; ?>
<?php include __DIR__ . '/_zapi_status.php'; ?>
</body>
</html>
