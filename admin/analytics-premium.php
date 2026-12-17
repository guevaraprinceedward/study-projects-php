<style>

    /* Para lang sa laman ng analytics. Hindi ginagalaw ang sidebar. */

    #mainContent {
        
        background:
            radial-gradient(560px 440px at 10% 12%,rgba(201,168,76,.15),transparent 70%),
            radial-gradient(600px 480px at 94% 38%,rgba(106,170,82,.09),transparent 70%),
            radial-gradient(640px 500px at 40% 96%,rgba(192,57,43,.10),transparent 70%)
    
    }


    #mainContent .topbar {
        
        background:rgba(11,11,9,.55);
        border-bottom-color:rgba(255,255,255,.07)
    
    }

    /* Glass cards */
    #mainContent .card,
    #mainContent .metric,
    #mainContent .bestseller {
        
        background:linear-gradient(145deg,rgba(255,255,255,.075),rgba(255,255,255,.022));
        border:1px solid rgba(255,255,255,.10);
        border-radius:18px;
        box-shadow:0 18px 40px rgba(0,0,0,.28),inset 0 1px 0 rgba(255,255,255,.07);
        -webkit-backdrop-filter:blur(18px);
        backdrop-filter:blur(18px)
    
    }

    #mainContent .metric {
        
        border-radius:12px;
        box-shadow:inset 0 1px 0 rgba(255,255,255,.05)
    
    }

    #mainContent .bestseller {
        
        border-radius:12px;
        box-shadow:none
    
    }

    #mainContent .card.kpi {
        
        transition:transform .2s,border-color .2s
    
    }

    #mainContent .card.kpi:hover {
        
        transform:translateY(-2px);
        border-color:rgba(201,168,76,.4)
    
    }

    /* Insight banner: iniingatan ang kulay ng up / down */
    #mainContent .insight {
        
        border-left-width:3px
    
    }

    #mainContent .insight.up {
        
        background:linear-gradient(100deg,rgba(106,170,82,.20),rgba(255,255,255,.03) 65%)
    
    }

    #mainContent .insight.down {
        
        background:linear-gradient(100deg,rgba(224,90,90,.20),rgba(255,255,255,.03) 65%)
    
    }

    /* Range selector na parang segmented control */
    #mainContent .ranges {
        
        padding:4px;
        gap:2px;
        background:rgba(255,255,255,.04);
        border:1px solid rgba(255,255,255,.08);
        border-radius:26px;
        -webkit-backdrop-filter:blur(12px);
        backdrop-filter:blur(12px)
    
    }

    #mainContent .ranges button {
        
        border-color:transparent;
        transition:background .2s,color .2s
    
    }

    #mainContent .ranges button:hover:not([aria-pressed=true]) {
        
        color:var(--text)
    
    }

    #mainContent .ranges button[aria-pressed=true] {
        
        background:rgba(201,168,76,.2);
        border-color:rgba(201,168,76,.5);
        box-shadow:0 4px 14px rgba(201,168,76,.15)
    
    }

    #mainContent .ranges button:focus-visible,
    #mainContent .restock-btn:focus-visible,
    #mainContent .pager button:focus-visible {
        
        outline:2px solid var(--gold);
        outline-offset:2px
    
    }

    /* Mas malinis na mga numero at label */
    #mainContent .k-label,
    #mainContent .label {
        
        color:#a6a390
    
    }

    #mainContent .k-value,
    #mainContent .branch-sales strong,
    #mainContent .metric b,
    #mainContent .prod-money b {
        
        font-variant-numeric:lining-nums tabular-nums
    
    }

    #mainContent .bar {
        
        background:rgba(255,255,255,.08)
    
    }

    #mainContent .prod,
    #mainContent .hist-row {
        
        border-bottom-color:rgba(255,255,255,.07)
    
    }

    /* Glass na table (desktop at tablet lang; sa phone, card style ang gamit) */
    @media(min-width:561px) {
        
        #mainContent .table-card {
            
            background:linear-gradient(145deg,rgba(255,255,255,.07),rgba(255,255,255,.02));
            border:1px solid rgba(255,255,255,.10);
            border-radius:18px;
            box-shadow:0 18px 40px rgba(0,0,0,.28),inset 0 1px 0 rgba(255,255,255,.07);
            -webkit-backdrop-filter:blur(18px);
            backdrop-filter:blur(18px)
        
        }

        #mainContent .table-card th,
        #mainContent .table-card td {
            
            border-bottom-color:rgba(255,255,255,.07)
        
        }

        #mainContent .table-card tbody tr {
            
            transition:background .15s
        
        }

        #mainContent .table-card tbody tr:hover {
            
            background:rgba(255,255,255,.04)
        
        }

        #mainContent .table-header,
        #mainContent .pager {
            
            border-color:rgba(255,255,255,.07)
        
        }
    
    }

    #mainContent .restock-btn {
        
        border-radius:10px;
        transition:background .2s
    
    }

    #mainContent .restock-btn:hover:not(:disabled) {
        
        background:rgba(74,122,58,.25)
    
    }

    #mainContent .pager button {
        
        border-radius:10px
    
    }



    /* Smooth na dropdown (para sa Performance Trend, kung naka-on ang TREND_DROPDOWN sa baba) */
    .acc {
        
        display:grid;
        grid-template-rows:0fr;
        transition:grid-template-rows .55s cubic-bezier(.22,1,.36,1)
    
    }

    .acc.open {
        
        grid-template-rows:1fr
    
    }

    .acc-in {
        
        overflow:hidden;
        min-height:0;
        opacity:0;
        transform:translateY(-8px);
        visibility:hidden;
        transition:opacity .4s ease,transform .55s cubic-bezier(.22,1,.36,1),visibility 0s linear .55s
    
    }

    .acc.open > .acc-in {
        
        opacity:1;
        transform:none;
        visibility:visible;
        transition:opacity .45s ease .08s,transform .55s cubic-bezier(.22,1,.36,1),visibility 0s
    
    }

    .acc-btn {
        
        display:inline-flex;
        align-items:center;
        gap:8px;
        padding:9px 16px;
        border-radius:22px;
        border:1px solid rgba(201,168,76,.4);
        background:rgba(201,168,76,.1);
        color:#e0c377;
        font:500 12.5px 'Jost',sans-serif;
        cursor:pointer;
        transition:background .2s
    
    }

    .acc-btn:hover {
        
        background:rgba(201,168,76,.22)
    
    }

    .acc-btn:focus-visible {
        
        outline:2px solid var(--gold);
        outline-offset:2px
    
    }

    .acc-btn svg {
        
        transition:transform .4s cubic-bezier(.22,1,.36,1)
    
    }

    .acc-btn[aria-expanded=true] svg {
        
        transform:rotate(180deg)
    
    }

    #mainContent .card-head.is-toggle {
        
        cursor:pointer;
        margin-bottom:0
    
    }

    .acc-pad {
        
        padding-top:16px
    
    }

    .acc-tools {
        
        display:flex;
        flex-wrap:wrap;
        align-items:center;
        justify-content:space-between;
        gap:12px;
        margin-bottom:6px
    
    }


    /* ══════════════════════════════════════════════════════════════════════════
    BRANCH PERFORMANCE — compact muna, bubukas kapag hinover / na-focus / na-tap
    ══════════════════════════════════════════════════════════════════════════ */

    #mainContent .branches {
        
        align-items:start;
        gap:14px
    
    }

    #mainContent .branch {
        
        --bx-e:cubic-bezier(.22,1,.36,1);
        position:relative;
        isolation:isolate;
        overflow:hidden;
        padding:0;
        border-radius:18px;
        cursor:pointer;
        outline:none;
        container-type:inline-size;
        background:linear-gradient(155deg,rgba(255,255,255,.07),rgba(255,255,255,.016) 55%);
        border:1px solid rgba(255,255,255,.09);
        box-shadow:0 20px 44px rgba(0,0,0,.30),inset 0 1px 0 rgba(255,255,255,.07);
        transition:border-color .45s,box-shadow .6s var(--bx-e),transform .6s var(--bx-e),opacity .45s,filter .45s
    
    }

    /* tahimik na glow sa kanang-taas (hindi sumusunod sa cursor) */
    #mainContent .branch::before {
        
        content:'';
        position:absolute;
        inset:0;
        z-index:-1;
        pointer-events:none;
        background:radial-gradient(380px circle at 90% 0%,color-mix(in srgb,var(--accent) 16%,transparent),transparent 62%);
        opacity:.55;
        transition:opacity .5s
    
    }

    /* manipis na accent line sa taas */
    #mainContent .branch::after {
        
        content:'';
        position:absolute;
        left:22px;
        right:22px;
        top:0;
        height:2px;
        border-radius:2px;
        pointer-events:none;
        background:linear-gradient(90deg,transparent,var(--accent),transparent);
        opacity:.5;
        transform:scaleX(.3);
        transition:transform .8s var(--bx-e),opacity .5s
    
    }

    #mainContent .branch.open {
        
        transform:translateY(-2px);
        border-color:color-mix(in srgb,var(--accent) 48%,transparent);
        box-shadow:0 30px 70px rgba(0,0,0,.45),0 0 0 1px color-mix(in srgb,var(--accent) 16%,transparent),inset 0 1px 0 rgba(255,255,255,.1)
    
    }

    #mainContent .branch.open::before {
        
        opacity:1
    
    }

    #mainContent .branch.open::after {
        
        opacity:1;
        transform:scaleX(1)
    
    }

    #mainContent .branch:focus-visible {
        
        outline:2px solid var(--gold);
        outline-offset:3px
    
    }

    /* kapag may bukas na card, medyo lumalabo ang isa para doon ang focus */
    #mainContent .branches:has(.branch.open) .branch:not(.open) {
        
        opacity:.6;
        filter:saturate(.7)
    
    }

    /* ── laging nakikita: title. Ang description + hint ay nawawala kapag bukas na ── */
    .bx-head {
        
        padding:18px 18px 16px;
        display:flex;
        flex-direction:column;
        transition:padding .65s var(--bx-e)
    
    }

    .branch.open .bx-head {
        
        padding-bottom:12px
    
    }

    .bx-tagrow {
        
        display:flex;
        align-items:center;
        justify-content:space-between;
        gap:12px;
        margin-bottom:6px
    
    }

    .bx-tag {
        
        display:inline-flex;
        align-items:center;
        gap:10px;
        font:500 10px 'Jost',sans-serif;
        letter-spacing:.22em;
        text-transform:uppercase;
        color:var(--accent)
    
    }

    .bx-tag::before {
        
        content:'';
        width:18px;
        height:1px;
        background:currentColor;
        transition:width .6s var(--bx-e)
    
    }

    .branch.open .bx-tag::before {
        
        width:30px
    
    }

    .bx-plus {
        
        flex:none;
        width:26px;
        height:26px;
        border-radius:50%;
        display:grid;
        place-items:center;
        color:var(--accent);
        border:1px solid color-mix(in srgb,var(--accent) 45%,transparent);
        transition:transform .6s var(--bx-e),background .3s
    
    }

    .branch:hover .bx-plus {
        
        background:color-mix(in srgb,var(--accent) 12%,transparent)
    
    }

    .branch.open .bx-plus {
        
        transform:rotate(45deg);
        background:color-mix(in srgb,var(--accent) 18%,transparent)
    
    }

    .bx-head .branch-name {
        
        justify-content:flex-start;
        gap:12px
    
    }

    .bx-head .branch-name h3 {
        
        font-size:24px;
        line-height:1.15;
        letter-spacing:.01em
    
    }

    /* description + hint: sumasara nang smooth para saktong-sakto ang laki ng card kapag bukas */
    .bx-intro {
        
        display:grid;
        grid-template-rows:1fr;
        transition:grid-template-rows .65s var(--bx-e),opacity .35s ease
    
    }

    .bx-intro-in {
        
        min-height:0;
        overflow:hidden;
        padding-top:6px
    
    }

    .branch.open .bx-intro {
        
        grid-template-rows:0fr;
        opacity:0
    
    }

    .bx-desc {
        
        font-size:12.5px;
        line-height:1.55;
        color:#9a9a84;
        max-width:44ch
    
    }

    .bx-hint {
        
        display:flex;
        align-items:center;
        gap:8px;
        margin-top:10px;
        font-size:10px;
        letter-spacing:.16em;
        text-transform:uppercase;
        color:#7f7f6b
    
    }

    .bx-hint::before {
        
        content:'';
        width:5px;
        height:5px;
        border-radius:50%;
        background:var(--accent);
        animation:bxDot 2.2s ease-in-out infinite
    
    }

    @keyframes bxDot {
        
        50% {
            
            opacity:.25;
            transform:scale(.7)
        
        }
    
    }

    .bx-hint .tap {
        
        display:none
    
    }

    /* ── lalabas kapag bukas: ang buong detalye ── */
    .bx-panel {
        
        display:grid;
        grid-template-rows:0fr;
        transition:grid-template-rows .65s var(--bx-e)
    
    }

    .branch.open .bx-panel {
        
        grid-template-rows:1fr
    
    }

    .bx-panel-in {
        
        min-height:0;
        overflow:hidden;
        opacity:0;
        visibility:hidden;
        transition:opacity .3s ease,visibility 0s linear .65s
    
    }

    .branch.open .bx-panel-in {
        
        opacity:1;
        visibility:visible;
        transition:opacity .5s ease .1s,visibility 0s
    
    }

    .bx-body {
        
        margin:0 18px;
        padding:14px 0 18px;
        display:flex;
        flex-direction:column;
        gap:12px;
        border-top:1px solid rgba(255,255,255,.08)
    
    }

    .branch.open .bx-body > * {
        
        animation:bxRise .75s var(--bx-e) backwards
    
    }

    .branch.open .bx-body > *:nth-child(2) {
        
        animation-delay:.07s
    
    }

    .branch.open .bx-body > *:nth-child(3) {
        
        animation-delay:.14s
    
    }

    .branch.open .bx-body > *:nth-child(4) {
        
        animation-delay:.21s
    
    }

    @keyframes bxRise {
        
        from {
            
            opacity:0;
            transform:translateY(14px)
        
        }
    
    }

    /* kapag na-rebuild ang card habang naka-hover (live refresh), walang flicker */
    .branch.peek, .branch.peek * {
        
        transition:none !important;
        animation:none !important
    
    }

    /* loob ng panel */
    .bx-hero .branch-sales {
        
        margin-top:0
    
    }

    .bx-hero .branch-sales strong {
        
        font-size:clamp(26px,2.6vw,32px)
    
    }

    .bx-hero .branch-sales {
        
        gap:8px
    
    }

    .bx-hero .card-sub {
        
        margin-top:3px;
        font-size:11px
    
    }

    .bx-hero .chart {
        
        margin-top:6px
    
    }

    .bx-body .share-line {
        
        color:#a6a390;
        font-size:11px;
        margin-bottom:5px
    
    }

    .bx-body .bar {
        
        height:6px
    
    }

    .bx-body .bar i {
        
        background:linear-gradient(90deg,color-mix(in srgb,var(--accent) 60%,transparent),var(--accent))
    
    }

    .bx-body .metric {
        
        padding:9px 10px;
        gap:4px;
        background:rgba(255,255,255,.035);
        border:1px solid rgba(255,255,255,.07);
        border-radius:12px;
        -webkit-backdrop-filter:none;
        backdrop-filter:none;
        transition:border-color .3s,transform .3s var(--bx-e)
    
    }

    .bx-body .metrics {
        
        gap:6px
    
    }

    .bx-body .metric b {
        
        font-size:18px
    
    }

    .bx-body .metric .label {
        
        font-size:9.5px
    
    }

    .bx-body .metric:hover {
        
        border-color:color-mix(in srgb,var(--accent) 40%,transparent);
        transform:translateY(-2px)
    
    }

    .bx-duo {
        
        display:grid;
        grid-template-columns:1fr 1fr;
        gap:8px;
        align-items:stretch
    
    }

    .bx-body .bestseller {
        
        padding:9px 11px;
        gap:9px;
        border:1px solid rgba(255,255,255,.07);
        background:rgba(255,255,255,.035);
        border-radius:12px;
        -webkit-backdrop-filter:none;
        backdrop-filter:none
    
    }

    .bx-body .bestseller b {
        
        font-size:13px
    
    }

    .bx-body .bestseller small {
        
        font-size:10.5px
    
    }

    .bx-body .pay {
        
        gap:5px
    
    }

    .bx-body .pay-row {
        
        font-size:11px;
        grid-template-columns:56px 1fr auto
    
    }

    .bx-duo .label {
        
        margin-bottom:6px !important;
        font-size:9.5px
    
    }

    /* masikip na card (tablet / maliit na desktop): isang column na lang */
    @container (max-width:540px) {
        
        .bx-duo {
            
            grid-template-columns:1fr
        
        }

        .bx-head .branch-name h3 {
            
            font-size:22px
        
        }
    
    }

    /* touch devices: "Tap" ang nakalagay, hindi "Hover" */
    @media (hover:none) {
        
        .bx-hint .hov {
            
            display:none
        
        }

        .bx-hint .tap {
            
            display:inline
        
        }
    
    }

    @media(max-width:560px) {
        
        .bx-head {
            
            padding:16px 14px 14px
        
        }

        .bx-body {
            
            margin:0 14px
        
        }
    
    }


    /* ══════════════════════════════════════════════════════════════════════════
    TOP 6 PRODUCTS — modern, malinis, premium
    ══════════════════════════════════════════════════════════════════════════ */

    #mainContent .card:has(#products) {
        
        position:relative;
        overflow:hidden
    
    }

    #mainContent .card:has(#products)::before {
        
        content:'';
        position:absolute;
        left:22px;
        right:22px;
        top:0;
        height:2px;
        pointer-events:none;
        background:linear-gradient(90deg,transparent,var(--gold),transparent);
        opacity:.55
    
    }

    #products {
        
        display:flex;
        flex-direction:column;
        gap:6px;
        --pe:cubic-bezier(.22,1,.36,1)
    
    }

    #products .prod {
        
        --pc:#7d7a66;
        position:relative;
        overflow:hidden;
        display:grid;
        grid-template-columns:32px minmax(0,1fr) auto;
        gap:11px;
        align-items:center;
        padding:9px 12px;
        border:1px solid rgba(255,255,255,.06);
        border-radius:12px;
        background:rgba(255,255,255,.025);
        transition:transform .45s var(--pe),background .3s,border-color .3s,box-shadow .45s;
        animation:prodIn .7s var(--pe) backwards
    
    }

    #products .prod:nth-child(2) {
        
        animation-delay:.06s
    
    }

    #products .prod:nth-child(3) {
        
        animation-delay:.12s
    
    }

    #products .prod:nth-child(4) {
        
        animation-delay:.18s
    
    }

    #products .prod:nth-child(5) {
        
        animation-delay:.24s
    
    }

    #products .prod:nth-child(6) {
        
        animation-delay:.30s
    
    }

    @keyframes prodIn {
        
        from {
            
            opacity:0;
            transform:translateY(14px)
        
        }
    
    }

    /* kulay ng ranking: gold, silver, bronze */
    #products .prod:nth-child(1) {
        
        --pc:#e0c377
    
    }

    #products .prod:nth-child(2) {
        
        --pc:#c4c8d0
    
    }

    #products .prod:nth-child(3) {
        
        --pc:#cf8f5e
    
    }

    #products .prod:nth-child(1) {
        
        background:linear-gradient(100deg,rgba(201,168,76,.14),rgba(255,255,255,.02) 62%);
        border-color:rgba(201,168,76,.28)
    
    }

    /* accent bar sa kaliwa */
    #products .prod::before {
        
        content:'';
        position:absolute;
        left:0;
        top:11px;
        bottom:11px;
        width:3px;
        border-radius:3px;
        background:var(--pc);
        opacity:.45;
        transform:scaleY(.35);
        transition:transform .5s var(--pe),opacity .3s
    
    }

    #products .prod:hover {
        
        transform:translateX(5px);
        background:rgba(255,255,255,.055);
        border-color:color-mix(in srgb,var(--pc) 45%,transparent);
        box-shadow:0 14px 30px rgba(0,0,0,.28)
    
    }

    #products .prod:hover::before {
        
        opacity:1;
        transform:scaleY(1)
    
    }

    #products .rank {
        
        width:30px;
        height:30px;
        display:grid;
        place-items:center;
        border-radius:50%;
        font:700 16px 'Cormorant Garamond',serif;
        color:var(--pc);
        border:1px solid color-mix(in srgb,var(--pc) 45%,transparent);
        background:color-mix(in srgb,var(--pc) 10%,transparent);
        transition:transform .5s var(--pe),background .3s
    
    }

    #products .prod:nth-child(-n+3) .rank {
        
        background:color-mix(in srgb,var(--pc) 16%,transparent)
    
    }

    #products .prod:nth-child(1) .rank {
        
        box-shadow:0 0 18px color-mix(in srgb,var(--pc) 35%,transparent)
    
    }

    #products .prod:hover .rank {
        
        transform:scale(1.1) rotate(-6deg)
    
    }

    #products .prod-name {
        
        font-size:13.5px;
        font-weight:500;
        color:var(--cream);
        letter-spacing:.01em
    
    }

    #products .prod-meta {
        
        display:flex;
        flex-wrap:wrap;
        gap:5px;
        margin:4px 0 7px
    
    }

    #products .pm-chip {
        
        padding:1px 8px;
        border-radius:20px;
        font-size:10px;
        letter-spacing:.06em;
        color:#a6a390;
        border:1px solid rgba(255,255,255,.09);
        background:rgba(255,255,255,.03)
    
    }

    #products .pm-chip.units {
        
        color:var(--pc);
        border-color:color-mix(in srgb,var(--pc) 40%,transparent);
        background:color-mix(in srgb,var(--pc) 9%,transparent)
    
    }

    #products .bar {
        
        height:4px;
        background:rgba(255,255,255,.07)
    
    }

    #products .bar i {
        
        background:linear-gradient(90deg,color-mix(in srgb,var(--pc) 45%,transparent),var(--pc));
        animation:prodBar 1s var(--pe) .15s backwards
    
    }

    @keyframes prodBar {
        
        from {
            
            width:0
        
        }
    
    }

    #products .prod-money {
        
        gap:4px
    
    }

    #products .prod-money b {
        
        font-size:18px;
        color:var(--pc);
        letter-spacing:.01em
    
    }

    #products .prod:nth-child(n+4) .prod-money b {
        
        color:var(--cream)
    
    }

    #products .none {
        
        border:1px dashed rgba(255,255,255,.12);
        border-radius:14px
    
    }

    @media(max-width:560px) {
        
        #products .prod {
            
            grid-template-columns:28px minmax(0,1fr);
            padding:9px 11px
        
        }

        #products .rank {
            
            width:28px;
            height:28px;
            font-size:15px
        
        }

        #products .prod-money {
            
            grid-column:1/-1;
            flex-direction:row;
            justify-content:space-between;
            align-items:center
        
        }
    
    }


    /* Low Stock Alert: tinanggal na sa page. Itong rule ay panangga lang kung may natirang lumang markup. */
    .table-card:has(#lowBody) {
        
        display:none !important
    
    }

</style>

<script>

(function () {

    /* ───────── Settings ───────── */

    // Maikling description ng bawat branch (makikita kahit hindi naka-hover). Palitan ayon sa gusto mo.
    const BRANCH_INFO = {

        laguna: { 
            
            tag: 'Branch 01', 
            desc: 'Sales, orders, customers and best sellers of the Laguna café, all in one place.' 
        
        },

        manila: { 
            
            tag: 'Branch 02', 
            desc: 'Sales, orders, customers and best sellers of the Manila café, all in one place.' 
        
        }

    };

    // true = may "Show analytics" dropdown ang Performance Trend. false = laging bukas gaya ng dati.
    const TREND_DROPDOWN = false;

    const CHEVRON = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polyline points="6 9 12 15 18 9"/></svg>';
    const PLUS = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg>';

    const div = (cls, html) => { 
        
        const d = document.createElement('div'); 
        
        d.className = cls; 
        
        if (html) 
            
            d.innerHTML = html; 
            
            return d; 
        
    };

    /* ───────── Performance Trend (optional dropdown) ───────── */

    function setOpen(acc, btn, open, openText, closeText) {

        acc.classList.toggle('open', open);

        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        btn.firstElementChild.textContent = open ? closeText : openText;

    }

    function initTrend() {

        const trend = document.getElementById('trend');
        const tabs = document.getElementById('metricTabs');

        if (!trend || !tabs) return;

        const card = trend.closest('.card');
        const head = card.querySelector('.card-head');
        const acc = div('acc'), inn = div('acc-in'), pad = div('acc-pad'), tools = div('acc-tools');
        const btn = document.createElement('button');

        acc.id = 'trendAcc';
        btn.type = 'button';
        btn.className = 'acc-btn';
        btn.setAttribute('aria-controls', 'trendAcc');
        btn.innerHTML = '<span></span>' + CHEVRON;

        tools.append(card.querySelector('.legend'), tabs);
        pad.append(tools, trend, document.getElementById('tip'));
        inn.append(pad);
        acc.append(inn);
        head.append(btn);
        head.classList.add('is-toggle');
        card.append(acc);

        const toggle = () => setOpen(acc, btn, !acc.classList.contains('open'), 'Show analytics', 'Hide analytics');

        head.addEventListener('click', e => {
            if (e.target.closest('button') === btn || !e.target.closest('button')) toggle();
        });

        setOpen(acc, btn, false, 'Show analytics', 'Hide analytics');
    }

    /* ───────── Branch Performance: hover to reveal ───────── */

    function initBranches() {

        const holder = document.getElementById('branches');

        if (!holder) return;

        let hoverKey = null;            // branch na kasalukuyang naka-hover
        const pinned = new Set();       // mga branch na na-click / na-tap (nananatiling bukas)
        const timers = {};

        // Tinatago ng card ang detalye hanggang sa hover. Ito ang nagpapasya kung bukas o sarado.
        function sync(card, instant) {

            const key = card.dataset.key;
            const on = hoverKey === key || pinned.has(key) || card.matches(':focus-visible');

            if (instant) card.classList.add('peek');

            card.classList.toggle('open', on);
            card.setAttribute('aria-expanded', on ? 'true' : 'false');

            if (instant) requestAnimationFrame(() => requestAnimationFrame(() => card.classList.remove('peek')));

        }

        const syncAll = () => holder.querySelectorAll('article.branch').forEach(c => sync(c));

        // Ginagawang compact + hover card ang bawat branch na ginawa ng admin-analytics.php
        function tidy(a) {

            if (a.dataset.bx) return;

            const top = a.querySelector('.branch-top');
            const body = a.querySelector('.branch-body');

            if (!top || !body) return;

            a.dataset.bx = '1';

            const key = a.classList.contains('manila') ? 'manila' : 'laguna';
            const info = BRANCH_INFO[key];
            const name = top.querySelector('.branch-name');
            const sales = top.querySelector('.branch-sales');
            const prev = top.querySelector('.card-sub');
            const spark = top.querySelector('.chart');
            const [share, metrics, best, pay] = body.children;

            // laging nakikita: title. Ang description + hint ay nawawala kapag bukas
            const head = div('bx-head');
            head.append(div('bx-tagrow', `<span class="bx-tag">${info.tag}</span><span class="bx-plus" aria-hidden="true">${PLUS}</span>`));
            head.append(name);
            const desc = div('bx-desc');
            desc.textContent = info.desc;
            const hint = div('bx-hint', '<span><span class="hov">Hover</span><span class="tap">Tap</span> to view performance</span>');
            const introIn = div('bx-intro-in');
            introIn.append(desc, hint);
            const intro = div('bx-intro');
            intro.append(introIn);
            head.append(intro);

            // lalabas kapag bukas
            const hero = div('bx-hero');
            hero.append(sales, prev, spark);
            const duo = div('bx-duo');
            [best, pay].filter(Boolean).forEach(n => duo.append(n));
            const panelBody = div('bx-body');
            [hero, share, metrics, duo].filter(Boolean).forEach(n => panelBody.append(n));
            const inner = div('bx-panel-in');
            inner.append(panelBody);
            const panel = div('bx-panel');
            panel.append(inner);

            a.replaceChildren(head, panel);
            a.dataset.key = key;
            a.tabIndex = 0;
            a.setAttribute('role', 'button');
            a.setAttribute('aria-label', (key[0].toUpperCase() + key.slice(1)) + ' branch performance. Hover, focus or press Enter to view details.');

            // kung na-refresh ang data habang naka-hover / naka-pin, ibalik agad nang walang flicker
            sync(a, true);

        }

        const run = () => holder.querySelectorAll('article.branch').forEach(tidy);

        // Gumagawa ulit ng bagong HTML ang page kada refresh, kaya inaayos ito ulit
        new MutationObserver(run).observe(holder, { childList: true });

        /* mouse: bubukas sa hover */
        holder.addEventListener('pointerover', e => {

            const c = e.target.closest('article.branch');

            if (!c || e.pointerType !== 'mouse') return;

            clearTimeout(timers[c.dataset.key]);
            hoverKey = c.dataset.key;
            syncAll();

        });

        holder.addEventListener('pointerout', e => {

            const c = e.target.closest('article.branch');

            if (!c || e.pointerType !== 'mouse' || c.contains(e.relatedTarget)) return;

            const k = c.dataset.key;

            clearTimeout(timers[k]);
            timers[k] = setTimeout(() => { if (hoverKey === k) { hoverKey = null; syncAll(); } }, 120);

        });

        /* kapag na-rebuild ang card at wala na ang cursor, huwag mag-stuck na bukas */
        document.addEventListener('pointermove', e => {

            if (hoverKey && e.pointerType === 'mouse' && !e.target.closest('article.branch[data-key="' + hoverKey + '"]')) {
                hoverKey = null;
                syncAll();
            }

        }, { passive: true });

        /* click / tap / Enter = i-pin bukas (para sa phone at para sa gustong naka-stay) */
        const togglePin = c => {

            const k = c.dataset.key;

            pinned.has(k) ? pinned.delete(k) : pinned.add(k);
            syncAll();

        };

        holder.addEventListener('click', e => {

            const c = e.target.closest('article.branch');

            if (c) togglePin(c);

        });

        holder.addEventListener('keydown', e => {

            const c = e.target.closest('article.branch');

            if (!c) return;

            if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); togglePin(c); }
            if (e.key === 'Escape') { pinned.clear(); hoverKey = null; syncAll(); c.blur(); }

        });

        holder.addEventListener('focusin', syncAll);
        holder.addEventListener('focusout', () => setTimeout(syncAll, 0));

        run();

    }


    /* ───────── Top 6 Products: ginagawang chips ang category / branch / sold ───────── */

    function initProducts() {

        const holder = document.getElementById('products');

        if (!holder) return;

        const run = () => holder.querySelectorAll('.prod-meta').forEach(m => {

            if (m.dataset.chips) return;

            m.dataset.chips = '1';

            const parts = m.textContent.split(' \u00b7 ').map(t => t.trim()).filter(Boolean);

            m.textContent = '';

            parts.forEach((t, i) => {

                const c = document.createElement('span');

                c.className = 'pm-chip' + (i === parts.length - 1 ? ' units' : '');
                c.textContent = t;
                m.append(c);

            });

        });

        new MutationObserver(run).observe(holder, { childList: true });

        run();

    }

    /* Tumatakbo na ito kapag kumpleto na ang page (dati, masyadong maaga kaya hindi nahahanap ang #branches) */
    function boot() {

        if (TREND_DROPDOWN) initTrend();

        initBranches();
        initProducts();

    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
    
    else boot();

}

)

();

</script>