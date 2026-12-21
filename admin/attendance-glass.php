<?php
/* Include in admin-attendance.php right before </body> */
$people = [];
$res = $conn->query("SELECT username, profile_photo FROM admins");
while ($res && ($row = $res->fetch_assoc())) $people[$row['username']] = $row['profile_photo'];
?>
<style>
:root{--bg:#0c0d0c;--card:rgba(255,255,255,.045);--surface:rgba(255,255,255,.035);--border:rgba(255,255,255,.09);--muted:#9a988a;--text:#ebe8de;--cream:#f6f1e3;--blur:blur(22px) saturate(140%);--edge:inset 0 1px 0 rgba(255,255,255,.07),0 18px 40px -24px rgba(0,0,0,.8);color-scheme:dark}
body::before{background:radial-gradient(circle at 30% 12%,rgba(201,168,76,.13),transparent 34%),radial-gradient(circle at 88% 78%,rgba(106,170,82,.08),transparent 32%)}
#sidebar{background:rgba(18,19,17,.72);backdrop-filter:var(--blur)}
.nav-item{border-radius:10px}
.topbar{height:72px;background:rgba(12,13,12,.6)}
.topbar-sub,.page-title{display:none}
.topbar-title{font-size:26px}
.page-sub{font-size:14px}
.page-body{width:100%;margin:0 auto;gap:28px}
.notif-banner{width:100%;max-width:1300px;margin:0 auto}

.status-card,.admin-stat,.panel,.served-card,.table-card,.filter-bar,.faceModal-card{background:var(--card);border-radius:16px;box-shadow:var(--edge);backdrop-filter:var(--blur)}
.status-card::before,.admin-stat::before{display:none}
.status-card{align-items:flex-start;padding:20px}
.status-label,.admin-stat-label,.served-label,.filter-label{text-transform:none;letter-spacing:0;font-size:12.5px}
.status-value{font-size:30px;font-variant-numeric:lining-nums tabular-nums}
.panel-header{padding:18px 22px}.panel-body{padding:22px}.panel-title{font-size:15px}
.live-clock{font-size:54px;font-variant-numeric:lining-nums tabular-nums}
#video-wrap,#reg-video-wrap,.upload-zone,#att-preview,#reg-preview{border-radius:14px}

.tab-bar,.cam-mode-tabs{border-radius:12px;padding:4px;gap:4px;background:rgba(0,0,0,.24)}
.tab-btn,.cam-mode-tab{border-radius:9px;text-transform:none;letter-spacing:0;font-size:13px}
.tab-btn.active,.cam-mode-tab.active{background:rgba(201,168,76,.14);box-shadow:none;border-color:transparent}
.btn,.clock-btn,.filter-btn{border-radius:10px;text-transform:none;letter-spacing:.01em;font-size:13px;justify-content:center;transition:filter .2s,transform .15s}
.clock-btn{min-height:50px;font-size:14px}
.btn:active,.clock-btn:active:not(:disabled),.served-btn:active:not(:disabled){transform:scale(.96)}
.btn:hover:not(:disabled),.clock-btn:hover:not(:disabled){filter:brightness(1.18)}
button:focus-visible,a:focus-visible{outline:2px solid var(--gold);outline-offset:2px}
.ready-item,.notif-card,.upload-mode-note{border-radius:10px}
.filter-input{border-radius:10px;background:rgba(0,0,0,.24);min-height:40px}
.served-btn{width:52px;height:52px}

.table-card{overflow-x:auto}
thead th{text-transform:none;letter-spacing:0;font-size:12px;padding:14px 16px;background:rgba(255,255,255,.025);white-space:nowrap}
tbody td{padding:14px 16px;border-bottom-color:rgba(255,255,255,.055)}
.status-badge,.punct-badge,.att-badge,.status-pill,.role-pill,.upload-badge{border-radius:99px;text-transform:none;letter-spacing:0;font-size:11.5px;padding:4px 11px;white-space:nowrap}

.role-pill.rider,.role-pill.delivery_rider{display:inline-flex;align-items:center;gap:5px;background:rgba(45,190,170,.14);border:1px solid rgba(45,190,170,.45);color:#6fe0cf;font-size:12px}
.role-pill.rider::before,.role-pill.delivery_rider::before{content:'🛵';font-size:14px}
.person{display:inline-flex;align-items:center;gap:10px}
.avatar{width:36px;height:36px;flex:none;border-radius:50%;overflow:hidden;display:grid;place-items:center;background:rgba(201,168,76,.13);border:1px solid rgba(201,168,76,.3);color:var(--gold)}
.avatar img{width:100%;height:100%;object-fit:cover}

#toast,#faceModal .faceModal-card{background:rgba(26,28,24,.92)}
.faceModal-card{max-height:calc(100dvh - 24px);overflow-y:auto}
.menu-btn{display:none;width:42px;height:42px;flex:none;border:1px solid var(--border);border-radius:10px;background:transparent;color:var(--cream);font-size:20px;cursor:pointer}
#sbShade{display:none;position:fixed;inset:0;z-index:199;background:rgba(0,0,0,.6)}

@media(max-width:1024px){
  #sidebar{z-index:200;height:100dvh;width:min(240px,86vw);transform:translateX(-105%);visibility:hidden;transition:.3s}
  body.sb-open{overflow:hidden}
  body.sb-open #sidebar{transform:none;visibility:visible}
  body.sb-open #sbShade{display:block}
  #mainContent{margin-left:0}
  .menu-btn{display:block}
  .topbar{justify-content:flex-start;gap:12px;padding:0 16px}
  .topbar-user{margin-left:auto}
  .status-row{grid-template-columns:repeat(2,1fr)!important}
}
@media(max-width:768px){
  .topbar-user{display:none}
  .notif-banner{padding:16px 16px 0}
  .table-card{background:none;border:0;box-shadow:none;backdrop-filter:none}
  .table-card table,.table-card tbody,.table-card tr{display:block}
  .table-card thead{display:none}
  .table-card tbody tr{margin-bottom:12px;padding:6px 14px;background:var(--card);border:1px solid var(--border);border-radius:16px}
  .table-card tbody td{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:9px 0;text-align:right}
  .table-card tbody td::before{content:attr(data-label);font:12px 'Jost',sans-serif;color:var(--muted)}
  .empty-row td::before{display:none}
  input,select{font-size:16px!important}
}
@media(max-width:380px){.status-row{grid-template-columns:1fr!important}}
@media(prefers-reduced-motion:reduce){*{transition:none!important}}
</style>
<script>
(function () {
    const people = <?= json_encode((object)$people, JSON_HEX_TAG) ?>;

    document.querySelectorAll('.role-pill.rider, .role-pill.delivery_rider')
        .forEach(el => el.textContent = 'Delivery Rider');

    document.querySelectorAll('.table-card table').forEach(table => {
        const heads = [...table.querySelectorAll('th')].map(th => th.textContent);
        table.querySelectorAll('tbody tr:not(.empty-row)').forEach(tr => [...tr.cells].forEach((td, i) => {
            td.dataset.label = heads[i];
            if (heads[i] !== 'Name') return;
            const name = td.textContent.trim();
            const wrap = document.createElement('span');
            const avatar = document.createElement('span');
            wrap.className = 'person';
            avatar.className = 'avatar';
            avatar.textContent = name.charAt(0).toUpperCase();
            if (people[name]) {
                const img = new Image();
                img.alt = '';
                img.onload = () => avatar.replaceChildren(img);
                img.src = people[name];
            }
            wrap.append(avatar, name);
            td.replaceChildren(wrap);
        }));
    });

    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'menu-btn';
    btn.textContent = '☰';
    btn.setAttribute('aria-label', 'Menu');
    document.querySelector('.topbar').prepend(btn);
    const shade = document.createElement('div');
    shade.id = 'sbShade';
    document.body.append(shade);
    btn.onclick = () => document.body.classList.add('sb-open');
    shade.onclick = () => document.body.classList.remove('sb-open');
})();
</script>