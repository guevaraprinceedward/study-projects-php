<?php
/* Include this in admin-payroll.php right before </body> */
$conn->query("ALTER TABLE admins ADD COLUMN IF NOT EXISTS profile_photo TEXT DEFAULT NULL");

/* Same photo source as admin-dashboard.php */
$photos = array_column(
    $conn->query("SELECT id, profile_photo FROM admins")->fetch_all(MYSQLI_ASSOC),
    'profile_photo', 'id'
);
$byEmployee = [];
foreach ($employees as $emp) $byEmployee[$emp['id']] = $photos[$emp['admin_id']] ?? null;

/* Same order as the avatars on the page: employees first, then payroll history */
$avatarPhotos = array_values($byEmployee);
foreach ($payrollRuns as $run) $avatarPhotos[] = $byEmployee[$run['employee_id']] ?? null;

$myPhoto = $photos[(int)($_SESSION['admin']['id'] ?? 0)] ?? null;
?>
<style>
.avatar,.me{width:44px;height:44px;min-width:44px;border-radius:50%;overflow:hidden;display:inline-grid;place-items:center}
.avatar img,.me img{width:100%;height:100%;object-fit:cover}
.emp-name{overflow-wrap:anywhere}
.topbar-user{display:flex;align-items:center;gap:10px}
.me{border:2px solid var(--gold-dim);color:var(--gold);font-weight:600}
.menu-btn{display:none;width:42px;height:42px;flex:none;border:1px solid var(--border);border-radius:10px;background:transparent;color:var(--cream);font-size:20px;cursor:pointer}
#sbShade{position:fixed;inset:0;z-index:199;background:rgba(0,0,0,.6);display:none}

@media(max-width:1024px){
  #sidebar{z-index:200;width:min(240px,86vw);height:100dvh;transform:translateX(-105%);visibility:hidden;transition:.3s}
  body.sb-open{overflow:hidden}
  body.sb-open #sidebar{transform:none;visibility:visible}
  body.sb-open #sbShade{display:block}
  #mainContent{margin-left:0}
  .menu-btn{display:block}
  .topbar{justify-content:flex-start;gap:12px;padding:0 16px}
  .topbar-user{margin-left:auto}
}
@media(max-width:768px){
  .topbar-user{display:flex;font-size:0;gap:0}
  .section-hd{display:flex;flex-wrap:wrap;justify-content:space-between}
  .section-hd>.section-hd-line,.hd-right .section-hd-line{display:none}
  .table-card{background:none;border:0;box-shadow:none;backdrop-filter:none;-webkit-backdrop-filter:none}
  .table-card table,.table-card tbody,.table-card tr{display:block}
  .table-card thead{display:none}
  .table-card tbody tr{margin-bottom:12px;padding:8px 14px;background:var(--glass);border:1px solid var(--glass-line);border-radius:16px}
  .table-card tbody td{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:9px 0;text-align:right}
  .table-card tbody td::before{content:attr(data-label);color:var(--muted);font-size:12px;text-align:left}
  .table-card tbody td:first-child{justify-content:flex-start;text-align:left}
  .table-card tbody td:first-child::before,.empty-row td::before{display:none}
  .action-btns{justify-content:flex-end}
  input,select{font-size:16px!important}
}
@media(max-width:380px){.stat-row{grid-template-columns:1fr}}
</style>
<script>
(function () {
    const photos = <?= json_encode($avatarPhotos, JSON_HEX_TAG) ?>;
    const myPhoto = <?= json_encode($myPhoto, JSON_HEX_TAG) ?>;
    const myName = <?= json_encode((string)($_SESSION['admin']['username'] ?? 'Admin'), JSON_HEX_TAG) ?>;

    function setPhoto(el, src) {
        if (!src) return;
        const initial = el.textContent;
        const img = new Image();
        img.alt = '';
        img.onerror = () => el.textContent = initial;
        img.src = src;
        el.replaceChildren(img);
    }

    document.querySelectorAll('.table-card .avatar').forEach((el, i) => setPhoto(el, photos[i]));

    const me = document.createElement('span');
    me.className = 'me';
    me.textContent = myName.slice(0, 2).toUpperCase();
    setPhoto(me, myPhoto);
    document.querySelector('.topbar-user').prepend(me);

    /* Labels for the mobile card layout */
    document.querySelectorAll('.table-card table').forEach(table => {
        const heads = [...table.querySelectorAll('th')].map(th => th.textContent);
        table.querySelectorAll('tbody tr:not(.empty-row)').forEach(tr =>
            [...tr.cells].forEach((td, i) => td.dataset.label = heads[i]));
    });

    /* Mobile sidebar drawer */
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