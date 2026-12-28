<?php
    require_once __DIR__ . '/feat-core.php';

    $KIND = ['incident' => 'Operational incident', 'equipment' => 'Equipment problem'];
    $SEV = ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High / urgent'];
    $STATUS = ['pending' => 'Pending', 'review' => 'Under review', 'progress' => 'Being addressed', 'resolved' => 'Resolved'];

    const PHOTO_DIR = 'uploads/incidents';
    const PHOTO_TYPES = [
        
        'image/jpeg' => 'jpg', 
        'image/png' => 'png', 
        'image/webp' => 'webp'
        
    ];

    /** I-check muna ang lahat ng photo bago mag-save */
    function read_photos(): array {

        $f = $_FILES['photos'] ?? null;
        $out = [];
        
        if (!$f || !is_array($f['name'])) 
            
            return $out;

        foreach ($f['name'] as $i => $name) {

            if ($f['error'][$i] === UPLOAD_ERR_NO_FILE) 
                
                continue;

            if ($f['error'][$i] !== UPLOAD_ERR_OK || $f['size'][$i] > 5 * 1024 * 1024) 
                
                throw new UserError('Each photo must upload completely and be 5 MB or smaller.');

            $tmp = $f['tmp_name'][$i];
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
            
            if (!is_uploaded_file($tmp) || !isset(PHOTO_TYPES[$mime]) || !getimagesize($tmp)) 
                
                throw new UserError('Photos must be JPG, PNG or WEBP images.');

            $out[] = [$tmp, bin2hex(random_bytes(16)) . '.' . PHOTO_TYPES[$mime]];

        }

        if (count($out) > 3) 
            
            throw new UserError('Attach up to 3 photos.');
        
            return $out;
    
    }

    function incident_or_fail(int $id): array {

        $b = array_keys(open_branches());
        $i = one('SELECT * FROM ft_incidents WHERE id = ?', [$id]);

        if ($i && !in_array($i['branch'], $b, true) && !is_me($i['assigned_to'])) $i = null;
        
        if (!$i) 
            
            throw new UserError('Report not found.');

        return $i;
    
    }

    handle( [

        'report' => function () use ($KIND, $SEV, $ME) {

            $kind = in_choice('type', $KIND);

            $data = [
                
                'branch' => in_choice('branch', open_branches()), 
                'kind' => $kind, 
                'equipment' => in_str('equipment', 120, $kind === 'equipment'),
                'title' => in_str('title'), 
                'description' => in_str('description', 3000), 
                'severity' => in_choice('severity', $SEV),
                'reporter_admin_id' => $ME['id'], 
                'reporter_name' => $ME['name']
                
            ]
            ;
            $photos = read_photos();
            
            if ($photos) {
                
                $dir = __DIR__ . '/' . PHOTO_DIR;
                
                if (!is_dir($dir) && !mkdir($dir, 0755, true)) 
                    
                    throw new UserError('Cannot create the upload folder. Check folder permissions.');

            }

            tx(function () use ($data, $photos, $ME) {

                $id = insert('ft_incidents', $data);

                insert('ft_incident_logs', [
                    
                    'incident_id' => $id, 
                    'status' => 'pending', 
                    'note' => 'Report submitted', 
                    'by_name' => $ME['name']
                    
                ]
                
                );

                foreach ($photos as [$tmp, $file]) {

                    if (!move_uploaded_file($tmp, __DIR__ . '/' . PHOTO_DIR . '/' . $file)) 
                        
                        throw new UserError('Could not save the photo.');

                    insert('ft_incident_photos', ['incident_id' => $id, 'filename' => $file]);

                }

            }
            
            );

            $mgr = all(
                
                " SELECT id FROM ft_people 
                  WHERE role IN ('owner', 'super_admin', 'admin') 
                  OR (role = 'manager' AND branch = ?)", [$data['branch']]
                  
            );

            notify(array_diff(array_column($mgr, 'id'), $ME['ids']), 'New report: ' . $data['title'], 'admin-incidents.php');

            return 'Report submitted.';

        },

        'update' => function () use ($STATUS, $ME) {

            $i = incident_or_fail(in_int('id'));
            $isAssignee = is_me($i['assigned_to']);

            if (!$ME['manager'] && !$isAssignee) 
                
                throw new UserError('Only managers or the assigned person can update this report.');

            $status = in_choice('status', $STATUS);
            $note = in_str('note', 2000);
            $cost = ($_POST['cost'] ?? '') === '' ? 0.0 : in_num('cost');
            $assignee = $i['assigned_to'] ? (int)$i['assigned_to'] : null;

            if ($ME['manager']) {

                $new = in_int('assign_to') ?: null;

                if ($new && $new !== $assignee) {

                    $s = staff_or_fail($new);
                    
                    if ($s['branch'] !== $i['branch'] && !$ME['global']) 
                        
                        throw new UserError('Assign someone from this branch.');

                    notify([$new], 'Maintenance assigned to you: ' . $i['title'], 'admin-incidents.php');

                }

                $assignee = $new;

            }

            tx(function () use ($i, $status, $note, $cost, $assignee, $ME) {

                $resolved = $status === 'resolved' ? 'COALESCE(resolved_at, NOW())' : 'NULL';

                run(
                    
                    " UPDATE ft_incidents 
                      SET status = ?, assigned_to = NULLIF(?, 0), resolved_at = $resolved 
                      WHERE id = ?", [$status, (int)$assignee, (int)$i['id']]
                      
                );

                insert('ft_incident_logs', [
                    
                    'incident_id' => (int)$i['id'], 
                    'status' => $status, 
                    'note' => $note, 
                    'cost' => $cost, 
                    'by_name' => $ME['name']
                    
                ]
                
                );

            }
            
            );
            
            $who = one(
                
                ' SELECT id FROM ft_people 
                  WHERE admin_id = ? 
                  LIMIT 1', [(int)$i['reporter_admin_id']]
                  
            );

            if ($who && !is_me($who['id'])) 
                
                notify([(int)$who['id']], "Report \"{$i['title']}\" is now: {$STATUS[$status]}", 'admin-incidents.php');

            return 'Report updated.';

        },

        'comment' => function () use ($ME) {

            $i = one('SELECT * FROM ft_incidents WHERE id = ?', [in_int('id')]);

            if (!$i) 
                
                throw new UserError('Report not found.');

            insert('ft_incident_logs', [
                
                'incident_id' => (int)$i['id'], 
                'status' => $i['status'], 
                'note' => in_str('comment', 2000), 
                'by_name' => $ME['name']
                
            ]
            
            );

            $who = all(
                
                ' SELECT id FROM ft_people 
                  WHERE admin_id = ? 
                  OR id = ?', [(int)$i['reporter_admin_id'], (int)$i['assigned_to']]
                  
            );

            notify(array_diff(array_column($who, 'id'), $ME['ids']), "New comment on report \"{$i['title']}\"", 'admin-incidents.php');

            return 'Comment added.';

        },

    ]
    
    );

    $tab = get_choice('tab', ['open' => 1, 'history' => 1], 'open');
    $open = $tab === 'open';

    [$w, $p] = ['1=1', []]; // lahat ay nakakakita

    $staff = staff_list();

    $count = array_fill_keys(array_keys($STATUS), 0);

    foreach (all("SELECT status, COUNT(*) n FROM ft_incidents i WHERE $w GROUP BY status", $p) as $r) $count[$r['status']] = (int)$r['n'];

    $extra = $open ? "i.status <> 'resolved'" : "i.status = 'resolved'";
    $q = '';

    if (!$open) {

        $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';

        if ($q !== '') {

            $extra .= ' AND (i.equipment LIKE ? OR i.title LIKE ?)';

            array_push($p, "%$q%", "%$q%");

        }

    }

    $list = all(

        " SELECT i.*, e.full_name
          AS assignee
          FROM ft_incidents i
          LEFT JOIN ft_people e
          ON e.id = i.assigned_to
          WHERE $w
          AND $extra
          ORDER BY CASE i.severity
          WHEN 'high'
          THEN 1
          WHEN 'medium'
          THEN 2
          ELSE 3 END, i.id
          DESC LIMIT 100", $p

    );

    $span = function (int $sec): string {

        if ($sec < 3600) return max(1, intdiv($sec, 60)) . 'm';
        if ($sec < 86400) return intdiv($sec, 3600) . 'h';

        return intdiv($sec, 86400) . 'd';

    };

    /* isang beses lang kunin ang logs at photos ng bawat report */
    foreach ($list as &$i) {

        $id = (int)$i['id'];
        $i['logs'] = all('SELECT * FROM ft_incident_logs WHERE incident_id = ? ORDER BY id', [$id]);
        $i['cost'] = array_sum(array_column($i['logs'], 'cost'));
        $i['photos'] = all(

            ' SELECT filename
              FROM ft_incident_photos
              WHERE incident_id = ?', [$id]

        );

    }

    unset($i);

    $high = count(array_filter($list, fn($i) => $i['severity'] === 'high'));
    $active = $count['pending'] + $count['review'] + $count['progress'];

    $card = function (array $i) use ($KIND, $SEV, $open, $span): string {

        $made = strtotime($i['created_at']);
        $age = $open ? $span(time() - $made) . ' ago' : (!empty($i['resolved_at']) ? 'Fixed in ' . $span(max(0, strtotime($i['resolved_at']) - $made)) : 'Resolved');
        $who = $i['assignee'] ?? '';
        $text = strtolower($i['title'] . ' ' . $i['equipment'] . ' ' . $i['reporter_name'] . ' ' . $who);

        return '<button type="button" class="ic-card sev-' . e($i['severity']) . '" data-open="' . (int)$i['id'] . '" data-sev="' . e($i['severity']) . '" data-kind="' . e($i['kind']) . '" data-text="' . e($text) . '">'
            . '<span class="ic-row"><span class="ic-sev">' . e($SEV[$i['severity']]) . '</span><span class="ic-age">' . e($age) . '</span></span>'
            . '<strong>' . e($i['title']) . '</strong>'
            . '<span class="ic-desc">' . e($i['description']) . '</span>'
            . '<span class="ic-meta">' . e(($i['equipment'] ?: $KIND[$i['kind']]) . ' · ' . (BRANCHES[$i['branch']] ?? $i['branch'])) . '</span>'
            . '<span class="ic-row ic-ft"><span class="ic-who"><i>' . e($who ? mb_strtoupper(mb_substr($who, 0, 1)) : '?') . '</i>' . e($who ?: 'Unassigned') . '</span>'
            . '<span>' . ($i['photos'] ? count($i['photos']) . (count($i['photos']) > 1 ? ' photos · ' : ' photo · ') : '') . count($i['logs']) . (count($i['logs']) > 1 ? ' logs' : ' log') . ($i['cost'] > 0 ? ' · ' . e(peso($i['cost'])) : '') . '</span></span>'
            . '</button>';

    };

    layout_start('Incidents & Repairs');

?>
<style>

    /* ══════════════════════════════════════════════════════════════════════
       INCIDENTS — "repair board": mga column ayon sa status, detalye sa modal.
       Glass at solid na kulay lang, walang gradient.
       ══════════════════════════════════════════════════════════════════════ */
    .ic,.ic-veil {
        --ink:#f0ead8;
        --mut:#a6a390;
        --au:#c9a84c;
        --au2:#e0c377;
        --ok:#7cbc64;
        --wn:#e0952f;
        --bad:#e86a6a;
        --inf:#6fa8d6;
        --ln:rgba(255,255,255,.13);
        --ln2:rgba(255,255,255,.08);
        --ease:cubic-bezier(.22,1,.36,1);
        font-family:'Jost',sans-serif;
        color:var(--ink);
        text-align:left
    }

    .ic {
        position:relative;
        isolation:isolate;
        display:flex;
        flex-direction:column;
        gap:16px;
        width:100%;
        max-width:1180px;
        margin:0 auto
    }

    .ic *,.ic *::before,.ic *::after,.ic-veil,.ic-veil * { box-sizing:border-box }
    .ic [hidden],.ic-veil[hidden],.ic-veil [hidden] { display:none !important }

    .ic::before,.ic::after {
        content:'';
        position:absolute;
        z-index:-1;
        width:340px;
        height:340px;
        border-radius:50%;
        filter:blur(100px);
        pointer-events:none
    }

    .ic::before { top:0; left:0; background:rgba(201,168,76,.18) }
    .ic::after { bottom:0; right:0; background:rgba(232,106,106,.11) }

    .ic-glass {
        background:rgba(255,255,255,.052);
        border:1px solid var(--ln);
        border-radius:24px;
        box-shadow:0 24px 60px rgba(0,0,0,.34),inset 0 1px 0 rgba(255,255,255,.14);
        -webkit-backdrop-filter:blur(28px) saturate(170%);
        backdrop-filter:blur(28px) saturate(170%)
    }

    .ic .b,.ic-veil .b,.ic-veil form .btn {
        display:inline-flex !important;
        align-items:center;
        justify-content:center;
        gap:8px;
        width:auto !important;
        min-height:38px;
        margin:0 !important;
        padding:0 18px !important;
        border-radius:12px !important;
        border:1px solid var(--ln) !important;
        background:rgba(255,255,255,.05) !important;
        color:var(--ink) !important;
        font:500 12.5px 'Jost',sans-serif !important;
        letter-spacing:.02em !important;
        text-transform:none !important;
        text-decoration:none;
        white-space:nowrap;
        cursor:pointer
    }

    .ic .b:hover,.ic-veil .b:hover { border-color:rgba(201,168,76,.6) !important; background:rgba(201,168,76,.15) !important }
    .ic .b.au,.ic-veil form .btn { background:var(--au) !important; border-color:var(--au) !important; color:#17130a !important; font-weight:600 !important }
    .ic-veil form .btn:disabled { opacity:.55 }

    .ic :focus-visible,.ic-veil :focus-visible { outline:2px solid var(--au) !important; outline-offset:2px }

    .ic input,.ic select {
        height:38px;
        width:auto;
        margin:0;
        padding:0 12px;
        border-radius:12px;
        border:1px solid var(--ln);
        background:rgba(0,0,0,.26);
        color:var(--ink);
        font:400 12.5px 'Jost',sans-serif;
        color-scheme:dark
    }

    .ic select option,.ic-veil select option { background:#1a1a16; color:var(--ink) }

    /* ── Itaas ── */
    .ic-top { display:flex; flex-direction:column; gap:12px; padding:16px 18px }
    .ic-line { display:flex; align-items:center; flex-wrap:wrap; gap:10px }
    .ic-top h2 { margin:0 auto 0 0; font:700 30px/1.1 'Cormorant Garamond',serif; color:var(--ink) }
    .ic-top h2 small { display:block; margin-top:2px; font:400 12px 'Jost',sans-serif; color:var(--mut) }

    .ic-seg { display:inline-flex; gap:3px; padding:4px; border-radius:15px; border:1px solid var(--ln2); background:rgba(0,0,0,.24) }
    .ic .ic-seg a,.ic .ic-seg button { display:inline-flex; align-items:center; gap:7px; height:30px; margin:0; padding:0 13px; border:1px solid transparent; border-radius:11px; background:none; color:var(--mut); font:500 12px 'Jost',sans-serif; text-decoration:none; white-space:nowrap; cursor:pointer }
    .ic .ic-seg .on { background:rgba(201,168,76,.2); border-color:rgba(201,168,76,.5); color:var(--au2) }

    .ic .ic-find { flex:1 1 190px; min-width:0; width:auto }
    .ic form.ic-server { display:flex; flex-direction:row; align-items:center; gap:8px; flex:1 1 280px; margin:0; padding:0 }

    /* ── Board ── */
    .ic-board { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:16px; align-items:stretch }
    .ic-col { display:flex; flex-direction:column; min-width:0; min-height:420px; overflow:hidden }
    .ic-col > header { display:flex; align-items:center; gap:10px; padding:14px 18px; border-bottom:1px solid var(--ln2) }
    .ic-col > header i { width:10px; height:10px; border-radius:50%; background:var(--c); box-shadow:0 0 0 4px rgba(255,255,255,.07) }
    .ic-col > header h3 { flex:1; margin:0; font:700 20px 'Cormorant Garamond',serif; color:var(--ink) }
    .ic-col > header em { min-width:28px; padding:2px 9px; border-radius:20px; border:1px solid var(--c); font-style:normal; font-size:12px; text-align:center; color:var(--c) }
    .st-pending { --c:var(--wn) }
    .st-review { --c:var(--inf) }
    .st-progress { --c:var(--au) }
    .st-resolved { --c:var(--ok) }

    .ic-list { flex:1; min-height:0; overflow-y:auto; display:flex; flex-direction:column; gap:10px; padding:12px; scrollbar-width:thin; scrollbar-color:rgba(201,168,76,.35) transparent }
    .ic-list > * { flex:none }

    .ic .ic-card {
        --s:var(--ok);
        display:flex;
        flex-direction:column;
        gap:6px;
        width:100%;
        min-width:0;
        margin:0;
        padding:13px 15px;
        border:1px solid var(--ln2);
        border-left:4px solid var(--s);
        border-radius:16px;
        background:rgba(0,0,0,.22);
        color:var(--ink);
        font-family:'Jost',sans-serif;
        text-align:left;
        text-transform:none;
        cursor:pointer;
        transition:transform .3s var(--ease),background .2s
    }

    .ic .ic-card:hover { transform:translateY(-3px); background:rgba(255,255,255,.06) }
    .sev-medium { --s:var(--wn) !important }
    .sev-high { --s:var(--bad) !important }
    .ic-row { display:flex; align-items:center; justify-content:space-between; gap:10px }
    .ic-sev { font-size:10px; font-weight:600; letter-spacing:.12em; text-transform:uppercase; color:var(--s) }
    .ic-age,.ic-meta,.ic-ft { font-size:11px; color:var(--mut) }
    .ic-card strong { font:700 18px/1.2 'Cormorant Garamond',serif; overflow-wrap:anywhere }
    .ic-desc { display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; font-size:12px; line-height:1.5; color:#cfcab6; overflow-wrap:anywhere }
    .ic-ft { margin-top:4px; padding-top:9px; border-top:1px solid var(--ln2) }
    .ic-who { display:flex; align-items:center; gap:7px; min-width:0 }
    .ic-who i { flex:none; display:grid; place-items:center; width:22px; height:22px; border-radius:8px; border:1px solid rgba(201,168,76,.45); color:var(--au2); font-style:normal; font-size:11px }

    .ic-none { margin:auto; padding:24px; text-align:center; font-size:12.5px; color:var(--mut) }

    /* ── History ── */
    .ic-hist { display:flex; flex-direction:column; min-height:420px; overflow:hidden }
    .ic-sum { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); border-bottom:1px solid var(--ln2) }
    .ic-sum div { min-width:0; padding:12px 20px }
    .ic-sum div + div { border-left:1px solid var(--ln2) }
    .ic-sum small { display:block; font-size:10px; letter-spacing:.16em; text-transform:uppercase; color:var(--mut) }
    .ic-sum b { font:700 28px 'Cormorant Garamond',serif; font-variant-numeric:lining-nums tabular-nums; overflow-wrap:anywhere }
    .ic-grid { flex:1; min-height:0; overflow-y:auto; display:grid; grid-template-columns:repeat(auto-fill,minmax(290px,1fr)); align-content:start; gap:12px; padding:14px; scrollbar-width:thin }

    /* ── Fixed size: sakto sa espasyo sa ilalim ng topbar, sa loob nag-i-scroll ── */
    .ic.fit .ic-top { flex:none }
    .ic.fit .ic-board { flex:1; min-height:0; grid-template-rows:minmax(0,1fr) }
    .ic.fit .ic-col,.ic.fit .ic-hist { min-height:0 }
    .ic.fit .ic-hist { flex:1 }

    /* ── Modal ── */
    .ic-veil { position:fixed; inset:0; z-index:3000; display:flex; align-items:center; justify-content:center; padding:18px; background:rgba(0,0,0,.62); -webkit-backdrop-filter:blur(9px); backdrop-filter:blur(9px) }

    .ic-dlg {
        position:relative;
        width:min(960px,100%);
        height:min(620px,100%);
        display:flex;
        flex-direction:column;
        overflow:hidden;
        border-radius:26px;
        border:1px solid var(--ln);
        background:rgba(28,28,22,.93);
        box-shadow:0 30px 90px rgba(0,0,0,.65),inset 0 1px 0 rgba(255,255,255,.12)
    }

    .ic-dlg.small { width:min(620px,100%); height:auto; max-height:100% }
    .ic-veil .ic-x { position:absolute; top:14px; right:14px; z-index:2; width:34px !important; padding:0 !important; min-height:34px }
    .ic-dhd { padding:18px 64px 14px 24px; border-bottom:1px solid var(--ln2) }
    .ic-dhd h3 { margin:0; font:700 26px/1.15 'Cormorant Garamond',serif; color:var(--ink); overflow-wrap:anywhere }
    .ic-dhd p { margin:3px 0 0; font-size:12px; color:var(--mut); overflow-wrap:anywhere }

    .ic-steps { display:grid; grid-template-columns:repeat(4,1fr); gap:6px; padding:12px 24px 0 }
    .ic-steps span { padding-top:8px; border-top:4px solid var(--ln); border-radius:3px; font-size:11px; color:var(--mut) }
    .ic-steps span.done { border-top-color:var(--au); color:var(--ink) }

    .ic-detail { display:flex; flex-direction:column; flex:1; min-height:0 }
    .ic-two { flex:1; min-height:0; display:grid; grid-template-columns:minmax(0,1fr) minmax(0,1.05fr); margin-top:14px; border-top:1px solid var(--ln2) }
    .ic-pane { display:flex; flex-direction:column; min-width:0; min-height:0; overflow-y:auto; padding:18px 24px; scrollbar-width:thin }
    .ic-pane + .ic-pane { border-left:1px solid var(--ln2) }
    .ic-facts { display:grid; grid-template-columns:1fr 1fr; gap:8px; margin:0 0 14px }
    .ic-facts div { min-width:0; padding:9px 12px; border-radius:12px; border:1px solid var(--ln2); background:rgba(0,0,0,.2) }
    .ic-facts small { display:block; font-size:9.5px; letter-spacing:.14em; text-transform:uppercase; color:var(--mut) }
    .ic-facts span { font-size:13px; overflow-wrap:anywhere }
    .ic-body { margin:0; font-size:13px; line-height:1.7; white-space:pre-wrap; overflow-wrap:anywhere }
    .ic-photos { display:grid; grid-template-columns:repeat(3,1fr); gap:8px; margin-top:14px }
    .ic-photos img { display:block; width:100%; height:92px; object-fit:cover; border-radius:12px; border:1px solid var(--ln) }

    .ic-veil .ic-tabs { display:flex; gap:4px; margin:0 0 14px; padding:4px; border-radius:14px; border:1px solid var(--ln2); background:rgba(0,0,0,.24) }
    .ic-veil .ic-tabs button { flex:1; height:30px; margin:0; border:0; border-radius:10px; background:none; color:var(--mut); font:500 12px 'Jost',sans-serif; cursor:pointer }
    .ic-veil .ic-tabs button[aria-selected=true] { background:rgba(201,168,76,.22); color:var(--au2) }

    .ic-log { margin:0; padding:0; list-style:none }
    .ic-log li { position:relative; padding:0 0 14px 22px; border-left:2px solid var(--ln2); margin-left:5px; font-size:12.5px }
    .ic-log li::before { content:''; position:absolute; left:-6px; top:4px; width:10px; height:10px; border-radius:50%; background:var(--c) }
    .ic-log li:last-child { border-left-color:transparent }
    .ic-log b { font-weight:600; color:var(--c) }
    .ic-log small { font-size:11px; color:var(--mut) }
    .ic-log p { margin:3px 0 0; line-height:1.55; white-space:pre-wrap; overflow-wrap:anywhere }

    /* mga form galing sa form() helper: form.grid > label.field > span + input */
    .ic-veil form {
        display:grid !important;
        grid-template-columns:repeat(2,minmax(0,1fr)) !important;
        align-items:end !important;
        gap:12px !important;
        width:100% !important;
        max-width:none !important;
        margin:0 !important;
        padding:0 !important;
        background:none !important;
        border:0 !important;
        box-shadow:none !important
    }

    .ic-veil form > * { min-width:0; max-width:none !important; margin:0 !important }
    .ic-veil form input[type=hidden] { display:none !important }
    .ic-veil form > :has(input[name=title]),.ic-veil form > :has(textarea),.ic-veil form > :has(input[type=file]),.ic-veil form > :has(> button),.ic-veil form > .btn { grid-column:1 / -1 }
    .ic-veil form > .btn,.ic-veil form > :has(> .btn) { justify-self:end }
    .ic-veil form label,.ic-veil form label > span { display:block; margin:0 0 5px; font-size:10.5px; font-weight:500; letter-spacing:.08em; text-transform:uppercase; color:var(--mut); text-align:left }
    .ic-veil form label > span { margin-bottom:5px }

    .ic-veil form input:not([type=hidden]),.ic-veil form select,.ic-veil form textarea {
        display:block;
        width:100% !important;
        height:40px;
        padding:0 12px !important;
        border-radius:12px !important;
        border:1px solid var(--ln) !important;
        background:rgba(0,0,0,.3) !important;
        color:var(--ink) !important;
        font:400 13px 'Jost',sans-serif !important;
        letter-spacing:0;
        text-transform:none;
        color-scheme:dark
    }

    .ic-veil form textarea { height:92px; padding:10px 12px !important; resize:vertical }
    .ic-veil form input[type=file] { height:auto; padding:8px !important; border-style:dashed !important }
    .ic-veil form input[type=file]::file-selector-button { margin-right:10px; padding:6px 12px; border-radius:9px; border:1px solid var(--ln); background:rgba(201,168,76,.18); color:var(--au2); cursor:pointer }
    .ic-scroll { overflow-y:auto; min-height:0; padding:18px 24px 22px }

    @media(max-width:980px) {
        .ic-board { grid-template-columns:minmax(0,1fr) }
        .ic-col { min-height:0; max-height:520px }
    }

    @media(max-width:720px) {
        .ic-dlg { height:100% }
        .ic-dlg.small { height:auto }
        .ic-detail { overflow-y:auto }
        .ic-two { flex:none; grid-template-columns:minmax(0,1fr) }
        .ic-pane { overflow:visible; padding:16px }
        .ic-pane + .ic-pane { border-left:0; border-top:1px solid var(--ln2) }
        .ic-steps { padding:10px 16px 0 }
        .ic-veil form { grid-template-columns:minmax(0,1fr) !important }
        .ic-sum { grid-template-columns:minmax(0,1fr) }
        .ic-sum div + div { border-left:0; border-top:1px solid var(--ln2) }
        .ic-grid { grid-template-columns:minmax(0,1fr) }
    }

    @media(prefers-reduced-motion:reduce) {
        .ic * { transition:none !important }
    }

</style>

<div class="ic" id="ic">

    <section class="ic-glass ic-top">
        <div class="ic-line">
            <h2>Incidents &amp; Repairs<small><?= $active ?> active · <?= $count['resolved'] ?> resolved<?= $open && $high ? ' · ' . $high . ' urgent' : '' ?></small></h2>
            <nav class="ic-seg" aria-label="Report list">
                <a href="?tab=open" class="<?= $open ? 'on' : '' ?>">Active reports</a>
                <a href="?tab=history" class="<?= $open ? '' : 'on' ?>">Maintenance history</a>
            </nav>
            <button type="button" class="b au" data-open="new">+ Report a problem</button>
        </div>
        <div class="ic-line">
            <?php if ($open): ?>
                <input type="search" class="ic-find" id="icFind" placeholder="Search title, equipment or person…" aria-label="Search reports" autocomplete="off">
            <?php else: ?>
                <form class="ic-server" method="get">
                    <input type="hidden" name="tab" value="history">
                    <input type="search" class="ic-find" name="q" value="<?= e($q) ?>" placeholder="Search equipment or title" aria-label="Search equipment or title">
                    <button class="b">Search</button>
                </form>
            <?php endif; ?>
            <div class="ic-seg" role="group" aria-label="Severity">
                <button type="button" class="on" data-sevf="">All</button>
                <?php foreach (array_reverse($SEV, true) as $k => $v): ?><button type="button" data-sevf="<?= e($k) ?>"><?= e($k === 'high' ? 'High' : $v) ?></button><?php endforeach; ?>
            </div>
            <select id="icKind" aria-label="Type">
                <option value="">All types</option>
                <?php foreach ($KIND as $k => $v): ?><option value="<?= e($k) ?>"><?= e($v) ?></option><?php endforeach; ?>
            </select>
        </div>
    </section>

    <?php if ($open): ?>

        <div class="ic-board">
            <?php foreach (['pending', 'review', 'progress'] as $st): $col = array_filter($list, fn($i) => $i['status'] === $st); ?>
                <section class="ic-glass ic-col st-<?= $st ?>">
                    <header><i></i><h3><?= e($STATUS[$st]) ?></h3><em data-count><?= count($col) ?></em></header>
                    <div class="ic-list">
                        <?php foreach ($col as $i) echo $card($i); ?>
                        <div class="ic-none" <?= $col ? 'hidden' : '' ?>>Nothing here.</div>
                    </div>
                </section>
            <?php endforeach; ?>
        </div>

    <?php else: $days = []; foreach ($list as $i) if (!empty($i['resolved_at'])) $days[] = max(0, strtotime($i['resolved_at']) - strtotime($i['created_at'])); ?>

        <section class="ic-glass ic-hist st-resolved">
            <div class="ic-sum">
                <div><small>Resolved shown</small><b><?= count($list) ?></b></div>
                <div><small>Total repair cost</small><b><?= e(peso(array_sum(array_column($list, 'cost')))) ?></b></div>
                <div><small>Average time to fix</small><b><?= $days ? e($span((int)(array_sum($days) / count($days)))) : '—' ?></b></div>
            </div>
            <div class="ic-grid">
                <?php foreach ($list as $i) echo $card($i); ?>
                <div class="ic-none" <?= $list ? 'hidden' : '' ?>>No resolved reports found.</div>
            </div>
        </section>

    <?php endif; ?>

</div>

<div class="ic-veil" id="icVeil" hidden>

    <div class="ic-dlg small" data-dlg="new" role="dialog" aria-modal="true" aria-label="Report a problem" hidden>
        <button type="button" class="b ic-x" data-close aria-label="Close">✕</button>
        <div class="ic-dhd"><h3>Report a problem</h3><p>Equipment name is required for equipment problems. Up to 3 photos, 5 MB each.</p></div>
        <div class="ic-scroll">
            <?= form('report', select('Type', 'type', $KIND) . select('Branch', 'branch', open_branches()) . select('Severity', 'severity', $SEV, 'medium')
                . field('Equipment', 'equipment', 'text', 'maxlength="120" placeholder="e.g. Espresso machine 1"') . field('Short title', 'title', 'text', 'required maxlength="150"')
                . field('Photos (up to 3, max 5 MB each)', 'photos[]', 'file', 'multiple accept="image/jpeg,image/png,image/webp"') . field('What happened?', 'description', 'textarea', 'required maxlength="3000"'), 'Submit report', [], 'enctype="multipart/form-data"') ?>
        </div>
    </div>

    <?php foreach ($list as $i):

        $id = (int)$i['id'];
        $branch = BRANCHES[$i['branch']] ?? $i['branch'];
        $step = array_search($i['status'], array_keys($STATUS), true);
        $can = ($ME['manager'] && isset(open_branches()[$i['branch']])) || is_me($i['assigned_to']);

    ?>
        <div class="ic-dlg" data-dlg="<?= $id ?>" role="dialog" aria-modal="true" aria-label="<?= e($i['title']) ?>" hidden>
            <button type="button" class="b ic-x" data-close aria-label="Close">✕</button>
            <div class="ic-dhd">
                <h3><?= e($i['title']) ?></h3>
                <p><?= e($KIND[$i['kind']] . ($i['equipment'] ? ' · ' . $i['equipment'] : '') . ' · ' . $branch) ?></p>
            </div>
            <div class="ic-detail">
                <div class="ic-steps">
                    <?php $n = 0; foreach ($STATUS as $label): ?><span class="<?= $n++ <= $step ? 'done' : '' ?>"><?= e($label) ?></span><?php endforeach; ?>
                </div>
                <div class="ic-two">
                    <div class="ic-pane">
                        <div class="ic-facts">
                            <div><small>Severity</small><span><?= e($SEV[$i['severity']]) ?></span></div>
                            <div><small>Assigned to</small><span><?= e($i['assignee'] ?? 'No one yet') ?></span></div>
                            <div><small>Reported by</small><span><?= e($i['reporter_name']) ?></span></div>
                            <div><small>Reported</small><span><?= e(dt($i['created_at'])) ?></span></div>
                            <?php if ($i['cost'] > 0): ?><div><small>Repair cost</small><span><?= e(peso($i['cost'])) ?></span></div><?php endif; ?>
                        </div>
                        <p class="ic-body"><?= e($i['description']) ?></p>
                        <?php if ($i['photos']): ?>
                            <div class="ic-photos">
                                <?php foreach ($i['photos'] as $ph): $src = PHOTO_DIR . '/' . rawurlencode($ph['filename']); ?>
                                    <a href="<?= e($src) ?>" target="_blank" rel="noopener"><img src="<?= e($src) ?>" alt="Photo of the reported problem" loading="lazy"></a>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="ic-pane">
                        <div class="ic-tabs" role="tablist">
                            <button type="button" role="tab" aria-selected="true" data-tab="log">Activity (<?= count($i['logs']) ?>)</button>
                            <button type="button" role="tab" aria-selected="false" data-tab="comment">Comment</button>
                            <?php if ($can): ?><button type="button" role="tab" aria-selected="false" data-tab="update"><?= $open ? 'Update' : 'Note or reopen' ?></button><?php endif; ?>
                        </div>
                        <div data-panel="log">
                            <ol class="ic-log">
                                <?php foreach (array_reverse($i['logs']) as $l): ?>
                                    <li class="st-<?= e($l['status']) ?>">
                                        <b><?= e($STATUS[$l['status']] ?? $l['status']) ?></b> <small>· <?= e(dt($l['created_at'])) ?> · <?= e($l['by_name']) ?><?= $l['cost'] > 0 ? ' · ' . e(peso($l['cost'])) : '' ?></small>
                                        <p><?= e($l['note']) ?></p>
                                    </li>
                                <?php endforeach; ?>
                            </ol>
                        </div>
                        <div data-panel="comment" hidden>
                            <?= form('comment', field('Comment', 'comment', 'textarea', 'required maxlength="2000"'), 'Post comment', ['id' => $id]) ?>
                        </div>
                        <?php if ($can):

                            $f = select('Status', 'status', $STATUS, $i['status']);

                            if ($ME['manager'])

                                $f .= select('Assigned to', 'assign_to', staff_options($staff, true), $i['assigned_to'] ?? '', '');

                            $f .= field('Repair cost, if any (₱)', 'cost', 'number', 'min="0" step="0.01"') . field('Update note', 'note', 'textarea', 'required maxlength="2000"');

                        ?>
                            <div data-panel="update" hidden><?= form('update', $f, 'Save update', ['id' => $id]) ?></div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>

</div>

<script>
(() => {

    /* sakto ang laki sa espasyo sa tabi ng sidebar at ilalim ng topbar */
    const root = document.querySelector('#ic');
    const holder = root.parentElement, holderPad = holder.style.paddingBottom;

    function fit() {

        const side = (document.getElementById('sidebar') || document.querySelector('.sidebar'))?.getBoundingClientRect();
        const left = side && side.right > 0 && side.right < innerWidth / 2 ? side.right : 0;
        const right = document.documentElement.clientWidth;
        const put = (k, v) => root.style.setProperty(k, v, 'important');

        if (side) { // walang sidebar na mahanap: bahala na ang margin:auto

            put('width', Math.min(1800, right - left - (right - left > 700 ? 56 : 24)) + 'px');
            put('max-width', 'none');
            put('margin-left', '0px');
            put('margin-right', '0px');

            const r = root.getBoundingClientRect();

            put('margin-left', (left + right - r.left - r.right) / 2 + 'px');

        }

        const space = innerHeight - (root.getBoundingClientRect().top + scrollY) - 20;
        const fixed = right - left > 1000 && space >= 600;  // maliit na screen: normal na scroll

        root.classList.toggle('fit', fixed);
        holder.style.paddingBottom = fixed ? '0px' : holderPad;

        if (fixed) 
            
            put('height', space + 'px');
        
        else root.style.removeProperty('height');

    }


    fit();
    addEventListener('resize', fit);
    addEventListener('load', fit);
    document.fonts?.ready.then(fit);

    /* ───────── search at filter ng mga card ───────── */
    let sev = '';

    function filter() {

        const q = (document.querySelector('#icFind')?.value || '').trim().toLowerCase();
        const kind = document.querySelector('#icKind').value;
        const on = q || sev || kind;

        root.querySelectorAll('.ic-list,.ic-grid').forEach(box => {

            let n = 0;

            box.querySelectorAll('.ic-card').forEach(c => {

                const show = (!q || c.dataset.text.includes(q)) && (!sev || c.dataset.sev === sev) && (!kind || c.dataset.kind === kind);

                c.hidden = !show;
                n += show;

            }
        
            );

            const none = box.querySelector('.ic-none'), count = box.parentElement.querySelector('[data-count]');

            none.hidden = n > 0;

            if (on && !n) 
                
                none.textContent = 'No match.';
            
            else none.textContent = box.classList.contains('ic-grid') ? 'No resolved reports found.' : 'Nothing here.';
            
            if (count) 
                
                count.textContent = n;

        }
    
        );

    }

    document.querySelector('#icFind')?.addEventListener('input', filter);
    document.querySelector('#icKind').addEventListener('change', filter);

    root.querySelectorAll('[data-sevf]').forEach(b => b.addEventListener('click', () => {

        sev = b.dataset.sevf;
        root.querySelectorAll('[data-sevf]').forEach(x => x.classList.toggle('on', x === b));
        filter();

    }

    )

    );

    /* ───────── modal ───────── */
    const veil = document.querySelector('#icVeil');
    let opener = null;

    document.body.appendChild(veil); // para laging nasa ibabaw ng layout

    function close() {

        veil.hidden = true;
        veil.querySelectorAll('[data-dlg]').forEach(d => d.hidden = true);
        opener?.focus();

    }

    document.addEventListener('click', e => {

        const open = e.target.closest('[data-open]');

        if (!open) return;

        const dlg = veil.querySelector(`[data-dlg="${open.dataset.open}"]`);

        if (!dlg) return;

        opener = open;
        veil.hidden = false;
        dlg.hidden = false;
        dlg.querySelector('[data-close]').focus();

    }

    );

    veil.addEventListener('click', e => {

        if (e.target === veil || e.target.closest('[data-close]')) 
            
            return close();

        const tab = e.target.closest('[data-tab]');

        if (!tab) return;

        const dlg = tab.closest('[data-dlg]');

        dlg.querySelectorAll('[data-tab]').forEach(t => t.setAttribute('aria-selected', t === tab));
        dlg.querySelectorAll('[data-panel]').forEach(p => p.hidden = p.dataset.panel !== tab.dataset.tab);

    });

    document.addEventListener('keydown', e => {

        if (veil.hidden) return;

        if (e.key === 'Escape') return close();

        if (e.key !== 'Tab') return;                  // manatili ang focus sa loob ng modal

        const dlg = veil.querySelector('[data-dlg]:not([hidden])');
        const items = [...dlg.querySelectorAll('button,a[href],input:not([type=hidden]),select,textarea')].filter(el => el.offsetParent);

        if (e.shiftKey && document.activeElement === items[0]) { e.preventDefault(); items[items.length - 1].focus(); }
        else if (!e.shiftKey && document.activeElement === items[items.length - 1]) { e.preventDefault(); items[0].focus(); }

    });

    /* bantayan ang bilang at laki ng photo bago i-submit */
    veil.querySelectorAll('input[type=file]').forEach(input => input.addEventListener('change', () => {

        const files = [...input.files];

        input.setCustomValidity(files.length > 3 ? 'Attach up to 3 photos.' : files.some(f => f.size > 5 * 1024 * 1024) ? 'Each photo must be 5 MB or smaller.' : '');
        input.reportValidity();

    }

    )

    );

}

)

();

</script>
<?php

    layout_end();