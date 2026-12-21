<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<style>
/* Glass design para sa Shift Schedule at Staff Tasks (i-include pagkatapos ng layout_start) */
:root{--line:rgba(255,255,255,.09);--glass:linear-gradient(145deg,rgba(255,255,255,.075),rgba(255,255,255,.022));--shade:inset 0 1px 0 rgba(255,255,255,.07),0 18px 40px -20px rgba(0,0,0,.7)}
body{background-image:radial-gradient(560px 440px at 22% 12%,rgba(201,168,76,.15),transparent 70%),radial-gradient(600px 480px at 94% 38%,rgba(106,170,82,.09),transparent 70%),radial-gradient(640px 500px at 50% 96%,rgba(192,57,43,.10),transparent 70%);background-attachment:fixed}
.topbar{background:rgba(11,11,9,.55);border-bottom-color:rgba(255,255,255,.07);-webkit-backdrop-filter:blur(20px);backdrop-filter:blur(20px)}
.page{max-width:1400px;gap:22px}

.stat,.panel,.table-card,.item,.empty{background:var(--glass);border:1px solid rgba(255,255,255,.10);border-radius:18px;box-shadow:var(--shade);-webkit-backdrop-filter:blur(18px);backdrop-filter:blur(18px)}
.empty{border-style:dashed}

.tabs{width:fit-content;max-width:100%;gap:2px;padding:4px;border:1px solid var(--line);border-radius:26px;background:rgba(255,255,255,.04);scrollbar-width:none}
.tabs a{padding:9px 18px;border-color:transparent;text-align:center;transition:background .2s,color .2s}
.tabs a:hover{color:var(--cream)}
.tabs a.on{background:rgba(201,168,76,.2);border-color:rgba(201,168,76,.5);color:#e0c377}

.stats{grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:14px}
.stat{display:flex;flex-direction:column-reverse;justify-content:flex-end;padding:18px 20px;border-top:1px solid rgba(255,255,255,.10);transition:transform .2s,border-color .2s}
.stat:hover{transform:translateY(-2px);border-color:rgba(201,168,76,.4)}
.stat b{font-size:36px;line-height:1.1}
.stat:first-child b{color:var(--gold)}
.stat span{color:#a6a390}
h2{font-size:22px;display:flex;align-items:center;gap:12px}
h2::after{content:'';flex:1;height:1px;background:var(--line)}

input,select,textarea{background:rgba(0,0,0,.25);border-color:var(--line);border-radius:12px}
input:focus,select:focus,textarea:focus{outline:0;border-color:var(--gold);box-shadow:0 0 0 3px rgba(201,168,76,.18)}
option{background:#1a1b18}
.btn{border-radius:10px;border-color:var(--line);background:rgba(255,255,255,.05);transition:filter .2s,border-color .2s}
.btn:hover{filter:brightness(1.18)}
.btn.primary{background:var(--gold);border-color:var(--gold);color:#17130a;font-weight:600}
.btn.primary:hover{color:#17130a}
.btn.danger{background:rgba(224,90,90,.1);border-color:rgba(224,90,90,.4)}

.panel summary{display:flex;align-items:center;min-height:58px;padding:0 22px;list-style:none;font-weight:600}
.panel summary::-webkit-details-marker{display:none}
.panel summary::after{content:'\203A';margin-left:auto;padding-left:10px;font-size:24px;transition:transform .3s}
.panel[open]>summary::after{transform:rotate(90deg)}
.panel-body{padding:22px;border-top-color:var(--line)}
.panel .grid{gap:16px}
.check{border-color:var(--line);border-radius:22px;cursor:pointer}
.check:has(:checked){background:rgba(201,168,76,.14);border-color:var(--gold);color:var(--cream)}
.check:has(:disabled){opacity:.45;cursor:not-allowed}
.check input{accent-color:var(--gold)}
.panel-body .table-card{box-shadow:none}

.table-card th{padding:13px 18px;color:#a6a390}
.table-card td{padding:13px 18px;border-bottom-color:rgba(255,255,255,.07)}
.table-card th,.table-card td{border-bottom-color:rgba(255,255,255,.07)}
.table-card tbody tr{transition:background .15s}
.table-card tbody tr:hover{background:rgba(255,255,255,.04)}
.pill{padding:3px 10px;border-radius:20px}
td details summary{list-style:none;display:inline-flex}
td details summary::-webkit-details-marker{display:none}
td details[open]{display:block;min-width:220px}
td details[open] form{margin-top:10px;text-align:left}

@media(min-width:901px) and (max-width:1250px){.table-card th,.table-card td{padding:11px 10px}}
@media(max-width:900px){
    .table-card{background:none;border:0;box-shadow:none;-webkit-backdrop-filter:none;backdrop-filter:none}
    .table-card tbody tr{background:var(--glass);border-color:rgba(255,255,255,.10);border-radius:16px;box-shadow:var(--shade)}
    .table-card td{padding:10px 0}
    td:has(details[open]){display:block}
    td:has(details[open])>div{text-align:left;margin-top:6px}
    td details[open]{min-width:0}
    .panel-body .table-card tbody tr{box-shadow:none}
}
@media(max-width:640px){
    .page{gap:16px}
    .tabs{width:100%}
    .tabs a{flex:1 0 auto;padding:9px 12px;font-size:12.5px}
    .stats{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
    .stat{padding:13px 14px}
    .stat:last-child:nth-child(odd){grid-column:1/-1}
    .stat b{font-size:28px}
    .row{display:grid;grid-template-columns:repeat(2,minmax(0,1fr))}
    .row>.field{min-width:0;max-width:none}
    .row>button{grid-column:1/-1}
    .panel summary{padding:0 16px}
    .panel-body{padding:16px}
}
@media(prefers-reduced-motion:reduce){*{transition:none!important}}
</style>