<?php
/**
 * Parte comum do modo "🧭 Passo a passo" (CSS + botão flutuante + JS) —
 * usada pela venda (_wizard_venda.php) e pela compra (_wizard_compra.php).
 * Espera $wzJson (lista [{n, t, s: ok|pend|info}]), $wzChaveOn (chave do
 * localStorage, uma por tela) e $wzTituloFab (title do botão).
 * Todo filho direto de <main> com data-passo="N" é conteúdo do passo N.
 */
if (empty($wzJson)) return;
?>
<style>
.wz-fab { position:fixed; right:16px; bottom:calc(16px + env(safe-area-inset-bottom)); z-index:950; margin:0;
    display:flex; align-items:center; gap:8px; min-height:48px; padding:12px 16px; border:0; border-radius:999px;
    background:var(--navy); color:#fff; font-weight:600; font-size:15px; box-shadow:0 8px 24px rgba(0,0,0,.25); cursor:pointer; }
.wz-fab:hover { background:var(--navy); }
.wz-fab .wz-sw { width:34px; height:20px; border-radius:999px; background:#64748b; position:relative; flex:0 0 auto; }
.wz-fab .wz-sw::after { content:""; position:absolute; top:2px; left:2px; width:16px; height:16px; border-radius:50%; background:#fff; transition:left .2s; }
.wz-fab.on .wz-sw { background:var(--azul); }
.wz-fab.on .wz-sw::after { left:16px; }
.wz-topo { margin:4px 0 14px; }
.wz-resumo { margin:0 0 8px; color:var(--texto-suave); font-size:14px; }
.wz-stepper { display:flex; gap:6px; overflow-x:auto; padding-bottom:6px; scroll-snap-type:x proximity; -webkit-overflow-scrolling:touch; }
.wz-step { flex:0 0 auto; scroll-snap-align:start; margin:0; display:flex; align-items:center; gap:8px; min-height:44px;
    padding:8px 12px; border-radius:999px; border:1px solid var(--borda); background:#fff; color:var(--texto);
    font-size:14px; font-weight:500; box-shadow:none; cursor:pointer; white-space:nowrap; }
.wz-step:hover { background:#fff; border-color:var(--azul); }
.wz-step .wz-n { width:24px; height:24px; border-radius:50%; display:grid; place-items:center; font-size:12px; font-weight:700; background:var(--fundo); color:var(--texto-suave); }
.wz-step.ok .wz-n { background:var(--verde); color:#fff; }
.wz-step.pend .wz-n { background:var(--laranja-bg); color:var(--laranja); }
.wz-step.ativo { border-color:var(--azul); box-shadow:0 0 0 2px rgba(47,111,237,.2); font-weight:700; }
.wz-nav { display:flex; justify-content:space-between; gap:10px; margin:4px 0 80px; }
.wz-nav button { margin:0; width:auto; min-height:44px; }
main > .wz-oculto, .wz-on .abas-nav { display:none; }
@media (max-width:700px) { .wz-fab { right:12px; padding:10px 14px; font-size:14px; } .wz-nav button { flex:1; } }
</style>
<button type="button" class="wz-fab" id="wz-fab" aria-pressed="false" title="<?= e($wzTituloFab ?? 'Mostrar um passo de cada vez') ?>"><span>🧭 Passo a passo</span><span class="wz-sw"></span></button>
<script>
(function () {
    var main = document.querySelector('main');
    var fab = document.getElementById('wz-fab');
    if (!main || !fab) return;
    var passos = <?= json_encode($wzJson, JSON_UNESCAPED_UNICODE) ?>;
    var cards = Array.prototype.filter.call(main.children, function (el) { return el.hasAttribute('data-passo'); });
    passos = passos.filter(function (p) { return cards.some(function (c) { return c.getAttribute('data-passo') === String(p.n); }); });
    if (!passos.length) return;
    var chaveOn = <?= json_encode($wzChaveOn ?? 'wizard_on') ?>, chavePasso = 'wz:' + location.pathname + location.search;
    function lerLocal(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
    var topo, nav, atual;

    function montar() {
        topo = document.createElement('div'); topo.className = 'wz-topo';
        var faltam = passos.filter(function (p) { return p.s === 'pend'; }).length;
        topo.innerHTML = '<p class="wz-resumo">' + (faltam ? 'Faltam <strong>' + faltam + ' passo(s)</strong> pra <?= e($wzNome ?? 'essa venda') ?> ficar completa.' : '✅ Todos os passos completos.') + '</p><div class="wz-stepper"></div>';
        main.insertBefore(topo, cards[0]);
        nav = document.createElement('div'); nav.className = 'wz-nav';
        nav.innerHTML = '<button type="button" class="secundario" data-wz="-1">← Voltar</button><button type="button" data-wz="1">Próximo →</button>';
        var ultimo = cards[cards.length - 1];
        ultimo.parentNode.insertBefore(nav, ultimo.nextSibling);
        nav.addEventListener('click', function (e) {
            var b = e.target.closest('button[data-wz]'); if (!b) return;
            var i = idx() + parseInt(b.getAttribute('data-wz'), 10);
            if (i >= 0 && i < passos.length) ir(passos[i].n, true);
        });
    }
    function idx() { for (var i = 0; i < passos.length; i++) if (passos[i].n === atual) return i; return 0; }
    function ir(n, rolar) {
        atual = n;
        try { sessionStorage.setItem(chavePasso, String(n)); } catch (e) {}
        cards.forEach(function (c) { c.classList.remove('aba-oculta'); c.classList.toggle('wz-oculto', c.getAttribute('data-passo') !== String(n)); });
        var st = topo.querySelector('.wz-stepper'); st.innerHTML = '';
        passos.forEach(function (p, i) {
            var b = document.createElement('button'); b.type = 'button';
            b.className = 'wz-step ' + p.s + (p.n === n ? ' ativo' : '');
            var num = document.createElement('span'); num.className = 'wz-n'; num.textContent = p.s === 'ok' ? '✓' : String(i + 1);
            b.appendChild(num); b.appendChild(document.createTextNode(p.t));
            b.addEventListener('click', function () { ir(p.n, true); });
            st.appendChild(b);
            if (p.n === n) setTimeout(function () { b.scrollIntoView({ block: 'nearest', inline: 'nearest' }); }, 0);
        });
        var i = idx();
        nav.firstChild.style.visibility = i > 0 ? 'visible' : 'hidden';
        nav.lastChild.style.visibility = i < passos.length - 1 ? 'visible' : 'hidden';
        if (rolar) { var y = topo.getBoundingClientRect().top + window.scrollY - 80; window.scrollTo(0, Math.max(0, y)); }
    }
    function ligar() {
        document.body.classList.add('wz-on'); fab.classList.add('on'); fab.setAttribute('aria-pressed', 'true');
        if (!topo) montar();
        topo.style.display = ''; nav.style.display = '';
        var salvo = null; try { salvo = parseInt(sessionStorage.getItem(chavePasso), 10); } catch (e) {}
        var inicial = passos.some(function (p) { return p.n === salvo; }) ? salvo : null;
        if (inicial === null) { var pend = passos.filter(function (p) { return p.s === 'pend'; })[0]; inicial = (pend || passos[0]).n; }
        ir(inicial, false);
    }
    fab.addEventListener('click', function () {
        if (fab.classList.contains('on')) {
            try { localStorage.setItem(chaveOn, '0'); } catch (e) {}
            location.reload(); // volta exatamente pro layout de sempre (abas incluídas)
        } else {
            try { localStorage.setItem(chaveOn, '1'); } catch (e) {}
            ligar(); rolarProStepper();
        }
    });
    function rolarProStepper() { var y = topo.getBoundingClientRect().top + window.scrollY - 80; window.scrollTo(0, Math.max(0, y)); }
    if (lerLocal(chaveOn) === '1') {
        ligar();
        // Abre já no passo (sem rolar até ele); depois de salvar formulário o _scroll_restore manda.
        window.addEventListener('load', function () { setTimeout(function () { if (window.scrollY < 10) rolarProStepper(); }, 50); });
    }
})();
</script>
