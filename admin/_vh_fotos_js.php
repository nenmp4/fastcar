<?php
/**
 * 📸 Fotos no histórico do veículo (14/12/2026) — sobe e exclui foto sem
 * sair da tela. Delegado no document porque o histórico também abre em modal
 * (innerHTML não roda <script>): incluído em admin/veiculo_historico.php e em
 * admin/_historico_modal.php. Depois da ação recarrega o conteúdo do modal
 * (ou a página).
 */
?>
<script>
(function () {
    if (window.__vhFotosJs) return;
    window.__vhFotosJs = true;
    var LIMITE = 80 * 1024 * 1024;
    function card(el) { return el.closest && el.closest('.vh-fotos-card'); }
    function msg(c, txt, erro) {
        var p = c.querySelector('.vh-fotos-msg');
        if (p) { p.textContent = txt; p.style.color = erro ? 'var(--vermelho)' : ''; }
    }
    function recarregar(c) {
        var corpo = c.closest('#vh-modal-corpo');
        if (!corpo) { location.reload(); return; }
        fetch(c.dataset.url + '&parcial=1', { credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
            .then(function (html) { corpo.innerHTML = html; })
            .catch(function () { location.reload(); });
    }
    function enviar(c, fd, aguarde) {
        fd.append('csrf_token', c.dataset.csrf);
        msg(c, aguarde, false);
        return fetch(c.dataset.url, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (j) {
                if (j.ok) { msg(c, '✅ ' + (j.msg || 'Feito.') + (j.erro ? ' ⚠️ ' + j.erro : ''), false); setTimeout(function () { recarregar(c); }, 600); }
                else msg(c, '⚠️ ' + (j.erro || 'Não deu certo.'), true);
            })
            .catch(function (err) { console.error(err); msg(c, '⚠️ Não deu pra enviar. Confira a conexão e tente de novo.', true); });
    }
    document.addEventListener('change', function (e) {
        var inp = e.target;
        if (!inp.classList || !inp.classList.contains('vh-fotos-input')) return;
        var c = card(inp);
        if (!c || !inp.files.length) return;
        var soma = 0, fd = new FormData();
        for (var i = 0; i < inp.files.length; i++) { soma += inp.files[i].size; fd.append('midias[]', inp.files[i]); }
        if (soma > LIMITE) { msg(c, '⚠️ Lote muito grande (' + Math.round(soma / 1048576) + 'MB) — envie até 80MB por vez.', true); inp.value = ''; return; }
        fd.append('acao', 'subir_fotos');
        enviar(c, fd, '⏳ Enviando ' + inp.files.length + ' arquivo(s)...');
        inp.value = '';
    });
    document.addEventListener('submit', function (e) {
        var f = e.target;
        if (!f.classList || !f.classList.contains('vh-foto-excluir') || e.defaultPrevented) return;
        e.preventDefault();
        var c = card(f);
        if (!c) return;
        var fd = new FormData(f);
        fd.append('acao', 'excluir_foto');
        enviar(c, fd, '⏳ Excluindo...');
    });
})();
</script>
