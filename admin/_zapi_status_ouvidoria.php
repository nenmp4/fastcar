<?php /**
 * Badge de status da instância Evolution DEDICADA da OUVIDORIA (14/12/2026,
 * "instância ouvidoria não mostra conectado") — mesmo padrão de
 * admin/_zapi_status_vendas.php. Incluído só nas telas da Ouvidoria
 * (ouvidoria_inbox.php, ouvidoria_tickets.php), NO LUGAR do badge do canal
 * principal: lá o número que importa é o da ouvidoria, não o de compra.
 * Ouvidoria é só super admin, então o badge sempre linka pra Configurações.
 */
$ouvStatusInicial = evolutionStatusCache(false, 'ouvidoria');
?>
<a id="zapi-status-badge-ouv" class="zapi-status-badge" href="/admin/configuracoes.php" title="Instância Evolution da Ouvidoria — conectar/ver em Configurações">
    <span id="zapi-status-texto-ouv">⚪ Ouvidoria…</span>
</a>
<script>
(function () {
    var el = document.getElementById('zapi-status-badge-ouv');
    var texto = document.getElementById('zapi-status-texto-ouv');
    var ROT = {
        conectado: ['🟣', 'Ouvidoria conectado'],
        desconectado: ['🔴', 'Ouvidoria desconectado'],
        erro: ['🟡', 'Ouvidoria — erro ao verificar'],
        nao_configurado: ['⚪', 'Ouvidoria não configurado']
    };
    function aplicar(estado) {
        var r = ROT[estado] || ROT.erro;
        texto.textContent = r[0] + ' ' + r[1];
        el.classList.remove('zapi-status-ok', 'zapi-status-off', 'zapi-status-warn');
        el.classList.add(estado === 'conectado' ? 'zapi-status-ok' : (estado === 'desconectado' ? 'zapi-status-off' : 'zapi-status-warn'));
    }
    aplicar(<?= json_encode($ouvStatusInicial['estado']) ?>);
    function checar() {
        if (document.hidden) return;
        fetch('/admin/zapi_status_ouvidoria_ajax.php', { credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) { if (d && d.estado) aplicar(d.estado); })
            .catch(function () {});
    }
    setInterval(checar, 45000);
})();
</script>
