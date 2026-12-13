<?php
/**
 * currency-converter.php — Currency converter button para sa buong admin panel.
 *
 *  • Naglalagay ng button (₱ PHP ▾) sa topbar ng bawat page.
 *  • Kapag pumili ng ibang currency (USD, EUR, JPY…), LAHAT ng halagang nakasulat bilang "₱1,234.50"
 *    sa screen ay ima-mamatematika papunta sa napiling currency — kasama ang mga halagang
 *    ilalagay ng live na pages (dashboard, analytics, orders, delivery, inventory, reports…).
 *  • DISPLAY LANG: hindi nito ginagalaw ang database, mga input, o mga form. Piso pa rin ang records.
 *  • Rates: open.er-api.com (backup: frankfurter.app), naka-cache sa browser ng 6 na oras.
 *    Kapag walang internet at walang cache, USD at EUR lang ang may tantiyang rate.
 *
 * Ini-include ito ng admin-nav.php at features-menu.php (include_once), kaya isang beses lang lumalabas.
 */
?>
<style>

    .ccy-ui {

        position:relative;
        margin-left:auto;
        margin-right:12px;
        flex-shrink:0;
        font-family:'Jost',sans-serif

    }

    .topbar-right .ccy-ui {

        margin:0

    }

    .ccy-ui.ccy-float {

        position:fixed;
        top:12px;
        right:12px;
        margin:0;
        z-index:300

    }

    .ccy-btn {

        display:inline-flex;
        align-items:center;
        gap:7px;
        height:34px;
        padding:0 12px;
        border-radius:20px;
        border:1px solid var(--border,#2c2c24);
        background:rgba(255,255,255,.03);
        color:var(--cream,#f0ead8);
        font:500 12px 'Jost',sans-serif;
        letter-spacing:.06em;
        cursor:pointer;
        white-space:nowrap;
        transition:border-color .18s,background .18s

    }

    .ccy-btn:hover,.ccy-btn[aria-expanded=true] {

        border-color:var(--gold-dim,#8a6f2e);
        background:rgba(201,168,76,.08)

    }

    .ccy-btn.on {

        border-color:var(--gold,#c9a84c);
        color:var(--gold,#c9a84c)

    }

    .ccy-btn .ccy-sym {

        font-weight:600

    }

    .ccy-btn svg {

        transition:transform .2s

    }

    .ccy-btn[aria-expanded=true] svg {

        transform:rotate(180deg)

    }

    .ccy-menu {

        position:absolute;
        right:0;
        top:calc(100% + 8px);
        width:300px;
        max-width:calc(100vw - 24px);
        max-height:min(70vh,520px);
        display:flex;
        flex-direction:column;
        background:var(--surface,#131310);
        border:1px solid var(--border,#2c2c24);
        border-radius:10px;
        box-shadow:0 18px 50px rgba(0,0,0,.6);
        z-index:600;
        overflow:hidden

    }

    .ccy-menu[hidden] {

        display:none

    }

    .ccy-head {

        padding:12px 14px;
        border-bottom:1px solid var(--border,#2c2c24)

    }

    .ccy-head b {

        display:block;
        font-family:'Cormorant Garamond',serif;
        font-size:17px;
        font-weight:600;
        color:var(--cream,#f0ead8)

    }

    .ccy-head small {

        font-size:11px;
        color:var(--muted,#6b6b58)

    }

    .ccy-list {

        overflow-y:auto;
        padding:6px

    }

    .ccy-opt {

        display:grid;
        grid-template-columns:44px 1fr auto;
        align-items:center;
        gap:8px;
        width:100%;
        padding:9px 10px;
        border:1px solid transparent;
        border-radius:7px;
        background:none;
        color:var(--text,#e8e4d8);
        font:13px 'Jost',sans-serif;
        text-align:left;
        cursor:pointer

    }

    .ccy-opt:hover:not(:disabled) {

        background:rgba(255,255,255,.04)

    }

    .ccy-opt[aria-checked=true] {

        border-color:var(--gold-dim,#8a6f2e);
        background:rgba(201,168,76,.1)

    }

    .ccy-opt:disabled {

        opacity:.35;
        cursor:not-allowed

    }

    .ccy-opt b {

        font-weight:600;
        color:var(--cream,#f0ead8);
        letter-spacing:.04em

    }

    .ccy-opt span {

        color:var(--muted,#6b6b58);
        font-size:12px;
        overflow:hidden;
        text-overflow:ellipsis;
        white-space:nowrap

    }

    .ccy-opt em {

        font-style:normal;
        font-size:11px;
        color:var(--gold,#c9a84c);
        white-space:nowrap

    }

    .ccy-foot {

        display:flex;
        align-items:center;
        justify-content:space-between;
        gap:10px;
        padding:10px 14px;
        border-top:1px solid var(--border,#2c2c24);
        font-size:11px;
        color:var(--muted,#6b6b58)

    }

    .ccy-foot button {

        padding:5px 10px;
        border-radius:5px;
        border:1px solid var(--border,#2c2c24);
        background:transparent;
        color:var(--muted,#6b6b58);
        font:11px 'Jost',sans-serif;
        cursor:pointer;
        white-space:nowrap

    }

    .ccy-foot button:hover {

        border-color:var(--gold-dim,#8a6f2e);
        color:var(--gold,#c9a84c)

    }

    .ccy-note {

        padding:0 14px 10px;
        font-size:11px;
        color:var(--muted,#6b6b58);
        line-height:1.5

    }

    @media(max-width:560px) {

        .ccy-ui {

            margin-right:8px

        }

        .ccy-btn {

            height:38px

        }

        .ccy-menu {

            position:fixed;
            right:12px;
            left:12px;
            top:64px;
            width:auto;
            max-width:none

        }

    }

    @media print {

        .ccy-ui {

            display:none!important

        }

    }

</style>

<script>

(function () {

    if (window.__ccyLoaded) 
        
        return; 
        
        window.__ccyLoaded = true;

    var CUR = {
        
        PHP: {sym: '₱',    name: 'Philippine Peso',   dec: 2},
        USD: {sym: '$',    name: 'US Dollar',         dec: 2},
        EUR: {sym: '€',    name: 'Euro',              dec: 2},
        GBP: {sym: '£',    name: 'British Pound',     dec: 2},
        JPY: {sym: '¥',    name: 'Japanese Yen',      dec: 0},
        KRW: {sym: '₩',    name: 'South Korean Won',  dec: 0},
        CNY: {sym: 'CN¥',  name: 'Chinese Yuan',      dec: 2},
        HKD: {sym: 'HK$',  name: 'Hong Kong Dollar',  dec: 2},
        SGD: {sym: 'S$',   name: 'Singapore Dollar',  dec: 2},
        AUD: {sym: 'A$',   name: 'Australian Dollar', dec: 2},
        CAD: {sym: 'C$',   name: 'Canadian Dollar',   dec: 2},
        AED: {sym: 'AED ', name: 'UAE Dirham',        dec: 2},
        SAR: {sym: 'SAR ', name: 'Saudi Riyal',       dec: 2}

    };

    // Tantiya lang kapag walang internet at walang cache (Dec 1, 2026): ₱63.7 = $1, ₱69.7 = €1
    var ESTIMATE = {USD: 1 / 63.7, EUR: 1 / 69.7};
    var STALE_MS = 6 * 3600 * 1000;
    var KEY_CODE = 'ccy.code', KEY_RATES = 'ccy.rates';

    var AMT_G = /₱\s?(\d[\d,]*(?:\.\d+)?)([kM](?![A-Za-z]))?/g;     // "₱1,234.50" o compact na "₱1.2k" / "₱3M"
    var AMT_T = /₱\s?\d/;
    
    var SKIP_TAGS = {
        
        SCRIPT: 1, 
        STYLE: 1, 
        TEXTAREA: 1, 
        NOSCRIPT: 1, 
        INPUT: 1
    
    };

    var cur = 'PHP', data = null, observer = null, busy = false;
    var textRec = new WeakMap(), attrRec = new WeakMap();
    var ui = {};

    /* ───────── storage ───────── */
    function load(k) { 
        
        try { 
            
            return JSON.parse(localStorage.getItem(k)); 
        
        } catch (e) { 
            
            return null; 
        
        } 
    
    }

    function save(k, v) { 
        
        try { 
            
            localStorage.setItem(k, JSON.stringify(v)); 
        
        } catch (e) {} 
    
    }

    /* ───────── rates ───────── */
    function rateOf(code) {

        if (code === 'PHP') 
            
            return 1;
        
        var r = data && data.rates && data.rates[code];
        
        if (r > 0) 
            
            return r;
        
        if (!data || data.src === 'estimate') 
            
            return ESTIMATE[code] || 0;
        
        return 0;
    
    }

    function hasRate(code) { 
        
        return rateOf(code) > 0; 
    
    }

    function isEstimate() { 
        
        return !data || data.src === 'estimate'; 
    
    }

    function fmtMoney(php, code) {

        var c = CUR[code], v = php * rateOf(code);
        
        return c.sym + v.toLocaleString('en-US', {minimumFractionDigits: c.dec, maximumFractionDigits: c.dec});
    
    }
    
    // Maikling anyo para sa chart axis: $1.2k, €3M, ¥85k
    function fmtCompact(php, code) {
        
        var c = CUR[code], v = php * rateOf(code), a = Math.abs(v), s;
        
        if (a >= 1e6) s = +(v / 1e6).toFixed(1) + 'M';
        
        else if (a >= 1e3) 
            
            s = +(v / 1e3).toFixed(1) + 'k';

        else s = String(+v.toFixed(a >= 100 ? 0 : (a >= 1 ? 1 : 2)));

        return c.sym + s;
    
    }

    function convert(str, compact) {
        
        return str.replace(AMT_G, function (m, n, sfx) {
            
            var php = parseFloat(n.replace(/,/g, ''));
            
            if (!isFinite(php)) 
                
                return m;

            if (sfx) 
                
                php *= (sfx === 'M' ? 1e6 : 1e3);

            return (compact || sfx) ? fmtCompact(php, cur) : fmtMoney(php, cur);
        
        }
    
        );

    }

    async function fetchRates() {

        try {
            
            var r = await fetch('https://open.er-api.com/v6/latest/PHP', {cache: 'no-store'});
            var j = await r.json();
            
            if (j && j.result === 'success' && j.rates) 
                
                return {
                    
                    rates: j.rates, 
                    t: (j.time_last_update_unix ? j.time_last_update_unix * 1000 : Date.now()), 
                    src: 'open.er-api.com', 
                    fetched: Date.now()
                
                };

        } catch (e) {}
        
        try {
            
            var r2 = await fetch('https://api.frankfurter.app/latest?from=PHP');
            var j2 = await r2.json();
            
            if (j2 && j2.rates) { 
                
                j2.rates.PHP = 1; 
                
                return {
                    
                    rates: j2.rates, 
                    t: Date.parse(j2.date) || Date.now(), 
                    src: 'frankfurter.app', 
                    fetched: Date.now()
                
                }; 
            
            }

        } catch (e) {}
        
        return null;
    
    }

    async function refresh(force) {

        if (busy) 
            
            return; 
            
        if (!force && data && data.fetched && Date.now() - data.fetched < STALE_MS) 
            
            return;

        busy = true; 
        setStatus('Loading rates…');
        
        var fresh = await fetchRates();
        busy = false;
        
        if (fresh) { 
            
            data = fresh; 
            
            save(KEY_RATES, data); 
        
        }

        else if (!data) data = {
            
            rates: ESTIMATE, 
            t: Date.now(), 
            src: 'estimate', 
            fetched: 0
        
        };

        renderMenu(); 
        setStatus();
        
        if (cur !== 'PHP') 
            
            applyAll();

    }

    /* ───────── DOM conversion ───────── */
    function skipEl(el) { 
        
        return !el || SKIP_TAGS[el.tagName] || (el.closest && el.closest('.ccy-ui,[data-no-convert]')); 
    
    }

    function applyText(node) {
        
        var p = node.parentElement; 
        
            if (skipEl(p)) 
                
                return;

        var rec = textRec.get(node);
        var src = (rec && node.nodeValue === rec.conv) ? rec.orig : node.nodeValue;     // laging ang orihinal na ₱ text ang batayan
        
        if (!AMT_T.test(src)) { 
            
            if (rec) 
                
                textRec.delete(node); 
                
                return; 
            
        }

        if (cur === 'PHP') { 
            
            if (rec) { 
                
                if (node.nodeValue !== src) 
                    
                    node.nodeValue = src; 
                    textRec.delete(node); 
                
            } 
            
        
            return; 
        
        }

        var out = convert(src, !!(p.hasAttribute && p.hasAttribute('data-ccy-compact')));
        
        if (node.nodeValue !== out) 
            
            node.nodeValue = out;
        
        textRec.set(node, {orig: src, conv: out});

    }

    function applyAttr(el) {

        var v = el.getAttribute('title'); 
        
            if (v == null || skipEl(el)) 
                
                return;

        var rec = attrRec.get(el);
        var src = (rec && v === rec.conv) ? rec.orig : v;
        
        if (!AMT_T.test(src)) { 
            
            if (rec) 
                
                attrRec.delete(el); 
                
                return; 
            
        }

        if (cur === 'PHP') { 
            
            if (rec) { 
                
                if (v !== src) 
                    
                    el.setAttribute('title', src); 
                    attrRec.delete(el); 
                
            } 
            
            return; 
        
        }

        var out = convert(src);
        
        if (v !== out) 
            
            el.setAttribute('title', out);
        
        attrRec.set(el, {orig: src, conv: out});

    }

    function walk(root) {

        if (root.nodeType === 3) { 
            
            applyText(root); 
            
            return; 
        
        }

        if (root.nodeType !== 1 || skipEl(root)) 
            
            return;

        var tw = document.createTreeWalker(root, NodeFilter.SHOW_TEXT), n;
        
        while ((n = tw.nextNode())) 
            
            applyText(n);

        if (root.hasAttribute && root.hasAttribute('title')) 
            
            applyAttr(root);

        var els = root.querySelectorAll('[title]');
        
        for (var i = 0; i < els.length; i++) 
            
            applyAttr(els[i]);

    }

    function applyAll() { 
        
        walk(document.body); 
    
    }

    function onMutations(list) {

        for (var i = 0; i < list.length; i++) {
            
            var m = list[i];
            
            if (m.type === 'characterData') 
                
                applyText(m.target);
            
            else if (m.type === 'attributes') 
                
                applyAttr(m.target);
            
            else for (var j = 0; j < m.addedNodes.length; j++) 
            
                walk(m.addedNodes[j]);

        }

    }

    function startObserver() {

        if (observer || !window.MutationObserver) 
            
            return;
            
        observer = new MutationObserver(onMutations);
        observer.observe(document.body, {childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: ['title']});

    }

    function stopObserver() { 
        
        if (observer) { 
            
            observer.disconnect(); 
            observer = null; 
        
        } 
    
    }

    /* ───────── UI ───────── */
    function setStatus(msg) {

        if (!ui.status) 
            
            return;

        if (msg) { 
            
            ui.status.textContent = msg; 
            
            return; 
        
        }
        
        if (!data) { 
            
            ui.status.textContent = 'Rates not loaded yet'; 
            
            return; 
        
        }

        if (isEstimate()) { 
            
            ui.status.textContent = 'Offline estimate — only USD and EUR. Connect to the internet for live rates.'; 
            
            return; 
        
        }

        var ago = Math.max(0, Math.round((Date.now() - data.t) / 60000));
        
        ui.status.textContent = 'Live rates · updated ' + (ago < 60 ? ago + ' min ago' : Math.round(ago / 60) + ' h ago');

    }

    function renderButton() {

        var c = CUR[cur];
        
        ui.sym.textContent = c.sym.trim();
        ui.code.textContent = cur;
        ui.btn.classList.toggle('on', cur !== 'PHP');
        ui.btn.title = 'Currency converter — showing ' + c.name;
    
    }

    function renderMenu() {
        
        if (!ui.list) 
            
            return;

        var html = '';
        
        Object.keys(CUR).forEach(function (code) {

            var c = CUR[code], ok = hasRate(code), sub;
            
            if (code === 'PHP') 
                
                sub = 'base currency';

            else if (!ok) 
                
                sub = 'no rate';

            else { 
                
                var inv = 1 / rateOf(code); 
                
                sub = '1 ' + code + ' = ₱' + inv.toLocaleString('en-US', {minimumFractionDigits: inv < 1 ? 4 : 2, maximumFractionDigits: inv < 1 ? 4 : 2}); 
            
            }

            html += '<button type="button" class="ccy-opt" role="menuitemradio" data-code="' + code + '" aria-checked="' + (code === cur) + '"' + (ok ? '' : ' disabled') + '>'
                + '<b>' + code + '</b><span>' + c.name + '</span><em>' + sub + '</em></button>';

        }
    
        );

        ui.list.innerHTML = html;
    
    }

    function openMenu() {
        
        ui.menu.hidden = false; 
        ui.btn.setAttribute('aria-expanded', 'true');
        
        renderMenu(); 
        setStatus(); 
        refresh(false);
    
    }

    function closeMenu() { 
        
        ui.menu.hidden = true; 
        ui.btn.setAttribute('aria-expanded', 'false'); 
    
    }

    async function choose(code) {

        if (!CUR[code]) 
            
            return;
        
        if (code !== 'PHP' && !hasRate(code)) {

            await refresh(true);
            
            if (!hasRate(code)) { 
                
                setStatus('No rate available for ' + code + ' right now.'); 
                
                return; 
            
            }

        }

        cur = code; save(KEY_CODE, cur);
        
        renderButton(); 
        renderMenu();
        
        if (cur === 'PHP') { 
            
            applyAll(); 
            stopObserver(); 
        
        }

        else { 
            
            applyAll(); 
            startObserver(); 
        
        }
        
        closeMenu();
    
    }

    function mount() {

        var wrap = document.createElement('div');

        wrap.className = 'ccy-ui'; wrap.setAttribute('data-no-convert', '');
        
        wrap.innerHTML =
            '<button type="button" class="ccy-btn" aria-haspopup="true" aria-expanded="false">' +
                '<span class="ccy-sym">₱</span><span class="ccy-code">PHP</span>' +
                '<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="6 9 12 15 18 9"/></svg></button>' +
            '<div class="ccy-menu" role="menu" hidden>' +
                '<div class="ccy-head"><b>Currency converter</b><small>Choose the currency to show amounts in</small></div>' +
                '<div class="ccy-list"></div>' +
                '<div class="ccy-note">Display only. Your records, forms and reports are still saved in Philippine pesos (₱).</div>' +
                '<div class="ccy-foot"><span class="ccy-status"></span><button type="button" class="ccy-refresh">Refresh rates</button></div>' +
            '</div>';

        var tb = document.querySelector('.topbar'), host = tb && tb.querySelector('.topbar-right');
        
        if (host) 
            
            host.insertBefore(wrap, host.firstChild);

        else if (tb) { 
            
            var u = tb.querySelector('.topbar-user'); 
            
            if (u) tb.insertBefore(wrap, u); 
            else tb.appendChild(wrap); 
        
        }

        else { 
            
            wrap.classList.add('ccy-float'); 
            
            document.body.appendChild(wrap); 
        
        }

        ui.wrap = wrap; 
        ui.btn = wrap.querySelector('.ccy-btn'); 
        ui.sym = wrap.querySelector('.ccy-sym'); 
        ui.code = wrap.querySelector('.ccy-code');
        ui.menu = wrap.querySelector('.ccy-menu'); 
        ui.list = wrap.querySelector('.ccy-list'); 
        ui.status = wrap.querySelector('.ccy-status');

        ui.btn.addEventListener('click', function () { ui.menu.hidden ? openMenu() : closeMenu(); });
        ui.list.addEventListener('click', function (e) { var b = e.target.closest('.ccy-opt'); if (b && !b.disabled) choose(b.dataset.code); });

        wrap.querySelector('.ccy-refresh').addEventListener('click', function () { refresh(true); });

        document.addEventListener('click', function (e) { if (!ui.menu.hidden && !wrap.contains(e.target)) closeMenu(); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !ui.menu.hidden) { closeMenu(); ui.btn.focus(); } });

    }

    function init() {

        var saved = load(KEY_CODE);

        data = load(KEY_RATES);

        mount();

        if (typeof saved === 'string' && CUR[saved]) 
            
            cur = saved;

        
            renderButton(); 
            renderMenu(); 
            setStatus();

        if (cur !== 'PHP') {

            if (!hasRate(cur)) { 
                
                var want = cur; cur = 'PHP'; 
                
                renderButton(); 
                
                refresh(true).then(function () { 
                    
                    if (hasRate(want)) 
                        
                        choose(want); 
                    
                }
            
                ); 
            
            }

            else { 
                
                applyAll(); 
                startObserver(); 
                refresh(false); 
            
            }

        }

    }

    if (document.readyState === 'loading') 
        
        document.addEventListener('DOMContentLoaded', init); 
        
        else init();

}

)

();

</script>